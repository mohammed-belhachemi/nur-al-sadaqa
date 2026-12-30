# Nur al-Sadaqa نور الصدقة — Backend v3 (PHP 8 + MySQL, Strato shared hosting)

No Node, no Composer, no build step. Plain PHP 8 + PDO/MySQL.

```
backend/
  config.sample.php      → copy to config.php, fill in (NEVER commit config.php)
  .env.example           → reference list of the same values (app reads config.php)
  sql/schema.sql         → fresh installs: import once (includes v2..v8)
  sql/migration-v2.sql   → existing installs: back up, then import in order
  sql/migration-v3.sql   → tokens, deletion, languages, channels
  sql/migration-v5.sql   → announcements + admin TOTP 2FA
  sql/migration-v8.sql   → public stats, opt-in heartbeat, download
                           counter, progress sync, social seeds (no v6/v7 DB migrations)
  sql/migration-v8-social.sql → social seeds only, for installs that
                           already ran migration-v8.sql (idempotent)
  sql/migration-v17.sql  → v17: version floor 17.0.0, donations hard-off,
                           content-gate cleanup (warsh/source/grading),
                           session-version + TOTP-replay columns
  src/                   → db, security, auth, app_auth, mailer, csrf, audit, layout (not web-accessible)
  public/                → point the domain/subdomain document root HERE
    api/                 → auth, progress, stats, download, mosques, learn,
                           community (OFF by default), version, config,
                           reminders, daily-images, daily-ayah, ledger,
                           feature-request, hijri-override, health (JSON)
    admin/               → login, dashboard, content review, learning review,
                           mosques verification + CSV import, community moderation,
                           daily pool, daily images, users (owner), stats,
                           ledger, feature requests, hijri, settings, social (owner),
                           backup/export (owner), audit log
  tools/create-admin.php → CLI only, creates admins (no default password exists)
  tools/import-content-pack.php → CLI only, content-pack import (dry-run default)
```

## Setup on Strato

1. **PHP version**: Strato Customer Service → your package → PHP settings → choose PHP 8.x.
2. **Create the database**: Customer Service → Databases → create a MySQL database.
   Note the host, database name, username and the password you set.
3. **Upload** the `backend/` folder (FTP/SFTP or Strato file manager), e.g. to
   `/nuralsadaqa/backend/`. Keep your existing sites untouched in their own folders.
4. **Document root**: point `nuralsadaqa.com` (or a subdomain like `api.…`) at
   `backend/public/`. If Strato only lets you point at `backend/`, the included
   root `.htaccess` blocks `src/`, `sql/`, `tools/` and `config.php` — but
   `public/` as document root is strongly preferred.
5. **Config**: copy `config.sample.php` to `config.php` in `backend/` and fill in
   the database values from step 2 plus a long random `app_key`
   (e.g. generate 64 hex characters locally). `config.php` is git-ignored.
6. **Import schema**: phpMyAdmin (linked from Strato Databases) → select your
   database → Import → `sql/schema.sql`. Or via SSH:
   `mysql -u DB_USER -p DB_NAME < sql/schema.sql`
   **Upgrading an existing install?** Export a backup first (Admin →
   Backup, plus a full DB export), then import the migrations you have
   not run yet, in order (v2 → v3 → v5 → v8; community stays OFF).
   For v8, afterwards set the real `apk_sha256` in Admin → Settings
   (leave empty until the signed release APK exists — never guess it).
   For verification/reset email, also set `mail_from` (a real mailbox on
   this domain — create it in Strato and enable SPF/DKIM) and `site_url`
   in `config.php`; without them, mail is skipped and logged, accounts
   still work.
7. **Create the first admin (owner)** — there is no default account/password:
   ```
   cd backend
   php tools/create-admin.php            # owner; prompts for username/email/password
   php tools/create-admin.php scholar_reviewer
   php tools/create-admin.php editor
   ```
   If your Strato package has no SSH, run the same command locally with
   `config.php` pointing at the Strato database (only if remote DB access is
   enabled), or ask Strato support how to run a one-off PHP CLI script.
   Never make `tools/` web-accessible to work around this.
