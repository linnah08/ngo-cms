<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Found by a person-style test run of a site with its own wording (2026-12-26). */
final class PublicWordingAndErrorsTest extends TestCase
{
    private static function src(string $f): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_the_delivery_price_never_sends_technical_errors_to_the_browser(): void
    {
        $src = self::src('api/calculate.php');
        $this->assertStringNotContainsString('debug_api_error', $src);
        $this->assertDoesNotMatchRegularExpression('/json_encode\([^;]*getMessage\(\)/', $src);
    }

    /** A site that says „ти“ rewords one text, and every greeting follows. */
    public function test_email_greetings_can_be_reworded(): void
    {
        foreach (['includes/newsletter.php', 'admin/newsletter-preview.php', 'includes/order_email_composer.php'] as $f) {
            $this->assertStringContainsString("t_or('email.greeting'", self::src($f), $f);
        }
    }
}
