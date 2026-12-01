<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__, 2) . '/includes/couriers/parcel_weight.php';

/**
 * parcel_weight_kg — the weight sent to the courier for a quote.
 *
 * Regression: checkout assumed 0.5 kg per item, so 15 napkin packs (80 g each)
 * were quoted as 7.5 kg instead of 1.2 kg.
 */
#[Group('couriers')]
final class ParcelWeightTest extends TestCase
{
    public function testFifteenNapkinPacksWeighOnePointTwoKg(): void
    {
        $cart = [
            ['product_id' => 1, 'quantity' => 5],
            ['product_id' => 2, 'quantity' => 5],
            ['product_id' => 3, 'quantity' => 5],
        ];
        $this->assertSame(1.2, parcel_weight_kg($cart, [], 80));
    }

    public function testAProductsOwnWeightBeatsTheDefault(): void
    {
        $cart = [['product_id' => 1, 'quantity' => 2], ['product_id' => 2, 'quantity' => 1]];
        $this->assertSame(0.66, parcel_weight_kg($cart, [1 => 300, 2 => 0], 60));
    }

    public function testDonationLinesWeighNothing(): void
    {
        $items = [
            ['product_id' => 1, 'quantity' => 1],
            ['type' => 'donation', 'amount_eur' => 10],
        ];
        $this->assertSame(0.1, parcel_weight_kg($items, [1 => 80], 80)); // 80 g → courier minimum
    }

    public function testNeverBelowTheCourierMinimum(): void
    {
        $this->assertSame(0.1, parcel_weight_kg([['product_id' => 1, 'quantity' => 1]], [1 => 20], 80));
    }

    public function testNothingWeighableKeepsTheOldOneKilo(): void
    {
        $this->assertSame(1.0, parcel_weight_kg([], [], 80));
        $this->assertSame(1.0, parcel_weight_kg([['type' => 'donation', 'amount_eur' => 5]], [], 80));
    }

    public function testDefaultIsEightyGramsWithoutASetting(): void
    {
        $this->assertSame(80, PARCEL_DEFAULT_ITEM_GRAMS);
    }
}
