<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/order_lines.php';

/** Bulgarian labels for the CSV payment-status column. */
const MONTHLY_REPORT_STATUS_LABELS = [
    'paid'     => 'Платена',
    'refunded' => 'Върната',
];

/** What the non-donation part of an order is called in the report, by order type. */
const MONTHLY_REPORT_TYPE_LABELS = [
    'physical' => 'Покупка',
    'ticket'   => 'Билет',
    'pledge'   => 'Кампания (награда)',
];

/**
 * Bulgarian label for an order's real payment state in the report.
 *
 * `payment_status='paid'` is overloaded: for card/iris it is written only by a
 * verified gateway callback (money settled), but for a bank_transfer/cod invoice
 * it is set the moment the proforma is issued — before the money arrives. Such an
 * invoice must still be accounted for in the month it was issued, but shown as
 * NOT paid. The tell is an order still sitting at status='new' (a genuinely paid
 * order has advanced to 'confirmed'+ when the payment was confirmed).
 *
 * Public helper: a site's own report (site_reports()) may call it too.
 *
 * @param array $order Row with keys: payment_status, status, payment_method.
 */
function monthly_report_payment_label(array $order): string
{
    $payment_status = (string) ($order['payment_status'] ?? '');

    if ($payment_status === 'paid'
        && ($order['status'] ?? '') === 'new'
        && in_array($order['payment_method'] ?? '', ['bank_transfer', 'cod'], true)) {
        return 'Неплатена (издадена фактура)';
    }

    return MONTHLY_REPORT_STATUS_LABELS[$payment_status] ?? $payment_status;
}

/**
 * The report's name for a donation to $recipient: plain "Дарение" when the site
 * has a single recipient (the organisation itself), "Дарение (<recipient>)" when
 * donors choose between several (site-extensions 'recipients', named by their
 * order_label).
 */
function monthly_report_donation_label(string $recipient): string
{
    if (!function_exists('donation_recipients')) {
        require_once dirname(__DIR__) . '/site_extensions.php';
    }
    if (!donation_recipients_choosable()) return 'Дарение';
    return 'Дарение (' . donation_recipient_order_label($recipient, 'bg') . ')';
}

/**
 * Break one order down into the accounting line rows it should contribute to
 * the report. A plain purchase or ticket yields one row; a standalone donation
 * yields one donation row per recipient; a mixed order (products + a donation
 * add-on in the same checkout) is split so the donation is shown explicitly as
 * its own line, with amounts that reconcile back to total_eur.
 *
 * Donations are detected from the `items` JSON (the recipient lives only
 * there), the same way the rest of the CMS reads it (donation_line_recipient()).
 *
 * @param array $order Row with keys: type, total_eur, items (JSON string).
 * @return array<int, array{label: string, amount: float}>
 */
function monthly_report_order_lines(array $order): array
{
    return array_map(static fn(array $l) => ['label' => $l['label'], 'amount' => $l['amount']],
                     monthly_report_order_lines_detailed($order));
}

/**
 * monthly_report_order_lines(), each line also saying which recipient a
 * donation went to ('' for a purchase or ticket) — what a combined report needs
 * to add up one recipient's donations across sites.
 *
 * @return array<int, array{label: string, amount: float, recipient: string}>
 */
function monthly_report_order_lines_detailed(array $order): array
{
    if (!function_exists('donation_line_recipient')) {
        require_once dirname(__DIR__) . '/site_extensions.php';
    }
    $type  = (string) ($order['type'] ?? 'physical');
    $total = (float) ($order['total_eur'] ?? 0);

    $items = [];
    if (!empty($order['items'])) {
        $decoded = json_decode((string) $order['items'], true);
        if (is_array($decoded)) {
            $items = $decoded;
        }
    }

    // Sum donation line amounts per recipient (order_line_amount(): old lines
    // keep only price × quantity); a line without a
    // known recipient belongs to the default one.
    $donation_by_recipient = [];
    foreach ($items as $item) {
        if (!is_array($item) || ($item['type'] ?? '') !== 'donation') {
            continue;
        }
        $recipient = donation_line_recipient($item);
        $amount    = order_line_amount($item);
        $donation_by_recipient[$recipient] = ($donation_by_recipient[$recipient] ?? 0.0) + $amount;
    }
    $donation_total = array_sum($donation_by_recipient);

    // A donation-type order whose items carry no itemised amount (older records):
    // the whole total is the donation, to the named recipient if any.
    if ($type === 'donation' && $donation_total <= 0.0) {
        $recipient = array_key_first($donation_by_recipient) ?? donation_recipient_default();
        $donation_by_recipient = [$recipient => $total];
        $donation_total = $total;
    }

    $lines = [];

    // Non-donation portion (products, shipping, ticket). Zero for a pure donation order.
    $base_label = MONTHLY_REPORT_TYPE_LABELS[$type] ?? 'Покупка';
    $base = round($total - $donation_total, 2);
    if ($type !== 'donation' && $base > 0.0) {
        $lines[] = ['label' => $base_label, 'amount' => $base, 'recipient' => ''];
    }

    // One explicit row per donation recipient.
    foreach ($donation_by_recipient as $recipient => $amount) {
        if ($amount <= 0.0) {
            continue;
        }
        $lines[] = ['label' => monthly_report_donation_label((string) $recipient), 'amount' => round($amount, 2), 'recipient' => (string) $recipient];
    }

    // Safety net: never drop an order (e.g. odd/empty data) — one row on its type.
    if (!$lines) {
        $recipient = $type === 'donation' ? (string) donation_recipient_default() : '';
        $label     = $type === 'donation' ? monthly_report_donation_label($recipient) : $base_label;
        $lines[] = ['label' => $label, 'amount' => $total, 'recipient' => $recipient];
    }

    return $lines;
}

