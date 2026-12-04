<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Имейл до клиента" with the order's documents attached
 * (order_email_documents() / order_email_send() with doc_ids and new_email).
 * No email is sent: every send passes a capturing mailer; the database is SQLite in memory.
 */
#[Group('order-email-history')]
final class OrderEmailDocumentsTest extends TestCase
{
    /** @var list<array{order_id:int,to:string,subject:string,html:string,opts:array}> */
    private array $sent = [];
    private PDO $pdo;
    private string $root;

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/order_email_composer.php';
    }

    protected function setUp(): void
    {
        $this->sent = [];
        $this->pdo  = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_email TEXT, updated_at TEXT)');
        $this->pdo->exec('CREATE TABLE documents (id INTEGER PRIMARY KEY, order_id INT, type TEXT, refund_id INT DEFAULT 0,
            number INT, formatted_number TEXT, file_path TEXT, generated_at TEXT, signed_at TEXT NULL, emailed_at TEXT NULL)');
        $this->pdo->exec("INSERT INTO orders (id, customer_email) VALUES (7, 'maria@example.com'), (8, 'other@example.com'), (9, '')");

        $this->root = sys_get_temp_dir() . '/om_email_docs_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/documents', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/documents/*') ?: [] as $f) unlink($f);
        @rmdir($this->root . '/documents');
        @rmdir($this->root);
    }

    private function doc(int $id, int $order_id, string $type, string $no, string $when, array $extra = [], bool $file = true): void
    {
        $rel = 'documents/' . $type . '-' . $id . '.pdf';
        if ($file) file_put_contents($this->root . '/' . $rel, '%PDF-1.4 test');
        $this->pdo->prepare('INSERT INTO documents (id, order_id, type, refund_id, number, formatted_number, file_path, generated_at, signed_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $order_id, $type, $extra['refund_id'] ?? 0, (int)$no, $no, $rel, $when, $extra['signed_at'] ?? null]);
    }

    private function mailer(bool $ok = true): callable
    {
        return function (int $order_id, string $to, string $subject, string $html, array $opts) use ($ok): bool {
            $this->sent[] = compact('order_id', 'to', 'subject', 'html', 'opts');
            return $ok;
        };
    }

    private function order(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7, 'type' => 'physical', 'status' => 'confirmed', 'lang' => 'bg',
            'customer_name' => 'Фирма ООД', 'customer_email' => 'maria@example.com',
            'order_number' => 'ORD-20261204-AB12', 'total_eur' => '120.00',
            'payment_method' => 'bank', 'payment_status' => 'paid',
        ];
    }

    private function send(array $opts, array $order = [], bool $ok = true): array
    {
        $order = $this->order($order);
        return order_email_send($this->pdo, (int)$order['id'], $order, 'Вашата фактура', '<p>Здравейте</p>', 'invoice-customer',
            $this->mailer($ok), $opts + ['root' => $this->root]);
    }

    private function seedOrder7(): void
    {
        $this->doc(1, 7, 'invoice', '0000000012', '2026-12-01 10:00:00');
        $this->doc(2, 7, 'receipt', '0000000005', '2026-12-01 10:01:00');
        $this->doc(3, 7, 'credit_note', '0000000013', '2026-12-02 10:00:00', ['refund_id' => 4]);
        $this->doc(4, 7, 'donation_cert', '00007', '2026-12-03 10:00:00', ['signed_at' => '2026-12-03 11:00:00']);
        $this->doc(5, 7, 'donation_cert', '00008', '2026-12-03 12:00:00');   // not signed
        $this->doc(6, 8, 'invoice', '0000000014', '2026-12-03 13:00:00');     // another order
    }

    // ── which documents are offered ──────────────────────────────────────────

    public function testOffersInvoiceCreditNotesAndSignedCertificateOnly(): void
    {
        $this->seedOrder7();
        $docs = order_email_documents($this->pdo, 7, $this->root);

        $this->assertSame([1, 3, 4], array_column($docs, 'id'));
        $this->assertSame(['invoice', 'credit_note', 'donation_cert'], array_column($docs, 'type'));
        $this->assertSame('Фактура', $docs[0]['label']);
        $this->assertSame('0000000012', $docs[0]['formatted_number']);
        $this->assertSame('01.12.2026', $docs[0]['date']);
        $this->assertSame('invoice-0000000012.pdf', $docs[0]['name']);
        $this->assertSame('credit-note-0000000013.pdf', $docs[1]['name']);
        $this->assertSame('certificate-00007.pdf', $docs[2]['name']);
        $this->assertTrue($docs[0]['available']);
    }

    public function testDocumentWhoseFileIsMissingIsShownButNotAvailable(): void
    {
        $this->doc(1, 7, 'invoice', '0000000012', '2026-12-01 10:00:00', [], false);
        $docs = order_email_documents($this->pdo, 7, $this->root);

        $this->assertCount(1, $docs);
        $this->assertFalse($docs[0]['available']);
        $this->assertStringContainsString('генерирайте го отново', $docs[0]['note']);
    }

    // ── invoice preset ───────────────────────────────────────────────────────

    public function testInvoicePresetNeedsAnIssuedInvoice(): void
    {
        $without = order_email_choices($this->order(), []);
        $this->assertFalse($without['invoice-customer']['available']);
        $this->assertSame('само след издадена фактура', $without['invoice-customer']['note']);

        $this->doc(1, 7, 'invoice', '0000000012', '2026-12-01 10:00:00');
        $with = order_email_choices($this->order(), order_email_documents($this->pdo, 7, $this->root));
        $this->assertTrue($with['invoice-customer']['available']);
        $this->assertStringContainsString('ORD-20261204-AB12', $with['invoice-customer']['subject']);
    }

    public function testInvoiceEmailHasAHistoryLabel(): void
    {
        $this->assertSame('Фактура', order_email_kind_label('invoice-customer'));
    }

    // ── sending with attachments ─────────────────────────────────────────────

    public function testSendAttachesExactlyTheTickedDocumentsAndMarksThemEmailed(): void
    {
        $this->seedOrder7();
        $res = $this->send(['doc_ids' => [1, 4]]);

        $this->assertTrue($res['ok'], $res['error']);
        $this->assertCount(1, $this->sent);
        $att = $this->sent[0]['opts']['attachments'];
        $this->assertSame(['invoice-0000000012.pdf', 'certificate-00007.pdf'], array_column($att, 'name'));
        $this->assertSame($this->root . '/documents/invoice-1.pdf', $att[0]['path']);
        $this->assertSame('invoice-customer', $this->sent[0]['opts']['template_key']);

        $emailed = $this->pdo->query('SELECT id FROM documents WHERE emailed_at IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([1, 4], array_map('intval', $emailed));
    }

    public function testNoDocumentsTickedSendsWithoutAttachments(): void
    {
        $this->seedOrder7();
        $res = $this->send(['doc_ids' => []]);
        $this->assertTrue($res['ok']);
        $this->assertSame([], $this->sent[0]['opts']['attachments'] ?? []);
    }

    public function testFailedSendDoesNotMarkDocumentsEmailed(): void
    {
        $this->seedOrder7();
        $this->assertFalse($this->send(['doc_ids' => [1]], [], false)['ok']);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM documents WHERE emailed_at IS NOT NULL')->fetchColumn());
    }

    /** @return array<string,array{int}> */
    public static function refusedDocs(): array
    {
        return [
            'another order’s invoice' => [6],
            'unsigned certificate'    => [5],
            'receipt'                 => [2],
            'no such document'        => [999],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedDocs')]
    public function testDocumentThatCannotBeSentIsRefusedAndNothingGoesOut(int $doc_id): void
    {
        $this->seedOrder7();
        $res = $this->send(['doc_ids' => [1, $doc_id]]);
        $this->assertFalse($res['ok']);
        $this->assertNotSame('', $res['error']);
        $this->assertSame([], $this->sent);
    }

    public function testDocumentWhoseFileWentMissingIsRefused(): void
    {
        $this->seedOrder7();
        unlink($this->root . '/documents/invoice-1.pdf');
        $res = $this->send(['doc_ids' => [1]]);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('генерирайте', $res['error']);
        $this->assertSame([], $this->sent);
    }

    // ── order without an email address ───────────────────────────────────────

    public function testTypedEmailIsSavedOnTheOrderAndUsed(): void
    {
        $res = $this->send(['new_email' => ' office@firma.bg '], ['id' => 9, 'customer_email' => '']);
        $this->assertTrue($res['ok'], $res['error']);
        $this->assertSame('office@firma.bg', $this->sent[0]['to']);
        $this->assertSame('office@firma.bg', $this->pdo->query('SELECT customer_email FROM orders WHERE id = 9')->fetchColumn());
    }

    public function testInvalidTypedEmailIsRefusedAndNotSaved(): void
    {
        $res = $this->send(['new_email' => 'not-an-email'], ['id' => 9, 'customer_email' => '']);
        $this->assertFalse($res['ok']);
        $this->assertSame('Въведете валиден имейл адрес на клиента.', $res['error']);
        $this->assertSame([], $this->sent);
        $this->assertSame('', $this->pdo->query('SELECT customer_email FROM orders WHERE id = 9')->fetchColumn());
    }

    public function testTypedEmailNeverReplacesAnExistingAddress(): void
    {
        $res = $this->send(['new_email' => 'attacker@example.com']);
        $this->assertTrue($res['ok']);
        $this->assertSame('maria@example.com', $this->sent[0]['to']);
        $this->assertSame('maria@example.com', $this->pdo->query('SELECT customer_email FROM orders WHERE id = 7')->fetchColumn());
    }
}
