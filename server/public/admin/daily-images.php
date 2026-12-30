<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

// Daily share-image pool review: draft -> in_review -> approved
// (scholar/owner). Approval REQUIRES a source passport note and an https
// (or same-origin path) image URL. Only 'approved' rows rotate into
// /api/daily-images.php. Editing an approved image sends it back to draft.
$user = require_role();
$pdo = db();

function valid_image_url(string $url): bool
{
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        return !preg_match('/[\s"\'<>]/', $url);
    }
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && str_starts_with($url, 'https://');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $imageUrl = trim((string)($_POST['image_url'] ?? ''));
        $fields = [
            trim((string)($_POST['title_ar'] ?? '')),
            trim((string)($_POST['title_en'] ?? '')),
            trim((string)($_POST['title_fr'] ?? '')),
            $imageUrl,
            trim((string)($_POST['caption_ar'] ?? '')) ?: null,
            trim((string)($_POST['caption_en'] ?? '')) ?: null,
            trim((string)($_POST['caption_fr'] ?? '')) ?: null,
            trim((string)($_POST['source'] ?? '')),
            (int)($_POST['sort_order'] ?? 0),
        ];
        if (!valid_image_url($imageUrl)) {
            flash('Image URL must be an https:// URL or a same-origin /path.', 'err');
        } elseif ($fields[0] === '' && $fields[1] === '' && $fields[2] === '') {
            flash('Give the image a title in at least one language.', 'err');
        } elseif ($id > 0) {
            $stmt = $pdo->prepare(
                "UPDATE daily_images SET title_ar = ?, title_en = ?, title_fr = ?,
                    image_url = ?, caption_ar = ?, caption_en = ?, caption_fr = ?,
                    source = ?, sort_order = ?, status = 'draft'
                 WHERE id = ?"
            );
            $fields[] = $id;
            $stmt->execute($fields);
            audit_log((int)$user['id'], 'daily_image_updated', 'daily_image', $id);
            flash('Saved as draft (edits need re-review).');
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO daily_images (title_ar, title_en, title_fr, image_url,
                    caption_ar, caption_en, caption_fr, source, sort_order, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $fields[] = (int)$user['id'];
            $stmt->execute($fields);
            audit_log((int)$user['id'], 'daily_image_created', 'daily_image',
                (int)$pdo->lastInsertId());
            flash('Draft created. Submit it for scholar review when ready.');
        }
        header('Location: daily-images.php');
        exit;
    }

    if ($action === 'transition') {
        $id = (int)($_POST['id'] ?? 0);
        $to = (string)($_POST['to'] ?? '');
        $stmt = $pdo->prepare('SELECT * FROM daily_images WHERE id = ?');
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        $allowedFrom = [
            'in_review' => ['draft', 'rejected'],
            'approved'  => ['in_review'],
            'rejected'  => ['in_review'],
            'draft'     => ['in_review', 'approved', 'rejected'],
        ];
        if (!$item || !isset($allowedFrom[$to])
            || !in_array($item['status'], $allowedFrom[$to], true)) {
            flash('Invalid transition.', 'err');
        } elseif (in_array($to, ['approved', 'rejected'], true)
            && !in_array($user['role'], ['owner', 'scholar_reviewer'], true)) {
            flash('Only a scholar reviewer or the owner can approve/reject.', 'err');
        } elseif ($to === 'approved' && trim((string)$item['source']) === '') {
            flash('Cannot approve: a source passport note is required.', 'err');
        } elseif ($to === 'approved' && !valid_image_url((string)$item['image_url'])) {
            flash('Cannot approve: image URL is not https / same-origin.', 'err');
        } else {
            $upd = $pdo->prepare(
                'UPDATE daily_images SET status = ?, reviewer_id = ?, reviewed_at = NOW()
                 WHERE id = ?'
            );
            $upd->execute([
                $to,
                in_array($to, ['approved', 'rejected'], true) ? (int)$user['id'] : $item['reviewer_id'],
                $id,
            ]);
            audit_log((int)$user['id'], 'daily_image_' . $to, 'daily_image', $id);
            flash('Image #' . $id . ' is now ' . $to . '.');
        }
        header('Location: daily-images.php');
        exit;
    }
}

