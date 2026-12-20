-- freedns.my - GitHub pull requests mirrored for /prs.php, read-only GitHub comments and
-- FreeDNS-only comments (comments made here are never posted back to GitHub).
--
-- Import once: mysql -uroot -p DB < upgrade-prs.sql
-- The PRs and their GitHub comments are refreshed from the public GitHub API by /prs.php on demand
-- and by tools-sync-prs.php on a cron (see README, "GitHub pull requests").

CREATE TABLE IF NOT EXISTS `prs` (
  `number`                     INT UNSIGNED NOT NULL,
  `title`                      VARCHAR(512) NOT NULL DEFAULT '',
  `body`                       MEDIUMTEXT,
  `author_login`               VARCHAR(100) NOT NULL DEFAULT '',
  `author_avatar`              VARCHAR(255) DEFAULT NULL,
  `state`                      VARCHAR(16) NOT NULL DEFAULT 'open',
  `merged`                     TINYINT(1) NOT NULL DEFAULT 0,
  `draft`                      TINYINT(1) NOT NULL DEFAULT 0,
  `labels_json`                MEDIUMTEXT,
  `head_ref`                   VARCHAR(255) DEFAULT NULL,
  `head_sha`                   VARCHAR(64) DEFAULT NULL,
  `base_ref`                   VARCHAR(255) DEFAULT NULL,
  `html_url`                   VARCHAR(255) DEFAULT NULL,
  `created_at`                 DATETIME DEFAULT NULL,
  `updated_at`                 DATETIME DEFAULT NULL,
  `closed_at`                  DATETIME DEFAULT NULL,
  `merged_at`                  DATETIME DEFAULT NULL,
  `commits_count`              INT UNSIGNED NOT NULL DEFAULT 0,
  `additions`                  INT UNSIGNED NOT NULL DEFAULT 0,
  `deletions`                  INT UNSIGNED NOT NULL DEFAULT 0,
  `changed_files`              INT UNSIGNED NOT NULL DEFAULT 0,
  `github_comments_count`      INT UNSIGNED NOT NULL DEFAULT 0,
  `github_review_comments_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `github_discussion_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `files_json`                 LONGTEXT,
  `commits_json`               LONGTEXT,
  `synced_at`                  DATETIME DEFAULT NULL,
  `detail_synced_at`           DATETIME DEFAULT NULL,
  `detail_attempt_at`          DATETIME DEFAULT NULL,
  `detail_error`               VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`number`),
  KEY `idx_prs_state` (`state`, `merged`, `updated_at`),
  KEY `idx_prs_updated` (`updated_at`),
  KEY `idx_prs_detail` (`detail_synced_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pr_github_comments` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pr_number`    INT UNSIGNED NOT NULL,
  `github_id`    BIGINT UNSIGNED NOT NULL,
  `kind`         ENUM('issue','review','review_comment') NOT NULL,
  `author_login` VARCHAR(100) NOT NULL DEFAULT '',
  `body`         MEDIUMTEXT,
  `review_state` VARCHAR(32) DEFAULT NULL,
  `path`         VARCHAR(512) DEFAULT NULL,
  `line`         INT DEFAULT NULL,
  `html_url`     VARCHAR(255) DEFAULT NULL,
  `created_at`   DATETIME DEFAULT NULL,
  `updated_at`   DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pr_github_comment` (`kind`, `github_id`),
  KEY `idx_pr_gh_pr` (`pr_number`, `created_at`),
  CONSTRAINT `fk_pr_gh_pr` FOREIGN KEY (`pr_number`) REFERENCES `prs` (`number`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pr_comments` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pr_number`     INT UNSIGNED NOT NULL,
  `user_id`       INT UNSIGNED NOT NULL,
  `body`          TEXT NOT NULL,
  `status`        ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
  `created_at`    DATETIME NOT NULL,
  `created_ip`    VARCHAR(45) DEFAULT NULL,
  `moderated_by`  VARCHAR(64) DEFAULT NULL,
  `moderated_at`  DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pr_comments_pr` (`pr_number`, `status`, `created_at`),
  KEY `idx_pr_comments_user` (`user_id`, `created_at`),
  CONSTRAINT `fk_pr_comments_pr` FOREIGN KEY (`pr_number`) REFERENCES `prs` (`number`) ON DELETE CASCADE,
  CONSTRAINT `fk_pr_comments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
