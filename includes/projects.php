<?php
/**
 * Projects: the list stored under `projects` in content/pages.json, shown on
 * /proekti/ and /en/projects/ as cards, each with a page of its own at
 * /proekti/<slug>/ and /en/projects/<slug_en>/ — the way articles are.
 *
 * A project's address is stored on it (`slug`, `slug_en`) the first time it is
 * saved, so renaming it later doesn't break links already shared. A project saved
 * before addresses existed has none stored: it gets one made from its title, here
 * at read time, and keeps it once an admin saves it (admin/pages.php).
 *
 * Pure array-in/array-out helpers apart from projects_load(); no $_POST.
 */

require_once __DIR__ . '/../config.php'; // slug(), ascii_slug(), load_json()
require_once __DIR__ . '/pages_admin.php'; // pages_list_upsert()

/** Longest automatic card summary, in characters. */
const PROJECT_EXCERPT_MAX = 160;

/** Projects in their admin (drag-and-drop) order, each with its addresses filled in. */
function projects_load(): array {
    $pages = load_json(CONTENT_PATH . '/pages.json');
    $list  = is_array($pages['projects'] ?? null) ? $pages['projects'] : [];
    return projects_with_slugs(projects_sorted($list));
}

/** Sort by `order`, an entry without one keeping its place in the stored list. */
function projects_sorted(array $list): array {
    $list = array_values(array_filter($list, 'is_array'));
    foreach ($list as $i => &$p) {
        if (!isset($p['order'])) $p['order'] = $i;
    }
    unset($p);
    usort($list, fn($a, $b) => (int) $a['order'] <=> (int) $b['order']);
    return $list;
}

/**
 * Fill in `slug` and `slug_en` where a project has none stored. Stored addresses
 * are kept as they are and are claimed first, so a made-up one never takes an
 * address a saved project already has. Made-up addresses are Latin (BG from the
 * BG title; EN from the EN title, else the BG one) and unique within each language.
 */
function projects_with_slugs(array $list): array {
    foreach (['slug' => 'bg', 'slug_en' => 'en'] as $field => $lang) {
        $taken = [];
        foreach ($list as $p) {
            $s = project_clean_slug($p[$field] ?? '');
            if ($s !== '') $taken[$s] = true;
        }
        foreach ($list as $i => &$p) {
            $s = project_clean_slug($p[$field] ?? '');
            if ($s === '') {
                $base = $lang === 'en'
                    ? (slug((string) ($p['title_en'] ?? '')) !== '' ? ascii_slug((string) $p['title_en']) : ascii_slug((string) ($p['title'] ?? '')))
                    : ascii_slug((string) ($p['title'] ?? ''));
                if ($base === '') $base = 'proekt-' . ($i + 1);
                $s = $base;
                for ($n = 2; isset($taken[$s]); $n++) $s = $base . '-' . $n;
                $taken[$s] = true;
            }
            $p[$field] = $s;
        }
        unset($p);
    }
    return $list;
}

/** A stored or typed address made safe for a URL path segment ('' when nothing is left). */
function project_clean_slug(mixed $s): string {
    return is_string($s) ? slug(str_replace(['..', "\0", '/'], '', $s)) : '';
}

/**
 * The project at $slug in $lang, or null. The other language's address finds the
 * project too (its own language checked first), so the language switcher — which
 * swaps only the /proekti/ ↔ /en/projects/ prefix — lands on it; the page then
 * redirects to its own address.
 */
function project_find(array $list, string $slug, string $lang): ?array {
    $slug = project_clean_slug(rawurldecode($slug));
    if ($slug === '') return null;
    $fields = $lang === 'en' ? ['slug_en', 'slug'] : ['slug', 'slug_en'];
    foreach ($fields as $f) {
        foreach ($list as $p) {
            if (($p[$f] ?? '') === $slug) return $p;
        }
    }
    return null;
}

