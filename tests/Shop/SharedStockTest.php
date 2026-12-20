<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Stock kept by another site, over the signed API — includes/shared_stock.php.
 *
 * Both sites are the test database: a local item points at a second "home" row,
 * and the selling site's requests go through the home site's own verify + serve
 * (tests/Support/SharedStockLoopback.php).
 */
#[Group('shop')]
final class SharedStockTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $product_ids = [];
    private static array $order_ids   = [];

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/shared_stock.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/order_stock.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/sumup.php';
        require_once dirname(__DIR__) . '/Support/SharedStockLoopback.php';
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
        self::$pdo = get_pdo();
    }

    public static function tearDownAfterClass(): void
    {
        SharedStockLoopback::tearDown();
        if (!self::$pdo) return;
        if (self::$order_ids) {
            $in = implode(',', array_fill(0, count(self::$order_ids), '?'));
            self::$pdo->prepare("DELETE FROM orders WHERE id IN ($in)")->execute(self::$order_ids);
        }
        self::$pdo->exec("DELETE FROM settings WHERE `key` LIKE 'shared_stock_produced\\_%'");
        if (self::$product_ids) {
            $in = implode(',', array_fill(0, count(self::$product_ids), '?'));
            self::$pdo->prepare("DELETE FROM distribution_batches WHERE product_id IN ($in)")->execute(self::$product_ids);
            self::$pdo->prepare("DELETE FROM product_variants WHERE product_id IN ($in)")->execute(self::$product_ids);
            self::$pdo->prepare("DELETE FROM products WHERE id IN ($in)")->execute(self::$product_ids);
        }
    }

    protected function tearDown(): void
    {
        if (self::$pdo?->inTransaction()) self::$pdo->rollBack();
        SharedStockLoopback::tearDown();
    }

    private function requireDb(): void
    {
        if (!self::$pdo) $this->markTestSkipped('No DB configured.');
    }

    private function product(int $stock = 0): int
    {
        self::$pdo->prepare('INSERT INTO products (slug,name_bg,name_en,price_eur,stock,active) VALUES (?,?,?,?,?,?)')
            ->execute(['test-shared-' . uniqid(), 'Лафетки', 'Lafetki', 12.00, $stock, 1]);
        return self::$product_ids[] = (int)self::$pdo->lastInsertId();
    }

    private function variant(int $product_id, int $stock): int
    {
        self::$pdo->prepare('INSERT INTO product_variants (product_id,label_bg,label_en,attributes,stock,active,sort_order) VALUES (?,?,?,?,?,?,?)')
            ->execute([$product_id, 'Ледоразбивачи', 'Icebreakers', '{}', $stock, 1, 0]);
        return (int)self::$pdo->lastInsertId();
    }

    private function stock(string $table, int $id): int
    {
        $s = self::$pdo->prepare("SELECT stock FROM `$table` WHERE id = ?");
        $s->execute([$id]);
        return (int)$s->fetchColumn();
    }

    /** A local variant pointed at a "home" variant; returns [local product, local variant, home variant]. */
    private function sharedVariant(int $local_stock, int $home_stock): array
    {
        $home_product = $this->product();
        $home_variant = $this->variant($home_product, $home_stock);
        $local_product = $this->product();
        $local_variant = $this->variant($local_product, $local_stock);
        SharedStockLoopback::setUp(variants: [$local_variant => $home_variant]);
        return [$local_product, $local_variant, $home_variant];
    }

    private function moves(): array
    {
        $s = self::$pdo->prepare('SELECT ref, item, delta, applied, moved, reason FROM shared_stock_moves WHERE client = ? ORDER BY id');
        $s->execute([SharedStockLoopback::$client]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testConfigNeedsHttpsALongSecretAndNoDatabaseName(): void
    {
        $ok = ['url' => 'https://home.test/', 'client' => 'shop', 'secret' => str_repeat('s', 32), 'variants' => ['3' => '7', 0 => 5, 4 => -1]];
        $GLOBALS['_shared_stock_config'] = $ok;
        $this->assertSame([3 => ['table' => 'product_variants', 'id' => 7]], shared_stock_config()['variants']);
        $this->assertSame('https://home.test', shared_stock_config()['url']);
        foreach ([['url' => 'http://home.test'], ['secret' => 'short'], ['client' => ''], ['url' => null, 'db' => 'other_db']] as $bad) {
            $GLOBALS['_shared_stock_config'] = array_filter($bad + $ok, fn($v) => $v !== null);
            $this->assertNull(shared_stock_config(), json_encode($bad));
        }
    }

    public function testTheHomeSiteRefusesBadSignaturesReplaysAndOldRequests(): void
    {
        $this->requireDb();
        SharedStockLoopback::setUp(variants: [1 => 2]);
        $client = SharedStockLoopback::$client;
        $body   = '{"action":"counts","items":[]}';
        $sign   = function (string $nonce, int $time, string $secret = SharedStockLoopback::SECRET, string $b = '') use ($client, $body): array {
            return ['X-Stock-Client' => $client, 'X-Stock-Time' => (string) $time, 'X-Stock-Nonce' => $nonce,
                    'X-Stock-Signature' => shared_stock_signature($secret, $client, (string) $time, $nonce, $b ?: $body)];
        };
        $nonce = bin2hex(random_bytes(16));
        $this->assertSame($client, shared_stock_verify(self::$pdo, $sign($nonce, time()), $body));
        $this->assertNull(shared_stock_verify(self::$pdo, $sign($nonce, time()), $body), 'a nonce is good once');
        $this->assertNull(shared_stock_verify(self::$pdo, $sign(bin2hex(random_bytes(16)), time() - 600), $body), 'too old');
        $this->assertNull(shared_stock_verify(self::$pdo, $sign(bin2hex(random_bytes(16)), time(), str_repeat('x', 40)), $body), 'wrong secret');
        $this->assertNull(shared_stock_verify(self::$pdo, $sign(bin2hex(random_bytes(16)), time()), '{"action":"move"}'), 'changed body');
        $h = $sign(bin2hex(random_bytes(16)), time());
        $h['X-Stock-Client'] = 'someone-else';
        $this->assertNull(shared_stock_verify(self::$pdo, $h, $body), 'unknown site');
    }

    public function testTheHomeSiteOnlyAnswersForTheItemsItShared(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 0, home_stock: 5);
        $other = $this->variant($this->product(), 9);

        $r = shared_stock_serve(self::$pdo, SharedStockLoopback::$client, ['action' => 'counts', 'items' => ["product_variants:$home", "product_variants:$other"]]);
        $this->assertSame(["product_variants:$home" => 5], $r['body']['counts']);
        $r = shared_stock_serve(self::$pdo, SharedStockLoopback::$client, ['action' => 'move', 'item' => "product_variants:$other", 'delta' => -1, 'ref' => 'x1']);
        $this->assertSame(403, $r['status']);
        $this->assertSame(9, $this->stock('product_variants', $other));
    }

    public function testAProductHereCanShareAVariantsStockThere(): void
    {
        $this->requireDb();
        $home_product = $this->product();
        $home_variant = $this->variant($home_product, 9);
        $local = $this->product(0);
        SharedStockLoopback::setUp(products: [$local => ['variant' => $home_variant]]);

        shared_stock_sync(self::$pdo, true);
        $this->assertSame(9, $this->stock('products', $local));
        $this->assertTrue(stock_move(self::$pdo, $local, null, -4, 'guard'));
        $this->assertSame(5, $this->stock('product_variants', $home_variant));
        $this->assertSame(5, $this->stock('products', $local));
        $this->assertFalse(stock_move(self::$pdo, $local, null, -6, 'guard'));
    }

    public function testASaleComesOffTheOtherSitesCountAndIsCopiedHere(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 99, home_stock: 5);

        $this->assertTrue(stock_move(self::$pdo, $product, $local, -3, 'guard'));
        $this->assertSame(2, $this->stock('product_variants', $home));
        $this->assertSame(2, $this->stock('product_variants', $local), 'the local row is a copy of the real count');
    }

    public function testASaleTheOtherSiteCanNoLongerCoverIsRefusedEvenWhenTheLocalCopyIsStale(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 10, home_stock: 1);

        $this->assertFalse(stock_move(self::$pdo, $product, $local, -2, 'guard'));
        $this->assertSame(1, $this->stock('product_variants', $home));
        $this->assertSame(1, $this->stock('product_variants', $local), 'the stale copy is corrected');
    }

    public function testSyncCopiesTheRealCountHere(): void
    {
        $this->requireDb();
        [, $local, ] = $this->sharedVariant(local_stock: 0, home_stock: 7);

        shared_stock_sync(self::$pdo, true);
        $this->assertSame(7, $this->stock('product_variants', $local));
    }

    public function testWhenTheOtherSiteCantBeReachedTheLastCountStaysButNothingIsSold(): void
    {
        $this->requireDb();
        [$product, $local, ] = $this->sharedVariant(local_stock: 8, home_stock: 8);
        SharedStockLoopback::down();

        shared_stock_sync(self::$pdo, true);
        $this->assertSame(8, $this->stock('product_variants', $local), 'a missed check does not empty the shop');
        $this->assertFalse(stock_move(self::$pdo, $product, $local, -1, 'guard'), 'a sale still needs the other site');
        $this->assertSame(8, $this->stock('product_variants', $local));
    }

    public function testAnItemTheOtherSiteNoLongerAnswersForIsSoldOut(): void
    {
        $this->requireDb();
        $home = $this->variant($this->product(), 6);
        $local = $this->variant($this->product(), 6);
        SharedStockLoopback::setUp(variants: [$local => $home], allowed: []);

        shared_stock_sync(self::$pdo, true);
        $this->assertSame(0, $this->stock('product_variants', $local));
    }

    public function testAnItemOfThisSitesOwnIsUntouchedByTheSetting(): void
    {
        $this->requireDb();
        $this->sharedVariant(local_stock: 0, home_stock: 0);
        $own_product = $this->product();
        $own = $this->variant($own_product, 4);

        $this->assertTrue(stock_move(self::$pdo, $own_product, $own, -4, 'guard'));
        $this->assertFalse(stock_move(self::$pdo, $own_product, $own, -1, 'guard'));
        $this->assertSame(0, $this->stock('product_variants', $own));
    }

    public function testASimpleProductCanBeSharedToo(): void
    {
        $this->requireDb();
        $home = $this->product(6);
        $local = $this->product(0);
        SharedStockLoopback::setUp(products: [$local => $home]);

        $this->assertTrue(stock_move(self::$pdo, $local, null, -2, 'guard'));
        $this->assertSame(4, $this->stock('products', $home));
        $this->assertSame(4, $this->stock('products', $local));
    }

    public function testACancelledOrderPutsItsItemsBackOnTheOtherSite(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 3, home_stock: 3);
        self::$pdo->prepare(
            "INSERT INTO orders (order_number,type,status,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)"
        )->execute(['T' . substr(uniqid(), -13), 'physical', 'cancelled', 'Тест', 't@example.com',
            json_encode([['product_id' => $product, 'variant_id' => $local, 'quantity' => 2, 'name_bg' => 'Лафетки']]), 24, 0, 24, 'card', 'pending']);
        $id = self::$order_ids[] = (int)self::$pdo->lastInsertId();
        $order = self::$pdo->query("SELECT * FROM orders WHERE id = $id")->fetch();

        $this->assertTrue(order_return_stock(self::$pdo, $order));
        $this->assertSame(5, $this->stock('product_variants', $home));
        $this->assertSame(5, $this->stock('product_variants', $local));

        $order = self::$pdo->query("SELECT * FROM orders WHERE id = $id")->fetch();
        $this->assertSame([], order_take_stock_again(self::$pdo, $order));
        $this->assertSame(3, $this->stock('product_variants', $home));
    }

    public function testAStallSaleStopsAtZeroOnTheOtherSite(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 1, home_stock: 1);

        sumup_stock_move(self::$pdo, $product, $local, -3, 'sumup:tx1:0');
        $this->assertSame(0, $this->stock('product_variants', $home));
    }

    public function testTheSameRefNeverTakesStockTwice(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 10, home_stock: 10);

        sumup_stock_move(self::$pdo, $product, $local, -3, 'sumup:tx2:0');
        sumup_stock_move(self::$pdo, $product, $local, -3, 'sumup:tx2:0');   // the same sale imported again
        $this->assertSame(7, $this->stock('product_variants', $home));
        $this->assertSame(7, $this->stock('product_variants', $local));
        $this->assertCount(1, $this->moves());
    }

    public function testAMoveInsideARolledBackTransactionIsUndoneOnTheHomeSite(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 5, home_stock: 5);

        self::$pdo->beginTransaction();
        $this->assertTrue(stock_move(self::$pdo, $product, $local, -2, 'guard', 'order', 'order:abc'));
        $this->assertSame(3, $this->stock('product_variants', $home));
        self::$pdo->rollBack();   // e.g. the order insert failed

        $this->assertSame(5, $this->stock('product_variants', $home));
        $this->assertSame([], $this->moves(), 'the undone move is forgotten, so a retry moves afresh');

        self::$pdo->beginTransaction();
        $this->assertTrue(stock_move(self::$pdo, $product, $local, -2, 'guard', 'order', 'order:abc'));
        self::$pdo->commit();
        $this->assertSame(3, $this->stock('product_variants', $home));
        $this->assertSame(['undo'], array_values(array_filter(array_column(SharedStockLoopback::$sent, 'action'), fn($a) => $a === 'undo')));
    }

    public function testAStallSaleMovesOnlyWhatWasThereButTheLedgerKeepsTheSale(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 1, home_stock: 1);

        sumup_stock_move(self::$pdo, $product, $local, -3, 'sumup:tx3:0');
        $m = $this->moves()[0];
        $this->assertSame([-3, -1, 'sumup'], [(int) $m['delta'], (int) $m['applied'], $m['reason']]);
    }

    public function testWithoutTheHomeSiteASaleIsRefusedAndNothingMoves(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 4, home_stock: 4);
        SharedStockLoopback::down();

        $this->assertFalse(stock_move(self::$pdo, $product, $local, -1, 'guard'));
        $this->assertSame(4, $this->stock('product_variants', $home));
    }

    public function testTheProductEditorPassesOnItsChangeNotItsNumber(): void
    {
        $this->requireDb();
        [$product, $local, $home] = $this->sharedVariant(local_stock: 10, home_stock: 10);

        $before = shared_stock_snapshot(self::$pdo, $product);
        $this->assertSame([$local => 10], $before);

        // While the admin edits, the other site sells 2; the admin adds 5 to the 10 they see.
        self::$pdo->prepare('UPDATE product_variants SET stock = stock - 2 WHERE id = ?')->execute([$home]);
        self::$pdo->prepare('UPDATE product_variants SET stock = 15 WHERE id = ?')->execute([$local]);

        $this->assertTrue(shared_stock_after_edit(self::$pdo, $product, $before));
        $this->assertSame(13, $this->stock('product_variants', $home), 'the sale made meanwhile is kept');
        $this->assertSame(13, $this->stock('product_variants', $local));
    }

    private function batch(int $product_id, ?int $variant_id, int $qty, string $on): void
    {
        self::$pdo->prepare('INSERT INTO distribution_batches (product_id, variant_id, quantity, produced_on) VALUES (?,?,?,?)')
            ->execute([$product_id, $variant_id, $qty, $on]);
    }

    public function testTheHomeSiteSaysHowManyUnitsWereMadeBetweenTwoDates(): void
    {
        $this->requireDb();
        [, , $home_variant] = $this->sharedVariant(local_stock: 0, home_stock: 0);
        $home_product = (int) self::$pdo->query("SELECT product_id FROM product_variants WHERE id = $home_variant")->fetchColumn();
        $other = $this->variant($home_product, 0);
        $this->batch($home_product, $home_variant, 100, '2025-12-31');   // before
        $this->batch($home_product, $home_variant, 198, '2026-01-01');
        $this->batch($home_product, $home_variant, 50, '2026-12-31');
        $this->batch($home_product, $home_variant, 7, '2027-01-01');     // after
        $this->batch($home_product, $other, 30, '2026-06-01');           // a variant not shared

        $serve = fn(array $req) => shared_stock_serve(self::$pdo, SharedStockLoopback::$client, ['action' => 'produced'] + $req);
        $item  = "product_variants:$home_variant";
        $this->assertSame([$item => 248], $serve(['items' => [$item, "product_variants:$other"], 'from' => '2026-01-01', 'to' => '2026-12-31'])['body']['produced']);
        $this->assertSame([$item => 255], $serve(['items' => [$item], 'from' => '2026-01-01'])['body']['produced'], 'no end date: until today and on');
        $this->assertSame(['2026-01-01' => 198, '2026-12-31' => 50], $serve(['items' => [$item, "product_variants:$other"], 'from' => '2026-01-01', 'to' => '2026-12-31'])['body']['days'], 'the days, only for the items asked about');
        foreach ([['from' => ''], ['from' => '2026-02-31'], ['from' => '2026-05-01', 'to' => '2026-04-01'], ['from' => "2026-01-01' OR 1=1"]] as $bad) {
            $this->assertSame(400, $serve(['items' => [$item]] + $bad)['status']);
        }
    }

    public function testAProductItemCountsEveryVariantsBatches(): void
    {
        $this->requireDb();
        $home = $this->product();
        $v1 = $this->variant($home, 0);
        $v2 = $this->variant($home, 0);
        $local = $this->product();
        SharedStockLoopback::setUp(products: [$local => $home]);
        $this->batch($home, $v1, 20, '2026-03-01');
        $this->batch($home, $v2, 30, '2026-04-01');

        $this->assertSame(50, shared_stock_produced('2026-01-01', '2026-12-31'));
        $this->assertSame(['2026-03-01' => 20, '2026-04-01' => 30], shared_stock_produced_days('2026-01-01', '2026-12-31'));
    }

    public function testUnitsMadeAreAskedForOnceAnHourAndTheLastAnswerStaysWhenTheHomeSiteIsDown(): void
    {
        $this->requireDb();
        [, , $home_variant] = $this->sharedVariant(local_stock: 0, home_stock: 0);
        $home_product = (int) self::$pdo->query("SELECT product_id FROM product_variants WHERE id = $home_variant")->fetchColumn();
        $this->batch($home_product, $home_variant, 40, '2026-02-01');

        $this->assertSame(40, shared_stock_produced('2026-01-01', '2027-12-31'));
        $this->batch($home_product, $home_variant, 10, '2026-03-01');
        $this->assertSame(40, shared_stock_produced('2026-01-01', '2027-12-31'), 'the hour-old answer is reused');
        $this->assertCount(1, array_filter(SharedStockLoopback::$sent, fn($r) => $r['action'] === 'produced'));

        $key = 'shared_stock_produced_' . substr(sha1(shared_stock_config()['client'] . '|2026-01-01|2027-12-31'), 0, 16);   // this range's saved answer
        setting_set($key, json_encode(['at' => time() - 7200, 'units' => 40]));
        SharedStockLoopback::down();
        $this->assertSame(40, shared_stock_produced('2026-01-01', '2027-12-31'), 'down: the last answer');
        $this->assertNull(shared_stock_produced_days('2026-01-01', '2027-12-31'), 'an answer saved before the days were sent has none');

        SharedStockLoopback::setUp(variants: [array_key_first(shared_stock_config()['variants']) => $home_variant]);
        SharedStockLoopback::down();
        $this->assertNull(shared_stock_produced('2026-01-01', '2027-12-31'), 'a site that never got an answer has no number');
    }
}
