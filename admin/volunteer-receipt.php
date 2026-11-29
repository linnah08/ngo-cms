<?php
/**
 * A volunteer's receipt photo, for the admin only: /admin/volunteer-receipt.php?id=<expense id>.
 * Only files inside documents/volunteer_receipts/ are ever served. Module "volunteers".
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_receipts.php';

admin_require_login();
admin_require_admin();
module_admin_guard('volunteers');

$st = get_pdo()->prepare('SELECT photo_path FROM volunteer_expenses WHERE id = ?');
$st->execute([(int) ($_GET['id'] ?? 0)]);
$abs = volunteer_receipt_abs_path((string) $st->fetchColumn());
if ($abs === null) {
    http_response_code(404);
    exit('Снимката не е намерена.');
}

header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($abs));
header('Content-Length: ' . filesize($abs));
header('Content-Disposition: inline; filename="' . basename($abs) . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($abs);
