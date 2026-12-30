<?php
declare(strict_types=1);

// Nur al-Sadaqa v2 — security helpers. See docs/SECURITY-PENTEST.md.
// Rules enforced here: strict headers, same-origin-only CORS (never '*'),
// bounded JSON bodies, DB-backed rate limiting, upload validation,
// password policy. No secrets live in this file.

require_once __DIR__ . '/db.php';

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/**
 * Send hardening headers. $html=true for admin pages (inline <style> is used
 * there, so style-src allows 'unsafe-inline'; scripts stay 'self' only —
 * admin pages must not use inline event handlers or inline <script>).
 */
function security_headers(bool $html = false): void
{
    if (headers_sent() || PHP_SAPI === 'cli') {
        return;
    }
    if ($html) {
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; "
            . "connect-src 'self'; object-src 'none'; base-uri 'self'; "
            . "form-action 'self'; frame-ancestors 'none'");
    } else {
        header("Content-Security-Policy: default-src 'none'; base-uri 'none'; "
            . "form-action 'none'; frame-ancestors 'none'");
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store');
    if (is_https()) {
        // No 'preload': that is a one-way door; add it only deliberately.
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/**
 * Raw Authorization header, however the SAPI exposes it. Apache CGI/FPM
 * may strip it; public/.htaccess re-exports it as HTTP_AUTHORIZATION.
 */
function request_authorization_header(): string
{
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        $value = $_SERVER[$key] ?? '';
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
    }
    if (function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $name => $value) {
            if (strtolower((string)$name) === 'authorization' && trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
    }
    return '';
}

function request_has_authorization_header(): bool
{
    return request_authorization_header() !== '';
}

/**
 * Bearer api_session token (64-hex, issued once at android login/register),
 * or null when the header is absent/malformed. A malformed header still
 * counts as a bearer attempt: callers must then ignore the session cookie
 * (see current_app_user), never fall back to it.
 */
function bearer_token_from_request(): ?string
{
    if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', request_authorization_header(), $m)) {
        return strtolower($m[1]);
    }
    return null;
}

/** True when this request is the auth endpoint (login/register live there). */
function request_is_auth_endpoint(): bool
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    return str_ends_with($script, '/api/auth.php');
}

/**
 * Native first-run auth: the Android WebView runs from file://, so Origin
 * is the literal "null" and it holds no bearer token yet. Peek the
 * (bounded) JSON/form body so ONLY these auth.php requests get a readable
 * CORS response from "null" without an Authorization header:
 *   - GET ?action=me (launch session check; answers user:null signed out)
 *   - POST {action:login|register, client:"android"} (issues the bearer)
 *   - POST the public, rate-limited, generic/token-possession actions
 *     forgot-password / resend-verification / verify-email /
 *     reset-password (the shipped app sends no client flag for these;
 *     they trust no ambient authority — see cors_same_origin()).
 * Every other null-origin request still needs an Authorization header.
 * php://input is re-readable, so json_body() later sees the same body.
 */
function null_origin_native_login_request(): bool
{
    if (!request_is_auth_endpoint()) {
        return false;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        return (string)($_GET['action'] ?? 'me') === 'me';
    }
    if ($method !== 'POST') {
        return false;
    }
    $input = $_POST;
    if ($input === []) {
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $input = is_array($decoded) ? $decoded : [];
    }
    $action = $input['action'] ?? '';
    if (in_array($action, ['login', 'register'], true)) {
        return ($input['client'] ?? '') === 'android';
    }
    return in_array($action, ['forgot-password', 'resend-verification',
        'verify-email', 'reset-password'], true);
}

