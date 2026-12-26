<?php
/**
 * Admin → Кампании: every campaign in one list (filter by state, change the
 * state of several at once) and the form for one campaign (?edit=<id>, ?new=1):
 * title, text, photo, goal, end date, the expenses typed in by hand and the
 * expense types its volunteer expenses are sorted by.
 *
 * The older detailed campaign page (rewards, budget, FAQ) stays in
 * admin/campaign.php. Volunteer expenses are tagged with a campaign in
 * Admin → Разходи на доброволци.
 */
$page_title_admin = 'Кампании';
$active_nav       = 'campaigns';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/auth.php';
admin_require_admin();
module_admin_guard('campaign');
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaign_expense_types.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaign_bank_donations.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/site_extensions.php';   // donation recipients
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/donation.php';          // donation_general_allowed()

$page_head_extra = tinymce_script_tag();
$form_errors = [];
$form        = null;   // the campaign being edited (row or posted values)
$form_post   = [];     // everything posted, when the save was refused (for the site's own card)
$retention   = null;   // the kept-percentage form when it was refused: what was typed and why
$bd_errors   = [];     // the bank-transfer donation form: field => message
$bd_edit     = null;   // the hand-entered donation being changed (campaign_bank_donation_get())
$bd_values   = ['name' => '', 'amount' => '', 'date' => date('Y-m-d'), 'email' => '', 'note' => '',
                'type' => 'individual', 'eik' => '', 'mol' => '', 'public_name' => '', 'cert' => false];

// ── POST ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) { http_response_code(400); exit('Invalid token'); }
    $action = (string) ($_POST['action'] ?? '');
    $back   = '/admin/campaigns.php' . (in_array($_POST['return_status'] ?? '', array_keys(CAMPAIGN_STATUSES), true) ? '?status=' . $_POST['return_status'] : '');

    if ($action === 'bulk_status') {
        $status = (string) ($_POST['status'] ?? '');
        $n = campaigns_bulk_status((array) ($_POST['ids'] ?? []), $status);
        if ($n > 0) flash_set('success', $n === 1 ? '1 кампания е обновена.' : "$n кампании са обновени.");
        else        flash_set('error', 'Нищо не е променено — избери поне една кампания и състояние.');
        header('Location: ' . $back);
        exit;
    }

    // „Общи дарения“: may donors also give to the organisation in general, not only to a campaign?
    if ($action === 'general_donations') {
        setting_set('donations_allow_general', !empty($_POST['allow_general']) ? '1' : '0');
        flash_set('success', !empty($_POST['allow_general'])
            ? 'Запазено: дарителите могат да избират и обща подкрепа.'
            : 'Запазено: дарителите избират само между отворените кампании.');
        header('Location: ' . $back);
        exit;
    }

    // „Процент, който организацията задържа“: both fields are checked first, so one mistake never saves half the form.
    if ($action === 'retention') {
        $pct  = trim(is_string($_POST['retention_pct'] ?? null) ? $_POST['retention_pct'] : '');
        $from = trim(is_string($_POST['retention_from'] ?? null) ? $_POST['retention_from'] : '');
        $retention = ['pct' => $pct, 'from' => $from, 'pct_error' => campaign_retention_error($pct), 'from_error' => campaign_retention_from_error($from)];
        if ($retention['pct_error'] === null && $retention['from_error'] === null) {
            setting_set(CAMPAIGN_RETENTION_SETTING, (string) (int) $pct);
            setting_set(CAMPAIGN_RETENTION_FROM_SETTING, $from);
            flash_set('success', (int) $pct === 0 ? 'Запазено. Организацията не задържа процент: сумите се показват цели.'
                : 'Запазено. Организацията задържа ' . (int) $pct . '% от даренията' . ($from !== '' ? ' от ' . date('d.m.Y', strtotime($from)) . ' нататък. По-старите се броят изцяло.' : '.'));
            header('Location: ' . $back);
            exit;
        }
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0 && campaign_by_id($id)) {
            $blocker = campaign_delete_blocker($id);
            if ($blocker !== null) {
                flash_set('error', $blocker);
            } else {
                campaign_delete($id);
                flash_set('success', 'Кампанията е изтрита.');
            }
        }
        header('Location: ' . $back);
        exit;
    }

    // A donation that came by bank transfer, typed in from the bank statement.
    if ($action === 'bank_donation_add') {
        $cid = (int) ($_POST['campaign_id'] ?? 0);
        if (!campaign_by_id($cid)) { header('Location: /admin/campaigns.php'); exit; }
        $parsed = campaign_bank_donation_parse($_POST);
        if ($parsed['errors']) {
            $bd_errors = $parsed['errors'];
            $bd_values = $parsed['data'];
            $_GET['edit'] = $cid;   // show the campaign again, with the typed values and what to fix
        } else {
            $pdo     = get_pdo();
            $orderId = campaign_bank_donation_add($pdo, $cid, $parsed['data']);
            $msg     = 'Дарението от ' . $parsed['data']['name'] . ' (' . format_eur((float) $parsed['data']['amount']) . ') е добавено към кампанията.';
            if ($parsed['data']['cert']) {
                $why = campaign_bank_donation_issue_cert($pdo, $orderId);
                if ($why === null) {
                    $msg .= ' Сертификатът е създаден и чака подпис. Дарителят няма да получи имейл.';
                } else {
                    flash_set('error', 'Дарението е добавено, но сертификатът не беше създаден: ' . $why
                        . ' Създайте го с бутона на страницата на дарението.');
                }
            }
            flash_set('success', $msg);
            header('Location: /admin/campaigns.php?edit=' . $cid . '#bank-donations');
            exit;
        }
    }

    // Changes to a hand-entered donation. With a certificate, only email, note and the public name change.
    if ($action === 'bank_donation_update') {
        $cid   = (int) ($_POST['campaign_id'] ?? 0);
        $pdo   = get_pdo();
        $entry = $cid > 0 ? campaign_bank_donation_get($pdo, $cid, (int) ($_POST['order_id'] ?? 0)) : null;
        if ($entry === null) {
            flash_set('error', 'Това дарение не може да се промени оттук.');
            header('Location: /admin/campaigns.php' . ($cid > 0 && campaign_by_id($cid) ? '?edit=' . $cid . '#bank-donations' : ''));
            exit;
        }
        $parsed = campaign_bank_donation_parse(campaign_bank_donation_editable_post($entry, $_POST));
        if ($parsed['errors']) {
            $bd_errors = $parsed['errors'];
            $bd_values = $parsed['data'];
            $bd_edit   = $entry;
            $_GET['edit'] = $cid;
        } else {
            campaign_bank_donation_update($pdo, $cid, $entry['id'], $parsed['data']);
            $msg = 'Промените по дарението от ' . $parsed['data']['name'] . ' са запазени.';
            if ($entry['cert_number'] === null && $parsed['data']['cert']) {
                $why = campaign_bank_donation_issue_cert($pdo, $entry['id']);
                if ($why === null) {
                    $msg .= ' Сертификатът е създаден и чака подпис.';
                } else {
                    flash_set('error', 'Промените са запазени, но сертификатът не беше създаден: ' . $why
                        . ' Създайте го с бутона на страницата на дарението.');
                }
            }
            flash_set('success', $msg);
            header('Location: /admin/campaigns.php?edit=' . $cid . '#bank-donations');
            exit;
        }
    }

    if ($action === 'bank_donation_delete') {
        $cid = (int) ($_POST['campaign_id'] ?? 0);
        $why = campaign_bank_donation_delete(get_pdo(), $cid, (int) ($_POST['order_id'] ?? 0));
        flash_set($why === null ? 'success' : 'error', $why ?? 'Дарението е изтрито.');
        header('Location: /admin/campaigns.php' . ($cid > 0 ? '?edit=' . $cid . '#bank-donations' : ''));
        exit;
    }

    if ($action === 'save') {
        $id   = (int) ($_POST['id'] ?? 0) ?: null;
        $data = [
            'slug'     => (string) ($_POST['slug'] ?? ''),
            'title'    => (string) ($_POST['title'] ?? ''),
            'title_en' => (string) ($_POST['title_en'] ?? ''),
            'text'     => (string) ($_POST['text'] ?? ''),
            'text_en'  => (string) ($_POST['text_en'] ?? ''),
            'image'    => (string) ($_POST['image'] ?? ''),
            'goal_eur' => str_replace([',', ' '], ['.', ''], (string) ($_POST['goal_eur'] ?? '')),
            'end_date' => (string) ($_POST['end_date'] ?? ''),
            'status'   => (string) ($_POST['status'] ?? 'draft'),
            'recipient' => is_string($_POST['recipient'] ?? null) ? $_POST['recipient'] : '',
        ];
        $rows  = campaign_expense_rows_from_post($_POST);
        $types = campaign_expense_types_from_post($_POST);
        if ($id !== null && !campaign_by_id($id)) $id = null;
        try {
            // Check everything first, so nothing is half-saved. An expense row
            // picks a type by its key on the form: a type listed above (saved or
            // just added), or one of this campaign's removed types it already had.
            $saved_keys = [];
            foreach ($id !== null ? campaign_expense_types(get_pdo(), $id, true) : [] as $t) $saved_keys['t' . $t['id']] = $t['id'];
            $listed_keys = [];
            foreach (campaign_expense_types_clean($types) as $t) {
                if ($t['key'] !== '' && ($t['key'][0] === 'n' || isset($saved_keys[$t['key']]))) $listed_keys[$t['key']] = true;
            }
            campaign_expenses_clean($rows, $listed_keys + $saved_keys);
            $site_check  = site_campaign_extension('check');   // the site's own fields
            $site_values = $site_check !== null ? $site_check($_POST, $id, $data) : null;
            $id = campaign_save($data, $id);
            if (($site_save = site_campaign_extension('save')) !== null) $site_save($id, $site_values);
            $keep = [];
            foreach ($rows as $r) if (isset($saved_keys[$r['type']])) $keep[] = $saved_keys[$r['type']];
            $ids = campaign_expense_types_save(get_pdo(), $id, $types, $keep) + $saved_keys;
            foreach ($rows as &$r) $r['type_id'] = $ids[$r['type']] ?? null;
            unset($r);
            campaign_expenses_replace($id, $rows);
            flash_set('success', 'Кампанията е запазена.');
            header('Location: /admin/campaigns.php?edit=' . $id);
            exit;
        } catch (InvalidArgumentException $e) {
            $form_errors[] = $e->getMessage();
            $form = $data + ['id' => $id, 'expenses' => $rows, 'types' => $types];
            $form_post = $_POST;
        }
    }
}

