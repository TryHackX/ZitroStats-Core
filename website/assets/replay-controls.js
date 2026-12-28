const replayShortcuts = new Set();
let preferredReplay = null;

function playWithSpace(event) {
  if (event.key !== ' ' || event.defaultPrevented || event.isComposing ||
      event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
  if (event.target.closest?.('input, select, textarea, button, a, summary, [contenteditable]:not([contenteditable="false"]), [role="button"], [role="slider"]')) return;
  const available = Array.from(replayShortcuts).filter(v => {
    if (!v.box.isConnected || !v.tracks.length) return false;
    if (document.fullscreenElement && !document.fullscreenElement.contains(v.canvas)) return false;
    const r = v.canvas.getBoundingClientRect();
    if (!(r.width > 0 && r.height > 0)) return false;
    const shown = Math.min(r.bottom, window.innerHeight) - Math.max(r.top, 0);
    return v === preferredReplay ? shown > 0 : shown >= r.height / 2;
  });
  const viewer = available.find(v => v.box.contains(event.target)) ||
    (available.includes(preferredReplay) ? preferredReplay : available[0]);
  if (!viewer) return;
  event.preventDefault();
  if (!event.repeat) { viewer.toggle(); viewer.invalidate(); }
}

export function bindReplayControls() {
  var self = this, c = this.canvas, pointers = new Map(), moved = false;
  function prefer() { preferredReplay = self; }
  if (!self.live) {
    replayShortcuts.add(self);
    document.addEventListener('keydown', playWithSpace);
    self.box.addEventListener('pointerdown', prefer);
    self.box.addEventListener('focusin', prefer);
  }
  function resize() {
    self.resize();
    if (self.fitted) self.fit();
    self.invalidate();
  }
  // the keys of time, on the map and on the time bar
  function timeKey(e, key) {
    var to = { ArrowRight: self.t + 60, ArrowLeft: self.t - 60, Home: 0, End: self.len }[key];
    if (to === undefined) return;
    self.t = Math.max(0, Math.min(self.len, to));
    e.preventDefault();
    self.invalidate();
  }
  // The handle of the time bar stays with the pointer that drags it (self.scrub, draw) and follows the replay again once it
  // is let go: anywhere on the page, so the window listens.
  var slider = self.slider;
  function scrubEnd() { self.scrub = false; }
  if (slider) {
    slider.addEventListener('pointerdown', function () { self.scrub = true; });
    slider.addEventListener('change', scrubEnd);
    slider.addEventListener('blur', scrubEnd);
    window.addEventListener('pointerup', scrubEnd);
    window.addEventListener('pointercancel', scrubEnd);
    slider.addEventListener('keydown', function (e) {
      if (e.altKey || e.ctrlKey || e.metaKey) return;
      if (e.key === ' ') {
        e.preventDefault();
        if (!e.repeat) { self.toggle(); self.invalidate(); }
      } else timeKey(e, { ArrowUp: 'ArrowRight', ArrowDown: 'ArrowLeft' }[e.key] || e.key);
    });
  }
  var observer = window.ResizeObserver ? new ResizeObserver(resize) : null;
  if (observer) {
    observer.observe(self.box);
    if (self.stage) observer.observe(self.stage);
    if (self.bar) observer.observe(self.bar);
  }
  function seekHash() {
    var match = self.moment && /^#tick=(\d+)$/.exec(location.hash);
    if (!match) return;
    self.t = Math.min(self.len, Number(match[1]));
    self.playing = false;
    self.playButton();
    self.announce();
    self.invalidate();
  }
  // the full screen ended: the dock's controls come back (their button shows only in the full screen)
  function fullChange() {
    var full = document.fullscreenElement || document.webkitFullscreenElement;
    if (!(full && full.contains(self.box)) && self.cleanView) self.cleanView(false);
    resize();
  }
  window.addEventListener('resize', resize);
  document.addEventListener('fullscreenchange', fullChange);
  window.addEventListener('hashchange', seekHash);
  this.unbind = function () {
    // a viewer that goes (another demo file opened) gives the page back and stops what plays along
    if (self.pseudoKey) self.pseudoFull(false);
    if (self.playing) { self.playing = false; self.announce(); }
    replayShortcuts.delete(self);
    self.box.removeEventListener('pointerdown', prefer);
    self.box.removeEventListener('focusin', prefer);
    if (preferredReplay === self) preferredReplay = null;
    if (!replayShortcuts.size) document.removeEventListener('keydown', playWithSpace);
    if (observer) observer.disconnect();
    window.removeEventListener('resize', resize);
    window.removeEventListener('pointerup', scrubEnd);
    window.removeEventListener('pointercancel', scrubEnd);
    window.removeEventListener('hashchange', seekHash);
    document.removeEventListener('fullscreenchange', fullChange);
    cancelAnimationFrame(self.frameRequest);
  };
  ['click', 'input', 'change'].forEach(function (event) {
    self.box.addEventListener(event, function () { self.invalidate(); });
  });
  seekHash();
  // the wheel zooms once the viewer was clicked (or with Ctrl): before that it scrolls the page
  c.addEventListener('wheel', function (e) {
    if (!e.ctrlKey && document.activeElement !== c && document.fullscreenElement !== self.fullTarget) return;
    e.preventDefault();
    var r = c.getBoundingClientRect();
    self.zoomAt(e.deltaY < 0 ? 1.15 : 1 / 1.15, e.clientX - r.left, e.clientY - r.top);
    self.invalidate();
  }, { passive: false });
  c.addEventListener('pointerdown', function (e) {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    if (pointers.size >= 2) return;
    if (!pointers.size) moved = false;
    else { moved = true; self.setFollow(false); }
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY, startX: e.clientX, startY: e.clientY });
    c.setPointerCapture(e.pointerId);
    c.classList.add('drag');
  });
  c.addEventListener('pointermove', function (e) {
    var point = pointers.get(e.pointerId);
    if (!point) return;
    var dx = e.clientX - point.x, dy = e.clientY - point.y;
    if (pointers.size === 2) {
      var other = Array.from(pointers.values()).find(function (p) { return p !== point; });
      var before = Math.hypot(point.x - other.x, point.y - other.y);
      var after = Math.hypot(e.clientX - other.x, e.clientY - other.y);
      var rect = c.getBoundingClientRect();
      if (before > 0 && after > 0) self.zoomAt(after / before, (point.x + other.x) / 2 - rect.left, (point.y + other.y) / 2 - rect.top);
      dx /= 2; dy /= 2;
    } else if (!moved && Math.abs(e.clientX - point.startX) + Math.abs(e.clientY - point.startY) > 3) {
      moved = true;
      self.setFollow(false);
    }
    point.x = e.clientX; point.y = e.clientY;
    if (moved) { self.fitted = false; self.cam.x -= dx / self.cam.z; self.cam.y -= dy / self.cam.z; self.invalidate(); }
  });
  function endPointer(e) {
    if (!pointers.delete(e.pointerId)) return;
    // in the editor of teleports a click on the map picks or lets go of an object, it does not play
    if (e.type === 'pointerup' && !moved && !pointers.size && !self.teleEditor) self.toggle();
    if (!pointers.size) c.classList.remove('drag');
    self.invalidate();
  }
  ['pointerup','pointercancel','lostpointercapture'].forEach(function (event) { c.addEventListener(event, endPointer); });
  c.addEventListener('dblclick', function () {
    if (self.teleEditor) return;
    self.setFollow(true);
    self.invalidate();
  });
  c.addEventListener('keydown', function (e) {
    if (e.altKey || e.ctrlKey || e.metaKey) return;
    // + and - zoom about the middle (the live map too); the time keys only on a replay
    var zoom = { '+': 1.3, '=': 1.3, '-': 1 / 1.3, '_': 1 / 1.3 }[e.key];
    if (zoom) { self.zoomAt(zoom, self.W / 2, self.H / 2); e.preventDefault(); self.invalidate(); return; }
    if (!self.live) timeKey(e, e.key);
  });
}
