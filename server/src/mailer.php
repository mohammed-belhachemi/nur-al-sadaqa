<?php
declare(strict_types=1);

// Nur al-Sadaqa — transactional mail (v17.5).
// Sends ONLY account mail: verification, password reset, welcome (after
// verification) and a minimal admin alert. No marketing, no tracking.
// Transport: authenticated SMTP to Strato (smtp.strato.de) when smtp_*
// keys are filled in config.php (SPF/DKIM/DMARC align on
// nuralsadaqa.com). Unconfigured -> PHP mail() fallback, same multipart
// message, envelope sender on our domain. Credentials come ONLY from
// config.php (owner types them in Strato editor); never logged, never
// in a message, never sent in chat. From is always @nuralsadaqa.com:
// a stale value on another domain (old wrong-domain From) is ignored.

require_once __DIR__ . '/db.php';

const MAIL_DOMAIN = 'nuralsadaqa.com';
const MAIL_DEFAULT_FROM = 'contact@nuralsadaqa.com';
const MAIL_LOGO_URL = 'https://nuralsadaqa.com/app/assets-pack/icons/icon-192-emerald-gold.png';

function mail_config(string $key, string $default = ''): string
{
    try {
        $v = app_config()[$key] ?? null;
        return is_scalar($v) ? trim((string)$v) : $default;
    } catch (Throwable $ex) {
        return $default;
    }
}

function mail_site_url(): string
{
    $configured = mail_config('site_url');
    if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL)
        && str_starts_with($configured, 'https://')) {
        return rtrim($configured, '/');
    }
    // Canonical host only — never derive links from the Host header.
    return 'https://nuralsadaqa.com/app';
}

function mail_from_address(): string
{
    $from = strtolower(mail_config('mail_from'));
    if (filter_var($from, FILTER_VALIDATE_EMAIL)
        && str_ends_with($from, '@' . MAIL_DOMAIN)) {
        return $from;
    }
    if ($from !== '' && !str_starts_with($from, 'CHANGE_ME')) {
        error_log('mail: mail_from not on ' . MAIL_DOMAIN . '; using ' . MAIL_DEFAULT_FROM);
    }
    return MAIL_DEFAULT_FROM;
}

function mail_from_name(): string
{
    $name = trim(str_replace(["\r", "\n", '<', '>'], ' ',
        mail_config('mail_from_name', 'Nur al-Sadaqa | نور الصدقة')));
    return $name !== '' ? $name : 'Nur al-Sadaqa | نور الصدقة';
}

function mail_admin_address(): string
{
    $to = strtolower(mail_config('mail_admin_to'));
    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : MAIL_DEFAULT_FROM;
}

function mail_smtp_configured(): bool
{
    $user = mail_config('smtp_user');
    $pass = mail_config('smtp_pass');
    return $user !== '' && $pass !== ''
        && !str_starts_with($user, 'CHANGE_ME')
        && !str_starts_with($pass, 'CHANGE_ME');
}

