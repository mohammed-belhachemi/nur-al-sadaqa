<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

$user = require_role();
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'schedule') {
        $contentId = (int)($_POST['content_item_id'] ?? 0);
        $date = (string)($_POST['scheduled_date'] ?? '');
        $channel = (string)($_POST['channel'] ?? 'web');
        $check = $pdo->prepare(
            'SELECT status, type, source, grading, edition FROM content_items WHERE id = ?'
        );
        $check->execute([$contentId]);
        $item = $check->fetch();
        if (!$item || $item['status'] !== 'published'
            || trim((string)$item['source']) === ''
            || ($item['edition'] ?? null) === 'warsh'
            || ($item['type'] === 'hadith' && trim((string)($item['grading'] ?? '')) === '')) {
            flash('Only PUBLISHED, sourced, non-Warsh content can be scheduled '
                . '(hadith also needs grading). Publish it in Content & Review first.', 'err');
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || !in_array($channel, ['telegram', 'instagram', 'web'], true)) {
            flash('Invalid date or channel.', 'err');
        } else {
            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO daily_pool (content_item_id, scheduled_date, channel, approved_by)
                     VALUES (?, ?, ?, ?)'
                );
                $stmt->execute([$contentId, $date, $channel, (int)$user['id']]);
                audit_log((int)$user['id'], 'daily_pool_scheduled', 'daily_pool', (int)$pdo->lastInsertId(),
                    "content $contentId on $date via $channel");
                flash('Scheduled.');
            } catch (PDOException $ex) {
                flash('That item is already scheduled for that date and channel.', 'err');
            }
        }
    } elseif ($action === 'status') {
        $id = (int)($_POST['id'] ?? 0);
        $status = (string)($_POST['status'] ?? '');
        if (!in_array($user['role'], ['owner', 'scholar_reviewer'], true)) {
            flash('Only owner/scholar can change pool status.', 'err');
        } elseif (in_array($status, ['scheduled', 'sent', 'failed', 'cancelled'], true)) {
            $stmt = $pdo->prepare(
                'UPDATE daily_pool SET status = ?, sent_at = IF(? = \'sent\', NOW(), sent_at) WHERE id = ?'
            );
            $stmt->execute([$status, $status, $id]);
            audit_log((int)$user['id'], 'daily_pool_' . $status, 'daily_pool', $id);
            flash('Pool entry updated.');
        }
    } elseif ($action === 'delete' && $user['role'] === 'owner') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM daily_pool WHERE id = ?');
        $stmt->execute([$id]);
        audit_log((int)$user['id'], 'daily_pool_deleted', 'daily_pool', $id);
        flash('Pool entry deleted.');
    }
    header('Location: daily-pool.php');
    exit;
}

$approvedStmt = $pdo->prepare(
    "SELECT id, type, title, arabic FROM content_items
     WHERE status = 'published' AND TRIM(source) <> ''
       AND (edition IS NULL OR edition <> 'warsh')
       AND (type <> 'hadith' OR TRIM(COALESCE(grading,'')) <> '')
     ORDER BY updated_at DESC LIMIT 200"
);
$approvedStmt->execute();
$approved = $approvedStmt->fetchAll();

$poolStmt = $pdo->prepare(
    'SELECT dp.*, c.type, c.title, c.arabic, u.username AS approver
     FROM daily_pool dp
     JOIN content_items c ON c.id = dp.content_item_id
     LEFT JOIN users u ON u.id = dp.approved_by
     WHERE dp.scheduled_date >= CURDATE() - INTERVAL 7 DAY
     ORDER BY dp.scheduled_date ASC, dp.channel ASC LIMIT 300'
);
$poolStmt->execute();
$pool = $poolStmt->fetchAll();

admin_header('Daily Pool Scheduler', $user);
?>
<div class="card"><h2>Schedule published content</h2>
<?php if ($approved === []): ?>
<p>No approved content yet. Approve items in Content &amp; Review first.</p>
<?php else: ?>
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="schedule">
<label>Content</label>
<select name="content_item_id" required>
<?php foreach ($approved as $item): ?>
<option value="<?= e((string)$item['id']) ?>">
#<?= e((string)$item['id']) ?> [<?= e($item['type']) ?>]
<?= e($item['title'] ?: mb_strimwidth((string)$item['arabic'], 0, 60, '…')) ?>
</option>
<?php endforeach; ?>
</select>
<div class="row">
<div><label>Date</label><input type="date" name="scheduled_date" required value="<?= e(date('Y-m-d')) ?>"></div>
<div><label>Channel</label><select name="channel">
<option value="web">web</option><option value="telegram">telegram</option>
<option value="instagram">instagram</option></select></div>
</div>
<p><button type="submit">Schedule</button></p>
</form>
<?php endif; ?></div>

<table><tr><th>Date</th><th>Channel</th><th>Content</th><th>Status</th><th>Approved by</th><th>Actions</th></tr>
<?php foreach ($pool as $row): ?>
<tr><td><?= e($row['scheduled_date']) ?></td><td><?= e($row['channel']) ?></td>
<td>[<?= e($row['type']) ?>] <span class="ar" lang="ar"><?= e(mb_strimwidth((string)$row['arabic'], 0, 120, '…')) ?></span></td>
<td><strong><?= e($row['status']) ?></strong></td><td><?= e($row['approver'] ?? '—') ?></td>
<td>
<?php foreach (['sent', 'failed', 'cancelled', 'scheduled'] as $s): ?>
<?php if ($s !== $row['status']): ?>
<form method="post" style="display:inline"><?= csrf_field() ?>
<input type="hidden" name="action" value="status">
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<input type="hidden" name="status" value="<?= e($s) ?>">
<button type="submit"><?= e($s) ?></button></form>
<?php endif; endforeach; ?>
<?php if ($user['role'] === 'owner'): ?>
<form method="post" style="display:inline" data-confirm="حذف هذا الموعد من الجدولة؟"><?= csrf_field() ?>
<input type="hidden" name="action" value="delete">
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<button type="submit">Delete</button></form>
<?php endif; ?>
</td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
