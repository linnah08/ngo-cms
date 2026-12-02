<?php
/**
 * Shared document numbering: another site of the organisation asks this one for
 * its next document number (includes/document_numbers.php). Server to server,
 * POST JSON, the site's key in the X-Document-Key header.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function docnum_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') docnum_reply(405, ['error' => 'POST only']);

$client = document_sequence_client_for_key((string) ($_SERVER['HTTP_X_DOCUMENT_KEY'] ?? ''));
if ($client === null) {
    error_log('document-number: refused a request with a missing or wrong key from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    docnum_reply(401, ['error' => 'wrong key']);
}

$req = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
try {
    $res = document_sequence_serve(get_pdo(), $client, is_array($req) ? $req : []);
} catch (Throwable $e) {
    error_log('document-number: ' . $client . ': ' . $e->getMessage());
    docnum_reply(500, ['error' => 'server']);
}
docnum_reply($res['status'], $res['body']);
