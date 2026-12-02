const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const assets = join(__dirname, '../../website/assets');
const source = readFileSync(join(assets, 'replay.js'), 'utf8').split('  var entryUrl =')[0];
const context = { window: {} };
vm.runInNewContext(source + 'Object.assign(window,{Viewer,chainExplosions,texturedThing});})();', context);
const { Viewer, chainExplosions, texturedThing } = context.window;

function viewer() {
  const v = Object.create(Viewer.prototype);
  v.activeWorld = { runner: 1 };
  v.tracks = [];
  return v;
}

test('frag owner grace, other player, spectators and unrelated replay tracks', () => {
  const v = viewer();
  const track = {world:v.activeWorld,meta:{},frames:[[0,0,9],[60,0,9]],len:60};
  track.frames = Array.from({length:61}, (_,tick)=>[tick,0,9,0,0,0,0]);
  v.tracks = [track];
  const contact = (age, owner=1) => v.fragBodyEntry({tick:0,num:owner},age,-12,0,24,0);
  assert.equal(contact(51),Infinity);
  assert.ok(contact(52)<1);
  assert.ok(contact(1,2)<1);
  track.meta.team=5;
  assert.equal(contact(52),Infinity);
  track.meta.team=1; track.world={};
  assert.equal(contact(52),Infinity);
});

test('later live samples can resolve a frag against a runner without a second throw', () => {
  const v=viewer();
  const b={x:0,y:0,vx:1,vy:0,tick:0,num:1,s:{t:180}};
  const contactTicks=[];
  v.fragBodyEntry=(_,tick)=>{ contactTicks.push(tick); return tick===56 ? 0.3 : Infinity; };
  v.prepareFrag(b,null,[],45);
  assert.equal(b.naturalBoom.cause,'timeout');
  v.prepareFrag(b,null,[],60);
  assert.deepEqual(contactTicks,Array.from({length:56},(_,i)=>i+1));
  assert.equal(b.naturalBoom.tick,56);
  v.prepareFrag(b,null,[],90);
  assert.equal(contactTicks.length,56);
});

test('same-tick cascade, strict radius, birth time, unaffected projectile and isolated fuses', () => {
  const shot=(tick,x,end,w=50)=>({tick,w,end,path:Array.from({length:(end-tick+1)*2},(_,i)=>i%2?0:x),boom:{tick:end,x,y:0}});
  const shots=[shot(0,0,25),shot(1,42,181),shot(2,88,182,7),shot(3,138,183),shot(4,90,184,52),shot(26,0,206)];
  chainExplosions(shots);
  assert.deepEqual(shots.map(b=>b.end),[25,25,25,183,184,206]);
  assert.equal(shots[2].boom.cause,'chain');
});

test('the flag uses the game triangles including on a folded, leaning pole', () => {
  const tiles=[];
  let m,poly;
  const ctx={save(){},restore(){},transform(...args){m=args;},beginPath(){poly=[];},
    moveTo(u,v){poly.push([m[4]+m[0]*u+m[2]*v,m[5]+m[1]*u+m[3]*v]);},
    lineTo(u,v){this.moveTo(u,v);},closePath(){},clip(){},drawImage(){tiles.push(poly);}};
  texturedThing(ctx,{},[0,20,12,2,8,10,13,21],true);
  assert.deepEqual(tiles,[[[12,2],[6,11],[13,21]],[[12,2],[13,21],[8,10]]]);
});
