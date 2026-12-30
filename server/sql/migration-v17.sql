-- Nur al-Sadaqa v17 — additive migration (MariaDB 10.4+ / Strato).
--
-- HOW TO RUN (owner, once): back up the database first (Strato/phpMyAdmin
-- export), then import THIS file only in phpMyAdmin. NEVER re-import
-- schema.sql over a live database — that is not needed and not wanted.
-- Safe to re-run: column adds are IF NOT EXISTS, updates are idempotent.
-- Contains NO credentials and NO seed users.
--
-- What it does:
--   1. Version settings floor -> 17.0.0 (only where older than 17).
--   2. Donations hard-off: donation_url cleared, flag forced 0.
--      (The code gate in src/version.php freezes the ledger at zero
--      regardless; this just removes stale settings.)
--   3. Content gates enforced on legacy rows: approved/published rows
--      without a source, hadith without grading (learning: also
--      narrator), and ALL Warsh-edition rows return to draft; scheduled
--      Warsh pool rows are cancelled. Nothing is deleted.
--   4. Session invalidation + TOTP replay columns.
--   5. Login-throttle index for the per-username global cap.
--   6. Native bearer sessions: app_user_tokens.purpose gains
--      'api_session' (Android WebView file:// cannot use the session
--      cookie; see src/app_auth.php). Additive ENUM widening only.

SET NAMES utf8mb4;

-- 1) Version floor -----------------------------------------------------
INSERT INTO settings (setting_key, setting_value) VALUES
  ('app_version', '17.0.0'),
  ('app_version_stable', '17.0.0'),
  ('app_version_beta', '17.0.0'),
  ('apk_version', '17.0.0')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

UPDATE settings
   SET setting_value = '17.0.0'
 WHERE setting_key IN ('app_version', 'app_version_stable',
                       'app_version_beta', 'apk_version')
   AND CAST(SUBSTRING_INDEX(setting_value, '.', 1) AS UNSIGNED) < 17;

-- 2) Donations off ------------------------------------------------------
INSERT INTO settings (setting_key, setting_value) VALUES
  ('donation_url', ''),
  ('flag_donations_link', '0')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

-- 3) Content gates on legacy rows --------------------------------------
-- Warsh excluded in v17: unpublish + unschedule (rows kept for owner).
UPDATE daily_pool dp
  JOIN content_items c ON c.id = dp.content_item_id
   SET dp.status = 'cancelled'
 WHERE c.edition = 'warsh' AND dp.status = 'scheduled';

UPDATE content_items
   SET status = 'draft', reviewer_id = NULL, reviewed_at = NULL
 WHERE edition = 'warsh' AND status IN ('approved', 'published');

-- Approved/published without a source, or hadith without grading,
-- was never validly approved: back to draft for scholar re-review.
UPDATE content_items
   SET status = 'draft', reviewer_id = NULL, reviewed_at = NULL
 WHERE status IN ('approved', 'published')
   AND (TRIM(source) = ''
        OR (type = 'hadith' AND TRIM(COALESCE(grading, '')) = ''));

UPDATE learning_items
   SET status = 'draft', reviewer_id = NULL, reviewed_at = NULL
 WHERE status = 'approved'
   AND (TRIM(source) = ''
        OR (type = 'hadith'
            AND (TRIM(COALESCE(grading, '')) = ''
                 OR TRIM(COALESCE(narrator, '')) = '')));

-- 4) Session invalidation + TOTP replay --------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS session_version INT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS totp_last_counter BIGINT NULL;
ALTER TABLE app_users
  ADD COLUMN IF NOT EXISTS session_version INT UNSIGNED NOT NULL DEFAULT 1;

-- 5) Throttle index ------------------------------------------------------
-- (Plain ADD INDEX: if re-running errors with "Duplicate key name",
--  that one statement can be skipped — everything else already applied.)
ALTER TABLE login_attempts
  ADD INDEX idx_login_attempts_user_time (username_hash, attempted_at);

-- 6) Native bearer sessions --------------------------------------------
-- Idempotent: MODIFY to the same ENUM is a no-op on re-run. Existing
-- verify_email/password_reset rows are untouched.
ALTER TABLE app_user_tokens
  MODIFY purpose ENUM('verify_email','password_reset','api_session') NOT NULL;
