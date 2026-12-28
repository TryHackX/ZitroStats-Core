// ZitroStats website: the small things of every page (no inline script: the CSP forbids it).
'use strict';
// The captcha of a form: this deferred script runs before the provider's (it comes later in the page,
// or this script adds it: data-src), so the widget is drawn in the page's light or dark mode and, in a
// narrow form, compact. A form folded in a <details> waits until it opens: a closed one has no width.
document.querySelectorAll('.captcha-box > [data-sitekey]').forEach(function (widget) {
  var box = widget.parentNode, folded = box.closest('details');
  // 7.5.1: the captcha of a confirmation of the panel is drawn in its window only (guardConfirm)
  if (box.closest('.op-guard[data-guard]')) return;
  function prepare() {
    captchaLook(widget, box);
    if (box.dataset.src) loadCaptcha(box);
  }
  if (folded && !folded.open) {
    folded.addEventListener('toggle', function opened() {
      if (!folded.open) return;
      folded.removeEventListener('toggle', opened);
      prepare();
    });
  } else {
    prepare();
  }
});
// A table that turns into cards on a phone (table.stack-sm, assets/style.css): every cell gets the words
// of its column's head, shown above its value.
document.querySelectorAll('table.stack-sm').forEach(function (table) {
  var heads = [];
  table.querySelectorAll('thead th').forEach(function (th) {
    var words = th.cloneNode(true);
    words.querySelectorAll('.sort-mark').forEach(function (mark) { mark.remove(); });
    for (var n = 0; n < th.colSpan; n++) heads.push(words.textContent.trim());
  });
  table.querySelectorAll('tbody tr').forEach(function (row) {
    var column = 0;
    Array.prototype.forEach.call(row.children, function (cell) {
      if (heads[column] && !cell.hasAttribute('data-label')) cell.setAttribute('data-label', heads[column]);
      column += cell.colSpan || 1;
    });
  });
});
// the light or dark mode of the page and, in a narrow box, the compact size (the providers' normal widgets are 300
// to 304 pixels wide)
function captchaLook(widget, box) {
  if (!widget.classList.contains('cf-turnstile')) {
    widget.setAttribute('data-theme', window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  }
  if (box.clientWidth < 304) {
    widget.setAttribute('data-size', 'compact');
    box.classList.add('compact');
  }
}
function loadCaptcha(box) {
  if (box.dataset.loading) return;
  box.dataset.loading = '1';
  // one script draws every widget of the page (a page of the panel asks the password again in several forms)
  if (document.querySelector('script[data-captcha]')) return;
  var script = document.createElement('script');
  script.src = box.dataset.src;
  script.dataset.captcha = '1';
  script.onerror = function () {
    script.remove();
    document.querySelectorAll('.captcha-box[data-loading]').forEach(function (each) {
      var note = document.createElement('p');
      note.className = 'captcha-error';
      note.setAttribute('role', 'alert');
      note.textContent = document.documentElement.lang === 'pl' ? 'Nie udało się wczytać weryfikacji. Odśwież stronę, aby spróbować ponownie.'
        : 'The verification could not load. Reload the page to try again.';
      each.replaceChildren(note);
    });
  };
  document.head.append(script);
}
// Every password field gets an eye button inside it that shows what was typed and hides it again. The
// button sits beside the label (a label holds one control), over the right end of the field; the form
// always sends the field hidden again, so a password manager and the back button see a password field.
function setupPasswordToggles(root) {
  var show = document.body.dataset.pwShow || 'Show password', hide = document.body.dataset.pwHide || 'Hide password';
  root.querySelectorAll('input[type=password]:not([data-pw-toggle])').forEach(function (input) {
    input.dataset.pwToggle = '1';
    var anchor = input.closest('label') || input, wrap = document.createElement('div');
    var button = document.createElement('button'), icon = document.createElement('i');
    wrap.className = 'pw-wrap';
    anchor.before(wrap);
    wrap.append(anchor);
    button.type = 'button';
    button.className = 'pw-toggle';
    icon.setAttribute('aria-hidden', 'true');
    button.append(icon);
    function set(visible) {
      input.type = visible ? 'text' : 'password';
      icon.className = 'fa-solid ' + (visible ? 'fa-eye-slash' : 'fa-eye');
      button.setAttribute('aria-pressed', String(visible));
      button.setAttribute('aria-label', visible ? hide : show);
      button.title = visible ? hide : show;
    }
    set(false);
    button.addEventListener('click', function () {
      set(input.type === 'password');
      input.focus({preventScroll: true});
    });
    if (input.form) input.form.addEventListener('submit', function () { set(false); });
    window.addEventListener('pagehide', function () { set(false); });
    wrap.append(button);
    // the button is as tall as the field (a field in a closed part of the page has no height yet)
    function measure() { if (input.offsetHeight) wrap.style.setProperty('--pw-h', input.offsetHeight + 'px'); }
    measure();
    if (window.ResizeObserver) new ResizeObserver(measure).observe(input);
  });
}
setupPasswordToggles(document);

// A question in a large dialog of the page (not the browser's small one): resolves true for the answer of
// opts.ok, false for Cancel, Escape or a click beside it. The safe answer has the focus. 7.5.0: opts.field
// ({label, max}) adds a line to fill (Enter answers OK); what was written is left in opts.value.
var askCount = 0;
function askDialog(opts) {
  return new Promise(function (resolve) {
    var dialog = document.createElement('dialog');
    if (typeof dialog.showModal !== 'function') { resolve(window.confirm(opts.text)); return; }
    var words = document.body.dataset, id = 'ask-' + (++askCount);
    var icon = document.createElement('div'), title = document.createElement('h2'), text = document.createElement('p');
    var row = document.createElement('div'), cancel = document.createElement('button'), ok = document.createElement('button');
    dialog.className = 'ask-dialog' + (opts.danger ? ' danger' : ' safe');
    dialog.setAttribute('aria-labelledby', id + '-title');
    dialog.setAttribute('aria-describedby', id + '-text');
    icon.className = 'ask-icon';
    icon.innerHTML = '<i class="fa-solid ' + (opts.danger ? 'fa-triangle-exclamation' : 'fa-circle-question') + '" aria-hidden="true"></i>';
    title.id = id + '-title';
    title.textContent = opts.title || words.askTitle || 'Are you sure?';
    text.id = id + '-text';
    text.textContent = opts.text || '';
    row.className = 'ask-buttons';
    cancel.type = ok.type = 'button';
    cancel.textContent = opts.cancel || words.askCancel || 'Cancel';
    ok.textContent = opts.ok || words.askOk || 'OK';
    ok.className = opts.danger ? 'bad' : 'primary';
    row.append(cancel, ok);
    dialog.append(icon, title, text);
    var field = null;
    if (opts.field) {
      var label = document.createElement('label'), caption = document.createElement('span');
      label.className = 'ask-field';
      caption.textContent = opts.field.label || '';
      field = document.createElement('input');
      field.type = 'text';
      field.maxLength = opts.field.max || 200;
      // 7.6.0: a value to start from and a hint (the address of a link in the editor, assets/social.js)
      if (opts.field.value) field.value = opts.field.value;
      if (opts.field.placeholder) field.placeholder = opts.field.placeholder;
      if (opts.field.inputMode) field.inputMode = opts.field.inputMode;
      field.autocomplete = 'off';
      field.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); ok.click(); } });
      label.append(caption, field);
      dialog.append(label);
    }
    dialog.append(row);
    var answer = false;
    cancel.addEventListener('click', function () { dialog.close(); });
    ok.addEventListener('click', function () { answer = true; dialog.close(); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
    dialog.addEventListener('close', function () { if (field) opts.value = field.value.trim(); dialog.remove(); resolve(answer); }, {once: true});
    document.body.append(dialog);
    dialog.showModal();
    (field || cancel).focus();
  });
}

// 7.5.1: the confirmation of an operation of the panel (Server data, Login protection, the changes of Game settings) in
// one window. The guard of the form (the server's name, the password) goes into the window while it is open and back
// into the form before the form goes, so its fields are sent as before; without JavaScript it stays in the form
// (assets/noscript.css). The captcha is drawn once, in the window only: a widget moved in the page reloads its frame
// and stops answering. Its answer is copied into a hidden field of the form. Hidden in the form, the guard's fields are
// not required (a hidden required field would stop the form before the window opens); in the window they are.
var guardTemplate = null, guardBox = null;
function guardSetup() {
  document.querySelectorAll('form .op-guard[data-guard]').forEach(function (guard) {
    if (typeof HTMLDialogElement !== 'function') { guard.removeAttribute('data-guard'); return; }
    guard.querySelectorAll('[required]').forEach(function (field) { field.required = false; field.dataset.guardRequired = '1'; });
    var box = guard.querySelector('.captcha-box');
    if (!box) return;
    if (!guardTemplate) guardTemplate = box.cloneNode(true);
    box.remove();
    guard.dataset.captcha = '1';
  });
}
function guardWindow() {
  if (guardBox) return guardBox;
  var g = {dialog: document.createElement('dialog'), icon: document.createElement('div'), title: document.createElement('h2'),
    text: document.createElement('p'), fields: document.createElement('div'), captcha: document.createElement('div'),
    error: document.createElement('p'), row: document.createElement('div'), no: document.createElement('button'), yes: document.createElement('button')};
  g.dialog.setAttribute('aria-labelledby', 'guard-title');
  g.dialog.setAttribute('aria-describedby', 'guard-text');
  g.icon.className = 'ask-icon';
  g.title.id = 'guard-title';
  g.text.id = 'guard-text';
  g.fields.className = 'guard-fields';
  g.captcha.className = 'guard-captcha';
  g.error.className = 'guard-error';
  g.error.setAttribute('role', 'alert');
  g.row.className = 'ask-buttons';
  g.no.type = g.yes.type = 'button';
  g.row.append(g.no, g.yes);
  g.dialog.append(g.icon, g.title, g.text, g.fields, g.captcha, g.error, g.row);
  document.body.append(g.dialog);
  return guardBox = g;
}
// the one widget of the window: drawn by the provider's script when it loads, or at once when it has loaded already
function guardCaptcha(g) {
  if (g.captcha.firstChild || !guardTemplate) return;
  var box = guardTemplate.cloneNode(true), widget = box.querySelector('[data-sitekey]');
  g.captcha.append(box);
  captchaLook(widget, box);
  var api = widget.classList.contains('cf-turnstile') ? window.turnstile : widget.classList.contains('h-captcha') ? window.hcaptcha : window.grecaptcha;
  if (api && typeof api.render === 'function') {
    if (typeof api.ready === 'function') api.ready(function () { api.render(widget); });
    else api.render(widget);
  } else if (box.dataset.src) {
    loadCaptcha(box);
  }
}
function guardConfirm(form, guard, opts) {
  return new Promise(function (resolve) {
    var g = guardWindow(), words = document.body.dataset, danger = !!opts.danger;
    var needs = !!guard.dataset.captcha && !!guardTemplate, answer = false, mark = document.createComment('guard');
    g.dialog.className = 'ask-dialog guard-dialog ' + (danger ? 'danger' : 'safe');
    g.icon.innerHTML = '<i class="fa-solid ' + (danger ? 'fa-triangle-exclamation' : 'fa-shield-halved') + '" aria-hidden="true"></i>';
    g.title.textContent = opts.title || words.askTitle || 'Are you sure?';
    g.text.textContent = opts.text || '';
    g.text.hidden = !opts.text;
    g.no.textContent = words.askCancel || 'Cancel';
    g.yes.textContent = opts.ok || words.askOk || 'OK';
    g.yes.className = danger ? 'bad' : 'primary';
    g.error.hidden = true;
    g.captcha.hidden = !needs;
    guard.before(mark);
    g.fields.replaceChildren(guard);
    var asked = guard.querySelectorAll('[data-guard-required], [data-pw-toggle]');
    asked.forEach(function (field) { field.required = true; });
    // the field captcha_valid reads (lib/captcha.php): a provider may write its answer into others too
    function token() {
      var box = g.captcha.firstChild, t = box && box.querySelector('[name="' + box.dataset.field + '"]');
      return t && t.value ? t : null;
    }
    function yes() {
      var bad = Array.prototype.find.call(guard.querySelectorAll('input, select'), function (field) { return !field.checkValidity(); });
      if (bad) { bad.reportValidity(); return; }
      if (needs && !token()) {
        g.error.textContent = words.guardCaptcha || 'Complete the verification first.';
        g.error.hidden = false;
        return;
      }
      answer = true;
      g.dialog.close();
    }
    function no() { g.dialog.close(); }
    function key(e) { if (e.key === 'Enter' && e.target instanceof HTMLInputElement) { e.preventDefault(); yes(); } }
    // a click beside the window (on its backdrop) closes it; one inside it, also on its padding, does not
    function outside(e) {
      if (e.target !== g.dialog) return;
      var r = g.dialog.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) g.dialog.close();
    }
    g.yes.addEventListener('click', yes);
    g.no.addEventListener('click', no);
    g.dialog.addEventListener('keydown', key);
    g.dialog.addEventListener('click', outside);
    g.dialog.addEventListener('close', function done() {
      g.dialog.removeEventListener('close', done);
      g.yes.removeEventListener('click', yes);
      g.no.removeEventListener('click', no);
      g.dialog.removeEventListener('keydown', key);
      g.dialog.removeEventListener('click', outside);
      asked.forEach(function (field) { field.required = false; });
      mark.replaceWith(guard);
      if (answer && needs) {
        var t = token(), kept = form.querySelector('input[data-guard-token]');
        if (!kept) {
          kept = document.createElement('input');
          kept.type = 'hidden';
          kept.setAttribute('data-guard-token', '');
          form.append(kept);
        }
        kept.name = t.name;
        kept.value = t.value;
      }
      resolve(answer);
    });
    g.dialog.showModal();
    // drawn once the window is open: a closed one has no width, and the widget would come out compact
    if (needs) guardCaptcha(g);
    var first = guard.querySelector('input:not([type=hidden]), select');
    (first || g.no).focus();
  });
}

// A short note next to what the visitor clicked or sent (the button of the form): above it, or below it when the
// bar of the page leaves no room, with a pointer to it and kept inside the window; it goes away by itself. An
// answer that comes after the button was replaced (by a badge, by new stars) points at what replaced it. With
// nothing on the screen to point at it shows under the bar, in the middle. (7.5.0: once a note at the bottom.)
var noteAnchor = null;
document.addEventListener('click', function (e) {
  if (e.target instanceof Element) noteAnchor = e.target.closest('button, a, summary, label, input, select, [role=button]') || e.target;
}, true);
document.addEventListener('submit', function (e) { noteAnchor = e.submitter || e.target; }, true);
function toast(text, bad, anchor) {
  if (!text) return;
  var at = [anchor, noteAnchor].find(function (el) {
    return el && el.isConnected && el !== document.body && el.getClientRects().length > 0;
  }) || null;
  var host = (at && at.closest('dialog[open]')) || document.body;
  document.querySelectorAll('.click-note').forEach(function (old) { old.remove(); });
  var note = document.createElement('div');
  note.className = 'click-note enter' + (bad ? ' bad' : '');
  note.setAttribute('role', bad ? 'alert' : 'status');
  note.textContent = text;
  host.append(note);
  placeNote(note, at, host);
  requestAnimationFrame(function () { requestAnimationFrame(function () { note.classList.remove('enter'); }); });
  var gone = false;
  function drop() {
    if (gone) return;
    gone = true;
    window.removeEventListener('resize', drop);
    note.classList.add('gone');
    setTimeout(function () { note.remove(); }, 400);
  }
  window.addEventListener('resize', drop);
  setTimeout(drop, bad ? 6500 : 3500);
}
function placeNote(note, at, host) {
  var gap = 10, edge = 8;
  // in an open dialog the note stays inside its box: the dialog clips what goes out of it
  var box = host !== document.body ? host.getBoundingClientRect() : null;
  if (box) note.style.maxWidth = Math.max(120, box.width - 2 * edge) + 'px';
  var w = note.offsetWidth, h = note.offsetHeight;
  var bar = document.querySelector('header.top');
  var barBottom = bar ? Math.max(0, bar.getBoundingClientRect().bottom) : 0;
  if (box) barBottom = Math.max(0, box.top);
  var r = at ? at.getBoundingClientRect() : null;
  if (!r || r.bottom < barBottom || r.top > window.innerHeight) {
    note.classList.add('fixed', 'loose');
    note.style.left = Math.max(edge, (window.innerWidth - w) / 2) + 'px';
    note.style.top = (barBottom + gap) + 'px';
    return;
  }
  var lo = box ? box.left + edge : edge;
  var hi = box ? box.right - w - edge : window.innerWidth - w - edge;
  var left = Math.min(Math.max(lo, r.left + r.width / 2 - w / 2), Math.max(lo, hi));
  var top = r.top - h - gap;
  if (top < barBottom + edge) { top = r.bottom + gap; note.classList.add('below'); }
  note.style.setProperty('--tip-x', Math.min(Math.max(14, r.left + r.width / 2 - left), w - 14) + 'px');
  // from the window to the box the note sits in: the page, or the open dialog of the button
  var base = {x: -window.scrollX, y: -window.scrollY};
  if (box) base = {x: box.left + host.clientLeft - host.scrollLeft, y: box.top + host.clientTop - host.scrollTop};
  note.style.left = (left - base.x) + 'px';
  note.style.top = (top - base.y) + 'px';
}

