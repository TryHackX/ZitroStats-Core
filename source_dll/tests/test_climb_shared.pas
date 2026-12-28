program test_climb_shared;

{ [MySQL] Engine = mysql with the climb module and the tables of the website (5.8): server A runs a
  climb server on the shared database, server B shares it.
  - the accounts are in the shared database (zs_db_accounts), and the website's tables are written
    beside it (WebsiteTables, on by default): zs_players with the whole record of FullJson (the keys
    added in 5.8 as well, valid JSON), zs_climb_times and zs_climb_runs;
  - a decision of the website reaches the climb server;
  - an account merged on server B (/zs_merge) takes its climb times and runs along on server A
    (before 5.8 they were removed with the account), and the first finishes that name it;
  - an account deleted on server B: on server A the others get its places, and the files of its runs go;
  - WebsiteTables = 0 on B writes no rows of the website.
  Needs a MySQL or MariaDB server and a user that may create tables:

    test_climb_shared <host> <port> <database> <user> <password>

  It drops the zs_db_* tables and the website's tables at the start and at the end. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_db, zs_engine, zs_climbrec, zs_climb, mysqlwire;

const
  SID_A = 7791;
  SID_B = 7792;

var
  Failures: Integer = 0;
  CurTick: LongInt = 0;
  C: TMyConnection;
  { the events pushed to each engine (Settle waits until it processed them) }
  Pushes: array[0..1] of LongInt;
  Engines: array[0..1] of TZSEngine;

procedure Check(const Name: string; Ok: Boolean);
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
  end;
end;

procedure DeleteTree(const Dir: AnsiString);
var
  SR: TSearchRec;
  P: AnsiString;
begin
  if not DirectoryExists(Dir) then
    Exit;
  if FindFirst(Dir + PathDelim + '*', faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Name = '.') or (SR.Name = '..') then
        Continue;
      P := Dir + PathDelim + SR.Name;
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

function Slot(E: TZSEngine): LongInt;
begin
  if E = Engines[1] then
    Result := 1
  else
    Result := 0;
end;

procedure Push(E: TZSEngine; Ev: TZSEvent);
begin
  Ev.Tick := CurTick;
  E.PushEvent(Ev);
  Inc(Pushes[Slot(E)]);
end;

procedure Settle(E: TZSEngine);
var
  A: TZSAction;
  T0: QWord;
begin
  T0 := GetTickCount64;
  while (E.Processed < Pushes[Slot(E)]) and (GetTickCount64 - T0 < 10000) do
    Sleep(5);
  while E.PopAction(A) do
    ;
end;

function WaitReady(E: TZSEngine): Boolean;
var
  T0: QWord;
begin
  T0 := GetTickCount64;
  while not E.IsReady and (GetTickCount64 - T0 < 20000) do
    Sleep(10);
  Result := E.IsReady;
end;

procedure Join(E: TZSEngine; Slot: LongInt; const Name, Steam: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := 'HW' + Steam;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  Ev.I[0] := TEAM_ALPHA;
  Ev.I[1] := 1;
  Push(E, Ev);
end;

procedure Leave(E: TZSEngine; Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeLeave);
  Ev.Slot := Slot;
  Push(E, Ev);
end;

procedure Spawn(E: TZSEngine; Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSpawn);
  Ev.Slot := Slot;
  Ev.I[0] := 255;
  Ev.I[1] := 255;
  Push(E, Ev);
end;

procedure MapAfter(E: TZSEngine; const Name: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := GS_CTF;
  Ev.I[1] := 99;
  Push(E, Ev);
end;

procedure ClimbStart(E: TZSEngine; Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := CL_START;
  Push(E, Ev);
end;

procedure Cap(E: TZSEngine; Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := FLAG_SCORE;
  Ev.I[1] := TEAM_BRAVO;
  Push(E, Ev);
end;

function Scalar(const SQL: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  R := C.Query(SQL);
  try
    if R.RowCount = 0 then
      Result := ''
    else
      Result := R.Str(0, 0);
  finally
    R.Free;
  end;
end;

function WaitFor(const SQL, Want: AnsiString; Seconds: LongInt): Boolean;
var
  T0: QWord;
  Got: AnsiString;
begin
  T0 := GetTickCount64;
  Got := '';
  repeat
    try
      Got := Scalar(SQL);
      if Got = Want then
        Exit(True);
    except
      on Ex: Exception do
        Got := 'error: ' + Ex.Message;
    end;
    Sleep(250);
  until GetTickCount64 - T0 > QWord(Seconds) * 1000;
  WriteLn('       (waited for "', Want, '", last "', Got, '")');
  Result := False;
end;

procedure DropTables;
const
  T: array[0..15] of AnsiString = ('zs_db_accounts', 'zs_db_maps', 'zs_db_server', 'zs_db_seasons', 'zs_db_meta', 'zs_db_jobs',
    'zs_db_player_maps', 'zs_players', 'zs_maps', 'zs_server', 'zs_climb_maps', 'zs_climb_times', 'zs_climb_runs',
    'zs_climb_replays', 'zs_climb_mapgeo', 'zs_climb_decisions');
var
  k: LongInt;
begin
  for k := 0 to High(T) do
    C.Exec('DROP TABLE IF EXISTS ' + T[k]);
  C.Exec('DROP TABLE IF EXISTS zs_climb_demos');
  C.Exec('DROP TABLE IF EXISTS zs_player_map_stats');
end;

function MakeEngine(const Root: AnsiString; Sid: LongInt; Climb, Website: Boolean): TZSEngine;
var
  L: TStringList;
begin
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
    L.Add('[General]');
    L.Add('DataPath = ' + Root + PathDelim + 'data' + PathDelim);
    L.Add('LogPath = ' + Root + PathDelim + 'logs' + PathDelim);
    L.Add('BackupPath = ' + Root + PathDelim + 'backup' + PathDelim);
    if Climb then
    begin
      L.Add('[Climb]');
      L.Add('Enabled = 1');
      L.Add('StartRadius = 0');
      L.Add('ReviewSource = both');
      L.Add('ReplayPath = ' + Root + PathDelim + 'replays' + PathDelim);
    end;
    L.Add('[Ranking]');
    L.Add('MinHumansForStats = 1');
    L.Add('[Identity]');
    L.Add('SteamAuthWaitSeconds = 0');
    L.Add('[MySQL]');
    L.Add('Engine = mysql');
    L.Add('Host = ' + ParamStr(1));
    L.Add('Port = ' + ParamStr(2));
    L.Add('Database = ' + ParamStr(3));
    L.Add('User = ' + ParamStr(4));
    L.Add('Password = ' + ParamStr(5));
    L.Add('ServerID = ' + IntToStr(Sid));
    L.Add('SyncSeconds = 1');
    L.Add('MirrorIntervalSeconds = 5');
    L.Add('FullJson = 1');
    if not Website then
      L.Add('WebsiteTables = 0');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  Result := TZSEngine.Create(Root + PathDelim + 'script');
  Result.Start;
end;

function IdOf(E: TZSEngine; const Steam: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  EnterCriticalSection(E.StateLock);
  try
    for k := 0 to E.DB.ProfileCount - 1 do
      if E.DB.Valid(k) and (E.DB.Profiles[k]^.ActiveSteam = Steam) then
        Exit(E.DB.Profiles[k]^.ID);
  finally
    LeaveCriticalSection(E.StateLock);
  end;
end;

{ waits until engine E knows the account of this SteamID (the other server's, after a pull) }
function WaitAccount(E: TZSEngine; const Steam: AnsiString; Seconds: LongInt): LongInt;
var
  T0: QWord;
begin
  T0 := GetTickCount64;
  repeat
    Result := IdOf(E, Steam);
    if Result > 0 then
      Exit;
    Sleep(200);
  until GetTickCount64 - T0 > QWord(Seconds) * 1000;
end;

{ the first finish of climb_sql on engine E, and the place of an account there (0 = none) }
function FirstOf(E: TZSEngine): LongInt;
begin
  EnterCriticalSection(E.StateLock);
  try
    Result := E.DB.Maps[E.DB.FindMap('climb_sql', False)].ClimbFirstId;
  finally
    LeaveCriticalSection(E.StateLock);
  end;
end;

function RankOf(E: TZSEngine; Account: LongInt): LongInt;
var
  R: PClimbTime;
begin
  EnterCriticalSection(E.StateLock);
  try
    Result := 0;
    R := E.DB.Climb[E.DB.Climb.Find(Account, CLIMB_PURE, 'climb_sql')];
    if R <> nil then
      Result := R^.Rank;
  finally
    LeaveCriticalSection(E.StateLock);
  end;
end;

procedure MakeFile(const Path: AnsiString);
var
  F: TFileStream;
begin
  ForceDirectories(ExtractFileDir(Path));
  F := TFileStream.Create(Path, fmCreate);
  F.Free;
end;

var
  RootA, RootB, S, Replay, Demo: AnsiString;
  A, B: TZSEngine;
  Alice, Bob, Carl, Dora, k, Src, Dst, BobTimes, AliceFinishes, RunOwner: LongInt;
  Pts: Double;
  T0: QWord;
  R: PClimbTime;
  Run: PClimbRunRec;
begin
  if ParamCount < 5 then
  begin
    WriteLn('test_climb_shared <host> <port> <database> <user> <password>');
    Halt(2);
  end;
  C := TMyConnection.Create;
  C.Host := ParamStr(1);
  C.Port := StrToIntDef(ParamStr(2), 3306);
  C.Database := ParamStr(3);
  C.User := ParamStr(4);
  C.Password := ParamStr(5);
  C.Connect;
  DropTables;

  RootA := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'climb_shared_a');
  RootB := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'climb_shared_b');
  A := MakeEngine(RootA, SID_A, True, True);
  Engines[0] := A;
  Check('A ready on the shared database', WaitReady(A) and not A.IsReadOnly);
  MapAfter(A, 'climb_sql');
  Join(A, 1, 'Alice', 'S3001');
  Join(A, 2, 'Bob', 'S3002');
  Spawn(A, 1);
  Spawn(A, 2);
  CurTick := 100;
  ClimbStart(A, 1);
  CurTick := 3100;
  Cap(A, 1);
  CurTick := 3200;
  ClimbStart(A, 2);
  CurTick := 6800;
  Cap(A, 2);
  Settle(A);
  Alice := IdOf(A, 'S3001');
  Bob := IdOf(A, 'S3002');
  Check(Format('A: Alice #%d and Bob #%d', [Alice, Bob]), (Alice > 0) and (Bob > 0) and (Alice <> Bob));

  { the statistics are in the shared database, the website's tables beside it }
  Check('zs_db_accounts: Alice and Bob', WaitFor('SELECT COUNT(*) FROM zs_db_accounts WHERE steam IN (''S3001'', ''S3002'') ' +
    'AND deleted = 0', '2', 30));
  Check('zs_players (WebsiteTables): Alice and Bob of server A', WaitFor('SELECT COUNT(*) FROM zs_players WHERE server_id = ' +
    IntToStr(SID_A), '2', 30));
  S := Scalar('SELECT CONCAT(JSON_VALID(data), '' '', LOCATE(''"streaks": ['', data) > 0, '' '', LOCATE(''"teams": {"alpha"'', data) > 0, '' '', ' +
    'LOCATE(''"names": [{"name": "Alice"'', data) > 0, '' '', LOCATE(''"ratings": {"ffa"'', data) > 0) FROM zs_players WHERE server_id = ' +
    IntToStr(SID_A) + ' AND profile_id = ' + IntToStr(Alice));
  Check('zs_players.data: valid JSON with the keys of 5.8 (' + S + ')', S = '1 1 1 1 1');
  { 5.8: the whole record of the map and of the server (FullJson) }
  Check('zs_maps.data: the map as JSON (weapons, heat, matchups)', WaitFor('SELECT CONCAT(JSON_VALID(data), '' '', ' +
    'LOCATE(''"weapons": ['', data) > 0, '' '', LOCATE(''"heat": {"cell_px": 64'', data) > 0, '' '', LOCATE(''"matchups": ['', data) > 0) ' +
    'FROM zs_maps WHERE server_id = ' + IntToStr(SID_A) + ' AND name = ''climb_sql''', '1 1 1 1', 30));
  Check('zs_server.data: the server as JSON (weapons, activity, days, seasons)', WaitFor('SELECT CONCAT(JSON_VALID(data), '' '', ' +
    'LOCATE(''"weekday_hour": [['', data) > 0, '' '', LOCATE(''"daily": ['', data) > 0, '' '', LOCATE(''"seasons": ['', data) > 0, '' '', ' +
    'LOCATE(''"weapons": ['', data) > 0) FROM zs_server WHERE server_id = ' + IntToStr(SID_A), '1 1 1 1 1', 30));
  Check('zs_climb_times: the two times of A', WaitFor('SELECT COUNT(*) FROM zs_climb_times WHERE server_id = ' + IntToStr(SID_A) +
    ' AND best_ticks > 0', '2', 30));
  Check('zs_climb_runs: the two runs of A', WaitFor('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ' + IntToStr(SID_A), '2', 30));

  { a decision of the website on the shared database }
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin) VALUES (' + IntToStr(SID_A) +
    ', 1, ''approve'', ''clean'', ''webadmin'')');
  Check('a decision of the website is applied on the shared database', WaitFor('SELECT LEFT(result, 3) FROM zs_climb_decisions ' +
    'WHERE server_id = ' + IntToStr(SID_A) + ' AND run_id = 1 AND applied_at IS NOT NULL', 'ok:', 30));

  { B shares the database, without the website's tables; Bob is merged into Alice there }
  Leave(A, 1);
  Leave(A, 2);
  Settle(A);
  B := MakeEngine(RootB, SID_B, False, False);
  Engines[1] := B;
  Check('B ready on the shared database', WaitReady(B) and not B.IsReadOnly);
  Check('B knows Alice and Bob', (WaitAccount(B, 'S3001', 30) = Alice) and (WaitAccount(B, 'S3002', 30) = Bob));
  EnterCriticalSection(B.StateLock);
  try
    Src := B.DB.IndexOfId(Bob);
    Dst := B.DB.IndexOfId(Alice);
    if B.DB.Valid(Src) and B.DB.Valid(Dst) then
      B.DB.MergeProfile(Dst, Src, 1000);
  finally
    LeaveCriticalSection(B.StateLock);
  end;
  Check('zs_db_accounts: Bob merged into Alice', WaitFor('SELECT CONCAT(deleted, '' '', merged_into) FROM zs_db_accounts WHERE id = ' +
    IntToStr(Bob), '1 ' + IntToStr(Alice), 30));
  { A learns it: Bob goes, his time and his run go to Alice }
  T0 := GetTickCount64;
  repeat
    Sleep(250);
  until (IdOf(A, 'S3002') = 0) or (GetTickCount64 - T0 > 30000);
  BobTimes := -1;
  AliceFinishes := -1;
  RunOwner := -1;
  EnterCriticalSection(A.StateLock);
  try
    if A.DB.IndexOfId(Bob) < 0 then
    begin
      BobTimes := 0;
      for k := 0 to A.DB.Climb.Places - 1 do
      begin
        R := A.DB.Climb.Items[k];
        { a place left by a record that went (the merge moved it) }
        if R = nil then
          Continue;
        if R^.AccountId = Bob then
          Inc(BobTimes);
        if (R^.AccountId = Alice) and SameText(R^.MapName, 'climb_sql') and (R^.Mode = CLIMB_PURE) then
          AliceFinishes := R^.Finishes;
      end;
      Run := A.DB.Climb.Run(2);
      if Run <> nil then
        RunOwner := Run^.AccountId;
    end;
  finally
    LeaveCriticalSection(A.StateLock);
  end;
  Check(Format('A: Bob is gone, no time of his is left (%d)', [BobTimes]), BobTimes = 0);
  Check(Format('A: Alice has the finishes of both on climb_sql (%d)', [AliceFinishes]), AliceFinishes = 2);
  Check(Format('A: Bob''s run belongs to Alice now (#%d)', [RunOwner]), RunOwner = Alice);
  Check('WebsiteTables = 0: B wrote no rows of the website', Scalar('SELECT COUNT(*) FROM zs_players WHERE server_id = ' +
    IntToStr(SID_B)) = '0');

  { 7.5.0: RankedMaps = marked on A; B marks climb_sql, A takes the mark from the shared database and counts the
    points of its times again (once, ClimbHousekeeping) }
  Pts := -1;
  EnterCriticalSection(A.StateLock);
  try
    A.Cfg.ClimbRankedMarked := True;
    A.DB.ClimbRankedOnly := True;
    A.ClimbRankedChanged;
    k := A.DB.Climb.Find(Alice, CLIMB_PURE, 'climb_sql');
    if k >= 0 then
      Pts := A.DB.Climb[k]^.Points;
  finally
    LeaveCriticalSection(A.StateLock);
  end;
  Check(Format('A, RankedMaps = marked: climb_sql gives no points before a mark (%.1f)', [Pts]), Pts = 0);
  EnterCriticalSection(B.StateLock);
  try
    k := B.DB.FindMap('climb_sql', False);
    if k >= 0 then
    begin
      B.DB.Maps[k].ClimbRanked := 1;
      B.DB.TouchMap(k);
    end;
  finally
    LeaveCriticalSection(B.StateLock);
  end;
  Check('B knows climb_sql and marks it', k >= 0);
  T0 := GetTickCount64;
  repeat
    Sleep(250);
    EnterCriticalSection(A.StateLock);
    try
      k := A.DB.Climb.Find(Alice, CLIMB_PURE, 'climb_sql');
      if k >= 0 then
        Pts := A.DB.Climb[k]^.Points;
    finally
      LeaveCriticalSection(A.StateLock);
    end;
  until (Pts > 0) or (GetTickCount64 - T0 > 30000);
  Check(Format('A takes the mark of B from the shared database and counts the points again (%.1f)', [Pts]), Pts > 0);

  { Carl takes the record, Dora is named as the first of the map (a finish from before the runs were kept); B merges
    Dora into Carl, then deletes Carl }
  Join(A, 1, 'Carl', 'S3003');
  Join(A, 2, 'Dora', 'S3004');
  Spawn(A, 1);
  Spawn(A, 2);
  CurTick := 9000;
  ClimbStart(A, 1);
  CurTick := 9500;
  Cap(A, 1);
  ClimbStart(A, 2);
  CurTick := 13000;
  Cap(A, 2);
  Settle(A);
  Carl := IdOf(A, 'S3003');
  Dora := IdOf(A, 'S3004');
  Leave(A, 1);
  Leave(A, 2);
  Settle(A);
  Check(Format('B learns of Carl #%d and Dora #%d', [Carl, Dora]), (WaitAccount(B, 'S3003', 30) > 0) and
    (WaitAccount(B, 'S3004', 30) > 0));
  Carl := IdOf(A, 'S3003');
  Dora := IdOf(A, 'S3004');
  Check(Format('A: Carl holds the record (%d), Alice is second (%d)', [RankOf(A, Carl), RankOf(A, Alice)]),
    (RankOf(A, Carl) = 1) and (RankOf(A, Alice) = 2));
  EnterCriticalSection(A.StateLock);
  try
    k := A.DB.FindMap('climb_sql', False);
    A.DB.Maps[k].ClimbFirstId := Dora;
    A.DB.TouchMap(k);
    Replay := A.ClimbReplayFile(3);
    Demo := A.ClimbRunDemoFile(3);
    Check('A: run #3 is Carl''s', A.DB.Climb.Run(3)^.AccountId = Carl);
  finally
    LeaveCriticalSection(A.StateLock);
  end;
  MakeFile(Replay);
  MakeFile(Demo);
  EnterCriticalSection(B.StateLock);
  try
    B.DB.MergeProfile(B.DB.IndexOfId(Carl), B.DB.IndexOfId(Dora), 1000);
  finally
    LeaveCriticalSection(B.StateLock);
  end;
  T0 := GetTickCount64;
  repeat
    Sleep(250);
  until (IdOf(A, 'S3004') = 0) or (GetTickCount64 - T0 > 30000);
  Sleep(2500);
  Check(Format('A: Dora merged into Carl, who is the first now (%d)', [FirstOf(A)]), FirstOf(A) = Carl);
  EnterCriticalSection(B.StateLock);
  try
    B.DB.DeleteProfile(B.DB.IndexOfId(Carl));
  finally
    LeaveCriticalSection(B.StateLock);
  end;
  T0 := GetTickCount64;
  repeat
    Sleep(250);
  until ((IdOf(A, 'S3003') = 0) and not FileExists(Demo)) or (GetTickCount64 - T0 > 30000);
  Check(Format('A: Carl deleted on B: Alice has the record (%d) and the first finish (%d)', [RankOf(A, Alice), FirstOf(A)]),
    (IdOf(A, 'S3003') = 0) and (RankOf(A, Alice) = 1) and (FirstOf(A) = Alice));
  Check('A: the replay and the demo of his run are gone', not FileExists(Replay) and not FileExists(Demo));

  B.Free;
  A.Free;
  DropTables;
  C.Free;
  DeleteTree(RootA);
  DeleteTree(RootB);
  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
