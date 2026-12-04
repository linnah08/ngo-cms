<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The SumUp column of the distribution overview — distribution_sumup_sold().
 *
 * Card-reader sales of another site that sells this site's stock arrive in the
 * shared stock ledger (shared_stock_moves, reason 'sumup'); they are written here
 * as the API writes them.
 */
#[Group('distribution')]
#[Group('db')]
final class DistributionSumUpTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $product_ids = [];
    private static array $tx_ids      = [];

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/distribution.php';
        if (!test_db_available()) return;
        self::$pdo = get_pdo();
        try {
            self::$pdo->query('SELECT 1 FROM distribution_batches LIMIT 1');
            self::$pdo->query('SELECT 1 FROM sumup_sales LIMIT 1');
            self::$pdo->query('SELECT 1 FROM shared_stock_moves LIMIT 1');
        } catch (PDOException $e) {
            self::$pdo = null;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        self::$pdo->exec("DELETE FROM shared_stock_moves WHERE client = 'phpunit-dist.test'");
        $in = fn(array $ids) => implode(',', array_fill(0, count($ids), '?'));
        if (self::$tx_ids) {
            self::$pdo->prepare('DELETE FROM sumup_sales WHERE transaction_id IN (' . $in(self::$tx_ids) . ')')->execute(self::$tx_ids);
        }
        if ($p = self::$product_ids) {
            foreach (['distribution_allocations', 'distribution_batches', 'product_variants'] as $t) {
                self::$pdo->prepare("DELETE FROM $t WHERE product_id IN (" . $in($p) . ')')->execute($p);
            }
            self::$pdo->prepare('DELETE FROM products WHERE id IN (' . $in($p) . ')')->execute($p);
        }
    }

    protected function setUp(): void
    {
        if (!self::$pdo) $this->markTestSkipped('No DB with the distribution and SumUp tables.');
    }

    private function product(string $type = 'standard'): int
    {
        self::$pdo->prepare('INSERT INTO products (slug, name_bg, name_en, price_eur, stock, active, `type`) VALUES (?, ?, ?, 10, 0, 1, ?)')
            ->execute(['test-dist-sumup-' . bin2hex(random_bytes(5)), 'Тест SumUp', 'Test SumUp', $type]);
        return self::$product_ids[] = (int) self::$pdo->lastInsertId();
    }

    private function variant(int $pid): int
    {
        self::$pdo->prepare('INSERT INTO product_variants (product_id, label_bg, label_en, attributes, stock, active, sort_order) VALUES (?, ?, ?, ?, 0, 1, 0)')
            ->execute([$pid, 'Серия', 'Series', '{}']);
        return (int) self::$pdo->lastInsertId();
    }

    /** One SumUp sale; $lines are [product, variant|null, quantity, done]. Returns its transaction id. */
    private function sale(array $lines, bool $refunded = false, ?string $id = null): string
    {
        $id ??= 'test-dist-' . bin2hex(random_bytes(6));
        self::$tx_ids[] = $id;
        $json = array_map(fn($l) => ['name' => 'x', 'quantity' => $l[2], 'product_id' => $l[0], 'variant_id' => $l[1],
                                     'done' => $l[3], 'skipped' => false], $lines);
        self::$pdo->prepare('INSERT INTO sumup_sales (transaction_id, sold_at, amount, `lines`, refunded_at) VALUES (?, NOW(), 10, ?, ?)')
            ->execute([$id, json_encode($json), $refunded ? date('Y-m-d H:i:s') : null]);
        return $id;
    }

    /** A card-reader sale line the other site reported, as the API records it. */
    private function reported(string $item, int $delta, string $ref): void
    {
        self::$pdo->prepare("INSERT INTO shared_stock_moves (client, ref, item, delta, applied, moved, reason) VALUES ('phpunit-dist.test', ?, ?, ?, ?, 1, 'sumup')")
            ->execute([$ref, $item, $delta, $delta]);
    }

    public function testCountsDoneLinesOfSalesNotRefunded(): void
    {
        $pid = $this->product();
        $var = $this->product('variant');
        $a   = $this->variant($var);
        $this->sale([[$pid, null, 2, true], [$var, $a, 1, true]]);
        $this->sale([[$pid, null, 3, true]]);
        $this->sale([[$pid, null, 5, true]], refunded: true);
        $this->sale([[$pid, null, 7, false]]);   // still waiting on the SumUp page

        $by = distribution_sumup_sold(self::$pdo)['by_item'];
        $this->assertSame(5, $by["$pid:0"]);
        $this->assertSame(1, $by["$var:$a"]);
    }

    public function testTheOtherSitesReportedSalesCountNetOfRefunds(): void
    {
        $vp = $this->product('variant');
        $v  = $this->variant($vp);
        $sp = $this->product();
        $this->reported("product_variants:$v", -4, 'sumup:tx-a:0');
        $this->reported("products:$sp", -2, 'sumup:tx-a:1');
        $this->reported("product_variants:$v", -1, 'sumup:tx-b:0');
        $this->reported("product_variants:$v", 1, 'sumup-refund:tx-b:0');
        $this->sale([[$vp, $v, 1, true]]);   // sold here

        $by = distribution_sumup_sold(self::$pdo)['by_item'];
        $this->assertSame(5, $by["$vp:$v"], 'the other site’s 4 + this site’s 1; the refunded sale is out');
        $this->assertSame(2, $by["$sp:0"]);
    }

    public function testASaleBothSitesRecordedCountsOnce(): void
    {
        $vp = $this->product('variant');
        $v  = $this->variant($vp);
        $tx = 'test-dist-both-' . bin2hex(random_bytes(4));
        $this->sale([[$vp, $v, 3, true]], id: $tx);
        $this->reported("product_variants:$v", -3, "sumup:$tx:0");

        $this->assertSame(3, distribution_sumup_sold(self::$pdo)['by_item']["$vp:$v"]);
    }

    public function testSummaryCarriesSumUpSoldPerItemAndProduct(): void
    {
        $var = $this->product('variant');
        $a   = $this->variant($var);
        $b   = $this->variant($var);
        foreach ([$a, $b] as $v) {
            $this->assertTrue(distribution_create_batch(self::$pdo, $var, $v, 10, '2026-01-10')['ok']);
            $this->assertTrue(distribution_create_allocation(self::$pdo, $var, $v, 'online', null, 10, 10.0, '2026-02-01', null, true)['ok']);
        }
        $this->sale([[$var, $a, 2, true], [$var, $b, 1, true]]);

        $rows = [];
        foreach (distribution_overview(self::$pdo) as $o) $rows[(int) $o['product']['id']] = $o;
        $this->assertSame(3, $rows[$var]['total']['sold_sumup']);
        $this->assertSame(2, $rows[$var]['items'][0]['sold_sumup']);
    }
}