8. **HTTPS**: enable the free SSL certificate in Strato, then uncomment the
   HTTPS redirect in `public/.htaccess`.
9. **Check**: open `https://YOUR-DOMAIN/api/health.php` → `{"ok":true,…}`,
   then log in at `https://YOUR-DOMAIN/admin/login.php`. Donations are
   hard-off in v17 (no link to set). Claim/verify each social account first, then
   enter handle + URL and activate it in **Admin → 📱 التواصل الاجتماعي**
   (`admin/social.php`) — inactive links are never published.

## Roles & content workflow

| Role | Can |
|---|---|
| `owner` | Everything: settings, ledger, audit log, publish, community on/off |
| `scholar_reviewer` | Approve/reject content, learning items, community posts; Hijri overrides |
| `editor` | Create/edit drafts, submit for review, publish approved, verify mosques, feature requests |

Public **app accounts** (`app_users`) are a separate table/session from
admins and can never reach `/admin`. Accounts are optional (guest-first).

Flow: `draft → in_review → approved → published` (or `rejected → draft`).
Approval requires a verified `source`; approving a **hadith also requires its
grading**. Only `approved`/`published` content can be scheduled in the daily
pool or returned by the public API. Every mutation is written to `audit_log`.

## Public API

| Endpoint | Notes |
|---|---|
| `GET /api/health.php` | `{"ok":true}` when DB is reachable |
| `GET /api/daily-ayah.php?date=YYYY-MM-DD&channel=web\|telegram\|instagram` | ONLY a scheduled pool row whose ayah is published + sourced + non-Warsh; 404 otherwise (no fallback); includes any Hijri override |
| `GET /api/ledger.php` | Donations FROZEN AT ZERO in v17: empty entries, total 0, no donation URL, `collection_enabled:false` (code gate, not a setting) |
| `GET /api/hijri-override.php?date=YYYY-MM-DD` | Manual Hijri correction or `null` |
| `POST /api/feature-request.php` | JSON/form `{name?, email?, category?, message}`; honeypot field `website`; rate limit 5/hour/IP |
| `GET /api/auth.php?action=csrf` / `?action=me` | CSRF token / current app user (or null) |
| `POST /api/auth.php` | `{action: register\|login\|logout\|update-profile\|family-create\|family-join\|family-leave, csrf_token, …}`; generic errors, throttled |
| `GET /api/mosques.php?wilaya=&q=` | **Verified** mosques only |
| `POST /api/mosques.php` | Submission → `pending`, never auto-published; CSRF + honeypot, 3/day/IP |
| `GET /api/learn.php?type=&path=&daily=1&date=` | **Approved** learning items; deterministic daily |
| `GET/POST /api/community.php` | **403 while community is off (default)**; when on: approved-only list, post → pending scholar review, report |
| `GET /api/version.php` | app_version (floor 17.0.0 from `src/version.php`, stale settings can never lower it), min_supported_version, update_url, changelog ar/fr/en |
| `GET /api/download.php?info=1` | JSON release facts: version, size_bytes, sha256 (computed from the real APK file when present), available |
| `GET /api/config.php` | Public config (cached 300s + ETag/304): social map (`social`/`social_links`: active entry or `false`) + active-only `social_list[]`, follow announcement + general announcement (or null), version. Inactive/unclaimed handles never leave the server; safe defaults if DB is down |
| `GET /api/stats.php` | Public AGGREGATES only: downloads, accounts, active today/7d/30d (opt-in heartbeat; 7d/30d = sum of daily actives), apk version/sha256. `available:false` pre-migration — clients show a fallback, never fake numbers |
| `POST /api/stats.php` | `{action:"heartbeat", opt_in:true, install_id, platform}` — ONLY after explicit in-app opt-in (default off). Stores a daily-rotating HMAC hash + day + platform; raw id/IP never stored |
| `GET /api/download.php?channel=apk` | Counts one aggregate download, 302 → `apk_download_url` setting (same-site path or nuralsadaqa.com only; no open redirect). Still redirects if counting fails |
| `GET /api/progress.php` | Signed-in: `{progress, schema_version, revision, updated_at, csrf_token}` |
| `POST /api/progress.php` | `{action:"save", csrf_token, progress:{…}, schema_version, base_revision}` (256 KB cap, 409 on stale base_revision) or `{action:"delete"}` |
| `GET/POST /api/reminders.php` | Signed-in dhikr reminder prefs (notifications stay on-device) |
| `GET /api/daily-images.php?date=&count=` | Deterministic daily set from approved image pool |

