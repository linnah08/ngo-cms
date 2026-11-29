<?php
/**
 * Volunteers module — receipt photos.
 *
 * Photos are stored under documents/volunteer_receipts/{year}/ (deny-all
 * .htaccess) with random names and are served only through the admin. After a
 * volunteer sends a report, each photo is read by Claude: date, amount (EUR),
 * category, a short description and the receipt number. One photo can hold
 * several receipts — the first fills the photo's own row, the others become
 * new rows on the same report. Without a Claude key, rows are 'manual'.
 *
 * Only the photo is sent to Claude — never the volunteer's or the young
 * person's name.
 */

require_once __DIR__ . '/volunteers.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/images.php';
if (!function_exists('claude_is_configured')) {
    require_once __DIR__ . '/ai_keywords.php';
}

const VOLUNTEER_RECEIPT_MAX_BYTES = 10 * 1024 * 1024;
const VOLUNTEER_RECEIPT_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];

/** Null when the uploaded photo is fine, else a plain message naming the file. */
function volunteer_receipt_validate(array $file): ?string
{
    $name = (string) ($file['name'] ?? 'снимката');
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) ($file['tmp_name'] ?? ''))) {
        return '„' . $name . '“ не се качи докрай. Опитай пак.';
    }
    if ((int) ($file['size'] ?? 0) > VOLUNTEER_RECEIPT_MAX_BYTES) {
        return '„' . $name . '“ е по-голяма от 10 MB. Снимай бележката отново или изпрати по-малка снимка.';
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
    if (!isset(VOLUNTEER_RECEIPT_TYPES[$mime])) {
        return '„' . $name . '“ не е снимка във вид, който сайтът приема (JPG, PNG или WebP). Снимай бележката с камерата на телефона.';
    }
    return null;
}

function volunteer_receipts_dir(): string
{
    return dirname(__DIR__) . '/documents/volunteer_receipts';
}

/** Move a validated upload into place; returns its path relative to the site root. */
function volunteer_receipt_store(array $file, int $year): string
{
    $root = volunteer_receipts_dir();
    if (!is_dir($root)) mkdir($root, 0755, true);
    if (!is_file($root . '/.htaccess')) file_put_contents($root . '/.htaccess', "Deny from all\n");
    $dir = $root . '/' . $year;
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
    $ext  = VOLUNTEER_RECEIPT_TYPES[$mime] ?? 'jpg';
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    $tmp  = (string) $file['tmp_name'];
    $ok = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : copy($tmp, $dest);
    if (!$ok) throw new RuntimeException('Снимката не можа да бъде записана.');
    // A phone photo shows sideways once GD touches it unless it is turned upright.
    if ($ext === 'jpg') image_fix_orientation($dest);
    return 'documents/volunteer_receipts/' . $year . '/' . $name;
}

/** Absolute path of a stored receipt, or null for anything outside the receipts folder. */
function volunteer_receipt_abs_path(string $relative): ?string
{
    if (!preg_match('~^documents/volunteer_receipts/\d{4}/[0-9a-f]{32}\.(jpg|png|webp)$~', $relative)) return null;
    $abs = dirname(__DIR__) . '/' . $relative;
    return is_file($abs) ? $abs : null;
}

function volunteer_receipt_system_prompt(): string
{
    $cats = implode(', ', array_keys(VOLUNTEER_CATEGORIES));
    return <<<TXT
You read photos of Bulgarian shop receipts (касови бележки, системен бон) for a charity's expense records.

Reply with a JSON array only — no other text. One object per receipt visible in the photo:
{"date": "YYYY-MM-DD", "amount": 12.34, "category": "...", "description": "...", "receipt_ref": "..."}

- amount: the receipt's total in euro ("ОБЩА СУМА ЕВРО"), as a number with a dot.
- category: one of {$cats}. Public transport, train and bus tickets or passes are "transport"; state or bank fees "fee" or "bank_account".
- description: a few plain Bulgarian words on what was bought, e.g. "БДЖ абонаментна карта, 3 месеца".
- receipt_ref: the receipt's own number if printed, else null.
- Use null for anything you cannot read. Never guess an amount.
- If the photo shows no receipt, reply [].
TXT;
}

/**
 * Turn Claude's reply text into receipts. Null when nothing usable is in it.
 *
 * @return ?list<array{date:?string, amount:?float, category:string, description:string, receipt_ref:?string}>
 */
