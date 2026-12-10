<?php
/**
 * Correcting the donor's name on a donation certificate — also one that is
 * already signed. Used by admin/order-view.php and admin/pledge-view.php.
 *
 * The name is corrected where it lives (the order, and the campaign pledge for a
 * pledge), so the certificate and everything else agree. The certificate is then
 * issued again with the same number and has to be signed again; signing emails it
 * to the donor as usual. The change is written into the order's internal notes.
 */

require_once __DIR__ . '/documents/issue_document.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/signer.php';

/** Longest name the order table holds (orders.customer_name). */
const DONATION_CERT_NAME_MAX = 150;

/** Whether the certificate names a company rather than a person. */
function donation_cert_is_company(array $order): bool
{
    $inv = json_decode((string) ($order['invoice_data'] ?? ''), true);
    return is_array($inv) && ($inv['donor_type'] ?? '') === 'company' && !empty($inv['company_name']);
}

/** The name the certificate shows — the same rule DonationCertGenerator uses. */
function donation_cert_donor_name(array $order): string
{
    if (donation_cert_is_company($order)) {
        $inv = json_decode((string) $order['invoice_data'], true);
        return (string) $inv['company_name'];
    }
    return (string) ($order['customer_name'] ?? '');
}

/** A name as typed, tidied: no control characters, single spaces, no edges. */
function donation_cert_clean_name(string $raw): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw) ?? '';
    return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
}

/**
 * Correct the donor's name and issue the certificate again with the same number.
 * Returns '' when done, or a plain-language reason it wasn't.
 */
function donation_cert_correct_name(PDO $pdo, int $order_id, string $raw_name, string $by): string
{
    $new = donation_cert_clean_name($raw_name);
    if ($new === '') return 'Попълнете новото име.';
    if (mb_strlen($new) > DONATION_CERT_NAME_MAX) return 'Името е твърде дълго (най-много ' . DONATION_CERT_NAME_MAX . ' знака).';

    $o = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $o->execute([$order_id]);
    $order = $o->fetch();
    if (!$order) return 'Поръчката не е намерена.';

    $d = $pdo->prepare("SELECT id FROM documents WHERE order_id = ? AND type = 'donation_cert'");
    $d->execute([$order_id]);
    if (!$d->fetchColumn()) return 'Няма сертификат, на който да се поправи името.';

    $items = json_decode((string) ($order['items'] ?? '[]'), true);
    if (!is_array($items)) return 'Данните за поръчката са повредени — сертификатът не може да бъде генериран отново.';

    $old = donation_cert_donor_name($order);
    if ($new === $old) return 'Новото име е същото като сегашното.';

    $note = date('d.m.Y H:i') . ' — ' . ($by !== '' ? $by : 'администратор')
          . ' поправи името в сертификата за дарение: „' . $old . '“ → „' . $new . '“.';

    $pdo->beginTransaction();
    try {
        if (donation_cert_is_company($order)) {
            $inv = json_decode((string) $order['invoice_data'], true);
            $inv['company_name'] = $new;
            $pdo->prepare('UPDATE orders SET invoice_data = ? WHERE id = ?')
                ->execute([json_encode($inv, JSON_UNESCAPED_UNICODE), $order_id]);
        } else {
            $pdo->prepare('UPDATE orders SET customer_name = ? WHERE id = ?')->execute([$new, $order_id]);
            if ($order['type'] === 'pledge') {
                $pdo->prepare('UPDATE campaign_pledges SET name = ? WHERE pledge_number = ?')
                    ->execute([$new, $order['order_number']]);
            }
        }
        $notes = trim((string) ($order['notes'] ?? ''));
        $pdo->prepare('UPDATE orders SET notes = ? WHERE id = ?')
            ->execute([($notes !== '' ? $notes . "\n" : '') . $note, $order_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        _om_log('ERROR', 'donation_cert_correct_name: order ' . $order_id . ': ' . $e->getMessage());
        return 'Името не беше запазено. Опитайте отново.';
    }

    $o->execute([$order_id]);
    $order = $o->fetch();

    try {
        // Same number; the signature is cleared, so it has to be signed again.
        $issued = document_issue($pdo, $order, $items, 'donation_cert');
    } catch (DocumentIssueError $e) {
        return 'Името е запазено, но сертификатът не беше генериран отново (' . $e->getMessage() . '). Натиснете „Генерирай отново“.';
    }

    if (($signer_email = cert_sign_notify_email()) !== null) {
        send_mail(
            $signer_email,
            admin_mail_subject('Сертификат за дарение #' . $issued['formatted_number'] . ' — нужен подпис'),
            render_email('cert-needs-signature', [
                'order'    => $order,
                'document' => ['formatted_number' => $issued['formatted_number']],
                'order_id' => $order_id,
            ])
        );
    }
    return '';
}
