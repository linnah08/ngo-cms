<?php
/**
 * The receipt (електронна бележка) issued by itself when an order is paid —
 * by card, by IRIS, or when an admin marks it „Платено“ on the order page —
 * so nobody has to press the button on the order page.
 *
 * Only orders that would get a receipt from that button: physical orders
 * without company data. Company orders get an invoice instead, which stays a
 * manual step (they show under „За фактуриране“ on the dashboard).
 *
 * A receipt that cannot be issued never stands in the way of the payment: the
 * order stays paid, the error is reported, and the button still works.
 */

require_once __DIR__ . '/issue_document.php';
require_once dirname(__DIR__) . '/payment/payment_errors.php';

/**
 * Does this order get a receipt (and not an invoice or nothing)?
 * The same rule as the receipt button in admin/generate-document.php.
 */
function order_receipt_applies(array $order): bool
{
    if (($order['type'] ?? '') !== 'physical') return false;
    $raw = $order['invoice_data'] ?? null;
    if ($raw === null || $raw === '') return true;
    $invoice_data = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if (!is_array($invoice_data)) return false;   // damaged company data: let a person look at it
    return empty($invoice_data['needs_invoice']);
}

/**
 * Issue the order's receipt if it gets one and has none yet.
 *
 * @return array{status: 'issued'|'exists'|'skipped'|'failed', doc?: array{id: int, formatted_number: string, filepath: string, filename: string}, error?: string}
 */
function order_auto_receipt(PDO $pdo, array $order): array
{
    if (!order_receipt_applies($order)) {
        return ['status' => 'skipped'];
    }
    $order_id = (int) $order['id'];

    $stmt = $pdo->prepare("SELECT id, formatted_number, file_path FROM documents WHERE order_id = ? AND type = 'receipt' AND refund_id = 0");
    $stmt->execute([$order_id]);
    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $root = dirname(__DIR__, 2);
        return ['status' => 'exists', 'doc' => [
            'id'               => (int) $row['id'],
            'formatted_number' => (string) $row['formatted_number'],
            'filepath'         => $root . '/' . $row['file_path'],
            'filename'         => basename((string) $row['file_path']),
        ]];
    }

    $items = json_decode((string) ($order['items'] ?? '[]'), true);
    if (!is_array($items)) {
        $error = 'данните за артикулите на поръчката са повредени';
        payment_error_report('Електронната бележка не е издадена автоматично — издайте я от страницата на поръчката', (string) $order['order_number'], $error);
        return ['status' => 'failed', 'error' => $error];
    }

    try {
        $doc = document_issue($pdo, $order, $items, 'receipt');
    } catch (Throwable $e) {
        payment_error_report('Електронната бележка не е издадена автоматично — издайте я от страницата на поръчката', (string) $order['order_number'], $e);
        return ['status' => 'failed', 'error' => $e instanceof DocumentIssueError ? $e->getMessage() : 'неочаквана грешка'];
    }
    return ['status' => 'issued', 'doc' => $doc];
}
