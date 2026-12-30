package com.nuralsadaqa.app;

import android.app.Activity;
import android.app.AlarmManager;
import android.content.ActivityNotFoundException;
import android.content.ContentValues;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Matrix;
import android.media.ExifInterface;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.provider.MediaStore;
import android.provider.OpenableColumns;
import android.provider.Settings;
import android.util.Base64;
import android.view.View;
import android.webkit.ConsoleMessage;
import android.webkit.GeolocationPermissions;
import android.webkit.JavascriptInterface;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.util.ArrayList;
import java.util.List;

/**
 * Nur al-Sadaqa native shell (v17.6.0, versionCode 170600).
 * Loads the bundled Arabic-first PWA from assets (fully offline-capable);
 * remote content (Quran text from licensed sources, API) loads over HTTPS
 * only when the user is online. No ads, no tracking SDKs, no analytics.
 * Battery: WebView timers pause with the activity; nothing polls in background.
 *
 * JS bridge contract (window.NurNative) — see README-ANDROID.md for the
 * full table. v8 additions:
 *   pickImage()                  -> window.__nurPickImage(dataUrl, error, metaJson)
 *   requestPermission(name)      -> window.__nurPermission(name, granted, status)
 *   permissionStatus(name)       -> "granted"|"denied"|"not_required"|"unknown"|"not_applicable"
 *   openAppSettings() / openExactAlarmSettings()
 *   shareText(title, text, url)  -> boolean
 * Plus <input type="file" accept="image/*"> via onShowFileChooser and
 * navigator.geolocation via onGeolocationPermissionsShowPrompt.
 */
public class MainActivity extends Activity {
    private static final int REQ_PICK_IMAGE = 42;  // NurNative.pickImage()
    private static final int REQ_FILE_CHOOSER = 43;// <input type=file>
    private static final int REQ_PERMISSION = 44;  // NurNative.requestPermission(name)
    private static final int REQ_GEOLOCATION = 45;// navigator.geolocation prompt
    private static final int REQ_EXACT_ALARM = 46; // exact-alarm settings screen
    private static final int REQ_APP_SETTINGS = 47;// app-details settings screen

    private static final long MAX_PICK_BYTES = 12L * 1024 * 1024; // hard read cap ~12MB
    private static final long REENCODE_ABOVE_BYTES = 3L * 1024 * 1024;
    private static final int MAX_PICK_DIMENSION = 2048;           // downscale ceiling (px, longest side)
    private static final int JS_CHUNK_CHARS = 200_000;            // dataURL chunk size into WebView

    private WebView webView;
    private long lastBackPress = 0;

    private volatile boolean pickInFlight = false;
    private ValueCallback<Uri[]> filePathCallback = null;
    private String pendingPermissionName = null;   // canonical name awaiting onRequestPermissionsResult
    private GeolocationPermissions.Callback pendingGeoCallback = null;
    private String pendingGeoOrigin = null;

    private final NurNative nurNative = new NurNative();

    // ------------------------------------------------------------------ JS eval helpers

    /** Evaluate JS on the UI thread. Callbacks are always guarded in the snippet. */
    private void evalJs(final String js) {
        runOnUiThread(() -> {
            if (webView != null) webView.evaluateJavascript(js, null);
        });
    }

    private void firePickImage(String dataUrl, String error, String metaJson) {
        if (dataUrl == null || dataUrl.length() <= JS_CHUNK_CHARS) {
            evalJs("if(window.__nurPickImage)window.__nurPickImage("
                    + (dataUrl == null ? "null" : JSONObject.quote(dataUrl)) + ","
                    + (error == null ? "null" : JSONObject.quote(error)) + ","
                    + (metaJson == null ? "null" : JSONObject.quote(metaJson)) + ");");
            return;
        }
        // Large dataURL: stream it in chunks into a native-owned buffer, then
        // hand the assembled string to __nurPickImage exactly once. The page
        // only ever implements __nurPickImage; chunking is invisible to it.
        // Chunks are chained via ValueCallback so ordering is guaranteed.
        runOnUiThread(() -> {
            if (webView == null) return;
            webView.evaluateJavascript("window.__nurPickBuf='';",
                    v -> sendPickChunk(dataUrl, 0, metaJson));
        });
    }

    private void sendPickChunk(final String dataUrl, final int offset, final String metaJson) {
        if (webView == null) return;
        if (offset >= dataUrl.length()) {
            webView.evaluateJavascript(
                    "(function(){var d=window.__nurPickBuf||'';window.__nurPickBuf='';"
                            + "if(window.__nurPickImage)window.__nurPickImage(d,null,"
                            + (metaJson == null ? "null" : JSONObject.quote(metaJson)) + ");})();",
                    null);
            return;
        }
        int end = Math.min(offset + JS_CHUNK_CHARS, dataUrl.length());
        // dataURL alphabet is [A-Za-z0-9+/=;:,.] — safe inside a quoted literal,
        // but quote properly anyway.
        String chunk = dataUrl.substring(offset, end);
        webView.evaluateJavascript("window.__nurPickBuf+=" + JSONObject.quote(chunk) + ";",
                v -> sendPickChunk(dataUrl, end, metaJson));
    }

    private void firePermission(String name, boolean granted, String status) {
        evalJs("if(window.__nurPermission)window.__nurPermission("
                + JSONObject.quote(name == null ? "" : name) + "," + granted + ","
                + JSONObject.quote(status) + ");");
    }

    // ------------------------------------------------------------------ permissions core

    /** Canonical permission names: location, notifications, media, microphone,
     *  exact_alarm, storage, settings. Aliases accepted; null = unknown. */
    private String normalizePermission(String name) {
        if (name == null) return null;
        String n = name.trim().toLowerCase().replace('-', '_').replace(' ', '_');
        switch (n) {
            case "location": case "fine_location": case "coarse_location": case "gps":
                return "location";
            case "notifications": case "notification": case "notify":
                return "notifications";
            case "media": case "images": case "image": case "photos": case "photo":
            case "media_images": case "read_media_images":
                return "media";
            case "microphone": case "mic": case "audio": case "record_audio":
                return "microphone";
            case "exact_alarm": case "alarm": case "alarms": case "schedule_exact_alarm":
                return "exact_alarm";
            case "storage": case "write_storage": case "save":
                return "storage";
            case "settings": case "app_settings":
                return "settings";
            default:
                return null;
        }
    }

