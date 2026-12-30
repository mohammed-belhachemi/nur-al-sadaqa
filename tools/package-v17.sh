#!/usr/bin/env bash
# package-v17.sh — يبني حزم نور الصدقة v17.5 / builds the v17.5 release packages.
#
# Outputs (in ~/workspace/your_files/ by default):
#   nuralsadaqa-v17.5-replace.zip    full replace package for PC/SFTP/Strato:
#                                  contents of nuralsadaqa/ (public/, src/,
#                                  sql/, tools/, .htaccess...) INCLUDING
#                                  public/download/nuralsadaqa.apk.
#   nuralsadaqa-v17.5-phone-kit.zip  up17.php + up17.js + site17.zip (small
#                                  site update, no APK, no assets-pack) +
#                                  PHONE-STEPS.txt. For phone-only deploy.
#
# Hard rules enforced here (script FAILS loudly, builds nothing, if broken):
#   - APK must exist at your_files/nuralsadaqa-v17.5.apk (never ship without).
#   - config.php / .env / keystores / node_modules / stray APKs NEVER ship.
#   - No stale version labels 8.0.0 / 16.0.0 in shipped text files
#     (changelogs excepted). Override only with NUR_ALLOW_STALE=1.
#   - Output ZIPs are verified with unzip -l before success is printed.
# Idempotent: safe to run again; outputs are rebuilt from scratch.
#
# Env overrides (used by tests/packaging_tests.py):
#   NUR_SERVER_DIR  NUR_APK_PATH  NUR_OUT_DIR  NUR_TOOLS_DIR
#   NUR_ALLOW_STALE=1   ship despite stale labels (prints a loud warning)
#   NUR_PHONE_FULL=1    phone site17.zip includes public/app/assets-pack
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SERVER_DIR="${NUR_SERVER_DIR:-$SCRIPT_DIR/../server}"
TOOLS_DIR="${NUR_TOOLS_DIR:-$SCRIPT_DIR}"
OUT_DIR="${NUR_OUT_DIR:-$HOME/workspace/your_files}"
APK_PATH="${NUR_APK_PATH:-$OUT_DIR/nuralsadaqa-v17.5.apk}"
REPLACE_ZIP="$OUT_DIR/nuralsadaqa-v17.5-replace.zip"
PHONE_ZIP="$OUT_DIR/nuralsadaqa-v17.5-phone-kit.zip"
SITE_KIT_ZIP="$OUT_DIR/nuralsadaqa-v17.5-site-kit.zip"

die() { echo "❌ PACKAGE FAILED: $*" >&2; exit 1; }

command -v zip >/dev/null   || die "zip not found"
command -v unzip >/dev/null || die "unzip not found"
[ -d "$SERVER_DIR/public" ] || die "server tree not found: $SERVER_DIR (expected public/ inside)"
[ -f "$TOOLS_DIR/up17.php" ] || die "missing $TOOLS_DIR/up17.php"
[ -f "$TOOLS_DIR/up17.js" ]  || die "missing $TOOLS_DIR/up17.js"
if [ ! -f "$APK_PATH" ]; then
  die "APK missing: $APK_PATH — build/sign the v17.5 APK first, then re-run. Refusing to ship a site whose download button serves the old app."
fi
# APK must look like an APK (ZIP magic PK\x03\x04) and not be a stub.
[ "$(head -c 2 "$APK_PATH")" = "PK" ] || die "$APK_PATH is not a ZIP/APK (bad magic)"
APK_SIZE=$(stat -c %s "$APK_PATH")
[ "$APK_SIZE" -gt 102400 ] || die "$APK_PATH is only $APK_SIZE bytes — too small to be the real APK"

mkdir -p "$OUT_DIR"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
STAGE="$WORK/stage"          # full replace contents (= nuralsadaqa/)
PHONE_STAGE="$WORK/phone"    # phone-kit contents
mkdir -p "$STAGE" "$PHONE_STAGE"

