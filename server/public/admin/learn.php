<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

// Learning items review: draft -> in_review -> approved (scholar/owner).
// Approval REQUIRES a source; hadith also requires grading + narrator.
// Only 'approved' items reach /api/learn.php.
$user = require_role();
$pdo = db();
$types = ['lesson', 'hikma', 'hadith', 'habit', 'dua'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $type = (string)($_POST['type'] ?? 'lesson');
        if (!in_array($type, $types, true)) {
            flash('Invalid type.', 'err');
            header('Location: learn.php');
            exit;
        }
        $fields = [
            $type,
            trim((string)($_POST['title_ar'] ?? '')),
            trim((string)($_POST['title_en'] ?? '')),
            trim((string)($_POST['title_fr'] ?? '')),
            trim((string)($_POST['body_ar'] ?? '')) ?: null,
            trim((string)($_POST['body_en'] ?? '')) ?: null,
            trim((string)($_POST['body_fr'] ?? '')) ?: null,
            trim((string)($_POST['source'] ?? '')),
            trim((string)($_POST['grading'] ?? '')) ?: null,
            trim((string)($_POST['narrator'] ?? '')) ?: null,
            trim((string)($_POST['path'] ?? 'general')) ?: 'general',
            (int)($_POST['sort_order'] ?? 0),
        ];
        if ($fields[1] === '' && $fields[2] === '' && $fields[3] === '') {
            flash('Give the item a title in at least one language.', 'err');
            header('Location: learn.php');
            exit;
        }
        if ($id > 0) {
            $chk = $pdo->prepare('SELECT status FROM learning_items WHERE id = ?');
            $chk->execute([$id]);
            $existingStatus = $chk->fetchColumn();
            if ($existingStatus === false) {
                flash('Learning item not found.', 'err');
                header('Location: learn.php');
                exit;
            }
            if ($existingStatus === 'approved'
                && !in_array($user['role'], ['owner', 'scholar_reviewer'], true)) {
                flash('Only owner/scholar can edit an approved item (it returns to draft).', 'err');
                header('Location: learn.php');
                exit;
            }
            // Editing an approved item sends it back to draft for re-review.
            $stmt = $pdo->prepare(
                "UPDATE learning_items SET type = ?, title_ar = ?, title_en = ?, title_fr = ?,
                    body_ar = ?, body_en = ?, body_fr = ?, source = ?, grading = ?,
                    narrator = ?, path = ?, sort_order = ?, status = 'draft'
                 WHERE id = ?"
            );
            $fields[] = $id;
            $stmt->execute($fields);
            audit_log((int)$user['id'], 'learning_updated', 'learning_item', $id);
            flash('Saved as draft (edits need re-review).');
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO learning_items (type, title_ar, title_en, title_fr, body_ar,
                    body_en, body_fr, source, grading, narrator, path, sort_order, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $fields[] = (int)$user['id'];
            $stmt->execute($fields);
            audit_log((int)$user['id'], 'learning_created', 'learning_item', (int)$pdo->lastInsertId());
            flash('Draft created.');
        }
        header('Location: learn.php');
        exit;
    }

    if ($action === 'transition') {
        $id = (int)($_POST['id'] ?? 0);
        $to = (string)($_POST['to'] ?? '');
        $note = trim((string)($_POST['review_note'] ?? '')) ?: null;
        $stmt = $pdo->prepare('SELECT * FROM learning_items WHERE id = ?');
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        // Strict state machine: draft -> in_review -> approved/rejected.
        $allowedFrom = [
            'in_review' => ['draft', 'rejected'],
            'approved'  => ['in_review'],
            'rejected'  => ['in_review'],
            'draft'     => ['in_review', 'approved', 'rejected'],
        ];
        if (!$item || !isset($allowedFrom[$to])
            || !in_array($item['status'], $allowedFrom[$to], true)) {
            flash('Invalid transition from ' . ($item['status'] ?? '?') . ' to ' . $to . '.', 'err');
            header('Location: learn.php');
            exit;
        }
        if (in_array($to, ['approved', 'rejected'], true)
            && !in_array($user['role'], ['owner', 'scholar_reviewer'], true)) {
            flash('Only a scholar reviewer or the owner can approve/reject.', 'err');
            header('Location: learn.php');
            exit;
        }
        if ($to === 'approved') {
            if (trim((string)$item['source']) === '') {
                flash('Cannot approve: a verified source is required.', 'err');
                header('Location: learn.php');
                exit;
            }
            if ($item['type'] === 'hadith'
                && (trim((string)($item['grading'] ?? '')) === ''
                    || trim((string)($item['narrator'] ?? '')) === '')) {
                flash('Cannot approve hadith without grading and narrator.', 'err');
                header('Location: learn.php');
                exit;
            }
        }
        $upd = $pdo->prepare(
            'UPDATE learning_items SET status = ?, reviewer_id = ?, reviewed_at = NOW(), '
            . 'review_note = ? WHERE id = ?'
        );
        $upd->execute([
            $to,
            in_array($to, ['approved', 'rejected'], true) ? (int)$user['id'] : $item['reviewer_id'],
            $note,
            $id,
        ]);
        audit_log((int)$user['id'], 'learning_' . $to, 'learning_item', $id, $note);
        flash('Item #' . $id . ' is now ' . $to . '.');
        header('Location: learn.php');
        exit;
    }
}

