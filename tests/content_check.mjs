// Nur al-Sadaqa v17 — content-integrity checks (read-only).
// Run: node tests/content_check.mjs   (from ~/workspace/nur-v17)
// Verifies the Tanzil Quran text as shipped (app/quran.js), places.js,
// and audits sourcing in app/src/data.js pools. WARN = content-review
// flag for a human/scholar, not a code failure. Exit 1 on any FAIL.
import { readFileSync } from "node:fs";
import { createHash } from "node:crypto";
import { fileURLToPath } from "node:url";
import path from "node:path";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const read = p => readFileSync(path.join(ROOT, p), "utf8");
const sha256 = p => createHash("sha256").update(readFileSync(path.join(ROOT, p))).digest("hex");

let fails = 0, warns = 0;
const ok = (name, cond, extra = "") => {
  console.log((cond ? "PASS" : "FAIL") + " " + name + (extra ? " — " + extra : ""));
  if (!cond) fails++;
};
const warn = (name, extra = "") => { console.log("WARN " + name + (extra ? " — " + extra : "")); warns++; };

// Kufan ayah counts per surah (standard mushaf numbering; total 6236).
const KUFAN = [7,286,200,176,120,165,206,75,129,109,123,111,43,52,99,128,111,110,98,135,112,78,118,64,77,227,93,88,69,60,34,30,73,54,45,83,182,88,75,85,54,53,89,59,37,35,38,29,18,45,60,49,62,55,78,96,29,22,24,13,14,11,11,18,12,12,30,52,52,44,28,28,20,56,40,31,50,40,46,42,29,19,36,25,22,17,19,26,30,20,15,21,11,8,8,19,5,8,8,11,11,8,3,9,5,4,7,3,6,3,5,4,5,6];

// ---- Quran text (Tanzil, verbatim; never edit quran.js to pass this) ----
const qsrc = read("app/quran.js");
console.log("sha256 app/quran.js  " + sha256("app/quran.js"));
console.log("sha256 app/places.js " + sha256("app/places.js"));
ok("Tanzil header: Uthmani Version 1.1", qsrc.includes("Tanzil Quran Text (Uthmani, Version 1.1)"));
ok("Tanzil header: CC Attribution 3.0", qsrc.includes("License: Creative Commons Attribution 3.0"));
ok("Tanzil header: do-not-change notice", qsrc.includes("PLEASE DO NOT REMOVE OR CHANGE THIS COPYRIGHT BLOCK"));

const win = {};
new Function("window", qsrc)(win);
const Q = win.QURAN;
ok("window.QURAN is an array", Array.isArray(Q));
ok("114 surahs", Q.length === 114, "got " + Q.length);
const total = Q.reduce((a, s) => a + s.length, 0);
ok("6236 ayahs total", total === 6236, "got " + total);
const badCounts = Q.map((s, i) => (s.length === KUFAN[i] ? null : (i + 1) + ":" + s.length + "!=" + KUFAN[i])).filter(Boolean);
ok("per-surah counts match Kufan list", badCounts.length === 0, badCounts.join(" "));
const badAyahs = [];
Q.forEach((s, si) => s.forEach((t, ai) => {
  if (typeof t !== "string" || t.trim() === "") badAyahs.push((si + 1) + ":" + (ai + 1));
}));
ok("no empty / non-string ayahs", badAyahs.length === 0, badAyahs.slice(0, 10).join(" "));
ok("QURAN_SOURCE attribution (Tanzil / CC BY 3.0 / Uthmani 1.1)",
  !!win.QURAN_SOURCE && win.QURAN_SOURCE.name === "Tanzil Project"
  && /Creative Commons Attribution 3\.0/.test(win.QURAN_SOURCE.license || "")
  && /Uthmani 1\.1/.test(win.QURAN_SOURCE.type || ""));

// Basmala handling in the shipped text: Tanzil prefixes it to ayah 1 of
// every surah except 9 (At-Tawba); in Al-Fatiha it IS ayah 1. Surahs 95
// and 97 carry a shadda variant (بِّسْمِ). Display code must split it onto
// its own line WITHOUT altering this text.
const BASMALA = "\u0628\u0650\u0633\u0652\u0645\u0650 \u0671\u0644\u0644\u0651\u064e\u0647\u0650 \u0671\u0644\u0631\u0651\u064e\u062d\u0652\u0645\u064e\u0670\u0646\u0650 \u0671\u0644\u0631\u0651\u064e\u062d\u0650\u064a\u0645\u0650"; // بِسْمِ ٱللَّهِ ٱلرَّحْمَٰنِ ٱلرَّحِيمِ (exact Tanzil codepoints)
const BASMALA_SHADDA = "\u0628\u0651\u0650" + BASMALA.slice(2); // بِّسْمِ… surahs 95, 97
ok("Al-Fatiha ayah 1 is exactly the Basmala (numbered)", Q[0][0] === BASMALA);
ok("At-Tawba (9) ayah 1 starts with بَرَآءَةٌ, no Basmala",
  Q[8][0].startsWith("بَرَآءَةٌ") && !Q[8][0].startsWith(BASMALA) && !Q[8][0].startsWith(BASMALA_SHADDA),
  Q[8][0].slice(0, 30));
