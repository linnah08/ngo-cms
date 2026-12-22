<?php
/**
 * Donations that reached a campaign by bank transfer, typed in by an admin
 * (Admin → Кампании → a campaign → „Дарения по банков път“).
 *
 * Each one is an ordinary paid donation order (type 'donation', payment_method
 * 'bank_transfer', campaign_id set), so it counts in campaign_raised(), the
 * order list and the donation-certificate flow with no special cases. What
 * marks it as typed in by hand is invoice_data.manual_entry = true: the donor
 * gets no email from the site for it (not even with a signed certificate), and
 * an admin may delete it again while it has no certificate.
 */

require_once __DIR__ . '/campaigns.php';
require_once __DIR__ . '/organisation.php';   // ЕИК checks

const BANK_DONATION_MAX_EUR  = 1000000;
const BANK_DONATION_NOTE_MAX = 500;
const BANK_DONATION_PUBLIC_NAME_MAX = 100;

/** Whether this order is a donation an admin typed in by hand. */
function order_is_manual_donation(array $order): bool
{
    if (($order['type'] ?? '') !== 'donation') return false;
    $inv = json_decode((string) ($order['invoice_data'] ?? ''), true);
    return is_array($inv) && !empty($inv['manual_entry']);
}

/**
 * Read and check the form. Returns ['data' => [...], 'errors' => [field => message]].
 * Messages are plain Bulgarian, one per field, for the persistent error box.
 */
