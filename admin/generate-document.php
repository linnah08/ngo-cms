<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/mailer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/signer.php';   // who signs certificates (also for a site that kept an older config.php)

admin_require_shop();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    http_response_code(400);
    exit('Invalid request');
}

$order_id = (int) ($_POST['order_id'] ?? 0);
$doc_type = $_POST['doc_type'] ?? '';

if (!$order_id || !in_array($doc_type, ['invoice', 'receipt', 'donation_cert', 'credit_note'], true)) {
    header('Location: /admin/orders.php?doc_error=' . urlencode('Невалидни параметри.'));
    exit;
}

$pdo = get_pdo();

$stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
$stmt->execute([$order_id]);
$order = $stmt->fetch();
if (!$order) {
    header('Location: /admin/orders.php?doc_error=' . urlencode('Поръчката не е намерена.'));
    exit;
}

// Decode items — malformed JSON is a data error, not just an empty list
$items_raw = json_decode($order['items'] ?? '[]', true);
if (!is_array($items_raw)) {
    _om_log('ERROR', "generate-document: malformed items JSON for order {$order_id}: " . $order['items']);
    header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode('Грешка: данните за артикулите на поръчката са повредени.'));
    exit;
}
$items = $items_raw;

// Decode invoice_data — null is valid (no B2B data), malformed JSON is not
$invoice_data_raw = $order['invoice_data'] ?? null;
if ($invoice_data_raw !== null && $invoice_data_raw !== '') {
    $invoice_data = json_decode($invoice_data_raw, true);
    if (!is_array($invoice_data)) {
        _om_log('ERROR', "generate-document: malformed invoice_data JSON for order {$order_id}: " . $invoice_data_raw);
        header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode('Грешка: фирмените данни на поръчката са повредени.'));
        exit;
    }
} else {
    $invoice_data = null;
}

// Validate doc type is applicable for this order
$has_physical = $order['type'] === 'physical';
$has_donation = $order['type'] === 'donation'
    || count(array_filter($items, fn($i) => ($i['type'] ?? '') === 'donation')) > 0;
$is_b2b       = !empty($invoice_data['needs_invoice']);

if ($doc_type === 'invoice' && (!$has_physical || !$is_b2b)) {
    header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode('Фактура може да се издаде само за поръчки с попълнени фирмени данни.'));
    exit;
}
if ($doc_type === 'receipt' && (!$has_physical || $is_b2b)) {
    header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode('Бележката не е приложима за тази поръчка.'));
    exit;
}
if ($doc_type === 'donation_cert' && !$has_donation) {
    header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode('Сертификатът е приложим само за дарения.'));
    exit;
}

// Partial refund credit note: the refund it is for (from the refund list on the order page)
$refund_id = $doc_type === 'credit_note' ? max(0, (int) ($_POST['refund_id'] ?? 0)) : 0;
$extra     = [];
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/issue_document.php';
if ($refund_id > 0) {
    $rs = $pdo->prepare('SELECT * FROM order_refunds WHERE id = ? AND order_id = ?');
    $rs->execute([$refund_id, $order_id]);
    $refund = $rs->fetch();
    if (!$refund) {
        header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode('Връщането не е намерено.'));
        exit;
    }
    $extra['refund'] = $refund;
} elseif ($doc_type === 'credit_note') {
    // The full credit note on cancellation: what earlier partial credit notes already credited
    $extra['already_credited'] = document_partial_credits($pdo, $order_id);
}

try {
    $issued = document_issue($pdo, $order, $items, $doc_type, $refund_id, $extra);
} catch (DocumentIssueError $e) {
    header('Location: /admin/order-view.php?id=' . $order_id . '&doc_error=' . urlencode($e->getMessage()));
    exit;
}
$doc_formatted = $issued['formatted_number'];
$filepath      = $issued['filepath'];
$filename      = $issued['filename'];

// Email the customer when a credit note is issued (a partial refund's note was
// already sent with the refund email; regenerating it doesn't email again)
if ($doc_type === 'credit_note' && $refund_id === 0) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/email-templates.php';
    $lang = $order['lang'] ?? 'bg';
    $tpl  = email_tpl_get('credit-note-customer', $lang, email_tpl_order_vars($order) + [
        'doc_number'    => $doc_formatted,
    ]);
    $body = render_email('credit-note-customer', [
        'order' => $order,
        'tpl'   => $tpl,
    ]);
    send_order_mail(
        (int)$order_id,
        $order['customer_email'],
        $tpl['subject'],
        $body,
        ['template_key' => 'credit-note-customer', 'attachments' => [['path' => $filepath, 'name' => $filename]]]
    );
}

// Notify the signer when a donation cert is ready, unless they switched the email
// off. Nobody chosen: the dashboard tells the admins to choose someone
// (signer_missing_notice_html()).
if ($doc_type === 'donation_cert' && ($signer_email = cert_sign_notify_email()) !== null) {
    send_mail(
        $signer_email,
        admin_mail_subject('Сертификат за дарение #' . $doc_formatted . ' — нужен подпис'),
        render_email('cert-needs-signature', [
            'order'    => $order,
            'document' => ['formatted_number' => $doc_formatted],
            'order_id' => $order_id,
        ])
    );
}

header('Location: /admin/order-view.php?id=' . $order_id . '&doc_success=' . urlencode('Документът е генериран успешно.'));
exit;
