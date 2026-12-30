<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';
require_once dirname(__DIR__, 2) . '/src/version.php';

// GET ?channel=stable|beta -> version gate for web/mobile clients.
// Values live in owner settings. Clients compare their own version with
// min_supported_version and show a gentle update prompt (never a hard
// lockout for prayer/Quran). Stable is the default; beta is opt-in only
// (a client asks for it explicitly after the user chooses the beta
// channel). Legacy top-level fields mirror the requested channel so older
// clients keep working; `channels` carries both for newer clients.
api_bootstrap();

function channel_payload(string $channel): array
{
    // Stable falls back to the legacy keys so pre-v3 installs keep working.
    $legacy = $channel === 'stable';
    $version = setting_get('app_version_' . $channel, '');
    if ($version === '') {
        $version = $legacy ? setting_get('app_version', '')
                           : setting_get('app_version_stable', setting_get('app_version', ''));
    }
    // Never advertise below the shipped release (stale old seeds).
    $version = app_version_effective($version);
    $min = setting_get('min_supported_version_' . $channel, '');
    if ($min === '') {
        $min = $legacy ? setting_get('min_supported_version', APP_MIN_SUPPORTED_VERSION)
                       : APP_MIN_SUPPORTED_VERSION;
    }
    $url = setting_get('update_url_' . $channel, '');
    if ($url === '' && $legacy) {
        $url = setting_get('update_url', '');
    }
    $prefix = $channel === 'beta' ? 'changelog_beta_' : 'changelog_';
    // Only our own https URLs may be advertised as the update target.
    if (!preg_match('#^https://(www\.)?nuralsadaqa\.com/#', $url)) {
        $url = APP_UPDATE_URL_DEFAULT;
    }
    $defaults = app_changelog_defaults();
    $changelog = [];
    foreach (['ar', 'en', 'fr'] as $lang) {
        $text = trim(setting_get($prefix . $lang, ''));
        $changelog[$lang] = $text !== '' ? $text : $defaults[$lang];
    }
    return [
        'channel'               => $channel,
        'app_version'           => $version,
        'min_supported_version' => $min,
        'update_url'            => $url,
        // Updates are NEVER forced: prayer/Quran must always work.
        'forced'                => false,
        'changelog'             => $changelog,
    ];
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $channel = (string)($_GET['channel'] ?? 'stable');
    if (!in_array($channel, ['stable', 'beta'], true)) {
        $channel = 'stable';
    }
    $stable = channel_payload('stable');
    $beta = channel_payload('beta');
    $selected = $channel === 'beta' ? $beta : $stable;
    json_response([
        'channel'               => $channel,
        'app_version'           => $selected['app_version'],
        'min_supported_version' => $selected['min_supported_version'],
        'update_url'            => $selected['update_url'],
        'forced'                => false,
        'community_enabled'     => setting_bool('community_enabled', false),
        'changelog'             => $selected['changelog'],
        'channels'              => ['stable' => $stable, 'beta' => $beta],
        'languages'             => ['ar', 'en', 'fr', 'ur', 'tr', 'id', 'ms', 'es', 'de'],
    ]);
} catch (Throwable $ex) {
    error_log('version api failed: ' . $ex->getMessage());
    // A version check must never break the app: answer with safe defaults.
    $fallback = [
        'channel' => 'stable', 'app_version' => APP_VERSION,
        'min_supported_version' => APP_MIN_SUPPORTED_VERSION,
        'update_url' => APP_UPDATE_URL_DEFAULT, 'forced' => false,
        'changelog' => app_changelog_defaults(),
    ];
    json_response([
        'channel'               => 'stable',
        'app_version'           => APP_VERSION,
        'min_supported_version' => APP_MIN_SUPPORTED_VERSION,
        'update_url'            => APP_UPDATE_URL_DEFAULT,
        'forced'                => false,
        'community_enabled'     => false,
        'changelog'             => app_changelog_defaults(),
        'channels'              => ['stable' => $fallback,
                                    'beta' => array_merge($fallback, ['channel' => 'beta'])],
        'languages'             => ['ar', 'en', 'fr', 'ur', 'tr', 'id', 'ms', 'es', 'de'],
    ]);
}
