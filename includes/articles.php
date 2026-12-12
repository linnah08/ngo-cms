<?php
/**
 * Pure, testable helpers for admin/article-edit.php.
 *
 * The editor page used to inline all of this between request handling and HTML,
 * which made the fiddly parts (slug derivation, save-record assembly) impossible
 * to unit-test. These functions take plain arrays in and return plain arrays out:
 * no $_POST, no I/O, no globals. The page stays a thin controller that wires them
 * to request data and file storage.
 */

require_once __DIR__ . '/../config.php'; // slug(), ascii_slug()

/**
 * Convert HTML to plain text, turning <strong>/<b> into Unicode bold sans-serif.
 * Used to pre-fill the social textareas from article content.
 *
 * Paragraphs and headings are separated by one empty line, <br> becomes a line
 * break and list items become "• " lines — strip_tags() alone glued paragraphs
 * together and lost every empty line of the post's layout.
 */
function html_to_social_text(string $html): string {
    static $bold_map = null;
    if ($bold_map === null) {
        $bold_map = [];
        foreach (range('A', 'Z') as $c) $bold_map[$c] = mb_chr(0x1D5D4 + (ord($c) - ord('A')));
        foreach (range('a', 'z') as $c) $bold_map[$c] = mb_chr(0x1D5EE + (ord($c) - ord('a')));
        foreach (range('0', '9') as $c) $bold_map[$c] = mb_chr(0x1D7EC + (ord($c) - ord('0')));
    }
    $html = preg_replace_callback(
        '/<(?:strong|b)(?:\s[^>]*)?>(.+?)<\/(?:strong|b)>/is',
        function ($m) use ($bold_map) {
            // Decode entities before swapping in bold letters — otherwise
            // "&rsquo;" becomes bold "rsquo" and is never decoded. Re-escape
            // after, so "a &lt; b" survives the strip_tags() further down.
            $inner = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return htmlspecialchars(strtr($inner, $bold_map), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        },
        $html
    );
    // Newlines in the HTML source are only formatting; the tags carry the layout.
    $html = preg_replace('/\s*\n\s*/', ' ', $html);
    $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
    $html = preg_replace('/<li(?:\s[^>]*)?>/i', '• ', $html);
    $html = preg_replace('/<\/li>/i', "\n", $html);
    $html = preg_replace('/<\/(?:p|div|h[1-6]|blockquote|ul|ol|table|tr)>/i', "\n\n", $html);

    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{00A0}", ' ', $text);
    $text = preg_replace('/[ \t]*\n[ \t]*/', "\n", $text);
    $text = preg_replace('/\n{3,}/', "\n\n", $text);
    return trim($text);
}

/**
 * Public address of an article. $lang is 'bg' or 'en'. A Cyrillic slug stays readable
 * (Facebook and LinkedIn link it as it is); slug() has already removed every character
 * that could break an address.
 */
function article_public_url(string $slug, string $lang): string {
    return $lang === 'en'
        ? SITE_URL . '/en/news/' . $slug . '/'
        : SITE_URL . '/novini/' . $slug . '/';
}

/**
 * Length of a text the way the social platforms count it: UTF-16 code units, so a
 * bold letter from html_to_social_text() (outside the basic plane) counts as two.
 * A line break counts as two as well: Instagram counts it as "\r\n" (it refused a
 * 2192-unit caption with 37 line breaks as over 2200).
 */
function social_text_length(string $text): int {
    return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) + substr_count($text, "\n");
}

/** Character limit of a post. $platform is 'fb', 'insta' or 'linkedin'. */
function social_post_limit(string $platform): int {
    return match ($platform) {
        'insta'    => 2200,
        'linkedin' => 3000,
        default    => 5000,    // Facebook through Buffer: it refuses a longer post
    };
}

/**
 * The post for one platform: title, blank line, article text. Only a text over the
 * platform's limit gets the link: it is cut at the last full sentence that fits
 * (else at a whole word) and ends with " …", a blank line and "Прочетете повече: <url>"
 * — posting is never refused.
 * Facebook and Instagram take the Bulgarian wording, LinkedIn the English.
 *
 * @return array{text:string,length:int,limit:int,cut:bool}
 */