// "Remove from rotation" (lib/rotation.php): asked in a large dialog, then sent; the button turns into
// "Restore (30 s)" that cancels the removal until the game host takes it (pages/maplist.php, action undo).
// "Add to rotation" and a player's request (lib/requests.php) ask too, then the button becomes a badge.
// The forms are found when sent: the ones of the preview's dialog (p=maptools) come later than the page.
function setupRotationRemovals() {
  // the waiting removals listed on the admin page count their seconds down
  document.querySelectorAll('.rotation-pending [data-until]').forEach(function (note) {
    var until = Number(note.dataset.until) * 1000, start = Date.now(), skew = until - Date.now();
    var timer = setInterval(function () {
      var left = Math.ceil((skew - (Date.now() - start)) / 1000);
      if (left > 0) { note.textContent = note.textContent.replace(/\d+/, String(left)); return; }
      clearInterval(timer);
      note.textContent = note.dataset.wait || '';
    }, 1000);
  });
  if (!window.fetch || !window.FormData) return;
  // the words of the dialogs and the countdown (lib/rotation.php rotation_texts), once a page
  function words() { var texts = document.getElementById('rotation-texts'); return texts ? texts.dataset : {}; }
  var fill = function (pattern, value) { return String(pattern || '%s').replace(/%[ds]/, value); };
  // the form's address: form.action would be its button named "action", not the attribute
  function target(form) { return new URL(form.getAttribute('action') || '', location.href).href; }
  // only a JSON answer with what was asked for counts (a login page or an error page is a failure)
  function send(url, body, needs) {
    return fetch(url, {method: 'POST', body: body, headers: {Accept: 'application/json'}, credentials: 'same-origin'}).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (j) {
        if (!r.ok || !j || !j[needs]) throw new Error((j && j.error) || ('HTTP ' + r.status));
        return j;
      });
    });
  }
  document.addEventListener('submit', function (e) {
    var form = e.target, T = words();
    if (!form.matches) return;
    if (form.matches('form[data-rotation-remove]')) {
      var button = form.querySelector('button[value=remove]');
      if (!button) return;
      e.preventDefault();
      if (button.disabled) return;
      askDialog({title: T.title, text: form.dataset.confirm, ok: T.ok, cancel: T.cancel, danger: true}).then(function (yes) {
        if (!yes) return;
        button.disabled = true;
        var body = new FormData(form);
        body.set('action', 'remove');
        send(target(form), body, 'job').then(function (answer) { countdown(form, button, answer); }).catch(function (problem) {
          button.disabled = false;
          toast(fill(T.failed, problem.message), true, button);
        });
      });
    } else if (form.matches('form[data-rotation-add]')) {
      // "Add to rotation" (an admin, a moderator: a card of All maps, a map's page, the preview)
      var add = form.querySelector('button[value=add]');
      if (!add) return;
      e.preventDefault();
      if (add.disabled) return;
      askDialog({title: form.dataset.title, text: form.dataset.question, ok: form.dataset.ok, cancel: T.cancel}).then(function (yes) {
        if (!yes) return;
        add.disabled = true;
        var body = new FormData(form);
        body.set('action', 'add');
        send(target(form), body, 'job').then(function (answer) {
          var queued = document.createElement('span'), mine = null;
          queued.className = 'badge info rotation-queued';
          queued.textContent = T.queued || answer.message || '';
          sameForms(form, 'form[data-rotation-add]').forEach(function (f) {
            var copy = queued.cloneNode(true);
            f.replaceWith(copy);
            if (f === form) mine = copy;
          });
          toast(answer.message || T.queued, false, mine);
        }).catch(function (problem) {
          add.disabled = false;
          toast(fill(T.failed, problem.message), true, add);
        });
      });
    } else if (form.matches('form[data-request]')) {
      // a player asks for the rotation or for coop, or supports the request of others
      var ask = form.querySelector('button[type=submit]');
      e.preventDefault();
      if (!ask || ask.disabled) return;
      askDialog({title: form.dataset.title, text: form.dataset.question, ok: form.dataset.ok, cancel: T.cancel}).then(function (yes) {
        if (!yes) return;
        ask.disabled = true;
        send(target(form), new FormData(form), 'badge').then(function (answer) {
          var badge = document.createElement('template'), mine = null;
          badge.innerHTML = answer.badge;
          sameForms(form, 'form[data-request]').forEach(function (f) {
            var copy = badge.content.cloneNode(true), first = copy.firstElementChild;
            f.replaceWith(copy);
            if (f === form) mine = first;
          });
          toast(answer.message || '', false, mine);
        }).catch(function (problem) {
          ask.disabled = false;
          toast(problem.message, true, ask);
        });
      });
    }
  });
  // the forms of the same map (and kind) on the page: a card, the map's page and the preview follow one answer
  function sameForms(form, selector) {
    var map = (form.dataset.map || '').toLowerCase(), kind = form.elements.kind ? form.elements.kind.value : '';
    return Array.prototype.filter.call(document.querySelectorAll(selector), function (f) {
      return f === form || ((f.dataset.map || '').toLowerCase() === map && f.getAttribute('action') === form.getAttribute('action')
        && (f.elements.kind ? f.elements.kind.value : '') === kind);
    });
  }
  function countdown(form, button, answer) {
    var T = words();
    var undo = document.createElement('button'), end = Date.now() + (Number(answer.seconds) || 30) * 1000, timer;
    var row = form.closest('tr, li, .chips');
    undo.type = 'button';
    undo.className = 'btn small undo';
    function tick() {
      var left = Math.ceil((end - Date.now()) / 1000);
      if (left > 0) {
        undo.innerHTML = '<i class="fa-solid fa-rotate-left" aria-hidden="true"></i> ';
        undo.append(fill(T.undo, left));
        return;
      }
      clearInterval(timer);
      settle();
    }
    // 7.7.0 (audit WWW-25): the end of the undo window is no removal yet: the badge waits for the answer of the game host
    // (lib/rotation.php rotation_job_state) - removed, refused with its words, or cancelled (a Restore that went
    // through: the button comes back); without an answer for long it stays unconfirmed
    function settle() {
      var badge = document.createElement('span'), tries = 0;
      badge.className = 'badge info rotation-pending-badge';
      badge.textContent = T.pending || '';
      badge.setAttribute('role', 'status');
      undo.replaceWith(badge);
      function ask() {
        var address = new URL(target(form));
        address.searchParams.set('job', answer.job);
        fetch(address.href, {headers: {Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store'}).then(function (r) {
          return r.ok ? r.json() : null;
        }).then(function (j) {
          var status = j && j.status;
          if (status === 'ok') {
            badge.className = 'badge rotation-done';
            badge.textContent = T.removed || '';
            if (row) row.classList.add('rotation-removed');
          } else if (status === 'error') {
            badge.className = 'badge bad rotation-pending-badge';
            badge.textContent = fill(T.refused, j.message || '');
          } else if (status === 'gone') {
            badge.replaceWith(button);
            button.disabled = false;
          } else later();
        }).catch(later);
      }
      function later() {
        if (++tries < 40) setTimeout(ask, 3000);
        else badge.textContent = T.unconfirmed || '';
      }
      setTimeout(ask, 1500);
    }
    undo.addEventListener('click', function () {
      clearInterval(timer);
      undo.disabled = true;
      var body = new FormData();
      body.set('csrf', form.elements.csrf.value);
      body.set('action', 'undo');
      body.set('job', answer.job);
      send(target(form), body, 'ok').then(function (reply) {
        undo.replaceWith(button);
        button.disabled = false;
        toast(reply.message || T.restored, false, button);
        button.focus();
      }).catch(function (problem) {
        toast(fill(T.failed, problem.message), true, undo);
        end = Date.now();
        tick();
      });
    });
    button.replaceWith(undo);
    tick();
    timer = setInterval(tick, 250);
    undo.focus();
  }
}
// A picture of a map the server is still drawing (503 while two others are drawn, pages/api.php) is asked
// for again a few times, with a growing pause; one that never comes shows its frame faded.
function setupThumbRetries() {
  function retry(img) {
    var tries = Number(img.dataset.tries || 0);
    if (tries >= 4 || !img.getAttribute('src')) { img.classList.add('thumb-failed'); return; }
    img.dataset.tries = String(tries + 1);
    setTimeout(function () {
      var next = new URL(img.getAttribute('src'), location.href);
      next.searchParams.set('try', String(tries + 1));
      img.src = next.href;
    }, 1500 * Math.pow(2, tries) + Math.random() * 600);
  }
  document.addEventListener('error', function (e) {
    var img = e.target;
    if (img && img.tagName === 'IMG' && img.hasAttribute('data-retry')) retry(img);
  }, true);
  document.querySelectorAll('img[data-retry]').forEach(function (img) {
    if (img.complete && img.naturalWidth === 0) retry(img);
  });
}
setupThumbRetries();

// The heart of a map (lib/community.php): sent with fetch, then every heart of the same map on the page
// follows the answer (and the counter of the map page). Without JavaScript the form posts and comes back.
function setupFavorites() {
  if (!window.fetch || !window.FormData) return;
  // 7.5.2: the number as the server writes it (fmt_num: thousands apart by a space that does not break)
  function favNumber(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0'); }
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('form[data-fav]')) return;
    e.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    var action = form.getAttribute('action') || '';
    var map = form.querySelector('[name=map]').value;
    var heart = form.querySelector('button');
    form.setAttribute('aria-busy', 'true');
    fetch(new URL(action, location.href).href, {method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(function (r) {
        return r.json().catch(function () { return null; }).then(function (j) {
          if (!r.ok || !j || typeof j.on !== 'boolean') throw new Error((j && j.error) || ('HTTP ' + r.status));
          return j;
        });
      })
      .then(function (j) {
        document.querySelectorAll('form[data-fav]').forEach(function (f) {
          if (f.getAttribute('action') !== action || f.querySelector('[name=map]').value.toLowerCase() !== map.toLowerCase()) return;
          var button = f.querySelector('button'), label = j.on ? f.dataset.on : f.dataset.off;
          f.querySelector('[name=op]').value = j.on ? 'unfav' : 'fav';
          button.setAttribute('aria-pressed', j.on ? 'true' : 'false');
          button.title = label;
          button.setAttribute('aria-label', label + ': ' + f.querySelector('[name=map]').value);
          var row = f.closest('.community-list tr');
          if (row) row.classList.toggle('fav-gone', !j.on);
        });
        if (typeof j.count === 'number') {
          document.querySelectorAll('[data-fav-count][data-fav-map]').forEach(function (count) {
            if (count.dataset.favMap !== map.toLowerCase()) return;
            count.textContent = favNumber(j.count);
            count.title = j.count_text || '';
          });
        }
        toast(j.notice || j.message, false, heart);
      })
      .catch(function (err) { toast(err.message, true, heart); })
      .then(function () { form.removeAttribute('aria-busy'); });
  });
  // a list of moderation: one box selects every row
  document.addEventListener('change', function (e) {
    var all = e.target;
    if (!all.matches || !all.matches('input[data-check-all]')) return;
    var table = all.closest('table');
    if (table) table.querySelectorAll('tbody input[type=checkbox][name="items[]"]').forEach(function (c) { c.checked = all.checked; });
  });
}
setupFavorites();

// 7.5.0: the vote on a climb map's difficulty (lib/social.php tier_tile): the answer's tile replaces this one
function setupTierPoll() {
  if (!window.fetch || !window.FormData || !window.DOMParser) return;
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('form[data-tier-poll]') || !e.submitter || !e.submitter.name) return;
    e.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    var button = e.submitter, body = new FormData(form);
    body.set(button.name, button.value);
    form.setAttribute('aria-busy', 'true');
    fetch(new URL(form.getAttribute('action') || '', location.href).href, {method: 'POST', body: body, headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(function (r) {
        return r.json().catch(function () { return null; }).then(function (j) {
          if (!r.ok || !j || typeof j.html !== 'string') throw new Error((j && j.error) || ('HTTP ' + r.status));
          return j;
        });
      })
      .then(function (j) {
        var tile = form.closest('.tier-tile');
        var next = j.html ? new DOMParser().parseFromString(j.html, 'text/html').querySelector('.tier-tile') : null;
        var focus = null;
        if (tile && next) {
          tile.replaceWith(next);
          focus = next.querySelector('button[name=tier][value="' + button.value + '"]');
          if (focus) focus.focus();
        } else {
          form.removeAttribute('aria-busy');
        }
        toast(j.message, false, focus || next || button);
      })
      .catch(function (err) { form.removeAttribute('aria-busy'); toast(err.message, true, button); });
  });
}
setupTierPoll();

