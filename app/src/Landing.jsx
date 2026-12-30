import React, { useEffect, useRef, useState } from "react";
import { nextPrayer, fmtTime, hijri, qibla, PKEYS, SHARE_APP, coarseCoord, compareVersions } from "./lib.js";
import { DAILY } from "./data.js";

/* Nur al-Sadaqa v17 — public landing (nuralsadaqa.com front door).
   Distinct from the web app (/app/) and the mobile app: this page is the
   attractive entrance + download funnel. Arabic-first RTL, honest numbers
   only, no public admin links, donations NOT collected here. */

const rise = i => ({ "--d": Math.min(i * 40, 240) + "ms" }); // M02/M22 stagger cap
const fmt = new Intl.NumberFormat("ar-EG");
const ALGIERS = { city: "الجزائر", country: "DZ", prov: "16", lat: 36.75, lng: 3.06, tz: "Africa/Algiers" };
const DOWNLOAD_URL = "api/download.php?channel=apk";

/* ---- APK version: ONE source of truth ----------------------------------
   Read from api/version.php (app_version) and api/stats.php (apk.version /
   apk.sha256 / apk.size_bytes when the server publishes them). A fetched
   value is only shown when it is a real release >= the bundled fallback,
   so a stale server setting (e.g. an old 8.0.0 / 16.x) can never label
   the v17 download. Fallback is the v17 release itself. */
const FALLBACK_VERSION = "17.6.0";
function versionAtLeast(v, floor) {
  const p = String(v || "").trim().split(".").map(x => parseInt(x, 10));
  const f = floor.split(".").map(x => parseInt(x, 10));
  if (p.length < 2 || p.some(Number.isNaN)) return false;
  for (let i = 0; i < 3; i++) {
    if ((p[i] || 0) > (f[i] || 0)) return true;
    if ((p[i] || 0) < (f[i] || 0)) return false;
  }
  return true;
}
function fmtSize(bytes) {
  const n = Number(bytes);
  if (!Number.isFinite(n) || n <= 0) return null;
  return (n / 1048576).toFixed(1) + " MB";
}

function useReveal() {
  const ref = useRef(null);
  useEffect(() => {
    const els = ref.current ? ref.current.querySelectorAll(".reveal") : [];
    if (!("IntersectionObserver" in window)) { els.forEach(e => e.classList.add("in")); return; }
    const io = new IntersectionObserver(es => es.forEach(e => {
      if (e.isIntersecting) { e.target.classList.add("in"); io.unobserve(e.target); }
    }), { threshold: 0.1 });
    els.forEach(e => io.observe(e));
    return () => io.disconnect();
  }, []);
  return ref;
}

/* QR for https://nuralsadaqa.com/#download (generated once, embedded as a
   module matrix — no external QR service, no tracking pixel). */
const QR_ROWS = ["11111110110101110111101111111","10000010110001001110001000001","10111010010010001010101011101","10111010101000110111001011101","10111010001100101001001011101","10000010000001011111101000001","11111110101010101010101111111","00000000111110011111100000000","10110111010101011101001001011","11110101011111110011111110001","11110111111001000000111000110","01001100010100001010101000001","00111111110000110101000001100","10100000111110100101111000111","00000110111101001011101010111","10010001010100111010001010010","00111110100110100010110011010","01000001111010110100100101110","10001110101101111100110110100","00000101010101100110110000100","01110011111011101111111111100","00000000101110001001100011111","11111110101100101011101011010","10000010110001110010100011011","10111010011110000100111110110","10111010111110011001110011001","10111010101010101111000100101","10000010011001011010100001010","11111110100000110011100010010"];
function QrCode() {
  const n = QR_ROWS.length, quiet = 2, size = n + quiet * 2;
  let d = "";
  QR_ROWS.forEach((row, y) => {
    for (let x = 0; x < n; x++) if (row[x] === "1") d += `M${x + quiet} ${y + quiet}h1v1h-1z`;
  });
  return (
    <svg className="qr" viewBox={`0 0 ${size} ${size}`} role="img"
      aria-label="رمز QR لفتح صفحة تحميل نور الصدقة">
      <rect width={size} height={size} fill="#f3ead2" />
      <path d={d} fill="#0b1f1a" />
    </svg>
  );
}

function PhoneMock({ place, onLocate, locating, locateMsg }) {
  const [now, setNow] = useState(() => new Date());
  useEffect(() => { const t = setInterval(() => setNow(new Date()), 1000); return () => clearInterval(t); }, []);
  const { times, next } = nextPrayer(now, place);
  const remain = next.at ? Math.max(0, Math.floor((next.at - now) / 1000)) : 0;
  const cd = [remain / 3600, remain % 3600 / 60, remain % 60]
    .map(x => String(Math.floor(x)).padStart(2, "0")).join(":");
  return (
    <div className="phone rise" style={rise(3)}>
      <div className="phone-screen" role="img"
        aria-label={"مثال حي لواجهة التطبيق: مواقيت الصلاة في " + place.city}>
        <p className="ph-date">{hijri(now, place.tz)}</p>
        <p className="ph-next-label">الصلاة القادمة · {place.city}</p>
        <p className="ph-next">{next.n} <span dir="ltr">{fmtTime(next.at, place.tz)}</span></p>
        <p className="ph-count">متبقٍّ <span dir="ltr">{cd}</span></p>
        <div className="ph-rule"></div>
        <div className="ph-rows">
          {PKEYS.filter(([k]) => k !== "sunrise").map(([k, n]) => (
            <span key={k} className={k === next.k ? "on" : ""}>{n}
              <b dir="ltr">{fmtTime(times[k], place.tz)}</b></span>))}
        </div>
        <p className="ph-qibla">اتجاه القبلة من {place.city}: <b dir="ltr">{Math.round(qibla(place.lat, place.lng))}°</b></p>
      </div>
      <p className="phone-cap">مواقيت حقيقية محسوبة الآن — داخل التطبيق تُحسب لمدينتك أينما كنت، ودون إنترنت.</p>
      <button type="button" className="btn btn-ghost btn-small" onClick={onLocate} disabled={locating}>
        {locating ? "جارٍ تحديد موقعك…" : "احسبها لموقعي الحالي"}
      </button>
      {locateMsg && <p className="phone-cap" role="status">{locateMsg}</p>}
    </div>
  );
}

