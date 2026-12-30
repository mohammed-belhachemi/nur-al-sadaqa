<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/auth.php';

security_headers(true);
session_start_secure();
if (current_user() !== null) {
    header('Location: index.php');
    exit;
}

$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } else {
        try {
            $result = attempt_login($username, $password, trim((string)($_POST['totp'] ?? '')));
            if ($result === 'throttled') {
                $error = 'Too many failed attempts. Wait 15 minutes and try again.';
            } elseif ($result === 'totp') {
                $error = 'أدخل رمز التحقق بخطوتين (2FA) من تطبيق المصادقة.';
            } elseif ($result === null) {
                $error = 'Invalid username or password.';
            } else {
                header('Location: index.php');
                exit;
            }
        } catch (Throwable $ex) {
            error_log('login failed: ' . $ex->getMessage());
            $error = 'Server error. Check config.php and the database.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>دخول الإدارة — نور الصدقة</title>
<style>
*{box-sizing:border-box}
body{font-family:system-ui,"Noto Sans Arabic","Segoe UI",Tahoma,sans-serif;color:#f7f0dc;
  display:grid;place-items:center;min-height:100dvh;margin:0;padding:20px 14px;line-height:1.65;
  background:radial-gradient(110% 70% at 85% -10%,rgba(198,158,74,.22),transparent 55%),
    radial-gradient(90% 70% at 0% 110%,rgba(20,110,80,.30),transparent 55%),
    linear-gradient(165deg,#0a2418,#06170f 60%) fixed,#06170f}
::selection{background:rgba(232,200,122,.4)}
.card{width:min(400px,94vw);padding:34px 30px 30px;border-radius:26px;
  background:linear-gradient(160deg,rgba(255,244,214,.08),rgba(20,84,66,.20));
  border:1px solid rgba(232,200,122,.28);
  -webkit-backdrop-filter:blur(20px) saturate(1.35);backdrop-filter:blur(20px) saturate(1.35);
  box-shadow:0 30px 70px rgba(0,0,0,.5),inset 0 1px 0 rgba(255,244,214,.12);
  animation:rise .6s cubic-bezier(.22,.9,.28,1) both}
@keyframes rise{from{opacity:0;transform:translateY(16px) scale(.985)}to{opacity:1;transform:none}}
.brand-mark{width:58px;height:58px;margin:0 auto 14px;display:grid;place-items:center;
  border-radius:18px;color:#241a05;background:linear-gradient(150deg,#f2d894,#c69e4a);
  box-shadow:0 12px 28px rgba(198,158,74,.38),inset 0 1px 0 rgba(255,255,255,.55)}
.brand-mark svg{width:33px;height:33px}
h1{margin:0;text-align:center;font-size:1.55em;line-height:1.35}
.subtitle{margin:6px 0 22px;text-align:center;color:#e8c87a;font-size:.92em;letter-spacing:.04em}
label{display:block;margin:14px 0 5px;color:rgba(247,240,220,.78);font-weight:600}
input{width:100%;min-height:52px;padding:11px 14px;margin-top:5px;font:inherit;color:#f7f0dc;
  background:rgba(3,18,12,.55);border:1px solid rgba(232,200,122,.28);border-radius:13px;
  transition:border-color .25s,box-shadow .25s,background .25s}
input::placeholder{color:rgba(247,240,220,.38)}
input:hover{border-color:rgba(232,200,122,.5)}
input:focus{outline:none;border-color:#e8c87a;background:rgba(3,18,12,.78);
  box-shadow:0 0 0 4px rgba(232,200,122,.16)}
button{width:100%;min-height:54px;margin-top:22px;padding:14px 18px;font:inherit;font-weight:800;
  color:#241a05;border:0;border-radius:14px;cursor:pointer;
  background:linear-gradient(160deg,#f0d48c,#c69e4a);
  box-shadow:0 14px 30px rgba(198,158,74,.32),inset 0 1px 0 rgba(255,255,255,.5);
  transition:transform .22s cubic-bezier(.22,.9,.28,1),box-shadow .25s,filter .25s}
button:hover{transform:translateY(-2px);filter:brightness(1.06);
  box-shadow:0 20px 38px rgba(198,158,74,.4),inset 0 1px 0 rgba(255,255,255,.5)}
button:active{transform:scale(.98)}
button:focus-visible{outline:3px solid #c69e4a;outline-offset:2px}
.err{background:rgba(140,40,30,.36);border:1px solid rgba(224,110,90,.6);
  padding:12px 14px;border-radius:13px;margin:0 0 6px;animation:rise .4s both}
@media(prefers-reduced-motion:reduce){
  *,*::before,*::after{animation-duration:.01ms!important;transition-duration:.01ms!important}}
</style></head>
<body><div class="card">
<div class="brand-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M20.6 14.2A8.8 8.8 0 1 1 9.8 3.4a7.2 7.2 0 1 0 10.8 10.8z"/><path d="M18.6 3.2l.7 1.9 1.9.7-1.9.7-.7 1.9-.7-1.9-1.9-.7 1.9-.7z"/></svg></div>
<h1>Nur al-Sadaqa<br><span lang="ar">نور الصدقة</span></h1>
<p class="subtitle">لوحة الإدارة · دخول آمن</p>
<?php if ($error): ?><p class="err"><?= e($error) ?></p><?php endif; ?>
<form method="post" autocomplete="on">
<?= csrf_field() ?>
<label>اسم المستخدم <input name="username" required autocomplete="username" dir="ltr"></label>
<label>كلمة السرّ <input type="password" name="password" required autocomplete="current-password" dir="ltr"></label>
<label>رمز التحقق بخطوتين (إن فعّلته) <input name="totp" inputmode="numeric" autocomplete="one-time-code" dir="ltr" placeholder="123456"></label>
<button type="submit">دخول</button>
</form>
</div></body></html>
