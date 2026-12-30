<?php
declare(strict_types=1);

// Public app accounts (app_users) — deliberately separate from admin users.
// An app account can NEVER reach /admin: different table, different session
// key (app_user_id vs user_id), and admin pages only check user_id.

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

/**
 * Resolve the signed-in app user. Bearer first: when an Authorization
 * header is present (native Android WebView, file:// — the SameSite=Lax
 * session cookie cannot work there), ONLY the bearer api_session token
 * counts and the session cookie is ignored entirely, so a revoked or
 * malformed token can never silently fall back to a cookie identity.
 * Without an Authorization header the web session-cookie flow is
 * unchanged. Bearer auth is non-ambient (the client must attach the
 * token explicitly), so bearer requests need no CSRF token.
 */
function current_app_user(): ?array
{
    static $cacheKey = null;
    static $user = null;
    if (request_has_authorization_header()) {
        $token = bearer_token_from_request();
        $key = 'bearer:' . ($token === null ? 'malformed' : hash('sha256', $token));
        if ($cacheKey !== $key) {
            $cacheKey = $key;
            $user = $token === null ? false : (app_user_from_api_token($token) ?: false);
        }
        return $user === false ? null : $user;
    }
    session_start_secure();
    $id = $_SESSION['app_user_id'] ?? null;
    if (!is_int($id) && !ctype_digit((string)$id)) {
        return null;
    }
    $key = 'session:' . (int)$id . ':' . (int)($_SESSION['app_session_version'] ?? 0);
    if ($cacheKey !== $key) {
        $cacheKey = $key;
        $user = null;
        try {
            try {
                $stmt = db()->prepare(
                    'SELECT id, email, display_name, lang, mode, family_id, email_verified_at, created_at, session_version
                     FROM app_users WHERE id = ? AND is_active = 1'
                );
                $stmt->execute([(int)$id]);
            } catch (Throwable $preMigration) {
                $stmt = db()->prepare(
                    'SELECT id, email, display_name, lang, mode, family_id, email_verified_at, created_at
                     FROM app_users WHERE id = ? AND is_active = 1'
                );
                $stmt->execute([(int)$id]);
            }
            $user = $stmt->fetch() ?: false;
            // Password reset / deletion bump session_version: sessions
            // issued before the bump are dead (stolen-cookie kill switch).
            if ($user !== false && isset($user['session_version'], $_SESSION['app_session_version'])
                && (int)$_SESSION['app_session_version'] !== (int)$user['session_version']) {
                unset($_SESSION['app_user_id'], $_SESSION['app_session_version']);
                $user = false;
            }
        } catch (Throwable $ex) {
            error_log('current_app_user failed (migration-v2 run?): ' . $ex->getMessage());
            $user = false;
        }
    }
    return $user === false || $user === null ? null : $user;
}

/** Direct lookup for login/register responses (immune to a stale bearer
 *  header or session identity still attached to that request). */
function app_user_by_id(int $appUserId): ?array
{
    $stmt = db()->prepare(
        'SELECT id, email, display_name, lang, mode, family_id, email_verified_at, created_at
           FROM app_users WHERE id = ? AND is_active = 1'
    );
    $stmt->execute([$appUserId]);
    $user = $stmt->fetch();
    return $user === false ? null : $user;
}

/** True when this request authenticated (or tried to) via bearer token. */
function app_auth_via_bearer(): bool
{
    return request_has_authorization_header();
}

/** For JSON APIs: exits 401 when not signed in as an app user. */
function require_app_user_api(): array
{
    $user = current_app_user();
    if ($user === null) {
        json_response(['error' => 'Sign in required.'], 401);
    }
    return $user;
}

/** Shape safe to return to clients: never password hashes or internal flags. */
function app_user_public(array $user): array
{
    $family = null;
    if (!empty($user['family_id'])) {
        try {
            $stmt = db()->prepare('SELECT id, name FROM families WHERE id = ?');
            $stmt->execute([(int)$user['family_id']]);
            $row = $stmt->fetch();
            if ($row) {
                $family = ['id' => (int)$row['id'], 'name' => $row['name']];
            }
        } catch (Throwable $ex) {
            error_log('family lookup failed: ' . $ex->getMessage());
        }
    }
    return [
        'id'             => (int)$user['id'],
        'email'          => $user['email'],
        'display_name'   => $user['display_name'],
        'name'           => $user['display_name'], // alias for simple clients
        'lang'           => $user['lang'],
        'mode'           => $user['mode'],
        'email_verified' => !empty($user['email_verified_at']),
        'family'         => $family,
    ];
}

