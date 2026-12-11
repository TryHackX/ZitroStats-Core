// ZitroStats website: the soldier's physics of Soldat, to play a demo as the game plays it.
//
// A port of the game's own code (github.com/Soldat/soldat, the 1.7 code it was opened from):
// Parts.pas (the Euler step: gravity 0.06, damping 0.99), Control.pas ControlSprite (the moves and their
// forces, the jets and the back flip, rolls, lying down and getting up, the body), Sprites.pas TSprite.Update
// (the side, the animations, the collisions of the head, the legs, the radius and the vertices with the
// polygons, the background polygons, the fuel of the jets), PolyMap.pas (the sectors, point in polygon,
// the closest side) and NetworkClientSprite.pas (a snapshot or a move from the server sets where the
// soldier is, how fast, its keys; between them the game moves it itself, as here).
//
// simulate(map, anims, feed, ticks) -> the soldier at every tick: where, its animations, its side, its
// stance, the jets. feed: the player's messages by tick ({tick, kind, x, y, vx, vy, keys, stance, aim}).
(function (root) {
  'use strict';

  var GRAV = 0.06, EDAMP = 0.99;
  var RUNSPEED = 0.118, RUNSPEEDUP = RUNSPEED / 6, FLYSPEED = 0.03, JUMPSPEED = 0.66, CROUCHRUNSPEED = RUNSPEED / 0.6,
    PRONESPEED = RUNSPEED * 4.0, ROLLSPEED = RUNSPEED / 1.2, JUMPDIRSPEED = 0.30, JETSPEED = 0.10;
  var SURFACECOEFX = 0.970, SURFACECOEFY = 0.970, CROUCHMOVESURFACECOEFX = 0.850, CROUCHMOVESURFACECOEFY = 0.970,
    STANDSURFACECOEFX = 0, STANDSURFACECOEFY = 0, SPRITE_COL_RADIUS = 3, SLIDELIMIT = 0.2, MAX_RADIUS_STEPS = 64;
  var POS_STAND = 1, POS_CROUCH = 2, POS_PRONE = 4;
  var K_LEFT = 1, K_RIGHT = 2, K_UP = 4, K_DOWN = 8, K_JET = 32;
  var T_ONLY_BULLETS = 1, T_ONLY_PLAYER = 2, T_DOESNT = 3, T_ICE = 4, T_RED_BULLETS = 10, T_RED_PLAYER = 11,
    T_BLUE_BULLETS = 12, T_BLUE_PLAYER = 13, T_YELLOW_BULLETS = 14, T_YELLOW_PLAYER = 15, T_GREEN_BULLETS = 16,
    T_GREEN_PLAYER = 17, T_BOUNCY = 18, T_ONLY_FLAGGERS = 21, T_NOT_FLAGGERS = 22, T_NON_FLAGGER_COLLIDES = 23,
    T_BACKGROUND = 24, T_BACKGROUND_TRANSITION = 25;
  var BG_NORMAL = 0, BG_TRANSITION = 1, BG_POLY_UNKNOWN = -2, BG_POLY_NONE = -1;

  // Pascal's Round: halves to the even number
  function pround(v) {
    var f = Math.floor(v), d = v - f;
    if (d > 0.5) return f + 1;
    if (d < 0.5) return f;
    return f % 2 === 0 ? f : f + 1;
  }

  // ---------------- the map (PolyMap.pas) ----------------

  function World(m) {
    var self = this;
    this.div = m.secDiv;
    this.num = m.secNum;
    this.side = 2 * m.secNum + 1;
    this.sectors = m.sectors;
    this.startJet = m.startJet || 0;
    this.polys = m.polys.map(function (p) {
      var perp = [], bounce = 0;
      for (var k = 0; k < 3; k++) {
        var n = p.n ? p.n[k] : [0, 0], l = Math.fround(Math.hypot(n[0], n[1]));
        if (k === 2) bounce = l;
        perp.push(l < 0.001 ? [0, 0] : [Math.fround(n[0] / l), Math.fround(n[1] / l)]);
      }
      return { v: p.v, t: p.t, perp: perp, bounce: bounce };
    });
    this.backPolys = [];
    this.polys.forEach(function (p, i) { if (p.t === T_BACKGROUND || p.t === T_BACKGROUND_TRANSITION) self.backPolys.push(i); });
  }

  // the polygons of the sector of a point (0-based numbers), or null outside the sectors
  World.prototype.sector = function (x, y) {
    if (!this.div) return null;
    var kx = pround(x / this.div), ky = pround(y / this.div), n = this.num;
    if (!(kx > -n && kx < n && ky > -n && ky < n)) return null;
    return this.sectors[(kx + n) * this.side + (ky + n)] || null;
  };

  World.prototype.pointInPoly = function (px, py, w) {
    var v = this.polys[w].v, a = v[0], b = v[1], c = v[2];
    var apX = px - a.x, apY = py - a.y;
    var pAb = (b.x - a.x) * apY - (b.y - a.y) * apX > 0;
    var pAc = (c.x - a.x) * apY - (c.y - a.y) * apX > 0;
    if (pAc === pAb) return false;
    if (((c.x - b.x) * (py - b.y) - (c.y - b.y) * (px - b.x) > 0) !== pAb) return false;
    return true;
  };

  World.prototype.pointInPolyEdges = function (x, y, w) {
    var p = this.polys[w];
    for (var k = 0; k < 3; k++) {
      if (p.perp[k][0] * (x - p.v[k].x) + p.perp[k][1] * (y - p.v[k].y) < 0) return false;
    }
    return true;
  };

  function pointLineDistance(p1x, p1y, p2x, p2y, p3x, p3y) {
    var dx = p2x - p1x, dy = p2y - p1y, den = dx * dx + dy * dy;
    // U, X, Y and the return value are Single in Calc.PointLineDistance.
    var u = den ? Math.fround(((p3x - p1x) * dx + (p3y - p1y) * dy) / den) : 0;
    var x = Math.fround(p1x + u * dx), y = Math.fround(p1y + u * dy);
    return Math.fround(Math.hypot(x - p3x, y - p3y));
  }

  // the side of polygon w closest to a point: its normal, the distance, its number (1..3)
  World.prototype.closestPerp = function (w, x, y) {
    var p = this.polys[w], v = p.v;
    var d1 = pointLineDistance(v[0].x, v[0].y, v[1].x, v[1].y, x, y), d = d1, e = 1;
    var d2 = pointLineDistance(v[1].x, v[1].y, v[2].x, v[2].y, x, y);
    if (d2 < d1) { e = 2; d = d2; }
    var d3 = pointLineDistance(v[2].x, v[2].y, v[0].x, v[0].y, x, y);
    if (d3 < d2 && d3 < d1) { e = 3; d = d3; }
    return { x: p.perp[e - 1][0], y: p.perp[e - 1][1], d: d, n: e };
  };

  // RayCast(a, a, ...) of the legs: is the point in a polygon a bullet would hit (no team)
  World.prototype.solidAt = function (x, y) {
    return this.solidPolyAt(x, y) >= 0;
  };

  // the polygon (0-based) a bullet at the point is in, -1 for none
  World.prototype.solidPolyAt = function (x, y, bulletTeam) {
    var list = this.sector(x, y);
    if (!list) return -1;
    for (var j = 0; j < list.length; j++) {
      var w = list[j] - 1, t = this.polys[w] && this.polys[w].t;
      if (t === undefined) continue;
      if (t >= T_RED_BULLETS && t <= T_GREEN_PLAYER && t !== T_RED_BULLETS + 2 * ((bulletTeam || 0) - 1)) continue;
      if (t === T_ONLY_FLAGGERS || t === T_NOT_FLAGGERS ||
        t === T_NON_FLAGGER_COLLIDES || t === T_ONLY_PLAYER || t === T_DOESNT || t === T_BACKGROUND ||
        t === T_BACKGROUND_TRANSITION) continue;
      if (bulletTeam === undefined ? this.pointInPoly(x, y, w) : this.pointInPolyEdges(x, y, w)) return w;
    }
    return -1;
  };

  // the polygons a kit or a flag falls through (TeamCollides for a thing), by type
  var THING_PASSES = { 1: true, 2: true, 3: true, 21: true, 22: true, 24: true, 25: true };

  // TeamCollides for a player: the polygon (0-based) a kit or a flag (flag) at the point is in, -1 for none;
  // only the polygons of the point's sector are looked at
  World.prototype.kitPolyAt = function (x,y,flag) {
    var list=this.sector(x,y);
    if (!list) return -1;
    for (var j=0;j<list.length;j++) {
      var w=list[j]-1, poly=this.polys[w];
      if (!poly || THING_PASSES[poly.t]) continue;
      if (flag && poly.t>=10 && poly.t<=17) continue;
      if (this.pointInPolyEdges(x,y,w)) return w;
    }
    return -1;
  };

  function teamCollides(t, team) {
    if ((t === T_RED_BULLETS && team === 1) || ((t === T_RED_BULLETS || t === T_RED_PLAYER) && team !== 1)) return false;
    if ((t === T_BLUE_BULLETS && team === 2) || ((t === T_BLUE_BULLETS || t === T_BLUE_PLAYER) && team !== 2)) return false;
    if ((t === T_YELLOW_BULLETS && team === 3) || ((t === T_YELLOW_BULLETS || t === T_YELLOW_PLAYER) && team !== 3)) return false;
    if ((t === T_GREEN_BULLETS && team === 4) || ((t === T_GREEN_BULLETS || t === T_GREEN_PLAYER) && team !== 4)) return false;
    if (t === T_NON_FLAGGER_COLLIDES) return false;
    return true;
  }

  // ---------------- the soldier ----------------

  function anim(id, f) { return { id: id, f: f || 1, c: 0 }; }

  function Soldier(world, anims, team) {
    this.w = world;
    this.A = anims;
    this.team = team || 0;
    this.x = 0; this.y = 0; this.ox = 0; this.oy = 0; this.vx = 0; this.vy = 0; this.fx = 0; this.fy = 0;
    this.legs = anim('stand');
    this.body = anim('stand');
    this.position = POS_STAND;
    this.dir = 1;
    this.oldDir = 1;
    this.onGround = false;
    this.onGroundLast = false;
    this.onGroundPermanent = false;
    this.jets = world.startJet;
    this.keys = 0;
    this.prone = false;
    this.aimX = 0; this.aimY = 0;
    this.holding = false;
    this.dead = true;
    this.wasLeft = false;
    this.wasUp = false;
    this.jet = false;
    this.bg = { status: BG_NORMAL, poly: BG_POLY_NONE, result: false };
  }

  Soldier.prototype.nf = function (id) { return this.A[id] ? this.A[id].frames.length : 1; };
  Soldier.prototype.is = function (a, ids) { return ids.indexOf(a.id) >= 0; };
  Soldier.prototype.legsApply = function (id, f) {
    if (!this.A[id] || this.legs.id === 'prone' || this.legs.id === 'pronemove') return;
    if (this.legs.id !== id) this.legs = anim(id, f);
  };
  Soldier.prototype.legsSet = function (id, f) { if (this.A[id]) this.legs = anim(id, f); };
  Soldier.prototype.bodyApply = function (id, f) { if (this.A[id] && this.body.id !== id) this.body = anim(id, f); };
  function step(A, a) {
    var an = A[a.id];
    if (!an) return;
    if (++a.c >= an.speed) {
      a.c = 0;
      if (++a.f > an.frames.length) a.f = an.loop ? 1 : an.frames.length;
    }
  }

  // Parts.pas Euler: the forces of the last tick and gravity into the speed, the speed into the place
  Soldier.prototype.euler = function () {
    this.fy += GRAV;
    var tx = this.x, ty = this.y;
    this.vx += this.fx;
    this.vy += this.fy;
    this.x += this.vx;
    this.y += this.vy;
    this.vx *= EDAMP;
    this.vy *= EDAMP;
    this.ox = tx;
    this.oy = ty;
    this.fx = 0;
    this.fy = 0;
  };

  // a snapshot or a move of the server (NetworkClientSprite.pas)
  Soldier.prototype.apply = function (m) {
    // a move does not bring a dead soldier back; a snapshot does (the client's respawn)
    if (this.dead && m.kind === 'delta') return;
    if (this.dead) {
      // the client's respawn: a fresh soldier where the server says
      this.legs = anim('stand');
      this.body = anim('stand');
      this.position = POS_STAND;
      this.jets = this.w.startJet;
      this.dead = false;
      // as TSprite.Respawn: the background is looked up again, so a spawn inside a background
      // polygon can walk out of it
      this.bg = { status: BG_TRANSITION, poly: BG_POLY_UNKNOWN, result: false };
      this.ox = m.x; this.oy = m.y;
    } else if (m.kind !== 'delta') {
      this.ox = this.x; this.oy = this.y;
    }
    this.x = m.x; this.y = m.y; this.vx = m.vx; this.vy = m.vy;
    this.keys = m.keys;
    if (m.aim) { this.aimX = m.aim[0]; this.aimY = m.aim[1]; }
    // the stance of a snapshot: lie down or get up when it differs
    if (m.kind !== 'delta' && m.stance) this.prone = (m.stance === POS_PRONE) !== (this.position === POS_PRONE);
  };

  // Control.pas ControlSprite: the moves of the keys, their forces, the animations
  Soldier.prototype.control = function () {
    var k = this.keys, L = !!(k & K_LEFT), R = !!(k & K_RIGHT), U = !!(k & K_UP), D = !!(k & K_DOWN), J = !!(k & K_JET);
    var G = this.onGround, dir = this.dir, legs, body;
    var both = L && R;
    if (both) {
      if (this.wasUp) { if (this.wasLeft) R = false; else L = false; } else { if (this.wasLeft) L = false; else R = false; }
    } else {
      // remembered only while not both sides are held, so with both the side chosen stays (Control.pas)
      this.wasLeft = L;
      this.wasUp = U;
    }
    // the aim goes with the soldier
    this.aimX = Math.round(this.aimX + this.vx);
    this.aimY = Math.round(this.aimY + this.vy);
    // the jets: the back flip after a jump to the side against the look, else the flight while there is fuel
    this.jet = false;
    if (J && ((this.legs.id === 'jumpside' && ((dir === -1 && R) || (dir === 1 && L) || both)) || (this.legs.id === 'rollback' && U))) {
      this.bodyApply('rollback', 1);
      this.legsApply('rollback', 1);
    } else if (J && this.jets > 0) {
      if (G) this.fy = -2.5 * JETSPEED;
      if (!G) {
        if (this.position !== POS_PRONE) this.fy = this.fy - JETSPEED;
        else this.fx = this.fx + dir * JETSPEED / 2;
      }
      if (this.legs.id !== 'getup' && this.body.id !== 'roll' && this.body.id !== 'rollback') this.legsApply('fall', 1);
      this.jet = true;
      this.jets--;
      if (this.jets === 1) this.jets = 0;
    }
    // lying down, getting up
    var P = this.prone;
    if (P && !this.is(this.legs, ['getup', 'prone', 'pronemove'])) {
      this.legsApply('prone', 1);
      this.bodyApply('prone', 1);
      this.oldDir = dir;
      P = this.prone = false;
    }
    if (this.position === POS_PRONE && (P || dir !== this.oldDir) &&
      ((this.legs.id === 'prone' && this.legs.f > 23) || this.legs.id === 'pronemove')) {
      if (this.legs.id !== 'getup') { this.legsSet('getup', 9); this.prone = false; }
      this.bodyApply('getup', 9);
    }
    var unprone = false;
    legs = this.legs;
    if (legs.id === 'getup' && legs.f > 20 && G && U && (L || R)) {
      this.legsApply('jumpside', legs.f - 20);
      unprone = true;
    } else if (legs.id === 'getup' && legs.f > 20 && G && U) {
      this.legsApply('jump', legs.f - 15);
      unprone = true;
    } else if (legs.id === 'getup' && legs.f > 23) {
      if (L || R) this.legsApply((dir === 1) !== L ? 'run' : 'runback', 1);
      else if (!G && U) this.legsApply('run', 1);
      else this.legsApply('stand', 1);
      unprone = true;
    }
    if (unprone) {
      this.position = POS_STAND;
      this.bodyApply('stand', 1);
    }
    // the moves
    body = this.body;
    legs = this.legs;
    if (body.id === 'roll' || body.id === 'rollback') {
      var sp = G ? ROLLSPEED : 2 * FLYSPEED;
      if (legs.id === 'roll') this.fx = dir * sp;
      else if (legs.id === 'rollback') {
        this.fx = -dir * sp;
        if (legs.f > 1 && legs.f < 8 && U) {
          this.fy = this.fy - JUMPDIRSPEED * 1.5;
          this.fx = this.fx * 0.5;
          this.vx = this.vx * 0.8;
        }
      }
    } else if (R && D) {
      if (G) {
        if (this.is(legs, ['run', 'runback', 'fall', 'pronemove']) || (legs.id === 'prone' && legs.f >= 24)) {
          if (legs.id === 'pronemove' || (legs.id === 'prone' && legs.f === this.nf('prone'))) { this.prone = false; this.position = POS_STAND; }
          this.bodyApply(dir === 1 ? 'roll' : 'rollback', 1);
          this.legsSet(dir === 1 ? 'roll' : 'rollback', 1);
        } else this.legsApply(dir === 1 ? 'crouchrun' : 'crouchrunback', 1);
        if (this.legs.id === 'crouchrun' || this.legs.id === 'crouchrunback') this.fx = CROUCHRUNSPEED;
        else if (this.legs.id === 'roll' || this.legs.id === 'rollback') this.fx = 2 * CROUCHRUNSPEED;
      }
    } else if (L && D) {
      if (G) {
        if (this.is(legs, ['run', 'runback', 'fall', 'pronemove']) || (legs.id === 'prone' && legs.f >= 24)) {
          if (legs.id === 'pronemove' || (legs.id === 'prone' && legs.f === this.nf('prone'))) { this.prone = false; this.position = POS_STAND; }
          this.bodyApply(dir === 1 ? 'rollback' : 'roll', 1);
          this.legsSet(dir === 1 ? 'rollback' : 'roll', 1);
        } else this.legsApply(dir === 1 ? 'crouchrunback' : 'crouchrun', 1);
        if (this.legs.id === 'crouchrun' || this.legs.id === 'crouchrunback') this.fx = -CROUCHRUNSPEED;
      }
    } else if (this.is(legs, ['prone', 'pronemove', 'getup'])) {
      if (G && ((legs.id === 'prone' && legs.f > 25) || legs.id === 'pronemove')) {
        if (L || R) {
          if (legs.f < 4 || legs.f > 14) this.fx = L ? -PRONESPEED : PRONESPEED;
          this.bodyApply('pronemove', 1);
          if (this.legs.id !== 'pronemove') this.legsSet('pronemove', 1);
        } else {
          if (this.legs.id !== 'prone') this.legsSet('prone', 1);
          this.legs.f = 26;
        }
      }
    } else if ((R || L) && U) {
      if (G) {
        if (this.is(legs, ['run', 'runback', 'stand', 'crouch', 'crouchrun', 'crouchrunback'])) this.legsApply('jumpside', 1);
        if (this.legs.f === this.nf(this.legs.id)) this.legsApply('run', 1);
      } else if (legs.id === 'roll' || legs.id === 'rollback') {
        this.legsApply((dir === 1) === R ? 'run' : 'runback', 1);
      }
      if (this.legs.id === 'jump' && this.legs.f < 10) this.legsApply('jumpside', 1);
      if (this.legs.id === 'jumpside' && this.legs.f > 3 && this.legs.f < 11) {
        this.fx = R ? JUMPDIRSPEED : -JUMPDIRSPEED;
        this.fy = -JUMPDIRSPEED / 1.2;
      }
    } else if (U) {
      if (G) {
        if (legs.id !== 'jump') this.legsApply('jump', 1);
        if (this.legs.f === this.nf(this.legs.id)) this.legsApply('stand', 1);
      }
      if (this.legs.id === 'jump') {
        if (this.legs.f > 8 && this.legs.f < 15) this.fy = -JUMPSPEED;
        if (this.legs.f === this.nf('jump')) this.legsApply('fall', 1);
      }
    } else if (D) {
      if (G && !this.is(legs, ['crouchrun', 'crouchrunback', 'crouch'])) this.legsApply('crouch', 1);
    } else if (R || L) {
      this.legsApply((dir === 1) === R ? 'run' : 'runback', 1);
      if (G) {
        this.fx = R ? RUNSPEED : -RUNSPEED;
        this.fy = -RUNSPEEDUP;
      } else this.fx = R ? FLYSPEED : -FLYSPEED;
    } else if (G) {
      this.legsApply('stand', 1);
    } else {
      this.legsApply('fall', 1);
    }
    // the legs and the body roll together, on the same frame
    if (this.legs.id === 'roll' && this.body.id !== 'roll') this.bodyApply('roll', 1);
    if (this.body.id === 'roll' && this.legs.id !== 'roll') this.legsApply('roll', 1);
    if (this.legs.id === 'rollback' && this.body.id !== 'rollback') this.bodyApply('rollback', 1);
    if (this.body.id === 'rollback' && this.legs.id !== 'rollback') this.legsApply('rollback', 1);
    if ((this.body.id === 'roll' || this.body.id === 'rollback') && this.legs.f !== this.body.f) {
      if (this.legs.f > this.body.f) this.body.f = this.legs.f; else this.legs.f = this.body.f;
    }
    // the end of a roll (on the ground), of a back flip (in the air), of a roll that ended in the air
    if ((this.body.id === 'roll' || this.body.id === 'rollback') && this.body.f === this.nf(this.body.id)) {
      var crouchAfter = function (s) {
        if (L || R) s.legsApply(s.body.id === 'roll' ? 'crouchrun' : 'crouchrunback', 1); else s.legsApply('crouch', 15);
      };
      if (G) {
        if (D) crouchAfter(this);
      } else if (this.body.id === 'rollback' && U) {
        if (L || R) this.legsApply((dir === 1) !== L ? 'run' : 'runback', 1); else this.legsApply('fall', 1);
      } else if (D) {
        crouchAfter(this);
      }
      this.bodyApply('stand', 1);
    }
    // the body: standing, aiming when crouched, lying
    body = this.body;
    if (!this.is(body, ['roll', 'rollback', 'prone', 'getup', 'pronemove']) || (body.f === this.nf(body.id) && body.id !== 'prone')) {
      if (this.position !== POS_PRONE) {
        if (this.position === POS_STAND) this.bodyApply('stand', 1);
        if (this.position === POS_CROUCH) this.bodyApply(this.A.aim ? 'aim' : 'stand', 1);
      } else this.bodyApply('prone', 26);
    }
    // the stance from the legs
    this.position = this.is(this.legs, ['crouch', 'crouchrun', 'crouchrunback']) ? POS_CROUCH : POS_STAND;
    if (this.legs.id === 'prone' || this.legs.id === 'pronemove') this.position = POS_PRONE;
  };

  // ---------------- the collisions (Sprites.pas) ----------------

  Soldier.prototype.bgTest = function (w) {
    var t = this.w.polys[w].t, bg = this.bg;
    if (t === T_BACKGROUND && bg.status === BG_TRANSITION) {
      bg.result = true;
      bg.poly = w;
      return true;
    }
    if (t === T_BACKGROUND_TRANSITION) {
      bg.result = true;
      if (bg.status === BG_NORMAL) bg.status = BG_TRANSITION;
      return true;
    }
    return false;
  };

  Soldier.prototype.bgBigPolyCenter = function (x, y) {
    var bg = this.bg, w = this.w;
    if (bg.status !== BG_TRANSITION) return;
    if (bg.poly === BG_POLY_UNKNOWN) {
      bg.poly = BG_POLY_NONE;
      for (var i = 0; i < w.backPolys.length; i++) {
        if (w.pointInPoly(x, y, w.backPolys[i])) { bg.poly = w.backPolys[i]; break; }
      }
      if (bg.poly !== BG_POLY_NONE) bg.result = true;
    } else if (bg.poly !== BG_POLY_NONE && w.pointInPoly(x, y, bg.poly)) {
      bg.result = true;
    }
  };

  // the polygons a player walks on (and the flaggers' ones by the flag)
  Soldier.prototype.solidFor = function (t) {
    return (t !== T_DOESNT && t !== T_ONLY_BULLETS && teamCollides(t, this.team) && t !== T_ONLY_FLAGGERS && t !== T_NOT_FLAGGERS) ||
      (this.holding && t === T_ONLY_FLAGGERS) || (!this.holding && t === T_NOT_FLAGGERS);
  };

  // CheckMapCollision: a point of the legs (area 0) or of the head (area 1)
  Soldier.prototype.mapCollision = function (X, Y, area) {
    var w = this.w, px = X + this.vx, py = Y + this.vy, list = w.sector(px, py);
    if (!list) return false;
    this.bgBigPolyCenter(px, py);
    for (var j = 0; j < list.length; j++) {
      var p = list[j] - 1, poly = w.polys[p];
      if (!poly || !this.solidFor(poly.t)) continue;
      if (!w.pointInPoly(px, py, p)) continue;
      if (this.bgTest(p)) continue;
      var cp = w.closestPerp(p, px, py), stepY = cp.y;
      var prx = cp.x, pry = cp.y, l = Math.hypot(prx, pry);
      if (l < 0.001) { prx = 0; pry = 0; } else { prx = prx / l * cp.d; pry = pry / l * cp.d; }
      var D = Math.hypot(this.vx, this.vy), pl = Math.hypot(prx, pry);
      if (pl > D) {
        if (pl < 0.001) { prx = 0; pry = 0; } else { prx = prx / pl * D; pry = pry / pl * D; }
      }
      if (area === 0 || (area === 1 && (this.vy < 0 || this.vx > SLIDELIMIT || this.vx < -SLIDELIMIT))) {
        this.ox = this.x; this.oy = this.y;
        this.x -= prx; this.y -= pry;
        if (poly.t === T_BOUNCY) {
          var bl = Math.hypot(prx, pry);
          if (bl < 0.001) { prx = 0; pry = 0; } else { prx = prx / bl * poly.bounce * D; pry = pry / bl * poly.bounce * D; }
        }
        this.vx -= prx; this.vy -= pry;
      }
      if (area === 0) {
        var lid = this.legs.id;
        if (['stand', 'crouch', 'prone', 'pronemove', 'getup', 'fall'].indexOf(lid) >= 0) {
          if (this.vx < SLIDELIMIT && this.vx > -SLIDELIMIT && stepY > SLIDELIMIT) {
            this.x = this.ox; this.y = this.oy;
            this.fy -= GRAV;
          }
          if (stepY > SLIDELIMIT && poly.t !== T_ICE && poly.t !== T_BOUNCY) {
            if (lid === 'stand' || lid === 'fall' || lid === 'crouch') {
              this.vx *= STANDSURFACECOEFX;
              this.vy *= STANDSURFACECOEFY;
              this.fx -= this.vx;
            } else if (lid === 'prone') {
              var Kk = this.keys;
              if (this.legs.f > 24) {
                if (!((Kk & K_DOWN) && (Kk & (K_LEFT | K_RIGHT)))) {
                  this.vx *= STANDSURFACECOEFX;
                  this.vy *= STANDSURFACECOEFY;
                  this.fx -= this.vx;
                }
              } else {
                this.vx *= SURFACECOEFX;
                this.vy *= SURFACECOEFY;
              }
            } else if (lid === 'getup') {
              this.vx *= SURFACECOEFX;
              this.vy *= SURFACECOEFY;
            } else if (lid === 'pronemove') {
              this.vx *= STANDSURFACECOEFX;
              this.vy *= STANDSURFACECOEFY;
            }
          }
        } else if (lid === 'crouchrun' || lid === 'crouchrunback') {
          this.vx *= CROUCHMOVESURFACECOEFX;
          this.vy *= CROUCHMOVESURFACECOEFY;
        } else {
          this.vx *= SURFACECOEFX;
          this.vy *= SURFACECOEFY;
        }
      }
      return true;
    }
    return false;
  };

  // CheckRadiusMapCollision: the round body along its speed, a step a pixel of it as the game takes them (there at
  // most 16: TSprite.Update holds a soldier to 11 a side); never more than MAX_RADIUS_STEPS, so a speed no soldier
  // has (a damaged demo, Infinity) cannot hold the page in this loop
  Soldier.prototype.radiusCollision = function (X, Y) {
    var w = this.w, sx = X, sy = Y - 3;
    var acc = Math.min(Math.trunc(Math.hypot(this.vx, this.vy)) || 1, MAX_RADIUS_STEPS), stx = this.vx / acc, sty = this.vy / acc;
    for (var z = 0; z < acc; z++) {
      sx += stx;
      sy += sty;
      var list = w.sector(sx, sy);
      if (!list) continue;
      for (var j = 0; j < list.length; j++) {
        var p = list[j] - 1, poly = w.polys[p];
        if (!poly) continue;
        var t = poly.t, col = teamCollides(t, this.team);
        if ((!this.holding && t === T_ONLY_FLAGGERS) || (this.holding && t === T_NOT_FLAGGERS)) col = false;
        if (!col || t === T_DOESNT || t === T_ONLY_BULLETS) continue;
        for (var k = 0; k < 3; k++) {
          var qx = sx - poly.perp[k][0] * SPRITE_COL_RADIUS, qy = sy - poly.perp[k][1] * SPRITE_COL_RADIUS;
          if (!w.pointInPolyEdges(qx, qy, p)) continue;
          if (this.bgTest(p)) continue;
          var cp = w.closestPerp(p, sx, sy), a = poly.v[cp.n - 1], b = poly.v[cp.n % 3];
          var d = pointLineDistance(a.x, a.y, b.x, b.y, qx, qy);
          this.x = this.ox; this.y = this.oy;
          this.vx = this.fx - cp.x * d;
          this.vy = this.fy - cp.y * d;
          return true;
        }
      }
    }
    return false;
  };

  // CheckMapVerticesCollision: pushed off a corner
  Soldier.prototype.verticesCollision = function (X, Y, r) {
    var w = this.w, list = w.sector(X, Y);
    if (!list) return false;
    for (var j = 0; j < list.length; j++) {
      var p = list[j] - 1, poly = w.polys[p];
      if (!poly || !this.solidFor(poly.t)) continue;
      for (var i = 0; i < 3; i++) {
        var v = poly.v[i], d = Math.hypot(v.x - X, v.y - Y);
        if (d < r) {
          if (this.bgTest(p)) continue;
          var dx = X - v.x, dy = Y - v.y, l = Math.hypot(dx, dy);
          if (l >= 0.001) { this.x += dx / l; this.y += dy / l; }
          return true;
        }
      }
    }
    return false;
  };

  // TSprite.Update after ControlSprite: the side, a step of the animations, the collisions, the fuel
  Soldier.prototype.update = function (tick) {
    this.control();
    this.dir = this.aimX >= this.x ? 1 : -1;
    step(this.A, this.body);
    step(this.A, this.legs);
    this.onGround = false;
    this.bg.result = false;
    // the head
    this.mapCollision(this.x - 3.5, this.y - 12, 1);
    this.mapCollision(this.x + 3.5, this.y - 12, 1);
    var bodyY = 0, armS = 0, K = this.keys, L = !!(K & K_LEFT), R = !!(K & K_RIGHT);
    if (L !== R) {
      if (L !== (this.dir === 1)) armS = 0.25; else bodyY = 0.25;
    }
    if (bodyY === 0 && this.w.solidAt(this.x + 2, this.y + 1.9)) bodyY = 0.25;
    if (armS === 0 && this.w.solidAt(this.x - 2, this.y + 1.9)) armS = 0.25;
    // the legs: the other side only when the first did not touch
    var g = this.mapCollision(this.x + 2, this.y + 2 - bodyY, 0);
    g = g || this.mapCollision(this.x - 2, this.y + 2 - armS, 0);
    this.radiusCollision(this.x, this.y - 1);
    g = this.verticesCollision(this.x, this.y, 3) || g;
    this.onGround = g;
    if (this.onGround === this.onGroundLast) this.onGroundPermanent = this.onGround;
    this.onGroundLast = this.onGround;
    if (!this.bg.result) { this.bg.status = BG_NORMAL; this.bg.poly = BG_POLY_NONE; }
    // the fuel of the jets comes back when they are off
    if (this.jets < this.w.startJet && !(K & K_JET) && (this.onGround || tick % 2 === 0)) this.jets++;
  };

  Soldier.prototype.state = function () {
    return {
      x: this.x, y: this.y, lid: this.legs.id, lf: this.legs.f, bid: this.body.id, bf: this.body.f, dir: this.dir,
      pos: this.position === POS_PRONE ? 2 : (this.position === POS_CROUCH ? 1 : 0), jet: this.jet, keys: this.keys,
      ax: this.aimX, ay: this.aimY, ground: this.onGround, dead: this.dead
    };
  };

  // the soldier at every tick 0..ticks from its messages (feed sorted by tick): the game's order of a tick,
  // the messages of the tick, the Euler step, then Update; err: how far the soldier was from each message
  function simulate(map, anims, feed, ticks, opts) {
    opts = opts || {};
    var world = map instanceof World ? map : new World(map);
    var s = new Soldier(world, anims, opts.team), out = new Array(ticks + 1), k = 0, errs = [], lastSync = -1;
    var history = opts.history || [], nextChange = 0, holding = opts.holding || [], nextHold = 0;
    for (var t = 0; t <= ticks; t++) {
      while (nextChange < history.length && history[nextChange].tick <= t) s.team = history[nextChange++].team;
      while (nextHold < holding.length && holding[nextHold].tick <= t) s.holding = holding[nextHold++].on;
      var applied = false;
      while (k < feed.length && feed[k].tick <= t) {
        var m = feed[k++];
        if (m.kind === 'death') { s.dead = true; continue; }
        if (!s.dead && opts.errors && !applied) errs.push({ tick: t, kind: m.kind, gap: t - lastSync, d: Math.hypot(s.x - m.x, s.y - m.y) });
        lastSync = t;
        s.apply(m);
        applied = true;
      }
      if (s.team===5) s.dead=true;
      if (!s.dead) {
        s.euler();
        s.update(t);
      }
      out[t] = s.state();
      out[t].sync = applied;
    }
    if (opts.errors) out.errors = errs;
    return out;
  }

  var api = { World: World, Soldier: Soldier, simulate: simulate, POS_STAND: POS_STAND, POS_CROUCH: POS_CROUCH, POS_PRONE: POS_PRONE };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.ZsPhysics = api;
})(typeof window !== 'undefined' ? window : this);
