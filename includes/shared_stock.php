<?php
/**
 * Shared stock: some products' stock is kept by another site of the organisation.
 *
 * One site (the "home") keeps the real count in its own products / product_variants
 * rows. Another site lists the items in its own shop too and sells from that one
 * count, over a signed web API — the two sites never touch each other's database,
 * so a break-in on one can't read or change the other's.
 *
 * On the home site, name each site that may sell from its stock, with a long
 * random secret and the items it may see and move:
 *
 *   define('SHARED_STOCK_CLIENTS', [
 *       'oddminds.org' => [
 *           'secret' => '<64 random characters>',
 *           'items'  => ['product_variants:1', 'products:2'],  // the home site's own ids
 *       ],
 *   ]);
 *
 * On the selling site, point its items at the home site's:
 *
 *   define('SHARED_STOCK', [
 *       'url'      => 'https://home.example',  // the home site
 *       'client'   => 'oddminds.org',          // this site's name in SHARED_STOCK_CLIENTS there
 *       'secret'   => '<the same secret>',
 *       'name'     => 'home.example',           // shown in the admin next to the shared items
 *       'products' => [12 => 3],                // this site's product id => the home site's product id
 *       'variants' => [41 => 8],                // this site's variant id => the home site's variant id
 *   ]);
 *
 * When the two sites set an item up differently — a product of its own on one,
 * a variant on the other — name the other kind: 'products' => [2 => ['variant' => 10]]
 * or 'variants' => [41 => ['product' => 3]].
 *
 * Every request is signed with HMAC-SHA256 over the secret, a timestamp and a
 * one-time nonce: the secret never travels, and a captured request can't be
 * replayed or changed. The home site answers only for the items it listed.
 *
 * Every stock change goes through stock_move(). For a shared item it asks the home
 * site to move its count (checked there, so two shops can't sell the same last
 * item) and copies the answer into the local row. Each move carries a reference;
 * the home site records it and never moves stock twice for the same one, so a
 * retry, or a card-reader sale imported twice, takes nothing extra. A move made
 * inside a transaction that is then rolled back is undone on the home site.
 * shared_stock_sync() refreshes the local copies at most once an hour. When the
 * home site can't be reached, the copies keep their last count; nothing is
 * oversold, because every sale still has to be moved on the home site.
 */

require_once __DIR__ . '/error-alerts.php';

const SHARED_STOCK_MIN_SECRET = 32;
const SHARED_STOCK_MAX_SKEW   = 300;   // seconds a signed request may be early or late
const SHARED_STOCK_SYNC_EVERY = 3600;  // seconds between refreshes of the local copies (each sale also refreshes its own item)

// ── Signing (both sides) ──────────────────────────────────────────────────────

/** The signature of one request: what the sender sends, what the home site checks. */
function shared_stock_signature(string $secret, string $client, string $time, string $nonce, string $body): string
{
    return hash_hmac('sha256', $client . "\n" . $time . "\n" . $nonce . "\n" . hash('sha256', $body), $secret);
}

/** A well-formed "products:<id>" / "product_variants:<id>" as [table, id], else null. */
function shared_stock_parse_item(string $item): ?array
{
    if (!preg_match('/^(products|product_variants):([1-9][0-9]{0,9})$/', $item, $m)) return null;
    return [$m[1], (int) $m[2]];
}

// ── The selling site ──────────────────────────────────────────────────────────

/**
 * The SHARED_STOCK setting, checked. Tests set $GLOBALS['_shared_stock_config'].
 *
 * 'products' / 'variants' come back keyed by this site's id, each pointing at
 * ['table' => 'products'|'product_variants', 'id' => the home site's id].
 *
 * @return array{url:string, client:string, secret:string, name:string, products:array<int,array{table:string,id:int}>, variants:array<int,array{table:string,id:int}>}|null
 */
