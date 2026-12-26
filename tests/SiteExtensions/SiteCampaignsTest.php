<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** A site's own money on campaigns, its own lines in the monthly report, and campaigns-only recipients. */
#[Group('campaigns')]
final class SiteCampaignsTest extends TestCase
{
    private array $files = [];
    private array $made  = [];

    protected function tearDown(): void
    {
        unset($GLOBALS['_om_site_extensions_file'], $GLOBALS['_om_test_saved']);
        array_map('unlink', $this->files);
        foreach ($this->made as $id) {
            get_pdo()->prepare('DELETE FROM orders WHERE campaign_id = ? AND order_number LIKE "TX-%"')->execute([$id]);
            get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
        }
    }

    private function site(string $php): void
    {
        require_once dirname(__DIR__, 2) . '/includes/site_extensions.php';
        $f = tempnam(sys_get_temp_dir(), 'ngo_ext_') . '.php';
        file_put_contents($f, "<?php\nreturn [$php];\n");
        $this->files[] = $f;
        $GLOBALS['_om_site_extensions_file'] = $f;
    }

    private function campaign(): array
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign');
        require_once dirname(__DIR__, 2) . '/includes/campaigns.php';
        $id = campaign_save(['slug' => 'test-ext-' . bin2hex(random_bytes(4)), 'title' => 'Покрив', 'title_en' => 'Roof', 'goal_eur' => 1000, 'status' => 'active']);
        $this->made[] = $id;
        get_pdo()->prepare("INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id,created_at)
                            VALUES (?, 'donation','confirmed','bg','Т','t@example.test','[]',100,0,100,'card','paid',?,'2026-07-02 10:00:00')")->execute(['TX-' . bin2hex(random_bytes(4)), $id]);
        return campaign_by_id($id);
    }

