# Reproducible Build — بناء قابل لإعادة الإنتاج

Goal: anyone can check that the shipped APK really comes from this
source. Honest status first: **not fully reproducible yet** — the gaps
below are the work list, in order. Do not claim "reproducible" in the
README until a clean-machine build matches a published hash.

## Pinned toolchain (change only deliberately, update CI + this file together)

| Piece | Pin | Why |
|---|---|---|
| Node.js | 20 LTS | CI + lockfile generation |
| JDK | 17 (Temurin) | d8 in build-tools 34 breaks on JDK 21 class files; javac uses `--release 8` |
| Android build-tools | 34.0.0 | aapt2/d8/zipalign/apksigner |
| Android platform | android-34 (minSdk 24, targetSdk 34) | manifest |
| React / ReactDOM | per `app/package-lock.json` (^18.3.1 range) | lockfile is truth |
| Vite / plugin-react | per lockfile (^5.4.0 / ^4.3.1) | lockfile is truth |
| PHP | 8.2 (lint in CI; server runtime per host) | `php -l` gate |

## Frontend

```bash
cd app
npm ci          # exact lockfile install — NEVER npm install for releases
npm test
npm run build   # BUILD_TARGET=app + landing, then fix-dist.mjs
```

**Gap 1 — `package-lock.json` does not exist yet** (v17.5 tree has only
`package.json`). Before publishing: `cd app && npm install
--package-lock-only` once on Node 20, review the resolved versions,
commit the lockfile, and from then on `npm ci` everywhere (CI already
does). Any dependency bump = its own commit with the lockfile diff.

## Android shell (no Gradle)

```bash
cd android
export ANDROID_HOME=/path/to/android-sdk
export JAVA_HOME=/path/to/jdk17
./build-apk.sh            # development build
./build-apk.sh release    # owner only: KEYSTORE + KEY_ALIAS env, passwords prompted, never stored
```

Pipeline: `aapt2 compile/link → javac → d8 → zipalign → apksigner`.
The three Java files (`MainActivity`, `PrayerReceiver`, `BootReceiver`)
have no external libraries, so this part is deterministic modulo
timestamps/zip ordering — normalise with `SOURCE_DATE_EPOCH` and sorted
zip entries if/when bit-for-bit comparison is attempted.

## Assets (the 155 MB problem)

**Gap 2 — bulk media is not in this repo** (by design: rights + size).
Until the manifest exists, a from-source build proves the shell +
frontend, not the full shipped APK. Plan:

1. Rights audit per asset folder (wallpapers, share-cards, sounds,
   fonts…). Anything unclear is excluded or replaced — see NOTICE.
2. Publish cleared assets in a separate `nuralsadaqa-assets` repo (or
   Git LFS), with `assets-manifest.json`: relative path, byte size,
   SHA-256 for every file, sorted by path.
3. `build-apk.sh` gains a fetch/verify step: download the pinned
   assets release, verify every hash against the manifest, fail loudly
   on mismatch. No silent substitution.
4. Regenerate the manifest in the same commit as any asset change;
   CI verifies the manifest format and that referenced hashes parse.

Manifest sketch:

```json
{
  "version": "17.6.0",
  "generated": "2026-..-..",
  "files": [
    {"path": "wallpapers/example.jpg", "bytes": 123456, "sha256": "…"}
  ]
}
```

## CI proof

`.github/workflows/ci.yml` on every push/PR: gitleaks, `npm ci` +
tests + frontend build, `php -l` on all server PHP, then an unsigned
APK build on the pinned toolchain, uploaded as an artifact with its
SHA-256. CI never holds the release keystore.

## F-Droid metadata sketch (later, after release signing is fixed)

F-Droid's reproducible-build check compares their build of a tagged
source release with the developer-signed APK. Prerequisites: proper
release keystore (not debug), tagged releases, assets fetchable with
hashes (above), no proprietary dependencies (already true).

```yaml
# metadata/com.nuralsadaqa.app.yml — sketch only, validate against
# F-Droid's current schema before submitting.
Categories: [Religion, Internet]
License: AGPL-3.0-or-later
AuthorName: بلهاشمي محمد عبد النور
SourceCode: https://github.com/mohammed-belhachemi/nur-al-sadaqa
IssueTracker: https://github.com/mohammed-belhachemi/nur-al-sadaqa/issues
AutoName: نور الصدقة
Summary: Quran, prayer times and adhkar — free, no ads, offline
Description: |-
  Arabic-first Quran (Tanzil Uthmani text, unaltered), prayer times
  and Qibla computed on-device, adhkar and memorisation. No ads, no
  trackers, guest mode complete; optional account syncs progress to
  nuralsadaqa.com only.
Builds:
  - versionName: 17.6.0
    versionCode: 176000
    commit: v17.6.0
    subdir: app
    gradle: false   # custom build-apk.sh — needs F-Droid build recipe work
```

Expect real work adapting the no-Gradle build to F-Droid's builders;
do not submit until a local clean build + hash comparison passes.
