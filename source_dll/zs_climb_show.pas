unit zs_climb_show;

{ [Climb] What the climbers see, made on the game thread in every tick from the ticks of the server.
  main.pas draws it right after ZS_Climb_Tick (ZS_Climb_Marks, ZS_Climb_Mark, ZS_Climb_MarkText):

  - the HUD line with the running time (m:ss.mmm): the engine publishes the line of a player - his
    mode, best and the record - and the tick his run started; the time itself is counted here, from
    the tick of the server, and sent whenever the time it shows changes (every ClimbHudTicks, in step
    with the start). Between two sends the client keeps the text as it is: Soldat has no text that
    counts by itself. What the game thread sees itself - the first move, R, a death (PURE runs) and
    the capture (any run) - moves the clock in the very tick it happens, before the engine heard of
    it: that foretold state holds until the engine has handled the tick (ShowHudAck), or a second;
  - the race marker (!race): "WR" or "PB" where the record (the best) was as many ticks into its run;
  - the trail (!trail): dots every few pixels along the way of the record. A window of ClimbTrailPool
    dots moves with the player - a few behind him, the rest ahead - so the dots lie close together
    wherever he is, with few layers of WorldText;
  - the ghost: a dummy bot runs the record. Where its soldier can be written (zs_mem, the bot bound),
    every tick its place, speed, keys and aim of the record go into the server's memory before the
    server moves the soldiers: the server moves it one step and sends it as any bot - the way of the
    record to the pixel, with the steps and jumps of its keys, and no forced position. Else main.pas
    plays the keys and puts it back on the way when it strayed further than ClimbGhostSnap pixels. Its
    run ends before it comes near the flag it could take (the guards the engine sets).

  The engine thread sets what is shown under ShowLock; the game thread copies it when its version
  changed. Everything else here belongs to the game thread. }

{$mode objfpc}{$H+}

interface

uses
  zs_climb_replay;

type
  TRacePoint = record
    X, Y: Single;
  end;
  { a run as points: the place every Step ticks from its first move (a path), or every few pixels
    of its way (the dots of a trail); Run = the run it was made from }
  TRacePath = record
    Step, Run: LongInt;
    P: array of TRacePoint;
  end;

