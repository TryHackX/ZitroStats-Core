// ZitroStats website: the replay viewer.
// With the game's files (config.php asset_dirs) the map is the map file itself drawn as the game draws
// it - its texture and vertex colours, the background, the smooth edges (WebGL) - and every runner is the
// game's soldier: its body parts (gostek-gfx) on the skeleton the game's animations (anims/*.poa) move,
// chosen from the keys of every tick as the game chooses them (Control.pas, Sprites.pas, GostekGraphics).
// Without them the walls the server sent to the database are drawn flat. Several runs play side by side.
'use strict';
(function () {
  var TF_GROUND = 1, TF_CROUCH = 2, TF_PRONE = 4, TF_RIGHT = 8, TF_FLAG = 16, TF_SPAWN = 32;
  // the first frame after a teleport or a launch pad (zs_climb_replay.pas); a move of more than 40 px there
  // breaks the way, the motion and the speed as a respawn does (a launch keeps the way: it moves no soldier)
  var TF_TELE = 128;
  function jumpBreak(a, b) {
    return !!(b[6] & TF_SPAWN) || (!!(b[6] & TF_TELE) && (Math.abs(b[1] - a[1]) > 40 || Math.abs(b[2] - a[2]) > 40));
  }
  // the keys of a tick (Net.pas EncodeKeys: B1 left ... B12 flag throw)
  var K_LEFT = 1, K_RIGHT = 2, K_UP = 4, K_CROUCH = 8, K_FIRE = 16, K_JET = 32, K_NADE = 64, K_CHANGE = 128,
    K_RELOAD = 512, K_PRONE = 1024;

  // ---------------- the kinds of polygons ----------------

  // the colours of Soldat Map Studio for the polygons that do something (ice is aqua, deadly red ...)
  var TYPE_COLOR = {
    1: '#fbbf24', 2: '#38bdf8', 3: '#a855f7', 4: '#67e8f9', 5: '#ef4444', 6: '#dc2626', 7: '#f97316', 8: '#22c55e',
    9: '#ff4500', 10: '#fca5a5', 11: '#f87171', 12: '#93c5fd', 13: '#60a5fa', 14: '#fde047', 15: '#eab308', 16: '#86efac',
    17: '#4ade80', 18: '#ec4899', 19: '#f59e0b', 20: '#fb7185', 21: '#e879f9', 22: '#c084fc', 23: '#f472b6'
  };
  // the flat look without the map file
  function polyStyle(t) {
    if (t === 4) return 'ice';
    if (t === 5 || t === 6 || t === 9 || t === 19) return 'deadly';
    if (t === 18) return 'bouncy';
    if (t === 11) return 'alpha';
    if (t === 13) return 'bravo';
    if (t === 15) return 'charlie';
    if (t === 17) return 'delta';
    if (t === 1 || t === 3 || t === 10 || t === 12 || t === 14 || t === 16 || t === 24 || t === 25) return 'pass';
    return 'solid';
  }
  var FILL = {
    solid: '#5b6b8c', pass: 'rgba(120,135,170,0.13)', ice: '#67e8f9', deadly: '#ef4444', bouncy: '#ec4899',
    alpha: 'rgba(230,70,70,0.55)', bravo: 'rgba(70,120,230,0.55)', charlie: 'rgba(230,200,60,0.55)', delta: 'rgba(80,200,90,0.55)'
  };
  var ORDER = ['pass', 'solid', 'ice', 'bouncy', 'alpha', 'bravo', 'charlie', 'delta', 'deadly'];

  function hexRgb(h) {
    var n = parseInt(h.slice(1), 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
  }

  function fmt(ticks) {
    var ms = Math.max(0, Math.round(ticks * 1000 / 60));
    var s = Math.floor(ms / 1000), m = Math.floor(s / 60);
    return m + ':' + String(s % 60).padStart(2, '0') + '.' + String(ms % 1000).padStart(3, '0');
  }

  function parseCps(text) {
    var out = [];
    (text || '').split(';').forEach(function (p) {
      var n = p.split(',').map(Number);
      if (n.length === 3 && n.every(isFinite)) out.push({ x: n[0], y: n[1], r: Math.max(8, n[2]) });
    });
    return out;
  }

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  // ---------------- the map file (.pms; the layout of Soldat Map Studio's pmsParser) ----------------

  function parsePms(buf) {
    var dv = new DataView(buf), p = 0, n = buf.byteLength;
    var dec = null;
    try { dec = new TextDecoder('windows-1250'); } catch (e) { dec = null; }
    function need(k) { if (p + k > n) throw new Error('short map file'); }
    function i32() { need(4); var v = dv.getInt32(p, true); p += 4; return v; }
    function u8() { need(1); return dv.getUint8(p++); }
    function u16() { need(2); var v = dv.getUint16(p, true); p += 2; return v; }
    function f32() { need(4); var v = dv.getFloat32(p, true); p += 4; return isFinite(v) ? v : 0; }
    function str(max) {
      need(max + 1);
      var len = Math.min(dv.getUint8(p), max), bytes = new Uint8Array(buf, p + 1, len), end = 0;
      while (end < len && bytes[end] !== 0) end++;
      p += max + 1;
      var b = bytes.subarray(0, end);
      return dec ? dec.decode(b) : String.fromCharCode.apply(null, b);
    }
    function color() { var b = u8(), g = u8(), r = u8(), a = u8(); return [r, g, b, a]; }
    var m = {};
    // the version and the description
    i32();
    str(38);
    m.texture = str(24);
    m.bgTop = color();
    m.bgBottom = color();
    // the fuel of the jets (PolyMap.pas: StartJet := 119 * StartJet div 100)
    m.startJet = Math.floor(119 * i32() / 100);
    // the grenades and medikits of a spawn, the weather (byte 82: 0 none, 1 rain, 2 sandstorm, 3 snow), the steps
    u8(); u8();
    m.weather = u8();
    u8(); i32();
    var count = i32();
    if (count < 0 || count > 100000) throw new Error('bad polygon count');
    m.polys = new Array(count);
    for (var i = 0; i < count; i++) {
      var v = [];
      for (var k = 0; k < 3; k++) {
        var x = f32(), y = f32();
        f32(); f32();
        var c = color(), uu = f32(), vv = f32();
        v.push({ x: x, y: y, c: c, u: uu, v: vv });
      }
      // the normals of the sides (the physics: which way a side pushes out; the third one's length: bounce)
      var nn = [];
      for (k = 0; k < 3; k++) {
        var nx = f32(), ny = f32();
        f32();
        nn.push([nx, ny]);
      }
      m.polys[i] = { v: v, n: nn, t: u8() };
    }
    m.secDiv = i32();
    m.secNum = i32();
    if (m.secNum < 0 || m.secNum > 200) throw new Error('bad sectors');
    var side = 2 * m.secNum + 1;
    m.sectors = new Array(side * side);
    for (i = 0; i < side * side; i++) {
      var cnt = u16(), arr = new Uint16Array(cnt);
      for (k = 0; k < cnt; k++) arr[k] = u16();
      m.sectors[i] = arr;
    }
    // the sceneries: where each picture stands (44 bytes), then the list of the pictures (55 bytes)
    var props = i32();
    if (props < 0 || props > 50000) throw new Error('bad scenery count');
    m.props = [];
    for (i = 0; i < props; i++) {
      need(44);
      var o = p;
      m.props.push({
        on: dv.getUint8(o) !== 0, style: dv.getUint16(o + 2, true), w: dv.getInt32(o + 4, true), h: dv.getInt32(o + 8, true),
        x: dv.getFloat32(o + 12, true), y: dv.getFloat32(o + 16, true), r: dv.getFloat32(o + 20, true),
        sx: dv.getFloat32(o + 24, true), sy: dv.getFloat32(o + 28, true), a: dv.getUint8(o + 32),
        c: [dv.getUint8(o + 38), dv.getUint8(o + 37), dv.getUint8(o + 36)], level: dv.getUint8(o + 40)
      });
      p += 44;
    }
    var scen = i32();
    if (scen < 0 || scen > 50000) throw new Error('bad scenery list');
    m.scenery = [];
    for (i = 0; i < scen; i++) {
      m.scenery.push(str(50));
      p += 4;
    }
    m.colliders = [];
    m.spawns = [];
    try {
      var cols = i32();
      for (i = 0; i < cols; i++) {
        var on = u8(); p += 3;
        var cx = f32(), cy = f32(), cr = f32();
        if (on) m.colliders.push([cx, cy, cr]);
      }
      var sps = i32();
      for (i = 0; i < sps; i++) {
        var act = u8(); p += 3;
        var sx = i32(), sy = i32(), st = i32();
        if (act && Math.abs(sx) < 2000000 && Math.abs(sy) < 2000000) m.spawns.push([sx, sy, st]);
      }
    } catch (e) { /* an old map without them */ }
    return m;
  }

  // ---------------- the game's files ----------------

  var imageCache = {};

  function loadImage(url) {
    return new Promise(function (ok, bad) {
      var img = new Image();
      img.onload = function () { ok(img); };
      img.onerror = function () { bad(new Error('image ' + url)); };
      img.src = url;
    });
  }

  // a toggle button of the bar: its colour and, for a screen reader, its state
  function setOn(b, on) {
    b.classList.toggle('on', !!on);
    b.setAttribute('aria-pressed', String(!!on));
  }

  // a picture of the game as a canvas; colorKey: pure green is see-through, as the game makes it
  function loadAsset(base, kind, name, colorKey) {
    var key = base + '|' + kind + '|' + name + '|' + (colorKey ? 1 : 0);
    if (imageCache[key]) return imageCache[key];
    var url = base + '&kind=' + kind + '&name=' + encodeURIComponent(name);
    imageCache[key] = loadImage(url).catch(function () { return loadImage(url + '&png=1'); }).then(function (img) {
      var c = document.createElement('canvas');
      c.width = img.naturalWidth;
      c.height = img.naturalHeight;
      var x = c.getContext('2d');
      x.drawImage(img, 0, 0);
      if (colorKey) {
        var d = x.getImageData(0, 0, c.width, c.height), px = d.data;
        for (var i = 0; i < px.length; i += 4) {
          if (px[i] === 0 && px[i + 1] === 255 && px[i + 2] === 0) px[i] = px[i + 1] = px[i + 2] = px[i + 3] = 0;
        }
        x.putImageData(d, 0, 0);
      }
      return c;
    }).catch(function () { delete imageCache[key]; return null; });
    return imageCache[key];
  }

  // signal (optional): the AbortSignal of the viewer's downloads (Viewer.stopLoads)
  function fetchBuffer(url, signal) {
    return fetch(url, signal ? { signal: signal } : undefined).then(function (r) {
      if (!r.ok) throw new Error(r.status);
      return r.arrayBuffer();
    });
  }

  // the downloads of a viewer (its demos and its map file) under one AbortController
  function newLoads() { return typeof AbortController === 'function' ? new AbortController() : null; }
  // a step of a load whose downloads were stopped goes no further (a stop says nothing to the user)
  function stillWanted(signal) {
    if (signal && signal.aborted) throw signal.reason !== undefined ? signal.reason : new Error('aborted');
  }

  // the map of the physics (ZsPhysics.World) built once per map file and shared by the soldiers' moves, the
  // shots, the kits, the flags and the chutes
  var physicsWorlds = new WeakMap();
  function physicsWorld(map) {
    if (!map || !window.ZsPhysics) return null;
    var world = physicsWorlds.get(map);
    if (!world) {
      world = new window.ZsPhysics.World(map);
      physicsWorlds.set(map, world);
    }
    return world;
  }

  // ---------------- the smooth edges (PolyMap.pas, as Soldat Map Studio draws them) ----------------

  var EDGE_SKIP = { 1: 1, 2: 1, 3: 1, 11: 1, 24: 1, 25: 1 };

  function pointInPoly(px, py, a, b, c) {
    var apX = px - a.x, apY = py - a.y;
    var pAb = (b.x - a.x) * apY - (b.y - a.y) * apX > 0;
    var pAc = (c.x - a.x) * apY - (c.y - a.y) * apX > 0;
    if (pAc === pAb) return false;
    if (((c.x - b.x) * (py - b.y) - (c.y - b.y) * (px - b.x) > 0) !== pAb) return false;
    return true;
  }

  function pascalRound(v) {
    var f = Math.floor(v), d = v - f;
    if (d > 0.5) return f + 1;
    if (d < 0.5) return f;
    return f % 2 === 0 ? f : f + 1;
  }

  function edgeCoverageTest(m) {
    var n = m.secNum, div = m.secDiv, side = 2 * n + 1, polys = m.polys;
    if (div > 0 && m.sectors.length === side * side) {
      return function (mx, my, self) {
        var kx = pascalRound(mx / div), ky = pascalRound(my / div);
        if (!(kx > -n && kx < n && ky > -n && ky < n)) return false;
        var list = m.sectors[(kx + n) * side + (ky + n)];
        for (var j = 0; j < list.length; j++) {
          var w = list[j] - 1;
          if (w === self || w < 0 || w >= polys.length) continue;
          var pw = polys[w];
          if (EDGE_SKIP[pw.t]) continue;
          if (pointInPoly(mx, my, pw.v[0], pw.v[1], pw.v[2])) return true;
        }
        return false;
      };
    }
    return function (mx, my, self) {
      for (var w = 0; w < polys.length; w++) {
        if (w === self || EDGE_SKIP[polys[w].t]) continue;
        var v = polys[w].v;
        if (pointInPoly(mx, my, v[0], v[1], v[2])) return true;
      }
      return false;
    };
  }

  // GfxMat3Transform corners of a w x h picture (Soldat Map Studio computeTransformCorners)
  function corners(tx, ty, w, h, sx, sy, cx, cy, r) {
    var c = Math.cos(r), s = Math.sin(r);
    var m0 = c * sx, m3 = -s * sy, m6 = tx + cy * s - c * cx + cx;
    var m1 = s * sx, m4 = c * sy, m7 = ty - cx * s - c * cy + cy;
    return [m6, m7, m0 * w + m6, m1 * w + m7, m0 * w + m3 * h + m6, m1 * w + m4 * h + m7, m3 * h + m6, m4 * h + m7];
  }

  // ---------------- the map in WebGL ----------------

  var VS = 'attribute vec2 aPos; attribute vec2 aUV; attribute vec4 aColor; uniform vec4 uCam;' +
    'varying vec2 vUV; varying vec4 vColor;' +
    'void main() { gl_Position = vec4((aPos.x - uCam.x) * uCam.z, -(aPos.y - uCam.y) * uCam.w, 0.0, 1.0); vUV = aUV; vColor = aColor; }';
  // texture x vertex colour (premultiplied), the game's mipmap bias of -0.5
  var FS = 'precision mediump float; varying vec2 vUV; varying vec4 vColor; uniform sampler2D uTex;' +
    'void main() { vec4 t = texture2D(uTex, vUV, -0.5); float a = vColor.a; gl_FragColor = t * vec4(vColor.rgb * a, a); }';

  function MapGL(canvas) {
    var opts = { alpha: false, antialias: true, premultipliedAlpha: true, preserveDrawingBuffer: false };
    var gl = canvas.getContext('webgl2', opts);
    this.v2 = !!gl;
    if (!gl) gl = canvas.getContext('webgl', opts) || canvas.getContext('experimental-webgl', opts);
    if (!gl) throw new Error('no webgl');
    this.gl = gl;
    var prog = gl.createProgram();
    [[gl.VERTEX_SHADER, VS], [gl.FRAGMENT_SHADER, FS]].forEach(function (s) {
      var sh = gl.createShader(s[0]);
      gl.shaderSource(sh, s[1]);
      gl.compileShader(sh);
      if (!gl.getShaderParameter(sh, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(sh));
      gl.attachShader(prog, sh);
    });
    gl.bindAttribLocation(prog, 0, 'aPos');
    gl.bindAttribLocation(prog, 1, 'aUV');
    gl.bindAttribLocation(prog, 2, 'aColor');
    gl.linkProgram(prog);
    if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(prog));
    this.prog = prog;
    this.uCam = gl.getUniformLocation(prog, 'uCam');
    this.uTex = gl.getUniformLocation(prog, 'uTex');
    this.buf = gl.createBuffer();
    this.white = this.texture(null, false);
    this.mainTex = this.white;
    this.edgeTex = null;
    this.ranges = {};
  }

  function isPot(n) { return (n & (n - 1)) === 0; }

  // repeat: the polygon texture (wraps, mipmaps); mip: a picture drawn smaller than it is (the soldier)
  MapGL.prototype.texture = function (src, repeat, mip) {
    var gl = this.gl, t = gl.createTexture();
    gl.bindTexture(gl.TEXTURE_2D, t);
    // the pictures premultiplied, as the shader and the blending (ONE, ONE_MINUS_SRC_ALPHA) take them
    gl.pixelStorei(gl.UNPACK_PREMULTIPLY_ALPHA_WEBGL, true);
    if (!src) {
      gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array([255, 255, 255, 255]));
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.NEAREST);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.NEAREST);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
      return t;
    }
    // WebGL 1 repeats and mipmaps only power-of-two pictures: such a copy, scaled (the UVs are 0..1)
    mip = repeat || mip;
    if (!this.v2 && mip && !(isPot(src.width) && isPot(src.height))) {
      var c = document.createElement('canvas');
      c.width = Math.pow(2, Math.ceil(Math.log2(src.width)));
      c.height = Math.pow(2, Math.ceil(Math.log2(src.height)));
      c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
      src = c;
    }
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, src);
    if (mip) gl.generateMipmap(gl.TEXTURE_2D);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, mip ? gl.LINEAR_MIPMAP_LINEAR : gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, repeat ? gl.REPEAT : gl.CLAMP_TO_EDGE);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, repeat ? gl.REPEAT : gl.CLAMP_TO_EDGE);
    return t;
  };

  // the vertices of the map: x, y, u, v, r, g, b, a (8 floats), drawn in ranges in the game's order
  // scen: the textures of the sceneries by their number in the map's list (null: none yet)
  MapGL.prototype.build = function (m, edgeSize, scen) {
    var out = [], ranges = {};
    function vert(x, y, u, v, r, g, b, a) { out.push(x, y, u, v, r / 255, g / 255, b / 255, a / 255); }
    function quad(c, uv, col) {
      var idx = [0, 1, 2, 2, 3, 0];
      for (var k = 0; k < 6; k++) {
        var i = idx[k];
        vert(c[2 * i], c[2 * i + 1], uv[2 * i], uv[2 * i + 1], col[i][0], col[i][1], col[i][2], col[i][3]);
      }
    }
    function begin(name) { ranges[name] = { first: out.length / 8, count: 0 }; }
    function end(name) { ranges[name].count = out.length / 8 - ranges[name].first; }

    // 1. the background: its top colour above, a gradient across the map, its bottom colour below
    var d = 25 * Math.max(m.secDiv || 1, 10), H = 500000, top = m.bgTop, btm = m.bgBottom;
    begin('bg');
    quad([-H, -H, H, -H, H, -d, -H, -d], [0, 0, 1, 0, 1, 1, 0, 1], [top, top, top, top].map(function (c) { return [c[0], c[1], c[2], 255]; }));
    quad([-H, -d, H, -d, H, d, -H, d], [0, 0, 1, 0, 1, 1, 0, 1],
      [top, top, btm, btm].map(function (c) { return [c[0], c[1], c[2], 255]; }));
    quad([-H, d, H, d, H, H, -H, H], [0, 0, 1, 0, 1, 1, 0, 1], [btm, btm, btm, btm].map(function (c) { return [c[0], c[1], c[2], 255]; }));
    end('bg');

    // 2. the smooth edges: every side of a polygon no other polygon covers
    var back = [], front = [];
    if (edgeSize) {
      var covered = edgeCoverageTest(m);
      m.polys.forEach(function (poly, i) {
        var isBack = poly.t === 24 || poly.t === 25, j = 2;
        for (var k = 0; k < 3; k++) {
          var a = poly.v[k], b = poly.v[j];
          j = k;
          if (Math.min(a.c[3], b.c[3]) <= 128) continue;
          if (covered(a.x + (b.x - a.x) * 0.5, a.y + (b.y - a.y) * 0.5, i)) continue;
          (isBack ? back : front).push([a, b]);
        }
      });
    }
    function edges(list) {
      list.forEach(function (e) {
        var a = e[0], b = e[1], dx = b.x - a.x, dy = b.y - a.y, len = Math.hypot(dx, dy);
        if (len < 0.001) return;
        var c = corners(a.x, a.y, edgeSize.w, edgeSize.h, len / 90, 1, 0, 0.5, Math.atan2(dy, dx));
        var ca = [a.c[0], a.c[1], a.c[2], Math.trunc(a.c[3] * 0.75)], cb = [b.c[0], b.c[1], b.c[2], Math.trunc(b.c[3] * 0.75)];
        quad(c, [0, 0, 1, 0, 1, 1, 0, 1], [ca, cb, cb, ca]);
      });
    }
    function polys(backSide) {
      m.polys.forEach(function (poly) {
        if ((poly.t === 24 || poly.t === 25) !== backSide) return;
        poly.v.forEach(function (v) { vert(v.x, v.y, v.u, v.v, v.c[0], v.c[1], v.c[2], v.c[3]); });
      });
    }
    begin('edgeBack'); edges(back); end('edgeBack');
    begin('polyBack'); polys(true); end('polyBack');
    begin('edgeFront'); edges(front); end('edgeFront');
    begin('polyFront'); polys(false); end('polyFront');

    // the kinds of polygons in their colours, over the map
    begin('types');
    m.polys.forEach(function (poly) {
      var col = TYPE_COLOR[poly.t];
      if (!col) return;
      var rgb = hexRgb(col);
      poly.v.forEach(function (v) { vert(v.x, v.y, 0, 0, rgb[0], rgb[1], rgb[2], 150); });
    });
    end('types');
    // the sides of every polygon (lines)
    begin('lines');
    m.polys.forEach(function (poly) {
      if (poly.t === 24 || poly.t === 25) return;
      var col = TYPE_COLOR[poly.t] ? hexRgb(TYPE_COLOR[poly.t]) : [235, 240, 250];
      for (var k = 0; k < 3; k++) {
        var a = poly.v[k], b = poly.v[(k + 1) % 3];
        vert(a.x, a.y, 0, 0, col[0], col[1], col[2], 200);
        vert(b.x, b.y, 0, 0, col[0], col[1], col[2], 200);
      }
    });
    end('lines');

    // the sceneries by their level (0 behind the soldiers, 1 before them, 2 before the polygons), in the
    // order of the map file, each picture on its quad (Soldat Map Studio computePropCorners)
    var calls = [[], [], []];
    if (scen) {
      for (var level = 0; level <= 2; level++) {
        m.props.forEach(function (p) {
          if (!p.on || p.level !== level || p.style < 1 || p.style > m.scenery.length || !p.w || !p.h) return;
          if (!(Math.abs(p.x) < 200000 && Math.abs(p.y) < 200000)) return;
          var info = scen[p.style - 1];
          if (!info) return;
          var first = out.length / 8, col = [p.c[0], p.c[1], p.c[2], p.a];
          var c = corners(p.x, p.y, p.w, p.h, isFinite(p.sx) ? p.sx : 1, isFinite(p.sy) ? p.sy : 1, 0, 1, -(isFinite(p.r) ? p.r : 0));
          quad(c, [info.u0, info.v0, info.u1, info.v0, info.u1, info.v1, info.u0, info.v1], [col, col, col, col]);
          var list = calls[level], last = list[list.length - 1];
          if (last && last.tex === info.tex && last.first + last.count === first) last.count += 6;
          else list.push({ tex: info.tex, first: first, count: 6 });
        });
      }
    }

    var gl = this.gl;
    gl.bindBuffer(gl.ARRAY_BUFFER, this.buf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(out), gl.STATIC_DRAW);
    this.ranges = ranges;
    this.props = calls;
  };

  // a scenery picture as the game packs it: a see-through border of 8 pixels around it (its edges fade as
  // in the game's atlas), mipmaps; the part of the texture the picture covers
  MapGL.prototype.sceneryTexture = function (src) {
    var pad = 8, c = document.createElement('canvas');
    c.width = src.width + 2 * pad;
    c.height = src.height + 2 * pad;
    c.getContext('2d').drawImage(src, pad, pad);
    return {
      tex: this.texture(c, false, true),
      u0: pad / c.width, v0: pad / c.height, u1: (pad + src.width) / c.width, v1: (pad + src.height) / c.height
    };
  };

  MapGL.prototype.attribs = function (buf) {
    var gl = this.gl;
    gl.bindBuffer(gl.ARRAY_BUFFER, buf);
    gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 32, 0);
    gl.vertexAttribPointer(1, 2, gl.FLOAT, false, 32, 8);
    gl.vertexAttribPointer(2, 4, gl.FLOAT, false, 32, 16);
  };

  // pictures on quads, each its own texture: {tex, c: the 4 corners (8 numbers), col: [r, g, b] 0..1, a: 0..1}
  MapGL.prototype.sprites = function (list) {
    if (!list.length) return;
    var need = list.length * 48;
    if (!this.spriteData || this.spriteData.length < need) {
      this.spriteData = new Float32Array(Math.max(need, 48 * 64, this.spriteData ? this.spriteData.length * 2 : 0));
    }
    var gl = this.gl, data = this.spriteData, uv = [0, 0, 1, 0, 1, 1, 0, 1], idx = [0, 1, 2, 2, 3, 0];
    list.forEach(function (s, n) {
      for (var k = 0; k < 6; k++) {
        var i = idx[k], o = n * 48 + k * 8;
        data[o] = s.c[2 * i]; data[o + 1] = s.c[2 * i + 1];
        data[o + 2] = uv[2 * i]; data[o + 3] = uv[2 * i + 1];
        data[o + 4] = s.col[0]; data[o + 5] = s.col[1]; data[o + 6] = s.col[2]; data[o + 7] = s.a === undefined ? 1 : s.a;
      }
    });
    if (!this.dyn) this.dyn = gl.createBuffer();
    this.attribs(this.dyn);
    if (this.dynSize !== data.length) {
      gl.bufferData(gl.ARRAY_BUFFER, data.byteLength, gl.DYNAMIC_DRAW);
      this.dynSize = data.length;
    }
    gl.bufferSubData(gl.ARRAY_BUFFER, 0, data.subarray(0, need));
    list.forEach(function (s, n) {
      gl.bindTexture(gl.TEXTURE_2D, s.tex);
      gl.drawArrays(gl.TRIANGLES, n * 6, 6);
    });
    this.attribs(this.buf);
  };

  // the map in the game's order (GameRendering.pas RenderFrame): the background, the back polygons, the
  // sceneries of level 0, between (the soldiers and their sparks), level 1, the polygons, level 2
  MapGL.prototype.draw = function (W, H, dpr, cam, opt, between) {
    var gl = this.gl, r = this.ranges;
    gl.viewport(0, 0, Math.round(W * dpr), Math.round(H * dpr));
    gl.clearColor(0.043, 0.055, 0.078, 1);
    gl.clear(gl.COLOR_BUFFER_BIT);
    if (!r.bg) return;
    gl.useProgram(this.prog);
    gl.enable(gl.BLEND);
    gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA);
    gl.enableVertexAttribArray(0);
    gl.enableVertexAttribArray(1);
    gl.enableVertexAttribArray(2);
    this.attribs(this.buf);
    gl.uniform4f(this.uCam, cam.x, cam.y, cam.z * 2 / W, cam.z * 2 / H);
    gl.uniform1i(this.uTex, 0);
    gl.activeTexture(gl.TEXTURE0);
    var self = this;
    function run(name, tex, mode) {
      var x = r[name];
      if (!x || !x.count) return;
      gl.bindTexture(gl.TEXTURE_2D, tex);
      gl.drawArrays(mode === undefined ? gl.TRIANGLES : mode, x.first, x.count);
    }
    function props(level) {
      if (!opt.scenery || !self.props) return;
      self.props[level].forEach(function (c) {
        gl.bindTexture(gl.TEXTURE_2D, c.tex);
        gl.drawArrays(gl.TRIANGLES, c.first, c.count);
      });
    }
    run('bg', this.white);
    if (this.edgeTex) run('edgeBack', this.edgeTex);
    run('polyBack', this.mainTex);
    props(0);
    if (between) between(this);
    props(1);
    if (this.edgeTex) run('edgeFront', this.edgeTex);
    run('polyFront', this.mainTex);
    props(2);
    if (opt.types) run('types', self.white);
    if (opt.edges) run('lines', self.white, gl.LINES);
  };

  // The weather: one quad over the whole view; for each of up to 3 layers the place in its texture at a corner
  // of the view is uC + uN * corner (the CPU keeps uC, the middle of the view, within one repeat: small numbers, exact
  // in any precision of the GPU), the layers laid one over another (the first on top), premultiplied as the map
  var WEATHER_VS = 'attribute vec2 aPos; uniform vec2 uC[3]; uniform vec4 uN[3]; varying vec2 vA; varying vec2 vB; varying vec2 vD;' +
    'void main() { gl_Position = vec4(aPos, 0.0, 1.0);' +
    ' vA = uC[0] + vec2(dot(uN[0].xy, aPos), dot(uN[0].zw, aPos));' +
    ' vB = uC[1] + vec2(dot(uN[1].xy, aPos), dot(uN[1].zw, aPos));' +
    ' vD = uC[2] + vec2(dot(uN[2].xy, aPos), dot(uN[2].zw, aPos)); }';
  var WEATHER_FS = '#ifdef GL_FRAGMENT_PRECISION_HIGH\nprecision highp float;\n#else\nprecision mediump float;\n#endif\n' +
    'uniform sampler2D uTex; uniform vec3 uA; varying vec2 vA; varying vec2 vB; varying vec2 vD;' +
    'void main() { vec4 n = texture2D(uTex, vA) * uA.x, m = texture2D(uTex, vB) * uA.y, f = texture2D(uTex, vD) * uA.z;' +
    ' m += f * (1.0 - m.a); gl_FragColor = n + m * (1.0 - n.a); }';

  // canvas: the weather's texture (made a texture of this context once); C, N, A: Float32Arrays of 6, 12 and 3 numbers
  MapGL.prototype.drawWeather = function (canvas, C, N, A) {
    var gl = this.gl, w = this.weatherGL;
    if (!w) {
      w = this.weatherGL = { textures: new Map() };
      try {
        var prog = gl.createProgram();
        [[gl.VERTEX_SHADER, WEATHER_VS], [gl.FRAGMENT_SHADER, WEATHER_FS]].forEach(function (s) {
          var sh = gl.createShader(s[0]);
          gl.shaderSource(sh, s[1]);
          gl.compileShader(sh);
          if (!gl.getShaderParameter(sh, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(sh));
          gl.attachShader(prog, sh);
        });
        gl.bindAttribLocation(prog, 0, 'aPos');
        gl.linkProgram(prog);
        if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(prog));
        w.prog = prog;
        w.uC = gl.getUniformLocation(prog, 'uC');
        w.uN = gl.getUniformLocation(prog, 'uN');
        w.uA = gl.getUniformLocation(prog, 'uA');
        gl.useProgram(prog);
        gl.uniform1i(gl.getUniformLocation(prog, 'uTex'), 0);
        w.buf = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, w.buf);
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 1, -1, -1, 1, 1, 1]), gl.STATIC_DRAW);
      } catch (e) {
        // a GPU that cannot: no weather, the map as before
        w.prog = null;
        if (window.console) console.warn('weather', e);
      }
    }
    if (!w.prog) { gl.useProgram(this.prog); this.attribs(this.buf); return; }
    var tex = w.textures.get(canvas);
    if (!tex) {
      tex = this.texture(canvas, true);
      // one mip level a fetch (not two blended): half the texture reads of the pass over the whole view, and the thin
      // streaks and flakes look the same
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR_MIPMAP_NEAREST);
      w.textures.set(canvas, tex);
    }
    gl.useProgram(w.prog);
    gl.bindBuffer(gl.ARRAY_BUFFER, w.buf);
    gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 8, 0);
    gl.disableVertexAttribArray(1);
    gl.disableVertexAttribArray(2);
    gl.uniform2fv(w.uC, C);
    gl.uniform4fv(w.uN, N);
    gl.uniform3fv(w.uA, A);
    gl.bindTexture(gl.TEXTURE_2D, tex);
    gl.drawArrays(gl.TRIANGLE_STRIP, 0, 4);
    // the map's program again, for the sceneries and the polygons drawn after the weather
    gl.useProgram(this.prog);
    gl.enableVertexAttribArray(1);
    gl.enableVertexAttribArray(2);
    this.attribs(this.buf);
  };

  // ---------------- the soldier (gostek) ----------------

  // the animations the legs and the body take (Anims.pas): file, ticks a frame, loops. The files: REPLAY_ANIMS of
  // lib/assets.php too
  var ANIMS = {
    stand: ['stoi', 3, true], run: ['biega', 1, true], runback: ['biegatyl', 1, true], jump: ['skok', 1, false],
    jumpside: ['skokwbok', 1, false], fall: ['spada', 1, false], crouch: ['kuca', 1, false], crouchrun: ['kucaidzie', 2, true],
    crouchrunback: ['kucaidzietyl', 2, true], roll: ['skokdolobrot', 1, false], rollback: ['skokdolobrottyl', 1, false],
    prone: ['lezy', 1, false], pronemove: ['lezyidzie', 2, true], getup: ['wstaje', 1, false], aim: ['celuje', 2, false],
    // the moves of the weapons (Sprites.pas Fire, Control.pas): the recoil of each weapon, the throw of a grenade,
    // the change of the weapon, the reload, a punch; played from the demo's events (shots, weapons, ammo)
    recoil: ['odrzut', 1, false], smallrecoil: ['odrzut2', 1, false], aimrecoil: ['celujeodrzut', 1, false],
    shotgun: ['shotgun', 1, false], barret: ['barret', 9, false], throw: ['rzuca', 1, false], change: ['change', 1, false],
    reload: ['laduje', 2, false], reloadbow: ['strzala', 1, false], punch: ['bije', 1, false]
  };
  // the moves of the body the weapons' moves do not cut (a roll, lying down, getting up)
  var BODY_KEEP = { roll: 1, rollback: 1, prone: 1, pronemove: 1, getup: 1 };

  // anims/*.poa: frames of 20 points; x = -3 x / 1.1, y = -3 z (Anims.pas LoadFromFile)
  function parsePoa(text) {
    var lines = text.split(/\r?\n/), frames = [[]], i = 0;
    while (i < lines.length) {
      var l = lines[i].trim();
      if (l === 'ENDFILE') break;
      if (l === 'NEXTFRAME') { frames.push([]); i++; continue; }
      if (l === '') { i++; continue; }
      var idx = parseInt(l, 10), x = parseFloat(lines[i + 1]), z = parseFloat(lines[i + 3]);
      if (idx >= 1 && idx <= 20) frames[frames.length - 1][idx] = [-3 * x / 1.1, -3 * z];
      i += 4;
    }
    frames.forEach(function (f) { for (var k = 1; k <= 20; k++) if (!f[k]) f[k] = [0, 0]; });
    return frames;
  }

  // the body parts drawn (GostekGraphics.inc, in its order): picture, points p1 p2, centre, flip, flex, colour
  var PARTS = [
    { img: 'udo', p1: 6, p2: 3, cx: 0.2, cy: 0.5, flip: 1, flex: 5, col: 'pants' },
    { img: 'stopa', jet: 'lecistopa', p1: 2, p2: 18, cx: 0.35, cy: 0.35, flip: 1, flex: 0, col: 'none' },
    { img: 'noga', p1: 3, p2: 2, cx: 0.15, cy: 0.55, flip: 1, flex: 0, col: 'pants' },
    { img: 'ramie', p1: 11, p2: 14, cx: 0, cy: 0.5, flip: 1, flex: 0, col: 'main' },
    { img: 'reka', p1: 14, p2: 15, cx: 0, cy: 0.5, flip: 0, flex: 5, col: 'main' },
    { img: 'dlon', p1: 15, p2: 19, cx: 0, cy: 0.4, flip: 1, flex: 0, col: 'skin' },
    { img: 'udo', p1: 5, p2: 4, cx: 0.2, cy: 0.65, flip: 1, flex: 5, col: 'pants' },
    { img: 'stopa', jet: 'lecistopa', p1: 1, p2: 17, cx: 0.35, cy: 0.35, flip: 1, flex: 0, col: 'none' },
    { img: 'noga', p1: 4, p2: 1, cx: 0.15, cy: 0.55, flip: 1, flex: 0, col: 'pants' },
    { img: 'klata', p1: 10, p2: 11, cx: 0.1, cy: 0.3, flip: 1, flex: 0, col: 'main' },
    { img: 'biodro', p1: 5, p2: 6, cx: 0.25, cy: 0.6, flip: 1, flex: 0, col: 'main' },
    { img: 'morda', p1: 9, p2: 12, cx: 0, cy: 0.5, flip: 1, flex: 0, col: 'skin' },
    { img: 'helm', p1: 9, p2: 12, cx: 0, cy: 0.5, flip: 1, flex: 0, col: 'main' },
    { img: 'ramie', p1: 10, p2: 13, cx: 0, cy: 0.6, flip: 1, flex: 0, col: 'main' },
    { img: 'reka', p1: 13, p2: 16, cx: 0, cy: 0.6, flip: 0, flex: 5, col: 'main' },
    { img: 'dlon', p1: 16, p2: 20, cx: 0, cy: 0.5, flip: 1, flex: 0, col: 'skin' }
  ];
  // the place in PARTS the weapon in the hands goes before (the right arm: the game draws it over the gun)
  var PART_RIGHT_ARM = 13;

  // the weapons on the soldier (GostekGraphics.inc), by the game's number of a weapon (the demos' numbers):
  // the picture of weapons-gfx, the mirrored one, the clip and the flash of a shot with their centres; in the
  // hands from point 16 toward 15 (the knife toward 20), the other weapon on the back from point 5 toward 10
  // (s: its centre; none for the pistols, the knife and the bows - the game draws them nowhere)
  var WEAPONS = {
    0: { img: 'colt1911', img2: 'colt1911-2', clip: 'colt1911-clip', clip2: 'colt1911-clip2', fire: 'colt1911-fire', c: [0.2, 0.55], f: [-0.24, 0.85] },
    1: { img: 'deserteagle', img2: 'deserteagle-2', clip: 'deserteagle-clip', clip2: 'deserteagle-clip2', fire: 'eagles-fire', c: [0.1, 0.8], f: [-0.5, 1] },
    2: { img: 'mp5', img2: 'mp5-2', clip: 'mp5-clip', clip2: 'mp5-clip2', fire: 'mp5-fire', c: [0.15, 0.6], f: [-0.65, 0.85], s: [0.3, 0.3] },
    3: { img: 'ak74', img2: 'ak74-2', clip: 'ak74-clip', clip2: 'ak74-clip2', fire: 'ak74-fire', c: [0.15, 0.5], f: [-0.37, 0.8], s: [0.3, 0.25] },
    4: { img: 'steyraug', img2: 'steyraug-2', clip: 'steyraug-clip', clip2: 'steyraug-clip2', fire: 'steyraug-fire', c: [0.2, 0.6], f: [-0.24, 0.75], s: [0.3, 0.5] },
    5: { img: 'spas12', img2: 'spas12-2', fire: 'spas12-fire', c: [0.1, 0.6], f: [-0.2, 0.9], s: [0.3, 0.3] },
    6: { img: 'ruger77', img2: 'ruger77-2', fire: 'ruger77-fire', c: [0.1, 0.7], f: [-0.35, 0.85], s: [0.3, 0.3] },
    7: { img: 'm79', img2: 'm79-2', clip: 'm79-clip', clip2: 'm79-clip2', fire: 'm79-fire', c: [0.1, 0.7], f: [-0.4, 0.8], s: [0.3, 0.35] },
    8: { img: 'barretm82', img2: 'barretm82-2', clip: 'barretm82-clip', clip2: 'barretm82-clip2', fire: 'barret-fire', c: [0.15, 0.7], f: [-0.15, 0.8], s: [0.3, 0.35] },
    9: { img: 'm249', img2: 'm249-2', clip: 'm249-clip', clip2: 'm249-clip2', fire: 'm249-fire', c: [0.15, 0.6], f: [-0.2, 0.9], s: [0.3, 0.35] },
    10: { img: 'minigun', img2: 'minigun-2', fire: 'minigun-fire', c: [0.05, 0.5], f: [-0.2, 0.45], s: [0.2, 0.5] },
    11: { img: 'knife', img2: 'knife2', p2: 20, c: [-0.1, 0.6] },
    12: { img: 'chainsaw', img2: 'chainsaw2', fire: 'chainsaw-fire', c: [0.1, 0.5], f: [0, 0], s: [0.25, 0.5] },
    13: { img: 'law', img2: 'law-2', fire: 'law-fire', c: [0.1, 0.6], f: [-0.1, 0.55], s: [0.3, 0.45] },
    14: { img: 'flamer', img2: 'flamer-2', fire: 'flamer-fire', c: [0.2, 0.7], f: [0, 0], s: [0.3, 0.3] },
    15: { img: 'bow', img2: 'bow-2', fire: 'bow-fire', c: [-0.4, 0.55], f: [0, 0] },
    16: { img: 'bow', img2: 'bow-2', fire: 'bow-fire', c: [-0.4, 0.55], f: [0, 0] }
  };

  // the shots as the game has them (Bullets.pas, Weapons.pas): the style of a weapon's bullet, how many ticks it
  // lives (Timeout: 7 s, a grenade 3 s, a flame 32 ticks, the M2 1 s), whether it bounces off the walls (a
  // grenade, a flame) or explodes (a grenade at its time, the M79's shell, the LAW's rocket, a flaming arrow, a
  // cluster at the wall); the punches (255), the knife's slash (11) and the saw (12) are bullets of a tick, not drawn
  var BULLET_GRAV = Math.fround(Math.fround(0.06) * 2.25), BULLET_DAMP = Math.fround(0.99),
    GRENADE_SURFACE = Math.fround(0.88), BULLET_TRAIL = 13, BULLET_ALPHA = 110;
  var BULLET_IMG = { 0: 'colt-bullet', 1: 'eagles-bullet', 2: 'mp5-bullet', 3: 'ak74-bullet', 4: 'steyraug-bullet', 6: 'ruger77-bullet',
    8: 'barretm82-bullet', 9: 'm249-bullet', 10: 'minigun-bullet' };
  function shotStyle(w) {
    if (w === 255 || w === 11 || w === 12) return null;
    if (w === 50) return { k: 'frag', t: 180, bounce: true, boom: true };
    if (w === 51) return { k: 'clusternade', t: 180, bounce: true, boom: true };
    if (w === 52) return { k: 'cluster', t: 420, boom: true };
    if (w === 53) return { k: 'knife', t: 420 };
    if (w === 7) return { k: 'm79', t: 420, boom: true };
    if (w === 13) return { k: 'law', t: 420, boom: true };
    if (w === 14) return { k: 'flame', t: 32, bounce: true, rise: 0.15 };
    if (w === 15) return { k: 'arrow', t: 420 };
    if (w === 16) return { k: 'flamearrow', t: 420, boom: true };
    if (w === 5) return { k: 'shotgun', t: 420 };
    if (w === 30) return { k: 'm2', t: 60, boom: true };
    return { k: 'plain', t: 420, img: BULLET_IMG[w] || 'colt-bullet' };
  }
  // the pictures a style draws with (weapons-gfx as 'w:', sparks-gfx as 's:')
  var SHOT_IMGS = { frag: ['frag-grenade', 'bullet'], clusternade: ['cluster-grenade'], cluster: ['cluster'], knife: ['knife'],
    m79: ['m79-bullet', 'bullet'], law: ['missile', 'bullet'], flame: [], arrow: ['arrow', 'bullet'], flamearrow: ['arrow'],
    shotgun: ['spas12-bullet', 'bullet'], m2: ['bullet'], plain: ['bullet'] };

  // the recoil of a weapon's shot (Sprites.pas Fire): standing, crouching it is the aim's recoil
  function recoilOf(w, crouch) {
    if (w === 5) return 'shotgun';
    if (w === 8) return 'barret';
    if (crouch && w !== 7 && w !== 10) return 'aimrecoil';
    if (w === 6) return 'recoil';
    if (w === 0 || w === 1 || w === 2 || w === 3 || w === 4 || w === 7 || w === 9 || w === 10) return 'smallrecoil';
    return null;
  }

  // The objects of a map by what a player knows them as, each one switch of the "Objects" menu: the spawn
  // point types of the map file (PolyMap: 0 any player, 1-4 the teams, 5/6/14 the flags, 7-13 the kits and
  // bonuses, 15 the bow, 16 the stationary gun) and the thing styles (Constants.pas) the game puts there.
  var OBJECT_GROUPS = [
    {key: 'spawns', spawn: [0, 1, 2, 3, 4], styles: []},
    {key: 'flags', spawn: [5, 6, 14], styles: [1, 2, 3]},
    {key: 'medkits', spawn: [8], styles: [16]},
    {key: 'grenades', spawn: [7], styles: [17]},
    {key: 'clusters', spawn: [9], styles: [22]},
    {key: 'bonuses', spawn: [10, 11, 12, 13], styles: [18, 19, 20, 21]},
    {key: 'bow', spawn: [15], styles: [15]},
    {key: 'statguns', spawn: [16], styles: [27]},
    // the circles of the map file a soldier and the bullets bump into: off until switched on (optIn)
    {key: 'colliders', spawn: [], styles: [], optIn: true},
    // the teleports and launch pads of the map (lib/tele.php), shown at first
    {key: 'teles', spawn: [], styles: []}
  ];
  var SPAWN_GROUP = {}, STYLE_GROUP = {};
  OBJECT_GROUPS.forEach(function (g) {
    g.spawn.forEach(function (k) { SPAWN_GROUP[k] = g.key; });
    g.styles.forEach(function (s) { STYLE_GROUP[s] = g.key; });
  });
  // Things.pas: the kit textures by thing style, and the style the game spawns at a spawn point type
  var KIT_PICTURE = {16: 'medikit', 17: 'grenadekit', 18: 'flamerkit', 19: 'predatorkit', 20: 'vestkit',
    21: 'berserkerkit', 22: 'clusterkit'};
  var SPAWN_STYLE = {7: 17, 8: 16, 9: 22, 10: 20, 11: 18, 12: 21, 13: 19, 15: 15, 16: 27};
  var OBJECTS_KEY = 'zs-map-objects';

  // the groups switched off in this browser (stored as the hidden ones, so a new group starts shown); a group
  // that starts hidden (optIn) is stored as "+key" while it is shown
  function hiddenObjectGroups() {
    var hidden = new Set(), kept = [];
    try {
      kept = JSON.parse(localStorage.getItem(OBJECTS_KEY) || '[]');
      if (!Array.isArray(kept)) kept = [];
    } catch (ignored) {}
    OBJECT_GROUPS.forEach(function (g) {
      if (g.optIn ? kept.indexOf('+' + g.key) < 0 : kept.indexOf(g.key) >= 0) hidden.add(g.key);
    });
    return hidden;
  }
  function keepObjectGroups(hidden) {
    var kept = [];
    OBJECT_GROUPS.forEach(function (g) {
      if (g.optIn ? !hidden.has(g.key) : hidden.has(g.key)) kept.push(g.optIn ? '+' + g.key : g.key);
    });
    try { localStorage.setItem(OBJECTS_KEY, JSON.stringify(kept)); } catch (ignored) {}
  }

  // the high-resolution body parts of 1.7.1 are drawn at 1 / 4.5 (mod.ini [SCALE] DefaultScale)
  var GOSTEK_SCALE = 1 / 4.5;
  var LEG_POINTS = [1, 2, 3, 4, 5, 6, 17, 18];
  var BODY_POINTS = [7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 19, 20];

  function Gostek(base) {
    this.base = base;
    this.anims = {};
    this.imgs = {};
    this.tinted = {};
    this.ready = false;
  }

  Gostek.prototype.load = function () {
    var self = this, jobs = [];
    // every animation in one answer: {file name: its text}, without those the game folder does not have
    jobs.push(fetch(self.base + '&kind=anims').then(function (r) {
      if (!r.ok) throw new Error('anims');
      return r.json();
    }).then(function (files) {
      Object.keys(ANIMS).forEach(function (k) {
        var text = files[ANIMS[k][0]];
        if (text) self.anims[k] = { frames: parsePoa(text), speed: ANIMS[k][1], loop: ANIMS[k][2] };
      });
    }).catch(function () { /* the runner is then a dot */ }));
    var names = {};
    PARTS.forEach(function (p) { names[p.img] = 1; names[p.img + '2'] = 1; if (p.jet) { names[p.jet] = 1; names[p.jet + '2'] = 1; } });
    Object.keys(names).forEach(function (n) {
      jobs.push(loadAsset(self.base, 'gostek', n + '.png', true).then(function (c) { if (c) self.imgs[n] = c; }));
    });
    // the jets' smoke and flame (sparks-gfx)
    ['smoke', 'jetfire'].forEach(function (n) {
      jobs.push(loadAsset(self.base, 'spark', n + '.png', true).then(function (c) { if (c) self.imgs['spark:' + n] = c; }));
    });
    return Promise.all(jobs).then(function () {
      self.ready = ['stand', 'run', 'runback', 'jump', 'jumpside', 'fall', 'crouch', 'crouchrun', 'crouchrunback', 'roll',
        'rollback', 'prone', 'pronemove', 'getup'].every(function (k) { return !!self.anims[k]; }) &&
        !!self.imgs.klata && !!self.imgs.morda;
      return self.ready;
    }).catch(function () { self.ready = false; return false; });
  };

  // a picture multiplied by a colour, as the game's vertex colour does (kept)
  Gostek.prototype.tint = function (name, color) {
    var key = name + color;
    if (this.tinted[key]) return this.tinted[key];
    var src = this.imgs[name];
    if (!src || color === '#ffffff') return (this.tinted[key] = src);
    var c = document.createElement('canvas');
    c.width = src.width;
    c.height = src.height;
    var x = c.getContext('2d');
    x.drawImage(src, 0, 0);
    x.globalCompositeOperation = 'multiply';
    x.fillStyle = color;
    x.fillRect(0, 0, c.width, c.height);
    x.globalCompositeOperation = 'destination-in';
    x.drawImage(src, 0, 0);
    return (this.tinted[key] = c);
  };

  // the animations of every tick of a run, chosen from its keys as the game chooses them: Control.pas
  // ControlSprite (the jets with the back flip, lying down and getting up, the rolls, the jumps, the run,
  // the end of a roll, the body), then TSprite.Update (the side the soldier looks to, the pose, a step of
  // the frames, the fuel of the jets). startJet: the fuel of the map (Infinity when unknown).
  Gostek.prototype.timeline = function (frames, startJet, carry) {
    var A = this.anims, out = new Array(frames.length);
    var legs, body, position = 0, dir = 0, oldDir = 1, fuel = startJet, wasLeft = false, wasUp = false, off = 0;
    function anim(id, f) { return { id: id, f: f || 1, c: 0 }; }
    function nf(id) { return A[id] ? A[id].frames.length : 1; }
    function is(a, ids) { return ids.indexOf(a.id) >= 0; }
    // LegsApplyAnimation: nothing while lying, a new animation only when it is another one
    function legsApply(id, f) {
      if (!A[id] || legs.id === 'prone' || legs.id === 'pronemove') return;
      if (legs.id !== id) legs = anim(id, f);
    }
    function legsSet(id, f) { if (A[id]) legs = anim(id, f); }
    function bodyApply(id, f) { if (A[id] && body.id !== id) body = anim(id, f); }
    // TAnimation.DoAnimation
    function step(a) {
      var an = A[a.id];
      if (!an) return;
      if (++a.c >= an.speed) {
        a.c = 0;
        if (++a.f > an.frames.length) a.f = an.loop ? 1 : an.frames.length;
      }
    }
    // the end of a roll on the ground or of a roll in the air, with the crouch key
    function crouchAfterRoll(L, R) {
      if (L || R) legsApply(body.id === 'roll' ? 'crouchrun' : 'crouchrunback', 1); else legsApply('crouch', 15);
    }
    legs = anim('stand');
    body = anim('stand');
    if (carry && carry.legs) {
      ({legs,body,position,dir,oldDir,fuel,wasLeft,wasUp,off} = carry);
    }
    for (var i = 0; i < frames.length; i++) {
      var fr = frames[i], k = fr[3], st = fr[6], G = !!(st & TF_GROUND);
      var L = !!(k & K_LEFT), R = !!(k & K_RIGHT), U = !!(k & K_UP), D = !!(k & K_CROUCH), J = !!(k & K_JET), P = !!(k & K_PRONE);
      var aimDir = (fr[4] || fr[5]) ? (fr[4] >= fr[1] ? 1 : -1) : (st & TF_RIGHT ? 1 : -1);
      if ((i === 0 && !(carry && carry.legs)) || (st & TF_SPAWN)) {
        legs = anim('stand');
        body = anim('stand');
        position = 0;
        wasLeft = wasUp = false;
        oldDir = aimDir;
        fuel = startJet;
        dir = aimDir;
        off = 0;
      }
      // both sides at once: in a jump the old side is kept, else the new one is taken
      var both = L && R;
      if (both) {
        if (wasUp) { if (wasLeft) R = false; else L = false; } else { if (wasLeft) L = false; else R = false; }
      }
      // the jets: a back flip after a jump to the side against the look, else the flight while there is fuel
      var jet = false;
      if (J && ((legs.id === 'jumpside' && ((dir === -1 && R) || (dir === 1 && L) || both)) || (legs.id === 'rollback' && U))) {
        bodyApply('rollback', 1);
        legsApply('rollback', 1);
      } else if (J && fuel > 0) {
        if (legs.id !== 'getup' && body.id !== 'roll' && body.id !== 'rollback') legsApply('fall', 1);
        jet = true;
        fuel--;
      }
      // the server says the soldier lies (or stands) and this did not see it: as if the key was pressed
      off = (!!(st & TF_PRONE)) !== (position === 2) ? off + 1 : 0;
      if (off >= 3) { P = true; off = 0; }
      // lying down
      if (P && !is(legs, ['getup', 'prone', 'pronemove'])) {
        legsApply('prone', 1);
        bodyApply('prone', 1);
        oldDir = dir;
        P = false;
      }
      // getting up
      if (position === 2 && (P || dir !== oldDir) && ((legs.id === 'prone' && legs.f > 23) || legs.id === 'pronemove')) {
        if (legs.id !== 'getup') legsSet('getup', 9);
        bodyApply('getup', 9);
      }
      var unprone = false;
      if (legs.id === 'getup' && legs.f > 20 && G && U && (L || R)) {
        legsApply('jumpside', legs.f - 20);
        unprone = true;
      } else if (legs.id === 'getup' && legs.f > 20 && G && U) {
        legsApply('jump', legs.f - 15);
        unprone = true;
      } else if (legs.id === 'getup' && legs.f > 23) {
        if (L || R) legsApply((dir === 1) !== L ? 'run' : 'runback', 1);
        else if (!G && U) legsApply('run', 1);
        else legsApply('stand', 1);
        unprone = true;
      }
      if (unprone) {
        position = 0;
        bodyApply('stand', 1);
      }
      // the moves of the keys (none while the body rolls)
      if (body.id === 'roll' || body.id === 'rollback') {
        // the roll goes on
      } else if ((R || L) && D) {
        if (G) {
          if (is(legs, ['run', 'runback', 'fall', 'pronemove']) || (legs.id === 'prone' && legs.f >= 24)) {
            if (legs.id === 'pronemove' || (legs.id === 'prone' && legs.f === nf('prone'))) position = 0;
            var fwd = (dir === 1) === R;
            bodyApply(fwd ? 'roll' : 'rollback', 1);
            legsSet(fwd ? 'roll' : 'rollback', 1);
          } else {
            legsApply((dir === 1) === R ? 'crouchrun' : 'crouchrunback', 1);
          }
        }
      } else if (is(legs, ['prone', 'pronemove', 'getup'])) {
        if (G && ((legs.id === 'prone' && legs.f > 25) || legs.id === 'pronemove')) {
          if (L || R) {
            bodyApply('pronemove', 1);
            if (legs.id !== 'pronemove') legsSet('pronemove', 1);
          } else {
            legsSet('prone', 26);
          }
        }
      } else if ((R || L) && U) {
        if (G) {
          if (is(legs, ['run', 'runback', 'stand', 'crouch', 'crouchrun', 'crouchrunback'])) legsApply('jumpside', 1);
          if (legs.f === nf(legs.id)) legsApply('run', 1);
        } else if (legs.id === 'roll' || legs.id === 'rollback') {
          legsApply((dir === 1) === R ? 'run' : 'runback', 1);
        }
        if (legs.id === 'jump' && legs.f < 10) legsApply('jumpside', 1);
      } else if (U) {
        if (G) {
          if (legs.id !== 'jump') legsApply('jump', 1);
          if (legs.f === nf(legs.id)) legsApply('stand', 1);
        }
        if (legs.id === 'jump' && legs.f === nf('jump')) legsApply('fall', 1);
      } else if (D) {
        if (G && !is(legs, ['crouchrun', 'crouchrunback', 'crouch'])) legsApply('crouch', 1);
      } else if (R || L) {
        legsApply((dir === 1) === R ? 'run' : 'runback', 1);
      } else if (G) {
        legsApply('stand', 1);
      } else {
        legsApply('fall', 1);
      }
      // the legs and the body roll together, on the same frame
      if (legs.id === 'roll' && body.id !== 'roll') bodyApply('roll', 1);
      if (body.id === 'roll' && legs.id !== 'roll') legsApply('roll', 1);
      if (legs.id === 'rollback' && body.id !== 'rollback') bodyApply('rollback', 1);
      if (body.id === 'rollback' && legs.id !== 'rollback') legsApply('rollback', 1);
      if ((body.id === 'roll' || body.id === 'rollback') && legs.f !== body.f) {
        if (legs.f > body.f) body.f = legs.f; else legs.f = body.f;
      }
      // the end of a roll: a roll on the ground, a back flip in the air, a roll that ended in the air
      if ((body.id === 'roll' || body.id === 'rollback') && body.f === nf(body.id)) {
        if (G) {
          if (D) crouchAfterRoll(L, R);
        } else if (body.id === 'rollback' && U) {
          if (L || R) legsApply((dir === 1) !== L ? 'run' : 'runback', 1); else legsApply('fall', 1);
        } else if (D) {
          crouchAfterRoll(L, R);
        }
        bodyApply('stand', 1);
      }
      // the body: standing, aiming when crouched, lying
      if (!is(body, ['roll', 'rollback', 'prone', 'getup', 'pronemove']) || (body.f === nf(body.id) && body.id !== 'prone')) {
        if (position !== 2) {
          if (position === 0) bodyApply('stand', 1);
          if (position === 1) bodyApply(A.aim ? 'aim' : 'stand', 1);
        } else {
          bodyApply('prone', 26);
        }
      }
      // the stance from the legs
      position = is(legs, ['crouch', 'crouchrun', 'crouchrunback']) ? 1 : 0;
      if (legs.id === 'prone' || legs.id === 'pronemove') position = 2;
      // TSprite.Update: the side from the aim, the pose of this tick, then the frames move on
      dir = aimDir;
      out[i] = { lid: legs.id, lf: legs.f, bid: body.id, bf: body.f, dir: dir, pos: position, jet: jet };
      step(legs);
      step(body);
      // the fuel comes back when the jets are off: every tick on the ground, every second one in the air
      if (!J && fuel < startJet && (G || fr[0] % 2 === 0)) fuel++;
      if (L !== R) wasLeft = L;
      wasUp = U;
    }
    if (carry) Object.assign(carry,{legs,body,position,dir,oldDir,fuel,wasLeft,wasUp,off});
    return out;
  };

  // the 20 points of the skeleton at frame i of a run (TSprite.Update), interpolated toward frame i + 1
  Gostek.prototype.pose = function (frames, tl, i) {
    var fr = frames[i], s = tl[i], A = this.anims;
    var la = A[s.lid].frames, ba = A[s.bid].frames;
    var lf = la[Math.min(s.lf, la.length) - 1], bf = ba[Math.min(s.bf, ba.length) - 1];
    var x = fr[1], y = fr[2], dir = s.dir, p = [];
    var bodyY = s.pos === 1 ? 9 : 8;
    if (s.pos === 2) {
      if (s.bid === 'prone') bodyY = s.bf > 9 ? -2 : 14 - s.bf;
      else bodyY = 9;
      if (s.bid === 'pronemove') bodyY = 0;
    }
    if (s.bid === 'getup') bodyY = s.bf > 18 ? 8 : 4;
    LEG_POINTS.forEach(function (k) { p[k] = [x + dir * lf[k][0], y + lf[k][1]]; });
    BODY_POINTS.forEach(function (k) { p[k] = [x + dir * bf[k][0], p[6][1] + bodyY + bf[k][1]]; });
    // the head and the arms toward the aim (the arms not in a roll)
    var ax = fr[4], ay = fr[5];
    if (!ax && !ay) { ax = x + dir * 100; ay = y - 10; }
    function toward(k, len) {
      var dx = p[k][0] - ax, dy = p[k][1] - ay, l = Math.hypot(dx, dy) || 1;
      return [dx / l * len, dy / l * len];
    }
    var rn = toward(12, 0.1);
    p[12] = [p[9][0] - dir * rn[1], p[9][1] + dir * rn[0]];
    if (s.bid !== 'roll' && s.bid !== 'rollback') {
      var a1 = toward(15, s.bid === 'throw' ? -5 : -7);
      p[15] = [p[16][0] + a1[0], p[16][1] + a1[1]];
      var a2 = toward(19, s.bid === 'throw' ? -6 : -8);
      p[19] = [p[16][0] + a2[0], p[16][1] - 4 + a2[1]];
    }
    return p;
  };

  // the parts on the skeleton (RenderGostek: from p1 toward p2, the centre, the mirror for the left):
  // for each its picture, its colour and the matrix that puts it (a, b, c, d, e, f of a 2D transform)
  // wp: the weapons the soldier has at this moment ({w: in the hands, w2: on the back, ammo, fired: a shot
  // a moment ago}), drawn in the game's order: the one on the back first, the one in the hands before the
  // right arm, its clip while there is ammo, the flash of a shot
  Gostek.prototype.parts = function (p, dir, jets, wp, inHand) {
    var self = this, out = [];
    var back = wp && WEAPONS[wp.w2], hands = wp && WEAPONS[wp.w];
    if (back && back.s) this.place(out, p, dir, 'w:' + back.img, 'w:' + back.img2, 5, 10, back.s[0], back.s[1], 1, 0, 'none');
    PARTS.forEach(function (part, k) {
      // the grenades on the belt (GostekGraphics: Frag_Grenade1..5 on the hip), then the weapon in the hands
      if (k === PART_RIGHT_ARM && wp && wp.nades > 0) {
        for (var g = 0; g < Math.min(5, wp.nades - (inHand ? 1 : 0)); g++) self.place(out, p, dir, 'w:frag-grenade', 'w:frag-grenade', 5, 6, 0.5, 0.1, 0, 0, 'none');
      }
      if (k === PART_RIGHT_ARM && hands) {
        var p2 = hands.p2 || 15;
        self.place(out, p, dir, 'w:' + hands.img, 'w:' + hands.img2, 16, p2, hands.c[0], hands.c[1], 1, 0, 'none');
        if (hands.clip && wp.ammo > 0) self.place(out, p, dir, 'w:' + hands.clip, 'w:' + hands.clip2, 16, 15, hands.c[0], hands.c[1], 1, 0, 'none');
        if (hands.fire && wp.fired) self.place(out, p, dir, 'w:' + hands.fire, 'w:' + hands.fire, 16, 15, hands.f[0], hands.f[1], 0, 0, 'none');
      }
      var name = jets && part.jet ? part.jet : part.img;
      self.place(out, p, dir, name, name + '2', part.p1, part.p2, part.cx, part.cy, part.flip, part.flex, part.col);
      if (k === PART_RIGHT_ARM && inHand) {
        var grenade = inHand === 51 ? 'w:cluster-grenade' : 'w:frag-grenade';
        self.place(out,p,dir,grenade,grenade,15,16,.5,.5,0,0,'none');
      }
    });
    return out;
  };

  // one part (RenderGostek: from p1 toward p2, its centre, mirrored for the left - by its own mirrored
  // picture when it has one, else flipped)
  Gostek.prototype.place = function (out, p, dir, name, name2, p1, p2, cx, cy0, flip, flex, col) {
    var cy = cy0, sx = 1, sy = 1;
    if (dir !== 1) {
      if (flip) { cy = 1 - cy0; name = name2; } else sy = -1;
    }
    var img = this.imgs[name];
    if (!img) return;
    var x1 = p[p1][0], y1 = p[p1][1], x2 = p[p2][0], y2 = p[p2][1];
    var r = Math.atan2(y2 - y1, x2 - x1);
    var w = img.width * GOSTEK_SCALE, h = img.height * GOSTEK_SCALE;
    var cxp = cx * w, cyp = cy * h;
    if (flex > 0) sx = Math.min(1.5, Math.hypot(x2 - x1, y2 - y1) / flex);
    var c = Math.cos(r), s = Math.sin(r);
    var m0 = c * sx, m3 = -s * sy, m1 = s * sx, m4 = c * sy;
    var m6 = x1 - cyp * m3 - cxp * m0, m7 = (y1 + 1) - cyp * m4 - cxp * m1;
    out.push({ name: name, col: col, m: [m0, m1, m3, m4, m6, m7], w: w, h: h });
  };

  // the pictures of the shots a demo has (weapons-gfx, as 'w:<name>') and of the explosions and the flames
  // (sparks-gfx/explosion and /flames, as 's:explode<n>' and 's:flame<n>'), once
  Gostek.prototype.loadShots = function (styles) {
    var self = this, jobs = [], names = { 'frag-grenade': 1 };
    function one(key, kind, file) {
      if (self.imgs[key] !== undefined) return;
      self.imgs[key] = null;
      jobs.push(loadAsset(self.base, kind, file, true).then(function (c) { self.imgs[key] = c; }));
    }
    Object.keys(styles).forEach(function (k) {
      if (k.indexOf('img:') === 0) names[k.slice(4)] = 1;
      else (SHOT_IMGS[k] || []).forEach(function (n) { names[n] = 1; });
    });
    Object.keys(names).forEach(function (n) { one('w:' + n, 'weapon', n + '.png'); });
    for (var i = 1; i <= 16; i++) {
      if (styles.boom) one('s:explode' + i, 'spark', 'explosion|explode' + i + '.png');
      if (styles.flame) one('s:flame' + i, 'spark', 'flames|explode' + i + '.png');
    }
    return Promise.all(jobs);
  };

  // the pictures of the weapons a demo has (weapons-gfx, as 'w:<name>'), once
  Gostek.prototype.loadWeapons = function (nums) {
    var self = this, jobs = [];
    nums.forEach(function (n) {
      var W = WEAPONS[n];
      if (!W) return;
      [W.img, W.img2, W.clip, W.clip2, W.fire].forEach(function (f) {
        if (!f || self.imgs['w:' + f] !== undefined) return;
        self.imgs['w:' + f] = null;
        jobs.push(loadAsset(self.base, 'weapon', f + '.png', true).then(function (c) { self.imgs['w:' + f] = c; }));
      });
    });
    return Promise.all(jobs);
  };

  // with the 2D canvas (no WebGL)
  Gostek.prototype.draw = function (ctx, parts, colors) {
    var self = this;
    parts.forEach(function (q) {
      var img = self.tint(q.name, q.hex || colors[q.col] || '#ffffff');
      if (!img) return;
      ctx.save();
      ctx.globalAlpha = q.a === undefined ? 1 : q.a;
      ctx.transform(q.m[0], q.m[1], q.m[2], q.m[3], q.m[4], q.m[5]);
      ctx.drawImage(img, 0, 0, q.w, q.h);
      ctx.restore();
    });
  };

  // as quads of WebGL, the colour multiplied in as the game's vertex colour
  Gostek.prototype.quads = function (mapgl, parts, colors, out) {
    var self = this;
    if (!this.tex || this.tex.gl !== mapgl) this.tex = { gl: mapgl };
    parts.forEach(function (q) {
      var t = self.tex[q.name];
      if (!t) t = self.tex[q.name] = mapgl.texture(self.imgs[q.name], false, true);
      var m = q.m, w = q.w, h = q.h, rgb = hexRgb(q.hex || colors[q.col] || '#ffffff');
      out.push({
        tex: t, col: [rgb[0] / 255, rgb[1] / 255, rgb[2] / 255], a: q.a,
        c: [m[4], m[5], m[0] * w + m[4], m[1] * w + m[5], m[0] * w + m[2] * h + m[4], m[1] * w + m[3] * h + m[5], m[2] * h + m[4], m[3] * h + m[5]]
      });
    });
  };

  // ---------------- the jets' smoke and flame ----------------

  // Control.pas: while the jets burn, from each foot a puff of smoke one tick in 8 (with the soldier's
  // speed) and a flame one tick in 7 (away from the leg); Sparks.pas: they fall with GRAV / 1.4 and slow by
  // 0.998 a tick, the smoke lives 75 ticks (alpha life + 10), the flame 40 (alpha 5 life, turned by life degrees)
  var SPARK_GRAV = 0.06 / 1.4, SPARK_DAMP = 0.998, JET_COLOR = '#ffe14d';

  // the same "random" number for the same tick every time (the replay can be wound back and forth)
  function chance(t, n) {
    var h = Math.imul(t + 1, 374761393) ^ Math.imul(n + 7, 668265263);
    h = Math.imul(h ^ (h >>> 13), 1274126177);
    return ((h ^ (h >>> 16)) >>> 0) / 4294967296;
  }

  Gostek.prototype.sparks = function (frames, tl) {
    var out = [];
    if (!this.imgs['spark:smoke'] && !this.imgs['spark:jetfire']) return out;
    for (var i = 0; i < frames.length; i++) {
      if (!tl[i].jet) continue;
      // the skeleton is the one of the tick before (ControlSprite runs before the pose)
      var p = this.pose(frames, tl, i > 0 ? i - 1 : i), cur = frames[i], nx = frames[i + 1];
      var vx = 0, vy = 0, t = cur[0];
      if (nx && nx[0] - t === 1 && !jumpBreak(cur, nx)) { vx = nx[1] - cur[1]; vy = nx[2] - cur[2]; }
      [[1, 5, 4], [2, 6, 3]].forEach(function (f, n) {
        var x = p[f[0]][0] - 1, y = p[f[0]][1] + 3;
        if (chance(t, n * 2) < 1 / 8) out.push({ t: t, smoke: true, x: x, y: y, vx: vx, vy: vy, life: 75 });
        if (chance(t, n * 2 + 1) < 1 / 7) {
          var bx = p[f[1]][0] - p[f[2]][0], by = p[f[1]][1] - p[f[2]][1], l = Math.hypot(bx, by) || 1;
          out.push({ t: t, smoke: false, x: x, y: y, vx: -0.5 * bx / l, vy: -0.5 * by / l, life: 40 });
        }
      });
    }
    return out;
  };

  // the sparks alive at tick t, as pictures for draw() or quads()
  Gostek.prototype.sparkParts = function (list, t, out) {
    var lo = 0, hi = list.length;
    while (lo < hi) {
      var mid = (lo + hi) >> 1;
      if (list[mid].t < t - 75) lo = mid + 1; else hi = mid;
    }
    for (var i = lo; i < list.length && list[i].t <= t; i++) {
      var s = list[i], age = t - s.t, life = s.life - age;
      if (life <= 0) continue;
      var img = this.imgs[s.smoke ? 'spark:smoke' : 'spark:jetfire'];
      if (!img) continue;
      var x = s.x, y = s.y, vx = s.vx, vy = s.vy, n = Math.floor(age);
      for (var k = 0; k < n; k++) {
        vy += SPARK_GRAV;
        x += vx;
        y += vy;
        vx *= SPARK_DAMP;
        vy *= SPARK_DAMP;
      }
      x += vx * (age - n);
      y += (vy + SPARK_GRAV) * (age - n);
      var w = img.width * GOSTEK_SCALE, h = img.height * GOSTEK_SCALE;
      if (s.smoke) {
        out.push({ name: 'spark:smoke', hex: '#ffffff', a: Math.min(1, (life + 10) / 255), m: [1, 0, 0, 1, x, y], w: w, h: h });
      } else {
        var r = life * Math.PI / 180, c = Math.cos(r), sn = Math.sin(r);
        out.push({ name: 'spark:jetfire', hex: JET_COLOR, a: Math.min(1, life * 5 / 255), m: [c, sn, -sn, c, x, y], w: w, h: h });
      }
    }
    return out;
  };

  // ---------------- the weather ----------------

  // The game makes its weather of sparks (WeatherEffects.pas, Sparks.pas): every 17 ticks a row of 8 pictures of
  // sparks-gfx (rain.png, sand.png, snow.png: 576 px, 128 units at the game's scale of 1 / 4.5) above the camera, white
  // at alpha 105, moving as sparks do (GRAV / 1.4, 0.998 a tick) from (0, 12) the rain, (10, 7) the sand and (1, 2) the
  // snow, drawn in the pass of the sparks: after the soldiers, before the sceneries of level 1 and the front polygons
  // (GameRendering.pas). A camera that moves fast leaves those pictures behind: squares of weather, and the ground it
  // shows gets its weather only with the next rows. Here the pieces of the game's pictures (each streak, grain and
  // flake) are laid out once on a texture that repeats without a seam, and the weather is that texture in layers fixed
  // to the world, over the whole view in every frame: nothing is left behind by a jump of the camera, a zoom or a resize.
  // s: the size of a layer (1 the game's), v: its speed (units a tick), a: its alpha (times the game's 105), sway: the
  // wind's swing [x units, x ticks, y units, y ticks]; density: pieces of the game's picture per its area; slant: the
  // streaks lean the way the rain falls; flipY: the pieces may be turned upside down (not the rain: dark on top); zoom:
  // zoomed out further, the weather keeps its size on the screen (WEATHER_ZOOM; the grains of sand would be dust sooner).
  // Three layers of sizes that never line up (each repeats, together they do not), the smaller ones slower and fainter.
  var WEATHER = {
    1: { name: 'rain', icon: 'cloud-rain', pieces: 11, density: 0.26, slant: true, layers: [
      { s: 1, v: [1, 12.5], a: 1 },
      { s: 0.83, v: [0.9, 11.2], a: 0.8 },
      { s: 0.69, v: [0.8, 10], a: 0.6 }] },
    2: { name: 'sand', icon: 'wind', pieces: 207, density: 0.22, flipY: true, zoom: 1.6, layers: [
      { s: 1, v: [9.6, 7.6], a: 1, sway: [34, 260, 10, 150] },
      { s: 0.84, v: [8.8, 7], a: 0.8, sway: [30, 230, 9, 170] },
      { s: 0.71, v: [8.2, 6.4], a: 0.65, sway: [26, 210, 8, 190] }] },
    3: { name: 'snow', icon: 'snowflake', pieces: 84, density: 0.55, flipY: true, layers: [
      { s: 1, v: [0.95, 2.8], a: 1, sway: [12, 200, 0, 1] },
      { s: 0.8, v: [0.8, 2.3], a: 0.85, sway: [9, 250, 0, 1] },
      { s: 0.62, v: [0.62, 1.8], a: 0.7, sway: [7, 170, 0, 1] }] }
  };
  var WEATHER_ALPHA = 105 / 255, WEATHER_KEY = 'zs-replay-weather';
  // the texture: 1024 texels at the pictures' 4.5 a unit (227.6 units a repeat; a power of two for WebGL 1)
  var WEATHER_TEXELS = 1024, WEATHER_PERIOD = WEATHER_TEXELS / 4.5, WEATHER_PICTURE = 576;
  // zoomed out further than this, the weather keeps its size on the screen (smaller it would be dust, not rain)
  var WEATHER_ZOOM = 1;

  var motionQuery = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
  function lessMotion() { return !!(motionQuery && motionQuery.matches); }

  // the same "random" numbers every time (mulberry32): the weather's texture is the same on every visit
  function seeded(seed) {
    return function () {
      seed = (seed + 0x6D2B79F5) | 0;
      var t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  // the pieces of a picture of the weather (the drawn pixels that touch: a streak, a grain, a flake), each with only
  // its own pixels, side by side on a sheet: {sheet, pieces: [{x, y, w, h}], count, area}
  function cutPieces(src) {
    var w = src.width, h = src.height, px = src.getContext('2d').getImageData(0, 0, w, h).data;
    var label = new Int32Array(w * h), stack = new Int32Array(w * h), boxes = [];
    for (var i = 0; i < w * h; i++) {
      if (label[i] || !px[4 * i + 3]) continue;
      var id = boxes.length + 1, n = 0, x0 = w, y0 = h, x1 = 0, y1 = 0;
      label[i] = id;
      stack[n++] = i;
      while (n) {
        var j = stack[--n], x = j % w, y = (j - x) / w;
        if (x < x0) x0 = x;
        if (x > x1) x1 = x;
        if (y < y0) y0 = y;
        if (y > y1) y1 = y;
        if (x > 0 && !label[j - 1] && px[4 * j - 1]) { label[j - 1] = id; stack[n++] = j - 1; }
        if (x < w - 1 && !label[j + 1] && px[4 * j + 7]) { label[j + 1] = id; stack[n++] = j + 1; }
        if (y > 0 && !label[j - w] && px[4 * (j - w) + 3]) { label[j - w] = id; stack[n++] = j - w; }
        if (y < h - 1 && !label[j + w] && px[4 * (j + w) + 3]) { label[j + w] = id; stack[n++] = j + w; }
      }
      boxes.push({ x: x0, y: y0, w: x1 - x0 + 1, h: y1 - y0 + 1 });
    }
    return sheetOf(boxes, function (b, k, out, ow, ox, oy) {
      for (var yy = 0; yy < b.h; yy++) {
        for (var xx = 0; xx < b.w; xx++) {
          var s = (b.y + yy) * w + b.x + xx;
          if (label[s] !== k + 1) continue;
          var d = 4 * ((oy + yy) * ow + ox + xx);
          out[d] = px[4 * s]; out[d + 1] = px[4 * s + 1]; out[d + 2] = px[4 * s + 2]; out[d + 3] = px[4 * s + 3];
        }
      }
    }, w * h);
  }

  // the pieces in rows on a sheet of their own (2 texels apart); paint(box, k, rgba, sheet width, x, y) gives the pixels
  function sheetOf(boxes, paint, area) {
    var ow = WEATHER_PICTURE, x = 0, y = 0, row = 0, at = [];
    boxes.forEach(function (b) {
      if (x + b.w > ow) { x = 0; y += row + 2; row = 0; }
      at.push({ x: x, y: y, w: b.w, h: b.h });
      x += b.w + 2;
      row = Math.max(row, b.h);
    });
    var c = document.createElement('canvas');
    c.width = ow;
    c.height = Math.max(1, y + row);
    var g = c.getContext('2d'), data = g.createImageData(c.width, c.height);
    boxes.forEach(function (b, k) { paint(b, k, data.data, ow, at[k].x, at[k].y); });
    g.putImageData(data, 0, 0);
    return { sheet: c, pieces: at, count: boxes.length, area: area };
  }

  // without the game's picture (a server with no sparks-gfx): pieces drawn as the picture has them (the analysis of
  // rain.png, sand.png and snow.png: 4-5 texels wide streaks of 32-131, dark on top; grains and flakes of 4 texels)
  function drawnPieces(type) {
    var rnd = seeded(97 + type), boxes = [], cols = [];
    var streaks = [90, 99, 85, 85, 122, 63, 131, 99, 58, 36, 32];
    for (var i = 0; i < WEATHER[type].pieces; i++) {
      var r = rnd();
      if (type === 1) {
        boxes.push({ w: 4 + (i % 2), h: streaks[i % streaks.length] });
        cols.push([54 + 20 * r, 62 + 24 * r, 61 + 24 * r]);
      } else {
        var big = rnd() < 0.15 ? 1 : 0;
        boxes.push({ w: 4 + big, h: 4 + big });
        // sand: dark grains (11..140, most dark); snow: white flakes, a few grey
        var c = type === 2 ? 11 + 129 * r * r * r : (r < 0.8 ? 255 : 143 + 97 * rnd());
        cols.push([c, c, type === 2 ? c * 0.92 : c]);
      }
    }
    return sheetOf(boxes, function (b, k, out, ow, ox, oy) {
      var top = cols[k];
      for (var yy = 0; yy < b.h; yy++) {
        // a streak from its colour on top to (95, 111, 109) below; a grain or a flake one colour
        var f = type === 1 && b.h > 1 ? yy / (b.h - 1) : 0;
        for (var xx = 0; xx < b.w; xx++) {
          var d = 4 * ((oy + yy) * ow + ox + xx);
          out[d] = top[0] + (95 - top[0]) * f;
          out[d + 1] = top[1] + (111 - top[1]) * f;
          out[d + 2] = top[2] + (109 - top[2]) * f;
          out[d + 3] = 255;
        }
      }
    }, WEATHER_PICTURE * WEATHER_PICTURE);
  }

  // the texture of a weather: its pieces as dense as the game's picture times the weather's density, one in each of
  // as many cells of a grid in a random order (even, not in clumps), turned at random, each drawn again across every
  // edge it crosses so the texture repeats without a seam
  function layWeather(set, type) {
    var W = WEATHER[type], N = WEATHER_TEXELS, rnd = seeded(7919 * type + 17);
    var count = Math.max(1, Math.round(W.density * set.count * N * N / set.area));
    var side = Math.ceil(Math.sqrt(count)), cell = N / side, cells = [];
    for (var i = 0; i < side * side; i++) cells.push(i);
    for (i = cells.length - 1; i > 0; i--) {
      var j = Math.floor(rnd() * (i + 1)), tmp = cells[i];
      cells[i] = cells[j];
      cells[j] = tmp;
    }
    var c = document.createElement('canvas');
    c.width = c.height = N;
    var g = c.getContext('2d');
    for (i = 0; i < count; i++) {
      var p = set.pieces[Math.floor(rnd() * set.pieces.length)], cx = cells[i] % side, cy = (cells[i] - cx) / side;
      var x = Math.floor((cx + rnd()) * cell - p.w / 2), y = Math.floor((cy + rnd()) * cell - p.h / 2);
      x = ((x % N) + N) % N;
      y = ((y % N) + N) % N;
      var fx = rnd() < 0.5, fy = !!W.flipY && rnd() < 0.5;
      for (var ox = 0; ox >= -N; ox -= N) {
        for (var oy = 0; oy >= -N; oy -= N) {
          if (x + ox + p.w <= 0 || y + oy + p.h <= 0) continue;
          g.setTransform(fx ? -1 : 1, 0, 0, fy ? -1 : 1, x + ox + (fx ? p.w : 0), y + oy + (fy ? p.h : 0));
          g.drawImage(set.sheet, p.x, p.y, p.w, p.h, 0, 0, p.w, p.h);
        }
      }
    }
    return c;
  }

  // the textures of the weathers, made once a page (the game's picture from the viewer's source of files, else drawn):
  // the canvas, null while it is made; done (optional) is called once it is there
  var weatherTextures = {};
  function weatherTexture(base, type, done) {
    var key = (base || '') + '|' + type, entry = weatherTextures[key];
    if (!entry) {
      entry = weatherTextures[key] = { canvas: null, waiting: [] };
      (base ? loadAsset(base, 'spark', WEATHER[type].name + '.png', false) : Promise.resolve(null)).then(function (img) {
        var set = null;
        try { if (img && img.width && img.height) set = cutPieces(img); } catch (e) { set = null; }
        if (!set || !set.count) set = drawnPieces(type);
        entry.canvas = layWeather(set, type);
      }).catch(function () {
        try { entry.canvas = layWeather(drawnPieces(type), type); } catch (e) { entry.canvas = null; }
      }).then(function () {
        var waiting = entry.waiting;
        entry.waiting = null;
        waiting.forEach(function (f) { f(); });
      });
    }
    if (!entry.canvas && done && entry.waiting && entry.waiting.indexOf(done) < 0) entry.waiting.push(done);
    return entry.canvas;
  }

  // where a layer's weather has moved by tick t (axis 0: x, 1: y): its speed and the swing of the wind
  function weatherAt(layer, axis, t, k) {
    var s = layer.sway, at = layer.v[axis] * t;
    return s && s[2 * axis] ? at + s[2 * axis] * Math.sin(2 * Math.PI * t / s[2 * axis + 1] + 1.7 * k + axis) : at;
  }

  // ---------------- the viewer ----------------

  function Viewer(box) {
    this.box = box;
    this.normalZoom = 2.2;
    this.glCanvas = box.querySelector('canvas.rp-gl');
    this.canvas = box.querySelector('canvas.rp-ov');
    this.ctx = this.canvas.getContext('2d');
    this.msg = box.querySelector('.rp-msg');
    this.L = JSON.parse(box.getAttribute('data-labels') || '{}');
    this.meta = JSON.parse(box.getAttribute('data-tracks') || '[]');
    this.cps = parseCps(box.getAttribute('data-cps'));
    this.geoUrl = box.getAttribute('data-geo') || '';
    this.pmsUrl = box.getAttribute('data-pms') || '';
    this.assets = box.getAttribute('data-assets') || '';
    // a demo (.sdm) instead of the replays: its address, or a file the page hands over (data-demo-pick)
    this.demoUrl = box.getAttribute('data-demo') || '';
    // the demos of runs side by side: [{url, label, color}] (each one runner)
    this.demoList = JSON.parse(box.getAttribute('data-demos') || '[]');
    this.demoPick = box.hasAttribute('data-demo-pick');
    this.demoPlayer = +(box.getAttribute('data-player') || 0);
    this.libs = [box.getAttribute('data-sdm-js'), box.getAttribute('data-physics-js')].filter(Boolean);
    if (box.dataset.codepage) window.ZsDemoCodepage = +box.dataset.codepage;
    if (this.demoUrl || this.demoPick || this.demoList.length) this.meta = [];
    this.tracks = [];
    this.layers = null;
    this.gl = null;
    this.gostek = null;
    this.bounds = null;
    this.spawns = [];
    this.opt = { types: false, edges: false, scenery: true };
    // the map's weather is shown unless it was switched off in this browser
    var keptWeather = null;
    try { keptWeather = localStorage.getItem(WEATHER_KEY); } catch (ignored) {}
    this.weatherOn = keptWeather !== '0';
    this.hiddenObjects = hiddenObjectGroups();
    this.t = 0;
    this.len = 0;
    this.playing = false;
    this.speed = 1;
    this.follow = this.meta.length > 0;
    this.raw = false;
    this.cam = { x: 0, y: 0, z: 1 };
    this.last = 0;
    this.frameRequest = 0;
    this.canvas.tabIndex = 0;
    // the ring of the focus only for a visitor who came with the Tab key, not after a click on the map
    // (Space then pauses the replay: Chrome would draw the ring from that key on)
    var canvas = this.canvas;
    canvas.addEventListener('pointerdown', function () { canvas.classList.add('rp-pointer'); });
    canvas.addEventListener('blur', function () { canvas.classList.remove('rp-pointer'); });
    // a widget of its own keys (replay-controls.js), named with them for a screen reader
    this.canvas.setAttribute('role', 'application');
    var words = this.box.dataset.liveJs ? this.L.canvas_live : this.L.canvas;
    if (words) this.canvas.setAttribute('aria-label', words);
    this.loads = newLoads();
    // the published teleports and launch pads of the map (?p=api&f=teles)
    this.teles = null;
    if (box.getAttribute('data-teles')) this.loadTeles(box.getAttribute('data-teles'));
    this.load();
  }

  // the signal the downloads started now go with
  Viewer.prototype.loadSignal = function () { return this.loads ? this.loads.signal : undefined; };

  // the page goes away or another demo takes the viewer's place: its downloads (and the reading of a demo)
  // stop; a viewer stopped before it was ready is started again if the page comes back (start)
  Viewer.prototype.stopLoads = function () {
    if (!this.loads) return;
    if (this.loading) this.interrupted = true;
    this.loads.abort();
    this.loads = newLoads();
    // the demo of a run that already plays is forgotten too: joinWorld reads it from the beginning
    this.tracks.forEach(function (tr) { if (tr.meta.worldDemo && !tr.world) tr.meta.worldJob = tr.meta.worldLoading = null; });
  };

  // ms: how long it stays; without it until the next message
  var SAY_MS = 5000;
  Viewer.prototype.say = function (text, ms) {
    var self = this;
    clearTimeout(this.sayTimer);
    this.msg.textContent = text || '';
    this.msg.style.display = text ? '' : 'none';
    if (text && ms) this.sayTimer = setTimeout(function () { self.say(''); }, ms);
  };

  Viewer.prototype.load = function () {
    var self = this;
    if (this.box.dataset.liveJs) {
      this.live = true;
      this.gostek = new Gostek(this.assets);
      Promise.all([import(new URL(this.box.dataset.liveJs,document.baseURI).href),this.gostek.load(),Promise.all(this.libs.map(loadScript))])
        .then(function (loaded) { loaded[0].startLive(self); }).catch(function () { self.say(self.L.failed); });
      return;
    }
    if (this.demoUrl || this.demoPick || this.demoList.length) return this.loadDemoMode();
    var signal = this.loadSignal();
    this.loading = true;
    var jobs = [this.loadMap(signal)];
    this.meta.forEach(function (m) { jobs.push(self.fetchTrack(m, signal)); });
    if (this.assets && this.meta.length) {
      this.gostek = new Gostek(this.assets);
      jobs.push(this.gostek.load());
    }
    Promise.all(jobs).then(function (res) {
      stillWanted(signal);
      self.loading = false;
      var mapOk = res[0];
      self.tracks = res.slice(1, 1 + self.meta.length).filter(Boolean);
      if (self.meta.length && !res[1]) { self.say(self.L.failed); return; }
      if (!mapOk && !self.tracks.length) { self.say(self.L.nomap); return; }
      self.absent = self.meta.filter(function (m, i) { return !res[1 + i]; }).map(runLabel);
      self.tracks.forEach(function (tr) { self.prepare(tr); self.joinWorld(tr); });
      self.say(mapOk ? '' : self.L.nomap, SAY_MS);
      self.len = self.tracks.reduce(function (a, tr) { return Math.max(a, tr.len); }, 0);
      self.ui();
      self.resize();
      self.fit();
      if (self.follow && self.tracks.length) self.centerOn(self.tracks[0], 0);
      self.loop();
    }).catch(function () {
      if (signal && signal.aborted) return;
      self.loading = false;
      self.say(self.L.failed);
    });
  };

  // a run in a message, as the legend names it
  function runLabel(meta) { return meta.label || '#' + meta.run; }

  // ---------------- a demo ----------------

  // a script loaded once and shared by everyone who waits for it; one that failed (the network away for a while) is
  // forgotten before its callers hear of it, so the next call (another file picked, a new viewer) tries again
  var scriptJobs = new Map();
  function loadScript(src) {
    if (scriptJobs.has(src)) return scriptJobs.get(src);
    var job = new Promise(function (ok, bad) {
      var s = document.createElement('script');
      s.src = src;
      s.onload = function () { ok(); };
      s.onerror = function () { s.remove(); bad(new Error(src)); };
      document.head.appendChild(s);
    });
    scriptJobs.set(src, job);
    job.catch(function () { if (scriptJobs.get(src) === job) scriptJobs.delete(src); });
    return job;
  }

  var PALETTE = ['#38bdf8', '#f59e0b', '#a3e635', '#f472b6', '#c084fc', '#fb7185', '#2dd4bf', '#facc15'];

  // the demo of the page's address, or the file the page hands over (event zs-demo, detail: ArrayBuffer)
  Viewer.prototype.loadDemoMode = function () {
    var self = this, signal = this.loadSignal();
    var libs = Promise.all(this.libs.map(loadScript));
    var bytes;
    this.loading = true;
    // a run's demo that cannot be had is left out, unless the downloads were stopped
    function orNull() { stillWanted(signal); return null; }
    if (this.demoList.length) {
      bytes = Promise.all(this.demoList.map(function (d) { return fetchBuffer(d.url, signal).catch(orNull); }));
    } else if (this.demoUrl) {
      bytes = fetchBuffer(this.demoUrl, signal);
    } else {
      // kept, to be read again if the page comes back before it was shown (start: pageshow)
      bytes = new Promise(function (ok) { self.box.addEventListener('zs-demo', function (e) { self.picked = e.detail; ok(e.detail); }, { once: true }); });
      this.say(this.L.pick || '');
    }
    this.gostek = this.assets ? new Gostek(this.assets) : null;
    var gJob = this.gostek ? this.gostek.load() : Promise.resolve(false);
    Promise.all([libs, bytes]).then(function (r) {
      stillWanted(signal);
      self.say(self.L.loading);
      if (!self.demoList.length) return window.ZsDemo.parseAsync(r[1], signal);
      // the runs' demos: each read, the first one leads (its map, its clock)
      return Promise.all(r[1].map(function (b) { return b ? window.ZsDemo.parseAsync(b, signal).catch(orNull) : null; }))
        .then(function (list) {
          if (!list[0]) throw new Error('primary run demo unavailable');
          self.demos = [];
          self.absent = self.demoList.filter(function (m, i) { return !list[i]; }).map(runLabel);
          list.forEach(function (d, i) { if (d) self.demos.push({ demo: d, sum: window.ZsDemo.summary(d), meta: self.demoList[i] }); });
          return self.demos[0].demo;
        });
    }).then(function (demo) {
      stillWanted(signal);
      self.demo = demo;
      self.demoSum = window.ZsDemo.summary(demo);
      if (!self.pmsUrl && self.assets && self.demoSum.map) {
        self.pmsUrl = self.assets + '&kind=pms&name=' + encodeURIComponent(self.demoSum.map + '.pms');
      }
      return Promise.all([self.loadMap(signal), gJob]);
    }).then(function (r) {
      stillWanted(signal);
      self.loading = false;
      var mapOk = r[0];
      self.texts = window.ZsDemo.texts(self.demo);
      // the shots in the air and the pictures of the weapons the players have (they show once loaded)
      if (self.gostek && self.gostek.ready) {
        var nums = {};
        (self.demos ? self.demos.map(function (d) { return d.demo; }) : [self.demo]).forEach(function (dm) {
          var W = demoWeapons(dm);
          Object.keys(W).forEach(function (n) { W[n].forEach(function (e) { nums[e.w] = 1; nums[e.w2] = 1; }); });
        });
        self.gostek.loadWeapons(Object.keys(nums).map(Number)).then(function () { self.invalidate(); });
      }
      self.choosePlayers(self.demoPlayer);
      if (!self.tracks.length) { self.say(self.L.failed); return; }
      self.say(mapOk ? '' : self.demoPick ? self.L.nomapOwn : self.L.nomap, SAY_MS);
      self.ui();
      self.resize();
      self.fit();
      var focus = self.tracks[self.fi || 0];
      self.t = focus.frames[0][0];
      if (self.follow) self.centerOn(focus, self.t);
      self.loop();
    }).catch(function (e) {
      if (signal && signal.aborted) return;
      self.loading = false;
      self.say(self.L.failed);
      if (window.console) console.error(e);
    });
  };

  // the players shown: one (its number) or all who moved; each simulated with the game's physics
  Viewer.prototype.choosePlayers = function (num) {
    var self = this, sum = this.demoSum;
    if (this.demos) {
      this.tracks = [];
      this.demos.forEach(function (d, i) {
        var movers = d.sum.players.filter(function (x) { return x.moves > 0; });
        var p = movers.find(function (x) { return x.num === d.sum.firstCamera; }) || movers[0];
        var tr = p && self.demoTrack(p, d.meta.color || PALETTE[i % PALETTE.length], d.demo, d.meta.label);
        if (!tr && !i) throw new Error('primary run track unavailable');
        if (tr) { Object.assign(tr.meta, d.meta); self.tracks.push(tr); }
      });
      this.len = this.tracks.reduce(function (a, tr) { return Math.max(a, tr.len); }, 0);
      this.follow = this.tracks.length > 0;
      return;
    }
    var list = sum.players.filter(function (p) { return p.moves > 0; });
    var was = this.tracks[this.fi || 0] && this.tracks[this.fi || 0].meta.num;
    var world=this.demo._world || (this.demo._world=this.demoWorld(this.demo,0));
    if (!world.soldiers) world.soldiers = list.map(function (p, i) {
      var color = PALETTE[i % PALETTE.length];
      // Soldat can force the team shirt. The replay dummy's trousers retain its track colour.
      if (window.ZsDemo.isReplayBot(p))
        color = p.pants === 0xff00ffff ? '#00ffff' : '#ff00ff';
      return self.demoTrack(p, color);
    }).filter(Boolean);
    this.tracks=world.soldiers.filter(function (tr) { return !num || tr.meta.num===num; });
    this.len = this.tracks.reduce(function (a, tr) { return Math.max(a, tr.len); }, 0);
    this.follow = this.tracks.length > 0;
    // the camera stays on the player it followed when the others come or go
    this.fi = Math.max(0, this.tracks.findIndex(function (tr) { return tr.meta.num === (was || sum.firstCamera); }));
  };

  // the weapons and the shots of a demo, read once
  function demoWeapons(demo) {
    if (!demo._wpn) demo._wpn = window.ZsDemo.weapons ? window.ZsDemo.weapons(demo) : {};
    return demo._wpn;
  }
  function demoShots(demo) {
    if (!demo._shots) demo._shots = window.ZsDemo.bullets ? window.ZsDemo.bullets(demo) : [];
    return demo._shots;
  }

  Viewer.prototype.demoWorld = function (demo, offset) {
    var shots = demoShots(demo).map(function (b) {
      return Object.assign({}, b, {tick: b.tick - offset});
    });
    this.loadShotSprites(shots);
    if (!demo._fieldTracks) demo._fieldTracks = window.ZsDemo.fieldTracks(demo);
    var teams = {};
    var roster=window.ZsDemo.summary(demo);
    roster.players.forEach(function (player) { teams[player.num] = player.team; });
    return {offset: offset, kits: window.ZsDemo.kitTracks(demo), field: demo._fieldTracks, shots: shots, teams: teams, roster:roster.history};
  };

  Viewer.prototype.loadShotSprites = function (shots) {
    var self=this;
    if (shots.length && this.gostek) {
      var styles = {};
      shots.forEach(function (b) {
        var st = shotStyle(b.w);
        if (!st) return;
        styles[st.k] = 1;
        if (st.img) styles['img:' + st.img] = 1;
        if (st.boom) styles.boom = 1;
      });
      this.gostek.loadShots(styles).then(function () { self.invalidate(); });
    }
  };

  // when a player of a demo holds a flag, as [{tick, on}] from the flags' tracks: the polygons only for
  // flaggers, and those not for them, let the simulated soldier through or not by it
  function flagHolding(demo, num) {
    if (!demo._fieldTracks) demo._fieldTracks = window.ZsDemo.fieldTracks(demo);
    var samples = [];
    demo._fieldTracks.forEach(function (track, i) {
      track.forEach(function (s) { samples.push({ tick: s.tick, flag: i, holds: s.style >= 1 && s.style <= 3 && s.holder === num }); });
    });
    samples.sort(function (a, b) { return a.tick - b.tick; });
    var held = {}, changes = [], on = false;
    for (var i = 0; i < samples.length; i++) {
      held[samples[i].flag] = samples[i].holds;
      if (i + 1 < samples.length && samples[i + 1].tick === samples[i].tick) continue;
      var now = Object.keys(held).some(function (k) { return held[k]; });
      if (now !== on) { changes.push({ tick: samples[i].tick, on: now }); on = now; }
    }
    return changes;
  }

  // a player of the demo as a track of the viewer: its place, keys, aim and state at every tick it lived
  Viewer.prototype.demoTrack = function (p, color, demo, label) {
    demo = demo || this.demo;
    var omitted = window.ZsDemo.ghostPredictions(demo, p);
    var feed = window.ZsDemo.feed(demo, p.num, omitted);
    if (!feed.length) return null;
    var states;
    var history=window.ZsDemo.summary(demo).history[p.num];
    var physics = this.pms && this.gostek && this.gostek.ready && window.ZsPhysics;
    if (physics) {
      states = window.ZsPhysics.simulate(physicsWorld(this.pms), this.gostek.anims, feed, demo.ticks,
        { team: p.team, history: history, holding: flagHolding(demo, p.num) });
    } else {
      // no map or no soldier: the places of the messages, held between them
      states = [];
      var k = 0, cur = null, team = p.team, nextChange = 0;
      for (var t = 0; t <= demo.ticks; t++) {
        while (history && nextChange < history.length && history[nextChange].tick <= t) team = history[nextChange++].team;
        while (k < feed.length && feed[k].tick <= t) { cur = feed[k].kind === 'death' ? null : feed[k]; k++; }
        if (team === 5) cur = null;
        states.push(cur ? { x: cur.x, y: cur.y, keys: cur.keys, ax: cur.aim[0], ay: cur.aim[1], dir: cur.aim[0] >= cur.x ? 1 : -1, pos: 0, ground: false, dead: false } : { dead: true });
      }
    }
    var frames = [], tl = [], path = new Path2D(), wasDead = true, px = 0, py = 0;
    for (var i = 0; i < states.length; i++) {
      var s = states[i];
      if (!s || s.dead) { wasDead = true; continue; }
      // a jump no soldier makes in a tick is a new life too: a respawn the demo has no death for (the climb
      // sends a capper back to the start, a reset), else the line of the way would cross the map to it
      var spawn = wasDead || Math.hypot(s.x - px, s.y - py) > 80;
      var st = (s.ground ? TF_GROUND : 0) | (s.pos === 1 ? TF_CROUCH : 0) | (s.pos === 2 ? TF_PRONE : 0) |
        (s.dir === 1 ? TF_RIGHT : 0) | (spawn ? TF_SPAWN : 0);
      frames.push([i, s.x, s.y, s.keys, s.ax, s.ay, st]);
      tl.push({ lid: s.lid || 'stand', lf: s.lf || 1, bid: s.bid || 'stand', bf: s.bf || 1, dir: s.dir, pos: s.pos, jet: !!s.jet });
      if (spawn) path.moveTo(s.x, s.y); else path.lineTo(s.x, s.y);
      wasDead = false;
      px = s.x;
      py = s.y;
    }
    if (frames.length < 2) return null;
    var tr = { meta: { label: label || (p.name || ('#' + p.num)).trim(), color: color, num: p.num }, frames: frames, len: frames[frames.length - 1][0], path: path, splits: [], omittedMoves: omitted };
    tr.meta.name = p.name || tr.meta.label;
    tr.meta.team = p.team;
    tr.history=history;
    tr.world = demo._world || (demo._world = this.demoWorld(demo, 0));
    if (Number.isFinite(p.shirt) && !window.ZsDemo.isReplayBot(p)) {
      var rgb = function (c) { return '#' + (c & 0xffffff).toString(16).padStart(6, '0'); };
      tr.meta.color = rgb(p.shirt);
      tr.appearance = { main: tr.meta.color, pants: Number.isFinite(p.pants) ? rgb(p.pants) : '#3b4252',
        skin: Number.isFinite(p.skin) ? rgb(p.skin) : '#e6b478', none: '#ffffff' };
    }
    // the weapons it holds and the ticks of its shots (the flash of a shot)
    var wpn = demoWeapons(demo)[p.num];
    if (wpn && wpn.length) tr.wpn = wpn;
    var mine = demoShots(demo).filter(function (b) { return b.num === p.num; });
    // the flash of the weapon in the hands: not for a punch, a thrown grenade or knife
    var shots = mine.filter(function (b) { return b.w !== 255 && (b.w < 50 || b.w > 53); }).map(function (b) { return b.tick; });
    if (shots.length) tr.shots = shots;
    if (physics) {
      tr.tl = tl;
      this.weaponMoves(tr, mine, wpn || []);
      this.grenadeMoves(tr, mine);
      tr.sparks = this.gostek.sparks(frames, tr.tl);
    } else if (this.gostek && this.gostek.ready) {
      this.prepare(tr);
    }
    return tr;
  };

  // the demo of one player of this demo, from where it shows up to where it goes (the game plays it)
  Viewer.prototype.cutDemo = function (num) {
    var tr = this.tracks.filter(function (t) { return t.meta.num === num; })[0];
    var from = tr ? Math.max(0, tr.frames[0][0] - 30) : 0, to = tr ? tr.len + 30 : this.demo.ticks;
    // packed as the server packs (the game plays no long unpacked record)
    return window.ZsDemo.writeAsync(window.ZsDemo.cut(this.demo, num, from, to, tr && tr.omittedMoves));
  };

  // the map file drawn with WebGL, else the walls of the database flat; true when there is a map; signal
  // (optional): the viewer's downloads, a stopped download fails the promise (nothing is drawn instead)
  Viewer.prototype.loadMap = function (signal) {
    var self = this;
    var geo = function () {
      if (!self.geoUrl) return Promise.resolve(false);
      return fetch(self.geoUrl).then(function (r) { return r.ok ? r.json() : null; }).then(function (g) {
        if (!g) return false;
        self.buildFlat(g);
        return true;
      }).catch(function () { return false; });
    };
    if (!this.pmsUrl) return geo();
    return fetchBuffer(this.pmsUrl, signal).then(function (buf) {
      var m = parsePms(buf);
      self.pms = m;
      self.gl = new MapGL(self.glCanvas);
      self.spawns = m.spawns;
      self.boundsOf(m.polys.filter(function (p) { return p.t !== 24 && p.t !== 25; }));
      var texJob = loadAsset(self.assets, 'texture', m.texture, false).then(function (c) {
        return c || loadAsset(self.assets, 'texture', 'default.bmp', false);
      });
      var edgeJob = loadAsset(self.assets, 'edge', m.texture, true).then(function (c) {
        return c || loadAsset(self.assets, 'edge', 'default.bmp', true);
      });
      return Promise.all([texJob, edgeJob]).then(function (r) {
        if (r[0]) self.gl.mainTex = self.gl.texture(r[0], true);
        if (r[1]) self.gl.edgeTex = self.gl.texture(r[1], false);
        var edgeSize = r[1] ? { w: r[1].width, h: r[1].height } : null;
        self.gl.build(m, edgeSize, null);
        self.glCanvas.style.display = '';
        self.loadScenery(m, edgeSize);
        return true;
      });
    }).catch(function () {
      stillWanted(signal);
      self.gl = null;
      self.glCanvas.style.display = 'none';
      if (self.pms && self.pms.polys.length) {
        var m = self.pms;
        self.buildFlat({ polygons: m.polys.map(function (p) {
          var v = p.v;
          return [v[0].x, v[0].y, v[1].x, v[1].y, v[2].x, v[2].y, p.t];
        }), spawns: m.spawns, colliders: m.colliders });
        return true;
      }
      return geo();
    });
  };

  // the sceneries the map uses (scenery-gfx, pure green see-through), then the map built again with them
  Viewer.prototype.loadScenery = function (m, edgeSize) {
    var self = this, used = {};
    m.props.forEach(function (p) { if (p.on && p.level <= 2 && p.style >= 1 && p.style <= m.scenery.length) used[p.style - 1] = 1; });
    var list = Object.keys(used).map(Number);
    if (!list.length || !this.assets) return;
    var scen = [];
    Promise.all(list.map(function (n) {
      return loadAsset(self.assets, 'scenery', m.scenery[n], true).then(function (c) {
        if (c && c.width && c.height) scen[n] = self.gl.sceneryTexture(c);
      });
    })).then(function () {
      self.gl.build(m, edgeSize, scen);
      self.invalidate();
    });
  };

  // the soldier's animations of every tick of a run (with the fuel of the map's jets) and the jets' sparks
  Viewer.prototype.prepare = function (tr) {
    if (!this.gostek || !this.gostek.ready) return;
    tr.tl = this.gostek.timeline(tr.frames, this.pms ? this.pms.startJet : Infinity);
    this.grenadeMoves(tr, tr.world ? tr.world.shots.filter(function (b) {
      return b.num === (tr.meta.num || tr.world.runner);
    }) : []);
    tr.sparks = this.gostek.sparks(tr.frames, tr.tl);
    if (tr.world && tr.world.booms) {
      for (var b of tr.world.shots) if (b.flight) { b.flight.checked=0; b.flight.body=null; }
      tr.world.booms=null;
      this.shotsReady=false;
    }
  };

  Viewer.prototype.boundsOf = function (polys) {
    var b = { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity };
    polys.forEach(function (p) {
      p.v.forEach(function (v) {
        if (Math.abs(v.x) > 1e6 || Math.abs(v.y) > 1e6) return;
        b.x0 = Math.min(b.x0, v.x); b.x1 = Math.max(b.x1, v.x); b.y0 = Math.min(b.y0, v.y); b.y1 = Math.max(b.y1, v.y);
      });
    });
    if (isFinite(b.x0)) this.bounds = b;
  };

  Viewer.prototype.buildFlat = function (geo) {
    var layers = {}, b = { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity };
    ORDER.forEach(function (k) { layers[k] = new Path2D(); });
    (geo.polygons || []).forEach(function (p) {
      var s = polyStyle(p[6]), path = layers[s];
      path.moveTo(p[0], p[1]); path.lineTo(p[2], p[3]); path.lineTo(p[4], p[5]); path.closePath();
      if (s !== 'pass') {
        for (var i = 0; i < 6; i += 2) {
          b.x0 = Math.min(b.x0, p[i]); b.x1 = Math.max(b.x1, p[i]);
          b.y0 = Math.min(b.y0, p[i + 1]); b.y1 = Math.max(b.y1, p[i + 1]);
        }
      }
    });
    (geo.colliders || []).forEach(function (c) {
      layers.solid.moveTo(c[0] + c[2], c[1]);
      layers.solid.arc(c[0], c[1], c[2], 0, Math.PI * 2);
    });
    this.layers = layers;
    this.flatColliders = geo.colliders || [];
    this.spawns = geo.spawns || [];
    if (!this.pms) {
      this.flatPolys = (geo.polygons || []).map(function (p) {
        return {t:p[6],v:[{x:p[0],y:p[1]},{x:p[2],y:p[3]},{x:p[4],y:p[5]}]};
      });
      if (this.spawns.length) this.chuteMap = {spawns:this.spawns, polys:this.flatPolys};
    }
    this.glCanvas.style.display = 'none';
    if (isFinite(b.x0)) this.bounds = b;
  };

  // signal (optional): the viewer's downloads; a stopped one gives null and is downloaded again next time
  Viewer.prototype.loadRunWorld = function (meta, clock, signal) {
    var self = this;
    if (!meta.worldJob) {
      var init = signal ? {cache:'no-cache', signal:signal} : {cache:'no-cache'};
      var job = meta.worldJob = Promise.all([Promise.all(this.libs.map(loadScript)), fetch(meta.worldDemo, init)])
        .then(function (parts) {
          var response = parts[1];
          if (meta.pending && response.status === 404) {
            return response.json().then(function (error) {
              meta.waitingForDemo = error.error === 'no demo';
              return null;
            });
          }
          if (!response.ok) return null;
          meta.waitingForDemo = false;
          return response.arrayBuffer().then(function (bytes) { return window.ZsDemo.parseAsync(bytes, signal); });
        }).then(function (demo) {
          if (!demo) return null;
          var offset = window.ZsDemo.runOffset(demo, clock);
          if (offset === null) return null;
          var world = self.demoWorld(demo, offset);
          world.runner = window.ZsDemo.summary(demo).firstCamera;
          return world;
        }).catch(function () {
          if (signal && signal.aborted && meta.worldJob === job) meta.worldJob = null;
          return null;
        });
    }
    return meta.worldJob;
  };

  // The recording of a run. Its demo starts to load beside it, and the replay does not wait for it (joinWorld).
  // signal (optional): the viewer's downloads, for that demo
  Viewer.prototype.fetchTrack = function (m, signal) {
    var self = this;
    var url = m.url + (this.raw ? '&raw=1' : '');
    return fetch(url).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      if (!d || !d.frames || d.frames.length < 2) return null;
      var f = d.frames, path = new Path2D();
      for (var i = 0; i < f.length; i++) {
        var jump = i === 0 || f[i][0] - f[i - 1][0] > 3 || jumpBreak(f[i - 1], f[i]);
        if (jump) path.moveTo(f[i][1], f[i][2]); else path.lineTo(f[i][1], f[i][2]);
      }
      var tr = { meta: m, frames: f, len: f[f.length - 1][0], path: path, splits: d.splits || [], teles: teleEvents(d.teles) };
      if (m.worldDemo) {
        // CutRunDemo clips to the last tape frame, including when the official
        // finish time and the recorded movement span differ.
        tr.worldClock = {map:d.map, start_tick:d.start_tick, ticks:tr.len};
        self.loadRunWorld(m, tr.worldClock, signal);
      }
      return tr;
    }).catch(function () { return null; });
  };

  // The demo of a run gives the grenades, kits, flags and shots. They come into a replay that already plays.
  Viewer.prototype.joinWorld = function (tr) {
    var self = this, meta = tr.meta;
    if (!meta.worldDemo || tr.world || meta.worldLoading) return;
    var job = meta.worldLoading = this.loadRunWorld(meta, tr.worldClock, this.loadSignal());
    job.then(function (world) {
      // stopped meanwhile (stopLoads)
      if (meta.worldLoading !== job) return;
      meta.worldLoading = null;
      // the switch of the recorded positions may have put another track in its place
      var current = self.tracks.find(function (item) { return item.meta === meta; });
      if (world && current) {
        current.world = world;
        self.prepare(current);
        self.invalidate();
      }
      self.updateWorldNotice();
    });
  };

  // the line under the viewer: the runs that did not load, and those whose demo is missing or still on its way
  Viewer.prototype.updateWorldNotice = function () {
    var self = this, absent = this.absent || [];
    // the review's note of a server demo on its way (lib/run_review.php) goes once the demo is in
    if (typeof document !== 'undefined' && document.querySelectorAll) {
      this.tracks.forEach(function (tr) {
        var id = Number(tr.meta.run);
        if (tr.world && id > 0) {
          document.querySelectorAll('[data-demo-wait="' + id + '"]').forEach(function (n) { n.hidden = true; });
        }
      });
    }
    // nothing is said about a demo that loads for the first time
    var missing = this.tracks.filter(function (tr) { return tr.meta.run && !tr.world && (!tr.meta.worldLoading || tr.meta.waitingForDemo); });
    if (!missing.length && !absent.length) {
      if (this.worldNotice) this.worldNotice.remove();
      this.worldNotice = null;
      return;
    }
    if (!this.worldNotice) {
      this.worldNotice = el('p', 'dim small');
      this.worldNotice.setAttribute('role','status');
      this.box.after(this.worldNotice);
    }
    var status = (absent.length ? [this.L.absent + ' ' + absent.join(', ') + '.'] : []).concat(missing.map(function (tr) {
      return '#' + tr.meta.run + ' — ' + (tr.meta.waitingForDemo ? self.L.worldPending : self.L.worldUnavailable);
    })).join(' ');
    if (this.worldNotice.textContent !== status) this.worldNotice.textContent = status;
    function waiting() { return self.tracks.filter(function (tr) { return tr.meta.run && !tr.world && tr.meta.waitingForDemo && !tr.meta.worldLoading; }); }
    var pending = waiting();
    if (!pending.length || this.worldTimer) return;
    // 20 s, then twice as long each time up to 5 minutes; after an hour the demo is taken as lost
    this.worldSince = this.worldSince || Date.now();
    if (Date.now() - this.worldSince > 3600000) {
      pending.forEach(function (tr) { tr.meta.waitingForDemo = false; });
      this.updateWorldNotice();
      return;
    }
    this.worldWait = Math.min(300000, this.worldWait ? this.worldWait * 2 : 20000);
    this.worldTimer = setTimeout(function () {
      self.worldTimer = 0;
      if (!self.box.isConnected) return;
      if (document.hidden) { self.updateWorldNotice(); return; }
      waiting().forEach(function (tr) { tr.meta.worldJob = null; self.joinWorld(tr); });
    }, this.worldWait);
  };

  Viewer.prototype.ui = function () {
    var self = this, L = this.L;
    var bar = el('div', 'rp-bar');
    // two groups: playing (play, the time line, the time, the speed and the full screen) and the view
    // (zoom and the switches); a bar too narrow for both puts the whole view on a line of its own, so no
    // single button ends up alone on the next line (style.css .rp-group)
    var playGroup = el('div', 'rp-group rp-play'), viewGroup = el('div', 'rp-group rp-view');
    function button(text, title, on, fn) {
      var b = el('button', on ? 'on' : '', text);
      b.type = 'button';
      // the visible text names the button (a voice command says what it sees), the title only helps
      if (title) { b.title = title; if (!text) b.setAttribute('aria-label', title); }
      b.addEventListener('click', fn);
      return b;
    }
    function iconButton(icon, title, fn) {
      var b = button('', title, false, fn);
      b.classList.add('rp-icon-button');
      b.appendChild(el('i', 'fa-solid fa-' + icon)).setAttribute('aria-hidden', 'true');
      return b;
    }
    // a switch with an icon (its name for a screen reader and in its title, with the hint after it)
    function iconToggle(icon, name, hint, on, fn) {
      var b = iconButton(icon, name, fn);
      if (hint) b.title = name + ' \u2013 ' + hint;
      setOn(b, on);
      return b;
    }
    if (this.tracks.length) {
      this.legend();
      // the keys of the runner as a keyboard at the bottom left: the arrows (jump, crouch, the sides),
      // the jets and the fire, the grenade, lying down, reloading, changing the weapon
      var keys = el('div', 'rp-keys'), arrows = el('div', 'kp-arrows'), acts = el('div', 'kp-acts');
      this.keyTimeEl = el('span', 'kp-time');
      this.keyTimeEl.setAttribute('role', 'timer');
      keys.appendChild(this.keyTimeEl);
      this.keyEls = {};
      [['↑', K_UP, 'up'], ['←', K_LEFT, 'left'], ['↓', K_CROUCH, 'down'], ['→', K_RIGHT, 'right']].forEach(function (k) {
        var s = el('span', 'k ' + k[2], k[0]);
        self.keyEls[k[1]] = s;
        arrows.appendChild(s);
      });
      [['JET', K_JET], ['NADE', K_NADE], ['RLD', K_RELOAD], ['FIRE', K_FIRE], ['PRONE', K_PRONE], ['CHG', K_CHANGE]].forEach(function (k) {
        var s = el('span', 'k', k[0]);
        self.keyEls[k[1]] = s;
        acts.appendChild(s);
      });
      keys.appendChild(arrows);
      keys.appendChild(acts);
      this.keysEl = keys;
      this.box.appendChild(keys);
      // the keys are shown or not (the choice stays in this browser)
      var keptKeys = null;
      try { keptKeys = localStorage.getItem('zs-replay-keys'); } catch (ignored) {}
      keys.hidden = keptKeys === '0';
      this.btnPlay = iconButton('play', L.play, function () { self.toggle(); });
      this.btnPlay.classList.add('rp-play-button');
      this.slider = el('input');
      this.slider.type = 'range';
      this.slider.setAttribute('aria-label', L.timeline);
      this.slider.min = 0;
      this.slider.max = this.len;
      this.slider.step = 1;
      this.slider.value = 0;
      this.slider.addEventListener('input', function () { self.t = +self.slider.value; });
      this.timeEl = el('span', 'rp-time');
      var speed = el('select');
      [0.25, 0.5, 1, 2, 4].forEach(function (v) {
        var o = el('option', '', v + 'x');
        o.value = v;
        if (v === 1) o.selected = true;
        speed.appendChild(o);
      });
      speed.title = L.speed;
      speed.setAttribute('aria-label', L.speed);
      speed.addEventListener('change', function () { self.speed = +speed.value; });
      [this.btnPlay, this.slider, this.timeEl, speed].forEach(function (e) { playGroup.appendChild(e); });
      this.teleMarks();
      var query = new URLSearchParams(location.search), page = query.get('p');
      if (page === 'run' || (page === 'admin' && query.get('a') === 'run') || (page === 'demo' && this.demoUrl)) {
        var resetLabel, manual = el('input'), feedback = el('span', 'sr-only');
        manual.readOnly = true;
        manual.hidden = true;
        manual.setAttribute('aria-label', L.manualCopy);
        feedback.setAttribute('role', 'status');
        var momentLabel = function (copied) {
          var name = copied ? L.copied : L.moment;
          self.moment.title = name;
          self.moment.setAttribute('aria-label', name);
          self.moment.firstChild.className = 'fa-solid fa-' + (copied ? 'check' : 'share-from-square');
          self.moment.classList.toggle('on', copied);
        };
        this.moment = iconButton('share-from-square', L.moment, async function () {
          var address = new URL(location.href);
          address.hash = 'tick=' + Math.max(0, Math.min(self.len, Math.round(self.t)));
          clearTimeout(resetLabel);
          manual.hidden = true;
          feedback.textContent = '';
          try {
            await navigator.clipboard.writeText(address.href);
          } catch (err) {
            manual.value = address.href;
            manual.hidden = false;
            manual.focus();
            manual.select();
            var copied = false;
            try { copied = document.execCommand('copy'); } catch (ignored) {}
            if (!copied) {
              momentLabel(false);
              feedback.textContent = L.manualCopy;
              return;
            }
            manual.hidden = true;
            self.moment.focus();
          }
          feedback.textContent = L.copied;
          momentLabel(true);
          resetLabel = setTimeout(function () { momentLabel(false); }, 2200);
        });
        // the link to this moment opens the view group (its own line on most screens), so the full screen
        // button keeps its place at the end of the playing group
        viewGroup.appendChild(this.moment);
        viewGroup.appendChild(manual);
        viewGroup.appendChild(feedback);
      }
    }
    viewGroup.appendChild(iconButton('minus', L.zoomOut, function () { self.zoomAt(1 / 1.3, self.W / 2, self.H / 2); }));
    viewGroup.appendChild(button('100%', L.zoomReset, false, function () {
      self.zoomAt(self.normalZoom / self.cam.z, self.W / 2, self.H / 2);
    }));
    viewGroup.appendChild(iconButton('plus', L.zoomIn, function () { self.zoomAt(1.3, self.W / 2, self.H / 2); }));
    // the live map builds its bar before its map and players arrive, so it gets these buttons anyway
    if (this.tracks.length || this.live) {
      this.btnFollow = iconToggle('location-crosshairs', L.follow, '', this.follow, function () { self.setFollow(!self.follow); });
      this.btnFollow.classList.add('rp-follow');
      viewGroup.appendChild(this.btnFollow);
    }
    var fitButton = iconButton('map', L.fit, function () { self.setFollow(false); self.fit(); });
    fitButton.classList.add('rp-fit');
    viewGroup.appendChild(fitButton);
    if (this.gl || this.live) {
      var bt = iconToggle('palette', L.types, '', false, function () { self.opt.types = !self.opt.types; setOn(bt, self.opt.types); });
      var be = iconToggle('draw-polygon', L.edges, '', false, function () { self.opt.edges = !self.opt.edges; setOn(be, self.opt.edges); });
      viewGroup.appendChild(bt);
      viewGroup.appendChild(be);
      if ((this.pms && this.pms.props.length) || this.live) {
        var bs = iconToggle('tree', L.scenery, '', true, function () { self.opt.scenery = !self.opt.scenery; setOn(bs, self.opt.scenery); });
        viewGroup.appendChild(bs);
      }
      // the weather of a map that has one (the live map's button shows while its map has weather); the choice
      // stays in this browser
      if (this.weatherType() || this.live) {
        var bw = iconToggle('cloud-rain', L.weather || 'Weather', '', this.weatherOn, function () {
          self.weatherOn = !self.weatherOn;
          setOn(bw, self.weatherOn);
          try { localStorage.setItem(WEATHER_KEY, self.weatherOn ? '1' : '0'); } catch (ignored) {}
          self.invalidate();
        });
        this.btnWeather = bw;
        this.showWeatherButton();
        viewGroup.appendChild(bw);
      }
    }
    // which objects of the map show: spawns, flags, kits, bonuses, the bow, the guns (kept in this browser)
    var objects = this.objectMenu(function (fn) { return iconButton('object-ungroup', L.objects || 'Objects', fn); });
    viewGroup.appendChild(objects.button);
    this.objectsPanel = objects.panel;
    if (this.demo) this.demoControls(viewGroup, button);
    // every player's way through the whole demo at once: where the players go, the brighter the more often
    if (this.demo && this.tracks.length > 1) {
      var bp = iconToggle('shoe-prints', L.paths || 'Paths', L.paths_hint || '', false, function () {
        self.allPaths = !self.allPaths;
        setOn(bp, self.allPaths);
      });
      viewGroup.appendChild(bp);
    }
    // the lines of the ways (the whole way and the trail of its last second) on or off: some watch
    // the runner on a clean map; the choice stays for the next replays in this browser
    if (this.tracks.length && !this.live) {
      var keptLines = null;
      try { keptLines = localStorage.getItem('zs-replay-lines'); } catch (ignored) {}
      this.lines = keptLines !== '0';
      var bl = iconToggle('route', L.lines || 'Lines', L.lines_hint || '', this.lines, function () {
        self.lines = !self.lines;
        setOn(bl, self.lines);
        try { localStorage.setItem('zs-replay-lines', self.lines ? '1' : '0'); } catch (ignored) {}
        self.invalidate();
      });
      viewGroup.appendChild(bl);
    }
    // the keys of the runner shown or hidden
    if (this.keysEl) {
      var bk = iconToggle('keyboard', L.keys || 'Keys', '', !this.keysEl.hidden, function () {
        self.keysEl.hidden = !self.keysEl.hidden;
        setOn(bk, !self.keysEl.hidden);
        try { localStorage.setItem('zs-replay-keys', self.keysEl.hidden ? '0' : '1'); } catch (ignored) {}
        self.measure();
        self.invalidate();
      });
      viewGroup.appendChild(bk);
    }
    if (this.tracks.length && !this.demo) {
      var btnRaw = iconToggle('wave-square', L.raw, L.rawHelp, false, function () {
        btnRaw.disabled = true;
        self.raw = !self.raw;
        setOn(btnRaw, self.raw);
        var signal = self.loadSignal();
        Promise.all(self.tracks.map(function (tr) { return self.fetchTrack(tr.meta, signal); })).then(function (list) {
          btnRaw.disabled = false;
          if (!list.every(Boolean)) {
            self.raw = !self.raw;
            setOn(btnRaw, self.raw);
            self.say(L.failed, SAY_MS);
            return;
          }
          self.say('');
          var was = self.tracks;
          self.tracks = list;
          list.forEach(function (tr, i) { tr.world = was[i].world; self.prepare(tr); self.joinWorld(tr); });
          self.invalidate();
        });
      });
      viewGroup.appendChild(btnRaw);
    }
    var fullTarget = this.live ? this.box.closest('.motion-view') : this.box;
    this.fullTarget = fullTarget;
    if (fullTarget) {
      // the browser's full screen; where it gives none to a part of the page (the iPhone) or refuses it,
      // the viewer covers the page instead (the same button or Escape gives the page back)
      // it ends the playing group (its last line, at the right), or the view where there is no playing (the live map)
      var fullButton = iconButton('expand', L.full, function () { self.toggleFull(); });
      fullButton.classList.add('rp-full');
      (playGroup.childNodes.length ? playGroup : viewGroup).appendChild(fullButton);
    }
    if (playGroup.childNodes.length) bar.appendChild(playGroup);
    bar.appendChild(viewGroup);
    this.bar = bar;
    this.box.appendChild(bar);
    this.box.appendChild(this.objectsPanel);
    if (this.tracks.length && !this.live) this.updateWorldNotice();
    // a narrow screen or a phone (style.css): the map in a stage of its own and the controls in a dock
    // below it, or beside it when the phone lies, so a finger on the map moves the map and one on the
    // dock moves the page; on a wide screen the dock's parts lie over the map
    if (this.tracks.length || this.live) {
      this.stage = el('div','rp-stage');
      this.dock = el('div','rp-dock');
      this.box.classList.add('rp-layout');
      this.box.prepend(this.stage);
      this.stage.append(this.glCanvas,this.canvas,this.msg);
      this.box.appendChild(this.dock);
      var review = this.box.querySelector('.rp-review');
      [bar,this.objectsPanel,this.legendEl,this.keysEl,review].filter(Boolean).forEach(function (item) { self.dock.appendChild(item); });
      // the button shows in the full screen only (style.css): on the page the dock stays, and it comes
      // back by itself when the full screen ends (cleanView)
      var toggle = button('',L.hideControls,false,function () { self.cleanView(!self.box.classList.contains('rp-clean')); });
      // only the icon while the controls show (less to hit by chance), its words once they are hidden
      toggle.className = 'rp-dock-toggle';
      toggle.setAttribute('aria-expanded','true');
      toggle.appendChild(el('i', 'fa-solid fa-sliders')).setAttribute('aria-hidden','true');
      toggle.appendChild(el('span','',L.hideControls));
      this.stage.appendChild(toggle);
      this.dockToggle = toggle;
    }
    this.measure();
    if (this.tracks.length && !this.live) this.setupIdle();
    if (this.wantFull) { this.wantFull = false; this.pseudoFull(true); }
  };

  // the play button is an icon: its icon and its name follow the playing
  Viewer.prototype.playButton = function () {
    var b = this.btnPlay;
    if (!b) return;
    var name = this.playing ? this.L.pause : this.L.play;
    b.title = name;
    b.setAttribute('aria-label', name);
    if (b.firstChild) b.firstChild.className = 'fa-solid fa-' + (this.playing ? 'pause' : 'play');
  };

  // The dock's controls hidden (the map alone) or shown again.
  Viewer.prototype.cleanView = function (on) {
    var toggle = this.dockToggle, L = this.L;
    if (!toggle || this.box.classList.contains('rp-clean') === on) return;
    this.box.classList.toggle('rp-clean', on);
    toggle.setAttribute('aria-expanded', String(!on));
    toggle.setAttribute('aria-label', on ? L.showControls : L.hideControls);
    toggle.title = toggle.getAttribute('aria-label');
    toggle.lastChild.textContent = on ? L.showControls : L.hideControls;
    this.resize(); if (this.fitted) this.fit();
    this.invalidate();
  };

  // while a replay plays and the pointer rests on it (or left it), its bar of controls and the pointer go
  // away after a moment, as in the players of videos; a move, a touch, a key, a pause or the end bring them back.
  // The bar stays while the pointer is on it, while a key put the focus in it, while the panel of the objects is
  // open, and where it lies in the dock under the map (a narrow screen: nothing covers the map there).
  Viewer.prototype.setupIdle = function () {
    var self = this, box = this.box, timer = 0;
    function busy() {
      if (!self.playing) return true;
      var bar = self.bar;
      if (bar && (bar.matches(':hover') || bar.querySelector(':focus-visible'))) return true;
      return !!(self.objectsPanel && !self.objectsPanel.hidden);
    }
    function sleep() {
      timer = 0;
      if (!self.playing) return;
      if (busy()) { timer = setTimeout(sleep, 2500); return; }
      box.classList.add('rp-idle');
    }
    function wake(soon) {
      box.classList.remove('rp-idle');
      clearTimeout(timer);
      timer = self.playing ? setTimeout(sleep, soon ? 900 : 2500) : 0;
    }
    ['pointermove', 'pointerdown', 'keydown', 'focusin', 'wheel'].forEach(function (name) {
      box.addEventListener(name, function () { wake(false); }, { passive: true });
    });
    box.addEventListener('pointerleave', function () { wake(true); });
    box.addEventListener('zs-replay', function (e) { wake(false); if (!e.detail.playing) clearTimeout(timer); });
  };

  // the names and colours of the runs (again after another player was chosen)
  // with more than one, a click on a name has the camera follow that one
  Viewer.prototype.legend = function () {
    var self = this;
    if (this.legendEl) this.legendEl.remove();
    var legend = el('div', 'rp-legend' + (this.tracks.length > 1 ? ' pick' : ''));
    this.tracks.forEach(function (tr, i) {
      var row = el(this.tracks.length > 1 ? 'button' : 'div', i === (self.fi || 0) && self.tracks.length > 1 ? 'on' : ''), dot = el('i');
      dot.style.background = tr.meta.color;
      tr.legendDot=dot;
      row.appendChild(dot);
      row.appendChild(document.createTextNode(tr.meta.label));
      if (self.tracks.length > 1) {
        row.type = 'button';
        row.title = self.L.follow_this || '';
        row.setAttribute('aria-pressed', String(i === (self.fi || 0)));
        row.addEventListener('click', function () {
          self.fi = i;
          self.setFollow(true);
          self.legend();
        });
      }
      legend.appendChild(row);
    }, this);
    (this.dock || this.box).appendChild(legend);
    this.legendEl = legend;
  };

  // a demo: which player, and its demo to take away (cut out of this one)
  Viewer.prototype.demoControls = function (bar, button) {
    var self = this, L = this.L, sum = this.demoSum;
    var movers = sum.players.filter(function (p) { return p.moves > 0; });
    var pick = null;
    if (movers.length > 1) {
      pick = el('select');
      pick.title = L.player || '';
      var all = el('option', '', L.all || '*');
      all.value = 0;
      pick.appendChild(all);
      movers.forEach(function (p) {
        var o = el('option', '', (p.name || '#' + p.num).trim());
        o.value = p.num;
        if (p.num === self.demoPlayer) o.selected = true;
        pick.appendChild(o);
      });
      pick.addEventListener('change', function () {
        self.demoPlayer = +pick.value;
        self.choosePlayers(self.demoPlayer);
        self.legend();
        if (self.slider) self.slider.max = self.len;
        self.setFollow(true);
      });
      bar.appendChild(pick);
    }
    if (window.Blob && window.URL && !this.demos) {
      var cutButton = button('⤓ .sdm', L.download || '', false, function () {
        var followed = self.tracks[self.fi || 0];
        var num = self.demoPlayer || (followed && followed.meta.num);
        if (!num || cutButton.disabled) return;
        var tr = self.tracks.filter(function (t) { return t.meta.num === num; })[0];
        var name = (sum.map || 'demo') + '_' + String((tr && tr.meta.label) || num).replace(/[^A-Za-z0-9_.-]+/g, '_') + '.sdm';
        cutButton.disabled = true;
        Promise.resolve().then(function () { return self.cutDemo(num); }).then(function (bytes) {
          var a = el('a');
          a.href = URL.createObjectURL(new Blob([bytes], { type: 'application/octet-stream' }));
          a.download = name;
          document.body.appendChild(a);
          a.click();
          setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
        }).catch(function (err) {
          console.error(err);
          self.say(L.failed, SAY_MS);
        }).then(function () { cutButton.disabled = false; });
      });
      bar.appendChild(cutButton);
    }
  };

  // the big and world texts of the demo at this moment (the climb's clock), where the game shows them
  Viewer.prototype.drawTexts = function (ctx) {
    if (!this.texts || !this.texts.length) return;
    var t = this.t, shown = {};
    for (var i = 0; i < this.texts.length; i++) {
      var s = this.texts[i];
      if (s.tick > t) break;
      if (t - s.tick <= Math.max(60, s.delay)) shown[s.type + ':' + s.layer] = s;
    }
    if (this.box.classList.contains('rp-clean') && this.docked()) return;
    var W = this.W, H = this.H - this.overlayHeight() + 40;
    // a text where the keyboard is goes above it
    var kb = this.keysBox;
    Object.keys(shown).forEach(function (k) {
      var s = shown[k], c = s.color >>> 0;
      ctx.fillStyle = 'rgb(' + ((c >> 16) & 255) + ',' + ((c >> 8) & 255) + ',' + (c & 255) + ')';
      ctx.font = '600 13px system-ui, sans-serif';
      ctx.shadowColor = '#000';
      ctx.shadowBlur = 3;
      var x = Math.max(8, s.x / 640 * W), y = Math.min(H - 52, Math.max(40, s.y / 480 * H));
      if (kb && x < kb.x1 && x + ctx.measureText(s.text).width > kb.x0 && y > kb.y0 && y - 14 < kb.y1) y = kb.y0 - 6;
      ctx.fillText(s.text, x, y);
      ctx.shadowBlur = 0;
    });
  };

  Viewer.prototype.setFollow = function (on) {
    this.follow = on && this.tracks.length > 0;
    if (this.follow) this.fitted = false;
    if (this.btnFollow) setOn(this.btnFollow, on);
  };

  Viewer.prototype.toggle = function () {
    if (this.live) return;
    if (!this.tracks.length) return;
    if (!this.playing && this.t >= this.len) this.t = 0;
    this.playing = !this.playing;
    if (this.playing) this.tracks.forEach(function (track) {
      var m = track.meta;
      if (!m.viewUrl || !m.run || !m.date || m.playCounted) return;
      m.playCounted = true;
      fetch(m.viewUrl, { method: 'POST', credentials: 'same-origin', keepalive: true,
        body: new URLSearchParams({run: m.run, date: m.date})
      }).then(function (response) { if (!response.ok) m.playCounted = false; })
        .catch(function () { m.playCounted = false; });
    });
    this.playButton();
    this.last = performance.now();
    this.announce();
  };

  // the full screen of the viewer on and off: its button, and "Enlarge" over the record's replay (app.js), which can come
  // before the controls are made (ui)
  Viewer.prototype.toggleFull = function () {
    var self = this, target = this.fullTarget || (this.live ? null : this.box);
    if (!target) return;
    var shown = document.fullscreenElement || document.webkitFullscreenElement;
    if (shown === target) { (document.exitFullscreen || document.webkitExitFullscreen).call(document); return; }
    if (target.classList.contains('rp-pseudo-full')) { this.pseudoFull(false); return; }
    var ask = target.requestFullscreen || target.webkitRequestFullscreen;
    new Promise(function (done) { done(ask ? ask.call(target) : Promise.reject(new Error('no full screen'))); })
      .catch(function () {
        if (self.fullTarget) self.pseudoFull(true);
        // the button that ends the cover is not there yet: ui() opens it then, a second click takes the first one back
        else self.wantFull = !self.wantFull;
      });
  };

  // the viewer over the whole page, where the browser gives no full screen to it
  Viewer.prototype.pseudoFull = function (on) {
    var self = this, target = this.fullTarget;
    if (!target) return;
    target.classList.toggle('rp-pseudo-full', on);
    document.documentElement.classList.toggle('rp-pseudo-lock', on);
    if (on && !this.pseudoKey) {
      this.pseudoKey = function (e) { if (e.key === 'Escape') self.pseudoFull(false); };
      document.addEventListener('keydown', this.pseudoKey);
    } else if (!on && this.pseudoKey) {
      document.removeEventListener('keydown', this.pseudoKey);
      this.pseudoKey = null;
    }
    // the page again: the dock's controls with it (their button shows only in the full screen)
    if (!on) this.cleanView(false);
    this.resize();
    if (this.fitted) this.fit();
    this.invalidate();
  };

  // playing or not, for what goes along with the replay on the page (the music under a run: app.js)
  Viewer.prototype.announce = function () {
    // len and t in ticks (60 a second): the music picks its start by what is left of the run
    this.box.dispatchEvent(new CustomEvent('zs-replay', { bubbles: true,
      detail: { playing: this.playing, len: this.len, t: this.t, speed: this.speed } }));
  };

  // the frame index at tick t of a run, and how far toward the next one
  Viewer.prototype.index = function (tr, t) {
    var f = tr.frames, lo = 0, hi = f.length - 1;
    if (t <= f[0][0]) return [0, 0];
    if (t >= f[hi][0]) return [hi, 0];
    while (hi - lo > 1) {
      var mid = (lo + hi) >> 1;
      if (f[mid][0] <= t) lo = mid; else hi = mid;
    }
    var a = f[lo], b = f[hi];
    if (b[0] - a[0] > 3 || jumpBreak(a, b)) return [lo, 0];
    return [lo, (t - a[0]) / (b[0] - a[0])];
  };

  Viewer.prototype.at = function (tr, t) {
    var ix = this.index(tr, t), f = tr.frames, a = f[ix[0]], k = ix[1];
    if (!k) return a;
    var b = f[ix[0] + 1];
    return [t, a[1] + (b[1] - a[1]) * k, a[2] + (b[2] - a[2]) * k, a[3], a[4], a[5], a[6]];
  };

  // the page's layout as the drawing needs it, read when the viewer's size changes (resize, from the
  // observer of replay-controls.js) and not in every frame, where a read after the frame's writes
  // would make the browser lay the page out again each time
  // docked: the controls lie in the dock below the map (style.css decides when, the dock then is a box)
  Viewer.prototype.docked = function () { return !!this.isDocked; };
  Viewer.prototype.measure = function () {
    this.isDocked = !!this.dock && getComputedStyle(this.dock).display !== 'contents';
    // the dock under the map: the bar never hides there (setupIdle, style.css)
    this.box.classList.toggle('rp-docked', this.isDocked);
    var docked = this.isDocked, k = this.keysEl;
    this.barH = this.bar && !docked ? this.bar.offsetHeight : 0;
    // how far the keys slide down while the bar is away (style.css .rp-idle)
    this.box.style.setProperty('--rp-bar-h', (this.barH || 40) + 'px');
    if (!k) return;
    // the keyboard stays just above the bar (the bar grows when its buttons wrap)
    var bottom = docked ? '' : (this.barH || 40) + 8 + 'px';
    if (k.style.bottom !== bottom) k.style.bottom = bottom;
    this.keysBox = !docked && k.offsetWidth ? { x0: k.offsetLeft - 6, y0: k.offsetTop - 4,
      x1: k.offsetLeft + k.offsetWidth + 6, y1: k.offsetTop + k.offsetHeight + 4 } : null;
  };
  Viewer.prototype.overlayHeight = function () { return this.barH || 0; };
  Viewer.prototype.resize = function () {
    this.measure();
    // the canvas's own size (the same as the box's, unless the teleport editor's panel stands beside the map
    // in the full screen: tele-editor.js, style.css .tele-full)
    var r = (this.stage || this.canvas).getBoundingClientRect(), dpr = window.devicePixelRatio || 1;
    if (this.W === r.width && this.H === r.height && this.dpr === dpr) return;
    this.W = Math.max(50, r.width);
    this.H = Math.max(50, r.height);
    this.dpr = dpr;
    [this.canvas, this.glCanvas].forEach(function (c) {
      c.width = Math.round(r.width * dpr);
      c.height = Math.round(r.height * dpr);
    });
  };

  Viewer.prototype.fit = function () {
    var b = this.bounds;
    if (!b && this.tracks.length) {
      b = { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity };
      this.tracks.forEach(function (tr) {
        tr.frames.forEach(function (f) {
          b.x0 = Math.min(b.x0, f[1]); b.x1 = Math.max(b.x1, f[1]); b.y0 = Math.min(b.y0, f[2]); b.y1 = Math.max(b.y1, f[2]);
        });
      });
    }
    if (!b) return;
    var w = Math.max(200, b.x1 - b.x0), h = Math.max(200, b.y1 - b.y0);
    this.cam.x = (b.x0 + b.x1) / 2;
    var barHeight = this.overlayHeight();
    this.cam.z = Math.min(this.W / (w * 1.06), Math.max(1, this.H - barHeight) / (h * 1.06));
    this.cam.y = (b.y0 + b.y1) / 2 + barHeight / (2 * this.cam.z);
    this.fitted = true;
  };

  Viewer.prototype.centerOn = function (tr, t) {
    this.fitted = false;
    var p = this.at(tr, t);
    this.cam.x = p[1];
    this.cam.y = p[2] - 10;
    if (this.cam.z < 1.6 && !this.manualZoom) this.cam.z = this.normalZoom;
  };

  Viewer.prototype.zoomAt = function (k, mx, my) {
    this.manualZoom = true;
    this.fitted = false;
    var wx = (mx - this.W / 2) / this.cam.z + this.cam.x, wy = (my - this.H / 2) / this.cam.z + this.cam.y;
    var z = Math.min(16, Math.max(0.02, this.cam.z * k));
    this.cam.z = z;
    if (!this.follow) {
      this.cam.x = wx - (mx - this.W / 2) / z;
      this.cam.y = wy - (my - this.H / 2) / z;
    }
  };

  Viewer.prototype.invalidate = function () {
    if (!this.renderFrame || this.frameRequest || !this.box.isConnected) return;
    this.frameRequest = requestAnimationFrame(this.renderFrame);
  };

  Viewer.prototype.loop = function () {
    var self = this;
    if (!this.box.isConnected) return;
    this.bind();
    this.renderFrame = function (now) {
      self.frameRequest = 0;
      if (!self.box.isConnected) return;
      if (self.live && self.tracks.length) {
        self.t = Math.min(self.len,self.t+Math.max(0,Math.min(100,now-self.last))*.06);
      } else if (self.playing) {
        var dt = Math.min(100, now - self.last);
        self.t = Math.min(self.len, self.t + dt * 0.06 * self.speed);
        if (self.t >= self.len) {
          self.playing = false;
          self.playButton();
          self.announce();
        }
      }
      self.last = now;
      self.draw();
      // the weather of the map page and of the live map moves by itself (weatherMoves)
      if (self.playing || self.cameraMoving || (self.live && self.t < self.len && self.tracks.length) || self.weatherMoves()) self.invalidate();
    };
    this.invalidate();
  };

  Viewer.prototype.draw = function () {
    var ctx = this.ctx, z = this.cam.z, d = this.dpr, self = this;
    // another map (the live map) can have another weather or none: its button with it
    if (this.weatherType() !== this.weatherShown) this.showWeatherButton();
    // the run the camera follows (a click on a name in the corner chooses it)
    var ft = this.tracks[this.fi || 0] || this.tracks[0];
    this.cameraMoving = false;
    if (this.follow && this.tracks.length) {
      var p0 = this.at(ft, this.t);
      // the camera glides after the runner (his chest, not his feet)
      this.cam.x += (p0[1] - this.cam.x) * 0.25;
      this.cam.y += (p0[2] - 10 - this.cam.y) * 0.25;
      this.cameraMoving = Math.abs(p0[1] - this.cam.x) + Math.abs(p0[2] - 10 - this.cam.y) > 0.02;
    }
    var soldiers = this.tracks.map(function (tr) {
      var now=tr.history && window.ZsDemo.playerAt(tr.history,self.t);
      if (now && now!==tr.currentPlayer) {
        tr.currentPlayer=now; tr.meta.team=now.team; tr.meta.name=now.name.trim();
        if (!self.demos && tr.legendDot && tr.meta.label !== tr.meta.name) {
          tr.meta.label = tr.meta.name;
          tr.legendDot.nextSibling.nodeValue = tr.meta.label;
        }
        if (tr.appearance) {
          var rgb=function (c) {return '#'+(c & 0xffffff).toString(16).padStart(6,'0');};
          tr.meta.color=tr.appearance.main=rgb(now.shirt);
          tr.appearance.pants=rgb(now.pants); tr.appearance.skin=rgb(now.skin);
          if (tr.legendDot) tr.legendDot.style.background=tr.meta.color;
        }
      }
      return self.soldier(tr);
    });
    if (this.gl) {
      // the soldiers behind the front polygons, as the game draws them (the first runner on top)
      this.gl.draw(this.W, this.H, d, this.cam, this.opt, function (g) {
        var list = [];
        for (var n = self.tracks.length - 1; n >= 0; n--) {
          if (soldiers[n]) self.gostek.quads(g, soldiers[n].parts, self.colors(self.tracks[n]), list);
        }
        // the sparks after the soldiers, as the game draws them
        self.tracks.forEach(function (tr) {
          if (tr.sparks && tr.sparks.length) self.gostek.quads(g, self.gostek.sparkParts(tr.sparks, self.t, []), {}, list);
        });
        g.sprites(list);
        // the weather in the pass of the sparks, as the game draws it: over the soldiers, under the sceneries of
        // level 1, the front polygons and the sceneries of level 2
        self.drawWeather(g);
      });
    }
    ctx.setTransform(d, 0, 0, d, 0, 0);
    ctx.clearRect(0, 0, this.W, this.H);
    if (!this.gl) {
      ctx.fillStyle = '#0b0e14';
      ctx.fillRect(0, 0, this.W, this.H);
    }
    ctx.setTransform(z * d, 0, 0, z * d, (this.W / 2 - this.cam.x * z) * d, (this.H / 2 - this.cam.y * z) * d);
    if (!this.gl && this.layers) {
      ORDER.forEach(function (k) {
        ctx.fillStyle = FILL[k];
        ctx.fill(self.layers[k]);
      });
    }
    var recorded = ft && ft.world;
    if (recorded !== this.activeWorld) {
      this.activeWorld = recorded;
      this.shots = recorded && recorded.shots;
      this.booms = recorded && recorded.booms;
      this.shotsReady = !!this.booms;
    }
    this.drawnFlags = 0;
    if (recorded) {
      this.drawFieldObjects(ctx, recorded);
      this.drawKits(ctx, recorded);
    }
    this.hasFlagSnapshot = !!this.drawnFlags;
    this.drawSpawns(ctx, z, !!recorded || !!this.live);
    this.drawColliders(ctx, z);
    // the editor draws its own set (assets/tele-editor.js), else the published one
    if (this.teleEditor) this.teleEditor.draw(ctx, z);
    else if (this.teles && this.shows('teles')) this.drawTeleSet(ctx, this.teles, z, null);
    // the whole ways: of every run side by side; of a demo's players only the one followed (fifteen players'
    // ways over a whole match hide the map) - all of them with the button of the ways
    var whole = this.allPaths || this.live || this.lines === false ? [] : this.tracks.filter(function (tr) {
      return !self.demo || self.tracks.length === 1 || tr === ft;
    });
    // all the ways, or the only whole one, come from a picture of their own (wayLayer); runs side by side
    // are each drawn on the map between the trails, as their order wants
    var layered = whole.length === 1 ? whole[0] : null;
    if (this.allPaths) {
      // the ways added up in light: one way faint, a way taken often bright
      this.drawWays(ctx, this.tracks.map(function (tr) { return tr.path; }), null);
    } else if (!layered) {
      this.wayLayer = null;
    }
    this.cps.forEach(function (c, i) {
      ctx.strokeStyle = 'rgba(255,183,3,0.9)';
      ctx.lineWidth = 2 / z;
      ctx.setLineDash([6 / z, 4 / z]);
      ctx.beginPath();
      ctx.arc(c.x, c.y, c.r, 0, Math.PI * 2);
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.fillStyle = 'rgba(255,183,3,0.95)';
      ctx.font = (14 / z) + 'px system-ui, sans-serif';
      ctx.fillText(String(i + 1), c.x - 4 / z, c.y + 5 / z);
    });
    this.tracks.forEach(function (tr) {
      if (self.live || self.lines === false) return;
      ctx.strokeStyle = tr.meta.color;
      if (tr === layered) {
        self.drawWays(ctx, [tr.path], tr.meta.color);
      } else if (whole.indexOf(tr) >= 0) {
        ctx.globalAlpha = 0.45;
        ctx.lineWidth = 1.5 / z;
        ctx.stroke(tr.path);
      }
      ctx.globalAlpha = 1;
      // the last second of the way: only the life it is in (no line from where it died or capped to where it
      // came back), nothing while it is dead
      ctx.beginPath();
      var life = self.pieces(tr), from = Math.max(0, self.t - 60), pen = false, was = -1;
      for (var s = from; s <= self.t + 1e-6; s += 2) {
        if (!self.alive(tr, s)) { pen = false; continue; }
        var ix = self.index(tr, s), q = self.at(tr, s), l = life[ix[0]];
        if (!pen || l !== was) ctx.moveTo(q[1], q[2]); else ctx.lineTo(q[1], q[2]);
        pen = true;
        was = l;
      }
      ctx.lineWidth = 3 / z;
      ctx.stroke();
    });
    for (var i = this.tracks.length - 1; i >= 0; i--) {
      if (!this.live) this.drawChute(ctx, this.tracks[i]);
      this.drawRunner(ctx, this.tracks[i], z, soldiers[i]);
    }
    this.drawShots(ctx);
    if (!this.gl && this.gostek && this.gostek.ready) {
      this.tracks.forEach(function (tr) {
        if (tr.sparks && tr.sparks.length) self.gostek.draw(ctx, self.gostek.sparkParts(tr.sparks, self.t, []), {});
      });
    }
    ctx.setTransform(d, 0, 0, d, 0, 0);
    if (this.tracks.length) {
      // the keys are those of the player followed; the clock of a demo is the whole demo's
      var p = this.at(ft, this.t), elapsed = fmt(this.t);
      if (this.slider && !this.scrub) this.slider.value = Math.round(this.t);
      var timeline = elapsed + ' / ' + fmt(this.len);
      if (this.timeEl && this.timeEl.textContent !== timeline) {
        this.keyTimeEl.textContent = elapsed;
        this.timeEl.textContent = timeline;
      }
      if (this.keyEls) {
        for (var k in this.keyEls) this.keyEls[k].classList.toggle('on', !!(p[3] & +k));
      }
      if (this.demo) this.drawTexts(ctx);
    }
  };

  // ---------------- the weather of the map ----------------

  // the map's weather (1 rain, 2 sandstorm, 3 snow) where the map is drawn in WebGL, else 0
  Viewer.prototype.weatherType = function () {
    var w = this.gl && this.pms ? this.pms.weather : 0;
    return WEATHER[w] ? w : 0;
  };

  // the weather of a replay or a demo goes with its clock (it stops with a pause, follows the speed); that of the map
  // page and of the live map goes in real time
  Viewer.prototype.weatherRealTime = function () { return !!this.live || !this.tracks.length; };

  // the tick the weather is at; still for a visitor who asked for less motion
  Viewer.prototype.weatherClock = function () {
    if (lessMotion()) return 0;
    return this.weatherRealTime() ? performance.now() * 0.06 : this.t;
  };

  // the weather wants the next frame by itself: it is shown and moves in real time, the page and the viewer are on the
  // screen (a replay's weather moves only while it plays, and then the frames come anyway)
  Viewer.prototype.weatherMoves = function () {
    var type = this.weatherOn ? this.weatherType() : 0;
    return !!type && this.weatherRealTime() && !lessMotion() && !document.hidden && this.onScreen !== false &&
      !!this.weatherCanvas(type);
  };

  // the texture of the map's weather (a canvas), null while it is made; looked up again only for another kind
  Viewer.prototype.weatherCanvas = function (type) {
    if (this.weatherFor !== type || !this.weatherTex) {
      var self = this;
      if (!this.weatherDone) this.weatherDone = function () { self.invalidate(); };
      this.weatherFor = type;
      this.weatherTex = weatherTexture(this.assets, type, this.weatherDone);
    }
    return this.weatherTex;
  };

  // the weather's button: shown while the map has weather (the live map changes maps), its kind's icon and name
  Viewer.prototype.showWeatherButton = function () {
    var b = this.btnWeather, type = this.weatherType();
    this.weatherShown = type;
    if (!b) return;
    b.hidden = !type;
    // .rp-bar button sets its display: the hidden attribute alone would not hide it
    b.style.display = type ? '' : 'none';
    if (!type) return;
    var name = this.L.weather || 'Weather', kind = this.L['weather_' + type];
    b.firstChild.className = 'fa-solid fa-' + WEATHER[type].icon;
    b.title = kind ? name + ' – ' + kind : name;
  };

  // the weather moves only while it can be seen: from the first frame with weather on, the viewer on the screen
  // (IntersectionObserver) and the page shown are watched, and a frame is asked for as soon as they come back (or the
  // wish for less motion changes)
  Viewer.prototype.watchWeather = function () {
    var self = this, seen = null;
    this.weatherWatched = true;
    function again() {
      if (!self.box.isConnected) {
        document.removeEventListener('visibilitychange', again);
        if (motionQuery && motionQuery.removeEventListener) motionQuery.removeEventListener('change', again);
        return;
      }
      if (!document.hidden) self.invalidate();
    }
    if (window.IntersectionObserver) {
      seen = new IntersectionObserver(function (entries) {
        if (!self.box.isConnected) { seen.disconnect(); return; }
        var on = entries[entries.length - 1].isIntersecting;
        if (on === self.onScreen) return;
        self.onScreen = on;
        if (on) self.invalidate();
      });
      seen.observe(this.box);
    }
    document.addEventListener('visibilitychange', again);
    if (motionQuery && motionQuery.addEventListener) motionQuery.addEventListener('change', again);
  };

  // The weather over the whole view, in the pass of the sparks. Each layer keeps the place in its texture at the
  // middle of the view (st.c, within one repeat, so the numbers stay small); a frame moves it by the camera's move -
  // the weather stays with the world through a pan, a jump of the follow camera or a zoom about a point - and by the
  // weather's own move since the last frame. Zoomed out past the kind's zoom (WEATHER_ZOOM) the layers grow with the
  // zoom (grow): their size and speed on the screen stay those at that zoom. No allocation in a frame.
  Viewer.prototype.drawWeather = function (g) {
    var type = this.weatherOn ? this.weatherType() : 0;
    if (!type) return;
    var tex = this.weatherCanvas(type);
    if (!tex) return;
    if (!this.weatherWatched) this.watchWeather();
    var W = WEATHER[type], cam = this.cam, z = cam.z, grow = Math.max(1, (W.zoom || WEATHER_ZOOM) / z), t = this.weatherClock();
    var st = this.weatherState;
    if (!st || st.type !== type) {
      st = this.weatherState = { type: type, fresh: true, t: t, x: cam.x, y: cam.y, c: new Float64Array(6),
        C: new Float32Array(6), N: new Float32Array(12), A: new Float32Array(3) };
    }
    var dx = cam.x - st.x, dy = cam.y - st.y;
    for (var i = 0; i < 3; i++) {
      var L = W.layers[i];
      if (!L) { st.A[i] = 0; continue; }
      // the units of a repeat of the layer's texture (wide: grown when zoomed out); the rain leans as it falls
      var period = WEATHER_PERIOD * L.s, wide = period * grow, lean = W.slant ? L.v[0] / L.v[1] : 0;
      var mx = weatherAt(L, 0, t, i), my = weatherAt(L, 1, t, i), u, v;
      if (st.fresh) {
        u = (cam.x - mx - lean * (cam.y - my)) / wide + 0.37 * i;
        v = (cam.y - my) / wide + 0.61 * i;
      } else {
        var ox = mx - weatherAt(L, 0, st.t, i), oy = my - weatherAt(L, 1, st.t, i);
        u = st.c[2 * i] + (dx - lean * dy) / wide - (ox - lean * oy) / period;
        v = st.c[2 * i + 1] + dy / wide - oy / period;
      }
      u -= Math.floor(u);
      v -= Math.floor(v);
      st.c[2 * i] = st.C[2 * i] = u;
      st.c[2 * i + 1] = st.C[2 * i + 1] = v;
      // from the middle of the view to its corners: half its size in css pixels, in units, in repeats of the layer
      var k = 1 / (z * wide);
      st.N[4 * i] = this.W / 2 * k;
      st.N[4 * i + 1] = lean * this.H / 2 * k;
      st.N[4 * i + 2] = 0;
      st.N[4 * i + 3] = -this.H / 2 * k;
      st.A[i] = L.a * WEATHER_ALPHA;
    }
    st.fresh = false;
    st.t = t;
    st.x = cam.x;
    st.y = cam.y;
    g.drawWeather(tex, st.C, st.N, st.A);
  };

  // The whole ways (a long demo's are long) drawn into a picture of their own, the view and a margin round it
  // in the view's pixels, and in a frame only that picture put on the view. It is drawn again when the ways,
  // their colour, the zoom or the size of the view change, when the view leaves it, and when the camera stops
  // between two pixels: a moving camera puts it on the nearest whole pixel, a still view gets it exact.
  // color: the one way of a run (in its colour, see-through); null: all the ways added up in light.
  Viewer.prototype.drawWays = function (ctx, paths, color) {
    var z = this.cam.z, d = this.dpr, k = z * d, vw = this.canvas.width, vh = this.canvas.height;
    // where draw() puts the world on the view
    var tx = (this.W / 2 - this.cam.x * z) * d, ty = (this.H / 2 - this.cam.y * z) * d;
    var key = [color, k, vw, vh, ctx.lineJoin, ctx.lineCap, ctx.miterLimit].join('|');
    var L = this.wayLayer;
    var same = !!L && L.key === key && L.paths.length === paths.length &&
      L.paths.every(function (p, i) { return p === paths[i]; });
    var ox = same ? tx - L.tx : 0, oy = same ? ty - L.ty : 0, rx = Math.round(ox), ry = Math.round(oy);
    // on its pixels within a fiftieth of one; the camera still: it moved less than a five hundredth since
    // the last frame (a gliding camera is drawn again once, when it has as good as stopped)
    var exact = Math.abs(ox - rx) < 0.02 && Math.abs(oy - ry) < 0.02;
    var still = same && Math.abs(tx - L.lastX) < 0.002 && Math.abs(ty - L.lastY) < 0.002;
    if (!same || rx > 0 || ry > 0 || rx + L.w < vw || ry + L.h < vh || (!exact && still)) {
      // the margin: a quarter of the view (64 to 384 px), most of it ahead of a moving camera
      var m = Math.max(64, Math.min(384, Math.round(Math.max(vw, vh) / 4)));
      var w = vw + 2 * m, h = vh + 2 * m, canvas = (L && L.canvas) || document.createElement('canvas');
      var dx = L ? tx - L.lastX : 0, dy = L ? ty - L.lastY : 0;
      rx = -Math.round(m * (1 + 0.75 * Math.sign(Math.abs(dx) > 0.5 ? dx : 0)));
      ry = -Math.round(m * (1 + 0.75 * Math.sign(Math.abs(dy) > 0.5 ? dy : 0)));
      if (canvas.width !== w) canvas.width = w;
      if (canvas.height !== h) canvas.height = h;
      L = this.wayLayer = { canvas: canvas, w: w, h: h, key: key, paths: paths, tx: tx - rx, ty: ty - ry };
      var g = canvas.getContext('2d');
      g.setTransform(1, 0, 0, 1, 0, 0);
      g.globalCompositeOperation = 'source-over';
      g.globalAlpha = 1;
      g.clearRect(0, 0, w, h);
      g.setTransform(k, 0, 0, k, L.tx, L.ty);
      if (color) {
        // as draw() strokes the way of a run straight on the view
        g.lineJoin = ctx.lineJoin;
        g.lineCap = ctx.lineCap;
        g.miterLimit = ctx.miterLimit;
        g.globalAlpha = 0.45;
        g.lineWidth = 1.5 / z;
        g.strokeStyle = color;
      } else {
        g.globalCompositeOperation = 'lighter';
        g.lineJoin = 'round';
        g.lineCap = 'round';
        g.lineWidth = 2.2 / z;
        g.strokeStyle = 'rgba(255, 120, 40, 0.13)';
      }
      paths.forEach(function (p) { g.stroke(p); });
      exact = true;
    }
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.globalAlpha = 1;
    ctx.globalCompositeOperation = color ? 'source-over' : 'lighter';
    ctx.imageSmoothingEnabled = false;
    ctx.drawImage(L.canvas, -rx, -ry, vw, vh, 0, 0, vw, vh);
    ctx.restore();
    L.lastX = tx;
    L.lastY = ty;
    // put on a whole pixel: once the camera stops, a frame more draws it exactly
    if (!exact) this.invalidate();
  };

  // the colours of a runner's soldier: the shirt and the helmet in the colour of the run
  Viewer.prototype.colors = function (tr) {
    return tr.appearance || { main: tr.meta.color, pants: '#3b4252', skin: '#e6b478', none: '#ffffff' };
  };

  // the soldier of a runner at this moment: its skeleton (between two ticks), its side, its parts
  Viewer.prototype.soldier = function (tr) {
    if (!this.gostek || !this.gostek.ready || !tr.tl || !this.alive(tr, this.t)) return null;
    var ix = this.index(tr, this.t), i = ix[0], k = ix[1], f = tr.frames;
    var a = this.gostek.pose(f, tr.tl, i), pose = a;
    // between two ticks the skeleton glides, unless the soldier turns round (it would fold up)
    if (k > 0) {
      if (tr.tl[i + 1].dir === tr.tl[i].dir) {
        var b = this.gostek.pose(f, tr.tl, i + 1);
        pose = [];
        for (var n = 1; n <= 20; n++) pose[n] = [a[n][0] + (b[n][0] - a[n][0]) * k, a[n][1] + (b[n][1] - a[n][1]) * k];
      } else {
        // Keep the facing until the next tick while the whole pose moves with its root.
        var dx = (f[i + 1][1] - f[i][1]) * k, dy = (f[i + 1][2] - f[i][2]) * k;
        pose = a.map(function (p) { return [p[0] + dx, p[1] + dy]; });
      }
    }
    var dir = tr.tl[i].dir;
    // the burning jets show the feet with their flames (GostekGraphics: Jetpack and JetsCount > 0)
    return { pose: pose, dir: dir, st: f[i][6], parts: this.gostek.parts(pose, dir, !!tr.tl[i].jet, this.weaponAt(tr, this.t), tr.tl[i].inHand) };
  };

  // the lives of a run: a new one at every spawn and after every gap of more than 3 ticks (dead), by frame
  Viewer.prototype.lives = function (tr) {
    if (tr.life) return tr.life;
    var f = tr.frames, out = new Array(f.length), n = 0;
    for (var i = 0; i < f.length; i++) {
      if (i > 0 && ((f[i][6] & TF_SPAWN) || f[i][0] - f[i - 1][0] > 3)) n++;
      out[i] = n;
    }
    return (tr.life = out);
  };

  // the pieces of the way, by frame: a new one where a life starts and where a teleport or a pad moved the
  // soldier (the trail of the last second draws no line over such a jump)
  Viewer.prototype.pieces = function (tr) {
    if (tr.pieces) return tr.pieces;
    var f = tr.frames, out = new Array(f.length), n = 0;
    for (var i = 0; i < f.length; i++) {
      if (i > 0 && ((f[i][6] & TF_SPAWN) || f[i][0] - f[i - 1][0] > 3 || jumpBreak(f[i - 1], f[i]))) n++;
      out[i] = n;
    }
    return (tr.pieces = out);
  };

  // the soldier of a run is there at tick t: from its first frame on, not while dead (a gap of the frames),
  // in a demo not after its last frame (it left); a run stays where it ended
  Viewer.prototype.alive = function (tr, t) {
    var f = tr.frames, i = this.index(tr, t)[0];
    if (t < f[0][0]) return false;
    if (i + 1 < f.length) return !(f[i + 1][0] - f[i][0] > 3 && t > f[i][0] + 3);
    return !this.demo || t <= f[i][0] + 3;
  };

  // the weapons of a demo's player at tick t ({w, w2, ammo, fired}), null without them
  Viewer.prototype.weaponAt = function (tr, t) {
    var list = tr.wpn;
    if (!list || !list.length) return null;
    var lo = 0, hi = list.length - 1;
    while (lo < hi) {
      var mid = (lo + hi + 1) >> 1;
      if (list[mid].tick <= t) lo = mid; else hi = mid - 1;
    }
    var e = list[lo], fired = false, s = tr.shots;
    if (s) {
      // a shot of the last 3 ticks shows the flash of the weapon (Soldier.Fired)
      var a = 0, b = s.length;
      while (a < b) {
        var m = (a + b) >> 1;
        if (s[m] <= t - 3) a = m + 1; else b = m;
      }
      fired = a < s.length && s[a] <= t;
    }
    return { w: e.w, w2: e.w2, ammo: e.ammo, fired: fired };
  };

  // the moves of the weapons on the body (Sprites.pas, Control.pas), from the demo's events: the recoil of
  // every shot (by the weapon, crouching the aim's), a punch, the throw of a grenade (it leaves the hand at the
  // end of the swing), the change of the weapon (the two weapons swap places), the reload (the clip ran out);
  // a move of the body that is not the weapons' (a roll, lying down, getting up) stays
  Viewer.prototype.weaponMoves = function (tr, shots, wpn) {
    var A = this.gostek.anims, f = tr.frames, tl = tr.tl, acts = [];
    if (!tl) return;
    var at = {};
    for (var i = 0; i < f.length; i++) at[f[i][0]] = i;
    shots.forEach(function (b) {
      var i = at[b.tick];
      if (i === undefined) return;
      if (b.w === 255 || b.w === 11) acts.push([b.tick, 'punch']);
      else if (b.w === 50 || b.w === 51 || b.w === 52) return;
      else {
        var r = recoilOf(b.w, tl[i].pos === 1);
        if (r) acts.push([b.tick, r]);
      }
    });
    for (var k = 1; k < wpn.length; k++) {
      var a = wpn[k - 1], e = wpn[k];
      if (e.w !== a.w && e.w === a.w2) acts.push([e.tick, 'change']);
      else if (e.w === a.w && e.ammo === 0 && a.ammo > 0) acts.push([e.tick, e.w === 15 || e.w === 16 ? 'reloadbow' : 'reload']);
    }
    acts.sort(function (x, y) { return x[0] - y[0]; });
    acts.forEach(function (act) {
      var an = A[act[1]];
      if (!an) return;
      var len = an.frames.length * an.speed;
      for (var d = 0; d < len; d++) {
        var j = at[act[0] + d];
        if (j === undefined) break;
        if (BODY_KEEP[tl[j].bid] || tl[j].pos === 2) continue;
        tl[j] = { lid: tl[j].lid, lf: tl[j].lf, bid: act[1], bf: 1 + Math.floor(d / an.speed), dir: tl[j].dir, pos: tl[j].pos, jet: tl[j].jet };
      }
    });
  };

  // ThrowGrenade starts on a held key. Releasing before frame 15 cancels the
  // throw, frames 15..35 release on key-up and frame 36 releases automatically.
  Viewer.prototype.grenadeMoves = function (tr, shots) {
    if (!this.gostek.anims.throw) return;
    var f = tr.frames, presses = [], held = false, press, self = this;
    for (var i = 0; i < f.length; i++) {
      var t = f[i][0], down = !!(f[i][3] & K_NADE);
      if (!i || (f[i][6] & TF_SPAWN) || t - f[i-1][0] > 3) held = false;
      if (down && !held) {
        press = {start:t, end:t, life:i};
        presses.push(press);
      }
      if (down) press.end = Math.min(t,press.start+35);
      held = down;
    }
    var byTick = new Map(presses.map(function (p) { return [p.start,p]; }));
    shots.forEach(function (b) {
      if ((b.w !== 50 && b.w !== 51) || b.tick < f[0][0] || b.tick > tr.len) return;
      var i = self.index(tr,b.tick)[0], life = self.lives(tr)[i], p;
      // Prefer the recorded input. Small packet delays can move either edge.
      for (var s = b.tick-10; s >= b.tick-41; s--) {
        var found = byTick.get(s);
        if (found && !found.confirmed && Math.abs(found.end+1-b.tick)<=8 && self.lives(tr)[found.life]===life) { p=found; break; }
      }
      if (!p) {
        // Sparse demos may omit the press entirely. Estimate its frame from the
        // recorded launch velocity with stock weapon physics; never alter the shot.
        var prev=f[Math.max(0,i-1)], cur=f[i], dt=Math.max(1,cur[0]-prev[0]);
        var speed=Math.hypot(b.vx-(cur[1]-prev[1])/dt,b.vy-(cur[2]-prev[2])/dt);
        var nearest=15, error=Infinity;
        for (var frame=15;frame<=36;frame++) {
          var diff=Math.abs(speed-frame/5*(frame<24 ? .65 : 1));
          if (diff<error) {error=diff;nearest=frame;}
        }
        p={start:b.tick-nearest+1,life:i};
        presses.push(p);
      }
      p.start = Math.max(b.tick-35, Math.min(b.tick-14,p.start));
      p.end = b.tick; p.confirmed = true; p.weapon=b.w;
    });
    var lives=self.lives(tr);
    presses.forEach(function (p) {
      var i=self.index(tr,p.start)[0];
      for (; i<f.length && f[i][0]<=p.end; i++) {
        var age=f[i][0]-p.start, pose=tr.tl[i];
        if (age<0 || lives[i]!==lives[p.life] || BODY_KEEP[pose.bid]) continue;
        pose.bid='throw'; pose.bf=Math.min(age+1,self.gostek.anims.throw.frames.length);
        pose.inHand=p.confirmed && f[i][0]<p.end ? p.weapon : 0;
      }
    });
  };

  // a soldier of another player at a tick where a bullet passes from (x0, y0) to (x1, y1): its body as a circle
  // of 11 pixels round its chest
  Viewer.prototype.hitSoldier = function (owner, tick, x0, y0, x1, y1) {
    var soldiers=this.activeWorld && this.activeWorld.soldiers || this.tracks;
    for (var k = 0; k < soldiers.length; k++) {
      var tr = soldiers[k];
      if (tr.world !== this.activeWorld || (tr.meta.num || (tr.world && tr.world.runner)) === owner ||
          tick < tr.frames[0][0] || tick > tr.len || !this.alive(tr, tick)) continue;
      var q = this.at(tr, tick), cx = q[1], cy = q[2] - 10;
      if (Math.max(x0, x1) < cx - 12 || Math.min(x0, x1) > cx + 12 || Math.max(y0, y1) < cy - 24 || Math.min(y0, y1) > cy + 24) continue;
      var dx = x1 - x0, dy = y1 - y0, l2 = dx * dx + dy * dy, u = l2 ? ((cx - x0) * dx + (cy - y0) * dy) / l2 : 0;
      u = Math.max(0, Math.min(1, u));
      var ex = x0 + u * dx - cx, ey = y0 + u * dy - cy;
      if (ex * ex + ey * ey < 11 * 11) return true;
    }
    return false;
  };

  // the part of the way (dx, dy) from (x, y) after which a point enters the circle; Infinity when it misses it
  function circleEntry(x, y, dx, dy, cx, cy, radius) {
    var ox=x-cx, oy=y-cy;
    if (!(radius>0) || Math.abs(ox)>radius+Math.abs(dx) || Math.abs(oy)>radius+Math.abs(dy)) return Infinity;
    var outside=ox*ox+oy*oy-radius*radius;
    if (outside<=0) return 0;
    var length2=dx*dx+dy*dy, dot=ox*dx+oy*dy, disc=dot*dot-length2*outside;
    if (dot>=0 || disc<0 || !length2) return Infinity;
    var hit=(-dot-Math.sqrt(disc))/length2;
    return hit<=1 ? hit : Infinity;
  }

  function firstCollider(colliders, x, y, dx, dy) {
    var first=Infinity;
    for (var c of colliders) first=Math.min(first,circleEntry(x,y,dx,dy,c[0],c[1],c[2]/1.7));
    return first;
  }

  // TBullet.Update checks the map twice for a frag, before BulletParts.Euler.
  function bounceFrag(world, p, offsetY, team) {
    var steps=Math.max(1,Math.trunc(Math.max(Math.abs(p.vx),Math.abs(p.vy))/2.5));
    var stepX=Math.fround(p.vx/steps), stepY=Math.fround(p.vy/steps);
    for (var i=0;i<steps;i++) {
      var x=Math.fround(p.x+stepX*i), y=Math.fround(p.y+offsetY+stepY*i);
      var poly=world.solidPolyAt(x,y,team);
      if (poly<0) continue;
      var edge=world.closestPerp(poly,p.x,p.y);
      var length=Math.fround(Math.hypot(edge.x,edge.y)) || 1;
      var nx=Math.fround(edge.x/length), ny=Math.fround(edge.y/length);
      p.x=x; p.y=y;
      p.vx=Math.fround(Math.fround(p.vx-Math.fround(nx*edge.d))*GRENADE_SURFACE);
      p.vy=Math.fround(Math.fround(p.vy-Math.fround(ny*edge.d))*GRENADE_SURFACE);
      return;
    }
  }

  function fragFlight(b, world, colliders, team) {
    var p={x:b.x,y:b.y,vx:b.vx,vy:b.vy}, path=[p.x,p.y], segments=[];
    for (var age=1;age<=b.s.t;age++) {
      if (world) {
        bounceFrag(world,p,-2,team);
        bounceFrag(world,p,0,team);
      }
      segments.push(p.x,p.y,p.vx,p.vy);
      var entry=age>3 ? firstCollider(colliders,p.x,p.y,p.vx,p.vy) : Infinity;
      if (entry<=1 || age===b.s.t) {
        path.push(p.x,p.y);
        return {world:world,path:path,segments:segments,checked:0,colliderEntry:entry,
          impact:{tick:b.tick+age,x:p.x,y:p.y,cause:entry<=1?'collider':'timeout'}};
      }
      // Soldat stores each vector operation in Single. Even a sub-pixel drift
      // changes which side of a thin or overlapping polygon the next probe hits.
      p.vy=Math.fround(p.vy+BULLET_GRAV);
      p.x=Math.fround(p.x+p.vx); p.y=Math.fround(p.y+p.vy);
      p.vx=Math.fround(p.vx*BULLET_DAMP);
      p.vy=Math.fround(p.vy*BULLET_DAMP);
      path.push(p.x,p.y);
    }
  }

  var FRAG_BODY_PARTS=[12,11,10,6,5,4,3];
  Viewer.prototype.fragBodyEntry = function (b, tick, x, y, dx, dy) {
    var first=Infinity;
    for (var tr of this.activeWorld.soldiers || this.tracks) {
      var roster=tr.history && window.ZsDemo.playerAt(tr.history,tick);
      if (tr.world!==this.activeWorld || !tr.frames.length || (roster ? roster.team : tr.meta.team)===5 ||
          tick<tr.frames[0][0] || tick>tr.len) continue;
      var slot=tr.meta.num || tr.world.runner;
      if (slot===b.num && tick-b.tick<=51) continue;
      var f=this.at(tr,tick);
      if (Math.abs(x-f[1])>40+Math.abs(dx) || Math.abs(y-f[2])>40+Math.abs(dy) || !this.alive(tr,tick)) continue;
      var index=this.index(tr,tick)[0];
      if (this.gostek && this.gostek.ready && tr.tl && tr.tl[index]) {
        var pose=this.gostek.pose(tr.frames,tr.tl,index);
        var tx=f[1]-tr.frames[index][1]-2, ty=f[2]-tr.frames[index][2];
        for (var part of FRAG_BODY_PARTS) {
          var joint=pose[part];
          first=Math.min(first,circleEntry(x,y,dx,dy,joint[0]+tx,joint[1]+ty,8));
        }
      } else {
        first=Math.min(first,circleEntry(x,y,dx,dy,f[1]-2,f[2]-9,8));
      }
    }
    return first;
  };

  Viewer.prototype.prepareFrag = function (b, world, colliders, edge) {
    if (!b.flight || b.flight.world!==world || b.geometry!==this.pms) {
      var teams=this.activeWorld && this.activeWorld.teams;
      var history=this.activeWorld?.roster?.[b.num];
      var who=history && window.ZsDemo.playerAt(history,b.tick+this.activeWorld.offset);
      b.flight=fragFlight(b,world,colliders,who ? who.team : (teams && teams[b.num]) || 0);
      b.geometry=this.pms;
    }
    var flight=b.flight, age, s=flight.segments;
    var through=Math.min(flight.impact.tick,edge)-b.tick;
    for (age=flight.checked+1;!flight.body && age<=through;age++) {
      var i=4*(age-1), x=s[i], y=s[i+1], dx=s[i+2], dy=s[i+3];
      var entry=this.fragBodyEntry(b,b.tick+age,x,y,dx,dy);
      if (entry<=1 && (b.tick+age<flight.impact.tick || entry<flight.colliderEntry)) {
        flight.body={tick:b.tick+age,x:x,y:y,cause:'player'};
      }
    }
    flight.checked=Math.max(flight.checked,through);
    b.path=flight.path;
    b.naturalBoom=flight.body || flight.impact;
  };

  // Only a detonation triggers nearby active frag/M79/LAW projectiles. Resolve events
  // in time order so a projectile triggered early cannot explode again at its old fuse time.
  function chainExplosions(shots) {
    var targets=shots.filter(function (b) { return b.w===50 || b.w===7 || b.w===13; });
    var events=targets.concat(shots.filter(function (b) { return b.w===16; }))
      .filter(function (b) { return b.boom; }).sort(function (a,b) { return a.end-b.end; });
    var first=0, exploded=new Set();
    for (var source of events) {
      if (exploded.has(source)) continue;
      var tick=source.end, queue=[source];
      exploded.add(source);
      while (first<targets.length && targets[first].tick<tick-420) first++;
      while (queue.length) {
        var origin=queue.pop().boom;
        for (var i=first;i<targets.length && targets[i].tick<=tick;i++) {
          var b=targets[i];
          if (exploded.has(b) || b.end<tick || !b.path) continue;
          // Bullet updates, including cascades, precede integration of the pool.
          var k=Math.max(0,Math.min(2*(tick-b.tick-1),b.path.length-2)), x=b.path[k], y=b.path[k+1];
          if ((x-origin.x)**2+(y-origin.y)**2>=2500) continue;
          b.end=tick; b.boom={tick:tick,x:x,y:y,cause:'chain'};
          exploded.add(b); queue.push(b);
        }
      }
    }
  }

  // where every shot of the demo flies, tick by tick, as the game moves its bullets (BulletParts: Euler, the
  // gravity 0.135, the speed times 0.99 a tick; a flame rises): a wall or a soldier stops a bullet, a grenade
  // and a flame bounce off the walls (the speed across the wall turned, all of it times 0.88), a grenade explodes
  // at its time, the M79's shell, the LAW's rocket and a flaming arrow where they hit
  Viewer.prototype.prepareShots = function () {
    this.shotsReady = true;
    var world = null, self = this;
    try {
      world = physicsWorld(this.pms);
    } catch (e) {
      world = null;
    }
    var colliders = (this.pms && this.pms.colliders) || this.flatColliders || [];
    var edge=self.live ? Math.max(0,...self.tracks.map(function (tr) { return tr.len; })) : Infinity;
    this.shots.forEach(function (b) {
      var st = shotStyle(b.w);
      b.s = st;
      if (!st) return;
      if (st.k==='frag') {
        self.prepareFrag(b,world,colliders,edge);
        b.boom=b.naturalBoom; b.end=b.boom.tick;
        return;
      }
      if (self.live && b.path && b.geometry===self.pms) {
        b.end=b.naturalEnd; b.boom=b.naturalBoom;
        return;
      }
      b.geometry=self.pms;
      var x = b.x, y = b.y, vx = b.vx, vy = b.vy, life = st.t, path = [x, y], n, end = null;
      for (n = 1; n <= life; n++) {
        vy += BULLET_GRAV - (st.rise || 0);
        var nx = x + vx, ny = y + vy;
        vx *= BULLET_DAMP;
        vy *= BULLET_DAMP;
        var w = world ? world.solidPolyAt(nx, ny) : -1;
        if (colliders.length) {
          var hit = firstCollider(colliders,x,y,nx-x,ny-y);
          if (hit <= 1) {
            var hx = x+(nx-x)*hit, hy = y+(ny-y)*hit;
            if (w < 0 || !world.pointInPoly(hx,hy,w)) {
              end = [hx,hy];
              path.push(hx,hy);
              break;
            }
          }
        }
        if (w >= 0) {
          if (st.bounce) {
            var cp = world.closestPerp(w, nx, ny), dot = vx * cp.x + vy * cp.y;
            vx = (vx - 1.6 * dot * cp.x) * GRENADE_SURFACE;
            vy = (vy - 1.6 * dot * cp.y) * GRENADE_SURFACE;
            if (st.k === 'flame') life = Math.min(life, n + 16);
            path.push(x, y);
            continue;
          }
          end = [nx, ny];
          break;
        }
        if (!st.bounce && self.hitSoldier(b.num, b.tick + n, x, y, nx, ny)) {
          end = [nx, ny];
          break;
        }
        x = nx;
        y = ny;
        path.push(x, y);
      }
      b.path = path;
      b.end = b.tick + Math.min(n, life);
      if (st.boom) b.boom = { tick: b.end, x: end ? end[0] : x, y: end ? end[1] : y };
      b.naturalEnd=b.end; b.naturalBoom=b.boom;
    });
    chainExplosions(this.shots);
    this.booms = this.shots.filter(function (b) { return b.boom; }).map(function (b) { return b.boom; })
      .sort(function (a, c) { return a.tick - c.tick; });
    if (this.activeWorld) this.activeWorld.booms = this.booms;
  };

  // a picture of the game at x, y (its top left) as GfxDrawSprite draws it: scaled, turned by r round (rx, ry)
  // of the picture, a colour multiplied in, see-through by a
  Viewer.prototype.sprite = function (ctx, key, x, y, sx, sy, rx, ry, r, a, tint) {
    var g = this.gostek, img = g && (tint ? g.tint(key, tint) : g.imgs[key]);
    if (!img && (key === 'w:frag-grenade' || key === 'w:cluster-grenade' || key === 'w:cluster'))
      img = this.worldImage('weapons-gfx/' + key.slice(2));
    if (!img) return;
    var w = img.width * GOSTEK_SCALE, h = img.height * GOSTEK_SCALE;
    ctx.save();
    ctx.globalAlpha = a === undefined ? 1 : a;
    ctx.translate(x + rx * sx, y + ry * sy);
    if (r) ctx.rotate(r);
    ctx.drawImage(img, -rx * sx, -ry * sy, w * sx, h * sy);
    ctx.restore();
  };

  // the shots in the air and the explosions at this moment, as Bullets.pas TBullet.Render and Sparks.pas draw them
  Viewer.prototype.drawShots = function (ctx) {
    var list = this.shots;
    if (!list || !list.length) return;
    if (!this.shotsReady) this.prepareShots();
    var t = this.t, self = this, lo = 0, hi = list.length;
    while (lo < hi) {
      var m = (lo + hi) >> 1;
      if (list[m].tick < t - 430) lo = m + 1; else hi = m;
    }
    for (var i = lo; i < list.length && list[i].tick <= t; i++) {
      var b = list[i];
      if (!b.s || t >= b.end || !b.path) continue;
      var dt = t - b.tick, k = Math.min(Math.floor(dt), b.path.length / 2 - 1), fr = dt - k;
      var k2 = Math.min(k + 1, b.path.length / 2 - 1);
      var px = b.path[2 * k] + (b.path[2 * k2] - b.path[2 * k]) * fr, py = b.path[2 * k + 1] + (b.path[2 * k2 + 1] - b.path[2 * k + 1]) * fr;
      var vx = b.path[2 * k2] - b.path[2 * k], vy = b.path[2 * k2 + 1] - b.path[2 * k + 1];
      if (k2 === k && k > 0) {
        vx = b.path[2 * k] - b.path[2 * k - 2];
        vy = b.path[2 * k + 1] - b.path[2 * k - 1];
      }
      var speed = Math.hypot(vx, vy), back = Math.atan2(-vy, -vx), kind = b.s.k;
      if (kind === 'plain' || kind === 'm2') {
        if (dt < 2) continue;
        // the bullet: its picture from just ahead of it back along its way, as long as its speed (BULLETTRAIL)
        var sx = speed / BULLET_TRAIL, al = Math.max(50, Math.min(230, sx * sx / 4.63 * 255)) / 255;
        this.sprite(ctx, 'w:' + (b.s.img || 'bullet'), px + vx, py + vy, sx, 1, 0, 0, back, al);
        if (dt >= 7) this.sprite(ctx, 'w:' + (b.s.img || 'bullet'), px, py, speed / 3.5, 1, 0, 0, back, BULLET_ALPHA / 2 / 255);
      } else if (kind === 'shotgun') {
        if (dt < 2) continue;
        this.sprite(ctx, 'w:spas12-bullet', px + vx, py + vy, 1, 1, 0, 0, back, 150 / 255);
        if (dt >= 3) this.sprite(ctx, 'w:bullet', px, py, speed / 9, 1, 0, 0, back, BULLET_ALPHA / 5 / 255);
      } else if (kind === 'frag') {
        if (dt >= 3) {
          var ox = vy > 0 ? -1 : 1, oy = vx > 0 ? 1 : -1;
          this.sprite(ctx, 'w:bullet', px + ox, py - 3 + oy, speed / 3, 1, 0, 0, back, 0.75 * BULLET_ALPHA / 255, '#64ff64');
        }
        this.sprite(ctx, 'w:frag-grenade', px - 1, py - 4, 1, 1, 0, 0, 0, 1);
      } else if (kind === 'clusternade') {
        this.sprite(ctx, 'w:cluster-grenade', px, py - 3, 1, 1, 2, 2, (dt * 5 * Math.PI / 180) * (vx < 0 ? -1 : 1), 1);
      } else if (kind === 'cluster') {
        this.sprite(ctx, 'w:cluster', px, py - 2, 1, 1, 0, 0, 0, 1);
      } else if (kind === 'm79') {
        if (dt < 2) continue;
        this.sprite(ctx, 'w:m79-bullet', px, py + 1, 1, 1, 1.5, 1.5, dt * 6 * Math.PI / 180, 252 / 255);
        if (dt >= 4) {
          var mx = vy > 0 ? -1 : 1, my = vx > 0 ? 1 : -1;
          this.sprite(ctx, 'w:bullet', px + mx, py + my, speed / 4, 1.3, 0, 0, back, BULLET_ALPHA / 255, '#ffff55');
        }
      } else if (kind === 'law') {
        if (dt < 2) continue;
        this.sprite(ctx, 'w:missile', px + vx, py + vy, 1, 1, 0, 0, back, 1);
        this.sprite(ctx, 'w:bullet', px, py, speed / 3, 1.5, 0, 0, back, BULLET_ALPHA / 255, '#ffb040');
      } else if (kind === 'arrow' || kind === 'flamearrow') {
        if (dt < 2) continue;
        this.sprite(ctx, 'w:arrow', px + vx, py + vy, 1, 1, 0, 0, back, 1);
        if (kind === 'arrow') this.sprite(ctx, 'w:bullet', px, py, speed / 3, 1, 0, 0, back, BULLET_ALPHA / 7 / 255);
      } else if (kind === 'knife') {
        this.sprite(ctx, 'w:knife', px, py, 1, 1, 2, 1, dt * 0.35 * (vx < 0 ? -1 : 1), 1);
      } else if (kind === 'flame') {
        // the flame burns down through the pictures of sparks-gfx/flames, from the 16th
        var left = b.end - t, fi = 16 - Math.floor(Math.max(0, Math.min(31, 32 - dt)) / 2);
        if (left > 0) this.sprite(ctx, 's:flame' + Math.max(1, Math.min(16, fi)), px - 8, py - 17, 1, 1, 0, 0, 0, 1);
      }
    }
    // the explosions (Sparks.pas style 17): 16 pictures over 48 ticks, the one before under it in grey
    (this.booms || []).forEach(function (bm) {
      var age = t - bm.tick;
      if (age < 0 || age >= 48) return;
      // the game puts its picture at x - 25, y - 50; its high-resolution pictures are 71 wide: centred on the blast
      var l = 48 - age, n = 16 - Math.round(l / 4), ex = bm.x - 35.5;
      if (n - 1 >= 1) self.sprite(ctx, 's:explode' + (n - 1), ex, bm.y - 50, 1, 1, 0, 0, 0, 100 / 255, '#aaaaaa');
      self.sprite(ctx, 's:explode' + Math.max(1, n), ex, bm.y - 50, 1, 1, 0, 0, 0, Math.min(1, (255 - 80 + l) / 255));
    });
  };

  Viewer.prototype.drawRunner = function (ctx, tr, z, sol) {
    var p = this.at(tr, this.t);
    // nothing of a soldier while it is dead or not there yet
    if (!this.alive(tr, this.t)) return;
    if (sol) {
      var pose = sol.pose, st = sol.st;
      if (!this.gl) this.gostek.draw(ctx, sol.parts, this.colors(tr));
      var style = tr.meta.team === 2 ? 1 : 2;
      if ((st & TF_FLAG) && !(this.drawnFlags & (1<<style)) && !this.hasFlagSnapshot) {
        var anchor = pose[8];
        this.drawFieldFlag(ctx,style,flagShape(anchor[0],anchor[1],style));
      }
    } else {
      this.drawSimple(ctx, tr, p, z);
    }
    if (this.tracks.length > 1 || this.live) {
      var x = p[1], top = p[2] - ((p[6] & TF_PRONE) ? 12 : (p[6] & TF_CROUCH) ? 20 : 27);
      if (sol && sol.parts.length) {
        // Match the transformed sprite rectangles used by both rendering backends.
        var left = Infinity, right = -Infinity, high = Infinity;
        sol.parts.forEach(function (part) {
          if (part.col === 'none') return;
          var m = part.m, w = part.w, h = part.h;
          left = Math.min(left, m[4] + Math.min(0,m[0]*w) + Math.min(0,m[2]*h));
          right = Math.max(right, m[4] + Math.max(0,m[0]*w) + Math.max(0,m[2]*h));
          high = Math.min(high, m[5] + Math.min(0,m[1]*w) + Math.min(0,m[3]*h));
        });
        if (Number.isFinite(high)) { x = (left + right) / 2; top = high; }
      }
      var label = tr.meta.name || tr.meta.label.replace(/\s+\d+:\d{2}[.,]\d{3}$/, '');
      ctx.save();
      ctx.font = '600 ' + (12 / z) + 'px system-ui, sans-serif';
      ctx.textAlign = 'center'; ctx.textBaseline = 'bottom'; ctx.lineJoin = 'round';
      ctx.strokeStyle = '#10151c'; ctx.lineWidth = 3 / z;
      ctx.strokeText(label, x, top - 3 / z);
      ctx.fillStyle = this.colors(tr).main;
      ctx.fillText(label, x, top - 3 / z);
      ctx.restore();
    }
  };

  Viewer.prototype.drawSimple = function (ctx, tr, p, z) {
    var x = p[1], y = p[2], st = p[6];
    var low = st & TF_PRONE ? 0.35 : (st & TF_CROUCH ? 0.7 : 1);
    ctx.save();
    ctx.translate(x, y);
    ctx.fillStyle = tr.meta.color;
    ctx.strokeStyle = '#0b0e14';
    ctx.lineWidth = 1.2 / z;
    ctx.beginPath();
    ctx.ellipse(0, -10 * low, 4.5, 10 * low, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();
    ctx.arc((st & TF_RIGHT ? 1.5 : -1.5), -23 * low, 4, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.restore();
  };

  Viewer.prototype.shows = function (group) { return !!group && !this.hiddenObjects.has(group); };

  // The "Objects" menu: a switch for each group of OBJECT_GROUPS with the number the map spawns. button(fn)
  // makes its button (an icon).
  var objectMenus = 0;
  Viewer.prototype.objectMenu = function (button) {
    var self = this, L = this.L, panel = el('div', 'rp-objects'), rows = [];
    panel.id = 'rp-objects-' + (++objectMenus);
    panel.hidden = true;
    panel.setAttribute('role', 'group');
    panel.setAttribute('aria-label', L.objects || 'Objects');
    OBJECT_GROUPS.forEach(function (g) {
      var row = el('label'), box = el('input'), count = el('span', 'rp-objects-count');
      box.type = 'checkbox';
      box.checked = self.shows(g.key);
      box.addEventListener('change', function () {
        if (box.checked) self.hiddenObjects.delete(g.key); else self.hiddenObjects.add(g.key);
        keepObjectGroups(self.hiddenObjects);
        self.invalidate();
      });
      row.append(box, el('span', '', L['obj_' + g.key] || g.key), count);
      rows.push({key: g.key, row: row, count: count});
      panel.appendChild(row);
    });
    var open = button(function () { show(panel.hidden); });
    open.setAttribute('aria-expanded', 'false');
    open.setAttribute('aria-controls', panel.id);
    function outside(e) { if (!panel.contains(e.target) && !open.contains(e.target)) show(false); }
    function show(on) {
      if (on) {
        // counted at every opening: the live map changes maps
        rows.forEach(function (r) {
          var n = r.key === 'colliders' ? self.colliderList().length : r.key === 'teles' ? teleObjects(self.teleEditor ? self.teleEditor.set : self.teles).length
            : (self.spawns || []).filter(function (s) { return SPAWN_GROUP[s[2]] === r.key; }).length;
          r.count.textContent = String(n);
          r.row.classList.toggle('none', !n);
        });
        // over the map the menu opens above the bar, whose height follows the wrapping of its buttons
        if (self.bar && getComputedStyle(panel).position === 'absolute') panel.style.bottom = (self.bar.offsetHeight + 6) + 'px';
      }
      panel.hidden = !on;
      open.classList.toggle('on', on);
      open.setAttribute('aria-expanded', String(on));
      if (on) document.addEventListener('pointerdown', outside, true);
      else document.removeEventListener('pointerdown', outside, true);
    }
    panel.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.stopPropagation(); show(false); open.focus(); }
    });
    return {button: open, panel: panel};
  };

  // real: the view shows the kits, the bow and the guns of a recording, so their spawn points stay unmarked
  Viewer.prototype.drawSpawns = function (ctx, z, real) {
    var drawn = this.drawnFlags, viewer = this;
    if (!this.hasFlagSnapshot) for (var tr of this.tracks) {
      if (this.alive(tr,this.t) && (this.at(tr,this.t)[6]&TF_FLAG)) drawn |= 1<<(tr.meta.team===2?1:2);
    }
    (this.spawns || []).forEach(function (sp) {
      var x = sp[0], y = sp[1], k = sp[2], group = SPAWN_GROUP[k];
      if (!group || !viewer.shows(group)) return;
      if (k === 5 || k === 6 || k === 14) {
        var style=k===14 ? 3 : k-4;
        if (!(drawn & (1<<style))) viewer.drawFieldFlag(ctx,style,flagShape(x,y,style));
      } else if (k <= 4) {
        // a player spawn of no team (0) is light, a team's has the team's colour
        ctx.fillStyle = ['#d8dce6', '#e64646', '#4678e6', '#e6c83c', '#50c85a'][k];
        ctx.globalAlpha = 0.7;
        ctx.beginPath();
        ctx.arc(x, y, 4 / Math.min(z, 1), 0, Math.PI * 2);
        ctx.fill();
        ctx.globalAlpha = 1;
      } else if (!real) viewer.drawSpawnObject(ctx, SPAWN_STYLE[k], x, y, z);
    });
  };

  // the colliders of the map: of its file, or of the live map's outline of it
  Viewer.prototype.colliderList = function () {
    return (this.pms && this.pms.colliders) || this.flatColliders || [];
  };

  // The colliders (a switch of "Objects", off at first) as the map editor shows them: the circle a soldier
  // bumps into (a half of the size the file keeps), the dashed ring of the bullets (the size / 1.7) and the
  // centre; lines and marks keep their width on the screen at every zoom.
  Viewer.prototype.drawColliders = function (ctx, z) {
    if (!this.shows('colliders')) return;
    var list = this.colliderList();
    if (!list.length) return;
    var px = 1 / z, mark = 4 * px;
    ctx.save();
    list.forEach(function (c) {
      var x = c[0], y = c[1], size = Math.abs(c[2]);
      ctx.beginPath();
      ctx.arc(x, y, Math.max(2 * px, size * 0.5), 0, Math.PI * 2);
      ctx.fillStyle = 'rgba(6, 182, 212, 0.22)';
      ctx.fill();
      ctx.strokeStyle = 'rgba(34, 211, 238, 0.92)';
      ctx.lineWidth = 1.8 * px;
      ctx.stroke();
      ctx.beginPath();
      ctx.setLineDash([4 * px, 3 * px]);
      ctx.arc(x, y, Math.max(2 * px, size / 1.7), 0, Math.PI * 2);
      ctx.strokeStyle = 'rgba(251, 191, 36, 0.65)';
      ctx.lineWidth = px;
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.beginPath();
      ctx.moveTo(x - mark, y); ctx.lineTo(x + mark, y);
      ctx.moveTo(x, y - mark); ctx.lineTo(x, y + mark);
      ctx.strokeStyle = '#67e8f9';
      ctx.lineWidth = 1.2 * px;
      ctx.stroke();
    });
    ctx.restore();
  };

  // ---------------- the teleports and launch pads (lib/tele.php) ----------------

  // the point x, y turned about cx, cy by a degrees, counter-clockwise as the angle of a pad
  function teleTurn(x, y, cx, cy, a) {
    var c = Math.cos(a * Math.PI / 180), s = Math.sin(a * Math.PI / 180);
    return [cx + (x - cx) * c + (y - cy) * s, cy - (x - cx) * s + (y - cy) * c];
  }
  // the corners of a rectangle (turned about its middle by s.a, to one tenth as the game gets them) or a polygon
  function telePts(s) {
    if (s.type !== 'rect') return s.type === 'poly' ? s.pts : [];
    var p = [[s.x, s.y], [s.x + s.w, s.y], [s.x + s.w, s.y + s.h], [s.x, s.y + s.h]];
    return !s.a ? p : p.map(function (q) {
      return teleTurn(q[0], q[1], s.x + s.w / 2, s.y + s.h / 2, s.a).map(function (n) { return Math.round(n * 10) / 10; });
    });
  }
  function teleBox(s) {
    if (s.type === 'circle') return [s.x - s.r, s.y - s.r, s.x + s.r, s.y + s.r];
    var p = telePts(s), b = [Infinity, Infinity, -Infinity, -Infinity];
    p.forEach(function (q) { b[0] = Math.min(b[0], q[0]); b[1] = Math.min(b[1], q[1]); b[2] = Math.max(b[2], q[0]); b[3] = Math.max(b[3], q[1]); });
    return b;
  }
  function telePolyInside(p, x, y) {
    var inside = false;
    for (var i = 0, j = p.length - 1; i < p.length; j = i++) {
      if ((p[i][1] > y) !== (p[j][1] > y) && x < (p[j][0] - p[i][0]) * (y - p[i][1]) / (p[j][1] - p[i][1]) + p[i][0]) inside = !inside;
    }
    return inside;
  }
  function teleInside(s, x, y) {
    if (s.type === 'circle') return Math.hypot(x - s.x, y - s.y) <= s.r;
    if (s.type === 'rect' && !s.a) return x >= s.x && x <= s.x + s.w && y >= s.y && y <= s.y + s.h;
    return telePolyInside(telePts(s), x, y);
  }
  function teleSegDist(px, py, ax, ay, bx, by) {
    var dx = bx - ax, dy = by - ay, l = dx * dx + dy * dy, t = l > 0 ? Math.max(0, Math.min(1, ((px - ax) * dx + (py - ay) * dy) / l)) : 0;
    return Math.hypot(px - ax - t * dx, py - ay - t * dy);
  }
  function teleCross(a, b, c) { return (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]); }
  // two edges that cross or touch (SegsMeet of zs_tele.pas, tele_segs_meet of lib/tele.php)
  function teleSegsMeet(a, b, c, d) {
    var d1 = teleCross(c, d, a), d2 = teleCross(c, d, b), d3 = teleCross(a, b, c), d4 = teleCross(a, b, d);
    if ((d1 > 0) !== (d2 > 0) && d1 !== 0 && d2 !== 0 && (d3 > 0) !== (d4 > 0) && d3 !== 0 && d4 !== 0) return true;
    return (d1 === 0 && teleSegDist(a[0], a[1], c[0], c[1], d[0], d[1]) < 1e-6) || (d2 === 0 && teleSegDist(b[0], b[1], c[0], c[1], d[0], d[1]) < 1e-6)
      || (d3 === 0 && teleSegDist(c[0], c[1], a[0], a[1], b[0], b[1]) < 1e-6) || (d4 === 0 && teleSegDist(d[0], d[1], a[0], a[1], b[0], b[1]) < 1e-6);
  }
  function telePolyArea(p) {
    var a = 0;
    for (var i = 0, j = p.length - 1; i < p.length; j = i++) a += p[j][0] * p[i][1] - p[i][0] * p[j][1];
    return a / 2;
  }
  function telePolySimple(p) {
    var n = p.length;
    for (var i = 0; i < n; i++) {
      for (var j = i + 1; j < n; j++) {
        if (j === i + 1 || (i === 0 && j === n - 1)) continue;
        if (teleSegsMeet(p[i], p[(i + 1) % n], p[j], p[(j + 1) % n])) return false;
      }
    }
    return true;
  }
  // two shapes that overlap or touch (tele_shapes_meet of lib/tele.php)
  function teleShapesMeet(a, b) {
    var ba = teleBox(a), bb = teleBox(b);
    if (ba[2] < bb[0] || bb[2] < ba[0] || ba[3] < bb[1] || bb[3] < ba[1]) return false;
    if (a.type === 'circle' && b.type === 'circle') return Math.hypot(a.x - b.x, a.y - b.y) <= a.r + b.r;
    if (b.type === 'circle') { var t = a; a = b; b = t; }
    var pb = telePts(b), n = pb.length, i;
    if (a.type === 'circle') {
      if (telePolyInside(pb, a.x, a.y)) return true;
      for (i = 0; i < n; i++) if (teleSegDist(a.x, a.y, pb[i][0], pb[i][1], pb[(i + 1) % n][0], pb[(i + 1) % n][1]) <= a.r) return true;
      return false;
    }
    var pa = telePts(a), m = pa.length;
    for (i = 0; i < m; i++) for (var j = 0; j < n; j++) if (teleSegsMeet(pa[i], pa[(i + 1) % m], pb[j], pb[(j + 1) % n])) return true;
    return telePolyInside(pb, pa[0][0], pa[0][1]) || telePolyInside(pa, pb[0][0], pb[0][1]);
  }
  // The middle of a shape: a circle's centre, a rectangle's middle, a polygon's centroid; a concave
  // polygon whose centroid lies outside: the middle of its widest piece at that height (as zs_tele.pas)
  function teleCentre(s) {
    if (s.type === 'circle') return {x: s.x, y: s.y};
    if (s.type === 'rect') return {x: s.x + s.w / 2, y: s.y + s.h / 2};
    var p = s.pts, a = 0, cx = 0, cy = 0;
    for (var i = 0, j = p.length - 1; i < p.length; j = i++) {
      var f = p[j][0] * p[i][1] - p[i][0] * p[j][1];
      a += f; cx += (p[j][0] + p[i][0]) * f; cy += (p[j][1] + p[i][1]) * f;
    }
    if (Math.abs(a) < 1e-9) return {x: p[0][0], y: p[0][1]};
    var c = {x: cx / (3 * a), y: cy / (3 * a)};
    if (telePolyInside(p, c.x, c.y)) return c;
    var xs = [];
    for (i = 0, j = p.length - 1; i < p.length; j = i++) {
      if ((p[i][1] <= c.y && c.y < p[j][1]) || (p[j][1] <= c.y && c.y < p[i][1])) xs.push(p[i][0] + (c.y - p[i][1]) * (p[j][0] - p[i][0]) / (p[j][1] - p[i][1]));
    }
    xs.sort(function (u, v) { return u - v; });
    var best = -1;
    for (i = 0; i + 1 < xs.length; i += 2) if (xs[i + 1] - xs[i] > best) { best = xs[i + 1] - xs[i]; c.x = (xs[i] + xs[i + 1]) / 2; }
    return c;
  }
  // every shape of a set: a direction of a tunnel (A, or B1 and B2 of a two-way tunnel) or a pad
  function teleObjects(set) {
    var out = [];
    if (!set) return out;
    (set.tunnels || []).forEach(function (t, i) {
      var two = t.way === 2;
      if (t.in && t.out) out.push({kind: 't', o: t, i: i, part: 'in', name: t.id + (two ? '1' : ''), shape: t.in, out: t.out, color: t.color});
      if (two && t.in2 && t.out2) out.push({kind: 't', o: t, i: i, part: 'in2', name: t.id + '2', shape: t.in2, out: t.out2, color: t.color});
    });
    (set.pads || []).forEach(function (p, i) {
      if (p.shape) out.push({kind: 'p', o: p, i: i, part: 'shape', name: p.id, shape: p.shape, color: p.color});
    });
    return out;
  }
  // the object under a point of the map (a pad or an entry, else an exit within tol)
  function teleHit(set, x, y, tol) {
    var list = teleObjects(set);
    for (var i = list.length - 1; i >= 0; i--) if (teleInside(list[i].shape, x, y)) return list[i];
    for (i = list.length - 1; i >= 0; i--) if (list[i].out && Math.hypot(list[i].out.x - x, list[i].out.y - y) <= tol) return list[i];
    return null;
  }
  // the events of a run (tick,t|p,object,set,retries,window,confirm;...: zs_climb_runs.tele_events)
  function teleEvents(text) {
    var out = [];
    String(text || '').split(';').forEach(function (e) {
      var f = e.split(',');
      if (f.length >= 3 && /^\d+$/.test(f[0]) && (f[1] === 't' || f[1] === 'p')) out.push({t: +f[0], kind: f[1], name: f[2]});
    });
    return out;
  }
  function teleFormat(text) {
    var args = Array.prototype.slice.call(arguments, 1);
    return String(text || '').replace(/%[sd]/g, function () { return args.length ? String(args.shift()) : ''; });
  }
  function teleNum(v) {
    var s = (Math.round(v * 10) / 10).toFixed(1);
    return document.documentElement.lang === 'pl' ? s.replace('.', ',') : s;
  }
  window.ZsTele = {box: teleBox, pts: telePts, turn: teleTurn, inside: teleInside, polyInside: telePolyInside, polyArea: telePolyArea, polySimple: telePolySimple,
    shapesMeet: teleShapesMeet, centre: teleCentre, hit: teleHit, format: teleFormat, num: teleNum};

  Viewer.prototype.loadTeles = function (url) {
    var self = this;
    this.teles = null;
    this.telesUrl = url;
    this.teleTip();
    if (!url) return;
    fetch(url, {signal: this.loadSignal()}).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
      // an answer for the map before (it changed meanwhile) is not drawn on this one
      if (!j || j.v !== 2 || self.telesUrl !== url) return;
      self.teles = j;
      self.invalidate();
    }).catch(function () {});
  };

  function teleShapePath(ctx, s) {
    ctx.beginPath();
    if (s.type === 'circle') ctx.arc(s.x, s.y, s.r, 0, Math.PI * 2);
    else {
      var p = telePts(s);
      ctx.moveTo(p[0][0], p[0][1]);
      for (var i = 1; i < p.length; i++) ctx.lineTo(p[i][0], p[i][1]);
      ctx.closePath();
    }
  }
  function teleArrow(ctx, x0, y0, x1, y1, color, px, dashed) {
    var a = Math.atan2(y1 - y0, x1 - x0), head = 9 * px;
    ctx.beginPath();
    ctx.moveTo(x0, y0);
    ctx.lineTo(x1, y1);
    ctx.setLineDash(dashed ? [7 * px, 5 * px] : []);
    ctx.lineWidth = 2 * px;
    ctx.strokeStyle = color;
    ctx.stroke();
    ctx.setLineDash([]);
    ctx.beginPath();
    ctx.moveTo(x1, y1);
    ctx.lineTo(x1 - head * Math.cos(a - 0.45), y1 - head * Math.sin(a - 0.45));
    ctx.lineTo(x1 - head * Math.cos(a + 0.45), y1 - head * Math.sin(a + 0.45));
    ctx.closePath();
    ctx.fillStyle = color;
    ctx.fill();
  }
  // the words on a dark plate (as the hint has): readable on light ground and over the outlines. placed: the plates
  // drawn so far; one that would cover another moves by its height, down then up, to the nearest free place
  function teleLabel(ctx, text, x, y, px, placed) {
    ctx.font = 'bold ' + (11 * px) + 'px system-ui, sans-serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    var w = ctx.measureText(text).width + 8 * px, h = 15 * px;
    if (placed) {
      var free = function (yy) {
        return placed.every(function (r) { return x + w / 2 <= r[0] || x - w / 2 >= r[2] || yy + h / 2 <= r[1] || yy - h / 2 >= r[3]; });
      };
      for (var k = 1, y0 = y; k <= 8 && !free(y); k++) y = y0 + (k % 2 ? 1 : -1) * Math.ceil(k / 2) * (h + px);
      placed.push([x - w / 2, y - h / 2, x + w / 2, y + h / 2]);
    }
    ctx.beginPath();
    if (ctx.roundRect) ctx.roundRect(x - w / 2, y - h / 2, w, h, 3 * px); else ctx.rect(x - w / 2, y - h / 2, w, h);
    ctx.fillStyle = 'rgba(10, 14, 22, 0.72)';
    ctx.fill();
    ctx.fillStyle = '#fff';
    ctx.fillText(text, x, y);
  }

  // A set of objects (JSON v2) in the map's coordinates: each shape lightly filled in its colour (a dashed edge: the
  // key triggers it), a tunnel's dashed arrow to its exit ring with "A:IN" / "A:OUT", a pad's arrow along its angle
  // (longer with more power; a multiplying pad "×1.5") and "P1 45° 8.0". on(item): the editor's selection.
  Viewer.prototype.drawTeleSet = function (ctx, set, z, on) {
    var px = 1 / z, labels = [], placed = [];
    ctx.save();
    ctx.lineJoin = 'round';
    teleObjects(set).forEach(function (it) {
      var c = it.color || '#e4572e', hot = !!(on && on(it));
      teleShapePath(ctx, it.shape);
      ctx.globalAlpha = hot ? 0.4 : 0.24;
      ctx.fillStyle = c;
      ctx.fill();
      ctx.globalAlpha = 1;
      ctx.lineWidth = (hot ? 3 : 2) * px;
      ctx.strokeStyle = c;
      if (it.o.trigger === 'key') ctx.setLineDash([6 * px, 4 * px]);
      ctx.stroke();
      ctx.setLineDash([]);
      var m = teleCentre(it.shape);
      if (it.kind === 't') {
        teleArrow(ctx, m.x, m.y, it.out.x, it.out.y, c, px, true);
        ctx.beginPath();
        ctx.arc(it.out.x, it.out.y, 6 * px, 0, Math.PI * 2);
        ctx.fillStyle = 'rgba(0, 0, 0, 0.55)';
        ctx.fill();
        ctx.lineWidth = 2 * px;
        ctx.strokeStyle = c;
        ctx.stroke();
        labels.push([it.name + ':IN', m.x, m.y], [it.name + ':OUT', it.out.x, it.out.y - 14 * px]);
      } else if (it.o.mode === 'boost') {
        // a boost zone has no way: its name and multipliers ("P3 boost x1,5", "x1,5/x1,2" when they differ)
        var kx = +it.o.kx || 0, ky = +it.o.ky || 0;
        // a part that works one way only gets its arrow ("P3 boost x2,0/x2,5 \u2191")
        var ways = ({left: '\u2190', right: '\u2192'}[it.o.dx] || '') + ({up: '\u2191', down: '\u2193'}[it.o.dy] || '');
        labels.push([it.name + ' boost \u00d7' + teleNum(kx) + (ky !== kx ? '/\u00d7' + teleNum(ky) : '') + (ways ? ' ' + ways : ''),
          m.x, m.y + 14 * px]);
      } else {
        var a = it.o.angle * Math.PI / 180, mul = it.o.mode === 'mul';
        var len = Math.max(28 * px, mul ? 48 : 16 + (+it.o.power || 0) * 8);
        teleArrow(ctx, m.x, m.y, m.x + Math.cos(a) * len, m.y - Math.sin(a) * len, c, px, false);
        labels.push([it.name + ' ' + it.o.angle + '\u00b0 ' + (mul ? '\u00d7' + teleNum(+it.o.k || 0) : teleNum(+it.o.power || 0)), m.x, m.y + 14 * px]);
      }
    });
    // the words after every shape, over them, none covering another
    labels.forEach(function (l) { teleLabel(ctx, l[0], l[1], l[2], px, placed); });
    ctx.restore();
  };

  // the words of the hint over an object: its kind, how it fires, for whom, what it does and its protection
  Viewer.prototype.teleText = function (it) {
    var L = this.L, o = it.o, parts = [it.name + ': ' + (it.kind === 't' ? L.tele_tunnel : L.tele_pad)];
    if (it.kind === 'p' && o.mode === 'boost') parts.push(teleFormat(L.tele_boost, teleNum(+o.kx || 0), teleNum(+o.ky || 0)));
    else if (it.kind === 'p') parts.push(o.mode === 'mul' ? teleFormat(L.tele_mul, o.angle, teleNum(+o.k || 0)) : teleFormat(L.tele_set, o.angle, teleNum(+o.power || 0)));
    else parts.push(teleFormat(L.tele_k, teleNum(+o.k || 0)));
    parts.push(o.trigger === 'key' ? L.tele_key : L.tele_auto, L['tele_flag_' + (o.flag || 'any')] || '', teleFormat(L.tele_arm, teleNum(o.arm === undefined ? 1 : +o.arm)));
    return parts.filter(Boolean).join(' \u00b7 ');
  };

  // the hint follows the mouse over the objects of the published set (none in the editor, whose panel has them)
  Viewer.prototype.teleTip = function () {
    if (this.teleTipEl) return;
    var self = this, tip = el('div', 'rp-tele-tip');
    tip.hidden = true;
    tip.setAttribute('role', 'tooltip');
    this.teleTipEl = tip;
    this.box.appendChild(tip);
    this.canvas.addEventListener('pointermove', function (e) {
      var set = self.teleEditor ? null : self.teles;
      if (e.pointerType !== 'mouse' || e.buttons || !set || !self.shows('teles')) { tip.hidden = true; return; }
      var r = self.canvas.getBoundingClientRect(), mx = e.clientX - r.left, my = e.clientY - r.top;
      var it = teleHit(set, (mx - self.W / 2) / self.cam.z + self.cam.x, (my - self.H / 2) / self.cam.z + self.cam.y, 8 / self.cam.z);
      if (!it) { tip.hidden = true; return; }
      tip.textContent = self.teleText(it);
      tip.hidden = false;
      var b = self.box.getBoundingClientRect();
      tip.style.left = Math.max(4, Math.min(e.clientX - b.left + 14, b.width - tip.offsetWidth - 4)) + 'px';
      tip.style.top = Math.max(4, Math.min(e.clientY - b.top + 16, b.height - tip.offsetHeight - 4)) + 'px';
    });
    this.canvas.addEventListener('pointerleave', function () { tip.hidden = true; });
  };

  // the marks of the run's teleports and launch pads over the timeline (a click goes there)
  Viewer.prototype.teleMarks = function () {
    var self = this, L = this.L, list = [];
    if (!this.slider || !this.len) return;
    this.tracks.forEach(function (tr) { (tr.teles || []).forEach(function (e) { list.push({e: e, tr: tr}); }); });
    if (!list.length) return;
    var wrap = this.slider.parentNode;
    if (!wrap.classList.contains('rp-range')) {
      wrap = el('span', 'rp-range');
      this.slider.parentNode.insertBefore(wrap, this.slider);
      wrap.appendChild(this.slider);
    }
    var old = wrap.querySelector('.rp-tele-marks');
    if (old) old.remove();
    var marks = el('span', 'rp-tele-marks');
    list.forEach(function (item) {
      var e = item.e, mark = el('button', 'rp-tele-mark' + (e.kind === 'p' ? ' pad' : '')), text = teleFormat(L[e.kind === 'p' ? 'tele_event_p' : 'tele_event_t'] || '%s', e.name) + ' \u00b7 ' + fmt(e.t);
      mark.type = 'button';
      mark.style.left = (Math.max(0, Math.min(1, e.t / self.len)) * 100) + '%';
      if (item.tr.meta && item.tr.meta.color) mark.style.backgroundColor = item.tr.meta.color;
      mark.title = text;
      mark.setAttribute('aria-label', text);
      mark.addEventListener('click', function () { self.t = e.t; self.slider.value = e.t; self.invalidate(); });
      marks.appendChild(mark);
    });
    wrap.appendChild(marks);
  };

  // A kit, the bow or the stationary gun where the map spawns it, drawn as the game draws the object.
  // Zoomed out an object keeps about 12 pixels across, so a kit is still found on a whole map. Each grows by its
  // own width (a kit 9 units, the bow 24, the gun 27): with the kit's measure a gun grew three times past it
  // and stood larger than the buildings of a whole map
  Viewer.prototype.drawSpawnObject = function (ctx, style, x, y, z) {
    function grow(width) { return Math.max(1, 12 / (width * z)); }
    if (style === 27) {
      var gun = grow(27);
      this.drawStatGun(ctx, scaledPoints([x,y,x+13.33,y+8,x-13.33,y+8,x-10,y], x, y, gun), gun);
    } else if (style === 15) {
      this.drawBow(ctx, x, y - 3, grow(24));
    } else {
      var kit = grow(9);
      // objects/kit.po: the first particle on the spawn point, the box to its left and up (live-map.js)
      var img = KIT_PICTURE[style] && this.worldImage('objects/' + KIT_PICTURE[style]);
      if (img) texturedThing(ctx, img, scaledPoints([x,y,x-8.96,y,x-8.96,y-8.6,x,y-8.6], x-4.48, y-4.3, kit), false);
    }
  };

  // the bow lies where it spawns: its picture (weapons-gfx/bow, upright in the file) turned onto its side
  Viewer.prototype.drawBow = function (ctx, x, y, grow) {
    var img = this.worldImage('weapons-gfx/bow');
    if (!img) return;
    var len = 24 * grow, wide = len * img.width / img.height;
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(-Math.PI / 2);
    ctx.drawImage(img, -wide / 2, -len / 2, wide, len);
    ctx.restore();
  };

  // TThing.Render of the M2: the stand along particles 3-2, the barrel from particle 1 towards 4
  Viewer.prototype.drawStatGun = function (ctx, p, size) {
    var base=this.worldImage('objects/m2-stat'), barrel=this.worldImage(p[6]>=p[0]?'objects/m2-2':'objects/m2');
    size = size || 1;
    if (base) {
      ctx.save(); ctx.translate(p[4],p[5]-20*size); ctx.rotate(Math.atan2(p[3]-p[5],p[2]-p[4]));
      ctx.drawImage(base,0,0,base.width*GOSTEK_SCALE*size,base.height*GOSTEK_SCALE*size); ctx.restore();
    }
    if (barrel) {
      ctx.save(); ctx.translate(p[0],p[1]-13*size); ctx.rotate(Math.atan2(p[7]-p[1],p[6]-p[0]));
      ctx.drawImage(barrel,-5*size,-4*size,barrel.width*GOSTEK_SCALE*size,barrel.height*GOSTEK_SCALE*size); ctx.restore();
    }
  };

  // the points of an object grown about a centre (a whole map in view)
  function scaledPoints(p, cx, cy, grow) {
    return grow === 1 ? p : p.map(function (v, i) { return (i % 2 ? cy : cx) + (v - (i % 2 ? cy : cx)) * grow; });
  }

  // Use the active server's artwork, including its original color-keyed bitmaps.
  Viewer.prototype.worldImage = function (path) {
    if (!this.worldPictures) this.worldPictures = new Map();
    if (!this.worldPictures.has(path)) {
      var self = this;
      this.worldPictures.set(path, null);
      var parts = path.split('/');
      var kind = {'objects':'item', 'weapons-gfx':'weapon', 'gostek-gfx':'gostek'}[parts[0]];
      var file = parts[1] + '.png';
      // the server's artwork first; a source without it (an older server) leaves the pictures the site ships
      var shipped = function () { return loadImage(new URL('replay-sprites/' + path + '.png', entryUrl).href); };
      var picture = this.assets ? loadAsset(this.assets, kind, file, true).then(function (img) { return img || shipped(); })
        : shipped();
      picture.then(function (img) {
        if (!img) return;
        self.worldPictures.set(path, img);
        self.invalidate();
      }).catch(function () {});
    }
    return this.worldPictures.get(path);
  };

  // TThing.PolygonsRender and GfxDrawQuad share the TL–BR diagonal. The two
  // triangles can overlap on a folded flag, so the diagonal and draw order matter.
  function texturedThing(ctx, img, p, flag) {
    var x=p[2], y=p[3], lx=flag?(p[0]+x)/2:p[0], ly=flag?(p[1]+y)/2:p[1];
    function triangle(ux,uy,vx,vy,lower) {
      if (Math.abs(ux*vy-uy*vx)<0.00001) return;
      ctx.save();
      ctx.transform(ux,uy,vx,vy,x,y);
      ctx.beginPath(); ctx.moveTo(0,0);
      if (lower) { ctx.lineTo(0,1); ctx.lineTo(1,1); }
      else { ctx.lineTo(1,1); ctx.lineTo(1,0); }
      ctx.closePath(); ctx.clip(); ctx.drawImage(img,0,0,1,1); ctx.restore();
    }
    triangle(p[6]-lx,p[7]-ly,lx-x,ly-y,true);
    triangle(p[4]-x,p[5]-y,p[6]-p[4],p[7]-p[5],false);
  }

  // objects/flag.po at Soldat's scale of 4. Pos1 is the base of the pole.
  function flagShape(x,y,style) {
    var side=style===1 ? 12 : -10;
    return [x,y,x,y-24,x+side,y-24,x+side,y-12];
  }

  Viewer.prototype.drawFieldFlag = function (ctx,style,p) {
    var pole=this.worldImage('objects/flag-handle'), len=Math.hypot(p[2]-p[0],p[3]-p[1]);
    ctx.save(); ctx.translate(p[0],p[1]); ctx.rotate(Math.atan2(p[3]-p[1],p[2]-p[0]));
    if (pole) ctx.drawImage(pole,0,-1,len,pole.height*GOSTEK_SCALE);
    else { ctx.fillStyle='#bcb7a7'; ctx.fillRect(0,-0.7,len,1.4); }
    ctx.restore();
    var cloth=this.worldImage('objects/flag-'+['','alpha','bravo','neutral'][style]);
    if (!cloth) return;
    texturedThing(ctx,cloth,p,true);
  };

  // A Thing snapshot records the cloth shape; while carried, Soldat pins
  // particle 1 to the carrier's joint 8 on every tick, also between snapshots.
  Viewer.prototype.heldFlagPoints = function (object, world) {
    var p=object.points;
    if (!object.holder || !this.gostek || !this.gostek.ready) return p;
    var tr=(world.soldiers || this.tracks).find(function (t) {
      return t.world===world && (t.meta.num || world.runner)===object.holder;
    });
    if (!tr || !tr.tl || this.t>tr.len || !this.alive(tr,this.t)) return p;
    var ix=this.index(tr,this.t), joint=(i)=>this.gostek.pose(tr.frames,tr.tl,i)[8];
    if (!tr.tl[ix[0]]) return p;
    var a=joint(ix[0]), b=ix[1] && tr.tl[ix[0]+1] ? joint(ix[0]+1) : a;
    var dx=a[0]+(b[0]-a[0])*ix[1]-p[0], dy=a[1]+(b[1]-a[1])*ix[1]-p[1];
    return p.map(function (v,i) { return v+(i%2?dy:dx); });
  };

  // the physics of the map for the kits and the flags: a map file's, with its sectors
  Viewer.prototype.thingPhysics = function () {
    return this.pms && this.pms.sectors ? physicsWorld(this.pms) : null;
  };

  Viewer.prototype.drawFieldObjects = function (ctx,world) {
    var tick=this.t+world.offset, physics=this.thingPhysics();
    for (var track of world.field || []) {
      var object=window.ZsDemo.kitAt(track,tick,physics);
      if (!object) continue;
      var p=object.points;
      if (object.style<=3) {
        if (!this.shows('flags')) continue;
        this.drawnFlags |= 1<<object.style;
        this.drawFieldFlag(ctx,object.style,this.heldFlagPoints(object,world));
      } else if (object.style===23) {
        this.drawCanopy(ctx,p,'#dddccf');
      } else if (object.style===27 && this.shows('statguns')) {
        this.drawStatGun(ctx,p);
      }
    }
  };

  // the kits (medikit, grenades, flamer, predator, vest, berserker, cluster) and the bow of a recording
  Viewer.prototype.drawKits = function (ctx, world) {
    var tick = this.t + world.offset, z = this.cam.z, physics = this.thingPhysics();
    for (var i = 0; i < world.kits.length; i++) {
      var kit = window.ZsDemo.kitAt(world.kits[i], tick, physics);
      // the live map hands over all its objects here: its flags and guns are drawFieldObjects' part
      if (!kit || (kit.style!==15 && !KIT_PICTURE[kit.style]) || !this.shows(STYLE_GROUP[kit.style])) continue;
      var p = kit.points;
      if (Math.abs(p[0] - this.cam.x) > this.W / (2*z) + 40 ||
          Math.abs(p[1] - this.cam.y) > this.H / (2*z) + 40) continue;
      if (kit.style === 15) {
        // the middle of its particles: a live sample places a box, a demo the bow's own skeleton
        this.drawBow(ctx, (Math.min(p[0],p[2],p[4],p[6])+Math.max(p[0],p[2],p[4],p[6]))/2,
          (Math.min(p[1],p[3],p[5],p[7])+Math.max(p[1],p[3],p[5],p[7]))/2, 1);
        continue;
      }
      var img = this.worldImage('objects/' + KIT_PICTURE[kit.style]);
      if (!img) continue;
      texturedThing(ctx,img,p,false);
    }
  };

  // the polygon stops the 500-unit ray of a player of the team down from x, y
  function blocksChute(poly, x, y, team) {
    var t = poly.t, v = poly.v;
    if (t === 1 || t === 3 || t === 21 || t >= 23 ||
        (t >= 10 && t <= 17 && t !== 9 + team * 2)) return false;
    if (pointInPoly(x,y,v[0],v[1],v[2])) return true;
    for (var i = 0; i < 3; i++) {
      var a = v[i], b = v[(i+1)%3];
      if (x < Math.min(a.x,b.x) || x > Math.max(a.x,b.x)) continue;
      if (a.x === b.x) {
        if (Math.max(a.y,b.y) >= y && Math.min(a.y,b.y) <= y+500) return true;
      } else {
        var h = a.y + (b.y-a.y) * (x-a.x)/(b.x-a.x);
        if (h >= y && h <= y+500) return true;
      }
    }
    return false;
  }

  // the polygons of a map by columns 64 wide: each in every column its width (and a pixel more) is in, a very
  // wide one in all of them (wide); made once per map. Not the map file's sectors: some maps' sectors miss
  // polygons the ray goes through, the columns miss none.
  var COLUMN = 64, columnsOf = new WeakMap();
  function polyColumns(map) {
    var index = columnsOf.get(map);
    if (index) return index;
    index = { cols: new Map(), wide: [] };
    map.polys.forEach(function (poly, w) {
      var v = poly.v, a = Math.floor((Math.min(v[0].x, v[1].x, v[2].x) - 1) / COLUMN);
      var b = Math.floor((Math.max(v[0].x, v[1].x, v[2].x) + 1) / COLUMN);
      if (!(b - a <= 256)) { index.wide.push(w); return; }
      for (var c = a; c <= b; c++) {
        var list = index.cols.get(c);
        if (list) list.push(w); else index.cols.set(c, [w]);
      }
    });
    columnsOf.set(map, index);
    return index;
  }

  // The client creates the chute at respawn when its 500-unit player ray is clear.
  // ServerThingSnapshot explicitly omits parachutes.
  // Only the polygons of the ray's column are looked at (polyColumns).
  function openBelow(map, x, y, team) {
    var index = polyColumns(map), lists = [index.cols.get(Math.floor(x / COLUMN)) || [], index.wide];
    if (!Number.isFinite(x)) lists = [map.polys.map(function (_, w) { return w; })];
    for (var l = 0; l < lists.length; l++) {
      for (var j = 0; j < lists[l].length; j++) if (blocksChute(map.polys[lists[l][j]], x, y, team)) return false;
    }
    return true;
  }

  // Client objects/para.po, scaled by 5 as in Anims.pas. Particle 4 is the harness.
  var chuteShape = [0,-25, -25,-25, 25,-25, 0,0];
  var chuteLinks = [[2,3],[3,1],[1,0],[2,0],[2,1],[0,3]].map(function (link) {
    var a=link[0]*2, b=link[1]*2;
    return [a,b,Math.hypot(chuteShape[a]-chuteShape[b],chuteShape[a+1]-chuteShape[b+1])];
  });

  function chuteStep(p, old, force, attached, world) {
    for (var j=0; j<8; j+=2) {
      var x=p[j], y=p[j+1];
      if (world && (!attached || j===2)) {
        var w=world.solidPolyAt(x,y);
        if (w>=0 && world.polys[w].t!==1) {
          var normal=world.closestPerp(w,x,y);
          x=old[j]-normal.x*normal.d; y=old[j+1]-normal.y*normal.d;
        }
      }
      p[j]=x+(x-old[j])*0.993;
      p[j+1]=y+(y-old[j+1])*0.993+0.069+(j===0 ? force : 0);
      old[j]=x; old[j+1]=y;
    }
    for (var i=0; i<chuteLinks.length-(attached ? 0 : 1); i++) {
      var link=chuteLinks[i], a=link[0], b=link[1], dx=p[b]-p[a], dy=p[b+1]-p[a+1];
      var len=Math.hypot(dx,dy);
      if (!len) continue;
      var diff=0.5*(len-link[2])/len;
      p[a]+=dx*diff; p[a+1]+=dy*diff; p[b]-=dx*diff; p[b+1]-=dy*diff;
    }
  }

  function chuteSpans(viewer, tr, map) {
    var spans=[], frames=tr.frames, team=tr.meta.team || 0, world=map.sectors ? physicsWorld(map) : null;
    for (var i=0; i<frames.length; i++) {
      var f=frames[i];
      if (i && !(f[6]&TF_SPAWN) && f[0]-frames[i-1][0]<=3) continue;
      var spawn=map.spawns.find(function (s) {
        return s[2]>=0 && s[2]<=4 && (!team || !s[2] || s[2]===team) && Math.hypot(s[0]-f[1],s[1]-f[2])<48;
      });
      if (!spawn || !openBelow(map,f[1],f[2],team || spawn[2])) continue;
      var p=chuteShape.map(function (v,j) { return v+(j%2 ? f[2]+70 : f[1]); });
      var old=p.slice(), state=[], attached=true, force=0, lastY=f[2], end=f[0]+3600, k=i;
      for (var tick=f[0]; tick<end; tick++) {
        while (k+1<frames.length && frames[k+1][0]<=tick) k++;
        var fr=frames[k];
        if (k!==i && fr[0]===tick && ((fr[6]&TF_SPAWN) || fr[0]-frames[k-1][0]>3)) break;
        // Server recordings use the full 90-tick respawn protection before
        // ground contact or the jet key can release the parachute.
        if (attached && ((fr[6]&TF_FLAG) || tick-fr[0]>3 ||
            (tick-f[0]>=90 && ((fr[6]&TF_GROUND) || (fr[3]&K_JET))))) {
          attached=false; end=Math.min(end,tick+180);
        }
        chuteStep(p,old,force,attached,world);
        force=0;
        if (attached) {
          var pos=viewer.at(tr,tick), anchor=tr.tl && tr.tl[k] && viewer.gostek.ready
            ? viewer.gostek.pose(frames,tr.tl,k)[12] : [fr[1],fr[2]-13];
          p[6]=anchor[0]+pos[1]-fr[1]; p[7]=anchor[1]+pos[2]-fr[2];
          force=lastY-pos[2]; lastY=pos[2];
          if (p[4]<p[6]) {
            for (var axis=0;axis<2;axis++) {
              var tmp=p[6+axis];
              old[6+axis]=p[6+axis]=p[4+axis]; old[4+axis]=p[4+axis]=tmp;
            }
          }
        }
        for (var j=0;j<8;j++) state.push(p[j]);
      }
      spans.push({start:f[0],end:f[0]+state.length/8,points:new Float32Array(state)});
    }
    return spans;
  }

  Viewer.prototype.drawChute = function (ctx, tr) {
    var map=this.pms || this.chuteMap;
    if (!map) return;
    if (!tr.chute || tr.chute.geometry!==map || tr.chute.timeline!==tr.tl) {
      tr.chute={geometry:map,timeline:tr.tl,spans:chuteSpans(this,tr,map)};
    }
    var spans=tr.chute.spans, lo=0, hi=spans.length;
    while (lo<hi) {
      var mid=(lo+hi)>>1;
      if (spans[mid].start<=this.t) lo=mid+1; else hi=mid;
    }
    var s=spans[lo-1];
    if (!s || this.t>=s.end) return;
    var tick=Math.floor(this.t), a=(tick-s.start)*8, b=Math.min(a+8,s.points.length-8), p=[];
    for (var j=0; j<8; j++) p[j]=s.points[a+j]+(this.t-tick)*(s.points[b+j]-s.points[a+j]);
    this.drawCanopy(ctx,p,this.colors(tr).main);
  };

  Viewer.prototype.drawCanopy = function(ctx,p,color) {
    var scale=Math.hypot(p[2]-p[4],p[3]-p[5])/45.83;
    var rope=this.worldImage('gostek-gfx/para-rope'), self=this;
    function imageAlong(img, from, to, size, offset, angle) {
      if (!img) return;
      ctx.save(); ctx.translate(p[from],p[from+1]);
      ctx.rotate(Math.atan2(p[to+1]-p[from+1],p[to]-p[from])+angle);
      ctx.drawImage(img,0,offset,img.width*size,img.height*size); ctx.restore();
    }
    [2,4,0].forEach(function (to) { imageAlong(rope,6,to,GOSTEK_SCALE,-0.55,to===4 ? -Math.PI/36 : 0); });
    if (scale>2) return;
    function canopy(key, from, to) {
      var img=self.worldImage('gostek-gfx/'+key);
      if (img && self.gostek) {
        self.gostek.imgs[key]=img;
        img=self.gostek.tint(key,color);
      }
      imageAlong(img,from,to,GOSTEK_SCALE*scale,0,0);
    }
    canopy('para2',4,0); canopy('para',0,2);
  };

  // a viewer stopped while it loaded (the page left, kept by the browser and shown again): a new one on the
  // same box, with fresh canvases, and the demo file it was given read again
  function restartViewer(box, old) {
    box.querySelectorAll('canvas.rp-gl, canvas.rp-ov').forEach(function (c) { c.replaceWith(c.cloneNode(false)); });
    box.zsViewer = new Viewer(box);
    if (old.picked) box.dispatchEvent(new CustomEvent('zs-demo', { detail: old.picked }));
  }

  function start() {
    document.querySelectorAll('.replay').forEach(function (b) {
      if (!b.hidden && !b.zsViewer) b.zsViewer = new Viewer(b);
    });
    // leaving the page stops the downloads of its demos (an aborted download shows no error)
    window.addEventListener('pagehide', function () {
      document.querySelectorAll('.replay').forEach(function (b) { if (b.zsViewer) b.zsViewer.stopLoads(); });
    });
    window.addEventListener('pageshow', function (e) {
      if (!e.persisted) return;
      document.querySelectorAll('.replay').forEach(function (b) {
        var v = b.zsViewer;
        if (!v) return;
        if (v.interrupted) restartViewer(b, v);
        else v.tracks.forEach(function (tr) { v.joinWorld(tr); });
      });
    });
    // a demo file of the visitor into its viewer (read in the browser, sent nowhere); another file, a new viewer
    document.querySelectorAll('input[data-demo-file]').forEach(function (inp) {
      var zone=inp.closest('[data-demo-drop]'), status=document.getElementById('demo-file-status'), serial=0;
      async function openFile(f) {
        if (!f) return;
        var id=++serial, box=document.querySelector(inp.dataset.demoFile);
        var labels=JSON.parse(box.dataset.labels);
        try {
          if (!/\.sdm$/i.test(f.name) || f.size<3) throw new Error();
          await loadScript(box.dataset.sdmJs);
          if (id!==serial) return;
          if (f.size>window.ZsDemo.maxPlaybackBytes) {
            if (status) status.textContent=inp.dataset.tooLarge || labels.failed;
            return;
          }
          var bytes=await f.arrayBuffer();
          if (id!==serial) return;
          if (box.zsViewer && box.zsViewer.unbind) box.zsViewer.unbind();
          // the viewer it replaces stops its downloads (a server demo still coming, the map file)
          if (box.zsViewer) box.zsViewer.stopLoads();
          var next=box.cloneNode(false);
          next.hidden=false;
          next.removeAttribute('data-demo');
          next.removeAttribute('data-teles');
          next.setAttribute('data-pms','');
          next.setAttribute('data-geo','');
          next.setAttribute('data-player','0');
          next.setAttribute('data-demo-pick','');
          next.innerHTML='<canvas class="rp-gl"></canvas><canvas class="rp-ov"></canvas><div class="rp-msg"></div>';
          box.replaceWith(next);
          next.zsViewer=new Viewer(next);
          next.dispatchEvent(new CustomEvent('zs-demo',{detail:bytes}));
          if (status) status.textContent=f.name;
        } catch {
          if (id===serial && status) status.textContent=labels.failed;
        }
      }
      inp.addEventListener('change',function () { openFile(inp.files[0]); inp.value=''; });
      if (inp.files.length) { openFile(inp.files[0]); inp.value=''; }
      if (zone) {
        zone.addEventListener('dragover',function (e) { e.preventDefault(); zone.classList.add('over'); });
        zone.addEventListener('dragleave',function (e) { if (!zone.contains(e.relatedTarget)) zone.classList.remove('over'); });
        zone.addEventListener('drop',function (e) {
          e.preventDefault(); zone.classList.remove('over'); openFile(e.dataTransfer.files[0]);
        });
      }
    });
  }
  // Keep the classic replay.js entry usable by older page templates.
  var entryUrl = document.currentScript.src;
  function loadControls() {
    var box = document.querySelector('.replay');
    if (!box) return;
    var url = box.dataset.controlsJs || new URL('replay-controls.js', entryUrl).href;
    import(new URL(url, document.baseURI).href).then(function (controls) {
      Viewer.prototype.bind = controls.bindReplayControls;
      start();
    }).catch(function () { document.dispatchEvent(new CustomEvent('zs-replay-failed')); });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', loadControls); else loadControls();
})();