function social_post_text(string $title, string $html, string $url, string $platform): array {
    $limit = social_post_limit($platform);
    $lang  = $platform === 'linkedin' ? 'en' : 'bg';
    $title = trim($title);
    $body  = html_to_social_text($html);
    if ($title === '' && $body === '') {
        return ['text' => '', 'length' => 0, 'limit' => $limit, 'cut' => false];
    }
    $main = implode("\n\n", array_filter([$title, $body], static fn($p) => $p !== ''));
    if (social_text_length($main) <= $limit) {
        return ['text' => $main, 'length' => social_text_length($main), 'limit' => $limit, 'cut' => false];
    }

    $link = t_or('social.read_more', 'Прочетете повече', 'Read more', $lang) . ': ' . $url;

    $tail   = " …\n\n" . $link;
    $budget = max(0, $limit - social_text_length($tail));

    // The longest start of $main that fits the budget, counted as social_text_length() does.
    $chars = mb_str_split($main);
    $used = 0;
    $n = 0;
    foreach ($chars as $c) {
        $w = ($c === "\n" || mb_ord($c) > 0xFFFF) ? 2 : 1;
        if ($used + $w > $budget) break;
        $used += $w;
        $n++;
    }
    $prefix = implode('', array_slice($chars, 0, $n));
    $next   = $chars[$n] ?? '';

    // Abbreviations that end in a full stop without ending a sentence.
    static $abbr = ['ул', 'бул', 'гр', 'с', 'др', 'напр', 'вкл', 'т.е', 'т.н', 'стр', 'тел', 'г',
                    'мин', 'ч', 'бл', 'вх', 'ет', 'ап', 'пл', 'кв', 'ок', 'проф', 'д-р'];
    $cut_at = null;
    if (preg_match_all('/[.!?…]["»”]?(?=\s+[\p{Lu}\d"«„]|\s*$)/u', $prefix, $m, PREG_OFFSET_CAPTURE)) {
        foreach (array_reverse($m[0]) as [$hit, $off]) {
            // A stop at the very end of what fits ends a sentence only if the text
            // really goes on with a space (or ends there): not "www." or "3." cut off.
            if ($off + strlen($hit) === strlen($prefix) && !($next === '' || preg_match('/^\s$/u', $next))) continue;
            $before = substr($prefix, 0, $off);
            $token  = preg_match('/[\p{L}.\-]+$/u', $before, $t) ? mb_strtolower($t[0]) : '';
            if (mb_strlen($token) === 1 && preg_match('/^\p{L}$/u', $token)) continue;
            if (in_array($token, $abbr, true)) continue;
            $cut_at = $off + strlen($hit);
            break;
        }
    }
    // A list item rarely ends in a full stop, so the end of a whole bullet line counts
    // as a sentence end too — else a long list sends the cut back to before the list.
    if (preg_match_all('/^• [^\n]*\S(?=\n)/mu', $prefix, $m, PREG_OFFSET_CAPTURE)) {
        [$hit, $off] = end($m[0]);
        $cut_at = max($cut_at ?? 0, $off + strlen($hit));
    }
    if ($cut_at !== null) {
        $cut = substr($prefix, 0, $cut_at);
    } elseif ($next === '' || preg_match('/^\s$/u', $next)) {
        $cut = $prefix;   // the cut already falls between two words
    } elseif (preg_match('/^(.*)\s/su', $prefix, $w)) {
        $cut = $w[1];
    } else {
        $cut = $prefix;   // one endless word: hard cut
    }
    $text = rtrim($cut) . $tail;
    return ['text' => $text, 'length' => social_text_length($text), 'limit' => $limit, 'cut' => true];
}