const WHY = [
  ["مجاني دائماً", "لا اشتراك، لا مزايا مدفوعة، لا نسخة «احترافية». كلّ ما في التطبيق لك كاملاً، اليوم وغداً بإذن الله."],
  ["بلا إعلانات وبلا تتبّع", "لا إعلانات تقطع ذكرك، ولا تتبّع لتصفّحك، ولا بيع لبياناتك. تقدّمك محفوظ على جهازك، والحساب اختياري للمزامنة فقط."],
  ["محتوى موثّق المصادر", "نصّ المصحف من مشروع تنزيل Tanzil برخصة CC BY، والأذكار والأحاديث بمصادرها، وما لم يُعتمد بعد يُعلَّم «قيد المراجعة»."],
  ["صدقة جارية", "صُنع ليبقى نفعه جارياً: تستعمله، تشاركه مع من تحبّ، فيصلك الأجر ويصلهم النور بإذن الله."],
];
const FEATURES = [
  ["مواقيت الصلاة والقبلة", "مواقيت مدينتك في أيّ بلد، عدّ تنازلي حيّ، تنبيه عند كلّ صلاة، اتجاه القبلة والتاريخ الهجري — دون إنترنت."],
  ["القرآن الكريم دون إنترنت", "المصحف كاملاً على هاتفك: ١١٤ سورة، بحث في الآيات، علامات، ومتابعة من حيث توقّفت."],
  ["الأذكار والأدعية", "أذكار الصباح والمساء والنوم وبعد الصلاة بمصادرها، مع عدّاد وتقدّم محفوظ على جهازك."],
  ["الحفظ والتعلّم", "حفظ بالإخفاء التدريجي للسور القصيرة، وبطاقات درس وحديث وحكمة متجدّدة بمصادرها."],
  ["المكتبة والاستوديو", "خلفيات وبطاقات أصلية داخل التطبيق، وصمّم بطاقة آية أو دعاء بصورتك أو ألوانك وشاركها."],
  ["الزكاة والمساجد", "حاسبة زكاة واضحة تشرح النصاب بعملة بلدك، وقسم مساجد يُفعَّل بالبيانات الموثّقة."],
];
/* Comparison: [feature, website, web app (account), mobile app, note]
   ✓ full · ◐ partial/preview · — not here. Truthful by design. */
