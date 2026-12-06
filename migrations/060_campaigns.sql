-- Several campaigns at once. Each campaign has a goal, a page and a list of
-- expenses; donations (orders.campaign_id) fill its progress bar, and volunteer
-- expenses (volunteer_expenses.campaign_id) plus hand-typed rows
-- (campaign_expenses) show where the money went.
--
-- The single campaign that lived in settings (campaign_*) is kept as the first
-- campaign, with its pledge orders tagged, so its total is not lost.
--
-- Portable to MySQL 9 and MariaDB 10.5.

CREATE TABLE IF NOT EXISTS campaigns (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  slug        VARCHAR(80)  NOT NULL,
  title       VARCHAR(200) NOT NULL,
  title_en    VARCHAR(200) NOT NULL DEFAULT '',
  text        TEXT         NOT NULL,
  text_en     TEXT         NOT NULL,
  image       VARCHAR(255) NOT NULL DEFAULT '',
  goal_eur    DECIMAL(10,2) NOT NULL,
  end_date    DATE         NULL,
  status      ENUM('draft','active','completed') NOT NULL DEFAULT 'draft',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_campaigns_slug (slug),
  KEY idx_campaigns_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_expenses (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  campaign_id   INT UNSIGNED NOT NULL,
  expense_date  DATE         NOT NULL,
  label         VARCHAR(255) NOT NULL,
  label_en      VARCHAR(255) NOT NULL DEFAULT '',
  amount        DECIMAL(10,2) NOT NULL,
  KEY idx_campaign_expenses_campaign (campaign_id),
  CONSTRAINT fk_campaign_expenses_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders ADD COLUMN campaign_id INT UNSIGNED NULL;
ALTER TABLE orders ADD KEY idx_orders_campaign (campaign_id);

ALTER TABLE volunteer_expenses ADD COLUMN campaign_id INT UNSIGNED NULL;
ALTER TABLE volunteer_expenses ADD KEY idx_volunteer_expenses_campaign (campaign_id);

-- The old single campaign, if this site ever had one. Settings are encrypted,
-- so only a placeholder (title '') is made here; campaign_fill_legacy() in
-- includes/campaigns.php fills in its title, goal and state on first use.
INSERT INTO campaigns (slug, title, title_en, text, text_en, image, goal_eur, status)
SELECT 'kampaniya', '', '', '', '', '', 5000, 'completed'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM campaigns WHERE slug = 'kampaniya')
  AND ((SELECT COUNT(*) FROM settings WHERE `key` = 'campaign_title') > 0
       OR (SELECT COUNT(*) FROM campaign_pledges) > 0);

UPDATE orders
   SET campaign_id = (SELECT id FROM campaigns WHERE slug = 'kampaniya')
 WHERE type = 'pledge' AND campaign_id IS NULL;
