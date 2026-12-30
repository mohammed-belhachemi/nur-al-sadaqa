<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/version.php';

/**
 * Arabic-first RTL admin shell — v15 glass warm-dark redesign.
 * Presentation only: same signatures, URLs, forms, CSRF and flash flow.
 * Sidebar sits on the inline-start side (right in RTL), collapses to an
 * icon rail on desktop and becomes a drawer with scrim on mobile.
 * All JS lives in public/admin/assets/admin.js because the CSP is
 * script-src 'self' (inline scripts would be blocked).
 */
function admin_header(string $title, array $user): void
{
    security_headers(true);
    $flash = flash_take();
    // v15 IA — five named groups, current page highlighted.
    $groups = [
        'لوحة القيادة' => ['control.php' => 'مركز التحكم', 'index.php' => 'لوحة القيادة', 'stats.php' => 'الإحصائيات'],
        'المحتوى' => ['content.php' => 'المحتوى والمراجعة', 'learn.php' => 'مراجعة التعلّم',
            'daily-pool.php' => 'الجدولة اليومية', 'daily-images.php' => 'صور اليوم', 'hijri.php' => 'تصحيح الهجري'],
        'الناس' => ['users.php' => 'المستخدمون', 'mosques.php' => 'المساجد', 'community.php' => 'المجتمع',
            'feature-requests.php' => 'طلبات الميزات'],
        'التواصل' => ['social.php' => 'التواصل الاجتماعي'],
        'النظام' => ['ledger.php' => 'سجلّ التبرعات', 'settings.php' => 'الإعدادات',
            'backup.php' => 'النسخ الاحتياطي', 'audit-log.php' => 'سجلّ التدقيق'],
    ];
    // Inline SVG icon bodies (24x24, stroke=currentColor), keyed by page.
    $icons = [
        'control.php' => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
        'index.php' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'stats.php' => '<line x1="6" y1="20" x2="6" y2="14"/><line x1="12" y1="20" x2="12" y2="9"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="3" y1="20" x2="21" y2="20"/>',
        'content.php' => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
        'learn.php' => '<path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12.5V16c0 1.7 2.7 3 6 3s6-1.3 6-3v-3.5"/><line x1="22" y1="10" x2="22" y2="16"/>',
        'daily-pool.php' => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'daily-images.php' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
        'hijri.php' => '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
        'users.php' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'mosques.php' => '<line x1="12" y1="2.5" x2="12" y2="6"/><path d="M5 21v-8a7 7 0 0 1 14 0v8"/><line x1="3" y1="21" x2="21" y2="21"/><path d="M10 21v-4a2 2 0 0 1 4 0v4"/>',
        'community.php' => '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>',
        'feature-requests.php' => '<path d="M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.4 1 2.3h6c0-.9.4-1.8 1-2.3A7 7 0 0 0 12 2z"/><line x1="9" y1="18" x2="15" y2="18"/><line x1="10" y1="22" x2="14" y2="22"/>',
        'social.php' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>',
        'ledger.php' => '<path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"/><line x1="9" y1="7" x2="15" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/>',
        'settings.php' => '<line x1="21" y1="4" x2="14" y2="4"/><line x1="10" y1="4" x2="3" y2="4"/><line x1="21" y1="12" x2="12" y2="12"/><line x1="8" y1="12" x2="3" y2="12"/><line x1="21" y1="20" x2="16" y2="20"/><line x1="12" y1="20" x2="3" y2="20"/><line x1="14" y1="2" x2="14" y2="6"/><line x1="8" y1="10" x2="8" y2="14"/><line x1="16" y1="18" x2="16" y2="22"/>',
        'backup.php' => '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5" rx="1"/><line x1="10" y1="12" x2="14" y2="12"/>',
        'audit-log.php' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 11.5 11 13.5 15 9.5"/>',
    ];
    $current = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $currentGroup = '';
    foreach ($groups as $group => $links) {
        if (isset($links[$current])) {
            $currentGroup = $group;
            break;
        }
    }
    $roleAr = ['owner' => 'المالك', 'scholar_reviewer' => 'مراجع علمي', 'editor' => 'محرّر'][$user['role']] ?? $user['role'];

    echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow">';
    echo '<title>' . e($title) . ' — إدارة نور الصدقة</title>';
    echo '<style>' . admin_css() . '</style></head><body>';
    echo '<a class="skip" href="#main">تخطَّ إلى المحتوى</a>';

    // ---- Sidebar (right in RTL) ----
    echo '<aside class="side" id="side" aria-label="التنقّل في الإدارة">';
    echo '<a class="brand" href="index.php" title="نور الصدقة · الإدارة">'
        . '<span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor">'
        . '<path d="M20.6 14.2A8.8 8.8 0 1 1 9.8 3.4a7.2 7.2 0 1 0 10.8 10.8z"/>'
        . '<path d="M18.6 3.2l.7 1.9 1.9.7-1.9.7-.7 1.9-.7-1.9-1.9-.7 1.9-.7z"/></svg></span>'
        . '<span class="brand-text"><strong>نور الصدقة</strong><small>لوحة الإدارة</small></span></a>';
    echo '<nav class="nav">';
    foreach ($groups as $group => $links) {
        echo '<div class="navgroup"><span class="navgroup-name">' . e($group) . '</span>';
        foreach ($links as $href => $label) {
            $on = $href === $current;
            echo '<a class="navlink' . ($on ? ' active on' : '') . '" href="' . e($href) . '" title="' . e($label) . '"'
                . ($on ? ' aria-current="page"' : '') . '>'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
                . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                . ($icons[$href] ?? '') . '</svg>'
                . '<span class="navlink-label">' . e($label) . '</span></a>';
        }
        echo '</div>';
    }
    echo '</nav>';
    echo '<div class="side-foot"><span class="pill">' . e($roleAr) . '</span>'
        . '<span class="side-foot-text">صدقة جارية بإذن الله · v' . e(APP_VERSION) . '</span></div>';
    echo '</aside><div class="scrim" id="scrim" aria-hidden="true"></div>';

    // ---- Topbar + main ----
    echo '<div class="wrap"><header class="topbar">';
    echo '<button type="button" class="iconbtn" id="nav-toggle" aria-controls="side"'
        . ' aria-expanded="true" aria-label="طيّ / فتح القائمة">'
        . '<span></span><span></span><span></span></button>';
    echo '<div class="topbar-title">';
    if ($currentGroup !== '') {
        echo '<small class="crumb">' . e($currentGroup) . '</small>';
    }
    echo '<h1>' . e($title) . '</h1></div>';
    echo '<div class="topbar-user"><span class="avatar" aria-hidden="true">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
        . ' stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>'
        . '<circle cx="12" cy="7" r="4"/></svg></span>'
        . '<span class="topbar-user-text"><strong>' . e($user['username']) . '</strong>'
        . '<small>' . e($roleAr) . '</small></span></div>';
    echo '<form method="post" action="logout.php" class="logout-form">' . csrf_field()
        . '<button type="submit" class="ghost logout-btn">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/>'
        . '<line x1="21" y1="12" x2="9" y2="12"/></svg><span>خروج</span></button></form>';
    echo '</header><main id="main">';
    if ($flash) {
        echo '<p class="flash ' . e($flash['type'] === 'err' ? 'err' : 'ok') . '" role="status">'
            . e($flash['message']) . '</p>';
    }
}

