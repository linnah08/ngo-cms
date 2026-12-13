<?php
/**
 * Editing a post that is already scheduled in Buffer. Buffer's API has `editPost`
 * (there is no `updatePost` — verified 03.10.2026). A post deleted in Buffer answers
 * NotFoundError; Buffer reports errors with HTTP 200, so the body decides.
 */

/**
 * The editPost mutation: new text, time and photos for a scheduled post.
 * $assets_gql is a ready `assets: [...],` fragment (or '' to clear the photos);
 * $metadata is the inner part of `metadata: { … }` (or '' to leave it out).
 */
function buffer_edit_post_query(string $id, string $text, string $due_at, string $assets_gql, string $metadata): string {
    $assets = $assets_gql !== '' ? rtrim($assets_gql, ', ') : 'assets: []';
    return 'mutation { editPost(input: {
    id: ' . json_encode($id) . ',
    text: ' . json_encode($text, JSON_UNESCAPED_UNICODE) . ',
    dueAt: ' . json_encode($due_at) . ',
    mode: customScheduled,
    schedulingType: automatic,
    ' . $assets . ($metadata !== '' ? ',
    metadata: { ' . $metadata . ' }' : '') . '
  }) {
    __typename
    ... on PostActionSuccess { post { id } }
    ... on MutationError { message }
  } }';
}

/**
 * What an editPost answer means: 'ok' (edited), 'gone' (the post was deleted in Buffer —
 * create a fresh one) or 'error' (anything else — do NOT create a second post).
 *
 * @return array{status: string, message: string}
 */
function buffer_edit_outcome(?array $resp): array {
    $edit = $resp['data']['editPost'] ?? null;
    if (isset($edit['post']['id'])) return ['status' => 'ok', 'message' => ''];
    if (($edit['__typename'] ?? '') === 'NotFoundError') return ['status' => 'gone', 'message' => (string) ($edit['message'] ?? '')];
    $msg = $edit['message'] ?? ($resp['errors'][0]['message'] ?? '');
    return ['status' => 'error', 'message' => $msg !== '' ? (string) $msg : 'Buffer не отговори.'];
}

/**
 * Connecting Buffer: the organisations a key can see. Buffer refuses `account.currentOrganization`
 * for API keys ("Not authorized to access this resource", verified 04.10.2026) — `organizations` works.
 */
function buffer_organizations_query(): string {
    return '{ account { organizations { id name } } }';
}

/**
 * Which organisation to connect: the first one with a LinkedIn, Facebook or Instagram
 * channel, else the first one (so the caller can list what it does have).
 * $channels_of(org id) returns that organisation's channels ({id, name, service}).
 *
 * @return array{org: array, channels: array}|null  null when the key sees no organisation
 */
function buffer_pick_organization(array $orgs, callable $channels_of): ?array {
    $first = null;
    foreach ($orgs as $org) {
        $channels = $channels_of((string) ($org['id'] ?? ''));
        $first ??= ['org' => $org, 'channels' => $channels];
        foreach ($channels as $ch) {
            if (in_array(strtolower($ch['service'] ?? ''), ['linkedin', 'facebook', 'instagram'], true)) {
                return ['org' => $org, 'channels' => $channels];
            }
        }
    }
    return $first;
}

// ── Dashboard calendar: every post in Buffer ────────────────────────────────────

/** Pages of 50 posts the calendar reads at most (4 weeks × all channels fits well inside). */
const BUFFER_CALENDAR_MAX_PAGES = 6;
/** How long the dashboard reuses Buffer's answer, and how soon it asks again after a failure. */
const BUFFER_CALENDAR_CACHE_TTL = 600;
const BUFFER_CALENDAR_RETRY_TTL = 120;

/**
 * One page of the organisation's scheduled, sending and sent posts due between $start and
 * $end (UTC, ISO 8601). Field names verified against Buffer's schema 13.12.2026.
 */
function buffer_posts_query(string $org_id, string $start, string $end, ?string $after): string {
    return 'query { posts(first: 50' . ($after !== null ? ', after: ' . json_encode($after) : '') . ', input: {
    organizationId: ' . json_encode($org_id) . ',
    filter: { status: [scheduled, sending, sent], dueAt: { start: ' . json_encode($start) . ', end: ' . json_encode($end) . ' } },
    sort: [{ field: dueAt, direction: asc }]
  }) {
    edges { node { id dueAt sentAt status channelService text externalLink channel { name } metadata { ... on InstagramPostMetadata { type } } } }
    pageInfo { hasNextPage endCursor }
  } }';
}

/**
 * Every post in the window, page by page. $transport(query) returns Buffer's decoded
 * answer or null. Buffer reports errors with HTTP 200, so the body decides.
 *
 * @return array{ok: bool, nodes: array}
 */
