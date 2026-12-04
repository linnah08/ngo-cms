<?php
declare(strict_types=1);

/**
 * One monthly report for sites that share document numbering.
 *
 * Two sites of one organisation that share document numbers (includes/
 * document_numbers.php) send the accountant one report: the other site sends its
 * month to the home site, which puts it in its own report — every sale, donation,
 * invoice and certificate of both sites in one email. It uses the same address
 * and key as the numbering, so there is nothing more to set up.
 *
 * On the 1st, the other site's monthly report job sends, over HTTPS to
 * api/monthly-report-part.php:
 *   {action: 'report',   period: 'YYYY-MM', rows: [...], documents: [{name, kind}]}
 *   {action: 'document', period, name, pdf: <base64>}      one per document
 *   {action: 'done',     period}
 * and does not email its own report. When the home site can't be reached it
 * emails its own report after all, saying so, so a month is never lost.
 *
 * The home site's job waits a while for the other sites, then sends the combined
 * report, naming any site whose month has not arrived. A month that arrives after
 * the report went out is emailed on its own when it arrives.
 */

require_once __DIR__ . '/monthly-orders.php';
require_once dirname(__DIR__) . '/document_numbers.php';

/** A document a site sends is refused above this size. */
const SHARED_REPORT_MAX_PDF_BYTES = 10 * 1024 * 1024;
/** The most rows one site's month may have — far above any real month. */
const SHARED_REPORT_MAX_ROWS = 20000;

/** Whether other sites send their month here (this is the home site of the numbering). */
function shared_report_is_home(): bool
{
    return document_sequence_config()['clients'] !== [];
}

/** The sites whose month this site waits for: the numbering's client sites. */
function shared_report_expected_clients(): array
{
    return array_keys(document_sequence_config()['clients']);
}

function shared_report_period(int $year, int $month): string
{
    return sprintf('%04d-%02d', $year, $month);
}

/** Where the documents a site sent are kept: documents/shared_reports/<site>/<YYYY-MM>/. */
function shared_report_dir(string $site_root, string $client, string $period): string
{
    $safe = preg_replace('/[^a-z0-9.-]+/', '-', strtolower($client));
    return rtrim($site_root, '/') . '/documents/shared_reports/' . trim((string) $safe, '.-') . '/' . $period;
}

// ── The home site: receiving ──────────────────────────────────────────────────

