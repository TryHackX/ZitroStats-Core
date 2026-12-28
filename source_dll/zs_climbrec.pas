unit zs_climbrec;

{ The climb records ([Climb], zs_climb) and how they are stored.

  - TClimbTime: the best time of one account on one map in one mode, with its runs.
  - TClimbRunRec: a run that set a personal best (the review of records, the replays): its number,
    time, status and why it waits for a check.

  Both are flat blocks, not the TLV of zs_fields: a version byte, the fixed fields in order and the
  texts behind their lengths. A newer build adds fields at the end; an older one reads what it knows
  and skips the rest, so the files of either build stay readable. A removal carries the key: the
  account id, the mode and the map name of a time (REC_DEL_CLIMB_TIME), the number of a run
  (REC_DEL_CLIMB_RUN). }

{$mode objfpc}{$H+}
{$Q-}{$R-}

interface

uses
  SysUtils, zs_types;

const
  { the modes of a time; PURE needs no save, SAVE may load positions, COOP is a time of the whole
    chain of flag carriers (later) }
  CLIMB_PURE = 0;
  CLIMB_SAVE = 1;
  CLIMB_COOP = 2;
  CLIMB_MODES = 3;

  { the status of a time and of a run: 0 counts; a pending one counts too (marked) until an admin
    decides; a rejected run never counts; a superseded one waited for a check when a better run of
    the same player came }
  CLIMB_APPROVED = 0;
  CLIMB_PENDING = 1;
  CLIMB_REJECTED = 2;
  CLIMB_SUPERSEDED = 3;

  { what a run was and why it waits for a check (TClimbRunRec.Flags) }
  CRF_WR = 1;             { the record of the map when it was set }
  CRF_TELEPORT = 2;       { a jump between two ticks longer than [Climb] MaxStepPixels }
  CRF_TOO_FAST = 4;       { far better than the record, or under the shortest time of the map }
  CRF_NO_REPLAY = 8;      { no replay (the memory of the server was not read, or a run too long) }
  CRF_PAUSED = 16;        { the game was paused during the run }
  CRF_REVIEW = 32;        { [Climb] Review asked for a check (a record, a top 3, every run) }

  CRF_EXPLOITED = 64;
  CRF_EXTENDED = 128;
  CRF_CLASSIFIED = 256;   { geometry and the recorded movement were available }
  CRF_PB = 512;           { the best time of the player (map and mode) when it was set }
  CLIMB_REC_VERSION = 3;
  CLIMB_RUN_VERSION = 8;
  { 7.15.0 (IDEA-04): the parts of the way of a run on a map without checkpoints }
  CLIMB_AUTO_PARTS = 5;
  { the checkpoints a map may have (/climb_cp) }
  CLIMB_CP_MAX = 16;

