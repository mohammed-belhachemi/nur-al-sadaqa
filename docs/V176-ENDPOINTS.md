# v17.6 endpoint decisions, token & location notes

Audit basis: the shipped app calls only `api/auth.php` + `api/progress.php`
(v17.6 adds `api/version.php` for the update check). The landing calls
`api/version.php`, `api/stats.php` (GET), `api/ledger.php`,
`api/daily-ayah.php` and links `api/download.php`. Admin pages talk to the
DB directly server-side; they do not call the public API. Everything else
public is attack surface with no caller, so v17.6 disables it by default.

Disabled = HTTP 410 JSON `{error, code:"endpoint_disabled", endpoint}` via
`api_require_enabled()` in `server/src/security.php`, before any session or
DB work beyond the flag check. Re-enabling is a deliberate owner act:
insert/update the named row in `settings` to `1` (e.g.
`api_learn_enabled = 1`). If the DB is down, disabled stays disabled.

| Endpoint | Decision | Why / caller | Re-enable flag |
|---|---|---|---|
| `api/auth.php` | **keep** | app sign-in/register/me/logout/delete (optional account) | — |
| `api/progress.php` | **keep** | app progress sync; now rounds place lat/lng server-side | — |
| `api/version.php` | **keep** | landing version + v17.6 app/landing update check; changelog AR/EN/FR defaults, `forced:false` always, update URL default `https://nuralsadaqa.com/download/nuralsadaqa.apk` | — |
| `api/stats.php` GET | **keep, reduced** | landing counters: downloads + accounts aggregates only | — |
| `api/stats.php` POST (heartbeat) | **removed → 410** | client never sent it; no install_id/presence counting anywhere now | none (code removed) |
| `api/download.php` | **keep** | landing APK download + aggregate counter | — |
| `api/ledger.php` | **keep** | landing transparency section; frozen at zero, donations off in code | — |
| `api/daily-ayah.php` | **keep** | landing ayah of the day | — |
| `api/health.php` | **keep** | ops check, returns only ok/version/time | — |
| `api/community.php` | **disabled (403, pre-existing)** | no caller; `community_enabled` setting, default off; needs scholar moderators before ever enabling | `community_enabled` |
| `api/announcements.php` | **disabled 410** | no caller (app/landing never fetch it) | `api_announcements_enabled` |
| `api/config.php` | **disabled 410** | no caller found in app/landing/admin JS (admin social page only *mentions* it as a preview; that preview claim is now stale — social links are not served publicly until re-enabled) | `api_config_enabled` |
| `api/daily-images.php` | **disabled 410** | no caller; studio uses bundled assets | `api_daily_images_enabled` |
| `api/feature-request.php` | **disabled 410** | no form in app/landing posts to it; it accepted name/email/message + ip_hash | `api_feature_request_enabled` |
| `api/hijri-override.php` | **disabled 410** | no caller; app computes Hijri on-device | `api_hijri_override_enabled` |
| `api/learn.php` | **disabled 410** | no caller; learn content is bundled in the app | `api_learn_enabled` |
| `api/mosques.php` | **disabled 410** | no caller; mosques page uses bundled picker + external maps. Submissions collected imam/muezzin/contact + ip_hash | `api_mosques_enabled` |
| `api/reminders.php` | **disabled 410** | no caller; prayer notifications are scheduled on-device | `api_reminders_enabled` |

Admin pages (`server/public/admin/*`) are kept as-is. **Enable TOTP 2FA for
every admin account** (optional/unconfirmed at audit time) and keep admin
passwords unique; the audit log now purges after 365 days.

## Guest mode & merge

The app (Android + web) opens fully as guest; account is optional, for sync
only (Account page form + one dismissible Home banner). Existing signed-in
users keep their session/token and data. Guest progress lives in
localStorage; on sign-in `mergeProgress(local, server)` unions
bookmarks/saved cards, takes max lifetime counters / min remaining adhkar,
newer document wins place/settings/last-read, then saves the merged
document — guest progress is uploaded, never wiped, even if the server
document is empty or newer.

## Coarse location

GPS tap → nearest known city, that city's coordinates rounded to 2 decimals
(~1 km) stored/synced; manual city picks are rounded the same way;
`safePlace`/`coarsePlace`/`progressSave` enforce it client-side, and
`progress.php` (`progress_coarsen`) rounds every lat/lng pair before
storage and on read, so old clients and pre-17.6 stored documents are
never served/stored exact again (stored row is rewritten coarse on the
next save, which happens on sign-in merge). Android declares
`ACCESS_COARSE_LOCATION` only; the WebView geolocation prompt requests
coarse only, and JS uses `enableHighAccuracy:false`.

## Bearer token TTL / storage (residual risk)

Native bearer: **30-day TTL, sliding refresh** — on use with <15 days left
the server extends to now+30 days (never beyond) and returns
`api_token_expires_at` (auth `me`, progress GET/POST) so the client updates
its stored expiry; an expired token is dropped locally. **Old 180-day
tokens are not mass-revoked:** on first use against the v17.6 server a
long-lived token is capped to now+30 days, then slides like any other —
active users notice nothing; a token unused for 30+ days simply expires
and the user signs in again (guest mode means the app still works).

Client storage remains WebView `localStorage` (token + expiry): the native
bridge has **no encrypted-storage API** (checked `MainActivity.java` — only
SharedPreferences for prayer alarms), and inventing one untested in this
release would be worse. Mitigations: `allowBackup=false`, data-extraction
exclusions, bridge exposed only to the bundled `file://` app, token hashed
at rest server-side, revocable, 30-day cap. Residual risk, honestly: a
stolen **unlocked** phone (or malware with app-data access) can read the
token and act as that account until expiry/revocation — it cannot read the
password or other accounts. Future work: Android Keystore-backed storage
via a small bridge method, tested on device.

## Update notifications & the v17.5 honesty note

v17.6 clients check `api/version.php` on launch at most once/day (silent
offline), show a dismissible what's-new modal (changelog AR/EN/FR by
device language, Download + Later, dismissal remembered per version,
never blocking prayer/Quran), fire one local notification per version via
`NurNative.notify` when present, and offer a manual "Check for updates" +
current version in More/Settings. The landing shows the same as a
dismissible banner when the server release is newer than the bundled one.

**Installed v17.5 clients do not check the version endpoint** (verified in
the v17.5 source: only the landing fetched it, for display). So v17.5
users will **not** be notified in-app about 17.6; they get it by manually
installing 17.6 once (site/social announcement + download page). From
17.6 onward, future updates notify in-app as described. Do not claim
otherwise in release posts.
