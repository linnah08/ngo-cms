<?php
/**
 * Admin → Разходи на доброволци: every report with its incoming number, the
 * expenses read from its receipt photos (correctable), the volunteer's IBAN
 * and the transfer reference; filters, and marking many reports reimbursed at
 * once, and deleting a report made by mistake (only while unpaid). Module
 * "volunteers".
 */
$page_title_admin = 'Разходи на доброволци';
$active_nav       = 'volunteer-expenses';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteers.php';

admin_require_login();
admin_require_admin();
module_admin_guard('volunteers');

$pdo = get_pdo();

// Keep the admin's filters across a save.
$filter_keys = ['status', 'case', 'volunteer', 'report'];
$back = static function () use ($filter_keys): string {
    $q = [];
    foreach ($filter_keys as $k) {
        $v = $_POST['return_' . $k] ?? $_GET[$k] ?? '';
        if (is_string($v) && $v !== '') $q[$k] = $v;
    }
    return '/admin/volunteer-expenses.php' . ($q ? '?' . http_build_query($q) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        http_response_code(400);
        exit('Страницата беше отворена твърде дълго. Презаредете я и опитайте отново.');
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'reimburse') {
        $ids = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
        if (!$ids) {
            flash_set('error', 'Не сте избрали отчети.');
        } else {
            $incomplete = volunteer_reports_incomplete($pdo, $ids);
            $mailed = 0;
            $n = volunteer_reports_mark_reimbursed($pdo, $ids, (int) (admin_user()['id'] ?? 0), true, null, $mailed);
            if ($n > 0) {
                flash_set('success', ($n === 1 ? '1 отчет е отбелязан като възстановен.' : $n . ' отчета са отбелязани като възстановени.')
                    . ($mailed > 0 ? ' Изпратихме имейл на доброволците (' . $mailed . ').' : ' Имейл до доброволците не беше изпратен — кажете им сами.'));
            }
            if ($incomplete) {
                flash_set('error', 'Не са отбелязани, защото още има ред без сума, ред по кампания без вид разход, или няма какво да се плати: '
                    . implode(', ', array_map(fn($x) => '№ ' . volunteer_report_number_label($x), $incomplete))
                    . '. Попълнете сумите и видовете (или изтрийте излишните редове) и опитайте отново.');
            }
            if ($n === 0 && !$incomplete) flash_set('error', 'Нищо не е отбелязано — избраните отчети вече са възстановени.');
        }
    } elseif ($action === 'edit_report_source') {
        volunteer_report_save_source($pdo, (int) ($_POST['report_id'] ?? 0));
    } elseif ($action === 'delete_report') {
        $res = volunteer_report_delete($pdo, (int) ($_POST['report_id'] ?? 0));
        flash_set($res['ok'] ? 'success' : 'error', $res['message']);
        $_POST['return_report'] = '';   // the report is gone: don't come back filtered to it
    } elseif ($action === 'cancel_report' || $action === 'add_photos') {
        $rid = (int) ($_POST['report_id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM volunteer_reports WHERE id = ?');
        $st->execute([$rid]);
        $report = $st->fetch(PDO::FETCH_ASSOC);
        if (!$report) {
            flash_set('error', 'Този отчет не съществува. Презаредете страницата.');
        } elseif ($report['status'] !== 'submitted') {
            flash_set('error', 'Отчет № ' . volunteer_report_number_label((int) $report['number']) . ' вече е '
                . ($report['status'] === 'reimbursed' ? 'възстановен' : 'анулиран') . ' и не се променя.');
        } elseif ($action === 'cancel_report') {
            $pdo->prepare("UPDATE volunteer_reports SET status = 'cancelled' WHERE id = ? AND status = 'submitted'")->execute([$rid]);
            flash_set('success', 'Отчет № ' . volunteer_report_number_label((int) $report['number']) . ' е анулиран. Номерът му остава, но не се плаща и не се брои в лимита.');
        } else {
            volunteer_admin_add_photos($pdo, $report);
        }
    } elseif ($action === 'delete_row' || $action === 'edit_row') {
        $id = (int) ($_POST['expense_id'] ?? 0);
        $st = $pdo->prepare('SELECT e.*, r.status AS report_status FROM volunteer_expenses e JOIN volunteer_reports r ON r.id = e.report_id WHERE e.id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            flash_set('error', 'Този ред вече не съществува. Презаредете страницата.');
        } elseif ($row['report_status'] === 'reimbursed' && $action === 'edit_row') {
            volunteer_expense_save_settled($pdo, $row);
        } elseif ($row['report_status'] === 'reimbursed') {
            flash_set('error', 'Отчетът вече е възстановен и доброволецът е получил сумата — редовете му не се изтриват.');
        } elseif ($row['report_status'] === 'cancelled') {
            flash_set('error', 'Отчетът е анулиран — редовете му не се променят.');
        } elseif ($action === 'delete_row') {
            $pdo->prepare('DELETE FROM volunteer_expenses WHERE id = ?')->execute([$id]);
            $used = $pdo->prepare('SELECT COUNT(*) FROM volunteer_expenses WHERE photo_path = ?');
            $used->execute([$row['photo_path']]);
            if ((int) $used->fetchColumn() === 0) {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_receipts.php';
                $abs = volunteer_receipt_abs_path((string) $row['photo_path']);
                if ($abs !== null) @unlink($abs);
            }
            flash_set('success', 'Редът е изтрит.');
        } else {
            volunteer_expense_save_edit($pdo, $row);
        }
    } else {
        flash_set('error', 'Непознато действие. Презаредете страницата и опитайте отново.');
    }
    header('Location: ' . $back());
    http_response_code(302);
    exit;
}

/** Add receipt photos to a report from the admin; the site reads them right away. */
function volunteer_admin_add_photos(PDO $pdo, array $report): void
{
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_page.php';
    $files = volunteer_page_files($_FILES);
    $errors = [];
    if (!$files) $errors[] = 'Изберете поне една снимка на бележка.';
    foreach ($files as $f) {
        $msg = volunteer_receipt_validate($f);
        if ($msg !== null) $errors[] = $msg;
    }
    if ($errors) {
        flash_set('error', 'Снимките не са добавени: ' . implode(' ', $errors));
        return;
    }
    // New rows take the report's source, when its rows agree on one.
    $cur = $pdo->prepare('SELECT funding_source, campaign_id FROM volunteer_expenses WHERE report_id = ?');
    $cur->execute([$report['id']]);
    $source = volunteer_funding_parse((string) volunteer_report_funding_value($cur->fetchAll(PDO::FETCH_ASSOC)))
        ?? ['source' => null, 'campaign_id' => null];
    $ids = [];
    $stored = [];
    try {
        $pdo->beginTransaction();
        $ins = $pdo->prepare('INSERT INTO volunteer_expenses (report_id, photo_path, funding_source, campaign_id) VALUES (?, ?, ?, ?)');
        foreach ($files as $f) {
            $path = volunteer_receipt_store($f, (int) date('Y'));
            $stored[] = $path;
            $ins->execute([$report['id'], $path, $source['source'], $source['campaign_id']]);
            $ids[] = (int) $pdo->lastInsertId();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($stored as $p) @unlink(dirname(__DIR__) . '/' . $p);
        error_log('volunteer add photos: ' . $e->getMessage());
        flash_set('error', 'Снимките не можаха да бъдат записани. Опитайте отново.');
        return;
    }
    foreach ($ids as $id) {
        try { volunteer_receipt_read($pdo, $id); } catch (Throwable $e) { error_log('volunteer add photos read: ' . $e->getMessage()); }
    }
    flash_set('success', (count($ids) === 1 ? '1 снимка е добавена' : count($ids) . ' снимки са добавени') . ' към отчет № '
        . volunteer_report_number_label((int) $report['number']) . '. Проверете прочетените суми.');
}

/**
 * The expense type posted for a row, checked against the row's campaign:
 * ['ok' => true, 'id' => ?int] or ['ok' => false, 'error' => message]. Only a
 * row paid from a campaign has a type, one of that campaign's; it may keep a
 * type the campaign has since removed.
 */
function volunteer_expense_posted_type(PDO $pdo, array $row): array
{
    $cid = (int) ($row['campaign_id'] ?? 0);
    if ($cid <= 0) return ['ok' => true, 'id' => null];
    if (!campaign_expense_types($pdo, $cid)) {
        return ['ok' => false, 'error' => 'Кампанията на този отчет още няма видове разходи. Добавете ги от Кампании → кампанията → „Видове разходи“ и опитайте отново.'];
    }
    $type = (int) ($_POST['expense_type_id'] ?? 0);
    if ($type > 0 && ($type === (int) $row['expense_type_id'] || campaign_expense_type_is_active($pdo, $type, $cid))) {
        return ['ok' => true, 'id' => $type];
    }
    return ['ok' => false, 'error' => 'вида разход'];
}

/** Save the admin's corrections to one row from $_POST, with a visible error when a value is wrong. */
function volunteer_expense_save_edit(PDO $pdo, array $row): void
{
    $date   = trim((string) ($_POST['expense_date'] ?? ''));
    $amount = trim(str_replace([',', ' '], ['.', ''], (string) ($_POST['amount'] ?? '')));
    $desc   = mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 255);
    $type   = volunteer_expense_posted_type($pdo, $row);
    if (!$type['ok'] && $type['error'] !== 'вида разход') {
        flash_set('error', 'Редът не е запазен. ' . $type['error']);
        return;
    }
    $errors = [];
    $date_ok = $date === '' || (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)));
    if (!$date_ok) $errors[] = 'датата';
    if ($amount === '' || !is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 99999) $errors[] = 'сумата';
    if (!$type['ok']) $errors[] = 'вида разход';
    if ($errors) {
        flash_set('error', 'Редът не е запазен — проверете ' . implode(', ', $errors) . '.');
    } else {
        $pdo->prepare("UPDATE volunteer_expenses SET expense_date = ?, amount = ?, expense_type_id = ?, description = ?, read_status = 'edited' WHERE id = ?")
            ->execute([$date === '' ? null : $date, round((float) $amount, 2), $type['id'], $desc, (int) $row['id']]);
        flash_set('success', 'Редът е запазен.');
    }
}

