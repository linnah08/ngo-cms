<?php
/**
 * Shared stock: another site of the organisation sells items whose stock this
 * site keeps (includes/shared_stock.php). Server to server, POST JSON, signed
 * with the secret this site gave that site in SHARED_STOCK_CLIENTS.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/shared_stock.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function shared_stock_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') shared_stock_reply(405, ['error' => 'POST only']);

$body = (string) file_get_contents('php://input', false, null, 0, 16384);
$headers = [];
foreach (['X-Stock-Client', 'X-Stock-Time', 'X-Stock-Nonce', 'X-Stock-Signature'] as $h) {
    $headers[$h] = (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $h))] ?? '');
}

try {
    $pdo    = get_pdo();
    $client = shared_stock_verify($pdo, $headers, $body);
    if ($client === null) {
        error_log('shared-stock: refused a request with a missing or wrong signature from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        shared_stock_reply(401, ['error' => 'not signed']);
    }
    $req = json_decode($body, true);
    $res = shared_stock_serve($pdo, $client, is_array($req) ? $req : []);
} catch (Throwable $e) {
    error_log('shared-stock: ' . $e->getMessage());
    shared_stock_reply(500, ['error' => 'server']);
}
shared_stock_reply($res['status'], $res['body']);
