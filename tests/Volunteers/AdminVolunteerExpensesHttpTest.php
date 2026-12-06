<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Admin → Разходи на доброволци and the receipt download, run for real per request. */
#[Group('volunteers')]
final class AdminVolunteerExpensesHttpTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $volunteer_ids = [];
    private static array $files = [];
    private static array $campaign_ids = [];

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
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$files as $f) @unlink($f);
        if (self::$pdo) volunteers_test_cleanup(self::$pdo, self::$volunteer_ids);
        foreach (self::$campaign_ids as $id) self::$pdo?->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    protected function setUp(): void
    {
        if (!self::$pdo) $this->markTestSkipped('Volunteers tables not available');
        skip_unless_modules_on('volunteers');
    }

    /**
     * A volunteer, a case and one report with the given amounts.
     * @return array{volunteer:int, case:int, report:int, number:int, rows:int[]}
     */
    private function report(array $amounts, string $case_name = 'Петър П.', ?float $limit = null, string $vol_name = 'Разходи Тест'): array
    {
        $v = volunteer_create(self::$pdo, $vol_name, 'e' . bin2hex(random_bytes(3)) . '@test.local', '');
        self::$volunteer_ids[] = $v['id'];
        self::$pdo->prepare('UPDATE volunteers SET iban = ? WHERE id = ?')->execute(['GB82WEST12345698765432', $v['id']]);
        $case = volunteer_case_create(self::$pdo, $case_name, $v['id'], $limit);
        $r = volunteer_report_create(self::$pdo, $v['id'], $case);
        $rows = [];
        $ins = self::$pdo->prepare("INSERT INTO volunteer_expenses (report_id, photo_path, amount, read_status, category) VALUES (?, 'documents/volunteer_receipts/2026/" . str_repeat('a', 32) . ".jpg', ?, 'read', 'transport')");
        foreach ($amounts as $a) { $ins->execute([$r['id'], $a]); $rows[] = (int) self::$pdo->lastInsertId(); }
        return ['volunteer' => $v['id'], 'case' => $case, 'report' => $r['id'], 'number' => $r['number'], 'rows' => $rows];
    }

    private function page(array $get = []): string
    {
        $r = run_admin_page('admin/volunteer-expenses.php', [], ['method' => 'GET', 'get' => $get]);
        $this->assertSame(200, $r['status'], $r['body']);
        return $r['body'];
    }

    public function test_requires_admin(): void
    {
        $this->assertSame(302, run_admin_page('admin/volunteer-expenses.php', [], ['method' => 'GET', 'role' => null])['status']);
        $this->assertSame(403, run_admin_page('admin/volunteer-expenses.php', [], ['method' => 'GET', 'role' => 'author'])['status']);
    }

    public function test_lists_report_with_number_total_iban_and_reference(): void
    {
        $r = $this->report(['80.63', '1.50', '25.40']);
        $body = $this->page(['report' => (string) $r['report']]);
        $label = volunteer_report_number_label($r['number']);
        $this->assertStringContainsString('№ ' . $label, $body);
        $this->assertStringContainsString('€107.53', $body);
        $this->assertStringContainsString('GB82WEST12345698765432', $body);
        $this->assertStringContainsString(h(volunteer_transfer_reference($r['number'])), $body);
        $this->assertStringContainsString('id="select-all"', $body);
        $this->assertStringContainsString('class="row-cb"', $body);
    }

    public function test_filters_narrow_rows(): void
    {
        $a = $this->report(['10.00'], 'Филтър А.', vol_name: 'Доброволка Едно');
        $b = $this->report(['20.00'], 'Филтър Б.', vol_name: 'Доброволка Две');
        $card = fn(array $r) => 'aria-label="Отчет № ' . volunteer_report_number_label($r['number']) . '"';
        $body = $this->page(['case' => (string) $a['case']]);
        $this->assertStringContainsString($card($a), $body);
        $this->assertStringNotContainsString($card($b), $body);

        $body = $this->page(['volunteer' => (string) $b['volunteer']]);
        $this->assertStringContainsString($card($b), $body);
        $this->assertStringNotContainsString($card($a), $body);

        volunteer_reports_mark_reimbursed(self::$pdo, [$a['report']], 0, false);
        $body = $this->page(['status' => 'submitted', 'volunteer' => (string) $a['volunteer']]);
        $this->assertStringNotContainsString('№ ' . volunteer_report_number_label($a['number']), $body);
        $body = $this->page(['status' => 'reimbursed', 'volunteer' => (string) $a['volunteer']]);
        $this->assertStringContainsString('№ ' . volunteer_report_number_label($a['number']), $body);
    }

    public function test_status_defaults_to_all(): void
    {
        $a = $this->report(['10.00'], 'По подразбиране.', vol_name: 'Доброволка Три');
        volunteer_reports_mark_reimbursed(self::$pdo, [$a['report']], 0, false);
        $body = $this->page(['volunteer' => (string) $a['volunteer']]);
        $this->assertStringContainsString('№ ' . volunteer_report_number_label($a['number']), $body);
        $this->assertMatchesRegularExpression('/<option value="all" selected>Всички<\/option>/u', $body);
    }

    public function test_manual_rows_are_flagged(): void
    {
        $r = $this->report(['5.00']);
        self::$pdo->exec("UPDATE volunteer_expenses SET read_status = 'failed', amount = NULL WHERE id = " . $r['rows'][0]);
        $this->assertStringContainsString('попълни ръчно', $this->page(['report' => (string) $r['report']]));
    }

    public function test_edit_marks_edited(): void
    {
        $r = $this->report(['5.00']);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_date' => '2026-11-29', 'amount' => '7,25', 'category' => 'food', 'description' => 'Сандвич', 'funding_source' => 'bazaar']);
        $this->assertSame(302, $res['status'], $res['body']);
        $row = self::$pdo->query('SELECT * FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('7.25', $row['amount']);
        $this->assertSame('transport', $row['category'], 'the reader\'s hint is not changed by the admin');
        $this->assertNull($row['expense_type_id'], 'no campaign: no expense type');
        $this->assertNull($row['funding_source'], 'a row no longer carries its own source — the report does');
        $this->assertSame('edited', $row['read_status']);
    }

    public function test_edit_rejects_bad_values(): void
    {
        $r = $this->report(['5.00']);
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_date' => 'вчера', 'amount' => '-3', 'category' => 'hack', 'description' => '', 'funding_source' => 'x']);
        $row = self::$pdo->query('SELECT * FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('5.00', $row['amount']);
        $this->assertSame('read', $row['read_status']);
    }

    public function test_over_limit_badge(): void
    {
        $r = $this->report(['100.00', '60.00'], 'Над Лимит', 150.0);
        $this->assertStringContainsString('над лимита', $this->page(['report' => (string) $r['report']]));
    }

    public function test_bulk_reimburse_sets_status(): void
    {
        $a = $this->report(['10.00']);
        $b = $this->report(['20.00']);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'reimburse', 'ids' => [(string) $a['report'], (string) $b['report']]]);
        $this->assertSame(302, $res['status'], $res['body']);
        $st = self::$pdo->query('SELECT status, reimbursed_at FROM volunteer_reports WHERE id IN (' . $a['report'] . ',' . $b['report'] . ')')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['reimbursed', 'reimbursed'], array_column($st, 'status'));
        $this->assertNotNull($st[0]['reimbursed_at']);
    }

    public function test_reimburse_skips_already_reimbursed_and_groups_per_volunteer(): void
    {
        $a = $this->report(['10.00']);
        $sent = [];
        $mailer = function (string $to, string $subject, string $body) use (&$sent) { $sent[] = [$to, $subject]; return true; };
        $this->assertSame(1, volunteer_reports_mark_reimbursed(self::$pdo, [$a['report']], 0, true, $mailer));
        $this->assertSame(0, volunteer_reports_mark_reimbursed(self::$pdo, [$a['report']], 0, true, $mailer));
        $this->assertCount(1, $sent, 'one email, not two');

        // Two reports of the same volunteer → one email naming both.
        $v = volunteer_create(self::$pdo, 'Две Отчета', 'two' . bin2hex(random_bytes(3)) . '@test.local', '');
        self::$volunteer_ids[] = $v['id'];
        $case = volunteer_case_create(self::$pdo, 'Х Х.', $v['id']);
        $r1 = volunteer_report_create(self::$pdo, $v['id'], $case);
        $r2 = volunteer_report_create(self::$pdo, $v['id'], $case);
        $ins = self::$pdo->prepare("INSERT INTO volunteer_expenses (report_id, photo_path, amount, read_status) VALUES (?, 'x.jpg', 2, 'read')");
        $ins->execute([$r1['id']]);
        $ins->execute([$r2['id']]);
        $sent = [];
        $this->assertSame(2, volunteer_reports_mark_reimbursed(self::$pdo, [$r1['id'], $r2['id']], 0, true, $mailer));
        $this->assertCount(1, $sent);
        $this->assertStringContainsString(volunteer_report_number_label($r1['number']), $sent[0][1]);
        $this->assertStringContainsString(volunteer_report_number_label($r2['number']), $sent[0][1]);
    }

    private function messages(array $r, string $type): string
    {
        return implode(' ', array_map(fn($f) => $f['message'], array_filter($r['flash'], fn($f) => $f['type'] === $type)));
    }

    public function test_reimburse_skips_reports_with_unread_rows_and_says_which(): void
    {
        $a = $this->report(['10.00', '5.00']);
        self::$pdo->exec("UPDATE volunteer_expenses SET amount = NULL, read_status = 'failed' WHERE id = " . $a['rows'][1]);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'reimburse', 'ids' => [(string) $a['report']]]);
        $this->assertSame('submitted', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $a['report'])->fetchColumn());
        $this->assertStringContainsString('№ ' . volunteer_report_number_label($a['number']), $this->messages($res, 'error'));
    }

    public function test_reimburse_skips_zero_total(): void
    {
        $a = $this->report([]);
        $this->assertSame(0, volunteer_reports_mark_reimbursed(self::$pdo, [$a['report']], 0, false));
        $this->assertSame('submitted', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $a['report'])->fetchColumn());
    }

    public function test_nothing_changed_does_not_claim_an_email(): void
    {
        $a = $this->report(['10.00']);
        volunteer_reports_mark_reimbursed(self::$pdo, [$a['report']], 0, false);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'reimburse', 'ids' => [(string) $a['report']]]);
        $this->assertStringNotContainsString('получи', $this->messages($res, 'success'));
        $this->assertStringNotContainsString('получиха', $this->messages($res, 'success'));
    }

    public function test_delete_row_removes_it_and_its_unused_photo(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rd');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        $path = volunteer_receipt_store(['tmp_name' => $tmp, 'name' => 'b.jpg'], 2026);
        self::$files[] = $tmp;
        $r = $this->report(['3.00', '4.00']);
        self::$pdo->prepare('UPDATE volunteer_expenses SET photo_path = ? WHERE report_id = ?')->execute([$path, $r['report']]);
        $abs = dirname(__DIR__, 2) . '/' . $path;

        run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_row', 'expense_id' => (string) $r['rows'][0]]);
        $this->assertFalse(self::$pdo->query('SELECT id FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetchColumn());
        $this->assertFileExists($abs, 'the other row still uses the photo');

        run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_row', 'expense_id' => (string) $r['rows'][1]]);
        $this->assertFileDoesNotExist($abs);
    }

    public function test_rows_of_a_reimbursed_report_are_locked(): void
    {
        $r = $this->report(['5.00']);
        volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_date' => '', 'amount' => '99', 'category' => 'food', 'description' => '', 'funding_source' => '']);
        $this->assertSame('5.00', self::$pdo->query('SELECT amount FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetchColumn());
        $this->assertNotSame('', $this->messages($res, 'error'));
    }

    private function sources(array $r): array
    {
        return self::$pdo->query('SELECT funding_source FROM volunteer_expenses WHERE report_id = ' . $r['report'] . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function test_report_source_is_set_on_every_row(): void
    {
        $r = $this->report(['5.00', '1.50', '25.40']);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $r['report'], 'funding_source' => 'bazaar']);
        $this->assertSame(302, $res['status'], $res['body']);
        $this->assertSame(['bazaar', 'bazaar', 'bazaar'], $this->sources($r));
        $this->assertSame('', $this->messages($res, 'error'));

        run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $r['report'], 'funding_source' => '']);
        $this->assertSame([null, null, null], $this->sources($r), '— clears it');
    }

    public function test_report_source_leaves_other_reports_alone(): void
    {
        $a = $this->report(['5.00']);
        $b = $this->report(['6.00']);
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $a['report'], 'funding_source' => 'bazaar']);
        $this->assertSame([null], $this->sources($b));
    }

    public function test_source_of_a_reimbursed_report_can_still_change(): void
    {
        $r = $this->report(['5.00', '2.00']);
        volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false);
        // Anything besides the source in the request is ignored, never saved.
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $r['report'],
            'funding_source' => 'bazaar', 'amount' => '99', 'category' => 'food']);
        $this->assertSame(302, $res['status'], $res['body']);
        $this->assertSame(['bazaar', 'bazaar'], $this->sources($r));
        $row = self::$pdo->query('SELECT * FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('5.00', $row['amount']);
        $this->assertSame('transport', $row['category']);
        $this->assertSame('read', $row['read_status'], 'the amounts were not touched');
        $this->assertSame('', $this->messages($res, 'error'));
    }

    public function test_report_source_rejects_an_unknown_or_missing_source(): void
    {
        $r = $this->report(['5.00']);
        self::$pdo->exec("UPDATE volunteer_expenses SET funding_source = 'program' WHERE report_id = " . $r['report']);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $r['report'], 'funding_source' => 'campaign:999999999']);
        $this->assertSame(['program'], $this->sources($r));
        $this->assertNotSame('', $this->messages($res, 'error'));
        // Mixed rows and nothing picked: the browser sends no source at all — that must not clear it.
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $r['report']]);
        $this->assertSame(['program'], $this->sources($r));
        $this->assertNotSame('', $this->messages($res, 'error'));
    }

    public function test_source_of_a_cancelled_report_is_locked(): void
    {
        $r = $this->report(['5.00']);
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'cancel_report', 'report_id' => (string) $r['report']]);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_report_source', 'report_id' => (string) $r['report'], 'funding_source' => 'bazaar']);
        $this->assertSame([null], $this->sources($r));
        $this->assertNotSame('', $this->messages($res, 'error'));
    }

    public function test_page_has_one_source_per_report(): void
    {
        $r = $this->report(['5.00', '1.50', '25.40']);
        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertSame(1, substr_count($body, 'name="funding_source"'));
        $this->assertStringContainsString('value="edit_report_source"', $body);
        $this->assertStringContainsString('<label for="source-' . $r['report'] . '"', $body);
        $this->assertStringNotContainsString('различни по редове', $body);
    }

    public function test_page_says_when_rows_have_different_sources(): void
    {
        $r = $this->report(['5.00', '1.50']);
        self::$pdo->exec("UPDATE volunteer_expenses SET funding_source = 'bazaar' WHERE id = " . $r['rows'][0]);
        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertStringContainsString('различни по редове', $body);
        $this->assertStringContainsString('Редовете са с различни източници', $body);
    }

    public function test_reimbursed_report_keeps_date_and_amount_locked(): void
    {
        $r = $this->report(['5.00']);
        volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false);
        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertStringContainsString('name="funding_source"', $body);
        $this->assertStringContainsString('value="edit_report_source"', $body);
        $this->assertStringContainsString('датата и сумата не се променят', $body);
        $this->assertStringContainsString('value="edit_row"', $body, 'type and description can still be saved');
        $this->assertStringContainsString('name="description"', $body);
        $this->assertStringNotContainsString('name="amount"', $body);
        $this->assertStringNotContainsString('name="expense_date"', $body);
        $this->assertStringNotContainsString('value="delete_row"', $body);
    }

    public function test_cancelled_report_shows_no_controls(): void
    {
        $r = $this->report(['5.00']);
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'cancel_report', 'report_id' => (string) $r['report']]);
        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertStringNotContainsString('name="funding_source"', $body);
        $this->assertStringNotContainsString('name="amount"', $body);
        $this->assertStringNotContainsString('value="delete_row"', $body);
    }

    public function test_cancel_report_marks_it_and_frees_the_limit(): void
    {
        $r = $this->report(['100.00'], 'Анулиран Т.', 150.0);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'cancel_report', 'report_id' => (string) $r['report']]);
        $this->assertSame(302, $res['status'], $res['body']);
        $this->assertSame('cancelled', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());
        $this->assertSame(0.0, volunteer_case_spent(self::$pdo, $r['case']), 'a cancelled report does not count');
        $this->assertSame(0, volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false), 'never reimbursed');
        $body = $this->page(['status' => 'all', 'case' => (string) $r['case']]);
        $this->assertStringContainsString('анулиран', $body);
        $this->assertStringNotContainsString('class="row-cb" value="' . $r['report'] . '"', $body);
    }

    public function test_reimbursed_report_cannot_be_cancelled(): void
    {
        $r = $this->report(['10.00']);
        volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false);
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'cancel_report', 'report_id' => (string) $r['report']]);
        $this->assertSame('reimbursed', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());
    }

    public function test_delete_report_removes_it_its_rows_and_photo(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rd');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        $path = volunteer_receipt_store(['tmp_name' => $tmp, 'name' => 'b.jpg'], 2026);
        self::$files[] = $tmp;
        $r = $this->report(['3.00', '4.00'], 'Изтрит Т.', 150.0);
        self::$pdo->prepare('UPDATE volunteer_expenses SET photo_path = ? WHERE report_id = ?')->execute([$path, $r['report']]);
        $abs = dirname(__DIR__, 2) . '/' . $path;

        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $r['report'], 'return_report' => (string) $r['report']]);
        $this->assertSame(302, $res['status'], $res['body']);
        $this->assertFalse(self::$pdo->query('SELECT id FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM volunteer_expenses WHERE report_id = ' . $r['report'])->fetchColumn());
        $this->assertFileDoesNotExist($abs);
        $this->assertSame(0.0, volunteer_case_spent(self::$pdo, $r['case']));
        $this->assertStringContainsString('№ ' . volunteer_report_number_label($r['number']) . ' е изтрит', $this->messages($res, 'success'));
    }

    public function test_delete_report_keeps_a_photo_another_report_uses(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rd');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        $path = volunteer_receipt_store(['tmp_name' => $tmp, 'name' => 'b.jpg'], 2026);
        self::$files[] = $tmp;
        $a = $this->report(['3.00']);
        $b = $this->report(['4.00']);
        self::$pdo->prepare('UPDATE volunteer_expenses SET photo_path = ? WHERE report_id IN (?, ?)')->execute([$path, $a['report'], $b['report']]);
        $abs = dirname(__DIR__, 2) . '/' . $path;
        self::$files[] = $abs;

        run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $a['report']]);
        $this->assertFalse(self::$pdo->query('SELECT id FROM volunteer_reports WHERE id = ' . $a['report'])->fetchColumn());
        $this->assertFileExists($abs);
    }

    public function test_cancelled_report_can_be_deleted(): void
    {
        $r = $this->report(['5.00']);
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'cancel_report', 'report_id' => (string) $r['report']]);
        $this->assertStringContainsString('value="delete_report"', $this->page(['report' => (string) $r['report']]));
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $r['report']]);
        $this->assertFalse(self::$pdo->query('SELECT id FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());
    }

    public function test_reimbursed_report_cannot_be_deleted(): void
    {
        $r = $this->report(['10.00']);
        volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false);
        $this->assertStringNotContainsString('value="delete_report"', $this->page(['report' => (string) $r['report']]));
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $r['report']]);
        $this->assertSame('reimbursed', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());
        $this->assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM volunteer_expenses WHERE report_id = ' . $r['report'])->fetchColumn());
        $this->assertStringContainsString('не може да се изтрие', $this->messages($res, 'error'));
    }

    public function test_delete_report_needs_csrf_and_an_admin(): void
    {
        $r = $this->report(['10.00']);
        $this->assertSame(400, run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $r['report']], ['csrf' => false])['status']);
        $this->assertSame(403, run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $r['report']], ['role' => 'author'])['status']);
        $this->assertSame(302, run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => (string) $r['report']], ['role' => null])['status']);
        $this->assertSame('submitted', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());
    }

    public function test_delete_unknown_report_says_so(): void
    {
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'delete_report', 'report_id' => '999999999']);
        $this->assertStringContainsString('не съществува', $this->messages($res, 'error'));
    }

    public function test_admin_adds_photos_to_a_report(): void
    {
        $r = $this->report([]);
        $tmp = tempnam(sys_get_temp_dir(), 'ap');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        self::$files[] = $tmp;
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'add_photos', 'report_id' => (string) $r['report']],
            ['files' => ['receipts' => ['name' => ['bon.jpg'], 'type' => ['image/jpeg'], 'tmp_name' => [$tmp], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($tmp)]]]]);
        $this->assertSame(302, $res['status'], $res['body']);
        $rows = self::$pdo->query('SELECT photo_path FROM volunteer_expenses WHERE report_id = ' . $r['report'])->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $rows);
        foreach ($rows as $p) self::$files[] = dirname(__DIR__, 2) . '/' . $p;
        $this->assertStringContainsString('Добави снимки', $this->page(['report' => (string) $r['report']]));
    }

    public function test_added_photos_take_the_report_source(): void
    {
        $r = $this->report(['5.00']);
        self::$pdo->exec("UPDATE volunteer_expenses SET funding_source = 'bazaar' WHERE report_id = " . $r['report']);
        $tmp = tempnam(sys_get_temp_dir(), 'ap');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        self::$files[] = $tmp;
        run_admin_page('admin/volunteer-expenses.php', ['action' => 'add_photos', 'report_id' => (string) $r['report']],
            ['files' => ['receipts' => ['name' => ['bon.jpg'], 'type' => ['image/jpeg'], 'tmp_name' => [$tmp], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($tmp)]]]]);
        foreach (self::$pdo->query('SELECT photo_path FROM volunteer_expenses WHERE report_id = ' . $r['report'])->fetchAll(PDO::FETCH_COLUMN) as $p) {
            self::$files[] = dirname(__DIR__, 2) . '/' . $p;
        }
        $this->assertSame(['bazaar', 'bazaar'], $this->sources($r));
    }

    public function test_add_photos_rejects_a_pdf_and_saves_nothing(): void
    {
        $r = $this->report([]);
        $tmp = tempnam(sys_get_temp_dir(), 'ap');
        file_put_contents($tmp, "%PDF-1.4\n");
        self::$files[] = $tmp;
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'add_photos', 'report_id' => (string) $r['report']],
            ['files' => ['receipts' => ['name' => ['dogovor.pdf'], 'type' => ['application/pdf'], 'tmp_name' => [$tmp], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($tmp)]]]]);
        $this->assertStringContainsString('dogovor.pdf', $this->messages($res, 'error'));
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM volunteer_expenses WHERE report_id = ' . $r['report'])->fetchColumn());
    }

    public function test_reimbursed_email_has_reference_and_total(): void
    {
        $mail = volunteer_reimbursed_email('Мария Тестова', [['number' => 1, 'total' => 107.53]]);
        $this->assertStringContainsString('№ 001', $mail['subject']);
        $this->assertStringContainsString('€107.53', $mail['body']);
        $this->assertStringContainsString('Възстановяване на разходи по отчет № 001', $mail['body']);
    }

    public function test_bulk_needs_csrf(): void
    {
        $a = $this->report(['10.00']);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'reimburse', 'ids' => [(string) $a['report']]], ['csrf' => false]);
        $this->assertSame(400, $res['status']);
        $this->assertSame('submitted', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $a['report'])->fetchColumn());
    }

    public function test_receipt_download_serves_stored_photo_to_admin_only(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rd');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        $path = volunteer_receipt_store(['tmp_name' => $tmp, 'name' => 'b.jpg'], 2026);
        self::$files[] = $tmp;
        self::$files[] = dirname(__DIR__, 2) . '/' . $path;
        $r = $this->report(['1.00']);
        self::$pdo->prepare('UPDATE volunteer_expenses SET photo_path = ? WHERE id = ?')->execute([$path, $r['rows'][0]]);

        $ok = run_admin_page('admin/volunteer-receipt.php', [], ['method' => 'GET', 'get' => ['id' => (string) $r['rows'][0]]]);
        $this->assertSame(200, $ok['status']);
        $this->assertStringStartsWith("\xFF\xD8", $ok['body'], 'JPEG bytes');
        $this->assertSame(302, run_admin_page('admin/volunteer-receipt.php', [], ['method' => 'GET', 'role' => null, 'get' => ['id' => (string) $r['rows'][0]]])['status']);
    }

    public function test_receipt_download_blocks_traversal(): void
    {
        $r = $this->report(['1.00']);
        self::$pdo->prepare('UPDATE volunteer_expenses SET photo_path = ? WHERE id = ?')->execute(['documents/volunteer_receipts/../../db.config.php', $r['rows'][0]]);
        $res = run_admin_page('admin/volunteer-receipt.php', [], ['method' => 'GET', 'get' => ['id' => (string) $r['rows'][0]]]);
        $this->assertSame(404, $res['status']);
        $this->assertStringNotContainsString('DB_PASS', $res['body']);
    }

    // ── expense types (each campaign's own list) ─────────────────────────────

    /** A report paid from a new campaign with these types. @return array{0: array, 1: int, 2: array<string,int>} */
    private function campaignReport(array $types, array $amounts = ['5.00']): array
    {
        skip_unless_modules_on('campaign');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
        $cid = campaign_save(['slug' => 'test-vt-' . bin2hex(random_bytes(4)), 'title' => 'Кампания за видове', 'goal_eur' => 100, 'status' => 'active']);
        self::$campaign_ids[] = $cid;
        campaign_expense_types_save(self::$pdo, $cid, array_map(fn($l) => ['label' => $l, 'label_en' => ''], $types));
        $r = $this->report($amounts);
        volunteer_report_set_funding(self::$pdo, $r['report'], ['source' => 'campaign', 'campaign_id' => $cid]);
        return [$r, $cid, array_column(campaign_expense_types(self::$pdo, $cid), 'id', 'label')];
    }

    private function type(int $rowId): ?int
    {
        $v = self::$pdo->query('SELECT expense_type_id FROM volunteer_expenses WHERE id = ' . $rowId)->fetchColumn();
        return $v === null ? null : (int) $v;
    }

    public function test_campaign_without_types_says_to_add_them_and_saves_nothing(): void
    {
        [$r, $cid] = $this->campaignReport([]);
        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertStringContainsString('още няма видове разходи', $body);
        $this->assertStringContainsString('/admin/campaigns.php?edit=' . $cid . '#expense-types', $body);
        $this->assertStringNotContainsString('name="expense_type_id"', $body);

        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_date' => '', 'amount' => '9', 'description' => '']);
        $this->assertSame('5.00', self::$pdo->query('SELECT amount FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetchColumn());
        $this->assertStringContainsString('няма видове разходи', $this->messages($res, 'error'));
    }

    public function test_campaign_types_are_offered_and_saved(): void
    {
        [$r, , $ids] = $this->campaignReport(['лична карта', 'глоба']);
        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertStringContainsString('name="expense_type_id"', $body);
        $this->assertStringContainsString('>лична карта</option>', $body);
        $this->assertStringContainsString('— изберете вид —', $body, 'the hint "transport" matches neither type');

        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_date' => '', 'amount' => '5', 'expense_type_id' => (string) $ids['глоба'], 'description' => 'Глоба в градския']);
        $this->assertSame('', $this->messages($res, 'error'));
        $this->assertSame($ids['глоба'], $this->type($r['rows'][0]));
    }

    public function test_a_type_of_another_campaign_is_refused(): void
    {
        [$r] = $this->campaignReport(['храна']);
        [, , $other] = $this->campaignReport(['чужд']);
        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_date' => '', 'amount' => '5', 'expense_type_id' => (string) $other['чужд'], 'description' => '']);
        $this->assertNull($this->type($r['rows'][0]));
        $this->assertStringContainsString('вида разход', $this->messages($res, 'error'));
    }

    public function test_reimbursed_row_type_and_description_can_change_but_not_its_amount(): void
    {
        [$r, , $ids] = $this->campaignReport(['храна', 'глоба']);
        self::$pdo->exec('UPDATE volunteer_expenses SET expense_type_id = ' . $ids['храна'] . ' WHERE id = ' . $r['rows'][0]);
        $this->assertSame(1, volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false));

        $body = $this->page(['report' => (string) $r['report']]);
        $this->assertStringContainsString('name="expense_type_id"', $body);

        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_type_id' => (string) $ids['глоба'], 'description' => 'Глоба']);
        $this->assertSame('', $this->messages($res, 'error'));
        $row = self::$pdo->query('SELECT * FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($ids['глоба'], (int) $row['expense_type_id']);
        $this->assertSame('Глоба', $row['description']);
        $this->assertSame('5.00', $row['amount']);

        $res = run_admin_page('admin/volunteer-expenses.php', ['action' => 'edit_row', 'expense_id' => (string) $r['rows'][0],
            'expense_type_id' => (string) $ids['храна'], 'description' => 'x', 'amount' => '99']);
        $row = self::$pdo->query('SELECT * FROM volunteer_expenses WHERE id = ' . $r['rows'][0])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('5.00', $row['amount']);
        $this->assertSame($ids['глоба'], (int) $row['expense_type_id'], 'a request that touches the amount saves nothing');
        $this->assertStringContainsString('датата и сумата не се променят', $this->messages($res, 'error'));
    }
}
