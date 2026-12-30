<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/app_auth.php';

// Public app accounts (separate from owner accounts). Accounts are OPTIONAL — every
// core feature works signed out. JSON in/out, session cookie (HttpOnly,
// SameSite=Lax, Secure on HTTPS). Flow for clients:
//   GET  ?action=csrf     -> {csrf_token}   (sets the session cookie)
//   POST {action:register|login|logout|update-profile|
//         family-create|family-join|family-leave|
//         verify-email|resend-verification|forgot-password|
//         reset-password|delete-account, csrf_token, ...}
// Email verification (24 h link) and password reset (1 h link) use
// single-use tokens stored only as hashes (migration-v3.sql) and sent via
// authenticated Strato SMTP from contact@nuralsadaqa.com (mailer.php;
// PHP mail() fallback only when smtp_* config is empty). Verification is encouraged, never a lockout: every core
// feature works signed out or unverified. forgot/resend always answer
// generically so they cannot be used to enumerate registered emails.
//        (or send the token as X-CSRF-Token header)
//   GET  ?action=me       -> {user|null, csrf_token}
// Native Android (WebView file://, Origin "null", session cookie cannot
// work cross-site): POST login/register with client:"android" also
// returns {api_token, api_token_expires_at} (64-hex, shown once, 30 d
// TTL with sliding refresh on use + legacy cap, see src/app_auth.php,
// stored hashed, revocable). Send it as Authorization: Bearer <token>
// on ?action=me, progress.php and logout/delete-account; bearer
// requests need no CSRF token and the session cookie is ignored. A
// presented-but-invalid/revoked bearer on ?action=me answers 401 (no
// bearer at all still answers 200 {user:null} for the web flow).
// Errors are generic: they never reveal whether an email is registered.
api_bootstrap();
session_start_secure();