document.addEventListener('DOMContentLoaded', function () {
  // the music under a replay (lib/music.php): none until the visitor picks a track; the track and the
  // volume stay in this browser, and the music plays while the replay plays (its zs-replay events). A
  // track longer than what is left of the run starts at a random place and fades in; a shorter one (and
  // every track at its end) starts again. The bar of the track moves it; the volume goes up to 150 %.
  document.querySelectorAll('.replay-music').forEach(function (box) {
    var card = box.closest('.card') || box.parentNode;
    var pick = box.querySelector('[data-music-pick]'), volume = box.querySelector('[data-music-volume]');
    var seek = box.querySelector('[data-music-seek]'), seekRow = box.querySelector('.music-seek');
    var nowText = box.querySelector('[data-music-now]'), lengthText = box.querySelector('[data-music-length]');
    var levelText = box.querySelector('[data-music-level]'), mute = box.querySelector('[data-music-mute]');
    var audio = new Audio(), playing = false, run = null, begun = false, seeking = false, fade = 0, fading = 1, graph = null;
    audio.loop = true;
    audio.preload = 'metadata';
    function kept(key) { try { return localStorage.getItem(key); } catch (e) { return null; } }
    function keep(key, value) { try { localStorage.setItem(key, value); } catch (e) { /* private mode */ } }
    var track = kept('zs-music-track'), level = kept('zs-music-volume'), muted = kept('zs-music-muted') === '1';
    if (track && Array.prototype.some.call(pick.options, function (o) { return o.value === track; })) pick.value = track;
    if (level !== null && level !== '' && !isNaN(level)) volume.value = level;
    function loud() { return Math.min(1.5, Math.max(0, volume.value / 100)); }
    function applyVolume() {
      var v = muted ? 0 : loud() * fading;
      if (graph) { audio.volume = 1; graph.gain.gain.value = v; }
      else audio.volume = Math.min(1, v);
      if (levelText) levelText.textContent = volume.value + '%';
    }
    // above 100 %: the Web Audio API (the element alone stops at the file's own level), a limiter
    // keeping the peaks; made at a click (a browser starts the sound of a page only after one)
    function boost() {
      if (graph || loud() <= 1) return;
      var Context = window.AudioContext || window.webkitAudioContext;
      if (!Context) return;
      try {
        var ctx = new Context(), source = ctx.createMediaElementSource(audio), gain = ctx.createGain(), limit = ctx.createDynamicsCompressor();
        limit.threshold.value = -3; limit.knee.value = 6; limit.ratio.value = 12; limit.attack.value = 0.003; limit.release.value = 0.25;
        source.connect(gain); gain.connect(limit); limit.connect(ctx.destination);
        graph = {ctx: ctx, gain: gain};
      } catch (e) { graph = null; }
      applyVolume();
    }
    // the button beside the slider mutes and unmutes; the music plays on silently, in step with the run
    function paintMute() {
      if (!mute) return;
      var words = mute.getAttribute(muted ? 'data-label-unmute' : 'data-label-mute') || '', icon = mute.querySelector('.fa-solid');
      mute.setAttribute('aria-pressed', muted ? 'true' : 'false');
      mute.setAttribute('aria-label', words);
      mute.title = words;
      if (icon) { icon.classList.toggle('fa-volume-high', !muted); icon.classList.toggle('fa-volume-xmark', muted); }
      box.classList.toggle('muted', muted);
    }
    function setMuted(on) {
      muted = on;
      keep('zs-music-muted', on ? '1' : '0');
      paintMute();
      applyVolume();
    }
    function clock(s) { s = Math.max(0, Math.floor(s || 0)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); }
    function showTime() {
      var d = audio.duration;
      if (!isFinite(d) || d <= 0) return;
      lengthText.textContent = clock(d);
      if (seeking) return;
      nowText.textContent = clock(audio.currentTime);
      seek.value = String(Math.round(audio.currentTime / d * 1000));
    }
    function fadeIn() {
      var from = performance.now();
      cancelAnimationFrame(fade);
      fading = 0;
      applyVolume();
      (function step(now) {
        fading = Math.min(1, Math.max(0, (now - from) / 1500));
        applyVolume();
        if (fading < 1) fade = requestAnimationFrame(step);
      })(from);
    }
    // the first play of a track: longer than what is left of the run, it starts at a random place
    function startTrack() {
      begun = true;
      var d = audio.duration, left = run ? Math.max(0, (run.len - run.t) / 60 / (run.speed || 1)) : 0;
      if (isFinite(d) && d > 0 && left > 0 && d > left + 5) audio.currentTime = Math.random() * (d - left);
      fadeIn();
    }
    function sync() {
      var option = pick.selectedOptions[0], src = option && option.value ? option.getAttribute('data-src') : '';
      if (!src) { audio.pause(); audio.removeAttribute('src'); audio.load(); seekRow.hidden = true; return; }
      seekRow.hidden = false;
      if (audio.getAttribute('src') !== src) {
        audio.src = src;
        begun = false;
        nowText.textContent = lengthText.textContent = '0:00';
        seek.value = '0';
      }
      if (!playing) { audio.pause(); return; }
      boost();
      if (graph && graph.ctx.state === 'suspended') graph.ctx.resume();
      if (!begun) {
        if (audio.readyState >= 1) startTrack();
        else audio.addEventListener('loadedmetadata', function () { if (playing && !begun) startTrack(); }, {once: true});
      }
      audio.play().catch(function () { /* blocked until a gesture: the next play starts it */ });
    }
    audio.addEventListener('loadedmetadata', showTime);
    audio.addEventListener('timeupdate', showTime);
    seek.addEventListener('input', function () {
      seeking = true;
      var d = audio.duration;
      if (isFinite(d) && d > 0) nowText.textContent = clock(seek.value / 1000 * d);
    });
    seek.addEventListener('change', function () {
      var d = audio.duration;
      if (isFinite(d) && d > 0) { audio.currentTime = seek.value / 1000 * d; begun = true; }
      seeking = false;
    });
    pick.addEventListener('change', function () { keep('zs-music-track', pick.value); sync(); });
    if (mute) mute.addEventListener('click', function () { setMuted(!muted); });
    volume.addEventListener('input', function () {
      // moving the volume means hearing it
      if (muted) setMuted(false);
      boost();
      if (graph && graph.ctx.state === 'suspended' && playing) graph.ctx.resume();
      applyVolume();
      keep('zs-music-volume', volume.value);
    });
    // on the card, not the viewer: opening another demo file puts a new viewer in its place
    card.addEventListener('zs-replay', function (e) { playing = !!e.detail.playing; run = e.detail; sync(); });
    document.addEventListener('visibilitychange', function () { if (document.hidden) audio.pause(); else if (playing) sync(); });
    paintMute();
    applyVolume();
    // a track kept from an earlier visit: its length shows before the replay plays
    if (pick.value) sync();
  });
  guardSetup();
  // a list whose options carry their own question (the reset of all maps names the chosen server)
  document.querySelectorAll('form[data-confirm] select[data-confirm-from]').forEach(function (pick) {
    var set = function () {
      var o = pick.options[pick.selectedIndex];
      if (o && o.dataset.confirm) pick.form.setAttribute('data-confirm', o.dataset.confirm);
    };
    pick.addEventListener('change', set);
    set();
  });
  // a form that asks before it goes (deleting a run, a track): the question in a dialog of the page
  document.querySelectorAll('form[data-confirm]:not([data-rotation-remove])').forEach(function (f) {
    var asked = false;
    f.addEventListener('submit', function (e) {
      if (asked) return;
      e.preventDefault();
      var button = e.submitter;
      // data-reason names a line to fill in the dialog; it goes in the form's hidden reason
      var reason = f.dataset.reason ? f.querySelector('input[type=hidden][name=reason]') : null;
      var opts = {title: f.dataset.title, text: f.getAttribute('data-confirm'), ok: (button ? button.textContent.trim() : '') || f.dataset.ok,
        danger: !f.hasAttribute('data-safe'), field: reason ? {label: f.dataset.reason, max: +(reason.dataset.max || 200)} : null};
      // a confirmation of the panel (its guard: the server's name, the password, the captcha) asks in its window
      var guard = f.querySelector('.op-guard[data-guard]');
      (guard ? guardConfirm(f, guard, opts) : askDialog(opts)).then(function (yes) {
        if (!yes) return;
        if (reason) reason.value = opts.value || '';
        submitAccepted(f, button, function (on) { asked = on; });
      });
    });
  });
  // Sends a form already said yes to: its submit handler lets it through while pass(true) holds (given back also when
  // the sending throws); the button's name and value go with the form as a click would send them
  function submitAccepted(f, button, pass) {
    pass(true);
    try {
      if (f.requestSubmit) f.requestSubmit(button || undefined);
      else {
        if (button && button.name) {
          var kept = document.createElement('input');
          kept.type = 'hidden'; kept.name = button.name; kept.value = button.value;
          f.append(kept);
        }
        f.submit();
      }
    } finally {
      pass(false);
    }
  }
  // 7.5.1: a form of the panel without a question of its own (Login protection, the changes of Game settings) asks its
  // guard in the window too; data-guard-for names the one button that needs it (the review of the changes does not)
  document.querySelectorAll('form:not([data-confirm])').forEach(function (f) {
    var guard = f.querySelector('.op-guard[data-guard]');
    if (!guard) return;
    var asked = false;
    f.addEventListener('submit', function (e) {
      var button = e.submitter;
      if (asked || (guard.dataset.guardFor && (!button || button.value !== guard.dataset.guardFor))) return;
      e.preventDefault();
      var label = button ? button.textContent.trim() : '';
      guardConfirm(f, guard, {title: label, text: guard.dataset.guardText, ok: label, danger: !!button && button.classList.contains('bad')}).then(function (yes) {
        if (!yes) return;
        submitAccepted(f, button, function (on) { asked = on; });
      });
    });
  });
  // a button that asks before it goes, one of several in its form (hiding ratings in the moderation)
  document.querySelectorAll('form:not([data-confirm])').forEach(function (f) {
    if (!f.querySelector('button[data-confirm]')) return;
    var asked = false;
    f.addEventListener('submit', function (e) {
      var button = e.submitter;
      if (asked || !button || !button.hasAttribute('data-confirm')) return;
      e.preventDefault();
      askDialog({text: button.getAttribute('data-confirm'), ok: button.textContent.trim(), danger: !button.hasAttribute('data-safe')}).then(function (yes) {
        if (!yes) return;
        submitAccepted(f, button, function (on) { asked = on; });
      });
    });
  });
  setupRotationRemovals();
  // A live card (the card of a server and the presence of a player, lib/server_live.php) asks for itself every 7 seconds and is
  // changed part by part, so the words typed into the chat, the focus and the place in the chat stay
  document.querySelectorAll('[data-live-url]').forEach(function (liveCard) {
    var deadline, expiryTimer, pending = false;
    // a sample that ran out stays on the page, but the card says it is the last one known
    function showFresh(fresh) {
      liveCard.classList.toggle('is-stale', !fresh);
      liveCard.querySelectorAll('[data-live-fresh]').forEach(function (e) { e.hidden = !fresh; });
      liveCard.querySelectorAll('[data-live-stale]').forEach(function (e) { e.hidden = fresh; });
    }
    function expireLive() {
      if (deadline <= Date.now()) showFresh(false);
    }
    function scheduleExpiry(seconds) {
      clearTimeout(expiryTimer);
      var milliseconds = Math.ceil(seconds * 1000);
      deadline = Date.now() + milliseconds;
      showFresh(milliseconds > 0);
      expiryTimer = setTimeout(expireLive, milliseconds);
    }
    async function refreshLive() {
      expireLive();
      if (document.hidden || pending) return;
      pending = true;
      var controller = new AbortController();
      var timeout = setTimeout(function () { controller.abort(); }, 8000);
      var started = Date.now();
      try {
        var response = await fetch(liveCard.dataset.liveUrl, {cache:'no-store', signal:controller.signal});
        if (!response.ok) return;
        var payload = await response.json();
        var next = new DOMParser().parseFromString(payload.html, 'text/html').querySelector('[data-live-url]');
        if (!next) return;
        var remaining = Math.max(0, Number(next.dataset.remaining) - (Date.now() - started) / 1000);
        liveCard = liveUpdate(liveCard, next);
        scheduleExpiry(remaining);
      } catch (err) {
        // The previous sample expires on its own when the network is unavailable.
      } finally {
        clearTimeout(timeout);
        pending = false;
      }
    }
    scheduleExpiry(Number(liveCard.dataset.remaining));
    setInterval(refreshLive, 7000);
    // 7.8.0: the chat of the card asks for the card now (a message sent, or the game's line being waited for)
    document.addEventListener('zs-live-refresh', function () { refreshLive(); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) refreshLive(); });
  });
  // the time left of a map counts down between the samples
  if (document.querySelector('.server-live')) setInterval(liveClocks, 1000);
  // the menu's panel on a narrow screen (style.css): the button under the bar opens it, Escape or a click
  // elsewhere closes it, and a window grown past the width of the panel forgets it
  var navButton = document.querySelector('.menu-toggle');
  if (navButton) {
    var header = navButton.closest('header.top');
    function closeMenu() { navButton.setAttribute('aria-expanded','false'); header.classList.remove('menu-open'); }
    header.classList.add('has-toggle');
    navButton.addEventListener('click', function () {
      var open = navButton.getAttribute('aria-expanded') !== 'true';
      navButton.setAttribute('aria-expanded', String(open));
      header.classList.toggle('menu-open', open);
    });
    header.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && navButton.getAttribute('aria-expanded') === 'true') { closeMenu(); navButton.focus(); }
    });
    document.addEventListener('click', function (event) { if (!header.contains(event.target)) closeMenu(); });
    var wide = window.matchMedia('(min-width: 62.01rem)');
    if (wide.addEventListener) wide.addEventListener('change', function (e) { if (e.matches) closeMenu(); });
  }
  // the account's menu on a narrow screen: its button names the open part and unfolds the others
  var accountSide = document.querySelector('.account-side.account-fold');
  if (accountSide) {
    var accountToggle = accountSide.querySelector('.account-menu-toggle');
    accountSide.classList.add('js');
    accountToggle.addEventListener('click', function () {
      accountToggle.setAttribute('aria-expanded', accountSide.classList.toggle('open') ? 'true' : 'false');
    });
  }
  // the lists under the entries of the short menu open under the pointer and the focus (style.css); Escape closes the open
  // one until the pointer or the focus comes back to it
  var drops = document.querySelectorAll('.nav-drop');
  if (drops.length) {
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      drops.forEach(function (drop) {
        if (!drop.matches(':hover') && !drop.contains(document.activeElement)) return;
        drop.classList.add('closed');
        if (drop.querySelector('.nav-pages').contains(document.activeElement)) drop.querySelector('.nav-top').focus();
      });
    });
    drops.forEach(function (drop) {
      // not when it leaves: Firefox opens the list again as it vanishes from under the pointer
      function back(e) { if (!drop.contains(e.relatedTarget)) drop.classList.remove('closed'); }
      drop.addEventListener('pointerenter', back);
      drop.addEventListener('focusin', back);
    });
  }
  // the panel's menu on a narrow screen (style.css): its button names the open page and unfolds the others
  var adminSide = document.querySelector('.admin-side');
  if (adminSide) {
    var adminToggle = adminSide.querySelector('.admin-side-toggle');
    adminSide.classList.add('js');
    // the groups that fold: the one of the open page is open, the others as they were left in this browser
    var folds = adminSide.querySelectorAll('details[data-panel-group]'), kept = {};
    try { kept = JSON.parse(localStorage.getItem('zs-panel-groups') || '{}') || {}; } catch (ignored) {}
    folds.forEach(function (group) {
      if (kept[group.dataset.panelGroup]) group.open = true;
      // a click, not the event "toggle": that one comes for the group the page itself opened too
      group.querySelector('summary').addEventListener('click', function () {
        kept[group.dataset.panelGroup] = !group.open;
        try { localStorage.setItem('zs-panel-groups', JSON.stringify(kept)); } catch (ignored) {}
      });
    });
    // the open page in sight in a list longer than the window
    var openLink = adminSide.querySelector('.admin-side-link.on');
    if (openLink && openLink.offsetTop + openLink.offsetHeight > adminSide.clientHeight) {
      adminSide.scrollTop = openLink.offsetTop - (adminSide.clientHeight - openLink.offsetHeight) / 2;
    }
    adminToggle.addEventListener('click', function () {
      var open = adminToggle.getAttribute('aria-expanded') !== 'true';
      adminToggle.setAttribute('aria-expanded', String(open));
      adminSide.classList.toggle('open', open);
    });
  }
  // 7.6.1: a field one file is dropped on or picked in ([data-dropzone], as the music's: style.css .dropzone) shows the
  // file's name and size; the forms with scripts of their own (music-upload.js, icon-upload.js) have no data-dropzone
  document.querySelectorAll('[data-dropzone]').forEach(function (zone) {
    var picker = zone.querySelector('input[type=file]'), named = zone.querySelector('[data-file-name]'), blank = named ? named.textContent : '';
    if (!picker) return;
    function show() {
      var file = picker.files && picker.files[0];
      if (named) named.textContent = file ? file.name + ' · ' + (file.size >= 1048576 ? (file.size / 1048576).toFixed(1) + ' MB'
        : Math.max(1, Math.round(file.size / 1024)) + ' KB') : blank;
      zone.classList.toggle('has-file', !!file);
    }
    picker.addEventListener('change', show);
    if (window.DataTransfer) {
      zone.addEventListener('dragover', function (event) {
        if (!event.dataTransfer || Array.prototype.indexOf.call(event.dataTransfer.types, 'Files') < 0) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        zone.classList.add('over');
      });
      zone.addEventListener('dragleave', function (event) { if (!zone.contains(event.relatedTarget)) zone.classList.remove('over'); });
      zone.addEventListener('drop', function (event) {
        var file = event.dataTransfer && event.dataTransfer.files[0];
        event.preventDefault();
        zone.classList.remove('over');
        if (!file) return;
        var transfer = new DataTransfer();
        transfer.items.add(file);
        picker.files = transfer.files;
        picker.dispatchEvent(new Event('change', {bubbles: true}));
      });
    }
    show();
  });
  // What came of a form that leads back to a card (…#times) stays above the window: it moves to the top of that card, or in
  // front of a smaller thing (a comment, the rating), and the page comes to it. Without an anchor it is in sight already.
  var said = document.querySelectorAll('.flash-note');
  if (said.length && location.hash.length > 1) {
    var aim = null;
    try { aim = document.getElementById(decodeURIComponent(location.hash.slice(1))); } catch (err) { /* a damaged address */ }
    if (aim && aim.closest('#content > *') && aim.getClientRects().length && !aim.parentElement.closest('details:not([open])')) {
      var home = aim.matches('.card') ? aim : aim.closest('table') && aim.closest('.card');
      if (home) home.prepend(...said);
      else aim.before(...said);
    }
    said[0].scrollIntoView();
  }
  // "/" anywhere outside a field goes to the search of the site (its key shows in the field)
  document.addEventListener('keydown', function (e) {
    if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) return;
    if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable], .replay')) return;
    var field = document.querySelector('.hsearch input[type=search]');
    if (!field || !field.offsetParent) return;
    e.preventDefault();
    field.focus();
    field.select();
  });
  // A list that sends its form with another choice: the servers in the header, the orders of the page Lists. The arrows go
  // through a closed list option by option, so after such a key a button beside it (or Enter) sends; a choice of the
  // mouse, of a finger or of the opened list goes at once.
  document.querySelectorAll('select[data-autosubmit]').forEach(function (list) {
    var stepped = false;
    var apply = document.createElement('button');
    apply.className = 'auto-apply';
    apply.textContent = list.dataset.apply;
    apply.hidden = true;
    list.after(apply);
    list.addEventListener('pointerdown', function () { stepped = false; });
    list.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !apply.hidden) {
        e.preventDefault();
        list.form.submit();
      } else if (e.altKey || e.key === 'Enter' || e.key === ' ' || e.key === 'F4') stepped = false;
      else if (e.key.length === 1 || /^(Arrow|Home|End|Page)/.test(e.key)) stepped = true;
    });
    list.addEventListener('change', function () {
      if (stepped) apply.hidden = false;
      else list.form.submit();
    });
    // a page the browser brings back holds the choice that led away from it, not the one it shows
    window.addEventListener('pageshow', function () {
      var shown = Array.prototype.find.call(list.options, function (o) { return o.defaultSelected; }) || list.options[0];
      if (shown) shown.selected = true;
      apply.hidden = true;
      stepped = false;
    });
  });
  // Complete tables sort locally. Paginated tables use links that sort the whole query.
  // Keep the selected column in view across a server-side sort on a narrow screen.
  var scrollTables = Array.from(document.querySelectorAll('.scroll'));
  var sortScrollKey = 'zs-sort-scroll';
  try {
    var savedScroll = JSON.parse(sessionStorage.getItem(sortScrollKey));
    sessionStorage.removeItem(sortScrollKey);
    if (savedScroll && location.href === savedScroll.href && scrollTables[savedScroll.index]) {
      scrollTables[savedScroll.index].scrollLeft = savedScroll.left;
    }
  } catch (err) { /* Browsing with storage disabled still supports sort links. */ }
  document.addEventListener('click', function (event) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var link = event.target.closest('a.order-link');
    var wrapper = link && link.closest('.scroll');
    if (!wrapper || !wrapper.scrollLeft) return;
    try {
      sessionStorage.setItem(sortScrollKey, JSON.stringify({href:link.href, index:scrollTables.indexOf(wrapper), left:wrapper.scrollLeft}));
    } catch (err) { /* Storage is optional. */ }
  });
  document.querySelectorAll('table.sortable').forEach(function (table) {
    var heads = table.tHead ? Array.prototype.slice.call(table.tHead.rows[0].cells) : [];
    var body = table.tBodies[0];
    if (!body) return;
    var rows = Array.from(body.rows);
    var order = [];
    var collator = new Intl.Collator(document.documentElement.lang || undefined, { numeric:true, sensitivity:'base' });
    var values = rows.map(function (row) {
      return Array.from(row.cells, function (cell) {
        var text = (cell.dataset.v === undefined ? cell.textContent : cell.dataset.v).trim();
        var number = text.replace(/[\s%]/g, '');
        if (!text || text === '–' || text === '-') return null;
        return /^-?\d+(\.\d+)?$/.test(number) ? Number(number) : text;
      });
    });
    heads.forEach(function (th, col) {
      if (!th.textContent.trim() || th.querySelector('a, button')) return;
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'sort-column';
      while (th.firstChild) button.appendChild(th.firstChild);
      th.appendChild(button);
      button.addEventListener('click', function () {
        var at = order.findIndex(function (term) { return term.col === col; });
        if (at < 0) order.push({col:col, direction:1});
        else if (order[at].direction === 1) order[at].direction = -1;
        else order.splice(at,1);
        var indices = rows.map(function (_,i) { return i; });
        indices.sort(function (a,b) {
          for (var term of order) {
            var x = values[a][term.col], y = values[b][term.col];
            if (x == null || y == null) {
              if (x == null && y == null) continue;
              return x == null ? 1 : -1;
            }
            var cmp = typeof x === 'number' && typeof y === 'number' ? x-y : collator.compare(x,y);
            if (cmp) return term.direction * cmp;
          }
          return a-b;
        });
        heads.forEach(function (head) {
          head.removeAttribute('aria-sort');
          var old = head.querySelector('.sort-mark');
          if (old) old.remove();
        });
        order.forEach(function (term,i) {
          var head = heads[term.col], asc = term.direction === 1;
          if (!i) head.setAttribute('aria-sort',asc ? 'ascending' : 'descending');
          var mark = document.createElement('span');
          mark.className = 'sort-mark';
          mark.textContent = asc ? '↑' : '↓';
          // the direction is in aria-sort; only the order of several sorted columns is worth reading
          if (order.length < 2) mark.setAttribute('aria-hidden', 'true');
          if (order.length > 1) {
            var priority = document.createElement('sup');
            priority.textContent = String(i+1);
            mark.appendChild(priority);
          }
          head.querySelector('button').appendChild(mark);
        });
        indices.forEach(function (i) { body.appendChild(rows[i]); });
      });
    });
  });
  // the replay viewers
  var box = document.querySelector('.replay[data-js]');
  if (box) {
    if (box.dataset.controlsJs) {
      var preload = document.createElement('link');
      preload.rel = 'modulepreload';
      preload.href = box.dataset.controlsJs;
      document.head.appendChild(preload);
    }
    // the viewer or a part of it did not load (replay.js sends the event for its second file); on the page of the
    // demos the box is still hidden and the line under the file field says it
    var viewerFailed = function () {
      document.querySelectorAll('.replay').forEach(function (el) {
        var msg = el.querySelector('.rp-msg'), text = JSON.parse(el.dataset.labels || '{}').failed || '';
        if (msg) msg.textContent = text;
        var status = document.getElementById('demo-file-status');
        if (status) status.textContent = text;
      });
    };
    document.addEventListener('zs-replay-failed', viewerFailed);
    var sc = document.createElement('script');
    sc.src = box.getAttribute('data-js');
    sc.onerror = viewerFailed;
    document.head.appendChild(sc);
  }
});

