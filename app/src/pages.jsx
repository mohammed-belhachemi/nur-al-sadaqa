import React, { useEffect, useMemo, useRef, useState } from "react";
import { SURAHS, AYAH_COUNTS, ADHKAR, LEARN, MEM, LIB } from "./data.js";
import { fmtN, PKEYS, fmtTime, prayerTimes, currencyOf, shareText, copyText, SHARE_APP, withSiteLink,
  placeLabel, store, NATIVE, saveImageDataUrl, shareImageDataUrl, saveAsset, shareAsset,
  setWallpaper, saveTextFile, openExternal, pickImageNative,
  requestNativePermission, schedulePrayerNotifications, cancelPrayerNotifications,
  splitBasmala, safeInt, safePlace, safeBookmarks, safeLastRead, safeIndexList,
  APP_VERSION, authPost, authErrorAr } from "./lib.js";
import { Icon, NAV, Picker, rise, AuthForm } from "./ui.jsx";

/* Full Quran text: window.QURAN from quran.js (Tanzil Uthmani 1.1, CC BY 3.0,
   verbatim). Classic script loaded before bundle — offline in app + site. */
const QURAN = (typeof window !== "undefined" && window.QURAN) || [];
const stripMarks = s => s.replace(/[ً-ٰٟۖ-ۭـ]/g, "").replace(/[إأآٱ]/g, "ا").replace(/ى/g, "ي").replace(/ة/g, "ه");
let searchIndex = null;
function ayahSearch(q) {
  if (!searchIndex) {
    searchIndex = [];
    QURAN.forEach((surah, si) => surah.forEach((text, ai) =>
      searchIndex.push({ si, ai, text, norm: stripMarks(text) })));
  }
  const nq = stripMarks(q.trim());
  if (nq.length < 3) return [];
  const out = [];
  for (const it of searchIndex) {
    if (it.norm.includes(nq)) { out.push(it); if (out.length >= 40) break; }
  }
  return out;
}
const ayahRef = (si, ai) => SURAHS[si] + " " + (si + 1) + ":" + (ai + 1);

/* ---------------- Quran ---------------- */
export function Quran({ ctx, go }) {
  const [q, setQ] = useState("");
  const deep = parseInt(ctx.deepLink, 10);
  const [reader, setReader] = useState(
    Number.isInteger(deep) && deep >= 1 && deep <= 114 ? deep - 1 : null);
  const [sel, setSel] = useState(-1);
  const [jump, setJump] = useState(-1);
  const [font, setFont] = useState(() => safeInt(store.get("quranFont", 30), 30, 22, 44));
  const normNum = s => s.replace(/[٠-٩]/g, d => "٠١٢٣٤٥٦٧٨٩".indexOf(d));
  const bookmarks = ctx.bookmarks || [];
  const isBookmarked = (si, ai) => bookmarks.some(b => b[0] === si && b[1] === ai);
  const toggleBookmark = (si, ai) => {
    const was = isBookmarked(si, ai);
    ctx.setBookmarks(was ? bookmarks.filter(b => !(b[0] === si && b[1] === ai)) : [...bookmarks, [si, ai]]);
    ctx.toast(was ? "أزيلت العلامة" : "حُفظت العلامة");
  };
  const openSurah = (si, ai = -1) => {
    setReader(si); setSel(ai); setJump(ai);
    ctx.setLastRead([si, Math.max(0, ai)]);
    window.scrollTo({ top: 0 });
  };
  useEffect(() => {
    if (reader !== null && jump >= 0) {
      const el = document.getElementById("ayah-" + jump);
      if (el) setTimeout(() => el.scrollIntoView({ behavior: "smooth", block: "center" }), 350);
    }
  }, [reader, jump]);

  if (reader !== null) {
    const i = reader, ayahs = QURAN[i] || [];
    const selText = sel >= 0 ? ayahs[sel] : null;
    return (<>
      <div className="reader-bar">
        <button className="btn ghost small" onClick={() => setReader(null)}>→ كل السور</button>
        <span className="seg reader-font" aria-label="حجم خط المصحف">
          <button onClick={() => { const f = Math.max(22, font - 2); setFont(f); store.set("quranFont", f); }}>أ-</button>
          <button onClick={() => { const f = Math.min(44, font + 2); setFont(f); store.set("quranFont", f); }}>أ+</button>
        </span>
      </div>
      <div style={{ textAlign: "center", margin: "22px 0 8px" }}>
        <div className="kicker">سورة {i + 1} · {fmtN(ayahs.length)} آية</div>
        <h1>{SURAHS[i]}</h1>
        <div className="rule" style={{ maxWidth: 220, margin: "16px auto" }}></div>
      </div>
      <section className="card mushaf rise" style={rise(1)}>
        {(() => { const b = splitBasmala(i, ayahs[0] || "");
          return b.basmala
            ? <p className="basmala-line" style={{ fontSize: font }}>{b.basmala}</p> : null; })()}
        <p className="mushaf-text" style={{ fontSize: font }}>
          {ayahs.map((text, a) => (
            <React.Fragment key={a}>
              <span id={"ayah-" + a} className={"ayah" + (sel === a ? " sel" : "")}
                onClick={() => { setSel(sel === a ? -1 : a); ctx.setLastRead([i, a]); }}>
                {a === 0 ? splitBasmala(i, text).rest : text}</span>
              <span className="ayah-num" aria-label={"آية " + (a + 1)}>﴿{fmtN(a + 1)}﴾</span>{" "}
            </React.Fragment>))}
        </p>
        <p className="hint" style={{ textAlign: "center", marginTop: 18 }}>
          اضغط أي آية لنسخها أو مشاركتها أو حفظ علامة عندها.
        </p>
      </section>
      {selText && (
        <div className="ayah-actions" role="toolbar" aria-label="إجراءات الآية">
          <b>{ayahRef(i, sel)}</b>
          <button onClick={() => copyText(selText + " ﴿" + ayahRef(i, sel) + "﴾", ctx.toast)}>نسخ</button>
          <button onClick={() => shareText(withSiteLink(selText + " ﴿" + ayahRef(i, sel) + "﴾ — نور الصدقة"), ctx.toast)}>مشاركة</button>
          <button onClick={() => toggleBookmark(i, sel)}>{isBookmarked(i, sel) ? "إزالة العلامة" : "علامة"}</button>
          <button onClick={() => { ctx.setStudioSeed({ text: selText, ref: ayahRef(i, sel) }); go("studio"); }}>بطاقة</button>
          <button onClick={() => setSel(-1)} aria-label="إغلاق">✕</button>
        </div>)}
      <div className="reader-nav">
        <button className="btn ghost small" disabled={i === 0} onClick={() => openSurah(i - 1)}>→ السورة السابقة</button>
        <button className="btn ghost small" onClick={() => go("memorize")}>تدرّب على الحفظ</button>
        <button className="btn ghost small" disabled={i === 113} onClick={() => openSurah(i + 1)}>السورة التالية ←</button>
      </div>
      <p className="hint" style={{ textAlign: "center" }}>
        نص القرآن: مشروع تنزيل Tanzil (الرسم العثماني) — رخصة CC BY 3.0 · tanzil.net
      </p>
    </>);
  }

  const query = q.trim();
  const surahRows = SURAHS.map((name, i) => ({ name, i }))
    .filter(({ name, i }) => !query || stripMarks(name).includes(stripMarks(query)) || String(i + 1) === normNum(query));
  const ayahHits = query ? ayahSearch(query) : [];
  const last = ctx.lastRead;
  return (<>
    <div className="kicker">المصحف كاملاً دون إنترنت</div><h1>القرآن الكريم</h1>
    <p className="lead">١١٤ سورة بآياتها كاملة — ابحث عن سورة أو عن كلمات من آية.</p>
    {last && QURAN[last[0]] && (
      <button className="row rise" style={{ ...rise(0), marginTop: 16 }} onClick={() => openSurah(last[0], last[1])}>
        <span className="num"><Icon name="bookmark" /></span>
        <span className="grow"><span className="t">تابع القراءة</span><br />
          <span className="meta">سورة {ayahRef(last[0], last[1])}</span></span>
        <span aria-hidden="true">‹</span>
      </button>)}
    <div className="search"><input type="text" id="qSearch" placeholder="ابحث: الكهف · ١٨ · أو كلمات من آية…"
      aria-label="بحث في القرآن" value={q} onChange={e => setQ(e.target.value)} /></div>
    {bookmarks.length > 0 && !query && (<>
      <div className="group-title">علاماتي</div>
      <div className="rows">
        {bookmarks.map(([si, ai]) => (
          <button key={si + ":" + ai} className="row" onClick={() => openSurah(si, ai)}>
            <span className="num"><Icon name="bookmark" /></span>
            <span className="grow"><span className="t">{ayahRef(si, ai)}</span><br />
              <span className="meta ayah-preview">{(QURAN[si] || [])[ai] || ""}</span></span>
            <span aria-hidden="true">‹</span>
          </button>))}
      </div>
    </>)}
    {ayahHits.length > 0 && (<>
      <div className="group-title">آيات مطابقة ({fmtN(ayahHits.length)}{ayahHits.length >= 40 ? "+" : ""})</div>
      <div className="rows">
        {ayahHits.map(h => (
          <button key={h.si + ":" + h.ai} className="row" onClick={() => openSurah(h.si, h.ai)}>
            <span className="num">{h.si + 1}:{h.ai + 1}</span>
            <span className="grow"><span className="t">{ayahRef(h.si, h.ai)}</span><br />
              <span className="meta ayah-preview">{h.text}</span></span>
            <span aria-hidden="true">‹</span>
          </button>))}
      </div>
    </>)}
    <div className="group-title">السور</div>
    <div className="rows">
      {surahRows.map(({ name, i }, idx) => (
        <button key={i} className="row rise" style={rise(Math.min(idx, 10))} onClick={() => openSurah(i)}>
          <span className="num">{i + 1}</span>
          <span className="grow"><span className="t">سورة {name}</span><br />
            <span className="meta">{fmtN(AYAH_COUNTS[i])} آية</span></span>
          <span aria-hidden="true">‹</span>
        </button>))}
      {!surahRows.length && !ayahHits.length &&
        <p className="meta" style={{ padding: "20px 4px" }}>لا نتائج — جرّب كلمات أخرى من الآية.</p>}
    </div>
    <p className="hint" style={{ textAlign: "center", marginTop: 18 }}>
      نص القرآن: مشروع تنزيل Tanzil (الرسم العثماني) — رخصة CC BY 3.0 · tanzil.net
    </p>
  </>);
}

