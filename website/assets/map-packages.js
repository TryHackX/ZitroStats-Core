'use strict';
(() => {
  const pl = document.documentElement.lang === 'pl';
  const label = (en, polish) => pl ? polish : en;
  const form = document.querySelector('.package-form');
  if (form?.dataset.providerSrc) {
    const panel = form.closest('details');
    let loading = false;
    function loadProvider() {
      if (!panel.open || loading) return;
      loading = true;
      const script = document.createElement('script');
      script.src = form.dataset.providerSrc;
      script.onerror = () => {
        loading = false;
        script.remove();
        const status = form.querySelector('.package-feedback');
        status.hidden = false;
        status.querySelector('progress').hidden = true;
        status.querySelector('[role=status]').textContent = label('The verification could not load. Reopen this form to retry.', 'Nie udało się wczytać weryfikacji. Zamknij i ponownie otwórz formularz.');
      };
      document.head.append(script);
    }
    panel.addEventListener('toggle', loadProvider);
    loadProvider();
  }
  if (form && window.FormData && window.XMLHttpRequest) setupUpload(form);

  function setupUpload(form) {
    const input = form.elements.package;
    const zone = input.closest('.package-drop');
    const title = zone.querySelector('[data-file-name]');
    const size = zone.querySelector('[data-file-size]');
    const prompt = title.textContent;
    const limitText = size.textContent;
    const feedback = form.querySelector('.package-feedback');
    const progress = feedback.querySelector('progress');
    const status = feedback.querySelector('[role=status]');
    const button = form.querySelector('button[type=submit]');
    const percent = document.createElement('output');
    percent.setAttribute('aria-hidden', 'true');
    progress.after(percent);
    let active = false;
    let dragDepth = 0;
    zone.classList.add('enhanced');

    function show(message, transferring = false) {
      feedback.hidden = false;
      progress.hidden = percent.hidden = !transferring;
      status.textContent = message;
    }

    function selectFile() {
      const file = input.files[0];
      let problem = '';
      if (file && (!file.size || !/\.zip$/i.test(file.name))) {
        problem = label('Choose a non-empty ZIP archive.', 'Wybierz niepuste archiwum ZIP.');
      } else if (file && file.size > Number(form.dataset.max)) {
        problem = limitText;
      }
      input.setCustomValidity(problem);
      title.textContent = file ? file.name : prompt;
      const format = new Intl.NumberFormat(document.documentElement.lang, {maximumFractionDigits: 2});
      size.textContent = file ? format.format(file.size / 1048576) + ' MiB · ' + label('Change file', 'Zmień plik') : limitText;
      zone.classList.toggle('has-file', Boolean(file));
      if (problem) show(problem);
      else feedback.hidden = true;
      return !problem;
    }
    input.addEventListener('change', selectFile);
    zone.addEventListener('dragenter', e => {
      if (!e.dataTransfer.types.includes('Files')) return;
      e.preventDefault();
      if (!active && ++dragDepth === 1) zone.classList.add('dragging');
    });
    zone.addEventListener('dragover', e => {
      if (!e.dataTransfer.types.includes('Files')) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = active ? 'none' : 'copy';
    });
    zone.addEventListener('dragleave', () => {
      dragDepth = Math.max(0, dragDepth - 1);
      if (!dragDepth) zone.classList.remove('dragging');
    });
    zone.addEventListener('drop', e => {
      if (!e.dataTransfer.types.includes('Files')) return;
      e.preventDefault();
      dragDepth = 0;
      zone.classList.remove('dragging');
      if (active) return;
      if (e.dataTransfer.files.length !== 1) {
        input.value = '';
        selectFile();
        show(label('Choose one ZIP at a time.', 'Wybierz po jednym archiwum ZIP.'));
        return;
      }
      try {
        input.files = e.dataTransfer.files;
        selectFile();
      } catch {
        show(label('Click to choose the ZIP file.', 'Kliknij, aby wybrać plik ZIP.'));
      }
    });

    function resetChallenge(challenge) {
      if (challenge && form.elements.nonce) {
        form.elements.nonce.value = challenge.nonce;
        form.elements.code.value = '';
        form.querySelector('.package-code img').src = challenge.image;
      } else {
        const api = {turnstile:window.turnstile, hcaptcha:window.hcaptcha, recaptcha:window.grecaptcha}[form.dataset.provider];
        if (typeof api?.reset === 'function') api.reset();
      }
    }

    form.addEventListener('submit', event => {
      event.preventDefault();
      if (active || !selectFile() || !form.reportValidity()) return;
      const body = new FormData(form);
      active = true;
      input.disabled = button.disabled = true;
      progress.value = 0;
      percent.value = '0%';
      show(label('Uploading…', 'Wysyłanie…'), true);
      const xhr = new XMLHttpRequest();
      xhr.open('POST', form.action);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.responseType = 'json';
      xhr.upload.onprogress = e => {
        if (e.lengthComputable && e.total > 0) {
          progress.value = Math.floor(e.loaded * 100 / e.total);
          percent.value = progress.value + '%';
        } else {
          progress.removeAttribute('value');
          percent.value = '';
        }
      };
      xhr.upload.onload = () => show(label('Transfer complete. Waiting for the server…', 'Przesłano plik. Oczekiwanie na odpowiedź serwera…'));
      xhr.onload = () => {
        const reply = xhr.response;
        if (xhr.status === 202 && reply?.location) {
          window.location.assign(reply.location);
          return;
        }
        active = input.disabled = button.disabled = false;
        resetChallenge(reply?.challenge);
        const generic = xhr.status === 413 ? limitText : label('The server could not confirm submission. Refresh the form before trying again.', 'Serwer nie potwierdził przyjęcia paczki. Odśwież formularz przed ponowną próbą.');
        show(reply?.error || generic);
      };
      xhr.onerror = () => {
        active = input.disabled = button.disabled = false;
        show(label('Connection lost. Refresh the form before trying again.', 'Utracono połączenie. Odśwież formularz przed ponowną próbą.'));
      };
      xhr.send(body);
    });
  }

  const card = document.querySelector('[data-receipt]');
  if (!card || card.dataset.state !== 'waiting' || !window.fetch) return;
  let attempts = 0;
  async function checkReceipt() {
    if (document.hidden) {
      setTimeout(checkReceipt, 12000);
      return;
    }
    try {
      const reply = await fetch(card.dataset.receipt, {headers:{Accept:'application/json'}, cache:'no-store'});
      if (reply.status === 404) return;
      if (reply.ok) {
        const result = await reply.json();
        if (result.status !== 'waiting') {
          card.dataset.state = result.status;
          card.querySelector('[data-label]').textContent = result.label;
          card.querySelector('[data-message]').textContent = result.message;
          return;
        }
      }
    } catch { /* The same-session status link remains usable after a network interruption. */ }
    if (++attempts < 35) setTimeout(checkReceipt, Math.min(12000, 2000 * (attempts + 1)));
  }
  setTimeout(checkReceipt, 2000);
})();
