unit zs_climb_live;

{ [Climb] on the game thread. ZS_Frame hands every human the library reads from the server's memory
  to ClimbLiveFrame, which watches what the engine would only hear late, in the tick it happens:

  - R pressed: the player starts again in this very tick - ZS_Climb_Tick hands main.pas the slots,
    and it respawns them before the tick is over (in SAVE mode at the last save: main.pas has the
    place). R held for ClimbHoldTicks is a full restart (CL_FULLRESET): the saves go;
  - the first move after a spawn (left, right, jump or jets): the run starts at the tick it
    happened, not when the engine gets round to it. Standing at the start costs no time;
  - a save (SAVE mode: the save key, or !s through ClimbLiveRequestSave): it is checked here, on the
    soldier of this tick - alive, on the ground for ClimbSaveGround ticks, slower than
    ClimbSaveSpeedMilli / 1000 pixels a tick, without a flag - and the place goes to the engine;
  - the tape: every tick of every climber (place, keys, aim, stance) for the last ClimbTapeMax
    ticks. When a run sets a personal best the engine asks for its ticks (ClimbLiveRequestTape) and
    gets them with the next frame (CL_TAPE): the replay of the run (zs_climb_replay);
  - what the climbers see - the HUD time, the race marker, the trail, the ghost - is made by
    zs_climb_show, from here: ShowTick first in every tick, ShowFrame for every climber.

  The engine only hears CL_* events (zeClimb) and does everything else: the runs, the times, the
  records, the saves, the map. The settings and the mode of every slot are published by the engine
  as single words. }

{$mode objfpc}{$H+}

interface

uses
  zs_types, zs_mem, zs_climb_replay;

type
  TClimbPush = procedure(var E: TZSEvent);
  TLiveClimb = record
    State: LongInt;
    LastKeys: LongInt;
    LastAlive: Boolean;
    GroundTicks: LongInt;     { ticks on the ground in a row }
    RDownTick: LongInt;       { R went down at this tick }
    HoldSent: Boolean;        { the full restart of this press was sent }
    RLatched: Boolean;        { a reset was made: R counts again once it was let go }
    RUpTicks: LongInt;        { ticks R was up in a row since }
    ResetTick: LongInt;       { the tick of the last reset }
    { the tape: TCount frames from THead on }
    Tape: TTapeFrameArray;
    THead, TCount: LongInt;
    SpawnMark: Boolean;       { the next frame is the first after a respawn }
    InZones: LongWord;        { the checkpoints the soldier stands in (bit = checkpoint) }
    RunStart: LongInt;        { the tick of the first move of the run }
    { where the soldier stood when he was armed (the first frame after the spawn) }
    ArmX, ArmY: Single;
    ArmSet: Boolean;
    { the tick the last run left ST_RUNNING (the engine may still ask for its tape), and whether a SAVE
      run goes on through its loads (its tape is never cut short) }
    RunEnd: LongInt;
    SaveRun: Boolean;
  end;



const
  { why a save was refused (CL_SAVEFAIL, I[1]) }
  CSF_DEAD = 1;
  CSF_AIR = 2;
  CSF_MOVING = 3;
  CSF_FLAG = 4;

