-- Nur al-Sadaqa v5: announcements + admin TOTP 2FA.
-- Run once on existing installs (fresh installs get these via schema.sql).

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

-- TOTP 2FA for admin accounts (secret stored only when enabled by owner).
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_secret VARCHAR(64) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_enabled TINYINT(1) NOT NULL DEFAULT 0;
