const assert = require('node:assert/strict');
const { existsSync, readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const assets = join(__dirname, '../../website/assets');
const source = readFileSync(join(assets, 'replay.js'), 'utf8').split('  var entryUrl =')[0];
const context = { window: {ZsPhysics: require(join(assets, 'physics.js'))} };
vm.runInNewContext(source + 'Object.assign(window,{Viewer,chainExplosions,texturedThing,parsePms,fragFlight,chuteSpans});})();', context);
const { Viewer, chainExplosions, texturedThing, parsePms, fragFlight, chuteSpans } = context.window;

function viewer() {
  const v = Object.create(Viewer.prototype);
  v.activeWorld = { runner: 1 };
  v.tracks = [];
  return v;
}

const pural = join(__dirname, '../../../../maps/pe_vir_pural.pms');
test('run 228 frag follows the dedicated server into the bottom pocket', {skip:!existsSync(pural)}, () => {
  const bytes = readFileSync(pural);
  const map = parsePms(bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.length));
  const world = new context.window.ZsPhysics.World(map);
  const shot = {tick:1416, x:-208.3557586669922, y:1311.2093505859375,
    vx:1.2221876382827759, vy:3.737574338912964, s:{t:180}};
  const flight = fragFlight(shot, world, map.colliders, 1);
  // Sampled from Map.Bullets in Soldat dedicated 2.8.2 with the same map and throw.
  for (const [age,x,y] of [[100,-220.424255,1594.891113],[130,-210.589615,1707.693726],
    [150,-210.354584,1706.072632],[170,-207.958649,1705.623901]]) {
    assert.ok(Math.hypot(flight.path[2*age]-x,flight.path[2*age+1]-y)<0.001, 'age '+age);
  }
});

test('a jet tap during server spawn protection leaves the chute on the runner', () => {
  const frames = Array.from({length:360}, (_,t) => [t,0,t, t>=27 && t<=32 || t===120 ? 32 : 0,0,0,0]);
  const spans = chuteSpans(viewer(), {meta:{team:1},frames}, {spawns:[[0,0,1]],polys:[]});
  assert.equal(spans.length,1);
  assert.equal(spans[0].end,300); // release at 120, then 180 ticks of loose canopy
});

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
