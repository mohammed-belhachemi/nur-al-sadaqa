# Nur al-Sadaqa v12 — Deploy on Strato (owner steps, in order)

Do the steps **in this order**. Do not skip step 1.
Menu labels below are the Strato customer-area labels (English); if your
account shows German, the same items appear in German in the same places.

---

## ⚠️ Step 1 — Rotate the database password FIRST (security)

A database password was shared in chat. Treat it as compromised.
**Never send the new password in chat, email, or any document.**

1. Go to **strato.de** (or strato.com) → **Customer login** → log in.
2. Open your hosting package → **Databases** (database management).
3. Find your Nur al-Sadaqa database → open its
   **edit / change password** action.
4. Set a **brand-new, long, unique** password (use a password manager).
   Save it in your password manager only.
5. Keep it ready for step 4 — you will paste it into `config.php` yourself,
   on your own computer / in the Strato file editor, nowhere else.

> Until you finish step 4 with the new password, the site API will show
> errors. That is expected and safe. The public landing page still loads.

## Step 2 — Enable the free SSL certificate (before pointing the domain)

The included `.htaccess` forces HTTPS. If no certificate is active yet,
visitors get a browser error — so enable SSL first.

1. Customer area → your package → **Security → SSL certificates**
   (on some packages: **Domains → nuralsadaqa.com → SSL**).
2. Choose **nuralsadaqa.com** (and `www` if offered) → activate the
   **free SSL certificate** included in your package → confirm.
3. Wait until Strato shows the certificate as **active** (can take a
   while). Do not continue to step 5 until it is active.

## Step 3 — PHP version + error display

1. Customer area → your package → **PHP settings** (advanced settings).
2. Select **PHP 8.x** (newest 8.x offered) → save.
3. In the same screen, set **display_errors = Off** if the option exists.

## Step 4 — Fill in `config.php` (on your computer, before upload)

Copy `server/config.sample.php` to `server/config.php` and open it.
It contains PLACEHOLDERS ONLY (no real values ship in the package).
From Strato → **Databases**, copy your database host / name / user
into `CHANGE_ME_DB_HOST` / `CHANGE_ME_DB_NAME` / `CHANGE_ME_DB_USER`
(you read them there yourself — never send them in chat), keep
`site_url` = `https://nuralsadaqa.com/app`, then replace:

1. `'CHANGE_ME_NEW_PASSWORD'` → the **new** password from step 1.
2. `'CHANGE_ME_APP_KEY_64_HEX'` → a long random string you generate,
   e.g. `openssl rand -hex 32` in a terminal, or your password
   manager's generator (64+ characters). Never reuse the DB password.
3. `'CHANGE_ME_MAIL_FROM'` → a real mailbox on this domain
   (create it first: customer area → **Email** → create mailbox, e.g.
   `no-reply@nuralsadaqa.com`; enable SPF/DKIM there if offered).
   Or leave the placeholder for now — accounts still work, only
   verification/reset email stays off.

Never upload `config.php` into `public/`. It stays in `server/`,
next to `src/`, outside the document root.

## Step 5 — Upload the files

Upload the **contents of `server/`** into a folder in your webspace,
e.g. `/nuralsadaqa/` — using SFTP/FTP or the Strato file manager
(customer area → your package → **File manager / FTP access**;
create an FTP account there if you don't have one).

Result on the server:

```
/nuralsadaqa/
  config.php          ← filled in step 4 (private)
  config.sample.php
  .htaccess
  src/  sql/  tools/  ← private, blocked from the web
  public/             ← document root (step 6)
    index.html  assets/  robots.txt  .htaccess
    app/              ← web app (step 7)
    download/         ← APK (step 7)
    api/  admin/
```

Also upload into `public/app/` the **built web app** (replacing the
placeholder `index.html`, keeping `public/app/.htaccess`), and into
`public/download/` the signed APK named exactly **`nuralsadaqa.apk`**.

> The database schema was already imported by you and the tables exist.
> **Do NOT re-import `sql/schema.sql`** — it is kept for reference /
> disaster recovery only. Re-importing can destroy live data.

## Step 6 — Point the domain at `public/`

1. Customer area → **Domains → Domain management**.
2. **nuralsadaqa.com** → **edit / configure** → set the target /
   document-root directory to **`/nuralsadaqa/public`** → save.
3. Repeat for **www.nuralsadaqa.com** if it is listed separately
   (same target), or set `www` to redirect to the bare domain.
4. Wait a few minutes for the change to apply.

(Fallback: if your package cannot point a domain into a subfolder,
point it at `/nuralsadaqa/` instead — the root `.htaccess` then blocks
`config.php`, `src/`, `sql/`, `tools/`, `tests/`, `docs/` and serves `public/`
transparently. The subfolder option above is still preferred.)

## Step 7 — Verify (in this order)

1. `https://nuralsadaqa.com/` → landing page loads, padlock shown,
   **no link or mention of any owner area anywhere** (by design).
2. `https://nuralsadaqa.com/api/health.php` → `{"ok":true,...}`.
   If `{"ok":false}`: re-check step 4 values (especially the new
   password) and that PHP is 8.x.
3. `https://nuralsadaqa.com/app/` → the web app opens.
4. Download button on the landing page → downloads `nuralsadaqa.apk`.
5. `https://nuralsadaqa.com/config.php` and
   `https://nuralsadaqa.com/src/db.php` → **403 / 404, never file
   contents**. If either shows code, stop and fix step 6 before
   announcing the site.

## Step 8 — Owner account + 2FA (only you)

There is no default account or password. Create yours over SSH
(customer area → your package → **SSH access**, if included):

```
cd ~/nuralsadaqa
php tools/create-admin.php
```

It prompts for username / email / password (typed by you, stored
hashed). If your package has no SSH, ask Strato support how to run a
one-off PHP CLI script — **never** make `tools/` web-accessible.

Then:

1. Open `https://nuralsadaqa.com/admin/` directly in your browser
   (bookmark it; it is deliberately not linked from the public site
   and is `noindex`). Log in.
2. **مركز التحكم (Control centre) → المصادقة بخطوتين (2FA)** →
   create a new 2FA secret → add it to your authenticator app →
   confirm with the 6-digit code. From then on, login needs
   password **+** code.
3. In **الإعدادات (Settings)**: set the real `apk_version` and
   `apk_sha256` of the uploaded APK (leave empty until the signed
   release exists — never guess; the download endpoint also computes
   size/SHA-256 from the real APK file). Donations stay OFF in v17 —
   there is no donation link to set. Activate social links only after claiming the
   handles with 2FA on each platform.

## Ongoing

- Back up regularly: customer area → **Databases** → export your
  database (phpMyAdmin export), especially before any update.
- v17 update on an existing install: back up, replace files (keep your
  `config.php`), then import ONLY `sql/migration-v17.sql` once in
  phpMyAdmin. Never re-import `schema.sql` over live data.
- Updating later: replace files in `public/`, `src/`, `tools/` —
  **never overwrite your filled `config.php`**, and never re-import
  the schema over live data.
- If the DB password is ever shared again anywhere: repeat step 1
  immediately, then update `config.php` on the server only.
