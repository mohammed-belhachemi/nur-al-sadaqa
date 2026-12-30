# Nur al-Sadaqa v17 — Backend / Admin / Security test matrix

Scope: `server/**` except frontend-owned `public/app/**`,
`public/index.html`, `public/assets/**`, `public/download/*.apk`.
`config.php` is absent by design; `config.sample.php` is placeholders only.

## How the tests were run (2026-12-29)

| Layer | Method | Result |
|---|---|---|
| Static + PHP unit | `python3 tests/backend_tests.py` (static assertions + `php -l` on 51 owned PHP files + pure-function units) | **137/137 PASS** |
| DB migration | MariaDB 10.11.14 (local, throwaway): import `sql/schema.sql`, reset `app_user_tokens.purpose` ENUM to the pre-v17 pair, seed stale/gated rows, import `sql/migration-v17.sql`, inspect | **PASS** (details below; ENUM widened to include `api_session`) |
| HTTP integration | `tests/integration_tests.py` against `php -S` serving a throwaway copy in `/tmp` + test DB | **45/45 PASS** (27 web/content + 18 native bearer) |
| Admin smoke | CLI-created owner in test DB, form login, GET every admin section | **17/17 pages 200**, sidebar groups + `v17.0.0` present |
| PHP runtime | No PHP in VM by default; static PHP **8.5.8** (static-php-cli, pdo_mysql+pdo_sqlite) downloaded to `/tmp/phpbin/php` | lint + units + live server all ran on it |

Code requires **PHP ≥ 8.1** (`array_is_list`, `str_contains`, `match`,
`mixed`). Strato PHP version must be confirmed ≥ 8.1 by the owner —
**UNVERIFIED** on Strato itself (see below).

## Matrix (test / method / result / evidence)

### Version consistency (single source of truth 17.0.0)
| Test | Method | Result | Evidence |
|---|---|---|---|
| No stale 8.0.0/5.0.0/2.x literals | static grep of owned PHP + schema seeds | PASS | backend_tests `version:*` (9 checks) |
| Stale DB setting cannot lower public version | seeded `app_version*=8.0.0`, ran migration, `GET /api/version.php` | PASS | `app_version:"17.0.0"` stable+beta |
| `api/config.php` (was missing, README promised it) | created; live GET + `If-None-Match` | PASS | 17.0.0, ETag → 304, social active-only |
| Download endpoint version+size+SHA | `GET /api/download.php?info=1` live | PASS (honest-empty) | `version 17.0.0, available:false, sha256:""` — no APK in `public/download/` yet; size/SHA compute from the real file once present |
| Admin shows same version | live admin smoke | PASS | sidebar `v17.0.0`, control/index/settings show 17.0.0 |

### Content gates
| Test | Method | Result | Evidence |
|---|---|---|---|
| content save requires source | static | PASS | `admin/content.php` rejects empty source |
| hadith approval requires grading | static + migration demotion of seeded published hadith w/o grading | PASS | row → `draft` |
| learning hadith approval requires source+grading+narrator | static + seeded rows | PASS | incomplete hadith + sourceless lesson → `draft`; complete hadith stayed `approved` |
| `api/learn.php` approved only | live GET | PASS | exactly 1 item (complete hadith, narrator present); SQL re-checks source/grading/narrator |
| `api/daily-ayah.php` only scheduled+published | live: today / +1d warsh / +2d approved-only | PASS | today 200 hafs published; warsh 404; approved-only 404; **no fallback** |
| Warsh excluded everywhere | admin create/approve/publish blocked, pool schedule blocked, bulk-publish excludes, import refuses, migration demotes+unschedules | PASS | seeded warsh published → `draft`, pool row → `cancelled` |
| Editing approved/published resets to draft | static (content + learn + daily-images) | PASS | owner included; reviewer cleared |
| Strict state machines | learn/daily-images `draft→in_review→approved` | PASS | no draft→approved shortcut |
| Donations ledger zero / no collection | seeded 999 DZD row + donation_url; live `GET /api/ledger.php`; admin ledger POST frozen; settings/control fields removed | PASS | `total:0, entries:[], donation_url:"", collection_enabled:false`; migration cleared settings |

