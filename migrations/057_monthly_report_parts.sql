-- 057: one monthly report for sites that share document numbering.
--
-- monthly_report_parts : a month another site sent here (includes/reports/shared_report.php).
--   rows         : its report rows [{date, number, label, status, amount, customer, recipient}]
--   documents    : its invoices and certificates [{name, kind}]; the PDFs are in
--                  documents/shared_reports/<client>/<period>/
--   completed_at : set when every document has arrived; until then it is not in the report.
-- monthly_report_sent  : the months whose report this site has emailed, so a month
--                        that arrives later is emailed on its own.

CREATE TABLE IF NOT EXISTS monthly_report_parts (
    id           INT          NOT NULL AUTO_INCREMENT,
    client       VARCHAR(100) NOT NULL,
    period       CHAR(7)      NOT NULL,
    `rows`       JSON         NOT NULL,
    documents    JSON         NOT NULL,
    received_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_report_part (client, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS monthly_report_sent (
    period  CHAR(7)  NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
