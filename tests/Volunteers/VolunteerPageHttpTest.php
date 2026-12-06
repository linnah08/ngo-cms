<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The volunteer's own page (/dobrovolci/?k=…, /en/volunteers/?k=…), run for
 * real in its own PHP process per request. Claude is never called: the key is
 * blanked for the test, so photos are left for manual entry.
 * IBANs are the standard published examples, names are made up.
 */
#[Group('volunteers')]
final class VolunteerPageHttpTest extends TestCase
{
    private const IBAN = 'GB82WEST12345698765432';

    private static ?PDO $pdo = null;
    private static array $volunteer_ids = [];
    private static array $tmp = [];
    private static ?string $key_before = null;

    public static function setUpBeforeClass(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_receipts.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_page.php';
        require_once __DIR__ . '/volunteers_test_helpers.php';
        if (!test_db_available()) return;
        self::$pdo = get_pdo();
        try {
            self::$pdo->query('SELECT 1 FROM volunteer_expenses LIMIT 1');
        } catch (PDOException) {
            self::$pdo = null;
            return;
        }
        self::$key_before = setting_get('claude_api_key');
        setting_set('claude_api_key', '');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$tmp as $f) @unlink($f);
        if (!self::$pdo) return;
        $ids = implode(',', array_map('intval', self::$volunteer_ids)) ?: '0';
        foreach (self::$pdo->query("SELECT e.photo_path FROM volunteer_expenses e JOIN volunteer_reports r ON r.id = e.report_id WHERE r.volunteer_id IN ($ids)")->fetchAll(PDO::FETCH_COLUMN) as $p) {
            @unlink(dirname(__DIR__, 2) . '/' . $p);
        }
        volunteers_test_cleanup(self::$pdo, self::$volunteer_ids);
        self::$pdo->exec("DELETE FROM rate_limits WHERE action = 'volunteer_submit'");
        setting_set('claude_api_key', (string) self::$key_before);
    }

    protected function setUp(): void
    {
        if (!self::$pdo) $this->markTestSkipped('Volunteers tables not available');
        skip_unless_modules_on('volunteers');
        self::$pdo->exec("DELETE FROM rate_limits WHERE action = 'volunteer_submit'");
    }

    /** @return array{id:int, token:string, case:int} */
    private function volunteer(string $case_name = 'Петър П.', ?string $iban = null): array
    {
        $v = volunteer_create(self::$pdo, 'Тест Доброволка', 'vp' . bin2hex(random_bytes(3)) . '@test.local', '0888');
        self::$volunteer_ids[] = $v['id'];
        if ($iban !== null) self::$pdo->prepare('UPDATE volunteers SET iban = ? WHERE id = ?')->execute([$iban, $v['id']]);
        // Its own limit, so the amounts shown don't depend on the site's „Лимит на човек“ setting.
        $v['case'] = volunteer_case_create(self::$pdo, $case_name, $v['id'], VOLUNTEER_DEFAULT_LIMIT);
        return $v;
    }

    private function jpeg(string $name = 'bon.jpg'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vp');
        imagejpeg(imagecreatetruecolor(2, 2), $tmp);
        self::$tmp[] = $tmp;
        return ['name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    private function pdf(string $name = 'bon.pdf'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vp');
        file_put_contents($tmp, "%PDF-1.4\n%âãÏÓ\n");
        self::$tmp[] = $tmp;
        return ['name' => $name, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    /**
     * One request to the page. $files: $_FILES-style entries sent as receipts[].
     * Returns [status, body, location].
     */
    private function visit(string $lang, array $get = [], array $post = [], array $files = [], bool $csrf = true, string $env = '', array $server = [], array $defines = []): array
    {
        $rel = $lang === 'en' ? 'en/volunteers/index.php' : 'dobrovolci/index.php';
        $multi = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $k) $multi[$k] = array_column($files, $k);
        $spec = ['root' => dirname(__DIR__, 2), 'rel' => $rel, 'uri' => '/' . dirname($rel) . '/', 'get' => $get,
                 'post' => $post, 'files' => $files ? ['receipts' => $multi] : [], 'csrf' => $csrf, 'server' => $server, 'defines' => $defines];
        $code = <<<'PHP'
$s = json_decode($argv[1], true);
$_SERVER['DOCUMENT_ROOT'] = $s['root']; $_SERVER['REQUEST_URI'] = $s['uri']; $_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = ($s['post'] || $s['files']) ? 'POST' : 'GET'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_GET = $s['get']; $_POST = $s['post']; $_FILES = $s['files'];
foreach ($s['server'] as $k => $v) $_SERVER[$k] = $v;
foreach ($s['defines'] as $k => $v) define($k, $v);
define('MAIL_DISABLED', true);
session_id('phpunit' . bin2hex(random_bytes(8)));
require $s['root'] . '/config.php';
start_session();
if ($s['csrf'] && $_SERVER['REQUEST_METHOD'] === 'POST') $_POST['csrf_token'] = csrf_token();
register_shutdown_function(function () {
    $loc = '';
    foreach (headers_list() as $h) if (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
    echo "\n@@RESULT@@" . json_encode(['status' => http_response_code() ?: 200, 'location' => $loc]);
});
include $s['root'] . '/' . $s['rel'];
PHP;
        $cmd = ($env !== '' ? $env . ' ' : '') . escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -r ' . escapeshellarg($code) . ' ' . escapeshellarg(json_encode($spec)) . ' 2>&1';
        $out = (string) shell_exec($cmd);
        $pos = strrpos($out, "\n@@RESULT@@");
        if ($pos === false) return [500, $out, ''];
        $meta = json_decode(substr($out, $pos + 11), true) ?: [];
        return [(int) $meta['status'], substr($out, 0, $pos), (string) $meta['location']];
    }

    private function reports(int $volunteer_id): array
    {
        return self::$pdo->query("SELECT * FROM volunteer_reports WHERE volunteer_id = $volunteer_id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function test_unknown_token_404_with_plain_message(): void
    {
        [$code, $body] = $this->visit('bg', ['k' => str_repeat('0', 64)]);
        $this->assertSame(404, $code);
        $this->assertStringContainsString('Линкът не е валиден. Помоли организацията за нов.', $body);
        [$code] = $this->visit('bg');
        $this->assertSame(404, $code);
    }

    public function test_revoked_token_404(): void
    {
        $v = $this->volunteer();
        volunteer_regenerate_token(self::$pdo, $v['id']);
        [$code, $body] = $this->visit('bg', ['k' => $v['token']]);
        $this->assertSame(404, $code);
        $this->assertStringNotContainsString('Петър П.', $body);
    }

    public function test_shows_only_own_cases_and_remaining(): void
    {
        $v = $this->volunteer('Мария К.');
        $this->volunteer('Чужд Ч.');
        [$code, $body] = $this->visit('bg', ['k' => $v['token']]);
        $this->assertSame(200, $code, $body);
        $this->assertStringContainsString('Мария К.', $body);
        $this->assertStringContainsString('остават €150.00', $body);
        $this->assertStringNotContainsString('Чужд Ч.', $body);
        $this->assertStringContainsString('name="iban"', $body, 'no IBAN yet → asked');
        $this->assertStringContainsString('не лични карти', $body);
    }

    public function test_foreign_case_id_rejected_nothing_saved(): void
    {
        $v = $this->volunteer();
        $other = $this->volunteer('Чужд Ч.');
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $other['case'], 'iban' => self::IBAN], [$this->jpeg()]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Избери младия човек', $body);
        $this->assertSame([], $this->reports($v['id']));
    }

    public function test_bad_file_rejects_whole_submission(): void
    {
        $v = $this->volunteer();
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case'], 'iban' => self::IBAN],
            [$this->jpeg(), $this->pdf('dogovor.pdf')]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('dogovor.pdf', $body);
        $this->assertSame([], $this->reports($v['id']));
    }

    public function test_no_photos_rejected(): void
    {
        $v = $this->volunteer(iban: self::IBAN);
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case']]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Добави поне една снимка', $body);
    }

    public function test_invalid_iban_rejected(): void
    {
        $v = $this->volunteer();
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case'], 'iban' => 'BG00 1234'], [$this->jpeg()]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('IBAN', $body);
        $this->assertSame([], $this->reports($v['id']));
    }

    public function test_missing_iban_asks_for_it_not_for_a_correction(): void
    {
        $v = $this->volunteer();
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case'], 'iban' => '  '], [$this->jpeg()]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Напиши своя IBAN', $body);
        $this->assertStringNotContainsString('изглежда има грешка', $body);
        $this->assertSame([], $this->reports($v['id']));

        [$code, $body] = $this->visit('en', ['k' => $v['token']], ['case_id' => (string) $v['case']], [$this->jpeg()]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Write your IBAN', $body);
    }

    public function test_required_fields_are_marked_and_get_persistent_errors(): void
    {
        $v = $this->volunteer();
        foreach (['bg' => 'задължително', 'en' => 'required'] as $lang => $word) {
            [$code, $body] = $this->visit($lang, ['k' => $v['token']]);
            $this->assertSame(200, $code, $body);
            // Each required field says so in its label, not by colour or a bare asterisk.
            $this->assertSame(3, substr_count($body, '(' . $word . ')'), "$lang: case, IBAN and photos marked");
            // The browser's own bubble vanishes in a second: each field has its own message slot.
            foreach (['vol-case', 'vol-iban', 'vol-photos'] as $id) {
                $this->assertMatchesRegularExpression('/id="' . $id . '-err"[^>]*data-msg="[^"]+"/', $body, "$lang: $id");
            }
        }
    }

    public function test_success_redirects_and_shows_report_number(): void
    {
        $v = $this->volunteer();
        [$code] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case'], 'iban' => 'gb82 west 1234 5698 7654 32'],
            [$this->jpeg(), $this->jpeg('bon2.jpg')]);
        $this->assertSame(302, $code);
        $reports = $this->reports($v['id']);
        $this->assertCount(1, $reports);
        $num = volunteer_report_number_label((int) $reports[0]['number']);

        $rows = self::$pdo->query('SELECT read_status FROM volunteer_expenses WHERE report_id = ' . (int) $reports[0]['id'])->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['manual', 'manual'], $rows, 'no Claude key → left for the admin');
        $this->assertSame(self::IBAN, self::$pdo->query('SELECT iban FROM volunteers WHERE id = ' . $v['id'])->fetchColumn());

        [, $body] = $this->visit('bg', ['k' => $v['token'], 'sent' => (string) $reports[0]['number']]);
        $this->assertStringContainsString('Получихме отчет № ' . $num, $body);
        $this->assertStringNotContainsString('name="iban"', $body, 'IBAN asked only once');
    }

    /** A real browser round trip on a php -S server (the CLI runner can't see headers). */
    public function test_redirect_after_submit_over_http(): void
    {
        $v = $this->volunteer(iban: self::IBAN);
        $sock = @stream_socket_server('tcp://127.0.0.1:0');
        if (!$sock) $this->markTestSkipped('No free port for a test server.');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__, 2)],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100_000);
            $url = "http://127.0.0.1:$port/dobrovolci/?k=" . $v['token'];

            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20]);
            $raw = (string) curl_exec($ch);
            $hs  = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            curl_close($ch);
            $html = substr($raw, $hs);
            // Send the session cookie back by hand: a site whose SITE_URL is https
            // (CI) marks it Secure, and curl would never return it over http.
            preg_match_all('/^Set-Cookie:\s*([^=;\s]+=[^;\r\n]*)/mi', substr($raw, 0, $hs), $c);
            $cookie = implode('; ', $c[1]);
            $this->assertMatchesRegularExpression('/name="csrf_token" value="([^"]+)"/', $html);
            preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m);

            $photo = $this->jpeg();
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => $cookie, CURLOPT_TIMEOUT => 20,
                CURLOPT_POSTFIELDS => ['csrf_token' => $m[1], 'case_id' => (string) $v['case'], 'receipts[0]' => new CURLFile($photo['tmp_name'], 'image/jpeg', 'bon.jpg')]]);
            $raw = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $this->assertSame(302, $code, $raw);
            $number = (int) $this->reports($v['id'])[0]['number'];
            $this->assertMatchesRegularExpression('~^Location: /dobrovolci/\?k=' . $v['token'] . '&sent=' . $number . '\r?$~mi', $raw);
        } finally {
            $st = proc_get_status($server);
            proc_terminate($server, 9);
            if (!empty($st['pid'])) @exec('kill -9 ' . (int) $st['pid'] . ' 2>/dev/null');
        }
    }

    public function test_too_large_upload_is_explained(): void
    {
        $v = $this->volunteer(iban: self::IBAN);
        // What PHP leaves when the body is over post_max_size: no fields, no files.
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], csrf: false, server: ['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => (string) (500 * 1024 * 1024)]);
        $this->assertSame(413, $code);
        $this->assertStringContainsString('твърде големи', $body);
        $this->assertStringNotContainsString('отворена твърде дълго', $body);
    }

    public function test_photo_over_the_server_limit_names_the_file(): void
    {
        $v = $this->volunteer(iban: self::IBAN);
        $big = ['name' => 'golyama.jpg', 'type' => 'image/jpeg', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0];
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case']], [$big]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('golyama.jpg', $body);
        $this->assertStringContainsString('голяма', $body);
    }

    public function test_same_form_sent_twice_makes_one_report(): void
    {
        $v = $this->volunteer(iban: self::IBAN);
        $post = ['case_id' => (string) $v['case'], 'form_key' => str_repeat('ab', 16)];
        [$first] = $this->visit('bg', ['k' => $v['token']], $post, [$this->jpeg()]);
        [$second] = $this->visit('bg', ['k' => $v['token']], $post, [$this->jpeg()]);
        $this->assertSame(302, $first);
        $this->assertSame(302, $second, 'the second tap lands on the same confirmation');
        $this->assertCount(1, $this->reports($v['id']));
    }

    public function test_form_carries_a_key_and_shrinks_photos(): void
    {
        $v = $this->volunteer();
        [, $body] = $this->visit('bg', ['k' => $v['token']]);
        $this->assertMatchesRegularExpression('/name="form_key" value="[0-9a-f]{32}"/', $body);
        $this->assertStringContainsString('data-shrink-photos', $body);
    }

    public function test_page_has_no_google_tags(): void
    {
        $v = $this->volunteer();
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], defines: ['GTM_ID' => 'GTM-TEST1', 'GA4_ID' => 'G-TEST1']);
        $this->assertSame(200, $code);
        $this->assertStringNotContainsString('googletagmanager', $body);
        $this->assertStringNotContainsString($v['token'], substr($body, 0, (int) strpos($body, '<main')) , 'the link is not in the head');
    }

    public function test_after_submit_lets_the_browser_go_before_reading(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/volunteer_page.php');
        $fn = substr($src, strpos($src, 'function volunteer_page_after_submit'));
        $this->assertLessThan(strpos($fn, 'fastcgi_finish_request'), strpos($fn, 'session_write_close'));
        $this->assertStringContainsString('litespeed_finish_request', $fn);
    }

    public function test_sent_number_of_someone_else_is_not_shown(): void
    {
        $v = $this->volunteer();
        [, $body] = $this->visit('bg', ['k' => $v['token'], 'sent' => '999999']);
        $this->assertStringNotContainsString('Получихме отчет', $body);
    }

    public function test_missing_csrf_rejected(): void
    {
        $v = $this->volunteer(iban: self::IBAN);
        [$code] = $this->visit('bg', ['k' => $v['token']], ['case_id' => (string) $v['case']], [$this->jpeg()], false);
        $this->assertSame(400, $code);
        $this->assertSame([], $this->reports($v['id']));
    }

    public function test_en_page_renders(): void
    {
        $v = $this->volunteer();
        [$code, $body] = $this->visit('en', ['k' => $v['token']]);
        $this->assertSame(200, $code, $body);
        $this->assertStringContainsString('Send', $body);
        $this->assertStringContainsString('€150.00 left', $body);
    }

    public function test_module_off_returns_404(): void
    {
        $v = $this->volunteer();
        [$code, $body] = $this->visit('bg', ['k' => $v['token']], env: 'NGO_TEST_MODULES_OFF=volunteers');
        $this->assertSame(404, $code);
        $this->assertStringNotContainsString('Петър П.', $body);
    }

    public function test_iban_check(): void
    {
        $this->assertSame(self::IBAN, volunteer_iban_normalize('gb82 west 1234 5698 7654 32'));
        $this->assertSame('DE89370400440532013000', volunteer_iban_normalize('DE89 3704 0044 0532 0130 00'));
        $this->assertNull(volunteer_iban_normalize('GB82WEST12345698765433'));
        $this->assertNull(volunteer_iban_normalize('BG00 1234'));
        $this->assertNull(volunteer_iban_normalize(''));
    }

    public function test_admin_email_names_number_and_link(): void
    {
        $mail = volunteer_report_admin_email(7, 'Тест Доброволка', 'Петър П.', 2, 55);
        $this->assertStringContainsString('№ 007', $mail['subject']);
        $this->assertStringContainsString('Тест Доброволка', $mail['body']);
        $this->assertStringContainsString('/admin/volunteer-expenses.php?report=55', $mail['body']);
    }
}
