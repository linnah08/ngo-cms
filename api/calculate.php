<?php
/**
 * Calculate shipping price via the courier API.
 * GET params: courier, delivery_type, city
 * Returns: {"price": float} or {"error": "..."}
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';

// Module switched off in Admin → Модули — the shop does not exist (site's 404).
module_public_guard('shop');
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';

header('Content-Type: application/json; charset=utf-8');

$courier       = strtolower(trim($_GET['courier']       ?? ''));
$delivery_type = strtolower(trim($_GET['delivery_type'] ?? ''));
$city          = trim($_GET['city'] ?? '');
$office_id     = trim($_GET['office_id'] ?? '');

if (!in_array($courier, ['speedy']) || !$city) {
    echo json_encode(['error' => 'missing params']);
    exit;
}

try {
    $class_map = [
        'speedy' => ['includes/couriers/SpeedyCourier.php', 'SpeedyCourier'],
    ];

    [$file, $class] = $class_map[$courier];
    require_once $_SERVER['DOCUMENT_ROOT'] . '/' . $file;

    // Cart weight from each product's own weight (or the site default), one parcel
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/couriers/parcel_weight.php';
    start_session();
    $cart       = $_SESSION['cart'] ?? [];
    $cartParcel = parcel_for_items(get_pdo(), is_array($cart) ? $cart : []);

    // nosemgrep: tainted-object-instantiation — class from the fixed $class_map; courier must be speedy
    $obj = new $class();
    $apiError = null;
    try {
        $parcel = $cartParcel;
        if ($office_id !== '') $parcel['office_id'] = $office_id;
        $price = $obj->calculateShipping($parcel, $city, $delivery_type);
        if ($price > 0) {
            echo json_encode(['price' => round($price, 2)]);
            exit;
        }
        $apiError = 'API returned 0';
    } catch (Throwable $inner) {
        $apiError = $inner->getMessage();
        error_log('calculate.php courier API failed (' . $courier . '): ' . $apiError);
    }

    // Fallback: flat rate from shipping_rates table
    $pdo  = get_pdo();
    $stmt = $pdo->prepare('SELECT rate_eur FROM shipping_rates WHERE courier=? AND delivery_type=?');
    $stmt->execute([$courier, $delivery_type]);
    $rate = $stmt->fetchColumn();
    if ($rate !== false) {
        echo json_encode(['price' => (float)$rate]);
    } else {
        echo json_encode(['error' => 'no rate available']);
    }
} catch (Throwable $e) {
    // The reason goes to the log; a visitor's browser never gets technical details.
    error_log('calculate.php: ' . $e->getMessage());
    echo json_encode(['error' => 'no rate available']);
}
