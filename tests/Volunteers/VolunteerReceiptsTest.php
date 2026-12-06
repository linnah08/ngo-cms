<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Volunteers module — receipt photos: validation, storage and reading.
 * Claude is never called: tests pass a fake $http.
 */
#[Group('volunteers')]
final class VolunteerReceiptsTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $volunteer_ids = [];
    private static array $files = [];
    private static ?string $key_before = null;

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_receipts.php';
        require_once __DIR__ . '/volunteers_test_helpers.php';
        if (!test_db_available()) return;
        self::$pdo = get_pdo();
        try {
            self::$pdo->query('SELECT 1 FROM volunteer_expenses LIMIT 1');
        } catch (PDOException) {
            self::$pdo = null;
            return;
        }
        self::$key_before = setting_is_set('claude_api_key') ? setting_get('claude_api_key') : null;
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$files as $f) @unlink($f);
        if (!self::$pdo) return;
        volunteers_test_cleanup(self::$pdo, self::$volunteer_ids);
        if (self::$key_before === null) setting_delete('claude_api_key');
        else setting_set('claude_api_key', self::$key_before);
    }

    private function pdo(): PDO
    {
        if (!self::$pdo) $this->markTestSkipped('Volunteers tables not available');
        return self::$pdo;
    }

    /** A real 1×1 JPEG (or other bytes) as a $_FILES-style entry. */
    private function upload(string $name, ?string $bytes = null, ?int $size = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vr');
        if ($bytes === null) {
            $img = imagecreatetruecolor(1, 1);
            imagejpeg($img, $tmp);
        } else {
            file_put_contents($tmp, $bytes);
        }
        self::$files[] = $tmp;
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => $size ?? filesize($tmp)];
    }

    /** A pending expense row on a fresh report, with a stored photo. */
    private function pending_expense(): int
    {
        $pdo = $this->pdo();
        $v = volunteer_create($pdo, 'Тест', 'vr' . bin2hex(random_bytes(3)) . '@test.local', '');
        self::$volunteer_ids[] = $v['id'];
        $case = volunteer_case_create($pdo, 'Тест Т.', $v['id']);
        $r = volunteer_report_create($pdo, $v['id'], $case);
        $path = volunteer_receipt_store($this->upload('bon.jpg'), (int) date('Y'));
        self::$files[] = $_SERVER['DOCUMENT_ROOT'] . '/' . $path;
        $pdo->prepare('INSERT INTO volunteer_expenses (report_id, photo_path) VALUES (?, ?)')->execute([$r['id'], $path]);
        return (int) $pdo->lastInsertId();
    }

    private function row(int $id): array
    {
        return $this->pdo()->query("SELECT * FROM volunteer_expenses WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    }

    /** What Claude's Messages API returns, wrapping $text. */
    private function claude_reply(string $text): callable
    {
        return fn(array $payload) => json_encode(['content' => [['type' => 'text', 'text' => $text]]]);
    }

    public function test_validate_accepts_jpeg(): void
    {
        $this->assertNull(volunteer_receipt_validate($this->upload('bon.jpg')));
    }

    public function test_validate_rejects_pdf_heic_and_over_10mb(): void
    {
        $pdf = volunteer_receipt_validate($this->upload('bon.pdf', "%PDF-1.4\n%âãÏÓ\n"));
        $this->assertNotNull($pdf);
        $this->assertStringContainsString('bon.pdf', $pdf);

        $heic = volunteer_receipt_validate($this->upload('IMG_1.HEIC', "\0\0\0\x18ftypheic\0\0\0\0"));
        $this->assertNotNull($heic);
        $this->assertStringContainsString('IMG_1.HEIC', $heic);

        $big = volunteer_receipt_validate($this->upload('golyama.jpg', null, 10 * 1024 * 1024 + 1));
        $this->assertNotNull($big);
        $this->assertStringContainsString('golyama.jpg', $big);
    }

    public function test_validate_rejects_failed_upload(): void
    {
        $f = $this->upload('bon.jpg');
        $f['error'] = UPLOAD_ERR_PARTIAL;
        $this->assertNotNull(volunteer_receipt_validate($f));
    }

    public function test_store_writes_under_year_dir_with_random_name(): void
    {
        $a = volunteer_receipt_store($this->upload('bon.jpg'), 2026);
        $b = volunteer_receipt_store($this->upload('bon.jpg'), 2026);
        self::$files[] = $_SERVER['DOCUMENT_ROOT'] . '/' . $a;
        self::$files[] = $_SERVER['DOCUMENT_ROOT'] . '/' . $b;
        $this->assertMatchesRegularExpression('~^documents/volunteer_receipts/2026/[0-9a-f]{32}\.jpg$~', $a);
        $this->assertNotSame($a, $b);
        $this->assertFileExists($_SERVER['DOCUMENT_ROOT'] . '/' . $a);
        $this->assertFileExists($_SERVER['DOCUMENT_ROOT'] . '/documents/volunteer_receipts/.htaccess');
    }

    public function test_parse_comma_decimal(): void
    {
        $out = volunteer_receipt_parse_response('[{"date":"2026-11-29","amount":"80,63","category":"transport","description":"БДЖ карта","receipt_ref":"06270190"}]');
        $this->assertSame(80.63, $out[0]['amount']);
        $this->assertSame('2026-11-29', $out[0]['date']);
        $this->assertSame('transport', $out[0]['category']);
        $this->assertSame('06270190', $out[0]['receipt_ref']);
    }

    public function test_parse_two_receipts(): void
    {
        $out = volunteer_receipt_parse_response("Ето:\n```json\n[{\"date\":\"2026-11-29\",\"amount\":1.5,\"category\":\"transport\",\"description\":\"карта\"},{\"date\":\"2026-11-29\",\"amount\":25.4,\"category\":\"transport\",\"description\":\"2 месечни\"}]\n```");
        $this->assertCount(2, $out);
        $this->assertSame(25.4, $out[1]['amount']);
    }

    public function test_parse_garbage_returns_null(): void
    {
        $this->assertNull(volunteer_receipt_parse_response('Не мога да прочета бележката.'));
        $this->assertNull(volunteer_receipt_parse_response('[]'));
    }

    public function test_receipt_without_readable_amount_is_kept_for_manual_entry(): void
    {
        $out = volunteer_receipt_parse_response('[{"description":"няма сума"}]');
        $this->assertCount(1, $out);
        $this->assertNull($out[0]['amount']);
    }

    public function test_parse_thousands_and_huge_amounts(): void
    {
        $out = volunteer_receipt_parse_response('[{"amount":"1.234,56"},{"amount":"1 234.56"},{"amount":1234567},{"amount":-3}]');
        $this->assertSame([1234.56, 1234.56, null, null], array_column($out, 'amount'));
    }

    public function test_bad_date_is_dropped_not_kept(): void
    {
        $out = volunteer_receipt_parse_response('[{"date":"29.11.2026","amount":3,"category":"food","description":"x"}]');
        $this->assertNull($out[0]['date']);
    }

    public function test_category_is_kept_as_a_hint_for_the_campaign_type(): void
    {
        $out = volunteer_receipt_parse_response('[{"date":"2026-11-29","amount":3,"category":"  лична   карта ","description":"x"},{"amount":2,"description":"y"}]');
        $this->assertSame('лична карта', $out[0]['category']);
        $this->assertNull($out[1]['category'], 'no word from the reader: no hint');
    }

    public function test_prompt_offers_the_campaign_types_when_known(): void
    {
        $this->assertStringContainsString('"глоба", "лична карта"', volunteer_receipt_system_prompt(['глоба', 'лична карта']));
        $this->assertStringContainsString('plain lower-case Bulgarian words', volunteer_receipt_system_prompt());
    }

    public function test_read_fills_row(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $status = volunteer_receipt_read($this->pdo(), $id, $this->claude_reply(
            '[{"date":"2026-11-29","amount":80.63,"category":"transport","description":"БДЖ карта 3 месеца","receipt_ref":"06270190"}]'
        ));
        $this->assertSame('read', $status);
        $row = $this->row($id);
        $this->assertSame('80.63', $row['amount']);
        $this->assertSame('2026-11-29', $row['expense_date']);
        $this->assertSame('transport', $row['category']);
        $this->assertSame('read', $row['read_status']);
    }

    public function test_read_splits_second_receipt_into_new_row(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        volunteer_receipt_read($this->pdo(), $id, $this->claude_reply(
            '[{"date":"2026-11-29","amount":1.5,"category":"transport","description":"нова карта"},'
            . '{"date":"2026-11-29","amount":25.4,"category":"transport","description":"2 месечни карти"}]'
        ));
        $first = $this->row($id);
        $rows = $this->pdo()->query('SELECT * FROM volunteer_expenses WHERE report_id = ' . (int) $first['report_id'] . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        $this->assertSame(['1.50', '25.40'], array_column($rows, 'amount'));
        $this->assertSame(['read', 'read'], array_column($rows, 'read_status'));
        $this->assertSame($rows[0]['photo_path'], $rows[1]['photo_path']);
    }

    public function test_unreadable_reply_marks_failed(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $this->assertSame('failed', volunteer_receipt_read($this->pdo(), $id, $this->claude_reply('не виждам бележка')));
        $this->assertSame('failed', $this->row($id)['read_status']);
        $this->assertNull($this->row($id)['amount']);
    }

    public function test_temporary_failure_stays_pending_then_fails_after_three_tries(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $busy = fn(array $p) => null;   // timeout / 429 / 529
        $this->assertSame('pending', volunteer_receipt_read($this->pdo(), $id, $busy));
        $this->assertSame(1, (int) $this->row($id)['read_attempts']);
        $this->assertSame('pending', volunteer_receipt_read($this->pdo(), $id, $busy));
        $this->assertSame('failed', volunteer_receipt_read($this->pdo(), $id, $busy));
    }

    public function test_one_unreadable_of_two_becomes_a_manual_row(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        volunteer_receipt_read($this->pdo(), $id, $this->claude_reply('[{"date":"2026-11-29","amount":5,"category":"food","description":"x"},{"description":"размазана"}]'));
        $report = (int) $this->row($id)['report_id'];
        $rows = $this->pdo()->query("SELECT amount, read_status FROM volunteer_expenses WHERE report_id = $report ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([['amount' => '5.00', 'read_status' => 'read'], ['amount' => null, 'read_status' => 'failed']], $rows);
    }

    public function test_row_claimed_by_another_reader_is_not_read_again(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $this->pdo()->exec("UPDATE volunteer_expenses SET read_status = 'reading', read_claimed_at = NOW() WHERE id = $id");
        $called = false;
        volunteer_receipt_read($this->pdo(), $id, function (array $p) use (&$called) { $called = true; return null; });
        $this->assertFalse($called);
        $this->assertSame('reading', $this->row($id)['read_status']);
    }

    public function test_read_pending_retakes_a_stale_claim_only(): void
    {
        setting_set('claude_api_key', 'test-key');
        $fresh = $this->pending_expense();
        $stale = $this->pending_expense();
        $this->pdo()->exec("UPDATE volunteer_expenses SET read_status = 'reading', read_claimed_at = NOW() WHERE id = $fresh");
        $this->pdo()->exec("UPDATE volunteer_expenses SET read_status = 'reading', read_claimed_at = NOW() - INTERVAL 1 HOUR WHERE id = $stale");
        volunteer_receipts_read_pending($this->pdo(), 50, $this->claude_reply('[{"date":"2026-11-29","amount":4,"category":"food","description":"x"}]'));
        $this->assertSame('reading', $this->row($fresh)['read_status']);
        $this->assertSame('read', $this->row($stale)['read_status']);
    }

    public function test_read_pending_goes_on_after_a_row_throws(): void
    {
        setting_set('claude_api_key', 'test-key');
        $bad  = $this->pending_expense();
        $good = $this->pending_expense();
        $http = function (array $p) use ($bad) {
            static $n = 0;
            if ($n++ === 0) throw new RuntimeException('boom');
            return json_encode(['content' => [['type' => 'text', 'text' => '[{"date":"2026-11-29","amount":4,"category":"food","description":"x"}]']]]);
        };
        $this->pdo()->exec("UPDATE volunteer_expenses SET read_status = 'edited' WHERE read_status = 'pending' AND id NOT IN ($bad, $good)");
        volunteer_receipts_read_pending($this->pdo(), 50, $http);
        $this->assertSame('failed', $this->row($bad)['read_status']);
        $this->assertSame('read', $this->row($good)['read_status']);
    }

    public function test_late_result_never_overwrites_an_admin_edit(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $this->pdo()->exec("UPDATE volunteer_expenses SET read_status = 'edited', amount = 9 WHERE id = $id");
        volunteer_receipt_read($this->pdo(), $id, $this->claude_reply('не виждам'));
        $this->assertSame('edited', $this->row($id)['read_status']);
        $this->assertSame('9.00', $this->row($id)['amount']);
    }

    public function test_without_key_marks_manual(): void
    {
        $id = $this->pending_expense();
        setting_delete('claude_api_key');
        $called = false;
        $status = volunteer_receipt_read($this->pdo(), $id, function (array $p) use (&$called) { $called = true; return null; });
        $this->assertSame('manual', $status);
        $this->assertFalse($called);
        $this->assertSame('manual', $this->row($id)['read_status']);
    }

    public function test_payload_sends_only_the_photo(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $seen = null;
        volunteer_receipt_read($this->pdo(), $id, function (array $p) use (&$seen) { $seen = $p; return null; });
        $blocks = $seen['messages'][0]['content'];
        $types = array_column($blocks, 'type');
        $this->assertContains('image', $types);
        $this->assertStringNotContainsString('Тест', json_encode($seen, JSON_UNESCAPED_UNICODE), 'no volunteer or case data');
    }

    public function test_read_pending_only_touches_pending_rows(): void
    {
        setting_set('claude_api_key', 'test-key');
        $id = $this->pending_expense();
        $this->pdo()->exec("UPDATE volunteer_expenses SET read_status = 'edited', amount = 9 WHERE id = $id");
        $id2 = $this->pending_expense();
        volunteer_receipts_read_pending($this->pdo(), 50, $this->claude_reply('[{"date":"2026-11-29","amount":4,"category":"food","description":"x"}]'));
        $this->assertSame('9.00', $this->row($id)['amount']);
        $this->assertSame('4.00', $this->row($id2)['amount']);
    }

    public function test_job_registered(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/scheduled_jobs.php';
        $job = scheduled_jobs()['volunteer_receipts'] ?? null;
        $this->assertNotNull($job);
        $this->assertSame('cron/volunteer-receipts-cron.php', $job['script']);
        $this->assertSame(['*/15', '*', '*', '*', '*'], $job['cron']);
    }
}
