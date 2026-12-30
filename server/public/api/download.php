<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/stats.php';
require_once dirname(__DIR__, 2) . '/src/version.php';

// Download counter + redirect (v8).
//
//   GET /api/download.php            -> count 1 APK download, 302 to the APK
//   GET /api/download.php?channel=apk
//
// The target comes from owner settings `apk_download_url`
// (default /download/nuralsadaqa.apk). It is validated to a same-site path
// or an https://nuralsadaqa.com URL, so this can never become an open
// redirect. Counting is aggregate-only (no IP/person rows) and best-effort:
// if the DB or migration-v8 is missing, the download still happens.
// HEAD requests redirect without counting (link checkers, previews).
api_bootstrap();

/** Only same-site paths or our own https hosts may be redirect targets. */
function safe_download_target(string $url): string
{
    $default = '/download/nuralsadaqa.apk';
    $url = trim($url);
    if ($url === '') {
        return $default;
    }
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')
        && !str_contains($url, '\\')) {
        return $url;
    }
    $parts = parse_url($url);
    if (is_array($parts)
        && ($parts['scheme'] ?? '') === 'https'
        && in_array(strtolower((string)($parts['host'] ?? '')),
                    ['nuralsadaqa.com', 'www.nuralsadaqa.com'], true)) {
        return $url;
    }
    return $default;
}

// GET ?info=1 -> JSON release facts (version, size, SHA-256) without
// counting a download or redirecting. The landing page shows these.
if (($_GET['info'] ?? '') === '1') {
    $info = apk_release_info();
    json_response([
        'ok' => true,
        'version' => $info['version'],
        'download_url' => '/api/download.php?channel=apk',
        'apk_url' => $info['url'],
        'size_bytes' => $info['size_bytes'],
        'sha256' => $info['sha256'],
        'available' => $info['available'],
    ]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    json_response(['error' => 'Method not allowed.'], 405);
}
$channel = strtolower((string)($_GET['channel'] ?? 'apk'));
if (!in_array($channel, ['apk', 'web', 'play', 'other'], true)) {
    $channel = 'apk';
}

$target = '/download/nuralsadaqa.apk';
try {
    $target = safe_download_target(setting_get('apk_download_url', $target));
} catch (Throwable $ex) {
    error_log('download target lookup failed: ' . $ex->getMessage());
}

if ($method === 'GET') {
    // Anti-inflation: beyond 10/hour from one hashed IP bucket we still
    // serve the file, we just stop counting. No raw IP is stored.
    try {
        if (rate_limit('download_' . $channel, 10, 3600)) {
            record_download($channel);
        }
    } catch (Throwable $ex) {
        error_log('download counting failed: ' . $ex->getMessage());
    }
}

header('Location: ' . $target, true, 302);
header('Cache-Control: no-store');
exit;
