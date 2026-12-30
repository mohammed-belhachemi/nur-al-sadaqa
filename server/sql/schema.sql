-- Nur al-Sadaqa نور الصدقة — MySQL 8 / MariaDB 10.4+ schema (v17, fresh installs)
-- Existing installs: run sql/migration-v2.sql, v3, v5, v8, then migration-v17.sql in order
-- instead of re-importing this.
-- Import once via phpMyAdmin (Strato) or: mysql -u USER -p DB < schema.sql
-- Contains NO credentials and NO seed admin user (see tools/create-admin.php).

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS users (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(64)  NOT NULL,
  email         VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('owner','scholar_reviewer','editor') NOT NULL DEFAULT 'editor',
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  totp_secret   VARCHAR(64) NULL,
  totp_enabled  TINYINT(1) NOT NULL DEFAULT 0,
  last_login_at DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS content_items (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  type         ENUM('ayah','dua','hadith','adhkar','post','lesson','hikma','habit') NOT NULL,
  title        VARCHAR(255) NULL,
  arabic       TEXT NOT NULL,
  translation  TEXT NULL,
  transliteration TEXT NULL,
  language     VARCHAR(10) NOT NULL DEFAULT 'ar',
  source       VARCHAR(500) NOT NULL DEFAULT '',
  grading      VARCHAR(255) NULL,           -- e.g. sahih / hasan (required to approve hadith)
  edition      ENUM('hafs','warsh') NULL,    -- Qur'an reading edition, where relevant
  status       ENUM('draft','in_review','approved','rejected','published')
               NOT NULL DEFAULT 'draft',
  created_by   BIGINT UNSIGNED NULL,
  reviewer_id  BIGINT UNSIGNED NULL,         -- scholar_reviewer / owner who decided
  reviewed_at  DATETIME NULL,
  review_note  TEXT NULL,
  external_id  VARCHAR(120) NULL,            -- content-pack item id (idempotent import)
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_content_external (external_id),
  KEY idx_content_status_type (status, type),
  KEY idx_content_created (created_at),
  CONSTRAINT fk_content_creator  FOREIGN KEY (created_by)  REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_content_reviewer FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_pool (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  content_item_id BIGINT UNSIGNED NOT NULL,
  scheduled_date  DATE NOT NULL,
  channel         ENUM('telegram','instagram','web') NOT NULL DEFAULT 'web',
  status          ENUM('scheduled','sent','failed','cancelled') NOT NULL DEFAULT 'scheduled',
  approved_by     BIGINT UNSIGNED NULL,
  sent_at         DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_daily_pool_slot (scheduled_date, channel, content_item_id),
  KEY idx_daily_pool_date_channel (scheduled_date, channel, status),
  CONSTRAINT fk_daily_pool_content  FOREIGN KEY (content_item_id) REFERENCES content_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_daily_pool_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public transparency ledger. Deliberately NO donor name/contact columns.
CREATE TABLE IF NOT EXISTS donations_ledger (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_date      DATE NOT NULL,
  amount          DECIMAL(14,2) NOT NULL,
  currency        CHAR(3) NOT NULL DEFAULT 'DZD',
  method_category ENUM('bank_transfer','baridimob','cash','online','other') NOT NULL DEFAULT 'other',
  purpose         VARCHAR(255) NOT NULL DEFAULT '',
  public_note     VARCHAR(500) NULL,
  created_by      BIGINT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ledger_date (entry_date),
  CONSTRAINT fk_ledger_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_ledger_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feature_requests (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(100) NULL,
  email      VARCHAR(190) NULL,
  category   VARCHAR(50) NOT NULL DEFAULT 'general',
  message    TEXT NOT NULL,
  status     ENUM('new','reviewing','planned','done','declined') NOT NULL DEFAULT 'new',
  ip_hash    CHAR(64) NULL,  -- sha256(ip + app_key), for rate limiting only
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_feature_status (status, created_at),
  KEY idx_feature_ip_time (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Manual Hijri date corrections (e.g. official moon-sighting announcements).
CREATE TABLE IF NOT EXISTS hijri_overrides (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  gregorian_date      DATE NOT NULL,
  hijri_date          VARCHAR(30) NOT NULL,  -- e.g. 1448-09-01
  hijri_label         VARCHAR(120) NULL,     -- e.g. 1 Ramadan 1448
  announcement_source VARCHAR(500) NOT NULL DEFAULT '',
  created_by          BIGINT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hijri_gregorian (gregorian_date),
  CONSTRAINT fk_hijri_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  setting_key   VARCHAR(100) NOT NULL,
  setting_value TEXT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key),
  CONSTRAINT fk_settings_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     BIGINT UNSIGNED NULL,
  action      VARCHAR(100) NOT NULL,
  entity_type VARCHAR(50) NULL,
  entity_id   BIGINT UNSIGNED NULL,
  details     TEXT NULL,
  ip_hash     CHAR(64) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_created (created_at),
  KEY idx_audit_entity (entity_type, entity_id),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Basic login throttling (hashed identifiers only).
CREATE TABLE IF NOT EXISTS login_attempts (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username_hash CHAR(64) NOT NULL,
  ip_hash       CHAR(64) NOT NULL,
  success       TINYINT(1) NOT NULL DEFAULT 0,
  attempted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_attempts_lookup (username_hash, ip_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Non-secret defaults only. Real links are set in Admin → Settings.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('site_name', 'Nur al-Sadaqa نور الصدقة'),
  ('telegram_url', ''),
  ('instagram_url', ''),
  ('youtube_url', ''),
  ('donation_url', ''),
  ('contact_email', '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

-- ===================== v2 additions =====================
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
  lang              ENUM('ar','en','fr','ur','tr','id','ms','es','de') NOT NULL DEFAULT 'ar',
  mode              ENUM('kids','standard','elder') NOT NULL DEFAULT 'standard',
  family_id         BIGINT UNSIGNED NULL,
  is_active         TINYINT(1) NOT NULL DEFAULT 1,
  email_verified_at DATETIME NULL,  -- set via emailed single-use token (v3)
  deleted_at        DATETIME NULL,  -- anonymised account deletion marker (v3)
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
  external_id VARCHAR(120) NULL,     -- content-pack item id (idempotent import)
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_learning_external (external_id),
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
  ('app_version', '17.1.0'),
  ('min_supported_version', '1.0.0'),
  ('update_url', ''),
  ('changelog_ar', ''),
  ('changelog_en', ''),
  ('changelog_fr', '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

-- ===================== v3 additions =====================
-- Email-verification / password-reset tokens (single-use) and native
-- bearer sessions (purpose 'api_session', multi-use until expiry or
-- revocation). Hash only, never the raw token.
CREATE TABLE IF NOT EXISTS app_user_tokens (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  app_user_id BIGINT UNSIGNED NOT NULL,
  purpose     ENUM('verify_email','password_reset','api_session') NOT NULL,
  token_hash  CHAR(64) NOT NULL,  -- sha256(token + app_key), never the token
  expires_at  DATETIME NOT NULL,  -- verify: +24 h, reset: +1 h, api_session: +180 d
  used_at     DATETIME NULL,      -- email tokens: set atomically on first (only) use;
                                  -- api_session: revocation stamp (logout/reset/delete)
  ip_hash     CHAR(64) NULL,      -- sha256(ip + app_key), abuse control only
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_app_user_tokens_hash (token_hash),
  KEY idx_app_user_tokens_user (app_user_id, purpose, created_at),
  KEY idx_app_user_tokens_expiry (expires_at),
  CONSTRAINT fk_app_user_tokens_user
    FOREIGN KEY (app_user_id) REFERENCES app_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stable/beta update channels (api/version.php; legacy keys above remain
-- the stable fallback for older clients).
INSERT INTO settings (setting_key, setting_value) VALUES
  ('app_version_stable', '17.1.0'),
  ('min_supported_version_stable', '1.0.0'),
  ('update_url_stable', ''),
  ('app_version_beta', '17.1.0'),
  ('min_supported_version_beta', '1.0.0'),
  ('update_url_beta', ''),
  ('changelog_beta_ar', ''),
  ('changelog_beta_en', ''),
  ('changelog_beta_fr', '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

-- v5: in-app announcements (owner control centre) + feature flags.
CREATE TABLE IF NOT EXISTS announcements (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title_ar    VARCHAR(190) NOT NULL DEFAULT '',
  body_ar     TEXT NOT NULL,
  body_en     TEXT NULL,
  body_fr     TEXT NULL,
  link_url    VARCHAR(500) NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 0,
  starts_at   DATETIME NULL,
  ends_at     DATETIME NULL,
  created_by  BIGINT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_announcements_active (is_active, starts_at, ends_at),
  CONSTRAINT fk_announcements_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value) VALUES
  ('community_enabled','0'),('announcements_enabled','1'),
  ('flag_studio','1'),('flag_learn','1'),('flag_mosques','1'),
  ('flag_registrations','1'),('flag_community','0'),('flag_donations_link','0'),
  ('app_version_stable','17.1.0'),('min_supported_version_stable','1.0.0')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

-- ===================== v8 additions =====================
-- Public aggregate stats, opt-in heartbeat (daily-rotating hash, no
-- PII/IP), download counter, authenticated progress sync.
-- Aggregate counters (e.g. apk_downloads). One row per counter.
CREATE TABLE IF NOT EXISTS stats_counters (
  counter_key   VARCHAR(64) NOT NULL,
  counter_value BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (counter_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-day download totals per channel (aggregate only, no per-person rows).
CREATE TABLE IF NOT EXISTS download_daily (
  day       DATE NOT NULL,
  channel   VARCHAR(32) NOT NULL DEFAULT 'apk',
  downloads INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, channel),
  KEY idx_download_daily_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Opt-in heartbeat dedupe: one row per device per day, rotating hash only.
-- `day` is the finest time resolution stored — no timestamps, no IPs.
CREATE TABLE IF NOT EXISTS heartbeat_dedupe (
  day           DATE NOT NULL,
  presence_hash CHAR(64) NOT NULL,  -- HMAC(install_id, app_key|day)
  platform      ENUM('android','ios','web','other') NOT NULL DEFAULT 'other',
  PRIMARY KEY (day, presence_hash),
  KEY idx_heartbeat_dedupe_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Long-term daily active-device aggregates (survive dedupe purge).
CREATE TABLE IF NOT EXISTS heartbeat_daily (
  day            DATE NOT NULL,
  platform       ENUM('android','ios','web','other') NOT NULL DEFAULT 'other',
  active_devices INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, platform),
  KEY idx_heartbeat_daily_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Authenticated progress sync: one JSON document per app account.
-- `revision` increments on every save for optimistic-concurrency checks;
-- the client may send base_revision and gets HTTP 409 on a stale write.
CREATE TABLE IF NOT EXISTS user_progress (
  app_user_id       BIGINT UNSIGNED NOT NULL,
  progress_json     LONGTEXT NOT NULL,  -- JSON object, validated + size-capped in PHP
  schema_version    INT UNSIGNED NOT NULL DEFAULT 1,
  revision          BIGINT UNSIGNED NOT NULL DEFAULT 1,
  client_updated_at DATETIME NULL,      -- client's clock, informational only
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (app_user_id),
  CONSTRAINT fk_user_progress_user
    FOREIGN KEY (app_user_id) REFERENCES app_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v8 settings. apk_download_url is where api/download.php redirects after
-- counting; keep it a same-site path or an https://nuralsadaqa.com URL.
-- apk_sha256 stays EMPTY until the owner fills in the real v8 release hash
-- (Admin → Settings) — never publish a guessed hash.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('public_stats_enabled', '1'),
  ('heartbeat_enabled', '1'),
  ('apk_download_url', '/download/nuralsadaqa.apk'),
  ('apk_sha256', ''),
  ('apk_version', '17.1.0')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO stats_counters (counter_key, counter_value) VALUES
  ('apk_downloads', 0)
ON DUPLICATE KEY UPDATE counter_key = counter_key;


-- v8 social manager seeds (Admin -> Social; api/config.php). Every
-- platform INACTIVE until the owner claims/verifies the account and
-- flips its toggle; inactive links are never published. WhatsApp empty.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('social_links', '{"instagram":{"handle":"@nur.alsadaqa","url":"https://www.instagram.com/nur.alsadaqa/","active":true},"tiktok":{"handle":"","url":"","active":false},"youtube":{"handle":"","url":"","active":false},"telegram":{"handle":"@nuralsadaqa","url":"https://t.me/nuralsadaqa","active":true},"facebook":{"handle":"","url":"","active":false},"x":{"handle":"@nuralsadaqa","url":"https://x.com/nuralsadaqa","active":true},"whatsapp":{"handle":"","url":"","active":false}}'),
  ('follow_announcement', '{"active":false,"text":{"ar":"تابعنا على منصاتنا الرسمية ليصلك جديد نور الصدقة 🌿","en":"Follow our official accounts for Nur al-Sadaqa updates 🌿","fr":"Suivez nos comptes officiels pour les nouveautés de Nur al-Sadaqa 🌿"},"updated_at":0}')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
