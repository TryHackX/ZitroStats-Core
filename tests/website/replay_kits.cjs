const {test} = require('node:test');
const assert = require('node:assert/strict');
const {kitAt} = require('../../website/assets/sdm.js');

test('a kit falls after the last packet, rests on geometry and rewinds deterministically', () => {
  const floor = {kitPolyAt:(x,y)=>y>=25 ? 0 : -1, closestPerp:(w,x,y)=>({x:0,y:1,d:y-25})};
  const points=[0,0,-5*2.15/1.2,0,-5*2.15/1.2,-4*2.15,0,-4*2.15];
  const track=[{tick:0,style:17,points,previous:points.slice()},{tick:460,style:0}];
  const falling=kitAt(track,10,floor).points.slice();
  assert.ok(falling[1]>2 && falling[1]<5);
  const landed=kitAt(track,350,floor).points.slice();
  const bottom=Math.max(landed[1],landed[3],landed[5],landed[7]);
  // Soldat sleeps after two contacts, including the small separating impulse.
  assert.ok(Math.abs(bottom-25)<1.5);
  assert.deepEqual(kitAt(track,410,floor).points,landed);
  assert.deepEqual(kitAt(track,10,floor).points,falling);
  assert.equal(kitAt(track,460,floor),null);
});