function shared_stock_config(): ?array
{
    $c = $GLOBALS['_shared_stock_config'] ?? (defined('SHARED_STOCK') ? SHARED_STOCK : null);
    if (!is_array($c)) return null;
    if (isset($c['db']) && !isset($c['url'])) {
        error_log('SHARED_STOCK: the "db" setting is no longer supported — set url, client and secret (see includes/shared_stock.php).');
        return null;
    }
    $url = rtrim(trim((string) ($c['url'] ?? '')), '/');
    if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://')) return null;
    $client = trim((string) ($c['client'] ?? ''));
    $secret = (string) ($c['secret'] ?? '');
    if ($client === '' || strlen($secret) < SHARED_STOCK_MIN_SECRET) return null;

    $ids = function ($map, string $same_table): array {
        $out = [];
        foreach ((array) $map as $local => $home) {
            $table = $same_table;
            if (is_array($home)) {
                $table = isset($home['variant']) ? 'product_variants' : 'products';
                $home  = $home['variant'] ?? $home['product'] ?? 0;
            }
            if ((int) $local > 0 && (int) $home > 0) $out[(int) $local] = ['table' => $table, 'id' => (int) $home];
        }
        return $out;
    };
    return [
        'url'      => $url,
        'client'   => $client,
        'secret'   => $secret,
        'name'     => trim((string) ($c['name'] ?? '')) ?: (string) parse_url($url, PHP_URL_HOST),
        'products' => $ids($c['products'] ?? [], 'products'),
        'variants' => $ids($c['variants'] ?? [], 'product_variants'),
    ];
}

/** The home site's item ("products:3") a local item points at, or null for an item of this site's own. */
function _shared_stock_target(int $product_id, ?int $variant_id): ?string
{
    $c = shared_stock_config();
    if (!$c) return null;
    $home = $variant_id ? ($c['variants'][$variant_id] ?? null) : ($c['products'][$product_id] ?? null);
    return $home ? $home['table'] . ':' . $home['id'] : null;
}

/** Is this item's stock kept by the other site? */
function shared_stock_is_shared(int $product_id, ?int $variant_id = null): bool
{
    return _shared_stock_target($product_id, $variant_id) !== null;
}

/**
 * One signed request to the home site; its JSON answer, or a RuntimeException.
 * Tests set $GLOBALS['_shared_stock_transport'] =
 *   fn(string $url, array $headers, string $body): array{status:int, json:?array, error?:string}.
 */
function shared_stock_request(string $action, array $body): array
{
    $c = shared_stock_config();
    if (!$c) throw new RuntimeException('SHARED_STOCK is not set up');
    $raw   = json_encode(['action' => $action] + $body, JSON_UNESCAPED_UNICODE);
    $time  = (string) time();
    $nonce = bin2hex(random_bytes(16));
    $headers = [
        'X-Stock-Client'    => $c['client'],
        'X-Stock-Time'      => $time,
        'X-Stock-Nonce'     => $nonce,
        'X-Stock-Signature' => shared_stock_signature($c['secret'], $c['client'], $time, $nonce, $raw),
    ];
    $send = $GLOBALS['_shared_stock_transport'] ?? '_shared_stock_http_post';
    try {
        $r = $send($c['url'] . '/api/shared-stock.php', $headers, $raw);
    } catch (Throwable $e) {
        $r = ['status' => 0, 'json' => null, 'error' => $e->getMessage()];
    }
    if (($r['status'] ?? 0) !== 200 || !is_array($r['json'] ?? null)) {
        throw new RuntimeException($c['url'] . " $action → HTTP " . ($r['status'] ?? 0)
            . (!empty($r['error']) ? ' ' . $r['error'] : '') . (isset($r['json']['error']) ? ' ' . $r['json']['error'] : ''));
    }
    return $r['json'];
}

/** @return array{status:int, json:?array, error:string} */
function _shared_stock_http_post(string $url, array $headers, string $body): array
{
    $h = ['Content-Type: application/json', 'Accept: application/json'];
    foreach ($headers as $k => $v) $h[] = "$k: $v";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER     => $h,
    ]);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = $raw === false ? curl_error($ch) : '';
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'error' => $error];
}

