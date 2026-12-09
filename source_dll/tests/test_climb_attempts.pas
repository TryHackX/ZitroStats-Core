program test_climb_attempts;

{ [Climb] AttemptMinSeconds, AttemptMinDistance, AttemptsPerMinute: a run is an attempt of the map
  once it is real - it went on 3 s, the player got 120 px from where it started, or it finished - and
  at most 6 attempts of a player count a minute (a finish always counts). An attempt counts once a
  run, for the map, the profile and the record of the account on the map; a start alone makes no
  record; a SAVE run is one attempt through its deaths and loads; a run that ends with the visit
  counts; a guest counts for the map only; 0/0/0 counts every start. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_db, zs_engine, zs_climbrec, zs_climb, zs_config, zs_climb_live;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  CurTick: LongInt;
  Console: TStringList = nil;

procedure Check(const Name: string; Ok: Boolean);
var
  k: LongInt;
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
    if Console <> nil then
      for k := Max(0, Console.Count - 30) to Console.Count - 1 do
        WriteLn('       > ', Console[k]);
  end;
end;

procedure DeleteTree(const Dir: AnsiString);
var
  SR: TSearchRec;
  P: AnsiString;
begin
  if not DirectoryExists(Dir) then
    Exit;
  if FindFirst(IncludeTrailingPathDelimiter(Dir) + '*', faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Name = '.') or (SR.Name = '..') then
        Continue;
      P := IncludeTrailingPathDelimiter(Dir) + SR.Name;
      if (SR.Attr and faDirectory) <> 0 then
        DeleteTree(P)
      else
        DeleteFile(P);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  RemoveDir(Dir);
end;

procedure Push(Ev: TZSEvent);
begin
  Ev.Tick := CurTick;
  Engine.PushEvent(Ev);
  Inc(Pushed);
end;

function WaitProcessed: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while Engine.Processed < Pushed do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(5);
  end;
  Sleep(100);
  Result := True;
end;

function WaitReady: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while not Engine.IsReady do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(5);
  end;
  Result := True;
end;

procedure Settle;
var
  A: TZSAction;
begin
  WaitProcessed;
  while Engine.PopAction(A) do
    Console.Add(Format('%d|%d|%s', [A.Kind, A.Slot, A.Text]));
end;

procedure MapAfter(const Name: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := GS_CTF;
  Ev.I[1] := 99;
  Push(Ev);
end;

procedure MapList(const Names: AnsiString; Current: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapList);
  Ev.I[1] := Current;
  Ev.I[2] := MAPLIST_START;
  Ev.S1 := Names;
  Push(Ev);
end;

{ Steam = '' and no computer ID: a guest, without statistics }
procedure Join(Slot: LongInt; const Name, Steam: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  if Steam <> '' then
    Ev.S3 := 'HW' + Steam;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  Ev.I[0] := TEAM_ALPHA;
  Ev.I[1] := 1;
  Push(Ev);
end;

procedure Leave(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeLeave);
  Ev.Slot := Slot;
  Push(Ev);
end;

procedure Spawn(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSpawn);
  Ev.Slot := Slot;
  Ev.I[0] := 255;
  Ev.I[1] := 255;
  Push(Ev);
end;

procedure ClimbAt(Slot, Kind: LongInt; X, Y: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Ev.F[0] := X;
  Ev.F[1] := Y;
  Push(Ev);
end;

procedure CapAt(Slot: LongInt; X, Y: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := FLAG_SCORE;
  Ev.I[1] := TEAM_BRAVO;
  Ev.F[0] := X;
  Ev.F[1] := Y;
  Push(Ev);
end;

procedure TickEv;
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeTick);
  Ev.I[4] := 600;
  Ev.I[5] := GS_CTF;
  Push(Ev);
end;

procedure Cmd(Slot: LongInt; const Text: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := SRC_CHAT;
  Push(Ev);
end;

{ a run of Slot from (X, 500): R (or a death) Ticks later, Dx pixels further }
procedure Run(Slot, Kind, Ticks: LongInt; Dx: Single);
begin
  ClimbAt(Slot, CL_START, 100, 500);
  Inc(CurTick, Ticks);
  ClimbAt(Slot, Kind, 100 + Dx, 500);
  Inc(CurTick, 10);
end;

{ the counters, read under the lock of the engine }
type
  TCount = record
    Map, Prof, Rec, RecFin, Save: LongInt;
    HasRec, HasProf: Boolean;
  end;

function Count(const Steam: AnsiString): TCount;
var
  M, Idx, k: LongInt;
begin
  Result := Default(TCount);
  EnterCriticalSection(Engine.StateLock);
  try
    M := Engine.DB.FindMap('climb_one', False);
    if M >= 0 then
      Result.Map := Engine.DB.Maps[M].ClimbAttempts;
    if Steam = '' then
      Exit;
    Idx := Engine.DB.IndexOfSteam(Steam);
    Result.HasProf := Engine.DB.Valid(Idx);
    if not Result.HasProf then
      Exit;
    Result.Prof := Engine.DB.Profiles[Idx]^.ClimbAttempts;
    k := Engine.DB.Climb.Find(Engine.DB.Profiles[Idx]^.ID, CLIMB_PURE, 'climb_one');
    Result.HasRec := k >= 0;
    if k >= 0 then
    begin
      Result.Rec := Engine.DB.Climb[k]^.Attempts;
      Result.RecFin := Engine.DB.Climb[k]^.Finishes;
    end;
    k := Engine.DB.Climb.Find(Engine.DB.Profiles[Idx]^.ID, CLIMB_SAVE, 'climb_one');
    if k >= 0 then
      Result.Save := Engine.DB.Climb[k]^.Attempts;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure SetRule(Seconds, Distance, PerMinute: LongInt);
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbAttemptMinSeconds := Seconds;
    Engine.Cfg.ClimbAttemptMinDistance := Distance;
    Engine.Cfg.ClimbAttemptsPerMinute := PerMinute;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

var
  Root: AnsiString;
  L: TStringList;
  C0, C1: TCount;
  k, Guest, M, j, Sug, Triers: LongInt;
  Per: Double;
  Defaults: TZSConfig;
begin
  SetConfigDefaults(Defaults);
  Check('the defaults: 3 s, 120 px, 6 a minute', (Defaults.ClimbAttemptMinSeconds = 3) and
    (Defaults.ClimbAttemptMinDistance = 120) and (Defaults.ClimbAttemptsPerMinute = 6));

  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'climb_attempts_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
    L.Text := '[Climb]' + LineEnding + 'Enabled = 1' + LineEnding + 'StartRadius = 0' + LineEnding +
      'AdvanceOnPureCap = 0' + LineEnding + 'AttemptMinSeconds = 3' + LineEnding + 'AttemptMinDistance = 120' +
      LineEnding + 'AttemptsPerMinute = 6' + LineEnding + '[Ranking]' + LineEnding + 'MinHumansForStats = 1' +
      LineEnding + '[Commands]' + LineEnding + 'CommandsPerSecond = 50' + LineEnding;
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);
  Console := TStringList.Create;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready, the rule read from settings.ini', WaitReady and (Engine.Cfg.ClimbAttemptMinSeconds = 3) and
    (Engine.Cfg.ClimbAttemptMinDistance = 120) and (Engine.Cfg.ClimbAttemptsPerMinute = 6));

  CurTick := 0;
  MapList('climb_one' + #10 + 'climb_two' + #10, 0);
  MapAfter('climb_one');
  Join(1, 'Alice', 'S3001');
  Join(2, 'Bob', 'S3002');
  Join(3, 'Gus', '');
  Spawn(1);
  Spawn(2);
  Spawn(3);
  CurTick := 60;
  TickEv;
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Guest := Engine.Identity.StatsIndex(3);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('Gus plays without statistics', Guest < 0);

  { R half a second after the start, where it started: no attempt, and no record of Alice on the map }
  CurTick := 100;
  Run(1, CL_RESET, 30, 2);
  Settle;
  C0 := Count('S3001');
  Check('R after 0.5 s at the start is no attempt: map 0, profile 0, no record', C0.HasProf and (C0.Map = 0) and
    (C0.Prof = 0) and not C0.HasRec);
  { five more: R pressed again and again stays nothing }
  for k := 1 to 5 do
    Run(1, CL_RESET, 20, 0);
  Run(1, CL_DEATH, 40, 30);
  Settle;
  C0 := Count('S3001');
  Check('R again and again, a death after 0.7 s: still nothing', (C0.Map = 0) and (C0.Prof = 0) and not C0.HasRec);

  { R 3.2 s after the start without moving: an attempt (the time) }
  Run(1, CL_RESET, 192, 0);
  Settle;
  C0 := Count('S3001');
  Check('R after 3.2 s: one attempt - the map, the profile and the record made by it', (C0.Map = 1) and
    (C0.Prof = 1) and C0.HasRec and (C0.Rec = 1));

  { R after 1 s, 150 px from the start: an attempt (the distance); 119 px is none }
  Run(1, CL_RESET, 60, 150);
  Run(1, CL_RESET, 60, 119);
  Settle;
  C0 := Count('S3001');
  Check('R after 1 s 150 px away is an attempt, 119 px away none', (C0.Map = 2) and (C0.Prof = 2) and (C0.Rec = 2));

  { a finish after 1.5 s where it started: always an attempt }
  ClimbAt(1, CL_START, 100, 500);
  Inc(CurTick, 90);
  CapAt(1, 100, 500);
  Inc(CurTick, 10);
  Settle;
  C0 := Count('S3001');
  Check('a finish after 1.5 s is an attempt and a finish', (C0.Map = 3) and (C0.Prof = 3) and (C0.Rec = 3) and
    (C0.RecFin = 1));

  { a run that goes on: the second of the clock counts it after 3 s, and its R later not again }
  ClimbAt(1, CL_START, 100, 500);
  for k := 1 to 2 do
  begin
    Inc(CurTick, 60);
    TickEv;
  end;
  Settle;
  C0 := Count('S3001');
  Check('a run that goes on: nothing after 2 s', C0.Map = 3);
  Inc(CurTick, 70);
  TickEv;
  Settle;
  C0 := Count('S3001');
  Check('... one attempt once it went on 3 s (the second of the clock)', (C0.Map = 4) and (C0.Rec = 4));
  Inc(CurTick, 30);
  ClimbAt(1, CL_RESET, 400, 500);
  Inc(CurTick, 10);
  Settle;
  C0 := Count('S3001');
  Check('... and its R is no second attempt', (C0.Map = 4) and (C0.Prof = 4) and (C0.Rec = 4));

  { Bob: ten real attempts in ten seconds, the eighth a finish: six count (a full bucket), the finish
    counts beyond them, the rest not }
  C0 := Count('S3002');
  for k := 1 to 10 do
  begin
    ClimbAt(2, CL_START, 100, 500);
    Inc(CurTick, 50);
    if k = 8 then
      CapAt(2, 100, 500)
    else
      ClimbAt(2, CL_RESET, 250, 500);
    Inc(CurTick, 10);
  end;
  Settle;
  C1 := Count('S3002');
  Check(Format('AttemptsPerMinute 6: ten attempts in 10 s, 6 count and the finish (%d)', [C1.Prof]),
    (C1.Prof = 7) and (C1.Rec = 7) and (C1.RecFin = 1) and (C1.Map - C0.Map = 7));
  { a minute later the bucket is full again }
  Inc(CurTick, 60 * 60);
  for k := 1 to 3 do
    Run(2, CL_RESET, 60, 150);
  Settle;
  C1 := Count('S3002');
  Check('a minute later attempts count again', (C1.Prof = 10) and (C1.Rec = 10));

  { seven more in 8 s: the three tokens left and the one that comes back; then a real run without a
    token counts later in the run, once the bucket has one again }
  for k := 1 to 7 do
    Run(2, CL_RESET, 60, 150);
  Settle;
  C1 := Count('S3002');
  Check(Format('seven more in 8 s: four count (%d)', [C1.Prof]), C1.Prof = 14);
  ClimbAt(2, CL_START, 100, 500);
  for k := 1 to 6 do
  begin
    Inc(CurTick, 60);
    TickEv;
  end;
  Settle;
  C1 := Count('S3002');
  Check('a run of 6 s without a token is no attempt yet', C1.Prof = 14);
  for k := 1 to 6 do
  begin
    Inc(CurTick, 60);
    TickEv;
  end;
  Settle;
  C1 := Count('S3002');
  Check('... it counts in the run, once the bucket has a token again', C1.Prof = 15);
  ClimbAt(2, CL_RESET, 100, 500);
  Inc(CurTick, 10);

  { Bob leaves 5 s into a run (no second of the clock in between): the run is an attempt }
  Inc(CurTick, 60 * 60);
  ClimbAt(2, CL_START, 100, 500);
  Inc(CurTick, 300);
  Leave(2);
  Inc(CurTick, 10);
  Settle;
  C1 := Count('S3002');
  Check('a run of 5 s that ends with the visit is an attempt', (C1.Prof = 16) and (C1.Rec = 16));
  { Bob is back at once: his account keeps its bucket (5 tokens), a reconnect brings no new ones }
  Join(2, 'Bob', 'S3002');
  Spawn(2);
  Inc(CurTick, 10);
  for k := 1 to 7 do
    Run(2, CL_RESET, 60, 150);
  Settle;
  C1 := Count('S3002');
  Check(Format('a reconnect keeps the bucket of the account: 5 of 7 count (%d)', [C1.Prof - 16]), C1.Prof = 21);

  { SAVE: the run goes on through a death and a load; it is one attempt, counted once it is real }
  Cmd(1, '!mode save');
  Inc(CurTick, 10);
  Settle;
  C0 := Count('S3001');
  ClimbAt(1, CL_START, 100, 500);
  Inc(CurTick, 20);
  ClimbAt(1, CL_SAVE, 110, 500);
  Inc(CurTick, 40);
  ClimbAt(1, CL_DEATH, 115, 500);
  Inc(CurTick, 40);
  ClimbAt(1, CL_RESET, 110, 500);
  Inc(CurTick, 10);
  Settle;
  C1 := Count('S3001');
  Check('SAVE: a death and a load in the first 2 s: no attempt yet', (C1.Map = C0.Map) and (C1.Save = 0));
  Inc(CurTick, 120);
  TickEv;
  Settle;
  C1 := Count('S3001');
  Check('SAVE: the run is one attempt once it went on 3 s (the record of SAVE)', (C1.Map = C0.Map + 1) and
    (C1.Save = 1) and (C1.Prof = C0.Prof + 1));
  ClimbAt(1, CL_DEATH, 900, 500);
  Inc(CurTick, 30);
  ClimbAt(1, CL_RESET, 110, 500);
  Inc(CurTick, 10);
  Settle;
  C1 := Count('S3001');
  Check('SAVE: deaths and loads later are no more attempts', (C1.Map = C0.Map + 1) and (C1.Save = 1));
  Cmd(1, '!mode pure');
  Inc(CurTick, 10);
  Settle;

  { Gus, a guest: his attempt counts for the map }
  C0 := Count('S3001');
  Run(3, CL_RESET, 240, 0);
  Run(3, CL_RESET, 20, 0);
  Settle;
  C1 := Count('S3001');
  Check('a guest: his attempt counts for the map, his R at the start not', C1.Map = C0.Map + 1);

  { AttemptMinDistance = 0: no distance rule }
  SetRule(3, 0, 6);
  Inc(CurTick, 60 * 60);
  C0 := Count('S3001');
  Run(1, CL_RESET, 60, 500);
  Settle;
  C1 := Count('S3001');
  Check('AttemptMinDistance = 0: R after 1 s 500 px away is no attempt', C1.Prof = C0.Prof);

  { 0/0/0: every start is an attempt, as before 7.5.0 - no limit, the record made by the start }
  SetRule(0, 0, 0);
  C0 := Count('S3001');
  for k := 1 to 8 do
    Run(1, CL_RESET, 5, 0);
  Settle;
  C1 := Count('S3001');
  Check('0/0/0: eight quick starts are eight attempts', (C1.Prof = C0.Prof + 8) and (C1.Rec = C0.Rec + 8) and
    (C1.Map = C0.Map + 8));
  Join(4, 'Dora', 'S3004');
  Spawn(4);
  Inc(CurTick, 10);
  ClimbAt(4, CL_START, 100, 500);
  Inc(CurTick, 10);
  Settle;
  C1 := Count('S3004');
  Check('0/0/0: the start alone makes the record of the account, as before', C1.HasRec and (C1.Rec = 1));

  { AutoTier: the attempts per finish from the records of the accounts - the attempts of a guest count for
    nothing, the account with the most attempts for twice the second one at most }
  EnterCriticalSection(Engine.StateLock);
  try
    M := Engine.DB.FindMap('climb_tier', True);
    for k := 1 to 5 do
    begin
      j := Engine.DB.Climb.Obtain(9000 + k, CLIMB_PURE, 'climb_tier');
      Engine.DB.Climb[j]^.Attempts := 20;
      Engine.DB.Climb[j]^.Finishes := 4;
      Engine.DB.Climb[j]^.BestTicks := 3000 + k;
    end;
    Sug := Engine.ClimbSuggestTier(M, Per, Triers);
    Check(Format('AutoTier: 5 players, 5 attempts to a finish - difficulty 2 (%d, %.2f, %d)', [Sug, Per, Triers]),
      (Sug = 2) and (Triers = 5) and (Abs(Per - 5) < 0.001));
    j := Engine.DB.Climb.Obtain(9006, CLIMB_PURE, 'climb_tier');
    Engine.DB.Climb[j]^.Attempts := 10000;
    Engine.DB.Maps[M].ClimbAttempts := 100000;
    Sug := Engine.ClimbSuggestTier(M, Per, Triers);
    Check(Format('AutoTier: 10000 attempts of one account count as 40, 100000 of guests as none - still 2 (%d, %.2f, %d)',
      [Sug, Per, Triers]), (Sug = 2) and (Triers = 6) and (Abs(Per - 7) < 0.001));
    j := Engine.DB.Climb.Obtain(9007, CLIMB_SAVE, 'climb_tier');
    Engine.DB.Climb[j]^.Attempts := 3;
    Check('a reset of the map takes the records with attempts only (2), the ones with a finish stay',
      (Engine.DB.Climb.RemoveIdle('CLIMB_TIER') = 2) and (Engine.DB.Climb.Find(9006, CLIMB_PURE, 'climb_tier') < 0) and
      (Engine.DB.Climb.Find(9007, CLIMB_SAVE, 'climb_tier') < 0) and (Engine.DB.Climb.Find(9001, CLIMB_PURE, 'climb_tier') >= 0) and
      (Length(Engine.DB.Climb.OfMap('climb_tier')) = 5) and (Engine.DB.Climb.RemoveIdle('climb_tier') = 0));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;

  Engine.Free;
  Console.Free;
  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