document.addEventListener('submit', async function (event) {
  const form=event.target.closest('form[data-replay-review]');
  if (!form) return;
  event.preventDefault();
  const button=form.querySelector('button'), status=form.querySelector('[role="status"]');
  if (button.disabled) return;
  button.disabled=true;
  try {
    const response=await fetch(form.action,{method:'POST',body:new FormData(form),
      credentials:'same-origin',headers:{Accept:'application/json'}});
    const result=await response.json();
    status.textContent=result.message || form.dataset.error;
    if (response.ok || response.status===409) button.hidden=true;
    else button.disabled=false;
  } catch (_) { status.textContent=form.dataset.error; button.disabled=false; }
});

// the picture whose preview is open; a live card that changes meanwhile puts the one that came in its place here (liveSwap)
let previewFrom = null;
document.addEventListener('click', function (event) {
  const link = event.target.closest('a[data-map-preview]');
  if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey ||
      event.shiftKey || event.altKey || typeof HTMLDialogElement === 'undefined') return;
  const dialog = document.createElement('dialog');
  if (typeof dialog.showModal !== 'function') return;
  event.preventDefault();
  dialog.className = 'map-preview-dialog';
  const header = document.createElement('header');
  const title = document.createElement('h2');
  title.id = 'map-preview-heading';
  title.textContent = link.dataset.mapPreview;
  dialog.setAttribute('aria-labelledby', title.id);
  const close = document.createElement('button');
  close.type = 'button';
  close.autofocus = true;
  close.textContent = link.dataset.close;
  close.addEventListener('click', () => dialog.close());
  let viewer;
  if (link.hasAttribute('data-preview-image')) {
    viewer = document.createElement('img');
    viewer.alt = title.textContent;
  } else {
    viewer = document.createElement('iframe');
    viewer.title = title.textContent;
    viewer.allowFullscreen = true;
  }
  viewer.src = link.href;
  const tools = document.createElement('div');
  tools.className = 'map-preview-tools';
  header.append(title, tools, close);
  if (link.dataset.mapTools && window.fetch) {
    fetch(link.dataset.mapTools, {headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(r => r.ok ? r.json() : null)
      .then(j => {
        if (!j || typeof j.html !== 'string' || !dialog.open) return;
        const box = document.createElement('template');
        box.innerHTML = j.html;
        // the words of the rotation's dialogs are on the page once
        if (document.getElementById('rotation-texts')) box.content.querySelectorAll('#rotation-texts').forEach(e => e.remove());
        tools.append(box.content);
        setupRatings(tools);
      })
      .catch(() => { /* the preview works without its tools */ });
  }
  dialog.append(header, viewer);
  document.body.append(dialog);
  dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
  previewFrom = link;
  dialog.addEventListener('close', () => { dialog.remove(); if (previewFrom) previewFrom.focus({preventScroll:true}); previewFrom = null; }, {once:true});
  dialog.showModal();
});

// The parts of a live card (lib/server_live.php live_part): each whose key is another one is changed for the new one. A card
// with other parts than before (the server began to send its chat) comes whole. Returns the card that is on the page now
function liveUpdate(card, next) {
  const parts = root => Array.from(root.querySelectorAll('[data-live-part]'));
  const old = parts(card), fresh = parts(next);
  if (old.map(p => p.dataset.livePart).join() !== fresh.map(p => p.dataset.livePart).join()) {
    liveSwap(card, next);
    return next;
  }
  fresh.forEach((part, i) => {
    if (part.dataset.key === old[i].dataset.key) return;
    if (part.dataset.livePart !== 'chat') return liveSwap(old[i], part);
    liveChat(old[i], part);
    old[i].dataset.key = part.dataset.key;
  });
  return card;
}
// $old gives way to $next. A link or a button that had the focus, or that gets it back when the open preview closes, keeps it:
// the one that leads to the same place, else the one in its place; so do the words typed into the chat
function liveSwap(old, next) {
  const all = 'a[href], button, input, select, [tabindex]';
  const heir = e => {
    if (!e || e === old || !old.contains(e)) return null;
    const list = Array.from(next.querySelectorAll(all));
    return (e.href && list.find(n => n.href === e.href)) || list[Array.from(old.querySelectorAll(all)).indexOf(e)];
  };
  const to = heir(document.activeElement);
  previewFrom = heir(previewFrom) || previewFrom;
  const typed = old.querySelector('form[data-webchat] input[name=text]'), field = next.querySelector('form[data-webchat] input[name=text]');
  if (typed && field) field.value = typed.value;
  old.replaceWith(next);
  webchatSetup(next);
  setupRatings(next);
  if (to) to.focus({preventScroll:true});
}
// The lines of the chat: the new ones come in, the oldest ones go and the others stay as they are, so a screen reader hears the
// new ones alone. The box begins at its end (scrollTop 0, style.css): it follows the new lines while it stands there, and
// keeps the line somebody reads further up
function liveChat(part, next) {
  const box = part.closest('[role=log]'), list = part.querySelector('ol'), lines = Array.from(next.querySelectorAll('li'));
  const words = li => Array.from(li.querySelectorAll('.who, .what'), e => e.textContent).join('\n');
  const known = new Map(Array.from(list.children).map(li => [li.dataset.key, li])), keys = new Set(lines.map(li => li.dataset.key));
  const newest = all => all.reduce((n, li) => /^g\d+$/.test(li.dataset.key || '') ? Math.max(n, Number(li.dataset.key.slice(1))) : n, -1);
  // the game counts its lines from the start again: another chat, which comes in without being read
  if (newest(lines) < newest(Array.from(list.children)) || lines.some(li => known.has(li.dataset.key) && words(known.get(li.dataset.key)) !== words(li))) {
    box.setAttribute('aria-live', 'off');
    list.replaceChildren(...lines);
    box.scrollTop = 0;
    setTimeout(() => box.removeAttribute('aria-live'), 1000);
    return;
  }
  const top = box.getBoundingClientRect().top;
  const read = Math.abs(box.scrollTop) < 24 ? null : Array.from(list.children).find(li => keys.has(li.dataset.key) && li.getBoundingClientRect().bottom > top);
  const place = read ? read.getBoundingClientRect().top : 0;
  for (const [key, li] of known) if (!keys.has(key)) li.remove();
  lines.forEach((li, i) => {
    const line = known.get(li.dataset.key) || li, there = list.children[i] || null;
    if (line !== there) list.insertBefore(line, there);
  });
  box.scrollTop = read ? box.scrollTop + read.getBoundingClientRect().top - place : 0;
}
function liveClocks() {
  const two = n => String(n).padStart(2, '0');
  document.querySelectorAll('[data-live-left]').forEach(clock => {
    if (!clock.dataset.end) clock.dataset.end = Date.now() + Number(clock.dataset.liveLeft) * 1000;
    const left = Math.max(0, Math.round((Number(clock.dataset.end) - Date.now()) / 1000));
    clock.textContent = (left >= 3600 ? Math.floor(left / 3600) + ':' + two(Math.floor(left / 60) % 60) : Math.floor(left / 60)) + ':' + two(left % 60);
  });
}

// 7.8.0: the message of the website's chat as lib/webchat.php takes it: no control characters, single spaces, no
// command sign at the start (webchat_clean, webchat_post) ...
function webchatClean(text) {
  return text.replace(/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ').replace(/\s+/gu, ' ').trim().replace(/^[\/!^ ]+/, '');
}
// ... and its lines in the game, each at most `room` letters, the words whole where they fit (webchat_wrap)
function webchatWrap(text, room) {
  const lines = [];
  let line = '';
  for (const piece of text.split(' ')) {
    let word = Array.from(piece);
    while (word.length > room) {
      if (line) { lines.push(line); line = ''; }
      lines.push(word.slice(0, room).join(''));
      word = word.slice(room);
    }
    if (!word.length) continue;
    if (!line) line = word.join('');
    else if (Array.from(line).length + 1 + word.length <= room) line += ' ' + word.join('');
    else { lines.push(line); line = word.join(''); }
  }
  if (line) lines.push(line);
  return lines;
}
// The form of the chat (lib/webchat.php webchat_form): "also to the game" kept in the browser; while the player writes,
// the count of the lines of the game (or of the letters of a message only for the website) and, once the message takes
// more than one line, the lines as the game will say them. Returns the refusal of a message that does not fit, else ''.
function webchatUpdate(form) {
  const input = form.elements.text, toGame = form.querySelector('input[type=checkbox][name=to]'),
    count = form.querySelector('.webchat-count'), preview = form.querySelector('.webchat-preview'), button = form.querySelector('button[type=submit]');
  if (!input || !count || !preview || !button) return '';
  const game = !toGame || toGame.checked, d = form.dataset, text = webchatClean(input.value);
  const placeholder = game ? d.phGame : d.phWeb, label = game ? d.sendGame : d.sendWeb;
  if (placeholder && input.placeholder !== placeholder) input.placeholder = placeholder;
  if (label && button.title !== label) { button.title = label; button.setAttribute('aria-label', label); }
  let shown = [], over = false, words = '';
  if (game) {
    const prefix = '[WWW] ' + d.name + ': ', most = Number(d.lines) || 3;
    const lines = text ? webchatWrap(text, Math.max(10, (Number(d.width) || 160) - Array.from(prefix).length)) : [];
    over = lines.length > most;
    if (text) words = (d.countGame || '{n}/{max}').replace('{n}', lines.length).replace('{max}', most);
    if (lines.length > 1) shown = lines.map((l, i) => [prefix + l, i >= most]);
  } else {
    const n = Array.from(text).length, most = Number(d.webMax) || 400;
    over = n > most;
    if (text) words = (d.countWeb || '{n}/{max}').replace('{n}', n).replace('{max}', most);
  }
  count.textContent = words;
  count.classList.toggle('bad', over);
  preview.hidden = !shown.length;
  // the panel of the live map grows by the lines shown where it is short (a phone: style.css .chat-writing)
  const panel = form.closest('.live-chat-panel');
  if (panel) panel.classList.toggle('chat-writing', shown.length > 0);
  preview.replaceChildren(...shown.map(([t, extra]) => {
    const li = document.createElement('li');
    li.textContent = t;
    if (extra) li.className = 'over';
    return li;
  }));
  return over ? (game ? d.tooLong : d.tooLongWeb) || d.error : '';
}
function webchatKept(key) { try { return localStorage.getItem(key); } catch (e) { return null; } }
function webchatKeep(key, value) { try { if (value === null) localStorage.removeItem(key); else localStorage.setItem(key, value); } catch (e) { /* private mode */ } }
// a form drawn (the page, or the card of the server drawn again): the player's choice of "also to the game"
function webchatSetup(root) {
  root.querySelectorAll('form[data-webchat]').forEach(form => {
    const toGame = form.querySelector('input[type=checkbox][name=to]');
    if (toGame && webchatKept('zs-webchat-to') === 'web') toGame.checked = false;
    webchatUpdate(form);
  });
}
webchatSetup(document);
document.addEventListener('input', function (event) {
  const form = event.target.form;
  if (!form || !form.matches('form[data-webchat]') || event.target.name !== 'text') return;
  // a refusal under the field goes once the message fits again
  const status = form.querySelector('.webchat-status');
  if (!webchatUpdate(form) && status && status.classList.contains('bad')) { status.textContent = ''; status.classList.remove('bad'); }
});
document.addEventListener('change', function (event) {
  const form = event.target.form;
  if (!form || !form.matches('form[data-webchat]') || event.target.name !== 'to') return;
  webchatKeep('zs-webchat-to', event.target.checked ? null : 'web');
  webchatUpdate(form);
});
// 7.8.0 (audit WWW-08): the game names the job of a message it said (data-wid on the line of the live chat): the form
// says when the message is there, or that the game has not said it after 45 seconds. The card of the server is asked
// again meanwhile (zs-live-refresh), the live map asks on its own.
let webchatWatching = 0;
function webchatWatch(wid) {
  // the newest message is the one the status speaks of
  clearInterval(webchatWatching);
  if (!/^[0-9a-f]{8}$/.test(wid)) return;
  const started = Date.now();
  let tick = 0;
  const timer = webchatWatching = setInterval(() => {
    const form = document.querySelector('form[data-webchat]'), status = form && form.querySelector('.webchat-status');
    const said = document.querySelector('li[data-wid="' + wid + '"]');
    if (said || Date.now() - started > 45000) {
      clearInterval(timer);
      if (status) {
        status.textContent = said ? form.dataset.delivered : form.dataset.undelivered;
        status.classList.toggle('bad', !said);
      }
      return;
    }
    if (++tick % 3 === 0) document.dispatchEvent(new Event('zs-live-refresh'));
  }, 1000);
}

// the website's chat (lib/webchat.php): a line goes without leaving the page, the answer under the field
document.addEventListener('submit', function (event) {
  const form = event.target;
  if (!form.matches || !form.matches('form[data-webchat]') || !window.fetch || !window.FormData) return;
  event.preventDefault();
  if (form.getAttribute('aria-busy') === 'true') return;
  const input = form.elements.text, status = form.querySelector('.webchat-status'), button = form.querySelector('button[type=submit]');
  // 7.8.0: a message that does not fit (the lines of the game, or a message only for the website) stays in the field
  const refusal = webchatUpdate(form);
  if (refusal) {
    status.textContent = refusal;
    status.classList.add('bad');
    input.focus();
    return;
  }
  form.setAttribute('aria-busy', 'true');
  button.disabled = true;
  fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {Accept: 'application/json'}})
    .then(r => r.json().catch(() => null).then(j => ({ok: r.ok && !!j && j.ok === true, j})))
    .then(({ok, j}) => {
      status.textContent = (j && j.message) || form.dataset.error;
      status.classList.toggle('bad', !ok);
      if (!ok) return;
      input.value = '';
      webchatUpdate(form);
      if (typeof j.wid === 'string') webchatWatch(j.wid);
      else { clearInterval(webchatWatching); document.dispatchEvent(new Event('zs-live-refresh')); }
    })
    .catch(() => { status.textContent = form.dataset.error; status.classList.add('bad'); })
    .finally(() => { form.removeAttribute('aria-busy'); button.disabled = false; input.focus(); });
});

