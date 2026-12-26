<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * shared_stock_sync() runs from get_pdo() on every request, so it must ask the
 * home site at most once an hour — even on a page that never loaded
 * includes/settings.php. Without that, every page view on the selling site
 * waited on the home site, and a busy minute ran both sites (one hosting
 * account, one process limit) out of PHP processes: "timed out after 10000 ms".
 *
 * The test suite's bootstrap loads settings.php, so this runs in a fresh PHP
 * process that loads only what a page does before get_pdo().
 */
#[Group('shop')]
final class SharedStockThrottleTest extends TestCase
{
    public function testTheSyncAsksTheHomeSiteOnceAnHourOnAPageWithoutSettingsLoaded(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');

        $saved = setting_get('shared_stock_synced_at', '');
        $root  = dirname(__DIR__, 2);
        $child = <<<'PHP'
        <?php
        $root = $argv[1];
        $_SERVER['DOCUMENT_ROOT'] = $root;
        $_SERVER['REQUEST_URI']   = '/';
        $_SERVER['HTTP_HOST']     = 'localhost';
        define('MAIL_DISABLED', true);
        require $root . '/vendor/autoload.php';
        require $root . '/db.config.php';
        require $root . '/config.php';
        require $root . '/admin/includes/db.php';
        require $root . '/includes/shared_stock.php';
        $loaded_before = function_exists('setting_get');

        $calls = 0;
        $GLOBALS['_shared_stock_config'] = [
            'url' => 'https://home.example', 'client' => 'test', 'secret' => str_repeat('s', 40),
            'products' => [999999001 => 999999002],
        ];
        $GLOBALS['_shared_stock_transport'] = function () use (&$calls): array {
            $calls++;
            return ['status' => 200, 'json' => ['counts' => []], 'error' => ''];
        };
        $pdo = get_pdo();
        $pdo->exec("DELETE FROM settings WHERE `key` = 'shared_stock_synced_at'");
        shared_stock_sync($pdo);
        shared_stock_sync($pdo);
        shared_stock_sync($pdo);
        echo json_encode(['settings_loaded_before' => $loaded_before, 'calls' => $calls]);
        PHP;
        $file = tempnam(sys_get_temp_dir(), 'om_throttle_') . '.php';
        file_put_contents($file, $child);
        try {
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1');
        } finally {
            unlink($file);
            if ($saved === '') {
                get_pdo()->exec("DELETE FROM settings WHERE `key` = 'shared_stock_synced_at'");
            } else {
                setting_set('shared_stock_synced_at', $saved);
            }
        }
        $r = json_decode(trim((string) $out), true);
        $this->assertIsArray($r, 'child process output: ' . $out);
        $this->assertFalse($r['settings_loaded_before'], 'the scenario needs a page that has not loaded settings.php');
        $this->assertSame(1, $r['calls'], 'three syncs in one hour should ask the home site once');
    }
}
