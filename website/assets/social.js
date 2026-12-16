// ZitroStats website 7.6.0: the editor of comments and messages (its tools, Write / Preview, the counter, emoji and
// the hints of mentions), the comments (votes, replies, edits, more, folding, sharing), the pulse of the badges of the
// menu, the hidden words of spoilers and the question before a player's link leaves the site.
// Everything here only makes quicker what works without it: every action is a plain form of lib/richtext.php,
// lib/comments.php and pages/talk.php. No inline script (the CSP forbids it): the words and the addresses come in
// <script type="application/json" id="soc-data"> (lib/people.php, social_script_data). This file holds no emoji
// character: they come from assets/emoji/emoji-<language>.json the first time the picker opens.
'use strict';
(function () {
  var holder = document.getElementById('soc-data');
  if (!holder || !window.fetch || !window.FormData || !window.URL || !Array.from || !window.Promise) return;
  var D;
  try { D = JSON.parse(holder.textContent || '{}'); } catch (e) { return; }
  var W = D.w || {};
  var LOCALE = D.lang === 'pl' ? 'pl-PL' : 'en-US';

  // ---------------- small things ----------------

  // A text of the site with its arguments (%s, %d, %1$s; %% is a percent sign)
  function w(key) {
    var args = arguments, next = 0, s = W[key];
    if (typeof s !== 'string') return key;
    return s.replace(/%%|%(?:(\d+)\$)?[sd]/g, function (m, pos) {
      if (m === '%%') return '%';
      var v = args[pos ? +pos : ++next];
      return v === undefined ? '' : String(v);
    });
  }
  function num(n) { return Number(n).toLocaleString(LOCALE); }
  function talkUrl(params) {
    var u = new URL(D.talk, location.href);
    Object.keys(params || {}).forEach(function (k) { u.searchParams.set(k, params[k]); });
    return u.href;
  }
  // The answer of pages/talk.php: its JSON, or an error with the page's words (and how long to wait)
  function answer(r) {
    return r.json().catch(function () { return null; }).then(function (j) {
      if (!r.ok || !j || j.error) {
        var problem = new Error((j && j.error) || w('failed'));
        problem.status = r.status;
        problem.retry = (j && j.retry) || +(r.headers.get('Retry-After') || 0);
        // 7.7.0: what the page switched off says so (the messages: pages/messages.php); a 503 without it passes
        problem.off = !!(j && j.off);
        throw problem;
      }
      return j;
    });
  }
  function send(url, body) {
    return fetch(url, {method: 'POST', body: body, credentials: 'same-origin', headers: {Accept: 'application/json'}}).then(answer);
  }
  function ask(url, signal) {
    return fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}, signal: signal}).then(answer);
  }
  function say(text, bad, anchor) { if (text && typeof toast === 'function') toast(text, bad, anchor); }
  function question(opts) {
    return typeof askDialog === 'function' ? askDialog(opts) : Promise.resolve(window.confirm(opts.text || ''));
  }
  // what this browser remembers (not the account): zs_rt_format, zs_emoji_recent, zs_emoji_tone, the lease of the pulse
  function load(key) { try { return window.localStorage.getItem('zs_' + key); } catch (e) { return null; } }
  function keep(key, v) { try { window.localStorage.setItem('zs_' + key, v); } catch (e) { /* a private window forgets */ } }
  function forget(key) { try { window.localStorage.removeItem('zs_' + key); } catch (e) { /* nothing to forget */ } }
  function fragment(html) {
    var t = document.createElement('template');
    t.innerHTML = html;
    return t.content;
  }
  function icon(name) {
    var i = document.createElement('i');
    i.className = 'fa-solid fa-' + name;
    i.setAttribute('aria-hidden', 'true');
    return i;
  }
  // code points, as the server counts (mb_strlen)
  function chars(s) { return Array.from(s).length; }
  function csrfOf(el) {
    var f = el && el.closest('form'), i = (f && f.querySelector('input[name=csrf]')) || document.querySelector('input[name=csrf]');
    return i ? i.value : '';
  }
  function visible(el) { return !!el && el.isConnected && el.getClientRects().length > 0; }

  // ---------------- the editor ----------------

  function editorOf(el) { return el && el.closest ? el.closest('[data-rt-editor]') : null; }
  function areaOf(ed) { return ed.querySelector('.rt-input'); }
  function fmt(ed) {
    var pick = ed.querySelector('[data-rt-format-pick]');
    if (pick) return pick.value;
    var fixed = ed.querySelector('input[name=format]');
    return fixed ? fixed.value : 'bbcode';
  }
  function barItems(bar) {
    return Array.prototype.filter.call(bar.querySelectorAll('.rt-tab, .rt-tool'), function (b) { return !b.hidden; });
  }
  function limits(ed) { return {max: +ed.dataset.rtMax || 0, lines: +ed.dataset.rtLines || 0}; }
  // why the text cannot go as it is (the server says the same; this only saves a trip)
  function problemOf(ed) {
    var ta = areaOf(ed), L = limits(ed), n = chars(ta.value), lines = ta.value.split('\n').length;
    if (L.max && n > L.max) return w('rt_too_long', num(n), num(L.max));
    if (L.lines && lines > L.lines) return w('rt_too_many_lines', lines, L.lines);
    return '';
  }
  function countText(ed) {
    var c = ed.querySelector('[data-rt-count]');
    if (!c) return;
    var ta = areaOf(ed), L = limits(ed), n = chars(ta.value), lines = ta.value.split('\n').length;
    var overLines = L.lines > 0 && lines > L.lines;
    c.hidden = n === 0;
    c.textContent = overLines ? w('rt_too_many_lines', lines, L.lines) : num(n) + ' / ' + num(L.max);
    c.classList.toggle('over', (L.max > 0 && n > L.max) || overLines);
    c.classList.toggle('near', L.max > 0 && n > L.max * 0.9 && n <= L.max);
  }
  // the field grows with its text up to about two thirds of the window (then it scrolls)
  function grow(ta) {
    if (!ta || !visible(ta)) return;
    var most = Math.max(160, Math.round(window.innerHeight * 0.66));
    ta.style.height = '';
    if (ta.scrollHeight > ta.clientHeight) ta.style.height = Math.min(ta.scrollHeight + 4, most) + 'px';
  }
  function applyFormat(ed) {
    var f = fmt(ed);
    ed.dataset.rtFormat = f;
    ed.querySelectorAll('[data-rt-only]').forEach(function (el) { el.hidden = el.getAttribute('data-rt-only') !== f; });
    ed.querySelectorAll('[data-rt-help]').forEach(function (el) { el.hidden = el.getAttribute('data-rt-help') !== f; });
    var bar = ed.querySelector('.rt-bar');
    if (!bar) return;
    var items = barItems(bar);
    if (items.length && !items.some(function (b) { return b.tabIndex === 0; })) items[0].tabIndex = 0;
  }
  function initEditor(ed) {
    if (ed.dataset.rtOn) return;
    var ta = areaOf(ed), bar = ed.querySelector('.rt-bar');
    if (!ta || !bar) return;
    ed.dataset.rtOn = '1';
    bar.hidden = false;
    var pick = ed.querySelector('[data-rt-format-pick]');
    // the format chosen last, for a new text (an edit keeps the format of its text)
    if (pick && !ta.value && !ed.dataset.rtKeepFormat) {
      var kept = load('rt_format');
      if (kept && Array.prototype.some.call(pick.options, function (o) { return o.value === kept; })) pick.value = kept;
    }
    ta.setAttribute('aria-autocomplete', 'list');
    barItems(bar).forEach(function (b, i) { b.tabIndex = i === 0 ? 0 : -1; });
    applyFormat(ed);
    countText(ed);
    grow(ta);
  }

  // The selection replaced by a text (through the browser's own editing where it can, so Ctrl+Z takes it back), then
  // [from, to) of the inserted text selected
  function put(ta, text, from, to) {
    var start = ta.selectionStart, end = ta.selectionEnd, done = false;
    ta.focus();
    try { done = document.execCommand('insertText', false, text); } catch (e) { done = false; }
    if (!done) {
      ta.setRangeText(text, start, end, 'end');
      ta.dispatchEvent(new Event('input', {bubbles: true}));
    }
    if (from !== undefined) ta.setSelectionRange(start + from, start + (to === undefined ? from : to));
  }
  // a pair of tags around the selection (the same pair right around it is taken off: the button works both ways)
  function wrapWith(ta, before, after) {
    var v = ta.value, s = ta.selectionStart, e = ta.selectionEnd;
    var around = s >= before.length && v.slice(s - before.length, s) === before && v.slice(e, e + after.length) === after
      && !(before.length === 1 && v.charAt(s - 2) === before);
    if (around) {
      var inner = v.slice(s, e);
      ta.setSelectionRange(s - before.length, e + after.length);
      put(ta, inner, 0, inner.length);
      return;
    }
    var body = v.slice(s, e) || w('rt_text');
    put(ta, before + body + after, before.length, before.length + body.length);
  }
  // a text on lines of its own (a block: a quote, a list, a table, a line)
  function blockText(ta, text, from, to) {
    var v = ta.value, s = ta.selectionStart, e = ta.selectionEnd;
    var pre = s > 0 && v.charAt(s - 1) !== '\n' ? '\n' : '', post = e < v.length && v.charAt(e) !== '\n' ? '\n' : '';
    if (from === undefined) from = to = text.length;
    put(ta, pre + text + post, pre.length + from, pre.length + (to === undefined ? from : to));
  }
  function ownLines(ta, before, after) {
    var body = ta.value.slice(ta.selectionStart, ta.selectionEnd) || w('rt_text');
    blockText(ta, before + body + after, before.length, before.length + body.length);
  }
  // every line of the selection with a mark in front (Markdown: lists, quotes, headings)
  function prefixLines(ta, prefix) {
    var v = ta.value, s = ta.selectionStart, e = ta.selectionEnd;
    if (e > s && v.charAt(e - 1) === '\n') e--;
    var a = v.lastIndexOf('\n', s - 1) + 1, b = v.indexOf('\n', e);
    if (b < 0) b = v.length;
    var body = v.slice(a, b);
    ta.setSelectionRange(a, b);
    if (!body.trim()) {
      var p = prefix(0), word = w('rt_text');
      put(ta, p + word, p.length, p.length + word.length);
      return;
    }
    var out = body.split('\n').map(function (line, i) { return prefix(i) + line; }).join('\n');
    put(ta, out, out.length);
  }
  function bbList(ta, open) {
    var items = ta.value.slice(ta.selectionStart, ta.selectionEnd).split('\n').filter(function (l) { return l.trim() !== ''; });
    if (!items.length) {
      var word = w('rt_text'), head = open + '\n[*] ';
      blockText(ta, head + word + '\n[/list]', head.length, head.length + word.length);
      return;
    }
    blockText(ta, open + '\n' + items.map(function (l) { return '[*] ' + l.replace(/^\s*(?:[-*+]|\d+[.)])\s+/, ''); }).join('\n') + '\n[/list]');
  }
  function atEnd(ta) { ta.setSelectionRange(ta.selectionEnd, ta.selectionEnd); }
  function addLink(ed, ta) {
    var s = ta.selectionStart, e = ta.selectionEnd, sel = ta.value.slice(s, e), bb = fmt(ed) === 'bbcode';
    function insert(url) {
      ta.setSelectionRange(s, e);
      var label = sel && !/^https?:\/\/\S+$/i.test(sel.trim()) ? sel : w('rt_text');
      var head = bb ? '[url=' + url + ']' : '[';
      put(ta, head + label + (bb ? '[/url]' : '](' + url + ')'), head.length, head.length + label.length);
    }
    if (/^https?:\/\/\S+$/i.test(sel.trim())) { insert(sel.trim()); return; }
    var opts = {title: w('rt_t_link'), text: w('rt_link_ask'), ok: w('rt_link_ok'),
      field: {label: w('rt_link_addr'), max: 500, value: 'https://', placeholder: 'https://', inputMode: 'url'}};
    question(opts).then(function (yes) {
      var url = (opts.value || '').trim();
      if (!yes) { ta.focus(); return; }
      if (url && !/^[a-z][a-z0-9+.-]*:/i.test(url)) url = 'https://' + url.replace(/^\/+/, '');
      if (!/^https?:\/\/[^\s/?#@]+(?:[/?#]\S*)?$/i.test(url)) {
        say(w('rt_link_bad'), true, ta);
        ta.focus();
        return;
      }
      insert(url);
    });
  }

  // What a button of the bar or of its menus does: [action] or [menu, value]
  function tool(ed, act, value, btn) {
    var ta = areaOf(ed);
    if (!ta) return;
    if (ed.classList.contains('previewing')) switchTab(ed, 'write');
    var bb = fmt(ed) === 'bbcode';
    var pairs = {bold: ['[b]', '[/b]', '**', '**'], italic: ['[i]', '[/i]', '*', '*'], underline: ['[u]', '[/u]'], strike: ['[s]', '[/s]', '~~', '~~'],
      highlight: ['[highlight=yellow]', '[/highlight]', '==', '=='], sub: ['[sub]', '[/sub]', '~', '~'], sup: ['[sup]', '[/sup]', '^', '^']};
    if (pairs[act]) {
      var p = pairs[act];
      if (bb) wrapWith(ta, p[0], p[1]);
      else if (p[2]) wrapWith(ta, p[2], p[3]);
      return;
    }
    var sel = ta.value.slice(ta.selectionStart, ta.selectionEnd), many = sel.indexOf('\n') >= 0;
    switch (act) {
      case 'color': wrapWith(ta, '[color=' + value + ']', '[/color]'); break;
      case 'size': wrapWith(ta, '[size=' + value + ']', '[/size]'); break;
      case 'link': addLink(ed, ta); break;
      case 'list_ul': if (bb) bbList(ta, '[list]'); else prefixLines(ta, function () { return '- '; }); break;
      case 'list_ol': if (bb) bbList(ta, '[list=1]'); else prefixLines(ta, function (i) { return (i + 1) + '. '; }); break;
      case 'quote': if (bb) ownLines(ta, '[quote]', '[/quote]'); else prefixLines(ta, function () { return '> '; }); break;
      case 'code':
        if (bb) { if (many) ownLines(ta, '[code]', '[/code]'); else wrapWith(ta, '[code]', '[/code]'); }
        else if (many) ownLines(ta, '```\n', '\n```');
        else wrapWith(ta, '`', '`');
        break;
      case 'spoiler': if (bb) ownLines(ta, '[spoiler]', '[/spoiler]'); else wrapWith(ta, '||', '||'); break;
      case 'table':
        atEnd(ta);
        blockText(ta, bb ? '[table]\n[tr][th]A[/th][th]B[/th][/tr]\n[tr][td]1[/td][td]2[/td][/tr]\n[/table]' : '| A | B |\n|---|---|\n| 1 | 2 |');
        break;
      case 'hr': atEnd(ta); blockText(ta, bb ? '[hr]' : '---'); break;
      case 'emoji': openEmoji(ed, btn || ed.querySelector('.rt-tool[data-rt=emoji]')); break;
      case 'paragraph':
        if (value === 'center' || value === 'left' || value === 'right') ownLines(ta, '[' + value + ']', '[/' + value + ']');
        else if (value === 'quote_by') {
          var name = w('rt_name'), body = sel || w('rt_text');
          blockText(ta, '[quote=' + name + ']' + body + '[/quote]', 7, 7 + name.length);
        } else if (value === 'list_alpha') bbList(ta, '[list=a]');
        else if (value === 'list_roman') bbList(ta, '[list=i]');
        else if (/^h[1-3]$/.test(value)) prefixLines(ta, function () { return new Array(+value.charAt(1) + 1).join('#') + ' '; });
        break;
    }
  }

  // ---- Write / Preview ----
  function switchTab(ed, which) {
    var ta = areaOf(ed), pv = ed.querySelector('.rt-preview');
    if (!ta || !pv) return;
    var preview = which === 'preview';
    ed.querySelectorAll('.rt-tab').forEach(function (b) {
      var on = b.getAttribute('data-rt-tab') === which;
      b.classList.toggle('on', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    ed.classList.toggle('previewing', preview);
    if (preview) {
      pv.style.minHeight = Math.max(ta.offsetHeight, 64) + 'px';
      ta.hidden = true;
      pv.hidden = false;
      renderPreview(ed);
    } else {
      pv.hidden = true;
      ta.hidden = false;
      ta.focus();
    }
  }
  function renderPreview(ed) {
    var ta = areaOf(ed), pv = ed.querySelector('.rt-preview'), seq = (+ed.dataset.rtSeq || 0) + 1;
    ed.dataset.rtSeq = seq;
    if (!ta.value.trim()) {
      pv.innerHTML = '';
      var p = document.createElement('p');
      p.className = 'dim';
      p.textContent = w('rt_preview_empty');
      pv.append(p);
      return;
    }
    var body = new FormData();
    body.set('op', 'preview');
    body.set('csrf', csrfOf(ed));
    body.set('place', ed.dataset.rtPlace || 'comment');
    body.set('format', fmt(ed));
    body.set('body', ta.value);
    pv.setAttribute('aria-busy', 'true');
    pv.classList.add('loading');
    send(D.talk, body).then(function (j) {
      if (+ed.dataset.rtSeq !== seq) return;
      pv.innerHTML = j.html || '';
      if (j.problem) {
        var note = document.createElement('p');
        note.className = 'note bad rt-problem';
        note.textContent = j.problem;
        pv.prepend(note);
      }
      prepare(pv);
    }).catch(function (err) {
      if (+ed.dataset.rtSeq !== seq) return;
      pv.textContent = '';
      var note = document.createElement('p');
      note.className = 'note bad rt-problem';
      note.textContent = err.message;
      pv.append(note);
    }).then(function () {
      pv.removeAttribute('aria-busy');
      pv.classList.remove('loading');
    });
  }

  // ---- the menus of the bar (colour, size, paragraph) ----
  function menuOf(btn) { var m = btn.nextElementSibling; return m && m.classList.contains('rt-menu') ? m : null; }
  function menuItems(menu) {
    return Array.prototype.filter.call(menu.querySelectorAll('[role=menuitem]'), function (b) { return !b.hidden; });
  }
  function closeMenus(except) {
    document.querySelectorAll('.rt-menu:not([hidden])').forEach(function (m) {
      if (m === except) return;
      m.hidden = true;
      var b = m.previousElementSibling;
      if (b) b.setAttribute('aria-expanded', 'false');
    });
  }
  function openMenu(btn, last) {
    var menu = menuOf(btn);
    if (!menu) return;
    closeMenus(menu);
    menu.hidden = false;
    btn.setAttribute('aria-expanded', 'true');
    // over the page at its button (the row of tools scrolls on a narrow screen and would cut a menu inside it)
    var r = btn.getBoundingClientRect(), width = menu.offsetWidth, height = menu.offsetHeight, top = r.bottom + 4;
    if (top + height > window.innerHeight - 8 && r.top - height - 4 >= 8) top = r.top - height - 4;
    menu.style.left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8)) + 'px';
    menu.style.top = Math.max(8, top) + 'px';
    var items = menuItems(menu);
    if (items.length) items[last ? items.length - 1 : 0].focus();
  }

  // ---- keys ----
  function barKeys(e, t) {
    var bar = t.closest('.rt-bar');
    if (!bar) return;
    if ((e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') && t.getAttribute('aria-haspopup') === 'menu') {
      e.preventDefault();
      openMenu(t, false);
      return;
    }
    var items = barItems(bar), i = items.indexOf(t), next = -1;
    if (i < 0) return;
    if (e.key === 'ArrowRight') next = (i + 1) % items.length;
    else if (e.key === 'ArrowLeft') next = (i - 1 + items.length) % items.length;
    else if (e.key === 'Home') next = 0;
    else if (e.key === 'End') next = items.length - 1;
    if (next < 0) return;
    e.preventDefault();
    items.forEach(function (b, k) { b.tabIndex = k === next ? 0 : -1; });
    items[next].focus();
  }
  function menuKeys(e, t) {
    var menu = t.closest('.rt-menu'), btn = menu.previousElementSibling, items = menuItems(menu), i = items.indexOf(t), next = -1;
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      closeMenus();
      btn.focus();
      return;
    }
    if (e.key === 'Tab') { closeMenus(); return; }
    if (e.key === 'ArrowDown') next = (i + 1) % items.length;
    else if (e.key === 'ArrowUp') next = (i - 1 + items.length) % items.length;
    else if (e.key === 'Home') next = 0;
    else if (e.key === 'End') next = items.length - 1;
    if (next < 0) return;
    e.preventDefault();
    items[next].focus();
  }
  function inputKeys(e, ta) {
    if (hint && hint.ta === ta && !hint.box.hidden && hintKeys(e)) return;
    var ed = editorOf(ta), mod = e.ctrlKey || e.metaKey;
    if (!ed || !mod || e.altKey) return;
    if (e.key === 'Enter') {
      e.preventDefault();
      var f = ta.form;
      if (f) { if (f.requestSubmit) f.requestSubmit(); else f.submit(); }
      return;
    }
    if (e.shiftKey) return;
    var act = {b: 'bold', i: 'italic', u: 'underline', k: 'link'}[e.key.toLowerCase()];
    if (!act) return;
    var b = ed.querySelector('.rt-tool[data-rt=' + act + ']');
    if (!b || b.hidden) return;
    e.preventDefault();
    tool(ed, act, null, b);
  }

  // ---------------- emoji ----------------

  var GROUP_ICON = {recent: 'clock-rotate-left', smileys: 'face-smile', people: 'user', animals: 'paw', food: 'utensils', travel: 'car',
    activities: 'futbol', objects: 'lightbulb', symbols: 'heart', flags: 'flag'};
  var emo = null, emojiFiles = {};
  // Words folded as they are typed: small letters, no accents (and l for the Polish l with a stroke), the rest spaces
  function fold(s) {
    s = String(s || '').toLowerCase();
    try { s = s.normalize('NFD').replace(/[̀-ͯ]/g, ''); } catch (e) { /* without normalize the accents stay */ }
    return s.replace(/ł/g, 'l').replace(/[^a-z0-9À-￿]+/g, ' ').trim();
  }
  function prepEmoji(j) {
    if (!j || !Array.isArray(j.e) || !Array.isArray(j.groups)) return null;
    var out = {rows: [], groups: {}, by: {}};
    j.groups.forEach(function (g) { out.groups[g] = []; });
    j.e.forEach(function (r, i) {
      if (!Array.isArray(r) || typeof r[1] !== 'string') return;
      var row = {c: r[1], n: String(r[2] || ''), t: Array.isArray(r[4]) && r[4].length === 5 ? r[4] : null, g: j.groups[+r[0] || 0], i: i};
      row.fn = fold(row.n);
      row.kw = String(r[3] || '').split('|').map(fold).filter(Boolean);
      out.rows.push(row);
      if (out.groups[row.g]) out.groups[row.g].push(row);
      out.by[row.c] = {row: row, tone: 0};
      if (row.t) row.t.forEach(function (v, k) { out.by[v] = {row: row, tone: k + 1}; });
    });
    return out.rows.length ? out : null;
  }
  function emojiFile(lang) {
    if (!emojiFiles[lang]) {
      var url = D.emoji && D.emoji[lang];
      emojiFiles[lang] = !url ? Promise.resolve(null) : fetch(url, {credentials: 'same-origin'})
        .then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; })
        .then(function (j) { var p = prepEmoji(j); if (!p) delete emojiFiles[lang]; return p; });
    }
    return emojiFiles[lang];
  }
  // the search knows the names in both languages: the other file is asked for at the first search
  function bothLanguages(data) {
    if (data.merged) return Promise.resolve(data);
    return emojiFile(D.lang === 'pl' ? 'en' : 'pl').then(function (other) {
      if (other && !data.merged) {
        other.rows.forEach(function (r) {
          var mine = data.by[r.c];
          if (mine && mine.tone === 0) {
            mine.row.fn2 = r.fn;
            mine.row.kw = mine.row.kw.concat(r.kw);
          }
        });
      }
      data.merged = true;
      return data;
    });
  }
  function rank(r, f, words) {
    var names = r.fn + (r.fn2 ? ' | ' + r.fn2 : '');
    if (r.fn === f || r.fn2 === f) return 0;
    if (r.fn.indexOf(f) === 0 || (r.fn2 && r.fn2.indexOf(f) === 0)) return 1;
    if ((' ' + names).indexOf(' ' + f) >= 0) return 2;
    if (r.kw.indexOf(f) >= 0) return 3;
    if (r.kw.some(function (k) { return k.indexOf(f) === 0 || k.indexOf(' ' + f) >= 0; })) return 4;
    var all = names + ' ' + r.kw.join(' ');
    if (words.length > 1 && words.every(function (x) { return all.indexOf(x) >= 0; })) return 5;
    if (names.indexOf(f) >= 0) return 6;
    return 9;
  }
  function searchEmoji(data, q) {
    var f = fold(q);
    if (!f) return [];
    var words = f.split(' '), hits = [];
    data.rows.forEach(function (r) { var k = rank(r, f, words); if (k < 9) hits.push([k, r]); });
    hits.sort(function (a, b) { return a[0] - b[0] || a[1].i - b[1].i; });
    return hits.slice(0, 300).map(function (h) { return h[1]; });
  }
  function toneNow() { var n = +(load('emoji_tone') || 0); return n >= 1 && n <= 5 ? Math.floor(n) : 0; }
  function recent() {
    var list;
    try { list = JSON.parse(load('emoji_recent') || '[]'); } catch (e) { list = []; }
    return Array.isArray(list) ? list.filter(function (x) { return typeof x === 'string' && x.length > 0 && x.length <= 32; }).slice(0, 36) : [];
  }
  function addRecent(text) {
    keep('emoji_recent', JSON.stringify([text].concat(recent().filter(function (x) { return x !== text; })).slice(0, 36)));
  }
  function emoCell(text, row, tone) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'emo-cell';
    b.tabIndex = -1;
    b.textContent = text;
    b.dataset.e = text;
    var label = row ? row.n : text;
    if (row && row.t && tone > 0) label += ', ' + w('rt_tone_' + tone);
    b.setAttribute('aria-label', label);
    if (row && row.t) b.dataset.vars = row.c;
    return b;
  }
  function fillGrid(items, empty, label) {
    var grid = emo.grid;
    grid.textContent = '';
    grid.setAttribute('aria-label', label || '');
    emo.vars.hidden = true;
    if (!items.length) {
      var p = document.createElement('p');
      p.className = 'emo-none';
      p.textContent = empty;
      grid.append(p);
      return;
    }
    var frag = document.createDocumentFragment();
    items.forEach(function (x) { frag.append(emoCell(x.text, x.row, x.tone)); });
    grid.append(frag);
    grid.querySelector('.emo-cell').tabIndex = 0;
    grid.scrollTop = 0;
  }
  function inTone(row, t) { return {text: row.t && t ? row.t[t - 1] : row.c, row: row, tone: row.t ? t : 0}; }
  function showGroup(g) {
    emo.group = g;
    emo.tabs.querySelectorAll('[data-g]').forEach(function (b) {
      var on = b.dataset.g === g;
      b.classList.toggle('on', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
      b.tabIndex = on ? 0 : -1;
    });
    var data = emo.data, t = toneNow();
    if (g === 'recent') {
      fillGrid(recent().map(function (text) {
        var hit = data.by[text];
        return {text: text, row: hit ? hit.row : null, tone: hit ? hit.tone : 0};
      }), w('rt_emoji_recent_none'), w('rt_emoji_g_recent'));
    } else {
      fillGrid((data.groups[g] || []).map(function (r) { return inTone(r, t); }), '', w('rt_emoji_g_' + g));
    }
  }
  function runSearch() {
    var q = emo.q.value.trim();
    if (!q) { showGroup(emo.group || 'smileys'); return; }
    emo.tabs.querySelectorAll('[data-g]').forEach(function (b) { b.classList.remove('on'); b.setAttribute('aria-selected', 'false'); });
    var asked = q;
    bothLanguages(emo.data).then(function (data) {
      if (emo.q.value.trim() !== asked) return;
      var t = toneNow();
      fillGrid(searchEmoji(data, q).map(function (r) { return inTone(r, t); }), w('rt_emoji_none'), w('rt_emoji_results'));
    });
  }
  function markTone() {
    var t = toneNow();
    emo.tones.querySelectorAll('[data-tone]').forEach(function (b) { b.setAttribute('aria-checked', +b.dataset.tone === t ? 'true' : 'false'); });
  }
  function buildEmo() {
    var el = document.createElement('div');
    el.className = 'emo';
    el.hidden = true;
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-label', w('rt_t_emoji'));
    var head = document.createElement('div'), q = document.createElement('input'), x = document.createElement('button');
    head.className = 'emo-head';
    q.type = 'search';
    q.className = 'emo-q';
    q.placeholder = w('rt_emoji_search');
    q.setAttribute('aria-label', w('rt_emoji_search'));
    q.autocomplete = 'off';
    q.spellcheck = false;
    x.type = 'button';
    x.className = 'emo-x';
    x.setAttribute('aria-label', w('rt_emoji_close'));
    x.append(icon('xmark'));
    head.append(icon('magnifying-glass'), q, x);
    var tabs = document.createElement('div');
    tabs.className = 'emo-tabs';
    tabs.setAttribute('role', 'tablist');
    tabs.setAttribute('aria-label', w('rt_t_emoji'));
    Object.keys(GROUP_ICON).forEach(function (g) {
      var b = document.createElement('button'), label = w('rt_emoji_g_' + g);
      b.type = 'button';
      b.className = 'emo-tab';
      b.dataset.g = g;
      b.setAttribute('role', 'tab');
      b.setAttribute('aria-label', label);
      b.title = label;
      b.append(icon(GROUP_ICON[g]));
      tabs.append(b);
    });
    var grid = document.createElement('div');
    grid.className = 'emo-grid';
    grid.setAttribute('role', 'group');
    var foot = document.createElement('div'), name = document.createElement('span'), tones = document.createElement('div');
    foot.className = 'emo-foot';
    name.className = 'emo-name';
    tones.className = 'emo-tones';
    tones.setAttribute('role', 'radiogroup');
    tones.setAttribute('aria-label', w('rt_emoji_tone'));
    for (var i = 0; i <= 5; i++) {
      var tb = document.createElement('button');
      tb.type = 'button';
      tb.className = 'emo-tone emo-tone-' + i;
      tb.dataset.tone = i;
      tb.setAttribute('role', 'radio');
      tb.setAttribute('aria-label', w('rt_tone_' + i));
      tb.title = w('rt_tone_' + i);
      tones.append(tb);
    }
    foot.append(name, tones);
    var vars = document.createElement('div');
    vars.className = 'emo-vars';
    vars.hidden = true;
    vars.setAttribute('role', 'group');
    el.append(head, tabs, grid, foot, vars);
    document.body.append(el);
    emo = {el: el, q: q, tabs: tabs, grid: grid, name: name, tones: tones, vars: vars, group: 'smileys', data: null, timer: 0, held: false};

    q.addEventListener('input', function () { clearTimeout(emo.timer); emo.timer = setTimeout(runSearch, 60); });
    q.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        var first = grid.querySelector('.emo-cell');
        if (first) pickEmoji(first.dataset.e, e.shiftKey);
      } else if (e.key === 'ArrowDown') {
        var cell = grid.querySelector('.emo-cell');
        if (cell) { e.preventDefault(); cell.focus(); }
      } else if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        if (q.value) { q.value = ''; runSearch(); } else closeEmo(true);
      }
    });
    x.addEventListener('click', function () { closeEmo(true); });
    tabs.addEventListener('click', function (e) {
      var b = e.target.closest('[data-g]');
      if (!b) return;
      q.value = '';
      showGroup(b.dataset.g);
    });
    tabs.addEventListener('keydown', function (e) {
      var all = Array.prototype.slice.call(tabs.querySelectorAll('[data-g]')), i = all.indexOf(document.activeElement), next = -1;
      if (e.key === 'ArrowRight') next = (i + 1) % all.length;
      else if (e.key === 'ArrowLeft') next = (i - 1 + all.length) % all.length;
      else if (e.key === 'ArrowDown') { var c = grid.querySelector('.emo-cell'); if (c) { e.preventDefault(); c.focus(); } return; }
      if (next < 0) return;
      e.preventDefault();
      q.value = '';
      showGroup(all[next].dataset.g);
      all[next].focus();
    });
    grid.addEventListener('click', function (e) {
      var c = e.target.closest('.emo-cell');
      if (!c) return;
      if (emo.held) { emo.held = false; return; }
      pickEmoji(c.dataset.e, e.shiftKey);
    });
    grid.addEventListener('contextmenu', function (e) {
      var c = e.target.closest('.emo-cell[data-vars]');
      if (!c) return;
      e.preventDefault();
      openVars(c);
    });
    var holdTimer = 0;
    grid.addEventListener('pointerdown', function (e) {
      var c = e.target.closest('.emo-cell[data-vars]');
      emo.held = false;
      clearTimeout(holdTimer);
      if (!c || e.button !== 0) return;
      holdTimer = setTimeout(function () { emo.held = true; openVars(c); }, 450);
    });
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) { grid.addEventListener(ev, function () { clearTimeout(holdTimer); }); });
    grid.addEventListener('keydown', gridKeys);
    function tell(e) {
      var c = e.target.closest && e.target.closest('.emo-cell');
      if (c) name.textContent = c.getAttribute('aria-label') + (c.dataset.vars ? ' · ' + w('rt_emoji_hold') : '');
    }
    grid.addEventListener('focusin', tell);
    grid.addEventListener('mouseover', tell);
    tones.addEventListener('click', function (e) {
      var b = e.target.closest('[data-tone]');
      if (!b) return;
      keep('emoji_tone', b.dataset.tone);
      markTone();
      if (q.value.trim()) runSearch(); else showGroup(emo.group);
    });
    vars.addEventListener('click', function (e) {
      var b = e.target.closest('[data-e]');
      if (!b) return;
      keep('emoji_tone', b.dataset.tone || '0');
      markTone();
      pickEmoji(b.dataset.e, e.shiftKey);
    });
    vars.addEventListener('keydown', function (e) {
      var all = Array.prototype.slice.call(vars.querySelectorAll('[data-e]')), i = all.indexOf(document.activeElement);
      if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        vars.hidden = true;
        if (emo.varsFrom && emo.varsFrom.isConnected) emo.varsFrom.focus();
      } else if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
        e.preventDefault();
        all[(i + (e.key === 'ArrowRight' ? 1 : all.length - 1)) % all.length].focus();
      }
    });
  }
  // the arrows walk the grid (as many cells in a row as the width holds), Enter picks, Shift+Enter shows the variants
  function gridKeys(e) {
    var cells = Array.prototype.slice.call(emo.grid.querySelectorAll('.emo-cell')), i = cells.indexOf(document.activeElement);
    if (i < 0) return;
    var cols = 1;
    while (cols < cells.length && cells[cols].offsetTop === cells[0].offsetTop) cols++;
    var next = -1;
    if (e.key === 'ArrowRight') next = Math.min(cells.length - 1, i + 1);
    else if (e.key === 'ArrowLeft') next = Math.max(0, i - 1);
    else if (e.key === 'ArrowDown') next = Math.min(cells.length - 1, i + cols);
    else if (e.key === 'ArrowUp') {
      if (i < cols) { e.preventDefault(); emo.q.focus(); return; }
      next = i - cols;
    } else if (e.key === 'Home') next = 0;
    else if (e.key === 'End') next = cells.length - 1;
    else if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      if (e.shiftKey && cells[i].dataset.vars) openVars(cells[i]);
      else pickEmoji(cells[i].dataset.e, false);
      return;
    } else if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      closeEmo(true);
      return;
    }
    if (next < 0) return;
    e.preventDefault();
    cells.forEach(function (c, k) { c.tabIndex = k === next ? 0 : -1; });
    cells[next].focus();
  }
  // the variants of an emoji (its five skin tones) over its cell, as a phone shows them
  function openVars(cell) {
    var hit = emo.data && emo.data.by[cell.dataset.vars];
    if (!hit || !hit.row.t) return;
    var row = hit.row, vars = emo.vars;
    vars.textContent = '';
    vars.setAttribute('aria-label', w('rt_emoji_variants', row.n));
    [row.c].concat(row.t).forEach(function (text, k) {
      var b = emoCell(text, row, k);
      b.removeAttribute('data-vars');
      b.dataset.tone = k;
      b.tabIndex = 0;
      vars.append(b);
    });
    vars.hidden = false;
    var box = emo.el.getBoundingClientRect(), r = cell.getBoundingClientRect();
    vars.style.left = Math.max(4, Math.min(r.left - box.left - vars.offsetWidth / 2 + r.width / 2, box.width - vars.offsetWidth - 4)) + 'px';
    vars.style.top = Math.max(4, r.top - box.top - vars.offsetHeight - 4) + 'px';
    emo.varsFrom = cell;
    vars.querySelector('[data-e]').focus();
  }
  function placeEmo() {
    if (!emo || emo.el.hidden || !emo.btn) return;
    var el = emo.el, r = emo.btn.getBoundingClientRect(), vw = window.innerWidth, vh = window.innerHeight;
    if (vw <= 640) {
      el.classList.add('sheet');
      el.style.left = el.style.top = '';
      return;
    }
    el.classList.remove('sheet');
    if (r.bottom < 0 || r.top > vh) { closeEmo(false); return; }
    var width = el.offsetWidth, height = el.offsetHeight;
    var left = Math.min(Math.max(8, r.left), vw - width - 8), top = r.bottom + 6;
    if (top + height > vh - 8) top = r.top - height - 6 >= 8 ? r.top - height - 6 : Math.max(8, vh - height - 8);
    el.style.left = left + 'px';
    el.style.top = top + 'px';
  }
  function openEmoji(ed, btn) {
    if (!btn) return;
    if (!emo) buildEmo();
    if (!emo.el.hidden && emo.btn === btn) { closeEmo(true); return; }
    closeEmo(false);
    emo.ed = ed;
    emo.ta = areaOf(ed);
    emo.btn = btn;
    btn.setAttribute('aria-haspopup', 'dialog');
    btn.setAttribute('aria-expanded', 'true');
    emo.el.hidden = false;
    emo.q.value = '';
    emo.name.textContent = '';
    markTone();
    if (!emo.data) {
      emo.grid.textContent = '';
      var wait = document.createElement('p');
      wait.className = 'emo-none';
      wait.textContent = w('rt_loading');
      emo.grid.append(wait);
    }
    placeEmo();
    emojiFile(D.lang).then(function (data) {
      if (emo.el.hidden || emo.btn !== btn) return;
      if (!data) {
        emo.grid.textContent = '';
        var p = document.createElement('p');
        p.className = 'emo-none';
        p.textContent = w('failed');
        emo.grid.append(p);
        return;
      }
      emo.data = data;
      showGroup(recent().length ? 'recent' : 'smileys');
      placeEmo();
      if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) emo.grid.querySelector('.emo-cell') && emo.grid.querySelector('.emo-cell').focus();
      else emo.q.focus();
    });
  }
  function closeEmo(focusBack) {
    if (!emo || emo.el.hidden) return;
    emo.el.hidden = true;
    emo.vars.hidden = true;
    if (emo.btn) emo.btn.setAttribute('aria-expanded', 'false');
    if (focusBack && emo.ta && emo.ta.isConnected) emo.ta.focus();
  }
  // an emoji goes in where the caret is; one that would pass the limit is refused, not cut
  function pickEmoji(text, stay) {
    var ta = emo.ta, ed = emo.ed;
    if (!ta || !ta.isConnected) { closeEmo(false); return; }
    var L = limits(ed), s = ta.selectionStart, e = ta.selectionEnd;
    var after = chars(ta.value) - chars(ta.value.slice(s, e)) + chars(text);
    if (L.max && after > L.max) { say(w('rt_too_long', num(after), num(L.max)), true, emo.btn); return; }
    addRecent(text);
    var back = document.activeElement;
    put(ta, text, text.length);
    if (stay) { emo.vars.hidden = true; if (back && back.isConnected && emo.el.contains(back)) back.focus(); }
    else closeEmo(false);
  }

  // ---------------- mentions ----------------

  var hint = null, hintTimer = 0, hintCtrl = null;
  function hintsBox() {
    var box = document.getElementById('soc-hints');
    if (box) return box;
    box = document.createElement('ul');
    box.id = 'soc-hints';
    box.className = 'soc-hints';
    box.setAttribute('role', 'listbox');
    box.setAttribute('aria-label', w('rt_hints'));
    box.hidden = true;
    document.body.append(box);
    // a click on a hint keeps the focus in the field
    box.addEventListener('mousedown', function (e) { e.preventDefault(); });
    box.addEventListener('click', function (e) {
      var li = e.target.closest('[role=option]');
      if (li && hint) chooseHint(+li.dataset.i);
    });
    return box;
  }
  // "@" and at least two letters right before the caret
  function mentionAt(ta) {
    var pos = ta.selectionStart;
    if (pos !== ta.selectionEnd) return null;
    var from = Math.max(0, pos - 40), before = (from > 0 ? '\u0001' : '') + ta.value.slice(from, pos);
    var m = /(^|[\s(>[])@([^\s@"#[\]()<>]{2,32})$/.exec(before);
    return m ? {start: pos - m[2].length - 1, q: m[2]} : null;
  }
  function hintInput(ed, ta) {
    var at = mentionAt(ta);
    clearTimeout(hintTimer);
    if (!at) { closeHints(); return; }
    if (hint && hint.ta === ta && hint.q === at.q && !hint.box.hidden) return;
    hintTimer = setTimeout(function () { askHints(ed, ta, at); }, 200);
  }
  function askHints(ed, ta, at) {
    if (hintCtrl) hintCtrl.abort();
    hintCtrl = window.AbortController ? new AbortController() : null;
    var params = {f: 'names', who: at.q}, sec = ed.closest('.cmt-section');
    if (sec) { params.kind = sec.dataset.cmtKind; params.target = sec.dataset.cmtTarget; }
    var talk = ed.closest('[data-pm-main]');
    if (talk && +talk.dataset.pmWith > 0) params.with = talk.dataset.pmWith;
    ask(talkUrl(params), hintCtrl ? hintCtrl.signal : undefined).then(function (j) {
      var now = mentionAt(ta);
      if (!now || now.q !== at.q || document.activeElement !== ta) return;
      showHints(ta, now, j.people || []);
    }).catch(function () { /* no hints: the text is written by hand */ });
  }
  // where the caret is drawn: a copy of the field's text in an invisible box of the same look
  function caretPoint(ta, pos) {
    var cs = window.getComputedStyle(ta), m = document.createElement('div');
    ['boxSizing', 'width', 'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth', 'paddingTop', 'paddingRight', 'paddingBottom',
      'paddingLeft', 'fontStyle', 'fontVariant', 'fontWeight', 'fontStretch', 'fontSize', 'lineHeight', 'fontFamily', 'textAlign', 'textTransform',
      'textIndent', 'letterSpacing', 'wordSpacing', 'tabSize'].forEach(function (p) { m.style[p] = cs[p]; });
    m.style.position = 'absolute';
    m.style.visibility = 'hidden';
    m.style.whiteSpace = 'pre-wrap';
    m.style.overflowWrap = 'break-word';
    m.style.top = '0';
    m.style.left = '-9999px';
    m.textContent = ta.value.slice(0, pos);
    var mark = document.createElement('span');
    mark.textContent = '​';
    m.append(mark);
    document.body.append(m);
    var r = ta.getBoundingClientRect(), line = parseFloat(cs.lineHeight) || 20;
    var point = {x: r.left + mark.offsetLeft - ta.scrollLeft, y: r.top + mark.offsetTop - ta.scrollTop + line};
    m.remove();
    point.y = Math.min(Math.max(point.y, r.top + line), r.bottom);
    return point;
  }
  function showHints(ta, at, people) {
    var box = hintsBox();
    box.textContent = '';
    if (!people.length) { closeHints(); return; }
    hint = {box: box, ta: ta, at: at.start, q: at.q, people: people, active: 0};
    people.forEach(function (p, i) {
      var li = document.createElement('li'), av = document.createElement('span'), nm = document.createElement('span');
      li.id = 'soc-hint-' + i;
      li.setAttribute('role', 'option');
      li.dataset.i = i;
      av.className = 'soc-av soc-av-' + ((+p.av || 0) % 8);
      av.setAttribute('aria-hidden', 'true');
      av.textContent = p.letter || '?';
      nm.className = 'soc-hint-name';
      nm.textContent = p.name;
      li.append(av, nm);
      if (p.server) {
        var sv = document.createElement('span');
        sv.className = 'soc-srv';
        sv.textContent = p.server;
        li.append(sv);
      }
      box.append(li);
    });
    box.hidden = false;
    markHint(0);
    ta.setAttribute('aria-controls', 'soc-hints');
    ta.setAttribute('aria-expanded', 'true');
    placeHints();
  }
  function placeHints() {
    if (!hint || hint.box.hidden) return;
    var p = caretPoint(hint.ta, hint.at), box = hint.box, vw = window.innerWidth, vh = window.innerHeight;
    var width = box.offsetWidth, height = box.offsetHeight, top = p.y + 4;
    if (top + height > vh - 8 && p.y - height - 28 > 8) top = p.y - height - 28;
    box.style.left = Math.max(8, Math.min(p.x, vw - width - 8)) + 'px';
    box.style.top = Math.max(8, top) + 'px';
  }
  function markHint(i) {
    if (!hint) return;
    hint.active = i;
    hint.box.querySelectorAll('[role=option]').forEach(function (li, k) { li.setAttribute('aria-selected', k === i ? 'true' : 'false'); });
    hint.ta.setAttribute('aria-activedescendant', 'soc-hint-' + i);
  }
  function chooseHint(i) {
    if (!hint || !hint.people[i]) return;
    var p = hint.people[i], ta = hint.ta, name = String(p.name).replace(/"/g, "'");
    var token = '@"' + name + '"#m' + p.id + ' ';
    ta.setSelectionRange(hint.at, ta.selectionStart);
    closeHints();
    put(ta, token, token.length);
  }
  function closeHints() {
    if (hintCtrl) { hintCtrl.abort(); hintCtrl = null; }
    if (!hint) return;
    hint.box.hidden = true;
    hint.ta.removeAttribute('aria-activedescendant');
    hint.ta.setAttribute('aria-expanded', 'false');
    hint = null;
  }
  function hintKeys(e) {
    var n = hint.people.length;
    if (e.key === 'ArrowDown') { e.preventDefault(); markHint((hint.active + 1) % n); return true; }
    if (e.key === 'ArrowUp') { e.preventDefault(); markHint((hint.active - 1 + n) % n); return true; }
    if ((e.key === 'Enter' && !e.ctrlKey && !e.metaKey) || e.key === 'Tab') { e.preventDefault(); chooseHint(hint.active); return true; }
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeHints(); return true; }
    return false;
  }

  // ---------------- comments ----------------

  var cmtTemplate = null, formCount = 0;
  function setButtonText(btn, text) {
    if (!btn || !text) return;
    var i = btn.querySelector('i');
    btn.textContent = '';
    if (i) btn.append(i);
    btn.append(document.createTextNode(text));
  }
  // A form of a comment made from the one at the top of the section (as the page drew it, before the editor was set up)
  function newForm(op, o) {
    if (!cmtTemplate) return null;
    var f = cmtTemplate.cloneNode(true), id = 'cmt-js-' + (++formCount);
    f.removeAttribute('data-cmt-root');
    f.setAttribute('data-cmt-form', op);
    f.querySelector('input[name=op]').value = op;
    var ed = f.querySelector('[data-rt-editor]'), ta = f.querySelector('.rt-input'), label = f.querySelector('.rt-label'), bar = f.querySelector('.rt-bar');
    ta.id = id;
    if (label) label.htmlFor = id;
    if (bar) bar.setAttribute('aria-controls', id);
    ta.rows = 4;
    ta.removeAttribute('autofocus');
    ta.value = ta.defaultValue = o.value || '';
    if (o.placeholder) ta.placeholder = o.placeholder;
    function hidden(name, value) {
      var i = f.querySelector('input[type=hidden][name=' + name + ']');
      if (!i) {
        i = document.createElement('input');
        i.type = 'hidden';
        i.name = name;
        f.prepend(i);
      }
      i.value = value;
    }
    if (o.parent) hidden('parent', o.parent);
    if (o.id) hidden('id', o.id);
    if (o.format) {
      var pick = f.querySelector('[data-rt-format-pick]'), fixed = f.querySelector('input[name=format]');
      if (pick) pick.value = o.format;
      else if (fixed) fixed.value = o.format;
      ed.dataset.rtKeepFormat = '1';
    }
    var foot = f.querySelector('.cmt-form-bar');
    if (o.reason) {
      var lab = document.createElement('label'), cap = document.createElement('span'), input = document.createElement('input');
      lab.className = 'cmt-reason';
      cap.textContent = w('cmt_edit_reason');
      input.name = 'reason';
      input.maxLength = 255;
      lab.append(cap, input);
      foot.before(lab);
    }
    setButtonText(f.querySelector('button[type=submit]'), o.send);
    var cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.setAttribute('data-cmt-cancel', '');
    cancel.textContent = w('confirm_cancel');
    f.querySelector('button[type=submit]').after(cancel);
    return f;
  }
  function mainOf(art) { return art.querySelector(':scope > .cmt-main'); }
  function inline(art, kind) { return mainOf(art).querySelector(':scope > .cmt-inline[data-for=' + kind + ']'); }
  function openReply(art, id) {
    var open = inline(art, 'reply');
    if (open) { open.querySelector('.rt-input').focus(); return true; }
    var f = newForm('cmt_post', {parent: id, placeholder: w('cmt_reply_ph'), send: w('cmt_send_reply')});
    if (!f) return false;
    var box = document.createElement('div');
    box.className = 'cmt-inline';
    box.dataset.for = 'reply';
    box.append(f);
    mainOf(art).append(box);
    prepare(box);
    box.querySelector('.rt-input').focus();
    return true;
  }
  function openEdit(art, id, link) {
    var open = inline(art, 'edit');
    if (open) { open.querySelector('.rt-input').focus(); return true; }
    if (!cmtTemplate) return false;
    link.setAttribute('aria-busy', 'true');
    ask(talkUrl({f: 'cmt_source', id: id})).then(function (j) {
      var f = newForm('cmt_edit', {id: id, value: j.body || '', format: j.format, reason: !!j.mod, send: w('cmt_save')});
      var main = mainOf(art), box = document.createElement('div');
      box.className = 'cmt-inline';
      box.dataset.for = 'edit';
      box.append(f);
      var head = main.querySelector(':scope > .cmt-head');
      if (head) head.after(box); else main.prepend(box);
      main.querySelectorAll(':scope > .cmt-body, :scope > .cmt-blocked, :scope > .cmt-bar').forEach(function (el) { el.hidden = true; });
      prepare(box);
      var ta = box.querySelector('.rt-input');
      ta.focus();
      ta.setSelectionRange(ta.value.length, ta.value.length);
      grow(ta);
    }).catch(function (err) { say(err.message, true, link); }).then(function () { link.removeAttribute('aria-busy'); });
    return true;
  }
  function cancelInline(btn) {
    var box = btn.closest('.cmt-inline'), art = btn.closest('article.cmt');
    if (!box) return;
    box.remove();
    if (art) mainOf(art).querySelectorAll(':scope > [hidden]').forEach(function (el) {
      if (el.matches('.cmt-body, .cmt-blocked, .cmt-bar')) el.hidden = false;
    });
  }
  function firstArticle(html) { return fragment(html || '').querySelector('article.cmt'); }
  function replaceMain(art, html) {
    var fresh = firstArticle(html);
    if (!fresh) return;
    var main = mainOf(art), next = fresh.querySelector(':scope > .cmt-main'), folded = art.classList.contains('cmt-folded'), focus = art.classList.contains('cmt-focus');
    if (main && next) {
      main.replaceWith(next);
      prepare(next);
    }
    art.className = fresh.className;
    art.classList.toggle('cmt-folded', folded);
    art.classList.toggle('cmt-focus', focus);
  }
  // the line of a thread counts its replies: the first reply sent from here draws it, the last one deleted takes it away
  function countReplies(art, d) {
    var rail = art && art.querySelector(':scope > .cmt-rail');
    if (!rail) return;
    var b = rail.querySelector('.cmt-fold'), n = Math.max(0, (b ? +b.dataset.n || 0 : 0) + d);
    if (n === 0) { if (b && !art.classList.contains('cmt-folded')) b.remove(); return; }
    if (!b) {
      b = document.createElement('button');
      b.type = 'button';
      b.className = 'cmt-fold';
      b.setAttribute('aria-expanded', 'true');
      b.setAttribute('aria-controls', 'ck' + art.dataset.cmt);
      rail.append(b);
    }
    b.dataset.n = n;
    var label = w(art.classList.contains('cmt-folded') ? 'cmt_unfold' : 'cmt_fold', n);
    b.setAttribute('aria-label', label);
    b.dataset.tip = label;
  }
  function flash(node) {
    node.classList.add('cmt-flash');
    if (node.scrollIntoView) node.scrollIntoView({block: 'nearest', behavior: window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
    setTimeout(function () { node.classList.remove('cmt-flash'); }, 2200);
  }
  function bumpCount(sec, d) {
    var h = sec && sec.querySelector('#comments-title');
    if (!h || !d) return;
    var c = h.querySelector('.tab-count'), n = (c ? +c.textContent.replace(/\D/g, '') : 0) + d;
    if (n <= 0) { if (c) c.remove(); return; }
    if (!c) {
      c = document.createElement('span');
      c.className = 'tab-count';
      h.append(c);
    }
    c.textContent = num(n);
  }
  function busy(f, on) {
    f.setAttribute('aria-busy', on ? 'true' : 'false');
    f.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = on; });
  }
  function sendComment(f, btn) {
    if (f.getAttribute('aria-busy') === 'true') return;
    var ed = f.querySelector('[data-rt-editor]'), ta = ed && areaOf(ed);
    if (ed) {
      var problem = problemOf(ed);
      if (problem) { say(problem, true, ta); ta.focus(); return; }
      if (!ta.value.trim()) { if (ed.classList.contains('previewing')) switchTab(ed, 'write'); ta.focus(); return; }
    }
    var body = new FormData(f), op = body.get('op'), sec = f.closest('.cmt-section');
    busy(f, true);
    send(f.action, body).then(function (j) {
      if (op === 'cmt_edit') {
        var art = document.getElementById('c' + body.get('id'));
        if (art && j.html) replaceMain(art, j.html);
      } else if (body.get('parent')) {
        var parent = document.getElementById('c' + body.get('parent')), node = firstArticle(j.html);
        if (parent && node) {
          var kids = parent.querySelector(':scope > .cmt-kids');
          kids.insertBefore(node, kids.querySelector(':scope > .cmt-more'));
          countReplies(parent, 1);
          prepare(node);
          flash(node);
        }
        var box = f.closest('.cmt-inline');
        if (box) box.remove();
        if (j.state === 'visible') bumpCount(sec, 1);
      } else {
        var list = sec.querySelector('[data-cmt-list]'), fresh = firstArticle(j.html), empty = sec.querySelector('.cmt-empty');
        if (!list) {
          list = document.createElement('div');
          list.className = 'cmt-list';
          list.setAttribute('data-cmt-list', '');
          f.after(list);
        }
        if (empty) empty.remove();
        if (fresh) {
          list.prepend(fresh);
          prepare(fresh);
          flash(fresh);
        }
        ta.value = ta.defaultValue = '';
        if (ed.classList.contains('previewing')) switchTab(ed, 'write');
        countText(ed);
        grow(ta);
        if (j.state === 'visible') bumpCount(sec, 1);
      }
      say(j.message, false, btn && btn.isConnected ? btn : null);
    }).catch(function (err) {
      say(err.message, true, btn || ta);
    }).then(function () { busy(f, false); });
  }
  function showVote(f, j) {
    var score = f.querySelector('.cmt-score');
    [['.cmt-vote-up', 1], ['.cmt-vote-down', -1]].forEach(function (p) {
      var b = f.querySelector(p[0]), on = j.vote === p[1];
      if (!b) return;
      b.classList.toggle('on', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.value = on ? 0 : p[1];
    });
    if (score) {
      score.textContent = num(j.score);
      score.className = 'cmt-score' + (j.score > 0 ? ' up' : (j.score < 0 ? ' down' : ''));
      if (j.words) score.title = j.words;
    }
  }
  function sendVote(f, btn) {
    if (!btn || f.getAttribute('aria-busy') === 'true') return;
    var body = new FormData(f);
    body.set('vote', btn.value);
    f.setAttribute('aria-busy', 'true');
    send(f.action, body).then(function (j) { showVote(f, j); })
      .catch(function (err) { say(err.message, true, btn); })
      .then(function () { f.setAttribute('aria-busy', 'false'); });
  }
  // the other forms of a comment: delete (asked first), approve, remove with a reason, restore
  function sendOp(f, btn) {
    if (f.getAttribute('aria-busy') === 'true') return;
    var op = (f.querySelector('input[name=op]') || {}).value || '';
    function go() {
      var body = new FormData(f), art = f.closest('article.cmt'), sec = f.closest('.cmt-section');
      if (btn && btn.name) body.set(btn.name, btn.value);
      busy(f, true);
      send(f.action, body).then(function (j) {
        if (j.gone && art) {
          var up = art.parentElement && art.parentElement.closest('article.cmt');
          art.remove();
          countReplies(up, -1);
        }
        else if (j.html && art) replaceMain(art, j.html);
        bumpCount(sec, {cmt_delete: -1, cmt_remove: -1, cmt_restore: 1, cmt_approve: 1}[op] || 0);
        say(j.message, false, art && art.isConnected ? art.querySelector('.cmt-head') : null);
      }).catch(function (err) { say(err.message, true, btn); }).then(function () { busy(f, false); });
    }
    var text = f.getAttribute('data-soc-confirm');
    if (text) question({text: text, ok: btn ? btn.textContent.trim() : '', danger: true}).then(function (yes) { if (yes) go(); });
    else go();
  }
  function moreReplies(a) {
    if (a.getAttribute('aria-busy') === 'true') return;
    a.setAttribute('aria-busy', 'true');
    ask(talkUrl({f: 'cmt_more', parent: a.dataset.cmtMore, after: a.dataset.cmtAfter || 0})).then(function (j) {
      var frag = fragment(j.html || ''), nodes = Array.prototype.slice.call(frag.children);
      a.replaceWith(frag);
      nodes.forEach(prepare);
    }).catch(function (err) {
      a.removeAttribute('aria-busy');
      say(err.message, true, a);
    });
  }
  function moreRoots(a) {
    var sec = a.closest('.cmt-section'), list = sec && sec.querySelector('[data-cmt-list]');
    if (!list || a.getAttribute('aria-busy') === 'true') return;
    var shown = Array.prototype.map.call(list.querySelectorAll(':scope > article.cmt'), function (x) { return x.dataset.cmt; });
    a.setAttribute('aria-busy', 'true');
    // the last thread shown is where the next ones start (in the order of the list); the list itself for an older server
    ask(talkUrl({f: 'cmt_more', kind: sec.dataset.cmtKind, target: sec.dataset.cmtTarget, sort: sec.dataset.cmtSort || '',
      after: shown.length ? shown[shown.length - 1] : '', exclude: shown.join(',')}))
      .then(function (j) {
        var frag = fragment(j.html || ''), nodes = Array.prototype.slice.call(frag.children);
        list.append(frag);
        nodes.forEach(prepare);
        a.removeAttribute('aria-busy');
        if (!j.more) {
          var row = a.parentElement;
          a.remove();
          if (row && row.classList.contains('cmt-pages') && !row.children.length) row.remove();
        }
      }).catch(function (err) {
        a.removeAttribute('aria-busy');
        say(err.message, true, a);
      });
  }
  function foldThread(btn) {
    var art = btn.closest('article.cmt'), kids = document.getElementById(btn.getAttribute('aria-controls'));
    if (!art) return;
    var folded = art.classList.toggle('cmt-folded'), n = btn.dataset.n || '', label = w(folded ? 'cmt_unfold' : 'cmt_fold', n);
    if (kids) kids.hidden = folded;
    btn.setAttribute('aria-expanded', folded ? 'false' : 'true');
    btn.setAttribute('aria-label', label);
    btn.dataset.tip = label;
    var head = mainOf(art).querySelector(':scope > .cmt-head'), mark = head && head.querySelector('.cmt-folded-n');
    if (folded && head && !mark) {
      mark = document.createElement('span');
      mark.className = 'cmt-folded-n';
      mark.setAttribute('aria-hidden', 'true');
      mark.textContent = '+' + n;
      head.append(mark);
    } else if (!folded && mark) mark.remove();
  }

  // ---------------- what a new part of the page needs ----------------

  function spoilerOn(s) {
    if (s.hasAttribute('role')) return;
    s.setAttribute('role', 'button');
    s.tabIndex = 0;
    s.setAttribute('aria-expanded', 'false');
    s.setAttribute('aria-label', w('rt_spoiler_show'));
  }
  function spoilerToggle(s) {
    var open = s.classList.toggle('open');
    s.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) s.removeAttribute('aria-label'); else s.setAttribute('aria-label', w('rt_spoiler_show'));
  }
  function prepare(node) {
    if (!node || !node.querySelectorAll) return;
    node.querySelectorAll('.cmt-fold[hidden]').forEach(function (b) { b.hidden = false; });
    node.querySelectorAll('[data-rt-editor]').forEach(initEditor);
    node.querySelectorAll('.rt-ispoiler').forEach(spoilerOn);
  }

  // ---------------- the listeners (one of each kind for the whole page) ----------------

  document.addEventListener('mousedown', function (e) {
    // the buttons of the bar keep the caret in the field (a keyboard reaches them with Tab as well)
    if (e.target instanceof Element && e.target.closest('.rt-tool, .rt-menu [role=menuitem]')) e.preventDefault();
  });
  document.addEventListener('pointerdown', function (e) {
    var t = e.target instanceof Element ? e.target : null;
    if (!t) return;
    if (!t.closest('.rt-menu, .rt-tool[aria-haspopup=menu]')) closeMenus();
    if (emo && !emo.el.hidden && !emo.el.contains(t) && !(emo.btn && emo.btn.contains(t))) closeEmo(false);
    if (hint && !hint.box.contains(t) && t !== hint.ta) closeHints();
  });
  document.addEventListener('click', function (e) {
    var t = e.target instanceof Element ? e.target : null;
    if (!t) return;
    var x;
    // a submit button while the preview shows: back to the field first (a hidden required field stops the form)
    if ((x = t.closest('form button[type=submit]'))) {
      var pre = x.form && x.form.querySelector('.rt-editor.previewing');
      if (pre) switchTab(pre, 'write');
    }
    if ((x = t.closest('.rt-tab'))) { switchTab(editorOf(x), x.getAttribute('data-rt-tab')); return; }
    if ((x = t.closest('.rt-menu [data-rt-v]'))) {
      var menu = x.closest('.rt-menu');
      closeMenus();
      tool(editorOf(x), menu.getAttribute('data-rt-menu'), x.getAttribute('data-rt-v'), menu.previousElementSibling);
      return;
    }
    if ((x = t.closest('.rt-tool'))) {
      if (x.getAttribute('aria-haspopup') === 'menu') {
        if (x.getAttribute('aria-expanded') === 'true') closeMenus(); else openMenu(x, false);
      } else tool(editorOf(x), x.getAttribute('data-rt'), null, x);
      return;
    }
    // a hidden word of a spoiler: the first click shows it (a link in it is followed only once it shows)
    if ((x = t.closest('.rt-ispoiler'))) {
      if (!x.classList.contains('open')) { e.preventDefault(); spoilerToggle(x); return; }
      if (!t.closest('a')) { spoilerToggle(x); return; }
    }
    // a player's link to another site: asked first (a click with a modifier opens it as the browser does)
    if ((x = t.closest('a.rt-link[data-external]')) && !e.defaultPrevented && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) {
      e.preventDefault();
      var href = x.href;
      question({title: w('soc_leave_title'), text: w('soc_leave_text', href), ok: w('soc_leave_go')}).then(function (yes) {
        if (yes) window.open(href, '_blank', 'noopener,noreferrer');
      });
      return;
    }
    // "Report" under a comment or beside a message: its window (a click with a modifier opens the page of the form)
    if ((x = t.closest('a.crep-btn[data-crep]')) && !e.defaultPrevented && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) {
      e.preventDefault();
      reportOpen(x);
      return;
    }
    if (!t.closest('.cmt-section')) return;
    if ((x = t.closest('[data-cmt-cancel]')) && x.tagName === 'BUTTON') { cancelInline(x); return; }
    if ((x = t.closest('.cmt-fold'))) { foldThread(x); return; }
    if ((x = t.closest('.cmt-folded-n'))) {
      var folded = x.closest('article.cmt'), line = folded && folded.querySelector(':scope > .cmt-rail .cmt-fold');
      if (line) foldThread(line);
      return;
    }
    var art = t.closest('article.cmt');
    if ((x = t.closest('[data-cmt-reply]')) && art) { if (openReply(art, x.getAttribute('data-cmt-reply'))) e.preventDefault(); return; }
    if ((x = t.closest('[data-cmt-edit]')) && art) { if (openEdit(art, x.getAttribute('data-cmt-edit'), x)) e.preventDefault(); return; }
    if ((x = t.closest('[data-cmt-share]'))) {
      e.preventDefault();
      var link = new URL(x.getAttribute('data-cmt-share'), location.href).href, from = x;
      (typeof copyText === 'function' ? copyText(link) : Promise.reject(new Error('copy'))).then(function () { say(w('cmt_link_copied'), false, from); },
        function () { location.href = link; });
      return;
    }
    if ((x = t.closest('a.cmt-more[data-cmt-more]'))) { e.preventDefault(); moreReplies(x); return; }
    if ((x = t.closest('[data-cmt-more-roots]'))) { e.preventDefault(); moreRoots(x); }
  });
  document.addEventListener('keydown', function (e) {
    var t = e.target instanceof Element ? e.target : null;
    if (!t) return;
    if (t.matches('.rt-input')) { inputKeys(e, t); return; }
    if (t.closest('.rt-menu')) { menuKeys(e, t); return; }
    if (t.closest('.rt-bar')) { barKeys(e, t); return; }
    if (t.matches('.rt-ispoiler') && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); spoilerToggle(t); return; }
    if (e.key === 'Escape' && emo && !emo.el.hidden && emo.el.contains(t)) { e.preventDefault(); closeEmo(true); }
  });
  document.addEventListener('input', function (e) {
    var t = e.target;
    if (!(t instanceof Element) || !t.matches('.rt-input')) return;
    var ed = editorOf(t);
    if (!ed) return;
    countText(ed);
    grow(t);
    hintInput(ed, t);
    if (pm && pm.main && pm.main.contains(t) && t.value.trim() !== '') pmTyping();
  });
  document.addEventListener('change', function (e) {
    var t = e.target;
    if (!(t instanceof Element) || !t.matches('[data-rt-format-pick]')) return;
    var ed = editorOf(t);
    keep('rt_format', t.value);
    applyFormat(ed);
    if (ed.classList.contains('previewing')) renderPreview(ed);
  });
  document.addEventListener('focusout', function (e) {
    if (hint && e.target === hint.ta) setTimeout(function () { if (hint && document.activeElement !== hint.ta) closeHints(); }, 150);
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || !(f instanceof HTMLFormElement) || !f.closest('.cmt-section')) return;
    if (f.matches('form.cmt-form')) { e.preventDefault(); sendComment(f, e.submitter); return; }
    if (f.matches('form.cmt-votes')) { e.preventDefault(); sendVote(f, e.submitter); return; }
    if (f.matches('form.cmt-op')) { e.preventDefault(); sendOp(f, e.submitter); }
  });
  // the forms of the messages (POST: a message, an operation, a block); the searches there are GET forms of their own
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!pm || e.defaultPrevented || !(f instanceof HTMLFormElement) || !pm.box.contains(f) || (f.getAttribute('method') || '').toLowerCase() !== 'post') return;
    if (f.matches('form[data-pm-form]')) { e.preventDefault(); pmSend(f, e.submitter); return; }
    if (f.querySelector('input[name=op]')) { e.preventDefault(); pmOp(f, e.submitter); }
  }, true);
  // the friendship and the block of a player (its page, the friends tab)
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || !(f instanceof HTMLFormElement) || !f.matches('form.soc-op') || (pm && pm.box.contains(f))) return;
    e.preventDefault();
    socOp(f, e.submitter);
  }, true);
  // a text not sent yet is not lost by leaving the page without a question (a form that goes the plain way is let through)
  var leaving = false;
  document.addEventListener('submit', function (e) { if (!e.defaultPrevented) leaving = true; });
  window.addEventListener('beforeunload', function (e) {
    if (leaving) return;
    var unsent = Array.prototype.some.call(document.querySelectorAll('.rt-input'), function (ta) {
      return ta.value.trim() !== '' && ta.value !== ta.defaultValue;
    });
    if (!unsent) return;
    e.preventDefault();
    e.returnValue = '';
  });
  window.addEventListener('pageshow', function () { leaving = false; });
  window.addEventListener('resize', function () { closeMenus(); placeEmo(); placeHints(); });
  window.addEventListener('scroll', function (e) {
    if (!(e.target instanceof Element && e.target.closest('.rt-menu'))) closeMenus();
    placeEmo();
    if (hint) placeHints();
  }, true);

  // ---------------- the pulse of the badges ----------------

  // One tab of the browser asks (a lease in localStorage, taken by a visible tab), the others take its answer from
  // the storage event: the counts of the menu, the title of the tab; soc:pulse tells the rest of the page (messages).
  var title = document.title;
  function badge(key, n, words) {
    document.querySelectorAll('a[data-nav="' + key + '"]').forEach(function (a) {
      var c = a.querySelector('.nav-count');
      if (!(n > 0)) { if (c) c.remove(); return; }
      if (!c) {
        c = document.createElement('span');
        c.className = 'nav-count';
        a.append(c);
      }
      c.title = w(words, n);
      c.textContent = '';
      var sr = document.createElement('span');
      sr.className = 'sr-only';
      sr.textContent = ': ';
      c.append(sr, document.createTextNode(n > 99 ? '99+' : String(n)));
    });
  }
  function applyPulse(j) {
    if (!j || !j.signed) return;
    badge('messages', +j.pm || 0, 'pm_unread');
    badge('notifications', +j.nt || 0, 'nt_unread');
    if (j.mod !== undefined) badge('moderate', +j.mod || 0, 'mod_open_count');
    var total = (+j.pm || 0) + (+j.nt || 0);
    document.title = (total > 0 ? '(' + (total > 99 ? '99+' : total) + ') ' : '') + title;
    var toggle = document.querySelector('.menu-toggle');
    if (toggle) toggle.classList.toggle('has-news', !!document.querySelector('.user-nav .nav-count'));
    document.dispatchEvent(new CustomEvent('soc:pulse', {detail: j}));
  }
  // One tab of the browser asks at a time (zs_pulse: which, until when, its rank). A member who hears the sounds is
  // asked also while the site is in a hidden tab (the sounds matter most then); a tab of a higher rank takes the turn:
  // a shown tab before a hidden one, then a tab the member has clicked in (the browser lets only such a tab play).
  function pulse() {
    if (!D.signed || !(+D.live > 0)) return;
    var me = Math.random().toString(36).slice(2), period = Math.max(15, +D.live) * 1000, timer = 0, stopped = false, first = period;
    var asked = 0, busy = 0, shownAt = 0;
    function rank() {
      var ua = navigator.userActivation;
      return (document.hidden ? 0 : 2) + (!ua || ua.hasBeenActive ? 1 : 0);
    }
    function lease() {
      try {
        var l = JSON.parse(window.localStorage.getItem('zs_pulse') || 'null'), now = Date.now(), r = rank();
        if (l && l.id !== me && l.until > now && r <= (l.rank === undefined ? 3 : +l.rank)) return false;
        window.localStorage.setItem('zs_pulse', JSON.stringify({id: me, until: now + period * 1.5, rank: r}));
      } catch (e) { /* without the storage every tab asks for itself */ }
      return true;
    }
    function release() {
      try {
        var l = JSON.parse(window.localStorage.getItem('zs_pulse') || 'null');
        if (l && l.id === me) forget('pulse');
      } catch (e) { /* nothing to give back */ }
    }
    // the counts of the newest question shown so far (its time of asking, also for the other tabs): an answer that
    // comes late never puts older counts back
    function show(j, at) {
      if (at < shownAt) return false;
      shownAt = at;
      applyPulse(j);
      return true;
    }
    function tick() {
      clearTimeout(timer);
      timer = setTimeout(tick, period);
      if (stopped || (document.hidden && !snd.cfg) || !lease()) return;
      // one question at a time (one that hangs for two periods is given up)
      if (busy && Date.now() - busy < period * 2) return;
      var seq = ++asked, at = Date.now();
      busy = at;
      ask(talkUrl({f: 'pulse'})).then(function (j) {
        if (seq !== asked) return;
        busy = 0;
        if (!show(j, at)) return;
        keep('pulse_data', JSON.stringify({at: at, d: j}));
        if (!j.signed) stopped = true;
        // what came is heard in the tab that asked (lib/sounds.php)
        sndObserve(j);
      }).catch(function (err) {
        if (seq !== asked) return;
        busy = 0;
        // 7.7.0 (audit WWW-13): a 503 of a database away for a moment asks again later (four periods, at least what it
        // asked for); only a sign-out or the community switched off end it
        if ([401, 403, 404].indexOf(err.status) >= 0 || err.off) stopped = true;
        else if (err.status === 503) { clearTimeout(timer); timer = setTimeout(tick, Math.max(err.retry * 1000 || 0, period * 4)); }
        else if (err.retry > 0) { clearTimeout(timer); timer = setTimeout(tick, err.retry * 1000); }
      });
    }
    window.addEventListener('storage', function (e) {
      if (e.key !== 'zs_pulse_data' || !e.newValue) return;
      try {
        var p = JSON.parse(e.newValue);
        show(p.d, +p.at || 0);
      } catch (x) { /* a broken entry: the next one comes */ }
    });
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) { release(); return; }
      clearTimeout(timer);
      timer = setTimeout(tick, 1500);
    });
    // the next page of this tab asks at once, not a turn later
    window.addEventListener('pagehide', release);
    // For a member who hears the sounds the first question comes a period after the last one of any page (or soon,
    // when there was none): pages changed faster than the period would never ask, and what came between them would
    // never sound
    if (snd.cfg) {
      first = 2000;
      try {
        var last = JSON.parse(load('pulse_data') || 'null');
        if (last && +last.at > 0) first = Math.min(period, Math.max(2000, +last.at + period - Date.now()));
      } catch (e) { /* asked soon */ }
    }
    timer = setTimeout(tick, first);
  }

  // ---------------- the friends and the blocks (lib/people.php, pages/friends.php) ----------------

  // A form of the buttons of a player or of a row of the friends tab: the buttons drawn again by the server, or the
  // row taken away with the numbers of the lists
  function socOp(f, btn) {
    if (f.getAttribute('aria-busy') === 'true') return;
    var text = f.getAttribute('data-soc-confirm'), op = (f.elements.op || {}).value || '';
    function go() {
      busy(f, true);
      send(f.action, new FormData(f)).then(function (j) {
        var row = f.hasAttribute('data-fr-row') ? f.closest('.fr-row') : null, box = f.closest('[data-soc-buttons]');
        if (row) frGone(row, op);
        else if (box && typeof j.html === 'string') {
          var next = fragment(j.html).firstElementChild;
          if (next) {
            box.replaceWith(next);
            var first = next.querySelector('button, a');
            if (first) first.focus({preventScroll: true});
          } else box.remove();
        }
        say(j.message, false, null);
      }).catch(function (err) { say(err.message, true, btn); }).then(function () { if (f.isConnected) busy(f, false); });
    }
    if (text) question({text: text, ok: btn ? btn.textContent.trim() : '', danger: true}).then(function (yes) { if (yes) go(); });
    else go();
  }
  function frCount(view, by) {
    var c = document.querySelector('[data-fr-count="' + view + '"]');
    if (c) {
      var n = Math.max(0, (parseInt(c.textContent.replace(/\D/g, ''), 10) || 0) + by);
      c.textContent = num(n);
      c.hidden = n <= 0;
    }
  }
  function frGone(row, op) {
    var list = row.closest('[data-fr-rows]'), view = list ? list.getAttribute('data-fr-rows') : '', sec = row.closest('.fr-list');
    var next = row.nextElementSibling || row.previousElementSibling;
    row.classList.add('fr-leaving');
    setTimeout(function () {
      row.remove();
      var total = sec && sec.querySelector('[data-fr-total]');
      if (total) total.textContent = num(Math.max(0, (parseInt(total.textContent.replace(/\D/g, ''), 10) || 0) - 1));
      if (list && !list.querySelector('.fr-row:not([hidden])')) {
        var empty = sec && sec.querySelector('[data-fr-empty]');
        if (empty) empty.hidden = false;
      }
      if (next && next.isConnected) { var b = next.querySelector('button, a'); if (b) b.focus({preventScroll: true}); }
    }, 160);
    if (view) frCount(view, -1);
    if (op === 'fr_accept') frCount('friends', 1);
  }
  function initFriends() {
    var filter = document.querySelector('[data-fr-filter]');
    if (filter) {
      var none = document.querySelector('.fr-list [data-fr-empty]');
      var apply = function () {
        var v = filter.value.trim().toLowerCase(), shown = 0, rows = document.querySelectorAll('[data-fr-rows] .fr-row');
        rows.forEach(function (r) {
          var hit = !v || (r.getAttribute('data-fr-name') || '').indexOf(v) >= 0;
          r.hidden = !hit;
          if (hit) shown++;
        });
        if (!none) return;
        none.hidden = shown > 0;
        none.textContent = none.getAttribute(rows.length && v ? 'data-fr-filtered' : 'data-fr-none') || '';
      };
      filter.addEventListener('input', apply);
      if (filter.form) filter.form.addEventListener('submit', function (e) { e.preventDefault(); apply(); });
    }
    var find = document.querySelector('[data-fr-find]'), found = document.querySelector('[data-fr-found]'), timer = 0, ctrl = null;
    if (find && found) {
      var view = (find.form && find.form.elements.view) ? find.form.elements.view.value : 'friends';
      var look = function () {
        var v = find.value.trim();
        if (ctrl) ctrl.abort();
        if (v.length < 2) { found.textContent = ''; return; }
        ctrl = window.AbortController ? new AbortController() : null;
        ask(talkUrl({f: 'people', who: v, view: view}), ctrl ? ctrl.signal : undefined).then(function (j) {
          found.textContent = '';
          found.append(fragment(j.html || ''));
        }).catch(function () { /* the plain search stays */ });
      };
      find.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(look, 300);
      });
      if (find.form) find.form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(timer); look(); });
    }
  }

  // ---------------- reports of comments and messages (lib/content_reports.php) ----------------

  // The words reported, as the reader sees them (a comment's own body, not its replies; a message's bubble)
  function reportedText(btn) {
    var art = btn.closest('article.cmt'), main = art ? mainOf(art) : null, body = main ? main.querySelector(':scope > .cmt-body') : null;
    if (!body) {
      var msg = btn.closest('.pm-msg');
      body = msg ? msg.querySelector('.pm-bubble') : null;
    }
    var s = body ? body.textContent.replace(/\s+/g, ' ').trim() : '';
    return chars(s) > 220 ? Array.from(s).slice(0, 220).join('') + '…' : s;
  }
  // "Report": a window with the category, a few words and what the moderation sees; the answer puts "Reported" in
  // the place of the link. Without a dialog element the link opens the same form on a page (p=talk&f=report).
  function reportOpen(btn) {
    if (typeof HTMLDialogElement !== 'function') { location.href = btn.href; return; }
    var kind = btn.getAttribute('data-crep') === 'message' ? 'message' : 'comment', id = btn.getAttribute('data-crep-id') || '';
    var dialog = document.createElement('dialog'), form = document.createElement('form'), head = document.createElement('h2');
    var quote = document.createElement('blockquote'), cats = document.createElement('fieldset'), legend = document.createElement('legend');
    var field = document.createElement('label'), caption = document.createElement('span'), ta = document.createElement('textarea');
    var seen = document.createElement('p'), problem = document.createElement('p'), row = document.createElement('div');
    var cancel = document.createElement('button'), ok = document.createElement('button');
    dialog.className = 'ask-dialog safe crep-dialog';
    dialog.setAttribute('aria-labelledby', 'crep-dialog-title');
    head.id = 'crep-dialog-title';
    head.append(icon('flag'), document.createTextNode(' ' + w('crep_title_' + kind)));
    quote.className = 'crep-quote';
    quote.textContent = reportedText(btn);
    cats.className = 'crep-cats';
    legend.textContent = w('crep_why');
    cats.append(legend);
    ['spam', 'abuse', 'offensive', 'other'].forEach(function (c) {
      var label = document.createElement('label'), input = document.createElement('input'), text = document.createElement('span');
      var name = document.createElement('strong'), help = document.createElement('small');
      label.className = 'check';
      input.type = 'radio';
      input.name = 'category';
      input.value = c;
      name.textContent = w('crep_cat_' + c);
      help.textContent = w('crep_cat_' + c + '_help');
      text.append(name, help);
      label.append(input, text);
      cats.append(label);
    });
    field.className = 'crep-field';
    caption.textContent = w('crep_text');
    ta.name = 'text';
    ta.rows = 3;
    ta.maxLength = 300;
    ta.placeholder = w('crep_text_ph');
    field.append(caption, ta);
    seen.className = 'dim small';
    seen.textContent = w('crep_seen_' + kind);
    problem.className = 'note bad crep-problem';
    problem.setAttribute('role', 'alert');
    problem.hidden = true;
    row.className = 'ask-buttons';
    cancel.type = 'button';
    cancel.textContent = w('confirm_cancel');
    ok.type = 'submit';
    ok.className = 'primary';
    ok.append(icon('flag'), document.createTextNode(' ' + w('crep_send')));
    row.append(cancel, ok);
    form.noValidate = true;
    form.append(head);
    if (quote.textContent !== '') form.append(quote);
    form.append(cats, field, seen, problem, row);
    dialog.append(form);
    function tell(text, focus) {
      problem.textContent = text;
      problem.hidden = false;
      if (focus) focus.focus();
    }
    cancel.addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
    dialog.addEventListener('close', function () { dialog.remove(); if (btn.isConnected) btn.focus({preventScroll: true}); }, {once: true});
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var picked = form.querySelector('input[name=category]:checked');
      if (!picked) { tell(w('crep_pick'), cats.querySelector('input')); return; }
      if (picked.value === 'other' && ta.value.trim() === '') { tell(w('crep_say_why'), ta); return; }
      var body = new FormData();
      body.set('op', 'crep_add');
      body.set('kind', kind);
      body.set('id', id);
      body.set('category', picked.value);
      body.set('text', ta.value);
      body.set('csrf', csrfOf(btn));
      ok.disabled = true;
      send(D.talk, body).then(function (j) {
        var done = fragment(j.html || '').firstElementChild;
        dialog.close();
        if (done && btn.isConnected) btn.replaceWith(done);
        say(j.message, false, done && done.isConnected ? done : null);
      }, function (err) {
        ok.disabled = false;
        tell(err.message || w('failed'), null);
      });
    });
    document.body.append(dialog);
    dialog.showModal();
    var first = cats.querySelector('input');
    if (first) first.focus();
  }

  // ---------------- the sounds of the notifications (lib/sounds.php) ----------------

  // D.sounds: the member's sounds resolved (null: none): the volume, the pre-roll and the address of the sound of every
  // event that has one, in the order of their importance. The tab that asked the pulse plays (the others take its
  // answer from the storage): its first answer is the baseline, a rise plays ONE sound, of the most important event
  // that rose; a new message of the open conversation plays its own. Never two sounds within a few seconds, even from
  // two tabs (zs_ding). The pre-roll wakes an amplifier at the end of an HDMI link before the sound: silence goes out
  // first (7.6.1: only silence, the quiet hum of 7.6.0 could be heard), and afterwards the output is let go to sleep
  // again. Browsers play only after a click or a key on the page: a sound due before that waits for it, five minutes
  // at most.
  var AC = window.AudioContext || window.webkitAudioContext;
  var snd = {cfg: D.sounds && D.sounds.ev ? D.sounds : null, ctx: null, buffers: {}, last: null, lastAt: 0, pending: null, idle: 0, unlocked: false};
  function sndContext() {
    if (!AC) return null;
    if (!snd.ctx) { try { snd.ctx = new AC(); } catch (e) { snd.ctx = null; } }
    return snd.ctx;
  }
  // running, or false: a context the page may not start yet (no click or key so far) may never settle its resume(),
  // so the answer comes after 400 ms at the latest
  function sndRunning() {
    var c = sndContext();
    if (!c) return Promise.resolve(false);
    if (c.state === 'running') return Promise.resolve(true);
    return new Promise(function (ok) {
      var done = false, timer = setTimeout(function () { finish(); }, 400);
      function finish() {
        if (done) return;
        done = true;
        clearTimeout(timer);
        ok(c.state === 'running');
      }
      try { c.resume().then(finish, finish); } catch (e) { finish(); }
    });
  }
  function sndBuffer(url) {
    if (snd.buffers[url]) return Promise.resolve(snd.buffers[url]);
    return fetch(url, {credentials: 'same-origin'}).then(function (r) {
      if (!r.ok) throw new Error('sound ' + r.status);
      return r.arrayBuffer();
    }).then(function (data) {
      return new Promise(function (ok, bad) { snd.ctx.decodeAudioData(data, ok, bad); });
    }).then(function (buf) { snd.buffers[url] = buf; return buf; });
  }
  // the sound of an event, or with o.url any sound at o.vol and o.pre: 'played', 'blocked', 'none', 'unsupported' or
  // 'missing'
  function sndPlay(kind, o) {
    var c = snd.cfg || {}, url = (o && o.url) || (c.ev && c.ev[kind]) || '';
    o = {vol: o && o.vol !== undefined ? o.vol : c.vol, pre: o && o.pre !== undefined ? o.pre : c.pre};
    if (!url) return Promise.resolve('none');
    if (!AC) return Promise.resolve('unsupported');
    return sndRunning().then(function (ok) {
      if (!ok) { snd.pending = {kind: kind, o: o, url: url, at: Date.now()}; return 'blocked'; }
      return sndBuffer(url).then(function (buf) {
        var ctx = snd.ctx, vol = Math.max(0, Math.min(100, +o.vol || 0)) / 100, pre = Math.max(0, Math.min(3000, +o.pre || 0)) / 1000,
          t0 = ctx.currentTime + 0.05;
        clearTimeout(snd.idle);
        if (pre > 0) {
          var quiet = ctx.createBufferSource();
          quiet.buffer = ctx.createBuffer(1, Math.max(1, Math.ceil(ctx.sampleRate * pre)), ctx.sampleRate);
          quiet.connect(ctx.destination);
          quiet.start(t0);
        }
        var g = ctx.createGain(), src = ctx.createBufferSource();
        g.gain.value = vol * vol;
        src.buffer = buf;
        src.connect(g);
        g.connect(ctx.destination);
        src.start(t0 + pre);
        snd.idle = setTimeout(function () { if (snd.ctx && snd.ctx.state === 'running') snd.ctx.suspend().catch(function () {}); },
          (pre + buf.duration + 1.5) * 1000);
        return 'played';
      }, function () { return 'missing'; });
    });
  }
  // an event happened: its sound, unless one played a moment ago (here or in another tab)
  function sndEvent(kind) {
    if (!snd.cfg || !snd.cfg.ev[kind]) return;
    var now = Date.now(), last = +(load('ding') || 0);
    if (now - last < 4000 && now >= last) return;
    keep('ding', String(now));
    sndPlay(kind);
  }
  // what a pulse says of the events (lib/sounds.php sound_pulse_counts): the messages by the id of the newest unread
  // one of each kind, which is news when it is above the highest id heard so far (sndTops); the notifications by
  // counts by event (7.8.0: every type of notification an event of its own, s.n), so one thing is one sound
  var sndTops = ['message_friend', 'message'];
  function sndCounts(j) {
    var s = j.snd || {}, n = s.n || {}, out = {message_friend: +s.pm_top_friend || 0, message: +s.pm_top_other || 0};
    Object.keys(n).forEach(function (k) { if (sndTops.indexOf(k) < 0) out[k] = +n[k] || 0; });
    return out;
  }
  // the storage of the browser works (once a page)
  var sndStore = null;
  function sndStorage() {
    if (sndStore === null) {
      try {
        window.localStorage.setItem('zs_snd_t', '1');
        window.localStorage.removeItem('zs_snd_t');
        sndStore = true;
      } catch (e) { sndStore = false; }
    }
    return sndStore;
  }
  // What was last seen is kept in the storage (zs_snd: the member, when a pulse saw it, what it saw), shared by the
  // tabs and the pages of this browser: the first answer of a page is compared with what the page before it saw, so a
  // message that came while the member went from one page to the next is heard too. An entry of another member, of
  // another form (v), or older than five minutes (the browser was away: what came meanwhile is no news) is no baseline.
  function sndBaseline(at) {
    var s = null;
    if (sndStorage()) {
      try { s = JSON.parse(load('snd') || 'null'); } catch (e) { s = null; }
      return s && s.v === 3 && s.me === snd.cfg.me && s.c && at >= s.at && at - s.at < 300000 ? {c: s.c, at: s.at} : null;
    }
    // no storage (a locked-down private window): what this page saw last
    return snd.last && at - snd.lastAt < 300000 ? {c: snd.last, at: snd.lastAt} : null;
  }
  function sndKeep(c, at) {
    snd.last = c;
    snd.lastAt = at;
    keep('snd', JSON.stringify({v: 3, me: snd.cfg.me, at: at, c: c}));
  }
  function sndObserve(j) {
    if (!snd.cfg || !j || !j.signed || !j.snd) return;
    var now = sndCounts(j), at = Date.now(), base = sndBaseline(at), order = snd.cfg.order || [], rise = '';
    if (base) {
      for (var i = 0; i < order.length; i++) {
        if (now[order[i]] > (+base.c[order[i]] || 0) && snd.cfg.ev[order[i]]) { rise = order[i]; break; }
      }
      // the highest id heard stays: a message read since is no reason to hear it again
      sndTops.forEach(function (k) { now[k] = Math.max(now[k], +base.c[k] || 0); });
    }
    sndKeep(now, at);
    if (rise) sndEvent(rise);
  }
  // A message shown in the open conversation (id: the newest of the other one) sounds unless a pulse heard it
  // already, and once heard here it is no news for the pulses after it (a reader scrolled up leaves it unread)
  function sndFresh(kind, id) {
    if (!snd.cfg) return false;
    var base = sndBaseline(Date.now());
    if (!base) return true;
    if (id > 0 && id <= (+base.c[kind] || 0)) return false;
    base.c[kind] = Math.max(+base.c[kind] || 0, id);
    sndKeep(base.c, base.at);
    return true;
  }
  // the first click or key lets the page play: what waited plays (if it is still news), else the output sleeps again
  function sndGesture() {
    if (snd.unlocked || !snd.cfg) return;
    sndRunning().then(function (ok) {
      if (!ok) return;
      snd.unlocked = true;
      var p = snd.pending;
      snd.pending = null;
      if (p && Date.now() - p.at < 300000) sndPlay(p.kind, {url: p.url, vol: p.o.vol, pre: p.o.pre});
      else if (snd.ctx && snd.ctx.state === 'running') snd.ctx.suspend().catch(function () {});
    });
  }
  ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, sndGesture, {passive: true, capture: true}); });

  // Account -> Sounds (pages/sounds.php): the volume shown as it moves, "Test" plays the choice of a row as it stands
  // in the form (not yet saved), with the volume and the pre-roll of the form
  function initSounds() {
    var form = document.querySelector('form[data-snd-form]');
    if (!form) return;
    var vol = form.querySelector('[data-snd-vol]'), out = form.querySelector('[data-snd-vol-out]'), status = form.querySelector('[data-snd-status]'),
      lib = {}, defaults = {}, timer = 0;
    try { lib = JSON.parse(form.dataset.sndLib || '{}'); defaults = JSON.parse(form.dataset.sndDefaults || '{}'); } catch (e) { return; }
    function tell(text) {
      if (!status) return;
      status.textContent = text;
      clearTimeout(timer);
      timer = setTimeout(function () { status.textContent = ''; }, 4000);
    }
    if (vol && out) vol.addEventListener('input', function () { out.textContent = vol.value + '%'; });
    form.querySelectorAll('[data-snd-test]').forEach(function (btn) {
      btn.hidden = !AC;
      btn.addEventListener('click', function () {
        var kind = btn.getAttribute('data-snd-test'), sel = form.elements['ev_' + kind], v = sel ? sel.value : 'default',
          id = v === 'default' ? (defaults[kind] || '') : (v === 'off' ? '' : v), url = id && lib[id] ? lib[id] : '';
        if (!url) { tell(w('snd_test_none')); return; }
        tell(w('snd_testing'));
        sndPlay(kind, {url: url, vol: vol ? +vol.value : 60, pre: +((form.elements.pre || {}).value || 0)})
          .then(function (r) { tell(w('snd_test_' + r)); });
      });
    });
  }

  // 7.6.1: Admin -> Sounds, the library: the button of a tile plays its sound as the file is (no volume, no wake-up);
  // a second click or the button of another tile stops it. Without this script the button is a link to the file.
  function initSoundLibrary() {
    var list = document.querySelector('[data-snd-tiles]');
    if (!list || !window.Audio) return;
    var now = null;
    function look(btn, playing) {
      var label = (playing ? list.dataset.labelStop : list.dataset.labelPlay) || '', tile = btn.closest('.snd-tile'),
        name = tile && tile.querySelector('.snd-tile-name'), icon = btn.querySelector('.fa-solid');
      btn.classList.toggle('on', playing);
      btn.setAttribute('aria-pressed', playing ? 'true' : 'false');
      btn.title = label;
      btn.setAttribute('aria-label', label + (name ? ': ' + name.textContent : ''));
      if (icon) { icon.classList.toggle('fa-play', !playing); icon.classList.toggle('fa-stop', playing); }
    }
    function stop() {
      if (!now) return;
      now.audio.pause();
      look(now.btn, false);
      now = null;
    }
    function done(audio) { if (now && now.audio === audio) stop(); }
    list.querySelectorAll('[data-snd-play]').forEach(function (btn) { btn.setAttribute('aria-pressed', 'false'); });
    list.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-snd-play]');
      if (!btn || !list.contains(btn)) return;
      e.preventDefault();
      var again = now && now.btn === btn;
      stop();
      if (again) return;
      var audio = new Audio(btn.getAttribute('href'));
      now = {btn: btn, audio: audio};
      look(btn, true);
      audio.addEventListener('ended', function () { done(audio); });
      audio.addEventListener('error', function () { done(audio); });
      var p = audio.play();
      if (p && p.catch) p.catch(function () { done(audio); });
    });
    // a link that acts as a button answers the space bar too
    list.addEventListener('keydown', function (e) {
      var btn = e.key === ' ' && e.target.closest && e.target.closest('[data-snd-play]');
      if (!btn) return;
      e.preventDefault();
      btn.click();
    });
  }

  // 7.6.1: Admin -> Sounds, the upload: the file is measured before it goes up (its size, and its length as the browser
  // decodes it) against the limits of the page, and the name field shows the name the file gets when the field stays
  // empty (as lib/sounds.php sound_name_from_file). Only a warning: the server checks everything again.
  function initSoundUpload() {
    var form = document.querySelector('form[data-snd-upload]');
    var picker = form && form.querySelector('input[type=file]');
    if (!picker) return;
    var note = form.querySelector('[data-snd-check]'), name = form.querySelector('[data-snd-name]'), blank = name ? name.placeholder : '',
      maxBytes = +form.dataset.maxBytes || 0, maxMs = +form.dataset.maxMs || 0, turn = 0,
      OAC = window.OfflineAudioContext || window.webkitOfflineAudioContext;
    function tell(lines) {
      if (!note) return;
      note.textContent = lines.join(' ');
      note.hidden = !lines.length;
    }
    function pretty(file) {
      var base = file.replace(/^.*[\\/]/, '').replace(/\.[A-Za-z0-9]{1,5}$/, '').replace(/[-_]+/g, ' ').replace(/\s+/g, ' ').trim();
      return base.charAt(0).toUpperCase() + base.slice(1);
    }
    function bytes(file) {
      if (file.arrayBuffer) return file.arrayBuffer();
      return new Promise(function (ok, bad) {
        var r = new FileReader();
        r.onload = function () { ok(r.result); };
        r.onerror = bad;
        r.readAsArrayBuffer(file);
      });
    }
    picker.addEventListener('change', function () {
      var file = picker.files && picker.files[0], mine = ++turn, lines = [];
      if (name) name.placeholder = file ? (pretty(file.name) || blank) : blank;
      if (file && maxBytes && file.size > maxBytes) lines.push(form.dataset.msgBig || '');
      tell(lines);
      // the length: decoded without a device (no sound, no click needed); a file far too big is not read at all
      if (!file || !OAC || !maxMs || file.size > 8 * 1048576) return;
      bytes(file).then(function (data) {
        return new Promise(function (ok, bad) {
          // the callbacks answer (older Safari has no promise); the promise newer browsers return as well would
          // otherwise end in the console as an unhandled refusal when a file does not decode
          var p = new OAC(1, 1, 44100).decodeAudioData(data, ok, bad);
          if (p && p.catch) p.catch(function () {});
        });
      }).then(function (buf) {
        if (mine !== turn) return;
        if (buf.duration * 1000 > maxMs + 100) tell(lines.concat(form.dataset.msgLong || ''));
      }, function () { /* the server says what is wrong with it */ });
    });
  }

  // ---------------- the messages (pages/messages.php) ----------------

  // The page works without this. Here: a message sent without a new page, the new ones every pm_live seconds while
  // the conversation is shown (one question at a time; drawn at the bottom, the view follows only a reader who is
  // there), "is typing", "Read", marking read only what was shown, the list drawn again when something changed, an
  // Undo with a countdown after a move, the search as one types and the account menu folded on a narrow screen.
  var pm = null;
  function msgsOf() { return pm && pm.main ? pm.main.querySelector('[data-pm-msgs]') : null; }
  function atBottom(log) { return log.scrollHeight - log.scrollTop - log.clientHeight < 40; }
  function toBottom(log) { log.scrollTop = log.scrollHeight; }
  function pmAddress(params) {
    var u = new URL(pm.url, location.href);
    Object.keys(params).forEach(function (k) { u.searchParams.set(k, params[k]); });
    return u.href;
  }
  function pmBody(op, more) {
    var body = new FormData();
    body.set('csrf', csrfOf(pm.box));
    body.set('op', op);
    Object.keys(more || {}).forEach(function (k) { body.set(k, more[k]); });
    return body;
  }
  function pmCounts(c) {
    if (!c || !pm) return;
    [['inbox', c.unread_inbox], ['archive', c.unread_archive], ['trash', c.trash]].forEach(function (p) {
      var el = pm.box.querySelector('[data-pm-count="' + p[0] + '"]'), n = +p[1] || 0;
      if (!el) return;
      el.hidden = n <= 0;
      el.textContent = num(n);
    });
  }
  // the conversations of the place again (after a change, the pulse, a search or "Show more"), in the state of the page
  function pmList() {
    var holder = pm && pm.box.querySelector('[data-pm-list]');
    if (!holder) return;
    if (pm.listCtrl) pm.listCtrl.abort();
    pm.listCtrl = window.AbortController ? new AbortController() : null;
    var u = new URL(location.href);
    u.searchParams.set('f', 'list');
    u.hash = '';
    ask(u.href, pm.listCtrl ? pm.listCtrl.signal : undefined).then(function (j) {
      var keepTop = holder.scrollTop, focused = document.activeElement && holder.contains(document.activeElement)
        ? (document.activeElement.closest('.pm-item') || {}).dataset : null;
      holder.textContent = '';
      holder.append(fragment(j.html || ''));
      holder.scrollTop = keepTop;
      if (focused && focused.t) {
        var back = holder.querySelector('.pm-item[data-t="' + focused.t + '"] .pm-item-link');
        if (back) back.focus({preventScroll: true});
      }
      pmCounts(j.counts);
      if (j.stamp) pm.stamp = +j.stamp;
    }).catch(function () { /* the list stays as it was */ });
  }
  function seenAt(id) {
    var log = msgsOf();
    if (!log || !(id > 0) || +log.dataset.pmRead === id) return;
    var el = document.getElementById('m' + id);
    if (!el || !el.classList.contains('mine')) return;
    log.dataset.pmRead = id;
    log.querySelectorAll('.pm-seen').forEach(function (s) { s.remove(); });
    var meta = el.querySelector('.pm-meta');
    if (!meta) return;
    var s = document.createElement('span');
    s.className = 'pm-seen';
    s.append(icon('check-double'), document.createTextNode(w('pm_seen')));
    meta.append(s);
  }
  function newBelow(show) {
    var b = pm.main && pm.main.querySelector('.pm-new-below');
    if (!show) { if (b) b.remove(); return; }
    if (b) return;
    var log = msgsOf();
    b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn small pm-new-below';
    b.append(icon('arrow-down'), document.createTextNode(' ' + w('pm_new_below')));
    b.addEventListener('click', function () {
      toBottom(log);
      newBelow(false);
      pmRead();
      var ta = pm.main.querySelector('.rt-input');
      if (ta) ta.focus({preventScroll: true});
    });
    log.append(b);
  }
  // the messages the server drew after the last one shown (a send or the poll), without one shown twice
  function pmAdd(html, last) {
    var log = msgsOf();
    if (!log || !html) return;
    var stay = atBottom(log), lastId = +log.dataset.pmLast || 0, frag = fragment(html);
    Array.prototype.slice.call(frag.children).forEach(function (el) {
      if (el.classList.contains('pm-msg') && +el.dataset.m <= lastId) el.remove();
    });
    Array.prototype.slice.call(frag.children).forEach(function (el) {
      var next = el.nextElementSibling;
      if (el.classList.contains('pm-day') && !(next && next.classList.contains('pm-msg'))) el.remove();
    });
    var first = frag.querySelector('.pm-msg');
    if (!first) return;
    var shown = log.querySelectorAll('.pm-msg'), prev = shown[shown.length - 1];
    if (prev && first.classList.contains('cont')) prev.classList.remove('end');
    if (frag.querySelector('.pm-seen')) log.querySelectorAll('.pm-seen').forEach(function (s) { s.remove(); });
    var empty = log.querySelector('.pm-empty');
    if (empty) empty.remove();
    var nodes = Array.prototype.slice.call(frag.children);
    log.append(frag);
    nodes.forEach(prepare);
    if (last > lastId) log.dataset.pmLast = last;
    if (stay) {
      toBottom(log);
      pmRead();
    } else if (nodes.some(function (n) { return n.classList.contains('theirs'); })) newBelow(true);
  }
  // what the reader was shown is read: the conversation shown, its bottom in view, a message of the other one newer
  // than the last one marked
  function pmRead() {
    var log = msgsOf();
    if (!log || !pm.thread || document.hidden || !atBottom(log)) return;
    var last = +log.dataset.pmLast || 0;
    if (last <= pm.readSent) return;
    var since = pm.readSent, theirs = Array.prototype.some.call(log.querySelectorAll('.pm-msg.theirs'), function (m) { return +m.dataset.m > since; });
    pm.readSent = last;
    if (!theirs) return;
    send(pm.url, pmBody('read', {t: pm.thread, upto: last, part: pm.part})).then(function (j) {
      if (j.unread !== undefined) badge('messages', +j.unread || 0, 'pm_unread');
    }).catch(function () { pm.readSent = since; });
  }
  function pmPollSoon(ms) {
    clearTimeout(pm.timer);
    if (pm.thread && pm.live > 0) pm.timer = setTimeout(pmPoll, ms);
  }
  function pmPoll() {
    pmPollSoon(pm.live * 1000);
    var log = msgsOf();
    if (!log || document.hidden || pm.polling) return;
    pm.polling = true;
    var params = {f: 'poll', with: pm.with, after: log.dataset.pmLast || 0};
    if (pm.part === 'trash') params.part = 'trash';
    ask(pmAddress(params)).then(function (j) {
      if (j.html) pmAdd(j.html, +j.last || 0);
      if (+j.theirs > 0) {
        var heard = j.friend ? 'message_friend' : 'message';
        if (sndFresh(heard, +j.theirs_top || 0)) sndEvent(heard);
      }
      seenAt(+j.read || 0);
      var typing = pm.main.querySelector('[data-pm-typing]');
      if (typing) typing.hidden = !j.typing;
      if (j.unread !== undefined) badge('messages', +j.unread || 0, 'pm_unread');
      if (j.stamp && +j.stamp !== pm.stamp) { pm.stamp = +j.stamp; pmList(); }
      pm.fails = 0;
    }).catch(function (err) {
      // 7.7.0 (audit WWW-13): only a sign-out, a conversation gone or the messages switched off end the asking; a 503
      // of a database away for a moment (its page, or busy) asks again later, longer after each failure in a row
      if ([401, 403, 404].indexOf(err.status) >= 0 || err.off) { pm.live = 0; clearTimeout(pm.timer); }
      else if (err.status === 503) {
        pm.fails = Math.min((pm.fails || 0) + 1, 6);
        pmPollSoon(Math.min(300000, Math.max(err.retry * 1000 || 0, pm.live * 1000 * Math.pow(2, pm.fails))));
      } else if (err.retry > 0) pmPollSoon(err.retry * 1000);
    }).then(function () { pm.polling = false; });
  }
  function pmTyping() {
    if (!pm || !pm.thread || !pm.main.hasAttribute('data-pm-typing-on') || Date.now() - pm.typingAt < 4000) return;
    pm.typingAt = Date.now();
    send(pm.url, pmBody('typing', {t: pm.thread})).catch(function () { /* only a hint */ });
  }
  function pmSend(f, btn) {
    if (f.getAttribute('aria-busy') === 'true') return;
    var ed = f.querySelector('[data-rt-editor]'), ta = ed && areaOf(ed), log = msgsOf();
    if (ed) {
      var problem = problemOf(ed);
      if (problem) { say(problem, true, ta); return; }
      if (!ta.value.trim()) { ta.focus(); return; }
    }
    var body = new FormData(f);
    if (btn && btn.name) body.set(btn.name, btn.value);
    if (log) body.set('after', log.dataset.pmLast || 0);
    busy(f, true);
    send(f.action, body).then(function (j) {
      if (ta) {
        ta.value = '';
        ta.defaultValue = '';
        countText(ed);
        grow(ta);
        var write = ed.querySelector('.rt-tab[data-rt-tab=write]');
        if (ed.classList.contains('previewing') && write) write.click();
      }
      // the first message of a conversation: the page drawn again (its place, its operations, the list)
      if (!pm.thread || !log) {
        location.assign(pmAddress({with: j.with}).replace(/[?&]profile=[^&#]*/, ''));
        return;
      }
      pmAdd(j.html || '', +j.last || 0);
      toBottom(log);
      newBelow(false);
      pm.typingAt = 0;
      pmList();
      pmPollSoon(pm.live * 1000);
    }).catch(function (err) { say(err.message, true, btn || ta); }).then(function () {
      busy(f, false);
      if (ta && ta.isConnected) ta.focus({preventScroll: true});
    });
  }
  // the Undo of a move in the list: a small bar with a countdown above the list (the opposite operation)
  function pmUndo(text, undo) {
    var side = pm.box.querySelector('.pm-side'), list = side && side.querySelector('[data-pm-list]');
    if (!list) { say(text, false, null); return; }
    if (pm.undo) pm.undo();
    var bar = document.createElement('div'), words = document.createElement('span'), b = document.createElement('button');
    var end = Date.now() + 8000, timer = 0;
    bar.className = 'pm-undo';
    bar.setAttribute('role', 'status');
    words.textContent = text;
    b.type = 'button';
    b.className = 'btn small';
    function close() {
      clearInterval(timer);
      bar.remove();
      if (pm.undo === close) pm.undo = null;
    }
    function tick() {
      var left = Math.ceil((end - Date.now()) / 1000);
      if (left <= 0) { close(); return; }
      b.textContent = '';
      b.append(icon('rotate-left'), document.createTextNode(' ' + w('pm_undo_n', left)));
    }
    b.addEventListener('click', function () {
      clearInterval(timer);
      b.disabled = true;
      var more = {t: undo.t};
      if (undo.to !== undefined) more.to = undo.to;
      if (undo.from !== undefined) more.from = undo.from;
      send(pm.url, pmBody(undo.op, more)).then(function (j) {
        close();
        pmCounts(j.counts);
        pmList();
        say(j.message, false, null);
      }).catch(function (err) { close(); say(err.message, true, null); });
    });
    bar.append(words, b);
    side.insertBefore(bar, list);
    pm.undo = close;
    tick();
    timer = setInterval(tick, 250);
    b.focus({preventScroll: true});
  }
  // a form of the box: a row of the list (it goes away, with an Undo), the open conversation, the Trash, a block
  function pmOp(f, btn) {
    if (f.getAttribute('aria-busy') === 'true') return;
    var op = (f.elements.op || {}).value || '', row = f.closest('.pm-item'), text = f.getAttribute('data-soc-confirm');
    function go() {
      busy(f, true);
      send(f.action, new FormData(f)).then(function (j) {
        if (op === 'blk_block' || op === 'blk_unblock') { location.reload(); return; }
        if (!row || (pm.thread && String(pm.thread) === row.dataset.t)) { location.assign(j.go || location.href); return; }
        busy(f, false);
        pmCounts(j.counts);
        if (j.changed === false) { say(j.message, false, btn); return; }
        var next = row.nextElementSibling || row.previousElementSibling;
        row.classList.add('pm-leaving');
        setTimeout(function () {
          var list = row.parentElement;
          row.remove();
          if (list && !list.children.length) pmList();
        }, 160);
        if (j.undo) pmUndo(j.message, j.undo);
        else {
          say(j.message, false, null);
          if (next) { var l = next.querySelector('.pm-item-link'); if (l) l.focus({preventScroll: true}); }
        }
      }).catch(function (err) { busy(f, false); say(err.message, true, btn); });
    }
    if (text) question({text: text, ok: btn ? (btn.textContent.trim() || btn.getAttribute('aria-label') || '') : '', danger: true}).then(function (yes) { if (yes) go(); });
    else go();
  }
  function pmOlder(a) {
    var log = msgsOf();
    if (!log || a.getAttribute('aria-busy') === 'true') return;
    a.setAttribute('aria-busy', 'true');
    var params = {f: 'older', with: pm.with, before: log.dataset.pmFirst || 0};
    if (pm.part === 'trash') params.part = 'trash';
    ask(pmAddress(params)).then(function (j) {
      var frag = fragment(j.html || ''), h0 = log.scrollHeight, top = log.scrollTop;
      var days = frag.querySelectorAll('.pm-day'), msgs = frag.querySelectorAll('.pm-msg');
      var firstDay = log.querySelector('.pm-day'), firstMsg = log.querySelector('.pm-msg');
      var lastDay = days[days.length - 1], lastMsg = msgs[msgs.length - 1];
      // the older part ends on the day the shown part starts with: one line of that day, one group across the edge
      if (lastDay && firstDay && lastDay.textContent === firstDay.textContent) firstDay.remove();
      if (lastMsg && firstMsg && lastMsg.dataset.from === firstMsg.dataset.from && +firstMsg.dataset.at - +lastMsg.dataset.at < 300
        && (!lastDay || !firstDay || lastDay.textContent === firstDay.textContent || !firstDay.isConnected)) {
        lastMsg.classList.remove('end');
        firstMsg.classList.add('cont');
      }
      if (frag.querySelector('.pm-seen') && log.querySelector('.pm-seen')) frag.querySelectorAll('.pm-seen').forEach(function (s) { s.remove(); });
      var nodes = Array.prototype.slice.call(frag.children);
      log.insertBefore(frag, log.querySelector('.pm-day, .pm-msg'));
      nodes.forEach(prepare);
      log.scrollTop = top + (log.scrollHeight - h0);
      if (+j.first > 0) log.dataset.pmFirst = j.first;
      if (!j.older) a.remove();
      else a.removeAttribute('aria-busy');
    }).catch(function (err) {
      a.removeAttribute('aria-busy');
      say(err.message, true, a);
    });
  }
  function pmSearch() {
    var q = pm.box.querySelector('[data-pm-search]'), deep = pm.box.querySelector('[data-pm-deep]');
    if (!q) return;
    var v = q.value.trim(), u = new URL(location.href);
    ['pmq', 'deep', 'lp'].forEach(function (k) { u.searchParams.delete(k); });
    if (v.length >= 2) {
      u.searchParams.set('pmq', v);
      if (deep && deep.checked) u.searchParams.set('deep', '1');
    }
    history.replaceState(history.state, '', u.href);
    // the places keep the search
    pm.box.querySelectorAll('a[data-pm-tab]').forEach(function (a) {
      var t = new URL(a.href, location.href);
      ['pmq', 'deep'].forEach(function (k) { if (u.searchParams.has(k)) t.searchParams.set(k, u.searchParams.get(k)); else t.searchParams.delete(k); });
      a.href = t.href;
    });
    pmList();
  }
  function pmWho(input) {
    var list = pm.box.querySelector('[data-pm-who-list]');
    if (!list) return;
    if (pm.whoCtrl) pm.whoCtrl.abort();
    pm.whoCtrl = window.AbortController ? new AbortController() : null;
    ask(pmAddress({f: 'who', who: input.value.trim()}), pm.whoCtrl ? pm.whoCtrl.signal : undefined).then(function (j) {
      list.textContent = '';
      list.append(fragment(j.html || ''));
    }).catch(function () { /* the plain search stays */ });
  }
  // the account menu folds into one button on a narrow screen (the messages, the friends), as the panel's menu does
  function foldAccount() {
    var side = document.querySelector('.account-side.account-fold'), btn = side && side.querySelector('.account-menu-toggle');
    if (!btn) return;
    side.classList.add('js');
    btn.addEventListener('click', function () {
      var open = !side.classList.contains('open');
      side.classList.toggle('open', open);
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
  function initMessages() {
    foldAccount();
    var box = document.querySelector('[data-pm]');
    if (!box) return;
    pm = {box: box, url: box.dataset.pmUrl, live: +box.dataset.pmLive || 0, stamp: +box.dataset.pmStamp || 0, timer: 0, polling: false,
      typingAt: 0, readSent: 0, main: null, thread: 0, with: 0, part: 'live', undo: null, fails: 0};
    var q = box.querySelector('[data-pm-search]'), deep = box.querySelector('[data-pm-deep]'), searchTimer = 0;
    if (q) {
      q.addEventListener('input', function () {
        clearTimeout(searchTimer);
        if (q.value.trim().length === 1) return;
        searchTimer = setTimeout(pmSearch, 600);
      });
      if (q.form) q.form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(searchTimer); pmSearch(); });
    }
    if (deep) deep.addEventListener('change', function () { if (q && q.value.trim().length >= 2) pmSearch(); });
    var who = box.querySelector('[data-pm-who]'), whoTimer = 0;
    if (who) {
      who.addEventListener('input', function () {
        clearTimeout(whoTimer);
        if (who.value.trim().length === 1) return;
        whoTimer = setTimeout(function () { pmWho(who); }, 300);
      });
      if (who.form) who.form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(whoTimer); pmWho(who); });
    }
    box.addEventListener('click', function (e) {
      var t = e.target instanceof Element ? e.target : null, a;
      if (!t) return;
      if ((a = t.closest('a[data-pm-older]'))) { e.preventDefault(); pmOlder(a); return; }
      if ((a = t.closest('a[data-pm-more]'))) {
        e.preventDefault();
        var u = new URL(location.href);
        u.searchParams.set('lp', new URL(a.href, location.href).searchParams.get('lp') || '2');
        history.replaceState(history.state, '', u.href);
        a.setAttribute('aria-busy', 'true');
        pmList();
      }
    });
    // the pulse saw a change of the unread messages: the list is drawn again (the open conversation asks for itself)
    var pulsePm = -1;
    document.addEventListener('soc:pulse', function (e) {
      var n = +(e.detail && e.detail.pm) || 0;
      if (pulsePm >= 0 && n !== pulsePm) pmList();
      pulsePm = n;
    });
    var main = box.querySelector('[data-pm-main]');
    if (!main) return;
    pm.main = main;
    pm.thread = +main.dataset.pmThread || 0;
    pm.with = +main.dataset.pmWith || 0;
    pm.part = main.dataset.pmPart || 'live';
    var log = msgsOf();
    if (!log) return;
    pm.readSent = main.hasAttribute('data-pm-marked') ? +log.dataset.pmLast || 0 : 0;
    if (!/[?&]before=/.test(location.search) && !/^#m\d+$/.test(location.hash)) toBottom(log);
    log.addEventListener('scroll', function () {
      if (!atBottom(log)) return;
      newBelow(false);
      pmRead();
    }, {passive: true});
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) return;
      pmRead();
      pmPollSoon(600);
    });
    pmRead();
    if (pm.part === 'live' && !/[?&]before=/.test(location.search)) pmPollSoon(pm.live * 1000);
  }

  // ---------------- start ----------------

  function start() {
    // the form at the top of the comments, as the page drew it: the replies and the edits are made from it
    var root = document.querySelector('.cmt-section form[data-cmt-root]');
    if (root) cmtTemplate = root.cloneNode(true);
    prepare(document.body);
    initMessages();
    initFriends();
    initSounds();
    initSoundLibrary();
    initSoundUpload();
    pulse();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