function campaign_bank_donation_parse(array $post, ?string $today = null): array
{
    $today  = $today ?? date('Y-m-d');
    $name   = trim((string) ($post['bd_name'] ?? ''));
    $amount = str_replace([' ', ','], ['', '.'], trim((string) ($post['bd_amount'] ?? '')));
    $date   = trim((string) ($post['bd_date'] ?? ''));
    $email  = trim((string) ($post['bd_email'] ?? ''));
    $note   = trim((string) ($post['bd_note'] ?? ''));
    $type   = ($post['bd_donor_type'] ?? '') === 'company' ? 'company' : 'individual';
    $eik    = trim((string) ($post['bd_eik'] ?? ''));
    $mol    = trim((string) ($post['bd_mol'] ?? ''));
    $public = trim((string) preg_replace('/\s+/u', ' ', (string) ($post['bd_public_name'] ?? '')));
    $errors = [];

    if ($name === '') {
        $errors['bd_name'] = $type === 'company' ? 'Напишете името на фирмата.' : 'Напишете името на дарителя.';
    } elseif (mb_strlen($name) > 150) {
        $errors['bd_name'] = 'Името е твърде дълго (най-много 150 знака).';
    }

    if ($amount === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
        $errors['bd_amount'] = 'Напишете сумата в евро, например 50 или 25,50.';
    } elseif ((float) $amount <= 0) {
        $errors['bd_amount'] = 'Сумата трябва да е по-голяма от нула.';
    } elseif ((float) $amount > BANK_DONATION_MAX_EUR) {
        $errors['bd_amount'] = 'Сумата изглежда твърде голяма — проверете я.';
    }

    if (!campaign_valid_date($date)) {
        $errors['bd_date'] = 'Изберете датата на превода.';
    } elseif ($date > $today) {
        $errors['bd_date'] = 'Датата на превода не може да е в бъдещето.';
    }

    if ($email !== '' && (mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
        $errors['bd_email'] = 'Имейлът не изглежда правилен. Можете и да го оставите празен.';
    }

    if ($type === 'company') {
        if ($eik === '') {
            $errors['bd_eik'] = 'Напишете ЕИК / БУЛСТАТ на фирмата — той се отпечатва на сертификата.';
        } elseif (($why = org_eik_error($eik)) !== null) {
            $errors['bd_eik'] = $why;
        } else {
            $eik = org_eik_normalize($eik);
        }
        if (mb_strlen($mol) > 150) $errors['bd_mol'] = 'Името на МОЛ е твърде дълго (най-много 150 знака).';
    } else {
        $eik = $mol = '';
    }

    if (mb_strlen($note) > BANK_DONATION_NOTE_MAX) {
        $errors['bd_note'] = 'Бележката е твърде дълга (най-много ' . BANK_DONATION_NOTE_MAX . ' знака).';
    }

    if (mb_strlen($public) > BANK_DONATION_PUBLIC_NAME_MAX) {
        $errors['bd_public_name'] = 'Името за сайта е твърде дълго (най-много ' . BANK_DONATION_PUBLIC_NAME_MAX . ' знака).';
    }

    return [
        'data' => [
            'name'   => $name,
            'amount' => $amount,
            'date'   => $date,
            'email'  => $email,
            'note'   => $note,
            'type'   => $type,
            'eik'    => $eik,
            'mol'    => $mol,
            'public_name' => $public,
            'cert'   => !empty($post['bd_cert']),
        ],
        'errors' => $errors,
    ];
}

/**
 * Save one checked donation (from campaign_bank_donation_parse()) as a paid
 * donation order of the campaign. With no certificate wanted, the order is
 * marked „Сертификатът не е нужен“ so it stays off the dashboard's
 * „Дарения без сертификат“ list. Returns the new order id.
 */
function campaign_bank_donation_add(PDO $pdo, int $campaignId, array $d): int
{
    if (!campaign_by_id($campaignId)) {
        throw new InvalidArgumentException('Кампанията не е намерена.');
    }
    $amount = round((float) $d['amount'], 2);
    $when   = $d['date'] . ' 12:00:00';   // the transfer's day; the time is not known

    order_insert($pdo, "
        INSERT INTO orders
          (order_number, type, status, lang, customer_name, customer_email, items,
           subtotal_eur, shipping_eur, total_eur, payment_method, payment_status,
           paid_at, invoice_data, consents, campaign_id, created_at,
           donation_cert_not_needed_at)
        VALUES (?, 'donation', 'confirmed', 'bg', ?, ?, ?, ?, 0, ?, 'bank_transfer', 'paid', ?, ?, ?, ?, ?, ?)
    ", [
        $d['name'],
        $d['email'],
        campaign_bank_donation_items($campaignId, $amount),
        $amount,
        $amount,
        $when,
        json_encode(campaign_bank_donation_invoice_data($d), JSON_UNESCAPED_UNICODE),
        json_encode([], JSON_UNESCAPED_UNICODE),
        $campaignId,
        $when,
        $d['cert'] ? null : date('Y-m-d H:i:s'),
    ]);
    return (int) $pdo->lastInsertId();
}

/**
 * The order's one donation line: for this campaign and its recipient, like a
 * campaign line from the donation form (donation_lines_from_post()).
 */
function campaign_bank_donation_items(int $campaignId, float $amount): string
{
    $c = campaign_by_id($campaignId);
    return (string) json_encode([[
        'type' => 'donation', 'amount_eur' => $amount,
        'recipient' => campaign_recipient($c ?? []), 'campaign_id' => $campaignId,
    ]], JSON_UNESCAPED_UNICODE);
}

/** Donor details as the certificate reads them (DonationCertGenerator), plus the hand-entry marker. */
function campaign_bank_donation_invoice_data(array $d): array
{
    $inv = ['donor_type' => ($d['type'] ?? '') === 'company' ? 'company' : 'individual', 'lang' => 'bg'];
    if ($inv['donor_type'] === 'company') {
        $inv['company_name'] = $d['name'];
        $inv['eik']          = $d['eik'];
        if (($d['mol'] ?? '') !== '') $inv['mol'] = $d['mol'];
    }
    // Shown on the campaign's public page; the donor's own name never is.
    if (($d['public_name'] ?? '') !== '') $inv['public_name'] = (string) $d['public_name'];
    return $inv + ['manual_entry' => true, 'note' => (string) ($d['note'] ?? '')];
}

