<?php
/**
 * Pure, testable helpers for admin/product-edit.php.
 *
 * The editor inlined all of the POST-to-structure shaping (colour validation,
 * print-area clamping, per-size dimensions, variant-row gallery sanitisation)
 * between request handling, DB writes and ~600 lines of view/JS. These functions
 * take plain arrays in and return plain arrays out — no $_POST, no DB, no globals
 * — so the fiddly validation can be unit-tested and the page stays a thin
 * controller. The one filesystem dependency (checking a gallery image exists) is
 * injected as a predicate so these stay pure.
 */

require_once __DIR__ . '/../config.php'; // slug()

/** Canonical product slug: explicit slug, else EN name, else BG name. */
function product_compute_slug(string $slug_input, string $name_en, string $name_bg): string {
    return slug(trim($slug_input) ?: (trim($name_en) ?: trim($name_bg)));
}

/**
 * Products ticked "Показвай на началната страница" in admin/product-edit.php,
 * in the same order the shop lists them.
 *
 * Inactive products are left out: a hidden product cannot be bought, so putting
 * it on the homepage would be a dead card. admin/products.php surfaces that
 * combination as "★ Начало (скрит, неактивен)" rather than letting it be a
 * silent no-show.
 */
function product_featured_list(PDO $pdo): array {
    return $pdo->query(
        'SELECT * FROM products WHERE active = 1 AND featured = 1 ORDER BY sort_order, id'
    )->fetchAll();
}

/**
 * The cards a product list shows. A variant product with „Показвай всеки вариант
 * като отделна карта“ on (variant_cards) and two or more active variants becomes
 * one card per variant: the product row with that variant's name, description,
 * photo and stock, plus `_card_variant` for templates/product-card.php (its id,
 * stock, photo, ?v= link slug and the product's own name). Every other product
 * stays one card. Presentation only — cart lines still name the product and the
 * variant, as on the product page.
 */