/** Stamp the app identity into the session (one identity per session:
 *  any admin identity in the same browser is dropped). */
function app_session_establish(int $appUserId): void
{
    session_establish();
    unset($_SESSION['user_id'], $_SESSION['admin_session_version']);
    $_SESSION['app_user_id'] = $appUserId;
    try {
        $sv = db()->prepare('SELECT session_version FROM app_users WHERE id = ?');
        $sv->execute([$appUserId]);
        $_SESSION['app_session_version'] = (int)($sv->fetchColumn() ?: 1);
    } catch (Throwable $ex) { /* pre-migration-v17 */ }
}

/** Invalidate every existing session for an app account. */
function bump_app_session_version(int $appUserId): void
{
    try {
        $stmt = db()->prepare(
            'UPDATE app_users SET session_version = session_version + 1 WHERE id = ?'
        );
        $stmt->execute([$appUserId]);
    } catch (Throwable $ex) {
        error_log('session_version bump unavailable (migration-v17 run?): ' . $ex->getMessage());
    }
}

function valid_lang(string $lang): bool
{
    // ar/en/fr are native-reviewed; ur/tr/id/ms/es/de UI packs are
    // machine-translated pending native review (docs/LANGUAGES.md).
    return in_array($lang, ['ar', 'en', 'fr', 'ur', 'tr', 'id', 'ms', 'es', 'de'], true);
}

function valid_mode(string $mode): bool
{
    return in_array($mode, ['kids', 'standard', 'elder'], true);
}

/** Join codes are shown once and stored only as a keyed hash. */
function family_code_hash(string $code): string
{
    $normalised = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    return hash('sha256', 'family|' . $normalised . '|' . (app_config()['app_key'] ?? ''));
}

function generate_family_code(): string
{
    // Unambiguous alphabet (no 0/O/1/I), grouped for reading aloud to family.
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $raw = '';
    for ($i = 0; $i < 12; $i++) {
        $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
}

/* ---- Email verification / password-reset tokens (migration-v3) ----
   The raw token exists only in the email link and the user's browser.
   The database stores a keyed SHA-256 hash, a purpose, and an expiry.
   Tokens are single-use: consumption is one atomic UPDATE, so a replayed
   or double-submitted token can only succeed once. Issuing a new token
   invalidates earlier unused tokens for the same purpose. */

function app_token_hash(string $token): string
{
    return hash('sha256', 'app-token|' . $token . '|' . (app_config()['app_key'] ?? ''));
}

/** Issue a token and email it. Returns whether mail() accepted it. */
function issue_app_token(int $appUserId, string $email, string $lang, string $purpose): bool
{
    if (!in_array($purpose, ['verify_email', 'password_reset'], true)) {
        return false;
    }
    $ttl = $purpose === 'password_reset' ? 3600 : 86400; // 1 h / 24 h
    $token = bin2hex(random_bytes(32));
    $pdo = db();
    $kill = $pdo->prepare(
        'UPDATE app_user_tokens SET used_at = NOW()
         WHERE app_user_id = ? AND purpose = ? AND used_at IS NULL'
    );
    $kill->execute([$appUserId, $purpose]);
    $stmt = $pdo->prepare(
        'INSERT INTO app_user_tokens (app_user_id, purpose, token_hash, expires_at, ip_hash)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)'
    );
    $stmt->execute([$appUserId, $purpose, app_token_hash($token), $ttl, client_ip_hash()]);
    // Opportunistic cleanup of long-dead tokens (no cron needed).
    if (random_int(1, 50) === 1) {
        $gc = $pdo->prepare(
            'DELETE FROM app_user_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 7 DAY)'
        );
        $gc->execute();
    }
    return send_account_token_mail($email, $lang, $purpose, $token);
}

/**
 * Consume a token exactly once. Returns the app_user_id, or null when the
 * token is unknown, expired, already used, or for the other purpose.
 */
function consume_app_token(string $token, string $purpose): ?int
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)
        || !in_array($purpose, ['verify_email', 'password_reset'], true)) {
        return null;
    }
    $pdo = db();
    $sel = $pdo->prepare(
        'SELECT id, app_user_id FROM app_user_tokens
         WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    $sel->execute([app_token_hash($token), $purpose]);
    $row = $sel->fetch();
    if (!$row) {
        return null;
    }
    // Atomic claim: only the first concurrent request wins.
    $claim = $pdo->prepare(
        'UPDATE app_user_tokens SET used_at = NOW()
         WHERE id = ? AND used_at IS NULL AND expires_at > NOW()'
    );
    $claim->execute([(int)$row['id']]);
    return $claim->rowCount() === 1 ? (int)$row['app_user_id'] : null;
}

