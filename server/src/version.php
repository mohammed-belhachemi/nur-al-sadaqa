<?php
declare(strict_types=1);

/**
 * Single source of truth for the shipped release (v17).
 *
 * Every endpoint/admin screen derives its version from here. Owner
 * settings may advertise a NEWER release (e.g. 17.1.0 once it exists),
 * but a stale setting (the old stale seeds) can never drag the public
 * version below the code that is actually deployed.
 */
const APP_VERSION = '17.6.0';
const APP_MIN_SUPPORTED_VERSION = '1.0.0';

/** Donations are NOT collected in v17: no entity/counsel yet, ledger is
 *  frozen at zero and no collection link is ever published. This is a
 *  code-level gate, not a setting an admin toggle can flip. */
const DONATIONS_COLLECTION_ENABLED = false;

/** Effective public version: max(owner setting, shipped APP_VERSION). */
function app_version_effective(?string $settingValue): string
{
    $candidate = trim((string)$settingValue);
    if ($candidate === ''
        || !preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $candidate)) {
        return APP_VERSION;
    }
    return version_compare($candidate, APP_VERSION, '>=') ? $candidate : APP_VERSION;
}

/** Setting-backed effective version; safe when the DB is unreachable. */
function app_version_current(string $settingKey = 'app_version_stable'): string
{
    try {
        $value = setting_get($settingKey, '');
        if ($value === '' && $settingKey !== 'app_version') {
            $value = setting_get('app_version', '');
        }
        return app_version_effective($value);
    } catch (Throwable $ex) {
        return APP_VERSION;
    }
}

/**
 * APK release facts for the download endpoint / stats / config.
 * Size + SHA-256 are computed from the real file in public/download/
 * when present; an owner-pasted apk_sha256 setting is only a fallback
 * and must be 64 hex chars. Never invent a hash.
 *
 * @return array{version:string,url:string,size_bytes:?int,sha256:string,available:bool}
 */
function apk_release_info(): array
{
    $version = APP_VERSION;
    $url = '/download/nuralsadaqa.apk';
    $sha = '';
    try {
        $version = app_version_effective(
            setting_get('apk_version', setting_get('app_version_stable', ''))
        );
        $configuredUrl = trim(setting_get('apk_download_url', ''));
        if ($configuredUrl !== ''
            && ((str_starts_with($configuredUrl, '/')
                    && !str_starts_with($configuredUrl, '//')
                    && !str_contains($configuredUrl, '\\'))
                || preg_match('#^https://(www\.)?nuralsadaqa\.com/#', $configuredUrl))) {
            $url = $configuredUrl;
        }
        $configuredSha = strtolower(trim(setting_get('apk_sha256', '')));
        if (preg_match('/^[a-f0-9]{64}$/', $configuredSha)) {
            $sha = $configuredSha;
        }
    } catch (Throwable $ex) {
        // Settings unavailable: shipped defaults below still hold.
    }

    $size = null;
    $available = false;
    // Only a same-site /download/*.apk path maps to a local file. The
    // basename() + fixed directory make traversal impossible here.
    if (preg_match('#^/download/([A-Za-z0-9._-]+\.apk)$#', $url, $m)) {
        $path = dirname(__DIR__) . '/public/download/' . basename($m[1]);
        if (is_file($path)) {
            $available = true;
            $size = (int)filesize($path);
            $fileSha = hash_file('sha256', $path);
            if (is_string($fileSha) && $fileSha !== '') {
                $sha = $fileSha; // the real file wins over a pasted setting
            }
        }
    }
    return [
        'version'    => $version,
        'url'        => $url,
        'size_bytes' => $size,
        'sha256'     => $sha,
        'available'  => $available,
    ];
}

/** Default update download (owner setting update_url* may override
 *  with another nuralsadaqa.com URL; validated in api/version.php). */
const APP_UPDATE_URL_DEFAULT = 'https://nuralsadaqa.com/download/nuralsadaqa.apk';

/** Built-in "what's new" for the shipped release (v17.6.0), used
 *  when the owner changelog settings are empty so the update modal
 *  is never blank. Owner settings, when set, win per language. */
function app_changelog_defaults(): array
{
    return [
        'ar' => "ما الجديد في 17.6.0:\n"
            . "• يعمل التطبيق كاملاً دون حساب — الحساب اختياري للمزامنة فقط.\n"
            . "• الموقع تقريبي على مستوى المدينة فقط، ولا تُحفظ إحداثيات GPS الدقيقة.\n"
            . "• إشعار لطيف عند توفر إصدار جديد، دون إلزام أبداً.\n"
            . "• أذونات أقل (موقع تقريبي فقط) وخصوصية أوضح.",
        'en' => "What's new in 17.6.0:\n"
            . "• The app works fully without an account — an account is optional, for sync only.\n"
            . "• Location is city-level only; exact GPS coordinates are never stored.\n"
            . "• A gentle notice when a new version is available, never forced.\n"
            . "• Fewer permissions (approximate location only) and clearer privacy.",
        'fr' => "Nouveautés de la 17.6.0 :\n"
            . "• L'application fonctionne entièrement sans compte — le compte est facultatif, pour la synchronisation uniquement.\n"
            . "• Localisation au niveau de la ville uniquement ; les coordonnées GPS exactes ne sont jamais conservées.\n"
            . "• Un avis discret quand une nouvelle version est disponible, jamais forcé.\n"
            . "• Moins d'autorisations (localisation approximative uniquement) et une confidentialité plus claire.",
    ];
}
