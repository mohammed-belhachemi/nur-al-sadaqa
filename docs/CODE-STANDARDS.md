# Code Standards — معايير الكود والتعليقات

How code in this repo should read: like a careful specialist wrote it
for the next specialist, in Arabic-first product terms and plain
technical English. This is a transparency project — a stranger must be
able to audit us from the source alone. Comments are part of that
audit surface: a lying comment is worse than none.

## The one rule

**Comment why, not what.** The code already says what. A comment earns
its place by recording a decision, a constraint, a trap, or a promise
to the user that the next editor must not break unknowingly.

Good (real, `app/src/lib.js`):

```js
// localStorage keys keep the nur13: prefix for upgrade compatibility.
```

One line, and nobody "cleans up" the odd prefix and wipes user data.

Good (real, `server/src/auth.php`):

```php
/**
 * Session cookie: HttpOnly + SameSite=Lax, Secure on HTTPS.
 * Timeouts: admin sessions idle out after 30 min and absolutely after 12 h;
 * public app-user sessions … idle after 7 days and absolutely after 30 days,
 * so families are not logged out constantly.
 */
```

Numbers + the human reason. A future change to either must update both.

Good (real, `AndroidManifest.xml`):

```xml
<!-- v17 removed: READ_MEDIA_IMAGES … (system photo picker needs no
     permission; app never reads gallery), RECORD_AUDIO (no recording
     feature ships), WAKE_LOCK (unused; RTC_WAKEUP alarms don't need it). -->
```

Removed permissions stay documented, so nobody re-adds them casually
and a scanner report can be answered from the manifest itself.

Bad (never write these):

```js
// increment counter          ← repeats the code
// TODO fix later             ← no owner, no condition, no date
// this is secure             ← a claim with no mechanism
// temporary hack, remove soon ← "soon" is not a plan
```

## Conventions by area

### File headers
Every source file opens with 1–5 lines: what this file owns, and any
contract it must keep. Examples to imitate: `lib.js` line 1,
`MainActivity.java` class doc (bridge contract, battery promise,
no-ads/no-tracking). New files also carry the short AGPL notice from
the LICENSE appendix; don't bulk-edit content/religious files for it.

### Names
- Say the domain word: `prayer`, `adhkar`, `progress`, `guest` — not
  `data2`, `handlerX`, `util`. One concept, one name, everywhere
  (JS, PHP, Java, docs, UI copy in Arabic/English/French).
- Version strings live in exactly the places listed in
  RELEASE-CHECKLIST.md; nowhere else hard-coded.

### Functions
- One job, named for it. If a function needs a comment to explain its
  sections, split it or name the sections as small functions.
- Guard clauses first; happy path unindented where practical.
- No silent `catch {}` without a comment saying why silence is safe
  here (e.g. storage full → keep app usable) — silent failure in
  auth/sync code is never acceptable.

### Security-sensitive code (auth, tokens, admin, uploads)
- Comment the threat and the mechanism together: what an attacker
  would try, what stops them, what the residual risk is.
- Prepared statements only; secrets only from config/env, never
  literals; new endpoints state their auth + CSRF + rate-limit story
  in the file header.
- Honest limitations in code, mirrored in README: e.g. token storage
  location and TTL must be written where the token is stored.

### Religious content
- Quran text is data, never edited (NOTICE). Presentation rules
  (basmala on its own line) are code, commented as presentation.
- Duas/adhkar carry their source in data or adjacent comment.
  Unsourced religious content does not merge.

### UI copy
- Arabic first, then English, then French; same meaning, not machine
  filler. Share text is exact and centralised (`SHARE_APP` in
  `lib.js`) — never retype it in a component.

### Tests
- A bug fix ships with the test that would have caught it, named for
  the behaviour (`guest_mode_works_offline`), not the ticket number.
- Tests assert user promises (no permission, no network host, guest
  complete) as well as logic — those are features here.

## What "clean" means before publishing

Dead code is a trust problem in an audit-facing repo: unused
tracking-shaped endpoints, stale bundles and orphan docs make a
reviewer assume the worst. Before the first public commit:

1. **Dead code out.** Unused endpoints/functions/files are deleted,
   not commented out. Git history (fresh repo) is not an excuse to
   keep them "just in case".
2. **No stale build output.** `app/dist`, `app/dist-landing`,
   `android/build` are build products — `.gitignore`d, never
   committed. If a bundle must ship, it ships via Releases with a hash.
3. **Comment honesty pass.** Every version mention, permission claim,
   "optional account" / "location not sent" style promise checked
   against the code that ships. Fix the code or fix the comment —
   never ship the contradiction. (Known v17.5 examples to resolve in
   v17.6: mandatory-account gate vs "accounts stay OPTIONAL" comments;
   landing "location not sent" vs synced coordinates; `landing.css`
   header still saying v17.4; `MainActivity` header referencing
   `README-ANDROID.md` / "v8 additions" — update or point at real docs.)
4. **Debug residue out.** `Log.d` WebView console forwarding
   (`MainActivity.java`) removed or build-gated; no `console.log`,
   `var_dump`, test accounts, or sample real data.
5. **Internal docs stay internal.** Owner checklists, donation memos,
   proof screenshots, up17 tooling: excluded by `.gitignore` and
   verified absent from the staged tree, not just ignored.
6. **One spelling per concept** across repo: Nur al-Sadaqa / نور
   الصدقة, `nuralsadaqa.com`, handles `@nur.alsadaqa` (IG/TikTok) and
   `@nuralsadaqa` (X/Telegram/YouTube).

## Pre-publish cleanup checklist (run from repo root, read every hit)

```bash
# Secrets & forbidden files — expect ZERO hits outside samples/docs
gitleaks detect --source . --config .gitleaks.toml
git ls-files | grep -Ei 'keystore|\.jks$|(^|/)config\.php$|\.env$|up17|\.apk$|\.sql\.gz$|proof/'
grep -RInE '(smtp_pass|db_pass|app_key|api_key|secret|password)[^=]*=[^>]*["'"'"'][^"'"'"']{8,}["'"'"']' \
  app/src server android/app/src --exclude='*.sample.php'

# Debug residue
grep -RInE 'console\.(log|debug)|Log\.d|var_dump|print_r|die\(|TODO|FIXME|XXX|HACK' \
  app/src server/src server/public android/app/src

# Comment honesty: promises and stale versions
grep -RInE 'optional|not sent|never|no tracking|v1[0-9]\.[0-9]' \
  app/src server/src android/app/src | head -n 100   # read each, verify vs code

# Network surface: every host the code can contact
grep -RInEo 'https?://[A-Za-z0-9.-]+' app/src server/src server/public \
  android/app/src | sort -u   # expect nuralsadaqa.com + tap-only links

# Permissions vs README table
grep -E 'uses-permission' android/app/src/main/AndroidManifest.xml

# Trackers/ads tripwire — expect ZERO
grep -RInEi 'firebase|analytics|admob|facebook.*sdk|appsflyer|mixpanel|segment' \
  app/src app/package.json android server/src || true

# Dead/stale artefacts staged by accident
git ls-files | grep -E '(^|/)(dist|dist-landing|build|node_modules)/' || true
git status --short   # read it like a reviewer, line by line
```

Any hit is resolved by fixing code/docs or by a written note in the
release checklist — never by deleting the grep.