type
  { the ticks from the start to every checkpoint of a run }
  TClimbSplits = array of LongInt;

  TClimbTime = record
    AccountId: LongInt;          { 0 = a removed record (a hole) }
    Mode: LongInt;
    MapName: AnsiString;
    BestTicks: LongInt;          { ticks of the best run, 0 = never finished }
    BestDate: Double;
    Finishes: LongInt;
    Attempts: LongInt;
    LastDate: Double;            { the last run started or finished }
    Status: LongInt;             { of the best run }
    { version 2: the best time an admin did not have to check or approved (what a rejection goes
      back to), and the run of the best time (0 = none known) }
    ApprovedTicks: LongInt;
    ApprovedDate: Double;
    BestRun: LongInt;
    { version 3: the ticks from the start to every checkpoint of the best run }
    Splits: TClimbSplits;
    { runtime only: the points of the time and its place on the board of the map (zs_engine_climb.inc,
      worked out again at the start), and whether it waits for the journal }
    Points: Double;
    Rank: LongInt;
    Dirty: Boolean;
  end;
  PClimbTime = ^TClimbTime;
  TClimbTimeArray = array of TClimbTime;

  { [Climb] a member of the squad of a coop run (version 3): his part of the run in per mille, and
    what it is made of }
  TCoopMember = record
    AccountId: LongInt;
    Name: AnsiString;
    Share: LongInt;              { per mille; the parts of a run add up to 1000 }
    Carried: LongInt;            { pixels the flag went with him, grab to drop, in straight lines }
    Height: LongInt;             { pixels of them upwards }
    Passes: LongInt;             { throws another player caught }
    Holds: LongInt;              { ticks with the flag }
    Capped: Boolean;
    { his approved coop best on the map before this run, and its run (version 4): a rejection takes
      him back to it }
    PrevTicks, PrevRun: LongInt;
    PrevDate: Double;
  end;
  TCoopMembers = array of TCoopMember;

  TClimbRunRec = record
    RunId: LongInt;              { 0 = a removed run (a hole) }
    AccountId: LongInt;
    Mode: LongInt;
    MapName: AnsiString;
    Ticks: LongInt;
    Date: Double;
    Status: LongInt;
    Flags: LongInt;
    Loads: LongInt;
    Saves: LongInt;
    Replay: Boolean;             { its .zrep is kept }
    MaxStep: LongInt;            { the longest jump between two ticks, tenths of a pixel (0 = no replay) }
    { the approved best of the player before this run: a rejection, or a check asked after the
      finish, goes back to it }
    PrevTicks: LongInt;
    PrevDate: Double;
    { the ticks from the start to every checkpoint }
    Splits: TClimbSplits;
    GameViews: LongInt;
    RouteId, RouteZones: AnsiString;  { version 5: the course used for these splits }
    PlayerName: AnsiString;      { the name at the finish }
    DecidedBy: AnsiString;
    DecidedDate: Double;
    Reason: AnsiString;
    { [Climb] LinkServerDemos: the demo of the server that holds the run, and the second it starts at }
    Demo: AnsiString;
    DemoAt: LongInt;
    { COOP: the squad (version 3) }
    Squad: TCoopMembers;
    { version 7 (7.13.0): the official teleports and launch pads of the run, the tele set of the map at the finish
      and the events (zs_tele.TeleEventsText); an older library reads the record without them }
    Teles, Pads, TeleSet: LongInt;
    TeleEvents: AnsiString;
    { version 8 (7.15.0, IDEA-04): the best the player raced against - its run, its time and its parts of the way (its
      checkpoints of the same route, else its AutoSplits) - kept with this run for good: the next best brings its own;
      and on a map without checkpoints the run's own parts of the way (TapeAutoSplits) }
    PrevRun, PrevBest: LongInt;
    PrevSplits, AutoSplits: TClimbSplits;
    ChangedAt: QWord;            { runtime revision for the SQL mirror }
    Dirty: Boolean;
  end;
  PClimbRunRec = ^TClimbRunRec;
  TClimbRunArray = array of TClimbRunRec;

function EncodeClimbTime(const R: TClimbTime): AnsiString;
function DecodeClimbTime(const Data: AnsiString; out R: TClimbTime): Boolean;
function EncodeClimbKey(AccountId, Mode: LongInt; const MapName: AnsiString): AnsiString;
function DecodeClimbKey(const Data: AnsiString; out AccountId, Mode: LongInt; out MapName: AnsiString): Boolean;
procedure ClearClimbTime(out R: TClimbTime);
function EncodeClimbRun(const R: TClimbRunRec): AnsiString;
function DecodeClimbRun(const Data: AnsiString; out R: TClimbRunRec): Boolean;
procedure ClearClimbRun(out R: TClimbRunRec);
{ 7.15.0 (IDEA-04): the parts of the way of a run on a map without checkpoints, from its tape }
function TapeAutoSplits(const F: TTapeFrameArray; Ticks: LongInt): TClimbSplits;
{ PURE, SAVE, COOP }
function ClimbModeTitle(Mode: LongInt): AnsiString;
{ approved, pending, rejected, superseded }
function ClimbStatusTitle(Status: LongInt): AnsiString;
function ClimbDisplayFlags(Flags, Status: LongInt): LongInt;
{ the flags in words: record, teleport, too fast ... }
function ClimbFlagsText(Flags: LongInt): AnsiString;

implementation

uses
  Math;

const
  NAME_MAX = 255;
  TEXT_MAX = 200;

function ClimbModeTitle(Mode: LongInt): AnsiString;
begin
  case Mode of
    CLIMB_SAVE: Result := 'SAVE';
    CLIMB_COOP: Result := 'COOP';
  else
    Result := 'PURE';
  end;
end;

function ClimbStatusTitle(Status: LongInt): AnsiString;
begin
  case Status of
    CLIMB_PENDING: Result := 'pending';
    CLIMB_REJECTED: Result := 'rejected';
    CLIMB_SUPERSEDED: Result := 'superseded';
  else
    Result := 'approved';
  end;
end;

function ClimbDisplayFlags(Flags, Status: LongInt): LongInt;
begin
  Result := Flags;
  if Status <> CLIMB_PENDING then
    Result := Result and not (CRF_TOO_FAST or CRF_REVIEW);
end;

function ClimbFlagsText(Flags: LongInt): AnsiString;

  procedure Add(Bit: LongInt; const Word: AnsiString);
  begin
    if Flags and Bit <> 0 then
    begin
      if Result <> '' then
        Result := Result + ', ';
      Result := Result + Word;
    end;
  end;

begin
  Result := '';
  Add(CRF_WR, 'record');
  Add(CRF_TELEPORT, 'teleport');
  Add(CRF_TOO_FAST, 'too fast');
  Add(CRF_NO_REPLAY, 'no replay');
  Add(CRF_PAUSED, 'paused');
  Add(CRF_REVIEW, 'review');
  Add(CRF_EXPLOITED, 'exploited');
  Add(CRF_EXTENDED, 'extended velocity');
end;

{ ---------------- a little writer and reader of flat blocks ---------------- }

type
  TBlock = record
    S: AnsiString;
    N: LongInt;
  end;

  TCursor = record
    D: AnsiString;
    P: LongInt;
    Bad: Boolean;
  end;

procedure Put(var B: TBlock; const Src; Len: LongInt);
begin
  if B.N + Len > Length(B.S) then
    SetLength(B.S, (B.N + Len) * 2 + 32);
  if Len > 0 then
    Move(Src, B.S[B.N + 1], Len);
  Inc(B.N, Len);
end;

procedure PutByte(var B: TBlock; V: LongInt);
var
  X: Byte;
begin
  X := Byte(V);
  Put(B, X, 1);
end;

procedure PutInt(var B: TBlock; V: LongInt);
begin
  Put(B, V, 4);
end;

procedure PutDouble(var B: TBlock; V: Double);
begin
  Put(B, V, 8);
end;

procedure PutText(var B: TBlock; const T: AnsiString; MaxLen: LongInt);
var
  W: Word;
  C: AnsiString;
begin
  C := Copy(T, 1, MaxLen);
  W := Length(C);
  Put(B, W, 2);
  if W > 0 then
    Put(B, C[1], W);
end;

function Done(const B: TBlock): AnsiString;
begin
  Result := Copy(B.S, 1, B.N);
end;

procedure Take(var C: TCursor; var Dest; Len: LongInt);
begin
  if C.Bad or (C.P + Len - 1 > Length(C.D)) then
  begin
    C.Bad := True;
    FillChar(Dest, Len, 0);
    Exit;
  end;
  Move(C.D[C.P], Dest, Len);
  Inc(C.P, Len);
end;

function TakeByte(var C: TCursor): LongInt;
var
  X: Byte;
begin
  X := 0;
  Take(C, X, 1);
  Result := X;
end;

function TakeInt(var C: TCursor): LongInt;
begin
  Result := 0;
  Take(C, Result, 4);
end;

function TakeDouble(var C: TCursor): Double;
begin
  Result := 0;
  Take(C, Result, 8);
end;

function TakeText(var C: TCursor): AnsiString;
var
  W: Word;
begin
  Result := '';
  W := 0;
  Take(C, W, 2);
  if C.Bad or (C.P + W - 1 > Length(C.D)) then
  begin
    C.Bad := True;
    Exit;
  end;
  Result := Copy(C.D, C.P, W);
  Inc(C.P, W);
end;

procedure PutSplits(var B: TBlock; const Splits: array of LongInt);
var
  k, n: LongInt;
begin
  n := Length(Splits);
  if n > CLIMB_CP_MAX then
    n := CLIMB_CP_MAX;
  PutByte(B, n);
  for k := 0 to n - 1 do
    PutInt(B, Splits[k]);
end;

function TakeSplits(var C: TCursor): TClimbSplits;
var
  k, n: LongInt;
begin
  Result := nil;
  n := TakeByte(C);
  if n > CLIMB_CP_MAX then
  begin
    C.Bad := True;
    Exit;
  end;
  SetLength(Result, n);
  for k := 0 to n - 1 do
    Result[k] := TakeInt(C);
end;

{ there is more after what was read (fields of a later version) }
function More(const C: TCursor; Len: LongInt): Boolean;
begin
  Result := not C.Bad and (C.P + Len - 1 <= Length(C.D));
end;

{ ---------------- the time ---------------- }

procedure ClearClimbTime(out R: TClimbTime);
begin
  R.AccountId := 0;
  R.Mode := CLIMB_PURE;
  R.MapName := '';
  R.BestTicks := 0;
  R.BestDate := 0;
  R.Finishes := 0;
  R.Attempts := 0;
  R.LastDate := 0;
  R.Status := CLIMB_APPROVED;
  R.ApprovedTicks := 0;
  R.ApprovedDate := 0;
  R.BestRun := 0;
  R.Splits := nil;
  R.Points := 0;
  R.Rank := 0;
  R.Dirty := False;
end;

{ version 1: version, account, mode, best, best date, finishes, attempts, last date, status, the map
  name; version 2 adds the approved time and date and the best run }
function EncodeClimbTime(const R: TClimbTime): AnsiString;
var
  B: TBlock;
begin
  B.S := '';
  B.N := 0;
  PutByte(B, CLIMB_REC_VERSION);
  PutInt(B, R.AccountId);
  PutByte(B, R.Mode);
  PutInt(B, R.BestTicks);
  PutDouble(B, R.BestDate);
  PutInt(B, R.Finishes);
  PutInt(B, R.Attempts);
  PutDouble(B, R.LastDate);
  PutByte(B, R.Status);
  PutText(B, R.MapName, NAME_MAX);
  PutInt(B, R.ApprovedTicks);
  PutDouble(B, R.ApprovedDate);
  PutInt(B, R.BestRun);
  PutSplits(B, R.Splits);
  Result := Done(B);
end;

function DecodeClimbTime(const Data: AnsiString; out R: TClimbTime): Boolean;
var
  C: TCursor;
begin
  ClearClimbTime(R);
  C.D := Data;
  C.P := 1;
  C.Bad := False;
  if TakeByte(C) < 1 then
    Exit(False);
  R.AccountId := TakeInt(C);
  R.Mode := TakeByte(C);
  R.BestTicks := TakeInt(C);
  R.BestDate := TakeDouble(C);
  R.Finishes := TakeInt(C);
  R.Attempts := TakeInt(C);
  R.LastDate := TakeDouble(C);
  R.Status := TakeByte(C);
  R.MapName := TakeText(C);
  if C.Bad then
    Exit(False);
  if More(C, 16) then
  begin
    R.ApprovedTicks := TakeInt(C);
    R.ApprovedDate := TakeDouble(C);
    R.BestRun := TakeInt(C);
    if More(C, 1) then
      R.Splits := TakeSplits(C);
  end
  else if R.Status = CLIMB_APPROVED then
  begin
    { version 1 knew no review: its best time was approved }
    R.ApprovedTicks := R.BestTicks;
    R.ApprovedDate := R.BestDate;
  end;
  Result := (R.Mode >= 0) and (R.Mode < CLIMB_MODES) and (R.BestTicks >= 0) and (R.MapName <> '');
end;

function EncodeClimbKey(AccountId, Mode: LongInt; const MapName: AnsiString): AnsiString;
var
  B: Byte;
begin
  SetLength(Result, 5);
  Move(AccountId, Result[1], 4);
  B := Byte(Mode);
  Result[5] := AnsiChar(B);
  Result := Result + Copy(MapName, 1, NAME_MAX);
end;

function DecodeClimbKey(const Data: AnsiString; out AccountId, Mode: LongInt; out MapName: AnsiString): Boolean;
begin
  AccountId := 0;
  Mode := 0;
  MapName := '';
  Result := Length(Data) > 5;
  if not Result then
    Exit;
  Move(Data[1], AccountId, 4);
  Mode := Byte(Data[5]);
  MapName := Copy(Data, 6, MaxInt);
end;

{ ---------------- the run ---------------- }

procedure ClearClimbRun(out R: TClimbRunRec);
begin
  R.RunId := 0;
  R.AccountId := 0;
  R.Mode := CLIMB_PURE;
  R.MapName := '';
  R.Ticks := 0;
  R.Date := 0;
  R.Status := CLIMB_APPROVED;
  R.Flags := 0;
  R.Loads := 0;
  R.Saves := 0;
  R.Replay := False;
  R.MaxStep := 0;
  R.PrevTicks := 0;
  R.PrevDate := 0;
  R.Splits := nil;
  R.RouteId := '';
  R.RouteZones := '';
  R.GameViews := 0;
  R.Teles := 0;
  R.Pads := 0;
  R.TeleSet := 0;
  R.TeleEvents := '';
  R.PrevRun := 0;
  R.PrevBest := 0;
  R.PrevSplits := nil;
  R.AutoSplits := nil;
  R.PlayerName := '';
  R.DecidedBy := '';
  R.DecidedDate := 0;
  R.Reason := '';
  R.Demo := '';
  R.DemoAt := 0;
  R.Squad := nil;
  R.ChangedAt := 0;
  R.Dirty := False;
end;

procedure PutSquad(var B: TBlock; const Q: TCoopMembers);
var
  k, n: LongInt;
begin
  n := Length(Q);
  if n > 32 then
    n := 32;
  PutByte(B, n);
  for k := 0 to n - 1 do
  begin
    PutInt(B, Q[k].AccountId);
    PutText(B, Q[k].Name, TEXT_MAX);
    PutInt(B, Q[k].Share);
    PutInt(B, Q[k].Carried);
    PutInt(B, Q[k].Height);
    PutInt(B, Q[k].Passes);
    PutInt(B, Q[k].Holds);
    PutByte(B, Ord(Q[k].Capped));
    PutInt(B, Q[k].PrevTicks);
    PutInt(B, Q[k].PrevRun);
    PutDouble(B, Q[k].PrevDate);
  end;
end;

function TakeSquad(var C: TCursor; Version: LongInt): TCoopMembers;
var
  k, n: LongInt;
begin
  Result := nil;
  n := TakeByte(C);
  if C.Bad or (n > 32) then
    Exit;
  SetLength(Result, n);
  for k := 0 to n - 1 do
  begin
    Result[k].AccountId := TakeInt(C);
    Result[k].Name := TakeText(C);
    Result[k].Share := TakeInt(C);
    Result[k].Carried := TakeInt(C);
    Result[k].Height := TakeInt(C);
    Result[k].Passes := TakeInt(C);
    Result[k].Holds := TakeInt(C);
    Result[k].Capped := TakeByte(C) <> 0;
    Result[k].PrevTicks := 0;
    Result[k].PrevRun := 0;
    Result[k].PrevDate := 0;
    if Version >= 4 then
    begin
      Result[k].PrevTicks := TakeInt(C);
      Result[k].PrevRun := TakeInt(C);
      Result[k].PrevDate := TakeDouble(C);
    end;
  end;
  if C.Bad then
    Result := nil;
end;

{ 7.15.0 (IDEA-04): on a map without checkpoints, the parts of the way of a run: the ticks from its start to the first
  frame that is 20, 40, 60 and 80% of the way along the straight line from where the run started to where it finished
  (CLIMB_AUTO_PARTS parts); none when that line is shorter than 100 px or the tape never gets that far }
function TapeAutoSplits(const F: TTapeFrameArray; Ticks: LongInt): TClimbSplits;
var
  AX, AY, L2, P: Double;
  i, k, T: LongInt;
begin
  Result := nil;
  if (Length(F) < 2) or (Ticks < CLIMB_AUTO_PARTS) then
    Exit;
  AX := F[High(F)].X - F[0].X;
  AY := F[High(F)].Y - F[0].Y;
  L2 := AX * AX + AY * AY;
  if L2 < 100 * 100 then
    Exit;
  SetLength(Result, CLIMB_AUTO_PARTS - 1);
  k := 0;
  for i := 0 to High(F) do
  begin
    P := ((F[i].X - F[0].X) * AX + (F[i].Y - F[0].Y) * AY) / L2;
    { the share is a Double, the part an Extended on i386: 1e-9 keeps 0.6 = 3/5 }
    while (k < Length(Result)) and (P + 1e-9 >= (k + 1) / CLIMB_AUTO_PARTS) do
    begin
      T := Max(1, Min(Ticks - 1, F[i].Tick - F[0].Tick));
      if (k > 0) and (T < Result[k - 1]) then
        T := Result[k - 1];
      Result[k] := T;
      Inc(k);
    end;
  end;
  if k < Length(Result) then
    Result := nil;
end;

function EncodeClimbRun(const R: TClimbRunRec): AnsiString;
var
  B: TBlock;
begin
  B.S := '';
  B.N := 0;
  PutByte(B, CLIMB_RUN_VERSION);
  PutInt(B, R.RunId);
  PutInt(B, R.AccountId);
  PutByte(B, R.Mode);
  PutInt(B, R.Ticks);
  PutDouble(B, R.Date);
  PutByte(B, R.Status);
  PutInt(B, R.Flags);
  PutInt(B, R.Loads);
  PutInt(B, R.Saves);
  PutByte(B, Ord(R.Replay));
  PutInt(B, R.MaxStep);
  PutDouble(B, R.DecidedDate);
  PutInt(B, R.PrevTicks);
  PutDouble(B, R.PrevDate);
  PutText(B, R.MapName, NAME_MAX);
  PutText(B, R.PlayerName, TEXT_MAX);
  PutText(B, R.DecidedBy, TEXT_MAX);
  PutText(B, R.Reason, TEXT_MAX);
  PutSplits(B, R.Splits);
  { version 2 }
  PutText(B, R.Demo, NAME_MAX);
  PutInt(B, R.DemoAt);
  { version 3 }
  PutSquad(B, R.Squad);
  PutText(B, R.RouteId, 25);
  PutText(B, R.RouteZones, 1024);
  PutInt(B, R.GameViews);
  { version 7 }
  PutInt(B, R.Teles);
  PutInt(B, R.Pads);
  PutInt(B, R.TeleSet);
  PutText(B, R.TeleEvents, 65535);
  { version 8 }
  PutInt(B, R.PrevRun);
  PutInt(B, R.PrevBest);
  PutSplits(B, R.PrevSplits);
  PutSplits(B, R.AutoSplits);
  Result := Done(B);
end;

function DecodeClimbRun(const Data: AnsiString; out R: TClimbRunRec): Boolean;
var
  C: TCursor;
  Version: LongInt;
begin
  ClearClimbRun(R);
  C.D := Data;
  C.P := 1;
  C.Bad := False;
  Version := TakeByte(C);
  if Version < 1 then
    Exit(False);
  R.RunId := TakeInt(C);
  R.AccountId := TakeInt(C);
  R.Mode := TakeByte(C);
  R.Ticks := TakeInt(C);
  R.Date := TakeDouble(C);
  R.Status := TakeByte(C);
  R.Flags := TakeInt(C);
  R.Loads := TakeInt(C);
  R.Saves := TakeInt(C);
  R.Replay := TakeByte(C) <> 0;
  R.MaxStep := TakeInt(C);
  R.DecidedDate := TakeDouble(C);
  R.PrevTicks := TakeInt(C);
  R.PrevDate := TakeDouble(C);
  R.MapName := TakeText(C);
  R.PlayerName := TakeText(C);
  R.DecidedBy := TakeText(C);
  R.Reason := TakeText(C);
  if More(C, 1) then
    R.Splits := TakeSplits(C);
  if More(C, 1) then
  begin
    R.Demo := TakeText(C);
    R.DemoAt := TakeInt(C);
  end;
  if More(C, 1) then
    R.Squad := TakeSquad(C, Version);
  if Version >= 5 then
  begin
    R.RouteId := TakeText(C);
    R.RouteZones := TakeText(C);
  end;
  if Version >= 6 then R.GameViews := TakeInt(C);
  if Version >= 7 then
  begin
    R.Teles := TakeInt(C);
    R.Pads := TakeInt(C);
    R.TeleSet := TakeInt(C);
    R.TeleEvents := TakeText(C);
  end;
  if Version >= 8 then
  begin
    R.PrevRun := TakeInt(C);
    R.PrevBest := TakeInt(C);
    R.PrevSplits := TakeSplits(C);
    R.AutoSplits := TakeSplits(C);
  end;
  Result := not C.Bad and (R.PrevRun >= 0) and (R.PrevBest >= 0) and (R.GameViews >= 0) and (R.Teles >= 0) and (R.Pads >= 0) and (R.RunId > 0) and (R.Mode >= 0) and (R.Mode < CLIMB_MODES) and (R.MapName <> '');
end;

end.