/* ---------------- Adhkar ---------------- */
export function Adhkar({ ctx }) {
  const [cat, setCat] = useState("morning");
  const c = ADHKAR[cat];
  const tap = i => {
    const key = cat + ":" + i, total = c.items[i][1];
    let left = ctx.counts[key] ?? total;
    if (left > 0) {
      left--;
      ctx.setCounts({ ...ctx.counts, [key]: left });
      if (navigator.vibrate) navigator.vibrate(left === 0 ? [60, 40, 60] : 18);
      if (left === 0) { ctx.setAdhkarDone(ctx.adhkarDone + 1); ctx.toast("أتممت الذكر — تقبل الله"); }
    }
  };
  const resetCat = () => {
    const n = { ...ctx.counts };
    c.items.forEach((_, i) => delete n[cat + ":" + i]);
    ctx.setCounts(n); ctx.toast("أعيدت عدادات " + c.title);
  };
  return (<>
    <div className="kicker">الذكر اليومي</div><h1>الأذكار</h1>
    <p className="lead">اضغط العداد مع كل ذكر، ويُحفظ تقدمك على جهازك. كل ذكر بمصدره — قيد مراجعة العلماء.</p>
    <div className="cats" style={{ marginTop: 16 }}>
      {Object.entries(ADHKAR).map(([k, v]) =>
        <button key={k} className={k === cat ? "on" : ""} onClick={() => setCat(k)}>{v.title}</button>)}
    </div>
    <div className="cols"><div>
      {c.items.map(([text, count, src], i) => {
        const left = ctx.counts[cat + ":" + i] ?? count;
        return (
          <article key={cat + i} className={"dhikr rise" + (left === 0 ? " done" : "")} style={rise(i)}>
            <p className="txt">{text}</p>
            <div className="counter">
              <button className="tap" onClick={() => tap(i)} aria-label="عدّ الذكر">{left}</button>
              <div style={{ flex: 1 }}>
                <div className="bar"><i style={{ width: (count ? (count - left) / count * 100 : 0) + "%" }}></i></div>
                <div className="meta" style={{ marginTop: 6 }}>
                  {left === 0 ? "أتممت هذا الذكر، تقبل الله" : "المتبقي " + fmtN(left) + " من " + fmtN(count)} · {src} · قيد المراجعة
                </div>
              </div>
            </div>
            <div className="mini-actions">
              <button onClick={() => copyText(text + " (" + src + ")", ctx.toast)}>نسخ</button>
              <button onClick={() => shareText(withSiteLink(text + " (" + src + ") — نور الصدقة"), ctx.toast)}>مشاركة</button>
              <button onClick={() => { ctx.setStudioSeed({ text, ref: src }); ctx.go("studio"); }}>بطاقة</button>
              <button onClick={() => {
                const n = { ...ctx.counts }; delete n[cat + ":" + i]; ctx.setCounts(n);
              }}>إعادة العداد</button>
            </div>
          </article>);
      })}
    </div>
    <aside className="card flat sticky rise" style={rise(2)}><div className="kicker">تقدمك</div>
      <p className="serif" style={{ fontSize: 30, margin: "8px 0" }}>{fmtN(ctx.adhkarDone)} ذكر مكتمل</p>
      <p className="meta">يُحسب كل ذكر تُتمّ عدده كاملاً، ويبقى محفوظاً على هذا الجهاز فقط.</p>
      <div className="rule thin"></div>
      <button className="btn ghost small" onClick={resetCat}>إعادة عدادات {c.title}</button>
      <button className="btn ghost small" style={{ marginTop: 10 }} onClick={() => ctx.go("learn")}>بطاقة تعلّم جديدة</button>
    </aside></div>
  </>);
}