// ── The form (?edit / ?new / a rejected save) ────────────────────────────────
if ($form === null && isset($_GET['edit'])) {
    $row = campaign_by_id((int) $_GET['edit']);
    if ($row) {
        $st = get_pdo()->prepare('SELECT expense_date AS date, label, label_en, amount, expense_type_id FROM campaign_expenses WHERE campaign_id = ? ORDER BY expense_date, id');
        $st->execute([(int) $row['id']]);
        $expenses = array_map(fn($e) => $e + ['type' => $e['expense_type_id'] !== null ? 't' . $e['expense_type_id'] : '',
                                              'old'  => $e['expense_type_id'] === null], $st->fetchAll(PDO::FETCH_ASSOC));
        $types = campaign_expense_types(get_pdo(), (int) $row['id']);
        $form = $row + ['expenses' => $expenses,
                        'types'    => array_map(fn($t) => $t + ['key' => 't' . $t['id']], $types)];
    }
}
if ($form === null && isset($_GET['new'])) {
    $form = ['id' => null, 'slug' => '', 'title' => '', 'title_en' => '', 'text' => '', 'text_en' => '', 'image' => '',
             'goal_eur' => '', 'end_date' => '', 'status' => 'draft', 'recipient' => '', 'expenses' => [], 'types' => []];
}

// ── The list ─────────────────────────────────────────────────────────────────
$f_status  = array_key_exists($_GET['status'] ?? '', CAMPAIGN_STATUSES) ? $_GET['status'] : '';
$campaigns = $form === null ? campaigns_all($f_status !== '' ? $f_status : null) : [];

$inp  = 'width:100%;box-sizing:border-box;padding:.5rem .6rem;border:1px solid #cbd5e1;border-radius:6px;font:inherit;';
$lbl  = 'display:block;font-weight:600;font-size:.9rem;margin:0 0 .3rem;';
$card = 'background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:1.25rem;margin:0 0 1.25rem;';

require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-header.php';
?>

<?php foreach (flash_get() as $_f): $_ok = $_f['type'] === 'success'; ?>
<div role="<?= $_ok ? 'status' : 'alert' ?>" style="padding:.85rem 1.1rem;border-radius:8px;margin:0 0 .75rem;font-size:.92rem;<?= $_ok ? 'background:#e6f4ea;border:1px solid #a8d5b0;color:#1b5e2a;' : 'background:#fdf0ef;border:2px solid #c0392b;color:#7a2318;' ?>"><?= $_ok ? '✓ ' : '⚠ ' ?><?= h($_f['message']) ?></div>
<?php endforeach; ?>

<?php if ($form !== null): // ══════════════════ THE FORM ══════════════════ ?>
<p style="margin:0 0 1rem;"><a href="/admin/campaigns.php">← Всички кампании</a></p>
<h1 style="margin:0 0 1rem;font-size:1.4rem;"><?= $form['id'] ? 'Кампания: ' . h($form['title']) : 'Нова кампания' ?></h1>