// The moderation takes a line of the live chat off the website (lib/server_live.php live_chat_form): the button at the line, in the
// card and beside the live map, asks and stays on the page. Without the script the form goes as it is
document.addEventListener('submit', function (event) {
  const form = event.target, button = event.submitter;
  if (!form.matches || !form.matches('.chat-hide-form') || !button || !window.fetch || !window.FormData) return;
  event.preventDefault();
  askDialog({text: form.dataset.question, ok: form.dataset.remove, danger: true}).then(yes => {
    if (!yes || button.disabled) return;
    const body = new FormData(form), li = button.closest('li');
    body.append(button.name, button.value);
    button.disabled = true;
    fetch(form.action, {method: 'POST', body, credentials: 'same-origin', headers: {Accept: 'application/json'}})
      .then(r => r.json().catch(() => null))
      .then(j => {
        if (!j || j.ok !== true) throw new Error((j && j.message) || form.dataset.error);
        const near = li.nextElementSibling || li.previousElementSibling, next = near && near.querySelector('button');
        li.remove();
        if (next) next.focus();
        toast(j.message, false, next || form.closest('section'));
        document.dispatchEvent(new Event('zs-live-refresh'));
      })
      .catch(error => { button.disabled = false; toast(error.message, true, button); });
  });
});

// "Enlarge" over the record's replay on a map's page: the viewer itself goes full screen (replay.js)
document.addEventListener('click', function (event) {
  const button = event.target.closest('[data-enlarge-replay]');
  if (!button) return;
  const box = button.closest('.map-media')?.querySelector('.replay');
  if (box?.zsViewer?.toggleFull) box.zsViewer.toggleFull();
  else if (box?.requestFullscreen) box.requestFullscreen().catch(() => {});
});

// Focus can be inside the embedded map after panning or zooming.
if (document.body.classList.contains('preview-document') && window.parent !== window) {
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !document.fullscreenElement) {
      const dialog = window.frameElement && window.frameElement.closest('dialog[open]');
      if (dialog) { event.preventDefault(); dialog.close(); }
    }
  });
}

function setupRatings(root) {
  root.querySelectorAll('.score-star[data-cut]').forEach(star => {
    star.style.setProperty('--score-cut', star.dataset.cut + '%');
  });
  root.querySelectorAll('.rating-halves').forEach(group => {
    const active = group.querySelector('[aria-pressed="true"]') || group.firstElementChild;
    for (const button of group.children) button.tabIndex = button === active ? 0 : -1;
  });
}
setupRatings(document);

// the half stars a button of the stars stands for (the own score's button takes the rating back: its value is "remove")
function ratingStep(button) { return Number(button.dataset.step || button.value); }
function paintRating(group, steps) {
  const stars = group.parentElement.querySelector('.score-stars').children;
  for (let i=0; i<stars.length; i++) {
    const cut = steps === null ? stars[i].dataset.cut : 100 - 50 * Math.max(0,Math.min(2,steps - 2*i));
    stars[i].style.setProperty('--score-cut', cut + '%');
  }
}
function setRatingTip(widget, open) {
  widget.classList.toggle('tip-open', open);
  widget.classList.toggle('tip-dismissed', !open);
  widget.querySelector('button.rating-count')?.setAttribute('aria-expanded', String(open));
}

document.addEventListener('pointerover', event => {
  const widget=event.target.closest('.community-rating');
  if (widget && !widget.contains(event.relatedTarget)) widget.classList.remove('tip-dismissed');
  const button=event.target.closest('.rating-halves button');
  if (button && event.pointerType==='mouse') paintRating(button.parentElement,ratingStep(button));
});
document.addEventListener('pointerout', event => {
  const group=event.target.closest('.rating-halves');
  if (group && !group.contains(event.relatedTarget)) paintRating(group,null);
});
document.addEventListener('focusout', event => {
  const group=event.target.closest('.rating-halves');
  if (group && !group.contains(event.relatedTarget)) paintRating(group,null);
});
document.addEventListener('click', event => {
  // 7.5.0: the bubbles of the statuses of runs (.tip-host) open on a tap as the scores do
  const tableScore=event.target.closest('.table-score,.tip-host');
  const opened=document.querySelector('.table-score.tip-open,.tip-host.tip-open');
  if (opened) opened.classList.remove('tip-open');
  if (tableScore && opened!==tableScore && event.detail>0 && window.matchMedia('(hover:none)').matches) {
    event.preventDefault();
    tableScore.classList.add('tip-open');
  }
  document.querySelectorAll('.community-rating.tip-open').forEach(widget => {
    if (!widget.contains(event.target)) setRatingTip(widget,false);
  });
  const count=event.target.closest('button.rating-count');
  if (count) setRatingTip(count.closest('.community-rating'),count.getAttribute('aria-expanded')!=='true');
});
document.addEventListener('keydown', event => {
  if (event.key==='Escape') document.querySelector('.table-score.tip-open,.tip-host.tip-open')?.classList.remove('tip-open');
  const widget=event.target.closest('.community-rating');
  if (!widget) return;
  if (event.key==='Escape') { setRatingTip(widget,false); return; }
  const button=event.target.closest('.rating-halves button');
  if (!button || !['ArrowLeft','ArrowRight','ArrowDown','ArrowUp','Home','End'].includes(event.key)) return;
  event.preventDefault();
  const index=ratingStep(button)-1;
  const next=event.key==='Home' ? 0 : event.key==='End' ? 9 : Math.max(0,Math.min(9,index+(['ArrowLeft','ArrowDown'].includes(event.key)?-1:1)));
  const target=button.parentElement.children[next];
  button.tabIndex=-1; target.tabIndex=0;
  target.focus();
  paintRating(button.parentElement,ratingStep(target));
});
document.addEventListener('submit', async event => {
  const form=event.target;
  if (!form.matches('.score-form') || !event.submitter) return;
  event.preventDefault();
  if (form.getAttribute('aria-busy')==='true') return;
  const wrap=form.closest('.rating-wrap');
  const status=wrap.querySelector('.rating-status');
  // a list's small stars answer in a note next to them (in their sheet on a touch screen: below the stars)
  const quiet=wrap.classList.contains('compact') && !wrap.closest('.rate-sheet');
  const button=event.submitter;
  const keyboardFocus=button.matches(':focus-visible');
  const data=new FormData(form);
  data.set(button.name,button.value);
  form.setAttribute('aria-busy','true');
  try {
    const response=await fetch(form.action,{method:'POST',body:data,headers:{Accept:'application/json'},credentials:'same-origin'});
    const result=await response.json();
    if ((response.ok || response.status===401) && result.html) {
      const fresh=new DOMParser().parseFromString(result.html,'text/html').querySelector('.rating-wrap');
      const widget=fresh.querySelector('.community-rating');
      wrap.querySelector('.community-rating').replaceWith(widget);
      wrap.dataset.mean=fresh.dataset.mean;
      setupRatings(widget);
      if (keyboardFocus) widget.querySelector('[tabindex="0"],.rating-signin')?.focus({preventScroll:true});
      if (window.matchMedia('(pointer:coarse)').matches) setRatingTip(widget,true);
    }
    // next to the stars; the first rating of an account also says once who sees its lists (lib/community.php)
    const stars=wrap.querySelector('.community-rating') || wrap;
    if (!quiet) status.textContent=result.message || form.dataset.error;
    const said=[quiet ? (result.message || form.dataset.error) : '', result.notice || ''].filter(Boolean).join('\n');
    if (said) toast(said, quiet && !response.ok, stars);
  } catch { if (quiet) toast(form.dataset.error, true, wrap); else status.textContent=form.dataset.error; }
  finally { form.removeAttribute('aria-busy'); }
});

const installedNames=document.querySelector('#rotation-names');
// The answer of the game host to the request just sent, soon at first, then every 15 seconds: a change of the list waits
// up to 10 minutes for the game. A page somebody has begun to fill in is not reloaded, only its note changes.
const jobLink=document.querySelector('[data-rotation-job]');
if (jobLink && window.fetch) {
  let edited=false, attempts=0;
  document.addEventListener('input',()=>{ edited=true; },{once:true});
  async function askJob() {
    try {
      const reply=await fetch(jobLink.href,{headers:{Accept:'application/json'},cache:'no-store'});
      const result=reply.ok ? await reply.json() : {};
      if (['ok','error','gone'].includes(result.status)) {
        if (!edited) location.reload();
        else jobLink.parentElement.replaceChildren(result.text);
        return;
      }
    } catch { /* The link works without this too. */ }
    if (++attempts<50) setTimeout(askJob,attempts<10 ? 3000 : 15000);
  }
  setTimeout(askJob,2000);
}
if (installedNames) {
  const names=installedNames.content.textContent.trim().split('\n');
  const input=document.querySelector('input[list="installed-maps"]');
  input.addEventListener('input',()=>{
    const query=input.value.trim().toLowerCase();
    const choices=[];
    if (query) for (const name of names) {
      if (name.toLowerCase().includes(query)) choices.push(new Option(name,name));
      if (choices.length===24) break;
    }
    input.list.replaceChildren(...choices);
  });
}

// A list's small stars on a touch screen: a tap opens them large in a sheet at the bottom of the screen. The same
// form moves into the sheet and back when it closes, so a vote there answers as on the map's page.
document.addEventListener('click', event => {
  const widget=event.target.closest('.rating-wrap.compact .community-rating');
  if (!widget || widget.closest('.rate-sheet') || !widget.querySelector('.rating-halves')
      || typeof HTMLDialogElement==='undefined' || !window.matchMedia('(pointer:coarse)').matches) return;
  event.preventDefault();
  event.stopPropagation();
  const wrap=widget.closest('.rating-wrap'), spot=document.createComment('rating');
  const dialog=document.createElement('dialog'), head=document.createElement('header');
  const title=document.createElement('h2'), close=document.createElement('button');
  dialog.className='rate-sheet';
  title.textContent=wrap.dataset.title || widget.querySelector('.rating-halves').getAttribute('aria-label') || '';
  close.type='button';
  close.className='rate-sheet-close';
  close.setAttribute('aria-label', document.body.dataset.askCancel || 'Close');
  close.innerHTML='<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
  head.append(title, close);
  wrap.replaceWith(spot);
  dialog.append(head, wrap);
  document.body.append(dialog);
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', e => { if (e.target===dialog) dialog.close(); });
  dialog.addEventListener('close', () => { wrap.querySelector('.rating-status').textContent=''; spot.replaceWith(wrap); dialog.remove(); }, {once:true});
  dialog.showModal();
  setupRatings(wrap);
}, true);

