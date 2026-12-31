-- freedns.my - the blocklist: addresses that may not use the console, and addresses that may not open
-- the site at all. Two kinds in one table so the back office has a single page.
--
--   kind = 'email'  the address MAY register (the registration is recorded), but the console answers 403
--   kind = 'ip'     that address gets a 403 page on the public site (the back office stays reachable)
--   kind = 'country' a visitor country gets a 403 on the public site and in the console

CREATE TABLE IF NOT EXISTS `blocklist` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind`        ENUM('email','ip','country') NOT NULL,
  `value`       VARCHAR(190) NOT NULL,
  `value_norm`  VARCHAR(190) NOT NULL,
  `note`        VARCHAR(190) DEFAULT NULL,
  `active`      TINYINT(1)   NOT NULL DEFAULT 1,
  `hits`        INT UNSIGNED NOT NULL DEFAULT 0,
  `last_hit_at` DATETIME     DEFAULT NULL,
  `created_by`  VARCHAR(64)  DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_block` (`kind`, `value_norm`),
  KEY `idx_block_kind` (`kind`, `active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blocklist_events` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `block_id`   INT UNSIGNED NOT NULL,
  `kind`       ENUM('email','ip','country') NOT NULL,
  `value`      VARCHAR(190) NOT NULL,
  `event`      VARCHAR(32)  NOT NULL,     -- registered | console | site
  `detail`     VARCHAR(255) DEFAULT NULL, -- user name, path, ...
  `ip`         VARCHAR(64)  DEFAULT NULL,
  `created_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ev_block` (`block_id`, `created_at`),
  KEY `idx_ev_event` (`event`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
