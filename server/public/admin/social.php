<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/social.php';

/**
 * 📱 مدير التواصل الاجتماعي — owner only.
 * Edit handle + URL + activate toggle per platform; saved as JSON in
 * settings.social_links. Follow announcement (ar/en/fr + active) saved as
 * JSON in settings.follow_announcement. Both are published by the public
 * api/config.php (active links only). CSRF + audit on every save.
 */
$user = require_role(['owner']);
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $errors = [];
    $links = [];
    foreach (array_keys(social_platforms()) as $key) {
        $handle = isset($_POST[$key . '_handle']) && is_string($_POST[$key . '_handle'])
            ? $_POST[$key . '_handle'] : '';
        $url = isset($_POST[$key . '_url']) && is_string($_POST[$key . '_url'])
            ? $_POST[$key . '_url'] : '';
        $active = ($_POST[$key . '_active'] ?? '') === '1';
        [$entry, $error] = social_sanitize_entry($key, $handle, $url, $active);
        if ($error !== null || $entry === null) {
            $errors[] = $error ?? ($key . ': invalid.');
        } else {
            $links[$key] = $entry;
        }
    }

    $annText = [];
    foreach (['ar', 'en', 'fr'] as $lang) {
        $value = isset($_POST['follow_text_' . $lang]) && is_string($_POST['follow_text_' . $lang])
            ? trim($_POST['follow_text_' . $lang]) : '';
        if (mb_strlen($value) > 280) {
            $errors[] = 'نص إعلان المتابعة (' . $lang . ') أطول من 280 حرفاً.';
        }
        $annText[$lang] = $value;
    }
    $annActive = ($_POST['follow_active'] ?? '') === '1';
    if ($annActive && trim($annText['ar'] . $annText['en'] . $annText['fr']) === '') {
        $errors[] = 'اكتب نص إعلان المتابعة قبل تفعيله.';
    }

    if ($errors !== []) {
        flash(implode(' ', $errors), 'err');
    } else {
        $uid = (int)$user['id'];
        $announcement = [
            'active' => $annActive,
            'text' => $annText,
            'updated_at' => time(),
        ];
        $pdo->beginTransaction();
        try {
            social_setting_save($pdo, 'social_links',
                json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', $uid);
            social_setting_save($pdo, 'follow_announcement',
                json_encode($announcement, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', $uid);
            // Keep the legacy single-URL settings in sync so older clients
            // never show a stale/deactivated link.
            foreach (['instagram' => 'instagram_url', 'telegram' => 'telegram_url',
                      'youtube' => 'youtube_url'] as $key => $legacyKey) {
                social_setting_save($pdo, $legacyKey,
                    $links[$key]['active'] ? $links[$key]['url'] : '', $uid);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            error_log('social save failed: ' . $ex->getMessage());
            flash('تعذّر الحفظ — لم يتغيّر شيء. حاول مجدداً.', 'err');
            header('Location: social.php');
            exit;
        }
        $activeList = array_keys(array_filter($links, static fn($r) => !empty($r['active'])));
        audit_log($uid, 'social_links_updated', 'settings', null,
            'active=' . ($activeList === [] ? 'none' : implode(',', $activeList))
            . '; follow_announcement=' . ($annActive ? 'on' : 'off'));
        flash('حُفظت روابط التواصل ✓ تظهر المفعّلة فقط في الموقع والتطبيق.');
    }
    header('Location: social.php');
    exit;
}

$links = social_links_stored();
$ann = follow_announcement_stored();
$public = social_links_public();

admin_header('📱 التواصل الاجتماعي', $user);
?>
<div class="card">
  <h2>روابطنا الرسمية</h2>
  <p class="muted">⚠️ فعّل المنصة <b>فقط بعد حجز الحساب والتحقق منه بنفسك</b>
  (كلمة مرور قوية + تحقق بخطوتين). الروابط غير المفعّلة لا تظهر أبداً في
  الموقع أو التطبيق، حتى لا نرسل الناس إلى حساب منتحل. إن تركت الرابط
  فارغاً سنبنيه من المعرّف تلقائياً. واتساب: ضع الرقم الدولي
  (<span dir="ltr">+213…</span>) أو رابط قناة واتساب كاملاً.</p>
  <form method="post">
  <?= csrf_field() ?>
  <?php foreach (social_platforms() as $key => [$labelAr, $labelEn]): $row = $links[$key]; ?>
  <div class="card" style="margin:12px 0">
    <div class="switch" style="border:0;padding:0">
      <strong><?= e($labelAr) ?> · <?= e($labelEn) ?>
        <span class="pill"><?= $row['active'] ? 'مفعّل ويظهر للناس' : 'موقف — مخفي' ?></span></strong>
      <label style="margin:0;display:flex;gap:8px;align-items:center">
        <input type="checkbox" name="<?= e($key) ?>_active" value="1"
               style="width:auto;min-height:auto" <?= $row['active'] ? 'checked' : '' ?>>
        تفعيل
      </label>
    </div>
    <label for="<?= e($key) ?>_handle">المعرّف (handle)</label>
    <input id="<?= e($key) ?>_handle" name="<?= e($key) ?>_handle" dir="ltr"
           value="<?= e($row['handle']) ?>"
           placeholder="<?= $key === 'whatsapp' ? '+213…' : '@nuralsadaqa' ?>"
           maxlength="80" autocomplete="off">
    <label for="<?= e($key) ?>_url">الرابط الكامل (https)</label>
    <input id="<?= e($key) ?>_url" name="<?= e($key) ?>_url" dir="ltr" type="url"
           value="<?= e($row['url']) ?>" placeholder="https://…" maxlength="500"
           autocomplete="off">
    <?php if ($row['active'] && $row['url'] !== ''): ?>
    <p class="muted">معاينة: <a href="<?= e($row['url']) ?>" target="_blank"
      rel="noopener noreferrer" dir="ltr"><?= e($row['handle'] !== '' ? $row['handle'] : $row['url']) ?></a></p>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <h2>🔔 إعلان «تابعنا»</h2>
  <p class="muted">إشعار لطيف يظهر في التطبيق والموقع مرة واحدة لكل نسخة من
  النص (يختفي بعد إغلاقه). غيّر النص ليظهر من جديد.</p>
  <label style="display:flex;gap:8px;align-items:center">
    <input type="checkbox" name="follow_active" value="1"
           style="width:auto;min-height:auto" <?= $ann['active'] ? 'checked' : '' ?>>
    تفعيل إعلان المتابعة
  </label>
  <label for="follow_text_ar">النص بالعربية</label>
  <textarea id="follow_text_ar" name="follow_text_ar" rows="2" maxlength="280"><?= e($ann['text']['ar']) ?></textarea>
  <label for="follow_text_en">English</label>
  <textarea id="follow_text_en" name="follow_text_en" rows="2" dir="ltr" maxlength="280"><?= e($ann['text']['en']) ?></textarea>
  <label for="follow_text_fr">Français</label>
  <textarea id="follow_text_fr" name="follow_text_fr" rows="2" dir="ltr" maxlength="280"><?= e($ann['text']['fr']) ?></textarea>

  <p><button type="submit">حفظ روابط التواصل والإعلان</button></p>
  </form>
</div>

<div class="card">
  <h2>ما يراه الناس الآن (api/config.php)</h2>
  <?php if ($public === []): ?>
  <p class="muted">لا روابط مفعّلة بعد — لا يظهر أي زر متابعة. هذا هو الوضع
  الآمن حتى تحجز الحسابات وتفعّلها هنا.</p>
  <?php else: ?>
  <ul>
  <?php foreach ($public as $row): ?>
    <li><?= e($row['label']['ar']) ?>:
      <a href="<?= e($row['url']) ?>" target="_blank" rel="noopener noreferrer" dir="ltr"><?= e($row['handle'] !== '' ? $row['handle'] : $row['url']) ?></a></li>
  <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <p class="muted">إعلان المتابعة: <?= $ann['active'] ? 'مفعّل' : 'موقف' ?></p>
</div>
<?php admin_footer(); ?>
