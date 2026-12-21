-- A product with variants can show each variant as its own card in the shop
-- and the homepage featured products (Админ → Продукти → „Показвай всеки вариант
-- като отделна карта“). Presentation only: it stays one product, so stock,
-- orders and reports are unchanged. Off for every existing product.
--
-- Portable to MySQL 9 and MariaDB 10.5.

ALTER TABLE products ADD COLUMN variant_cards TINYINT(1) NOT NULL DEFAULT 0;
