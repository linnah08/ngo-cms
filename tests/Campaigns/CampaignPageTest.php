<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The public campaign pages: /kampanii/ (list), /kampanii/<slug>/ and the EN
 * pair /en/campaigns/... Each test renders in its own process (the page sends
 * headers and may exit) and cleans up the rows it made.
 */
#[Group('db')]
#[Group('campaigns')]
final class CampaignPageTest extends TestCase
{
    private array $made = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
    }

    protected function tearDown(): void
    {
        if (!test_db_available()) return;
        foreach ($this->made as $id) {
            get_pdo()->prepare('DELETE FROM orders WHERE campaign_id = ? AND order_number LIKE "TP-%"')->execute([$id]);
            get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
        }
    }

    private function campaign(array $over = []): array
    {
        $id = campaign_save(array_merge([
            'slug' => 'test-page-' . bin2hex(random_bytes(4)), 'title' => 'Нов покрив', 'title_en' => 'A new roof',
            'text' => '<p>Помогни ни.</p>', 'text_en' => '<p>Help us.</p>', 'goal_eur' => 2000, 'status' => 'active',
        ], $over));
        $this->made[] = $id;
        return campaign_by_id($id);
    }

    private function render(string $uri, string $lang): array
    {
        $_SERVER['REQUEST_URI']    = $uri;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        global $_path_map_bg_to_en;
        ob_start();
        try {
            require $_SERVER['DOCUMENT_ROOT'] . ($lang === 'en' ? '/en/campaigns/index.php' : '/kampanii/index.php');
        } finally {
            $html = (string) ob_get_clean();
        }
        return [$html, http_response_code() ?: 200];
    }

    #[RunInSeparateProcess]
    public function testDraftIs404(): void
    {
        $c = $this->campaign(['status' => 'draft']);
        [, $code] = $this->render('/kampanii/' . $c['slug'] . '/', 'bg');
        $this->assertSame(404, $code);
    }

    #[RunInSeparateProcess]
    public function testMoneyInByMonthShowsNoDonorName(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaign_bank_donations.php';
        $c   = $this->campaign();
        $ins = get_pdo()->prepare("INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,invoice_data,campaign_id,created_at)
                            VALUES (?, 'donation','confirmed','bg','Тайна Дарителка','secret@example.test','[]',?,0,?,'bank_transfer','paid',?,?,'2026-11-05 12:00:00')");
        foreach ([[40, 'ACME <b>'], [60, '']] as [$eur, $public]) {
            $ins->execute(['TP-' . bin2hex(random_bytes(4)), $eur, $eur,
                json_encode(['manual_entry' => true, 'note' => 'тайна бележка'] + ($public !== '' ? ['public_name' => $public] : [])), $c['id']]);
        }
        [$html] = $this->render('/kampanii/' . $c['slug'] . '/', 'bg');
        $this->assertStringContainsString('Виж откъде дойдоха парите', $html);
        $this->assertStringContainsString('Ноември 2026', $html);
        $this->assertStringContainsString(h(format_eur(100)), $html);
        $this->assertStringContainsString('ACME &lt;b&gt;', $html);
        foreach (['Тайна', 'secret@', 'тайна бележка'] as $private) $this->assertStringNotContainsString($private, $html);
    }

    #[RunInSeparateProcess]
    public function testMoneyInIsInEnglishToo(): void
    {
        $c = $this->campaign();
        [$html] = $this->render('/en/campaigns/' . $c['slug'] . '/', 'en');
        $this->assertStringContainsString('See where the money came from', $html);
        $this->assertStringContainsString('No donations yet.', $html);
    }

    #[RunInSeparateProcess]
    public function testUnknownSlugIs404(): void
    {
        [, $code] = $this->render('/kampanii/no-such-campaign-zz/', 'bg');
        $this->assertSame(404, $code);
    }

    #[RunInSeparateProcess]
    public function testOpenHasDonateLinkWithSlugAndProgress(): void
    {
        $c = $this->campaign();
        get_pdo()->prepare("INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id)
                            VALUES (?, 'donation','confirmed','bg','Т','t@example.test','[]',500,0,500,'card','paid',?)")
            ->execute(['TP-' . bin2hex(random_bytes(4)), $c['id']]);
        [$html, $code] = $this->render('/kampanii/' . $c['slug'] . '/', 'bg');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('Нов покрив', $html);
        $this->assertStringContainsString('href="/donation/?campaign=' . $c['slug'] . '"', $html);
        $this->assertMatchesRegularExpression('/role="progressbar"[^>]*aria-valuenow="25"/', $html);
        $this->assertStringContainsString('500.00 €', $html);
        $this->assertStringContainsString('2 000.00 €', $html);
    }

    #[RunInSeparateProcess]
    public function testCompletedHasNoDonateButton(): void
    {
        $c = $this->campaign(['status' => 'completed']);
        [$html, $code] = $this->render('/kampanii/' . $c['slug'] . '/', 'bg');
        $this->assertSame(200, $code);
        $this->assertStringNotContainsString('/donation/?campaign=', $html);
        $this->assertStringContainsString('Завършена', $html);
    }

    #[RunInSeparateProcess]
    public function testEmptyExpensesMessage(): void
    {
        $c = $this->campaign();
        [$html] = $this->render('/kampanii/' . $c['slug'] . '/', 'bg');
        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('Все още няма разходи', $html);
    }

    #[RunInSeparateProcess]
    public function testExpensesListedWithTotalAndNoPrivateText(): void
    {
        $c = $this->campaign();
        campaign_expenses_replace((int) $c['id'], [
            ['date' => '2026-11-02', 'label' => 'Керемиди', 'label_en' => 'Roof tiles', 'amount' => 300],
            ['date' => '2026-11-09', 'label' => 'Майстор', 'label_en' => '', 'amount' => 120.5],
        ]);
        [$html] = $this->render('/kampanii/' . $c['slug'] . '/', 'bg');
        $this->assertStringContainsString('Керемиди', $html);
        $this->assertStringContainsString('420.50 €', $html);
        $this->assertStringContainsString('02.11.2026', $html);
    }

    #[RunInSeparateProcess]
    public function testEnPageUsesEnTitles(): void
    {
        $c = $this->campaign();
        [$html, $code] = $this->render('/en/campaigns/' . $c['slug'] . '/', 'en');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('A new roof', $html);
        $this->assertStringContainsString('Help us.', $html);
        $this->assertStringContainsString('href="/en/donation/?campaign=' . $c['slug'] . '"', $html);
        $this->assertStringContainsString('No expenses yet', $html);
    }

    #[RunInSeparateProcess]
    public function testListShowsOpenBeforeCompletedAndHidesDrafts(): void
    {
        $done  = $this->campaign(['status' => 'completed', 'title' => 'Стара кампания']);
        $open  = $this->campaign(['title' => 'Отворена кампания']);
        $draft = $this->campaign(['status' => 'draft', 'title' => 'Чернова кампания']);
        [$html, $code] = $this->render('/kampanii/', 'bg');
        $this->assertSame(200, $code);
        $this->assertStringNotContainsString('Чернова кампания', $html);
        $this->assertLessThan(strpos($html, 'Стара кампания'), strpos($html, 'Отворена кампания'));
        $this->assertStringContainsString('href="/kampanii/' . $open['slug'] . '/"', $html);
    }

    public function testRoutingSitemapAndModulePaths(): void
    {
        $root = $_SERVER['DOCUMENT_ROOT'];
        $ht = (string) file_get_contents("$root/.htaccess");
        $this->assertStringContainsString('RewriteRule ^kampanii/([^/]+)/?$ /kampanii/index.php [L,QSA]', $ht);
        $this->assertStringContainsString('RewriteRule ^en/campaigns/([^/]+)/?$ /en/campaigns/index.php [L,QSA]', $ht);
        $this->assertStringContainsString('campaigns_all(', (string) file_get_contents("$root/sitemap.php"));
        $paths = modules_registry()['campaign']['public_paths'];
        $this->assertContains('/kampanii/', $paths);
        $this->assertContains('/en/campaigns/', $paths);
    }
}
