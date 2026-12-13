<?php
declare(strict_types=1);

/**
 * Distribution module — track stock of a shop product outside the online shop.
 *
 *   batch       stock produced or delivered (a print run, a workshop delivery)
 *   allocation  stock handed out of that pool, to one of:
 *                 'distributor'  a named distributor (shop, partner…) — gets a
 *                                numbered hand-over protocol PDF
 *                 'online'       the online shop
 *                 'personal'     sold in person, on the spot
 *                 'sample'       given away free (named recipient)
 *                 'writeoff'     written off: damaged, lost (free, no recipient)
 *   sale        what a distributor reports as sold, and whether they paid
 *
 * Works for any product. A product with variants keeps a separate ledger per
 * variant: every record names product_id + variant_id, and variant_id is NULL
 * only for products without variants. One (product, variant) pair is an "item"
 * below.
 *
 * The 'online' allocations are a record of what was sent to the shop. Live shop
 * stock (products.stock / product_variants.stock) is its own number, changed by
 * checkout. The two only move together where the admin explicitly asks for it
 * on the form (adding to / taking from shop stock) — automatic coupling made the
 * two drift apart every time an old record was corrected.
 *
 * Every function that returns ['ok' => false, 'error' => …] has a plain-language
 * Bulgarian message meant to be shown to the admin as-is.
 */

require_once __DIR__ . '/shared_stock.php';

const DISTRIBUTION_DESTINATIONS = ['distributor', 'online', 'personal', 'sample', 'writeoff'];

/** Destinations that hand items out for nothing — no price on the record. */
const DISTRIBUTION_FREE_DESTINATIONS = ['sample', 'writeoff'];

/**
 * Stop here when the module is switched off.
 *
 * TODO(modules-core): replace the body with module_admin_guard('distribution')
 * once includes/modules.php is merged; every distribution admin page calls this
 * one function.
 */
function distribution_require_enabled(): void
{
    module_admin_guard('distribution');   // also off while the shop is off (needs)
}

// ── Items (product + variant) ──────────────────────────────────────────────────

/** SQL + params that match one item, or every variant of a product when $whole. */
function _distribution_scope(int $product_id, ?int $variant_id, bool $whole = false, string $alias = ''): array
{
    $a = $alias !== '' ? $alias . '.' : '';
    if ($whole) return ["{$a}product_id = ?", [$product_id]];
    // <=> is NULL-safe equality (MySQL and MariaDB): NULL <=> NULL is true.
    return ["{$a}product_id = ? AND {$a}variant_id <=> ?", [$product_id, $variant_id]];
}

/** Products an admin can pick on the distribution page (inactive ones too). */
function distribution_products(PDO $pdo): array
{
    return $pdo->query(
        'SELECT id, name_bg, name_en, `type`, active, price_eur FROM products ORDER BY active DESC, sort_order, id'
    )->fetchAll();
}

function distribution_product(PDO $pdo, int $product_id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ?');
    $stmt->execute([$product_id]);
    return $stmt->fetch() ?: null;
}

/**
 * The items of a product: one per variant for a variant product (active
 * variants, plus inactive ones that already have distribution records), or a
 * single item with variant_id null for any other product.
 *
 * @return list<array{variant_id: ?int, label: string, active: bool}>
 */
function distribution_product_items(PDO $pdo, array $product): array
{
    if (($product['type'] ?? '') !== 'variant') {
        return [['variant_id' => null, 'label' => (string) $product['name_bg'], 'active' => true]];
    }
    $stmt = $pdo->prepare(
        'SELECT pv.id, pv.label_bg, pv.active FROM product_variants pv
          WHERE pv.product_id = ?
            AND (pv.active = 1
                 OR EXISTS (SELECT 1 FROM distribution_batches b WHERE b.variant_id = pv.id)
                 OR EXISTS (SELECT 1 FROM distribution_allocations a WHERE a.variant_id = pv.id))
          ORDER BY pv.active DESC, pv.sort_order, pv.id'
    );
    $stmt->execute([(int) $product['id']]);
    $items = [];
    foreach ($stmt->fetchAll() as $v) {
        $items[] = ['variant_id' => (int) $v['id'], 'label' => (string) $v['label_bg'], 'active' => (bool) $v['active']];
    }
    return $items;
}

/**
 * Checks that $variant_id fits the product: required (and its own) for a
 * variant product, absent for any other.
 *
 * @return string|null error message, or null when fine
 */
function distribution_item_error(PDO $pdo, int $product_id, ?int $variant_id): ?string
{
    $product = distribution_product($pdo, $product_id);
    if (!$product) return 'Продуктът не е намерен.';
    if ($product['type'] === 'variant') {
        if (!$variant_id) return 'Моля изберете вариант.';
        $stmt = $pdo->prepare('SELECT 1 FROM product_variants WHERE id = ? AND product_id = ?');
        $stmt->execute([$variant_id, $product_id]);
        if (!$stmt->fetchColumn()) return 'Вариантът не е намерен.';
    } elseif ($variant_id) {
        return 'Този продукт няма варианти.';
    }
    return null;
}

/** Display name of an item: product name, plus the variant's in brackets. */
function distribution_item_label(PDO $pdo, int $product_id, ?int $variant_id): string
{
    $product = distribution_product($pdo, $product_id);
    $name    = $product ? (string) $product['name_bg'] : ('#' . $product_id);
    if ($variant_id) {
        $stmt = $pdo->prepare('SELECT label_bg FROM product_variants WHERE id = ?');
        $stmt->execute([$variant_id]);
        $label = $stmt->fetchColumn();
        if ($label !== false && $label !== '') $name .= ' (' . $label . ')';
    }
    return $name;
}

// ── Stock ledger ───────────────────────────────────────────────────────────────

