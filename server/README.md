# Nur al-Sadaqa v12 — server (website + PHP backend)

Deploy: see **DEPLOY-STRATO.md** (owner steps, in order — rotate the
database password first). Backend/API reference: **README-backend.md**.

```
server/
  config.php         template filled with non-secret Strato values;
                     password / app_key / mail_from are placeholders
                     the owner replaces (see file header + deploy doc)
  config.sample.php  same template
  .htaccess          safety net if docroot points here instead of public/
  src/ sql/ tools/   private — never web-accessible (blocked + outside docroot)
  public/            ← point nuralsadaqa.com HERE
    index.html       public landing (calm editorial, RTL, wide + phone)
    assets/          site.css / site.js (stats + ledger, honest placeholders)
    app/             web app goes here at deploy (placeholder included)
    download/        signed APK goes here as nuralsadaqa.apk
    api/             public JSON API (health, stats, ledger, download, …)
    admin/           owner area: login + 2FA, noindex, NOT linked publicly
    robots.txt       allow-all (owner route is protected by login +
                     noindex headers/meta, not by robots.txt)
```

Public-site rules enforced in this build:

- No owner-area section, link, or text anywhere in the public files
  (verified by grep over `public/` excluding `public/admin/`).
- Stats and ledger show real aggregates only; unavailable = honest
  dash / empty state, never invented numbers.
- Discreet credit only: إعداد وتطوير: بلهاشمي محمد عبد النور
- Schema already imported by the owner — do not re-import.
- HTTPS + HSTS + security headers via `public/.htaccess`; PHP sends
  its own stricter per-response CSP for API/owner pages.
