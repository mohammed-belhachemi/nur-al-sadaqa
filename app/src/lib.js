// Nur al-Sadaqa v17 — places, prayer calc, store, share/save, account sync.
// localStorage keys keep the nur13: prefix for upgrade compatibility.
import { CITIES } from "./data.js";

export const APP_VERSION = "17.6.0";
// Owner-mandated share-invite text (v17.5): EXACT, website link included.
export const SITE_URL = "https://nuralsadaqa.com";
export const SHARE_APP = "نور الصدقة — تطبيق قرآن وصلاة وأذكار مجاني بلا إعلانات، صدقة جارية. شاركه تؤجر بإذن الله.\n" + SITE_URL;
// Every share action (invite, ayah, card, prayer times, library asset)
// carries the site link on its own line; pure text *copy* of an ayah/dua
// stays clean text + reference. Invite copy uses SHARE_APP (link included).
export const withSiteLink = text => text + "\n" + SITE_URL;

export const store = {
  get(k, d) { try { const v = localStorage.getItem("nur13:" + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
  set(k, v) { try { localStorage.setItem("nur13:" + k, JSON.stringify(v)); } catch (e) {} },
};
export const fmtN = n => new Intl.NumberFormat("ar-DZ").format(Math.round(Number(n) || 0));

/* ---- stored-data shape guards: corrupt/old localStorage must never crash
   the app or silently wipe progress; bad shapes fall back field by field. */
export const isObj = v => !!v && typeof v === "object" && !Array.isArray(v);
export const safeInt = (v, d = 0, min = 0, max = 1e9) =>
  Number.isFinite(+v) ? Math.min(max, Math.max(min, Math.floor(+v))) : d;
export const safeStr = (v, d = "") => (typeof v === "string" ? v : d);
/* Coarse location (v17.6): coordinates are rounded to 2 decimals
   (~1 km, city level) BEFORE they are stored or synced — raw GPS
   never reaches localStorage or the server. Prayer/Qibla accuracy
   at city level is unaffected in practice (seconds / fractions of
   a degree); the server rounds again as defense in depth. */
export const coarseCoord = v => Math.round((+v) * 100) / 100;
export function coarsePlace(p) {
  if (!isObj(p) || !Number.isFinite(+p.lat) || !Number.isFinite(+p.lng)) return p;
  return { ...p, lat: coarseCoord(p.lat), lng: coarseCoord(p.lng) };
}
export function safePlace(p, fallback) {
  if (!isObj(p) || !Number.isFinite(+p.lat) || !Number.isFinite(+p.lng)
      || Math.abs(+p.lat) > 90 || Math.abs(+p.lng) > 180) return coarsePlace(fallback);
  return { city: safeStr(p.city, fallback.city) || fallback.city,
    country: safeStr(p.country, fallback.country) || fallback.country,
    prov: safeStr(p.prov, ""), lat: coarseCoord(p.lat), lng: coarseCoord(p.lng),
    tz: safeStr(p.tz, fallback.tz) || fallback.tz };
}
export const safeBookmarks = v => (Array.isArray(v) ? v : [])
  .filter(b => Array.isArray(b) && Number.isInteger(b[0]) && Number.isInteger(b[1])
    && b[0] >= 0 && b[0] < 114 && b[1] >= 0 && b[1] < 300)
  .map(b => [b[0], b[1]]);
export const safeLastRead = v => (Array.isArray(v) && Number.isInteger(v[0])
  && Number.isInteger(v[1]) && v[0] >= 0 && v[0] < 114 && v[1] >= 0 && v[1] < 300)
  ? [v[0], v[1]] : null;
export const safeCounts = v => {
  const out = {};
  if (isObj(v)) for (const [k, n] of Object.entries(v))
    if (Number.isFinite(+n) && +n >= 0) out[k] = Math.floor(+n);
  return out;
};
export const safeIndexList = (v, max) => [...new Set((Array.isArray(v) ? v : [])
  .filter(n => Number.isInteger(n) && n >= 0 && (max == null || n < max)))];
export const safeTheme = v => (["dark", "auto", "light"].includes(v) ? v : "dark");
export const safeFont = v => ([15, 16, 18].includes(+v) ? +v : 16);
export const safeAccount = v => (isObj(v) && safeStr(v.email).includes("@"))
  ? { id: safeInt(v.id, 0), email: safeStr(v.email),
      display_name: safeStr(v.display_name || v.name, ""),
      email_verified: !!v.email_verified } : null;

/* ---- Basmala display split (UI layer only; quran.js text is never altered).
   Tanzil storage: ayah 1 of every surah except 9 is prefixed with the
   Basmala (4 words) + the rest of the ayah; Al-Fatiha's ayah 1 IS the
   Basmala; At-Tawba (9) has none. Surahs 95/97 store a shadda variant of
   the first word, so the prefix is taken verbatim from the stored text. */
export function splitBasmala(surahIdx, ayahText) {
  const text = safeStr(ayahText, "");
  if (surahIdx === 0 || surahIdx === 8 || !text) return { basmala: null, rest: text };
  const words = text.split(" ");
  if (words.length > 4 && words[0].includes("سْمِ") && words[1].includes("ٱللَّهِ")
      && words[2].includes("ٱلرَّحْمَٰنِ") && words[3].includes("ٱلرَّحِيمِ"))
    return { basmala: words.slice(0, 4).join(" "), rest: words.slice(4).join(" ") };
  return { basmala: null, rest: text };
}

/* ---- progress merge: local + server, nothing silently vanishes.
   Unions for saved lists, max for lifetime counters, min remaining for
   adhkar counters (more done wins), newer doc wins place/settings/lastRead. */
export function mergeProgress(local, remote) {
  const a = isObj(local) ? local : {}, b = isObj(remote) ? remote : {};
  const newer = (Date.parse(b.updatedAt) || 0) > (Date.parse(a.updatedAt) || 0) ? b : a;
  const counts = { ...safeCounts(b.counts) };
  for (const [k, n] of Object.entries(safeCounts(a.counts)))
    counts[k] = k in counts ? Math.min(counts[k], n) : n;
  const bm = new Map();
  for (const [s, i] of [...safeBookmarks(b.bookmarks), ...safeBookmarks(a.bookmarks)])
    bm.set(s + ":" + i, [s, i]);
  return {
    name: safeStr(newer.name) || safeStr(a.name) || safeStr(b.name),
    place: coarsePlace(isObj(newer.place) ? newer.place : (isObj(a.place) ? a.place : b.place || null)),
    adhkarDone: Math.max(safeInt(a.adhkarDone), safeInt(b.adhkarDone)),
    memIdx: Math.max(safeInt(a.memIdx), safeInt(b.memIdx)),
    learnIdx: Math.max(safeInt(a.learnIdx), safeInt(b.learnIdx)),
    counts, bookmarks: [...bm.values()],
    lastRead: safeLastRead(newer.lastRead) || safeLastRead(a.lastRead) || safeLastRead(b.lastRead),
    savedLearn: safeIndexList([...(Array.isArray(b.savedLearn) ? b.savedLearn : []),
      ...(Array.isArray(a.savedLearn) ? a.savedLearn : [])]),
    theme: safeTheme(newer.theme), font: safeFont(newer.font),
    notif: !!(a.notif || b.notif),
    updatedAt: new Date(Math.max(Date.parse(a.updatedAt) || 0,
      Date.parse(b.updatedAt) || 0, Date.now())).toISOString(),
  };
}

// window.PLACES comes from places.js (classic script, loaded before the bundle).
export const PL = (typeof window !== "undefined" && window.PLACES) || {
  countries: [["DZ", "Algeria", "DZD"]],
  subs: { DZ: [["16", "الجزائر"]] },
  cities: [["الجزائر", "DZ", "16", 36.7538, 3.0588, "Africa/Algiers"]],
};
export const countryOf = c => PL.countries.find(x => x[0] === c) || [c, c, ""];
export function defaultPlace(cityIdx) {
  const old = CITIES[cityIdx] || CITIES[0];
  return { city: old[0], country: "DZ", prov: "16",
    lat: coarseCoord(old[1]), lng: coarseCoord(old[2]), tz: old[3] };
}
/* GPS tap -> nearest known city, using THAT CITY's coordinates
   (rounded), never the raw GPS fix. Returns null if no city data. */
export function placeFromCoords(la, lo) {
  if (!Number.isFinite(+la) || !Number.isFinite(+lo)) return null;
  let best = null, bd = 1e18;
  for (const c of PL.cities) {
    const d = (c[3] - la) ** 2 + (c[4] - lo) ** 2;
    if (d < bd) { bd = d; best = c; }
  }
  if (!best) return null;
  return { city: best[0], country: best[1], prov: best[2],
    lat: coarseCoord(best[3]), lng: coarseCoord(best[4]), tz: best[5] };
}
export function placeLabel(p) {
  const sub = (PL.subs[p.country] || []).find(x => x[0] === p.prov);
  return p.city + (sub && sub[1] !== p.city ? " · " + sub[1] : "") + " · " + countryOf(p.country)[1];
}
export const currencyOf = p => countryOf(p.country)[2] || "";

export function methodFor(cc) {
  const M = { DZ:[18,17,"الجزائر",1], TN:[18,18,"تونس",1], MA:[18,17,"المغرب",1], EG:[19.5,17.5,"مصر",1],
    SA:[18.5,90,"أم القرى",1], AE:[18.2,18.2,"الإمارات",1], QA:[18,90,"قطر",1], KW:[18,17.5,"الكويت",1],
    TR:[18,17,"تركيا (ديانت)",2], PK:[18,18,"كراتشي",2], IN:[18,18,"كراتشي",2], BD:[18,18,"كراتشي",2],
    US:[15,15,"ISNA",1], CA:[15,15,"ISNA",1], MY:[20,18,"ماليزيا",1], ID:[20,18,"إندونيسيا",1], SG:[20,18,"سنغافورة",1] };
  return M[cc] || [18, 17, "رابطة العالم الإسلامي", 1];
}
const D2R = Math.PI / 180, R2D = 180 / Math.PI;
export function qibla(lat, lng) {
  const f = lat * D2R, l = (39.8262 - lng) * D2R;
  const b = Math.atan2(Math.sin(l), Math.cos(f) * Math.tan(21.4225 * D2R) - Math.sin(f) * Math.cos(l)) / D2R;
  return (b + 360) % 360;
}

/* prayer calc (ported from lib/prayer.js, Algeria 18/17) */
function sunPos(jd) {
  const d = jd - 2451545, g = (357.529 + 0.98560028 * d) % 360, q = (280.459 + 0.98564736 * d) % 360;
  const L = (q + 1.915 * Math.sin(g * D2R) + 0.020 * Math.sin(2 * g * D2R)) % 360, e = 23.439 - 0.00000036 * d;
  const ra = Math.atan2(Math.cos(e * D2R) * Math.sin(L * D2R), Math.cos(L * D2R)) * R2D / 15;
  const decl = Math.asin(Math.sin(e * D2R) * Math.sin(L * D2R)) * R2D;
  let eqt = q / 15 - ((ra % 24) + 24) % 24;
  if (eqt > 12) eqt -= 24; if (eqt < -12) eqt += 24;
  return { decl, eqt };
}
function hourAngle(alt, lat, decl) {
  const c = (Math.sin(alt * D2R) - Math.sin(lat * D2R) * Math.sin(decl * D2R)) / (Math.cos(lat * D2R) * Math.cos(decl * D2R));
  return (c < -1 || c > 1) ? null : Math.acos(c) * R2D / 15;
}
function tzOff(tz, date) {
  try {
    const p = new Intl.DateTimeFormat("en-US", { timeZone: tz, hourCycle: "h23", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit" })
      .formatToParts(date).reduce((a, x) => (a[x.type] = x.value, a), {});
    return (Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute, +p.second) - date.getTime()) / 3600000;
  } catch (e) { return -date.getTimezoneOffset() / 60; }
}
export function prayerTimes(date, p) {
  const lat = p.lat, lng = p.lng, tz = p.tz, [fajrA, ishaA, , asrF] = methodFor(p.country);
  const noonUTC = Date.UTC(date.getFullYear(), date.getMonth(), date.getDate(), 12);
  const { decl, eqt } = sunPos(noonUTC / 86400000 + 2440587.5), off = tzOff(tz, date);
  const transit = 12 - eqt - lng / 15 + off, day0 = Date.UTC(date.getFullYear(), date.getMonth(), date.getDate());
  const toD = h => h === null ? null : new Date(day0 + Math.round((h - off) * 3600) * 1000), ha = a => hourAngle(a, lat, decl);
  const asrAlt = Math.atan(1 / (asrF + Math.tan(Math.abs(lat - decl) * D2R))) * R2D, sunHA = ha(-0.833);
  const sunrise = sunHA === null ? null : transit - sunHA, maghrib = sunHA === null ? null : transit + sunHA;
  const night = (sunrise === null || maghrib === null) ? null : 24 - (maghrib - sunrise);
  const fajr = ha(-fajrA) !== null ? transit - ha(-fajrA) : (night ? sunrise - (fajrA / 60) * night : null);
  const isha = ishaA > 30 ? (maghrib === null ? null : maghrib + ishaA / 60)
    : (ha(-ishaA) !== null ? transit + ha(-ishaA) : (night ? maghrib + (ishaA / 60) * night : null));
  return { fajr: toD(fajr), sunrise: toD(sunrise), dhuhr: toD(transit),
    asr: ha(asrAlt) === null ? null : toD(transit + ha(asrAlt)), maghrib: toD(maghrib), isha: toD(isha) };
}
export const PKEYS = [["fajr","الفجر"],["sunrise","الشروق"],["dhuhr","الظهر"],["asr","العصر"],["maghrib","المغرب"],["isha","العشاء"]];
export function fmtTime(d, tz) {
  if (!d) return "—";
  try { return new Intl.DateTimeFormat("ar-DZ", { timeZone: tz, hour: "numeric", minute: "2-digit" }).format(d); }
  catch (e) { return d.toLocaleTimeString("ar-DZ", { hour: "numeric", minute: "2-digit" }); }
}
export function hijri(d, tz) {
  try { return new Intl.DateTimeFormat("ar-DZ-u-ca-islamic", { timeZone: tz, day: "numeric", month: "long", year: "numeric", weekday: "long" }).format(d); }
  catch (e) { return ""; }
}
export function greg(d, tz) {
  try { return new Intl.DateTimeFormat("ar-DZ", { timeZone: tz, day: "numeric", month: "long", year: "numeric" }).format(d); }
  catch (e) { return d.toDateString(); }
}
// next + previous prayer (for the countdown ring fraction)
export function nextPrayer(now, p) {
  const times = prayerTimes(now, p);
  const list = PKEYS.map(([k, n]) => ({ k, n, at: times[k] })).filter(x => x.at);
  let next = list.find(x => x.at > now), prev = [...list].reverse().find(x => x.at <= now);
  if (!next) {
    const t2 = prayerTimes(new Date(now.getTime() + 86400000), p);
    next = { k: "fajr", n: "الفجر", at: t2.fajr };
  }
  if (!prev) {
    const t0 = prayerTimes(new Date(now.getTime() - 86400000), p);
    prev = { k: "isha", n: "العشاء", at: t0.isha };
  }
  return { times, next, prev };
}
export const NATIVE = (typeof window !== "undefined" && window.NurNative) || null;
export function shareText(text, toast) {
  // Android app: native share sheet (WebView has no navigator.share).
  // The url argument stays "" always: share text carries no link.
  if (NATIVE && NATIVE.shareText) { try { if (NATIVE.shareText("نور الصدقة", text, "")) return; } catch (e) {} }
  if (navigator.share) navigator.share({ title: "نور الصدقة", text })
    .catch(e => { if (!e || e.name !== "AbortError") copyText(text, toast); });
  else copyText(text, toast);
}
export function copyText(text, toast) {
  if (NATIVE && NATIVE.copyText) { try { if (NATIVE.copyText(text)) { toast && toast("نُسخ النص ✓"); return; } } catch (e) {} }
  if (navigator.clipboard && navigator.clipboard.writeText)
    navigator.clipboard.writeText(text).then(() => toast && toast("نُسخ النص ✓")).catch(() => fallbackCopy(text, toast));
  else fallbackCopy(text, toast);
}
function fallbackCopy(text, toast) {
  try {
    const ta = document.createElement("textarea");
    ta.value = text; ta.style.position = "fixed"; ta.style.opacity = "0";
    document.body.appendChild(ta); ta.select(); ta.setSelectionRange(0, text.length);
    const ok = document.execCommand("copy"); ta.remove();
    toast && toast(ok ? "نُسخ النص ✓" : text);
  } catch (e) { toast && toast(text); }
}
// Save a PNG/JPEG dataURL: native gallery in app, download in browser.
export function saveImageDataUrl(dataUrl, name, toast) {
  if (NATIVE && NATIVE.saveImage) { try { NATIVE.saveImage(dataUrl, name); return; } catch (e) {} }
  const a = document.createElement("a"); a.download = name; a.href = dataUrl; a.click();
  toast && toast("حُمّلت الصورة ✓");
}
export function shareImageDataUrl(dataUrl, name, text, toast) {
  if (NATIVE && NATIVE.shareImage) { try { NATIVE.shareImage(dataUrl, name, text || ""); return; } catch (e) {} }
  fetch(dataUrl).then(r => r.blob()).then(async blob => {
    const f = new File([blob], name, { type: blob.type || "image/png" });
    if (navigator.canShare && navigator.canShare({ files: [f] })) {
      try { await navigator.share({ files: [f], title: "نور الصدقة", text: text || "" }); return; } catch (e) { if (e && e.name === "AbortError") return; }
    }
    saveImageDataUrl(dataUrl, name, toast);
    toast && toast("المشاركة المباشرة غير متاحة هنا — حُمّلت الصورة");
  }).catch(() => saveImageDataUrl(dataUrl, name, toast));
}
// Bundled library asset (assets-pack/...): native gallery/share/wallpaper in app.
export function saveAsset(rel, name, toast) {
  if (NATIVE && NATIVE.saveAsset) { try { NATIVE.saveAsset("assets-pack/" + rel, name); return; } catch (e) {} }
  const a = document.createElement("a"); a.href = "assets-pack/" + rel; a.download = name; a.target = "_blank"; a.rel = "noopener"; a.click();
  toast && toast("يُحمَّل الملف…");
}
export async function shareAsset(rel, name, text, toast) {
  if (NATIVE && NATIVE.shareAsset) { try { NATIVE.shareAsset("assets-pack/" + rel, name, text || ""); return; } catch (e) {} }
  // Web: share the actual image file when the browser allows it, else
  // download it — never silently share only text pretending it was the image.
  try {
    const r = await fetch("assets-pack/" + rel);
    if (!r.ok) throw new Error("asset");
    const blob = await r.blob();
    const f = new File([blob], name, { type: blob.type || "image/jpeg" });
    if (navigator.canShare && navigator.canShare({ files: [f] })) {
      await navigator.share({ files: [f], title: "نور الصدقة", text: text || "" });
      return;
    }
    throw new Error("no-file-share");
  } catch (e) {
    if (e && e.name === "AbortError") return;
    saveAsset(rel, name, toast);
    toast && toast("المشاركة المباشرة غير متاحة هنا — حُمّلت الصورة");
  }
}
export function setWallpaper(rel, toast) {
  if (NATIVE && NATIVE.setWallpaper) { try { NATIVE.setWallpaper("assets-pack/" + rel); return; } catch (e) {} }
  saveAsset(rel, rel.split("/").pop(), toast);
  toast && toast("حُمّلت الصورة — عيّنها خلفية من المعرض");
}
export function saveTextFile(content, name, toast) {
  if (NATIVE && NATIVE.saveTextFile) { try { if (NATIVE.saveTextFile(content, name)) return; } catch (e) {} }
  const a = document.createElement("a");
  a.href = URL.createObjectURL(new Blob([content], { type: "application/json" }));
  a.download = name; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 4000);
  toast && toast("حُمّلت النسخة الاحتياطية ✓");
}
export function openExternal(url) {
  if (NATIVE && NATIVE.openUrl) { try { if (NATIVE.openUrl(url)) return; } catch (e) {} }
  window.open(url, "_blank", "noopener");
}
export function pickImageNative() {
  return new Promise(resolve => {
    if (!NATIVE || !NATIVE.pickImage) { resolve(null); return; }
    window.__nurPickImage = (dataUrl, error) => { window.__nurPickImage = null; resolve(error ? null : dataUrl); };
    try { NATIVE.pickImage(); } catch (e) { resolve(null); }
  });
}
export function requestNativePermission(name) {
  return new Promise(resolve => {
    if (!NATIVE || !NATIVE.requestPermission) { resolve(false); return; }
    window.__nurPermission = (n, granted) => { if (n === name) { window.__nurPermission = null; resolve(!!granted); } };
    try {
      const r = NATIVE.requestPermission(name);
      if (r === "granted") resolve(true);
    } catch (e) { resolve(false); }
    setTimeout(() => resolve(false), 60000);
  });
}
// Schedule prayer notifications for the next 7 days (native alarms).
export function schedulePrayerNotifications(place) {
  if (!NATIVE || !NATIVE.scheduleNotifications) return false;
  const items = [];
  for (let d = 0; d < 7; d++) {
    const day = new Date(Date.now() + d * 86400000);
    const t = prayerTimes(day, place);
    for (const [k, n] of PKEYS) {
      if (k === "sunrise" || !t[k]) continue;
      if (t[k].getTime() > Date.now() + 30000)
        items.push({ at: t[k].getTime(), title: "حان وقت صلاة " + n, body: n + " — " + fmtTime(t[k], place.tz) + " · " + place.city });
    }
  }
  try { return NATIVE.scheduleNotifications(JSON.stringify(items)); } catch (e) { return false; }
}
export function cancelPrayerNotifications() {
  if (NATIVE && NATIVE.cancelNotifications) { try { NATIVE.cancelNotifications(); } catch (e) {} }
}
/* ---- account + progress sync (server api/auth.php + api/progress.php).
   Web app lives at /app/ so the API is ../api/ and uses the session cookie
   + CSRF. The Android WebView runs from file:// where the cookie cannot
   work (CORS/SameSite), so native login/register sends client:"android"
   and the server returns a bearer api_token; it is stored on-device and
   sent as Authorization: Bearer, no CSRF needed. If the server is
   unreachable, a cached account still opens offline and progress stays
   on-device until sync succeeds. */
export function apiBase() {
  if (typeof location === "undefined") return "api/";
  if (location.protocol === "http:" || location.protocol === "https:")
    return location.pathname.includes("/app/") ? "../api/" : "api/";
  return "https://nuralsadaqa.com/api/";
}
export const TOKEN_KEY = "nur_api_token";
export const safeApiToken = v => (typeof v === "string" && v.length >= 16
  && v.length <= 512 && /^[A-Za-z0-9._~+\/=\-]+$/.test(v)) ? v : null;
export function getApiToken() {
  try {
    if (apiTokenExpired()) { clearApiToken(); return null; }
    return safeApiToken(localStorage.getItem(TOKEN_KEY));
  } catch (e) { return null; }
}
export function setApiToken(token) {
  try {
    const safe = safeApiToken(token);
    if (safe) localStorage.setItem(TOKEN_KEY, safe);
    else { localStorage.removeItem(TOKEN_KEY); localStorage.removeItem(TOKEN_EXPIRY_KEY); }
  } catch (e) {}
}
export const clearApiToken = () => setApiToken(null);
/* Bearer expiry (v17.6, 30-day TTL + sliding refresh server-side):
   the server returns api_token_expires_at on login/register and
   whenever it extends the token. We keep that date next to the
   token so an expired token is dropped locally instead of being
   sent forever. Storage stays WebView localStorage (no native
   encrypted-storage bridge exists — see docs/V176-ENDPOINTS.md
   residual-risk note); allowBackup=false + bridge lockdown apply. */
export const TOKEN_EXPIRY_KEY = "nur_api_token_expires_at";
export function setApiTokenExpiry(iso) {
  try {
    const t = Date.parse(iso || "");
    if (Number.isFinite(t)) localStorage.setItem(TOKEN_EXPIRY_KEY, new Date(t).toISOString());
    else localStorage.removeItem(TOKEN_EXPIRY_KEY);
  } catch (e) {}
}
export function apiTokenExpired(now = Date.now()) {
  try {
    const v = localStorage.getItem(TOKEN_EXPIRY_KEY);
    if (!v) return false; // pre-17.6 token: server expiry still applies
    const t = Date.parse(v);
    return Number.isFinite(t) && t <= now;
  } catch (e) { return false; }
}
let csrfToken = "";
async function apiJson(path, opts = {}) {
  const token = getApiToken();
  // Cookie credentials only on the web (http/https, same-site session).
  // The Android WebView runs from file:// (Origin "null") and auths with
  // the bearer token instead: credentials:"include" there makes every
  // CORS response unreadable unless the server also sends
  // Allow-Credentials for "null" — the v17.3 first-run register bug
  // ("cannot connect to server" at preflight). The server now sends it
  // for already-installed builds; new builds must not ask for cookies
  // they can never use.
  const web = typeof location !== "undefined"
    && (location.protocol === "http:" || location.protocol === "https:");
  const r = await fetch(apiBase() + path,
    { credentials: web ? "include" : "omit", ...opts,
    headers: { "Content-Type": "application/json",
      ...(token ? { Authorization: "Bearer " + token } : {}),
      ...(opts.headers || {}) } });
  let data = null;
  try { data = await r.json(); } catch (e) { /* non-JSON = unreachable/404 */ }
  if (!data || typeof data !== "object") throw new Error("unreachable");
  if (data.csrf_token) csrfToken = data.csrf_token;
  if (safeApiToken(data.api_token)) setApiToken(data.api_token);
  if (data.api_token_expires_at) setApiTokenExpiry(data.api_token_expires_at);
  if (r.status === 401) clearApiToken(); // stale/revoked bearer never lingers
  return { status: r.status, data };
}
export async function authMe() {
  const res = await apiJson("auth.php?action=me");
  if (!res.data.user && getApiToken()) clearApiToken(); // bearer not accepted
  return res;
}
export async function authPost(action, fields = {}) {
  const nativeAuth = !!NATIVE && (action === "login" || action === "register");
  try {
    // No CSRF fetch with a bearer token, nor in the native shell at all
    // (file:// cannot hold the session cookie the CSRF token binds to).
    if (!csrfToken && !getApiToken() && !NATIVE)
      await apiJson("auth.php?action=csrf");
    return await apiJson("auth.php", { method: "POST", body: JSON.stringify({
      action, ...(csrfToken ? { csrf_token: csrfToken } : {}),
      ...(nativeAuth ? { client: "android" } : {}), ...fields }) });
  } finally {
    if (action === "logout" || action === "delete-account") clearApiToken();
  }
}
export const progressGet = () => apiJson("progress.php");
export async function progressSave(progress, baseRevision) {
  if (!csrfToken && !getApiToken() && !NATIVE)
    await apiJson("auth.php?action=csrf");
  const safeProgress = isObj(progress) && isObj(progress.place)
    ? { ...progress, place: coarsePlace(progress.place) } : progress;
  return apiJson("progress.php", { method: "POST", body: JSON.stringify({
    action: "save", ...(csrfToken ? { csrf_token: csrfToken } : {}),
    progress: safeProgress, schema_version: 1, base_revision: baseRevision,
    client_updated_at: new Date().toISOString() }) });
}
/* ---- update check (v17.6): gentle, dismissible, never blocking.
   Throttled to once/day (manual check bypasses), silent offline.
   forced is always false server-side; we ignore any forced flag
   anyway — prayer/Quran are never blocked by an update prompt. */
export function compareVersions(a, b) {
  const pa = String(a || "").split(".").map(x => parseInt(x, 10) || 0);
  const pb = String(b || "").split(".").map(x => parseInt(x, 10) || 0);
  for (let i = 0; i < 3; i++) {
    if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) > (pb[i] || 0) ? 1 : -1;
  }
  return 0;
}
export const UPDATE_CHECK_KEY = "updateCheckAt";
export const UPDATE_DISMISSED_KEY = "updateDismissedVersion";
export const UPDATE_NOTIFIED_KEY = "updateNotifiedVersion";
export async function checkForUpdate({ manual = false } = {}) {
  const now = Date.now();
  if (!manual) {
    const last = safeInt(store.get(UPDATE_CHECK_KEY, 0));
    if (last && now - last < 86400000) return null; // once/day
  }
  store.set(UPDATE_CHECK_KEY, now);
  try {
    const r = await fetch(apiBase() + "version.php?channel=stable",
      { headers: { Accept: "application/json" } });
    if (!r.ok) return null;
    const d = await r.json();
    const version = safeStr(d && d.app_version).trim();
    if (!/^\d+\.\d+\.\d+$/.test(version)) return null;
    if (compareVersions(version, APP_VERSION) <= 0) return { upToDate: true, version };
    const changelog = isObj(d.changelog) ? d.changelog : {};
    return { upToDate: false, version,
      changelog: { ar: safeStr(changelog.ar), en: safeStr(changelog.en), fr: safeStr(changelog.fr) },
      updateUrl: /^https:\/\/(www\.)?nuralsadaqa\.com\//.test(safeStr(d.update_url))
        ? safeStr(d.update_url) : SITE_URL + "/download/nuralsadaqa.apk",
      forced: false };
  } catch (e) { return null; } // offline: silent
}

// Server errors are English; the account form speaks Arabic only.
export function authErrorAr(status, data) {
  const e = safeStr(data && data.error);
  if (status === 401) return "البريد أو كلمة المرور غير صحيحة.";
  if (status === 429) return "محاولات كثيرة — انتظر قليلاً ثم حاول مجدداً.";
  if (/at least 10/.test(e)) return "كلمة المرور قصيرة — ١٠ أحرف على الأقل.";
  if (/too common/.test(e)) return "كلمة المرور شائعة جداً — اختر غيرها.";
  if (/email name/.test(e)) return "كلمة المرور يجب ألا تحتوي اسم بريدك.";
  if (/valid email/.test(e)) return "أدخل بريداً إلكترونياً صحيحاً.";
  if (/Unable to register/.test(e))
    return "تعذّر إنشاء الحساب بهذه البيانات — إن كان لديك حساب فسجّل دخولك.";
  return "حدث خطأ — حاول مجدداً، وإن استمر تواصل معنا عبر تيليغرام.";
}

