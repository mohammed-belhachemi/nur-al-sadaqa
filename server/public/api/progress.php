<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/app_auth.php';

// Authenticated progress sync (v8) — one JSON document per app account.
//
//   GET  /api/progress.php
//        -> {ok, progress:{...}|null, schema_version, revision, updated_at,
//            csrf_token}
//   POST /api/progress.php  {action:"save", csrf_token, progress:{...},
//                            schema_version:1, base_revision:3,
//                            client_updated_at:"2026-12-20T22:00:00Z"}
//        -> {ok, revision, updated_at, csrf_token}
//        409 {error, revision, progress, updated_at} when base_revision is
//        stale — the client merges and retries; nothing is silently lost.
//   POST {action:"delete", csrf_token} -> clears the synced document.
//
// The document is the user's own app state (prayer/adhkar counters, khatma
// position, saved items, habits, settings…). It is stored verbatim after
// structural validation and returned only to its owner. Accounts stay
// OPTIONAL: signed-out progress lives on-device exactly as before.
// Client flow: GET api/auth.php?action=csrf (or this GET) for the token,
// register/login via api/auth.php, then save/load here with the session
// cookie (credentials:'same-origin'). Register/login persist via the
// 30-day HttpOnly session cookie (see src/auth.php).
// Native Android instead sends Authorization: Bearer <api_token> (from
// login/register with client:"android"): no CSRF token needed (bearer
// is non-ambient) and the session cookie is ignored.
api_bootstrap();
session_start_secure();

const PROGRESS_MAX_BYTES = 262144; // 256 KB — generous for counters/saved lists
const PROGRESS_MAX_NODES = 20000;

/** Structural validation: plain JSON data only, bounded size/depth. */
function progress_is_valid(mixed $value, int &$nodes, int $depth = 0): bool
{
    if (++$nodes > PROGRESS_MAX_NODES || $depth > 12) {
        return false;
    }
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            if (is_string($k) && mb_strlen($k) > 200) {
                return false;
            }
            if (!progress_is_valid($v, $nodes, $depth + 1)) {
                return false;
            }
        }
        return true;
    }
    if (is_string($value)) {
        return mb_strlen($value) <= 10000;
    }
    return is_int($value) || is_float($value) || is_bool($value) || $value === null;
}

/**
 * Coarse-location defense in depth (v17.6): round every lat/lng pair
 * in the synced document (the chosen place, or any nested copy an old
 * client may send) to 2 decimals (~1 km, city level) BEFORE storage,
 * and again on the way out so a pre-17.6 exact-GPS document is never
 * served back verbatim. The stored row is rewritten coarse on the
 * next save (the client merges + re-saves on sign-in).
 */
function progress_coarsen(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (isset($value['lat'], $value['lng'])
        && is_numeric($value['lat']) && is_numeric($value['lng'])) {
        $value['lat'] = round((float)$value['lat'], 2);
        $value['lng'] = round((float)$value['lng'], 2);
    }
    foreach ($value as $k => $v) {
        if (is_array($v)) {
            $value[$k] = progress_coarsen($v);
        }
    }
    return $value;
}