// 7.5.0: the lists of maps (lib/lists.php). The "+" beside a map opens a dialog with the member's lists: its inside
// comes from the server (p=lists&op=pick), the same forms as the page without JavaScript. A box puts the map on a
// list or takes it off, the pin keeps a list on top, a new list takes the map at once; each form is sent with fetch
// and the dialog is drawn again from the answer, with a note next to what was clicked. On a touch screen the dialog
// is a sheet at the bottom. The forms of a list's page (its pin, taking a map off) go the same way, and "Copy the
// link" copies the list's address.
function copyText(text) {
  if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
  return new Promise(function (resolve, reject) {
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.className = 'sr-only';
    document.body.append(area);
    area.select();
    var done = false;
    try { done = document.execCommand('copy'); } catch (e) { done = false; }
    area.remove();
    if (done) resolve(); else reject(new Error('copy'));
  });
}
function setupLists() {
  if (!window.fetch || !window.FormData) return;
  function answer(r, needs) {
    return r.json().catch(function () { return null; }).then(function (j) {
      if (!r.ok || !j || j.error || (needs && !j[needs])) {
        var problem = new Error((j && j.error) || ('HTTP ' + r.status));
        problem.signin = j && j.signin;
        throw problem;
      }
      return j;
    });
  }
  function filter(box) {
    var input = box.querySelector('[data-ml-filter]');
    if (!input) return;
    var words = input.value.trim().toLowerCase();
    box.querySelectorAll('.ml-row[data-ml-title]').forEach(function (row) {
      row.hidden = words !== '' && row.dataset.mlTitle.indexOf(words) < 0;
    });
  }
  // The frame of a dialog of the lists (of one map, or of the maps chosen): the header with the title and the close
  // button, a busy body, the search of the lists; closed by its button, a click beside it or Escape, then removed and
  // back() gives the focus back
  function frame(extra, text, closeLabel, back) {
    var coarse = window.matchMedia('(pointer:coarse)').matches;
    var dialog = document.createElement('dialog'), head = document.createElement('header'), title = document.createElement('h2');
    var close = document.createElement('button'), body = document.createElement('div');
    dialog.className = 'ml-dialog' + extra + (coarse ? ' sheet' : '');
    dialog.setAttribute('aria-labelledby', 'ml-dialog-title');
    title.id = 'ml-dialog-title';
    title.tabIndex = -1;
    title.textContent = text;
    close.type = 'button';
    close.className = 'ml-dialog-close';
    close.setAttribute('aria-label', closeLabel || 'Close');
    close.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
    body.className = 'ml-dialog-body';
    body.setAttribute('aria-busy', 'true');
    head.append(title, close);
    dialog.append(head, body);
    close.addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
    dialog.addEventListener('input', function (e) { if (e.target.matches && e.target.matches('[data-ml-filter]')) filter(body); });
    dialog.addEventListener('close', function () { dialog.remove(); back(); }, {once: true});
    document.body.append(dialog);
    dialog.showModal();
    (coarse ? title : close).focus();
    return {dialog: dialog, title: title, body: body, coarse: coarse};
  }
  function open(link) {
    var fr = frame('', link.getAttribute('title') || '', document.body.dataset.askCancel, function () { if (link.isConnected) link.focus(); });
    var dialog = fr.dialog, title = fr.title, body = fr.body, coarse = fr.coarse;
    fetch(new URL(link.dataset.lists, location.href).href, {headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(function (r) { return answer(r, 'html'); })
      .then(function (j) {
        if (j.title) title.textContent = j.title;
        body.innerHTML = j.html;
        body.removeAttribute('aria-busy');
        if (coarse) return;
        // on a computer the search (or the first list, or the new list's title) has the focus
        var first = body.querySelector('[data-ml-filter]') || body.querySelector('.ml-toggle:enabled') || body.querySelector('.ml-new input[name=title]');
        if (first) first.focus();
      })
      .catch(function (problem) {
        if (problem.signin) { location.href = problem.signin; return; }
        body.removeAttribute('aria-busy');
        var p = document.createElement('p');
        p.className = 'note bad';
        p.textContent = problem.message;
        body.replaceChildren(p);
      });
  }
  document.addEventListener('click', function (e) {
    if (!(e.target instanceof Element)) return;
    var link = e.target.closest('a.list-btn[data-lists], a.follow-btn[data-lists]');
    if (link && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey && typeof HTMLDialogElement !== 'undefined') {
      e.preventDefault();
      open(link);
      return;
    }
    var copy = e.target.closest('[data-copy-link], [data-copy-text]');
    if (copy) {
      // a link is copied with its whole address, a text as it stands
      var text = copy.dataset.copyText || new URL(copy.dataset.copyLink, location.href).href;
      copyText(text).then(function () { toast(copy.dataset.copied, false, copy); }, function () { toast(text.slice(0, 300), false, copy); });
    }
  });
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('form[data-ml]')) return;
    e.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    var button = e.submitter || (form._fwLast && form._fwLast.closest('label')) || form.querySelector('button');
    var pick = form.closest('.ml-pick');
    var toggle = form.querySelector('.ml-toggle');
    // the boxes of a follow saved at once (data-fw-auto) as this save sends them: once it is saved they are what
    // the server has (form._fwSaved), and a refusal puts every box back to that
    var auto = form.hasAttribute('data-fw-auto') ? fwBoxes(form) : null;
    var flip = function () { if (toggle) toggle.setAttribute('aria-checked', toggle.getAttribute('aria-checked') === 'true' ? 'false' : 'true'); };
    // the box answers at once; an error puts it back
    flip();
    form.setAttribute('aria-busy', 'true');
    fetch(new URL(form.getAttribute('action') || '', location.href).href, {method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(function (r) { return answer(r, 'message'); })
      .then(function (j) {
        if (auto) form._fwSaved = auto;
        if (typeof j.following === 'boolean') {
          var who = form.querySelector('input[name=profile]');
          followButtons(j.following, who ? who.value : '');
        }
        if (pick && j.html) {
          // the dialog (or the page of the choice) drawn again: the search words stay, the focus goes back to the same row
          var search = pick.querySelector('[data-ml-filter]'), words = search ? search.value : '';
          var row = form.closest('.ml-row'), id = row ? row.dataset.mlList : (j.id ? String(j.id) : '');
          var which = form.classList.contains('ml-pin-form') ? '.ml-pin' : '.ml-toggle';
          var made = document.createElement('template');
          made.innerHTML = j.html;
          var fresh = made.content.firstElementChild;
          pick.replaceWith(fresh);
          var again = fresh.querySelector('[data-ml-filter]');
          if (again && words) { again.value = words; filter(fresh); }
          var focus = id ? fresh.querySelector('.ml-row[data-ml-list="' + id + '"] ' + which) : null;
          // the dialog of a follow has no rows: the focus goes to its first button
          if (!focus && fresh.classList.contains('fw-pick')) focus = fresh.querySelector('.fw-actions button');
          if (focus) focus.focus();
          toast(j.message, false, focus || fresh);
          return;
        }
        if (typeof j.on === 'boolean' && form.querySelector('[name=op]').value.indexOf('pin') >= 0) {
          // the pin of a list's page
          var pin = form.querySelector('button'), words2 = j.on ? form.dataset.on : form.dataset.off;
          form.querySelector('[name=op]').value = j.on ? 'listunpin' : 'listpin';
          pin.classList.toggle('on', j.on);
          pin.setAttribute('aria-pressed', j.on ? 'true' : 'false');
          var label = pin.querySelector('span');
          if (label && words2) label.textContent = words2;
          // the hearts of the list's page
          if (typeof j.hearts_text === 'string') document.querySelectorAll('[data-ml-hearts]').forEach(function (n) { n.textContent = j.hearts_text; });
        } else if (form.hasAttribute('data-ml-remove')) {
          // a map taken off a list's page: its row stays faded until the page is opened again
          var tr = form.closest('tr');
          if (tr) tr.classList.add('ml-gone');
          form.remove();
          button = tr || button;
        }
        toast(j.message, false, button);
      })
      .catch(function (problem) {
        flip();
        // the boxes of a follow saved at once go back to what the server has, and nothing goes once more
        if (auto && form._fwSaved) { fwBoxes(form, form._fwSaved); form._fwAgain = false; }
        if (problem.signin) { location.href = problem.signin; return; }
        toast(problem.message, true, button);
      })
      .then(function () {
        form.removeAttribute('aria-busy');
        form._fwLast = null;
        // a box changed while the form was on its way: the form goes once more, with all its boxes as they are now
        if (form._fwAgain) { form._fwAgain = false; form.requestSubmit(); }
      });
  });
  // following players (lib/follows.php). The button "Follow" of a profile follows the answers of its dialog;
  // the boxes of the account's tab "Followed" are saved as soon as they change (their button stays for no JavaScript)
  // only the buttons of that player (a list of players has one on every card)
  function followButtons(on, pid) {
    document.querySelectorAll('a.follow-btn[data-follow]').forEach(function (b) {
      if (pid && b.dataset.pid && b.dataset.pid !== String(pid)) return;
      b.classList.toggle('on', on);
      var label = b.querySelector('span'), icon = b.querySelector('.fa-solid');
      if (label) label.textContent = on ? b.dataset.on : b.dataset.off;
      if (icon) { icon.classList.toggle('fa-user-check', on); icon.classList.toggle('fa-user-plus', !on); }
    });
  }
  // the ticks of a form's boxes, or (with set) the boxes ticked as set says
  function fwBoxes(form, set) {
    var list = form.querySelectorAll('input[type=checkbox]');
    if (!set) return Array.prototype.map.call(list, function (b) { return b.checked; });
    Array.prototype.forEach.call(list, function (b, i) { if (i < set.length) b.checked = set[i]; });
  }
  document.querySelectorAll('form[data-fw-auto]').forEach(function (f) { if (f.requestSubmit) { f.classList.add('fw-live'); f._fwSaved = fwBoxes(f); } });
  document.addEventListener('change', function (e) {
    var box = e.target;
    if (!(box instanceof HTMLInputElement) || box.type !== 'checkbox') return;
    var form = box.closest('form[data-fw-auto]');
    if (!form || !form.requestSubmit) return;
    if (form.getAttribute('aria-busy') === 'true') { form._fwAgain = true; return; }
    form._fwLast = box;
    form.requestSubmit();
  });

  // 7.5.0: many maps at once on "All maps" (pages/allmaps.php). "Select maps" shows a box on every card (a click on
  // the picture ticks it too, Shift ticks the cards between), the bar counts them and opens the choice of the list
  // (p=lists&op=many, sent as op=listmany). The ticked names stay in sessionStorage, per server, across the pages
  // and the searches, until they go into a list or the selection ends.
  var many = document.querySelector('[data-ml-bulk]');
  if (many) setupMany(many);
  function setupMany(bar) {
    var toggle = document.querySelector('[data-ml-select]');
    var grid = document.querySelector('.allmaps-grid');
    if (!toggle || !grid) return;
    var key = 'zs-ml-many-' + bar.dataset.mlServer;
    var max = parseInt(bar.dataset.mlMax, 10) || 500;
    var boxes = Array.prototype.slice.call(grid.querySelectorAll('[data-ml-check]'));
    var every = [];
    try { every = JSON.parse(bar.dataset.mlAll || '[]'); } catch (e) { every = []; }
    var chosen = new Map();
    var last = -1;
    function load() {
      var stored = null;
      try { stored = JSON.parse(sessionStorage.getItem(key) || '[]'); } catch (e) { stored = null; }
      chosen.clear();
      if (Array.isArray(stored)) stored.forEach(function (n) { if (typeof n === 'string' && n && chosen.size < max) chosen.set(n.toLowerCase(), n); });
    }
    function save() {
      try {
        if (chosen.size) sessionStorage.setItem(key, JSON.stringify(Array.from(chosen.values())));
        else sessionStorage.removeItem(key);
      } catch (e) { /* no storage (a private window): the ticks last as long as the page */ }
    }
    function number(n) { return n.toLocaleString(document.documentElement.lang || undefined); }
    function draw() {
      boxes.forEach(function (b) {
        b.checked = chosen.has(b.value.toLowerCase());
        var card = b.closest('.allmap');
        if (card) card.classList.toggle('picked', b.checked);
      });
      bar.querySelector('[data-ml-count]').textContent = bar.dataset.countText.replace('%s', number(chosen.size));
      bar.querySelector('[data-ml-add]').disabled = chosen.size === 0;
      bar.querySelector('[data-ml-clear]').disabled = chosen.size === 0;
      bar.querySelector('[data-ml-page]').disabled = boxes.every(function (b) { return b.checked; });
      var all = bar.querySelector('[data-ml-every]');
      if (all) all.disabled = every.every(function (n) { return chosen.has(n.toLowerCase()); });
    }
    function mode(on) {
      grid.classList.toggle('selecting', on);
      bar.hidden = !on;
      boxes.forEach(function (b) { b.closest('label').hidden = !on; });
      toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
      toggle.querySelector('span').textContent = on ? toggle.dataset.on : toggle.dataset.off;
      if (on) draw();
    }
    function end() {
      chosen.clear();
      last = -1;
      save();
      draw();
      mode(false);
      toggle.focus();
    }
    // the names into the selection while it has room: false when some did not fit
    function add(names) {
      var fits = true;
      names.forEach(function (n) {
        if (chosen.has(n.toLowerCase())) return;
        if (chosen.size >= max) { fits = false; return; }
        chosen.set(n.toLowerCase(), n);
      });
      return fits;
    }
    function tick(box, on, range) {
      var i = boxes.indexOf(box);
      var span = range && last >= 0 && i >= 0 ? boxes.slice(Math.min(last, i), Math.max(last, i) + 1) : [box];
      var fits = true;
      if (on) fits = add(span.map(function (b) { return b.value; }));
      else span.forEach(function (b) { chosen.delete(b.value.toLowerCase()); });
      if (i >= 0) last = i;
      save();
      draw();
      if (!fits) toast(bar.dataset.maxText, true, box);
    }
    toggle.hidden = false;
    load();
    if (chosen.size) mode(true);
    toggle.addEventListener('click', function () {
      if (toggle.getAttribute('aria-pressed') === 'true') end(); else mode(true);
    });
    grid.addEventListener('click', function (e) {
      if (!grid.classList.contains('selecting') || !(e.target instanceof Element)) return;
      var box = e.target.closest('[data-ml-check]');
      if (box) {
        // the browser changed the box already: the same for the cards between with Shift
        tick(box, box.checked, e.shiftKey);
        return;
      }
      if (e.target.closest('.allmap-check')) return;
      // a click on the picture ticks the card instead of opening the preview
      var media = e.target.closest('.allmap-media');
      var own = media && media.querySelector('[data-ml-check]');
      if (!own) return;
      e.preventDefault();
      tick(own, !own.checked, e.shiftKey);
    });
    bar.querySelector('[data-ml-page]').addEventListener('click', function (e) {
      var fits = add(boxes.map(function (b) { return b.value; }));
      save();
      draw();
      if (!fits) toast(bar.dataset.maxText, true, e.currentTarget);
    });
    var all = bar.querySelector('[data-ml-every]');
    if (all) all.addEventListener('click', function (e) {
      var fits = add(every);
      save();
      draw();
      if (!fits) toast(bar.dataset.maxText, true, e.currentTarget);
    });
    bar.querySelector('[data-ml-clear]').addEventListener('click', function () {
      chosen.clear();
      last = -1;
      save();
      draw();
    });
    bar.querySelector('[data-ml-end]').addEventListener('click', end);
    bar.querySelector('[data-ml-add]').addEventListener('click', function () { openMany(); });
    // back to this page from the history: the ticks of the other pages count
    window.addEventListener('pageshow', function (e) {
      if (!e.persisted) return;
      load();
      mode(chosen.size > 0 || toggle.getAttribute('aria-pressed') === 'true');
      draw();
    });
    function note(where, text, bad) {
      var p = document.createElement('p');
      p.className = 'note ' + (bad ? 'bad' : 'ok');
      p.setAttribute('role', bad ? 'alert' : 'status');
      p.textContent = text;
      return p;
    }
    function openMany() {
      if (!chosen.size || typeof HTMLDialogElement === 'undefined') return;
      var names = Array.from(chosen.values());
      var fr = frame(' ml-many-dialog', bar.dataset.titleText.replace('%s', number(names.length)), bar.dataset.closeText, function () {
        var back = bar.hidden ? toggle : bar.querySelector('[data-ml-add]');
        if (back && back.isConnected && !back.disabled) back.focus(); else toggle.focus();
      });
      var dialog = fr.dialog, title = fr.title, body = fr.body, coarse = fr.coarse;
      fetch(new URL(bar.dataset.mlBulk, location.href).href, {headers: {Accept: 'application/json'}, credentials: 'same-origin'})
        .then(function (r) { return answer(r, 'html'); })
        .then(function (j) {
          body.innerHTML = j.html;
          body.removeAttribute('aria-busy');
          var form = body.querySelector('form[data-ml-many]');
          if (!form) return;
          var go = form.querySelector('[data-ml-many-go]');
          if (go) go.querySelector('span').textContent = bar.dataset.goText.replace('%s', number(names.length));
          var named = form.querySelector('input[name=title]');
          var fresh = form.querySelector('input[name=list][value=new]');
          // the title is needed only for a new list; typing it chooses the new list
          function sync() { if (named) named.required = !!(fresh && fresh.checked); }
          form.addEventListener('change', function (e) {
            if (e.target.name !== 'list') return;
            sync();
            if (fresh && fresh.checked && named) named.focus();
          });
          if (named && fresh) named.addEventListener('focus', function () { if (!fresh.checked) { fresh.checked = true; sync(); } });
          sync();
          form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (form.getAttribute('aria-busy') === 'true') return;
            var data = new FormData(form);
            data.append('maps', JSON.stringify(names));
            form.setAttribute('aria-busy', 'true');
            if (go) go.disabled = true;
            var old = form.querySelector('.ml-many-error');
            if (old) old.remove();
            fetch(new URL(form.getAttribute('action') || '', location.href).href, {method: 'POST', body: data, headers: {Accept: 'application/json'}, credentials: 'same-origin'})
              .then(function (r) { return answer(r, 'message'); })
              .then(function (j) {
                // done: these ticks go, the dialog says what happened and leads to the list
                names.forEach(function (n) { chosen.delete(n.toLowerCase()); });
                last = -1;
                save();
                draw();
                if (!chosen.size) mode(false);
                var foot = document.createElement('p'), open = document.createElement('a'), shut = document.createElement('button');
                foot.className = 'ml-many-foot';
                open.className = 'btn primary';
                open.href = j.url;
                open.innerHTML = '<i class="fa-solid fa-rectangle-list" aria-hidden="true"></i>';
                open.append(document.createTextNode(bar.dataset.openText));
                shut.type = 'button';
                shut.className = 'btn';
                shut.textContent = bar.dataset.closeText;
                shut.addEventListener('click', function () { dialog.close(); });
                foot.append(open, shut);
                body.replaceChildren(note(body, j.message, false), foot);
                open.focus();
              })
              .catch(function (problem) {
                if (problem.signin) { location.href = problem.signin; return; }
                var p = note(form, problem.message, true);
                p.classList.add('ml-many-error');
                form.prepend(p);
                if (go) go.disabled = false;
              })
              .then(function () { form.removeAttribute('aria-busy'); });
          });
          if (!coarse) {
            var first = body.querySelector('[data-ml-filter]') || body.querySelector('input[name=list]:checked') || body.querySelector('input[name=list]:enabled');
            if (first) first.focus();
          }
        })
        .catch(function (problem) {
          if (problem.signin) { location.href = problem.signin; return; }
          body.removeAttribute('aria-busy');
          body.replaceChildren(note(body, problem.message, true));
        });
    }
  }
}
setupLists();

