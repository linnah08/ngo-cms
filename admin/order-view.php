<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/payment_errors.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/mailer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/email-templates.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/DocumentGenerator.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/TicketGenerator.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/pledge_shipping.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/order_view.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/images.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/unpaid_orders.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/order_refund.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/payment/order_partial_refund.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/order_email_composer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/order_shipment.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/donation_cert_delete.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/donation_cert_name.php';

admin_require_shop();

$pdo = get_pdo();
$id  = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: /admin/orders.php'); exit; }

$stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
$stmt->execute([$id]);
$order = $stmt->fetch();
if (!$order) { header('Location: /admin/orders.php'); exit; }

$items          = json_decode($order['items'], true) ?? [];
// Prefill for the Speedy label: the order's weight from each product's weight (or the default)
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/parcel_weight.php';
$label_weight_kg = parcel_for_items($pdo, $items)['weight'];

// Pre-load product variants for print items so we can compute cm measurements
$_print_variants = [];
$_print_pids = array_unique(array_filter(array_column($items, 'product_id'), fn($p) => $p > 0));
if ($_print_pids) {
    $_in   = implode(',', array_fill(0, count($_print_pids), '?'));
    $_vstmt = $pdo->prepare("SELECT id, variants FROM products WHERE id IN ($_in)");
    $_vstmt->execute(array_values($_print_pids));
    foreach ($_vstmt->fetchAll() as $_vrow) {
        $_print_variants[(int)$_vrow['id']] = json_decode($_vrow['variants'] ?? '{}', true) ?? [];
    }
}

$is_ticket      = $order['type'] === 'ticket';
$ticket_item    = $is_ticket ? ($items[0] ?? []) : [];

// For ticket orders, load the pledge to get all generated PDF paths
$ticket_pledge  = null;
$ticket_paths   = []; // array of relative paths
if ($is_ticket) {
    $ps = $pdo->prepare('SELECT * FROM campaign_pledges WHERE pledge_number = ?');
    $ps->execute([$order['order_number']]);
    $ticket_pledge = $ps->fetch() ?: null;
    if ($ticket_pledge) {
        $ticket_paths = order_ticket_paths($ticket_pledge['ticket_path'] ?? null);
    }
}

// For pledge (donation campaign) orders, load the pledge and its chosen reward
$pledge_row    = null;
$pledge_reward = null;
if ($order['type'] === 'pledge') {
    $ps = $pdo->prepare('SELECT * FROM campaign_pledges WHERE pledge_number = ?');
    $ps->execute([$order['order_number']]);
    $pledge_row = $ps->fetch() ?: null;
    if ($pledge_row && $pledge_row['reward_id']) {
        $rs = $pdo->prepare('SELECT * FROM campaign_rewards WHERE id = ?');
        $rs->execute([$pledge_row['reward_id']]);
        $pledge_reward = $rs->fetch() ?: null;
    }
}
$courier_labels = ['speedy'=>'Speedy','boxnow'=>'BoxNow'];
$type_labels    = ['office'=>'До офис','address'=>'До адрес','locker'=>'До автомат'];

// Load existing generated documents for this order
$doc_stmt = $pdo->prepare('SELECT * FROM documents WHERE order_id = ? ORDER BY generated_at ASC');
$doc_stmt->execute([$id]);
$existing_docs = $doc_stmt->fetchAll();
// The order's own documents; a partial refund's credit note is listed with its refund
$docs_by_type  = array_column(array_filter($existing_docs, fn($d) => (int)($d['refund_id'] ?? 0) === 0), null, 'type');

// Determine which document types are applicable
$has_physical   = $order['type'] === 'physical';
$has_donation   = order_has_donation($order['type'], $items);
$invoice_data   = json_decode($order['invoice_data'] ?? 'null', true);
$is_b2b         = !empty($invoice_data['needs_invoice']);

$success = '';
$errors  = [];
$recipient_form = null;   // „Редактирай получателя“: what the admin typed, kept when it has errors
$refund_form    = null;   // „Частично връщане“: what the admin typed, kept when it has errors

// Messages forwarded back via GET from generate-document.php
if (!empty($_GET['doc_success'])) {
    $success = $_GET['doc_success'];
}
if (!empty($_GET['doc_error'])) {
    $errors[] = $_GET['doc_error'];
}
// Stock a manual invoice took below zero (admin/manual-invoice.php) — shown once.
start_session();
$stock_warning = $_SESSION['stock_warning'][$id] ?? [];
unset($_SESSION['stock_warning'][$id]);

if (!empty($_GET['refund_ok'])) {
    $success = (string)($_SESSION['refund_result'][$id]['message'] ?? 'Сумата е върната.');
    foreach ($_SESSION['refund_result'][$id]['warnings'] ?? [] as $w) $errors[] = $w;
    unset($_SESSION['refund_result'][$id]);
}

if (!empty($_GET['email_sent'])) {
    $success = 'Имейлът е изпратен до ' . $order['customer_email'] . '. Виждате го в „Комуникация с клиента“.';
}

