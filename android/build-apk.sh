#!/usr/bin/env bash
# Nur al-Sadaqa APK builder — no Gradle. aapt2 -> javac -> d8 -> zipalign -> apksigner.
#
# One command (defaults fit this workspace):
#   cd ~/workspace/nur-v17/android && ./build-apk.sh          # debug, v17
#   ./build-apk.sh release                                    # needs KEYSTORE+KEY_ALIAS
#
# Env vars (all optional except release signing):
#   ANDROID_HOME   SDK root            (default ~/workspace/tools/android-sdk)
#   JAVA_HOME      JDK 17 (d8 in build-tools 34 crashes on JDK21 class files;
#                  javac uses --release 8) (default ~/workspace/tools/jdk17)
#   FRONTEND_DIST  built frontend      (default ../app/dist; build it first:
#                  cd ../app && npm run build)
#   ASSETS_PACK_SRC offline library    (default ~/workspace/nur-alsadaqa/react-app/public/assets-pack)
#   EXTRA_ASSETS   extra wallpapers/thumbs overlay
#                  (default: ../extra-assets if present, else ~/workspace/nur-v16/extra-assets;
#                   referenced in place, NOT copied into this tree)
#   VERSION_CODE / VERSION_NAME        (default 170600 / 17.6.0)
#   OUTPUT_APK     output path         (default build/nuralsadaqa-v17.6.apk,
#                                       release: build/nuralsadaqa-v17-release.apk)
#   KEYSTORE / KEY_ALIAS               release signing (passwords prompted, never stored)
#   CERT_COMPARE_APK  debug builds verify the signer cert matches this APK
#                  (default ~/workspace/your_files/nuralsadaqa-v16.1.apk if present;
#                   set to "none" to skip). Mismatch = build failure: a different
#                   cert cannot update the installed app in place.
#   ALLOW_NEW_DEBUG_KEY=1  permit generating build/debug.keystore if missing
#                  (default: refuse — a fresh key breaks update continuity)
set -euo pipefail
MODE="${1:-debug}"
ROOT="$(cd "$(dirname "$0")" && pwd)"
APP="$ROOT/app/src/main"
OUT="$ROOT/build"
ANDROID_HOME="${ANDROID_HOME:-$HOME/workspace/tools/android-sdk}"
JAVA_HOME="${JAVA_HOME:-$HOME/workspace/tools/jdk17}"
FRONTEND_DIST="${FRONTEND_DIST:-$ROOT/../app/dist}"
ASSETS_PACK_SRC="${ASSETS_PACK_SRC:-$HOME/workspace/nur-alsadaqa/react-app/public/assets-pack}"
if [ -z "${EXTRA_ASSETS:-}" ]; then
  if [ -d "$ROOT/../extra-assets/assets-pack" ]; then EXTRA_ASSETS="$ROOT/../extra-assets";
  else EXTRA_ASSETS="$HOME/workspace/nur-v16/extra-assets"; fi
fi
VERSION_CODE="${VERSION_CODE:-170600}"
VERSION_NAME="${VERSION_NAME:-17.6.0}"
BT="$ANDROID_HOME/build-tools/34.0.0"
ANDROID_JAR="$ANDROID_HOME/platforms/android-34/android.jar"
export PATH="$JAVA_HOME/bin:$PATH"

for p in "$BT/aapt2" "$BT/d8" "$BT/zipalign" "$BT/apksigner" "$ANDROID_JAR" "$JAVA_HOME/bin/javac"; do
  [ -e "$p" ] || { echo "MISSING: $p (check ANDROID_HOME/JAVA_HOME)" >&2; exit 1; }
done
[ -f "$FRONTEND_DIST/index.html" ] || {
  echo "MISSING frontend: $FRONTEND_DIST/index.html" >&2
  echo "Build it first:  cd $ROOT/../app && npm run build" >&2; exit 1; }
[ -d "$ASSETS_PACK_SRC" ] || { echo "MISSING ASSETS_PACK_SRC: $ASSETS_PACK_SRC" >&2; exit 1; }
[ -d "$EXTRA_ASSETS/assets-pack" ] || { echo "MISSING EXTRA_ASSETS: $EXTRA_ASSETS/assets-pack" >&2; exit 1; }
echo "== Nur al-Sadaqa $VERSION_NAME ($VERSION_CODE) mode=$MODE"
echo "   dist=$FRONTEND_DIST"
echo "   assets-pack=$ASSETS_PACK_SRC"
echo "   extra-assets=$EXTRA_ASSETS (referenced in place)"

rm -rf "$OUT/gen" "$OUT/classes" "$OUT/dex" "$OUT/staging-assets"
mkdir -p "$OUT/gen" "$OUT/classes" "$OUT/dex" "$OUT/staging-assets"

# 1. Stage assets in build/ (never mutate app/src/main/assets)
cp -r "$FRONTEND_DIST/." "$OUT/staging-assets/"
rm -f "$OUT/staging-assets/sw.js"   # service workers don't run on file://
mkdir -p "$OUT/staging-assets/assets-pack"
for d in wallpapers share-cards templates cute thumbs fonts textures sounds v9 icons; do
  [ -d "$ASSETS_PACK_SRC/$d" ] || { echo "MISSING assets-pack dir: $ASSETS_PACK_SRC/$d" >&2; exit 1; }
  cp -r "$ASSETS_PACK_SRC/$d" "$OUT/staging-assets/assets-pack/"
