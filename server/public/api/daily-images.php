<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';

// GET ?date=YYYY-MM-DD&count=3 -> deterministic daily set from the APPROVED
// image pool (share studio). Same set for everyone that day; rotates daily.
// Metadata only — image files are static/approved https URLs.
api_bootstrap();
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_daily_images_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_daily_images_enabled', 'daily-images');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $date = (string)($_GET['date'] ?? date('Y-m-d'));
    $countWanted = max(1, min(10, (int)($_GET['count'] ?? 3)));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        json_response(['error' => 'Invalid date.'], 422);
    }
    $stmt = db()->prepare(
        "SELECT id, title_ar, title_en, title_fr, image_url,
                caption_ar, caption_en, caption_fr, source, sort_order
         FROM daily_images WHERE status = 'approved'
         ORDER BY sort_order ASC, id ASC LIMIT 500"
    );
    $stmt->execute();
    $pool = $stmt->fetchAll();
    if ($pool === []) {
        json_response(['date' => $date, 'images' => []]);
    }
    $start = deterministic_offset('daily-images|' . $date, count($pool));
    $images = [];
    $take = min($countWanted, count($pool));
    for ($i = 0; $i < $take; $i++) {
        $images[] = $pool[($start + $i) % count($pool)];
    }
    json_response(['date' => $date, 'images' => $images]);
} catch (Throwable $ex) {
    error_log('daily-images api failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