// "Имейл до клиента": for campaign orders (pledge, ticket) the buyer's language lives on the pledge.
$email_order_for = function (array $o) use ($pledge_row, $ticket_pledge): array {
    $p = $pledge_row ?? $ticket_pledge;
    if (!empty($p['lang'])) $o['lang'] = $p['lang'];
    return $o;
};
$email_draft = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) { http_response_code(400); exit('Invalid token'); }
    $action = $_POST['action'] ?? '';

    // ── Delete an unsigned donation certificate (to generate it again with a new number)
    if ($action === 'delete_cert') {
        $why = donation_cert_delete($pdo, (int) $id);
        $q   = $why === '' ? 'doc_success=' . urlencode('Сертификатът е изтрит. Можете да генерирате нов.') : 'doc_error=' . urlencode($why);
        header('Location: /admin/order-view.php?id=' . (int) $id . '&' . $q);
        exit;
    }

    // ── Correct the donor's name on the certificate (also a signed one) and issue it again
    if ($action === 'correct_cert_name') {
        $why = donation_cert_correct_name($pdo, (int) $id, (string) ($_POST['cert_name'] ?? ''), (string) (admin_user()['name'] ?? ''));
        $q   = $why === '' ? 'doc_success=' . urlencode('Името е поправено и сертификатът е генериран отново. Подпишете го, за да бъде изпратен на дарителя.') : 'doc_error=' . urlencode($why);
        header('Location: /admin/order-view.php?id=' . (int) $id . '&' . $q);
        exit;
    }

    // ── „Сертификатът не е нужен“ (takes the order off the dashboard list), and its undo
    if ($action === 'cert_not_needed' || $action === 'cert_needed') {
        $ok = $action === 'cert_not_needed'
            ? donation_cert_mark_not_needed($pdo, [(int) $id]) > 0
            : donation_cert_clear_not_needed($pdo, (int) $id);
        $q = $ok
            ? 'doc_success=' . urlencode($action === 'cert_not_needed'
                ? 'Отбелязано: това дарение не се нуждае от сертификат.'
                : 'Върнато: това дарение отново чака сертификат.')
            : 'doc_error=' . urlencode('Нищо не беше променено.');
        header('Location: /admin/order-view.php?id=' . (int) $id . '&' . $q);
        exit;
    }

    // Reward shipping label actions (pledge orders) — shared with pledge-view
    if ($pledge_row) {
        $psc = pledge_shipping_handle_post($pdo, $pledge_row);
        $errors = array_merge($errors, $psc['errors']);
        if ($psc['success']) $success = $psc['success'];
    }

    if ($action === 'update_status') {
        $new_status = $_POST['status'] ?? '';
        $tracking   = trim($_POST['tracking_number'] ?? '');
        $notes      = trim($_POST['notes']           ?? '');
        $valid_statuses = array_keys(ORDER_STATUS_LABELS);

        if (!in_array($new_status, $valid_statuses)) {
            $errors[] = 'Невалиден статус.';
        } elseif ($new_status === 'shipped' && !$tracking) {
            $errors[] = 'Въведете номер за проследяване преди да маркирате като изпратена.';
        } elseif (!($stock_change = order_stock_on_status_change($pdo, $order, $new_status))['ok']) {
            // Reopening a cancelled order whose items were put back, but they're no longer in stock.
            $errors[] = $stock_change['message'];
        } else {
            $pdo->prepare('UPDATE orders SET status=?, tracking_number=?, notes=?, updated_at=NOW() WHERE id=?')
                ->execute([$new_status, $tracking ?: null, $notes ?: null, $id]);

            // Sync reward_shipped on the pledge when a pledge order is marked shipped / un-shipped
            if ($order['type'] === 'pledge' && $pledge_row) {
                $shipped_flag = ($new_status === 'shipped') ? 1 : 0;
                $pdo->prepare('UPDATE campaign_pledges SET reward_shipped=? WHERE id=?')
                    ->execute([$shipped_flag, (int)$pledge_row['id']]);
            }

            // Cancel the Speedy / BoxNow shipment when the order is cancelled
            if ($new_status === 'cancelled' && $order['status'] !== 'cancelled'
                && ($shipment_error = order_cancel_shipment($pdo, $order)) !== null) {
                $errors[] = 'Поръчката е отменена, но: ' . $shipment_error;
            }

            // Give the card payment back when cancelling a paid order
            if ($new_status === 'cancelled' && $order['status'] !== 'cancelled'
                && $order['payment_status'] === 'paid' && !empty($order['dsk_order_id'])
                && ($refund_error = order_return_card_payment($pdo, $order)) !== null) {
                $success = 'Поръчката е отменена, но: ' . $refund_error;
            }

            // Send shipped email
            if ($new_status === 'shipped' && $order['status'] !== 'shipped') {
                $courier_label = $courier_labels[$order['courier']] ?? ucfirst($order['courier']);
                send_order_mail(
                    (int)$id,
                    $order['customer_email'],
                    render_email_subject('order-shipped-customer', $order['lang'] ?? 'bg', ['customer_name' => $order['customer_name'], 'order_number' => $order['order_number'], 'courier' => $courier_label]),
                    render_email('order-shipped-customer', [
                        'order'          => $order,
                        'tracking_number'=> $tracking,
                        'courier_label'  => $courier_label,
                    ]),
                    ['template_key' => 'order-shipped-customer']
                );
            }

            // Re-fetch updated order
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
            $stmt->execute([$id]);
            $order = $stmt->fetch();
            $success = $success ?: trim('Поръчката е обновена. ' . $stock_change['message']);
        }
    }

    // Correct the invoice recipient (фирмени данни). The invoice PDF reads it
    // from orders.invoice_data, so the fix shows on the next „Генерирай отново“,
    // which keeps the invoice number.
    if ($action === 'update_invoice_data') {
        $res = order_invoice_recipient_update(is_array($invoice_data) ? $invoice_data : null, $_POST);
        if (isset($res['errors'])) {
            $errors = array_merge($errors, $res['errors']);
            $recipient_form = array_map(static fn($v) => is_string($v) ? $v : '', array_intersect_key($_POST,
                array_flip(['company_name', 'eik', 'vat_number', 'mol', 'company_address'])));
        } else {
            $pdo->prepare('UPDATE orders SET invoice_data = ?, updated_at = NOW() WHERE id = ?')
                ->execute([json_encode($res['data'], JSON_UNESCAPED_UNICODE), $id]);
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
            $stmt->execute([$id]);
            $order        = $stmt->fetch();
            $invoice_data = json_decode($order['invoice_data'] ?? 'null', true);
            $is_b2b       = !empty($invoice_data['needs_invoice']);
            $success = isset($docs_by_type['invoice'])
                ? 'Данните на получателя са запазени. Натиснете „Генерирай отново“ при фактурата, за да се обнови и PDF файлът (номерът остава същият).'
                : 'Данните на получателя са запазени.';
        }
    }

    if ($action === 'create_boxnow_label') {
        if ($order['courier'] !== 'boxnow' || empty($order['courier_office_code'])) {
            $errors[] = 'Невалидна поръчка за BoxNow.';
        } elseif (($label_block = order_label_block_reason($order)) !== null) {
            $errors[] = $label_block;
        } elseif (!empty($order['boxnow_parcel_id'])) {
            $errors[] = 'Товарителницата вече е създадена.';
        } else {
            try {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/BoxNowCourier.php';
                $boxnow = new BoxNowCourier();

                // Build description from items
                $desc = implode(', ', array_map(fn($i) => ($i['name_bg'] ?? '') . ' x' . ($i['quantity'] ?? 1), $items));

                $result = $boxnow->createShipment([
                    'weight'          => 1.0,
                    'description'     => $desc ?: 'Поръчка #' . $order['order_number'],
                    'order_number'    => $order['order_number'],
                    'receiver_name'   => $order['customer_name'],
                    'receiver_phone'  => $order['customer_phone'],
                    'receiver_email'  => $order['customer_email'],
                    'locker_id'       => $order['courier_office_code'],
                    'compartment_size' => (int)($_POST['compartment_size'] ?? 1),
                ]);

                $parcel_id = $result['parcel_id'];
                if (!$parcel_id) throw new RuntimeException('BoxNow не върна parcel ID.');

                $pdo->prepare('UPDATE orders SET boxnow_parcel_id=?, tracking_number=?, updated_at=NOW() WHERE id=?')
                    ->execute([$parcel_id, $parcel_id, $id]);

                $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
                $stmt->execute([$id]);
                $order = $stmt->fetch();
                $success = 'Товарителницата е създадена: ' . $parcel_id;
            } catch (Throwable $e) {
                $errors[] = 'Грешка при създаване: ' . $e->getMessage();
            }
        }
    }

    if ($action === 'cancel_boxnow_label') {
        $parcel_id = $order['boxnow_parcel_id'] ?? '';
        if (!$parcel_id) {
            $errors[] = 'Няма активна товарителница.';
        } else {
            try {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/BoxNowCourier.php';
                $boxnow = new BoxNowCourier();
                $boxnow->cancelShipment($parcel_id);
                $pdo->prepare('UPDATE orders SET boxnow_parcel_id=NULL, updated_at=NOW() WHERE id=?')
                    ->execute([$id]);
                $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
                $stmt->execute([$id]);
                $order = $stmt->fetch();
                $success = 'Товарителницата е анулирана.';
            } catch (Throwable $e) {
                $errors[] = 'Грешка при анулиране: ' . $e->getMessage();
            }
        }
    }

    if ($action === 'create_speedy_label') {
        if ($order['courier'] !== 'speedy' || $order['type'] !== 'physical') {
            $errors[] = 'Невалидна поръчка за Speedy.';
        } elseif (($label_block = order_label_block_reason($order)) !== null) {
            $errors[] = $label_block;
        } elseif (!empty($order['speedy_shipment_id'])) {
            $errors[] = 'Товарителницата вече е създадена.';
        } else {
            try {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/SpeedyCourier.php';
                $speedy = new SpeedyCourier();

                $weight     = max(0.1, (float)($_POST['weight']     ?? 1.0));
                $pack_count = max(1,   (int)  ($_POST['pack_count'] ?? 1));

                $desc = implode(', ', array_map(
                    fn($i) => ($i['name_bg'] ?? '') . ' x' . ($i['quantity'] ?? 1),
                    $items
                ));

                // delivery_type 'apt' (Speedy automat) maps to the office/pickup
                // path just like 'office' — see SpeedyCourier::shipmentInputFromOrder.
                $result = $speedy->createShipment(SpeedyCourier::shipmentInputFromOrder(
                    $order, $weight, $pack_count, $desc ?: 'Поръчка #' . $order['order_number']
                ));

                $shipment_id = $result['shipment_number'];
                if (!$shipment_id) throw new RuntimeException('Speedy не върна номер на пратката.');

                $pdo->prepare(
                    'UPDATE orders SET speedy_shipment_id=?, tracking_number=?, updated_at=NOW() WHERE id=?'
                )->execute([$shipment_id, $shipment_id, $id]);

                $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
                $stmt->execute([$id]);
                $order = $stmt->fetch();
                $success = 'Товарителницата е създадена: ' . $shipment_id;
            } catch (Throwable $e) {
                $errors[] = 'Грешка при създаване: ' . $e->getMessage();
            }
        }
    }

    if ($action === 'cancel_speedy_label') {
        $shipment_id = $order['speedy_shipment_id'] ?? '';
        if (!$shipment_id) {
            $errors[] = 'Няма активна товарителница.';
        } else {
            try {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/SpeedyCourier.php';
                (new SpeedyCourier())->cancelShipment($shipment_id);
                $pdo->prepare(
                    'UPDATE orders SET speedy_shipment_id=NULL, tracking_number=NULL, updated_at=NOW() WHERE id=?'
                )->execute([$id]);
                $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
                $stmt->execute([$id]);
                $order = $stmt->fetch();
                $success = 'Товарителницата е анулирана.';
            } catch (Throwable $e) {
                $errors[] = 'Грешка при анулиране: ' . $e->getMessage();
            }
        }
    }

    if ($action === 'resend_ticket') {
        if ($is_ticket && $ticket_pledge) {
            require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/events.php';
            $ticket_event = event_for_pledge($pdo, $ticket_pledge);
            $qty = max(1, (int) $ticket_pledge['ticket_qty']);
            // Make the PDFs again if any is missing (or the count is off).
            $all_exist = count($ticket_paths) === $qty
                // nosemgrep: tainted-filename — paths from DB rows written by the server; existence check only
                && count(array_filter($ticket_paths, fn($p) => file_exists($_SERVER['DOCUMENT_ROOT'] . $p))) === $qty;
            try {
                if (!$all_exist) {
                    $ticket_paths = event_generate_ticket_pdfs($pdo, $ticket_pledge, $ticket_event);
                    $ps = $pdo->prepare('SELECT * FROM campaign_pledges WHERE id = ?');
                    $ps->execute([(int) $ticket_pledge['id']]);
                    $ticket_pledge = $ps->fetch() ?: $ticket_pledge;
                }
                $ok = event_send_tickets($pdo, $ticket_pledge, $ticket_event, $ticket_paths, (int) $id);
            } catch (Throwable $e) {
                error_log('order-view resend_ticket: ' . $e->getMessage());
                $ok = false;
            }
            $success = $ok ? 'Билетът е изпратен отново.' : 'Грешка при изпращане.';
            // Re-fetch
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
            $stmt->execute([$id]);
            $order = $stmt->fetch();
            $items = json_decode($order['items'], true) ?? [];
            $ticket_item = $items[0] ?? [];
        } elseif ($is_ticket) {
            $errors[] = 'Няма запис за този билет, затова не може да бъде изпратен отново.';
        }
    }

    if ($action === 'delete') {
        // Give back items the order still holds before its row (and stock record) is gone.
        if (order_stock_on_delete($pdo, $order)) {
            flash_set('success', 'Поръчка ' . $order['order_number'] . ' е изтрита. Продуктите са върнати в наличност.');
        }
        $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        header('Location: /admin/orders.php?deleted=1');
        exit;
    }


    if ($action === 'resend_cert') {
        if ($has_donation) {
            $existing_cert = $docs_by_type['donation_cert'] ?? null;
            if (!$existing_cert) {
                $errors[] = 'Сертификатът не е генериран. Генерирайте го първо.';
            } elseif (trim((string) $order['customer_email']) === '') {
                $errors[] = 'Няма имейл на дарителя, затова сертификатът не може да се изпрати. Изтеглете го и го предайте сами.';
            } else {
                $cert_file = $_SERVER['DOCUMENT_ROOT'] . '/' . $existing_cert['file_path'];
                // nosemgrep: tainted-filename — paths from DB rows written by the server; existence check only
                if (!file_exists($cert_file)) {
                    $errors[] = 'Файлът на сертификата липсва. Генерирайте го отново.';
                } else {
                    // Load pledge so we have lang + all fields the template needs
                    $ps = $pdo->prepare('SELECT * FROM campaign_pledges WHERE pledge_number = ?');
                    $ps->execute([$order['order_number']]);
                    $pledge_row = $ps->fetch() ?: null;

                    $pledge_for_email = $pledge_row ?: [
                        'name'          => $order['customer_name'],
                        'email'         => $order['customer_email'],
                        'pledge_number' => $order['order_number'],
                        'amount_eur'    => order_donation_amount(json_decode($order['items'] ?? '[]', true) ?? [], (float)$order['total_eur']),
                        'created_at'    => $order['created_at'],
                        'delivery_address' => null,
                        'lang'          => 'bg',
                    ];
                    $_cert_lang = $pledge_for_email['lang'] ?? 'bg';

                    // Campaign wording only for real campaign pledges; general donations get the plain thanks.
                    $_is_pledge = $pledge_row !== null;
                    $_tpl_key   = donation_cert_email_key($_is_pledge);
                    $_subj_vars = ['name' => $pledge_for_email['name'], 'pledge_number' => $order['order_number']];
                    $_body_vars = $_is_pledge
                        ? ['pledge' => $pledge_for_email, 'lang' => $_cert_lang]
                        : [
                            'donor_name'       => $pledge_for_email['name'],
                            'amount_eur'       => $pledge_for_email['amount_eur'],
                            'donation_message' => $order['donation_message'] ?? '',
                            'reference'        => $order['order_number'],
                            'lang'             => $_cert_lang,
                        ];

                    $attachments = [[
                        'path' => $cert_file,
                        'name' => 'certificate-' . $order['order_number'] . '.pdf',
                    ]];
                    $ok = send_order_mail(
                        (int)$id,
                        $order['customer_email'],
                        render_email_subject($_tpl_key, $_cert_lang, $_subj_vars),
                        render_email($_tpl_key, $_body_vars),
                        ['template_key' => $_tpl_key, 'attachments' => $attachments]
                    );
                    if ($ok) {
                        $pdo->prepare('UPDATE documents SET emailed_at = NOW() WHERE id = ?')
                            ->execute([$existing_cert['id']]);
                    }
                    $success = $ok ? 'Сертификатът е изпратен отново.' : 'Грешка при изпращане.';
                }
            }
        }
    }

    if ($action === 'send_customer_email') {
        $_post_str = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        $_email_opts = order_email_post_opts($_POST);
        $sent = order_email_send($pdo, (int)$id, $email_order_for($order),
            $_post_str('email_subject'), $_post_str('email_body'), $_post_str('email_preset'), null, $_email_opts);
        if ($sent['ok']) {
            header('Location: /admin/order-view.php?id=' . (int)$id . '&email_sent=1#email-history');
            exit;
        }
        $errors[] = $sent['error'];
        // Keep what the admin wrote so a failed send loses nothing.
        $email_draft = ['preset' => $_post_str('email_preset'), 'subject' => $_post_str('email_subject'), 'body' => $_post_str('email_body')]
                     + ['docs' => $_email_opts['doc_ids'], 'new_email' => $_email_opts['new_email']];
    }

    // ── Частично връщане: give part of a paid order back without cancelling it
    if ($action === 'partial_refund') {
        $by     = admin_user();
        $result = order_partial_refund(
            $pdo, $order,
            (string)($_POST['refund_amount'] ?? ''),
            (string)($_POST['refund_reason'] ?? ''),
            (string)($_POST['refund_note'] ?? ''),
            trim((string)($by['name'] ?? $by['email'] ?? ''))
        );
        if ($result['ok']) {
            // Redirect so a page refresh can't send the refund twice
            $_SESSION['refund_result'][$id] = ['message' => $result['message'], 'warnings' => $result['warnings']];
            header('Location: /admin/order-view.php?id=' . (int)$id . '&refund_ok=1#refunds');
            exit;
        }
        $errors[] = $result['message'];
        $refund_form = [
            'amount' => (string)($_POST['refund_amount'] ?? ''),
            'reason' => (string)($_POST['refund_reason'] ?? ''),
            'note'   => (string)($_POST['refund_note'] ?? ''),
        ];
    }

    // ── Cancelled, but the money hasn't gone back ──────────────────────────────
    if ($action === 'return_payment') {
        if (!order_card_payment_owed($order)) {
            $errors[] = 'Тази поръчка няма плащане с карта за връщане.';
        } elseif (($refund_error = order_return_card_payment($pdo, $order)) !== null) {
            $errors[] = $refund_error;
        } else {
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
            $stmt->execute([$id]);
            $order = $stmt->fetch();
            $success = 'Сумата е при клиента — поръчката е отбелязана като „Върнато“ и клиентът получи имейл.';
        }
    }

    if ($action === 'update_payment') {
        $payment_status = $_POST['payment_status'] ?? '';
        if (in_array($payment_status, ['pending','paid','refunded'], true)) {
            $was_paid = ($order['payment_status'] ?? '') === 'paid';
            $pdo->prepare('UPDATE orders SET payment_status=?, updated_at=NOW() WHERE id=?')
                ->execute([$payment_status, $id]);
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
            $stmt->execute([$id]);
            $order = $stmt->fetch();
            $success = 'Статусът на плащане е обновен.';

            // Paid now (cash on delivery, bank transfer): the receipt is issued by
            // itself. Not emailed — the admin sends it from „Документи“ if wanted.
            if ($payment_status === 'paid' && !$was_paid) {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/auto_receipt.php';
                $receipt = order_auto_receipt($pdo, $order);
                if ($receipt['status'] === 'issued') {
                    $success .= ' Издадена е електронна бележка № ' . $receipt['doc']['formatted_number'] . '.';
                } elseif ($receipt['status'] === 'failed') {
                    $errors[] = 'Плащането е отбелязано, но електронната бележка не беше издадена: ' . $receipt['error']
                              . '. Издайте я с бутона в „Документи“.';
                }
            }
        }
    }
}