const
  { the kinds of a mark (ZS_Climb_Mark, field 3) }
  MARK_WR = 1;
  MARK_PB = 2;
  MARK_GHOST = 3;
  MARK_HUD = 4;
  MARK_TRAIL = 5;
  { HudLayout = split: the running time, a BigText on a layer of its own (as MARK_HUD) }
  MARK_TIMER = 6;
  { !replay: the line of the replay for the player who watches it (a BigText, as MARK_HUD) }
  MARK_REPLAY = 7;
  MARK_DISMISS = 8;
  { the bots that run replays (field 0 of a MARK_GHOST): the record of the map over and over (/climb_ghost),
    and the replay a player asked for (!replay, !ghost) }
  GHOST_TRACKS = 2;
  TRACK_WR = 0;
  TRACK_REPLAY = 1;
  { how the replay bot runs: off, the replay over and over (!replay), or along the run of its player,
    starting with his first move and back at the start when he starts again (!ghost) }
  REPLAY_OFF = 0;
  REPLAY_LOOP = 1;
  REPLAY_RACE = 2;
  { what a race marker or a trail follows }
  RACE_WR = 1;
  RACE_PB = 2;
  RACE_GHOST = MARK_GHOST;
  { what the game thread may foretell of the clock of a slot (ShowSetHudPredict): nothing (a coop map:
    the clock is the team's), only a capture (SAVE: a load goes on with the run), everything (PURE) }
  HUD_PRED_NONE = 0;
  HUD_PRED_CAPTURE = 1;
  HUD_PRED_ALL = 2;
  { the ghost stands at the start this long before it runs again }
  GHOST_WAIT_TICKS = 120;
  { it looks this far ahead in the record for the flag }
  GHOST_LOOK_TICKS = 30;
  TRAIL_POOL_MAX = 60;
  MARK_MAX = 255;
  { the highest layer a text of the client takes (its layers are a byte; 255 is kept free) }
  TEXT_LAYER_MAX = 254;
  { a clock foretold by the game thread waits this long at most for the engine }
  PRED_MAX_TICKS = 60;

var
  { the settings, published by the engine }
  ClimbRaceTicks: LongInt = 6;          { a race marker moves this often }
  ClimbHudTicks: LongInt = 3;           { a running time is sent this often }
  ClimbHudDigits: LongInt = 3;          { 3 = m:ss.mmm, 1 = m:ss.t, 0 = m:ss }
  ClimbHudKeepTicks: LongInt = 600;     { a line that does not change is sent again after this }
  ClimbHudLayer: LongInt = 1;
  ClimbHudX: LongInt = 10;
  ClimbHudY: LongInt = 380;
  ClimbHudColor: LongInt = $FFFFFF;
  ClimbHudScale: Single = 0.07;
  ClimbWtLayer: LongInt = 200;          { the race marker; the dots take the layers above it }
  ClimbTrailPool: LongInt = 40;         { dots shown at once }
  ClimbTrailBehind: LongInt = 4;        { of them behind the player }
  ClimbTrailHoldTicks: LongInt = 1800;  { a dot stays this long, then it is sent again }
  ClimbTrailScale: Single = 0.3;
  ClimbGhostSnap: LongInt = 24;
  ClimbGuardRadius: LongInt = 90;
  { [Climb] HudLayout = split: the running time on a layer of its own (Timer*), big; the line of the mode,
    best and record (Hud*) small and sent only when it changes. 0 = one line, the time in it }
  ClimbHudSplit: LongInt = 0;
  ClimbTimerLayer: LongInt = 16;
  ClimbTimerX: LongInt = 20;
  ClimbTimerY: LongInt = 412;
  ClimbTimerScale: Single = 0.045;
  ClimbTimerColor: LongInt = $FFFFFF;
  { the race marker and the dots of a trail: the scale of the marker, the colours of both }
  ClimbRaceScale: Single = 0.12;
  ClimbRaceColorWR: LongInt = $FF00FF;
  ClimbRaceColorPB: LongInt = $00FFFF;
  ClimbTrailColorWR: LongInt = $FF66FF;
  ClimbTrailColorPB: LongInt = $66FFFF;
  { the slot of the ghost bot whose soldier is written directly (main.pas, ZS_Climb_GhostSlot); 0 = none }
  ClimbGhostSlot: LongInt = 0;
  { the same for the replay bot (ZS_Climb_GhostTrack 1) }
  ClimbReplaySlot: LongInt = 0;
  { the line of the replay (!replay) for its player: its layer ([Climb] NoteLayer + 2), height, size, colour }
  ClimbReplayLayer: LongInt = 19;
  ClimbReplayY: LongInt = 360;
  ClimbReplayScale: Single = 0.045;
  ClimbReplayColor: LongInt = $FFFFFF;
  { soldat.ini T1_Delta: how often (ticks) the server may send the moves of a bot }
  ClimbNetDelta: LongInt = 4;

{ the engine thread }
procedure ShowSetHud(Slot: LongInt; Show, Running: Boolean; StartTick, FrozenTicks: LongInt; const Head, Tail: AnsiString);
{ what the game thread may foretell of the clock of the slot (HUD_PRED_*): from the start, R and a death
  it sees only for a PURE climber (a SAVE run goes on through a load), nothing on a coop map (the clock
  is the team's) }
procedure ShowSetHudPredict(Slot, Mode: LongInt);
{ the engine has handled the events of the slot up to this tick: its HUD is right again }
procedure ShowHudAck(Slot, Tick: LongInt);
{ the colour of the running time of the slot (a checkpoint ahead of or behind the best, a record);
  0 = TimerColor. A clock the game thread foretold (a new run, a reset) shows TimerColor }
procedure ShowSetTimerTint(Slot, Color: LongInt);
procedure ShowSetRace(Slot, Kind: LongInt; const Path: TRacePath);
procedure ShowSetTrail(Slot, Kind: LongInt; const Dots: TRacePath);
function BotEnd(const F: TTapeFrameArray): LongInt;
procedure ShowLiveFlags(Mask: LongInt; RedX, RedY, BlueX, BlueY: Single);
procedure ShowSetGhost(const Frames: TTapeFrameArray);
procedure ShowSetBotSlot(Track, Slot: LongInt);
{ the replay bot: the frames it runs for the player Owner, how (REPLAY_*), and the title of its line
  (REPLAY_LOOP); REPLAY_OFF = none }
procedure ShowSetReplay(Owner, Mode: LongInt; const Frames: TTapeFrameArray; const Title: AnsiString);
{ !replay pause: the replay bot holds where it is }
procedure ShowSetReplayPause(On: Boolean);
{ how often the replay bot ran its replay to the end since ShowSetReplay (REPLAY_LOOP) }
function ShowReplayLoops: LongInt;
{ the places the ghost must not come near (the flag it could take), each until a tick (0 = always) }
procedure ShowSetGuards(const X, Y: array of Single; const Expire: array of LongInt; Count: LongInt);

{ the game thread: first in every tick (the marks of the tick before are gone), then once for every
  human read from memory, and when a slot is left }
procedure ShowTick(Tick: LongInt);
{ After all live frames: the race bot uses its owner's state from this very tick. }
procedure ShowRaceBot(Tick: LongInt);
procedure ShowFrame(Slot, Tick: LongInt; X, Y: Single; Alive, Running: Boolean; RunStart: LongInt);
{ the run of a slot after its frame of this tick (zs_climb_live): the replay bot of !ghost follows it }
procedure ShowOwner(Slot: LongInt; Running: Boolean; RunStart: LongInt);
procedure ShowForget(Slot: LongInt);
{ a map change: the ghost and its guards were the old map's }
procedure ShowForgetAll;
{ the game thread, in the tick it happened: the first move of a run, R or a death, the capture of the
  flag. Now = the HUD goes out with the marks of this tick (from ZS_Frame), else with the next tick's
  (an event handler of the script between two ticks) }
procedure ShowRunStarted(Slot, Tick: LongInt; Now: Boolean);
procedure ShowRunStopped(Slot, Tick: LongInt; Now: Boolean);
procedure ShowRunCaptured(Slot, Tick: LongInt; Now: Boolean);

function ShowMarkCount: LongInt;
{ 0 the slot (0 = the ghost), 1 x, 2 y, 3 the kind; the ghost: 4, 5 its speed x 100, 6 its keys (MK_*),
  7, 8 its aim, 9 1 = put it there now, 10 the distance it may stray; a HUD text (the line, and with
  HudLayout = split the running time on a layer of its own): 4 the scale x 10000, 6 the layer, 7 the
  ticks it stays, 8 the colour (text: ShowMarkText); a race marker: 4 the scale x 10000, 7 the ticks it
  stays, 8 the colour; a dot of the trail: 4 the scale x 10000, 6 the layer, 7 the ticks it stays,
  8 1 = take it away, 9 what it follows (MARK_WR, MARK_PB), 10 the colour }
function ShowMark(k, Field: LongInt): LongInt;
function ShowMarkText(k: LongInt): AnsiString;

{ a path from the frames of a tape: the place every Step ticks from the first frame }
function ClimbRacePath(const F: TTapeFrameArray; Step, Run: LongInt): TRacePath;
{ the place on a path Ticks after its start (the last place after its end) }
function ClimbPathAt(const Path: TRacePath; Ticks: LongInt): TRacePoint;
{ the dots of a trail: a point every Spacing pixels of the way of a path }
function ClimbTrailDots(const Path: TRacePath; Spacing: Single): TRacePath;
{ the time of a HUD: m:ss.mmm (Digits 3), m:ss.t (1), m:ss (0) }
function ClimbClock(Ticks, Digits: LongInt): AnsiString;
{ the layers of the race marker and of the dots of a trail (Pool of them above it): moved down so that
  the last dot stays within TEXT_LAYER_MAX }
function ClimbTextLayer(WtLayer, Pool: LongInt): LongInt;

implementation

uses
  SysUtils, Math, zs_mem;

const
  TICK_RATE = 60;
  GHOST_KEYS = MK_LEFT or MK_RIGHT or MK_UP or MK_CROUCH or MK_JET or MK_PRONE;
  { WorldText is drawn from its top left corner, its font 128 x the scale pixels of the world high.
    A "." of it has its middle about 0.12 of that from the left and 0.74 from the top; "WR" is about
    1.35 of it wide. The place of a soldier is about his waist, his head 12 pixels higher. }
  DOT_DX = 0.12 * 128;
  DOT_DY = 0.74 * 128;
  { the clock foretold by the game thread (THud.Pred) }
  PRED_START = 1;
  PRED_STOP = 2;
  PRED_CAP = 3;

type
  TMark = record
    Slot, X, Y, Kind: LongInt;
    F: array[4..11] of LongInt;
    Text: AnsiString;
  end;

  { the HUD line of a slot as the engine published it (Pub*) and as the game thread uses it }
  THud = record
    PubVer: LongInt;
    PubShow, PubRunning: Boolean;
    PubStart, PubFrozen: LongInt;
    PubHead, PubTail: AnsiString;
    { single words the engine writes alone: what may be foretold (HUD_PRED_*), the last tick of the
      slot's events it handled (ShowHudAck) }
    PubPredict: LongInt;
    PubAck: LongInt;
    PubTint: LongInt;
    { the game thread }
    Ver: LongInt;
    Show, Running, Shown: Boolean;
    Start, Frozen, Next: LongInt;
    Head, Tail: AnsiString;
    { what the game thread foretold (PRED_*) at which tick, and the start of the run it captured }
    Pred, PredTick, PredStart: LongInt;
    { the text sent last and when (the line; with HudLayout = split the line of the mode, best and record) }
    LastText: AnsiString;
    LastSent: LongInt;
    { HudLayout = split: the running time sent last, when, in which colour; the colour wanted now }
    LastTimer: AnsiString;
    LastTimerSent, LastTimerColor, Tint: LongInt;
    { the layout the texts were sent in (a change of HudLayout takes the old texts away) }
    SplitShown: LongInt;
  end;
  PHud = ^THud;

  TTrailBox = record
    MinX, MinY, MaxX, MaxY: Single;
  end;
  TTrailIndex = array of TTrailBox;
  TSlotShow = record
    { the race marker }
    RaceVer, RaceUsed: LongInt;
    RaceKind: LongInt;
    RacePath: TRacePath;
    NextMark: LongInt;
    { the trail }
    TrailVer, TrailUsed: LongInt;
    TrailKind: LongInt;
    Dots: TRacePath;
    DotIndex: TTrailIndex;
    Layer: array[0..TRAIL_POOL_MAX - 1] of LongInt;   { the dot a layer shows, -1 = none }
    SentAt: array[0..TRAIL_POOL_MAX - 1] of LongInt;
    NextTrail: LongInt;
  end;

var
  ShowLock: TRTLCriticalSection;
  Hud: array[1..32] of THud;
  { set under ShowLock: the race and the trail of a slot (Pub), copied by the game thread }
  PubRaceVer, PubTrailVer: array[1..32] of LongInt;
  PubRaceKind, PubTrailKind: array[1..32] of LongInt;
  PubRace, PubTrail: array[1..32] of TRacePath;
  PubDotIndex: array[1..32] of TTrailIndex;
  SS: array[1..32] of TSlotShow;
  { the ghost }
  PubGhostVer: LongInt = 0;
  PubGhostEnd, PubRpEnd: LongInt;
  WrProtection, ReplayProtection: TReplayProtection;
  LiveFlagMask: LongInt;
  LiveFlagX, LiveFlagY: array[0..1] of Single;
  RpSafeEnd: LongInt;
  PubGhost: TTapeFrameArray;
  GhostVer: LongInt = 0;
  Ghost: TTapeFrameArray;
  GhostIdx: LongInt = 0;
  GhostWait: LongInt = 0;
  { Last safe frame when native protection is unavailable. }
  GhostEnd: LongInt = 0;
  { the replay bot: as the engine set it (under ShowLock), and the game thread's copy }
  PubRpVer: LongInt = 0;
  PubRpOwner, PubRpMode: LongInt;
  PubRpFrames: TTapeFrameArray;
  PubRpTitle: AnsiString;
  RpVer: LongInt = 0;
  RpOwner: LongInt = 0;
  RpMode: LongInt = REPLAY_OFF;
  RpFrames: TTapeFrameArray;
  RpTitle: AnsiString;
  RpIdx: LongInt = 0;
  RpElapsed: Int64 = 0;       { negative during the wait before a theatre loop }
  RpLastTick: LongInt = 0;
  RpEnd: LongInt = 0;
  RpPaused: LongInt = 0;
  RpWasPaused: Boolean = False;
  RpLoops: LongInt = 0;
  { REPLAY_RACE: the run of the owner as the game thread saw it (ShowOwner) }
  RpOwnerRunning: Boolean = False;
  RpOwnerStart: LongInt = 0;
  RpGuarded: Boolean = False;
  { the line of the replay sent last, and when }
  RpLine: AnsiString;
  RpLineSent: LongInt = 0;
  RpLineShown: Boolean = False;
  { the guards as the engine set them (under ShowLock), and the game thread's copy }
  GuardX, GuardY: array[0..7] of Single;
  GuardUntil: array[0..7] of LongInt;
  GuardCount: LongInt = 0;
  GuardVer: LongInt = 0;
  MyGuardX, MyGuardY: array[0..7] of Single;
  MyGuardUntil: array[0..7] of LongInt;
  MyGuardCount: LongInt = 0;
  MyGuardVer: LongInt = 0;
  { the marks of this tick }
  Marks: array[0..MARK_MAX] of TMark;
  MarkCount: LongInt = 0;

function ClimbClock(Ticks, Digits: LongInt): AnsiString;
var
  Ms, Sec: Int64;
begin
  if Ticks < 0 then
    Ticks := 0;
  { rounded as the times of the finishes (FormatClimbTicks) }
  Ms := (Int64(Ticks) * 1000 + TICK_RATE div 2) div TICK_RATE;
  Sec := Ms div 1000;
  Result := Format('%d:%.2d', [Sec div 60, Sec mod 60]);
  if Digits >= 3 then
    Result := Result + Format('.%.3d', [Ms mod 1000])
  else if Digits >= 1 then
    Result := Result + Format('.%d', [(Ms mod 1000) div 100]);
end;

function ClimbTextLayer(WtLayer, Pool: LongInt): LongInt;
begin
  Pool := EnsureRange(Pool, 0, TRAIL_POOL_MAX);
  Result := EnsureRange(WtLayer, 1, TEXT_LAYER_MAX - Pool);
end;

function NewMark(Slot, Kind: LongInt; X, Y: Single): LongInt;
var
  k: LongInt;
begin
  Result := -1;
  if MarkCount > MARK_MAX then
    Exit;
  Result := MarkCount;
  Marks[Result].Slot := Slot;
  Marks[Result].Kind := Kind;
  Marks[Result].X := Round(X);
  Marks[Result].Y := Round(Y);
  for k := 4 to 11 do
    Marks[Result].F[k] := 0;
  Marks[Result].Text := '';
  Inc(MarkCount);
end;

{ ---------------- paths ---------------- }

function ClimbPathAt(const Path: TRacePath; Ticks: LongInt): TRacePoint;
var
  i, n: LongInt;
  W: Single;
begin
  n := Length(Path.P);
  if n = 0 then
  begin
    Result.X := 0;
    Result.Y := 0;
    Exit;
  end;
  if Ticks < 0 then
    Ticks := 0;
  i := Ticks div Path.Step;
  if i >= n - 1 then
    Exit(Path.P[n - 1]);
  W := (Ticks mod Path.Step) / Path.Step;
  Result.X := Path.P[i].X + (Path.P[i + 1].X - Path.P[i].X) * W;
  Result.Y := Path.P[i].Y + (Path.P[i + 1].Y - Path.P[i].Y) * W;
end;

function ClimbRacePath(const F: TTapeFrameArray; Step, Run: LongInt): TRacePath;
var
  n, k, j, T0, Want: LongInt;
  W: Single;
begin
  Result.Step := Step;
  Result.Run := Run;
  Result.P := nil;
  if (Length(F) = 0) or (Step < 1) then
    Exit;
  T0 := F[0].Tick;
  n := (F[High(F)].Tick - T0) div Step + 1;
  SetLength(Result.P, n);
  j := 0;
  for k := 0 to n - 1 do
  begin
    Want := T0 + k * Step;
    while (j < High(F)) and (F[j + 1].Tick <= Want) do
      Inc(j);
    { between two frames (a tape has every tick, a gap is bridged) }
    if (j < High(F)) and (F[j + 1].Tick > F[j].Tick) and (Want > F[j].Tick) then
    begin
      W := (Want - F[j].Tick) / (F[j + 1].Tick - F[j].Tick);
      Result.P[k].X := F[j].X + (F[j + 1].X - F[j].X) * W;
      Result.P[k].Y := F[j].Y + (F[j + 1].Y - F[j].Y) * W;
    end
    else
    begin
      Result.P[k].X := F[j].X;
      Result.P[k].Y := F[j].Y;
    end;
  end;
end;

function ClimbTrailDots(const Path: TRacePath; Spacing: Single): TRacePath;
var
  k, n: LongInt;
  D, Walked, Next, W: Single;
begin
  Result.Step := 0;
  Result.Run := Path.Run;
  Result.P := nil;
  if (Length(Path.P) < 2) or (Spacing < 1) then
    Exit;
  SetLength(Result.P, 64);
  n := 0;
  Result.P[0] := Path.P[0];
  n := 1;
  Walked := 0;
  Next := Spacing;
  for k := 1 to High(Path.P) do
  begin
    D := Sqrt(Sqr(Path.P[k].X - Path.P[k - 1].X) + Sqr(Path.P[k].Y - Path.P[k - 1].Y));
    { a jump of the recording (a respawn) is no way }
    if D > 200 then
    begin
      Walked := 0;
      Next := Spacing;
      Continue;
    end;
    while (D > 0) and (Walked + D >= Next) do
    begin
      W := (Next - Walked) / D;
      if n >= Length(Result.P) then
        SetLength(Result.P, n * 2);
      Result.P[n].X := Path.P[k - 1].X + (Path.P[k].X - Path.P[k - 1].X) * W;
      Result.P[n].Y := Path.P[k - 1].Y + (Path.P[k].Y - Path.P[k - 1].Y) * W;
      Inc(n);
      Next := Next + Spacing;
    end;
    Walked := Walked + D;
  end;
  SetLength(Result.P, n);
end;

{ ---------------- the engine thread ---------------- }

procedure ShowSetHud(Slot: LongInt; Show, Running: Boolean; StartTick, FrozenTicks: LongInt; const Head, Tail: AnsiString);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  EnterCriticalSection(ShowLock);
  try
    Hud[Slot].PubShow := Show;
    Hud[Slot].PubRunning := Running;
    Hud[Slot].PubStart := StartTick;
    Hud[Slot].PubFrozen := FrozenTicks;
    Hud[Slot].PubHead := Head;
    Hud[Slot].PubTail := Tail;
    Inc(Hud[Slot].PubVer);
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

procedure ShowSetHudPredict(Slot, Mode: LongInt);
begin
  if (Slot >= 1) and (Slot <= 32) and (Hud[Slot].PubPredict <> Mode) then
    InterLockedExchange(Hud[Slot].PubPredict, EnsureRange(Mode, HUD_PRED_NONE, HUD_PRED_ALL));
end;

procedure ShowHudAck(Slot, Tick: LongInt);
begin
  if (Slot >= 1) and (Slot <= 32) then
    InterLockedExchange(Hud[Slot].PubAck, Tick);
end;

procedure ShowSetTimerTint(Slot, Color: LongInt);
begin
  if (Slot < 1) or (Slot > 32) or (Hud[Slot].PubTint = Color) then
    Exit;
  InterLockedExchange(Hud[Slot].PubTint, Color);
  { the time goes again at once in its new colour (Next is the game thread's: a word, read whole) }
  Hud[Slot].Next := 0;
end;

procedure ShowSetRace(Slot, Kind: LongInt; const Path: TRacePath);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  EnterCriticalSection(ShowLock);
  try
    if Length(Path.P) = 0 then
      Kind := 0;
    PubRaceKind[Slot] := Kind;
    PubRace[Slot] := Path;
    Inc(PubRaceVer[Slot]);
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

const
  TRAIL_LEAF_POINTS = 32;

function BuildTrailIndex(const Dots: TRacePath): TTrailIndex;
var
  Leaves: LongInt;
  Tree: TTrailIndex;
  procedure Build(Node, First, Limit: LongInt);
  var
    I, Mid: LongInt;
    Box, Right: TTrailBox;
  begin
    if Limit - First <= TRAIL_LEAF_POINTS then begin
      Box.MinX := Dots.P[First].X; Box.MaxX := Box.MinX;
      Box.MinY := Dots.P[First].Y; Box.MaxY := Box.MinY;
      for I := First + 1 to Limit - 1 do begin
        Box.MinX := Min(Box.MinX, Dots.P[I].X);
        Box.MaxX := Max(Box.MaxX, Dots.P[I].X);
        Box.MinY := Min(Box.MinY, Dots.P[I].Y);
        Box.MaxY := Max(Box.MaxY, Dots.P[I].Y);
      end;
    end else begin
      Mid := First + (Limit - First) div 2;
      Build(Node * 2, First, Mid);
      Build(Node * 2 + 1, Mid, Limit);
      Box := Tree[Node * 2]; Right := Tree[Node * 2 + 1];
      Box.MinX := Min(Box.MinX, Right.MinX); Box.MaxX := Max(Box.MaxX, Right.MaxX);
      Box.MinY := Min(Box.MinY, Right.MinY); Box.MaxY := Max(Box.MaxY, Right.MaxY);
    end;
    Tree[Node] := Box;
  end;
begin
  Result := nil;
  if Length(Dots.P) <= TRAIL_LEAF_POINTS then Exit;
  Leaves := 1;
  while Int64(Leaves) * TRAIL_LEAF_POINTS < Length(Dots.P) do Leaves := Leaves * 2;
  SetLength(Tree, 2 * Leaves);
  Build(1, 0, Length(Dots.P));
  Result := Tree;
end;

procedure ShowSetTrail(Slot, Kind: LongInt; const Dots: TRacePath);
var
  Index: TTrailIndex;
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  { Construct the read-only index on the statistics thread, outside the publication lock. }
  if Kind <> 0 then Index := BuildTrailIndex(Dots) else Index := nil;
  EnterCriticalSection(ShowLock);
  try
    if Length(Dots.P) = 0 then
      Kind := 0;
    PubTrailKind[Slot] := Kind;
    PubTrail[Slot] := Dots;
    PubDotIndex[Slot] := Index;
    Inc(PubTrailVer[Slot]);
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

procedure ShowSetBotSlot(Track, Slot: LongInt);
begin
  case Track of
    TRACK_WR: begin
      ClimbGhostSlot := Slot;
      WrProtection := Default(TReplayProtection);

    end;
    TRACK_REPLAY: begin
      ClimbReplaySlot := Slot;
      ReplayProtection := Default(TReplayProtection);

    end;
  end;
end;

procedure ShowSetGhost(const Frames: TTapeFrameArray);
var
  Last: LongInt;
begin
  Last := BotEnd(Frames);
  EnterCriticalSection(ShowLock);
  try
    PubGhostEnd := Last;
    PubGhost := Frames;
    Inc(PubGhostVer);
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

procedure ShowSetReplay(Owner, Mode: LongInt; const Frames: TTapeFrameArray; const Title: AnsiString);
var
  Last: LongInt;
begin
  Last := BotEnd(Frames);
  EnterCriticalSection(ShowLock);
  try
    if Length(Frames) < 2 then
      Mode := REPLAY_OFF;
    InterLockedExchange(RpPaused, 0);
    PubRpOwner := Owner;
    PubRpMode := Mode;
    PubRpEnd := Last;
    PubRpFrames := Frames;
    PubRpTitle := Title;
    Inc(PubRpVer);
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

procedure ShowSetReplayPause(On: Boolean);
begin
  InterLockedExchange(RpPaused, Ord(On));
end;

function ShowReplayLoops: LongInt;
begin
  Result := RpLoops;
end;

procedure ShowSetGuards(const X, Y: array of Single; const Expire: array of LongInt; Count: LongInt);
var
  k: LongInt;
begin
  if Count > Length(GuardX) then
    Count := Length(GuardX);
  EnterCriticalSection(ShowLock);
  try
    for k := 0 to Count - 1 do
    begin
      GuardX[k] := X[k];
      GuardY[k] := Y[k];
      GuardUntil[k] := Expire[k];
    end;
    GuardCount := Count;
    Inc(GuardVer);
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

{ ---------------- the game thread ---------------- }

{ the engine's line of a slot, copied when it changed }
procedure HudTake(H: PHud);
begin
  if H^.PubVer = H^.Ver then
    Exit;
  { Keep the last complete HUD while the worker is publishing another one. }
  if TryEnterCriticalSection(ShowLock) = 0 then Exit;
  try
    H^.Ver := H^.PubVer;
    H^.Show := H^.PubShow;
    H^.Running := H^.PubRunning;
    H^.Start := H^.PubStart;
    H^.Frozen := H^.PubFrozen;
    H^.Head := H^.PubHead;
    H^.Tail := H^.PubTail;
  finally
    LeaveCriticalSection(ShowLock);
  end;
  H^.Next := 0;
end;

{ a foretold clock ends once the engine handled the tick it was foretold at (its own line says what
  happened), or after PRED_MAX_TICKS (the engine took no notice: a run that did not count) }
procedure HudSettle(H: PHud; Tick: LongInt);
begin
  if H^.Pred = 0 then
    Exit;
  if (H^.PubAck >= H^.PredTick) or (Tick - H^.PredTick > PRED_MAX_TICKS) or (Tick < H^.PredTick) then
  begin
    H^.Pred := 0;
    H^.Next := 0;
  end;
end;

{ what the clock shows now: running (from Start) or standing (Frozen) }
procedure HudClock(H: PHud; out Running: Boolean; out Start, Frozen: LongInt);
begin
  Running := H^.Running;
  Start := H^.Start;
  Frozen := H^.Frozen;
  case H^.Pred of
    PRED_START:
      begin
        Running := True;
        Start := H^.PredTick;
      end;
    PRED_STOP:
      begin
        Running := False;
        Frozen := 0;
      end;
    PRED_CAP:
      begin
        Running := False;
        Frozen := Max(1, H^.PredTick - H^.PredStart);
      end;
  end;
end;

{ a HUD text of a slot in this tick on a layer: a second one on the same layer (the clock foretold right
  after the tick's own line) takes the place of the first, so main.pas draws one text a layer }
function HudMarkOn(Slot, Kind, Layer, X, Y: LongInt; Scale: Single; Color: LongInt; const Text: AnsiString;
  Ticks: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := -1;
  for k := 0 to MarkCount - 1 do
    if (Marks[k].Kind = Kind) and (Marks[k].Slot = Slot) and (Marks[k].F[6] = Layer) then
    begin
      Result := k;
      Break;
    end;
  if Result < 0 then
    Result := NewMark(Slot, Kind, X, Y);
  if Result < 0 then
    Exit;
  Marks[Result].X := X;
  Marks[Result].Y := Y;
  Marks[Result].Text := Text;
  Marks[Result].F[4] := Round(Scale * 10000);
  Marks[Result].F[6] := Layer;
  Marks[Result].F[7] := Ticks;
  Marks[Result].F[8] := Color;
end;

function HudMark(Slot: LongInt; const Text: AnsiString; Ticks: LongInt): LongInt;
begin
  Result := HudMarkOn(Slot, MARK_HUD, ClimbHudLayer, ClimbHudX, ClimbHudY, ClimbHudScale, ClimbHudColor, Text, Ticks);
end;

{ HudLayout = split: the running time on its own layer }
function TimerMark(Slot: LongInt; const Text: AnsiString; Ticks, Color: LongInt): LongInt;
begin
  Result := HudMarkOn(Slot, MARK_TIMER, ClimbTimerLayer, ClimbTimerX, ClimbTimerY, ClimbTimerScale, Color, Text, Ticks);
end;

{ the texts of a slot go (HUD off, or a change of the layout) }
procedure HudClear(Slot: LongInt; H: PHud);
begin
  if H^.Shown then
  begin
    HudMark(Slot, ' ', 1);
    if H^.SplitShown <> 0 then
      TimerMark(Slot, ' ', 1, 0);
  end;
  H^.Shown := False;
  H^.LastText := '';
  H^.LastTimer := '';
end;

{ HudLayout = split: the line of the mode, best and record, alone (without the time) - sent when it
  changed, else only to keep it from fading }
procedure HudInfo(Slot, Tick: LongInt; H: PHud);
var
  Text: AnsiString;
begin
  Text := H^.Head + H^.Tail;
  if H^.Shown and (Text = H^.LastText) and (Tick - H^.LastSent < ClimbHudKeepTicks) then
    Exit;
  if HudMark(Slot, Text, ClimbHudKeepTicks + TICK_RATE * 3) < 0 then
    Exit;
  H^.LastText := Text;
  H^.LastSent := Tick;
end;

{ the HUD of a slot: copied when the engine changed it. While the run goes its time is sent when it
  changes - every ClimbHudTicks counted from the start, so every step of the clock is as long as the
  others; standing, when it changed and every ClimbHudKeepTicks. HudLayout = line: one line with the
  time in it; split: the time big on a layer of its own (in the colour of the last checkpoint), the line
  of the mode, best and record small and only when it changes }
procedure HudStep(Slot, Tick: LongInt);
var
  H: PHud;
  Text: AnsiString;
  Running: Boolean;
  Start, Frozen, Step, Ran, Color, Stay: LongInt;
begin
  H := @Hud[Slot];
  { the acknowledgement first: the engine publishes its line before it acknowledges, so a line read
    after the acknowledgement is the one that holds what happened }
  HudSettle(H, Tick);
  HudTake(H);
  { another layout: the texts of the old one go first }
  if H^.Shown and (H^.SplitShown <> ClimbHudSplit) then
  begin
    HudClear(Slot, H);
    H^.Next := 0;
  end;
  if not H^.Show then
  begin
    { taken away once }
    if H^.Shown then
      HudClear(Slot, H);
    Exit;
  end;
  if Tick < H^.Next then
    Exit;
  HudClock(H, Running, Start, Frozen);
  if Running then
  begin
    Ran := Max(0, Tick - Start);
    Text := ClimbClock(Ran, ClimbHudDigits);
    Step := Max(1, ClimbHudTicks);
    H^.Next := Tick + Step - Ran mod Step;
    { while the run goes it is sent again long before it fades }
    Stay := TICK_RATE * 3;
  end
  else
  begin
    Text := ClimbClock(Frozen, 3);
    H^.Next := Tick + ClimbHudKeepTicks;
    Stay := ClimbHudKeepTicks + TICK_RATE * 3;
  end;
  if ClimbHudSplit <> 0 then
  begin
    { the colour of a checkpoint holds for the run the engine knows; a foretold one has none yet }
    Color := ClimbTimerColor;
    if (H^.Pred = 0) and (H^.PubTint <> 0) then
      Color := H^.PubTint;
    HudInfo(Slot, Tick, H);
    if not (H^.Shown and (Text = H^.LastTimer) and (Color = H^.LastTimerColor) and
       (Tick - H^.LastTimerSent < Min(Stay - TICK_RATE * 2, ClimbHudKeepTicks))) then
      if TimerMark(Slot, Text, Stay, Color) >= 0 then
      begin
        H^.LastTimer := Text;
        H^.LastTimerSent := Tick;
        H^.LastTimerColor := Color;
      end;
    H^.Shown := True;
    H^.SplitShown := 1;
    Exit;
  end;
  Text := H^.Head + ' ' + Text + H^.Tail;
  { the same text again (the engine took over a foretold clock), a standing line that did not change:
    sent again only to keep it from fading }
  if H^.Shown and (Text = H^.LastText) and
     (Tick - H^.LastSent < Min(Stay - TICK_RATE * 2, ClimbHudKeepTicks)) then
    Exit;
  if HudMark(Slot, Text, Stay) < 0 then
    Exit;
  H^.Shown := True;
  H^.SplitShown := 0;
  H^.LastText := Text;
  H^.LastSent := Tick;
end;

{ a foretold event of the game thread }
procedure HudPredict(Slot, Kind, Tick: LongInt; Now: Boolean);
var
  H: PHud;
  Running: Boolean;
  Start, Frozen: LongInt;
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  H := @Hud[Slot];
  if H^.PubPredict = HUD_PRED_NONE then
    Exit;
  if (Kind <> PRED_CAP) and (H^.PubPredict <> HUD_PRED_ALL) then
    Exit;
  HudSettle(H, Tick);
  HudTake(H);
  if Kind = PRED_CAP then
  begin
    { the run that the HUD shows running ends here }
    HudClock(H, Running, Start, Frozen);
    if not Running then
      Exit;
    H^.PredStart := Start;
  end;
  H^.Pred := Kind;
  H^.PredTick := Tick;
  H^.Next := 0;
  if Now and (H^.Show or H^.Shown) then
    HudStep(Slot, Tick);
end;

procedure ShowRunStarted(Slot, Tick: LongInt; Now: Boolean);
begin
  HudPredict(Slot, PRED_START, Tick, Now);
end;

procedure ShowRunStopped(Slot, Tick: LongInt; Now: Boolean);
begin
  HudPredict(Slot, PRED_STOP, Tick, Now);
end;

procedure ShowRunCaptured(Slot, Tick: LongInt; Now: Boolean);
begin
  HudPredict(Slot, PRED_CAP, Tick, Now);
end;

{ the guards the engine set, copied when they changed (they are read every tick of the ghost) }
function GuardsTake: Boolean;
var
  k: LongInt;
begin
  if GuardVer = MyGuardVer then
    Exit(True);
  if TryEnterCriticalSection(ShowLock) = 0 then Exit(False);
  try
    MyGuardVer := GuardVer;
    MyGuardCount := GuardCount;
    for k := 0 to GuardCount - 1 do
    begin
      MyGuardX[k] := GuardX[k];
      MyGuardY[k] := GuardY[k];
      MyGuardUntil[k] := GuardUntil[k];
    end;
    Result := True;
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

procedure ShowLiveFlags(Mask: LongInt; RedX, RedY, BlueX, BlueY: Single);
begin
  LiveFlagMask := Mask;
  LiveFlagX[0] := RedX;
  LiveFlagY[0] := RedY;
  LiveFlagX[1] := BlueX;
  LiveFlagY[1] := BlueY;
end;

function NearGuard(X, Y: Single; Tick: LongInt): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to 1 do
    if ((LiveFlagMask and (1 shl k)) <> 0) and
       (Sqr(X - LiveFlagX[k]) + Sqr(Y - LiveFlagY[k]) <= Sqr(Single(ClimbGuardRadius))) then
      Exit(True);
  { The engine is writing new guards right now (ShowLock busy): the ones of the tick before decide,
    a tick late at most - treating the bot as guarded would dismiss it or restart its replay }
  GuardsTake;
  for k := 0 to MyGuardCount - 1 do
    if ((MyGuardUntil[k] = 0) or (Tick < MyGuardUntil[k])) and
       (Sqr(X - MyGuardX[k]) + Sqr(Y - MyGuardY[k]) < Sqr(Single(ClimbGuardRadius))) then
      Exit(True);
end;

{ The server sends the moves of a bot only when its keys differ from the ones it sent last (and it
  moved: 60 pixels, or a speed 0.27 different), every T1_Delta ticks at most - a bot of the AI
  changes them all the time. Between two such packets every game moves the bot by its keys, and
  the way of a human's run is no way of keys: it went its own way, and the next packet put it back
  (8 to 11 pixels in a demo). The flag-throw key, which does nothing without a flag (and the ghost
  never has one), is pressed every other time the server may send, so the keys always differ and
  the ghost goes out as often as a human. The server's pace: T1_Delta x 0.66 below 5 soldiers in
  play, x 0.75 below 9, else x 1 (ServerLoop). }
function GhostPulse(Tick: LongInt): LongInt;
var
  n, Every: LongInt;
  Pace: Double;
begin
  n := MemSenders;
  if n < 0 then
    Exit(0);
  if n < 5 then
    Pace := 0.66
  else if n < 9 then
    Pace := 0.75
  else
    Pace := 1;
  Every := Round(ClimbNetDelta * Pace);
  if Every < 1 then
    Every := 1;
  if (Tick div Every) and 1 = 1 then
    Result := MK_FLAGTHROW
  else
    Result := 0;
end;

{ a bot of a track a tick further: written into the server's memory where its soldier is bound (nothing
  for main.pas to do), else a mark main.pas moves it by (field 0 = the track) }
procedure BotMark(Track: LongInt; const A: TTapeFrame; Keys: LongInt; VX, VY: Single; Snap: Boolean; Tick: LongInt);
var
  k, Slot, Posture, Target: LongInt;
  Ground: Boolean;
begin
  if Track = TRACK_REPLAY then
    Slot := ClimbReplaySlot
  else
    Slot := ClimbGhostSlot;
  { If even the parking pose is unsafe, remove this dummy before applying the pose. }
  if (Slot > 0) and (NearGuard(A.X, A.Y, Tick) or NearGuard(A.X + VX, A.Y + VY, Tick)) then
  begin
    NewMark(Track, MARK_DISMISS, 0, 0);
    Exit;
  end;
  Target := 0;
  if A.Pad <> 0 then
  begin
    { Network keys bit 10 is flag throw; prone is synchronized using snapshot stance. }
    Keys := Keys and not MK_PRONE;
    if (A.Pad = SDM_UPDATE) and (A.State and TF_SDM_STANCE <> 0) then
      if A.State and TF_PRONE <> 0 then Target := 2 else Target := 1;
  end;
  if Slot > 0 then
  begin
    if (Target <> 0) and MemStance(Slot, Posture, Ground) then
      if (Target = 2) <> (Posture = STANCE_PRONE) then Keys := Keys or MK_PRONE;
    if (VX <> 0) or (VY <> 0) then
      Keys := Keys or GhostPulse(Tick);
    if MemPlaceBot(Slot, A.X, A.Y, VX, VY, Keys, A.AimX, A.AimY) then
      Exit;
    Keys := Keys and not MK_FLAGTHROW;
  end;
  k := NewMark(Track, MARK_GHOST, A.X, A.Y);
  if k < 0 then
    Exit;
  Marks[k].F[4] := Round(VX * 100);
  Marks[k].F[5] := Round(VY * 100);
  Marks[k].F[6] := Keys;
  Marks[k].F[7] := A.AimX;
  Marks[k].F[8] := A.AimY;
  Marks[k].F[9] := Ord(Snap);
  Marks[k].F[10] := ClimbGhostSnap;
  Marks[k].F[11] := Target;
end;

{ A missing network update retains the runner's held movement controls. Soldat can
  consume controls during a flip. Reapply them without moving the sprite or
  repeating a one-shot prone toggle. }
procedure HoldDemoControls(Slot, Tick: LongInt; const A: TTapeFrame);
var
  Keys: LongInt;
begin
  if Slot <= 0 then Exit;
  Keys := A.Keys and (GHOST_KEYS and not MK_PRONE);
  if (A.VX <> 0) or (A.VY <> 0) then Keys := Keys or GhostPulse(Tick);
  MemHoldReplayControls(Slot, Keys, A.AimX, A.AimY);
end;

{ The network snapshot follows the server's physics step. At that boundary
  the sprite is at the next position; publish the controls for that same step.
  Keep the source tape and HUD in recorded time. Never cross a respawn or loop. }
function DemoBotFrame(const Frames: TTapeFrameArray; Index, Last: LongInt): TTapeFrame;
var
  Next: TTapeFrame;
begin
  Result := Frames[Index];
  if (Result.Pad = 0) or (Index >= Last) or (Result.State and TF_SPAWN <> 0) then Exit;
  Next := Frames[Index + 1];
  if (Next.Pad <> SDM_UPDATE) or (Next.State and TF_SPAWN <> 0) or
     (Int64(Next.Tick) <> Int64(Result.Tick) + 1) then Exit;
  Result.Keys := Next.Keys;
  Result.AimX := Next.AimX;
  Result.AimY := Next.AimY;
  { After a gap, prepare the incoming correction before the native Euler step;
    otherwise the observer predicts one extra tick and corrects on the next. }
  if (Result.Pad = SDM_PREDICT) and (Index > 0) then
  begin
    Result.VX := Next.VX;
    Result.VY := Next.VY;
    Result.X := Next.X - Next.VX;
    Result.Y := Next.Y - Next.VY;
    Result.Pad := SDM_UPDATE;
  end;
end;

procedure GhostMark(const A: TTapeFrame; Keys: LongInt; VX, VY: Single; Snap: Boolean; Tick: LongInt);
begin
  BotMark(TRACK_WR, A, Keys, VX, VY, Snap, Tick);
end;

{ the speed of frame Idx of a tape: the server's (TF_VEL), else the move to the next frame }
procedure FrameSpeed(const A: TTapeFrame; const F: TTapeFrameArray; Idx: LongInt; out VX, VY: Single);
begin
  VX := 0;
  VY := 0;
  if A.State and TF_VEL <> 0 then
  begin
    VX := A.VX;
    VY := A.VY;
  end
  else if (Idx < High(F)) and (F[Idx + 1].Tick = F[Idx].Tick + 1) then
  begin
    VX := F[Idx + 1].X - F[Idx].X;
    VY := F[Idx + 1].Y - F[Idx].Y;
  end;
end;

{ the last frame a bot may play of a tape: GHOST_LOOK_TICKS before the run took the flag }
function BotEnd(const F: TTapeFrameArray): LongInt;
var
  j: LongInt;
begin
  Result := Length(F) - 1;
  for j := 0 to High(F) do
    if F[j].State and TF_FLAG <> 0 then
      Exit(j - GHOST_LOOK_TICKS);
end;

{ the line of the replay for its player: the title, the time of the replay, the keys it presses }
procedure ReplayLine(Tick, Ran: LongInt; Keys: LongInt; Stopped: Boolean);
const
  KEY_NAMES: array[0..5] of record Bit: LongInt; Name: string[5]; end = (
    (Bit: MK_LEFT; Name: '<'), (Bit: MK_RIGHT; Name: '>'), (Bit: MK_UP; Name: '^'), (Bit: MK_CROUCH; Name: 'v'),
    (Bit: MK_JET; Name: 'JET'), (Bit: MK_PRONE; Name: '_'));
var
  Text, K: AnsiString;
  i: LongInt;
begin
  if (RpOwner < 1) or (RpOwner > 32) then
    Exit;
  K := '';
  for i := 0 to High(KEY_NAMES) do
    if Keys and KEY_NAMES[i].Bit <> 0 then
      K := K + ' ' + KEY_NAMES[i].Name;
  Text := RpTitle + '  ' + ClimbClock(Ran, 1);
  if Stopped then
    Text := Text + '  (pause)'
  else if K <> '' then
    Text := Text + ' ' + K;
  { a line that did not change goes again only to keep it from fading }
  if RpLineShown and (Text = RpLine) and (Tick - RpLineSent < TICK_RATE * 2) then
    Exit;
  i := HudMarkOn(RpOwner, MARK_REPLAY, ClimbReplayLayer, ClimbHudX, ClimbReplayY, ClimbReplayScale, ClimbReplayColor,
    Text, TICK_RATE * 3);
  if i < 0 then
    Exit;
  RpLine := Text;
  RpLineSent := Tick;
  RpLineShown := True;
end;

{ Draw the latest recorded sample at or before Elapsed. During a gap (for example a
  SAVE respawn) the bot holds still until the next recorded tick. }
procedure ReplayPose(Tick: LongInt; Elapsed: Int64);
var
  A: TTapeFrame;
  Keys, Look: LongInt;
  VX, VY: Single;
  Exact: Boolean;
begin
  if (RpIdx > RpEnd) or (Int64(RpFrames[RpIdx].Tick) - RpFrames[0].Tick > Elapsed) then
    RpIdx := 0;
  while (RpIdx < RpEnd) and (Int64(RpFrames[RpIdx + 1].Tick) - RpFrames[0].Tick <= Elapsed) do
    Inc(RpIdx);
  Look := Min(RpIdx + GHOST_LOOK_TICKS, RpEnd);
  if (NearGuard(RpFrames[RpIdx].X, RpFrames[RpIdx].Y, Tick) or
     NearGuard(RpFrames[Look].X, RpFrames[Look].Y, Tick)) then
  begin
    RpIdx := 0;
    RpGuarded := RpMode = REPLAY_RACE;
    if RpMode = REPLAY_LOOP then Inc(RpLoops);
    RpElapsed := -GHOST_WAIT_TICKS;
    BotMark(TRACK_REPLAY, RpFrames[0], 0, 0, 0, True, Tick);
    if RpMode = REPLAY_LOOP then ReplayLine(Tick, 0, 0, False);
    Exit;
  end;
  A := DemoBotFrame(RpFrames, RpIdx, RpEnd);
  Exact := Int64(A.Tick) - RpFrames[0].Tick = Elapsed;
  if (A.Pad = SDM_PREDICT) and (RpIdx > 0) and (RpIdx < RpEnd) and (A.State and TF_SPAWN = 0) then
  begin
    HoldDemoControls(ClimbReplaySlot, Tick, A);
    if RpMode = REPLAY_LOOP then ReplayLine(Tick, Elapsed, RpFrames[RpIdx].Keys, False);
    Exit;
  end;
  Keys := 0;
  VX := 0;
  VY := 0;
  if Exact and (RpIdx < RpEnd) then
  begin
    Keys := A.Keys and GHOST_KEYS;
    FrameSpeed(A, RpFrames, RpIdx, VX, VY);
  end;
  BotMark(TRACK_REPLAY, A, Keys, VX, VY, not Exact or (RpIdx = 0) or (A.State and TF_SPAWN <> 0), Tick);
  if RpMode = REPLAY_LOOP then
  begin
    if Exact and (RpIdx < RpEnd) then Keys := RpFrames[RpIdx].Keys and GHOST_KEYS;
    ReplayLine(Tick, Elapsed, Keys, False);
  end;
end;

{ Publish the replay and advance the theatre clock. Races are placed after reading the live players. }
procedure ReplayStep(Tick: LongInt);
var
  Delta: Int64;
begin
  if PubRpVer <> RpVer then
  begin
    if TryEnterCriticalSection(ShowLock) = 0 then Exit;
    try
      RpVer := PubRpVer;
      { the line of the replay before goes from the screen of its player }
      if RpLineShown and (RpOwner <> PubRpOwner) then
        HudMarkOn(RpOwner, MARK_REPLAY, ClimbReplayLayer, ClimbHudX, ClimbReplayY, ClimbReplayScale, 0, ' ', 1);
      RpOwner := PubRpOwner;
      RpMode := PubRpMode;
      RpSafeEnd := PubRpEnd;
      RpEnd := High(PubRpFrames);
      RpFrames := PubRpFrames;
      RpTitle := PubRpTitle;
    finally
      LeaveCriticalSection(ShowLock);
    end;
    RpIdx := 0;
    RpElapsed := -GHOST_WAIT_TICKS;
    RpLastTick := Tick;
    RpWasPaused := False;
    RpLoops := 0;
    RpGuarded := False;
    RpOwnerRunning := False;
    RpLineShown := RpLineShown and (RpMode <> REPLAY_OFF);
  end;
  RpEnd := RpSafeEnd;
  if (RpMode = REPLAY_OFF) or (RpEnd < 1) then
  begin
    if (RpEnd < 1) and (ClimbReplaySlot > 0) then NewMark(TRACK_REPLAY, MARK_DISMISS, 0, 0);
    if RpLineShown then
    begin
      HudMarkOn(RpOwner, MARK_REPLAY, ClimbReplayLayer, ClimbHudX, ClimbReplayY, ClimbReplayScale, 0, ' ', 1);
      RpLineShown := False;
    end;
    Exit;
  end;
  if RpMode = REPLAY_RACE then
  begin
    RpOwnerRunning := False;
    Exit;
  end;
  Delta := Int64(Tick) - RpLastTick;
  RpLastTick := Tick;
  if Delta < 0 then
    Delta := 1;   { the server tick counter restarted }
  if RpPaused <> 0 then
  begin
    if ((RpIdx > RpEnd) or NearGuard(RpFrames[RpIdx].X, RpFrames[RpIdx].Y, Tick)) then
    begin
      RpIdx := 0;
      RpElapsed := -GHOST_WAIT_TICKS;
    end;
    BotMark(TRACK_REPLAY, RpFrames[RpIdx], 0, 0, 0, not RpWasPaused, Tick);
    RpWasPaused := True;
    ReplayLine(Tick, Max(Int64(0), RpElapsed), 0, True);
    Exit;
  end;
  RpWasPaused := False;
  Inc(RpElapsed, Delta);
  if RpElapsed > Int64(RpFrames[RpEnd].Tick) - RpFrames[0].Tick then
  begin
    Inc(RpLoops);
    RpIdx := 0;
    RpElapsed := -GHOST_WAIT_TICKS;
  end;
  if RpElapsed < 0 then
  begin
    BotMark(TRACK_REPLAY, RpFrames[0], 0, 0, 0, RpElapsed = -GHOST_WAIT_TICKS, Tick);
    ReplayLine(Tick, 0, 0, False);
    Exit;
  end;
  ReplayPose(Tick, RpElapsed);
end;

procedure ShowRaceBot(Tick: LongInt);
begin
  if (RpMode <> REPLAY_RACE) or (RpEnd < 1) then
    Exit;
  if not RpOwnerRunning or RpGuarded then
  begin
    BotMark(TRACK_REPLAY, RpFrames[0], 0, 0, 0, RpIdx <> 0, Tick);
    RpIdx := 0;
    Exit;
  end;
  ReplayPose(Tick, Max(Int64(0), Int64(Tick) - RpOwnerStart));
end;

procedure ShowOwner(Slot: LongInt; Running: Boolean; RunStart: LongInt);
begin
  if (Slot <> RpOwner) or (RpMode <> REPLAY_RACE) then
    Exit;
  if not Running or (RpOwnerStart <> RunStart) then RpGuarded := False;
  RpOwnerRunning := Running;
  RpOwnerStart := RunStart;
end;

{ the ghost a tick further: it waits at the start, then plays the keys and the aim of the record;
  a physical dummy rewinds before the flag, including when spawn protection is active }
procedure GhostStep(Tick: LongInt);
var
  n, j: LongInt;
  A: TTapeFrame;
  VX, VY: Single;
begin
  if PubGhostVer <> GhostVer then
  begin
    if TryEnterCriticalSection(ShowLock) = 0 then Exit;
    try
      GhostVer := PubGhostVer;
      GhostEnd := PubGhostEnd;
      Ghost := PubGhost;
    finally
      LeaveCriticalSection(ShowLock);
    end;
    GhostIdx := 0;
    GhostWait := GHOST_WAIT_TICKS;
  end;
  n := Length(Ghost);
  if (n < 2) or (GhostEnd < 1) then
  begin
    if ClimbGhostSlot > 0 then NewMark(TRACK_WR, MARK_DISMISS, 0, 0);
    Exit;
  end;
  if GhostWait > 0 then
  begin
    { standing at the start (main.pas: put there once, then left alone) }
    GhostMark(Ghost[0], 0, 0, 0, GhostWait = GHOST_WAIT_TICKS, Tick);
    Dec(GhostWait);
    Exit;
  end;
  j := GhostIdx + GHOST_LOOK_TICKS;
  if j > n - 1 then
    j := n - 1;
  if (GhostIdx >= n) or (GhostIdx >= GhostEnd) or (
     NearGuard(Ghost[GhostIdx].X, Ghost[GhostIdx].Y, Tick) or NearGuard(Ghost[j].X, Ghost[j].Y, Tick)) then
  begin
    GhostIdx := 0;
    GhostWait := GHOST_WAIT_TICKS;
    GhostMark(Ghost[0], 0, 0, 0, True, Tick);
    Dec(GhostWait);
    Exit;
  end;
  A := DemoBotFrame(Ghost, GhostIdx, n - 1);
  if (A.Pad = SDM_PREDICT) and (GhostIdx > 0) and (GhostIdx < n - 1) and (A.State and TF_SPAWN = 0) then
  begin
    HoldDemoControls(ClimbGhostSlot, Tick, A);
    Inc(GhostIdx);
    Exit;
  end;
  if GhostIdx = n - 1 then
    GhostMark(A, 0, 0, 0, True, Tick)
  else
  begin
    FrameSpeed(A, Ghost, GhostIdx, VX, VY);
    GhostMark(A, A.Keys and GHOST_KEYS, VX, VY, (GhostIdx = 0) or (A.State and TF_SPAWN <> 0), Tick);
  end;
  Inc(GhostIdx);
end;

procedure ShowTick(Tick: LongInt);
var
  S: LongInt;
begin
  MarkCount := 0;
  MemProtectReplayDummy(ClimbGhostSlot, Tick, WrProtection);
  MemProtectReplayDummy(ClimbReplaySlot, Tick, ReplayProtection);
  GhostStep(Tick);
  ReplayStep(Tick);
  for S := 1 to 32 do
    if (Hud[S].PubVer <> Hud[S].Ver) or Hud[S].Show or Hud[S].Shown then
      HudStep(S, Tick);
end;

{ the race marker: at the start until the first move, then where the record was as many ticks into its run }
procedure RaceStep(Slot, Tick: LongInt; Running: Boolean; RunStart: LongInt);
var
  P: ^TSlotShow;
  At: TRacePoint;
  k: LongInt;
begin
  P := @SS[Slot];
  if (P^.RaceKind = 0) or (Tick < P^.NextMark) then
    Exit;
  P^.NextMark := Tick + ClimbRaceTicks;
  { the run as the game thread saw it start (the marker runs in PURE mode only: no load moves it on),
    else as the engine published it }
  if Running then
    At := ClimbPathAt(P^.RacePath, Tick - RunStart)
  else if Hud[Slot].Running then
    At := ClimbPathAt(P^.RacePath, Tick - Hud[Slot].Start)
  else
    At := P^.RacePath.P[0];
  { "WR" is about 1.35 of its font wide and 1.24 of it high above its foot; the font is 128 x the scale
    pixels of the world; the place of a soldier is his waist, his head 12 pixels higher }
  k := NewMark(Slot, P^.RaceKind, At.X - 0.675 * 128 * ClimbRaceScale, At.Y - (12 + 1.24 * 128 * ClimbRaceScale));
  if k >= 0 then
  begin
    Marks[k].F[4] := Round(ClimbRaceScale * 10000);
    Marks[k].F[7] := ClimbRaceTicks * 2 + 2;
    if P^.RaceKind = MARK_PB then
      Marks[k].F[8] := ClimbRaceColorPB
    else
      Marks[k].F[8] := ClimbRaceColorWR;
  end;
end;

function TrailDot(Slot, Layer, Dot: LongInt; Clear: Boolean): Boolean;
var
  k: LongInt;
  At: TRacePoint;
begin
  Result := False;
  { Leave room for two ghost tracks and up to three HUD/race marks per player. }
  if MarkCount > MARK_MAX - 98 then Exit;
  if Clear then
  begin
    At.X := 0;
    At.Y := 0;
  end
  else
  begin
    At := SS[Slot].Dots.P[Dot];
    At.X := At.X - DOT_DX * ClimbTrailScale;
    At.Y := At.Y - DOT_DY * ClimbTrailScale;
  end;
  k := NewMark(Slot, MARK_TRAIL, At.X, At.Y);
  if k < 0 then
    Exit;
  Marks[k].F[4] := Round(ClimbTrailScale * 10000);
  { the engine keeps WorldTextLayer + TrailPoints within the byte of a layer (ClimbTextLayers); never
    beyond it whatever it published }
  Marks[k].F[6] := Min(ClimbWtLayer + 1 + Layer, TEXT_LAYER_MAX);
  if Clear then
    Marks[k].F[7] := 1
  else
    Marks[k].F[7] := ClimbTrailHoldTicks;
  Marks[k].F[8] := Ord(Clear);
  Marks[k].F[9] := SS[Slot].TrailKind;
  if SS[Slot].TrailKind = MARK_PB then
    Marks[k].F[10] := ClimbTrailColorPB
  else
    Marks[k].F[10] := ClimbTrailColorWR;
  Result := True;
end;

{ the trail: the dot nearest to the player, and the window of dots from a few behind him on; a
  layer shows the dot whose number gives it (number mod pool), so a dot that comes into the window
  takes the layer of the one that left it. At most 16 dots a tick. }
function NearestTrailDot(const Dots: TRacePath; const Index: TTrailIndex; X, Y: Single): LongInt;
var
  Closest: LongInt;
  Best: Single;
  function LowerBound(const Box: TTrailBox): Single;
  var
    DX, DY: Extended;
  begin
    DX := 0;
    DY := 0;
    if X < Box.MinX then DX := Extended(Box.MinX) - X
    else if X > Box.MaxX then DX := Extended(X) - Box.MaxX;
    if Y < Box.MinY then DY := Extended(Box.MinY) - Y
    else if Y > Box.MaxY then DY := Extended(Y) - Box.MaxY;
    Result := Sqr(DX) + Sqr(DY);
  end;
  procedure Visit(Node, First, Limit: LongInt; Bound: Single);
  var
    I, Mid: LongInt;
    D, Left, Right: Single;
  begin
    if (Bound > Best) or ((Bound = Best) and (First >= Closest)) then Exit;
    if Limit - First <= TRAIL_LEAF_POINTS then begin
      for I := First to Limit - 1 do begin
        D := Sqr(Dots.P[I].X - X) + Sqr(Dots.P[I].Y - Y);
        if (D < Best) or ((D = Best) and (I < Closest)) then begin
          Closest := I;
          Best := D;
        end;
      end;
      Exit;
    end;
    Mid := First + (Limit - First) div 2;
    Left := LowerBound(Index[2 * Node]);
    Right := LowerBound(Index[2 * Node + 1]);
    if Left <= Right then begin
      Visit(2 * Node, First, Mid, Left);
      Visit(2 * Node + 1, Mid, Limit, Right);
    end else begin
      Visit(2 * Node + 1, Mid, Limit, Right);
      Visit(2 * Node, First, Mid, Left);
    end;
  end;
begin
  Closest := 0;
  Best := Sqr(Dots.P[0].X - X) + Sqr(Dots.P[0].Y - Y);
  Visit(1, 0, Length(Dots.P), 0);
  Result := Closest;
end;

procedure TrailStep(Slot, Tick: LongInt; X, Y: Single);
var
  P: ^TSlotShow;
  n, c, First, Last, i, L, Pool, Sent: LongInt;
begin
  P := @SS[Slot];
  if Tick < P^.NextTrail then
    Exit;
  Pool := ClimbTrailPool;
  if Pool > TRAIL_POOL_MAX then
    Pool := TRAIL_POOL_MAX;
  n := Length(P^.Dots.P);
  Sent := 0;
  First := 0;
  Last := -1;
  if (P^.TrailKind <> 0) and (n > 0) then
  begin
    c := NearestTrailDot(P^.Dots, P^.DotIndex, X, Y);
    First := c - ClimbTrailBehind;
    if First < 0 then
      First := 0;
    Last := First + Pool - 1;
    if Last > n - 1 then
      Last := n - 1;
    for i := First to Last do
    begin
      L := i mod Pool;
      if (P^.Layer[L] <> i) or (Tick - P^.SentAt[L] >= ClimbTrailHoldTicks - TICK_RATE * 5) then
      begin
        if Sent >= 16 then
        begin
          P^.NextTrail := Tick + 1;
          Exit;
        end;
        if not TrailDot(Slot, L, i, False) then
        begin
          P^.NextTrail := Tick + 1;
          Exit;
        end;
        P^.Layer[L] := i;
        P^.SentAt[L] := Tick;
        Inc(Sent);
      end;
    end;
  end;
  { the layers no dot of the window has any more }
  for L := 0 to TRAIL_POOL_MAX - 1 do
    if (P^.Layer[L] >= 0) and ((P^.Layer[L] < First) or (P^.Layer[L] > Last) or (L >= Pool)) then
    begin
      if Sent >= 16 then
      begin
        P^.NextTrail := Tick + 1;
        Exit;
      end;
      if not TrailDot(Slot, L, 0, True) then
      begin
        P^.NextTrail := Tick + 1;
        Exit;
      end;
      P^.Layer[L] := -1;
      Inc(Sent);
    end;
  { off and every dot taken away: not looked at again until a trail comes }
  if P^.TrailKind = 0 then
    P^.NextTrail := MaxLongInt
  else
    P^.NextTrail := Tick + 15;
end;

procedure ShowFrame(Slot, Tick: LongInt; X, Y: Single; Alive, Running: Boolean; RunStart: LongInt);
var
  P: ^TSlotShow;
  k: LongInt;
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  P := @SS[Slot];
  if (PubRaceVer[Slot] <> P^.RaceUsed) or (PubTrailVer[Slot] <> P^.TrailUsed) then
  begin
    if TryEnterCriticalSection(ShowLock) = 0 then Exit;
    try
      if PubRaceVer[Slot] <> P^.RaceUsed then
      begin
        P^.RaceUsed := PubRaceVer[Slot];
        P^.RaceKind := PubRaceKind[Slot];
        P^.RacePath := PubRace[Slot];
        P^.NextMark := 0;
      end;
      if PubTrailVer[Slot] <> P^.TrailUsed then
      begin
        P^.TrailUsed := PubTrailVer[Slot];
        P^.TrailKind := PubTrailKind[Slot];
        P^.Dots := PubTrail[Slot];
        P^.DotIndex := PubDotIndex[Slot];
        P^.NextTrail := 0;
        { the dots of the trail before are other dots }
        for k := 0 to TRAIL_POOL_MAX - 1 do
          if P^.Layer[k] >= 0 then
            P^.Layer[k] := MaxLongInt;
      end;
    finally
      LeaveCriticalSection(ShowLock);
    end;
  end;
  if Alive and (P^.RaceKind <> 0) and (Length(P^.RacePath.P) > 0) then
    RaceStep(Slot, Tick, Running, RunStart);
  if Tick >= P^.NextTrail then
    TrailStep(Slot, Tick, X, Y);
end;

procedure ShowForget(Slot: LongInt);
var
  k: LongInt;
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  SS[Slot].RaceKind := 0;
  SS[Slot].RacePath.P := nil;
  SS[Slot].TrailKind := 0;
  SS[Slot].Dots.P := nil;
  SS[Slot].DotIndex := nil;
  for k := 0 to TRAIL_POOL_MAX - 1 do
    SS[Slot].Layer[k] := -1;
  SS[Slot].NextTrail := MaxLongInt;
  Hud[Slot].Shown := False;
  Hud[Slot].Pred := 0;
  Hud[Slot].LastText := '';
  Hud[Slot].LastSent := 0;
  Hud[Slot].LastTimer := '';
  Hud[Slot].LastTimerSent := 0;
  Hud[Slot].LastTimerColor := 0;
  Hud[Slot].SplitShown := 0;
  InterLockedExchange(Hud[Slot].PubTint, 0);
  { the replay of a player who left (or whose slot starts afresh) is nobody's: the engine takes the bot
    away; until then it stands }
  if Slot = RpOwner then
  begin
    RpOwnerRunning := False;
    RpLineShown := False;
  end;
end;

procedure ShowForgetAll;
begin
  LiveFlagMask := 0;
  ShowSetBotSlot(TRACK_WR, 0);
  ShowSetBotSlot(TRACK_REPLAY, 0);
  Ghost := nil;
  GhostIdx := 0;
  GhostWait := 0;
  RpFrames := nil;
  RpMode := REPLAY_OFF;
  RpOwnerRunning := False;
  RpLineShown := False;
  EnterCriticalSection(ShowLock);
  try
    GuardCount := 0;
    Inc(GuardVer);
    { the engine publishes the ghost of the new map; until then none - and no replay of the old map }
    PubGhost := nil;
    GhostVer := PubGhostVer;
    PubRpFrames := nil;
    PubRpMode := REPLAY_OFF;
    RpVer := PubRpVer;
  finally
    LeaveCriticalSection(ShowLock);
  end;
end;

function ShowMarkCount: LongInt;
begin
  Result := MarkCount;
end;

function ShowMark(k, Field: LongInt): LongInt;
begin
  Result := 0;
  if (k < 0) or (k >= MarkCount) then
    Exit;
  case Field of
    0: Result := Marks[k].Slot;
    1: Result := Marks[k].X;
    2: Result := Marks[k].Y;
    3: Result := Marks[k].Kind;
    4..11: Result := Marks[k].F[Field];
  end;
end;

function ShowMarkText(k: LongInt): AnsiString;
begin
  if (k < 0) or (k >= MarkCount) then
    Result := ''
  else
    Result := Marks[k].Text;
end;

var
  i, k: LongInt;

initialization
  InitCriticalSection(ShowLock);
  for i := 1 to 32 do
  begin
    for k := 0 to TRAIL_POOL_MAX - 1 do
      SS[i].Layer[k] := -1;
    SS[i].NextTrail := MaxLongInt;
  end;

finalization
  DoneCriticalSection(ShowLock);

end.
