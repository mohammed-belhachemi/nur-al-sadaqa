<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

// Financial transparency: owner only. FROZEN in v17 — Nur al-Sadaqa
// collects no donations (no entity/counsel yet), so entries cannot be
// added/edited/deleted here and the public ledger reads zero. The page
// stays as a read-only record + explicit zero statement.
$user = require_role(['owner']);
$pdo = db();
$methods = ['bank_transfer', 'baridimob', 'cash', 'online', 'other'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    flash('سجلّ التبرعات مجمّد في v17: نور الصدقة لا يجمع أي تبرعات حالياً، '
        . 'ولا يمكن إضافة أو تعديل قيود. (Donations are frozen — collection is off.)', 'err');
    header('Location: ledger.php');
    exit;
    // Unreachable legacy handlers kept below for a future lawful re-enable
    // (code change + legal review required, not a setting).
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $date = (string)($_POST['entry_date'] ?? '');
        $amount = filter_var($_POST['amount'] ?? '', FILTER_VALIDATE_FLOAT);
        $currency = strtoupper(trim((string)($_POST['currency'] ?? 'DZD')));
        $method = (string)($_POST['method_category'] ?? 'other');
        $purpose = trim((string)($_POST['purpose'] ?? ''));
        $note = trim((string)($_POST['public_note'] ?? '')) ?: null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $amount === false || $amount <= 0
            || !preg_match('/^[A-Z]{3}$/', $currency) || !in_array($method, $methods, true)) {
            flash('Check date, a positive amount, 3-letter currency and method.', 'err');
        } elseif ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE donations_ledger SET entry_date=?, amount=?, currency=?,
                 method_category=?, purpose=?, public_note=? WHERE id=?'
            );
            $stmt->execute([$date, $amount, $currency, $method, $purpose, $note, $id]);
            audit_log((int)$user['id'], 'ledger_updated', 'donations_ledger', $id, "$amount $currency");
            flash('Ledger entry updated.');
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO donations_ledger
                 (entry_date, amount, currency, method_category, purpose, public_note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$date, $amount, $currency, $method, $purpose, $note, (int)$user['id']]);
            audit_log((int)$user['id'], 'ledger_created', 'donations_ledger',
                (int)$pdo->lastInsertId(), "$amount $currency");
            flash('Ledger entry added — it is now public.');
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM donations_ledger WHERE id = ?');
        $stmt->execute([$id]);
        audit_log((int)$user['id'], 'ledger_deleted', 'donations_ledger', $id);
        flash('Ledger entry deleted.');
    }
    header('Location: ledger.php');
    exit;
}

$edit = null;
if ((int)($_GET['edit'] ?? 0) > 0) {
    $stmt = $pdo->prepare('SELECT * FROM donations_ledger WHERE id = ?');
    $stmt->execute([(int)$_GET['edit']]);
    $edit = $stmt->fetch() ?: null;
}
$stmt = $pdo->prepare('SELECT * FROM donations_ledger ORDER BY entry_date DESC, id DESC LIMIT 300');
$stmt->execute();
$entries = $stmt->fetchAll();
$totalsStmt = $pdo->prepare('SELECT currency, SUM(amount) AS total FROM donations_ledger GROUP BY currency');
$totalsStmt->execute();

admin_header('سجلّ التبرعات — مجمّد (0)', $user);
echo '<div class="card"><h2>التبرعات موقوفة — المجموع العام: 0</h2>'
    . '<p>نور الصدقة مجاني بالكامل ولا يجمع أي تبرعات حالياً (لا كيان قانوني بعد). '
    . 'هذا السجلّ مجمّد: لا إضافة ولا تعديل ولا رابط تبرع في الموقع أو التطبيق.</p>'
    . '<p class="muted">Donations collection is OFF; the public ledger is zero. '
    . 'Re-enabling requires a lawful entity, counsel, and a deliberate code change.</p></div>';
?>
<?php if (false): // frozen in v17 — form disabled ?><div class="card"><h2><?= $edit ? 'Edit entry #' . e((string)$edit['id']) : 'Add entry' ?></h2>
<p>Never enter donor names or contact details — this ledger is public.</p>
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?= e((string)($edit['id'] ?? 0)) ?>">
<div class="row">
<div><label>Date</label><input type="date" name="entry_date" required
value="<?= e($edit['entry_date'] ?? date('Y-m-d')) ?>"></div>
<div><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" required
value="<?= e((string)($edit['amount'] ?? '')) ?>"></div>
<div><label>Currency</label><input name="currency" maxlength="3" required
value="<?= e($edit['currency'] ?? 'DZD') ?>"></div>
<div><label>Method category</label><select name="method_category">
<?php foreach ($methods as $m): ?>
<option value="<?= e($m) ?>" <?= ($edit['method_category'] ?? '') === $m ? 'selected' : '' ?>><?= e($m) ?></option>
<?php endforeach; ?></select></div>
</div>
<label>Purpose</label><input name="purpose" value="<?= e($edit['purpose'] ?? '') ?>">
<label>Public note</label><input name="public_note" value="<?= e($edit['public_note'] ?? '') ?>">
<p><button type="submit">Save</button>
<?php if ($edit): ?><a href="ledger.php">Cancel</a><?php endif; ?></p>
</form></div><?php endif; ?>

<p class="muted">قيود قديمة (إن وُجدت) للاطّلاع فقط — لا تُنشر ولا تُحتسب في أي مجموع عام.</p>
<table><tr><th>Date</th><th>Amount</th><th>Method</th><th>Purpose</th><th>Public note</th></tr>
<?php foreach ($entries as $row): ?>
<tr><td><?= e($row['entry_date']) ?></td>
<td><?= e(number_format((float)$row['amount'], 2)) ?> <?= e($row['currency']) ?></td>
<td><?= e($row['method_category']) ?></td><td><?= e($row['purpose']) ?></td>
<td><?= e($row['public_note'] ?? '') ?></td>
</td></tr>
<?php endforeach; ?>
</table>
<?php admin_footer(); ?>
