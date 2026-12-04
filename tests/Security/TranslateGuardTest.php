<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The "✦ Translate" button shows on every EN field, in editors that authors and shop managers
 * open too (articles, pages, menus, events, products), and "translate article" shows on the
 * article list authors use. Both endpoints were admin-only, so everyone else got a 403 and the
 * button told them to check their connection.
 */
#[Group('admin')]
final class TranslateGuardTest extends TestCase
{
    public static function allowed(): array
    {
        return [
            'author translates a field'          => ['admin/translate-ajax.php', 'author'],
            'shop manager translates a field'    => ['admin/translate-ajax.php', 'shop_admin'],
            'admin translates a field'           => ['admin/translate-ajax.php', 'admin'],
            'author translates an article'       => ['admin/translate-article-ajax.php', 'author'],
            'admin translates an article'        => ['admin/translate-article-ajax.php', 'admin'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_role_with_the_button_gets_past_the_check(string $rel, string $role): void
    {
        $r = run_admin_page($rel, [], ['role' => $role, 'method' => 'POST']);
        $this->assertNotSame(403, $r['status']);
        $this->assertStringNotContainsString('Access denied', $r['body']);
    }

    public function test_shop_manager_cannot_translate_a_whole_article(): void
    {
        $r = run_admin_page('admin/translate-article-ajax.php', [], ['role' => 'shop_admin', 'method' => 'POST']);
        $this->assertSame(403, $r['status']);
    }

    public function test_signed_out_visitor_cannot_translate(): void
    {
        $r = run_admin_page('admin/translate-ajax.php', ['text' => 'Здравей'], ['role' => null, 'method' => 'POST']);
        $this->assertStringNotContainsString('"ok"', $r['body'], 'stopped at the login check, before the endpoint answers');
    }
}
