<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function audit_log(?int $userId, string $action, ?string $entityType = null, ?int $entityId = null, ?string $details = null): void
{
    try {
        $stmt = db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, ip_hash)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $action, $entityType, $entityId, $details, client_ip_hash()]);
        // Retention (v17.6): audit rows (with ip_hash) purged after
        // 365 days, opportunistically (no cron needed).
        if (random_int(1, 100) === 1) {
            db()->prepare(
                'DELETE FROM audit_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 365 DAY)'
            )->execute();
        }
    } catch (Throwable $ex) {
        error_log('audit_log failed: ' . $ex->getMessage());
    }
}