/**
 * The post text for one channel, built from the SAVED article — never from the browser.
 * Facebook and Instagram use the Bulgarian article, LinkedIn the English one.
 * Returns '' when that language's article has no body text: a title alone is not posted.
 *
 * @param array  $bg      The saved Bulgarian article (title, content, slug, slug_en).
 * @param array  $en      The saved English article (title, content); [] when there is none.
 * @param string $channel 'fb', 'insta' or 'linkedin'.
 */
function social_schedule_text(array $bg, array $en, string $channel): string {
    $src = $channel === 'linkedin' ? $en : $bg;
    if (html_to_social_text((string) ($src['content'] ?? '')) === '') return '';
    if ($channel === 'linkedin') {
        $slug = (string) (($bg['slug_en'] ?? '') ?: ($bg['slug'] ?? ''));
        return social_post_text((string) ($en['title'] ?? ''), (string) ($en['content'] ?? ''),
            article_public_url($slug, 'en'), 'linkedin')['text'];
    }
    return social_post_text((string) ($bg['title'] ?? ''), (string) ($bg['content'] ?? ''),
        article_public_url((string) ($bg['slug'] ?? ''), 'bg'), $channel)['text'];
}

/**
 * Derive the BG and EN slugs from the submitted slug/title fields.
 *
 * BG keeps the source language by default (slug() allows Cyrillic; only path-unsafe
 * chars are stripped). With $latin (the „Адреси на статиите на латиница“ setting,
 * article_slugs_latin()) a new or changed BG address is transliterated to ASCII
 * instead — but an existing address submitted unchanged ($current_bg) is kept as
 * it is, so switching the setting on never moves an article by itself.
 * EN prefers an explicit override, then a slug of the EN title, then an
 * ASCII slug of the BG title, and finally falls back to the BG slug. Returns
 * ['bg' => string, 'en' => string].
 *
 * @param string $slug_in    Raw BG slug field (may be empty/dirty).
 * @param string $slug_en_in Raw EN slug field.
 * @param string $title      BG title (fallback source for BG slug).
 * @param string $title_en   EN title (fallback source for EN slug).
 * @param string $now_suffix Deterministic suffix for the empty-title fallback (testability).
 * @param bool   $latin      Transliterate a new/changed BG address to Latin letters.
 * @param string $current_bg The article's current BG address ('' for a new article).
 */
function article_compute_slugs(string $slug_in, string $slug_en_in, string $title, string $title_en, string $now_suffix = '', bool $latin = false, string $current_bg = ''): array {
    $clean = fn(string $s): string => str_replace(['..', "\0", '/'], '', trim($s));

    $kept = $latin && $current_bg !== '' && slug($clean($slug_in)) === $current_bg;
    $make = ($latin && !$kept) ? 'ascii_slug' : 'slug';
    $bg = $make($clean($slug_in))
        ?: $make($title)
        ?: 'article-' . ($now_suffix !== '' ? $now_suffix : date('YmdHis'));

    $slug_en_input = slug($clean($slug_en_in));
    $en = $slug_en_input !== ''
        ? $slug_en_input
        : (($title_en !== '') ? slug($title_en) : ascii_slug($title));
    if (!$en) $en = $bg;

    return ['bg' => $bg, 'en' => $en];
}

/**
 * Assemble the BG article record from cleaned fields, preserving the social /
 * scheduling metadata from the existing record.
 *
 * @param array $f        Cleaned fields: title, slug, slug_en, date, author,
 *                        status, excerpt, image, tags, content.
 * @param array $existing The currently-stored article (for metadata carry-over).
 */
