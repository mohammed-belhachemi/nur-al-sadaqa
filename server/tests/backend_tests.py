#!/usr/bin/env python3
"""Nur al-Sadaqa v17 backend/admin/security test suite.

Static assertions over server/** (excluding frontend-owned
public/app/**, public/index.html, public/assets/**, download/*.apk)
plus, when a PHP binary is available (env PHP_BIN, else /tmp/phpbin/php,
else `php` on PATH): `php -l` on every owned PHP file and unit checks of
pure functions (TOTP RFC vector, version floor, social sanitizer,
password policy). No database is touched here; DB integration is a
separate, explicitly-labelled step (see docs/SECURITY-CONTENT-TESTS.md).

Exit code 0 = all pass. Prints PASS/FAIL per check and a summary.
"""
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path

SERVER = Path(__file__).resolve().parent.parent
RESULTS = []


def check(name, ok, detail=""):
    RESULTS.append((name, bool(ok), detail))
    print(f"{'PASS' if ok else 'FAIL'}  {name}" + (f"  -- {detail}" if detail and not ok else ""))


def read(rel):
    p = SERVER / rel
    return p.read_text(encoding="utf-8", errors="replace") if p.exists() else ""


def owned_php():
    out = []
    for p in sorted(SERVER.rglob("*.php")):
        rel = p.relative_to(SERVER).as_posix()
        if rel.startswith("public/app/") or rel.startswith("public/assets/"):
            continue
        out.append(rel)
    return out


PHP_FILES = owned_php()
ALL_PHP = {rel: read(rel) for rel in PHP_FILES}

# ---------------------------------------------------------------- version
check("version: src/version.php defines APP_VERSION 17.6.0",
      "const APP_VERSION = '17.6.0';" in read("src/version.php"))
stale = []
for rel, src in ALL_PHP.items():
    for line in src.splitlines():
        code = line.split("//")[0]
        if re.search(r"'(8\.0\.0|5\.0\.0|2\.0\.0|2\.1\.0)'", code):
            stale.append(f"{rel}: {line.strip()[:70]}")
check("version: no stale version literals in owned PHP code", not stale, "; ".join(stale))
check("version: schema seeds are 17.1.0, no 8.0.0",
      "17.1.0" in read("sql/schema.sql") and "8.0.0" not in read("sql/schema.sql"))
check("version: api/version.php uses app_version_effective floor",
      "app_version_effective" in read("public/api/version.php"))
check("version: api/config.php exists with 17 floor + ETag",
      "app_version_current" in read("public/api/config.php")
      and "ETag" in read("public/api/config.php"))
check("version: health uses app_version_current",
      "app_version_current" in read("public/api/health.php"))
check("version: download ?info=1 serves version+size+sha",
      "apk_release_info" in read("public/api/download.php")
      and "size_bytes" in read("public/api/download.php")
      and "sha256" in read("public/api/download.php"))
check("version: admin shows same version (layout + control + index)",
      "APP_VERSION" in read("src/layout.php")
      and "app_version_current" in read("public/admin/control.php")
      and "app_version_current" in read("public/admin/index.php"))
check("version: migration-v17 floors settings <17 only",
      "migration" in read("sql/migration-v17.sql").lower()
      and "< 17" in read("sql/migration-v17.sql"))

# ----------------------------------------------------------------- config
check("config: real config.php absent from package",
      not (SERVER / "config.php").exists())
sample = read("config.sample.php")
check("config: sample placeholders only (host/name/user/pass/key)",
      all(k in sample for k in ["CHANGE_ME_DB_HOST", "CHANGE_ME_DB_NAME",
                                "CHANGE_ME_DB_USER", "CHANGE_ME_NEW_PASSWORD",
                                "CHANGE_ME_APP_KEY"]))
leaks = []
for rel in PHP_FILES + ["DEPLOY-STRATO.md", "README-backend.md", "README.md"]:
    src = read(rel)
    if re.search(r"database-\d+\.webspace-host\.com|\bdbs\d{6,}|\bdbu\d{6,}", src):
        leaks.append(rel)
