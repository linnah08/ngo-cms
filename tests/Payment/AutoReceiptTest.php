<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The receipt (електронна бележка) is issued by itself when a shop order is
 * paid — by card, by IRIS, or when an admin marks it „Платено“ — once per
 * order, and only for orders the receipt button would allow (physical, no
 * company data). Company orders keep their manual invoice.
 */
#[Group('payment')]
#[Group('db')]
final class AutoReceiptTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $order_ids = [];
    private static ?int $receipt_seq = null;

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/auto_receipt.php';
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/process_payment.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/process_iris_result.php';
        self::$pdo = get_pdo();
        self::$receipt_seq = (int) self::$pdo->query("SELECT last_number FROM document_sequences WHERE type = 'receipt'")->fetchColumn();
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        if (self::$order_ids) {
            $in   = implode(',', array_fill(0, count(self::$order_ids), '?'));
            $docs = self::$pdo->prepare("SELECT file_path FROM documents WHERE order_id IN ($in)");
            $docs->execute(self::$order_ids);
            foreach ($docs->fetchAll(PDO::FETCH_COLUMN) as $f) {
                if ($f) @unlink($_SERVER['DOCUMENT_ROOT'] . '/' . $f);
            }
            self::$pdo->prepare("DELETE FROM documents WHERE order_id IN ($in)")->execute(self::$order_ids);
            self::$pdo->prepare("DELETE FROM order_emails WHERE order_id IN ($in)")->execute(self::$order_ids);
            self::$pdo->prepare("DELETE FROM orders WHERE id IN ($in)")->execute(self::$order_ids);
        }
        // Leave the receipt counter where it was, so real numbering is undisturbed
        if (self::$receipt_seq !== null) {
            self::$pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'receipt'")->execute([self::$receipt_seq]);
        }
    }

    protected function setUp(): void
    {
        // Receipts are numbered from this database's own counter, never a home site's
        $GLOBALS['_docseq_config'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_docseq_config']);
    }

    private function needDb(): void
    {
        if (!self::$pdo) $this->markTestSkipped('No DB configured.');
    }

    private function insertOrder(array $over = []): array
    {
        $d = $over + [
            'order_number'   => generate_order_number(),
            'type'           => 'physical',
            'status'         => 'new',
            'lang'           => 'bg',
            'customer_name'  => 'Тест Бележка',
            'customer_email' => 'receipt@example.com',
            'items'          => json_encode([['product_id' => 1, 'name_bg' => 'Тест', 'quantity' => 1, 'price_eur' => 20.0, 'subtotal_eur' => 20.0]]),
            'subtotal_eur'   => 20.00,
            'shipping_eur'   => 4.00,
            'total_eur'      => 24.00,
            'payment_method' => 'card',
            'payment_status' => 'pending',
            'invoice_data'   => null,
        ];
        self::$pdo->prepare('INSERT INTO orders (order_number, type, status, lang, customer_name, customer_email, items,
                                subtotal_eur, shipping_eur, total_eur, payment_method, payment_status, invoice_data)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$d['order_number'], $d['type'], $d['status'], $d['lang'], $d['customer_name'], $d['customer_email'],
                       $d['items'], $d['subtotal_eur'], $d['shipping_eur'], $d['total_eur'], $d['payment_method'],
                       $d['payment_status'], $d['invoice_data']]);
        $id = (int) self::$pdo->lastInsertId();
        self::$order_ids[] = $id;
        return $this->fresh($id);
    }

    private function fresh(int $id): array
    {
        $s = self::$pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC);
    }

    /** @return list<array> the order's receipts */
    private function receipts(int $order_id): array
    {
        $s = self::$pdo->prepare("SELECT * FROM documents WHERE order_id = ? AND type = 'receipt'");
        $s->execute([$order_id]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    private function dskPaid(array $order): array
    {
        return ['orderStatus' => DSKBankPayment::STATUS_DEPOSITED, 'orderNumber' => $order['order_number'] . '_1700000000',
                'amount' => (int) round((float) $order['total_eur'] * 100)];
    }

    private const B2B = '{"needs_invoice":true,"company_name":"Тест ООД","eik":"123456789"}';

    // ── which orders get one ─────────────────────────────────────────────────

    public function test_only_physical_orders_without_company_data_get_a_receipt(): void
    {
        $this->assertTrue(order_receipt_applies(['type' => 'physical', 'invoice_data' => null]));
        $this->assertTrue(order_receipt_applies(['type' => 'physical', 'invoice_data' => '']));
        $this->assertTrue(order_receipt_applies(['type' => 'physical', 'invoice_data' => '{"needs_invoice":false}']));
        $this->assertFalse(order_receipt_applies(['type' => 'physical', 'invoice_data' => self::B2B]), 'company orders get an invoice');
        $this->assertFalse(order_receipt_applies(['type' => 'physical', 'invoice_data' => '{broken']), 'damaged company data is left to a person');
        $this->assertFalse(order_receipt_applies(['type' => 'donation', 'invoice_data' => null]), 'donations get a certificate');
        $this->assertFalse(order_receipt_applies(['type' => 'pledge', 'invoice_data' => null]));
    }

    // ── issued once ──────────────────────────────────────────────────────────

    public function test_a_receipt_is_issued_once_however_often_it_is_asked_for(): void
    {
        $this->needDb();
        $order = $this->insertOrder(['payment_status' => 'paid']);

        $first = order_auto_receipt(self::$pdo, $order);
        $this->assertSame('issued', $first['status']);
        $this->assertFileExists($first['doc']['filepath']);

        $again = order_auto_receipt(self::$pdo, $order);
        $this->assertSame('exists', $again['status']);
        $this->assertSame($first['doc']['id'], $again['doc']['id']);
        $this->assertSame($first['doc']['formatted_number'], $again['doc']['formatted_number']);
        $this->assertFileExists($again['doc']['filepath'], 'the existing receipt can still be attached');
        $this->assertCount(1, $this->receipts((int) $order['id']));
    }

    public function test_a_company_order_gets_no_receipt(): void
    {
        $this->needDb();
        $order = $this->insertOrder(['payment_status' => 'paid', 'invoice_data' => self::B2B]);
        $this->assertSame('skipped', order_auto_receipt(self::$pdo, $order)['status']);
        $this->assertCount(0, $this->receipts((int) $order['id']));
    }

    public function test_damaged_items_do_not_stop_the_payment_and_say_why(): void
    {
        $this->needDb();
        $order  = $this->insertOrder(['payment_status' => 'paid', 'items' => '"not a list"']);
        $result = order_auto_receipt(self::$pdo, $order);
        $this->assertSame('failed', $result['status']);
        $this->assertNotSame('', $result['error']);
        $this->assertCount(0, $this->receipts((int) $order['id']));
    }

    // ── card ─────────────────────────────────────────────────────────────────

    public function test_a_card_payment_issues_the_receipt_and_emails_it_with_the_confirmation(): void
    {
        $this->needDb();
        $order = $this->insertOrder();
        process_dsk_result(self::$pdo, $order, 'dsk-receipt-1', $this->dskPaid($order));

        $receipts = $this->receipts((int) $order['id']);
        $this->assertCount(1, $receipts);

        $mail = self::$pdo->prepare("SELECT body, status FROM order_emails WHERE order_id = ? AND template_key = 'order-confirmation-customer'");
        $mail->execute([$order['id']]);
        $row = $mail->fetch(PDO::FETCH_ASSOC);
        $this->assertStringContainsString(basename($receipts[0]['file_path']), (string) $row['body'], 'the receipt is attached');
        // Tests never send mail, so the receipt is not marked as emailed — it
        // is marked only when the email really went out.
        $this->assertNull($receipts[0]['emailed_at']);
    }

    public function test_the_bank_callback_and_the_return_together_issue_one_receipt(): void
    {
        $this->needDb();
        $order = $this->insertOrder();
        // Both arrive holding the order as it was before either marked it paid
        process_dsk_result(self::$pdo, $order, 'dsk-receipt-2', $this->dskPaid($order));
        process_dsk_result(self::$pdo, $order + ['dsk_order_id' => 'dsk-receipt-2'], 'dsk-receipt-2', $this->dskPaid($order));

        $this->assertCount(1, $this->receipts((int) $order['id']));
        $mail = self::$pdo->prepare("SELECT COUNT(*) FROM order_emails WHERE order_id = ? AND template_key = 'order-confirmation-customer'");
        $mail->execute([$order['id']]);
        $this->assertSame(1, (int) $mail->fetchColumn(), 'one confirmation email');
    }

    public function test_a_paid_company_order_still_has_no_receipt(): void
    {
        $this->needDb();
        $order = $this->insertOrder(['invoice_data' => self::B2B]);
        process_dsk_result(self::$pdo, $order, 'dsk-receipt-3', $this->dskPaid($order));
        $this->assertSame('paid', $this->fresh((int) $order['id'])['payment_status']);
        $this->assertCount(0, $this->receipts((int) $order['id']));
    }

    public function test_a_receipt_that_cannot_be_issued_leaves_the_order_paid(): void
    {
        $this->needDb();
        // A site numbered by a home site that cannot be reached right now
        $GLOBALS['_docseq_config']    = ['url' => 'https://home.example', 'key' => str_repeat('k', 40)];
        $GLOBALS['_docseq_transport'] = fn (): array => ['status' => 0, 'json' => null, 'error' => 'timeout'];
        try {
            $order = $this->insertOrder();
            process_dsk_result(self::$pdo, $order, 'dsk-receipt-4', $this->dskPaid($order));
        } finally {
            unset($GLOBALS['_docseq_transport']);
        }
        $fresh = $this->fresh((int) $order['id']);
        $this->assertSame('paid', $fresh['payment_status']);
        $this->assertSame('confirmed', $fresh['status']);
        $this->assertCount(0, $this->receipts((int) $order['id']), 'the button on the order page issues it later');

        $mail = self::$pdo->prepare("SELECT COUNT(*) FROM order_emails WHERE order_id = ? AND template_key = 'order-confirmation-customer'");
        $mail->execute([$order['id']]);
        $this->assertSame(1, (int) $mail->fetchColumn(), 'the customer still gets the confirmation');
    }

    // ── IRIS ─────────────────────────────────────────────────────────────────

    public function test_an_iris_payment_issues_the_receipt(): void
    {
        $this->needDb();
        $order = $this->insertOrder(['payment_method' => 'iris']);
        process_iris_result(self::$pdo, $order, ['status' => 'CONFIRMED', 'sum' => $order['total_eur']]);

        $this->assertSame('paid', $this->fresh((int) $order['id'])['payment_status']);
        $receipts = $this->receipts((int) $order['id']);
        $this->assertCount(1, $receipts);
        $mail = self::$pdo->prepare("SELECT body FROM order_emails WHERE order_id = ? AND template_key = 'order-confirmation-customer'");
        $mail->execute([$order['id']]);
        $this->assertStringContainsString(basename($receipts[0]['file_path']), (string) $mail->fetchColumn(), 'the receipt is attached');
    }

    // ── admin marks it „Платено“ ─────────────────────────────────────────────

    private function markPaid(array $order, string $status = 'paid'): array
    {
        return run_admin_page('admin/order-view.php', ['action' => 'update_payment', 'payment_status' => $status], [
            'role'    => 'shop_admin',
            'get'     => ['id' => (string) $order['id']],
            'globals' => ['_docseq_config' => []],
        ]);
    }

    public function test_marking_a_cash_on_delivery_order_paid_issues_the_receipt_without_emailing_it(): void
    {
        $this->needDb();
        $order = $this->insertOrder(['payment_method' => 'cod']);
        $res   = $this->markPaid($order);

        $receipts = $this->receipts((int) $order['id']);
        $this->assertCount(1, $receipts);
        $this->assertNull($receipts[0]['emailed_at'], 'not emailed — the admin sends it if wanted');
        $this->assertStringContainsString('Издадена е електронна бележка № ' . $receipts[0]['formatted_number'], $res['body'] ?? $res['output'] ?? '');

        // Saving „Платено“ again does not issue a second one
        $this->markPaid($this->fresh((int) $order['id']));
        $this->assertCount(1, $this->receipts((int) $order['id']));
    }

    public function test_marking_an_order_pending_issues_nothing(): void
    {
        $this->needDb();
        $order = $this->insertOrder(['payment_method' => 'bank_transfer']);
        $this->markPaid($order, 'pending');
        $this->assertCount(0, $this->receipts((int) $order['id']));
    }
}
