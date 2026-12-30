# نور الصدقة v15 — React frontend

Real React 18 + Vite rebuild of the v14 single-file app. Animated glass
warm-dark (#0b1f1a emerald, soft gold #c9a86a), Arabic RTL first, page
transitions, staggered cards, animated countdown ring, glass nav
(desktop top ≥1024px, phone bottom; desktop topbar hidden <768px —
true single-column mobile layout, big tap targets, grouped home/More).

## Layout
- `src/data.js` — all v14 data verbatim (surahs, adhkar, learn, memorize,
  library LIB 180 items, daily, cities).
- `src/lib.js` — prayer calc, places (window.PLACES), qibla, methods,
  localStorage store with the same `nur13:` keys (upgrade-compatible).
- `src/App.jsx` / `src/pages.jsx` / `src/ui.jsx` — app (home, quran,
  adhkar, learn, studio, library, memorize, zakat, mosques, account, more).
- `src/Landing.jsx` — landing (hero with live Algiers prayer example,
  features, library showcase, steps, sadaqa band, honest stats from
  `api/stats.php`, transparency ledger from `api/ledger.php`, download, FAQ).
- `places.js` — offline countries/provinces/cities, shipped separate.
- `legacy-v14.html` — the previous single-file app, kept for rollback.

## Build (CSP + file:// safe)
`npm run build` builds both targets as classic **IIFE** bundles with
external hashed CSS/JS and relative paths — no inline script, so
`script-src 'self'` holds on the web and the Android WebView `file://`
APK works (ES modules would be CORS-blocked there).
- `dist/` → deploy to `server/public/app/` (+ `places.js`, `assets-pack/`)
- `dist-landing/` → deploy to `server/public/` (index.html + assets/)

Library images: full-size `assets-pack/<file>` on file:// (APK with the
full assets pack), thumbnails on the web. Fonts load from
`assets-pack/fonts/` (app) / `app/assets-pack/fonts/` (landing).

`npm test` — static + logic checks (no admin links, zakat below-nisab
clarity, memorize 2×2 nowrap, 114 surahs/6236 ayahs, prayer ordering).
