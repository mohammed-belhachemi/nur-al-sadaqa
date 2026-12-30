<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

$user = require_role(['owner']);

$stmt = db()->prepare(
    'SELECT a.*, u.username FROM audit_log a
     LEFT JOIN users u ON u.id = a.user_id
     ORDER BY a.created_at DESC, a.id DESC LIMIT 300'
);
$stmt->execute();
$rows = $stmt->fetchAll();

admin_header('Audit Log', $user);
?>
<table><tr><th>When</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><?= e($row['created_at']) ?></td>
<td><?= e($row['username'] ?? '—') ?></td>
<td><?= e($row['action']) ?></td>
<td><?= e(trim(($row['entity_type'] ?? '') . ' #' . ($row['entity_id'] ?? ''))) ?></td>
<td><?= e($row['details'] ?? '') ?></td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