<?php if ($form_errors): ?>
<div role="alert" tabindex="-1" id="campaignErrors" style="margin:0 0 1rem;padding:.9rem 1.1rem;border:2px solid #c0392b;border-radius:8px;background:#fdf0ef;color:#a93226;">
  <strong>Кампанията не е запазена:</strong>
  <ul style="margin:.4rem 0 0;padding-left:1.25rem;"><?php foreach ($form_errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
</div>
<script>document.getElementById('campaignErrors').setAttribute('data-focus-when-ready', '');</script>
<?php endif; ?>

<form method="post" id="campaignForm">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= $form['id'] ? (int) $form['id'] : '' ?>">

  <div style="<?= $card ?>">
    <?php /* Each field is label / box / hint, and the three share rows across the grid (subgrid), so
             the boxes line up even when one label wraps onto two lines and its neighbours' don't. */
          $cell = 'display:grid;grid-template-rows:subgrid;grid-row:span 3;align-items:start;align-content:start;padding-bottom:1rem;'; ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:0 1rem;margin-bottom:-1rem;">
      <div style="<?= $cell ?>"><label for="title" style="<?= $lbl ?>">Заглавие (BG) <span style="font-weight:400;color:#64748b;">— задължително</span></label>
        <input id="title" name="title" required value="<?= h((string) $form['title']) ?>" style="<?= $inp ?>"></div>
      <div style="<?= $cell ?>"><label for="title_en" style="<?= $lbl ?>">Заглавие (EN) <span style="font-weight:400;color:#64748b;">— по желание</span></label>
        <input id="title_en" name="title_en" data-translate-from="title" value="<?= h((string) $form['title_en']) ?>" style="<?= $inp ?>"></div>
      <div style="<?= $cell ?>"><label for="slug" style="<?= $lbl ?>">Адрес на страницата</label>
        <div style="display:flex;align-items:center;gap:.25rem;"><span style="color:#64748b;white-space:nowrap;">/kampanii/</span>
        <input id="slug" name="slug" required pattern="[a-z0-9\-]{2,80}" value="<?= h((string) $form['slug']) ?>" style="<?= $inp ?>" aria-describedby="slugHelp"></div>
        <p id="slugHelp" style="margin:.3rem 0 0;font-size:.8rem;color:#64748b;">Попълва се сам от заглавието. Малки латински букви, цифри и тирета.</p></div>
      <div style="<?= $cell ?>"><label for="status" style="<?= $lbl ?>">Състояние</label>
        <select id="status" name="status" style="<?= $inp ?>">
          <?php foreach (CAMPAIGN_STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= $form['status'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
        </select>
        <p style="margin:.3rem 0 0;font-size:.8rem;color:#64748b;">„Чернова“ не се вижда на сайта. „Активна“ приема дарения. „Завършена“ се вижда, но без бутон „Дари“.</p></div>
      <div style="<?= $cell ?>"><label for="goal_eur" style="<?= $lbl ?>">Цел (€)</label>
        <input id="goal_eur" name="goal_eur" required inputmode="decimal" value="<?= h((string) $form['goal_eur']) ?>" style="<?= $inp ?>"></div>
      <div style="<?= $cell ?>"><label for="end_date" style="<?= $lbl ?>">Крайна дата <span style="font-weight:400;color:#64748b;">— по желание</span></label>
        <input id="end_date" type="date" name="end_date" value="<?= h((string) $form['end_date']) ?>" style="<?= $inp ?>">
        <p style="margin:.3rem 0 0;font-size:.8rem;color:#64748b;">След тази дата кампанията спира да приема дарения.</p></div>
      <?php if (donation_recipients_choosable()): $_rec = campaign_recipient($form); ?>
      <div style="<?= $cell ?>"><label for="recipient" style="<?= $lbl ?>">Получател на даренията</label>
        <select id="recipient" name="recipient" style="<?= $inp ?>" aria-describedby="recipientHelp">
          <?php foreach (donation_recipient_keys() as $_rk): ?><option value="<?= h($_rk) ?>"<?= $_rk === $_rec ? ' selected' : '' ?>><?= h(donation_recipient_order_label($_rk)) ?></option><?php endforeach; ?>
        </select>
        <p id="recipientHelp" style="margin:.3rem 0 0;font-size:.8rem;color:#64748b;">Даренията за кампанията се водят на него — в сертификатите и в отчетите.</p></div>
      <?php endif; ?>
    </div>
  </div>

  <?= site_campaign_form($form, $form_post) ?>

  <div style="<?= $card ?>">
    <label style="<?= $lbl ?>" for="image">Снимка <span style="font-weight:400;color:#64748b;">— по желание</span></label>
    <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;">
      <input id="image" name="image" value="<?= h((string) $form['image']) ?>" style="<?= $inp ?>flex:1 1 16rem;" readonly>
      <button type="button" class="btn btn--outline" onclick="openMediaPicker(function (p) { document.getElementById('image').value = p; })">Избери от библиотека</button>
      <button type="button" class="btn-link" onclick="document.getElementById('image').value = ''">Махни снимката</button>
    </div>
  </div>

  <div style="<?= $card ?>">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:1rem;">
      <div><label for="text" style="<?= $lbl ?>">Текст (BG)</label>
        <textarea id="text" name="text" rows="8" style="<?= $inp ?>"><?= h((string) $form['text']) ?></textarea></div>
      <div><label for="text_en" style="<?= $lbl ?>">Текст (EN)</label>
        <textarea id="text_en" name="text_en" rows="8" data-translate-from="text" style="<?= $inp ?>"><?= h((string) $form['text_en']) ?></textarea></div>
    </div>
  </div>

  <?php
    // The types, each with its key on this form: an expense row picks one by key, also one added on the page and not saved yet.
    $trows = [];
    foreach ($form['types'] ?: [['id' => 0, 'label' => '', 'label_en' => '']] as $i => $t) {
        $trows[] = $t + ['key' => ''];
        if ($trows[$i]['key'] === '') $trows[$i]['key'] = (int) ($t['id'] ?? 0) > 0 ? 't' . (int) $t['id'] : 'n' . $i;
    }
    // Removed types keep their name on the rows that already have them.
    $removed_types = [];
    foreach ($form['id'] ? campaign_expense_types(get_pdo(), (int) $form['id'], true) : [] as $t) {
        if ($t['removed']) $removed_types['t' . $t['id']] = $t['label'] . ' (махнат)';
    }
  ?>
  <div style="<?= $card ?>">
    <h2 style="margin:0 0 .3rem;font-size:1.05rem;">Разходи, въведени ръчно</h2>
    <p id="expHelp" style="margin:0 0 1rem;font-size:.85rem;color:#64748b;">Показват се в „Виж разходите“ на страницата на кампанията, заедно с възстановените разходи на доброволци, отбелязани с тази кампания. Изберете вид за всеки разход — списъкът идва от „Видове разходи“ по-долу. „За какво“ е по желание. Празните редове не се запазват.</p>
    <div id="expRows">
      <?php $rows = $form['expenses'] ?: [['date' => '', 'label' => '', 'label_en' => '', 'amount' => '', 'type' => '', 'old' => false]];
      foreach ($rows as $i => $r): $uid = 'exp' . $i; $rtype = (string) ($r['type'] ?? ''); $missing = $rtype === '' && !empty($r['old']); ?>
      <div class="exp-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,150px),1fr));gap:.5rem;align-items:start;padding:.6rem 0;border-bottom:1px solid #f1f5f9;">
        <input type="hidden" name="exp_old[]" value="<?= !empty($r['old']) ? '1' : '' ?>">
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>d">Дата</label><input id="<?= $uid ?>d" type="date" name="exp_date[]" value="<?= h((string) $r['date']) ?>" style="<?= $inp ?>"></div>
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>t">Вид</label><select id="<?= $uid ?>t" name="exp_type[]" data-exp-type style="<?= $inp ?><?= $missing ? 'border:2px solid #b45309;' : '' ?>">
          <option value=""<?= $rtype === '' ? ' selected' : '' ?>>— изберете вид —</option>
          <?php foreach ($trows as $t): if (trim((string) $t['label']) === '') continue; ?><option value="<?= h($t['key']) ?>"<?= $rtype === $t['key'] ? ' selected' : '' ?>><?= h(trim((string) $t['label'])) ?></option><?php endforeach; ?>
          <?php if (isset($removed_types[$rtype])): ?><option value="<?= h($rtype) ?>" selected data-removed><?= h($removed_types[$rtype]) ?></option><?php endif; ?>
        </select></div>
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>l">За какво (BG)</label><input id="<?= $uid ?>l" name="exp_label[]" maxlength="255" value="<?= h((string) $r['label']) ?>" style="<?= $inp ?>"></div>
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>e">За какво (EN)</label><input id="<?= $uid ?>e" name="exp_label_en[]" maxlength="255" data-translate-from="<?= $uid ?>l" value="<?= h((string) $r['label_en']) ?>" style="<?= $inp ?>"></div>
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>a">Сума (€)</label><input id="<?= $uid ?>a" name="exp_amount[]" inputmode="decimal" value="<?= h((string) $r['amount']) ?>" style="<?= $inp ?>"></div>
        <div><button type="button" class="btn-link" onclick="this.closest('.exp-row').remove()" style="color:#b91c1c;min-height:44px;">Махни реда</button></div>
      </div>
      <?php endforeach; ?>
    </div>
    <p style="margin:.75rem 0 0;"><button type="button" class="btn btn--outline" id="addExpRow">+ Добави разход</button></p>
  </div>

  <section id="expense-types" aria-labelledby="typesHead" style="<?= $card ?>">
    <h2 id="typesHead" style="margin:0 0 .3rem;font-size:1.05rem;">Видове разходи</h2>
    <p id="typesHelp" style="margin:0 0 1rem;font-size:.85rem;color:#64748b;">Списъкът, от който избирате вида на всеки разход по кампанията — въведен ръчно по-горе или на доброволец, платен от тази кампания (напр. транспорт, храна, лична карта, глоба). Видът се показва и в „Виж разходите“ на страницата на кампанията. Подредбата тук е подредбата в списъка. Ако махнете вид, който вече е използван, старите разходи запазват името си.</p>
    <?php if (!$form['types']): ?>
    <p id="typesEmpty" style="margin:0 0 1rem;padding:.75rem 1rem;border:1px solid #f59e0b;border-left:4px solid #b45309;border-radius:6px;background:#fffbeb;color:#78350f;font-size:.9rem;">⚠ Кампанията още няма видове разходи. Добавете поне един — без тях не могат да се въвеждат разходи по кампанията, нито да се попълват разходите на доброволци, платени от нея.</p>
    <?php endif; ?>
    <ol id="typeRows" style="list-style:none;margin:0;padding:0;">
      <?php foreach ($trows as $i => $t): $uid = 'typ' . $i; ?>
      <li class="type-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:.5rem;align-items:start;padding:.6rem 0;border-bottom:1px solid #f1f5f9;">
        <input type="hidden" name="type_id[]" value="<?= (int) ($t['id'] ?? 0) ?: '' ?>">
        <input type="hidden" name="type_key[]" value="<?= h($t['key']) ?>">
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>l">Вид (BG)</label><input id="<?= $uid ?>l" name="type_label[]" maxlength="<?= CAMPAIGN_EXPENSE_TYPE_MAX ?>" value="<?= h((string) $t['label']) ?>" style="<?= $inp ?>"></div>
        <div><label style="<?= $lbl ?>font-size:.8rem;" for="<?= $uid ?>e">Вид (EN)</label><input id="<?= $uid ?>e" name="type_label_en[]" maxlength="<?= CAMPAIGN_EXPENSE_TYPE_MAX ?>" data-translate-from="<?= $uid ?>l" value="<?= h((string) $t['label_en']) ?>" style="<?= $inp ?>"></div>
        <div style="display:flex;flex-wrap:wrap;gap:.25rem;align-items:center;margin-top:1.4rem;">
          <button type="button" class="btn btn--outline" data-type-move="-1" aria-label="Премести нагоре" style="min-width:44px;min-height:44px;padding:0;font-size:1.15rem;"><span aria-hidden="true">↑</span></button>
          <button type="button" class="btn btn--outline" data-type-move="1" aria-label="Премести надолу" style="min-width:44px;min-height:44px;padding:0;font-size:1.15rem;"><span aria-hidden="true">↓</span></button>
          <button type="button" class="btn-link" data-type-remove style="color:#b91c1c;min-height:44px;">Махни</button>
        </div>
      </li>
      <?php endforeach; ?>
    </ol>
    <p id="typesStatus" role="status" style="position:absolute;left:-9999px;"></p>
    <p style="margin:.75rem 0 0;"><button type="button" class="btn btn--outline" id="addTypeRow">+ Добави вид</button></p>
  </section>

  <p style="margin:0 0 2rem;"><button type="submit" class="btn btn--primary">Запази кампанията</button>
    <?php if ($form['id'] && campaign_is_public($form)): ?>
    <a href="<?= h(campaign_path($form, 'bg')) ?>" target="_blank" rel="noopener" style="margin-left:1rem;">Виж страницата ↗</a>
    <?php endif; ?></p>
</form>

<?php if ($form['id']):
    $cd_rows  = campaign_donation_list((int) $form['id']);
    if ($bd_edit === null && isset($_GET['bd_edit'])) {
        $bd_edit = campaign_bank_donation_get(get_pdo(), (int) $form['id'], (int) $_GET['bd_edit']);
        if ($bd_edit !== null) $bd_values = $bd_edit;
    }
    $bd_locked = $bd_edit !== null && $bd_edit['cert_number'] !== null;   // the certificate's fields can't change
    $bd_ro     = $bd_locked ? ' readonly aria-describedby="bdLockedNote"' : '';
    $bd_ro_css = $bd_locked ? 'background:#f1f5f9;color:#475569;' : '';
    $bd_err   = fn(string $f) => isset($bd_errors[$f]) ? ' aria-invalid="true" aria-describedby="' . $f . '_err"' : '';
    $bd_errp  = fn(string $f) => isset($bd_errors[$f]) ? '<p id="' . $f . '_err" style="margin:.3rem 0 0;font-size:.85rem;color:#a93226;font-weight:600;">⚠ ' . h($bd_errors[$f]) . '</p>' : '';
    $bd_inp   = fn(string $f) => $inp . (isset($bd_errors[$f]) ? 'border:2px solid #c0392b;' : ''); ?>
<section id="bank-donations" aria-labelledby="bankDonHead" style="<?= $card ?>">
  <h2 id="bankDonHead" style="margin:0 0 .3rem;font-size:1.05rem;">Дарения по банков път</h2>
  <p style="margin:0 0 1rem;font-size:.85rem;color:#64748b;">Добавете тук дарение, което е пристигнало с банков превод. То се брои в събраната сума на кампанията веднага. Дарителят не получава имейл от сайта.</p>

  <?php if ($bd_errors): ?>
  <div role="alert" tabindex="-1" id="bankDonErrors" style="margin:0 0 1rem;padding:.9rem 1.1rem;border:2px solid #c0392b;border-radius:8px;background:#fdf0ef;color:#a93226;">
    <strong><?= $bd_edit ? 'Промените не са запазени.' : 'Дарението не е добавено.' ?> Поправете:</strong>
    <ul style="margin:.4rem 0 0;padding-left:1.25rem;"><?php foreach ($bd_errors as $f => $e): ?><li><a href="#<?= h($f) ?>" style="color:inherit;"><?= h($e) ?></a></li><?php endforeach; ?></ul>
  </div>
  <script>document.getElementById('bankDonErrors').setAttribute('data-focus-when-ready', '');</script>
  <?php endif; ?>

  <?php if ($bd_edit): ?>
  <div style="margin:0 0 1rem;padding:.8rem 1rem;border:1px solid #93c5fd;border-left:4px solid #1d4ed8;border-radius:6px;background:#eff6ff;">
    <h3 id="bdEditHead" tabindex="-1" style="margin:0;font-size:1rem;">✎ Промяна на дарение от <?= h($bd_edit['name']) ?></h3>
    <?php if ($bd_locked): ?>
    <p id="bdLockedNote" style="margin:.4rem 0 0;font-size:.88rem;">🔒 Има издаден сертификат № <?= h($bd_edit['cert_number']) ?>. Името, сумата, датата и данните на фирмата са отпечатани на него, затова тук може да промените само имейла, бележката и името за сайта. За да промените останалото, първо изтрийте неподписания сертификат от <a href="/admin/order-view.php?id=<?= (int) $bd_edit['id'] ?>">страницата на дарението</a>.</p>
    <?php endif; ?>
  </div>
  <?php if (!$bd_errors): ?><script>document.getElementById('bdEditHead').setAttribute('data-focus-when-ready', '');</script><?php endif; ?>
  <?php endif; ?>

  <form method="post" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $bd_edit ? 'bank_donation_update' : 'bank_donation_add' ?>">
    <input type="hidden" name="campaign_id" value="<?= (int) $form['id'] ?>">
    <?php if ($bd_edit): ?><input type="hidden" name="order_id" value="<?= (int) $bd_edit['id'] ?>"><?php endif; ?>
    <fieldset style="border:0;padding:0;margin:0 0 1rem;">
      <legend style="<?= $lbl ?>">Дарителят е</legend>
      <div style="display:flex;flex-wrap:wrap;gap:1.25rem;">
        <?php foreach (['individual' => 'Човек', 'company' => 'Фирма или организация'] as $k => $l): ?>
        <label style="display:flex;align-items:center;gap:.45rem;min-height:44px;cursor:pointer;text-transform:none;letter-spacing:normal;font-size:.95rem;">
          <input type="radio" name="bd_donor_type" value="<?= $k ?>"<?= $bd_values['type'] === $k ? ' checked' : '' ?><?= $bd_locked ? ' disabled' : '' ?> style="width:1.15rem;height:1.15rem;"> <?= $l ?></label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <?php /* Same label / box / error rows across the grid as the campaign form above, so a label that
             wraps onto two lines ("Име на дарителя — задължително") doesn't drop its box below the others. */ ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:0 1rem;margin-bottom:-1rem;">
      <div style="<?= $cell ?>"><label for="bd_name" style="<?= $lbl ?>"><span id="bd_name_lbl"><?= $bd_values['type'] === 'company' ? 'Име на фирмата' : 'Име на дарителя' ?></span> <span style="font-weight:400;color:#64748b;">— задължително</span></label>
        <input id="bd_name" name="bd_name" maxlength="150" autocomplete="off" value="<?= h($bd_values['name']) ?>" style="<?= $bd_inp('bd_name') . $bd_ro_css ?>"<?= $bd_err('bd_name') ?><?= $bd_ro ?>><?= $bd_errp('bd_name') ?></div>
      <div style="<?= $cell ?>"><label for="bd_amount" style="<?= $lbl ?>">Сума (€) <span style="font-weight:400;color:#64748b;">— задължително</span></label>
        <input id="bd_amount" name="bd_amount" inputmode="decimal" value="<?= h($bd_values['amount']) ?>" style="<?= $bd_inp('bd_amount') . $bd_ro_css ?>"<?= $bd_err('bd_amount') ?><?= $bd_ro ?>><?= $bd_errp('bd_amount') ?></div>
      <div style="<?= $cell ?>"><label for="bd_date" style="<?= $lbl ?>">Дата на превода</label>
        <input id="bd_date" type="date" name="bd_date" max="<?= date('Y-m-d') ?>" value="<?= h($bd_values['date']) ?>" style="<?= $bd_inp('bd_date') . $bd_ro_css ?>"<?= $bd_err('bd_date') ?><?= $bd_ro ?>><?= $bd_errp('bd_date') ?></div>
      <div style="<?= $cell ?>"><label for="bd_email" style="<?= $lbl ?>">Имейл <span style="font-weight:400;color:#64748b;">— по желание</span></label>
        <input id="bd_email" type="email" name="bd_email" maxlength="150" autocomplete="off" value="<?= h($bd_values['email']) ?>" style="<?= $bd_inp('bd_email') ?>"<?= $bd_err('bd_email') ?>><?= $bd_errp('bd_email') ?></div>
    </div>
    <div id="bd_company" style="display:<?= $bd_values['type'] === 'company' ? 'grid' : 'none' ?>;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:0 1rem;margin:1rem 0 -1rem;">
      <div style="<?= $cell ?>"><label for="bd_eik" style="<?= $lbl ?>">ЕИК / БУЛСТАТ <span style="font-weight:400;color:#64748b;">— задължително за фирма</span></label>
        <input id="bd_eik" name="bd_eik" inputmode="numeric" maxlength="20" value="<?= h($bd_values['eik']) ?>" style="<?= $bd_inp('bd_eik') . $bd_ro_css ?>"<?= $bd_err('bd_eik') ?><?= $bd_ro ?>><?= $bd_errp('bd_eik') ?></div>
      <div style="<?= $cell ?>"><label for="bd_mol" style="<?= $lbl ?>">МОЛ <span style="font-weight:400;color:#64748b;">— по желание</span></label>
        <input id="bd_mol" name="bd_mol" maxlength="150" value="<?= h($bd_values['mol']) ?>" style="<?= $bd_inp('bd_mol') . $bd_ro_css ?>"<?= $bd_err('bd_mol') ?><?= $bd_ro ?>><?= $bd_errp('bd_mol') ?></div>
    </div>
    <div style="margin-top:1rem;"><label for="bd_note" style="<?= $lbl ?>">Бележка <span style="font-weight:400;color:#64748b;">— по желание, напр. основание на превода</span></label>
      <input id="bd_note" name="bd_note" maxlength="<?= BANK_DONATION_NOTE_MAX ?>" value="<?= h($bd_values['note']) ?>" style="<?= $bd_inp('bd_note') ?>"<?= $bd_err('bd_note') ?>><?= $bd_errp('bd_note') ?></div>
    <div style="margin-top:1rem;"><label for="bd_public_name" style="<?= $lbl ?>">Име на фирма за показване на сайта <span style="font-weight:400;color:#64748b;">— по желание</span></label>
      <input id="bd_public_name" name="bd_public_name" maxlength="<?= BANK_DONATION_PUBLIC_NAME_MAX ?>" autocomplete="off" value="<?= h($bd_values['public_name']) ?>" style="<?= $bd_inp('bd_public_name') ?>"<?= isset($bd_errors['bd_public_name']) ? ' aria-invalid="true" aria-describedby="bd_public_name_err bd_public_name_help"' : ' aria-describedby="bd_public_name_help"' ?>><?= $bd_errp('bd_public_name') ?>
      <p id="bd_public_name_help" style="margin:.3rem 0 0;font-size:.85rem;color:#64748b;">Всички посетители ще го виждат на страницата на кампанията, в месеца на превода. Попълнете го само за фирма или организация, която е съгласна. Ако е празно, дарението се брои в сумата за месеца, но без име.</p></div>
    <div style="margin-top:1rem;display:flex;align-items:flex-start;gap:.6rem;">
      <input id="bd_cert" type="checkbox" name="bd_cert" value="1"<?= $bd_values['cert'] ? ' checked' : '' ?><?= $bd_locked ? ' disabled' : '' ?> style="width:1.25rem;height:1.25rem;margin:.1rem 0 0;flex:none;" aria-describedby="bd_cert_help">
      <div><label for="bd_cert" style="font-weight:600;text-transform:none;letter-spacing:normal;font-size:.95rem;">Издай сертификат за дарение</label>
        <p id="bd_cert_help" style="margin:.2rem 0 0;font-size:.85rem;color:#64748b;">Само ако дарителят го иска. Сертификатът получава следващия номер и отива за подпис. Може да го създадете и по-късно от страницата на дарението.</p></div>
    </div>
    <p style="margin:1rem 0 0;display:flex;flex-wrap:wrap;align-items:center;gap:1rem;">
      <button type="submit" class="btn btn--primary"><?= $bd_edit ? 'Запази промените' : 'Добави дарението' ?></button>
      <?php if ($bd_edit): ?><a href="/admin/campaigns.php?edit=<?= (int) $form['id'] ?>#bank-donations" style="padding:.6rem 0;">Отказ</a><?php endif; ?>
    </p>
  </form>

  <script>
  // Company fields only when the donor is a company; the name label follows.
  document.querySelectorAll('input[name="bd_donor_type"]').forEach(function (r) {
    r.addEventListener('change', function () {
      var co = r.value === 'company' && r.checked;
      if (!r.checked) return;
      document.getElementById('bd_company').style.display = co ? 'grid' : 'none';
      document.getElementById('bd_name_lbl').textContent = co ? 'Име на фирмата' : 'Име на дарителя';
    });
  });
  </script>

</section>

<section id="campaign-donations" aria-labelledby="campDonHead" style="<?= $card ?>">
  <h2 id="campDonHead" style="margin:0 0 .3rem;font-size:1.05rem;">Всичко събрано по кампанията</h2>
  <?php if (!$cd_rows): ?>
  <p style="margin:0;font-size:.9rem;color:#64748b;">Още няма платени дарения за тази кампания.</p>
  <?php else: $cd_total = round(array_sum(array_column($cd_rows, 'amount')), 2); ?>
  <p style="margin:0 0 1rem;font-size:.85rem;color:#64748b;">Платените дарения онлайн и въведените ръчно, най-новите отгоре. Само ръчно въведените може да се променят оттук.</p>
  <div style="overflow-x:auto;">
  <table style="position:relative;width:100%;border-collapse:collapse;font-size:.92rem;"><!-- relative: the screen-reader-only labels stay inside, not widening the page on a phone -->
    <caption class="sr-only">Всичко събрано по кампанията (<?= count($cd_rows) ?>)</caption>
    <thead><tr style="text-align:left;border-bottom:2px solid #e2e8f0;">
      <th scope="col" style="padding:.5rem;">Дата</th>
      <th scope="col" style="padding:.5rem;">Дарител</th>
      <th scope="col" style="padding:.5rem;">Вид</th>
      <th scope="col" style="padding:.5rem;text-align:right;">Сума</th>
      <th scope="col" style="padding:.5rem;">Сертификат</th>
      <th scope="col" style="padding:.5rem;"><span class="sr-only">Действия</span></th>
    </tr></thead>
    <tbody>
    <?php foreach ($cd_rows as $r): $bank = $r['kind'] === 'bank'; ?>
      <tr style="border-bottom:1px solid #f1f5f9;">
        <td style="padding:.5rem;white-space:nowrap;"><?= h(date('d.m.Y', strtotime($r['date']))) ?></td>
        <td style="padding:.5rem;"><?php if ($r['order_id']): ?><a href="/admin/order-view.php?id=<?= (int) $r['order_id'] ?>"><?= h($r['name']) ?></a><?php else: ?><?= h($r['name']) ?><?php endif; ?>
          <?php if (($r['note'] ?? '') !== ''): ?><div style="font-size:.8rem;color:#64748b;"><?= h($r['note']) ?></div><?php endif; ?></td>
        <td style="padding:.5rem;"><?= h(campaign_donation_kind_label($r['kind'])) ?></td>
        <td style="padding:.5rem;white-space:nowrap;text-align:right;"><?= h(format_eur((float) $r['amount'])) ?></td>
        <td style="padding:.5rem;"><?= $r['cert_number'] ? '✓ № ' . h($r['cert_number']) : ($r['cert_not_needed'] ? 'Не е нужен' : ($bank ? 'Още няма' : '—')) ?></td>
        <td style="padding:.5rem;white-space:nowrap;">
          <?php if ($bank): ?>
          <a href="/admin/campaigns.php?edit=<?= (int) $form['id'] ?>&amp;bd_edit=<?= (int) $r['order_id'] ?>#bank-donations"
             aria-label="Редактирай дарението от <?= h($r['name']) ?>">Редактирай</a>
          <?php if (!$r['cert_number']): ?> ·
          <button type="button" class="btn-link" style="color:#b91c1c;" data-bd-delete="<?= (int) $r['order_id'] ?>"
                  data-label="<?= h($r['name'] . ', ' . format_eur((float) $r['amount'])) ?>">Изтрий</button>
          <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr style="border-top:2px solid #e2e8f0;font-weight:600;">
      <th scope="row" colspan="3" style="padding:.5rem;text-align:left;">Общо (<?= count($cd_rows) ?>)</th>
      <td style="padding:.5rem;white-space:nowrap;text-align:right;"><?= h(format_eur($cd_total)) ?></td>
      <td colspan="2"></td>
    </tr></tfoot>
  </table>
  </div>
  <?php $cd_money = campaign_money((int) $form['id']); if ($cd_money['kept'] > 0): ?>
  <p style="margin:.75rem 0 0;font-size:.9rem;">Към кампанията отиват <strong><?= h(format_eur(campaign_raised((int) $form['id']))) ?></strong>: организацията задържа <?= h(format_eur($cd_money['kept'])) ?> (<?= campaign_retention_pct() ?>%<?= campaign_retention_from() !== '' ? ' от даренията от ' . h(date('d.m.Y', strtotime(campaign_retention_from()))) . ' нататък' : '' ?>).</p>
  <?php endif; ?>
  <form id="form-bd-delete" method="post" style="display:none;">
    <?= csrf_field() ?><input type="hidden" name="action" value="bank_donation_delete">
    <input type="hidden" name="campaign_id" value="<?= (int) $form['id'] ?>"><input type="hidden" name="order_id" value="">
  </form>
  <script>
  document.querySelectorAll('[data-bd-delete]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      _adminConfirm('Да изтрия ли дарението „' + btn.dataset.label + '“? Сумата ще се извади от събраното по кампанията.', 'Изтрий').then(function (ok) {
        if (!ok) return;
        var f = document.getElementById('form-bd-delete');
        f.order_id.value = btn.dataset.bdDelete;
        f.submit();
      });
    });
  });
  </script>
  <?php endif; ?>
