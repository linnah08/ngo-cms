<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/articles.php';

// Route: /en/news/SLUG/ → single article; /en/news/ → listing
$raw  = basename(str_replace(['..', "\0"], '', rawurldecode(explode('/', trim(strtok($_SERVER['REQUEST_URI'], '?'), '/'))[2] ?? '')));
$slug = $raw !== '' ? $raw : null;

// ── SINGLE ARTICLE ────────────────────────────────────────────────────────────
if ($slug) {
    start_session();
    $article_en = get_article($slug, 'en');
    $article_bg = get_article($slug, 'bg');

    // No EN version at this address — first an old EN address of a renamed
    // article (301 to its current one), then a BG address (current or old) of an
    // article: its English version when it has one (301), else the BG article
    // (302 for the current BG address, 301 for an old one), else 404.
    if (!$article_en) {
        $new_slug = article_legacy_slug_target($slug, 'en');
        if ($new_slug !== null) {
            header('Location: /en/news/' . rawurlencode($new_slug) . '/', true, 301);
            exit;
        }
        $bg_slug = $article_bg ? $slug : article_legacy_slug_target($slug, 'bg');
        if ($bg_slug !== null) {
            $en_slug = article_en_slug_of_bg($bg_slug);
            if ($en_slug !== null) {
                header('Location: /en/news/' . rawurlencode($en_slug) . '/', true, 301);
            } else {
                header('Location: /novini/' . rawurlencode($bg_slug) . '/', true, $article_bg ? 302 : 301);
            }
            exit;
        }
        http_response_code(404);
        $page_title = 'Page not found';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
        echo '<section class="section"><div class="container"><h1>404 — Page not found</h1><p><a href="/en/news/">Back to news</a></p></div></section>';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
        exit;
    }

    $article = $article_en;

    $page_title       = $article['title'] ?? '';
    $page_description = $article['excerpt'] ?? '';

    // ── SEO: OG image, article schema, BG/EN alternates ──
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/seo.php';
    $seo_type = 'article';
    $og_image = $article['image'] ?? null;
    $seo_alternates = ['en' => '/en/news/' . rawurlencode($article['slug']) . '/'];
    foreach (get_articles('bg') as $_bg) {
        if (($_bg['slug_en'] ?? '') === $article['slug']) {
            $seo_alternates['bg'] = '/novini/' . rawurlencode($_bg['slug']) . '/';
            break;
        }
    }
    $seo_jsonld = [[
        '@context'      => 'https://schema.org',
        '@type'         => 'NewsArticle',
        'headline'      => $article['title'] ?? '',
        'description'   => $article['excerpt'] ?? '',
        'image'         => seo_abs_url($article['image'] ?: '/' . org_brand_image('logo.png')),
        'datePublished' => !empty($article['date']) ? date('c', strtotime($article['date'])) : null,
        'author'        => ['@type' => 'Organization', 'name' => SITE_NAME_EN],
        'publisher'     => seo_org_jsonld(),
    ]];
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<?php // Only this language's file is saved: the BG article is a separate file with its own text. ?>
<article data-cms-article-slug-bg="" data-cms-article-slug-en="<?= h($article['slug'] ?? '') ?>">
  <section class="section">
    <div class="container container--narrow">

      <div style="margin-bottom:2rem;">
        <a href="/en/news/" style="font-size:0.85rem;color:var(--text-muted);"><?= te('news.back', '← Обратно към новини', '← Back to news') ?></a>
      </div>

      <div class="article-meta" style="margin-bottom:1.5rem;">
        <?php if (!empty($article['date'])): ?>
          <time datetime="<?= h($article['date']) ?>"<?= cms_admin('articles') ?>><?= h(format_date($article['date'], 'en')) ?></time>
        <?php endif; ?>
        <?php if (!empty($article['author'])): ?>
          <span><?= te('news.by', 'от', 'by') ?> <span<?= cms_admin('articles') ?>><?= h($article['author']) ?></span></span>
        <?php endif; ?>
      </div>

      <h1 style="margin-bottom:2rem;"
          data-cms-field="title"
          data-cms-section="article"
          data-cms-type="text"
          data-cms-bg=""
          data-cms-en="<?= h($article['title'] ?? '') ?>"><?= h($article['title']) ?></h1>

      <?php $lang = 'en'; $downloads_compact = true; require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-downloads.php'; ?>

      <?php $lang = 'en'; ?>
      <?php if (count(article_photos($article)) <= 1 && !empty($article['image'])): ?>
        <span class="om-img-wrap" data-cms-field="image" data-cms-section="article">
          <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-carousel.php'; ?>
          <?php if ($_show_admin_bar): ?><span class="om-img-overlay">📷 Replace</span><?php endif; ?>
        </span>
      <?php else: ?>
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-carousel.php'; ?>
      <?php endif; ?>

      <div class="article-content" style="line-height:1.9;font-size:1.05rem;"
           data-cms-field="content"
           data-cms-section="article"
           data-cms-type="richtext"
           data-cms-bg=""
           data-cms-en="<?= h($article['content'] ?? '') ?>">
        <?= article_trim_trailing_blank($article['content'] ?? '') ?>
      </div>

      <?php $downloads_compact = false; require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-downloads.php'; ?>

    </div>
  </section>
</article>

<?php $lang = 'en'; require $_SERVER['DOCUMENT_ROOT'] . '/templates/support-bridge.php'; ?>

<?php
    // Comments are part of „Коментари и отзиви“ (Admin → Модули).
    if (module_enabled_with_needs('comments_reviews')) require $_SERVER['DOCUMENT_ROOT'] . '/templates/comments.php';
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
    exit;
}

