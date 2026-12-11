// node tests/website/live_card_focus.cjs: 7.7.0 (audit WWW-26). A live card (the server's players and chat, a player's
// presence: assets/app.js) whose new sample is kept out because the visitor types in it (the chat) gives the card it
// shows no more time: the card still expires with its own sample - what is typed stays, the card says its data is not
// current - and it is drawn again once the focus leaves. The block of app.js runs on a small fake page with a clock of
// its own.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

// the block of app.js that drives the live cards, taken whole (its braces counted)
const app = readFileSync(join(__dirname, '../../website/assets/app.js'), 'utf8');
const head = "document.querySelectorAll('[data-live-url]').forEach(function (liveCard) {";
const start = app.indexOf(head);
assert.ok(start > 0, 'the block of the live cards is in app.js');
let depth = 0, end = start;
for (let i = start; i < app.length; i++) {
  if (app[i] === '{') depth++;
  else if (app[i] === '}' && --depth === 0) { end = app.indexOf(';', i) + 1; break; }
}
const block = app.slice(start, end);

function run() {
  let now = 0, seq = 0;
  const timers = new Map();
  const listeners = {};
  const clock = {
    setTimeout(fn, ms) { const id = ++seq; timers.set(id, { at: now + (ms || 0), fn }); return id; },
    clearTimeout(id) { timers.delete(id); },
    setInterval(fn, ms) { const id = ++seq; const t = { at: now + ms, fn, every: ms }; timers.set(id, t); return id; },
    // runs what is due up to $to, in order
    async advance(to) {
      for (;;) {
        let next = null;
        for (const [id, t] of timers) if (t.at <= to && (!next || t.at < next[1].at)) next = [id, t];
        if (!next) break;
        const [id, t] = next;
        now = t.at;
        if (t.every) t.at += t.every; else timers.delete(id);
        t.fn();
        for (let k = 0; k < 5; k++) await Promise.resolve();
      }
      now = to;
    }
  };
  // a card: its sample, its time left, its content (with the chat's text field in it), its stale note
  function card(sample, remaining, content) {
    const c = { dataset: { liveUrl: '/api', sample, remaining: String(remaining) }, attached: true };
    c.input = { tag: 'input' };
    c.current = { content, isEqualNode(o) { return !!o && o.content === this.content; }, remove() { c.current = null; } };
    c.stale = { hidden: remaining > 0 };
    c.time = { dateTime: '', textContent: '' };
    c.querySelector = (s) => s === '[data-live-current]' ? c.current : s === '[data-live-stale]' ? c.stale : s === 'time' ? c.time : null;
    c.contains = (x) => x === c || (c.current !== null && (x === c.current || x === c.input));
    c.replaceWith = (n) => { c.attached = false; page.shown = n; };
    return c;
  }
  const page = { shown: null, answer: null };
  const document = {
    hidden: false,
    activeElement: null,
    querySelectorAll: (s) => s === '[data-live-url]' ? [page.shown] : [],
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); }
  };
  class DOMParser { parseFromString(html) { return { querySelector: () => page.answer } } }
  const context = {
    document, DOMParser, Date: { now: () => now }, Math, Number, setTimeout: clock.setTimeout, clearTimeout: clock.clearTimeout,
    setInterval: clock.setInterval, AbortController: class { abort() {} get signal() { return null; } },
    fetch: async () => ({ ok: true, json: async () => ({ html: 'x' }) }),
    // 7.8.0: a card drawn again sets up the form of its chat (a function of app.js outside the block)
    webchatSetup: () => {}
  };
  return { clock, card, page, document, listeners, context };
}

test('a sample kept out by the focus does not make the card shown live longer', async () => {
  const t = run();
  const first = t.card('s1', 30, 'players: A');
  t.page.shown = first;
  vm.runInNewContext(block, t.context);
  // the visitor types in the chat of the card; a new sample (other players) comes at 7 s and at 14 s
  t.document.activeElement = first.input;
  t.page.answer = t.card('s2', 30, 'players: A, B');
  await t.clock.advance(14000);
  assert.equal(t.page.shown, first, 'the card typed in stays');
  assert.equal(first.current.content, 'players: A', 'with its content');
  // 31 s: the sample shown is over. The text field stays, and the card says its data is not current
  await t.clock.advance(31000);
  assert.equal(first.stale.hidden, false, 'the card says its data is not current');
  assert.ok(first.current !== null && first.contains(t.document.activeElement), 'what is typed is not taken away');
  // the focus leaves the card: the newest sample comes at once
  t.document.activeElement = null;
  t.page.answer = t.card('s3', 30, 'players: B');
  for (const fn of t.listeners.focusout || []) fn({ target: first.input, relatedTarget: null });
  await t.clock.advance(31001);
  assert.equal(t.page.shown.dataset.sample, 's3', 'the focus gone: the new sample is shown');
  assert.equal(t.page.shown.stale.hidden, true);
});

test('without the focus a new sample replaces the card and its time', async () => {
  const t = run();
  const first = t.card('s1', 10, 'players: A');
  t.page.shown = first;
  vm.runInNewContext(block, t.context);
  t.page.answer = t.card('s2', 30, 'players: C');
  await t.clock.advance(7000);
  assert.equal(t.page.shown.dataset.sample, 's2');
  await t.clock.advance(20000);
  assert.equal(t.page.shown.stale.hidden, true, 'the new sample has its own time');
});
