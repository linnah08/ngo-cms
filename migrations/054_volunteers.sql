-- Volunteers module: volunteers reach their page by a personal link (looked up
-- by the sha256 of its token; an encrypted copy lets the admin copy it again), each young person they accompany is a case
-- with a spending limit, and every submission is a numbered report whose
-- receipt photos become expense rows read by Claude or filled in by hand.
--
-- Portable to MySQL 9 and MariaDB 10.5.

CREATE TABLE IF NOT EXISTS volunteers (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(200) NOT NULL,
  email            VARCHAR(200) NOT NULL,
  phone            VARCHAR(50)  NOT NULL DEFAULT '',
  iban             VARCHAR(34)  NULL,
  token_hash       CHAR(64)     NOT NULL,
  token_enc        VARCHAR(255) NULL,
  token_created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  active           TINYINT(1)   NOT NULL DEFAULT 1,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_volunteers_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS volunteer_cases (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  display_name  VARCHAR(100) NOT NULL,
  volunteer_id  INT UNSIGNED NOT NULL,
  limit_eur     DECIMAL(8,2) NULL,
  closed_at     DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_volunteer_cases_volunteer (volunteer_id),
  CONSTRAINT fk_volunteer_cases_volunteer FOREIGN KEY (volunteer_id) REFERENCES volunteers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS volunteer_reports (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  number         INT UNSIGNED NOT NULL,
  volunteer_id   INT UNSIGNED NOT NULL,
  case_id        INT UNSIGNED NOT NULL,
  submitted_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status         ENUM('submitted','reimbursed') NOT NULL DEFAULT 'submitted',
  reimbursed_at  DATETIME     NULL,
  reimbursed_by  INT UNSIGNED NULL,
  form_key       CHAR(32)     NULL,
  UNIQUE KEY uq_volunteer_reports_number (number),
  UNIQUE KEY uq_volunteer_reports_form (volunteer_id, form_key),
  KEY idx_volunteer_reports_status (status),
  CONSTRAINT fk_volunteer_reports_volunteer FOREIGN KEY (volunteer_id) REFERENCES volunteers (id),
  CONSTRAINT fk_volunteer_reports_case FOREIGN KEY (case_id) REFERENCES volunteer_cases (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS volunteer_expenses (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  report_id       INT UNSIGNED NOT NULL,
  photo_path      VARCHAR(255) NOT NULL,
  expense_date    DATE         NULL,
  amount          DECIMAL(8,2) NULL,
  category        VARCHAR(20)  NULL,
  description     VARCHAR(255) NULL,
  receipt_ref     VARCHAR(100) NULL,
  read_status     ENUM('pending','reading','read','failed','manual','edited') NOT NULL DEFAULT 'pending',
  read_attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  read_claimed_at DATETIME     NULL,
  funding_source  VARCHAR(10)  NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_volunteer_expenses_report (report_id),
  KEY idx_volunteer_expenses_read (read_status),
  CONSTRAINT fk_volunteer_expenses_report FOREIGN KEY (report_id) REFERENCES volunteer_reports (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