# --- Stage the server tree with secret/junk excludes -----------------------
# rsync if present, else tar. Excludes are the security contract of this lane.
EXCLUDES=(
  --exclude 'config.php'        # owner's live secrets — NEVER ship/overwrite
  --exclude '.env'              # secrets (.env.example placeholders may ship)
  --exclude '*.keystore' --exclude '*.jks' --exclude '*.pem' --exclude '*.key'
  --exclude 'node_modules' --exclude '.git'
  --exclude '*.apk'             # only the verified v17.5 APK below ships
  --exclude 'up17.php' --exclude 'up17.js'   # uploader ships in phone kit only
  --exclude '.up17-*' --exclude '*.up17part'
  --exclude '/docs' --exclude '/tests'   # dev docs/tests never ship to server
)
if command -v rsync >/dev/null; then
  rsync -a "${EXCLUDES[@]}" "$SERVER_DIR"/ "$STAGE"/
else
  (cd "$SERVER_DIR" && tar -cf - "${EXCLUDES[@]}" .) | (cd "$STAGE" && tar -xf -)
fi

# Install the verified APK at the exact public download path.
mkdir -p "$STAGE/public/download"
cp "$APK_PATH" "$STAGE/public/download/nuralsadaqa.apk"
rm -f "$STAGE/public/download/README.txt"   # placeholder note, APK is real now

# --- Stale version-label gate ----------------------------------------------
STALE_FILES="$(
  grep -rIlE '8\.0\.0|16\.0\.0' "$STAGE" \
    --include='*.php' --include='*.html' --include='*.js' --include='*.css' \
    --include='*.txt' --include='*.md' --include='*.json' --include='*.xml' \
  | grep -viE 'changelog' || true
)"
if [ -n "$STALE_FILES" ]; then
  echo "⚠️  Stale version labels (8.0.0 / 16.0.0) in shipped text files:" >&2
  echo "$STALE_FILES" | sed "s|$STAGE/|   |" >&2
  if [ "${NUR_ALLOW_STALE:-0}" = "1" ]; then
    echo "⚠️  NUR_ALLOW_STALE=1 — shipping anyway. Fix the labels before release!" >&2
  else
    die "stale version labels above. Fix them (v17) or re-run with NUR_ALLOW_STALE=1 if you accept shipping them."
  fi
fi

# --- Secret sweep on the staged tree (belt and braces) ----------------------
LEAKS="$(find "$STAGE" \( -name 'config.php' -o -name '.env' -o -name '*.keystore' \
  -o -name '*.jks' -o -name 'node_modules' \) -print)"
[ -z "$LEAKS" ] || die "secret/junk leaked into staging: $LEAKS"
STRAY_APKS="$(find "$STAGE" -name '*.apk' ! -path '*/public/download/nuralsadaqa.apk' -print)"
[ -z "$STRAY_APKS" ] || die "stray APKs in staging: $STRAY_APKS"

# --- Build replace ZIP (sorted list, no extra attrs: idempotent) ------------
make_zip() { # $1 = stage dir, $2 = output zip
  rm -f "$2"
  (cd "$1" && find . -type f | LC_ALL=C sort | sed 's|^\./||' | zip -q -X "$2" -@)
}
make_zip "$STAGE" "$REPLACE_ZIP"

# --- Phone kit: up17 + small site17.zip + short instructions ----------------
SITE_STAGE="$WORK/site17"
mkdir -p "$SITE_STAGE"
if command -v rsync >/dev/null; then
  rsync -a "$STAGE"/ "$SITE_STAGE"/
else
  (cd "$STAGE" && tar -cf - .) | (cd "$SITE_STAGE" && tar -xf -)
fi
rm -f "$SITE_STAGE/public/download/nuralsadaqa.apk"   # APK uploads separately
if [ "${NUR_PHONE_FULL:-0}" != "1" ]; then
  # assets-pack (~150MB of images/sounds) is already on the server from
  # v16.1 and unchanged files don't need re-uploading from a phone.
  # If v17 changed assets, re-run with NUR_PHONE_FULL=1 or use the PC path.
  rm -rf "$SITE_STAGE/public/app/assets-pack"
