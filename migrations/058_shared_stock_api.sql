-- 058: shared stock over a signed web API (includes/shared_stock.php, api/shared-stock.php).
--
-- On the site that keeps the stock:
-- shared_stock_moves: one row per stock move another site asked for, by its ref.
--   The same ref never moves stock twice. Undo (the selling site's transaction
--   was rolled back) reverses a move and deletes its row.
--   record_only rows are history (card-reader sales taken before this API) that
--   moved nothing. reason 'sumup' rows feed the stock overview's SumUp column.
-- shared_stock_nonces: the one-time nonces of recent signed requests, so a
--   captured request can't be sent again. Rows older than ten minutes are purged.

CREATE TABLE IF NOT EXISTS shared_stock_moves (
    id           INT          NOT NULL AUTO_INCREMENT,
    client       VARCHAR(64)  NOT NULL,
    ref          VARCHAR(120) NOT NULL,
    item         VARCHAR(40)  NOT NULL,
    delta        INT          NOT NULL,
    applied      INT          NOT NULL DEFAULT 0,
    moved        TINYINT(1)   NOT NULL DEFAULT 0,
    reason       VARCHAR(20)  NOT NULL DEFAULT '',
    record_only  TINYINT(1)   NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shared_stock_ref (client, ref),
    INDEX idx_shared_stock_reason (reason)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shared_stock_nonces (
    client      VARCHAR(64) NOT NULL,
    nonce       CHAR(64)    NOT NULL,
    created_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (client, nonce),
    INDEX idx_shared_stock_nonce_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
