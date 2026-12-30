// node tests/website/live_card_focus.cjs: a live card (the card of a server, the presence of a player: assets/app.js) is changed
// in place, part by part. The words typed into the chat, the focus and the place in the chat stay; of the chat only the new
// lines come in, so a screen reader hears nothing else; a sample that ran out stays, marked as the last one known. The
// preview of the map stays open meanwhile. The chat beside the live map (assets/live-map.js) drops a line taken off the
// website. The code runs on a small page of its own (Node below) with its own clock.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = name => readFileSync(join(__dirname, '../../website/assets', name), 'utf8').replace(/\r\n/g, '\n');
const app = source('app.js');
// a piece of a script from its first words to the brace that closes it
function piece(head, script = app) {
  const start = script.indexOf(head);
  assert.ok(start >= 0, 'the script has: ' + head);
  let depth = 0;
  for (let i = script.indexOf('{', start); i < script.length; i++) {
    if (script[i] === '{') depth++;
    else if (script[i] === '}' && --depth === 0) return script.slice(start, i + 1);
  }
  throw new Error('no end of: ' + head);
}
const functions = ['liveUpdate(card, next)', 'liveSwap(old, next)', 'chatKeep(box, change)', 'liveChat(part, next)', 'liveClocks()'].map(f => piece('function ' + f)).join('\n');
const block = piece("document.querySelectorAll('[data-live-url]').forEach(function (liveCard) {") + ');';
const preview = 'let previewFrom = null;\n' + piece("document.addEventListener('click', function (event) {\n  const link = event.target.closest('a[data-map-preview]');") + ');';

// ---- a page small enough for a test: elements with children, a few kinds of selectors, a height of 20 for every line
let focused = null;
class Node {
  constructor(tag, attributes = {}, ...children) {
    this.tag = tag; this.children = []; this.parent = null; this.attributes = {}; this.dataset = {}; this.hidden = false; this.text = ''; this.value = ''; this.scrollTop = 0;
    for (const [name, value] of Object.entries(attributes)) this.setAttribute(name, value);
    for (const child of children) if (typeof child === 'string') this.text += child; else this.insertBefore(child, null);
    this.classList = { add: c => this.classList.toggle(c, true), toggle: (c, on) => { const all = new Set(this.className.split(' ').filter(Boolean)); if (on) all.add(c); else all.delete(c); this.setAttribute('class', [...all].join(' ')); }, contains: c => this.className.split(' ').includes(c) };
  }
  get className() { return this.attributes.class || ''; }
  set className(value) { this.setAttribute('class', value); }
  append(...list) { for (const c of list) if (typeof c === 'string') this.text += c; else this.insertBefore(c, null); }
  prepend(...list) { for (const c of list) if (typeof c !== 'string') this.insertBefore(c, this.children[0] || null); }
  // what a script tells the others (a folded chat counts its new lines by it)
  dispatchEvent(event) { (this.told ||= []).push(event); }
  addEventListener(type, listener) { (this.listeners ||= {})[type] = listener; }
  hasAttribute(name) { return name in this.attributes; }
  showModal() { this.open = true; focused = this; }
  close() { this.open = false; this.listeners.close(); }
  get href() { return this.attributes.href; }
  get isConnected() { let n = this; while (n.parent) n = n.parent; return n.tag === 'body'; }
  setAttribute(name, value) {
    this.attributes[name] = String(value);
    if (name === 'hidden') this.hidden = true;
    if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-(.)/g, (_, c) => c.toUpperCase())] = String(value);
  }
  removeAttribute(name) { delete this.attributes[name]; }
  get textContent() { return this.text + this.children.map(c => c.textContent).join(''); }
  set textContent(value) { this.children = []; this.text = String(value); }
  remove() { if (this.parent) this.parent.children.splice(this.parent.children.indexOf(this), 1); this.parent = null; }
  insertBefore(child, place) { child.remove(); child.parent = this; this.children.splice(place ? this.children.indexOf(place) : this.children.length, 0, child); }
  replaceChildren(...list) { for (const c of [...this.children]) c.remove(); for (const c of list) this.insertBefore(c, null); }
  cloneNode() { const copy = new Node(this.tag, this.attributes, ...this.children.map(c => c.cloneNode())); copy.text = this.text; return copy; }
  replaceWith(other) { const p = this.parent; p.insertBefore(typeof other === 'string' ? new Node('text', {}, other) : other, this); this.remove(); if (focused && this.contains(focused)) focused = null; }
  contains(other) { for (let n = other; n; n = n.parent) if (n === this) return true; return false; }
  fits(one) {
    const m = /^([a-z0-9]*)((?:\.[\w-]+)*)((?:\[[^\]]+\])*)$/.exec(one);
    if (!m) throw new Error('selector: ' + one);
    return (!m[1] || m[1] === this.tag) && m[2].split('.').filter(Boolean).every(c => this.classList.contains(c))
      && (m[3].match(/\[[^\]]+\]/g) || []).every(a => { const [name, value] = a.slice(1, -1).split('='); return name in this.attributes && (value === undefined || this.attributes[name] === value); });
  }
  matches(selector) {
    return selector.split(',').some(s => {
      const steps = s.trim().split(/\s+/);
      if (!this.fits(steps.pop())) return false;
      let n = this.parent;
      for (; steps.length && n; n = n.parent) if (n.fits(steps[steps.length - 1])) steps.pop();
      return !steps.length;
    });
  }
  querySelectorAll(selector) { return this.children.flatMap(c => [...(c.matches(selector) ? [c] : []), ...c.querySelectorAll(selector)]); }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
  closest(selector) { for (let n = this; n; n = n.parent) if (n.matches(selector)) return n; return null; }
  focus() { focused = this; }
  // the box of the chat is 100 high and begins at its end; a line's place follows from the lines under it
  getBoundingClientRect() {
    if (this.attributes.role === 'log') return { top: 0, bottom: 100 };
    const box = this.closest('[role=log]'), lines = this.parent.children, bottom = 100 - 20 * (lines.length - 1 - lines.indexOf(this)) - box.scrollTop;
    return { top: bottom - 20, bottom };
  }
}
const el = (tag, attributes, ...children) => new Node(tag, attributes, ...children);
const part = (name, key, ...children) => el('div', { 'data-live-part': name, 'data-key': key }, ...children);
const line = (key, who, what) => el('li', { 'data-key': key }, el('span', { class: 'who' }, who), el('span', { class: 'what' }, what));

