<?php
/**
 * Dynamic XML sitemap — served at /sitemap.xml (rewritten in .htaccess).
 * Lists static pages plus active products, published articles and published
 * created pages (BG + EN),
 * so it stays current without a build step.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';

header('Content-Type: application/xml; charset=utf-8');

$base = rtrim(SITE_URL, '/');
$urls = []; // [loc, lastmod|null]

// ── Static pages (BG + EN) ───────────────────────────────────────────────
$static = [
    '/', '/za-nas/', '/proekti/', '/novini/', '/kontakti/', '/kak-da-pomogna/',
    '/magazin/', '/usloviya/', '/pravna-informaciya/',
    '/politika-za-poveritelnost/', '/politika-za-biskvitki/',
    '/en/', '/en/about/', '/en/projects/', '/en/news/', '/en/contacts/',
    '/en/how-to-help/', '/en/shop/', '/en/terms/', '/en/legal/',
    '/en/privacy-policy/', '/en/cookie-policy/',
];
if (feature_enabled('donations')) {
    array_push($static, '/donation/', '/en/donation/');
}
require_once __DIR__ . '/includes/financial_reports.php';
if (reports_any_published()) {
    array_push($static, '/finansovi-otcheti/', '/en/financial-reports/');
}
foreach ($static as $p) {
    $urls[] = [$base . $p, null];
}

// ── Active products → /magazin/SLUG/ and /en/shop/SLUG/ ──────────────────
try {
    $pdo   = get_pdo();
    $slugs = $pdo->query('SELECT slug FROM products WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($slugs as $slug) {
        $enc = rawurlencode($slug);
        $urls[] = [$base . '/magazin/' . $enc . '/',  null];
        $urls[] = [$base . '/en/shop/' . $enc . '/',  null];
    }
} catch (Throwable $e) {
    error_log('sitemap products error: ' . $e->getMessage());
}

// ── Published events → /sabitiya/SLUG/ and /en/events/SLUG/ ──────────────
if (module_enabled_with_needs('events')) {
    try {
        require_once __DIR__ . '/includes/events.php';
        array_push($urls, [$base . '/sabitiya/', null], [$base . '/en/events/', null]);
        foreach (events_public_list(get_pdo()) as $e) {
            $enc = rawurlencode($e['slug']);
            $urls[] = [$base . '/sabitiya/' . $enc . '/', null];
            $urls[] = [$base . '/en/events/' . $enc . '/', null];
        }
    } catch (Throwable $e) {
        error_log('sitemap events error: ' . $e->getMessage());
    }
}

// ── Published articles → /novini/SLUG/ (bg) and /en/news/SLUG/ (en) ───────
foreach (['bg' => '/novini/', 'en' => '/en/news/'] as $lang => $prefix) {
    foreach (get_articles($lang) as $article) {
        $enc     = rawurlencode($article['slug']);
        $lastmod = !empty($article['date']) ? date('Y-m-d', strtotime($article['date'])) : null;
        $urls[]  = [$base . $prefix . $enc . '/', $lastmod];
    }
}

// ── Projects → /proekti/SLUG/ and /en/projects/SLUG/ ─────────────────────
require_once __DIR__ . '/includes/projects.php';
foreach (projects_load() as $project) {
    $urls[] = [$base . project_path($project, 'bg'), null];
    $urls[] = [$base . project_path($project, 'en'), null];
}

// ── Campaigns → /kampanii/ + /kampanii/SLUG/ (drafts are not public) ───────
if (module_enabled_with_needs('campaign')) {
    require_once __DIR__ . '/includes/campaigns.php';
    $urls[] = [$base . '/kampanii/', null];
    $urls[] = [$base . '/en/campaigns/', null];
    foreach (campaigns_all() as $campaign) {
        if (!campaign_is_public($campaign)) continue;
        $urls[] = [$base . campaign_path($campaign, 'bg'), null];
        $urls[] = [$base . campaign_path($campaign, 'en'), null];
    }
}

// ── Pages created in Admin → Страници: published ones only ────────────────
require_once __DIR__ . '/includes/created_pages.php';
foreach (cpage_all() as $cp) {
    // A built-in page built from blocks (За нас) is already listed with the static pages.
    if ($cp['status'] !== 'published' || $cp['slug_bg'] === '' || $cp['slug_en'] === '' || cpage_is_builtin($cp['id'])) continue;
    $lastmod = $cp['updated'] !== '' && strtotime($cp['updated']) ? date('Y-m-d', strtotime($cp['updated'])) : null;
    $urls[]  = [$base . cpage_url($cp, 'bg'), $lastmod];
    $urls[]  = [$base . cpage_url($cp, 'en'), $lastmod];
}

// ── The site's own addresses (includes/site-extensions.php 'sitemap_urls') ──
require_once __DIR__ . '/includes/site_extensions.php';
$_have = array_column($urls, 0);
foreach (site_sitemap_paths() as $p) {
    if (!in_array($base . $p, $_have, true)) $urls[] = [$base . $p, null];
}

// ── Pages of switched-off modules (Admin → Модули) do not exist ───────────
$urls = array_filter($urls, static fn(array $u): bool => module_link_visible($u[0]));

// ── Render ───────────────────────────────────────────────────────────────
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as [$loc, $lastmod]) {
    echo "  <url>\n";
    echo '    <loc>' . htmlspecialchars($loc, ENT_XML1) . "</loc>\n";
    if ($lastmod) {
        echo "    <lastmod>$lastmod</lastmod>\n";
    }
    echo "  </url>\n";
}
echo "</urlset>\n";