/* ---- Native bearer sessions (purpose 'api_session', v17) ----
   The Android WebView runs from file:// (Origin "null"); the
   SameSite=Lax session cookie is never sent cross-site, so an
   account-first gate would brick first-run native users. Instead,
   login/register with client:"android" additionally returns a 64-hex
   api_token ONCE; only its app_token_hash() is stored (same table and
   hashing as the email tokens). v17.6: 30-day TTL with sliding
   refresh — on use, a token with <15 days left is extended to
   now+30 days (never beyond), and a pre-17.6 long-lived token is
   capped to now+30 days on first use, so nobody is mass-logged-out
   yet no token lives longer than 30 days without use. It is
   revocable: logout, account deletion and password reset kill every
   api_session token for the account (used_at is the revocation stamp;
   unlike the email tokens these are multi-use until then). */

const API_SESSION_TTL_DAYS = 30;
const API_SESSION_REFRESH_BELOW_DAYS = 15;

/**
 * Issue a bearer token. Returns [api_token, api_token_expires_at] with
 * the raw token shown this once only, expiry as ISO-8601 UTC.
 */
function issue_api_session_token(int $appUserId): array
{
    $token = bin2hex(random_bytes(32)); // 64 hex chars
    $expiresAt = time() + API_SESSION_TTL_DAYS * 86400;
    $stmt = db()->prepare(
        'INSERT INTO app_user_tokens (app_user_id, purpose, token_hash, expires_at, ip_hash)
         VALUES (?, ?, ?, FROM_UNIXTIME(?), ?)'
    );
    $stmt->execute([$appUserId, 'api_session', app_token_hash($token),
                    $expiresAt, client_ip_hash()]);
    // Opportunistic cleanup of long-dead tokens (no cron needed).
    if (random_int(1, 50) === 1) {
        $gc = db()->prepare(
            'DELETE FROM app_user_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 7 DAY)'
        );
        $gc->execute();
    }
    return [
        'api_token'            => $token,
        'api_token_expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
    ];
}

/**
 * Expiry fields for JSON responses after a sliding refresh/cap, so
 * the client can update its stored expiry date. Empty when the
 * request did not authenticate by bearer or nothing changed.
 */
function api_token_expiry_fields(): array
{
    $exp = $GLOBALS['nur_api_token_expires_at'] ?? null;
    return is_int($exp)
        ? ['api_token_expires_at' => gmdate('Y-m-d\TH:i:s\Z', $exp)]
        : [];
}

/** Resolve a bearer token to its active app user, or null.
 *  Applies the v17.6 sliding refresh + legacy cap (see above). */
function app_user_from_api_token(string $token): ?array
{
    try {
        $stmt = db()->prepare(
            'SELECT u.id, u.email, u.display_name, u.lang, u.mode, u.family_id,
                    u.email_verified_at, u.created_at,
                    t.id AS token_id, UNIX_TIMESTAMP(t.expires_at) AS token_expires_ts
               FROM app_user_tokens t
               JOIN app_users u ON u.id = t.app_user_id
              WHERE t.token_hash = ? AND t.purpose = ?
                AND t.used_at IS NULL AND t.expires_at > NOW()
                AND u.is_active = 1
              LIMIT 1'
        );
        $stmt->execute([app_token_hash($token), 'api_session']);
        $user = $stmt->fetch();
        if ($user === false) {
            return null;
        }
        $now = time();
        $expires = (int)$user['token_expires_ts'];
        $cap = $now + API_SESSION_TTL_DAYS * 86400;
        $target = $expires;
        if ($expires > $cap) {
            $target = $cap; // legacy 180-day token: cap, don't kill
        } elseif ($expires - $now < API_SESSION_REFRESH_BELOW_DAYS * 86400) {
            $target = $cap; // sliding refresh on use
        }
        if ($target !== $expires) {
            try {
                $upd = db()->prepare(
                    'UPDATE app_user_tokens SET expires_at = FROM_UNIXTIME(?)
                      WHERE id = ? AND used_at IS NULL'
                );
                $upd->execute([$target, (int)$user['token_id']]);
                $GLOBALS['nur_api_token_expires_at'] = $target;
            } catch (Throwable $ex) {
                error_log('api token refresh failed: ' . $ex->getMessage());
            }
        }
        unset($user['token_id'], $user['token_expires_ts']);
        return $user;
    } catch (Throwable $ex) {
        // e.g. migration-v17 (api_session ENUM) not run yet: fail closed.
        error_log('bearer auth failed (migration-v17 run?): ' . $ex->getMessage());
        return null;
    }
}