/**
 * One hand-entered donation of this campaign, as the form shows it, or null
 * when the id is not a hand-entered donation of this campaign. 'cert_number'
 * is set once a certificate exists: then only email, note and the public name may change.
 */
function campaign_bank_donation_get(PDO $pdo, int $campaignId, int $orderId): ?array
{
    $st = $pdo->prepare("
        SELECT o.*, d.formatted_number AS cert_number
          FROM orders o
          LEFT JOIN documents d ON d.order_id = o.id AND d.type = 'donation_cert'
         WHERE o.id = ? AND o.campaign_id = ?
    ");
    $st->execute([$orderId, $campaignId]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o || !order_is_manual_donation($o)) return null;
    $inv = json_decode((string) $o['invoice_data'], true) ?: [];
    $company = ($inv['donor_type'] ?? '') === 'company';
    return [
        'id'          => (int) $o['id'],
        'cert_number' => $o['cert_number'] !== null ? (string) $o['cert_number'] : null,
        'name'        => (string) $o['customer_name'],
        'amount'      => number_format((float) $o['total_eur'], 2, '.', ''),
        'date'        => substr((string) $o['created_at'], 0, 10),
        'email'       => (string) $o['customer_email'],
        'note'        => (string) ($inv['note'] ?? ''),
        'type'        => $company ? 'company' : 'individual',
        'eik'         => $company ? (string) ($inv['eik'] ?? '') : '',
        'mol'         => $company ? (string) ($inv['mol'] ?? '') : '',
        'public_name' => (string) ($inv['public_name'] ?? ''),
        'cert'        => $o['cert_number'] !== null || $o['donation_cert_not_needed_at'] === null,
    ];
}

/**
 * The form as it may be saved for $entry: with a certificate, everything the
 * certificate prints (name, amount, date, donor type, ЕИК, МОЛ) is taken from
 * the saved donation, whatever was posted; only email, note and the public name
 * come from the form.
 */
function campaign_bank_donation_editable_post(array $entry, array $post): array
{
    if ($entry['cert_number'] === null) return $post;
    return [
        'bd_name'       => $entry['name'],
        'bd_amount'     => $entry['amount'],
        'bd_date'       => $entry['date'],
        'bd_donor_type' => $entry['type'],
        'bd_eik'        => $entry['eik'],
        'bd_mol'        => $entry['mol'],
        'bd_email'      => $post['bd_email'] ?? '',
        'bd_note'       => $post['bd_note'] ?? '',
        'bd_public_name' => $post['bd_public_name'] ?? '',
        'bd_cert'       => '1',
    ];
}

/**
 * Save checked changes ($d from campaign_bank_donation_parse() of
 * campaign_bank_donation_editable_post()) to a hand-entered donation. Without a
 * certificate, the „certificate not needed“ mark follows the tick box; the
 * certificate itself is issued by the caller. Returns false when the donation
 * is not a hand-entered one of this campaign.
 */
function campaign_bank_donation_update(PDO $pdo, int $campaignId, int $orderId, array $d): bool
{
    $entry = campaign_bank_donation_get($pdo, $campaignId, $orderId);
    if ($entry === null) return false;
    if ($entry['cert_number'] !== null) {
        $d = ['email' => $d['email'], 'note' => $d['note'], 'public_name' => $d['public_name'], 'cert' => true] + $entry;   // certificate's fields stay
    }

    $st = $pdo->prepare('SELECT invoice_data, donation_cert_not_needed_at FROM orders WHERE id = ?');
    $st->execute([$orderId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $old = json_decode((string) $row['invoice_data'], true) ?: [];
    unset($old['company_name'], $old['eik'], $old['mol']);   // dropped when a company becomes a person
    unset($old['public_name']);                              // dropped when the field is emptied
    $inv = campaign_bank_donation_invoice_data($d) + $old;

    $notNeeded = $entry['cert_number'] !== null ? $row['donation_cert_not_needed_at']
        : ($d['cert'] ? null : ($row['donation_cert_not_needed_at'] ?? date('Y-m-d H:i:s')));

    $amount = round((float) $d['amount'], 2);
    $when   = $d['date'] . ' 12:00:00';
    $pdo->prepare('
        UPDATE orders
           SET customer_name = ?, customer_email = ?, items = ?, subtotal_eur = ?, total_eur = ?,
               paid_at = ?, created_at = ?, invoice_data = ?, donation_cert_not_needed_at = ?
         WHERE id = ? AND campaign_id = ?
    ')->execute([
        $d['name'], $d['email'],
        campaign_bank_donation_items($campaignId, $amount),
        $amount, $amount, $when, $when,
        json_encode($inv, JSON_UNESCAPED_UNICODE),
        $notNeeded,
        $orderId, $campaignId,
    ]);
    return true;
}

/**
 * Issue the donation certificate for a hand-entered donation and tell the
 * signer, the same way „Генерирай сертификат“ on the order page does.
 * Returns null on success, or a plain-language reason it was not made.
 */
function campaign_bank_donation_issue_cert(PDO $pdo, int $orderId): ?string
{
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/documents/issue_document.php';
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/signer.php';
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/mailer.php';

    $st = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $st->execute([$orderId]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order) return 'Дарението не е намерено.';
    $items = json_decode((string) $order['items'], true) ?: [];

    try {
        $issued = document_issue($pdo, $order, $items, 'donation_cert');
    } catch (Throwable $e) {
        error_log('campaign_bank_donation_issue_cert: ' . $e->getMessage());
        return $e instanceof DocumentIssueError ? $e->getMessage() : 'Сертификатът не можа да бъде създаден.';
    }

    if (($signer = cert_sign_notify_email()) !== null) {
        send_mail(
            $signer,
            admin_mail_subject('Сертификат за дарение #' . $issued['formatted_number'] . ' — нужен подпис'),
            render_email('cert-needs-signature', [
                'order'    => $order,
                'document' => ['formatted_number' => $issued['formatted_number']],
                'order_id' => $orderId,
            ])
        );
    }
    return null;
}

/** The hand-entered donations of a campaign, newest transfer first, with their certificate state. */
function campaign_bank_donations(PDO $pdo, int $campaignId): array
{
    $st = $pdo->prepare("
        SELECT o.id, o.order_number, o.customer_name, o.customer_email, o.total_eur,
               o.created_at, o.invoice_data, o.donation_cert_not_needed_at,
               d.formatted_number AS cert_number
          FROM orders o
          LEFT JOIN documents d ON d.order_id = o.id AND d.type = 'donation_cert'
         WHERE o.campaign_id = ? AND o.type = 'donation' AND o.payment_method = 'bank_transfer'
         ORDER BY o.created_at DESC, o.id DESC
    ");
    $st->execute([$campaignId]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!order_is_manual_donation($r + ['type' => 'donation'])) continue;
        $inv = json_decode((string) $r['invoice_data'], true) ?: [];
        $r['note'] = (string) ($inv['note'] ?? '');
        unset($r['invoice_data']);
        $rows[] = $r;
    }
    return $rows;
}

/**
 * Delete a hand-entered donation typed in by mistake. Only one of this
 * campaign, only one an admin typed in, and only while it has no certificate
 * (a certificate number, once given, must stay accounted for). Returns null
 * when deleted, or why not.
 */
function campaign_bank_donation_delete(PDO $pdo, int $campaignId, int $orderId): ?string
{
    $st = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND campaign_id = ?');
    $st->execute([$orderId, $campaignId]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order || !order_is_manual_donation($order)) {
        return 'Това дарение не може да се изтрие оттук.';
    }
    $doc = $pdo->prepare("SELECT COUNT(*) FROM documents WHERE order_id = ?");
    $doc->execute([$orderId]);
    if ((int) $doc->fetchColumn() > 0) {
        return 'Дарението има издаден сертификат, затова не може да се изтрие. Ако сертификатът още не е подписан, изтрийте го първо от страницата на дарението.';
    }
    $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
    return null;
}
