<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * order_insert(): an order whose random number is already taken is saved
 * under another number instead of failing.
 */
#[Group('shop')]
#[Group('db')]
final class OrderNumberClashTest extends TestCase
{
    private const SQL = "INSERT INTO orders
        (order_number, type, status, customer_name, customer_email, items,
         subtotal_eur, shipping_eur, total_eur, payment_method, payment_status)
        VALUES (?, 'donation', 'new', ?, 'clash@example.com', '[]', 5, 0, 5, 'card', 'pending')";

    private static ?PDO $pdo = null;
    private array $numbers = [];

    public static function setUpBeforeClass(): void
    {
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
        self::$pdo = get_pdo();
    }

    protected function setUp(): void
    {
        if (!test_db_available()) {
            $this->markTestSkipped('No DB configured (db.config.php missing or unreachable).');
        }
    }

    protected function tearDown(): void
    {
        if (self::$pdo && $this->numbers) {
            if (self::$pdo->inTransaction()) self::$pdo->rollBack();
            $in = implode(',', array_fill(0, count($this->numbers), '?'));
            self::$pdo->prepare("DELETE FROM orders WHERE order_number IN ($in)")->execute($this->numbers);
        }
    }

    /** Numbers handed out in turn, like generate_order_number() drawing them. */
    private function numbers(string ...$list): callable
    {
        array_push($this->numbers, ...$list);
        return function () use (&$list): string {
            return array_shift($list) ?? throw new LogicException('Out of numbers');
        };
    }

    private function freshNumber(): string
    {
        do {
            $n = generate_order_number();
            $taken = self::$pdo->prepare('SELECT 1 FROM orders WHERE order_number = ?');
            $taken->execute([$n]);
        } while ($taken->fetchColumn() || in_array($n, $this->numbers, true));
        return $n;
    }

    public function testDefaultNumbersAreOrderNumbers(): void
    {
        $n = order_insert(self::$pdo, self::SQL, ['Тест']);
        $this->numbers[] = $n;
        $this->assertTrue(is_order_number($n));
    }

    public function testATakenNumberIsReplacedByTheNextOne(): void
    {
        $taken = $this->freshNumber();
        $this->numbers[] = $taken;
        $free  = $this->freshNumber();
        order_insert(self::$pdo, self::SQL, ['Първа'], $this->numbers($taken));

        $used = order_insert(self::$pdo, self::SQL, ['Втора'], $this->numbers($taken, $free));

        $this->assertSame($free, $used);
        $row = self::$pdo->prepare('SELECT customer_name FROM orders WHERE order_number = ?');
        $row->execute([$free]);
        $this->assertSame('Втора', $row->fetchColumn());
        $row->execute([$taken]);
        $this->assertSame('Първа', $row->fetchColumn(), 'the first order is left as it was');
    }

    public function testAClashInsideATransactionKeepsTheTransaction(): void
    {
        $taken = $this->freshNumber();
        $free  = $this->freshNumber();
        order_insert(self::$pdo, self::SQL, ['Първа'], $this->numbers($taken));

        self::$pdo->beginTransaction();
        $used = order_insert(self::$pdo, self::SQL, ['Втора'], $this->numbers($taken, $free));
        self::$pdo->commit();

        $row = self::$pdo->prepare('SELECT COUNT(*) FROM orders WHERE order_number = ?');
        $row->execute([$used]);
        $this->assertSame(1, (int) $row->fetchColumn());
    }

    public function testGivesUpAfterTheLastTry(): void
    {
        $taken = $this->freshNumber();
        order_insert(self::$pdo, self::SQL, ['Първа'], $this->numbers($taken));

        $this->expectException(PDOException::class);
        order_insert(self::$pdo, self::SQL, ['Втора'], $this->numbers($taken, $taken, $taken), 3);
    }

    public function testOtherErrorsAreNotRetried(): void
    {
        $calls = 0;
        $next  = function () use (&$calls): string {
            $calls++;
            $n = $this->freshNumber();
            $this->numbers[] = $n;
            return $n;
        };
        try {
            order_insert(self::$pdo, 'INSERT INTO orders (order_number, no_such_column) VALUES (?, ?)', ['x'], $next);
            $this->fail('expected an error');
        } catch (PDOException $e) {
            $this->assertLessThanOrEqual(1, $calls, "an error that is not a taken number is not retried");
        }
    }
}