/* ---------------- Learn ---------------- */
export function Learn({ ctx }) {
  const [savedOnly, setSavedOnly] = useState(false);
  const saved = safeIndexList(ctx.savedLearn, LEARN.length);
  const idx = ((ctx.learnIdx % LEARN.length) + LEARN.length) % LEARN.length;
  const c = LEARN[idx];
  const isSaved = saved.includes(idx);
  const toggleSave = () => {
    ctx.setSavedLearn(isSaved ? saved.filter(x => x !== idx) : [...saved, idx]);
    ctx.toast(isSaved ? "أزيلت من المحفوظة" : "حُفظت البطاقة ✓");
  };
  const random = () => {
    let n = Math.floor(Math.random() * LEARN.length);
    if (n === idx) n = (n + 1) % LEARN.length;
    ctx.setLearnIdx(n);
  };
  return (<>
    <div className="kicker">بطاقات متجددة</div><h1>تعلّم</h1>
    <p className="lead">درس أو حديث أو حكمة في كل بطاقة — جدّد، احفظ، شارك.</p>
    <div className="cats" style={{ marginTop: 16 }}>
      <button className={!savedOnly ? "on" : ""} onClick={() => setSavedOnly(false)}>كل البطاقات</button>
      <button className={savedOnly ? "on" : ""} onClick={() => setSavedOnly(true)}>المحفوظة ({fmtN(saved.length)})</button>
    </div>
    {savedOnly ? (
      saved.length ? <div className="rows">
        {saved.map(i => (
          <button key={i} className="row" onClick={() => { ctx.setLearnIdx(i); setSavedOnly(false); }}>
            <span className="num">{LEARN[i].kind}</span>
            <span className="grow"><span className="t">{LEARN[i].title}</span><br />
              <span className="meta ayah-preview">{LEARN[i].body}</span></span>
            <span aria-hidden="true">‹</span>
          </button>))}
      </div> : <p className="meta" style={{ padding: "16px 4px" }}>لا بطاقات محفوظة بعد — اضغط «حفظ البطاقة» على أي بطاقة تعجبك.</p>
    ) : (
    <div className="cols">
      <section className="card learn-card rise" key={ctx.learnIdx} style={rise(0)}>
        <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
          <span className="chip">{c.kind}</span>
          <span className="meta">{idx + 1} / {LEARN.length}</span>
        </div>
        <h2 style={{ margin: "16px 0 8px" }}>{c.title}</h2><p className="body">{c.body}</p>
        <div className="rule thin"></div><p className="meta">{c.src}</p>
        <p style={{ marginTop: 8 }}><b>عمل اليوم:</b> {c.act}</p>
        <div className="mini-actions">
          <button onClick={() => copyText(c.title + ": " + c.body + " (" + c.src + ")", ctx.toast)}>نسخ</button>
          <button onClick={() => { ctx.setStudioSeed({ text: c.body, ref: c.src }); ctx.go("studio"); }}>بطاقة صورة</button>
        </div>
      </section>
      <aside className="card flat sticky rise" style={rise(1)}><div className="kicker">جدّد بطاقتك</div>
        <p className="lead" style={{ margin: "10px 0 16px" }}>كل ضغطة تعرض البطاقة التالية من مجموعة منتقاة بمصادرها.</p>
        <button className="btn" style={{ width: "100%" }} onClick={() => ctx.setLearnIdx(ctx.learnIdx + 1)}>
          <Icon name="refresh" /> بطاقة جديدة</button>
        <button className="btn ghost" style={{ width: "100%", marginTop: 10 }} onClick={random}>بطاقة عشوائية</button>
        <button className="btn ghost" style={{ width: "100%", marginTop: 10 }} onClick={toggleSave}>
          {isSaved ? "إزالة من المحفوظة" : "حفظ البطاقة"}</button>
        <button className="btn ghost" style={{ width: "100%", marginTop: 10 }}
          onClick={() => shareText(withSiteLink(c.title + ": " + c.body + " (" + c.src + ") — نور الصدقة"), ctx.toast)}>
          <Icon name="share" /> مشاركة البطاقة</button>
      </aside>
    </div>)}
  </>);
}

