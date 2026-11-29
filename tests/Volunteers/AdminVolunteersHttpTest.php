<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Admin → Доброволци (admin/volunteers.php), run for real per request. */
#[Group('volunteers')]
final class AdminVolunteersHttpTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $saved = [];

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteers.php';
        require_once __DIR__ . '/volunteers_test_helpers.php';
        if (!test_db_available()) return;
        self::$pdo = get_pdo();
        try {
            self::$pdo->query('SELECT 1 FROM volunteer_expenses LIMIT 1');
        } catch (PDOException) {
            self::$pdo = null;
            return;
        }
        foreach (['volunteers_guide_bg', 'volunteers_guide_en', 'volunteers_case_limit'] as $k) {
            self::$saved[$k] = setting_is_set($k) ? setting_get($k) : null;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        $ids = self::$pdo->query("SELECT id FROM volunteers WHERE email LIKE '%@admin-test.local'")->fetchAll(PDO::FETCH_COLUMN);
        volunteers_test_cleanup(self::$pdo, $ids);
        foreach (self::$saved as $k => $v) {
            if ($v === null) setting_delete($k); else setting_set($k, $v);
        }
    }

    protected function setUp(): void
    {
        if (!self::$pdo) $this->markTestSkipped('Volunteers tables not available');
        skip_unless_modules_on('volunteers');
    }

    private function errors(array $r): array
    {
        return array_values(array_filter($r['flash'], fn($f) => ($f['type'] ?? '') === 'error'));
    }

    private function make(): array
    {
        return volunteer_create(self::$pdo, 'Админ Тест', 'a' . bin2hex(random_bytes(3)) . '@admin-test.local', '0888');
    }

    public function test_requires_admin(): void
    {
        $this->assertSame(302, run_admin_page('admin/volunteers.php', [], ['method' => 'GET', 'role' => null])['status']);
        $this->assertSame(403, run_admin_page('admin/volunteers.php', [], ['method' => 'GET', 'role' => 'author'])['status']);
        $this->assertSame(200, run_admin_page('admin/volunteers.php', [], ['method' => 'GET'])['status']);
    }

    public function test_create_volunteer_shows_link(): void
    {
        $email = 'new' . bin2hex(random_bytes(3)) . '@admin-test.local';
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_volunteer', 'name' => 'Нова Доброволка', 'email' => $email, 'phone' => '0899']);
        $this->assertSame(302, $r['status'], $r['body']);
        $row = self::$pdo->query('SELECT * FROM volunteers WHERE email = ' . self::$pdo->quote($email))->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('Нова Доброволка', $row['name']);

        $list = run_admin_page('admin/volunteers.php', [], ['method' => 'GET']);
        $this->assertStringContainsString(h(volunteer_link_url(volunteer_link_token($row)), ), $list['body']);
        $this->assertStringContainsString('Копирай линка', $list['body']);
    }

    public function test_create_volunteer_needs_name_and_valid_email(): void
    {
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_volunteer', 'name' => '', 'email' => 'no-at-sign', 'phone' => '']);
        $this->assertSame(302, $r['status']);
        $this->assertNotEmpty($this->errors($r), 'a visible error');
    }

    public function test_regenerate_invalidates_old(): void
    {
        $v = $this->make();
        $r = run_admin_page('admin/volunteers.php', ['action' => 'new_link', 'volunteer_id' => (string) $v['id']]);
        $this->assertSame(302, $r['status']);
        $this->assertNull(volunteer_by_token(self::$pdo, $v['token']));
    }

    public function test_deactivate_and_reactivate(): void
    {
        $v = $this->make();
        run_admin_page('admin/volunteers.php', ['action' => 'set_active', 'volunteer_id' => (string) $v['id'], 'active' => '0']);
        $this->assertNull(volunteer_by_token(self::$pdo, $v['token']));
        run_admin_page('admin/volunteers.php', ['action' => 'set_active', 'volunteer_id' => (string) $v['id'], 'active' => '1']);
        $this->assertNotNull(volunteer_by_token(self::$pdo, $v['token']));
    }

    public function test_add_case_with_limit(): void
    {
        $v = $this->make();
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_case', 'display_name' => 'Петър П.', 'volunteer_id' => (string) $v['id'], 'limit_eur' => '120,50']);
        $this->assertSame(302, $r['status'], $r['body']);
        $case = self::$pdo->query('SELECT * FROM volunteer_cases WHERE volunteer_id = ' . $v['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Петър П.', $case['display_name']);
        $this->assertSame('120.50', $case['limit_eur']);
        $this->assertStringContainsString('Петър П.', run_admin_page('admin/volunteers.php', [], ['method' => 'GET'])['body']);
    }

    public function test_guide_email_can_be_left_out(): void
    {
        $form = run_admin_page('admin/volunteers.php', [], ['method' => 'GET'])['body'];
        $this->assertMatchesRegularExpression('/<input[^>]*type="checkbox"[^>]*name="send_guide"[^>]*checked/', $form, 'on by default');

        $v = $this->make();
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_case', 'display_name' => 'Без Гайд', 'volunteer_id' => (string) $v['id'], 'limit_eur' => '']);
        $msg = implode(' ', array_column($r['flash'], 'message'));
        $this->assertStringContainsString('Без Гайд', $msg);
        $this->assertStringContainsString('не изпратихме гайда', $msg);
        $this->assertStringNotContainsString('не беше изпратен', $msg, 'no email was even tried');
    }

    public function test_guide_email_is_tried_when_ticked(): void
    {
        $v = $this->make();
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_case', 'display_name' => 'С Гайд', 'volunteer_id' => (string) $v['id'], 'limit_eur' => '', 'send_guide' => '1']);
        $msg = implode(' ', array_column($r['flash'], 'message'));
        $this->assertStringContainsString('Гайдът не беше изпратен', $msg, 'tried; mail is off in tests');
    }

    public function test_add_case_rejects_unknown_volunteer(): void
    {
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_case', 'display_name' => 'X Y.', 'volunteer_id' => '999999999', 'limit_eur' => '']);
        $this->assertNotEmpty($this->errors($r), 'a visible error');
    }

    public function test_close_case_hides_it_from_the_volunteer(): void
    {
        $v = $this->make();
        $case = volunteer_case_create(self::$pdo, 'Затваря Се', $v['id']);
        run_admin_page('admin/volunteers.php', ['action' => 'close_case', 'case_id' => (string) $case]);
        $this->assertSame([], volunteer_cases_for(self::$pdo, $v['id']));
    }

    public function test_guide_and_limit_saved_and_en_has_translate_hook(): void
    {
        $r = run_admin_page('admin/volunteers.php', ['action' => 'save_settings', 'guide_bg' => '<p>Гайд {{ime}}</p>', 'guide_en' => '<p>Guide {{ime}}</p>', 'case_limit' => '175']);
        $this->assertSame(302, $r['status']);
        $this->assertSame('<p>Гайд {{ime}}</p>', setting_get('volunteers_guide_bg'));
        $this->assertSame('175', setting_get('volunteers_case_limit'));
        $page = run_admin_page('admin/volunteers.php', [], ['method' => 'GET'])['body'];
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="guide_en"[^>]*data-translate-from="guide_bg"/', $page);
        $this->assertStringContainsString('tinymce.init', $page);
    }

    /** TinyMCE copies a textarea's inline display onto its own box, and the text area then collapses to 0 px. */
    public function test_guide_editors_have_no_inline_display(): void
    {
        $page = run_admin_page('admin/volunteers.php', [], ['method' => 'GET'])['body'];
        $this->assertSame(2, preg_match_all('/<textarea[^>]*name="guide_(bg|en)"[^>]*>/', $page, $m));
        foreach ($m[0] as $tag) $this->assertStringNotContainsString('display:', $tag);
    }

    public function test_bad_limit_rejected(): void
    {
        setting_set('volunteers_case_limit', '150');
        $r = run_admin_page('admin/volunteers.php', ['action' => 'save_settings', 'guide_bg' => '', 'guide_en' => '', 'case_limit' => '-5']);
        $this->assertNotEmpty($this->errors($r), 'a visible error');
        $this->assertSame('150', setting_get('volunteers_case_limit'));
    }

    public function test_csrf_required(): void
    {
        $email = 'csrf' . bin2hex(random_bytes(3)) . '@admin-test.local';
        $r = run_admin_page('admin/volunteers.php', ['action' => 'add_volunteer', 'name' => 'X', 'email' => $email], ['csrf' => false]);
        $this->assertSame(400, $r['status']);
        $this->assertFalse(self::$pdo->query('SELECT id FROM volunteers WHERE email = ' . self::$pdo->quote($email))->fetchColumn());
    }

    public function test_guide_email_has_name_link_and_remaining(): void
    {
        $mail = volunteer_guide_email('Мария Тестова', 'Петър П.', 'https://x.test/dobrovolci/?k=abc', 150.0, '<p>За {{ime}}: {{link}} — {{ostatak}}</p>');
        $this->assertStringContainsString('Петър П.', $mail['subject']);
        $this->assertStringContainsString('Здравей, Мария!', $mail['body']);
        $this->assertStringContainsString('За Петър П.: https://x.test/dobrovolci/?k=abc — €150.00', $mail['body']);
    }
}
