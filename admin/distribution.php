<?php
/**
 * Разпространение — stock of a shop product handed out beyond the online shop:
 * produced batches, distributors, hand-overs (with a protocol PDF), distributor
 * sales and payments. Logic lives in includes/distribution.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/distribution.php';

$page_title_admin = 'Разпространение';
$active_nav       = 'distribution';

admin_require_shop();
module_admin_guard('distribution');   // also off while the shop is off (needs)

$pdo = get_pdo();

const DIST_TABS = [
    'batches'      => 'Партиди',
    'records'      => 'Записи',
    'distributors' => 'Дистрибутори',
];
/** Old tab addresses (bookmarks, links in emails) that now open „Записи“. */
const DIST_TAB_ALIASES = ['allocations' => 'records', 'sales' => 'records'];

/** Back to this page on a tab, keeping the list filters. */
function dist_redirect(int $product_id, string $tab, array $keep = []): never
{
    $q = array_filter($keep, fn($v) => $v !== null && $v !== '');
    $_SESSION['dist_flash_at'] = $tab;   // the save message is shown where the page opens
    header('Location: /admin/distribution.php' . ($q ? '?' . http_build_query($q) : '') . '#' . $tab);
    exit;
}

/** Optional trimmed text field from POST, null when empty. */
function dist_post_text(string $key, int $max = 1000): ?string
{
    $v = mb_substr(trim((string) ($_POST[$key] ?? '')), 0, $max);
    return $v === '' ? null : $v;
}

/**
 * The item a form's „Продукт“ dropdown chose: [product_id, variant_id or null].
 * Its value is "<product>_<variant or 0>".
 *
 * @return array{0:int, 1:?int}
 */
function dist_item_key(string $value): array
{
    if (!preg_match('/^(\d+)_(\d+)$/', $value, $m)) return [0, null];
    return [(int) $m[1], (int) $m[2] ?: null];
}

/**
 * Lines of a form with a product dropdown per line (line_item[], line_qty[],
 * and line_price[] when it has prices). A string is the error to show.
 *
 * @return list<array{product_id:int, variant_id:?int, quantity:int, unit_price_eur:float}>|string
 */
function dist_post_lines(): array|string
{
    $items  = (array) ($_POST['line_item'] ?? []);
    $qtys   = (array) ($_POST['line_qty'] ?? []);
    $prices = (array) ($_POST['line_price'] ?? []);
    $lines  = [];
    foreach ($items as $i => $key) {
        [$pid, $vid] = dist_item_key((string) $key);
        $q = trim((string) ($qtys[$i] ?? ''));
        if ($q === '') continue;
        if (!$pid) return 'На един от редовете има брой, но не е избран продукт.';
        $qi = filter_var($q, FILTER_VALIDATE_INT);
        if ($qi === false) return 'Броят трябва да е цяло число.';
        $lines[] = [
            'product_id' => $pid, 'variant_id' => $vid, 'quantity' => $qi,
            'unit_price_eur' => (float) str_replace([',', ' '], ['.', ''], (string) ($prices[$i] ?? '0')),
        ];
    }
    return $lines;
}

/** Ids from a bulk form. */
function dist_post_ids(): array
{
    return array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), fn($v) => $v > 0));
}

/** A DB date as dd.mm.yyyy. */
function dist_date_bg(string $date): string
{
    $ts = strtotime($date);
    return $ts ? date('d.m.Y', $ts) : $date;
}

/** A price typed with a comma or a dot. */
function dist_post_price(string $key): float
{
    return (float) str_replace([',', ' '], ['.', ''], (string) ($_POST[$key] ?? '0'));
}

// ── POST ──────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) { http_response_code(400); exit('Невалидна заявка. Презаредете страницата и опитайте отново.'); }

    $action = (string) ($_POST['action'] ?? '');
    $pid    = 0;
    $keep   = array_intersect_key($_POST, array_flip(['fp', 'rk', 'rd', 'ru', 'rv', 'archived', 'df', 'dq']));
    $keep   = array_map(fn($v) => is_string($v) ? mb_substr($v, 0, 20) : '', $keep);
    $ok     = function (string $msg) { flash_set('success', $msg); };
    $fail   = function (string $msg) { flash_set('error', $msg); };

    switch ($action) {
        case 'set_online_stock':
            $stock = filter_var($_POST['stock'] ?? '', FILTER_VALIDATE_INT);
            [$item_pid, $vid] = dist_item_key((string) ($_POST['item'] ?? ''));
            if (!$item_pid) {
                $fail('Моля изберете продукт.');
            } elseif ($stock === false) {
                $fail('Моля въведете цяло число.');
            } elseif ($err = distribution_item_error($pdo, $item_pid, $vid)) {
                $fail($err);
            } else {
                distribution_set_online_stock($pdo, $item_pid, $vid, (int) $stock);
                $ok('Наличността в онлайн магазина е поправена на ' . (int) $stock . ' бр.');
            }
            dist_redirect($pid, 'batches', $keep);

        case 'add_batch':
            [$item_pid, $vid] = dist_item_key((string) ($_POST['item'] ?? ''));
            $r = $item_pid ? distribution_create_batch($pdo, $item_pid, $vid, (int) ($_POST['quantity'] ?? 0),
                trim((string) ($_POST['produced_on'] ?? '')), dist_post_text('notes'))
                : ['ok' => false, 'error' => 'Моля изберете продукт.'];
            $r['ok'] ? $ok('Партидата е добавена.') : $fail($r['error']);
            dist_redirect($pid, 'batches', $keep);

        case 'update_batch':
            $r = distribution_update_batch($pdo, (int) ($_POST['id'] ?? 0), (int) ($_POST['quantity'] ?? 0),
                trim((string) ($_POST['produced_on'] ?? '')), dist_post_text('notes'));
            $r['ok'] ? $ok('Партидата е запазена.') : $fail($r['error']);
            dist_redirect($pid, 'batches', $keep);

        case 'delete_batch':
            $r = distribution_delete_batch($pdo, (int) ($_POST['id'] ?? 0));
            $r['ok'] ? $ok('Партидата е изтрита.') : $fail($r['error']);
            dist_redirect($pid, 'batches', $keep);

        case 'add_distributor':
        case 'update_distributor':
            $name    = trim((string) ($_POST['name'] ?? ''));
            $company = trim((string) ($_POST['company_number'] ?? ''));
            $email   = dist_post_text('email', 150);
            if ($err = distribution_distributor_error($name, $company, $email)) {
                $fail($err);
            } else {
                $args = [mb_substr($name, 0, 150), $company, dist_post_text('contact_name', 150),
                         dist_post_text('address', 255), $email, dist_post_text('notes')];
                if ($action === 'add_distributor') {
                    distribution_create_distributor($pdo, ...$args);
                    $ok('Дистрибуторът е добавен.');
                } else {
                    distribution_update_distributor($pdo, (int) ($_POST['id'] ?? 0), ...$args);
                    $ok('Дистрибуторът е запазен.');
                }
            }
            dist_redirect($pid, 'distributors', $keep);

        case 'distributors_active':
            $ids    = dist_post_ids();
            $active = ($_POST['active'] ?? '') === '1';
            $n      = distribution_set_distributors_active($pdo, $ids, $active);
            if (!$ids) {
                $fail('Не сте избрали дистрибутори.');
            } else {
                $ok($active ? "Върнати от архива: {$n}." : "Архивирани: {$n}. Записите им остават, само не се предлагат в падащите менюта.");
            }
            dist_redirect($pid, 'distributors', $keep);

        case 'record':
            // The „Записи“ form: what happened decides where the record goes.
            $kind     = in_array($_POST['kind'] ?? '', DISTRIBUTION_RECORD_KINDS, true) ? (string) $_POST['kind'] : '';
            $dist_id  = (int) ($_POST['distributor_id'] ?? 0);
            $date     = trim((string) ($_POST['date'] ?? ''));
            $notes    = dist_post_text('notes');
            $use_shop = !empty($_POST['use_shop_stock']);
            $gift     = ($_POST['gift_type'] ?? '') === 'writeoff' ? 'writeoff' : 'sample';
            $lines    = dist_post_lines();
            $r        = ['ok' => false, 'error' => 'Моля изберете какво записвате.'];
            if (is_string($lines)) {
                $r = ['ok' => false, 'error' => $lines];
            } elseif (in_array($kind, ['distributor', 'dist_sale'], true) && !$dist_id) {
                $r = ['ok' => false, 'error' => 'Моля изберете дистрибутор.'];
            } elseif (in_array($kind, ['personal', 'online', 'distributor'], true)) {
                // One line per product (or variant) — several at once, one protocol for a distributor.
                $r = distribution_allocate_items($pdo, $lines, $kind, $kind === 'distributor' ? $dist_id : null, $date, $notes, $use_shop);
            } elseif ($kind === 'gift') {
                $r = distribution_give_out_many($pdo, $gift, $lines, $date, $gift === 'sample' ? dist_post_text('sample_recipient', 150) : null, $notes, $use_shop);
            } elseif ($kind === 'dist_sale') {
                $paid = !empty($_POST['payment_received']);
                $r = distribution_record_sales_items($pdo, $dist_id, $lines, $date, $paid,
                    $paid ? trim((string) ($_POST['payment_received_on'] ?? '')) : null, $notes);
            }
            if (!$r['ok']) {
                // The form opens again on the same choice, so the fix is one step away.
                $_SESSION['dist_rec_last'] = ['kind' => $kind, 'distributor' => $dist_id, 'gift' => $gift];
                $fail($r['error']);
            } elseif ($kind === 'distributor') {
                $ids = $r['ids'];
                $p   = distribution_issue_protocol($pdo, $ids[0], $_SERVER['DOCUMENT_ROOT'], $ids);
                $p['ok']
                    ? $ok('Записано. Приемо-предавателен протокол № ' . $p['number'] . ' е готов — отворете го от списъка, за да го разпечатате.')
                    : $fail('Даването е записано, но: ' . $p['error']);
            } else {
                $qty = (int) ($r['quantity'] ?? 0);
                $ok(match (true) {
                    $kind === 'personal'  => 'Продажбата е записана — ' . $qty . ' бр.',
                    $kind === 'dist_sale' => 'Продажбата на дистрибутора е записана — ' . $qty . ' бр.',
                    $kind === 'online'    => 'Записано — ' . $qty . ' бр. към онлайн магазина.',
                    $gift === 'sample'    => 'Записани безплатни мостри: ' . $qty . ' бр. за „' . dist_post_text('sample_recipient', 150) . '“.',
                    default               => 'Отписани: ' . $qty . ' бр.',
                });
            }
            dist_redirect($pid, 'records', $keep);

        case 'update_allocation':
            $id = (int) ($_POST['id'] ?? 0);
            $r  = distribution_update_allocation($pdo, $id, (int) ($_POST['quantity'] ?? 0), dist_post_price('unit_price_eur'),
                trim((string) ($_POST['allocated_on'] ?? '')), dist_post_text('notes'), !empty($_POST['use_shop_stock']));
            if (!$r['ok']) {
                $fail($r['error']);
            } else {
                $dest = $pdo->prepare('SELECT destination FROM distribution_allocations WHERE id = ?');
                $dest->execute([$id]);
                if ($dest->fetchColumn() === 'distributor') {
                    // The protocol must always match the record — re-create it under the same number.
                    $p = distribution_issue_protocol($pdo, $id, $_SERVER['DOCUMENT_ROOT']);
                    $p['ok'] ? $ok('Записът и протокол № ' . $p['number'] . ' са обновени.') : $fail('Записът е обновен, но: ' . $p['error']);
                } else {
                    $ok('Записът е обновен.');
                }
            }
            dist_redirect($pid, 'records', $keep);

        case 'delete_allocation':
            $r = distribution_delete_allocation($pdo, (int) ($_POST['id'] ?? 0), $_SERVER['DOCUMENT_ROOT']);
            if (!$r['ok']) {
                $fail($r['error']);
            } elseif (!isset($r['protocol'])) {
                $ok('Записът е изтрит.');
            } elseif ($r['protocol']['removed']) {
                $ok('Записът и протокол № ' . $r['protocol']['number'] . ' са изтрити.');
            } elseif ($r['protocol']['ok']) {
                $ok('Записът е изтрит. Протокол № ' . $r['protocol']['number'] . ' е обновен без него.');
            } else {
                $fail('Записът е изтрит, но: ' . $r['protocol']['error']);
            }
            dist_redirect($pid, 'records', $keep);

        case 'regenerate_protocol':
            $p = distribution_issue_protocol($pdo, (int) ($_POST['id'] ?? 0), $_SERVER['DOCUMENT_ROOT']);
            $p['ok'] ? $ok('Протокол № ' . $p['number'] . ' е създаден отново.') : $fail($p['error']);
            dist_redirect($pid, 'records', $keep);

        case 'update_sale':
            $paid = !empty($_POST['payment_received']);
            $r = distribution_update_sale(
                $pdo, (int) ($_POST['id'] ?? 0), (int) ($_POST['quantity'] ?? 0), trim((string) ($_POST['sale_date'] ?? '')),
                $paid, $paid ? trim((string) ($_POST['payment_received_on'] ?? '')) : null, dist_post_text('notes')
            );
            $r['ok'] ? $ok('Продажбата е запазена.') : $fail($r['error']);
            dist_redirect($pid, 'records', $keep);

        case 'delete_sale':
            $r = distribution_delete_sale($pdo, (int) ($_POST['id'] ?? 0));
            $r['ok'] ? $ok('Продажбата е изтрита.') : $fail($r['error']);
            dist_redirect($pid, 'records', $keep);

        case 'sales_paid':
            $ids  = dist_post_ids();
            $paid = ($_POST['paid'] ?? '') === '1';
            if (!$ids) {
                $fail('Не сте избрали продажби.');
            } else {
                $n = distribution_set_sales_paid($pdo, $ids, $paid, date('Y-m-d'));
                $ok($paid ? "Отбелязани като платени: {$n}." : "Отбелязани като неплатени: {$n}.");
            }
            dist_redirect($pid, 'records', $keep);
    }

    $fail('Непознато действие.');
    dist_redirect($pid, 'batches');
}