$filter = (string)($_GET['status'] ?? 'in_review');
if (!in_array($filter, ['draft', 'in_review', 'approved', 'rejected', 'all'], true)) {
    $filter = 'in_review';
}
$edit = null;
$rows = [];
try {
    if ((int)($_GET['edit'] ?? 0) > 0) {
        $stmt = $pdo->prepare('SELECT * FROM daily_images WHERE id = ?');
        $stmt->execute([(int)$_GET['edit']]);
        $edit = $stmt->fetch() ?: null;
    }
    if ($filter === 'all') {
        $stmt = $pdo->prepare('SELECT * FROM daily_images ORDER BY sort_order, id LIMIT 200');
        $stmt->execute();
    } else {
        $stmt = $pdo->prepare(
            'SELECT * FROM daily_images WHERE status = ? ORDER BY sort_order, id LIMIT 200'
        );
        $stmt->execute([$filter]);
    }
    $rows = $stmt->fetchAll();
} catch (Throwable $ex) {
    flash('Daily images table missing — run backend/sql/migration-v2.sql.', 'err');
}

admin_header('Daily Images — Review', $user);
echo '<p>Filter: ';
foreach (['draft', 'in_review', 'approved', 'rejected', 'all'] as $f) {
    echo '<a href="daily-images.php?status=' . e($f) . '">' . e($f) . '</a> ';
}
echo '</p><p>Only <strong>approved</strong> images rotate into the daily set. '
    . 'External images are not previewed here (the admin CSP blocks them and '
    . 'previewing would leak the reviewer\'s IP to the image host) — open the '
    . 'URL deliberately to check it, and prefer hosting approved images on '
    . 'this domain.</p>';
?>
<div class="card">
<h2><?= $edit ? 'Edit image #' . e((string)$edit['id']) : 'New daily image (draft)' ?></h2>
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?= e((string)($edit['id'] ?? 0)) ?>">
<div class="row">
<div><label>Title (Arabic)</label><input name="title_ar" maxlength="255" value="<?= e($edit['title_ar'] ?? '') ?>"></div>
<div><label>Title (English)</label><input name="title_en" maxlength="255" value="<?= e($edit['title_en'] ?? '') ?>"></div>
<div><label>Title (French)</label><input name="title_fr" maxlength="255" value="<?= e($edit['title_fr'] ?? '') ?>"></div>
</div>
<label>Image URL (https://… or same-origin /path)</label>
<input name="image_url" maxlength="500" required placeholder="https://nuralsadaqa.com/images/…"
       value="<?= e($edit['image_url'] ?? '') ?>">
<div class="row">
<div><label>Caption (Arabic)</label><textarea name="caption_ar" rows="2" class="ar"><?= e($edit['caption_ar'] ?? '') ?></textarea></div>
<div><label>Caption (English)</label><textarea name="caption_en" rows="2"><?= e($edit['caption_en'] ?? '') ?></textarea></div>
<div><label>Caption (French)</label><textarea name="caption_fr" rows="2"><?= e($edit['caption_fr'] ?? '') ?></textarea></div>
</div>
<div class="row">
<div><label>Source passport (required to approve: text source, grading, licence)</label>
<input name="source" maxlength="500" value="<?= e($edit['source'] ?? '') ?>"></div>
<div><label>Sort order</label><input name="sort_order" type="number"
       value="<?= e((string)($edit['sort_order'] ?? 0)) ?>"></div>
</div>
<p><button type="submit">Save draft</button>
<?php if ($edit): ?><a href="daily-images.php">Cancel</a><?php endif; ?></p>
</form>
</div>
<?php
if ($rows === []) {
    echo '<div class="card">Nothing here.</div>';
}
foreach ($rows as $row) {
    echo '<div class="card"><p><strong>#' . e((string)$row['id']) . '</strong> · '
        . '<strong>' . e($row['status']) . '</strong> · sort ' . e((string)$row['sort_order'])
        . ' · <a href="daily-images.php?edit=' . e((string)$row['id']) . '">edit</a></p>';
    echo '<p class="ar">' . e($row['title_ar']) . '</p>';
    echo '<p>' . e($row['title_en']) . ' / ' . e($row['title_fr']) . '<br>';
    echo 'Image: ' . e($row['image_url']) . '<br>';
    echo 'Source: ' . e($row['source'] !== '' ? $row['source'] : '— MISSING') . '</p>';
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