$filter = (string)($_GET['status'] ?? 'in_review');
if (!in_array($filter, ['draft', 'in_review', 'approved', 'rejected', 'all'], true)) {
    $filter = 'in_review';
}
$editId = (int)($_GET['edit'] ?? 0);
$edit = null;
try {
    if ($editId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM learning_items WHERE id = ?');
        $stmt->execute([$editId]);
        $edit = $stmt->fetch() ?: null;
    }
    if ($filter === 'all') {
        $stmt = $pdo->prepare('SELECT * FROM learning_items ORDER BY path, sort_order, id LIMIT 200');
        $stmt->execute();
    } else {
        $stmt = $pdo->prepare(
            'SELECT * FROM learning_items WHERE status = ? ORDER BY path, sort_order, id LIMIT 200'
        );
        $stmt->execute([$filter]);
    }
    $rows = $stmt->fetchAll();
} catch (Throwable $ex) {
    $rows = [];
    flash('Learning table missing — run backend/sql/migration-v2.sql.', 'err');
}

admin_header('Learning Items — Review', $user);
echo '<p>Filter: ';
foreach (['draft', 'in_review', 'approved', 'rejected', 'all'] as $f) {
    echo '<a href="learn.php?status=' . e($f) . '">' . e($f) . '</a> ';
}
echo '</p>';
?>
<div class="card">
<h2><?= $edit ? 'Edit item #' . e((string)$edit['id']) : 'New learning item (draft)' ?></h2>
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?= e((string)($edit['id'] ?? 0)) ?>">
<div class="row">
<div><label>Type</label><select name="type">
<?php foreach ($types as $t): ?>
<option value="<?= e($t) ?>" <?= ($edit['type'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option>
<?php endforeach; ?>
</select></div>
<div><label>Path</label><input name="path" value="<?= e($edit['path'] ?? 'general') ?>"></div>
<div><label>Sort order</label><input name="sort_order" type="number" value="<?= e((string)($edit['sort_order'] ?? 0)) ?>"></div>
</div>
<div class="row">
<div><label>Title (Arabic)</label><input name="title_ar" value="<?= e($edit['title_ar'] ?? '') ?>"></div>
<div><label>Title (English)</label><input name="title_en" value="<?= e($edit['title_en'] ?? '') ?>"></div>
<div><label>Title (French)</label><input name="title_fr" value="<?= e($edit['title_fr'] ?? '') ?>"></div>
</div>
<label>Body (Arabic)</label><textarea name="body_ar" rows="3" class="ar"><?= e($edit['body_ar'] ?? '') ?></textarea>
<label>Body (English)</label><textarea name="body_en" rows="3"><?= e($edit['body_en'] ?? '') ?></textarea>
<label>Body (French)</label><textarea name="body_fr" rows="3"><?= e($edit['body_fr'] ?? '') ?></textarea>
<div class="row">
<div><label>Source (required to approve)</label><input name="source" value="<?= e($edit['source'] ?? '') ?>"></div>
<div><label>Grading (hadith)</label><input name="grading" value="<?= e($edit['grading'] ?? '') ?>"></div>
<div><label>Narrator (hadith)</label><input name="narrator" value="<?= e($edit['narrator'] ?? '') ?>"></div>
</div>
<p><button type="submit">Save draft</button></p>
</form>
</div>
<?php
if ($rows === []) {
    echo '<div class="card">Nothing here.</div>';
}
foreach ($rows as $row) {
    echo '<div class="card"><p><strong>#' . e((string)$row['id']) . '</strong> · '
        . e($row['type']) . ' · ' . e($row['path']) . ' · <strong>' . e($row['status']) . '</strong>'
        . ' · <a href="learn.php?edit=' . e((string)$row['id']) . '">edit</a></p>';
    echo '<p class="ar">' . e($row['title_ar']) . '</p>';
    echo '<p>' . e($row['title_en']) . ' / ' . e($row['title_fr']) . '</p>';
    if (!empty($row['body_ar'])) {
        echo '<p class="ar">' . nl2br(e($row['body_ar'])) . '</p>';
    }
    echo '<p>Source: ' . e($row['source'] !== '' ? $row['source'] : '— MISSING')
        . ' · Grading: ' . e($row['grading'] ?? '—')
        . ' · Narrator: ' . e($row['narrator'] ?? '—') . '</p>';
    echo '<form method="post" style="display:inline">' . csrf_field()
        . '<input type="hidden" name="action" value="transition">'
        . '<input type="hidden" name="id" value="' . e((string)$row['id']) . '">'
        . '<button type="submit" name="to" value="in_review">Submit for review</button> '
        . '<button type="submit" name="to" value="approved">Approve (scholar)</button> '
        . '<button type="submit" name="to" value="rejected">Reject</button> '
        . '<button type="submit" name="to" value="draft">Back to draft</button>'
        . '</form></div>';
}
admin_footer();
