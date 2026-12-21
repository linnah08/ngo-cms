<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * „Показвай всеки вариант като отделна карта в магазина“ (products.variant_cards):
 * a variant product shows one shop card per active variant, each adding that
 * variant to the cart and linking to the product page with it picked (?v=).
 * Presentation only — still one product with its variant rows.
 */
#[Group('shop')]
#[Group('db')]
final class VariantCardsTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $created_ids = [];

    public static function setUpBeforeClass(): void
    {
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/products.php';
        self::$pdo = get_pdo();
    }

    protected function setUp(): void
    {
        if (!test_db_available()) {
            $this->markTestSkipped('No DB configured (db.config.php missing or unreachable).');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo || !self::$created_ids) return;
        $in = implode(',', array_fill(0, count(self::$created_ids), '?'));
        self::$pdo->prepare("DELETE FROM product_variants WHERE product_id IN ($in)")->execute(self::$created_ids);
        self::$pdo->prepare("DELETE FROM products WHERE id IN ($in)")->execute(self::$created_ids);
        self::$created_ids = [];
    }

    private function product(int $variant_cards, string $type = 'variant'): array
    {
        self::$pdo->prepare(
            'INSERT INTO products (slug,name_bg,name_en,description_bg,description_en,price_eur,stock,active,featured,image,`type`,sort_order,variant_cards)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(['vc-test-' . uniqid(), 'Лафетки', 'Lafetki', 'Карти', 'Cards', 8.00, 0, 1, 0, '', $type, 0, $variant_cards]);
        $id = (int)self::$pdo->lastInsertId();
        self::$created_ids[] = $id;
        return self::$pdo->query("SELECT * FROM products WHERE id = $id")->fetch();
    }

    private function variant(int $product_id, string $label_bg, string $label_en, int $stock, int $sort, int $active = 1, string $desc_bg = ''): int
    {
        self::$pdo->prepare(
            'INSERT INTO product_variants (product_id,label_bg,label_en,description_bg,attributes,stock,active,image,sort_order)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([$product_id, $label_bg, $label_en, $desc_bg, '{}', $stock, $active, "img-$sort.png", $sort]);
        return (int)self::$pdo->lastInsertId();
    }

    public function test_setting_on_gives_one_card_per_active_variant_in_order(): void
    {
        $p = $this->product(1);
        $this->variant((int)$p['id'], 'Очи в Очи', 'Eye to Eye', 34, 2);
        $a = $this->variant((int)$p['id'], 'Ледоразбивачи', 'Icebreakers', 24, 0, 1, '<p>Край на мълчанието</p>');
        $this->variant((int)$p['id'], 'Скрит', 'Hidden', 5, 1, 0);

        $cards = product_cards_expand(self::$pdo, [$p]);

        $this->assertCount(2, $cards);
        $this->assertSame(['Ледоразбивачи', 'Очи в Очи'], array_column($cards, 'name_bg'));
        $this->assertSame('Icebreakers', $cards[0]['name_en']);
        $this->assertSame('<p>Край на мълчанието</p>', $cards[0]['description_bg']);
        $this->assertSame('Карти', $cards[1]['description_bg'], 'no variant description: the product one');
        $this->assertSame(['id' => $a, 'stock' => 24, 'image' => 'img-0.png', 'link' => 'ledorazbivachi',
                           'product_name_bg' => 'Лафетки', 'product_name_en' => 'Lafetki'], $cards[0]['_card_variant']);
        $this->assertSame((int)$p['id'], (int)$cards[0]['id'], 'still the same product');
    }

    public function test_setting_off_keeps_one_card(): void
    {
        $p = $this->product(0);
        $this->variant((int)$p['id'], 'А', 'A', 1, 0);
        $this->variant((int)$p['id'], 'Б', 'B', 1, 1);

        $this->assertSame([$p], product_cards_expand(self::$pdo, [$p]));
    }

    public function test_one_active_variant_keeps_one_card(): void
    {
        $p = $this->product(1);
        $this->variant((int)$p['id'], 'А', 'A', 1, 0);
        $this->variant((int)$p['id'], 'Б', 'B', 1, 1, 0);

        $this->assertSame([$p], product_cards_expand(self::$pdo, [$p]));
    }

    public function test_other_products_keep_their_place(): void
    {
        $before = $this->product(0, 'standard');
        $split  = $this->product(1);
        $after  = $this->product(0, 'standard');
        $this->variant((int)$split['id'], 'А', 'A', 1, 0);
        $this->variant((int)$split['id'], 'Б', 'B', 1, 1);

        $cards = product_cards_expand(self::$pdo, [$before, $split, $after]);

        $this->assertSame([(int)$before['id'], (int)$split['id'], (int)$split['id'], (int)$after['id']],
                          array_map(fn($c) => (int)$c['id'], $cards));
    }

    // ── the card ─────────────────────────────────────────────────────────────

    private function render(array $card, string $lang = 'bg'): string
    {
        $p = $card;
        $variant_images = $variant_stock = $variant_single = [];
        $_show_admin_bar = true;
        $card_removable  = true;
        $card_redirect   = 'shop';
        ob_start();
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-card.php';
        return (string)ob_get_clean();
    }

    private function cardRow(int $stock, int $preorder = 0): array
    {
        $p = ['id' => 77, 'slug' => 'lafetki', 'name_bg' => 'Лафетки', 'name_en' => 'Lafetki',
              'description_bg' => 'Карти', 'description_en' => 'Cards', 'price_eur' => 8.0, 'stock' => 0,
              'image' => '', 'type' => 'variant', 'preorder_enabled' => $preorder,
              'preorder_note_bg' => '', 'preorder_note_en' => ''];
        return product_variant_card_row($p, ['id' => 9, 'label_bg' => 'Семейни Хроники', 'label_en' => 'Family Chronicles',
            'description_bg' => '', 'description_en' => '', 'stock' => $stock, 'image' => 'sh.png']);
    }

    public function test_card_adds_its_variant_and_links_to_it(): void
    {
        $html = $this->render($this->cardRow(3));

        $this->assertStringContainsString('name="variant_id" value="9"', $html);
        $this->assertStringContainsString('/magazin/lafetki/?v=semeyni-hroniki', $html);
        $this->assertStringContainsString('sh.png', $html);
        $this->assertStringContainsString('Семейни Хроники', $html);
        $this->assertStringContainsString('Лафетки', $html, 'the product name above the variant name');
        $this->assertStringContainsString('id="lafetki-semeyni-hroniki"', $html);
        $this->assertStringNotContainsString('Избери вариант', $html);
        $this->assertStringContainsString('Само 3 бр. налични', $html);
    }

    public function test_card_has_no_inline_editing_or_remove(): void
    {
        $html = $this->render($this->cardRow(3));

        $this->assertStringNotContainsString('data-cms-section="product"', $html, 'editing here would change the whole product');
        $this->assertStringNotContainsString('data-cms-id="77"', $html);
        $this->assertStringNotContainsString('om-removable', $html);
        $this->assertStringNotContainsString('om-img-overlay', $html);
    }

    public function test_sold_out_variant_card(): void
    {
        $this->assertStringContainsString('Изчерпан', $this->render($this->cardRow(0)));
        $this->assertStringContainsString('Поръчай предварително', $this->render($this->cardRow(0, 1)));
    }

    public function test_english_card(): void
    {
        $html = $this->render($this->cardRow(10), 'en');

        $this->assertStringContainsString('/en/shop/lafetki/?v=semeyni-hroniki', $html);
        $this->assertStringContainsString('Family Chronicles', $html);
    }
}
