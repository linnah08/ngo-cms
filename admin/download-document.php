<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/site_extensions.php';   // document_type_label()

admin_require_shop();

$doc_id = (int) ($_GET['id'] ?? 0);
if (!$doc_id) {
    http_response_code(400);
    exit('Invalid document ID');
}

$pdo = get_pdo();
$stmt = $pdo->prepare('SELECT * FROM documents WHERE id = ?');
$stmt->execute([$doc_id]);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    exit('Документът не е намерен.');
}

$filepath = $_SERVER['DOCUMENT_ROOT'] . '/' . $doc['file_path'];
// nosemgrep: tainted-filename — file_path from the documents row by (int) id, written by the server
if (!file_exists($filepath)) {
    http_response_code(404);
    exit('Файлът не е намерен на сървъра. Генерирайте документа отново.');
}

$label    = document_type_label((string) $doc['type']);   // includes a site's own document kinds
$number   = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $doc['formatted_number']);
$filename = str_replace(['/', '\\'], '-', $label) . '_' . $number . '.pdf';

header('Content-Type: application/pdf');
// Browsers read a bare filename="..." as Latin-1, so a Cyrillic name goes in
// filename*= (RFC 5987) and filename= gets a plain one for old programs.
header('Content-Disposition: inline; filename="dokument_' . $number . '.pdf"; filename*=UTF-8\'\'' . rawurlencode($filename));
// nosemgrep: tainted-filename — file_path from the documents row by (int) id, written by the server
header('Content-Length: ' . filesize($filepath));
header('Cache-Control: private, max-age=0');
// nosemgrep: tainted-filename — file_path from the documents row by (int) id, written by the server
readfile($filepath);
exit;