const COMPARE = [
  ["مواقيت الصلاة والعدّ التنازلي", "✓", "✓", "✓", "هنا مثال حيّ، وفي التطبيق لمدينتك"],
  ["القرآن الكريم دون إنترنت", "—", "◐", "✓", "المصحف كاملاً داخل تطبيق الهاتف"],
  ["الأذكار والأدعية", "◐", "✓", "✓", "معاينة هنا، وعدّادات كاملة في التطبيق"],
  ["تعلّم وحفظ", "—", "✓", "✓", "بطاقات وحفظ بالإخفاء التدريجي"],
  ["العلامات ومتابعة القراءة", "—", "✓", "✓", "محفوظة على جهازك، وتُزامَن إن سجّلت دخولك"],
  ["اتجاه القبلة", "◐", "✓", "✓", "درجة الاتجاه هنا، وبوصلة في التطبيق"],
  ["منبّهات الصلاة والويدجت", "—", "—", "✓", "تنبيه عند كلّ صلاة على هاتفك"],
  ["التذكيرات", "—", "◐", "✓", "تذكيرات أذكار وورد يومي"],
  ["الإشعارات", "—", "—", "✓", "إشعارات صلاة دون استنزاف بطارية"],
  ["المكتبة والخلفيات", "◐", "✓", "✓", "تعيين الخلفية مباشرة من الهاتف"],
  ["الاستوديو الكامل", "—", "✓", "✓", "تصميم بطاقات للمشاركة"],
  ["الأطفال وكبار السنّ", "—", "◐", "✓", "خطّ كبير ووضع مبسّط في الهاتف"],
  ["النسخة الاحتياطية", "—", "✓", "✓", "تصدير واستيراد تقدّمك بنفسك"],
  ["حساب اختياري ومزامنة التقدم", "—", "✓", "✓", "دون حساب يعمل كل شيء؛ الحساب للمزامنة فقط"],
];
const MARK_LABEL = { "✓": "متوفّر", "◐": "جزئياً", "—": "غير متوفّر هنا" };
const INSTALL_STEPS = [
  "اضغط زرّ «تحميل APK» وانتظر اكتمال تحميل الملف.",
  "افتح الملف من إشعار التحميل أو من مجلّد «التنزيلات».",
  "إن طلب هاتفك السماح بالتثبيت من هذا المصدر، فعّله لهذا المتصفّح فقط — هذا إجراء أندرويد المعتاد لأيّ تطبيق خارج المتجر.",
  "اضغط «تثبيت»، ثم افتح نور الصدقة واختر مدينتك — يعمل كاملاً دون حساب، والحساب اختياري للمزامنة.",
  "فعّل تنبيهات الصلاة من قسم «المزيد» إن أردتها، وشارك التطبيق مع من تحبّ.",
];
const COSTS = [
  ["حساب مطوّر Apple", "$99 / سنة", "لازم لنشر التطبيق على App Store لأجهزة آيفون."],
  ["حساب مطوّر Google Play", "$25 مرة واحدة", "لازم لنشر التطبيق على متجر Play."],
  ["النطاق والاستضافة", "يُعلن عند التجديد", "nuralsadaqa.com وخادم الموقع والتطبيق."],
];
const FAQ = [
  ["هل التطبيق مجاني فعلاً؟", "نعم، مجاني دائماً: لا إعلانات، لا اشتراك، لا مزايا مدفوعة. هو صدقة جارية، لا منتج تجاري."],
  ["هل أحتاج إلى حساب؟", "لا. التطبيق يعمل كاملاً كضيف دون أي حساب، وتقدمك يُحفظ على جهازك. الحساب المجاني اختياري وفائدته فقط مزامنة تقدمك (علاماتك وأذكارك وحفظك ومدينتك) ليرجع إليك على أي جهاز. تقدر تصدّر تقدمك نسخة احتياطية بنفسك، وتحذف حسابك نهائياً من قسم «حسابي» في أي وقت إن أنشأته."],
  ["هل يجمع التطبيق بياناتي؟", "لا إعلانات، لا أدوات تتبّع، ولا بيع للبيانات. كضيف لا يُرسل تقدمك إلى أي خادم. وإن أنشأت حساباً اختيارياً، ما يُحفظ هو بريدك وتقدمك ومدينتك المختارة بإحداثيات تقريبية على مستوى المدينة فقط (لا إحداثيات GPS دقيقة أبداً)، لترجع إليك على أجهزتك. المواقيت والقبلة تُحسب على جهازك. التفاصيل في سياسة الخصوصية أسفل الصفحة، وحذف الحساب متاح في أي وقت."],
  ["لماذا يطلب هاتفي السماح بالتثبيت؟ وما فحص Play Protect؟",
    "لأنّ ملف APK يُثبَّت مباشرة من موقعنا لا من متجر Play، يطلب أندرويد إذنك ويفحص Play Protect الملف تلقائياً — هذا طبيعي لأيّ تطبيق خارج المتجر ولا يعني وحده وجود خطر. حمّل فقط من nuralsadaqa.com، وقارن بصمة SHA-256 المنشورة في قسم التحميل عند توفّرها، ولا تتجاوز أيّ تحذير إن جاءك الملف من مصدر آخر."],
  ["هل يعمل دون إنترنت؟", "نعم في تطبيق الهاتف: المصحف كاملاً والمواقيت والأذكار والمكتبة داخل التطبيق. الإنترنت لازم فقط للتحميل والتحديثات، ومزامنة حسابك إن أنشأته."],
  ["متى يصل إلى Google Play وآيفون؟", "قريباً بإذن الله — الشارتان في قسم التحميل غير مفعّلتين بعد بصدق، وسنعلن هنا فور النشر. حتى ذلك الحين: APK لأندرويد، والتطبيق في المتصفّح لأيّ جهاز."],
  ["كيف أدعم المشروع؟ وهل تقبلون التبرّعات؟",
    "أفضل دعم الآن: استعماله ومشاركته مع من تحبّ — فالدالّ على الخير كفاعله. لا نجمع أيّ تبرّعات حالياً؛ تبرعات تغطية التكاليف تأتي قريباً بعد الإطار القانوني، وكلّ مبلغ سيُوثَّق في سجلّ الشفافية العلني."],
  ["من أين نصّ القرآن والمحتوى؟", "نصّ المصحف من مشروع تنزيل Tanzil (الرسم العثماني) برخصة CC BY. الأذكار والأحاديث مذكورة بمصادرها، وما لم يُعتمد علمياً بعد يُعلَّم «قيد المراجعة» ولا يُقدَّم كمعتمد."],
];