/**
 * Move an item's stock by $delta (positive adds, negative takes).
 *
 *   'free'  — no limit: returns, corrections, pre-orders (whose stock may go below zero)
 *   'guard' — only when there's enough; otherwise nothing changes and false comes back
 *   'floor' — stops at zero: a sale that already happened elsewhere, e.g. at a stall
 *
 * $reason ('sumup', 'order', …) and $ref name the move on the home site. A $ref
 * the home site already has moves nothing again — give one wherever the same
 * move may be tried twice. Without one, a random ref is used.
 *
 * For a shared item, false also means the home site couldn't be reached —
 * nothing changed, and the admin gets an error alert.
 */
function stock_move(PDO $pdo, int $product_id, ?int $variant_id, int $delta, string $mode = 'free', string $reason = '', string $ref = ''): bool
{
    if ($delta === 0) return true;
    $variant_id = $variant_id ?: null;

    $item = _shared_stock_target($product_id, $variant_id);
    if (!$item) {
        $set   = $mode === 'floor' ? 'stock = GREATEST(stock + ?, 0)' : 'stock = stock + ?';
        $guard = $mode === 'guard' && $delta < 0;
        $sql  = $variant_id ? "UPDATE product_variants SET $set WHERE id = ? AND product_id = ?" : "UPDATE products SET $set WHERE id = ?";
        $args = $variant_id ? [$delta, $variant_id, $product_id] : [$delta, $product_id];
        if ($guard) { $sql .= ' AND stock >= ?'; $args[] = -$delta; }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        return !$guard || $stmt->rowCount() > 0;
    }

    $ref = $ref !== '' ? $ref : 'auto:' . bin2hex(random_bytes(12));
    try {
        $r = shared_stock_request('move', ['item' => $item, 'delta' => $delta, 'mode' => $mode, 'reason' => $reason, 'ref' => $ref]);
    } catch (Throwable $e) {
        _shared_stock_unreachable($e, 'could not be reached, so a stock change for one of its products did not go through.');
        return false;
    }
    if (!empty($r['moved']) && empty($r['again']) && $pdo->inTransaction()) {
        _shared_stock_pending($pdo, $ref);
    }
    if (isset($r['stock'])) _shared_stock_copy($pdo, $product_id, $variant_id, (int) $r['stock']);
    return !empty($r['moved']);
}

/** Write the home site's count into one shared item's local row. */
function _shared_stock_copy(PDO $pdo, int $product_id, ?int $variant_id, int $stock): void
{
    if ($variant_id) {
        $pdo->prepare('UPDATE product_variants SET stock = ? WHERE id = ? AND product_id = ?')->execute([$stock, $variant_id, $product_id]);
    } else {
        $pdo->prepare('UPDATE products SET stock = ? WHERE id = ?')->execute([$stock, $product_id]);
    }
}

/**
 * Moves made inside a transaction that isn't committed yet: with a $ref, remember
 * it; without, hand back and forget the list. If the transaction is rolled back
 * (SitePDO::rollBack(), or the request ends with it still open), the home site
 * undoes them; committed, they're simply forgotten.
 */
function _shared_stock_pending(?PDO $pdo = null, ?string $ref = null): array
{
    static $refs = [], $armed = false;
    if ($ref === null) {
        $out  = $refs;
        $refs = [];
        return $out;
    }
    $refs[] = $ref;
    if (!$armed && $pdo) {
        $armed = true;
        register_shutdown_function(static function () use ($pdo): void {
            if ($pdo->inTransaction()) shared_stock_transaction_ended(false);
        });
    }
    return $refs;
}

/** The site's transaction ended: if it was rolled back, undo what the home site moved for it. */
function shared_stock_transaction_ended(bool $committed): void
{
    $refs = _shared_stock_pending();
    if ($committed) return;
    foreach (array_reverse($refs) as $ref) {
        try {
            shared_stock_request('undo', ['ref' => $ref]);
        } catch (Throwable $e) {
            _shared_stock_unreachable($e, 'a move for a cancelled sale could not be undone (ref ' . $ref . '); check that item\'s count.');
        }
    }
}

/**
 * Bring every shared item's local count up to date with the home site — at most
 * once an hour unless $force. Runs from get_pdo(). When the home site can't be
 * reached, the local copies keep their last count and the admin is alerted — a
 * slow minute on the other site must not empty this shop. An item the home site
 * answers without (gone, or no longer allowed) is sold out here.
 */
