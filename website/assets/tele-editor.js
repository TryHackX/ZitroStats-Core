// the editor of the teleports and launch pads of a climb map. The button of the map page
// (lib/tele.php tele_map_button) imports this module through app.js; it works in the page's viewer (box.zsViewer: its
// camera, its drawing and the map's walls) and keeps a set of its own, which the viewer draws instead of the published
// one. The site checks every set again (lib/tele.php tele_clean); the checks here only show the problems at once.
const G = window.ZsTele;
// the order the letters are given in: P last, as a two-way P would be named P1 and P2 like the first two pads
const LETTERS = 'ABCDEFGHIJKLMNOQRSTUVWXYZP';
const COLORS = ['#e4572e', '#17bebb', '#ffc914', '#76b041', '#9b5de5', '#f15bb5', '#00bbf9', '#fb8500', '#c0c0c0', '#ff595e', '#8ac926', '#4361ee'];
// the names of the palette's colours (labels col_<name>)
const COLOR_NAMES = ['red', 'teal', 'yellow', 'green', 'purple', 'pink', 'sky', 'orange', 'silver', 'coral', 'lime', 'blue'];
// the kinds of polygons a soldier passes (PolyMap: only bullets, none, the teams' bullets and walls, the flaggers')
const PASS = new Set([1, 3, 10, 11, 12, 13, 14, 15, 16, 17, 24, 25]);
const MARGIN = 512;
const UNDO_STEPS = 100;
// the steps of the grid; the grid and the magnet stay as they were left (kept in the browser)
const GRIDS = [0, 1, 4, 8, 16], PREFS = 'zs-tele-prefs';

const r1 = (n) => Math.round(n * 10) / 10;
const clamp = (n, lo, hi) => Math.min(hi, Math.max(lo, n));
const copy = (o) => JSON.parse(JSON.stringify(o));

function node(tag, attrs, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') e.className = v;
    else if (k === 'text') e.textContent = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else e.setAttribute(k, v === true ? '' : String(v));
  }
  for (const kid of kids.flat()) if (kid !== null && kid !== undefined && kid !== false) e.append(kid);
  return e;
}
const icon = (name) => node('i', {class: 'fa-solid fa-' + name, 'aria-hidden': 'true'});
// the shapes of the toolbar as small drawings (the icon font has no rectangle)
function shapeIcon(kind) {
  const ns = 'http://www.w3.org/2000/svg', svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('viewBox', '0 0 20 20');
  svg.setAttribute('aria-hidden', 'true');
  const add = (tag, attrs) => {
    const e = document.createElementNS(ns, tag);
    for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, String(v));
    svg.append(e);
  };
  if (kind === 'circle') add('circle', {cx: 10, cy: 10, r: 7});
  else if (kind === 'square') add('rect', {x: 3, y: 3, width: 14, height: 14, rx: 1});
  else if (kind === 'rect') add('rect', {x: 1.5, y: 5.5, width: 17, height: 9, rx: 1});
  else add('polygon', {points: '10,2.5 17.5,8 14.5,17 5.5,17 2.5,8'});
  return svg;
}
// hh:mm of a time (with its day when it is not today)
function clock(t) {
  const d = new Date(t), p = (n) => String(n).padStart(2, '0'), hm = p(d.getHours()) + ':' + p(d.getMinutes());
  return d.toDateString() === new Date().toDateString() ? hm : d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + hm;
}