// 7.5.0: the edit of a list and the moderation's hiding (pages/lists.php, details[data-ml-edit]) open in a dialog:
// Escape, Cancel, the cross or a click beside it close it, after a question when something was changed (and the
// browser asks before leaving the page with changes). Without JavaScript the form unfolds under the buttons.
function setupListEdit() {
  if (typeof HTMLDialogElement === 'undefined') return;
  document.querySelectorAll('details[data-ml-edit]').forEach(function (box) {
    var summary = box.querySelector('summary'), form = box.querySelector('form');
    if (!summary || !form) return;
    var dialog = document.createElement('dialog'), head = document.createElement('header'), title = document.createElement('h2');
    var close = document.createElement('button'), body = document.createElement('div');
    dialog.className = 'ml-dialog ml-edit-dialog';
    dialog.setAttribute('aria-labelledby', 'ml-edit-title-' + Math.random().toString(36).slice(2, 8));
    title.id = dialog.getAttribute('aria-labelledby');
    title.textContent = box.dataset.dialogTitle || summary.textContent.trim();
    close.type = 'button';
    close.className = 'ml-dialog-close';
    close.setAttribute('aria-label', document.body.dataset.askCancel || 'Close');
    close.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
    body.className = 'ml-dialog-body';
    head.append(title, close);
    body.append(form);
    dialog.append(head, body);
    document.body.append(dialog);
    var start = '', sending = false, asking = false;
    function state() { return new URLSearchParams(new FormData(form)).toString(); }
    function changed() { return state() !== start; }
    function open() {
      dialog.showModal();
      start = state();
      var first = form.querySelector('input:not([type=hidden]), textarea');
      if (first) { first.focus(); if (first.select && first.type !== 'radio') first.select(); }
    }
    function leave() {
      if (asking) return;
      if (!changed()) { dialog.close(); return; }
      asking = true;
      askDialog({title: box.dataset.discardTitle, text: box.dataset.discardQ, ok: box.dataset.discardOk, cancel: box.dataset.keep, danger: true})
        .then(function (yes) {
          asking = false;
          if (!yes) return;
          form.reset();
          dialog.close();
        });
    }
    summary.addEventListener('click', function (e) { e.preventDefault(); open(); });
    // Escape: the question first (the dialog would close at once by itself)
    dialog.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); leave(); } });
    dialog.addEventListener('cancel', function (e) { e.preventDefault(); leave(); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) leave(); });
    dialog.addEventListener('close', function () { summary.focus(); });
    close.addEventListener('click', leave);
    form.querySelectorAll('[data-ml-edit-cancel]').forEach(function (c) {
      c.addEventListener('click', function (e) { e.preventDefault(); leave(); });
    });
    // the form of pasted names stays open until the server took them (setupListNames)
    form.addEventListener('submit', function () { sending = !form.hasAttribute('data-ml-names'); });
    window.addEventListener('beforeunload', function (e) {
      if (dialog.open && !sending && changed()) { e.preventDefault(); e.returnValue = ''; }
    });
  });
}
setupListEdit();

// The names of maps pasted for a list (lib/list_names.php): a file fills the field; a moment after a change the page says what
// the server knows of them, and the button beside an unknown name puts the closest map in its place. The form is sent without
// leaving its dialog, so nothing is lost when the server refuses it
function setupListNames() {
  if (!window.fetch || !window.FormData || !window.TextDecoder) return;
  document.querySelectorAll('form[data-ml-names]').forEach(form => {
    const area = form.elements.names, file = form.elements.file, told = form.querySelector('[data-ml-told]'), max = +form.dataset.mlNames;
    let timer = 0, turn = 0;
    function say(text) {
      const p = document.createElement('p');
      p.className = 'note bad';
      p.textContent = text;
      told.replaceChildren(p);
    }
    function send(op) {
      const body = new FormData(form);
      if (op) { body.set('op', op); body.delete('file'); }
      return fetch(form.action, {method: 'POST', body, headers: {Accept: 'application/json'}, credentials: 'same-origin'}).then(r => r.json().catch(() => null)).then(j => {
        if (!j || j.error) throw new Error((j && j.error) || form.dataset.error);
        return j;
      });
    }
    function check(wait) {
      const mine = ++turn;
      clearTimeout(timer);
      if (!area.value.trim()) { told.replaceChildren(); return; }
      if (new Blob([area.value]).size > max) { say(form.dataset.big); return; }
      timer = setTimeout(() => send('listcheck').then(j => { if (mine === turn) told.innerHTML = j.html; }, e => { if (mine === turn) say(e.message); }), wait);
    }
    area.addEventListener('input', () => check(500));
    if (form.elements.server) form.elements.server.addEventListener('change', () => check(0));
    file.addEventListener('change', () => {
      const chosen = file.files[0];
      if (!chosen) return;
      if (chosen.size > max) { file.value = ''; say(form.dataset.big); return; }
      chosen.arrayBuffer().then(bytes => {
        const [a, b] = new Uint8Array(bytes);
        let text;
        // the game writes its own code page (list_names_text reads the same way)
        try { text = new TextDecoder(a === 255 && b === 254 ? 'utf-16le' : a === 254 && b === 255 ? 'utf-16be' : 'utf-8', {fatal: true}).decode(bytes); }
        catch (e) { text = new TextDecoder('windows-1250').decode(bytes); }
        area.value = area.value.trim() ? area.value.trimEnd() + '\n' + text : text;
        file.value = '';
        check(0);
      });
    });
    told.addEventListener('click', e => {
      const fix = e.target instanceof Element && e.target.closest('[data-ml-fix]');
      if (!fix) return;
      const typed = fix.dataset.mlFix.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      const now = area.value.replace(new RegExp('(^|[^\\p{L}\\p{N}_-])' + typed + '(?![\\p{L}\\p{N}_-])', 'iu'), (all, before) => before + fix.dataset.mlWith);
      area.value = now === area.value ? now.trimEnd() + '\n' + fix.dataset.mlWith : now;
      area.focus();
      check(0);
    });
    form.addEventListener('submit', e => {
      e.preventDefault();
      if (form.getAttribute('aria-busy') === 'true') return;
      turn++;
      clearTimeout(timer);
      form.setAttribute('aria-busy', 'true');
      send('').then(j => {
        const dialog = form.closest('dialog');
        if (dialog) dialog.close();
        location.assign(j.url);
      }).catch(error => { form.removeAttribute('aria-busy'); say(error.message); });
    });
  });
}
setupListNames();

// 7.5.0: the picture of a list's card with more maps than its four tiles shows the next ones in turn, one tile at a
// time with a slow cross-fade (lib/lists.php list_cover). Only for a card on the screen, never while the pointer
// rests on it or the tab is hidden, not with prefers-reduced-motion; a picture is loaded (and decoded) before it
// comes in, and the browser keeps it for the next round.
function setupListCovers() {
  var covers = Array.prototype.slice.call(document.querySelectorAll('.ml-cover[data-ml-more]'));
  if (!covers.length || !('IntersectionObserver' in window)) return;
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var loaded = new Map();
  function load(url) {
    if (!loaded.has(url)) {
      loaded.set(url, new Promise(function (resolve, reject) {
        var img = new Image();
        img.decoding = 'async';
        img.onload = function () {
          var ready = img.decode ? img.decode() : Promise.resolve();
          ready.then(function () { resolve(url); }, function () { resolve(url); });
        };
        img.onerror = function () { loaded.delete(url); reject(new Error('picture')); };
        img.src = url;
      }));
    }
    return loaded.get(url);
  }
  covers.forEach(function (cover, n) {
    var tiles = Array.prototype.slice.call(cover.querySelectorAll('.ml-tile'));
    var queue = [];
    try { queue = JSON.parse(cover.dataset.mlMore || '[]'); } catch (e) { queue = []; }
    if (tiles.length < 4 || !queue.length) return;
    var turn = 0, timer = 0, wait = 0, seen = false, resting = false, busy = false;
    function step() {
      if (busy || !seen || resting || document.hidden || !queue.length) return;
      busy = true;
      var next = queue.shift(), tile = tiles[turn++ % tiles.length];
      load(next.u).then(function () {
        var old = tile.querySelector('img:last-child');
        var img = document.createElement('img');
        img.alt = '';
        img.title = next.n;
        img.decoding = 'async';
        img.className = 'incoming';
        img.src = next.u;
        tile.append(img);
        // the map that goes out comes back at the end of the round
        if (old) queue.push({n: old.getAttribute('title') || '', u: old.getAttribute('src')});
        requestAnimationFrame(function () { requestAnimationFrame(function () { img.classList.remove('incoming'); }); });
        setTimeout(function () {
          tile.querySelectorAll('img').forEach(function (other) { if (other !== img) other.remove(); });
          busy = false;
        }, 1000);
      }, function () { busy = false; });
      // the picture after this one starts to load now, so it is ready when its turn comes
      if (queue.length) load(queue[0].u).catch(function () {});
    }
    function stop() { clearTimeout(wait); clearInterval(timer); wait = timer = 0; }
    new IntersectionObserver(function (entries) {
      seen = entries[entries.length - 1].isIntersecting;
      if (!seen) { stop(); return; }
      if (timer || wait) return;
      load(queue[0].u).catch(function () {});
      // the cards do not all change at the same moment
      wait = setTimeout(function () { wait = 0; step(); timer = setInterval(step, 3400); }, 1800 + (n % 5) * 700);
    }, {rootMargin: '80px'}).observe(cover);
    cover.addEventListener('pointerenter', function () { resting = true; });
    cover.addEventListener('pointerleave', function () { resting = false; });
  });
}
setupListCovers();

// 7.5.0: Admin → Server data and Game settings. A page that waits for the answer of the game server loads again
// every N seconds ([data-refresh-wait]) while nothing was typed in it and no dialog is open; the settings are found by
// their names and descriptions ([data-gs-filter]).
function setupAdminWaits() {
  var waiting = document.querySelector('[data-refresh-wait]');
  if (waiting) {
    var edited = false;
    document.addEventListener('input', function () { edited = true; }, {once: true});
    var seconds = Math.max(5, parseInt(waiting.getAttribute('data-refresh-wait'), 10) || 15);
    setInterval(function () {
      if (edited || document.hidden || document.querySelector('dialog[open]')) return;
      location.reload();
    }, seconds * 1000);
  }
  var find = document.querySelector('[data-gs-filter]');
  if (find) {
    var keys = Array.prototype.slice.call(document.querySelectorAll('.gs-key'));
    var none = document.querySelector('.gs-filter-none');
    find.addEventListener('input', function () {
      var words = find.value.trim().toLowerCase().split(/\s+/).filter(Boolean), shown = 0;
      keys.forEach(function (key) {
        var text = key.getAttribute('data-gs-text') || '';
        var hit = words.every(function (w) { return text.indexOf(w) >= 0; });
        key.hidden = !hit;
        if (hit) shown++;
      });
      document.querySelectorAll('.gs-section').forEach(function (section) {
        var any = section.querySelector('.gs-key:not([hidden])');
        section.hidden = !any;
        if (any && words.length) section.open = true;
      });
      if (none) none.hidden = shown > 0;
    });
    // Enter in the search does not send the form
    find.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  }
  // "Restore the default" would win over the value: a value that is changed after it takes its tick away
  document.querySelectorAll('.gs-default input[name^="d["]').forEach(function (box) {
    var field = box.closest('.gs-input');
    field.addEventListener('input', function (e) { if (!e.target.closest('.gs-default')) box.checked = false; });
  });
}
setupAdminWaits();

// 7.5.0: the numbers of the account's servers under its name take turns, a few seconds each (they stay together
// for a visitor who asked for less motion, and wait while the pointer is on them or the tab is hidden)
document.querySelectorAll('.account-lines.turns').forEach(function (box) {
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var lines = box.querySelectorAll('.account-line'), at = 0, held = false;
  if (lines.length < 2) return;
  box.classList.add('turning');
  lines[0].classList.add('on');
  box.addEventListener('mouseenter', function () { held = true; });
  box.addEventListener('mouseleave', function () { held = false; });
  setInterval(function () {
    if (held || document.hidden) return;
    lines[at].classList.remove('on');
    at = (at + 1) % lines.length;
    lines[at].classList.add('on');
  }, 5000);
});

