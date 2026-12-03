<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the DocumentGenerator base utilities and the three untested
 * concrete generators: InvoiceGenerator, ReceiptGenerator, CreditNoteGenerator.
 *
 * buildHtml() is protected, so each generator is subclassed to expose it.
 * No PDF rendering happens — only the HTML string is tested.
 */
#[Group('shop')]
#[Group('documents')]
final class DocumentGeneratorTest extends TestCase
{
    // ── Testable subclasses ───────────────────────────────────────────────────

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/InvoiceGenerator.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/ReceiptGenerator.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/CreditNoteGenerator.php';

        if (!class_exists('TestableInvoiceGenerator')) {
            eval('class TestableInvoiceGenerator extends InvoiceGenerator {
                public function html(array $o, array $i, array $d): string { return $this->buildHtml($o,$i,$d); }
                public static function callFmtEur(float $v): string { return self::fmtEur($v); }
                public static function callFmtDate(string $s): string { return self::fmtDate($s); }
                public static function callAmountWordsEur(float $v): string { return self::amountInWordsEur($v); }
            }');
        }
        if (!class_exists('TestableReceiptGenerator')) {
            eval('class TestableReceiptGenerator extends ReceiptGenerator {
                public function html(array $o, array $i, array $d): string { return $this->buildHtml($o,$i,$d); }
            }');
        }
        if (!class_exists('TestableCreditNoteGenerator')) {
            eval('class TestableCreditNoteGenerator extends CreditNoteGenerator {
                public function html(array $o, array $i, array $d): string { return $this->buildHtml($o,$i,$d); }
            }');
        }
    }

    // ── Shared fixtures ───────────────────────────────────────────────────────

    private function order(array $override = []): array
    {
        return array_merge([
            'id'             => 1,
            'order_number'   => 'OM-20260101-TEST',
            'customer_name'  => 'Мария Петрова',
            'customer_email' => 'maria@example.com',
            'total_eur'      => 35.99,
            'subtotal_eur'   => 29.99,
            'shipping_eur'   => 6.00,
            'payment_method' => 'card',
            'created_at'     => '2026-01-15 10:30:00',
            'invoice_data'   => '{}',
        ], $override);
    }

    private function items(array $override = []): array
    {
        return [array_merge([
            'type'        => 'product',
            'name_bg'     => 'Тениска с щампа',
            'quantity'    => 2,
            'price_eur'   => 14.99,
            'subtotal_eur'=> 29.99,
        ], $override)];
    }

    private function doc(array $override = []): array
    {
        return array_merge(['formatted_number' => '00099'], $override);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // DocumentGenerator base utilities
    // ═════════════════════════════════════════════════════════════════════════

    public function test_fmt_eur_includes_euro_symbol(): void
    {
        $this->assertStringContainsString('€', TestableInvoiceGenerator::callFmtEur(12.50));
    }

    public function test_fmt_eur_formats_two_decimals(): void
    {
        $this->assertStringContainsString('12.50', TestableInvoiceGenerator::callFmtEur(12.50));
    }

    public function test_fmt_date_formats_dd_mm_yyyy(): void
    {
        $this->assertSame('15.01.2026', TestableInvoiceGenerator::callFmtDate('2026-01-15 10:30:00'));
    }

    public function test_fmt_date_with_date_only_string(): void
    {
        $this->assertSame('01.06.2026', TestableInvoiceGenerator::callFmtDate('2026-06-01'));
    }

    public function test_amount_in_words_eur_contains_evro(): void
    {
        $this->assertStringContainsString('евро', TestableInvoiceGenerator::callAmountWordsEur(5.00));
    }

    public function test_amount_in_words_eur_with_cents(): void
    {
        $words = TestableInvoiceGenerator::callAmountWordsEur(5.50);
        $this->assertStringContainsString('50 цента', $words);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // InvoiceGenerator
    // ═════════════════════════════════════════════════════════════════════════

    public function test_invoice_contains_customer_name(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('Мария Петрова', $html);
    }

    public function test_invoice_contains_invoice_number(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('00099', $html);
    }

    public function test_invoice_contains_product_name(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('Тениска с щампа', $html);
    }

    public function test_invoice_contains_formatted_date(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('15.01.2026', $html);
    }

    public function test_late_invoice_is_dated_when_issued_with_the_sale_as_tax_event(): void
    {
        // An August order invoiced in December: the invoice's own date is December
        // (so its number stays in date order), the tax event is still the sale.
        $html = (new TestableInvoiceGenerator())->html(
            $this->order(['created_at' => '2026-08-14 09:00:00']), $this->items(),
            $this->doc(['issued_at' => '2026-12-03 11:20:00']));
        $this->assertMatchesRegularExpression('/Дата: <strong[^>]*>03\.12\.2026</', $html);
        $this->assertMatchesRegularExpression('/Дата на данъчното събитие: <strong[^>]*>14\.08\.2026</', $html);
        $this->assertDoesNotMatchRegularExpression('/>Дата: <strong[^>]*>14\.08\.2026</', $html);
    }

    public function test_invoice_without_issue_date_is_dated_today(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertMatchesRegularExpression('/Дата: <strong[^>]*>' . preg_quote(date('d.m.Y'), '/') . '</', $html);
    }

    public function test_receipt_number_is_dated_when_issued(): void
    {
        $html = (new TestableReceiptGenerator())->html(
            $this->order(['created_at' => '2026-08-14 09:00:00']), $this->items(),
            $this->doc(['issued_at' => '2026-12-03 11:20:00']));
        $this->assertStringContainsString('от дата&nbsp; 03.12.2026', $html);
        $this->assertStringContainsString('14.08.2026', $html, 'the order date is still shown');
    }

    public function test_regenerated_credit_note_keeps_its_issue_date(): void
    {
        $html = (new TestableCreditNoteGenerator())->html($this->order(), $this->items(),
            $this->doc(['source_formatted_number' => '00055', 'source_date' => '2026-01-10', 'issued_at' => '2026-02-20 10:00:00']));
        $this->assertStringContainsString('20.02.2026', $html);
    }

    public function test_invoice_shows_shipping_row_when_nonzero(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(['shipping_eur' => 5.00]), $this->items(), $this->doc());
        $this->assertStringContainsString('Доставка', $html);
    }

    public function test_invoice_hides_shipping_row_when_zero(): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(['shipping_eur' => 0.00]), $this->items(), $this->doc());
        $this->assertStringNotContainsString('Доставка', $html);
    }

    public static function invoicePaymentLabelProvider(): array
    {
        return [
            ['card',          'банкова карта'],
            ['bank_transfer', 'Банков превод'],
            ['cod',           'В брой'],
            ['iris',          'IRIS'],
        ];
    }

    #[DataProvider('invoicePaymentLabelProvider')]
    public function test_invoice_payment_label(string $method, string $expected): void
    {
        $html = (new TestableInvoiceGenerator())->html($this->order(['payment_method' => $method]), $this->items(), $this->doc());
        $this->assertStringContainsStringIgnoringCase($expected, $html);
    }

    public function test_invoice_uses_company_name_for_b2b(): void
    {
        $order = $this->order(['invoice_data' => json_encode([
            'company_name' => 'Тест ЕООД',
            'eik'          => '123456789',
        ])]);
        $html = (new TestableInvoiceGenerator())->html($order, $this->items(), $this->doc());
        $this->assertStringContainsString('Тест ЕООД', $html);
    }

    public function test_invoice_excludes_donation_from_total(): void
    {
        $items = [
            ['type' => 'product', 'name_bg' => 'Книга', 'quantity' => 1, 'price_eur' => 10.00, 'subtotal_eur' => 10.00],
            ['type' => 'donation', 'name_bg' => 'Дарение', 'quantity' => 1, 'price_eur' => 20.00, 'subtotal_eur' => 20.00, 'amount_eur' => 20.00],
        ];
        $order = $this->order(['total_eur' => 30.00, 'subtotal_eur' => 10.00, 'shipping_eur' => 0.00]);
        $html  = (new TestableInvoiceGenerator())->html($order, $items, $this->doc());
        // Invoice total should be 10 EUR, not 30 EUR
        $this->assertStringContainsString('10.00', $html);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // ReceiptGenerator
    // ═════════════════════════════════════════════════════════════════════════

    public function test_receipt_contains_customer_name(): void
    {
        $html = (new TestableReceiptGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('Мария Петрова', $html);
    }

    public function test_receipt_contains_receipt_number(): void
    {
        $html = (new TestableReceiptGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('00099', $html);
    }

    public function test_receipt_contains_product_name(): void
    {
        $html = (new TestableReceiptGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('Тениска с щампа', $html);
    }

    public function test_receipt_shows_shipping_when_nonzero(): void
    {
        $html = (new TestableReceiptGenerator())->html($this->order(['shipping_eur' => 5.00]), $this->items(), $this->doc());
        $this->assertStringContainsString('Доставка', $html);
    }

    public static function receiptPaymentLabelProvider(): array
    {
        return [
            ['card',          'Банкова карта'],
            ['bank_transfer', 'Банков превод'],
            ['cod',           'Наложен платеж'],
            ['iris',          'IRIS'],
        ];
    }

    #[DataProvider('receiptPaymentLabelProvider')]
    public function test_receipt_payment_label(string $method, string $expected): void
    {
        $html = (new TestableReceiptGenerator())->html($this->order(['payment_method' => $method]), $this->items(), $this->doc());
        $this->assertStringContainsString($expected, $html);
    }

    public function test_receipt_contains_order_number(): void
    {
        $html = (new TestableReceiptGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('OM-20260101-TEST', $html);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // CreditNoteGenerator
    // ═════════════════════════════════════════════════════════════════════════

    public function test_credit_note_contains_note_number(): void
    {
        $html = (new TestableCreditNoteGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('00099', $html);
    }

    public function test_credit_note_references_source_invoice_number(): void
    {
        $doc  = $this->doc(['source_formatted_number' => '00055', 'source_date' => '10.01.2026']);
        $html = (new TestableCreditNoteGenerator())->html($this->order(), $this->items(), $doc);
        $this->assertStringContainsString('00055', $html);
    }

    public function test_credit_note_uses_company_name_for_b2b(): void
    {
        $order = $this->order(['invoice_data' => json_encode(['company_name' => 'Клиент ООД'])]);
        $html  = (new TestableCreditNoteGenerator())->html($order, $this->items(), $this->doc());
        $this->assertStringContainsString('Клиент ООД', $html);
    }

    public function test_credit_note_excludes_donation_from_total(): void
    {
        $items = [
            ['type' => 'product', 'name_bg' => 'Книга', 'quantity' => 1, 'price_eur' => 10.00, 'subtotal_eur' => 10.00],
            ['type' => 'donation', 'amount_eur' => 15.00, 'name_bg' => 'Дарение', 'quantity' => 1, 'price_eur' => 15.00, 'subtotal_eur' => 15.00],
        ];
        $order = $this->order(['total_eur' => 25.00, 'subtotal_eur' => 10.00, 'shipping_eur' => 0.00]);
        $html  = (new TestableCreditNoteGenerator())->html($order, $items, $this->doc());
        $this->assertStringContainsString('10.00', $html);
    }

    public function test_credit_note_contains_product_name(): void
    {
        $html = (new TestableCreditNoteGenerator())->html($this->order(), $this->items(), $this->doc());
        $this->assertStringContainsString('Тениска с щампа', $html);
    }
}
