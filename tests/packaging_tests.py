#!/usr/bin/env python3
"""Packaging-lane tests for Nur al-Sadaqa v17 (docs/tools owner).

Static review of tools/up17.php + up17.js (no PHP runtime here, so these
assert the security-critical constructs exist and dangerous ones don't),
plus functional runs of tools/package-v17.sh against a fixture server tree.

Run: python3 tests/packaging_tests.py   (exit 0 = all pass)
"""
import os
import re
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PHP = (ROOT / "tools" / "up17.php").read_text(encoding="utf-8")
JS = (ROOT / "tools" / "up17.js").read_text(encoding="utf-8")
SH = (ROOT / "tools" / "package-v17.sh").read_text(encoding="utf-8")

passed = failed = 0
failures = []


def check(name, cond):
    global passed, failed
    if cond:
        passed += 1
    else:
        failed += 1
        failures.append(name)
        print(f"FAIL: {name}")


# ---------- up17.php: auth ----------
check("php: placeholder token present", "CHANGE_ME_LONG_RANDOM_TOKEN" in PHP)
check("php: placeholder refused (fail-closed)",
      PHP.count("UP17_TOKEN === 'CHANGE_ME_LONG_RANDOM_TOKEN'") >= 2)
check("php: min token length enforced", "strlen(UP17_TOKEN) < 20" in PHP)
check("php: constant-time token compare", "hash_equals(UP17_TOKEN" in PHP)
check("php: token only from POST, never GET",
      "$_POST['token']" in PHP and "$_GET" not in PHP)
check("php: lockout after repeated fails",
      "UP17_MAX_FAILS" in PHP and "lock_until" in PHP)
check("php: token TTL / expiry self-delete",
      "UP17_TTL" in PHP and "expired_deleted" in PHP)
check("php: folder sanity check (must be public/)",
      "basename($public) === 'public'" in PHP)

# ---------- up17.php: chunked upload + hashes ----------
check("php: 5MB chunk constant", "5 * 1024 * 1024" in PHP)
check("php: per-piece sha256 verified",
      "hash_file('sha256'" in PHP and "bad_piece_hash" in PHP)
check("php: whole-file sha256 verified before install",
      "bad_file_hash" in PHP)
check("php: piece size exact-match enforced", "bad_piece_size" in PHP)
check("php: upload id format validated",
      r"/^[a-f0-9]{32}$/" in PHP and "random_bytes(16)" in PHP)
check("php: sha format validated", r"/^[a-f0-9]{64}$/" in PHP)
check("php: is_uploaded_file checked", "is_uploaded_file" in PHP)
check("php: temp/state outside public root",
      "'/.up17-state.json'" in PHP and "'/.up17-tmp'" in PHP
      and "dirname(__DIR__)" in PHP)
check("php: max upload size cap", "UP17_MAX_SIZE" in PHP)

# ---------- up17.php: install targets + protections ----------
check("php: APK installs to public/download/nuralsadaqa.apk",
      "'/download'" in PHP and "'/nuralsadaqa.apk'" in PHP)
check("php: old APK kept for rollback", "nuralsadaqa-prev.apk" in PHP)
check("php: APK magic checked", r'"PK\x03\x04"' in PHP)
check("php: config.php never overwritten (skip rule)",
      "$base === 'config.php'" in PHP)
check("php: .env never overwritten (skip rule)", "$base === '.env'" in PHP)
check("php: uploader cannot overwrite itself via zip",
      "'public/up17.php'" in PHP and "'public/up17.js'" in PHP)
check("php: zip-slip segment rejection",
      "$seg === '..'" in PHP and "unsafe_path" in PHP)
check("php: absolute/drive path rejection",
      "$name[0] === '/'" in PHP and "[a-zA-Z]:" in PHP)
check("php: symlink entry rejection", "0xA000" in PHP)
check("php: zip-bomb caps", "UP17_MAX_UNPACKED" in PHP
      and "UP17_MAX_ENTRIES" in PHP)
check("php: realpath prefix check on extract", "strpos($parentReal, $rootReal)" in PHP)
check("php: no blind extractTo", "->extractTo(" not in PHP)
check("php: pre-scan before writing (plan built first)",
      PHP.index("$plan[]") < PHP.index("stream_copy_to_stream($src"))