/**
 * CORS: same-origin only, plus exact origins listed in config
 * 'allowed_origins'. Never the wildcard, because responses may be
 * credentialed (session cookie).
 *
 * One deliberate exception for the native Android WebView (file://, so
 * Origin "null", and the SameSite=Lax session cookie can never work
 * cross-site): "null" is allowed only when the request carries an
 * Authorization header (bearer token — non-ambient, so no cookie is
 * involved), its preflight asks to send Authorization, or it is one of
 * the native/public auth.php requests in
 * null_origin_native_login_request() (preflight for auth.php included:
 * a preflight carries no body/credentials/data, and the actual request
 * is re-gated here and by CSRF/auth in the endpoint).
 *
 * Allow-Credentials IS sent for that scoped "null" set — required, not
 * decorative: the shipped v17.3 app fetches with credentials:"include"
 * (lib.js apiJson), and a credentialed CORS request is blocked by the
 * WebView unless BOTH the preflight and the actual response carry
 * Access-Control-Allow-Credentials: true. Without it first-run register
 * died at preflight ("cannot connect to server") even though the server
 * answered 204/422 correctly. This does not expose cookie authority to
 * a sandboxed frame claiming Origin "null": the session cookie is
 * SameSite=Lax, so it is never sent on a cross-site fetch; when an
 * Authorization header is present current_app_user() ignores the cookie
 * entirely; the public auth actions answer generically, are
 * rate-limited, and verify/reset need the emailed token; and every
 * cookie-authenticated write still requires its CSRF token. Newer app
 * builds send credentials:"omit" from file://, but already-installed
 * builds need this compatibility. Never '*', never other origins, and
 * never "null" outside the scoped set above.
 * Handles preflight (OPTIONS) and exits for it.
 */
function cors_same_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!is_string($origin) || $origin === '') {
        return; // Non-browser or same-origin GET without Origin: nothing to do.
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $ownOrigin = (is_https() ? 'https://' : 'http://') . $host;
    try {
        $allowed = app_config()['allowed_origins'] ?? [];
    } catch (Throwable $ex) {
        $allowed = [];
    }
    $isNullOrigin = $origin === 'null';
    // "null" never joins the general allowed set, even if misconfigured
    // into allowed_origins: it only ever gets the scoped path below.
    $isAllowed = !$isNullOrigin && (hash_equals($ownOrigin, $origin)
        || (is_array($allowed) && in_array($origin, $allowed, true)));
    $preflightHeaders = array_map(
        static fn(string $h): string => strtolower(trim($h)),
        explode(',', (string)($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? ''))
    );
    $nullBearer = $isNullOrigin && (request_has_authorization_header()
        || in_array('authorization', $preflightHeaders, true));
    $nullNativeLogin = $isNullOrigin && ((($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS'
            && request_is_auth_endpoint())
        || null_origin_native_login_request());
    $nullAllowed = $nullBearer || $nullNativeLogin;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        security_headers();
        if (!$isAllowed && !$nullAllowed) {
            http_response_code(403);
            exit;
        }
        header('Access-Control-Allow-Origin: ' . $origin);
        // Scoped "null" set included: credentialed preflights from the
        // shipped app fail without this (see docblock above).
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, Authorization');
        header('Access-Control-Max-Age: 600');
        header('Vary: Origin, Access-Control-Request-Headers');
        http_response_code(204);
        exit;
    }
    if ($isAllowed) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    } elseif ($nullAllowed) {
        // Scoped bearer/native-auth read access. Allow-Credentials is
        // required for the shipped app's credentials:"include" fetch to
        // expose the response at all; it grants no cookie authority
        // (SameSite=Lax + bearer-ignores-cookie + CSRF — see docblock).
        header('Access-Control-Allow-Origin: null');
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }
    // Disallowed cross-origin: emit no CORS headers; the browser blocks reads.
    // State-changing endpoints additionally require a CSRF token (or a
    // non-ambient bearer token), so a forged cross-site POST cannot
    // succeed even though the request reaches us.
}

/** Call first in every public API endpoint. */
function api_bootstrap(): void
{
    security_headers(false);
    cors_same_origin();
}

/**
 * Read a JSON (or form) request body with a hard size cap.
 * Returns [] for an empty body. Exits 413/400 on abuse.
 */
