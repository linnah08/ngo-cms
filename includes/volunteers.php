<?php
/**
 * Volunteers module (feature 'volunteers') — core helpers.
 *
 * A volunteer reaches their page through a personal link: a random token in the
 * URL of which only the sha256 is stored, so the link can be shown once and
 * revoked by issuing a new one. Each young person they accompany is a "case"
 * (display name only — never ЕГН or photos) with a spending limit. Every
 * submission is a report with a sequential incoming number used in the bank
 * transfer reference; its receipt photos become expense rows.
 */

require_once __DIR__ . '/document_numbers.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/campaign_expense_types.php';

const VOLUNTEER_FUNDING_SOURCES = [
    'program' => 'програма',
    'bazaar'  => 'базари',
];

const VOLUNTEER_DEFAULT_LIMIT = 150.0;

function volunteer_new_token(): string
{
    return bin2hex(random_bytes(32));
}

/** @return array{id:int, token:string} */
function volunteer_create(PDO $pdo, string $name, string $email, string $phone): array
{
    $token = volunteer_new_token();
    $pdo->prepare('INSERT INTO volunteers (name, email, phone, token_hash, token_enc) VALUES (?, ?, ?, ?, ?)')
        ->execute([$name, $email, $phone, hash('sha256', $token), settings_encrypt($token)]);
    return ['id' => (int) $pdo->lastInsertId(), 'token' => $token];
}

/** Issue a new link; the old one stops working at once. */
function volunteer_regenerate_token(PDO $pdo, int $volunteer_id): string
{
    $token = volunteer_new_token();
    $pdo->prepare('UPDATE volunteers SET token_hash = ?, token_enc = ?, token_created_at = NOW() WHERE id = ?')
        ->execute([hash('sha256', $token), settings_encrypt($token), $volunteer_id]);
    return $token;
}

/**
 * The volunteer's current link token, for the admin's „Копирай линка“ and the
 * guide email. Kept encrypted with SETTINGS_ENCRYPTION_KEY; null if it can't
 * be read back or no longer matches the hash.
 */
function volunteer_link_token(array $vol): ?string
{
    $enc = (string) ($vol['token_enc'] ?? '');
    if ($enc === '') return null;
    $token = settings_decrypt($enc);
    if ($token === '' || !hash_equals((string) ($vol['token_hash'] ?? ''), hash('sha256', $token))) return null;
    return $token;
}

/** The active volunteer this link belongs to, or null. */
function volunteer_by_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    $st = $pdo->prepare('SELECT * FROM volunteers WHERE token_hash = ? AND active = 1');
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function volunteer_case_create(PDO $pdo, string $display_name, int $volunteer_id, ?float $limit_eur = null): int
{
    $pdo->prepare('INSERT INTO volunteer_cases (display_name, volunteer_id, limit_eur) VALUES (?, ?, ?)')
        ->execute([$display_name, $volunteer_id, $limit_eur]);
    return (int) $pdo->lastInsertId();
}