function article_build_bg_data(array $f, array $existing = []): array {
    $carry = [
        'linkedin_text', 'linkedin_url', 'linkedin_posted_at', 'linkedin_scheduled_at',
        'linkedin_due_at', 'buffer_post_id', 'social_text', 'fb_text', 'insta_text',
        'fb_buffer_post_id', 'fb_scheduled_at', 'fb_due_at', 'insta_buffer_post_id',
        'insta_scheduled_at', 'insta_due_at',
        'insta_story_buffer_post_id',
        'insta_story_scheduled_at', 'insta_story_due_at',
    ];
    $data = [
        'title'   => $f['title'],
        'slug'    => $f['slug'],
        'slug_en' => $f['slug_en'],
        'date'    => $f['date'],
        'author'  => $f['author'],
        'status'  => $f['status'],
        'excerpt' => $f['excerpt'],
        'image'   => $f['image'],
        'photos'  => $f['photos'] ?? [],
        'tags'    => $f['tags'],
        'content' => $f['content'],
        'scheduled' => article_scheduled_flag($f),
    ];
    foreach ($carry as $k) {
        $data[$k] = $existing[$k] ?? '';
    }
    // Addresses the article had before — the news pages 301 them to the current one.
    $legacy = $f['slug_legacy'] ?? ($existing['slug_legacy'] ?? '');
    if ($legacy !== '' && $legacy !== []) $data['slug_legacy'] = $legacy;
    // The author's Instagram crops (admin/social-ajax.php save_crop), kept for the photos
    // the post still has — a removed or replaced photo simply loses its crop.
    $srcs  = array_merge(array_column($data['photos'], 'src'), [$data['image']]);
    $crops = [];
    foreach (['post', 'story'] as $kind) {
        $set = $existing['insta_crops'][$kind] ?? null;
        if (!is_array($set)) continue;
        foreach ($set as $src => $rect) {
            if (is_array($rect) && in_array((string) $src, $srcs, true)) $crops[$kind][(string) $src] = $rect;
        }
    }
    if ($crops) $data['insta_crops'] = $crops;
    // Whole photo or fill the frame (social-ajax.php save_fit), for photos still on the post.
    $fits = [];
    foreach ((array) ($existing['insta_fit']['post'] ?? []) as $src => $fit) {
        if (($fit === 'fill' || $fit === 'whole') && in_array((string) $src, $srcs, true)) $fits[(string) $src] = $fit;
    }
    if ($fits) $data['insta_fit'] = ['post' => $fits];
    // The Instagram post shape the author picked (social-ajax.php save_shape).
    if (is_string($existing['insta_shape'] ?? null) && $existing['insta_shape'] !== 'auto') {
        $data['insta_shape'] = $existing['insta_shape'];
    }
    return $data;
}

/**
 * Fallback excerpt when AI generation is unavailable or fails: strip HTML,
 * collapse whitespace, and truncate to a word boundary. Used by both
 * admin/article-edit.php (article_auto_excerpt) and the backfill script.
 */
function article_excerpt_from_content(string $html, int $max_len = 160): string {
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($text === '' || mb_strlen($text) <= $max_len) return $text;
    $cut = mb_substr($text, 0, $max_len);
    $cut = preg_replace('/\s+\S*$/u', '', $cut);
    return rtrim($cut, " \t\n\r\0\x0B.,;:") . '…';
}

/**
 * The article text as shown, without the empty lines editors often leave at its end
 * (<p>&nbsp;</p> from pressing Enter), which only pushed what follows further down.
 * What is saved is not changed.
 */
function article_trim_trailing_blank(string $html): string {
    return (string) preg_replace('#(?:\s*<p[^>]*>(?:\s|&nbsp;|&\#160;|\x{00A0}|<br\s*/?>)*</p>)+\s*$#u', '', $html);
}

/**
 * Assemble the EN article record. Date, author, image, status and tags are shared
 * with the BG record by the caller; only the EN title/excerpt/content differ.
 */
function article_build_en_data(array $f): array {
    return [
        'title'   => $f['title'],
        'slug'    => $f['slug'],
        'date'    => $f['date'],
        'author'  => $f['author'],
        'status'  => $f['status'],
        'excerpt' => $f['excerpt'],
        'image'   => $f['image'],
        'photos'  => $f['photos'] ?? [],
        'tags'    => $f['tags'],
        'content' => $f['content'],
        'scheduled' => article_scheduled_flag($f),
    ] + ((!empty($f['slug_legacy'])) ? ['slug_legacy' => $f['slug_legacy']] : []);
}

