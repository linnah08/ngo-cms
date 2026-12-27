<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for the read-side logic extracted out of admin/order-view.php into
 * includes/order_view.php: ticket-path decoding, donation detection and the
 * print placement → cm measurement maths that was previously inlined (and
 * untestable) in the order item-row view.
 */
#[Group('admin')]
final class OrderViewLogicTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/order_view.php';
        require_once dirname(__DIR__, 2) . '/includes/mailer.php';
        require_once dirname(__DIR__, 2) . '/includes/email-templates.php';
    }

    // ── donation_cert_email ─────────────────────────────────────────────────

    /** The certificate email must not repeat the thank-you the donor got when they paid. */
    public function testCertEmailIsNotTheThankYouSentAtPayment(): void
    {
        $order  = ['order_number' => 'OM-1', 'customer_name' => 'Мария', 'total_eur' => '50.00', 'items' => '[]', 'lang' => 'bg'];
        $pledge = ['name' => 'Мария', 'pledge_number' => 'CP-1', 'amount_eur' => '50.00', 'lang' => 'bg'];
        foreach ([null, $pledge] as $p) {
            $mail = donation_cert_email($order, $p);
            $this->assertSame('donation-cert', $mail['key']);
            $this->assertNotSame(email_tpl_subject('donation-confirmation-customer', 'bg'), $mail['subject']);
            $this->assertNotSame(email_tpl_subject('campaign-confirmation', 'bg', ['pledge_number' => 'CP-1']), $mail['subject']);
            $this->assertStringContainsString('Мария', $mail['html']);
            $this->assertStringContainsString('50.00', $mail['html']);
            $this->assertStringNotContainsString('{{', $mail['subject'] . $mail['html']);
        }
    }

    public function testCertEmailIsInTheDonorsLanguage(): void
    {
        $order = ['order_number' => 'OM-1', 'customer_name' => 'Mary', 'total_eur' => '50.00', 'items' => '[]', 'lang' => 'en'];
        $this->assertStringContainsString('certificate', donation_cert_email($order, null)['subject']);
        $pledge = ['name' => 'Mary', 'pledge_number' => 'CP-1', 'amount_eur' => '50.00', 'lang' => 'en'];
        $this->assertStringContainsString('certificate', donation_cert_email(['lang' => 'bg'] + $order, $pledge)['subject']);
    }

    /** A shop order with a donation add-on: only the donated part is on the certificate. */
    public function testCertEmailShowsOnlyTheDonatedAmount(): void
    {
        $items = json_encode([['type' => 'physical', 'subtotal_eur' => 30], ['type' => 'donation', 'amount_eur' => 7, 'subtotal_eur' => 7]]);
        $order = ['order_number' => 'OM-1', 'customer_name' => 'Мария', 'total_eur' => '37.00', 'items' => $items, 'lang' => 'bg'];
        $html  = donation_cert_email($order, null)['html'];
        $this->assertStringContainsString('7.00', $html);
        $this->assertStringNotContainsString('37.00', $html);
    }

    public function testBothSendersUseTheCertificateEmail(): void
    {
        foreach (['admin/sign-document.php', 'admin/order-view.php'] as $f) {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $f);
            $this->assertStringContainsString('donation_cert_email($order, $pledge_row)', $src, $f);
        }
    }

    // ── order_ticket_paths ───────────────────────────────────────────────────

    public function testTicketPathsEmptyForNullOrEmpty(): void
    {
        $this->assertSame([], order_ticket_paths(null));
        $this->assertSame([], order_ticket_paths(''));
    }

    public function testTicketPathsDecodesJsonArray(): void
    {
        $this->assertSame(['a.pdf', 'b.pdf'], order_ticket_paths('["a.pdf","b.pdf"]'));
    }

    public function testTicketPathsWrapsBareScalarPath(): void
    {
        $this->assertSame(['ticket.pdf'], order_ticket_paths('ticket.pdf'));
    }

    // ── order_has_donation ───────────────────────────────────────────────────

    public function testHasDonationWhenOrderTypeIsDonation(): void
    {
        $this->assertTrue(order_has_donation('donation', []));
    }

    public function testHasDonationWhenAnyItemIsDonation(): void
    {
        $items = [['type' => 'physical'], ['type' => 'donation']];
        $this->assertTrue(order_has_donation('physical', $items));
    }

    public function testNoDonationForPhysicalOrderWithoutDonationItems(): void
    {
        $this->assertFalse(order_has_donation('physical', [['type' => 'physical']]));
    }

    // ── order_has_donation_sql ───────────────────────────────────────────────

    public function testDonationSqlCoversAddOnLinesWithAlias(): void
    {
        $sql = order_has_donation_sql('o');
        $this->assertStringContainsString("o.type = 'donation'", $sql);
        $this->assertStringContainsString("JSON_SEARCH(o.items, 'one', 'donation', NULL, '$[*].type')", $sql);
    }

    public function testDonationSqlRejectsUnsafeAlias(): void
    {
        $this->expectException(InvalidArgumentException::class);
        order_has_donation_sql('o; DROP TABLE orders');
    }

    // ── order_donation_amount ────────────────────────────────────────────────

    public function testOrderLineAmountReadsEveryWayALineWasStored(): void
    {
        $this->assertSame(12.5, order_line_amount(['amount_eur' => 12.5, 'price_eur' => 99]));
        $this->assertSame(40.0, order_line_amount(['subtotal_eur' => 40, 'price_eur' => 10, 'quantity' => 3]));
        $this->assertSame(70.0, order_line_amount(['price_eur' => 10, 'quantity' => 7]), 'old line: price × quantity');
        $this->assertSame(10.0, order_line_amount(['price_eur' => 10]), 'no quantity = one');
        $this->assertSame(0.0, order_line_amount(['name' => 'x']));
    }

    public function testAnOldMixedOrderCertifiesOnlyItsDonationLine(): void
    {
        $items = [['quantity' => 3, 'price_eur' => 3], ['quantity' => 7, 'price_eur' => 10, 'type' => 'donation']];
        $this->assertSame(70.0, order_donation_amount($items, 79.0), 'not the whole order total');
    }

    public function testDonationAmountFallsBackToOrderTotalWhenNoDonationItems(): void
    {
        // Dedicated donation orders store the amount as the order total, not a
        // line item, so the helper must fall back rather than return 0.
        $this->assertSame(25.0, order_donation_amount([], 25.0));
    }

    public function testDonationAmountSumsDonationItemsOnMixedOrder(): void
    {
        $items = [
            ['type' => 'physical', 'subtotal_eur' => 30.0],
            ['type' => 'donation', 'amount_eur' => 10.0],
        ];
        // Order total (40) includes the product price; only the donation
        // portion (10) should be reported.
        $this->assertSame(10.0, order_donation_amount($items, 40.0));
    }

    public function testDonationAmountSumsMultipleDonationItems(): void
    {
        $items = [
            ['type' => 'donation', 'amount_eur' => 5.0],
            ['type' => 'donation', 'amount_eur' => 7.5],
        ];
        $this->assertSame(12.5, order_donation_amount($items, 12.5));
    }

    public function testCertNeedsSignatureEmailShowsOnlyTheDonation(): void
    {
        $order = ['customer_name' => 'Ана', 'total_eur' => 40.0,
                  'items' => json_encode([['type' => 'physical', 'subtotal_eur' => 30.0], ['type' => 'donation', 'amount_eur' => 10.0]])];
        $document = ['formatted_number' => 'D-1'];
        $order_id = 1;
        ob_start(); include dirname(__DIR__, 2) . '/includes/emails/cert-needs-signature.php'; $html = ob_get_clean();
        $this->assertStringContainsString('10.00 €', $html);
        $this->assertStringNotContainsString('40.00 €', $html);
    }

    // ── order_print_spec ─────────────────────────────────────────────────────

    public function testPrintSpecComputesCmFromPlacementAndSize(): void
    {
        // scale 0.5 of a 40×60 cm garment, square design, centred horizontally.
        $pos   = ['scale' => 0.5, 'x' => 0.5, 'y' => 0.3];
        $sdims = ['w' => 40, 'h' => 60];
        $spec  = order_print_spec($pos, 1.0, $sdims, 'L');

        $this->assertSame('20 × 30 cm · 10 cm от ляво · 3 cm от горе · Размер: L', $spec);
    }

    public function testPrintSpecAppliesAspectRatioToHeight(): void
    {
        // ar = 2.0 → printed height doubles relative to a square design.
        $pos   = ['scale' => 0.5, 'x' => 0.5, 'y' => 0.5];
        $sdims = ['w' => 40, 'h' => 60];
        $spec  = order_print_spec($pos, 2.0, $sdims, '');

        $this->assertStringStartsWith('20 × 60 cm', $spec);
        $this->assertStringNotContainsString('Размер:', $spec); // no size suffix when empty
    }

    public function testPrintSpecFallsBackWhenSizeHasNoDimensions(): void
    {
        $pos = ['scale' => 0.5, 'x' => 0.5, 'y' => 0.5];
        $this->assertSame(
            'Добавете размери на тениската в продукта за да изчислим cm · Размер: M',
            order_print_spec($pos, 1.0, null, 'M')
        );
        // also when w is zero
        $this->assertStringStartsWith(
            'Добавете размери',
            order_print_spec($pos, 1.0, ['w' => 0, 'h' => 0], '')
        );
    }

    public function testPrintSpecClampsNegativeOffsetsToZero(): void
    {
        // A large design centred at x=0 would overflow left; offset clamps to 0 cm.
        $pos  = ['scale' => 0.8, 'x' => 0.0, 'y' => 0.0];
        $spec = order_print_spec($pos, 1.0, ['w' => 50, 'h' => 70], '');
        $this->assertStringContainsString('0 cm от ляво', $spec);
        $this->assertStringContainsString('0 cm от горе', $spec);
    }
}
