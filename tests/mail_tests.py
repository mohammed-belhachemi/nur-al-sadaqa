#!/usr/bin/env python3
"""Nur v17.5 mail tests: real PHP render + multipart/header checks +
local SMTP stub (AUTH LOGIN, envelope, dot-stuffing). No real mailbox,
no real credentials: stub user/pass are fake test values in /tmp only.
Run: python3 tests/mail_tests.py
"""
import base64, email, os, re, shutil, socket, subprocess, sys, tempfile, threading
from email import policy
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MAILER = (ROOT / "server/src/mailer.php").read_text(encoding="utf-8")
CONFIG = (ROOT / "server/config.sample.php").read_text(encoding="utf-8")
passed = failed = 0
def check(name, cond):
    global passed, failed
    if cond: passed += 1
    else:
        failed += 1; print(f"FAIL: {name}")

# ---- static contract ----
check("no wrong-domain From anywhere in server src/api",
      "almaqra" not in MAILER and all(
          "almaqra" not in p.read_text(encoding="utf-8", errors="ignore")
          for p in (ROOT / "server/src").glob("*.php")))
check("From default contact@nuralsadaqa.com", "contact@nuralsadaqa.com" in MAILER)
check("Message-ID domain nuralsadaqa.com", "'@' . MAIL_DOMAIN" in MAILER)
check("SMTP 465 ssl + 587 starttls configurable",
      "smtp.strato.de" in MAILER and "STARTTLS" in MAILER and "ssl://" in MAILER)
check("credentials only from config keys",
      "mail_config('smtp_pass')" in MAILER and "CHANGE_ME_SMTP_PASS" in CONFIG)
check("config sample placeholders only", "CHANGE_ME_SMTP_USER" in CONFIG)
check("welcome wired after verify", "send_welcome_mail" in
      (ROOT / "server/public/api/auth.php").read_text(encoding="utf-8"))
check("admin alert wired", "send_admin_alert_mail" in
      (ROOT / "server/public/api/feature-request.php").read_text(encoding="utf-8"))
check("admin reset uses same mailer (issue_app_token)",
      "send_account_token_mail" in (ROOT / "server/src/app_auth.php").read_text(encoding="utf-8"))
for lang in ("ar", "en", "fr"):
    check(f"strings {lang}", f"'{lang}' =>" in MAILER)
for needle in ("color-scheme", "supported-color-schemes", "multipart/alternative",
               "quoted-printable", "Auto-Submitted", "Reply-To", "إعداد وتطوير",
               "icon-192-emerald-gold.png", 'alt="نور الصدقة'):
    check(f"template/header: {needle}", needle in MAILER)

php = shutil.which("php") or "/usr/bin/php"
for f in ["server/src/mailer.php", "server/config.sample.php",
          "server/public/api/auth.php", "server/public/api/feature-request.php"]:
    r = subprocess.run([php, "-l", str(ROOT / f)], capture_output=True, text=True)
    check(f"php -l {f}", r.returncode == 0)

# ---- SMTP stub ----
captured = {}
def stub_server(port_holder):
    srv = socket.socket(); srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    srv.bind(("127.0.0.1", 0)); srv.listen(1)
    port_holder.append(srv.getsockname()[1])
    conn, _ = srv.accept(); f = conn.makefile("rb")
    def send(s): conn.sendall((s + "\r\n").encode())
    send("220 stub ESMTP")
    data_lines, in_data, auth_step = [], False, 0
    while True:
        line = f.readline()
        if not line: break
        text = line.decode("utf-8", "replace").rstrip("\r\n")
        if in_data:
            if text == ".":
                in_data = False; send("250 queued"); continue
            data_lines.append(text); continue
        up = text.upper()
        captured.setdefault("cmds", []).append(text)
        if up.startswith("EHLO"): send("250-stub"); send("250 AUTH LOGIN")
        elif up == "AUTH LOGIN": auth_step = 1; send("334 VXNlcm5hbWU6")
        elif up.startswith("MAIL FROM"): captured["mail_from"] = text; send("250 ok")
        elif up.startswith("RCPT TO"): captured["rcpt"] = text; send("250 ok")
        elif up == "DATA": in_data = True; send("354 go")
        elif up == "QUIT": send("221 bye"); break
        elif auth_step == 1: auth_step = 2; send("334 UGFzc3dvcmQ6")
        elif auth_step == 2: auth_step = 3; send("235 authenticated")
        else: send("250 ok")
    captured["data"] = "\r\n".join(data_lines)
    conn.close(); srv.close()

port_holder = []
thread = threading.Thread(target=stub_server, args=(port_holder,), daemon=True)
thread.start()
while not port_holder: pass
port = port_holder[0]

# ---- harness: copy real mailer+db to /tmp with fake stub config ----
tmp = Path(tempfile.mkdtemp(prefix="nur-mail-"))
(tmp / "src").mkdir()
shutil.copy(ROOT / "server/src/mailer.php", tmp / "src/mailer.php")
shutil.copy(ROOT / "server/src/db.php", tmp / "src/db.php")
(tmp / "config.php").write_text(f"""<?php return [
 'db' => ['host'=>'stub','name'=>'stub','user'=>'stub','pass'=>'stub','charset'=>'utf8mb4'],
 'app_key' => 'test', 'timezone' => 'Africa/Algiers', 'allowed_origins' => [],
 'mail_from' => 'contact@wrong-domain.example',
 'mail_from_name' => 'Nur al-Sadaqa | نور الصدقة',
 'smtp_host' => '127.0.0.1', 'smtp_port' => {port}, 'smtp_secure' => 'none',
 'smtp_user' => 'contact@nuralsadaqa.com', 'smtp_pass' => 'FAKE-STUB-PASS',
 'site_url' => 'https://nuralsadaqa.com/app',
];""", encoding="utf-8")

