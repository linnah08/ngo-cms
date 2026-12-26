<?php
/**
 * Campaigns (feature 'campaign') — several fundraising campaigns side by side.
 *
 * A campaign has a goal, a page and an expense list. Its raised amount is the
 * sum of the paid donation lines tagged with it (one payment may give to
 * several campaigns), plus older orders tagged as a whole (orders.campaign_id:
 * donations, and pledge orders of the old single campaign), so a payment is
 * counted once, less the share the organisation keeps, if it keeps one
 * (campaign_retention.php), plus what the site itself adds (site-extensions
 * 'campaigns'). Its public expenses are
 * hand-typed rows plus volunteer expenses tagged with it — those only once
 * their report is reimbursed, and only as date, expense type and amount: never the
 * volunteer, the young person, the note or the receipt.
 */

require_once dirname(__DIR__) . '/admin/includes/db.php';
require_once __DIR__ . '/volunteers.php';
require_once __DIR__ . '/order_lines.php';

const CAMPAIGN_MAX_GOAL    = 99999999.0;   // DECIMAL(10,2)
const CAMPAIGN_MAX_EXPENSE = 999999.0;

const CAMPAIGN_STATUSES = [
    'draft'     => 'Чернова',
    'active'    => 'Активна',
    'completed' => 'Завършена',
];

require_once __DIR__ . '/campaign_retention.php';

/**
 * The campaign 060_campaigns.sql made from the old single campaign. A site whose
 * old campaign already has another address names it in site.config.php.
 */
if (!defined('CAMPAIGN_LEGACY_SLUG')) define('CAMPAIGN_LEGACY_SLUG', 'kampaniya');

/**
 * Fill in the old single campaign's title, goal and state from its settings.
 * The migration can only leave a placeholder (title ''): settings are encrypted,
 * so SQL can't read them. Runs once per request, and only touches a row whose
 * title is still empty, so an admin's later edits are never overwritten.
 */
function campaign_fill_legacy(string $slug = CAMPAIGN_LEGACY_SLUG): void
{
    $pdo  = get_pdo();
    $stmt = $pdo->prepare("SELECT id FROM campaigns WHERE slug = ? AND title = ''");
    $stmt->execute([$slug]);
    $id = $stmt->fetchColumn();
    if ($id === false) return;

    // Runs on every page that lists campaigns: a failure here is logged, never shown.
    try {
        require_once __DIR__ . '/settings.php';
        $goal = (float) setting_get('campaign_target_eur', '0');
        // Always „Завършена“: the old campaign keeps its own page and checkout
        // (/campaign/), so here it is history — never a second „Дари“ for it.
        $pdo->prepare("UPDATE campaigns SET title = ?, title_en = ?, text = ?, text_en = ?, goal_eur = ?, status = 'completed' WHERE id = ?")->execute([
            setting_get('campaign_title') ?: 'Кампания',
            setting_get('campaign_title_en'),
            setting_get('campaign_description'),
            setting_get('campaign_description_en'),
            is_finite($goal) && $goal > 0 && $goal <= CAMPAIGN_MAX_GOAL ? $goal : 5000,
            (int) $id,
        ]);
    } catch (Throwable $e) {
        error_log('campaign_fill_legacy: ' . $e->getMessage());
    }
}

/**
 * Copy the old single campaign's budget (Admin → Кампания → Бюджет) into its
 * expense list here, once. Only rows ticked as paid are expenses; the old budget
 * kept no dates, so each is dated at the old campaign's end date (or, without
 * one, the day the campaign row was made) — the admin can change it after.
 * Settings are encrypted, so the campaigns migration can't do this in SQL.
 *
 * Never copies over expenses already typed in, and never again once done
 * (setting campaign_budget_copied), so rows the admin later removes stay removed.
 */
