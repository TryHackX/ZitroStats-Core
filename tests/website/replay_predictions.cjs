const assert = require('node:assert/strict');
const test = require('node:test');
const demo = require('../../website/assets/sdm.js');

const ghost = { num: 3, name: '[RP] runner', pants: 0xff00ffff };
test('a later team change applies at the recorded tick, including after a backward seek', () => {
  function join(tick, team, shirt) {
    const msg = new Uint8Array(61);
    msg[0] = demo.ID.NEW_PLAYER;
    msg[3] = 7;
    msg.set(Buffer.from('Runner'), 7);
    new DataView(msg.buffer).setUint32(31, shirt, true);
    msg[51] = team;
    return {tick, msg};
  }
  const history=demo.summary({items:[join(0,1,0xd20f05),join(90,2,0x050fd2)],ticks:120}).history[7];
  for (const [tick,team,shirt] of [[89,1,0xffd20f05],[90,2,0xff050fd2],[15,1,0xffd20f05]]) {
    const player=demo.playerAt(history,tick);
    assert.equal(player.team, team);
    assert.equal(player.shirt, shirt);
  }
});
function movement(tick, serverTick, keys) {
  const msg = new Uint8Array(27);
  msg[0] = demo.ID.MOVE;
  msg[3] = ghost.num;
  msg[20] = keys;
  new DataView(msg.buffer).setUint32(23, serverTick, true);
  return { tick, msg: demo.seal(msg), rec: -1, k: 0 };
}

test('a ghost joining after F8 starts is recognized from its join record', () => {
  const msg = new Uint8Array(61);
  msg[0] = demo.ID.NEW_PLAYER;
  msg[3] = ghost.num;
  msg.set(Buffer.from(ghost.name), 7);
  new DataView(msg.buffer).setUint32(35, 0x0000ffff, true);
  msg[51] = 1;
  const roster = demo.summary({ items: [{ tick: 5, msg }, movement(6, 8, 2)], ticks: 6 }).players;
  assert.equal(roster[0].team, 1);
  assert.equal(demo.isReplayBot(roster[0]), true);
});

test('a replay dummy retains each received control, including a one-tick tap', () => {
  const items = [];
  for (let t = 0; t < 24; t++) {
    items.push(movement(t, 500 + t, t === 9 ? 10 : 2), movement(t, 74, 2));
  }
  const recording = { ticks: 23, items };
  const omitted = demo.ghostPredictions(recording, ghost);
  assert.equal(omitted.size, 23);
  assert.equal(demo.feed(recording, 3, omitted).filter(m => m.tick === 9)[0].keys, 10);
  assert.equal(demo.feed(recording, 3).filter(m => m.tick === 9).length, 2);
  assert.equal(demo.ghostPredictions(recording, { ...ghost, name: 'runner' }), null);
  assert.equal(demo.ghostPredictions({ items: items.filter((_, i) => i % 2) }, ghost), null);

  const cut = demo.cut(recording, 3, 0, 23, omitted);
  assert.deepEqual(demo.feed(demo.parse(demo.write(cut)), 3), demo.feed(recording, 3, omitted));
});

test('local samples survive outages, clock ambiguity, and reuse of the slot', () => {
  const items = [movement(0, 100, 2)];
  for (let t = 1; t < 40; t++) items.push(movement(t, 77, 2));
  items.push(movement(40, 140, 2));
  assert.equal(demo.ghostPredictions({ items }, ghost), null);

  // The real server clock could itself pass through the repeated stamp.
  items.splice(0, items.length, movement(0, 69, 2));
  for (let t = 1; t <= 10; t++) items.push(movement(t, 77, 2));
  items.push(movement(11, 80, 2));
  assert.equal(demo.ghostPredictions({ items }, ghost), null);

  const join = new Uint8Array(61);
  join[0] = demo.ID.NEW_PLAYER;
  join[3] = ghost.num;
  join.set(Buffer.from('another player'), 7);
  items.push({ tick: 12, msg: join });
  assert.equal(demo.ghostPredictions({ items }, ghost), null);
});