/**
 * "Publish now" on save (the Socials panel's Schedule button): the article goes live
 * straight away and is no longer waiting for a date. Without it, inputs pass through.
 *
 * @return array{0:string,1:bool} [status, scheduled]
 */
function article_apply_publish_now(string $status, bool $scheduled, bool $publish_now): array {
    return $publish_now ? ['published', false] : [$status, $scheduled];
}

/** The stored `scheduled` flag: only a draft can be scheduled. */
function article_scheduled_flag(array $f): bool {
    return ($f['status'] ?? '') === 'draft' && !empty($f['scheduled']);
}

/**
 * Whether a draft is set to publish itself on its date (admin/publish-scheduled.php).
 *
 * Articles saved with the „Публикувай автоматично на тази дата“ checkbox carry an
 * explicit `scheduled` flag. Older drafts don't: for those, the editor used to
 * fill the date with the day of saving, so only a date later than the file's
 * last save ($mtime) can have been chosen on purpose. Anything else is an
 * ordinary draft and is never published automatically.
 */
function article_is_scheduled(array $a, ?int $mtime = null): bool {
    if (($a['status'] ?? '') !== 'draft' || empty($a['date']) || !is_string($a['date'])) return false;
    if (array_key_exists('scheduled', $a)) return $a['scheduled'] === true;
    return $mtime !== null && $a['date'] > date('Y-m-d', $mtime);
}

/** A scheduled draft whose date has arrived. */
function article_due_for_publish(array $a, ?int $mtime, string $today): bool {
    return article_is_scheduled($a, $mtime) && $a['date'] <= $today;
}

/**
 * A social post links to the site post, so a draft goes live with it: published now
 * when the social post goes out today, else scheduled for the morning run of
 * admin/publish-scheduled.php (06:00, see includes/scheduled_jobs.php) before it.
 * The hour of slack keeps a post due at 06:30 from beating that run.
 * Returns the article plus 'now', the publish date, or null (already published).
 */
function article_go_live_with_social(array $a, int $social_ts, string $today): array {
    if (($a['status'] ?? '') !== 'draft') return ['article' => $a, 'when' => null];

    $need = date('Y-m-d', $social_ts - 7 * 3600);
    if ($need <= $today) {
        $a['status']    = 'published';
        $a['scheduled'] = false;
        if (($a['date'] ?? '') > $today) $a['date'] = $today;
        return ['article' => $a, 'when' => 'now'];
    }
    if (!article_is_scheduled($a) || ($a['date'] ?? '') > $need) {
        $a['date']      = $need;
        $a['scheduled'] = true;
    }
    return ['article' => $a, 'when' => $a['date']];
}

/**
 * Apply article_go_live_with_social() to the BG post and its EN twin (status and
 * date are shared) and return the message for the editor, or null when the post
 * was already live. $label names the network: "Facebook", "Instagram", "LinkedIn".
 */
function article_publish_with_social(string $slug, int $social_ts, string $label, string $dir = ARTICLES_PATH): ?string {
    $bg_file = $dir . '/bg/' . $slug . '.json';
    $bg = json_decode((string) @file_get_contents($bg_file), true);
    if (!is_array($bg)) return null;

    $r = article_go_live_with_social($bg, $social_ts, date('Y-m-d'));
    if ($r['when'] === null) return null;
    save_json($bg_file, $r['article']);

    $en_file = $dir . '/en/' . (($bg['slug_en'] ?? '') ?: $slug) . '.json';
    $en = is_file($en_file) ? json_decode((string) file_get_contents($en_file), true) : null;
    if (is_array($en)) {
        foreach (['status', 'scheduled', 'date'] as $k) $en[$k] = $r['article'][$k];
        save_json($en_file, $en);
    }

    return $r['when'] === 'now'
        ? "Статията също е публикувана на сайта, за да работи линкът в {$label}."
        : 'Статията на сайта ще се публикува автоматично на ' . date('d.m', strtotime($r['when']))
          . " сутринта, преди публикацията в {$label}.";
}