fi
make_zip "$SITE_STAGE" "$PHONE_STAGE/site17.zip"
cp "$TOOLS_DIR/up17.php" "$TOOLS_DIR/up17.js" "$PHONE_STAGE/"
cat > "$PHONE_STAGE/PHONE-STEPS.txt" <<'EOF'
نور الصدقة v17.5 — الرفع من الهاتف برك (بلا PC)
================================================
واش تصلّح: البريد (تأكيد/كلمة مرور/ترحيب) ولى HTML احترافي
من contact@nuralsadaqa.com عبر SMTP Strato + كل إصلاحات v17.4.
⚠️ بعد الرفع: عدّل أسطر smtp_* في config.php الحي وحدك في
Strato (شوف EMAIL-V175.md في حزمة docs). كلمة مرور الصندوق
ما تتبعث في حتى شات؛ إذا تبعثت من قبل بدّلها في Strato أولاً.

الترتيب مهم: 1) الموقع  2) الـAPK  3) حذف الأداة

1) فكّ ضغط phone-kit في الهاتف: up17.php + up17.js + site17.zip
   وحمّل ملف nuralsadaqa-v17.5.apk وحدو.
2) افتح Strato ← File Manager ← مجلد nuralsadaqa ← public
   ارفع up17.php و up17.js (بدّل القدم إن وجدوا: Overwrite).
3) ⚠️ مهم: افتح up17.php الجديد بـ Edit في Strato وبدّل
   CHANGE_ME_LONG_RANDOM_TOKEN بتوكن طويل من عندك (20+ حرف/رقم).
   احفظ. ما تبعث التوكن لحتى واحد. (بلا هذي الأداة ترفض كلش.)
4) افتح في Chrome: https://nuralsadaqa.com/up17.php
   حط التوكن، النوع = «الموقع»، اختر site17.zip، ابدأ.
   استنى ✅ «الموقع تحدّث».
5) بلا ما تخرج: النوع = «التطبيق APK»، اختر
   nuralsadaqa-v17.5.apk، ابدأ. استنى ✅.
6) الأداة تحذف روحها وحدها بعد الاثنين. إذا بقات، اضغط
   «خلصت — احذف أداة الرفع نهائياً». تأكد في Strato بلي
   up17.php و up17.js ما بقاوش في public/.
7) ركّب الـAPK الجديد فوق القديم (بياناتك وحسابك يبقاو).
8) جرّب البريد: حساب تجريبي أو نسيت كلمة المرور لبريدك —
   لازم توصلك رسالة HTML من contact@nuralsadaqa.com
   (شوف Spam ثاني؛ Gmail Show original: SPF/DKIM/DMARC PASS).

إذا ظهرت expired_deleted (فاتت 4 سوايع): عاود 2-6.
⚠️ ما تحذفش config.php أبداً. ما تعاودش استيراد قاعدة البيانات.
⚠️ خلي الشاشة شاعلة وابقى على Wi-Fi وقت الرفع.
EOF
make_zip "$PHONE_STAGE" "$PHONE_ZIP"

# --- Site-only fast kit: same fixed up17 + site17.zip, short steps ----------
SITE_KIT_STAGE="$WORK/sitekit"
mkdir -p "$SITE_KIT_STAGE"
cp "$TOOLS_DIR/up17.php" "$TOOLS_DIR/up17.js" "$SITE_KIT_STAGE/"
cp "$PHONE_STAGE/site17.zip" "$SITE_KIT_STAGE/"
cat > "$SITE_KIT_STAGE/SITE-STEPS.txt" <<'EOF'
نور الصدقة v17.5 — تحديث الموقع بسرعة (site-only) + الـAPK
=============================================================
1) Strato ← File Manager ← nuralsadaqa ← public:
   ارفع up17.php + up17.js من هذا الملف.
2) ⚠️ Edit على up17.php: بدّل CHANGE_ME_LONG_RANDOM_TOKEN
   بتوكنك الطويل (20+). احفظ.
