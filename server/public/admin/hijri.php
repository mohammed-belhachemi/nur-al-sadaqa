<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

$user = require_role(['owner', 'scholar_reviewer']);
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        $gregorian = (string)($_POST['gregorian_date'] ?? '');
        $hijri = trim((string)($_POST['hijri_date'] ?? ''));
        $label = trim((string)($_POST['hijri_label'] ?? '')) ?: null;
        $source = trim((string)($_POST['announcement_source'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $gregorian)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hijri) || $source === '') {
            flash('Use YYYY-MM-DD for both dates and name the announcement source.', 'err');
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO hijri_overrides (gregorian_date, hijri_date, hijri_label, announcement_source, created_by)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE hijri_date = VALUES(hijri_date),
                   hijri_label = VALUES(hijri_label),
                   announcement_source = VALUES(announcement_source),
                   created_by = VALUES(created_by)'
            );
            $stmt->execute([$gregorian, $hijri, $label, $source, (int)$user['id']]);
            audit_log((int)$user['id'], 'hijri_override_saved', 'hijri_override', null,
                "$gregorian = $hijri ($source)");
            flash('Hijri override saved.');
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM hijri_overrides WHERE id = ?');
        $stmt->execute([$id]);
        audit_log((int)$user['id'], 'hijri_override_deleted', 'hijri_override', $id);
        flash('Override deleted.');
    }
    header('Location: hijri.php');
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM hijri_overrides ORDER BY gregorian_date DESC LIMIT 200');
$stmt->execute();
$rows = $stmt->fetchAll();

admin_header('Hijri Date Overrides', $user);
?>
<div class="card"><h2>Add / update override</h2>
<p>Use only for official announcements (e.g. moon sighting). One override per Gregorian date.</p>
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save">
<div class="row">
<div><label>Gregorian date</label><input type="date" name="gregorian_date" required></div>
<div><label>Hijri date (YYYY-MM-DD)</label><input name="hijri_date" required placeholder="1448-09-01"
pattern="\d{4}-\d{2}-\d{2}"></div>
<div><label>Hijri label</label><input name="hijri_label" placeholder="1 Ramadan 1448"></div>
<div><label>Announcement source *</label><input name="announcement_source" required
placeholder="e.g. Ministry of Religious Affairs announcement"></div>
</div>
<p><button type="submit">Save override</button></p>
</form></div>

<table><tr><th>Gregorian</th><th>Hijri</th><th>Label</th><th>Source</th><th></th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><?= e($row['gregorian_date']) ?></td><td><?= e($row['hijri_date']) ?></td>
<td><?= e($row['hijri_label'] ?? '') ?></td><td><?= e($row['announcement_source']) ?></td>
<td><form method="post" data-confirm="حذف تصحيح الهجري هذا؟"><?= csrf_field() ?>
<input type="hidden" name="action" value="delete">
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<button type="submit">Delete</button></form></td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
