unit zs_tele;

{ 7.13.0: the teleports and launch pads of climb maps ("Tele"; .backups/tele/PLAN-TELE.md v2 and v2.1).

  A set of a map is drawn on the website and comes to the game as text (v2, TeleParse): tunnels - an entry shape
  and an exit; a two-way tunnel is two directions, B1 and B2 - and launch pads. The engine keeps the sets in
  data/climb-teles.txt (TTeleStore) and publishes the set of the map that runs (TelePublish). The game thread looks
  at every human climber in every tick (TeleFrame, from ClimbLiveFrame):

  - entering a shape (or pressing the tele key in it) starts an event: ZS_Tele_Tick hands main.pas the slots; a
    tunnel moves the soldier to its exit, then main.pas sets his velocity - the value worked out once, in the tick
    of the event, at most 11 a side (TeleCapSpeed) - and answers with ZS_Tele_Done and the player's ping;
  - the event is then "in progress": no object works for the player until the server saw him at the exit (a pad:
    flying its way) for TeleConfirm ticks in a row, and not before his ping in ticks + TeleConfirm (the late
    packets of his game come for a whole round trip). Seen at the source shape K = TeleRetryBase + 1.5 x ping ticks
    after the event (and 2K, ...) - still there since the start, or jumped back there (a late snapshot of his
    client) - he gets the same move and velocity again, at most TeleRetries times (a pad only from ConfirmFrom on);
    a way he made himself from the exit or in a pad's flight counts as done from ConfirmFrom (audit B1: a quick turn
    back, a low ceiling), a jump anywhere else ends the event. The source shape stays shut for him until the end of
    the window (at least 3K + TeleConfirm ticks);
  - an object that worked (and one the player landed or appeared in) works for him again only once he left its
    shape and its own protection time went by since (Arm10, set at every object in the editor);
  - the tape frame after every move gets TF_TELE, and the engine keeps the events of the run (CL_TELE, CL_TELE_DONE):
    a step of the tape between the source and the exit of an event, in its window, is no jump (TeleOfficialSteps).

  Bots, the dead and the spectators set nothing off. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_mem, zs_climb_replay;