/**
 * A row of a reimbursed report: the volunteer has been paid, so its date and
 * amount stay as they are — only the expense type and the description change.
 */
function volunteer_expense_save_settled(PDO $pdo, array $row): void
{
    if (isset($_POST['amount']) || isset($_POST['expense_date'])) {
        flash_set('error', 'Отчетът вече е възстановен и доброволецът е получил сумата — датата и сумата не се променят.');
        return;
    }
    $type = volunteer_expense_posted_type($pdo, $row);
    if (!$type['ok']) {
        flash_set('error', 'Редът не е запазен. ' . ($type['error'] === 'вида разход' ? 'Изберете вид разход от списъка.' : $type['error']));
        return;
    }
    $desc = mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 255);
    $pdo->prepare("UPDATE volunteer_expenses SET expense_type_id = ?, description = ?, read_status = 'edited' WHERE id = ?")
        ->execute([$type['id'], $desc, (int) $row['id']]);
    flash_set('success', 'Видът и описанието на реда са запазени.');
}

/**
 * Save where a report's money came from, on every one of its rows. Which money
 * paid for it is bookkeeping, often settled after the transfer — so it stays
 * editable once the report is reimbursed; only a cancelled report is locked.
 */
function volunteer_report_save_source(PDO $pdo, int $rid): void
{
    $st = $pdo->prepare('SELECT id, number, status FROM volunteer_reports WHERE id = ?');
    $st->execute([$rid]);
    $report = $st->fetch(PDO::FETCH_ASSOC);
    if (!$report) {
        flash_set('error', 'Този отчет не съществува. Презаредете страницата.');
        return;
    }
    $label = volunteer_report_number_label((int) $report['number']);
    if ($report['status'] === 'cancelled') {
        flash_set('error', 'Отчет № ' . $label . ' е анулиран и не се променя.');
        return;
    }
    // Missing when the rows had different sources and none was picked.
    $posted  = $_POST['funding_source'] ?? null;
    $funding = is_string($posted) ? volunteer_funding_parse($posted) : null;
    if ($funding === null) {
        flash_set('error', 'Източникът на отчет № ' . $label . ' не е запазен — изберете го от списъка и натиснете „Запази“.');
        return;
    }
    volunteer_report_set_funding($pdo, $rid, $funding);
    flash_set('success', 'Източникът на отчет № ' . $label . ' е запазен за всички редове.');
}