// a card: its time, the number of its sample, its players, its chat (null: the server sends none) and its map, if any
function card(remaining, { status = 's1', players = ['ann'], chat = [], map = null } = {}) {
  const people = part('players', players.join(), ...players.map(p => el('a', { href: '/' + p }, p)));
  const parts = [part('status', status, status), people];
  if (map) parts.push(part('map', map, el('a', { href: '/preview/' + map, 'data-map-preview': map, 'data-close': 'Close' }), el('a', { href: '/map/' + map }, map)));
  if (chat) parts.push(el('div', { role: 'log' }, part('chat', JSON.stringify(chat), el('ol', {}, ...chat.map(c => line(...c))))),
    part('form', 'f', el('form', { 'data-webchat': '' }, el('input', { name: 'text' }))));
  return el('section', { class: 'server-live', 'data-live-url': '/api', 'data-remaining': remaining }, el('b', { 'data-live-fresh': '' }), el('b', { 'data-live-stale': '', hidden: '' }), ...parts);
}

function run(first) {
  let now = 0, seq = 0;
  focused = null;
  const timers = new Map(), body = el('body', {}, first), page = { answer: null, quiet: 0 };
  const document = {
    hidden: false, body, createElement: tag => el(tag),
    addEventListener(type, listener) { if (type === 'click') page.click = target => listener({ target, button: 0, preventDefault() {} }); },
    querySelectorAll: s => body.querySelectorAll(s), querySelector: s => body.querySelector(s),
    get activeElement() { return focused; }
  };
  const context = {
    document, window: {}, HTMLDialogElement: Node, Array, Map, Set, Math, Number, String, Date: { now: () => now },
    DOMParser: class { parseFromString() { return { querySelector: () => page.answer }; } },
    setTimeout(fn, ms) { timers.set(++seq, { at: now + (ms || 0), fn }); return seq; }, clearTimeout(id) { timers.delete(id); },
    setInterval(fn, ms) { timers.set(++seq, { at: now + ms, fn, every: ms }); return seq; },
    AbortController: class { abort() {} get signal() { return null; } },
    fetch: async () => { if (!page.answer) throw new Error('no network'); return { ok: true, json: async () => ({ html: 'x' }) }; },
    webchatSetup() {}, setupRatings() {}, outsideClose() {}, CustomEvent
  };
  vm.runInNewContext(preview + '\n' + functions + '\n' + block, context);
  page.shown = () => body.children[0];
  // what is due up to $to, in order
  page.advance = async to => {
    for (;;) {
      let next = null;
      for (const [id, t] of timers) if (t.at <= to && (!next || t.at < next[1].at)) next = [id, t];
      if (!next) break;
      const [id, t] = next;
      now = t.at;
      if (t.every) t.at += t.every; else timers.delete(id);
      t.fn();
      for (let k = 0; k < 6; k++) await Promise.resolve();
    }
    now = to;
  };
  return page;
}
class CustomEvent { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } }
const three = [['g1', 'ann', 'one'], ['g2', 'bob', 'two'], ['g3', 'ann', 'three']];
const texts = shown => shown.querySelectorAll('li').map(li => li.querySelector('.what').textContent);

