<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/totp.php';
require_once dirname(__DIR__, 2) . '/src/version.php';

/**
 * ⚡ مركز التحكم — one-click owner control centre (Arabic-first, RTL).
 * Every action: CSRF + confirm (data-confirm) + audit log + undo where safe.
 * Religious content is NEVER auto-approved: bulk publish only moves items a
 * scholar/owner already approved (status='approved', source present, hadith
 * grading present) to 'published'.
 */
$user = require_role(['owner', 'scholar_reviewer']);
$isOwner = $user['role'] === 'owner';
$pdo = db();

function verify_owner_password(PDO $pdo, int $uid, string $password): void
{
    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $hash = (string)($stmt->fetchColumn() ?: '');
    if ($hash === '' || $password === '' || !password_verify($password, $hash)) {
        throw new RuntimeException('كلمة المرور الحالية مطلوبة لهذا الإجراء الحساس');
    }
}

function set_setting(PDO $pdo, string $key, string $value, int $uid): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
    );
    $stmt->execute([$key, $value, $uid]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $uid = (int)$user['id'];
    try {
        if ($action === 'toggle' && $isOwner) {
            $key = (string)($_POST['key'] ?? '');
            $allowed = ['community_enabled', 'announcements_enabled', 'flag_studio', 'flag_learn',
                'flag_mosques', 'flag_registrations', 'flag_community'];
            // flag_donations_link deliberately absent: donations are
            // hard-off in v17 (code gate), no toggle can enable collection.
            if (!in_array($key, $allowed, true)) throw new RuntimeException('مفتاح غير مسموح');
            $old = setting_get($key, '0');
            $new = $old === '1' ? '0' : '1';
            set_setting($pdo, $key, $new, $uid);
            $_SESSION['undo'] = ['kind' => 'setting', 'key' => $key, 'value' => $old,
                'label' => 'إرجاع ' . $key . ' إلى ' . $old];
            audit_log($uid, 'control_toggle', 'settings', null, $key . ': ' . $old . '→' . $new);
            flash('تم: ' . $key . ' = ' . $new);
        } elseif ($action === 'force_update' && $isOwner) {
            $version = trim((string)($_POST['version'] ?? ''));
            if (!preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $version)) {
                throw new RuntimeException('صيغة الإصدار غير صحيحة (مثال ' . APP_VERSION . ')');
            }
            if (version_compare($version, APP_VERSION, '<')) {
                throw new RuntimeException('لا يمكن فرض إصدار أقدم من الإصدار الحالي ' . APP_VERSION);
            }
            $oldMin = setting_get('min_supported_version_stable', APP_MIN_SUPPORTED_VERSION);
            set_setting($pdo, 'app_version_stable', $version, $uid);
            set_setting($pdo, 'min_supported_version_stable', $version, $uid);
            $_SESSION['undo'] = ['kind' => 'setting', 'key' => 'min_supported_version_stable',
                'value' => $oldMin, 'label' => 'إلغاء التحديث الإجباري'];
            audit_log($uid, 'control_force_update', 'settings', null, 'min=' . $version);
            flash('التحديث الإجباري مفعّل للإصدار ' . $version);
        } elseif ($action === 'announce' && $isOwner) {
            $body = trim((string)($_POST['body_ar'] ?? ''));
            if ($body === '') throw new RuntimeException('نص الإعلان فارغ');
            $link = trim((string)($_POST['link_url'] ?? ''));
            if ($link !== '' && !str_starts_with($link, 'https://')) {
                throw new RuntimeException('الرابط يجب أن يبدأ بـ https://');
            }
            $pdo->exec("UPDATE announcements SET is_active = 0 WHERE is_active = 1");
            $stmt = $pdo->prepare(
                'INSERT INTO announcements (title_ar, body_ar, body_en, body_fr, link_url, is_active, created_by)
                 VALUES (?, ?, ?, ?, ?, 1, ?)'
            );
            $stmt->execute([trim((string)($_POST['title_ar'] ?? '')), $body,
                trim((string)($_POST['body_en'] ?? '')) ?: null,
                trim((string)($_POST['body_fr'] ?? '')) ?: null,
                $link ?: null, $uid]);
            $id = (int)$pdo->lastInsertId();
            $_SESSION['undo'] = ['kind' => 'announcement_off', 'id' => $id, 'label' => 'إيقاف الإعلان'];
            audit_log($uid, 'announcement_published', 'announcement', $id, mb_substr($body, 0, 120));
            flash('نُشر الإعلان في التطبيق ✓');
        } elseif ($action === 'announce_off' && $isOwner) {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare('UPDATE announcements SET is_active = 0 WHERE id = ?');
            $stmt->execute([$id]);
            $_SESSION['undo'] = ['kind' => 'announcement_on', 'id' => $id, 'label' => 'إعادة تفعيل الإعلان'];
            audit_log($uid, 'announcement_stopped', 'announcement', $id);
            flash('أُوقف الإعلان');
        } elseif ($action === 'bulk_publish') {
            // Scholar-gated: only already-approved items with source (+grading
            // for hadith) move to published. Never approves unreviewed content.
            $idsStmt = $pdo->prepare(
                "SELECT id FROM content_items WHERE status = 'approved'
                 AND TRIM(source) <> ''
                 AND (edition IS NULL OR edition <> 'warsh')
                 AND (type <> 'hadith' OR TRIM(COALESCE(grading,'')) <> '')"
            );
            $idsStmt->execute();
            $ids = array_map('intval', $idsStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($ids !== []) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $upd = $pdo->prepare("UPDATE content_items SET status = 'published' WHERE id IN ($in)");
                $upd->execute($ids);
            }
            $_SESSION['undo'] = ['kind' => 'bulk_unpublish', 'ids' => $ids,
                'label' => 'إرجاع ' . count($ids) . ' عنصراً إلى «معتمد»'];
            audit_log($uid, 'control_bulk_publish', 'content', null, count($ids) . ' items');
            flash('نُشر ' . count($ids) . ' عنصراً معتمداً علمياً ✓');
        } elseif ($action === 'schedule_tomorrow') {
            // Schedule tomorrow's daily ayah/hadith from published pool.
            $stmt = $pdo->prepare(
                "SELECT id FROM content_items WHERE status = 'published'
                 AND type = 'ayah' AND TRIM(source) <> ''
                 AND (edition IS NULL OR edition <> 'warsh')
                 ORDER BY RAND() LIMIT 1"
            );
            $stmt->execute();
            $cid = $stmt->fetchColumn();
            if (!$cid) throw new RuntimeException('لا آية منشورة بمصدر بعد — اعتمد وانشر آية أولاً');
            $ins = $pdo->prepare(
                "INSERT IGNORE INTO daily_pool (content_item_id, scheduled_date, channel, status, approved_by)
                 VALUES (?, CURDATE() + INTERVAL 1 DAY, 'web', 'scheduled', ?)"
            );
            $ins->execute([(int)$cid, $uid]);
            audit_log($uid, 'control_schedule_tomorrow', 'daily_pool', (int)$cid);
            flash('جُدول محتوى الغد ✓');
        } elseif ($action === 'totp_setup' && $isOwner) {
            verify_owner_password($pdo, $uid, (string)($_POST['password'] ?? ''));
            $secret = totp_generate_secret();
            $_SESSION['totp_pending'] = $secret;
            flash('سرّ 2FA الجديد (احفظه في تطبيق المصادقة ثم أكّد بالرمز): ' . $secret);
        } elseif ($action === 'totp_confirm' && $isOwner) {
            $secret = (string)($_SESSION['totp_pending'] ?? '');
            if ($secret === '' || !totp_verify($secret, (string)($_POST['code'] ?? ''))) {
                throw new RuntimeException('رمز 2FA غير صحيح');
            }
            $upd = $pdo->prepare('UPDATE users SET totp_secret = ?, totp_enabled = 1 WHERE id = ?');
            $upd->execute([$secret, $uid]);
            unset($_SESSION['totp_pending']);
            audit_log($uid, 'totp_enabled', 'user', $uid);
            flash('فُعّلت المصادقة بخطوتين ✓');
        } elseif ($action === 'totp_disable' && $isOwner) {
            // Disabling 2FA needs BOTH the password and a current code:
            // a hijacked session alone must not strip the second factor.
            verify_owner_password($pdo, $uid, (string)($_POST['password'] ?? ''));
            $cur = $pdo->prepare('SELECT totp_secret, totp_enabled FROM users WHERE id = ?');
            $cur->execute([$uid]);
            $row = $cur->fetch();
            if ($row && !empty($row['totp_enabled'])
                && !totp_verify((string)($row['totp_secret'] ?? ''), (string)($_POST['code'] ?? ''))) {
                throw new RuntimeException('رمز 2FA الحالي مطلوب لإلغاء المصادقة بخطوتين');
            }
            $upd = $pdo->prepare('UPDATE users SET totp_secret = NULL, totp_enabled = 0 WHERE id = ?');
            $upd->execute([$uid]);
            audit_log($uid, 'totp_disabled', 'user', $uid);
            flash('أُلغيت المصادقة بخطوتين');
        } elseif ($action === 'undo' && $isOwner) {
            $undo = $_SESSION['undo'] ?? null;
            if (!$undo) throw new RuntimeException('لا شيء للتراجع عنه');
            if ($undo['kind'] === 'setting') {
                set_setting($pdo, $undo['key'], $undo['value'], $uid);
            } elseif ($undo['kind'] === 'announcement_off') {
                $pdo->prepare('UPDATE announcements SET is_active = 0 WHERE id = ?')->execute([$undo['id']]);
            } elseif ($undo['kind'] === 'announcement_on') {
                $pdo->prepare('UPDATE announcements SET is_active = 1 WHERE id = ?')->execute([$undo['id']]);
            } elseif ($undo['kind'] === 'bulk_unpublish' && $undo['ids'] !== []) {
                $in = implode(',', array_fill(0, count($undo['ids']), '?'));
                $pdo->prepare("UPDATE content_items SET status = 'approved' WHERE id IN ($in)")
                    ->execute($undo['ids']);
            }
            audit_log($uid, 'control_undo', 'settings', null, (string)($undo['label'] ?? ''));
            unset($_SESSION['undo']);
            flash('تم التراجع ✓');
        } else {
            throw new RuntimeException('إجراء غير مسموح لدورك');
        }
    } catch (PDOException $ex) {
        error_log('control db error: ' . $ex->getMessage());
        flash('حدث خطأ في قاعدة البيانات — لم يتغيّر شيء. (هل شغّلت migration-v17؟)', 'err');
    } catch (Throwable $ex) {
        flash($ex->getMessage(), 'err');
    }
    header('Location: control.php');
    exit;
}

