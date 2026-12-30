#!/usr/bin/env bash
# Generate the Nur al-Sadaqa RELEASE keystore. OWNER RUNS THIS HIMSELF,
# on his own PC, offline if possible. Passwords are prompted by keytool
# interactively and are never stored, echoed to a file, or committed.
# Muse must never generate or hold this keystore.
#
# Usage: tools/generate-release-keystore.sh [/secure/path/nuralsadaqa-release.keystore]
# Read docs/RELEASE-SIGNING.md first (transition breaks in-place update
# for sideloaded debug-signed installs — announce before shipping).
set -euo pipefail

KS="${1:-$HOME/nuralsadaqa-release.keystore}"
ALIAS="${KEY_ALIAS:-nuralsadaqa}"

command -v keytool >/dev/null || { echo "keytool not found — install a JDK 17 first." >&2; exit 1; }

if [ -e "$KS" ]; then
  echo "REFUSING: $KS already exists. Never overwrite a signing keystore." >&2
  echo "If this is your real release key, keep it and back it up instead." >&2
  exit 1
fi

case "$KS" in
  *workspace*|*nur-v17*|*public_html*|*htdocs*)
    echo "WARNING: $KS looks like it is inside a project/web folder." >&2
    echo "Keystores must live OUTSIDE the repo and web root. Ctrl-C to abort." >&2
    read -r -p "Type CONTINUE to proceed anyway: " ans
    [ "$ans" = "CONTINUE" ] || exit 1
    ;;
esac

echo "Creating release keystore: $KS (alias: $ALIAS)"
echo "You will be prompted for a keystore password and your name/org."
echo "Use a long unique password; store it in your password manager."
echo "Validity 10000 days (~27 years) so the identity outlives us all."
# RSA 4096, SHA256withRSA. No -storepass/-keypass flags: interactive
# prompts only, so passwords never appear in shell history or files.
keytool -genkeypair -v \
  -keystore "$KS" \
  -alias "$ALIAS" \
  -keyalg RSA -keysize 4096 \
  -sigalg SHA256withRSA \
  -validity 10000

chmod 600 "$KS" 2>/dev/null || true

echo
echo "== Certificate fingerprint (publish this on nuralsadaqa.com) =="
keytool -list -v -keystore "$KS" -alias "$ALIAS" | grep -A1 "SHA256:" || true
echo
echo "NEXT STEPS (docs/RELEASE-SIGNING.md):"
echo "1. Back up $KS in TWO places you control (encrypted USB + password manager)."
echo "2. Build: KEYSTORE=$KS KEY_ALIAS=$ALIAS android/build-apk.sh"
echo "3. Verify + publish fingerprints: tools/verify-apk-cert.sh <apk>"
echo "4. Announce the uninstall->install transition BEFORE shipping."
echo "NEVER commit, upload or share the keystore or its passwords."
