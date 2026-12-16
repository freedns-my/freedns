-- ============================================================================
-- freedns.my - merchant accounts and the merchant console (dash.freedns.my).
--
--   * users.is_merchant      - 1 = account may use the merchant console only; set by an operator.
--   * users.merchant_since   - when the merchant flag was granted.
--   * users.api_rate_limit   - per-account API limit in requests/minute; NULL = global default.
--   * api_rate_limits        - one fixed one-minute window per account for the API limiter
--                              (used by /api.php and the open platform API).
--   * settings.api_rate_limit - global default, 5000 requests/minute per API account.
--
-- Run once on an existing installation (MariaDB 10.11+; ADD COLUMN IF NOT EXISTS is idempotent).
-- Back up the database first: mysqldump ...
-- ============================================================================

SET NAMES utf8mb4;

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `is_merchant` TINYINT(1) NOT NULL DEFAULT 0 AFTER `policy_permanent`,
  ADD COLUMN IF NOT EXISTS `merchant_since` DATETIME DEFAULT NULL AFTER `is_merchant`,
  ADD COLUMN IF NOT EXISTS `api_rate_limit` INT UNSIGNED DEFAULT NULL AFTER `merchant_since`;

CREATE TABLE IF NOT EXISTS `api_rate_limits` (
  `user_id`        INT UNSIGNED NOT NULL,
  `window_started` DATETIME NOT NULL,
  `hits`           INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at`     DATETIME NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `idx_api_rate_window` (`window_started`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Do not overwrite a limit the operator already changed.
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`)
VALUES ('api_rate_limit', '5000', NOW())
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;

-- Verification:
-- SHOW COLUMNS FROM users LIKE 'is_merchant';
-- SHOW COLUMNS FROM users LIKE 'api_rate_limit';
-- SHOW TABLES LIKE 'api_rate_limits';
-- SELECT setting_key, setting_value FROM settings WHERE setting_key = 'api_rate_limit';