/** Open cases of one volunteer, oldest first. */
function volunteer_cases_for(PDO $pdo, int $volunteer_id): array
{
    $st = $pdo->prepare('SELECT * FROM volunteer_cases WHERE volunteer_id = ? AND closed_at IS NULL ORDER BY id');
    $st->execute([$volunteer_id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** The case's own limit, else the site setting, else €150. */
function volunteer_case_limit(array $case): float
{
    if (isset($case['limit_eur']) && $case['limit_eur'] !== null && $case['limit_eur'] !== '') {
        return round((float) $case['limit_eur'], 2);
    }
    $setting = function_exists('setting_get') ? trim(setting_get('volunteers_case_limit')) : '';
    if ($setting !== '' && is_numeric($setting) && (float) $setting > 0) return round((float) $setting, 2);
    return VOLUNTEER_DEFAULT_LIMIT;
}

function volunteer_case_spent(PDO $pdo, int $case_id): float
{
    $st = $pdo->prepare('SELECT COALESCE(SUM(e.amount), 0) FROM volunteer_expenses e
                           JOIN volunteer_reports r ON r.id = e.report_id
                          WHERE r.case_id = ? AND r.status <> \'cancelled\'');
    $st->execute([$case_id]);
    return round((float) $st->fetchColumn(), 2);
}

function volunteer_case_remaining(PDO $pdo, array $case): float
{
    return round(volunteer_case_limit($case) - volunteer_case_spent($pdo, (int) $case['id']), 2);
}

/**
 * A new report with the next incoming number. Call inside the caller's
 * transaction when expense rows are added with it, so a failed upload leaves
 * no report behind (the number may then be skipped — numbers never repeat).
 *
 * @return array{id:int, number:int}
 */
function volunteer_report_create(PDO $pdo, int $volunteer_id, int $case_id, ?string $form_key = null): array
{
    $number = document_sequence_next($pdo, 'volunteer_expense_report');
    $pdo->prepare('INSERT INTO volunteer_reports (number, volunteer_id, case_id, form_key) VALUES (?, ?, ?, ?)')
        ->execute([$number, $volunteer_id, $case_id, $form_key]);
    return ['id' => (int) $pdo->lastInsertId(), 'number' => $number];
}

/**
 * Delete a report made by mistake, with its expense rows and the receipt
 * photos no other row uses. Only a report not yet paid (to be reimbursed, or
 * cancelled): a reimbursed one is the record of money sent. Its number is not
 * reused — the list simply skips it.
 *
 * @return array{ok:bool, message:string}
 */
function volunteer_report_delete(PDO $pdo, int $report_id): array
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, number, status FROM volunteer_reports WHERE id = ? FOR UPDATE');
        $st->execute([$report_id]);
        $report = $st->fetch(PDO::FETCH_ASSOC);
        if (!$report) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Този отчет вече не съществува. Презаредете страницата.'];
        }
        $label = volunteer_report_number_label((int) $report['number']);
        if ($report['status'] === 'reimbursed') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Отчет № ' . $label . ' вече е възстановен и доброволецът е получил сумата — не може да се изтрие.'];
        }
        $ph = $pdo->prepare('SELECT DISTINCT photo_path FROM volunteer_expenses WHERE report_id = ?');
        $ph->execute([$report_id]);
        $photos = $ph->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare('DELETE FROM volunteer_expenses WHERE report_id = ?')->execute([$report_id]);
        $pdo->prepare('DELETE FROM volunteer_reports WHERE id = ?')->execute([$report_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    // Files go only once the rows are gone for good, and only if nothing else uses them.
    require_once __DIR__ . '/volunteer_receipts.php';
    $used = $pdo->prepare('SELECT COUNT(*) FROM volunteer_expenses WHERE photo_path = ?');
    foreach ($photos as $path) {
        $used->execute([(string) $path]);
        if ((int) $used->fetchColumn() > 0) continue;
        $abs = volunteer_receipt_abs_path((string) $path);
        if ($abs !== null) @unlink($abs);
    }
    return ['ok' => true, 'message' => 'Отчет № ' . $label . ' е изтрит заедно с редовете и снимките му.'];
}

function volunteer_report_number_label(int $number): string
{
    return str_pad((string) $number, 3, '0', STR_PAD_LEFT);
}

function volunteer_transfer_reference(int $number): string
{
    return 'Възстановяване на разходи по отчет № ' . volunteer_report_number_label($number);
}

function volunteer_link_url(string $token, string $lang = 'bg'): string
{
    $path = $lang === 'en' ? '/en/volunteers/' : '/dobrovolci/';
    return rtrim(SITE_URL, '/') . $path . '?k=' . rawurlencode($token);
}

/**
 * Fill the guide's placeholders. The guide itself is admin-authored HTML; the
 * values are escaped. Placeholders: {{ime}}, {{link}}, {{ostatak}}.
 */
function volunteer_guide_render(string $html, array $vars): string
{
    $map = [];
    foreach (['ime', 'link', 'ostatak'] as $k) {
        $map['{{' . $k . '}}'] = htmlspecialchars((string) ($vars[$k] ?? ''), ENT_QUOTES, 'UTF-8');
    }
    return strtr($html, $map);
}

/** "€42.47" — EUR only. */
function volunteer_money(float $amount): string
{
    return '€' . number_format($amount, 2, '.', '');
}

/** Uppercase, no spaces, checksum verified (ISO 13616 mod 97) — or null. */
function volunteer_iban_normalize(string $iban): ?string
{
    $iban = strtoupper(preg_replace('/\s+/', '', $iban));
    if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) return null;
    $moved = substr($iban, 4) . substr($iban, 0, 4);
    $rem = 0;
    foreach (str_split($moved) as $ch) {
        $digits = ctype_digit($ch) ? $ch : (string) (ord($ch) - 55);
        foreach (str_split($digits) as $d) $rem = ($rem * 10 + (int) $d) % 97;
    }
    return $rem === 1 ? $iban : null;
}

/**
 * The email to the organisation about a new report.
 *
 * @return array{subject:string, body:string}
 */
function volunteer_report_admin_email(int $number, string $volunteer_name, string $case_name, int $photo_count, int $report_id): array
{
    $label = volunteer_report_number_label($number);
    $url   = rtrim(SITE_URL, '/') . '/admin/volunteer-expenses.php?report=' . $report_id;
    $e     = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $photos = $photo_count === 1 ? '1 снимка' : $photo_count . ' снимки';
    return [
        'subject' => 'Нов отчет за разходи № ' . $label . ' от ' . $volunteer_name,
        'body'    => '<p>' . $e($volunteer_name) . ' изпрати отчет за разходи <strong>№ ' . $e($label) . '</strong> за '
            . $e($case_name) . ' (' . $photos . ').</p>'
            . '<p>Сайтът разчита бележките сам. Прегледай сумите и отбележи кога си превел парите:</p>'
            . '<p><a href="' . $e($url) . '" style="color:#0387A5;">' . $e($url) . '</a></p>',
    ];
}

/**
 * The email to a volunteer whose reports were marked reimbursed.
 *
 * @param list<array{number:int, total:float}> $reports
 * @return array{subject:string, body:string}
 */
function volunteer_reimbursed_email(string $volunteer_name, array $reports): array
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $nums  = array_map(fn($r) => '№ ' . volunteer_report_number_label((int) $r['number']), $reports);
    $total = array_sum(array_map(fn($r) => (float) $r['total'], $reports));
    $items = '';
    foreach ($reports as $r) {
        $items .= '<li>Отчет № ' . $e(volunteer_report_number_label((int) $r['number'])) . ' — ' . $e(volunteer_money((float) $r['total'])) . '</li>';
    }
    return [
        'subject' => 'Преведохме ти парите по отчет ' . implode(', ', $nums),
        'body'    => '<p>Здравей, ' . $e($volunteer_name) . '!</p>'
            . '<p>Преведохме ти ' . $e(volunteer_money($total)) . ' по сметката, която ни даде:</p><ul>' . $items . '</ul>'
            . '<p>Основанието на превода е „' . $e(volunteer_transfer_reference((int) $reports[0]['number'])) . '“'
            . (count($reports) > 1 ? ' (и следващите номера)' : '') . '.</p>'
            . '<p>Благодарим ти, че помагаш!</p>',
    ];
}