3) افتح https://nuralsadaqa.com/up17.php ← التوكن ←
   النوع «الموقع» ← site17.zip ← استنى ✅.
4) النوع «التطبيق APK» ← nuralsadaqa-v17.5.apk ← استنى ✅.
5) الأداة تحذف روحها؛ إن بقات اضغط زر الحذف النهائي،
   وتأكد في Strato أن up17.php/up17.js راحوا من public/.
6) البريد: عدّل أسطر smtp_* في config.php الحي وحدك في Strato
   (EMAIL-V175.md في docs). كلمة مرور الصندوق ما تتبعث في شات؛
   إذا تبعثت من قبل بدّلها في Strato أولاً. من بعد جرّب حساب/
   نسيت كلمة المرور وشوف Spam + Show original (SPF/DKIM/DMARC).
⚠️ ما تحذفش config.php وما تبدلوش بملف آخر. Wi-Fi + الشاشة شاعلة.
EOF
make_zip "$SITE_KIT_STAGE" "$SITE_KIT_ZIP"

# --- Verify outputs ----------------------------------------------------------
verify_zip() { # $1 zip, $2 label
  unzip -tq "$1" >/dev/null || die "$2 failed unzip integrity test"
}
verify_zip "$REPLACE_ZIP" "replace zip"
verify_zip "$PHONE_ZIP" "phone kit zip"
verify_zip "$SITE_KIT_ZIP" "site kit zip"

REPLACE_LIST="$(unzip -Z1 "$REPLACE_ZIP")"
echo "$REPLACE_LIST" | grep -qx 'public/download/nuralsadaqa.apk' \
  || die "replace zip is missing public/download/nuralsadaqa.apk"
echo "$REPLACE_LIST" | grep -qx 'public/index.html' \
  || die "replace zip is missing public/index.html"
if echo "$REPLACE_LIST" | grep -qE '(^|/)config\.php$|(^|/)\.env$|\.keystore$|node_modules'; then
  die "replace zip contains config.php/.env/keystore/node_modules — refusing"
fi
PHONE_LIST="$(unzip -Z1 "$PHONE_ZIP")"
for f in up17.php up17.js site17.zip PHONE-STEPS.txt; do
  echo "$PHONE_LIST" | grep -qx "$f" || die "phone kit is missing $f"
done
SITE_LIST="$(unzip -Z1 "$PHONE_STAGE/site17.zip")"
if echo "$SITE_LIST" | grep -qE '(^|/)config\.php$|(^|/)\.env$|nuralsadaqa\.apk$'; then
  die "site17.zip contains config.php/.env/APK — refusing"
fi

# --- Report ------------------------------------------------------------------
echo "✅ Nur al-Sadaqa v17.5 packages built"
for z in "$REPLACE_ZIP" "$PHONE_ZIP" "$SITE_KIT_ZIP"; do
  printf '   %s\n     size: %s bytes (%s MB)  files: %s\n     sha256: %s\n' \
    "$z" "$(stat -c %s "$z")" \
    "$(awk "BEGIN{printf \"%.1f\", $(stat -c %s "$z")/1048576}")" \
    "$(unzip -Z1 "$z" | wc -l)" \
    "$(sha256sum "$z" | cut -d' ' -f1)"
done
printf '   APK inside: %s bytes  sha256: %s\n' \
  "$APK_SIZE" "$(sha256sum "$APK_PATH" | cut -d' ' -f1)"
echo "   site17.zip (in phone kit): $(stat -c %s "$PHONE_STAGE/site17.zip") bytes"
if [ "${NUR_PHONE_FULL:-0}" != "1" ]; then
  echo "   ℹ️  phone site17.zip excludes public/app/assets-pack (already on server;"
  echo "      NUR_PHONE_FULL=1 to include). APK uploads separately via up17."
fi
echo "   Next: docs/START-HERE.md → docs/DEPLOY-STEPS.md (PC or phone path)."
