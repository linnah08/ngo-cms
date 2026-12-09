<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The switch for the „нужен подпис“ email (Admin → Организация →
 * „Изпращай имейл, когато сертификат чака подпис“, CERT_SIGN_EMAIL).
 * On unless an admin unticks it. Constants cannot be undone, so the cases that
 * define them run in their own PHP process.
 */
#[Group('shop')]
#[Group('signature')]
final class CertSignEmailSwitchTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** Runs $code after the test bootstrap with the given constants defined first. */
    private function child(string $code, array $defines = []): string
    {
        $saved = self::root() . '/content/organisation.json';
        if (is_file($saved)) {
            $json = (array) json_decode((string) file_get_contents($saved), true);
            foreach (array_merge(['cert_sign_email'], array_map('strtolower', array_keys($defines))) as $k) {
                if (array_key_exists($k, $json)) $this->markTestSkipped('This site saves the setting in content/organisation.json.');
            }
        }
        $defs = '';
        foreach ($defines as $c => $v) $defs .= 'define(' . var_export($c, true) . ', ' . var_export($v, true) . ");\n";
        $boot = var_export(self::root() . '/tests/bootstrap.php', true);
        $file = tempnam(sys_get_temp_dir(), 'om_cert_sign_email_');
        file_put_contents($file, "<?php\n{$defs}require {$boot};\nrequire_once ROOT_PATH . '/includes/signer.php';\n" . $code);
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        @unlink($file);
        $this->assertSame(0, $rc, implode("\n", $out));
        return implode("\n", $out);
    }

    public function test_on_unless_switched_off(): void
    {
        require_once self::root() . '/includes/signer.php';
        $this->assertTrue(cert_sign_email_enabled(''), 'a site that never saved the setting keeps the email');
        $this->assertTrue(cert_sign_email_enabled('1'));
        $this->assertFalse(cert_sign_email_enabled('0'));
        $this->assertFalse(cert_sign_email_enabled(' 0 '));
    }

    public function test_switched_off_nobody_gets_the_email(): void
    {
        $this->assertSame('none', $this->child("echo cert_sign_notify_email() ?? 'none';", ['CERT_SIGN_EMAIL' => '0']));
    }

    #[Group('module-switches')]   // sets FEATURE_DONATIONS itself
    public function test_the_organisation_form_saves_an_explicit_on_or_off(): void
    {
        $out = $this->child("require_once ROOT_PATH . '/includes/organisation.php';"
            . "echo org_fields()['cert_sign_email'], '|',"
            . " org_validate(['cert_sign_email' => '1'], ['classic'])['values']['cert_sign_email'] ?? 'none', '|',"
            . " org_validate([], ['classic'])['values']['cert_sign_email'] ?? 'none', '|',"
            . " org_validate(['cert_sign_email' => ['x']], ['classic'])['values']['cert_sign_email'] ?? 'none';",
            ['FEATURE_DONATIONS' => true]);
        $this->assertSame('CERT_SIGN_EMAIL|1|0|0', $out);
    }

    #[Group('module-switches')]   // sets FEATURE_DONATIONS / FEATURE_CAMPAIGN itself
    public function test_hidden_in_the_form_when_no_module_issues_certificates(): void
    {
        $q = "require_once ROOT_PATH . '/includes/organisation.php';"
           . "echo in_array('cert_sign_email', org_hidden_fields(), true) ? 'hidden' : 'shown';";
        $this->assertSame('hidden', $this->child($q, ['FEATURE_DONATIONS' => false, 'FEATURE_CAMPAIGN' => false]));
        $this->assertSame('shown', $this->child($q, ['FEATURE_DONATIONS' => true]));
    }

    public function test_the_form_has_the_checkbox(): void
    {
        $src = (string) file_get_contents(self::root() . '/admin/organisation.php');
        $this->assertStringContainsString('name="cert_sign_email"', $src);
        $this->assertStringContainsString('aria-describedby="hint-cert_sign_email"', $src);
    }

    /** Every place that sends the email asks cert_sign_notify_email(), so the switch covers all of them. */
    public function test_every_sender_respects_the_switch(): void
    {
        $root = self::root();
        $skip = ['vendor', 'node_modules', 'tests', '.git', '.claude', 'content', 'documents', 'uploads'];
        $dirs = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $f, string $k, $it): bool => !($it->hasChildren()
                && dirname($f->getPathname()) === $root && in_array($f->getFilename(), $skip, true))
        );
        $senders = [];
        $bad = [];
        foreach (new RecursiveIteratorIterator($dirs) as $f) {
            if ($f->getExtension() !== 'php') continue;
            $src = (string) file_get_contents($f->getPathname());
            if (!str_contains($src, "render_email('cert-needs-signature'")) continue;
            $rel = ltrim(substr($f->getPathname(), strlen($root)), '/');
            $senders[] = $rel;
            if (!str_contains($src, 'cert_sign_notify_email()') || str_contains($src, 'signing_admin_email()')) $bad[] = $rel;
        }
        $this->assertNotEmpty($senders, 'found the senders of cert-needs-signature');
        $this->assertSame([], $bad, 'Send cert-needs-signature to cert_sign_notify_email(), not signing_admin_email().');
    }
}