test('only the parts that changed are changed: what is typed and the focus stay', async () => {
  const first = card(30, { chat: three });
  const page = run(first), field = first.querySelector('input'), people = first.querySelectorAll('[data-live-part]')[1];
  field.value = 'half a word';
  field.focus();
  page.answer = card(30, { status: 's2', chat: three });
  await page.advance(7000);
  assert.equal(page.shown(), first, 'the card itself stays');
  assert.equal(first.querySelectorAll('[data-live-part]')[0].textContent, 's2', 'the part of another key is the new one');
  assert.equal(first.querySelectorAll('[data-live-part]')[1], people, 'a part of the same key is not touched');
  assert.equal(focused, field);
  assert.equal(field.value, 'half a word');
});

test('a link that had the focus keeps it in the new part', async () => {
  const first = card(30, { players: ['ann', 'bob', 'cid'] }), page = run(first);
  first.querySelectorAll('a')[1].focus();
  page.answer = card(30, { players: ['bob', 'ann', 'cid', 'dan'] });
  await page.advance(7000);
  assert.equal(focused, first.querySelectorAll('a')[0], 'the link of the same player, wherever it stands now');
  // that player left: the link in the same place
  page.answer = card(30, { players: ['dan', 'ann'] });
  await page.advance(14000);
  assert.equal(focused.href, '/dan');
});

test('the preview of the map stays open while the card changes and gives the focus back to the picture there is then', async () => {
  const first = card(30, { map: 'one', chat: null }), page = run(first), picture = () => page.shown().querySelector('a[data-map-preview]');
  page.click(picture());
  const dialog = page.shown().parent.querySelector('dialog'), old = picture();
  assert.equal(dialog.open, true);
  page.answer = card(30, { map: 'two', chat: null });
  await page.advance(7000);
  assert.notEqual(picture(), old, 'the next map came');
  assert.deepEqual([dialog.open, dialog.parent, dialog.querySelector('iframe').src], [true, page.shown().parent, '/preview/one'], 'its preview is the one that was opened');
  dialog.close();
  assert.equal(focused, picture(), 'the picture in the same place');
  // the picture of the card that came whole opens its own
  page.answer = card(30, { map: 'two' });
  await page.advance(14000);
  assert.notEqual(page.shown(), first);
  page.click(picture());
  assert.equal(page.shown().parent.querySelector('dialog').querySelector('iframe').src, '/preview/two');
  page.shown().parent.querySelector('dialog').close();
  assert.equal(focused, picture());
});

test('the chat takes in the new lines alone', async () => {
  const first = card(30, { chat: three }), page = run(first), kept = first.querySelectorAll('li').slice(1), box = first.querySelector('[role=log]');
  page.answer = card(30, { chat: [three[1], ['w7', 'eve', 'from the website'], three[2], ['g4', 'bob', 'four']] });
  await page.advance(7000);
  assert.deepEqual(texts(first), ['two', 'from the website', 'three', 'four'], 'the oldest gone, the new ones in their order');
  assert.deepEqual([first.querySelectorAll('li')[0], first.querySelectorAll('li')[2]], kept, 'the lines that stay are the same elements');
  assert.ok(!('aria-live' in box.attributes), 'the new lines are read out');
  assert.equal(box.scrollTop, 0, 'at its end the chat follows');
  assert.deepEqual(box.told.map(e => [e.type, e.detail]), [['zs-chat-new', 2], ['zs-chat-drawn', undefined]], 'a folded chat counts two new lines');
});