// ── Filters ──────────────────────────────────────────────────────────────────
$f_status = in_array($_GET['status'] ?? '', ['submitted', 'reimbursed', 'cancelled', 'all'], true) ? $_GET['status'] : 'all';
$f_case   = (int) ($_GET['case'] ?? 0);
$f_vol    = (int) ($_GET['volunteer'] ?? 0);
$f_report = (int) ($_GET['report'] ?? 0);

$where = [];
$args  = [];
if ($f_report > 0) {
    $where[] = 'r.id = ?'; $args[] = $f_report;
} else {
    if ($f_status !== 'all') { $where[] = 'r.status = ?'; $args[] = $f_status; }
    if ($f_case > 0)         { $where[] = 'r.case_id = ?'; $args[] = $f_case; }
    if ($f_vol > 0)          { $where[] = 'r.volunteer_id = ?'; $args[] = $f_vol; }
}
$st = $pdo->prepare('SELECT r.*, v.name AS volunteer_name, v.iban, c.display_name, c.limit_eur, c.id AS case_id
                       FROM volunteer_reports r
                       JOIN volunteers v ON v.id = r.volunteer_id
                       JOIN volunteer_cases c ON c.id = r.case_id'
                   . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY r.number DESC LIMIT 200');
$st->execute($args);
$reports = $st->fetchAll(PDO::FETCH_ASSOC);

$rows_by_report = [];
if ($reports) {
    $ids = array_column($reports, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $q = $pdo->prepare("SELECT * FROM volunteer_expenses WHERE report_id IN ($in) ORDER BY id");
    $q->execute($ids);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $rows_by_report[(int) $row['report_id']][] = $row;
}
// Expense types: each campaign's list for the dropdowns, and the name of every type a row uses (removed ones too).
$types_by_campaign = [];
$type_names = [];
$used_types = array_values(array_unique(array_filter(array_map(fn($x) => (int) $x['expense_type_id'], array_merge([], ...array_values($rows_by_report))))));
if ($used_types) {
    $q = $pdo->prepare('SELECT id, label, removed_at FROM campaign_expense_types WHERE id IN (' . implode(',', array_fill(0, count($used_types), '?')) . ')');
    $q->execute($used_types);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) $type_names[(int) $t['id']] = (string) $t['label'] . ($t['removed_at'] !== null ? ' (махнат)' : '');
}
$case_cache = [];
foreach ($reports as &$r) {
    $r['rows']  = $rows_by_report[(int) $r['id']] ?? [];
    $r['total'] = round(array_sum(array_map(fn($x) => (float) $x['amount'], $r['rows'])), 2);
    $cid = (int) $r['case_id'];
    $case_cache[$cid] ??= volunteer_case_spent($pdo, $cid) > volunteer_case_limit(['limit_eur' => $r['limit_eur']]);
    $r['over'] = $case_cache[$cid];
}
unset($r);

$all_cases = $pdo->query('SELECT id, display_name FROM volunteer_cases ORDER BY display_name')->fetchAll(PDO::FETCH_ASSOC);
$all_vols  = $pdo->query('SELECT id, name FROM volunteers ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

$flashes = flash_get();
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-header.php';

$card = 'background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:1rem 1.25rem;margin-bottom:1.25rem;';
$inp  = 'box-sizing:border-box;min-height:38px;padding:.4rem .55rem;border:1px solid #cbd5e1;border-radius:6px;font-size:.9rem;';
$btn2 = 'display:inline-block;min-height:36px;padding:.35rem .75rem;border-radius:6px;border:1px solid #cbd5e1;background:#fff;color:#1f2937;cursor:pointer;font-size:.85rem;';
$read_badge = [
    'pending' => ['чете се…', '#92400e', '#fef3c7'],
    'read'    => ['разчетено', '#1e5128', '#e6f4ea'],
    'edited'  => ['поправено', '#1e3a8a', '#e0e7ff'],
    'failed'  => ['попълни ръчно', '#9b2c1f', '#fdf0ef'],
    'manual'  => ['попълни ръчно', '#9b2c1f', '#fdf0ef'],
];
?>
<h1 style="font-size:1.5rem;margin:0 0 .5rem;">Разходи на доброволци</h1>
<p style="margin:0 0 1.25rem;color:#4b5563;line-height:1.6;max-width:760px;">Сайтът разчита бележките сам. Проверете сумите срещу снимката, преведете парите с основанието от отчета и отбележете отчета като възстановен — доброволецът получава имейл.</p>

<?php foreach ($flashes as $f): $ok = ($f['type'] ?? '') === 'success'; ?>
  <div role="<?= $ok ? 'status' : 'alert' ?>" style="padding:.9rem 1.25rem;border-radius:8px;margin-bottom:1rem;line-height:1.5;<?= $ok ? 'background:#e6f4ea;border:1px solid #a8d5b0;color:#1e5128;' : 'background:#fdf0ef;border:1px solid #f0c4c0;color:#9b2c1f;' ?>">
    <?= $ok ? '✓ ' : '' ?><?= h((string) $f['message']) ?>
  </div>
<?php endforeach; ?>

<form method="get" style="<?= $card ?>display:flex;flex-wrap:wrap;gap:.75rem;align-items:end;">
  <div><label for="f-status" style="display:block;font-weight:600;font-size:.85rem;margin-bottom:.25rem;">Статус</label>
    <select id="f-status" name="status" style="<?= $inp ?>">
      <option value="all"<?= $f_status === 'all' ? ' selected' : '' ?>>Всички</option>
      <option value="submitted"<?= $f_status === 'submitted' ? ' selected' : '' ?>>За възстановяване</option>
      <option value="reimbursed"<?= $f_status === 'reimbursed' ? ' selected' : '' ?>>Възстановени</option>
      <option value="cancelled"<?= $f_status === 'cancelled' ? ' selected' : '' ?>>Анулирани</option>
    </select></div>
  <div><label for="f-case" style="display:block;font-weight:600;font-size:.85rem;margin-bottom:.25rem;">Млад човек</label>
    <select id="f-case" name="case" style="<?= $inp ?>"><option value="">Всички</option>
      <?php foreach ($all_cases as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $f_case === (int) $c['id'] ? ' selected' : '' ?>><?= h($c['display_name']) ?></option><?php endforeach; ?>
    </select></div>
  <div><label for="f-vol" style="display:block;font-weight:600;font-size:.85rem;margin-bottom:.25rem;">Доброволец</label>
    <select id="f-vol" name="volunteer" style="<?= $inp ?>"><option value="">Всички</option>
      <?php foreach ($all_vols as $v): ?><option value="<?= (int) $v['id'] ?>"<?= $f_vol === (int) $v['id'] ? ' selected' : '' ?>><?= h($v['name']) ?></option><?php endforeach; ?>
    </select></div>
  <div><button type="submit" style="<?= $btn2 ?>">Покажи</button>
    <?php if ($f_report > 0 || $f_case || $f_vol || $f_status !== 'all'): ?><a href="/admin/volunteer-expenses.php" style="margin-left:.5rem;font-size:.85rem;">Изчисти</a><?php endif; ?></div>
</form>

<?php if (!$reports): ?>
  <p style="<?= $card ?>color:#4b5563;margin-top:0;">Няма отчети, които да отговарят на филтъра.</p>
<?php else: ?>
  <label style="display:inline-flex;align-items:center;gap:.5rem;margin:0 0 .75rem;font-size:.9rem;">
    <input type="checkbox" id="select-all" style="width:20px;height:20px;"> Избери всички показани за възстановяване
  </label>
<?php endif; ?>

<?php foreach ($reports as $r): $label = volunteer_report_number_label((int) $r['number']); $done = $r['status'] === 'reimbursed'; $cancelled = $r['status'] === 'cancelled'; $open = $r['status'] === 'submitted'; ?>
<section style="<?= $card ?><?= $cancelled ? 'opacity:.75;' : '' ?>" aria-label="Отчет № <?= h($label) ?>">
  <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.25rem;align-items:center;margin-bottom:.75rem;">
    <?php if ($open): ?>
      <input type="checkbox" class="row-cb" value="<?= (int) $r['id'] ?>" aria-label="Избери отчет № <?= h($label) ?>" style="width:20px;height:20px;">
    <?php endif; ?>
    <strong style="font-size:1.1rem;">№ <?= h($label) ?></strong>
    <span><?= h(date('d.m.Y', strtotime((string) $r['submitted_at']))) ?></span>
    <span><?= h($r['volunteer_name']) ?> → <strong><?= h($r['display_name']) ?></strong></span>
    <strong><?= h(volunteer_money((float) $r['total'])) ?></strong>
    <?php if ($r['over']): ?><span style="padding:.15rem .5rem;border-radius:999px;background:#fdf0ef;color:#9b2c1f;font-size:.8rem;font-weight:600;">над лимита</span><?php endif; ?>
    <span style="padding:.15rem .5rem;border-radius:999px;font-size:.8rem;font-weight:600;<?= $done ? 'background:#e6f4ea;color:#1e5128;' : ($cancelled ? 'background:#f1f5f9;color:#475569;' : 'background:#fef3c7;color:#92400e;') ?>">
      <?= $done ? 'възстановен ' . h(date('d.m.Y', strtotime((string) $r['reimbursed_at']))) : ($cancelled ? 'анулиран' : 'за възстановяване') ?>
    </span>
  </div>
  <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.5rem;font-size:.9rem;margin-bottom:.75rem;color:#374151;">
    <span>IBAN: <strong><?= $r['iban'] ? h($r['iban']) : '—' ?></strong></span>
    <span>Основание: <strong id="ref-<?= (int) $r['id'] ?>"><?= h(volunteer_transfer_reference((int) $r['number'])) ?></strong>
      <button type="button" style="<?= $btn2 ?>min-height:30px;padding:.15rem .5rem;" data-copy-text="<?= h(volunteer_transfer_reference((int) $r['number'])) ?>">Копирай</button></span>
  </div>
  <?php
    $_fv    = volunteer_report_funding_value($r['rows']);
    $_fcamp = $_fv !== null && str_starts_with($_fv, 'campaign:') ? (int) substr($_fv, 9) : null;
    $_fopts = volunteer_funding_options($_fcamp);
    $_fid   = 'source-' . (int) $r['id'];
    $_types = $_fcamp ? ($types_by_campaign[$_fcamp] ??= campaign_expense_types($pdo, $_fcamp)) : [];
    $_typed = $_fcamp !== null && $_types && !$cancelled;   // a type dropdown on each row
  ?>
  <?php if ($cancelled): ?>
  <p style="margin:0 0 .75rem;font-size:.9rem;color:#374151;">Източник на парите: <strong><?= $_fv === null ? 'различни по редове' : ($_fv !== '' ? h($_fopts[$_fv] ?? $_fv) : '—') ?></strong></p>
  <?php else: ?>
  <form method="post" style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin:0 0 .75rem;">
    <?= csrf_field() ?><input type="hidden" name="action" value="edit_report_source"><input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
    <?php foreach (['status' => $f_status, 'case' => $f_case ?: '', 'volunteer' => $f_vol ?: '', 'report' => $f_report ?: ''] as $k => $val): ?>
      <input type="hidden" name="return_<?= $k ?>" value="<?= h((string) $val) ?>">
    <?php endforeach; ?>
    <label for="<?= $_fid ?>" style="display:inline;margin:0;font-weight:600;font-size:.9rem;text-transform:none;letter-spacing:normal;color:#374151;">Източник на парите:</label>
    <select id="<?= $_fid ?>" name="funding_source" style="<?= $inp ?>width:auto;min-width:14rem;max-width:100%;"<?= $_fv === null ? ' aria-describedby="' . $_fid . '-mixed"' : '' ?>>
      <?php if ($_fv === null): ?><option value="" disabled selected>различни по редове — изберете един</option><?php endif; ?>
      <option value=""<?= $_fv === '' ? ' selected' : '' ?>>—</option>
      <?php foreach ($_fopts as $k => $l): ?><option value="<?= h($k) ?>"<?= $_fv === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select>
    <button type="submit" style="<?= $btn2 ?>">Запази източника</button>
    <?php if ($_fv === null): ?><span id="<?= $_fid ?>-mixed" style="font-size:.85rem;color:#92400e;">Редовете са с различни източници. Изберете един — той ще важи за целия отчет.</span><?php endif; ?>
  </form>
  <?php endif; ?>
  <?php if ($_fcamp !== null && !$_types && !$cancelled): ?>
  <div role="alert" style="margin:0 0 .75rem;padding:.75rem 1rem;border:1px solid #f59e0b;border-left:4px solid #b45309;border-radius:6px;background:#fffbeb;color:#78350f;font-size:.9rem;line-height:1.5;">
    ⚠ Кампанията „<?= h(preg_replace('/^Кампания: /u', '', (string) ($_fopts['campaign:' . $_fcamp] ?? ''))) ?>“ още няма видове разходи. Добавете ги, преди да попълвате разходите по този отчет:
    <a href="/admin/campaigns.php?edit=<?= (int) $_fcamp ?>#expense-types" style="color:inherit;font-weight:600;">Видове разходи на кампанията</a>.
  </div>
  <?php endif; ?>
  <?php if ($done): ?>
  <p style="margin:0 0 .5rem;font-size:.88rem;color:#374151;">Отчетът е възстановен — датата и сумата не се променят. Можете да промените източника на парите, вида на разхода и описанието.</p>
  <?php endif; ?>
  <div style="overflow-x:auto;">
  <table style="width:100%;border-collapse:collapse;font-size:.88rem;">
    <thead><tr style="text-align:left;border-bottom:1px solid #e5e7eb;">
      <th style="padding:.4rem;">Снимка</th><th style="padding:.4rem;">Дата</th><th style="padding:.4rem;">Сума (€)</th><th style="padding:.4rem;">Вид</th><th style="padding:.4rem;">Описание</th><?php if (!$cancelled): ?><th style="padding:.4rem;"><span style="position:absolute;left:-9999px;">Действия</span></th><?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($r['rows'] as $row): $b = $read_badge[$row['read_status']] ?? $read_badge['manual']; $fid = 'row-' . (int) $row['id']; ?>
      <tr style="border-bottom:1px solid #f1f5f9;vertical-align:top;">
        <td style="padding:.4rem;"><a href="/admin/volunteer-receipt.php?id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener">Виж снимката</a><br>
          <span style="display:inline-block;margin-top:.25rem;padding:.1rem .45rem;border-radius:999px;font-size:.75rem;font-weight:600;color:<?= $b[1] ?>;background:<?= $b[2] ?>;"><?= h($b[0]) ?></span></td>
<?php if ($open): ?>
        <td style="padding:.4rem;"><input form="<?= $fid ?>" type="date" name="expense_date" value="<?= h((string) $row['expense_date']) ?>" aria-label="Дата" style="<?= $inp ?>width:9.5rem;"></td>
        <td style="padding:.4rem;"><input form="<?= $fid ?>" name="amount" inputmode="decimal" required value="<?= h((string) $row['amount']) ?>" aria-label="Сума в евро" style="<?= $inp ?>width:6rem;"></td>
<?php else: // Reimbursed or cancelled: the amounts are settled, shown as text. ?>
        <td style="padding:.6rem .4rem;"><?= $row['expense_date'] ? h(date('d.m.Y', strtotime((string) $row['expense_date']))) : '—' ?></td>
        <td style="padding:.6rem .4rem;"><?= $row['amount'] !== null ? h(number_format((float) $row['amount'], 2, '.', '')) : '—' ?></td>
<?php endif; ?>
<?php $_tid = (int) $row['expense_type_id']; ?>
<?php if ($_typed): ?>
        <td style="padding:.4rem;"><select form="<?= $fid ?>" name="expense_type_id" aria-label="Вид разход" required style="<?= $inp ?><?= $_tid ? '' : 'border:2px solid #b45309;' ?>">
          <?php if (!$_tid): ?><option value="" selected disabled>— изберете вид —</option><?php endif; ?>
          <?php if ($_tid && !in_array($_tid, array_column($_types, 'id'), true)): ?><option value="<?= $_tid ?>" selected><?= h($type_names[$_tid] ?? '?') ?></option><?php endif; ?>
          <?php foreach ($_types as $t): ?><option value="<?= $t['id'] ?>"<?= $_tid === $t['id'] ? ' selected' : '' ?>><?= h($t['label']) ?></option><?php endforeach; ?>
        </select></td>
<?php else: // No campaign, or a campaign still without types: no type to pick. ?>
        <td style="padding:.6rem .4rem;"><?= $_tid ? h($type_names[$_tid] ?? '—') : '—' ?></td>
<?php endif; ?>
<?php if (!$cancelled): ?>
        <td style="padding:.4rem;"><input form="<?= $fid ?>" name="description" maxlength="255" value="<?= h((string) $row['description']) ?>" aria-label="Описание" style="<?= $inp ?>width:100%;min-width:12rem;"></td>
<?php else: ?>
        <td style="padding:.6rem .4rem;"><?= $row['description'] !== null && $row['description'] !== '' ? h((string) $row['description']) : '—' ?></td>
<?php endif; ?>
<?php if (!$cancelled): ?>
        <td style="padding:.4rem;">
          <form id="<?= $fid ?>" method="post" style="margin:0;">
            <?= csrf_field() ?><input type="hidden" name="action" value="edit_row"><input type="hidden" name="expense_id" value="<?= (int) $row['id'] ?>">
            <?php foreach (['status' => $f_status, 'case' => $f_case ?: '', 'volunteer' => $f_vol ?: '', 'report' => $f_report ?: ''] as $k => $val): ?>
              <input type="hidden" name="return_<?= $k ?>" value="<?= h((string) $val) ?>">
            <?php endforeach; ?>
            <button type="submit" style="<?= $btn2 ?>">Запази</button>
          </form>
          <?php if ($open): ?>
          <form method="post" style="margin:.35rem 0 0;">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete_row"><input type="hidden" name="expense_id" value="<?= (int) $row['id'] ?>">
            <?php foreach (['status' => $f_status, 'case' => $f_case ?: '', 'volunteer' => $f_vol ?: '', 'report' => $f_report ?: ''] as $k => $val): ?>
              <input type="hidden" name="return_<?= $k ?>" value="<?= h((string) $val) ?>">
            <?php endforeach; ?>
            <button type="submit" style="<?= $btn2 ?>color:#9b2c1f;" data-confirm="Да изтрия ли този ред? Ако снимката не е нужна за друг ред, изтривам и нея." data-confirm-ok="Изтрий">Изтрий</button>
          </form>
          <?php endif; ?>
        </td>
<?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if (!$done): ?>
  <div style="display:flex;flex-wrap:wrap;gap:.75rem 1.5rem;align-items:end;margin-top:.9rem;padding-top:.9rem;border-top:1px solid #f1f5f9;">
    <?php if ($open): ?>
    <form method="post" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:end;margin:0;">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_photos"><input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
      <input type="hidden" name="return_report" value="<?= (int) $r['id'] ?>">
      <label style="font-size:.85rem;">Снимки на бележки<br>
        <input type="file" name="receipts[]" accept="image/*" multiple required style="font-size:.85rem;max-width:260px;"></label>
      <button type="submit" style="<?= $btn2 ?>">Добави снимки</button>
    </form>
    <form method="post" style="margin:0 0 0 auto;">
      <?= csrf_field() ?><input type="hidden" name="action" value="cancel_report"><input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
      <?php foreach (['status' => $f_status, 'case' => $f_case ?: '', 'volunteer' => $f_vol ?: ''] as $k => $val): ?>
        <input type="hidden" name="return_<?= $k ?>" value="<?= h((string) $val) ?>">
      <?php endforeach; ?>
      <button type="submit" style="<?= $btn2 ?>color:#9b2c1f;" data-confirm="Отчет № <?= h($label) ?> ще бъде анулиран: номерът остава, но не се плаща и не се брои в лимита. Това не може да се върне." data-confirm-ok="Анулирай">Анулирай отчета</button>
    </form>
    <?php endif; ?>
    <form method="post" style="margin:0<?= $open ? '' : ' 0 0 auto' ?>;">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete_report"><input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
      <?php foreach (['status' => $f_status, 'case' => $f_case ?: '', 'volunteer' => $f_vol ?: ''] as $k => $val): ?>
        <input type="hidden" name="return_<?= $k ?>" value="<?= h((string) $val) ?>">
      <?php endforeach; ?>
      <button type="submit" style="<?= $btn2 ?>color:#9b2c1f;" data-confirm="Отчет № <?= h($label) ?> ще бъде изтрит напълно — заедно с редовете и снимките на бележките. Номерът му няма да се използва отново. Това не може да се върне." data-confirm-ok="Изтрий">Изтрий отчета</button>
    </form>
  </div>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<div id="bulk-bar" role="region" aria-label="Действия с избраните"
     style="position:fixed;bottom:0;left:0;right:0;background:#1a1a2e;color:#fff;padding:.85rem 1rem;display:none;flex-wrap:wrap;align-items:center;gap:.6rem;z-index:1000;box-shadow:0 -2px 8px rgba(0,0,0,.3);">
  <span id="bulk-count" aria-live="polite" style="font-weight:600;">0 избрани</span>
  <button type="button" id="bulk-reimburse" class="btn btn--primary" style="min-height:44px;">Отбележи като възстановени</button>
  <button type="button" id="bulk-clear" class="btn-link" style="color:#ddd;margin-left:auto;min-height:44px;">✕ Изчисти избора</button>
</div>
<form id="bulk-form" method="post" style="display:none;">
  <?= csrf_field() ?><input type="hidden" name="action" value="reimburse">
  <?php foreach (['status' => $f_status, 'case' => $f_case ?: '', 'volunteer' => $f_vol ?: ''] as $k => $val): ?>
    <input type="hidden" name="return_<?= $k ?>" value="<?= h((string) $val) ?>">
  <?php endforeach; ?>
</form>

<script>
(function () {
  var all = document.getElementById('select-all'), bar = document.getElementById('bulk-bar'), count = document.getElementById('bulk-count');
  function boxes() { return Array.prototype.slice.call(document.querySelectorAll('.row-cb')); }
  function picked() { return boxes().filter(function (b) { return b.checked; }); }
  function update() {
    var n = picked().length;
    bar.style.display = n ? 'flex' : 'none';
    count.textContent = n === 1 ? '1 избран отчет' : n + ' избрани отчета';
    if (all) { all.checked = n > 0 && n === boxes().length; all.indeterminate = n > 0 && n < boxes().length; }
  }
  if (all) all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); update(); });
  boxes().forEach(function (b) { b.addEventListener('change', update); });
  document.getElementById('bulk-clear').addEventListener('click', function () { boxes().forEach(function (b) { b.checked = false; }); update(); });
  document.getElementById('bulk-reimburse').addEventListener('click', async function () {
    var sel = picked();
    if (!sel.length) return;
    var msg = 'Отбелязвате ' + (sel.length === 1 ? '1 отчет' : sel.length + ' отчета') + ' като възстановени. Направете го, след като сте превели парите — доброволците ще получат имейл.';
    if (window._adminConfirm && !(await window._adminConfirm(msg, 'Отбележи'))) return;
    var form = document.getElementById('bulk-form');
    sel.forEach(function (b) { var i = document.createElement('input'); i.type = 'hidden'; i.name = 'ids[]'; i.value = b.value; form.appendChild(i); });
    form.submit();
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-copy-text]');
    if (!b) return;
    var text = b.getAttribute('data-copy-text');
    if (navigator.clipboard) navigator.clipboard.writeText(text);
    var old = b.textContent; b.textContent = 'Копирано ✓';
    setTimeout(function () { b.textContent = old; }, 2000);
  });
})();
</script>
<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-footer.php'; ?>
