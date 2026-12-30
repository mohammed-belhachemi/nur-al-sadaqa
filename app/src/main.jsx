import React from "react";
import { createRoot } from "react-dom/client";
import App from "./App.jsx";
import "./styles.css";

/* Never a blank screen: any render crash lands on an Arabic recovery
   screen. Local progress is untouched; reload usually fixes it. */
class ErrorBoundary extends React.Component {
  constructor(props) { super(props); this.state = { crashed: false }; }
  static getDerivedStateFromError() { return { crashed: true }; }
  componentDidCatch(err) { try { console.error("Nur al-Sadaqa error:", err); } catch (e) {} }
  render() {
    if (!this.state.crashed) return this.props.children;
    return (
      <main className="wrap">
        <section className="card gate-card" style={{ textAlign: "center" }} role="alert">
          <span className="brand-mark" style={{ margin: "0 auto 14px" }}>ن</span>
          <h1 style={{ fontSize: 30 }}>حدث خطأ غير متوقع</h1>
          <p className="lead" style={{ margin: "12px auto" }}>
            عذراً — توقّف التطبيق عن العمل لحظة. تقدمك وعلاماتك محفوظة على
            هذا الجهاز ولم تضع. أعد فتح التطبيق، وإن تكرر الخطأ أخبرنا عبر تيليغرام.</p>
          <div style={{ display: "flex", gap: 10, flexWrap: "wrap", justifyContent: "center", marginTop: 16 }}>
            <button className="btn" onClick={() => location.reload()}>إعادة فتح التطبيق</button>
            <a className="btn ghost" href="https://t.me/nuralsadaqa"
              target="_blank" rel="noopener noreferrer">الدعم عبر تيليغرام</a>
          </div>
        </section>
      </main>);
  }
}

createRoot(document.getElementById("root")).render(
  <ErrorBoundary><App /></ErrorBoundary>);