check("config: no real Strato DB identifiers anywhere owned", not leaks, str(leaks))

# ----------------------------------------------------------- content gates
content = read("public/admin/content.php")
check("gate: content save requires source", "$source === ''" in content)
check("gate: content approve/publish requires source",
      "in_array($to, ['approved', 'published'], true)" in content
      and "trim((string)$item['source']) === ''" in content)
check("gate: content hadith approve/publish requires grading",
      "$item['type'] === 'hadith'" in content and "grading" in content)
check("gate: editing approved/published content resets to draft",
      "status='draft', reviewer_id=NULL" in content)
check("gate: warsh not creatable in admin content",
      "$editions = ['', 'hafs'];" in content and "['hafs', 'warsh']" not in content)
check("gate: warsh approve/publish blocked",
      "=== 'warsh'" in content and "Warsh edition is excluded" in content)
learn_admin = read("public/admin/learn.php")
check("gate: learning hadith approval requires source+grading+narrator",
      "Cannot approve hadith without grading and narrator" in learn_admin
      and "a verified source is required" in learn_admin)
check("gate: learning strict state machine (no draft->approved)",
      "$allowedFrom" in learn_admin and "'approved'  => ['in_review']" in learn_admin)
learn_api = read("public/api/learn.php")
check("gate: api/learn approved-only + SQL source/grading/narrator recheck",
      "status = 'approved'" in learn_api and "TRIM(source) <> ''" in learn_api
      and "narrator" in learn_api)
daily = read("public/api/daily-ayah.php")
check("gate: daily-ayah scheduled+published only, no fallback",
      "dp.status = 'scheduled'" in daily and "c.status = 'published'" in daily
      and "fallback" not in daily.lower().replace("no fallback", ""))
check("gate: daily-ayah excludes warsh + requires source",
      "c.edition <> 'warsh'" in daily and "TRIM(c.source) <> ''" in daily)
check("gate: daily-pool schedules published/sourced/non-warsh only",
      "$item['status'] !== 'published'" in read("public/admin/daily-pool.php"))
check("gate: bulk publish excludes warsh + blank source/grading",
      "edition <> 'warsh'" in read("public/admin/control.php")
      and "TRIM(source) <> ''" in read("public/admin/control.php"))
check("gate: import refuses warsh, lands draft/in_review only",
      "Warsh edition is excluded" in read("tools/import-content-pack.php"))
check("gate: migration demotes ungated/warsh legacy rows",
      "edition = 'warsh'" in read("sql/migration-v17.sql")
      and "learning_items" in read("sql/migration-v17.sql"))

# --------------------------------------------------------------- donations
ledger_api = read("public/api/ledger.php")
check("donations: public ledger frozen zero, no DB entries served",
      "'total' => 0" in ledger_api and "donations_ledger" not in ledger_api
      and "'donation_url' => ''" in ledger_api)
check("donations: code-level gate constant false",
      "const DONATIONS_COLLECTION_ENABLED = false;" in read("src/version.php"))
check("donations: admin ledger POST frozen",
      "مجمّد" in read("public/admin/ledger.php")
      and "if (false): // frozen" in read("public/admin/ledger.php"))
check("donations: settings has no donation_url/flag fields",
      "'donation_url'  =>" not in read("public/admin/settings.php")
      and "'flag_donations_link'   =>" not in read("public/admin/settings.php"))
check("donations: control has no donations toggle",
      "'flag_donations_link' =>" not in read("public/admin/control.php"))
check("donations: config/announcements flags hard-off",
      "'donations' => false" in read("public/api/config.php")
      and "'donations' => false" in read("public/api/announcements.php"))
check("donations: dashboard/stats show zero, never sums",
      "SUM(amount)" not in read("public/admin/index.php")
      and "SUM(amount)" not in read("public/admin/stats.php"))

