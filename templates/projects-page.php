<?php
/**
 * /proekti/ and /en/projects/: the projects as cards, like the news list, and
 * /proekti/<slug>/ and /en/projects/<slug>/: one project on a page of its own,
 * laid out like an article. Projects keep the order set in the admin.
 *
 * Vars: $lang ('bg'|'en'), set by proekti/index.php or en/projects/index.php.
 * Layout-critical styles are inline — main.css may be stale-cached.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/projects.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/articles.php'; // article_photos() for the carousel

$_pp_en   = $lang === 'en';
$_pp_list = $_pp_en ? '/en/projects/' : '/proekti/';
$_pp_admin = cms_admin(['Съдържание → Проекти', '/admin/pages.php?page=projects']);

// /proekti/SLUG/ → segment 1; /en/projects/SLUG/ → segment 2.
$_pp_parts = explode('/', trim((string) strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), '/'));
$_pp_slug  = (string) ($_pp_parts[$_pp_en ? 2 : 1] ?? '');
$projects  = projects_load();

// ── SINGLE PROJECT ────────────────────────────────────────────────────────────
if ($_pp_slug !== '') {
    $project = project_find($projects, $_pp_slug, $lang);

    if (!$project) {
        http_response_code(404);
        $page_title = $_pp_en ? 'Page not found' : 'Страницата не е намерена';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
        echo '<section class="section"><div class="container"><h1>404 — ' . h($page_title) . '</h1><p><a href="' . $_pp_list . '">'
            . te('projects.back', '← Обратно към проекти', '← Back to projects') . '</a></p></div></section>';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
        exit;
    }

    // Reached by the other language's address: send it to this language's own.
    if (rawurldecode($_pp_slug) !== $project[$_pp_en ? 'slug_en' : 'slug']) {
        header('Location: ' . project_path($project, $lang), true, 301);
        exit;
    }

    $_pp_title = project_title($project, $lang);
    $page_title       = $_pp_title;
    $page_description = project_excerpt($project, $lang);

    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/seo.php';
    $seo_type       = 'article';
    $og_image       = project_images($project)[0] ?? null;
    $seo_alternates = ['bg' => project_path($project, 'bg'), 'en' => project_path($project, 'en')];
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
    $article = project_as_post($project, $lang); // what article-carousel.php reads
?>

<article>
  <section class="section">
    <div class="container container--narrow">

      <div style="margin-bottom:2rem;">
        <a href="<?= $_pp_list ?>" style="font-size:0.85rem;color:var(--text-muted);"><?= te('projects.back', '← Обратно към проекти', '← Back to projects') ?></a>
      </div>

      <h1 style="margin-bottom:2rem;"<?= $_pp_admin ?>><?= h($_pp_title) ?></h1>

      <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/article-carousel.php'; ?>

      <div class="article-content rich-text" style="line-height:1.9;font-size:1.05rem;"<?= $_pp_admin ?>>
        <?= article_trim_trailing_blank(project_text($project, $lang)) ?>
      </div>

      <div style="margin-top:2.5rem;padding-top:1.5rem;border-top:1px solid var(--border);display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
        <span style="font-size:0.85rem;color:var(--text-muted);font-weight:600;"><?= te('projects.share', 'Сподели този проект:', 'Share this project:') ?></span>
        <?php
          $share_url   = rtrim(SITE_URL, '/') . project_path($project, $lang);
          $share_title = $_pp_title;
          require $_SERVER['DOCUMENT_ROOT'] . '/templates/share-links.php';
        ?>
      </div>

    </div>
  </section>
</article>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/support-bridge.php'; ?>

<?php
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
    exit;
}

// ── LISTING ───────────────────────────────────────────────────────────────────
$page_title       = $_pp_en ? 'Projects' : 'Проекти';
$page_description = $_pp_en ? 'Active projects of ' . SITE_NAME_EN . '.' : 'Активните проекти на ' . SITE_NAME_BG . '.';
require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<section class="section section--grey page-hero" style="padding-top:3rem;padding-bottom:1.5rem;">
  <div class="container">
    <h1 style="margin:0;"><?= te('projects.heading', 'Нашите проекти', 'Our projects') ?></h1>
  </div>
</section>

<section class="section">
  <div class="container">
    <?php if (!$projects): ?>
      <p style="color:var(--text-muted);"><?= te('projects.empty', 'Все още няма публикувани проекти.', 'No projects yet.') ?></p>
    <?php else: ?>
      <div class="article-grid">
        <?php foreach ($projects as $project):
          $_pp_url   = h(project_path($project, $lang));
          $_pp_title = project_title($project, $lang);
          $_pp_img   = project_images($project)[0] ?? '';
          $_pp_sum   = project_excerpt($project, $lang);
        ?>
          <article class="card" onclick="window.location='<?= $_pp_url ?>'" style="cursor:pointer;"<?= $_pp_admin ?>>
            <?php if ($_pp_img !== ''): ?>
              <div class="card__image">
                <a href="<?= $_pp_url ?>" tabindex="-1" aria-hidden="true">
                  <img src="<?= asset_url($_pp_img) ?>" alt="<?= h($_pp_title) ?>" loading="lazy">
                </a>
              </div>
            <?php endif; ?>
            <div class="card__body">
              <h2 class="card__title" style="font-size:1.15rem;">
                <a href="<?= $_pp_url ?>"><?= h($_pp_title) ?></a>
              </h2>
              <?php if ($_pp_sum !== ''): ?>
                <p class="card__excerpt"><?= h($_pp_sum) ?></p>
              <?php endif; ?>
              <a href="<?= $_pp_url ?>" class="btn btn--outline" style="margin-top:1rem;font-size:0.8rem;">
                <?= te('projects.read_more', 'Прочети повече', 'Read more') ?><span class="sr-only"><?= h(': ' . $_pp_title) ?></span>
              </a>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php'; ?>