function campaign_copy_legacy_budget(string $slug = CAMPAIGN_LEGACY_SLUG): void
{
    // Runs on every page that lists campaigns: a failure here is logged, never shown.
    try {
        require_once __DIR__ . '/settings.php';
        if (setting_get('campaign_budget_copied') === '1') return;

        $pdo = get_pdo();
        $st  = $pdo->prepare('SELECT id, created_at FROM campaigns WHERE slug = ?');
        $st->execute([$slug]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return;   // this site never had the old campaign

        $has = $pdo->prepare('SELECT 1 FROM campaign_expenses WHERE campaign_id = ? LIMIT 1');
        $has->execute([(int) $c['id']]);
        if ($has->fetchColumn() === false) {
            $end    = trim((string) setting_get('campaign_end_date', ''));
            $date   = campaign_valid_date($end) ? $end : substr((string) $c['created_at'], 0, 10);
            $budget = json_decode((string) setting_get('campaign_budget', '[]'), true);

            $ins = $pdo->prepare('INSERT INTO campaign_expenses (campaign_id, expense_date, label, label_en, amount) VALUES (?,?,?,?,?)');
            $pdo->beginTransaction();
            foreach (is_array($budget) ? $budget : [] as $r) {
                if (!is_array($r) || empty($r['paid'])) continue;
                $label  = trim((string) ($r['label'] ?? ''));
                $amount = round((float) ($r['amount_eur'] ?? 0), 2);
                if ($label === '' || !is_finite($amount) || $amount <= 0 || $amount > CAMPAIGN_MAX_EXPENSE) continue;
                $ins->execute([(int) $c['id'], $date, mb_substr($label, 0, 255), mb_substr(trim((string) ($r['label_en'] ?? '')), 0, 255), $amount]);
            }
            $pdo->commit();
        }
        setting_set('campaign_budget_copied', '1');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('campaign_copy_legacy_budget: ' . $e->getMessage());
    }
}

/** The old campaign's id, for tagging its pledge orders; null when this site never had one. */
function campaign_legacy_id(): ?int
{
    try {
        $st = get_pdo()->prepare('SELECT id FROM campaigns WHERE slug = ?');
        $st->execute([CAMPAIGN_LEGACY_SLUG]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    } catch (Throwable) {
        return null;   // before migration 060
    }
}

function campaigns_boot(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    campaign_fill_legacy();
    campaign_copy_legacy_budget();
}

/** All campaigns, open ones first, newest first within each group. */
function campaigns_all(?string $status = null): array
{
    campaigns_boot();
    $sql = 'SELECT * FROM campaigns';
    $args = [];
    if ($status !== null) {
        $sql .= ' WHERE status = ?';
        $args[] = $status;
    }
    $stmt = get_pdo()->prepare($sql . ' ORDER BY created_at DESC, id DESC');
    $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, fn($a, $b) => (int) campaign_is_open($b) <=> (int) campaign_is_open($a));
    return $rows;
}

function campaign_by_slug(string $slug): ?array
{
    campaigns_boot();
    $stmt = get_pdo()->prepare('SELECT * FROM campaigns WHERE slug = ?');
    $stmt->execute([$slug]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function campaign_by_id(int $id): ?array
{
    campaigns_boot();
    $stmt = get_pdo()->prepare('SELECT * FROM campaigns WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Active and not past its end date: takes donations and shows on the homepage. */
function campaign_is_open(array $c): bool
{
    if (($c['status'] ?? '') !== 'active') return false;
    $end = (string) ($c['end_date'] ?? '');
    return $end === '' || $end >= date('Y-m-d');
}

/** Shown to visitors: active or completed (a draft is not public). */
function campaign_is_public(array $c): bool
{
    return in_array($c['status'] ?? '', ['active', 'completed'], true);
}

/**
 * How much of one order went to campaign $id, or null when none of it did.
 *
 * An order's donation lines name their campaign (items JSON: campaign_id), so
 * one payment can be split over several campaigns. An older order whose lines
 * name none counts whole for orders.campaign_id, as before.
 */
function order_campaign_share(array $order, int $id): ?float
{
    $items = json_decode((string) ($order['items'] ?? ''), true);
    $per_line = false;
    $sum      = 0.0;
    $found    = false;
    foreach (is_array($items) ? $items : [] as $line) {
        if (!is_array($line) || !array_key_exists('campaign_id', $line)) continue;
        $per_line = true;
        if (($line['type'] ?? '') === 'donation' && is_numeric($line['campaign_id']) && (int) $line['campaign_id'] === $id) {
            $found = true;
            $sum  += order_line_amount($line);
        }
    }
    if ($per_line) return $found ? round($sum, 2) : null;
    return (int) ($order['campaign_id'] ?? 0) === $id ? round((float) ($order['total_eur'] ?? 0), 2) : null;
}

/**
 * The orders that gave to campaign $id (any payment state unless $paid_only),
 * each with 'campaign_share': its part for this campaign. The LIKE only narrows
 * the rows; order_campaign_share() reads the JSON exactly, so campaign 1 never
 * picks up a line of campaign 12.
 */
function campaign_orders(int $id, bool $paid_only = true): array
{
    // MySQL keeps a JSON column as `"campaign_id": 12`, MariaDB as it was written (`"campaign_id":12`).
    $sql = 'SELECT id, campaign_id, total_eur, items, payment_status, created_at FROM orders WHERE (campaign_id = ? OR items LIKE ? OR items LIKE ?)'
         . ($paid_only ? " AND payment_status = 'paid'" : '');
    $st = get_pdo()->prepare($sql);
    $st->execute([$id, '%"campaign\\_id":' . $id . '%', '%"campaign\\_id": ' . $id . '%']);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $share = order_campaign_share($o, $id);
        if ($share === null) continue;
        $out[] = $o + ['campaign_share' => $share];
    }
    return $out;
}

/**
 * What the campaign has: donors' money less the share the organisation keeps
 * (campaign_kept()), plus whatever the site adds that the share doesn't touch.
 */
function campaign_raised(int $id): float
{
    $m = campaign_money($id);
    return round($m['gross'] - $m['kept'] + $m['extra'], 2);
}

/** Everything donors gave towards the campaign, before the organisation's share. */
function campaign_raised_gross(int $id): float
{
    return campaign_money($id)['gross'];
}

/** What the organisation keeps from it (0 unless Админ → Кампании sets a percent). */
function campaign_kept(int $id): float
{
    return campaign_money($id)['kept'];
}

/** @return array{gross:float, kept:float, extra:float} */
function campaign_money(int $id): array
{
    $gross = $shared = $extra = 0.0;
    foreach (campaign_orders($id) as $o) {
        $gross += $o['campaign_share'];
        if (campaign_retention_applies((string) $o['created_at'])) $shared += $o['campaign_share'];
    }
    $c = campaign_by_id($id);
    foreach ($c ? campaign_extra_rows($c) : [] as $r) {
        if (!$r['shared']) { $extra += $r['amount']; continue; }
        $gross += $r['amount'];
        if (campaign_retention_applies($r['date'])) $shared += $r['amount'];
    }
    $shared = round($shared, 2);
    return ['gross' => round($gross, 2), 'kept' => round($shared - campaign_net($shared), 2), 'extra' => round($extra, 2)];
}

/**
 * Money the site itself counts towards the campaign (site-extensions
 * 'campaigns' → 'income'), as rows of campaign_donation_list(). Two more keys:
 * 'shared' — the organisation's share applies to it, like to a donation — and
 * 'undated' — its date is only a stand-in.
 */
function campaign_extra_rows(array $c): array
{
    require_once __DIR__ . '/site_extensions.php';
    return site_campaign_income($c);
}

/**
 * Every paid donation counted towards the campaign, newest first, for its
 * admin page: online payments and the bank transfers typed in by hand. Each row:
 * date (Y-m-d H:i:s), name, kind ('online' | 'bank', or one of the site's own:
 * campaign_extra_rows()), amount (this campaign's part of the payment, before
 * the organisation's share), order_id, and for a bank transfer the fields its
 * Редактирай / Изтрий need (note, cert_number, cert_not_needed).
 *
 * @return list<array{date:string, name:string, kind:string, amount:float, order_id:?int, note:string, public_name?:string, cert_number:?string, cert_not_needed:bool}>
 */
function campaign_donation_list(int $id): array
{
    $pdo    = get_pdo();
    $orders = campaign_orders($id);
    $c      = campaign_by_id($id);
    $extra  = $c ? campaign_extra_rows($c) : [];
    if (!$orders) return campaign_donation_list_sort($extra);
    $ids  = array_map(fn($o) => (int) $o['id'], $orders);
    $in   = implode(',', array_fill(0, count($ids), '?'));
    $more = $pdo->prepare("SELECT o.id, o.type, o.customer_name, o.created_at, o.invoice_data, o.donation_cert_not_needed_at,
                                  d.formatted_number AS cert_number
                             FROM orders o
                             LEFT JOIN documents d ON d.order_id = o.id AND d.type = 'donation_cert'
                            WHERE o.id IN ($in)");
    $more->execute($ids);
    $info = [];
    foreach ($more->fetchAll(PDO::FETCH_ASSOC) as $r) $info[(int) $r['id']] = $r;

    require_once __DIR__ . '/campaign_bank_donations.php';
    $rows = [];
    foreach ($orders as $o) {
        $r = $info[(int) $o['id']] ?? null;
        if ($r === null) continue;
        $bank = order_is_manual_donation($r);
        $inv  = json_decode((string) $r['invoice_data'], true) ?: [];
        $rows[] = [
            'date'            => (string) $r['created_at'],
            'name'            => (string) $r['customer_name'],
            'kind'            => $bank ? 'bank' : 'online',
            'amount'          => (float) $o['campaign_share'],
            'order_id'        => (int) $o['id'],
            'note'            => $bank ? (string) ($inv['note'] ?? '') : '',
            'public_name'     => $bank ? (string) ($inv['public_name'] ?? '') : '',
            'cert_number'     => $r['cert_number'] !== null ? (string) $r['cert_number'] : null,
            'cert_not_needed' => !empty($r['donation_cert_not_needed_at']),
        ];
    }
    return campaign_donation_list_sort(array_merge($rows, $extra));
}

/**
 * What came in, month by month, for the campaign's public page: the
 * donations, and beside them any money of the site's own that is not a
 * donation ('extra': its kind => amount).
 * Reads the rows of campaign_donation_list() but gives out no
 * donor names — only the company names an admin typed in to be shown
 * ('public_name'). Newest month first; amounts are what donors paid,
 * before the organisation's share.
 *
 * @return list<array{month:string, donations:float, extra:array<string,float>, names:list<string>}> month is 'Y-m',
 *         or '' for a site's own money whose day isn't known
 */
function campaign_income_months(array $rows): array
{
    $months = [];
    foreach ($rows as $r) {
        $key = !empty($r['undated']) ? '' : substr((string) $r['date'], 0, 7);
        $months[$key] ??= ['month' => $key, 'donations' => 0.0, 'extra' => [], 'names' => []];
        if ($r['shared'] ?? true) $months[$key]['donations'] += (float) $r['amount'];
        else $months[$key]['extra'][$r['kind']] = round(($months[$key]['extra'][$r['kind']] ?? 0.0) + (float) $r['amount'], 2);
        $name = (string) ($r['public_name'] ?? '');
        if ($name !== '' && !in_array($name, $months[$key]['names'], true)) $months[$key]['names'][] = $name;
    }
    krsort($months);   // '' (no month known) goes last
    return array_values(array_map(fn($m) => ['donations' => round($m['donations'], 2)] + $m, $months));
}

/** "Ноември 2026" / "November 2026" for 'Y-m'. */
function campaign_month_label(string $month, string $lang): string
{
    [$y, $m] = array_map('intval', explode('-', $month));
    $names = $lang === 'en'
        ? ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
        : ['Януари', 'Февруари', 'Март', 'Април', 'Май', 'Юни', 'Юли', 'Август', 'Септември', 'Октомври', 'Ноември', 'Декември'];
    return ($names[$m - 1] ?? (string) $m) . ' ' . $y;
}

/** The „Вид“ column of campaign_donation_list() rows, in plain words. */
function campaign_donation_kind_label(string $kind): string
{
    $own = ['online' => 'Онлайн', 'bank' => 'Банков превод'];
    if (isset($own[$kind])) return $own[$kind];
    require_once __DIR__ . '/site_extensions.php';
    return site_campaign_kind_label($kind, 'bg');
}

/** Newest first; on the same moment, the higher order first. */
function campaign_donation_list_sort(array $rows): array
{
    usort($rows, fn($a, $b) => [$b['date'], $b['order_id'] ?? 0] <=> [$a['date'], $a['order_id'] ?? 0]);
    return $rows;
}

/** Who receives the campaign's donations: its recipient, else the site's default one. */
function campaign_recipient(array $c): string
{
    require_once __DIR__ . '/site_extensions.php';
    return donation_recipient_clean($c['recipient'] ?? null);
}

function campaign_progress_pct(float $raised, float $goal): int
{
    if ($goal <= 0 || $raised <= 0) return 0;
    return (int) min(100, floor($raised / $goal * 100));
}

/** @return list<array{date:string, label_bg:string, label_en:string, amount:float}> */
function campaign_public_expenses(int $id): array
{
    $pdo  = get_pdo();
    $rows = [];

    // Hand-typed: „Вид — бележка“, or whichever of the two the row has.
    $stmt = $pdo->prepare('SELECT e.expense_date, e.label, e.label_en, e.amount, t.label AS type_label, t.label_en AS type_label_en
                             FROM campaign_expenses e
                             LEFT JOIN campaign_expense_types t ON t.id = e.expense_type_id
                            WHERE e.campaign_id = ?');
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $note_bg = (string) $r['label'];
        $note_en = (string) $r['label_en'] !== '' ? (string) $r['label_en'] : $note_bg;
        $type_bg = (string) ($r['type_label'] ?? '');
        $type_en = (string) ($r['type_label_en'] ?? '') !== '' ? (string) $r['type_label_en'] : $type_bg;
        $rows[] = [
            'date'     => (string) $r['expense_date'],
            'label_bg' => implode(' — ', array_filter([$type_bg, $note_bg], 'strlen')),
            'label_en' => implode(' — ', array_filter([$type_en, $note_en], 'strlen')),
            'amount'   => round((float) $r['amount'], 2),
        ];
    }

    $stmt = $pdo->prepare(
        "SELECT e.expense_date, e.category, e.amount, t.label AS type_label, t.label_en AS type_label_en
           FROM volunteer_expenses e
           JOIN volunteer_reports r ON r.id = e.report_id
           LEFT JOIN campaign_expense_types t ON t.id = e.expense_type_id
          WHERE e.campaign_id = ? AND r.status = 'reimbursed' AND e.amount IS NOT NULL"
    );
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // Without a type (from before types were per campaign): the old fixed name, else „друго“.
        $legacy = VOLUNTEER_LEGACY_CATEGORIES[(string) $r['category']] ?? VOLUNTEER_LEGACY_CATEGORIES['other'];
        $bg     = $r['type_label'] !== null ? (string) $r['type_label'] : $legacy[0];
        $rows[] = [
            'date'     => (string) ($r['expense_date'] ?? ''),
            'label_bg' => $bg,
            'label_en' => $r['type_label'] !== null ? ((string) $r['type_label_en'] !== '' ? (string) $r['type_label_en'] : $bg) : $legacy[1],
            'amount'   => round((float) $r['amount'], 2),
        ];
    }

    usort($rows, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $rows;
}

/**
 * Create ($id null) or update a campaign. Throws InvalidArgumentException with
 * a plain-language message when the data can't be saved.
 */
function campaign_save(array $d, ?int $id = null): int
{
    $slug   = strtolower(trim((string) ($d['slug'] ?? '')));
    $title  = trim((string) ($d['title'] ?? ''));
    $goal   = (float) ($d['goal_eur'] ?? 0);
    $status = (string) ($d['status'] ?? 'draft');
    $end    = trim((string) ($d['end_date'] ?? ''));

    if (!preg_match('/^[a-z0-9-]{2,80}$/', $slug)) {
        throw new InvalidArgumentException('Адресът може да съдържа само малки латински букви, цифри и тирета (поне 2 знака).');
    }
    if ($title === '') {
        throw new InvalidArgumentException('Въведи заглавие на кампанията.');
    }
    if (!is_finite($goal) || $goal <= 0 || $goal > CAMPAIGN_MAX_GOAL) {
        throw new InvalidArgumentException('Целта трябва да е сума над 0 € и под 100 милиона €.');
    }
    if (!array_key_exists($status, CAMPAIGN_STATUSES)) {
        throw new InvalidArgumentException('Невалидно състояние на кампанията.');
    }
    if ($end !== '' && !campaign_valid_date($end)) {
        throw new InvalidArgumentException('Невалидна крайна дата.');
    }

    $pdo  = get_pdo();
    $dup  = $pdo->prepare('SELECT id FROM campaigns WHERE slug = ? AND id <> ?');
    $dup->execute([$slug, (int) $id]);
    if ($dup->fetchColumn() !== false) {
        throw new InvalidArgumentException('Вече има кампания с този адрес — избери друг.');
    }

    // Who receives its donations: only one of the site's recipients is kept
    // (anything else becomes the default one); not given = the default.
    $recipient = null;
    if (isset($d['recipient']) && is_string($d['recipient']) && $d['recipient'] !== '') {
        require_once __DIR__ . '/site_extensions.php';
        $recipient = donation_recipient_clean($d['recipient']);
    }

    $vals = [
        $slug, $title, trim((string) ($d['title_en'] ?? '')),
        (string) ($d['text'] ?? ''), (string) ($d['text_en'] ?? ''),
        trim((string) ($d['image'] ?? '')), $goal, $end === '' ? null : $end, $status, $recipient,
    ];
    if ($id === null) {
        $pdo->prepare('INSERT INTO campaigns (slug,title,title_en,text,text_en,image,goal_eur,end_date,status,recipient) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute($vals);
        return (int) $pdo->lastInsertId();
    }
    $vals[] = $id;
    $pdo->prepare('UPDATE campaigns SET slug=?,title=?,title_en=?,text=?,text_en=?,image=?,goal_eur=?,end_date=?,status=?,recipient=? WHERE id=?')
        ->execute($vals);
    return $id;
}

/**
 * Save a campaign's title and text typed on its public page in Edit mode
 * (admin/inline-save.php, section "campaign:<id>"). $fields is what the editor
 * sends: ['title' => ['bg' => html, 'en' => html], 'text' => [...]]. A field or
 * language it did not send keeps what it had; everything else on the campaign
 * (address, goal, dates, state, photo, expenses) is only changed in Админ → Кампании.
 *
 * The title is plain text. The text is stored as the admin form stores it — the
 * same TinyMCE, open to the same people (admins only) — so a save from the page
 * never strips a font size, anchor or table the admin form put there.
 *
 * @return array{ok: bool, error?: string}
 */
function campaign_inline_save(int $id, array $fields): array
{
    $c = $id > 0 ? campaign_by_id($id) : null;
    if ($c === null) {
        return ['ok' => false, 'error' => 'кампанията не е намерена — може да е изтрита. Презаредете страницата.'];
    }
    require_once __DIR__ . '/ui_wording.php';   // ui_wording_clean(): the page's innerHTML as one line of plain text
    $plain = static fn (mixed $v): string => ui_wording_clean(is_string($v) ? $v : '');
    $rich  = static fn (mixed $v): string => trim(is_string($v) ? $v : '');

    $cols = ['title' => ['title', 'title_en', $plain], 'text' => ['text', 'text_en', $rich]];
    $set  = [];
    foreach ($fields as $field => $values) {
        if (!isset($cols[$field]) || !is_array($values)) continue;
        [$bgCol, $enCol, $clean] = $cols[$field];
        if (array_key_exists('bg', $values)) $set[$bgCol] = $clean($values['bg']);
        if (array_key_exists('en', $values)) $set[$enCol] = $clean($values['en']);
    }
    if (!$set) return ['ok' => false, 'error' => 'този текст не може да се променя оттук.'];
    if (array_key_exists('title', $set) && $set['title'] === '') {
        return ['ok' => false, 'error' => 'заглавието на кампанията (БГ) не може да е празно.'];
    }
    if (mb_strlen($set['title'] ?? '') > 200 || mb_strlen($set['title_en'] ?? '') > 200) {
        return ['ok' => false, 'error' => 'заглавието е твърде дълго (най-много 200 знака).'];
    }

    // Column names come from $cols above, never from the request.
    $sql = 'UPDATE campaigns SET ' . implode(', ', array_map(fn ($k) => "`$k` = ?", array_keys($set))) . ' WHERE id = ?';
    get_pdo()->prepare($sql)->execute([...array_values($set), $id]);
    return ['ok' => true];
}

function campaign_valid_date(string $d): bool
{
    return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * The hand-typed expense rows, checked: empty rows are left out, a row that is
 * only partly right stops the save with a message naming the row (1-based).
 *
 * With $typeKeys (the campaign form: the keys of the types that can be picked,
 * see campaign_expense_type_key_clean) each row needs one of them as 'type',
 * except a row saved before rows had types ('old'). A row with a type may
 * leave its note (label) empty; one without a type needs it. Without
 * $typeKeys a row may carry its type as 'type_id'.
 *
 * @param array<string,mixed>|null $typeKeys key => anything
 * @return list<array{date:string, label:string, label_en:string, amount:float, type:string, type_id:?int}>
 */
function campaign_expenses_clean(array $rows, ?array $typeKeys = null): array
{
    $out = [];
    foreach (array_values($rows) as $i => $r) {
        $date   = trim((string) ($r['date'] ?? ''));
        $label  = trim((string) ($r['label'] ?? ''));
        $en     = trim((string) ($r['label_en'] ?? ''));
        $amount = trim(str_replace([',', ' '], ['.', ''], (string) ($r['amount'] ?? '')));
        $type   = (string) ($r['type'] ?? '');
        $typeId = (int) ($r['type_id'] ?? 0) ?: null;
        if ($date === '' && $label === '' && $en === '' && $amount === '' && $type === '') continue;
        $n = $i + 1;
        if (!campaign_valid_date($date)) throw new InvalidArgumentException("Разход, ред $n: въведи вярна дата.");
        if ($typeKeys !== null) {
            $typeId = null;
            if ($type !== '' && !array_key_exists($type, $typeKeys)) $type = '';
            if ($type === '' && empty($r['old'])) {
                throw new InvalidArgumentException($typeKeys
                    ? "Разход, ред $n: изберете вид."
                    : "Разход, ред $n: изберете вид — първо добавете видове в „Видове разходи“ по-долу.");
            }
        }
        if ($label === '' && $type === '' && $typeId === null) throw new InvalidArgumentException("Разход, ред $n: напиши за какво е разходът.");
        $v = is_numeric($amount) ? (float) $amount : 0.0;
        if (!is_finite($v) || $v <= 0 || $v > CAMPAIGN_MAX_EXPENSE) throw new InvalidArgumentException("Разход, ред $n: сумата трябва да е над 0 € и под 1 милион €.");
        $out[] = ['date' => $date, 'label' => mb_substr($label, 0, 255), 'label_en' => mb_substr($en, 0, 255), 'amount' => round($v, 2),
                  'type' => $type, 'type_id' => $typeId];
    }
    return $out;
}

/**
 * Replace a campaign's hand-typed expense rows. Empty rows are skipped; a bad
 * one throws (see campaign_expenses_clean). A row's type is its 'type_id'.
 *
 * @param list<array{date?:string, label?:string, label_en?:string, amount?:mixed, type_id?:?int}> $rows
 */
function campaign_expenses_replace(int $campaignId, array $rows): void
{
    $pdo = get_pdo();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM campaign_expenses WHERE campaign_id = ?')->execute([$campaignId]);
        $ins = $pdo->prepare('INSERT INTO campaign_expenses (campaign_id, expense_date, label, label_en, amount, expense_type_id) VALUES (?,?,?,?,?,?)');
        foreach (campaign_expenses_clean($rows) as $r) {
            $ins->execute([$campaignId, $r['date'], $r['label'], $r['label_en'], $r['amount'], $r['type_id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Campaigns a volunteer expense can be tagged with: open ones, plus the one it already has. */
function campaigns_for_tagging(?int $currentId = null): array
{
    return array_values(array_filter(
        campaigns_all(),
        fn($c) => campaign_is_open($c) || (int) $c['id'] === (int) $currentId
    ));
}

// ── Public display helpers ───────────────────────────────────────────────────

function campaign_title(array $c, string $lang): string
{
    return $lang === 'en' && trim((string) $c['title_en']) !== '' ? (string) $c['title_en'] : (string) $c['title'];
}

/** Rich text written in the admin (TinyMCE); EN falls back to BG. */
function campaign_text_html(array $c, string $lang): string
{
    return $lang === 'en' && trim(strip_tags((string) $c['text_en'])) !== '' ? (string) $c['text_en'] : (string) $c['text'];
}

/**
 * The campaign text as plain text, cut to about $max characters at a word
 * boundary, with „…“ when cut. Headings are left out (they would run into the
 * sentence after them); other block tags become spaces so paragraphs and list
 * items don't run together.
 */
function campaign_excerpt(array $c, string $lang, int $max = 300): string
{
    $html = preg_replace('~<h([1-6])\b[^>]*>.*?</h\1\s*>~is', ' ', campaign_text_html($c, $lang));
    $html = preg_replace('~<(?:br|/p|/li|/div|/blockquote)\b[^>]*>~i', ' ', (string) $html);
    $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if (mb_strlen($text) <= $max) return $text;
    $cut = mb_substr($text, 0, $max + 1);
    $sp  = mb_strrpos($cut, ' ');
    $cut = $sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : mb_substr($text, 0, $max);
    return rtrim($cut, " \t,;:.-–—") . '…';
}

function campaign_path(array $c, string $lang): string
{
    return ($lang === 'en' ? '/en/campaigns/' : '/kampanii/') . rawurlencode((string) $c['slug']) . '/';
}

function campaign_donate_path(array $c, string $lang): string
{
    return ($lang === 'en' ? '/en/donation/' : '/donation/') . '?campaign=' . rawurlencode((string) $c['slug']);
}

/**
 * The progress bar with „X € от Y € събрани“ under it. Inline styles: used on
 * the campaign pages and the homepage, where main.css may be stale-cached.
 */
function campaign_progress_html(array $c, float $raised, string $lang, bool $compact = false): string
{
    $goal = (float) $c['goal_eur'];
    $pct  = campaign_progress_pct($raised, $goal);
    $label = t_or('campaigns.raised', '{raised} от {goal} събрани', '{raised} raised of {goal}', $lang, ['raised' => format_eur($raised), 'goal' => format_eur($goal)]);
    $h = $compact ? '.5rem' : '.85rem';
    // In a card (a link) the amount below says it all: the bar is decoration there.
    $a11y = $compact ? 'aria-hidden="true"'
        : 'role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pct . '" aria-label="' . h($label) . '"';
    return '<div ' . $a11y
        . ' style="height:' . $h . ';background:#e6ebe9;border-radius:999px;overflow:hidden;">'
        . '<div style="height:100%;width:' . $pct . '%;background:var(--teal,#1f7a6d);border-radius:999px;"></div></div>'
        . '<p style="margin:.45rem 0 0;font-size:' . ($compact ? '.85rem' : '1rem') . ';"><strong>' . h(format_eur($raised)) . '</strong> '
        . h(t_or('campaigns.of_goal', 'от {goal}', 'of {goal}', $lang, ['goal' => format_eur($goal)])) . ' · ' . $pct . '%</p>'
        . campaign_retention_note_html($lang, $compact);
}

// ── Admin helpers ────────────────────────────────────────────────────────────

/** Set the state of several campaigns at once; returns how many rows were asked for. */
function campaigns_bulk_status(array $ids, string $status): int
{
    if (!array_key_exists($status, CAMPAIGN_STATUSES)) return 0;
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    // nosemgrep: tainted-sql-string — IN list is only ? placeholders; ids are int-cast and bound in execute()
    get_pdo()->prepare("UPDATE campaigns SET status = ? WHERE id IN ($in)")->execute(array_merge([$status], $ids));
    return count($ids);
}

/**
 * Why a campaign can't be deleted (money already counted towards it, or
 * expenses tagged with it), or null when it can. Such a campaign is marked
 * „Завършена“ instead, so its history stays.
 */
function campaign_delete_blocker(int $id): ?string
{
    $pdo = get_pdo();
    $orders = count(campaign_orders($id, false));
    $st = $pdo->prepare('SELECT COUNT(*) FROM volunteer_expenses WHERE campaign_id = ?');
    $st->execute([$id]);
    $expenses = (int) $st->fetchColumn();
    if ($orders === 0 && $expenses === 0) return null;
    return 'Кампанията не може да се изтрие — към нея има ' . ($orders > 0 ? 'дарения' : 'разходи на доброволци')
        . '. Отбележи я като „Завършена“: тя ще спре да приема дарения, а историята ѝ ще се запази.';
}

/** The hand-typed expense rows from the edit form (parallel exp_* arrays). */
function campaign_expense_rows_from_post(array $post): array
{
    $rows = [];
    foreach ((array) ($post['exp_date'] ?? []) as $i => $date) {
        $rows[] = [
            'date'     => (string) $date,
            'label'    => (string) ($post['exp_label'][$i] ?? ''),
            'label_en' => (string) ($post['exp_label_en'][$i] ?? ''),
            'amount'   => str_replace([',', ' '], ['.', ''], (string) ($post['exp_amount'][$i] ?? '')),
            'type'     => campaign_expense_type_key_clean($post['exp_type'][$i] ?? ''),
            'old'      => ($post['exp_old'][$i] ?? '') === '1',
        ];
    }
    return $rows;
}

function campaign_delete(int $id): void
{
    get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
}
