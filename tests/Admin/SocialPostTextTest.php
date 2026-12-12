<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('admin')]
final class SocialPostTextTest extends TestCase
{
    private const URL = 'https://x/novini/a/';

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/articles.php';
    }

    public function testArticleThatFitsIsTitleAndBodyWithoutLink(): void
    {
        $r = social_post_text('Заглавие', '<p>Едно.</p><p>Две.</p>', self::URL, 'fb');
        $this->assertSame("Заглавие\n\nЕдно.\n\nДве.", $r['text']);
        $this->assertFalse($r['cut']);
        $this->assertSame(social_text_length($r['text']), $r['length']);
    }

    public function testLinkedInUsesEnglishReadMoreWhenCut(): void
    {
        $r = social_post_text('Title', '<p>' . str_repeat('One more sentence here. ', 200) . '</p>', 'https://x/en/news/a/', 'linkedin');
        $this->assertTrue($r['cut']);
        $this->assertStringEndsWith("here. …\n\nRead more: https://x/en/news/a/", $r['text']);
        $this->assertSame(3000, $r['limit']);
        $short = social_post_text('Title', '<p>One.</p>', 'https://x/en/news/a/', 'linkedin');
        $this->assertStringNotContainsString('Read more', $short['text']);
    }

    public function testLongTextCutAtLastFullSentence(): void
    {
        $body = '';
        for ($i = 1; $i <= 300; $i++) $body .= "Изречение номер $i е тук. ";
        $r = social_post_text('Заглавие', '<p>' . $body . '</p>', self::URL, 'insta');
        $this->assertLessThanOrEqual(2200, $r['length']);
        $this->assertSame(social_text_length($r['text']), $r['length']);
        $this->assertTrue($r['cut']);
        $this->assertStringEndsWith("тук. …\n\nПрочетете повече: " . self::URL, $r['text']);
    }

    public function testNoSentenceEndCutsAtWord(): void
    {
        $body = trim(str_repeat('дума ', 600));
        $r = social_post_text('Заглавие', '<p>' . $body . '</p>', self::URL, 'insta');
        $this->assertTrue($r['cut']);
        $this->assertLessThanOrEqual(2200, $r['length']);
        $this->assertMatchesRegularExpression('/дума …\n\nПрочетете повече: /u', $r['text']);
        $this->assertDoesNotMatchRegularExpression('/дум …|дума[а-я]/u', $r['text']);
    }

    public function testCutDoesNotSplitAbbreviationMidWord(): void
    {
        $body = trim(str_repeat('Живеем на ул. Шипка и работим там. ', 80)) . ' ' . str_repeat('на ул. Шипка ', 100);
        for ($pad = 0; $pad < 12; $pad++) {
            $r = social_post_text('З' . str_repeat('я', $pad), '<p>' . $body . '</p>', self::URL, 'insta');
            $this->assertTrue($r['cut']);
            $this->assertDoesNotMatchRegularExpression('/ул\. …/u', $r['text']);
            $this->assertStringEndsWith("работим там. …\n\nПрочетете повече: " . self::URL, $r['text']);
        }
    }

    public function testBoldTextCountedAsTwoUnits(): void
    {
        $this->assertSame(2, social_text_length('𝗔'));
    }

    public function testLineBreakCountedAsTwo(): void
    {
        // Instagram counts a line break as two characters (it refused a 2192-char
        // caption with 37 line breaks as "over 2200").
        $this->assertSame(4, social_text_length("а\nб"));
    }

    public function testManyParagraphsStayUnderInstagramLimit(): void
    {
        // Short paragraphs: lots of line breaks, as in the refused 21 Nov 2026 post.
        $body = str_repeat('<p>' . str_repeat('дума ', 10) . 'край.</p>', 60);
        $r = social_post_text('Заглавие', $body, self::URL, 'insta');
        $this->assertTrue($r['cut']);
        $as_instagram_counts = mb_strlen($r['text']) + substr_count($r['text'], "\n");
        $this->assertLessThanOrEqual(2200, $as_instagram_counts);
        $this->assertSame($as_instagram_counts, $r['length']);
    }

    public function testLongListIsCutAfterTheLastWholeBullet(): void
    {
        // Bullets have no full stops: the cut falls after the last whole item,
        // not back before the list.
        $items = '';
        for ($i = 1; $i <= 80; $i++) $items .= '<li>точка номер ' . $i . ' от списъка с неща</li>';
        $r = social_post_text('Заглавие', '<p>Увод.</p><ul>' . $items . '</ul>', self::URL, 'insta');
        $this->assertTrue($r['cut']);
        $this->assertLessThanOrEqual(2200, $r['length']);
        $this->assertGreaterThan(2000, $r['length']);
        $this->assertMatchesRegularExpression("/• точка номер \\d+ от списъка с неща …\n\nПрочетете повече: /u", $r['text']);
    }

    public function testLongFacebookPostIsCutWithLink(): void
    {
        // Buffer refuses a Facebook post over 5000 characters ("Invalid post").
        $body = str_repeat('<p>Едно дълго изречение за статията, което се повтаря.</p>', 200);
        $r = social_post_text('Заглавие', $body, self::URL, 'fb');
        $this->assertTrue($r['cut']);
        $this->assertSame(5000, $r['limit']);
        $this->assertLessThanOrEqual(5000, $r['length']);
        $this->assertStringEndsWith("повтаря. …\n\nПрочетете повече: " . self::URL, $r['text']);
    }

    public function testShortFacebookPostIsNotCut(): void
    {
        $body = '<p>' . str_repeat('а', 4000) . '</p>';
        $r = social_post_text('Заглавие', $body, self::URL, 'fb');
        $this->assertFalse($r['cut']);
    }

    public function testEmptyArticleGivesEmptyText(): void
    {
        $r = social_post_text('', '', self::URL, 'fb');
        $this->assertSame('', $r['text']);
        $this->assertSame(0, $r['length']);
    }

    public function testHtmlToSocialTextKeepsParagraphsAndLists(): void
    {
        $this->assertSame("A\n\n• b", html_to_social_text('<p>A</p><ul><li>b</li></ul>'));
    }

    public function testPublicUrls(): void
    {
        $this->assertStringEndsWith('/novini/x/', article_public_url('x', 'bg'));
        $this->assertStringEndsWith('/en/news/y/', article_public_url('y', 'en'));
    }

    public function testCyrillicAddressStaysReadable(): void
    {
        $this->assertSame(SITE_URL . '/novini/новина-1/', article_public_url('новина-1', 'bg'));
        $this->assertStringNotContainsString('%', article_public_url('новина', 'bg'));
        $this->assertSame(SITE_URL . '/en/news/news-1/', article_public_url('news-1', 'en'));
    }

    /** A body whose longest fitting start ends exactly at $end, followed by $after. */
    private function cutAt(string $end, string $after): array
    {
        $tail   = " …\n\nПрочетете повече: " . self::URL;
        $budget = 2200 - social_text_length($tail);
        $head   = "Заглавие\n\nПърво изречение. ";
        $filler = 'Д' . str_repeat('д', $budget - social_text_length($head) - mb_strlen(' ' . $end) - 1);
        $r = social_post_text('Заглавие', '<p>Първо изречение. ' . $filler . ' ' . $end . $after . str_repeat(' още', 100) . '</p>', self::URL, 'insta');
        $this->assertTrue($r['cut']);
        return $r;
    }

    public function testStopAtTheEndOfWhatFitsIsNoSentenceEndInsideAWord(): void
    {
        // "www." and "3." cut off from what follows them are not the end of a sentence.
        $r = $this->cutAt('www.', 'example.org и още текст.');
        $this->assertStringEndsWith("Първо изречение. …\n\nПрочетете повече: " . self::URL, $r['text']);
        $r = $this->cutAt('т. 3.', '5 от закона и още текст.');
        $this->assertStringEndsWith("Първо изречение. …\n\nПрочетете повече: " . self::URL, $r['text']);
    }

    public function testStopAtTheEndOfWhatFitsFollowedByASpaceEndsTheSentence(): void
    {
        $r = $this->cutAt('Край.', ' Още текст след края.');
        $this->assertStringEndsWith("Край. …\n\nПрочетете повече: " . self::URL, $r['text']);
    }

    public function testScheduleTextFromSavedArticle(): void
    {
        $bg = ['title' => 'Заглавие', 'content' => '<p>Едно.</p>', 'slug' => 'a'];
        $this->assertSame(
            social_post_text('Заглавие', '<p>Едно.</p>', SITE_URL . '/novini/a/', 'fb')['text'],
            social_schedule_text($bg, [], 'fb')
        );
        $en = ['title' => 'Title', 'content' => '<p>' . str_repeat('One more sentence here. ', 200) . '</p>'];
        $this->assertStringEndsWith('Read more: ' . SITE_URL . '/en/news/a-en/',
            social_schedule_text($bg + ['slug_en' => 'a-en'], $en, 'linkedin'));
    }

    public function testLinkedInScheduleRefusesWithoutEnBody(): void
    {
        $bg = ['title' => 'Заглавие', 'content' => '<p>Едно.</p>', 'slug' => 'a'];
        $this->assertSame('', social_schedule_text($bg, [], 'linkedin'));
        $this->assertSame('', social_schedule_text([], [], 'fb'));
        // An English title alone is no post — the same rule as the panel.
        $this->assertSame('', social_schedule_text($bg, ['title' => 'Title', 'content' => ''], 'linkedin'));
        $this->assertSame('', social_schedule_text($bg, ['title' => 'Title', 'content' => '<p>&nbsp;</p>'], 'linkedin'));
    }

    public function testTitleWithoutBodyIsNoPost(): void
    {
        foreach (['fb', 'insta'] as $ch) {
            $this->assertSame('', social_schedule_text(['title' => 'Заглавие', 'content' => '', 'slug' => 'a'], [], $ch), $ch);
            $this->assertSame('', social_schedule_text(['title' => 'Заглавие', 'content' => '<p><br></p>', 'slug' => 'a'], [], $ch), $ch);
        }
    }
}
