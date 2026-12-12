// 7.8.1: the review's note of a server demo on its way (website/lib/run_review.php run_demo_note, data-demo-wait) goes
// once the viewer has loaded the run's demo, and stays while the demo is missing. replay.js updateWorldNotice, taken as
// tests/website/replay_script_retry.cjs takes its parts.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const notes = { 319: [{ hidden: false }, { hidden: false }], 320: [{ hidden: false }] };
const asked = [];
const document = {
  hidden: false,
  createElement(tag) {
    return { tag, attrs: {}, textContent: '', setAttribute(k, v) { this.attrs[k] = v; }, remove() { this.removed = true; } };
  },
  querySelectorAll(selector) {
    asked.push(selector);
    const m = /^\[data-demo-wait="(\d+)"\]$/.exec(selector);
    return m && notes[m[1]] ? notes[m[1]] : [];
  }
};
const source = readFileSync(join(__dirname, '../../website/assets/replay.js'), 'utf8').split('  var entryUrl =')[0];
const context = { window: {}, document };
vm.runInNewContext(source + 'Object.assign(window,{Viewer});})();', context);
const { Viewer } = context.window;

function viewer(tracks) {
  const v = Object.create(Viewer.prototype);
  v.tracks = tracks;
  v.worldNotice = null;
  v.box = { isConnected: true, after(node) { this.placed = node; } };
  v.L = { worldPending: 'pending', worldUnavailable: 'unavailable' };
  return v;
}

test('the note of a run goes once its demo is in the viewer', () => {
  viewer([{ meta: { run: 319 }, world: { runner: 1 } }]).updateWorldNotice();
  assert.ok(notes[319].every((n) => n.hidden), 'both notes of run 319 hidden');
  assert.equal(notes[320][0].hidden, false, 'the note of another run stays');
});

test('the note stays while the demo is missing; a track without a run asks for nothing', () => {
  asked.length = 0;
  const v = viewer([{ meta: { run: 320, waitingForDemo: false } }, { meta: {}, world: {} }]);
  v.updateWorldNotice();
  assert.equal(notes[320][0].hidden, false);
  assert.deepEqual(asked, [], 'no look for a run without its demo or for a track without a run');
  assert.ok(v.worldNotice && /#320/.test(v.worldNotice.textContent), 'the viewer still says the demo is missing');
});
