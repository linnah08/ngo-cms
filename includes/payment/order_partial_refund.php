<?php
/**
 * Giving PART of a paid shop order back without cancelling it — e.g. a
 * shipping charge that turned out too high. From the "Частично връщане"
 * section on the order page.
 *
 * Card orders: the money goes back through DSK, and only DSK's own refunded
 * total confirms it. Other payment methods (bank transfer): the admin sends the
 * money themselves and this records it. Either way the refund is a row in
 * order_refunds, the order's invoice (if any) gets a credit note for exactly
 * that amount, and the customer is emailed.
 */

require_once __DIR__ . '/DSKBankPayment.php';
require_once __DIR__ . '/payment_errors.php';
require_once dirname(__DIR__) . '/mailer.php';
require_once dirname(__DIR__) . '/email-templates.php';
require_once dirname(__DIR__) . '/documents/issue_document.php';

/** Why part of an order is given back: key => [BG, EN]. */
const ORDER_REFUND_REASONS = [
    'shipping' => ['Доставка', 'Shipping'],
    'item'     => ['Артикул', 'Item'],
    'other'    => ['Друго', 'Other'],
];

/** Everything already given back on this order through partial refunds, in EUR. */
function order_refunded_eur(PDO $pdo, int $order_id): float
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount_eur), 0) FROM order_refunds WHERE order_id = ?');
    $stmt->execute([$order_id]);
    return round((float) $stmt->fetchColumn(), 2);
}