/** The label of an in-person card sale (SumUp) in the report. */
const MONTHLY_REPORT_CARD_READER_LABEL = 'Продажба с карта (SumUp)';

/** This site's name in a combined report ("oddminds.org"). */
function monthly_report_site_name(): string
{
    $host = (string) parse_url(defined('SITE_URL') ? SITE_URL : '', PHP_URL_HOST);
    return $host !== '' ? preg_replace('/^www\./', '', $host) : 'този сайт';
}

/**
 * This site's report rows for a month: every paid or refunded order, split into
 * accounting lines (donations their own line, per recipient), and every
 * in-person card sale made through SumUp.
 *
 * @return list<array{date:string, number:string, label:string, status:string, amount:float, customer:string, recipient:string}>
 */
function monthly_report_rows(int $year, int $month): array
{
    $pdo   = get_pdo();
    $start = sprintf('%04d-%02d-01 00:00:00', $year, $month);
    $end   = date('Y-m-t 23:59:59', mktime(0, 0, 0, $month, 1, $year));

    $stmt = $pdo->prepare(
        "SELECT created_at, order_number, type, status, payment_status, payment_method, total_eur, customer_name, items
           FROM orders
          WHERE payment_status IN ('paid', 'refunded')
            AND created_at >= ?
            AND created_at <= ?
          ORDER BY created_at ASC"
    );
    $stmt->execute([$start, $end]);

    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
        $status = monthly_report_payment_label($order);
        foreach (monthly_report_order_lines_detailed($order) as $line) {
            $rows[] = [
                'date'      => substr((string) $order['created_at'], 0, 10),
                'number'    => (string) $order['order_number'],
                'label'     => $line['label'],
                'status'    => $status,
                'amount'    => (float) $line['amount'],
                'customer'  => (string) $order['customer_name'],
                'recipient' => $line['recipient'],
            ];
        }
    }

    // In-person card sales (SumUp). They are not orders, so the report missed
    // them; a sale refunded in SumUp shows as returned, like a refunded order.
    try {
        $card = $pdo->prepare(
            "SELECT sold_at, transaction_code, transaction_id, amount, refunded_at
               FROM sumup_sales
              WHERE sold_at >= ? AND sold_at <= ?
              ORDER BY sold_at ASC"
        );
        $card->execute([$start, $end]);
        foreach ($card->fetchAll(PDO::FETCH_ASSOC) as $sale) {
            $rows[] = [
                'date'      => substr((string) $sale['sold_at'], 0, 10),
                'number'    => (string) ($sale['transaction_code'] ?: $sale['transaction_id']),
                'label'     => MONTHLY_REPORT_CARD_READER_LABEL,
                'status'    => $sale['refunded_at'] !== null ? MONTHLY_REPORT_STATUS_LABELS['refunded'] : MONTHLY_REPORT_STATUS_LABELS['paid'],
                'amount'    => (float) $sale['amount'],
                'customer'  => '',
                'recipient' => '',
            ];
        }
    } catch (PDOException $e) {
        // No sumup_sales table yet (migration not run): nothing to add.
    }

    // Lines of the site's own (site-extensions 'report_rows').
    if (!function_exists('site_report_rows')) {
        require_once dirname(__DIR__) . '/site_extensions.php';
    }
    $rows = array_merge($rows, site_report_rows($year, $month));

    usort($rows, static fn(array $x, array $y) => strcmp($x['date'], $y['date']));
    return $rows;
}

/** What a report's rows add up to as money actually received: paid rows only. */
function monthly_report_paid_total(array $rows): float
{
    $sum = 0.0;
    foreach ($rows as $r) {
        if (($r['status'] ?? '') === MONTHLY_REPORT_STATUS_LABELS['paid']) $sum += (float) $r['amount'];
    }
    return round($sum, 2);
}

