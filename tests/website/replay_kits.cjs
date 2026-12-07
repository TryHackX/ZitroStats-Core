const {test} = require('node:test');
const assert = require('node:assert/strict');
const {kitAt} = require('../../website/assets/sdm.js');

test('a released flag carries its recorded momentum until the next snapshot or pickup', () => {
  const world = {kitPolyAt:()=>-1};
  const points=[0,24,0,0,10,0,10,12];
  const previous=points.map((v,i)=>i%2 ? v+2 : v-5);
  const track=[{tick:12,style:2,holder:0,points,previous},
               {tick:60,style:2,holder:3,points,reset:true}];
  const sample=t=>kitAt(track,t,world).points.slice();
  const early=sample(14), later=sample(22);
  assert.ok(early[0]>9 && later[0]>early[0] && early[1]<points[1]);
  assert.deepEqual(sample(14),early);
  assert.deepEqual(sample(12),points);
  assert.equal(kitAt(track,60,world).holder,3);
});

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
