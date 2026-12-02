<?php
/**
 * Document numbering — one counter per document type in document_sequences
 * (invoice, receipt, donation_cert, distribution_protocol, a site's own kinds).
 * Every place that issues a document takes its number from here.
 *
 * Shared numbering: one legal entity that issues documents from two sites must
 * keep one sequence. One site keeps the counters (the "home" site); the other
 * asks it for every number over HTTPS (api/document-number.php). Neither site
 * gets access to the other's database. In site.config.php:
 *
 *   on the home site:   define('DOC_SEQUENCE_CLIENTS', ['lafetki.example' => '<long random key>']);
 *   on the other site:  define('DOC_SEQUENCE_URL', 'https://home.example');
 *                       define('DOC_SEQUENCE_KEY', '<the same key>');
 *
 * The home site records which number went to which site and document
 * (document_number_claims). A request that names its document — the order and
 * the kind — gets the same number back when it is asked again, so a retry after
 * a lost answer or a failed PDF leaves no gap and repeats no number.
 *
 * The other site keeps its own counters level with the numbers it gets, so
 * switching the setting off later never hands out a number twice. When the home
 * site can't be reached the document is not issued: a number from this site's
 * own counter could repeat one the home site issued.
 */

const DOCSEQ_UNREACHABLE = 'Общата номерация с другия сайт не е достъпна, затова документът не е издаден — '
                         . 'иначе номерът му може да повтори вече издаден. Опитайте отново след малко; '
                         . 'ако не стане, свържете се с поддръжката на сайта.';
/** A key shorter than this is ignored: it could be guessed. */
const DOCSEQ_MIN_KEY_LENGTH = 32;

// ── Settings ──────────────────────────────────────────────────────────────────

/**
 * The numbering settings, checked. Tests set $GLOBALS['_docseq_config'].
 * @return array{url:string, key:string, clients:array<string,string>, old_db:bool, shared:bool}
 */
function document_sequence_config(): array
{
    $c = $GLOBALS['_docseq_config'] ?? [
        'url'     => defined('DOC_SEQUENCE_URL') ? (string) DOC_SEQUENCE_URL : '',
        'key'     => defined('DOC_SEQUENCE_KEY') ? (string) DOC_SEQUENCE_KEY : '',
        'clients' => defined('DOC_SEQUENCE_CLIENTS') && is_array(DOC_SEQUENCE_CLIENTS) ? DOC_SEQUENCE_CLIENTS : [],
        'old_db'  => defined('DOC_SEQUENCE_DB') && trim((string) DOC_SEQUENCE_DB) !== '',
        'shared'  => defined('DOC_SEQUENCE_SHARED') && DOC_SEQUENCE_SHARED,
    ];
    $url = rtrim(trim((string) ($c['url'] ?? '')), '/');
    // HTTPS only: the key travels with every request.
    if ($url !== '' && !preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $url)) {
        error_log('document numbering: DOC_SEQUENCE_URL must be an https:// address');
        $url = 'invalid';
    }
    $clients = [];
    foreach ((array) ($c['clients'] ?? []) as $name => $key) {
        if (is_string($name) && $name !== '' && is_string($key) && strlen($key) >= DOCSEQ_MIN_KEY_LENGTH) $clients[$name] = $key;
    }
    return ['url' => $url, 'key' => (string) ($c['key'] ?? ''), 'clients' => $clients,
            'old_db' => !empty($c['old_db']), 'shared' => !empty($c['shared'])];
}

/** The home site's address when this site asks it for numbers, or ''. */
function document_sequence_home_url(): string
{
    return document_sequence_config()['url'];
}

/** The home site's name for the admin ("oddminds.org"), or '' when this site numbers on its own. */
function document_sequence_home_name(): string
{
    $url = document_sequence_home_url();
    return $url === '' || $url === 'invalid' ? '' : (string) parse_url($url, PHP_URL_HOST);
}

/** Whether this site's numbering is shared with another site (either side). */
function document_sequence_is_shared(): bool
{
    $c = document_sequence_config();
    return $c['url'] !== '' || $c['clients'] !== [] || $c['old_db'] || $c['shared'];
}

