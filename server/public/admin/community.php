<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

// Community moderation — scholar-gated, pre-moderated, kill switch first.
// Nothing is public until a scholar_reviewer/owner approves it here.
// See docs/COMMUNITY-DESIGN.md before enabling.
$user = require_role(['owner', 'scholar_reviewer']);
$pdo = db();
$enabled = setting_bool('community_enabled', false);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'toggle') {
        if ($user['role'] !== 'owner') {
            flash('Only the owner can switch community on/off.', 'err');
            header('Location: community.php');
            exit;
        }
        $newValue = $enabled ? '0' : '1';
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        );
        $stmt->execute(['community_enabled', $newValue, (int)$user['id']]);
        audit_log((int)$user['id'], 'community_' . ($newValue === '1' ? 'enabled' : 'disabled'), 'settings', null);
        flash($newValue === '1'
            ? 'Community is ON. Posts still need scholar approval before appearing.'
            : 'Community is OFF. The public API now returns 403 for everyone.');
        header('Location: community.php');
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    $note = trim((string)($_POST['review_note'] ?? ''));
    if ($id > 0 && in_array($action, ['approve', 'reject'], true)) {
        $status = $action === 'approve' ? 'approved' : 'rejected';
        $stmt = $pdo->prepare(
            'UPDATE community_posts SET status = ?, scholar_reviewed_by = ?, '
            . 'reviewed_at = NOW(), review_note = ?, is_flagged = 0 WHERE id = ?'
        );
        $stmt->execute([$status, (int)$user['id'], $note !== '' ? $note : null, $id]);
        if ($action === 'reject') {
            $rep = $pdo->prepare("UPDATE community_reports SET status = 'reviewed' WHERE post_id = ? AND status = 'open'");
            $rep->execute([$id]);
        }
        audit_log((int)$user['id'], 'community_post_' . $status, 'community_post', $id, $note !== '' ? $note : null);
        flash('Post #' . $id . ' ' . $status . '.');
    }
    if ($id > 0 && $action === 'dismiss_reports') {
        $rep = $pdo->prepare("UPDATE community_reports SET status = 'dismissed' WHERE post_id = ? AND status = 'open'");
        $rep->execute([$id]);
        $flag = $pdo->prepare('UPDATE community_posts SET is_flagged = 0 WHERE id = ?');
        $flag->execute([$id]);
        audit_log((int)$user['id'], 'community_reports_dismissed', 'community_post', $id);
        flash('Reports for post #' . $id . ' dismissed.');
    }
    header('Location: community.php');
    exit;
}

$filter = (string)($_GET['status'] ?? 'pending');
if (!in_array($filter, ['pending', 'approved', 'rejected'], true)) {
    $filter = 'pending';
}
try {
    $stmt = $pdo->prepare(
        'SELECT p.*, u.email AS author_email, u.display_name AS author_name,
                (SELECT COUNT(*) FROM community_reports r
                 WHERE r.post_id = p.id AND r.status = \'open\') AS open_reports
         FROM community_posts p JOIN app_users u ON u.id = p.author_app_user_id
         WHERE p.status = ? ORDER BY p.is_flagged DESC, p.created_at ASC LIMIT 200'
    );
    $stmt->execute([$filter]);
    $rows = $stmt->fetchAll();
} catch (Throwable $ex) {
    $rows = [];
    flash('Community tables missing — run backend/sql/migration-v2.sql.', 'err');
}

admin_header('Community — Scholar Moderation', $user);
echo '<div class="card"><p>Community is currently <strong>'
    . ($enabled ? 'ON' : 'OFF (default)') . '</strong>. '
    . 'While OFF, /api/community.php returns 403 for everyone. '
    . 'Even while ON, every post waits here for scholar approval — there is '
    . 'no auto-publish, no likes race, no influencer feed.</p>';
if ($user['role'] === 'owner') {
    echo '<form method="post" data-confirm="تأكيد تغيير حالة المجتمع؟">' . csrf_field()
        . '<button type="submit" name="action" value="toggle">'
        . ($enabled ? 'Turn community OFF (kill switch)' : 'Turn community ON')
        . '</button></form>';
}
echo '</div><p>Filter: ';
foreach (['pending', 'approved', 'rejected'] as $f) {
    echo '<a href="community.php?status=' . e($f) . '">' . e($f) . '</a> ';
}
echo '</p>';

if ($rows === []) {
    echo '<div class="card">Nothing here.</div>';
}
foreach ($rows as $row) {
    echo '<div class="card">';
    echo '<p><strong>#' . e((string)$row['id']) . '</strong> · '
        . e($row['author_name'] !== '' ? $row['author_name'] : 'Member')
        . ' (' . e($row['author_email']) . ') · ' . e($row['created_at'])
        . ((int)$row['open_reports'] > 0
            ? ' · <strong>' . e((string)$row['open_reports']) . ' open report(s)</strong>' : '')
        . '</p>';
    echo '<p class="ar">' . nl2br(e($row['body'])) . '</p>';
    if (!empty($row['media_url'])) {
        echo '<p>Media: ' . e($row['media_url']) . '</p>'; // text only, never auto-linked
    }
    echo '<form method="post">' . csrf_field()
        . '<input type="hidden" name="id" value="' . e((string)$row['id']) . '">'
        . '<label>Review note (internal)<input name="review_note" maxlength="500"></label>'
        . '<p><button type="submit" name="action" value="approve">Approve</button> '
        . '<button type="submit" name="action" value="reject">Reject</button> '
        . '<button type="submit" name="action" value="dismiss_reports">Dismiss reports</button></p>'
        . '</form></div>';
}
admin_footer();