/** A row a site sent, checked and trimmed to what the report shows — or null. */
function _shared_report_clean_row($r): ?array
{
    if (!is_array($r)) return null;
    $text = static function ($v, int $max): ?string {
        if (!is_string($v) && !is_int($v) && !is_float($v)) return $v === null ? '' : null;
        $v = trim((string) $v);
        if (mb_strlen($v) > $max || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $v)) return null;
        return $v;
    };
    $date = (string) ($r['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return null;
    if (!isset($r['amount']) || !is_numeric($r['amount'])) return null;
    $row = [
        'date'      => $date,
        'number'    => $text($r['number'] ?? '', 80),
        'label'     => $text($r['label'] ?? '', 120),
        'status'    => $text($r['status'] ?? '', 60),
        'amount'    => round((float) $r['amount'], 2),
        'customer'  => $text($r['customer'] ?? '', 200),
        'recipient' => $text($r['recipient'] ?? '', 40),
    ];
    foreach ($row as $v) if ($v === null) return null;
    return $row;
}

/** A document file name a site may send: a plain PDF name, nothing that leaves the folder. */
function _shared_report_doc_name($name): ?string
{
    $name = is_string($name) ? $name : '';
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.pdf$/', $name) && !str_contains($name, '..') ? $name : null;
}

/**
 * One request from a client site, already identified by its key.
 * @return array{status:int, body:array}
 */
function shared_report_serve(PDO $pdo, string $client, array $req, string $site_root): array
{
    $action = (string) ($req['action'] ?? '');
    $period = (string) ($req['period'] ?? '');
    if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $period)) return ['status' => 400, 'body' => ['error' => 'bad period']];

    if ($action === 'report') {
        $rows_in = $req['rows'] ?? null;
        $docs_in = $req['documents'] ?? [];
        if (!is_array($rows_in) || count($rows_in) > SHARED_REPORT_MAX_ROWS || !is_array($docs_in) || count($docs_in) > 2000) {
            return ['status' => 400, 'body' => ['error' => 'bad report']];
        }
        $rows = [];
        foreach ($rows_in as $r) {
            $clean = _shared_report_clean_row($r);
            if ($clean === null) return ['status' => 400, 'body' => ['error' => 'bad row']];
            $rows[] = $clean;
        }
        $docs = [];
        foreach ($docs_in as $d) {
            $name = _shared_report_doc_name(is_array($d) ? ($d['name'] ?? '') : '');
            if ($name === null) return ['status' => 400, 'body' => ['error' => 'bad document name']];
            $kind = is_array($d) && ($d['kind'] ?? '') === 'donation_cert' ? 'donation_cert' : 'invoice';
            $docs[$name] = ['name' => $name, 'kind' => $kind];
        }
        // Sent again (a retry, or a corrected month): it replaces what came before.
        $pdo->prepare('INSERT INTO monthly_report_parts (client, period, `rows`, documents, completed_at)
                       VALUES (?, ?, ?, ?, NULL)
                       ON DUPLICATE KEY UPDATE `rows` = VALUES(`rows`), documents = VALUES(documents),
                                               completed_at = NULL, received_at = CURRENT_TIMESTAMP')
            ->execute([$client, $period, json_encode($rows, JSON_UNESCAPED_UNICODE), json_encode(array_values($docs), JSON_UNESCAPED_UNICODE)]);
        return ['status' => 200, 'body' => ['ok' => true, 'rows' => count($rows)]];
    }

    $part = _shared_report_part($pdo, $client, $period);
    if ($part === null) return ['status' => 409, 'body' => ['error' => 'send the report first']];

    if ($action === 'document') {
        $name = _shared_report_doc_name($req['name'] ?? '');
        if ($name === null || !in_array($name, array_column($part['documents'], 'name'), true)) {
            return ['status' => 400, 'body' => ['error' => 'unknown document']];
        }
        $pdf = base64_decode((string) ($req['pdf'] ?? ''), true);
        if ($pdf === false || $pdf === '' || strlen($pdf) > SHARED_REPORT_MAX_PDF_BYTES || !str_starts_with($pdf, '%PDF-')) {
            return ['status' => 400, 'body' => ['error' => 'not a pdf']];
        }
        $dir = shared_report_dir($site_root, $client, $period);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("cannot create $dir");
        }
        if (file_put_contents("$dir/$name", $pdf, LOCK_EX) === false) throw new RuntimeException("cannot write $dir/$name");
        return ['status' => 200, 'body' => ['ok' => true]];
    }

    if ($action === 'done') {
        $pdo->prepare('UPDATE monthly_report_parts SET completed_at = CURRENT_TIMESTAMP WHERE client = ? AND period = ?')
            ->execute([$client, $period]);
        // The home site's report already went out without this month: send it on its own.
        $late = shared_report_was_sent($pdo, $period);
        if ($late) shared_report_mail_late_part($pdo, $client, $period, $site_root);
        return ['status' => 200, 'body' => ['ok' => true, 'late' => $late]];
    }

    return ['status' => 400, 'body' => ['error' => 'unknown action']];
}

