<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

$user = require_role(); // all roles; transitions below are role-gated
$pdo = db();
$types = ['ayah', 'dua', 'hadith', 'adhkar', 'post'];
// Warsh edition is EXCLUDED in v17 (unlicensed/unreviewed): it cannot
// be created, approved, published or served. Existing warsh rows stay
// visible for the owner but every transition towards public is blocked.
$editions = ['', 'hafs'];

// Allowed transitions: from => [ to => roles allowed ]
$transitions = [
    'draft'     => ['in_review' => ['owner', 'scholar_reviewer', 'editor']],
    'in_review' => [
        'approved' => ['owner', 'scholar_reviewer'],
        'rejected' => ['owner', 'scholar_reviewer'],
        'draft'    => ['owner', 'scholar_reviewer', 'editor'],
    ],
    'approved'  => [
        'published' => ['owner', 'editor'],
        'draft'     => ['owner', 'scholar_reviewer'],
    ],
    'published' => ['draft' => ['owner']],
    'rejected'  => ['draft' => ['owner', 'scholar_reviewer', 'editor']],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $type = (string)($_POST['type'] ?? '');
        $arabic = trim((string)($_POST['arabic'] ?? ''));
        $source = trim((string)($_POST['source'] ?? ''));
        $edition = (string)($_POST['edition'] ?? '');
        if (!in_array($type, $types, true) || $arabic === '' || $source === ''
            || mb_strlen($source) > 500 || mb_strlen($arabic) > 20000
            || mb_strlen(trim((string)($_POST['title'] ?? ''))) > 255
            || mb_strlen(trim((string)($_POST['grading'] ?? ''))) > 255
            || !preg_match('/^[a-z]{2,10}$/', trim((string)($_POST['language'] ?? 'ar')))
            || !in_array($edition, $editions, true)) {
            flash('Type, Arabic text and a verified source are required.', 'err');
            header('Location: content.php');
            exit;
        }
        $fields = [
            $type,
            trim((string)($_POST['title'] ?? '')) ?: null,
            $arabic,
            trim((string)($_POST['translation'] ?? '')) ?: null,
            trim((string)($_POST['transliteration'] ?? '')) ?: null,
            trim((string)($_POST['language'] ?? 'ar')) ?: 'ar',
            $source,
            trim((string)($_POST['grading'] ?? '')) ?: null,
            $edition !== '' ? $edition : null,
        ];
        if ($id > 0) {
            $check = $pdo->prepare('SELECT status FROM content_items WHERE id = ?');
            $check->execute([$id]);
            $existing = $check->fetch();
            if (!$existing) {
                flash('Content item not found.', 'err');
            } elseif (!in_array($existing['status'], ['draft', 'rejected'], true) && $user['role'] !== 'owner') {
                flash('Only draft/rejected items can be edited (owner may edit any).', 'err');
            } else {
                // Editing approved/published content ALWAYS sends it back
                // to draft: edited text must be re-reviewed before it can
                // be public again (no silent live edits, owner included).
                $reset = !in_array($existing['status'], ['draft', 'rejected'], true);
                $stmt = $pdo->prepare(
                    'UPDATE content_items SET type=?, title=?, arabic=?, translation=?,
                     transliteration=?, language=?, source=?, grading=?, edition=?'
                    . ($reset ? ", status='draft', reviewer_id=NULL, reviewed_at=NULL" : '')
                    . ' WHERE id=?'
                );
                $stmt->execute(array_merge($fields, [$id]));
                audit_log((int)$user['id'], 'content_updated', 'content_item', $id,
                    $reset ? 'was ' . $existing['status'] . ', reset to draft for re-review' : null);
                flash($reset ? 'Saved as draft — edits need scholar re-review before publishing.'
                             : 'Content updated.');
            }
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO content_items
                 (type, title, arabic, translation, transliteration, language, source, grading, edition, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'draft\', ?)'
            );
            $stmt->execute(array_merge($fields, [(int)$user["id"]]));
            $newId = (int)$pdo->lastInsertId();
            audit_log((int)$user['id'], 'content_created', 'content_item', $newId, 'type: ' . $type);
            flash('Draft created. Submit it for scholar review when ready.');
        }
    } elseif ($action === 'transition') {
        $id = (int)($_POST['id'] ?? 0);
        $to = (string)($_POST['to'] ?? '');
        $note = trim((string)($_POST['review_note'] ?? '')) ?: null;
        $stmt = $pdo->prepare('SELECT * FROM content_items WHERE id = ?');
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        if (!$item) {
            flash('Content item not found.', 'err');
        } elseif (!isset($transitions[$item['status']][$to])
            || !in_array($user['role'], $transitions[$item['status']][$to], true)) {
            flash('That transition is not allowed for your role.', 'err');
        } elseif (in_array($to, ['approved', 'published'], true)
            && ($item['edition'] ?? null) === 'warsh') {
            flash('Warsh edition is excluded in v17 and cannot be approved or published.', 'err');
        } elseif (in_array($to, ['approved', 'published'], true)
            && trim((string)$item['source']) === '') {
            flash('Cannot approve/publish without a verified source.', 'err');
        } elseif (in_array($to, ['approved', 'published'], true)
            && $item['type'] === 'hadith' && trim((string)($item['grading'] ?? '')) === '') {
            flash('Cannot approve/publish a hadith without its grading (e.g. sahih/hasan).', 'err');
        } else {
            if (in_array($to, ['approved', 'rejected'], true)) {
                $upd = $pdo->prepare(
                    'UPDATE content_items SET status=?, reviewer_id=?, reviewed_at=NOW(), review_note=? WHERE id=?'
                );
                $upd->execute([$to, (int)$user['id'], $note, $id]);
            } else {
                $upd = $pdo->prepare('UPDATE content_items SET status=? WHERE id=?');
                $upd->execute([$to, $id]);
            }
            audit_log((int)$user['id'], 'content_' . $to, 'content_item', $id,
                $item['status'] . ' → ' . $to . ($note ? ' | ' . $note : ''));
            flash('Content moved to ' . $to . '.');
        }
    }
    header('Location: content.php');
    exit;
}

