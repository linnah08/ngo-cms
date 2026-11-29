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

const VOLUNTEER_CATEGORIES = [
    'fee'          => 'такса',
    'transport'    => 'транспорт',
    'food'         => 'храна',
    'dentist'      => 'зъболекар',
    'bank_account' => 'банкова сметка',
    'other'        => 'друго',
];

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
    $pdo->prepare('INSERT INTO volunteers (name, email, phone, token_hash) VALUES (?, ?, ?, ?)')
        ->execute([$name, $email, $phone, hash('sha256', $token)]);
    return ['id' => (int) $pdo->lastInsertId(), 'token' => $token];
}

/** Issue a new link; the old one stops working at once. */
function volunteer_regenerate_token(PDO $pdo, int $volunteer_id): string
{
    $token = volunteer_new_token();
    $pdo->prepare('UPDATE volunteers SET token_hash = ?, token_created_at = NOW() WHERE id = ?')
        ->execute([hash('sha256', $token), $volunteer_id]);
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
                          WHERE r.case_id = ?');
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
function volunteer_report_create(PDO $pdo, int $volunteer_id, int $case_id): array
{
    $number = document_sequence_next($pdo, 'volunteer_expense_report');
    $pdo->prepare('INSERT INTO volunteer_reports (number, volunteer_id, case_id) VALUES (?, ?, ?)')
        ->execute([$number, $volunteer_id, $case_id]);
    return ['id' => (int) $pdo->lastInsertId(), 'number' => $number];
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
