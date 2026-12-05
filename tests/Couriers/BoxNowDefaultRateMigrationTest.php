<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * migrations/059_boxnow_default_rate.sql — the untouched 3.99 BoxNow default
 * becomes 1.99; a price an admin entered is kept.
 *
 * Runs the migration on a private connection where `shipping_rates` is a
 * TEMPORARY table shadowing the real one, so the dev database is never touched.
 */
#[Group('couriers')]
final class BoxNowDefaultRateMigrationTest extends TestCase
{
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        $this->pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->pdo->exec("CREATE TEMPORARY TABLE shipping_rates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            courier VARCHAR(30) NOT NULL,
            delivery_type ENUM('office','apt','address','locker') NOT NULL,
            rate_eur DECIMAL(10,2) NOT NULL,
            UNIQUE KEY courier_type (courier, delivery_type)
        )");
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    private function migrate(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/059_boxnow_default_rate.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $this->pdo->exec($stmt);
    }

    private function rates(): array
    {
        return $this->pdo->query("SELECT CONCAT(courier,'/',delivery_type), rate_eur FROM shipping_rates")
                         ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function testTheUntouchedDefaultBecomesOneNinetyNine(): void
    {
        $this->pdo->exec("INSERT INTO shipping_rates (courier,delivery_type,rate_eur) VALUES
            ('boxnow','locker',3.99), ('speedy','office',3.99)");
        $this->migrate();
        $this->assertSame(['boxnow/locker' => '1.99', 'speedy/office' => '3.99'], $this->rates());
    }

    public function testAPriceTheAdminEnteredIsKept(): void
    {
        $this->pdo->exec("INSERT INTO shipping_rates (courier,delivery_type,rate_eur) VALUES ('boxnow','locker',1.54)");
        $this->migrate();
        $this->assertSame(['boxnow/locker' => '1.54'], $this->rates());
    }
}
