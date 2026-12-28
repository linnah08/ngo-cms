<?php
require_once dirname(__DIR__, 2) . '/includes/site_clock.php';
if (!defined('DB_HOST')) {
    $_db_root = $_SERVER['DOCUMENT_ROOT'] ?: dirname(__DIR__, 2);
    require_once $_db_root . '/db.config.php';
}

/**
 * The site's database connection. Same as PDO, except that a transaction ending
 * tells shared stock (includes/shared_stock.php), so a stock move the home site
 * made for a sale that is then rolled back is undone there too.
 */
class SitePDO extends PDO
{
    public function commit(): bool
    {
        $ok = parent::commit();
        if (function_exists('shared_stock_transaction_ended')) shared_stock_transaction_ended(true);
        return $ok;
    }

    public function rollBack(): bool
    {
        $ok = parent::rollBack();
        if (function_exists('shared_stock_transaction_ended')) shared_stock_transaction_ended(false);
        return $ok;
    }
}

function get_pdo(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new SitePDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // NOW() and CURRENT_TIMESTAMP follow the site's clock (includes/site_clock.php). An
    // offset, not 'Europe/Sofia': many servers have no time zone names loaded.
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    // Products whose stock another site keeps: refresh their count once per request.
    if (defined('SHARED_STOCK')) {
        require_once dirname(__DIR__, 2) . '/includes/shared_stock.php';
        shared_stock_sync($pdo);
    }
    return $pdo;
}