/* ---------------- Studio ---------------- */
const SWATCHES = [["#102a22","زمردي دافئ"],["#e3d5b8","رملي هادئ"],["#1c3a2e","أخضر ليلي"],["#3d3222","بني دافئ"],["#14202e","ليلي أزرق"],["#2e1a24","عنابي دافئ"]];
export function Studio({ ctx }) {
  const seed = ctx.studioSeed || {};
  const [text, setText] = useState(seed.text || "أَلَا بِذِكْرِ اللَّهِ تَطْمَئِنُّ الْقُلُوبُ");
  const [ref, setRef] = useState(seed.ref || "الرعد ١٣:٢٨");
  const [color, setColor] = useState("#102a22");
  const [photo, setPhoto] = useState(null);
  const [size, setSize] = useState("square"); // square 1080x1080 | story 1080x1920
  const cvRef = useRef(null);
  const W = 1080, H = size === "story" ? 1920 : 1080;
  useEffect(() => {
    if (ctx.studioSeed) { setText(ctx.studioSeed.text || text); setRef(ctx.studioSeed.ref || ""); }
    // eslint-disable-next-line
  }, [ctx.studioSeed]);
  useEffect(() => {
    const cv = cvRef.current; if (!cv) return;
    const x = cv.getContext("2d");
    const dark = color !== "#e3d5b8", fg = photo ? "#f5ecd7" : (dark ? "#ece0c6" : "#22392f"), gold = "#c9a86a";
    x.fillStyle = color; x.fillRect(0, 0, W, H);
    const drawText = () => {
      x.strokeStyle = gold; x.lineWidth = 3; x.strokeRect(48, 48, W - 96, H - 96);
      x.lineWidth = 1; x.strokeRect(72, 72, W - 144, H - 144);
      x.fillStyle = gold; x.font = "700 34px Georgia,serif"; x.textAlign = "center";
      x.fillText("نـور الـصـدقـة", W / 2, 170);
      x.fillRect(W / 2 - 100, 205, 200, 2);
      x.fillStyle = fg;
      let fs = 64;
      const layout = () => {
        x.font = fs + "px 'Amiri','Traditional Arabic',Georgia,serif";
        const words = text.trim().split(/\s+/).filter(Boolean), lines = []; let line = "";
        for (const w of words) { const t = line ? line + " " + w : w; if (x.measureText(t).width > 820 && line) { lines.push(line); line = w; } else line = t; }
        if (line) lines.push(line);
        return lines;
      };
      let lines = layout();
      while (lines.length > 7 && fs > 34) { fs -= 6; lines = layout(); }
      const lh = fs * 1.75, y0 = H / 2 - ((lines.length - 1) * lh) / 2;
      x.shadowColor = photo ? "rgba(0,0,0,.65)" : "transparent"; x.shadowBlur = photo ? 18 : 0;
      lines.forEach((l, i) => x.fillText(l, W / 2, y0 + i * lh));
      x.shadowBlur = 0;
      if (ref.trim()) { x.fillStyle = gold; x.font = "38px Georgia,serif"; x.fillText(ref.trim(), W / 2, H - 200); }
      x.fillStyle = photo ? "#e8dcc0" : (dark ? "#cfd8c8" : "#6d7a6e"); x.font = "30px Georgia,serif";
      x.fillText("صدقة جارية · شاركها تؤجر بإذن الله", W / 2, H - 115);
    };
    if (photo) {
      const img = new Image();
      img.onload = () => {
        const s = Math.max(W / img.width, H / img.height);
        x.drawImage(img, (W - img.width * s) / 2, (H - img.height * s) / 2, img.width * s, img.height * s);
        x.fillStyle = "rgba(8,26,20,.55)"; x.fillRect(0, 0, W, H);
        drawText();
      };
      img.onerror = drawText;
      img.src = photo;
    } else drawText();
  }, [text, ref, color, photo, size]);
  const download = () => { if (cvRef.current) saveImageDataUrl(cvRef.current.toDataURL("image/png"), "nuralsadaqa-card.png", ctx.toast); };
  const share = () => { if (cvRef.current) shareImageDataUrl(cvRef.current.toDataURL("image/png"), "nuralsadaqa-card.png",
    withSiteLink(text.trim() + (ref.trim() ? " ﴿" + ref.trim() + "﴾" : "") + " — نور الصدقة"), ctx.toast); };
  const pickPhoto = async () => {
    const dataUrl = await pickImageNative();
    if (dataUrl) { setPhoto(dataUrl); ctx.toast("أضيفت صورتك خلفية ✓"); return; }
    document.getElementById("studioPhoto").click();
  };
  const onPhotoFile = e => {
    const f = e.target.files[0]; if (!f) return;
    if (!f.type.startsWith("image/")) { ctx.toast("اختر ملف صورة"); return; }
    const r = new FileReader();
    r.onload = () => { setPhoto(r.result); ctx.toast("أضيفت صورتك خلفية ✓"); };
    r.readAsDataURL(f);
  };
  const randomCard = () => {
    const pool = [
      ["أَلَا بِذِكْرِ اللَّهِ تَطْمَئِنُّ الْقُلُوبُ", "الرعد ١٣:٢٨"],
      ["إِنَّ مَعَ الْعُسْرِ يُسْرًا", "الشرح ٩٤:٦"],
      ["فَاذْكُرُونِي أَذْكُرْكُمْ وَاشْكُرُوا لِي وَلَا تَكْفُرُونِ", "البقرة ٢:١٥٢"],
      ["وَمَن يَتَوَكَّلْ عَلَى اللَّهِ فَهُوَ حَسْبُهُ", "الطلاق ٦٥:٣"],
      ["لَئِن شَكَرْتُمْ لَأَزِيدَنَّكُمْ", "إبراهيم ١٤:٧"],
    ];
    const [t, r] = pool[Math.floor(Math.random() * pool.length)];
    setText(t); setRef(r);
    setColor(SWATCHES[Math.floor(Math.random() * SWATCHES.length)][0]);
  };
  return (<>
    <div className="kicker">بطاقة للمشاركة</div><h1>الاستوديو</h1>
    <p className="lead">اكتب آية أو دعاء، اختر لوناً أو صورتك خلفية، ثم احفظ في المعرض أو شارك صدقة جارية.</p>
    <div className="cols" style={{ marginTop: 20 }}>
      <section className="card rise" style={rise(0)}>
        <canvas id="studioCanvas" ref={cvRef} width={W} height={H} aria-label="معاينة البطاقة"></canvas>
      </section>
      <aside className="card flat sticky rise" style={rise(1)}>
        <div className="field"><label className="fl" htmlFor="studioText">النص</label>
          <textarea id="studioText" rows="3" value={text} onChange={e => setText(e.target.value)}></textarea>
          <div className="hint">تأكد من صحة النص ومصدره قبل النشر.</div></div>
        <div className="field"><label className="fl" htmlFor="studioRef">المصدر / المرجع</label>
          <input type="text" id="studioRef" value={ref} onChange={e => setRef(e.target.value)} /></div>
        <div className="field"><span className="fl">حجم البطاقة</span>
          <div className="seg">
            <button className={size === "square" ? "on" : ""} onClick={() => setSize("square")}>مربعة</button>
            <button className={size === "story" ? "on" : ""} onClick={() => setSize("story")}>قصة / خلفية</button>
          </div></div>
        <div className="field"><span className="fl">لون البطاقة</span>
          <div className="swatches" id="swatches">
            {SWATCHES.map(([c, n]) => <button key={c} title={n} aria-label={n}
              className={c === color && !photo ? "on" : ""} style={{ background: c }}
              onClick={() => { setColor(c); setPhoto(null); }}></button>)}
          </div></div>
        <button className="btn ghost" style={{ width: "100%" }} onClick={pickPhoto}><Icon name="image" /> صورتك خلفية للبطاقة</button>
        <input id="studioPhoto" type="file" accept="image/*" hidden onChange={onPhotoFile} />
        {photo && <button className="btn ghost" style={{ width: "100%", marginTop: 10 }}
          onClick={() => setPhoto(null)}>إزالة الصورة</button>}
        <button className="btn ghost" style={{ width: "100%", marginTop: 10 }} onClick={randomCard}>
          <Icon name="refresh" /> بطاقة عشوائية</button>
        <button className="btn" style={{ width: "100%", marginTop: 14 }} onClick={download}>
          <Icon name="share" /> {NATIVE ? "حفظ في المعرض" : "تحميل الصورة PNG"}</button>
        <button className="btn ghost" style={{ width: "100%", marginTop: 10 }} onClick={share}>مشاركة مباشرة</button>
      </aside>
    </div>
  </>);
}

