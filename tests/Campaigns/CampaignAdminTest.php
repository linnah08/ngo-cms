<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Admin → Кампании (admin/campaigns.php): list, filters, bulk status, edit form, delete guard. */
#[Group('db')]
#[Group('campaigns')]
final class CampaignAdminTest extends TestCase
{
    private array $made = [];
    private array $orders = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
    }

    protected function tearDown(): void
    {
        $pdo = get_pdo();
        foreach ($this->orders as $id) $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        foreach ($this->made as $id) $pdo->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
        $pdo->prepare("DELETE FROM campaigns WHERE slug LIKE 'test-adm-new-%'")->execute();
    }

    private function campaign(string $title, string $status = 'active', ?string $end = null): int
    {
        $id = campaign_save(['slug' => 'test-adm-' . bin2hex(random_bytes(4)), 'title' => $title, 'goal_eur' => 100, 'status' => $status, 'end_date' => $end]);
        $this->made[] = $id;
        return $id;
    }

    private function stateOf(int $id): ?string
    {
        return campaign_by_id($id)['status'] ?? null;
    }

    public function testGeneralDonationsSettingIsSavedFromTheList(): void
    {
        with_setting('donations_allow_general', '1', function () {
            $html = run_admin_page('admin/campaigns.php', [], ['method' => 'GET'])['body'];
            $this->assertStringContainsString('Общи дарения', $html);
            $this->assertMatchesRegularExpression('/id="allow_general" name="allow_general" value="1" checked/', $html);

            $r = run_admin_page('admin/campaigns.php', ['action' => 'general_donations']);
            $this->assertSame(302, $r['status']);
            $this->assertFalse(donation_general_allowed());
            $this->assertDoesNotMatchRegularExpression('/id="allow_general" name="allow_general" value="1" checked/',
                run_admin_page('admin/campaigns.php', [], ['method' => 'GET'])['body']);

            run_admin_page('admin/campaigns.php', ['action' => 'general_donations', 'allow_general' => '1']);
            $this->assertTrue(donation_general_allowed());

            $r = run_admin_page('admin/campaigns.php', ['action' => 'general_donations'], ['csrf' => false]);
            $this->assertSame(400, $r['status']);
            $this->assertTrue(donation_general_allowed(), 'no change without the token');
        });
    }

    public function testRecipientIsAskedOnlyWhenTheSiteHasSeveral(): void
    {
        $id = $this->campaign('С получател');
        $f  = tempnam(sys_get_temp_dir(), 'ext') . '.php';
        try {
            file_put_contents($f, '<?php return ["recipients" => ["foundation" => ["label_bg" => "Фондацията", "purpose_bg" => "П", "default" => true]]];');
            $html = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => $id], 'globals' => ['_om_site_extensions_file' => $f]])['body'];
            $this->assertStringNotContainsString('name="recipient"', $html);

            file_put_contents($f, '<?php return ["recipients" => [
                "foundation" => ["label_bg" => "Фондацията", "purpose_bg" => "П", "default" => true],
                "centre"     => ["label_bg" => "Центърът", "purpose_bg" => "П", "order_label" => "Център Пример"]]];');
            $html = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => $id], 'globals' => ['_om_site_extensions_file' => $f]])['body'];
            $this->assertStringContainsString('Получател на даренията', $html);
            $this->assertMatchesRegularExpression('/<option value="foundation" selected>/', $html);
            $this->assertStringContainsString('<option value="centre">Център Пример</option>', $html);

            $c = campaign_by_id($id);
            $post = ['action' => 'save', 'id' => $id, 'slug' => $c['slug'], 'title' => $c['title'], 'goal_eur' => '100', 'status' => 'active', 'recipient' => 'centre'];
            run_admin_page('admin/campaigns.php', $post, ['globals' => ['_om_site_extensions_file' => $f]]);
            $this->assertSame('centre', campaign_by_id($id)['recipient']);
            run_admin_page('admin/campaigns.php', ['recipient' => 'evil'] + $post, ['globals' => ['_om_site_extensions_file' => $f]]);
            $this->assertSame('foundation', campaign_by_id($id)['recipient'], 'not one of the site\'s recipients: the default');
        } finally {
            @unlink($f);
        }
    }

    public function testPostWithoutCsrfRejected(): void
    {
        $id = $this->campaign('Без токен');
        $r = run_admin_page('admin/campaigns.php', ['action' => 'bulk_status', 'ids' => [$id], 'status' => 'completed'], ['csrf' => false]);
        $this->assertSame(400, $r['status']);
        $this->assertSame('active', $this->stateOf($id));
    }

    public function testAuthorRoleDenied(): void
    {
        $this->campaign('Тайна кампания');
        $r = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'role' => 'author']);
        $this->assertStringNotContainsString('Тайна кампания', $r['body']);
        $r = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'role' => null]);
        $this->assertSame(302, $r['status']);
    }

    public function testBulkStatusUpdatesOnlySelected(): void
    {
        $a = $this->campaign('А');
        $b = $this->campaign('Б');
        $c = $this->campaign('В');
        run_admin_page('admin/campaigns.php', ['action' => 'bulk_status', 'ids' => [$a, $b], 'status' => 'completed']);
        $this->assertSame('completed', $this->stateOf($a));
        $this->assertSame('completed', $this->stateOf($b));
        $this->assertSame('active', $this->stateOf($c));
        run_admin_page('admin/campaigns.php', ['action' => 'bulk_status', 'ids' => [$a], 'status' => 'bogus']);
        $this->assertSame('completed', $this->stateOf($a));
    }

    public function testDeleteBlockedWhenOrdersTagged(): void
    {
        $id = $this->campaign('С дарения');
        get_pdo()->prepare("INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id)
                            VALUES (?, 'donation','confirmed','bg','Т','t@example.test','[]',5,0,5,'card','paid',?)")
            ->execute(['TA-' . bin2hex(random_bytes(4)), $id]);
        $this->orders[] = (int) get_pdo()->lastInsertId();

        $r = run_admin_page('admin/campaigns.php', ['action' => 'delete', 'id' => $id]);
        $this->assertNotNull(campaign_by_id($id), 'a campaign with donations is kept');
        $this->assertStringContainsString('Завършена', json_encode($r['flash'], JSON_UNESCAPED_UNICODE));

        $free = $this->campaign('Празна');
        run_admin_page('admin/campaigns.php', ['action' => 'delete', 'id' => $free]);
        $this->assertNull(campaign_by_id($free));
    }

    public function testSaveCreatesCampaignWithExpenses(): void
    {
        $slug = 'test-adm-new-' . bin2hex(random_bytes(3));
        $r = run_admin_page('admin/campaigns.php', [
            'action' => 'save', 'id' => '', 'slug' => $slug, 'title' => 'Летен лагер', 'title_en' => 'Summer camp',
            'text' => '<p>Текст</p>', 'text_en' => '', 'image' => '', 'goal_eur' => '1500', 'end_date' => '', 'status' => 'active',
            'type_id' => [''], 'type_key' => ['n0'], 'type_label' => ['Лагер'], 'type_label_en' => ['Camp'],
            'exp_date' => ['2026-11-01', '', '2026-11-03'], 'exp_type' => ['n0', '', 'n0'], 'exp_old' => ['', '', ''],
            'exp_label' => ['Автобус', '', 'Храна'], 'exp_label_en' => ['Bus', '', ''], 'exp_amount' => ['200', '', '45,50'],
        ]);
        $this->assertSame(302, $r['status']);
        $c = campaign_by_slug($slug);
        $this->assertNotNull($c);
        $this->assertSame('Летен лагер', $c['title']);
        $rows = campaign_public_expenses((int) $c['id']);
        $this->assertCount(2, $rows);
        $this->assertSame(45.5, $rows[1]['amount'], 'a decimal comma is read as a decimal point');
    }

    public function testSaveErrorKeepsInputAndShowsMessage(): void
    {
        $r = run_admin_page('admin/campaigns.php', [
            'action' => 'save', 'id' => '', 'slug' => 'Лош адрес', 'title' => 'Запазено заглавие', 'goal_eur' => '100', 'status' => 'draft',
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('role="alert"', $r['body']);
        $this->assertStringContainsString('малки латински букви', $r['body']);
        $this->assertStringContainsString('value="Запазено заглавие"', $r['body']);
    }

    public function testListFiltersAndShowsEffectiveStatus(): void
    {
        $this->campaign('Активна една', 'active');
        $this->campaign('Приключила една', 'completed');
        $this->campaign('Изтекла една', 'active', '2020-01-01');

        $all = run_admin_page('admin/campaigns.php', [], ['method' => 'GET'])['body'];
        $this->assertStringContainsString('Активна една', $all);
        $this->assertStringContainsString('Активна, но изтекла', $all);
        $this->assertStringContainsString('id="select-all"', $all);
        $this->assertStringContainsString('class="row-cb"', $all);

        $done = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['status' => 'completed']])['body'];
        $this->assertStringContainsString('Приключила една', $done);
        $this->assertStringNotContainsString('Активна една', $done);
    }

    public function testEditFormHasTinyMceTranslateAndPicker(): void
    {
        $id = $this->campaign('За редакция');
        $body = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => (string) $id]])['body'];
        $this->assertStringContainsString('value="За редакция"', $body);
        $this->assertStringContainsString('window._tinyBase', $body);
        $this->assertStringContainsString('data-translate-from="title"', $body);
        $this->assertStringContainsString('data-translate-from="text"', $body);
        $this->assertStringContainsString('openMediaPicker', $body);
    }

    public function testNavHasCampaignsEntry(): void
    {
        $this->assertContains('campaigns.php', modules_registry()['campaign']['admin_pages']);
        $this->assertStringContainsString("'/admin/campaigns.php'", (string) file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-nav.php'));
    }

    public function testBadExpenseRowStopsTheWholeSaveWithAMessage(): void
    {
        $slug = 'test-adm-new-' . bin2hex(random_bytes(3));
        $r = run_admin_page('admin/campaigns.php', [
            'action' => 'save', 'id' => '', 'slug' => $slug, 'title' => 'С грешен ред', 'goal_eur' => '100', 'status' => 'draft',
            'exp_date' => ['2026-02-31'], 'exp_label' => ['Наем'], 'exp_label_en' => [''], 'exp_amount' => ['10'],
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Разход, ред 1', $r['body']);
        $this->assertNull(campaign_by_slug($slug), 'nothing is half-saved');
    }

    public function testExpenseTypesSaveWithTheCampaign(): void
    {
        $id = $this->campaign('С видове разходи');
        $c  = campaign_by_id($id);
        $post = ['action' => 'save', 'id' => $id, 'slug' => $c['slug'], 'title' => $c['title'], 'goal_eur' => '100', 'status' => 'active',
                 'type_id' => ['', ''], 'type_label' => ['лична карта', 'глоба'], 'type_label_en' => ['ID card', 'fine']];
        $r = run_admin_page('admin/campaigns.php', $post);
        $this->assertSame(302, $r['status'], $r['body']);
        $types = campaign_expense_types(get_pdo(), $id);
        $this->assertSame(['лична карта', 'глоба'], array_column($types, 'label'));
        $this->assertSame(['ID card', 'fine'], array_column($types, 'label_en'));

        $body = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => (string) $id]])['body'];
        $this->assertStringContainsString('id="expense-types"', $body);
        $this->assertStringContainsString('value="лична карта"', $body);
        $this->assertStringContainsString('data-translate-from="typ0l"', $body);
        $this->assertStringNotContainsString('още няма видове разходи', $body);

        // A repeated name stops the whole save, with the row named.
        $post['type_label'] = ['глоба', 'Глоба'];
        $post['title'] = 'Друго заглавие';
        $r = run_admin_page('admin/campaigns.php', $post);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('вече го има', $r['body']);
        $this->assertSame('С видове разходи', campaign_by_id($id)['title']);
        $this->assertCount(2, campaign_expense_types(get_pdo(), $id));
    }

    public function testNewCampaignFormSaysTypesAreNeeded(): void
    {
        $body = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['new' => '1']])['body'];
        $this->assertStringContainsString('още няма видове разходи', $body);
        $this->assertStringContainsString('name="type_label[]"', $body);
    }
}