    private boolean hasPerm(String perm) {
        return checkSelfPermission(perm) == PackageManager.PERMISSION_GRANTED;
    }

    private boolean canScheduleExactAlarms() {
        if (Build.VERSION.SDK_INT < 31) return true;
        AlarmManager am = (AlarmManager) getSystemService(Context.ALARM_SERVICE);
        return am != null && am.canScheduleExactAlarms();
    }

    /** Synchronous status: granted | denied | not_required | unknown | not_applicable.
     *  "denied_permanent" is only reported in the __nurPermission callback after
     *  an actual prompt (it cannot be distinguished from "never asked" here). */
    private String permissionStatusInternal(String canonical) {
        if (canonical == null) return "unknown";
        switch (canonical) {
            case "location":
                // v17.6 coarse only (ACCESS_FINE_LOCATION removed).
                return hasPerm(android.Manifest.permission.ACCESS_COARSE_LOCATION)
                        ? "granted" : "denied";
            case "notifications":
                if (Build.VERSION.SDK_INT < 33) return "not_required";
                return hasPerm(android.Manifest.permission.POST_NOTIFICATIONS) ? "granted" : "denied";
            case "media":
                // v17: READ_MEDIA_IMAGES removed from the manifest — the system
                // photo picker / SAF (pickImage, <input type=file>) need no
                // permission and the app never reads the gallery directly.
                return "not_required";
            case "microphone":
                // v17: RECORD_AUDIO removed — no getUserMedia/recording feature
                // ships (and WebChromeClient grants no capture permission).
                // Re-add permission + onPermissionRequest together if it ships.
                return "not_applicable";
            case "exact_alarm":
                if (Build.VERSION.SDK_INT < 31) return "not_required";
                return canScheduleExactAlarms() ? "granted" : "denied";
            case "storage":
                // v17.6: WRITE_EXTERNAL_STORAGE removed. API 29+ saves
                // via MediaStore; older Android uses app-specific
                // external folders — neither needs a permission.
                return "not_required";
            case "settings":
                return "not_applicable";
            default:
                return "unknown";
        }
    }

    private String[] runtimePermsFor(String canonical) {
        switch (canonical) {
            case "location":
                return new String[]{android.Manifest.permission.ACCESS_COARSE_LOCATION};
            case "notifications":
                return new String[]{android.Manifest.permission.POST_NOTIFICATIONS};
            case "media":
            case "microphone":
                return new String[0]; // not declared in v17 manifest (see above)
            case "storage":
                return new String[0]; // not declared in v17.6 manifest (see above)
            default:
                return new String[0];
        }
    }

    private boolean permissionBusy() {
        return pendingPermissionName != null || pendingGeoCallback != null;
    }

    private void openExactAlarmSettingsInternal() {
        try {
            if (Build.VERSION.SDK_INT >= 31) {
                Intent i = new Intent(Settings.ACTION_REQUEST_SCHEDULE_EXACT_ALARM,
                        Uri.parse("package:" + getPackageName()));
                startActivityForResult(i, REQ_EXACT_ALARM);
                return;
            }
        } catch (Exception e) {
            android.util.Log.w("NurAlSadaqa", "exact alarm settings", e);
        }
        openAppSettingsInternal();
    }

