// AntiFake in the admin panel (pages/antifake.php): the countdown of the full view (the page masks the data again when it
// ends). No inline scripts: the pages only carry data-af-* attributes. tests/website/antifake_ui.cjs checks the functions.
'use strict';

// seconds as m:ss (h:mm:ss from an hour); a negative or broken number is 0:00
function afClock(seconds) {
  let s = Math.floor(Number(seconds));
  if (!Number.isFinite(s) || s < 0) s = 0;
  const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
  const pad = n => (n < 10 ? '0' : '') + n;
  return h > 0 ? h + ':' + pad(m) + ':' + pad(r) : m + ':' + pad(r);
}

// the text of the countdown: the translated template ("%s left", "zostało %s") with the clock in place of %s
function afLeftText(template, seconds) {
  const clock = afClock(seconds);
  return String(template || '%s').indexOf('%s') >= 0 ? String(template || '%s').replace('%s', clock) : clock;
}

(function () {
  if (typeof document === 'undefined') return;
  // the countdown of the full view; at its end the page loads again, masked
  const bar = document.querySelector('.af-reveal-bar[data-af-secs]');
  if (bar) {
    const out = bar.querySelector('.af-countdown');
    const template = bar.getAttribute('data-af-left') || '%s';
    const end = Date.now() + 1000 * Math.max(0, parseInt(bar.getAttribute('data-af-secs'), 10) || 0);
    const tick = () => {
      const left = Math.round((end - Date.now()) / 1000);
      if (out) out.textContent = '(' + afLeftText(template, left) + ')';
      if (left <= 0) {
        clearInterval(timer);
        location.reload();
      }
    };
    const timer = setInterval(tick, 1000);
    tick();
  }
})();
