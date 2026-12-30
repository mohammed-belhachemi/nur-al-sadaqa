<?php
declare(strict_types=1);

// Nur al-Sadaqa — aggregate public stats + download counter.
//
// Privacy contract:
//   * Everything returned here is an AGGREGATE count. No emails, no names,
//     no IPs, no per-person rows ever leave this file.
//   * v17.6: the opt-in heartbeat / install_id presence counting was
//     REMOVED entirely (the shipped client never sent it; unused
//     tracking-shaped code invites justified suspicion). There is no
//     active-device counting of any kind. Old heartbeat_* tables, if
//     present in the DB, are simply no longer read or written; the
//     owner may drop them (no migration is required to run v17.6).
//   * Every query is failure-tolerant: before migration-v8 runs, counts
//     read as 0 / unavailable instead of taking the site down.

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/version.php';

/** Count query that reads as null when its table does not exist yet. */
function stats_count(string $sql, array $params = []): ?int
{
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? 0 : (int)$value;
    } catch (Throwable $ex) {
        return null;
    }
}

function stats_counter(string $key): ?int
{
    return stats_count(
        'SELECT counter_value FROM stats_counters WHERE counter_key = ?',
        [$key]
    );
}

/**
 * Public aggregate stats for the website counters + app "about" screen.
 * Shape is stable for clients; `available:false` means the DB/migration
 * is not ready yet and the UI should show its fallback, not fake numbers.
 */
function public_stats(): array
{
    $enabled = true;
    try {
        $enabled = setting_bool('public_stats_enabled', true);
    } catch (Throwable $ex) {
        $enabled = true;
    }
    if (!$enabled) {
        return ['ok' => true, 'available' => false, 'reason' => 'disabled'];
    }

    $downloads   = stats_counter('apk_downloads');
    $accounts    = stats_count(
        'SELECT COUNT(*) FROM app_users WHERE is_active = 1 AND deleted_at IS NULL'
    );
    // Honest availability: the counter table must exist, otherwise the
    // UI would show fabricated-looking zeros. Accounts alone is not enough.
    $available = $downloads !== null && $accounts !== null;

    $apkVersion = '';
    $apkSha256  = '';
    try {
        $apkVersion = app_version_effective(
            setting_get('apk_version', setting_get('app_version_stable', '')));
        $apkSha256  = setting_get('apk_sha256', '');
    } catch (Throwable $ex) {
        // Settings unavailable: shipped version is still a fact.
        $apkVersion = APP_VERSION;
    }

    return [
        'ok'        => true,
        'available' => $available,
        'stats'     => [
            'downloads'    => $downloads ?? 0,
            'accounts'     => $accounts ?? 0,
        ],
        'apk' => [
            'version' => $apkVersion,
            // Empty until the owner publishes the real release hash.
            'sha256'  => preg_match('/^[a-f0-9]{64}$/', strtolower($apkSha256))
                ? strtolower($apkSha256) : '',
        ],
        'generated_at' => date('c'),
    ];
}

/** Extra aggregates for the admin dashboard only (never public). */
function admin_stats(): array
{
    $public = public_stats();
    return [
        'ok'        => true,
        'available' => $public['available'] ?? false,
        'stats'     => array_merge($public['stats'] ?? [], [
            'downloads_today' => stats_count(
                'SELECT COALESCE(SUM(downloads),0) FROM download_daily WHERE day = CURDATE()'
            ) ?? 0,
            'downloads_7d' => stats_count(
                'SELECT COALESCE(SUM(downloads),0) FROM download_daily
                  WHERE day >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)'
            ) ?? 0,
            'accounts_today' => stats_count(
                'SELECT COUNT(*) FROM app_users WHERE DATE(created_at) = CURDATE()'
            ) ?? 0,
            'accounts_7d' => stats_count(
                'SELECT COUNT(*) FROM app_users
                  WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)'
            ) ?? 0,
            'accounts_total' => stats_count('SELECT COUNT(*) FROM app_users') ?? 0,
            'progress_synced_accounts' => stats_count(
                'SELECT COUNT(*) FROM user_progress'
            ) ?? 0,
        ]),
        'generated_at' => date('c'),
    ];
}

/**
 * Count one download (aggregate only). Returns false when the counter
 * tables are missing — the caller must still serve the download.
 */
function record_download(string $channel = 'apk'): bool
{
    if (!in_array($channel, ['apk', 'web', 'play', 'other'], true)) {
        $channel = 'other';
    }
    try {
        $pdo = db();
        $stmt = $pdo->prepare(
            'INSERT INTO stats_counters (counter_key, counter_value) VALUES (?, 1)
             ON DUPLICATE KEY UPDATE counter_value = counter_value + 1'
        );
        $stmt->execute([$channel . '_downloads']);
        $daily = $pdo->prepare(
            'INSERT INTO download_daily (day, channel, downloads)
             VALUES (CURDATE(), ?, 1)
             ON DUPLICATE KEY UPDATE downloads = downloads + 1'
        );
        $daily->execute([$channel]);
        return true;
    } catch (Throwable $ex) {
        error_log('record_download failed (migration-v8 run?): ' . $ex->getMessage());
        return false;
    }
}