function distribution_total_produced(PDO $pdo, int $product_id, ?int $variant_id, bool $whole = false): int
{
    [$where, $params] = _distribution_scope($product_id, $variant_id, $whole);
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM distribution_batches WHERE $where");
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/** Allocated so far — all destinations, or just $destination. */
function distribution_total_allocated(PDO $pdo, int $product_id, ?int $variant_id, ?string $destination = null, bool $whole = false): int
{
    [$where, $params] = _distribution_scope($product_id, $variant_id, $whole);
    if ($destination !== null) {
        $where   .= ' AND destination = ?';
        $params[] = $destination;
    }
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM distribution_allocations WHERE $where");
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/** Produced but not yet handed out anywhere — what can still be allocated. */
function distribution_available(PDO $pdo, int $product_id, ?int $variant_id): int
{
    return distribution_total_produced($pdo, $product_id, $variant_id)
        - distribution_total_allocated($pdo, $product_id, $variant_id);
}

/**
 * Live shop stock of an item right now: the variant's own stock for a variant,
 * else the product's. May be negative (pre-ordered items still waiting).
 */
function distribution_online_stock(PDO $pdo, int $product_id, ?int $variant_id): int
{
    if ($variant_id) {
        $stmt = $pdo->prepare('SELECT stock FROM product_variants WHERE id = ? AND product_id = ?');
        $stmt->execute([$variant_id, $product_id]);
    } else {
        $stmt = $pdo->prepare('SELECT stock FROM products WHERE id = ?');
        $stmt->execute([$product_id]);
    }
    return (int) ($stmt->fetchColumn() ?: 0);
}

/** Move live shop stock of an item by $delta (positive adds, negative removes). */
function distribution_adjust_online_stock(PDO $pdo, int $product_id, ?int $variant_id, int $delta): void
{
    stock_move($pdo, $product_id, $variant_id, $delta);
}

/**
 * Set live shop stock to a counted number (after a stock-take). Leaves the
 * allocation records alone.
 */
function distribution_set_online_stock(PDO $pdo, int $product_id, ?int $variant_id, int $new_stock): void
{
    distribution_adjust_online_stock(
        $pdo, $product_id, $variant_id, $new_stock - distribution_online_stock($pdo, $product_id, $variant_id)
    );
}

/**
 * Items in paid, not-cancelled website orders — for reference only, it is never
 * subtracted from anything (shop sales already come out of live stock). Unpaid
 * orders don't count: pending ones (incl. cash on delivery not yet marked paid),
 * declined cards kept open for a retry, failed and refunded payments.
 */
function distribution_shop_ordered_qty(PDO $pdo, int $product_id, ?int $variant_id, bool $whole = false): int
{
    $stmt = $pdo->prepare(
        "SELECT items FROM orders
          WHERE payment_status = 'paid'
            AND status != 'cancelled'
            AND JSON_CONTAINS(items, ?)"
    );
    $stmt->execute([json_encode([['product_id' => $product_id]])]);

    $qty = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
        foreach (json_decode((string) $json, true) ?: [] as $item) {
            if ((int) ($item['product_id'] ?? 0) !== $product_id) continue;
            if (!$whole && (int) ($item['variant_id'] ?? 0) !== (int) $variant_id) continue;
            $qty += (int) ($item['quantity'] ?? 0);
        }
    }
    return $qty;
}

/**
 * Items sold through a SumUp card reader, per item — for reference only, like
 * shop_ordered: these sales already came off live stock, so they are inside
 * sold_online and never subtracted again.
 *
 * A line counts once it took stock (done) and while its sale isn't refunded.
 * Lines still waiting on the SumUp page took nothing yet, so they don't count.
 *
 * Both count: this site's own SumUp sales, and the card-reader sales another
 * site made of items whose stock this site keeps (shared stock — that site
 * reports each one, shared_stock_sumup_sold()). A sale both sites recorded,
 * because both were once connected to the same SumUp account, counts once.
 *
 * @return array{by_item: array<string,int>}  keys "product_id:variant_id" (0 = none)
 */
function distribution_sumup_sold(PDO $pdo): array
{
    $by_item = [];
    $own_tx  = [];
    try {
        $sales = $pdo->query('SELECT transaction_id, `lines`, refunded_at FROM sumup_sales')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $sales = [];   // no SumUp table here: nothing of its own to count
    }
    foreach ($sales as $s) {
        $own_tx[(string) $s['transaction_id']] = true;
        if ($s['refunded_at'] !== null) continue;
        foreach (json_decode((string) $s['lines'], true) ?: [] as $l) {
            if (empty($l['done']) || empty($l['product_id'])) continue;
            $key = (int) $l['product_id'] . ':' . (int) ($l['variant_id'] ?? 0);
            $by_item[$key] = ($by_item[$key] ?? 0) + max(0, (int) ($l['quantity'] ?? 0));
        }
    }
    foreach (shared_stock_sumup_sold($pdo, $own_tx) as $key => $n) {
        $by_item[$key] = ($by_item[$key] ?? 0) + $n;
    }
    return ['by_item' => $by_item];
}

/**
 * Every figure of one item's ledger.
 *
 * The headline numbers split everything produced:
 *   produced = sold + with_distributors + remaining + to_samples + to_writeoff
 * where
 *   sold              = distributors' reported sales + sold in person + sold_online
 *   sold_online       = sent to the shop − still in the shop: website orders,
 *                       tickets and anything else checkout took off live stock
 *   with_distributors = handed to distributors − what they reported sold
 *   remaining         = unallocated + still in the shop (what the NGO still has)
 * sold_sumup is the part of sold_online that went through a SumUp card reader
 * (see distribution_sumup_sold(); pass its result in when summing many items).
 * shop_surplus is how many more items the shop holds than its 'online' records
 * cover (stock typed in by hand); then the split adds up to more than produced.
 *
 * @return array{produced:int, to_distributors:int, to_online:int, to_personal:int,
 *               to_samples:int, to_writeoff:int, available:int, online_stock:int, shop_ordered:int,
 *               distributor_sold:int, sold_online:int, sold_sumup:int, sold:int,
 *               with_distributors:int, remaining:int, shop_surplus:int}
 */
function distribution_item_summary(PDO $pdo, int $product_id, ?int $variant_id, ?array $sumup = null): array
{
    $sumup ??= distribution_sumup_sold($pdo);
    $produced = distribution_total_produced($pdo, $product_id, $variant_id);
    $by_dest  = array_fill_keys(DISTRIBUTION_DESTINATIONS, 0);
    [$where, $params] = _distribution_scope($product_id, $variant_id);
    $stmt = $pdo->prepare("SELECT destination, COALESCE(SUM(quantity), 0) FROM distribution_allocations WHERE $where GROUP BY destination");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $dest => $sum) {
        $by_dest[$dest] = (int) $sum;
    }
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM distribution_sales WHERE $where");
    $stmt->execute($params);
    $distributor_sold = (int) $stmt->fetchColumn();

    $available    = $produced - array_sum($by_dest);
    $online_stock = distribution_online_stock($pdo, $product_id, $variant_id);
    $sold_online  = max(0, $by_dest['online'] - $online_stock);

    return [
        'produced'          => $produced,
        'to_distributors'   => $by_dest['distributor'],
        'to_online'         => $by_dest['online'],
        'to_personal'       => $by_dest['personal'],
        'to_samples'        => $by_dest['sample'],
        'to_writeoff'       => $by_dest['writeoff'],
        'available'         => $available,
        'online_stock'      => $online_stock,
        'shop_ordered'      => distribution_shop_ordered_qty($pdo, $product_id, $variant_id),
        'distributor_sold'  => $distributor_sold,
        'sold_online'       => $sold_online,
        'sold_sumup'        => (int) ($sumup['by_item'][$product_id . ':' . (int) $variant_id] ?? 0),
        'sold'              => $distributor_sold + $by_dest['personal'] + $sold_online,
        'with_distributors' => $by_dest['distributor'] - $distributor_sold,
        'remaining'         => max(0, $available) + max(0, $online_stock),
        'shop_surplus'      => max(0, $online_stock - $by_dest['online']),
    ];
}

/**
 * Ledger of a whole product: one row per item, plus the totals.
 *
 * @return array{items: list<array>, total: array<string,int>}
 */
function distribution_product_summary(PDO $pdo, array $product, ?array $sumup = null): array
{
    $sumup ??= distribution_sumup_sold($pdo);
    $rows  = [];
    $total = [];
    foreach (distribution_product_items($pdo, $product) as $item) {
        $s      = distribution_item_summary($pdo, (int) $product['id'], $item['variant_id'], $sumup);
        $rows[] = $item + $s;
        foreach ($s as $k => $v) $total[$k] = ($total[$k] ?? 0) + $v;
    }
    return ['items' => $rows, 'total' => $total];
}

/**
 * Every product that has distribution records (a batch or anything handed out),
 * each with its ledger — the "all products at a glance" table.
 *
 * @return list<array{product: array, items: list<array>, total: array<string,int>}>
 */
function distribution_overview(PDO $pdo, ?array $sumup = null): array
{
    $ids = array_map('intval', $pdo->query(
        'SELECT product_id FROM distribution_batches UNION SELECT product_id FROM distribution_allocations'
    )->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) return [];

    $sumup ??= distribution_sumup_sold($pdo);
    $out   = [];
    foreach (distribution_products($pdo) as $p) {
        if (!in_array((int) $p['id'], $ids, true)) continue;
        $product = distribution_product($pdo, (int) $p['id']);
        if (!$product) continue;
        $out[] = ['product' => $product] + distribution_product_summary($pdo, $product, $sumup);
    }
    return $out;
}

// ── Distributors ───────────────────────────────────────────────────────────────

/**
 * Validates distributor fields. The company number is required because it is
 * printed on the hand-over protocol.
 *
 * @return string|null error message, or null when fine
 */
function distribution_distributor_error(string $name, string $company_number, ?string $email): ?string
{
    if (trim($name) === '')           return 'Моля въведете име на дистрибутора.';
    if (trim($company_number) === '') return 'Моля въведете ЕИК / Булстат — той се отпечатва в протокола.';
    if (mb_strlen($company_number) > 20) return 'ЕИК / Булстат е твърде дълъг (до 20 знака).';
    if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return 'Имейлът не изглежда правилен.';
    return null;
}

