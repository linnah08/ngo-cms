<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The shared admin footer loads after every page's own <script>. A global it
 * sets (window.foo = …) silently replaces a page's own `function foo()` of the
 * same name. That is how "Избери от библиотека" on a project broke: the footer
 * kept an old _pickProjectImage looking for a .project-row that no longer
 * exists, so picking a photo did nothing and showed no error.
 */
final class FooterGlobalsNoClashTest extends TestCase
{
    public function testFooterDefinesNoGlobalAPageAlsoDefines(): void
    {
        $root   = dirname(__DIR__, 2);
        $footer = file_get_contents($root . '/admin/includes/admin-footer.php');
        preg_match_all('/window\.([A-Za-z_$][\w$]*)\s*=(?!=)/', $footer, $m);
        $globals = array_unique($m[1]);
        $this->assertNotEmpty($globals, 'expected the footer to set some globals (openMediaPicker, …)');

        $files = array_merge(
            glob($root . '/admin/*.php'),
            glob($root . '/admin/includes/*.php')
        );
        $clashes = [];
        foreach ($files as $file) {
            if (basename($file) === 'admin-footer.php') continue;
            $src = file_get_contents($file);
            foreach ($globals as $name) {
                if (preg_match('/function\s+' . preg_quote($name, '/') . '\s*\(/', $src)) {
                    $clashes[] = basename($file) . ': ' . $name;
                }
            }
        }
        $this->assertSame([], $clashes, 'the footer overrides these page functions');
    }

    public function testFooterStillProvidesTheMediaPicker(): void
    {
        $footer = file_get_contents(dirname(__DIR__, 2) . '/admin/includes/admin-footer.php');
        $this->assertStringContainsString('window.openMediaPicker', $footer);
    }
}
