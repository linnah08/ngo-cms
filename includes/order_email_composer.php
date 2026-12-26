<?php
/**
 * "Имейл до клиента" — an admin writes to the buyer of an order from the order
 * page (admin/order-view.php) or the pledge page (admin/pledge-view.php).
 *
 * The "Готов шаблон" picker fills in a ready-made message (admin_message_presets(),
 * editable under Съдържание → Имейл шаблони) in the buyer's language; the admin
 * can change the text before sending. Every message goes out through
 * send_order_mail(), so it lands in the order's email history next to the
 * automatic emails.
 *
 * The card itself is admin/includes/order-email-composer.php.
 */
require_once __DIR__ . '/email-templates.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/payment/unpaid_orders.php';

/** Picker value that only fills in a greeting, for a message written from scratch. */
const ORDER_EMAIL_BLANK = 'blank';

/**
 * Picker value for the automatic "payment didn't go through" email, sent by hand:
 * the same editable text (Имейл шаблони → Неуспешно плащане…) and "Опитай отново" button.
 */
const ORDER_EMAIL_PAYMENT_FAILED = 'payment-failed';

/**
 * Documents the admin can attach to the email, with the label shown next to the
 * checkbox and the start of the attachment's file name. Receipts are left out on
 * purpose; a donation certificate is offered only once it is signed.
 */
const ORDER_EMAIL_DOC_TYPES = [
    'invoice'       => ['label' => 'Фактура',               'file' => 'invoice'],
    'credit_note'   => ['label' => 'Кредитно известие',     'file' => 'credit-note'],
    'donation_cert' => ['label' => 'Сертификат за дарение', 'file' => 'certificate'],
];

/** Note on a ready-made message that needs a document the order doesn't have yet. */
const ORDER_EMAIL_DOC_NOTES = [
    'invoice' => 'само след издадена фактура',
];

/**
 * The order's documents that can go with the email, oldest first. A document
 * whose PDF is missing on the server is listed with available=false and a note,
 * so the admin sees why it can't be ticked.
 *
 * @return list<array{id:int,type:string,label:string,formatted_number:string,date:string,path:string,name:string,available:bool,note:string}>
 */
function order_email_documents(PDO $pdo, int $order_id, ?string $root = null): array
{
    if ($order_id <= 0) return [];
    $root ??= (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    $types = array_keys(ORDER_EMAIL_DOC_TYPES);
    $sql   = (
        'SELECT id, type, formatted_number, file_path, generated_at, signed_at FROM documents
          WHERE order_id = ? AND type IN (' . implode(',', array_fill(0, count($types), '?')) . ')
          ORDER BY generated_at, id'
    );
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$order_id], $types));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('order_email_documents order=' . $order_id . ': ' . $e->getMessage());
        return [];
    }

    $docs = [];
    foreach ($rows as $row) {
        if ($row['type'] === 'donation_cert' && empty($row['signed_at'])) continue;
        $meta = ORDER_EMAIL_DOC_TYPES[$row['type']];
        $no   = (string)$row['formatted_number'];
        $rel  = ltrim((string)$row['file_path'], '/');
        $path = rtrim($root, '/') . '/' . $rel;
        // nosemgrep: tainted-filename — file_path comes from DB rows the server wrote; existence check only
        $ok   = $rel !== '' && !str_contains($rel, '..') && is_file($path);
        $time = strtotime((string)$row['generated_at']);
        $docs[] = [
            'id'               => (int)$row['id'],
            'type'             => $row['type'],
            'label'            => $meta['label'],
            'formatted_number' => $no,
            'date'             => $time ? date('d.m.Y', $time) : '',
            'path'             => $path,
            'name'             => $meta['file'] . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $no) . '.pdf',
            'available'        => $ok,
            'note'             => $ok ? '' : 'файлът липсва — генерирайте го отново',
        ];
    }
    return $docs;
}

/**
 * The attachment and typed-address fields of the composer form, read safely from $_POST.
 *
 * @return array{doc_ids:list<int>,new_email:string}
 */
function order_email_post_opts(array $post): array
{
    $ids = is_array($post['attach_docs'] ?? null) ? $post['attach_docs'] : [];
    $ids = array_values(array_unique(array_filter(array_map(
        static fn($v) => is_scalar($v) ? (int)$v : 0, $ids), static fn(int $v) => $v > 0)));
    $email = is_string($post['customer_email_new'] ?? null) ? trim($post['customer_email_new']) : '';
    return ['doc_ids' => $ids, 'new_email' => mb_substr($email, 0, 150)];
}

/** Language the buyer gets their email in. */
function order_email_lang(array $order): string
{
    return ($order['lang'] ?? 'bg') === 'en' ? 'en' : 'bg';
}

