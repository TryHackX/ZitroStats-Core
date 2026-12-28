// The line under the viewer about demos that are missing or on their way (replay.js updateWorldNotice), and the review's note
// of a server demo on its way (website/lib/run_review.php run_demo_note, data-demo-wait), which goes once the viewer has the
// run's demo. The parts are taken as tests/website/replay_script_retry.cjs takes them.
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
const timers = [];
const context = {
  window: {}, document,
  setTimeout(call, ms) { timers.push({ call, ms }); return timers.length; },
  clearTimeout(id) { if (timers[id - 1]) timers[id - 1].call = null; }
};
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

test('one clock asks again, however often the line is made', () => {
  timers.length = 0;
  const waiting = { meta: { run: 1, worldDemo: '/1', waitingForDemo: true } };
  const v = viewer([waiting]);
  v.updateWorldNotice();
  v.updateWorldNotice();
  assert.deepEqual(timers.map((t) => t.ms), [20000]);
  // a second run that turned out to wait meanwhile is asked for with the first
  v.tracks.push({ meta: { run: 2, worldDemo: '/2', waitingForDemo: true } });
  v.updateWorldNotice();
  assert.equal(timers.length, 1);
  const again = [];
  v.joinWorld = (track) => again.push(track.meta.run);
  timers[0].call();
  assert.deepEqual(again, [1, 2]);
  v.updateWorldNotice();
  assert.deepEqual(timers.map((t) => t.ms), [20000, 40000], 'then twice as long');
});

test('a demo stopped with the page is asked for again, and its late end changes nothing', async () => {
  const track = { meta: { run: 7, worldDemo: '/7' } };
  const v = viewer([track]);
  const ends = [];
  v.loads = { abort() {} };
  v.prepare = v.invalidate = () => {};
  v.loadRunWorld = () => new Promise((resolve) => ends.push(resolve));
  const settled = () => new Promise((resolve) => setImmediate(resolve));
  v.joinWorld(track);
  v.stopLoads();
  v.joinWorld(track);
  ends[0](null);
  await settled();
  v.joinWorld(track);
  assert.equal(ends.length, 2, 'the second question is still open');
  ends[1]({ runner: 1 });
  await settled();
  assert.deepEqual(track.world, { runner: 1 });
});

test('a line taken away comes back when a demo is missing again', () => {
  const track = { meta: { run: 5 } };
  const v = viewer([track]);
  v.updateWorldNotice();
  const first = v.worldNotice;
  track.world = { runner: 1 };
  v.updateWorldNotice();
  assert.ok(first.removed && v.worldNotice === null);
  v.tracks = [{ meta: { run: 6 } }];
  v.updateWorldNotice();
  assert.ok(v.worldNotice !== first && v.box.placed === v.worldNotice && /#6/.test(v.worldNotice.textContent));
});

test('a message goes by itself, but not the one that came after it', () => {
  timers.length = 0;
  const v = viewer([]);
  v.msg = { style: {} };
  v.say('no map', 5000);
  v.say('failed');
  assert.equal(timers[0].call, null);
  assert.equal(v.msg.textContent, 'failed');
  v.say('no map', 5000);
  timers[1].call();
  assert.deepEqual([v.msg.textContent, v.msg.style.display], ['', 'none']);
});