/**
 * Stops a site still set up the old way (DOC_SEQUENCE_DB, the other site's
 * database): numbering from its own counter could repeat the other site's numbers.
 */
function _docseq_refuse_old_setting(array $c): void
{
    if (!$c['old_db'] || $c['url'] !== '') return;
    error_log('document numbering: DOC_SEQUENCE_DB is no longer used — set DOC_SEQUENCE_URL and DOC_SEQUENCE_KEY (includes/document_numbers.php)');
    throw new RuntimeException('Общата номерация с другия сайт трябва да се настрои наново, затова документът не е издаден. '
                             . 'Свържете се с поддръжката на сайта.');
}

// ── Taking a number ───────────────────────────────────────────────────────────

/**
 * Claim the next number of $type and return it. On a site that numbers on its
 * own it joins the caller's transaction when there is one.
 *
 * $ref names the document ("LA-20261201-ADD8 invoice"): asked again with the
 * same $ref, the home site gives back the same number. Pass it only where this
 * site keeps one document per $ref, so the number can't end up on two of them.
 */
function document_sequence_next(PDO $pdo, string $type, string $ref = ''): int
{
    $c = document_sequence_config();
    _docseq_refuse_old_setting($c);
    if ($c['url'] === '') return document_sequence_next_local($pdo, $type);

    $n = (int) (_docseq_remote('next', ['type' => $type, 'ref' => $ref])['number'] ?? 0);
    if ($n < 1) {
        error_log('document numbering: the home site answered without a number');
        throw new RuntimeException(DOCSEQ_UNREACHABLE);
    }
    $pdo->prepare('INSERT INTO document_sequences (type, last_number) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number, VALUES(last_number))')
        ->execute([$type, $n]);
    return $n;
}

/** The next number from this site's own counter, atomically. Joins the caller's transaction. */
function document_sequence_next_local(PDO $pdo, string $type): int
{
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $next = _docseq_lock($pdo, $type) + 1;
        _docseq_write($pdo, $type, $next);
        if ($own) $pdo->commit();
        return $next;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** The last number issued of $type (0 before the first). */
function document_sequence_last(PDO $pdo, string $type): int
{
    return document_sequence_last_all($pdo)[$type] ?? 0;
}

/** Every counter: type => last number issued — the home site's, where this site asks it. */
function document_sequence_last_all(PDO $pdo): array
{
    $c = document_sequence_config();
    _docseq_refuse_old_setting($c);
    $out = document_sequence_last_all_local($pdo);
    if ($c['url'] !== '') {
        foreach ((array) (_docseq_remote('last', [])['last'] ?? []) as $type => $last) {
            $out[(string) $type] = max($out[(string) $type] ?? 0, (int) $last);
        }
    }
    return $out;
}

/** This site's own counters. */
function document_sequence_last_all_local(PDO $pdo): array
{
    return array_map('intval', array_column(
        $pdo->query('SELECT type, last_number FROM document_sequences')->fetchAll(PDO::FETCH_ASSOC), 'last_number', 'type'));
}

/** Set the last number issued of $type — the next document gets $last + 1. Only where the counters are kept. */
function document_sequence_set_last(PDO $pdo, string $type, int $last): void
{
    $home = document_sequence_home_name();
    if ($home !== '') {
        throw new RuntimeException("Номерацията се води на $home — променете номера там.");
    }
    _docseq_write($pdo, $type, max(0, $last));
}

function _docseq_lock(PDO $pdo, string $type): int
{
    $pdo->prepare('INSERT IGNORE INTO document_sequences (type, last_number) VALUES (?, 0)')->execute([$type]);
    $lock = $pdo->prepare('SELECT last_number FROM document_sequences WHERE type = ? FOR UPDATE');
    $lock->execute([$type]);
    return (int) $lock->fetchColumn();
}

function _docseq_write(PDO $pdo, string $type, int $last): void
{
    $pdo->prepare('INSERT INTO document_sequences (type, last_number) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_number = VALUES(last_number)')
        ->execute([$type, $last]);
}

// ── Asking the home site ──────────────────────────────────────────────────────

/**
 * One request to the home site; its JSON answer, or a plain RuntimeException.
 * Tests set $GLOBALS['_docseq_transport'] = fn(string $url, string $key, array $body): array{status:int, json:?array}.
 */
function _docseq_remote(string $action, array $body): array
{
    $c = document_sequence_config();
    if ($c['url'] === 'invalid' || $c['key'] === '') {
        error_log('document numbering: DOC_SEQUENCE_URL or DOC_SEQUENCE_KEY is missing or wrong');
        throw new RuntimeException(DOCSEQ_UNREACHABLE);
    }
    $send = $GLOBALS['_docseq_transport'] ?? '_docseq_http_post';
    try {
        $r = $send($c['url'] . '/api/document-number.php', $c['key'], ['action' => $action] + $body);
    } catch (Throwable $e) {
        $r = ['status' => 0, 'json' => null, 'error' => $e->getMessage()];
    }
    if (($r['status'] ?? 0) !== 200 || !is_array($r['json'] ?? null)) {
        error_log('document numbering: ' . $c['url'] . " $action → HTTP " . ($r['status'] ?? 0)
                  . (!empty($r['error']) ? ' ' . $r['error'] : '') . (isset($r['json']['error']) ? ' ' . $r['json']['error'] : ''));
        throw new RuntimeException(DOCSEQ_UNREACHABLE);
    }
    return $r['json'];
}

/** @return array{status:int, json:?array, error:string} */
function _docseq_http_post(string $url, string $key, array $body): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'X-Document-Key: ' . $key],
    ]);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = $raw === false ? curl_error($ch) : '';
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'error' => $error];
}