/** @return array{rows:list<array>, documents:list<array{name:string,kind:string}>, complete:bool}|null */
function _shared_report_part(PDO $pdo, string $client, string $period): ?array
{
    $stmt = $pdo->prepare('SELECT `rows`, documents, completed_at FROM monthly_report_parts WHERE client = ? AND period = ?');
    $stmt->execute([$client, $period]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    return [
        'rows'      => (array) (json_decode((string) $r['rows'], true) ?: []),
        'documents' => (array) (json_decode((string) $r['documents'], true) ?: []),
        'complete'  => $r['completed_at'] !== null,
    ];
}

/**
 * The months other sites sent for this period, finished ones only (a site that
 * is still sending its documents is not in the report yet).
 *
 * @return array<string, array{rows:list<array>, documents:list<array>, complete:bool}> client => part
 */
function shared_report_parts(PDO $pdo, int $year, int $month): array
{
    try {
        $stmt = $pdo->prepare('SELECT client FROM monthly_report_parts WHERE period = ? AND completed_at IS NOT NULL ORDER BY client');
        $stmt->execute([shared_report_period($year, $month)]);
        $clients = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return []; // migration not run yet
    }
    $out = [];
    foreach ($clients as $client) {
        $part = _shared_report_part($pdo, (string) $client, shared_report_period($year, $month));
        if ($part !== null) $out[(string) $client] = $part;
    }
    return $out;
}

/** The client sites whose month has not (fully) arrived. */
function shared_report_missing(PDO $pdo, int $year, int $month): array
{
    return array_values(array_diff(shared_report_expected_clients(), array_keys(shared_report_parts($pdo, $year, $month))));
}

/** The documents the other sites sent for the month, as email attachments. */
function shared_report_document_attachments(PDO $pdo, int $year, int $month, string $site_root, ?string $only_client = null): array
{
    $period = shared_report_period($year, $month);
    $out = [];
    foreach (shared_report_parts($pdo, $year, $month) as $client => $part) {
        if ($only_client !== null && $client !== $only_client) continue;
        foreach ($part['documents'] as $d) {
            $path = shared_report_dir($site_root, $client, $period) . '/' . $d['name'];
            if (!is_file($path)) {
                error_log("[monthly-report] $client did not send {$d['name']}");
                continue;
            }
            $out[] = ['path' => $path, 'name' => $d['name'], 'kind' => $d['kind'], 'site' => $client];
        }
    }
    return $out;
}

function shared_report_was_sent(PDO $pdo, string $period): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM monthly_report_sent WHERE period = ?');
    $stmt->execute([$period]);
    return (bool) $stmt->fetchColumn();
}

/** Record that this site's report for the month went out. */
function shared_report_mark_sent(PDO $pdo, int $year, int $month): void
{
    try {
        $pdo->prepare('INSERT INTO monthly_report_sent (period) VALUES (?) ON DUPLICATE KEY UPDATE sent_at = CURRENT_TIMESTAMP')
            ->execute([shared_report_period($year, $month)]);
    } catch (PDOException $e) {
        error_log('[monthly-report] could not record the sent report: ' . $e->getMessage());
    }
}

/** A client's month that arrived after the combined report went out, emailed on its own. */
function shared_report_mail_late_part(PDO $pdo, string $client, string $period, string $site_root): bool
{
    [$y, $m] = array_map('intval', explode('-', $period));
    $part = shared_report_parts($pdo, $y, $m)[$client] ?? null;
    if ($part === null) return false;
    if (!function_exists('send_mail')) require_once dirname(__DIR__) . '/mailer.php';

    $name = sprintf('report-%s-%s.csv', preg_replace('/[^a-z0-9.-]+/', '-', strtolower($client)), $period);
    $tmp  = sys_get_temp_dir() . '/' . bin2hex(random_bytes(6)) . '-' . $name;
    file_put_contents($tmp, monthly_report_csv([$client => $part['rows']], true));
    $docs = shared_report_document_attachments($pdo, $y, $m, $site_root, $client);

    $e     = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $label = monthly_report_month_label($y, $m);
    $body  = '<p>Здравей,</p><p>Отчетът на <strong>' . $e($client) . '</strong> за <strong>' . $e($label)
           . '</strong> пристигна след месечния отчет, затова го изпращаме отделно.</p><ul>'
           . '<li>Поръчки и продажби: <strong>' . monthly_report_order_count($part['rows']) . '</strong></li>'
           . '<li>Общо платено: <strong>' . number_format(monthly_report_paid_total($part['rows']), 2, '.', ' ') . ' €</strong></li>'
           . '<li>Документи: <strong>' . count($docs) . '</strong></li></ul>'
           . '<p>Поздрави,<br>' . $e(defined('SITE_NAME_BG') ? SITE_NAME_BG : '') . '</p>';
    $ok = send_mail(defined('REPORT_EMAIL') ? REPORT_EMAIL : SITE_EMAIL,
                    "Месечен отчет — {$label} — {$client}", $body, '',
                    array_merge([['path' => $tmp, 'name' => $name]], array_map(static fn($d) => ['path' => $d['path'], 'name' => $d['name']], $docs)));
    @unlink($tmp);
    return $ok;
}

