-- freedns.my - domain validity: 180 -> 360 days (proposal)
--
-- Existing installations store renewal_days = '180' in the settings table. The PHP fallback only
-- applies when no row exists, so this statement is what moves an already-configured installation
-- to the new default. A customised value (anything other than 180) is intentionally left alone.
--
-- This does NOT move the expiry date of names that already exist. New names registered after this
-- change, and future renewals of any renewable name, use 360 days from the moment they are issued.

UPDATE settings
   SET setting_value = '360', updated_at = NOW()
 WHERE setting_key = 'renewal_days'
   AND setting_value = '180';