test('an answer only this visitor sees stays where it is while the lines of the chat change', async () => {
  const first = card(30, { chat: three }), page = run(first), list = first.querySelector('ol');
  const answer = el('li', { class: 'cmd-own', 'data-own': 'a1' }, el('span', { class: 'what' }, 'mine'));
  list.insertBefore(answer, list.children[2]);
  page.answer = card(30, { chat: [three[1], three[2], ['g4', 'bob', 'four']] });
  await page.advance(7000);
  assert.deepEqual(texts(first), ['two', 'mine', 'three', 'four'], 'its place among the lines is the same');
  assert.equal(list.children[1], answer, 'the same element');
});

test('a time shown as its seconds does not make a line a new one', async () => {
  const timed = shown => [['g1', 'ann', el('i', { class: 'sec-tip', 'data-time': '1:05' }, shown)], ['g2', 'bob', 'two']];
  const first = card(30, { chat: [['g1', 'ann', '']] }), page = run(first);
  const now = first.querySelector('ol');
  now.replaceChildren(...timed('65 s').map(c => line(...c)));
  const kept = [...now.children];
  page.answer = card(30, { chat: [['g1', 'ann', '1:05'], ['g2', 'bob', 'two']] });
  await page.advance(7000);
  assert.deepEqual([...first.querySelectorAll('li')], kept, 'the same elements');
});

test('somebody who reads further up keeps the place', async () => {
  const many = Array.from({ length: 12 }, (_, i) => ['g' + i, 'ann', 'line ' + i]);
  const first = card(30, { chat: many }), page = run(first), box = first.querySelector('[role=log]');
  box.scrollTop = -60;
  const read = first.querySelectorAll('li').find(li => li.getBoundingClientRect().bottom > 0), place = read.getBoundingClientRect().top;
  page.answer = card(30, { chat: [...many.slice(2), ['g12', 'bob', 'new'], ['g13', 'bob', 'newer']] });
  await page.advance(7000);
  assert.equal(read.getBoundingClientRect().top, place, 'the line at the top of the box stays there');
  assert.equal(box.scrollTop, -100);
});

test('a game that counts its lines from the start again brings another chat, unread', async () => {
  const first = card(30, { chat: three }), page = run(first), box = first.querySelector('[role=log]');
  page.answer = card(30, { chat: [['g1', 'eve', 'after the restart']] });
  await page.advance(7000);
  assert.deepEqual(texts(first), ['after the restart']);
  assert.equal(box.attributes['aria-live'], 'off');
  await page.advance(8000);
  assert.ok(!('aria-live' in box.attributes), 'the next line is read out again');
});

test('a sample that ran out stays, marked as the last one known', async () => {
  const first = card(30, { chat: three }), page = run(first), [fresh, stale] = first.children;
  await page.advance(29999);
  assert.deepEqual([fresh.hidden, stale.hidden, first.classList.contains('is-stale')], [false, true, false]);
  await page.advance(30000);
  assert.deepEqual([fresh.hidden, stale.hidden, first.classList.contains('is-stale')], [true, false, true]);
  assert.equal(first.querySelectorAll('a').length, 1, 'the players of the last sample are still there');
  assert.equal(texts(first).length, 3);
  // the server is back
  page.answer = card(30, { status: 's2', chat: three });
  await page.advance(35000);
  assert.deepEqual([fresh.hidden, stale.hidden, first.classList.contains('is-stale')], [false, true, false]);
});

test('a card with other parts than before comes whole, with the words typed', async () => {
  const first = card(30, { chat: three }), page = run(first);
  first.querySelector('input').value = 'typed';
  first.querySelector('input').focus();
  page.answer = card(30, { chat: null });
  await page.advance(7000);
  assert.notEqual(page.shown(), first);
  assert.equal(page.shown().querySelector('input'), null, 'the server sends no chat any more');
  // the next answers change this card
  page.answer = card(30, { players: ['bob'], chat: null });
  const second = page.shown();
  await page.advance(14000);
  assert.equal(page.shown(), second);
  assert.equal(second.querySelector('a').href, '/bob');
});