// ── Answering as the home site ────────────────────────────────────────────────

/** The client site a key belongs to, or null. */
function document_sequence_client_for_key(string $key): ?string
{
    if (strlen($key) < DOCSEQ_MIN_KEY_LENGTH) return null;
    foreach (document_sequence_config()['clients'] as $name => $client_key) {
        if (hash_equals($client_key, $key)) return $name;
    }
    return null;
}

/**
 * One request from a client site, already identified by its key.
 *   {action: 'next', type, ref?} → {number}
 *   {action: 'last'}             → {last: {type: last number}}
 * @return array{status:int, body:array}
 */
function document_sequence_serve(PDO $pdo, string $client, array $req): array
{
    $action = (string) ($req['action'] ?? '');
    if ($action === 'last') {
        return ['status' => 200, 'body' => ['last' => document_sequence_last_all_local($pdo)]];
    }
    if ($action !== 'next') return ['status' => 400, 'body' => ['error' => 'unknown action']];

    $type = (string) ($req['type'] ?? '');
    $ref  = trim((string) ($req['ref'] ?? ''));
    if (!preg_match('/^[a-z][a-z0-9_]{0,39}$/', $type)) return ['status' => 400, 'body' => ['error' => 'bad type']];
    if (mb_strlen($ref) > 120 || preg_match('/[\x00-\x1F\x7F]/', $ref)) return ['status' => 400, 'body' => ['error' => 'bad ref']];

    $pdo->beginTransaction();
    try {
        // The counter row first: requests for one type wait their turn here, so
        // two with the same ref can't both miss the claim and take two numbers.
        $last = _docseq_lock($pdo, $type);
        if ($ref !== '') {
            $seen = $pdo->prepare('SELECT number FROM document_number_claims WHERE client = ? AND type = ? AND ref = ?');
            $seen->execute([$client, $type, $ref]);
            $number = $seen->fetchColumn();
            if ($number !== false) {
                $pdo->commit();
                return ['status' => 200, 'body' => ['number' => (int) $number, 'again' => true]];
            }
        }
        $number = $last + 1;
        _docseq_write($pdo, $type, $number);
        $pdo->prepare('INSERT INTO document_number_claims (client, type, ref, number) VALUES (?, ?, ?, ?)')
            ->execute([$client, $type, $ref !== '' ? $ref : null, $number]);
        $pdo->commit();
        return ['status' => 200, 'body' => ['number' => $number]];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** The numbers the client sites took most recently, newest first — for the admin. */
function document_sequence_recent_claims(PDO $pdo, int $limit = 20): array
{
    $stmt = $pdo->prepare('SELECT client, type, ref, number, created_at FROM document_number_claims ORDER BY id DESC LIMIT ?');
    $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
