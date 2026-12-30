<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/totp.php';

/**
 * Session cookie: HttpOnly + SameSite=Lax, Secure on HTTPS.
 * Timeouts: admin sessions idle out after 30 min and absolutely after 12 h;
 * public app-user sessions (app_user_id, no admin user_id) idle after 7 days
 * and absolutely after 30 days, so families are not logged out constantly.
 * Fingerprint-lite: a changed user-agent invalidates the session.
 */
function session_start_secure(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_set_cookie_params([
        // 30-day cookie: app register/login must persist across restarts.
        // Server-side idle/absolute timeouts below still cut sessions off
        // (admin 30 min/12 h, app 7 d/30 d), so admins gain no extra time.
        'lifetime' => 2592000,
        'path'     => '/',
        // Secure on HTTPS, and always on the production domain even if a
        // proxy hides the HTTPS flag from PHP (cookie must never go plain).
        'secure'   => is_https()
            || str_ends_with(strtolower((string)($_SERVER['HTTP_HOST'] ?? '')), 'nuralsadaqa.com'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();

    $now = time();
    $isAdmin = isset($_SESSION['user_id']);
    $idleLimit = $isAdmin ? 1800 : 604800;
    $absoluteLimit = $isAdmin ? 43200 : 2592000;
    $expired = (isset($_SESSION['_created']) && $now - (int)$_SESSION['_created'] > $absoluteLimit)
        || (isset($_SESSION['_last_seen']) && $now - (int)$_SESSION['_last_seen'] > $idleLimit)
        || (isset($_SESSION['_fingerprint'])
            && !hash_equals((string)$_SESSION['_fingerprint'], session_fingerprint()));
    if ($expired) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (!isset($_SESSION['_created'])) {
        $_SESSION['_created'] = $now;
    }
    $_SESSION['_last_seen'] = $now;
    $_SESSION['_fingerprint'] = session_fingerprint();
}

/** Call after any privilege change (login/register): new ID, fresh clocks. */
function session_establish(): void
{
    session_start_secure();
    session_regenerate_id(true);
    $_SESSION['_created'] = time();
    $_SESSION['_last_seen'] = time();
    $_SESSION['_fingerprint'] = session_fingerprint();
    csrf_rotate();
}

function current_user(): ?array
{
    session_start_secure();
    $id = $_SESSION['user_id'] ?? null;
    if (!is_int($id) && !ctype_digit((string)$id)) {
        return null;
    }
    static $user = null;
    if ($user === null) {
        try {
            $stmt = db()->prepare('SELECT id, username, email, role, session_version FROM users WHERE id = ? AND is_active = 1');
            $stmt->execute([(int)$id]);
            $user = $stmt->fetch() ?: false;
        } catch (Throwable $ex) {
            $stmt = db()->prepare('SELECT id, username, email, role FROM users WHERE id = ? AND is_active = 1');
            $stmt->execute([(int)$id]);
            $user = $stmt->fetch() ?: false;
        }
        // Password/2FA changes bump session_version: older sessions die.
        if ($user !== false && isset($user['session_version'], $_SESSION['admin_session_version'])
            && (int)$_SESSION['admin_session_version'] !== (int)$user['session_version']) {
            unset($_SESSION['user_id'], $_SESSION['admin_session_version']);
            $user = false;
        }
    }
    return $user === false ? null : $user;
}

/** Require login; optionally restrict to roles. Redirects to login if needed. */
function require_role(array $roles = []): array
{
    $user = current_user();
    if ($user === null) {
        header('Location: login.php');
        exit;
    }
    if ($roles !== [] && !in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('You do not have permission for this page.');
    }
    return $user;
}

function username_hash(string $username): string
{
    return hash('sha256', strtolower(trim($username)) . '|' . (app_config()['app_key'] ?? ''));
}

/** Basic throttling: 5 failures per username+IP in 15 minutes locks further tries. */
function login_is_throttled(string $username): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE username_hash = ? AND ip_hash = ? AND success = 0
           AND attempted_at > (NOW() - INTERVAL 15 MINUTE)'
    );
    $stmt->execute([username_hash($username), client_ip_hash()]);
    if ((int)$stmt->fetchColumn() >= 5) {
        return true;
    }
    // Second, IP-independent cap: rotating IPs cannot brute-force one
    // account. 20 failures/15 min across all IPs locks the username
    // briefly (owner waits 15 min; the alternative is unlimited guessing).
    $global = db()->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE username_hash = ? AND success = 0
           AND attempted_at > (NOW() - INTERVAL 15 MINUTE)'
    );
    $global->execute([username_hash($username)]);
    return (int)$global->fetchColumn() >= 20;
}