# ---------------------------------------------------------------- security
sec = read("src/security.php")
for token, name in [
    ("frame-ancestors 'none'", "CSP frame-ancestors none"),
    ("script-src 'self'", "CSP script-src self (external JS only)"),
    ("Strict-Transport-Security", "HSTS"),
    ("X-Content-Type-Options: nosniff", "nosniff"),
    ("Referrer-Policy: no-referrer", "referrer policy"),
    ("Permissions-Policy:", "permissions policy"),
    ("Cross-Origin-Opener-Policy: same-origin", "COOP"),
    ("PASSWORD_ARGON2ID", "Argon2id hashing"),
    ("function validate_image_upload", "upload validation helper"),
    ("is_uploaded_file", "upload tmp verification"),
]:
    check(f"security: {name}", token in sec)
check("security: CORS never wildcard",
      "Access-Control-Allow-Origin: *" not in "".join(ALL_PHP.values())
      and "'*'" not in sec.split("function cors_same_origin")[1].split("function api_bootstrap")[0]
      .replace("never '*'", "").replace("Never '*'", ""))
auth = read("src/auth.php")
check("security: session cookie HttpOnly+SameSite+Secure(prod)",
      "'httponly' => true" in auth and "'samesite' => 'Lax'" in auth
      and "nuralsadaqa.com" in auth)
check("security: session idle/absolute timeouts + fingerprint",
      "1800" in auth and "43200" in auth and "session_fingerprint" in auth)
check("security: login throttle per IP + global per-username cap",
      ">= 5" in auth and ">= 20" in auth and "login_attempts" in auth)
check("security: dummy Argon2id hash for timing equalisation",
      "dummy_password_hash" in auth and "dummy_password_hash" in read("public/api/auth.php"))
check("security: TOTP replay guard (counter claim)",
      "totp_verify_counter" in auth and "totp_last_counter" in auth)
check("security: session_version invalidation admin+app",
      "session_version" in auth and "bump_app_session_version" in read("src/app_auth.php"))
check("security: one identity per session (admin/app unset each other)",
      "unset($_SESSION['app_user_id']" in auth
      and "unset($_SESSION['user_id']" in read("src/app_auth.php"))
check("security: mailer reset-link canonical host, never Host header",
      "https://nuralsadaqa.com/app" in read("src/mailer.php")
      and "HTTP_HOST" not in read("src/mailer.php"))
check("security: totp disable requires password+code",
      "verify_owner_password" in read("public/admin/control.php"))

# CSRF coverage: every admin POST handler + state-changing APIs
missing_csrf = []
for rel, src in ALL_PHP.items():
    if rel.startswith("public/admin/") and "REQUEST_METHOD" in src and "'POST'" in src:
        if "csrf_verify" not in src:
            missing_csrf.append(rel)
check("security: CSRF on every admin POST handler", not missing_csrf, str(missing_csrf))
for rel in ["public/api/auth.php", "public/api/progress.php", "public/api/community.php",
            "public/api/mosques.php", "public/api/reminders.php"]:
    check(f"security: CSRF in {rel}", "csrf_verify_api" in read(rel))
check("security: anonymous POSTs rate-limited or disabled (v17.6)",
      "rate_limit_or_429('feature_request'" in read("public/api/feature-request.php")
      and "api_require_enabled('api_feature_request_enabled'" in read("public/api/feature-request.php"))

# SQLi / XSS static sweeps
sqli = []
for rel, src in ALL_PHP.items():
    if re.search(r"(prepare|query|exec)\s*\([^)]*\$_(GET|POST|REQUEST|COOKIE)", src):
        sqli.append(rel)
    if re.search(r'"[^"]*(SELECT|INSERT|UPDATE|DELETE)[^"]*\{\$', src):
        sqli.append(rel + " (interp)")