function shared_stock_sync(PDO $pdo, bool $force = false): void
{
    $c = shared_stock_config();
    if (!$c || (!$c['variants'] && !$c['products'])) return;
    if (!$force) {
        // get_pdo() runs this before most pages load settings.php. Checking for
        // setting_get() instead of loading it skipped the hourly limit on those
        // pages, so every page view waited on the home site.
        if (!function_exists('setting_get')) require_once __DIR__ . '/settings.php';
        if (time() - (int) setting_get('shared_stock_synced_at', '0') < SHARED_STOCK_SYNC_EVERY) return;
        setting_set('shared_stock_synced_at', (string) time());
    }

    $items = [];
    foreach (['product_variants' => $c['variants'], 'products' => $c['products']] as $table => $map) {
        foreach ($map as $local => $home) $items[$home['table'] . ':' . $home['id']][] = [$table, $local];
    }
    try {
        $counts = (array) (shared_stock_request('counts', ['items' => array_keys($items)])['counts'] ?? []);
    } catch (Throwable $e) {
        _shared_stock_unreachable($e, 'could not be reached, so its products keep the last stock count seen here.');
        return;
    }
    try {
        foreach ($items as $item => $locals) {
            // An item the home site didn't answer for (gone, not allowed) is sold out here.
            $stock = isset($counts[$item]) ? (int) $counts[$item] : 0;
            foreach ($locals as [$table, $local]) {
                $pdo->prepare("UPDATE `$table` SET stock = ? WHERE id = ? AND stock <> ?")->execute([$stock, $local, $stock]);
            }
        }
    } catch (PDOException $e) {
        error_log('shared_stock_sync: ' . $e->getMessage());
    }
}

const SHARED_STOCK_PRODUCED_EVERY = 3600;  // seconds a "units made" answer is reused before asking again

/**
 * How many units of the shared items the home site made from $from to $to
 * (both included; $to null = until today), added up over every item this site
 * shares. Asked at most once an hour per date range; when the home site can't
 * be reached, the last answer is used. Null when shared stock isn't set up or
 * the home site has never answered.
 */
function shared_stock_produced(string $from, ?string $to = null): ?int
{
    $a = _shared_stock_produced_answer($from, $to);
    return $a === null ? null : $a['units'];
}

/**
 * The same units, day by day: ['Y-m-d' => units], oldest first, one entry per
 * day something was made. Null when shared stock isn't set up, the home site has
 * never answered, or it is too old to say the days (only the total).
 *
 * @return array<string,int>|null
 */
function shared_stock_produced_days(string $from, ?string $to = null): ?array
{
    return _shared_stock_produced_answer($from, $to)['days'] ?? null;
}

/** @return array{units:int, days:?array<string,int>}|null */
function _shared_stock_produced_answer(string $from, ?string $to): ?array
{
    $c = shared_stock_config();
    if (!$c || (!$c['variants'] && !$c['products'])) return null;
    if (!function_exists('setting_get')) require_once __DIR__ . '/settings.php';

    $key    = 'shared_stock_produced_' . substr(sha1($c['client'] . '|' . $from . '|' . ($to ?? '')), 0, 16);
    $cached = json_decode((string) setting_get($key, ''), true);
    $have   = is_array($cached) && isset($cached['at'], $cached['units']);
    $last   = $have ? ['units' => (int) $cached['units'], 'days' => is_array($cached['days'] ?? null) ? array_map('intval', $cached['days']) : null] : null;
    if ($have && time() - (int) $cached['at'] < SHARED_STOCK_PRODUCED_EVERY) return $last;

    $items = [];
    foreach ([$c['variants'], $c['products']] as $map) {
        foreach ($map as $home) $items[$home['table'] . ':' . $home['id']] = true;
    }
    try {
        $body   = ['items' => array_keys($items), 'from' => $from] + ($to !== null ? ['to' => $to] : []);
        $answer = shared_stock_request('produced', $body);
        $units  = array_sum(array_map('intval', (array) ($answer['produced'] ?? [])));
        $days   = null;
        if (isset($answer['days']) && is_array($answer['days'])) {
            $days = [];
            foreach ($answer['days'] as $day => $n) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $day) && (int) $n > 0) $days[(string) $day] = (int) $n;
            }
            ksort($days);
        }
    } catch (Throwable $e) {
        _shared_stock_unreachable($e, 'could not be reached, so the units made there are the last ones seen here.');
        if ($have) setting_set($key, json_encode(['at' => time()] + $last));   // don't ask on every page view while it's down
        return $last;
    }
    setting_set($key, json_encode(['at' => time(), 'units' => $units, 'days' => $days]));
    return ['units' => $units, 'days' => $days];
}

