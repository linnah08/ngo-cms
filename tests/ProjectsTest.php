<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/projects.php';

/** includes/projects.php: addresses, lookup and card summaries of projects. */
final class ProjectsTest extends TestCase
{
    public function testAddressesAreMadeFromTitlesInLatinAndAreUnique(): void
    {
        $list = projects_with_slugs([
            ['title' => 'Уютен двор', 'title_en' => 'A cosy courtyard'],
            ['title' => 'Уютен двор', 'title_en' => ''],
            ['title' => '', 'title_en' => ''],
        ]);
        $this->assertSame('uyuten-dvor', $list[0]['slug']);
        $this->assertSame('a-cosy-courtyard', $list[0]['slug_en']);
        $this->assertSame('uyuten-dvor-2', $list[1]['slug']);
        $this->assertSame('uyuten-dvor', $list[1]['slug_en'], 'no EN title: made from the BG one');
        $this->assertSame('proekt-3', $list[2]['slug']);
    }

    public function testStoredAddressesAreKeptAndClaimedFirst(): void
    {
        $list = projects_with_slugs([
            ['title' => 'Двор'],
            ['title' => 'Нов', 'slug' => 'dvor', 'slug_en' => 'yard'],
        ]);
        $this->assertSame('dvor-2', $list[0]['slug'], 'a made-up address never takes a stored one');
        $this->assertSame('dvor', $list[1]['slug']);
        $this->assertSame('yard', $list[1]['slug_en']);
    }

    public function testProjectsAreSortedByTheirAdminOrder(): void
    {
        $list = projects_sorted([['title' => 'B', 'order' => 2], ['title' => 'A', 'order' => 0], 'junk']);
        $this->assertSame(['A', 'B'], array_column($list, 'title'));
    }

    public function testFindLooksUpEitherLanguagesAddressOwnLanguageFirst(): void
    {
        $list = [
            ['title' => 'X', 'slug' => 'dvor', 'slug_en' => 'yard'],
            ['title' => 'Y', 'slug' => 'yard', 'slug_en' => 'other'],
        ];
        $this->assertSame('X', project_find($list, 'dvor', 'bg')['title']);
        $this->assertSame('Y', project_find($list, 'yard', 'bg')['title'], 'BG address wins on the BG page');
        $this->assertSame('X', project_find($list, 'yard', 'en')['title']);
        $this->assertSame('X', project_find($list, 'dvor', 'en')['title'], 'the BG address finds it on the EN page');
        $this->assertNull(project_find($list, 'nyama', 'bg'));
        $this->assertNull(project_find($list, '../', 'bg'));
    }

    public function testPathsAndTitleFallback(): void
    {
        $p = ['title' => 'Двор', 'title_en' => '', 'slug' => 'dvor', 'slug_en' => 'yard'];
        $this->assertSame('/proekti/dvor/', project_path($p, 'bg'));
        $this->assertSame('/en/projects/yard/', project_path($p, 'en'));
        $this->assertSame('Двор', project_title($p, 'en'));
    }

    public function testExcerptIsTheOwnSummaryElseTheStartOfTheTextCutAtAWord(): void
    {
        $this->assertSame('Свое', project_excerpt(['excerpt' => ' Свое ', 'text' => '<p>Текст</p>'], 'bg'));

        $long = '<p>' . str_repeat('дума ', 60) . '</p>';
        $ex = project_excerpt(['text' => $long], 'bg');
        $this->assertStringEndsWith('дума…', $ex);
        $this->assertLessThanOrEqual(PROJECT_EXCERPT_MAX + 1, mb_strlen($ex));

        $this->assertSame('Едно Две &', project_excerpt(['text' => '<p>Едно</p><p>Две&nbsp;&amp;</p>'], 'bg'),
            'paragraphs do not glue together; entities are decoded (h() escapes on output)');
    }

    public function testEnglishExcerptFallsBackSensibly(): void
    {
        $p = ['excerpt' => 'БГ резюме', 'text' => '<p>Текст</p>', 'text_en' => '<p>English text</p>'];
        $this->assertSame('English text', project_excerpt($p, 'en'), 'EN text exists: not the BG summary');
        $this->assertSame('EN own', project_excerpt($p + ['excerpt_en' => 'EN own'], 'en'));
        $this->assertSame('БГ резюме', project_excerpt(['excerpt' => 'БГ резюме', 'text' => '<p>Текст</p>'], 'en'),
            'no EN text: the page shows BG, so does the card');
    }

    public function testImagesKeepOnlySafeSitePaths(): void
    {
        $p = ['images' => ['/assets/images/projects/a.webp', 'https://evil.example/x.jpg', '/assets/images/../config.php', 5, 'javascript:alert(1)']];
        $this->assertSame(['/assets/images/projects/a.webp'], project_images($p));
        $post = project_as_post($p + ['title' => 'Т'], 'bg');
        $this->assertSame('/assets/images/projects/a.webp', $post['image']);
        $this->assertSame([['src' => '/assets/images/projects/a.webp', 'caption' => '']], $post['photos']);
    }

    public function testSavingKeepsTheAddressOfARenamedProject(): void
    {
        // Saved before addresses existed: the address made from the old title is kept.
        $stored = [['title' => 'Стар двор', 'order' => 0], ['title' => 'Друг', 'order' => 1]];
        $list = projects_save_entry($stored, 0, ['title' => 'Нов двор', 'title_en' => 'New yard']);
        $this->assertSame('Нов двор', $list[0]['title']);
        $this->assertSame('star-dvor', $list[0]['slug']);
        $this->assertSame('star-dvor', $list[0]['slug_en']);
        $this->assertSame('drug', $list[1]['slug'], 'every project has its address stored after a save');

        // Renamed again: still the same address.
        $list = projects_save_entry($list, 0, ['title' => 'Трети', 'slug' => 'hacked']);
        $this->assertSame('star-dvor', $list[0]['slug']);
    }

    public function testSavingANewProjectGivesItAnAddressAtTheEnd(): void
    {
        $list = projects_save_entry([['title' => 'Двор', 'slug' => 'dvor', 'slug_en' => 'dvor', 'order' => 0]], 'new',
            ['title' => 'Двор', 'title_en' => 'Yard', 'slug' => 'injected']);
        $this->assertCount(2, $list);
        $this->assertSame('dvor-2', $list[1]['slug']);
        $this->assertSame('yard', $list[1]['slug_en']);
        $this->assertSame(1, $list[1]['order']);
    }
}