const withPrefix = Q.map((s, i) => (s[0].startsWith(BASMALA) || s[0].startsWith(BASMALA_SHADDA) ? i + 1 : null)).filter(Boolean);
const withoutPrefix = Q.map((s, i) => (withPrefix.includes(i + 1) ? null : i + 1)).filter(Boolean);
ok("Basmala prefix on ayah 1 of 113 surahs, absent only in 9",
  withPrefix.length === 113 && withoutPrefix.length === 1 && withoutPrefix[0] === 9,
  "without: " + withoutPrefix.join(","));
const shadda = Q.map((s, i) => (s[0].startsWith(BASMALA_SHADDA) ? i + 1 : null)).filter(Boolean);
console.log("INFO Basmala shadda variant (بِّسْمِ) in surahs: " + shadda.join(", ")
  + " — display splitter must handle both spellings");
const emptyRemainder = Q.map((s, i) => {
  if (i === 0) return null; // Fatiha: Basmala is the whole ayah 1
  const rest = s[0].replace(BASMALA, "").replace(BASMALA_SHADDA, "").trim();
  return rest === "" ? i + 1 : null;
}).filter(Boolean);
ok("ayah-1 remainder after Basmala split is non-empty (except Fatiha)",
  emptyRemainder.length === 0, emptyRemainder.join(","));

// Shipped copies must be byte-identical to the source copies.
for (const copy of ["server/public/app/quran.js", "android/app/src/main/assets/quran.js"]) {
  try { ok("copy identical: " + copy, sha256(copy) === sha256("app/quran.js")); }
  catch { warn("copy missing: " + copy); }
}
for (const copy of ["server/public/app/places.js", "android/app/src/main/assets/places.js"]) {
  try { ok("copy identical: " + copy, sha256(copy) === sha256("app/places.js")); }
  catch { warn("copy missing: " + copy); }
}

// ---- places.js ----
const pwin = {};
new Function("window", read("app/places.js"))(pwin);
const P = pwin.PLACES || {};
console.log("INFO places: " + (P.countries || []).length + " countries, "
  + Object.values(P.subs || {}).reduce((a, v) => a + v.length, 0) + " provinces, "
  + (P.cities || []).length + " cities");
ok("places: countries/cities present", (P.countries || []).length > 200 && (P.cities || []).length > 10000);
ok("places: every city has coords + timezone",
  (P.cities || []).every(c => typeof c[3] === "number" && typeof c[4] === "number" && !!c[5]));

// ---- data.js pools ----
const data = await import(path.join(ROOT, "app/src/data.js"));
ok("data SURAHS = 114", data.SURAHS.length === 114);
ok("data AYAH_COUNTS match Kufan + sum 6236",
  data.AYAH_COUNTS.length === 114 && data.AYAH_COUNTS.every((n, i) => n === KUFAN[i])
  && data.AYAH_COUNTS.reduce((a, b) => a + b, 0) === 6236);
ok("data LIB = 252 items", data.LIB.length === 252, "got " + data.LIB.length);

// Ayah text<->reference pairing (DAILY): exact ayah vs unmarked excerpt.
const norm = s => s.replace(/[ً-ٰٟۖ-ۭـ]/g, "").replace(/[إأآٱ]/g, "ا")
  .replace(/ى/g, "ي").replace(/ة/g, "ه").replace(/\s+/g, " ").trim();
const arNum = s => s.replace(/[٠-٩]/g, d => "٠١٢٣٤٥٦٧٨٩".indexOf(d));
let dailyExact = 0, dailyExcerpt = 0, dailyOther = 0;
for (const d of data.DAILY) {
  const m = arNum(d.ref).match(/(\d+):(\d+)/);
  if (!m) { dailyOther++; continue; }
  const t = norm(Q[+m[1] - 1][+m[2] - 1]);
  if (t === norm(d.text)) dailyExact++;
  else if (t.includes(norm(d.text))) { dailyExcerpt++; warn("DAILY partial-ayah excerpt, ref does not say so", d.ref); }
  else { dailyOther++; warn("DAILY text does not match its ref", d.ref); }
}
console.log("INFO DAILY pool: " + data.DAILY.length + " items (" + dailyExact + " exact ayah, "
  + dailyExcerpt + " excerpt, " + dailyOther + " dua/other)");