/* Copy ar/en/fr: calm, factual, no spam-trigger hype, claims true. */
function mail_strings(string $lang): array
{
    $all = [
        'ar' => [
            'dir' => 'rtl', 'align' => 'right',
            'salam' => 'السلام عليكم ورحمة الله وبركاته،',
            'about' => 'نور الصدقة تطبيق قرآن وصلاة وأذكار: المصحف كاملاً، أوقات الصلاة والقبلة، الأذكار والتسبيح — مجاني إلى الأبد، بلا إعلانات وبلا نسخة مدفوعة، صدقة جارية بإذن الله.',
            'security' => 'تنبيه أمان: لن نطلب منك أبداً كلمة المرور أو أي رمز عبر البريد أو الهاتف. لا تشارك هذا الرابط مع أي شخص.',
            'ignore' => 'إن لم تكن أنت من طلب هذا، تجاهل هذه الرسالة — لن يتغيّر شيء في حسابك.',
            'button_fallback' => 'إن لم يعمل الزر، انسخ هذا الرابط والصقه في المتصفح:',
            'contact' => 'لأي سؤال، راسلنا على', 'site' => 'الموقع',
            'credit' => 'إعداد وتطوير: بلهاشمي محمد عبد النور',
            'free_line' => 'مجاني إلى الأبد · بلا إعلانات · صدقة جارية',
            'verify_subject' => 'تأكيد بريدك الإلكتروني — نور الصدقة',
            'verify_pre' => 'رابط تأكيد حسابك في نور الصدقة، صالح 24 ساعة.',
            'verify_title' => 'أكّد بريدك الإلكتروني',
            'verify_body' => 'بارك الله فيك على إنشاء حسابك. اضغط الزر لتأكيد هذا البريد، فيُحفظ تقدّمك في القراءة والأذكار ويبقى حسابك آمناً.',
            'verify_button' => 'تأكيد البريد الإلكتروني',
            'verify_expiry' => 'الرابط صالح لمدة 24 ساعة ويُستعمل مرة واحدة.',
            'reset_subject' => 'إعادة تعيين كلمة المرور — نور الصدقة',
            'reset_pre' => 'رابط إعادة تعيين كلمة مرور نور الصدقة، صالح ساعة واحدة.',
            'reset_title' => 'إعادة تعيين كلمة المرور',
            'reset_body' => 'وصلنا طلب لإعادة تعيين كلمة مرور حسابك. اضغط الزر واختر كلمة مرور جديدة قوية لا تستعملها في مكان آخر.',
            'reset_button' => 'اختيار كلمة مرور جديدة',
            'reset_expiry' => 'الرابط صالح لمدة ساعة واحدة ويُستعمل مرة واحدة. بعد التغيير تُغلق كل الجلسات المفتوحة.',
            'welcome_subject' => 'أهلاً بك في نور الصدقة — تم تأكيد بريدك',
            'welcome_pre' => 'تم تأكيد بريدك. حسابك جاهز: قرآن، صلاة، أذكار — مجاناً وبلا إعلانات.',
            'welcome_title' => 'أهلاً بك في نور الصدقة',
            'welcome_body' => 'تم تأكيد بريدك الإلكتروني، وحسابك جاهز الآن. تقدّمك يُحفظ مع حسابك، ويمكنك استرجاعه إن غيّرت هاتفك.',
            'welcome_button' => 'فتح نور الصدقة', 'welcome_expiry' => '',
            'welcome_points' => ['المصحف كاملاً مع التفسير والتلاوة', 'أوقات الصلاة والقبلة حسب موقعك', 'الأذكار والتسبيح وبطاقات للمشاركة'],
        ],
        'en' => [
            'dir' => 'ltr', 'align' => 'left',
            'salam' => 'Assalamu alaikum wa rahmatullah,',
            'about' => 'Nur al-Sadaqa is a Quran, prayer and adhkar app: the full Mushaf, prayer times and qibla, adhkar and tasbih — free forever, with no ads and no paid tier, as sadaqa jariya, in sha Allah.',
            'security' => 'Security note: we will never ask for your password or any code by email or phone. Do not share this link with anyone.',
            'ignore' => 'If you did not request this, ignore this message — nothing in your account will change.',
            'button_fallback' => 'If the button does not work, copy and paste this link into your browser:',
            'contact' => 'Questions? Write to us at', 'site' => 'Website',
            'credit' => 'Prepared and developed by Belhachemi Mohamed Abd Ennour',
            'free_line' => 'Free forever · No ads · Sadaqa jariya',
            'verify_subject' => 'Confirm your email — Nur al-Sadaqa',
            'verify_pre' => 'Your Nur al-Sadaqa confirmation link, valid for 24 hours.',
            'verify_title' => 'Confirm your email address',
            'verify_body' => 'May Allah bless you for creating your account. Tap the button to confirm this email, so your reading and adhkar progress is saved and your account stays secure.',
            'verify_button' => 'Confirm my email',
            'verify_expiry' => 'This link is valid for 24 hours and can be used once.',
            'reset_subject' => 'Reset your password — Nur al-Sadaqa',
            'reset_pre' => 'Your Nur al-Sadaqa password-reset link, valid for 1 hour.',
            'reset_title' => 'Reset your password',
            'reset_body' => 'We received a request to reset your account password. Tap the button and choose a new, strong password you do not use anywhere else.',
            'reset_button' => 'Choose a new password',
            'reset_expiry' => 'This link is valid for 1 hour and can be used once. Changing your password signs out every open session.',
            'welcome_subject' => 'Welcome to Nur al-Sadaqa — email confirmed',
            'welcome_pre' => 'Your email is confirmed. Your account is ready: Quran, prayer, adhkar — free, no ads.',
            'welcome_title' => 'Welcome to Nur al-Sadaqa',
            'welcome_body' => 'Your email address is confirmed and your account is ready. Your progress is saved with your account, so you can recover it if you change phones.',
            'welcome_button' => 'Open Nur al-Sadaqa', 'welcome_expiry' => '',
            'welcome_points' => ['The full Mushaf with tafsir and recitation', 'Prayer times and qibla for your location', 'Adhkar, tasbih and shareable cards'],
        ],
        'fr' => [
            'dir' => 'ltr', 'align' => 'left',
            'salam' => 'Assalamu alaikum wa rahmatullah,',
            'about' => "Nur al-Sadaqa est une application Coran, prière et adhkar : le Mushaf complet, les horaires de prière et la qibla, les adhkar et le tasbih — gratuite pour toujours, sans publicité et sans version payante, en sadaqa jariya, in sha Allah.",
            'security' => "Note de sécurité : nous ne vous demanderons jamais votre mot de passe ni aucun code par e-mail ou téléphone. Ne partagez pas ce lien.",
            'ignore' => "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message — rien ne changera dans votre compte.",
            'button_fallback' => 'Si le bouton ne fonctionne pas, copiez-collez ce lien dans votre navigateur :',
            'contact' => 'Une question ? Écrivez-nous à', 'site' => 'Site web',
            'credit' => 'Préparé et développé par Belhachemi Mohamed Abd Ennour',
            'free_line' => 'Gratuit pour toujours · Sans publicité · Sadaqa jariya',
            'verify_subject' => 'Confirmez votre e-mail — Nur al-Sadaqa',
            'verify_pre' => 'Votre lien de confirmation Nur al-Sadaqa, valable 24 heures.',
            'verify_title' => 'Confirmez votre adresse e-mail',
            'verify_body' => "Qu'Allah vous récompense pour la création de votre compte. Touchez le bouton pour confirmer cet e-mail : votre progression de lecture et d'adhkar sera sauvegardée et votre compte restera protégé.",
            'verify_button' => 'Confirmer mon e-mail',
            'verify_expiry' => 'Ce lien est valable 24 heures et utilisable une seule fois.',
            'reset_subject' => 'Réinitialisez votre mot de passe — Nur al-Sadaqa',
            'reset_pre' => 'Votre lien de réinitialisation Nur al-Sadaqa, valable 1 heure.',
            'reset_title' => 'Réinitialiser votre mot de passe',
            'reset_body' => "Nous avons reçu une demande de réinitialisation de votre mot de passe. Touchez le bouton et choisissez un nouveau mot de passe fort, que vous n'utilisez nulle part ailleurs.",
            'reset_button' => 'Choisir un nouveau mot de passe',
            'reset_expiry' => 'Ce lien est valable 1 heure et utilisable une seule fois. Le changement déconnecte toutes les sessions ouvertes.',
            'welcome_subject' => 'Bienvenue sur Nur al-Sadaqa — e-mail confirmé',
            'welcome_pre' => 'Votre e-mail est confirmé. Votre compte est prêt : Coran, prière, adhkar — gratuit, sans pub.',
            'welcome_title' => 'Bienvenue sur Nur al-Sadaqa',
            'welcome_body' => 'Votre adresse e-mail est confirmée et votre compte est prêt. Votre progression est sauvegardée avec votre compte, récupérable si vous changez de téléphone.',
            'welcome_button' => 'Ouvrir Nur al-Sadaqa', 'welcome_expiry' => '',
            'welcome_points' => ['Le Mushaf complet avec tafsir et récitation', 'Horaires de prière et qibla selon votre position', 'Adhkar, tasbih et cartes à partager'],
        ],
    ];
    return $all[$lang] ?? $all['ar'];
}