/** Site-relative address of a project's page. */
function project_path(array $p, string $lang): string {
    return $lang === 'en'
        ? '/en/projects/' . rawurlencode((string) ($p['slug_en'] ?? '')) . '/'
        : '/proekti/' . rawurlencode((string) ($p['slug'] ?? '')) . '/';
}

/** Title in $lang, the BG one when there is no translation. */
function project_title(array $p, string $lang): string {
    $en = trim((string) ($p['title_en'] ?? ''));
    return $lang === 'en' && $en !== '' ? $en : (string) ($p['title'] ?? '');
}

/** Rich text in $lang, the BG text when there is no translation. */
function project_text(array $p, string $lang): string {
    $en = (string) ($p['text_en'] ?? '');
    return $lang === 'en' && trim(strip_tags($en)) !== '' ? $en : (string) ($p['text'] ?? '');
}

/**
 * The card's short summary: the one written in the admin, else the start of the
 * project text cut at a whole word with "…".
 */
function project_excerpt(array $p, string $lang, int $max = PROJECT_EXCERPT_MAX): string {
    $bg_own = trim((string) ($p['excerpt'] ?? ''));
    if ($lang === 'en') {
        $en_own = trim((string) ($p['excerpt_en'] ?? ''));
        if ($en_own !== '') return $en_own;
        // No English text at all: the page shows the BG text, so the card shows the BG summary.
        if (trim(strip_tags((string) ($p['text_en'] ?? ''))) === '' && $bg_own !== '') return $bg_own;
    } elseif ($bg_own !== '') {
        return $bg_own;
    }

    // Block ends become spaces, so "</p><p>" doesn't glue two words together.
    $html = preg_replace('/<\/(?:p|div|h[1-6]|li|blockquote)>|<br\s*\/?>/i', ' ', project_text($p, $lang));
    $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));
    if (mb_strlen($text) <= $max) return $text;

    $cut = mb_substr($text, 0, $max);
    $sp  = mb_strrpos($cut, ' ');
    if ($sp !== false && $sp > $max * 0.6) $cut = mb_substr($cut, 0, $sp);
    return rtrim($cut, " ,.;:-–—") . '…';
}

/** The project's photo paths that are safe to print: the same rule as article photos. */
function project_images(array $p): array {
    $out = [];
    foreach ((array) ($p['images'] ?? []) as $img) {
        if (is_string($img) && preg_match('#^/assets/images/[a-zA-Z0-9_\-][a-zA-Z0-9/_.\-]*$#', $img) && !str_contains($img, '..')) {
            $out[] = $img;
        }
    }
    return $out;
}

/**
 * The project as the article photo template (templates/article-carousel.php) reads
 * a post: `photos` in order, the first as the main `image`, and the title in $lang
 * for the alt text.
 */
function project_as_post(array $p, string $lang): array {
    $imgs = project_images($p);
    return [
        'title'  => project_title($p, $lang),
        'image'  => $imgs[0] ?? '',
        'photos' => array_map(fn($s) => ['src' => $s, 'caption' => ''], $imgs),
    ];
}

/**
 * The stored list after the admin saves $entry at $idx ('new' or its position in
 * the sorted list). An edited project keeps the address it already had — stored,
 * or the one made from its title before this save — so renaming it doesn't break
 * shared links; a new one gets an address from its title. Every project in the
 * list has its addresses stored afterwards.
 */
function projects_save_entry(array $list, int|string $idx, array $entry): array {
    $list = projects_with_slugs(projects_sorted($list));
    if ($idx !== 'new' && isset($list[(int) $idx])) {
        $entry['slug']    = $list[(int) $idx]['slug'];
        $entry['slug_en'] = $list[(int) $idx]['slug_en'];
    } else {
        unset($entry['slug'], $entry['slug_en']);
    }
    return projects_with_slugs(pages_list_upsert($list, $idx, $entry));
}
