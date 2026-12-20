<?php
/**
 * "Who should the donation go to?" — shown only when there is more than one
 * choice: the site's donation recipients (includes/site_extensions.php) and,
 * on the donation form only, the open campaigns. Expects $lang; optional
 * $_dr_selected (a recipient key or "campaign:<slug>"), $_dr_campaigns (open
 * campaigns, from donation_open_campaigns(); the shop checkout passes none —
 * it can't take a campaign donation) and $_dr_id (id prefix, for two forms on
 * a page). Posts `donation_recipient`. Each recipient's name and hint can be reworded on
 * the page in Edit mode; the site's file gives the default (te_key()).
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/site_extensions.php';
$_dr_campaigns = $_dr_campaigns ?? [];
if (count(donation_recipients()) + count($_dr_campaigns) < 2) { unset($_dr_campaigns); return; }
$_dr_campaign_values = array_map(fn ($c) => 'campaign:' . $c['slug'], $_dr_campaigns);
$_dr_selected = in_array($_dr_selected ?? null, $_dr_campaign_values, true) ? $_dr_selected : donation_recipient_clean($_dr_selected ?? null);
$_dr_id       = $_dr_id ?? 'donRecipient';
?>
<fieldset style="border:none;padding:0;margin:0 0 1.25rem;">
  <legend style="font-weight:600;font-size:.875rem;display:block;margin-bottom:.5rem;padding:0;">
    <?= te('donation.recipient', 'За кого е дарението', 'Who is the donation for', $lang) ?>
  </legend>
  <div style="display:grid;gap:.5rem;">
<?php foreach (donation_recipients() as $_dr_key => $_dr): ?>
<?php   $_dr_hint_en = $_dr['hint_en'] ?: $_dr['hint_bg']; ?>
<?php   $_dr_hint = $lang === 'en' ? $_dr_hint_en : $_dr['hint_bg']; ?>
<?php   $_dr_url  = $lang === 'en' ? $_dr['hint_url_en'] : $_dr['hint_url_bg']; ?>
    <label for="<?= h($_dr_id . '-' . $_dr_key) ?>" style="display:flex;gap:.6rem;align-items:flex-start;padding:.7rem .85rem;border:1px solid var(--border);border-radius:var(--radius);cursor:pointer;min-height:44px;">
      <input type="radio" id="<?= h($_dr_id . '-' . $_dr_key) ?>" name="donation_recipient" value="<?= h($_dr_key) ?>"
             <?= $_dr_key === $_dr_selected ? 'checked' : '' ?> style="accent-color:var(--teal);margin-top:.2rem;">
      <span>
        <strong style="display:block;font-size:.92rem;"><?= te_key(donation_recipient_wording_key($_dr_key, 'label'), $_dr['label_bg'], $_dr['label_en'], $lang) ?></strong>
<?php   if ($_dr_hint !== ''): ?>
        <span style="display:block;font-size:.85rem;color:var(--text-muted);text-transform:none;letter-spacing:normal;font-weight:400;margin-top:.15rem;"><?= te_key(donation_recipient_wording_key($_dr_key, 'hint'), $_dr['hint_bg'], $_dr_hint_en, $lang) ?>
<?php     if ($_dr_url !== ''): ?>
          <a href="<?= h($_dr_url) ?>" target="_blank" rel="noopener"><?= te('donation.recipient_more', 'Научете повече', 'Learn more', $lang) ?></a>
<?php     endif; ?>
        </span>
<?php   endif; ?>
      </span>
    </label>
<?php endforeach; ?>
<?php foreach ($_dr_campaigns as $_dr_c): ?>
<?php   $_dr_val = 'campaign:' . $_dr_c['slug']; $_dr_ex = campaign_excerpt($_dr_c, $lang, 110); ?>
    <label for="<?= h($_dr_id . '-c-' . $_dr_c['slug']) ?>" style="display:flex;gap:.6rem;align-items:flex-start;padding:.7rem .85rem;border:1px solid var(--border);border-radius:var(--radius);cursor:pointer;min-height:44px;">
      <input type="radio" id="<?= h($_dr_id . '-c-' . $_dr_c['slug']) ?>" name="donation_recipient" value="<?= h($_dr_val) ?>"
             <?= $_dr_val === $_dr_selected ? 'checked' : '' ?> style="accent-color:var(--teal);margin-top:.2rem;">
      <span>
        <strong style="display:block;font-size:.92rem;"><?= h(campaign_title($_dr_c, $lang)) ?></strong>
        <span style="display:block;font-size:.85rem;color:var(--text-muted);text-transform:none;letter-spacing:normal;font-weight:400;margin-top:.15rem;"><?= $_dr_ex !== '' ? h($_dr_ex) . ' ' : '' ?>
          <a href="<?= h(campaign_path($_dr_c, $lang)) ?>" target="_blank" rel="noopener"><?= te('donation.recipient_more', 'Научете повече', 'Learn more', $lang) ?></a>
        </span>
      </span>
    </label>
<?php endforeach; ?>
  </div>
</fieldset>
<?php unset($_dr_campaigns);
