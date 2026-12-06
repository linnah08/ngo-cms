<?php /* Built-in: campaign (edited at admin/pages.php?page=home_campaign). Vars: $s $f $sid $lang $ctx $show_admin */
if (!feature_enabled('campaign')) return;
// Open campaigns (includes/campaigns.php): one card each, linking to its page.
if (!empty($ctx['campaigns'])):
    require_once ROOT_PATH . '/includes/campaigns.php';
?>
<section class="section section--warm">
  <div class="container">
    <div style="display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:.5rem 1.5rem;margin:0 0 1.5rem;">
      <h2 style="margin:0;"><?= te('home.campaigns.title', 'Кампании', 'Campaigns', $lang) ?></h2>
      <a href="<?= $lang === 'en' ? '/en/campaigns/' : '/kampanii/' ?>" style="font-weight:600;"><?= te('home.campaigns.all', 'Всички кампании →', 'All campaigns →', $lang) ?></a>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));gap:1.5rem;"<?= cms_admin(['Кампании', '/admin/campaigns.php']) ?>>
      <?php foreach ($ctx['campaigns'] as $_hc): ?>
      <a href="<?= h(campaign_path($_hc, $lang)) ?>" style="display:flex;flex-direction:column;text-decoration:none;color:inherit;background:#fff;border-radius:var(--radius-lg,12px);overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.08);">
        <?php if ($_hc['image'] !== ''): ?>
        <img src="<?= h($_hc['image']) ?>" alt="" loading="lazy" style="display:block;width:100%;aspect-ratio:16/9;object-fit:cover;">
        <?php endif; ?>
        <span style="display:block;padding:1rem 1.1rem 1.2rem;">
          <strong style="display:block;font-size:1.1rem;margin:0 0 .75rem;"><?= h(campaign_title($_hc, $lang)) ?></strong>
          <?= campaign_progress_html($_hc, (float) $_hc['raised'], $lang, true) ?>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php
    return;
endif;

$campaign     = $ctx['campaign'];
$campaign_url = $ctx['campaign_url'];
$pick = fn(string $k) => $lang === 'bg' ? (string) ($campaign[$k] ?? '') : ((string) ($campaign[$k . '_en'] ?? '') ?: (string) ($campaign[$k] ?? ''));
$title = $pick('title');
if ($campaign_url === '' || $title === '') return;
$cta = $pick('cta') ?: ($lang === 'bg' ? 'Подкрепи →' : 'Support →');
?>
<section class="section section--warm">
  <div class="container">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:2.5rem;align-items:center;" class="campaign-block-grid">
      <?php if (!empty($campaign['image'])): ?>
      <div style="border-radius:8px;overflow:hidden;aspect-ratio:4/3;">
        <span class="om-img-wrap" data-cms-field="image" data-cms-section="campaign">
          <img src="<?= h($campaign['image']) ?>" alt="<?= h($title) ?>" loading="lazy" style="width:100%;height:100%;object-fit:cover;">
          <?php if ($show_admin): ?><span class="om-img-overlay">📷 Replace</span><?php endif; ?>
        </span>
      </div>
      <?php endif; ?>
      <div style="display:flex;flex-direction:column;gap:1.5rem;">
        <span style="font-size:.75rem;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--amber);"><?= te('home.campaign.label', 'Кампания', 'Campaign', $lang) ?></span>
        <h2 style="margin:0;" data-cms-field="title" data-cms-section="campaign" data-cms-type="text"
            data-cms-bg="<?= h($campaign['title'] ?? '') ?>" data-cms-en="<?= h($campaign['title_en'] ?? '') ?>"><?= h($title) ?></h2>
        <p style="color:var(--text-muted);line-height:1.7;margin:0;" data-cms-field="text" data-cms-section="campaign" data-cms-type="text"
           data-cms-bg="<?= h($campaign['text'] ?? '') ?>" data-cms-en="<?= h($campaign['text_en'] ?? '') ?>"><?= h($pick('text')) ?></p>
        <div>
          <a href="<?= h($campaign_url) ?>" target="_blank" rel="noopener noreferrer" class="btn btn--campaign"
             data-cms-field="cta" data-cms-section="campaign" data-cms-type="text"
             data-cms-bg="<?= h($campaign['cta'] ?? 'Подкрепи →') ?>" data-cms-en="<?= h($campaign['cta_en'] ?? 'Support →') ?>"><?= h($cta) ?></a>
        </div>
      </div>
    </div>
  </div>
</section>
