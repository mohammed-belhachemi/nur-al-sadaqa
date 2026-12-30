# Nur al-Sadaqa — Android

Native shell (Java, no tracking SDKs) wrapping the bundled Arabic-first PWA.
Works offline; HTTPS only for licensed Quran text/API and nuralsadaqa.com.

## Build debug APK (install on your phone today)
```bash
export JAVA_HOME=~/workspace/tools/jdk21
export ANDROID_HOME=~/workspace/tools/android-sdk
cd android && ./build-apk.sh debug
# -> build/nuralsadaqa-debug.apk
```

## Build release APK (your signing key)
1. Create your keystore ONCE and guard it like your house keys — losing it
   means you can never update the app on Play under the same listing
   (Play App Signing mitigates this; still keep backups offline).
```bash
keytool -genkeypair -v -keystore nuralsadaqa-release.keystore \
  -alias nuralsadaqa -keyalg RSA -keysize 2048 -validity 10000
```
2. Build:
```bash
KEYSTORE=/secure/path/nuralsadaqa-release.keystore KEY_ALIAS=nuralsadaqa ./build-apk.sh release
```
Passwords are prompted by apksigner/keytool — never write them in code, chat, or zip files.

## Play Store AAB
Play requires an Android App Bundle (.aab). Easiest reliable route:
- Expo/EAS route in ../mobile (eas build --platform android --profile production), or
- Android Studio: open this folder structure as a project / use bundletool:
  `bundletool build-bundle --modules=base.zip --output=nuralsadaqa.aab`
Step-by-step owner guide: docs/OWNER-GUIDES/02-google-play-account-and-publish-step-by-step.md

## Permissions (honest list for Data Safety)
See the v8 list at the bottom of this file. Nothing sensitive is requested
at launch — location/notifications/media/microphone are runtime opt-in only.
No ads, no analytics, no tracking.

## v8.0.0 (versionCode 9) — JS bridge contract (`window.NurNative`)

Set callbacks BEFORE calling; native guards `if (window.__nurX)` so a missing
handler drops the result silently.

```js
// Image picker: ACTION_GET_CONTENT image/* (fallback ACTION_PICK).
// Returns boolean: true = picker launched, false = busy/no picker (callback still fires).
window.__nurPickImage = (dataUrl, error, metaJson) => {
  // success: dataUrl="data:image/...;base64,...", error=null,
  //          metaJson = JSON string {mime,bytes,originalBytes,width,height,downscaled,name?}
  // failure: dataUrl=null, metaJson=null,
  //          error in cancelled|busy|too_large|not_image|read_failed|decode_failed|no_picker
};
NurNative.pickImage();
// Read cap ~12MB (too_large above it). Images >3MB, >2048px on the longest
// side, or EXIF-rotated are downscaled to max 2048px and re-encoded
// (JPEG q85; PNG kept when source PNG has alpha) with EXIF rotation applied;
// smaller upright images are returned byte-for-byte. Large dataURLs are
// chunked natively (200k chars) and assembled before __nurPickImage fires
// exactly once — the page never sees chunks.

// Permissions. Canonical names: location | notifications | media |
// microphone | exact_alarm | storage | settings
// (aliases: gps, notification, images/photos, mic/audio, alarm, app_settings…).
window.__nurPermission = (name, granted, status) => {
  // status: granted|denied|denied_permanent|not_required|busy|unknown|returned|unavailable
  // denied_permanent => offer NurNative.openAppSettings(), do not re-ask.
};
NurNative.permissionStatus('location');   // sync: granted|denied|not_required|unknown|not_applicable
NurNative.hasPermission('location');      // sync boolean (granted or not_required)
NurNative.requestPermission('location');  // sync return: granted|requested|settings|busy|unknown;
                                          // final result always via __nurPermission.
                                          // exact_alarm/settings open a settings screen;
                                          // callback fires on return (settings => status "returned",
                                          // then re-check permissionStatus).
NurNative.openAppSettings();              // boolean; app-details deep link
NurNative.openExactAlarmSettings();       // boolean; exact-alarm screen (API 31+), else app settings
NurNative.getVersion();                   // "8.0.0"
NurNative.getVersionCode();               // 9

// Share plain text via system chooser. Any arg may be null/""; url is
// appended to text on its own line; title = subject/chooser title.
// Returns false when there is nothing to share.
NurNative.shareText(title, text, url);

// Pre-existing, unchanged: saveImage(dataUrl,name), shareImage(dataUrl,name,text),
// saveAsset(relPath,name), shareAsset(relPath,name,text) — assets-pack/ only.
```

Also native-handled, no bridge call needed:
- `<input type="file" accept="image/*">` opens the system picker
  (`onShowFileChooser`, honours `accept` + `multiple`; cancel = no file).
- `navigator.geolocation` works for the bundled app (`file://`) and
  `https://nuralsadaqa.com` only; first use triggers the Android location
  runtime prompt (fine+coarse). Other origins are denied silently.

### v8 permissions (honest list for Data Safety)
INTERNET, ACCESS_NETWORK_STATE, ACCESS_FINE_LOCATION, ACCESS_COARSE_LOCATION,
POST_NOTIFICATIONS, SCHEDULE_EXACT_ALARM, READ_MEDIA_IMAGES,
READ_MEDIA_VISUAL_USER_SELECTED, RECORD_AUDIO, VIBRATE, WAKE_LOCK,
WRITE_EXTERNAL_STORAGE (maxSdk 28). All sensitive ones are runtime/opt-in;
nothing is requested at launch. Note for Play: SCHEDULE_EXACT_ALARM and
READ_MEDIA_IMAGES need policy declarations (photo picker alone needs no
permission — drop READ_MEDIA_* if the declaration is a problem).