</section>
<?php endif; ?>

<script>
// Moving focus to an error box or the donation being edited waits for the
// editors: setting them up takes focus back to the page.
(function () {
  function focusTarget() {
    var el = document.querySelector('[data-focus-when-ready]');
    if (el) { el.focus(); el.scrollIntoView({ block: 'start' }); }
  }
  var ready = tinymce.init(Object.assign({}, window._tinyBase, { selector: '#text, #text_en', min_height: 220 }));
  if (ready && typeof ready.then === 'function') ready.then(focusTarget, focusTarget); else window.addEventListener('load', focusTarget);
})();

// The page address follows the title until it is typed by hand.
(function () {
  var title = document.getElementById('title'), slug = document.getElementById('slug');
  var touched = slug.value !== '';
  slug.addEventListener('input', function () { touched = true; });
  title.addEventListener('input', function () {
    if (touched) return;
    slug.value = window.bgTransliterate(title.value).toLowerCase()   // admin/js/bg-translit.js, on every admin page
      .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);
  });
})();

// Expense types: add, remove and move rows; the order on the page is the saved order.
// Every expense row's „Вид“ list follows them as they are typed, before the campaign is saved.
(function () {
  var list = document.getElementById('typeRows'), status = document.getElementById('typesStatus');
  var n = 1000;
  // Returns how many expense rows lost their type (it was taken off the list).
  function syncExpenseTypes() {
    var opts = [];
    list.querySelectorAll('.type-row').forEach(function (row) {
      var l = row.querySelector('input[name="type_label[]"]').value.trim();
      var k = row.querySelector('input[name="type_key[]"]').value;
      if (l && k) opts.push([k, l]);
    });
    var cleared = 0;
    document.querySelectorAll('select[data-exp-type]').forEach(function (sel) {
      var cur = sel.value;
      var removed = sel.querySelector('option[data-removed]');
      while (sel.options.length > 1) sel.remove(1);
      opts.forEach(function (o) { sel.add(new Option(o[1], o[0])); });
      if (removed) sel.add(removed);
      sel.value = cur;
      if (sel.value !== cur) { sel.value = ''; cleared++; }
    });
    return cleared;
  }
  list.addEventListener('input', function (e) {
    if (e.target.matches('input[name="type_label[]"]')) syncExpenseTypes();
  });
  function label(row) { return row.querySelector('input[name="type_label[]"]').value.trim() || 'празен ред'; }
  function say(text) { status.textContent = ''; setTimeout(function () { status.textContent = text; }, 50); }
  function blank() {
    var tpl = list.querySelector('.type-row');
    var row = tpl.cloneNode(true);
    var uid = 'typ' + (n++);
    row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
    row.querySelector('input[name="type_key[]"]').value = 'n' + n;   // a new type, until it is saved
    row.querySelectorAll('[id]').forEach(function (el) { el.id = uid + el.id.slice(-1); });
    row.querySelectorAll('label[for]').forEach(function (el) { el.htmlFor = uid + el.htmlFor.slice(-1); });
    var en = row.querySelector('[data-translate-from]');
    en.setAttribute('data-translate-from', uid + 'l');
    // The copied ✦ Translate button belongs to the first row; the footer script adds a working one.
    if (en.nextElementSibling) en.nextElementSibling.remove();
    return row;
  }
  document.getElementById('addTypeRow').addEventListener('click', function () {
    var row = blank();
    list.appendChild(row);
    row.querySelector('input[name="type_label[]"]').focus();
  });
  list.addEventListener('click', function (e) {
    var btn = e.target.closest('button');
    if (!btn) return;
    var row = btn.closest('.type-row');
    if (btn.hasAttribute('data-type-remove')) {
      var name = label(row);
      var next = row.nextElementSibling || row.previousElementSibling;
      if (!next) { next = blank(); list.appendChild(next); }   // always one row to type into
      row.remove();
      var cleared = syncExpenseTypes();
      (next.querySelector('[data-type-remove]') || document.getElementById('addTypeRow')).focus();
      say('„' + name + '“ е махнат. ' + (cleared ? 'Разходи без вид: ' + cleared + ' — изберете им нов вид. ' : '') + 'Запазете кампанията.');
      return;
    }
    var dir = btn.getAttribute('data-type-move');
    if (dir === '-1' && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
    else if (dir === '1' && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
    else return;
    syncExpenseTypes();
    btn.focus();
    var pos = Array.prototype.indexOf.call(list.children, row) + 1;
    say('„' + label(row) + '“ е ' + pos + '. в списъка.');
  });
})();

// Another expense row, with its own ids so labels and the translate button find it.
(function () {
  var n = 1000;
  document.getElementById('addExpRow').addEventListener('click', function () {
    var rows = document.getElementById('expRows');
    var tpl = rows.querySelector('.exp-row');
    var row = tpl.cloneNode(true);
    var uid = 'exp' + (n++);
    row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
    row.querySelectorAll('[id]').forEach(function (el) { el.id = uid + el.id.slice(-1); });
    row.querySelectorAll('label[for]').forEach(function (el) { el.htmlFor = uid + el.htmlFor.slice(-1); });
    var en = row.querySelector('[data-translate-from]');
    en.setAttribute('data-translate-from', uid + 'l');
    // The copied ✦ Translate button belongs to the first row; the footer script adds a working one.
    if (en.nextElementSibling) en.nextElementSibling.remove();
    var sel = row.querySelector('select[data-exp-type]');
    sel.querySelectorAll('option[data-removed]').forEach(function (o) { o.remove(); });
    sel.value = '';
    sel.style.cssText = row.querySelector('input[name="exp_date[]"]').style.cssText;
    rows.appendChild(row);
    row.querySelector('input[name="exp_date[]"]').focus();
  });
  // A row waiting for its type loses the warning border once one is picked.
  document.getElementById('expRows').addEventListener('change', function (e) {
    var sel = e.target.closest('select[data-exp-type]');
    if (sel && sel.value) sel.style.cssText = sel.closest('.exp-row').querySelector('input[name="exp_date[]"]').style.cssText;
  });
})();
</script>

<?php else: // ══════════════════ THE LIST ══════════════════ ?>
<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:.75rem;margin:0 0 1rem;">
  <h1 style="margin:0;font-size:1.4rem;">Кампании</h1>
  <a class="btn btn--primary" href="/admin/campaigns.php?new=1">+ Нова кампания</a>
</div>
<p style="margin:0 0 1rem;color:#64748b;font-size:.9rem;">Всяка кампания има своя страница с цел, напредък, бутон „Дари“ и списък с разходите. Активните се показват и на началната страница.</p>

<?php $_rt_pct = campaign_retention_pct();
$_rt = $retention ?? ['pct' => (string) $_rt_pct, 'from' => campaign_retention_from(), 'pct_error' => null, 'from_error' => null];
$_rt_bad = $_rt['pct_error'] !== null || $_rt['from_error'] !== null; ?>
<form method="post" novalidate style="<?= $card ?><?= $_rt_bad ? 'border:2px solid #c0392b;' : '' ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="retention">
  <input type="hidden" name="return_status" value="<?= h($f_status) ?>">
  <h2 style="margin:0 0 .5rem;font-size:1.05rem;">Процент, който организацията задържа от даренията</h2>
  <p id="retention_help" style="margin:0 0 .75rem;font-size:.85rem;color:#64748b;">Ако част от всяко дарение остава за дейността на организацията, въведи колко процента. Сумите на всички кампании се показват след него, а на страниците им пише защо. 0 = не се задържа нищо. С дата се отнася само за даренията от нея нататък; без дата — за всички.</p>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),220px));gap:.75rem 1rem;align-items:start;">
    <div><label for="retention_pct" style="<?= $lbl ?>">Процент (%)</label>
      <input id="retention_pct" name="retention_pct" type="text" inputmode="numeric" value="<?= h($_rt['pct']) ?>" aria-describedby="retention_help<?= $_rt['pct_error'] !== null ? ' retention_error' : '' ?>"<?= $_rt['pct_error'] !== null ? ' aria-invalid="true"' : '' ?>
             style="<?= $inp ?>min-height:44px;<?= $_rt['pct_error'] !== null ? 'border:2px solid #c0392b;' : '' ?>">
      <?php if ($_rt['pct_error'] !== null): ?><p id="retention_error" role="alert" style="margin:.3rem 0 0;color:#7a2318;font-weight:600;font-size:.88rem;">⚠ <?= h($_rt['pct_error']) ?></p><?php endif; ?></div>
    <div><label for="retention_from" style="<?= $lbl ?>">От дата <span style="font-weight:400;color:#64748b;">— по желание</span></label>
      <input id="retention_from" name="retention_from" type="date" value="<?= h($_rt['from']) ?>" aria-describedby="retention_help<?= $_rt['from_error'] !== null ? ' retention_from_error' : '' ?>"<?= $_rt['from_error'] !== null ? ' aria-invalid="true"' : '' ?>
             style="<?= $inp ?>min-height:44px;<?= $_rt['from_error'] !== null ? 'border:2px solid #c0392b;' : '' ?>">
      <?php if ($_rt['from_error'] !== null): ?><p id="retention_from_error" role="alert" style="margin:.3rem 0 0;color:#7a2318;font-weight:600;font-size:.88rem;">⚠ <?= h($_rt['from_error']) ?></p><?php endif; ?></div>
  </div>
  <button type="submit" class="btn btn--outline" style="margin-top:.75rem;">Запази</button>