// ── Page data ─────────────────────────────────────────────────────────────────
$products = distribution_products($pdo);
$sumup    = distribution_sumup_sold($pdo);
$overview = distribution_overview($pdo, $sumup);
$today    = date('Y-m-d');

// Every item the forms' „Продукт“ dropdowns offer — one per product, or per variant.
// Choosing one changes only that form: nothing reloads.
$all_items = [];   // "<product>_<variant or 0>" => label, price, unallocated, in the shop
foreach ($products as $p) {
    foreach (distribution_product_items($pdo, $p) as $it) {
        if (!$it['active']) continue;
        $vid   = $it['variant_id'];
        $multi = $p['type'] === 'variant';
        $all_items[(int) $p['id'] . '_' . (int) $vid] = [
            'product'   => (int) $p['id'],
            'group'     => (string) $p['name_bg'] . ((int) $p['active'] ? '' : ' (неактивен)'),
            'label'     => $multi ? $p['name_bg'] . ' — ' . $it['label'] : (string) $p['name_bg'],
            'short'     => $multi ? (string) $it['label'] : (string) $p['name_bg'],
            'multi'     => $multi,
            'price'     => number_format((float) $p['price_eur'], 2, '.', ''),
            'available' => max(0, distribution_available($pdo, (int) $p['id'], $vid)),
            'shop'      => max(0, distribution_online_stock($pdo, (int) $p['id'], $vid)),
        ];
    }
}
$item_label = fn(array $row): string => $row['variant_label'] !== null && $row['variant_label'] !== ''
    ? $row['product_name'] . ' — ' . $row['variant_label'] : (string) $row['product_name'];

// List filters (GET), all narrowed on the server. „fp“ narrows a tab's list to one product.
$f_prod    = (int) ($_GET['fp'] ?? 0);
$f_product = $f_prod ? distribution_product($pdo, $f_prod) : null;
if (!$f_product) $f_prod = 0;
$f_items   = $f_product && $f_product['type'] === 'variant' ? distribution_product_items($pdo, $f_product) : [];
$f_rec_k   = in_array($_GET['rk'] ?? '', DISTRIBUTION_RECORD_KINDS, true) ? (string) $_GET['rk'] : '';
$f_rec_d   = (int) ($_GET['rd'] ?? 0);
$f_rec_u   = ($_GET['ru'] ?? '') === '1';
$f_rec_v   = $f_items ? (int) ($_GET['rv'] ?? 0) : 0;
$f_arch    = ($_GET['archived'] ?? '') === '1';
$f_dist    = in_array($_GET['df'] ?? '', ['holding', 'unpaid'], true) ? $_GET['df'] : '';
$f_dist_q  = mb_substr(trim((string) ($_GET['dq'] ?? '')), 0, 100);
$keep_get  = array_filter(['fp' => $f_prod ?: '', 'rk' => $f_rec_k, 'rd' => $f_rec_d ?: '', 'ru' => $f_rec_u ? '1' : '',
                           'rv' => $f_rec_v ?: '', 'archived' => $f_arch ? '1' : '', 'df' => $f_dist, 'dq' => $f_dist_q],
                          fn($v) => $v !== '');

$all_distributors    = $pdo->query('SELECT * FROM distribution_distributors ORDER BY active DESC, name')->fetchAll();
$active_distributors = array_values(array_filter($all_distributors, fn($d) => (int) $d['active'] === 1));

$name_join = 'JOIN products p ON p.id = %1$s.product_id LEFT JOIN product_variants pv ON pv.id = %1$s.variant_id';
$name_cols = 'p.name_bg AS product_name, pv.label_bg AS variant_label';

$where  = $f_prod ? ['b.product_id = ?'] : ['1 = 1'];
$stmt = $pdo->prepare(
    "SELECT b.*, $name_cols FROM distribution_batches b " . sprintf($name_join, 'b')
    . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY b.produced_on DESC, b.id DESC'
);
$stmt->execute($f_prod ? [$f_prod] : []);
$batches = $stmt->fetchAll();

// „Всички записи“: hand-overs and distributor sales in one list, newest first.
$records = distribution_records($pdo, [
    'product_id' => $f_prod, 'variant_id' => $f_rec_v, 'kind' => $f_rec_k, 'distributor_id' => $f_rec_d, 'unpaid' => $f_rec_u,
]);
$rec_filtered = $f_prod || $f_rec_k || $f_rec_d || $f_rec_u || $f_rec_v;

// Distributors with their numbers — all products together, or the filtered one.
$totals = distribution_distributor_totals($pdo, $f_prod ?: null);
$distributor_rows = [];
foreach ($all_distributors as $d) {
    if (!$f_arch && !(int) $d['active']) continue;
    $distributor_rows[] = $d + ($totals[(int) $d['id']] ?? ['allocated' => 0, 'sold' => 0, 'unsold' => 0, 'paid_qty' => 0, 'unpaid_qty' => 0]);
}
$distributor_count = count($distributor_rows);
$distributor_rows  = array_values(array_filter($distributor_rows, function (array $d) use ($f_dist, $f_dist_q): bool {
    if ($f_dist === 'holding' && (int) $d['unsold'] <= 0) return false;
    if ($f_dist === 'unpaid' && (int) $d['unpaid_qty'] <= 0) return false;
    if ($f_dist_q !== '') {
        $hay = mb_strtolower(implode(' ', [$d['name'], $d['company_number'], $d['contact_name'], $d['address'], $d['email']]));
        if (!str_contains($hay, mb_strtolower($f_dist_q))) return false;
    }
    return true;
}));
$archived_count = count($all_distributors) - count($active_distributors);

// What each distributor still holds, per item — the sale form shows only those.
$holdings = distribution_distributor_holdings($pdo);

// The „Какво записвате?“ choices: icon, title, what it covers.
$rec_kinds = [
    'personal'    => ['🛍️', 'Продадох лично', 'на базар, на ръка, на събитие'],
    'distributor' => ['📦', 'Дадох на дистрибутор', 'прави се протокол за подпис'],
    'dist_sale'   => ['🧾', 'Дистрибутор продаде', 'и дали е платил'],
    'online'      => ['🌐', 'Пратих към онлайн магазина', 'бройките стават за продажба'],
    'gift'        => ['🎁', 'Подарих или отписах', 'мостри, повредени, изгубени'],
];
// How a record shows in the list: icon, text, colours (text / border / background, AA on white).
$rec_badges = [
    'personal'    => ['🛍️', 'Лична продажба',          '#065f46', '#10b981', '#ecfdf5'],
    'distributor' => ['📦', 'Дадено на дистрибутор',   '#1e3a8a', '#60a5fa', '#eff6ff'],
    'dist_sale'   => ['🧾', 'Продажба от дистрибутор', '#5b21b6', '#a78bfa', '#f5f3ff'],
    'online'      => ['🌐', 'Към онлайн магазина',     '#115e59', '#2dd4bf', '#f0fdfa'],
    'sample'      => ['🎁', 'Подарък',                 '#9a3412', '#fb923c', '#fff7ed'],
    'writeoff'    => ['🗑️', 'Отписано',                '#374151', '#9ca3af', '#f9fafb'],
];
// Where the form opens: on the choice that just failed, else on „Продадох лично“.
$rec_last = (array) ($_SESSION['dist_rec_last'] ?? []);
unset($_SESSION['dist_rec_last']);
$rec_kind = in_array($rec_last['kind'] ?? '', DISTRIBUTION_RECORD_KINDS, true) ? $rec_last['kind'] : 'personal';
$rec_dist = (int) ($rec_last['distributor'] ?? 0);
$rec_gift = ($rec_last['gift'] ?? '') === 'writeoff' ? 'writeoff' : 'sample';

