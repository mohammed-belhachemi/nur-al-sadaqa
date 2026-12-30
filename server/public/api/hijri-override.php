<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';
api_bootstrap(); // same-origin CORS only, never '*'
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_hijri_override_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_hijri_override_enabled', 'hijri-override');

// GET ?date=YYYY-MM-DD — manual Hijri correction, or null if none set.
try {
    $date = isset($_GET['date']) && is_string($_GET['date']) ? $_GET['date'] : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) {
        json_response(['error' => 'Invalid date.'], 422);
    }
    $stmt = db()->prepare(
        'SELECT gregorian_date, hijri_date, hijri_label, announcement_source
         FROM hijri_overrides WHERE gregorian_date = ?'
    );
    $stmt->execute([$date]);
    json_response(['date' => $date, 'override' => $stmt->fetch() ?: null]);
} catch (Throwable $ex) {
    error_log('hijri-override failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