$count = static function (string $sql) use ($pdo): int {
    try { $s = $pdo->prepare($sql); $s->execute(); return (int)$s->fetchColumn(); }
    catch (Throwable) { return 0; }
};
$stats = [
    'محتوى بانتظار المراجعة' => $count("SELECT COUNT(*) FROM content_items WHERE status='in_review'"),
    'معتمد جاهز للنشر' => $count("SELECT COUNT(*) FROM content_items WHERE status='approved' AND source<>''"),
    'دروس بانتظار المراجعة' => $count("SELECT COUNT(*) FROM learning_items WHERE status='in_review'"),
    'مساجد بانتظار التوثيق' => $count("SELECT COUNT(*) FROM mosques WHERE status='pending'"),
    'منشورات مجتمع معلّقة' => $count("SELECT COUNT(*) FROM community_posts WHERE status='pending'"),
    'طلبات ميزات جديدة' => $count("SELECT COUNT(*) FROM feature_requests WHERE status='new'"),
    'حسابات التطبيق' => $count('SELECT COUNT(*) FROM app_users'),
    'عناصر منشورة' => $count("SELECT COUNT(*) FROM content_items WHERE status='published'"),
];
$toggles = [
    'community_enabled' => 'المجتمع (مفتاح الإيقاف الفوري)',
    'announcements_enabled' => 'الإعلانات داخل التطبيق',
    'flag_studio' => 'استوديو الصور', 'flag_learn' => 'قسم التعلّم',
    'flag_mosques' => 'دليل المساجد', 'flag_registrations' => 'تسجيل حسابات جديدة',
];
$announcements = [];
try {
    $announcements = $pdo->query(
        'SELECT * FROM announcements ORDER BY is_active DESC, id DESC LIMIT 10'
    )->fetchAll();
} catch (Throwable) { /* migration-v5 not run yet */ }
$undo = $_SESSION['undo'] ?? null;

