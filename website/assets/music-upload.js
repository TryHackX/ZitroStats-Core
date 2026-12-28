// The music upload of the admin (pages/music.php): files dropped on the field or picked in it go up one
// after another, each in pieces with its progress (the pieces stay below PHP's post_max_size, so neither
// PHP's limits nor a slow line limit the size of a track). A piece that failed is sent again; when all
// files are in, the page shows the new list. Without this script the form sends one file the usual way.
(() => {
  'use strict';
  const form = document.querySelector('form[data-music-upload]');
  if (!form || !window.FormData || !window.Blob || !Blob.prototype.slice) return;
  const zone = form.querySelector('.dropzone');
  const picker = zone.querySelector('input[type=file]');
  const queue = form.querySelector('.upload-queue');
  const send = form.querySelector('button[type=submit]');
  const L = JSON.parse(form.dataset.labels || '{}');
  const max = Number(form.dataset.max) || 0;
  const endpoint = form.dataset.endpoint;
  const token = form.elements.csrf.value;
  const audio = /\.(mp3|ogg|oga|opus|m4a|mp4|aac|webm|wav|flac)$/i;
  // an entry keeps its own state (done, failed: the reason) so a redraw shows it again; skipped: the files of the
  // last pick that have the name and size of one in the list (added or put in its place only when asked)
  let entries = [], skipped = [], busy = false;

  picker.multiple = true;
  picker.required = false;

  const size = bytes => bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
  const fill = (text, value) => String(text || '').replace(/%d|%s/, value);

  const entryOf = file => ({file, problem: !audio.test(file.name) ? L.type : (max && file.size > max ? L.big : ''), row: null, done: false, failed: ''});
  const same = (a, b) => a.name === b.name && a.size === b.size;

  function add(files) {
    if (busy) return;
    skipped = [];
    for (const file of files) {
      if (entries.some(e => same(e.file, file))) skipped.push(file);
      else entries.push(entryOf(file));
    }
    draw();
  }

  // the files left out by the last pick: their count and names, and the two ways to take them after all
  function drawSkipped() {
    const row = document.createElement('li'), text = document.createElement('span');
    row.className = 'upload-item warn';
    const names = skipped.slice(0, 5).map(f => f.name).join(', ') + (skipped.length > 5 ? ', …' : '');
    text.textContent = fill(L.skipped, skipped.length) + ' ' + names;
    const again = document.createElement('button'), swap = document.createElement('button');
    again.type = swap.type = 'button';
    again.className = swap.className = 'btn small';
    again.textContent = L.again || '';
    swap.textContent = L.replace || '';
    again.addEventListener('click', () => { entries.push(...skipped.map(entryOf)); skipped = []; draw(); });
    swap.addEventListener('click', () => {
      for (const file of skipped) {
        const at = entries.findIndex(e => !e.done && same(e.file, file));
        if (at >= 0) entries[at] = entryOf(file);
        else entries.push(entryOf(file));
      }
      skipped = [];
      draw();
    });
    row.append(text, again, swap);
    queue.append(row);
  }

  function draw() {
    queue.replaceChildren();
    queue.hidden = !entries.length && !skipped.length;
    if (skipped.length && !busy) drawSkipped();
    for (const entry of entries) {
      const row = document.createElement('li'), name = document.createElement('span');
      const status = document.createElement('span'), bar = document.createElement('progress');
      row.className = 'upload-item' + (entry.problem || entry.failed ? ' bad' : entry.done ? ' ok' : '');
      name.className = 'upload-name';
      name.textContent = entry.file.name + ' · ' + size(entry.file.size);
      status.className = 'upload-status';
      status.textContent = entry.problem || (entry.done ? L.done : entry.failed ? fill(L.failed, entry.failed) : L.waiting) || '';
      bar.max = entry.file.size || 1;
      bar.value = 0;
      bar.hidden = true;
      row.append(name, status, bar);
      if (!busy) {
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn small ghost';
        remove.setAttribute('aria-label', (L.remove || 'Remove') + ': ' + entry.file.name);
        remove.title = L.remove || '';
        remove.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
        remove.addEventListener('click', () => { entries = entries.filter(e => e !== entry); draw(); });
        row.append(remove);
      }
      entry.row = {row, status, bar};
      queue.append(row);
    }
  }

  // one request: resolves with the JSON answer; rejects with the server's message (fatal) or a lost connection
  function post(step, query, body, type, progress) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      xhr.open('POST', endpoint + '&upload=' + step + query);
      xhr.setRequestHeader('X-CSRF-Token', token);
      xhr.setRequestHeader('Content-Type', type);
      xhr.responseType = 'json';
      if (progress) xhr.upload.addEventListener('progress', e => progress(e.loaded));
      xhr.addEventListener('load', () => {
        const answer = xhr.response && typeof xhr.response === 'object' ? xhr.response : {};
        if (xhr.status >= 200 && xhr.status < 300) resolve(answer);
        else reject(Object.assign(new Error(answer.error || ('HTTP ' + xhr.status)), {fatal: xhr.status < 500}));
      });
      xhr.addEventListener('error', () => reject(Object.assign(new Error(L.network || 'network'), {fatal: false})));
      xhr.send(body);
    });
  }

  const wait = ms => new Promise(done => setTimeout(done, ms));

  const stay = event => {
    event.preventDefault();
    event.returnValue = true;
  };
  // while the files go up the browser asks before the page is left: that would break them off
  function sending(on) {
    busy = send.disabled = picker.disabled = on;
    window[on ? 'addEventListener' : 'removeEventListener']('beforeunload', stay);
  }

  async function upload(entry, title) {
    const file = entry.file, ui = entry.row;
    ui.bar.hidden = false;
    const shown = sent => {
      ui.bar.value = sent;
      ui.status.textContent = fill(L.sending, Math.floor(100 * sent / (file.size || 1)));
    };
    shown(0);
    const start = await post('start', '', JSON.stringify({size: file.size, name: file.name, title}), 'application/json');
    const id = encodeURIComponent(start.id);
    let offset = 0;
    try {
      while (offset < file.size) {
        const piece = file.slice(offset, Math.min(file.size, offset + start.piece));
        for (let attempt = 0; ; attempt++) {
          try {
            const answer = await post('piece', '&id=' + id + '&offset=' + offset, piece, 'application/octet-stream',
              loaded => shown(Math.min(file.size, offset + loaded)));
            offset = answer.offset;
            break;
          } catch (problem) {
            // the server keeps what came in: after a broken line the same piece goes again
            if (problem.fatal || attempt >= 4) throw problem;
            await wait(1500 * (attempt + 1));
          }
        }
        shown(offset);
      }
      await post('finish', '&id=' + id, '', 'text/plain');
    } catch (problem) {
      post('cancel', '&id=' + id, '', 'text/plain').catch(() => {});
      throw problem;
    }
  }

  zone.addEventListener('dragover', event => {
    if (!event.dataTransfer || ![...event.dataTransfer.types].includes('Files')) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = busy ? 'none' : 'copy';
    zone.classList.add('over');
  });
  zone.addEventListener('dragleave', event => { if (!zone.contains(event.relatedTarget)) zone.classList.remove('over'); });
  zone.addEventListener('drop', event => {
    event.preventDefault();
    zone.classList.remove('over');
    if (event.dataTransfer) add(event.dataTransfer.files);
  });
  picker.addEventListener('change', () => { add(picker.files); picker.value = ''; });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const ready = entries.filter(e => !e.problem && !e.done);
    if (!ready.length) {
      queue.hidden = false;
      if (!entries.length) {
        const row = document.createElement('li');
        row.className = 'upload-item bad';
        row.textContent = L.none || '';
        queue.replaceChildren(row);
      }
      return;
    }
    sending(true);
    // only the files sent again lose their old result; the skipped ones were not taken
    for (const entry of ready) entry.failed = '';
    skipped = [];
    draw();
    // one file takes the title of the form; several keep their own names
    const title = ready.length === 1 ? form.elements.title.value.trim() : '';
    let added = 0;
    for (const entry of ready) {
      try {
        await upload(entry, title);
        entry.done = true;
        added++;
        entry.row.row.classList.add('ok');
        entry.row.status.textContent = L.done || '';
      } catch (problem) {
        entry.failed = problem.message || '?';
        entry.row.row.classList.add('bad');
        entry.row.status.textContent = fill(L.failed, entry.failed);
      }
    }
    sending(false);
    // all in: the page shows the new list; otherwise the reasons stay readable, and a file can be taken off the list again
    if (added === ready.length) location.reload();
    else draw();
  });
})();