/** Render: verify_email|password_reset|welcome|admin_alert -> [subject,text,html] */
function mail_render(string $purpose, string $lang, string $link = '', string $extraLine = ''): array
{
    $lang = in_array($lang, ['ar', 'en', 'fr'], true) ? $lang : 'ar';
    $s = mail_strings($lang);
    $key = ['verify_email' => 'verify', 'password_reset' => 'reset', 'welcome' => 'welcome'][$purpose] ?? null;
    if ($key === null) {
        $subject = '[Nur al-Sadaqa admin] ' . ($extraLine !== '' ? $extraLine : 'Notification');
        $text = "Assalamu alaikum,\n\n" . $subject
            . "\nOpen the admin panel to review it: https://nuralsadaqa.com/admin/\n\n— Nur al-Sadaqa server\n";
        $html = mail_html_shell('en', $subject, 'Nur al-Sadaqa admin', $subject,
            'Open admin', 'https://nuralsadaqa.com/admin/', '', [], mail_strings('en'));
        return [$subject, $text, $html];
    }
    $subject = $s[$key . '_subject'];
    $points = $purpose === 'welcome' ? $s['welcome_points'] : [];
    if ($link === '') {
        $link = mail_site_url() . '/';
    }
    $lines = [$s['salam'], '', $s[$key . '_title'], '', $s[$key . '_body'], ''];
    foreach ($points as $p) {
        $lines[] = '• ' . $p;
    }
    if ($points !== []) {
        $lines[] = '';
    }
    $lines[] = $s[$key . '_button'] . ':';
    $lines[] = $link;
    $lines[] = '';
    if ($s[$key . '_expiry'] !== '') {
        $lines[] = $s[$key . '_expiry'];
    }
    $lines[] = $s['ignore'];
    $lines[] = $s['security'];
    $lines[] = '';
    $lines[] = $s['about'];
    $lines[] = '';
    $lines[] = $s['contact'] . ' ' . MAIL_DEFAULT_FROM . ' · ' . $s['site'] . ': https://nuralsadaqa.com';
    $lines[] = 'نور الصدقة — ' . $s['free_line'];
    $lines[] = $s['credit'];
    $text = implode("\n", $lines) . "\n";
    $html = mail_html_shell($lang, $s[$key . '_pre'], $s[$key . '_title'],
        $s[$key . '_body'], $s[$key . '_button'], $link, $s[$key . '_expiry'], $points, $s);
    return [$subject, $text, $html];
}

