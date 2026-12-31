-- Extend the existing blocklist with the country kind (Cloudflare CF-IPCountry).
-- Run once on installations created before this change:
--   mysql -u USER -p DB_NAME < upgrade-blocklist-countries.sql
ALTER TABLE `blocklist`
  MODIFY `kind` ENUM('email','ip','country') NOT NULL;

ALTER TABLE `blocklist_events`
  MODIFY `kind` ENUM('email','ip','country') NOT NULL;