    private const INCOME = "'campaigns' => ['note' => fn(array \$c, string \$lang) => '<p>бележка-' . \$lang . '</p>', 'kinds' => ['bazaar' => ['label_bg' => 'От базари', 'label_en' => 'From bazaars'], 'other' => ['label_bg' => 'Други дарения']],
        'income' => fn(array \$c) => [
            ['date' => '2026-07-05 12:00:00', 'name' => 'Базар', 'kind' => 'bazaar', 'amount' => 40.0, 'shared' => false],
            ['date' => '2026-07-01 00:00:00', 'name' => 'По-рано', 'kind' => 'bazaar', 'amount' => 5.0, 'shared' => false, 'undated' => true],
            ['date' => '2026-07-06 12:00:00', 'name' => 'Петър', 'kind' => 'other', 'amount' => 50.0],
            ['kind' => 'bazaar', 'amount' => 'x'],
        ]]";

    public function test_the_sites_money_counts_and_the_share_applies_only_where_it_says(): void
    {
        $c = $this->campaign(); $id = (int) $c['id'];
        $this->site(self::INCOME);
        with_setting('campaign_retention_from', '', fn () => with_setting('campaign_retention_pct', '10', function () use ($id): void {
            $this->assertSame(['gross' => 150.0, 'kept' => 15.0, 'extra' => 45.0], campaign_money($id));
            $this->assertSame(180.0, campaign_raised($id));
            $months = campaign_income_months(campaign_donation_list($id));
            $this->assertSame(['2026-07', ''], array_column($months, 'month'), 'the undated money goes last');
            $this->assertSame([150.0, ['bazaar' => 40.0]], [$months[0]['donations'], $months[0]['extra']]);
            $this->assertSame('От базари', campaign_donation_kind_label('bazaar'));
            $this->assertSame('Други дарения', site_campaign_kind_label('other', 'en'), 'no English name: the Bulgarian one');
            $r = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => $id], 'globals' => ['_om_site_extensions_file' => $GLOBALS['_om_site_extensions_file']]]);
            $this->assertStringContainsString('От базари', $r['body']);
        }));
    }

    #[RunInSeparateProcess]
    public function test_the_campaign_page_lists_it_apart_from_the_donations(): void
    {
        $campaign = $this->campaign();
        $this->site(self::INCOME);
        with_setting('campaign_retention_from', '', fn () => with_setting('campaign_retention_pct', '10', function () use ($campaign): void {
            $html = $this->page($campaign);
            foreach (['<p>бележка-bg</p>', 'От базари', 'За целия период', 'Общо дарения', 'За дейността на организацията', '−' . format_eur(15.0), format_eur(180.0)] as $t) {
                $this->assertStringContainsString($t, $html, $t);
            }
        }));
    }

    private function page(array $campaign): string
    {
        $_SERVER['REQUEST_URI']    = '/kampanii/' . $campaign['slug'] . '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            require $_SERVER['DOCUMENT_ROOT'] . '/kampanii/index.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function test_a_failing_function_adds_nothing(): void
    {
        $c = $this->campaign();
        $this->site("'campaigns' => ['income' => function () { throw new RuntimeException('x'); }, 'form' => fn() => throw new RuntimeException('x'), 'note' => fn() => throw new RuntimeException('x')], 'report_rows' => 'no_such_function'");
        $this->assertSame(100.0, campaign_raised_gross((int) $c['id']));
        $this->assertSame('', site_campaign_form($c));
        $this->assertSame('', site_campaign_note($c, 'bg'));
        $this->assertSame([], site_report_rows(2026, 7));
    }

    public function test_the_sites_own_card_is_shown_checked_and_saved(): void
    {
        $c = $this->campaign();
        $log = tempnam(sys_get_temp_dir(), 'ngo_saved_');
        $this->files[] = $log;
        $this->site("'campaigns' => [
            'form'  => fn(array \$c, array \$post) => '<div><input name=\"x_price\" value=\"' . h(\$post['x_price'] ?? '') . '\"></div>',
            'check' => function (array \$post) { if (!is_numeric(\$post['x_price'] ?? null)) throw new InvalidArgumentException('Цената трябва да е число.'); return (float) \$post['x_price']; },
            'save'  => fn(int \$id, \$v) => file_put_contents(" . var_export($log, true) . ", \"\$id:\$v\"),
        ]");
        $post = ['action' => 'save', 'id' => $c['id'], 'title' => 'Сменено', 'slug' => $c['slug'], 'goal_eur' => '1000', 'status' => 'active'];
        $opts = ['globals' => ['_om_site_extensions_file' => $GLOBALS['_om_site_extensions_file']]];
        $r = run_admin_page('admin/campaigns.php', $post + ['x_price' => 'много'], $opts);
        $this->assertStringContainsString('Цената трябва да е число.', $r['body']);
        $this->assertStringContainsString('name="x_price" value="много"', $r['body']);
        $this->assertSame('Покрив', campaign_by_id((int) $c['id'])['title'], 'nothing is saved when the site refuses');
        $r = run_admin_page('admin/campaigns.php', $post + ['x_price' => '2.5'], $opts);
        $this->assertSame(302, $r['status'], $r['body']);
        $this->assertSame($c['id'] . ':2.5', file_get_contents($log));
    }

    public function test_report_lines_of_the_sites_own_join_the_monthly_report(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        require_once dirname(__DIR__, 2) . '/includes/reports/monthly-orders.php';
        $this->site("'report_rows' => fn(int \$y, int \$m) => [
            ['date' => sprintf('%04d-%02d-03', \$y, \$m), 'label' => 'Базар', 'amount' => 120], ['label' => 'без дата', 'amount' => 1]]");
        $rows = array_values(array_filter(monthly_report_rows(2019, 3), fn($r) => $r['label'] === 'Базар'));
        $this->assertCount(1, $rows);
        $this->assertSame(['2019-03-03', 120.0, 'Платена'], [$rows[0]['date'], $rows[0]['amount'], $rows[0]['status']]);
    }

    public function test_a_campaigns_only_recipient_is_not_offered_for_a_general_donation(): void
    {
        $this->site("'recipients' => ['org' => ['label_bg' => 'Ние', 'label_en' => 'Us', 'purpose_bg' => 'За нас', 'purpose_en' => 'For us', 'default' => true], 'centre' => ['label_bg' => 'Център', 'label_en' => 'Centre', 'purpose_bg' => 'За центъра', 'purpose_en' => 'For the centre', 'campaigns_only' => true]]");
        $this->assertSame(['org', 'centre'], array_keys(donation_recipients()), 'still a recipient everywhere else');
        $this->assertSame(['org'], array_keys(donation_recipients_offered()));
        $this->assertSame('org', donation_recipient_offered_clean('centre'), 'a forged choice falls back to the default');
        $lang = 'bg';
        ob_start();
        require dirname(__DIR__, 2) . '/templates/donation-recipients.php';
        $this->assertSame('', trim((string) ob_get_clean()), 'one recipient left: nothing to ask');
    }
}
