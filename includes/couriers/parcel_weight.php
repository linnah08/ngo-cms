<?php
/**
 * Parcel weight for a cart or an order — the one place that decides what
 * weight and parcel count go to a courier quote and the label form.
 *
 * Each product has its own weight in grams (products.weight_g); a product
 * without one uses the site default (Admin → Куриери, setting
 * shipping_item_grams, 80 g out of the box). An order always ships as ONE
 * parcel — it used to be one per product, which Speedy prices as separate boxes.
 */

const PARCEL_DEFAULT_ITEM_GRAMS = 80;
const PARCEL_MIN_KG             = 0.1;   // couriers reject lighter parcels
const PARCEL_EMPTY_KG           = 1.0;   // nothing weighable (e.g. a pledge reward) — the old estimate

/** The site's default weight per item, in grams. */
function parcel_default_item_grams(): int
{
    $v = function_exists('setting_get') ? (int)setting_get('shipping_item_grams', '') : 0;
    return $v > 0 ? $v : PARCEL_DEFAULT_ITEM_GRAMS;
}

/**
 * Total weight in kg. Pure: no DB — unit-tested.
 *
 * @param array $items          cart entries or order items (product_id, quantity; donation lines are skipped)
 * @param array $gramsByProduct product_id => weight_g (missing / 0 / null = default)
 * @param int   $defaultGrams   weight for a product without its own
 */
function parcel_weight_kg(array $items, array $gramsByProduct, int $defaultGrams): float
{
    $grams = 0;
    $any   = false;
    foreach ($items as $item) {
        if (($item['type'] ?? '') === 'donation') continue;
        $pid = (int)($item['product_id'] ?? 0);
        if ($pid <= 0) continue;
        $per = (int)($gramsByProduct[$pid] ?? 0);
        if ($per <= 0) $per = $defaultGrams;
        $grams += $per * max(1, (int)($item['quantity'] ?? 1));
        $any = true;
    }
    if (!$any) return PARCEL_EMPTY_KG;
    return max(PARCEL_MIN_KG, round($grams / 1000, 3));
}

/** product_id => weight_g for the products in $items. */
function parcel_product_grams(PDO $pdo, array $items): array
{
    $ids = array_values(array_unique(array_filter(
        array_map(fn($i) => (int)($i['product_id'] ?? 0), $items),
        fn($id) => $id > 0
    )));
    if (!$ids) return [];
    try {
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, weight_g FROM products WHERE id IN ($in)");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['id']] = (int)($r['weight_g'] ?? 0);
        }
        return $out;
    } catch (Throwable $e) {
        return [];   // column not migrated yet — every item uses the default
    }
}

/** ['weight' => kg, 'pack_count' => 1] for a courier quote or label. */
function parcel_for_items(PDO $pdo, array $items): array
{
    return [
        'weight'     => parcel_weight_kg($items, parcel_product_grams($pdo, $items), parcel_default_item_grams()),
        'pack_count' => 1,
    ];
}
