<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ErrorAlertsTest extends TestCase
{
    private static \PDO $pdo;

    /** The local DB may hold a real config — put it back afterwards. */
    private const SETTINGS = [
        'error_alert_enabled', 'error_alert_email', 'error_alert_frequency',
        'error_alert_api_token', 'error_alert_last_hash', 'error_alert_last_hash_at',
    ];
    private static array $saved = [];

    public static function setUpBeforeClass(): void
    {
        if (!test_db_available()) {
            self::markTestSkipped('DB not available — skipping error-alerts tests.');
        }
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/error-alerts.php';
        self::$pdo = get_pdo();
        foreach (self::SETTINGS as $key) self::$saved[$key] = setting_get($key);
        error_alert_ensure_table();
        self::cleanUp();
    }

    /**
     * Every row these tests write: class TestCapture, or the made-up file
     * /f.php (the payment-error tests write class PaymentError, so the class
     * alone missed them and every run left three behind).
     */
    private static function cleanUp(): void
    {
        self::$pdo->exec("DELETE FROM error_alerts WHERE error_class = 'TestCapture' OR file = '/f.php'");
    }

    /** Tests run from the CLI, where only errors in the site's own files raise an alert. */
    private static function siteFile(string $path): string
    {
        return dirname(__DIR__) . '/' . $path;
    }

    public function testEnsureTableCreatesTable(): void
    {
        error_alert_ensure_table();
        $result = self::$pdo->query("SHOW TABLES LIKE 'error_alerts'")->fetchColumn();
        $this->assertSame('error_alerts', $result);
    }

    public function testCaptureInsertsRowWhenEnabled(): void
    {
        setting_set('error_alert_enabled',   '1');
        setting_set('error_alert_email',     'test@example.com');
        setting_set('error_alert_frequency', 'daily');

        error_alert_capture('TestCapture', 'Test message', self::siteFile('some/file.php'), 42);

        $row = self::$pdo->query(
            "SELECT * FROM error_alerts WHERE error_class = 'TestCapture' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($row);
        $this->assertSame('Test message', $row['message']);
        $this->assertSame(self::siteFile('some/file.php'), $row['file']);
        $this->assertSame(42, (int)$row['line']);
        $this->assertNull($row['sent_at']);
    }

    public function testCaptureDoesNothingWhenDisabled(): void
    {
        setting_set('error_alert_enabled', '0');

        $before = (int) self::$pdo->query(
            "SELECT COUNT(*) FROM error_alerts WHERE error_class = 'TestCapture'"
        )->fetchColumn();

        error_alert_capture('TestCapture', 'Should not insert', self::siteFile('file.php'), 1);

        $after = (int) self::$pdo->query(
            "SELECT COUNT(*) FROM error_alerts WHERE error_class = 'TestCapture'"
        )->fetchColumn();

        $this->assertSame($before, $after);
    }

    public function testCaptureSkipsCodeRunByHandOnTheServer(): void
    {
        setting_set('error_alert_enabled',   '1');
        setting_set('error_alert_email',     'test@example.com');
        setting_set('error_alert_frequency', 'daily');

        $before = (int) self::$pdo->query(
            "SELECT COUNT(*) FROM error_alerts WHERE error_class = 'TestCapture'"
        )->fetchColumn();

        error_alert_capture('TestCapture', 'php -r typo', 'Command line code', 3);
        error_alert_capture('TestCapture', 'piped script typo', 'Standard input code', 1);
        error_alert_capture('TestCapture', 'scratch script typo', '/home/someone/docseq-check.php', 8);

        $after = (int) self::$pdo->query(
            "SELECT COUNT(*) FROM error_alerts WHERE error_class = 'TestCapture'"
        )->fetchColumn();

        $this->assertSame($before, $after);
    }

    public function testMessageTruncatedAt2000Chars(): void
    {
        setting_set('error_alert_enabled',   '1');
        setting_set('error_alert_email',     'test@example.com');
        setting_set('error_alert_frequency', 'daily');

        error_alert_capture('TestCapture', str_repeat('x', 3000), self::siteFile('file.php'), 1);

        $row = self::$pdo->query(
            "SELECT message FROM error_alerts WHERE error_class = 'TestCapture' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertLessThanOrEqual(2000, mb_strlen($row['message']));
    }

    public function testFloodProtectionSkipsSendForSameHashWithin5Min(): void
    {
        error_alert_ensure_table();
        self::$pdo->prepare(
            "INSERT INTO error_alerts (error_class, message, file, line) VALUES ('TestCapture', 'Flood test', '/f.php', 7)"
        )->execute();
        $id  = (int) self::$pdo->lastInsertId();
        $sel = self::$pdo->prepare('SELECT * FROM error_alerts WHERE id = ?');
        $sel->execute([$id]);
        $row = $sel->fetch(\PDO::FETCH_ASSOC);

        // Prime the flood guard so it looks like this error was just sent
        $hash = md5('TestCapture' . 'Flood test' . '/f.php' . '7');
        setting_set('error_alert_last_hash',    $hash);
        setting_set('error_alert_last_hash_at', date('Y-m-d H:i:s'));

        error_alert_send_immediate($row, 'test@example.com');

        // sent_at must still be NULL — send was suppressed
        $check = self::$pdo->prepare('SELECT sent_at FROM error_alerts WHERE id = ?');
        $check->execute([$id]);
        $sentAt = $check->fetchColumn();
        $this->assertNull($sentAt);

        // Cleanup flood guard
        setting_set('error_alert_last_hash',    '');
        setting_set('error_alert_last_hash_at', '');
    }

    private function insertAlert(string $message, ?string $sentAt, string $class = 'TestCapture'): int
    {
        self::$pdo->prepare(
            "INSERT INTO error_alerts (error_class, message, file, line, sent_at) VALUES (?, ?, '/f.php', 9, ?)"
        )->execute([$class, $message, $sentAt]);
        return (int) self::$pdo->lastInsertId();
    }

    private function alertRow(int $id): array
    {
        $sel = self::$pdo->prepare('SELECT * FROM error_alerts WHERE id = ?');
        $sel->execute([$id]);
        return $sel->fetch(\PDO::FETCH_ASSOC);
    }

    public function testSameErrorAlreadyEmailedTodayIsNotEmailedAgain(): void
    {
        $this->insertAlert('Repeat test', date('Y-m-d H:i:s', time() - 3600));
        $repeat = $this->insertAlert('Repeat test', null);

        $this->assertTrue(error_alert_sent_recently($this->alertRow($repeat)));

        error_alert_send_immediate($this->alertRow($repeat), 'test@example.com');
        $this->assertNull($this->alertRow($repeat)['sent_at'], 'the repeat is recorded but not emailed');
    }

    public function testSameErrorEmailedMoreThanADayAgoOrADifferentErrorIsEmailed(): void
    {
        $this->insertAlert('Old repeat', date('Y-m-d H:i:s', time() - 2 * 86400));
        $this->assertFalse(error_alert_sent_recently($this->alertRow($this->insertAlert('Old repeat', null))));

        $this->insertAlert('Order A failed', date('Y-m-d H:i:s'));
        $this->assertFalse(error_alert_sent_recently($this->alertRow($this->insertAlert('Order B failed', null))));

        // Never emailed before (alerts were only recorded) — the next one still goes out.
        $this->insertAlert('Unsent before', null);
        $this->assertFalse(error_alert_sent_recently($this->alertRow($this->insertAlert('Unsent before', null))));
    }

    public function testSamePaymentErrorIsEmailedOnlyOnceEver(): void
    {
        // A payment error names one order and the bank's reason; one email is enough,
        // however many days the unpaid-orders job keeps hitting it.
        $this->insertAlert('Payment OM-1: Order not found', date('Y-m-d H:i:s', time() - 5 * 86400), 'PaymentError');
        $this->assertTrue(error_alert_sent_recently($this->alertRow(
            $this->insertAlert('Payment OM-1: Order not found', null, 'PaymentError')
        )));

        // Another order still gets its own email.
        $this->assertFalse(error_alert_sent_recently($this->alertRow(
            $this->insertAlert('Payment OM-2: Order not found', null, 'PaymentError')
        )));
    }

    public function testSharedStockOutageIsEmailedOnceADayWhateverTheDetails(): void
    {
        // The other shop's site being down fails the count check and stock changes,
        // each with its own wording and timing numbers: still one outage, one email a day.
        $this->insertAlert('Shared stock: home.example — could not be reached, so its products keep the last stock count seen here. (HTTP 0 Operation timed out after 10001 milliseconds)', date('Y-m-d H:i:s', time() - 900), 'SharedStock');
        $this->assertTrue(error_alert_sent_recently($this->alertRow($this->insertAlert(
            'Shared stock: home.example — could not be reached, so a stock change for one of its products did not go through. (HTTP 0 Operation timed out after 10002 milliseconds)', null, 'SharedStock'
        ))));
    }

    public function testSharedStockOutageIsEmailedAgainTheNextDay(): void
    {
        self::cleanUp();
        $this->insertAlert('Shared stock: home.example — down (1)', date('Y-m-d H:i:s', time() - 2 * 86400), 'SharedStock');
        $this->assertFalse(error_alert_sent_recently($this->alertRow($this->insertAlert('Shared stock: home.example — down (2)', null, 'SharedStock'))));
    }

    // ── AI auto-fix groundwork: polling API support ─────────────────────────
    // (No ai_status/outcome tracking here — that lands with the routine itself.)

    public function testListRecentReturnsRowsNewestFirst(): void
    {
        // The database's own clock, as created_at's default uses: PHP runs in UTC
        // and MySQL may not, so a PHP time can land hours behind every real row.
        self::$pdo->exec(
            "INSERT INTO error_alerts (error_class, message, file, line, created_at) VALUES ('TestCapture', 'Recent 1', '/f.php', 1, NOW() - INTERVAL 60 SECOND)"
        );
        $olderId = (int) self::$pdo->lastInsertId();

        self::$pdo->exec(
            "INSERT INTO error_alerts (error_class, message, file, line, created_at) VALUES ('TestCapture', 'Recent 2', '/f.php', 2, NOW())"
        );
        $newerId = (int) self::$pdo->lastInsertId();

        $recent = error_alert_list_recent(50);
        $ids    = array_column($recent, 'id');

        $this->assertContains($olderId, $ids);
        $this->assertContains($newerId, $ids);
        $this->assertLessThan(array_search($olderId, $ids), array_search($newerId, $ids));
    }

    public function testListRecentClampsLimit(): void
    {
        $recent = error_alert_list_recent(9999);
        $this->assertLessThanOrEqual(200, count($recent));
    }

    public function testGenerateApiTokenIsUniqueAndPersists(): void
    {
        $token1 = error_alert_generate_api_token();
        $this->assertSame($token1, error_alert_api_token());

        $token2 = error_alert_generate_api_token();
        $this->assertNotSame($token1, $token2);
        $this->assertSame($token2, error_alert_api_token());
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$pdo)) return;
        self::cleanUp();
        foreach (self::$saved as $key => $value) setting_set($key, $value);
    }
}
