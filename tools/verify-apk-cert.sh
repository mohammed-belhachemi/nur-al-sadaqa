#!/usr/bin/env bash
# Verify APK signer certificate(s) and file hash.
# Usage: tools/verify-apk-cert.sh <apk> [other-apk]
# With two APKs, reports whether they share a signer (in-place update
# possible) or not (uninstall/reinstall required — see
# docs/RELEASE-SIGNING.md). Read-only: never signs anything.
set -euo pipefail

[ $# -ge 1 ] && [ $# -le 2 ] || { echo "Usage: $0 <apk> [other-apk]" >&2; exit 2; }

cert_sha256() {
  local apk="$1"
  if command -v apksigner >/dev/null; then
    apksigner verify --print-certs "$apk" 2>/dev/null \
      | grep -i "certificate SHA-256 digest" | head -1 \
      | sed 's/.*: *//' | tr '[:upper:]' '[:lower:]' | tr -d ': '
  elif command -v keytool >/dev/null; then
    keytool -printcert -jarfile "$apk" 2>/dev/null \
      | grep -i "SHA256:" | head -1 \
      | sed 's/.*SHA256: *//' | tr '[:upper:]' '[:lower:]' | tr -d ': '
  else
    echo ""
  fi
}

report() {
  local apk="$1"
  [ -f "$apk" ] || { echo "Not a file: $apk" >&2; exit 1; }
  echo "== $apk"
  if command -v sha256sum >/dev/null; then
    echo "APK SHA-256:    $(sha256sum "$apk" | cut -d' ' -f1)"
  elif command -v shasum >/dev/null; then
    echo "APK SHA-256:    $(shasum -a 256 "$apk" | cut -d' ' -f1)"
  fi
  local cert
  cert="$(cert_sha256 "$apk")"
  if [ -n "$cert" ]; then
    echo "Signer cert SHA-256: $cert"
  else
    echo "Signer cert: could not read (install Android build-tools apksigner or a JDK keytool)."
  fi
  if command -v apksigner >/dev/null; then
    apksigner verify --verbose "$apk" 2>/dev/null | grep -iE "Verified using|signer #1 certificate DN" || true
  fi
  echo "$cert"
}

CERT1="$(report "$1" | tee /dev/stderr | tail -1)"
if [ $# -eq 2 ]; then
  CERT2="$(report "$2" | tee /dev/stderr | tail -1)"
  echo "== Comparison"
  if [ -n "$CERT1" ] && [ "$CERT1" = "$CERT2" ]; then
    echo "SAME signer: in-place update is possible (if versionCode increases)."
  elif [ -n "$CERT1" ] && [ -n "$CERT2" ]; then
    echo "DIFFERENT signers: in-place update will FAIL."
    echo "Users must export progress, uninstall, install, then import/sign in."
    echo "See docs/RELEASE-SIGNING.md before shipping this transition."
  else
    echo "Could not compare (missing apksigner/keytool output above)."
  fi
fi
