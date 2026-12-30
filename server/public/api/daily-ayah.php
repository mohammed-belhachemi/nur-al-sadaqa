<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';
api_bootstrap(); // same-origin CORS only, never '*'

// GET ?date=YYYY-MM-DD (default: today, Africa/Algiers) &channel=web|telegram|instagram
// Only approved/published content is ever returned.
try {
    $date = isset($_GET['date']) && is_string($_GET['date']) ? $_GET['date'] : date('Y-m-d');
    $channel = isset($_GET['channel']) && is_string($_GET['channel']) ? $_GET['channel'] : 'web';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)
        || !checkdate((int)substr((string)$date, 5, 2), (int)substr((string)$date, 8, 2), (int)substr((string)$date, 0, 4))
        || !in_array($channel, ['web', 'telegram', 'instagram'], true)) {
        json_response(['error' => 'Invalid date or channel.'], 422);
    }

    // Gate (v17): ONLY a scheduled pool row whose ayah is PUBLISHED,
    // sourced, and not Warsh edition is ever served. No fallback pick.
    $stmt = db()->prepare(
        "SELECT c.id, c.type, c.title, c.arabic, c.translation, c.transliteration,
                c.language, c.source, c.grading, c.edition, c.status, dp.scheduled_date
         FROM daily_pool dp
         JOIN content_items c ON c.id = dp.content_item_id
         WHERE dp.scheduled_date = ? AND dp.channel = ?
           AND dp.status = 'scheduled'
           AND c.type = 'ayah' AND c.status = 'published'
           AND TRIM(c.source) <> ''
           AND (c.edition IS NULL OR c.edition <> 'warsh')
         ORDER BY dp.id ASC LIMIT 1"
    );
    $stmt->execute([$date, $channel]);
    $item = $stmt->fetch();

    if (!$item) {
        json_response([
            'error' => 'No scheduled published ayah for this date.',
            'error_ar' => 'لا توجد آية مجدولة ومنشورة لهذا التاريخ.',
            'date' => $date, 'channel' => $channel, 'ayah' => null,
        ], 404);
    }

    $hijri = null;
    $hStmt = db()->prepare('SELECT hijri_date, hijri_label, announcement_source FROM hijri_overrides WHERE gregorian_date = ?');
    $hStmt->execute([$date]);
    $hijri = $hStmt->fetch() ?: null;

    json_response(['date' => $date, 'channel' => $channel, 'ayah' => $item, 'hijri_override' => $hijri]);
} catch (Throwable $ex) {
    error_log('daily-ayah failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
