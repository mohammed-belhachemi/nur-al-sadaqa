<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/app_auth.php';

// Dhikr reminder preferences for signed-in users (synced across devices;
// signed-out users keep device-local prefs). Notifications themselves are
// scheduled ON DEVICE — the server never pushes dhikr reminders.
//   GET  -> {prefs|null}
//   POST {dhikr, interval_minutes 15..1440, quiet_start? HH:MM,
//         quiet_end? HH:MM, is_enabled, csrf_token} -> save (upsert)
api_bootstrap();
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_reminders_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_reminders_enabled', 'reminders');
session_start_secure();

try {
    $user = require_app_user_api();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $stmt = db()->prepare(
            'SELECT dhikr, interval_minutes, quiet_start, quiet_end, is_enabled
             FROM reminder_prefs WHERE app_user_id = ?'
        );
        $stmt->execute([(int)$user['id']]);
        $prefs = $stmt->fetch() ?: null;
        if ($prefs !== null) {
            $prefs['interval_minutes'] = (int)$prefs['interval_minutes'];
            $prefs['is_enabled'] = (bool)$prefs['is_enabled'];
            $prefs['quiet_start'] = $prefs['quiet_start'] ? substr((string)$prefs['quiet_start'], 0, 5) : null;
            $prefs['quiet_end'] = $prefs['quiet_end'] ? substr((string)$prefs['quiet_end'], 0, 5) : null;
        }
        json_response(['prefs' => $prefs]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $input = json_body(4096);
    csrf_verify_api($input);
    rate_limit_or_429('reminders_save', 30, 3600);

    $dhikr = input_str($input, 'dhikr', 120) ?: 'subhanallah';
    $interval = input_int($input, 'interval_minutes', 60);
    $quietStart = input_str($input, 'quiet_start', 5);
    $quietEnd = input_str($input, 'quiet_end', 5);
    $enabled = !empty($input['is_enabled']) ? 1 : 0;

    $errors = [];
    if ($interval < 15 || $interval > 1440) {
        $errors[] = 'Interval must be between 15 and 1440 minutes.';
    }
    foreach (['Quiet start' => $quietStart, 'Quiet end' => $quietEnd] as $label => $value) {
        if ($value !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            $errors[] = $label . ' must be HH:MM.';
        }
    }
    if (($quietStart === '') !== ($quietEnd === '')) {
        $errors[] = 'Set both quiet hours, or neither.';
    }
    if ($errors !== []) {
        json_response(['error' => implode(' ', $errors)], 422);
    }

    $stmt = db()->prepare(
        'INSERT INTO reminder_prefs (app_user_id, dhikr, interval_minutes, quiet_start, quiet_end, is_enabled)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE dhikr = VALUES(dhikr),
             interval_minutes = VALUES(interval_minutes),
             quiet_start = VALUES(quiet_start), quiet_end = VALUES(quiet_end),
             is_enabled = VALUES(is_enabled)'
    );
    $stmt->execute([
        (int)$user['id'], $dhikr, $interval,
        $quietStart !== '' ? $quietStart . ':00' : null,
        $quietEnd !== '' ? $quietEnd . ':00' : null,
        $enabled,
    ]);
    json_response(['ok' => true]);
} catch (Throwable $ex) {
    error_log('reminders api failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
