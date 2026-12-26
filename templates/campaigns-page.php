<?php
/**
 * /kampanii/ and /en/campaigns/: the campaigns as cards, open ones first, and
 * /kampanii/<slug>/ and /en/campaigns/<slug>/: one campaign — its text, a
 * progress bar, a „Дари“ button while it is open, „Виж откъде дойдоха парите“,
 * what came in by month (no donor names, only companies typed in to be shown),
 * and „Виж разходите“, the
 * money spent so far (hand-typed rows plus reimbursed volunteer expenses, as
 * date, category and amount only).
 *
 * Vars: $lang ('bg'|'en'), set by kampanii/index.php or en/campaigns/index.php.
 * Layout-critical styles are inline — main.css may be stale-cached.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/site_extensions.php';

module_public_guard('campaign');

$_cp_en   = $lang === 'en';
$_cp_list = $_cp_en ? '/en/campaigns/' : '/kampanii/';

// /kampanii/SLUG/ → segment 1; /en/campaigns/SLUG/ → segment 2.
$_cp_parts = explode('/', trim((string) strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), '/'));
$_cp_slug  = rawurldecode((string) ($_cp_parts[$_cp_en ? 2 : 1] ?? ''));

// ── ONE CAMPAIGN ─────────────────────────────────────────────────────────────
if ($_cp_slug !== '') {
    $campaign = preg_match('/^[a-z0-9-]{2,80}$/', $_cp_slug) ? campaign_by_slug($_cp_slug) : null;

    if (!$campaign || !campaign_is_public($campaign)) {
        http_response_code(404);
        $page_title = $_cp_en ? 'Page not found' : 'Страницата не е намерена';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
        echo '<section class="section"><div class="container"><h1>404 — ' . h($page_title) . '</h1><p><a href="' . $_cp_list . '">'
            . te('campaigns.back', '← Всички кампании', '← All campaigns', $lang) . '</a></p></div></section>';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
        return;
    }

    $_cp_open     = campaign_is_open($campaign);
    $_cp_raised   = campaign_raised((int) $campaign['id']);
    $_cp_income   = campaign_income_months(campaign_donation_list((int) $campaign['id']));
    $_cp_money    = campaign_money((int) $campaign['id']);
    // More than plain donations (a share kept, or money of the site's own): the list then says what is what.
    $_cp_split    = $_cp_money['kept'] > 0 || $_cp_money['extra'] > 0;
    $_cp_expenses = campaign_public_expenses((int) $campaign['id']);
    $_cp_spent    = array_sum(array_column($_cp_expenses, 'amount'));
    $_cp_title    = campaign_title($campaign, $lang);

    $page_title       = $_cp_title;
    $page_description = mb_substr(trim(html_entity_decode(strip_tags(campaign_text_html($campaign, $lang)), ENT_QUOTES, 'UTF-8')), 0, 160);
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/seo.php';
    $og_image       = $campaign['image'] !== '' ? $campaign['image'] : null;
    $seo_alternates = ['bg' => campaign_path($campaign, 'bg'), 'en' => campaign_path($campaign, 'en')];
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';

    // Edit mode: the title and text are typed here (inline-save.php "campaign:<id>"); the
    // photo, goal and progress, dates and expenses point to Админ → Кампании.
    $_cp_admin = ['Кампании', '/admin/campaigns.php?edit=' . (int) $campaign['id']];
    $_cp_cms   = static function (string $field, string $type) use ($campaign): string {
        $out = ' data-cms-section="campaign:' . (int) $campaign['id'] . '" data-cms-field="' . $field . '" data-cms-type="' . $type . '"';
        // Both languages ride along only for an admin, so switching BG/EN in the bar shows the other one.
        if ($GLOBALS['_show_admin_bar'] ?? false) {
            $out .= ' data-cms-bg="' . h((string) $campaign[$field]) . '" data-cms-en="' . h((string) $campaign[$field . '_en']) . '"';
        }
        return $out;
    };
?>

<article>
  <section class="section">
    <div class="container container--narrow" style="max-width:760px;">
      <p style="margin:0 0 1.5rem;"><a href="<?= $_cp_list ?>" style="font-size:.85rem;color:var(--text-muted);"><?= te('campaigns.back', '← Всички кампании', '← All campaigns', $lang) ?></a></p>

      <?php if ($campaign['image'] !== ''): ?>
      <img src="<?= h($campaign['image']) ?>" alt=""<?= cms_admin($_cp_admin) ?> style="display:block;width:100%;height:auto;max-height:420px;object-fit:cover;border-radius:var(--radius-lg,12px);margin:0 0 1.5rem;">
      <?php endif; ?>

      <h1 style="margin:0 0 .5rem;"<?= $_cp_cms('title', 'text') ?>><?= h($_cp_title) ?></h1>
      <?php if (!$_cp_open): ?>
      <p style="margin:0 0 1rem;"><span style="display:inline-block;padding:.15rem .6rem;border-radius:999px;background:#e8ecef;color:#3d4a52;font-size:.85rem;font-weight:600;"><?= te('campaigns.completed', 'Завършена', 'Completed', $lang) ?></span></p>
      <?php elseif (!empty($campaign['end_date'])): ?>
      <p style="margin:0 0 1rem;color:var(--text-muted);font-size:.9rem;"><?= te('campaigns.until', 'До {date}', 'Until {date}', $lang, ['date' => date('d.m.Y', strtotime($campaign['end_date']))]) ?></p>
      <?php endif; ?>

      <div style="margin:1.25rem 0 1.5rem;padding:1.25rem;border-radius:var(--radius-lg,12px);background:#f5f8f7;"<?= cms_admin($_cp_admin) ?>>
        <?= campaign_progress_html($campaign, $_cp_raised, $lang) ?>
        <?= site_campaign_note($campaign, $lang) ?>
        <?php if ($_cp_open): ?>
        <p style="margin:1rem 0 0;"><a class="btn btn--primary" href="<?= h(campaign_donate_path($campaign, $lang)) ?>" style="display:inline-block;"><?= te('campaigns.donate', 'Дари', 'Donate', $lang) ?></a></p>
        <?php endif; ?>
      </div>

      <?php // An empty text still needs somewhere to click in Edit mode. ?>
      <div class="rich-text"<?= ($GLOBALS['_show_admin_bar'] ?? false) ? ' style="min-height:3em;"' : '' ?><?= $_cp_cms('text', 'richtext') ?>><?= campaign_text_html($campaign, $lang) ?></div>

      <?php // Where the money came from, by month. Company names only, and only those typed in to be shown. ?>
      <details style="margin:2rem 0 0;border:1px solid #dfe5e3;border-radius:var(--radius,8px);padding:.75rem 1rem;"<?= cms_admin($_cp_admin) ?>>
        <summary style="cursor:pointer;font-weight:600;"><?= te('campaigns.income', 'Виж откъде дойдоха парите', 'See where the money came from', $lang) ?><?= $_cp_income ? ' <span style="white-space:nowrap;">(' . h(format_eur($_cp_raised)) . ')</span>' : '' ?></summary>
        <?php if (!$_cp_income): ?>
        <p style="margin:.75rem 0 0;color:var(--text-muted);"><?= te('campaigns.income_none', 'Все още няма дарения.', 'No donations yet.', $lang) ?></p>
        <?php else: ?>
        <ul style="list-style:none;margin:.75rem 0 0;padding:0;">
          <?php foreach ($_cp_income as $_m): ?>
          <li style="padding:.6rem 0;border-bottom:1px solid #eef1f0;">
            <?php $_m_name = $_m['month'] !== '' ? h(campaign_month_label($_m['month'], $lang)) : te('campaigns.income_undated', 'За целия период', 'Whole period', $lang); ?>
            <?php if (!$_m['extra']): ?>
            <span style="display:flex;flex-wrap:wrap;gap:.25rem 1rem;"><strong><?= $_m_name ?></strong><span style="flex:0 0 auto;margin-left:auto;font-variant-numeric:tabular-nums;"><?= h(format_eur($_m['donations'])) ?></span></span>
            <?php else: ?>
            <strong style="display:block;"><?= $_m_name ?></strong>
            <?php if ($_m['donations'] > 0): ?>
            <span style="display:flex;flex-wrap:wrap;gap:.25rem 1rem;"><span><?= te('campaigns.income_donations', 'Дарения', 'Donations', $lang) ?></span><span style="flex:0 0 auto;margin-left:auto;font-variant-numeric:tabular-nums;"><?= h(format_eur($_m['donations'])) ?></span></span>
            <?php endif; ?>
            <?php foreach ($_m['extra'] as $_kind => $_sum): ?>
            <span style="display:flex;flex-wrap:wrap;gap:.25rem 1rem;"><span><?= h(site_campaign_kind_label((string) $_kind, $lang)) ?></span><span style="flex:0 0 auto;margin-left:auto;font-variant-numeric:tabular-nums;"><?= h(format_eur($_sum)) ?></span></span>
            <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($_m['names']): ?>
            <span style="display:block;color:var(--text-muted);font-size:.9rem;overflow-wrap:anywhere;"><?= te('campaigns.income_names', 'С подкрепата на', 'With the support of', $lang) ?> <?= h(implode(', ', $_m['names'])) ?></span>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
          <?php if ($_cp_split):
              $_cp_extra = [];
              foreach ($_cp_income as $_m) foreach ($_m['extra'] as $_kind => $_sum) $_cp_extra[$_kind] = ($_cp_extra[$_kind] ?? 0.0) + $_sum;
              $_cp_li = '<li style="display:flex;flex-wrap:wrap;gap:.25rem 1rem;padding:.4rem 0 0;"><span>%s</span><span style="flex:0 0 auto;margin-left:auto;font-variant-numeric:tabular-nums;">%s</span></li>';
              printf($_cp_li, te('campaigns.income_donations_total', 'Общо дарения', 'Donations in total', $lang), h(format_eur($_cp_money['gross'])));
              if ($_cp_money['kept'] > 0) printf($_cp_li, te('campaigns.income_kept', 'За дейността на организацията', 'For the organisation’s running costs', $lang), h('−' . format_eur($_cp_money['kept'])));
              foreach ($_cp_extra as $_kind => $_sum) printf($_cp_li, h(site_campaign_kind_label((string) $_kind, $lang)), h(format_eur($_sum)));
          endif; ?>
          <li style="display:flex;flex-wrap:wrap;gap:.25rem 1rem;padding:.6rem 0 0;font-weight:700;">
            <span><?= te('campaigns.income_total', 'Общо за кампанията', 'Total for the campaign', $lang) ?></span>
            <span style="margin-left:auto;font-variant-numeric:tabular-nums;"><?= h(format_eur($_cp_raised)) ?></span>
          </li>
        </ul>
        <?php endif; ?>
      </details>

      <details style="margin:1rem 0 0;border:1px solid #dfe5e3;border-radius:var(--radius,8px);padding:.75rem 1rem;"<?= cms_admin($_cp_admin) ?>>
        <summary style="cursor:pointer;font-weight:600;"><?= te('campaigns.expenses', 'Виж разходите', 'See the expenses', $lang) ?><?= $_cp_expenses ? ' <span style="white-space:nowrap;">(' . h(format_eur($_cp_spent)) . ')</span>' : '' ?></summary>
        <?php if (!$_cp_expenses): ?>
        <p style="margin:.75rem 0 0;color:var(--text-muted);"><?= te('campaigns.expenses_none', 'Все още няма разходи.', 'No expenses yet.', $lang) ?></p>
        <?php else: ?>
        <ul style="list-style:none;margin:.75rem 0 0;padding:0;">
          <?php foreach ($_cp_expenses as $_e): ?>
          <li style="display:flex;flex-wrap:wrap;gap:.25rem 1rem;padding:.5rem 0;border-bottom:1px solid #eef1f0;">
            <span style="flex:0 0 6.5rem;color:var(--text-muted);font-size:.9rem;"><?= $_e['date'] !== '' ? h(date('d.m.Y', strtotime($_e['date']))) : '' ?></span>
            <span style="flex:1 1 10rem;min-width:0;overflow-wrap:anywhere;"><?= h($_cp_en ? $_e['label_en'] : $_e['label_bg']) ?></span>
            <span style="flex:0 0 auto;margin-left:auto;font-variant-numeric:tabular-nums;"><?= h(format_eur($_e['amount'])) ?></span>
          </li>
          <?php endforeach; ?>
          <li style="display:flex;padding:.6rem 0 0;font-weight:700;">
            <span><?= te('campaigns.expenses_total', 'Общо', 'Total', $lang) ?></span>
            <span style="margin-left:auto;font-variant-numeric:tabular-nums;"><?= h(format_eur($_cp_spent)) ?></span>
          </li>
        </ul>
        <?php endif; ?>
      </details>
    </div>
  </section>
</article>

<?php
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
    return;
}

// ── THE LIST ─────────────────────────────────────────────────────────────────
$_cp_all  = array_values(array_filter(campaigns_all(), 'campaign_is_public'));
$_cp_groups = [
    'open' => array_values(array_filter($_cp_all, 'campaign_is_open')),
    'done' => array_values(array_filter($_cp_all, fn($c) => !campaign_is_open($c))),
];

$page_title       = t_or('campaigns.title', 'Кампании', 'Campaigns', $lang);
$page_description = t_or('campaigns.description', 'Кампаниите ни за набиране на средства — колко е събрано и за какво са похарчени парите.', 'Our fundraising campaigns — how much has been raised and what the money was spent on.', $lang);
$seo_alternates   = ['bg' => '/kampanii/', 'en' => '/en/campaigns/'];
require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<section class="section">
  <div class="container">
    <h1 style="margin:0 0 1.5rem;"><?= te('campaigns.title', 'Кампании', 'Campaigns', $lang) ?></h1>

    <?php if (!$_cp_all): ?>
    <p><?= te('campaigns.none', 'В момента няма кампании.', 'There are no campaigns right now.', $lang) ?></p>
    <?php endif; ?>

    <?php foreach ($_cp_groups as $_g => $_list): if (!$_list) continue; ?>
    <?php if ($_g === 'done'): ?>
    <h2 style="margin:2.5rem 0 1rem;font-size:1.25rem;"><?= te('campaigns.completed_heading', 'Завършени кампании', 'Completed campaigns', $lang) ?></h2>
    <?php endif; ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));gap:1.5rem;"<?= cms_admin(['Кампании', '/admin/campaigns.php']) ?>>
      <?php foreach ($_list as $_c): ?>
      <a href="<?= h(campaign_path($_c, $lang)) ?>" style="display:flex;flex-direction:column;text-decoration:none;color:inherit;background:#fff;border:1px solid #e3e8e6;border-radius:var(--radius-lg,12px);overflow:hidden;">
        <?php if ($_c['image'] !== ''): ?>
        <img src="<?= h($_c['image']) ?>" alt="" loading="lazy" style="display:block;width:100%;aspect-ratio:16/9;object-fit:cover;">
        <?php endif; ?>
        <span style="display:block;padding:1rem 1.1rem 1.2rem;">
          <strong style="display:block;font-size:1.1rem;margin:0 0 .75rem;"><?= h(campaign_title($_c, $lang)) ?></strong>
          <?= campaign_progress_html($_c, campaign_raised((int) $_c['id']), $lang, true) ?>
          <?php if ($_g === 'done'): ?>
          <span style="display:inline-block;margin-top:.6rem;padding:.1rem .55rem;border-radius:999px;background:#e8ecef;color:#3d4a52;font-size:.8rem;font-weight:600;"><?= te('campaigns.completed', 'Завършена', 'Completed', $lang) ?></span>
          <?php endif; ?>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </div>
</section>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php'; ?>
