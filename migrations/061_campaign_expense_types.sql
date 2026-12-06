-- Each campaign keeps its own list of expense types („Видове разходи“), set on
-- its admin page. A volunteer expense paid from a campaign points at one of
-- them (expense_type_id); expenses paid from the program or bazaars have no
-- type. A type that is in use is never deleted, only hidden (removed_at), so
-- old expenses keep their name.
--
-- volunteer_expenses.category stays: it holds the receipt reader's own word for
-- the expense (or, on rows from before this migration, one of the six old
-- fixed codes), used to pick a type once the expense's campaign is known.
--
-- Portable to MySQL 9 and MariaDB 10.5.

CREATE TABLE IF NOT EXISTS campaign_expense_types (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  campaign_id  INT UNSIGNED NOT NULL,
  label        VARCHAR(100) NOT NULL,
  label_en     VARCHAR(100) NOT NULL DEFAULT '',
  sort_order   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  removed_at   DATETIME     NULL,
  KEY idx_campaign_expense_types_campaign (campaign_id, sort_order),
  CONSTRAINT fk_campaign_expense_types_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE volunteer_expenses ADD COLUMN expense_type_id INT UNSIGNED NULL;
ALTER TABLE volunteer_expenses ADD KEY idx_volunteer_expenses_type (expense_type_id);
ALTER TABLE volunteer_expenses MODIFY category VARCHAR(60) NULL;

-- Campaigns that already have volunteer expenses get the old types those
-- expenses use, so nothing already shown on a campaign page loses its name.
INSERT INTO campaign_expense_types (campaign_id, label, label_en, sort_order)
SELECT e.campaign_id,
       CASE e.category WHEN 'fee' THEN 'такса' WHEN 'transport' THEN 'транспорт' WHEN 'food' THEN 'храна'
                       WHEN 'dentist' THEN 'зъболекар' WHEN 'bank_account' THEN 'банкова сметка' ELSE 'друго' END,
       CASE e.category WHEN 'fee' THEN 'fee' WHEN 'transport' THEN 'transport' WHEN 'food' THEN 'food'
                       WHEN 'dentist' THEN 'dentist' WHEN 'bank_account' THEN 'bank account' ELSE 'other' END,
       CASE e.category WHEN 'fee' THEN 1 WHEN 'transport' THEN 2 WHEN 'food' THEN 3
                       WHEN 'dentist' THEN 4 WHEN 'bank_account' THEN 5 ELSE 6 END
  FROM volunteer_expenses e
  JOIN campaigns c ON c.id = e.campaign_id
 WHERE e.category IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM campaign_expense_types t WHERE t.campaign_id = e.campaign_id)
 GROUP BY e.campaign_id,
       CASE e.category WHEN 'fee' THEN 'такса' WHEN 'transport' THEN 'транспорт' WHEN 'food' THEN 'храна'
                       WHEN 'dentist' THEN 'зъболекар' WHEN 'bank_account' THEN 'банкова сметка' ELSE 'друго' END,
       CASE e.category WHEN 'fee' THEN 'fee' WHEN 'transport' THEN 'transport' WHEN 'food' THEN 'food'
                       WHEN 'dentist' THEN 'dentist' WHEN 'bank_account' THEN 'bank account' ELSE 'other' END,
       CASE e.category WHEN 'fee' THEN 1 WHEN 'transport' THEN 2 WHEN 'food' THEN 3
                       WHEN 'dentist' THEN 4 WHEN 'bank_account' THEN 5 ELSE 6 END;

UPDATE volunteer_expenses e
  JOIN campaign_expense_types t
    ON t.campaign_id = e.campaign_id
   AND t.label = CASE e.category WHEN 'fee' THEN 'такса' WHEN 'transport' THEN 'транспорт' WHEN 'food' THEN 'храна'
                                 WHEN 'dentist' THEN 'зъболекар' WHEN 'bank_account' THEN 'банкова сметка' ELSE 'друго' END
   SET e.expense_type_id = t.id
 WHERE e.category IS NOT NULL AND e.expense_type_id IS NULL;