function json_body(int $maxBytes = 16384): array
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > $maxBytes) {
        json_response(['error' => 'Request body too large.'], 413);
    }
    if ($_POST !== []) {
        return $_POST;
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || trim((string)$raw) === '') {
        return [];
    }
    if (strlen((string)$raw) > $maxBytes) {
        json_response(['error' => 'Request body too large.'], 413);
    }
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) {
        json_response(['error' => 'Invalid JSON body.'], 400);
    }
    return $decoded;
}

/** Trimmed string input, length-capped in characters. Non-strings become ''. */
function input_str(array $input, string $key, int $maxChars): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) && !is_numeric($value)) {
        return '';
    }
    return mb_substr(trim((string)$value), 0, $maxChars);
}

function input_int(array $input, string $key, int $default = 0): int
{
    $value = $input[$key] ?? null;
    return is_numeric($value) ? (int)$value : $default;
}

/** Honeypot: a hidden field humans never fill. Pretend success upstream. */
function honeypot_tripped(array $input): bool
{
    return !empty($input['website']);
}

/**
 * DB-backed fixed-window rate limit. $bucket names the action+identifier
 * (already non-sensitive, e.g. 'mosque_submit'); the client IP hash is
 * appended here. Returns true when the request is allowed.
 * Fails OPEN with a log line if the table is missing (pre-migration) so a
 * forgotten migration degrades throttling instead of taking the site down;
 * login throttling (login_attempts) is separate and fail-closed by query.
 */
function rate_limit(string $bucket, int $maxHits, int $windowSeconds): bool
{
    try {
        $windowStart = intdiv(time(), $windowSeconds) * $windowSeconds;
        $key = hash('sha256', $bucket . '|' . client_ip_hash());
        $stmt = db()->prepare(
            'INSERT INTO rate_limits (bucket_key, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1'
        );
        $stmt->execute([$key, $windowStart]);
        $sel = db()->prepare('SELECT hits FROM rate_limits WHERE bucket_key = ? AND window_start = ?');
        $sel->execute([$key, $windowStart]);
        if (random_int(1, 100) === 1) {
            $gc = db()->prepare('DELETE FROM rate_limits WHERE window_start < ?');
            $gc->execute([time() - 86400]);
        }
        return (int)$sel->fetchColumn() <= $maxHits;
    } catch (Throwable $ex) {
        error_log('rate_limit unavailable (run migration-v2.sql?): ' . $ex->getMessage());
        return true;
    }
}

function rate_limit_or_429(string $bucket, int $maxHits, int $windowSeconds): void
{
    if (!rate_limit($bucket, $maxHits, $windowSeconds)) {
        header('Retry-After: ' . $windowSeconds);
        json_response(['error' => 'Too many requests. Please try again later.'], 429);
    }
}

/** @return string[] human-readable policy errors (empty = acceptable). */
function password_policy_errors(string $password, string $email = ''): array
{
    $errors = [];
    $len = mb_strlen($password);
    if ($len < 10) {
        $errors[] = 'Password must be at least 10 characters.';
    }
    if ($len > 128) {
        $errors[] = 'Password must be at most 128 characters.';
    }
    $common = ['password', 'password123', '1234567890', 'qwerty1234', 'letmein123',
               'nuralsadaqa', 'sadaqa1234', 'allah12345', 'bismillah1'];
    if (in_array(strtolower($password), $common, true)) {
        $errors[] = 'That password is too common. Choose another.';
    }
    $local = strtolower(strstr($email, '@', true) ?: '');
    if ($local !== '' && strlen($local) >= 4 && stripos($password, $local) !== false) {
        $errors[] = 'Password must not contain your email name.';
    }
    return $errors;
}