/** The guide as the organisation wrote it in Admin → Доброволци, else the sample. */
function volunteer_guide_html(string $lang = 'bg'): string
{
    $key = $lang === 'en' ? 'volunteers_guide_en' : 'volunteers_guide_bg';
    $own = function_exists('setting_get') ? trim(setting_get($key)) : '';
    return $own !== '' ? $own : volunteer_guide_default($lang);
}

/** A neutral sample: each organisation describes its own city's transport. */
function volunteer_guide_default(string $lang = 'bg'): string
{
    if ($lang === 'en') {
        return '<h2>Transport</h2>'
            . '<p>Here the organisation describes where and how to get transport cards for {{ime}}: which office, which documents, which discounts.</p>'
            . '<h2>How you get your money back</h2>'
            . '<ol><li>Keep the till receipt.</li>'
            . '<li>Photograph only the receipt — never ID cards, transport cards or documents.</li>'
            . '<li>Open your link: {{link}}, choose {{ime}}, add the photos and press „Send“.</li>'
            . '<li>We transfer the money within 7 days and email you when it is done.</li></ol>'
            . '<p>Left for {{ime}}: {{ostatak}}.</p>';
    }
    return '<h2>Транспорт</h2>'
        . '<p>Тук организацията описва къде и как се вадят карти за транспорт за {{ime}}: коя каса, какви документи, какви отстъпки.</p>'
        . '<h2>Как си връщаш парите</h2>'
        . '<ol><li>Пази касовата бележка.</li>'
        . '<li>Снимай само бележката — не лични карти, карти за транспорт или документи.</li>'
        . '<li>Отвори линка си: {{link}}, избери {{ime}}, добави снимките и натисни „Изпрати“.</li>'
        . '<li>Превеждаме парите до 7 дни и ти пишем по имейл, когато са преведени.</li></ol>'
        . '<p>Остават за {{ime}}: {{ostatak}}.</p>';
}