check("security: no superglobal SQL interpolation", not sqli, str(sqli))
check("security: PDO emulate prepares off",
      "PDO::ATTR_EMULATE_PREPARES   => false" in read("src/db.php"))
xss = [rel for rel, src in ALL_PHP.items()
       if re.search(r"echo[^;]*\$_(GET|POST|REQUEST|COOKIE)", src)]
check("security: no raw superglobal echo (XSS)", not xss, str(xss))
inline = []
for rel, src in ALL_PHP.items():
    if rel.startswith("public/admin/") or rel.startswith("src/"):
        code = "\n".join(l for l in src.splitlines()
                          if not l.strip().startswith(("*", "//")))
        if re.search(r"<script(?![^>]*\bsrc=)", code) or re.search(r"\son(click|submit|change)=", code):
            inline.append(rel)
check("security: admin has no inline script/handlers (CSP-safe)", not inline, str(inline))
check("security: admin confirmations via external admin.js data-confirm",
      "data-confirm" in read("public/admin/assets/admin.js"))
check("security: error responses generic (no exception text to clients)",
      "getMessage()" not in "".join(
          line for rel, src in ALL_PHP.items() if rel.startswith("public/api/")
          for line in src.splitlines() if "json_response" in line or "echo" in line))

# exposure / admin secrecy
for rel in ["src/.htaccess", "sql/.htaccess", "tools/.htaccess"]:
    check(f"exposure: {rel} denies all", "Require all denied" in read(rel))
check("exposure: root htaccess blocks src/sql/tools/tests/docs/config",
      "(src|sql|tools|tests|docs)" in read(".htaccess"))
check("exposure: public htaccess blocks config/env/md/sql + uploads exec",
      "config" in read("public/.htaccess") and "md|sql" in read("public/.htaccess"))
check("exposure: admin noindex header + meta",
      "X-Robots-Tag" in read("public/admin/.htaccess")
      and "noindex,nofollow" in read("src/layout.php"))
public_surfaces = read("public/robots.txt")
check("exposure: robots.txt does not reveal admin path",
      "admin" not in public_surfaces)
api_admin_refs = [rel for rel, src in ALL_PHP.items()
                  if rel.startswith("public/api/") and "/admin" in src]
check("exposure: public APIs never reference /admin", not api_admin_refs, str(api_admin_refs))
check("exposure: backup owner-only + CSRF + no password hashes",
      "require_role(['owner'])" in read("public/admin/backup.php")
      and "password_hash" not in read("public/admin/backup.php").split("$datasets")[1].split("];")[0])
check("exposure: mosques public API hides contact",
      "jumuah_time, contact" not in read("public/api/mosques.php"))
check("exposure: progress IDOR-safe (uid from session only)",
      "$uid = (int)$user['id'];" in read("public/api/progress.php")
      and "FOR UPDATE" in read("public/api/progress.php"))

# ------------------------------------------------------------------- stats
check("stats v17.6: heartbeat removed (no record/presence/install_id code)",
      "function record_heartbeat" not in read("src/stats.php")
      and "heartbeat_presence_hash" not in read("src/stats.php")
      and "heartbeat_daily" not in read("src/stats.php")
      and "record_heartbeat" not in read("public/api/stats.php"))
check("stats v17.6: POST answers 410, GET downloads+accounts only",
      "410" in read("public/api/stats.php")
      and "'downloads'" in read("src/stats.php")
      and "'accounts'" in read("src/stats.php")
      and "active_today" not in read("src/stats.php"))
for _ep, _flag in [("announcements", "api_announcements_enabled"),
                   ("config", "api_config_enabled"),
                   ("daily-images", "api_daily_images_enabled"),
                   ("feature-request", "api_feature_request_enabled"),
                   ("hijri-override", "api_hijri_override_enabled"),
                   ("learn", "api_learn_enabled"),
                   ("mosques", "api_mosques_enabled"),
                   ("reminders", "api_reminders_enabled")]:
    check(f"v17.6 disabled by default: api/{_ep}.php (410, flag {_flag})",
          f"api_require_enabled('{_flag}'" in read(f"public/api/{_ep}.php"))