/**
 * Where the editor goes after a successful save: back to itself (by the article's
 * possibly new address), with ?_asclear so admin/js/autosave.js drops the draft
 * it kept under $autosave_key.
 */
function article_editor_url_after_save(string $slug, string $autosave_key): string {
    return '/admin/article-edit.php?slug=' . rawurlencode($slug) . '&_asclear=' . rawurlencode($autosave_key);
}

/**
 * The article's social posts for the dashboard calendar (Начало), as
 * [['date' => 'Y-m-d', 'time' => 'H:i', 'ch' => fb|ig|igs|li], ...] in $tz.
 *
 * - A scheduled post: *_scheduled_at, a Europe/Sofia datetime-local string.
 * - A post published "now": *_scheduled_at is 'now' and the real time is in
 *   *_due_at (UTC) — for LinkedIn as well as Facebook and Instagram.
 * - A LinkedIn post marked as published by hand: linkedin_posted_at, unless the
 *   "now" entry above already shows that same post.
 * Malformed dates are skipped.
 */
function article_social_calendar_entries(array $a, DateTimeZone $tz): array {
    $out = [];
    $add = static function (string $value, string $ch, ?DateTimeZone $source) use ($tz, &$out): void {
        try {
            $dt = $source ? new DateTimeImmutable($value, $source) : (new DateTimeImmutable($value))->setTimezone($tz);
            $out[] = ['date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i'), 'ch' => $ch];
        } catch (Exception $e) { /* skip malformed date */ }
    };
    $channels = [
        'fb'  => ['fb_scheduled_at', 'fb_due_at'],
        'ig'  => ['insta_scheduled_at', 'insta_due_at'],
        'igs' => ['insta_story_scheduled_at', 'insta_story_due_at'],
        'li'  => ['linkedin_scheduled_at', 'linkedin_due_at'],
    ];
    foreach ($channels as $ch => [$sched, $due]) {
        $value = is_string($a[$sched] ?? null) ? $a[$sched] : '';
        if ($value === '') continue;
        if ($value !== 'now') {
            $add($value, $ch, $tz);
        } elseif (is_string($a[$due] ?? null) && $a[$due] !== '') {
            $add($a[$due], $ch, null);
        }
    }
    $li_now = ($a['linkedin_scheduled_at'] ?? '') === 'now' && !empty($a['linkedin_due_at']);
    if (is_string($a['linkedin_posted_at'] ?? null) && $a['linkedin_posted_at'] !== '' && !$li_now) {
        $add($a['linkedin_posted_at'], 'li', $tz);
    }
    return $out;
}

// ── Old article addresses ───────────────────────────────────────────────────────

/**
 * Whether new Bulgarian article addresses are written in Latin letters
 * (/novini/pomosht-za-semeystva/ rather than /novini/помощ-за-семейства/, which
 * turns into %D0%BF%D0%BE… when pasted into a post or an email). Switched in
 * Админ → Организация; off by default, so existing sites keep Cyrillic addresses.
 */
function article_slugs_latin(): bool {
    if (!defined('ARTICLE_SLUGS_LATIN')) return false;
    $v = constant('ARTICLE_SLUGS_LATIN');
    return is_string($v) ? $v === '1' || strtolower($v) === 'true' : (bool) $v;
}

/**
 * The article's earlier addresses, as a list. `slug_legacy` is a single string in
 * older files (and in content migrated from oddminds) and a list once an article
 * has been renamed more than once.
 */
function article_retired_slugs(array $article): array {
    $raw  = $article['slug_legacy'] ?? '';
    $list = is_array($raw) ? $raw : [$raw];
    return array_values(array_unique(array_filter($list, static fn($s): bool => is_string($s) && $s !== '')));
}

/**
 * The `slug_legacy` value to store after an article moves from $old to $new: the
 * earlier addresses plus $old, without $new (renaming back to an old address makes
 * it current again). One address is stored as a string, several as a list; ''
 * means none.
 */