/** Table-based, inline-CSS, email-safe shell (emerald/gold). */
function mail_html_shell(string $lang, string $preheader, string $title, string $bodyText,
    string $button, string $link, string $expiry, array $points, array $s): string
{
    $dir = $s['dir'];
    $align = $s['align'];
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $pointsHtml = '';
    foreach ($points as $p) {
        $pointsHtml .= '<tr><td style="padding:4px 0;font-size:15px;line-height:1.7;color:#e8e3d5;">'
            . '<span style="color:#c9a86a;">◆</span>&nbsp; ' . $e($p) . '</td></tr>';
    }
    if ($pointsHtml !== '') {
        $pointsHtml = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:6px 0 2px;">'
            . $pointsHtml . '</table>';
    }
    $expiryHtml = $expiry !== ''
        ? '<p style="margin:14px 0 0;font-size:13px;line-height:1.7;color:#b9c4bb;">' . $e($expiry) . '</p>' : '';
    return '<!DOCTYPE html><html lang="' . $e($lang) . '" dir="' . $dir . '"><head>'
        . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="dark light"><meta name="supported-color-schemes" content="dark light">'
        . '<title>' . $e($title) . ' — نور الصدقة</title></head>'
        . '<body style="margin:0;padding:0;background:#071410;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $e($preheader)
        . str_repeat('&zwnj;&nbsp;', 30) . '</div>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:#071410;">'
        . '<tr><td align="center" style="padding:28px 12px;">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:560px;background:#0b1f1a;border:1px solid #1e3a30;border-radius:20px;">'
        . '<tr><td align="center" style="padding:30px 28px 6px;">'
        . '<img src="' . MAIL_LOGO_URL . '" width="72" height="72" alt="نور الصدقة — Nur al-Sadaqa" '
        . 'style="display:block;width:72px;height:72px;border-radius:18px;border:1px solid #c9a86a;">'
        . '<div style="margin-top:14px;font-family:Georgia,serif;font-size:26px;color:#f3ead2;">نور الصدقة</div>'
        . '<div style="margin-top:4px;font-family:Arial,Helvetica,sans-serif;font-size:12px;letter-spacing:2px;color:#c9a86a;">NUR AL-SADAQA</div>'
        . '<div style="margin-top:8px;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#b9c4bb;">' . $e($s['free_line']) . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:10px 28px 0;"><div style="height:1px;background:#c9a86a;opacity:.55;"></div></td></tr>'
        . '<tr><td dir="' . $dir . '" align="' . $align . '" style="padding:22px 28px 4px;font-family:Arial,Helvetica,sans-serif;">'
        . '<p style="margin:0 0 10px;font-size:15px;line-height:1.8;color:#e8e3d5;">' . $e($s['salam']) . '</p>'
        . '<h1 style="margin:0 0 12px;font-size:23px;line-height:1.45;color:#f3ead2;">' . $e($title) . '</h1>'
        . '<p style="margin:0;font-size:15px;line-height:1.85;color:#e8e3d5;">' . $e($bodyText) . '</p>'
        . $pointsHtml
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:24px auto 6px;"><tr>'
        . '<td align="center" bgcolor="#c9a86a" style="border-radius:999px;">'
        . '<a href="' . $e($link) . '" style="display:inline-block;padding:14px 34px;font-family:Arial,Helvetica,sans-serif;'
        . 'font-size:16px;font-weight:bold;color:#0b1f1a;text-decoration:none;border-radius:999px;">' . $e($button) . '</a>'
        . '</td></tr></table>'
        . $expiryHtml
        . '<p style="margin:14px 0 0;font-size:13px;line-height:1.7;color:#b9c4bb;">' . $e($s['button_fallback']) . '<br>'
        . '<a href="' . $e($link) . '" dir="ltr" style="color:#c9a86a;word-break:break-all;">' . $e($link) . '</a></p>'
        . '<p style="margin:16px 0 0;font-size:13px;line-height:1.7;color:#b9c4bb;">' . $e($s['ignore']) . '</p>'
        . '<p style="margin:8px 0 0;font-size:13px;line-height:1.7;color:#b9c4bb;">' . $e($s['security']) . '</p>'
        . '</td></tr>'
        . '<tr><td dir="' . $dir . '" align="' . $align . '" style="padding:18px 28px 26px;font-family:Arial,Helvetica,sans-serif;">'
        . '<div style="height:1px;background:#1e3a30;margin-bottom:16px;"></div>'
        . '<p style="margin:0;font-size:13px;line-height:1.8;color:#b9c4bb;">' . $e($s['about']) . '</p>'
        . '<p style="margin:12px 0 0;font-size:13px;line-height:1.8;color:#b9c4bb;">' . $e($s['contact']) . ' '
        . '<a href="mailto:' . MAIL_DEFAULT_FROM . '" dir="ltr" style="color:#c9a86a;">' . MAIL_DEFAULT_FROM . '</a>'
        . ' · ' . $e($s['site']) . ': <a href="https://nuralsadaqa.com" dir="ltr" style="color:#c9a86a;">nuralsadaqa.com</a></p>'
        . '<p style="margin:10px 0 0;font-size:12px;line-height:1.7;color:#8fa398;">' . $e($s['credit']) . '</p>'
        . '</td></tr></table></td></tr></table></body></html>';
}