function distribution_create_distributor(PDO $pdo, string $name, string $company_number, ?string $contact_name, ?string $address, ?string $email, ?string $notes = null): int
{
    $pdo->prepare(
        'INSERT INTO distribution_distributors (name, company_number, contact_name, address, email, notes) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$name, $company_number, $contact_name, $address, $email, $notes]);
    return (int) $pdo->lastInsertId();
}

function distribution_update_distributor(PDO $pdo, int $id, string $name, string $company_number, ?string $contact_name, ?string $address, ?string $email, ?string $notes = null): void
{
    $pdo->prepare(
        'UPDATE distribution_distributors SET name = ?, company_number = ?, contact_name = ?, address = ?, email = ?, notes = ? WHERE id = ?'
    )->execute([$name, $company_number, $contact_name, $address, $email, $notes, $id]);
}

/**
 * Archive (hide from the pickers) or bring back distributors. Their records
 * stay; a distributor is never deleted because protocols and sales point at it.
 *
 * @param int[] $ids
 * @return int rows changed
 */
function distribution_set_distributors_active(PDO $pdo, array $ids, bool $active): int
{
    $ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
    if (!$ids) return 0;
    $in   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("UPDATE distribution_distributors SET active = ? WHERE id IN ($in)");
    $stmt->execute(array_merge([$active ? 1 : 0], $ids));
    return $stmt->rowCount();
}

/**
 * What a distributor holds of one item (or of the whole product when $whole):
 * handed to them, reported sold, still unsold.
 *
 * @return array{allocated:int, sold:int, unsold:int}
 */
function distribution_distributor_stock(PDO $pdo, int $distributor_id, int $product_id, ?int $variant_id, bool $whole = false): array
{
    [$where, $params] = _distribution_scope($product_id, $variant_id, $whole);

    $a = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM distribution_allocations WHERE distributor_id = ? AND destination = 'distributor' AND $where");
    $a->execute(array_merge([$distributor_id], $params));
    $allocated = (int) $a->fetchColumn();

    $s = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM distribution_sales WHERE distributor_id = ? AND $where");
    $s->execute(array_merge([$distributor_id], $params));
    $sold = (int) $s->fetchColumn();

    return ['allocated' => $allocated, 'sold' => $sold, 'unsold' => $allocated - $sold];
}

/**
 * Sold quantity of a product split by whether the distributor has paid.
 *
 * @return array{paid_qty:int, unpaid_qty:int}
 */
function distribution_distributor_payment_summary(PDO $pdo, int $distributor_id, int $product_id): array
{
    $stmt = $pdo->prepare(
        'SELECT payment_received, COALESCE(SUM(quantity), 0) FROM distribution_sales
          WHERE distributor_id = ? AND product_id = ? GROUP BY payment_received'
    );
    $stmt->execute([$distributor_id, $product_id]);
    $out = ['paid_qty' => 0, 'unpaid_qty' => 0];
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $paid => $qty) {
        $out[(int) $paid ? 'paid_qty' : 'unpaid_qty'] = (int) $qty;
    }
    return $out;
}

// ── Batches ────────────────────────────────────────────────────────────────────

/** Serialises stock changes of one product inside the caller's transaction. */
function _distribution_lock_product(PDO $pdo, int $product_id): void
{
    $pdo->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE')->execute([$product_id]);
}

/** Runs $fn in a transaction (or the caller's), returning its result. */
function _distribution_tx(PDO $pdo, callable $fn): array
{
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $result = $fn();
        if (!empty($result['ok'])) {
            $pdo->commit();
        } else {
            $pdo->rollBack();
        }
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('distribution: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Записът не можа да бъде запазен. Моля опитайте отново.'];
    }
}