</form>

<form method="post" style="<?= $card ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="general_donations">
  <input type="hidden" name="return_status" value="<?= h($f_status) ?>">
  <h2 style="margin:0 0 .5rem;font-size:1.05rem;">Общи дарения</h2>
  <label for="allow_general" style="display:flex;gap:.6rem;align-items:flex-start;cursor:pointer;min-height:44px;">
    <input type="checkbox" id="allow_general" name="allow_general" value="1"<?= donation_general_allowed() ? ' checked' : '' ?> aria-describedby="allowGeneralHelp" style="width:1.2rem;height:1.2rem;margin:.1rem 0 0;flex:none;">
    <span style="font-weight:600;">Дарителите могат да избират и обща подкрепа за организацията, не само кампания</span>
  </label>
  <p id="allowGeneralHelp" style="margin:.2rem 0 .75rem;font-size:.85rem;color:#64748b;">Когато е изключено, формата за дарение предлага само отворените кампании. Ако няма отворена кампания, тя пак приема общи дарения.</p>
  <button type="submit" class="btn btn--outline">Запази</button>
</form>

<nav aria-label="Филтър по състояние" style="display:flex;flex-wrap:wrap;gap:.4rem;margin:0 0 1rem;">
  <?php foreach (['' => 'Всички'] + ['active' => 'Активни', 'draft' => 'Чернови', 'completed' => 'Завършени'] as $k => $l): $on = $f_status === $k; ?>
  <a href="/admin/campaigns.php<?= $k !== '' ? '?status=' . $k : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>
     style="padding:.35rem .8rem;border-radius:999px;text-decoration:none;border:1px solid <?= $on ? '#0f766e' : '#cbd5e1' ?>;background:<?= $on ? '#0f766e' : '#fff' ?>;color:<?= $on ? '#fff' : '#334155' ?>;"><?= h($l) ?></a>
  <?php endforeach; ?>