// Pre-load saved signature for the signing UI (only for the authorised user)
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/signer.php';   // also for a site that kept an older config.php
$can_sign       = admin_can_sign();
// Nobody can sign: say so where the certificate is (empty when there is a signer).
$signer_notice  = signer_missing_notice_html(signing_admin(), module_certificates_enabled(), admin_is_admin());
$signer_has_sig = false;
if ($can_sign) {
    $sig_check = $pdo->prepare('SELECT 1 FROM admin_signatures WHERE admin_user_id = ?');
    $sig_check->execute([(int) admin_user()['id']]);
    $signer_has_sig = (bool) $sig_check->fetchColumn();
}

$_age_stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(MINUTE, created_at, NOW()) FROM orders WHERE id = ?');
$_age_stmt->execute([$id]);
$_age_minutes = (int)$_age_stmt->fetchColumn();
$is_unpaid    = order_is_unpaid($order, $_age_minutes);
[$status_key, $status_label] = order_status_display($order, $_age_minutes);

$page_title_admin = 'Поръчка #' . $order['order_number'];
$active_nav       = 'orders';
$page_head_extra  = tinymce_script_tag();

require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-header.php';
?>

<div class="admin-page-header">
  <h1>Поръчка #<?= h($order['order_number']) ?></h1>
  <a href="/admin/orders.php" class="btn btn--outline">← Назад</a>
</div>

<?php if ($success): ?>
  <div class="admin-alert admin-alert--success" role="status" style="margin-bottom:1.5rem;"><?= h($success) ?></div>
<?php endif; ?>
<?php if ($stock_warning): ?>
  <div role="alert" style="margin-bottom:1.5rem;padding:.85rem 1rem;border:2px solid #b45309;border-radius:8px;background:#fffbeb;color:#78350f;">
    <strong><span aria-hidden="true">⚠</span> Внимание: наличността стана отрицателна.</strong>
    Фактурата е издадена, но в магазина няма достатъчно от: <?= h(implode(', ', $stock_warning)) ?>.
    Проверете наличността на продукта.
  </div>
<?php endif; ?>
<?php foreach ($errors as $e): ?>
  <div class="admin-alert admin-alert--error" role="alert" style="margin-bottom:1rem;"><?= h($e) ?></div>
<?php endforeach; ?>