check("v17.6 kill-switch helper returns 410 endpoint_disabled",
      "function api_require_enabled" in read("src/security.php")
      and "endpoint_disabled" in read("src/security.php")
      and "], 410)" in read("src/security.php"))
check("v17.6 kept endpoints have no kill-switch (auth/progress/version/stats/download/ledger/daily-ayah/health)",
      all("api_require_enabled" not in read(f"public/api/{_ep}.php")
          for _ep in ["auth", "progress", "version", "stats", "download",
                      "ledger", "daily-ayah", "health"]))
check("v17.6 community still disabled by default (403)",
      "community_disabled" in read("public/api/community.php")
      and "setting_bool('community_enabled', false)" in read("public/api/community.php"))
check("v17.6 progress coarsens lat/lng server-side (save + read)",
      "function progress_coarsen" in read("public/api/progress.php")
      and "round((float)$value['lat'], 2)" in read("public/api/progress.php")
      and "$progress = progress_coarsen($progress)" in read("public/api/progress.php")
      and "progress_coarsen($decoded)" in read("public/api/progress.php"))
check("v17.6 bearer TTL 30d + sliding refresh + legacy cap",
      "const API_SESSION_TTL_DAYS = 30;" in read("src/app_auth.php")
      and "API_SESSION_REFRESH_BELOW_DAYS = 15" in read("src/app_auth.php")
      and "api_token_expiry_fields" in read("src/app_auth.php"))
check("v17.6 version payload: changelog defaults AR/EN/FR + forced false + default URL",
      "function app_changelog_defaults" in read("src/version.php")
      and "APP_UPDATE_URL_DEFAULT = 'https://nuralsadaqa.com/download/nuralsadaqa.apk'" in read("src/version.php")
      and "'forced'                => false" in read("public/api/version.php"))
check("stats: download counting capped 10/hr, info does not count",
      "rate_limit('download_' . $channel, 10, 3600)" in read("public/api/download.php"))

# ------------------------------------------------------------------- admin
layout = read("src/layout.php")
for group in ["لوحة القيادة", "المحتوى", "الناس", "التواصل", "النظام"]:
    check(f"admin: sidebar group {group}", group in layout)
check("admin: RTL + warm-dark, blur-free glass restraint (v17.3) + mobile drawer hooks",
      'dir="rtl"' in layout and "backdrop-filter" not in layout and "rise .24s" in layout
      and "nav-toggle" in layout and "scrim" in layout)
admin_pages = sorted(p.name for p in (SERVER / "public/admin").glob("*.php"))
nav_targets = re.findall(r"'([a-z-]+\.php)' =>", layout)
missing_nav = [p for p in admin_pages
               if p not in nav_targets and p not in ("login.php", "logout.php")]
check("admin: every section reachable from sidebar", not missing_nav, str(missing_nav))
check("admin: social manager toggles + audit",
      "_active" in read("public/admin/social.php")
      and "social_links_updated" in read("public/admin/social.php"))
check("admin: audit log on sensitive actions (users/settings/backup/control)",
      all("audit_log" in read(f"public/admin/{p}")
          for p in ["users.php", "settings.php", "backup.php", "control.php",
                    "content.php", "learn.php", "social.php"]))
check("admin: every admin page requires role (except login/logout)",
      all("require_role" in read(f"public/admin/{p}")
          for p in admin_pages if p not in ("login.php", "logout.php")))

# ------------------------------------------------------------- account API
api_auth = read("public/api/auth.php")
for action in ["register", "login", "logout", "verify-email", "resend-verification",
               "forgot-password", "reset-password", "delete-account", "update-profile"]:
    check(f"account: action {action} present", f"'{action}'" in api_auth)