</nav>

<?php if (!$campaigns): ?>
<p style="<?= $card ?>">Няма кампании<?= $f_status !== '' ? ' в това състояние' : '' ?>. <a href="/admin/campaigns.php?new=1">Създай първата.</a></p>
<?php else: ?>
<div style="overflow-x:auto;background:#fff;border:1px solid #e2e8f0;border-radius:10px;">
<table style="width:100%;border-collapse:collapse;font-size:.92rem;">
  <thead><tr style="text-align:left;border-bottom:2px solid #e2e8f0;">
    <th style="padding:.6rem;width:2rem;"><input type="checkbox" id="select-all" aria-label="Избери всички"></th>
    <th style="padding:.6rem;">Кампания</th>
    <th style="padding:.6rem;">Събрани / цел<?php if ($_rt_pct > 0): ?> <span style="font-weight:400;color:#64748b;">(след <?= $_rt_pct ?>%)</span><?php endif; ?></th>
    <th style="padding:.6rem;">Крайна дата</th>
    <th style="padding:.6rem;">Състояние</th>
    <th style="padding:.6rem;"><span class="sr-only">Действия</span></th>
  </tr></thead>
  <tbody>
  <?php foreach ($campaigns as $c):
      $raised  = campaign_raised((int) $c['id']);
      $gross   = $_rt_pct > 0 ? campaign_raised_gross((int) $c['id']) : 0.0;
      $expired = $c['status'] === 'active' && !campaign_is_open($c);
      [$badge, $fg, $bg] = $expired ? ['Активна, но изтекла', '#92400e', '#fef3c7']
          : ['active' => ['Активна', '#065f46', '#d1fae5'], 'draft' => ['Чернова', '#475569', '#f1f5f9'], 'completed' => ['Завършена', '#1e3a8a', '#dbeafe']][$c['status']]; ?>
    <tr style="border-bottom:1px solid #f1f5f9;">
      <td style="padding:.6rem;"><input type="checkbox" class="row-cb" value="<?= (int) $c['id'] ?>" data-status="<?= h($c['status']) ?>" aria-label="Избери „<?= h($c['title']) ?>“"></td>
      <td style="padding:.6rem;"><a href="/admin/campaigns.php?edit=<?= (int) $c['id'] ?>" style="font-weight:600;"><?= h($c['title']) ?></a>
        <div style="font-size:.8rem;color:#64748b;">/kampanii/<?= h($c['slug']) ?>/</div></td>
      <td style="padding:.6rem;white-space:nowrap;"><?= h(format_eur($raised)) ?> / <?= h(format_eur((float) $c['goal_eur'])) ?>
        <div style="font-size:.8rem;color:#64748b;"><?= campaign_progress_pct($raised, (float) $c['goal_eur']) ?>%<?= $gross > 0 ? ' · дарени ' . h(format_eur($gross)) : '' ?></div></td>
      <td style="padding:.6rem;white-space:nowrap;"><?= $c['end_date'] ? h(date('d.m.Y', strtotime($c['end_date']))) : '—' ?></td>
      <td style="padding:.6rem;"><span style="display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.8rem;font-weight:600;color:<?= $fg ?>;background:<?= $bg ?>;"><?= h($badge) ?></span></td>
      <td style="padding:.6rem;white-space:nowrap;">
        <?php if (campaign_is_public($c)): ?><a href="<?= h(campaign_path($c, 'bg')) ?>" target="_blank" rel="noopener">Виж ↗</a> · <?php endif; ?>
        <button type="button" class="btn-link" style="color:#b91c1c;" data-delete="<?= (int) $c['id'] ?>" data-title="<?= h($c['title']) ?>">Изтрий</button>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<div id="bulk-bar" style="position:fixed;bottom:0;left:0;right:0;background:#1a1a2e;color:#fff;padding:.9rem 1.25rem;display:flex;flex-wrap:wrap;align-items:center;gap:.6rem;transform:translateY(100%);transition:transform .2s ease;z-index:1000;box-shadow:0 -2px 8px rgba(0,0,0,.3);">
  <span id="bulk-count" style="font-weight:500;">0 избрани</span>
  <button type="button" class="btn btn--primary" data-bulk="active">Направи активни</button>
  <button type="button" class="btn btn--outline" style="background:transparent;color:#fff;border-color:#fff;" data-bulk="completed">Отбележи като завършени</button>
  <button type="button" class="btn btn--outline" style="background:transparent;color:#fff;border-color:#fff;" data-bulk="draft">Върни в чернова</button>
  <button type="button" id="bulk-clear" class="btn-link" style="color:#cbd5e1;margin-left:auto;">✕ Изчисти</button>
