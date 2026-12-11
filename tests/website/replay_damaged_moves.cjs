// 7.7.0: a damaged soldier's move in a demo (a place or a speed no soldier has: NaN, Infinity, far off any map, faster
// than a shot) is no move for the viewer (sdm.js move/feed), and the physics' radius check takes a bounded number of
// steps whatever the speed it is handed (physics.js radiusCollision), so a damaged demo cannot hold the page.
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const test = require('node:test');
const demo = require('../../website/assets/sdm.js');
const physics = require('../../website/assets/physics.js');

const NUM = 3;
function floats(msg, at, values) {
  const dv = new DataView(msg.buffer);
  values.forEach((v, i) => dv.setFloat32(at + 4 * i, v, true));
}
// a move (0x15, 27 bytes): the place and the speed @4, the keys @20, the server's tick @23
function delta(x, y, vx, vy) {
  const msg = new Uint8Array(27);
  msg[0] = demo.ID.MOVE;
  msg[3] = NUM;
  floats(msg, 4, [x, y, vx, vy]);
  new DataView(msg.buffer).setUint32(23, 100, true);
  return demo.seal(msg);
}
// a full snapshot (0x03, 41 bytes): the place and the speed @4, the stance @21, the keys @22
function full(x, y, vx, vy) {
  const msg = new Uint8Array(41);
  msg[0] = demo.ID.SPRITE;
  msg[3] = NUM;
  floats(msg, 4, [x, y, vx, vy]);
  msg[21] = 1;
  floats(msg, 29, [100]);
  return demo.seal(msg);
}
// a major snapshot (0x29, 32 bytes): the place and the speed @4, the health @20, the stance @25, the keys @26
function major(x, y, vx, vy) {
  const msg = new Uint8Array(32);
  msg[0] = demo.ID.SPRITE_MAJOR;
  msg[3] = NUM;
  floats(msg, 4, [x, y, vx, vy, 100]);
  msg[25] = 1;
  return demo.seal(msg);
}

test('a move with a place or a speed no soldier has is no move', () => {
  for (const make of [delta, full, major]) {
    const good = demo.move(make(120.5, -40.25, 3.5, -1.25));
    assert.ok(good, make.name + ': an ordinary move is read');
    assert.deepEqual([good.x, good.y, good.vx, good.vy], [120.5, -40.25, 3.5, -1.25]);
    for (const bad of [[NaN, 0, 0, 0], [0, Infinity, 0, 0], [0, 0, -Infinity, 0], [0, 0, 0, NaN],
      [2e6, 0, 0, 0], [0, -2e6, 0, 0], [0, 0, 1e30, 0], [0, 0, 800, -800], [0, 0, 3.4e38, 3.4e38]]) {
      assert.equal(demo.move(make(...bad)), null, make.name + ' ' + bad.join(','));
    }
  }
  // the bounds themselves still count: a million pixels away, 1000 a tick
  assert.ok(demo.move(delta(-1e6, 1e6, 600, -800)));
});

test('the feed of the physics and the summary leave a damaged move out', () => {
  const items = [{ tick: 0, msg: full(10, 20, 1, 0) }, { tick: 5, msg: delta(Infinity, 20, 1, 0) },
    { tick: 6, msg: delta(10, 20, NaN, 0) }, { tick: 9, msg: delta(12, 20, 1, 0) }];
  const feed = demo.feed({ items, ticks: 20 }, NUM);
  assert.deepEqual(feed.map((m) => m.tick), [0, 9]);
  assert.ok(feed.every((m) => [m.x, m.y, m.vx, m.vy].every(Number.isFinite)));
  const counts = {};
  items.forEach((it) => { const mv = demo.move(it.msg); if (mv) counts[mv.num] = (counts[mv.num] || 0) + 1; });
  assert.deepEqual(counts, { [NUM]: 2 });
});

// a flat floor under the soldier (y grows downwards; the sides' perpendiculars point into the polygon, as a map's),
// in every sector, so the radius check has polygons to look at
function world() {
  const polys = [{ v: [{ x: -500, y: 40 }, { x: 500, y: 40 }, { x: 0, y: 400 }], t: 0,
    n: [[0, 1], [-0.584, -0.811], [0.584, -0.811]] }];
  const sectors = Array.from({ length: 25 }, () => [1]);
  return new physics.World({ secDiv: 200, secNum: 2, sectors, polys, startJet: 0 });
}

test('a speed no soldier has takes a bounded number of steps of the radius check', () => {
  for (const vx of [1e7, -3e5]) {
    const w = world(), sector = w.sector;
    let calls = 0;
    w.sector = function (x, y) { calls++; return sector.call(this, x, y); };
    const ticks = 3;
    const states = physics.simulate(w, {}, [{ tick: 0, kind: 'full', x: 0, y: 0, vx, vy: 0, keys: 0, stance: 1 }], ticks);
    assert.equal(states.length, ticks + 1);
    // a tick: the head (2), the body's sides (2), the legs (2), the corners (1) and at most 64 steps of the radius
    assert.ok(calls <= (ticks + 1) * (7 + 64), vx + ': ' + calls + ' sector lookups');
  }
});

test('NaN and Infinity handed straight to the physics end the simulation', () => {
  // in a process of its own with a time limit: a radius check without its bound never ends (Infinity steps), and
  // then this test fails instead of holding the others
  const code = 'const physics = require(' + JSON.stringify(require.resolve('../../website/assets/physics.js')) + ');\n' +
    world.toString() + '\n' +
    'for (const [vx, vy] of [[Infinity, 0], [0, -Infinity], [NaN, 0], [NaN, Infinity]]) {\n' +
    '  const states = physics.simulate(world(), {}, [{ tick: 0, kind: "full", x: 0, y: 0, vx, vy, keys: 0, stance: 1 }], 50);\n' +
    '  if (states.length !== 51) process.exit(2);\n' +
    '}\n';
  const run = spawnSync(process.execPath, ['-e', code], { timeout: 30000, encoding: 'utf8' });
  assert.equal(run.status, 0, 'the simulation ended: ' + (run.error ? run.error.code : run.stderr));
});

test('an ordinary soldier is simulated as before: it falls onto the floor and stays alive', () => {
  const states = physics.simulate(world(), {}, [{ tick: 0, kind: 'full', x: 0, y: 0, vx: 2, vy: 0, keys: 0, stance: 1 }], 120);
  const last = states[120];
  assert.equal(last.dead, false);
  assert.ok(Number.isFinite(last.x) && Number.isFinite(last.y));
  assert.ok(last.y > 0 && last.y < 60, 'on the floor: ' + last.y);
});
