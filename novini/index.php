<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/articles.php';

// Route: /novini/SLUG/ → single article; /novini/ → listing
$raw  = basename(str_replace(['..', "\0"], '', rawurldecode(explode('/', trim(strtok($_SERVER['REQUEST_URI'], '?'), '/'))[1] ?? '')));
$slug = $raw !== '' ? $raw : null;

// ── SINGLE ARTICLE ────────────────────────────────────────────────────────────
if ($slug) {
    start_session();
    $article = get_article($slug, 'bg');

    if (!$article) {
        // An old address (the article was renamed, e.g. Cyrillic → Latin)? 301 to
        // its current one, so shared links and search results keep working.
        $new_slug = article_legacy_slug_target($slug, 'bg');
        if ($new_slug !== null) {
            header('Location: /novini/' . rawurlencode($new_slug) . '/', true, 301);
            exit;
        }
        http_response_code(404);
        $page_title = 'Страницата не е намерена';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
        echo '<section class="section"><div class="container"><h1>404 — Страницата не е намерена</h1><p><a href="/novini/">Обратно към новини</a></p></div></section>';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
        exit;
    }

    $page_title       = $article['title'] ?? '';
    $page_description = $article['excerpt'] ?? '';

    // ── SEO: OG image, article schema, BG/EN alternates ──
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/seo.php';
    $seo_type = 'article';
    $og_image = $article['image'] ?? null;
    $seo_alternates = ['bg' => '/novini/' . rawurlencode($article['slug']) . '/'];
    if (!empty($article['slug_en']) && get_article($article['slug_en'], 'en')) {
        $seo_alternates['en'] = '/en/news/' . rawurlencode($article['slug_en']) . '/';
    }
    $seo_jsonld = [[
        '@context'      => 'https://schema.org',
        '@type'         => 'NewsArticle',
        'headline'      => $article['title'] ?? '',
        'description'   => $article['excerpt'] ?? '',
        'image'         => seo_abs_url($article['image'] ?: '/' . org_brand_image('logo.png')),
        'datePublished' => !empty($article['date']) ? date('c', strtotime($article['date'])) : null,
        'author'        => ['@type' => 'Organization', 'name' => SITE_NAME_BG],
        'publisher'     => seo_org_jsonld(),
    ]];
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<?php // Only this language's file is saved: the EN article is a separate file with its own text. ?>
<article
  data-cms-article-slug-bg="<?= h($article['slug'] ?? '') ?>"
  data-cms-article-slug-en="">
  <section class="section">
    <div class="container container--narrow">

      <div style="margin-bottom:2rem;">
        <a href="/novini/" style="font-size:0.85rem;color:var(--text-muted);"><?= te('news.back', '← Обратно към новини', '← Back to news') ?></a>
      </div>

      <div class="article-meta" style="margin-bottom:1.5rem;">
        <?php if (!empty($article['date'])): ?>
          <time datetime="<?= h($article['date']) ?>"<?= cms_admin('articles') ?>>
            <?= h(format_date($article['date'], 'bg')) ?>
          </time>
        <?php endif; ?>
        <?php if (!empty($article['author'])): ?>
          <span><?= te('news.by', 'от', 'by') ?> <span<?= cms_admin('articles') ?>><?= h($article['author']) ?></span></span>
        <?php endif; ?>
      </div>

      <h1 style="margin-bottom:2rem;"
          data-cms-field="title"
          data-cms-section="article"
          data-cms-type="text"
          data-cms-bg="<?= h($article['title'] ?? '') ?>"
          data-cms-en=""><?= h($article['title']) ?></h1>

      <?php $lang = 'bg'; $downloads_compact = true; require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-downloads.php'; ?>

      <?php $lang = 'bg'; ?>
      <?php if (count(article_photos($article)) <= 1 && !empty($article['image'])): ?>
        <span class="om-img-wrap" data-cms-field="image" data-cms-section="article">
          <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-carousel.php'; ?>
          <?php if ($_show_admin_bar): ?><span class="om-img-overlay">📷 Replace</span><?php endif; ?>
        </span>
      <?php else: ?>
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-carousel.php'; ?>
      <?php endif; ?>

      <div class="article-content"
           style="line-height:1.9;font-size:1.05rem;"
           data-cms-field="content"
           data-cms-section="article"
           data-cms-type="richtext"
           data-cms-bg="<?= h($article['content'] ?? '') ?>"
           data-cms-en="">
        <?= article_trim_trailing_blank($article['content'] ?? '') ?>
      </div>

      <?php $downloads_compact = false; require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-downloads.php'; ?>

      <?php if (!empty($article['sources'])): ?>
        <div style="margin-top:3rem;padding-top:2rem;border-top:1px solid var(--border);">
          <h4 style="font-size:0.85rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-muted);margin-bottom:1rem;"><?= te('news.sources', 'Източници', 'Sources') ?></h4>
          <ol style="font-size:0.85rem;color:var(--text-muted);padding-left:1.5rem;"<?= cms_admin('articles') ?>>
            <?php foreach ($article['sources'] as $source): ?>
              <li style="margin-bottom:0.5rem;"><?= h($source) ?></li>
            <?php endforeach; ?>
          </ol>
        </div>
      <?php endif; ?>

      <!-- Share this story -->
      <div style="margin-top:2.5rem;padding-top:1.5rem;border-top:1px solid var(--border);display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
        <span style="font-size:0.85rem;color:var(--text-muted);font-weight:600;"><?= te('news.share', 'Сподели тази история:', 'Share this story:') ?></span>
        <?php
          $share_url   = rtrim(SITE_URL, '/') . '/novini/' . rawurlencode($article['slug'] ?? '') . '/';
          $share_title = $article['title'] ?? '';
          require $_SERVER['DOCUMENT_ROOT'] . '/templates/share-links.php';
        ?>
      </div>

    </div>
  </section>
</article>

<?php $lang = 'bg'; require $_SERVER['DOCUMENT_ROOT'] . '/templates/support-bridge.php'; ?>

<?php
    // Comments are part of „Коментари и отзиви“ (Admin → Модули).
    if (module_enabled_with_needs('comments_reviews')) require $_SERVER['DOCUMENT_ROOT'] . '/templates/comments.php';
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
    exit;
}

