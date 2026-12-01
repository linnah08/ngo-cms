-- 046: A shipping weight per product, in grams. Checkout used to assume 0.5 kg
-- for every item and one parcel per product, so a cart of 15 napkin packs
-- (80 g each) was quoted to Speedy as 7.5 kg in 3 parcels. Empty means "use the
-- site default" (Admin → Куриери, setting shipping_item_grams, 80 g out of the box).
--
-- Plain ALTER TABLE (no IF NOT EXISTS — MariaDB-only); migrate.php skips
-- "Duplicate column" on a re-run.

ALTER TABLE products ADD COLUMN weight_g INT UNSIGNED NULL;
