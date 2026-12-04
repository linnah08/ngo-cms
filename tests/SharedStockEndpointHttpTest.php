<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * api/shared-stock.php over real HTTP: only POST, only signed by a known site.
 * (What a signed request gets is covered in tests/Shop/SharedStockTest.php.)
 */
final class SharedStockEndpointHttpTest extends TestCase
{
    private static $proc = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__);
        $port = 8000 + random_int(100, 900);
        self::$base = "http://127.0.0.1:{$port}";
        $log  = tempnam(sys_get_temp_dir(), 'om_sharedstock_srv_');
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']], $pipes, $root);
        if (is_resource($proc)) self::$proc = $proc;
        for ($i = 0; $i < 30; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($fp) { fclose($fp); return; }
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$proc)) proc_terminate(self::$proc);
    }

    /** @return array{0:int, 1:?array} */
    private function call(string $method, array $headers = [], string $body = ''): array
    {
        $ch = curl_init(self::$base . '/api/shared-stock.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method,
                                CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body]);
        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status === 0) $this->markTestSkipped('Test server did not start.');
        return [$status, json_decode((string) $raw, true)];
    }

    public function test_only_post(): void
    {
        [$status] = $this->call('GET');
        $this->assertSame(405, $status);
    }

    public function test_nothing_without_a_valid_signature(): void
    {
        $body = json_encode(['action' => 'counts', 'items' => ['products:1']]);
        $forged = ['X-Stock-Client: someone', 'X-Stock-Time: ' . time(), 'X-Stock-Nonce: ' . bin2hex(random_bytes(16)),
                   'X-Stock-Signature: ' . hash_hmac('sha256', 'x', 'guess')];
        foreach ([[], $forged] as $headers) {
            [$status, $json] = $this->call('POST', array_merge(['Content-Type: application/json'], $headers), $body);
            $this->assertSame(401, $status);
            $this->assertArrayNotHasKey('counts', (array) $json);
        }
    }
}