/** The order's partial refunds, oldest first, each with its credit note (if any). */
function order_refunds_list(PDO $pdo, int $order_id): array
{
    $stmt = $pdo->prepare("SELECT r.*, d.id AS doc_id, d.formatted_number AS doc_number
                             FROM order_refunds r
                             LEFT JOIN documents d ON d.refund_id = r.id AND d.type = 'credit_note'
                            WHERE r.order_id = ?
                            ORDER BY r.created_at, r.id");
    $stmt->execute([$order_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * What can still be given back: a paid, not cancelled order's total less its
 * earlier partial refunds. 0 when the section shouldn't show.
 */
function order_refundable_eur(array $order, float $already_refunded): float
{
    if (($order['payment_status'] ?? '') !== 'paid') return 0.0;
    if (($order['status'] ?? '') === 'cancelled')    return 0.0;
    return max(0.0, round((float) ($order['total_eur'] ?? 0) - $already_refunded, 2));
}

/** True when the money goes back through DSK; false when the admin sends it themselves. */
function order_refund_by_card(array $order): bool
{
    return ($order['payment_method'] ?? '') === 'card' && !empty($order['dsk_order_id']);
}

/**
 * Check the admin's input. Pure — unit-tested.
 *
 * @return string|null a plain-language problem, or null when it's fine
 */
function order_partial_refund_problem(float $refundable, string $amount_raw, string $reason): ?string
{
    if ($refundable <= 0) {
        return 'По тази поръчка няма какво да се върне.';
    }
    $amount_raw = str_replace([' ', ','], ['', '.'], trim($amount_raw));
    if ($amount_raw === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $amount_raw)) {
        return 'Въведете сума в евро, например 4.57.';
    }
    $amount = round((float) $amount_raw, 2);
    if ($amount < 0.01) {
        return 'Сумата трябва да е поне 0.01 €.';
    }
    if ($amount > $refundable + 0.001) {
        return 'Може да върнете най-много ' . number_format($refundable, 2, '.', '') . ' €.';
    }
    if (!array_key_exists($reason, ORDER_REFUND_REASONS)) {
        return 'Изберете причина.';
    }
    return null;
}

/**
 * Give $amount_raw back on this order.
 *
 * @return array{ok: bool, message: string, warnings: list<string>}
 *         ok false — nothing was recorded; message says why (plain language)
 *         ok true  — the refund is recorded; warnings list what didn't follow (credit note, email)
 */
function order_partial_refund(PDO $pdo, array $order, string $amount_raw, string $reason, string $note, string $by,
                              ?DSKBankPayment $dsk = null): array
{
    $order_id   = (int) $order['id'];
    $refundable = order_refundable_eur($order, order_refunded_eur($pdo, $order_id));
    if (($problem = order_partial_refund_problem($refundable, $amount_raw, $reason)) !== null) {
        return ['ok' => false, 'message' => $problem, 'warnings' => []];
    }
    $amount = round((float) str_replace([' ', ','], ['', '.'], trim($amount_raw)), 2);
    $note   = mb_substr(trim($note), 0, 255);
    $by_card = order_refund_by_card($order);

    if ($by_card) {
        $back = ($dsk ?? new DSKBankPayment())->refundPart((string) $order['dsk_order_id'], $amount);
        if (!$back['ok']) {
            payment_error_report('Частичното връщане не успя — нищо не е записано', $order['order_number'],
                new RuntimeException('DSK: ' . $back['detail']));
            $why = $back['state'] === DSKBankPayment::STATUS_DEPOSITED
                ? 'Банката не потвърди връщането.'
                : 'В DSK плащането е „' . DSKBankPayment::stateLabel($back['state']) . '“.';
            return ['ok' => false, 'warnings' => [], 'message' =>
                'Сумата не беше върната. ' . $why . ' Ако плащането е направено днес, опитайте отново утре, или върнете сумата ръчно в DSK Bank и я отбележете тук.'];
        }
    }

    try {
        $pdo->prepare('INSERT INTO order_refunds (order_id, amount_eur, reason, note, method, created_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$order_id, $amount, $reason, $note !== '' ? $note : null, $by_card ? 'card' : 'manual', $by !== '' ? $by : null]);
        $refund_id = (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        if (!$by_card) throw $e;   // nothing has moved yet — let it fail loudly
        // The bank already returned the money: say so, never "try again"
        payment_error_report('Сумата е върната в DSK, но не е записана в сайта', $order['order_number'], $e);
        return ['ok' => false, 'warnings' => [], 'message' =>
            number_format($amount, 2, '.', '') . ' € СА върнати по картата, но сайтът не успя да го запише. Не опитвайте отново — администраторът е уведомен.'];
    }

    // All of it back: the order counts as refunded
    if ($amount >= $refundable - 0.001) {
        $pdo->prepare("UPDATE orders SET payment_status = 'refunded', updated_at = NOW() WHERE id = ?")->execute([$order_id]);
    }

    $warnings = [];
    $emailed  = false;

    // Credit note — only when the order has an invoice
    $credit = null;
    $inv = $pdo->prepare("SELECT 1 FROM documents WHERE order_id = ? AND type = 'invoice' AND refund_id = 0");
    $inv->execute([$order_id]);
    if ($inv->fetchColumn()) {
        $rs = $pdo->prepare('SELECT * FROM order_refunds WHERE id = ?');
        $rs->execute([$refund_id]);
        try {
            $items  = json_decode($order['items'] ?? '[]', true);
            $credit = document_issue($pdo, $order, is_array($items) ? $items : [], 'credit_note', $refund_id, ['refund' => $rs->fetch(PDO::FETCH_ASSOC)]);
        } catch (DocumentIssueError $e) {
            $warnings[] = 'Кредитното известие не беше издадено (' . $e->getMessage() . '). Издайте го от списъка с връщания по-долу.';
        }
    }

    // Tell the customer. „Got an email“ is said only when it really went out.
    $has_email = trim((string) ($order['customer_email'] ?? '')) !== '';
    if ($has_email) try {
        $lang  = ($order['lang'] ?? 'bg') === 'en' ? 'en' : 'bg';
        $vars  = email_tpl_order_vars($order) + [
            'refund_eur' => number_format($amount, 2, '.', ''),
            'reason'     => ORDER_REFUND_REASONS[$reason][$lang === 'en' ? 1 : 0],
        ];
        $tpl   = email_tpl_get('order-refund-customer', $lang, $vars);
        $attach = $credit ? [['path' => $credit['filepath'], 'name' => $credit['filename']]] : [];
        $emailed = send_order_mail(
            $order_id,
            $order['customer_email'],
            $tpl['subject'],
            render_email('order-refund-customer', [
                'order'       => $order,
                'tpl'         => $tpl,
                'refund_eur'  => $amount,
                'by_card'     => $by_card,
                'credit_note' => $credit['formatted_number'] ?? null,
                'lang'        => $lang,
            ]),
            ['template_key' => 'order-refund-customer', 'attachments' => $attach]
        );
        if (!$emailed) $warnings[] = 'Клиентът не получи имейл. Пишете му от „Имейл до клиента“.';
    } catch (Throwable $e) {
        payment_error_report('Сумата е върната, но клиентът не получи имейл за връщането', $order['order_number'], $e);
        $warnings[] = 'Клиентът не получи имейл. Пишете му от „Имейл до клиента“.';
    }

    $what = $by_card
        ? number_format($amount, 2, '.', '') . ' € са върнати по картата на клиента.'
        : number_format($amount, 2, '.', '') . ' € са отбелязани като върнати.';
    if ($credit) $what .= ' Издадено е кредитно известие №' . $credit['formatted_number'] . '.';
    if ($emailed) $what .= ' Клиентът получи имейл.';
    if (!$has_email) $what .= ' Поръчката е без имейл, затова клиентът не е уведомен.';
    return ['ok' => true, 'message' => $what, 'warnings' => $warnings];
}
