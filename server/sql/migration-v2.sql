-- Nur al-Sadaqa نور الصدقة — v2 migration for EXISTING installs.
-- Fresh installs: schema.sql already contains everything below; do not run both.
-- Idempotent-ish: CREATE TABLE IF NOT EXISTS + INSERT ... ON DUPLICATE KEY
-- no-ops + one enum widening that is safe to re-run. Still: BACK UP FIRST
-- (phpMyAdmin → Export), then import this file once.
-- Contains NO credentials and NO seed users.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Widen content types for learning content kept in content_items.
-- (learning_items below is the structured trilingual home for new items;
--  this keeps older tooling able to tag lesson/hikma/habit rows too.)
ALTER TABLE content_items
  MODIFY COLUMN type ENUM('ayah','dua','hadith','adhkar','post','lesson','hikma','habit') NOT NULL;

-- Families: a named group joined by a code shown once (only its hash stored).
CREATE TABLE IF NOT EXISTS families (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                  VARCHAR(100) NOT NULL,
  join_code_hash        CHAR(64) NOT NULL,  -- sha256(code + app_key)
  created_by_app_user_id BIGINT UNSIGNED NULL, -- no FK: app_users references families
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_families_join_code (join_code_hash),
  KEY idx_families_creator (created_by_app_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public app accounts. SEPARATE from admin `users`: an app account can
-- never reach /admin. Accounts are optional; the app works fully signed out.
CREATE TABLE IF NOT EXISTS app_users (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email             VARCHAR(190) NOT NULL,
  password_hash     VARCHAR(255) NOT NULL,
  display_name      VARCHAR(80) NOT NULL DEFAULT '',
  lang              ENUM('ar','fr','en') NOT NULL DEFAULT 'ar',
  mode              ENUM('kids','standard','elder') NOT NULL DEFAULT 'standard',
  family_id         BIGINT UNSIGNED NULL,
  is_active         TINYINT(1) NOT NULL DEFAULT 1,
  email_verified_at DATETIME NULL,  -- no mailer in v2; column reserved
  last_login_at     DATETIME NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_app_users_email (email),
  KEY idx_app_users_family (family_id),
  CONSTRAINT fk_app_users_family FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mosques: public submissions land as 'pending' and are NEVER auto-published.
-- Only 'verified' rows are returned by the public API.
CREATE TABLE IF NOT EXISTS mosques (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name_ar       VARCHAR(190) NOT NULL,
  name_fr       VARCHAR(190) NULL,
  wilaya        VARCHAR(100) NOT NULL,
  commune       VARCHAR(100) NOT NULL DEFAULT '',
  address       VARCHAR(300) NULL,
  lat           DECIMAL(10,7) NULL,
  lng           DECIMAL(10,7) NULL,
  imam_name     VARCHAR(120) NULL,
  muezzin_name  VARCHAR(120) NULL,
  iqamah_offsets JSON NULL,  -- {"fajr":20,"dhuhr":15,"asr":15,"maghrib":10,"isha":15} minutes after adhan
  jumuah_time   TIME NULL,
  contact       VARCHAR(190) NULL,  -- mosque office contact, shown only if verified
  status        ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  submitted_by  BIGINT UNSIGNED NULL,  -- app_users.id, NULL for anonymous submissions
  verified_by   BIGINT UNSIGNED NULL,  -- admin users.id
  verified_at   DATETIME NULL,
  source_note   VARCHAR(500) NULL,     -- how the submitter knows / how admin verified
  ip_hash       CHAR(64) NULL,         -- sha256(ip + app_key), abuse control only
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_mosques_status_wilaya (status, wilaya),
  KEY idx_mosques_status_created (status, created_at),
  CONSTRAINT fk_mosques_submitter FOREIGN KEY (submitted_by) REFERENCES app_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_mosques_verifier  FOREIGN KEY (verified_by)  REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_mosques_lat CHECK (lat IS NULL OR (lat BETWEEN -90 AND 90)),
  CONSTRAINT chk_mosques_lng CHECK (lng IS NULL OR (lng BETWEEN -180 AND 180))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Learning path items (trilingual, scholar-gated like all religious content).
CREATE TABLE IF NOT EXISTS learning_items (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  type        ENUM('lesson','hikma','hadith','habit','dua') NOT NULL,
  title_ar    VARCHAR(255) NOT NULL DEFAULT '',
  title_en    VARCHAR(255) NOT NULL DEFAULT '',
  title_fr    VARCHAR(255) NOT NULL DEFAULT '',
  body_ar     TEXT NULL,
  body_en     TEXT NULL,
  body_fr     TEXT NULL,
  source      VARCHAR(500) NOT NULL DEFAULT '',  -- required before approval
  grading     VARCHAR(255) NULL,                 -- required to approve hadith
  narrator    VARCHAR(255) NULL,                 -- required to approve hadith
  status      ENUM('draft','in_review','approved','rejected') NOT NULL DEFAULT 'draft',
  path        VARCHAR(80) NOT NULL DEFAULT 'general',  -- e.g. foundations, prayer, character
  sort_order  INT NOT NULL DEFAULT 0,
  created_by  BIGINT UNSIGNED NULL,  -- admin users.id
  reviewer_id BIGINT UNSIGNED NULL,  -- scholar_reviewer / owner
  reviewed_at DATETIME NULL,
  review_note TEXT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_learning_status_type (status, type, sort_order),
  KEY idx_learning_path (status, path, sort_order),
  CONSTRAINT fk_learning_creator  FOREIGN KEY (created_by)  REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_learning_reviewer FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Community: DISABLED by default (settings.community_enabled = 0).
-- Pre-moderated, scholar-gated; see docs/COMMUNITY-DESIGN.md.
CREATE TABLE IF NOT EXISTS community_posts (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  author_app_user_id  BIGINT UNSIGNED NOT NULL,
  body                TEXT NOT NULL,
  media_url           VARCHAR(500) NULL,  -- https URL only in v2; no uploads yet
  status              ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  scholar_reviewed_by BIGINT UNSIGNED NULL,  -- admin users.id (scholar_reviewer/owner)
  reviewed_at         DATETIME NULL,
  review_note         TEXT NULL,
  is_flagged          TINYINT(1) NOT NULL DEFAULT 0,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_community_status_created (status, created_at),
  KEY idx_community_author (author_app_user_id, created_at),
  CONSTRAINT fk_community_author   FOREIGN KEY (author_app_user_id)  REFERENCES app_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_community_reviewer FOREIGN KEY (scholar_reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_reports (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  post_id            BIGINT UNSIGNED NOT NULL,
  reporter_app_user_id BIGINT UNSIGNED NULL,
  reason             VARCHAR(500) NOT NULL DEFAULT '',
  status             ENUM('open','reviewed','dismissed') NOT NULL DEFAULT 'open',
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_reports_post (post_id, status),
  CONSTRAINT fk_reports_post     FOREIGN KEY (post_id) REFERENCES community_posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_app_user_id) REFERENCES app_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dhikr reminder preferences (synced for signed-in users; device-local otherwise).
CREATE TABLE IF NOT EXISTS reminder_prefs (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  app_user_id      BIGINT UNSIGNED NOT NULL,
  dhikr            VARCHAR(120) NOT NULL DEFAULT 'subhanallah',
  interval_minutes INT NOT NULL DEFAULT 60,
  quiet_start      TIME NULL,  -- e.g. 22:00, local device time
  quiet_end        TIME NULL,  -- e.g. 06:00
  is_enabled       TINYINT(1) NOT NULL DEFAULT 1,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_reminder_user (app_user_id),
  CONSTRAINT fk_reminder_user FOREIGN KEY (app_user_id) REFERENCES app_users(id) ON DELETE CASCADE,
  CONSTRAINT chk_reminder_interval CHECK (interval_minutes BETWEEN 15 AND 1440)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daily share-image pool (studio): metadata only; images hosted as static
-- files / approved URLs. Only 'approved' rows rotate into the daily set.
CREATE TABLE IF NOT EXISTS daily_images (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title_ar   VARCHAR(255) NOT NULL DEFAULT '',
  title_en   VARCHAR(255) NOT NULL DEFAULT '',
  title_fr   VARCHAR(255) NOT NULL DEFAULT '',
  image_url  VARCHAR(500) NOT NULL,
  caption_ar TEXT NULL,
  caption_en TEXT NULL,
  caption_fr TEXT NULL,
  source     VARCHAR(500) NOT NULL DEFAULT '',
  status     ENUM('draft','in_review','approved','rejected') NOT NULL DEFAULT 'draft',
  sort_order INT NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NULL,
  reviewer_id BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_daily_images_status (status, sort_order),
  CONSTRAINT fk_daily_images_creator  FOREIGN KEY (created_by)  REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_daily_images_reviewer FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fixed-window rate limiting (hashed bucket keys only, no raw IPs).
CREATE TABLE IF NOT EXISTS rate_limits (
  bucket_key   CHAR(64) NOT NULL,
  window_start BIGINT NOT NULL,  -- unix timestamp, window-aligned
  hits         INT NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket_key, window_start),
  KEY idx_rate_limits_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v2 settings defaults. community stays OFF until the owner enables it
-- after scholar moderators are in place (docs/COMMUNITY-DESIGN.md).
INSERT INTO settings (setting_key, setting_value) VALUES
  ('community_enabled', '0'),
  ('app_version', '2.0.0'),
  ('min_supported_version', '1.0.0'),
  ('update_url', ''),
  ('changelog_ar', ''),
  ('changelog_en', ''),
  ('changelog_fr', '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