check("account: Arabic error messages (error_ar)",
      api_auth.count("auth_error(") + api_auth.count("error_ar") >= 8 and "password_policy_errors_ar" in api_auth)
check("account: generic forgot/resend (no enumeration)",
      "never reveal" in api_auth or "Identical answer" in api_auth)
check("account: reset kills tokens + sessions",
      "invalidate_app_tokens" in api_auth and "bump_app_session_version" in api_auth)
check("account: deletion anonymises + erases progress",
      "anonymize_app_user" in api_auth
      and "DELETE FROM user_progress" in read("src/app_auth.php"))
check("account: register/login throttles",
      "auth_register" in api_auth and "login_is_throttled" in api_auth)
check("account: tokens hashed, single-use atomic claim",
      "app_token_hash" in read("src/app_auth.php")
      and "Atomic claim" in read("src/app_auth.php"))

# ------------------------------------------------- native bearer (v17)
app_auth = read("src/app_auth.php")
check("bearer: schema ENUM includes api_session",
      "ENUM('verify_email','password_reset','api_session')" in read("sql/schema.sql"))
check("bearer: migration-v17 additive ENUM widening",
      "ALTER TABLE app_user_tokens" in read("sql/migration-v17.sql")
      and "MODIFY purpose ENUM('verify_email','password_reset','api_session')"
      in read("sql/migration-v17.sql"))
check("bearer: issue 64-hex, hashed, 30-day expiry, shown once",
      "const API_SESSION_TTL_DAYS = 30;" in app_auth
      and "bin2hex(random_bytes(32))" in app_auth
      and "app_token_hash($token)" in app_auth
      and "'api_token_expires_at'" in app_auth)
check("bearer: resolve checks purpose+unused+unexpired+active",
      "t.purpose = ?" in app_auth and "t.used_at IS NULL" in app_auth
      and "t.expires_at > NOW()" in app_auth and "u.is_active = 1" in app_auth)
check("bearer: current_app_user bearer-first, cookie ignored w/ Authorization",
      "request_has_authorization_header()" in app_auth
      and app_auth.index("request_has_authorization_header()")
      < app_auth.index("session_start_secure();", app_auth.index("function current_app_user")))
check("bearer: login/register client android returns api_token",
      api_auth.count("issue_api_session_token(") == 2
      and "input_str($input, 'client', 16) === 'android'" in api_auth)
check("bearer: CSRF exempt only bearer or null/no-origin android login/register",
      "$nativeCredentialPost" in api_auth and "$origin === 'null'" in api_auth
      and "if (!app_auth_via_bearer() && !$nativeCredentialPost)" in api_auth
      and "if (!app_auth_via_bearer())" in read("public/api/progress.php"))
check("bearer: logout/delete/reset revoke api_session tokens",
      api_auth.count("revoke_api_session_tokens(") == 3)
check("bearer: me with invalid bearer -> 401, anonymous web me unchanged",
      "app_auth_via_bearer()" in api_auth and "'user'       => $user ?" in api_auth)
check("bearer: CORS null only scoped bearer/native-login (v17.3 authfix)",
      "$nullBearer" in sec and "$nullNativeLogin" in sec
      and "Access-Control-Allow-Origin: null" in sec
      and "$isAllowed = !$isNullOrigin" in sec
      and "Content-Type, X-CSRF-Token, Authorization" in sec)
check("bearer: Authorization header passthrough in htaccess (Apache/FPM)",
      "E=HTTP_AUTHORIZATION" in read("public/.htaccess")
      and "E=HTTP_AUTHORIZATION" in read(".htaccess"))

# ---------------------------------------------------------------- PHP runs
php = os.environ.get("PHP_BIN") or ("/tmp/phpbin/php" if Path("/tmp/phpbin/php").exists()
                                   else shutil.which("php"))
