<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The dashboard calendar shows every post in Buffer, not only those made from the site.
 * Posts the site made are already on the calendar (from the articles), so Buffer's copy
 * of them is skipped by its id.
 */
final class BufferCalendarTest extends TestCase
{
    private DateTimeZone $tz;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/buffer.php';
    }

    protected function setUp(): void
    {
        $this->tz = new DateTimeZone('Europe/Sofia');
    }

    private function node(array $over = []): array
    {
        return $over + [
            'id' => 'p1', 'dueAt' => '2026-12-15T09:00:00.000Z', 'sentAt' => null, 'status' => 'scheduled',
            'channelService' => 'facebook', 'text' => 'Здравейте', 'externalLink' => null,
            'channel' => ['name' => 'Odd Minds'], 'metadata' => null,
        ];
    }

    public function testQueryAsksForScheduledAndSentPostsInTheWindow(): void
    {
        $q = buffer_posts_query('org1', '2026-12-07T22:00:00Z', '2027-01-04T22:00:00Z', null);
        $this->assertStringContainsString('organizationId: "org1"', $q);
        $this->assertStringContainsString('status: [scheduled, sending, sent]', $q);
        $this->assertStringContainsString('dueAt: { start: "2026-12-07T22:00:00Z", end: "2027-01-04T22:00:00Z" }', $q);
        $this->assertStringNotContainsString('after:', $q);
        $this->assertStringContainsString('pageInfo { hasNextPage endCursor }', $q);

        $this->assertStringContainsString('after: "abc"', buffer_posts_query('org1', 'a', 'b', 'abc'));
    }

    public function testPostBecomesEntryInSofiaTime(): void
    {
        $e = buffer_calendar_entries([$this->node()], [], $this->tz);
        $this->assertCount(1, $e);
        $this->assertSame('2026-12-15', $e[0]['date']);
        $this->assertSame('11:00', $e[0]['time']);
        $this->assertSame('fb', $e[0]['ch']);
        $this->assertSame('Odd Minds', $e[0]['channel']);
        $this->assertSame('Здравейте', $e[0]['text']);
        $this->assertFalse($e[0]['sent']);
    }

    public function testPostsTheSiteMadeAreSkipped(): void
    {
        $e = buffer_calendar_entries([$this->node(['id' => 'mine']), $this->node(['id' => 'theirs'])], ['mine'], $this->tz);
        $this->assertSame(['theirs'], array_column($e, 'id'));
    }

    public function testEveryServiceGetsAChannelKey(): void
    {
        $nodes = [
            $this->node(['id' => 'a', 'channelService' => 'instagram', 'metadata' => ['type' => 'post']]),
            $this->node(['id' => 'b', 'channelService' => 'instagram', 'metadata' => ['type' => 'story']]),
            $this->node(['id' => 'c', 'channelService' => 'linkedin']),
            $this->node(['id' => 'd', 'channelService' => 'threads']),
        ];
        $this->assertSame(['ig', 'igs', 'li', 'threads'], array_column(buffer_calendar_entries($nodes, [], $this->tz), 'ch'));
    }

    public function testSentPostUsesSentTimeAndLink(): void
    {
        $e = buffer_calendar_entries([$this->node([
            'status' => 'sent', 'sentAt' => '2026-12-15T09:03:00.000Z', 'externalLink' => 'https://facebook.com/x',
        ])], [], $this->tz);
        $this->assertSame('11:03', $e[0]['time']);
        $this->assertTrue($e[0]['sent']);
        $this->assertSame('https://facebook.com/x', $e[0]['link']);
    }

    public function testOnlyWebLinksAreKept(): void
    {
        $e = buffer_calendar_entries([$this->node(['externalLink' => 'javascript:alert(1)'])], [], $this->tz);
        $this->assertSame('', $e[0]['link']);
    }

    public function testPostWithoutTimeOrWithBadTimeIsSkipped(): void
    {
        $e = buffer_calendar_entries([$this->node(['dueAt' => null]), $this->node(['id' => 'x', 'dueAt' => 'nonsense'])], [], $this->tz);
        $this->assertSame([], $e);
    }

    public function testLongTextIsShortened(): void
    {
        $e = buffer_calendar_entries([$this->node(['text' => str_repeat('я', 300)])], [], $this->tz);
        $this->assertLessThanOrEqual(141, mb_strlen($e[0]['text']));
        $this->assertStringEndsWith('…', $e[0]['text']);
    }

    public function testSiteBufferIdsAreCollectedFromEveryChannelField(): void
    {
        $ids = buffer_article_post_ids([
            ['fb_buffer_post_id' => 'f', 'insta_buffer_post_id' => 'i', 'insta_story_buffer_post_id' => 's', 'buffer_post_id' => 'l'],
            ['fb_buffer_post_id' => '', 'title' => 'x'],
        ]);
        sort($ids);
        $this->assertSame(['f', 'i', 'l', 's'], $ids);
    }

    public function testFetchFollowsPagesUntilTheEnd(): void
    {
        $calls = 0;
        $transport = function (string $q) use (&$calls): ?array {
            $calls++;
            $last = str_contains($q, 'after: "c1"');
            return ['data' => ['posts' => [
                'edges'    => [['node' => $this->node(['id' => $last ? 'p2' : 'p1'])]],
                'pageInfo' => ['hasNextPage' => !$last, 'endCursor' => 'c1'],
            ]]];
        };
        $r = buffer_fetch_posts('org', 'a', 'b', $transport);
        $this->assertTrue($r['ok']);
        $this->assertSame(['p1', 'p2'], array_column($r['nodes'], 'id'));
        $this->assertSame(2, $calls);
    }

    public function testFetchReportsBufferErrorsSentWithHttp200(): void
    {
        $r = buffer_fetch_posts('org', 'a', 'b', fn() => ['errors' => [['message' => 'Not authorized']]]);
        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['nodes']);

        $r = buffer_fetch_posts('org', 'a', 'b', fn() => null);
        $this->assertFalse($r['ok']);
    }

    public function testFetchStopsAtThePageLimit(): void
    {
        $calls = 0;
        $transport = function () use (&$calls): array {
            $calls++;
            return ['data' => ['posts' => ['edges' => [], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'c' . $calls]]]];
        };
        $this->assertTrue(buffer_fetch_posts('org', 'a', 'b', $transport)['ok']);
        $this->assertSame(BUFFER_CALENDAR_MAX_PAGES, $calls);
    }

    public function testCacheIsUsedForTenMinutes(): void
    {
        $file  = sys_get_temp_dir() . '/buffer-cal-test-' . bin2hex(random_bytes(4)) . '.json';
        $calls = 0;
        $fetch = function () use (&$calls): array { $calls++; return ['ok' => true, 'nodes' => [['id' => 'p' . $calls]]]; };

        $a = buffer_cached_posts($file, 'k1', 1000, $fetch);
        $b = buffer_cached_posts($file, 'k1', 1000 + 599, $fetch);
        $this->assertSame($a, $b);
        $this->assertSame(1, $calls);

        buffer_cached_posts($file, 'k1', 1000 + 601, $fetch);
        $this->assertSame(2, $calls);

        buffer_cached_posts($file, 'other-window', 1000 + 602, $fetch);
        $this->assertSame(3, $calls);
        @unlink($file);
    }

    public function testFailureIsRetriedSooner(): void
    {
        $file  = sys_get_temp_dir() . '/buffer-cal-test-' . bin2hex(random_bytes(4)) . '.json';
        $calls = 0;
        $fetch = function () use (&$calls): array { $calls++; return ['ok' => false, 'nodes' => []]; };
        buffer_cached_posts($file, 'k', 1000, $fetch);
        buffer_cached_posts($file, 'k', 1000 + 60, $fetch);
        $this->assertSame(1, $calls);
        buffer_cached_posts($file, 'k', 1000 + 121, $fetch);
        $this->assertSame(2, $calls);
        @unlink($file);
    }
}