function admin_footer(): void
{
    // External script only (CSP script-src 'self'): drawer/collapse,
    // data-confirm guard and stat count-up live in assets/admin.js.
    echo '</main></div><script src="assets/admin.js" defer></script></body></html>';
}

/** v15 admin stylesheet: glass, warm-dark, emerald + gold, RTL-first. */
function admin_css(): string
{
    return <<<'CSS'
:root{
  --bg:#06170f;--bg2:#0a2418;--cream:#f7f0dc;--cream-dim:rgba(247,240,220,.72);
  --muted:rgba(247,240,220,.55);--gold:#e8c87a;--gold-deep:#c69e4a;--ink:#241a05;
  --emerald:#145442;--line:rgba(232,200,122,.18);--line-soft:rgba(247,240,220,.09);
  --glass:linear-gradient(160deg,rgba(255,244,214,.07),rgba(20,84,66,.16));
  --glass-soft:rgba(255,244,214,.045);
  --shadow:0 18px 44px rgba(0,0,0,.38),inset 0 1px 0 rgba(255,244,214,.08);
  --side-w:266px;--top-h:66px;--radius:18px;
  --ease:cubic-bezier(.22,.9,.28,1);
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{font-family:system-ui,"Noto Sans Arabic","Segoe UI",Tahoma,sans-serif;margin:0;
  color:var(--cream);min-height:100dvh;line-height:1.65;
  background:
    radial-gradient(110% 70% at 85% -10%,rgba(198,158,74,.20),transparent 55%),
    radial-gradient(90% 70% at 0% 110%,rgba(20,110,80,.28),transparent 55%),
    linear-gradient(165deg,var(--bg2),var(--bg) 60%) fixed,var(--bg)}
::selection{background:rgba(232,200,122,.4)}
a{color:var(--gold)}
a:focus-visible,button:focus-visible,input:focus-visible,select:focus-visible,
textarea:focus-visible{outline:3px solid var(--gold-deep);outline-offset:2px}
.skip{position:absolute;inset-inline-start:-9999px;z-index:99}
.skip:focus{inset-inline-start:8px;top:8px;background:#07201c;padding:10px 14px;border-radius:10px}

/* ---------- Sidebar ---------- */
.side{position:fixed;inset-inline-start:0;top:0;bottom:0;width:var(--side-w);z-index:40;
  display:flex;flex-direction:column;overflow:hidden;
  background:linear-gradient(180deg,rgba(17,54,41,.86),rgba(5,22,15,.92));;
  border-inline-end:1px solid var(--line);
  transition:width .38s var(--ease),transform .38s var(--ease),box-shadow .38s var(--ease)}
.brand{display:flex;align-items:center;gap:12px;padding:18px 18px 14px;color:var(--cream);
  text-decoration:none;border-bottom:1px solid var(--line-soft);white-space:nowrap}
.brand-mark{flex:none;width:44px;height:44px;display:grid;place-items:center;border-radius:14px;
  color:var(--ink);background:linear-gradient(150deg,#f2d894,var(--gold-deep));
  box-shadow:0 8px 22px rgba(198,158,74,.35),inset 0 1px 0 rgba(255,255,255,.5);
  transition:transform .35s var(--ease)}
.brand:hover .brand-mark{transform:rotate(-8deg) scale(1.05)}
.brand-mark svg{width:25px;height:25px}
.brand-text{display:flex;flex-direction:column;line-height:1.25;transition:opacity .25s}
.brand-text strong{font-size:1.18em}
.brand-text small{color:var(--gold);font-size:.8em;letter-spacing:.04em}
.nav{flex:1;overflow-y:auto;overflow-x:hidden;padding:10px 12px 16px;
  scrollbar-width:thin;scrollbar-color:rgba(232,200,122,.35) transparent}
.nav::-webkit-scrollbar{width:5px}
.nav::-webkit-scrollbar-thumb{background:rgba(232,200,122,.3);border-radius:99px}
.navgroup{margin-top:16px}
.navgroup:first-child{margin-top:4px}
.navgroup-name{display:block;padding:0 12px 6px;color:var(--gold);opacity:.75;
  font-size:.76em;font-weight:700;letter-spacing:.08em;white-space:nowrap;transition:opacity .25s}
.navlink{display:flex;align-items:center;gap:12px;padding:10px 12px;margin:2px 0;min-height:48px;
  border-radius:13px;color:var(--cream-dim);text-decoration:none;font-size:.96em;white-space:nowrap;
  border:1px solid transparent;
  transition:background .25s,color .25s,transform .25s var(--ease),border-color .25s,box-shadow .25s}
.navlink svg{flex:none;width:21px;height:21px;transition:transform .25s var(--ease)}
.navlink:hover{background:var(--glass-soft);color:var(--cream);transform:translateX(-3px)}
.navlink:hover svg{transform:scale(1.12)}
.navlink.active{background:linear-gradient(150deg,#f0d48c,var(--gold-deep));color:var(--ink);
  font-weight:800;border-color:rgba(255,244,214,.55);
  box-shadow:0 10px 24px rgba(198,158,74,.32),inset 0 1px 0 rgba(255,255,255,.55)}
.navlink-label{transition:opacity .2s}
.side-foot{display:flex;align-items:center;gap:10px;padding:14px 18px;white-space:nowrap;
  border-top:1px solid var(--line-soft);color:var(--muted);font-size:.85em}
.scrim{position:fixed;inset:0;z-index:35;background:rgba(2,10,6,.58);;
  opacity:0;pointer-events:none;transition:opacity .35s}

/* Collapsed icon rail (desktop) */
@media(min-width:961px){
  body.nav-collapsed{--side-w:80px}
  body.nav-collapsed .brand{justify-content:center;padding-inline:10px}
  body.nav-collapsed .brand-text,body.nav-collapsed .navgroup-name,
  body.nav-collapsed .navlink-label,body.nav-collapsed .side-foot-text{display:none}
  body.nav-collapsed .navlink{justify-content:center;padding-inline:0}
  body.nav-collapsed .navlink:hover{transform:none}
  body.nav-collapsed .side-foot{justify-content:center;padding-inline:8px}
}

/* ---------- Topbar + main ---------- */
.wrap{margin-inline-start:var(--side-w);min-height:100dvh;display:flex;flex-direction:column;
  transition:margin .38s var(--ease)}
.topbar{position:sticky;top:0;z-index:30;min-height:var(--top-h);display:flex;align-items:center;
  gap:14px;padding:8px 20px;background:rgba(7,26,19,.94);;
  border-bottom:1px solid var(--line)}
.iconbtn{flex:none;width:44px;height:44px;border-radius:13px;cursor:pointer;
  display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;
  background:var(--glass-soft);border:1px solid var(--line);transition:background .25s,transform .25s}
.iconbtn:hover{background:rgba(232,200,122,.14)}
.iconbtn:active{transform:scale(.94)}
.iconbtn span{display:block;width:19px;height:2px;border-radius:2px;background:var(--gold);
  transition:transform .3s var(--ease),opacity .2s}
body.nav-open .iconbtn span:nth-child(1){transform:translateY(7px) rotate(45deg)}
body.nav-open .iconbtn span:nth-child(2){opacity:0}
body.nav-open .iconbtn span:nth-child(3){transform:translateY(-7px) rotate(-45deg)}
.topbar-title{flex:1;min-width:0}
.topbar-title .crumb{display:block;color:var(--gold);font-size:.74em;font-weight:700;
  letter-spacing:.07em;line-height:1.2}
.topbar-title h1{margin:0;font-size:1.32em;line-height:1.3;white-space:nowrap;
  overflow:hidden;text-overflow:ellipsis}
.topbar-user{display:flex;align-items:center;gap:10px;flex:none}
.avatar{width:40px;height:40px;border-radius:50%;display:grid;place-items:center;color:var(--gold);
  background:rgba(20,84,66,.55);border:1px solid var(--line)}
.avatar svg{width:20px;height:20px}
.topbar-user-text{display:flex;flex-direction:column;line-height:1.25}
.topbar-user-text small{color:var(--muted)}
.logout-form{flex:none;margin:0}
.logout-btn{display:inline-flex;align-items:center;gap:8px}
.logout-btn svg{width:18px;height:18px}
main{flex:1;width:100%;max-width:1180px;margin:0 auto;padding:24px 22px 76px}
main>*{animation:rise .24s var(--ease) both}
main>*:nth-child(2){animation-delay:.04s}main>*:nth-child(3){animation-delay:.08s}
main>*:nth-child(4){animation-delay:.12s}main>*:nth-child(n+5){animation-delay:.16s}
@keyframes rise{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}

/* ---------- Cards, stats, rows ---------- */
.card{background:var(--glass);border:1px solid var(--line);border-radius:var(--radius);
  padding:20px;margin:14px 0;box-shadow:var(--shadow);;
  transition:border-color .3s,transform .3s var(--ease),box-shadow .3s}
.card:hover{border-color:rgba(232,200,122,.38)}
.card>h2:first-child,.card>h3:first-child{margin-top:0}
h2{font-size:1.22em;margin:6px 0 14px}
h3{font-size:1.05em;margin:6px 0 10px;color:var(--gold)}
.row{display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:14px;margin:14px 0}
.row>.card{margin:0;animation:rise .24s var(--ease) both}
.row>.card:nth-child(2){animation-delay:.04s}.row>.card:nth-child(3){animation-delay:.08s}
.row>.card:nth-child(4){animation-delay:.12s}.row>.card:nth-child(n+5){animation-delay:.16s}
.row>.card:hover{transform:translateY(-4px);
  box-shadow:0 24px 48px rgba(0,0,0,.45),0 0 0 1px rgba(232,200,122,.22),inset 0 1px 0 rgba(255,244,214,.1)}
.row>form,.row>a{display:block}
.row>form>button,.row>a>button{width:100%;height:100%}
.stat{position:relative;overflow:hidden}
.stat::before{content:"";position:absolute;top:0;inset-inline:0;height:3px;
  background:linear-gradient(90deg,transparent,var(--gold),transparent);
  transform:scaleX(.35);opacity:.75;transition:transform .45s var(--ease),opacity .45s}
.stat:hover::before{transform:scaleX(1);opacity:1}
.stat strong,.row>.card>strong{display:block;font-size:2.15em;line-height:1.2;font-weight:800;
  background:linear-gradient(160deg,#f6e3ae,var(--gold-deep));
  -webkit-background-clip:text;background-clip:text;color:transparent;
  font-variant-numeric:tabular-nums}
.stat span{color:var(--cream-dim)}
.muted{color:var(--muted)}
.ar{direction:rtl;text-align:right;font-size:1.15em;line-height:1.9}
.pill{display:inline-block;padding:3px 12px;border-radius:999px;font-size:.8em;font-weight:700;
  background:rgba(198,158,74,.16);border:1px solid rgba(232,200,122,.35);color:var(--gold);
  vertical-align:middle}
.ok,.err{padding:14px 16px;border-radius:14px;margin:14px 0;;border:1px solid rgba(46,158,116,.65)}
.err{background:rgba(140,40,30,.34);border:1px solid rgba(224,110,90,.6)}
.flash{animation:rise .22s var(--ease) both}
.switch{display:flex;align-items:center;justify-content:space-between;gap:14px;
  padding:13px 2px;border-bottom:1px solid var(--line-soft);transition:background .25s}
.switch:hover{background:rgba(255,244,214,.03)}
.switch:last-child{border-bottom:0}
code{background:rgba(0,0,0,.35);border:1px solid var(--line-soft);border-radius:8px;
  padding:2px 8px;font-size:.9em;direction:ltr;unicode-bidi:embed;word-break:break-all}
img{max-width:100%;border-radius:14px}
ul,ol{padding-inline-start:22px}

/* ---------- Tables ---------- */
table{width:100%;border-collapse:separate;border-spacing:0;margin:10px 0;
  background:rgba(6,28,20,.55);border:1px solid var(--line);border-radius:16px;overflow:hidden;;text-align:start;vertical-align:top;
  border-bottom:1px solid var(--line-soft);word-break:break-word}
th{background:rgba(198,158,74,.13);color:var(--gold);font-size:.86em;font-weight:800;
  letter-spacing:.03em;white-space:nowrap}
tbody tr,tr{transition:background .2s}
tr:hover td{background:rgba(255,244,214,.035)}
tr:last-child td{border-bottom:0}

/* ---------- Forms ---------- */
label{display:block;margin:14px 0 5px;color:var(--cream-dim);font-weight:600}
input,select,textarea{width:100%;min-height:50px;padding:11px 14px;font:inherit;color:var(--cream);
  background:rgba(3,18,12,.55);border:1px solid rgba(232,200,122,.28);border-radius:13px;
  transition:border-color .25s,box-shadow .25s,background .25s}
textarea{min-height:104px;resize:vertical;line-height:1.7}
select{appearance:none;-webkit-appearance:none;cursor:pointer;
  background-image:linear-gradient(45deg,transparent 50%,var(--gold) 50%),
    linear-gradient(135deg,var(--gold) 50%,transparent 50%);
  background-position:left 18px center,left 12px center;background-size:6px 6px;
  background-repeat:no-repeat;padding-inline-start:14px;padding-inline-end:36px}
select option{background:#0a2418;color:var(--cream)}
input::placeholder,textarea::placeholder{color:rgba(247,240,220,.38)}
input:hover,select:hover,textarea:hover{border-color:rgba(232,200,122,.5)}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--gold);
  background:rgba(3,18,12,.75);box-shadow:0 0 0 4px rgba(232,200,122,.16)}
input[type="checkbox"],input[type="radio"]{width:22px;height:22px;min-height:0;padding:0;
  accent-color:var(--gold-deep);cursor:pointer;vertical-align:middle;flex:none}
input[type="file"]{padding:9px 12px;cursor:pointer}
input[type="hidden"]{display:none}
button{font:inherit;font-weight:800;min-height:50px;padding:11px 20px;border:0;border-radius:13px;
  cursor:pointer;color:var(--ink);background:linear-gradient(160deg,#f0d48c,var(--gold-deep));
  box-shadow:0 10px 24px rgba(198,158,74,.26),inset 0 1px 0 rgba(255,255,255,.5);
  transition:transform .22s var(--ease),box-shadow .25s,filter .25s,background .25s}
button:hover{transform:translateY(-2px);filter:brightness(1.06);
  box-shadow:0 16px 32px rgba(198,158,74,.34),inset 0 1px 0 rgba(255,255,255,.5)}
button:active{transform:scale(.97);opacity:.88}
button:disabled{opacity:.5;cursor:not-allowed;transform:none}
button.ghost{background:rgba(20,84,66,.5);color:var(--cream);
  border:1px solid rgba(232,200,122,.35);box-shadow:none;;border-color:var(--gold)}
button.danger{background:linear-gradient(160deg,#e88a7a,#c64a3a);color:#fff;
  box-shadow:0 10px 24px rgba(198,74,58,.28)}
button.block{display:block;width:100%}
form{margin:0}
p{margin:10px 0}

/* ---------- Mobile drawer ---------- */
@media(max-width:960px){
  .wrap{margin-inline-start:0}
  .side{width:min(300px,86vw);transform:translateX(106%)}
  body.nav-open .side{transform:none;box-shadow:-24px 0 60px rgba(0,0,0,.55)}
  body.nav-open .scrim{opacity:1;pointer-events:auto}
  main{padding:18px 14px 80px}
  .topbar{padding:8px 14px;gap:10px}
  .topbar-title h1{font-size:1.12em}
}
@media(max-width:620px){
  .topbar-user-text{display:none}
  .logout-btn span{display:none}
  .logout-btn{padding:11px 14px}
  .card{padding:16px;border-radius:16px}
  .row{grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
  th,td{padding:9px;font-size:.92em}
  .stat strong,.row>.card>strong{font-size:1.8em}
}
@media(prefers-reduced-motion:reduce){
  *,*::before,*::after{animation-duration:.01ms!important;animation-delay:0ms!important;
    transition-duration:.01ms!important;scroll-behavior:auto!important}
}
@media print{
  .side,.topbar,.scrim{display:none!important}
  .wrap{margin:0}body{background:#fff;color:#000}
  .card,table{background:#fff;box-shadow:none}
}
CSS;
}
