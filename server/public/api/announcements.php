<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/security.php';

// Public: current in-app announcement (owner control centre) + feature flags.
// Never breaks the app: safe defaults on any failure.
api_bootstrap(); // CSP/HSTS/nosniff + same-origin CORS, like every API
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_announcements_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_announcements_enabled', 'announcements');
try {
    $announcement = null;
    if (setting_bool('announcements_enabled', true)) {
        $stmt = db()->prepare(
            "SELECT id, title_ar, body_ar, body_en, body_fr, link_url FROM announcements
             WHERE is_active = 1
               AND (starts_at IS NULL OR starts_at <= NOW())
               AND (ends_at IS NULL OR ends_at >= NOW())
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute();
        $announcement = $stmt->fetch() ?: null;
    }
    echo json_encode([
        'announcement' => $announcement,
        'flags' => [
            'studio' => setting_bool('flag_studio', true),
            'learn' => setting_bool('flag_learn', true),
            'mosques' => setting_bool('flag_mosques', true),
            'registrations' => setting_bool('flag_registrations', true),
            'community' => setting_bool('community_enabled', false),
            'donations' => false, // v17: no collection, code-level gate
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $ex) {
    error_log('announcements api failed: ' . $ex->getMessage());
    echo json_encode(['announcement' => null, 'flags' => [
        'studio' => true, 'learn' => true, 'mosques' => true,
        'registrations' => true, 'community' => false, 'donations' => false,
    ]]);
}