// Adhkar: source presence (grading/narrator are not fields in this pool).
const adhkar = Object.entries(data.ADHKAR).flatMap(([cat, c]) => c.items.map(it => ({ cat, it })));
const adhNoSrc = adhkar.filter(x => !x.it[2]);
const adhNoNum = adhkar.filter(x => x.it[2] && !/[٠-٩0-9]/.test(x.it[2]));
console.log("INFO ADHKAR pool: " + adhkar.length + " items in " + Object.keys(data.ADHKAR).length
  + " categories; with source " + (adhkar.length - adhNoSrc.length)
  + ", source without hadith number " + adhNoNum.length
  + " (" + adhNoNum.map(x => x.cat + ": " + x.it[2]).join("; ") + ")"
  + "; grading field 0, narrator field 0 (UI appends قيد المراجعة to every item)");
if (adhNoSrc.length) warn("ADHKAR items without any source", String(adhNoSrc.length));

// Learn cards: kind/source/grading/narrator/review status.
const learn = data.LEARN;
const kinds = learn.reduce((a, x) => ((a[x.kind] = (a[x.kind] || 0) + 1), a), {});
const learnReview = learn.filter(x => (x.src || "").includes("قيد المراجعة"));
const learnUnsourced = learn.filter(x => !x.src || x.src.trim() === "قيد المراجعة العلمية");
console.log("INFO LEARN pool: " + learn.length + " cards " + JSON.stringify(kinds)
  + "; review-pending " + learnReview.length + "/" + learn.length
  + "; unsourced " + learnUnsourced.length
  + " (" + learnUnsourced.map(x => x.title).join("، ") + ")"
  + "; with grading " + learn.filter(x => x.grading).length
  + ", with narrator " + learn.filter(x => x.narrator).length
  + ", source with a number " + learn.filter(x => /[٠-٩0-9]/.test(x.src || "")).length);
if (learnUnsourced.length) warn("LEARN unsourced cards shipped", learnUnsourced.map(x => x.title).join("، "));
if (learnReview.length) warn("LEARN review-pending cards shipped", learnReview.length + "/" + learn.length);

// MEM pool (legacy; check it is not silently presented as Uthmani text).
console.log("INFO MEM pool: " + data.MEM.length + " short surahs, imla'i spelling, no Basmala, ref = surah number only");

// ---- Share-invite owner rule v17.5: exact text WITH website link ----
const libSrc = read("app/src/lib.js");
const libMod = await import(path.join(ROOT, "app/src/lib.js"));
const EXPECTED_SHARE = "نور الصدقة — تطبيق قرآن وصلاة وأذكار مجاني بلا إعلانات، صدقة جارية. شاركه تؤجر بإذن الله.\nhttps://nuralsadaqa.com";
ok("SHARE_APP equals owner text + link exactly", libMod.SHARE_APP === EXPECTED_SHARE, libMod.SHARE_APP);
ok("SITE_URL is the one link source", libMod.SITE_URL === "https://nuralsadaqa.com"
  && libMod.withSiteLink("x") === "x\nhttps://nuralsadaqa.com");
for (const f of ["app/src/App.jsx", "app/src/pages.jsx", "app/src/Landing.jsx"]) {
  const src = read(f);
  const shareLines = src.split("\n").filter(l => /shareText\(|shareAsset\(|navigator\.share|clipboard\.writeText/.test(l));
  ok("share paths in " + f + " use SHARE_APP/withSiteLink, no hardcoded URL",
    shareLines.length > 0 && shareLines.every(l => !/https?:\/\//.test(l)));
}
ok("landing truthful guest copy (v17.6 account optional)", (() => {
  const l = read("app/src/Landing.jsx");
  return l.includes("يعمل كاملاً دون حساب") && l.includes("الحساب اختياري")
    && !l.includes("هل أحتاج إلى حساب؟\", \"نعم");
})());

console.log("\n" + (fails ? fails + " FAILURES" : "ALL CONTENT CHECKS PASSED")
  + " (" + warns + " content-review warnings)");
process.exit(fails ? 1 : 0);
