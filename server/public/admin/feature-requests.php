<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

$user = require_role(['owner', 'editor']);
$pdo = db();
$statuses = ['new', 'reviewing', 'planned', 'done', 'declined'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    if ($id > 0 && in_array($status, $statuses, true)) {
        $stmt = $pdo->prepare('UPDATE feature_requests SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
        audit_log((int)$user['id'], 'feature_request_' . $status, 'feature_request', $id);
        flash('Feature request updated.');
    }
    header('Location: feature-requests.php');
    exit;
}

$filter = (string)($_GET['status'] ?? '');
if (in_array($filter, $statuses, true)) {
    $stmt = $pdo->prepare('SELECT * FROM feature_requests WHERE status = ? ORDER BY created_at DESC LIMIT 200');
    $stmt->execute([$filter]);
} else {
    $stmt = $pdo->prepare(
        "SELECT * FROM feature_requests
         ORDER BY FIELD(status,'new','reviewing','planned','done','declined'), created_at DESC LIMIT 200"
    );
    $stmt->execute();
}
$rows = $stmt->fetchAll();

admin_header('Feature Requests', $user);
echo '<p>Filter: <a href="feature-requests.php">all</a>';
foreach ($statuses as $s) {
    echo ' · <a href="feature-requests.php?status=' . e($s) . '">' . e($s) . '</a>';
}
echo '</p>';
?>
<table><tr><th>When</th><th>From</th><th>Category</th><th>Message</th><th>Status</th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><?= e($row['created_at']) ?></td>
<td><?= e($row['name'] ?? '—') ?><br><?= e($row['email'] ?? '') ?></td>
<td><?= e($row['category']) ?></td>
<td><?= nl2br(e($row['message'])) ?></td>
<td><form method="post"><?= csrf_field() ?>
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<select name="status">
<?php foreach ($statuses as $s): ?>
<option value="<?= e($s) ?>" <?= $row['status'] === $s ? 'selected' : '' ?>><?= e($s) ?></option>
<?php endforeach; ?></select>
<button type="submit">Save</button></form></td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
