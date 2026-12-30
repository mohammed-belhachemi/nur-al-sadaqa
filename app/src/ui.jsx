import React, { useEffect, useMemo, useState } from "react";
import { PL, placeLabel, placeFromCoords, authPost, authErrorAr, SHARE_APP, shareText, APP_VERSION } from "./lib.js";

const PATHS = {
  home: "M3 11 12 3l9 8M5 10v10h14V10",
  book: "M12 5c-2-1.6-5-2-8-2v16c3 0 6 .4 8 2 2-1.6 5-2 8-2V3c-3 0-6 .4-8 2Zm0 0v16",
  beads: null, // circles below
  learn: "M12 21c-4-3.5-7-6.6-7-10a7 7 0 0 1 14 0c0 3.4-3 6.5-7 10ZM12 21V9",
  dots: null,
  studio: "M21 15l-5-5L5 21",
  mosque: "M12 3c3 3 5 5 5 8H7c0-3 2-5 5-8ZM5 21V11h14v10M10 21v-4a2 2 0 0 1 4 0v4M12 3V1.5",
  user: "M4 21c1.5-4 5-5.5 8-5.5s6.5 1.5 8 5.5",
  scale: "M12 3v18M6 21h12M12 6H5m7 0h7M5 6l-2.5 6a3.5 3.5 0 0 0 5 0L5 6Zm14 0-2.5 6a3.5 3.5 0 0 0 5 0L19 6Z",
  mem: "M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5v14ZM4 19.5A2.5 2.5 0 0 0 6.5 22H20v-5",
  refresh: "M20 12a8 8 0 1 1-2.3-5.6M20 3v5h-5",
  share: "M12 15V3m0 0L8 7m4-4 4 4M5 13v8h14v-8",
  pin: "M12 21s-7-5.6-7-11a7 7 0 0 1 14 0c0 5.4-7 11-7 11Z",
  bookmark: "M7 3h10v18l-5-4-5 4Z",
  image: "M4 5h16v14H4zM4 16l5-5 3 3 3-3 5 5",
};
export function Icon({ name }) {
  return (
    <svg className="ic" viewBox="0 0 24 24" aria-hidden="true">
      {name === "beads" && (<><circle cx="12" cy="12" r="8.5" /><circle cx="12" cy="3.5" r="1.4" /><circle cx="20.5" cy="12" r="1.4" /><circle cx="12" cy="20.5" r="1.4" /><circle cx="3.5" cy="12" r="1.4" /></>)}
      {name === "dots" && (<><circle cx="5" cy="12" r="1.6" /><circle cx="12" cy="12" r="1.6" /><circle cx="19" cy="12" r="1.6" /></>)}
      {name === "studio" && (<><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="9" cy="9" r="2" /><path d={PATHS.studio} /></>)}
      {name === "user" && (<><circle cx="12" cy="8" r="4" /><path d={PATHS.user} /></>)}
      {name === "pin" && <><path d={PATHS.pin} /><circle cx="12" cy="10" r="2.6" /></>}
      {name === "image" && <><rect x="3" y="5" width="18" height="14" rx="2" /><circle cx="9" cy="10" r="1.8" /><path d="M3 17l6-5 4 3 3-2 5 4" /></>}
      {PATHS[name] && !["studio","user","pin","image"].includes(name) && <path d={PATHS[name]} />}
    </svg>
  );
}
export const NAV = [["home","الرئيسية","home"],["quran","القرآن","book"],["adhkar","الأذكار","beads"],
  ["learn","تعلّم","learn"],["studio","الاستوديو","studio"],["library","المكتبة","studio"],
  ["memorize","الحفظ","mem"],["zakat","الزكاة","scale"],["mosques","المساجد","mosque"],
  ["account","حسابي","user"],["more","المزيد","dots"]];
export const BOTTOM = NAV.filter(([k]) => ["home","quran","adhkar","learn","more"].includes(k));
export const rise = i => ({ "--d": Math.min(i * 40, 240) + "ms" }); // M02 stagger cap

