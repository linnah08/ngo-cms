<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/Support/TestServer.php';

/**
 * /proekti/ and /en/projects/ list projects as cards linking to a page per
 * project, like the news pages; each project page answers on its own address.
 */
#[Group('http')]
final class ProjectsHttpTest extends TestCase
{
    private static string $base = '';
    private static string $file = '';
    private static ?string $backup = null;

    public static function setUpBeforeClass(): void
    {
        self::$base = TestServer::start();
        if (self::$base === '') {
            self::markTestSkipped('Could not start a local test server — skipping.');
        }
        self::$file = CONTENT_PATH . '/pages.json';
        self::$backup = is_file(self::$file) ? (string) file_get_contents(self::$file) : null;
        $pages = self::$backup !== null ? (json_decode(self::$backup, true) ?: []) : [];
        $pages['projects'] = [
            ['title' => 'Уютен двор', 'title_en' => 'A cosy courtyard', 'order' => 0,
             'text' => '<p>Двор за децата <strong>във Варна</strong>.</p>', 'text_en' => '<p>A yard for the children in Varna.</p>',
             'images' => ['/assets/images/projects/yard1.webp']],
            ['title' => 'Ден в аквапарк', 'title_en' => '', 'order' => 1, 'slug' => 'akvapark', 'slug_en' => 'water-park',
             'text' => '<p>Ден на вода.</p>', 'excerpt' => 'Свое кратко описание', 'images' => []],
        ];
        file_put_contents(self::$file, json_encode($pages, JSON_UNESCAPED_UNICODE));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== '') {
            self::$backup !== null ? file_put_contents(self::$file, self::$backup) : @unlink(self::$file);
        }
        TestServer::stop();
    }

    /** @return array{0:int,1:string,2:string} status, Location, body */
    private function get(string $path): array
    {
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10]);
        $raw  = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hlen), $m);
        return [$code, $m[1] ?? '', substr($raw, $hlen)];
    }

    public function testBgListShowsCardsLinkingToEachProjectInAdminOrder(): void
    {
        [$code, , $html] = $this->get('/proekti/');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('class="article-grid"', $html);
        $this->assertSame(2, substr_count($html, 'class="card"'));
        $this->assertStringContainsString('href="/proekti/uyuten-dvor/"', $html);
        $this->assertStringContainsString('href="/proekti/akvapark/"', $html);
        $this->assertLessThan(strpos($html, '/proekti/akvapark/'), strpos($html, '/proekti/uyuten-dvor/'));
        $this->assertStringContainsString('Двор за децата във Варна.', $html, 'summary from the text, tags stripped');
        $this->assertStringContainsString('Свое кратко описание', $html);
        $this->assertStringNotContainsString('<strong>във Варна</strong>', $html, 'full text is not on the list');
    }

    public function testEnListLinksToEnglishAddresses(): void
    {
        [$code, , $html] = $this->get('/en/projects/');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('href="/en/projects/a-cosy-courtyard/"', $html);
        $this->assertStringContainsString('href="/en/projects/water-park/"', $html);
        $this->assertStringContainsString('A cosy courtyard', $html);
    }

    public function testBgProjectPageShowsTheWholeProject(): void
    {
        [$code, , $html] = $this->get('/proekti/uyuten-dvor/');
        $this->assertSame(200, $code);
        $this->assertMatchesRegularExpression('/<h1[^>]*>Уютен двор<\/h1>/', $html);
        $this->assertStringContainsString('<strong>във Варна</strong>', $html);
        $this->assertStringContainsString('href="/proekti/"', $html, 'back link');
        $this->assertStringContainsString('hreflang="en" href="' . rtrim(SITE_URL, '/') . '/en/projects/a-cosy-courtyard/"', $html);
    }

    public function testEnProjectPageFallsBackToBgTextWhenUntranslated(): void
    {
        [$code, , $html] = $this->get('/en/projects/water-park/');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('Ден на вода.', $html);
        $this->assertStringContainsString('href="/en/projects/"', $html);
    }

    public function testTheOtherLanguagesAddressRedirectsToThisLanguagesOwn(): void
    {
        [$code, $loc] = $this->get('/en/projects/uyuten-dvor/');
        $this->assertSame(301, $code);
        $this->assertSame('/en/projects/a-cosy-courtyard/', $loc);

        [$code, $loc] = $this->get('/proekti/a-cosy-courtyard/');
        $this->assertSame(301, $code);
        $this->assertSame('/proekti/uyuten-dvor/', $loc);
    }

    public function testUnknownProjectIsNotFound(): void
    {
        [$code, , $html] = $this->get('/proekti/nyama-takav/');
        $this->assertSame(404, $code);
        $this->assertStringContainsString('href="/proekti/"', $html);
        $this->assertSame(404, $this->get('/en/projects/no-such-project/')[0]);
    }

    public function testSitemapListsProjectPages(): void
    {
        [, , $xml] = $this->get('/sitemap.php');
        $this->assertStringContainsString('/proekti/uyuten-dvor/</loc>', $xml);
        $this->assertStringContainsString('/en/projects/water-park/</loc>', $xml);
    }
}
