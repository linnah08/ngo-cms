<?php

use PHPUnit\Framework\TestCase;

/**
 * PHP and the database must agree on what time it is, whatever the server's own
 * settings are. Hosting often runs PHP on UTC and the database on local time:
 * the 15-minute login lock then lasted over two hours, and a document issued
 * just after midnight carried the day before.
 */
class SiteClockTest extends TestCase
{
    /** Runs $code in a PHP process that starts on UTC, like the hosting does. */
    private function onUtcServer(string $code): string
    {
        $root = dirname(__DIR__);
        $file = tempnam(sys_get_temp_dir(), 'clock');
        file_put_contents($file, '<?php $_SERVER["DOCUMENT_ROOT"] = ' . var_export($root, true) . ';'
            . '$_SERVER["REQUEST_URI"] = "/"; $_SERVER["HTTP_HOST"] = "localhost";' . $code);
        try {
            return trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d date.timezone=UTC ' . escapeshellarg($file) . ' 2>&1'));
        } finally {
            unlink($file);
        }
    }

    public function test_the_site_runs_on_bulgarian_time(): void
    {
        $this->assertSame('Europe/Sofia', $this->onUtcServer(
            'require $_SERVER["DOCUMENT_ROOT"] . "/config.php"; echo date_default_timezone_get();'
        ));
    }

    public function test_a_job_that_only_opens_the_database_gets_it_too(): void
    {
        $this->assertSame('Europe/Sofia', $this->onUtcServer(
            'require $_SERVER["DOCUMENT_ROOT"] . "/admin/includes/db.php"; echo date_default_timezone_get();'
        ));
    }

    /** It picks the day's articles before (or without) loading config.php. */
    public function test_the_article_publisher_sets_the_clock_before_reading_the_date(): void
    {
        $src   = (string) file_get_contents(dirname(__DIR__) . '/admin/publish-scheduled.php');
        $clock = strpos($src, '/includes/site_clock.php');
        $this->assertNotFalse($clock);
        $this->assertLessThan(strpos($src, "date('Y-m-d')"), $clock);
    }

    public function test_the_database_and_php_show_the_same_time(): void
    {
        $gap = $this->onUtcServer(
            'require $_SERVER["DOCUMENT_ROOT"] . "/config.php"; require_once $_SERVER["DOCUMENT_ROOT"] . "/admin/includes/db.php";'
            . 'echo abs(time() - strtotime(get_pdo()->query("SELECT NOW()")->fetchColumn()));'
        );
        $this->assertMatchesRegularExpression('/^\d+$/', $gap);
        $this->assertLessThan(10, (int) $gap);
    }

    /** The connection follows the site's clock, not the database server's own zone. */
    public function test_the_connection_is_told_the_site_time(): void
    {
        $this->assertSame((new DateTimeImmutable('now', new DateTimeZone('Europe/Sofia')))->format('P'), $this->onUtcServer(
            'require $_SERVER["DOCUMENT_ROOT"] . "/config.php"; require_once $_SERVER["DOCUMENT_ROOT"] . "/admin/includes/db.php";'
            . 'echo get_pdo()->query("SELECT @@session.time_zone")->fetchColumn();'
        ));
    }

    public function test_the_login_limit_ends_after_its_window(): void
    {
        $out = $this->onUtcServer(
            'require $_SERVER["DOCUMENT_ROOT"] . "/config.php"; require_once $_SERVER["DOCUMENT_ROOT"] . "/admin/includes/auth.php";'
            . '$_SERVER["REMOTE_ADDR"] = "203.0.113.77"; $a = "clock_test_" . bin2hex(random_bytes(4)); $p = get_pdo();'
            . 'rate_limit_exceeded($a, 1, 900); echo rate_limit_exceeded($a, 1, 900) ? "locked" : "open", " ";'
            . '$p->prepare("UPDATE rate_limits SET created_at = NOW() - INTERVAL 16 MINUTE WHERE action = ?")->execute([$a]);'
            . 'echo rate_limit_exceeded($a, 1, 900) ? "locked" : "open";'
            . '$p->prepare("DELETE FROM rate_limits WHERE action = ?")->execute([$a]);'
        );
        $this->assertSame('locked open', $out);
    }
}
