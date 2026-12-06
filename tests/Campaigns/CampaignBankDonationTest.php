<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Bank-transfer donations typed in on a campaign (includes/campaign_bank_donations.php). */
#[Group('campaigns')]
final class CampaignBankDonationTest extends TestCase
{
    private static array $campaignIds = [];
    private static array $orderIds    = [];

    protected function setUp(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaign_bank_donations.php';
    }

    public static function tearDownAfterClass(): void
    {
        if (!function_exists('test_db_available') || !test_db_available()) return;
        $pdo = get_pdo();
        foreach (self::$orderIds as $id) {
            $pdo->prepare('DELETE FROM documents WHERE order_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
        foreach (self::$campaignIds as $id) $pdo->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function post(array $over = []): array
    {
        return $over + ['bd_name' => 'Мария Петрова', 'bd_amount' => '50', 'bd_date' => '2026-12-01', 'bd_email' => '', 'bd_note' => ''];
    }

    // ── Form checks (no DB) ──────────────────────────────────────────────────

    public function testValidMinimalForm(): void
    {
        $p = campaign_bank_donation_parse($this->post(), '2026-12-06');
        $this->assertSame([], $p['errors']);
        $this->assertSame('individual', $p['data']['type']);
        $this->assertFalse($p['data']['cert']);
    }

    public function testAmountAcceptsCommaAndSpaces(): void
    {
        $p = campaign_bank_donation_parse($this->post(['bd_amount' => '1 250,50']), '2026-12-06');
        $this->assertSame([], $p['errors']);
        $this->assertSame('1250.50', $p['data']['amount']);
    }

    public function testEachBadFieldGetsItsOwnMessage(): void
    {
        $p = campaign_bank_donation_parse([
            'bd_name' => '  ', 'bd_amount' => 'abc', 'bd_date' => '2026-02-31', 'bd_email' => 'not-an-email',
            'bd_note' => str_repeat('x', BANK_DONATION_NOTE_MAX + 1),
        ], '2026-12-06');
        $this->assertSame(['bd_name', 'bd_amount', 'bd_date', 'bd_email', 'bd_note'], array_keys($p['errors']));
    }

    public function testZeroNegativeAndHugeAmountsRefused(): void
    {
        foreach (['0', '0.00', '-5', '9999999'] as $a) {
            $this->assertArrayHasKey('bd_amount', campaign_bank_donation_parse($this->post(['bd_amount' => $a]), '2026-12-06')['errors'], $a);
        }
    }

    public function testFutureDateRefused(): void
    {
        $p = campaign_bank_donation_parse($this->post(['bd_date' => '2026-12-07']), '2026-12-06');
        $this->assertArrayHasKey('bd_date', $p['errors']);
    }

    public function testCompanyNeedsRealEik(): void
    {
        $missing = campaign_bank_donation_parse($this->post(['bd_donor_type' => 'company']), '2026-12-06');
        $this->assertArrayHasKey('bd_eik', $missing['errors']);
        $wrong = campaign_bank_donation_parse($this->post(['bd_donor_type' => 'company', 'bd_eik' => '123456789']), '2026-12-06');
        $this->assertArrayHasKey('bd_eik', $wrong['errors']);
        $ok = campaign_bank_donation_parse($this->post(['bd_donor_type' => 'company', 'bd_eik' => 'BG 175 074 752']), '2026-12-06');
        $this->assertSame([], $ok['errors']);
        $this->assertSame('175074752', $ok['data']['eik']);
    }

    public function testCompanyFieldsDroppedForAPerson(): void
    {
        $p = campaign_bank_donation_parse($this->post(['bd_eik' => '121000444', 'bd_mol' => 'X']), '2026-12-06');
        $this->assertSame('', $p['data']['eik']);
        $this->assertSame('', $p['data']['mol']);
    }

    public function testUnknownDonorTypeIsAPerson(): void
    {
        $this->assertSame('individual', campaign_bank_donation_parse($this->post(['bd_donor_type' => 'admin']), '2026-12-06')['data']['type']);
    }

    public function testInvoiceDataIsWhatTheCertificateReads(): void
    {
        $co = campaign_bank_donation_invoice_data(['type' => 'company', 'name' => 'ООД Пример', 'eik' => '121000444', 'mol' => 'Иван', 'note' => 'ref 7']);
        $this->assertSame('company', $co['donor_type']);
        $this->assertSame('ООД Пример', $co['company_name']);
        $this->assertSame('121000444', $co['eik']);
        $this->assertTrue($co['manual_entry']);
        $person = campaign_bank_donation_invoice_data(['type' => 'individual', 'name' => 'Мария', 'note' => '']);
        $this->assertSame('individual', $person['donor_type']);
        $this->assertArrayNotHasKey('eik', $person);
    }

    public function testManualMarkerOnlyOnDonations(): void
    {
        $inv = json_encode(['manual_entry' => true]);
        $this->assertTrue(order_is_manual_donation(['type' => 'donation', 'invoice_data' => $inv]));
        $this->assertFalse(order_is_manual_donation(['type' => 'physical', 'invoice_data' => $inv]));
        $this->assertFalse(order_is_manual_donation(['type' => 'donation', 'invoice_data' => '{"donor_type":"individual"}']));
        $this->assertFalse(order_is_manual_donation(['type' => 'donation', 'invoice_data' => null]));
    }

    // ── With the database ────────────────────────────────────────────────────

    private function campaign(): int
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        $id = campaign_save(['slug' => 'test-bank-' . bin2hex(random_bytes(4)), 'title' => 'Банков тест', 'goal_eur' => 1000, 'status' => 'active']);
        self::$campaignIds[] = $id;
        return $id;
    }

    private function add(int $cid, array $over = []): int
    {
        $p = campaign_bank_donation_parse($this->post($over));
        $this->assertSame([], $p['errors']);
        $id = campaign_bank_donation_add(get_pdo(), $cid, $p['data']);
        self::$orderIds[] = $id;
        return $id;
    }

    public function testDonationCountsInTheCampaignTotal(): void
    {
        $cid = $this->campaign();
        $this->assertSame(0.0, campaign_raised($cid));
        $this->add($cid, ['bd_amount' => '50']);
        $this->add($cid, ['bd_amount' => '25,50']);
        $this->assertSame(75.5, campaign_raised($cid));
    }

    public function testStoredAsPaidBankTransferOnTheTransferDay(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_date' => '2026-11-15', 'bd_email' => 'a@example.org', 'bd_note' => 'основание 42']);
        $st  = get_pdo()->prepare('SELECT * FROM orders WHERE id = ?');
        $st->execute([$id]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('donation', $o['type']);
        $this->assertSame('bank_transfer', $o['payment_method']);
        $this->assertSame('paid', $o['payment_status']);
        $this->assertSame((int) $cid, (int) $o['campaign_id']);
        $this->assertStringStartsWith('2026-11-15', $o['created_at']);
        $this->assertStringStartsWith('2026-11-15', $o['paid_at']);
        $this->assertSame('a@example.org', $o['customer_email']);
        $this->assertTrue(order_is_manual_donation($o));
        $this->assertNotNull($o['donation_cert_not_needed_at'], 'no certificate asked → off the „needs a certificate“ list');
    }

    public function testCertificateWantedLeavesItExpected(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_cert' => '1']);
        $st  = get_pdo()->prepare('SELECT donation_cert_not_needed_at FROM orders WHERE id = ?');
        $st->execute([$id]);
        $this->assertNull($st->fetchColumn());
    }

    public function testListShowsOnlyHandEnteredDonationsOfThisCampaign(): void
    {
        $cid   = $this->campaign();
        $other = $this->campaign();
        $mine  = $this->add($cid, ['bd_note' => 'ref 1']);
        $this->add($other);
        // A bank-transfer donation of this campaign that was not typed in here (e.g. the public form)
        $pdo = get_pdo();
        $pdo->prepare("INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,invoice_data,campaign_id)
                       VALUES (?, 'donation', 'new', 'Онлайн', 'o@example.org', '[]', 10, 0, 10, 'bank_transfer', 'paid', '{}', ?)")
            ->execute([generate_order_number(), $cid]);
        self::$orderIds[] = (int) $pdo->lastInsertId();

        $rows = campaign_bank_donations($pdo, $cid);
        $this->assertSame([$mine], array_map(fn($r) => (int) $r['id'], $rows));
        $this->assertSame('ref 1', $rows[0]['note']);
    }

    public function testDeleteRemovesItFromTheTotal(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_amount' => '40']);
        $this->assertNull(campaign_bank_donation_delete(get_pdo(), $cid, $id));
        $this->assertSame(0.0, campaign_raised($cid));
    }

    public function testDeleteRefusedWithCertificateOtherCampaignOrOnlineOrder(): void
    {
        $pdo = get_pdo();
        $cid = $this->campaign();
        $id  = $this->add($cid);

        $this->assertNotNull(campaign_bank_donation_delete($pdo, $this->campaign(), $id), 'wrong campaign');

        $pdo->prepare("INSERT INTO documents (order_id, type, number, formatted_number, file_path) VALUES (?, 'donation_cert', 999999, '999999', 'x.pdf')")->execute([$id]);
        $this->assertNotNull(campaign_bank_donation_delete($pdo, $cid, $id), 'has a certificate');

        $pdo->prepare("INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,invoice_data,campaign_id)
                       VALUES (?, 'donation', 'new', 'Онлайн', 'o@example.org', '[]', 10, 0, 10, 'card', 'paid', '{}', ?)")
            ->execute([generate_order_number(), $cid]);
        $online = (int) $pdo->lastInsertId();
        self::$orderIds[] = $online;
        $this->assertNotNull(campaign_bank_donation_delete($pdo, $cid, $online), 'online donation');

        $st = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE id IN (?, ?)');
        $st->execute([$id, $online]);
        $this->assertSame(2, (int) $st->fetchColumn());
    }

    public function testUnknownCampaignRefused(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        $this->expectException(InvalidArgumentException::class);
        campaign_bank_donation_add(get_pdo(), 999999999, campaign_bank_donation_parse($this->post())['data']);
    }
}