<?php if ($is_unpaid): ?>
  <div style="background:#fdecea;border:1px solid #f5c2c0;color:#b42318;border-radius:8px;padding:1rem 1.25rem;margin-bottom:1.5rem;line-height:1.6;">
    <strong style="font-size:1.05rem;"><?= $status_key === 'awaiting_payment' ? 'Чака плащане' : 'Неплатена поръчка' ?></strong><br>
    Клиентът избра <strong><?= h(payment_method_label($order['payment_method'])) ?></strong>, но плащането не е получено.
    <?php if ($order['unpaid_cancelled_at']): ?>
      Поръчката е отменена автоматично на <?= h(substr($order['unpaid_cancelled_at'], 0, 16)) ?><?= $order['type'] === 'physical' ? ' и продуктите са върнати в наличност' : '' ?>. Не я изпращайте.
    <?php else: ?>
      Не изпращайте, докато плащането не пристигне. Ако остане неплатена до <strong><?= h(unpaid_cancel_deadline($order)) ?></strong>, ще бъде отменена автоматично<?= $order['type'] === 'physical' ? ' и продуктите ще се върнат в наличност' : '' ?>.
    <?php endif; ?>
  </div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 340px;gap:2rem;align-items:start;">

  <!-- Left: order details -->
  <div>

    <!-- Items -->
    <div class="admin-table-wrap" style="margin-bottom:1.5rem;">
      <table class="admin-table">
        <thead>
          <tr>
            <th>Продукт</th>
            <th style="text-align:center;">Бр.</th>
            <th style="text-align:right;">Сума</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($items as $item_idx => $item):
            $is_don = $order['type'] === 'donation' || ($item['type'] ?? '') === 'donation';
            $name   = $item['name_bg'] ?? $item['name'] ?? ($is_don ? 'Дарение' : '');
            $qty    = (int)($item['quantity'] ?? 1);
            $amount = (float)($item['subtotal_eur'] ?? $item['amount_eur']
                      ?? (($item['price_eur'] ?? 0) * $qty));
            if ($is_don && $amount == 0) $amount = (float)$order['total_eur'];
          ?>
          <tr>
            <td>
              <?php $pid_link = (int)($item['product_id'] ?? 0); ?>
              <?php if ($pid_link && !$is_don): ?>
                <a href="/admin/product-edit.php?id=<?= $pid_link ?>" style="color:inherit;text-decoration:none;font-weight:inherit;" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'"><?= h($name) ?></a>
              <?php else: ?>
                <?= h($name) ?>
              <?php endif; ?>
              <?php if (!empty($item['colour']) || !empty($item['size'])): ?>
                <div style="font-size:.8rem;color:var(--text-muted);margin-top:.2rem;">
                  <?php
                    $parts = [];
                    if (!empty($item['colour'])) $parts[] = 'Цвят: ' . h(ucfirst($item['colour']));
                    if (!empty($item['size']))   $parts[] = 'Размер: ' . h($item['size']);
                    echo implode(' · ', $parts);
                  ?>
                </div>
              <?php endif; ?>
              <?php if (!empty($item['variant_label'])): ?>
                <div style="font-size:.8rem;color:var(--text-muted);margin-top:.2rem;"><?= h($item['variant_label']) ?></div>
              <?php endif; ?>
              <?php if (!empty($item['preorder'])): ?>
                <div style="font-size:.78rem;font-weight:700;color:#92400e;background:#fef3c7;border-radius:3px;display:inline-block;padding:.1rem .45rem;margin-top:.3rem;">
                  ⏳ Предварителна поръчка<?php if (!empty($item['preorder_note'])): ?> — <?= h($item['preorder_note']) ?><?php endif; ?>
                </div>
              <?php endif; ?>
              <?php if (!empty($item['design_file']) && !empty($item['design_position'])): ?>
                <?php
                  $pos_v    = $item['design_position'];
                  $spec_str = null;
                  if (is_array($pos_v)) {
                      $dpath = $_SERVER['DOCUMENT_ROOT'] . '/' . ltrim($item['design_file'], '/');
                      $dim   = image_upright_size($dpath);
                      $ar    = ($dim && $dim[0] > 0) ? ($dim[1] / $dim[0]) : 1.0;
                      $ordered_size = $item['size'] ?? '';
                      $pvars_v   = $_print_variants[(int)($item['product_id'] ?? 0)] ?? [];
                      $sdims     = $pvars_v['size_dims'][$ordered_size] ?? null;
                      // cm placement maths extracted to includes/order_view.php (tested).
                      $spec_str  = order_print_spec($pos_v, $ar, $sdims, $ordered_size);
                  }
                ?>
                <div style="margin-top:.35rem;display:flex;gap:1rem;align-items:center;flex-wrap:wrap;">
                  <a href="/admin/download-print-composite.php?order_id=<?= $id ?>&item=<?= $item_idx ?>"
                     style="font-size:.8rem;color:var(--teal);text-decoration:none;">
                    ⬇ Свали дизайн
                  </a>
                  <a href="/admin/download-print-raw.php?order_id=<?= $id ?>&item=<?= $item_idx ?>"
                     style="font-size:.8rem;color:var(--teal);text-decoration:none;">
                    ⬇ Свали принт
                  </a>
                </div>
                <?php if ($spec_str): ?>
                  <div style="font-size:.78rem;color:var(--text-muted);margin-top:.2rem;font-family:monospace;">
                    📐 <?= h($spec_str) ?>
                  </div>
                <?php endif; ?>
              <?php endif; ?>
            </td>
            <td style="text-align:center;"><?= $is_don ? '—' : $qty ?></td>
            <td style="text-align:right;"><?= number_format($amount, 2) ?> €</td>
          </tr>
          <?php endforeach; ?>
          <?php
            // Collect indices of items that have a design (for the single email send)
            $_print_item_indices = [];
            foreach ($items as $_pi => $_pitem) {
                if (!empty($_pitem['design_file']) && !empty($_pitem['design_position'])) {
                    $_print_item_indices[] = $_pi;
                }
            }
          ?>
          <?php if ($_print_item_indices): ?>
          <tr>
            <td colspan="3" style="padding:.6rem 1rem;border-top:1px solid var(--border);background:var(--off-white);">
              <div style="display:flex;gap:.4rem;align-items:center;flex-wrap:wrap;">
                <span style="font-size:.78rem;color:var(--text-muted);margin-right:.25rem;">Изпрати файловете за печат:</span>
                <input type="email" id="printEmailAll"
                       placeholder="имейл"
                       style="font-size:.78rem;padding:.25rem .5rem;border:1px solid var(--border);border-radius:4px;width:200px;">
                <button type="button"
                        onclick="sendPrintFiles(<?= $id ?>, <?= json_encode($_print_item_indices) ?>, this)"
                        style="font-size:.78rem;padding:.25rem .6rem;border:1px solid var(--teal);border-radius:4px;background:none;color:var(--teal);cursor:pointer;">
                  Изпрати
                </button>
                <span id="printEmailMsg" style="font-size:.75rem;"></span>
              </div>
            </td>
          </tr>
          <?php endif; ?>
          <tr>
            <td colspan="2" style="text-align:right;color:var(--text-muted);">Доставка:</td>
            <td style="text-align:right;"><?= format_eur((float)$order['shipping_eur']) ?></td>
          </tr>
          <tr style="background:var(--off-white);">
            <td colspan="2" style="text-align:right;font-weight:700;">Общо:</td>
            <td style="text-align:right;font-weight:700;color:var(--teal);"><?= format_eur((float)$order['total_eur']) ?></td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Customer + delivery -->
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1.5rem;">
      <div style="background:var(--white);border:1px solid var(--border);border-radius:var(--radius-lg);padding:1.25rem;">
        <strong style="display:block;margin-bottom:.75rem;font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--text-muted);">Клиент</strong>
        <?= h($order['customer_name']) ?><br>
        <a href="mailto:<?= h($order['customer_email']) ?>"><?= h($order['customer_email']) ?></a><br>
        <?php if ($order['customer_phone']): ?>
          <a href="tel:<?= h($order['customer_phone']) ?>"><?= h($order['customer_phone']) ?></a>
        <?php endif; ?>
      </div>
      <div style="background:var(--white);border:1px solid var(--border);border-radius:var(--radius-lg);padding:1.25rem;">
        <strong style="display:block;margin-bottom:.75rem;font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--text-muted);">Доставка</strong>
        <?php if ($order['type'] === 'physical'): ?>
          <?= h($courier_labels[$order['courier']] ?? '') ?> — <?= h($type_labels[$order['delivery_type']] ?? '') ?><br>
          <?php if ($order['delivery_type'] === 'address'): ?>
            <?= h($order['delivery_address'] . ', ' . $order['delivery_city']) ?>
          <?php else: ?>
            <?= h($order['courier_office_name'] ?? '') ?>
          <?php endif; ?>
          <?php if ($order['tracking_number']): ?>
            <br><strong>Tracking:</strong> <?= h($order['tracking_number']) ?>
          <?php endif; ?>
        <?php elseif ($is_ticket): ?>
          Дигитален билет (по имейл)
        <?php else: ?>
          Без доставка
        <?php endif; ?>
      </div>
    </div>

    <!-- Payment -->
    <?php
      $order_refunds = order_refunds_list($pdo, (int)$id);
      $refunded_eur  = order_refunded_eur($pdo, (int)$id);
      $refundable    = order_refundable_eur($order, $refunded_eur);
    ?>
    <?php if (!$is_ticket): ?>
    <div style="background:var(--white);border:1px solid var(--border);border-radius:var(--radius-lg);padding:1.25rem;margin-bottom:1.5rem;">
      <strong style="display:block;margin-bottom:.75rem;font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--text-muted);">Плащане</strong>
      <div style="display:grid;grid-template-columns:auto 1fr;gap:.35rem 1rem;font-size:.9rem;">
        <span style="color:var(--text-muted);">Начин:</span>
        <strong><?= h(payment_method_label($order['payment_method'])) ?></strong>

        <span style="color:var(--text-muted);">Статус:</span>
        <span>
          <?php if ($order['payment_status'] === 'paid'): ?>
            <span style="color:#1a7f37;font-weight:600;">Платено</span>
          <?php elseif ($order['payment_status'] === 'refunded'): ?>
            Върнато
          <?php elseif ($is_unpaid): ?>
            <span style="color:#b42318;font-weight:600;">Неплатена</span>
          <?php else: ?>
            Чака плащане
          <?php endif; ?>
        </span>

        <?php if ($refunded_eur > 0): ?>
        <span style="color:var(--text-muted);">Върнати:</span>
        <span><?= h(format_eur($refunded_eur)) ?> <small style="color:var(--text-muted);">(<a href="#refunds">виж връщанията</a>)</small></span>
        <?php endif; ?>

        <?php if (in_array($order['payment_method'], ['card', 'iris'], true)): ?>
        <span style="color:var(--text-muted);">Стигна до банката:</span>
        <span>
          <?php $_bank_ref = $order['payment_method'] === 'iris' ? $order['iris_payment_hash'] : $order['dsk_order_id']; ?>
          <?php if ($_bank_ref): ?>
            Да <small style="color:var(--text-muted);">(номер при банката: <?= h($_bank_ref) ?>)</small>
          <?php else: ?>
            Не — сайтът не успя да отвори страницата на банката
          <?php endif; ?>
        </span>
        <?php endif; ?>

        <?php if ($order['payment_failed_email_at']): ?>
        <span style="color:var(--text-muted);">Имейл до клиента:</span>
        <span>Изпратен на <?= h(substr($order['payment_failed_email_at'], 0, 16)) ?>, че плащането не е минало</span>
        <?php endif; ?>
      </div>

      <?php if (order_card_payment_owed($order)): ?>
      <div style="margin-top:1rem;padding:.85rem 1rem;border:1px solid #f0c36d;background:#fff8e6;border-radius:8px;font-size:.88rem;line-height:1.5;">
        <p style="margin:0 0 .65rem;">⚠ Поръчката е отменена, но плащането все още е отбелязано като платено. Бутонът проверява в DSK: ако сумата вече е при клиента, само отбелязва поръчката като „Върнато“; ако не е — връща я.</p>
        <form method="POST" style="margin:0;"
              data-confirm="Да се провери в DSK и, ако е нужно, да се върнат <?= h(number_format(max(0, (float)$order['total_eur'] - $refunded_eur), 2, ',', '.')) ?> EUR на картата на клиента? Клиентът ще получи имейл за отмяната."
              data-confirm-ok="Върни сумата">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="return_payment">
          <button type="submit" class="btn btn--primary" style="min-height:44px;">Върни сумата на клиента</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($order_refunds || $refundable > 0): ?>
      <div id="refunds" style="margin-top:1.25rem;padding-top:1rem;border-top:1px solid var(--border);">
        <h3 style="margin:0 0 .5rem;font-size:.95rem;">Частично връщане</h3>

        <?php if ($order_refunds): ?>
        <table style="width:100%;font-size:.85rem;border-collapse:collapse;margin-bottom:1rem;">
          <caption style="text-align:left;font-size:.8rem;color:var(--text-muted);padding-bottom:.35rem;">Върнати суми по тази поръчка</caption>
          <thead>
            <tr style="text-align:left;color:var(--text-muted);">
              <th scope="col" style="padding:.3rem .4rem;font-weight:600;">Дата</th>
              <th scope="col" style="padding:.3rem .4rem;font-weight:600;text-align:right;">Сума</th>
              <th scope="col" style="padding:.3rem .4rem;font-weight:600;">Причина</th>
              <th scope="col" style="padding:.3rem .4rem;font-weight:600;">Кредитно известие</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($order_refunds as $rf): ?>
            <tr style="border-top:1px solid var(--border);">
              <td style="padding:.4rem;"><?= h(substr((string)$rf['created_at'], 0, 16)) ?></td>
              <td style="padding:.4rem;text-align:right;white-space:nowrap;"><?= h(format_eur((float)$rf['amount_eur'])) ?></td>
              <td style="padding:.4rem;">
                <?= h(ORDER_REFUND_REASONS[$rf['reason']][0] ?? $rf['reason']) ?><?= $rf['note'] ? ' — ' . h($rf['note']) : '' ?>
                <br><small style="color:var(--text-muted);"><?= $rf['method'] === 'card' ? 'по картата чрез DSK' : 'отбелязано ръчно' ?><?= $rf['created_by'] ? ' · ' . h($rf['created_by']) : '' ?></small>
              </td>
              <td style="padding:.4rem;">
                <?php if ($rf['doc_id']): ?>
                  <a href="/admin/download-document.php?id=<?= (int)$rf['doc_id'] ?>" target="_blank" rel="noopener">№<?= h($rf['doc_number']) ?> <span aria-hidden="true">↗</span><span class="sr-only"> (отваря се в нов прозорец)</span></a>
                <?php elseif (isset($docs_by_type['invoice'])): ?>
                  <form method="POST" action="/admin/generate-document.php" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="order_id" value="<?= (int)$id ?>">
                    <input type="hidden" name="doc_type" value="credit_note">
                    <input type="hidden" name="refund_id" value="<?= (int)$rf['id'] ?>">
                    <button type="submit" class="btn btn--outline" style="font-size:.8rem;min-height:44px;">Издай кредитно известие</button>
                  </form>
                <?php else: ?>
                  <span style="color:var(--text-muted);">Няма фактура</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>

        <?php if ($refundable > 0): ?>
          <?php
            $rf_card   = order_refund_by_card($order);
            $rf_values = $refund_form ?? ['amount' => '', 'reason' => '', 'note' => ''];
          ?>
          <p style="margin:0 0 .75rem;font-size:.85rem;line-height:1.5;color:var(--text-muted);">
            <?php if ($rf_card): ?>
              Връща част от сумата по картата на клиента чрез DSK, без да отменя поръчката. Може да върнете до <strong style="color:var(--text);"><?= h(format_eur($refundable)) ?></strong>.
            <?php else: ?>
              Клиентът не е платил с карта, затова сайтът не може да върне парите сам. Първо преведете сумата от банката, после я отбележете тук. Може да отбележите до <strong style="color:var(--text);"><?= h(format_eur($refundable)) ?></strong>.
            <?php endif; ?>
            Ако поръчката има фактура, се издава кредитно известие за сумата. Клиентът получава имейл.
          </p>
          <form method="POST" id="partialRefundForm" style="display:grid;gap:1rem;max-width:40rem;"
                data-confirm="" data-confirm-ok="<?= $rf_card ? 'Върни сумата' : 'Отбележи' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="partial_refund">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(12rem,1fr));gap:1rem;align-items:start;">
              <div>
                <label for="refundAmount" style="display:block;font-size:.85rem;font-weight:600;color:var(--text);text-transform:none;letter-spacing:normal;line-height:1.4;margin:0 0 .35rem;">Сума (€)</label>
                <input type="text" id="refundAmount" name="refund_amount" inputmode="decimal" autocomplete="off" required
                       value="<?= h($rf_values['amount']) ?>" aria-describedby="refundAmountHint"
                       style="width:100%;box-sizing:border-box;padding:.5rem .65rem;border:1px solid #767676;border-radius:6px;font-size:.95rem;font-family:inherit;min-height:44px;margin:0;">
                <small id="refundAmountHint" style="display:block;font-size:.8rem;line-height:1.4;color:var(--text-muted);margin-top:.3rem;">До <?= h(format_eur($refundable)) ?></small>
              </div>
              <div>
                <label for="refundReason" style="display:block;font-size:.85rem;font-weight:600;color:var(--text);text-transform:none;letter-spacing:normal;line-height:1.4;margin:0 0 .35rem;">Причина</label>
                <select id="refundReason" name="refund_reason" required
                        style="width:100%;box-sizing:border-box;padding:.5rem .65rem;border:1px solid #767676;border-radius:6px;font-size:.95rem;font-family:inherit;min-height:44px;margin:0;">
                  <?php foreach (ORDER_REFUND_REASONS as $rk => $rl): ?>
                    <option value="<?= h($rk) ?>" <?= $rf_values['reason'] === $rk ? 'selected' : '' ?>><?= h($rl[0]) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div>
              <label for="refundNote" style="display:block;font-size:.85rem;font-weight:600;color:var(--text);text-transform:none;letter-spacing:normal;line-height:1.4;margin:0 0 .35rem;">Пояснение <span style="font-weight:400;color:var(--text-muted);">(по избор)</span></label>
              <input type="text" id="refundNote" name="refund_note" maxlength="255" value="<?= h($rf_values['note']) ?>" aria-describedby="refundNoteHint"
                     style="width:100%;box-sizing:border-box;padding:.5rem .65rem;border:1px solid #767676;border-radius:6px;font-size:.95rem;font-family:inherit;min-height:44px;margin:0;">
              <small id="refundNoteHint" style="display:block;font-size:.8rem;line-height:1.4;color:var(--text-muted);margin-top:.3rem;">Например „надплатена доставка“. Появява се в кредитното известие.</small>
            </div>
            <div>
              <button type="submit" class="btn btn--primary" style="min-height:44px;"><?= $rf_card ? 'Върни сумата' : 'Отбележи като върната' ?></button>
            </div>
          </form>
          <script>
          (function () {
            var form = document.getElementById('partialRefundForm');
            var amount = document.getElementById('refundAmount');
            var card = <?= $rf_card ? 'true' : 'false' ?>;
            function sync() {
              var v = (amount.value || '').trim().replace(',', '.');
              form.setAttribute('data-confirm', card
                ? 'Да се върнат ' + v + ' € по картата на клиента? Това не може да бъде отменено.'
                : 'Да се отбележат ' + v + ' € като върнати на клиента? Направете го само след като сте превели сумата.');
            }
            amount.addEventListener('input', sync);
            sync();
          })();
          </script>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($is_b2b && $invoice_data): ?>
    <div style="background:var(--teal-light);border:1px solid var(--teal);border-radius:var(--radius-lg);padding:1rem 1.25rem;margin-bottom:1.5rem;">
      <strong style="font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--teal);">Фирмени данни за фактура</strong>
      <div style="margin-top:.6rem;font-size:.875rem;line-height:1.7;">
        <strong><?= h($invoice_data['company_name'] ?? '') ?></strong><br>
        <?php if (!empty($invoice_data['mol'])): ?>МОЛ: <?= h($invoice_data['mol']) ?><br><?php endif; ?>
        <?php if (!empty($invoice_data['eik'])): ?>ЕИК: <?= h($invoice_data['eik']) ?><?php endif; ?>
        <?php if (!empty($invoice_data['vat_number'])): ?> &nbsp;·&nbsp; ДДС №: <?= h($invoice_data['vat_number']) ?><?php endif; ?>
        <?php if (!empty($invoice_data['company_address'])): ?><br><?= h($invoice_data['company_address']) ?><?php endif; ?>
      </div>

      <?php $rcp = $recipient_form ?? (is_array($invoice_data) ? array_map(static fn($v) => is_scalar($v) ? (string) $v : '', $invoice_data) : []); ?>
      <details style="margin-top:.75rem;"<?= $recipient_form !== null ? ' open' : '' ?>>
        <summary style="cursor:pointer;font-size:.875rem;color:var(--teal);font-weight:600;min-height:44px;display:flex;align-items:center;">✎ Редактирай получателя</summary>
        <form method="POST" style="margin-top:.5rem;display:grid;gap:.6rem;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_invoice_data">
          <p style="margin:0;font-size:.82rem;">Поправете грешка в данните на фирмата, на която е издадена фактурата. Полетата със * са задължителни.</p>
          <div>
            <label for="rcp-company_name" style="display:block;font-size:.85rem;font-weight:600;margin-bottom:.2rem;">Име на фирма <span aria-hidden="true">*</span></label>
            <input type="text" id="rcp-company_name" name="company_name" required aria-required="true" value="<?= h($rcp['company_name'] ?? '') ?>" style="width:100%;min-height:44px;padding:.4rem .55rem;border:1px solid #767676;border-radius:var(--radius);font-size:.9rem;box-sizing:border-box;">
          </div>
          <div style="display:flex;gap:.6rem;flex-wrap:wrap;">
            <div style="flex:1;min-width:140px;">
            <label for="rcp-eik" style="display:block;font-size:.85rem;font-weight:600;margin-bottom:.2rem;">ЕИК / БУЛСТАТ <span aria-hidden="true">*</span></label>
            <input type="text" id="rcp-eik" name="eik" required aria-required="true" value="<?= h($rcp['eik'] ?? '') ?>" style="width:100%;min-height:44px;padding:.4rem .55rem;border:1px solid #767676;border-radius:var(--radius);font-size:.9rem;box-sizing:border-box;">
          </div>
            <div style="flex:1;min-width:140px;">
            <label for="rcp-vat_number" style="display:block;font-size:.85rem;font-weight:600;margin-bottom:.2rem;">ДДС № (ако има)</label>
            <input type="text" id="rcp-vat_number" name="vat_number" value="<?= h($rcp['vat_number'] ?? '') ?>" style="width:100%;min-height:44px;padding:.4rem .55rem;border:1px solid #767676;border-radius:var(--radius);font-size:.9rem;box-sizing:border-box;">
          </div>
          </div>
          <div>
            <label for="rcp-mol" style="display:block;font-size:.85rem;font-weight:600;margin-bottom:.2rem;">МОЛ</label>
            <input type="text" id="rcp-mol" name="mol" value="<?= h($rcp['mol'] ?? '') ?>" style="width:100%;min-height:44px;padding:.4rem .55rem;border:1px solid #767676;border-radius:var(--radius);font-size:.9rem;box-sizing:border-box;">
          </div>
          <div>
            <label for="rcp-company_address" style="display:block;font-size:.85rem;font-weight:600;margin-bottom:.2rem;">Адрес</label>
            <input type="text" id="rcp-company_address" name="company_address" value="<?= h($rcp['company_address'] ?? '') ?>" style="width:100%;min-height:44px;padding:.4rem .55rem;border:1px solid #767676;border-radius:var(--radius);font-size:.9rem;box-sizing:border-box;">
          </div>
          <div>
            <button type="submit" class="btn btn--primary" style="min-height:44px;">Запази данните</button>
          </div>
          <?php if (isset($docs_by_type['invoice'])): ?>
          <p style="margin:0;font-size:.82rem;">След запис натиснете „Генерирай отново“ при фактурата — PDF файлът ще се обнови под същия номер.</p>
          <?php endif; ?>
        </form>
      </details>
    </div>
    <?php endif; ?>

    <?php
      // What this customer agreed to, and which version of the text. Orders
      // placed before consents were recorded simply have nothing to show.
      $consents = json_decode($order['consents'] ?? 'null', true);
    ?>
    <?php if (is_array($consents) && !empty($consents['accepted_at'])): ?>
    <div style="background:var(--warm-grey);border-radius:var(--radius-lg);padding:1rem 1.25rem;margin-bottom:1.5rem;">
      <strong style="font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--text-muted);">Съгласия</strong>
      <div style="margin-top:.6rem;font-size:.875rem;line-height:1.7;">
        <?php // A donation records only the newsletter choice — no terms were shown to accept. ?>
        <?php if (!empty($consents['terms_version']) || !empty($consents['documents'])): ?>
        ✅ Приел Условията и Политиката за поверителност
        <?php if (!empty($consents['terms_version'])): ?>
          &nbsp;·&nbsp; версия <?= h($consents['terms_version']) ?>
        <?php endif; ?>
        <br>
        <?php endif; ?>
        <span style="color:var(--text-muted);">
          <?= h(date('d.m.Y H:i', strtotime($consents['accepted_at']))) ?>
        </span><br>
        <?= !empty($consents['newsletter']) ? '✅ Съгласен за бюлетин' : '— Без съгласие за бюлетин' ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($order['donation_message']): ?>
    <div style="background:var(--warm-grey);border-radius:var(--radius-lg);padding:1rem 1.25rem;margin-bottom:1.5rem;">
      <strong style="font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--text-muted);">Послание / посвещение</strong>
      <p style="margin:.5rem 0 0;"><?= h($order['donation_message']) ?></p>
    </div>
    <?php endif; ?>

    <?php if ($order['type'] === 'pledge'): ?>
    <div style="background:var(--white);border:1px solid var(--border);border-radius:var(--radius-lg);padding:1.25rem;margin-bottom:1.5rem;">
      <strong style="display:block;margin-bottom:.75rem;font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--text-muted);">Награда от кампанията</strong>
      <?php if ($pledge_reward): ?>
        <div style="font-weight:600;margin-bottom:.25rem;"><?= h($pledge_reward['title']) ?></div>
        <?php if (!empty($pledge_reward['icebreaker_qty'])): ?>
          <div style="font-size:.85rem;margin-bottom:.25rem;">
            <span style="font-weight:600;">Бройки в наградата:</span> <?= (int)$pledge_reward['icebreaker_qty'] ?> бр.
          </div>
        <?php endif; ?>
        <?php if (!empty($pledge_row['delivery_courier'])): ?>
          <?php
            $del_addr_raw = $pledge_row['delivery_address'] ? json_decode($pledge_row['delivery_address'], true) : [];
            $courier_lbl  = ['speedy' => 'Speedy', 'boxnow' => 'BoxNow'][$pledge_row['delivery_courier']] ?? ucfirst($pledge_row['delivery_courier']);
            $del_type_lbl = ['office' => 'До офис', 'address' => 'До адрес', 'locker' => 'До автомат'][$pledge_row['delivery_type'] ?? ''] ?? '';
          ?>
          <div style="font-size:.85rem;color:var(--text-muted);margin-top:.4rem;">
            <?= h($courier_lbl) ?> — <?= h($del_type_lbl) ?>
            <?php if ($pledge_row['delivery_type'] === 'address' && !empty($del_addr_raw)): ?>
              <br><?= h(implode(', ', array_filter([
                $del_addr_raw['address'] ?? '', $del_addr_raw['city'] ?? '',
                $del_addr_raw['postcode'] ?? '',
              ]))) ?>
              <?php if (!empty($del_addr_raw['phone'])): ?> · <?= h($del_addr_raw['phone']) ?><?php endif; ?>
            <?php elseif (!empty($pledge_row['office_name'])): ?>
              <br><?= h(implode(', ', array_filter([$pledge_row['office_name'], $pledge_row['office_city'] ?? '']))) ?>
            <?php endif; ?>
          </div>
          <div style="font-size:.8rem;margin-top:.5rem;">
            <span style="font-weight:600;">Изпратена:</span>
            <?= $order['status'] === 'shipped' ? '<span style="color:#2d6a35;">Да ✓</span>' : '<span style="color:#b5870a;">Не</span>' ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <span style="color:var(--text-muted);">Без избрана награда (само дарение)</span>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>

  <!-- Right: actions -->
  <div>

    <!-- Status update -->
    <div class="admin-card" style="padding:1.5rem;margin-bottom:1.5rem;border:1px solid var(--border);border-radius:var(--radius-lg);">
      <h3 style="margin-top:0;font-size:1rem;">Обнови статус</h3>
      <form method="POST"
            data-cancel-warn="<?= ($order['payment_status'] === 'paid') ? h('Поръчката ще бъде отменена и сумата от ' . number_format((float)$order['total_eur'], 2, ',', '.') . ' EUR ще бъде върната автоматично на картата на клиента. Продължи?') : '' ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update_status">
        <div class="form-group" style="margin-bottom:.75rem;">
          <label for="orderStatus" style="font-size:.875rem;font-weight:600;display:block;margin-bottom:.35rem;">Статус</label>
          <select name="status" id="orderStatus" onchange="toggleTracking(this.value)"
                  style="width:100%;padding:.5rem .75rem;border:1px solid #d1d5db;border-radius:6px;font-size:.9rem;font-family:inherit;">
            <?php
            // An open order the shopper hasn't paid yet reads "Чака плащане", not "Нова".
            $statuses = ['new' => $status_key === 'awaiting_payment' ? $status_label : ORDER_STATUS_LABELS['new']] + ORDER_STATUS_LABELS;
            foreach ($statuses as $v => $l): ?>
              <option value="<?= $v ?>" <?= $order['status'] === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div id="trackingField" style="margin-bottom:.75rem;<?= $order['status'] !== 'shipped' ? 'display:none;' : '' ?>">
          <label style="font-size:.875rem;font-weight:600;display:block;margin-bottom:.35rem;">Номер за проследяване *</label>
          <input type="text" name="tracking_number" value="<?= h($order['tracking_number'] ?? '') ?>"
                 style="width:100%;box-sizing:border-box;padding:.5rem .75rem;border:1px solid #d1d5db;border-radius:6px;font-size:.9rem;font-family:inherit;">
        </div>
        <div class="form-group" style="margin-bottom:.75rem;">
          <label style="font-size:.875rem;font-weight:600;display:block;margin-bottom:.35rem;">Бележки (вътрешни)</label>
          <textarea name="notes" rows="3"
                    style="width:100%;box-sizing:border-box;padding:.5rem .75rem;border:1px solid #d1d5db;border-radius:6px;font-size:.875rem;font-family:inherit;resize:vertical;"><?= h($order['notes'] ?? '') ?></textarea>
        </div>
        <button type="submit" class="btn btn--primary" style="width:100%;justify-content:center;">Запази</button>
      </form>
    </div>

    <?php
    $oec_order = $email_order_for($order);
    $oec_draft = $email_draft;
    $oec_order_id = (int)$id;
    require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/order-email-composer.php';
    $oeh_order_id = (int)$id;
    require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/order-email-history.php';
    ?>

    <?php if ($order['type'] === 'pledge' && $pledge_row && !empty($pledge_row['delivery_courier'])): ?>
    <!-- Reward shipping label -->
    <?php
    $psc_pledge = $pledge_row;
    require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/pledge-shipping-card.php';
    ?>
    <?php endif; ?>

    <?php if ($is_ticket): ?>
    <!-- Ticket card -->
    <div class="admin-card" style="padding:1.5rem;margin-bottom:1.5rem;border:1px solid var(--teal);border-radius:var(--radius-lg);background:var(--teal-light);">
      <h3 style="margin-top:0;font-size:1rem;color:var(--teal);">Билет</h3>
      <?php if ($ticket_item['ticket_code'] ?? ''): ?>
      <div style="font-size:.8rem;color:var(--text-muted);margin-bottom:.4rem;">Код за вход</div>
      <div style="font-family:monospace;font-size:1rem;font-weight:700;color:var(--teal);letter-spacing:.08em;margin-bottom:1rem;">
        <?= h($ticket_item['ticket_code']) ?>
      </div>
      <?php endif; ?>
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="resend_ticket">
        <button type="submit" class="btn btn--primary" style="width:100%;justify-content:center;">
          Изпрати билет отново
        </button>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($order['type'] === 'donation'): ?>
    <!-- Payment status for donations -->
    <div class="admin-card" style="padding:1.5rem;border:1px solid var(--border);border-radius:var(--radius-lg);">
      <h3 style="margin-top:0;font-size:1rem;">Плащане</h3>
      <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaign_bank_donations.php';
      if (order_is_manual_donation($order)): $_bd_note = (string) (json_decode((string) $order['invoice_data'], true)['note'] ?? ''); ?>
      <p style="margin:0 0 .75rem;font-size:.88rem;padding:.6rem .75rem;background:#f1f5f9;border-radius:6px;">
        🏦 Банков превод, въведен ръчно в кампанията. Дарителят не получава имейли от сайта за него.
        <?php if ($_bd_note !== ''): ?><br><strong>Бележка:</strong> <?= h($_bd_note) ?><?php endif; ?></p>
      <?php endif; ?>
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update_payment">
        <select name="payment_status"
                style="width:100%;padding:.5rem .75rem;border:1px solid #d1d5db;border-radius:6px;font-size:.9rem;font-family:inherit;margin-bottom:.75rem;">
          <option value="pending"  <?= $order['payment_status'] === 'pending'  ? 'selected' : '' ?>>Чакащо</option>
          <option value="paid"     <?= $order['payment_status'] === 'paid'     ? 'selected' : '' ?>>Платено</option>
          <option value="refunded" <?= $order['payment_status'] === 'refunded' ? 'selected' : '' ?>>Върнато</option>
        </select>
        <button type="submit" class="btn btn--primary" style="width:100%;justify-content:center;">Запази плащане</button>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($order['courier'] === 'boxnow' && $order['type'] === 'physical'): ?>
    <!-- BoxNow label -->
    <div class="admin-card" style="padding:1.5rem;margin-bottom:1.5rem;border:1px solid var(--border);border-radius:var(--radius-lg);">
      <h3 style="margin-top:0;font-size:1rem;">BoxNow товарителница</h3>
      <?php if (!empty($order['boxnow_parcel_id'])): ?>
        <p style="font-size:.85rem;margin:.5rem 0;">
          <strong>Parcel ID:</strong><br>
          <code style="font-size:.8rem;"><?= h($order['boxnow_parcel_id']) ?></code>
        </p>
        <a href="/admin/boxnow-label.php?order_id=<?= $id ?>" target="_blank"
           class="btn btn--primary" style="width:100%;justify-content:center;margin-bottom:.5rem;display:flex;">
          📄 Печат на етикет (PDF)
        </a>
        <form method="POST" data-confirm="Анулиране на товарителницата. Сигурни ли сте?" data-confirm-ok="Анулирай"">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="cancel_boxnow_label">
          <button type="submit" class="btn btn--outline" style="width:100%;justify-content:center;color:#c0392b;border-color:#c0392b;">
            ✕ Анулирай пратката
          </button>
        </form>
      <?php else: ?>
        <p style="font-size:.85rem;color:var(--text-muted);margin:.25rem 0 1rem;">
          Автомат: <?= h($order['courier_office_name'] ?: $order['courier_office_code']) ?>
        </p>
        <?php if ($label_block = order_label_block_reason($order)): ?>
          <p id="boxnow-label-blocked" role="note" style="font-size:.85rem;margin:0 0 .75rem;padding:.6rem .75rem;border:1px solid #b45309;border-left-width:4px;border-radius:6px;background:#fffbeb;color:#78350f;">
            ⚠ <?= h($label_block) ?>
          </p>
        <?php endif; ?>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create_boxnow_label">
          <label style="font-size:.8rem;font-weight:600;display:block;margin-bottom:.4rem;">Размер на отделението</label>
          <select name="compartment_size" style="width:100%;padding:.45rem .65rem;border:1px solid #d1d5db;border-radius:6px;font-size:.875rem;font-family:inherit;margin-bottom:.65rem;">
            <option value="1">Малко (до 8 см височина)</option>
            <option value="2">Средно (до 17 см)</option>
            <option value="3">Голямо (до 36 см)</option>
          </select>
          <button type="submit" class="btn btn--primary" style="width:100%;justify-content:center;<?= $label_block ? 'opacity:.5;cursor:not-allowed;' : '' ?>"
                  <?= $label_block ? 'disabled aria-describedby="boxnow-label-blocked"' : '' ?>>
            📦 Създай товарителница
          </button>
        </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($order['courier'] === 'speedy' && $order['type'] === 'physical'): ?>
    <!-- Speedy label -->
    <div class="admin-card" style="padding:1.5rem;margin-bottom:1.5rem;border:1px solid var(--border);border-radius:var(--radius-lg);">
      <h3 style="margin-top:0;font-size:1rem;">Speedy товарителница</h3>
      <?php if (!empty($order['speedy_shipment_id'])): ?>
        <p style="font-size:.85rem;margin:.5rem 0;">
          <strong>Номер:</strong><br>
          <code style="font-size:.8rem;"><?= h($order['speedy_shipment_id']) ?></code>
        </p>
        <a href="/admin/speedy-label.php?order_id=<?= $id ?>" target="_blank"
           class="btn btn--primary" style="width:100%;justify-content:center;margin-bottom:.5rem;display:flex;">
          📄 Печат на етикет (PDF)
        </a>
        <form method="POST" data-confirm="Анулиране на товарителницата. Сигурни ли сте?" data-confirm-ok="Анулирай">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="cancel_speedy_label">
          <button type="submit" class="btn btn--outline" style="width:100%;justify-content:center;color:#c0392b;border-color:#c0392b;">
            ✕ Анулирай пратката
          </button>
        </form>
      <?php else: ?>
        <p style="font-size:.85rem;color:var(--text-muted);margin:.25rem 0 1rem;">
          <?= $order['delivery_type'] === 'office'
              ? 'Офис: ' . h($order['courier_office_name'] ?: $order['courier_office_code'])
              : 'Адрес: ' . h($order['delivery_address'] . ', ' . $order['delivery_city']) ?>
        </p>
        <?php if ($label_block = order_label_block_reason($order)): ?>
          <p id="speedy-label-blocked" role="note" style="font-size:.85rem;margin:0 0 .75rem;padding:.6rem .75rem;border:1px solid #b45309;border-left-width:4px;border-radius:6px;background:#fffbeb;color:#78350f;">
            ⚠ <?= h($label_block) ?>
          </p>
        <?php endif; ?>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create_speedy_label">
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem;margin-bottom:.65rem;">
            <div>
              <label for="speedy_weight" style="font-size:.8rem;font-weight:600;display:block;margin-bottom:.4rem;">Тегло (кг)</label>
              <input type="number" id="speedy_weight" name="weight" value="<?= h(rtrim(rtrim(number_format($label_weight_kg, 3, '.', ''), '0'), '.')) ?>" min="0.1" step="0.001"
                     style="width:100%;box-sizing:border-box;padding:.45rem .65rem;border:1px solid #d1d5db;border-radius:6px;font-size:.875rem;font-family:inherit;">
            </div>
            <div>
              <label for="speedy_pack_count" style="font-size:.8rem;font-weight:600;display:block;margin-bottom:.4rem;">Брой пакети</label>
              <input type="number" id="speedy_pack_count" name="pack_count" value="1" min="1" step="1"
                     style="width:100%;box-sizing:border-box;padding:.45rem .65rem;border:1px solid #d1d5db;border-radius:6px;font-size:.875rem;font-family:inherit;">
            </div>
          </div>
          <button type="submit" class="btn btn--primary" style="width:100%;justify-content:center;<?= $label_block ? 'opacity:.5;cursor:not-allowed;' : '' ?>"
                  <?= $label_block ? 'disabled aria-describedby="speedy-label-blocked"' : '' ?>>
            📦 Създай товарителница
          </button>
        </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Documents -->
    <?php if ($is_ticket): ?>
    <div class="admin-card" style="padding:1.5rem;margin-top:1.5rem;border:1px solid var(--border);border-radius:var(--radius-lg);">
      <h3 style="margin-top:0;font-size:1rem;">Документи</h3>
      <div style="font-size:.8rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.5rem;">
        Билети (PDF)
      </div>
      <?php if (!empty($ticket_paths)): ?>
        <?php foreach ($ticket_paths as $i => $rel_path): ?>
          <?php
            $n       = $i + 1;
            $total   = count($ticket_paths);
            $label   = $total > 1 ? "Билет {$n}/{$total}" : 'Билет';
            // nosemgrep: tainted-filename — paths from DB rows written by the server; existence check only
            $fexists = file_exists($_SERVER['DOCUMENT_ROOT'] . $rel_path);
            $dl_url  = '/admin/download-ticket.php?pledge=' . urlencode($order['order_number']) . '&n=' . $n;
          ?>
          <div style="display:flex;align-items:center;gap:.5rem;margin-bottom:.4rem;">
            <?php if ($fexists): ?>
              <a href="<?= h($dl_url) ?>" target="_blank"
                 class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">
                📄 <?= h($label) ?>
              </a>
            <?php else: ?>
              <span style="font-size:.8rem;color:var(--text-muted);"><?= h($label) ?> — файлът липсва</span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <p style="font-size:.85rem;color:var(--text-muted);margin:0 0 .75rem;">Билетите не са генерирани.</p>
      <?php endif; ?>
    </div>
    <?php elseif (!$is_ticket): ?>
    <div class="admin-card" style="padding:1.5rem;margin-top:1.5rem;border:1px solid var(--border);border-radius:var(--radius-lg);">
      <h3 style="margin-top:0;font-size:1rem;">Документи</h3>

      <?php
        // Invoice or receipt (physical orders only)
        if ($has_physical):
          if ($is_b2b):
            $doc_type = 'invoice';
            $doc_label = 'Фактура';
          else:
            $doc_type = 'receipt';
            $doc_label = 'Електронна бележка';
          endif;
          $existing_sale_doc = $docs_by_type[$doc_type] ?? null;
      ?>
      <div style="margin-bottom:1rem;">
        <div style="font-size:.8rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.5rem;">
          <?= $doc_label ?>
          <?php if ($is_b2b): ?>
            <span style="background:var(--teal-light);color:var(--teal);font-size:.7rem;padding:.1rem .4rem;border-radius:3px;margin-left:.4rem;">Фирма</span>
          <?php endif; ?>
        </div>
        <?php if ($existing_sale_doc): ?>
          <div style="font-size:.8rem;color:var(--text-muted);margin-bottom:.4rem;">
            № <?= h($existing_sale_doc['formatted_number']) ?> &nbsp;·&nbsp;
            <?= h(substr($existing_sale_doc['generated_at'], 0, 16)) ?>
          </div>
          <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
            <a href="/admin/download-document.php?id=<?= (int)$existing_sale_doc['id'] ?>" target="_blank"
               class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">
              📄 Преглед
            </a>
            <form method="POST" action="/admin/generate-document.php" style="display:inline;">
              <?= csrf_field() ?>
              <input type="hidden" name="order_id" value="<?= $id ?>">
              <input type="hidden" name="doc_type" value="<?= $doc_type ?>">
              <button type="submit" class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;color:var(--text-muted);">
                ↺ Генерирай отново
              </button>
            </form>
          </div>
        <?php else: ?>
          <form method="POST" action="/admin/generate-document.php">
            <?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= $id ?>">
            <input type="hidden" name="doc_type" value="<?= $doc_type ?>">
            <button type="submit" class="btn btn--primary" style="font-size:.85rem;width:100%;justify-content:center;">
              + Генерирай <?= $doc_label ?>
            </button>
          </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php
        // Credit notes for partial refunds (the refund list under Плащане issues them)
        $docs_by_id      = array_column($existing_docs, null, 'id');
        $refund_credits  = array_values(array_filter($order_refunds ?? [], fn($rf) => !empty($rf['doc_id'])));
      ?>
      <?php if ($refund_credits): ?>
      <div style="margin-bottom:1rem;">
        <div style="font-size:.8rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.5rem;">
          Кредитни известия
        </div>
        <ul style="list-style:none;margin:0;padding:0;">
        <?php foreach ($refund_credits as $rf):
          $cn_at = (string) ($docs_by_id[$rf['doc_id']]['generated_at'] ?? $rf['created_at']);
        ?>
          <li style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;flex-wrap:wrap;margin-bottom:.4rem;">
            <span style="font-size:.8rem;color:var(--text-muted);">
              № <?= h($rf['doc_number']) ?> &nbsp;·&nbsp; <?= h(substr($cn_at, 0, 16)) ?>
              &nbsp;·&nbsp; върнати <?= h(format_eur((float) $rf['amount_eur'])) ?>
            </span>
            <a href="/admin/download-document.php?id=<?= (int) $rf['doc_id'] ?>" target="_blank" rel="noopener"
               class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;min-height:44px;">
              📄 Преглед<span class="sr-only"> на кредитно известие № <?= h($rf['doc_number']) ?> (отваря се в нов прозорец)</span>
            </a>
          </li>
        <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>

      <?php if ($has_donation):
        $existing_cert = $docs_by_type['donation_cert'] ?? null;
      ?>
      <?php if ($has_physical): ?>
        <hr style="border:none;border-top:1px solid var(--border);margin:.75rem 0;">
      <?php endif; ?>
      <div>
        <div style="font-size:.8rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.5rem;">
          Сертификат за дарение
        </div>
        <?= $signer_notice /* fixed text, see signer_missing_notice_html() */ ?>
        <?php if ($existing_cert): ?>
          <div style="font-size:.8rem;color:var(--text-muted);margin-bottom:.4rem;">
            № <?= h($existing_cert['formatted_number']) ?> &nbsp;·&nbsp;
            <?= h(substr($existing_cert['generated_at'], 0, 16)) ?>
            <?php if (!empty($existing_cert['signed_at'])): ?>
              &nbsp;<span style="background:#d1fae5;color:#065f46;border-radius:4px;padding:.1rem .45rem;font-size:.7rem;font-weight:600;">
                ✓ Подписан <?= h(substr($existing_cert['signed_at'], 0, 10)) ?>
              </span>
              <?php if (!empty($existing_cert['emailed_at'])): ?>
                &nbsp;<span style="background:#dbeafe;color:#1e40af;border-radius:4px;padding:.1rem .45rem;font-size:.7rem;font-weight:600;">
                  ✉ Изпратен <?= h(substr($existing_cert['emailed_at'], 0, 16)) ?>
                </span>
              <?php else: ?>
                &nbsp;<span style="background:#fef3c7;color:#92400e;border-radius:4px;padding:.1rem .45rem;font-size:.7rem;font-weight:600;">
                  ✉ Имейлът не беше изпратен
                </span>
              <?php endif; ?>
            <?php else: ?>
              &nbsp;<span style="background:#fef3c7;color:#92400e;border-radius:4px;padding:.1rem .45rem;font-size:.7rem;font-weight:600;">
                Без подпис
              </span>
            <?php endif; ?>
          </div>
          <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
            <a href="/admin/download-document.php?id=<?= (int)$existing_cert['id'] ?>" target="_blank"
               class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">
              📄 Преглед
            </a>
            <?php if ($can_sign && empty($existing_cert['signed_at'])): ?>
              <button type="button"
                      onclick="openSignModal(<?= (int)$existing_cert['id'] ?>)"
                      class="btn btn--primary" style="font-size:.8rem;padding:.3rem .75rem;">
                ✍ Подпиши
              </button>
            <?php elseif (empty($existing_cert['signed_at'])): ?>
              <?php $cert_signer = signing_admin(); ?>
              <?php if ($cert_signer !== null): ?>
              <span style="align-self:center;font-size:.8rem;color:var(--text-muted);">
                Чака подпис от <?= h(trim($cert_signer['name']) !== '' ? $cert_signer['name'] : $cert_signer['email']) ?>
              </span>
              <?php endif; ?>
            <?php endif; ?>
            <form method="POST" action="/admin/generate-document.php" style="display:inline;">
              <?= csrf_field() ?>
              <input type="hidden" name="order_id" value="<?= $id ?>">
              <input type="hidden" name="doc_type" value="donation_cert">
              <button type="submit" class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;color:var(--text-muted);">
                ↺ Генерирай отново
              </button>
            </form>
            <form method="POST" style="display:inline;">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="resend_cert">
              <button type="submit" class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">
                ✉ Изпрати отново
              </button>
            </form>
            <?php if (empty($existing_cert['signed_at'])): ?>
            <form method="POST" style="display:inline;"
                  data-confirm="<?= h('Сертификат № ' . $existing_cert['formatted_number'] . ' ще бъде изтрит. След това можете да генерирате нов — той ще получи следващия номер от брояча (' . donation_cert_next_formatted($pdo) . ').'
                      . (!empty($existing_cert['emailed_at']) ? ' Дарителят вече има копие със стария номер.' : '')) ?>"
                  data-confirm-ok="Изтрий">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_cert">
              <button type="submit" class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;color:#c0392b;border-color:#c0392b;">
                🗑 Изтрий
              </button>
            </form>
            <?php endif; ?>
          </div>
          <?php $cnf_order = $order; $cnf_signed = !empty($existing_cert['signed_at']);
                require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/cert-name-form.php'; ?>
        <?php elseif (!empty($order['donation_cert_not_needed_at'])): ?>
          <div style="font-size:.8rem;color:var(--text-muted);margin-bottom:.5rem;">
            <span style="background:#eef0f2;color:#374151;border-radius:4px;padding:.1rem .45rem;font-size:.7rem;font-weight:600;">Не е нужен</span>
            &nbsp;Отбелязано на <?= h(substr($order['donation_cert_not_needed_at'], 0, 10)) ?> — не се показва в „Дарения без сертификат“.
          </div>
          <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
            <form method="POST" style="display:inline;">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="cert_needed">
              <button type="submit" class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">↺ Върни</button>
            </form>
            <form method="POST" action="/admin/generate-document.php" style="display:inline;">
              <?= csrf_field() ?>
              <input type="hidden" name="order_id" value="<?= $id ?>">
              <input type="hidden" name="doc_type" value="donation_cert">
              <button type="submit" class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">+ Генерирай все пак</button>
            </form>
          </div>
        <?php else: ?>
          <form method="POST" action="/admin/generate-document.php">
            <?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= $id ?>">
            <input type="hidden" name="doc_type" value="donation_cert">
            <button type="submit" class="btn btn--primary" style="font-size:.85rem;width:100%;justify-content:center;">
              + Генерирай сертификат
            </button>
          </form>
          <?php if (($order['payment_status'] ?? '') === 'paid'): ?>
          <form method="POST" style="margin-top:.4rem;text-align:center;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cert_not_needed">
            <button type="submit" style="background:none;border:none;padding:.2rem;font-family:inherit;font-size:.78rem;color:var(--text-muted);text-decoration:underline;cursor:pointer;">
              Отбележи, че не е нужен сертификат
            </button>
          </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if (!$has_physical && !$has_donation): ?>
        <p style="font-size:.85rem;color:var(--text-muted);margin:0;">Няма приложими документи за тази поръчка.</p>
      <?php endif; ?>

      <?php
        // Credit note button — only for cancelled B2B orders with an invoice but no credit note yet
        $credit_doc_issued = isset($docs_by_type['credit_note']);
        if ($order['status'] === 'cancelled' && isset($docs_by_type['invoice']) && !$credit_doc_issued && $has_physical):
      ?>
      <hr style="border:none;border-top:1px solid var(--border);margin:.75rem 0;">
      <div>
        <div style="font-size:.8rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.5rem;">
          Кредитен документ
        </div>
        <form method="POST" action="/admin/generate-document.php">
          <?= csrf_field() ?>
          <input type="hidden" name="order_id" value="<?= $id ?>">
          <input type="hidden" name="doc_type" value="credit_note">
          <button type="submit" class="btn btn--primary" style="font-size:.85rem;width:100%;justify-content:center;">
            + Издай кредитно известие
          </button>
        </form>
      </div>
      <?php elseif ($order['status'] === 'cancelled' && $credit_doc_issued && $has_physical): ?>
      <hr style="border:none;border-top:1px solid var(--border);margin:.75rem 0;">
      <div>
        <div style="font-size:.8rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.5rem;">
          Кредитен документ
        </div>
        <div style="font-size:.8rem;color:var(--text-muted);margin-bottom:.4rem;">
          № <?= h($docs_by_type['credit_note']['formatted_number']) ?> &nbsp;·&nbsp;
          <?= h(substr($docs_by_type['credit_note']['generated_at'], 0, 16)) ?>
        </div>
        <a href="/admin/download-document.php?id=<?= (int)$docs_by_type['credit_note']['id'] ?>" target="_blank"
           class="btn btn--outline" style="font-size:.8rem;padding:.3rem .75rem;">
          📄 Преглед
        </a>
      </div>
      <?php endif; ?>

    </div>
    <?php endif; // !$is_ticket ?>

    <!-- Meta -->
    <div style="margin-top:1.5rem;font-size:.8rem;color:var(--text-muted);line-height:1.8;">
      Създадена: <?= h(substr($order['created_at'], 0, 16)) ?><br>
      Обновена: <?= h(substr($order['updated_at'], 0, 16)) ?><br>
      <?php if ($order['stock_returned_at']): ?>
      Продуктите върнати в наличност: <?= h(substr($order['stock_returned_at'], 0, 16)) ?><br>
      <?php endif; ?>
      Плащане: <?= h(payment_method_label($order['payment_method'])) ?> — <?= h($order['payment_status']) ?>
    </div>

    <!-- Delete -->
    <div style="margin-top:2rem;border-top:1px solid var(--border);padding-top:1.5rem;">
      <form method="POST" data-confirm="Изтриване на поръчка #<?= h($order['order_number']) ?>? Това е необратимо."">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="btn btn--outline" style="width:100%;justify-content:center;color:#c0392b;border-color:#c0392b;font-size:.85rem;">
          Изтрий поръчката
        </button>
      </form>
    </div>
  </div>