/** Revoke every live bearer session for an account (logout/reset/delete). */
function revoke_api_session_tokens(int $appUserId): void
{
    $stmt = db()->prepare(
        'UPDATE app_user_tokens SET used_at = NOW()
          WHERE app_user_id = ? AND purpose = ? AND used_at IS NULL'
    );
    $stmt->execute([$appUserId, 'api_session']);
}

function invalidate_app_tokens(int $appUserId): void
{
    // All purposes, api_session included: password reset and admin
    // invalidation must also kill native bearer sessions.
    $stmt = db()->prepare(
        'UPDATE app_user_tokens SET used_at = NOW() WHERE app_user_id = ? AND used_at IS NULL'
    );
    $stmt->execute([$appUserId]);
}

/**
 * Self-service / owner account deletion by anonymisation. The row stays
 * (so foreign keys and aggregate counts stay consistent) but every
 * identifier is destroyed: email, name, password, family link. Personal
 * rows (tokens, reminder prefs, community posts) are deleted; mosque
 * submissions are detached; feature requests under the old email are
 * anonymised. Audit entries keep no email — only the numeric id, via
 * entity_type/entity_id with a NULL admin user_id (audit_log.user_id is
 * an FK to the admin `users` table, never an app user).
 * Returns false when the account does not exist / is already deleted.
 */
function anonymize_app_user(int $appUserId, string $actor): bool
{
    $pdo = db();
    $sel = $pdo->prepare('SELECT email, deleted_at FROM app_users WHERE id = ? LIMIT 1');
    $sel->execute([$appUserId]);
    $row = $sel->fetch();
    if (!$row || $row['deleted_at'] !== null) {
        return false;
    }
    $oldEmail = (string)$row['email'];
    $hasProgress = false;
    try {
        $chk = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_progress'"
        );
        $chk->execute();
        $hasProgress = (int)$chk->fetchColumn() > 0;
    } catch (Throwable $ex) {
        $hasProgress = false;
    }
    $pdo->beginTransaction();
    try {
        $deletions = [
            'DELETE FROM app_user_tokens WHERE app_user_id = ?',
            'DELETE FROM reminder_prefs WHERE app_user_id = ?',
            'DELETE FROM community_posts WHERE author_app_user_id = ?',
            'UPDATE community_reports SET reporter_app_user_id = NULL WHERE reporter_app_user_id = ?',
            'UPDATE mosques SET submitted_by = NULL WHERE submitted_by = ?',
            'UPDATE families SET created_by_app_user_id = NULL WHERE created_by_app_user_id = ?',
        ];
        if ($hasProgress) {
            // v8: synced progress is personal data — erase it with the account.
            $deletions[] = 'DELETE FROM user_progress WHERE app_user_id = ?';
        }
        foreach ($deletions as $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$appUserId]);
        }
        $fr = $pdo->prepare(
            "UPDATE feature_requests SET name = NULL, email = NULL
             WHERE email = ? AND email <> ''"
        );
        $fr->execute([$oldEmail]);
        $upd = $pdo->prepare(
            "UPDATE app_users SET
                email = ?, password_hash = ?, display_name = '',
                family_id = NULL, is_active = 0, email_verified_at = NULL,
                last_login_at = NULL, deleted_at = NOW()
             WHERE id = ?"
        );
        $upd->execute([
            'deleted+' . $appUserId . '+' . bin2hex(random_bytes(6)) . '@deleted.invalid',
            hash_password(bin2hex(random_bytes(32))),
            $appUserId,
        ]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    audit_log(null, 'app_account_deleted', 'app_user', $appUserId, 'actor: ' . $actor);
    return true;
}