// ── LISTING ───────────────────────────────────────────────────────────────────
$page_title       = 'Новини';
$page_description = 'Последни новини от ' . SITE_NAME_BG . '.';
$articles = get_articles('bg');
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
          <?php $article_url = '/novini/' . h($article['slug']) . '/'; ?>
          <article class="card om-removable"
                   data-cms-remove-type="article"
                   data-cms-remove-id="<?= h($article['slug'] ?? '') ?>"
                   onclick="window.location='<?= $article_url ?>'"
                   style="cursor:pointer;">
            <?php if (!empty($article['image'])): ?>
              <div class="card__image">
                <a href="<?= $article_url ?>" tabindex="-1" aria-hidden="true">
                  <span class="om-img-wrap"
                        data-cms-field="image"
                        data-cms-section="article"
                        data-cms-id="<?= h($article['slug'] ?? '') ?>"
                        data-cms-remove-id="<?= h($article['slug'] ?? '') ?>">
                    <img src="<?= asset_url($article['image']) ?>" alt="<?= h($article['title']) ?>" loading="lazy">
                    <?php if ($_show_admin_bar): ?><span class="om-img-overlay">📷 Replace</span><?php endif; ?>
                  </span>
                </a>
              </div>
            <?php endif; ?>
            <div class="card__body">
              <div class="article-meta">
                <time datetime="<?= h($article['date'] ?? '') ?>"<?= cms_admin('articles') ?>>
                  <?= h(format_date($article['date'] ?? '', 'bg')) ?>
                </time>
                <?php if (!empty($article['author'])): ?>
                  <span><?= te('news.by', 'от', 'by') ?> <span<?= cms_admin('articles') ?>><?= h($article['author']) ?></span></span>
                <?php endif; ?>
              </div>
              <h2 class="card__title"
                  style="font-size:1.15rem;"
                  data-cms-field="title"
                  data-cms-section="article"
                  data-cms-type="text"
                  data-cms-id="<?= h($article['slug'] ?? '') ?>"
                  data-cms-bg="<?= h($article['title'] ?? '') ?>"
                  data-cms-en="">
                <a href="<?= $article_url ?>"><?= h($article['title']) ?></a>
              </h2>
              <?php if (!empty($article['excerpt'])): ?>
                <p class="card__excerpt"
                   data-cms-field="excerpt"
                   data-cms-section="article"
                   data-cms-type="text"
                   data-cms-id="<?= h($article['slug'] ?? '') ?>"
                   data-cms-bg="<?= h($article['excerpt'] ?? '') ?>"
                   data-cms-en=""><?= h($article['excerpt']) ?></p>
              <?php endif; ?>
              <a href="<?= $article_url ?>" class="btn btn--outline" style="margin-top:1rem;font-size:0.8rem;">
                <?= te('news.read_more', 'Прочети повече', 'Read more') ?>
              </a>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
      <?php if (admin_logged_in()): ?>
      <a href="/admin/article-edit.php?new=1" class="om-add-btn" style="display:none">+ Add article</a>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php'; ?>
