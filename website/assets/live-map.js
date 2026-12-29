// the last item (Array.prototype.at is missing before Safari 15.4)
const lastOf=a=>a[a.length-1];

// The same 60 Hz frames consumed by a run replay. No raw game traffic reaches this module.
function framesOf(packet) {
  const bytes = Uint8Array.from(atob(packet), c=>c.charCodeAt(0));
  if (bytes.length % 19 || bytes.length > 1140) return [];
  const d=new DataView(bytes.buffer), frames=[];
  for (let i=0;i<bytes.length;i+=19) {
    const t=d.getInt32(i,true), x=d.getFloat32(i+4,true), y=d.getFloat32(i+8,true);
    if (!Number.isFinite(x) || !Number.isFinite(y) || (frames.length && lastOf(frames)[0]+1!==t)) return [];
    frames.push([t,x,y,d.getUint16(i+12,true),d.getInt16(i+14,true),d.getInt16(i+16,true),d.getUint8(i+18)]);
  }
  return frames;
}

// The public chat of the server ([MySQL] WebLiveChat): lines are added once by their number, as text
// only (never HTML), the newest at the bottom; the panel stays hidden while the server sends no chat.
// Only the lines not shown yet are added, so the live region reads out each new line once; the
// lines of another map (or of a server that counts from the start again) come in without being read.
// a message written only for the website comes with its id instead of a number (and "site"); a message of the
// website the game said names the job it came from (wid: the form sees it arrive, assets/app.js)
function chatView(panel) {
  const box=panel.querySelector('[data-live-chat]'), list=box && box.querySelector('ol');
  // for the moderation: the form of the buttons that take a line off the website (lib/server_live.php live_chat_form)
  const form=list && list.closest('.chat-hide-form');
  let shownMap=null, lastGame=-Infinity, quiet=0;
  const shown=new Set();
  // the layout knows when the chat shows (style.css: "only the chat" without :has(), which Safari 15.0-15.3 and
  // Firefox ESR 115 lack)
  const layout=box && box.closest('.motion-layout');
  const showing=on=>{ box.hidden=!on; if (layout) layout.classList.toggle('has-chat',on); };
  const keyOf=l=>Number.isInteger(l.n) ? 'g'+l.n : Number.isInteger(l.id) ? 'w'+l.id : '';
  // the time of a line and its day, in the time zone of the site as everywhere on it (the visitor's own when the
  // browser does not know that zone)
  const format=options=>{
    const make=timeZone=>new Intl.DateTimeFormat(document.documentElement.lang || undefined,{...options,timeZone});
    try { return make(panel.dataset.chatZone || undefined); } catch { return make(undefined); }
  };
  const dayOf=format({weekday:'long',day:'numeric',month:'long',year:'numeric'});
  const hourOf=format({hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'});
  // the lines stay over the maps, so one may be some days old: the day stands over the first line of it. One that stands
  // there already is left alone, so it is not read out again
  function days() {
    let day='', head=null;   // the day of the lines above; a day with no line under it yet
    for (const li of [...list.children]) {
      if (li.classList.contains('chat-day')) { if (head) head.remove(); head=li; continue; }
      const own=li.dataset.day || day;
      if (own!==day && !(head && head.textContent===own)) {
        const next=document.createElement('li');
        next.className='chat-day'; next.textContent=own;
        list.insertBefore(next,li);
      }
      if (head && (own===day || head.textContent!==own)) head.remove();
      day=own; head=null;
    }
    if (head) head.remove();
  }
  function line(l) {
    const li=document.createElement('li'), who=document.createElement('span'), what=document.createElement('span');
    li.dataset.key=keyOf(l);
    if (typeof l.wid==='string' && /^[0-9a-f]{8}$/.test(l.wid)) li.dataset.wid=l.wid;
    who.className='who';
    // the name leads to the profile of the account that wrote it (lib/server_live.php live_chat_people)
    if (Number.isInteger(l.pid) && l.pid>0) {
      const link=document.createElement('a'), to=new URL(panel.dataset.profileUrl,location.href);
      to.searchParams.set('id',l.pid);
      link.href=to.href; link.textContent=l.name; who.append(link);
    } else who.textContent=l.name;
    // a line written on the website (lib/webchat.php): its badge before the name
    if (l.web) { const b=document.createElement('span'); b.className='badge info chat-web'; b.textContent=panel.dataset.chatWeb||'WWW'; li.classList.add('from-web'); who.prepend(b,' '); }
    if (l.spec) { const s=document.createElement('small'); s.className='dim'; s.textContent=' ('+panel.dataset.chatSpec+')'; who.append(s); }
    if (l.site) { const s=document.createElement('small'); s.className='dim'; s.textContent=' ('+panel.dataset.chatSite+')'; who.append(s); li.classList.add('web-only'); }
    what.className='what'; what.textContent=l.text;
    if (l.t) {
      const at=new Date(l.t*1000), time=document.createElement('time');
      li.dataset.day=dayOf.format(at);
      time.dateTime=at.toISOString(); time.textContent=hourOf.format(at); time.title=li.dataset.day+', '+time.textContent;
      li.append(time,' ');
    }
    li.append(who,' ',what);
    if (form) {
      const b=document.createElement('button');
      b.className='chat-hide'; b.name='line'; b.value=Number.isInteger(l.n) ? 'g'+l.n+'.'+l.t : 'w'+l.id;
      b.title=form.dataset.remove; b.setAttribute('aria-label',form.dataset.remove+': '+l.name);
      b.innerHTML='<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
      li.append(' ',b);
    }
    return li;
  }
  return function show(lines, mapName) {
    if (!box) return;
    if (!Array.isArray(lines)) { showing(false); list.replaceChildren(); shown.clear(); shownMap=null; lastGame=-Infinity; return; }
    showing(true);
    const fresh=lines.filter(l=>l && keyOf(l) && typeof l.name==='string' && typeof l.text==='string');
    const newestGame=fresh.reduce((n,l)=>Number.isInteger(l.n) ? Math.max(n,l.n) : n,-Infinity);
    const stick=list.scrollHeight-list.scrollTop-list.clientHeight<24;
    if (mapName!==shownMap || newestGame<lastGame) {
      list.setAttribute('aria-live','off');
      clearTimeout(quiet);
      quiet=setTimeout(()=>list.setAttribute('aria-live','polite'),1000);
      list.replaceChildren(...fresh.map(line));
      shown.clear();
      for (const l of fresh) shown.add(keyOf(l));
      shownMap=mapName; lastGame=newestGame;
    } else {
      let added=0;
      // the answer has every line there is: one that is not in it is too old or was taken off the website
      const there=new Set(fresh.map(keyOf));
      for (const li of [...list.children]) if (li.dataset.key && !there.has(li.dataset.key)) { shown.delete(li.dataset.key); li.remove(); }
      for (const l of fresh) {
        const key=keyOf(l);
        if (shown.has(key)) continue;
        if (!added) list.querySelector('.live-chat-empty')?.remove();
        list.append(line(l)); shown.add(key); added++;
      }
      lastGame=Math.max(lastGame,newestGame);
      // a folded chat counts them (chatLayout)
      if (added) box.dispatchEvent(new CustomEvent('zs-chat-new',{detail:added}));
    }
    days();
    if (!list.children.length) {
      const empty=document.createElement('li');
      empty.className='live-chat-empty dim'; empty.textContent=panel.dataset.chatEmpty; list.append(empty);
    }
    if (stick) list.scrollTop=list.scrollHeight;
  };
}

// the chat beside the live map: its width from the handle between them (dragged, the arrow keys on it; a double
// click gives back the width of the page) and the button that folds it to a strip, which counts the lines that come
// while it is folded. Both are kept in the browser. In the narrow layout (the chat under the map) the handle is hidden.
function chatLayout(panel) {
  const layout=panel.querySelector('.motion-layout'), box=layout && layout.querySelector('[data-live-chat]');
  const grip=layout && layout.querySelector('.live-chat-resizer'), fold=box && box.querySelector('.live-chat-fold');
  // only the chat (the map hidden)
  const only=box && box.querySelector('.live-chat-only');
  if (!layout || !box || !grip || !fold || layout.dataset.chatLayout) return;
  layout.dataset.chatLayout='1';
  const icon=fold.querySelector('.fa-solid'), badge=fold.querySelector('.live-chat-unread');
  const keep=(key,value)=>{ try { if (value===null) localStorage.removeItem(key); else localStorage.setItem(key,value); } catch (e) { /* not kept (private mode) */ } };
  const kept=key=>{ try { return localStorage.getItem(key); } catch (e) { return null; } };
  let want=0, unread=0;
  // from 14rem to 60% of the layout: the map keeps the most of it
  function bounds() {
    const lo=14*(parseFloat(getComputedStyle(document.documentElement).fontSize) || 16);
    return [Math.round(lo), Math.round(Math.max(lo, layout.clientWidth*0.6))];
  }
  function apply() {
    if (!want) { layout.style.removeProperty('--chat-w'); grip.removeAttribute('aria-valuenow'); return; }
    const [lo,hi]=bounds(), w=Math.round(Math.min(hi,Math.max(lo,want)));
    layout.style.setProperty('--chat-w',w+'px');
    grip.setAttribute('aria-valuemin',String(lo));
    grip.setAttribute('aria-valuemax',String(hi));
    grip.setAttribute('aria-valuenow',String(w));
  }
  function setWidth(px,save) {
    const [lo,hi]=bounds();
    want=Math.round(Math.min(hi,Math.max(lo,px)));
    apply();
    if (save) keep('zs-live-chat-width',String(want));
  }
  want=parseInt(kept('zs-live-chat-width') || '',10) || 0;
  apply();
  grip.addEventListener('pointerdown',e=>{
    if (e.button!==0) return;
    e.preventDefault();
    grip.setPointerCapture(e.pointerId);
    layout.classList.add('chat-resizing');
    const right=layout.getBoundingClientRect().right;
    const move=ev=>setWidth(right-ev.clientX-grip.offsetWidth/2,false);
    const stop=()=>{
      grip.removeEventListener('pointermove',move);
      grip.removeEventListener('pointerup',stop);
      grip.removeEventListener('pointercancel',stop);
      layout.classList.remove('chat-resizing');
      if (want) keep('zs-live-chat-width',String(want));
    };
    grip.addEventListener('pointermove',move);
    grip.addEventListener('pointerup',stop);
    grip.addEventListener('pointercancel',stop);
  });
  grip.addEventListener('keydown',e=>{
    const step=e.shiftKey ? 64 : 16, now=box.getBoundingClientRect().width, [lo,hi]=bounds();
    const to={ArrowLeft:now+step, ArrowRight:now-step, Home:lo, End:hi}[e.key];
    if (to===undefined) return;
    e.preventDefault();
    setWidth(to,true);
  });
  grip.addEventListener('dblclick',()=>{ want=0; apply(); keep('zs-live-chat-width',null); });
  // a narrower window keeps the chat within its bounds; a wider one gives back the width that was chosen
  if ('ResizeObserver' in window) new ResizeObserver(()=>{ if (want) apply(); }).observe(layout);
  function setOnly(on,save) {
    if (!only) return;
    layout.classList.toggle('chat-only',on);
    only.setAttribute('aria-pressed',on ? 'true' : 'false');
    // the opposite of a folded chat: one ends the other
    if (on && layout.classList.contains('chat-folded')) setFolded(false,save);
    if (save) keep('zs-live-chat-only',on ? '1' : null);
  }
  function setFolded(on,save) {
    if (on && layout.classList.contains('chat-only')) setOnly(false,save);
    layout.classList.toggle('chat-folded',on);
    const label=on ? panel.dataset.chatShow : panel.dataset.chatHide;
    fold.setAttribute('aria-expanded',on ? 'false' : 'true');
    if (label) { fold.setAttribute('aria-label',label); fold.title=label; }
    if (icon) icon.className='fa-solid '+(on ? 'fa-comments' : 'fa-angles-right');
    if (!on) { unread=0; if (badge) badge.hidden=true; }
    if (save) keep('zs-live-chat-folded',on ? '1' : null);
  }
  setFolded(kept('zs-live-chat-folded')==='1',false);
  fold.addEventListener('click',()=>setFolded(!layout.classList.contains('chat-folded'),true));
  setOnly(kept('zs-live-chat-only')==='1',false);
  if (only) only.addEventListener('click',()=>setOnly(!layout.classList.contains('chat-only'),true));
  box.addEventListener('zs-chat-new',e=>{
    if (!layout.classList.contains('chat-folded') || !badge) return;
    unread+=e.detail || 0;
    badge.textContent=unread>99 ? '99+' : String(unread);
    badge.hidden=false;
  });
}

export function startLive(v) {
  const panel=v.box.closest('.motion-view'), select=panel.querySelector('select'), title=panel.querySelector('[data-map-name]');
  const status=panel.querySelector('.live-state') || panel.querySelector('[role=status]'), showChat=chatView(panel);
  chatLayout(panel);
  const tools=panel.querySelector('[data-live-tools]');
  let toolsFor='';
  const roster=panel.querySelector('.live-profiles'), profiles=new Map();
  let wanted=Number(panel.dataset.player) || -1, focused=0, map=null, timer=0, expiry=0, pending=false, deadline=0;
  const cache=new Map();
  const projectiles=new Map();
  const objectSlots=new Map();
  let objectTick=-1;
  let world={offset:0,kits:[],shots:[]};
  const palette=['#62d4fc','#eab454','#99d87f','#e5a3d2','#b49aff','#f4877b','#5edabb','#ffcf47'];
  function clear() {
    projectiles.clear(); objectSlots.clear(); objectTick=-1; world={offset:0,kits:[],shots:[]};
    v.shots=[]; v.booms=[]; v.activeWorld=null;
    cache.clear(); v.tracks=[]; v.t=v.len=0; focused=0; v.follow=false; v.invalidate();
    while(select.options.length>1) select.remove(1);
  }
  function say(s) { if(status.textContent!==s) status.textContent=s; }
  function showMap(name) {
    if(title.textContent===name) return;
    title.textContent=name;
    showTools(name);
    if(!name) { title.removeAttribute('href'); return; }
    const url=new URL(panel.dataset.mapUrl,document.baseURI);
    url.searchParams.set('map',name); title.href=url.href;
  }
  // the heart and the stars of the map being played (p=maptools&only=live): the forms post as the map page's do
  function showTools(name) {
    if (!tools || !panel.dataset.toolsUrl || name===toolsFor) return;
    toolsFor=name; tools.replaceChildren();
    if (!name) return;
    const url=new URL(panel.dataset.toolsUrl,document.baseURI);
    url.searchParams.set('map',name);
    fetch(url,{headers:{Accept:'application/json'},credentials:'same-origin'}).then(r=>r.ok ? r.json() : null).then(j=>{
      if (!j || typeof j.html!=='string' || toolsFor!==name) return;
      const box=document.createElement('template');
      box.innerHTML=j.html;
      tools.replaceChildren(box.content);
      if (typeof window.setupRatings==='function') window.setupRatings(tools);
    }).catch(()=>{ /* the live map works without them */ });
  }
  function showProfiles(players) {
    const current=new Set();
    for(const [slot,{id,name}] of players.entries()) {
      if(!Number.isSafeInteger(id) || id<0 || !name) continue;
      const key=id || 'guest-'+slot;
      if(current.has(key)) continue;
      current.add(key);
      let label=profiles.get(key);
      if(!label) {
        label=document.createElement(id ? 'a' : 'span');
        if(id) {
          const url=new URL(panel.dataset.profileUrl,document.baseURI);
          url.searchParams.set('id',id); label.href=url.href;
        }
        const item=document.createElement('li'); item.append(label); roster.append(item);
        profiles.set(key,label);
      }
      if(label.textContent!==name) label.textContent=name;
    }
    for(const [id,a] of profiles) if(!current.has(id)) { a.parentElement.remove(); profiles.delete(id); }
    roster.hidden=!profiles.size;
  }
  let revision='';
  function stale() {
    if (!panel.classList.contains('live-waiting')) {
      revision=''; clear(); showChat(null,'');
      panel.classList.add('live-waiting');
      showMap(''); showProfiles([]); select.disabled=true;
    }
    say(panel.dataset.wait);
  }
  function syncFocus(force) {
    if (wanted===-1 && v.tracks.length) wanted=v.tracks[0].meta.num;
    const index=v.tracks.findIndex(tr=>tr.meta.num===wanted);
    const id=index<0 ? 0 : wanted;
    if (force || id!==focused) {
      v.fi=Math.max(index,0); v.setFollow(index>=0);
      if (index>=0) v.centerOn(v.tracks[index],v.t); else v.fit();
    } else v.fi=Math.max(index,0);
    focused=id; select.value=String(id);
  }
  v.box.addEventListener('click', event=>{
    if (event.target.closest('.rp-fit')) { wanted=0; focused=0; select.value='0'; }
    else if (event.target.closest('.rp-follow')) {
      // the button has switched following already: the list shows the player followed, or all
      const followed=v.follow && v.tracks[v.fi];
      wanted=focused=followed ? followed.meta.num : 0;
      select.value=String(wanted);
    }
  });
  select.addEventListener('change',()=>{ wanted=Number(select.value); syncFocus(true); v.invalidate(); });
  function changeMap(name) {
    clear(); const old=v.gl;
    if(old) old.gl.getExtension('WEBGL_lose_context')?.loseContext();
    map=name; v.bounds=null; v.layers=null; v.pms=null; v.gl=null; v.spawns=[];
    // the teleports and launch pads of the map (none: the API answers 404)
    if (panel.dataset.teles && v.loadTeles) { const tu=new URL(panel.dataset.teles,document.baseURI); tu.searchParams.set('map',name); v.loadTeles(tu.href); }
    const canvas=v.glCanvas.cloneNode(false); v.glCanvas.replaceWith(canvas); v.glCanvas=canvas;
    const scene=Object.create(v), geo=new URL(panel.dataset.geo,document.baseURI);
    geo.searchParams.set('map',name); scene.geoUrl=geo.href; scene.pmsUrl='';
    if(v.assets) { const pms=new URL(v.assets,document.baseURI);pms.searchParams.set('kind','pms');pms.searchParams.set('name',name);scene.pmsUrl=pms.href; }
    scene.invalidate=()=>v.invalidate();
    scene.loadMap().then(ok=>{
      if(v.glCanvas!==canvas) { scene.gl?.gl.getExtension('WEBGL_lose_context')?.loseContext(); return; }
      for(const field of ['gl','pms','layers','bounds','spawns']) v[field]=scene[field];
      v.shotsReady=false; world.booms=null;
      // The geometry can arrive after the first animation frames.
      if (v.pms && v.gostek.ready) for (const track of cache.values()) {
        track.carry = {};
        track.tl = v.gostek.timeline(track.frames,v.pms.startJet,track.carry);
      }
      if(!v.follow) v.fit();
      if(!ok) say(panel.dataset.noMap);
      v.W=0;v.resize();v.invalidate();
    }).catch(()=>{ if(v.glCanvas===canvas) say(panel.dataset.noMap); });
  }
  function fieldFrames(frames) {
    for (const [tick,items] of frames || []) {
      if (tick<=objectTick) continue;
      const seen=new Set();
      for (const [id,style,x,y] of items) {
        const prev=objectSlots.get(id);
        const reset=!prev || prev.style!==style || tick-prev.tick>18 || Math.hypot(x-prev.x,y-prev.y)>90;
        const slot=prev || {history:[]};
        const side=style===1 ? 12 : -10;
        let points;
        if (style<=3) {
          if (reset) {
            points=[x,y,x,y-24,x+side,y-24,x+side,y-12];
            slot.old=points.slice();
          } else {
            points=prev.points.slice();
            const atBase=v.spawns.some(s=>s[2]===(style===3?14:style+4) && Math.hypot(s[0]-x,s[1]-y)<28);
            const held=v.tracks.some(tr=>{ const f=lastOf(tr.frames); return f && (f[6]&16) && Math.hypot(f[1]-x,f[2]-y)<42; });
            for(let k=1;k<=tick-prev.tick;k++) {
              const u=k/(tick-prev.tick);
              points[0]=prev.x+(x-prev.x)*u; points[1]=prev.y+(y-prev.y)*u;
              for(let j=2;j<8;j++) {
                const pos=points[j];
                points[j]+=(pos-slot.old[j])*0.991+(j%2 ? 0.06 : 0);
                if(j===3 && (held || atBase)) points[j]-=14*0.06;
                slot.old[j]=pos;
              }
              for(const [a,b,len] of [[0,2,24],[2,4,10],[4,6,12],[6,0,Math.sqrt(244)]]) {
                const dx=points[b]-points[a],dy=points[b+1]-points[a+1],d=Math.hypot(dx,dy);
                if(!d) continue;
                const correction=(d-len)/d*(a && b ? 0.5 : 1);
                if(a) { points[a]+=dx*correction; points[a+1]+=dy*correction; }
                if(b) { points[b]-=dx*correction; points[b+1]-=dy*correction; }
              }
            }
          }
        } else if(style===27) points=[x,y,x+13.33,y+8,x-13.33,y+8,x-10,y];
        else if(style===23) points=[x,y,x-25,y+6,x+25,y+6,x,y+31];
        // objects/kit.po (5 x 4) as the game loads it: X -> -X/1.2, Z -> -Z, scale 2.15 (8.96 x 8.6),
        // its first particle on the reported place (checked against the game's file, see flag.po above)
        else points=[x,y,x-8.96,y,x-8.96,y-8.6,x,y-8.6];
        slot.history.push({tick,style,points,reset});
        Object.assign(slot,{tick,style,points,x,y}); objectSlots.set(id,slot); seen.add(id);
      }
      for(const [id,slot] of objectSlots) {
        if(!seen.has(id) && slot.style) { slot.history.push({tick,style:0}); slot.style=0; }
        while(slot.history.length>1 && slot.history[1].tick<tick-120) slot.history.shift();
        if(!slot.style && tick-slot.tick>120) objectSlots.delete(id);
      }
      objectTick=tick;
    }
    // Slot numbers can change object type, so filter at display time as well.
    world.field=Array.from(objectSlots.values(),s=>s.history);
    world.kits=world.field;
  }
  function accept(sample) {
    if (panel.classList.contains('live-waiting')) {
      panel.classList.remove('live-waiting');
      v.resize();
    }
    if(sample.map!==map) changeMap(sample.map);
    showMap(sample.map); showProfiles(sample.players);
    const next=[], addedShots=[], weapons=new Set();
    for (const p of sample.players) {
      if(!p.frames) continue;
      const frames=framesOf(p.frames); if(!frames.length) continue;
      let tr=cache.get(p.id);
      if(!tr || tr.len<frames[0][0]-1 || tr.len>lastOf(frames)[0] || tr.meta.label!==p.name) {
        tr={meta:{num:p.id,label:p.name,color:palette[(p.id-1)%palette.length],name:p.name},frames:[],tl:[],wpn:[],carry:{},len:-Infinity};
      }
      if (typeof p.colors==='string' && /^[0-9a-f]{18}$/i.test(p.colors)) {
        tr.meta.color='#'+p.colors.slice(0,6);
        tr.appearance={main:tr.meta.color,pants:'#'+p.colors.slice(6,12),skin:'#'+p.colors.slice(12,18),none:'#ffffff'};
      }
      tr.world=world;
      const loadout=p.weapons && Uint8Array.from(atob(p.weapons),c=>c.charCodeAt(0));
      if(loadout && loadout.length===3*frames.length) {
        for(let i=0;i<frames.length;i++) {
          const tick=frames[i][0]; if(tick<=tr.len) continue;
          const w=loadout[3*i], w2=loadout[3*i+1], ammo=loadout[3*i+2], last=lastOf(tr.wpn);
          if(!last || last.w!==w || last.w2!==w2 || last.ammo!==ammo) {
            tr.wpn.push({tick,w,w2,ammo}); weapons.add(w); weapons.add(w2);
          }
        }
        while(tr.wpn.length>1 && tr.wpn[1].tick<frames[0][0]-120) tr.wpn.shift();
      }
      if(p.shots) {
        const bytes=Uint8Array.from(atob(p.shots),c=>c.charCodeAt(0)), data=new DataView(bytes.buffer);
        for(let i=0;i+25<=bytes.length;i+=25) {
          const tick=data.getInt32(i,true), serial=data.getUint32(i+4,true);
          if(tick<lastOf(frames)[0]-60 || tick>lastOf(frames)[0]) continue;
          const key=p.id+'/'+tick+'/'+serial;
          if(projectiles.has(key)) continue;
          const [x,y,vx,vy]=[9,13,17,21].map(offset=>data.getFloat32(i+offset,true));
          if(![x,y,vx,vy].every(Number.isFinite) || Math.max(Math.abs(x),Math.abs(y))>1e6 || Math.hypot(vx,vy)>1000) continue;
          const shot={tick,num:p.id,w:data.getUint8(i+8),x,y,vx,vy};
          projectiles.set(key,shot); addedShots.push(shot);
        }
      }
      const add=frames.filter(f=>f[0]>tr.len);
      if(add.length) {
        if(v.gostek.ready) tr.tl.push(...v.gostek.timeline(add,v.pms?.startJet ?? Infinity,tr.carry));
        tr.frames.push(...add);tr.len=lastOf(tr.frames)[0]; tr.life=null;
        if(tr.frames.length>180) { const drop=tr.frames.length-180; tr.frames.splice(0,drop); tr.tl.splice(0,drop); }
      }
      cache.set(p.id,tr);next.push(tr);
    }
    const ids=new Set(next.map(tr=>tr.meta.num));
    for(const id of cache.keys()) if(!ids.has(id)) cache.delete(id);
    for(const opt of Array.from(select.options).slice(1)) if(!ids.has(Number(opt.value))) opt.remove();
    for(const tr of next) {
      const opt=Array.from(select.options).find(o=>Number(o.value)===tr.meta.num);
      if(!opt) select.add(new Option(tr.meta.label,String(tr.meta.num))); else if(opt.text!==tr.meta.label) opt.text=tr.meta.label;
    }
    v.tracks=next;
    fieldFrames(sample.objects);
    const edge=Math.max(0,...next.map(tr=>tr.len));
    let changed=addedShots.length>0;
    for(const [key,shot] of projectiles) {
      if(shot.tick<edge-480 || shot.tick>edge) { projectiles.delete(key); changed=true; }
    }
    if(changed) {
      world.shots=Array.from(projectiles.values()).sort((a,b)=>a.tick-b.tick);
      world.booms=null; v.booms=[]; v.shots=world.shots; v.shotsReady=false;
      for(const tr of next) tr.shots=world.shots.filter(s=>s.num===tr.meta.num).map(s=>s.tick);
      v.loadShotSprites(addedShots);
    }
    if (edge>v.len && world.shots.some(b=>b.w===50 && b.tick+180>=v.len)) {
      world.booms=null; v.shotsReady=false;
    }
    if(weapons.size) v.gostek.loadWeapons(Array.from(weapons)).then(()=>v.invalidate());
    if(v.t>edge || edge-v.t>65 || !v.len) v.t=Math.max(0,edge-30);
    v.len=edge; select.disabled=!next.length; syncFocus(false);
    say(next.length ? '' : sample.players.length ? panel.dataset.noPositions : panel.dataset.empty); v.invalidate();
  }
  async function poll() {
    if(pending || document.hidden) return;
    pending=true;const start=performance.now();
    try {
      const url=new URL(panel.dataset.source,document.baseURI);
      if (revision) url.searchParams.set('since',revision);
      // AbortSignal.timeout is missing before Safari 16; the limit holds until the body is read too (a reply that
      // stops after its headers would leave pending set for good)
      const abort=new AbortController(), limit=setTimeout(()=>abort.abort(),4000);
      let s;
      try {
        const r=await fetch(url,{cache:'no-store',signal:abort.signal});
        if(!r.ok) throw Error();
        s=await r.json();
      } finally { clearTimeout(limit); }
      const left=s.remaining*1000-(performance.now()-start);
      clearTimeout(expiry);
      if(!s.live || !(left>0)) stale();
      else {
        if (!s.unchanged) { accept(s); showChat(s.chat,s.map); revision=s.revision || ''; }
        deadline=performance.now()+left; expiry=setTimeout(stale,left); }
    } catch(e) { if(performance.now()>=deadline) stale(); }
    finally { pending=false; clearTimeout(timer); if(!document.hidden) timer=setTimeout(poll,v.tracks.length?250:900); }
  }
  document.addEventListener('visibilitychange',()=>{ clearTimeout(timer);if(!document.hidden){if(performance.now()>=deadline) stale();poll();} });
  v.ui();v.resize();v.say('');v.loop();stale();poll();
}
