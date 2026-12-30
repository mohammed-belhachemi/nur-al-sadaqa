# Nur al-Sadaqa v17 — Android shell

Java WebView shell (`android/app/src/main/java/com/nuralsadaqa/app/`), no
Gradle, no ads/analytics/tracking SDKs. Bundle loads from
`file:///android_asset/index.html`, fully offline; network is HTTPS-only.

## Build (one command)

```bash
cd ~/workspace/nur-v17/app && npm run build     # frontend -> app/dist
cd ~/workspace/nur-v17/android && ./build-apk.sh
# -> android/build/nuralsadaqa-v17.1.apk  (17.1.0 / versionCode 170100)
```

Env vars (defaults fit this workspace): `ANDROID_HOME`
(`~/workspace/tools/android-sdk`), `JAVA_HOME` (JDK 17,
`~/workspace/tools/jdk17` — d8/build-tools 34; javac `--release 8`),
`FRONTEND_DIST` (`../app/dist`), `ASSETS_PACK_SRC`
(`~/workspace/nur-alsadaqa/react-app/public/assets-pack`), `EXTRA_ASSETS`
(`../extra-assets` if present, else `~/workspace/nur-v16/extra-assets` —
referenced in place, the 61MB is **not** copied into the v17 tree),
`VERSION_CODE`/`VERSION_NAME`, `OUTPUT_APK`, `CERT_COMPARE_APK`
(default v16.1 APK; `none` skips), `ALLOW_NEW_DEBUG_KEY=1` (only if you
really mean to break update continuity). Release: `./build-apk.sh release`
with `KEYSTORE` + `KEY_ALIAS` (passwords prompted, never stored).

The script stages assets under `android/build/staging-assets` (it no longer
destroys `app/src/main/assets`), then aapt2 → javac → d8 → zipalign →
apksigner (v2+v3, no v1), and verifies: signature schemes, `aapt2` badging,
zipalign, dexdump, no `debuggable=true`, no secret-looking files in the APK
listing, and signing-cert continuity vs v16.1 (mismatch = build failure).

## Signing continuity (evidence)

- v16.1 (`~/workspace/your_files/nuralsadaqa-v16.1.apk`, versionCode 160100)
  and the v17 test APK: signer cert SHA-256
  `462bd6e9151b33fde23b38c40ae94e55383ec7d66735dd4db708ca5cac6bf0d0`
  (SHA-1 `6d18d8046ca86c8c31fedcaf2ec47638519e1012`,
  DN `CN=Android Debug, O=Nur al-Sadaqa, C=DZ`, RSA 2048, v2+v3 schemes).
- Same keystore: `android/build/debug.keystore`. **Back it up privately;
  losing it = no in-place updates for sideloaded installs, ever.** The build
  now refuses to silently generate a replacement key.
- versionCode 170100 > 170000 > 160100, same package `com.nuralsadaqa.app`, same cert
  ⇒ installs over v16.1 keeping app data.

## Bridge inventory — `window.NurNative`

Frontend callers are from `app/src/lib.js` (`NATIVE.*`) + `pages.jsx`,
checked 29 Dec 2026. Every method the frontend calls is implemented; the
v16.1 "newer frontend on v15.1 shell" silent-fallback risk does not apply
to this shell (all v16 methods — copyText/notify/scheduleNotifications/
setWallpaper/openUrl/saveTextFile — are present in Java).

