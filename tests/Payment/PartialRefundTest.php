<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Partial refunds — giving part of a paid order back without cancelling it.
 *
 * The case that started it: order LA-20261130-4134 was charged 9.41 € for
 * Speedy, the label cost 4.84 €, so 4.57 € had to go back to the customer.
 */
#[Group('payment')]
final class PartialRefundTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $order_ids = [];
    private static array $files = [];
    private static ?int $invoice_seq = null;

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/order_partial_refund.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/order_refund.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/CreditNoteGenerator.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/tests/Support/ScriptedDSK.php';
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/process_payment.php';
        self::$pdo = get_pdo();
        self::$invoice_seq = (int) self::$pdo->query("SELECT last_number FROM document_sequences WHERE type = 'invoice'")->fetchColumn();
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        if (self::$order_ids) {
            $in = implode(',', array_fill(0, count(self::$order_ids), '?'));
            foreach (self::$pdo->query("SELECT file_path FROM documents WHERE order_id IN (" . implode(',', array_map('intval', self::$order_ids)) . ")")->fetchAll(PDO::FETCH_COLUMN) as $f) {
                self::$files[] = $f;
            }
            self::$pdo->prepare("DELETE FROM documents WHERE order_id IN ($in)")->execute(self::$order_ids);
            self::$pdo->prepare("DELETE FROM orders WHERE id IN ($in)")->execute(self::$order_ids);
        }
        // Leave the invoice counter where it was, so real numbering is undisturbed
        if (self::$invoice_seq !== null) {
            self::$pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'invoice'")->execute([self::$invoice_seq]);
        }
        foreach (array_unique(self::$files) as $f) {
            if ($f && !str_starts_with($f, 'documents/test-')) @unlink(dirname(__DIR__, 2) . '/' . $f);
        }
    }

    private function needDb(): void
    {
        if (!self::$pdo) $this->markTestSkipped('No DB configured.');
    }

    /** A paid order like LA-20261130-4134: 120 € of packs + 9.41 € shipping. */
    private function paidOrder(string $method = 'card'): array
    {
        self::$pdo->prepare("
            INSERT INTO orders
              (order_number, type, status, lang, customer_name, customer_email, items,
               subtotal_eur, shipping_eur, total_eur, payment_method, payment_status, dsk_order_id)
            VALUES (?, 'physical', 'confirmed', 'bg', 'Тест Клиент', 'customer@example.com', ?,
                    120.00, 9.41, 129.41, ?, 'paid', ?)
        ")->execute([
            generate_order_number(),
            json_encode([['product_id' => 1, 'name_bg' => 'Лафетки', 'quantity' => 15, 'price_eur' => 8, 'subtotal_eur' => 120]]),
            $method,
            $method === 'card' ? 'dsk-partial-test' : null,
        ]);
        $id = (int) self::$pdo->lastInsertId();
        self::$order_ids[] = $id;
        return $this->fresh($id);
    }

    private function fresh(int $id): array
    {
        $stmt = self::$pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function withInvoice(array $order): void
    {
        self::$pdo->prepare("INSERT INTO documents (order_id, type, number, formatted_number, file_path) VALUES (?, 'invoice', 999999, '0000999999', 'documents/test-invoice.pdf')")
            ->execute([(int) $order['id']]);
    }

    /** DSK replies: deposited with $before cents refunded, then with $after cents refunded. */
    private function dsk(int $before, int $after, array $replies = []): ScriptedDSK
    {
        $st = fn(int $r) => ['orderStatus' => DSKBankPayment::STATUS_DEPOSITED, 'paymentAmountInfo' => ['refundedAmount' => $r]];
        return new ScriptedDSK([$st($before), $st($after)], $replies);
    }

    // ── Pure checks ──────────────────────────────────────────────────────────

    public function testInputChecks(): void
    {
        $this->assertNull(order_partial_refund_problem(129.41, '4.57', 'shipping'));
        $this->assertNull(order_partial_refund_problem(129.41, '4,57', 'shipping'), 'a comma works as the decimal point');
        $this->assertNull(order_partial_refund_problem(4.57, '4.57', 'shipping'), 'all that is left');
        $this->assertStringContainsString('най-много 4.57', (string) order_partial_refund_problem(4.57, '4.58', 'shipping'));
        $this->assertNotNull(order_partial_refund_problem(129.41, '0', 'shipping'));
        $this->assertNotNull(order_partial_refund_problem(129.41, '-1', 'shipping'));
        $this->assertNotNull(order_partial_refund_problem(129.41, '4.571', 'shipping'));
        $this->assertNotNull(order_partial_refund_problem(129.41, 'abc', 'shipping'));
        $this->assertNotNull(order_partial_refund_problem(129.41, '4.57', 'bogus'));
        $this->assertNotNull(order_partial_refund_problem(0.0, '1', 'shipping'));
    }

    public function testWhatCanStillBeReturned(): void
    {
        $paid = ['payment_status' => 'paid', 'status' => 'confirmed', 'total_eur' => '129.41'];
        $this->assertSame(129.41, order_refundable_eur($paid, 0.0));
        $this->assertSame(124.84, order_refundable_eur($paid, 4.57));
        $this->assertSame(0.0, order_refundable_eur(['status' => 'cancelled'] + $paid, 0.0));
        $this->assertSame(0.0, order_refundable_eur(['payment_status' => 'refunded'] + $paid, 0.0));
        $this->assertSame(0.0, order_refundable_eur(['payment_status' => 'pending'] + $paid, 0.0));
    }

    public function testCreditNoteLine(): void
    {
        $this->assertSame('Корекция — доставка (надплатена)', CreditNoteGenerator::refundLine('shipping', ' надплатена '));
        $this->assertSame('Корекция — артикул', CreditNoteGenerator::refundLine('item', ''));
    }

    // ── DSK: only the bank's refunded total confirms a partial refund ─────────

    public function testDskConfirmsByTheRefundedTotal(): void
    {
        $dsk = $this->dsk(0, 457);
        $r = $dsk->refundPart('x', 4.57);
        $this->assertTrue($r['ok']);
        $this->assertSame(['refund.do'], $dsk->actions());
        $this->assertSame(457, $dsk->sent[0]['amount'], 'the amount in cents, not the whole order');
    }

    public function testDskErrorButMoneyMovedStillCounts(): void
    {
        $dsk = $this->dsk(0, 457, ['refund.do' => ['errorCode' => '5', 'errorMessage' => 'timeout']]);
        $this->assertTrue($dsk->refundPart('x', 4.57)['ok']);
    }

    public function testDskOkButNothingMovedFails(): void
    {
        $this->assertFalse($this->dsk(0, 0)->refundPart('x', 4.57)['ok']);
    }

    public function testNoRefundUnlessThePaymentIsSettled(): void
    {
        $dsk = new ScriptedDSK([['orderStatus' => DSKBankPayment::STATUS_APPROVED, 'paymentAmountInfo' => ['refundedAmount' => 0]]]);
        $this->assertFalse($dsk->refundPart('x', 4.57)['ok']);
        $this->assertSame([], $dsk->actions());
    }

    // ── The whole flow ────────────────────────────────────────────────────────

    #[Group('db')]
    public function testCardRefundIsRecordedAndTheOrderStaysPaid(): void
    {
        $this->needDb();
        $order = $this->paidOrder();
        $res = order_partial_refund(self::$pdo, $order, '4.57', 'shipping', 'надплатена доставка', 'Тест', $this->dsk(0, 457));

        $this->assertTrue($res['ok'], $res['message']);
        // The test run never sends mail: the admin must hear that, not „got an email“.
        $this->assertStringNotContainsString('Клиентът получи имейл', $res['message']);
        $this->assertSame(['Клиентът не получи имейл. Пишете му от „Имейл до клиента“.'], $res['warnings']);
        $this->assertSame(4.57, order_refunded_eur(self::$pdo, (int) $order['id']));
        $this->assertSame('paid', $this->fresh((int) $order['id'])['payment_status']);

        $rows = order_refunds_list(self::$pdo, (int) $order['id']);
        $this->assertCount(1, $rows);
        $this->assertSame('card', $rows[0]['method']);
        $this->assertNull($rows[0]['doc_id'], 'no invoice, so no credit note');

        $mail = self::$pdo->prepare("SELECT COUNT(*) FROM order_emails WHERE order_id = ? AND template_key = 'order-refund-customer'");
        $mail->execute([(int) $order['id']]);
        $this->assertSame(1, (int) $mail->fetchColumn(), 'the customer is emailed');
    }

    #[Group('db')]
    public function testAnOrderWithoutAnEmailSaysNobodyWasTold(): void
    {
        $this->needDb();
        $order = $this->paidOrder();
        $order['customer_email'] = '';
        $res = order_partial_refund(self::$pdo, $order, '4.57', 'shipping', '', 'Тест', $this->dsk(0, 457));

        $this->assertTrue($res['ok'], $res['message']);
        $this->assertStringContainsString('без имейл', $res['message']);
        $this->assertStringNotContainsString('Клиентът получи имейл', $res['message']);
    }

    #[Group('db')]
    public function testBankNotConfirmingRecordsNothing(): void
    {
        $this->needDb();
        $order = $this->paidOrder();
        $res = order_partial_refund(self::$pdo, $order, '4.57', 'shipping', '', 'Тест', $this->dsk(0, 0));

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('не беше върната', $res['message']);
        $this->assertSame(0.0, order_refunded_eur(self::$pdo, (int) $order['id']));
    }

    #[Group('db')]
    public function testCannotReturnMoreThanIsLeft(): void
    {
        $this->needDb();
        $order = $this->paidOrder('iris');
        $this->assertTrue(order_partial_refund(self::$pdo, $order, '129', 'other', '', 'Тест')['ok']);
        $res = order_partial_refund(self::$pdo, $this->fresh((int) $order['id']), '1', 'other', '', 'Тест');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('0.41', $res['message']);
    }

    #[Group('db')]
    public function testReturningAllThatIsLeftMarksTheOrderRefunded(): void
    {
        $this->needDb();
        $order = $this->paidOrder('iris');
        $this->assertTrue(order_partial_refund(self::$pdo, $order, '100', 'item', '', 'Тест')['ok']);
        $this->assertSame('paid', $this->fresh((int) $order['id'])['payment_status']);
        $res = order_partial_refund(self::$pdo, $this->fresh((int) $order['id']), '29.41', 'item', '', 'Тест');
        $this->assertTrue($res['ok']);
        $this->assertSame('refunded', $this->fresh((int) $order['id'])['payment_status']);
        $this->assertSame('manual', order_refunds_list(self::$pdo, (int) $order['id'])[0]['method'], 'bank transfer: recorded, not sent');
    }

    #[Group('db')]
    public function testWithAnInvoiceACreditNoteIsIssuedForTheAmount(): void
    {
        $this->needDb();
        $order = $this->paidOrder();
        $this->withInvoice($order);

        $res = order_partial_refund(self::$pdo, $order, '4.57', 'shipping', 'надплатена', 'Тест', $this->dsk(0, 457));
        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(['Клиентът не получи имейл. Пишете му от „Имейл до клиента“.'], $res['warnings'], 'only the email, which tests never send');
        $this->assertStringContainsString('кредитно известие', $res['message']);

        $rows = order_refunds_list(self::$pdo, (int) $order['id']);
        $this->assertNotNull($rows[0]['doc_id']);
        $this->assertSame(self::$invoice_seq + 1, (int) $rows[0]['doc_number'], 'credit notes take the invoice numbering');

        // A later full credit note (on cancellation) subtracts what this one credited
        $credited = document_partial_credits(self::$pdo, (int) $order['id']);
        $this->assertSame([['formatted_number' => $rows[0]['doc_number'], 'amount_eur' => 4.57]], $credited);

        $path = self::$pdo->query('SELECT file_path FROM documents WHERE id = ' . (int) $rows[0]['doc_id'])->fetchColumn();
        $this->assertFileExists(dirname(__DIR__, 2) . '/' . $path, 'the credit note PDF is written');

        // ...and the full one can still be issued next to it (one order, two credit notes)
        $full = document_issue(self::$pdo, $this->fresh((int) $order['id']), json_decode($order['items'], true), 'credit_note', 0,
            ['already_credited' => $credited]);
        $this->assertNotSame($rows[0]['doc_number'], $full['formatted_number']);
        $this->assertFileExists($full['filepath']);
    }

    #[Group('db')]
    public function testThePartialRefundsCreditNoteIsListedUnderDocuments(): void
    {
        $this->needDb();
        $order = $this->paidOrder();
        $this->withInvoice($order);
        $res = order_partial_refund(self::$pdo, $order, '4.57', 'shipping', '', 'Тест', $this->dsk(0, 457));
        $this->assertTrue($res['ok'], $res['message']);
        $row = order_refunds_list(self::$pdo, (int) $order['id'])[0];

        $page = run_admin_page('admin/order-view.php', [], ['method' => 'GET', 'get' => ['id' => (int) $order['id']]]);
        $this->assertSame(200, $page['status']);
        $docs = substr($page['body'], (int) strpos($page['body'], '<h3 style="margin-top:0;font-size:1rem;">Документи</h3>'));
        $this->assertStringContainsString('Кредитни известия', $docs, 'shown in the Документи box, not only under Плащане');
        $this->assertStringContainsString('№ ' . $row['doc_number'], $docs);
        $this->assertStringContainsString('/admin/download-document.php?id=' . (int) $row['doc_id'], $docs);
        $this->assertDoesNotMatchRegularExpression('/(Warning|Notice|Deprecated|Fatal error):/', $page['body']);
    }

    #[Group('db')]
    public function testOrderPageRecordsARefundAndListsIt(): void
    {
        $this->needDb();
        $order = $this->paidOrder('iris');   // bank transfer: no DSK call from a page test
        $id    = (int) $order['id'];

        $page = run_admin_page('admin/order-view.php', [], ['method' => 'GET', 'get' => ['id' => $id]]);
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('id="partialRefundForm"', $page['body']);
        $this->assertStringContainsString('Отбележи като върната', $page['body'], 'not a card payment: the admin records it');
        $this->assertDoesNotMatchRegularExpression('/(Warning|Notice|Deprecated|Fatal error):/', $page['body']);

        $post = run_admin_page('admin/order-view.php',
            ['action' => 'partial_refund', 'refund_amount' => '4,57', 'refund_reason' => 'shipping', 'refund_note' => 'надплатена доставка'],
            ['get' => ['id' => $id]]);
        $this->assertSame(302, $post['status'], 'redirects, so a refresh cannot refund twice');
        $this->assertSame(4.57, order_refunded_eur(self::$pdo, $id));

        $again = run_admin_page('admin/order-view.php', [], ['method' => 'GET', 'get' => ['id' => $id]]);
        $this->assertStringContainsString('надплатена доставка', $again['body']);
        $this->assertStringContainsString('Върнати:', $again['body']);

        $bad = run_admin_page('admin/order-view.php',
            ['action' => 'partial_refund', 'refund_amount' => '500', 'refund_reason' => 'shipping', 'refund_note' => ''],
            ['get' => ['id' => $id]]);
        $this->assertSame(200, $bad['status']);
        $this->assertStringContainsString('най-много 124.84', $bad['body'], 'the problem is shown on the page');
        $this->assertStringContainsString('value="500"', $bad['body'], 'what the admin typed is kept');
    }

    #[Group('db')]
    public function testCancellingAfterAPartialRefundReturnsOnlyTheRest(): void
    {
        $this->needDb();
        $order = $this->paidOrder();
        $this->assertTrue(order_partial_refund(self::$pdo, $order, '4.57', 'shipping', '', 'Тест', $this->dsk(0, 457))['ok']);

        self::$pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([(int) $order['id']]);
        $dsk = new ScriptedDSK([DSKBankPayment::STATUS_DEPOSITED, DSKBankPayment::STATUS_REFUNDED]);
        $this->assertNull(order_return_card_payment(self::$pdo, $this->fresh((int) $order['id']), $dsk));
        $this->assertSame(12484, $dsk->sent[0]['amount'], '129.41 − 4.57 = 124.84 €');
    }
}
