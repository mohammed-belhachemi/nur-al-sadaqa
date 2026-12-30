<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';
require_once dirname(__DIR__, 2) . '/src/version.php';
api_bootstrap(); // same-origin CORS only, never '*'

try {
    db()->query('SELECT 1');
    json_response(['ok' => true, 'service' => 'nur-alsadaqa',
        'version' => app_version_current(), 'time' => date('c')]);
} catch (Throwable $ex) {
    error_log('health check failed: ' . $ex->getMessage());
    json_response(['ok' => false], 503);
}
