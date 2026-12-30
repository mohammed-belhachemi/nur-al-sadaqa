// Nur al-Sadaqa admin — realtime stats auto-refresh (v8).
// Polls stats.php?format=json (admin session required) every 15 s and
// updates the [data-live] cards in place. Pauses while the tab is hidden;
// keeps the last good values on any error. No tracking, same-origin only.
(function () {
  'use strict';
  var cards = document.querySelectorAll('[data-live]');
  var updated = document.getElementById('live-updated');
  if (!cards.length) return;
  var fmt = new Intl.NumberFormat('ar-EG');

  function refresh() {
    if (document.hidden) return;
    fetch('stats.php?format=json', {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    }).then(function (data) {
      var stats = (data && data.stats) || {};
      cards.forEach(function (el) {
        var key = el.getAttribute('data-live');
        if (typeof stats[key] === 'number') {
          var next = fmt.format(stats[key]);
          if (el.textContent !== next) el.textContent = next;
        }
      });
      if (updated) {
        updated.textContent = new Date().toLocaleTimeString('ar-EG');
      }
    }).catch(function () {
      // Keep last good values; try again on the next tick.
      if (updated) updated.textContent = 'تعذّر التحديث — إعادة المحاولة…';
    });
  }

  setInterval(refresh, 15000);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) refresh();
  });
})();