    private void openAppSettingsInternal() {
        try {
            Intent i = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                    Uri.parse("package:" + getPackageName()));
            startActivityForResult(i, REQ_APP_SETTINGS);
        } catch (Exception e) {
            android.util.Log.w("NurAlSadaqa", "app settings", e);
            firePermission("settings", false, "unavailable");
        }
    }

    // ------------------------------------------------------------------ image picking

    private void launchPickImage() {
        Intent get = new Intent(Intent.ACTION_GET_CONTENT);
        get.setType("image/*");
        get.addCategory(Intent.CATEGORY_OPENABLE);
        get.putExtra(Intent.EXTRA_MIME_TYPES, new String[]{"image/*"});
        get.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        try {
            startActivityForResult(Intent.createChooser(get, "اختر صورة"), REQ_PICK_IMAGE);
            return;
        } catch (ActivityNotFoundException e) {
            // Fall through to ACTION_PICK (gallery) below.
        }
        try {
            Intent pick = new Intent(Intent.ACTION_PICK,
                    MediaStore.Images.Media.EXTERNAL_CONTENT_URI);
            pick.setType("image/*");
            startActivityForResult(pick, REQ_PICK_IMAGE);
        } catch (Exception e) {
            pickInFlight = false;
            firePickImage(null, "no_picker", null);
        }
    }

    /** Read + (if needed) downscale the picked image off the UI thread, then
     *  deliver a dataURL via __nurPickImage. Original bytes are returned
     *  untouched when already small (<=3MB, <=2048px, upright) so PNG/GIF
     *  fidelity is preserved; otherwise re-encoded (JPEG q85, or PNG when the
     *  source has alpha) at max 2048px on the longest side, EXIF-rotated. */
    private void processPickedImage(final Uri uri) {
        new Thread(() -> {
            try {
                String mime = getContentResolver().getType(uri);
                String name = null;
                try (Cursor c = getContentResolver().query(uri,
                        new String[]{OpenableColumns.DISPLAY_NAME}, null, null, null)) {
                    if (c != null && c.moveToFirst()) name = c.getString(0);
                } catch (Exception ignored) {}
                if (mime == null) mime = mimeFromName(name);
                if (mime == null || !mime.startsWith("image/")) {
                    firePickImage(null, "not_image", null);
                    return;
                }

                byte[] bytes;
                try (InputStream in = getContentResolver().openInputStream(uri)) {
                    if (in == null) throw new Exception("openInputStream null");
                    ByteArrayOutputStream out = new ByteArrayOutputStream();
                    byte[] buf = new byte[65536];
                    long total = 0;
                    int n;
                    while ((n = in.read(buf)) > 0) {
                        total += n;
                        if (total > MAX_PICK_BYTES) {
                            firePickImage(null, "too_large", null);
                            return;
                        }
                        out.write(buf, 0, n);
                    }
                    bytes = out.toByteArray();
                }
                if (bytes.length == 0) {
                    firePickImage(null, "read_failed", null);
                    return;
                }

                BitmapFactory.Options bounds = new BitmapFactory.Options();
                bounds.inJustDecodeBounds = true;
                BitmapFactory.decodeByteArray(bytes, 0, bytes.length, bounds);
                int srcW = bounds.outWidth, srcH = bounds.outHeight;
                if (srcW <= 0 || srcH <= 0) {
                    firePickImage(null, "decode_failed", null);
                    return;
                }

                int orientation = ExifInterface.ORIENTATION_NORMAL;
                try (InputStream exifIn = getContentResolver().openInputStream(uri)) {
                    if (exifIn != null) {
                        orientation = new ExifInterface(exifIn).getAttributeInt(
                                ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_NORMAL);
                    }
                } catch (Exception ignored) {}

                boolean downscaled = false;
                String outMime = mime;
                int outW = srcW, outH = srcH;
                byte[] outBytes = bytes;

                boolean needsReencode = Math.max(srcW, srcH) > MAX_PICK_DIMENSION
                        || bytes.length > REENCODE_ABOVE_BYTES
                        || orientation != ExifInterface.ORIENTATION_NORMAL;
                if (needsReencode) {
                    Bitmap bmp = decodeSampled(bytes, srcW, srcH);
                    if (bmp == null) {
                        firePickImage(null, "decode_failed", null);
                        return;
                    }
                    bmp = applyExifOrientation(bmp, orientation);
                    bmp = scaleToMax(bmp, MAX_PICK_DIMENSION);
                    boolean keepPng = "image/png".equals(mime) && bmp.hasAlpha();
                    ByteArrayOutputStream enc = new ByteArrayOutputStream();
                    if (keepPng) {
                        bmp.compress(Bitmap.CompressFormat.PNG, 100, enc);
                        outMime = "image/png";
                    } else {
                        Bitmap flat = bmp;
                        if (bmp.hasAlpha()) { // JPEG has no alpha: flatten on white
                            flat = Bitmap.createBitmap(bmp.getWidth(), bmp.getHeight(),
                                    Bitmap.Config.ARGB_8888);
                            Canvas canvas = new Canvas(flat);
                            canvas.drawColor(Color.WHITE);
                            canvas.drawBitmap(bmp, 0, 0, null);
                        }
                        flat.compress(Bitmap.CompressFormat.JPEG, 85, enc);
                        outMime = "image/jpeg";
                        if (flat != bmp) flat.recycle();
                    }
                    outW = bmp.getWidth();
                    outH = bmp.getHeight();
                    bmp.recycle();
                    outBytes = enc.toByteArray();
                    downscaled = true;
                }

                JSONObject meta = new JSONObject();
                meta.put("mime", outMime);
                meta.put("bytes", outBytes.length);
                meta.put("originalBytes", bytes.length);
                meta.put("width", outW);
                meta.put("height", outH);
                meta.put("downscaled", downscaled);
                if (name != null) meta.put("name", name);

                String dataUrl = "data:" + outMime + ";base64,"
                        + Base64.encodeToString(outBytes, Base64.NO_WRAP);
                firePickImage(dataUrl, null, meta.toString());
            } catch (OutOfMemoryError e) {
                android.util.Log.e("NurAlSadaqa", "pickImage OOM", e);
                firePickImage(null, "decode_failed", null);
            } catch (Exception e) {
                android.util.Log.e("NurAlSadaqa", "pickImage", e);
                firePickImage(null, "read_failed", null);
            } finally {
                pickInFlight = false;
            }
        }, "nur-pick-image").start();
    }

    private Bitmap decodeSampled(byte[] bytes, int srcW, int srcH) {
        int sample = 1;
        while (Math.max(srcW, srcH) / (sample * 2) >= MAX_PICK_DIMENSION) sample *= 2;
        BitmapFactory.Options o = new BitmapFactory.Options();
        o.inSampleSize = sample;
        return BitmapFactory.decodeByteArray(bytes, 0, bytes.length, o);
    }

    private Bitmap scaleToMax(Bitmap bmp, int maxDim) {
        int w = bmp.getWidth(), h = bmp.getHeight();
        int longest = Math.max(w, h);
        if (longest <= maxDim) return bmp;
        float ratio = (float) maxDim / longest;
        Bitmap scaled = Bitmap.createScaledBitmap(bmp,
                Math.max(1, Math.round(w * ratio)),
                Math.max(1, Math.round(h * ratio)), true);
        if (scaled != bmp) bmp.recycle();
        return scaled;
    }

    private Bitmap applyExifOrientation(Bitmap bmp, int orientation) {
        Matrix m = new Matrix();
        switch (orientation) {
            case ExifInterface.ORIENTATION_ROTATE_90: m.postRotate(90); break;
            case ExifInterface.ORIENTATION_ROTATE_180: m.postRotate(180); break;
            case ExifInterface.ORIENTATION_ROTATE_270: m.postRotate(270); break;
            case ExifInterface.ORIENTATION_FLIP_HORIZONTAL: m.postScale(-1, 1); break;
            case ExifInterface.ORIENTATION_FLIP_VERTICAL: m.postScale(1, -1); break;
            case ExifInterface.ORIENTATION_TRANSPOSE:
                m.postRotate(90); m.postScale(-1, 1); break;
            case ExifInterface.ORIENTATION_TRANSVERSE:
                m.postRotate(270); m.postScale(-1, 1); break;
            default:
                return bmp;
        }
        try {
            Bitmap rotated = Bitmap.createBitmap(bmp, 0, 0, bmp.getWidth(), bmp.getHeight(), m, true);
            if (rotated != bmp) bmp.recycle();
            return rotated;
        } catch (OutOfMemoryError e) {
            return bmp;
        }
    }

    private String mimeFromName(String name) {
        if (name == null) return null;
        String n = name.toLowerCase();
        if (n.endsWith(".jpg") || n.endsWith(".jpeg")) return "image/jpeg";
        if (n.endsWith(".png")) return "image/png";
        if (n.endsWith(".webp")) return "image/webp";
        if (n.endsWith(".gif")) return "image/gif";
        if (n.endsWith(".heic") || n.endsWith(".heif")) return "image/heic";
        return null;
    }

    // ------------------------------------------------------------------ JS bridge

    /** JS bridge: window.NurNative.*
     *  Android 10+ (API 29): MediaStore saves need NO permission.
     *  Android 9 and below: app-specific external folder, no permission. */
    public class NurNative {
        private byte[] decode(String dataUrl) {
            if (dataUrl == null || dataUrl.length() > 24_000_000)
                throw new IllegalArgumentException("image too large");
            String b64 = dataUrl.contains(",") ? dataUrl.substring(dataUrl.indexOf(',') + 1) : dataUrl;
            return Base64.decode(b64, Base64.DEFAULT);
        }

        /** v7 offline library: copy a bundled asset straight to the gallery.
         *  Path is restricted to assets-pack/ so the bridge can never read
         *  arbitrary files. No base64 round-trip, no canvas taint issues. */
        private byte[] readAsset(String relPath) throws Exception {
            if (relPath == null || !relPath.startsWith("assets-pack/")
                    || relPath.contains("..")) throw new IllegalArgumentException("bad path");
            try (InputStream in = getAssets().open(relPath);
                 ByteArrayOutputStream out = new ByteArrayOutputStream()) {
                byte[] buf = new byte[65536]; int n;
                while ((n = in.read(buf)) > 0) out.write(buf, 0, n);
                return out.toByteArray();
            }
        }

        @JavascriptInterface
        public String getVersion() { return "17.6.0"; }

        @JavascriptInterface
        public int getVersionCode() { return 170600; }


        // ---- v16: clipboard, notifications, wallpaper -----------------------
        @JavascriptInterface
        public boolean copyText(final String text) {
            if (text == null || text.isEmpty() || text.length() > 100_000) return false;
            runOnUiThread(() -> {
                android.content.ClipboardManager cm = (android.content.ClipboardManager)
                        getSystemService(Context.CLIPBOARD_SERVICE);
                if (cm != null) cm.setPrimaryClip(
                        android.content.ClipData.newPlainText("نور الصدقة", text));
            });
            return true;
        }

        /** Haptics (v17). Frontend currently uses navigator.vibrate (tasbih);
         *  this is the reliable native path — ms capped 1..1000, pattern via
         *  repeated calls. Needs VIBRATE (normal permission, no prompt). */
        @JavascriptInterface
        public boolean vibrate(int ms) {
            try {
                android.os.Vibrator v = (android.os.Vibrator)
                        getSystemService(Context.VIBRATOR_SERVICE);
                if (v == null || !v.hasVibrator()) return false;
                int dur = Math.max(1, Math.min(1000, ms));
                if (Build.VERSION.SDK_INT >= 26) {
                    v.vibrate(android.os.VibrationEffect.createOneShot(
                            dur, android.os.VibrationEffect.DEFAULT_AMPLITUDE));
                } else {
                    v.vibrate(dur);
                }
                return true;
            } catch (Exception e) {
                return false;
            }
        }

        @JavascriptInterface
        public boolean notify(String title, String body) {
            PrayerReceiver.showNotification(MainActivity.this,
                    title == null ? "نور الصدقة" : title.substring(0, Math.min(120, title.length())),
                    body == null ? "" : body.substring(0, Math.min(500, body.length())),
                    (int) (System.currentTimeMillis() % 100000));
            return true;
        }

        /** itemsJson: [{"at":epochMillis,"title":"...","body":"..."}] — 7 days
         *  of prayer alarms. Stored so BootReceiver can restore after reboot. */
        @JavascriptInterface
        public boolean scheduleNotifications(String itemsJson) {
            if (itemsJson == null || itemsJson.length() > 200_000) return false;
            try {
                new org.json.JSONArray(itemsJson); // validate before persisting
                getSharedPreferences("nur", MODE_PRIVATE).edit()
                        .putString("prayer_alarms", itemsJson).apply();
                return PrayerReceiver.scheduleAll(MainActivity.this, itemsJson);
            } catch (Exception e) {
                android.util.Log.e("NurAlSadaqa", "scheduleNotifications", e);
                return false;
            }
        }

        @JavascriptInterface
        public void cancelNotifications() {
            getSharedPreferences("nur", MODE_PRIVATE).edit()
                    .remove("prayer_alarms").apply();
            PrayerReceiver.cancelAll(MainActivity.this);
        }

        @JavascriptInterface
        public void setWallpaper(String relPath) {
            new Thread(() -> {
                try {
                    byte[] bytes = readAsset(relPath);
                    android.graphics.Bitmap bmp = BitmapFactory.decodeByteArray(bytes, 0, bytes.length);
                    android.app.WallpaperManager wm = android.app.WallpaperManager.getInstance(MainActivity.this);
                    if (Build.VERSION.SDK_INT >= 24) {
                        wm.setBitmap(bmp, null, true,
                                android.app.WallpaperManager.FLAG_SYSTEM
                                        | android.app.WallpaperManager.FLAG_LOCK);
                    } else {
                        wm.setBitmap(bmp);
                    }
                    runOnUiThread(() -> Toast.makeText(MainActivity.this,
                            "تم تعيين الخلفية ✓", Toast.LENGTH_LONG).show());
                } catch (Exception e) {
                    android.util.Log.e("NurAlSadaqa", "setWallpaper", e);
                    runOnUiThread(() -> Toast.makeText(MainActivity.this,
                            "تعذر تعيين الخلفية — احفظها من المعرض", Toast.LENGTH_SHORT).show());
                }
            }).start();
        }

        // ---- v8: image picker -------------------------------------------------
        /** Open the system image picker (ACTION_GET_CONTENT image/*, fallback
         *  ACTION_PICK). Returns true if the picker was launched; the result
         *  always arrives via window.__nurPickImage(dataUrl, error, metaJson):
         *  success -> (dataUrl, null, metaJson); failure -> (null, code, null)
         *  with code in cancelled|busy|too_large|not_image|read_failed|
         *  decode_failed|no_picker. Read cap ~12MB; images >3MB or >2048px
         *  (or EXIF-rotated) are downscaled/re-encoded before delivery. */
        @JavascriptInterface
        public boolean pickImage() {
            synchronized (MainActivity.this) {
                if (pickInFlight) {
                    firePickImage(null, "busy", null);
                    return false;
                }
                pickInFlight = true;
            }
            runOnUiThread(() -> launchPickImage());
            return true;
        }

        // ---- v8: permissions --------------------------------------------------
        /** Synchronous status check. name: location|notifications|media|
         *  microphone|exact_alarm|storage|settings (+ aliases).
         *  Returns granted|denied|not_required|unknown|not_applicable. */
        @JavascriptInterface
        public String permissionStatus(String name) {
            return permissionStatusInternal(normalizePermission(name));
        }

        @JavascriptInterface
        public boolean hasPermission(String name) {
            String s = permissionStatus(name);
            return "granted".equals(s) || "not_required".equals(s);
        }

        /** Request a permission. Returns immediately:
         *  "granted" (already / not_required — callback still fired),
         *  "requested" (system prompt showing), "settings" (settings screen
         *  opened: exact_alarm / settings), "busy", or "unknown".
         *  Final result always via window.__nurPermission(name, granted, status)
         *  with status granted|denied|denied_permanent|not_required|busy|
         *  unknown|returned|unavailable. For exact_alarm/settings the callback
         *  fires when the user returns from the settings screen. */
        @JavascriptInterface
        public String requestPermission(final String name) {
            final String canonical = normalizePermission(name);
            if (canonical == null) {
                firePermission(name, false, "unknown");
                return "unknown";
            }
            if ("settings".equals(canonical)) {
                runOnUiThread(() -> openAppSettingsInternal());
                return "settings";
            }
            String status = permissionStatusInternal(canonical);
            if ("not_applicable".equals(status)) {
                firePermission(canonical, false, status);
                return "unknown";
            }
            if ("granted".equals(status) || "not_required".equals(status)) {
                firePermission(canonical, true, status);
                return "granted";
            }
            if ("exact_alarm".equals(canonical)) {
                runOnUiThread(() -> openExactAlarmSettingsInternal());
                return "settings";
            }
            synchronized (MainActivity.this) {
                if (permissionBusy()) {
                    firePermission(canonical, false, "busy");
                    return "busy";
                }
                pendingPermissionName = canonical;
            }
            final String[] perms = runtimePermsFor(canonical);
            runOnUiThread(() -> requestPermissions(perms, REQ_PERMISSION));
            return "requested";
        }

        /** Deep link to this app's system settings page (for denied_permanent).
         *  On return, __nurPermission("settings", false, "returned") fires so
         *  the page can re-check permissionStatus(...). */
        @JavascriptInterface
        public boolean openAppSettings() {
            runOnUiThread(() -> openAppSettingsInternal());
            return true;
        }

        /** Deep link to the exact-alarm permission screen (API 31+; app
         *  settings on older versions). On return,
         *  __nurPermission("exact_alarm", granted, status) fires. */
        @JavascriptInterface
        public boolean openExactAlarmSettings() {
            runOnUiThread(() -> openExactAlarmSettingsInternal());
            return true;
        }

        // ---- v8: share text ---------------------------------------------------
        /** System share sheet for plain text. Any argument may be null/empty;
         *  url (if given) is appended to text on its own line, title becomes
         *  the subject/chooser title. Returns false only if there is nothing to
         *  share; chooser failures surface as a native toast. */
        @JavascriptInterface
        public boolean shareText(String title, String text, String url) {
            String t = text == null ? "" : text.trim();
            if (t.length() > 4000) t = t.substring(0, 4000);
            String u = url == null ? "" : url.trim();
            String body = u.isEmpty() ? t : (t.isEmpty() ? u : t + "\n" + u);
            if (body.isEmpty()) return false;
            String subj = title == null ? "" : title.trim();
            if (subj.length() > 120) subj = subj.substring(0, 120);
            final String subject = subj;
            final String shareBody = body;
            runOnUiThread(() -> {
                try {
                    Intent i = new Intent(Intent.ACTION_SEND);
                    i.setType("text/plain");
                    if (!subject.isEmpty()) {
                        i.putExtra(Intent.EXTRA_SUBJECT, subject);
                        i.putExtra(Intent.EXTRA_TITLE, subject);
                    }
                    i.putExtra(Intent.EXTRA_TEXT, shareBody);
                    startActivity(Intent.createChooser(i,
                            subject.isEmpty() ? "مشاركة" : subject));
                } catch (Exception e) {
                    android.util.Log.e("NurAlSadaqa", "shareText", e);
                    Toast.makeText(MainActivity.this, "تعذرت المشاركة", Toast.LENGTH_SHORT).show();
                }
            });
            return true;
        }


        // ---- v9: open external URL + save text file (backup export) ----------
        /** Open an https URL in the browser/app. Only https, no file/intent
         *  schemes — share links (wa.me, t.me, facebook, x) and socials. */
        @JavascriptInterface
        public boolean openUrl(String url) {
            if (url == null || !url.startsWith("https://") || url.length() > 4096) return false;
            runOnUiThread(() -> {
                try {
                    Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
                    startActivity(i);
                } catch (Exception e) {
                    android.util.Log.e("NurAlSadaqa", "openUrl", e);
                    Toast.makeText(MainActivity.this, "تعذر فتح الرابط", Toast.LENGTH_SHORT).show();
                }
            });
            return true;
        }

        /** Save a text file (account backup JSON) to Downloads.
         *  API 29+: MediaStore Downloads, no permission. Older: app-specific
         *  external dir (no permission) — path toasted to the user. */
        @JavascriptInterface
        public boolean saveTextFile(String content, String name) {
            if (content == null || content.length() > 10_000_000) return false;
            final String safe = safeName(name == null ? "nur-alsadaqa-backup.json" : name);
            runOnUiThread(() -> {
                try {
                    byte[] bytes = content.getBytes("UTF-8");
                    if (Build.VERSION.SDK_INT >= 29) {
                        ContentValues v = new ContentValues();
                        v.put(MediaStore.Downloads.DISPLAY_NAME, safe);
                        v.put(MediaStore.Downloads.MIME_TYPE, "application/json");
                        v.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS + "/NurAlSadaqa");
                        v.put(MediaStore.Downloads.IS_PENDING, 1);
                        Uri uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, v);
                        if (uri == null) throw new Exception("Downloads insert failed");
                        try (OutputStream out = getContentResolver().openOutputStream(uri)) { out.write(bytes); }
                        v.clear(); v.put(MediaStore.Downloads.IS_PENDING, 0);
                        getContentResolver().update(uri, v, null, null);
                    } else {
                        java.io.File dir = getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS);
                        if (dir == null) throw new Exception("no external dir");
                        try (java.io.FileOutputStream out = new java.io.FileOutputStream(new java.io.File(dir, safe))) { out.write(bytes); }
                    }
                    Toast.makeText(MainActivity.this, "تم حفظ النسخة الاحتياطية في التنزيلات ✓", Toast.LENGTH_LONG).show();
                } catch (Exception e) {
                    android.util.Log.e("NurAlSadaqa", "saveTextFile", e);
                    Toast.makeText(MainActivity.this, "تعذر حفظ النسخة الاحتياطية", Toast.LENGTH_SHORT).show();
                }
            });
            return true;
        }

        // ---- existing: save / share image & bundled asset ---------------------
        @JavascriptInterface
        public void saveAsset(String relPath, String name) {
            runOnUiThread(() -> doSaveAsset(relPath, name));
        }

        private void doSaveAsset(String relPath, String name) {
            try {
                saveToGallery(readAsset(relPath), name);
                Toast.makeText(MainActivity.this, "تم حفظها في المعرض ✓", Toast.LENGTH_SHORT).show();
            } catch (Exception e) {
                android.util.Log.e("NurAlSadaqa", "saveAsset", e);
                Toast.makeText(MainActivity.this, "تعذر حفظ الملف", Toast.LENGTH_SHORT).show();
            }
        }

        @JavascriptInterface
        public void shareAsset(String relPath, String name, String text) {
            runOnUiThread(() -> {
                try {
                    Uri uri = saveToGallery(readAsset(relPath), name);
                    if (Build.VERSION.SDK_INT < 29) {
                        // file:// sharing is blocked pre-29 without a
                        // FileProvider; the image is saved instead.
                        Toast.makeText(MainActivity.this,
                            "حُفظت الصورة في ملفات التطبيق — شاركها من تطبيق الملفات",
                            Toast.LENGTH_LONG).show();
                        return;
                    }
                    Intent i = new Intent(Intent.ACTION_SEND);
                    i.setType(mimeFor(name));
                    i.putExtra(Intent.EXTRA_STREAM, uri);
                    i.putExtra(Intent.EXTRA_TEXT, capText(text));
                    i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                    startActivity(Intent.createChooser(i, "مشاركة"));
                } catch (Exception e) {
                    android.util.Log.e("NurAlSadaqa", "shareAsset", e);
                    Toast.makeText(MainActivity.this, "تعذرت المشاركة", Toast.LENGTH_SHORT).show();
                }
            });
        }

        private String capText(String text) {
            if (text == null) return "";
            return text.length() > 4000 ? text.substring(0, 4000) : text;
        }

        private String safeName(String name) {
            String n = name == null ? "nur-alsadaqa.png" : name;
            n = n.replaceAll("[^A-Za-z0-9._-]", "_");
            if (n.isEmpty() || n.replace(".", "").isEmpty()) n = "nur-alsadaqa.png";
            if (n.startsWith(".")) n = "nur-" + n;
            return n.length() > 120 ? n.substring(n.length() - 120) : n;
        }

        private String mimeFor(String name) {
            String n = name == null ? "" : name.toLowerCase();
            if (n.endsWith(".jpg") || n.endsWith(".jpeg")) return "image/jpeg";
            if (n.endsWith(".wav")) return "audio/wav";
            if (n.endsWith(".mp3")) return "audio/mpeg";
            return "image/png";
        }

        private Uri saveToGallery(byte[] bytes, String name) throws Exception {
            name = safeName(name);
            if (Build.VERSION.SDK_INT < 29) {
                // No WRITE_EXTERNAL_STORAGE in v17.6: shared-gallery
                // MediaStore inserts need it pre-29, so save into the
                // app-specific external Pictures folder instead (no
                // permission; visible via Files > Android/data/...).
                // Sharing such a file:// Uri is not possible without a
                // FileProvider, so share callers fall back to saving.
                java.io.File dir = new java.io.File(
                        getExternalFilesDir(Environment.DIRECTORY_PICTURES), "NurAlSadaqa");
                if (!dir.exists() && !dir.mkdirs()) throw new Exception("no pictures dir");
                java.io.File out = new java.io.File(dir, name);
                try (java.io.FileOutputStream fos = new java.io.FileOutputStream(out)) {
                    fos.write(bytes);
                }
                return Uri.fromFile(out);
            }
            ContentValues v = new ContentValues();
            v.put(MediaStore.Images.Media.DISPLAY_NAME, name);
            v.put(MediaStore.Images.Media.MIME_TYPE, mimeFor(name));
            if (Build.VERSION.SDK_INT >= 29) {
                v.put(MediaStore.Images.Media.RELATIVE_PATH, Environment.DIRECTORY_PICTURES + "/NurAlSadaqa");
                v.put(MediaStore.Images.Media.IS_PENDING, 1);
            }
            Uri uri = getContentResolver().insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, v);
            if (uri == null) throw new Exception("MediaStore insert failed");
            try (OutputStream out = getContentResolver().openOutputStream(uri)) {
                out.write(bytes);
            }
            if (Build.VERSION.SDK_INT >= 29) {
                v.clear(); v.put(MediaStore.Images.Media.IS_PENDING, 0);
                getContentResolver().update(uri, v, null, null);
            }
            return uri;
        }

        @JavascriptInterface
        public void saveImage(String dataUrl, String name) {
            runOnUiThread(() -> doSave(dataUrl, name));
        }

        private void doSave(String dataUrl, String name) {
            try {
                saveToGallery(decode(dataUrl), name);
                Toast.makeText(MainActivity.this, "تم حفظ الصورة في المعرض ✓", Toast.LENGTH_SHORT).show();
            } catch (Exception e) {
                android.util.Log.e("NurAlSadaqa", "saveImage", e);
                Toast.makeText(MainActivity.this, "تعذر حفظ الصورة", Toast.LENGTH_SHORT).show();
            }
        }

        @JavascriptInterface
        public void shareImage(String dataUrl, String name, String text) {
            runOnUiThread(() -> {
                try {
                    Uri uri = saveToGallery(decode(dataUrl), name);
                    if (Build.VERSION.SDK_INT < 29) {
                        Toast.makeText(MainActivity.this,
                            "حُفظت الصورة في ملفات التطبيق — شاركها من تطبيق الملفات",
                            Toast.LENGTH_LONG).show();
                        return;
                    }
                    Intent i = new Intent(Intent.ACTION_SEND);
                    i.setType(mimeFor(name));
                    i.putExtra(Intent.EXTRA_STREAM, uri);
                    i.putExtra(Intent.EXTRA_TEXT, capText(text));
                    i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                    startActivity(Intent.createChooser(i, "مشاركة"));
                } catch (Exception e) {
                    android.util.Log.e("NurAlSadaqa", "shareImage", e);
                    Toast.makeText(MainActivity.this, "تعذرت المشاركة", Toast.LENGTH_SHORT).show();
                }
            });
        }
    }

    // ------------------------------------------------------------------ activity results

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        switch (requestCode) {
            case REQ_PICK_IMAGE: {
                Uri uri = (resultCode == RESULT_OK && data != null) ? data.getData() : null;
                if (uri == null) {
                    pickInFlight = false;
                    firePickImage(null, "cancelled", null);
                } else {
                    processPickedImage(uri); // clears pickInFlight when done
                }
                break;
            }
            case REQ_FILE_CHOOSER: {
                if (filePathCallback == null) break;
                Uri[] results = null;
                if (resultCode == RESULT_OK && data != null) {
                    if (data.getClipData() != null && data.getClipData().getItemCount() > 0) {
                        List<Uri> uris = new ArrayList<>();
                        for (int i = 0; i < data.getClipData().getItemCount(); i++) {
                            Uri u = data.getClipData().getItemAt(i).getUri();
                            if (u != null) uris.add(u);
                        }
                        if (!uris.isEmpty()) results = uris.toArray(new Uri[0]);
                    } else if (data.getData() != null) {
                        results = new Uri[]{data.getData()};
                    }
                }
                filePathCallback.onReceiveValue(results); // null = user cancelled
                filePathCallback = null;
                break;
            }
            case REQ_EXACT_ALARM: {
                boolean granted = canScheduleExactAlarms();
                firePermission("exact_alarm", granted, granted ? "granted" : "denied");
                break;
            }
            case REQ_APP_SETTINGS: {
                firePermission("settings", false, "returned");
                break;
            }
            default:
                break;
        }
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] perms, int[] results) {
        super.onRequestPermissionsResult(code, perms, results);
        if (code == REQ_PERMISSION && pendingPermissionName != null) {
            String name = pendingPermissionName;
            pendingPermissionName = null;
            boolean granted = "granted".equals(permissionStatusInternal(name))
                    || "not_required".equals(permissionStatusInternal(name));
            String status;
            if (granted) {
                status = "granted";
            } else {
                // Denied with no rationale left = "don't ask again" / permanently
                // denied: the page should offer openAppSettings() instead of re-asking.
                boolean permanent = perms.length > 0;
                for (String p : perms) {
                    if (shouldShowRequestPermissionRationale(p)) { permanent = false; break; }
                }
                status = permanent ? "denied_permanent" : "denied";
            }
            firePermission(name, granted, status);
            return;
        }
        if (code == REQ_GEOLOCATION && pendingGeoCallback != null) {
            boolean granted = hasPerm(android.Manifest.permission.ACCESS_COARSE_LOCATION);
            GeolocationPermissions.Callback cb = pendingGeoCallback;
            String origin = pendingGeoOrigin;
            pendingGeoCallback = null;
            pendingGeoOrigin = null;
            // retain=false: native permission is re-checked on every request.
            cb.invoke(origin, granted, false);
        }
    }

    // ------------------------------------------------------------------ lifecycle / WebView

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        webView = new WebView(this);
        webView.setBackgroundColor(0xFF07201C);
        webView.setLayerType(View.LAYER_TYPE_HARDWARE, null);
        setContentView(webView);

        WebSettings s = webView.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setAllowFileAccess(true); // file:///android_asset bundle only (navigation locked below)
        // v17 hardening: file:// pages may NOT XHR/fetch other local files
        // (shared_prefs, databases) and never get universal (cross-origin) access.
        // Relative <script>/<link>/<img>/@font-face subresources still load.
        // UNVERIFIED on device: bundled-font + canvas export after this change.
        try { s.setAllowFileAccessFromFileURLs(false); s.setAllowUniversalAccessFromFileURLs(false); } catch (Exception ignored) {}
        s.setSavePassword(false);
        s.setSupportMultipleWindows(false);
        // Needed so <input type=file> can read the content:// URI the picker returns.
        s.setAllowContentAccess(true);
        s.setGeolocationEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(true);
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setSupportZoom(false);
        s.setCacheMode(WebSettings.LOAD_DEFAULT);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);

        webView.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onConsoleMessage(ConsoleMessage msg) {
                android.util.Log.d("NurAlSadaqa", msg.message() + " @" + msg.sourceId() + ":" + msg.lineNumber());
                return true;
            }

            /** <input type="file" accept="image/*"> (and other accept types). */
            @Override
            public boolean onShowFileChooser(WebView view,
                                             ValueCallback<Uri[]> filePathCallbackParam,
                                             FileChooserParams params) {
                if (filePathCallback != null) filePathCallback.onReceiveValue(null);
                filePathCallback = filePathCallbackParam;

                String[] accept = params != null ? params.getAcceptTypes() : null;
                List<String> mimes = new ArrayList<>();
                boolean wantsImage = false;
                if (accept != null) {
                    for (String a : accept) {
                        if (a == null) continue;
                        String t = a.trim().toLowerCase();
                        if (t.isEmpty()) continue;
                        if (t.startsWith("image/") || t.equals(".jpg") || t.equals(".jpeg")
                                || t.equals(".png") || t.equals(".webp") || t.equals(".gif")
                                || t.equals(".heic") || t.equals(".heif")) {
                            wantsImage = true;
                            if (t.contains("/")) mimes.add(t);
                        } else if (t.contains("/")) {
                            mimes.add(t);
                        }
                    }
                }

                Intent i = new Intent(Intent.ACTION_GET_CONTENT);
                i.addCategory(Intent.CATEGORY_OPENABLE);
                if (wantsImage && mimes.size() <= 1) {
                    i.setType("image/*");
                } else if (mimes.size() == 1) {
                    i.setType(mimes.get(0));
                } else {
                    i.setType("*/*");
                    if (!mimes.isEmpty())
                        i.putExtra(Intent.EXTRA_MIME_TYPES, mimes.toArray(new String[0]));
                }
                if (params != null
                        && params.getMode() == FileChooserParams.MODE_OPEN_MULTIPLE) {
                    i.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true);
                }
                i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                try {
                    startActivityForResult(Intent.createChooser(i, "اختر صورة"), REQ_FILE_CHOOSER);
                    return true;
                } catch (ActivityNotFoundException e) {
                    filePathCallback = null;
                    return false; // WebView cancels the input itself
                }
            }

            /** navigator.geolocation: only the bundled app (file://) and
             *  nuralsadaqa.com may ask; the Android runtime permission is the
             *  actual gate (system prompt on first use). */
            @Override
            public void onGeolocationPermissionsShowPrompt(
                    String origin, GeolocationPermissions.Callback callback) {
                if (!isTrustedOrigin(origin)) {
                    callback.invoke(origin, false, false);
                    return;
                }
                if (hasPerm(android.Manifest.permission.ACCESS_COARSE_LOCATION)) {
                    callback.invoke(origin, true, false);
                    return;
                }
                synchronized (MainActivity.this) {
                    if (permissionBusy()) {
                        callback.invoke(origin, false, false);
                        return;
                    }
                    pendingGeoCallback = callback;
                    pendingGeoOrigin = origin;
                }
                // Coarse only: WebView geolocation then returns an
                // approximate fix, and JS snaps it to the nearest city.
                requestPermissions(new String[]{
                        android.Manifest.permission.ACCESS_COARSE_LOCATION}, REQ_GEOLOCATION);
            }

            @Override
            public void onGeolocationPermissionsHidePrompt() {
                synchronized (MainActivity.this) {
                    if (pendingGeoCallback != null) {
                        pendingGeoCallback.invoke(pendingGeoOrigin, false, false);
                        pendingGeoCallback = null;
                        pendingGeoOrigin = null;
                    }
                }
            }
        });

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame() && request.getUrl() != null
                        && "file".equals(request.getUrl().getScheme())) {
                    view.loadDataWithBaseURL(null,
                      "<html dir=rtl lang=ar><body style='background:#07201c;color:#f7f0dc;font-family:serif;text-align:center;padding:40px'>"
                      + "<h1>نور الصدقة</h1><p>حدث خطأ في التحميل. أغلق التطبيق وافتحه من جديد.</p></body></html>",
                      "text/html", "UTF-8", null);
                }
            }
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri url = request.getUrl();
                String scheme = url.getScheme();
                // v17: ONLY the bundled assets may load in-WebView, so the
                // NurNative bridge is never exposed to a remote page (not even
                // nuralsadaqa.com — a site compromise must not reach the bridge).
                if ("file".equals(scheme)
                        && url.toString().startsWith("file:///android_asset/")) return false;
                if ("about".equals(scheme) || "blob".equals(scheme) || "data".equals(scheme))
                    return false;
                // External hand-off for an allowlist of schemes only. Never
                // ACTION_VIEW an intent://, file:// or content:// URL from JS.
                if ("https".equals(scheme) || "http".equals(scheme)
                        || "mailto".equals(scheme) || "tel".equals(scheme)
                        || "sms".equals(scheme) || "geo".equals(scheme)) {
                    try {
                        startActivity(new Intent(Intent.ACTION_VIEW, url));
                    } catch (Exception e) {
                        Toast.makeText(MainActivity.this, url.toString(), Toast.LENGTH_SHORT).show();
                    }
                }
                return true; // blocked schemes are dropped silently
            }
        });

        webView.addJavascriptInterface(nurNative, "NurNative");
        if (savedInstanceState != null) {
            webView.restoreState(savedInstanceState);
        } else {
            webView.loadUrl("file:///android_asset/index.html");
        }
    }

    private boolean isTrustedOrigin(String origin) {
        if (origin == null) return false;
        if (origin.startsWith("file://")) return true;
        try {
            Uri u = Uri.parse(origin);
            String host = u.getHost();
            return "https".equals(u.getScheme()) && host != null
                    && (host.equals("nuralsadaqa.com") || host.endsWith(".nuralsadaqa.com"));
        } catch (Exception e) {
            return false;
        }
    }

    @Override
    protected void onSaveInstanceState(Bundle outState) {
        super.onSaveInstanceState(outState);
        webView.saveState(outState);
    }

    @Override
    protected void onPause() {
        webView.onPause();
        webView.pauseTimers();
        super.onPause();
    }

    @Override
    protected void onResume() {
        super.onResume();
        webView.onResume();
        webView.resumeTimers();
    }

    @Override
    protected void onDestroy() {
        if (filePathCallback != null) {
            filePathCallback.onReceiveValue(null);
            filePathCallback = null;
        }
        synchronized (this) {
            if (pendingGeoCallback != null) {
                pendingGeoCallback.invoke(pendingGeoOrigin, false, false);
                pendingGeoCallback = null;
                pendingGeoOrigin = null;
            }
        }
        webView.destroy();
        super.onDestroy();
    }

    @Override
    public void onBackPressed() {
        if (webView.canGoBack()) {
            webView.goBack();
            return;
        }
        long now = System.currentTimeMillis();
        if (now - lastBackPress < 2000) {
            super.onBackPressed();
        } else {
            lastBackPress = now;
            Toast.makeText(this, "اضغط مرة أخرى للخروج", Toast.LENGTH_SHORT).show();
        }
    }
}
