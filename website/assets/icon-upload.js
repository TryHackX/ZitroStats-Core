(() => {
  const form = document.querySelector('[data-icon-upload]');
  if (!form || !window.fflate) return;
  const submit = form.querySelector('button');
  const status = form.querySelector('[role=status]');
  const picker = form.querySelector('input[type=file]');
  // the field of the archive takes a dropped file as the music's field does (pages/music.php)
  const zone = form.querySelector('.dropzone');
  const named = zone && zone.querySelector('[data-file-name]');
  const blank = named ? named.textContent : '';
  const update = () => {
    submit.disabled = !picker.files.length;
    const file = picker.files[0];
    if (named) named.textContent = file ? file.name + ' · ' + (file.size / 1048576).toFixed(1) + ' MB' : blank;
  };
  picker.addEventListener('change', () => { update(); status.textContent = ''; });
  if (zone && window.DataTransfer) {
    zone.addEventListener('dragover', event => {
      if (!event.dataTransfer || ![...event.dataTransfer.types].includes('Files')) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = 'copy';
      zone.classList.add('over');
    });
    zone.addEventListener('dragleave', event => { if (!zone.contains(event.relatedTarget)) zone.classList.remove('over'); });
    zone.addEventListener('drop', event => {
      event.preventDefault();
      zone.classList.remove('over');
      const file = event.dataTransfer && event.dataTransfer.files[0];
      if (!file) return;
      const transfer = new DataTransfer();
      transfer.items.add(file);
      picker.files = transfer.files;
      picker.dispatchEvent(new Event('change'));
    });
  }
  update();

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    submit.disabled = true;
    status.textContent = form.dataset.loading;
    try {
      const archive = picker.files[0];
      if (!archive || archive.size > 128 * 1024 * 1024) throw Error();
      let entries = 0;
      const extracted = fflate.unzipSync(new Uint8Array(await archive.arrayBuffer()), {
        filter(entry) {
          if (!/(?:^|\/)webfonts\/fa-solid-900\.woff2$/i.test(entry.name)) return false;
          if (++entries !== 1 || entry.originalSize > 1048576 || entry.originalSize < 48) throw Error();
          return true;
        }
      });
      const [path, font] = Object.entries(extracted)[0] || [];
      if (!font || new DataView(font.buffer, font.byteOffset, font.byteLength).getUint32(0) !== 0x774f4632) throw Error();
      // Test decoding with the browser before replacing the working font.
      await new FontFace('ZitroIconPreview', font).load();
      const edition = /fontawesome[-_ ](free|pro)[-_ ](\d+\.\d+\.\d+)/i.exec(path) ||
                      /fontawesome[-_ ](free|pro)[-_ ](\d+\.\d+\.\d+)/i.exec(archive.name);
      const transfer = new DataTransfer();
      transfer.items.add(new File([font], 'fa-solid-900.woff2', {type:'font/woff2'}));
      const solid = form.querySelector('input[name=solid]');
      solid.files = transfer.files;
      if (edition) form.elements.label.value = (edition[1].toLowerCase() === 'pro' ? 'Pro ' : 'Free ') + edition[2];
      HTMLFormElement.prototype.submit.call(form);
    } catch {
      status.textContent = form.dataset.error;
    } finally { update(); }
  });
})();