function login_record_attempt(string $username, bool $success): void
{
    $stmt = db()->prepare(
        'INSERT INTO login_attempts (username_hash, ip_hash, success) VALUES (?, ?, ?)'
    );
    $stmt->execute([username_hash($username), client_ip_hash(), $success ? 1 : 0]);
    if ($success) {
        $del = db()->prepare('DELETE FROM login_attempts WHERE username_hash = ? AND ip_hash = ? AND success = 0');
        $del->execute([username_hash($username), client_ip_hash()]);
    }
    // Retention (v17.6): login-attempt hashes are purged after 90 days
    // (opportunistic, no cron needed).
    if (random_int(1, 50) === 1) {
        try {
            db()->prepare(
                'DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 90 DAY)'
            )->execute();
        } catch (Throwable $ex) { /* purge is best-effort */ }
    }
}

/** Returns user row on success, null on bad credentials, 'throttled' when locked. */
function attempt_login(string $username, string $password, string $totpCode = '')
{
    if (login_is_throttled($username)) {
        return 'throttled';
    }
    $stmt = db()->prepare(
        'SELECT id, username, email, role, password_hash, totp_secret, totp_enabled FROM users
         WHERE username = ? AND is_active = 1 LIMIT 1'
    );
    $stmt->execute([trim($username)]);
    $user = $stmt->fetch();
    // Always run password_verify to avoid a username-enumeration timing gap.
    $hash = $user['password_hash'] ?? dummy_password_hash();
    $ok = password_verify($password, $hash) && $user !== false;
    if ($ok && !empty($user['totp_enabled'])) {
        $counter = totp_verify_counter((string)($user['totp_secret'] ?? ''), $totpCode);
        if ($counter === null) {
            login_record_attempt($username, false);
            audit_log((int)$user['id'], 'login_totp_failed', 'user', (int)$user['id']);
            return 'totp';
        }
        // Replay guard: a code (time-step) may be used once, ever.
        // Column arrives with migration-v17; before it, verify-only.
        try {
            $claim = db()->prepare(
                'UPDATE users SET totp_last_counter = ?
                 WHERE id = ? AND (totp_last_counter IS NULL OR totp_last_counter < ?)'
            );
            $claim->execute([$counter, (int)$user['id'], $counter]);
            if ($claim->rowCount() !== 1) {
                login_record_attempt($username, false);
                audit_log((int)$user['id'], 'login_totp_replay', 'user', (int)$user['id']);
                return 'totp';
            }
        } catch (Throwable $ex) {
            error_log('totp replay guard unavailable (migration-v17 run?): ' . $ex->getMessage());
        }
    }
    login_record_attempt($username, $ok);
    if (!$ok) {
        audit_log(null, 'login_failed', 'user', $user ? (int)$user['id'] : null, 'username: ' . trim($username));
        return null;
    }
    session_establish();
    unset($_SESSION['app_user_id'], $_SESSION['app_session_version']); // one identity per session
    $_SESSION['user_id'] = (int)$user['id'];
    try {
        $sv = db()->prepare('SELECT session_version FROM users WHERE id = ?');
        $sv->execute([(int)$user['id']]);
        $_SESSION['admin_session_version'] = (int)($sv->fetchColumn() ?: 1);
    } catch (Throwable $ex) { /* pre-migration-v17 */ }
    if (!password_hash_is_current((string)$user['password_hash'])) {
        $rehash = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $rehash->execute([hash_password($password), (int)$user['id']]);
    }
    $upd = db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
    $upd->execute([(int)$user['id']]);
    audit_log((int)$user['id'], 'login_success', 'user', (int)$user['id']);
    unset($user['password_hash'], $user['totp_secret']);
    return $user;
}

function logout(): void
{
    session_start_secure();
    $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    if ($uid) {
        audit_log($uid, 'logout', 'user', $uid);
    }
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'secure'   => $params['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_destroy();
}

function flash(string $message, string $type = 'ok'): void
{
    session_start_secure();
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function flash_take(): ?array
{
    session_start_secure();
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}