// Country / province / city picker over offline window.PLACES (places.js)
export function Picker({ place, setPlace, toast }) {
  const [country, setCountry] = useState(place.country);
  const [prov, setProv] = useState(place.prov || "");
  useEffect(() => { setCountry(place.country); setProv(place.prov || ""); }, [place]);
  const subs = PL.subs[country] || [];
  const cities = useMemo(() => {
    let list = PL.cities.filter(c => c[1] === country && (!prov || c[2] === prov));
    if (!list.length) list = PL.cities.filter(c => c[1] === country);
    return list;
  }, [country, prov]);
  const curIdx = cities.findIndex(c => c[0] === place.city && country === place.country);
  const gps = () => {
    if (!navigator.geolocation) { toast("GPS غير متاح على هذا الجهاز"); return; }
    toast("جارٍ تحديد موقعك…");
    navigator.geolocation.getCurrentPosition(pos => {
      // Coarse only (v17.6): snap to the nearest known city and use
      // that city's rounded coordinates — raw GPS is never stored.
      const place = placeFromCoords(pos.coords.latitude, pos.coords.longitude);
      if (!place) { toast("تعذّر GPS — اختر مدينتك يدوياً"); return; }
      setPlace(place);
    }, () => toast("تعذّر GPS — اختر مدينتك يدوياً"),
    { timeout: 12000, enableHighAccuracy: false, maximumAge: 600000 });
  };
  return (
    <div className="picker">
      <div className="field"><label className="fl">الدولة</label>
        <select value={country} onChange={e => { setCountry(e.target.value); setProv(""); }}>
          {PL.countries.map(c => <option key={c[0]} value={c[0]}>{c[1]} ({c[0]})</option>)}
        </select></div>
      <div className="field"><label className="fl">الولاية / المحافظة</label>
        <select value={prov} onChange={e => setProv(e.target.value)}>
          {subs.length ? subs.map(s => <option key={s[0]} value={s[0]}>{s[1]}</option>) : <option value="">—</option>}
        </select></div>
      <div className="field"><label className="fl">المدينة</label>
        <select value={curIdx >= 0 ? curIdx : ""} onChange={e => {
          const c = cities[+e.target.value];
          if (c) setPlace({ city: c[0], country: c[1], prov: c[2], lat: c[3], lng: c[4], tz: c[5] });
        }}>
          {curIdx < 0 && <option value="">اختر مدينة…</option>}
          {cities.map((c, i) => <option key={i} value={i}>{c[0]}</option>)}
        </select></div>
      <button className="btn ghost small" type="button" onClick={gps}><Icon name="pin" /> موقعي الحالي (GPS)</button>
      <p className="hint">الموقع تقريبي على مستوى المدينة فقط — لا تُحفظ إحداثيات GPS الدقيقة أبداً. ابحث بكتابة أول حروف الاسم داخل القائمة. {PL.countries.length} دولة · {Object.values(PL.subs).reduce((a, v) => a + v.length, 0)} ولاية/محافظة · {PL.cities.length} مدينة — دون إنترنت.</p>
    </div>
  );
}
export { placeLabel };

/* Optional account form (v17.6 guest mode): the app is fully usable
   without an account; signing in only adds progress sync. On sign-in
   the caller merges local guest progress with the server document
   (mergeProgress) — guest progress is never wiped. */
