// The chat of the website, beside the live map and in the card of a server (lib/server_live.php live_chat_panel):
//   its layout - the width from the handle, the button that folds the chat and the one that leaves nothing but the chat;
//   the commands of the game typed into it (!top, /stats: lib/webcmd.php) - their list over the field, who will see the
//   answer, and the answer itself in the colours and columns of the game: in the chat when it is wide enough, else in a window.
// An answer to "!" is a line of the chat everybody can open; one to "/" stays in this tab (sessionStorage) until the tab is
// closed or somebody else signs in. After app.js (askDialog, chatKeep, sayQuietly, outsideClose); page_script gives the words.
(function () {
  'use strict';
  const W = JSON.parse(document.currentScript?.dataset.words || '{}');

  function icon(name) {
    const i = document.createElement('i');
    i.className = 'fa-solid fa-' + name;
    i.setAttribute('aria-hidden', 'true');
    return i;
  }
  function el(tag, options, ...children) {
    const e = document.createElement(tag);
    for (const [key, value] of Object.entries(options || {})) {
      if (key === 'click') e.addEventListener('click', value);
      else if (value === true) e.setAttribute(key, '');
      else if (value !== false && value !== null && value !== undefined) e.setAttribute(key, value);
    }
    e.append(...children.filter(c => c !== null && c !== undefined && c !== ''));
    return e;
  }
  const tool = (name, label, cls, click) => el('button', {type: 'button', class: cls, title: label, 'aria-label': label, click}, icon(name));
  const fill = (text, values) => String(text || '').replace(/\{(\w+)\}/g, (all, key) => key in values ? values[key] : all);
  const kept = key => { try { return localStorage.getItem(key); } catch (e) { return null; } };
  const keep = (key, value) => { try { if (value === null) localStorage.removeItem(key); else localStorage.setItem(key, value); } catch (e) { /* private mode */ } };

  // ---------------------------------------------------------------- the panel

  // The chat in its layout ([data-chat-layout]: "map" beside the live map, "card" in the card of a server): the width from the
  // handle between them (dragged, or the arrow keys on it; a double click gives back the width of the page), the button that
  // folds the chat to a strip, which counts the lines that come meanwhile, and the one that leaves only the chat. The browser
  // keeps the width for every chat, the folding for each kind of place. Where the chat stands under the rest the handle is
  // hidden (style.css).
  function chatLayout(layout) {
    const box = layout.querySelector(':scope > [data-live-chat]'), grip = layout.querySelector(':scope > .live-chat-resizer');
    const fold = box && box.querySelector('.live-chat-fold'), only = box && box.querySelector('.live-chat-only');
    if (!box || !grip || !fold || layout.dataset.chatReady) return;
    layout.dataset.chatReady = '1';
    const mark = fold.querySelector('.fa-solid'), badge = fold.querySelector('.live-chat-unread');
    const own = layout.dataset.chatLayout === 'map' ? 'zs-live-chat-' : 'zs-card-chat-';
    let want = parseInt(kept('zs-live-chat-width') || '', 10) || 0, unread = 0;
    // from 14rem to 60% of the layout: what stands beside the chat keeps its share
    function bounds() {
      const lo = 14 * (parseFloat(getComputedStyle(document.documentElement).fontSize) || 16);
      return [Math.round(lo), Math.round(Math.max(lo, layout.clientWidth * 0.6))];
    }
    function apply() {
      if (!want) { layout.style.removeProperty('--chat-w'); grip.removeAttribute('aria-valuenow'); return; }
      const [lo, hi] = bounds(), w = Math.round(Math.min(hi, Math.max(lo, want)));
      layout.style.setProperty('--chat-w', w + 'px');
      grip.setAttribute('aria-valuemin', String(lo));
      grip.setAttribute('aria-valuemax', String(hi));
      grip.setAttribute('aria-valuenow', String(w));
    }
    function setWidth(px, save) {
      const [lo, hi] = bounds();
      want = Math.round(Math.min(hi, Math.max(lo, px)));
      apply();
      if (save) keep('zs-live-chat-width', String(want));
    }
    apply();
    grip.addEventListener('pointerdown', e => {
      if (e.button !== 0) return;
      e.preventDefault();
      grip.setPointerCapture(e.pointerId);
      layout.classList.add('chat-resizing');
      const right = layout.getBoundingClientRect().right;
      const move = ev => setWidth(right - ev.clientX - grip.offsetWidth / 2, false);
      const stop = () => {
        grip.removeEventListener('pointermove', move);
        grip.removeEventListener('pointerup', stop);
        grip.removeEventListener('pointercancel', stop);
        layout.classList.remove('chat-resizing');
        if (want) keep('zs-live-chat-width', String(want));
      };
      grip.addEventListener('pointermove', move);
      grip.addEventListener('pointerup', stop);
      grip.addEventListener('pointercancel', stop);
    });
    grip.addEventListener('keydown', e => {
      const step = e.shiftKey ? 64 : 16, now = box.getBoundingClientRect().width, [lo, hi] = bounds();
      const to = {ArrowLeft: now + step, ArrowRight: now - step, Home: lo, End: hi}[e.key];
      if (to === undefined) return;
      e.preventDefault();
      setWidth(to, true);
    });
    grip.addEventListener('dblclick', () => { want = 0; apply(); keep('zs-live-chat-width', null); });
    // a narrower window keeps the chat within its bounds; a wider one gives back the width that was chosen. The answers go
    // into the chat or out of it with its width
    if ('ResizeObserver' in window) {
      new ResizeObserver(() => { if (want) apply(); }).observe(layout);
      new ResizeObserver(() => drawSoon()).observe(box);
    }
    function setOnly(on, save) {
      if (!only) return;
      layout.classList.toggle('chat-only', on);
      only.setAttribute('aria-pressed', on ? 'true' : 'false');
      // the opposite of a folded chat: one ends the other
      if (on && layout.classList.contains('chat-folded')) setFolded(false, save);
      if (save) keep(own + 'only', on ? '1' : null);
    }
    function setFolded(on, save) {
      if (on && layout.classList.contains('chat-only')) setOnly(false, save);
      layout.classList.toggle('chat-folded', on);
      const label = on ? box.dataset.show : box.dataset.hide;
      fold.setAttribute('aria-expanded', on ? 'false' : 'true');
      if (label) { fold.setAttribute('aria-label', label); fold.title = label; }
      if (mark) mark.className = 'fa-solid ' + (on ? 'fa-comments' : 'fa-angles-right');
      if (!on) { unread = 0; if (badge) badge.hidden = true; }
      if (save) keep(own + 'folded', on ? '1' : null);
    }
    setFolded(kept(own + 'folded') === '1', false);
    fold.addEventListener('click', () => setFolded(!layout.classList.contains('chat-folded'), true));
    setOnly(kept(own + 'only') === '1', false);
    if (only) only.addEventListener('click', () => setOnly(!layout.classList.contains('chat-only'), true));
    box.addEventListener('zs-chat-new', e => {
      if (!layout.classList.contains('chat-folded') || !badge) return;
      unread += e.detail || 0;
      badge.textContent = unread > 99 ? '99+' : String(unread);
      badge.hidden = false;
    });
  }

  // ---------------------------------------------------------------- the answers of this tab

  // {id, sid, server, t, text, admin, to (zs or af: the script that answered), line (of a public one, else 0), name (of whoever asked, when
  //  it was somebody else), page, pages, cut, lines: [[colour, text]], seq (when it came)}
  const KEPT = 'zs-commands', PAST = 'zs-commands-past', MOST = 20;
  let owner = '', items = [], past = [];
  const shared = new Map();   // the public answers opened here, by the id of their line
  function restore() {
    const form = document.querySelector('form[data-cmds]');
    let was = null;
    try { was = JSON.parse(sessionStorage.getItem(KEPT) || 'null'); past = JSON.parse(sessionStorage.getItem(PAST) || '[]'); } catch (e) { was = null; }
    if (!Array.isArray(past)) past = [];
    owner = form ? form.dataset.cmdWho : '';
    if (was && owner && was.owner === owner && Array.isArray(was.items)) items = was.items.filter(i => i && Array.isArray(i.lines) && typeof i.text === 'string');
    else if (was && (form || document.querySelector('.webchat-signin'))) {
      // somebody else, or nobody, is signed in now
      past = [];
      try { sessionStorage.removeItem(KEPT); sessionStorage.removeItem(PAST); } catch (e) { /* private mode */ }
    }
    for (const item of items) if (item.line) shared.set(item.line, item);
  }
  function store() {
    items = items.slice(-MOST);
    // a full storage: the oldest answers go
    for (let from = 0; from < items.length + 1; from++) {
      try { sessionStorage.setItem(KEPT, JSON.stringify({owner, items: items.slice(from)})); return; } catch (e) { /* once more with less */ }
    }
  }
  // the list /zs_next (or /af_next) goes on in: the last one that came of this server and script, of the player or of the admin
  function lastList(item) {
    let last = null;
    for (const i of items) if (i.sid === item.sid && i.to === item.to && i.admin === item.admin && i.pages > 0 && (!last || i.seq > last.seq)) last = i;
    return last === item;
  }

  // ---------------------------------------------------------------- an answer drawn

  // the width of a letter of the fixed-width font, as a part of its size
  let letter = 0;
  function letterWidth() {
    if (letter) return letter;
    const pen = document.createElement('canvas').getContext('2d');
    if (!pen) return .602;
    pen.font = '100px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
    return letter = pen.measureText('0'.repeat(20)).width / 2000 || .602;
  }
  const columns = item => item.lines.reduce((most, l) => Math.max(most, Array.from(l[1]).length), 1);
  function linesOf(item, most) {
    const list = el('ol', {class: 'cmd-lines'});
    for (const [colour, text] of most ? item.lines.slice(0, most) : item.lines) {
      const li = el('li', null, text || '\u00a0');
      li.style.color = '#' + colour;
      list.append(li);
    }
    return list;
  }
  // How an answer fits in a box $width wide: a few lines of plain words wrap, a table needs its columns side by side in letters
  // one can read
  const SMALL = 10.5, LARGE = 13;
  function room(item, width) {
    const most = columns(item);
    if (item.lines.length <= 3 && most <= 220) return {inside: true, wrap: true, font: 12.5};
    const font = Math.min(LARGE, (width - 26) / (most * letterWidth()));
    return {inside: font >= SMALL, wrap: false, font: Math.floor(font * 10) / 10};
  }
  // the pages of a list: only of the last one, which is the one the game remembers
  // The pages of an answer: any of them at once where the script of the game takes the page with the command (data-cmd-pages); an
  // older one has the neighbours alone, and those of the last list only, where /zs_next goes on
  function pagerOf(item, form) {
    if (item.pages < 2) return null;
    const any = !!form && (form.dataset.cmdPages || '').split(' ').includes(item.to), words = () => el('span', {class: 'cmd-page'}, fill(W.page, {n: item.page, max: item.pages}));
    if (!form || (!any && !lastList(item))) return el('span', {class: 'cmd-pager'}, words());
    const as = item.admin ? 'admin' : 'player', near = item.to === 'af' ? '/af_' : '/zs_';
    // a page of what somebody else showed to everybody is still about them (line)
    const go = (page, from) => ask(form, '/' + item.text.slice(1), {into: item, as, from, page, line: item.line && !item.mine ? item.line : 0});
    const turn = (sign, label, key, page) => {
      const b = tool(sign, label, 'cmd-turn', () => any ? go(page, b) : ask(form, near + key, {into: item, as, from: b}));
      b.disabled = page < 1 || page > item.pages || page === item.page;
      b.dataset.turn = key;
      return b;
    };
    const prev = turn('chevron-left', W.prev, 'prev', item.page - 1), next = turn('chevron-right', W.next, 'next', item.page + 1);
    if (!any) return el('span', {class: 'cmd-pager'}, prev, words(), next);
    const number = el('input', {class: 'cmd-number', type: 'text', inputmode: 'numeric', autocomplete: 'off', maxlength: '6', value: item.page, 'aria-label': W.page_number, title: W.page_number, 'data-turn': 'page'});
    number.style.setProperty('--n', String(item.pages).length);
    const send = () => {
      const n = parseInt(number.value, 10), page = n > 0 ? Math.min(n, item.pages) : item.page;
      number.value = page;
      if (page !== item.page) go(page, number);
    };
    number.addEventListener('focus', () => number.select());
    number.addEventListener('change', send);
    number.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); send(); } });
    return el('span', {class: 'cmd-pager'}, turn('angles-left', W.first, 'first', 1), prev, el('label', {class: 'cmd-page'}, W.page_word, number, fill(W.page_of, {max: item.pages})), next,
      turn('angles-right', W.last, 'last', item.pages));
  }
  async function copy(item, from) {
    try {
      await navigator.clipboard.writeText(item.text + '\n' + item.lines.map(l => l[1]).join('\n'));
      toast(W.copied, false, from);
    } catch (e) { toast(W.failed, true, from); }
  }

  // an answer of this tab that nobody else sees, as a line of the chat
  const nodes = new Map();
  const timeText = t => new Intl.DateTimeFormat(document.documentElement.lang || undefined, {hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone: zone()}).format(new Date(t * 1000));
  const dayText = t => new Intl.DateTimeFormat(document.documentElement.lang || undefined, {weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: zone()}).format(new Date(t * 1000));
  let zoneName;
  function zone() {
    if (zoneName !== undefined) return zoneName;
    const name = document.querySelector('[data-live-chat]')?.dataset.zone;
    try { new Intl.DateTimeFormat('en', {timeZone: name}); zoneName = name; } catch (e) { zoneName = undefined; }
    return zoneName;
  }
  function ownLine(item) {
    if (nodes.has(item.id)) return nodes.get(item.id);
    const time = el('time', {datetime: new Date(item.t * 1000).toISOString(), title: dayText(item.t) + ', ' + timeText(item.t)}, timeText(item.t));
    const li = el('li', {class: 'cmd-line cmd-own', 'data-own': item.id, 'data-day': dayText(item.t)}, time, ' ',
      el('span', {class: 'cmd-mark', title: W.seen_you}, icon(item.admin ? 'shield-halved' : 'lock'), el('span', {class: 'sr-only'}, W.seen_you)), ' ',
      el('code', {class: 'cmd-text'}, item.text), ' ',
      el('button', {type: 'button', class: 'cmd-open', 'aria-label': fill(W.open, {cmd: item.text})}, icon('terminal'), W.answer), ' ',
      tool('xmark', W.forget, 'cmd-forget', () => forget(item)));
    nodes.set(item.id, li);
    return li;
  }
  function forget(item) {
    items = items.filter(i => i !== item);
    nodes.get(item.id)?.remove();
    nodes.delete(item.id);
    store();
    draw();
  }
  // the answer under its line: the lines, or as many as a chat should hold, else only the button that opens the window
  const INSIDE = 14;
  function expand(li, item, box) {
    const how = item && !li.closest('.chat-folded') ? room(item, box.clientWidth) : null, inside = !!how && how.inside;
    const shape = inside ? [item.seq, how.font, how.wrap, item.page, lastList(item)].join() : '';
    if ((li.dataset.shape || '') === shape) return;
    li.dataset.shape = shape;
    li.querySelector(':scope > .cmd-console')?.remove();
    li.classList.toggle('is-open', inside);
    if (!inside) return;
    const more = item.lines.length > INSIDE + 2;
    const form = formOf(item.sid), foot = el('div', {class: 'cmd-foot'}, pagerOf(item, form),
      more ? el('button', {type: 'button', class: 'link', click: e => open(item, e.currentTarget)}, fill(W.whole, {n: item.lines.length})) : null,
      item.cut && !more ? el('small', null, W.cut) : null,
      how.wrap ? null : tool('up-right-and-down-left-from-center', fill(W.open, {cmd: item.text}), 'cmd-wide', e => open(item, e.currentTarget)));
    // the screen reader has heard that the answer is here; it does not read a table on its own
    const console_ = el('div', {class: 'cmd-console' + (how.wrap ? ' wraps' : ''), 'aria-live': 'off'}, linesOf(item, more ? INSIDE : 0), foot.childNodes.length ? foot : null);
    console_.style.setProperty('--cmd-font', how.font + 'px');
    li.append(console_);
  }
  let latest = null;   // the answer that has just come: read from its beginning when it is higher than the chat
  const lineTime = li => { const time = li.querySelector('time'); return time ? Date.parse(time.dateTime) / 1000 || 0 : 0; };
  function drawPanel(panel) {
    const box = panel.querySelector('[role=log]'), list = box && box.querySelector('.live-chat-lines'), sid = Number(panel.dataset.sid);
    if (!list) return;
    const mine = items.filter(i => i.sid === sid && !i.line).sort((a, b) => a.t - b.t);
    chatKeep(box, () => {
      const here = new Set(mine.map(i => i.id));
      list.querySelectorAll('.cmd-own').forEach(li => { if (!here.has(li.dataset.own)) li.remove(); });
      for (const item of mine) {
        const li = ownLine(item);
        // before the first line written after it, and over the day of that line when it is another one
        let next = Array.from(list.children).find(c => c !== li && !c.classList.contains('chat-day') && (c.dataset.own ? (items.find(i => i.id === c.dataset.own)?.t || 0) : lineTime(c)) > item.t) || null;
        while (next && next.previousElementSibling?.classList.contains('chat-day') && next.previousElementSibling.textContent !== dayText(item.t)) next = next.previousElementSibling;
        if (li.parentNode !== list || li.nextElementSibling !== next) list.insertBefore(li, next);
        expand(li, item, box);
      }
      // the day over an answer when no line of the chat brought it
      let day = '';
      for (const li of Array.from(list.children)) {
        if (li.classList.contains('cmd-day') && (li.textContent === day || li.nextElementSibling?.dataset.day !== li.textContent)) { li.remove(); continue; }
        if (li.classList.contains('chat-day')) day = li.textContent;
        else if (li.dataset.own && li.dataset.day !== day) { day = li.dataset.day; list.insertBefore(el('li', {class: 'chat-day cmd-day'}, day), li); }
      }
      const empty = list.querySelector('.live-chat-empty');
      if (empty) empty.hidden = mine.length > 0;
      // the public ones: those opened in this tab, and in a wide chat the newest one on its own
      const lines = Array.from(list.querySelectorAll('li[data-cmd]')), newest = lines[lines.length - 1];
      for (const li of lines) {
        const id = Number(li.dataset.cmd), item = shared.get(id);
        if (!item && li === newest && box.clientWidth >= 620 && Date.now() / 1000 - lineTime(li) < 900) load(sid, id).then(drawSoon, () => {});
        expand(li, li === newest || (item && item.mine) ? item : null, box);
      }
    });
    const come = latest && latest.sid === sid ? (latest.line ? list.querySelector('[data-cmd="' + latest.line + '"]') : nodes.get(latest.id)) : null;
    if (!come || !come.isConnected) return;
    latest = null;
    box.scrollTop = 0;
    if (come.offsetHeight > box.clientHeight) box.scrollTop += come.getBoundingClientRect().top - box.getBoundingClientRect().top;
  }
  function draw() { document.querySelectorAll('[data-live-chat]').forEach(drawPanel); }
  let drawing = 0;
  function drawSoon() { cancelAnimationFrame(drawing); drawing = requestAnimationFrame(draw); }

  // a public answer, asked for once
  const loading = new Map();
  function load(sid, line) {
    if (shared.has(line)) return Promise.resolve(shared.get(line));
    if (loading.has(line)) return loading.get(line);
    const panel = document.querySelector('[data-live-chat][data-sid="' + sid + '"]'), to = new URL(panel.dataset.cmdUrl, location.href);
    to.searchParams.set('line', line);
    const asked = fetch(to, {headers: {Accept: 'application/json'}, credentials: 'same-origin'}).then(r => r.json()).then(j => {
      if (!j || !j.answer) { const error = new Error(); error.said = j && j.message; throw error; }
      const item = {...j.answer, id: 'w' + line, sid, server: panel.dataset.server || '', seq: 0};
      shared.set(line, item);
      return item;
    });
    loading.set(line, asked);
    asked.catch(() => setTimeout(() => loading.delete(line), 10000));
    return asked;
  }

  // ---------------------------------------------------------------- the window

  let win = null, shownItem = null, openedFrom = null;
  const keyboard = () => matchMedia('(hover: hover) and (pointer: fine)').matches;
  const formOf = sid => document.querySelector('form[data-cmds][data-cmd-sid="' + sid + '"]:not(.in-window)');
  function build() {
    win = el('dialog', {class: 'cmd-window', 'aria-labelledby': 'cmd-window-title', tabindex: '-1'},
      el('header', null, el('div', null, el('h2', {id: 'cmd-window-title'}), el('p', {class: 'cmd-about'})), el('div', {class: 'cmd-tools'},
        tool('copy', W.copy, 'cmd-copy', e => copy(shownItem, e.currentTarget)), tool('xmark', W.close, 'cmd-close', () => win.close()))),
      el('div', {class: 'cmd-console', tabindex: '0', role: 'region', 'aria-labelledby': 'cmd-window-title'}),
      el('footer'));
    win.addEventListener('close', () => {
      const back = openedFrom;
      openedFrom = null;
      // back to the field only where that opens no keyboard over the chat
      if (back && back.isConnected && (keyboard() || back.name !== 'text')) back.focus({preventScroll: true});
    });
    if (typeof outsideClose === 'function') outsideClose(win, () => win.close());
    document.body.append(win);
    if ('ResizeObserver' in window) new ResizeObserver(() => size()).observe(win.querySelector('.cmd-console'));
  }
  function size() {
    if (!win || !shownItem) return;
    const box = win.querySelector('.cmd-console'), how = room(shownItem, box.clientWidth);
    // the letters do not go under 11 pixels: a narrow window scrolls sideways
    box.style.setProperty('--cmd-font', Math.max(11, how.font) + 'px');
    box.classList.toggle('wraps', how.wrap);
  }
  function windowForm(item) {
    const from = formOf(item.sid), there = win.querySelector('form');
    if (!from) { there?.remove(); return null; }
    if (there && there.dataset.cmdSid === from.dataset.cmdSid) return there;
    const form = el('form', {class: 'webchat-form in-window', method: 'post', action: from.dataset.cmds},
      el('input', {type: 'hidden', name: 'csrf', value: from.elements.csrf.value}), el('label', {class: 'sr-only', for: 'cmd-window-text'}, W.next_command),
      el('div', {class: 'webchat-row'}, el('button', {type: 'button', class: 'cmd-start', title: W.list, 'aria-label': W.list, hidden: true}, icon('terminal')),
        el('input', {id: 'cmd-window-text', name: 'text', maxlength: '200', required: true, autocomplete: 'off', enterkeyhint: 'send', placeholder: W.placeholder}),
        el('button', {class: 'primary', type: 'submit', title: W.send, 'aria-label': W.send}, icon('paper-plane'))),
      el('small', {class: 'webchat-status', role: 'status'}));
    for (const [key, value] of Object.entries(from.dataset)) if (key.startsWith('cmd')) form.dataset[key] = value;
    there?.remove();
    setup(form);
    return form;
  }
  function open(item, from) {
    if (!win) build();
    const focused = win.open && win.contains(document.activeElement) ? document.activeElement : null, turned = focused && focused.dataset.turn;
    shownItem = item;
    win.querySelector('h2').replaceChildren(icon('terminal'), el('code', null, item.text));
    const seen = item.line ? [icon('eye'), W.seen_all] : [icon(item.admin ? 'shield-halved' : 'lock'), W.seen_you];
    win.querySelector('.cmd-about').replaceChildren(...[item.name, item.server, timeText(item.t)].filter(Boolean).flatMap(part => [part, ' · ']), el('span', {class: 'cmd-seen'}, ...seen));
    const box = win.querySelector('.cmd-console');
    box.replaceChildren(linesOf(item));
    box.scrollTop = 0;
    const form = windowForm(item);
    win.querySelector('footer').replaceChildren(el('div', {class: 'cmd-foot'}, pagerOf(item, form) || el('span'), item.cut ? el('small', null, W.cut) : null,
      form ? el('button', {type: 'button', class: 'cmd-again', click: e => ask(form, '/' + item.text.slice(1), {into: item.line ? null : item, as: item.admin ? 'admin' : 'player', from: e.currentTarget})}, icon('rotate-right'), W.run_too) : null), form || '');
    if (!win.open) {
      openedFrom = from || document.activeElement;
      win.showModal();
      // a keyboard goes on typing; on a phone it would cover the answer
      if (form && keyboard()) form.elements.text.focus();
      else win.focus();
    } else if (turned) (win.querySelector('[data-turn="' + turned + '"]:not(:disabled)') || win.querySelector('.cmd-turn:not(:disabled)') || box).focus();
    size();
  }

  // ---------------------------------------------------------------- the field

  // "!top 2" is {sign: '!', name: 'top', rest: '2', ended: true (a space came after the name)}; null for a text that is no command
  function parse(text) {
    const m = /^\s*([!/])[!/\s]*([\p{L}\p{N}_#-]*)(\s*)([\s\S]*)$/u.exec(text);
    if (!m || (!m[2] && text.trim() !== m[1])) return null;
    return {sign: m[1], name: m[2].toLowerCase(), rest: m[4].trim(), ended: m[3] !== ''};
  }
  const ADMIN = ['a', 's', 'x'], RUNS = ['p', 'q', 'a', 's'];
  const FIRST = {player: ['top', 'rank', 'stats', 'wr', 'pb', 'climb', 'topo', 'topday', 'map', 'maps', 'topweapons', 'rivals', 'achievements', 'server'],
    admin: ['players', 'say', 'map', 'nextmap', 'kick', 'ban', 'searchall', 'checkp', 'visits', 'climb_pending', 'zs_status', 'zs_suspects']};
  const offers = new Map();
  function offer(form) {
    const url = form.dataset.cmdList;
    if (!offers.has(url)) {
      const asked = fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin'}).then(r => r.json()).then(j => ({rows: Array.isArray(j.commands) ? j.commands : [], sets: j.sets || {}}));
      offers.set(url, asked);
      asked.catch(() => offers.delete(url));
    }
    return offers.get(url);
  }
  const uis = new WeakMap();
  let count = 0;
  function setup(form) {
    if (uis.has(form)) return uis.get(form);
    const input = form.elements.text, id = 'cmd-list-' + (++count);
    // shown: the commands of the list, active: the one of them chosen; words: those for the argument being typed, at: the one of them
    // that stands in the field, base: what stands before it; back: how far back in the commands typed before
    const ui = {form, input, id, rows: null, sets: {}, shown: [], active: -1, words: [], at: -1, base: '', chosen: null, listed: false, back: -1, looking: {},
      list: el('ul', {class: 'cmd-list', id, role: 'listbox', 'aria-label': W.list, hidden: true}), bar: el('div', {class: 'cmd-bar', hidden: true}), sees: el('span', {class: 'cmd-sees'}), as: null};
    ui.bar.append(ui.sees);
    if (form.dataset.cmdAdmin) {
      const one = (as, words) => el('button', {type: 'button', 'data-as': as, 'aria-pressed': 'false', click: () => { ui.chosen = as; update(ui); input.focus(); }}, words);
      ui.as = el('span', {class: 'cmd-as', role: 'group', 'aria-label': W.as, title: W.as_hint}, one('player', W.as_player), one('admin', W.as_admin));
      ui.bar.append(ui.as);
    }
    form.querySelector('.webchat-row').after(ui.bar);
    form.append(ui.list);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', id);
    const start = form.querySelector('.cmd-start');
    if (start) {
      start.hidden = false;
      start.addEventListener('click', () => {
        if (ui.listed) { closeList(ui); input.focus(); return; }
        if (!parse(input.value)) input.value = '!';
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
        input.dispatchEvent(new Event('input', {bubbles: true}));
      });
    }
    uis.set(form, ui);
    if (parse(input.value)) update(ui, true);
    return ui;
  }
  const rowOf = (ui, name, admin) => {
    const all = (ui.rows || []).filter(r => r.n.includes(name));
    return all.find(r => ADMIN.includes(r.k) === admin) || all[0] || null;
  };
  // whose command it is: "!" is always a player's; "/" what was chosen, else as in the game - every one of an admin is an admin's,
  // and of a moderator ("mod") those the rights are for
  function asOf(ui, c) {
    const rights = ui.form.dataset.cmdAdmin;
    if (!rights || c.sign === '!') return 'player';
    if (ui.chosen) return ui.chosen;
    return rights !== 'mod' || (ui.rows || []).some(r => r.n.includes(c.name) && ADMIN.includes(r.k)) ? 'admin' : 'player';
  }
  function isPublic(ui, c) {
    const row = rowOf(ui, c.name, false);
    return c.sign === '!' && !ui.form.dataset.cmdPrivate && !(row && row.k === 'q');
  }
  function update(ui, quiet) {
    const c = parse(ui.input.value), {form, input} = ui;
    form.classList.toggle('is-command', !!c);
    ui.bar.hidden = !c;
    for (const [name, value] of [['autocapitalize', 'off'], ['autocorrect', 'off'], ['spellcheck', 'false']]) if (c) input.setAttribute(name, value); else input.removeAttribute(name);
    if (!c) { ui.chosen = null; closeList(ui); return; }
    const as = asOf(ui, c), open_ = isPublic(ui, c);
    ui.sees.className = 'cmd-sees' + (open_ ? ' all' : '');
    ui.sees.replaceChildren(icon(open_ ? 'eye' : 'lock'), open_ ? W.everybody : W.only_you);
    if (ui.as) {
      ui.as.hidden = c.sign === '!';
      ui.as.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', b.dataset.as === as ? 'true' : 'false'));
    }
    const send = form.querySelector('button[type=submit]');
    if (send && send.title !== W.send) { send.title = W.send; send.setAttribute('aria-label', W.send); }
    if (!ui.rows) {
      offer(form).then(got => { ui.rows = got.rows; ui.sets = got.sets; update(ui, quiet); }, () => {});
      return;
    }
    if (!quiet) openList(ui, c, as);
  }

  // The list of the commands over the field: those a name, another name or the words of begin with or hold what is typed. An admin
  // may run them all, those of the admins come first; of two with one name the list has the one that would run
  function matches(ui, c, as) {
    const rights = c.sign === '/' ? ui.form.dataset.cmdAdmin : '', q = c.name, theirs = r => ADMIN.includes(r.k), admin = !!rights && as === 'admin';
    const rows = ui.rows.filter(r => theirs(r) ? !!rights && ui.chosen !== 'player' : rights !== 'mod' || ui.chosen !== 'admin')
      .filter((r, i, all) => rights === 'mod' || !admin || theirs(r) || !all.some(o => theirs(o) && o.n.includes(r.n[0])));
    if (!q) {
      const first = (admin ? FIRST.admin : FIRST.player).map(n => rows.find(r => r.n[0] === n && theirs(r) === admin)).filter(r => r && RUNS.includes(r.k)).slice(0, 10);
      const rest = rows.filter(r => RUNS.includes(r.k) && !first.includes(r)).sort((a, b) => admin ? theirs(b) - theirs(a) : 0);
      return first.length ? [W.popular, ...first, W.others, ...rest] : rest;
    }
    const score = r => {
      const s = r.n[0] === q ? 0 : r.n.includes(q) ? 1 : r.n[0].startsWith(q) ? 2 : r.n.some(n => n.startsWith(q)) ? 3 : q.length > 1 && r.n.some(n => n.includes(q)) ? 4
        : q.length > 2 && r.w.toLowerCase().includes(q) ? 5 : 9;
      return s + (RUNS.includes(r.k) ? 0 : .5) + (admin && !theirs(r) ? .2 : 0);
    };
    return rows.map((r, i) => [score(r), i, r]).filter(x => x[0] < 9).sort((a, b) => a[0] - b[0] || a[1] - b[1]).map(x => x[2]);
  }
  const badgeOf = r => {
    const admin = ADMIN.includes(r.k), words = r.k === 'g' ? W.in_game : r.k === 'x' ? W.in_panel : admin ? W.as_admin : '';
    return words ? el('span', {class: 'badge' + (admin && r.k !== 'x' ? ' info' : '')}, words) : null;
  };
  function openList(ui, c, as) {
    const typed = typedWords(ui.input.value), row = typed && rowOf(ui, c.name, as === 'admin');
    ui.row = row || null;
    ui.active = ui.at = -1;
    ui.shown = [];
    ui.words = [];
    ui.waits = ui.wants = false;
    let parts;
    if (row) parts = wordParts(ui, c, row, typed, as);
    else {
      const found = typed ? [] : matches(ui, c, as);
      ui.shown = found.filter(r => typeof r !== 'string');
      parts = found.map(r => {
        if (typeof r === 'string') return el('li', {class: 'cmd-head', role: 'presentation'}, r);
        const n = ui.shown.indexOf(r);
        return el('li', {role: 'option', id: ui.id + '-' + n, 'aria-selected': 'false', 'data-n': n, class: RUNS.includes(r.k) ? null : 'cannot'},
          el('span', {class: 'cmd-use'}, el('b', null, (ADMIN.includes(r.k) ? '/' : c.sign) + r.n[0]), r.u ? ' ' + r.u : ''), badgeOf(r), el('span', {class: 'cmd-what'}, r.w));
      });
      if (!parts.length) parts.push(el('li', {class: 'cmd-head', role: 'presentation'}, W.none_like));
    }
    if (ui.shown.length || ui.words.length) parts.push(el('li', {class: 'cmd-keys', role: 'presentation', 'aria-hidden': 'true'}, row ? W.keys_words : W.keys));
    ui.list.replaceChildren(...parts);
    ui.list.classList.toggle('is-words', !!row);
    ui.list.hidden = false;
    ui.list.scrollTop = 0;
    ui.listed = true;
    ui.input.setAttribute('aria-expanded', 'true');
    ui.input.removeAttribute('aria-activedescendant');
    // a whole word of the command is typed already: Tab goes on from there
    const there = ui.words.findIndex(w => w.on);
    if (there >= 0) mark(ui, ui.at = there);
  }
  function closeList(ui) {
    ui.list.hidden = true;
    ui.listed = false;
    ui.active = ui.at = -1;
    ui.wants = false;
    ui.input.setAttribute('aria-expanded', 'false');
    ui.input.removeAttribute('aria-activedescendant');
  }

  // ---------------------------------------------------------------- the words behind the name of a command

  // "!topby kills;deaths 2": the words that are finished, the one being typed and the place it begins at; a name in double quotes is
  // one word. null while the name of the command is typed
  function typedWords(text) {
    const m = /^\s*[!/][!/\s]*[\p{L}\p{N}_#-]+\s([\s\S]*)$/u.exec(text);
    if (!m) return null;
    const done = m[1].match(/"[^"]*"?|[^\s"]+/g) || [], last = done[done.length - 1] || '';
    const now = last && (!/\s$/.test(m[1]) || /^"[^"]*$/.test(last)) ? done.pop() : '';
    return {done, now, at: text.length - now.length};
  }
  // the words an argument takes: its own and those of its sets, [{v: the word, d: what it stands for}]
  const wordsOf = (sets, slot) => [...(slot.w || []), ...(slot.s || []).flatMap(name => sets[name] || [])].map(w => Array.isArray(w) ? {v: w[0], d: w[1]} : {v: w});
  const metrics = word => word.toLowerCase().split(/[,;]/).filter(Boolean);
  // The arguments the next word may belong to, after the words that are there: each of those went to the first argument that takes
  // it, and the ones before it were left out. A metric may follow a metric (m); r: the argument cannot be left out
  function nextSlots(slots, done, sets) {
    const own = (slot, word) => { const known = wordsOf(sets, slot).map(w => w.v); return metrics(word).every(p => known.includes(p)); };
    const takes = (slot, word) => own(slot, word) || (slot.n && /^#?\d+$/.test(word)) || !!slot.f || !!slot.x;
    let at = 0, used = 0;
    for (const word of done) {
      let i = at;
      while (i < slots.length && !takes(slots[i], word) && (!slots[i].r || (i === at && used))) i++;
      if (i >= slots.length) return [];
      used = (i === at ? used : 0) + metrics(word).length;
      if (used < (slots[i].m || 1) && own(slots[i], word)) at = i;
      else { at = i + 1; used = 0; }
    }
    const open = [];
    for (let i = at; i < slots.length; i++) {
      const slot = {...slots[i], r: !!slots[i].r && !(i === at && used)};
      open.push(slot);
      if (slot.r) break;
    }
    return open;
  }
  // What may stand where the field is being typed: [{v: what goes into the field, w: the word, d: what it is, on: it stands there
  // already}]. look() has the players and the maps, null while they are on their way
  function offerWords(slots, typed, sets, look) {
    const open = nextSlots(slots, typed.done, sets), words = [], seen = new Set();
    const add = w => { if (!seen.has(w.v)) { seen.add(w.v); words.push(w); } };
    let waits = false;
    for (const slot of open) {
      const cut = slot.m > 1 ? Math.max(typed.now.lastIndexOf(','), typed.now.lastIndexOf(';')) + 1 : 0, head = typed.now.slice(0, cut), q = typed.now.slice(cut).toLowerCase();
      const had = new Set(slot.m > 1 ? [...typed.done, head].flatMap(metrics) : []), all = wordsOf(sets, slot).filter(w => !had.has(w.v));
      // a whole word: all of them, so the next one is the one after it
      const fit = !q || all.some(w => w.v === q) ? all : [...all.filter(w => w.v.startsWith(q)), ...(q.length > 1 ? all.filter(w => w.v.indexOf(q) > 0) : [])];
      for (const w of fit) add({v: head + w.v, w: w.v, d: w.d || '', on: w.v === q});
      const found = slot.f ? look(slot.f, typed.now.replace(/"/g, '')) : [];
      if (!found) waits = true;
      else for (const w of found) add({v: w.v, w: w.w, d: w.d || '', on: w.v === typed.now});
    }
    return {words, waits, now: open.length ? open[0].g : -1};
  }
  const looked = new Map();
  // the players or the maps whose names hold $q, from the website (p=webcmd&find=): null while they are on their way
  function look(ui, as, what, q) {
    const to = new URL(ui.form.dataset.cmds, location.href);
    for (const [key, value] of [['find', what], ['q', q], ['to', ui.row.af ? 'af' : ''], ['as', as === 'admin' ? as : '']]) if (value) to.searchParams.set(key, value);
    const there = looked.get(to.href), text = ui.input.value;
    if (there && Date.now() - there.t < 60000) return there.found;
    clearTimeout(ui.looking[what]);
    ui.looking[what] = setTimeout(() => fetch(to, {headers: {Accept: 'application/json'}, credentials: 'same-origin'}).then(asJson, () => ({})).then(j => {
      looked.set(to.href, {t: Date.now(), found: Array.isArray(j.found) ? j.found : []});
      if (!ui.listed || ui.input.value !== text) return;
      const wants = ui.wants;
      openList(ui, parse(text), as);
      // Tab came before them
      if (wants && ui.words.length) putWord(ui, 0);
      else ui.wants = wants && ui.waits;
    }), q ? 150 : 0);
    return null;
  }
  function wordParts(ui, c, row, typed, as) {
    const {words, waits, now} = offerWords(row.a || [], typed, ui.sets, (what, q) => look(ui, as, what, q));
    ui.words = words;
    ui.waits = waits;
    ui.base = ui.input.value.slice(0, typed.at);
    const uses = (row.u.match(/<[^>]*>|\[[^\]]*\]|\S+/g) || []).flatMap((u, i) => [' ', i === now ? el('mark', null, u) : u]);
    return [el('li', {class: 'cmd-head cmd-now', role: 'presentation'}, el('span', {class: 'cmd-use'}, el('b', null, (ADMIN.includes(row.k) ? '/' : c.sign) + row.n[0]), ...uses), badgeOf(row),
      el('span', {class: 'cmd-what'}, row.w)),
    ...words.map((w, n) => el('li', {role: 'option', id: ui.id + '-' + n, 'aria-selected': 'false', 'data-n': n, class: 'cmd-word' + (w.d ? ' wide' : '')}, el('b', null, w.w), w.d ? el('span', {class: 'cmd-note'}, w.d) : null))];
  }
  function mark(ui, n) {
    const options = Array.from(ui.list.querySelectorAll('[role=option]'));
    options.forEach((li, i) => li.setAttribute('aria-selected', i === n ? 'true' : 'false'));
    if (!options[n]) return;
    options[n].scrollIntoView({block: 'nearest'});
    ui.input.setAttribute('aria-activedescendant', options[n].id);
  }
  // the word $n into the field, in place of the one being typed: what stands there is what Enter runs
  function putWord(ui, n) {
    ui.at = n;
    ui.input.value = ui.base + ui.words[n].v;
    ui.input.setSelectionRange(ui.input.value.length, ui.input.value.length);
    mark(ui, n);
  }
  // one that was clicked: the command runs at once when nothing has to follow it, but one of an admin waits for Enter
  function clickWord(ui, n) {
    putWord(ui, n);
    ui.input.focus();
    const typed = typedWords(ui.input.value), left = nextSlots(ui.row.a || [], [...typed.done, typed.now], ui.sets);
    if (!left.some(slot => slot.r) && !ADMIN.includes(ui.row.k)) { submit(ui); return; }
    if (left.length) ui.input.value += ' ';
    update(ui);
  }
  const after = (at, by, count) => at < 0 ? (by > 0 ? 0 : count - 1) : (at + by + count) % count;
  function move(ui, by) {
    if (ui.shown.length) mark(ui, ui.active = after(ui.active, by, ui.shown.length));
  }
  // a command of the list into the field; $go: and run at once, when nothing has to follow it. One of an admin always waits for
  // Enter
  function pick(ui, n, go) {
    const row = ui.shown[n], c = parse(ui.input.value);
    if (!row || !c) return;
    const admin = ADMIN.includes(row.k), sign = admin ? '/' : c.sign, needs = row.u.includes('<');
    // the other one of two with this name
    if (rowOf(ui, row.n[0], asOf(ui, {...c, name: row.n[0], sign}) === 'admin') !== row) ui.chosen = admin ? 'admin' : 'player';
    ui.input.value = sign + row.n[0] + (row.u ? ' ' : '');
    ui.input.focus();
    if (go && !needs && !admin && RUNS.includes(row.k)) { submit(ui); return; }
    update(ui);
  }

  // ---------------------------------------------------------------- the question and the answer

  function say(form, words, bad) {
    const status = form.querySelector('.webchat-status');
    if (!status) return;
    status.textContent = words || '';
    status.classList.toggle('bad', !!bad);
  }
  function submit(ui) {
    const {form, input} = ui, c = parse(input.value);
    closeList(ui);
    if (!c || !c.name) { say(form, W.empty, true); input.focus(); return; }
    // what follows a command of the account may be a password: it does not leave the browser
    if (form.dataset.cmdSecret.split(' ').includes(c.name)) { input.value = ''; update(ui); say(form, W.secret, true); input.focus(); return; }
    const as = asOf(ui, c), row = rowOf(ui, c.name, as === 'admin');
    if (row && row.k === 'g') { say(form, W.game.replace('%s', c.sign + c.name), true); input.focus(); return; }
    if (row && row.k === 'x') { say(form, W.panel, true); input.focus(); return; }
    ask(form, c.sign + c.name + (c.rest ? ' ' + c.rest : ''), {as, typed: true, from: input});
  }
  const wait = ms => new Promise(done => setTimeout(done, ms));
  const asJson = r => r.json().catch(() => null).then(j => j || {ok: false, message: W.failed});
  // Asks the game. into: the answer that gives way to the new one (its pages), as: player or admin, typed: the field is emptied
  // when the answer has come, from: what gets the focus back from a window, page: of the list, line: the public one it is a page of
  async function ask(form, text, {into = null, as = 'player', typed = false, from = null, page = 0, line = 0} = {}) {
    if (form.getAttribute('aria-busy') === 'true') return;
    const name = parse(text)?.name || '', words = as === 'admin' && !page && W.ask[name];
    if (words && !(await askDialog({title: fill(W.ask_title, {cmd: text, server: form.dataset.cmdServer}), text: words, ok: W.send, danger: true}))) { form.elements.text.focus(); return; }
    const send = form.querySelector('button[type=submit]'), body = new FormData();
    body.append('csrf', form.elements.csrf.value);
    body.append('text', text);
    body.append('as', as);
    if (page) body.append('page', page);
    if (line) body.append('line', line);
    form.setAttribute('aria-busy', 'true');
    if (send) send.disabled = true;
    say(form, W.asking);
    let answer = null;
    try {
      const post = {method: 'POST', body, credentials: 'same-origin', headers: {Accept: 'application/json'}};
      let j = await fetch(form.dataset.cmds, post).then(asJson);
      if (j.ok && j.job) {
        const to = new URL(form.dataset.cmds, location.href), until = Date.now() + 14000;
        to.searchParams.set('job', j.job);
        to.searchParams.set('as', as);
        for (let pause = 250; !j.answer && Date.now() < until; pause = 500) {
          await wait(pause);
          j = await fetch(to, {credentials: 'same-origin', headers: {Accept: 'application/json'}}).then(asJson);
          if (!j.ok) break;
        }
        if (j.ok && !j.answer) j = {ok: false, message: W.timeout};
      }
      if (j.answer && j.answer.state === 'ok') answer = j.answer;
      else say(form, (j.answer && j.answer.message) || j.message || W.failed, true);
    } catch (e) { say(form, W.failed, true); }
    form.removeAttribute('aria-busy');
    if (send) send.disabled = false;
    if (!answer) { if (typed) form.elements.text.focus(); return; }
    say(form, '');
    if (typed) {
      past = past.filter(p => p !== text).concat(text).slice(-30);
      try { sessionStorage.setItem(PAST, JSON.stringify(past)); } catch (e) { /* private mode */ }
      const ui = uis.get(form);
      form.elements.text.value = '';
      ui.back = -1;
      form.elements.text.dispatchEvent(new Event('input', {bubbles: true}));
      form.elements.text.focus();
    }
    arrived(form, answer, into, from);
  }
  function arrived(form, answer, into, from) {
    const sid = Number(form.dataset.cmdSid), fresh = {to: answer.to, page: answer.page, pages: answer.pages, cut: answer.cut, lines: answer.lines, seq: Date.now(), t: answer.t};
    // the next page takes the place of the one before it; a command that was asked again goes to the end of the chat
    const turn = from && from.dataset ? from.dataset.turn : '';
    if (turn) delete fresh.t;
    let item = into && (items.includes(into) || (into.line && shared.get(into.line) === into)) ? Object.assign(into, fresh) : null;
    if (item) nodes.delete(item.id);
    else {
      item = {id: (window.crypto?.randomUUID?.() || String(Math.random())).slice(-12), sid, server: form.dataset.cmdServer, text: answer.text, admin: answer.admin, line: answer.line || 0, mine: true, ...fresh};
      items.push(item);
      if (item.line) shared.set(item.line, item);
    }
    store();
    // the old line of an answer that was asked again goes with its time
    document.querySelectorAll('.cmd-own[data-own="' + item.id + '"]').forEach(li => li.remove());
    latest = item;
    draw();
    if (turn && !(win && win.open)) (nodes.get(item.id)?.querySelector('[data-turn="' + turn + '"]:not(:disabled)') || nodes.get(item.id)?.querySelector('.cmd-turn:not(:disabled)'))?.focus({preventScroll: true});
    if (answer.line) document.dispatchEvent(new Event('zs-live-refresh'));
    sayQuietly(fill(W.ready, {cmd: answer.text}));
    // in the window: when one is open, or when the chat is too narrow for the answer
    const panel = document.querySelector('[data-live-chat][data-sid="' + sid + '"]'), box = panel && panel.querySelector('[role=log]');
    if ((win && win.open) || !box || !box.clientWidth || panel.closest('.chat-folded') || !room(item, box.clientWidth).inside) open(item, from);
  }

  // ---------------------------------------------------------------- the events

  document.addEventListener('submit', e => {
    const form = e.target;
    if (!form.matches || !form.matches('form[data-cmds], form.in-window') || (!parse(form.elements.text.value) && form.hasAttribute('data-webchat'))) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    submit(setup(form));
  }, true);
  document.addEventListener('input', e => {
    const form = e.target.form;
    if (e.target.name !== 'text' || !form || !uis.has(form)) return;
    const ui = uis.get(form);
    if (e.isTrusted) ui.back = -1;
    update(ui);
    if (e.target.value) say(form, '');
  });
  document.addEventListener('keydown', e => {
    const form = e.target.form, ui = e.target.name === 'text' && form ? uis.get(form) : null;
    if (!ui || e.isComposing) return;
    if (e.key === 'Escape' && ui.listed) { e.preventDefault(); e.stopPropagation(); closeList(ui); return; }
    const by = e.key === 'ArrowDown' || (e.key === 'Tab' && !e.shiftKey) ? 1 : e.key === 'ArrowUp' || e.key === 'Tab' ? -1 : 0;
    if (by && ui.listed && ui.words.length && ui.back < 0 && !(e.key === 'Tab' && by < 0 && ui.at < 0)) {
      // word after word; the only one stands there already: on to the next argument, or out of the field
      if (e.key === 'Tab' && ui.words.length === 1 && ui.at === 0) {
        const typed = typedWords(ui.input.value);
        if (!nextSlots(ui.row.a || [], [...typed.done, typed.now], ui.sets).length) { closeList(ui); return; }
        ui.input.value += ' ';
        update(ui);
      } else putWord(ui, after(ui.at, by, ui.words.length));
      e.preventDefault();
      return;
    }
    if (e.key === 'Tab' && ui.listed) {
      if (by > 0 && ui.waits) { ui.wants = true; e.preventDefault(); return; }
      const was = ui.input.value;
      if (by > 0 && ui.shown.length) pick(ui, Math.max(0, ui.active), false);
      // nothing to put in: the key leaves the field, as everywhere
      if (ui.input.value !== was) e.preventDefault(); else closeList(ui);
      return;
    }
    if (by && ui.listed && ui.shown.length && ui.back < 0) { e.preventDefault(); move(ui, by); return; }
    if (e.key === 'Enter' && ui.listed && ui.active >= 0) { e.preventDefault(); pick(ui, ui.active, true); return; }
    // the commands typed before, as in the console of the game
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && past.length && (ui.back >= 0 || (!ui.input.value && e.key === 'ArrowUp'))) {
      e.preventDefault();
      ui.back = e.key === 'ArrowUp' ? Math.min(past.length - 1, ui.back + 1) : ui.back - 1;
      ui.input.value = ui.back < 0 ? '' : past[past.length - 1 - ui.back];
      ui.chosen = null;
      const back = ui.back;
      update(ui, true);
      closeList(ui);
      ui.back = back;
    }
  });
  document.addEventListener('pointerdown', e => {
    // the field keeps the focus while the list is used
    if (e.target.closest?.('.cmd-list')) return;
    document.querySelectorAll('form[data-cmds], form.in-window').forEach(form => { const ui = uis.get(form); if (ui && ui.listed && !form.contains(e.target)) closeList(ui); });
  });
  document.addEventListener('mousedown', e => { if (e.target.closest?.('.cmd-list')) e.preventDefault(); });
  document.addEventListener('click', e => {
    const option = e.target.closest?.('.cmd-list [role=option]');
    if (option) {
      const ui = uis.get(option.closest('form'));
      (ui.words.length ? clickWord : pick)(ui, Number(option.dataset.n), true);
      return;
    }
    const button = e.target.closest?.('.cmd-open');
    if (!button || e.ctrlKey || e.metaKey || e.shiftKey) return;
    e.preventDefault();
    const own = button.closest('[data-own]');
    if (own) { const item = items.find(i => i.id === own.dataset.own); if (item) open(item, button); return; }
    const line = Number(button.closest('[data-cmd]')?.dataset.cmd), sid = Number(button.closest('[data-live-chat]')?.dataset.sid);
    if (line && sid) load(sid, line).then(item => open(item, button), error => toast(error.said || W.gone, true, button));
  });
  // the lines of a chat were drawn again (app.js, live-map.js), or a whole card came (its field and its layout are new)
  document.addEventListener('zs-chat-drawn', () => { start(); draw(); });
  function start() {
    document.querySelectorAll('[data-chat-layout]').forEach(chatLayout);
    document.querySelectorAll('form[data-cmds]').forEach(setup);
  }
  restore();
  start();
  draw();
  // an answer without the window (p=webcmd&line=): its colours
  document.querySelectorAll('.cmd-lines [data-c]').forEach(li => { if (/^[0-9a-f]{6}$/.test(li.dataset.c)) li.style.color = '#' + li.dataset.c; });
})();