if php:
    lint_fail = []
    for rel in PHP_FILES:
        r = subprocess.run([php, "-l", str(SERVER / rel)],
                           capture_output=True, text=True, timeout=30)
        if r.returncode != 0:
            lint_fail.append(rel + ": " + (r.stdout + r.stderr).strip()[:120])
    check(f"php: lint clean on {len(PHP_FILES)} owned PHP files ({php})",
          not lint_fail, "; ".join(lint_fail))
    unit = r'''
require $argv[1] . '/src/totp.php';
require $argv[1] . '/src/version.php';
require $argv[1] . '/src/db.php';
require $argv[1] . '/src/security.php';
require $argv[1] . '/src/social.php';
$fail = 0;
function t($name, $ok) { global $fail; echo ($ok ? "PASS" : "FAIL") . " unit:$name\n"; if (!$ok) $fail++; }
// RFC 4226 vector: secret ASCII "12345678901234567890", counter 1 -> 287082
t('totp-rfc4226', totp_code_at('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1) === '287082');
t('totp-verify-counter', totp_verify_counter('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
    totp_code_at('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(time(),30))) === intdiv(time(),30));
t('totp-reject-garbage', totp_verify('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'abcdef') === false);
t('version-floor-stale', app_version_effective('8.0.0') === '17.6.0');
t('version-floor-empty', app_version_effective('') === '17.6.0');
t('version-newer-kept', app_version_effective('17.2.0') === '17.6.0');
t('version-garbage', app_version_effective('banana') === '17.6.0');
t('donations-off', DONATIONS_COLLECTION_ENABLED === false);
[$e,$err] = social_sanitize_entry('instagram', '@nur.alsadaqa', '', true);
t('social-active-derived', $err === null && $e['active'] === true
    && $e['url'] === 'https://www.instagram.com/nur.alsadaqa/');
[$e,$err] = social_sanitize_entry('instagram', '@x', 'https://evil.example/x', true);
t('social-host-allowlist', $err !== null);
[$e,$err] = social_sanitize_entry('facebook', '', '', true);
t('social-active-needs-url', $err !== null);
t('password-policy-ar', password_policy_errors_ar('short') !== []
    && str_contains(password_policy_errors_ar('short')[0], '10'));
t('dummy-hash-argon2id', str_starts_with(dummy_password_hash(), '$argon2id$'));
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('a', 64);
t('bearer-parse-valid', bearer_token_from_request() === str_repeat('a', 64)
    && request_has_authorization_header() === true);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-token';
t('bearer-parse-malformed-still-bearer-attempt', bearer_token_from_request() === null
    && request_has_authorization_header() === true);
unset($_SERVER['HTTP_AUTHORIZATION']);
t('bearer-parse-absent', bearer_token_from_request() === null
    && request_has_authorization_header() === false);
$info = apk_release_info();
t('apk-info-shape', $info['version'] === '17.6.0' && array_key_exists('sha256', $info));
$cl = app_changelog_defaults();
t('changelog-defaults-ar-en-fr', !empty($cl['ar']) && !empty($cl['en']) && !empty($cl['fr'])
  && str_contains($cl['ar'], '17.6.0'));
t('update-url-default', APP_UPDATE_URL_DEFAULT === 'https://nuralsadaqa.com/download/nuralsadaqa.apk');
exit($fail ? 1 : 0);
'''
    r = subprocess.run([php, "-r", unit, str(SERVER)],
                       capture_output=True, text=True, timeout=60)
    for line in (r.stdout + r.stderr).splitlines():
        if line.startswith(("PASS", "FAIL")):
            check("php " + line[5:], line.startswith("PASS"))
    check("php: unit harness exit 0", r.returncode == 0, (r.stdout + r.stderr)[-300:])
else:
    check("php: binary available for lint/units", False,
          "PHP NOT FOUND — lint/unit execution UNVERIFIED")

passed = sum(1 for _, ok, _ in RESULTS if ok)
print(f"\n{passed}/{len(RESULTS)} passed, {len(RESULTS) - passed} failed")
sys.exit(0 if passed == len(RESULTS) else 1)