export function AuthForm({ toast, onAuthed, keptProgress }) {
  const [mode, setMode] = useState("login"); // login | register | forgot
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [displayName, setDisplayName] = useState("");
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const [note, setNote] = useState("");
  const submit = async e => {
    e.preventDefault();
    if (busy) return;
    setBusy(true); setErr(""); setNote("");
    try {
      if (mode === "forgot") {
        const { status, data } = await authPost("forgot-password", { email: email.trim() });
        if (status >= 400) setErr(authErrorAr(status, data));
        else setNote("إن كان هذا البريد مسجلاً، أرسلنا إليه رابط استعادة كلمة المرور.");
        return;
      }
      const { status, data } = await authPost(mode, mode === "register"
        ? { email: email.trim(), password, display_name: displayName.trim(), lang: "ar" }
        : { email: email.trim(), password });
      if (status >= 400 || !data.user) { setErr(authErrorAr(status, data)); return; }
      onAuthed(data.user, mode === "register"
        ? "أهلاً بك — أُنشئ حسابك، وتقدمك على هذا الجهاز سيُحفظ معه." : "أهلاً بعودتك.");
    } catch (ex) {
      setErr("تعذّر الاتصال بالخادم — تحقق من الإنترنت وحاول مجدداً. التطبيق يعمل كاملاً دون حساب، وتقدمك على هذا الجهاز لم يضع.");
    } finally { setBusy(false); }
  };
  return (<div>
    <h2>حساب اختياري للمزامنة</h2>
    <p className="lead" style={{ marginTop: 8 }}>
      نور الصدقة يعمل كاملاً دون حساب: القرآن والصلاة والأذكار وكل الأقسام،
      وتقدمك يُحفظ على هذا الجهاز. الحساب المجاني اختياري، فائدته فقط أن
      تقدمك يُزامَن ويرجع إليك على أي جهاز. بلا إعلانات، وبلا بيع لبياناتك.</p>
    {keptProgress && <p className="gate-note">تقدمك على هذا الجهاز سيُدمج مع حسابك عند تسجيل الدخول — لن يضيع منه شيء.</p>}
    <div className="seg" style={{ margin: "18px 0" }} role="tablist" aria-label="الدخول أو إنشاء حساب">
      <button className={mode === "login" ? "on" : ""} onClick={() => { setMode("login"); setErr(""); }}>تسجيل الدخول</button>
      <button className={mode === "register" ? "on" : ""} onClick={() => { setMode("register"); setErr(""); }}>حساب جديد</button>
    </div>
    <form onSubmit={submit}>
      {mode === "register" && (
        <div className="field"><label className="fl" htmlFor="authName">اسمك (اختياري)</label>
          <input type="text" id="authName" autoComplete="name" value={displayName}
            onChange={e => setDisplayName(e.target.value)} /></div>)}
      <div className="field"><label className="fl" htmlFor="authEmail">البريد الإلكتروني</label>
        <input type="email" id="authEmail" autoComplete="email" required dir="ltr"
          value={email} onChange={e => setEmail(e.target.value)} /></div>
      {mode !== "forgot" && (
        <div className="field"><label className="fl" htmlFor="authPass">كلمة المرور</label>
          <input type="password" id="authPass" required minLength={mode === "register" ? 10 : 1}
            autoComplete={mode === "register" ? "new-password" : "current-password"} dir="ltr"
            value={password} onChange={e => setPassword(e.target.value)} />
          {mode === "register" && <div className="hint">١٠ أحرف على الأقل، وليست كلمة شائعة.</div>}</div>)}
      {err && <p className="gate-error" role="alert">{err}</p>}
      {note && <p className="gate-note" role="status">{note}</p>}
      <button className="btn" style={{ width: "100%" }} type="submit" disabled={busy}>
        {busy ? "جارٍ العمل…" : mode === "register" ? "إنشاء حسابي مجاناً"
          : mode === "forgot" ? "إرسال رابط الاستعادة" : "تسجيل الدخول"}</button>
    </form>
    <div style={{ display: "flex", gap: 10, flexWrap: "wrap", justifyContent: "center", marginTop: 14 }}>
      {mode !== "forgot"
        ? <button className="btn ghost small" onClick={() => { setMode("forgot"); setErr(""); setNote(""); }}>نسيت كلمة المرور؟</button>
        : <button className="btn ghost small" onClick={() => setMode("login")}>عودة لتسجيل الدخول</button>}
      <a className="btn ghost small" href="https://t.me/nuralsadaqa" target="_blank" rel="noopener noreferrer">الدعم عبر تيليغرام</a>
      <button className="btn ghost small" onClick={() => shareText(SHARE_APP, toast)}>
        <Icon name="share" /> شارك التطبيق</button>
    </div>
    <p className="hint" style={{ textAlign: "center", marginTop: 16 }}>
      الإصدار {APP_VERSION} · إعداد وتطوير: بلهاشمي محمد عبد النور</p>
  </div>);
}