function buffer_fetch_posts(string $org_id, string $start, string $end, callable $transport): array {
    $nodes = [];
    $after = null;
    for ($page = 0; $page < BUFFER_CALENDAR_MAX_PAGES; $page++) {
        $resp  = $transport(buffer_posts_query($org_id, $start, $end, $after));
        $posts = $resp['data']['posts'] ?? null;
        if (!is_array($posts)) {
            $msg = $resp['errors'][0]['message'] ?? 'no answer';
            error_log('buffer calendar: ' . substr((string) $msg, 0, 200));
            return ['ok' => false, 'nodes' => []];
        }
        foreach ($posts['edges'] ?? [] as $edge) {
            if (is_array($edge['node'] ?? null)) $nodes[] = $edge['node'];
        }
        $after = $posts['pageInfo']['endCursor'] ?? null;
        if (empty($posts['pageInfo']['hasNextPage']) || !is_string($after)) break;
    }
    return ['ok' => true, 'nodes' => $nodes];
}

/**
 * $fetch()'s answer, kept in $file for 10 minutes (2 after a failure) so the dashboard
 * doesn't wait on Buffer at every load. $key names the calendar window: a new week asks again.
 */
function buffer_cached_posts(string $file, string $key, int $now, callable $fetch): array {
    $saved = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (is_array($saved) && ($saved['key'] ?? '') === $key && is_array($saved['result'] ?? null)) {
        $ttl = !empty($saved['result']['ok']) ? BUFFER_CALENDAR_CACHE_TTL : BUFFER_CALENDAR_RETRY_TTL;
        if ($now - (int) ($saved['at'] ?? 0) < $ttl) return $saved['result'];
    }
    $result = $fetch();
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @file_put_contents($file, json_encode(['key' => $key, 'at' => $now, 'result' => $result], JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $result;
}

/** The Buffer post ids the site stored on its articles (Facebook, Instagram, Story, LinkedIn). */
function buffer_article_post_ids(array $articles): array {
    $ids = [];
    foreach ($articles as $a) {
        foreach (['fb_buffer_post_id', 'insta_buffer_post_id', 'insta_story_buffer_post_id', 'buffer_post_id'] as $k) {
            if (is_string($a[$k] ?? null) && $a[$k] !== '') $ids[] = $a[$k];
        }
    }
    return array_values(array_unique($ids));
}

/**
 * Buffer's posts as calendar entries in $tz, without those in $skip_ids (made from the site,
 * which the calendar already shows from the article). 'ch' is fb, ig, igs or li like the
 * site's own entries, else Buffer's service name (threads, twitter, …).
 *
 * @return list<array{id:string,date:string,time:string,ch:string,channel:string,text:string,link:string,sent:bool}>
 */
function buffer_calendar_entries(array $nodes, array $skip_ids, DateTimeZone $tz): array {
    $skip = array_flip($skip_ids);
    $out  = [];
    foreach ($nodes as $n) {
        $id = (string) ($n['id'] ?? '');
        if ($id === '' || isset($skip[$id])) continue;
        $sent = ($n['status'] ?? '') === 'sent';
        $when = $sent && is_string($n['sentAt'] ?? null) && $n['sentAt'] !== '' ? $n['sentAt'] : ($n['dueAt'] ?? null);
        if (!is_string($when) || $when === '') continue;
        try {
            $dt = (new DateTimeImmutable($when))->setTimezone($tz);
        } catch (Exception $e) { continue; }

        $service = strtolower((string) ($n['channelService'] ?? ''));
        $ch = match ($service) {
            'facebook'  => 'fb',
            'instagram' => (($n['metadata']['type'] ?? '') === 'story') ? 'igs' : 'ig',
            'linkedin'  => 'li',
            default     => preg_replace('/[^a-z0-9]/', '', $service) ?: 'other',
        };
        $text = trim(preg_replace('/\s+/u', ' ', (string) ($n['text'] ?? '')));
        if (mb_strlen($text) > 140) $text = rtrim(mb_substr($text, 0, 140)) . '…';
        $link = (string) ($n['externalLink'] ?? '');
        if (!preg_match('~^https?://~i', $link)) $link = '';

        $out[] = [
            'id' => $id, 'date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i'), 'ch' => $ch,
            'channel' => (string) ($n['channel']['name'] ?? ''), 'text' => $text, 'link' => $link, 'sent' => $sent,
        ];
    }
    return $out;
}

/** Sends one GraphQL query to Buffer; the decoded answer, or null. Short timeout: the dashboard waits on it. */
function buffer_graphql(string $api_key, string $query, int $timeout = 6): ?array {
    $ch = curl_init('https://api.buffer.com');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $api_key],
        CURLOPT_POSTFIELDS     => json_encode(['query' => $query]),
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    $raw = curl_exec($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : null;
}