/** Bilingual error: `error` (en, stable for clients) + `error_ar`. */
function auth_error(string $en, string $ar, int $status): void
{
    json_response(['error' => $en, 'error_ar' => $ar], $status);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        $action = (string)($_GET['action'] ?? 'me');
        if ($action === 'csrf') {
            json_response(['csrf_token' => csrf_token()]);
        }
        if ($action === 'me') {
            $user = current_app_user();
            if ($user === null && app_auth_via_bearer()) {
                // A token was presented but is invalid/expired/revoked:
                // say so (401) so native can route to sign-in, instead
                // of the web flow's anonymous 200 {user:null}.
                auth_error('Session expired. Sign in again.',
                    'انتهت الجلسة. سجّل الدخول مجدداً.', 401);
            }
            json_response(array_merge([
                'user'       => $user ? app_user_public($user) : null,
                'csrf_token' => csrf_token(),
            ], api_token_expiry_fields()));
        }
        auth_error('Unknown action.', 'إجراء غير معروف.', 422);
    }

    if ($method !== 'POST') {
        auth_error('Method not allowed.', 'طريقة غير مسموحة.', 405);
    }

    $input = json_body();
    $action = input_str($input, 'action', 32);
    $isAndroidClient = input_str($input, 'client', 16) === 'android';
    // CSRF protects ambient cookie authority; two cases have none:
    //  1. Bearer requests: the token is attached explicitly (non-ambient)
    //     and current_app_user() ignores the session cookie entirely
    //     when an Authorization header is present, so there is no cookie
    //     authority for a forged request to ride. An invalid token then
    //     simply fails auth (401) on protected actions.
    //  2. Native login/register and the public forgot/resend/verify/
    //     reset actions from Origin "null" (Android WebView file://) or
    //     no Origin (non-browser): no session cookie can be held or sent
    //     (SameSite=Lax), so a cookie-bound CSRF token is impossible;
    //     credentials/tokens arrive in the body, nothing ambient is
    //     trusted, answers stay generic, and the existing rate limits +
    //     login throttling still apply. login/register additionally
    //     require client:"android" (the public actions send no flag in
    //     the shipped app). A real web Origin claiming client:"android"
    //     still needs CSRF, so the web flow is unchanged and cannot be
    //     spoofed past it.
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $nativeCredentialPost = ($origin === 'null' || $origin === '')
        && (($isAndroidClient && in_array($action, ['login', 'register'], true))
            || in_array($action, ['forgot-password', 'resend-verification',
                'verify-email', 'reset-password'], true));
    if (!app_auth_via_bearer() && !$nativeCredentialPost) {
        csrf_verify_api($input);
    }

    if ($action === 'register') {
        rate_limit_or_429('auth_register', 5, 3600);
        $regEmail = strtolower(input_str($input, 'email', 190));
        if ($regEmail !== '') {
            rate_limit_or_429('auth_register_email_' . hash('sha256', $regEmail), 3, 3600);
        }
        if (honeypot_tripped($input)) {
            json_response(['ok' => true], 201); // pretend success for bots
        }
        $email = strtolower(input_str($input, 'email', 190));
        $password = (string)($input['password'] ?? '');
        $displayName = input_str($input, 'display_name', 80) ?: input_str($input, 'name', 80);
        $lang = input_str($input, 'lang', 5) ?: 'ar';
        $mode = input_str($input, 'mode', 10) ?: 'standard';
        $errors = password_policy_errors($password, $email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        }
        if (!valid_lang($lang) || !valid_mode($mode)) {
            $errors[] = 'Invalid language or mode.';
        }
        if ($errors !== []) {
            json_response(['error' => implode(' ', $errors),
                'error_ar' => implode(' ', array_merge(password_policy_errors_ar($password, $email),
                    array_filter($errors, static fn($e) => !in_array($e, password_policy_errors($password, $email), true))))], 422);
        }
        try {
            $stmt = db()->prepare(
                'INSERT INTO app_users (email, password_hash, display_name, lang, mode)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$email, hash_password($password), $displayName, $lang, $mode]);
        } catch (PDOException $ex) {
            // Duplicate email (or any insert failure): generic, no enumeration.
            error_log('register failed: ' . $ex->getMessage());
            auth_error('Unable to register with these details. '
                . 'If you already have an account, sign in instead.',
                'تعذّر إنشاء الحساب بهذه البيانات. إن كان لديك حساب، سجّل الدخول.', 422);
        }
        $newId = (int)db()->lastInsertId();
        $mailSent = false;
        try {
            $mailSent = issue_app_token($newId, $email, $lang, 'verify_email');
        } catch (Throwable $ex) {
            // Pre-migration-v3 or mail down: the account still works.
            error_log('verification mail failed (migration-v3 run?): ' . $ex->getMessage());
        }
        app_session_establish($newId);
        $user = app_user_by_id($newId);
        $response = [
            'ok'                       => true,
            'user'                     => $user ? app_user_public($user) : null,
            'csrf_token'               => csrf_token(),
            'email_verification_sent'  => $mailSent,
            'note'                     => $mailSent
                ? 'We emailed you a verification link (valid 24 hours).'
                : 'Account created. Email verification could not be sent right now; you can resend it from your account.',
        ];
        if ($isAndroidClient) {
            // Native bearer session (shown once; only its hash is stored).
            $response += issue_api_session_token($newId);
        }
        json_response($response, 201);
    }

    if ($action === 'login') {
        $email = strtolower(input_str($input, 'email', 190));
        $password = (string)($input['password'] ?? '');
        if ($email === '' || $password === '') {
            auth_error('Enter your email and password.', 'أدخل بريدك الإلكتروني وكلمة المرور.', 422);
        }
        rate_limit_or_429('auth_login', 20, 900);
        // Reuses login_attempts throttling (5 failures / 15 min per email+IP).
        if (login_is_throttled('app:' . $email)) {
            header('Retry-After: 900');
            auth_error('Too many failed attempts. Wait 15 minutes and try again.',
                'محاولات فاشلة كثيرة. انتظر 15 دقيقة وحاول مجدداً.', 429);
        }
        $stmt = db()->prepare(
            'SELECT id, password_hash FROM app_users WHERE email = ? AND is_active = 1 LIMIT 1'
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        // Always verify (dummy hash when unknown) to avoid timing enumeration.
        $hash = $row['password_hash'] ?? dummy_password_hash();
        $ok = password_verify($password, (string)$hash) && $row !== false;
        login_record_attempt('app:' . $email, $ok);
        if (!$ok) {
            auth_error('Invalid email or password.', 'البريد الإلكتروني أو كلمة المرور غير صحيحة.', 401);
        }
        if (!password_hash_is_current((string)$row['password_hash'])) {
            $rehash = db()->prepare('UPDATE app_users SET password_hash = ? WHERE id = ?');
            $rehash->execute([hash_password($password), (int)$row['id']]);
        }
        app_session_establish((int)$row['id']);
        $upd = db()->prepare('UPDATE app_users SET last_login_at = NOW() WHERE id = ?');
        $upd->execute([(int)$row['id']]);
        $user = app_user_by_id((int)$row['id']);
        $response = [
            'ok'         => true,
            'user'       => $user ? app_user_public($user) : null,
            'csrf_token' => csrf_token(),
        ];
        if ($isAndroidClient) {
            // Native bearer session (shown once; only its hash is stored).
            $response += issue_api_session_token((int)$row['id']);
        }
        json_response($response);
    }

    if ($action === 'logout') {
        // Revoke every native bearer session for the account, whichever
        // credential (bearer or cookie) presented this logout.
        $logoutUser = current_app_user();
        if ($logoutUser !== null) {
            revoke_api_session_tokens((int)$logoutUser['id']);
        }
        if (!app_auth_via_bearer()) {
            // Bearer requests ignore the session cookie, so they must
            // not mutate whatever session happens to ride along.
            unset($_SESSION['app_user_id'], $_SESSION['app_session_version']);
            session_regenerate_id(true);
            csrf_rotate();
        }
        json_response(['ok' => true, 'csrf_token' => csrf_token()]);
    }


    // ---- Email verification / password reset (no sign-in required) ----
    if ($action === 'verify-email') {
        rate_limit_or_429('auth_verify_email', 20, 900);
        $uid = consume_app_token(input_str($input, 'token', 128), 'verify_email');
        if ($uid === null) {
            auth_error('That verification link is invalid or has expired. Request a new one from your account.',
                'رابط التأكيد غير صالح أو منتهٍ. اطلب رابطاً جديداً من حسابك.', 422);
        }
        $who = db()->prepare(
            'SELECT email, lang, email_verified_at FROM app_users WHERE id = ? AND is_active = 1'
        );
        $who->execute([$uid]);
        $whoRow = $who->fetch();
        $upd = db()->prepare(
            'UPDATE app_users SET email_verified_at = COALESCE(email_verified_at, NOW())
             WHERE id = ? AND is_active = 1'
        );
        $upd->execute([$uid]);
        audit_log(null, 'app_email_verified', 'app_user', $uid);
        // Welcome mail once, only on the first verification.
        if ($whoRow && empty($whoRow['email_verified_at'])) {
            try {
                send_welcome_mail((string)$whoRow['email'], (string)$whoRow['lang']);
            } catch (Throwable $ex) {
                error_log('welcome mail failed: ' . $ex->getMessage());
            }
        }
        json_response(['ok' => true, 'email_verified' => true]);
    }

    if ($action === 'resend-verification' || $action === 'forgot-password') {
        $isReset = $action === 'forgot-password';
        rate_limit_or_429($isReset ? 'auth_forgot' : 'auth_resend_verify', 5, 3600);
        if (honeypot_tripped($input)) {
            json_response(['ok' => true]); // pretend success for bots
        }
        $sessionUser = current_app_user();
        $email = $sessionUser && !$isReset
            ? (string)$sessionUser['email']
            : strtolower(input_str($input, 'email', 190));
        // Per-email bucket as well as per-IP, so one inbox cannot be flooded
        // from a single address; the per-account token cap below covers
        // rotating IPs.
        if ($email !== '' && !rate_limit(
            ($isReset ? 'auth_forgot_email_' : 'auth_resend_email_') . hash('sha256', $email),
            3, 3600
        )) {
            json_response(['ok' => true]); // generic: never reveal throttling per email
        }
        try {
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = db()->prepare(
                'SELECT id, lang, email_verified_at FROM app_users
                 WHERE email = ? AND is_active = 1 LIMIT 1'
            );
            $stmt->execute([$email]);
            $row = $stmt->fetch();
            $purpose = $isReset ? 'password_reset' : 'verify_email';
            if ($row && ($isReset || empty($row['email_verified_at']))) {
                // Inbox-flood cap regardless of source IP: max 3 links/hour.
                $recent = db()->prepare(
                    'SELECT COUNT(*) FROM app_user_tokens
                     WHERE app_user_id = ? AND purpose = ?
                       AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
                );
                $recent->execute([(int)$row['id'], $purpose]);
                if ((int)$recent->fetchColumn() < 3) {
                    try {
                        issue_app_token((int)$row['id'], $email, (string)$row['lang'], $purpose);
                    } catch (Throwable $ex) {
                        error_log('account token mail failed: ' . $ex->getMessage());
                    }
                }
            }
        }
        } catch (Throwable $ex) {
            // e.g. migration-v3 not run yet: still answer generically so
            // this endpoint can never reveal whether an email exists.
            error_log('forgot/resend lookup failed: ' . $ex->getMessage());
        }
        // Identical answer whether or not the email is registered.
        json_response([
            'ok' => true,
            'note' => $isReset
                ? 'If that email has an account, a password-reset link (valid 1 hour) is on its way.'
                : 'If that email needs verification, a new link (valid 24 hours) is on its way.',
            'note_ar' => $isReset
                ? 'إن كان لهذا البريد حساب، فسيصله رابط إعادة تعيين (صالح ساعة واحدة).'
                : 'إن كان هذا البريد بحاجة إلى تأكيد، فسيصله رابط جديد (صالح 24 ساعة).',
        ]);
    }

    if ($action === 'reset-password') {
        rate_limit_or_429('auth_reset_password', 10, 900);
        $password = (string)($input['new_password'] ?? $input['password'] ?? '');
        // Policy first: a weak password must not burn the single-use token.
        $errors = password_policy_errors($password);
        if ($errors !== []) {
            json_response(['error' => implode(' ', $errors),
                'error_ar' => implode(' ', password_policy_errors_ar($password))], 422);
        }
        $uid = consume_app_token(input_str($input, 'token', 128), 'password_reset');
        if ($uid === null) {
            auth_error('That reset link is invalid or has expired. Request a new one.',
                'رابط إعادة التعيين غير صالح أو منتهٍ. اطلب رابطاً جديداً.', 422);
        }
        $upd = db()->prepare(
            'UPDATE app_users SET password_hash = ?,
                email_verified_at = COALESCE(email_verified_at, NOW())
             WHERE id = ? AND is_active = 1'
        );
        $upd->execute([hash_password($password), $uid]);
        if ($upd->rowCount() === 0) {
            auth_error('That reset link is invalid or has expired. Request a new one.',
                'رابط إعادة التعيين غير صالح أو منتهٍ. اطلب رابطاً جديداً.', 422);
        }
        revoke_api_session_tokens($uid); // native bearer sessions die too
        invalidate_app_tokens($uid); // every other outstanding link dies too
        bump_app_session_version($uid); // and every signed-in session
        audit_log(null, 'app_password_reset', 'app_user', $uid);
        json_response(['ok' => true, 'note' => 'Password updated. Sign in with your new password.']);
    }

    // Everything below needs a signed-in app user.
    $user = require_app_user_api();
    $uid = (int)$user['id'];

    if ($action === 'update-profile') {
        $displayName = input_str($input, 'display_name', 80) ?: input_str($input, 'name', 80);
        $lang = input_str($input, 'lang', 5) ?: (string)$user['lang'];
        $mode = input_str($input, 'mode', 10) ?: (string)$user['mode'];
        if (!valid_lang($lang) || !valid_mode($mode)) {
            json_response(['error' => 'Invalid language or mode.'], 422);
        }
        $stmt = db()->prepare('UPDATE app_users SET display_name = ?, lang = ?, mode = ? WHERE id = ?');
        $stmt->execute([$displayName, $lang, $mode, $uid]);
        json_response(['ok' => true]);
    }

    if ($action === 'family-create') {
        rate_limit_or_429('family_create', 5, 3600);
        $name = input_str($input, 'name', 100);
        if (mb_strlen($name) < 2) {
            json_response(['error' => 'Give your family a name.'], 422);
        }
        $code = generate_family_code();
        $stmt = db()->prepare(
            'INSERT INTO families (name, join_code_hash, created_by_app_user_id) VALUES (?, ?, ?)'
        );
        $stmt->execute([$name, family_code_hash($code), $uid]);
        $familyId = (int)db()->lastInsertId();
        $upd = db()->prepare('UPDATE app_users SET family_id = ? WHERE id = ?');
        $upd->execute([$familyId, $uid]);
        // The code is returned ONCE; only its hash is stored.
        json_response(['ok' => true, 'family' => ['id' => $familyId, 'name' => $name],
                       'join_code' => $code], 201);
    }

    if ($action === 'family-join') {
        rate_limit_or_429('family_join', 10, 3600);
        $code = input_str($input, 'join_code', 32);
        if ($code === '') {
            json_response(['error' => 'Enter the family join code.'], 422);
        }
        $stmt = db()->prepare('SELECT id, name FROM families WHERE join_code_hash = ? LIMIT 1');
        $stmt->execute([family_code_hash($code)]);
        $family = $stmt->fetch();
        if (!$family) {
            json_response(['error' => 'That join code was not recognised.'], 422);
        }
        $upd = db()->prepare('UPDATE app_users SET family_id = ? WHERE id = ?');
        $upd->execute([(int)$family['id'], $uid]);
        json_response(['ok' => true, 'family' => ['id' => (int)$family['id'], 'name' => $family['name']]]);
    }

    if ($action === 'family-leave') {
        $upd = db()->prepare('UPDATE app_users SET family_id = NULL WHERE id = ?');
        $upd->execute([$uid]);
        json_response(['ok' => true]);
    }


    if ($action === 'delete-account') {
        rate_limit_or_429('auth_delete_account', 5, 3600);
        $password = (string)($input['password'] ?? '');
        if (($input['confirm_delete'] ?? false) !== true || $password === '') {
            auth_error('Confirm with your password to delete your account.',
                'أكّد بكلمة المرور لحذف حسابك.', 422);
        }
        $stmt = db()->prepare('SELECT password_hash FROM app_users WHERE id = ? LIMIT 1');
        $stmt->execute([$uid]);
        $hash = (string)($stmt->fetchColumn() ?: '');
        if ($hash === '' || !password_verify($password, $hash)) {
            auth_error('Invalid email or password.', 'البريد الإلكتروني أو كلمة المرور غير صحيحة.', 401);
        }
        revoke_api_session_tokens($uid); // bearer sessions die with the account
        anonymize_app_user($uid, 'self-service'); // also deletes all token rows
        $_SESSION = [];
        session_regenerate_id(true);
        csrf_rotate();
        json_response([
            'ok' => true,
            'csrf_token' => csrf_token(),
            'note' => 'Your account has been deleted and your personal details erased. You are welcome back as a guest any time.',
        ]);
    }

    auth_error('Unknown action.', 'إجراء غير معروف.', 422);
} catch (Throwable $ex) {
    error_log('auth api failed: ' . $ex->getMessage());
        auth_error('Server error.', 'حدث خطأ في الخادم. حاول مجدداً بعد قليل.', 500);
}
