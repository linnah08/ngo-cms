<?php
/**
 * Monthly orders report cron script.
 * Schedule + exact command: Admin → Автоматични задачи (includes/scheduled_jobs.php).
 */

// Ensure CLI only
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/admin/includes/db.php';
require_once dirname(__DIR__) . '/includes/mailer.php';
require_once dirname(__DIR__) . '/includes/reports/monthly-orders.php';
require_once dirname(__DIR__) . '/includes/scheduled_jobs.php';
scheduled_job_track('monthly_report');

require_once dirname(__DIR__) . '/includes/reports/shared_report.php';

// Previous calendar month
$ts    = strtotime('first day of last month');
$year  = (int) date('Y', $ts);
$month = (int) date('n', $ts);

$label     = monthly_report_month_label($year, $month);
$filename  = sprintf('report-%04d-%02d.csv', $year, $month);
$site_root = dirname(__DIR__);
$pdo       = get_pdo();
$e         = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

$own_rows = monthly_report_rows($year, $month);
$own_docs = get_monthly_document_attachments($year, $month, $site_root);

// A site that shares document numbers with a home site sends its month there,
// for one combined report. If that fails, it emails its own report after all.
$push_note = '';
if (shared_report_sends_to_home()) {
    $home   = document_sequence_home_name();
    $pushed = shared_report_push($year, $month, $own_rows, $own_docs);
    if ($pushed['ok']) {
        echo "[monthly-report-cron] Report for {$label} sent to {$home} for the combined report.\n";
        exit(0);
    }
    $push_note = '<p style="color:#b42318"><strong>Отчетът не стигна до ' . $e($home) . '</strong>, затова идва тук, '
               . 'а не в общия месечен отчет. Препрати го на счетоводителя заедно с отчета на ' . $e($home) . '.</p>';
}

// The home site waits a while for the other sites' months (their jobs run at the same time).
if (shared_report_is_home()) {
    $deadline = time() + 20 * 60;
    while (shared_report_missing($pdo, $year, $month) && time() < $deadline) sleep(30);
}

$sites = [monthly_report_site_name() => $own_rows];
foreach (shared_report_parts($pdo, $year, $month) as $client => $part) $sites[$client] = $part['rows'];
$combined = shared_report_is_home() || count($sites) > 1;

$csv = monthly_report_csv($sites, $combined);
$tmp = sys_get_temp_dir() . '/' . $filename;
if (file_put_contents($tmp, $csv) === false) {
    error_log("[monthly-report-cron] Failed to write temp file: {$tmp}");
    exit(1);
}

$is_cert = static fn(array $a): bool => ($a['kind'] ?? '') === 'donation_cert'
    || str_contains($a['name'], 'DC-') || str_contains($a['path'], 'donation_cert');
$shared_docs     = shared_report_document_attachments($pdo, $year, $month, $site_root);
$doc_attachments = array_merge($own_docs, $shared_docs);
$cert_count      = count(array_filter($doc_attachments, $is_cert));
$invoice_count   = count($doc_attachments) - $cert_count;

$all_rows  = array_merge(...array_values($sites));
$row_count = monthly_report_order_count($all_rows);

// The site's own report files (includes/site-extensions.php) go along; one that
// fails is left out, and the main report is still sent.
require_once $site_root . '/includes/site_extensions.php';
$site_files = [];
$site_lines = '';
foreach (array_keys(site_reports()) as $rk) {
    $built = site_report_build($rk, $year, $month);
    if ($built !== null) {
        $path = sys_get_temp_dir() . '/' . $built['name'];
        if (file_put_contents($path, $built['csv']) !== false) $site_files[] = ['path' => $path, 'name' => $built['name']];
    }
    $line = site_report_summary($rk, $year, $month);
    if ($line !== '') $site_lines .= '<li>' . $e($line) . '</li>';
}

// Per site, in a combined report.
$per_site = '';
if ($combined) {
    foreach ($sites as $name => $rows) {
        $docs = $name === monthly_report_site_name() ? $own_docs
              : array_filter($shared_docs, static fn($d) => $d['site'] === $name);
        $per_site .= '<li>' . $e($name) . ': <strong>' . monthly_report_order_count($rows) . '</strong> поръчки и продажби, '
                   . 'платено <strong>' . number_format(monthly_report_paid_total($rows), 2, '.', ' ') . ' €</strong>, '
                   . count($docs) . ' документа</li>';
    }
}
$missing      = shared_report_is_home() ? shared_report_missing($pdo, $year, $month) : [];
$missing_note = $missing
    ? '<p style="color:#b42318"><strong>Не е пристигнал отчетът на ' . $e(implode(', ', $missing)) . '.</strong> '
      . 'Когато пристигне, ще го получиш в отделен имейл.</p>'
    : '';

$subject = "Месечен отчет — {$label}";
$body    = "<p>Здравей,</p>
{$push_note}<p>Прилагаме месечния отчет за <strong>{$label}</strong>" . ($combined ? ' — всички сайтове в един отчет' : '') . ".</p>
{$missing_note}<ul>
<li>Поръчки и продажби (платени / върнати): <strong>{$row_count}</strong></li>
<li>Общо платено: <strong>" . number_format(monthly_report_paid_total($all_rows), 2, '.', ' ') . " €</strong></li>
<li>Дарителски удостоверения: <strong>{$cert_count}</strong></li>
<li>Фактури: <strong>{$invoice_count}</strong></li>
{$site_lines}</ul>" . ($per_site !== '' ? "<p>По сайтове:</p><ul>{$per_site}</ul>" : '') . "
<p>Поздрави,<br>" . SITE_NAME_BG . "</p>";

$attachments = array_merge(
    [['path' => $tmp, 'name' => $filename]],
    $site_files,
    array_map(static fn($d) => ['path' => $d['path'], 'name' => $d['name']], $doc_attachments)
);

$ok = send_mail(
    defined('REPORT_EMAIL') ? REPORT_EMAIL : SITE_EMAIL,
    $subject,
    $body,
    '',
    $attachments
);

unlink($tmp);
foreach ($site_files as $f) @unlink($f['path']);

if ($ok) {
    shared_report_mark_sent($pdo, $year, $month);
    echo "[monthly-report-cron] Report for {$label} sent ({$row_count} orders, {$cert_count} certs, {$invoice_count} invoices).\n";
} else {
    error_log("[monthly-report-cron] Failed to send report email for {$label}.");
    exit(1);
}
