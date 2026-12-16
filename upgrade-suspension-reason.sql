-- freedns.my - store the reason shown to a suspended account holder.
--
-- SUSPENDED accounts can still sign in and read the console; mutations are frozen and a red notice
-- shows this reason. Existing bans are backfilled from the audit log (account_auto_banned).
--
-- Run this once on an existing installation. Fresh installs get the column from schema.sql.

ALTER TABLE users
  ADD COLUMN ban_reason VARCHAR(500) DEFAULT NULL AFTER status;
