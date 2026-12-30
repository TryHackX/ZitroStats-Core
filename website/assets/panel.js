// ZitroStats website: the scripts of the panel and of the moderation, on top of app.js (lib/layout.php prints it for the
// admins and on the page of the moderation).
'use strict';
// the confirmation of an operation of the panel (Server data, Login protection, the changes of Game settings) in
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
  outsideClose(g.dialog, function () { g.dialog.close(); });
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
    g.yes.addEventListener('click', yes);
    g.no.addEventListener('click', no);
    g.dialog.addEventListener('keydown', key);
    g.dialog.addEventListener('close', function done() {
      g.dialog.removeEventListener('close', done);
      g.yes.removeEventListener('click', yes);
      g.no.removeEventListener('click', no);
      g.dialog.removeEventListener('keydown', key);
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

document.addEventListener('DOMContentLoaded', function () {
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
  // a form of the panel without a question of its own (Login protection, the changes of Game settings) asks its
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
    // the menu ends in the window whatever stands above it (a note pushes it down), and takes the room a scrolled page gives
    var beside = matchMedia('(min-width:62.01rem)'), rest = parseFloat(getComputedStyle(adminSide).top) || 0;
    var fit = function () {
      adminSide.style.maxHeight = beside.matches ? Math.max(240, innerHeight - Math.max(rest, adminSide.getBoundingClientRect().top) - 14) + 'px' : '';
    };
    fit();
    addEventListener('scroll', fit, {passive: true});
    addEventListener('resize', fit);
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
});

const installedNames=document.querySelector('#rotation-names');
// The answer of the game host to the request just sent, soon at first, then every 15 seconds: a change of the list waits
// up to 10 minutes for the game. A page somebody has begun to fill in is not reloaded, only its note changes.
const jobLink=document.querySelector('[data-rotation-job]');
if (jobLink) {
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

// Admin → Game settings: the settings are found by their names and descriptions ([data-gs-filter])
(function () {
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
})();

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