check("php: self-delete removes php+js+state+tmp",
      "@unlink(__FILE__)" in PHP and "up17.js'" in PHP
      and "up17_self_delete" in PHP)
check("php: self-delete after both uploads done",
      "$bothDone" in PHP and "done_apk" in PHP and "done_site" in PHP)
check("php: manual delete action exists", "$action === 'delete'" in PHP)
check("php: no eval / shell exec", not re.search(
    r"\b(eval|shell_exec|passthru|proc_open|popen)\s*\(", PHP))
check("php: CSP script-src self", "script-src 'self'" in PHP)
check("php: external JS only (no inline script body)",
      '<script src="up17.js" defer></script>' in PHP
      and PHP.count("<script") == 1)
check("php: Arabic UI present", "رفع نور الصدقة" in PHP)

# ---------- up17.js ----------
check("js: 5MB chunks", "5 * 1024 * 1024" in JS)
check("js: sha256 via crypto.subtle", "crypto.subtle.digest('SHA-256'" in JS)
check("js: per-piece hash sent", "chunk_sha256" in JS)
check("js: whole-file hash sent at init", "action: 'init'" in JS)
check("js: chunk retry logic", "attempt(n + 1)" in JS)
check("js: token never stored", not re.search(
    r"(localStorage|sessionStorage)\s*[.\[]", JS))
check("js: token never in URL", "up17.php?" not in JS and "token=" not in JS)
check("js: no eval/innerHTML injection", "eval(" not in JS
      and "innerHTML" not in JS)
check("js: Arabic messages", "الرفع" in JS)

# ---------- package-v17.sh static rules ----------
check("sh: fails loudly without APK", "APK missing" in SH)
check("sh: excludes config.php", "--exclude 'config.php'" in SH)
check("sh: excludes .env/keystores/node_modules/stray apks",
      all(s in SH for s in ["--exclude '.env'", "--exclude '*.keystore'",
                            "--exclude 'node_modules'", "--exclude '*.apk'"]))
check("sh: stale label gate 8.0.0/16.0.0", "8\\.0\\.0|16\\.0\\.0" in SH)
check("sh: changelog exception", "grep -viE 'changelog'" in SH)
check("sh: verifies own output with unzip",
      "unzip -tq" in SH and "unzip -Z1" in SH)
check("sh: prints sha256 + sizes", "sha256sum" in SH)
check("sh: phone kit contents", all(
    s in SH for s in ["site17.zip", "PHONE-STEPS.txt", "up17.php", "up17.js"]))
check("sh: set -euo pipefail", "set -euo pipefail" in SH)

# ---------- package-v17.sh functional fixture runs ----------
def build_fixture(base: Path, stale=False, with_apk=True, poison=False):
    server = base / "server"
    (server / "public" / "download").mkdir(parents=True)
    (server / "public" / "app" / "assets-pack").mkdir(parents=True)
    (server / "src").mkdir(parents=True)
    (server / "public" / "index.html").write_text(
        "<h1>Nur 17.0.0</h1>" + (" old 8.0.0" if stale else ""))
    (server / "public" / ".htaccess").write_text("Options -Indexes\n")
    (server / ".htaccess").write_text("Require all denied\n")
    (server / "src" / "db.php").write_text("<?php // backend\n")
    (server / "public" / "app" / "assets-pack" / "img.jpg").write_bytes(b"\xff\xd8" * 100)
    (server / "CHANGELOG.md").write_text("8.0.0 was old, 16.0.0 too\n")
    if poison:
        (server / "config.php").write_text("<?php return ['secret'=>1];")
        (server / ".env").write_text("SECRET=1\n")
        (server / "release.keystore").write_bytes(b"ks")
        (server / "public" / "old.apk").write_bytes(b"PK" + b"\0" * 200000)
        nm = server / "node_modules" / "x"
        nm.mkdir(parents=True)
        (nm / "i.js").write_text("x")
    out = base / "out"
    out.mkdir()
    apk = out / "nuralsadaqa-v17.5.apk"
    if with_apk:
        apk.write_bytes(b"PK\x03\x04" + b"\0" * 200000)
    env = dict(os.environ, NUR_SERVER_DIR=str(server),
               NUR_OUT_DIR=str(out), NUR_APK_PATH=str(apk),
               NUR_TOOLS_DIR=str(ROOT / "tools"))
    return env, out