</div>

<script>
function sendPrintFiles(orderId, items, btn) {
    var emailInput = document.getElementById('printEmailAll');
    var msg        = document.getElementById('printEmailMsg');
    var email      = emailInput.value.trim();
    if (!email) { emailInput.focus(); return; }
    btn.disabled = true;
    btn.textContent = '…';
    msg.textContent = '';
    fetch('/admin/email-print-files.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
            order_id:   orderId,
            items:      items,
            email:      email,
            csrf_token: '<?= csrf_token() ?>',
        }),
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        btn.disabled = false;
        btn.textContent = 'Изпрати';
        if (data.ok) {
            msg.textContent = '✓ Изпратено';
            msg.style.color = 'green';
        } else {
            msg.textContent = data.error || 'Грешка';
            msg.style.color = '#c0392b';
        }
    })
    .catch(function() {
        btn.disabled = false;
        btn.textContent = 'Изпрати';
        msg.textContent = 'Грешка при връзка';
        msg.style.color = '#c0392b';
    });
}

function toggleTracking(status) {
    document.getElementById('trackingField').style.display = (status === 'shipped') ? '' : 'none';
    var form = document.querySelector('form[data-cancel-warn]');
    if (!form) return;
    var warn = form.dataset.cancelWarn;
    if (status === 'cancelled' && warn) {
        form.dataset.confirm   = warn;
        form.dataset.confirmOk = 'Отмени и върни сумата';
    } else {
        delete form.dataset.confirm;
        delete form.dataset.confirmOk;
    }
}
<?php if ($can_sign): ?>
function openSignModal(docId) {
    // No saved signature yet: the dialog has no form, only the way to draw one.
    var docField = document.getElementById('signDocId');
    if (docField) docField.value = docId;
    var overlay = document.getElementById('signModalOverlay');
    overlay.style.display = 'flex';
    overlay.querySelector('button[data-dismiss]').focus();
}
document.addEventListener('DOMContentLoaded', function () {
    var overlay = document.getElementById('signModalOverlay');
    document.getElementById('signModalCancel').addEventListener('click', function () {
        overlay.style.display = 'none';
    });
    overlay.addEventListener('click', function (e) {
        if (e.target === overlay) overlay.style.display = 'none';
    });
    document.addEventListener('keydown', function (e) {
        if (overlay.style.display !== 'none' && e.key === 'Escape') overlay.style.display = 'none';
    });
});
<?php endif; ?>
</script>

