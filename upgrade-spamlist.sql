-- SpamList integration: one row per target uploaded to SpamList.
-- Import once on existing installations:
--   mysql -u USER -p DB_NAME < upgrade-spamlist.sql
CREATE TABLE IF NOT EXISTS spamlist_uploads (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  target_type      VARCHAR(16)     NOT NULL,
  target_value     VARCHAR(255)    NOT NULL,
  target_hash      CHAR(64)        NOT NULL,
  source_type      VARCHAR(16)     NOT NULL DEFAULT '',
  source_id        BIGINT UNSIGNED DEFAULT NULL,
  report_public_id VARCHAR(64)     DEFAULT NULL,
  entity_public_id VARCHAR(64)     DEFAULT NULL,
  http_status      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status           VARCHAR(16)     NOT NULL DEFAULT 'pending',
  error_text       VARCHAR(500)    DEFAULT NULL,
  payload_json     MEDIUMTEXT      DEFAULT NULL,
  idempotency_key  VARCHAR(100)    DEFAULT NULL,
  attempts         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at       DATETIME        NOT NULL,
  updated_at       DATETIME        NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_spamlist_target (target_hash),
  KEY idx_spamlist_status (status),
  KEY idx_spamlist_source (source_type, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