done
cp -r "$EXTRA_ASSETS/assets-pack/wallpapers/." "$OUT/staging-assets/assets-pack/wallpapers/"
cp -r "$EXTRA_ASSETS/assets-pack/thumbs/." "$OUT/staging-assets/assets-pack/thumbs/"
echo "   staged assets: $(du -sh "$OUT/staging-assets" | cut -f1), $(find "$OUT/staging-assets" -type f | wc -l) files"

# 2. Compile + link resources
"$BT/aapt2" compile --dir "$APP/res" -o "$OUT/res.zip"
"$BT/aapt2" link -o "$OUT/unsigned.apk" -I "$ANDROID_JAR" \
  --manifest "$APP/AndroidManifest.xml" -A "$OUT/staging-assets" \
  --java "$OUT/gen" --min-sdk-version 24 --target-sdk-version 34 \
  --version-code "$VERSION_CODE" --version-name "$VERSION_NAME" "$OUT/res.zip"

# 3. Compile Java + dex
find "$APP/java" "$OUT/gen" -name '*.java' > "$OUT/sources.txt"
javac -encoding UTF-8 --release 8 -cp "$ANDROID_JAR" -d "$OUT/classes" @"$OUT/sources.txt"
# shellcheck disable=SC2046
"$BT/d8" --lib "$ANDROID_JAR" --min-api 24 --output "$OUT/dex" $(find "$OUT/classes" -name '*.class')
"$BT/dexdump" -f "$OUT/dex/classes.dex" > "$OUT/dexdump.txt" && sed -n "1,5p" "$OUT/dexdump.txt"

# 4. Add dex, align, sign (v2+v3, no v1 — minSdk 24; matches v16.1 schemes)
(cd "$OUT/dex" && zip -q "$OUT/unsigned.apk" classes.dex)
"$BT/zipalign" -f 4 "$OUT/unsigned.apk" "$OUT/aligned.apk"
"$BT/zipalign" -c -v 4 "$OUT/aligned.apk" > "$OUT/zipalign-check.txt" && tail -1 "$OUT/zipalign-check.txt"

if [ "$MODE" = "release" ]; then
  : "${KEYSTORE:?Set KEYSTORE=/secure/path/nuralsadaqa-release.keystore}"
  : "${KEY_ALIAS:?Set KEY_ALIAS}"
  APK="${OUTPUT_APK:-$OUT/nuralsadaqa-v17-release.apk}"
  "$BT/apksigner" sign --ks "$KEYSTORE" --ks-key-alias "$KEY_ALIAS" \
    --v1-signing-enabled false --v2-signing-enabled true --v3-signing-enabled true \
    --out "$APK" "$OUT/aligned.apk"
else
  KS="$OUT/debug.keystore"
  if [ ! -f "$KS" ]; then
    if [ "${ALLOW_NEW_DEBUG_KEY:-}" = "1" ]; then
      keytool -genkeypair -keystore "$KS" -storepass android -keypass android \
        -alias androiddebugkey -keyalg RSA -keysize 2048 -validity 10000 \
        -dname "CN=Android Debug,O=Nur al-Sadaqa,C=DZ" >/dev/null 2>&1
      echo "WARNING: generated a NEW debug.keystore — will NOT update existing installs" >&2
    else
      echo "MISSING $KS — refusing to generate a new signing key (breaks in-place" >&2
      echo "updates). Restore the v13-v16.1 keystore, or ALLOW_NEW_DEBUG_KEY=1." >&2
      exit 1
    fi
  fi
  APK="${OUTPUT_APK:-$OUT/nuralsadaqa-v17.6.apk}"
  "$BT/apksigner" sign --ks "$KS" --ks-pass pass:android --key-pass pass:android \
    --v1-signing-enabled false --v2-signing-enabled true --v3-signing-enabled true \
    --out "$APK" "$OUT/aligned.apk"
fi

# 5. Verify: signature schemes, badging, no secrets/debug flags, cert continuity
echo "== apksigner verify"
"$BT/apksigner" verify --verbose --print-certs "$APK"
echo "== aapt2 badging"
"$BT/aapt2" dump badging "$APK" > "$OUT/badging.txt" && sed -n "1,20p" "$OUT/badging.txt"
if "$BT/aapt2" dump xmltree "$APK" --file AndroidManifest.xml | grep -q "debuggable.*=true"; then
  echo "FAIL: android:debuggable=true in APK" >&2; exit 1
fi
echo "== secret/debug scan of APK listing"
LISTING="$(unzip -l "$APK")"
if echo "$LISTING" | grep -iE '\.(keystore|jks|pem|key|p12)$|\.env($|/)|config\.php|id_rsa|credentials' ; then
  echo "FAIL: secret-looking file inside APK (above)" >&2; exit 1
fi
echo "   clean ($(unzip -l "$APK" | awk 'END{print $2}') entries)"
if [ "$MODE" != "release" ]; then
  COMPARE="${CERT_COMPARE_APK:-$HOME/workspace/your_files/nuralsadaqa-v16.1.apk}"
  if [ "$COMPARE" != "none" ] && [ -f "$COMPARE" ]; then
    cert() { "$BT/apksigner" verify --print-certs "$1" 2>/dev/null \
      | sed -n 's/.*certificate SHA-256 digest: //p' | head -1; }
    NEW_CERT="$(cert "$APK")"; OLD_CERT="$(cert "$COMPARE")"
    echo "== cert continuity vs $COMPARE"
    echo "   new: $NEW_CERT"
    echo "   old: $OLD_CERT"
    [ "$NEW_CERT" = "$OLD_CERT" ] || { echo "FAIL: signing cert MISMATCH — cannot update in place" >&2; exit 1; }
    echo "   MATCH ✓ in-place update OK"
  fi
fi
ls -lh "$APK"
sha256sum "$APK"
echo "APK: $APK"
