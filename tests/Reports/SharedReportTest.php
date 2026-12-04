<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * One monthly report for two sites (includes/reports/shared_report.php): the
 * other site sends its month, the home site's report holds both. Card-reader
 * sales are in the report too. The two sites talk through an in-process
 * transport here; tests/Reports/SharedReportEndpointHttpTest.php covers the URL.
 */
#[Group('reports')]
#[Group('db')]
final class SharedReportTest extends TestCase
{
    private const KEY    = 'k-0123456789abcdef0123456789abcdef-test';
    private const CLIENT = 'second.example';
    private const YEAR   = 2031;
    private const MONTH  = 5;

    private static ?PDO $pdo = null;
    private string $root = '';
    private array $order_ids = [];
    private array $sumup_ids = [];

    public static function setUpBeforeClass(): void
    {
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/reports/shared_report.php';
        self::$pdo = get_pdo();
    }

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        try {
            self::$pdo->query('SELECT 1 FROM monthly_report_parts LIMIT 1');
        } catch (PDOException $e) {
            $this->markTestSkipped('Migration 057 not applied.');
        }
        $GLOBALS['_om_site_extensions_file'] = sys_get_temp_dir() . '/no-site-ext-' . bin2hex(random_bytes(4)) . '.php';
        $this->root = sys_get_temp_dir() . '/shared-report-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->cleanDb();
        $this->beHome();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_om_site_extensions_file'], $GLOBALS['_docseq_config'], $GLOBALS['_shared_report_transport']);
        if (self::$pdo) {
            $this->cleanDb();
            if ($this->order_ids) {
                self::$pdo->prepare('DELETE FROM orders WHERE id IN (' . implode(',', array_fill(0, count($this->order_ids), '?')) . ')')->execute($this->order_ids);
            }
            if ($this->sumup_ids) {
                self::$pdo->prepare('DELETE FROM sumup_sales WHERE id IN (' . implode(',', array_fill(0, count($this->sumup_ids), '?')) . ')')->execute($this->sumup_ids);
            }
        }
        if ($this->root !== '' && is_dir($this->root)) exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function cleanDb(): void
    {
        $p = shared_report_period(self::YEAR, self::MONTH);
        self::$pdo->prepare('DELETE FROM monthly_report_parts WHERE period = ?')->execute([$p]);
        self::$pdo->prepare('DELETE FROM monthly_report_sent WHERE period = ?')->execute([$p]);
    }

    private function beHome(): void
    {
        $GLOBALS['_docseq_config'] = ['clients' => [self::CLIENT => self::KEY]];
    }

    /** The other site, sending straight into this test's home site. */
    private function beClientSendingHome(): void
    {
        $GLOBALS['_docseq_config'] = ['url' => 'https://home.example', 'key' => self::KEY];
        $GLOBALS['_shared_report_transport'] = function (string $url, string $key, array $body): array {
            $this->assertSame('https://home.example/api/monthly-report-part.php', $url);
            $client = (function () use ($key) {
                $saved = $GLOBALS['_docseq_config'];
                $this->beHome();
                $c = document_sequence_client_for_key($key);
                $GLOBALS['_docseq_config'] = $saved;
                return $c;
            })();
            if ($client === null) return ['status' => 401, 'json' => ['error' => 'wrong key']];
            $res = shared_report_serve(self::$pdo, $client, json_decode(json_encode($body), true), $this->root);
            return ['status' => $res['status'], 'json' => $res['body']];
        };
    }

    private function row(array $over = []): array
    {
        return array_merge(['date' => '2031-05-05', 'number' => 'LA-1', 'label' => 'Покупка', 'status' => 'Платена',
                            'amount' => 24.0, 'customer' => 'Мария', 'recipient' => ''], $over);
    }

    private function pdf(string $name): array
    {
        $path = $this->root . '/src-' . $name;
        file_put_contents($path, "%PDF-1.4\n% test\n");
        return ['path' => $path, 'name' => $name];
    }

