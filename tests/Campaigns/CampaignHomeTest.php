<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** The homepage's campaign block: one card per open campaign, the old single block as a fallback. */
#[Group('db')]
#[Group('campaigns')]
final class CampaignHomeTest extends TestCase
{
    private array $made = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/home.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/home_render.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->made as $id) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(string $title, string $status, ?string $end = null): int
    {
        $id = campaign_save(['slug' => 'test-home-' . bin2hex(random_bytes(4)), 'title' => $title, 'title_en' => "$title EN",
                             'goal_eur' => 100, 'status' => $status, 'end_date' => $end]);
        $this->made[] = $id;
        return $id;
    }

    private function renderBlock(array $ctx, string $lang = 'bg'): string
    {
        $s = ['type' => 'campaign', 'visible' => true, 'fields' => []];
        $f = []; $sid = 'campaign'; $show_admin = false;
        ob_start();
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/home/campaign.php';
        return (string) ob_get_clean();
    }

    public function testContextHoldsOnlyOpenCampaigns(): void
    {
        $open  = $this->campaign('Отворена', 'active');
        $done  = $this->campaign('Приключила', 'completed');
        $late  = $this->campaign('Изтекла', 'active', '2020-01-01');
        $draft = $this->campaign('Чернова', 'draft');
        $ctx = home_context(['sections' => [['type' => 'campaign', 'visible' => true, 'fields' => []]]], 'bg');
        $ids = array_map(fn($c) => (int) $c['id'], $ctx['campaigns']);
        $this->assertContains($open, $ids);
        foreach ([$done, $late, $draft] as $hidden) $this->assertNotContains($hidden, $ids);
        $this->assertArrayHasKey('raised', $ctx['campaigns'][array_search($open, $ids, true)]);
    }

    public function testHomeShowsCardPerOpenCampaign(): void
    {
        $a = campaign_by_id($this->campaign('Покрив', 'active')) + ['raised' => 25.0];
        $b = campaign_by_id($this->campaign('Лагер', 'active')) + ['raised' => 0.0];
        $html = $this->renderBlock(['campaigns' => [$a, $b], 'campaign' => [], 'campaign_url' => '']);
        $this->assertStringContainsString('href="/kampanii/' . $a['slug'] . '/"', $html);
        $this->assertStringContainsString('href="/kampanii/' . $b['slug'] . '/"', $html);
        $this->assertSame(2, substr_count($html, '<div aria-hidden="true" style="height:.5rem'), 'one bar per card (decorative inside the link)');
        $this->assertStringContainsString('25%', $html);
        $this->assertStringContainsString('href="/kampanii/"', $html, 'a link to all campaigns');
        $en = $this->renderBlock(['campaigns' => [$a], 'campaign' => [], 'campaign_url' => ''], 'en');
        $this->assertStringContainsString('href="/en/campaigns/' . $a['slug'] . '/"', $en);
        $this->assertStringContainsString('Покрив EN', $en);
    }

    public function testHomeFallsBackToTheOldBlockAndOtherwiseShowsNothing(): void
    {
        $old = $this->renderBlock(['campaigns' => [], 'campaign' => ['title' => 'Старата кампания'], 'campaign_url' => 'https://example.test/campaign/']);
        $this->assertStringContainsString('Старата кампания', $old);
        $this->assertSame('', trim($this->renderBlock(['campaigns' => [], 'campaign' => [], 'campaign_url' => ''])));
    }
}