const
  TELE_MAX_TUNNELS = 26;
  TELE_MAX_PADS = 26;
  { two directions of 26 two-way tunnels and 26 pads }
  TELE_MAX_OBJECTS = 2 * TELE_MAX_TUNNELS + TELE_MAX_PADS;
  { the protection after leaving an object: up to 5.0 s (tenths) }
  TELE_ARM_MAX = 50;
  TELE_MAX_VERTS = 32;
  TELE_MAX_TEXT = 64 * 1024;
  TELE_MAX_EVENTS = 2000;
  { the versions of one map data/climb-teles.txt keeps (the events of older runs name theirs) }
  TELE_KEEP_VERSIONS = 50;
  { the first line of the store's file, also when there is nothing to keep: a file without it is an older one, or
    what a crash left }
  TELE_HEAD = '#teles';
  TELE_MAX_COORD = 1000000;
  { Soldat holds a soldier to 11 pixels a tick on each axis: a velocity given is made smaller as a whole, so
    its larger part is no more and its direction stays }
  TELE_SPEED_CAP = 11.0;
  TELE_BOOST_DRIFT = 0.12;    { 7.16.1: what the gravity of the game takes from a speed upwards in a tick (trial of 7.13.0) }
  { !tplist: cells of TPLIST_CELL_W letters, TPLIST_CELLS of them in a line (160 letters, the width of a game line
    of 7.8.0) - one number to change for 3 }
  TPLIST_CELLS = 4;
  TPLIST_CELL_W = 40;

  TS_CIRCLE = 1;
  TS_RECT = 2;
  TS_POLY = 3;
  TO_TUNNEL = 1;
  TO_PAD = 2;
  TFR_ANY = 0;
  TFR_NOFLAG = 1;
  TFR_FLAG = 2;
  { what main.pas does for a slot of the mask (ZS_Tele_Value field 0) }
  TK_MOVE = 1;        { Move to the exit, then SetVelocity }
  TK_VELOCITY = 2;    { SetVelocity only (a launch pad) }
  { how an event ended (CL_TELE_DONE I[3]) }
  TE_CONFIRMED = 0;
  TE_UNCONFIRMED = 1;
  TE_ABORTED = 2;
  { an event's object as a number (CL_TELE, CL_TELE_DONE): a tunnel 1-78, a pad 101-126 }
  TELE_PAD_CODE = 100;

type
  TTeleShape = record
    Kind: LongInt;
    X, Y, R, W, H: Single;      { a circle: its centre and radius; a rectangle: its top left corner and size }
    N: LongInt;
    PX, PY: array[0..TELE_MAX_VERTS - 1] of Single;
    MinX, MinY, MaxX, MaxY: Single;
    CX, CY: Single;             { its centre: a polygon's is the centroid of its area }
    LX, LY: Single;             { the point of its label: the centre, or inside a concave polygon (v2.1 #6) }
  end;

  TTeleObject = record
    Name: AnsiString;           { A, B1, B2 (the directions of a two-way tunnel), P1 }
    Kind: LongInt;              { TO_TUNNEL, TO_PAD }
    Key: Boolean;               { the tele key sets it off (else entering) }
    FlagRule: LongInt;          { TFR_* }
    Arm10: LongInt;             { works again this long (tenths of a second) after the player left its shape }
    K10: LongInt;               { a tunnel: the speed multiplier in tenths }
    PadSet: Boolean;            { a pad: "stała" (else "mnożenie" or "boost") }
    PadBoost: Boolean;          { a pad: "boost" (7.16.0), the whole speed times Value10 across and ValueY10 up and down }
    Angle, Value10: LongInt;    { a pad: degrees (0 right, 90 up), the power or the multiplier in tenths }
    ValueY10: LongInt;          { a boost: the multiplier of the vertical speed in tenths }
    BoostX, BoostY: Char;       { 7.17.0: a boost's way across (a any, l left only, r right only) and up and down
                                  (a any, u up only, d down only); a part going another way stays as it is }
    Shape: TTeleShape;
    OutX, OutY: Single;         { a tunnel: the exit }
  end;

  TTeleSet = record
    Id: LongInt;
    Geo: AnsiString;
    Objects: array of TTeleObject;
    Tunnels, Pads: LongInt;     { letters and pads }
  end;
  TTeleSetArray = array of TTeleSet;

  TTeleEvent = record
    Tick: LongInt;              { from the first frame of the run's tape }
    Pad: Boolean;
    Name: AnsiString;
    SetId, Retries, Window, Confirm: LongInt;   { Confirm: ticks to the confirmation, -1 none }
  end;
  TTeleEventArray = array of TTeleEvent;

  TTeleStored = record
    Map: AnsiString;            { lower case }
    Id: LongInt;
    Geo, Text: AnsiString;
  end;

  { data/climb-teles.txt: "set<TAB>map<TAB>id<TAB>geo<TAB>text" for every version a map had, "off<TAB>map" for
    a map whose objects are switched off (/tele_off, the website's tele_off) }
  TTeleStore = class
  private
    FItems: array of TTeleStored;
    FOff: TStringList;
  public
    Skipped: LongInt;           { the lines LoadText left out, and the first of them: "line 7: name P123" }
    SkippedWhy: AnsiString;
    constructor Create;
    destructor Destroy; override;
    procedure Clear;
    function LoadText(const Data: AnsiString): LongInt;   { the lines taken }
    function SaveText: AnsiString;
    procedure Put(const Map: AnsiString; Id: LongInt; const Geo, Text: AnsiString);
    function Current(const Map: AnsiString; out Item: TTeleStored): Boolean;
    function Find(const Map: AnsiString; Id: LongInt; out Item: TTeleStored): Boolean;
    function IsOff(const Map: AnsiString): Boolean;
    procedure SetOff(const Map: AnsiString; Value: Boolean);
    function Count: LongInt;
    function MapCount: LongInt;
  end;

var
  { published by the engine whenever it reads settings.ini (the game thread reads them as words) }
  TeleOn: LongInt = 0;
  TeleKeyMask: LongInt = MK_CHANGE;   { 0: the objects of the key do nothing (the same key as SaveKey) }
  TeleWindow: LongInt = 30;
  TeleRetryBase: LongInt = 8;
  TeleRetries: LongInt = 2;
  TeleConfirm: LongInt = 3;
  TeleTolerance: LongInt = 16;
  { the engine's queue (set by zs_main with ClimbPush) }
  TelePush: procedure(var E: TZSEvent) = nil;

{ ---------------- the text, the shapes, the lists ---------------- }

function TeleFS: TFormatSettings;
function TeleFmt1(V: Single): AnsiString;
function TeleParse(const Text: AnsiString; out S: TTeleSet; out Why: AnsiString): Boolean;
function TeleInShape(const Sh: TTeleShape; X, Y: Single): Boolean;
{ 0 inside, else the distance to the shape }
function TeleShapeDistance(const Sh: TTeleShape; X, Y: Single): Single;
{ the object whose shape holds the point (the first of them), -1 none }
function TeleFind(const S: TTeleSet; X, Y: Single): LongInt;
function TeleObjectByName(const S: TTeleSet; const Name: AnsiString): LongInt;
procedure TeleCapSpeed(var VX, VY: Single);
{ the velocity an object gives to a soldier flying VX, VY (False: a pad that multiplies, flown against it) }
function TeleVelocity(const O: TTeleObject; VX, VY: Single; out NX, NY: Single): Boolean;
function TeleCode(const O: TTeleObject): LongInt;
function TeleCodeName(Code: LongInt): AnsiString;
{ the WorldText points of /showtele: one a point, its label next to its dot }
function TelePointCount(const S: TTeleSet): LongInt;
procedure TelePoint(const S: TTeleSet; Index: LongInt; out X, Y: Single; out Text: AnsiString);
{ the lines of !tplist (KeyText: what K stands for) }
function TeleListLines(const S: TTeleSet; const MapName, KeyText: AnsiString): TStringArray;
function TeleEventsText(const Ev: TTeleEventArray): AnsiString;
function TeleEventsParse(const Text: AnsiString; out Ev: TTeleEventArray): Boolean;
{ Official[k]: the step F[k-1] -> F[k] belongs to a tunnel event of the run (its move, a late packet that put the
  player back at the source, a move again) }
function TeleOfficialSteps(const F: TTapeFrameArray; const Ev: TTeleEventArray; const Sets: TTeleSetArray;
  Tolerance: Single): TTapeSkip;

{ ---------------- the game thread ---------------- }

{ the engine thread: the set of the map that runs (an empty one: nothing works) }
procedure TelePublish(const S: TTeleSet);
procedure TeleClearAll;
{ every frame of a climber (Playing: alive and in a team); True when an event starts in this tick (the caller
  starts an armed run there, before the move) }
function TeleFrame(Slot, Tick: LongInt; const S: TMemSoldier; Playing: Boolean): Boolean;
{ a spawn (a load of SAVE too): the event in progress ends, the object the player appears in waits as if it
  had worked }
procedure TeleSpawn(Slot, Tick: LongInt);
{ R, a full restart: the event in progress ends without a move again }
procedure TeleCancel(Slot, Tick: LongInt);
procedure TeleForget(Slot: LongInt);
function TeleBusy(Slot: LongInt): Boolean;
{ ZS_Tele_Tick: the slots main.pas moves in this tick (bit = slot - 1), then none }
function TeleTakeMask: LongInt;
{ 0 the kind (TK_*), 1 x, 2 y (hundredths), 3 vx, 4 vy (hundredths of a pixel a tick) }
function TeleValue(Slot, Field: LongInt): LongInt;
procedure TeleDone(Slot, Tick, Ok, PingMs: LongInt);
{ the tape frame of this tick follows a move (TF_TELE), once }
function TeleTakeMark(Slot: LongInt): Boolean;

implementation

const
  { the speed a frame without one counts with: the fastest a soldier goes (11 a side) }
  FAST = 15.6;
  TICK_MS = 1000 / 60;

type
  TTeleSlot = record
    { the objects of the set: Hold >= 0 - he must leave it, then wait this many ticks; ArmAt - it works for him
      again from this tick }
    Hold, ArmAt: array[0..TELE_MAX_OBJECTS - 1] of LongInt;
    Holding: LongInt;           { the objects with Hold >= 0 }
    LatchNext: Boolean;         { the next frame holds the object he stands in (a spawn, a new set) }
    LastKeys: LongInt;
    { the event in progress; OnSource - his places since the start, or since a jump back, are the source's: the move
      has not reached him (a step he made himself keeps it, a jump sets it again) }
    Busy, Told, WasNear, OnSource: Boolean;
    LastX, LastY, LastSpeed: Single;
    Kind, Code, SetId, Obj, T0, Retries, Near, Back, Exec, K, Window, ConfirmFrom, Ping: LongInt;
    Src: TTeleShape;            { the shape it started in (the set may change meanwhile) }
    SX, SY, V0X, V0Y, Speed0: Single;
    TX, TY, VX, VY: Single;     { the target (a pad: where it started) and the velocity given }
    UX, UY, Along: Single;      { a pad: its way and the speed along it that it gave }
    Boost: Boolean;             { 7.16.1: a boost zone - its way is the way of the speed it gave }
    Pending: LongInt;           { TK_* for main.pas in this tick, 0 none }
    Mark: Boolean;              { the next tape frame follows a move }
  end;

var
  FS: TFormatSettings;
  SetLock: TRTLCriticalSection;
  PublishedSet, ActiveSet: TTeleSet;
  SetChanged: LongInt = 0;
  TS: array[1..32] of TTeleSlot;
  Mask: LongInt = 0;

{ ---------------- numbers ---------------- }

function TeleFS: TFormatSettings;
begin
  Result := FS;
end;

function TeleFmt1(V: Single): AnsiString;
var
  R: Double;
begin
  R := Round(Double(V) * 10) / 10;
  if Abs(R) < 0.05 then
    R := 0;
  Result := FormatFloat('0.0', R, FS);
end;

function Num(const S: AnsiString; out V: Single): Boolean;
var
  D: Double;
begin
  Result := TryStrToFloat(S, D, FS) and not IsNan(D) and not IsInfinite(D) and (Abs(D) <= TELE_MAX_COORD) and
    (Pos('e', LowerCase(S)) = 0);
  if Result then
    V := D
  else
    V := 0;
end;

function Whole(const S: AnsiString; Lo, Hi: LongInt; out V: LongInt): Boolean;
var
  k: LongInt;
begin
  Result := False;
  V := 0;
  if (S = '') or (Length(S) > 10) then
    Exit;
  for k := 1 to Length(S) do
    if not (S[k] in ['0'..'9']) then
      Exit;
  V := StrToIntDef(S, -1);
  Result := (V >= Lo) and (V <= Hi);
end;

{ ---------------- shapes ---------------- }

function SegDist(PX, PY, AX, AY, BX, BY: Single): Single;
var
  DX, DY, L, T: Double;
begin
  DX := BX - AX;
  DY := BY - AY;
  L := DX * DX + DY * DY;
  if L <= 0 then
    T := 0
  else
    T := EnsureRange(((PX - AX) * DX + (PY - AY) * DY) / L, 0, 1);
  Result := Sqrt(Sqr(PX - (AX + T * DX)) + Sqr(PY - (AY + T * DY)));
end;

function PolyInside(const Sh: TTeleShape; X, Y: Single): Boolean;
var
  i, j: LongInt;
begin
  Result := False;
  j := Sh.N - 1;
  for i := 0 to Sh.N - 1 do
  begin
    { the edge itself counts as inside }
    if SegDist(X, Y, Sh.PX[i], Sh.PY[i], Sh.PX[j], Sh.PY[j]) < 0.01 then
      Exit(True);
    if ((Sh.PY[i] > Y) <> (Sh.PY[j] > Y)) and
       (X < (Sh.PX[j] - Sh.PX[i]) * (Y - Sh.PY[i]) / (Sh.PY[j] - Sh.PY[i]) + Sh.PX[i]) then
      Result := not Result;
    j := i;
  end;
end;

function TeleInShape(const Sh: TTeleShape; X, Y: Single): Boolean;
begin
  if (X < Sh.MinX) or (X > Sh.MaxX) or (Y < Sh.MinY) or (Y > Sh.MaxY) then
    Exit(False);
  case Sh.Kind of
    TS_CIRCLE: Result := Sqr(X - Sh.X) + Sqr(Y - Sh.Y) <= Sqr(Sh.R);
    TS_RECT: Result := True;
    TS_POLY: Result := PolyInside(Sh, X, Y);
    else Result := False;
  end;
end;

function TeleShapeDistance(const Sh: TTeleShape; X, Y: Single): Single;
var
  i, j: LongInt;
  D: Single;
begin
  if TeleInShape(Sh, X, Y) then
    Exit(0);
  case Sh.Kind of
    TS_CIRCLE: Result := Max(0, Sqrt(Sqr(X - Sh.X) + Sqr(Y - Sh.Y)) - Sh.R);
    TS_RECT: Result := Sqrt(Sqr(Max(Max(Sh.MinX - X, 0), X - Sh.MaxX)) + Sqr(Max(Max(Sh.MinY - Y, 0), Y - Sh.MaxY)));
    TS_POLY:
      begin
        Result := MaxSingle;
        j := Sh.N - 1;
        for i := 0 to Sh.N - 1 do
        begin
          D := SegDist(X, Y, Sh.PX[i], Sh.PY[i], Sh.PX[j], Sh.PY[j]);
          if D < Result then
            Result := D;
          j := i;
        end;
      end;
    else Result := MaxSingle;
  end;
end;

function Cross(AX, AY, BX, BY, CX, CY: Double): Double;
begin
  Result := (BX - AX) * (CY - AY) - (BY - AY) * (CX - AX);
end;

{ two edges that cross or touch (no common corner) }
function SegsMeet(AX, AY, BX, BY, CX, CY, DX, DY: Double): Boolean;
var
  D1, D2, D3, D4: Double;
begin
  D1 := Cross(CX, CY, DX, DY, AX, AY);
  D2 := Cross(CX, CY, DX, DY, BX, BY);
  D3 := Cross(AX, AY, BX, BY, CX, CY);
  D4 := Cross(AX, AY, BX, BY, DX, DY);
  if ((D1 > 0) <> (D2 > 0)) and (D1 <> 0) and (D2 <> 0) and ((D3 > 0) <> (D4 > 0)) and (D3 <> 0) and (D4 <> 0) then
    Exit(True);
  Result := ((D1 = 0) and (SegDist(AX, AY, CX, CY, DX, DY) < 1E-6)) or ((D2 = 0) and (SegDist(BX, BY, CX, CY, DX, DY) < 1E-6)) or
    ((D3 = 0) and (SegDist(CX, CY, AX, AY, BX, BY) < 1E-6)) or ((D4 = 0) and (SegDist(DX, DY, AX, AY, BX, BY) < 1E-6));
end;

function PolySimple(const Sh: TTeleShape): Boolean;
var
  i, j, n: LongInt;
begin
  Result := True;
  n := Sh.N;
  for i := 0 to n - 1 do
    for j := i + 1 to n - 1 do
    begin
      { neighbours share a corner }
      if (j = i + 1) or ((i = 0) and (j = n - 1)) then
        Continue;
      if SegsMeet(Sh.PX[i], Sh.PY[i], Sh.PX[(i + 1) mod n], Sh.PY[(i + 1) mod n],
        Sh.PX[j], Sh.PY[j], Sh.PX[(j + 1) mod n], Sh.PY[(j + 1) mod n]) then
        Exit(False);
    end;
end;

function PolyArea(const Sh: TTeleShape): Double;
var
  i, j: LongInt;
begin
  Result := 0;
  j := Sh.N - 1;
  for i := 0 to Sh.N - 1 do
  begin
    Result := Result + (Double(Sh.PX[j]) * Sh.PY[i] - Double(Sh.PX[i]) * Sh.PY[j]);
    j := i;
  end;
  Result := Result / 2;
end;

{ the middle of the widest piece of the line y = Y inside the polygon (a concave polygon whose centroid lies
  outside it, v2.1 #6) }
function WidestMiddle(const Sh: TTeleShape; Y: Single; out X: Single): Boolean;
var
  Xs: array[0..TELE_MAX_VERTS] of Double;
  n, i, j, a, b: LongInt;
  T: Double;
  Best: Double;
begin
  n := 0;
  j := Sh.N - 1;
  for i := 0 to Sh.N - 1 do
  begin
    if ((Sh.PY[i] <= Y) and (Y < Sh.PY[j])) or ((Sh.PY[j] <= Y) and (Y < Sh.PY[i])) then
    begin
      Xs[n] := Sh.PX[i] + (Y - Sh.PY[i]) * (Double(Sh.PX[j]) - Sh.PX[i]) / (Double(Sh.PY[j]) - Sh.PY[i]);
      Inc(n);
    end;
    j := i;
  end;
  { sort the crossings }
  for a := 1 to n - 1 do
  begin
    T := Xs[a];
    b := a - 1;
    while (b >= 0) and (Xs[b] > T) do
    begin
      Xs[b + 1] := Xs[b];
      Dec(b);
    end;
    Xs[b + 1] := T;
  end;
  Result := False;
  Best := -1;
  X := 0;
  a := 0;
  while a + 1 < n do
  begin
    if Xs[a + 1] - Xs[a] > Best then
    begin
      Best := Xs[a + 1] - Xs[a];
      X := (Xs[a] + Xs[a + 1]) / 2;
      Result := True;
    end;
    Inc(a, 2);
  end;
end;

procedure ShapePrepare(var Sh: TTeleShape);
var
  i, j: LongInt;
  A, C, SX, SY: Double;
  MX: Single;
begin
  case Sh.Kind of
    TS_CIRCLE:
      begin
        Sh.MinX := Sh.X - Sh.R;
        Sh.MaxX := Sh.X + Sh.R;
        Sh.MinY := Sh.Y - Sh.R;
        Sh.MaxY := Sh.Y + Sh.R;
        Sh.CX := Sh.X;
        Sh.CY := Sh.Y;
      end;
    TS_RECT:
      begin
        Sh.MinX := Sh.X;
        Sh.MaxX := Sh.X + Sh.W;
        Sh.MinY := Sh.Y;
        Sh.MaxY := Sh.Y + Sh.H;
        Sh.CX := Sh.X + Sh.W / 2;
        Sh.CY := Sh.Y + Sh.H / 2;
      end;
    TS_POLY:
      begin
        Sh.MinX := Sh.PX[0];
        Sh.MaxX := Sh.PX[0];
        Sh.MinY := Sh.PY[0];
        Sh.MaxY := Sh.PY[0];
        for i := 1 to Sh.N - 1 do
        begin
          Sh.MinX := Min(Sh.MinX, Sh.PX[i]);
          Sh.MaxX := Max(Sh.MaxX, Sh.PX[i]);
          Sh.MinY := Min(Sh.MinY, Sh.PY[i]);
          Sh.MaxY := Max(Sh.MaxY, Sh.PY[i]);
        end;
        A := 0;
        SX := 0;
        SY := 0;
        j := Sh.N - 1;
        for i := 0 to Sh.N - 1 do
        begin
          C := Double(Sh.PX[j]) * Sh.PY[i] - Double(Sh.PX[i]) * Sh.PY[j];
          A := A + C;
          SX := SX + (Double(Sh.PX[j]) + Sh.PX[i]) * C;
          SY := SY + (Double(Sh.PY[j]) + Sh.PY[i]) * C;
          j := i;
        end;
        A := A / 2;
        if Abs(A) > 1E-9 then
        begin
          Sh.CX := SX / (6 * A);
          Sh.CY := SY / (6 * A);
        end
        else
        begin
          Sh.CX := (Sh.MinX + Sh.MaxX) / 2;
          Sh.CY := (Sh.MinY + Sh.MaxY) / 2;
        end;
      end;
  end;
  Sh.LX := Sh.CX;
  Sh.LY := Sh.CY;
  if (Sh.Kind = TS_POLY) and not PolyInside(Sh, Sh.CX, Sh.CY) and WidestMiddle(Sh, Sh.CY, MX) then
    Sh.LX := MX;
end;

function ShapeParse(const P: TStringArray; var i: LongInt; out Sh: TTeleShape; out Why: AnsiString): Boolean;
var
  k, n: LongInt;
begin
  Result := False;
  Sh := Default(TTeleShape);
  Why := 'shape';
  if i > High(P) then
    Exit;
  if P[i] = 'c' then
  begin
    Sh.Kind := TS_CIRCLE;
    if (i + 3 > High(P)) or not Num(P[i + 1], Sh.X) or not Num(P[i + 2], Sh.Y) or not Num(P[i + 3], Sh.R) or
       (Sh.R < 8) or (Sh.R > 1024) then
    begin
      Why := 'circle (radius 8-1024)';
      Exit;
    end;
    Inc(i, 4);
  end
  else if P[i] = 'r' then
  begin
    Sh.Kind := TS_RECT;
    if (i + 4 > High(P)) or not Num(P[i + 1], Sh.X) or not Num(P[i + 2], Sh.Y) or not Num(P[i + 3], Sh.W) or
       not Num(P[i + 4], Sh.H) or (Sh.W < 8) or (Sh.W > 4096) or (Sh.H < 8) or (Sh.H > 4096) then
    begin
      Why := 'rectangle (sides 8-4096)';
      Exit;
    end;
    Inc(i, 5);
  end
  else if P[i] = 'p' then
  begin
    Sh.Kind := TS_POLY;
    if (i + 1 > High(P)) or not Whole(P[i + 1], 3, TELE_MAX_VERTS, n) or (i + 1 + 2 * n > High(P)) then
    begin
      Why := 'polygon (3-32 corners)';
      Exit;
    end;
    Sh.N := n;
    for k := 0 to n - 1 do
      if not Num(P[i + 2 + 2 * k], Sh.PX[k]) or not Num(P[i + 3 + 2 * k], Sh.PY[k]) then
      begin
        Why := 'polygon corner';
        Exit;
      end;
    if (Abs(PolyArea(Sh)) < 1) or not PolySimple(Sh) then
    begin
      Why := 'polygon (not simple)';
      Exit;
    end;
    Inc(i, 2 + 2 * n);
  end
  else
    Exit;
  ShapePrepare(Sh);
  Result := True;
end;

function GoodName(const Name: AnsiString; Pad: Boolean): Boolean;
var
  n: LongInt;
begin
  if Pad then
    Result := (Length(Name) >= 2) and (Name[1] = 'P') and Whole(Copy(Name, 2, MaxInt), 1, TELE_MAX_PADS, n) and
      (IntToStr(n) = Copy(Name, 2, MaxInt))
  else
    Result := ((Length(Name) = 1) and (Name[1] in ['A'..'Z'])) or
      ((Length(Name) = 2) and (Name[1] in ['A'..'Z']) and (Name[2] in ['1', '2']));
end;

{ the object of the tunnel direction named so, -1 for none (the pads P1 and P2 are no directions of a tunnel P) }
function TunnelIndex(const S: TTeleSet; const Name: AnsiString): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(S.Objects) do
    if (S.Objects[k].Kind = TO_TUNNEL) and (S.Objects[k].Name = Name) then
      Exit(k);
  Result := -1;
end;

function TeleParse(const Text: AnsiString; out S: TTeleSet; out Why: AnsiString): Boolean;
var
  Segs, P: TStringArray;
  k, i, j, n, v: LongInt;
  O: TTeleObject;
  Letters: set of Char;
  Seen: TStringList;
  L: Char;
begin
  Result := False;
  S := Default(TTeleSet);
  Why := '';
  if (Text = '') or (Length(Text) > TELE_MAX_TEXT) then
  begin
    Why := 'size';
    Exit;
  end;
  for k := 1 to Length(Text) do
    if not (Text[k] in ['0'..'9', 'A'..'Z', 'a'..'z', '.', ',', ';', '-']) then
    begin
      Why := 'character';
      Exit;
    end;
  Segs := Text.Split([';']);
  if (Length(Segs) < 3) or (Segs[0] <> 'v2') then
  begin
    Why := 'format (v2;id;geo;...)';
    Exit;
  end;
  if not Whole(Segs[1], 1, MaxInt, S.Id) then
  begin
    Why := 'set number';
    Exit;
  end;
  S.Geo := LowerCase(Segs[2]);
  if Length(S.Geo) > 16 then
  begin
    Why := 'map revision';
    Exit;
  end;
  for k := 1 to Length(S.Geo) do
    if not (S.Geo[k] in ['0'..'9', 'a'..'f']) then
    begin
      Why := 'map revision';
      Exit;
    end;
  Letters := [];
  Seen := TStringList.Create;
  try
    Seen.Sorted := True;
    for k := 3 to High(Segs) do
    begin
      if Segs[k] = '' then
        Continue;
      P := Segs[k].Split([',']);
      O := Default(TTeleObject);
      if (Length(P) < 2) or ((P[0] <> 'T') and (P[0] <> 'P')) then
      begin
        Why := 'object ' + IntToStr(k - 2);
        Exit;
      end;
      O.Name := P[1];
      if P[0] = 'T' then
        O.Kind := TO_TUNNEL
      else
        O.Kind := TO_PAD;
      if not GoodName(O.Name, O.Kind = TO_PAD) or (Seen.IndexOf(O.Name) >= 0) then
      begin
        Why := 'name ' + Copy(O.Name, 1, 8);
        Exit;
      end;
      Seen.Add(O.Name);
      Why := O.Name + ': ';
      if Length(P) < 7 then
      begin
        Why := Why + 'too short';
        Exit;
      end;
      if (P[2] <> 'a') and (P[2] <> 'k') then
      begin
        Why := Why + 'trigger';
        Exit;
      end;
      O.Key := P[2] = 'k';
      if P[3] = 'a' then
        O.FlagRule := TFR_ANY
      else if P[3] = 'n' then
        O.FlagRule := TFR_NOFLAG
      else if P[3] = 'f' then
        O.FlagRule := TFR_FLAG
      else
      begin
        Why := Why + 'flag rule';
        Exit;
      end;
      if not Whole(P[4], 0, TELE_ARM_MAX, O.Arm10) then
      begin
        Why := Why + 'protection (0-50 tenths)';
        Exit;
      end;
      if O.Kind = TO_TUNNEL then
      begin
        if not Whole(P[5], 0, 40, O.K10) then
        begin
          Why := Why + 'speed (0-40 tenths)';
          Exit;
        end;
        i := 6;
        if not ShapeParse(P, i, O.Shape, Why) then
        begin
          Why := O.Name + ': ' + Why;
          Exit;
        end;
        if (i + 1 <> High(P)) or not Num(P[i], O.OutX) or not Num(P[i + 1], O.OutY) then
        begin
          Why := O.Name + ': exit';
          Exit;
        end;
        Include(Letters, O.Name[1]);
      end
      else
      begin
        { a boost may name its ways after the b: across a/l/r, up and down a/u/d ("bau"; "b" = "baa") }
        if (Length(P) < 9) or ((P[5] <> 's') and (P[5] <> 'm') and (P[5] <> 'b') and not ((Length(P[5]) = 3) and
          (P[5][1] = 'b') and (P[5][2] in ['a', 'l', 'r']) and (P[5][3] in ['a', 'u', 'd']))) then
        begin
          Why := Why + 'mode or angle';
          Exit;
        end;
        O.PadSet := P[5] = 's';
        O.PadBoost := P[5][1] = 'b';
        O.BoostX := 'a';
        O.BoostY := 'a';
        if Length(P[5]) = 3 then
        begin
          O.BoostX := P[5][2];
          O.BoostY := P[5][3];
        end;
        if O.PadBoost then
        begin
          { a boost: the multipliers across and up and down, in tenths, in the places of the angle and the value }
          if not Whole(P[6], 0, 40, O.Value10) or not Whole(P[7], 0, 40, O.ValueY10) then
          begin
            Why := Why + 'multiplier';
            Exit;
          end;
        end
        else
        begin
          if not Whole(P[6], 0, 359, O.Angle) then
          begin
            Why := Why + 'mode or angle';
            Exit;
          end;
          if O.PadSet then
            v := 110
          else
            v := 40;
          if not Whole(P[7], Ord(O.PadSet) * 5, v, O.Value10) then
          begin
            Why := Why + 'power or multiplier';
            Exit;
          end;
        end;
        i := 8;
        if not ShapeParse(P, i, O.Shape, Why) or (i <> Length(P)) then
        begin
          Why := O.Name + ': ' + Why;
          Exit;
        end;
        Inc(S.Pads);
      end;
      n := Length(S.Objects);
      { the slots of the game thread have room for so many (TTeleSlot) }
      if n >= TELE_MAX_OBJECTS then
      begin
        Why := Format('more than %d objects', [TELE_MAX_OBJECTS]);
        Exit;
      end;
      SetLength(S.Objects, n + 1);
      S.Objects[n] := O;
    end;
    { a two-way tunnel has both directions and no third one }
    for L := 'A' to 'Z' do
      if L in Letters then
      begin
        Inc(S.Tunnels);
        i := TunnelIndex(S, L);
        j := TunnelIndex(S, L + '1');
        n := TunnelIndex(S, L + '2');
        if ((i >= 0) and ((j >= 0) or (n >= 0))) or ((i < 0) and ((j < 0) or (n < 0))) then
        begin
          Why := L + ': a two-way tunnel needs ' + L + '1 and ' + L + '2';
          Exit;
        end;
      end;
    Why := '';
    Result := True;
  finally
    Seen.Free;
    if not Result then
      S := Default(TTeleSet);
  end;
end;

function TeleFind(const S: TTeleSet; X, Y: Single): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(S.Objects) do
    if TeleInShape(S.Objects[k].Shape, X, Y) then
      Exit(k);
  Result := -1;
end;

function TeleObjectByName(const S: TTeleSet; const Name: AnsiString): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(S.Objects) do
    if S.Objects[k].Name = Name then
      Exit(k);
  Result := -1;
end;

procedure TeleCapSpeed(var VX, VY: Single);
var
  M: Single;
begin
  M := Max(Abs(VX), Abs(VY));
  if M > TELE_SPEED_CAP then
  begin
    VX := VX * TELE_SPEED_CAP / M;
    VY := VY * TELE_SPEED_CAP / M;
  end;
end;

{ ---------------- /showtele, !tplist ---------------- }

function InLabel(const O: TTeleObject): AnsiString;
begin
  if O.Kind = TO_PAD then
    Result := O.Name
  else
    Result := O.Name + ':IN';
end;

function Codes(const O: TTeleObject): AnsiString;
begin
  Result := '';
  if O.Key then
    Result := Result + ' K';
  if O.FlagRule = TFR_FLAG then
    Result := Result + ' F'
  else if O.FlagRule = TFR_NOFLAG then
    Result := Result + ' N';
  if (O.Kind = TO_TUNNEL) and (O.K10 <> 10) then
    Result := Result + ' x' + TeleFmt1(O.K10 / 10);
end;

function PadValue(const O: TTeleObject): AnsiString;
begin
  if O.PadSet then
    Result := TeleFmt1(O.Value10 / 10)
  else
  begin
    Result := 'x' + TeleFmt1(O.Value10 / 10);
    if O.PadBoost and (O.ValueY10 <> O.Value10) then
      Result := Result + '/' + TeleFmt1(O.ValueY10 / 10);
  end;
end;

{ the way of a pad: its angle, B for a boost (7.17.0: with < > ^ v for a part that works one way only) }
function PadWay(const O: TTeleObject): AnsiString;
begin
  if O.PadBoost then
  begin
    Result := 'B';
    case O.BoostX of
      'l': Result := Result + '<';
      'r': Result := Result + '>';
    end;
    case O.BoostY of
      'u': Result := Result + '^';
      'd': Result := Result + 'v';
    end;
  end
  else
    Result := IntToStr(O.Angle);
end;

{ 7.17.0: does this part of a boost work for a part of the speed S (a way of its own: 0.5 px/tick or more that way) }
function BoostPart(Way: Char; S: Single): Boolean;
begin
  case Way of
    'l', 'u': Result := S <= -0.5;
    'r', 'd': Result := S >= 0.5;
  else
    Result := True;
  end;
end;

function TeleVelocity(const O: TTeleObject; VX, VY: Single; out NX, NY: Single): Boolean;
var
  UX, UY, C, K: Single;
begin
  Result := True;
  if O.Kind = TO_TUNNEL then
  begin
    NX := VX * O.K10 / 10;
    NY := VY * O.K10 / 10;
  end
  else if O.PadBoost then
  begin
    { a boost: the whole speed times its multipliers, whatever its way (7.17.0: a part with a way of its own only when
      it goes that way, else that part stays); nothing when he hardly moves or when no part changes }
    NX := VX;
    NY := VY;
    if Sqr(VX) + Sqr(VY) < 0.25 then
      Exit(False);
    if BoostPart(O.BoostX, VX) then
      NX := VX * O.Value10 / 10;
    if BoostPart(O.BoostY, VY) then
      NY := VY * O.ValueY10 / 10;
    if (Abs(NX - VX) < 0.05) and (Abs(NY - VY) < 0.05) then
    begin
      NX := VX;
      NY := VY;
      Exit(False);
    end;
  end
  else
  begin
    { 0 degrees is right, 90 up: the y of the game grows downwards }
    UX := Cos(DegToRad(O.Angle));
    UY := -Sin(DegToRad(O.Angle));
    if O.PadSet then
    begin
      NX := UX * O.Value10 / 10;
      NY := UY * O.Value10 / 10;
    end
    else
    begin
      { the part along the pad's way times k, the part across it stays; nothing when he does not fly its way }
      C := VX * UX + VY * UY;
      if C < 0.5 then
      begin
        NX := VX;
        NY := VY;
        Exit(False);
      end;
      K := O.Value10 / 10;
      NX := VX + (K - 1) * C * UX;
      NY := VY + (K - 1) * C * UY;
    end;
  end;
  TeleCapSpeed(NX, NY);
end;

function TeleCode(const O: TTeleObject): LongInt;
begin
  if O.Kind = TO_PAD then
    Result := TELE_PAD_CODE + StrToIntDef(Copy(O.Name, 2, 2), 0)
  else
  begin
    Result := (Ord(O.Name[1]) - Ord('A')) * 3 + 1;
    if Length(O.Name) = 2 then
      Inc(Result, Ord(O.Name[2]) - Ord('0'));
  end;
end;

function TeleCodeName(Code: LongInt): AnsiString;
begin
  if (Code > TELE_PAD_CODE) and (Code <= TELE_PAD_CODE + TELE_MAX_PADS) then
    Result := 'P' + IntToStr(Code - TELE_PAD_CODE)
  else if (Code >= 1) and (Code <= 3 * TELE_MAX_TUNNELS) then
  begin
    Result := Chr(Ord('A') + (Code - 1) div 3);
    if (Code - 1) mod 3 > 0 then
      Result := Result + IntToStr((Code - 1) mod 3);
  end
  else
    Result := '?';
end;

{ two for every object: its entry (a pad's centre) and its exit (the head of a pad's arrow) }
function TelePointCount(const S: TTeleSet): LongInt;
begin
  Result := 2 * Length(S.Objects);
end;

{ point 2k is the entry (the centre of a pad) of object k, 2k + 1 its exit (the head of a pad's arrow, 32 pixels
  along its direction) }
procedure TelePoint(const S: TTeleSet; Index: LongInt; out X, Y: Single; out Text: AnsiString);
var
  O: TTeleObject;
begin
  X := 0;
  Y := 0;
  Text := '';
  if (Index < 0) or (Index div 2 > High(S.Objects)) then
    Exit;
  O := S.Objects[Index div 2];
  if Index mod 2 = 0 then
  begin
    X := O.Shape.LX;
    Y := O.Shape.LY;
    if O.Kind = TO_PAD then
      Text := '. ' + O.Name + ' ' + PadWay(O) + ' ' + PadValue(O) + Codes(O)
    else
      Text := '. ' + InLabel(O) + Codes(O);
  end
  else if O.Kind = TO_PAD then
  begin
    { the head of a pad's arrow; a boost has no way: its second dot sits on the first }
    X := O.Shape.LX;
    Y := O.Shape.LY;
    if not O.PadBoost then
    begin
      X := X + 32 * Cos(DegToRad(O.Angle));
      Y := Y - 32 * Sin(DegToRad(O.Angle));
    end;
    Text := '.';
  end
  else
  begin
    X := O.OutX;
    Y := O.OutY;
    Text := '. ' + O.Name + ':OUT';
  end;
end;

function Cell(const Name: AnsiString; X, Y: Single; const Extra: AnsiString): AnsiString;
var
  SX, SY: AnsiString;
begin
  SX := TeleFmt1(X);
  SY := TeleFmt1(Y);
  Result := Name + StringOfChar(' ', Max(1, 7 - Length(Name))) + StringOfChar(' ', Max(0, 9 - Length(SX))) + SX +
    StringOfChar(' ', Max(1, 9 - Length(SY))) + SY + Extra;
end;

procedure Rows(const Cells: TStringArray; var Lines: TStringArray);
var
  k, n: LongInt;
  Line: AnsiString;
begin
  Line := '';
  n := 0;
  for k := 0 to High(Cells) do
  begin
    if n = TPLIST_CELLS then
    begin
      SetLength(Lines, Length(Lines) + 1);
      Lines[High(Lines)] := TrimRight(Line);
      Line := '';
      n := 0;
    end;
    if n > 0 then
      Line := Line + StringOfChar(' ', Max(1, TPLIST_CELL_W - Length(Cells[k - 1])));
    Line := Line + Cells[k];
    Inc(n);
  end;
  if n > 0 then
  begin
    SetLength(Lines, Length(Lines) + 1);
    Lines[High(Lines)] := TrimRight(Line);
  end;
end;

function Plural(n: LongInt; const Word: AnsiString): AnsiString;
begin
  Result := IntToStr(n) + ' ' + Word;
  if n <> 1 then
    Result := Result + 's';
end;

function TeleListLines(const S: TTeleSet; const MapName, KeyText: AnsiString): TStringArray;
var
  T, P: TStringArray;
  k: LongInt;
  O: TTeleObject;
  V: AnsiString;
  Boost, Ways: Boolean;
begin
  Result := nil;
  T := nil;
  P := nil;
  Boost := False;
  Ways := False;
  SetLength(Result, 1);
  Result[0] := Format('Tele on %s, set #%d: %s, %s. K = %s, F = with the flag only, N = without the flag only, ' +
    'x = speed multiplier', [MapName, S.Id, Plural(S.Tunnels, 'tunnel'), Plural(S.Pads, 'pad'), KeyText]);
  for k := 0 to High(S.Objects) do
  begin
    O := S.Objects[k];
    if O.Kind = TO_TUNNEL then
    begin
      SetLength(T, Length(T) + 2);
      T[High(T) - 1] := Cell(InLabel(O), O.Shape.LX, O.Shape.LY, Codes(O));
      T[High(T)] := Cell(O.Name + ':OUT', O.OutX, O.OutY, '');
    end
    else
    begin
      V := PadWay(O);
      Boost := Boost or O.PadBoost;
      Ways := Ways or (O.PadBoost and (Length(V) > 1));
      SetLength(P, Length(P) + 1);
      P[High(P)] := Cell(O.Name, O.Shape.LX, O.Shape.LY, StringOfChar(' ', Max(1, 4 - Length(V))) + V +
        StringOfChar(' ', Max(1, 5 - Length(PadValue(O)))) + PadValue(O) + Codes(O));
    end;
  end;
  Rows(T, Result);
  if Length(P) > 0 then
  begin
    SetLength(Result, Length(Result) + 1);
    Result[High(Result)] := 'Pads: angle (0 = right, 90 = up), power in px/tick or x = multiplier along the angle';
    { 7.17.0: with ways, a shorter boost text so the line stays within the 160 letters of a game line }
    if Ways then
      Result[High(Result)] := Result[High(Result)] + ', B = boost: speed times x (across/up+down; < > ^ v = that way only)'
    else if Boost then
      Result[High(Result)] := Result[High(Result)] + ', B = boost: the whole speed times x (across/up and down)';
    Rows(P, Result);
  end;
end;

{ ---------------- the events of a run ---------------- }

function TeleEventsText(const Ev: TTeleEventArray): AnsiString;
const
  { whole events only, within a TEXT column and a text of the run record (65535) }
  MAX_TEXT = 60000;
var
  k: LongInt;
  Kind: Char;
  One: AnsiString;
begin
  Result := '';
  for k := 0 to Min(High(Ev), TELE_MAX_EVENTS - 1) do
  begin
    if Ev[k].Pad then
      Kind := 'p'
    else
      Kind := 't';
    One := Format('%d,%s,%s,%d,%d,%d,%d', [Ev[k].Tick, Kind, Ev[k].Name, Ev[k].SetId, Ev[k].Retries, Ev[k].Window,
      Ev[k].Confirm]);
    if Length(Result) + Length(One) + 1 > MAX_TEXT then
      Break;
    if k > 0 then
      Result := Result + ';';
    Result := Result + One;
  end;
end;

function TeleEventsParse(const Text: AnsiString; out Ev: TTeleEventArray): Boolean;
var
  Items, P: TStringArray;
  k, n: LongInt;
  E: TTeleEvent;
begin
  Ev := nil;
  Result := True;
  if Text = '' then
    Exit;
  Items := Text.Split([';']);
  for k := 0 to Min(High(Items), TELE_MAX_EVENTS - 1) do
  begin
    P := Items[k].Split([',']);
    E := Default(TTeleEvent);
    if (Length(P) <> 7) or ((P[1] <> 't') and (P[1] <> 'p')) or not GoodName(P[2], P[1] = 'p') or
       not Whole(P[0], 0, MaxInt, E.Tick) or not Whole(P[3], 1, MaxInt, E.SetId) or
       not Whole(P[4], 0, 100, E.Retries) or not Whole(P[5], 0, 100000, E.Window) then
      Exit(False);
    E.Confirm := StrToIntDef(P[6], -2);
    if (E.Confirm < -1) or (E.Confirm > 100000) then
      Exit(False);
    E.Pad := P[1] = 'p';
    E.Name := P[2];
    n := Length(Ev);
    SetLength(Ev, n + 1);
    Ev[n] := E;
  end;
end;

function FrameSpeed(const F: TTapeFrame): Single;
begin
  if F.State and TF_VEL <> 0 then
    Result := Sqrt(Sqr(F.VX) + Sqr(F.VY))
  else
    Result := FAST;
end;

function TeleOfficialSteps(const F: TTapeFrameArray; const Ev: TTeleEventArray; const Sets: TTeleSetArray;
  Tolerance: Single): TTapeSkip;
var
  e, s, o, k, Lo, Hi, Mid, T: LongInt;
  Grow: Single;
  Sh: TTeleShape;
  OX, OY: Single;

  function AtSource(const A: TTapeFrame): Boolean;
  begin
    Result := TeleShapeDistance(Sh, A.X, A.Y) <= Grow;
  end;

  function AtExit(const A: TTapeFrame): Boolean;
  begin
    Result := Sqrt(Sqr(A.X - OX) + Sqr(A.Y - OY)) <= Grow;
  end;

begin
  Result := nil;
  if (Length(F) < 2) or (Length(Ev) = 0) then
    Exit;
  SetLength(Result, Length(F));
  for e := 0 to High(Ev) do
  begin
    if Ev[e].Pad then
      Continue;
    o := -1;
    s := 0;
    while s <= High(Sets) do
    begin
      if Sets[s].Id = Ev[e].SetId then
      begin
        o := TeleObjectByName(Sets[s], Ev[e].Name);
        Break;
      end;
      Inc(s);
    end;
    if (o < 0) or (Sets[s].Objects[o].Kind <> TO_TUNNEL) then
      Continue;
    Sh := Sets[s].Objects[o].Shape;
    OX := Sets[s].Objects[o].OutX;
    OY := Sets[s].Objects[o].OutY;
    T := F[0].Tick + Ev[e].Tick;
    { the first frame of the event's tick (the frames come in the order of their ticks) }
    Lo := 0;
    Hi := Length(F);
    while Lo < Hi do
    begin
      Mid := Lo + (Hi - Lo) div 2;
      if F[Mid].Tick < T then
        Lo := Mid + 1
      else
        Hi := Mid;
    end;
    k := Max(Lo + 1, 1);
    while (k <= High(F)) and (F[k].Tick <= T + Max(Ev[e].Window, 1) + 1) do
    begin
      if (F[k].Tick - F[k - 1].Tick = 1) and (F[k - 1].Tick >= T) then
      begin
        Grow := Tolerance + (F[k].Tick - T) * Max(Max(FrameSpeed(F[k - 1]), FrameSpeed(F[k])), 1);
        if (AtSource(F[k - 1]) and AtExit(F[k])) or (AtExit(F[k - 1]) and AtSource(F[k])) then
          Result[k] := True;
      end;
      Inc(k);
    end;
  end;
end;

{ ---------------- the store ---------------- }

constructor TTeleStore.Create;
begin
  inherited Create;
  FOff := TStringList.Create;
  FOff.Sorted := True;
  FOff.Duplicates := dupIgnore;
end;

destructor TTeleStore.Destroy;
begin
  FOff.Free;
  inherited Destroy;
end;

procedure TTeleStore.Clear;
begin
  FItems := nil;
  FOff.Clear;
  Skipped := 0;
  SkippedWhy := '';
end;

function TTeleStore.Count: LongInt;
begin
  Result := Length(FItems);
end;

function TTeleStore.MapCount: LongInt;
var
  k, First: LongInt;
begin
  Result := 0;
  for k := 0 to High(FItems) do
  begin
    First := 0;
    while FItems[First].Map <> FItems[k].Map do
      Inc(First);
    Inc(Result, Ord(First = k));
  end;
end;

function TTeleStore.LoadText(const Data: AnsiString): LongInt;
var
  L: TStringList;
  P: TStringArray;
  k, Id: LongInt;
  S: TTeleSet;
  Why: AnsiString;
begin
  Clear;
  Result := 0;
  L := TStringList.Create;
  try
    L.Text := Data;
    for k := 0 to L.Count - 1 do
    begin
      P := L[k].Split([#9]);
      Why := 'fields (set, map, number, revision, text)';
      if (Length(P) = 2) and (P[0] = 'off') and (P[1] <> '') then
      begin
        SetOff(P[1], True);
        Inc(Result);
      end
      else if (Length(P) = 5) and (P[0] = 'set') and (P[1] <> '') and Whole(P[2], 1, MaxInt, Id) and
        TeleParse(P[4], S, Why) and (S.Id = Id) then
      begin
        Put(P[1], Id, P[3], P[4]);
        Inc(Result);
      end
      else if (Trim(L[k]) <> '') and (L[k][1] <> '#') then
      begin
        Inc(Skipped);
        if Why = '' then
          Why := 'set number';
        if Skipped = 1 then
          SkippedWhy := Format('line %d: %s', [k + 1, Why]);
      end;
    end;
  finally
    L.Free;
  end;
end;

function TTeleStore.SaveText: AnsiString;
var
  k: LongInt;
begin
  Result := TELE_HEAD + #10;
  for k := 0 to High(FItems) do
    Result := Result + 'set'#9 + FItems[k].Map + #9 + IntToStr(FItems[k].Id) + #9 + FItems[k].Geo + #9 +
      FItems[k].Text + #10;
  for k := 0 to FOff.Count - 1 do
    Result := Result + 'off'#9 + FOff[k] + #10;
end;

procedure TTeleStore.Put(const Map: AnsiString; Id: LongInt; const Geo, Text: AnsiString);
var
  k, n, Oldest, Kept: LongInt;
  M: AnsiString;
begin
  M := LowerCase(Map);
  n := -1;
  for k := 0 to High(FItems) do
    if (FItems[k].Map = M) and (FItems[k].Id = Id) then
      n := k;
  if n < 0 then
  begin
    n := Length(FItems);
    SetLength(FItems, n + 1);
  end;
  FItems[n].Map := M;
  FItems[n].Id := Id;
  FItems[n].Geo := LowerCase(Geo);
  FItems[n].Text := Text;
  { the oldest versions of the map go beyond TELE_KEEP_VERSIONS }
  repeat
    Kept := 0;
    Oldest := -1;
    for k := 0 to High(FItems) do
      if FItems[k].Map = M then
      begin
        Inc(Kept);
        if (Oldest < 0) or (FItems[k].Id < FItems[Oldest].Id) then
          Oldest := k;
      end;
    if Kept <= TELE_KEEP_VERSIONS then
      Break;
    Delete(FItems, Oldest, 1);
  until False;
end;

function TTeleStore.Current(const Map: AnsiString; out Item: TTeleStored): Boolean;
var
  k, Best: LongInt;
  M: AnsiString;
begin
  M := LowerCase(Map);
  Best := -1;
  for k := 0 to High(FItems) do
    if (FItems[k].Map = M) and ((Best < 0) or (FItems[k].Id > FItems[Best].Id)) then
      Best := k;
  Result := Best >= 0;
  if Result then
    Item := FItems[Best]
  else
    Item := Default(TTeleStored);
end;

function TTeleStore.Find(const Map: AnsiString; Id: LongInt; out Item: TTeleStored): Boolean;
var
  k: LongInt;
  M: AnsiString;
begin
  M := LowerCase(Map);
  for k := 0 to High(FItems) do
    if (FItems[k].Map = M) and (FItems[k].Id = Id) then
    begin
      Item := FItems[k];
      Exit(True);
    end;
  Item := Default(TTeleStored);
  Result := False;
end;

function TTeleStore.IsOff(const Map: AnsiString): Boolean;
begin
  Result := FOff.IndexOf(LowerCase(Map)) >= 0;
end;

procedure TTeleStore.SetOff(const Map: AnsiString; Value: Boolean);
var
  k: LongInt;
begin
  k := FOff.IndexOf(LowerCase(Map));
  if Value and (k < 0) then
    FOff.Add(LowerCase(Map))
  else if not Value and (k >= 0) then
    FOff.Delete(k);
end;

{ ---------------- the game thread ---------------- }

procedure Push(Kind, Slot, Tick: LongInt; const I: array of LongInt; const F: array of Single);
var
  E: TZSEvent;
  k: LongInt;
begin
  if not Assigned(TelePush) then
    Exit;
  E := Default(TZSEvent);
  E.Kind := zeClimb;
  E.Tick := Tick;
  E.Slot := Slot;
  E.I[0] := Kind;
  for k := 0 to Min(High(I), 6) do
    E.I[k + 1] := I[k];
  for k := 0 to Min(High(F), 19) do
    E.F[k] := F[k];
  TelePush(E);
end;

procedure SlotReset(var T: TTeleSlot);
var
  k: LongInt;
begin
  T := Default(TTeleSlot);
  for k := 0 to TELE_MAX_OBJECTS - 1 do
    T.Hold[k] := -1;
  T.LatchNext := True;
end;

{ the objects' places changed: what the slots knew of them goes (an event in progress keeps its own copy) }
procedure HoldsReset(var T: TTeleSlot);
var
  k: LongInt;
begin
  for k := 0 to TELE_MAX_OBJECTS - 1 do
  begin
    T.Hold[k] := -1;
    T.ArmAt[k] := 0;
  end;
  T.Holding := 0;
  T.LatchNext := True;
end;

procedure TelePublish(const S: TTeleSet);
begin
  EnterCriticalSection(SetLock);
  try
    PublishedSet := S;
    InterlockedExchange(SetChanged, 1);
  finally
    LeaveCriticalSection(SetLock);
  end;
end;

procedure RefreshSet;
var
  k: LongInt;
begin
  if SetChanged = 0 then
    Exit;
  if TryEnterCriticalSection(SetLock) = 0 then
    Exit;
  try
    ActiveSet := PublishedSet;
    InterlockedExchange(SetChanged, 0);
  finally
    LeaveCriticalSection(SetLock);
  end;
  for k := 1 to 32 do
    HoldsReset(TS[k]);
end;

procedure TeleClearAll;
var
  k: LongInt;
begin
  EnterCriticalSection(SetLock);
  try
    PublishedSet := Default(TTeleSet);
    ActiveSet := Default(TTeleSet);
    InterlockedExchange(SetChanged, 0);
  finally
    LeaveCriticalSection(SetLock);
  end;
  for k := 1 to 32 do
    SlotReset(TS[k]);
  Mask := 0;
end;

function FlagOk(Rule, Holded: LongInt): Boolean;
var
  Has: Boolean;
begin
  Has := (Holded > 0) and (Holded < 4);
  case Rule of
    TFR_NOFLAG: Result := not Has;
    TFR_FLAG: Result := Has;
    else Result := True;
  end;
end;

function Bit(Slot: LongInt): LongInt;
begin
  Result := LongInt(LongWord(1) shl (Slot - 1));
end;

{ the player must leave object o, then wait Ticks }
procedure HoldObject(var T: TTeleSlot; o, Ticks: LongInt);
begin
  if (o < 0) or (o >= TELE_MAX_OBJECTS) then
    Exit;
  if T.Hold[o] < 0 then
    Inc(T.Holding);
  T.Hold[o] := Max(T.Hold[o], Ticks);
end;

procedure Finish(Slot, Tick, Outcome: LongInt);
var
  T: ^TTeleSlot;
  Confirm: LongInt;
begin
  T := @TS[Slot];
  if not T^.Busy then
    Exit;
  T^.Busy := False;
  if T^.Pending <> 0 then
  begin
    T^.Pending := 0;
    Mask := Mask and not Bit(Slot);
  end;
  { an event main.pas never carried out was never told }
  if not T^.Told then
    Exit;
  Confirm := -1;
  if Outcome = TE_CONFIRMED then
    Confirm := Tick - T^.T0;
  { I[1] object, I[2] moves again, I[3] how it ended, I[4] ticks to the confirmation, I[5] ticks seen back at
    the source, I[6] the set, I[7] the tick of the event }
  Push(CL_TELE_DONE, Slot, Tick, [T^.Code, T^.Retries, Outcome, Confirm, T^.Back, T^.SetId, T^.T0], [T^.TX, T^.TY]);
end;

procedure Follow(Slot, Tick: LongInt; const S: TMemSoldier);
var
  T: ^TTeleSlot;
  n: LongInt;
  Near, Jump, AtShape: Boolean;
  Speed, Given, Dist: Single;
begin
  T := @TS[Slot];
  { a step longer than any speed of his is no move of his own: a late snapshot of his client, or someone else }
  Speed := Sqrt(Sqr(S.VX) + Sqr(S.VY));
  Jump := Sqrt(Sqr(S.X - T^.LastX) + Sqr(S.Y - T^.LastY)) > TeleTolerance +
    2 * Max(Max(Max(T^.Speed0, Sqrt(Sqr(T^.VX) + Sqr(T^.VY))), Max(Speed, T^.LastSpeed)), 1);
  T^.LastX := S.X;
  T^.LastY := S.Y;
  T^.LastSpeed := Speed;
  if T^.Pending <> 0 then
    Exit;
  n := Tick - T^.T0;
  if T^.Kind = TO_TUNNEL then
  begin
    Given := Sqrt(Sqr(T^.VX) + Sqr(T^.VY));
    Dist := Sqrt(Sqr(S.X - T^.TX) + Sqr(S.Y - T^.TY));
    Near := Dist <= TeleTolerance + n * Max(Given, 1);
    { this circle grows over the source of a short tunnel as well: who is nearer to the source is not at the exit (but
      with an exit right beside the source the first step from it may lead back) }
    if Near and (TeleShapeDistance(T^.Src, S.X, S.Y) < Dist) and
       (TeleShapeDistance(T^.Src, T^.TX, T^.TY) > TeleTolerance + Given) then
      Near := False;
  end
  else
    { a pad: flying its way with at least half the speed it gave along it (a boost: less what the gravity of the game,
      about 0.12 px/tick a tick, took since from the upward part of its way, so a slow boost upwards is not sent again
      for slowing down; across or downwards nothing is taken) }
    Near := (T^.Along < 1) or (S.VX * T^.UX + S.VY * T^.UY >= T^.Along / 2 -
      Ord(T^.Boost) * TELE_BOOST_DRIFT * n * Max(Single(0), -T^.UY));
  if Near then
  begin
    Inc(T^.Near);
    T^.WasNear := True;
    T^.OnSource := False;
    if (T^.Near >= TeleConfirm) and (Tick >= T^.ConfirmFrom) then
    begin
      Finish(Slot, Tick, TE_CONFIRMED);
      Exit;
    end;
  end
  else
  begin
    T^.Near := 0;
    { at the source: at its shape (only there) and on its track - from the start, or jumped back there }
    AtShape := TeleShapeDistance(T^.Src, S.X, S.Y) <= TeleTolerance + n * Max(T^.Speed0, 1);
    if Jump then
      T^.OnSource := AtShape;
    if T^.OnSource and AtShape then
    begin
      if T^.WasNear then
        Inc(T^.Back);
      { a pad again only from ConfirmFrom: before it his client may not show the flight yet }
      if (n >= T^.K * (T^.Retries + 1)) and (T^.Retries < TeleRetries) and
        ((T^.Kind = TO_TUNNEL) or (Tick >= T^.ConfirmFrom)) then
      begin
        Inc(T^.Retries);
        T^.Pending := T^.Exec;
        Mask := Mask or Bit(Slot);
        Exit;
      end;
    end
    else if Jump or ((T^.Kind = TO_TUNNEL) and T^.OnSource) then
    begin
      { someone else moved him, or he left the source of a tunnel that never moved him }
      Finish(Slot, Tick, TE_ABORTED);
      Exit;
    end
    else if Tick >= T^.ConfirmFrom then
    begin
      { he went on by himself: away from the exit (a quick turn back), or a ceiling or a wall stopped the flight of a
        pad; a pad far from its shape counts the same }
      Finish(Slot, Tick, TE_CONFIRMED);
      Exit;
    end;
  end;
  if n >= T^.Window then
    Finish(Slot, Tick, TE_UNCONFIRMED);
end;

{ the event of object Index starts in this tick (False: a pad that multiplies, flown against its way) }
function Start(Slot, Tick, Index: LongInt; const S: TMemSoldier): Boolean;
var
  T: ^TTeleSlot;
  O: ^TTeleObject;
  VX, VY, L: Single;
begin
  T := @TS[Slot];
  O := @ActiveSet.Objects[Index];
  Result := TeleVelocity(O^, S.VX, S.VY, VX, VY);
  if not Result then
    Exit;
  T^.Busy := True;
  T^.Told := False;
  T^.Kind := O^.Kind;
  T^.Code := TeleCode(O^);
  T^.SetId := ActiveSet.Id;
  T^.Obj := Index;
  T^.Src := O^.Shape;
  T^.T0 := Tick;
  T^.Retries := 0;
  T^.Near := 0;
  T^.Back := 0;
  T^.WasNear := False;
  T^.OnSource := True;
  T^.SX := S.X;
  T^.SY := S.Y;
  T^.V0X := S.VX;
  T^.V0Y := S.VY;
  T^.Speed0 := Sqrt(Sqr(S.VX) + Sqr(S.VY));
  T^.LastX := S.X;
  T^.LastY := S.Y;
  T^.LastSpeed := T^.Speed0;
  T^.VX := VX;
  T^.VY := VY;
  if O^.Kind = TO_TUNNEL then
  begin
    T^.TX := O^.OutX;
    T^.TY := O^.OutY;
    T^.Exec := TK_MOVE;
  end
  else
  begin
    T^.TX := S.X;
    T^.TY := S.Y;
    T^.UX := Cos(DegToRad(O^.Angle));
    T^.UY := -Sin(DegToRad(O^.Angle));
    T^.Boost := O^.PadBoost;
    L := Sqrt(Sqr(VX) + Sqr(VY));
    if T^.Boost and (L > 0) then
    begin
      { 7.16.1: a boost has no angle - the way of the speed it gave (7.16.0 took 0 degrees, to the right) }
      T^.UX := VX / L;
      T^.UY := VY / L;
    end;
    T^.Along := VX * T^.UX + VY * T^.UY;
    T^.Exec := TK_VELOCITY;
  end;
  { until main.pas answers with the ping }
  T^.K := TeleRetryBase;
  T^.Window := Max(TeleWindow, 3 * T^.K + TeleConfirm);
  T^.ConfirmFrom := Tick + TeleConfirm;
  T^.Pending := T^.Exec;
  Mask := Mask or Bit(Slot);
end;

function TeleFrame(Slot, Tick: LongInt; const S: TMemSoldier; Playing: Boolean): Boolean;
var
  T: ^TTeleSlot;
  Now, o: LongInt;
  Obj: ^TTeleObject;
  Go: Boolean;
begin
  Result := False;
  if (Slot < 1) or (Slot > 32) then
    Exit;
  T := @TS[Slot];
  RefreshSet;
  if not Playing then
  begin
    if T^.Busy then
      Finish(Slot, Tick, TE_ABORTED);
    T^.LatchNext := True;
    T^.LastKeys := S.Keys;
    Exit;
  end;
  if T^.Busy then
    Follow(Slot, Tick, S);
  if (TeleOn = 0) or (Length(ActiveSet.Objects) = 0) or not S.Human then
  begin
    { switched on again: what he stands in then waits as if it had worked }
    T^.LatchNext := True;
    T^.LastKeys := S.Keys;
    Exit;
  end;
  Now := TeleFind(ActiveSet, S.X, S.Y);
  { the objects he left start to count their protection }
  if T^.Holding > 0 then
    for o := 0 to High(ActiveSet.Objects) do
      if (T^.Hold[o] >= 0) and (o <> Now) then
      begin
        T^.ArmAt[o] := Max(T^.ArmAt[o], Tick + T^.Hold[o]);
        T^.Hold[o] := -1;
        Dec(T^.Holding);
      end;
  if Now >= 0 then
  begin
    Obj := @ActiveSet.Objects[Now];
    if T^.LatchNext or T^.Busy or (T^.Hold[Now] >= 0) or (Tick < T^.ArmAt[Now]) then
      { appeared, landed or came back in it: he leaves it, then its time goes by }
      HoldObject(T^, Now, Obj^.Arm10 * 6)
    else
    begin
      if Obj^.Key then
        Go := (TeleKeyMask <> 0) and (S.Keys and TeleKeyMask <> 0) and (T^.LastKeys and TeleKeyMask = 0)
      else
        Go := True;
      if Go and FlagOk(Obj^.FlagRule, S.Holded) and Start(Slot, Tick, Now, S) then
      begin
        HoldObject(T^, Now, Obj^.Arm10 * 6);
        { the source stays shut until the end of the window (TeleDone makes it longer with the ping) }
        T^.ArmAt[Now] := Max(T^.ArmAt[Now], Tick + T^.Window);
        Result := True;
      end
      else if not Obj^.Key then
        { an entry that did nothing (the flag, a pad flown against): it works again once he left it }
        HoldObject(T^, Now, 0);
    end;
  end;
  T^.LatchNext := False;
  T^.LastKeys := S.Keys;
end;

procedure TeleSpawn(Slot, Tick: LongInt);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  if TS[Slot].Busy then
    Finish(Slot, Tick, TE_ABORTED);
  TS[Slot].LatchNext := True;
end;

procedure TeleCancel(Slot, Tick: LongInt);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  if TS[Slot].Busy then
    Finish(Slot, Tick, TE_ABORTED);
end;

procedure TeleForget(Slot: LongInt);
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  SlotReset(TS[Slot]);
  Mask := Mask and not Bit(Slot);
end;

function TeleBusy(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= 32) and TS[Slot].Busy;
end;

function TeleTakeMask: LongInt;
begin
  Result := Mask;
  Mask := 0;
end;

function TeleValue(Slot, Field: LongInt): LongInt;
var
  T: ^TTeleSlot;
begin
  Result := 0;
  if (Slot < 1) or (Slot > 32) then
    Exit;
  T := @TS[Slot];
  case Field of
    0: Result := T^.Pending;
    1: Result := Round(T^.TX * 100);
    2: Result := Round(T^.TY * 100);
    3: Result := Round(T^.VX * 100);
    4: Result := Round(T^.VY * 100);
  end;
end;

procedure TeleDone(Slot, Tick, Ok, PingMs: LongInt);
var
  T: ^TTeleSlot;
begin
  if (Slot < 1) or (Slot > 32) then
    Exit;
  T := @TS[Slot];
  if not T^.Busy or (T^.Pending = 0) then
    Exit;
  T^.Pending := 0;
  if Ok = 0 then
  begin
    Finish(Slot, Tick, TE_ABORTED);
    Exit;
  end;
  T^.Mark := True;
  if T^.Told then
    Exit;
  { K, the window and the earliest confirmation follow the player's ping (v2.1 A, B) }
  T^.Told := True;
  T^.Ping := EnsureRange(PingMs, 0, 2000);
  T^.K := TeleRetryBase + Ceil(1.5 * T^.Ping / TICK_MS);
  T^.Window := Max(TeleWindow, 3 * T^.K + TeleConfirm);
  T^.ConfirmFrom := T^.T0 + Ceil(T^.Ping / TICK_MS) + TeleConfirm;
  if (T^.Obj >= 0) and (T^.Obj < TELE_MAX_OBJECTS) then
    T^.ArmAt[T^.Obj] := Max(T^.ArmAt[T^.Obj], T^.T0 + T^.Window);
  { I[1] object, I[2] set, I[3] window, I[4] ping; F the place it started from, the target, the velocity before
    and after }
  Push(CL_TELE, Slot, T^.T0, [T^.Code, T^.SetId, T^.Window, T^.Ping], [T^.SX, T^.SY, T^.TX, T^.TY, T^.V0X, T^.V0Y,
    T^.VX, T^.VY]);
end;

function TeleTakeMark(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= 32) and TS[Slot].Mark;
  if Result then
    TS[Slot].Mark := False;
end;

var
  k: LongInt;

initialization
  FS := DefaultFormatSettings;
  FS.DecimalSeparator := '.';
  FS.ThousandSeparator := #0;
  InitCriticalSection(SetLock);
  for k := 1 to 32 do
    SlotReset(TS[k]);

finalization
  DoneCriticalSection(SetLock);

end.
