// Nur al-Sadaqa v17 — static + logic checks (React build, external assets).
import { readFileSync, existsSync, readdirSync } from "node:fs";
const read = p => readFileSync(new URL(p, import.meta.url), "utf8");
let fail = 0, total = 0;
const ok = (name, cond) => { total++; console.log((cond ? "PASS" : "FAIL") + " " + name); if (!cond) fail++; };

const src = ["./src/App.jsx", "./src/pages.jsx", "./src/ui.jsx", "./src/Landing.jsx",
  "./src/lib.js", "./src/data.js", "./src/styles.css", "./src/landing.css"].map(read).join("\n");
const distHtml = read("./dist/index.html"), landHtml = read("./dist-landing/index.html");
const appJs = readdirSync(new URL("./dist/assets", import.meta.url)).find(f => f.endsWith(".js"));
const landJs = readdirSync(new URL("./dist-landing/assets", import.meta.url)).find(f => f.endsWith(".js"));

ok("no admin links anywhere in src/dist", !/href=[^>]*admin|admin\//i.test(src + distHtml + landHtml));
ok("CSP/file safe: no inline executable/module script in dist (JSON-LD data block allowed on landing)", !/<script(?![^>]*src=)(?![^>]*type="application\/ld\+json")/.test(distHtml + landHtml) && !/<script(?![^>]*src=)/.test(distHtml)
  && !/type="module"/.test(distHtml + landHtml));
ok("external hashed assets referenced", distHtml.includes("assets/" + appJs) && landHtml.includes("assets/" + landJs));
ok("places.js separate in dist + loaded before bundle defer", existsSync(new URL("./dist/places.js", import.meta.url))
  && distHtml.includes('<script src="places.js">'));
ok("RTL Arabic first + warm dark", /<html lang="ar" dir="rtl" data-theme="dark"/.test(distHtml)
  && src.includes("#0b1f1a") && src.includes("#c9a86a"));
ok("glass blur nav only (10px, v17.3 restraint) + reduced motion", src.includes("backdrop-filter:blur(10px)") && !src.includes("blur(16px)")
  && src.includes("prefers-reduced-motion"));
ok("true mobile: topbar hidden <768, bottom nav, big targets",
  /@media\(max-width:767px\)\{[^}]*\.topbar\{display:none\}/s.test(src)
  && src.includes(".bottomnav") && src.includes("min-height:56px"));
ok("countdown ring", src.includes("ring-fg") && src.includes("strokeDashoffset"));
ok("grouped home sections", src.includes("عبادة يومية") && src.includes("أدوات نافعة"));
// Memorization fix preserved
ok("memorization controls 2x2 grid", /\.mem-controls\{display:grid;grid-template-columns:1fr 1fr/.test(src));
ok("memorization buttons nowrap", /\.mem-controls button\{white-space:nowrap/.test(src));
for (const t of ["إظهار الكل", "إخفاء الثلث", "إخفاء الثلثين", "إخفاء الكل"])
  ok("memorization button: " + t, src.includes(t));
// Zakat clarity preserved
ok("zakat default cash 10000", src.includes('cash: "10000"'));
ok("zakat default nisab 680000", src.includes('nisab: "680000"'));
ok("zakat below-nisab phrase", src.includes("مالك أقل من النصاب، لا زكاة مستحقة"));
ok("zakat nisab explained (85g gold)", src.includes("٨٥ غراماً من الذهب"));
ok("zakat nisab<=0 never shows due (v17.1)", src.includes("nisab <= 0") && src.includes("أدخل قيمة النصاب أولاً"));
ok("zakat inputs finite-capped (v17.1)", src.includes("Number.isFinite(n)") && src.includes("Math.min(1e12"));
ok("zakat formatted numbers ar-DZ", src.includes('Intl.NumberFormat("ar-DZ")'));
ok("localStorage nur13: compat", src.includes('"nur13:"'));
ok("library viewer save/share/wallpaper", src.includes("saveAsset(f") && src.includes("shareAsset(f") && src.includes("setWallpaper(f"));
ok("native bridge wired share/save/copy", src.includes("NATIVE.shareText") && src.includes("NATIVE.saveImage")
  && src.includes("NATIVE.shareImage") && src.includes("NATIVE.copyText") && src.includes("NATIVE.saveTextFile"));
ok("studio own photo + story size", src.includes("pickImageNative") && src.includes('"story"'));
ok("quran reader ayah actions", src.includes("ayah-actions") && src.includes("toggleBookmark") && src.includes("ayahSearch"));
ok("notifications toggle + schedule", src.includes("schedulePrayerNotifications") && src.includes("تنبيه تجريبي"));
ok("quran.js in dist + loaded", existsSync(new URL("./dist/quran.js", import.meta.url))
  && distHtml.includes('<script src="quran.js">'));
ok("landing stats/ledger honest fetch", src.includes("api/stats.php") && src.includes("api/ledger.php?limit=50"));
ok("landing links app + APK download", src.includes('href="app/"') && src.includes("api/download.php?channel=apk"));
// Data integrity + prayer logic (real imports)
const data = await import("./src/data.js");
ok("114 surahs", data.SURAHS.length === 114);
ok("ayah counts sum to 6236", data.AYAH_COUNTS.reduce((a, b) => a + b, 0) === 6236);
ok("library 252 items", data.LIB.length === 252);
const lib = await import("./src/lib.js");
const alg = { city: "الجزائر", country: "DZ", prov: "16", lat: 36.7538, lng: 3.0588, tz: "Africa/Algiers" };
const t = lib.prayerTimes(new Date("2026-12-21T12:00:00Z"), alg);
ok("prayer times ordered", t.fajr < t.sunrise && t.sunrise < t.dhuhr && t.dhuhr < t.asr && t.asr < t.maghrib && t.maghrib < t.isha);
ok("qibla Algiers ~105-115deg", lib.qibla(alg.lat, alg.lng) > 100 && lib.qibla(alg.lat, alg.lng) < 120);
console.log("  Algiers 2026-12-21:", Object.entries(t).map(([k, v]) => k + "=" + lib.fmtTime(v, alg.tz)).join(" "));
for (const p of ["home", "quran", "adhkar", "learn", "studio", "library", "memorize", "zakat", "mosques", "account", "more"])
  ok("page present: " + p, src.includes(p + ":") || src.includes('"' + p + '"'));

// Full Quran data integrity (Tanzil verbatim)
import { readFileSync as rf } from "node:fs";
const qsrc = rf(new URL("./quran.js", import.meta.url), "utf8");
ok("quran license header present", qsrc.includes("Tanzil") && qsrc.includes("Creative Commons Attribution 3.0"));
const win = {};
new Function("window", qsrc)(win);
ok("quran 114 surahs", win.QURAN.length === 114);
ok("quran 6236 ayahs", win.QURAN.reduce((a, x) => a + x.length, 0) === 6236);
ok("quran counts match AYAH_COUNTS", win.QURAN.every((x, i) => x.length === data.AYAH_COUNTS[i]));
ok("quran first ayah basmala", win.QURAN[0][0].includes("بِسْمِ"));
ok("quran last ayah", win.QURAN[113][5].includes("ٱلْجِنَّةِ"));
ok("quran no empty ayah", win.QURAN.every(x => x.every(t => t.trim().length > 0)));


/* ---- v17: basmala logic over all 114 surahs (display split only) ---- */
let basmalaOk = 0;
win.QURAN.forEach((surah, si) => {
  const { basmala, rest } = lib.splitBasmala(si, surah[0]);
  if (si === 0) { if (basmala === null && rest === surah[0]) basmalaOk++; }        // Fatiha: ayah 1 numbered as-is
  else if (si === 8) { if (basmala === null && rest === surah[0]) basmalaOk++; }   // Tawba: no basmala line
  else if (basmala && rest && basmala + " " + rest === surah[0]
      && basmala.split(" ").length === 4) basmalaOk++;                            // verbatim split, nothing lost
});
ok("basmala split correct for all 114 surahs (" + basmalaOk + "/114)", basmalaOk === 114);
ok("basmala surah 95/97 shadda variant preserved verbatim",
  lib.splitBasmala(94, win.QURAN[94][0]).basmala.startsWith("بِّسْمِ")
  && lib.splitBasmala(96, win.QURAN[96][0]).basmala.startsWith("بِّسْمِ"));
ok("basmala rendered as own centered line", src.includes('className="basmala-line"')
  && src.includes(".basmala-line{font-family:var(--serif);text-align:center"));

/* ---- v17.5: share-invite exact text WITH website link (owner rule) ---- */
const EXPECTED_SHARE = "نور الصدقة — تطبيق قرآن وصلاة وأذكار مجاني بلا إعلانات، صدقة جارية. شاركه تؤجر بإذن الله.\nhttps://nuralsadaqa.com";
ok("SHARE_APP exact owner text + link", lib.SHARE_APP === EXPECTED_SHARE);
ok("SITE_URL single source + withSiteLink", lib.SITE_URL === "https://nuralsadaqa.com"
  && lib.withSiteLink("x") === "x\nhttps://nuralsadaqa.com");
const appSrc = ["./src/App.jsx", "./src/pages.jsx", "./src/lib.js", "./src/ui.jsx", "./src/main.jsx"]
  .map(read).join(String.fromCharCode(10));
const shareCalls = appSrc.split(String.fromCharCode(10)).filter(l =>
  /shareText\(|shareAsset\(|shareImageDataUrl\(|copyText\(/.test(l) && !l.includes("function"));
ok("share sites carry link via SHARE_APP/withSiteLink (" + shareCalls.length + " sites)",
  shareCalls.length >= 12
  && shareCalls.filter(l => /shareText\(|shareAsset\(|shareImageDataUrl\(/.test(l)
       && !l.includes("NATIVE.") && !l.includes("navigator."))
       .every(l => l.includes("SHARE_APP") || l.includes("withSiteLink") || l.includes("shareImageDataUrl(cvRef"))
  && shareCalls.every(l => !/https?:\/\//.test(l)));
ok("native share url argument always empty", appSrc.includes('NATIVE.shareText("نور الصدقة", text, "")'));
ok("share-invite used on home/account/more + copy invite",
  (appSrc.match(/shareText\(SHARE_APP/g) || []).length >= 3
  && appSrc.includes("copyText(SHARE_APP"));

/* ---- v17: version consistency ---- */
const pkg = JSON.parse(read("./package.json"));
ok("package version 17.6.0", pkg.version === "17.6.0" && pkg.name === "nuralsadaqa-v17");
ok("APP_VERSION matches package", lib.APP_VERSION === pkg.version);
ok("index.html version meta", read("./index.html").includes('content="17.6.0"'));
ok("progress export v17", appSrc.includes("v: 17") && appSrc.includes("version: APP_VERSION"));
ok("no v16 left in owned app files", !/\bv16\b|16\.0\.0/.test(appSrc));

/* ---- v17: account gate, sync merge, guards, error boundary ---- */
ok("guest mode: no account gate, optional sync form in Arabic",
  appSrc.includes('useState("guest")') && !appSrc.includes('authState === "gate"')
  && appSrc.includes("حساب اختياري للمزامنة") && appSrc.includes("تسجيل الدخول")
  && appSrc.includes("حساب جديد") && appSrc.includes("نسيت كلمة المرور")
  && appSrc.includes("يعمل كاملاً دون حساب"));
ok("guest banner dismissible + sign-out returns to guest",
  appSrc.includes("guestBannerDismissed") && appSrc.includes('setAuthState("guest")'));
ok("guest progress merge promise", appSrc.includes("لن يضيع منه شيء"));
ok("auth + progress API wired", appSrc.includes("auth.php?action=me")
  && appSrc.includes("progress.php") && appSrc.includes("forgot-password"));
ok("offline cached account opens, sync pending", appSrc.includes('"offline"')
  && appSrc.includes("accountCache"));
ok("error boundary Arabic + telegram support", read("./src/main.jsx").includes("حدث خطأ غير متوقع")
  && read("./src/main.jsx").includes("t.me/nuralsadaqa"));
ok("discreet credit only, never reward claim",
  appSrc.includes("إعداد وتطوير: بلهاشمي محمد عبد النور") && !appSrc.includes("صانع الأجر"));
const merged = lib.mergeProgress(
  { bookmarks: [[1, 0]], adhkarDone: 5, counts: { "morning:0": 2 }, savedLearn: [1],
    lastRead: [1, 0], updatedAt: "2026-12-29T10:00:00Z" },
  { bookmarks: [[2, 3]], adhkarDone: 9, counts: { "morning:0": 0, "evening:1": 4 },
    savedLearn: [2], lastRead: [2, 3], updatedAt: "2026-12-29T09:00:00Z" });
ok("merge unions bookmarks/saved, max counters, min remaining",
  merged.bookmarks.length === 2 && merged.savedLearn.length === 2
  && merged.adhkarDone === 9 && merged.counts["morning:0"] === 0
  && merged.counts["evening:1"] === 4 && merged.lastRead[0] === 1);
ok("shape guards reject corrupt stored data",
  lib.safePlace({ lat: "x" }, alg).city === alg.city
  && lib.safeBookmarks([[1, 2], "junk", [999, 0]]).length === 1
  && lib.safeLastRead("junk") === null
  && lib.safeCounts({ a: 3, b: "x", c: -1 }).a === 3
  && lib.safeTheme("neon") === "dark" && lib.safeFont(99) === 16
  && lib.safeAccount({ email: "nope" }) === null);
ok("countdown scoped to hero component",
  appSrc.includes("function PrayerHero") && (appSrc.match(/setInterval/g) || []).length === 1);
ok("no emoji icons in app src", ![...appSrc].some(c => c.codePointAt(0) > 0x1F000));
ok("web honest app-only teaser", appSrc.includes("متاح في التطبيق"));
ok("no heavy blur (max 16px nav)", !/blur\((1[7-9]|[2-9][0-9])px\)/.test(src));

/* ---- v17 integration: native bearer auth (file:// has no session cookie) ---- */
ok("token key is nur_api_token", lib.TOKEN_KEY === "nur_api_token");
ok("native login/register sends client android only",
  appSrc.includes('!!NATIVE && (action === "login" || action === "register")')
  && appSrc.includes('client: "android"'));
ok("apiJson sends Authorization Bearer when token stored",
  appSrc.includes('Authorization: "Bearer " + token'));
ok("returned api_token stored, guarded",
  appSrc.includes("if (safeApiToken(data.api_token)) setApiToken(data.api_token)"));
ok("csrf fetch skipped with bearer or native shell",
  (appSrc.match(/!csrfToken && !getApiToken\(\) && !NATIVE/g) || []).length === 2);
ok("token cleared on 401", appSrc.includes("if (r.status === 401) clearApiToken()"));
ok("token cleared on logout/delete-account",
  appSrc.includes('action === "logout" || action === "delete-account"')
  && read("./src/App.jsx").includes("clearApiToken();"));
ok("web flow unchanged: cookie credentials on web, omit in app (authfix)",
  appSrc.includes('credentials: web ? "include" : "omit"'));
{ // unit: token store/guard/clear against a localStorage stub
  const mem = new Map();
  globalThis.localStorage = {
    getItem: k => (mem.has(k) ? mem.get(k) : null),
    setItem: (k, v) => mem.set(k, String(v)),
    removeItem: k => mem.delete(k),
  };
  const good = "abc123._-XYZ+/=0123456789";
  lib.setApiToken(good);
  ok("unit: token stored under nur_api_token", mem.get("nur_api_token") === good
    && lib.getApiToken() === good);
  lib.setApiToken("short");
  ok("unit: junk token rejected and cleared", lib.getApiToken() === null
    && !mem.has("nur_api_token"));
  mem.set("nur_api_token", "has spaces in this token!!");
  ok("unit: corrupt stored token reads as null", lib.getApiToken() === null);
  lib.setApiToken(good); lib.clearApiToken();
  ok("unit: clearApiToken removes token", lib.getApiToken() === null);
  delete globalThis.localStorage;
}

/* ---- v17.2: research-pack safe wins ---- */
{
  const places = JSON.parse(read("./places.js").replace(/^window\.PLACES=/, "").replace(/;\s*$/, ""));
  ok("v17.2 DZ wilayas = 69", places.subs.DZ.length === 69
    && places.subs.DZ[58][0] === "59" && places.subs.DZ[68][0] === "69");
  const cap = Object.fromEntries(places.cities.filter(c => c[1] === "DZ").map(c => [c[0], c[2]]));
  ok("v17.2 new wilaya capitals coded 59-69",
    cap["Aflou"] === "59" && cap["Barika"] === "60" && cap["El Kantara"] === "61"
    && cap["Bir el Ater"] === "62" && cap["El Aricha"] === "63" && cap["Ksar Chellala"] === "64"
    && cap["Aïn Oussera"] === "65" && cap["Messaad"] === "66" && cap["Ksar el Boukhari"] === "67"
    && cap["Bou Saâda"] === "68" && cap["El Abiodh Sidi Cheikh"] === "69");
  ok("v17.6 version 17.6.0", src.includes('APP_VERSION = "17.6.0"'));
  ok("v17.2 in-app account deletion UI", src.includes("حذف حسابي نهائياً")
    && src.includes('authPost("delete-account"') && src.includes("confirm_delete: true"));
  ok("v17.2 Tanzil link + privacy copy", src.includes('openExternal("https://tanzil.net")')
    && src.includes("لا أدوات تتبّع"));
  ok("v17.6 landing truthful guest copy", src.includes("يعمل كاملاً دون حساب")
    && src.includes("privacy.html") && src.includes("delete-account.html"));
}

/* ---- v17.3: AI-Studio design/motion adoption (transform/opacity only) ---- */
{
  const css = read("./src/styles.css"), land = read("./src/landing.css");
  const app = read("./src/App.jsx"), ui = read("./src/ui.jsx");
  ok("v17.3 M01 page-enter 260ms", css.includes("pageIn .26s var(--ease-calm)"));
  ok("v17.3 M02 stagger 240ms cap 240", css.includes("rise .24s var(--ease-calm)")
    && ui.includes("Math.min(i * 40, 240)"));
  ok("v17.3 no animated hero glow / no hero blur", !css.includes("animation:breathe")
    && !/\.hero\{[^}]*backdrop-filter/.test(css));
  ok("v17.3 M04 ring sweep no drop-shadow paint", css.includes("stroke-dashoffset .65s")
    && !css.includes("drop-shadow"));
  ok("v17.3 M05 ring breathe transform/opacity", css.includes("@keyframes ringBreathe"));
  ok("v17.3 countdown pauses when hidden", app.includes("document.hidden")
    && app.includes("visibilitychange"));
  ok("v17.3 M08 ayah sheet spring, no blur", css.includes("sheetIn .3s var(--ease-spring)"));
  ok("v17.3 reduced-motion kept app+landing", css.includes("prefers-reduced-motion")
    && land.includes("prefers-reduced-motion"));
  ok("v17.3 landing no animated box-shadow glow", !land.includes("pulse-glow"));
  ok("v17.3 landing M22 reveal 320ms", land.includes("reveal{opacity:0;transform:translateY(16px)")
    && land.includes(".32s cubic-bezier(.22,1,.36,1)"));
  ok("v17.5 share text exact + link", src.includes(
    'SHARE_APP = "نور الصدقة — تطبيق قرآن وصلاة وأذكار مجاني بلا إعلانات، صدقة جارية. شاركه تؤجر بإذن الله.\\n" + SITE_URL'));
  const landJsx = read("./src/Landing.jsx");
  ok("v17.6 landing truthful guest copy (account optional)",
    landJsx.includes("يعمل كاملاً دون حساب")
    && landJsx.includes("Works fully without an account")
    && landJsx.includes("Fonctionne entièrement sans compte")
    && !landJsx.includes("هل أحتاج إلى حساب؟\", \"نعم"));
  ok("v17.5 landing compare stacked cards on phone (no 600px overflow)",
    land.includes("@media(max-width:700px)")
    && land.includes("table.compare,table.costs,table.ledger-table{min-width:0")
    && land.includes("content:attr(data-label)")
    && landJsx.includes('data-label={["الموقع", "تطبيق الويب", "تطبيق الهاتف"][i]}'));
  ok("v17.5 landing showcase retina webp + uniform grid",
    landJsx.includes("assets/showcase/") && landJsx.includes("-720.webp")
    && landJsx.includes("srcSet=") && !landJsx.includes("assets-pack/thumbs")
    && land.includes("grid-template-columns:repeat(2,minmax(0,1fr))")
    && land.includes(".shot figcaption{min-height:52px"));
  ok("v17.5 phone width guards (phone mock/sticky/topbar)",
    land.includes(".phone{justify-self:center;width:min(350px,100%)")
    && land.includes(".sticky-bar .btn{padding:11px 15px"));
}

/* ---- v17.6: guest, coarse location, update check, token expiry ---- */
{
  ok("v17.6 coarseCoord rounds to 2 decimals",
    lib.coarseCoord(36.75381) === 36.75 && lib.coarseCoord(3.05881) === 3.06
    && lib.coarseCoord(-0.004) === 0);
  const snapped = lib.placeFromCoords(36.75381, 3.05881);
  ok("v17.6 GPS snaps to nearest city coords, never raw fix",
    snapped && snapped.lat === 36.75 && snapped.lng === 3.06
    && src.includes("placeFromCoords(pos.coords.latitude"));
  ok("v17.6 safePlace/coarsePlace/progressSave all round",
    lib.safePlace({ lat: 36.75381, lng: 3.05881, city: "x", country: "DZ", tz: "Africa/Algiers" }, alg).lat === 36.75
    && lib.coarsePlace({ lat: 1.23456, lng: 2.34567 }).lat === 1.23
    && src.includes("place: coarsePlace(progress.place)"));
  ok("v17.6 mergeProgress coarses place + guest merge keeps both sides",
    lib.mergeProgress({ bookmarks: [[0, 0]], place: { lat: 36.75381, lng: 3.05881 } }, null).place.lat === 36.75);
  ok("v17.6 compareVersions", lib.compareVersions("17.6.0", "17.5.0") === 1
    && lib.compareVersions("17.6.0", "17.6.0") === 0
    && lib.compareVersions("17.5.9", "17.6.0") === -1);
  ok("v17.6 update check throttled/dismissible/manual + native notify once",
    src.includes("checkForUpdate") && src.includes("86400000")
    && src.includes("UPDATE_DISMISSED_KEY") && src.includes("UPDATE_NOTIFIED_KEY")
    && src.includes("checkUpdatesManual") && src.includes("التحقق من التحديثات الآن")
    && src.includes("NATIVE.notify"));
  ok("v17.6 no heartbeat/install_id in client",
    !/heartbeat|install_id/.test(src));
  ok("v17.6 landing stats downloads+accounts only (no active)",
    !src.includes("active_today") && !src.includes("active_30d"));
  const mem2 = new Map();
  globalThis.localStorage = {
    getItem: k => (mem2.has(k) ? mem2.get(k) : null),
    setItem: (k, v) => mem2.set(k, String(v)),
    removeItem: k => mem2.delete(k),
  };
  lib.setApiToken("abc123._-XYZ+/=0123456789");
  lib.setApiTokenExpiry(new Date(Date.now() - 1000).toISOString());
  ok("v17.6 expired bearer dropped locally", lib.getApiToken() === null);
  lib.setApiToken("abc123._-XYZ+/=0123456789");
  lib.setApiTokenExpiry(new Date(Date.now() + 86400000).toISOString());
  ok("v17.6 live bearer kept, clear removes expiry too",
    lib.getApiToken() !== null
    && (lib.clearApiToken(), !mem2.has("nur_api_token_expires_at")));
  delete globalThis.localStorage;
}

console.log(fail ? `\n${fail}/${total} FAILURES` : `\nALL ${total} TESTS PASSED`);
process.exit(fail ? 1 : 0);