/**
 * The guide emailed to a volunteer when a young person is linked to them.
 *
 * @return array{subject:string, body:string}
 */
function volunteer_guide_email(string $volunteer_name, string $case_name, string $link, float $remaining, string $guide_html): array
{
    $first = trim(explode(' ', $volunteer_name)[0]);
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return [
        'subject' => 'Как да си връщаш разходите за ' . $case_name,
        'body'    => '<p>Здравей, ' . $e($first) . '!</p>'
            . '<p>Свързахме те с ' . $e($case_name) . '. Ето как работи възстановяването на разходите:</p>'
            . volunteer_guide_render($guide_html, ['ime' => $case_name, 'link' => $link, 'ostatak' => volunteer_money($remaining)])
            . '<p>Твоят личен линк: <a href="' . $e($link) . '" style="color:#0387A5;">' . $e($link) . '</a></p>'
            . '<p>Не го препращай на други хора — с него се изпращат отчети от твое име.</p>',
    ];
}

/**
 * Numbers of the given unreimbursed reports that can't be reimbursed yet: a
 * row still without an amount (being read, or „попълни ръчно“), a row paid
 * from a campaign still without an expense type, or nothing to pay.
 *
 * @return int[]
 */
function volunteer_reports_incomplete(PDO $pdo, array $report_ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $report_ids), fn($i) => $i > 0)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT r.number FROM volunteer_reports r
                          WHERE r.id IN ($in) AND r.status = 'submitted'
                            AND (EXISTS (SELECT 1 FROM volunteer_expenses x WHERE x.report_id = r.id
                                          AND (x.amount IS NULL OR (x.campaign_id IS NOT NULL AND x.expense_type_id IS NULL)))
                                 OR (SELECT COALESCE(SUM(e.amount), 0) FROM volunteer_expenses e WHERE e.report_id = r.id) <= 0)
                          ORDER BY r.number");
    $st->execute($ids);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Mark reports as reimbursed. Reports already reimbursed, or with a row still
 * missing its amount (or, paid from a campaign, its type), or with nothing to
 * pay, are skipped. With
 * $notify, each volunteer gets one email listing their reports and the total.
 * $mailer(to, subject, body_html): bool — tests pass a fake; default send_mail.
 * Returns how many reports changed.
 */
function volunteer_reports_mark_reimbursed(PDO $pdo, array $report_ids, int $admin_id, bool $notify = true, ?callable $mailer = null, ?int &$mailed = null): int
{
    $mailed = 0;
    $ids = array_values(array_unique(array_filter(array_map('intval', $report_ids), fn($i) => $i > 0)));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT r.id, r.number, r.volunteer_id, v.name, v.email,
                                (SELECT COALESCE(SUM(e.amount), 0) FROM volunteer_expenses e WHERE e.report_id = r.id) AS total
                           FROM volunteer_reports r JOIN volunteers v ON v.id = r.volunteer_id
                          WHERE r.id IN ($in) AND r.status = 'submitted'
                            AND NOT EXISTS (SELECT 1 FROM volunteer_expenses x WHERE x.report_id = r.id
                                             AND (x.amount IS NULL OR (x.campaign_id IS NOT NULL AND x.expense_type_id IS NULL)))
                          HAVING total > 0
                          ORDER BY r.number");
    $st->execute($ids);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    $upd = $pdo->prepare("UPDATE volunteer_reports SET status = 'reimbursed', reimbursed_at = NOW(), reimbursed_by = ?
                           WHERE id = ? AND status = 'submitted'");
    $by_vol = [];
    $changed = 0;
    foreach ($rows as $r) {
        $upd->execute([$admin_id ?: null, $r['id']]);
        if ($upd->rowCount() < 1) continue;
        $changed++;
        $by_vol[(int) $r['volunteer_id']]['name']  = (string) $r['name'];
        $by_vol[(int) $r['volunteer_id']]['email'] = (string) $r['email'];
        $by_vol[(int) $r['volunteer_id']]['reports'][] = ['number' => (int) $r['number'], 'total' => (float) $r['total']];
    }

    if ($notify) {
        $mailer ??= static function (string $to, string $subject, string $body): bool {
            require_once __DIR__ . '/mailer.php';
            return send_mail($to, $subject, email_wrap($body));
        };
        foreach ($by_vol as $v) {
            if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) continue;
            $mail = volunteer_reimbursed_email($v['name'], $v['reports']);
            try {
                if ($mailer($v['email'], $mail['subject'], $mail['body'])) $mailed++;
            } catch (Throwable $e) {
                error_log('volunteer reimbursed mail: ' . $e->getMessage());
            }
        }
    }
    return $changed;
}

