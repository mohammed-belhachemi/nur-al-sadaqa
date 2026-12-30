# Release Checklist — قائمة إصدار

Copy this list into the release issue/PR. Every box, every release.
A skipped box is a decision to write down, not a shortcut to hide.

## Before tagging

- [ ] Version bumped consistently: `app/package.json`,
      `AndroidManifest.xml` (versionCode + versionName),
      `android/build-apk.sh` defaults, server `version.php`
- [ ] CHANGELOG entry written (Arabic first, plain words, user-visible
      changes + fixes; no internal jargon)
- [ ] README tables still true: permissions vs actual manifest,
      network endpoints vs actual code, data table vs actual schema
- [ ] PRIVACY.md and site privacy page match the release's behaviour
- [ ] Guest mode works fresh-install, offline, no account
- [ ] Prayer alarms fire (exact + inexact fallback), survive reboot
- [ ] Tests green locally: `cd app && npm ci && npm test`;
      `php -l` clean on all server PHP

## Secret & content scan (stop-sign gate)

- [ ] `gitleaks detect --source . --config .gitleaks.toml` — zero findings
- [ ] `git status` / `git diff --stat` read by a human: no `config.php`,
      `.env`, keystore, APK, DB dump, up17 tool, proof/internal docs
- [ ] Grep sweep from docs/CODE-STANDARDS.md (secrets, TODO honesty,
      stale version strings, dead endpoints)
- [ ] Anything ever pasted in a chat (passwords, tokens) rotated —
      assume pasted = compromised

## Build & sign (owner machine, offline keystore)

- [ ] Clean checkout of the tag; `npm ci` (lockfile), pinned JDK 17 +
      build-tools 34.0.0
- [ ] `./build-apk.sh release` with the release keystore (never the
      debug keystore, never committed, passwords prompted not stored)
- [ ] Install the exact release APK on a real phone; smoke test:
      first run, guest, Quran, prayer alert, share, save image
- [ ] Record: APK SHA-256 and signing-cert SHA-256 fingerprint
      (`apksigner verify --print-certs <apk>`)

## Publish

- [ ] Git tag `vX.Y.Z` pushed; GitHub Release created from the tag
- [ ] Release notes: changelog + APK SHA-256 + cert fingerprint +
      "verify before installing" line
- [ ] APK attached to the Release (never committed to the repo)
- [ ] Same hashes published on nuralsadaqa.com download page
- [ ] CI green on the tag; unsigned CI artifact hash noted for comparison
- [ ] Social post only after the above verify from a logged-out view

## After

- [ ] Watch issues for 48h; answer publicly and kindly
- [ ] Note any checklist step that hurt — fix the checklist, not memory
