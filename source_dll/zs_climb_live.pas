unit zs_climb_live;

{ [Climb] on the game thread. ZS_Frame hands every human the library reads from the server's memory
  to ClimbLiveFrame, which watches what the engine would only hear late, in the tick it happens:

  - R pressed: the player starts again in this very tick - ZS_Climb_Tick hands main.pas the slots,
    and it respawns them before the tick is over (in SAVE mode at the last save: main.pas has the
    place). R held for ClimbHoldTicks is a full restart (CL_FULLRESET): the saves go;
  - the first move after a spawn (left, right, jump or jets): the run starts at the tick it
    happened, not when the engine gets round to it. Standing at the start costs no time; the fall
    from a start above the ground belongs to the run (RunStarts);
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
    TapeOutOfOrder: Boolean;
    TapePublished: Boolean;   { a reader can still be using the recorded prefix }
    SpawnMark: Boolean;       { the next frame is the first after a respawn }
    InZones: LongWord;        { the checkpoints the soldier stands in (bit = checkpoint) }
    RunStart: LongInt;        { the tick the time of the run counts from }
    { where the soldier was when he was armed (the first frame after the spawn), and until his run starts
      (RunStarts): where he was a tick ago; the place he left without a key at FallTick (0: he did not) and
      where he came to rest again (Rested), which took Fall ticks }
    ArmX, ArmY: Single;
    ArmSet: Boolean;
    LastX, LastY: Single;
    { where he was a tick ago while he played, whatever his run did }
    Seen: Boolean;
    SeenX, SeenY: Single;
    StandX, StandY: Single;
    Rested: Boolean;
    FallTick, Fall: LongInt;
    { the respawn the script told of, and the tick a run would have started far from it, 0 none }
    HasSpawn: Boolean;
    SpawnX, SpawnY: Single;
    SpawnTick, LateTick: LongInt;
    { the tick the last run left ST_RUNNING (the engine may still ask for its tape), and whether a SAVE
      run goes on through its loads (its tape is never cut short) }
    RunEnd: LongInt;
    SaveRun: Boolean;
    { the SAVE attempt has moved since its start (a full restart and a capture end it): only such an
      attempt keeps its tape through deaths and loads - a SAVE climber who stands idle keeps the short one }
    SaveBegun: Boolean;
  end;



const
  { why a save was refused (CL_SAVEFAIL, I[1]) }
  CSF_DEAD = 1;
  CSF_AIR = 2;
  CSF_MOVING = 3;
  CSF_FLAG = 4;
  CSF_TELE = 5;     { a teleport or a launch pad is still in progress }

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
{ the player spawned at X, Y (main.pas's OnAfterRespawn, also after a reset): the next move starts a run }
procedure ClimbLiveSpawn(Slot, Tick: LongInt; X, Y: Single);
{ the player captured the flag (ZS_Ev_Flag, in the script's handler): the clock of his run stops at
  this tick on the next HUD, before the engine heard of it }
procedure ClimbLiveCaptured(Slot, Tick: LongInt);
{ Transfer the tape's append cursor on shutdown and back on roster restore. }
function ClimbLiveTakeForReload(Slot: LongInt; out Saved: TLiveClimb): Boolean;
procedure ClimbLiveResume(Slot: LongInt; var Saved: TLiveClimb);
{ a join, a leave: the slot starts afresh }
procedure ClimbLiveForget(Slot: LongInt);
procedure ClimbLiveForgetAll;
{ ZS_Climb_Tick: the slots that pressed R since the last call (bit = slot - 1), then none }
function ClimbLiveTakeResets: LongInt;
{ the engine thread: check a save of the slot on the next frame (!s) }
procedure ClimbLiveRequestSave(Slot: LongInt);
{ the engine thread: the ticks FromTick..ToTick of the slot's tape for the replay of run RunId, sent
  back as CL_TAPE (I[1] = the run, the frames in Tape: I[3] of them from I[2] on) }
procedure ClimbLiveRequestTape(Slot, RunId, FromTick, ToTick: LongInt);
{ once a tick, first (ZS_Frame): the tapes asked for go to the engine }
procedure ClimbLiveTick(Tick: LongInt);
{ the engine thread: the checkpoints of the map that runs (circles, in their order); entering one sends
  CL_ZONE with its number }
procedure ClimbLiveSetZones(const X, Y, R: array of LongInt; Count: LongInt);
implementation

uses
  zs_climb_show, zs_tele;

const
  { the keys that start a run: moving, and a grenade (its blast boosts after the fuse) }
  MOVE_KEYS = MK_LEFT or MK_RIGHT or MK_UP or MK_JET or MK_NADE;
  { a soldier pushed this far from where he stands at the start has started (a grenade at his feet,
    another player's blast, a slide off the ledge) }
  START_PUSH_PIXELS = 4;
  { Most start points hang above the ground. Until he first comes to rest a soldier may fall, slide or be
    pushed without a key: the ticks of that belong to the run, but it does not start yet, so the standing
    after it is free. More pixels or ticks than these are a part of the way: the run started when he left
    his place. The tape keeps more than START_DROP_TICKS (IDLE_TAPE_TICKS). }
  START_DROP_PIXELS = 100;
  START_DROP_TICKS = 100;
  { at rest: so many ticks on the ground in a row and stopped by the game, which takes his speed away
    altogether (OnGround alone may still be that of the place before the respawn, and a slide begins slowly) }
  REST_TICKS = 3;
  REST_SPEED = 0.01;
  { further than any soldier moves in a tick (11 pixels a side): he was put there }
  START_JUMP_PIXELS = 40;
  { so far at once in the middle of a run it is a respawn his own game made, or seconds without a packet (CL_JUMPED) }
  AWAY_JUMP_PIXELS = 250;
  { for so many ticks the packets the player's game sent before it heard of his respawn may come in: they
    put him back where he was }
  LATE_TICKS = 30;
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
    replay starts at most START_DROP_TICKS before the first move, and an idle climber's tape does not
    grow to ReplayMaxMinutes }
  IDLE_TAPE_TICKS = 2 * 60;
  { an array of the tape this much larger than it needs is made smaller (a long run is over) }
  TAPE_SHRINK_FRAMES = 8 * 60 * 60;

type
  PTapeAsk = ^TTapeAsk;
  TTapeAsk = record
    Slot, RunId, FromTick, ToTick: LongInt;
    Next: PTapeAsk;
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
  TCheckpointSet = record
    Count: LongInt;
    X, Y, R: array[0..31] of LongInt;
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
  PendingTapes: Pointer = nil;
  { The engine publishes a whole set. The game thread continues to check its
    latest snapshot even when a new set is being published. }
  ZoneLock: TRTLCriticalSection;
  PublishedZones, ActiveZones: TCheckpointSet;
  ZonesChanged: LongInt = 0;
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
  E := NewEvent(zeClimb);
  E.Tick := Tick;
  E.Slot := Slot;
  E.S1 := Data;
  E.S2 := Weapons;
  E.S3 := Shots;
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
    (Style in [1,2,3,15..23,27]) and (Abs(X)<=1000000) and (Abs(Y)<=1000000) then begin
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
  P.TapeOutOfOrder := False;
  P.TapePublished := False;
end;

{ No append writes into a published range. When recycling a buffer's front,
  preserve the original storage until the last statistics event releases it. }
procedure CompactTape(var P: TLiveClimb; Capacity: LongInt);
var
  Fresh: TTapeFrameArray;
begin
  if P.TapePublished then begin
    SetLength(Fresh, Capacity);
    if P.TCount > 0 then Move(P.Tape[P.THead], Fresh[0], P.TCount * SizeOf(TTapeFrame));
    P.Tape := Fresh;
  end else begin
    if (P.TCount > 0) and (P.THead <> 0) then
      Move(P.Tape[P.THead], P.Tape[0], P.TCount * SizeOf(TTapeFrame));
    if Length(P.Tape) <> Capacity then SetLength(P.Tape, Capacity);
  end;
  P.THead := 0;
  P.TapePublished := False;
end;

{ the run of P is over at this tick (a reset, a death, a capture, a respawn) }
procedure EndRun(var P: TLiveClimb; Tick: LongInt);
begin
  if P.State = ST_RUNNING then
    P.RunEnd := Tick;
end;

procedure TapeAdd(var P: TLiveClimb; Tick: LongInt; const S: TMemSoldier; Extra: LongInt);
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
  if (P.State <> ST_RUNNING) and not (P.SaveRun and P.SaveBegun) and (Tick - P.RunEnd > OLD_TAPE_TICKS) and
     (Max_ > IDLE_TAPE_TICKS) then
  begin
    Max_ := IDLE_TAPE_TICKS;
    { an array grown by a long run goes back to a small one }
    if (P.TCount <= Max_) and (Length(P.Tape) > TAPE_SHRINK_FRAMES) then
      CompactTape(P, IDLE_TAPE_TICKS * 2 + 1024);
  end;
  if P.TCount >= Max_ then
  begin
    Inc(P.THead, P.TCount - Max_ + 1);
    P.TCount := Max_ - 1;
  end;
  if (P.THead > 0) and (P.THead >= Length(P.Tape) div 2) then
    CompactTape(P, Length(P.Tape));
  k := P.THead + P.TCount;
  if (P.TCount > 0) and (P.Tape[k-1].Tick > Tick) then P.TapeOutOfOrder := True;
  if k >= Length(P.Tape) then begin
    SetLength(P.Tape, Length(P.Tape) * 2 + 1024);
    P.TapePublished := False;
  end;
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
  F^.State := F^.State or Extra;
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
  while (First > P.THead) and (Last-First < 59) and (P.Tape[First].State and TF_JUMPS = 0)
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

{ Half-open indices into the contiguous live portion of the tape. }
function TickBound(const P: TLiveClimb; First, Limit, Tick: LongInt; After: Boolean): LongInt;
var
  Mid, Value: LongInt;
begin
  while First < Limit do begin
    Mid := First + (Limit - First) div 2;
    Value := P.Tape[Mid].Tick;
    if (Value < Tick) or (After and (Value = Tick)) then First := Mid + 1
    else Limit := Mid;
  end;
  Result := First;
end;

{ Pin the recorded range. The statistics thread copies only that range before
  encoding it. The game can keep appending further frames or replace the buffer. }
procedure TapeCut(var P: TLiveClimb; FromTick, ToTick: LongInt; var E: TZSEvent);
var
  a, b, Limit: LongInt;
begin
  if (P.TCount = 0) or (FromTick > ToTick) then Exit;
  Limit := P.THead + P.TCount;
  if P.TapeOutOfOrder then begin
    a := P.THead;
    while (a < Limit) and (P.Tape[a].Tick < FromTick) do Inc(a);
    b := a;
    while (b < Limit) and (P.Tape[b].Tick <= ToTick) do Inc(b);
  end else begin
    a := TickBound(P, P.THead, Limit, FromTick, False);
    b := TickBound(P, a, Limit, ToTick, True);
  end;
  if b > a then
  begin
    E.Tape := P.Tape;
    E.I[2] := a;
    E.I[3] := b - a;
    P.TapePublished := True;
  end;
end;

{ a save on this soldier: the place, or why not }
procedure TrySave(Slot, Tick: LongInt; const S: TMemSoldier; Playing: Boolean);
var
  Lim: Single;
begin
  if not Playing then
    Send(CL_SAVEFAIL, Slot, Tick, CSF_DEAD, S.X, S.Y)
  else if TeleBusy(Slot) then
    { the place of a soldier just moved may still be the one of his game's late packets }
    Send(CL_SAVEFAIL, Slot, Tick, CSF_TELE, S.X, S.Y)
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

procedure RefreshZones;
begin
  if ZonesChanged = 0 then Exit;
  if TryEnterCriticalSection(ZoneLock) = 0 then Exit;
  try
    ActiveZones := PublishedZones;
    InterlockedExchange(ZonesChanged, 0);
  finally
    LeaveCriticalSection(ZoneLock);
  end;
end;

{ entering a checkpoint: once, until the soldier leaves it }
procedure CheckZones(Slot, Tick: LongInt; const S: TMemSoldier);
var
  k: LongInt;
  DX, DY: Single;
  Bit, InsideZones: LongWord;
begin
  InsideZones := 0;
  for k := 0 to ActiveZones.Count - 1 do
  begin
    DX := S.X - ActiveZones.X[k];
    DY := S.Y - ActiveZones.Y[k];
    if DX * DX + DY * DY <= Single(ActiveZones.R[k]) * ActiveZones.R[k] then
    begin
      Bit := LongWord(1) shl k;
      InsideZones := InsideZones or Bit;
      if L[Slot].InZones and Bit = 0 then
        Send(CL_ZONE, Slot, Tick, k, S.X, S.Y);
    end;
  end;
  L[Slot].InZones := InsideZones;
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
      PublishedZones.X[k] := X[k];
      PublishedZones.Y[k] := Y[k];
      PublishedZones.R[k] := R[k];
    end;
    PublishedZones.Count := Count;
    InterlockedExchange(ZonesChanged, 1);
  finally
    LeaveCriticalSection(ZoneLock);
  end;
end;

{ An armed soldier in this tick: True when his run starts. Key: he moves himself (a movement key, a tunnel or a
  pad); Told: zs_tele moved him since the last tick. Back: so many ticks before this one are in the time of the
  run as well: all since he left the start, without those he rested in. }
function RunStarts(var P: TLiveClimb; Tick: LongInt; const S: TMemSoldier; Key, Told: Boolean; out Back: LongInt): Boolean;

  function Off(X, Y, Pixels: Single): Boolean;
  begin
    Result := Sqr(S.X - X) + Sqr(S.Y - Y) > Sqr(Pixels);
  end;

var
  Late: Boolean;
begin
  Late := P.HasSpawn and (Tick - P.SpawnTick <= LATE_TICKS);
  { put somewhere else, or back at the start after a late packet (a step sideways that his speed does not
    explain): everything counts from here }
  if P.ArmSet and not Told and (Off(P.LastX, P.LastY, START_JUMP_PIXELS) or
     Late and (Abs(S.X - P.SpawnX) <= START_PUSH_PIXELS) and (Abs(S.X - P.LastX) > Abs(S.VX) + START_PUSH_PIXELS)) then
  begin
    P.ArmSet := False;
    P.GroundTicks := Ord(S.OnGround);
  end;
  P.LastX := S.X;
  P.LastY := S.Y;
  if not P.ArmSet then
  begin
    P.ArmSet := True;
    P.ArmX := S.X;
    P.ArmY := S.Y;
    P.StandX := S.X;
    P.StandY := S.Y;
    P.Rested := False;
    P.FallTick := 0;
    P.Fall := 0;
    P.LateTick := 0;
  end;
  { off the place he rested at: his own game, which heard of the respawn later than the server let him fall, has
    him still in the air. A push has speed, and starts the run once no late packet can come }
  if P.Rested and Off(P.StandX, P.StandY, START_PUSH_PIXELS) and (Late or (Sqr(S.VX) + Sqr(S.VY) < 1)) then
  begin
    P.Rested := False;
    P.FallTick := Tick - P.Fall;
  end;
  if not P.Rested then
  begin
    if (P.FallTick = 0) and Off(P.StandX, P.StandY, START_PUSH_PIXELS) then
      P.FallTick := Tick;
    if (P.GroundTicks >= REST_TICKS) and (Sqr(S.VX) + Sqr(S.VY) < Sqr(REST_SPEED)) then
    begin
      P.Rested := True;
      if P.FallTick <> 0 then
        P.Fall := Tick - P.FallTick;
      P.StandX := S.X;
      P.StandY := S.Y;
    end;
  end;
  if P.Rested then
    Back := P.Fall
  else if P.FallTick <> 0 then
    Back := Tick - P.FallTick
  else
    Back := 0;
  Result := Key or Off(P.ArmX, P.ArmY, START_DROP_PIXELS) or (not P.Rested and (Back >= START_DROP_TICKS)) or
    (P.Rested and Off(P.StandX, P.StandY, START_PUSH_PIXELS));
  { far from his respawn right after it: a late packet, unless he is still there when those must be over }
  if Late and Off(P.SpawnX, P.SpawnY, START_DROP_PIXELS) then
  begin
    if Result and (P.LateTick = 0) then
      P.LateTick := Tick - Back;
    Result := False;
  end
  else if P.LateTick <> 0 then
  begin
    Back := Tick - P.LateTick;
    Result := True;
  end;
end;

procedure ClimbLiveFrame(Slot, Tick: LongInt; const S: TMemSoldier);
var
  P: ^TLiveClimb;
  Playing, Asked, Tele: Boolean;
  Keys, Mark, Back: LongInt;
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
  if not P^.SaveRun then
    P^.SaveBegun := False;
  { the first frame after a move or a velocity of zs_tele }
  Mark := 0;
  if TeleTakeMark(Slot) then
    Mark := TF_TELE;
  if Playing then
  begin
    TapeAdd(P^, Tick, S, Mark);
    if (ClimbWebFrames <> 0) and S.Human then begin
      with WebLoadout[Slot,LongWord(Tick) mod 60] do begin
        Weapon:=Byte(S.W); Secondary:=Byte(S.SW); Ammo:=Byte(S.A);
      end;
      { Each player publishes four times a second. Spread the 32 slots over
        that interval so at most three frame windows are copied in one tick. }
      if LongWord(Tick) mod 15 = LongWord(Slot) mod 15 then PublishFrames(Slot,Tick,P^);
    end;
  end;
  RefreshZones;
  if Playing and (ActiveZones.Count > 0) then
    CheckZones(Slot, Tick, S)
  else
    P^.InZones := 0;
  if not Playing then
  begin
    TeleFrame(Slot, Tick, S, False);
    if P^.LastAlive and (P^.State = ST_RUNNING) then
    begin
      Send(CL_DEATH, Slot, Tick, 0, S.X, S.Y);
      { the clock stops in this tick (a PURE run: a SAVE run goes on from the save) }
      ShowRunStopped(Slot, Tick, True);
    end;
    EndRun(P^, Tick);
    P^.State := ST_IDLE;
    P^.LastAlive := False;
    P^.Seen := False;
    P^.LastKeys := Keys;
    if P^.RLatched then
    begin
      { ResetMethod = kill: an R still held counts from the respawn on, as after any other reset }
      P^.RDownTick := Tick;
      P^.ResetTick := Tick;
    end
    else
      P^.HoldSent := True;
    ShowOwner(Slot, False, 0);
    Exit;
  end;
  { alive again without a spawn the script saw (a respawn of the server it did not report) }
  if not P^.LastAlive and (P^.State = ST_IDLE) then
  begin
    P^.State := ST_ARMED;
    P^.ArmSet := False;
    P^.HasSpawn := False;
  end;
  P^.LastAlive := True;
  { he left the map, and his own game put him at a start before the server saw it: the engine knows the starts }
  if P^.Seen and (Mark = 0) and (Tick - P^.ResetTick > LATE_TICKS) and
     (not P^.HasSpawn or (Tick - P^.SpawnTick > LATE_TICKS)) and
     (Sqr(S.X - P^.SeenX) + Sqr(S.Y - P^.SeenY) > Sqr(AWAY_JUMP_PIXELS)) then
    Send(CL_JUMPED, Slot, Tick, 0, S.X, S.Y);
  P^.Seen := True;
  P^.SeenX := S.X;
  P^.SeenY := S.Y;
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
      { R wins over a teleport of this tick }
      TeleCancel(Slot, Tick);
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
      P^.SaveBegun := False;
      Send(CL_FULLRESET, Slot, Tick, 0, S.X, S.Y);
    end;
  end;
  { a tunnel or a pad: main.pas carries it out after this frame, so an armed run starts here }
  Tele := TeleFrame(Slot, Tick, S, True);
  if (P^.State = ST_ARMED) and RunStarts(P^, Tick, S, Tele or (Keys and MOVE_KEYS <> 0), Mark <> 0, Back) then
  begin
    P^.State := ST_RUNNING;
    P^.RunStart := Tick - Back;
    { the checkpoints around the start are entered with the run: the next frame tells of them }
    P^.InZones := 0;
    if P^.SaveRun then
      P^.SaveBegun := True;
    { where he was armed: the start of a run is checked against the start of the map }
    Send(CL_START, Slot, Tick, Back, P^.ArmX, P^.ArmY);
    { the clock runs from this tick on, before the engine heard of it }
    ShowRunStarted(Slot, Tick, Back, True);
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
  RefreshZones;
  if (L[Slot].State = ST_RUNNING) and (ActiveZones.Count = 0) then
    ShowRunCaptured(Slot, Tick, False);
  EndRun(L[Slot], Tick);
  { the SAVE attempt is over with its capture (its tape stays OLD_TAPE_TICKS for the engine) }
  L[Slot].SaveBegun := False;
end;

procedure ClimbLiveSpawn(Slot, Tick: LongInt; X, Y: Single);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  { what a spawn means for a run that goes on (a death in SAVE mode, a respawn of another script) is
    the engine's: it hears the spawn itself }
  EndRun(L[Slot], Tick);
  L[Slot].State := ST_ARMED;
  L[Slot].ArmSet := False;
  L[Slot].HasSpawn := True;
  L[Slot].SpawnX := X;
  L[Slot].SpawnY := Y;
  L[Slot].SpawnTick := Tick;
  L[Slot].Seen := False;
  L[Slot].LastAlive := True;
  L[Slot].GroundTicks := 0;
  L[Slot].SpawnMark := True;
  L[Slot].InZones := 0;
  TeleSpawn(Slot, Tick);
end;

function ClimbLiveTakeForReload(Slot: LongInt; out Saved: TLiveClimb): Boolean;
begin
  Result := (L[Slot].State = ST_RUNNING) and L[Slot].LastAlive and (L[Slot].TCount > 0);
  if Result then begin
    Saved := L[Slot];
    TapeClear(L[Slot]);
  end;
end;

procedure ClimbLiveResume(Slot: LongInt; var Saved: TLiveClimb);
begin
  L[Slot] := Saved;
  ClimbSlotSave[Slot] := Ord(Saved.SaveRun);
  TapeClear(Saved);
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
  L[Slot].HasSpawn := False;
  L[Slot].Seen := False;
  L[Slot].InZones := 0;
  L[Slot].RunEnd := 0;
  L[Slot].SaveRun := False;
  L[Slot].SaveBegun := False;
  if L[Slot].TCount > 0 then
  begin
    OldTape[Slot].Tape := L[Slot].Tape;
    OldTape[Slot].THead := L[Slot].THead;
    OldTape[Slot].TCount := L[Slot].TCount;
    OldTape[Slot].TapeOutOfOrder := L[Slot].TapeOutOfOrder;
    OldUntil[Slot] := Int64(LastTick) + OLD_TAPE_TICKS;
    if (NextOldExpiry = 0) or (OldUntil[Slot] < NextOldExpiry) then NextOldExpiry := OldUntil[Slot];
  end;
  TapeClear(L[Slot]);
  ShowForget(Slot);
  InterLockedExchange(SaveAsked[Slot], 0);
  Resets := Resets and not LongInt(LongWord(1) shl (Slot - 1));
  TeleForget(Slot);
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
    ActiveZones.Count := 0;
    PublishedZones.Count := 0;
    InterlockedExchange(ZonesChanged, 0);
  finally
    LeaveCriticalSection(ZoneLock);
  end;
  { the objects were the old map's: the engine publishes the new ones }
  TeleClearAll;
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
var
  Request: PTapeAsk;
  Prior: Pointer;
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  New(Request);
  Request^.Slot := Slot;
  Request^.RunId := RunId;
  Request^.FromTick := FromTick;
  Request^.ToTick := ToTick;
  { The engine publishes a fully initialized node. Only this producer adds nodes;
    a concurrent game tick can only detach the entire list. }
  repeat
    Prior := InterlockedCompareExchange(PendingTapes, nil, nil);
    Request^.Next := Prior;
  until InterlockedCompareExchange(PendingTapes, Pointer(Request), Prior) = Prior;
end;

procedure FlushTapeRequests(Tick: LongInt; Deliver: Boolean);
var
  List, Ordered, Request: PTapeAsk;
  E: TZSEvent;
begin
  List := InterlockedExchange(PendingTapes, nil);
  Ordered := nil;
  while List <> nil do begin
    Request := List;
    List := Request^.Next;
    Request^.Next := Ordered;
    Ordered := Request;
  end;
  try
    while Ordered <> nil do begin
      Request := Ordered;
      if Deliver and Assigned(ClimbPush) then begin
        E := NewEvent(zeClimb);
        E.I[0] := CL_TAPE;
        E.I[1] := Request^.RunId;
        E.Slot := Request^.Slot;
        E.Tick := Tick;
        TapeCut(L[E.Slot], Request^.FromTick, Request^.ToTick, E);
        if (E.Tape = nil) and (Tick < OldUntil[E.Slot]) then
          TapeCut(OldTape[E.Slot], Request^.FromTick, Request^.ToTick, E);
        ClimbPush(E);
      end;
      Ordered := Request^.Next;
      Dispose(Request);
    end;
  finally
    while Ordered <> nil do begin
      Request := Ordered; Ordered := Ordered^.Next; Dispose(Request);
    end;
  end;
end;

procedure ClimbLiveTick(Tick: LongInt);
var
  k: LongInt;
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
  if PendingTapes <> nil then FlushTapeRequests(Tick, True);
end;

initialization
  InitCriticalSection(ZoneLock);

finalization
  FlushTapeRequests(0, False);
  DoneCriticalSection(ZoneLock);

end.