/**
 * The choices in the "Готов шаблон" picker for this order, in display order,
 * already filled in with the order's details in the buyer's language.
 *
 * A choice with available=false is shown greyed out with its `note`, has no
 * text, and is never accepted by order_email_send().
 *
 * @return array<string,array{label:string,available:bool,note:string,subject:string,body:string}>
 */
function order_email_choices(array $order, array $docs = []): array
{
    $doc_ready = [];
    foreach ($docs as $d) {
        if (!empty($d['available'])) $doc_ready[$d['type']] = true;
    }
    $lang = order_email_lang($order);
    $type = (string)($order['type'] ?? '');
    $vars = email_tpl_order_vars($order);

    // Messages that ask the buyer to pay only make sense for an online payment,
    // and can only be sent while that payment can still be made.
    $pays_online = isset(UNPAID_AFTER_MINUTES[$order['payment_method'] ?? '']);
    $can_retry   = order_can_retry_payment($order);
    $unpayable   = ['available' => false, 'note' => 'само за неплатени поръчки', 'subject' => '', 'body' => ''];

    $choices = [];
    foreach (admin_message_presets() as $key => $meta) {
        if (!in_array($type, $meta['types'], true)) continue;
        $button = !empty($meta['retry_button']);
        if ($button && !$pays_online) continue;
        if ($button && !$can_retry) {
            $choices[$key] = ['label' => $meta['label']] + $unpayable;
            continue;
        }
        // A message that sends a document is offered once that document is issued.
        $needs = $meta['needs_doc'] ?? '';
        if ($needs !== '' && empty($doc_ready[$needs])) {
            $choices[$key] = ['label' => $meta['label'], 'available' => false,
                              'note' => ORDER_EMAIL_DOC_NOTES[$needs] ?? 'само след издаден документ',
                              'subject' => '', 'body' => ''];
            continue;
        }
        $t = email_tpl_get($key, $lang, $vars);
        $choices[$key] = [
            'label'     => $meta['label'],
            'available' => true,
            'note'      => '',
            'subject'   => $t['subject'],
            'body'      => trim($t['intro'] . "\n" . ($button ? payment_retry_button_html($order) . "\n" : '') . $t['outro']),
        ];
    }

    // The automatic "payment didn't go through" email, for the orders the cron sends it for
    // (shop orders and donations paid online) — donation wording for a donation.
    if ($pays_online && in_array($type, UNPAID_ORDER_TYPES, true)) {
        $label = 'Плащането не е минало (с бутон „Опитай отново“)';
        if ($can_retry) {
            $t = email_tpl_get(payment_failed_template_key($order), $lang, $vars + [
                'cancel_date' => unpaid_cancel_deadline($order),
                'cancel_days' => unpaid_cancel_days(),
            ]);
            $choices[ORDER_EMAIL_PAYMENT_FAILED] = [
                'label'     => $label,
                'available' => true,
                'note'      => '',
                'subject'   => $t['subject'],
                'body'      => trim($t['intro'] . "\n" . payment_retry_button_html($order) . "\n" . $t['outro']),
            ];
        } else {
            $choices[ORDER_EMAIL_PAYMENT_FAILED] = ['label' => $label] + $unpayable;
        }
    }

    $choices[ORDER_EMAIL_BLANK] = [
        'label'     => 'Празно (само поздрав)',
        'available' => true,
        'note'      => '',
        'subject'   => '',
        'body'      => '<p>' . ($lang === 'en' ? 'Hello ' : h(t_or('email.greeting', 'Здравейте', 'Hello', 'bg')) . ', ')
                     . htmlspecialchars($vars['customer_name'], ENT_QUOTES, 'UTF-8') . ',</p><p></p>',
    ];
    return $choices;
}

/**
 * Send the admin's message to the buyer and record it in the order's email history.
 *
 * $preset is the picker value the message started from; anything the picker
 * does not offer for this order is ignored (the message is then a plain
 * "Ръчно съобщение").
 *
 * @param callable|null $mailer fn(int $order_id, string $to, string $subject, string $html, array $opts): bool
 *                              — defaults to send_order_mail()
 * @param array{doc_ids?:array,new_email?:string,root?:?string} $opts
 *        doc_ids   — documents to attach (order_email_documents() ids). Any id that is not one
 *                    of this order's available documents refuses the whole send.
 *        new_email — the address the admin typed for an order that has none; it is saved on
 *                    the order. Ignored when the order already has a valid address.
 *        root      — site root the document paths are relative to (tests).
 * @return array{ok:bool,error:string,recipient:string,template_key:string}
 */