    /** @return list<array> parsed data rows of a CSV */
    private function csvRows(string $csv): array
    {
        $lines = array_map(fn($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", trim(ltrim($csv, "\xEF\xBB\xBF")))));
        return $lines;
    }

    private function insertOrder(string $number, float $total, string $status = 'paid'): void
    {
        self::$pdo->prepare("INSERT INTO orders (order_number, type, status, customer_name, customer_email, customer_phone,
                               delivery_type, items, subtotal_eur, shipping_eur, total_eur, payment_method, payment_status, lang, created_at)
                             VALUES (?, 'physical', 'confirmed', 'Иван', 'i@example.com', '', 'address', '[]', ?, 0, ?, 'card', ?, 'bg', '2031-05-10 10:00:00')")
            ->execute([$number, $total, $total, $status]);
        $this->order_ids[] = (int) self::$pdo->lastInsertId();
    }

    private function insertCardSale(string $code, float $amount, ?string $refunded_at = null): void
    {
        self::$pdo->prepare("INSERT INTO sumup_sales (transaction_id, transaction_code, sold_at, amount, `lines`, refunded_at)
                             VALUES (?, ?, '2031-05-12 14:00:00', ?, '[]', ?)")
            ->execute(['tx-' . bin2hex(random_bytes(6)), $code, $amount, $refunded_at]);
        $this->sumup_ids[] = (int) self::$pdo->lastInsertId();
    }

    // ── Card-reader sales ────────────────────────────────────────────────────

    public function test_card_reader_sales_are_in_the_report(): void
    {
        $GLOBALS['_docseq_config'] = [];
        $this->insertCardSale('CARD-PAID', 16.0);
        $this->insertCardSale('CARD-BACK', 8.0, '2031-05-13 09:00:00');

        $rows = array_column(monthly_report_rows(self::YEAR, self::MONTH), null, 'number');
        $this->assertSame(MONTHLY_REPORT_CARD_READER_LABEL, $rows['CARD-PAID']['label']);
        $this->assertSame('Платена', $rows['CARD-PAID']['status']);
        $this->assertSame(16.0, $rows['CARD-PAID']['amount']);
        $this->assertSame('Върната', $rows['CARD-BACK']['status'], 'a sale refunded in SumUp shows as returned');
    }

    public function test_the_total_counts_only_money_received(): void
    {
        $GLOBALS['_docseq_config'] = [];
        $this->insertOrder('SR-PAID', 30.0);
        $this->insertOrder('SR-REFUND', 12.0, 'refunded');
        $this->insertCardSale('SR-CARD', 5.0);

        $lines = $this->csvRows(generate_monthly_orders_csv(self::YEAR, self::MONTH));
        $total = array_values(array_filter($lines, fn($r) => ($r[2] ?? '') === 'Общо платено'));
        $this->assertCount(1, $total);
        $this->assertSame('35.00', $total[0][4]);
        $this->assertCount(6, $lines[0], 'a site on its own has no "Сайт" column');
    }

    // ── Two sites, one report ────────────────────────────────────────────────

    public function test_the_other_sites_month_is_in_the_home_report_with_its_documents(): void
    {
        $this->beClientSendingHome();
        $res = shared_report_push(self::YEAR, self::MONTH,
            [$this->row(), $this->row(['number' => 'LA-2', 'label' => 'Дарение (Ирис)', 'amount' => 10.0, 'recipient' => 'iris'])],
            [$this->pdf('INV-0000000042.pdf'), $this->pdf('DC-2031-0007.pdf')]);
        $this->assertTrue($res['ok'], $res['error']);

        $this->beHome();
        $this->insertOrder('HOME-1', 50.0);
        $lines = $this->csvRows(generate_monthly_orders_csv(self::YEAR, self::MONTH));
        $this->assertSame('Сайт', $lines[0][6]);
        $by_number = [];
        foreach ($lines as $l) if (isset($l[1]) && $l[1] !== '') $by_number[$l[1]] = $l;
        $this->assertSame(self::CLIENT, $by_number['LA-1'][6]);
        $this->assertSame('Дарение (Ирис)', $by_number['LA-2'][2]);
        $this->assertSame(monthly_report_site_name(), $by_number['HOME-1'][6]);

        $totals = array_column(array_filter($lines, fn($r) => str_starts_with($r[2] ?? '', 'Общо платено')), 4, 2);
        $this->assertSame('34.00', $totals['Общо платено — ' . self::CLIENT]);
        $this->assertSame('84.00', $totals['Общо платено']);

        $parts = shared_report_parts(self::$pdo, self::YEAR, self::MONTH);
        $this->assertSame('iris', $parts[self::CLIENT]['rows'][1]['recipient'], 'the recipient travels, for a partner report');

        $docs = shared_report_document_attachments(self::$pdo, self::YEAR, self::MONTH, $this->root);
        $this->assertSame(['INV-0000000042.pdf', 'DC-2031-0007.pdf'], array_column($docs, 'name'));
        $this->assertSame(['invoice', 'donation_cert'], array_column($docs, 'kind'));
        $this->assertStringStartsWith('%PDF-', file_get_contents($docs[0]['path']));
        $this->assertSame([], shared_report_missing(self::$pdo, self::YEAR, self::MONTH));
    }

    public function test_a_month_still_arriving_is_not_in_the_report_and_counts_as_missing(): void
    {
        $this->assertSame([self::CLIENT], shared_report_missing(self::$pdo, self::YEAR, self::MONTH));
        $res = shared_report_serve(self::$pdo, self::CLIENT, ['action' => 'report', 'period' => '2031-05',
            'rows' => [$this->row()], 'documents' => [['name' => 'INV-1.pdf', 'kind' => 'invoice']]], $this->root);
        $this->assertSame(200, $res['status']);
        $this->assertSame([], shared_report_parts(self::$pdo, self::YEAR, self::MONTH));
        $this->assertSame([self::CLIENT], shared_report_missing(self::$pdo, self::YEAR, self::MONTH));
    }

    public function test_sending_again_replaces_the_month(): void
    {
        $this->beClientSendingHome();
        $this->assertTrue(shared_report_push(self::YEAR, self::MONTH, [$this->row(), $this->row(['number' => 'LA-2'])], [])['ok']);
        $this->assertTrue(shared_report_push(self::YEAR, self::MONTH, [$this->row(['amount' => 8.0])], [])['ok']);
        $this->beHome();
        $rows = shared_report_parts(self::$pdo, self::YEAR, self::MONTH)[self::CLIENT]['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(8.0, (float) $rows[0]['amount']);
    }

    public function test_a_month_that_arrives_after_the_report_went_out_is_sent_on_its_own(): void
    {
        shared_report_mark_sent(self::$pdo, self::YEAR, self::MONTH);
        shared_report_serve(self::$pdo, self::CLIENT, ['action' => 'report', 'period' => '2031-05', 'rows' => [$this->row()], 'documents' => []], $this->root);
        $res = shared_report_serve(self::$pdo, self::CLIENT, ['action' => 'done', 'period' => '2031-05'], $this->root);
        $this->assertSame(200, $res['status']);
        $this->assertTrue($res['body']['late']);
    }

    public function test_when_the_home_site_refuses_the_month_the_sender_is_told(): void
    {
        $this->beClientSendingHome();
        $GLOBALS['_docseq_config']['key'] = str_repeat('z', 40); // not the home site's key
        $res = shared_report_push(self::YEAR, self::MONTH, [$this->row()], []);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('401', $res['error']);
    }

    // ── What the home site refuses ───────────────────────────────────────────

    public function test_refuses_bad_rows_documents_and_periods(): void
    {
        $serve = fn(array $req) => shared_report_serve(self::$pdo, self::CLIENT, $req + ['period' => '2031-05'], $this->root)['status'];

        $this->assertSame(400, $serve(['action' => 'report', 'period' => '2031-13', 'rows' => []]));
        $this->assertSame(400, $serve(['action' => 'report', 'rows' => [$this->row(['amount' => 'lots'])]]));
        $this->assertSame(400, $serve(['action' => 'report', 'rows' => [$this->row(['date' => '5 March'])]]));
        $this->assertSame(400, $serve(['action' => 'report', 'rows' => [$this->row(['customer' => "a\x01b"])]]));
        $this->assertSame(400, $serve(['action' => 'report', 'rows' => [], 'documents' => [['name' => '../../config.php']]]));
        $this->assertSame(400, $serve(['action' => 'report', 'rows' => [], 'documents' => [['name' => 'x.php']]]));
        $this->assertSame(409, $serve(['action' => 'document', 'name' => 'INV-1.pdf', 'pdf' => base64_encode('%PDF-1.4')]), 'documents only after the report');

        $this->assertSame(200, $serve(['action' => 'report', 'rows' => [], 'documents' => [['name' => 'INV-1.pdf']]]));
        $this->assertSame(400, $serve(['action' => 'document', 'name' => 'INV-2.pdf', 'pdf' => base64_encode('%PDF-1.4')]), 'only documents it named');
        $this->assertSame(400, $serve(['action' => 'document', 'name' => 'INV-1.pdf', 'pdf' => base64_encode('<?php echo 1;')]), 'only PDFs');
        $this->assertSame(400, $serve(['action' => 'nonsense']));
        $this->assertFileDoesNotExist(shared_report_dir($this->root, self::CLIENT, '2031-05') . '/INV-1.pdf');
    }

    public function test_a_spreadsheet_formula_from_the_other_site_cannot_run(): void
    {
        shared_report_serve(self::$pdo, self::CLIENT, ['action' => 'report', 'period' => '2031-05', 'documents' => [],
            'rows' => [$this->row(['customer' => '=HYPERLINK("http://evil.test","x")', 'label' => '+1+1'])]], $this->root);
        shared_report_serve(self::$pdo, self::CLIENT, ['action' => 'done', 'period' => '2031-05'], $this->root);

        $lines = $this->csvRows(generate_monthly_orders_csv(self::YEAR, self::MONTH));
        $row = array_values(array_filter($lines, fn($r) => ($r[1] ?? '') === 'LA-1'))[0];
        $this->assertStringStartsWith("'", $row[5]);
        $this->assertStringStartsWith("'", $row[2]);
    }

    public function test_the_folder_name_of_a_site_cannot_leave_the_documents_folder(): void
    {
        $dir = shared_report_dir('/site', '../../etc', '2031-05');
        $this->assertStringStartsWith('/site/documents/shared_reports/', $dir);
        $this->assertStringNotContainsString('..', $dir);
    }
}