/** A date the admin typed, as Y-m-d, or null when it isn't a real date. */
function distribution_date(?string $value): ?string
{
    $value = trim((string) $value);
    $d     = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

/** @return array{ok: bool, id?: int, error?: string} */
function distribution_create_batch(PDO $pdo, int $product_id, ?int $variant_id, int $quantity, string $produced_on, ?string $notes = null): array
{
    if ($quantity <= 0) return ['ok' => false, 'error' => 'Количеството трябва да е поне 1.'];
    if (!distribution_date($produced_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата.'];
    if ($err = distribution_item_error($pdo, $product_id, $variant_id)) return ['ok' => false, 'error' => $err];

    $pdo->prepare('INSERT INTO distribution_batches (product_id, variant_id, quantity, produced_on, notes) VALUES (?, ?, ?, ?, ?)')
        ->execute([$product_id, $variant_id, $quantity, $produced_on, $notes]);
    return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
}

/**
 * Correct a batch. A smaller quantity is refused when it would leave less
 * produced than is already handed out.
 *
 * @return array{ok: bool, error?: string}
 */
function distribution_update_batch(PDO $pdo, int $id, int $quantity, string $produced_on, ?string $notes = null): array
{
    if ($quantity <= 0) return ['ok' => false, 'error' => 'Количеството трябва да е поне 1.'];
    if (!distribution_date($produced_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата.'];

    return _distribution_tx($pdo, function () use ($pdo, $id, $quantity, $produced_on, $notes): array {
        $stmt = $pdo->prepare('SELECT product_id, variant_id, quantity FROM distribution_batches WHERE id = ?');
        $stmt->execute([$id]);
        $batch = $stmt->fetch();
        if (!$batch) return ['ok' => false, 'error' => 'Партидата не е намерена.'];

        $pid = (int) $batch['product_id'];
        $vid = $batch['variant_id'] !== null ? (int) $batch['variant_id'] : null;
        _distribution_lock_product($pdo, $pid);

        $produced_others = distribution_total_produced($pdo, $pid, $vid) - (int) $batch['quantity'];
        $allocated       = distribution_total_allocated($pdo, $pid, $vid);
        if ($produced_others + $quantity < $allocated) {
            $min = $allocated - $produced_others;
            return ['ok' => false, 'error' => "Не може да намалите партидата под вече разпределеното количество. Най-малко: {$min} бр."];
        }

        $pdo->prepare('UPDATE distribution_batches SET quantity = ?, produced_on = ?, notes = ? WHERE id = ?')
            ->execute([$quantity, $produced_on, $notes, $id]);
        return ['ok' => true];
    });
}

/**
 * Delete a batch entered by mistake. Refused when the other batches wouldn't
 * cover what is already handed out.
 *
 * @return array{ok: bool, error?: string}
 */
function distribution_delete_batch(PDO $pdo, int $id): array
{
    return _distribution_tx($pdo, function () use ($pdo, $id): array {
        $stmt = $pdo->prepare('SELECT product_id, variant_id, quantity FROM distribution_batches WHERE id = ?');
        $stmt->execute([$id]);
        $batch = $stmt->fetch();
        if (!$batch) return ['ok' => false, 'error' => 'Партидата не е намерена.'];

        $pid = (int) $batch['product_id'];
        $vid = $batch['variant_id'] !== null ? (int) $batch['variant_id'] : null;
        _distribution_lock_product($pdo, $pid);

        $produced_others = distribution_total_produced($pdo, $pid, $vid) - (int) $batch['quantity'];
        $allocated       = distribution_total_allocated($pdo, $pid, $vid);
        if ($produced_others < $allocated) {
            return ['ok' => false, 'error' => "Не може да изтриете партидата: без нея ще останат {$produced_others} бр. произведени, а вече са разпределени {$allocated} бр. Първо изтрийте или намалете разпределенията."];
        }

        $pdo->prepare('DELETE FROM distribution_batches WHERE id = ?')->execute([$id]);
        return ['ok' => true];
    });
}

// ── Allocations ────────────────────────────────────────────────────────────────

/**
 * Take $quantity back out of the online shop: shrink the newest 'online'
 * records first (removing any that reach 0) and lower live shop stock by the
 * same amount. The caller checks availability and holds the transaction.
 */
function _distribution_drain_online(PDO $pdo, int $product_id, ?int $variant_id, int $quantity): void
{
    if ($quantity <= 0) return;
    [$where, $params] = _distribution_scope($product_id, $variant_id);
    $stmt = $pdo->prepare("SELECT id, quantity FROM distribution_allocations WHERE destination = 'online' AND $where ORDER BY id DESC");
    $stmt->execute($params);

    $remaining = $quantity;
    foreach ($stmt->fetchAll() as $row) {
        if ($remaining <= 0) break;
        $take = min($remaining, (int) $row['quantity']);
        $left = (int) $row['quantity'] - $take;
        if ($left > 0) {
            $pdo->prepare('UPDATE distribution_allocations SET quantity = ? WHERE id = ?')->execute([$left, $row['id']]);
        } else {
            $pdo->prepare('DELETE FROM distribution_allocations WHERE id = ?')->execute([$row['id']]);
        }
        $remaining -= $take;
    }
    distribution_adjust_online_stock($pdo, $product_id, $variant_id, -$quantity);
}

/**
 * $quantity items come off the shop shelf: live stock goes down by all of
 * them; the 'online' records cover what they can, the unallocated pool
 * ($available) the rest. Same rule for a distributor, a sale in person, a
 * sample and a write-off, on a new record and on a correction that raises one.
 * The caller holds the transaction and the product lock.
 *
 * @return string|null the error to show, or null when done
 */
function _distribution_take_from_shop(PDO $pdo, int $product_id, ?int $variant_id, int $quantity, int $available): ?string
{
    $live = distribution_online_stock($pdo, $product_id, $variant_id);
    if ($quantity > $live) {
        return "В магазина в момента има само " . max(0, $live) . " бр. — не може да извадите {$quantity} бр. Махнете отметката, ако бройките не са от магазина, или първо поправете наличността в магазина (горе, „Поправи наличността“).";
    }
    $in_records = distribution_total_allocated($pdo, $product_id, $variant_id, 'online');
    $from_pool  = $quantity - min($quantity, $in_records);
    if ($from_pool > $available) {
        return 'Няма толкова неразпределени бройки. Налични: ' . max(0, $available) . ' бр. Добавете партида, ако има нова стока.';
    }
    _distribution_drain_online($pdo, $product_id, $variant_id, $quantity - $from_pool);
    if ($from_pool > 0) distribution_adjust_online_stock($pdo, $product_id, $variant_id, -$from_pool);
    return null;
}

/**
 * $quantity items go back onto the shop shelf — the reverse of
 * _distribution_take_from_shop(): live stock goes up, and the newest 'online'
 * record grows by them (a new 'online' record when there is none), so they
 * count as in the shop rather than unallocated.
 */
function _distribution_return_to_shop(PDO $pdo, int $product_id, ?int $variant_id, int $quantity, string $on): void
{
    if ($quantity <= 0) return;
    [$where, $params] = _distribution_scope($product_id, $variant_id);
    $stmt = $pdo->prepare("SELECT id FROM distribution_allocations WHERE destination = 'online' AND $where ORDER BY id DESC LIMIT 1");
    $stmt->execute($params);
    if ($row_id = $stmt->fetchColumn()) {
        $pdo->prepare('UPDATE distribution_allocations SET quantity = quantity + ? WHERE id = ?')->execute([$quantity, $row_id]);
    } else {
        $price = $pdo->prepare('SELECT price_eur FROM products WHERE id = ?');
        $price->execute([$product_id]);
        $pdo->prepare(
            "INSERT INTO distribution_allocations (product_id, variant_id, destination, quantity, unit_price_eur, allocated_on)
             VALUES (?, ?, 'online', ?, ?, ?)"
        )->execute([$product_id, $variant_id, $quantity, (float) $price->fetchColumn(), $on]);
    }
    distribution_adjust_online_stock($pdo, $product_id, $variant_id, $quantity);
}

/**
 * Hand out stock of an item.
 *
 * $use_shop_stock is the per-entry checkbox on the form (ticked by default for
 * every destination) and means:
 *   - 'online': also add the items to live shop stock (they are now for sale);
 *   - 'distributor', 'personal', 'sample': the items came off the shop shelf —
 *     live stock goes down by all of them; the 'online' records cover what they
 *     can and the unallocated pool the rest.
 * Unticked, every destination takes from the unallocated pool only.
 *
 * Does NOT issue the protocol for a distributor — see distribution_issue_protocol().
 *
 * @return array{ok: bool, id?: int, error?: string}
 */
function distribution_create_allocation(
    PDO $pdo,
    int $product_id,
    ?int $variant_id,
    string $destination,
    ?int $distributor_id,
    int $quantity,
    float $unit_price_eur,
    string $allocated_on,
    ?string $notes = null,
    bool $use_shop_stock = false,
    ?string $sample_recipient = null
): array {
    if (!in_array($destination, DISTRIBUTION_DESTINATIONS, true)) return ['ok' => false, 'error' => 'Моля изберете на кого се дават.'];
    if ($quantity <= 0) return ['ok' => false, 'error' => 'Количеството трябва да е поне 1.'];
    if (!distribution_date($allocated_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата.'];
    if ($err = distribution_item_error($pdo, $product_id, $variant_id)) return ['ok' => false, 'error' => $err];

    if ($destination === 'distributor') {
        if (!$distributor_id) return ['ok' => false, 'error' => 'Моля изберете дистрибутор.'];
        $d = $pdo->prepare('SELECT active FROM distribution_distributors WHERE id = ?');
        $d->execute([$distributor_id]);
        $active = $d->fetchColumn();
        if ($active === false) return ['ok' => false, 'error' => 'Дистрибуторът не е намерен.'];
        if (!(int) $active)    return ['ok' => false, 'error' => 'Този дистрибутор е архивиран. Върнете го от раздел „Дистрибутори“, за да му дадете стока.'];
    } else {
        $distributor_id = null;
    }

    $free             = in_array($destination, DISTRIBUTION_FREE_DESTINATIONS, true);
    $sample_recipient = $destination === 'sample' ? mb_substr(trim((string) $sample_recipient), 0, 150) : null;
    if ($destination === 'sample' && $sample_recipient === '') return ['ok' => false, 'error' => 'Моля напишете на кого са дадени безплатните бройки.'];
    if ($free) $unit_price_eur = 0.0;
    if (!$free && $unit_price_eur <= 0) return ['ok' => false, 'error' => 'Цената за брой трябва да е по-голяма от 0.'];

    return _distribution_tx($pdo, function () use (
        $pdo, $product_id, $variant_id, $destination, $distributor_id, $quantity,
        $unit_price_eur, $allocated_on, $notes, $use_shop_stock, $sample_recipient
    ): array {
        _distribution_lock_product($pdo, $product_id);
        $available = distribution_available($pdo, $product_id, $variant_id);

        if ($use_shop_stock && $destination !== 'online') {
            if ($err = _distribution_take_from_shop($pdo, $product_id, $variant_id, $quantity, $available)) {
                return ['ok' => false, 'error' => $err];
            }
        } elseif ($quantity > $available) {
            $hint = $destination === 'online' ? '' : ' Ако бройките са взети от онлайн магазина, сложете отметката „Извади ги и от наличността в онлайн магазина“.';
            return ['ok' => false, 'error' => 'Няма толкова неразпределени бройки. Налични: ' . max(0, $available) . ' бр. Добавете партида, ако има нова стока.' . $hint];
        }

        $pdo->prepare(
            'INSERT INTO distribution_allocations
                (product_id, variant_id, distributor_id, destination, sample_recipient, quantity, unit_price_eur, allocated_on, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$product_id, $variant_id, $distributor_id, $destination, $sample_recipient, $quantity, $unit_price_eur, $allocated_on, $notes]);
        $id = (int) $pdo->lastInsertId();

        if ($destination === 'online' && $use_shop_stock) {
            distribution_adjust_online_stock($pdo, $product_id, $variant_id, $quantity);
        }
        return ['ok' => true, 'id' => $id];
    });
}

/**
 * Correct an allocation's numbers. Who it went to doesn't change. Refused when
 * it would hand out more than was produced, or leave a distributor with less
 * than they already reported sold.
 *
 * $use_shop_stock is the same checkbox as on a new record (ticked by default)
 * and moves only the difference:
 *   - 'online': live shop stock goes up or down with the record;
 *   - every other destination: a raise takes the extra items off the shop
 *     shelf by the same rule as a new record; a cut puts them back on it.
 * Unticked, the difference comes from / goes back to the unallocated pool only.
 *
 * @return array{ok: bool, error?: string}
 */
function distribution_update_allocation(PDO $pdo, int $id, int $quantity, float $unit_price_eur, string $allocated_on, ?string $notes = null, bool $use_shop_stock = false): array
{
    if ($quantity <= 0) return ['ok' => false, 'error' => 'Количеството трябва да е поне 1.'];
    if (!distribution_date($allocated_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата.'];

    return _distribution_tx($pdo, function () use ($pdo, $id, $quantity, $unit_price_eur, $allocated_on, $notes, $use_shop_stock): array {
        $stmt = $pdo->prepare('SELECT * FROM distribution_allocations WHERE id = ?');
        $stmt->execute([$id]);
        $a = $stmt->fetch();
        if (!$a) return ['ok' => false, 'error' => 'Записът не е намерен.'];

        $free  = in_array($a['destination'], DISTRIBUTION_FREE_DESTINATIONS, true);
        $price = $free ? 0.0 : $unit_price_eur;
        if (!$free && $price <= 0) return ['ok' => false, 'error' => 'Цената за брой трябва да е по-голяма от 0.'];

        $pid = (int) $a['product_id'];
        $vid = $a['variant_id'] !== null ? (int) $a['variant_id'] : null;
        _distribution_lock_product($pdo, $pid);

        if ($a['destination'] === 'distributor') {
            $held = distribution_distributor_stock($pdo, (int) $a['distributor_id'], $pid, $vid);
            if ($quantity < $held['sold']) {
                return ['ok' => false, 'error' => "Дистрибуторът вече е продал {$held['sold']} бр. — не може да намалите под това количество."];
            }
        }

        $delta     = $quantity - (int) $a['quantity'];
        $available = distribution_available($pdo, $pid, $vid);
        $online    = $a['destination'] === 'online';
        $from_shop = $use_shop_stock && !$online && $delta > 0;

        if (!$from_shop && $delta > $available) {
            $max  = $available + (int) $a['quantity'];
            $hint = $online ? '' : ' Ако допълнителните бройки са взети от онлайн магазина, сложете отметката „Разликата е от онлайн магазина“.';
            return ['ok' => false, 'error' => "Няма толкова неразпределени бройки. Най-много: {$max} бр." . $hint];
        }
        if ($use_shop_stock && $online && $delta < 0) {
            $live = distribution_online_stock($pdo, $pid, $vid);
            if (-$delta > $live) {
                return ['ok' => false, 'error' => 'В магазина в момента има само ' . max(0, $live) . ' бр. — не може да извадите ' . (-$delta) . ' бр. Махнете отметката, ако бройките вече не са в магазина.'];
            }
        }

        // Shop moves first — they only touch 'online' rows, never this one
        // unless it is itself 'online', and then only live stock moves.
        if ($use_shop_stock && $delta !== 0) {
            if ($online) {
                distribution_adjust_online_stock($pdo, $pid, $vid, $delta);
            } elseif ($delta > 0) {
                if ($err = _distribution_take_from_shop($pdo, $pid, $vid, $delta, $available)) {
                    return ['ok' => false, 'error' => $err];
                }
            } else {
                _distribution_return_to_shop($pdo, $pid, $vid, -$delta, $allocated_on);
            }
        }

        $pdo->prepare('UPDATE distribution_allocations SET quantity = ?, unit_price_eur = ?, allocated_on = ?, notes = ? WHERE id = ?')
            ->execute([$quantity, $price, $allocated_on, $notes, $id]);
        return ['ok' => true];
    });
}

/**
 * Delete an allocation entered by mistake. The items go back to the
 * unallocated pool; live shop stock is left alone. Refused when a
 * distributor would be left with less than they already reported sold.
 *
 * When the row was on a hand-over protocol, the protocol is re-created under
 * the same number for the rows still on it, or — when it was the only row —
 * its PDF is deleted and the number is not used again.
 *
 * $root is the site root (the documents/ folder lives under it).
 *
 * @return array{ok: bool, error?: string, protocol?: array{number: string, removed: bool, ok: bool, error?: string}}
 */
function distribution_delete_allocation(PDO $pdo, int $id, string $root): array
{
    $r = _distribution_tx($pdo, function () use ($pdo, $id): array {
        $stmt = $pdo->prepare('SELECT * FROM distribution_allocations WHERE id = ?');
        $stmt->execute([$id]);
        $a = $stmt->fetch();
        if (!$a) return ['ok' => false, 'error' => 'Записът не е намерен.'];

        $pid = (int) $a['product_id'];
        $vid = $a['variant_id'] !== null ? (int) $a['variant_id'] : null;
        _distribution_lock_product($pdo, $pid);

        if ($a['destination'] === 'distributor') {
            $held = distribution_distributor_stock($pdo, (int) $a['distributor_id'], $pid, $vid);
            if ($held['allocated'] - (int) $a['quantity'] < $held['sold']) {
                return ['ok' => false, 'error' => "Не може да изтриете това даване: дистрибуторът вече е отчел {$held['sold']} бр. продадени. Първо изтрийте или намалете продажбите му в раздел „Продажби“."];
            }
        }

        $pdo->prepare('DELETE FROM distribution_allocations WHERE id = ?')->execute([$id]);
        return ['ok' => true, 'row' => $a];
    });
    if (!$r['ok']) return $r;

    $a = $r['row'];
    $out = ['ok' => true];
    if ($a['protocol_number'] !== null) {
        $stmt = $pdo->prepare("SELECT id FROM distribution_allocations WHERE protocol_number = ? AND destination = 'distributor' ORDER BY id LIMIT 1");
        $stmt->execute([(int) $a['protocol_number']]);
        $left = (int) $stmt->fetchColumn();
        $number = (string) $a['protocol_formatted_number'];
        if ($left) {
            $p = distribution_issue_protocol($pdo, $left, $root);
            $out['protocol'] = ['number' => $number, 'removed' => false, 'ok' => $p['ok']] + (isset($p['error']) ? ['error' => $p['error']] : []);
        } else {
            $path = (string) $a['protocol_file_path'];
            // Only ever a file under documents/distribution_protocols/ — never follow a path elsewhere.
            if ($path !== '' && str_starts_with($path, 'documents/distribution_protocols/') && !str_contains($path, '..')) {
                $abs = rtrim($root, '/') . '/' . $path;
                if (is_file($abs)) @unlink($abs);
            }
            $out['protocol'] = ['number' => $number, 'removed' => true, 'ok' => true];
        }
    }
    return $out;
}

/**
 * Free samples or a write-off for several items in one go — e.g. one pack of
 * each series for a partner. Either every line is saved or none is: the first
 * line that can't be (not enough stock, wrong item) cancels the lot and its
 * error names the item.
 *
 * @param 'sample'|'writeoff' $destination
 * @param list<array{product_id:int, variant_id:?int, quantity:int}> $lines lines with quantity 0 are skipped
 * @return array{ok: bool, count?: int, quantity?: int, error?: string}
 */
function distribution_give_out_many(
    PDO $pdo,
    string $destination,
    array $lines,
    string $allocated_on,
    ?string $sample_recipient = null,
    ?string $notes = null,
    bool $use_shop_stock = false
): array {
    if (!in_array($destination, DISTRIBUTION_FREE_DESTINATIONS, true)) {
        return ['ok' => false, 'error' => 'Моля изберете „Безплатни мостри“ или „Отписване“.'];
    }
    // Checked once here, so the error doesn't name one product as if only it were wrong.
    if (!distribution_date($allocated_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата.'];
    if ($destination === 'sample' && trim((string) $sample_recipient) === '') {
        return ['ok' => false, 'error' => 'Моля напишете на кого са дадени безплатните бройки.'];
    }
    $todo = [];
    foreach ($lines as $l) {
        $q = (int) ($l['quantity'] ?? 0);
        if ($q < 0) return ['ok' => false, 'error' => 'Броят не може да е отрицателен.'];
        if ($q === 0) continue;
        $todo[] = ['product_id' => (int) $l['product_id'], 'variant_id' => !empty($l['variant_id']) ? (int) $l['variant_id'] : null, 'quantity' => $q];
    }
    if (!$todo) return ['ok' => false, 'error' => 'Въведете брой поне за един продукт.'];

    // Lock products in id order, so two admins saving at once can't deadlock.
    usort($todo, fn($a, $b) => [$a['product_id'], (int) $a['variant_id']] <=> [$b['product_id'], (int) $b['variant_id']]);

    return _distribution_tx($pdo, function () use ($pdo, $destination, $todo, $allocated_on, $sample_recipient, $notes, $use_shop_stock): array {
        foreach ($todo as $l) {
            $r = distribution_create_allocation(
                $pdo, $l['product_id'], $l['variant_id'], $destination, null, $l['quantity'], 0.0,
                $allocated_on, $notes, $use_shop_stock, $sample_recipient
            );
            if (!$r['ok']) {
                $label = distribution_item_label($pdo, $l['product_id'], $l['variant_id']);
                return ['ok' => false, 'error' => '„' . $label . '“: ' . $r['error'] . ' Нищо не е записано.'];
            }
        }
        return ['ok' => true, 'count' => count($todo), 'quantity' => array_sum(array_column($todo, 'quantity'))];
    });
}

/**
 * Hand several items — other products, other variants — to the same recipient
 * in one go, e.g. three books to one distributor. Same rules as
 * distribution_create_allocation() for each line; either every line is saved or
 * none is, and the error names the item that stopped it. For a distributor, issue
 * one protocol for all of them: distribution_issue_protocol($pdo, $ids[0], $root, $ids).
 *
 * @param list<array{product_id:int, variant_id:?int, quantity:int, unit_price_eur?:float}> $lines quantity 0 is skipped
 * @return array{ok: bool, ids?: list<int>, quantity?: int, error?: string}
 */
function distribution_allocate_items(
    PDO $pdo,
    array $lines,
    string $destination,
    ?int $distributor_id,
    string $allocated_on,
    ?string $notes = null,
    bool $use_shop_stock = false,
    ?string $sample_recipient = null
): array {
    $todo = _distribution_item_lines($lines);
    if (is_string($todo)) return ['ok' => false, 'error' => $todo];

    return _distribution_tx($pdo, function () use (
        $pdo, $todo, $destination, $distributor_id, $allocated_on, $notes, $use_shop_stock, $sample_recipient
    ): array {
        $ids = [];
        foreach ($todo as $l) {
            $r = distribution_create_allocation(
                $pdo, $l['product_id'], $l['variant_id'], $destination, $distributor_id, $l['quantity'],
                $l['unit_price_eur'], $allocated_on, $notes, $use_shop_stock, $sample_recipient
            );
            if (!$r['ok']) return ['ok' => false, 'error' => _distribution_line_error($pdo, $l, $r['error'], count($todo))];
            $ids[] = $r['id'];
        }
        return ['ok' => true, 'ids' => $ids, 'quantity' => array_sum(array_column($todo, 'quantity'))];
    });
}

/**
 * Lines of a multi-item form, cleaned: quantity > 0 only, the same item twice
 * merged, in product/variant order (so locks are always taken in the same order
 * and two admins saving at once can't deadlock). A string is the error to show.
 *
 * @return list<array{product_id:int, variant_id:?int, quantity:int, unit_price_eur:float}>|string
 */
function _distribution_item_lines(array $lines): array|string
{
    $todo = [];
    foreach ($lines as $l) {
        $q = (int) ($l['quantity'] ?? 0);
        if ($q < 0) return 'Броят не може да е отрицателен.';
        if ($q === 0) continue;
        $pid = (int) ($l['product_id'] ?? 0);
        $vid = !empty($l['variant_id']) ? (int) $l['variant_id'] : null;
        $key = $pid . '_' . (int) $vid;
        if (isset($todo[$key])) {
            $todo[$key]['quantity'] += $q;
        } else {
            $todo[$key] = ['product_id' => $pid, 'variant_id' => $vid, 'quantity' => $q, 'unit_price_eur' => (float) ($l['unit_price_eur'] ?? 0)];
        }
    }
    if (!$todo) return 'Изберете продукт и въведете брой поне на един ред.';
    $todo = array_values($todo);
    usort($todo, fn($a, $b) => [$a['product_id'], (int) $a['variant_id']] <=> [$b['product_id'], (int) $b['variant_id']]);
    return $todo;
}

/** The error of one line of a multi-line save, naming the item when there are several. */
function _distribution_line_error(PDO $pdo, array $line, string $error, int $count): string
{
    if ($count < 2) return $error;
    return '„' . distribution_item_label($pdo, $line['product_id'], $line['variant_id']) . '“: ' . $error . ' Нищо не е записано.';
}

// ── Hand-over protocol ─────────────────────────────────────────────────────────

/** Next protocol number (includes/document_numbers.php). */
function distribution_next_protocol_number(PDO $pdo): int
{
    return document_sequence_next($pdo, 'distribution_protocol');
}

/** The fields DistributionProtocolGenerator prints, for one allocation row. */
function distribution_protocol_fields(PDO $pdo, array $allocation, array $rows = []): array
{
    $d = $pdo->prepare('SELECT * FROM distribution_distributors WHERE id = ?');
    $d->execute([(int) $allocation['distributor_id']]);
    $distributor = $d->fetch() ?: [];

    $label = fn(array $a): string => distribution_item_label(
        $pdo, (int) $a['product_id'], $a['variant_id'] !== null ? (int) $a['variant_id'] : null
    );
    // One line per allocation on the protocol (several when variants were handed over together).
    $lines = array_map(fn(array $a): array => [
        'item_name'      => $label($a),
        'quantity'       => (int) $a['quantity'],
        'unit_price_eur' => (float) $a['unit_price_eur'],
    ], $rows ?: [$allocation]);

    return [
        'distributor_name'    => (string) ($distributor['name'] ?? ''),
        'distributor_eik'     => (string) ($distributor['company_number'] ?? ''),
        'distributor_contact' => (string) ($distributor['contact_name'] ?? ''),
        'distributor_address' => (string) ($distributor['address'] ?? ''),
        'item_name'           => $lines[0]['item_name'],
        'allocated_on'        => (string) $allocation['allocated_on'],
        'quantity'            => $lines[0]['quantity'],
        'unit_price_eur'      => $lines[0]['unit_price_eur'],
        'lines'               => $lines,
    ];
}

/**
 * Create — or, after an edit, re-create under the same number — the hand-over
 * protocol PDF of a distributor allocation, and record it on the row.
 *
 * $root is the site root (the documents/ folder lives under it).
 *
 * @return array{ok: bool, number?: string, error?: string}
 */
function distribution_issue_protocol(PDO $pdo, int $allocation_id, string $root, array $with_ids = []): array
{
    require_once __DIR__ . '/documents/DistributionProtocolGenerator.php';

    $stmt = $pdo->prepare('SELECT * FROM distribution_allocations WHERE id = ?');
    $stmt->execute([$allocation_id]);
    $a = $stmt->fetch();
    if (!$a || $a['destination'] !== 'distributor') {
        return ['ok' => false, 'error' => 'Протокол се издава само при даване на дистрибутор.'];
    }

    // The rows on this protocol: everything already under its number, or — for a new
    // one — this row plus the others handed to the same distributor with it.
    if ($a['protocol_number'] !== null) {
        $stmt = $pdo->prepare("SELECT * FROM distribution_allocations WHERE protocol_number = ? AND destination = 'distributor' ORDER BY id");
        $stmt->execute([(int) $a['protocol_number']]);
        $rows = $stmt->fetchAll() ?: [$a];
    } else {
        $rows   = [$a];
        $others = array_values(array_diff(array_map('intval', $with_ids), [$allocation_id]));
        if ($others) {
            $in   = implode(',', array_fill(0, count($others), '?'));
            $stmt = $pdo->prepare(
                "SELECT * FROM distribution_allocations
                  WHERE id IN ($in) AND destination = 'distributor' AND distributor_id = ? AND protocol_number IS NULL ORDER BY id"
            );
            $stmt->execute(array_merge($others, [(int) $a['distributor_id']]));
            $rows = array_merge($rows, $stmt->fetchAll());
        }
    }

    try {
        if ($a['protocol_number'] !== null && $a['protocol_file_path']) {
            $number    = (int) $a['protocol_number'];
            $formatted = (string) $a['protocol_formatted_number'];
            $rel_path  = (string) $a['protocol_file_path'];
        } else {
            $number    = distribution_next_protocol_number($pdo);
            $formatted = str_pad((string) $number, 5, '0', STR_PAD_LEFT);
            $year      = substr((string) $a['allocated_on'], 0, 4);
            $rel_path  = 'documents/distribution_protocols/' . $year . '/' . $formatted . '.pdf';
        }

        $abs = rtrim($root, '/') . '/' . $rel_path;
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0755, true)) {
            throw new RuntimeException('cannot create ' . dirname($abs));
        }
        $pdf = (new DistributionProtocolGenerator())->generate(
            distribution_protocol_fields($pdo, $a, $rows), [], ['formatted_number' => $formatted]
        );
        if (file_put_contents($abs, $pdf) === false) {
            throw new RuntimeException('cannot write ' . $abs);
        }

        $ids = array_map(fn($r) => (int) $r['id'], $rows);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare(
            "UPDATE distribution_allocations
                SET protocol_number = ?, protocol_formatted_number = ?, protocol_file_path = ?, protocol_generated_at = NOW()
              WHERE id IN ($in)"
        )->execute(array_merge([$number, $formatted, $rel_path], $ids));
    } catch (Throwable $e) {
        error_log('distribution: protocol for allocation ' . $allocation_id . ' failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Протоколът не можа да бъде създаден. Опитайте пак с бутона „Създай протокола отново“.'];
    }
    return ['ok' => true, 'number' => $formatted];
}

// ── Distributor sales ──────────────────────────────────────────────────────────

/**
 * Record items a distributor reports as sold. Refused when it is more than they
 * still hold of that item.
 *
 * @return array{ok: bool, id?: int, error?: string}
 */
function distribution_record_sale(
    PDO $pdo,
    int $distributor_id,
    int $product_id,
    ?int $variant_id,
    int $quantity,
    string $sale_date,
    bool $payment_received,
    ?string $payment_received_on = null,
    ?string $notes = null
): array {
    if (!$distributor_id) return ['ok' => false, 'error' => 'Моля изберете дистрибутор.'];
    if ($quantity <= 0) return ['ok' => false, 'error' => 'Количеството трябва да е поне 1.'];
    if (!distribution_date($sale_date)) return ['ok' => false, 'error' => 'Моля въведете валидна дата на продажба.'];
    if ($payment_received && !distribution_date((string) $payment_received_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата на плащане.'];
    if ($err = distribution_item_error($pdo, $product_id, $variant_id)) return ['ok' => false, 'error' => $err];

    $held = distribution_distributor_stock($pdo, $distributor_id, $product_id, $variant_id);
    if ($quantity > $held['unsold']) {
        return ['ok' => false, 'error' => "Дистрибуторът има само {$held['unsold']} бр. непродадени от този продукт."];
    }

    $pdo->prepare(
        'INSERT INTO distribution_sales (product_id, variant_id, distributor_id, quantity, sale_date, payment_received, payment_received_on, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $product_id, $variant_id, $distributor_id, $quantity, $sale_date,
        $payment_received ? 1 : 0, $payment_received ? $payment_received_on : null, $notes,
    ]);
    return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
}

/**
 * Record a distributor's sales of several items — other products, other variants
 * — at once. Either every line is saved or none is; the error names the item.
 *
 * @param list<array{product_id:int, variant_id:?int, quantity:int}> $lines quantity 0 is skipped
 * @return array{ok: bool, ids?: list<int>, quantity?: int, error?: string}
 */
function distribution_record_sales_items(
    PDO $pdo,
    int $distributor_id,
    array $lines,
    string $sale_date,
    bool $payment_received,
    ?string $payment_received_on = null,
    ?string $notes = null
): array {
    $todo = _distribution_item_lines($lines);
    if (is_string($todo)) return ['ok' => false, 'error' => $todo];

    return _distribution_tx($pdo, function () use (
        $pdo, $distributor_id, $todo, $sale_date, $payment_received, $payment_received_on, $notes
    ): array {
        $ids = [];
        foreach ($todo as $l) {
            _distribution_lock_product($pdo, $l['product_id']);
            $r = distribution_record_sale($pdo, $distributor_id, $l['product_id'], $l['variant_id'], $l['quantity'], $sale_date, $payment_received, $payment_received_on, $notes);
            if (!$r['ok']) return ['ok' => false, 'error' => _distribution_line_error($pdo, $l, $r['error'], count($todo))];
            $ids[] = $r['id'];
        }
        return ['ok' => true, 'ids' => $ids, 'quantity' => array_sum(array_column($todo, 'quantity'))];
    });
}

/**
 * Every distributor's numbers, all products together or one product:
 * distributor_id => allocated, sold, unsold, paid_qty, unpaid_qty.
 *
 * @return array<int, array{allocated:int, sold:int, unsold:int, paid_qty:int, unpaid_qty:int}>
 */
function distribution_distributor_totals(PDO $pdo, ?int $product_id = null): array
{
    $pw  = $product_id ? ' AND product_id = ?' : '';
    $arg = $product_id ? [$product_id] : [];
    $out = [];
    $blank = ['allocated' => 0, 'sold' => 0, 'unsold' => 0, 'paid_qty' => 0, 'unpaid_qty' => 0];

    $a = $pdo->prepare("SELECT distributor_id, SUM(quantity) FROM distribution_allocations WHERE destination = 'distributor'$pw GROUP BY distributor_id");
    $a->execute($arg);
    foreach ($a->fetchAll(PDO::FETCH_KEY_PAIR) as $d => $q) $out[(int) $d] = ['allocated' => (int) $q] + $blank;

    $s = $pdo->prepare("SELECT distributor_id, payment_received, SUM(quantity) q FROM distribution_sales WHERE 1 = 1$pw GROUP BY distributor_id, payment_received");
    $s->execute($arg);
    foreach ($s->fetchAll() as $r) {
        $d = (int) $r['distributor_id'];
        $out[$d] ??= $blank;
        $out[$d]['sold'] += (int) $r['q'];
        $out[$d][(int) $r['payment_received'] ? 'paid_qty' : 'unpaid_qty'] += (int) $r['q'];
    }
    foreach ($out as &$o) $o['unsold'] = $o['allocated'] - $o['sold'];
    return $out;
}

/**
 * What each distributor still holds, per item: distributor_id => "<product>_<variant or 0>" => unsold.
 * Items they hold none of are left out.
 *
 * @return array<int, array<string,int>>
 */
function distribution_distributor_holdings(PDO $pdo): array
{
    $held = [];
    $a = $pdo->query("SELECT distributor_id, product_id, COALESCE(variant_id, 0) v, SUM(quantity) q FROM distribution_allocations
                       WHERE destination = 'distributor' GROUP BY distributor_id, product_id, COALESCE(variant_id, 0)");
    foreach ($a->fetchAll() as $r) $held[(int) $r['distributor_id']][$r['product_id'] . '_' . $r['v']] = (int) $r['q'];
    $s = $pdo->query('SELECT distributor_id, product_id, COALESCE(variant_id, 0) v, SUM(quantity) q FROM distribution_sales
                       GROUP BY distributor_id, product_id, COALESCE(variant_id, 0)');
    foreach ($s->fetchAll() as $r) {
        $k = $r['product_id'] . '_' . $r['v'];
        $held[(int) $r['distributor_id']][$k] = ($held[(int) $r['distributor_id']][$k] ?? 0) - (int) $r['q'];
    }
    foreach ($held as $d => $items) {
        $held[$d] = array_filter($items, fn($q) => $q > 0);
        if (!$held[$d]) unset($held[$d]);
    }
    return $held;
}

/** @return array{ok: bool, error?: string} */
function distribution_update_sale(PDO $pdo, int $id, int $quantity, string $sale_date, bool $payment_received, ?string $payment_received_on = null, ?string $notes = null): array
{
    if ($quantity <= 0) return ['ok' => false, 'error' => 'Количеството трябва да е поне 1.'];
    if (!distribution_date($sale_date)) return ['ok' => false, 'error' => 'Моля въведете валидна дата на продажба.'];
    if ($payment_received && !distribution_date((string) $payment_received_on)) return ['ok' => false, 'error' => 'Моля въведете валидна дата на плащане.'];

    $stmt = $pdo->prepare('SELECT * FROM distribution_sales WHERE id = ?');
    $stmt->execute([$id]);
    $sale = $stmt->fetch();
    if (!$sale) return ['ok' => false, 'error' => 'Продажбата не е намерена.'];

    $held = distribution_distributor_stock(
        $pdo, (int) $sale['distributor_id'], (int) $sale['product_id'],
        $sale['variant_id'] !== null ? (int) $sale['variant_id'] : null
    );
    $max = $held['unsold'] + (int) $sale['quantity'];
    if ($quantity > $max) return ['ok' => false, 'error' => "Дистрибуторът има само {$max} бр. непродадени от този продукт."];

    $pdo->prepare(
        'UPDATE distribution_sales SET quantity = ?, sale_date = ?, payment_received = ?, payment_received_on = ?, notes = ? WHERE id = ?'
    )->execute([$quantity, $sale_date, $payment_received ? 1 : 0, $payment_received ? $payment_received_on : null, $notes, $id]);
    return ['ok' => true];
}

/**
 * Delete a sale entered by mistake (paid or not). The items count as unsold
 * by that distributor again.
 *
 * @return array{ok: bool, error?: string}
 */
function distribution_delete_sale(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('DELETE FROM distribution_sales WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->rowCount() ? ['ok' => true] : ['ok' => false, 'error' => 'Продажбата не е намерена.'];
}

/**
 * Mark several sales paid (on $paid_on) or unpaid at once. Sales already in
 * that state keep their own payment date.
 *
 * @param int[] $ids
 * @return int rows changed
 */
function distribution_set_sales_paid(PDO $pdo, array $ids, bool $paid, string $paid_on): int
{
    $ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    if ($paid) {
        $stmt = $pdo->prepare("UPDATE distribution_sales SET payment_received = 1, payment_received_on = ? WHERE payment_received = 0 AND id IN ($in)");
        $stmt->execute(array_merge([$paid_on], $ids));
    } else {
        $stmt = $pdo->prepare("UPDATE distribution_sales SET payment_received = 0, payment_received_on = NULL WHERE payment_received = 1 AND id IN ($in)");
        $stmt->execute($ids);
    }
    return $stmt->rowCount();
}

/**
 * Whether any distribution record points at these products — such products
 * must not be deleted for good (their history would go with them).
 *
 * @param int[] $product_ids
 * @return int[] the ids that have records
 */
function distribution_products_with_records(PDO $pdo, array $product_ids): array
{
    $ids = array_values(array_filter(array_map('intval', $product_ids), fn($v) => $v > 0));
    if (!$ids) return [];
    $in  = implode(',', array_fill(0, count($ids), '?'));
    try {
        $stmt = $pdo->prepare(
            "SELECT product_id FROM distribution_batches WHERE product_id IN ($in)
             UNION SELECT product_id FROM distribution_allocations WHERE product_id IN ($in)
             UNION SELECT product_id FROM distribution_sales WHERE product_id IN ($in)"
        );
        $stmt->execute(array_merge($ids, $ids, $ids));
    } catch (PDOException $e) {
        return []; // tables not created yet (migration 041 not run)
    }
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Whether any distribution record points at this variant. */
function distribution_variant_has_records(PDO $pdo, int $variant_id): bool
{
    try {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM distribution_batches WHERE variant_id = ?
             UNION SELECT 1 FROM distribution_allocations WHERE variant_id = ?
             UNION SELECT 1 FROM distribution_sales WHERE variant_id = ? LIMIT 1'
        );
        $stmt->execute([$variant_id, $variant_id, $variant_id]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

/** The kinds of record the „Записи“ tab offers and lists. */
const DISTRIBUTION_RECORD_KINDS = ['personal', 'distributor', 'dist_sale', 'online', 'gift'];

/** The record kind of an allocation's destination (samples and write-offs are both „gift“). */
function distribution_record_kind(string $destination): string
{
    return in_array($destination, DISTRIBUTION_FREE_DESTINATIONS, true) ? 'gift' : $destination;
}

/**
 * Every hand-over and every distributor sale in one list, newest first — the
 * „Всички записи“ list. Each row is the DB row plus:
 *   source  'allocation' | 'sale'
 *   kind    one of DISTRIBUTION_RECORD_KINDS
 *   date    the record's date (allocated_on / sale_date)
 *   distributor_name, product_name, variant_label
 *
 * Filters (all optional): product_id, variant_id, kind, distributor_id,
 * unpaid (only distributor sales still waiting for payment).
 *
 * @param array{product_id?:int, variant_id?:int, kind?:string, distributor_id?:int, unpaid?:bool} $f
 * @return list<array<string,mixed>>
 */
function distribution_records(PDO $pdo, array $f = []): array
{
    $kind   = in_array($f['kind'] ?? '', DISTRIBUTION_RECORD_KINDS, true) ? $f['kind'] : '';
    $pid    = (int) ($f['product_id'] ?? 0);
    $vid    = (int) ($f['variant_id'] ?? 0);
    $did    = (int) ($f['distributor_id'] ?? 0);
    $unpaid = !empty($f['unpaid']);
    $names  = 'p.name_bg AS product_name, pv.label_bg AS variant_label';
    $join   = 'JOIN products p ON p.id = %1$s.product_id LEFT JOIN product_variants pv ON pv.id = %1$s.variant_id';
    $rows   = [];

    // Hand-overs — none when only distributor sales are asked for.
    if ($kind !== 'dist_sale' && !$unpaid) {
        $where = ['1 = 1']; $params = [];
        if ($pid) { $where[] = 'a.product_id = ?'; $params[] = $pid; }
        if ($vid) { $where[] = 'a.variant_id = ?'; $params[] = $vid; }
        if ($did) { $where[] = 'a.distributor_id = ?'; $params[] = $did; }
        if ($kind === 'gift') {
            $where[] = "a.destination IN ('sample', 'writeoff')";
        } elseif ($kind !== '') {
            $where[] = 'a.destination = ?'; $params[] = $kind;
        }
        $stmt = $pdo->prepare(
            "SELECT a.*, d.name AS distributor_name, $names FROM distribution_allocations a
               LEFT JOIN distribution_distributors d ON d.id = a.distributor_id " . sprintf($join, 'a')
            . ' WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = $r + ['source' => 'allocation', 'kind' => distribution_record_kind((string) $r['destination']), 'date' => substr((string) $r['allocated_on'], 0, 10)];
        }
    }

    // Distributor sales.
    if ($kind === '' || $kind === 'dist_sale') {
        $where = ['1 = 1']; $params = [];
        if ($pid) { $where[] = 's.product_id = ?'; $params[] = $pid; }
        if ($vid) { $where[] = 's.variant_id = ?'; $params[] = $vid; }
        if ($did) { $where[] = 's.distributor_id = ?'; $params[] = $did; }
        if ($unpaid) $where[] = 's.payment_received = 0';
        $stmt = $pdo->prepare(
            "SELECT s.*, d.name AS distributor_name, $names FROM distribution_sales s
               JOIN distribution_distributors d ON d.id = s.distributor_id " . sprintf($join, 's')
            . ' WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = $r + ['source' => 'sale', 'kind' => 'dist_sale', 'date' => substr((string) $r['sale_date'], 0, 10)];
        }
    }

    // Newest date first; on the same day, the one entered last first.
    usort($rows, fn($a, $b) => [$b['date'], (string) $b['created_at'], (int) $b['id']] <=> [$a['date'], (string) $a['created_at'], (int) $a['id']]);
    return $rows;
}
