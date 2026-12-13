<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/Support/TestServer.php';

/**
 * The BG/EN switch on an article page goes to the same article in the other
 * language — also when its English address differs from the Bulgarian one
 * (slug_en). An article with the same address in both, or with no English
 * version, keeps the plain address mapping.
 */
#[Group('http')]
final class ArticleLangSwitchHttpTest extends TestCase
{
    private static string $base = '';
    private static string $tag  = '';
    /** @var string[] */
    private static array $files = [];

    public static function setUpBeforeClass(): void
    {
        self::$base = TestServer::start();
        if (self::$base === '') {
            self::markTestSkipped('Could not start a local test server — skipping.');
        }
        self::$tag = 'zzswitch' . bin2hex(random_bytes(3));
        $article = ['title' => 'T', 'date' => '2026-01-01', 'status' => 'published', 'content' => '<p>x</p>', 'excerpt' => '', 'image' => '', 'tags' => []];
        self::put('bg', self::$tag . '-umni', $article + ['slug_en' => self::$tag . '-smart']);
        self::put('en', self::$tag . '-smart', $article);
        self::put('bg', self::$tag . '-same', $article + ['slug_en' => self::$tag . '-same']);
        self::put('en', self::$tag . '-same', $article);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$files as $f) @unlink($f);
        TestServer::stop();
    }

    private static function put(string $lang, string $slug, array $data): void
    {
        $dir = ARTICLES_PATH . '/' . $lang;
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $file = $dir . '/' . $slug . '.json';
        file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE));
        self::$files[] = $file;
    }

    /** @return array{bg: string[], en: string[]} hrefs of the switcher's BG and EN links */
    private function switchHrefs(string $path): array
    {
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $html = (string) curl_exec($ch);
        $this->assertSame(200, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $path);
        curl_close($ch);
        preg_match_all('#<a href="([^"]*)"\s+class="lang-switcher__flag[^"]*"\s+lang="(bg|en)"#', $html, $m, PREG_SET_ORDER);
        $out = ['bg' => [], 'en' => []];
        foreach ($m as $row) $out[$row[2]][] = html_entity_decode($row[1]);
        $this->assertNotEmpty($out['bg'], "no language switcher on $path");
        return $out;
    }

    public function testBgArticleSwitchesToItsOwnEnglishAddress(): void
    {
        $hrefs = $this->switchHrefs('/novini/' . self::$tag . '-umni/');
        foreach ($hrefs['en'] as $href) $this->assertSame('/en/news/' . self::$tag . '-smart/', $href);
    }

    public function testEnArticleSwitchesToItsBulgarianAddress(): void
    {
        $hrefs = $this->switchHrefs('/en/news/' . self::$tag . '-smart/');
        foreach ($hrefs['bg'] as $href) $this->assertSame('/novini/' . self::$tag . '-umni/', $href);
    }

    public function testSameAddressInBothLanguagesStillWorks(): void
    {
        foreach ($this->switchHrefs('/novini/' . self::$tag . '-same/')['en'] as $href) {
            $this->assertSame('/en/news/' . self::$tag . '-same/', $href);
        }
        foreach ($this->switchHrefs('/en/news/' . self::$tag . '-same/')['bg'] as $href) {
            $this->assertSame('/novini/' . self::$tag . '-same/', $href);
        }
    }

    public function testHelperPrefersThePagesOwnAddressAndFallsBack(): void
    {
        require_once ROOT_PATH . '/includes/menus.php';
        $alts = ['bg' => '/novini/adhd-umni-no-razpilyani/', 'en' => '/en/news/adhd-smart-but-scattered/'];
        $this->assertSame('/en/news/adhd-smart-but-scattered/', lang_switch_href('/novini/adhd-umni-no-razpilyani/', 'en', $alts));
        $this->assertSame('/novini/adhd-umni-no-razpilyani/', lang_switch_href('/en/news/adhd-smart-but-scattered/', 'bg', $alts));
        // No English version: the address is mapped as before.
        $this->assertSame('/en/news/samo-bg/', lang_switch_href('/novini/samo-bg/', 'en', ['bg' => '/novini/samo-bg/']));
        $this->assertSame('/novini/dis-kakvo/', lang_switch_href('/en/news/dis-kakvo/', 'bg'));
        // Only a site path is taken.
        $this->assertSame('/en/news/x/', lang_switch_href('/novini/x/', 'en', ['en' => '//evil.example/']));
    }
}