proof = ROOT / "proof/v175"; proof.mkdir(parents=True, exist_ok=True)
harness = tmp / "run.php"
harness.write_text(r"""<?php
require __DIR__ . '/src/mailer.php';
$out = [];
$out['from'] = mail_from_address();           // wrong-domain config must be ignored
$out['smtp_configured'] = mail_smtp_configured();
foreach (['verify_email','password_reset','welcome'] as $p) {
  foreach (['ar','en','fr'] as $l) {
    $link = $p==='welcome' ? 'https://nuralsadaqa.com/app/' : 'https://nuralsadaqa.com/app/?'.($p==='password_reset'?'reset_token':'verify_token').'=TESTTOKEN#account';
    [$subject,$text,$html] = mail_render($p,$l,$link);
    file_put_contents(__DIR__ . "/$p-$l.html", $html);
    file_put_contents(__DIR__ . "/$p-$l.txt", $text);
    $out["$p-$l"] = ['subject'=>$subject,'html_len'=>strlen($html),'text_len'=>strlen($text)];
  }
}
$out['sent'] = send_account_token_mail('user@example.com','ar','verify_email','TESTTOKEN');
echo json_encode($out, JSON_UNESCAPED_UNICODE);
""", encoding="utf-8")
r = subprocess.run([php, str(harness)], capture_output=True, text=True, timeout=30)
check("php harness ran", r.returncode == 0)
if r.returncode != 0: print(r.stdout, r.stderr)
import json
out = json.loads(r.stdout) if r.returncode == 0 else {}
check("wrong-domain mail_from ignored -> contact@", out.get("from") == "contact@nuralsadaqa.com")
check("smtp configured detected", out.get("smtp_configured") is True)
check("stub send ok", out.get("sent") is True)
thread.join(timeout=5)

for p in ("verify_email", "password_reset", "welcome"):
    for l in ("ar", "en", "fr"):
        html = (tmp / f"{p}-{l}.html").read_text(encoding="utf-8")
        text = (tmp / f"{p}-{l}.txt").read_text(encoding="utf-8")
        check(f"{p}/{l} html table+inline+preheader",
              "<table" in html and "display:none" in html and "max-width:560px" in html)
        check(f"{p}/{l} dir", ('dir="rtl"' in html) == (l == "ar"))
        check(f"{p}/{l} text has link+contact+credit",
              "nuralsadaqa.com" in text and "contact@nuralsadaqa.com" in text)
        check(f"{p}/{l} no tracking pixel", "track" not in html.lower())
        # preview copy for screenshots: embed logo locally (mail keeps hosted URL)
        icon = ROOT / "server/public/app/assets-pack/icons/icon-192-emerald-gold.png"
        preview = html.replace(
            "https://nuralsadaqa.com/app/assets-pack/icons/icon-192-emerald-gold.png",
            "data:image/png;base64," + base64.b64encode(icon.read_bytes()).decode())
        (proof / f"email-{p}-{l}.html").write_text(preview, encoding="utf-8")

# ---- captured SMTP message: envelope, auth, headers, multipart ----
check("envelope MAIL FROM contact@", captured.get("mail_from") == "MAIL FROM:<contact@nuralsadaqa.com>")
check("envelope RCPT", captured.get("rcpt") == "RCPT TO:<user@example.com>")
cmds = captured.get("cmds", [])
check("AUTH LOGIN used", "AUTH LOGIN" in cmds)
check("auth user is mailbox", base64.b64encode(b"contact@nuralsadaqa.com").decode() in cmds)
raw = captured.get("data", "")
msg = email.message_from_string(raw, policy=policy.default)
check("From header contact@", "contact@nuralsadaqa.com" in str(msg["From"]))
check("Reply-To contact@", str(msg["Reply-To"]) == "contact@nuralsadaqa.com")
check("Message-ID @nuralsadaqa.com", str(msg["Message-ID"]).endswith("@nuralsadaqa.com>"))
check("Date present", bool(msg["Date"]))
check("Subject decoded ar", "نور الصدقة" in str(msg["Subject"]))
check("multipart/alternative", msg.get_content_type() == "multipart/alternative")
parts = list(msg.iter_parts())
check("two parts text+html", [p.get_content_type() for p in parts] == ["text/plain", "text/html"])
if len(parts) == 2:
    check("text part has token link", "verify_token=TESTTOKEN" in parts[0].get_content())
    check("html part has button link", "verify_token=TESTTOKEN" in parts[1].get_content())
    check("html part rtl ar", 'dir="rtl"' in parts[1].get_content())
check("no fake pass in message", "FAKE-STUB-PASS" not in raw)
(proof / "smtp-captured.eml").write_text(raw, encoding="utf-8")

print(f"\nmail_tests: {passed} passed, {failed} failed")
sys.exit(1 if failed else 0)