// 7.8.0: the answer of the game to the button of a verification e-mail (pages/mail.php mail_verify_answer): asked every
// second and a half for a minute and a half at most; the page without the script has a link to look again
document.querySelectorAll('[data-verify-job]').forEach(function (box) {
  // one deadline for the whole wait: reached, the help shows even while a question still hangs, and an answer that
  // comes after it changes nothing (each question also gives up after 10 s)
  const deadline = Date.now() + 90000;
  let over = false;
  const late = setTimeout(function () {
    over = true;
    box.textContent = box.dataset.late;
    box.className = 'note warn';
  }, 90000);
  function ask() {
    if (over) return;
    const abort = new AbortController(), limit = setTimeout(() => abort.abort(), 10000);
    fetch(box.dataset.url, {headers: {Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store', signal: abort.signal})
      .then(r => r.ok ? r.json() : null)
      .catch(() => null)
      .then(j => {
        clearTimeout(limit);
        if (over) return;
        if (j && j.state === 'done' && typeof j.text === 'string') {
          over = true;
          clearTimeout(late);
          box.textContent = j.text;
          box.className = 'note ' + (['ok', 'bad', 'warn'].includes(j.kind) ? j.kind : 'warn');
        } else if (Date.now() < deadline) {
          setTimeout(ask, 1500);
        }
      });
  }
  setTimeout(ask, 800);
});

// A line of tabs wider than the screen scrolls sideways without a scrollbar: the side with more tabs fades out
// (style.css .tabs.more-left/.more-right) and the current tab is brought into view. Tab still reaches every tab
// (the browser scrolls a focused one into view, the fades follow).
document.querySelectorAll('.tabs').forEach(function (bar) {
  function edges() {
    const max = bar.scrollWidth - bar.clientWidth;
    bar.classList.toggle('more-left', max > 2 && bar.scrollLeft > 2);
    bar.classList.toggle('more-right', max > 2 && bar.scrollLeft < max - 2);
  }
  const on = bar.querySelector('.tab.on, .tab[aria-current]');
  if (on && bar.scrollWidth > bar.clientWidth) {
    const r = on.getBoundingClientRect(), b = bar.getBoundingClientRect();
    if (r.right > b.right) bar.scrollLeft += r.right - b.right + 32;
    else if (r.left < b.left) bar.scrollLeft -= b.left - r.left + 32;
  }
  bar.addEventListener('scroll', edges, {passive: true});
  window.addEventListener('resize', edges);
  edges();
});

// 7.9.0: a time of a run (5:00.322, 1:02:03.456, +0:01.234) tells its seconds in a tooltip, 300.322 s, when the admin
// left that on (Admin -> Settings -> Times: data-sec-tip on the body); the browser shows a title after a moment. Each
// time gets a span of its own, so a script that writes its element again takes the tooltip away with the old text
// instead of leaving a wrong one. The replay (its clock and legend change all the time), drawings (svg) and the
// fields of forms are left alone; what comes later (a dialog, a new live card, a message) is looked at when it comes.
// [start, end, tooltip] of every time in a text
function secTipParts(text) {
  const out = [], re = /(\d+):(\d{2})(?::(\d{2}))?\.(\d{3})(?![\d:]|\.\d)/g;
  let m;
  while ((m = re.exec(text)) !== null) {
    let start = m.index;
    const before = text.charAt(start - 1);
    // a part of a longer number, or a clock with seconds, is no time of a run
    if (/[\d:.,]/.test(before)) continue;
    const three = m[3] !== undefined, mid = +m[2], low = three ? +m[3] : 0;
    if (mid > 59 || low > 59) continue;
    const seconds = three ? (+m[1] * 60 + mid) * 60 + low : +m[1] * 60 + mid;
    let sign = '';
    // the sign of a difference: + and the minus of the pages (U+2212), or a hyphen that starts a word
    if (before === '+' || before === '\u2212' || (before === '-' && !/[^\s([]/.test(text.charAt(start - 2)))) {
      sign = before;
      start--;
    }
    out.push([start, re.lastIndex, sign + seconds + '.' + m[4] + ' s']);
  }
  return out;
}
const SEC_SKIP = 'script,style,textarea,select,option,noscript,template,pre,svg,[contenteditable],.replay,.sec-tip,[data-no-sec-tip]';
// The seconds of every time of the page in place of the times (and back), for the keyboard and touch too (a tooltip
// needs a mouse): a switch (data-sec-label on the body) as the last button of the page's title row; the choice is kept
// for the next pages
let secView = false, secPageButton = null;
try { secView = window.localStorage.getItem('zs_sec_view') === '1'; } catch (e) { /* the times as they are */ }
function secShow(span) {
  span.textContent = secView ? span.dataset.sec : span.dataset.time;
  span.title = secView ? span.dataset.time : span.dataset.sec;
}
// 7.12.4: one state for every switch of the page (the title row's and a dialog's)
function secSet(on) {
  secView = !!on;
  try { window.localStorage.setItem('zs_sec_view', secView ? '1' : '0'); } catch (e) { /* this page only */ }
  document.querySelectorAll('.sec-toggle').forEach(function (b) { b.setAttribute('aria-pressed', String(secView)); });
  document.querySelectorAll('.sec-tip').forEach(secShow);
}
// a switch: the stopwatch and the words of data-sec-label; null while the times have no seconds to show
function secButton() {
  const label = document.body.dataset.secLabel;
  if (!label) return null;
  const b = document.createElement('button'), icon = document.createElement('i'), words = document.createElement('span');
  b.type = 'button';
  b.className = 'btn small sec-toggle';
  icon.className = 'fa-solid fa-stopwatch';
  icon.setAttribute('aria-hidden', 'true');
  // the words in their own span: a narrow dialog header shows the stopwatch alone (style.css .player-runs-dialog)
  words.className = 'sec-words';
  words.textContent = label;
  b.append(icon, words);
  b.setAttribute('aria-pressed', String(secView));
  b.addEventListener('click', function () { secSet(!secView); });
  return b;
}
// the place of the page's switch: the group of buttons of the title row beside the page's first heading (head_tools of
// lib/layout.php), else a title row made around that heading alone
function secSlot(head) {
  for (let box = head.parentElement, up = 0; box && up < 3; box = box.parentElement, up++) {
    const slot = box.querySelector(':scope > [data-head-tools]');
    if (slot) return slot;
    if (box.id === 'content') break;
  }
  const row = document.createElement('div'), slot = document.createElement('span');
  row.className = 'page-title';
  slot.className = 'head-tools';
  slot.setAttribute('data-head-tools', '');
  head.before(row);
  row.append(head, slot);
  return slot;
}
function secToggle() {
  if (secPageButton || !document.body.dataset.secLabel) return;
  const head = document.querySelector('#content h1');
  if (!head) return;
  secPageButton = secButton();
  secSlot(head).append(secPageButton);
}
function secTipNode(node) {
  const el = node.parentElement, text = node.nodeValue;
  if (!el || el.closest(SEC_SKIP)) return;
  const parts = secTipParts(text);
  if (!parts.length) return;
  const bits = document.createDocumentFragment();
  let at = 0;
  parts.forEach(function (p) {
    if (p[0] > at) bits.append(text.slice(at, p[0]));
    const span = document.createElement('span');
    span.className = 'sec-tip';
    span.dataset.time = text.slice(p[0], p[1]);
    span.dataset.sec = p[2];
    secShow(span);
    bits.append(span);
    at = p[1];
  });
  if (at < text.length) bits.append(text.slice(at));
  node.replaceWith(bits);
  secToggle();
}
function secTipsIn(root) {
  if (root.nodeType === 3) return secTipNode(root);
  if (root.nodeType !== 1 || root.closest(SEC_SKIP)) return;
  const found = [], walker = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, {
    acceptNode: function (n) {
      if (n.nodeType === 1) return n.matches(SEC_SKIP) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_SKIP;
      return /\d:\d\d/.test(n.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP;
    }
  });
  for (let n = walker.nextNode(); n; n = walker.nextNode()) found.push(n);
  found.forEach(secTipNode);
}
if (document.body && document.body.dataset.secTip === '1') {
  const secTipsStart = function () {
    secTipsIn(document.body);
    const watch = new MutationObserver(function (records) {
      records.forEach(function (r) { r.addedNodes.forEach(function (n) { if (n.isConnected) secTipsIn(n); }); });
      // the spans made just now come back as records of their own: nothing to do with them
      watch.takeRecords();
    });
    watch.observe(document.body, {childList: true, subtree: true});
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', secTipsStart);
  else secTipsStart();
}

// 7.12.4: every run of a player on a map, from the board "Personal records" of the map's page (pages/public.php,
// lib/climb_history.php map_player_runs). The button of a row opens them in a dialog and the address gets &runs=<the
// account>: a shared address opens the page with the dialog (the server writes the list into it, nothing is fetched
// again). The dialog's filters and pages change the address in place; closed (its X, Escape, a click beside it, Back)
// the address is the page's again and the page stays where it was. Without JavaScript the links open the page with the
// list in the board.
function setupPlayerRuns() {
  const board = document.getElementById('map-pbs');
  if (!board || typeof HTMLDialogElement !== 'function' || !window.fetch || !window.history.pushState) return;
  const PARAMS = ['runs', 'rmode', 'rstatus', 'rsort', 'rpage'];
  let dlg = null, opener = null, pushed = false, byHistory = false, token = 0, keepY = null;
  function runsOf(href) {
    const n = parseInt(new URL(href, location.href).searchParams.get('runs') || '', 10);
    return n > 0 ? n : 0;
  }
  function plainAddress() {
    const u = new URL(location.href);
    PARAMS.forEach(function (k) { u.searchParams.delete(k); });
    return u.pathname + u.search + u.hash;
  }
  // the page keeps its place while the address changes under the dialog: the entries the dialog adds keep no place of
  // their own ("manual"), and back on the page's entry the place it had (the browser restores a place after popstate,
  // so it is put back once more after it, and "auto" comes back only then)
  function holdScroll(on) {
    if (!('scrollRestoration' in history)) return;
    if (on) history.scrollRestoration = 'manual';
    else setTimeout(function () { if (!dlg) history.scrollRestoration = 'auto'; }, 0);
  }
  function settle() {
    const y = keepY;
    keepY = null;
    const put = function () { if (y !== null && Math.abs(window.scrollY - y) > 1) window.scrollTo(window.scrollX, y); };
    put();
    setTimeout(put, 0);
    holdScroll(false);
  }
  function fail(body, text) {
    const p = document.createElement('p');
    p.className = 'note bad';
    p.setAttribute('role', 'alert');
    p.textContent = text || board.dataset.prFailed || 'Error';
    body.replaceChildren(p);
    body.removeAttribute('aria-busy');
  }
  function load(href) {
    const mine = ++token, body = dlg.querySelector('.ml-dialog-body'), title = dlg.querySelector('h2');
    const u = new URL(href, location.href);
    u.searchParams.set('fmt', 'json');
    u.hash = '';
    body.setAttribute('aria-busy', 'true');
    fetch(u.href, {headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(function (r) {
        return r.json().catch(function () { return null; }).then(function (j) {
          if (r.ok && j && typeof j.html === 'string') return j;
          // the words of the site's answer ("no runs here"); a network error or another page: the dialog's own words
          const problem = new Error('player runs');
          problem.words = j && typeof j.error === 'string' ? j.error : '';
          throw problem;
        });
      })
      .then(function (j) {
        if (mine !== token || !dlg) return;
        if (j.title) title.textContent = j.title;
        body.innerHTML = j.html;
        body.removeAttribute('aria-busy');
      })
      .catch(function (problem) {
        if (mine === token && dlg) fail(body, problem && problem.words);
      });
  }
  // the dialog, with the switch of the seconds beside its title (the same state as the page's). $ready: the one the
  // server wrote into the board for a shared address; its title and list move into this one (an open dialog that is
  // not modal cannot become modal, and closing it would fire a close of its own)
  function open(ready) {
    const coarse = window.matchMedia('(pointer:coarse)').matches;
    const d = document.createElement('dialog');
    const head = document.createElement('header'), title = document.createElement('h2'), close = document.createElement('button'), body = document.createElement('div');
    d.id = 'player-runs';
    d.className = 'ml-dialog player-runs-dialog' + (coarse ? ' sheet' : '');
    d.setAttribute('aria-labelledby', 'player-runs-title');
    title.tabIndex = -1;
    close.type = 'button';
    close.className = 'btn ml-dialog-close';
    close.setAttribute('aria-label', board.dataset.prClose || 'Close');
    close.title = close.getAttribute('aria-label');
    close.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
    body.className = 'ml-dialog-body';
    if (ready) {
      const had = ready.querySelector('h2'), list = ready.querySelector('.ml-dialog-body');
      title.textContent = had ? had.textContent : '';
      if (list) body.append(...list.childNodes);
      ready.remove();
    } else {
      body.setAttribute('aria-busy', 'true');
    }
    title.id = 'player-runs-title';
    head.append(title);
    const sec = secButton();
    if (sec) {
      // its words stay its name and tooltip where a narrow header shows the stopwatch alone
      sec.setAttribute('aria-label', document.body.dataset.secLabel);
      sec.title = document.body.dataset.secLabel;
      head.append(sec);
    }
    head.append(close);
    d.append(head, body);
    document.body.append(d);
    d.addEventListener('click', function (e) {
      if (!(e.target instanceof Element)) return;
      if (e.target === d || e.target.closest('.ml-dialog-close')) {
        e.preventDefault();
        d.close();
        return;
      }
      // a filter or a page of the list: loaded in place, the address changed in place
      const nav = e.target.closest('.pr-filters a[href], .pager a[href]');
      if (!nav || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || runsOf(nav.href) !== runsOf(location.href)) return;
      e.preventDefault();
      const u = new URL(nav.href, location.href);
      history.replaceState(history.state, '', u.pathname + u.search + u.hash);
      load(u.href);
    });
    d.addEventListener('close', function () {
      const back = pushed && !byHistory, y = window.scrollY, id = runsOf(location.href);
      d.remove();
      dlg = null;
      token++;
      if (back) {
        keepY = y;
        history.back();
      } else {
        if (!byHistory) history.replaceState(history.state, '', plainAddress());
        holdScroll(false);
      }
      pushed = byHistory = false;
      const to = opener && opener.isConnected ? opener : board.querySelector('a[data-player-runs="' + id + '"]');
      if (to) to.focus({preventScroll: true});
      opener = null;
    }, {once: true});
    d.showModal();
    (coarse ? d.querySelector('h2') : d.querySelector('.ml-dialog-close')).focus({preventScroll: true});
    return d;
  }
  document.addEventListener('click', function (e) {
    if (!(e.target instanceof Element) || dlg) return;
    const link = e.target.closest('a[data-player-runs]');
    if (!link || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || !runsOf(link.href)) return;
    e.preventDefault();
    const u = new URL(link.href, location.href);
    opener = link;
    holdScroll(true);
    history.pushState({zsRuns: runsOf(link.href)}, '', u.pathname + u.search + u.hash);
    pushed = true;
    dlg = open(null);
    load(u.href);
  });
  window.addEventListener('popstate', function () {
    const id = runsOf(location.href);
    if (dlg && !id) {
      // Back while the dialog is open (the page's entry keeps no place of its own: nothing moves)
      byHistory = true;
      dlg.close();
    } else if (!dlg && id) {
      // Forward to the dialog again
      opener = board.querySelector('a[data-player-runs="' + id + '"]');
      holdScroll(true);
      pushed = true;
      dlg = open(null);
      load(location.href);
    } else if (!dlg) {
      // the Back the dialog's own closing asked for
      settle();
    }
  });
  // a shared address: the list is in the page already
  const shared = document.getElementById('player-runs');
  if (shared && shared.hasAttribute('data-player-runs-open') && runsOf(location.href)) {
    if (location.hash !== '#map-pbs') board.scrollIntoView({block: 'start'});
    opener = board.querySelector('a[data-player-runs="' + runsOf(location.href) + '"]');
    dlg = open(shared);
  }
}
setupPlayerRuns();

// The editor of the teleports and launch pads of a climb map (lib/tele.php tele_map_button): a module loaded
// at the first click, working in the viewer of the map's card; an admin who came from a request (data-tele-request)
// gets it open with the request's proposal, and an editor left open (a reload, the other language) opens again with
// the copy it keeps in the browser (unsaved work whenever, the bare mark "open" for half an hour)
function teleLeftOpen(button) {
  try {
    const c = JSON.parse(localStorage.getItem(button.dataset.teleKey || '') || 'null');
    return !!c && c.v === 1 && c.open === true && (c.dirty === true || Date.now() - (+c.time || 0) < 30 * 60 * 1000);
  } catch (e) {
    return false;
  }
}
function setupTeleEditor() {
  const button = document.querySelector('[data-tele-edit]');
  if (!button) return;
  const start = async () => {
    button.disabled = true;
    try {
      const box = document.querySelector('.map-overview .replay');
      // the viewer is made when its script ran (replay.js): wait for it a moment
      for (let tries = 40; !box.zsViewer && tries > 0; tries--) await new Promise((go) => { setTimeout(go, 150); });
      (await import(new URL(button.dataset.teleJs, document.baseURI).href)).startTeleEditor(button, box);
    } catch (e) {
      console.error('The editor of teleports did not open:', e);
      toast(JSON.parse(button.dataset.teleLabels).open_failed, true, button);
    } finally {
      button.disabled = false;
    }
  };
  button.addEventListener('click', start);
  if (button.dataset.teleRequest || teleLeftOpen(button)) start();
}
setupTeleEditor();

// A map of a submitted package that has missing files or replaces an installed one goes in only with its confirmation
// under the maps (pages/map-packages.php): the box is required while such a map is chosen for the rotation or its files.
// The choices sit outside their form (form=), so their changes come to the document.
document.querySelectorAll('input[data-confirms]').forEach(function (box) {
  var form = box.form;
  if (!form) return;
  var sync = function () {
    box.required = Array.prototype.some.call(form.elements, function (el) {
      return el.type === 'radio' && el.checked && el.hasAttribute(box.dataset.confirms);
    });
  };
  document.addEventListener('change', function (e) {
    if (e.target && e.target.form === form) sync();
  });
  sync();
});