| Method | Frontend caller | Shell status |
|---|---|---|
| `getVersion()` / `getVersionCode()` | none yet (available) | ✅ returns `17.1.0` / `170100` (was stale 16.0.0) |
| `shareText(title,text,url)` | lib.js shareText | ✅ system chooser |
| `shareImage(dataUrl,name,text)` | lib.js shareImageDataUrl | ✅ via MediaStore gallery copy |
| `shareAsset(relPath,name,text)` | lib.js shareAsset | ✅ `assets-pack/` paths only |
| `saveImage(dataUrl,name)` | lib.js saveImageDataUrl | ✅ MediaStore `Pictures/NurAlSadaqa` (API<29: runtime WRITE) |
| `saveAsset(relPath,name)` | lib.js saveAsset | ✅ bundled asset → gallery, path-restricted |
| `saveTextFile(content,name)` | lib.js saveTextFile (backup export) | ✅ MediaStore Downloads (API<29: app external dir); MIME hardcoded JSON |
| `copyText(text)` | lib.js copyText | ✅ clipboard, 100k cap (v17) |
| `pickImage()` → `__nurPickImage` | lib.js pickImageNative | ✅ SAF picker, 12MB cap, downscale/EXIF, chunked dataURL |
| `requestPermission(name)` → `__nurPermission` | lib.js (notifications, exact_alarm) | ✅ location/notifications/exact_alarm/storage/settings; media→not_required, microphone→not_applicable (v17) |
| `permissionStatus(name)` / `hasPermission(name)` | none yet | ✅ sync status |
| `openAppSettings()` / `openExactAlarmSettings()` | none yet | ✅ settings deep links, callback on return |
| `notify(title,body)` | pages.jsx test notification | ✅ PrayerReceiver channel; title/body capped (v17) |
| `scheduleNotifications(itemsJson)` | lib.js schedulePrayerNotifications (7 days) | ✅ exact alarms (inexact fallback), persisted for boot restore, 200k+JSON validated (v17), max 60 |
| `cancelNotifications()` | lib.js | ✅ clears alarms + persisted list |
| `setWallpaper(relPath)` | lib.js setWallpaper | ✅ home+lock (API 24+), native toast; no JS callback (void) |
| `openUrl(url)` | lib.js openExternal (maps/socials) | ✅ https-only, external browser |
| `vibrate(ms)` | **new v17** — frontend still uses `navigator.vibrate` (tasbih, pages.jsx) | ✅ native, 1–1000ms cap; frontend should prefer it when present |
| `<input type=file>` | pages.jsx studio photo | ✅ `onShowFileChooser`, accept/multiple honoured |
| `navigator.geolocation` | ui.jsx place picker | ✅ trusted origins only + runtime location prompt |

Known void/no-callback methods (`saveImage`, `saveAsset`, `shareImage`,
`shareAsset`, `setWallpaper`): success/failure surfaces as a native Arabic
toast only; JS cannot confirm. Acceptable, documented — don't build UI that
claims confirmed success from the call alone.

## WebView / component audit (v17 changes marked)

- **Navigation locked (v17):** only `file:///android_asset/…` (+about/blob/
  data) loads in-WebView. Everything else opens externally, and only for
  https/http/mailto/tel/sms/geo — `intent://`, `file://`, `content://` from
  JS are dropped. Previously `nuralsadaqa.com` loaded in-WebView **with the
  NurNative bridge exposed**; a site compromise could have called the
  bridge. Now the bridge is reachable only by bundled content.
- **File access (v17):** `setAllowFileAccessFromFileURLs(false)`,
  `setAllowUniversalAccessFromFileURLs(false)` (was `true`/`false`): bundled
  pages can no longer XHR/fetch arbitrary local files (shared_prefs,
  databases). Relative script/css/img/font subresources still load.
  `setSavePassword(false)`, multiple windows off.
- **Mixed content / cleartext:** `MIXED_CONTENT_NEVER_ALLOW`,
  `usesCleartextTraffic=false`, plus **new**
  `res/xml/network_security_config.xml` (cleartext off, system trust
  anchors only — user-installed CAs not trusted). SSL errors use the
  default (cancel) — never proceeded.
- **Exported components:** `MainActivity` exported, launcher intent only —
  **no deep links** (no VIEW/BROWSABLE), so no external entry into the
  WebView. `PrayerReceiver` not exported. `BootReceiver` exported (required;
  `BOOT_COMPLETED` is a protected system-only broadcast) and re-checks the
  action. Notification tap = explicit intent.
- **Backup (v17):** `allowBackup=false` + `data_extraction_rules.xml`
  excluding everything from cloud backup and device transfer (WebView
  storage may hold account state). Trade-off: uninstall/new phone loses
  local data unless the user exported the in-app backup. In-place updates
  keep data regardless.
- **Alarms/boot:** exact `RTC_WAKEUP` when `SCHEDULE_EXACT_ALARM` granted,
  `setAndAllowWhileIdle` fallback; list persisted in SharedPreferences,
  `BootReceiver` restores after reboot. Note: alarms cover 7 days from last
  app open — if the app isn't opened for a week, reminders stop until next
  open (frontend reschedules on launch). No background polling (battery).

