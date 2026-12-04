<?php
/**
 * Combined monthly report: another site of the organisation sends its month here
 * (includes/reports/shared_report.php). Server to server, POST JSON, the site's
 * document-numbering key in the X-Document-Key header.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/reports/shared_report.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function report_part_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') report_part_reply(405, ['error' => 'POST only']);

$client = document_sequence_client_for_key((string) ($_SERVER['HTTP_X_DOCUMENT_KEY'] ?? ''));
if ($client === null) {
    error_log('monthly-report-part: refused a request with a missing or wrong key from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    report_part_reply(401, ['error' => 'wrong key']);
}

// A document is at most SHARED_REPORT_MAX_PDF_BYTES, base64 adds a third.
$limit = (int) (SHARED_REPORT_MAX_PDF_BYTES * 1.4) + 65536;
$raw   = (string) file_get_contents('php://input', false, null, 0, $limit + 1);
if (strlen($raw) > $limit) report_part_reply(413, ['error' => 'too large']);

$req = json_decode($raw, true);
try {
    $res = shared_report_serve(get_pdo(), $client, is_array($req) ? $req : [], $_SERVER['DOCUMENT_ROOT']);
} catch (Throwable $e) {
    error_log('monthly-report-part: ' . $client . ': ' . $e->getMessage());
    report_part_reply(500, ['error' => 'server']);
}
report_part_reply($res['status'], $res['body']);