function order_email_send(PDO $pdo, int $order_id, array $order, string $subject, string $body, string $preset, ?callable $mailer = null, array $opts = []): array
{
    $recipient = trim((string)($order['customer_email'] ?? ''));
    $subject   = trim(str_replace(["\r", "\n"], ' ', $subject));
    $body      = trim($body);
    $fail      = fn(string $error): array => ['ok' => false, 'error' => $error, 'recipient' => $recipient, 'template_key' => ''];

    if ($order_id <= 0) {
        return $fail('Поръчката не е намерена.');
    }
    $new_email = '';
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $typed = trim((string)($opts['new_email'] ?? ''));
        if ($typed === '') {
            return $fail('Поръчката няма имейл адрес. Въведете имейла на клиента.');
        }
        if (!filter_var($typed, FILTER_VALIDATE_EMAIL) || mb_strlen($typed) > 150) {
            return $fail('Въведете валиден имейл адрес на клиента.');
        }
        $recipient = $new_email = $typed;
    }
    if ($subject === '') {
        return $fail('Въведете тема на имейла.');
    }
    // TinyMCE's "empty" editor is still markup (<p>&nbsp;</p>), so look at the visible text.
    $visible = preg_replace('/[\s\x{00A0}]+/u', '', html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
    if ($visible === '' && !str_contains($body, '<img')) {
        return $fail('Въведете съобщение.');
    }

    // Documents to attach: only this order's own, sendable documents — never trust the posted ids.
    $docs     = order_email_documents($pdo, $order_id, $opts['root'] ?? null);
    $docs_by  = array_column($docs, null, 'id');
    $attach   = [];
    $attached = [];
    foreach (array_unique(array_map('intval', (array)($opts['doc_ids'] ?? []))) as $doc_id) {
        $d = $docs_by[$doc_id] ?? null;
        if ($d === null) {
            return $fail('Един от избраните документи не може да бъде изпратен. Презаредете страницата и опитайте отново.');
        }
        if (!$d['available']) {
            return $fail($d['label'] . ' № ' . $d['formatted_number'] . ': файлът липсва — генерирайте го отново и тогава изпратете имейла.');
        }
        $attach[]   = ['path' => $d['path'], 'name' => $d['name']];
        $attached[] = $doc_id;
    }

    // An address typed for an order that had none is kept on the order from now on.
    if ($new_email !== '') {
        $pdo->prepare("UPDATE orders SET customer_email = ?, updated_at = ? WHERE id = ? AND (customer_email IS NULL OR customer_email = '' OR customer_email NOT LIKE '%@%')")
            ->execute([$new_email, date('Y-m-d H:i:s'), $order_id]);
        $order['customer_email'] = $new_email;
    }

    $choices = order_email_choices($order, $docs);
    if (!isset($choices[$preset]) || !$choices[$preset]['available']) {
        $preset = '';
    }
    $template_key = ($preset === '' || $preset === ORDER_EMAIL_BLANK) ? 'admin-message' : $preset;

    $html   = render_email('admin-message', ['order' => $order, 'message_html' => $body]);
    $mailer ??= 'send_order_mail';
    $ok = (bool)$mailer($order_id, $recipient, mb_substr($subject, 0, 255), $html, [
        'template_key' => $template_key,
        'reply_to'     => defined('SITE_EMAIL') ? SITE_EMAIL : '',
        'attachments'  => $attach,
    ]);

    if ($ok && $attached) {
        $pdo->prepare('UPDATE documents SET emailed_at = ? WHERE order_id = ? AND id IN (' . implode(',', array_fill(0, count($attached), '?')) . ')')
            ->execute(array_merge([date('Y-m-d H:i:s'), $order_id], $attached));
    }

    if ($ok && order_email_asks_to_pay($template_key)) {
        // Counts as the "payment didn't go through" email — the cron won't send another.
        $pdo->prepare('UPDATE orders SET payment_failed_email_at = NOW() WHERE id = ? AND payment_failed_email_at IS NULL')
            ->execute([$order_id]);
    }

    if (!$ok) {
        return $fail('Имейлът не беше изпратен. Опитайте отново след малко. Ако пак не стане, може би изпращането на имейли не е настроено (меню „Имейл“) — обърнете се към администратора на сайта.');
    }
    return ['ok' => true, 'error' => '', 'recipient' => $recipient, 'template_key' => $template_key];
}

/** True for a picker choice that asks the buyer to pay (it carries the "Опитай отново" button). */
function order_email_asks_to_pay(string $key): bool
{
    return $key === ORDER_EMAIL_PAYMENT_FAILED || !empty(admin_message_presets()[$key]['retry_button']);
}
