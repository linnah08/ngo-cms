<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The release ZIP carries the site, not the tools we build it with: the Claude
 * rules (.claude/) and the Semgrep rules (.semgrep/, .semgrepignore) stay out
 * of both the zip and checksums.json.
 */
final class ReleaseDevFilesTest extends TestCase
{
    private const DEV_FILES = ['.claude/rules/admin.md', '.semgrep/ngo-cms.yml', '.semgrepignore'];

    public function test_the_built_zip_leaves_out_dev_tool_files(): void
    {
        if (trim((string) shell_exec('command -v zip')) === '') $this->markTestSkipped('zip is not installed');
        $root = dirname(__DIR__);
        $tree = sys_get_temp_dir() . '/om-devzip-' . bin2hex(random_bytes(4));
        mkdir($tree . '/.claude/rules', 0755, true);
        mkdir($tree . '/.semgrep', 0755, true);
        file_put_contents($tree . '/index.php', '<?php');
        file_put_contents($tree . '/.htaccess', '# site rules');
        foreach (self::DEV_FILES as $f) file_put_contents("$tree/$f", 'x');
        try {
            $zip = $tree . '/out.zip';
            exec('cd ' . escapeshellarg($tree) . ' && bash ' . escapeshellarg($root . '/tests/release-gate/build-zip.sh')
                . ' ' . escapeshellarg($zip) . ' 2>&1', $out, $rc);
            $this->assertSame(0, $rc, implode("\n", $out));
            $z = new ZipArchive();
            $this->assertTrue($z->open($zip) === true);
            $names = [];
            for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i);
            $z->close();
            $sums = json_decode((string) file_get_contents($tree . '/checksums.json'), true);
            $this->assertContains('index.php', $names);
            $this->assertContains('.htaccess', $names, 'the site\'s own dot files still ship');
            foreach (self::DEV_FILES as $f) {
                $this->assertNotContains($f, $names);
                $this->assertArrayNotHasKey($f, $sums);
            }
            foreach ($names as $n) {
                $this->assertDoesNotMatchRegularExpression('#^\.(claude|semgrep)/#', $n, "$n is a dev tool file");
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($tree));
        }
    }
}