</div>

<form id="form-bulk-status" method="post" style="display:none;">
  <?= csrf_field() ?><input type="hidden" name="action" value="bulk_status"><input type="hidden" name="status" value="">
  <input type="hidden" name="return_status" value="<?= h($f_status) ?>">
</form>
<form id="form-delete" method="post" style="display:none;">
  <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="">
  <input type="hidden" name="return_status" value="<?= h($f_status) ?>">
</form>

<script>
(function () {
  var all = document.getElementById('select-all'), bar = document.getElementById('bulk-bar'), count = document.getElementById('bulk-count');
  var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll('.row-cb')); };
  var picked = function () { return boxes().filter(function (b) { return b.checked; }); };
  function update() {
    var sel = picked();
    count.textContent = sel.length + ' избрани';
    bar.style.transform = sel.length ? 'translateY(0)' : 'translateY(100%)';
    // Hide the button for the state every selected campaign is already in.
    bar.querySelectorAll('[data-bulk]').forEach(function (btn) {
      btn.hidden = sel.length > 0 && sel.every(function (b) { return b.dataset.status === btn.dataset.bulk; });
    });
    all.checked = sel.length > 0 && sel.length === boxes().length;
  }
  all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); update(); });
  boxes().forEach(function (b) { b.addEventListener('change', update); });
  document.getElementById('bulk-clear').addEventListener('click', function () { boxes().forEach(function (b) { b.checked = false; }); update(); });
  bar.querySelectorAll('[data-bulk]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var f = document.getElementById('form-bulk-status');
      f.querySelectorAll('input[name="ids[]"]').forEach(function (i) { i.remove(); });
      picked().forEach(function (b) { var i = document.createElement('input'); i.type = 'hidden'; i.name = 'ids[]'; i.value = b.value; f.appendChild(i); });
      f.status.value = btn.dataset.bulk;
      f.submit();
    });
  });
  document.querySelectorAll('[data-delete]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      _adminConfirm('Да изтрия ли кампанията „' + btn.dataset.title + '“? Това не може да се върне.', 'Изтрий').then(function (ok) {
        if (!ok) return;
        var f = document.getElementById('form-delete');
        f.id.value = btn.dataset.delete;
        f.submit();
      });
    });
  });
})();
</script>
<?php endif; ?>
<?php endif; ?>

<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-footer.php'; ?>
