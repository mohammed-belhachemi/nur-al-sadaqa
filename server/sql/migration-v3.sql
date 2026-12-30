-- Nur al-Sadaqa نور الصدقة — v3 migration for EXISTING installs.
-- Fresh installs: schema.sql already contains everything below; do not run both.
-- Adds: email-verification / password-reset tokens, account-deletion
-- anonymisation marker, six more UI languages, content-pack external ids,
-- stable/beta update channels. BACK UP FIRST (phpMyAdmin → Export, or
-- Admin → Backup), then import this file once.
-- Contains NO credentials and NO seed users. Safe to re-run: CREATE TABLE
-- IF NOT EXISTS + INSERT ... ON DUPLICATE KEY no-ops + idempotent ALTERs
-- (the two ADD COLUMN statements error harmlessly if already applied —
-- skip those lines on a re-run).

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Single-use account tokens. Only a keyed SHA-256 hash is stored; the raw
-- token exists only in the emailed link. Rows are deleted with the account.
CREATE TABLE IF NOT EXISTS app_user_tokens (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  app_user_id BIGINT UNSIGNED NOT NULL,
  purpose     ENUM('verify_email','password_reset') NOT NULL,
  token_hash  CHAR(64) NOT NULL,  -- sha256(token + app_key), never the token
  expires_at  DATETIME NOT NULL,  -- verify: +24 h, reset: +1 h
  used_at     DATETIME NULL,      -- set atomically on first (only) use
  ip_hash     CHAR(64) NULL,      -- sha256(ip + app_key), abuse control only
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_app_user_tokens_hash (token_hash),
  KEY idx_app_user_tokens_user (app_user_id, purpose, created_at),
  KEY idx_app_user_tokens_expiry (expires_at),
  CONSTRAINT fk_app_user_tokens_user
    FOREIGN KEY (app_user_id) REFERENCES app_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Account deletion is anonymisation: identifiers are overwritten and
-- deleted_at stamped (see anonymize_app_user in src/app_auth.php).
ALTER TABLE app_users ADD COLUMN deleted_at DATETIME NULL AFTER email_verified_at;

-- Six more UI languages (machine-translated, native review pending —
-- docs/LANGUAGES.md). Religious content is never machine-translated.
ALTER TABLE app_users
  MODIFY COLUMN lang ENUM('ar','en','fr','ur','tr','id','ms','es','de')
  NOT NULL DEFAULT 'ar';

-- Content-pack import ids (content-packs/*.seed.json) for idempotent
-- re-imports via tools/import-content-pack.php.
ALTER TABLE content_items  ADD COLUMN external_id VARCHAR(120) NULL;
ALTER TABLE learning_items ADD COLUMN external_id VARCHAR(120) NULL;
ALTER TABLE content_items  ADD UNIQUE KEY uq_content_external (external_id);
ALTER TABLE learning_items ADD UNIQUE KEY uq_learning_external (external_id);

-- Stable/beta update channels (Admin → Settings; api/version.php).
-- Legacy app_version / min_supported_version / update_url / changelog_*
-- remain the stable-channel fallback for older clients.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('app_version_stable', '2.1.0'),
  ('min_supported_version_stable', '1.0.0'),
  ('update_url_stable', ''),
  ('app_version_beta', '2.1.0'),
  ('min_supported_version_beta', '1.0.0'),
  ('update_url_beta', ''),
  ('changelog_beta_ar', ''),
  ('changelog_beta_en', ''),
  ('changelog_beta_fr', '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