/* ---------------- Library ---------------- */
export function Library({ ctx }) {
  const [cat, setCat] = useState("الكل");
  const [view, setView] = useState(null); // [cat, file, thumb]
  const cats = ["الكل", ...new Set(LIB.map(x => x[0]))];
  const items = LIB.filter(x => cat === "الكل" || x[0] === cat);
  const nameOf = f => f.split("/").pop();
  if (view) {
    const [c, f] = view;
    return (<>
      <button className="btn ghost small" onClick={() => setView(null)}>→ المكتبة</button>
      <div className="kicker" style={{ marginTop: 18 }}>{c}</div>
      <h1 style={{ fontSize: 34 }}>{nameOf(f)}</h1>
      <section className="card rise" style={{ ...rise(0), marginTop: 16, textAlign: "center" }}>
        <img className="lib-full" src={"assets-pack/" + f} alt={c} />
      </section>
      <div className="lib-actions">
        <button className="btn" onClick={() => saveAsset(f, nameOf(f), ctx.toast)}>
          {NATIVE ? "حفظ في المعرض" : "تحميل"}</button>
        <button className="btn ghost" onClick={() => shareAsset(f, nameOf(f), withSiteLink("نور الصدقة — صدقة جارية"), ctx.toast)}>مشاركة</button>
        <button className="btn ghost" onClick={() => setWallpaper(f, ctx.toast)}>
          {NATIVE ? "تعيين خلفية" : "تحميل لتعيينها خلفية"}</button>
      </div>
      {!NATIVE && <p className="hint" style={{ textAlign: "center" }}>
        <span className="chip">متاح في التطبيق</span> تعيين الخلفية مباشرة والحفظ في المعرض
        والمكتبة كاملة دون إنترنت — في تطبيق أندرويد.</p>}
    </>);
  }
  return (<>
    <div className="kicker">دون إنترنت · {LIB.length} ملفاً داخل التطبيق</div><h1>المكتبة</h1>
    <p className="lead">خلفيات وبطاقات وقوالب أصلية. اضغط أي صورة لحفظها أو مشاركتها أو تعيينها خلفية.</p>
    <div className="cats" style={{ marginTop: 16 }}>
      {cats.map(c => <button key={c} className={c === cat ? "on" : ""} onClick={() => setCat(c)}>{c}</button>)}
    </div>
    <div className="lib-grid">
      {items.map(([c, f, t], i) => (
        <button key={f} className="lib-item rise" style={rise(Math.min(i, 12))} onClick={() => { setView([c, f, t]); window.scrollTo({ top: 0 }); }}>
          <img loading="lazy" src={"assets-pack/" + t} alt={c} /><span>{c}</span>
        </button>))}
    </div>
  </>);
}

/* ---------------- Memorize ---------------- */
export function Memorize({ ctx }) {
  const [mode, setMode] = useState(0);
  const [peek, setPeek] = useState(-1);
  const [surahIdx, setSurahIdx] = useState(() => safeInt(store.get("memSurah", 111), 111, 0, 113)); // الإخلاص
  const [ayahIdx, setAyahIdx] = useState(0);
  const ayahs = QURAN[surahIdx] || [];
  const rawText = ayahs[Math.min(ayahIdx, Math.max(0, ayahs.length - 1))] || "";
  const memBasmala = ayahIdx === 0 ? splitBasmala(surahIdx, rawText) : { basmala: null, rest: rawText };
  const text = memBasmala.rest;
  const words = text.split(/\s+/).filter(Boolean);
  const hideN = [0, Math.ceil(words.length / 3), Math.ceil(words.length * 2 / 3), words.length][mode];
  const chooseSurah = i => { setSurahIdx(i); setAyahIdx(0); setMode(0); store.set("memSurah", i); };
  return (<>
    <div className="kicker">الحفظ بالإخفاء التدريجي</div><h1>الحفظ</h1>
    <p className="lead">اختر أي سورة وآية من المصحف كاملاً، أخفِ الكلمات تدريجياً وسمّع من ذاكرتك.</p>
    <div className="cols" style={{ marginTop: 18 }}>
      <section className="card rise" style={rise(0)}>
        <div className="mem-pickers">
          <div className="field"><label className="fl">السورة</label>
            <select value={surahIdx} onChange={e => chooseSurah(+e.target.value)}>
              {SURAHS.map((n, i) => <option key={i} value={i}>{i + 1}. {n}</option>)}
            </select></div>
          <div className="field"><label className="fl">الآية</label>
            <select value={Math.min(ayahIdx, Math.max(0, ayahs.length - 1))}
              onChange={e => { setAyahIdx(+e.target.value); setMode(0); }}>
              {ayahs.map((_, i) => <option key={i} value={i}>الآية {i + 1}</option>)}
            </select></div>
        </div>
        <h2 style={{ textAlign: "center" }}>سورة {SURAHS[surahIdx]} <span className="meta">({ayahRef(surahIdx, Math.min(ayahIdx, ayahs.length - 1))})</span></h2>
        <div className="mem-controls" role="group" aria-label="درجة الإخفاء">
          {["إظهار الكل", "إخفاء الثلث", "إخفاء الثلثين", "إخفاء الكل"].map((t, i) =>
            <button key={t} className={mode === i ? "on" : ""} onClick={() => setMode(i)}>{t}</button>)}
        </div>
        {memBasmala.basmala && <p className="basmala-line">{memBasmala.basmala}</p>}
        <p className="mem-text">
          {words.map((w, i) => {
            const hidden = i >= words.length - hideN;
            return <React.Fragment key={i}>
              <span className={"w" + (hidden ? " hidden" : "") + (peek === i ? " peek" : "")}
                onClick={() => { if (hidden) { setPeek(i); setTimeout(() => setPeek(-1), 1400); } }}>{w}</span>{" "}
            </React.Fragment>;
          })}
        </p>
        <p className="meta" style={{ textAlign: "center" }}>
          {hideN === 0 ? "كل الكلمات ظاهرة — اقرأ ثم أخفِ تدريجياً"
            : "مخفية " + fmtN(hideN) + " من " + fmtN(words.length) + " كلمة · اضغط كلمة مخفية لكشفها"}
        </p>
        <div className="reader-nav">
          <button className="btn ghost small" disabled={ayahIdx === 0}
            onClick={() => { setAyahIdx(ayahIdx - 1); setMode(0); }}>→ الآية السابقة</button>
          <button className="btn ghost small" disabled={ayahIdx >= ayahs.length - 1}
            onClick={() => { setAyahIdx(ayahIdx + 1); setMode(0); ctx.setMemIdx(ctx.memIdx + 1); }}>الآية التالية ←</button>
        </div>
      </section>
      <aside className="card flat sticky rise" style={rise(1)}><div className="kicker">طريقة الحفظ</div>
        <ol style={{ paddingInlineStart: 20, marginTop: 10, display: "grid", gap: 8 }}>
          <li>اقرأ الآية كاملة ثلاث مرات.</li><li>أخفِ الثلث وسمّع.</li>
          <li>أخفِ الثلثين ثم الكل.</li><li>انتقل للآية التالية وكرر غداً.</li>
        </ol>
        <div className="rule thin"></div>
        <p className="meta">آيات تدرّبت عليها: {fmtN(ctx.memIdx)}</p>
        <button className="btn ghost small" style={{ marginTop: 10 }}
          onClick={() => chooseSurah([111, 112, 113, 107, 102][Math.floor(Math.random() * 5)])}>سورة قصيرة عشوائية</button>
      </aside>
    </div>
  </>);
}
/* ---------------- Zakat ---------------- */
export function Zakat({ ctx }) {
  const cur = currencyOf(ctx.place);
  const [v, setV] = useState({ cash: "10000", gold: "0", debt: "0", nisab: "680000" });
  const num = s => { const n = parseFloat(String(s).replace(",", "."));
    return Number.isFinite(n) ? Math.min(1e12, Math.max(0, n)) : 0; };
  const total = Math.max(0, num(v.cash) + num(v.gold) - num(v.debt)), nisab = num(v.nisab);
  const pct = nisab > 0 ? Math.min(100, total / nisab * 100) : 100;
  const field = (id, key, label, hint) => (
    <div className="field"><label className="fl" htmlFor={id}>{label} ({cur})</label>
      <input type="number" id={id} inputMode="numeric" min="0" value={v[key]}
        onChange={e => setV({ ...v, [key]: e.target.value })} />
      {hint && <div className="hint">{hint}</div>}</div>
  );
  return (<>
    <div className="kicker">حاسبة الزكاة</div><h1>الزكاة</h1>
    <p className="lead">الزكاة ربع العشر (٢٫٥٪) من مالك إذا بلغ <b>النصاب</b> وحال عليه الحول. النصاب هو الحد الأدنى الذي تجب عنده الزكاة، ويعادل قيمة ٨٥ غراماً من الذهب تقريباً — حدّثه بسعر الذهب الحالي في بلدك.</p>
    <div className="cols" style={{ marginTop: 20 }}>
      <section className="card rise" style={rise(0)}>
        {field("zCash", "cash", "المال النقدي والمدخرات", "كل ما تملكه من نقد وحسابات ومدخرات.")}
        {field("zGold", "gold", "قيمة الذهب والفضة وعروض التجارة")}
        {field("zDebt", "debt", "ديون مستحقة عليك الآن", "تُخصم من مالك قبل الحساب.")}
        {field("zNisab", "nisab", "النصاب الحالي", "قيمة ٨٥ غرام ذهب تقريباً — عدّلها حسب سعر اليوم.")}
      </section>
      <aside className="sticky">
        <div className="zakat-result rise" style={rise(1)} id="zResult" aria-live="polite">
          {nisab <= 0 ? (<>
            <p className="big">أدخل قيمة النصاب أولاً</p>
            <p className="meta" style={{ marginTop: 8 }}>النصاب هو قيمة ٨٥ غراماً من الذهب بسعر اليوم في بلدك — بلا قيمة صحيحة لا يمكن الحكم بوجوب الزكاة.</p>
          </>) : total < nisab ? (<>
            <p className="big">مالك أقل من النصاب، لا زكاة مستحقة</p>
            <p className="meta" style={{ marginTop: 8 }}>مالك {fmtN(total)} {cur}، والنصاب {fmtN(nisab)} {cur} — ينقصك {fmtN(nisab - total)} {cur} لبلوغ النصاب. الصدقة التطوعية بابها مفتوح دائماً.</p>
            <div className="bar" style={{ marginTop: 16 }}><i style={{ width: pct + "%" }}></i></div>
            <p className="hint">{fmtN(pct)}٪ من النصاب</p>
          </>) : (<>
            <p className="meta">بلغ مالك النصاب — زكاتك المستحقة</p>
            <p className="amount">{fmtN(total * 0.025)} {cur}</p>
            <p className="meta">٢٫٥٪ من {fmtN(total)} {cur}، إذا حال الحول على مالك.</p>
            <div className="bar" style={{ marginTop: 16 }}><i style={{ width: "100%" }}></i></div>
          </>)}
        </div>
        <section className="card flat rise" style={{ ...rise(2), marginTop: 16 }}><div className="kicker">كيف تُحسب؟</div>
          <div className="kv"><span>مجموع مالك</span><b>{fmtN(total)} {cur}</b></div>
          <div className="kv"><span>النصاب</span><b>{fmtN(nisab)} {cur}</b></div>
          <div className="kv"><span>النسبة</span><b>٢٫٥٪ (ربع العشر)</b></div>
          <p className="hint" style={{ marginTop: 10 }}>حساب إرشادي — للفتوى في حالتك الخاصة اسأل عالماً تثق به. تذكّر شرط مرور الحول القمري على المال.</p>
        </section>
      </aside>
    </div>
  </>);
}