/** "Ноември 2026". */
function monthly_report_month_label(int $year, int $month): string
{
    $names = [1 => 'Януари', 2 => 'Февруари', 3 => 'Март', 4 => 'Април', 5 => 'Май', 6 => 'Юни', 7 => 'Юли',
              8 => 'Август', 9 => 'Септември', 10 => 'Октомври', 11 => 'Ноември', 12 => 'Декември'];
    return ($names[$month] ?? (string) $month) . " $year";
}

// ── The other site: sending ───────────────────────────────────────────────────

/** Whether this site sends its month to the home site instead of emailing it. */
function shared_report_sends_to_home(): bool
{
    $url = document_sequence_config()['url'];
    return $url !== '' && $url !== 'invalid';
}

/**
 * Send this site's month to the home site: its rows, then each invoice and
 * certificate PDF, then 'done'. Tries each request up to three times.
 *
 * @param array<int, array{path:string, name:string}> $documents
 * @return array{ok:bool, error:string}
 */
function shared_report_push(int $year, int $month, array $rows, array $documents): array
{
    $period = shared_report_period($year, $month);
    $docs   = [];
    foreach ($documents as $d) {
        if (_shared_report_doc_name($d['name']) === null) {
            error_log("[monthly-report] not sending {$d['name']}: unusual file name");
            continue;
        }
        $kind = str_contains($d['path'], 'donation_cert') || str_starts_with($d['name'], 'DC-') ? 'donation_cert' : 'invoice';
        $docs[] = ['name' => $d['name'], 'kind' => $kind, 'path' => $d['path']];
    }
    $rows = array_map(static fn($r) => [
        'date' => $r['date'], 'number' => $r['number'], 'label' => $r['label'], 'status' => $r['status'],
        'amount' => round((float) $r['amount'], 2), 'customer' => $r['customer'], 'recipient' => $r['recipient'] ?? '',
    ], $rows);

    $r = _shared_report_send(['action' => 'report', 'period' => $period, 'rows' => $rows,
                              'documents' => array_map(static fn($d) => ['name' => $d['name'], 'kind' => $d['kind']], $docs)]);
    if (!$r['ok']) return $r;
    foreach ($docs as $d) {
        $pdf = @file_get_contents($d['path']);
        if ($pdf === false) return ['ok' => false, 'error' => "не може да се прочете {$d['name']}"];
        $r = _shared_report_send(['action' => 'document', 'period' => $period, 'name' => $d['name'], 'pdf' => base64_encode($pdf)]);
        if (!$r['ok']) return $r;
    }
    return _shared_report_send(['action' => 'done', 'period' => $period]);
}

/**
 * One request to the home site, tried up to three times.
 * Tests set $GLOBALS['_shared_report_transport'] = fn(string $url, string $key, array $body): array{status:int, json:?array}.
 * @return array{ok:bool, error:string}
 */
function _shared_report_send(array $body): array
{
    $c = document_sequence_config();
    $send = $GLOBALS['_shared_report_transport'] ?? static fn(string $url, string $key, array $b) => _shared_report_http_post($url, $key, $b);
    $last = '';
    for ($try = 1; $try <= 3; $try++) {
        try {
            $r = $send($c['url'] . '/api/monthly-report-part.php', $c['key'], $body);
        } catch (Throwable $e) {
            $r = ['status' => 0, 'json' => null, 'error' => $e->getMessage()];
        }
        if (($r['status'] ?? 0) === 200 && !empty($r['json']['ok'])) return ['ok' => true, 'error' => ''];
        $last = 'HTTP ' . ($r['status'] ?? 0) . (isset($r['json']['error']) ? ' ' . $r['json']['error'] : '') . (!empty($r['error']) ? ' ' . $r['error'] : '');
        // A refusal (wrong key, bad data) won't change on a retry.
        if (in_array($r['status'] ?? 0, [400, 401, 404, 405, 409], true)) break;
        if ($try < 3 && empty($GLOBALS['_shared_report_transport'])) sleep(5 * $try);
    }
    error_log('[monthly-report] sending to ' . $c['url'] . ' failed (' . ($body['action'] ?? '') . "): $last");
    return ['ok' => false, 'error' => $last];
}

/** @return array{status:int, json:?array, error:string} */
function _shared_report_http_post(string $url, string $key, array $body): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'X-Document-Key: ' . $key],
    ]);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = $raw === false ? curl_error($ch) : '';
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'error' => $error];
}