function product_cards_expand(PDO $pdo, array $products): array {
    $split_ids = array_map('intval', array_column(array_filter($products,
        fn($p) => ($p['type'] ?? '') === 'variant' && !empty($p['variant_cards'])), 'id'));
    if (!$split_ids) return $products;

    $in   = implode(',', array_fill(0, count($split_ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM product_variants WHERE product_id IN ($in) AND active = 1 ORDER BY sort_order, id");
    $stmt->execute($split_ids);
    $by_product = [];
    foreach ($stmt->fetchAll() as $pv) $by_product[(int)$pv['product_id']][] = $pv;

    $cards = [];
    foreach ($products as $p) {
        $variants = $by_product[(int)$p['id']] ?? [];
        if (count($variants) < 2) { $cards[] = $p; continue; }
        foreach ($variants as $pv) {
            $cards[] = product_variant_card_row($p, $pv);
        }
    }
    return $cards;
}

/** One variant's card row (see product_cards_expand). Empty variant texts fall back to the product's. */
function product_variant_card_row(array $p, array $pv): array {
    $card = $p;
    $card['name_bg']        = trim((string)($pv['label_bg'] ?? '')) ?: $p['name_bg'];
    $card['name_en']        = trim((string)($pv['label_en'] ?? '')) ?: ($p['name_en'] ?? '');
    $card['description_bg'] = trim(strip_tags((string)($pv['description_bg'] ?? ''))) !== '' ? $pv['description_bg'] : $p['description_bg'];
    $card['description_en'] = trim(strip_tags((string)($pv['description_en'] ?? ''))) !== '' ? $pv['description_en'] : ($p['description_en'] ?? '');
    $card['_card_variant']  = [
        'id'      => (int)$pv['id'],
        'stock'   => (int)$pv['stock'],
        'image'   => (string)($pv['image'] ?? ''),
        'link'    => variant_link_slug($pv),
        'product_name_bg' => (string)$p['name_bg'],
        'product_name_en' => (string)($p['name_en'] ?? ''),
    ];
    return $card;
}

/**
 * Card-rendering support data for variant-type products in $products: each
 * product's representative image (the lowest-sorted active variant that has
 * one), its total stock across active variants, and — for products with exactly
 * ONE active variant — that variant's id. A variant product keeps its own
 * `image` column empty, so without this the card has nothing to show.
 *
 * `single` lets the card treat a one-variant product like a plain product: an
 * "Add to cart" button that posts that variant, instead of a "Choose variant"
 * step with nothing to choose.
 *
 * Scoped to whatever product list is passed in — the full shop catalog, or a
 * handful of featured products — so callers only pay for the products they render.
 *
 * @param array $products Rows with at least 'id' and 'type' keys.
 * @return array{images: array<int,string>, stock: array<int,int>, single: array<int,int>}
 */
function product_variant_support_data(PDO $pdo, array $products): array {
    $images = [];
    $stock  = [];
    $single = [];

    $variant_ids = array_column(array_filter($products, fn($p) => $p['type'] === 'variant'), 'id');
    if (!$variant_ids) {
        return ['images' => $images, 'stock' => $stock, 'single' => $single];
    }

    $in = implode(',', array_fill(0, count($variant_ids), '?'));

    $vi_stmt = $pdo->prepare(
        "SELECT pv.product_id, pv.image
         FROM product_variants pv
         INNER JOIN (
             SELECT product_id, MIN(sort_order) AS min_sort
             FROM product_variants
             WHERE product_id IN ($in) AND active = 1 AND image != ''
             GROUP BY product_id
         ) m ON pv.product_id = m.product_id AND pv.sort_order = m.min_sort
         WHERE pv.active = 1 AND pv.image != ''"
    );
    $vi_stmt->execute($variant_ids);
    foreach ($vi_stmt->fetchAll() as $vi) {
        $images[$vi['product_id']] = $vi['image'];
    }

    $vs_stmt = $pdo->prepare(
        "SELECT product_id, SUM(stock) AS in_stock
         FROM product_variants
         WHERE product_id IN ($in) AND active = 1
         GROUP BY product_id"
    );
    $vs_stmt->execute($variant_ids);
    foreach ($vs_stmt->fetchAll() as $vs) {
        $stock[$vs['product_id']] = (int)$vs['in_stock'];
    }

    $vo_stmt = $pdo->prepare(
        "SELECT product_id, MIN(id) AS only_id
         FROM product_variants
         WHERE product_id IN ($in) AND active = 1
         GROUP BY product_id
         HAVING COUNT(*) = 1"
    );
    $vo_stmt->execute($variant_ids);
    foreach ($vo_stmt->fetchAll() as $vo) {
        $single[(int)$vo['product_id']] = (int)$vo['only_id'];
    }

    return ['images' => $images, 'stock' => $stock, 'single' => $single];
}

/**
 * The one variant of a product that has exactly one active variant, or null.
 *
 * $active_variants is the product's active variant rows (as the product page
 * loads them). With a single variant there is nothing for the buyer to choose,
 * so the page shows it as already selected rather than asking for a choice.
 */
function product_single_variant(array $active_variants): ?array {
    return count($active_variants) === 1 ? reset($active_variants) : null;
}

/**
 * The ?v= value that opens a product page with this variant selected —
 * e.g. /magazin/napkins/?v=semeyni-hroniki for an ad about one variant.
 * Derived from the BG name (Latin letters), so it is the same on BG and EN pages.
 */
function variant_link_slug(array $variant): string {
    return ascii_slug((string)($variant['label_bg'] ?? ''));
}

/**
 * The variant the product page starts on: the first (in sort order) that is in
 * stock, or null when every variant is sold out. Starting on a sold-out variant
 * would make "Add to cart" fail for a buyer who didn't change the choice.
 *
 * With $preorder (the product takes pre-orders) a sold-out product still starts
 * on its first variant, which can then be pre-ordered.
 *
 * $wanted is the page's ?v= value; an unknown or unbuyable one is ignored.
 */
function product_default_variant(array $active_variants, bool $preorder = false, ?string $wanted = null): ?array {
    // ?v=<link slug> (an ad for one variant) starts on that variant if it can be bought.
    $wanted = $wanted !== null ? strtolower(trim($wanted)) : '';
    if ($wanted !== '') {
        foreach ($active_variants as $pv) {
            if (variant_link_slug($pv) === $wanted && ((int)($pv['stock'] ?? 0) > 0 || $preorder)) return $pv;
        }
    }
    foreach ($active_variants as $pv) {
        if ((int)($pv['stock'] ?? 0) > 0) return $pv;
    }
    return $preorder && $active_variants ? reset($active_variants) : null;
}

// ── Pre-orders ────────────────────────────────────────────────────────────────
// A product with preorder_enabled stays buyable once it runs out. Its stock then
// goes below zero: -3 means three pre-ordered items still waiting to be sent.

/** Whether a line sells as a pre-order: nothing left, and the product takes pre-orders. */
function product_is_preorder(array $product, int $available_stock): bool {
    return $available_stock <= 0 && !empty($product['preorder_enabled']);
}

/** The admin's delivery estimate in $lang ('' when none was written). */
function product_preorder_note(array $product, string $lang): string {
    $note = $lang === 'en' ? ($product['preorder_note_en'] ?? '') : ($product['preorder_note_bg'] ?? '');
    if ($lang === 'en' && trim((string)$note) === '') $note = $product['preorder_note_bg'] ?? '';
    return trim((string)$note);
}

/**
 * The sentence the buyer sees next to a pre-order line: the admin's delivery
 * estimate, or a plain "we send it later" when there is none.
 */
function product_preorder_text(array $product, string $lang): string {
    $note = product_preorder_note($product, $lang);
    return $note !== ''
        ? t_or('shop.preorder.ships', 'Изпращаме по-късно: {note}', 'Ships later: {note}', $lang, ['note' => $note])
        : t_or('shop.preorder.ships_default', 'Изпращаме по-късно, щом пристигне.', 'Ships later, as soon as it arrives.', $lang);
}

/** "Предварителна поръчка" / "Pre-order". */
function product_preorder_label(string $lang): string {
    return t_or('shop.preorder.label', 'Предварителна поръчка', 'Pre-order', $lang);
}

/**
 * Live stock of one cart line: the variant's for a variant product, else the
 * product's own.
 */
function product_line_stock(PDO $pdo, array $product, ?int $variant_id): int {
    if (($product['type'] ?? '') === 'variant' && $variant_id) {
        $stmt = $pdo->prepare('SELECT stock FROM product_variants WHERE id = ? AND product_id = ?');
        $stmt->execute([$variant_id, $product['id']]);
        return (int)($stmt->fetchColumn() ?: 0);
    }
    return (int)($product['stock'] ?? 0);
}

/**
 * How many of a line the cart may hold: unlimited for a pre-order, else what is
 * in stock (never below 0).
 */
function product_line_limit(array $product, int $available_stock): int {
    return product_is_preorder($product, $available_stock) ? PHP_INT_MAX : max(0, $available_stock);
}

/**
 * Whether a product can be bought at all: a variant product when any of its
 * active variants has stock (its own `stock` column is unused), any other
 * product by its own stock.
 */
function product_is_in_stock(array $product, array $active_variants = []): bool {
    if (($product['type'] ?? '') === 'variant') {
        return product_default_variant($active_variants) !== null;
    }
    return (int)($product['stock'] ?? 0) > 0;
}

/** Whether the buy button shows: in stock, or out of stock but taking pre-orders. */
function product_can_buy(array $product, array $active_variants = []): bool {
    if (product_is_in_stock($product, $active_variants)) return true;
    if (empty($product['preorder_enabled'])) return false;
    return ($product['type'] ?? '') !== 'variant' || $active_variants !== [];
}

/**
 * Build the 'print' product variant structure from POST fields.
 * Returns the array ready to json_encode (keys: colours, sizes, print_area,
 * custom, size_guide, size_dims). Caller uses ['sizes'] and ['size_guide'] for
 * validation.
 *
 * @param array $post          The submitted fields.
 * @param array $existing_vdata Decoded existing `variants` JSON (size_guide fallback).
 */
function product_build_print_variants(array $post, array $existing_vdata = []): array {
    $colour_names     = $post['colour_name']     ?? [];
    $colour_labels_bg = $post['colour_label_bg'] ?? [];
    $colour_labels_en = $post['colour_label_en'] ?? [];
    $colour_mockups   = $post['colour_mockup']   ?? [];
    $colours = [];
    foreach ($colour_names as $i => $cname) {
        $cname = trim((string)$cname);
        if ($cname === '') continue;
        if (!preg_match('/^[a-zA-Z0-9#\-]{1,32}$/', $cname)) continue;
        $colours[] = [
            'name'     => $cname,
            'label_bg' => trim((string)($colour_labels_bg[$i] ?? '')),
            'label_en' => trim((string)($colour_labels_en[$i] ?? '')),
            'mockup'   => trim((string)($colour_mockups[$i]   ?? '')),
        ];
    }

    $sizes = array_values(array_intersect($post['sizes'] ?? [], ['S', 'M', 'L', 'XL', 'XXL']));

    $print_area = [
        'x' => min(1.0, max(0.0, (float)($post['pa_x'] ?? 28) / 100)),
        'y' => min(1.0, max(0.0, (float)($post['pa_y'] ?? 18) / 100)),
        'w' => min(1.0, max(0.0, (float)($post['pa_w'] ?? 44) / 100)),
        'h' => min(1.0, max(0.0, (float)($post['pa_h'] ?? 50) / 100)),
    ];

    // Per-size dimensions (half-chest width × body length in cm); keep only positive pairs.
    $size_dims  = [];
    $raw_dims_w = $post['size_dim_w'] ?? [];
    $raw_dims_h = $post['size_dim_h'] ?? [];
    foreach (array_keys($raw_dims_w) as $sz) {
        $sz = trim((string)$sz);
        if ($sz === '') continue;
        $w = round((float)($raw_dims_w[$sz] ?? 0), 1);
        $h = round((float)($raw_dims_h[$sz] ?? 0), 1);
        if ($w > 0 && $h > 0) $size_dims[$sz] = ['w' => $w, 'h' => $h];
    }

    $size_guide = trim((string)($post['size_guide_filename'] ?? '')) ?: ($existing_vdata['size_guide'] ?? '');

    return [
        'colours'    => $colours,
        'sizes'      => $sizes,
        'print_area' => $print_area,
        'custom'     => !empty($post['custom_orders']),
        'size_guide' => $size_guide,
        'size_dims'  => $size_dims,
    ];
}

/** Clean the variant attribute-name list: trim, drop empty, cap at 64 chars. */
function product_clean_variant_attributes(array $raw): array {
    $clean = [];
    foreach ($raw as $a) {
        $a = trim((string)$a);
        if ($a !== '' && mb_strlen($a) <= 64) $clean[] = $a;
    }
    return $clean;
}

/**
 * Parse + sanitise 'variant' product rows from POST.
 *
 * Each kept row: id, label_bg, label_en, image (primary), images (gallery, max 8,
 * deduped, filename-validated), stock (clamped at 0 unless $allow_negative_stock),
 * attrs. Rows with an empty BG label are
 * skipped. $image_ok(string $filename): bool keeps only real gallery files and is
 * injected so this function does no filesystem I/O itself.
 */
function product_parse_variant_rows(array $post, callable $image_ok, bool $allow_negative_stock = false): array {
    $vr_ids       = $post['pv_id']       ?? [];
    $vr_labels    = $post['pv_label_bg'] ?? [];
    $vr_labels_en = $post['pv_label_en'] ?? [];
    $vr_images    = $post['pv_images']   ?? []; // JSON per row: {"images":[...],"primary":"..."}
    $vr_stocks    = $post['pv_stock']    ?? [];
    $vr_attrs     = $post['pv_attrs']    ?? []; // JSON strings per row
    $vr_desc_bg   = $post['pv_desc_bg']  ?? []; // rich text per row (admin-written HTML)
    $vr_desc_en   = $post['pv_desc_en']  ?? [];

    $rows = [];
    foreach (array_keys($vr_labels) as $i) {
        $lbl = trim((string)($vr_labels[$i] ?? ''));
        if ($lbl === '') continue;

        $row_attrs = json_decode($vr_attrs[$i] ?? '{}', true);
        if (!is_array($row_attrs)) $row_attrs = [];

        // Parse + sanitise the variant gallery.
        $gal     = json_decode($vr_images[$i] ?? '', true);
        $images  = [];
        $primary = '';
        if (is_array($gal)) {
            foreach ((array)($gal['images'] ?? []) as $f) {
                $f = basename(trim((string)$f));
                if ($f !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $f)
                    && !in_array($f, $images, true) && $image_ok($f)) {
                    $images[] = $f;
                }
                if (count($images) >= 8) break;
            }
            $primary = basename(trim((string)($gal['primary'] ?? '')));
        }
        if ($primary === '' || !in_array($primary, $images, true)) {
            $primary = $images[0] ?? '';
        }

        $rows[] = [
            'id'       => (int)($vr_ids[$i] ?? 0),
            'label_bg' => $lbl,
            'label_en' => trim((string)($vr_labels_en[$i] ?? '')),
            'description_bg' => trim((string)($vr_desc_bg[$i] ?? '')),
            'description_en' => trim((string)($vr_desc_en[$i] ?? '')),
            'image'    => $primary,
            'images'   => $images,
            // Below zero only for a pre-order product, where it counts items still owed.
            'stock'    => $allow_negative_stock ? (int)($vr_stocks[$i] ?? 0) : max(0, (int)($vr_stocks[$i] ?? 0)),
            'attrs'    => $row_attrs,
        ];
    }
    return $rows;
}
