<?php
declare(strict_types=1);

// Nur al-Sadaqa v17 — server configuration (Strato). PLACEHOLDERS ONLY:
// this sample must never contain real host/db/user/password values.
//
// ⚠️ BEFORE UPLOADING / BEFORE FIRST USE — OWNER MUST EDIT THIS FILE:
//   1. ROTATE the database password in Strato FIRST (see DEPLOY-STRATO.md
//      step 1). A password was shared in chat; treat it as compromised.
//      Set a brand-new password in Strato, then paste ONLY that new
//      password below, replacing 'CHANGE_ME_NEW_PASSWORD'.
//      Never send the new password in chat, email, or any document.
//   2. Replace 'CHANGE_ME_APP_KEY_64_HEX' with a long random string.
//      Generate one yourself, e.g. in a terminal:
//          openssl rand -hex 32
//      (or any password manager's generator, 64+ characters).
//      Never reuse the database password here. Changing app_key later
//      only resets hashed-IP rate-limit buckets — safe, but set it once.
//   3. MAIL (v17.5): the mailbox contact@nuralsadaqa.com exists in
//      Strato. In the LIVE config.php (Strato editor, by hand) set
//      mail_from to that address and fill smtp_user (same address) +
//      smtp_pass (the mailbox password, typed by you only). Leave the
//      placeholders here in the sample. If a mailbox password was ever
//      pasted in chat, ROTATE it in Strato first and type only the new
//      one. Without smtp_* the code falls back to PHP mail().
//
// This file lives OUTSIDE the public/ document root and is additionally
// blocked by .htaccess. Never commit it, never share it, never put it
// inside public/.
return [
    'db' => [
        'host'    => 'CHANGE_ME_DB_HOST',   // Strato: database host name
        'name'    => 'CHANGE_ME_DB_NAME',   // Strato: database name
        'user'    => 'CHANGE_ME_DB_USER',   // Strato: database user
        'pass'    => 'CHANGE_ME_NEW_PASSWORD',
        'charset' => 'utf8mb4',
    ],
    'app_key'  => 'CHANGE_ME_APP_KEY_64_HEX',
    'timezone' => 'Africa/Algiers',
    // Exact cross-origins allowed to call the API with cookies (CORS).
    // Same-origin always works; leave empty. NEVER use '*'.
    'allowed_origins' => [],
    // --- Mail (v17.5): From must be @nuralsadaqa.com or it is ignored.
    'mail_from'      => 'contact@nuralsadaqa.com',
    'mail_from_name' => 'Nur al-Sadaqa | نور الصدقة',
    'mail_admin_to'  => 'contact@nuralsadaqa.com',
    // Strato SMTP submission. 465 = SSL, 587 = STARTTLS.
    'smtp_host'   => 'smtp.strato.de',
    'smtp_port'   => 465,
    'smtp_secure' => 'ssl', // 'ssl' for 465, 'starttls' for 587
    'smtp_user'   => 'CHANGE_ME_SMTP_USER', // contact@nuralsadaqa.com
    'smtp_pass'   => 'CHANGE_ME_SMTP_PASS', // mailbox password: type in Strato only, never chat
    'site_url'  => 'https://nuralsadaqa.com/app',
];
