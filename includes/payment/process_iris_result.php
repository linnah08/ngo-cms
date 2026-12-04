<?php
/**
 * IRIS Pay result processor.
 *
 * Called from api/iris-payment-callback.php with the AUTHORITATIVE status fetched
 * via IRISPayment::getStatus() — never with the (untrusted) callback status param.
 * Marks the order paid only if IRIS reports CONFIRMED for the exact amount and
 * recipient IBAN we registered; on FAILED emails the shopper a "try again"
 * link (the order stays open); leaves WAITING pending.
 *
 * Reuses order_paid_followup() from process_payment.php so shop/donation orders are
 * notified identically to the DSK Bank flow.
 */
require_once __DIR__ . '/payment_errors.php';
require_once __DIR__ . '/process_payment.php';

function process_iris_result(PDO $pdo, array $order, array $status): void
{
    $state = strtoupper((string)($status['status'] ?? ''));

    if ($state === 'CONFIRMED') {
        if ($order['payment_status'] === 'paid') {
            return; // idempotent — already processed
        }

        // Integrity checks against what IRIS actually settled.
        $paidSum  = (float)($status['sum'] ?? 0);
        $expected = (float)$order['total_eur'];
        if (abs($paidSum - $expected) > 0.01) {
            payment_error_report('IRIS потвърди плащане с различна сума — поръчката НЕ е отбелязана като платена', $order['order_number'], "платено {$paidSum} €, очаквано {$expected} €");
            return;
        }

        $ourIban  = preg_replace('/\s+/', '', setting_get('iris_iban', ''));
        $recvIban = preg_replace('/\s+/', '', (string)($status['receiverIban'] ?? ''));
        if ($ourIban !== '' && $recvIban !== '' && strcasecmp($recvIban, $ourIban) !== 0) {
            payment_error_report('IRIS потвърди плащане към друга сметка — поръчката НЕ е отбелязана като платена', $order['order_number'], "получател {$recvIban}");
            return;
        }

        order_reinstate_for_late_payment($pdo, $order);

        // Conditional update + rowCount guard => paid emails fire exactly once,
        // even under concurrent/duplicate callbacks.
        $stmt = $pdo->prepare(
            "UPDATE orders SET payment_status = 'paid', status = 'confirmed', updated_at = NOW()
             WHERE id = ? AND payment_status = 'pending'"
        );
        $stmt->execute([$order['id']]);

        if ($stmt->rowCount() > 0) {
            $order['payment_status'] = 'paid';
            $order['status']         = 'confirmed';
            ga4_order_paid($pdo, $order);
            order_paid_followup($pdo, $order);
        }
    } elseif ($state === 'FAILED') {
        // The order stays open until the unpaid-order cron cancels it — the
        // shopper can still pay it with "Опитай отново".
        send_payment_failed_email($pdo, $order);
    }
    // WAITING (or anything else) → leave the order pending.
}
