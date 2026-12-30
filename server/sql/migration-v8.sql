-- Nur al-Sadaqa v8: public aggregate stats, opt-in heartbeat, download
-- counter, and authenticated progress sync.
-- Run once on existing installs (after migration-v2/v3/v5; there were no
-- v6/v7 database migrations). Fresh installs get all of this via schema.sql.
-- Back up the database first (phpMyAdmin export).
--
-- PRIVACY DESIGN (deliberate):
--   * No IP addresses, no emails, no names, no locations in any v8 table.
--   * Heartbeat is OPT-IN only. The client sends a random install id it
--     generated on-device; the server stores ONLY
--     HMAC-SHA256(install_id, app_key + day) — a hash that ROTATES DAILY,
--     so the same device cannot be linked across days, and the raw id is
--     never stored. Dedupe rows are purged after ~90 days; only the daily
--     aggregate counts (heartbeat_daily) remain long-term.
--   * Downloads are counted as plain aggregate counters + per-day totals.
--   * user_progress is the signed-in user's own JSON, keyed by account id,
--     deleted when the account is deleted (FK CASCADE + anonymisation).

SET NAMES utf8mb4;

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

-- Helpful indexes for stats queries (MariaDB syntax, as in migration-v5).
ALTER TABLE app_users ADD INDEX IF NOT EXISTS idx_app_users_created (created_at);
ALTER TABLE app_users ADD INDEX IF NOT EXISTS idx_app_users_last_login (last_login_at);

-- v8 settings. apk_download_url is where api/download.php redirects after
-- counting; keep it a same-site path or an https://nuralsadaqa.com URL.
-- apk_sha256 stays EMPTY until the owner fills in the real v8 release hash
-- (Admin → Settings) — never publish a guessed hash.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('public_stats_enabled', '1'),
  ('heartbeat_enabled', '1'),
  ('apk_download_url', '/download/nuralsadaqa.apk'),
  ('apk_sha256', ''),
  ('apk_version', '8.0.0')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO stats_counters (counter_key, counter_value) VALUES
  ('apk_downloads', 0)
ON DUPLICATE KEY UPDATE counter_key = counter_key;

-- Version bump for the v8 release (only if still on the v7 value, so an
-- owner who already set something newer is never overwritten).
UPDATE settings SET setting_value = '8.0.0'
 WHERE setting_key IN ('app_version', 'app_version_stable', 'app_version_beta')
   AND setting_value = '7.0.0';

-- v8 social manager seeds (Admin -> Social; api/config.php). Every
-- platform INACTIVE until the owner claims/verifies the account and
-- flips its toggle; inactive links are never published. WhatsApp empty.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('social_links', '{"instagram":{"handle":"@nuralsadaqa","url":"https://www.instagram.com/nuralsadaqa/","active":false},"tiktok":{"handle":"@nuralsadaqa","url":"https://www.tiktok.com/@nuralsadaqa","active":false},"youtube":{"handle":"@nuralsadaqa","url":"https://www.youtube.com/@nuralsadaqa","active":false},"telegram":{"handle":"@nuralsadaqa","url":"https://t.me/nuralsadaqa","active":false},"facebook":{"handle":"@nuralsadaqa","url":"https://www.facebook.com/nuralsadaqa","active":false},"x":{"handle":"@nuralsadaqa","url":"https://x.com/nuralsadaqa","active":false},"whatsapp":{"handle":"","url":"","active":false}}'),
  ('follow_announcement', '{"active":false,"text":{"ar":"تابعنا على منصاتنا الرسمية ليصلك جديد نور الصدقة 🌿","en":"Follow our official accounts for Nur al-Sadaqa updates 🌿","fr":"Suivez nos comptes officiels pour les nouveautés de Nur al-Sadaqa 🌿"},"updated_at":0}')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
