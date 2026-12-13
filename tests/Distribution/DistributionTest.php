<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Distribution module — includes/distribution.php against the real schema.
 * Each test makes its own throwaway products so the ledgers start at zero;
 * everything it creates is removed in tearDownAfterClass.
 */
#[Group('distribution')]
#[Group('db')]
final class DistributionTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $product_ids     = [];
    private static array $distributor_ids = [];
    private static array $order_ids       = [];
    private static ?int  $sequence_before = null;
    private static string $tmp_root       = '';

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/distribution.php';
        if (!test_db_available()) return;
        self::$pdo = get_pdo();
        try {
            self::$pdo->query('SELECT 1 FROM distribution_batches LIMIT 1');
        } catch (PDOException $e) {
            self::$pdo = null; // migration 041 not applied on this DB
            return;
        }
        $seq = self::$pdo->query("SELECT last_number FROM document_sequences WHERE type = 'distribution_protocol'")->fetchColumn();
        self::$sequence_before = $seq === false ? null : (int) $seq;
        self::$tmp_root = sys_get_temp_dir() . '/dist_test_' . bin2hex(random_bytes(4));
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        $pdo = self::$pdo;
        $in  = fn(array $ids) => implode(',', array_fill(0, count($ids), '?'));
        if (self::$order_ids) {
            $pdo->prepare('DELETE FROM orders WHERE id IN (' . $in(self::$order_ids) . ')')->execute(self::$order_ids);
        }
        if (self::$product_ids) {
            $p = self::$product_ids;
            foreach (['distribution_sales', 'distribution_allocations', 'distribution_batches', 'product_variants'] as $t) {
                $pdo->prepare("DELETE FROM $t WHERE product_id IN (" . $in($p) . ')')->execute($p);
            }
            $pdo->prepare('DELETE FROM products WHERE id IN (' . $in($p) . ')')->execute($p);
        }
        if (self::$distributor_ids) {
            $d = self::$distributor_ids;
            $pdo->prepare('DELETE FROM distribution_distributors WHERE id IN (' . $in($d) . ')')->execute($d);
        }
        if (self::$sequence_before !== null) {
            $pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'distribution_protocol'")
                ->execute([self::$sequence_before]);
        }
        if (self::$tmp_root && is_dir(self::$tmp_root)) {
            exec('rm -rf ' . escapeshellarg(self::$tmp_root));
        }
    }

    protected function setUp(): void
    {
        if (!self::$pdo) $this->markTestSkipped('No DB with the distribution tables (migration 041).');
    }

    // ── helpers ────────────────────────────────────────────────────────────────

    private function product(int $stock = 0, string $type = 'standard', float $price = 10.0): int
    {
        self::$pdo->prepare('INSERT INTO products (slug, name_bg, name_en, price_eur, stock, active, `type`) VALUES (?, ?, ?, ?, ?, 1, ?)')
            ->execute(['test-dist-' . bin2hex(random_bytes(5)), 'Тестова книга', 'Test book', $price, $stock, $type]);
        return self::$product_ids[] = (int) self::$pdo->lastInsertId();
    }

    private function variant(int $product_id, string $label, int $stock = 0): int
    {
        self::$pdo->prepare('INSERT INTO product_variants (product_id, label_bg, label_en, attributes, stock, active, sort_order) VALUES (?, ?, ?, ?, ?, 1, 0)')
            ->execute([$product_id, $label, $label, '{}', $stock]);
        return (int) self::$pdo->lastInsertId();
    }

    private function distributor(string $name = 'Книжарница Тест'): int
    {
        return self::$distributor_ids[] = distribution_create_distributor(self::$pdo, $name, '123456789', 'Иван', 'ул. Тест 1', 'shop@example.test');
    }

    private function batch(int $pid, int $qty, ?int $vid = null): int
    {
        $r = distribution_create_batch(self::$pdo, $pid, $vid, $qty, '2026-01-10', 'тест');
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        return $r['id'];
    }

    private function alloc(int $pid, string $dest, int $qty, array $o = []): array
    {
        return distribution_create_allocation(
            self::$pdo, $pid, $o['variant'] ?? null, $dest, $o['distributor'] ?? null, $qty,
            $o['price'] ?? 10.0, $o['date'] ?? '2026-02-01', null, $o['shop'] ?? false, $o['recipient'] ?? null
        );
    }

    /** Lines of one product from variant_id => quantity. */
    private function lines(int $pid, array $map, float $price = 0.0): array
    {
        $out = [];
        foreach ($map as $vid => $q) $out[] = ['product_id' => $pid, 'variant_id' => $vid ?: null, 'quantity' => $q, 'unit_price_eur' => $price];
        return $out;
    }

    // ── pure helpers ───────────────────────────────────────────────────────────

    public function testDateValidation(): void
    {
        $this->assertSame('2026-02-28', distribution_date('2026-02-28'));
        $this->assertNull(distribution_date('2026-02-30'));
        $this->assertNull(distribution_date('28.02.2026'));
        $this->assertNull(distribution_date(''));
    }

    public function testDistributorValidation(): void
    {
        $this->assertNull(distribution_distributor_error('Книжарница', '123', null));
        $this->assertStringContainsString('име', distribution_distributor_error(' ', '123', null));
        $this->assertStringContainsString('ЕИК', distribution_distributor_error('Книжарница', '', null));
        $this->assertStringContainsString('Имейл', distribution_distributor_error('Книжарница', '123', 'not-an-email'));
        $this->assertNotNull(distribution_distributor_error('Книжарница', str_repeat('1', 21), null));
    }

    // ── items ──────────────────────────────────────────────────────────────────

    public function testItemRules(): void
    {
        $plain = $this->product();
        $var   = $this->product(0, 'variant');
        $v1    = $this->variant($var, 'Синя');
        $other = $this->variant($this->product(0, 'variant'), 'Чужда');

        $this->assertNull(distribution_item_error(self::$pdo, $plain, null));
        $this->assertNotNull(distribution_item_error(self::$pdo, $plain, $v1), 'a plain product takes no variant');
        $this->assertNotNull(distribution_item_error(self::$pdo, $var, null), 'a variant product needs its variant');
        $this->assertNotNull(distribution_item_error(self::$pdo, $var, $other), 'another product\'s variant is refused');
        $this->assertNull(distribution_item_error(self::$pdo, $var, $v1));
        $this->assertNotNull(distribution_item_error(self::$pdo, 999999999, null));

        $this->assertSame('Тестова книга (Синя)', distribution_item_label(self::$pdo, $var, $v1));
        $items = distribution_product_items(self::$pdo, distribution_product(self::$pdo, $var));
        $this->assertSame([$v1], array_column($items, 'variant_id'));
        $this->assertSame([null], array_column(distribution_product_items(self::$pdo, distribution_product(self::$pdo, $plain)), 'variant_id'));
    }

    // ── batches + pool ─────────────────────────────────────────────────────────

    public function testBatchesFeedThePoolAndCannotShrinkBelowAllocated(): void
    {
        $pid = $this->product();
        $b   = $this->batch($pid, 100);
        $this->batch($pid, 50);
        $this->assertSame(150, distribution_available(self::$pdo, $pid, null));

        $this->assertFalse(distribution_create_batch(self::$pdo, $pid, null, 0, '2026-01-01')['ok']);
        $this->assertFalse(distribution_create_batch(self::$pdo, $pid, null, 5, 'вчера')['ok']);

        $this->assertTrue($this->alloc($pid, 'personal', 120)['ok']);
        $r = distribution_update_batch(self::$pdo, $b, 60, '2026-01-10');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('70', $r['error'], 'tells the smallest allowed quantity');
        $this->assertTrue(distribution_update_batch(self::$pdo, $b, 70, '2026-01-11', 'поправено')['ok']);
        $this->assertSame(0, distribution_available(self::$pdo, $pid, null));
    }

    public function testVariantsKeepSeparateLedgers(): void
    {
        $pid = $this->product(0, 'variant');
        $a   = $this->variant($pid, 'A');
        $b   = $this->variant($pid, 'B');
        $this->batch($pid, 10, $a);
        $this->batch($pid, 3, $b);

        $r = $this->alloc($pid, 'personal', 5, ['variant' => $b]);
        $this->assertFalse($r['ok'], 'B only has 3 even though A has 10');
        $this->assertTrue($this->alloc($pid, 'personal', 3, ['variant' => $b])['ok']);
        $this->assertSame(10, distribution_available(self::$pdo, $pid, $a));
        $this->assertSame(0, distribution_available(self::$pdo, $pid, $b));

        $sum = distribution_product_summary(self::$pdo, distribution_product(self::$pdo, $pid));
        $this->assertCount(2, $sum['items']);
        $this->assertSame(13, $sum['total']['produced']);
        $this->assertSame(10, $sum['total']['available']);
    }

    public function testSummarySplitsProducedIntoSoldDistributorsRemainingAndSamples(): void
    {
        $pid = $this->product(0, 'variant');
        $a   = $this->variant($pid, 'A');
        $b   = $this->variant($pid, 'B');
        $d   = $this->distributor();
        $this->batch($pid, 100, $a);
        $this->batch($pid, 20, $b);

        $this->assertTrue($this->alloc($pid, 'distributor', 15, ['variant' => $a, 'distributor' => $d])['ok']);
        $this->assertTrue($this->alloc($pid, 'online', 40, ['variant' => $a, 'shop' => true])['ok']);
        $this->assertTrue($this->alloc($pid, 'personal', 12, ['variant' => $a])['ok']);
        $this->assertTrue($this->alloc($pid, 'sample', 3, ['variant' => $a, 'recipient' => 'Училище'])['ok']);
        $this->assertTrue(distribution_record_sale(self::$pdo, $d, $pid, $a, 6, '2026-03-01', false)['ok']);
        // Checkout (orders, tickets…) takes 9 off the shelf.
        distribution_adjust_online_stock(self::$pdo, $pid, $a, -9);

        $s = distribution_item_summary(self::$pdo, $pid, $a);
        $this->assertSame(9, $s['sold_online']);
        $this->assertSame(6 + 12 + 9, $s['sold']);
        $this->assertSame(15 - 6, $s['with_distributors']);
        $this->assertSame(30 + 31, $s['remaining'], 'unallocated 30 + 31 still in the shop');
        $this->assertSame(0, $s['shop_surplus']);
        $this->assertSame(100, $s['sold'] + $s['with_distributors'] + $s['remaining'] + $s['to_samples']);

        // Stock typed straight into the shop, with no 'online' record behind it.
        distribution_set_online_stock(self::$pdo, $pid, $b, 5);
        $s = distribution_item_summary(self::$pdo, $pid, $b);
        $this->assertSame(0, $s['sold_online'], 'never negative');
        $this->assertSame(5, $s['shop_surplus']);
        $this->assertSame(25, $s['remaining']);

        $sum = distribution_product_summary(self::$pdo, distribution_product(self::$pdo, $pid));
        $this->assertSame(27, $sum['total']['sold']);
        $this->assertSame(86, $sum['total']['remaining']);
    }

    // ── allocations ────────────────────────────────────────────────────────────

    public function testDistributorAllocationChecksPoolAndDistributor(): void
    {
        $pid = $this->product();
        $d   = $this->distributor();
        $this->batch($pid, 20);

        $this->assertFalse($this->alloc($pid, 'distributor', 5)['ok'], 'needs a distributor');
        $this->assertFalse($this->alloc($pid, 'distributor', 21, ['distributor' => $d])['ok'], 'more than produced');
        $this->assertFalse($this->alloc($pid, 'distributor', 5, ['distributor' => $d, 'price' => 0])['ok'], 'needs a price');
        $this->assertFalse($this->alloc($pid, 'teleport', 5)['ok']);

        $r = $this->alloc($pid, 'distributor', 12, ['distributor' => $d]);
        $this->assertTrue($r['ok']);
        $this->assertSame(['allocated' => 12, 'sold' => 0, 'unsold' => 12], distribution_distributor_stock(self::$pdo, $d, $pid, null));
        $this->assertSame(8, distribution_available(self::$pdo, $pid, null));

        distribution_set_distributors_active(self::$pdo, [$d], false);
        $r = $this->alloc($pid, 'distributor', 1, ['distributor' => $d]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('архивиран', $r['error']);
        $this->assertSame(1, distribution_set_distributors_active(self::$pdo, [$d, 0, -4], true));
    }

    public function testOnlineAllocationAddsToShopStockOnlyWhenAsked(): void
    {
        $pid = $this->product(2);
        $this->batch($pid, 30);

        $this->assertTrue($this->alloc($pid, 'online', 10)['ok']);
        $this->assertSame(2, distribution_online_stock(self::$pdo, $pid, null), 'records only — shop stock untouched');

        $this->assertTrue($this->alloc($pid, 'online', 5, ['shop' => true])['ok']);
        $this->assertSame(7, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(15, distribution_total_allocated(self::$pdo, $pid, null, 'online'));
        $this->assertSame(15, distribution_available(self::$pdo, $pid, null));
    }

    public function testPersonalSaleFromShopMovesStockOutOfTheShop(): void
    {
        $pid = $this->product();
        $this->batch($pid, 20);
        $this->assertTrue($this->alloc($pid, 'online', 6, ['shop' => true])['ok']);
        $this->assertTrue($this->alloc($pid, 'online', 4, ['shop' => true])['ok']);
        $this->assertSame(10, distribution_online_stock(self::$pdo, $pid, null));

        $r = $this->alloc($pid, 'personal', 11, ['shop' => true]);
        $this->assertFalse($r['ok'], 'only 10 were sent to the shop');

        $this->assertTrue($this->alloc($pid, 'personal', 5, ['shop' => true])['ok']);
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(5, distribution_total_allocated(self::$pdo, $pid, null, 'online'), 'newest online rows shrink first');
        $this->assertSame(10, distribution_available(self::$pdo, $pid, null), 'pool untouched');

        // Live stock lower than the records (sold online meanwhile) blocks it.
        distribution_set_online_stock(self::$pdo, $pid, null, 1);
        $r = $this->alloc($pid, 'personal', 3, ['shop' => true]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('само 1', $r['error']);
    }

    public function testDistributorHandoverTakesPacksFromTheShopWhenTicked(): void
    {
        $pid = $this->product(40);   // shop stock kept by hand, nothing recorded as sent to the shop
        $d   = $this->distributor();
        $this->batch($pid, 50);

        $this->assertTrue($this->alloc($pid, 'distributor', 5, ['distributor' => $d, 'shop' => true])['ok']);
        $this->assertSame(35, distribution_online_stock(self::$pdo, $pid, null), 'the shop has 5 fewer');
        $this->assertSame(45, distribution_available(self::$pdo, $pid, null), 'not covered by shop records, so the pool pays');

        // Packs recorded as sent to the shop are taken from those records, not the pool.
        $this->assertTrue($this->alloc($pid, 'online', 10)['ok']);
        $this->assertTrue($this->alloc($pid, 'distributor', 4, ['distributor' => $d, 'shop' => true])['ok']);
        $this->assertSame(31, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(6, distribution_total_allocated(self::$pdo, $pid, null, 'online'));
        $this->assertSame(35, distribution_available(self::$pdo, $pid, null), 'pool unchanged by the second handover');

        $r = $this->alloc($pid, 'distributor', 32, ['distributor' => $d, 'shop' => true]);
        $this->assertFalse($r['ok'], 'more than the shop holds');
        $this->assertStringContainsString('само 31', $r['error']);

        $this->assertTrue($this->alloc($pid, 'distributor', 2, ['distributor' => $d])['ok'], 'unticked: pool only');
        $this->assertSame(31, distribution_online_stock(self::$pdo, $pid, null));
    }

    public function testSampleComesOffTheShopWhenTicked(): void
    {
        $pid = $this->product();
        $this->batch($pid, 10);
        $this->assertTrue($this->alloc($pid, 'online', 8, ['shop' => true])['ok']); // pool 2, shop 8

        $this->assertFalse($this->alloc($pid, 'sample', 2, ['shop' => true])['ok'], 'needs a recipient');
        $r = $this->alloc($pid, 'sample', 9, ['recipient' => 'Училище', 'shop' => true]);
        $this->assertFalse($r['ok'], 'the shop holds only 8');
        $this->assertStringContainsString('само 8', $r['error']);

        // Ticked: the samples leave the shop even though the pool has some.
        $r = $this->alloc($pid, 'sample', 5, ['recipient' => 'Училище', 'price' => 99, 'shop' => true]);
        $this->assertTrue($r['ok']);
        $this->assertSame(3, distribution_online_stock(self::$pdo, $pid, null), 'shop count goes down by the samples');
        $this->assertSame(3, distribution_total_allocated(self::$pdo, $pid, null, 'online'));
        $this->assertSame(2, distribution_available(self::$pdo, $pid, null), 'pool untouched');
        $row = self::$pdo->query('SELECT unit_price_eur, sample_recipient FROM distribution_allocations WHERE id = ' . (int) $r['id'])->fetch();
        $this->assertSame(0.0, (float) $row['unit_price_eur'], 'samples are free');
        $this->assertSame('Училище', $row['sample_recipient']);

        // Unticked: pool only, shop untouched — and too many says so plainly.
        $this->assertTrue($this->alloc($pid, 'sample', 2, ['recipient' => 'Читалище'])['ok']);
        $this->assertSame(3, distribution_online_stock(self::$pdo, $pid, null));
        $r = $this->alloc($pid, 'sample', 1, ['recipient' => 'Читалище']);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('отметката', $r['error']);
    }

    public function testSampleAndPersonalComeOffShopStockKeptByHand(): void
    {
        // Shop stock typed in on the product, nothing recorded as sent to the shop:
        // the items still leave the shop count, and the pool covers the records.
        $pid = $this->product(12);
        $this->batch($pid, 20);

        $this->assertTrue($this->alloc($pid, 'sample', 3, ['recipient' => 'Партньор', 'shop' => true])['ok']);
        $this->assertTrue($this->alloc($pid, 'personal', 4, ['shop' => true])['ok']);
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(13, distribution_available(self::$pdo, $pid, null));
    }

    public function testUpdateAllocationLimits(): void
    {
        $pid = $this->product();
        $d   = $this->distributor();
        $this->batch($pid, 10);
        $id = $this->alloc($pid, 'distributor', 6, ['distributor' => $d])['id'];
        $this->assertTrue(distribution_record_sale(self::$pdo, $d, $pid, null, 4, '2026-03-01', false)['ok']);

        $this->assertFalse(distribution_update_allocation(self::$pdo, $id, 11, 10.0, '2026-02-01')['ok'], 'more than produced');
        $r = distribution_update_allocation(self::$pdo, $id, 3, 10.0, '2026-02-01');
        $this->assertFalse($r['ok'], 'below what was already sold');
        $this->assertStringContainsString('4', $r['error']);
        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 10, 12.5, '2026-02-02', 'ok')['ok']);
        $this->assertSame(0, distribution_available(self::$pdo, $pid, null));
        $this->assertFalse(distribution_update_allocation(self::$pdo, 999999999, 1, 1.0, '2026-02-02')['ok']);
    }

    public function testRaisingASaleTakesTheExtraFromTheShopWhenTicked(): void
    {
        // Everything produced went to the shop; 3 were sold in person off the shelf.
        $pid = $this->product();
        $this->batch($pid, 10);
        $this->assertTrue($this->alloc($pid, 'online', 10, ['shop' => true])['ok']);
        $id = $this->alloc($pid, 'personal', 3, ['shop' => true])['id'];
        $this->assertSame(7, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(0, distribution_available(self::$pdo, $pid, null));

        // Unticked: the warehouse is empty, and the error points at the checkbox.
        $r = distribution_update_allocation(self::$pdo, $id, 5, 8.0, '2026-02-01');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Най-много: 3', $r['error']);
        $this->assertStringContainsString('отметката', $r['error']);

        // Ticked: the 2 extra come off the shop, by the same rule as a new record.
        $r = distribution_update_allocation(self::$pdo, $id, 5, 8.0, '2026-02-01', null, true);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertSame(5, (int) self::$pdo->query("SELECT quantity FROM distribution_allocations WHERE id = $id")->fetchColumn());
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(5, distribution_total_allocated(self::$pdo, $pid, null, 'online'));
        $this->assertSame(0, distribution_available(self::$pdo, $pid, null));

        // More than the shop holds is refused and changes nothing.
        $r = distribution_update_allocation(self::$pdo, $id, 11, 8.0, '2026-02-01', null, true);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('само 5', $r['error']);
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null));

        // Lowering it ticked puts the items back on the shop shelf, not in the warehouse.
        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 2, 8.0, '2026-02-01', null, true)['ok']);
        $this->assertSame(8, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(8, distribution_total_allocated(self::$pdo, $pid, null, 'online'));
        $this->assertSame(0, distribution_available(self::$pdo, $pid, null));

        // Lowering it unticked returns them to the warehouse; the shop is untouched.
        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 1, 8.0, '2026-02-01')['ok']);
        $this->assertSame(8, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(1, distribution_available(self::$pdo, $pid, null));
    }

    public function testLoweringASaleTickedWithNoShopRecordsAddsOne(): void
    {
        // Shop stock kept by hand: nothing recorded as sent to the shop.
        $pid = $this->product(6, 'standard', 12.0);
        $this->batch($pid, 10);
        $id = $this->alloc($pid, 'personal', 4, ['shop' => true])['id'];
        $this->assertSame(2, distribution_online_stock(self::$pdo, $pid, null));

        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 1, 10.0, '2026-02-03', null, true)['ok']);
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertSame(3, distribution_total_allocated(self::$pdo, $pid, null, 'online'), 'a shop record covers the items put back');
        $this->assertSame(6, distribution_available(self::$pdo, $pid, null), 'pool unchanged');
        $row = self::$pdo->query("SELECT unit_price_eur, allocated_on FROM distribution_allocations WHERE destination = 'online' AND product_id = $pid")->fetch();
        $this->assertSame(12.0, (float) $row['unit_price_eur']);
        $this->assertSame('2026-02-03', substr((string) $row['allocated_on'], 0, 10));
    }

    public function testEditingAShopRecordMovesShopStockOnlyWhenTicked(): void
    {
        $pid = $this->product();
        $this->batch($pid, 10);
        $id = $this->alloc($pid, 'online', 4, ['shop' => true])['id'];

        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 6, 10.0, '2026-02-01', null, true)['ok']);
        $this->assertSame(6, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 5, 10.0, '2026-02-01', null, true)['ok']);
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null));
        $this->assertTrue(distribution_update_allocation(self::$pdo, $id, 7, 10.0, '2026-02-01')['ok']);
        $this->assertSame(5, distribution_online_stock(self::$pdo, $pid, null), 'unticked: record only');

        // Can't take out of the shop more than it holds.
        distribution_set_online_stock(self::$pdo, $pid, null, 1);
        $r = distribution_update_allocation(self::$pdo, $id, 4, 10.0, '2026-02-01', null, true);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('само 1', $r['error']);
    }

    // ── sales ──────────────────────────────────────────────────────────────────

    public function testSalesAndPayments(): void
    {
        $pid = $this->product();
        $d   = $this->distributor();
        $this->batch($pid, 10);
        $this->alloc($pid, 'distributor', 8, ['distributor' => $d]);

        $this->assertFalse(distribution_record_sale(self::$pdo, $d, $pid, null, 9, '2026-03-01', false)['ok']);
        $this->assertFalse(distribution_record_sale(self::$pdo, $d, $pid, null, 1, '2026-03-01', true, 'скоро')['ok'], 'paid needs a date');
        $s1 = distribution_record_sale(self::$pdo, $d, $pid, null, 3, '2026-03-01', false)['id'];
        $s2 = distribution_record_sale(self::$pdo, $d, $pid, null, 2, '2026-03-02', true, '2026-03-05')['id'];

        $this->assertSame(['paid_qty' => 2, 'unpaid_qty' => 3], distribution_distributor_payment_summary(self::$pdo, $d, $pid));
        $this->assertSame(3, distribution_distributor_stock(self::$pdo, $d, $pid, null)['unsold']);

        $this->assertFalse(distribution_update_sale(self::$pdo, $s1, 7, '2026-03-01', false)['ok'], '3 + 3 left = 6 max');
        $this->assertTrue(distribution_update_sale(self::$pdo, $s1, 6, '2026-03-01', false)['ok']);

        $this->assertSame(1, distribution_set_sales_paid(self::$pdo, [$s1, $s2], true, '2026-04-01'), 'already-paid sale keeps its date');
        $paid_on = self::$pdo->query("SELECT payment_received_on FROM distribution_sales WHERE id = $s2")->fetchColumn();
        $this->assertSame('2026-03-05', $paid_on);
        $this->assertSame(2, distribution_set_sales_paid(self::$pdo, [$s1, $s2], false, '2026-04-01'));
        $this->assertSame(['paid_qty' => 0, 'unpaid_qty' => 8], distribution_distributor_payment_summary(self::$pdo, $d, $pid));
        $this->assertSame(0, distribution_set_sales_paid(self::$pdo, [], true, '2026-04-01'));
    }

    // ── shop + protocol ────────────────────────────────────────────────────────

    public function testShopOrderedQtyCountsPaidNotCancelledOrdersOnly(): void
    {
        $pid = $this->product(0, 'variant');
        $va  = $this->variant($pid, 'A');
        $vb  = $this->variant($pid, 'B');
        $rows = [
            // [status, payment_status, variant, qty, failed email sent]
            ['new',       'paid',     $va, 2,  false],
            ['delivered', 'paid',     $vb, 3,  false],
            ['cancelled', 'paid',     $va, 7,  false],  // cancelled
            ['new',       'pending',  $va, 11, false],  // unpaid (e.g. cash on delivery not yet paid)
            ['new',       'pending',  $va, 4,  true],   // declined card, open for a retry
            ['new',       'pending',  $vb, 13, false],  // unpaid
            ['cancelled', 'refunded', $vb, 17, false],
        ];
        foreach ($rows as [$status, $pay, $vid, $qty, $failed]) {
            self::$pdo->prepare(
                "INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,payment_failed_email_at)
                 VALUES (?, 'physical', ?, 'Тест', 't@example.test', ?, 10, 0, 10, 'card', ?, ?)"
            )->execute(['D' . substr(bin2hex(random_bytes(7)), 0, 13), $status,
                json_encode([['product_id' => $pid, 'variant_id' => $vid, 'quantity' => $qty]]),
                $pay, $failed ? date('Y-m-d H:i:s') : null]);
            self::$order_ids[] = (int) self::$pdo->lastInsertId();
        }

        $this->assertSame(2, distribution_shop_ordered_qty(self::$pdo, $pid, $va));
        $this->assertSame(3, distribution_shop_ordered_qty(self::$pdo, $pid, $vb));
        $this->assertSame(5, distribution_shop_ordered_qty(self::$pdo, $pid, null, true));
    }

    public function testProtocolIsNumberedWrittenAndRewrittenUnderTheSameNumber(): void
    {
        $pid = $this->product(0, 'standard', 7.5);
        $d   = $this->distributor('Партньор ООД');
        $this->batch($pid, 10);
        $id = $this->alloc($pid, 'distributor', 4, ['distributor' => $d, 'price' => 7.5])['id'];

        $before = (int) self::$pdo->query("SELECT last_number FROM document_sequences WHERE type = 'distribution_protocol'")->fetchColumn();
        $r = distribution_issue_protocol(self::$pdo, $id, self::$tmp_root);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertSame(str_pad((string) ($before + 1), 5, '0', STR_PAD_LEFT), $r['number']);

        $row = self::$pdo->query("SELECT * FROM distribution_allocations WHERE id = $id")->fetch();
        $this->assertSame('documents/distribution_protocols/2026/' . $r['number'] . '.pdf', $row['protocol_file_path']);
        $file = self::$tmp_root . '/' . $row['protocol_file_path'];
        $this->assertFileExists($file);
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($file, false, null, 0, 4));

        distribution_update_allocation(self::$pdo, $id, 5, 7.5, '2026-02-01');
        $again = distribution_issue_protocol(self::$pdo, $id, self::$tmp_root);
        $this->assertSame($r['number'], $again['number'], 're-issued under the same number');
        $this->assertSame($before + 1, (int) self::$pdo->query("SELECT last_number FROM document_sequences WHERE type = 'distribution_protocol'")->fetchColumn());

        $online = $this->alloc($pid, 'online', 1)['id'];
        $this->assertFalse(distribution_issue_protocol(self::$pdo, $online, self::$tmp_root)['ok'], 'no protocol for the shop');
    }

    public function testProtocolFieldsAndHtml(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/DistributionProtocolGenerator.php';
        $pid = $this->product(0, 'variant', 4.0);
        $vid = $this->variant($pid, 'Червена');
        $d   = $this->distributor('Магазин <Б&Б>');
        $this->batch($pid, 5, $vid);
        $id  = $this->alloc($pid, 'distributor', 3, ['distributor' => $d, 'variant' => $vid, 'price' => 4.0])['id'];
        $row = self::$pdo->query("SELECT * FROM distribution_allocations WHERE id = $id")->fetch();

        $fields = distribution_protocol_fields(self::$pdo, $row);
        $this->assertSame('Тестова книга (Червена)', $fields['item_name']);
        $this->assertSame('123456789', $fields['distributor_eik']);

        $gen = new class extends DistributionProtocolGenerator {
            public function html(array $o): string { return $this->buildHtml($o, [], ['formatted_number' => '00042']); }
        };
        $html = $gen->html($fields);
        $this->assertStringContainsString('ПРИЕМО-ПРЕДАВАТЕЛЕН ПРОТОКОЛ', $html);
        $this->assertStringContainsString('00042', $html);
        $this->assertStringContainsString('Тестова книга (Червена)', $html);
        $this->assertStringContainsString('Магазин &lt;Б&amp;Б&gt;', $html, 'distributor name is escaped');
        $this->assertStringContainsString('12.00 €', $html, 'line total = 3 × 4.00');
        // The sender is this site's own organisation, never a name written into the template.
        $own = htmlspecialchars(org_legal_name('bg'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->assertStringContainsString('<div class="party-name">' . $own . '</div>', $html);
        if (!str_contains($own, 'Лафетки')) $this->assertStringNotContainsString('Лафетки', $html);
    }

    public function testRecordsProtectProductsAndVariantsFromDeletion(): void
    {
        $with    = $this->product(0, 'variant');
        $vid     = $this->variant($with, 'X');
        $without = $this->product();
        $this->batch($with, 1, $vid);

        $this->assertSame([$with], distribution_products_with_records(self::$pdo, [$with, $without]));
        $this->assertTrue(distribution_variant_has_records(self::$pdo, $vid));
        $this->assertFalse(distribution_variant_has_records(self::$pdo, $this->variant($without, 'Y')));
        $this->assertSame([], distribution_products_with_records(self::$pdo, []));
    }

    // ── samples / write-off for several products at once ───────────────────────

    public function testWriteOffIsFreeAndCountedApartFromSamples(): void
    {
        $pid = $this->product();
        $this->batch($pid, 20);
        $this->assertTrue($this->alloc($pid, 'sample', 2, ['recipient' => 'Училище'])['ok']);
        $r = $this->alloc($pid, 'writeoff', 3, ['price' => 50]);
        $this->assertTrue($r['ok'], 'a write-off needs no recipient');
        $this->assertSame(0.0, (float) self::$pdo->query('SELECT unit_price_eur FROM distribution_allocations WHERE id = ' . (int) $r['id'])->fetchColumn());

        $s = distribution_item_summary(self::$pdo, $pid, null);
        $this->assertSame(2, $s['to_samples']);
        $this->assertSame(3, $s['to_writeoff']);
        $this->assertSame(15, $s['remaining']);
        $this->assertSame(20, $s['sold'] + $s['with_distributors'] + $s['remaining'] + $s['to_samples'] + $s['to_writeoff']);

        // Correcting a write-off keeps it free.
        $this->assertTrue(distribution_update_allocation(self::$pdo, $r['id'], 4, 0.0, '2026-02-02')['ok']);
        $this->assertSame(4, distribution_item_summary(self::$pdo, $pid, null)['to_writeoff']);
    }

    public function testOverviewListsOnlyProductsWithRecords(): void
    {
        $with    = $this->product();
        $without = $this->product();
        $var     = $this->product(0, 'variant');
        $a       = $this->variant($var, 'Серия А');
        $this->batch($with, 7);
        $this->batch($var, 5, $a);

        $rows = [];
        foreach (distribution_overview(self::$pdo) as $o) $rows[(int) $o['product']['id']] = $o;
        $this->assertArrayHasKey($with, $rows);
        $this->assertArrayHasKey($var, $rows);
        $this->assertArrayNotHasKey($without, $rows, 'a product with no batches or hand-outs stays out');
        $this->assertSame(7, $rows[$with]['total']['remaining']);
        $this->assertSame($a, $rows[$var]['items'][0]['variant_id']);
        $this->assertSame(5, $rows[$var]['total']['produced']);
    }

    public function testGiveOutManySavesOneSamplePerSeries(): void
    {
        $p1  = $this->product(4);
        $p2  = $this->product();
        $var = $this->product(0, 'variant');
        $v   = $this->variant($var, 'Серия 3', 2);
        $this->batch($p1, 10);
        $this->batch($p2, 10);
        $this->batch($var, 10, $v);
        $this->assertTrue($this->alloc($p1, 'online', 4)['ok']); // record only; the shop already holds 4
        $this->assertTrue($this->alloc($var, 'online', 2, ['variant' => $v])['ok']);

        $lines = [
            ['product_id' => $p1,  'variant_id' => null, 'quantity' => 1],
            ['product_id' => $p2,  'variant_id' => null, 'quantity' => 0],   // empty box: skipped
            ['product_id' => $var, 'variant_id' => $v,   'quantity' => 1],
        ];
        $r = distribution_give_out_many(self::$pdo, 'sample', $lines, '2026-03-01', 'Партньор', 'мостри', true);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertSame(2, $r['count']);
        $this->assertSame(2, $r['quantity']);
        $this->assertSame(3, distribution_online_stock(self::$pdo, $p1, null), 'taken off the shop shelf');
        $this->assertSame(1, distribution_online_stock(self::$pdo, $var, $v));
        $this->assertSame(0, distribution_total_allocated(self::$pdo, $p2, null));
        $row = self::$pdo->query("SELECT sample_recipient, notes, unit_price_eur FROM distribution_allocations WHERE product_id = $p1 AND destination = 'sample'")->fetch();
        $this->assertSame('Партньор', $row['sample_recipient']);
        $this->assertSame('мостри', $row['notes']);
        $this->assertSame(0.0, (float) $row['unit_price_eur']);
    }

    public function testGiveOutManyIsAllOrNothing(): void
    {
        $ok    = $this->product();
        $short = $this->product();
        $this->batch($ok, 10);
        $this->batch($short, 1);
        $before = distribution_total_allocated(self::$pdo, $ok, null);

        $r = distribution_give_out_many(self::$pdo, 'writeoff', [
            ['product_id' => $ok,    'variant_id' => null, 'quantity' => 2],
            ['product_id' => $short, 'variant_id' => null, 'quantity' => 5],
        ], '2026-03-01');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Тестова книга', $r['error'], 'the error names the short product');
        $this->assertStringContainsString('Нищо не е записано', $r['error']);
        $this->assertSame($before, distribution_total_allocated(self::$pdo, $ok, null), 'the first line was rolled back');

        $this->assertFalse(distribution_give_out_many(self::$pdo, 'sample', [['product_id' => $ok, 'variant_id' => null, 'quantity' => 1]], '2026-03-01', '  ')['ok'], 'samples need a recipient');
        $this->assertStringContainsString('поне за един', distribution_give_out_many(self::$pdo, 'writeoff', [['product_id' => $ok, 'variant_id' => null, 'quantity' => 0]], '2026-03-01')['error']);
        $this->assertFalse(distribution_give_out_many(self::$pdo, 'writeoff', [['product_id' => $ok, 'variant_id' => null, 'quantity' => -1]], '2026-03-01')['ok']);
        $this->assertFalse(distribution_give_out_many(self::$pdo, 'personal', [['product_id' => $ok, 'variant_id' => null, 'quantity' => 1]], '2026-03-01')['ok'], 'only free destinations');
        $this->assertFalse(distribution_give_out_many(self::$pdo, 'writeoff', [['product_id' => $ok, 'variant_id' => null, 'quantity' => 1]], '01.03.2026')['ok']);
        $this->assertSame($before, distribution_total_allocated(self::$pdo, $ok, null));
    }

    // ── several variants of one product at once ────────────────────────────────

    public function testAllocateManyGivesAllVariantsToOneDistributorOnOneProtocol(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/DistributionProtocolGenerator.php';
        $pid = $this->product(0, 'variant', 5.0);
        $v1  = $this->variant($pid, 'Първа');
        $v2  = $this->variant($pid, 'Втора');
        $v3  = $this->variant($pid, 'Трета');
        foreach ([$v1, $v2, $v3] as $v) $this->batch($pid, 10, $v);
        $d = $this->distributor();

        $r = distribution_allocate_items(self::$pdo, $this->lines($pid, [$v1 => 4, $v2 => 0, $v3 => 6], 5.0), 'distributor', $d, '2026-03-01');
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertCount(2, $r['ids'], 'an empty box is skipped');
        $this->assertSame(10, $r['quantity']);
        $this->assertSame(4, distribution_distributor_stock(self::$pdo, $d, $pid, $v1)['unsold']);
        $this->assertSame(6, distribution_distributor_stock(self::$pdo, $d, $pid, $v3)['unsold']);

        $p = distribution_issue_protocol(self::$pdo, $r['ids'][0], self::$tmp_root, $r['ids']);
        $this->assertTrue($p['ok'], $p['error'] ?? '');
        $nums = self::$pdo->query('SELECT DISTINCT protocol_formatted_number FROM distribution_allocations WHERE id IN (' . implode(',', $r['ids']) . ')')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$p['number']], $nums, 'both lines share one protocol');

        // The protocol lists every line with a total; re-issuing from either row keeps them together.
        $row    = self::$pdo->query('SELECT * FROM distribution_allocations WHERE id = ' . $r['ids'][1])->fetch();
        $again  = distribution_issue_protocol(self::$pdo, $r['ids'][1], self::$tmp_root);
        $this->assertSame($p['number'], $again['number']);
        $rows   = self::$pdo->query('SELECT * FROM distribution_allocations WHERE id IN (' . implode(',', $r['ids']) . ') ORDER BY id')->fetchAll();
        $fields = distribution_protocol_fields(self::$pdo, $row, $rows);
        $this->assertCount(2, $fields['lines']);
        $gen = new class extends DistributionProtocolGenerator {
            public function html(array $o): string { return $this->buildHtml($o, [], ['formatted_number' => '00001']); }
        };
        $html = $gen->html($fields);
        $this->assertStringContainsString('Тестова книга (Първа)', $html);
        $this->assertStringContainsString('Тестова книга (Трета)', $html);
        $this->assertStringContainsString('Общо', $html);
        $this->assertStringContainsString('50.00 €', $html, 'total = 10 × 5.00');
    }

    public function testAllocateManyIsAllOrNothingAndNamesTheVariant(): void
    {
        $pid = $this->product(0, 'variant');
        $v1  = $this->variant($pid, 'Първа');
        $v2  = $this->variant($pid, 'Втора');
        $this->batch($pid, 5, $v1);
        $this->batch($pid, 2, $v2);
        $d = $this->distributor();

        $r = distribution_allocate_items(self::$pdo, $this->lines($pid, [$v1 => 3, $v2 => 3], 10.0), 'distributor', $d, '2026-03-01');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Втора', $r['error']);
        $this->assertStringContainsString('Нищо не е записано', $r['error']);
        $this->assertSame(0, distribution_distributor_stock(self::$pdo, $d, $pid, $v1)['allocated'], 'the first line was rolled back');

        $this->assertFalse(distribution_allocate_items(self::$pdo, $this->lines($pid, [$v1 => 0], 10.0), 'distributor', $d, '2026-03-01')['ok'], 'nothing entered');
        $this->assertFalse(distribution_allocate_items(self::$pdo, $this->lines($pid, [$v1 => -1], 10.0), 'distributor', $d, '2026-03-01')['ok']);
    }

    public function testRecordSalesManyForOneDistributor(): void
    {
        $pid = $this->product(0, 'variant');
        $v1  = $this->variant($pid, 'Първа');
        $v2  = $this->variant($pid, 'Втора');
        $v3  = $this->variant($pid, 'Трета');
        foreach ([$v1, $v2, $v3] as $v) $this->batch($pid, 10, $v);
        $d = $this->distributor();
        $this->assertTrue(distribution_allocate_items(self::$pdo, $this->lines($pid, [$v1 => 5, $v2 => 5, $v3 => 5], 10.0), 'distributor', $d, '2026-03-01')['ok']);

        $r = distribution_record_sales_items(self::$pdo, $d, $this->lines($pid, [$v1 => 2, $v2 => 3, $v3 => 5]), '2026-03-10', true, '2026-03-12');
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertCount(3, $r['ids']);
        $this->assertSame(0, distribution_distributor_stock(self::$pdo, $d, $pid, $v3)['unsold']);
        $this->assertSame(10, distribution_distributor_payment_summary(self::$pdo, $d, $pid)['paid_qty']);

        // More than they hold of one variant cancels the lot.
        $bad = distribution_record_sales_items(self::$pdo, $d, $this->lines($pid, [$v1 => 1, $v3 => 1]), '2026-03-11', false);
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('Трета', $bad['error']);
        $this->assertSame(3, distribution_distributor_stock(self::$pdo, $d, $pid, $v1)['unsold'], 'nothing saved');
    }

    public function testSeveralProductsToOneDistributorShareOneProtocol(): void
    {
        $a = $this->product(0, 'standard', 6.0);
        $b = $this->product(0, 'standard', 7.0);
        $this->batch($a, 5);
        $this->batch($b, 5);
        $d = $this->distributor();

        $r = distribution_allocate_items(self::$pdo, [
            ['product_id' => $b, 'variant_id' => null, 'quantity' => 2, 'unit_price_eur' => 7.0],
            ['product_id' => $a, 'variant_id' => null, 'quantity' => 1, 'unit_price_eur' => 6.0],
            ['product_id' => $a, 'variant_id' => null, 'quantity' => 2, 'unit_price_eur' => 6.0],
        ], 'distributor', $d, '2026-03-01');
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertCount(2, $r['ids'], 'the same product twice is one line');
        $this->assertSame(3, distribution_distributor_stock(self::$pdo, $d, $a, null)['unsold']);

        $p = distribution_issue_protocol(self::$pdo, $r['ids'][0], self::$tmp_root, $r['ids']);
        $this->assertTrue($p['ok'], $p['error'] ?? '');
        $this->assertSame(2, (int) self::$pdo->query("SELECT COUNT(*) FROM distribution_allocations WHERE protocol_formatted_number = '{$p['number']}'")->fetchColumn());

        $this->assertTrue(distribution_record_sales_items(self::$pdo, $d, [
            ['product_id' => $a, 'variant_id' => null, 'quantity' => 3],
            ['product_id' => $b, 'variant_id' => null, 'quantity' => 1],
        ], '2026-03-05', false)['ok']);
        $t = distribution_distributor_totals(self::$pdo)[$d];
        $this->assertSame(['allocated' => 5, 'sold' => 4, 'unsold' => 1, 'paid_qty' => 0, 'unpaid_qty' => 4], $t);
        $this->assertSame(3, distribution_distributor_totals(self::$pdo, $a)[$d]['sold']);
        $this->assertSame([$b . '_0' => 1], distribution_distributor_holdings(self::$pdo)[$d], 'only what they still hold');
    }

    // ── delete ─────────────────────────────────────────────────────────────────

    public function testDeleteSaleGivesItemsBackToTheDistributor(): void
    {
        $pid = $this->product();
        $d   = $this->distributor();
        $this->batch($pid, 10);
        $this->alloc($pid, 'distributor', 5, ['distributor' => $d]);
        $paid = distribution_record_sale(self::$pdo, $d, $pid, null, 5, '2026-11-28', true, '2026-11-28')['id'];
        $this->assertSame(0, distribution_distributor_stock(self::$pdo, $d, $pid, null)['unsold']);

        $this->assertTrue(distribution_delete_sale(self::$pdo, $paid)['ok'], 'a paid sale can be deleted too');
        $this->assertSame(['allocated' => 5, 'sold' => 0, 'unsold' => 5], distribution_distributor_stock(self::$pdo, $d, $pid, null));
        $this->assertSame(['paid_qty' => 0, 'unpaid_qty' => 0], distribution_distributor_payment_summary(self::$pdo, $d, $pid));
        $this->assertFalse(distribution_delete_sale(self::$pdo, $paid)['ok'], 'already gone');
    }

    public function testDeleteAllocationReturnsItemsButNotBelowWhatWasSold(): void
    {
        $pid = $this->product(4);
        $d   = $this->distributor();
        $this->batch($pid, 10);
        $a1 = $this->alloc($pid, 'distributor', 5, ['distributor' => $d])['id'];
        $a2 = $this->alloc($pid, 'distributor', 2, ['distributor' => $d])['id'];
        $sale = distribution_record_sale(self::$pdo, $d, $pid, null, 4, '2026-03-01', false)['id'];

        $no = distribution_delete_allocation(self::$pdo, $a1, self::$tmp_root);
        $this->assertFalse($no['ok'], '7 given − 5 = 2 < 4 sold');
        $this->assertStringContainsString('Продажби', $no['error']);

        $this->assertTrue(distribution_delete_allocation(self::$pdo, $a2, self::$tmp_root)['ok'], '7 − 2 = 5 ≥ 4 sold');
        $this->assertSame(5, distribution_available(self::$pdo, $pid, null));
        $this->assertSame(4, distribution_online_stock(self::$pdo, $pid, null), 'shop stock is left alone');

        distribution_delete_sale(self::$pdo, $sale);
        $this->assertTrue(distribution_delete_allocation(self::$pdo, $a1, self::$tmp_root)['ok']);
        $this->assertSame(10, distribution_available(self::$pdo, $pid, null));
        $this->assertFalse(distribution_delete_allocation(self::$pdo, $a1, self::$tmp_root)['ok'], 'already gone');
    }

    public function testDeleteAllocationRemovesOrRewritesItsProtocol(): void
    {
        $pid = $this->product(0, 'variant', 5.0);
        $v1  = $this->variant($pid, 'Първа');
        $v2  = $this->variant($pid, 'Втора');
        foreach ([$v1, $v2] as $v) $this->batch($pid, 10, $v);
        $d = $this->distributor();

        $r = distribution_allocate_items(self::$pdo, $this->lines($pid, [$v1 => 3, $v2 => 4], 5.0), 'distributor', $d, '2026-03-01');
        $p = distribution_issue_protocol(self::$pdo, $r['ids'][0], self::$tmp_root, $r['ids']);
        $this->assertTrue($p['ok'], $p['error'] ?? '');
        $path = self::$pdo->query('SELECT protocol_file_path FROM distribution_allocations WHERE id = ' . $r['ids'][0])->fetchColumn();
        $abs  = self::$tmp_root . '/' . $path;
        $this->assertFileExists($abs);

        // One of two rows: the protocol stays, re-made under the same number without it.
        $first = distribution_delete_allocation(self::$pdo, $r['ids'][0], self::$tmp_root);
        $this->assertTrue($first['ok'], $first['error'] ?? '');
        $this->assertSame(['number' => $p['number'], 'removed' => false, 'ok' => true], $first['protocol']);
        $this->assertFileExists($abs);
        $left = self::$pdo->query('SELECT protocol_formatted_number FROM distribution_allocations WHERE id = ' . $r['ids'][1])->fetchColumn();
        $this->assertSame($p['number'], $left);

        // The last row: the PDF goes.
        $last = distribution_delete_allocation(self::$pdo, $r['ids'][1], self::$tmp_root);
        $this->assertTrue($last['protocol']['removed']);
        $this->assertFileDoesNotExist($abs);
    }

    public function testDeleteBatchOnlyWhenTheRestCoversWhatIsHandedOut(): void
    {
        $pid = $this->product();
        $b1  = $this->batch($pid, 10);
        $b2  = $this->batch($pid, 5);
        $this->alloc($pid, 'personal', 8);

        $this->assertFalse(distribution_delete_batch(self::$pdo, $b1)['ok'], '5 left < 8 handed out');
        $this->assertTrue(distribution_delete_batch(self::$pdo, $b2)['ok'], '10 left ≥ 8');
        $this->assertSame(2, distribution_available(self::$pdo, $pid, null));
        $this->assertFalse(distribution_delete_batch(self::$pdo, $b2)['ok'], 'already gone');
    }
    public function testRecordsListsHandOversAndDistributorSalesTogether(): void
    {
        $pid = $this->product();
        $did = $this->distributor('Записи тест');
        $this->batch($pid, 30);
        $this->assertTrue($this->alloc($pid, 'personal', 2, ['date' => '2026-03-01'])['ok']);
        $this->assertTrue($this->alloc($pid, 'distributor', 10, ['distributor' => $did, 'date' => '2026-03-02'])['ok']);
        $this->assertTrue($this->alloc($pid, 'sample', 1, ['recipient' => 'Училище', 'date' => '2026-03-03'])['ok']);
        $this->assertTrue($this->alloc($pid, 'writeoff', 1, ['date' => '2026-03-03'])['ok']);
        $s = distribution_record_sales_items(self::$pdo, $did, $this->lines($pid, [0 => 4]), '2026-03-05', false);
        $this->assertTrue($s['ok'], $s['error'] ?? '');
        $s = distribution_record_sales_items(self::$pdo, $did, $this->lines($pid, [0 => 1]), '2026-03-04', true, '2026-03-04');
        $this->assertTrue($s['ok'], $s['error'] ?? '');

        $all = distribution_records(self::$pdo, ['product_id' => $pid]);
        $this->assertSame(
            ['dist_sale', 'dist_sale', 'gift', 'gift', 'distributor', 'personal'],
            array_column($all, 'kind'),
            'newest first; on the same day the one entered last first'
        );
        $this->assertSame(['2026-03-05', '2026-03-04'], array_slice(array_column($all, 'date'), 0, 2));
        $this->assertSame('Записи тест', $all[0]['distributor_name']);
        $this->assertSame('sale', $all[0]['source']);
        $this->assertSame('allocation', $all[5]['source']);

        $kinds = fn(array $f) => array_column(distribution_records(self::$pdo, $f + ['product_id' => $pid]), 'kind');
        $this->assertSame(['personal'], $kinds(['kind' => 'personal']));
        $this->assertSame(['gift', 'gift'], $kinds(['kind' => 'gift']), 'samples and write-offs together');
        $this->assertSame(['dist_sale', 'dist_sale'], $kinds(['kind' => 'dist_sale']));
        $this->assertSame(['dist_sale', 'dist_sale', 'distributor'], $kinds(['distributor_id' => $did]), 'a distributor: hand-overs and sales');
        $this->assertSame(['dist_sale'], $kinds(['unpaid' => true]), 'only sales still waiting for payment');
        $this->assertSame(4, (int) distribution_records(self::$pdo, ['product_id' => $pid, 'unpaid' => true])[0]['quantity']);
        $this->assertCount(6, $kinds(['kind' => 'nonsense']), 'an unknown kind filters nothing');
    }
}