function volunteer_receipt_parse_response(string $text): ?array
{
    if (!preg_match('/\[.*\]/s', $text, $m)) return null;
    $items = json_decode($m[0], true);
    if (!is_array($items) || !$items) return null;

    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $amount = $it['amount'] ?? null;
        if (is_string($amount)) $amount = str_replace([' ', ','], ['', '.'], $amount);
        if (!is_numeric($amount) || (float) $amount <= 0) continue;
        $date = is_string($it['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $it['date'])
            && checkdate((int) substr($it['date'], 5, 2), (int) substr($it['date'], 8, 2), (int) substr($it['date'], 0, 4))
            ? $it['date'] : null;
        $cat = is_string($it['category'] ?? null) && isset(VOLUNTEER_CATEGORIES[$it['category']]) ? $it['category'] : 'other';
        $ref = $it['receipt_ref'] ?? null;
        $out[] = [
            'date'        => $date,
            'amount'      => round((float) $amount, 2),
            'category'    => $cat,
            'description' => mb_substr(trim((string) ($it['description'] ?? '')), 0, 255),
            'receipt_ref' => is_scalar($ref) && trim((string) $ref) !== '' ? mb_substr(trim((string) $ref), 0, 100) : null,
        ];
    }
    return $out ?: null;
}

/**
 * The photo as Claude takes it: [media_type, base64]. Large photos are scaled
 * down (the API takes up to 5 MB per image); the stored file is never changed.
 *
 * @return ?array{0:string, 1:string}
 */
function volunteer_receipt_image_for_api(string $abs): ?array
{
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($abs);
    if (!isset(VOLUNTEER_RECEIPT_TYPES[$mime])) return null;
    $bytes = (string) file_get_contents($abs);
    if (strlen($bytes) <= 3_500_000 || !function_exists('imagecreatefromstring')) {
        return [$mime, base64_encode($bytes)];
    }
    $img = @imagecreatefromstring($bytes);
    if (!$img) return [$mime, base64_encode($bytes)];
    $w = imagesx($img);
    $h = imagesy($img);
    $scale = min(1, 2000 / max($w, $h));
    $small = imagescale($img, max(1, (int) ($w * $scale)), max(1, (int) ($h * $scale)));
    ob_start();
    imagejpeg($small ?: $img, null, 85);
    return ['image/jpeg', base64_encode((string) ob_get_clean())];
}

/** POST to the Messages API; returns the raw body or null. */
function volunteer_receipt_http(array $payload): ?string
{
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'content-type: application/json',
            'x-api-key: ' . setting_get('claude_api_key'),
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err !== '' || $code !== 200 || !is_string($body)) {
        error_log('volunteer receipts: Claude request failed (' . ($err !== '' ? $err : 'HTTP ' . $code) . ')');
        return null;
    }
    return $body;
}

/**
 * Read one expense row's photo and fill it in. Returns the row's new
 * read_status: 'read', 'failed' or 'manual' (no Claude key).
 */
function volunteer_receipt_read(PDO $pdo, int $expense_id, ?callable $http = null): string
{
    $st = $pdo->prepare('SELECT * FROM volunteer_expenses WHERE id = ?');
    $st->execute([$expense_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 'failed';

    $set = $pdo->prepare('UPDATE volunteer_expenses SET read_status = ? WHERE id = ?');
    if (!claude_is_configured()) {
        $set->execute(['manual', $expense_id]);
        return 'manual';
    }
    $abs   = volunteer_receipt_abs_path((string) $row['photo_path']);
    $image = $abs ? volunteer_receipt_image_for_api($abs) : null;
    if (!$image) {
        $set->execute(['failed', $expense_id]);
        return 'failed';
    }

    $payload = [
        'model'      => 'claude-haiku-4-5-20251001',
        'max_tokens' => 800,
        'system'     => volunteer_receipt_system_prompt(),
        'messages'   => [[
            'role'    => 'user',
            'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image[0], 'data' => $image[1]]],
                ['type' => 'text', 'text' => 'Прочети бележките на снимката.'],
            ],
        ]],
    ];
    $body = ($http ?? 'volunteer_receipt_http')($payload);
    $text = '';
    $data = is_string($body) ? json_decode($body, true) : null;
    foreach ((is_array($data) ? ($data['content'] ?? []) : []) as $block) {
        if (($block['type'] ?? '') === 'text') $text .= (string) $block['text'];
    }
    $receipts = volunteer_receipt_parse_response($text);
    if (!$receipts) {
        $set->execute(['failed', $expense_id]);
        return 'failed';
    }

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("UPDATE volunteer_expenses
                                 SET expense_date = ?, amount = ?, category = ?, description = ?, receipt_ref = ?, read_status = 'read'
                               WHERE id = ? AND read_status = 'pending'");
        $ins = $pdo->prepare("INSERT INTO volunteer_expenses
                                (report_id, photo_path, expense_date, amount, category, description, receipt_ref, read_status)
                              VALUES (?, ?, ?, ?, ?, ?, ?, 'read')");
        foreach ($receipts as $i => $r) {
            $vals = [$r['date'], $r['amount'], $r['category'], $r['description'], $r['receipt_ref']];
            if ($i === 0) $upd->execute([...$vals, $expense_id]);
            else $ins->execute([(int) $row['report_id'], (string) $row['photo_path'], ...$vals]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return 'read';
}

/** Read up to $max rows still waiting (the cron job's retry). Returns how many were tried. */
function volunteer_receipts_read_pending(PDO $pdo, int $max = 20, ?callable $http = null): int
{
    $ids = $pdo->query("SELECT id FROM volunteer_expenses WHERE read_status = 'pending' ORDER BY id LIMIT " . max(1, $max))
               ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) volunteer_receipt_read($pdo, (int) $id, $http);
    return count($ids);
}
