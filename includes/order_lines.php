<?php
/**
 * What one order line is worth, in €.
 *
 * Lines have been stored three ways over time: a donation as amount_eur, a shop
 * line as subtotal_eur, and the earliest orders (before April 2026) only as
 * price_eur × quantity. Every place that adds lines up reads them through here,
 * so an old line never counts as 0 €.
 */
function order_line_amount(array $line): float
{
    foreach (['amount_eur', 'subtotal_eur'] as $k) {
        if (isset($line[$k]) && is_numeric($line[$k])) return (float) $line[$k];
    }
    if (isset($line['price_eur']) && is_numeric($line['price_eur'])) {
        $qty = isset($line['quantity']) && is_numeric($line['quantity']) ? (float) $line['quantity'] : 1.0;
        return round((float) $line['price_eur'] * $qty, 2);
    }
    return 0.0;
}
