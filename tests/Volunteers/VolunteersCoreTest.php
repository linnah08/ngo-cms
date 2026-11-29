<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Volunteers module — includes/volunteers.php against the real schema.
 * Everything a test creates is removed in tearDownAfterClass.
 */
#[Group('volunteers')]
#[Group('db')]
final class VolunteersCoreTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $volunteer_ids = [];
    private static ?int $sequence_before = null;
    private static ?string $limit_before = null;

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteers.php';
        require_once __DIR__ . '/volunteers_test_helpers.php';
        if (!test_db_available()) return;
        self::$pdo = get_pdo();
        try {
            self::$pdo->query('SELECT 1 FROM volunteer_expenses LIMIT 1');
        } catch (PDOException) {
            self::$pdo = null; // migration 054 not applied on this DB
            return;
        }
        $seq = self::$pdo->query("SELECT last_number FROM document_sequences WHERE type = 'volunteer_expense_report'")->fetchColumn();
        self::$sequence_before = $seq === false ? null : (int) $seq;
        self::$limit_before = setting_is_set('volunteers_case_limit') ? setting_get('volunteers_case_limit') : null;
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        volunteers_test_cleanup(self::$pdo, self::$volunteer_ids);
        if (self::$sequence_before === null) {
            self::$pdo->exec("DELETE FROM document_sequences WHERE type = 'volunteer_expense_report'");
        } else {
            self::$pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'volunteer_expense_report'")
                ->execute([self::$sequence_before]);
        }
        if (self::$limit_before === null) setting_delete('volunteers_case_limit');
        else setting_set('volunteers_case_limit', self::$limit_before);
    }

    private function pdo(): PDO
    {
        if (!self::$pdo) $this->markTestSkipped('Volunteers tables not available');
        return self::$pdo;
    }

    private function volunteer(): array
    {
        $v = volunteer_create($this->pdo(), 'Тест Доброволец', 'vol' . bin2hex(random_bytes(3)) . '@test.local', '0888000000');
        self::$volunteer_ids[] = $v['id'];
        return $v;
    }

    public function test_token_round_trip(): void
    {
        $v = $this->volunteer();
        $this->assertSame(64, strlen($v['token']));
        $found = volunteer_by_token($this->pdo(), $v['token']);
        $this->assertNotNull($found);
        $this->assertSame($v['id'], (int) $found['id']);
        $stored = $this->pdo()->query('SELECT token_hash FROM volunteers WHERE id = ' . $v['id'])->fetchColumn();
        $this->assertSame(hash('sha256', $v['token']), $stored);
        $this->assertNotSame($v['token'], $stored);
    }

    public function test_link_token_kept_encrypted_for_the_admin(): void
    {
        $v = $this->volunteer();
        $row = $this->pdo()->query('SELECT * FROM volunteers WHERE id = ' . $v['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString($v['token'], (string) $row['token_enc']);
        $this->assertSame($v['token'], volunteer_link_token($row));
        $new = volunteer_regenerate_token($this->pdo(), $v['id']);
        $row = $this->pdo()->query('SELECT * FROM volunteers WHERE id = ' . $v['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($new, volunteer_link_token($row));
    }

    public function test_link_token_of_tampered_row_is_null(): void
    {
        $this->assertNull(volunteer_link_token(['token_enc' => base64_encode(random_bytes(40)), 'token_hash' => str_repeat('a', 64)]));
        $this->assertNull(volunteer_link_token(['token_enc' => null, 'token_hash' => str_repeat('a', 64)]));
    }

    public function test_regenerate_revokes_old_token(): void
    {
        $v = $this->volunteer();
        $new = volunteer_regenerate_token($this->pdo(), $v['id']);
        $this->assertNull(volunteer_by_token($this->pdo(), $v['token']));
        $this->assertSame($v['id'], (int) volunteer_by_token($this->pdo(), $new)['id']);
    }

    public function test_inactive_volunteer_token_returns_null(): void
    {
        $v = $this->volunteer();
        $this->pdo()->exec('UPDATE volunteers SET active = 0 WHERE id = ' . $v['id']);
        $this->assertNull(volunteer_by_token($this->pdo(), $v['token']));
    }

    public function test_unknown_or_malformed_token_returns_null(): void
    {
        $this->assertNull(volunteer_by_token($this->pdo(), str_repeat('a', 64)));
        $this->assertNull(volunteer_by_token($this->pdo(), ''));
        $this->assertNull(volunteer_by_token($this->pdo(), "x' OR 1=1 --"));
    }

    public function test_case_limit_defaults_to_150_and_respects_override(): void
    {
        $this->pdo();
        setting_delete('volunteers_case_limit');
        $this->assertSame(150.0, volunteer_case_limit(['limit_eur' => null]));
        setting_set('volunteers_case_limit', '200');
        $this->assertSame(200.0, volunteer_case_limit(['limit_eur' => null]));
        $this->assertSame(90.5, volunteer_case_limit(['limit_eur' => '90.50']));
        setting_delete('volunteers_case_limit');
    }

    public function test_cases_for_lists_only_own_open_cases(): void
    {
        $a = $this->volunteer();
        $b = $this->volunteer();
        $mine   = volunteer_case_create($this->pdo(), 'Петър П.', $a['id']);
        $closed = volunteer_case_create($this->pdo(), 'Затворен С.', $a['id']);
        $this->pdo()->exec("UPDATE volunteer_cases SET closed_at = NOW() WHERE id = $closed");
        volunteer_case_create($this->pdo(), 'Чужд Т.', $b['id']);
        $ids = array_map(fn($c) => (int) $c['id'], volunteer_cases_for($this->pdo(), $a['id']));
        $this->assertSame([$mine], $ids);
    }

    public function test_remaining_subtracts_spent(): void
    {
        setting_delete('volunteers_case_limit');
        $v = $this->volunteer();
        $case_id = volunteer_case_create($this->pdo(), 'Петър П.', $v['id']);
        $r = volunteer_report_create($this->pdo(), $v['id'], $case_id);
        $ins = $this->pdo()->prepare("INSERT INTO volunteer_expenses (report_id, photo_path, amount, read_status) VALUES (?, 'x.jpg', ?, 'read')");
        foreach (['80.63', '1.50', '25.40'] as $amt) $ins->execute([$r['id'], $amt]);
        $case = $this->pdo()->query("SELECT * FROM volunteer_cases WHERE id = $case_id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(107.53, volunteer_case_spent($this->pdo(), $case_id));
        $this->assertSame(42.47, volunteer_case_remaining($this->pdo(), $case));
    }

    public function test_report_numbers_are_sequential(): void
    {
        $v = $this->volunteer();
        $case_id = volunteer_case_create($this->pdo(), 'Петър П.', $v['id']);
        $first  = volunteer_report_create($this->pdo(), $v['id'], $case_id);
        $second = volunteer_report_create($this->pdo(), $v['id'], $case_id);
        $this->assertSame($first['number'] + 1, $second['number']);
        $stored = $this->pdo()->query('SELECT number FROM volunteer_reports WHERE id = ' . $second['id'])->fetchColumn();
        $this->assertSame($second['number'], (int) $stored);
    }

    public function test_number_label_pads(): void
    {
        $this->assertSame('001', volunteer_report_number_label(1));
        $this->assertSame('042', volunteer_report_number_label(42));
        $this->assertSame('1000', volunteer_report_number_label(1000));
    }

    public function test_transfer_reference(): void
    {
        $this->assertSame('Възстановяване на разходи по отчет № 001', volunteer_transfer_reference(1));
    }

    public function test_link_url_uses_site_url_and_language(): void
    {
        $this->assertSame(rtrim(SITE_URL, '/') . '/dobrovolci/?k=abc', volunteer_link_url('abc'));
        $this->assertSame(rtrim(SITE_URL, '/') . '/en/volunteers/?k=abc', volunteer_link_url('abc', 'en'));
    }

    public function test_guide_render_escapes(): void
    {
        $out = volunteer_guide_render('<p>Здравей, {{ime}}! {{link}} остават {{ostatak}}</p>', [
            'ime' => '<b>Иво</b>', 'link' => 'https://x.test/?k=1&a=2', 'ostatak' => '€42.47',
        ]);
        $this->assertStringContainsString('&lt;b&gt;Иво&lt;/b&gt;', $out);
        $this->assertStringContainsString('https://x.test/?k=1&amp;a=2', $out);
        $this->assertStringContainsString('€42.47', $out);
        $this->assertStringNotContainsString('{{', $out);
    }

    public function test_module_registered(): void
    {
        $m = modules_registry()['volunteers'] ?? null;
        $this->assertNotNull($m);
        $this->assertSame('Доброволци', $m['label']);
        $this->assertContains('volunteers.php', $m['admin_pages']);
        $this->assertContains('volunteer-expenses.php', $m['admin_pages']);
        $this->assertContains('/dobrovolci/', $m['public_paths']);
        $this->assertContains('/en/volunteers/', $m['public_paths']);
    }
}
