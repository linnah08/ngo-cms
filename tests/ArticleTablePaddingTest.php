<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The global reset removes table cell padding; editor content must get it back. */
final class ArticleTablePaddingTest extends TestCase
{
    public function test_rich_text_table_cells_have_padding(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/assets/css/main.css');
        foreach (['.rich-text', '.article-content', '[data-cms-type="richtext"]'] as $scope) {
            $this->assertMatchesRegularExpression(
                '/' . preg_quote($scope . ' :is(th, td)', '/') . '(?:,[^{}]*)?\s*\{\s*padding:\s*0\.5rem 0\.75rem !important;/',
                $css,
                "$scope table cells need their own padding"
            );
        }
    }
}
