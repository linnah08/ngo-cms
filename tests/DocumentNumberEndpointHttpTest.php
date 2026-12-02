<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * api/document-number.php over real HTTP: only POST, only with a client's key.
 * (What a client with the right key gets is covered in DocumentNumbersTest.)
 */
final class DocumentNumberEndpointHttpTest extends TestCase
{
    private static $proc = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__);
        $port = 8000 + random_int(100, 900);
        self::$base = "http://127.0.0.1:{$port}";
        $log  = tempnam(sys_get_temp_dir(), 'om_docnum_srv_');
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
        $ch = curl_init(self::$base . '/api/document-number.php');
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
        [$status, $json] = $this->call('GET');
        $this->assertSame(405, $status);
        $this->assertArrayNotHasKey('number', (array) $json);
    }

    public function test_no_number_without_a_clients_key(): void
    {
        $body = json_encode(['action' => 'next', 'type' => 'invoice']);
        foreach ([[], ['X-Document-Key: ' . str_repeat('a', 64)], ['X-Document-Key: short']] as $headers) {
            [$status, $json] = $this->call('POST', array_merge(['Content-Type: application/json'], $headers), $body);
            $this->assertSame(401, $status);
            $this->assertArrayNotHasKey('number', (array) $json);
        }
    }
}