admin_header('⚡ مركز التحكم', $user);
?>
<div class="row">
<?php foreach ($stats as $label => $value): ?>
  <div class="card stat"><strong><?= e((string)$value) ?></strong><?= e($label) ?></div>
<?php endforeach; ?>
</div>

<?php if ($undo && $isOwner): ?>
<form method="post" class="card" data-confirm="تأكيد التراجع؟">
  <?= csrf_field() ?><input type="hidden" name="action" value="undo">
  <button type="submit" class="ghost">↩ تراجع: <?= e((string)$undo['label']) ?></button>
</form>
<?php endif; ?>

<div class="card">
  <h2>إجراءات بنقرة واحدة</h2>
  <div class="row">
    <form method="post" data-confirm="نشر كل المحتوى المعتمد علمياً فقط؟ لن يُعتمد أي محتوى غير مراجع.">
      <?= csrf_field() ?><input type="hidden" name="action" value="bulk_publish">
      <button type="submit" class="block">نشر المعتمد علمياً دفعة واحدة</button>
    </form>
    <form method="post" data-confirm="جدولة آية/حديث الغد من المنشور؟">
      <?= csrf_field() ?><input type="hidden" name="action" value="schedule_tomorrow">
      <button type="submit" class="ghost">جدولة محتوى الغد</button>
    </form>
    <a href="content.php?status=in_review"><button type="button" class="ghost">مراجعة المحتوى</button></a>
    <a href="mosques.php"><button type="button" class="ghost">توثيق المساجد</button></a>
    <a href="users.php"><button type="button" class="ghost">إدارة المستخدمين</button></a>
    <a href="backup.php"><button type="button" class="ghost">نسخة احتياطية / تصدير</button></a>
  </div>
  <p class="muted">النشر الجماعي لا يعتمد محتوى غير مراجع أبداً: فقط ما اعتمده عالم/المالك وله مصدر (ودرجة للحديث).</p>
