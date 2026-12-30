// Nur al-Sadaqa admin — v15 shell behaviour (presentation only).
// External file because the admin CSP is script-src 'self'.
// 1) Sidebar: collapsible icon rail on desktop (remembered), drawer +
//    scrim on mobile. 2) data-confirm guard for destructive forms.
// 3) Animated count-up on stat numbers. No tracking, same-origin only.
(function () {
  'use strict';

  var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---- 1) Sidebar toggle ---- */
  var toggle = document.getElementById('nav-toggle');
  var scrim = document.getElementById('scrim');
  var mobile = window.matchMedia('(max-width: 960px)');
  var KEY = 'nur-admin-nav-collapsed';

  function syncAria() {
    if (!toggle) return;
    var expanded = mobile.matches
      ? document.body.classList.contains('nav-open')
      : !document.body.classList.contains('nav-collapsed');
    toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
  }

  try {
    if (!mobile.matches && window.localStorage.getItem(KEY) === '1') {
      document.body.classList.add('nav-collapsed');
    }
  } catch (e) { /* private mode etc. — default expanded */ }
  syncAria();

  if (toggle) {
    toggle.addEventListener('click', function () {
      if (mobile.matches) {
        document.body.classList.toggle('nav-open');
      } else {
        var collapsed = document.body.classList.toggle('nav-collapsed');
        try {
          window.localStorage.setItem(KEY, collapsed ? '1' : '0');
        } catch (e) { /* ignore */ }
      }
      syncAria();
    });
  }
  function closeDrawer() {
    document.body.classList.remove('nav-open');
    syncAria();
  }
  if (scrim) scrim.addEventListener('click', closeDrawer);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeDrawer();
  });
  // Leaving mobile width must not leave a stuck drawer/scrim behind.
  var onBreakpoint = function () { closeDrawer(); };
  if (mobile.addEventListener) mobile.addEventListener('change', onBreakpoint);
  else if (mobile.addListener) mobile.addListener(onBreakpoint);

  /* ---- 2) Confirm guard for destructive actions (data-confirm="…") ---- */
  document.addEventListener('submit', function (e) {
    var f = e.target;
    var m = f.getAttribute && f.getAttribute('data-confirm');
    if (m && !window.confirm(m)) e.preventDefault();
  });

  /* ---- 3) Stat count-up ---- */
  // Accepts plain / grouped / decimal numbers in Western or Arabic-Indic
  // digits; anything else (—, %, text) is left exactly as rendered.
  function parseNumber(text) {
    var t = text.trim()
      .replace(/[٠-٩]/g, function (d) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)); })
      .replace(/٫/g, '.');
    if (!/^-?[\d,٬]+(\.\d+)?$/.test(t)) return null;
    var grouped = /[,٬]/.test(t);
    var decimals = t.indexOf('.') >= 0 ? t.split('.')[1].length : 0;
    var value = parseFloat(t.replace(/[,٬]/g, ''));
    return isNaN(value) ? null : { value: value, grouped: grouped, decimals: decimals };
  }

  function animate(el) {
    var parsed = parseNumber(el.textContent || '');
    if (!parsed || parsed.value === 0) return;
    var live = el.hasAttribute('data-live'); // stats-live.js formats ar-EG
    var fmt = function (n) {
      if (live) return new Intl.NumberFormat('ar-EG').format(Math.round(n));
      var s = n.toFixed(parsed.decimals);
      if (parsed.grouped) {
        var parts = s.split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        s = parts.join('.');
      }
      return s;
    };
    var duration = 950;
    var start = null;
    function frame(ts) {
      if (start === null) start = ts;
      var p = Math.min((ts - start) / duration, 1);
      var eased = 1 - Math.pow(1 - p, 3);
      el.textContent = fmt(parsed.value * eased);
      if (p < 1) window.requestAnimationFrame(frame);
      else el.textContent = fmt(parsed.value);
    }
    window.requestAnimationFrame(frame);
  }

  var stats = document.querySelectorAll('.stat strong, .row > .card > strong');
  if (!reduced && stats.length) {
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting) {
            animate(entry.target);
            io.unobserve(entry.target);
          }
        });
      }, { threshold: 0.35 });
      stats.forEach(function (el) { io.observe(el); });
    } else {
      stats.forEach(animate);
    }
  }
})();