<?php if ($can_sign): ?>
<!-- Sign certificate modal -->
<div id="signModalOverlay"
     style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;padding:1rem;"
     role="dialog" aria-modal="true">
  <div style="background:#fff;border-radius:10px;padding:2rem;max-width:440px;width:100%;box-shadow:0 24px 64px rgba(0,0,0,.25);">
    <h3 style="margin-top:0;font-size:1.05rem;">Подпис на сертификата</h3>
    <?php if ($signer_has_sig): ?>
      <p style="font-size:.875rem;color:#374151;margin-bottom:1.25rem;">
        Ще бъде приложен вашият запазен подпис, PDF-ът ще бъде презаписан и сертификатът ще бъде изпратен автоматично на <?= h($order['customer_email']) ?>.
      </p>
      <form method="POST" action="/admin/sign-document.php">
        <?= csrf_field() ?>
        <input type="hidden" name="doc_id" id="signDocId" value="">
        <div style="display:flex;gap:.75rem;justify-content:flex-end;">
          <button type="button" id="signModalCancel" data-dismiss
                  style="padding:.55rem 1.1rem;border:1px solid #d1d5db;border-radius:6px;background:#fff;cursor:pointer;font-size:.9rem;">
            Отказ
          </button>
          <button type="submit"
                  style="padding:.55rem 1.25rem;border:none;border-radius:6px;background:var(--teal);color:#fff;cursor:pointer;font-size:.9rem;font-weight:600;">
            ✍ Приложи подписа
          </button>
        </div>
      </form>
    <?php else: ?>
      <p style="font-size:.875rem;color:#374151;margin-bottom:1.25rem;">
        Нямате запазен подпис. Преди да подпишете сертификат, трябва да нарисувате подписа си.
      </p>
      <div style="display:flex;gap:.75rem;justify-content:flex-end;">
        <button type="button" id="signModalCancel" data-dismiss
                style="padding:.55rem 1.1rem;border:1px solid #d1d5db;border-radius:6px;background:#fff;cursor:pointer;font-size:.9rem;">
          Затвори
        </button>
        <a href="/admin/signature.php"
           style="padding:.55rem 1.25rem;border:none;border-radius:6px;background:var(--teal);color:#fff;text-decoration:none;font-size:.9rem;font-weight:600;display:inline-block;">
          Добави подпис →
        </a>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-footer.php'; ?>
