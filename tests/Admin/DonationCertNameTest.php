<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Correcting the donor's name on a donation certificate — also a signed one.
 * The name is fixed on the order (and the pledge), the certificate is issued
 * again with the same number and unsigned, and the change goes into the notes.
 */
final class DonationCertNameTest extends TestCase
{
    private PDO $pdo;
    private int $counterBefore = 0;
    private array $orders  = [];
    private array $pledges = [];
    private string $root;

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('DB not available.');
        $this->pdo  = get_pdo();
        $this->root = dirname(__DIR__, 2);
        $this->counterBefore = (int) $this->pdo->query("SELECT last_number FROM document_sequences WHERE type = 'donation_cert'")->fetchColumn();
        require_once $this->root . '/includes/donation_cert_name.php';
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        $this->pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'donation_cert'")->execute([$this->counterBefore]);
        foreach ($this->pledges as $num) {
            $p = $this->pdo->prepare('SELECT cert_path FROM campaign_pledges WHERE pledge_number = ?');
            $p->execute([$num]);
            if ($path = $p->fetchColumn()) @unlink($this->root . $path);
            $this->pdo->prepare('DELETE FROM campaign_pledges WHERE pledge_number = ?')->execute([$num]);
            $o = $this->pdo->prepare('SELECT id FROM orders WHERE order_number = ?');
            $o->execute([$num]);
            if ($id = $o->fetchColumn()) $this->orders[] = (int) $id;
        }
        foreach (array_unique($this->orders) as $id) {
            $f = $this->pdo->prepare('SELECT file_path FROM documents WHERE order_id = ?');
            $f->execute([$id]);
            foreach ($f->fetchAll(PDO::FETCH_COLUMN) as $path) @unlink($this->root . '/' . $path);
            $this->pdo->prepare('DELETE FROM documents WHERE order_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
    }

    private function donationOrder(array $invoice_data = ['donor_type' => 'individual']): int
    {
        $num = 'PHPUNIT-CNAME-' . strtoupper(bin2hex(random_bytes(3)));
        $this->pdo->prepare("INSERT INTO orders (order_number, type, status, customer_name, customer_email, items,
                               subtotal_eur, shipping_eur, total_eur, payment_method, payment_status, invoice_data)
                             VALUES (?, 'donation', 'confirmed', 'Иван Петорв', 'cname@example.test', ?, 20, 0, 20, 'card', 'paid', ?)")
            ->execute([$num, json_encode([['type' => 'donation', 'amount_eur' => 20, 'recipient' => 'foundation']]), json_encode($invoice_data, JSON_UNESCAPED_UNICODE)]);
        return $this->orders[] = (int) $this->pdo->lastInsertId();
    }

    private function signedCert(int $order_id, int $number): array
    {
        $this->pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'donation_cert'")->execute([$number - 1]);
        run_admin_page('admin/generate-document.php', ['order_id' => $order_id, 'doc_type' => 'donation_cert']);
        $this->pdo->prepare("UPDATE documents SET signed_at = NOW(), signed_by = (SELECT MIN(id) FROM admin_users), emailed_at = NOW() WHERE order_id = ? AND type = 'donation_cert'")
            ->execute([$order_id]);
        return $this->cert($order_id);
    }

    private function cert(int $order_id): array|false
    {
        $s = $this->pdo->prepare("SELECT * FROM documents WHERE order_id = ? AND type = 'donation_cert'");
        $s->execute([$order_id]);
        return $s->fetch();
    }

    private function order(int $id): array
    {
        $s = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch();
    }

    public function test_a_signed_certificate_gets_the_corrected_name_with_the_same_number(): void
    {
        $id     = $this->donationOrder();
        $before = $this->signedCert($id, 900500);

        $r = run_admin_page('admin/order-view.php', ['action' => 'correct_cert_name', 'cert_name' => '  Иван   Петров '],
            ['get' => ['id' => $id], 'user' => ['name' => 'Мария Тестова']]);

        $order = $this->order($id);
        $this->assertSame('Иван Петров', $order['customer_name'], 'the name is fixed on the order, tidied');
        $cert = $this->cert($id);
        $this->assertSame(900500, (int) $cert['number'], 'the certificate keeps its number');
        $this->assertNull($cert['signed_at'], 'the old signature no longer applies');
        $this->assertNull($cert['emailed_at']);
        $this->assertFileExists($this->root . '/' . $cert['file_path']);
        $this->assertStringContainsString('Мария Тестова поправи името в сертификата за дарение: „Иван Петорв“ → „Иван Петров“', (string) $order['notes']);
        $this->assertSame(302, $r['status'], 'back to the order page');
        $this->assertSame($before['id'], $cert['id']);
    }

    public function test_a_company_donor_has_the_company_name_corrected(): void
    {
        $id = $this->donationOrder(['donor_type' => 'company', 'company_name' => 'Фирма ЕОД', 'eik' => '123456789']);
        $this->signedCert($id, 900510);

        run_admin_page('admin/order-view.php', ['action' => 'correct_cert_name', 'cert_name' => 'Фирма ЕООД'], ['get' => ['id' => $id]]);

        $order = $this->order($id);
        $inv   = json_decode($order['invoice_data'], true);
        $this->assertSame('Фирма ЕООД', $inv['company_name']);
        $this->assertSame('123456789', $inv['eik'], 'the rest of the company data is kept');
        $this->assertSame('Иван Петорв', $order['customer_name'], 'the contact person is left alone');
        $this->assertNull($this->cert($id)['signed_at']);
    }

    public function test_an_empty_or_unchanged_name_changes_nothing(): void
    {
        $id = $this->donationOrder();
        $this->signedCert($id, 900520);
        $pdo = $this->pdo;

        $this->assertSame('Попълнете новото име.', donation_cert_correct_name($pdo, $id, "  \t ", 'x'));
        $this->assertSame('Новото име е същото като сегашното.', donation_cert_correct_name($pdo, $id, 'Иван Петорв', 'x'));
        $this->assertStringContainsString('твърде дълго', donation_cert_correct_name($pdo, $id, str_repeat('я', 151), 'x'));

        $this->assertNotNull($this->cert($id)['signed_at'], 'the signed certificate is untouched');
        $this->assertSame('Иван Петорв', $this->order($id)['customer_name']);
    }

    public function test_an_order_without_a_certificate_is_refused(): void
    {
        $id = $this->donationOrder();
        $this->assertSame('Няма сертификат, на който да се поправи името.', donation_cert_correct_name($this->pdo, $id, 'Друго Име', 'x'));
        $this->assertSame('Иван Петорв', $this->order($id)['customer_name']);
    }

    public function test_only_a_logged_in_admin_with_a_valid_token_can_correct_a_name(): void
    {
        $id = $this->donationOrder();
        $this->signedCert($id, 900530);

        run_admin_page('admin/order-view.php', ['action' => 'correct_cert_name', 'cert_name' => 'Нападател'], ['get' => ['id' => $id], 'role' => null]);
        run_admin_page('admin/order-view.php', ['action' => 'correct_cert_name', 'cert_name' => 'Нападател'], ['get' => ['id' => $id], 'csrf' => false]);

        $this->assertSame('Иван Петорв', $this->order($id)['customer_name']);
        $this->assertNotNull($this->cert($id)['signed_at']);
    }

    public function test_order_view_offers_the_form_with_the_current_name(): void
    {
        $id = $this->donationOrder();
        $this->signedCert($id, 900540);
        $page = run_admin_page('admin/order-view.php', [], ['method' => 'GET', 'get' => ['id' => $id]])['body'];
        $this->assertStringContainsString('value="correct_cert_name"', $page);
        $this->assertStringContainsString('<label for="cert-name-' . $id . '"', $page, 'the field has a real label');
        $this->assertStringContainsString('value="Иван Петорв"', $page);
        $this->assertStringContainsString('трябва да бъде подписан пак', $page, 'a signed certificate says it must be signed again');
    }

    public function test_a_pledge_supporter_name_is_corrected_from_the_pledge_page(): void
    {
        skip_unless_modules_on('campaign');
        $num = 'PHPUNIT-CNP-' . strtoupper(bin2hex(random_bytes(3)));
        $this->pledges[] = $num;
        $this->pdo->prepare("INSERT INTO campaign_pledges (pledge_number, name, email, amount_eur, payment_status)
                             VALUES (?, 'Петя Ивнова', 'cnp@example.test', 30, 'paid')")->execute([$num]);
        $pid = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare("UPDATE document_sequences SET last_number = ? WHERE type = 'donation_cert'")->execute([900549]);
        run_admin_page('admin/pledge-view.php', ['action' => 'regenerate_cert'], ['get' => ['id' => $pid]]);
        $o = $this->pdo->prepare("SELECT id FROM orders WHERE order_number = ?");
        $o->execute([$num]);
        $order_id = (int) $o->fetchColumn();
        $this->pdo->prepare("UPDATE documents SET signed_at = NOW() WHERE order_id = ? AND type = 'donation_cert'")->execute([$order_id]);

        $page = run_admin_page('admin/pledge-view.php', [], ['method' => 'GET', 'get' => ['id' => $pid]])['body'];
        $this->assertStringContainsString('value="correct_cert_name"', $page);

        run_admin_page('admin/pledge-view.php', ['action' => 'correct_cert_name', 'cert_name' => 'Петя Иванова'], ['get' => ['id' => $pid]]);

        $p = $this->pdo->prepare('SELECT name FROM campaign_pledges WHERE id = ?');
        $p->execute([$pid]);
        $this->assertSame('Петя Иванова', $p->fetchColumn(), 'the pledge has the corrected name');
        $this->assertSame('Петя Иванова', $this->order($order_id)['customer_name']);
        $cert = $this->cert($order_id);
        $this->assertSame(900550, (int) $cert['number']);
        $this->assertNull($cert['signed_at']);
    }

    public function test_names_are_tidied(): void
    {
        $this->assertSame('Ана Мария', donation_cert_clean_name(" Ана\n\x07 Мария  "));
    }
}