function article_retire_slug(array $existing, string $old, string $new): string|array {
    $list = article_retired_slugs($existing);
    if ($old !== '' && $old !== $new) $list[] = $old;
    $list = array_values(array_unique(array_filter($list, static fn(string $s): bool => $s !== $new)));
    if (!$list) return '';
    return count($list) === 1 ? $list[0] : $list;
}

/**
 * The current address of the article that used to live at $slug, or null. Used by
 * the BG and EN news pages to 301 an old link (an article renamed in the editor,
 * or a Cyrillic address replaced by a Latin one) instead of showing "not found".
 */
function article_legacy_slug_target(string $slug, string $lang = '', ?string $dir = null): ?string {
    if ($slug === '') return null;
    if (!$lang) $lang = get_lang();
    $dir ??= ARTICLES_PATH . '/' . $lang;
    if (!is_dir($dir)) return null;
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $current = basename($file, '.json');
        if ($current === $slug) continue;
        $data = load_json($file);
        if (is_array($data) && in_array($slug, article_retired_slugs($data), true)) return $current;
    }
    return null;
}

/**
 * The current English address of a Bulgarian article (its slug_en), or null when
 * it has no English version. Lets an English link that only knows the Bulgarian
 * address (current or old) land on the English article, not the Bulgarian one.
 */
function article_en_slug_of_bg(string $bgSlug): ?string {
    $bg = $bgSlug !== '' ? get_article($bgSlug, 'bg') : null;
    $en = is_array($bg) && is_string($bg['slug_en'] ?? null) ? trim($bg['slug_en']) : '';
    return $en !== '' && get_article($en, 'en') ? $en : null;
}

/** Most photos a post can have — Instagram's carousel limit, so nothing is dropped on the way there. */
const ARTICLE_PHOTOS_MAX = 10;

/**
 * Is $src a site image a post may use? Under /assets/images/, no "..", no scheme,
 * and present on disk ($exists is injectable for tests).
 */
function article_photo_path_ok(string $src, ?callable $exists = null): bool {
    if (!preg_match('#^/assets/images/[a-zA-Z0-9_\-][a-zA-Z0-9/_.\-]*$#', $src)) return false;
    if (str_contains($src, '..')) return false;
    // nosemgrep: tainted-filename — regex ^/assets/images/ and no-.. check run first
    $exists ??= static fn(string $p): bool => is_file($_SERVER['DOCUMENT_ROOT'] . $p);
    return $exists($src);
}

/**
 * The post's photos in display order: [['src' => ..., 'caption' => ...], ...].
 * A post saved before photos existed has only `image` — it reads as one photo.
 * Invalid or missing files are skipped; at most ARTICLE_PHOTOS_MAX are returned.
 */
function article_photos(array $article, ?callable $exists = null): array {
    $raw = $article['photos'] ?? null;
    if (!is_array($raw)) {
        $img = is_string($article['image'] ?? null) ? $article['image'] : '';
        $raw = $img !== '' ? [['src' => $img, 'caption' => '']] : [];
    }
    $out = [];
    foreach ($raw as $p) {
        if (!is_array($p) || !is_string($p['src'] ?? null)) continue;
        if (!article_photo_path_ok($p['src'], $exists)) continue;
        $out[] = ['src' => $p['src'], 'caption' => is_string($p['caption'] ?? null) ? $p['caption'] : ''];
        if (count($out) === ARTICLE_PHOTOS_MAX) break;
    }
    return $out;
}

/** Index in $photos of the post's main photo (its `image`), or 0 when it isn't there. */
function article_main_photo_index(array $article, array $photos): int {
    $main = $article['image'] ?? '';
    foreach ($photos as $i => $p) {
        if ($p['src'] === $main) return $i;
    }
    return 0;
}

/** Longest caption kept — enough for a sentence, short enough for a slide. */
const ARTICLE_PHOTO_CAPTION_MAX = 300;

/**
 * Rebuild a post's photos from the editor's grid. Paths are re-checked here — the
 * browser only ever sends paths, never trusted ones. A dropped path drops its captions
 * with it, so captions never slide onto the wrong photo. $keep lists the post's stored
 * photos: those survive a missing file, new ones must exist on disk.
 *
 * @return array{bg: array, en: array, image: string}
 */