def run_pkg(env, extra=None):
    e = dict(env, **(extra or {}))
    return subprocess.run(["bash", str(ROOT / "tools" / "package-v17.sh")],
                          env=e, capture_output=True, text=True, timeout=120)


with tempfile.TemporaryDirectory() as td:
    base = Path(td)
    # 1. Missing APK -> loud failure, no zips
    env, out = build_fixture(base / "a", with_apk=False)
    r = run_pkg(env)
    check("pkg: missing APK fails", r.returncode != 0 and "APK missing" in r.stderr)
    check("pkg: missing APK builds nothing",
          not (out / "nuralsadaqa-v17.5-replace.zip").exists())

    # 2. Poisoned tree -> secrets excluded, apk installed at right path
    env, out = build_fixture(base / "b", poison=True)
    r = run_pkg(env)
    check("pkg: poisoned tree still packages", r.returncode == 0)
    names = zipfile.ZipFile(out / "nuralsadaqa-v17.5-replace.zip").namelist()
    check("pkg: apk at public/download/nuralsadaqa.apk",
          "public/download/nuralsadaqa.apk" in names)
    check("pkg: no config.php anywhere",
          not any(n.endswith("config.php") for n in names))
    check("pkg: no .env/keystore/node_modules/stray apk",
          not any(n.endswith((".env", ".keystore")) or "node_modules" in n
                  or n.endswith("old.apk") for n in names))
    check("pkg: backend src/ + .htaccess shipped",
          "src/db.php" in names and ".htaccess" in names
          and "public/.htaccess" in names)
    check("pkg: changelog stale labels allowed", "CHANGELOG.md" in names)

    phone = zipfile.ZipFile(out / "nuralsadaqa-v17.5-phone-kit.zip")
    check("pkg: phone kit contents",
          set(phone.namelist()) == {"up17.php", "up17.js", "site17.zip",
                                    "PHONE-STEPS.txt"})
    site = zipfile.ZipFile(
        __import__("io").BytesIO(phone.read("site17.zip"))).namelist()
    check("pkg: site17.zip has no apk/config/assets-pack",
          not any(n.endswith(".apk") or n.endswith("config.php")
                  or "assets-pack" in n for n in site))
    check("pkg: site17.zip has site code", "public/index.html" in site
          and "src/db.php" in site)
    sitekit = zipfile.ZipFile(out / "nuralsadaqa-v17.5-site-kit.zip")
    check("pkg: site-only kit contents (fixed up17 + site17.zip)",
          set(sitekit.namelist()) == {"up17.php", "up17.js", "site17.zip",
                                      "SITE-STEPS.txt"})

    # 3. Idempotent: second run, same listings
    r2 = run_pkg(env)
    names2 = zipfile.ZipFile(out / "nuralsadaqa-v17.5-replace.zip").namelist()
    check("pkg: idempotent re-run", r2.returncode == 0 and names2 == names)

    # 4. Stale label in shipped file -> failure; override ships with warning
    env, out = build_fixture(base / "c", stale=True)
    r = run_pkg(env)
    check("pkg: stale 8.0.0 label fails", r.returncode != 0
          and "Stale version labels" in r.stderr)
    r = run_pkg(env, {"NUR_ALLOW_STALE": "1"})
    check("pkg: NUR_ALLOW_STALE=1 override works", r.returncode == 0
          and "shipping anyway" in r.stderr)

    # 5. NUR_PHONE_FULL=1 keeps assets-pack in site17.zip
    env, out = build_fixture(base / "d")
    r = run_pkg(env, {"NUR_PHONE_FULL": "1"})
    phone = zipfile.ZipFile(out / "nuralsadaqa-v17.5-phone-kit.zip")
    site = zipfile.ZipFile(
        __import__("io").BytesIO(phone.read("site17.zip"))).namelist()
    check("pkg: NUR_PHONE_FULL includes assets-pack",
          r.returncode == 0 and any("assets-pack" in n for n in site))

print(f"\n{passed} passed, {failed} failed")
if failures:
    print("Failures:", "; ".join(failures))
sys.exit(1 if failed else 0)
