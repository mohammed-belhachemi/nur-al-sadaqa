<?php
declare(strict_types=1);

function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
        if (function_exists('session_start_secure')) {
            session_start_secure();
        } else {
            // auth.php not loaded (some public APIs): still never start a
            // bare session — same cookie hardening as session_start_secure().
            $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
            session_set_cookie_params([
                'lifetime' => 2592000, 'path' => '/',
                'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || str_ends_with($host, 'nuralsadaqa.com'),
                'httponly' => true, 'samesite' => 'Lax',
            ]);
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            session_start();
        }
    }
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function csrf_rotate(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/** Token may arrive as a form field or the X-CSRF-Token header (JSON APIs). */
function csrf_sent_token(?string $fromBody = null): string
{
    $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (is_string($header) && $header !== '') {
        return $header;
    }
    if ($fromBody !== null && $fromBody !== '') {
        return $fromBody;
    }
    $post = $_POST['csrf_token'] ?? '';
    return is_string($post) ? $post : '';
}

function csrf_is_valid(?string $fromBody = null): bool
{
    $sent = csrf_sent_token($fromBody);
    return $sent !== '' && hash_equals(csrf_token(), $sent);
}

/** Call on every state-changing admin POST. Fails closed with 419. */
function csrf_verify(): void
{
    if (!csrf_is_valid()) {
        http_response_code(419);
        exit('Invalid or expired form token. Go back and try again.');
    }
}

/** JSON variant for public APIs. $body is the decoded request body, if any. */
function csrf_verify_api(array $body = []): void
{
    $fromBody = isset($body['csrf_token']) && is_string($body['csrf_token'])
        ? $body['csrf_token'] : null;
    if (!csrf_is_valid($fromBody)) {
        json_response(['error' => 'Invalid or expired token. Refresh and try again.'], 419);
    }
}