</div>

<?php if ($isOwner): ?>
<div class="card">
  <h2>المفاتيح والميزات</h2>
  <?php foreach ($toggles as $key => $label): $on = setting_get($key, '0') === '1'; ?>
  <form method="post" class="switch" data-confirm="تأكيد تغيير «<?= e($label) ?>»؟">
    <?= csrf_field() ?><input type="hidden" name="action" value="toggle">
    <input type="hidden" name="key" value="<?= e($key) ?>">
    <span><?= e($label) ?> <span class="pill"><?= $on ? 'مفعّل' : 'موقف' ?></span></span>
    <button type="submit" class="<?= $on ? 'danger' : '' ?>"><?= $on ? 'إيقاف' : 'تفعيل' ?></button>
  </form>
  <?php endforeach; ?>
</div>

<div class="card">
  <h2>إعلان داخل التطبيق</h2>
  <form method="post" data-confirm="نشر هذا الإعلان لكل المستخدمين؟">
    <?= csrf_field() ?><input type="hidden" name="action" value="announce">
    <label>العنوان</label><input name="title_ar">
    <label>النص بالعربية *</label><textarea name="body_ar" required rows="3"></textarea>
    <label>English</label><textarea name="body_en" rows="2" dir="ltr"></textarea>
    <label>Français</label><textarea name="body_fr" rows="2" dir="ltr"></textarea>
    <label>رابط (https فقط)</label><input name="link_url" dir="ltr" placeholder="https://…">
    <p><button type="submit">نشر الإعلان الآن</button></p>
  </form>
  <?php foreach ($announcements as $a): ?>
    <div class="switch"><span><?= e($a['title_ar'] ?: $a['body_ar']) ?>
      <span class="pill"><?= $a['is_active'] ? 'نشط' : 'موقف' ?></span></span>
      <?php if ($a['is_active']): ?>
      <form method="post" data-confirm="إيقاف الإعلان؟"><?= csrf_field() ?>
        <input type="hidden" name="action" value="announce_off">
        <input type="hidden" name="id" value="<?= e((string)$a['id']) ?>">
        <button type="submit" class="danger">إيقاف</button></form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<div class="card">
  <h2>التحديث الإجباري والإصدار</h2>
  <p>الإصدار الحالي: <b><?= e(app_version_current()) ?></b> ·
     الأدنى المدعوم: <b><?= e(setting_get('min_supported_version_stable', APP_MIN_SUPPORTED_VERSION)) ?></b></p>
  <form method="post" data-confirm="إجبار كل المستخدمين على التحديث لهذا الإصدار؟">
    <?= csrf_field() ?><input type="hidden" name="action" value="force_update">
    <label>الإصدار</label><input name="version" dir="ltr" placeholder="<?= e(APP_VERSION) ?>" required>
    <p><button type="submit" class="danger">فرض التحديث</button></p>
  </form>
</div>

<div class="card">
  <h2>المصادقة بخطوتين (2FA)</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="totp_setup">
    <label>كلمة المرور الحالية (لإنشاء سرّ جديد)</label>
    <input type="password" name="password" autocomplete="current-password" dir="ltr">
    <p><button type="submit" class="ghost">إنشاء سرّ 2FA جديد</button></p></form>
  <form method="post" style="margin-top:10px"><?= csrf_field() ?>
    <input type="hidden" name="action" value="totp_confirm">
    <label>رمز التأكيد من تطبيق المصادقة</label>
    <input name="code" inputmode="numeric" dir="ltr" placeholder="123456">
    <p><button type="submit">تأكيد وتفعيل 2FA</button></p>
  </form>
  <form method="post" data-confirm="إلغاء 2FA لحسابك؟"><?= csrf_field() ?>
    <input type="hidden" name="action" value="totp_disable">
    <label>كلمة المرور الحالية + رمز 2FA الحالي (لازمين للإلغاء)</label>
    <input type="password" name="password" autocomplete="current-password" dir="ltr" placeholder="password">
    <input name="code" inputmode="numeric" autocomplete="one-time-code" dir="ltr" placeholder="123456">
    <p><button type="submit" class="danger">إلغاء 2FA</button></p></form>
</div>
<?php endif; ?>
<?php admin_footer(); ?>
