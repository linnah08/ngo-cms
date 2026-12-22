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
        order_insert($pdo, "INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,invoice_data,campaign_id)
                       VALUES (?, 'donation', 'new', 'Онлайн', 'o@example.org', '[]', 10, 0, 10, 'bank_transfer', 'paid', '{}', ?)",
            [$cid]);
        self::$orderIds[] = (int) $pdo->lastInsertId();

        $rows = campaign_bank_donations($pdo, $cid);
        $this->assertSame([$mine], array_map(fn($r) => (int) $r['id'], $rows));
        $this->assertSame('ref 1', $rows[0]['note']);
    }

    public function testTheCampaignListHasEveryPaidDonationOnlineAndByBankNewestFirst(): void
    {
        $cid   = $this->campaign();
        $other = $this->campaign();
        $bank  = $this->add($cid, ['bd_amount' => '40', 'bd_date' => '2026-11-01', 'bd_note' => 'ref 7']);
        $pdo   = get_pdo();
        $order = function (string $status, array $items, ?int $campaign, string $at) use ($pdo): int {
            $pdo->prepare("INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id,created_at)
                           VALUES (?, 'donation', 'new', 'Онлайн дарител', 'o@example.org', ?, 30, 0, 30, 'card', ?, ?, ?)")
                ->execute([generate_order_number(), json_encode($items), $status, $campaign, $at]);
            return self::$orderIds[] = (int) $pdo->lastInsertId();
        };
        // One payment split over two campaigns: only this campaign's part is listed.
        $split = $order('paid', [['type' => 'donation', 'amount_eur' => 20, 'campaign_id' => $cid], ['type' => 'donation', 'amount_eur' => 10, 'campaign_id' => $other]], null, '2026-12-05 10:00:00');
        $order('pending', [['type' => 'donation', 'amount_eur' => 30, 'campaign_id' => $cid]], null, '2026-12-06 10:00:00');   // not paid

        $rows = campaign_donation_list($cid);
        $this->assertSame([$split, $bank], array_column($rows, 'order_id'));
        $this->assertSame(['online', 'bank'], array_column($rows, 'kind'));
        $this->assertSame([20.0, 40.0], array_column($rows, 'amount'));
        $this->assertSame('ref 7', $rows[1]['note']);
        $this->assertSame(campaign_raised($cid), array_sum(array_column($rows, 'amount')), 'the list adds up to the raised amount');
        $this->assertSame('Банков превод', campaign_donation_kind_label('bank'));
        $this->assertSame([], campaign_donation_list($this->campaign()));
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

        order_insert($pdo, "INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,invoice_data,campaign_id)
                       VALUES (?, 'donation', 'new', 'Онлайн', 'o@example.org', '[]', 10, 0, 10, 'card', 'paid', '{}', ?)",
            [$cid]);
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

    // ── The name shown on the campaign's page ────────────────────────────────

    public function testPublicNameIsOptionalTrimmedAndLimited(): void
    {
        $this->assertSame('', campaign_bank_donation_parse($this->post(), '2026-12-06')['data']['public_name']);
        $this->assertSame('ООД Пример', campaign_bank_donation_parse($this->post(['bd_public_name' => "  ООД \n Пример "]), '2026-12-06')['data']['public_name']);
        $this->assertArrayHasKey('bd_public_name', campaign_bank_donation_parse($this->post(['bd_public_name' => str_repeat('я', 101)]), '2026-12-06')['errors']);
    }

    public function testPublicNameIsSavedChangedWithACertificateAndEmptied(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_public_name' => 'Пример']);
        $get = fn() => campaign_bank_donation_get(get_pdo(), $cid, $id)['public_name'];
        $this->assertSame('Пример', $get());
        $this->giveCertificate($id);
        $this->edit($cid, $id, $this->post(['bd_public_name' => 'Пример ООД']));
        $this->assertSame('Пример ООД', $get());
        $this->edit($cid, $id, $this->post(['bd_public_name' => '']));
        $this->assertSame('', $get(), 'emptying the field takes the name off the site');
    }

    public function testIncomeByMonthNamesOnlyTheCompaniesMeantToBeShown(): void
    {
        $cid = $this->campaign();
        $this->add($cid, ['bd_amount' => '50', 'bd_date' => '2026-11-03']);
        $this->add($cid, ['bd_amount' => '100', 'bd_date' => '2026-11-20', 'bd_public_name' => 'Пример']);
        $this->add($cid, ['bd_amount' => '10', 'bd_date' => '2026-11-21', 'bd_public_name' => 'Пример']);
        $this->add($cid, ['bd_amount' => '25,50', 'bd_date' => '2026-09-01', 'bd_donor_type' => 'company', 'bd_name' => 'Тиха фирма ООД', 'bd_eik' => '175074752']);

        $months = campaign_income_months(campaign_donation_list($cid));
        $this->assertSame(['2026-11', '2026-09'], array_column($months, 'month'));
        $this->assertSame([160.0, 25.5], array_column($months, 'donations'));
        $this->assertSame([['Пример'], []], array_column($months, 'names'));
        $this->assertStringNotContainsString('Мария', json_encode($months, JSON_UNESCAPED_UNICODE));
        $this->assertSame(campaign_raised($cid), round(array_sum(array_column($months, 'donations')), 2));
    }

    public function testMonthLabels(): void
    {
        $this->assertSame('Ноември 2026', campaign_month_label('2026-11', 'bg'));
        $this->assertSame('January 2027', campaign_month_label('2027-01', 'en'));
        $this->assertSame([], campaign_income_months([]));
    }

    // ── Editing ──────────────────────────────────────────────────────────────

    private function edit(int $cid, int $id, array $post): array
    {
        $pdo   = get_pdo();
        $entry = campaign_bank_donation_get($pdo, $cid, $id);
        $this->assertNotNull($entry);
        $p = campaign_bank_donation_parse(campaign_bank_donation_editable_post($entry, $post));
        if (!$p['errors']) $this->assertTrue(campaign_bank_donation_update($pdo, $cid, $id, $p['data']));
        return $p;
    }

    private function giveCertificate(int $id): void
    {
        get_pdo()->prepare("INSERT INTO documents (order_id, type, number, formatted_number, file_path) VALUES (?, 'donation_cert', 999998, '99998', 'x.pdf')")->execute([$id]);
    }

    public function testGetGivesTheFormValues(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_donor_type' => 'company', 'bd_name' => 'ООД Пример', 'bd_eik' => '175074752', 'bd_mol' => 'Иван',
                                 'bd_amount' => '25,5', 'bd_date' => '2026-11-03', 'bd_email' => 'f@example.org', 'bd_note' => 'ref 9']);
        $e = campaign_bank_donation_get(get_pdo(), $cid, $id);
        $this->assertSame(['ООД Пример', '25.50', '2026-11-03', 'f@example.org', 'ref 9', 'company', '175074752', 'Иван', false, null],
            [$e['name'], $e['amount'], $e['date'], $e['email'], $e['note'], $e['type'], $e['eik'], $e['mol'], $e['cert'], $e['cert_number']]);
    }

    public function testGetRefusesOtherCampaignAndOnlineOrders(): void
    {
        $pdo = get_pdo();
        $cid = $this->campaign();
        $id  = $this->add($cid);
        $this->assertNull(campaign_bank_donation_get($pdo, $this->campaign(), $id));
        order_insert($pdo, "INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,invoice_data,campaign_id)
                       VALUES (?, 'donation', 'new', 'Онлайн', 'o@example.org', '[]', 10, 0, 10, 'card', 'paid', '{}', ?)",
            [$cid]);
        $online = (int) $pdo->lastInsertId();
        self::$orderIds[] = $online;
        $this->assertNull(campaign_bank_donation_get($pdo, $cid, $online));
        $this->assertFalse(campaign_bank_donation_update($pdo, $cid, $online, campaign_bank_donation_parse($this->post())['data']));
    }

    public function testEditWithoutCertificateChangesEverythingAndTheTotal(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_amount' => '50']);
        $p = $this->edit($cid, $id, $this->post(['bd_name' => 'Мария Иванова', 'bd_amount' => '80', 'bd_date' => '2026-10-10',
                                                  'bd_email' => 'm@example.org', 'bd_note' => 'поправено']));
        $this->assertSame([], $p['errors']);
        $e = campaign_bank_donation_get(get_pdo(), $cid, $id);
        $this->assertSame(['Мария Иванова', '80.00', '2026-10-10', 'm@example.org', 'поправено'], [$e['name'], $e['amount'], $e['date'], $e['email'], $e['note']]);
        $this->assertSame(80.0, campaign_raised($cid));
        $st = get_pdo()->prepare('SELECT paid_at FROM orders WHERE id = ?');
        $st->execute([$id]);
        $this->assertStringStartsWith('2026-10-10', $st->fetchColumn());
    }

    public function testEditCompanyToPersonDropsCompanyDetails(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_donor_type' => 'company', 'bd_name' => 'ООД', 'bd_eik' => '175074752']);
        $this->edit($cid, $id, $this->post(['bd_donor_type' => 'individual', 'bd_name' => 'Иван']));
        $st = get_pdo()->prepare('SELECT invoice_data FROM orders WHERE id = ?');
        $st->execute([$id]);
        $inv = json_decode($st->fetchColumn(), true);
        $this->assertSame('individual', $inv['donor_type']);
        $this->assertArrayNotHasKey('eik', $inv);
        $this->assertArrayNotHasKey('company_name', $inv);
        $this->assertTrue($inv['manual_entry']);
    }

    public function testEditBadValuesSavesNothing(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_amount' => '50']);
        $p = $this->edit($cid, $id, $this->post(['bd_amount' => 'abc']));
        $this->assertArrayHasKey('bd_amount', $p['errors']);
        $this->assertSame(50.0, campaign_raised($cid));
    }

    public function testTickBoxMovesTheNotNeededMark(): void
    {
        $pdo = get_pdo();
        $cid = $this->campaign();
        $id  = $this->add($cid);   // no certificate → marked not needed
        $mark = fn() => (function () use ($pdo, $id) { $s = $pdo->prepare('SELECT donation_cert_not_needed_at FROM orders WHERE id = ?'); $s->execute([$id]); return $s->fetchColumn(); })();
        $this->assertNotNull($mark());
        $this->edit($cid, $id, $this->post(['bd_cert' => '1']));
        $this->assertNull($mark(), 'certificate wanted again');
        $this->edit($cid, $id, $this->post());
        $this->assertNotNull($mark(), 'not wanted after all');
    }

    public function testWithCertificateOnlyEmailAndNoteChange(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid, ['bd_name' => 'Мария', 'bd_amount' => '50', 'bd_date' => '2026-11-01']);
        $this->giveCertificate($id);
        $p = $this->edit($cid, $id, [
            'bd_name' => 'Друго име', 'bd_amount' => '999', 'bd_date' => '2026-01-01', 'bd_donor_type' => 'company', 'bd_eik' => '175074752',
            'bd_email' => 'new@example.org', 'bd_note' => 'нова бележка',
        ]);
        $this->assertSame([], $p['errors']);
        $e = campaign_bank_donation_get(get_pdo(), $cid, $id);
        $this->assertSame(['Мария', '50.00', '2026-11-01', 'individual', 'new@example.org', 'нова бележка', '99998'],
            [$e['name'], $e['amount'], $e['date'], $e['type'], $e['email'], $e['note'], $e['cert_number']]);
        $this->assertSame(50.0, campaign_raised($cid));
    }

    public function testWithCertificateABadEmailIsStillRefused(): void
    {
        $cid = $this->campaign();
        $id  = $this->add($cid);
        $this->giveCertificate($id);
        $this->assertArrayHasKey('bd_email', $this->edit($cid, $id, ['bd_email' => 'nope'])['errors']);
    }
}