/** How many orders/sales the rows are (a purchase with a donation is two rows of one order). */
function monthly_report_order_count(array $rows): int
{
    return count(array_unique(array_map(static fn($r) => $r['number'], $rows)));
}

/**
 * A UTF-8 BOM CSV of report rows, in Bulgarian, for the accountant.
 *
 * @param array<string, list<array>> $sites site name => its rows
 * @param bool $by_site add a "Сайт" column and a paid total per site (a combined report)
 */
function monthly_report_csv(array $sites, bool $by_site): string
{
    $buf = fopen('php://temp', 'r+');
    if ($buf === false) {
        throw new \RuntimeException('Failed to open temporary stream for CSV generation.');
    }
    $header = ['Дата', 'Номер на поръчка', 'Вид', 'Статус на плащане', 'Сума (EUR)', 'Име на клиент'];
    if ($by_site) $header[] = 'Сайт';
    csv_row($buf, $header);

    $any = false;
    foreach ($sites as $site => $rows) {
        foreach ($rows as $r) {
            $any  = true;
            $line = [
                csv_text($r['date']),
                csv_text($r['number']),
                csv_text($r['label']),
                csv_text($r['status']),
                csv_amount((float) $r['amount']),
                csv_text($r['customer']),
            ];
            if ($by_site) $line[] = csv_text((string) $site);
            csv_row($buf, $line);
        }
    }

    // Totals: money actually received (paid rows), per site and overall.
    if ($any) {
        csv_row($buf, []);
        $all = [];
        foreach ($sites as $site => $rows) {
            $all = array_merge($all, $rows);
            if ($by_site) {
                csv_row($buf, ['', '', csv_text("Общо платено — $site"), '', csv_amount(monthly_report_paid_total($rows)), '']);
            }
        }
        csv_row($buf, ['', '', 'Общо платено', '', csv_amount(monthly_report_paid_total($all)), '']);
    }

    rewind($buf);
    $csv = stream_get_contents($buf);
    fclose($buf);

    return "\xEF\xBB\xBF" . $csv;
}

/**
 * The rows of every site in a month's report: this site first, then each site
 * that sent its month here (includes/reports/shared_report.php).
 *
 * @return array<string, list<array>> site name => rows
 */
function monthly_report_all_sites(int $year, int $month): array
{
    $sites = [monthly_report_site_name() => monthly_report_rows($year, $month)];
    if (!function_exists('shared_report_parts')) {
        require_once __DIR__ . '/shared_report.php';
    }
    foreach (shared_report_parts(get_pdo(), $year, $month) as $client => $part) {
        $sites[$client] = $part['rows'];
    }
    return $sites;
}

/**
 * Generate a UTF-8 BOM CSV of paid/refunded orders and card-reader sales for a
 * given month, in Bulgarian, for the accountant. Each order is broken into
 * accounting line rows: donations are their own line (per recipient when a site
 * has several), including a donation added on top of a purchase in the same
 * order, and an issued-but-unpaid invoice is marked as such. On a site other
 * sites send their month to, their rows are in it too, with a "Сайт" column.
 *
 * @param int $year  Four-digit year (e.g. 2026)
 * @param int $month Month number 1–12
 * @return string    CSV string with UTF-8 BOM prepended (ready to output or write to file)
 */
function generate_monthly_orders_csv(int $year, int $month): string
{
    $sites = monthly_report_all_sites($year, $month);
    return monthly_report_csv($sites, shared_report_is_home() || count($sites) > 1);
}

/**
 * Return email attachment descriptors for signed donation certs and issued
 * invoices whose generated_at falls in the given month.
 *
 * Each entry: ['path' => absolute_path, 'name' => filename_for_email]
 * Files missing from disk are skipped with an error_log warning.
 *
 * @param int    $year
 * @param int    $month
 * @param string $site_root  Absolute path to the site root (no trailing slash)
 * @return array<int, array{path: string, name: string}>
 */
function get_monthly_document_attachments(int $year, int $month, string $site_root): array
{
    $pdo   = get_pdo();
    $start = sprintf('%04d-%02d-01 00:00:00', $year, $month);
    $end   = date('Y-m-t 23:59:59', mktime(0, 0, 0, $month, 1, $year));

    $stmt = $pdo->prepare(
        "SELECT type, file_path
           FROM documents
          WHERE type IN ('donation_cert', 'invoice', 'credit_note')
            AND (type != 'donation_cert' OR signed_at IS NOT NULL)
            AND generated_at >= ?
            AND generated_at <= ?
          ORDER BY type, generated_at ASC"
    );
    $stmt->execute([$start, $end]);

    $attachments = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $doc) {
        $full = $site_root . '/' . ltrim($doc['file_path'], '/');
        if (!file_exists($full)) {
            error_log("[monthly-report] Missing document file: {$full}");
            continue;
        }
        $attachments[] = ['path' => $full, 'name' => basename($full)];
    }
    return $attachments;
}
