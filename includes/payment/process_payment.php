<?php
/**
 * Shared DSK Bank result processor.
 * Handles both 'physical' (shop) and 'donation' order types.
 *
 * Called from api/payment-return.php (browser redirect) and
 * api/payment-callback.php (server-to-server).
 */
require_once __DIR__ . '/unpaid_orders.php';
require_once __DIR__ . '/payment_errors.php';
require_once dirname(__DIR__) . '/order_view.php';   // donation_cert_will_follow()
require_once dirname(__DIR__) . '/ga4.php';
require_once dirname(__DIR__) . '/documents/auto_receipt.php';

/**
 * Everything that follows an order turning paid online (card or IRIS): issue
 * its receipt, then send the "payment received" emails with the receipt
 * attached. Caller is responsible for the paid DB transition and for calling
 * this only once per order.
 */
function order_paid_followup(PDO $pdo, array $order): void
{
    $receipt = order_auto_receipt($pdo, $order)['doc'] ?? null;
    $sent    = notify_order_paid($order, $receipt);
    if ($receipt && $sent) {
        $pdo->prepare('UPDATE documents SET emailed_at = NOW() WHERE id = ?')->execute([$receipt['id']]);
    }
}

/**
 * Send the "payment received" emails for a now-paid order.
 * Shared by the DSK Bank and IRIS Pay flows. Caller is responsible for the
 * actual paid DB transition (and for only calling this once per order).
 */
function notify_order_paid(array $order, ?array $receipt = null): bool
{
    if ($order['type'] === 'donation') {
        $items   = json_decode($order['items'] ?? '[]', true) ?? [];
        // The donor gets the email in the language they donated in.
        $lang      = ($order['lang'] ?? 'bg') === 'en' ? 'en' : 'bg';
        $reference = $order['customer_name'] . ' — ' . ($lang === 'en' ? 'donation' : 'дарение');
        send_order_mail(
            (int)$order['id'],
            $order['customer_email'],
            render_email_subject('donation-confirmation-customer', $lang, ['donor_name' => $order['customer_name']]),
            render_email('donation-confirmation-customer', [
                'donor_name'       => $order['customer_name'],
                'amount_eur'       => (float)$order['total_eur'],
                'donation_message' => $order['donation_message'] ?? '',
                'reference'        => $reference,
                'lang'             => $lang,
                'cert_follows'     => donation_cert_will_follow($items),
            ]),
            ['template_key' => 'donation-confirmation-customer']
        );
        $sent = false;   // a donation has no receipt to report as sent
        send_mail(
            SITE_EMAIL,
            admin_mail_subject('Ново дарение — ' . $order['customer_name'] . ' — ' . number_format((float)$order['total_eur'], 2) . '€'),
            render_email('donation-notification-admin', [
                'donor_name'       => $order['customer_name'],
                'donor_email'      => $order['customer_email'],
                'amount_eur'       => (float)$order['total_eur'],
                'donation_message' => $order['donation_message'] ?? '',
                'order_number'     => $order['order_number'],
                'payment_method'   => $order['payment_method'] ?? '',
                'lines'            => array_values(array_filter($items, fn ($l) => is_array($l) && ($l['type'] ?? '') === 'donation')),
            ])
        );
        // "Send me news" ticked in the donation form: sign up now that it is paid.
        // A newsletter hiccup must never get in the way of a confirmed payment.
        try {
            require_once dirname(__DIR__) . '/newsletter.php';
            newsletter_subscribe_paid_donation($order);
        } catch (Throwable $e) {
            error_log('Donation newsletter opt-in failed: ' . $e->getMessage());
        }
    } else {
        // The receipt goes with the confirmation, so the customer gets one email.
        $attachments = $receipt ? [['path' => $receipt['filepath'], 'name' => $receipt['filename']]] : [];
        $sent = send_order_mail(
            (int)$order['id'],
            $order['customer_email'],
            render_email_subject('order-confirmation-customer', $order['lang'] ?? 'bg', ['order_number' => $order['order_number'], 'customer_name' => $order['customer_name']]),
            render_email('order-confirmation-customer', ['order' => $order]),
            ['template_key' => 'order-confirmation-customer', 'attachments' => $attachments]
        );
        send_mail(
            SITE_EMAIL,
            admin_mail_subject('Нова поръчка #' . $order['order_number']),
            render_email('order-notification-admin', [
                'order'     => $order,
                'admin_url' => SITE_URL . '/admin/order-view.php?id=' . $order['id'],
            ])
        );
    }
    return $sent;
}

/**
 * Is this DSK status reply about THIS order or pledge? We start every card payment
 * as register("<number>_<timestamp>", amount), and the bank echoes both back in
 * getOrderStatusExtended (orderNumber, amount in cents — checked against a real
 * reply). A payment id copied from another payment fails here, so it can neither
 * mark this order paid nor cancel it.
 */
function dsk_status_belongs_to(array $status, string $number, float $amountEur): bool
{
    $ref = (string) ($status['orderNumber'] ?? '');
    return $number !== ''
        && str_starts_with($ref, $number . '_')
        && isset($status['amount'])
        && (int) $status['amount'] === (int) round($amountEur * 100);
}

function process_dsk_result(PDO $pdo, array $order, string $dskOrderId, array $status): void
{
    // Never act on a reply about some other payment — not to mark paid, not to cancel.
    if (!dsk_status_belongs_to($status, (string) $order['order_number'], (float) $order['total_eur'])) {
        payment_error_report(
            'Отговорът на банката не е за тази поръчка — плащането не е отбелязано',
            (string) $order['order_number'],
            new RuntimeException('DSK reply for ' . ($status['orderNumber'] ?? '?') . ' / ' . ($status['amount'] ?? '?') . ' cents')
        );
        return;
    }

    $orderStatus = (int)($status['orderStatus'] ?? -1);

    // Always persist the DSK order UUID if we don't have it yet
    if (!$order['dsk_order_id']) {
        $pdo->prepare('UPDATE orders SET dsk_order_id = ? WHERE id = ?')
            ->execute([$dskOrderId, $order['id']]);
        $order['dsk_order_id'] = $dskOrderId;
    }

    if ($orderStatus === 2 || $orderStatus === 1) {
        // Paid (deposited or pre-auth approved)
        if ($order['payment_status'] !== 'paid') {
            order_reinstate_for_late_payment($pdo, $order);
            // Conditional update + rowCount guard: the bank callback and the
            // shopper's return can arrive together — only one of them gets to
            // send the emails and issue the receipt.
            $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', status = 'confirmed', updated_at = NOW() WHERE id = ? AND payment_status <> 'paid'");
            $upd->execute([$order['id']]);
            if ($upd->rowCount() > 0) {
                $order['payment_status'] = 'paid';
                $order['status']         = 'confirmed';
                ga4_order_paid($pdo, $order);   // reported once, even if the callback and the return both get here
                order_paid_followup($pdo, $order);
            }
        }
    } elseif ($orderStatus === 6 || $orderStatus === 3) {
        // Declined, or the hold was cancelled before the order was paid. The
        // order stays open: the shopper can still pay it with "Опитай отново"
        // until the unpaid-order cron cancels it (see unpaid_orders.php).
        send_payment_failed_email($pdo, $order);
    }
}
