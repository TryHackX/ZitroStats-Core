// ZitroStats website: the small things of every page (no inline script: the CSP forbids it).
'use strict';
// The captcha of a form: this deferred script runs before the provider's (it comes later in the page,
// or this script adds it: data-src), so the widget is drawn in the page's light or dark mode and, in a
// narrow form, compact. A form folded in a <details> waits until it opens: a closed one has no width.
document.querySelectorAll('.captcha-box > [data-sitekey]').forEach(function (widget) {
  var box = widget.parentNode, folded = box.closest('details');
  function prepare() {
    if (!widget.classList.contains('cf-turnstile')) {
      widget.setAttribute('data-theme', window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    }
    // the providers' normal widgets are 300 to 304 pixels wide
    if (box.clientWidth < 304) {
      widget.setAttribute('data-size', 'compact');
      box.classList.add('compact');
    }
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
function loadCaptcha(box) {
  if (box.dataset.loading) return;
  box.dataset.loading = '1';
  var script = document.createElement('script');
  script.src = box.dataset.src;
  script.onerror = function () {
    script.remove();
    var note = document.createElement('p');
    note.className = 'captcha-error';
    note.setAttribute('role', 'alert');
    note.textContent = document.documentElement.lang === 'pl' ? 'Nie udało się wczytać weryfikacji. Odśwież stronę, aby spróbować ponownie.'
      : 'The verification could not load. Reload the page to try again.';
    box.replaceChildren(note);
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
// opts.ok, false for Cancel, Escape or a click beside it. The safe answer has the focus.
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
    dialog.append(icon, title, text, row);
    var answer = false;
    cancel.addEventListener('click', function () { dialog.close(); });
    ok.addEventListener('click', function () { answer = true; dialog.close(); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
    dialog.addEventListener('close', function () { dialog.remove(); resolve(answer); }, {once: true});
    document.body.append(dialog);
    dialog.showModal();
    cancel.focus();
  });
}

// a short note at the bottom of the screen that goes away by itself
function toast(text, bad) {
  var note = document.createElement('div');
  note.className = 'toast' + (bad ? ' bad' : '');
  note.setAttribute('role', bad ? 'alert' : 'status');
  note.textContent = text;
  document.body.append(note);
  setTimeout(function () { note.classList.add('gone'); }, 4500);
  setTimeout(function () { note.remove(); }, 5200);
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
          toast(fill(T.failed, problem.message), true);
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
          var queued = document.createElement('span');
          queued.className = 'badge info rotation-queued';
          queued.textContent = T.queued || answer.message || '';
          sameForms(form, 'form[data-rotation-add]').forEach(function (f) { f.replaceWith(queued.cloneNode(true)); });
          toast(answer.message || T.queued);
        }).catch(function (problem) {
          add.disabled = false;
          toast(fill(T.failed, problem.message), true);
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
          var badge = document.createElement('template');
          badge.innerHTML = answer.badge;
          sameForms(form, 'form[data-request]').forEach(function (f) { f.replaceWith(badge.content.cloneNode(true)); });
          toast(answer.message || '');
        }).catch(function (problem) {
          ask.disabled = false;
          toast(problem.message, true);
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
      var done = document.createElement('span');
      done.className = 'badge rotation-done';
      done.textContent = T.removed || '';
      undo.replaceWith(done);
      if (row) row.classList.add('rotation-removed');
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
        toast(reply.message || T.restored);
        button.focus();
      }).catch(function (problem) {
        toast(fill(T.failed, problem.message), true);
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
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('form[data-fav]')) return;
    e.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    var action = form.getAttribute('action') || '';
    var map = form.querySelector('[name=map]').value;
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
          var count = f.closest('.fav-box') && f.closest('.fav-box').querySelector('[data-fav-count]');
          if (count && typeof j.count === 'number') { count.textContent = j.count; count.title = j.count_text || ''; }
        });
        if (typeof j.count === 'number') {
          document.querySelectorAll('[data-fav-count][data-fav-map]').forEach(function (count) {
            if (count.dataset.favMap !== map.toLowerCase()) return;
            count.textContent = j.count;
            count.title = j.count_text || '';
          });
        }
        toast(j.notice || j.message);
      })
      .catch(function (err) { toast(err.message, true); })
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
    var levelText = box.querySelector('[data-music-level]');
    var audio = new Audio(), playing = false, run = null, begun = false, seeking = false, fade = 0, fading = 1, graph = null;
    audio.loop = true;
    audio.preload = 'metadata';
    function kept(key) { try { return localStorage.getItem(key); } catch (e) { return null; } }
    function keep(key, value) { try { localStorage.setItem(key, value); } catch (e) { /* private mode */ } }
    var track = kept('zs-music-track'), level = kept('zs-music-volume');
    if (track && Array.prototype.some.call(pick.options, function (o) { return o.value === track; })) pick.value = track;
    if (level !== null && level !== '' && !isNaN(level)) volume.value = level;
    function loud() { return Math.min(1.5, Math.max(0, volume.value / 100)); }
    function applyVolume() {
      var v = loud() * fading;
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
    volume.addEventListener('input', function () {
      boost();
      if (graph && graph.ctx.state === 'suspended' && playing) graph.ctx.resume();
      applyVolume();
      keep('zs-music-volume', volume.value);
    });
    // on the card, not the viewer: opening another demo file puts a new viewer in its place
    card.addEventListener('zs-replay', function (e) { playing = !!e.detail.playing; run = e.detail; sync(); });
    document.addEventListener('visibilitychange', function () { if (document.hidden) audio.pause(); else if (playing) sync(); });
    applyVolume();
    // a track kept from an earlier visit: its length shows before the replay plays
    if (pick.value) sync();
  });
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
      askDialog({title: f.dataset.title, text: f.getAttribute('data-confirm'), ok: (button ? button.textContent.trim() : '') || f.dataset.ok,
        danger: !f.hasAttribute('data-safe')}).then(function (yes) {
        if (!yes) return;
        asked = true;
        if (f.requestSubmit) f.requestSubmit(button || undefined);
        else {
          // the button's name and value go with the form as a click would send them
          if (button && button.name) {
            var kept = document.createElement('input');
            kept.type = 'hidden'; kept.name = button.name; kept.value = button.value;
            f.append(kept);
          }
          f.submit();
        }
        asked = false;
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
      askDialog({text: button.getAttribute('data-confirm'), ok: button.textContent.trim(), danger: true}).then(function (yes) {
        if (!yes) return;
        asked = true;
        if (f.requestSubmit) f.requestSubmit(button);
        else {
          var kept = document.createElement('input');
          kept.type = 'hidden'; kept.name = button.name; kept.value = button.value;
          f.append(kept);
          f.submit();
        }
        asked = false;
      });
    });
  });
  setupRotationRemovals();
  document.querySelectorAll('[data-live-url]').forEach(function (liveCard) {
    var deadline, expiryTimer, pending = false;
    function expireLive() {
      var left = deadline - Date.now();
      if (left > 0) return;
      var current = liveCard.querySelector('[data-live-current]');
      if (current) current.remove();
      liveCard.querySelector('[data-live-stale]').hidden = false;
    }
    function scheduleExpiry(seconds) {
      clearTimeout(expiryTimer);
      var milliseconds = Math.ceil(seconds * 1000);
      deadline = Date.now() + milliseconds;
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
        var current = liveCard.querySelector('[data-live-current]');
        if (next.dataset.sample !== liveCard.dataset.sample || (!current && remaining > 0)) {
          if (current && current.isEqualNode(next.querySelector('[data-live-current]'))) {
            var time = liveCard.querySelector('time'), updated = next.querySelector('time');
            time.dateTime = updated.dateTime;
            time.textContent = updated.textContent;
            liveCard.dataset.sample = next.dataset.sample;
            liveCard.dataset.remaining = next.dataset.remaining;
          } else if (remaining <= 0 || !liveCard.contains(document.activeElement)) {
            // a chat the visitor folded stays folded (the new card comes with it open)
            var chat = liveCard.querySelector('details.live-chat'), nextChat = next.querySelector('details.live-chat');
            if (chat && nextChat) nextChat.open = chat.open;
            liveCard.replaceWith(next);
            liveCard = next;
          }
        }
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
    document.addEventListener('visibilitychange', function () { if (!document.hidden) refreshLive(); });
  });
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
  // the panel's menu on a narrow screen (style.css): its button names the open page and unfolds the others
  var adminSide = document.querySelector('.admin-side');
  if (adminSide) {
    var adminToggle = adminSide.querySelector('.admin-side-toggle');
    adminSide.classList.add('js');
    adminToggle.addEventListener('click', function () {
      var open = adminToggle.getAttribute('aria-expanded') !== 'true';
      adminToggle.setAttribute('aria-expanded', String(open));
      adminSide.classList.toggle('open', open);
    });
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
  // the server list sends itself
  document.querySelectorAll('select[data-autosubmit]').forEach(function (s) {
    s.addEventListener('change', function () { s.form.submit(); });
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
    var sc = document.createElement('script');
    sc.src = box.getAttribute('data-js');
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
  dialog.addEventListener('close', () => { dialog.remove(); link.focus({preventScroll:true}); }, {once:true});
  dialog.showModal();
});

// the website's chat (lib/webchat.php): a line goes without leaving the page, the answer under the field
document.addEventListener('submit', function (event) {
  const form = event.target;
  if (!form.matches || !form.matches('form[data-webchat]') || !window.fetch || !window.FormData) return;
  event.preventDefault();
  if (form.getAttribute('aria-busy') === 'true') return;
  const input = form.elements.text, status = form.querySelector('.webchat-status'), button = form.querySelector('button[type=submit]');
  form.setAttribute('aria-busy', 'true');
  button.disabled = true;
  fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {Accept: 'application/json'}})
    .then(r => r.json().catch(() => null).then(j => ({ok: r.ok && !!j && j.ok === true, j})))
    .then(({ok, j}) => {
      status.textContent = (j && j.message) || form.dataset.error;
      status.classList.toggle('bad', !ok);
      if (ok) input.value = '';
    })
    .catch(() => { status.textContent = form.dataset.error; status.classList.add('bad'); })
    .finally(() => { form.removeAttribute('aria-busy'); button.disabled = false; input.focus(); });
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
  const tableScore=event.target.closest('.table-score');
  const opened=document.querySelector('.table-score.tip-open');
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
  if (event.key==='Escape') document.querySelector('.table-score.tip-open')?.classList.remove('tip-open');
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
  // a list's small stars answer in a note at the bottom (in their sheet on a touch screen: below the stars)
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
    if (quiet) toast(result.message || form.dataset.error, !response.ok);
    else status.textContent=result.message || form.dataset.error;
    // the first rating of an account says once who sees its lists (lib/community.php)
    if (result.notice) toast(result.notice);
  } catch { if (quiet) toast(form.dataset.error, true); else status.textContent=form.dataset.error; }
  finally { form.removeAttribute('aria-busy'); }
});

const installedNames=document.querySelector('#rotation-names');
const cleanupLink=document.querySelector('[data-rotation-cleanup]');
if (cleanupLink && window.fetch) {
  let edited=false, attempts=0;
  document.addEventListener('input',()=>{ edited=true; },{once:true});
  async function checkCleanup() {
    if (edited) return;
    try {
      const reply=await fetch(cleanupLink.href,{headers:{Accept:'application/json'},cache:'no-store'});
      if (!reply.ok) return;
      const result=await reply.json();
      if (result.status==='ok' || result.status==='error') {
        if (!edited) location.reload();
        return;
      }
    } catch { /* The refresh link also works without polling. */ }
    if (++attempts<10) setTimeout(checkCleanup,3000);
  }
  setTimeout(checkCleanup,2000);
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