### Security hardening
| Test | Method | Result | Evidence |
|---|---|---|---|
| Headers/CSP/HSTS/frame/nosniff/referrer/permissions/COOP | static + live response headers | PASS (HSTS code+htaccess; live HTTPS UNVERIFIED) | CSP `script-src 'self'`, `frame-ancestors 'none'` on config + admin login |
| Admin confirmations under CSP | no inline script/handlers (static sweep); `data-confirm` in external `admin.js` | PASS | destructive forms carry `data-confirm` |
| Session cookie HttpOnly/Secure/SameSite | live `Set-Cookie` + static | PASS | HttpOnly seen live; Secure forced on prod domain/HTTPS |
| CSRF state-changing admin/api | static coverage sweep + live register w/o token | PASS | 419 live; anonymous feature/heartbeat are rate-limited, no session state |
| Auth rate-limit/lockout | static (5/15m per IP + 20/15m global per username) | PASS (static) | live lockout sequence not run (would poison test buckets) |
| Argon2id/bcrypt | static + dummy-hash unit + live register/login | PASS | Argon2id when available, rehash on login, dummy Argon2id timing hash |
| TOTP 2FA correctness | RFC 4226 vector unit + replay-guard code | PASS (unit) | counter 1 → `287082`; replay claim via `totp_last_counter`; disable requires password+code. Live TOTP login **UNVERIFIED** |
| IDOR progress/backup | live two-user progress; backup owner-only+CSRF static | PASS | user2 sees own empty doc; stale save 409 + merge retry 200 (atomic CAS `FOR UPDATE`) |
| SQLi | static sweep: no superglobal interpolation; `EMULATE_PREPARES=false` | PASS | bound params everywhere; IN-lists use placeholders |
| XSS output encoding | static sweep: no raw superglobal echo; `e()` in admin | PASS | |
| Upload validation | `validate_image_upload` (finfo+getimagesize+size/dims) static; mosque CSV 1MB/1000-row caps, lands `pending` | PASS (static) | no image upload endpoint enabled; live CSV import UNVERIFIED |
| Path traversal / config-src-sql exposure | `.htaccess` static (src/sql/tools/tests/docs denied, config/env/md/sql blocked, download exec blocked); `apk_release_info` basename+fixed dir | PASS (static) | Apache behaviour on Strato **UNVERIFIED** (php -S ignores .htaccess) |
| Admin noindex + zero public links | static: X-Robots-Tag + meta noindex; robots.txt clean; APIs never reference /admin | PASS | frontend surfaces (`index.html`, app) are another lane — grep found no admin refs there either |
| Stats heartbeat dedupe/caps honesty | live: no-opt-in 422, counted once, dedupe; caps 10/hr+20/day; `*_is_sum_of_daily` labels | PASS | |
| Error messages no leaks | static sweep of API responses; control maps PDO errors generic | PASS | |
| Rate limits | auth/forgot/resend/register(+per-email)/heartbeat/download(10/hr count cap) | PASS (static+live heartbeat) | |
| Session invalidation | `session_version` columns (migration live-verified); reset bumps; one-identity-per-session | PASS (code+migration) | live reset-link flow needs mail — UNVERIFIED |
| Mailer reset-link poisoning | host allowlist nuralsadaqa.com only | PASS (static) | real mail delivery UNVERIFIED |

### Admin UX
| Test | Method | Result | Evidence |
|---|---|---|---|
| RTL sidebar groups لوحة القيادة/المحتوى/الناس/التواصل/النظام | static + live pages | PASS | all 17 sections reachable, 200 |
| Glass warm-dark, mobile drawer | static (layout CSS + admin.js drawer/scrim/Escape) | PASS (static) | visual check on a real phone UNVERIFIED |
| Social manager toggles | static + config live (IG/X/TG active, FB inactive=false) | PASS | inactive handles never published |
| Audit log on sensitive actions | static coverage (users/settings/backup/control/content/learn/social/ledger…) | PASS | |
| Confirmations | `data-confirm` on destructive forms + DELETE-typing for account deletion + password+code for 2FA disable | PASS | |