/** @return array{0:array<int,string>,1:string} headers (no To/Subject), body */
function mail_build(string $subject, string $text, string $html): array
{
    $from = mail_from_address();
    $boundary = 'nur_' . bin2hex(random_bytes(16));
    $headers = [
        'From: =?UTF-8?B?' . base64_encode(mail_from_name()) . '?= <' . $from . '>',
        'Reply-To: ' . $from,
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . MAIL_DOMAIN . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        'Auto-Submitted: auto-generated',
    ];
    $body = "This is a multi-part message in MIME format.\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode(str_replace("\n", "\r\n", trim($text) . "\n")) . "\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($html) . "\r\n"
        . '--' . $boundary . "--\r\n";
    return [$headers, $body];
}

function smtp_read($fp): int
{
    $code = 0;
    while (($line = fgets($fp, 512)) !== false) {
        if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
            $code = (int)$m[1];
            if ($m[2] === ' ') {
                break;
            }
        }
    }
    return $code;
}

function smtp_cmd($fp, string $cmd, array $expect, string $stage): bool
{
    fwrite($fp, $cmd . "\r\n");
    $code = smtp_read($fp);
    if (!in_array($code, $expect, true)) {
        error_log("mail: SMTP {$stage} failed (code {$code})"); // never credentials
        return false;
    }
    return true;
}

