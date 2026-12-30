<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';

// GET ?type=lesson|hikma|hadith|habit|dua &path=&lang=ar|fr|en
//     &daily=1&date=YYYY-MM-DD  -> one deterministic item for the day
//     &limit=&offset=           -> approved list in path order
// Only scholar-approved items are ever returned, always with source
// (and grading/narrator for hadith — enforced at approval time).
api_bootstrap();
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_learn_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_learn_enabled', 'learn');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $type = (string)($_GET['type'] ?? '');
    $path = trim((string)($_GET['path'] ?? ''));
    if ($type !== '' && !in_array($type, ['lesson', 'hikma', 'hadith', 'habit', 'dua'], true)) {
        json_response(['error' => 'Invalid type.'], 422);
    }
    if (mb_strlen($path) > 80) {
        json_response(['error' => 'Invalid path.'], 422);
    }
    // Approved only, AND the approval gates re-checked in SQL so a legacy
    // or hand-edited row can never leak: source always; hadith also
    // grading + narrator.
    $where = ["status = 'approved'", "TRIM(source) <> ''",
              "(type <> 'hadith' OR (TRIM(COALESCE(grading,'')) <> ''"
              . " AND TRIM(COALESCE(narrator,'')) <> ''))"];
    $params = [];
    if ($type !== '') {
        $where[] = 'type = ?';
        $params[] = $type;
    }
    if ($path !== '') {
        $where[] = 'path = ?';
        $params[] = $path;
    }
    $whereSql = implode(' AND ', $where);
    $columns = 'id, type, title_ar, title_en, title_fr, body_ar, body_en, body_fr,
                source, grading, narrator, path, sort_order';

    if (($_GET['daily'] ?? '') === '1') {
        $date = (string)($_GET['date'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            json_response(['error' => 'Invalid date.'], 422);
        }
        $countStmt = db()->prepare('SELECT COUNT(*) FROM learning_items WHERE ' . $whereSql);
        $countStmt->execute($params);
        $count = (int)$countStmt->fetchColumn();
        if ($count === 0) {
            json_response(['date' => $date, 'item' => null]);
        }
        $offset = deterministic_offset('learn|' . $date . '|' . $type . '|' . $path, $count);
        $stmt = db()->prepare(
            'SELECT ' . $columns . ' FROM learning_items WHERE ' . $whereSql
            . ' ORDER BY sort_order ASC, id ASC LIMIT 1 OFFSET ?'
        );
        $i = 1;
        foreach ($params as $param) {
            $stmt->bindValue($i++, $param);
        }
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();
        json_response(['date' => $date, 'item' => $stmt->fetch() ?: null]);
    }

    $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $stmt = db()->prepare(
        'SELECT ' . $columns . ' FROM learning_items WHERE ' . $whereSql
        . ' ORDER BY path ASC, sort_order ASC, id ASC LIMIT ? OFFSET ?'
    );
    $i = 1;
    foreach ($params as $param) {
        $stmt->bindValue($i++, $param);
    }
    $stmt->bindValue($i++, $limit, PDO::PARAM_INT);
    $stmt->bindValue($i, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $items = $stmt->fetchAll();
    json_response(['items' => $items, 'count' => count($items)]);
} catch (Throwable $ex) {
    error_log('learn api failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