### Native bearer auth (Android WebView file://, Origin "null")
| Test | Method | Result | Evidence |
|---|---|---|---|
| android register/login returns token | live, Origin `null`, no CSRF/cookie | PASS | 201/200 + `api_token` 64-hex + `api_token_expires_at` ~180 d + `ACAO: null`, no Allow-Credentials; web login response has no `api_token` |
| token stored hashed, purpose/expiry | live DB inspect | PASS | `api_session` rows, `token_hash` 64 chars, `DATEDIFF(expires_at,NOW())=180` |
| me/progress bearer | live GET me, POST save, GET progress, no CSRF | PASS | user + rev1 + saved doc, `ACAO: null` no credentials |
| invalid/revoked bearer | live me | PASS | 401 + `error_ar` (anonymous web me stays 200 `{user:null}`) |
| bearer ignores session cookie | live invalid bearer + valid user1 cookie on me | PASS | 401 — no cookie fallback |
| CORS null gating | live preflights + me | PASS | preflight null+authorization 204 (`Authorization` in Allow-Headers, no credentials); preflight null w/o authorization on progress 403 no ACAO; me null w/o authorization 200, no ACAO; auth.php preflight null 204 (native login has no token yet; actual POST re-gated) |
| CSRF not spoofable via client claim | live register `client:"android"` from `https://evil.example`, no CSRF | PASS | 419, no ACAO — exemption only bearer or null/no-origin android login/register |
| logout revokes | live bearer logout, then me with both issued tokens | PASS | both 401 (all `api_session` tokens revoked) |
| delete-account bearer | live register + bearer delete (password+confirm, no CSRF) | PASS | 200, then me bearer 401 |
| password-reset revokes | ad-hoc live: seeded reset-token hash in test DB, reset via web CSRF flow, me bearer | PASS | reset 200, me bearer 401, android login with new password issues fresh token |
| web logout revokes bearer | ad-hoc live: web login+logout, me bearer | PASS | me bearer 401 |
| migration ENUM widening | schema → ENUM reset to pre-v17 pair → migration-v17 | PASS | `enum('verify_email','password_reset','api_session')` |

### Account API
| Test | Method | Result | Evidence |
|---|---|---|---|
| register/verify/login/reset/recovery/deletion flows present | static action sweep + live register/login/forgot/delete | PASS | verify/reset token consumption code-reviewed; live mail link UNVERIFIED |
| Arabic error messages | live wrong-login + static `error_ar`/`note_ar` | PASS | `error` (en) kept for clients, `error_ar` added |
| No enumeration | live forgot-password known vs unknown | PASS | identical generic note |
| Progress sync merge | live save/409/merge-retry | PASS | atomic CAS; concurrent-load race UNVERIFIED |
| Deletion erases progress + anonymises | live delete → progress 401; static anonymize | PASS | |

## Counts
- Static + PHP unit: **137 passed, 0 failed**
- HTTP integration (MariaDB + php -S): **45 passed, 0 failed**
  (plus 2 ad-hoc live revocation checks: password-reset, web logout)
- Admin smoke: **17/17 pages** (+ ledger-frozen, settings checks)
- Migration: schema import OK, migration-v17 OK, all seeded gate rows
  demoted/cancelled as designed, version/donation settings corrected,
  new columns present.

## UNVERIFIED / residual risks
1. **Strato itself**: Apache `.htaccess` enforcement, PHP version (≥8.1
   required), HTTPS/HSTS live, `display_errors=Off`, domain target
   `/nuralsadaqa/public`. Verify after upload (DEPLOY-STRATO.md step 7).
2. **Real APK**: `public/download/` has no `.apk` yet, so download
   size/SHA-256 are honestly empty until integration drops the file in
   (then they compute from the real file; a pasted `apk_sha256` setting
   is only a fallback).
3. **Mail**: verification/reset delivery depends on Strato mailbox +
   SPF/DKIM; token logic is tested, delivery is not.
4. **Live TOTP login + replay** and **live lockout sequence**: unit/code
   verified only.
5. **Owner gates unchanged**: run `sql/migration-v17.sql` once after DB
   backup (never re-import schema), rotate DB password + set real
   `config.php` values himself, enable admin 2FA, scholar review before
   any content approval, donations stay off until entity+counsel.
6. Rate limiting fails open if `rate_limits` table is missing
   (pre-migration) by design; login throttling is separate.
7. `X-Forwarded-Proto` is trusted for `is_https()` (proxy assumption);
   session cookie is additionally forced Secure on the prod domain.
8. Community/media URLs and announcement links are https-validated but
   any https host is allowed once a scholar/owner approves — moderation
   is the control.
9. **Native bearer on Strato**: `.htaccess` re-exports the
   `Authorization` header for Apache CGI/FPM (`E=HTTP_AUTHORIZATION`),
   but whether Strato's PHP handler passes it through is UNVERIFIED
   until deployed; same for the real Android WebView (file:// Origin
   `null` behaviour was simulated with explicit headers, not a device).
   Bearer CSRF exemption covers `auth.php` + `progress.php` per the
   contract; other app APIs (community/mosques/reminders POST) still
   require cookie CSRF and are not native-ready.
