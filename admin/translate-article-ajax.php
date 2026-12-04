<?php
/**
 * Translates a full BG article to EN and saves it to content/articles/en/{slug_en}.json.
 *
 * POST JSON body:
 *   { "slug": "article-slug", "csrf_token": "..." }
 *
 * Response JSON:
 *   { "ok": true,  "en_title": "..." }
 *   { "ok": false, "error": "..." }
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/translator.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/articles.php';
admin_require_editorial();   // the same people as the article list that calls it: admin or author
module_ajax_guard('ai_helpers');

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'POST required']); exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];

// CSRF check
if (!csrf_matches($body['csrf_token'] ?? '')) {
    echo json_encode(['ok' => false, 'error' => 'Invalid token']); exit;
}

$slug = basename(str_replace(['..', "\0"], '', $body['slug'] ?? ''));
if (!$slug) {
    echo json_encode(['ok' => false, 'error' => 'No slug']); exit;
}

if (!deepl_is_configured()) {
    echo json_encode(['ok' => false, 'error' => 'DeepL API key not configured']); exit;
}

$bg_file = ARTICLES_PATH . '/bg/' . $slug . '.json';
if (!file_exists($bg_file)) {
    echo json_encode(['ok' => false, 'error' => 'BG article not found']); exit;
}

$article = load_json($bg_file);
// The English version lives at the article's own English address (slug_en) —
// the editor gives most articles one that differs from the Bulgarian address,
// and the articles list, the EN page and the BG page's language link all look
// for it there. Older articles without slug_en share the Bulgarian address.
$slug_en = basename(str_replace(['..', "\0"], '', is_string($article['slug_en'] ?? null) ? $article['slug_en'] : '')) ?: $slug;

// The English byline: one already set on the English version stays; otherwise the
// signed-in user's Latin name when the article is theirs; otherwise the Bulgarian one.
$author_bg  = (string) ($article['author'] ?? '');
$en_before  = is_file(ARTICLES_PATH . '/en/' . $slug_en . '.json') ? (array) load_json(ARTICLES_PATH . '/en/' . $slug_en . '.json') : [];
$author_en  = trim((string) ($en_before['author'] ?? ''));
if ($author_en === '' || $author_en === $author_bg) {
    $author_en = $author_bg === (string) (admin_user()['name'] ?? '') ? admin_byline(admin_user(), 'en') : $author_bg;
}

// Translate fields — content may contain HTML, the rest is plain text
$err     = null;
$title   = deepl_translate($article['title']   ?? '', 'EN-GB', false, $err);
if ($err) { echo json_encode(['ok' => false, 'error' => $err]); exit; }
$excerpt = deepl_translate($article['excerpt'] ?? '', 'EN-GB', false, $err);
if ($err) { echo json_encode(['ok' => false, 'error' => $err]); exit; }
$content = deepl_translate($article['content'] ?? '', 'EN-GB', true,  $err);
if ($err) { echo json_encode(['ok' => false, 'error' => $err]); exit; }

$photos_en = article_photos_translated(article_photos($article), static function (string $t): ?string {
    $e = null;
    $r = deepl_translate($t, 'EN-GB', false, $e);
    return $e ? null : $r;   // a failed caption keeps its Bulgarian text; the post still translates
});

$en_data = [
    'title'   => $title   ?: $article['title'],
    'slug'    => $slug_en,
    'date'    => $article['date']   ?? date('Y-m-d'),
    'author'  => $author_en,
    'status'  => $article['status'] ?? 'draft',
    'excerpt' => $excerpt ?: '',
    'image'   => $article['image']  ?? '',
    'photos'  => $photos_en,
    'tags'    => $article['tags']   ?? [],
    'content' => $content ?: '',
    'scheduled' => article_is_scheduled($article, @filemtime($bg_file) ?: null),
];

$en_dir = ARTICLES_PATH . '/en';
if (!is_dir($en_dir)) mkdir($en_dir, 0755, true);

if (!save_json($en_dir . '/' . $slug_en . '.json', $en_data)) {
    echo json_encode(['ok' => false, 'error' => 'Failed to save EN article file']); exit;
}

echo json_encode(['ok' => true, 'en_title' => $en_data['title']]);
