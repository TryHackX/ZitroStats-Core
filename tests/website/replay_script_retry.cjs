// 7.7.0: the scripts of the viewer (the demo reader sdm.js, the physics) are loaded once and shared; one whose load
// failed (the network away for a while) is fetched again by the next call (another demo file picked), while a script
// that loaded is never fetched twice. replay.js loadScript, taken as tests/website/replay_contacts.cjs takes its parts.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const created = [];
let failures = 0;     // how many of the next loads fail
const document = {
  createElement(tag) {
    const el = { tag, removed: false, remove() { this.removed = true; } };
    created.push(el);
    return el;
  },
  head: {
    appendChild(el) {
      const fail = failures > 0;
      if (fail) failures--;
      setImmediate(() => (fail ? el.onerror() : el.onload()));
    }
  }
};
const source = readFileSync(join(__dirname, '../../website/assets/replay.js'), 'utf8').split('  var entryUrl =')[0];
const context = { window: {}, document };
vm.runInNewContext(source + 'Object.assign(window,{loadScript});})();', context);
const { loadScript } = context.window;

test('a script that failed to load is fetched again by the next call; one that loaded is kept', async () => {
  failures = 1;
  const first = loadScript('/assets/sdm.js');
  assert.equal(loadScript('/assets/sdm.js'), first, 'the callers during one load share it');
  await assert.rejects(first);
  assert.equal(created.length, 1);
  assert.ok(created[0].removed, 'the failed script element is taken away');
  const second = loadScript('/assets/sdm.js');
  assert.notEqual(second, first, 'a new attempt after the failure');
  await second;
  assert.equal(created.length, 2, 'two requests in all');
  assert.equal(loadScript('/assets/sdm.js'), second, 'a loaded script is not fetched again');
  await loadScript('/assets/sdm.js');
  assert.equal(created.length, 2);
});

test('a caller that tries again as soon as it hears of the failure gets a new load', async () => {
  const before = created.length;
  failures = 1;
  // as Promise.all(libs.map(loadScript)) and openFile's await see it: the failure first, then the next try
  await Promise.all([loadScript('/assets/physics.js')]).then(() => assert.fail('the first load fails'),
    () => loadScript('/assets/physics.js'));
  assert.equal(created.length, before + 2);
  assert.equal(created[before + 1].removed, false);
});