test('beside the live map a line that was taken off the website goes, the others stay', () => {
  const live = source('live-map.js');
  const context = { document: { createElement: tag => el(tag), documentElement: { lang: 'en' } }, Array, Map, Set, Math, Number, Date, CustomEvent, setTimeout() {}, clearTimeout() {} };
  vm.runInNewContext(functions + '\n' + piece('function chatView(panel)', live) + '\nthis.chatView = chatView;', context);
  const said = n => ({ n, t: 1000 + n, name: 'ann', text: 'line ' + n });
  // $around: the form of the moderation around the list, if any
  const open = around => {
    const list = el('ol'), panel = el('section', { 'data-chat-empty': 'nobody' }, el('div', { class: 'motion-layout' }, el('aside', { 'data-live-chat': '' }, el('div', { role: 'log' }, around ? el('form', { class: 'chat-hide-form', 'data-remove': 'Take off' }, list) : list))));
    return [list, context.chatView(panel)];
  };
  const [list, show] = open(false);
  // the day of the lines stands over them
  const lines = () => list.children.filter(li => li.dataset.key);
  show([said(1), said(2), said(3)], 'map');
  const last = lines()[2];
  show([said(1), said(3), { id: 7, t: 1, name: 'eve', text: 'website', site: true, web: true }], 'map');
  assert.deepEqual(lines().map(li => li.dataset.key), ['g1', 'g3', 'w7']);
  assert.equal(lines()[1], last, 'the element of a line that stays is the same');
  assert.equal(list.querySelectorAll('button').length, 0, 'only the moderation has the buttons');
  show([], 'map');
  assert.deepEqual(list.children.map(li => li.textContent), ['nobody'], 'the last line gone, its day too');
  const [theirs, showThem] = open(true);
  showThem([said(4), { id: 7, t: 1, name: 'eve', text: 'website', site: true, web: true }], 'map');
  assert.deepEqual(theirs.querySelectorAll('button').map(b => [b.name, b.value, b.attributes['aria-label']]), [['line', 'g4.1004', 'Take off: ann'], ['line', 'w7', 'Take off: eve']]);
});

test('beside the live map every line has its time and every day stands over its first line', () => {
  const live = source('live-map.js');
  const context = { document: { createElement: tag => el(tag), documentElement: { lang: 'en-GB' } }, Array, Map, Set, Math, Number, Date, CustomEvent, setTimeout() {}, clearTimeout() {} };
  vm.runInNewContext(functions + '\n' + piece('function chatView(panel)', live) + '\nthis.chatView = chatView;', context);
  const list = el('ol'), panel = el('section', { 'data-chat-empty': 'nobody', 'data-chat-zone': 'Europe/Warsaw' },
    el('div', { class: 'motion-layout' }, el('aside', { 'data-live-chat': '' }, el('div', { role: 'log' }, list))));
  const show = context.chatView(panel), said = (n, at) => ({ n, t: Date.parse(at) / 1000, name: 'ann', text: 'line ' + n });
  // a line as its time and its text, a day as its words
  const read = () => list.children.map(li => li.dataset.key ? li.querySelector('time').textContent + ' ' + li.querySelector('.what').textContent : li.textContent);
  const night = [said(1, '2026-12-28T22:59:58Z'), said(2, '2026-12-28T22:59:59Z'), said(3, '2026-12-28T23:00:01Z')];
  show(night, 'map');
  const shown = read();
  assert.match(shown[0], /^Monday,? 28 December 2026$/, 'the day in the time zone of the site');
  assert.deepEqual([shown[1], shown[2], shown[4]], ['23:59:58 line 1', '23:59:59 line 2', '00:00:01 line 3']);
  assert.match(shown[3], /^Tuesday,? 29 December 2026$/);
  assert.equal(shown.length, 5);
  const tuesday = list.children[3];
  // the lines of Monday run out, one more comes: its day is not said again, and the one that stands there stays
  show([night[2], said(4, '2026-12-29T08:05:00Z')], 'map');
  assert.deepEqual(read(), [shown[3], '00:00:01 line 3', '09:05:00 line 4']);
  assert.equal(list.children[0], tuesday, 'the element of a day that stays is the same');
});

test('the time left counts down between the samples', () => {
  let now = 0;
  const clock = el('span', { 'data-live-left': '3661' }, '1:01:01');
  const context = { document: { querySelectorAll: () => [clock] }, Date: { now: () => now }, Math, Number, String };
  vm.runInNewContext(functions, context);
  for (const [at, shown] of [[0, '1:01:01'], [2000, '1:00:59'], [62000, '59:59'], [3655000, '0:06'], [9999000, '0:00']]) {
    now = at;
    context.liveClocks();
    assert.equal(clock.textContent, shown);
  }
});