export default function Landing() {
  const root = useReveal();
  const [place, setPlace] = useState(ALGIERS);
  const [locating, setLocating] = useState(false);
  const [locateMsg, setLocateMsg] = useState("");
  const [stats, setStats] = useState(null);     // null=loading, false=unavailable, obj=real
  const [ledger, setLedger] = useState(null);   // null=loading, false=unavailable, obj=data
  const [apk, setApk] = useState({ version: FALLBACK_VERSION, sha256: "", size: null });
  const [ayah, setAyah] = useState(null);
  const [copied, setCopied] = useState(false);
  const [barHidden, setBarHidden] = useState(false);
  const [updateInfo, setUpdateInfo] = useState(null); // newer than bundled
  const [updateDismissed, setUpdateDismissed] = useState(false);

  useEffect(() => {
    fetch("api/version.php", { headers: { Accept: "application/json" } })
      .then(r => r.ok ? r.json() : null)
      .then(d => {
        if (d && versionAtLeast(d.app_version, FALLBACK_VERSION)) {
          setApk(a => ({ ...a, version: String(d.app_version).trim() }));
          // What's-new banner only when the server release is newer
          // than this bundled landing (dismissible, never blocking).
          if (compareVersions(String(d.app_version).trim(), FALLBACK_VERSION) > 0)
            setUpdateInfo({ version: String(d.app_version).trim(),
              changelog: (d.changelog && (d.changelog.ar || d.changelog.en || d.changelog.fr)) || "",
              url: /^https:\/\/(www\.)?nuralsadaqa\.com\//.test(d.update_url || "")
                ? d.update_url : "https://nuralsadaqa.com/download/nuralsadaqa.apk" });
        }
      }).catch(() => {});
    fetch("api/stats.php", { headers: { Accept: "application/json" } })
      .then(r => r.ok ? r.json() : null)
      .then(d => {
        setStats(d && d.available && d.stats ? d.stats : false);
        if (d && d.apk) setApk(a => ({
          version: versionAtLeast(d.apk.version, FALLBACK_VERSION) ? String(d.apk.version).trim() : a.version,
          sha256: /^[a-f0-9]{64}$/i.test(d.apk.sha256 || "") ? d.apk.sha256 : a.sha256,
          size: fmtSize(d.apk.size_bytes) || a.size,
        }));
      }).catch(() => setStats(false));
    fetch("api/ledger.php?limit=50", { headers: { Accept: "application/json" } })
      .then(r => r.ok ? r.json() : null)
      .then(d => setLedger(d && Array.isArray(d.entries) ? d : false))
      .catch(() => setLedger(false));
    fetch("api/daily-ayah.php?channel=web", { headers: { Accept: "application/json" } })
      .then(r => r.ok ? r.json() : null)
      .then(d => {
        if (d && d.ayah && d.ayah.arabic)
          setAyah({ text: d.ayah.arabic, ref: d.ayah.source || d.ayah.title || "" });
      }).catch(() => {});
  }, []);

  /* Hide the sticky phone bar while the download hub itself is on screen. */
  useEffect(() => {
    const el = document.getElementById("download");
    if (!el || !("IntersectionObserver" in window)) return;
    const io = new IntersectionObserver(es => es.forEach(e => setBarHidden(e.isIntersecting)),
      { threshold: 0.15 });
    io.observe(el);
    return () => io.disconnect();
  }, []);

  const locate = () => {
    if (!navigator.geolocation) { setLocateMsg("المتصفّح لا يدعم تحديد الموقع — المواقيت معروضة للجزائر."); return; }
    setLocating(true); setLocateMsg("");
    navigator.geolocation.getCurrentPosition(
      pos => {
        setLocating(false);
        // Coarse only: rounded to city level before any use; this
        // landing-page fix stays in the page and is never sent.
        setPlace({ city: "مدينتك (تقريبي)", country: "", prov: "",
          lat: coarseCoord(pos.coords.latitude), lng: coarseCoord(pos.coords.longitude),
          tz: Intl.DateTimeFormat().resolvedOptions().timeZone || "Africa/Algiers" });
        setLocateMsg("حُسبت المواقيت لمدينتك تقريبياً — موقعك هنا لا يُرسل إلى أيّ خادم ولا يُحفظ. داخل التطبيق أيضاً: إحداثيات تقريبية على مستوى المدينة فقط، وتُزامَن مدينتك المختارة فقط إن سجّلت دخولك.");
      },
      () => { setLocating(false); setLocateMsg("لم يُسمح بالموقع — لا بأس، المواقيت معروضة للجزائر، وداخل التطبيق تختار مدينتك بنفسك."); },
      { timeout: 10000, maximumAge: 600000, enableHighAccuracy: false });
  };

  const shareInvite = () => {
    /* Exact invite text, website link included (SHARE_APP single source). */
    if (navigator.share) { navigator.share({ text: SHARE_APP }).catch(() => {}); return; }
    const done = () => { setCopied(true); setTimeout(() => setCopied(false), 2500); };
    if (navigator.clipboard && navigator.clipboard.writeText)
      navigator.clipboard.writeText(SHARE_APP).then(done).catch(() => {});
  };

  const todayAyah = ayah || (() => {
    const now = new Date();
    const day = Math.floor((now - new Date(now.getFullYear(), 0, 0)) / 86400000);
    const a = DAILY[day % 5]; // first five are sourced ayat
    return { text: a.text, ref: a.ref };
  })();
  const statVal = k => stats && typeof stats[k] === "number" ? fmt.format(stats[k]) : "—";
  const ledgerEmpty = ledger && ledger.entries.length === 0;

  return (
    <div ref={root} className="landing">
      <header className="top"><div className="wrap top-in">
        <a className="brand" href="./" aria-label="نور الصدقة — الصفحة الرئيسية">
          <span className="mark" aria-hidden="true">ن</span>
          <span><span className="brand-name">نور الصدقة</span>
            <span className="brand-sub" lang="en" dir="ltr">Nur al-Sadaqa</span></span>
        </a>
        <nav className="top-nav" aria-label="أقسام الصفحة">
          <a href="#why">لماذا نور؟</a><a href="#features">المميّزات</a>
          <a href="#compare">المقارنة</a><a href="#download">التحميل</a>
          <a href="#transparency">الشفافية</a><a href="#faq">أسئلة شائعة</a>
        </nav>
        <div className="top-cta">
          <a className="btn btn-ghost" href="app/">استعمله في المتصفح</a>
          <a className="btn btn-solid" href={DOWNLOAD_URL}>تحميل التطبيق</a>
        </div>
      </div></header>

      <main>
        {updateInfo && !updateDismissed && (
          <section className="wrap" role="note" aria-label="يتوفر إصدار جديد">
            <div className="note-box" style={{ marginTop: 16 }}>
              <h3>إصدار جديد: نور الصدقة <span dir="ltr">{updateInfo.version}</span></h3>
              {updateInfo.changelog && <p style={{ whiteSpace: "pre-line" }}>{updateInfo.changelog}</p>}
              <p style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
                <a className="btn btn-solid" href={updateInfo.url}>تحميل التحديث</a>
                <button type="button" className="btn btn-ghost"
                  onClick={() => setUpdateDismissed(true)}>لاحقاً</button>
              </p>
            </div>
          </section>)}
        <section className="hero wrap">
          <div className="hero-copy">
            <p className="eyebrow rise" style={rise(0)}>صدقة جارية · مجاني دائماً · بلا إعلانات · بلا تتبّع</p>
            <h1 className="rise" style={rise(1)}>نور يبقى…<br />وصدقة تجري</h1>
            <p className="lede rise" style={rise(2)}>القرآن الكريم، مواقيت الصلاة، الأذكار والأدعية في مكان واحد هادئ —
              على هاتفك أو في متصفّحك، يعمل كاملاً دون حساب (الحساب اختياري للمزامنة)، ودون إعلانات ودون أيّ تتبّع.</p>
            <div className="hero-cta rise" style={rise(3)}>
              <a className="btn btn-solid btn-giant" href={DOWNLOAD_URL}>
                تحميل لأندرويد
                <small>APK · الإصدار <span dir="ltr">{apk.version}</span>{apk.size ? " · " + apk.size : ""} · مجاناً</small>
              </a>
              <a className="btn btn-ghost btn-big" href="app/">استعمله في المتصفح</a>
            </div>
            <ul className="hero-notes rise" style={rise(4)}>
              <li>يعمل دون اتصال بعد التحميل</li>
              <li>يعمل كاملاً دون حساب — الحساب اختياري للمزامنة</li>
              <li>العربية أولاً، ثم الإنجليزية والفرنسية</li>
            </ul>
          </div>
          <PhoneMock place={place} onLocate={locate} locating={locating} locateMsg={locateMsg} />
        </section>

        <section className="wrap" aria-label="آية اليوم">
          <div className="ayah-band reveal">
            <p className="eyebrow">آية اليوم</p>
            <p className="verse">﴿ {todayAyah.text} ﴾</p>
            {todayAyah.ref && <p className="ayah-ref">{todayAyah.ref}</p>}
          </div>
        </section>

        <section id="why" className="wrap section">
          <p className="eyebrow reveal">لماذا نور الصدقة؟</p>
          <h2 className="reveal" style={rise(1)}>عبادةٌ هادئة، بلا مقاطعة</h2>
          <div className="grid">
            {WHY.map(([t, b], i) => (
              <article className="card reveal" style={rise(i % 3)} key={t}><h3>{t}</h3><p>{b}</p></article>))}
          </div>
          <div className="stats reveal" style={rise(2)}>
            {[["downloads", "تحميل للتطبيق"], ["accounts", "حساب اختياري"]].map(([k, t]) => (
              <div className="stat" key={k}><strong>{statVal(k)}</strong><span>{t}</span></div>))}
          </div>
          <p className="fineprint">{stats === null ? "جارٍ تحميل الأرقام الحقيقية…"
            : stats ? "أعداد مجمّعة مجهولة الهوية فقط — لا بيانات شخصية، ولا أرقام وهمية أبداً."
            : "الأرقام غير متوفّرة بعد — ستظهر هنا الحقيقية منها فور توفّرها. لا نعرض أرقاماً وهمية ولا تقييمات مصنوعة."}</p>
        </section>

        <section id="features" className="wrap section">
          <p className="eyebrow reveal">المميّزات</p>
          <h2 className="reveal" style={rise(1)}>كلُّ ما يحتاجه يومُك، بهدوء</h2>
          <div className="grid">
            {FEATURES.map(([t, b], i) => (
              <article className="card reveal" style={rise(i % 3)} key={t}><h3>{t}</h3><p>{b}</p></article>))}
          </div>
          <div className="showcase">
            {[["nur", "خلفية «نور»"], ["share-card", "بطاقة مشاركة"],
              ["studio", "قالب الاستوديو"], ["sadaqa", "خلفية «صدقة»"]].map(([f, t], i) => (
              <figure className="shot reveal" style={rise(i)} key={f}>
                <img loading="lazy" width="720" height="1040" alt={t + " — من مكتبة التطبيق"}
                  src={"assets/showcase/" + f + "-720.webp"}
                  srcSet={"assets/showcase/" + f + "-360.webp 360w, assets/showcase/" + f + "-720.webp 720w"}
                  sizes="(max-width: 640px) 46vw, 270px" />
                <figcaption>{t}</figcaption>
              </figure>))}
          </div>
          <p className="fineprint">من مكتبة التطبيق: خلفيات وبطاقات وقوالب أصلية، تعيّنها أو تشاركها من داخل التطبيق.</p>
        </section>

        <section id="compare" className="wrap section">
          <p className="eyebrow reveal">المقارنة</p>
          <h2 className="reveal" style={rise(1)}>الموقع، تطبيق الويب، أم تطبيق الهاتف؟</h2>
          <p className="section-lede reveal" style={rise(2)}>هذا الموقع بابك وصفحة التحميل، وتطبيق الويب يعمل في متصفّحك
            يعمل كاملاً دون حساب ويزامن تقدمك إن سجّلت دخولك، وتطبيق الهاتف هو التجربة الكاملة دون إنترنت. بصدق، دون مبالغة:</p>
          <div className="table-scroll reveal" style={rise(3)}>
            <table className="compare">
              <caption className="sr-only">مقارنة المميّزات بين الموقع وتطبيق الويب وتطبيق الهاتف</caption>
              <thead><tr>
                <th scope="col">الميزة</th><th scope="col">الموقع</th>
                <th scope="col">تطبيق الويب</th><th scope="col">تطبيق الهاتف</th>
              </tr></thead>
              <tbody>
                {COMPARE.map(([f, site, web, mob, note]) => (
                  <tr key={f}>
                    <th scope="row">{f}<small>{note}</small></th>
                    {[site, web, mob].map((m, i) => (
                      <td key={i} data-label={["الموقع", "تطبيق الويب", "تطبيق الهاتف"][i]}
                        className={"mark-cell " + (m === "✓" ? "yes" : m === "◐" ? "part" : "no")}>
                        <span aria-hidden="true">{m}</span>
                        <span className="sr-only">{MARK_LABEL[m]}</span>
                      </td>))}
                  </tr>))}
              </tbody>
            </table>
          </div>
          <p className="fineprint">✓ متوفّر كاملاً · ◐ جزئياً أو معاينة · — غير متوفّر في هذا المكان.
            كل شيء يعمل دون حساب؛ والحساب الاختياري يحفظ تقدمك ويرجعه إليك على أي جهاز.</p>
        </section>

        <section id="download" className="wrap section">
          <p className="eyebrow reveal">التحميل</p>
          <h2 className="reveal" style={rise(1)}>ابدأ الآن — مجاناً، ودائماً</h2>
          <div className="grid grid-2">
            <article className="card download-card reveal" style={rise(0)}>
              <h3>على هاتف أندرويد</h3>
              <p className="version-line">الإصدار <b dir="ltr">{apk.version}</b>
                {" · "}الحجم {apk.size || "يُعلن عند نشر الملف"}</p>
              <p><a className="btn btn-solid btn-giant" href={DOWNLOAD_URL}>
                تحميل APK<small>مجاناً · بلا إعلانات · دون حساب</small></a></p>
              {apk.sha256
                ? <p className="fineprint sha" dir="ltr">SHA-256: {apk.sha256}</p>
                : <p className="fineprint">بصمة التحقّق SHA-256 تظهر هنا عند نشرها رسمياً مع الملف.</p>}
              <h4>خطوات التثبيت</h4>
              <ol className="install-steps">
                {INSTALL_STEPS.map((s, i) => <li key={i}>{s}</li>)}
              </ol>
              <div className="note-box">
                <h4>فحص Play Protect — لا تقلق</h4>
                <p>عند تثبيت أيّ تطبيق من خارج متجر Play يفحصه Play Protect تلقائياً وقد يعرض
                  تنبيهاً أنّه «تطبيق غير معروف» — هذا إجراء أندرويد المعتاد ولا يعني وحده وجود خطر.
                  حمّل فقط من <span dir="ltr">nuralsadaqa.com</span>، وقارن بصمة SHA-256 أعلاه عند توفّرها،
                  ولا تتجاوز أيّ تحذير إن جاءك الملف من مصدر آخر.</p>
              </div>
              <div className="store-badges" aria-label="المتاجر قريباً">
                <span className="store-badge" aria-disabled="true">
                  <b lang="en" dir="ltr">Google Play</b><small>قريباً · Coming soon</small></span>
                <span className="store-badge" aria-disabled="true">
                  <b lang="en" dir="ltr">App Store · iOS</b><small>قريباً · Coming soon</small></span>
              </div>
              <p className="fineprint">الشارتان غير مفعّلتين بعد — لن نربطهما حتى يُنشر التطبيق فعلاً في المتجرين.</p>
            </article>

            <div className="download-side">
              <article className="card reveal" style={rise(1)}>
                <h3>في المتصفح، دون تثبيت</h3>
                <p>افتح التطبيق مباشرة في متصفّح هاتفك أو حاسوبك — لأيّ جهاز، ومنه آيفون.
                  يمكنك أيضاً إضافته إلى الشاشة الرئيسية ليتصرّف كتطبيق.</p>
                <p><a className="btn btn-ghost btn-big" href="app/">فتح التطبيق في المتصفح</a></p>
              </article>
              <article className="card qr-card reveal" style={rise(2)}>
                <h3>شاركه تؤجر</h3>
                <div className="qr-row">
                  <QrCode />
                  <div>
                    <p>امسح الرمز لفتح صفحة التحميل، أو أرسل الدعوة لمن تحبّ —
                      فالدالّ على الخير كفاعله بإذن الله.</p>
                    <p className="qr-url" dir="ltr">nuralsadaqa.com/#download</p>
                    <button type="button" className="btn btn-solid" onClick={shareInvite}>
                      {copied ? "نُسخت الدعوة ✓" : "مشاركة الدعوة"}</button>
                  </div>
                </div>
              </article>
              <article className="card reveal" style={rise(3)}>
                <p lang="en" dir="ltr" className="lang-note"><b>Nur al-Sadaqa</b> — a free Quran, prayer
                  times &amp; adhkar app. No ads, no tracking, works offline. Works fully without an account; an optional free account syncs your progress across devices. Download the Android APK
                  above or open the web app.</p>
                <p lang="fr" dir="ltr" className="lang-note"><b>Nur al-Sadaqa</b> — Coran, horaires de
                  prière et adhkar, gratuitement, sans publicité ni suivi. Fonctionne entièrement sans compte ; un compte gratuit facultatif synchronise votre progression sur vos appareils. Téléchargez l'APK Android
                  ci-dessus ou ouvrez l'application web.</p>
              </article>
            </div>
          </div>
        </section>

        <section id="transparency" className="wrap section">
          <p className="eyebrow reveal">الشفافية والتكاليف</p>
          <h2 className="reveal" style={rise(1)}>لا نجمع شيئاً الآن — وكلُّ شيءٍ علني</h2>
          <p className="section-lede reveal" style={rise(2)}>
            <b>تبرعات لتغطية التكاليف قريباً بعد الإطار القانوني.</b> حتى ذلك الحين لا نجمع أيّ تبرّعات:
            لا محفظة شخصية، لا عملات رقمية، لا روابط دفع. هذه هي التكاليف الحقيقية لاستمرار المشروع،
            وسجلّ الشفافية تحتها يبقى صفراً حتى يُفتح باب التبرّع قانونياً ويُوثَّق كلّ مبلغ فيه علناً.</p>
          <div className="table-scroll reveal" style={rise(3)}>
            <table className="compare costs">
              <caption className="sr-only">تكاليف تشغيل ونشر نور الصدقة</caption>
              <thead><tr><th scope="col">البند</th><th scope="col">الكلفة</th><th scope="col">لماذا؟</th></tr></thead>
              <tbody>
                {COSTS.map(([item, cost, why]) => (
                  <tr key={item}><th scope="row">{item}</th><td>{cost}</td><td className="cost-why">{why}</td></tr>))}
              </tbody>
            </table>
          </div>
          <div className="ledger reveal" style={rise(3)}>
            <h3>سجلّ الشفافية العلني</h3>
            {ledger === null && <p className="fineprint">جارٍ تحميل السجلّ…</p>}
            {ledger === false && <p className="fineprint">السجلّ غير متوفّر الآن — حاول لاحقاً. لا نعرض أيّ بيانات غير مؤكّدة، ولا نجمع أيّ تبرّعات حالياً.</p>}
            {ledger && (<>
              {ledgerEmpty
                ? <p className="ledger-zero">المجموع حتى الآن: <b>٠</b> — لم يُسجَّل أيّ تبرّع، لأنّ باب التبرّع لم يُفتح بعد.
                    سيظهر كلّ تبرّع هنا (التاريخ والمبلغ والغرض، دون أيّ بيانات شخصية) فور تفعيله قانونياً.</p>
                : <>
                    <div className="ledger-totals">
                      {(ledger.totals_by_currency || []).map((t, i) => (
                        <span className="pill" key={i}>المجموع: {fmt.format(Number(t.total) || 0)} {t.currency || ""} · {fmt.format(Number(t.entries) || 0)} قيد</span>))}
                    </div>
                    <div className="table-scroll"><table className="ledger-table">
                      <thead><tr><th scope="col">التاريخ</th><th scope="col">المبلغ</th><th scope="col">الغرض</th><th scope="col">ملاحظة علنية</th></tr></thead>
                      <tbody>{ledger.entries.map((e, i) => (
                        <tr key={i}><td data-label="التاريخ">{e.entry_date || "—"}</td>
                          <td data-label="المبلغ">{fmt.format(Number(e.amount) || 0)} {e.currency || ""}</td>
                          <td data-label="الغرض">{e.purpose || "—"}</td>
                          <td data-label="ملاحظة علنية">{e.public_note || "—"}</td></tr>))}
                      </tbody></table></div>
                  </>}
            </>)}
          </div>
        </section>

<section id="open-source" className="wrap section nur-transparency" aria-labelledby="nt-title">
  <p className="eyebrow">الشفافية والمصدر المفتوح</p>
  <h2 id="nt-title">تحقّق بنفسك — لا تأخذ كلامنا فقط</h2>
  <p className="section-lede">
    نور الصدقة صدقة جارية، والأمانة جزء منها: خصوصيتك، ومصادر المحتوى، وطريقة عمل
    التطبيق يجب أن تكون قابلة للتحقق، لا وعوداً فقط. هذا ما نلتزم به علناً:
  </p>

  <div className="nt-grid">
    
    <article className="nt-card">
      <h3>وضع الضيف أولاً</h3>
      <p>تتصفّح وتقرأ وتستعمل المواقيت والأذكار كضيف دون حساب. الحساب المجاني
      اختياري لحفظ تقدمك ومزامنته بين أجهزتك، لا بوّابة تُغلق في وجهك.</p>
    </article>

    <article className="nt-card">
      <h3>لا متتبّعات، لا إعلانات</h3>
      <p>لا أدوات تحليلات من طرف ثالث، لا بكسلات تتبّع، لا بيع أو تأجير للبيانات،
      ولا إعلانات. قياسنا الوحيد لوصول الموقع هو إحصاءات محركات البحث المجمّعة
      (Search Console) دون أي تتبّع فردي داخل التطبيق.</p>
    </article>

    <article className="nt-card">
      <h3>الموقع تقريبي وبإذنك</h3>
      <p>مواقيت الصلاة والقبلة تُحسب على جهازك، ويكفيها مستوى المدينة.
      إذن GPS اختياري ويُطلب فقط إن اخترت «موقعي الحالي»، ولا يُرسل موقعك
      إلى خادم للحساب. المدينة التي تختارها تُزامَن مع حسابك المجاني إن أنشأته،
      كما توضّح <a href="privacy.html">سياسة الخصوصية</a>.</p>
    </article>

    <article className="nt-card">
      <h3>الكود علني</h3>
      <p>كود التطبيق والموقع منشور علناً لتقرأه وتراجعه بنفسك:
      
      <a href="https://github.com/mohammed-belhachemi/nur-al-sadaqa" target="_blank" rel="noopener noreferrer" dir="ltr">github.com/mohammed-belhachemi/nur-al-sadaqa</a>
.
      إن وجدت خطأ أو ثغرة، أخبرنا على
      <a href="https://t.me/nuralsadaqa" target="_blank" rel="noopener noreferrer" dir="ltr">@nuralsadaqa</a>.</p>
    </article>

    <article className="nt-card">
      <h3>تحقّق من بصمة التطبيق</h3>
      <p>حمّل ملف APK من <span dir="ltr">nuralsadaqa.com</span> فقط، وقارن بصمة
      <code>SHA-256</code> المنشورة في <a href="#download">قسم التحميل</a> عند توفّرها
      ببصمة الملف الذي وصلك، قبل التثبيت. أي ملف من مصدر آخر لا يمثّلنا.</p>
    </article>

    <article className="nt-card">
      <h3>مصادر موثّقة وحذف كامل</h3>
      <p>نص المصحف من مشروع تنزيل Tanzil برخصة CC BY مع ذكر المصدر، والأذكار
      والأحاديث بمصادرها، وما لم يُعتمد بعد يُعلَّم «قيد المراجعة». وتقدر
      <a href="delete-account.html">حذف حسابك وبياناتك نهائياً</a> في أي وقت.</p>
    </article>
  </div>

  <div className="nt-cta">
    
    <a className="btn btn-solid btn-big" href="https://github.com/mohammed-belhachemi/nur-al-sadaqa" target="_blank" rel="noopener noreferrer">الكود على GitHub (قيد اعتماد المالك)</a>
    <a className="btn btn-ghost btn-big" href="privacy.html">سياسة الخصوصية</a>
    <a className="btn btn-ghost btn-big" href="#download">التحميل وبصمة SHA-256</a>
  </div>
  <p className="nt-note">لا نجمع أي تبرعات حالياً، ولا توجد وسيلة دفع داخل التطبيق.
  التكاليف وسجل الشفافية العلني في قسم الشفافية أعلاه.</p>

  <div className="nt-lang" lang="en" dir="ltr">
    <h3>Transparency &amp; open source</h3>
    <p>Verify it yourself — don't just take our word. Browse and read as a guest
    first; the free account is only for saving and syncing your progress.
    No third-party trackers, no ads, no sale of data. Prayer times and qibla are
    calculated on your device and city-level location is enough; GPS is optional
    and only requested if you choose “current location”. The code is public at
    
    <a href="https://github.com/mohammed-belhachemi/nur-al-sadaqa" target="_blank" rel="noopener noreferrer">github.com/mohammed-belhachemi/nur-al-sadaqa</a>
   . Download the APK only from
    nuralsadaqa.com and compare the published SHA-256 fingerprint before
    installing. Quran text: Tanzil project, CC BY, with attribution. Read the
    <a href="privacy.html">privacy policy</a> or
    <a href="delete-account.html">delete your account</a> at any time.
    No donations are collected currently.</p>
  </div>

  <div className="nt-lang" lang="fr" dir="ltr">
    <h3>Transparence et code ouvert</h3>
    <p>Vérifiez par vous-même — ne nous croyez pas sur parole. Parcourez et lisez
    d'abord en invité ; le compte gratuit ne sert qu'à conserver et synchroniser
    votre progression. Aucun traceur tiers, aucune publicité, aucune vente de
    données. Horaires de prière et qibla sont calculés sur votre appareil et la
    ville suffit ; le GPS est optionnel et demandé seulement si vous choisissez
    « position actuelle ». Le code est public sur
    
    <a href="https://github.com/mohammed-belhachemi/nur-al-sadaqa" target="_blank" rel="noopener noreferrer">github.com/mohammed-belhachemi/nur-al-sadaqa</a>
   . Téléchargez l'APK uniquement
    depuis nuralsadaqa.com et comparez l'empreinte SHA-256 publiée avant
    l'installation. Texte du Coran : projet Tanzil, CC BY, avec attribution.
    Lisez la <a href="privacy.html">politique de confidentialité</a> ou
    <a href="delete-account.html">supprimez votre compte</a> à tout moment.
    Aucun don n'est collecté actuellement.</p>
  </div>
</section>

        <section className="wrap section">
          <div className="big-band reveal">
            <p className="eyebrow">صدقة جارية</p>
            <p className="verse">﴿ وَمَا تُقَدِّمُوا لِأَنفُسِكُم مِّنْ خَيْرٍ تَجِدُوهُ عِندَ اللَّهِ ﴾</p>
            <p className="section-lede" style={{ marginInline: "auto" }}>تطبيق مجاني بلا إعلانات وبلا تتبّع،
              صُنع ليبقى نفعه جارياً بإذن الله. خصوصيتك محفوظة: يعمل دون حساب، وبياناتك لا تُباع ولا تُتتبّع.</p>
            <div className="hero-cta" style={{ justifyContent: "center" }}>
              <a className="btn btn-solid btn-big" href={DOWNLOAD_URL}>تحميل لأندرويد (APK)</a>
              <a className="btn btn-ghost btn-big" href="app/">استعمله في المتصفح</a>
            </div>
          </div>
        </section>

        <section id="faq" className="wrap section">
          <p className="eyebrow reveal">أسئلة شائعة</p>
          <h2 className="reveal" style={rise(1)}>أسئلة تُسأل كثيراً</h2>
          {FAQ.map(([q, a], i) => (
            <details className="reveal" style={rise(i % 3)} key={q}><summary>{q}</summary><p>{a}</p></details>))}
        </section>
      </main>

      <footer className="wrap footer">
        <p className="footer-brand">نور الصدقة <span lang="en" dir="ltr">· Nur al-Sadaqa</span></p>
        <p className="fineprint">قرآن وصلاة وأذكار — مجاني دائماً، بلا إعلانات، بلا تتبّع.</p>
        <p className="social-links">
          <a href="https://www.instagram.com/nur.alsadaqa/" target="_blank" rel="noopener noreferrer">إنستغرام <span dir="ltr">@nur.alsadaqa</span></a>
          {" · "}
          <a href="https://x.com/nuralsadaqa" target="_blank" rel="noopener noreferrer">إكس <span dir="ltr">@nuralsadaqa</span></a>
          {" · "}
          <a href="https://t.me/nuralsadaqa" target="_blank" rel="noopener noreferrer">تيليغرام <span dir="ltr">@nuralsadaqa</span></a>
          {" · "}
          <a href="https://www.tiktok.com/@nur.alsadaqa" target="_blank" rel="noopener noreferrer">تيك توك <span dir="ltr">@nur.alsadaqa</span></a>
          {" · "}
          <a href="https://www.youtube.com/@nuralsadaqa" target="_blank" rel="noopener noreferrer">يوتيوب <span dir="ltr">@nuralsadaqa</span></a>
          {" · "}
          <a href="https://www.facebook.com/profile.php?id=61585758246008" target="_blank" rel="noopener noreferrer">فيسبوك</a>
        </p>
        <p className="social-links">
          <a href="privacy.html">سياسة الخصوصية</a>{" · "}
          <a href="delete-account.html">حذف الحساب</a>{" · "}
          <a href="#open-source">المصدر المفتوح والشفافية</a>{" · "}
          <a href="pages/ar/mawaqit-alsalat-fi-aljazair/">مواقيت الصلاة في الجزائر</a>{" · "}
          <a href="pages/ar/tatbiq-quran-majani-bidun-ilanat/">تطبيق قرآن مجاني</a>
        </p>
        <p className="credit">إعداد وتطوير: بلهاشمي محمد عبد النور</p>
      </footer>

      <div className={"sticky-bar" + (barHidden ? " hidden" : "")} aria-hidden={barHidden}>
        <div className="sticky-in">
          <span className="sticky-txt"><b>نور الصدقة</b><small>مجاني · بلا إعلانات · <span dir="ltr">{apk.version}</span></small></span>
          <a className="btn btn-solid" href={DOWNLOAD_URL} tabIndex={barHidden ? -1 : 0}>تحميل التطبيق</a>
          <a className="btn btn-ghost" href="app/" tabIndex={barHidden ? -1 : 0}>المتصفح</a>
        </div>
      </div>
    </div>
  );
}
