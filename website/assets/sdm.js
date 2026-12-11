// ZitroStats website: Soldat 1.7.1 demos (.sdm), the server's (AutoRecord) and the game's (F8).
//
// The file: one byte (0), then records [u16 size][data]; a record of size 1 (no data) ends a tick, a record
// of size 0 is nothing; data that starts with 0xFF is zlib (the rest). The data of a record is one network
// message, or several of one kind one after another (the sprite and thing snapshots). A message: its id,
// a 16-bit check (djb2 over the id and the data: h = 5381, h = h * 33 + byte, the low 16 bits), its data.
//
// Read, written back, cut to one player and a stretch of ticks (the others taken out of the player list,
// their messages dropped), and its soldiers' moves for the viewer. In the browser window.ZsDemo, in Node
// module.exports.
(function (root) {
  'use strict';

  var ID = {
    SPRITE: 0x03, BULLET: 0x05, CHAT: 0x06, SKELETON: 0x07, THING: 0x09, THING_TAKEN: 0x0c, DEATH: 0x0d,
    PLAYERS: 0x10, NEW_PLAYER: 0x11, DISCONNECT: 0x13, MOVE: 0x15, WEAPONS: 0x19, HELMET: 0x1a, AIM: 0x1d,
    FLAG_INFO: 0x20, THING_MUST: 0x21, HEARTBEAT: 0x24, IDLE: 0x25, SPRITE_MAJOR: 0x29, CAMERA: 0x2b,
    VARS: 0x34, SYNC: 0x36, FORCE_POS: 0x3c, SPECIAL: 0x40
  };
  // the kinds sent several in one record, and the size of one
  var UNIT = { 0x03: 41, 0x05: 24, 0x07: 6, 0x09: 71, 0x15: 27, 0x21: 73, 0x29: 32 };
  // the kinds about one player: the byte of its number
  var PLAYER_BYTE = {
    0x03: 3, 0x07: 3, 0x0d: 3, 0x11: 3, 0x13: 3, 0x15: 3, 0x19: 3, 0x1a: 3, 0x1d: 3, 0x25: 3, 0x29: 3
  };
  var MAX_PLAYERS = 32;
  var MAX_PLAYBACK_BYTES = 256 * 1024 * 1024;
  // the player list (2150 bytes): the number of players, the names (24 bytes each, '0 ' an empty slot)
  var PL_COUNT = 20, PL_NAMES = 108, PL_NAME_LEN = 24, PL_SHIRT = 876, PL_PANTS = 1004, PL_SKIN = 1132,
    PL_HAIR = 1260, PL_JET = 1388, PL_TEAM = 1516, PL_POS = 1612;

  function check(m) {
    var h = 5381;
    h = (h * 33 + m[0]) & 0xffff;
    for (var i = 3; i < m.length; i++) h = (h * 33 + m[i]) & 0xffff;
    return h;
  }

  // a message with its check made right (after a change)
  function seal(m) {
    var h = check(m);
    m[1] = h & 255;
    m[2] = h >> 8;
    return m;
  }

  // the bytes of a file as a plain Uint8Array over the same memory (no copy): views of it (subarray) are the
  // records and the messages, and a copy of a message (slice) is a copy also when Node hands over a Buffer
  function bytesOf(buf) {
    if (buf instanceof Uint8Array && buf.constructor === Uint8Array) return buf;
    if (ArrayBuffer.isView(buf)) return new Uint8Array(buf.buffer, buf.byteOffset, buf.byteLength);
    return new Uint8Array(buf);
  }

  // Node's zlib (a browser unpacks the packed records itself first: parseAsync)
  function inflate(bytes) {
    if (typeof require === 'function') {
      var out = require('zlib').inflateSync(bytes);
      return new Uint8Array(out.buffer, out.byteOffset, out.length);
    }
    throw new Error('no zlib');
  }

  function abortError(signal) {
    if (signal.reason !== undefined) return signal.reason;
    var e = new Error('The operation was aborted');
    e.name = 'AbortError';
    return e;
  }

  function ignore() {}

  // in a browser: the packed records unpacked first (DecompressionStream), then parse(); signal (optional,
  // an AbortSignal) stops it, the promise then fails with the signal's reason
  async function parseAsync(buf, signal) {
    var u8 = bytesOf(buf);
    var dv = new DataView(u8.buffer, u8.byteOffset, u8.byteLength), pos = 1, done = {};
    var budget = MAX_PLAYBACK_BYTES - u8.length, stopped = false;
    if (budget < 0) throw new RangeError('Demo exceeds the browser playback limit');
    async function worker() {
      while (!stopped && pos + 2 <= u8.length) {
        if (signal && signal.aborted) { stopped = true; throw abortError(signal); }
        var size = dv.getUint16(pos, true);
        pos += 2;
        if (size <= 1) continue;
        var at = pos;
        pos += size;
        if (pos > u8.length || u8[at] !== 0xff) continue;
        // the packed bytes go to the stream as they are (no copy of them into a Blob first)
        var unpack = new DecompressionStream('deflate'), writer = unpack.writable.getWriter();
        writer.write(u8.subarray(at + 1, pos)).catch(ignore);
        writer.close().catch(ignore);
        var reader = unpack.readable.getReader(), chunks = [], length = 0;
        try {
          while (true) {
            var part = await reader.read();
            if (part.done) break;
            length += part.value.length;
            budget -= part.value.length;
            if (budget < 0 || length > 2 * 1024 * 1024 || stopped) {
              stopped = true;
              await reader.cancel();
              throw new RangeError('Demo exceeds the browser playback limit');
            }
            chunks.push(part.value);
          }
          // a record that comes out in one piece is that piece; only a longer one is joined
          if (chunks.length === 1) done[at] = chunks[0];
          else {
            var record = new Uint8Array(length), offset = 0;
            for (var chunk of chunks) { record.set(chunk, offset); offset += chunk.length; }
            done[at] = record;
          }
        } catch (error) {
          if (stopped) throw error;
          // Damaged individual records have historically been skipped during playback.
        } finally { reader.releaseLock(); }
      }
    }
    try {
      await Promise.all(Array.from({length: 8}, worker));
    } catch (error) {
      throw signal && signal.aborted ? abortError(signal) : error;
    }
    if (signal && signal.aborted) throw abortError(signal);
    return parse(u8, done);
  }

  // the records of a file and their messages: items [{tick, msg, rec, k}] in order (msg: one message, its id
  // first; rec: its record, k: its place in it), recs [{raw, packed, n}] (raw: the record as it is in the
  // file), the ticks; unpacked: the packed records already unpacked, by their place in the file.
  // A record's raw and its messages are views of the file's bytes (of the unpacked record's when packed), not
  // copies: nothing changes them in place (a cut changes a copy of a message).
  function parse(buf, unpacked) {
    var u8 = bytesOf(buf);
    var dv = new DataView(u8.buffer, u8.byteOffset, u8.byteLength);
    var pos = 1, tick = 0, items = [], recs = [];
    while (pos + 2 <= u8.length) {
      var size = dv.getUint16(pos, true);
      pos += 2;
      if (size === 1) { tick++; continue; }
      if (size === 0) continue;
      if (pos + size > u8.length) break;
      var raw = u8.subarray(pos, pos + size), data = raw, at = pos;
      pos += size;
      if (raw[0] === 0xff) {
        if (unpacked) {
          if (!unpacked[at]) continue;
          data = unpacked[at];
        } else {
          try { data = inflate(raw.subarray(1)); } catch (e) { continue; }
        }
      }
      var r = recs.length, rec = { raw: raw, packed: raw[0] === 0xff, n: 0 };
      recs.push(rec);
      var unit = UNIT[data[0]];
      if (unit && data.length > unit && data.length % unit === 0) {
        for (var o = 0; o < data.length; o += unit) {
          if (data[o] !== data[0]) { items.push({ tick: tick, msg: data.subarray(o), rec: r, k: rec.n++ }); break; }
          items.push({ tick: tick, msg: data.subarray(o, o + unit), rec: r, k: rec.n++ });
        }
      } else {
        items.push({ tick: tick, msg: data, rec: r, k: rec.n++ });
      }
    }
    // the head of the file: the 3 bytes every demo of the game and the server starts with (00 00 00; the
    // game reads them as the demo's version: anything else is "old demo version")
    var head = u8.length >= 3 && u8[1] === 0 && u8[2] === 0 ? u8.slice(0, 3) : new Uint8Array(3);
    return { head: head, items: items, recs: recs, ticks: tick };
  }

  // what is written: a record of the source the cut left whole goes as it was (packed as it was); a part of
  // one, a changed message or a new one is packed again when the source's was packed or it is long (the
  // game plays no long unpacked record: the server packs everything longer than a few hundred bytes)
  var PACK_OVER = 300;

  // the messages of items from..to-1 one after another
  function joined(items, from, to) {
    var n = 0, i;
    for (i = from; i < to; i++) n += items[i].msg.length;
    var out = new Uint8Array(n), p = 0;
    for (i = from; i < to; i++) { out.set(items[i].msg, p); p += items[i].msg.length; }
    return out;
  }

  function plan(demo) {
    var out = [], items = demo.items, recs = demo.recs || [], i = 0;
    while (i < items.length) {
      var it = items[i], src = it.rec >= 0 ? recs[it.rec] : null;
      if (src && !it.changed) {
        var j = i + 1;
        while (j < items.length && items[j].rec === it.rec && !items[j].changed && items[j].tick === it.tick &&
          items[j].k === items[j - 1].k + 1) j++;
        if (it.k === 0 && j - i === src.n) {
          out.push({ tick: it.tick, raw: src.raw });
        } else {
          var part = joined(items, i, j);
          out.push({ tick: it.tick, payload: part, pack: src.packed || part.length > PACK_OVER });
        }
        i = j;
        continue;
      }
      out.push({ tick: it.tick, payload: it.msg, pack: (src && src.packed) || it.msg.length > PACK_OVER });
      i++;
    }
    return out;
  }

  // the file of the records [{tick, bytes, packed}]: the head, then each tick's records and the end of the
  // tick; packed: bytes is zlib, written after the 0xFF of a packed record (no copy of it with the 0xFF first)
  function assemble(demo, list) {
    var head = demo.head instanceof Uint8Array && demo.head.length === 3 ? demo.head : new Uint8Array(3);
    var total = 3 + 2 * demo.ticks, i;
    for (i = 0; i < list.length; i++) total += 2 + list[i].bytes.length + (list[i].packed ? 1 : 0);
    var out = new Uint8Array(total), dv = new DataView(out.buffer), pos = 3, k = 0;
    out.set(head, 0);
    for (var t = 0; t <= demo.ticks; t++) {
      while (k < list.length && list[k].tick <= t) {
        var r = list[k++], b = r.bytes, size = b.length + (r.packed ? 1 : 0);
        dv.setUint16(pos, size, true);
        if (r.packed) out[pos + 2] = 0xff;
        out.set(b, pos + 2 + (r.packed ? 1 : 0));
        pos += 2 + size;
      }
      if (t < demo.ticks) {
        dv.setUint16(pos, 1, true);
        pos += 2;
      }
    }
    return out.subarray(0, pos);
  }

  // a file (Node, its zlib packs)
  function write(demo) {
    var zlib = typeof require === 'function' ? require('zlib') : null;
    return assemble(demo, plan(demo).map(function (p) {
      if (p.raw) return { tick: p.tick, bytes: p.raw };
      if (!p.pack) return { tick: p.tick, bytes: p.payload };
      if (!zlib) throw new Error('no zlib: writeAsync');
      return { tick: p.tick, bytes: zlib.deflateSync(p.payload), packed: true };
    }));
  }

  // a file in a browser (CompressionStream packs)
  function writeAsync(demo) {
    if (typeof CompressionStream === 'undefined') return Promise.resolve().then(function () { return write(demo); });
    return Promise.all(plan(demo).map(function (p) {
      if (p.raw) return { tick: p.tick, bytes: p.raw };
      if (!p.pack) return { tick: p.tick, bytes: p.payload };
      var cs = new CompressionStream('deflate');
      return new Response(new Blob([p.payload]).stream().pipeThrough(cs)).arrayBuffer().then(function (z) {
        return { tick: p.tick, bytes: new Uint8Array(z), packed: true };
      });
    })).then(function (list) { return assemble(demo, list); });
  }

  function f32(m, o) { return new DataView(m.buffer, m.byteOffset, m.byteLength).getFloat32(o, true); }
  function u16(m, o) { return m[o] | (m[o + 1] << 8); }
  function u32(m, o) { return (m[o] | (m[o + 1] << 8) | (m[o + 2] << 16)) + m[o + 3] * 16777216; }
  // The names and texts of a demo are in the game's ANSI code page: 1250 (Central Europe, as the map
  // files) unless the page names another (the viewer's data-codepage: ZsDemoCodepage), 65001 being
  // UTF-8. A map's name stays byte by byte: the map file is looked up by it.
  var decoders = {};
  function textDecoder() {
    var cp = +root.ZsDemoCodepage || 1250;
    if (!(cp in decoders)) {
      try { decoders[cp] = new TextDecoder(cp === 65001 ? 'utf-8' : 'windows-' + cp); } catch (e) { decoders[cp] = null; }
    }
    return decoders[cp];
  }
  function text(m, o, n, bytewise) {
    var end = o;
    while (end < o + n && end < m.length && m[end]) end++;
    var d = bytewise ? null : textDecoder();
    if (d) return d.decode(m.subarray(o, end));
    var s = '';
    for (var i = o; i < end; i++) s += String.fromCharCode(m[i]);
    return s;
  }

  // a soldier's move: where, how fast, the keys, its stance (1 stand, 2 crouch, 4 prone; snapshots only)
  function move(m) {
    var id = m[0];
    if (id === ID.MOVE && m.length >= 27) {
      return sane({ num: m[3], x: f32(m, 4), y: f32(m, 8), vx: f32(m, 12), vy: f32(m, 16), keys: u16(m, 20), stance: 0, tick: u32(m, 23), kind: 'delta' });
    }
    if (id === ID.SPRITE_MAJOR && m.length >= 32) {
      return sane({ num: m[3], x: f32(m, 4), y: f32(m, 8), vx: f32(m, 12), vy: f32(m, 16), health: f32(m, 20), stance: m[25], keys: u16(m, 26), tick: u32(m, 28), kind: 'major' });
    }
    if (id === ID.SPRITE && m.length >= 41) {
      return sane({ num: m[3], x: f32(m, 4), y: f32(m, 8), vx: f32(m, 12), vy: f32(m, 16), stance: m[21], keys: u16(m, 22), health: f32(m, 29), tick: u32(m, 37), kind: 'full' });
    }
    return null;
  }

  // a damaged move is none: its place and speed held to the bounds of the shots (bullets below), finite, within a
  // million pixels and at most 1000 a tick (the game's soldier goes at most 11 a side), so neither the physics nor
  // the drawing gets a place or a speed no soldier has
  function sane(mv) {
    return [mv.x, mv.y, mv.vx, mv.vy].every(Number.isFinite) && Math.max(Math.abs(mv.x), Math.abs(mv.y)) <= 1e6 &&
      Math.hypot(mv.vx, mv.vy) <= 1000 ? mv : null;
  }

  // the players of the list: [{num, name, team, shirt, pants, skin, hair, jet}] (colours 0xAARRGGBB)
  function players(m) {
    var out = [];
    if (!m || m[0] !== ID.PLAYERS || m.length < PL_POS + 8 * (MAX_PLAYERS + 1)) return out;
    var dv = new DataView(m.buffer, m.byteOffset, m.byteLength);
    for (var i = 0; i < MAX_PLAYERS; i++) {
      var o = PL_NAMES + i * PL_NAME_LEN;
      if (m[o] === 0x30 && m[o + 1] === 0x20) continue;
      out.push({
        num: i + 1, name: text(m, o, PL_NAME_LEN), team: m[PL_TEAM + i],
        shirt: dv.getUint32(PL_SHIRT + 4 * i, true), pants: dv.getUint32(PL_PANTS + 4 * i, true),
        skin: dv.getUint32(PL_SKIN + 4 * i, true), hair: dv.getUint32(PL_HAIR + 4 * i, true), jet: dv.getUint32(PL_JET + 4 * i, true),
        x: dv.getFloat32(PL_POS + 8 * (i + 1), true), y: dv.getFloat32(PL_POS + 8 * (i + 1) + 4, true)
      });
    }
    return out;
  }

  function mapName(m) { return m && m[0] === ID.PLAYERS ? text(m, 3, 16, true) : ''; }

  // The join record stores RGB colours. The roster uses opaque ARGB.
  function newPlayer(m) {
    if (!m || m[0] !== ID.NEW_PLAYER || m.length < 61) return null;
    return {
      num: m[3], name: text(m, 7, PL_NAME_LEN), team: m[51],
      shirt: (u32(m, 31) | 0xff000000) >>> 0, pants: (u32(m, 35) | 0xff000000) >>> 0,
      skin: (u32(m, 39) | 0xff000000) >>> 0, hair: u32(m,43), jet: u32(m,47)
    };
  }

  // a big or world text (the climb's clock): its kind, how long, where, the text
  function special(m) {
    if (!m || m[0] !== ID.SPECIAL || m.length < 25) return null;
    return { type: m[3], layer: m[4], delay: u32(m, 5), scale: f32(m, 9), color: u32(m, 13), x: f32(m, 17), y: f32(m, 21), text: text(m, 25, m.length - 25) };
  }

  // what the demo holds: the map, the players, and every player's moves by tick
  function summary(demo) {
    if (demo._summary) return demo._summary;
    var list = null, joined = {}, moves = {}, firstCamera = 0;
    var history={};
    function remember(p,tick) {
      if (!p || !p.name.trim() || isDemoPlayer(p) || p.num<1 || p.num>MAX_PLAYERS) return;
      var changes=history[p.num] || (history[p.num]=[]), last=changes[changes.length-1];
      if (last && ['team','name','shirt','pants','skin'].every(function (key) {return last[key]===p[key];})) return;
      changes.push(Object.assign({tick:tick},p));
      if (!joined[p.num]) joined[p.num]=p;
    }
    demo.items.forEach(function (it) {
      var m = it.msg, id = m[0];
      if (id === ID.CAMERA && m.length >= 4 && !firstCamera && m[3] > 0 && m[3] <= MAX_PLAYERS) firstCamera = m[3];
      else if (id === ID.PLAYERS) {
        if (!list) list=m;
        players(m).forEach(function (p) {remember(p,it.tick);});
      }
      else if (id === ID.NEW_PLAYER) {
        var np = newPlayer(m);
        remember(np,it.tick);
      } else {
        var mv = move(m);
        if (mv) (moves[mv.num] = moves[mv.num] || []).push(it.tick);
      }
    });
    var ps = players(list);
    Object.keys(joined).forEach(function (n) {
      if (!ps.some(function (p) { return p.num === +n; })) ps.push(joined[n]);
    });
    ps.forEach(function (p) {
      var t = moves[p.num] || [];
      p.moves = t.length;
      p.first = t.length ? t[0] : -1;
      p.last = t.length ? t[t.length - 1] : -1;
    });
    return demo._summary={ map: mapName(list), ticks: demo.ticks, players: ps, firstCamera: firstCamera, history:history };
  }

  function playerAt(history,tick) {
    if (!history) return null;
    var lo=0, hi=history.length;
    while (lo<hi) {
      var mid=(lo+hi)>>>1;
      if (history[mid].tick<=tick) lo=mid+1; else hi=mid;
    }
    return history[lo-1] || null;
  }

  function isDemoPlayer(np) { return !!np && np.name.replace(/\s+$/, '') === 'DEMO'; }
  function isReplayBot(p) {
    return !!p && /^\[(WR|RP|PB|RWR)\] /.test(p.name) &&
      (p.pants === 0xffff00ff || p.pants === 0xff00ffff);
  }

  // Spectator F8s can contain two movement streams for a replay dummy. The
  // client's predictions keep a frozen server tick while received snapshots
  // carry an advancing clock. Only omit predictions bracketed by received
  // movement. A human's own F8 can contain local-only inputs and stays intact.
  function ghostPredictions(demo, player) {
    if (!isReplayBot(player)) return null;
    var frozen = new Set(), seen = new Map(), windowStart = -64;
    for (var i = 0; i < demo.items.length; i++) {
      var it = demo.items[i], m = it.msg;
      if (m[3] !== player.num) continue;
      if (m[0] === ID.NEW_PLAYER || m[0] === ID.DISCONNECT || m[0] === ID.DEATH) {
        var joined = newPlayer(m);
        if (joined && (!isReplayBot(joined) || joined.name.trim() !== player.name.trim())) return null;
        continue;
      }
      var mv = move(m);
      if (!mv) continue;
      if (it.tick - windowStart >= 64) { seen.clear(); windowStart = it.tick; }
      if (!seen.has(mv.tick)) seen.set(mv.tick, it.tick);
      else if (it.tick - seen.get(mv.tick) >= 8) frozen.add(mv.tick);
    }
    if (!frozen.size) return null;
    var omitted = new Set(), pending = [], prevTick = -1, prevStamp = 0;
    for (var j = 0; j < demo.items.length; j++) {
      var item = demo.items[j], msg = item.msg;
      if (msg[3] !== player.num) continue;
      if (msg[0] === ID.NEW_PLAYER || msg[0] === ID.DISCONNECT || msg[0] === ID.DEATH) {
        pending.length = 0; prevTick = -1; continue;
      }
      var next = move(msg);
      if (!next) continue;
      var elapsed = item.tick - prevTick;
      if (frozen.has(next.tick)) {
        if (prevTick >= 0 && elapsed <= 30) pending.push({ it: item, stamp: next.tick });
        continue;
      }
      if (pending.length) {
        var advance = (next.tick - prevStamp) >>> 0;
        // Keep local evidence through a clock reset, outage or ambiguous timestamp.
        if (advance > 0 && elapsed <= 30 && Math.abs(advance - elapsed) <= 6) {
          for (var k = 0; k < pending.length; k++) {
            if (((pending[k].stamp - prevStamp) >>> 0) > advance) omitted.add(pending[k].it);
          }
        }
      }
      pending.length = 0; prevTick = item.tick; prevStamp = next.tick;
    }
    return omitted.size ? omitted : null;
  }
  function same(it, t) { return { tick: t, msg: it.msg, rec: it.rec, k: it.k }; }
  function changed(it, t, msg) { return { tick: t, msg: msg, rec: it.rec, k: it.k, changed: true }; }

  // the demo of one player from tick `from` to tick `to`: the records of the stretch with the others' messages
  // dropped (the player list with only the player, the things others hold let go), the camera on the player;
  // a stretch from later in the demo starts with the state of the game then (the list, the recorder, the
  // things, the server's settings, its clock, the player's last state), in the order of a first tick
  function cut(demo, num, from, to, omittedMoves) {
    from = Math.max(0, from | 0);
    to = Math.min(demo.ticks, to === undefined ? demo.ticks : to | 0);
    var keep = [], pre = { list: null, vars: null, rec: null, join: null, sync: null, beat: null, things: {}, mine: {} };
    demo.items.forEach(function (it) {
      if (omittedMoves && omittedMoves.has(it)) return;
      var m = it.msg, id = m[0], pb = PLAYER_BYTE[id];
      if (it.tick < from) {
        if (id === ID.PLAYERS) pre.list = it;
        else if (id === ID.VARS) pre.vars = it;
        else if (id === ID.NEW_PLAYER) {
          var np = newPlayer(m);
          if (isDemoPlayer(np)) pre.rec = it; else if (np && np.num === num) pre.join = it;
        } else if (id === ID.SYNC) pre.sync = it;
        else if (id === ID.HEARTBEAT) pre.beat = it;
        else if (id === ID.THING || id === ID.THING_MUST) pre.things[m[3]] = it;
        else if (id === ID.THING_TAKEN && isKit(m[5]) && pre.things[m[3]] && pre.things[m[3]].msg[5] === m[5]) delete pre.things[m[3]];
        else if (pb !== undefined && m[pb] === num) {
          if (id === ID.DISCONNECT) pre.mine = {}; else pre.mine[id] = it;
        }
        return;
      }
      if (it.tick > to) return;
      var t = it.tick - from;
      if (id === ID.PLAYERS) { keep.push(changed(it, t, onlyPlayer(m, num, null))); return; }
      if (id === ID.NEW_PLAYER) {
        var np2 = newPlayer(m);
        if (isDemoPlayer(np2) || (np2 && np2.num === num)) keep.push(same(it, t));
        return;
      }
      if (id === ID.CAMERA) return;
      if (pb !== undefined) {
        if (m[pb] === num) keep.push(same(it, t));
        return;
      }
      // others' chat and pick-ups; the shots of others
      if (id === ID.CHAT || id === ID.FLAG_INFO) return;
      if (id === ID.THING_TAKEN) {
        if (!isKit(m[5]) || m.length < 7) return;
        if (m[4] === num || m[4] === 255) keep.push(same(it, t));
        else {
          var gone = new Uint8Array(m);
          gone[4] = 255;
          seal(gone);
          keep.push(changed(it, t, gone));
        }
        return;
      }
      if (id === ID.BULLET && m[3] !== num) return;
      var f = fixThing(m, num);
      keep.push(f === m ? same(it, t) : changed(it, t, f));
    });
    var head = [];
    if (from > 0) {
      var state = [ID.SPRITE, ID.SPRITE_MAJOR, ID.MOVE, ID.WEAPONS, ID.HELMET, ID.AIM, ID.SKELETON]
        .map(function (id) { return pre.mine[id]; }).filter(Boolean)
        .sort(function (a, b) { return a.tick - b.tick || a.rec - b.rec || a.k - b.k; });
      var last = null;
      state.forEach(function (it) { last = move(it.msg) || last; });
      if (pre.list) head.push(changed(pre.list, 0, onlyPlayer(pre.list.msg, num, last)));
      if (pre.rec) head.push(changed(pre.rec, 0, pre.rec.msg));
      if (pre.join) head.push(changed(pre.join, 0, pre.join.msg));
      Object.keys(pre.things).forEach(function (k) {
        var it = pre.things[k];
        head.push(changed(it, 0, fixThing(it.msg, num)));
      });
      [pre.vars, pre.sync, pre.beat].forEach(function (it) { if (it) head.push(changed(it, 0, it.msg)); });
      state.forEach(function (it) { head.push(changed(it, 0, it.msg)); });
    }
    var items = head.concat(keep);
    // the camera on the player, first in the second tick (where the game's own demos have it)
    var ct = Math.min(1, to - from), at = -1;
    for (var i = 0; i < items.length; i++) if (items[i].tick >= ct) { at = i; break; }
    var cam = { tick: ct, msg: seal(new Uint8Array([ID.CAMERA, 0, 0, num])), rec: -1, k: 0, changed: true };
    if (at < 0) items.push(cam); else items.splice(at, 0, cam);
    return { head: demo.head, items: items, recs: demo.recs, ticks: to - from };
  }

  // the player list with only the player (the others' slots emptied, the count 1), placed where it was
  function onlyPlayer(m, num, mv) {
    var out = m.slice(), dv = new DataView(out.buffer);
    var kept = 0;
    for (var i = 0; i < MAX_PLAYERS; i++) {
      var o = PL_NAMES + i * PL_NAME_LEN;
      if (i + 1 === num) {
        if (!(out[o] === 0x30 && out[o + 1] === 0x20)) kept = 1;
        continue;
      }
      if (out[o] === 0x30 && out[o + 1] === 0x20) continue;
      out.fill(0, o, o + PL_NAME_LEN);
      out[o] = 0x30;
      out[o + 1] = 0x20;
    }
    out[PL_COUNT] = kept;
    if (mv && kept) {
      dv.setFloat32(PL_POS + 8 * num, mv.x, true);
      dv.setFloat32(PL_POS + 8 * num + 4, mv.y, true);
    }
    return seal(out);
  }

  // a thing held by somebody else is let go (it is where it was)
  function fixThing(m, num) {
    if ((m[0] === ID.THING || m[0] === ID.THING_MUST) && m.length >= 7 && m[6] && m[6] !== num) {
      var c = m.slice();
      c[6] = 0;
      return seal(c);
    }
    return m;
  }

  // the messages of one player for the physics: its moves (with the aim of the 1-byte angle), its deaths
  function feed(demo, num, omittedMoves) {
    var out = [];
    demo.items.forEach(function (it) {
      var m = it.msg;
      // the player's number is at 3 in all of these: the others' messages are not read further
      if (m[3] !== num || (omittedMoves && omittedMoves.has(it))) return;
      if (m[0] === ID.DEATH || m[0]===ID.DISCONNECT) { out.push({ tick: it.tick, kind: 'death' }); return; }
      var mv = move(m);
      if (!mv || mv.num !== num) return;
      // the byte after the keys: the angle of the aim, (byte - 128) * 360 / 256 degrees, 0 to the right, y down
      // (checked on a run of a player against the aim of the script's tape: 4 degrees off on average)
      var X = m[0] === ID.MOVE ? m[22] : m[0] === ID.SPRITE ? m[20] : m[24];
      var a = (X - 128) * Math.PI * 2 / 256;
      mv.aim = [mv.x + Math.cos(a) * 100, mv.y + Math.sin(a) * 100];
      mv.tick = it.tick;
      out.push(mv);
    });
    return out;
  }

  // the weapons of every player by tick, a change at a time: the full snapshot (0x03: the ammo @33, the
  // grenades @34, the weapon in the hands @35, the other one @36) and the weapons message (0x19: the player @3,
  // the weapon in the hands @4, the other one @5, the ammo @6; the grenades as before); the weapons by their
  // numbers in the game (255 = none, the fists)
  function weapons(demo) {
    var out = {};
    demo.items.forEach(function (it) {
      var m = it.msg, e = null;
      if (m[0] !== ID.SPRITE && m[0] !== ID.WEAPONS) return;
      var list = out[m[3]] || (out[m[3]] = []), last = list[list.length - 1];
      if (m[0] === ID.SPRITE && m.length >= 41) e = { tick: it.tick, w: m[35], w2: m[36], ammo: m[33], nades: m[34] };
      else if (m[0] === ID.WEAPONS && m.length >= 7) e = { tick: it.tick, w: m[4], w2: m[5], ammo: m[6], nades: last ? last.nades : 0 };
      if (!e) return;
      if (last && last.w === e.w && last.w2 === e.w2 && last.ammo === e.ammo && last.nades === e.nades) return;
      list.push(e);
    });
    return out;
  }

  // the shots (0x05, 24 bytes): the shooter (@3), the weapon's number (@4), where the bullet starts (@5) and its
  // speed (@13) in pixels a tick, the seed of its spread (@21); a punch, a slash and a saw are bullets too
  function bullets(demo) {
    var out = [];
    demo.items.forEach(function (it) {
      var m = it.msg;
      if (m[0] !== ID.BULLET || m.length < 23) return;
      var b = { tick: it.tick, num: m[3], w: m[4], x: f32(m, 5), y: f32(m, 9), vx: f32(m, 13), vy: f32(m, 17) };
      if ([b.x,b.y,b.vx,b.vy].every(Number.isFinite) &&
          Math.max(Math.abs(b.x),Math.abs(b.y))<=1e6 && Math.hypot(b.vx,b.vy)<=1000) out.push(b);
    });
    return out;
  }

  // Things.pas: the fall of the kits by style (16 medikit .. 22 cluster): gravity in GRAV and damping
  var KIT_FALL = {16: [1.05, .989], 17: [1.07, .989], 18: [1.17, .989], 19: [1.17, .989], 20: [1.17, .989],
    21: [1.17, .989], 22: [1.07, .989]};
  function isKit(style) { return !!KIT_FALL[style]; }
  // kitTracks also follows the bow (15), a weapon thing; its skeleton is no box, so it is not predicted
  function isLoose(style) { return isKit(style) || style === 15; }

  // A stationary thing can go without updates indefinitely. A slot can be reused.
  function thingTracks(demo, accepts) {
    var slots = new Map();
    demo.items.forEach(function (it) {
      var m = it.msg, id = m[0];
      if (!m[3] || (id !== ID.THING && id !== ID.THING_MUST && id !== ID.THING_TAKEN)) return;
      var track = slots.get(m[3]), last = track && track[track.length - 1], style = m[5];
      if (id === ID.THING_TAKEN && style >= 1 && style <= 3) {
        if (last && last.style===style && m[4]>0 && m[4]<=MAX_PLAYERS)
          track.push({tick:it.tick, style:style, holder:m[4], points:last.points, reset:true});
        return;
      }
      if (id === ID.THING_TAKEN || !accepts(style)) {
        if (last && last.style && (id !== ID.THING_TAKEN || last.style === style))
          track.push({tick: it.tick, style: 0});
        return;
      }
      if (m.length < 71) return;
      var points = [];
      for (var i = 0; i < 8; i++) points.push(f32(m, 7 + i * 4));
      if (!points.every(Number.isFinite)) return;
      if (!track) { track = []; slots.set(m[3],track); }
      var previous = isKit(style) || style<=3 ? points.map(function (_,i) { return f32(m,39+i*4); }) : null;
      track.push({tick: it.tick, style: style, holder: m[6], points: points,
        previous: previous && previous.every(Number.isFinite) ? previous : null, reset: id === ID.THING_MUST});
    });
    return Array.from(slots.values());
  }

  function kitTracks(demo) { return thingTracks(demo, isLoose); }
  function fieldTracks(demo) {
    return thingTracks(demo, function (style) { return (style >= 1 && style <= 3) || style === 27; });
  }

  // The server stops transmitting slow or sleeping boxes. Advance the four kit.po
  // particles from the most recent authoritative Pos/OldPos pair until contact.
  var kitLinks = [[6,4],[4,2],[2,0],[0,6],[6,2],[4,0]];
  function predictedKit(sample,tick,world) {
    var age=Math.floor(tick)-sample.tick, fall=KIT_FALL[sample.style];
    if (age<=0) return sample;
    var s=sample.prediction;
    if (!s || s.world!==world || age<s.age) {
      var geometry=[0,0,-5*2.15/1.2,0,-5*2.15/1.2,-4*2.15,0,-4*2.15];
      s={p:sample.points.slice(),old:sample.previous.slice(),age:0,sleep:false,world:world,
        lengths:kitLinks.map(function(pair){var a=pair[0], b=pair[1];return Math.hypot(geometry[a]-geometry[b],geometry[a+1]-geometry[b+1]);})};
      sample.prediction=s;
    }
    // A seek can skip the entire demo. A box falling for a minute has already
    // left the playable map. Bound work for malformed or unbounded recordings.
    while (!s.sleep && s.age<Math.min(age,3600)) {
      var contacts=0, motion=0;
      for (var j=0;j<8;j+=2) {
        var x=s.p[j],y=s.p[j+1],w=world.kitPolyAt(x,y-.5);
        if (w>=0) {
          var edge=world.closestPerp(w,x,y-.5);
          x=s.old[j]-edge.x*edge.d; y=s.old[j+1]-edge.y*edge.d; contacts++;
        }
        s.p[j]=x+(x-s.old[j])*fall[1];
        s.p[j+1]=y+(y-s.old[j+1])*fall[1]+.06*fall[0];
        s.old[j]=x; s.old[j+1]=y;
      }
      kitLinks.forEach(function(pair,i) {
        var a=pair[0],b=pair[1],dx=s.p[b]-s.p[a],dy=s.p[b+1]-s.p[a+1],length=Math.hypot(dx,dy);
        if (!length) return;
        var scale=.5*(length-s.lengths[i])/length;
        s.p[a]+=dx*scale; s.p[a+1]+=dy*scale; s.p[b]-=dx*scale; s.p[b+1]-=dy*scale;
      });
      for (var k=0;k<4;k+=2) motion+=Math.hypot(s.p[k]-s.old[k],s.p[k+1]-s.old[k+1]);
      s.sleep=contacts>=2 && motion*.5<.63;
      s.age++;
    }
    if (age>3600 && !s.sleep) return null;
    return {style:sample.style,holder:sample.holder,points:s.p};
  }

  // Four flag.po particles. Restart at each authoritative Pos/OldPos pair
  // (or a backward seek), so a return or a pickup never becomes a flight.
  var flagEdges=[[0,2,24],[2,4,10],[4,6,12],[6,0,Math.hypot(10,12)]];
  var poleProbes=[[-10,-8],[10,-8],[-10,0],[10,0]];
  function looseFlag(sample,tick,world) {
    var age=Math.floor(tick)-sample.tick;
    if (!age) return sample;
    var s=sample.flight;
    if (!s || s.world!==world || age<s.age) {
      s=sample.flight={world:world,p:sample.points.slice(),old:sample.previous.slice(),age:0,sleep:false};
    }
    while (!s.sleep && s.age<Math.min(age,3600)) {
      var contacts=0, lift=0, p=s.p, old=s.old;
      for (var j=0;j<8;j+=2) {
        var x=p[j], y=p[j+1], force=0;
        if (j===0) {
          if (poleProbes.some(function (q) {return world.kitPolyAt(x+q[0],y+q[1]-.5,true)>=0;})) {
            x=old[0]; y=old[1]; ++contacts; lift=-16*.06;
          }
        } else {
          var poly=world.kitPolyAt(x,y-.5,true);
          if (poly>=0) {
            var n=world.closestPerp(poly,x,y-.5), speed=Math.hypot(x-old[j],y-old[j+1]);
            x-=n.x*n.d; y-=n.y*n.d;
            old[j]=x+n.x*speed; old[j+1]=y+n.y*speed;
            if (j===2) force=-1;
            ++contacts;
          }
        }
        p[j]=x+(x-old[j])*.991;
        p[j+1]=y+(y-old[j+1])*.991+.06+force+(j===2?lift:0);
        old[j]=x; old[j+1]=y;
      }
      flagEdges.forEach(function (edge) {
        var a=edge[0], b=edge[1], dx=p[b]-p[a], dy=p[b+1]-p[a+1], len=Math.hypot(dx,dy);
        if (len===0) return;
        var scale=.5*(len-edge[2])/len;
        p[a]+=dx*scale; p[a+1]+=dy*scale; p[b]-=dx*scale; p[b+1]-=dy*scale;
      });
      s.sleep=contacts>=2 && (Math.hypot(p[0]-old[0],p[1]-old[1])+Math.hypot(p[2]-old[2],p[3]-old[3]))*.5<.63;
      ++s.age;
    }
    return age>3600 && !s.sleep ? null : {style:sample.style,holder:0,points:s.p};
  }

  function kitAt(track, tick, world) {
    var lo = 0, hi = track.length;
    while (lo < hi) {
      var mid = (lo + hi) >>> 1;
      if (track[mid].tick <= tick) lo = mid + 1; else hi = mid;
    }
    var a = track[lo - 1], b = track[lo];
    if (!a || !a.style) return null;
    if (a.style<=3 && !a.holder && a.previous && world) return looseFlag(a,tick,world);
    if (!b || b.reset || a.style !== b.style || a.holder!==b.holder || b.tick - a.tick > 30 ||
        Math.hypot(b.points[0] - a.points[0], b.points[1] - a.points[1]) > 64)
      return world && a.previous && isKit(a.style) ? predictedKit(a,tick,world) : a;
    var f = (tick - a.tick) / (b.tick - a.tick);
    return {style: a.style, holder:a.holder, points: a.points.map(function (v, i) { return v + (b.points[i] - v) * f; })};
  }

  // The server clips up to 30 ticks before the start and 60 ticks after the finish.
  function runOffset(demo, run) {
    if (demo.ticks < run.ticks || demo.ticks > run.ticks + 90) return null;
    var sum = summary(demo), slot = sum.firstCamera;
    if (!slot || !sum.map || sum.map.toLowerCase() !== run.map.slice(0,16).toLowerCase()) return null;
    if (demo.ticks === run.ticks + 90) return 30;
    var votes = Array(31).fill(0), best = 30;
    demo.items.forEach(function (it) {
      var mv = move(it.msg);
      if (!mv || mv.num !== slot) return;
      var t = mv.tick - run.start_tick, off = it.tick - t;
      if (t >= 0 && t <= run.ticks && off >= 0 && off <= 30) votes[off]++;
    });
    for (var i = 0; i < votes.length; i++) if (votes[i] > votes[best]) best = i;
    return votes[best] && best + run.ticks <= demo.ticks ? best : null;
  }

  // the big and world texts by tick (the climb's clock and its marks)
  function texts(demo) {
    var out = [];
    demo.items.forEach(function (it) {
      if (it.msg[0] !== ID.SPECIAL) return;
      var s = special(it.msg);
      if (s && s.text) { s.tick = it.tick; out.push(s); }
    });
    return out;
  }

  var api = {
    maxPlaybackBytes: MAX_PLAYBACK_BYTES,
    ID: ID, parse: parse, parseAsync: parseAsync, write: write, writeAsync: writeAsync, cut: cut, summary: summary, move: move, players: players,
    newPlayer: newPlayer, playerAt:playerAt, special: special, mapName: mapName, check: check, seal: seal, feed: feed, texts: texts,
    isReplayBot: isReplayBot, ghostPredictions: ghostPredictions,
    weapons: weapons, bullets: bullets, kitTracks: kitTracks, fieldTracks: fieldTracks, kitAt: kitAt, runOffset: runOffset
  };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.ZsDemo = api;
})(typeof window !== 'undefined' ? window : this);