Client CSRF flow: `GET /api/auth.php?action=csrf` (sets cookie), then send
the token as `csrf_token` in JSON or `X-CSRF-Token` header on every POST;
use the fresh token returned by register/login/logout.

Native Android flow (WebView `file://`, Origin `null`, session cookie
cannot work cross-site): `POST /api/auth.php`
`{action:"login"|"register", client:"android", …}` additionally returns
`{api_token, api_token_expires_at}` — 64-hex, shown once, stored hashed
(`app_user_tokens.purpose='api_session'`), 180-day expiry, revoked by
logout/delete-account/password-reset. Send `Authorization: Bearer
<api_token>` on `?action=me`, `progress.php` GET/POST and
logout/delete-account; bearer requests need no CSRF token and the
session cookie is ignored (invalid/revoked bearer on `me` → 401).

## Security notes

Full threat model + pentest checklist: `../docs/SECURITY-PENTEST.md`.
Tests: `bash ../tests/run.sh`, `php ../tests/security-tests.php`.

- PDO prepared statements everywhere (`ATTR_EMULATE_PREPARES=false`), output
  escaped with `htmlspecialchars` (`e()` helper).
- Headers on every response (CSP, nosniff, frame-deny, referrer,
  permissions, HSTS on HTTPS); CORS **same-origin only, never `*`**
  (exact extra origins via `allowed_origins` in config.php), plus
  Origin `null` **without credentials** only for bearer requests and
  the android login/register that issues the token.
- Passwords Argon2id when available else `password_hash` default, rehashed
  on login when aged; login throttling 5 failures / 15 min (hashed IDs);
  generic auth errors, no account enumeration.
- Sessions: HttpOnly + SameSite=Lax, Secure on HTTPS, 30-day cookie so app
  register/login persist across restarts, ID regenerated on privilege
  change, idle/absolute timeouts (admin 30 min/12 h, app 7 d/30 d),
  user-agent fingerprint-lite; CSRF token on every state-changing
  cookie-authenticated POST (heartbeat excepted: no session/account
  state, aggregate count only; bearer-token requests excepted:
  non-ambient, cookie ignored).
- v8 stats privacy: downloads/accounts/active are aggregate counts; the
  opt-in heartbeat stores only HMAC(install_id, app_key+day) — rotating
  daily, purged after ~90 days. No IP, email, name or location anywhere.
  Account deletion erases synced progress too. Admin → Stats live cards
  auto-refresh every 15 s (`stats.php?format=json`, admin session only).
- DB rate limits + honeypots on public writes; bounded JSON bodies;
  moderation gates: mosques verified-only, learning/community approved-only,
  community OFF by default with an owner kill switch.
- No upload endpoint in v2; `validate_image_upload()` in `src/security.php`
  is the required gate when one is added.
- Secrets live only in `config.php` on the server. This repo contains only
  `config.sample.php` / `.env.example` placeholders.
- Back up the database regularly (Strato phpMyAdmin export) — especially
  before schema changes.
