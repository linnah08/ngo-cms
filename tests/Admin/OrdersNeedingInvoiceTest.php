<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The dashboard list „За фактуриране“: product orders whose customer asked for
 * an invoice at checkout and that don't have one yet.
 */
#[Group('admin')]
final class OrdersNeedingInvoiceTest extends TestCase
{
    private const PREFIX = 'TNINV-';

    private PDO $pdo;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/order_view.php';
        if (!test_db_available()) {
            $this->markTestSkipped('No test DB available.');
        }
        require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
        $this->pdo = get_pdo();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $this->pdo->prepare(
            "DELETE d FROM documents d JOIN orders o ON o.id = d.order_id WHERE o.order_number LIKE ?"
        )->execute([self::PREFIX . '%']);
        $this->pdo->prepare("DELETE FROM orders WHERE order_number LIKE ?")
            ->execute([self::PREFIX . '%']);
    }

    private const COMPANY = ['needs_invoice' => true, 'company_name' => 'Фирма ЕООД', 'eik' => '123456789'];

    private function insertOrder(
        string $suffix,
        ?array $invoice_data = self::COMPANY,
        string $type = 'physical',
        string $status = 'confirmed',
        string $payment_method = 'card',
        string $payment_status = 'paid',
    ): int {
        $this->pdo->prepare(
            "INSERT INTO orders
             (order_number, type, status, customer_name, customer_email,
              items, subtotal_eur, total_eur, payment_method, payment_status, invoice_data)
             VALUES (?, ?, ?, 'Иван Иванов', 'buyer@example.com', '[]', 30, 30, ?, ?, ?)"
        )->execute([
            self::PREFIX . $suffix, $type, $status, $payment_method, $payment_status,
            $invoice_data === null ? null : json_encode($invoice_data, JSON_UNESCAPED_UNICODE),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    private function addDocument(int $order_id, string $type): void
    {
        $this->pdo->prepare(
            "INSERT INTO documents (order_id, type, number, formatted_number, file_path)
             VALUES (?, ?, 99997, '99997', 'documents/test/test.pdf')"
        )->execute([$order_id, $type]);
    }

    /** @return array<string, array> order_number suffix => row, test rows only */
    private function needing(): array
    {
        $out = [];
        foreach (orders_needing_invoice($this->pdo) as $row) {
            if (str_starts_with($row['order_number'], self::PREFIX)) {
                $out[substr($row['order_number'], strlen(self::PREFIX))] = $row;
            }
        }
        return $out;
    }

    public function test_lists_only_orders_that_asked_for_an_invoice_and_have_none(): void
    {
        $this->insertOrder('WANTS');
        $this->insertOrder('COD', self::COMPANY, payment_method: 'cod', payment_status: 'pending');
        $this->insertOrder('NO-INVOICE', null);
        $this->insertOrder('UNTICKED', ['needs_invoice' => false]);
        $this->insertOrder('CANCELLED', status: 'cancelled');
        $this->insertOrder('UNPAID-CARD', payment_status: 'pending');
        $this->insertOrder('DONATION', type: 'donation');
        $issued = $this->insertOrder('ISSUED');
        $this->addDocument($issued, 'invoice');
        // A receipt or certificate is not an invoice: the order still waits.
        $receipt = $this->insertOrder('RECEIPT-ONLY');
        $this->addDocument($receipt, 'receipt');

        $this->assertSame(['WANTS', 'COD', 'RECEIPT-ONLY'], array_keys($this->needing()));
    }

    public function test_row_carries_company_name_and_drops_raw_invoice_data(): void
    {
        $this->insertOrder('WANTS');
        $this->insertOrder('NO-NAME', ['needs_invoice' => true]);

        $rows = $this->needing();

        $this->assertSame('Фирма ЕООД', $rows['WANTS']['company_name']);
        $this->assertSame('', $rows['NO-NAME']['company_name']);
        $this->assertArrayNotHasKey('invoice_data', $rows['WANTS']);
    }

    public function test_an_issued_invoice_takes_the_order_off_the_list(): void
    {
        $id = $this->insertOrder('WANTS');
        $this->assertArrayHasKey('WANTS', $this->needing());

        $this->addDocument($id, 'invoice');
        $this->assertSame([], $this->needing());
    }

    public function test_dashboard_shows_the_card_to_shop_staff(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/admin/dashboard.php');
        $this->assertMatchesRegularExpression('/if \(\$can_shop\) \{\s*\$uninvoiced_orders = orders_needing_invoice\(\$pdo\);/', $src);
        $this->assertStringContainsString('За фактуриране', $src);
    }
}
