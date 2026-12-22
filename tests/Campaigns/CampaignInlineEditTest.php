<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Edit mode on a campaign's page (/kampanii/<slug>/): the title and text are typed
 * on the page and saved by admin/inline-save.php, section "campaign:<id>", to the
 * same row Админ → Кампании edits. Everything else on the campaign stays in the admin.
 */
#[Group('db')]
#[Group('campaigns')]
final class CampaignInlineEditTest extends TestCase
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
        foreach ($this->made as $id) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(array $over = []): array
    {
        $id = campaign_save(array_merge([
            'slug' => 'test-inline-' . bin2hex(random_bytes(4)), 'title' => 'Нов покрив', 'title_en' => 'A new roof',
            'text' => '<p>Помогни ни.</p>', 'text_en' => '<p>Help us.</p>', 'goal_eur' => 2000, 'status' => 'active',
        ], $over));
        $this->made[] = $id;
        return campaign_by_id($id);
    }

    private function save(int $id, array $fields, array $opts = []): array
    {
        $r = run_admin_page('admin/inline-save.php', [], $opts + ['json' => ['section' => 'campaign:' . $id, 'fields' => $fields]]);
        return json_decode(trim($r['body']), true) ?? [];
    }

    // ── The page ─────────────────────────────────────────────────────────────

    #[RunInSeparateProcess]
    public function test_the_title_and_text_are_editable_and_the_rest_points_to_the_admin(): void
    {
        $c = $this->campaign(['image' => '/uploads/roof.jpg']);
        $_SERVER['REQUEST_URI']    = '/kampanii/' . $c['slug'] . '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $lang = 'bg';
        global $_path_map_bg_to_en;
        ob_start();
        try { require $_SERVER['DOCUMENT_ROOT'] . '/kampanii/index.php'; } finally { $html = (string) ob_get_clean(); }

        $sec = 'data-cms-section="campaign:' . $c['id'] . '"';
        $this->assertMatchesRegularExpression('/<h1[^>]*' . preg_quote($sec, '/') . ' data-cms-field="title" data-cms-type="text"[^>]*>Нов покрив<\/h1>/', $html);
        $this->assertMatchesRegularExpression('/<div class="rich-text"[^>]*? ' . preg_quote($sec, '/') . ' data-cms-field="text" data-cms-type="richtext"[^>]*><p>Помогни ни\.<\/p><\/div>/', $html);

        // Photo, progress box and expenses: "change in Админ → Кампании", with this campaign's edit link.
        $admin = 'data-cms-admin="Кампании" data-cms-admin-url="/admin/campaigns.php?edit=' . $c['id'] . '"';
        $this->assertSame(4, substr_count($html, $admin), 'photo, progress, money in and expenses each point to the admin');
        // The whole article no longer does — that kept the title and text from being edited.
        $this->assertDoesNotMatchRegularExpression('/<article[^>]*data-cms-admin/', $html);
    }

    // ── Saving ───────────────────────────────────────────────────────────────

    public function test_saves_title_and_text_in_both_languages_and_nothing_else(): void
    {
        $c = $this->campaign(['image' => '/uploads/roof.jpg']);
        $r = $this->save((int) $c['id'], [
            'title' => ['bg' => 'Нов&nbsp;покрив <b>за</b> къщата', 'en' => 'A roof &amp; walls'],
            'text'  => ['bg' => '<p>Ново <span style="font-size:18pt">описание</span>.</p>', 'en' => '<p>New text.</p>'],
        ]);
        $this->assertSame(['ok' => true], $r);

        $after = campaign_by_id((int) $c['id']);
        $this->assertSame('Нов покрив за къщата', $after['title'], 'the title is stored as plain text');
        $this->assertSame('A roof & walls', $after['title_en']);
        $this->assertSame('<p>Ново <span style="font-size:18pt">описание</span>.</p>', $after['text'], 'formatting the admin editor makes is kept');
        $this->assertSame('<p>New text.</p>', $after['text_en']);
        foreach (['slug', 'image', 'goal_eur', 'status', 'end_date'] as $k) {
            $this->assertSame($c[$k], $after[$k], "$k is only changed in the admin");
        }
    }

    public function test_a_language_or_field_not_sent_keeps_its_text(): void
    {
        $c = $this->campaign();
        $this->assertSame(['ok' => true], $this->save((int) $c['id'], ['text' => ['en' => '<p>Only EN.</p>']]));
        $after = campaign_by_id((int) $c['id']);
        $this->assertSame(['Нов покрив', 'A new roof', '<p>Помогни ни.</p>', '<p>Only EN.</p>'],
            [$after['title'], $after['title_en'], $after['text'], $after['text_en']]);
    }

    public function test_an_empty_bg_title_is_refused_with_a_message(): void
    {
        $c = $this->campaign();
        $r = $this->save((int) $c['id'], ['title' => ['bg' => '  <br> ', 'en' => 'X'], 'text' => ['bg' => '<p>Нов.</p>']]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('заглавието', $r['error']);
        $after = campaign_by_id((int) $c['id']);
        $this->assertSame(['Нов покрив', 'A new roof', '<p>Помогни ни.</p>'], [$after['title'], $after['title_en'], $after['text']], 'nothing is saved');
    }

    public function test_a_too_long_title_is_refused(): void
    {
        $c = $this->campaign();
        $r = $this->save((int) $c['id'], ['title' => ['bg' => str_repeat('я', 201)]]);
        $this->assertFalse($r['ok']);
        $this->assertSame('Нов покрив', campaign_by_id((int) $c['id'])['title']);
    }

    public function test_a_deleted_campaign_says_so(): void
    {
        $c = $this->campaign();
        get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$c['id']]);
        $r = $this->save((int) $c['id'], ['title' => ['bg' => 'Нещо']]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('не е намерена', $r['error']);
    }

    public function test_unknown_fields_change_nothing(): void
    {
        $c = $this->campaign();
        $r = $this->save((int) $c['id'], ['goal_eur' => ['bg' => '1'], 'slug' => ['bg' => 'hacked']]);
        $this->assertFalse($r['ok']);
        $after = campaign_by_id((int) $c['id']);
        $this->assertSame([$c['slug'], $c['goal_eur']], [$after['slug'], $after['goal_eur']]);
    }

    public function test_only_an_admin_may_save(): void
    {
        $c = $this->campaign();
        $this->assertSame('unauthorized', $this->save((int) $c['id'], ['title' => ['bg' => 'А']], ['role' => null])['error'] ?? null);
        $this->assertSame('forbidden', $this->save((int) $c['id'], ['title' => ['bg' => 'А']], ['role' => 'author'])['error'] ?? null);
        $this->assertSame('csrf', $this->save((int) $c['id'], ['title' => ['bg' => 'А']], ['csrf' => false])['error'] ?? null);
        $this->assertSame('Нов покрив', campaign_by_id((int) $c['id'])['title']);
    }
}
