<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/app_auth.php';

// Users — OWNER ONLY. Two separate populations:
//  1. App accounts (app_users): search, activate/deactivate, mark email
//     verified, send a password-reset link, anonymise-delete.
//  2. Admin team (users): role/active toggles for editor/scholar accounts.
//     New admins are created only via tools/create-admin.php (CLI), and the
//     owner row can never be changed here — no lockout, no privilege games.
// Password hashes are never selected or shown.
$user = require_role(['owner']);
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($id > 0 && in_array($action, ['app-activate', 'app-deactivate',
        'app-verify', 'app-unverify', 'app-reset-link', 'app-delete'], true)) {
        $stmt = $pdo->prepare(
            'SELECT id, email, lang, is_active, deleted_at FROM app_users WHERE id = ?'
        );
        $stmt->execute([$id]);
        $target = $stmt->fetch();
        if (!$target || $target['deleted_at'] !== null) {
            flash('App account not found (or already deleted).', 'err');
        } elseif ($action === 'app-delete') {
            if (($_POST['confirm_delete'] ?? '') !== 'DELETE') {
                flash('Type DELETE to confirm anonymising this account.', 'err');
            } else {
                anonymize_app_user($id, 'owner-admin #' . (int)$user['id']);
                flash('App account #' . $id . ' anonymised and deleted.');
            }
        } elseif ($action === 'app-reset-link') {
            try {
                $sent = issue_app_token($id, (string)$target['email'],
                    (string)$target['lang'], 'password_reset');
                audit_log((int)$user['id'], 'app_reset_link_sent', 'app_user', $id);
                flash($sent ? 'Password-reset link emailed to account #' . $id . '.'
                            : 'Mail could not be sent — check mail_from in config.php.', $sent ? 'ok' : 'err');
            } catch (Throwable $ex) {
                flash('Could not send reset link (migration-v3 run?).', 'err');
            }
        } else {
            $sql = [
                'app-activate'   => 'UPDATE app_users SET is_active = 1 WHERE id = ?',
                'app-deactivate' => 'UPDATE app_users SET is_active = 0 WHERE id = ?',
                'app-verify'     => 'UPDATE app_users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?',
                'app-unverify'   => 'UPDATE app_users SET email_verified_at = NULL WHERE id = ?',
            ][$action];
            $upd = $pdo->prepare($sql);
            $upd->execute([$id]);
            if ($action === 'app-deactivate') {
                invalidate_app_tokens($id);
            }
            audit_log((int)$user['id'], str_replace('-', '_', $action), 'app_user', $id);
            flash('App account #' . $id . ' updated (' . $action . ').');
        }
        header('Location: users.php');
        exit;
    }

    if ($id > 0 && in_array($action, ['admin-role', 'admin-active'], true)) {
        $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $target = $stmt->fetch();
        if (!$target || $target['role'] === 'owner' || $id === (int)$user['id']) {
            flash('The owner account cannot be changed here.', 'err');
        } elseif ($action === 'admin-role') {
            $role = (string)($_POST['role'] ?? '');
            if (!in_array($role, ['editor', 'scholar_reviewer'], true)) {
                flash('Role must be editor or scholar_reviewer.', 'err');
            } else {
                $upd = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
                $upd->execute([$role, $id]);
                audit_log((int)$user['id'], 'admin_role_changed', 'user', $id, 'role: ' . $role);
                flash('Admin ' . $target['username'] . ' is now ' . $role . '.');
            }
        } else {
            $active = (string)($_POST['is_active'] ?? '') === '1' ? 1 : 0;
            $upd = $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?');
            $upd->execute([$active, $id]);
            audit_log((int)$user['id'], $active ? 'admin_activated' : 'admin_deactivated',
                'user', $id);
            flash('Admin ' . $target['username'] . ($active ? ' activated.' : ' deactivated.'));
        }
        header('Location: users.php');
        exit;
    }

    flash('Unknown action.', 'err');
    header('Location: users.php');
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;
$appUsers = [];
$total = 0;
try {
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM app_users WHERE email LIKE ? OR display_name LIKE ?'
        );
        $count->execute([$like, $like]);
        $stmt = $pdo->prepare(
            'SELECT id, email, display_name, lang, mode, family_id, is_active,
                    email_verified_at, last_login_at, created_at, deleted_at
             FROM app_users WHERE email LIKE ? OR display_name LIKE ?
             ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?'
        );
        $stmt->bindValue(1, $like);
        $stmt->bindValue(2, $like);
    } else {
        $count = $pdo->prepare('SELECT COUNT(*) FROM app_users');
        $count->execute();
        $stmt = $pdo->prepare(
            'SELECT id, email, display_name, lang, mode, family_id, is_active,
                    email_verified_at, last_login_at, created_at, deleted_at
             FROM app_users ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?'
        );
    }
    $total = (int)$count->fetchColumn();
    $stmt->bindValue($q !== '' ? 3 : 1, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($q !== '' ? 4 : 2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $appUsers = $stmt->fetchAll();
} catch (Throwable $ex) {
    flash('App users unavailable — run backend/sql/migration-v2.sql and migration-v3.sql.', 'err');
}
$admins = [];
try {
    $stmt = $pdo->prepare(
        'SELECT id, username, email, role, is_active, last_login_at, created_at
         FROM users ORDER BY role, username'
    );
    $stmt->execute();
    $admins = $stmt->fetchAll();
} catch (Throwable $ex) {
    flash('Admin users unavailable.', 'err');
}

admin_header('Users', $user);
?>
<div class="card"><h2>App accounts (<?= e((string)$total) ?>)</h2>
<form method="get"><label>Search email or display name
<input name="q" value="<?= e($q) ?>" maxlength="120"></label>
<p><button type="submit">Search</button>
<?php if ($q !== ''): ?><a href="users.php">Clear</a><?php endif; ?></p></form>
<p>Accounts are optional for users; deactivating blocks sign-in only —
prayer, Qur'an and adhkar keep working signed out. Deletion anonymises:
email, name and password are destroyed and cannot be recovered.</p></div>
<table><tr><th>ID</th><th>Email / name</th><th>Lang · mode</th><th>Status</th>
<th>Joined · last login</th><th>Actions</th></tr>
<?php foreach ($appUsers as $row): ?>
<tr><td><?= e((string)$row['id']) ?></td>
<td><?= e($row['email']) ?><br><?= e($row['display_name']) ?></td>
<td><?= e($row['lang']) ?> · <?= e($row['mode']) ?><?= $row['family_id'] ? ' · family #' . e((string)$row['family_id']) : '' ?></td>
<td><?= $row['deleted_at'] ? 'deleted' : ((int)$row['is_active'] ? 'active' : 'deactivated') ?>
· <?= $row['email_verified_at'] ? 'email verified' : 'email unverified' ?></td>
<td><?= e(substr((string)$row['created_at'], 0, 10)) ?> · <?= e($row['last_login_at'] ? substr((string)$row['last_login_at'], 0, 10) : 'never') ?></td>
<td>
<?php if (!$row['deleted_at']): ?>
<form method="post" style="display:inline" data-confirm="تأكيد تغيير حالة هذا الحساب؟"><?= csrf_field() ?>
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<?php if ((int)$row['is_active']): ?>
<button type="submit" name="action" value="app-deactivate">Deactivate</button>
<?php else: ?>
<button type="submit" name="action" value="app-activate">Activate</button>
<?php endif; ?>
<?php if ($row['email_verified_at']): ?>
<button type="submit" name="action" value="app-unverify">Unverify email</button>
<?php else: ?>
<button type="submit" name="action" value="app-verify">Mark verified</button>
<?php endif; ?>
<button type="submit" name="action" value="app-reset-link">Email reset link</button>
</form>
<form method="post"><?= csrf_field() ?>
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<label>Type DELETE to anonymise-delete
<input name="confirm_delete" maxlength="6" autocomplete="off"></label>
<button type="submit" name="action" value="app-delete">Delete account</button>
</form>
<?php endif; ?>
</td></tr>
<?php endforeach; ?>
</table>
<p>
<?php if ($page > 1): ?><a href="users.php?q=<?= e(urlencode($q)) ?>&amp;page=<?= e((string)($page - 1)) ?>">← Previous</a> <?php endif; ?>
Page <?= e((string)$page) ?>
<?php if ($offset + $perPage < $total): ?> <a href="users.php?q=<?= e(urlencode($q)) ?>&amp;page=<?= e((string)($page + 1)) ?>">Next →</a><?php endif; ?>
</p>

<div class="card"><h2>Admin team</h2>
<p>New admins are created only from the command line
(<code>php tools/create-admin.php editor|scholar_reviewer</code>) — never
from the web. The owner account cannot be changed here.</p></div>
<table><tr><th>Username</th><th>Email</th><th>Role</th><th>Status</th><th>Actions</th></tr>
<?php foreach ($admins as $row): ?>
<tr><td><?= e($row['username']) ?></td><td><?= e($row['email']) ?></td>
<td><?= e($row['role']) ?></td>
<td><?= (int)$row['is_active'] ? 'active' : 'deactivated' ?></td>
<td>
<?php if ($row['role'] !== 'owner'): ?>
<form method="post" style="display:inline"><?= csrf_field() ?>
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<input type="hidden" name="action" value="admin-role">
<select name="role" aria-label="Role for <?= e($row['username']) ?>">
<option value="editor" <?= $row['role'] === 'editor' ? 'selected' : '' ?>>editor</option>
<option value="scholar_reviewer" <?= $row['role'] === 'scholar_reviewer' ? 'selected' : '' ?>>scholar_reviewer</option>
</select><button type="submit">Set role</button></form>
<form method="post" style="display:inline"><?= csrf_field() ?>
<input type="hidden" name="id" value="<?= e((string)$row['id']) ?>">
<input type="hidden" name="action" value="admin-active">
<input type="hidden" name="is_active" value="<?= (int)$row['is_active'] ? '0' : '1' ?>">
<button type="submit"><?= (int)$row['is_active'] ? 'Deactivate' : 'Activate' ?></button></form>
<?php else: ?>—<?php endif; ?>
</td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
