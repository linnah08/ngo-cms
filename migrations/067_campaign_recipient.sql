-- Who receives a campaign's donations: one of the site's donation recipients
-- (includes/site_extensions.php, donation_recipients()). NULL = the site's
-- default recipient, the organisation itself. A donation line for the campaign
-- is saved with it, so certificates and reports that read the line's recipient
-- count a partner centre's campaign as that partner.
--
-- Numbered 067: 062–066 are taken by the monthly-donations work.
--
-- Plain DDL, portable to MySQL 9 and MariaDB 10.5: the runner skips the
-- "Duplicate column" error on a re-run.

ALTER TABLE campaigns ADD COLUMN recipient VARCHAR(40) NULL;
