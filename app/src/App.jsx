import React, { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { DAILY, AYAH_COUNTS } from "./data.js";
import { store, fmtN, PKEYS, fmtTime, hijri, greg, methodFor, qibla, nextPrayer,
  placeLabel, defaultPlace, shareText, copyText, SHARE_APP, APP_VERSION, withSiteLink,
  schedulePrayerNotifications, safeInt, safeStr, safePlace, safeBookmarks,
  safeLastRead, safeCounts, safeIndexList, safeTheme, safeFont, safeAccount,
  mergeProgress, authMe, authPost, progressGet, progressSave,
  clearApiToken, checkForUpdate, UPDATE_DISMISSED_KEY, UPDATE_NOTIFIED_KEY,
  NATIVE, openExternal } from "./lib.js";
import { Icon, NAV, BOTTOM, rise } from "./ui.jsx";
import { Quran, Adhkar, Learn, Studio, Library, Memorize, Zakat, Mosques, Account, More } from "./pages.jsx";

const QUICK_SUB = { quran:"١١٤ سورة", adhkar:"عدادات يومية", learn:"بطاقات متجددة", studio:"بطاقة للمشاركة",
  library:"خلفيات وبطاقات دون إنترنت", memorize:"إخفاء تدريجي", zakat:"حاسبة واضحة", mosques:"قربك",
  account:"حسابك وتقدمك", more:"المظهر والإعدادات" };

/* Countdown ticks inside the hero only — the rest of Home never re-renders
   every second. */
function PrayerHero({ ctx }) {
  const [now, setNow] = useState(() => new Date());
  useEffect(() => { // tick scoped to hero; paused while hidden (battery)
    const tick = () => { if (!document.hidden) setNow(new Date()); };
    const t = setInterval(tick, 1000);
    document.addEventListener("visibilitychange", tick);
    return () => { clearInterval(t); document.removeEventListener("visibilitychange", tick); };
  }, []);
  const { times, next, prev } = nextPrayer(now, ctx.place);
  const remain = next.at ? Math.max(0, Math.floor((next.at - now) / 1000)) : 0;
  const span = next.at && prev.at ? (next.at - prev.at) / 1000 : 0;
  const frac = span > 0 ? Math.min(1, Math.max(0, remain / span)) : 0;
  const R = 74, C = 2 * Math.PI * R;
  const hh = String(Math.floor(remain / 3600)).padStart(2, "0"),
        mm = String(Math.floor(remain % 3600 / 60)).padStart(2, "0"),
        ss = String(remain % 60).padStart(2, "0");
  return (
    <section className="hero rise" style={rise(0)} aria-label="الصلاة القادمة">
      <div className="hero-top">
        <div><div className="kicker">{hijri(now, ctx.place.tz)}</div>
          <div className="meta">{greg(now, ctx.place.tz)} · {placeLabel(ctx.place)}</div></div>
        <button className="btn ghost small" onClick={() => ctx.go("more")}>
          <Icon name="pin" /> {placeLabel(ctx.place)}</button>
      </div>
      <div className="rule"></div>
      <div className="next-flex">
        <div className="ring-wrap" role="timer" aria-label={"متبقي على " + next.n}>
          <svg viewBox="0 0 168 168">
            <circle className="ring-bg" cx="84" cy="84" r={R} />
            <circle className="ring-fg" cx="84" cy="84" r={R}
              strokeDasharray={C} strokeDashoffset={C * (1 - frac)} />
          </svg>
          <div className="ring-center">
            <div className="next-label">الصلاة القادمة</div>
            <div className="countdown" id="countdown">{hh}:{mm}:{ss}</div>
            <div className="meta">متبقية</div>
          </div>
        </div>
        <div style={{ flex: 1, minWidth: 220 }}>
          <div className="next-name">{next.n}</div>
          <div className="meta">على الساعة {fmtTime(next.at, ctx.place.tz)} · طريقة {methodFor(ctx.place.country)[2]} · القبلة {fmtN(qibla(ctx.place.lat, ctx.place.lng))}° · {ctx.place.tz}</div>
        </div>
      </div>
      <div className="times">
        {PKEYS.map(([k, n], i) => (
          <div key={k} className={"time rise" + (k === next.k ? " next" : "")} style={rise(i + 1)}>
            <div className="tn">{n}</div><div className="tt">{fmtTime(times[k], ctx.place.tz)}</div>
          </div>))}
      </div>
      <p className="hint" style={{ marginTop: 12 }}>أوقات محسوبة فلكياً — تُراجع مع مسجدك المحلي.</p>
    </section>);
}

function Home({ ctx }) {
  const [guestBanner, setGuestBanner] = useState(
    () => ctx.authState === "guest" && store.get("guestBannerDismissed", false) !== true);
  const daily = useMemo(() => {
    const now = new Date();
    return DAILY[Math.floor((now - new Date(now.getFullYear(), 0, 0)) / 86400000) % DAILY.length];
  }, []);
  const groups = [["عبادة يومية", ["quran","adhkar","learn","memorize"]],
    ["أدوات نافعة", ["studio","library","zakat","mosques"]],
    ["حسابك وإعداداتك", ["account","more"]]];
  return (<>
    <div className="mobile-brand"><span className="brand-mark">ن</span>
      <span><b>نور الصدقة</b><small>NUR AL-SADAQA · صدقة جارية</small></span></div>
    {guestBanner && ctx.authState === "guest" && (
      <section className="card flat rise" style={{ marginBottom: 18 }} role="note">
        <p className="lead">أنت تستعمل التطبيق كضيف — كل شيء يعمل، وتقدمك محفوظ على هذا الجهاز.
          إن أردت مزامنته على أجهزتك، أنشئ حساباً مجانياً اختيارياً.</p>
        <div style={{ display: "flex", gap: 10, flexWrap: "wrap", marginTop: 12 }}>
          <button className="btn small" onClick={() => ctx.go("account")}>حساب اختياري للمزامنة</button>
          <button className="btn ghost small" onClick={() => {
            store.set("guestBannerDismissed", true); setGuestBanner(false);
          }}>لاحقاً</button>
        </div>
      </section>)}
    <div className="cols"><div>
      <PrayerHero ctx={ctx} />
      <section className="card rise" style={{ ...rise(3), marginTop: 22, textAlign: "center" }}>
        <div className="kicker">آية / دعاء اليوم</div><div className="rule thin"></div>
        <p className="daily">{daily.text}</p><p className="meta">{daily.ref}</p>
        <div style={{ marginTop: 14, display: "flex", gap: 10, justifyContent: "center", flexWrap: "wrap" }}>
          <button className="btn ghost small" onClick={() => shareText(withSiteLink(daily.text + " ﴿" + daily.ref + "﴾ — نور الصدقة"), ctx.toast)}>
            <Icon name="share" /> مشاركة</button>
          <button className="btn ghost small" onClick={() => copyText(daily.text + " ﴿" + daily.ref + "﴾", ctx.toast)}>نسخ</button>
          <button className="btn ghost small" onClick={() => { ctx.setStudioSeed({ text: daily.text, ref: daily.ref }); ctx.go("studio"); }}>صمّم بطاقة في الاستوديو</button>
        </div>
      </section>
    </div>
    <aside>
      {groups.map(([title, keys]) => (
        <div key={title}>
          <div className="group-title">{title}</div>
          <div className="quick">
            {keys.map((k, idx) => { const [, t, i] = NAV.find(n => n[0] === k); return (
              <button key={k} className="rise" style={rise(idx)} onClick={() => ctx.go(k)}>
                <Icon name={i} /><span>{t}<small>{QUICK_SUB[k] || ""}</small></span>
              </button>); })}
          </div>
        </div>))}
      <section className="card flat rise" style={{ ...rise(6), marginTop: 18 }}><div className="kicker">صدقة جارية</div>
        <p className="serif" style={{ fontSize: 21, lineHeight: 1.9, marginTop: 8 }}>
          تطبيق مجاني بلا إعلانات، يبقى نفعه بإذن الله. شاركه مع من تحب.</p>
        <button className="btn small" style={{ marginTop: 10 }} onClick={() => shareText(SHARE_APP, ctx.toast)}>
          <Icon name="share" /> شارك التطبيق</button>
      </section>
    </aside></div>
  </>);
}

const PAGES = { home: Home, quran: Quran, adhkar: Adhkar, learn: Learn, studio: Studio,
  library: Library, memorize: Memorize, zakat: Zakat, mosques: Mosques, account: Account, more: More };

export default function App() {
  const hashParts = (location.hash || "").replace("#", "").split("/");
  const [page, setPage] = useState(PAGES[hashParts[0]] ? hashParts[0] : "home");
  const [deepLink] = useState(hashParts[1] || "");
  const [city] = useState(() => safeInt(store.get("city", 0), 0, 0, 10000));
  const [place, setPlaceState] = useState(() =>
    safePlace(store.get("place", null), defaultPlace(city)));
  const [theme, setThemeState] = useState(() => safeTheme(store.get("theme", "dark")));
  const [font, setFontState] = useState(() => safeFont(store.get("font", 16)));
  const [name, setNameState] = useState(() => safeStr(store.get("name", "")));
  const [adhkarDone, setAdhkarDoneState] = useState(() => safeInt(store.get("adhkarDone", 0)));
  const [memIdx, setMemIdxState] = useState(() => safeInt(store.get("memIdx", 0)));
  const [learnIdx, setLearnIdxState] = useState(() => safeInt(store.get("learnIdx", 0)));
  const [counts, setCountsState] = useState(() => safeCounts(store.get("counts", {})));
  const [bookmarks, setBookmarksState] = useState(() =>
    safeBookmarks(store.get("bookmarks", [])).filter(([s, a]) => a < AYAH_COUNTS[s]));
  const [lastRead, setLastReadState] = useState(() => {
    const v = safeLastRead(store.get("lastRead", null));
    return v && v[1] < AYAH_COUNTS[v[0]] ? v : null;
  });
  const [savedLearn, setSavedLearnState] = useState(() => safeIndexList(store.get("savedLearn", [])));
  const [notif, setNotifState] = useState(() => store.get("notif", false) === true);
  const [studioSeed, setStudioSeed] = useState(null);
  const [toastMsg, setToastMsg] = useState("");
  // account (v17.6 guest mode): guest (default, full app) | in |
  // offline (cached account, server unreachable). No gate, ever.
  const [authState, setAuthState] = useState("guest");
  const [user, setUser] = useState(() => safeAccount(store.get("accountCache", null)));
  const [syncStatus, setSyncStatus] = useState(""); // "" | syncing | synced | pending
  const revisionRef = useRef(safeInt(store.get("syncRevision", 0)));
  const lastSyncedRef = useRef("");
  const toastT = useRef(null);
  const toast = useCallback(m => {
    setToastMsg(m); clearTimeout(toastT.current);
    toastT.current = setTimeout(() => setToastMsg(""), 2600);
  }, []);
  const go = useCallback(p => {
    setPage(p); window.scrollTo({ top: 0 });
    try { history.replaceState(null, "", "#" + p); } catch (e) {}
  }, []);
  const setPlace = useCallback((p, silent) => {
    const safe = safePlace(p, defaultPlace(city));
    setPlaceState(safe); store.set("place", safe);
    if (!silent) toast("المكان: " + placeLabel(safe));
  }, [toast, city]);
  const persist = (setter, key) => v => { setter(v); store.set(key, v); };

  const progressDoc = useCallback(() => ({
    name, place, adhkarDone, memIdx, learnIdx, counts, bookmarks, lastRead,
    savedLearn, theme, font, notif, updatedAt: new Date().toISOString(),
  }), [name, place, adhkarDone, memIdx, learnIdx, counts, bookmarks, lastRead,
    savedLearn, theme, font, notif]);

  const applyProgress = useCallback(doc => {
    const d = mergeProgress(doc, null);
    setNameState(d.name); store.set("name", d.name);
    if (d.place) { const p = safePlace(d.place, defaultPlace(city)); setPlaceState(p); store.set("place", p); }
    setAdhkarDoneState(d.adhkarDone); store.set("adhkarDone", d.adhkarDone);
    setMemIdxState(d.memIdx); store.set("memIdx", d.memIdx);
    setLearnIdxState(d.learnIdx); store.set("learnIdx", d.learnIdx);
    setCountsState(d.counts); store.set("counts", d.counts);
    const bm = d.bookmarks.filter(([s, a]) => a < AYAH_COUNTS[s]);
    setBookmarksState(bm); store.set("bookmarks", bm);
    const lr = d.lastRead && d.lastRead[1] < AYAH_COUNTS[d.lastRead[0]] ? d.lastRead : null;
    setLastReadState(lr); store.set("lastRead", lr);
    setSavedLearnState(d.savedLearn); store.set("savedLearn", d.savedLearn);
    setThemeState(d.theme); store.set("theme", d.theme);
    setFontState(d.font); store.set("font", d.font);
    setNotifState(d.notif); store.set("notif", d.notif);
    return { ...d, bookmarks: bm, lastRead: lr };
  }, [city]);

  const pullMergePush = useCallback(async localDoc => {
    setSyncStatus("syncing");
    try {
      const { status, data } = await progressGet();
      if (status >= 400) throw new Error("progress");
      revisionRef.current = safeInt(data.revision, 0);
      store.set("syncRevision", revisionRef.current);
      const merged = applyProgress(mergeProgress(localDoc, data.progress));
      const saved = await progressSave(merged, revisionRef.current);
      if (saved.status === 409) { // changed on another device: merge again, once
        const again = applyProgress(mergeProgress(merged, saved.data.progress));
        const retry = await progressSave(again, safeInt(saved.data.revision, 0));
        if (retry.status >= 400) throw new Error("progress");
        revisionRef.current = safeInt(retry.data.revision, revisionRef.current);
        lastSyncedRef.current = JSON.stringify({ ...again, updatedAt: "" });
      } else if (saved.status >= 400) throw new Error("progress");
      else {
        revisionRef.current = safeInt(saved.data.revision, revisionRef.current);
        lastSyncedRef.current = JSON.stringify({ ...merged, updatedAt: "" });
      }
      store.set("syncRevision", revisionRef.current);
      setSyncStatus("synced");
    } catch (e) { setSyncStatus("pending"); }
  }, [applyProgress]);

  const onAuthed = useCallback((u, welcome) => {
    const safe = safeAccount(u);
    setUser(safe); store.set("accountCache", safe);
    setAuthState("in");
    if (welcome) toast(welcome);
    pullMergePush(progressDoc());
  }, [progressDoc, pullMergePush, toast]);

  useEffect(() => { // session check once at launch (guest until proven signed in)
    let alive = true;
    authMe().then(({ data }) => {
      if (!alive) return;
      if (data.user) onAuthed(data.user, "");
      else { setUser(null); store.set("accountCache", null); setAuthState("guest"); }
    }).catch(() => {
      if (!alive) return;
      // Server unreachable: a previously signed-in account opens offline
      // (progress stays on-device, syncs later); everyone else simply
      // continues as guest — the full app works without an account.
      if (safeAccount(store.get("accountCache", null))) {
        setAuthState("offline"); setSyncStatus("pending");
      } else setAuthState("guest");
    });
    return () => { alive = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  /* Update check (v17.6): once/day, silent offline, dismissible
     modal + one local notification per version via the native
     bridge when present. Never blocks prayer/Quran. */
  const [updateInfo, setUpdateInfo] = useState(null);
  const showUpdate = useCallback(info => {
    if (!info || info.upToDate) return;
    setUpdateInfo(info);
    if (NATIVE && NATIVE.notify
        && store.get(UPDATE_NOTIFIED_KEY, "") !== info.version) {
      store.set(UPDATE_NOTIFIED_KEY, info.version);
      try { NATIVE.notify("نور الصدقة — إصدار جديد",
        "يتوفر الإصدار " + info.version + ". افتح التطبيق لمعرفة الجديد."); } catch (e) {}
    }
  }, []);
  useEffect(() => {
    checkForUpdate().then(info => {
      if (info && !info.upToDate
          && store.get(UPDATE_DISMISSED_KEY, "") !== info.version) showUpdate(info);
    }).catch(() => {});
  }, [showUpdate]);
  const checkUpdatesManual = useCallback(async () => {
    const info = await checkForUpdate({ manual: true });
    if (!info) { toast("تعذّر التحقق من التحديثات — تحقق من الإنترنت."); return; }
    if (info.upToDate) { toast("أنت على أحدث إصدار ✓ (" + APP_VERSION + ")"); return; }
    showUpdate(info);
  }, [showUpdate, toast]);

  const signOut = useCallback(async () => {
    try { await authPost("logout"); } catch (e) { /* local sign-out still applies */ }
    clearApiToken();
    setUser(null); store.set("accountCache", null);
    setAuthState("guest"); setSyncStatus("");
    toast("سجّلت خروجك — التطبيق يعمل كاملاً كضيف، وتقدمك محفوظ على هذا الجهاز ومع حسابك.");
  }, [toast]);

  // Debounced sync of every progress change while signed in.
  useEffect(() => {
    if (authState !== "in") return;
    const doc = progressDoc();
    const key = JSON.stringify({ ...doc, updatedAt: "" });
    if (key === lastSyncedRef.current) return;
    const t = setTimeout(async () => {
      setSyncStatus("syncing");
      try {
        const saved = await progressSave(doc, revisionRef.current);
        if (saved.status === 409) { pullMergePush(doc); return; }
        if (saved.status >= 400) throw new Error("progress");
        revisionRef.current = safeInt(saved.data.revision, revisionRef.current);
        store.set("syncRevision", revisionRef.current);
        lastSyncedRef.current = key;
        setSyncStatus("synced");
      } catch (e) { setSyncStatus("pending"); }
    }, 2000);
    return () => clearTimeout(t);
  }, [authState, progressDoc, pullMergePush]);

  const ctx = { go, toast, place, setPlace, city, counts, deepLink,
    setCounts: persist(setCountsState, "counts"),
    bookmarks, setBookmarks: persist(setBookmarksState, "bookmarks"),
    lastRead, setLastRead: persist(setLastReadState, "lastRead"),
    savedLearn, setSavedLearn: persist(setSavedLearnState, "savedLearn"),
    notif, setNotif: persist(setNotifState, "notif"),
    studioSeed, setStudioSeed, user, authState, syncStatus, signOut, onAuthed, checkUpdatesManual,
    syncNow: () => pullMergePush(progressDoc()),
    theme, setTheme: persist(setThemeState, "theme"),
    font, setFont: persist(setFontState, "font"),
    name, setName: persist(setNameState, "name"),
    adhkarDone, setAdhkarDone: persist(setAdhkarDoneState, "adhkarDone"),
    memIdx, setMemIdx: persist(setMemIdxState, "memIdx"),
    learnIdx, setLearnIdx: persist(setLearnIdxState, "learnIdx") };

  useEffect(() => { if (notif) schedulePrayerNotifications(place); }, [notif, place]);
  useEffect(() => {
    const mq = matchMedia("(prefers-color-scheme: dark)");
    const apply = () => {
      const dark = theme === "dark" || (theme === "auto" && mq.matches);
      document.documentElement.dataset.theme = dark ? "dark" : "light";
      document.documentElement.style.setProperty("--fs", font + "px");
    };
    apply(); mq.addEventListener && mq.addEventListener("change", apply);
    return () => mq.removeEventListener && mq.removeEventListener("change", apply);
  }, [theme, font]);

  const Page = PAGES[page] || Home;
  const bottomOn = k => page === k || (k === "more" && !BOTTOM.some(([b]) => b === page));
  return (<>
    <header className="topbar"><div className="topbar-in">
      <a className="brand" href="#home" onClick={e => { e.preventDefault(); go("home"); }}>
        <span className="brand-mark">ن</span>
        <span><b>نور الصدقة</b><small>NUR AL-SADAQA · صدقة جارية</small></span>
      </a>
      <nav className="topnav" aria-label="التنقل الرئيسي">
        {NAV.map(([k, t]) => <button key={k} className={page === k ? "on" : ""} onClick={() => go(k)}>{t}</button>)}
      </nav>
    </div></header>
    <main className="wrap">
      {authState === "offline" && <p className="gate-note" role="status" style={{ marginBottom: 14 }}>
        أنت دون اتصال بالخادم — تقدمك يُحفظ على هذا الجهاز ويُزامَن مع حسابك عند عودة الاتصال.</p>}
      <section className="page" key={page}><Page ctx={ctx} go={go} /></section>
    </main>
    <footer>نور الصدقة — مجاناً، بلا إعلانات. نص القرآن: Tanzil (CC BY 3.0). المحتوى الآخر قيد مراجعة العلماء.<br />
      إعداد وتطوير: بلهاشمي محمد عبد النور · الإصدار {APP_VERSION}<br />
      <p><a href="https://www.instagram.com/nur.alsadaqa/" target="_blank" rel="noopener noreferrer">إنستغرام @nur.alsadaqa</a> · <a href="https://x.com/nuralsadaqa" target="_blank" rel="noopener noreferrer">إكس @nuralsadaqa</a> · <a href="https://t.me/nuralsadaqa" target="_blank" rel="noopener noreferrer">تيليغرام @nuralsadaqa</a></p></footer>
    <nav className="bottomnav" aria-label="التنقل">
      {BOTTOM.map(([k, t, i]) => (
        <button key={k} className={bottomOn(k) ? "on" : ""} onClick={() => go(k)}>
          <Icon name={i} /><span>{t}</span>
        </button>))}
    </nav>
    {updateInfo && (
      <div className="update-overlay" role="dialog" aria-modal="false"
        aria-label="يتوفر إصدار جديد">
        <section className="card update-card rise">
          <div className="kicker">إصدار جديد</div>
          <h2>نور الصدقة <span dir="ltr">{updateInfo.version}</span></h2>
          {(() => {
            const lang = (navigator.language || "ar").slice(0, 2);
            const text = updateInfo.changelog[lang] || updateInfo.changelog.ar
              || updateInfo.changelog.en || updateInfo.changelog.fr;
            return text ? <p className="lead" style={{ whiteSpace: "pre-line" }}>{text}</p> : null;
          })()}
          <p className="hint">إصدارك الحالي <span dir="ltr">{APP_VERSION}</span> — التحديث اختياري،
            وصلاتك وقرآنك يعملان دائماً دون تحديث.</p>
          <div style={{ display: "flex", gap: 10, flexWrap: "wrap", marginTop: 14 }}>
            <button className="btn small" onClick={() => openExternal(updateInfo.updateUrl)}>
              تحميل التحديث</button>
            <button className="btn ghost small" onClick={() => {
              store.set(UPDATE_DISMISSED_KEY, updateInfo.version); setUpdateInfo(null);
            }}>لاحقاً</button>
          </div>
        </section>
      </div>)}
    <div className={"toast" + (toastMsg ? " show" : "")} role="status">{toastMsg}</div>
  </>);
}