function progress_row(int $uid): ?array
{
    $stmt = db()->prepare(
        'SELECT progress_json, schema_version, revision, updated_at
           FROM user_progress WHERE app_user_id = ? LIMIT 1'
    );
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function progress_payload(?array $row): array
{
    if ($row === null) {
        return ['progress' => null, 'schema_version' => 1,
                'revision' => 0, 'updated_at' => null];
    }
    $decoded = json_decode((string)$row['progress_json'], true);
    return [
        'progress'       => is_array($decoded) ? progress_coarsen($decoded) : null,
        'schema_version' => (int)$row['schema_version'],
        'revision'       => (int)$row['revision'],
        'updated_at'     => $row['updated_at'],
    ];
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $user = require_app_user_api(); // 401 JSON when signed out
    $uid = (int)$user['id'];

    if ($method === 'GET') {
        json_response(array_merge(
            ['ok' => true, 'csrf_token' => csrf_token()],
            api_token_expiry_fields(),
            progress_payload(progress_row($uid))
        ));
    }
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed.'], 405);
    }

    $input = json_body(PROGRESS_MAX_BYTES);
    if (!app_auth_via_bearer()) {
        // Cookie-authenticated writes need CSRF; bearer writes do not
        // (non-ambient token, session cookie ignored — see app_auth.php).
        csrf_verify_api($input);
    }
    $action = input_str($input, 'action', 32) ?: 'save';

    if ($action === 'delete') {
        $stmt = db()->prepare('DELETE FROM user_progress WHERE app_user_id = ?');
        $stmt->execute([$uid]);
        json_response(['ok' => true, 'progress' => null, 'revision' => 0,
                       'csrf_token' => csrf_token()]);
    }
    if ($action !== 'save') {
        json_response(['error' => 'Unknown action.'], 422);
    }

    rate_limit_or_429('progress_save', 120, 3600);
    $progress = $input['progress'] ?? null;
    // Must be a JSON object (assoc array), not a list or scalar.
    if (!is_array($progress) || ($progress !== [] && array_is_list($progress))) {
        json_response(['error' => 'progress must be a JSON object.'], 422);
    }
    $nodes = 0;
    if (!progress_is_valid($progress, $nodes)) {
        json_response(['error' => 'progress document is too large or too deep.'], 422);
    }
    $progress = progress_coarsen($progress); // never store exact GPS
    $schemaVersion = input_int($input, 'schema_version', 1);
    if ($schemaVersion < 1 || $schemaVersion > 1000) {
        json_response(['error' => 'Invalid schema_version.'], 422);
    }
    $clientUpdatedAt = null;
    $rawClientTime = input_str($input, 'client_updated_at', 40);
    if ($rawClientTime !== '') {
        $ts = strtotime($rawClientTime);
        if ($ts !== false) {
            $clientUpdatedAt = date('Y-m-d H:i:s', $ts);
        }
    }
    $json = json_encode($progress, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > PROGRESS_MAX_BYTES) {
        json_response(['error' => 'progress document is too large.'], 413);
    }

    // Atomic compare-and-swap: the revision check and the write happen
    // in one transaction with the row locked, so two devices saving at
    // the same moment cannot silently overwrite each other — the loser
    // gets 409 + the winning document and merges client-side.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare(
            'SELECT progress_json, schema_version, revision, updated_at
               FROM user_progress WHERE app_user_id = ? LIMIT 1 FOR UPDATE'
        );
        $lock->execute([$uid]);
        $existing = $lock->fetch() ?: null;
        $currentRevision = $existing === null ? 0 : (int)$existing['revision'];
        if (isset($input['base_revision'])
            && (int)$input['base_revision'] !== $currentRevision) {
            $pdo->rollBack();
            json_response(array_merge(
                ['ok' => false,
                 'error' => 'Progress changed on another device. Merge and retry.',
                 'error_ar' => 'تغيّر تقدّمك على جهاز آخر. ادمج وحاول مجدداً.',
                 'csrf_token' => csrf_token()],
                progress_payload($existing)
            ), 409);
        }
        $stmt = $pdo->prepare(
            'INSERT INTO user_progress
                (app_user_id, progress_json, schema_version, revision, client_updated_at)
             VALUES (?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE
                progress_json = VALUES(progress_json),
                schema_version = VALUES(schema_version),
                revision = revision + 1,
                client_updated_at = VALUES(client_updated_at)'
        );
        $stmt->execute([$uid, $json, $schemaVersion, $clientUpdatedAt]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
    $saved = progress_row($uid);
    json_response(array_merge([
        'ok'         => true,
        'revision'   => $saved === null ? 1 : (int)$saved['revision'],
        'updated_at' => $saved['updated_at'] ?? null,
        'csrf_token' => csrf_token(),
    ], api_token_expiry_fields()));
} catch (Throwable $ex) {
    error_log('progress api failed: ' . $ex->getMessage()
        . ' (migration-v8 run?)');
    json_response(['error' => 'Server error.'], 500);
}