$page_head_extra = '<style>
.dist-page input[type=number],.dist-page input[type=date],.dist-page input[type=email],.dist-page select{padding:.5rem .75rem;border:1px solid #6b7280;border-radius:6px;font-size:.9rem;font-family:inherit;background:#fff;min-height:44px;box-sizing:border-box;}
.dist-page .admin-form-grid input[type=text]{border-color:#6b7280;min-height:44px;box-sizing:border-box;}
/* A label that wraps onto two lines (a long hint, a narrow column) must not push its box below the
   others in the row: every box sits at the bottom of its equal-height grid cell. Only here, because
   other pages put a Translate button under some boxes, which this would push out of line. */
.dist-page .admin-form-grid label>input,.dist-page .admin-form-grid label>select,.dist-page .admin-form-grid label>textarea{margin-top:auto;}
.dist-page input:focus-visible,.dist-page select:focus-visible,.dist-page button:focus-visible,.dist-page a:focus-visible{outline:3px solid #1b998b;outline-offset:2px;}
.dist-page .dist-hint{font-size:.8rem;font-weight:400;color:#4b5563;}
/* Single-row forms: the site-wide label margin pushed the fields above the button, and the variant picker came unstyled. */
.dist-page .dist-inline label{display:flex;flex-direction:column;gap:.35rem;font-weight:600;font-size:.875rem;color:var(--text);margin:0;}
.dist-page .dist-inline .btn{min-height:44px;}
.dist-page [hidden]{display:none!important;}
/* „Записи“ — one field pattern so every row lines up: a one-line title of fixed height,
   indented to start where the text inside the box starts, then a 44px box. */
.dist-page .rec-f{display:flex;flex-direction:column;gap:.4rem;margin:0;min-width:0;text-transform:none;letter-spacing:normal;}
.dist-page .rec-lt{display:block;height:1.25rem;line-height:1.25rem;padding-left:calc(1rem + 1px);white-space:nowrap;font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--text);}
.dist-page .rec-opt{font-weight:400;text-transform:none;letter-spacing:normal;color:#4b5563;}
.dist-page .rec-f input,.dist-page .rec-f select{width:100%;height:44px;min-height:44px;margin:0;padding:0 1rem;font-size:1rem;border:1px solid #6b7280;border-radius:6px;box-sizing:border-box;background:#fff;}
.dist-page .rec-f select{padding-right:2.5rem;background:#fff url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2712%27 height=%278%27 viewBox=%270 0 12 8%27%3E%3Cpath d=%27M1 1l5 5 5-5%27 fill=%27none%27 stroke=%27%23374151%27 stroke-width=%272%27/%3E%3C/svg%3E") no-repeat right 1rem center;cursor:pointer;}
.dist-page .rec-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(14rem,1fr));gap:1rem 1.25rem;align-items:start;}
.dist-page .rec-check,.dist-page .rec-filters .rec-check{display:flex;flex-direction:row;align-items:center;gap:.6rem;margin:0;font-size:1rem;font-weight:400;text-transform:none;letter-spacing:normal;color:var(--text);cursor:pointer;}
.dist-page .rec-check input{width:22px;height:22px;margin:0;accent-color:#14796d;flex:none;}
.dist-page .rec-kinds{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:.75rem;}
.dist-page .rec-kind{grid-column:span 2;display:flex;position:relative;}
.dist-page .rec-kind:nth-child(4),.dist-page .rec-kind:nth-child(5){grid-column:span 3;}
@media (min-width:1500px){.dist-page .rec-kinds{grid-template-columns:repeat(5,minmax(0,1fr));}.dist-page .rec-kind,.dist-page .rec-kind:nth-child(4),.dist-page .rec-kind:nth-child(5){grid-column:auto;}}
@media (max-width:700px){.dist-page .rec-kinds{grid-template-columns:1fr;}.dist-page .rec-kind,.dist-page .rec-kind:nth-child(4),.dist-page .rec-kind:nth-child(5){grid-column:auto;}}
.dist-page .rec-kind input{position:absolute;top:0;left:0;width:1px;height:1px;opacity:0;margin:0;}
.dist-page .rec-kind label{flex:1;display:flex;gap:.6rem;align-items:flex-start;margin:0;padding:.8rem 2.4rem .8rem .9rem;min-height:64px;box-sizing:border-box;border:2px solid #9ca3af;border-radius:10px;background:#fff;cursor:pointer;text-transform:none;letter-spacing:normal;font-size:1rem;color:var(--text);}
.dist-page .rec-kind strong{display:block;font-size:.95rem;}
.dist-page .rec-kind small{display:block;margin-top:.15rem;font-size:.8rem;color:#4b5563;}
.dist-page .rec-kind input:checked+label{border-color:#14796d;background:#e8f6f4;box-shadow:inset 0 0 0 1px #14796d;}
.dist-page .rec-kind input:checked+label::after{content:"✓";position:absolute;top:.6rem;right:.7rem;width:1.4rem;height:1.4rem;border-radius:50%;background:#14796d;color:#fff;font-size:.8rem;font-weight:700;display:flex;align-items:center;justify-content:center;}
.dist-page .rec-kind input:focus-visible+label{outline:3px solid #1b998b;outline-offset:2px;}
.dist-page .rec-line{display:grid;grid-template-columns:minmax(0,1fr) 7rem 11rem auto;gap:.4rem 1.25rem;align-items:end;padding:.75rem 0;border-bottom:1px solid var(--border);}
.dist-page .rec-noprice .rec-line{grid-template-columns:minmax(0,1fr) 7rem auto;}
.dist-page .rec-noprice .rec-price{display:none;}
.dist-page .rec-rm{height:44px;display:inline-flex;align-items:center;justify-self:start;margin:0;font-size:.95rem;}
.dist-page .rec-have{display:block;padding-left:calc(1rem + 1px);margin:0;min-height:1.2em;font-size:.85rem;font-weight:400;color:#4b5563;text-transform:none;letter-spacing:normal;}
.dist-page .rec-line .rec-have{grid-column:1/-1;}
@media (max-width:700px){.dist-page .rec-line,.dist-page .rec-noprice .rec-line{grid-template-columns:1fr 1fr;}.dist-page .rec-line .rec-prod,.dist-page .rec-line .rec-rm{grid-column:1/-1;}}
.dist-page .rec-table td{vertical-align:middle;}
</style>';

require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-header.php';

/** <option>s of every item, grouped by product when it has variants. */
$item_options = function (string $selected = '') use ($all_items): string {
    $html = '<option value="">— Изберете продукт —</option>';
    $open = null;
    foreach ($all_items as $key => $it) {
        $group = $it['multi'] ? $it['group'] : null;
        if ($group !== $open) {
            if ($open !== null) $html .= '</optgroup>';
            if ($group !== null) $html .= '<optgroup label="' . h($group) . '">';
            $open = $group;
        }
        $html .= '<option value="' . h($key) . '"' . ($key === $selected ? ' selected' : '') . '>'
               . h($it['multi'] ? $it['label'] : $it['group']) . '</option>';
    }
    return $html . ($open !== null ? '</optgroup>' : '');
};

/** The „Продукт“ filter of a tab's list (fp) — narrows the list below, nothing else. */
$product_filter = function (string $id) use ($products, $f_prod): string {
    $html = '<label for="' . h($id) . '" style="display:flex;flex-direction:column;gap:.35rem;font-weight:600;font-size:.875rem;">Продукт'
          . '<select name="fp" id="' . h($id) . '"><option value="">Всички продукти</option>';
    foreach ($products as $p) {
        $html .= '<option value="' . (int) $p['id'] . '"' . ((int) $p['id'] === $f_prod ? ' selected' : '') . '>'
               . h($p['name_bg']) . ((int) $p['active'] ? '' : ' (неактивен)') . '</option>';
    }
    return $html . '</select></label>';
};

/**
 * One product line of the „Записи“ form: product, quantity, price and „Махни реда“
 * on one row, the stock hint on its own row below. JS clones the <template>.
 */
$rec_line = function (string $n) use ($item_options): string {
    $id = 'recLine' . $n;
    return '<div class="rec-line">'
         . '<label class="rec-f rec-prod" for="' . $id . 'Item"><span class="rec-lt">Продукт</span>'
         . '<select name="line_item[]" id="' . $id . 'Item" data-line-item aria-describedby="' . $id . 'Hint">' . $item_options() . '</select></label>'
         . '<label class="rec-f" for="' . $id . 'Qty"><span class="rec-lt">Брой</span>'
         . '<input type="number" name="line_qty[]" id="' . $id . 'Qty" min="1" step="1" inputmode="numeric" data-line-qty aria-describedby="' . $id . 'Hint"></label>'
         . '<label class="rec-f rec-price" for="' . $id . 'Price"><span class="rec-lt">Цена за брой (€)</span>'
         . '<input type="text" inputmode="decimal" name="line_price[]" id="' . $id . 'Price" data-line-price></label>'
         . '<button type="button" class="btn-link rec-rm" data-line-remove>Махни реда</button>'
         . '<p class="rec-have" id="' . $id . 'Hint" data-line-hint aria-live="polite"></p>'
         . '</div>';
};

/** Hidden fields every form on the page carries. */
$common = function () use ($keep_get): string {
    $html = csrf_field();
    foreach ($keep_get as $k => $v) $html .= '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
    return $html;
};

/** Confirm text for deleting an allocation row — says what happens to stock and the protocol. */
$alloc_delete_msg = function (array $a): string {
    $msg = 'Изтриване на записа от ' . dist_date_bg((string) $a['allocated_on']) . ' (' . (int) $a['quantity'] . ' бр.)? '
         . 'Бройките се връщат като неразпределени.';
    if (in_array($a['destination'], ['online', 'personal', 'distributor'], true)) {
        $msg .= ' Наличността в онлайн магазина не се променя — ако трябва, поправете я горе.';
    }
    if ($a['protocol_file_path']) {
        $msg .= ' Протокол № ' . $a['protocol_formatted_number'] . ' ще бъде изтрит или обновен без този ред; номерът му няма да се използва отново. Ако вече е подписан, отбележете това на хартия.';
    }
    return $msg . ' Това не може да се върне.';
};

$box = 'background:#fff;border:1px solid var(--border);border-radius:var(--radius-lg);padding:1.25rem;margin-bottom:1.5rem;';
?>
<div class="dist-page">

<div class="admin-page-header" style="display:flex;flex-wrap:wrap;gap:1rem;align-items:center;justify-content:space-between;">
  <h1 style="margin:0;">Разпространение</h1>
  <a href="/admin/products.php" class="btn btn--outline">← Продукти</a>
</div>

<?php
// Save messages sit right above the tabs: after a save the page scrolls to the
// tabs, so a message at the top of the page was out of sight — an error there
// looked like a save that silently did nothing.
$flash_at = (string) ($_SESSION['dist_flash_at'] ?? '');
unset($_SESSION['dist_flash_at']);
$flash_box = function (): void {
    static $done = false;   // shown once: above the stock table or, otherwise, above the tabs
    if ($done) return;
    $done = true; ?>
<div role="status" aria-live="polite" id="distFlash">
<?php foreach (flash_get() as $_flash): ?>
  <div class="admin-alert admin-alert--<?= h($_flash['type']) ?>" style="margin-bottom:1.5rem;">
    <strong><?= $_flash['type'] === 'error' ? '⚠ Не е записано: ' : '✓ ' ?></strong><?= h($_flash['message']) ?>
  </div>
<?php endforeach; ?>
</div>
<?php }; ?>

<?php if (!$products): $flash_box(); ?>
  <div style="<?= $box ?>">
    <p style="margin:0;">Още няма продукти. Първо <a href="/admin/product-edit.php">добавете продукт</a> — после тук ще може да следите колко бройки сте произвели и на кого сте ги дали.</p>
  </div>
<?php else: ?>

<p class="admin-meta" style="max-width:70ch;">
  Тук следите стока, която раздавате и извън онлайн магазина: колко бройки сте произвели (партиди), на кого сте ги дали
  (дистрибутори, магазина, лично продадени, подаръци) и какво са продали и платили дистрибуторите — всичко това в „Записи“.
</p>

<!-- ── All products at a glance + samples / write-off for several at once ─────── -->
<?php if ($overview): ?>
<?php
  $ov_n        = fn(int $v): string => number_format($v, 0, ',', ' ');
  $ov_writeoff = array_sum(array_map(fn($o) => (int) ($o['total']['to_writeoff'] ?? 0), $overview)) > 0;
  // The SumUp column shows once any item was sold through a card reader.
  $ov_sumup    = array_sum(array_map(fn($o) => (int) ($o['total']['sold_sumup'] ?? 0), $overview)) > 0;
  $ov_cell     = 'text-align:right;font-variant-numeric:tabular-nums;';
  $ov_rowhead  = 'text-align:left;font-weight:600;text-transform:none;letter-spacing:normal;font-size:.95rem;color:var(--text);background:transparent;';
  /** One row of numbers; $s is an item or a product total. */
  $ov_numbers  = function (array $s, bool $bold) use ($ov_n, $ov_writeoff, $ov_sumup, $ov_cell): string {
      $w    = $bold ? 'font-weight:700;' : '';
      $html = '<td style="' . $ov_cell . $w . '">' . $ov_n((int) $s['produced']) . '</td>'
            . '<td style="' . $ov_cell . $w . '">' . $ov_n((int) $s['sold']) . '</td>';
      if ($ov_sumup) $html .= '<td style="' . $ov_cell . $w . '">' . $ov_n((int) ($s['sold_sumup'] ?? 0)) . '</td>';
      $html .= '<td style="' . $ov_cell . $w . '">' . $ov_n((int) $s['to_samples']) . '</td>';
      if ($ov_writeoff) $html .= '<td style="' . $ov_cell . $w . '">' . $ov_n((int) ($s['to_writeoff'] ?? 0)) . '</td>';
      $html .= '<td style="' . $ov_cell . '"><strong>' . $ov_n((int) $s['remaining']) . '</strong>';
      if ((int) $s['with_distributors'] > 0) {
          $html .= '<br><span class="dist-hint">+ ' . $ov_n((int) $s['with_distributors']) . ' при дистрибутори</span>';
      }
      return $html . '</td>';
  };
?>
<?php if ($flash_at === 'stock-all') $flash_box(); ?>
<section id="stock-all" style="<?= $box ?>padding:1.5rem;" aria-labelledby="distAllTitle">
  <h2 id="distAllTitle" style="font-size:1.15rem;margin:0 0 .35rem;">Наличност — всички продукти</h2>
  <p class="dist-hint" style="margin:0 0 1rem;max-width:75ch;line-height:1.55;">
    „Продадени“ е всичко продадено — онлайн, лично и от дистрибуторите. „Налични за продажба“ е това, което още е при вас:
    в склада и в онлайн магазина. Бройките, дадени на дистрибутори и още непродадени, са отделно.
    <?php if ($ov_sumup): ?>„SumUp“ е колко от продадените са платени с карта на терминала SumUp — те вече са вътре в „Продадени“.
    Продажба, която чака да изберете продукта в страницата SumUp, се брои, след като го изберете.<?php endif; ?>
  </p>
  <div class="admin-table-wrap" style="max-height:none;">
    <table class="admin-table" style="font-variant-numeric:tabular-nums;">
      <caption style="position:absolute;left:-9999px;">Произведени, продадени<?= $ov_sumup ? ' (от тях със SumUp)' : '' ?>, подарени и налични бройки по продукти</caption>
      <thead><tr>
        <th scope="col" style="min-width:12rem;">Продукт</th>
        <th scope="col" style="text-align:right;">Произведени</th>
        <th scope="col" style="text-align:right;">Продадени</th>
        <?php if ($ov_sumup): ?><th scope="col" style="text-align:right;">SumUp</th><?php endif; ?>
        <th scope="col" style="text-align:right;">Подарени</th>
        <?php if ($ov_writeoff): ?><th scope="col" style="text-align:right;">Отписани</th><?php endif; ?>
        <th scope="col" style="text-align:right;">Налични за продажба</th>
      </tr></thead>
      <tbody>
      <?php foreach ($overview as $o): $op = $o['product']; $is_var = $op['type'] === 'variant'; ?>
        <tr>
          <th scope="row" style="<?= $ov_rowhead ?>">
            <a href="/admin/distribution.php?product=<?= (int) $op['id'] ?>"><?= h($op['name_bg']) ?></a><?= $op['active'] ? '' : ' <span class="dist-hint">(неактивен)</span>' ?>
          </th>
          <?= $ov_numbers($o['total'] + ['produced' => 0, 'sold' => 0, 'sold_sumup' => 0, 'to_samples' => 0, 'remaining' => 0, 'with_distributors' => 0], $is_var) ?>
        </tr>
        <?php if ($is_var && count($o['items']) > 1): // one variant would just repeat the product's row
          foreach ($o['items'] as $it): ?>
        <tr>
          <th scope="row" style="<?= $ov_rowhead ?>font-weight:400;padding-left:2rem;">
            <?= h($it['label']) ?><?= $it['active'] ? '' : ' <span class="dist-hint">(скрит)</span>' ?>
          </th>
          <?= $ov_numbers($it, false) ?>
        </tr>
        <?php endforeach; endif; ?>
      <?php endforeach; ?>
      </tbody>
      <?php if (count($overview) > 1):
        // Sum of the product rows only — variant rows are already inside their product's row.
        $ov_sum = ['produced' => 0, 'sold' => 0, 'sold_sumup' => 0, 'to_samples' => 0, 'to_writeoff' => 0, 'remaining' => 0, 'with_distributors' => 0];
        foreach ($overview as $o) foreach ($ov_sum as $k => $_) $ov_sum[$k] += (int) ($o['total'][$k] ?? 0);
      ?>
      <tfoot>
        <tr style="border-top:2px solid var(--text);">
          <th scope="row" style="<?= $ov_rowhead ?>font-weight:700;">Общо</th>
          <?= $ov_numbers($ov_sum, true) ?>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>

</section>
<?php endif; ?>

<?php
  $n = fn(int $v): string => number_format($v, 0, ',', ' ');
  $surplus = [];
  foreach ($overview as $o) foreach ($o['items'] as $it) {
      if ($it['shop_surplus'] > 0) $surplus[] = ['label' => count($o['items']) > 1 || $o['product']['type'] === 'variant' ? $o['product']['name_bg'] . ' — ' . $it['label'] : $o['product']['name_bg']] + $it;
  }
?>
<?php foreach ($surplus as $it): ?>
  <p role="note" style="margin:0 0 1rem;padding:.75rem 1rem;border:1px solid #b45309;border-radius:8px;background:#fffbeb;font-size:.875rem;line-height:1.5;">
    <strong>⚠ Сметката не излиза за „<?= h($it['label']) ?>“:</strong>
    в онлайн магазина има <?= $n((int) $it['online_stock']) ?> бр., а като изпратени към магазина са записани само <?= $n((int) $it['to_online']) ?> бр.
    Запишете останалите <?= $n((int) $it['shop_surplus']) ?> бр. в „Записи“ → „Пратих към онлайн магазина“, без отметката за наличността в магазина.
  </p>
<?php endforeach; ?>

<?php $flash_box(); ?>

<!-- ── Tabs ───────────────────────────────────────────────────────────────── -->
<nav aria-label="Раздели" id="distTabs" style="display:flex;flex-wrap:wrap;gap:.25rem;border-bottom:2px solid var(--border);margin-bottom:1rem;">
  <?php foreach (DIST_TABS as $key => $label): ?>
    <a href="#<?= $key ?>" data-tab="<?= $key ?>"
       style="padding:.7rem 1rem;min-height:44px;box-sizing:border-box;text-decoration:none;color:var(--text);font-weight:600;border-bottom:3px solid transparent;margin-bottom:-2px;"><?= h($label) ?></a>
  <?php endforeach; ?>
</nav>

<!-- ── Batches ────────────────────────────────────────────────────────────── -->
<section class="dist-panel" data-panel="batches" id="panel-batches" style="<?= $box ?>" aria-labelledby="h-batches">
  <h2 id="h-batches" style="font-size:1.1rem;margin:0 0 .5rem;">Партиди</h2>
  <p class="dist-hint" style="margin:0 0 1rem;">Всяка нова доставка или производство (напр. отпечатан тираж) — колко бройки и кога.</p>
  <form method="post">
    <?= $common() ?>
    <input type="hidden" name="action" value="add_batch">
    <div class="admin-form-grid">
      <label for="batchItem">Продукт<select name="item" id="batchItem" required><?= $item_options() ?></select></label>
      <label for="batchQty">Количество (бр.)<input type="number" name="quantity" id="batchQty" min="1" step="1" required></label>
      <label for="batchDate">Дата<input type="date" name="produced_on" id="batchDate" value="<?= h($today) ?>" required></label>
      <label for="batchNotes"><span>Бележка <span class="dist-hint">(по желание)</span></span><input type="text" name="notes" id="batchNotes" maxlength="1000"></label>
    </div>
    <button type="submit" class="btn btn--primary" style="margin-top:1rem;">+ Добави партида</button>
  </form>

  <details style="margin-top:1.25rem;border-top:1px solid var(--border);padding-top:.5rem;">
    <summary style="cursor:pointer;font-weight:600;font-size:.9rem;padding:.7rem 0;">Поправи наличността в онлайн магазина (след преброяване)</summary>
    <p class="dist-hint" style="margin:.5rem 0 0;line-height:1.55;">
      Въведете колко бройки има в магазина в момента. Клиентите купуват от това число и то намалява само с всяка поръчка.
    </p>
    <form method="post" class="dist-inline" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;margin-top:.75rem;">
      <?= $common() ?>
      <input type="hidden" name="action" value="set_online_stock">
      <label for="stockItem" style="flex:1 1 16rem;">Продукт<select name="item" id="stockItem" required><?= $item_options() ?></select></label>
      <label for="distStockQty">Брой в онлайн магазина сега
        <input type="number" name="stock" id="distStockQty" step="1" required aria-describedby="distStockHint">
        <span class="dist-hint" id="distStockHint" aria-live="polite"></span>
      </label>
      <button type="submit" class="btn btn--outline">Поправи наличността</button>
    </form>
  </details>

  <form method="get" action="/admin/distribution.php#batches" class="dist-inline" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;margin-top:1.75rem;padding-top:1rem;border-top:1px solid var(--border);">
    <?= $product_filter('fBatchP') ?>
    <button type="submit" class="btn btn--outline">Филтрирай</button>
    <?php if ($f_prod): ?><a href="/admin/distribution.php#batches" class="btn-link" style="min-height:44px;display:inline-flex;align-items:center;">Изчисти филтъра</a><?php endif; ?>
  </form>

  <?php if ($batches): ?>
  <div class="admin-table-wrap" style="margin-top:1.5rem;">
    <table class="admin-table">
      <thead><tr><th scope="col">Дата</th><th scope="col">Продукт</th><th scope="col">Количество</th><th scope="col">Бележка</th><th scope="col"><span class="visually-hidden" style="position:absolute;left:-9999px;">Действия</span></th></tr></thead>
      <tbody>
      <?php foreach ($batches as $b): $eid = 'edit-batch-' . (int) $b['id']; ?>
        <tr>
          <td><?= h(dist_date_bg((string) $b['produced_on'])) ?></td>
          <td><?= h($item_label($b)) ?></td>
          <td><?= (int) $b['quantity'] ?></td>
          <td><?= h((string) $b['notes']) ?></td>
          <td><button type="button" class="btn-link" data-edit-toggle="<?= $eid ?>" aria-expanded="false" aria-controls="<?= $eid ?>">Поправи</button></td>
        </tr>
        <tr id="<?= $eid ?>" hidden>
          <td colspan="5">
            <form method="post" class="admin-form-grid" style="align-items:end;">
              <?= $common() ?>
              <input type="hidden" name="action" value="update_batch">
              <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
              <label for="<?= $eid ?>-q">Количество (бр.)<input type="number" id="<?= $eid ?>-q" name="quantity" min="1" step="1" value="<?= (int) $b['quantity'] ?>" required></label>
              <label for="<?= $eid ?>-d">Дата<input type="date" id="<?= $eid ?>-d" name="produced_on" value="<?= h(substr($b['produced_on'], 0, 10)) ?>" required></label>
              <label for="<?= $eid ?>-n">Бележка<input type="text" id="<?= $eid ?>-n" name="notes" maxlength="1000" value="<?= h((string) $b['notes']) ?>"></label>
              <button type="submit" class="btn btn--primary">Запази</button>
            </form>
            <form method="post" style="margin:.75rem 0 0;" data-confirm="Изтриване на партидата от <?= h(dist_date_bg((string) $b['produced_on'])) ?> (<?= (int) $b['quantity'] ?> бр.)? Това не може да се върне." data-confirm-ok="Изтрий">
              <?= $common() ?>
              <input type="hidden" name="action" value="delete_batch">
              <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
              <button type="submit" class="btn-link btn-link--danger" style="min-height:44px;" aria-label="Изтрий партидата от <?= h(dist_date_bg((string) $b['produced_on'])) ?>">Изтрий</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <p style="margin:1.25rem 0 0;color:#4b5563;"><?= $f_prod ? 'Още няма партиди за този продукт.' : 'Още няма партиди.' ?></p>
  <?php endif; ?>
</section>

<!-- ── Records: what was sold, handed out, given away — one form, one list ──── -->
<div class="dist-panel" data-panel="records" id="panel-records">
<section style="<?= $box ?>" aria-labelledby="h-records">
  <h2 id="h-records" style="font-size:1.1rem;margin:0 0 1rem;">Нов запис</h2>
  <form method="post" id="recForm" autocomplete="off">
    <?= $common() ?>
    <input type="hidden" name="action" value="record">

    <fieldset style="border:0;padding:0;margin:0 0 1.5rem;min-width:0;">
      <legend style="font-weight:700;font-size:1rem;margin:0 0 .6rem;padding:0;color:var(--text);">Какво записвате?</legend>
      <div class="rec-kinds">
        <?php foreach ($rec_kinds as $k => [$ico, $title, $sub]): ?>
        <div class="rec-kind">
          <input type="radio" name="kind" id="recKind-<?= $k ?>" value="<?= $k ?>"<?= $k === $rec_kind ? ' checked' : '' ?>>
          <label for="recKind-<?= $k ?>"><span aria-hidden="true" style="font-size:1.4rem;line-height:1;"><?= $ico ?></span><span><strong><?= h($title) ?></strong><small><?= h($sub) ?></small></span></label>
        </div>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <div class="rec-grid">
      <label class="rec-f" id="recDistWrap" for="recDist"><span class="rec-lt">Дистрибутор</span>
        <select name="distributor_id" id="recDist">
          <option value="">— Изберете —</option>
          <?php foreach ($active_distributors as $d): ?>
            <option value="<?= (int) $d['id'] ?>"<?= (int) $d['id'] === $rec_dist ? ' selected' : '' ?>><?= h($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="rec-f" id="recGiftWrap" role="radiogroup" aria-labelledby="recGiftLbl">
        <span class="rec-lt" id="recGiftLbl" style="padding-left:0;">Вид</span>
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0 1.5rem;min-height:44px;">
          <label class="rec-check"><input type="radio" name="gift_type" value="sample"<?= $rec_gift === 'sample' ? ' checked' : '' ?>> Подарък</label>
          <label class="rec-check"><input type="radio" name="gift_type" value="writeoff"<?= $rec_gift === 'writeoff' ? ' checked' : '' ?>> Отписване</label>
        </div>
      </div>
      <label class="rec-f" id="recRecipientWrap" for="recRecipient"><span class="rec-lt">На кого са подарени</span>
        <input type="text" name="sample_recipient" id="recRecipient" maxlength="150" aria-describedby="recRecipientHint">
        <span class="rec-have" id="recRecipientHint">напр. училище, читалище, партньор</span>
      </label>
      <label class="rec-f" for="recDate"><span class="rec-lt" id="recDateLabel">Дата</span>
        <input type="date" name="date" id="recDate" value="<?= h($today) ?>" required>
      </label>
      <label class="rec-f" for="recNotes"><span class="rec-lt"><span id="recNotesLabel">Бележка</span> <span class="rec-opt">(по желание)</span></span>
        <input type="text" name="notes" id="recNotes" maxlength="1000">
      </label>
    </div>

    <div id="recPaidWrap" class="rec-grid" style="margin-top:1rem;align-items:end;">
      <label class="rec-check" style="min-height:44px;"><input type="checkbox" name="payment_received" value="1" id="recPaid"> Плащането е получено</label>
      <label class="rec-f" id="recPaidOnWrap" for="recPaidOn"><span class="rec-lt">Дата на плащане</span>
        <input type="date" name="payment_received_on" id="recPaidOn" value="<?= h($today) ?>">
      </label>
    </div>

    <p id="recNoDist" style="margin:1rem 0 0;">Още нямате дистрибутори. <a href="#distributors" data-goto-tab="distributors">Добавете ги в раздел „Дистрибутори“</a>.</p>
    <p class="dist-hint" id="recHint" aria-live="polite" style="margin:1rem 0 0;font-size:.875rem;"></p>
    <button type="button" class="btn-link" id="recFillAll" style="min-height:44px;font-size:.95rem;margin:0;">Попълни всичко, което дистрибуторът има</button>

    <div data-rec-lines style="margin-top:.5rem;"><?= $rec_line('1') ?></div>
    <template id="recLineTpl"><?= $rec_line('__N__') ?></template>
    <button type="button" class="btn btn--outline" id="recAddLine" style="margin-top:1rem;min-height:44px;">+ Добави още продукт</button>
    <p id="recTotal" aria-live="polite" style="margin:.75rem 0 0;text-align:right;font-size:1.05rem;"></p>

    <div style="margin-top:1.25rem;padding-top:1.25rem;border-top:1px solid var(--border);">
      <label class="rec-check" id="recShopWrap"><input type="checkbox" name="use_shop_stock" value="1" id="recShop" checked aria-describedby="recShopHint"> <span id="recShopText">Извади ги от наличността в онлайн магазина</span></label>
      <p class="dist-hint" id="recShopHint" style="margin:.1rem 0 0;font-size:.85rem;"></p>
      <button type="submit" class="btn btn--primary" id="recSubmit" style="margin-top:1rem;min-height:48px;">Запиши продажбата</button>
    </div>
  </form>
</section>

<section style="<?= $box ?>" aria-labelledby="h-records-list">
  <h2 id="h-records-list" style="font-size:1.1rem;margin:0 0 1rem;">Всички записи</h2>
  <form method="get" action="/admin/distribution.php#records" class="rec-filters" style="display:flex;flex-wrap:wrap;gap:1rem 1.25rem;align-items:flex-end;margin:0 0 1rem;">
    <label class="rec-f" for="fRecP" style="width:15rem;"><span class="rec-lt">Продукт</span>
      <select name="fp" id="fRecP">
        <option value="">Всички продукти</option>
        <?php foreach ($products as $p): ?>
          <option value="<?= (int) $p['id'] ?>"<?= (int) $p['id'] === $f_prod ? ' selected' : '' ?>><?= h($p['name_bg']) ?><?= (int) $p['active'] ? '' : ' (неактивен)' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if ($f_items): ?>
    <label class="rec-f" for="fRecV" style="width:12rem;"><span class="rec-lt">Вариант</span>
      <select name="rv" id="fRecV">
        <option value="">Всички</option>
        <?php foreach ($f_items as $it): ?>
          <option value="<?= (int) $it['variant_id'] ?>"<?= $f_rec_v === $it['variant_id'] ? ' selected' : '' ?>><?= h($it['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
    <label class="rec-f" for="fRecK" style="width:15rem;"><span class="rec-lt">Покажи</span>
      <select name="rk" id="fRecK">
        <option value="">Всичко</option>
        <?php foreach (['personal' => 'Лични продажби', 'distributor' => 'Дадени на дистрибутори', 'dist_sale' => 'Продажби от дистрибутори', 'online' => 'Към онлайн магазина', 'gift' => 'Подаръци и отписани'] as $k => $l): ?>
          <option value="<?= $k ?>"<?= $f_rec_k === $k ? ' selected' : '' ?>><?= h($l) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="rec-f" for="fRecD" style="width:15rem;"><span class="rec-lt">Дистрибутор</span>
      <select name="rd" id="fRecD">
        <option value="">Всички</option>
        <?php foreach ($all_distributors as $d): ?>
          <option value="<?= (int) $d['id'] ?>"<?= $f_rec_d === (int) $d['id'] ? ' selected' : '' ?>><?= h($d['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="rec-check" style="min-height:44px;"><input type="checkbox" name="ru" value="1"<?= $f_rec_u ? ' checked' : '' ?>> Само неплатени</label>
    <button type="submit" class="btn btn--outline" style="min-height:44px;">Филтрирай</button>
    <?php if ($rec_filtered): ?><a href="/admin/distribution.php#records" class="btn-link" style="min-height:44px;display:inline-flex;align-items:center;margin:0;font-size:.95rem;">Изчисти филтъра</a><?php endif; ?>
  </form>

  <?php if ($records):
    $has_sales = (bool) array_filter($records, fn($r) => $r['source'] === 'sale');
    $unpaid_n  = count(array_filter($records, fn($r) => $r['source'] === 'sale' && !(int) $r['payment_received']));
  ?>
  <p class="dist-hint" style="margin:0 0 .5rem;font-size:.85rem;">Записи: <?= count($records) ?>.<?= $unpaid_n ? ' Неплатени продажби от дистрибутори: ' . $unpaid_n . '.' : '' ?></p>
  <div class="admin-table-wrap">
    <table class="admin-table rec-table">
      <caption style="position:absolute;left:-9999px;">Всички записи — продажби, дадени бройки, подаръци и отписани</caption>
      <thead><tr>
        <th scope="col" style="width:44px;"><?php if ($has_sales): ?><input type="checkbox" class="bulk-all" data-bulk="sales" aria-label="Избери всички продажби от дистрибутори" style="width:20px;height:20px;"><?php endif; ?></th>
        <th scope="col">Дата</th><th scope="col">Какво</th><th scope="col" style="min-width:10rem;">Кой</th><th scope="col" style="min-width:12rem;">Продукт</th>
        <th scope="col" style="text-align:right;">Брой</th><th scope="col" style="text-align:right;">Сума</th><th scope="col">Плащане / протокол</th>
        <th scope="col"><span style="position:absolute;left:-9999px;">Действия</span></th>
      </tr></thead>
      <tbody>
      <?php foreach ($records as $r):
        $is_sale = $r['source'] === 'sale';
        $eid     = ($is_sale ? 'edit-sale-' : 'edit-alloc-') . (int) $r['id'];
        $badge   = $rec_badges[$is_sale ? 'dist_sale' : $r['destination']] ?? $rec_badges['personal'];
        $free    = !$is_sale && in_array($r['destination'], DISTRIBUTION_FREE_DESTINATIONS, true);
        $date_bg = dist_date_bg((string) $r['date']);
      ?>
        <tr>
          <td><?php if ($is_sale): ?><input type="checkbox" class="bulk-cb" data-bulk="sales" value="<?= (int) $r['id'] ?>" data-on="<?= $r['payment_received'] ? '1' : '0' ?>"
                     aria-label="Избери продажбата от <?= h($date_bg) ?>, <?= h((string) $r['distributor_name']) ?>" style="width:20px;height:20px;"><?php endif; ?></td>
          <td style="white-space:nowrap;"><?= h($date_bg) ?></td>
          <td><span style="display:inline-flex;align-items:center;gap:.35rem;padding:.15rem .6rem;border-radius:999px;font-size:.8rem;font-weight:600;white-space:nowrap;color:<?= $badge[2] ?>;border:1px solid <?= $badge[3] ?>;background:<?= $badge[4] ?>;"><span aria-hidden="true"><?= $badge[0] ?></span><?= h($badge[1]) ?></span></td>
          <td>
            <?php if ($is_sale || $r['destination'] === 'distributor'): ?><?= h((string) $r['distributor_name']) ?>
            <?php elseif ($r['destination'] === 'online'): ?>Онлайн магазин
            <?php elseif ($r['destination'] === 'sample' && $r['sample_recipient']): ?><?= h((string) $r['sample_recipient']) ?>
            <?php else: ?><span aria-label="няма">—</span><?php endif; ?>
          </td>
          <td><?= h($item_label($r)) ?></td>
          <td style="text-align:right;font-variant-numeric:tabular-nums;"><?= (int) $r['quantity'] ?></td>
          <td style="text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap;">
            <?php if ($is_sale): ?><span aria-label="няма">—</span>
            <?php elseif ($free): ?><span class="dist-hint">безплатно</span>
            <?php else: ?><?= h(format_eur((int) $r['quantity'] * (float) $r['unit_price_eur'])) ?><br><span class="dist-hint"><?= (int) $r['quantity'] ?> × <?= h(format_eur((float) $r['unit_price_eur'])) ?></span><?php endif; ?>
          </td>
          <td>
            <?php if ($is_sale): ?>
              <?php if ($r['payment_received']): ?>
                <span class="badge badge--published">✓ Платено<?= $r['payment_received_on'] ? ' ' . h(dist_date_bg((string) $r['payment_received_on'])) : '' ?></span>
              <?php else: ?>
                <span class="badge badge--draft">⏳ Неплатено</span>
              <?php endif; ?>
            <?php elseif ($r['protocol_file_path']): ?>
              <a href="/admin/download-distribution-protocol.php?id=<?= (int) $r['id'] ?>" target="_blank" rel="noopener" class="btn-link" style="margin:0;">№ <?= h($r['protocol_formatted_number']) ?> <span style="position:absolute;left:-9999px;">(PDF, отваря се в нов раздел)</span></a>
            <?php elseif ($r['destination'] === 'distributor'): ?>
              <form method="post" style="display:inline;">
                <?= $common() ?>
                <input type="hidden" name="action" value="regenerate_protocol">
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button type="submit" class="btn-link" style="margin:0;">⚠ Създай протокола отново</button>
              </form>
            <?php else: ?>
              <span aria-label="няма">—</span>
            <?php endif; ?>
          </td>
          <td><button type="button" class="btn-link" style="margin:0;min-height:44px;" data-edit-toggle="<?= $eid ?>" aria-expanded="false" aria-controls="<?= $eid ?>">Поправи</button></td>
        </tr>
        <tr id="<?= $eid ?>" hidden>
          <td colspan="9">
          <?php if ($is_sale): $s = $r; ?>
            <form method="post" class="admin-form-grid" style="align-items:end;">
              <?= $common() ?>
              <input type="hidden" name="action" value="update_sale">
              <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <label for="<?= $eid ?>-q">Продадени (бр.)<input type="number" id="<?= $eid ?>-q" name="quantity" min="1" step="1" value="<?= (int) $s['quantity'] ?>" required></label>
              <label for="<?= $eid ?>-d">Дата на продажба<input type="date" id="<?= $eid ?>-d" name="sale_date" value="<?= h(substr($s['sale_date'], 0, 10)) ?>" required></label>
              <label class="admin-checkbox" style="flex-direction:row;min-height:44px;"><input type="checkbox" name="payment_received" value="1" <?= $s['payment_received'] ? 'checked' : '' ?>> Плащането е получено</label>
              <label for="<?= $eid ?>-pd">Дата на плащане<input type="date" id="<?= $eid ?>-pd" name="payment_received_on" value="<?= h((string) ($s['payment_received_on'] ?? $today)) ?>"></label>
              <label for="<?= $eid ?>-n">Бележка<input type="text" id="<?= $eid ?>-n" name="notes" maxlength="1000" value="<?= h((string) $s['notes']) ?>"></label>
              <button type="submit" class="btn btn--primary">Запази</button>
            </form>
            <form method="post" style="margin:.75rem 0 0;" data-confirm="Изтриване на продажбата от <?= h(dist_date_bg((string) $s['sale_date'])) ?> (<?= (int) $s['quantity'] ?> бр., <?= h($s['distributor_name']) ?>)?<?= $s['payment_received'] ? ' Записът за полученото плащане също ще бъде изтрит.' : '' ?> Бройките отново ще се водят като непродадени при дистрибутора. Това не може да се върне." data-confirm-ok="Изтрий">
              <?= $common() ?>
              <input type="hidden" name="action" value="delete_sale">
              <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <button type="submit" class="btn-link btn-link--danger" style="min-height:44px;" aria-label="Изтрий продажбата от <?= h(dist_date_bg((string) $s['sale_date'])) ?>, <?= h($s['distributor_name']) ?>">Изтрий</button>
            </form>
          <?php else: $a = $r; ?>
            <form method="post" class="admin-form-grid" style="align-items:end;">
              <?= $common() ?>
              <input type="hidden" name="action" value="update_allocation">
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <label for="<?= $eid ?>-q">Количество (бр.)<input type="number" id="<?= $eid ?>-q" name="quantity" min="1" step="1" value="<?= (int) $a['quantity'] ?>" required></label>
              <?php if (!$free): ?>
              <label for="<?= $eid ?>-p">Цена за брой (€)<input type="text" inputmode="decimal" id="<?= $eid ?>-p" name="unit_price_eur" value="<?= h(number_format((float) $a['unit_price_eur'], 2, '.', '')) ?>" required></label>
              <?php endif; ?>
              <label for="<?= $eid ?>-d">Дата<input type="date" id="<?= $eid ?>-d" name="allocated_on" value="<?= h(substr($a['allocated_on'], 0, 10)) ?>" required></label>
              <label for="<?= $eid ?>-n">Бележка<input type="text" id="<?= $eid ?>-n" name="notes" maxlength="1000" value="<?= h((string) $a['notes']) ?>"></label>
              <label class="admin-checkbox" style="display:flex;flex-direction:row;align-items:center;gap:.5rem;text-transform:none;letter-spacing:normal;min-height:44px;">
                <input type="checkbox" name="use_shop_stock" value="1" checked aria-describedby="<?= $eid ?>-sh">
                <span><?= $a['destination'] === 'online' ? 'Промени и наличността в онлайн магазина' : 'Разликата е от онлайн магазина' ?></span>
              </label>
              <button type="submit" class="btn btn--primary">Запази</button>
            </form>
            <p class="dist-hint" style="margin:.5rem 0 0;" id="<?= $eid ?>-sh"><?= $a['destination'] === 'online'
                ? 'С отметката наличността в магазина се променя с толкова бройки, с колкото промените записа. Без нея се поправя само записът.'
                : 'Ако увеличите количеството, допълнителните бройки се вадят от наличността в онлайн магазина. Ако го намалите, разликата се връща в магазина. Махнете отметката, ако разликата не е от магазина, а от склада.' ?></p>
            <?php if ($a['protocol_file_path']): ?>
              <p class="dist-hint" style="margin:.5rem 0 0;">Запазването обновява протокол № <?= h($a['protocol_formatted_number']) ?> с новите данни. Ако вече е подписан, разпечатайте и подпишете новия.</p>
            <?php endif; ?>
            <form method="post" style="margin:.75rem 0 0;" data-confirm="<?= h($alloc_delete_msg($a)) ?>" data-confirm-ok="Изтрий">
              <?= $common() ?>
              <input type="hidden" name="action" value="delete_allocation">
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button type="submit" class="btn-link btn-link--danger" style="min-height:44px;" aria-label="Изтрий записа от <?= h(dist_date_bg((string) $a['allocated_on'])) ?>">Изтрий</button>
            </form>
          <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <form method="post" id="bulkForm-sales" hidden>
    <?= $common() ?>
    <input type="hidden" name="action" value="sales_paid">
    <input type="hidden" name="paid" value="1">
  </form>
  <?php else: ?>
    <p style="margin:1rem 0 0;color:#4b5563;"><?= $rec_filtered ? 'Няма записи, които отговарят на филтъра.' : 'Още няма записи.' ?></p>
  <?php endif; ?>
</section>
</div>

<!-- ── Distributors ───────────────────────────────────────────────────────── -->
<section class="dist-panel" data-panel="distributors" id="panel-distributors" style="<?= $box ?>" aria-labelledby="h-distributors">
  <h2 id="h-distributors" style="font-size:1.1rem;margin:0 0 .5rem;">Дистрибутори</h2>
  <p class="dist-hint" style="margin:0 0 1rem;">Магазини, партньори и други, които продават вместо вас. Числата в таблицата са за всички продукти заедно — изберете продукт във филтъра, за да видите само неговите.</p>
  <form method="post">
    <?= $common() ?>
    <input type="hidden" name="action" value="add_distributor">
    <div class="admin-form-grid">
      <label for="dName">Име<input type="text" name="name" id="dName" maxlength="150" required></label>
      <label for="dEik"><span>ЕИК / Булстат <span class="dist-hint">(отпечатва се в протокола)</span></span><input type="text" name="company_number" id="dEik" maxlength="20" required></label>
      <label for="dContact">Лице за контакт<input type="text" name="contact_name" id="dContact" maxlength="150"></label>
      <label for="dAddress">Адрес<input type="text" name="address" id="dAddress" maxlength="255"></label>
      <label for="dEmail">Имейл<input type="email" name="email" id="dEmail" maxlength="150"></label>
      <label for="dNotes">Бележка<input type="text" name="notes" id="dNotes" maxlength="1000"></label>
    </div>
    <button type="submit" class="btn btn--primary" style="margin-top:1rem;">+ Добави дистрибутор</button>
  </form>

  <?php if ($archived_count): ?>
  <p style="margin:1.5rem 0 0;">
    <?php if ($f_arch): ?>
      <a href="/admin/distribution.php?<?= h(http_build_query(array_diff_key($keep_get, ['archived' => 1]))) ?>#distributors" class="btn-link">Скрий архивираните (<?= (int) $archived_count ?>)</a>
    <?php else: ?>
      <a href="/admin/distribution.php?<?= h(http_build_query(['archived' => 1] + $keep_get)) ?>#distributors" class="btn-link">Покажи и архивираните (<?= (int) $archived_count ?>)</a>
    <?php endif; ?>
  </p>
  <?php endif; ?>

  <?php if ($distributor_count): ?>
  <form method="get" action="/admin/distribution.php#distributors" class="dist-inline" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;margin-top:1.75rem;padding-top:1rem;border-top:1px solid var(--border);">
    <?= $product_filter('fDistP') ?>
    <?php if ($f_arch): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
    <label for="fDist" style="display:flex;flex-direction:column;gap:.35rem;font-weight:600;font-size:.875rem;">Покажи
      <select name="df" id="fDist">
        <option value="">Всички</option>
        <option value="holding" <?= $f_dist === 'holding' ? 'selected' : '' ?>>Имат непродадени бройки</option>
        <option value="unpaid" <?= $f_dist === 'unpaid' ? 'selected' : '' ?>>Имат неплатени продажби</option>
      </select>
    </label>
    <?php /* The hint sits beside the label, not under the input: under it, it made this
             field taller than the select and pushed the row out of line with the button. */ ?>
    <div style="display:flex;flex-direction:column;gap:.35rem;flex:0 1 20rem;min-width:min(100%,14rem);">
      <span style="display:flex;flex-wrap:wrap;align-items:baseline;column-gap:.4rem;">
        <label for="fDistQ" style="font-weight:600;font-size:.875rem;margin:0;">Търси</label>
        <span class="dist-hint" id="fDistQHint" style="text-transform:none;letter-spacing:normal;">име, ЕИК, контакт, адрес или имейл</span>
      </span>
      <input type="search" name="dq" id="fDistQ" maxlength="100" value="<?= h($f_dist_q) ?>" aria-describedby="fDistQHint"
             style="width:100%;padding:.5rem .75rem;border:1px solid #6b7280;border-radius:6px;font-size:.9rem;font-family:inherit;background:#fff;min-height:44px;box-sizing:border-box;margin:0;">
    </div>
    <button type="submit" class="btn btn--outline">Филтрирай</button>
    <?php if ($f_prod || $f_dist || $f_dist_q !== ''): ?><a href="/admin/distribution.php<?= $f_arch ? '?archived=1' : '' ?>#distributors" class="btn-link" style="min-height:44px;display:inline-flex;align-items:center;">Изчисти филтъра</a><?php endif; ?>
  </form>
  <?php endif; ?>

  <?php if ($distributor_rows): ?>
  <div class="admin-table-wrap" style="margin-top:1rem;">
    <table class="admin-table">
      <thead><tr>
        <th scope="col" style="width:44px;"><input type="checkbox" class="bulk-all" data-bulk="distributors" aria-label="Избери всички дистрибутори" style="width:20px;height:20px;"></th>
        <th scope="col">Име</th><th scope="col">ЕИК</th><th scope="col">Контакт</th><th scope="col">Дадени</th><th scope="col">Продадени</th>
        <th scope="col">Остават при тях</th><th scope="col">Платени (бр.)</th><th scope="col">Неплатени (бр.)</th><th scope="col"><span style="position:absolute;left:-9999px;">Действия</span></th>
      </tr></thead>
      <tbody>
      <?php foreach ($distributor_rows as $d): $eid = 'edit-dist-' . (int) $d['id']; ?>
        <tr<?= (int) $d['active'] ? '' : ' style="opacity:.75;"' ?>>
          <td><input type="checkbox" class="bulk-cb" data-bulk="distributors" value="<?= (int) $d['id'] ?>" data-on="<?= (int) $d['active'] ? '1' : '0' ?>"
                     aria-label="Избери <?= h($d['name']) ?>" style="width:20px;height:20px;"></td>
          <td><strong><?= h($d['name']) ?></strong><?= (int) $d['active'] ? '' : ' <span class="badge badge--draft">Архивиран</span>' ?></td>
          <td><?= h((string) $d['company_number']) ?></td>
          <td><?= h((string) $d['contact_name']) ?><?php if ($d['address']): ?><br><small><?= h($d['address']) ?></small><?php endif; ?><?php if ($d['email']): ?><br><small><?= h($d['email']) ?></small><?php endif; ?></td>
          <td><?= (int) $d['allocated'] ?></td>
          <td><?= (int) $d['sold'] ?></td>
          <td><?= (int) $d['unsold'] ?></td>
          <td><?= (int) $d['paid_qty'] ?></td>
          <td><?= $d['unpaid_qty'] > 0 ? '<strong style="color:#b03a2e;">⏳ ' . (int) $d['unpaid_qty'] . '</strong>' : '0' ?></td>
          <td><button type="button" class="btn-link" data-edit-toggle="<?= $eid ?>" aria-expanded="false" aria-controls="<?= $eid ?>">Поправи</button></td>
        </tr>
        <tr id="<?= $eid ?>" hidden>
          <td colspan="10">
            <form method="post" class="admin-form-grid" style="align-items:end;">
              <?= $common() ?>
              <input type="hidden" name="action" value="update_distributor">
              <input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
              <label for="<?= $eid ?>-n">Име<input type="text" id="<?= $eid ?>-n" name="name" maxlength="150" value="<?= h($d['name']) ?>" required></label>
              <label for="<?= $eid ?>-e">ЕИК / Булстат<input type="text" id="<?= $eid ?>-e" name="company_number" maxlength="20" value="<?= h((string) $d['company_number']) ?>" required></label>
              <label for="<?= $eid ?>-c">Лице за контакт<input type="text" id="<?= $eid ?>-c" name="contact_name" maxlength="150" value="<?= h((string) $d['contact_name']) ?>"></label>
              <label for="<?= $eid ?>-a">Адрес<input type="text" id="<?= $eid ?>-a" name="address" maxlength="255" value="<?= h((string) $d['address']) ?>"></label>
              <label for="<?= $eid ?>-m">Имейл<input type="email" id="<?= $eid ?>-m" name="email" maxlength="150" value="<?= h((string) $d['email']) ?>"></label>
              <label for="<?= $eid ?>-b">Бележка<input type="text" id="<?= $eid ?>-b" name="notes" maxlength="1000" value="<?= h((string) $d['notes']) ?>"></label>
              <button type="submit" class="btn btn--primary">Запази</button>
            </form>
            <p class="dist-hint" style="margin:.5rem 0 0;">Промяната влиза в нови протоколи. Вече издадените се обновяват, когато поправите съответния запис.</p>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <form method="post" id="bulkForm-distributors" hidden>
    <?= $common() ?>
    <input type="hidden" name="action" value="distributors_active">
    <input type="hidden" name="active" value="0">
  </form>
  <?php elseif ($distributor_count): ?>
    <p style="margin:1.25rem 0 0;color:#4b5563;">Няма дистрибутори, които отговарят на филтъра.</p>
  <?php else: ?>
    <p style="margin:1.25rem 0 0;color:#4b5563;">Още няма дистрибутори.</p>
  <?php endif; ?>
</section>

<!-- Bulk bar (shared by the sales and distributors lists; inline styles on purpose) -->
<div id="distBulkBar" role="region" aria-label="Действия с избраните"
     style="position:fixed;bottom:0;left:0;right:0;background:#1a1a2e;color:#fff;padding:.75rem 1rem;display:none;flex-wrap:wrap;align-items:center;gap:.75rem;z-index:1000;box-shadow:0 -2px 8px rgba(0,0,0,.3);">
  <span id="distBulkCount" aria-live="polite" style="font-weight:600;"></span>
  <button type="button" id="distBulkAction" class="btn btn--primary" style="min-height:44px;"></button>
  <button type="button" id="distBulkClear" class="btn-link" style="color:#e5e7eb;margin-left:auto;min-height:44px;">✕ Изчисти избора</button>
</div>

<?php endif; ?>
</div>

<script>
(function () {
  var tabKeys = <?= json_encode(array_keys(DIST_TABS)) ?>;
  var aliases = <?= json_encode(DIST_TAB_ALIASES) ?>;   // old #allocations / #sales open „Записи“
  function tabOf(hash) { return aliases[hash] || hash; }
  var tabs    = document.querySelectorAll('#distTabs [data-tab]');
  var panels  = document.querySelectorAll('.dist-panel');
  if (!tabs.length) return;

  function activate(key) {
    key = tabOf(key);
    if (tabKeys.indexOf(key) === -1) key = tabKeys[0];
    tabs.forEach(function (t) {
      var on = t.dataset.tab === key;
      t.style.borderBottomColor = on ? '#1b998b' : 'transparent';
      t.style.color = on ? '#14796d' : '';
      if (on) t.setAttribute('aria-current', 'true'); else t.removeAttribute('aria-current');
    });
    panels.forEach(function (p) { p.hidden = p.dataset.panel !== key; });
    clearBulk();
  }
  tabs.forEach(function (t) {
    t.addEventListener('click', function (e) {
      e.preventDefault();
      history.replaceState(null, '', '#' + t.dataset.tab);
      activate(t.dataset.tab);
    });
  });
  window.addEventListener('hashchange', function () { activate(location.hash.slice(1)); });
  document.querySelectorAll('[data-goto-tab]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      history.replaceState(null, '', '#' + a.dataset.gotoTab);
      activate(a.dataset.gotoTab);
      document.getElementById('distTabs').scrollIntoView();
    });
  });

  // Inline "Поправи" rows
  document.querySelectorAll('[data-edit-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var row = document.getElementById(btn.dataset.editToggle);
      if (!row) return;
      row.hidden = !row.hidden;
      btn.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
      if (!row.hidden) { var f = row.querySelector('input:not([type=hidden])'); if (f) f.focus(); }
    });
  });

  // ── „Записи“ form: the fields follow „Какво записвате?“ ────────────────────
  var itemData = <?= json_encode(array_map(fn($it) => ['price' => $it['price'], 'available' => $it['available'], 'shop' => $it['shop']], $all_items), JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT) ?>;
  var holdings = <?= json_encode($holdings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT) ?>;
  var recForm  = document.getElementById('recForm');
  if (recForm) (function () {
    var byId      = function (id) { return document.getElementById(id); };
    var linesWrap = recForm.querySelector('[data-rec-lines]');
    var tpl       = byId('recLineTpl');
    var distSel   = byId('recDist');
    var hasDists  = distSel.options.length > 1;
    var lineCount = 1;
    // price: the line has a price box · shop: what the shop-stock box does (null = no box)
    var KIND = {
      personal:    { price: true,  shop: 'out', submit: 'Запиши продажбата' },
      distributor: { price: true,  shop: 'out', submit: 'Запиши и направи протокол' },
      dist_sale:   { price: false, shop: null,  submit: 'Запиши продажбата' },
      online:      { price: false, shop: 'in',  submit: 'Запиши' },
      gift:        { price: false, shop: 'out', submit: 'Запиши' }
    };
    function kind() { var r = recForm.querySelector('input[name=kind]:checked'); return r ? r.value : 'personal'; }
    function rows() { return Array.prototype.slice.call(linesWrap.querySelectorAll('.rec-line')); }
    // What the chosen distributor still holds — only for „Дистрибутор продаде“; null before one is chosen.
    function held() { return kind() === 'dist_sale' && distSel.value ? (holdings[distSel.value] || {}) : null; }
    // [hidden] + required move together: a hidden required field blocks the save with an error nobody sees.
    function show(el, on) { if (el) el.hidden = !on; }
    function need(el, on) { if (el) el.required = !!on; }

    // A distributor sale offers only what that distributor holds, with the count.
    function filterOptions(row) {
      var sale = kind() === 'dist_sale', h = held(), sel = row.querySelector('[data-line-item]');
      Array.prototype.forEach.call(sel.options, function (o) {
        if (!o.value) return;
        if (o.dataset.label === undefined) o.dataset.label = o.textContent;
        var n = h ? (h[o.value] || 0) : 0;
        o.hidden = o.disabled = sale && n <= 0;
        o.textContent = o.dataset.label + (sale && n > 0 ? ' (има ' + n + ')' : '');
      });
      if (sel.selectedIndex > 0 && sel.options[sel.selectedIndex].disabled) sel.value = '';
    }
    // A row starts on the first product no other row has yet — one there are items of,
    // if any. The quantity stays empty on purpose.
    function preselect(row) {
      var sel = row.querySelector('[data-line-item]');
      if (sel.value) return;
      var used = rows().filter(function (r) { return r !== row; }).map(function (r) { return r.querySelector('[data-line-item]').value; });
      var opts = Array.prototype.filter.call(sel.options, function (o) { return o.value && !o.disabled; });
      var free = opts.filter(function (o) { return used.indexOf(o.value) === -1; });
      var inStock = free.filter(function (o) { var n = itemData[o.value]; return kind() === 'dist_sale' || (n && (n.available > 0 || n.shop > 0)); });
      var pick = inStock[0] || free[0] || opts[0];
      if (pick) sel.value = pick.value;
    }
    function refreshRow(row) {
      var k = kind(), key = row.querySelector('[data-line-item]').value, n = itemData[key], h = held();
      var price = row.querySelector('[data-line-price]'), qty = row.querySelector('[data-line-qty]');
      // Hidden for the shop, the box still carries the product's price (the record keeps it).
      if (n && price.dataset.touched !== '1') price.value = n.price;
      need(price, KIND[k].price && key !== '');
      var hint = row.querySelector('[data-line-hint]');
      if (!n) hint.textContent = '';
      else if (k === 'dist_sale') hint.textContent = h ? 'при дистрибутора: ' + (h[key] || 0) + ' непродадени' : '';
      else hint.textContent = 'неразпределени: ' + n.available + ' бр. · в онлайн магазина: ' + n.shop + ' бр.';
      if (k === 'dist_sale' && h && key) qty.max = h[key] || 0; else qty.removeAttribute('max');
      total();
    }
    function total() {
      var out = byId('recTotal');
      if (!KIND[kind()].price) { out.textContent = ''; return; }
      var sum = 0;
      rows().forEach(function (r) {
        if (!r.querySelector('[data-line-item]').value) return;
        var q = parseInt(r.querySelector('[data-line-qty]').value, 10) || 0;
        var p = parseFloat((r.querySelector('[data-line-price]').value || '').replace(/\s/g, '').replace(',', '.')) || 0;
        sum += q * p;
      });
      out.innerHTML = sum > 0 ? 'Общо: <strong>' + sum.toLocaleString('bg-BG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €</strong>' : '';
    }
    function wire(row) {
      var sel = row.querySelector('[data-line-item]'), qty = row.querySelector('[data-line-qty]'), price = row.querySelector('[data-line-price]');
      sel.addEventListener('change', function () { price.dataset.touched = ''; refreshRow(row); });
      qty.addEventListener('input', total);
      price.addEventListener('input', function () { price.dataset.touched = '1'; total(); });
      row.querySelector('[data-line-remove]').addEventListener('click', function () {
        var all = rows(), i = all.indexOf(row);
        if (all.length > 1) {
          row.remove();
          rows()[Math.max(0, i - 1)].querySelector('[data-line-item]').focus();
        } else {
          // The last line is cleared, not removed — the form always keeps one.
          sel.value = ''; qty.value = ''; price.value = ''; price.dataset.touched = '';
          refreshRow(row); sel.focus();
        }
        total();
      });
    }
    function addRow(key, q) {
      lineCount++;
      var holder = document.createElement('div');
      holder.innerHTML = tpl.innerHTML.replace(/__N__/g, String(lineCount));
      var row = holder.firstElementChild;
      linesWrap.appendChild(row);
      wire(row);
      filterOptions(row);
      if (key) row.querySelector('[data-line-item]').value = key; else preselect(row);
      if (q) row.querySelector('[data-line-qty]').value = q;
      refreshRow(row);
      return row;
    }
    function resetRows() {
      rows().forEach(function (r, i) { if (i > 0) r.remove(); });
      var first = rows()[0], price = first.querySelector('[data-line-price]');
      first.querySelector('[data-line-item]').value = '';
      first.querySelector('[data-line-qty]').value = '';
      price.value = ''; price.dataset.touched = '';
      filterOptions(first); preselect(first); refreshRow(first);
    }
    function hintText() {
      var k = kind(), el = byId('recHint'), isDist = k === 'distributor' || k === 'dist_sale';
      var text = '';
      if (hasDists && k === 'distributor') text = 'Ще се създаде приемо-предавателен протокол за подпис.';
      if (hasDists && k === 'dist_sale') {
        var h = held(), c = h ? Object.keys(h).length : 0;
        text = !distSel.value ? 'Изберете дистрибутор — в списъка с продукти остават само тези, които той има.'
          : c ? 'Дистрибуторът има непродадени бройки от ' + c + (c === 1 ? ' продукт.' : ' продукта.')
          : 'Този дистрибутор няма непродадени бройки — първо запишете „Дадох на дистрибутор“.';
      }
      el.textContent = text;
      show(el, text !== '');
      show(byId('recNoDist'), isDist && !hasDists);
    }
    function applyKind(resetLines) {
      var k = kind(), isDist = k === 'distributor' || k === 'dist_sale', gift = k === 'gift';
      var sample = gift && recForm.querySelector('input[name=gift_type]:checked').value === 'sample';
      show(byId('recDistWrap'), isDist && hasDists);  need(distSel, isDist && hasDists);
      show(byId('recGiftWrap'), gift);
      show(byId('recRecipientWrap'), sample);        need(byId('recRecipient'), sample);
      show(byId('recPaidWrap'), k === 'dist_sale');
      show(byId('recPaidOnWrap'), k === 'dist_sale' && byId('recPaid').checked);
      show(byId('recFillAll'), k === 'dist_sale' && hasDists);
      byId('recDateLabel').textContent = k === 'dist_sale' ? 'Дата на продажба' : 'Дата';
      byId('recNotesLabel').textContent = gift && !sample ? 'Причина' : 'Бележка';
      recForm.classList.toggle('rec-noprice', !KIND[k].price);
      var shop = KIND[k].shop;
      show(byId('recShopWrap'), shop !== null);  show(byId('recShopHint'), shop !== null);
      byId('recShopText').textContent = shop === 'in' ? 'Добави ги и към наличността в онлайн магазина' : 'Извади ги от наличността в онлайн магазина';
      byId('recShopHint').textContent = shop === 'in'
        ? 'Махнете отметката, ако бройките вече са вписани в наличността на онлайн магазина.'
        : 'Махнете отметката, ако бройките са взети от склада, а не от стоката за онлайн магазина.';
      byId('recSubmit').textContent = KIND[k].submit;
      hintText();
      if (resetLines) { byId('recShop').checked = true; resetRows(); }
      else rows().forEach(function (r) { filterOptions(r); refreshRow(r); });
    }

    rows().forEach(wire);
    recForm.querySelectorAll('input[name=kind]').forEach(function (r) { r.addEventListener('change', function () { applyKind(true); }); });
    recForm.querySelectorAll('input[name=gift_type]').forEach(function (r) { r.addEventListener('change', function () { applyKind(false); }); });
    byId('recPaid').addEventListener('change', function () { show(byId('recPaidOnWrap'), byId('recPaid').checked); });
    distSel.addEventListener('change', function () { hintText(); if (kind() === 'dist_sale') resetRows(); });
    byId('recAddLine').addEventListener('click', function () { addRow().querySelector('[data-line-qty]').focus(); });
    byId('recFillAll').addEventListener('click', function () {
      var h = held();
      if (!h) { distSel.focus(); return; }
      // One line per product they hold, each with everything they still have.
      var keys = Object.keys(h);
      resetRows();
      keys.forEach(function (key, i) {
        if (i === 0) {
          var first = rows()[0];
          first.querySelector('[data-line-item]').value = key;
          first.querySelector('[data-line-qty]').value = h[key];
          refreshRow(first);
        } else addRow(key, h[key]);
      });
      rows()[0].querySelector('[data-line-qty]').focus();
    });
    applyKind(true);
  })();

  // „Поправи наличността“: show what the shop has now for the chosen product.
  var stockItem = document.getElementById('stockItem');
  if (stockItem) stockItem.addEventListener('change', function () {
    var n = itemData[stockItem.value];
    document.getElementById('distStockHint').textContent = n ? 'сега в магазина: ' + n.shop + ' бр.' : '';
    if (n) document.getElementById('distStockQty').value = n.shop;
  });

  // Bulk selection — sales (paid/unpaid) and distributors (archive/restore)
  var bar = document.getElementById('distBulkBar');
  var countEl = document.getElementById('distBulkCount');
  var actionBtn = document.getElementById('distBulkAction');
  var current = null;
  var labels = {
    sales:        { on: 'Отбележи като неплатени', off: 'Отбележи като платени', field: 'paid', noun: 'продажби' },
    distributors: { on: 'Архивирай', off: 'Върни от архива', field: 'active', noun: 'дистрибутори' }
  };
  function boxes(group) { return Array.prototype.slice.call(document.querySelectorAll('.bulk-cb[data-bulk="' + group + '"]')); }
  function update(group) {
    current = group;
    var all = boxes(group), sel = all.filter(function (c) { return c.checked; });
    var head = document.querySelector('.bulk-all[data-bulk="' + group + '"]');
    if (head) { head.checked = sel.length && sel.length === all.length; head.indeterminate = sel.length > 0 && sel.length < all.length; }
    if (!sel.length) { bar.style.display = 'none'; return; }
    var allOn = sel.every(function (c) { return c.dataset.on === '1'; });
    // For sales "on" = paid; for distributors "on" = active (so the action archives).
    actionBtn.textContent = allOn ? labels[group].on : labels[group].off;
    actionBtn.dataset.value = allOn ? '0' : '1';
    countEl.textContent = 'Избрани ' + labels[group].noun + ': ' + sel.length;
    bar.style.display = 'flex';
  }
  function clearBulk() {
    document.querySelectorAll('.bulk-cb, .bulk-all').forEach(function (c) { c.checked = false; c.indeterminate = false; });
    if (bar) bar.style.display = 'none';
  }
  document.querySelectorAll('.bulk-all').forEach(function (head) {
    head.addEventListener('change', function () {
      boxes(head.dataset.bulk).forEach(function (c) { c.checked = head.checked; });
      update(head.dataset.bulk);
    });
  });
  document.querySelectorAll('.bulk-cb').forEach(function (c) {
    c.addEventListener('change', function () {
      // Selecting in one list clears the other — one bulk bar, one list at a time.
      if (current && current !== c.dataset.bulk) boxes(current).forEach(function (o) { o.checked = false; });
      update(c.dataset.bulk);
    });
  });
  if (actionBtn) actionBtn.addEventListener('click', function () {
    if (!current) return;
    var form = document.getElementById('bulkForm-' + current);
    form.querySelectorAll('input[name="ids[]"]').forEach(function (el) { el.remove(); });
    boxes(current).filter(function (c) { return c.checked; }).forEach(function (c) {
      var i = document.createElement('input'); i.type = 'hidden'; i.name = 'ids[]'; i.value = c.value; form.appendChild(i);
    });
    form.querySelector('input[name="' + labels[current].field + '"]').value = actionBtn.dataset.value;
    form.submit();
  });
  var clearBtn = document.getElementById('distBulkClear');
  if (clearBtn) clearBtn.addEventListener('click', clearBulk);

  activate(location.hash.slice(1));
  // After saving or filtering, the page opens on its tab: show the tabs, not the top of the page.
  if (tabKeys.indexOf(tabOf(location.hash.slice(1))) !== -1) {
    // Instant and measured: the admin's smooth scrolling made scrollIntoView overshoot.
    // A save message, when there is one, sits just above the tabs — scroll to it.
    var flash = document.getElementById('distFlash');
    var nav = flash && flash.children.length ? flash : document.getElementById('distTabs');
    // Leave room for the admin's sticky top bar, so the tabs aren't hidden under it.
    var bar = document.querySelector('.admin-topbar');
    var pos = bar ? getComputedStyle(bar).position : '';
    var gap = (pos === 'sticky' || pos === 'fixed' ? bar.getBoundingClientRect().height : 0) + 16;
    if (nav) window.scrollTo({ top: window.scrollY + nav.getBoundingClientRect().top - gap, behavior: 'instant' });
  }
})();
</script>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-footer.php'; ?>