/* ---------------- Mosques ---------------- */
export function Mosques({ ctx }) {
  const city = placeLabel(ctx.place);
  const times = useMemo(() => prayerTimes(new Date(), ctx.place), [ctx.place]);
  const mapsUrl = "https://www.google.com/maps/search/" +
    encodeURIComponent("مسجد " + ctx.place.city);
  return (<>
    <div className="kicker">بيوت الله</div><h1>المساجد</h1>
    <p className="lead">ابحث عن مساجد {city} على الخريطة، وأوقات الصلاة لمدينتك هنا.</p>
    <div className="cols" style={{ marginTop: 20 }}>
      <section className="card rise" style={rise(0)}>
        <Picker place={ctx.place} setPlace={ctx.setPlace} toast={ctx.toast} />
        <button className="btn" style={{ width: "100%", marginTop: 8 }}
          onClick={() => openExternal(mapsUrl)}><Icon name="mosque" /> مساجد قريبة على الخريطة</button>
        <button className="btn ghost" style={{ width: "100%", marginTop: 10 }}
          onClick={() => openExternal("https://www.google.com/maps/search/" +
            encodeURIComponent("mosque near " + ctx.place.lat + "," + ctx.place.lng))}>
          مساجد حول مدينتي (تقريبي)</button>
        <p className="hint" style={{ marginTop: 12 }}>
          تفتح الخرائط خارج التطبيق. قائمة مساجد موثقة داخل التطبيق تُضاف بعد اعتماد بياناتها.
        </p>
      </section>
      <aside className="card flat sticky rise" style={rise(1)}><div className="kicker">أوقات اليوم</div>
        <div style={{ marginTop: 8 }}>
          {PKEYS.map(([k, n]) => <div className="kv" key={k}><span>{n}</span><b>{fmtTime(times[k], ctx.place.tz)}</b></div>)}
        </div>
        <button className="btn ghost small" style={{ marginTop: 12 }} onClick={() => ctx.go("home")}>العدّ التنازلي للصلاة</button>
        <button className="btn ghost small" style={{ marginTop: 10 }}
          onClick={() => shareText(withSiteLink("أوقات الصلاة اليوم في " + city + ": " +
            PKEYS.map(([k, n]) => n + " " + fmtTime(times[k], ctx.place.tz)).join(" · ") + " — نور الصدقة"), ctx.toast)}>
          مشاركة الأوقات</button>
      </aside>
    </div>
  </>);
}

