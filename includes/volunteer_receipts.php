<?php
/**
 * Volunteers module — receipt photos.
 *
 * Photos are stored under documents/volunteer_receipts/{year}/ (deny-all
 * .htaccess) with random names and are served only through the admin. After a
 * volunteer sends a report, each photo is read by Claude: date, amount (EUR),
 * the kind of expense, a short description and the receipt number. One photo can hold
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
    if (in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        return '„' . $name . '“ е твърде голяма за изпращане. Снимай бележката отново или изпрати по-малка снимка.';
    }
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

/**
 * $types: the names of the expense types of the row's campaign, when it is
 * known; Claude then picks one of them. Otherwise it names the kind of expense
 * in its own words, and a matching type is picked once the campaign is set.
 */
function volunteer_receipt_system_prompt(array $types = []): string
{
    $kind = $types
        ? 'exactly one of these names, copied as written: ' . implode(', ', array_map(fn($t) => '"' . str_replace('"', '', $t) . '"', $types)) . '; null if none fits'
        : 'one or two plain lower-case Bulgarian words for the kind of expense, e.g. "транспорт", "храна", "такса", "глоба", "лична карта"';
    return <<<TXT
You read photos of Bulgarian shop receipts (касови бележки, системен бон) for a charity's expense records.

Reply with a JSON array only — no other text. One object per receipt visible in the photo:
{"date": "YYYY-MM-DD", "amount": 12.34, "category": "...", "description": "...", "receipt_ref": "..."}

- amount: the receipt's total in euro ("ОБЩА СУМА ЕВРО"), as a number with a dot.
- category: {$kind}.
- description: a few plain Bulgarian words on what was bought, e.g. "БДЖ абонаментна карта, 3 месеца".
- receipt_ref: the receipt's own number if printed, else null.
- Use null for anything you cannot read. Never guess an amount.
- If the photo shows no receipt, reply [].
TXT;
}

/**
 * Turn Claude's reply text into receipts. Null when the reply holds no
 * receipt at all. A receipt whose amount can't be read is kept with amount
 * null, so the admin sees a row to fill in rather than a receipt gone missing.
 *
 * @return ?list<array{date:?string, amount:?float, category:?string, description:string, receipt_ref:?string}>
 */
function volunteer_receipt_parse_response(string $text): ?array
{
    if (!preg_match('/\[.*\]/s', $text, $m)) return null;
    $items = json_decode($m[0], true);
    if (!is_array($items) || !$items) return null;

    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $amount = volunteer_receipt_amount($it['amount'] ?? null);
        $date = is_string($it['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $it['date'])
            && checkdate((int) substr($it['date'], 5, 2), (int) substr($it['date'], 8, 2), (int) substr($it['date'], 0, 4))
            ? $it['date'] : null;
        // Only a hint for picking the campaign's type: the reader's own words, kept short.
        $cat = is_string($it['category'] ?? null) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $it['category'])), 0, 60) : '';
        $ref = $it['receipt_ref'] ?? null;
        $out[] = [
            'date'        => $date,
            'amount'      => $amount,
            'category'    => $cat !== '' ? $cat : null,
            'description' => mb_substr(trim((string) ($it['description'] ?? '')), 0, 255),
            'receipt_ref' => is_scalar($ref) && trim((string) $ref) !== '' ? mb_substr(trim((string) $ref), 0, 100) : null,
        ];
    }
    return $out ?: null;
}

