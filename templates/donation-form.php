<?php
/**
 * The one donation form (→ donation/checkout.php), in the donor's language.
 * Used by the donation page (donation/index.php, /en/donation/ wraps it) —
 * the only place a donor fills it in. Expects $lang in scope.
 *
 * After a rejected submission donation/checkout.php sends the donor back to
 * donation_path('form'); the reasons are shown inside the form (announced and
 * focused) and what they typed is filled back in.
 *
 * With open campaigns the form starts with them: the donor ticks one or more,
 * an amount each (campaign_pick[], campaign_amount[<slug>]), and — unless
 * Admin → Кампании turns general donations off — „Обща подкрепа“ (general_pick,
 * amount, donation_recipient). One payment covers them all
 * (donation_lines_from_post()). Without an open campaign it is one general
 * donation; a site that lists more than one recipient in its own extensions
 * file gets a choice of recipient (templates/donation-recipients.php).
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/DSKBankPayment.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/IRISPayment.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/donation.php';

// [icon, name, hint] — name and hint are HTML: editable on the page in Edit mode (te()).
$_donation_pay_methods = [];
if (DSKBankPayment::isEnabled()) {
    $_donation_pay_methods['card'] = ['💳',
        te('donation.pay.card', 'Плащане с карта', 'Card payment', $lang),
        te('donation.pay.card_hint', 'Visa / Mastercard през DSK Bank', 'Visa / Mastercard via DSK Bank', $lang)];
}
if (IRISPayment::isEnabled()) {
    $_donation_pay_methods['iris'] = ['🏦',
        te('donation.pay.iris', 'Банков превод (Pay by Bank)', 'Bank transfer (Pay by Bank)', $lang),
        te('donation.pay.iris_hint', 'Директно от сметката ви през IRIS', 'Directly from your bank account via IRIS', $lang)];
}
// After a rejected submission: the reasons (shown inside the form) and what the donor typed.
$_don      = donation_form_state();
$_don_old  = $_don['old'];
$_don_val  = static fn (string $f): string => h($_don_old[$f] ?? '');
$_don_company = ($_don_old['donor_type'] ?? '') === 'company';
// From a campaign's „Дари“ button (?campaign=<slug>): that campaign is ticked
// and its amount box focused. A campaign that has ended gets a notice instead.
$_don_campaign = donation_campaign_from_request(['campaign' => $_GET['campaign'] ?? ''], $lang);

// What the donor can give to (donation_form_options()): the open campaigns,
// each ticked separately with its own amount, then — when Admin → Кампании
// allows general donations — „Обща подкрепа“ with its own amount and, on a site
// with several recipients, who gets it. Without an open campaign the form is
// the one general donation it always was.
$_don_opts      = donation_form_options();
$_don_campaigns = $_don_opts['campaigns'];
$_don_choices   = [];
if ($_don_campaigns) {
    // Ticked again after a rejected submission (an older form's single campaign too), else from the button.
    $_don_ticked = (array) ($_don_old['campaign_pick'] ?? []);
    if (!$_don_ticked && ($_legacy = donation_campaign_slug_from_post($_don_old)) !== '') $_don_ticked = [$_legacy];
    $_don_from_button = !$_don['errors'] && $_don_campaign['campaign'] ? $_don_campaign['campaign']['slug'] : null;
    if ($_don_from_button !== null) $_don_ticked = [$_don_from_button];
    $_don_amounts = (array) ($_don_old['campaign_amount'] ?? []);
    if (isset($_legacy) && $_legacy !== '' && !$_don_amounts) $_don_amounts[$_legacy] = $_don_old['amount'] ?? '';
    foreach ($_don_campaigns as $_c) {
        $_ex = campaign_excerpt($_c, $lang, 110);
        $_don_choices[] = [
            'key' => 'c-' . $_c['slug'], 'general' => false,
            'pick_name' => 'campaign_pick[]', 'pick_value' => $_c['slug'],
            'amount_name' => 'campaign_amount[' . $_c['slug'] . ']',
            'ticked' => in_array($_c['slug'], $_don_ticked, true),
            'focus'  => $_c['slug'] === $_don_from_button,
            'amount' => is_scalar($_don_amounts[$_c['slug']] ?? null) ? (string) $_don_amounts[$_c['slug']] : '',
            'title_html' => h(campaign_title($_c, $lang)), 'title_text' => campaign_title($_c, $lang),
            'excerpt_html' => h($_ex), 'more_url' => campaign_path($_c, $lang),
        ];
    }
    if ($_don_opts['general']) {
        $_site = $lang === 'en' ? SITE_NAME_EN : SITE_NAME_BG;
        $_don_choices[] = [
            'key' => 'general', 'general' => true,
            'pick_name' => 'general_pick', 'pick_value' => '1', 'amount_name' => 'amount',
            'ticked' => !empty($_don_old['general_pick']), 'focus' => false,
            'amount' => (string) ($_don_old['amount'] ?? ''),
            'title_html' => te('donation.general.title', 'Обща подкрепа за организацията', 'General support for the organisation', $lang),
            'title_text' => t_or('donation.general.title', 'Обща подкрепа за организацията', 'General support for the organisation', $lang),
            'excerpt_html' => te('donation.general.hint', 'За цялата дейност на {site}, не за определена кампания.', 'For all the work of {site}, not one particular campaign.', $lang, ['site' => $_site]),
            'more_url' => '',
        ];
    }
}
$_donation_pay_default = isset($_donation_pay_methods[$_don_old['payment_method'] ?? ''])
    ? $_don_old['payment_method']
    : array_key_first($_donation_pay_methods);
?>
<style>@media(max-width:640px){.company-fields-grid{grid-template-columns:1fr!important;}}</style>
<?php /* color: the form sits in a teal section whose white text would otherwise make its headings invisible. */ ?>
<form method="POST" action="/donation/checkout.php" id="donationForm"
      style="max-width:520px;margin:0 auto;background:#fff;color:var(--text,#1a1916);padding:2rem;border-radius:var(--radius-lg);">
  <?= csrf_field() ?>
  <input type="hidden" name="_lang" value="<?= h($lang) ?>">
  <?php if ($_don_campaign['notice'] !== ''): ?>
  <p role="status" style="margin:0 0 1.25rem;padding:.8rem 1rem;border:2px solid #b7791f;border-radius:var(--radius);background:#fff8e6;color:#744210;font-size:.95rem;">
    <?= h($_don_campaign['notice']) ?>
  </p>
  <?php endif; ?>

  <?php if ($_don['errors']): ?>
  <div id="donationErrors" role="alert" tabindex="-1"
       style="margin:0 0 1.25rem;padding:.9rem 1.1rem;border:2px solid #c0392b;border-radius:var(--radius);background:#fdf0ef;color:#a93226;font-size:.9rem;">
    <p style="margin:0 0 .4rem;font-weight:700;">
      <span aria-hidden="true">⚠ </span><?= te('donation.err.title', 'Дарението не е изпратено. Моля, поправете:', 'Your donation was not sent. Please fix the following:', $lang) ?>
    </p>
    <ul style="margin:0;padding-left:1.25rem;">
      <?php foreach ($_don['errors'] as $_e): ?>
      <li><?= h($_e) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <script>document.getElementById('donationErrors').focus();</script>
  <?php endif; ?>

  <?php if (!$_don_campaigns): /* No open campaign (or the module is off): one general donation, as always. */ ?>
  <input type="hidden" name="general_pick" value="1">
  <?php $_dr_selected = $_don_old['donation_recipient'] ?? null; require $_SERVER['DOCUMENT_ROOT'] . '/templates/donation-recipients.php'; ?>
  <div class="form-group">
    <label for="donAmount" style="font-weight:600;font-size:.875rem;">
      <?= te('donation.amount', 'Сума', 'Amount', $lang) ?> (€) *
    </label>
    <div style="position:relative;">
      <input type="number" id="donAmount" name="amount" min="1" max="50000" step="1" required
             value="<?= $_don_val('amount') ?>"
             placeholder="<?= h(t_or('donation.amount_ph', 'напр. 20', 'e.g. 20')) ?>"
             style="width:100%;box-sizing:border-box;padding-right:2.5rem;">
      <span aria-hidden="true" style="position:absolute;right:.85rem;top:50%;transform:translateY(-50%);font-weight:600;color:var(--text-muted);pointer-events:none;">€</span>
    </div>
  </div>
  <?php else: /* Campaigns first: tick one or more, an amount each; then (if allowed) general support. */ ?>
  <fieldset id="donChoices" style="border:none;padding:0;margin:0 0 1.5rem;min-width:0;">
    <legend style="font-weight:700;font-size:1rem;display:block;margin-bottom:.25rem;padding:0;">
      <?= te('donation.campaigns.legend', 'За какво даряваш', 'What you are giving to', $lang) ?>
    </legend>
    <p style="margin:0 0 .75rem;font-size:.85rem;color:var(--text-muted);">
      <?= te('donation.campaigns.hint', 'Можеш да избереш няколко кампании — всяка със своя сума. Плащаш веднъж.', 'You can pick several campaigns, each with its own amount. You pay once.', $lang) ?>
    </p>
    <div style="display:grid;gap:.6rem;">
    <?php foreach ($_don_choices as $_ch):
        $_ch_id  = 'donC-' . $_ch['key'];
        $_ch_box = $_ch_id . '-amount'; ?>
      <div style="border:2px solid var(--border);border-radius:var(--radius);padding:.75rem .85rem;">
        <label for="<?= h($_ch_id) ?>" style="display:flex;gap:.65rem;align-items:flex-start;cursor:pointer;min-height:44px;text-transform:none;letter-spacing:normal;font-weight:400;">
          <input type="checkbox" id="<?= h($_ch_id) ?>" name="<?= h($_ch['pick_name']) ?>" value="<?= h($_ch['pick_value']) ?>"
                 data-don-pick aria-controls="<?= h($_ch_box) ?>" <?= $_ch['ticked'] ? 'checked' : '' ?>
                 style="flex:none;width:1.3rem;height:1.3rem;margin:.1rem 0 0;accent-color:var(--teal);">
          <span style="min-width:0;">
            <strong style="display:block;font-size:.95rem;"><?= $_ch['title_html'] ?></strong>
            <?php if ($_ch['excerpt_html'] !== ''): ?>
            <span style="display:block;font-size:.85rem;color:var(--text-muted);margin-top:.15rem;"><?= $_ch['excerpt_html'] ?></span>
            <?php endif; ?>
          </span>
        </label>
        <?php if ($_ch['more_url'] !== ''): ?>
        <p style="margin:.25rem 0 0 1.95rem;font-size:.85rem;">
          <a href="<?= h($_ch['more_url']) ?>" target="_blank" rel="noopener" style="display:inline-block;padding:.6rem 0;"><?= te('donation.recipient_more', 'Научете повече', 'Learn more', $lang) ?><span style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;"> — <?= h($_ch['title_text']) ?> (<?= h(t_or('donation.new_tab', 'отваря се в нов прозорец', 'opens in a new tab', $lang)) ?>)</span></a>
        </p>
        <?php endif; ?>
        <div id="<?= h($_ch_box) ?>" data-don-box style="margin:.5rem 0 0 1.95rem;">
          <label for="<?= h($_ch_id . '-sum') ?>" style="display:block;font-weight:600;font-size:.85rem;margin-bottom:.25rem;">
            <?= $_ch['general'] ? te('donation.amount', 'Сума', 'Amount', $lang) : te('donation.campaigns.amount', 'Сума за тази кампания', 'Amount for this campaign', $lang) ?> (€)
          </label>
          <div style="position:relative;max-width:14rem;">
            <input type="number" id="<?= h($_ch_id . '-sum') ?>" name="<?= h($_ch['amount_name']) ?>" min="1" max="50000" step="1" inputmode="numeric"
                   value="<?= h($_ch['amount']) ?>" data-don-sum <?= $_ch['focus'] ? 'autofocus' : '' ?>
                   placeholder="<?= h(t_or('donation.amount_ph', 'напр. 20', 'e.g. 20')) ?>"
                   style="width:100%;box-sizing:border-box;padding-right:2.5rem;min-height:44px;">
            <span aria-hidden="true" style="position:absolute;right:.85rem;top:50%;transform:translateY(-50%);font-weight:600;color:var(--text-muted);pointer-events:none;">€</span>
          </div>
          <?php if ($_ch['general']): ?>
          <div style="margin-top:.75rem;">
            <?php $_dr_selected = $_don_old['donation_recipient'] ?? null; require $_SERVER['DOCUMENT_ROOT'] . '/templates/donation-recipients.php'; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
    <p id="donTotal" role="status" aria-live="polite" data-tpl="<?= h(t_or('donation.total', 'Общо: {total} €', 'Total: {total} €', $lang)) ?>"
       style="margin:.75rem 0 0;font-weight:700;font-size:1rem;min-height:1.5em;"></p>
  </fieldset>
  <script>
  (function () {
      var form  = document.getElementById('donationForm');
      var picks = form.querySelectorAll('[data-don-pick]');
      var out   = document.getElementById('donTotal');
      var fmt   = new Intl.NumberFormat(<?= json_encode($lang === 'en' ? 'en-GB' : 'bg-BG') ?>, { maximumFractionDigits: 2 });
      function sync(e) {
          var total = 0;
          picks.forEach(function (cb) {
              var box = document.getElementById(cb.getAttribute('aria-controls'));
              var sum = box.querySelector('[data-don-sum]');
              // An unticked choice is hidden and left out of the form (its amount is not sent or checked).
              box.style.display = cb.checked ? '' : 'none';
              box.querySelectorAll('input').forEach(function (i) { i.disabled = !cb.checked; });
              sum.required = cb.checked;
              var v = parseFloat(sum.value);
              if (cb.checked && v > 0) total += v;
              if (e && e.target === cb && cb.checked) sum.focus();
          });
          out.textContent = total > 0 ? out.getAttribute('data-tpl').replace('{total}', fmt.format(total)) : '';
      }
      form.addEventListener('change', sync);
      form.addEventListener('input', sync);
      sync();
  })();
  </script>
  <?php endif; ?>

  <div class="form-group">
    <label for="donName" style="font-weight:600;font-size:.875rem;">
      <?= te('donation.name', 'Вашите имена', 'Your name', $lang) ?> *
    </label>
    <input type="text" id="donName" name="donor_name" required autocomplete="name"
           value="<?= $_don_val('donor_name') ?>" style="width:100%;box-sizing:border-box;">
  </div>
  <div class="form-group">
    <label for="donEmail" style="font-weight:600;font-size:.875rem;">
      <?= te('donation.email', 'Имейл', 'Email', $lang) ?> *
    </label>
    <input type="email" id="donEmail" name="donor_email" required autocomplete="email"
           value="<?= $_don_val('donor_email') ?>" style="width:100%;box-sizing:border-box;">
  </div>
  <div class="form-group">
    <label for="donMessage" style="font-weight:600;font-size:.875rem;">
      <?= te('donation.message', 'Съобщение или посвещение (по желание)', 'Message or dedication (optional)', $lang) ?>
    </label>
    <textarea id="donMessage" name="donation_message" rows="3"
              style="width:100%;box-sizing:border-box;padding:.6rem .75rem;border:1px solid var(--border);border-radius:var(--radius);font-family:var(--font-body);font-size:.95rem;resize:vertical;"><?= $_don_val('donation_message') ?></textarea>
  </div>


  <!-- Donor type -->
  <fieldset style="border:none;padding:0;margin:0 0 1.25rem;">
    <legend style="font-weight:600;font-size:.875rem;display:block;margin-bottom:.5rem;padding:0;">
      <?= te('donation.donor_type', 'Вид дарител', 'Donor type', $lang) ?>
    </legend>
    <div style="display:flex;gap:1.25rem;flex-wrap:wrap;">
      <label style="display:flex;align-items:center;gap:.5rem;cursor:pointer;font-size:.9rem;min-height:44px;">
        <input type="radio" name="donor_type" value="individual" <?= $_don_company ? '' : 'checked' ?>
               aria-controls="donorCompanyFields"
               onchange="toggleDonorCompany(false)" style="accent-color:var(--teal);">
        <?= te('donation.individual', 'Физическо лице', 'Individual', $lang) ?>
      </label>
      <label style="display:flex;align-items:center;gap:.5rem;cursor:pointer;font-size:.9rem;min-height:44px;">
        <input type="radio" name="donor_type" value="company" <?= $_don_company ? 'checked' : '' ?>
               aria-controls="donorCompanyFields"
               onchange="toggleDonorCompany(true)" style="accent-color:var(--teal);">
        <?= te('donation.company', 'Юридическо лице (фирма)', 'Legal entity (company)', $lang) ?>
      </label>
    </div>
  </fieldset>

  <!-- Company fields (shown only for legal entities) -->
  <div id="donorCompanyFields" style="<?= $_don_company ? '' : 'display:none;' ?>">
    <div class="form-group">
      <label for="donCompany" style="font-weight:600;font-size:.875rem;">
        <?= te('donation.company_name', 'Наименование на фирмата', 'Company name', $lang) ?> *
      </label>
      <input type="text" id="donCompany" name="invoice_company" autocomplete="organization"
             value="<?= $_don_val('invoice_company') ?>" style="width:100%;box-sizing:border-box;">
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;" class="company-fields-grid">
      <div class="form-group" style="margin-bottom:0;">
        <label for="donEik" style="font-weight:600;font-size:.875rem;">
          <?= te('donation.eik', 'ЕИК / Булстат', 'Company ID (EIK)', $lang) ?> *
        </label>
        <input type="text" id="donEik" name="invoice_eik"
               value="<?= $_don_val('invoice_eik') ?>" style="width:100%;box-sizing:border-box;">
      </div>
      <div class="form-group" style="margin-bottom:0;">
        <label for="donVat" style="font-weight:600;font-size:.875rem;">
          <?= te('donation.vat', 'ДДС номер', 'VAT number', $lang) ?>
          <span style="font-weight:400;opacity:.7;">(<?= te('donation.if_applicable', 'ако е приложимо', 'if applicable', $lang) ?>)</span>
        </label>
        <input type="text" id="donVat" name="invoice_vat"
               value="<?= $_don_val('invoice_vat') ?>" style="width:100%;box-sizing:border-box;">
      </div>
    </div>
  </div>

  <?php if (module_enabled_with_needs('newsletter')): ?>
  <!-- Newsletter opt-in: ticking signs the donor up once the payment goes through -->
  <div style="margin:0 0 1.25rem;">
    <?php
      // Editable in Edit mode, like every other text on the donation page.
      $nl_heading_html = te('donation.newsletter_optin', 'Искам да получавам новини от {name}.', 'Send me news from {name}.',
                            $lang, ['name' => $lang === 'en' ? SITE_NAME_EN : SITE_NAME_BG]);
      require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/newsletter.php';
      $nl_checked = newsletter_topics_from_post($_don_old);
      $nl_optin   = !empty($_don_old['nl_optin']);   // the one box when the site has fewer than two topics
      require $_SERVER['DOCUMENT_ROOT'] . '/templates/newsletter-topics.php';
    ?>
  </div>
  <?php endif; ?>

  <!-- Payment method -->
  <fieldset style="border:none;padding:0;margin:0 0 1.5rem;">
    <legend style="font-weight:600;font-size:.875rem;display:block;margin-bottom:.5rem;padding:0;">
      <?= te('donation.pay.legend', 'Начин на плащане', 'Payment method', $lang) ?>
    </legend>
    <?php if (empty($_donation_pay_methods)): ?>
    <p style="padding:.85rem 1rem;border:2px solid var(--border);border-radius:var(--radius);color:#c0392b;font-size:.9rem;">
      <span aria-hidden="true">⚠ </span><?= te('donation.pay.unavailable', 'Онлайн плащането не е налично в момента. Моля свържете се с нас.', 'Online payment is not available right now. Please get in touch with us.', $lang) ?>
    </p>
    <?php endif; ?>
    <div style="display:flex;flex-direction:column;gap:.6rem;">
      <?php foreach ($_donation_pay_methods as $_pm => $_info): ?>
      <label style="display:flex;align-items:center;gap:.65rem;padding:.75rem 1rem;border:2px solid var(--border);border-radius:var(--radius);cursor:pointer;font-size:.9rem;">
        <input type="radio" name="payment_method" value="<?= h($_pm) ?>" <?= $_pm === $_donation_pay_default ? 'checked' : '' ?>
               style="width:1.05rem;height:1.05rem;accent-color:var(--teal);">
        <span aria-hidden="true" style="font-size:1.2rem;line-height:1;"><?= $_info[0] ?></span>
        <span>
          <span style="display:block;font-weight:600;"><?= $_info[1] ?></span>
          <span style="display:block;font-size:.8rem;color:var(--text-muted);"><?= $_info[2] ?></span>
        </span>
      </label>
      <?php endforeach; ?>
    </div>
  </fieldset>

  <button type="submit" class="btn btn--primary" style="width:100%;justify-content:center;margin-top:1rem;">
    <?= te('donation.submit', 'Дари сега', 'Donate now', $lang) ?>
  </button>

  <script>
  function toggleDonorCompany(show) {
      document.getElementById('donorCompanyFields').style.display = show ? '' : 'none';
  }
  </script>
</form>