/* ---------------- Account ---------------- */
export function Account({ ctx }) {
  const [name, setName] = useState(ctx.name);
  const [delOpen, setDelOpen] = useState(false);
  const [delPass, setDelPass] = useState("");
  const [delBusy, setDelBusy] = useState(false);
  const [delErr, setDelErr] = useState("");
  const doDeleteAccount = async () => {
    if (delBusy || !delPass) return;
    setDelBusy(true); setDelErr("");
    try {
      const { status, data } = await authPost("delete-account",
        { password: delPass, confirm_delete: true });
      if (status >= 400 || !data.ok) { setDelErr(authErrorAr(status, data)); return; }
      setDelPass("");
      ctx.toast("حُذف حسابك ومُحيت بياناتك الشخصية من الخادم.");
      await ctx.signOut();
    } catch (e) {
      setDelErr("تعذّر الاتصال بالخادم — لم يُحذف شيء. تحقق من الإنترنت وحاول مجدداً.");
    } finally { setDelBusy(false); }
  };
  const doExport = () => {
    const data = JSON.stringify({ app: "nuralsadaqa", v: 17, version: APP_VERSION, name: ctx.name, place: ctx.place,
      city: ctx.city, adhkarDone: ctx.adhkarDone, memIdx: ctx.memIdx, learnIdx: ctx.learnIdx,
      bookmarks: ctx.bookmarks, lastRead: ctx.lastRead, savedLearn: ctx.savedLearn,
      theme: ctx.theme, font: ctx.font, notif: ctx.notif }, null, 2);
    saveTextFile(data, "nuralsadaqa-progress.json", ctx.toast);
  };
  const doImport = e => {
    const f = e.target.files[0]; if (!f) return;
    f.text().then(t => {
      try {
        const d = JSON.parse(t);
        if (d.app !== "nuralsadaqa") throw 0;
        ctx.setName(d.name || ""); setName(d.name || "");
        if (d.place) ctx.setPlace(safePlace(d.place, ctx.place), true);
        ctx.setAdhkarDone(safeInt(d.adhkarDone)); ctx.setMemIdx(safeInt(d.memIdx));
        if (d.learnIdx != null) ctx.setLearnIdx(safeInt(d.learnIdx));
        ctx.setBookmarks(safeBookmarks(d.bookmarks)
          .filter(([si, ai]) => ai < AYAH_COUNTS[si]));
        const lr = safeLastRead(d.lastRead);
        if (lr && lr[1] < AYAH_COUNTS[lr[0]]) ctx.setLastRead(lr);
        ctx.setSavedLearn(safeIndexList(d.savedLearn));
        if (d.theme) ctx.setTheme(d.theme);
        if (d.font) ctx.setFont(d.font);
        ctx.toast("استُورد تقدمك بنجاح ✓");
      } catch (err) { ctx.toast("ملف غير صالح — اختر ملف تقدم نور الصدقة"); }
    });
    e.target.value = "";
  };
  return (<>
    <div className="kicker">حسابك وتقدمك</div><h1>حسابي</h1>
    <p className="lead">{ctx.user
      ? "تقدمك محفوظ على هذا الجهاز أولاً، ويُزامَن مع حسابك حتى يعود إليك على أي جهاز — لا يضيع بتغيير الهاتف."
      : "أنت تستعمل نور الصدقة كضيف، وكل شيء يعمل. تقدمك محفوظ على هذا الجهاز؛ والحساب المجاني اختياري لمزامنته على أجهزتك فقط."}</p>
    <div className="cols" style={{ marginTop: 20 }}>
      <section className="card rise" style={rise(0)}>
        {!ctx.user && (<>
          <AuthForm toast={ctx.toast} onAuthed={ctx.onAuthed}
            keptProgress={ctx.adhkarDone > 0 || (ctx.bookmarks || []).length > 0
              || !!ctx.lastRead || (ctx.savedLearn || []).length > 0} />
          <div className="rule thin"></div>
        </>)}
        <div className="field"><label className="fl" htmlFor="accName">اسمك (اختياري)</label>
          <input type="text" id="accName" value={name} placeholder="مثال: عبد النور"
            onChange={e => setName(e.target.value)} /></div>
        <button className="btn small" onClick={() => { ctx.setName(name.trim()); ctx.toast("حُفظ اسمك ✓"); }}>حفظ الاسم</button>
        <div className="rule thin"></div>
        {ctx.user && (<>
          <div className="kv"><span>الحساب</span><b dir="ltr">{ctx.user ? ctx.user.email : "—"}</b></div>
          <div className="kv"><span>المزامنة</span><b>{
            ctx.authState === "offline" ? "دون اتصال — ستُزامَن عند عودة الاتصال"
            : ctx.syncStatus === "syncing" ? "جارٍ المزامنة…"
            : ctx.syncStatus === "pending" ? "بانتظار الاتصال — محفوظ على جهازك"
            : "متزامن مع حسابك"}</b></div>
          <div style={{ display: "flex", gap: 10, flexWrap: "wrap", marginTop: 12 }}>
            <button className="btn ghost small" onClick={() => ctx.syncNow()}>مزامنة الآن</button>
            <button className="btn ghost small" onClick={() => ctx.signOut()}>تسجيل الخروج</button>
          </div>
          <p className="hint">تسجيل الخروج لا يحذف تقدمك: يبقى على هذا الجهاز ومع حسابك.</p>
          <div className="rule thin"></div>
          {!delOpen
            ? <button className="btn ghost small" onClick={() => setDelOpen(true)}>حذف حسابي نهائياً</button>
            : (<div>
                <p className="hint" role="alert">حذف الحساب نهائي: يُمحى بريدك واسمك وتقدمك المُزامَن من الخادم،
                  ولا يمكن التراجع. تقدمك على هذا الجهاز يبقى كما هو. أكّد بكلمة مرورك:</p>
                <div className="field"><label className="fl" htmlFor="delPass">كلمة المرور</label>
                  <input type="password" id="delPass" autoComplete="current-password" dir="ltr"
                    value={delPass} onChange={e => setDelPass(e.target.value)} /></div>
                {delErr && <p className="gate-error" role="alert">{delErr}</p>}
                <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
                  <button className="btn small" disabled={delBusy || !delPass} onClick={doDeleteAccount}>
                    {delBusy ? "جارٍ الحذف…" : "نعم، احذف حسابي"}</button>
                  <button className="btn ghost small" disabled={delBusy}
                    onClick={() => { setDelOpen(false); setDelPass(""); setDelErr(""); }}>إلغاء</button>
                </div>
              </div>)}
        </>)}
        <div className="rule thin"></div>
        <div className="kv"><span>أذكار مكتملة</span><b>{fmtN(ctx.adhkarDone)}</b></div>
        <div className="kv"><span>مدينتك</span><b>{placeLabel(ctx.place)}</b></div>
        <div className="kv"><span>علامات القرآن</span><b>{fmtN((ctx.bookmarks || []).length)}</b></div>
        <div className="kv"><span>بطاقات محفوظة</span><b>{fmtN((ctx.savedLearn || []).length)}</b></div>
        <div className="kv"><span>آيات حفظ تدرّبت عليها</span><b>{fmtN(ctx.memIdx)}</b></div>
      </section>
      <aside className="card flat sticky rise" style={rise(1)}><div className="kicker">نسخة احتياطية</div>
        <p className="lead" style={{ margin: "10px 0 14px" }}>
          صدّر تقدمك ملفاً إلى {NATIVE ? "التنزيلات" : "جهازك"}، أو استورده على جهاز آخر.</p>
        <button className="btn ghost" style={{ width: "100%" }} onClick={doExport}>تصدير التقدم</button>
        <label className="btn ghost" style={{ width: "100%", marginTop: 10 }}>استيراد التقدم
          <input type="file" accept="application/json,.json" hidden onChange={doImport} /></label>
      </aside>
    </div>
  </>);
}

