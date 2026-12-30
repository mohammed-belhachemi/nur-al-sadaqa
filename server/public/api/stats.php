<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/stats.php';

// Public aggregate stats (downloads + accounts only).
//
//   GET  /api/stats.php
//        -> {ok, available, stats:{downloads, accounts},
//            apk:{version, sha256}, generated_at}
//        Aggregates ONLY. When the DB/migration is not ready,
//        available:false and clients must show a fallback, never fake data.
//
// v17.6: the opt-in heartbeat POST (install_id presence counting) was
// REMOVED — the shipped client never sent it. Any POST now answers
// 410 Gone so old/test clients learn it is gone, not silently counted.
api_bootstrap();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        json_response(public_stats());
    }
    json_response([
        'error' => 'Heartbeat was removed in v17.6. No presence data is collected.',
        'code' => 'endpoint_disabled',
        'endpoint' => 'stats-heartbeat',
    ], 410);
} catch (Throwable $ex) {
    error_log('stats api failed: ' . $ex->getMessage());
    if ($method === 'GET') {
        // The website counters must degrade to their fallback, not error.
        json_response(['ok' => true, 'available' => false, 'reason' => 'unavailable']);
    }
    json_response(['error' => 'Server error.'], 500);
}