$filter = (string)($_GET['status'] ?? '');
$editId = (int)($_GET['edit'] ?? 0);
$edit = null;
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM content_items WHERE id = ?');
    $stmt->execute([$editId]);
    $edit = $stmt->fetch() ?: null;
}

if (in_array($filter, ['draft', 'in_review', 'approved', 'rejected', 'published'], true)) {
    $stmt = $pdo->prepare(
        'SELECT c.*, u.username AS creator, r.username AS reviewer
         FROM content_items c
         LEFT JOIN users u ON u.id = c.created_by
         LEFT JOIN users r ON r.id = c.reviewer_id
         WHERE c.status = ? ORDER BY c.updated_at DESC LIMIT 200'
    );
    $stmt->execute([$filter]);
} else {
    $stmt = $pdo->prepare(
        'SELECT c.*, u.username AS creator, r.username AS reviewer
         FROM content_items c
         LEFT JOIN users u ON u.id = c.created_by
         LEFT JOIN users r ON r.id = c.reviewer_id
         ORDER BY FIELD(c.status, \'in_review\', \'draft\', \'approved\', \'published\', \'rejected\'),
                  c.updated_at DESC LIMIT 200'
    );
    $stmt->execute();
}
$items = $stmt->fetchAll();

admin_header('Content & Scholar Review', $user);
?>
<div class="card">
<h2><?= $edit ? 'Edit content #' . e((string)$edit['id']) : 'New content (draft)' ?></h2>
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?= e((string)($edit['id'] ?? 0)) ?>">
<div class="row">
<div><label>Type</label><select name="type">
<?php foreach ($types as $t): ?>
<option value="<?= e($t) ?>" <?= ($edit['type'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option>
<?php endforeach; ?></select></div>
<div><label>Title</label><input name="title" value="<?= e($edit['title'] ?? '') ?>"></div>
<div><label>Edition (Qur'an)</label><select name="edition">
<option value="">—</option>
<?php foreach (['hafs'] as $ed): ?>
<option value="<?= e($ed) ?>" <?= ($edit['edition'] ?? '') === $ed ? 'selected' : '' ?>><?= e($ed) ?></option>
<?php endforeach; ?></select></div>
<div><label>Language</label><input name="language" value="<?= e($edit['language'] ?? 'ar') ?>"></div>
</div>
<label>Arabic text *</label>
<textarea name="arabic" rows="4" dir="rtl" required><?= e($edit['arabic'] ?? '') ?></textarea>
<label>Translation</label>
<textarea name="translation" rows="3"><?= e($edit['translation'] ?? '') ?></textarea>
<label>Transliteration</label>
<textarea name="transliteration" rows="2"><?= e($edit['transliteration'] ?? '') ?></textarea>
<div class="row">
<div><label>Verified source * (e.g. Sahih al-Bukhari 1; Qur'an 2:255)</label>
<input name="source" required value="<?= e($edit['source'] ?? '') ?>"></div>
<div><label>Grading (hadith: sahih / hasan / …)</label>
<input name="grading" value="<?= e($edit['grading'] ?? '') ?>"></div>
</div>
<p><button type="submit">Save draft</button>
<?php if ($edit): ?><a href="content.php">Cancel edit</a><?php endif; ?></p>
</form>
</div>

<p>Filter:
<a href="content.php">all</a>
<?php foreach (['draft', 'in_review', 'approved', 'rejected', 'published'] as $s): ?>
· <a href="content.php?status=<?= e($s) ?>"><?= e($s) ?></a>
<?php endforeach; ?></p>

<table><tr><th>#</th><th>Type / Status</th><th>Content</th><th>Source</th><th>By / Reviewer</th><th>Actions</th></tr>
<?php foreach ($items as $item): ?>
<tr>
<td><?= e((string)$item['id']) ?></td>
<td><?= e($item['type']) ?><br><strong><?= e($item['status']) ?></strong>
<?php if ($item['edition']): ?><br><?= e($item['edition']) ?><?php endif; ?></td>
<td><div class="ar" lang="ar"><?= e(mb_strimwidth((string)$item['arabic'], 0, 220, '…')) ?></div>
<?php if ($item['translation']): ?><div><?= e(mb_strimwidth((string)$item['translation'], 0, 220, '…')) ?></div><?php endif; ?></td>
<td><?= e($item['source']) ?><?php if ($item['grading']): ?><br>Grading: <?= e($item['grading']) ?><?php endif; ?>
<?php if ($item['review_note']): ?><br>Note: <?= e($item['review_note']) ?><?php endif; ?></td>
<td><?= e($item['creator'] ?? '—') ?><br><?= e($item['reviewer'] ?? '—') ?></td>
<td><a href="content.php?edit=<?= e((string)$item['id']) ?>">Edit</a>
<?php foreach (($transitions[$item['status']] ?? []) as $to => $roles): ?>
<?php if (in_array($user['role'], $roles, true)): ?>
<form method="post" style="margin-top:6px">
<?= csrf_field() ?>
<input type="hidden" name="action" value="transition">
<input type="hidden" name="id" value="<?= e((string)$item['id']) ?>">
<input type="hidden" name="to" value="<?= e($to) ?>">
<?php if (in_array($to, ['approved', 'rejected'], true)): ?>
<input name="review_note" placeholder="Review note (optional)">
<?php endif; ?>
<button type="submit"><?= e(ucfirst(str_replace('_', ' ', $to))) ?></button>
</form>
<?php endif; endforeach; ?>
</td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
