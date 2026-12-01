-- 047: Partial refunds. An admin can give part of a paid order back (e.g. a
-- shipping charge that was too high) without cancelling it. Each refund is a
-- row here; card refunds go through DSK, bank-transfer ones are recorded after
-- the admin sends the money.
--
-- documents.refund_id ties a credit note to the refund it is for, so one order
-- can have several credit notes (one per refund, plus the full one on
-- cancellation, which keeps refund_id 0). The unique key moves from
-- (order_id, type) to (order_id, type, refund_id); every other document type
-- keeps refund_id 0, so it stays one per order.
--
-- Plain DDL (no IF NOT EXISTS on ALTER — MariaDB-only); migrate.php tracks
-- applied files and skips "Duplicate column" / "already exists".

CREATE TABLE IF NOT EXISTS order_refunds (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    order_id    INT           NOT NULL,
    amount_eur  DECIMAL(10,2) NOT NULL,
    reason      VARCHAR(20)   NOT NULL,
    note        VARCHAR(255)  NULL,
    method      VARCHAR(10)   NOT NULL,
    created_by  VARCHAR(255)  NULL,
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_order_refunds_order (order_id),
    CONSTRAINT fk_order_refunds_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE documents ADD COLUMN refund_id INT NOT NULL DEFAULT 0;
ALTER TABLE documents ADD UNIQUE KEY unique_order_type_refund (order_id, type, refund_id);
ALTER TABLE documents DROP INDEX unique_order_type;