export function startTeleEditor(button, box) {
  if (box.zsTeleEditor) { box.zsTeleEditor.focus(); return; }
  const v = box.zsViewer;
  if (!v || !G) throw new Error('the viewer of the map is not there');
  const L = JSON.parse(button.dataset.teleLabels || '{}');
  const f = (key, ...args) => G.format(L[key] || key, ...args);
  const num = (n) => G.num(n);
  const api = button.dataset.teleApi, csrf = button.dataset.csrf, map = button.dataset.teleMap, admin = button.dataset.teleRole === 'admin';
  // the request an admin came from: its proposal is opened instead of the published version
  const request = admin ? +(button.dataset.teleRequest || 0) : 0;
  const coarse = matchMedia('(pointer: coarse)').matches, HANDLE = coarse ? 14 : 6;
  // work: what the set on the screen belongs to - the draft it is kept in, the proposal it came from (from) with its
  // request, the revision of the map it was drawn on, the set as it was last saved or loaded, and the copy of the browser
  // it came back from. proposal: the words of a request that did not go yet; other: the time of the own work left on this map
  const st = {set: {v: 2, tunnels: [], pads: []}, work: {draftId: 0, from: 0, request: 0, geo: '', saved: '', restored: null}, sel: null,
    vertex: -1, undo: [], redo: [], grid: 1, magnet: true, info: null, basedOn: 0, origin: 0, proposal: null, other: 0, drag: null, click: null,
    checks: {err: [], warn: [], info: []}, busy: false, shape: 'square', ready: false, failed: false, closed: false};
  const overview = box.closest('.map-overview') || box.parentElement;
  const media = box.closest('.map-media') || box;
  // the viewer's full screen (replay.js toggleFull): the panel goes into it while it lasts
  const full = v.fullTarget || box;

  // ---------------- the panel: the title, the tools and the message stay at its top ----------------
  const msg = node('p', {class: 'tele-msg', role: 'status', 'aria-live': 'polite'});
  const status = node('div', {class: 'tele-status'});
  const shapeBtns = ['square', 'circle', 'rect', 'poly'].map((k) => node('button', {type: 'button', class: 'tele-icon', 'data-shape': k,
    title: L['sh_' + k], 'aria-label': L['sh_' + k], 'aria-pressed': k === st.shape ? 'true' : 'false', onclick: () => pickShape(k)}, shapeIcon(k)));
  try {
    const kept = JSON.parse(localStorage.getItem(PREFS) || 'null') || {};
    if (GRIDS.includes(kept.grid)) st.grid = kept.grid;
    st.magnet = kept.magnet !== false;
  } catch (e) { /* no storage */ }
  function keepPrefs() {
    try { localStorage.setItem(PREFS, JSON.stringify({grid: st.grid, magnet: st.magnet})); } catch (e) { /* no room or no storage */ }
  }
  const gridSel = node('select', {'aria-label': L.grid, onchange: () => { st.grid = +gridSel.value; keepPrefs(); }},
    GRIDS.map((g) => node('option', {value: g, text: g ? g + ' px' : L.grid_off})));
  gridSel.value = String(st.grid);
  const magnetBtn = node('button', {type: 'button', class: 'tele-icon', 'data-tele-magnet': true, title: L.magnet, 'aria-label': L.magnet,
    'aria-pressed': String(st.magnet), onclick: () => {
      st.magnet = !st.magnet;
      magnetBtn.setAttribute('aria-pressed', String(st.magnet));
      keepPrefs();
    }}, icon('magnet'));
  const undoBtn = node('button', {type: 'button', class: 'tele-icon', 'data-tele-undo': true, title: L.undo + ' (Ctrl+Z)', 'aria-label': L.undo,
    onclick: () => undo()}, icon('rotate-left'));
  const redoBtn = node('button', {type: 'button', class: 'tele-icon', 'data-tele-redo': true, title: L.redo + ' (Ctrl+Y)', 'aria-label': L.redo,
    onclick: () => redo()}, icon('rotate-right'));
  const foldBtn = node('button', {type: 'button', class: 'tele-icon tele-fold', hidden: true, title: L.fold, 'aria-label': L.fold, 'aria-expanded': 'true',
    onclick: () => fold(!panel.classList.contains('folded'))}, icon('angles-right'));
  const adders = [['tunnel', L.add_tunnel, L.add_tunnel_short, () => addTunnel()], ['pad', L.add_pad, L.add_pad_short, () => addPad()],
    ['boost', L.add_boost, L.add_boost_short, () => addPad(true)]].map(([kind, title, text, add]) =>
    node('button', {type: 'button', class: 'small', 'data-tele-add': kind, title, onclick: add}, '+ ' + text));
  const list = node('ul', {class: 'tele-list'});
  const fields = node('div', {class: 'tele-fields'});
  const checks = node('div', {class: 'tele-checks'});
  const actions = node('div', {class: 'tele-actions'});
  const history = node('ul', {class: 'tele-versions'});
  const panel = node('aside', {class: 'card tele-panel', 'aria-label': L.title, tabindex: -1},
    node('div', {class: 'tele-top'},
      node('div', {class: 'tele-head'}, foldBtn, node('h2', {text: L.title}),
        node('button', {type: 'button', class: 'tele-icon tele-close', title: L.close, 'aria-label': L.close, onclick: () => close()}, icon('xmark'))),
      node('div', {class: 'tele-tools'},
        node('div', {class: 'tele-add'}, adders),
        node('div', {class: 'tele-shapes', role: 'group', 'aria-label': L.shape_new}, node('span', {class: 'dim', text: L.shape_new}), shapeBtns),
        node('div', {class: 'tele-row'}, node('span', {class: 'tele-undo'}, undoBtn, redoBtn),
          node('span', {class: 'tele-snap'}, magnetBtn, node('label', {class: 'tele-grid'}, node('span', {text: L.grid}), gridSel)))),
      msg),
    status, node('h3', {text: L.objects}), list, fields, checks, actions,
    node('details', {class: 'tele-history'}, node('summary', {text: L.history}), history),
    node('p', {class: 'small dim tele-help', text: L.help + (admin ? '' : ' ' + (L.limitsLine || ''))}));
  media.after(panel);
  overview.classList.add('tele-editing');
  function pickShape(k) {
    st.shape = k;
    for (const b of shapeBtns) b.setAttribute('aria-pressed', b.dataset.shape === k ? 'true' : 'false');
  }

  const editor = {
    get set() { return st.set; },
    draw: (ctx, z) => draw(ctx, z),
    focus: () => panel.scrollIntoView({block: 'nearest'}),
  };
  box.zsTeleEditor = editor;
  v.teleEditor = editor;
  if (v.setFollow) v.setFollow(false);
  if (v.playing) v.toggle();
  // the viewer is larger now (or smaller, the panel beside the map in the full screen): it measures itself again
  const relayout = () => requestAnimationFrame(() => { v.W = 0; if (v.resize) v.resize(); v.invalidate(); });
  relayout();

  // ---------------- the full screen: the same panel at the right of the map, folded to a strip on request ----------------
  const inFull = () => (document.fullscreenElement || document.webkitFullscreenElement) === full || full.classList.contains('rp-pseudo-full');
  function syncFull() {
    const on = inFull();
    if (st.closed || on === (panel.parentNode === full)) return;
    if (on) full.append(panel);
    else media.after(panel);
    full.classList.toggle('tele-full', on);
    if (!on) fold(false);
    foldBtn.hidden = !on;
    relayout();
  }
  function fold(on) {
    panel.classList.toggle('folded', on);
    full.classList.toggle('tele-folded', on);
    foldBtn.setAttribute('aria-expanded', String(!on));
    foldBtn.setAttribute('aria-label', on ? L.unfold : L.fold);
    foldBtn.title = on ? L.unfold : L.fold;
    foldBtn.firstChild.className = 'fa-solid fa-angles-' + (on ? 'left' : 'right');
    relayout();
  }
  const fullWatch = new MutationObserver(syncFull);
  fullWatch.observe(full, {attributes: true, attributeFilter: ['class']});
  document.addEventListener('fullscreenchange', syncFull);
  document.addEventListener('webkitfullscreenchange', syncFull);

  // ---------------- the copy in the browser: the work survives a reload (another language) ----------------
  // the page of a request has a copy of its own, so the work somebody left on this map stays under the key of the map
  const MAPKEY = button.dataset.teleKey || '', KEY = MAPKEY && request ? MAPKEY + '#' + request : MAPKEY, MAX = +(button.dataset.teleMax || 65536);
  let keepTimer = 0;
  function readCopy(key) {
    try {
      const j = key ? JSON.parse(localStorage.getItem(key) || 'null') : null;
      return j && j.v === 1 ? j : null;
    } catch (e) {
      return null;
    }
  }
  // the set only while it differs from the one last saved, published or loaded; the mark "open" always
  function keepNow() {
    clearTimeout(keepTimer);
    keepTimer = 0;
    if (!KEY || !st.ready || st.closed) return;
    const w = st.work, o = {v: 1, open: true, time: Date.now(), dirty: dirty(), draftId: w.draftId, basedOn: st.origin, from: w.from, request: w.request,
      sel: st.sel, geo: w.geo};
    if (o.dirty) o.set = st.set;
    if (st.proposal) o.proposal = st.proposal;
    try {
      const text = JSON.stringify(o);
      if (text.length <= MAX) localStorage.setItem(KEY, text);
    } catch (e) { /* no room or no storage: the work stays on the page */ }
  }
  function keep() {
    if (!KEY || !st.ready || st.closed) return;
    clearTimeout(keepTimer);
    keepTimer = setTimeout(keepNow, 300);
  }
  addEventListener('pagehide', keepNow);

  // ---------------- the set ----------------
  const tunnel = (i) => st.set.tunnels[i];
  const pad = (i) => st.set.pads[i];
  const selObj = () => !st.sel ? null : st.sel.kind === 't' ? tunnel(st.sel.i) : pad(st.sel.i);
  const selShape = () => {
    const o = selObj();
    if (!o) return null;
    return st.sel.kind === 'p' ? o.shape : (st.sel.part === 'in2' || st.sel.part === 'out2') ? o.in2 : o.in;
  };
  const viewSize = () => clamp(Math.round((v.W || 600) / v.cam.z / 6), 16, 512);
  const snap = (n, free) => (st.grid > 0 && !free ? Math.round(n / st.grid) * st.grid : r1(n));

  function newShape(type, cx, cy, size) {
    if (type === 'circle') return {type: 'circle', x: snap(cx), y: snap(cy), r: Math.max(8, Math.round(size / 2))};
    if (type === 'square' || type === 'rect') {
      const w = Math.max(8, size), h = type === 'square' ? w : Math.max(8, Math.round(size / 2));
      return {type: 'rect', x: snap(cx - w / 2), y: snap(cy - h / 2), w, h, square: type === 'square'};
    }
    const r = size / 2;
    return {type: 'poly', pts: [[snap(cx - r), snap(cy + r * 0.6)], [snap(cx + r), snap(cy + r * 0.6)], [snap(cx), snap(cy - r)]]};
  }
  function shapeType(s) { return s.type === 'rect' ? (s.square ? 'square' : 'rect') : s.type; }
  function shapeSize(s) {
    const b = s.type === 'rect' ? [0, 0, s.w, s.h] : G.box(s);
    return Math.max(16, Math.round(Math.max(b[2] - b[0], b[3] - b[1])));
  }
  // a rectangle turned to a degrees; a straight one has no a
  function turnRect(s, a) {
    a = r1(((a % 360) + 360) % 360) % 360;
    if (a) s.a = a; else delete s.a;
  }
  function moveShape(s, dx, dy) {
    if (s.type === 'poly') s.pts = s.pts.map((p) => [r1(p[0] + dx), r1(p[1] + dy)]);
    else { s.x = r1(s.x + dx); s.y = r1(s.y + dy); }
  }
  function scaleShape(s, k) {
    const c = G.centre(s);
    if (s.type === 'circle') s.r = clamp(Math.round(s.r * k), 8, 1024);
    else if (s.type === 'rect') {
      const w = clamp(Math.round(s.w * k), 8, 4096), h = s.square ? w : clamp(Math.round(s.h * k), 8, 4096);
      s.x = r1(c.x - w / 2); s.y = r1(c.y - h / 2); s.w = w; s.h = h;
    } else s.pts = s.pts.map((p) => [r1(c.x + (p[0] - c.x) * k), r1(c.y + (p[1] - c.y) * k)]);
  }

  // a step holds the set, and its work by reference: what was saved, published or rejected since counts for it too
  const step = () => ({set: JSON.stringify(st.set), work: st.work});
  // what the last change was and when: a key held down and the wheel make one step of undo, not one for every move
  let same = '', sameAt = 0;
  function snapshot() {
    same = '';
    st.undo.push(step());
    if (st.undo.length > UNDO_STEPS) st.undo.shift();
    st.redo = [];
  }
  function undo(from = st.undo, to = st.redo) {
    if (!from.length) return;
    same = '';
    to.push(step());
    const s = from.pop();
    st.set = JSON.parse(s.set);
    st.work = s.work;
    after(true);
    renderStatus();
  }
  function redo() { undo(st.redo, st.undo); }
  // $kind: the changes of one kind that follow each other within half a second are one step
  function openStep(kind) {
    const now = performance.now();
    if (!kind || kind !== same || now - sameAt > 500) snapshot();
    same = kind;
    sameAt = now;
  }
  function change(fn, kind = '') {
    openStep(kind);
    fn();
    after(true);
  }
  // the panel and the map after a change (fields: the fields are made again)
  function after(remakeFields) {
    if (st.sel && !selObj()) st.sel = null;
    // a step back may take the other end of a tunnel away, or a corner: the selection holds what there is
    if (st.sel && st.sel.kind === 't' && !selObj().in2) st.sel.part = st.sel.part.replace('2', '');
    const s = selShape();
    if (!s || s.type !== 'poly' || st.vertex >= s.pts.length) st.vertex = -1;
    st.checks = check();
    renderList();
    if (remakeFields) renderFields();
    renderChecks();
    renderActions();
    undoBtn.disabled = !st.undo.length;
    redoBtn.disabled = !st.redo.length;
    v.invalidate();
    keep();
  }

  // the steps to each side of its place that are tried for a new object, the nearest first
  const PLACES = [0, 1, -1, 2, -2];
  // How far to move an object so that it touches no other one, no exit lies in an entry and all of it stays on the map: the
  // first free place of 25 (from the place first on), null when there is none.
  function freeSpot(o, first) {
    const shapes = [o.in, o.in2, o.shape].filter(Boolean), exits = [o.out, o.out2].filter(Boolean), b = mapBounds();
    const size = Math.max(...shapes.map(shapeSize)) + 8, d = st.grid > 0 ? Math.ceil(size / st.grid) * st.grid : size;
    const taken = [...st.set.tunnels.flatMap((t) => [t.in, t.in2]), ...st.set.pads.map((p) => p.shape)].filter(Boolean);
    const lands = st.set.tunnels.flatMap((t) => [t.out, t.out2]).filter(Boolean);
    for (let n = first; n < 25; n++) {
      const dx = PLACES[n % 5] * d, dy = PLACES[Math.floor(n / 5)] * d;
      const moved = shapes.map((s) => { const m = copy(s); moveShape(m, dx, dy); return m; });
      if (moved.some((m) => outside(b, G.box(m)) || taken.some((s) => G.shapesMeet(m, s)) || lands.some((p) => G.inside(m, p.x, p.y)))) continue;
      if (exits.some((p) => outside(b, [p.x + dx, p.y + dy, p.x + dx, p.y + dy]) || taken.some((s) => G.inside(s, p.x + dx, p.y + dy)))) continue;
      return [dx, dy];
    }
    return null;
  }
  // the object to its free place; without one it stays (a copy: beside its original)
  function place(o, first) {
    const d = first ? shapeSize(o.in || o.shape) : 0, [dx, dy] = freeSpot(o, first) || [d, d];
    for (const s of [o.in, o.in2, o.shape]) if (s) moveShape(s, dx, dy);
    for (const p of [o.out, o.out2]) if (p) { p.x = r1(p.x + dx); p.y = r1(p.y + dy); }
  }

  function addTunnel() {
    const used = new Set(st.set.tunnels.map((t) => t.id));
    const id = [...LETTERS].find((c) => !used.has(c));
    if (!id) { say(L.e_count); return; }
    const size = viewSize(), x = v.cam.x, y = v.cam.y;
    change(() => {
      const t = {id, color: COLORS[st.set.tunnels.length % COLORS.length], way: 1, trigger: 'auto', flag: 'any', k: 1, arm: 1,
        in: newShape(st.shape, x, y, size), out: {x: snap(x + size * 1.5), y: snap(y)}};
      place(t, 0);
      st.set.tunnels.push(t);
      st.set.tunnels.sort((a, b) => LETTERS.indexOf(a.id) - LETTERS.indexOf(b.id));
      st.sel = {kind: 't', i: st.set.tunnels.findIndex((t) => t.id === id), part: 'in'};
    });
  }
  // a launch pad, or a boost zone: a pad of the mode boost, which multiplies the whole speed
  function addPad(boost) {
    const used = new Set(st.set.pads.map((p) => p.id));
    let n = 1;
    while (n <= 26 && used.has('P' + n)) n++;
    if (n > 26) { say(L.e_count); return; }
    const size = viewSize();
    change(() => {
      const pad = {id: 'P' + n, color: COLORS[(st.set.pads.length + 6) % COLORS.length], trigger: 'auto', flag: 'any', mode: 'set', angle: 90,
        power: 6, arm: 1, shape: newShape(st.shape, v.cam.x, v.cam.y, size)};
      if (boost) {
        Object.assign(pad, {mode: 'boost', kx: 1.5, ky: 1.5});
        delete pad.power;
        delete pad.angle;
      }
      place(pad, 0);
      st.set.pads.push(pad);
      st.set.pads.sort((a, b) => +a.id.slice(1) - +b.id.slice(1));
      st.sel = {kind: 'p', i: st.set.pads.findIndex((p) => p.id === 'P' + n), part: 'shape'};
    });
  }
  function setWay(t, two) {
    if (two) {
      const size = shapeSize(t.in), c = G.centre(t.in);
      t.way = 2;
      t.in2 = newShape(shapeType(t.in), t.out.x, t.out.y, size);
      if (t.in.a) t.in2.a = t.in.a;
      t.out2 = {x: snap(c.x - size * 1.5), y: snap(c.y)};
    } else {
      t.way = 1;
      delete t.in2;
      delete t.out2;
    }
  }
  function duplicate() {
    const o = selObj();
    if (!o) return;
    if (st.sel.kind === 't') {
      const used = new Set(st.set.tunnels.map((t) => t.id)), id = [...LETTERS].find((c) => !used.has(c));
      if (!id) { say(L.e_count); return; }
      change(() => {
        const t = copy(o);
        t.id = id;
        t.color = COLORS[st.set.tunnels.length % COLORS.length];
        place(t, 1);
        st.set.tunnels.push(t);
        st.set.tunnels.sort((a, b) => LETTERS.indexOf(a.id) - LETTERS.indexOf(b.id));
        st.sel = {kind: 't', i: st.set.tunnels.indexOf(t), part: 'in'};
      });
    } else {
      const used = new Set(st.set.pads.map((p) => p.id));
      let n = 1;
      while (n <= 26 && used.has('P' + n)) n++;
      if (n > 26) { say(L.e_count); return; }
      change(() => {
        const p = copy(o);
        p.id = 'P' + n;
        place(p, 1);
        st.set.pads.push(p);
        st.set.pads.sort((a, b) => +a.id.slice(1) - +b.id.slice(1));
        st.sel = {kind: 'p', i: st.set.pads.indexOf(p), part: 'shape'};
      });
    }
  }
  async function removeSel() {
    const o = selObj();
    if (!o) return;
    if (!(await ask(f('delete_q', o.id), L.delete))) return;
    change(() => {
      (st.sel.kind === 't' ? st.set.tunnels : st.set.pads).splice(st.sel.i, 1);
      st.sel = null;
    });
  }

  // ---------------- the checks (as lib/tele.php; walls and exits in other objects only warn) ----------------
  const mapPolys = () => (v.pms && v.pms.polys) || v.flatPolys || [];
  const wallPolys = () => mapPolys().filter((p) => !PASS.has(p.t) && p.v && p.v.length === 3);
  function inWall(walls, x, y) {
    for (const p of walls) {
      const [a, b, c] = p.v;
      const d1 = (x - b.x) * (a.y - b.y) - (a.x - b.x) * (y - b.y), d2 = (x - c.x) * (b.y - c.y) - (b.x - c.x) * (y - c.y),
        d3 = (x - a.x) * (c.y - a.y) - (c.x - a.x) * (y - a.y);
      if (!((d1 < 0 || d2 < 0 || d3 < 0) && (d1 > 0 || d2 > 0 || d3 > 0))) return true;
    }
    return false;
  }
  function mapBounds() {
    const polys = v.pms && v.pms.polys;
    if (polys && polys.length) {
      const b = [Infinity, Infinity, -Infinity, -Infinity];
      for (const p of polys) {
        if (p.t === 24 || p.t === 25) continue;
        for (const q of p.v) {
          if (Math.abs(q.x) > 1e6 || Math.abs(q.y) > 1e6) continue;
          b[0] = Math.min(b[0], q.x); b[1] = Math.min(b[1], q.y); b[2] = Math.max(b[2], q.x); b[3] = Math.max(b[3], q.y);
        }
      }
      if (isFinite(b[0])) return b;
    }
    return v.bounds ? [v.bounds.x0, v.bounds.y0, v.bounds.x1, v.bounds.y1] : null;
  }
  // whether the box q lies too far from the map (b: its bounds, null when they are not known)
  const outside = (b, q) => !!b && (q[0] < b[0] - MARGIN || q[1] < b[1] - MARGIN || q[2] > b[2] + MARGIN || q[3] > b[3] + MARGIN);
  function check() {
    const err = [], warn = [], info = [], shapes = [], exits = [];
    const {tunnels, pads} = st.set;
    if (tunnels.length > 26 || pads.length > 26) err.push(L.e_count);
    for (const t of tunnels) {
      const two = t.way === 2;
      if (two && t.id === 'P') err.push(L.e_p_two);
      shapes.push([t.id + (two ? '1' : ''), t.in, t]);
      exits.push([t.id + (two ? '1' : ''), t.out, t, 'in2']);
      if (two) { shapes.push([t.id + '2', t.in2, t]); exits.push([t.id + '2', t.out2, t, 'in']); }
    }
    for (const p of pads) shapes.push([p.id, p.shape, p]);
    for (const [name, s] of shapes) {
      if (s.type === 'poly' && (s.pts.length < 3 || s.pts.length > 32 || Math.abs(G.polyArea(s.pts)) < 1 || !G.polySimple(s.pts))) err.push(f('e_poly', name));
    }
    for (let i = 0; i < shapes.length; i++) {
      for (let j = i + 1; j < shapes.length; j++) if (G.shapesMeet(shapes[i][1], shapes[j][1])) err.push(f('e_meet', shapes[i][0], shapes[j][0]));
    }
    const b = mapBounds();
    for (const [name, s] of shapes) if (outside(b, G.box(s))) err.push(f('e_outside', name));
    for (const [name, p] of exits) if (outside(b, [p.x, p.y, p.x, p.y])) err.push(f('e_outside', name + ':OUT'));
    // the game looks at a soldier's place once a tick, and he makes up to 11 px on an axis in one
    for (const [name, s, o] of shapes) {
      const q = G.box(s);
      if ((o.trigger || 'auto') === 'auto' && Math.min(q[2] - q[0], q[3] - q[1]) < 12) warn.push(f('w_thin', name));
    }
    const walls = wallPolys();
    for (const [name, p, t, own] of exits) {
      if (walls.length && inWall(walls, p.x, p.y)) warn.push(f('w_wall', name));
      // an object somebody lands in waits, by itself or with the key, until they left it and its protection passed: no
      // chain of two objects works (the own other end is meant to be landed in)
      for (const [other, s, o] of shapes) {
        if (o === t && (t[own] === s)) continue;
        if (o === t && s === (own === 'in2' ? t.in : t.in2)) continue;
        if (G.inside(s, p.x, p.y)) warn.push(f('w_loop', name, other));
      }
    }
    if (walls.length) {
      for (const p of pads) {
        if (p.mode === 'boost') continue;
        const c = G.centre(p.shape), a = p.angle * Math.PI / 180, dx = Math.cos(a), dy = -Math.sin(a);
        let d = 0;
        while (d < 4096 && G.inside(p.shape, c.x + dx * d, c.y + dy * d)) d += 2;
        for (let k = 4; k <= 32; k += 4) if (inWall(walls, c.x + dx * (d + k), c.y + dy * (d + k))) { warn.push(f('w_pad_wall', p.id)); break; }
      }
    }
    for (const [name, s] of shapes) {
      if (s.type !== 'poly' || s.pts.length < 3) continue;
      let a = 0, cx = 0, cy = 0;
      for (let i = 0, j = s.pts.length - 1; i < s.pts.length; j = i++) {
        const k = s.pts[j][0] * s.pts[i][1] - s.pts[i][0] * s.pts[j][1];
        a += k; cx += (s.pts[j][0] + s.pts[i][0]) * k; cy += (s.pts[j][1] + s.pts[i][1]) * k;
      }
      if (Math.abs(a) > 1e-9 && !G.polyInside(s.pts, cx / (3 * a), cy / (3 * a))) info.push(f('i_centroid', name));
    }
    return {err, warn, info};
  }

  // ---------------- the panel's parts ----------------
  function say(text, bad) {
    msg.textContent = text || '';
    msg.classList.toggle('bad', !!bad);
  }
  // the ways of a boost's parts as arrows (" ←↑"), nothing when both parts work both ways
  const boostWays = (o) => { const w = ({left: '←', right: '→'}[o.dx] || '') + ({up: '↑', down: '↓'}[o.dy] || ''); return w ? ' ' + w : ''; };

  // a card of the list in two lines: the colour, the name, → (one way), ⇄ (both ways) or ↗ (a pad) and its value
  // ("×1,5", "125° 11,0"), the key and the flag when they are not the default; below it the places and the protection
  function card(kind, o) {
    const xy = (p) => Math.round(p.x) + ',' + Math.round(p.y), at = (s) => xy(G.centre(s));
    let sign, value, where;
    if (kind === 'p' && o.mode === 'boost') {
      // a boost zone has no way, only its multipliers ("×1,5", "×1,5/×1,2")
      sign = '»';
      value = '×' + num(o.kx) + (o.ky !== o.kx ? '/×' + num(o.ky) : '') + boostWays(o);
      where = at(o.shape);
    } else if (kind === 'p') {
      sign = '↗';
      value = o.angle + '° ' + (o.mode === 'mul' ? '×' + num(o.k) : num(o.power));
      where = at(o.shape);
    } else {
      sign = o.way === 2 ? '⇄' : '→';
      value = '×' + num(o.k);
      where = o.way === 2 ? 'IN ' + at(o.in) + ' ⇄ IN ' + at(o.in2) : 'IN ' + at(o.in) + ' → OUT ' + xy(o.out);
    }
    const extra = [o.trigger === 'key' ? L.tip_key : '', o.flag === 'noflag' ? L.flag_noflag : o.flag === 'flag' ? L.flag_flag : ''].filter(Boolean).join(' · ');
    const line2 = where + ' · ' + f('tip_arm', num(o.arm));
    const swatch = node('span', {class: 'tele-swatch'});
    swatch.style.backgroundColor = o.color;
    return [node('span', {class: 'tele-card-1'}, swatch, node('strong', {text: o.id}), node('span', {class: 'tele-sign', text: sign}),
      node('span', {text: value}), extra ? node('span', {class: 'dim tele-extra', text: extra}) : null),
    node('span', {class: 'tele-card-2 dim', title: line2, text: line2})];
  }
  // The buttons of the list are made again at every change: the one in the place of the button that had the focus gets it, so the
  // keys (Ctrl+Z) go on working; a list that got shorter gives it to the panel
  function renderList() {
    const at = [...list.querySelectorAll('button')].indexOf(document.activeElement);
    makeList();
    if (at >= 0) (list.querySelectorAll('button')[at] || panel).focus({preventScroll: true});
  }
  function makeList() {
    list.replaceChildren();
    const items = [...st.set.tunnels.map((o, i) => ['t', o, i]), ...st.set.pads.map((o, i) => ['p', o, i])];
    if (st.failed) list.append(node('li', {class: 'note bad small tele-failed'}, L.load_failed + ' ', node('button', {type: 'button', class: 'small', onclick: () => load()}, L.retry)));
    else if (!items.length) list.append(node('li', {class: 'dim', text: st.ready ? L.none : L.loading}));
    for (const [kind, o, i] of items) {
      const on = st.sel && st.sel.kind === kind && st.sel.i === i;
      list.append(node('li', {}, node('button', {type: 'button', class: 'tele-item' + (on ? ' on' : ''), 'aria-pressed': on ? 'true' : 'false',
        onclick: () => { select(kind, i, kind === 'p' ? 'shape' : 'in', true); }}, card(kind, o))));
    }
  }
  function select(kind, i, part, centre) {
    st.sel = kind ? {kind, i, part} : null;
    st.vertex = -1;
    same = '';
    if (centre && st.sel) {
      const s = selShape(), c = G.centre(s);
      v.cam.x = c.x;
      v.cam.y = c.y;
      v.fitted = false;
    }
    renderList();
    renderFields();
    v.invalidate();
    keep();
  }

  // a number field: its value goes through set(value) in one step of undo
  function numField(label, value, lo, hi, step, set) {
    const input = node('input', {type: 'number', min: lo, max: hi, step, value: String(value)});
    input.addEventListener('change', () => {
      const n = parseFloat(input.value.replace(',', '.'));
      if (!isFinite(n)) { input.value = String(value); return; }
      change(() => set(clamp(step >= 1 ? Math.round(n) : r1(n), lo, hi)));
    });
    return node('label', {class: 'tele-field'}, node('span', {text: label}), input);
  }
  // the hint of the pair of fields above it, across both columns
  const hint = (text) => node('small', {class: 'dim tele-hint', text});
  function choiceField(label, value, options, set) {
    const sel = node('select', {}, options.map(([k, text]) => node('option', {value: k, text})));
    sel.value = String(value);
    sel.addEventListener('change', () => set(sel.value));
    return node('label', {class: 'tele-field'}, node('span', {text: label}), sel);
  }
  // the angle: its number and its slider in one row
  function angleField(field, dial) {
    field.classList.add('tele-angle');
    field.append(dial);
    return field;
  }
  // the palette by name, a colour of one's own as "own (#hex)"; the picker beside it shows the colour
  function colorField(o) {
    const sel = node('select', {'aria-label': L.color}, COLORS.map((c, i) => node('option', {value: c, text: L['col_' + COLOR_NAMES[i]] || c})));
    const pick = node('input', {type: 'color', value: o.color, 'aria-label': L.color});
    if (COLORS.includes(o.color)) sel.value = o.color; else sel.prepend(node('option', {value: o.color, text: f('col_custom', o.color)})), sel.value = o.color;
    sel.addEventListener('change', () => change(() => { o.color = sel.value; }));
    pick.addEventListener('change', () => change(() => { o.color = pick.value.toLowerCase(); }));
    return node('div', {class: 'tele-field tele-color'}, node('span', {text: L.color}), sel, pick);
  }
  // title: the legend of the fields (none for a pad: its heading names it) and the name in the messages
  function shapeFields(title, s, legend = true) {
    const box = node('fieldset', {class: 'tele-shape'}, legend ? node('legend', {text: title}) : null);
    box.append(choiceField(L.shape, shapeType(s), ['circle', 'square', 'rect', 'poly'].map((k) => [k, L['sh_' + k]]), (k) => change(() => {
      // a polygon begins with the corners of the rectangle it was; a square and a rectangle keep their turn
      const c = G.centre(s), pts = G.pts(s), n = k === 'poly' && pts.length ? {type: 'poly', pts: pts.map((p) => p.map(r1))} : newShape(k, c.x, c.y, shapeSize(s));
      if (s.a && n.type === 'rect') n.a = s.a;
      for (const key of Object.keys(s)) delete s[key];
      Object.assign(s, n);
    })));
    if (s.type === 'circle') {
      box.append(numField(L.x, s.x, -1e6, 1e6, 0.1, (n) => { s.x = n; }), numField(L.y, s.y, -1e6, 1e6, 0.1, (n) => { s.y = n; }),
        numField(L.r, s.r, 8, 1024, 0.1, (n) => { s.r = n; }));
    } else if (s.type === 'rect') {
      box.append(numField(L.x, s.x, -1e6, 1e6, 0.1, (n) => { s.x = n; }), numField(L.y, s.y, -1e6, 1e6, 0.1, (n) => { s.y = n; }),
        numField(L.w, s.w, 8, 4096, 0.1, (n) => { s.w = n; if (s.square) s.h = n; }),
        numField(L.h, s.h, 8, 4096, 0.1, (n) => { s.h = n; if (s.square) s.w = n; }),
        numField(L.turn, s.a || 0, -360, 360, 0.1, (n) => turnRect(s, n)));
    } else {
      const area = node('textarea', {rows: Math.min(8, s.pts.length + 1), spellcheck: 'false'});
      area.value = s.pts.map((p) => num(p[0]).replace(',', '.') + ' ' + num(p[1]).replace(',', '.')).join('\n');
      area.addEventListener('change', () => {
        const pts = area.value.split(/\n+/).map((l) => l.trim().split(/[\s;]+/).map((x) => parseFloat(x.replace(',', '.')))).filter((p) => p.length === 2 && p.every(isFinite));
        if (pts.length < 3 || pts.length > 32) { say(f('e_poly', title), true); renderFields(); return; }
        change(() => { s.pts = pts.map((p) => [r1(p[0]), r1(p[1])]); });
      });
      box.append(node('label', {class: 'tele-field tele-pts'}, node('span', {text: L.pts}), area, hint(L.pts_hint)));
    }
    return box;
  }
  function pointFields(title, p) {
    return node('fieldset', {class: 'tele-shape tele-point'}, node('legend', {text: title}),
      numField(L.x, p.x, -1e6, 1e6, 0.1, (n) => { p.x = n; }), numField(L.y, p.y, -1e6, 1e6, 0.1, (n) => { p.y = n; }));
  }
  // the fields are made again after each change: the control that had the focus gets it back (the same place)
  function renderFields() {
    const controls = () => [...fields.querySelectorAll('input, select, textarea, button')];
    const had = controls().indexOf(document.activeElement);
    fields.replaceChildren();
    const o = selObj();
    if (o) fillFields(o);
    if (had >= 0) (controls()[had] || panel).focus({preventScroll: true});
  }
  // the short fields in pairs (two columns while the panel is wide enough, style.css): direction and speed (a pad: its
  // mode and its value), trigger and flag, protection and colour; a pair's hint below it
  function fillFields(o) {
    const common = [
      choiceField(L.trigger, o.trigger, [['auto', L.trig_auto], ['key', L.trig_key]], (k) => change(() => { o.trigger = k; })),
      choiceField(L.flag, o.flag, [['any', L.flag_any], ['noflag', L.flag_noflag], ['flag', L.flag_flag]], (k) => change(() => { o.flag = k; })),
      numField(L.arm, o.arm, 0, 5, 0.1, (n) => { o.arm = n; }), colorField(o), hint(L.arm_hint)];
    const buttons = node('div', {class: 'tele-buttons'}, node('button', {type: 'button', class: 'small', onclick: () => duplicate()}, L.duplicate),
      node('button', {type: 'button', class: 'small bad', onclick: () => removeSel()}, L.delete));
    if (st.sel.kind === 't') {
      fields.append(node('h3', {text: f('tunnel', o.id)}),
        choiceField(L.way, o.way, [['1', L.way1], ['2', L.way2]], async (k) => {
          if (k === '1' && o.way === 2 && !(await ask(L.way_off_q, L.way1))) { renderFields(); return; }
          change(() => setWay(o, k === '2'));
        }),
        numField(L.speed, o.k, 0, 4, 0.1, (n) => { o.k = n; }), hint(L.speed_hint), ...common,
        shapeFields(L.entry + (o.way === 2 ? ' (' + o.id + '1)' : ''), o.in), pointFields(L.exit + (o.way === 2 ? ' (' + o.id + '1)' : ''), o.out));
      if (o.way === 2) fields.append(shapeFields(L.entry2 + ' (' + o.id + '2)', o.in2), pointFields(L.exit2 + ' (' + o.id + '2)', o.out2));
    } else {
      // the angle as a slider too: its keys turn it by 1 degree, with Shift by 15 (the dial of the map for the mouse)
      const angle = numField(L.angle, o.angle, 0, 359, 1, (n) => { o.angle = n; });
      const dial = node('input', {type: 'range', min: 0, max: 359, step: 1, value: String(o.angle), 'aria-label': L.angle});
      let turning = false;
      dial.addEventListener('keydown', (e) => {
        const d = {ArrowRight: 1, ArrowUp: 1, ArrowLeft: -1, ArrowDown: -1}[e.key];
        if (!d || !e.shiftKey) return;
        e.preventDefault();
        change(() => { o.angle = ((Math.round(o.angle / 15) * 15 + d * 15) % 360 + 360) % 360; }, 'angle ' + o.id);
      });
      // a drag of the slider is one step of undo; the fields are made again at its end, or the slider would be lost under it
      dial.addEventListener('input', () => {
        if (!turning) { turning = true; openStep('angle ' + o.id); }
        o.angle = +dial.value;
        angle.querySelector('input').value = dial.value;
        renderList();
        v.invalidate();
      });
      dial.addEventListener('change', () => { turning = false; after(true); });
      fields.append(...[node('h3', {text: f(o.mode === 'boost' ? 'boost' : 'pad', o.id)}),
        choiceField(L.mode, o.mode, [['set', L.mode_set], ['mul', L.mode_mul], ['boost', L.mode_boost]], (k) => change(() => {
          o.mode = k;
          if (k === 'boost') {
            o.kx = o.kx === undefined ? 1.5 : o.kx;
            o.ky = o.ky === undefined ? o.kx : o.ky;
            delete o.k;
            delete o.power;
            delete o.angle;
            return;
          }
          if (o.angle === undefined) o.angle = 90;
          delete o.kx;
          delete o.ky;
          delete o.dx;
          delete o.dy;
          if (k === 'mul') { o.k = o.k === undefined ? 1.5 : o.k; delete o.power; } else { o.power = o.power === undefined ? 6 : o.power; delete o.k; }
        })),
        ...(o.mode === 'boost' ? [numField(L.boost_x, o.kx, 0, 4, 0.1, (n) => { o.kx = n; }), numField(L.boost_y, o.ky, 0, 4, 0.1, (n) => { o.ky = n; }),
          // each part may work one way only; "any" is not kept in the set
          choiceField(L.boost_dx, o.dx || 'any', [['any', L.dir_any], ['left', L.dir_left], ['right', L.dir_right]],
            (k) => change(() => { if (k === 'any') delete o.dx; else o.dx = k; })),
          choiceField(L.boost_dy, o.dy || 'any', [['any', L.dir_any], ['up', L.dir_up], ['down', L.dir_down]],
            (k) => change(() => { if (k === 'any') delete o.dy; else o.dy = k; })),
          hint(L.boost_hint)] : [
          o.mode === 'mul' ? numField(L.mul, o.k, 0, 4, 0.1, (n) => { o.k = n; }) : numField(L.power, o.power, 0.5, 11, 0.1, (n) => { o.power = n; }),
          o.mode === 'mul' ? hint(L.mul_hint) : null,
          angleField(angle, dial)]),
        ...common, shapeFields(o.id, o.shape, false)].filter(Boolean));
    }
    fields.append(buttons);
  }
  function renderChecks() {
    const {err, warn, info} = st.checks;
    checks.replaceChildren();
    if (err.length) checks.append(node('div', {class: 'note bad small'}, node('strong', {text: L.errors}), node('ul', {}, err.map((t) => node('li', {text: t})))));
    if (warn.length || info.length) {
      checks.append(node('div', {class: 'note warn small'}, node('strong', {text: L.warnings}),
        node('ul', {}, [...warn, ...info].map((t) => node('li', {text: t})))));
    }
  }
  // a proposal that still waits: only then it can be rejected (a step of undo may remember one decided since)
  const waits = (id) => id > 0 && !!st.info && st.info.versions.some((r) => r.id === id && r.state === 'proposed');
  // The newest saved draft, when it is not the one on the screen and nothing was published or sent after it.
  function savedDraft() {
    const newest = (rows) => rows.reduce((a, r) => (a && a.time >= r.time ? a : r), null);
    const all = st.info.versions, d = newest(all.filter((r) => r.canEdit)), sent = newest(all.filter((r) => r.state !== 'draft' && (r.mine || !r.request)));
    return d && d.id !== st.work.draftId && (!sent || d.time > sent.time) ? d : null;
  }
  function renderStatus() {
    status.replaceChildren();
    const i = st.info, w = st.work;
    if (!i) return;
    // the copy of the browser put back: when, a way to drop it, and a version published since
    const r = w.restored;
    if (r) {
      status.append(node('div', {class: 'note info small tele-restored'}, f('restored', clock(r.time)) + ' · ',
        node('button', {type: 'button', class: 'tele-link', onclick: () => discard()}, L.discard)));
      if (r.newer) status.append(node('p', {class: 'note warn small tele-newer', text: f('restored_newer', r.newer.id, r.newer.date)}));
    }
    if (st.other) status.append(node('p', {class: 'note info small tele-other-work', text: f('other_work', clock(st.other))}));
    const d = st.ready ? savedDraft() : null;
    if (d) {
      status.append(node('div', {class: 'note info small tele-draft'}, f('draft_waits', d.id, d.date, d.tunnels, d.pads) + ' ',
        node('button', {type: 'button', class: 'tele-link', onclick: () => loadVersion(d)}, L.load)));
    }
    status.append(node('p', {class: 'small', text: i.published ? f('published_n', i.published.id, i.published.date) : L.published_none}));
    if (i.game && i.game.text) status.append(node('p', {class: 'small tele-game ' + (i.game.class || ''), text: i.game.text}));
    if (w.geo && i.geo && w.geo !== i.geo) status.append(node('p', {class: 'note warn small tele-geo', text: L.geo_bar}));
    if (waits(w.from)) status.append(proposalNote());
  }
  // the proposals that wait: all of the map, or those of one request
  const proposals = (request) => ((st.info && st.info.versions) || []).filter((r) => r.state === 'proposed' && (request === undefined || r.request === request));
  // whose proposal is on the screen, what its author wrote, and the way to the other ones of the request
  function proposalNote() {
    const w = st.work, r = proposals().find((x) => x.id === w.from), mates = proposals(r.request), at = mates.indexOf(r);
    const box = node('div', {class: 'note info small tele-from'}, node('div', {text: f('from_proposal', w.request || w.from)}),
      node('div', {text: f('prop_by', r.by, r.date, r.tunnels, r.pads)}));
    if (r.note) box.append(node('div', {text: f('note_is', r.note)}));
    if (mates.length > 1) {
      box.append(node('div', {}, f('prop_nth', at + 1, mates.length) + ' ',
        node('button', {type: 'button', class: 'tele-link', onclick: () => loadVersion(mates[(at + 1) % mates.length])}, L.prop_next)));
    }
    return box;
  }
  // the game takes a decision within seconds: until it did the panel asks (every 5 s, two minutes at most)
  let gameTimer = 0, gameTries = 0;
  function watchGame() {
    clearTimeout(gameTimer);
    if (st.closed || !st.info || !st.info.game || !st.info.game.waiting || gameTries >= 24) return;
    gameTimer = setTimeout(async () => {
      gameTries++;
      const i = st.busy ? null : await get({op: 'state'}).catch(() => null);
      if (st.closed) return;
      if (i && i.game && !st.busy && i.game.text !== st.info.game.text) {
        st.info.game = i.game;
        renderStatus();
      }
      watchGame();
    }, 5000);
  }
  function renderActions() {
    actions.replaceChildren();
    for (const b of adders) b.disabled = !st.ready;
    const err = st.checks.err.length > 0, bad = err || st.busy || !st.ready, empty = !st.set.tunnels.length && !st.set.pads.length;
    // why a button cannot be used, under the buttons
    const why = !st.ready ? '' : err ? L.why_errors : !admin ? '' : empty ? L.why_empty : st.info.canPublish ? '' : L.why_server;
    const act = (text, off, does, kind = '') => node('button', {type: 'button', class: 'small' + kind, disabled: off, 'aria-describedby': off && why ? 'tele-why' : null, onclick: does}, text);
    actions.append(act(L.save, bad, () => save()));
    if (st.info && st.info.canPropose) actions.append(act(L.propose, bad, () => propose()));
    if (admin) {
      actions.append(act(L.publish, bad || empty || !st.info.canPublish, () => publish(), ' primary'));
      if (waits(st.work.from)) actions.append(act(L.reject, st.busy, () => reject(), ' bad'));
      if (st.info && st.info.published) actions.append(act(L.switch_off, st.busy, () => switchOff()));
    }
    if (why) actions.append(node('p', {class: 'small dim', id: 'tele-why', text: why}));
  }
  function renderHistory() {
    history.replaceChildren();
    for (const r of (st.info && st.info.versions) || []) {
      const li = node('li', {}, node('span', {class: 'badge ' + ({published: 'ok', proposed: 'info', rejected: 'bad', draft: 'warn'}[r.state] || ''), text: L['st_' + r.state] || r.state}),
        ' #' + r.id + ' · ' + r.date + ' · ' + f('by', r.by) + ' · ' + r.tunnels + ' / ' + r.pads + ' ',
        node('button', {type: 'button', class: 'small', onclick: () => loadVersion(r)}, L.load));
      if (r.canEdit) li.append(' ', node('button', {type: 'button', class: 'small bad', onclick: () => deleteDraft(r)}, L.del_draft));
      if (r.note) li.append(node('div', {class: 'small dim', text: f('note_is', r.note)}));
      if (r.reason) li.append(node('div', {class: 'small dim', text: f('reason_is', r.reason)}));
      history.append(li);
    }
  }

  // ---------------- the server ----------------
  // the answer of the website; a refusal is an error with its words and its status
  async function call(url, options) {
    const r = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin', ...options}).catch(() => { throw new Error(L.failed); });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw Object.assign(new Error(j.error || L.failed), {status: r.status});
    return j;
  }
  function get(params) {
    const u = new URL(api, document.baseURI);
    for (const [k, val] of Object.entries(params)) u.searchParams.set(k, String(val));
    return call(u);
  }
  function post(op, extra) {
    const body = new FormData();
    body.set('csrf', csrf);
    body.set('op', op);
    body.set('map', map);
    for (const [k, val] of Object.entries(extra || {})) body.set(k, String(val));
    return call(api, {method: 'POST', body});
  }
  async function run(work) {
    if (st.busy) return;
    // the buttons are off meanwhile and made again: the one that was pressed gets the focus back at the end
    const pressed = actions.contains(document.activeElement) ? document.activeElement.textContent : '';
    st.busy = true;
    renderActions();
    say(L.busy);
    try {
      say(await work());
    } catch (e) {
      say(e.message || L.failed, true);
    } finally {
      st.busy = false;
      renderActions();
      if (pressed && document.activeElement === document.body) {
        const again = [...actions.querySelectorAll('button')].find((b) => b.textContent === pressed && !b.disabled);
        (again || panel).focus({preventScroll: true});
      }
    }
  }
  const data = () => JSON.stringify({v: 2, tunnels: st.set.tunnels, pads: st.set.pads});
  const dirty = () => st.work.saved !== data();
  async function refresh() {
    st.info = await get({op: 'state'});
    renderStatus();
    renderHistory();
    renderActions();
    gameTries = 0;
    watchGame();
  }
  // the map under the editor shows what is published now, also after the editor closed
  function showPublished() {
    const d = st.info.published && st.info.published.data;
    v.teles = d ? {v: 2, tunnels: copy(d.tunnels || []), pads: copy(d.pads || [])} : null;
    v.invalidate();
  }
  // another set comes on the screen, with a work of its own; the steps of undo keep theirs
  function useSet(d, geo, work) {
    st.set = {v: 2, tunnels: copy((d && d.tunnels) || []), pads: copy((d && d.pads) || [])};
    st.work = {draftId: 0, from: 0, request: 0, geo: geo || (d && d.geo) || '', saved: data(), restored: null, ...work};
    st.sel = null;
    st.vertex = -1;
  }
  // the server took the set sent of a work (a draft, a request, a version): the copy of the browser keeps the mark "open" alone
  function settled(work, sent) {
    work.saved = sent;
    work.restored = null;
    keepNow();
  }
  function save() {
    run(async () => {
      const work = st.work, sent = data(), j = await post('save', {data: sent, id: work.draftId});
      work.draftId = j.id;
      settled(work, sent);
      await refresh();
      return j.message;
    });
  }
  async function propose() {
    // a fix needs objects and words; what was written stays until the request went (a refusal, "Cancel", a reload)
    const objects = st.set.tunnels.length + st.set.pads.length > 0, was = st.proposal || {kind: st.info.published ? 'telefix' : 'tele', note: ''};
    const kind = node('select', {}, node('option', {value: 'tele', text: L.kind_tele}), objects ? node('option', {value: 'telefix', text: L.kind_telefix}) : null);
    const note = node('textarea', {maxlength: 500, rows: 4});
    kind.value = objects ? was.kind : 'tele';
    note.value = was.note;
    const written = () => {
      note.required = kind.value === 'telefix';
      if (note.value.trim() || st.proposal) st.proposal = {kind: kind.value, note: note.value};
      keep();
    };
    kind.addEventListener('change', written);
    note.addEventListener('input', written);
    written();
    const ok = await ask(null, L.send, [node('label', {class: 'tele-field'}, node('span', {text: L.kind}), kind),
      node('label', {class: 'tele-field'}, node('span', {text: L.note}), note, node('small', {class: 'dim', text: L.note_hint}))], L.propose);
    if (!ok) return;
    if (!objects && !(await ask(L.empty_q, L.send))) return;
    run(async () => {
      const work = st.work, sent = data(), j = await post('propose', {data: sent, kind: kind.value, note: note.value});
      st.proposal = null;
      settled(work, sent);
      await refresh();
      return j.message;
    });
  }
  // the differences against the published version, by the objects' names
  function differences() {
    const was = (st.info && st.info.published && st.info.published.data) || {tunnels: [], pads: []};
    // an object as one text whatever the order of its fields, without the angle a boost zone does not use
    const sorted = (o) => (Array.isArray(o) ? o.map(sorted) : o && typeof o === 'object'
      ? Object.fromEntries(Object.keys(o).filter((k) => !(k === 'angle' && o.mode === 'boost')).sort().map((k) => [k, sorted(o[k])])) : o);
    const text = (o) => [o.id, JSON.stringify(sorted(o))];
    const before = new Map([...(was.tunnels || []), ...(was.pads || [])].map(text));
    const now = new Map([...st.set.tunnels, ...st.set.pads].map(text));
    const added = [...now.keys()].filter((k) => !before.has(k)), removed = [...before.keys()].filter((k) => !now.has(k));
    const changed = [...now.keys()].filter((k) => before.has(k) && before.get(k) !== now.get(k));
    const out = [];
    if (added.length) out.push(f('pub_added', added.join(', ')));
    if (changed.length) out.push(f('pub_changed', changed.join(', ')));
    if (removed.length) out.push(f('pub_removed', removed.join(', ')));
    return out.length ? out : [L.pub_same];
  }
  async function publish() {
    const reset = node('input', {type: 'checkbox'});
    const min = node('input', {type: 'text', inputmode: 'decimal', value: (st.info && st.info.minTime) || '', size: 8});
    const parts = [node('ul', {}, differences().map((t) => node('li', {text: t})))];
    const others = proposals().filter((r) => r.id !== st.work.from).length;
    if (others) parts.push(node('p', {class: 'note warn small', text: f('pub_others', others)}));
    if (st.info && st.info.resetReady) parts.push(node('label', {class: 'check'}, reset, node('span', {text: L.pub_reset})), node('small', {class: 'dim', text: L.pub_reset_hint}));
    // a map without its row of Climb has no minimum time yet (pages/tele.php: null)
    const withMin = !!st.info && st.info.minTime !== null && st.info.minTime !== undefined;
    if (withMin) parts.push(node('label', {class: 'tele-field'}, node('span', {text: L.pub_min}), min, node('small', {class: 'dim', text: L.pub_min_hint})));
    if (!(await ask(null, L.pub_go, parts, L.pub_title))) return;
    // the field emptied takes the minimum away (0); empty as it was changes nothing
    const minimum = !withMin ? '' : min.value.trim() === '' && st.info.minTime ? '0' : min.value.trim().replace(',', '.');
    run(async () => {
      const work = st.work, sent = data();
      const j = await post('publish', {data: sent, based_on: st.basedOn, reset: reset.checked ? 1 : 0, min: minimum})
        .catch(async (e) => {
          // The map got another version, or lost its one, since the editor looked: the next try goes over what is there now,
          // and its dialog shows the differences from it. The number moves only here: it guards the work of others.
          if (e.status === 409) await refresh().then(() => { st.basedOn = st.info.published ? st.info.published.id : 0; }, () => {});
          throw e;
        });
      st.basedOn = st.origin = j.id;
      work.from = work.request = 0;
      settled(work, sent);
      await refresh();
      if (st.info.published) work.geo = st.info.published.geo;
      showPublished();
      renderStatus();
      return j.message;
    });
  }
  async function reject() {
    const reason = node('input', {type: 'text', maxlength: 200});
    const parts = [node('label', {class: 'tele-field'}, node('span', {text: L.reject_reason}), reason)];
    const shown = proposals().find((r) => r.id === st.work.from), others = shown ? proposals(shown.request).length - 1 : 0;
    if (others > 0) parts.unshift(node('p', {class: 'note warn small', text: f('rej_others', others)}));
    if (!(await ask(null, L.reject, parts, L.reject))) return;
    run(async () => {
      const work = st.work, j = await post('reject', {id: work.from, reason: reason.value});
      work.from = work.request = 0;
      await refresh();
      // the proposal as it came leaves the screen; what somebody made of it stays
      if (work === st.work && !dirty()) {
        snapshot();
        useSet(st.info.published && st.info.published.data, st.info.published && st.info.published.geo);
      }
      after(true);
      renderStatus();
      return j.message;
    });
  }
  async function switchOff() {
    if (!(await ask(L.switch_off_q, L.switch_off))) return;
    run(async () => {
      const j = await post('off');
      st.basedOn = st.origin = 0;
      await refresh();
      showPublished();
      return j.message;
    });
  }
  async function loadVersion(r) {
    if (!st.ready) { load(); return; }
    if (dirty() && !(await ask(f('load_q', r.id), L.load))) return;
    run(async () => {
      const j = await get({op: 'version', id: r.id}), proposal = admin && j.state === 'proposed';
      snapshot();
      useSet(j.data, j.geo, {draftId: r.canEdit ? j.id : 0, from: proposal ? j.id : 0, request: proposal ? j.request || 0 : 0});
      after(true);
      renderStatus();
      return f('loaded', j.id);
    });
  }
  async function deleteDraft(r) {
    if (!(await ask(f('delete_q', '#' + r.id), L.del_draft))) return;
    run(async () => {
      const j = await post('delete', {id: r.id});
      if (st.work.draftId === r.id) st.work.draftId = 0;
      await refresh();
      return j.message;
    });
  }

  // a question in a dialog (text, or fields); true when it was confirmed
  function ask(text, okLabel, parts, title) {
    return new Promise((done) => {
      const dlg = node('dialog', {class: 'tele-dialog'});
      const form = node('form', {method: 'dialog'},
        title ? node('h2', {text: title}) : null, text ? node('p', {text}) : null, ...(parts || []),
        node('div', {class: 'tele-buttons'}, node('button', {value: 'ok', class: 'primary'}, okLabel || 'OK'), node('button', {value: 'no', type: 'submit', formnovalidate: true}, L.cancel)));
      dlg.append(form);
      // in the full screen inside it, over the map
      (document.fullscreenElement || document.webkitFullscreenElement || document.body).append(dlg);
      dlg.addEventListener('close', () => { done(dlg.returnValue === 'ok'); dlg.remove(); });
      dlg.showModal();
    });
  }

  // closed: the copy of the browser goes with it (the question first when there is unsaved work), but not one the editor
  // never got to read; the full screen stays
  async function close() {
    const work = dirty() && (st.set.tunnels.length || st.set.pads.length);
    if ((work || (st.proposal && st.proposal.note.trim())) && !(await ask(L.unsaved_q, L.close))) return;
    st.closed = true;
    clearTimeout(keepTimer);
    clearTimeout(gameTimer);
    try {
      if (KEY && st.ready) localStorage.removeItem(KEY);
    } catch (e) { /* no storage */ }
    removeEventListener('pagehide', keepNow);
    fullWatch.disconnect();
    document.removeEventListener('fullscreenchange', syncFull);
    document.removeEventListener('webkitfullscreenchange', syncFull);
    unbind();
    panel.remove();
    full.classList.remove('tele-full', 'tele-folded');
    overview.classList.remove('tele-editing');
    delete box.zsTeleEditor;
    v.teleEditor = null;
    relayout();
  }

  // ---------------- the map: drawing, handles, the mouse and the keys ----------------
  const world = (e) => {
    const r = v.canvas.getBoundingClientRect(), mx = e.clientX - r.left, my = e.clientY - r.top;
    return {x: (mx - v.W / 2) / v.cam.z + v.cam.x, y: (my - v.H / 2) / v.cam.z + v.cam.y};
  };
  // ---- the magnet: a corner held near an edge of the map lies on it ----
  // The edges somebody sees: a side two polygons of one kind (walls, or what a soldier passes) share lies inside of them
  let outline = [], outlineOf = null;
  function mapEdges() {
    const polys = mapPolys();
    if (polys === outlineOf) return outline;
    const sides = new Map(), at = (q) => Math.round(q.x * 10) + ',' + Math.round(q.y * 10);
    for (const p of polys) {
      if (p.t === 24 || p.t === 25 || !p.v || p.v.length !== 3) continue;
      p.v.forEach((a, i) => {
        const b = p.v[(i + 1) % 3], ka = at(a), kb = at(b), key = (PASS.has(p.t) ? 'p' : 'w') + (ka < kb ? ka + ' ' + kb : kb + ' ' + ka);
        sides.set(key, sides.has(key) ? null : [a, b]);
      });
    }
    outlineOf = polys;
    outline = [...sides.values()].filter(Boolean);
    return outline;
  }
  // the corner of the map near a point, else the nearest place on an edge, as [x, y]; null with none that near
  function magnet(p) {
    const near = (HANDLE + 4) / v.cam.z;
    let corner = null, dc = near, edge = null, de = near * 0.7;
    for (const [a, b] of mapEdges()) {
      if (Math.min(a.x, b.x) - near > p.x || Math.max(a.x, b.x) + near < p.x || Math.min(a.y, b.y) - near > p.y || Math.max(a.y, b.y) + near < p.y) continue;
      for (const q of [a, b]) {
        const d = Math.hypot(q.x - p.x, q.y - p.y);
        if (d < dc) { dc = d; corner = q; }
      }
      const dx = b.x - a.x, dy = b.y - a.y, k = clamp(((p.x - a.x) * dx + (p.y - a.y) * dy) / (dx * dx + dy * dy || 1), 0, 1);
      const x = a.x + k * dx, y = a.y + k * dy, d = Math.hypot(x - p.x, y - p.y);
      if (d < de) { de = d; edge = {x, y}; }
    }
    const q = corner || edge;
    return q && [r1(q.x), r1(q.y)];
  }

  // the handles of the selection: [kind, x, y, index]; the one that turns a shape stands above it, out of the way of the dial
  function handles() {
    const out = [], o = selObj(), s = selShape();
    if (!o || !s) return out;
    const px = 1 / v.cam.z, dial = st.sel.kind === 'p' && o.mode !== 'boost';
    if (s.type !== 'circle') {
      const turning = st.drag && st.drag.kind === 'turn' && st.drag.moved ? st.drag : null, c = turning ? turning.centre : G.centre(s), b = G.box(s);
      let far = turning ? turning.far : (s.type === 'rect' ? s.h / 2 : c.y - b[1]) + 26 * px;
      if (!turning && dial && Math.abs(far - 48 * px) < 20 * px) far = 70 * px;
      const [x, y] = G.turn(c.x, c.y - far, c.x, c.y, turning ? turning.by : s.a || 0);
      out.push(['turn', x, y, far]);
    }
    if (s.type === 'circle') out.push(['radius', s.x + s.r, s.y, 0]);
    else if (s.type === 'rect') {
      // 0..7 round it from its top left corner: the corners and between them the middles of the sides
      G.pts(s).forEach((p, k, all) => {
        const q = all[(k + 1) % 4];
        out.push(['rect', p[0], p[1], 2 * k], ['rect', (p[0] + q[0]) / 2, (p[1] + q[1]) / 2, 2 * k + 1]);
      });
    } else {
      s.pts.forEach((p, k) => out.push(['vertex', p[0], p[1], k]));
      if (s.pts.length < 32) s.pts.forEach((p, k) => { const q = s.pts[(k + 1) % s.pts.length]; out.push(['insert', (p[0] + q[0]) / 2, (p[1] + q[1]) / 2, k]); });
    }
    if (dial) {
      const c = G.centre(s), a = o.angle * Math.PI / 180;
      out.push(['dial', c.x + Math.cos(a) * 48 * px, c.y - Math.sin(a) * 48 * px, 0]);
    }
    // the exits of a tunnel, after the handles of its shape: an exit inside a shape can be taken only so
    if (st.sel.kind === 't') for (const part of ['out', 'out2']) if (o[part]) out.push(['exit', o[part].x, o[part].y, part]);
    return out;
  }
  // words beside a point of the map, light with a dark edge
  function label(ctx, px, text, x, y) {
    ctx.font = 'bold ' + (11 * px) + 'px system-ui, sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.lineWidth = 3 * px;
    ctx.strokeStyle = 'rgba(0, 0, 0, 0.8)';
    ctx.strokeText(text, x, y);
    ctx.fillStyle = '#fff';
    ctx.fillText(text, x, y);
  }
  function draw(ctx, z) {
    v.drawTeleSet(ctx, st.set, z, (it) => !!st.sel && it.kind === st.sel.kind && it.i === st.sel.i);
    const o = selObj();
    if (!o) return;
    const px = 1 / z, s = selShape();
    ctx.save();
    if (st.sel.kind === 'p' && o.mode !== 'boost') {
      const c = G.centre(s);
      ctx.beginPath();
      ctx.arc(c.x, c.y, 48 * px, 0, Math.PI * 2);
      ctx.setLineDash([4 * px, 4 * px]);
      ctx.lineWidth = 1.5 * px;
      ctx.strokeStyle = 'rgba(255, 255, 255, 0.7)';
      ctx.stroke();
      ctx.setLineDash([]);
    }
    for (const [kind, x, y, k] of handles()) {
      // an exit has its own sign (replay.js drawTeleSet)
      if (kind === 'exit') continue;
      const r = (kind === 'insert' ? 3.5 : kind === 'turn' ? 7 : 5) * px;
      ctx.beginPath();
      if (kind === 'dial' || kind === 'radius' || kind === 'turn') ctx.arc(x, y, r + px, 0, Math.PI * 2); else ctx.rect(x - r, y - r, 2 * r, 2 * r);
      ctx.fillStyle = kind === 'vertex' && k === st.vertex ? o.color : kind === 'insert' ? 'rgba(255, 255, 255, 0.55)' : '#fff';
      ctx.fill();
      ctx.lineWidth = 1.5 * px;
      ctx.strokeStyle = '#111';
      ctx.stroke();
      if (kind === 'dial') label(ctx, px, o.angle + '°', x + 9 * px, y);
      if (kind === 'turn') {
        // an arrow going round
        ctx.beginPath();
        ctx.arc(x, y, 3.8 * px, -0.3 * Math.PI, 1.3 * Math.PI);
        ctx.stroke();
        ctx.beginPath();
        ctx.moveTo(x + 0.2 * px, y - 5.6 * px);
        ctx.lineTo(x + 5 * px, y - 4.8 * px);
        ctx.lineTo(x + 2 * px, y - 0.9 * px);
        ctx.fillStyle = '#111';
        ctx.fill();
      }
    }
    // while something is dragged: its measure beside the pointer, and a ring where the magnet holds it
    const d = st.drag;
    if (d && d.moved && d.says) {
      if (d.held) {
        for (const [width, color] of [[4, 'rgba(0, 0, 0, 0.6)'], [2, '#fff']]) {
          ctx.beginPath();
          ctx.arc(d.held[0], d.held[1], 11 * px, 0, Math.PI * 2);
          ctx.lineWidth = width * px;
          ctx.strokeStyle = color;
          ctx.stroke();
        }
      }
      label(ctx, px, d.says, d.at.x + 16 * px, d.at.y - 16 * px);
    }
    ctx.restore();
  }
  // what a press at a point takes: a handle of the selection, an exit, a shape
  function grab(p) {
    const tol = (HANDLE + 2) / v.cam.z;
    const h = handles().find((q) => Math.hypot(q[1] - p.x, q[2] - p.y) <= tol);
    if (h && h[0] === 'exit') { st.sel.part = h[3]; st.vertex = -1; return {kind: 'exit'}; }
    if (h) return {kind: h[0], index: h[3], centre: G.centre(selShape())};
    const hit = G.hit(st.set, p.x, p.y, (HANDLE + 4) / v.cam.z);
    if (!hit) return null;
    const exit = hit.out && !G.inside(hit.shape, p.x, p.y);
    st.sel = {kind: hit.kind, i: hit.i, part: exit ? (hit.part === 'in2' ? 'out2' : 'out') : hit.part};
    st.vertex = -1;
    return {kind: exit ? 'exit' : 'move'};
  }
  function onDown(e) {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    const p = world(e), g = grab(p);
    if (!g) { st.click = {x: e.clientX, y: e.clientY}; return; }
    e.stopImmediatePropagation();
    e.preventDefault();
    v.canvas.setPointerCapture(e.pointerId);
    v.canvas.focus({preventScroll: true});
    const s = selShape();
    st.drag = {id: e.pointerId, kind: g.kind, index: g.index, start: p, moved: false, shape: s ? copy(s) : null, centre: g.centre};
    if (g.kind === 'vertex') st.vertex = g.index;
    renderList();
    renderFields();
    v.invalidate();
  }
  function onMove(e) {
    const d = st.drag;
    if (!d || d.id !== e.pointerId) return;
    e.stopImmediatePropagation();
    const p = world(e), free = e.altKey, o = selObj(), s = selShape();
    if (!o) return;
    if (!d.moved) {
      if (Math.hypot(p.x - d.start.x, p.y - d.start.y) * v.cam.z < 2) return;
      d.moved = true;
      snapshot();
      if (d.kind === 'insert') {
        s.pts.splice(d.index + 1, 0, [r1(p.x), r1(p.y)]);
        d.kind = 'vertex';
        d.index += 1;
        st.vertex = d.index;
      }
    }
    const b = d.shape, place = (x, y) => num(x) + ' · ' + num(y);
    // what the magnet holds: a corner, a side of a rectangle, the edge of a circle; of a whole shape its corner that is nearest
    const on = !free && st.magnet, held = on && ['vertex', 'rect', 'radius'].includes(d.kind) ? magnet(p) : null;
    const [px, py] = held || [snap(p.x, free), snap(p.y, free)];
    d.at = p;
    d.held = held;
    d.says = '';
    if (d.kind === 'move') {
      // the shape's anchor (a circle's centre, a rectangle's corner, the first corner) lands on the grid
      const ax = b.type === 'poly' ? b.pts[0][0] : b.x, ay = b.type === 'poly' ? b.pts[0][1] : b.y, dx = p.x - d.start.x, dy = p.y - d.start.y;
      let nx = snap(ax + dx, free), ny = snap(ay + dy, free), least = Infinity;
      for (const [x, y] of on ? G.pts(b) : []) {
        const m = magnet({x: x + dx, y: y + dy}), far = m ? Math.hypot(m[0] - x - dx, m[1] - y - dy) : Infinity;
        if (far < least) { least = far; d.held = m; nx = r1(ax + m[0] - x); ny = r1(ay + m[1] - y); }
      }
      const cur = s.type === 'poly' ? s.pts[0] : [s.x, s.y];
      moveShape(s, nx - cur[0], ny - cur[1]);
      d.says = place(nx, ny);
    } else if (d.kind === 'exit') {
      const q = st.sel.part === 'out2' ? o.out2 : o.out;
      q.x = px;
      q.y = py;
      d.says = place(px, py);
    } else if (d.kind === 'radius') {
      s.r = clamp(held ? r1(Math.hypot(px - s.x, py - s.y)) : snap(Math.hypot(p.x - s.x, p.y - s.y), free), 8, 1024);
      d.says = 'r ' + num(s.r);
    } else if (d.kind === 'vertex') {
      s.pts[d.index] = [px, py];
      d.says = place(px, py);
    } else if (d.kind === 'dial') {
      const c = G.centre(s);
      let a = Math.round(Math.atan2(-(p.y - c.y), p.x - c.x) * 180 / Math.PI);
      if (e.shiftKey) a = Math.round(a / 15) * 15;
      o.angle = ((a % 360) + 360) % 360;
    } else if (d.kind === 'turn') {
      // whole degrees, with Shift 15 of them, with Alt their tenths; the handle stands above the middle while the shape is straight
      const c = d.centre, unit = e.shiftKey ? 15 : free ? 0.1 : 1, a = Math.atan2(c.x - p.x, c.y - p.y) * 180 / Math.PI;
      d.far = d.index;
      d.by = r1(((Math.round(a / unit) * unit) % 360 + 360) % 360) % 360;
      if (s.type === 'rect') turnRect(s, d.by);
      else s.pts = b.pts.map((q) => G.turn(q[0], q[1], c.x, c.y, d.by).map(r1));
      d.says = num(d.by) + '°';
    } else if (d.kind === 'rect') {
      // the handles 0..7 (handles()); the other side stays. A turned rectangle is worked on as if it lay straight: the pointer
      // is turned back about its middle, and its new middle turned again
      const k = d.index, left = k === 0 || k > 5, right = k > 1 && k < 5, top = k < 3, bottom = k > 3 && k < 7;
      const cx = b.x + b.w / 2, cy = b.y + b.h / 2, [x, y] = b.a ? G.turn(...(held || [p.x, p.y]), cx, cy, -b.a) : [px, py];
      let w = left ? b.x + b.w - x : right ? x - b.x : b.w, h = top ? b.y + b.h - y : bottom ? y - b.y : b.h;
      if (b.a && !held) { w = snap(w, free); h = snap(h, free); }
      w = clamp(w, 8, 4096);
      h = clamp(h, 8, 4096);
      if (s.square) w = h = Math.max(left || right ? w : 0, top || bottom ? h : 0);
      let mx = (left ? b.x + b.w - w : b.x) + w / 2, my = (top ? b.y + b.h - h : b.y) + h / 2;
      if (b.a) [mx, my] = G.turn(mx, my, cx, cy, b.a);
      Object.assign(s, {x: r1(mx - w / 2), y: r1(my - h / 2), w: r1(w), h: r1(h)});
      d.says = num(s.w) + ' × ' + num(s.h);
    }
    renderList();
    v.invalidate();
  }
  function onUp(e) {
    const d = st.drag;
    if (d && d.id === e.pointerId) {
      e.stopImmediatePropagation();
      st.drag = null;
      after(true);
      return;
    }
    if (st.click && Math.hypot(e.clientX - st.click.x, e.clientY - st.click.y) < 4 && st.sel) select(null);
    st.click = null;
  }
  function onWheel(e) {
    if (!e.altKey || !selShape()) return;
    e.stopImmediatePropagation();
    e.preventDefault();
    change(() => scaleShape(selShape(), e.deltaY < 0 ? 1.1 : 1 / 1.1), 'size ' + st.sel.kind + st.sel.i + st.sel.part);
  }
  function onKey(e) {
    const typing = e.target.closest && e.target.closest('input, textarea, select');
    const key = e.key.toLowerCase();
    if ((e.ctrlKey || e.metaKey) && !typing && (key === 'z' || key === 'y')) {
      e.preventDefault();
      e.stopImmediatePropagation();
      if (key === 'y' || e.shiftKey) redo(); else undo();
      return;
    }
    if (typing || ((e.ctrlKey || e.metaKey) && !key.startsWith('arrow'))) return;
    if (e.key === 'Escape') {
      if (st.drag) { const moved = st.drag.moved; st.drag = null; if (moved) undo(); } else if (st.sel) select(null); else return;
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    if (e.target !== v.canvas) return;
    const s = selShape(), o = selObj();
    if (!o) return;
    const step = e.shiftKey ? 10 : e.ctrlKey || e.metaKey ? 0.1 : 1;
    const d = {ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step]}[e.key];
    if (d) {
      e.preventDefault();
      e.stopImmediatePropagation();
      const move = ['move', st.sel.kind, st.sel.i, st.sel.part, st.vertex].join(' ');
      if (st.sel.part === 'out' || st.sel.part === 'out2') change(() => { const q = o[st.sel.part]; q.x = r1(q.x + d[0]); q.y = r1(q.y + d[1]); }, move);
      else if (s.type === 'poly' && st.vertex >= 0) change(() => { const q = s.pts[st.vertex]; s.pts[st.vertex] = [r1(q[0] + d[0]), r1(q[1] + d[1])]; }, move);
      else change(() => moveShape(s, d[0], d[1]), move);
    } else if (e.key === 'Delete' || e.key === 'Backspace') {
      e.preventDefault();
      e.stopImmediatePropagation();
      if (s.type === 'poly' && st.vertex >= 0) {
        if (s.pts.length > 3) change(() => { s.pts.splice(st.vertex, 1); st.vertex = -1; });
      } else removeSel();
    }
  }
  const c = v.canvas;
  c.addEventListener('pointerdown', onDown, true);
  c.addEventListener('pointermove', onMove, true);
  c.addEventListener('pointerup', onUp, true);
  c.addEventListener('pointercancel', onUp, true);
  c.addEventListener('wheel', onWheel, {capture: true, passive: false});
  c.addEventListener('keydown', onKey, true);
  panel.addEventListener('keydown', onKey);
  function unbind() {
    c.removeEventListener('pointerdown', onDown, true);
    c.removeEventListener('pointermove', onMove, true);
    c.removeEventListener('pointerup', onUp, true);
    c.removeEventListener('pointercancel', onUp, true);
    c.removeEventListener('wheel', onWheel, {capture: true});
    c.removeEventListener('keydown', onKey, true);
  }

  // ---------------- the start: the published set, or the proposal of a request the admin opened ----------------
  async function begin() {
    await refresh();
    const r = request > 0 && st.info.versions.find((x) => x.state === 'proposed' && x.request === request);
    const j = r ? await get({op: 'version', id: r.id}) : null, p = st.info.published;
    st.basedOn = st.origin = p ? p.id : 0;
    if (j) useSet(j.data, j.geo, {from: j.id, request});
    else useSet(p && p.data, p && p.geo);
    return j ? f('loaded', j.id) : '';
  }
  // "Discard" of the restored copy: the start again (Ctrl+Z brings the copy back)
  function discard() {
    run(async () => {
      snapshot();
      await begin();
      after(true);
      renderStatus();
      keepNow();
      return '';
    });
  }
  // the copy of the browser back after a reload: its set while it was unsaved (the version it started from may be
  // superseded since: a warning), its selection
  function restore(copy) {
    if (!copy) return false;
    let back = false;
    const words = copy.proposal;
    if (words && typeof words.note === 'string') st.proposal = {kind: words.kind === 'telefix' ? 'telefix' : 'tele', note: words.note};
    if (copy.dirty && copy.set && Array.isArray(copy.set.tunnels) && Array.isArray(copy.set.pads)) {
      const p = st.info.published, from = admin && waits(+copy.from) ? +copy.from : 0;
      // the copy's work started from copy.basedOn; a publication now goes over the version in force (the warning)
      st.origin = +copy.basedOn || 0;
      useSet(copy.set, copy.geo, {draftId: Math.max(0, +copy.draftId || 0), from, request: from ? +copy.request || 0 : 0, saved: null,
        restored: {time: +copy.time || Date.now(), newer: p && p.id !== st.origin ? p : null}});
      back = true;
    }
    const s = copy.sel;
    if (s && typeof s === 'object') {
      const o = s.kind === 'p' ? st.set.pads[+s.i] : st.set.tunnels[+s.i];
      const parts = s.kind === 'p' ? ['shape'] : o && o.way === 2 ? ['in', 'out', 'in2', 'out2'] : ['in', 'out'];
      if (o && parts.includes(s.part)) st.sel = {kind: s.kind === 'p' ? 'p' : 't', i: +s.i, part: s.part};
    }
    return back;
  }
  // until it is through nothing can be drawn or saved: a map whose objects did not come is not an empty one
  function load() {
    st.failed = false;
    after(true);
    run(async () => {
      let text = '';
      try {
        text = await begin();
      } catch (e) {
        st.failed = true;
        renderList();
        throw e;
      }
      if (restore(readCopy(KEY))) text = '';
      const own = KEY !== MAPKEY ? readCopy(MAPKEY) : null;
      st.other = own && own.dirty && own.set ? +own.time : 0;
      st.ready = true;
      after(true);
      renderStatus();
      keepNow();
      panel.scrollIntoView({block: 'nearest'});
      return text;
    });
  }
  load();
}