/** Log and alert, without the other site's wording reaching any page. */
function _shared_stock_unreachable(Throwable $e, string $what = ''): void
{
    $c = shared_stock_config();
    $msg = 'Shared stock: ' . ($c['name'] ?? 'the other site') . ' — '
         . ($what ?: 'could not be reached.') . ' (' . $e->getMessage() . ')';
    error_log($msg);
    try {
        error_alert_capture('SharedStock', $msg, __FILE__, __LINE__);
    } catch (Throwable) {
    }
}

/**
 * A product's shared items as this site counts them now, keyed by variant id
 * (0 = the product itself). The product editor takes this before saving.
 *
 * @return array<int,int>
 */
function shared_stock_snapshot(PDO $pdo, int $product_id): array
{
    $c = shared_stock_config();
    if (!$c || $product_id <= 0) return [];

    $out = [];
    if (isset($c['products'][$product_id])) {
        $stmt = $pdo->prepare('SELECT stock FROM products WHERE id = ?');
        $stmt->execute([$product_id]);
        $out[0] = (int) $stmt->fetchColumn();
    }
    $stmt = $pdo->prepare('SELECT id, stock FROM product_variants WHERE product_id = ?');
    $stmt->execute([$product_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
        if (isset($c['variants'][(int) $v['id']])) $out[(int) $v['id']] = (int) $v['stock'];
    }
    return $out;
}

/**
 * After the product editor saved: pass the change it made to each shared item
 * on to the other site, and copy the real count back. Passing the change, not
 * the number, keeps a sale made there in the meantime.
 *
 * @param array<int,int> $before shared_stock_snapshot() taken before the save
 * @return bool false when the other site couldn't be reached
 */
function shared_stock_after_edit(PDO $pdo, int $product_id, array $before): bool
{
    $ok = true;
    foreach ($before as $vid => $old) {
        $stmt = $vid
            ? $pdo->prepare('SELECT stock FROM product_variants WHERE id = ? AND product_id = ?')
            : $pdo->prepare('SELECT stock FROM products WHERE id = ?');
        $stmt->execute($vid ? [$vid, $product_id] : [$product_id]);
        $now = $stmt->fetchColumn();
        if ($now === false) continue;
        $delta = (int) $now - $old;
        if ($delta === 0) continue;
        $ok = stock_move($pdo, $product_id, $vid ?: null, $delta, 'free', 'edit') && $ok;
    }
    return $ok;
}

/**
 * Card-reader sales this site took before the API recorded them, sent once to the
 * home site's ledger (no stock moves) so its SumUp column counts them. Repeating
 * it is harmless: a ref the home site has is skipped there.
 */
function shared_stock_send_sumup_history(PDO $pdo): void
{
    if (!shared_stock_config() || setting_get('shared_stock_sumup_history_sent', '') !== '') return;
    try {
        $sales = $pdo->query('SELECT transaction_id, `lines`, refunded_at FROM sumup_sales')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return;   // no SumUp here
    }
    try {
        foreach ($sales as $s) {
            foreach ((array) json_decode((string) $s['lines'], true) as $i => $l) {
                if (empty($l['done']) || empty($l['product_id'])) continue;
                $item = _shared_stock_target((int) $l['product_id'], !empty($l['variant_id']) ? (int) $l['variant_id'] : null);
                if (!$item) continue;
                $qty = max(0, (int) ($l['quantity'] ?? 0));
                shared_stock_request('record', ['item' => $item, 'delta' => -$qty, 'reason' => 'sumup', 'ref' => "sumup:{$s['transaction_id']}:$i"]);
                if ($s['refunded_at'] !== null) {
                    shared_stock_request('record', ['item' => $item, 'delta' => $qty, 'reason' => 'sumup', 'ref' => "sumup-refund:{$s['transaction_id']}:$i"]);
                }
            }
        }
        setting_set('shared_stock_sumup_history_sent', date('Y-m-d H:i:s'));
    } catch (Throwable $e) {
        _shared_stock_unreachable($e, 'past card-reader sales could not be sent yet; trying again on the next SumUp check.');
    }
}

// ── The home site ─────────────────────────────────────────────────────────────

/**
 * The SHARED_STOCK_CLIENTS setting, checked. Tests set $GLOBALS['_shared_stock_clients'].
 * @return array<string, array{secret:string, items:array<string,true>}>
 */
function shared_stock_clients(): array
{
    $c = $GLOBALS['_shared_stock_clients'] ?? (defined('SHARED_STOCK_CLIENTS') ? SHARED_STOCK_CLIENTS : []);
    $out = [];
    foreach ((array) $c as $name => $client) {
        $secret = (string) ($client['secret'] ?? '');
        if (!is_string($name) || $name === '' || strlen($secret) < SHARED_STOCK_MIN_SECRET) continue;
        $items = [];
        foreach ((array) ($client['items'] ?? []) as $item) {
            if (shared_stock_parse_item((string) $item)) $items[(string) $item] = true;
        }
        $out[$name] = ['secret' => $secret, 'items' => $items];
    }
    return $out;
}

/**
 * Check a request's signature. Returns the client's name, or null for anything
 * wrong — unknown client, bad signature, too old, or a nonce seen before.
 *
 * @param array<string,string> $h the X-Stock-* headers
 */
function shared_stock_verify(PDO $pdo, array $h, string $body, ?int $now = null): ?string
{
    $now  ??= time();
    $client = (string) ($h['X-Stock-Client'] ?? '');
    $time   = (string) ($h['X-Stock-Time'] ?? '');
    $nonce  = (string) ($h['X-Stock-Nonce'] ?? '');
    $sig    = (string) ($h['X-Stock-Signature'] ?? '');
    $known  = shared_stock_clients()[$client] ?? null;
    if (!$known || !ctype_digit($time) || !preg_match('/^[a-f0-9]{32,64}$/', $nonce)) return null;
    if (abs($now - (int) $time) > SHARED_STOCK_MAX_SKEW) return null;
    if (!hash_equals(shared_stock_signature($known['secret'], $client, $time, $nonce, $body), $sig)) return null;

    // A nonce is good once. Old ones go: past the time window they'd be refused anyway.
    $pdo->prepare('DELETE FROM shared_stock_nonces WHERE created_at < ?')->execute([date('Y-m-d H:i:s', $now - 2 * SHARED_STOCK_MAX_SKEW)]);
    $ins = $pdo->prepare('INSERT IGNORE INTO shared_stock_nonces (client, nonce, created_at) VALUES (?, ?, ?)');
    $ins->execute([$client, $nonce, date('Y-m-d H:i:s', $now)]);
    return $ins->rowCount() === 1 ? $client : null;
}

/** The home row's current stock (locked for the transaction when $lock), or null when the row is gone. */
function _shared_stock_home_stock(PDO $pdo, string $table, int $id, bool $lock = false): ?int
{
    $stmt = $pdo->prepare("SELECT stock FROM `$table` WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (int) $v;
}

/**
 * One request from a selling site, already verified as $client.
 *   counts {items}                          → {counts: {item: stock}}
 *   move   {item, delta, mode, reason, ref} → {moved, stock[, again]}
 *   undo   {ref}                            → {undone[, stock]}   (the move is reversed and forgotten)
 *   record {item, delta, reason, ref}       → {recorded}   (ledger only, no stock moves)
 *   produced {items, from[, to]}            → {produced: {item: units}}   (batches made, Админ → Дистрибуция)
 *
 * @return array{status:int, body:array}
 */
function shared_stock_serve(PDO $pdo, string $client, array $req): array
{
    $allowed = shared_stock_clients()[$client]['items'] ?? [];
    $action  = (string) ($req['action'] ?? '');

    if ($action === 'counts') {
        $counts = [];
        foreach (array_slice((array) ($req['items'] ?? []), 0, 200) as $item) {
            $item = (string) $item;
            $p = shared_stock_parse_item($item);
            if (!$p || !isset($allowed[$item])) continue;
            $stock = _shared_stock_home_stock($pdo, $p[0], $p[1]);
            if ($stock !== null) $counts[$item] = $stock;
        }
        return ['status' => 200, 'body' => ['counts' => $counts]];
    }

    if ($action === 'produced') return _shared_stock_serve_produced($pdo, $allowed, $req);

    $ref = trim((string) ($req['ref'] ?? ''));
    if ($ref === '' || strlen($ref) > 120 || preg_match('/[^\x21-\x7E]/', $ref)) return ['status' => 400, 'body' => ['error' => 'bad ref']];

    if ($action === 'undo') return _shared_stock_serve_undo($pdo, $client, $ref);
    if ($action !== 'move' && $action !== 'record') return ['status' => 400, 'body' => ['error' => 'unknown action']];

    $item   = (string) ($req['item'] ?? '');
    $p      = shared_stock_parse_item($item);
    $delta  = $req['delta'] ?? null;
    $mode   = (string) ($req['mode'] ?? 'free');
    $reason = (string) ($req['reason'] ?? '');
    if (!$p) return ['status' => 400, 'body' => ['error' => 'bad item']];
    if (!isset($allowed[$item])) return ['status' => 403, 'body' => ['error' => 'item not shared with this site']];
    if (!is_int($delta) || $delta === 0 || abs($delta) > 100000) return ['status' => 400, 'body' => ['error' => 'bad delta']];
    if (!in_array($mode, ['free', 'guard', 'floor'], true)) return ['status' => 400, 'body' => ['error' => 'bad mode']];
    if (!preg_match('/^[a-z_]{0,20}$/', $reason)) return ['status' => 400, 'body' => ['error' => 'bad reason']];

    $pdo->beginTransaction();
    try {
        $stock = _shared_stock_home_stock($pdo, $p[0], $p[1], true);
        if ($stock === null) { $pdo->rollBack(); return ['status' => 404, 'body' => ['error' => 'no such item']]; }

        // Claim the ref first: the same ref sent twice moves stock once.
        $ins = $pdo->prepare('INSERT IGNORE INTO shared_stock_moves (client, ref, item, delta, applied, moved, reason, record_only)
                              VALUES (?, ?, ?, ?, 0, 0, ?, ?)');
        $ins->execute([$client, $ref, $item, $delta, $reason, (int) ($action === 'record')]);
        if ($ins->rowCount() === 0) {
            $seen = $pdo->prepare('SELECT moved FROM shared_stock_moves WHERE client = ? AND ref = ?');
            $seen->execute([$client, $ref]);
            $moved = (bool) $seen->fetchColumn();
            $pdo->commit();
            return ['status' => 200, 'body' => $action === 'record' ? ['recorded' => true, 'again' => true]
                                                                   : ['moved' => $moved, 'stock' => $stock, 'again' => true]];
        }
        $move_id = (int) $pdo->lastInsertId();
        if ($action === 'record') {
            $pdo->commit();
            return ['status' => 200, 'body' => ['recorded' => true]];
        }

        $applied = $delta;
        $moved   = true;
        if ($mode === 'guard' && $delta < 0 && $stock < -$delta) { $applied = 0; $moved = false; }
        if ($mode === 'floor') $applied = max($delta, -max(0, $stock));
        if ($applied !== 0) {
            $pdo->prepare("UPDATE `{$p[0]}` SET stock = stock + ? WHERE id = ?")->execute([$applied, $p[1]]);
        }
        $pdo->prepare('UPDATE shared_stock_moves SET applied = ?, moved = ? WHERE id = ?')->execute([$applied, (int) $moved, $move_id]);
        $pdo->commit();
        return ['status' => 200, 'body' => ['moved' => $moved, 'stock' => $stock + $applied]];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * How many units of each item were made (distribution batches) from one date
 * to another, both included, and on which days ('days': date => units over all
 * the items asked for). A product item counts all its variants' batches.
 * Without the distribution tables nothing was made.
 */
function _shared_stock_serve_produced(PDO $pdo, array $allowed, array $req): array
{
    $from = (string) ($req['from'] ?? '');
    $to   = (string) ($req['to'] ?? '');
    $date = static fn(string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    if (!$date($from) || ($to !== '' && (!$date($to) || $to < $from))) return ['status' => 400, 'body' => ['error' => 'bad dates']];

    $produced = [];
    $days     = [];
    foreach (array_slice((array) ($req['items'] ?? []), 0, 200) as $item) {
        $item = (string) $item;
        $p = shared_stock_parse_item($item);
        if (!$p || !isset($allowed[$item])) continue;
        $col = $p[0] === 'products' ? 'product_id' : 'variant_id';
        try {
            $stmt = $pdo->prepare("SELECT produced_on, SUM(quantity) FROM distribution_batches
                                    WHERE $col = ? AND produced_on >= ?" . ($to !== '' ? ' AND produced_on <= ?' : '') . '
                                    GROUP BY produced_on');
            $stmt->execute($to !== '' ? [$p[1], $from, $to] : [$p[1], $from]);
            $produced[$item] = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $day => $n) {
                $produced[$item] += (int) $n;
                $days[$day] = ($days[$day] ?? 0) + (int) $n;
            }
        } catch (PDOException) {
            $produced[$item] = 0;   // no distribution module here
        }
    }
    ksort($days);
    return ['status' => 200, 'body' => ['produced' => $produced, 'days' => $days]];
}

function _shared_stock_serve_undo(PDO $pdo, string $client, string $ref): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, item, applied FROM shared_stock_moves WHERE client = ? AND ref = ? AND record_only = 0 FOR UPDATE');
        $stmt->execute([$client, $ref]);
        $m = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$m) {
            $pdo->commit();
            return ['status' => 200, 'body' => ['undone' => false]];
        }
        [$table, $id] = shared_stock_parse_item((string) $m['item']);
        if ((int) $m['applied'] !== 0) {
            $pdo->prepare("UPDATE `$table` SET stock = stock - ? WHERE id = ?")->execute([(int) $m['applied'], $id]);
        }
        // Gone, not marked: the sale never happened, and a retry with the same ref moves stock afresh.
        $pdo->prepare('DELETE FROM shared_stock_moves WHERE id = ?')->execute([(int) $m['id']]);
        $stock = _shared_stock_home_stock($pdo, $table, $id);
        $pdo->commit();
        return ['status' => 200, 'body' => ['undone' => true, 'stock' => $stock]];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Card-reader sales the selling sites reported, per this site's item ("pid:vid"),
 * net of refunds — leaving out SumUp transactions in $skip_tx (this site's own
 * records of the same sale). For the stock overview's SumUp column.
 *
 * @param array<string,true> $skip_tx transaction ids
 * @return array<string,int>
 */
function shared_stock_sumup_sold(PDO $pdo, array $skip_tx = []): array
{
    try {
        $rows = $pdo->query("SELECT ref, item, delta FROM shared_stock_moves WHERE reason = 'sumup'")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return [];   // migration not applied yet
    }
    $by_item = [];
    $variant_product = [];
    foreach ($rows as $r) {
        $tx = explode(':', (string) $r['ref'])[1] ?? '';
        if ($tx === '' || isset($skip_tx[$tx])) continue;
        $p = shared_stock_parse_item((string) $r['item']);
        if (!$p) continue;
        if ($p[0] === 'products') {
            $key = $p[1] . ':0';
        } else {
            if (!array_key_exists($p[1], $variant_product)) {
                $s = $pdo->prepare('SELECT product_id FROM product_variants WHERE id = ?');
                $s->execute([$p[1]]);
                $variant_product[$p[1]] = $s->fetchColumn();
            }
            if ($variant_product[$p[1]] === false) continue;
            $key = (int) $variant_product[$p[1]] . ':' . $p[1];
        }
        $by_item[$key] = ($by_item[$key] ?? 0) - (int) $r['delta'];
    }
    return array_map(fn(int $n): int => max(0, $n), $by_item);
}