## Permissions (minimal + justified; Arabic-ready rationale)

Nothing sensitive is requested at launch; runtime ones are opt-in at use.

| Permission | Why | Arabic (for store/owner) |
|---|---|---|
| INTERNET, ACCESS_NETWORK_STATE | optional online content/API; app works offline | للاتصال الاختياري بالإنترنت — التطبيق يعمل دون اتصال |
| ACCESS_FINE/COARSE_LOCATION (runtime) | prayer times + Qibla for your city, only when you tap GPS | لتحديد مدينتك لأوقات الصلاة والقبلة — فقط عند طلبك |
| POST_NOTIFICATIONS (runtime, Android 13+) | prayer reminders | لتنبيهك عند دخول وقت الصلاة |
| SCHEDULE_EXACT_ALARM (settings grant, Android 12+) | reminder exactly at prayer time | لتنبيه دقيق في وقت الصلاة تماماً |
| RECEIVE_BOOT_COMPLETED | restore prayer alarms after restart | لاستعادة تنبيهات الصلاة بعد إعادة تشغيل الهاتف |
| SET_WALLPAPER | set a library wallpaper from inside the app | لتعيين خلفية من مكتبة التطبيق |
| VIBRATE | tasbih haptics | للاهتزاز الخفيف عند التسبيح |
| WRITE_EXTERNAL_STORAGE (maxSdk 28 only) | save images to gallery on Android 9 and below; Android 10+ needs none | لحفظ الصور في المعرض على أندرويد 9 وما قبله فقط |

**Removed in v17:** `READ_MEDIA_IMAGES`, `READ_MEDIA_VISUAL_USER_SELECTED`
(system photo picker needs no permission; app never reads the gallery),
`RECORD_AUDIO` (no recording feature; WebView granted no capture anyway),
`WAKE_LOCK` (unused). Re-add only together with the feature that needs it.
Play note: `SCHEDULE_EXACT_ALARM` needs a policy declaration (prayer-time
alarms = core function); dropping READ_MEDIA removes that declaration.

## Play Store / release-keystore owner path (brief)

Sideload/debug-key builds cannot go on Play as-is. Owner steps:
1. Create a **release keystore once**, store it + passwords offline in two
   places (losing it under Play App Signing is recoverable via Google;
   losing it for sideload continuity is not).
2. Play requires an **AAB**, targetSdk per current Play policy (34 may need
   bumping), Data Safety form (location/notifications as above; no data
   sold/shared, no ads), exact-alarm declaration, privacy policy URL.
3. AAB route: Android Studio import or `bundletool build-bundle` from the
   same resources/dex/assets this script stages; sign with the release key.
   Play-signed installs will have a **different cert** than the sideload
   debug builds — users switching routes must uninstall/reinstall once
   (export backup first). Decide the route before wide sideload spread.
4. Keep versionCode monotonic across both routes.

## Install-proof checklist (owner phone)

- [ ] Install v17 **over** v16.1 (no uninstall): opens, data/settings kept.
- [ ] Quran/places load offline (airplane mode); Amiri font renders
      (validates the v17 file-access hardening).
- [ ] Studio: pick photo → card → save to gallery → share; canvas export OK.
- [ ] Library: save asset, share asset, set wallpaper (home + lock).
- [ ] Copy text, share text, open maps/social link (opens browser, not in-app).
- [ ] Enable notifications + exact alarm; test notification; wait for a
      real prayer alarm; reboot phone → next alarm still fires.
- [ ] GPS place pick prompts once, works; deny path is graceful.
- [ ] Backup export lands in Downloads; tasbih vibrates.
- [ ] Back button: in-app back, double-press exits.

## UNVERIFIED

Real-device install/upgrade, alarms, boot restore, wallpaper, picker,
geolocation prompt, font/canvas after `AllowFileAccessFromFileURLs=false`,
and target-blank social links opening externally — all need the owner's
phone (checklist above). Test APK in `proof/android-build.txt` was built
with the previous (v16) frontend bundle because `app/dist` did not exist
and the frontend lane was mid-edit; **rebuild at integration** with the
final dist (one command above) and re-check size/sha256.
