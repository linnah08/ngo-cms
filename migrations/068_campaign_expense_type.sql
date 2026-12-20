-- A campaign's hand-typed expenses („Разходи, въведени ръчно“) pick one of the
-- campaign's own expense types, like volunteer expenses paid from it do. Rows
-- from before this have none and keep only their note (label / label_en).
-- A type a row uses is never deleted, only hidden (removed_at), so it keeps
-- its name.
--
-- Portable to MySQL 9 and MariaDB 10.5.

ALTER TABLE campaign_expenses ADD COLUMN expense_type_id INT UNSIGNED NULL;
ALTER TABLE campaign_expenses ADD KEY idx_campaign_expenses_type (expense_type_id);
