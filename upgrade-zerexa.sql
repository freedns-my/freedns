-- ============================================================================
-- freedns.my - Zerexa Domains integration
--
--   domains.provider_email       owner e-mail at Zerexa; frozen at registration so a later
--                                FreeDNS e-mail change cannot lock us out of the name.
--   zerexa_once_grants           lifetime claims for suffixes limited to one registration per
--                                account (fj.kg).  Never cleared by delete/reject/e-mail change.
--   users.zerexa_id / _email / _linked_at
--                                "Sign in with Zerexa" binding (unique issuer subject).
--   settings                     partner / login defaults; API token and OAuth secret are NOT
--                                seeded here and must be entered in the back office.
--
-- Safe to run repeatedly.  Run it before enabling Zerexa in the back office.
-- ============================================================================

SET NAMES utf8mb4;
SET @db := DATABASE();

-- ------------------------------------------------------------------ domains
SET @exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'domains' AND COLUMN_NAME = 'provider_email');
SET @sql := IF(@exists = 0,
  'ALTER TABLE `domains` ADD COLUMN `provider_email` VARCHAR(190) DEFAULT NULL COMMENT ''owner e-mail at the upstream provider''',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------ lifetime claims
CREATE TABLE IF NOT EXISTS zerexa_once_grants (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  zone       VARCHAR(190) NOT NULL,
  email      VARCHAR(190) NOT NULL,
  label      VARCHAR(63)  NOT NULL,
  fqdn       VARCHAR(190) NOT NULL,
  domain_id  INT UNSIGNED DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_zerexa_once (user_id, zone),
  KEY idx_zerexa_once_email (email, zone),
  KEY idx_zerexa_once_fqdn (fqdn),
  KEY idx_zerexa_once_domain (domain_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------------- users
SET @exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'zerexa_id');
SET @sql := IF(@exists = 0,
  'ALTER TABLE `users` ADD COLUMN `zerexa_id` VARCHAR(64) DEFAULT NULL COMMENT ''Zerexa account id (userinfo sub)''',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'zerexa_email');
SET @sql := IF(@exists = 0,
  'ALTER TABLE `users` ADD COLUMN `zerexa_email` VARCHAR(190) DEFAULT NULL COMMENT ''e-mail at Zerexa''',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'zerexa_linked_at');
SET @sql := IF(@exists = 0,
  'ALTER TABLE `users` ADD COLUMN `zerexa_linked_at` DATETIME DEFAULT NULL COMMENT ''when Zerexa was linked''',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users' AND INDEX_NAME = 'uniq_users_zerexa');
SET @sql := IF(@exists = 0,
  'ALTER TABLE `users` ADD UNIQUE KEY `uniq_users_zerexa` (`zerexa_id`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------- settings
INSERT IGNORE INTO settings (setting_key, setting_value, updated_at) VALUES
  ('zerexa_enabled', '0', NOW()),
  ('zerexa_partner_id', 'freednsmy', NOW()),
  ('zerexa_api_base', 'https://nic.fj.kg', NOW()),
  ('zerexa_once_zones', 'fj.kg', NOW()),
  ('zerexa_login_enabled', '1', NOW()),
  ('zerexa_login_allow_signup', '1', NOW()),
  ('zerexa_login_client_id', 'freednsmy', NOW()),
  ('zerexa_login_issuer', 'https://nic.fj.kg', NOW()),
  ('zerexa_login_redirect_uri', 'https://freedns.my/account/zerexa-callback.php', NOW()),
  ('zerexa_login_scopes', 'openid profile email', NOW());