/* ---------------- More ---------------- */
export function More({ ctx }) {
  useEffect(() => {
    if (ctx.deepLink === "about") {
      const el = document.getElementById("about");
      if (el) setTimeout(() => el.scrollIntoView({ behavior: "smooth" }), 350);
    }
  }, [ctx.deepLink]);
  const toggleNotif = async () => {
    if (ctx.notif) {
      ctx.setNotif(false); cancelPrayerNotifications();
      ctx.toast("أوقفت تنبيهات الصلاة");
      return;
    }
    if (!NATIVE) { ctx.toast("التنبيهات تعمل في تطبيق أندرويد"); return; }
    const granted = await requestNativePermission("notifications");
    if (!granted) { ctx.toast("اسمح بالإشعارات من إعدادات الهاتف"); return; }
    await requestNativePermission("exact_alarm");
    const ok = schedulePrayerNotifications(ctx.place);
    ctx.setNotif(true);
    ctx.toast(ok ? "تنبيهات الصلاة مفعّلة لسبعة أيام ✓" : "فُعّلت — افتح التطبيق أسبوعياً لتجديدها");
  };
  const testNotif = async () => {
    if (!NATIVE || !NATIVE.notify) { ctx.toast("التنبيهات تعمل في تطبيق أندرويد"); return; }
    const granted = await requestNativePermission("notifications");
    if (!granted) { ctx.toast("اسمح بالإشعارات من إعدادات الهاتف"); return; }
    NATIVE.notify("نور الصدقة", "تنبيه تجريبي — تنبيهات الصلاة تعمل ✓");
    ctx.toast("أُرسل تنبيه تجريبي");
  };
  return (<>
    <div className="kicker">الإعدادات والأقسام</div><h1>المزيد</h1>
    <div className="cols" style={{ marginTop: 18 }}><div>
      <section className="card rise" style={rise(0)}><h2>كل الأقسام</h2>
        {[["عبادة يومية", ["home","quran","adhkar","learn","memorize"]],
          ["أدوات نافعة", ["studio","library","zakat","mosques"]],
          ["حسابك", ["account"]]].map(([title, keys]) => (
          <div key={title}><div className="group-title">{title}</div>
            <div className="quick">
              {keys.map(k => { const [, t, i] = NAV.find(n => n[0] === k); return (
                <button key={k} onClick={() => ctx.go(k)}><Icon name={i} /><span>{t}</span></button>); })}
            </div></div>))}
      </section>
      <section className="card rise" style={{ ...rise(1), marginTop: 18 }}><h2>تنبيهات الصلاة</h2>
        <p className="lead" style={{ marginTop: 8 }}>
          تنبيه عند كل صلاة لسبعة أيام قادمة حسب مدينتك، دون إنترنت ودون استنزاف بطارية.</p>
        <div style={{ display: "flex", gap: 10, flexWrap: "wrap", marginTop: 14 }}>
          <button className="btn small" onClick={toggleNotif}>
            {ctx.notif ? "إيقاف التنبيهات" : "تفعيل تنبيهات الصلاة"}</button>
          <button className="btn ghost small" onClick={testNotif}>تنبيه تجريبي</button>
        </div>
        {ctx.notif && <p className="hint">مفعّلة ✓ — تُجدَّد تلقائياً كلما فتحت التطبيق.</p>}
        {!NATIVE && <p className="hint"><span className="chip">متاح في التطبيق</span>
          تنبيهات الصلاة تعمل في تطبيق أندرويد دون إنترنت؛ في المتصفح لا يمكن تنبيهك والتطبيق مغلق.</p>}
      </section>
      <section className="card rise" style={{ ...rise(2), marginTop: 18 }}><h2>التحديثات</h2>
        <div className="kv" style={{ marginTop: 8 }}><span>إصدارك الحالي</span><b dir="ltr">{APP_VERSION}</b></div>
        <p className="hint">نتحقق من وجود إصدار جديد مرة يومياً عند فتح التطبيق، ونعرض «ما الجديد»
          دون إلزام — صلاتك وقرآنك لا يتوقفان على تحديث أبداً.</p>
        <button className="btn ghost small" style={{ marginTop: 10 }}
          onClick={() => ctx.checkUpdatesManual && ctx.checkUpdatesManual()}>التحقق من التحديثات الآن</button>
      </section>
      <section className="card rise" id="about" style={{ ...rise(2), marginTop: 18 }}><h2>عن نور الصدقة</h2>
        <p className="lead" style={{ marginTop: 8 }}>تطبيق قرآن وصلاة وأذكار، مجاني بالكامل بلا إعلانات ولا اشتراكات، صدقة جارية. المصحف كاملاً دون إنترنت.</p>
        <div className="rule thin"></div>
        <p className="meta">نص القرآن: مشروع تنزيل Tanzil (الرسم العثماني ١٫١) — رخصة CC BY 3.0 ·{" "}
          <button type="button" className="linklike" dir="ltr"
            onClick={() => openExternal("https://tanzil.net")}>tanzil.net</button><br />
          المحتوى الديني الآخر قيد مراجعة العلماء قبل الاعتماد النهائي.</p>
        <p className="meta" style={{ marginTop: 8 }}>الخصوصية: لا إعلانات، لا أدوات تتبّع، ولا بيع للبيانات.
          التطبيق يعمل كاملاً دون حساب. مواقيتك وقبلتك تُحسب على جهازك؛ وإن سجّلت دخولك
          يُزامَن تقدمك ومدينتك المختارة بإحداثيات تقريبية على مستوى المدينة فقط
          (لا إحداثيات GPS دقيقة أبداً) ليرجعا إليك على أي جهاز.
          حذف الحساب متاح من قسم «حسابي» في أي وقت.</p>
        <p className="meta" style={{ marginTop: 8 }}>إعداد وتطوير: بلهاشمي محمد عبد النور · الإصدار {APP_VERSION}</p>
        <div style={{ display: "flex", gap: 10, flexWrap: "wrap", marginTop: 12 }}>
          <button className="btn ghost small"
            onClick={() => shareText(SHARE_APP, ctx.toast)}><Icon name="share" /> شارك التطبيق</button>
          <button className="btn ghost small"
            onClick={() => copyText(SHARE_APP, ctx.toast)}>نسخ دعوة المشاركة</button>
        </div>
      </section>
    </div>
    <aside className="card flat sticky rise" style={rise(2)}><h2>المظهر</h2>
      <div className="field" style={{ marginTop: 14 }}><span className="fl">الوضع</span>
        <div className="seg" id="themeSeg">
          {[["dark","دافئ داكن"],["auto","تلقائي"],["light","رملي هادئ"]].map(([v, t]) =>
            <button key={v} className={ctx.theme === v ? "on" : ""} onClick={() => ctx.setTheme(v)}>{t}</button>)}
        </div></div>
      <div className="field"><span className="fl">حجم الخط</span>
        <div className="seg" id="fontSeg">
          {[[15,"صغير"],[16,"متوسط"],[18,"كبير"]].map(([v, t]) =>
            <button key={v} className={ctx.font === v ? "on" : ""} onClick={() => ctx.setFont(v)}>{t}</button>)}
        </div></div>
      <h2 style={{ marginTop: 18 }}>المكان</h2>
      <Picker place={ctx.place} setPlace={ctx.setPlace} toast={ctx.toast} />
      <p className="hint">الصلاة والقبلة والهجري والمنطقة الزمنية وعملة الزكاة تتغير تلقائياً مع المكان.</p>
    </aside></div>
  </>);
}
export { store };
