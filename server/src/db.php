<?php
declare(strict_types=1);

function app_config(): array
{
    static $config = null;
    if ($config === null) {
        $path = dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            throw new RuntimeException('config.php is missing. Copy config.sample.php to config.php and fill it in.');
        }
        $config = require $path;
        if (!is_array($config) || empty($config['db']['host'])) {
            throw new RuntimeException('config.php is invalid.');
        }
        date_default_timezone_set($config['timezone'] ?? 'Africa/Algiers');
    }
    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = app_config()['db'];
    // Host may carry an explicit port ("host:3307") for local testing;
    // Strato's host needs none. Unix-socket paths pass through untouched.
    $host = (string)$c['host'];
    $port = '';
    if (preg_match('/^(.+):(\d{1,5})$/', $host, $m) && !str_contains($host, '/')) {
        $host = $m[1];
        $port = ';port=' . $m[2];
    }
    $dsn = sprintf(
        'mysql:host=%s%s;dbname=%s;charset=%s',
        $host,
        $port,
        $c['name'],
        $c['charset'] ?? 'utf8mb4'
    );
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function client_ip_hash(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    return hash('sha256', $ip . '|' . (app_config()['app_key'] ?? ''));
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    if (function_exists('security_headers')) {
        security_headers(false);
    } else {
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function setting_get(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false || $value === null ? $default : (string)$value;
}