function article_photos_from_post(array $post, ?callable $exists = null, array $keep = []): array {
    $src  = is_array($post['photo_src'] ?? null) ? array_values($post['photo_src']) : [];
    $capB = is_array($post['photo_caption_bg'] ?? null) ? array_values($post['photo_caption_bg']) : [];
    $capE = is_array($post['photo_caption_en'] ?? null) ? array_values($post['photo_caption_en']) : [];
    $main = filter_var($post['photo_main'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $clean = static fn($c): string => is_string($c) ? mb_substr(trim($c), 0, ARTICLE_PHOTO_CAPTION_MAX) : '';

    $bg = $en = [];
    $image = '';
    foreach ($src as $i => $s) {
        if (!is_string($s)) continue;
        // A photo already on the post stays even if its file is missing here (a restore,
        // a local checkout without uploads) — dropping it is the author's call, not ours.
        $kept = in_array($s, $keep, true) && article_photo_path_ok($s, static fn(): bool => true);
        if (!$kept && !article_photo_path_ok($s, $exists)) continue;
        if (count($bg) === ARTICLE_PHOTOS_MAX) break;
        $bg[] = ['src' => $s, 'caption' => $clean($capB[$i] ?? '')];
        $en[] = ['src' => $s, 'caption' => $clean($capE[$i] ?? '')];
        if ($main === $i) $image = $s;
    }
    if ($image === '' && $bg) $image = $bg[0]['src'];
    return ['bg' => $bg, 'en' => $en, 'image' => $image];
}

/** The EN copy of a photo list: same photos, captions run through $translate (BG kept on failure). */
function article_photos_translated(array $photos, callable $translate): array {
    $out = [];
    foreach ($photos as $p) {
        $cap = $p['caption'];
        if ($cap !== '') {
            $t = $translate($cap);
            if (is_string($t) && $t !== '') $cap = $t;
        }
        $out[] = ['src' => $p['src'], 'caption' => $cap];
    }
    return $out;
}

/**
 * $article with its main photo swapped for $new_src (the public page's "📷 Replace").
 * The replaced photo keeps its place and caption; '' removes it and promotes the next.
 */
function article_with_main_photo(array $article, string $new_src, ?callable $exists = null): array {
    $photos = article_photos($article, $exists);
    $i = article_main_photo_index($article, $photos);
    if ($new_src === '') {
        if ($photos) array_splice($photos, $i, 1);
    } elseif ($photos) {
        $photos[$i]['src'] = $new_src;
    } else {
        $photos = [['src' => $new_src, 'caption' => '']];
    }
    $article['photos'] = $photos;
    $article['image']  = $new_src !== '' ? $new_src : ($photos[0]['src'] ?? '');
    return $article;
}

/** The editor's list: every stored photo with a valid path, whether or not its file exists here. */
function article_photos_for_editor(array $article): array {
    return article_photos($article, static fn(): bool => true);
}

/**
 * Save the public page's inline edits (title, excerpt, content, image) into one post file.
 * An image goes through article_with_main_photo(), so "📷 Replace" swaps the main photo
 * inside `photos` too; an invalid image path is ignored. False when the file can't be
 * read or written.
 */
function article_inline_save(string $full, string $lang, array $fields, ?callable $exists = null): bool {
    if (!is_file($full)) return false;
    $article = load_json($full);
    foreach (['title', 'excerpt', 'content', 'image'] as $f) {
        if (!isset($fields[$f])) continue;
        $val = $fields[$f][$lang] ?? '';
        if (!is_string($val)) continue;
        if ($f === 'image') {
            $val = trim(strip_tags($val));
            if ($val === '' || article_photo_path_ok($val, $exists)) $article = article_with_main_photo($article, $val, $exists);
            continue;
        }
        $article[$f] = ($f === 'content') ? $val : trim(strip_tags($val));
    }
    return save_json($full, $article) !== false;
}