/** Argon2id when the PHP build offers it, otherwise PASSWORD_DEFAULT. */
function hash_password(string $password): string
{
    if (defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true)) {
        return password_hash($password, PASSWORD_ARGON2ID);
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

/** Timing-equalisation hash for unknown accounts (Argon2id cost matches
 *  real hashes; the plaintext was random and discarded — not a secret). */
function dummy_password_hash(): string
{
    return '$argon2id$v=19$m=65536,t=4,p=1$kL+tSHxSUFSVfFx+cOrgHg$9qqrIjhRnFtEHxvimsTKOE2Bswm/j7PaEf/nFUOno64';
}

/** Arabic twins of password_policy_errors() for the Arabic-first client. */
function password_policy_errors_ar(string $password, string $email = ''): array
{
    $map = [
        'Password must be at least 10 characters.' => 'يجب أن تكون كلمة المرور 10 أحرف على الأقل.',
        'Password must be at most 128 characters.' => 'يجب ألا تتجاوز كلمة المرور 128 حرفاً.',
        'That password is too common. Choose another.' => 'كلمة المرور هذه شائعة جداً، اختر غيرها.',
        'Password must not contain your email name.' => 'يجب ألا تحتوي كلمة المرور على اسم بريدك الإلكتروني.',
    ];
    return array_map(static fn(string $e): string => $map[$e] ?? $e,
        password_policy_errors($password, $email));
}

function password_hash_is_current(string $hash): bool
{
    if (defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true)) {
        return !password_needs_rehash($hash, PASSWORD_ARGON2ID);
    }
    return !password_needs_rehash($hash, PASSWORD_DEFAULT);
}

/**
 * Validate a future image upload WITHOUT trusting the client filename/type.
 * Returns ['ok'=>bool,'error'=>?string,'ext'=>?string,'mime'=>?string].
 * Caller must store under random_upload_name() outside any exec path,
 * re-encode if possible, and serve with nosniff (see SECURITY-PENTEST.md).
 * No upload endpoint is enabled in v2; this is the gate for when one is.
 */
function validate_image_upload(array $file, int $maxBytes = 2097152): array
{
    $fail = static fn(string $msg): array => ['ok' => false, 'error' => $msg, 'ext' => null, 'mime' => null];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return $fail('Upload failed.');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return $fail('Upload failed.');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return $fail('Image must be between 1 byte and ' . $maxBytes . ' bytes.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime])) {
        return $fail('Only JPEG, PNG or WebP images are allowed.');
    }
    $info = @getimagesize($tmp);
    if ($info === false || ($info['mime'] ?? '') !== $mime) {
        return $fail('File is not a valid image.');
    }
    if ($info[0] > 4096 || $info[1] > 4096) {
        return $fail('Image dimensions are too large.');
    }
    return ['ok' => true, 'error' => null, 'ext' => $allowed[$mime], 'mime' => $mime];
}

function random_upload_name(string $ext): string
{
    return bin2hex(random_bytes(16)) . '.' . $ext;
}

/** Lite session fingerprint: user-agent hash only (mobile IPs change often). */
function session_fingerprint(): string
{
    return hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

/** Deterministic daily pick: same offset for everyone on a given seed. */
function deterministic_offset(string $seed, int $count): int
{
    if ($count <= 0) {
        return 0;
    }
    return (int)(sprintf('%u', crc32($seed)) % $count);
}

function setting_bool(string $key, bool $default = false): bool
{
    try {
        $value = setting_get($key, $default ? '1' : '0');
    } catch (Throwable $ex) {
        return $default;
    }
    return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
}

/**
 * v17.6 endpoint kill-switch: public endpoints the shipped app and
 * landing do not call are OFF by default (410 Gone, JSON) to shrink
 * attack surface. The owner can re-enable one deliberately by
 * setting its flag to 1 in settings (see docs/V176-ENDPOINTS.md).
 * DB-down also means disabled (setting_bool falls back to default).
 */
function api_require_enabled(string $flag, string $endpoint): void
{
    if (!setting_bool($flag, false)) {
        json_response([
            'error' => 'This endpoint is disabled.',
            'code' => 'endpoint_disabled',
            'endpoint' => $endpoint,
        ], 410);
    }
}
