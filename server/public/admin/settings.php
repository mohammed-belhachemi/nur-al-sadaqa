<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/version.php';

$user = require_role(['owner']);
$pdo = db();

// Whitelist: key => [label, kind]  kind: text|url|email
$allowed = [
    'site_name'     => ['Site name', 'text'],
    'telegram_url'  => ['Telegram channel URL', 'url'],
    'instagram_url' => ['Instagram URL', 'url'],
    'youtube_url'   => ['YouTube URL', 'url'],
    // donation_url / flag_donations_link deliberately absent: donations
    // are hard-off in v17 (code gate in src/version.php).
    'contact_email' => ['Contact email', 'email'],
    // v2: community kill switch + version gate. Community stays OFF until
    // scholar moderators are ready (docs/COMMUNITY-DESIGN.md).
    'community_enabled'     => ['Community enabled (0 = off, 1 = on)', 'toggle'],
    'announcements_enabled' => ['In-app announcements (0/1)', 'toggle'],
    'flag_studio'           => ['Feature: Studio (0/1)', 'toggle'],
    'flag_learn'            => ['Feature: Learn (0/1)', 'toggle'],
    'flag_mosques'          => ['Feature: Mosques (0/1)', 'toggle'],
    'flag_registrations'    => ['Feature: Registrations (0/1)', 'toggle'],
    'app_version'           => ['App version (shipped floor ' . APP_VERSION . ')', 'version'],
    'min_supported_version' => ['Minimum supported version (e.g. 1.0.0)', 'version'],
    'update_url'            => ['Update URL (store/site)', 'url'],
    'changelog_ar'          => ['Changelog (Arabic)', 'text'],
    'changelog_en'          => ['Changelog (English)', 'text'],
    'changelog_fr'          => ['Changelog (French)', 'text'],
    // v3 update channels. Legacy keys above remain the stable fallback.
    // Beta is opt-in per device; never push beta as a forced update.
    'app_version_stable'           => ['Stable channel version (floor ' . APP_VERSION . ')', 'version'],
    'min_supported_version_stable' => ['Stable minimum supported version', 'version'],
    'update_url_stable'            => ['Stable update URL', 'url'],
    'app_version_beta'             => ['Beta channel version (floor ' . APP_VERSION . ')', 'version'],
    'min_supported_version_beta'   => ['Beta minimum supported version', 'version'],
    'update_url_beta'              => ['Beta update URL', 'url'],
    'changelog_beta_ar'            => ['Beta changelog (Arabic)', 'text'],
    'changelog_beta_en'            => ['Beta changelog (English)', 'text'],
    'changelog_beta_fr'            => ['Beta changelog (French)', 'text'],
    // v8: public stats / heartbeat kill switches + APK download target.
    // apk_download_url may be a same-site path (/download/nuralsadaqa.apk)
    // or an https://nuralsadaqa.com URL — api/download.php enforces this.
    // apk_sha256: paste the REAL release hash only (64 hex chars).
    'public_stats_enabled' => ['Public stats counters (0/1)', 'toggle'],
    'heartbeat_enabled'    => ['Opt-in heartbeat counting (0/1)', 'toggle'],
    'apk_download_url'     => ['APK download path/URL', 'path'],
    'apk_version'          => ['APK version shown on site', 'version'],
    'apk_sha256'           => ['APK SHA-256 (64 hex, real release only)', 'sha256'],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $errors = [];
    $values = [];
    foreach ($allowed as $key => [$label, $kind]) {
        $value = isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
        if ($value !== '' && $kind === 'url'
            && (!filter_var($value, FILTER_VALIDATE_URL) || !str_starts_with($value, 'https://'))) {
            $errors[] = $label . ' must be a valid https:// URL.';
        }
        if ($value !== '' && $kind === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $errors[] = $label . ' is invalid.';
        }
        if ($kind === 'toggle' && !in_array($value, ['0', '1'], true)) {
            $errors[] = $label . ' must be 0 or 1.';
        }
        if ($kind === 'version' && $value !== ''
            && !preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $value)) {
            $errors[] = $label . ' must look like 2.1.0 or 2.2.0-beta.1.';
        }
        if ($kind === 'path' && $value !== ''
            && !((str_starts_with($value, '/') && !str_starts_with($value, '//'))
                 || str_starts_with($value, 'https://nuralsadaqa.com/')
                 || str_starts_with($value, 'https://www.nuralsadaqa.com/'))) {
            $errors[] = $label . ' must be a /path or https://nuralsadaqa.com URL.';
        }
        if ($kind === 'sha256' && $value !== ''
            && !preg_match('/^[a-f0-9]{64}$/', strtolower($value))) {
            $errors[] = $label . ' must be 64 hex characters (or empty).';
        }
        if (mb_strlen($value) > 1000) {
            $errors[] = $label . ' is too long.';
        }
        // Version settings can advertise newer, never below shipped.
        if (in_array($key, ['app_version', 'app_version_stable', 'app_version_beta', 'apk_version'], true)
            && $value !== '') {
            $value = app_version_effective($value);
        }
        $values[$key] = $value;
    }
    // Force-clear any stale donation settings on every save.
    $values['donation_url'] = '';
    $values['flag_donations_link'] = '0';
    if ($errors !== []) {
        flash(implode(' ', $errors), 'err');
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        );
        foreach ($values as $key => $value) {
            $stmt->execute([$key, $value, (int)$user['id']]);
        }
        audit_log((int)$user['id'], 'settings_updated', 'settings', null, implode(',', array_keys($values)));
        flash('Settings saved.');
    }
    header('Location: settings.php');
    exit;
}

admin_header('Settings', $user);
?>
<div class="card">
<form method="post">
<?= csrf_field() ?>
<?php foreach ($allowed as $key => [$label, $kind]): ?>
<label><?= e($label) ?></label>
<input name="<?= e($key) ?>" value="<?= e($kind === 'version' && setting_get($key) !== '' ? app_version_effective(setting_get($key)) : setting_get($key)) ?>"
       <?= $kind === 'url' ? 'placeholder="https://…"' : '' ?>>
<?php endforeach; ?>
<p><button type="submit">Save settings</button></p>
</form>
</div>
<?php admin_footer(); ?>
