<?php
declare(strict_types=1);

/**
 * Shared stock in one test database: the "home site" is a second connection to
 * it, and the selling site's signed requests go straight to the home site's
 * verify + serve, as api/shared-stock.php runs them — no web server in between.
 *
 * A plain PDO for the home side: a SitePDO there would end the selling site's
 * transaction bookkeeping whenever the home side commits.
 */
final class SharedStockLoopback
{
    public const SECRET = 'test-secret-0123456789abcdefghijklmnopqrstuvwxyz';

    public static ?PDO $home = null;
    public static string $client = '';
    /** @var list<array{action:string, body:array}> every request the selling site sent */
    public static array $sent = [];

    /**
     * Set up both sides. $products / $variants map the selling site's ids to the home
     * rows, as SHARED_STOCK does; the home side allows exactly those items unless
     * $allowed names others.
     */
    public static function setUp(array $products = [], array $variants = [], ?array $allowed = null): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/shared_stock.php';
        self::$home ??= new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        self::$client = 'shop-' . bin2hex(random_bytes(4)) . '.test';
        self::$sent   = [];
        $GLOBALS['_shared_stock_config'] = [
            'url' => 'https://home.test', 'client' => self::$client, 'secret' => self::SECRET, 'name' => 'home.test',
            'products' => $products, 'variants' => $variants,
        ];
        if ($allowed === null) {
            $allowed = [];
            foreach (shared_stock_config()['products'] as $h) $allowed[] = $h['table'] . ':' . $h['id'];
            foreach (shared_stock_config()['variants'] as $h) $allowed[] = $h['table'] . ':' . $h['id'];
        }
        $GLOBALS['_shared_stock_clients'] = [self::$client => ['secret' => self::SECRET, 'items' => $allowed]];
        $GLOBALS['_shared_stock_transport'] = static function (string $url, array $headers, string $body): array {
            $req = json_decode($body, true);
            self::$sent[] = ['action' => (string) ($req['action'] ?? ''), 'body' => $req];
            $client = shared_stock_verify(self::$home, $headers, $body);
            if ($client === null) return ['status' => 401, 'json' => ['error' => 'not signed']];
            $res = shared_stock_serve(self::$home, $client, $req);
            return ['status' => $res['status'], 'json' => $res['body']];
        };
    }

    /** The home site can't be reached. */
    public static function down(): void
    {
        $GLOBALS['_shared_stock_transport'] = static fn(): array => ['status' => 0, 'json' => null, 'error' => 'connection refused'];
    }

    public static function tearDown(): void
    {
        if (self::$home && self::$client !== '') {
            self::$home->prepare('DELETE FROM shared_stock_moves WHERE client = ?')->execute([self::$client]);
            self::$home->prepare('DELETE FROM shared_stock_nonces WHERE client = ?')->execute([self::$client]);
        }
        unset($GLOBALS['_shared_stock_config'], $GLOBALS['_shared_stock_clients'], $GLOBALS['_shared_stock_transport']);
        self::$client = '';
    }
}