/** A receipt amount in euro: "80,63", "1.234,56", "1 234.56" → float; null if unreadable or implausible. */
function volunteer_receipt_amount(mixed $raw): ?float
{
    if (is_string($raw)) {
        $raw = preg_replace('/[\s\x{00A0}€]/u', '', $raw);
        if (str_contains($raw, ',') && str_contains($raw, '.')) {
            // The later separator is the decimal one.
            $raw = strrpos($raw, ',') > strrpos($raw, '.') ? str_replace(['.', ','], ['', '.'], $raw) : str_replace(',', '', $raw);
        } else {
            $raw = str_replace(',', '.', $raw);
        }
    }
    if (!is_numeric($raw)) return null;
    $v = round((float) $raw, 2);
    return $v > 0 && $v < 100000 ? $v : null;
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

const VOLUNTEER_RECEIPT_MAX_ATTEMPTS = 3;
/** A claim older than this is taken to be a reader that died; the cron may retake it. */
const VOLUNTEER_RECEIPT_CLAIM_MINUTES = 15;

/**
 * Read one expense row's photo and fill it in. Returns the row's read_status
 * afterwards: 'read', 'failed', 'manual' (no Claude key), 'pending' (Claude
 * was busy — the cron job tries again, up to 3 times) or, when another reader
 * holds the row or the admin already filled it in, that row's status untouched.
 *
 * The row is claimed first ('reading'), so the after-submit reader and the
 * cron job never both read one photo; every write checks the claim, so a late
 * answer never overwrites what the admin entered.
 */
function volunteer_receipt_read(PDO $pdo, int $expense_id, ?callable $http = null): string
{
    $current = static function () use ($pdo, $expense_id): string {
        $st = $pdo->prepare('SELECT read_status FROM volunteer_expenses WHERE id = ?');
        $st->execute([$expense_id]);
        return (string) $st->fetchColumn();
    };
    $claim = $pdo->prepare("UPDATE volunteer_expenses SET read_status = 'reading', read_claimed_at = NOW(), read_attempts = read_attempts + 1
                             WHERE id = ? AND (read_status = 'pending'
                                   OR (read_status = 'reading' AND read_claimed_at < NOW() - INTERVAL " . VOLUNTEER_RECEIPT_CLAIM_MINUTES . " MINUTE))");
    $claim->execute([$expense_id]);
    if ($claim->rowCount() < 1) return $current();

    $st = $pdo->prepare('SELECT * FROM volunteer_expenses WHERE id = ?');
    $st->execute([$expense_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $finish = static function (string $status) use ($pdo, $expense_id): string {
        $pdo->prepare("UPDATE volunteer_expenses SET read_status = ?, read_claimed_at = NULL WHERE id = ? AND read_status = 'reading'")
            ->execute([$status, $expense_id]);
        return $status;
    };

    try {
        if (!claude_is_configured()) return $finish('manual');
        $abs   = volunteer_receipt_abs_path((string) $row['photo_path']);
        $image = $abs ? volunteer_receipt_image_for_api($abs) : null;
        if (!$image) return $finish('failed');
        $campaignId = (int) ($row['campaign_id'] ?? 0);
        $typeNames  = $campaignId > 0 ? array_column(campaign_expense_types($pdo, $campaignId), 'label') : [];

        $payload = [
            'model'      => 'claude-haiku-4-5-20251001',
            'max_tokens' => 800,
            'system'     => volunteer_receipt_system_prompt($typeNames),
            'messages'   => [[
                'role'    => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image[0], 'data' => $image[1]]],
                    ['type' => 'text', 'text' => 'Прочети бележките на снимката.'],
                ],
            ]],
        ];
        $body = ($http ?? 'volunteer_receipt_http')($payload);
        if (!is_string($body)) {
            // Claude busy or unreachable: try again later, but not forever.
            return $finish((int) $row['read_attempts'] >= VOLUNTEER_RECEIPT_MAX_ATTEMPTS ? 'failed' : 'pending');
        }
        $text = '';
        $data = json_decode($body, true);
        foreach ((is_array($data) ? ($data['content'] ?? []) : []) as $block) {
            if (($block['type'] ?? '') === 'text') $text .= (string) $block['text'];
        }
        $receipts = volunteer_receipt_parse_response($text);
        if (!$receipts) return $finish('failed');

        $pdo->beginTransaction();
        $upd = $pdo->prepare("UPDATE volunteer_expenses
                                 SET expense_date = ?, amount = ?, category = ?, description = ?, receipt_ref = ?, read_status = ?, read_claimed_at = NULL
                               WHERE id = ? AND read_status = 'reading'");
        // Another receipt on the same photo: a row of its own, paid from the same place.
        $ins = $pdo->prepare('INSERT INTO volunteer_expenses
                                (report_id, photo_path, expense_date, amount, category, description, receipt_ref, read_status, funding_source, campaign_id)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($receipts as $i => $r) {
            $vals = [$r['date'], $r['amount'], $r['category'], $r['description'], $r['receipt_ref'], $r['amount'] === null ? 'failed' : 'read'];
            if ($i === 0) {
                $upd->execute([...$vals, $expense_id]);
                if ($upd->rowCount() < 1) { $pdo->rollBack(); return $current(); }   // the admin got there first
            } else {
                $ins->execute([(int) $row['report_id'], (string) $row['photo_path'], ...$vals, $row['funding_source'], $row['campaign_id']]);
            }
        }
        $pdo->commit();
        if ($campaignId > 0) volunteer_expenses_match_types($pdo, $campaignId, (int) $row['report_id']);
        return $receipts[0]['amount'] === null ? 'failed' : 'read';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('volunteer receipt ' . $expense_id . ': ' . $e->getMessage());
        return $finish('failed');
    }
}

/** Read up to $max rows still waiting, or whose reader died (the cron job). Returns how many were tried. */
function volunteer_receipts_read_pending(PDO $pdo, int $max = 20, ?callable $http = null): int
{
    $ids = $pdo->query("SELECT id FROM volunteer_expenses
                         WHERE read_status = 'pending'
                            OR (read_status = 'reading' AND read_claimed_at < NOW() - INTERVAL " . VOLUNTEER_RECEIPT_CLAIM_MINUTES . " MINUTE)
                         ORDER BY id LIMIT " . max(1, $max))
               ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        try {
            volunteer_receipt_read($pdo, (int) $id, $http);
        } catch (Throwable $e) {
            error_log('volunteer receipts cron, row ' . $id . ': ' . $e->getMessage());
        }
    }
    return count($ids);
}