var
  { 1 = a climb server ([Climb] Enabled), published by the engine whenever it reads settings.ini }
  ClimbWant: LongInt = 0;
  ClimbWebFrames: LongInt = 0;
  { [Climb] Team: the team the game thread puts every climber in (TeamJoinAdvice) }
  ClimbTeamNo: LongInt = 1;
  { [Climb] SaveKey as an MK_* bit (0 = no key), SaveMinGroundTicks, SaveMaxSpeed x 1000 (0 = any) and
    FullRestartHoldTicks }
  ClimbSaveKey: LongInt = 0;
  ClimbSaveGround: LongInt = 3;
  ClimbSaveSpeedMilli: LongInt = 500;
  ClimbHoldTicks: LongInt = 45;
  { [Climb] RecordReplays and ReplayMaxMinutes: the ticks the tape of a climber keeps, 0 = no tape }
  ClimbTapeMax: LongInt = 0;
  { 1 = the player of the slot climbs in SAVE mode (the save key works for him) }
  ClimbSlotSave: array[1..32] of LongInt;
  { the engine's queue (set by zs_main) }
  ClimbPush: TClimbPush = nil;

{ every tick for every human read from memory }
procedure ClimbLiveFrame(Slot, Tick: LongInt; const S: TMemSoldier);
procedure ClimbLiveShot(Slot, Tick, Weapon: LongInt; X,Y,VX,VY: Single);
procedure ClimbLiveObject(Tick, Id, Style: LongInt; X,Y: Single);
{ the player spawned (main.pas's OnAfterRespawn, also after a reset): the next move starts a run }
procedure ClimbLiveSpawn(Slot, Tick: LongInt);
{ the player captured the flag (ZS_Ev_Flag, in the script's handler): the clock of his run stops at
  this tick on the next HUD, before the engine heard of it }
procedure ClimbLiveCaptured(Slot, Tick: LongInt);
{ a join, a leave: the slot starts afresh }
function ClimbLiveSnapshot(Slot: LongInt; out Saved: TLiveClimb): Boolean;
procedure ClimbLiveResume(Slot: LongInt; const Saved: TLiveClimb);
procedure ClimbLiveForget(Slot: LongInt);
procedure ClimbLiveForgetAll;
{ ZS_Climb_Tick: the slots that pressed R since the last call (bit = slot - 1), then none }
function ClimbLiveTakeResets: LongInt;
{ the engine thread: check a save of the slot on the next frame (!s) }
procedure ClimbLiveRequestSave(Slot: LongInt);
{ the engine thread: the ticks FromTick..ToTick of the slot's tape for the replay of run RunId, sent
  back as CL_TAPE (I[1] = the run, S1 = the frames) }
procedure ClimbLiveRequestTape(Slot, RunId, FromTick, ToTick: LongInt);
{ once a tick, first (ZS_Frame): the tapes asked for go to the engine }
procedure ClimbLiveTick(Tick: LongInt);
{ the engine thread: the checkpoints of the map that runs (circles, in their order); entering one sends
  CL_ZONE with its number }
procedure ClimbLiveSetZones(const X, Y, R: array of LongInt; Count: LongInt);
implementation

uses
  zs_climb_show;

const
  { the keys that start a run: moving, and a grenade (its blast boosts after the fuse) }
  MOVE_KEYS = MK_LEFT or MK_RIGHT or MK_UP or MK_JET or MK_NADE;
  { a soldier pushed this far from where he stood after the spawn has started (a grenade at his feet,
    another player's blast, a slide off the ledge) }
  START_PUSH_PIXELS = 4;
  { the keys of a respawned soldier are empty until his client sends them again (every few ticks,
    more after a lost packet): R up in these ticks after a reset is no letting go }
  R_DEAF_TICKS = 20;
  ST_IDLE = 0;      { dead, a spectator, or reset and not spawned yet }
  ST_ARMED = 1;     { spawned: the first move starts the run }
  ST_RUNNING = 2;
  { A respawn clears the keys of the soldier, and the client sends the R it still holds with its next
    packet (every 5 ticks): that is no new press. After a reset R counts again only once it was seen
    up for this many ticks in a row (longer than the client's gap between two packets), and never
    sooner than RESET_GAP_TICKS after the last reset. }
  R_RELEASE_TICKS = 8;
  RESET_GAP_TICKS = 15;
  OLD_TAPE_TICKS = 10 * 60;
  { before the first move of a run (standing at the start, idling) the tape keeps this many ticks: a
    replay starts at the first move, and an idle climber's tape does not grow to ReplayMaxMinutes }
  IDLE_TAPE_TICKS = 2 * 60;
  { an array of the tape this much larger than it needs is made smaller (a long run is over) }
  TAPE_SHRINK_FRAMES = 8 * 60 * 60;

type
  TTapeAsk = record
    Slot, RunId, FromTick, ToTick: LongInt;
  end;
  TWebShot = packed record
    Tick: LongInt;
    Serial: LongWord;
    Weapon: Byte;
    X,Y,VX,VY: Single;
  end;
  TWebLoadout = packed record
    Weapon, Secondary, Ammo: Byte;
  end;

var
  L: array[1..32] of TLiveClimb;
  ObjectSamples: array[0..89] of packed record Id,Style: Byte; X,Y: Single; end;
  ObjectTick, ObjectCount: LongInt;
  WebShots: array[1..32,0..95] of TWebShot;
  WebHead, WebCount: array[1..32] of LongInt;
  WebSerial: LongWord;
  WebLoadout: array[1..32,0..59] of TWebLoadout;
  Resets: LongInt = 0;
  SaveAsked: array[1..32] of LongInt;
  AskLock: TRTLCriticalSection;
  Asks: array of TTapeAsk;
  AskCount: LongInt = 0;
  { the checkpoints, set by the engine thread under ZoneLock; ZoneCount alone is read without it }
  ZoneLock: TRTLCriticalSection;
  ZoneX, ZoneY, ZoneR: array[0..31] of LongInt;
  ZoneCount: LongInt = 0;
  { the tape of a slot that was left (a leave, a map change), kept OLD_TAPE_TICKS for a replay the
    engine may still ask for; the last tick seen }
  OldTape: array[1..32] of TLiveClimb;
  OldUntil: array[1..32] of Int64;
  NextOldExpiry: Int64 = 0;
  LastTick: LongInt = 0;

procedure SendData(Kind, Slot, Tick, Info: LongInt; X, Y: Single; const Data: AnsiString;
  const Weapons: AnsiString = ''; const Shots: AnsiString = '');
var
  E: TZSEvent;
begin
  if not Assigned(ClimbPush) then
    Exit;
  E.Kind := zeClimb;
  E.Tick := Tick;
  E.Slot := Slot;
  E.Slot2 := 0;
  E.Serial := 0;
  E.Serial2 := 0;
  FillChar(E.I, SizeOf(E.I), 0);
  FillChar(E.F, SizeOf(E.F), 0);
  E.S1 := Data;
  E.S2 := Weapons;
  E.S3 := Shots;
  E.S4 := '';
  E.I[0] := Kind;
  E.I[1] := Info;
  E.F[0] := X;
  E.F[1] := Y;
  ClimbPush(E);
end;

procedure ClimbLiveObject(Tick, Id, Style: LongInt; X,Y: Single);
var Data: AnsiString;
begin
  if ClimbWebFrames=0 then Exit;
  if Id=0 then begin ObjectCount:=0; ObjectTick:=Tick; Exit; end;
  if Tick<>ObjectTick then Exit;
  if Id=-1 then begin
    SetString(Data,PAnsiChar(@ObjectSamples[0]),ObjectCount*SizeOf(ObjectSamples[0]));
    SendData(CL_WEB_OBJECTS,0,Tick,0,0,0,Data);
    ObjectTick:=-1;
  end else if (Id>=1) and (Id<=90) and (ObjectCount<Length(ObjectSamples)) and
    (Style in [1,2,3,16,17,23,27]) and (Abs(X)<=1000000) and (Abs(Y)<=1000000) then begin
    ObjectSamples[ObjectCount].Id:=Id; ObjectSamples[ObjectCount].Style:=Style;
    ObjectSamples[ObjectCount].X:=X; ObjectSamples[ObjectCount].Y:=Y; Inc(ObjectCount);
  end;
end;

procedure Send(Kind, Slot, Tick, Info: LongInt; X, Y: Single);
begin
  SendData(Kind, Slot, Tick, Info, X, Y, '');
end;

procedure TapeClear(var P: TLiveClimb);
begin
  P.Tape := nil;
  P.THead := 0;
  P.TCount := 0;
end;

{ the run of P is over at this tick (a reset, a death, a capture, a respawn) }
procedure EndRun(var P: TLiveClimb; Tick: LongInt);
begin
  if P.State = ST_RUNNING then
    P.RunEnd := Tick;
end;

procedure TapeAdd(var P: TLiveClimb; Tick: LongInt; const S: TMemSoldier);
var
  k, Max_: LongInt;
  F: PTapeFrame;
begin
  { the oldest frames go; once half of the array lies before the head, the rest moves to its start
    (the limit is read once: the engine thread may change it). While no run goes - and OLD_TAPE_TICKS
    after the last one ended, for the engine to ask for its tape - only the last IDLE_TAPE_TICKS stay:
    an idle climber's tape does not grow to ReplayMaxMinutes. A SAVE run keeps its tape through its
    deaths and loads. }
  Max_ := ClimbTapeMax;
  if Max_ < 1 then
    Exit;
  if (P.State <> ST_RUNNING) and not P.SaveRun and (Tick - P.RunEnd > OLD_TAPE_TICKS) and (Max_ > IDLE_TAPE_TICKS) then
  begin
    Max_ := IDLE_TAPE_TICKS;
    { an array grown by a long run goes back to a small one }
    if (P.TCount <= Max_) and (Length(P.Tape) > TAPE_SHRINK_FRAMES) then
    begin
      if P.TCount > 0 then
        Move(P.Tape[P.THead], P.Tape[0], P.TCount * SizeOf(TTapeFrame));
      P.THead := 0;
      SetLength(P.Tape, IDLE_TAPE_TICKS * 2 + 1024);
    end;
  end;
  if P.TCount >= Max_ then
  begin
    Inc(P.THead, P.TCount - Max_ + 1);
    P.TCount := Max_ - 1;
  end;
  if (P.THead > 0) and (P.THead >= Length(P.Tape) div 2) then
  begin
    Move(P.Tape[P.THead], P.Tape[0], P.TCount * SizeOf(TTapeFrame));
    P.THead := 0;
  end;
  k := P.THead + P.TCount;
  if k >= Length(P.Tape) then
    SetLength(P.Tape, Length(P.Tape) * 2 + 1024);
  F := @P.Tape[k];
  F^.Tick := Tick;
  F^.X := S.X;
  F^.Y := S.Y;
  F^.VX := S.VX;
  F^.VY := S.VY;
  F^.Keys := Word(S.Keys);
  F^.AimX := SmallInt(S.AimX);
  F^.AimY := SmallInt(S.AimY);
  F^.State := TF_VEL;
  if S.OnGround then
    F^.State := F^.State or TF_GROUND;
  if S.Stance = STANCE_CROUCH then
    F^.State := F^.State or TF_CROUCH;
  if S.Stance = STANCE_PRONE then
    F^.State := F^.State or TF_PRONE;
  if S.Direction > 0 then
    F^.State := F^.State or TF_RIGHT;
  if (S.Holded > 0) and (S.Holded < 4) then
    F^.State := F^.State or TF_FLAG;
  if P.SpawnMark then
    F^.State := F^.State or TF_SPAWN;
  F^.Pad := 0;
  P.SpawnMark := False;
  Inc(P.TCount);
end;

{ Live wire format, little endian. Only the game controls and the visible pose are public. }
procedure ClimbLiveShot(Slot, Tick, Weapon: LongInt; X,Y,VX,VY: Single);
var
  P: ^TWebShot;
begin
  if (ClimbWebFrames=0) or (Slot<1) or (Slot>32) then Exit;
  P := @WebShots[Slot,WebHead[Slot]];
  Inc(WebSerial);
  P^.Serial:=WebSerial; P^.Tick:=Tick; P^.Weapon:=Byte(Weapon);
  P^.X:=X; P^.Y:=Y; P^.VX:=VX; P^.VY:=VY;
  WebHead[Slot]:=(WebHead[Slot]+1) mod 96;
  if WebCount[Slot]<96 then Inc(WebCount[Slot]);
end;

procedure PublishFrames(Slot, Tick: LongInt; const P: TLiveClimb);
type
  TWebFrame = packed record
    Tick: LongInt; X,Y: Single; Keys: Word; AimX,AimY: SmallInt; State: Byte;
  end;
var
  First, Last, I: LongInt;
  F: PTapeFrame;
  W: TWebFrame;
  Data, Weapons, Shots: AnsiString;
  K, Count: LongInt;
  Shot: ^TWebShot;
begin
  Last := P.THead + P.TCount - 1;
  if (P.TCount = 0) or (P.Tape[Last].Tick <> Tick) then Exit;
  First := Last;
  while (First > P.THead) and (Last-First < 59) and (P.Tape[First].State and TF_SPAWN = 0)
    and (P.Tape[First-1].Tick = P.Tape[First].Tick-1) do Dec(First);
  SetLength(Data,(Last-First+1)*SizeOf(W));
  SetLength(Weapons,(Last-First+1)*SizeOf(TWebLoadout));
  for I := First to Last do begin
    F := @P.Tape[I]; W.Tick := F^.Tick; W.X := F^.X; W.Y := F^.Y; W.Keys := F^.Keys;
    W.AimX := F^.AimX; W.AimY := F^.AimY; W.State := F^.State;
    Move(W,Data[1+(I-First)*SizeOf(W)],SizeOf(W));
    Move(WebLoadout[Slot,LongWord(F^.Tick) mod 60],Weapons[1+(I-First)*SizeOf(TWebLoadout)],SizeOf(TWebLoadout));
  end;
  Count:=0;
  SetLength(Shots,WebCount[Slot]*SizeOf(TWebShot));
  for K:=0 to WebCount[Slot]-1 do begin
    Shot:=@WebShots[Slot,(WebHead[Slot]+96-WebCount[Slot]+K) mod 96];
    if (Shot^.Tick>Tick) or (Shot^.Tick<Tick-60) then Continue;
    Move(Shot^,Shots[1+Count*SizeOf(TWebShot)],SizeOf(TWebShot));
    Inc(Count);
  end;
  SetLength(Shots,Count*SizeOf(TWebShot));
  SendData(CL_WEB_FRAMES,Slot,Tick,0,0,0,Data,Weapons,Shots);
end;

{ the frames of the ticks FromTick..ToTick, as a string of TTapeFrame }
function TapeCut(const P: TLiveClimb; FromTick, ToTick: LongInt): AnsiString;
var
  a, b: LongInt;
begin
  Result := '';
  a := P.THead;
  while (a < P.THead + P.TCount) and (P.Tape[a].Tick < FromTick) do
    Inc(a);
  b := a;
  while (b < P.THead + P.TCount) and (P.Tape[b].Tick <= ToTick) do
    Inc(b);
  if b > a then
  begin
    SetLength(Result, (b - a) * SizeOf(TTapeFrame));
    Move(P.Tape[a], Result[1], (b - a) * SizeOf(TTapeFrame));
  end;
end;

{ a save on this soldier: the place, or why not }
procedure TrySave(Slot, Tick: LongInt; const S: TMemSoldier; Playing: Boolean);
var
  Lim: Single;
begin
  if not Playing then
    Send(CL_SAVEFAIL, Slot, Tick, CSF_DEAD, S.X, S.Y)
  else if (S.Holded > 0) and (S.Holded < 4) then
    Send(CL_SAVEFAIL, Slot, Tick, CSF_FLAG, S.X, S.Y)
  else if not S.OnGround or (L[Slot].GroundTicks < ClimbSaveGround) then
    Send(CL_SAVEFAIL, Slot, Tick, CSF_AIR, S.X, S.Y)
  else
  begin
    Lim := ClimbSaveSpeedMilli / 1000;
    if (ClimbSaveSpeedMilli > 0) and (S.VX * S.VX + S.VY * S.VY > Lim * Lim) then
      Send(CL_SAVEFAIL, Slot, Tick, CSF_MOVING, S.X, S.Y)
    else
      Send(CL_SAVE, Slot, Tick, 0, S.X, S.Y);
  end;
end;

{ entering a checkpoint: once, until the soldier leaves it }
procedure CheckZones(Slot, Tick: LongInt; const S: TMemSoldier);
var
  k: LongInt;
  DX, DY: Single;
  Bit: LongWord;
  Inside: Boolean;
begin
  EnterCriticalSection(ZoneLock);
  try
    for k := 0 to ZoneCount - 1 do
    begin
      DX := S.X - ZoneX[k];
      DY := S.Y - ZoneY[k];
      Inside := DX * DX + DY * DY <= Single(ZoneR[k]) * ZoneR[k];
      Bit := LongWord(1) shl k;
      if Inside and (L[Slot].InZones and Bit = 0) then
        Send(CL_ZONE, Slot, Tick, k, S.X, S.Y);
      if Inside then
        L[Slot].InZones := L[Slot].InZones or Bit
      else
        L[Slot].InZones := L[Slot].InZones and not Bit;
    end;
  finally
    LeaveCriticalSection(ZoneLock);
  end;
end;

procedure ClimbLiveSetZones(const X, Y, R: array of LongInt; Count: LongInt);
var
  k: LongInt;
begin
  if Count > 32 then
    Count := 32;
  EnterCriticalSection(ZoneLock);
  try
    for k := 0 to Count - 1 do
    begin
      ZoneX[k] := X[k];
      ZoneY[k] := Y[k];
      ZoneR[k] := R[k];
    end;
    ZoneCount := Count;
  finally
    LeaveCriticalSection(ZoneLock);
  end;
end;

procedure ClimbLiveFrame(Slot, Tick: LongInt; const S: TMemSoldier);
var
  P: ^TLiveClimb;
  Playing, Asked: Boolean;
  Keys: LongInt;
begin
  if (ClimbWant = 0) or (Slot < 1) or (Slot > 32) then
    Exit;
  P := @L[Slot];
  Keys := S.Keys;
  Playing := S.Active and S.Alive and (S.Team <> TEAM_SPEC);
  ShowFrame(Slot, Tick, S.X, S.Y, Playing, P^.State = ST_RUNNING, P^.RunStart);
  if Playing and S.OnGround then
    Inc(P^.GroundTicks)
  else
    P^.GroundTicks := 0;
  { a save asked for with !s, or the save key of a SAVE climber }
  Asked := InterLockedExchange(SaveAsked[Slot], 0) <> 0;
  if (ClimbSaveKey <> 0) and (ClimbSlotSave[Slot] <> 0) and (Keys and ClimbSaveKey <> 0) and
     (P^.LastKeys and ClimbSaveKey = 0) then
    Asked := True;
  if Asked then
    TrySave(Slot, Tick, S, Playing);
  P^.SaveRun := ClimbSlotSave[Slot] <> 0;
  if Playing then
  begin
    TapeAdd(P^, Tick, S);
    if (ClimbWebFrames <> 0) and S.Human then begin
      with WebLoadout[Slot,LongWord(Tick) mod 60] do begin
        Weapon:=Byte(S.W); Secondary:=Byte(S.SW); Ammo:=Byte(S.A);
      end;
      if Tick mod 15 = 0 then PublishFrames(Slot,Tick,P^);
    end;
  end;
  if Playing and (ZoneCount > 0) then
    CheckZones(Slot, Tick, S)
  else
    P^.InZones := 0;
  if not Playing then
  begin
    if P^.LastAlive and (P^.State = ST_RUNNING) then
    begin
      Send(CL_DEATH, Slot, Tick, 0, S.X, S.Y);
      { the clock stops in this tick (a PURE run: a SAVE run goes on from the save) }
      ShowRunStopped(Slot, Tick, True);
    end;
    EndRun(P^, Tick);
    P^.State := ST_IDLE;
    P^.LastAlive := False;
    P^.LastKeys := Keys;
    P^.HoldSent := True;
    ShowOwner(Slot, False, 0);
    Exit;
  end;
  { alive again without a spawn the script saw (a respawn of the server it did not report) }
  if not P^.LastAlive and (P^.State = ST_IDLE) then
  begin
    P^.State := ST_ARMED;
    P^.ArmSet := False;
  end;
  P^.LastAlive := True;
  { R let go long enough after a reset: the next press counts (the empty keys of a respawn are no
    letting go) }
  if (Keys and MK_RELOAD = 0) and (Tick - P^.ResetTick >= R_DEAF_TICKS) then
  begin
    Inc(P^.RUpTicks);
    if P^.RUpTicks >= R_RELEASE_TICKS then
      P^.RLatched := False;
  end
  else if Keys and MK_RELOAD <> 0 then
    P^.RUpTicks := 0;
  if Keys and MK_RELOAD <> 0 then
  begin
    if not P^.RLatched and (P^.LastKeys and MK_RELOAD = 0) and (Tick - P^.ResetTick >= RESET_GAP_TICKS) then
    begin
      Resets := Resets or LongInt(LongWord(1) shl (Slot - 1));
      Send(CL_RESET, Slot, Tick, 0, S.X, S.Y);
      ShowRunStopped(Slot, Tick, True);
      EndRun(P^, Tick);
      P^.RDownTick := Tick;
      P^.ResetTick := Tick;
      P^.HoldSent := False;
      P^.RLatched := True;
      P^.RUpTicks := 0;
      { main.pas respawns the player in this tick (or kills him, ResetMethod = kill): the next move
        after that starts the next run }
      P^.State := ST_ARMED;
      P^.ArmSet := False;
      P^.LastKeys := Keys;
      ShowOwner(Slot, False, 0);
      Exit;
    end;
    { R held since the reset: a full restart, once a press }
    if P^.RLatched and not P^.HoldSent and (Tick - P^.RDownTick >= ClimbHoldTicks) then
    begin
      P^.HoldSent := True;
      Send(CL_FULLRESET, Slot, Tick, 0, S.X, S.Y);
    end;
  end;
  if (P^.State = ST_ARMED) and not P^.ArmSet then
  begin
    P^.ArmX := S.X;
    P^.ArmY := S.Y;
    P^.ArmSet := True;
  end;
  if (P^.State = ST_ARMED) and ((Keys and MOVE_KEYS <> 0) or
     (Sqr(S.X - P^.ArmX) + Sqr(S.Y - P^.ArmY) > Sqr(START_PUSH_PIXELS))) then
  begin
    P^.State := ST_RUNNING;
    P^.RunStart := Tick;
    Send(CL_START, Slot, Tick, 0, S.X, S.Y);
    { the clock runs from this tick on, before the engine heard of it }
    ShowRunStarted(Slot, Tick, True);
  end;
  P^.LastKeys := Keys;
  ShowOwner(Slot, P^.State = ST_RUNNING, P^.RunStart);
end;

procedure ClimbLiveCaptured(Slot, Tick: LongInt);
begin
  if (ClimbWant = 0) or (Slot < 1) or (Slot > 32) then
    Exit;
  { a run that started after the last spawn; with checkpoints only the engine knows whether they
    were passed in their order (else the capture is not timed) }
  if (L[Slot].State = ST_RUNNING) and (ZoneCount = 0) then
    ShowRunCaptured(Slot, Tick, False);
  EndRun(L[Slot], Tick);
end;

procedure ClimbLiveSpawn(Slot, Tick: LongInt);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  { what a spawn means for a run that goes on (a death in SAVE mode, a respawn of another script) is
    the engine's: it hears the spawn itself }
  EndRun(L[Slot], Tick);
  L[Slot].State := ST_ARMED;
  L[Slot].ArmSet := False;
  L[Slot].LastAlive := True;
  L[Slot].GroundTicks := 0;
  L[Slot].SpawnMark := True;
  L[Slot].InZones := 0;
end;

function ClimbLiveSnapshot(Slot: LongInt; out Saved: TLiveClimb): Boolean;
begin
  Result := (L[Slot].State = ST_RUNNING) and L[Slot].LastAlive and (L[Slot].TCount > 0);
  if Result then Saved := L[Slot];
end;

procedure ClimbLiveResume(Slot: LongInt; const Saved: TLiveClimb);
begin
  L[Slot] := Saved;
  ClimbSlotSave[Slot] := Ord(Saved.SaveRun);
end;

procedure ClimbLiveForget(Slot: LongInt);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  WebCount[Slot]:=0;
  WebHead[Slot]:=0;
  FillChar(WebLoadout[Slot],SizeOf(WebLoadout[Slot]),0);
  L[Slot].State := ST_IDLE;
  L[Slot].LastKeys := 0;
  L[Slot].LastAlive := False;
  L[Slot].GroundTicks := 0;
  L[Slot].HoldSent := True;
  L[Slot].RLatched := False;
  L[Slot].RUpTicks := 0;
  L[Slot].ResetTick := -RESET_GAP_TICKS;
  L[Slot].SpawnMark := False;
  L[Slot].InZones := 0;
  L[Slot].RunEnd := 0;
  L[Slot].SaveRun := False;
  if L[Slot].TCount > 0 then
  begin
    OldTape[Slot].Tape := L[Slot].Tape;
    OldTape[Slot].THead := L[Slot].THead;
    OldTape[Slot].TCount := L[Slot].TCount;
    OldUntil[Slot] := Int64(LastTick) + OLD_TAPE_TICKS;
    if (NextOldExpiry = 0) or (OldUntil[Slot] < NextOldExpiry) then NextOldExpiry := OldUntil[Slot];
  end;
  TapeClear(L[Slot]);
  ShowForget(Slot);
  InterLockedExchange(SaveAsked[Slot], 0);
  Resets := Resets and not LongInt(LongWord(1) shl (Slot - 1));
end;

procedure ClimbLiveForgetAll;
var
  S: LongInt;
begin
  for S := 1 to 32 do
    ClimbLiveForget(S);
  Resets := 0;
  { the checkpoints and the ghost were the old map's: the engine sets the new ones }
  EnterCriticalSection(ZoneLock);
  try
    ZoneCount := 0;
  finally
    LeaveCriticalSection(ZoneLock);
  end;
  ShowForgetAll;
end;

function ClimbLiveTakeResets: LongInt;
begin
  Result := Resets;
  Resets := 0;
end;

procedure ClimbLiveRequestSave(Slot: LongInt);
begin
  if (Slot >= 1) and (Slot <= 32) then
    InterLockedExchange(SaveAsked[Slot], 1);
end;

procedure ClimbLiveRequestTape(Slot, RunId, FromTick, ToTick: LongInt);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  EnterCriticalSection(AskLock);
  try
    if AskCount >= Length(Asks) then
      SetLength(Asks, Length(Asks) * 2 + 8);
    Asks[AskCount].Slot := Slot;
    Asks[AskCount].RunId := RunId;
    Asks[AskCount].FromTick := FromTick;
    Asks[AskCount].ToTick := ToTick;
    Inc(AskCount);
  finally
    LeaveCriticalSection(AskLock);
  end;
end;

procedure ClimbLiveTick(Tick: LongInt);
var
  Mine: array of TTapeAsk;
  n, k: LongInt;
  Data: AnsiString;
begin
  { the marks of the last tick were read by main.pas; the ghost and the HUD times a tick on }
  if (NextOldExpiry <> 0) and ((Tick >= NextOldExpiry) or (Tick < LastTick)) then
  begin
    NextOldExpiry := 0;
    for k := 1 to 32 do
      if OldUntil[k] <> 0 then
      begin
        if (Tick >= OldUntil[k]) or (Tick < LastTick) then
        begin
          TapeClear(OldTape[k]);
          OldUntil[k] := 0;
        end
        else if (NextOldExpiry = 0) or (OldUntil[k] < NextOldExpiry) then
          NextOldExpiry := OldUntil[k];
      end;
  end;
  LastTick := Tick;
  ShowTick(Tick);
  { one look at a word when nobody asks }
  if AskCount = 0 then
    Exit;
  EnterCriticalSection(AskLock);
  try
    n := AskCount;
    Mine := Copy(Asks, 0, n);
    AskCount := 0;
  finally
    LeaveCriticalSection(AskLock);
  end;
  for k := 0 to n - 1 do
  begin
    Data := TapeCut(L[Mine[k].Slot], Mine[k].FromTick, Mine[k].ToTick);
    { the player left right after his finish: the tape he left }
    if (Data = '') and (Tick < OldUntil[Mine[k].Slot]) then
      Data := TapeCut(OldTape[Mine[k].Slot], Mine[k].FromTick, Mine[k].ToTick);
    SendData(CL_TAPE, Mine[k].Slot, Tick, Mine[k].RunId, 0, 0, Data);
  end;
end;

initialization
  InitCriticalSection(AskLock);
  InitCriticalSection(ZoneLock);

finalization
  DoneCriticalSection(AskLock);
  DoneCriticalSection(ZoneLock);

end.