/**
 * Where an expense's money came from, as the dropdown on Admin → Разходи
 * offers it: the fixed sources, then one option per campaign that is still
 * open (plus the one the row already has, so it stays selected).
 *
 * @return array<string, string> value => label
 */
function volunteer_funding_options(?int $currentCampaignId = null, ?bool $campaignsOn = null): array
{
    $opts = VOLUNTEER_FUNDING_SOURCES;
    $campaignsOn ??= feature_enabled('campaign');
    if (!$campaignsOn && !$currentCampaignId) return $opts;
    require_once __DIR__ . '/campaigns.php';
    // Module off: no new tags, but a row keeps the one it has (saving it must not clear it).
    $list = $campaignsOn ? campaigns_for_tagging($currentCampaignId) : array_filter([campaign_by_id((int) $currentCampaignId)]);
    foreach ($list as $c) {
        $opts['campaign:' . (int) $c['id']] = 'Кампания: ' . $c['title'];
    }
    return $opts;
}

/** The dropdown value for a stored row (funding_source + campaign_id). */
function volunteer_funding_value(array $row): string
{
    if (($row['funding_source'] ?? '') === 'campaign' && !empty($row['campaign_id'])) {
        return 'campaign:' . (int) $row['campaign_id'];
    }
    return (string) ($row['funding_source'] ?? '');
}

/**
 * A posted dropdown value → the two columns, or null when it isn't a real
 * choice (an unknown source, or a campaign that doesn't exist).
 *
 * @return array{source: ?string, campaign_id: ?int}|null
 */
function volunteer_funding_parse(string $value): ?array
{
    if ($value === '') return ['source' => null, 'campaign_id' => null];
    if (isset(VOLUNTEER_FUNDING_SOURCES[$value])) return ['source' => $value, 'campaign_id' => null];
    if (!preg_match('/^campaign:([1-9]\d{0,9})$/', $value, $m)) return null;
    require_once __DIR__ . '/campaigns.php';
    return campaign_by_id((int) $m[1]) ? ['source' => 'campaign', 'campaign_id' => (int) $m[1]] : null;
}

/**
 * Where one report's money came from: the dropdown value all its rows share,
 * '' when none is set (or the report has no rows), or null when the rows were
 * tagged differently (from before the source was chosen per report).
 */
function volunteer_report_funding_value(array $rows): ?string
{
    $values = array_unique(array_map('volunteer_funding_value', $rows));
    if (!$values) return '';
    return count($values) === 1 ? reset($values) : null;
}

/**
 * Set one source on every row of a report — the money for a report comes from
 * one place. Expense types belong to a campaign, so a row loses a type that
 * isn't the new campaign's (and every type, for the program or bazaars), and
 * then gets the new campaign's type matching its hint, if there is one.
 */
function volunteer_report_set_funding(PDO $pdo, int $reportId, array $funding): void
{
    $cid = $funding['campaign_id'] !== null ? (int) $funding['campaign_id'] : 0;
    $pdo->prepare('UPDATE volunteer_expenses SET funding_source = ?, campaign_id = ? WHERE report_id = ?')
        ->execute([$funding['source'], $funding['campaign_id'], $reportId]);
    $pdo->prepare('UPDATE volunteer_expenses SET expense_type_id = NULL
                    WHERE report_id = ? AND expense_type_id IS NOT NULL
                      AND expense_type_id NOT IN (SELECT id FROM campaign_expense_types WHERE campaign_id = ?)')
        ->execute([$reportId, $cid]);
    if ($cid > 0) volunteer_expenses_match_types($pdo, $cid, $reportId);
}
