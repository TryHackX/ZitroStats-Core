// ZitroStats website: the small things of every page (no inline script: the CSP forbids it).
'use strict';
document.addEventListener('DOMContentLoaded', function () {
  // a form that asks before it goes (deleting a run)
  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
    });
  });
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
  var navButton = document.querySelector('.menu-toggle');
  if (navButton) {
    var header = navButton.closest('.top-in');
    function closeMenu() { navButton.setAttribute('aria-expanded','false'); }
    header.classList.add('has-toggle');
    navButton.addEventListener('click', function () {
      navButton.setAttribute('aria-expanded', String(navButton.getAttribute('aria-expanded') !== 'true'));
    });
    header.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && navButton.getAttribute('aria-expanded') === 'true') { closeMenu(); navButton.focus(); }
    });
    document.addEventListener('click', function (event) { if (!header.contains(event.target)) closeMenu(); });
  }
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
  header.append(title, close);
  dialog.append(header, viewer);
  document.body.append(dialog);
  dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
  dialog.addEventListener('close', () => { dialog.remove(); link.focus({preventScroll:true}); }, {once:true});
  dialog.showModal();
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
  if (button && event.pointerType==='mouse') paintRating(button.parentElement,Number(button.value));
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
  const index=Number(button.value)-1;
  const next=event.key==='Home' ? 0 : event.key==='End' ? 9 : Math.max(0,Math.min(9,index+(['ArrowLeft','ArrowDown'].includes(event.key)?-1:1)));
  const target=button.parentElement.children[next];
  button.tabIndex=-1; target.tabIndex=0;
  target.focus();
  paintRating(button.parentElement,Number(target.value));
});
document.addEventListener('submit', async event => {
  const form=event.target;
  if (!form.matches('.score-form') || !event.submitter) return;
  event.preventDefault();
  if (form.getAttribute('aria-busy')==='true') return;
  const wrap=form.closest('.rating-wrap');
  const status=wrap.querySelector('.rating-status');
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
    status.textContent=result.message || form.dataset.error;
  } catch { status.textContent=form.dataset.error; }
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