/** Authenticated SMTP submission (Strato 465 SSL / 587 STARTTLS). */
function mail_smtp_send(string $to, string $rawMessage): bool
{
    $host = mail_config('smtp_host', 'smtp.strato.de');
    $port = (int)mail_config('smtp_port', '465');
    $secure = strtolower(mail_config('smtp_secure', $port === 587 ? 'starttls' : 'ssl'));
    $user = mail_config('smtp_user');
    $pass = mail_config('smtp_pass'); // config.php only; never logged
    $from = mail_from_address();
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => true, 'verify_peer_name' => true,
        'peer_name' => $host, 'SNI_enabled' => true,
    ]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if ($fp === false) {
        error_log("mail: SMTP connect failed ({$errno})");
        return false;
    }
    stream_set_timeout($fp, 15);
    try {
        if (smtp_read($fp) !== 220) {
            error_log('mail: SMTP greeting refused');
            return false;
        }
        if (!smtp_cmd($fp, 'EHLO ' . MAIL_DOMAIN, [250], 'ehlo')) {
            return false;
        }
        if ($secure === 'starttls') {
            if (!smtp_cmd($fp, 'STARTTLS', [220], 'starttls')) {
                return false;
            }
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                error_log('mail: SMTP STARTTLS handshake failed');
                return false;
            }
            if (!smtp_cmd($fp, 'EHLO ' . MAIL_DOMAIN, [250], 'ehlo-tls')) {
                return false;
            }
        }
        if (!smtp_cmd($fp, 'AUTH LOGIN', [334], 'auth')) {
            return false;
        }
        if (!smtp_cmd($fp, base64_encode($user), [334], 'auth-user')) {
            return false;
        }
        if (!smtp_cmd($fp, base64_encode($pass), [235], 'auth-pass')) {
            return false;
        }
        if (!smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250], 'mail-from')) {
            return false;
        }
        if (!smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251], 'rcpt')) {
            return false;
        }
        if (!smtp_cmd($fp, 'DATA', [354], 'data')) {
            return false;
        }
        $stuffed = preg_replace('/^\./m', '..', $rawMessage); // dot-stuffing
        fwrite($fp, $stuffed . "\r\n.\r\n");
        if (smtp_read($fp) !== 250) {
            error_log('mail: SMTP message refused after DATA');
            return false;
        }
        @fwrite($fp, "QUIT\r\n");
        return true;
    } finally {
        fclose($fp);
    }
}

/** SMTP when configured; mail() fallback only when unconfigured. */
function send_mail(string $to, string $subject, string $text, string $html): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
    [$headers, $body] = mail_build($subject, $text, $html);
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    if (mail_smtp_configured()) {
        $raw = 'To: <' . $to . ">\r\nSubject: " . $encodedSubject . "\r\n"
            . implode("\r\n", $headers) . "\r\n\r\n" . $body;
        return mail_smtp_send($to, $raw);
    }
    $ok = @mail($to, $encodedSubject, $body, implode("\r\n", $headers),
        '-f' . mail_from_address());
    if (!$ok) {
        error_log('mail: mail() refused (SMTP unconfigured; fill smtp_* in config.php)');
    }
    return $ok;
}

function send_plain_mail(string $to, string $subject, string $body): bool
{
    $s = mail_strings('ar');
    $html = mail_html_shell('ar', $subject, $subject, $body,
        $s['welcome_button'], mail_site_url() . '/', '', [], $s);
    return send_mail($to, $subject, $body, $html);
}

function send_account_token_mail(string $to, string $lang, string $purpose, string $token): bool
{
    $param = $purpose === 'password_reset' ? 'reset_token' : 'verify_token';
    $link = mail_site_url() . '/?' . $param . '=' . rawurlencode($token) . '#account';
    [$subject, $text, $html] = mail_render($purpose, $lang, $link);
    return send_mail($to, $subject, $text, $html);
}

function send_welcome_mail(string $to, string $lang): bool
{
    [$subject, $text, $html] = mail_render('welcome', $lang, mail_site_url() . '/');
    return send_mail($to, $subject, $text, $html);
}

function send_admin_alert_mail(string $what): bool
{
    [$subject, $text, $html] = mail_render('admin_alert', 'en', '', $what);
    return send_mail(mail_admin_address(), $subject, $text, $html);
}
