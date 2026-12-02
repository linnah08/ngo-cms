<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Document numbering (includes/document_numbers.php): the site's own counter,
 * and numbering shared with another site that asks this one over HTTPS. The
 * "home site" is this test database: a fake transport hands the request
 * straight to document_sequence_serve(), as api/document-number.php does.
 */
final class DocumentNumbersTest extends TestCase
{
    private const KEY = 'phpunit-key-0123456789abcdef0123456789abcdef';

    private PDO $pdo;
    private string $type;
    /** What the fake home site was asked. */
    private array $asked = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('DB not available.');
        $this->pdo  = get_pdo();
        $this->type = 'phpunit_' . bin2hex(random_bytes(4));
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/056_document_number_claims.sql'));
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_docseq_config'], $GLOBALS['_docseq_transport']);
        if (!isset($this->pdo)) return;
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        $this->pdo->prepare('DELETE FROM document_sequences WHERE type = ?')->execute([$this->type]);
        $this->pdo->prepare('DELETE FROM document_number_claims WHERE type = ?')->execute([$this->type]);
    }

    private function last(): int
    {
        $s = $this->pdo->prepare('SELECT last_number FROM document_sequences WHERE type = ?');
        $s->execute([$this->type]);
        return (int) $s->fetchColumn();
    }

    private function setLast(int $n): void
    {
        $this->pdo->prepare('INSERT INTO document_sequences (type, last_number) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_number = VALUES(last_number)')
            ->execute([$this->type, $n]);
    }

    /** This site asks a home site; the home site answers from the same database. */
    private function asClient(?callable $home = null): void
    {
        $GLOBALS['_docseq_config'] = ['url' => 'https://home.example', 'key' => self::KEY,
                                      'clients' => ['client.example' => self::KEY]];
        $GLOBALS['_docseq_transport'] = $home ?? function (string $url, string $key, array $body): array {
            $this->asked[] = [$url, $body];
            $client = document_sequence_client_for_key($key);
            if ($client === null) return ['status' => 401, 'json' => ['error' => 'wrong key']];
            $r = document_sequence_serve(get_pdo(), $client, $body);
            return ['status' => $r['status'], 'json' => $r['body']];
        };
    }

    // ── A site of its own ─────────────────────────────────────────────────────

    public function test_own_numbering_creates_the_counter_and_counts_up(): void
    {
        $GLOBALS['_docseq_config'] = [];
        $this->assertSame(1, document_sequence_next($this->pdo, $this->type));
        $this->assertSame(2, document_sequence_next($this->pdo, $this->type, 'a ref changes nothing here'));
        $this->assertSame(2, $this->last());
    }

    public function test_it_joins_the_callers_transaction(): void
    {
        $GLOBALS['_docseq_config'] = [];
        $this->pdo->beginTransaction();
        $this->assertSame(1, document_sequence_next($this->pdo, $this->type));
        $this->assertTrue($this->pdo->inTransaction(), 'the caller still owns the transaction');
        $this->pdo->rollBack();
        $this->assertSame(0, $this->last());
    }

    public function test_setting_the_next_number_on_its_own_counter(): void
    {
        $GLOBALS['_docseq_config'] = [];
        document_sequence_set_last($this->pdo, $this->type, 41);
        $this->assertSame(41, document_sequence_last_all($this->pdo)[$this->type]);
        $this->assertSame(42, document_sequence_next($this->pdo, $this->type));
    }

    public function test_a_site_that_numbers_on_its_own_is_not_shared(): void
    {
        $GLOBALS['_docseq_config'] = [];
        $this->assertFalse(document_sequence_is_shared());
        $this->assertSame('', document_sequence_home_name());
    }

    // ── Asking the home site ──────────────────────────────────────────────────

    public function test_the_number_comes_from_the_home_site_and_this_counter_keeps_level(): void
    {
        $this->asClient(function (string $url, string $key, array $body): array {
            $this->asked[] = [$url, $key, $body];
            return ['status' => 200, 'json' => ['number' => 58]];
        });
        $this->setLast(41);
        $this->assertSame(58, document_sequence_next($this->pdo, $this->type, 'LA-1 invoice'));
        $this->assertSame(58, $this->last(), 'switching the setting off later repeats nothing');
        $this->assertSame(['https://home.example/api/document-number.php', self::KEY,
                           ['action' => 'next', 'type' => $this->type, 'ref' => 'LA-1 invoice']], $this->asked[0]);
        $this->assertTrue(document_sequence_is_shared());
        $this->assertSame('home.example', document_sequence_home_name());
    }

    public function test_the_same_document_asked_again_gets_the_same_number(): void
    {
        $this->asClient();
        $this->setLast(9);
        $first = document_sequence_next($this->pdo, $this->type, 'LA-1 invoice');
        $this->assertSame(10, $first);
        $this->assertSame(10, document_sequence_next($this->pdo, $this->type, 'LA-1 invoice'), 'a retry: same number, no gap');
        $this->assertSame(11, document_sequence_next($this->pdo, $this->type, 'LA-2 invoice'));
        $this->assertSame(12, document_sequence_next($this->pdo, $this->type), 'no ref: always a new number');
        $this->assertSame(13, document_sequence_next($this->pdo, $this->type));

        $claims = array_values(array_filter(document_sequence_recent_claims($this->pdo, 50), fn ($c) => $c['type'] === $this->type));
        $this->assertSame([13, 12, 11, 10], array_map(fn ($c) => (int) $c['number'], $claims), 'the home site records every number it gave');
        $this->assertSame('client.example', $claims[0]['client']);
    }

    public function test_reading_the_counters_asks_the_home_site(): void
    {
        $this->asClient(fn () => ['status' => 200, 'json' => ['last' => [$this->type => 77]]]);
        $this->setLast(5);
        $this->assertSame(77, document_sequence_last_all($this->pdo)[$this->type]);
    }

    public function test_the_next_number_is_changed_on_the_home_site_only(): void
    {
        $this->asClient();
        $this->setLast(5);
        try {
            document_sequence_set_last($this->pdo, $this->type, 100);
            $this->fail('a client site changed the shared counter');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('home.example', $e->getMessage());
        }
        $this->assertSame(5, $this->last());
    }

    public function test_an_unreachable_home_site_issues_nothing_and_says_so_plainly(): void
    {
        foreach ([
            fn () => ['status' => 0, 'json' => null, 'error' => 'Could not resolve host'],
            fn () => ['status' => 500, 'json' => ['error' => 'server']],
            fn () => ['status' => 200, 'json' => ['number' => 0]],
            fn () => throw new RuntimeException('curl blew up'),
        ] as $home) {
            $this->asClient($home);
            try {
                document_sequence_next($this->pdo, $this->type, 'LA-1 invoice');
                $this->fail('a number was issued without the home site');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Общата номерация', $e->getMessage());
                $this->assertStringNotContainsString('home.example', $e->getMessage(), 'no addresses in the browser');
            }
        }
        $this->assertSame(0, $this->last(), 'own counter untouched');
        $this->expectException(RuntimeException::class);
        document_sequence_last_all($this->pdo);
    }

    public function test_a_wrong_key_is_refused(): void
    {
        $this->asClient();
        $GLOBALS['_docseq_config']['clients'] = ['client.example' => str_repeat('x', 40)];
        $this->expectException(RuntimeException::class);
        document_sequence_next($this->pdo, $this->type);
    }

    public function test_only_an_https_address_is_used(): void
    {
        $GLOBALS['_docseq_config'] = ['url' => 'http://home.example', 'key' => self::KEY];
        $GLOBALS['_docseq_transport'] = fn () => $this->fail('the key was sent over plain http');
        $this->expectException(RuntimeException::class);
        document_sequence_next($this->pdo, $this->type);
    }

    public function test_the_old_database_setting_issues_nothing(): void
    {
        $GLOBALS['_docseq_config'] = ['old_db' => true];
        try {
            document_sequence_next($this->pdo, $this->type);
            $this->fail('the old setting numbered from this site\'s own counter');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('настрои наново', $e->getMessage());
        }
        $this->assertSame(0, $this->last());
    }

    // ── Answering as the home site ────────────────────────────────────────────

    public function test_keys_identify_the_client_and_short_keys_never_match(): void
    {
        $GLOBALS['_docseq_config'] = ['clients' => ['a.example' => self::KEY, 'b.example' => 'short']];
        $this->assertSame('a.example', document_sequence_client_for_key(self::KEY));
        $this->assertNull(document_sequence_client_for_key(self::KEY . 'x'));
        $this->assertNull(document_sequence_client_for_key('short'));
        $this->assertNull(document_sequence_client_for_key(''));
        $this->assertTrue(document_sequence_is_shared(), 'the home site says the numbering is shared');
    }

    public function test_bad_requests_get_no_number(): void
    {
        $this->setLast(3);
        foreach ([
            ['action' => 'next', 'type' => 'Invoice; DROP'],
            ['action' => 'next', 'type' => ''],
            ['action' => 'next', 'type' => $this->type, 'ref' => str_repeat('x', 121)],
            ['action' => 'next', 'type' => $this->type, 'ref' => "line\nbreak"],
            ['action' => 'set', 'type' => $this->type],
            [],
        ] as $req) {
            $this->assertSame(400, document_sequence_serve($this->pdo, 'client.example', $req)['status'], json_encode($req));
        }
        $this->assertSame(3, $this->last());
    }
}