// ── LISTING ───────────────────────────────────────────────────────────────────
$page_title       = 'News';
$page_description = 'Latest news from ' . SITE_NAME_EN . '.';
$articles = get_articles('en') ?: get_articles('bg');
require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<section class="section section--grey page-hero" style="padding-top:3rem;padding-bottom:1.5rem;">
  <div class="container">
    <h1 style="margin:0;"><?= te('news.heading', 'Новини и истории', 'News & stories') ?></h1>
    <p class="lead" style="margin-top:1rem;"><?= te('news.lead', 'Новини и истории от нашата работа.', 'News and stories from our work.') ?></p>
  </div>
</section>

<section class="section">
  <div class="container">
    <?php if (empty($articles)): ?>
      <p style="color:var(--text-muted);"><?= te('news.empty', 'Все още няма публикувани новини.', 'No published articles yet.') ?></p>
    <?php else: ?>
      <div class="article-grid">
        <?php foreach ($articles as $article): ?>
          <article class="card">
            <?php if (!empty($article['image'])): ?>
              <div class="card__image">
                <a href="/en/news/<?= h($article['slug']) ?>/" tabindex="-1" aria-hidden="true">
                  <img src="<?= asset_url($article['image']) ?>" alt="<?= h($article['title']) ?>" loading="lazy">
                </a>
              </div>
            <?php endif; ?>
            <div class="card__body">
              <div class="article-meta">
                <time datetime="<?= h($article['date'] ?? '') ?>"<?= cms_admin('articles') ?>>
                  <?= h(format_date($article['date'] ?? '', 'en')) ?>
                </time>
                <?php if (!empty($article['author'])): ?>
                  <span><?= te('news.by', 'от', 'by') ?> <span<?= cms_admin('articles') ?>><?= h($article['author']) ?></span></span>
                <?php endif; ?>
              </div>
              <h2 class="card__title" style="font-size:1.15rem;"
                  data-cms-field="title" data-cms-section="article" data-cms-type="text"
                  data-cms-id="<?= h($article['slug'] ?? '') ?>" data-cms-bg="" data-cms-en="<?= h($article['title'] ?? '') ?>">
                <a href="/en/news/<?= h($article['slug']) ?>/"><?= h($article['title']) ?></a>
              </h2>
              <?php if (!empty($article['excerpt'])): ?>
                <p class="card__excerpt"
                   data-cms-field="excerpt" data-cms-section="article" data-cms-type="text"
                   data-cms-id="<?= h($article['slug'] ?? '') ?>" data-cms-bg="" data-cms-en="<?= h($article['excerpt'] ?? '') ?>"><?= h($article['excerpt']) ?></p>
              <?php endif; ?>
              <a href="/en/news/<?= h($article['slug']) ?>/" class="btn btn--outline" style="margin-top:1rem;font-size:0.8rem;">
                <?= te('news.read_more', 'Прочети повече', 'Read more') ?>
              </a>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php'; ?>
