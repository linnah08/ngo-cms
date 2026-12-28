<?php
/* What the donor can give to, as tiles above the donation form: one per open
 * campaign (photo, title, a short summary, progress) and, while general
 * donations are on, a smaller „Обща подкрепа“ tile. One or more are ticked, an
 * amount each.
 *
 * Included by templates/donation-form.php when a campaign is open. Every input
 * carries form="donationForm", so the tiles post with the form below them
 * (donation_lines_from_post()). The script in donation-form.php shows a tile's
 * amount box when it is ticked, keeps the total and the summary current, and
 * takes the donor from the „Дари сега“ button under an amount down to the form.
 *
 * Vars: $lang, $_don_choices, $_don_old, $_don_sr_only.
 * Layout-critical styles are inline — main.css may be stale-cached.
 */
$_dt_label = 'text-transform:none;letter-spacing:normal;color:var(--text,#1a1916);';
?>
<section class="section section--grey" style="padding-top:0;padding-bottom:2.5rem;" aria-labelledby="donChoicesLegend">
  <div class="container">
    <fieldset id="donChoices" style="border:none;padding:0;margin:0;min-width:0;">
      <legend id="donChoicesLegend" style="display:block;font-size:1.35rem;font-weight:600;margin:0 0 .3rem;padding:0;">
        <?= te('donation.campaigns.legend', 'За какво даряваш', 'What you are giving to', $lang) ?>
      </legend>
      <p style="margin:0 0 1.25rem;color:var(--text-muted);">
        <?= te('donation.campaigns.hint', 'Можеш да избереш няколко кампании — всяка със своя сума. Плащаш веднъж.', 'You can pick several campaigns, each with its own amount. You pay once.', $lang) ?>
      </p>

      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,270px),1fr));gap:1.5rem;align-items:start;">
      <?php foreach ($_don_choices as $_ch):
          $_ch_id  = 'donC-' . $_ch['key'];
          $_ch_box = $_ch_id . '-amount'; ?>
        <div data-don-tile<?= $_ch['general'] ? '' : cms_admin(['Кампании', '/admin/campaigns.php?edit=' . (int) $_ch['id']]) /* its texts are the campaign's own */ ?> style="position:relative;display:flex;flex-direction:column;min-width:0;color:var(--text,#1a1916);background:<?= $_ch['general'] ? '#eef6f8' : '#fff' ?>;border:2px solid #cfd8d5;border-radius:var(--radius-lg,12px);overflow:hidden;">
          <span data-don-badge aria-hidden="true" style="display:none;position:absolute;top:.6rem;right:.6rem;z-index:1;padding:.15rem .65rem;border-radius:999px;background:var(--teal,#0387A5);color:#fff;font-size:.8rem;font-weight:600;">✓ <?= te('donation.tile.picked', 'Избрано', 'Selected', $lang) ?></span>

          <label for="<?= h($_ch_id) ?>" style="display:flex;flex-direction:column;cursor:pointer;margin:0;font-weight:400;<?= $_dt_label ?>">
            <?php if ($_ch['image'] !== ''): ?>
            <img src="<?= h($_ch['image']) ?>" alt="" loading="lazy" style="display:block;width:100%;aspect-ratio:16/9;object-fit:cover;">
            <?php elseif ($_ch['general']): ?>
            <span aria-hidden="true" style="display:block;padding:1rem 1.1rem 0;font-size:2rem;line-height:1;color:var(--teal,#0387A5);">♡</span>
            <?php endif; ?>
            <span style="display:flex;flex-direction:column;gap:.65rem;padding:1rem 1.1rem .25rem;">
              <?php /* Without a photo or a heart above it, the title leaves room for the „✓ Избрано“ badge. */ ?>
              <strong style="display:block;font-size:1.1rem;line-height:1.35;<?= $_ch['image'] === '' && !$_ch['general'] ? 'padding-right:5.5rem;' : '' ?>"><?= $_ch['title_html'] ?></strong>
              <?php if ($_ch['excerpt_html'] !== ''): ?>
              <span style="display:block;font-size:.95rem;line-height:1.55;color:var(--text-muted);"><?= $_ch['excerpt_html'] ?></span>
              <?php endif; ?>
              <?php if ($_ch['progress_html'] !== ''): ?>
              <span style="display:block;"><?= $_ch['progress_html'] ?></span>
              <?php endif; ?>
              <span style="display:flex;align-items:center;gap:.6rem;min-height:44px;font-weight:600;color:var(--teal,#0387A5);">
                <input type="checkbox" form="donationForm" id="<?= h($_ch_id) ?>" name="<?= h($_ch['pick_name']) ?>" value="<?= h($_ch['pick_value']) ?>"
                       data-don-pick aria-controls="<?= h($_ch_box) ?>" <?= $_ch['ticked'] ? 'checked' : '' ?>
                       style="flex:none;width:1.3rem;height:1.3rem;margin:0;accent-color:var(--teal);">
                <span><?= $_ch['general']
                    ? te('donation.tile.pick_general', 'Дари за общата дейност', 'Give to our general work', $lang)
                    : te('donation.tile.pick', 'Дари за тази кампания', 'Give to this campaign', $lang) ?><?php if (!$_ch['general']): ?><span style="<?= $_don_sr_only ?>">: <?= h($_ch['title_text']) ?></span><?php endif; ?></span>
              </span>
            </span>
          </label>

          <div id="<?= h($_ch_box) ?>" data-don-box style="padding:.25rem 1.1rem .75rem;">
            <label for="<?= h($_ch_id . '-sum') ?>" style="display:block;font-weight:600;font-size:.85rem;margin-bottom:.25rem;<?= $_dt_label ?>">
              <?= $_ch['general'] ? te('donation.amount', 'Сума', 'Amount', $lang) : te('donation.campaigns.amount', 'Сума за тази кампания', 'Amount for this campaign', $lang) ?> (€)
            </label>
            <div style="position:relative;max-width:14rem;">
              <input type="number" form="donationForm" id="<?= h($_ch_id . '-sum') ?>" name="<?= h($_ch['amount_name']) ?>" min="1" max="50000" step="1" inputmode="numeric"
                     value="<?= h($_ch['amount']) ?>" data-don-sum data-don-label="<?= h($_ch['title_text']) ?>" <?= $_ch['focus'] ? 'autofocus' : '' ?>
                     placeholder="<?= h(t_or('donation.amount_ph', 'напр. 20', 'e.g. 20')) ?>"
                     style="width:100%;box-sizing:border-box;padding-right:2.5rem;min-height:44px;">
              <span aria-hidden="true" style="position:absolute;right:.85rem;top:50%;transform:translateY(-50%);font-weight:600;color:var(--text-muted);pointer-events:none;">€</span>
            </div>
            <p id="<?= h($_ch_id . '-err') ?>" data-don-error role="alert" data-msg-min="<?= h($_ch['err_min']) ?>" style="display:none;margin:.4rem 0 0;color:#a93226;font-size:.9rem;font-weight:600;"></p>
            <?php if ($_ch['general']): ?>
            <div style="margin-top:.75rem;">
              <?php $_dr_selected = $_don_old['donation_recipient'] ?? null; $_dr_form = 'donationForm'; require $_SERVER['DOCUMENT_ROOT'] . '/templates/donation-recipients.php'; ?>
            </div>
            <?php endif; ?>
            <?php /* Leads down to the donor's details (the script in donation-form.php); the form is sent from there. */ ?>
            <button type="button" class="btn btn--primary" data-don-next style="display:flex;width:100%;justify-content:center;min-height:44px;margin-top:.85rem;">
              <span><?= te('donation.tile.next', 'Дари сега', 'Donate now', $lang) ?><span style="<?= $_don_sr_only ?>">: <?= h($_ch['title_text']) ?></span></span>
            </button>
          </div>

          <?php if ($_ch['more_url'] !== ''): ?>
          <p style="margin:0;padding:0 1.1rem .9rem;font-size:.9rem;">
            <a href="<?= h($_ch['more_url']) ?>" target="_blank" rel="noopener" style="display:inline-block;padding:.5rem 0;font-weight:600;color:var(--teal);"><?= te('donation.recipient_more', 'Научете повече', 'Learn more', $lang) ?><span style="<?= $_don_sr_only ?>"> — <?= h($_ch['title_text']) ?> (<?= h(t_or('donation.new_tab', 'отваря се в нов прозорец', 'opens in a new tab', $lang)) ?>)</span></a>
          </p>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      </div>

      <p id="donTotal" role="status" aria-live="polite" data-don-total style="margin:1.25rem 0 0;font-weight:700;font-size:1.1rem;min-height:1.5em;"></p>
    </fieldset>
  </div>
</section>
