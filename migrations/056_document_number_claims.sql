-- 056: shared document numbering over HTTPS (includes/document_numbers.php).
--
-- document_number_claims: on the site that keeps the counters, one row per number
-- another site took. With a ref (the document it is for, e.g. "LA-20261201-ADD8 invoice")
-- the same request asked again gets the same number back, so a retry leaves no gap.

CREATE TABLE IF NOT EXISTS document_number_claims (
    id          INT          NOT NULL AUTO_INCREMENT,
    client      VARCHAR(64)  NOT NULL,
    type        VARCHAR(40)  NOT NULL,
    ref         VARCHAR(191) NULL,
    number      INT          NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_docnum_claim (client, type, ref),
    INDEX idx_docnum_type (type, number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
