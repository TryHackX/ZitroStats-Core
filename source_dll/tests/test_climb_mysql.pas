program test_climb_mysql;

{ [Climb] MySQLTables end to end: the engine runs a climb server with [MySQL] switched on, and what
  reaches zs_climb_maps, _times, _runs and _replays is read back; a website's rows in
  zs_climb_decisions (approve, reject, delete, an unknown action) are applied and answered. Needs a
  MySQL or MariaDB server and a user that may create tables:

    test_climb_mysql <host> <port> <database> <user> <password>

  It works in its own server id (7790) and removes its rows at the end. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_db, zs_engine, zs_climbrec, zs_climb, zs_climb_replay, zs_mem, zs_fileio,
  mysqlwire;

const
  SID = 7790;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  CurTick: LongInt;
  C: TMyConnection;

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

procedure Push(Ev: TZSEvent);
begin
  Ev.Tick := CurTick;
  Engine.PushEvent(Ev);
  Inc(Pushed);
end;

procedure Settle;
var
  A: TZSAction;
  T0: QWord;
begin
  T0 := GetTickCount64;
  while (Engine.Processed < Pushed) and (GetTickCount64 - T0 < 10000) do
    Sleep(5);
  while Engine.PopAction(A) do
    ;
end;

function WaitReady: Boolean;
var
  T0: QWord;
begin
  T0 := GetTickCount64;
  while not Engine.IsReady and (GetTickCount64 - T0 < 10000) do
    Sleep(10);
  Result := Engine.IsReady;
end;

procedure Join(Slot: LongInt; const Name, Steam: AnsiString);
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

procedure ClimbStart(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := CL_START;
  Push(Ev);
end;

procedure Cap(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := FLAG_SCORE;
  Ev.I[1] := TEAM_BRAVO;
  Push(Ev);
end;

procedure Tape(RunId, N, FromTick: LongInt);
var
  Ev: TZSEvent;
  F: TTapeFrameArray;
  k: LongInt;
  Raw: AnsiString;
begin
  F := nil;
  SetLength(F, N);
  for k := 0 to N - 1 do
  begin
    FillChar(F[k], SizeOf(F[k]), 0);
    F[k].Tick := FromTick + k;
    F[k].X := 100 + k * 2;
    F[k].Y := 300 - k;
    F[k].Keys := MK_RIGHT;
  end;
  Raw := '';
  SetLength(Raw, N * SizeOf(TTapeFrame));
  Move(F[0], Raw[1], Length(Raw));
  Ev := NewEvent(zeClimb);
  Ev.I[0] := CL_TAPE;
  Ev.I[1] := RunId;
  Ev.S1 := Raw;
  Push(Ev);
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

{ waits until the query gives Want (the copy writes every 5 s) }
function WaitFor(const SQL, Want: AnsiString; Seconds: LongInt): Boolean;
var
  T0: QWord;
begin
  T0 := GetTickCount64;
  repeat
    try
      if Scalar(SQL) = Want then
        Exit(True);
    except
    end;
    Sleep(250);
  until GetTickCount64 - T0 > QWord(Seconds) * 1000;
  Result := False;
end;

procedure DropTables;
const
  T: array[0..6] of AnsiString = ('zs_climb_maps', 'zs_climb_times', 'zs_climb_runs', 'zs_climb_replays',
    'zs_climb_mapgeo', 'zs_climb_decisions', 'zs_climb_run_members');
var
  k: LongInt;
begin
  for k := 0 to High(T) do
    C.Exec('DROP TABLE IF EXISTS ' + T[k]);
end;

var
  Root, S: AnsiString;
  TeamRun: TClimbRunRec;
  TeamRunId, Pass: LongInt;
  L: TStringList;
  CR: PClimbRunRec;
  W: AnsiString;
  k: LongInt;
begin
  if ParamCount < 5 then
  begin
    WriteLn('test_climb_mysql <host> <port> <database> <user> <password>');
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
  { A fresh test database starts with the server table of an older installation. }
  C.Exec('CREATE TABLE IF NOT EXISTS zs_server (server_id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
  C.Exec('CREATE TABLE zs_climb_maps (server_id INT NOT NULL, map_name VARCHAR(64) NOT NULL, PRIMARY KEY(server_id,map_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  C.Exec('INSERT INTO zs_climb_maps VALUES (8888, ''legacy-row'')');

  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'climb_mysql_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
    L.Add('[Climb]');
    L.Add('Enabled = 1');
    L.Add('StartRadius = 0');
    L.Add('ReviewSource = both');
    { This fixture tests two personal bests and a third histogram-only finish.
      Season-only candidates have their own integration scenario in test_climb. }
    L.Add('[Seasons]');
    L.Add('Enabled = 0');
    L.Add('[Ranking]');
    L.Add('MinHumansForStats = 1');
    L.Add('[Identity]');
    L.Add('SteamAuthWaitSeconds = 0');
    L.Add('[MySQL]');
    L.Add('Enabled = 1');
    L.Add('Host = ' + ParamStr(1));
    L.Add('Port = ' + ParamStr(2));
    L.Add('Database = ' + ParamStr(3));
    L.Add('User = ' + ParamStr(4));
    L.Add('Password = ' + ParamStr(5));
    L.Add('ServerID = ' + IntToStr(SID));
    L.Add('MirrorIntervalSeconds = 5');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);

  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready', WaitReady and not Engine.IsReadOnly);
  CurTick := 0;
  MapAfter('climb_sql');
  Join(1, 'Alice', 'S3001');
  Join(2, 'Bob', 'S3002');
  Spawn(1);
  Spawn(2);
  { Alice: the record, it waits for a check (Review = wr); Bob slower, also pending until a verified time exists }
  CurTick := 100;
  ClimbStart(1);
  CurTick := 3100;
  Cap(1);
  CurTick := 3200;
  ClimbStart(2);
  CurTick := 6800;
  Cap(2);
  Settle;
  Tape(1, 3000, 100);
  Settle;

  Check('zs_climb_runs: both runs', WaitFor('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ' + IntToStr(SID), '2', 30));
  Check('zs_climb_maps: the record and two finishers', WaitFor('SELECT CONCAT(pure_wr_ticks, '' '', pure_finishers, '' '', kind) ' +
    'FROM zs_climb_maps WHERE server_id = ' + IntToStr(SID) + ' AND map_name = ''climb_sql''', '3000 2 normal', 20));
  { 7.5.0: the columns the copy adds to an older table - not marked, gives points (RankedMaps = all) }
  Check('zs_climb_maps 7.5.0: ranked 0, scores 1', WaitFor('SELECT CONCAT(ranked, '' '', scores) ' +
    'FROM zs_climb_maps WHERE server_id = ' + IntToStr(SID) + ' AND map_name = ''climb_sql''', '0 1', 20));
  { 7.7.0 (B-08): the points are compared as a number in SQL - CONCAT of ROUND(points, 1) gives "10.0" on MariaDB
    and "10" on MySQL 8.4, which is the same value }
  S := Scalar('SELECT CONCAT(rank_pos, '' '', IF(ABS(points - 10) < 0.05, ''10pts'', CONCAT(''points='', points)), '' '', ' +
    'status, '' '', best_ms) FROM zs_climb_times t WHERE server_id = ' + IntToStr(SID) + ' AND best_ticks = 3000');
  Check('zs_climb_times: Alice first, 10 points, waits, 50000 ms (' + S + ')', S = '1 10pts pending 50000');
  S := Scalar('SELECT CONCAT(status, '' '', flags, '' '', player_name) FROM zs_climb_runs WHERE server_id = ' +
    IntToStr(SID) + ' AND run_id = 1');
  Check('zs_climb_runs: Alice''s record waits (' + S + ')', Pos('pending record', S) = 1);
  Check('slower run also waits without an approved record',
    Scalar('SELECT status FROM zs_climb_runs WHERE server_id = ' + IntToStr(SID) + ' AND run_id = 2') = 'pending');
  Check('zs_climb_replays: the replay of the record, as it is on disk', WaitFor('SELECT bytes = LENGTH(data) AND bytes = ' +
    IntToStr(FileSizeOf(Engine.ClimbReplayFile(1))) + ' FROM zs_climb_replays WHERE server_id = ' + IntToStr(SID) +
    ' AND run_id = 1', '1', 20));
  Check('zs_climb_decisions: made by the library, empty', Scalar('SELECT COUNT(*) FROM zs_climb_decisions') = '0');

  Check('an existing map table gains the histogram column without losing another server',
    Scalar('SELECT COUNT(*) FROM zs_climb_maps WHERE server_id=8888 AND finish_histogram IS NULL') = '1');
  CurTick := 7000;
  ClimbStart(1);
  CurTick := 10800;
  Cap(1);
  Settle;
  Check('mirror includes a repeated slower finish and an unreviewed record',
    WaitFor('SELECT CONCAT(JSON_VALUE(finish_histogram, ''$.series[0].bins[2]''), ''/'',' +
      'JSON_VALUE(finish_histogram, ''$.series[0].bins[3]'')) FROM zs_climb_maps WHERE server_id=' +
      IntToStr(SID) + ' AND map_name=''climb_sql''', '1/2', 25) and
    (Scalar('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id=' + IntToStr(SID)) = '3') and
    (Scalar('SELECT CONCAT(ticks,''/'',status) FROM zs_climb_runs WHERE server_id=' + IntToStr(SID) +
      ' AND run_id=3') = '3800/pending'));

  Check('run and distribution refer to the same measured route', Scalar('SELECT BINARY r.route_id = ' +
    'JSON_VALUE(m.finish_histogram, ''$.series[0].route'') FROM zs_climb_runs r JOIN zs_climb_maps m ' +
    'ON r.server_id=m.server_id AND r.map_name=m.map_name WHERE r.run_id=1 AND r.server_id=' + IntToStr(SID)) = '1');

  { the website decides }
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin) VALUES (' + IntToStr(SID) +
    ', 1, ''approve'', ''clean run'', ''webadmin'')');
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin) VALUES (' + IntToStr(SID) +
    ', 2, ''explode'', '''', ''webadmin'')');
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin) VALUES (8888, 2, ''reject'', '''', ''other'')');
  Check('a decision of the website is applied and answered', WaitFor('SELECT LEFT(result, 3) FROM zs_climb_decisions ' +
    'WHERE run_id = 1 AND applied_at IS NOT NULL', 'ok:', 30));
  W := Scalar('SELECT result FROM zs_climb_decisions WHERE action = ''explode''');
  Check('an unknown action is refused (' + W + ')', Pos('refused:', W) = 1);
  Check('a row of another server is left alone', Scalar('SELECT COUNT(*) FROM zs_climb_decisions WHERE server_id = 8888 ' +
    'AND applied_at IS NULL') = '1');
  EnterCriticalSection(Engine.StateLock);
  try
    CR := Engine.DB.Climb.Run(1);
    Check('the run is approved in the game, by the website''s admin', (CR <> nil) and (CR^.Status = CLIMB_APPROVED) and
      (CR^.DecidedBy = 'web:webadmin') and (CR^.Reason = 'clean run'));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('zs_climb_runs follows: approved', WaitFor('SELECT CONCAT(status, '' '', decided_by) FROM zs_climb_runs WHERE ' +
    'server_id = ' + IntToStr(SID) + ' AND run_id = 1', 'approved web:webadmin', 20));
  Check('all three individual finishes are indexed',
    Scalar('SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=' + IntToStr(SID)) = '3');
  Check('this server advertises a committed membership index',
    Scalar('SELECT run_members_at = updated_at FROM zs_server WHERE server_id=' + IntToStr(SID)) = '1');
  Check('upgraded server advertises its review source and original INI policy',
    Scalar('SELECT CONCAT(climb_review_mode,''/'',climb_protection_ticks,''/'',climb_review_web) ' +
      'FROM zs_server WHERE server_id='+IntToStr(SID)) = 'legacy/0/1');
  C.Exec('INSERT INTO zs_climb_decisions (server_id,run_id,action,admin,value) VALUES (' +
    IntToStr(SID) + ',0,''policy'',''webadmin'',''top3:180''),(8888,0,''policy'',''other'',''manual:0'')');
  Check('policy row is acknowledged by the game and published back to the website',
    WaitFor('SELECT CONCAT(s.climb_review_mode,''/'',s.climb_protection_ticks,''/'',LEFT(d.result,3)) ' +
      'FROM zs_server s JOIN zs_climb_decisions d ON d.server_id=s.server_id AND d.applied_at IS NOT NULL ' +
      'WHERE d.action=''policy'' AND s.server_id='+IntToStr(SID),'top3/180/ok:',30));
  Check('running game applied policy to the correct server',
    (Engine.ClimbReviewPolicy='top3') and (Engine.ClimbProtectionTicks=180) and
    (Scalar('SELECT COUNT(*) FROM zs_climb_decisions WHERE server_id=8888 AND action=''policy'' AND applied_at IS NULL')='1'));
  { 7.13.0: a tele set of the website comes with its text in payload, goes into the game's file and names itself in
    the row of its map; a set whose number differs from its text is refused }
  C.Exec('INSERT INTO zs_climb_decisions (server_id,run_id,action,admin,map_name,value,payload) VALUES (' +
    IntToStr(SID) + ',0,''tele_set'',''webadmin'',''climb_sql'',''7'',''v2;7;;T,A,a,a,10,10,c,0,0,20,500,0''),(' +
    IntToStr(SID) + ',0,''tele_set'',''webadmin'',''climb_sql'',''8'',''v2;9;;T,A,a,a,10,10,c,0,0,20,500,0'')');
  Check('a tele set of the website is applied', WaitFor('SELECT LEFT(result,3) FROM zs_climb_decisions WHERE ' +
    'action=''tele_set'' AND value=''7'' AND applied_at IS NOT NULL', 'ok:', 30));
  Check('a tele set with another number in its text is refused', WaitFor('SELECT LEFT(result,8) FROM zs_climb_decisions ' +
    'WHERE action=''tele_set'' AND value=''8'' AND applied_at IS NOT NULL', 'refused:', 30));
  Check('the row of the map names the set', WaitFor('SELECT CONCAT(tele_set,''/'',tele_state) FROM zs_climb_maps ' +
    'WHERE server_id=' + IntToStr(SID) + ' AND map_name=''climb_sql''', '7/on', 30));
  W := '';
  for k := 1 to 50 do
  begin
    if FileExists(Engine.TeleFile) then
      with TStringList.Create do
      try
        LoadFromFile(Engine.TeleFile);
        W := Text;
      finally
        Free;
      end;
    if Pos('v2;7;;', W) > 0 then
      Break;
    Sleep(100);
  end;
  Check('the set is in data/climb-teles.txt (' + Engine.TeleFile + ')', Pos('climb_sql'#9'7'#9#9'v2;7;;', W) > 0);
  C.Exec('INSERT INTO zs_climb_run_members VALUES (8888, 44, 2)');
  EnterCriticalSection(Engine.StateLock);
  try
    TeamRun := Engine.DB.Climb.Run(2)^;
    TeamRun.Mode := CLIMB_COOP;
    SetLength(TeamRun.Squad, 3);
    TeamRun.Squad[0].AccountId := TeamRun.AccountId;
    TeamRun.Squad[1].AccountId := 44;
    TeamRun.Squad[2].AccountId := 44;
    TeamRunId := Engine.DB.Climb.AddRun(TeamRun);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('a COOP partner and the finisher are each indexed once', WaitFor(
    'SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=' + IntToStr(SID) +
    ' AND run_id=' + IntToStr(TeamRunId), '2', 20) and (Scalar('SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=' +
    IntToStr(SID) + ' AND run_id=' + IntToStr(TeamRunId) + ' AND account_id=44') = '1'));
  EnterCriticalSection(Engine.StateLock);
  try
    CR := Engine.DB.Climb.Run(TeamRunId);
    SetLength(CR^.Squad, 2);
    CR^.Squad[1].AccountId := 55;
    Engine.DB.Climb.TouchRun(TeamRunId);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('an edited squad removes the old partner and indexes the new one', WaitFor(
    'SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=' + IntToStr(SID) +
    ' AND account_id=55', '1', 20) and (Scalar('SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=' +
    IntToStr(SID) + ' AND account_id=44') = '0'));
  { the replay file of the third run is empty, as a crash leaves one: the whole passes that follow come by it }
  with TFileStream.Create(Engine.ClimbReplayFile(3), fmCreate) do
    Free;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.DB.Climb.Run(3)^.Replay := True;
    Engine.DB.Climb.TouchRun(3);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  for Pass := 1 to 2 do
  begin
    C.Exec('START TRANSACTION');
    C.Exec('DELETE FROM zs_climb_run_members WHERE server_id=' + IntToStr(SID) + ' AND account_id=55');
    C.Exec('UPDATE zs_server SET run_members_at=NULL WHERE server_id=' + IntToStr(SID));
    C.Exec('COMMIT');
    EnterCriticalSection(Engine.StateLock);
    try
      Engine.Cfg.MySQLFullJson := not Engine.Cfg.MySQLFullJson;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    Check('full backfill #' + IntToStr(Pass) + ' restores historical partners with its readiness stamp', WaitFor(
      'SELECT COUNT(*) FROM zs_climb_run_members m JOIN zs_server s ON s.server_id=m.server_id ' +
      'AND s.run_members_at=s.updated_at WHERE m.server_id=' + IntToStr(SID) + ' AND m.account_id=55', '1', 20));
  end;
  Check('an empty replay file is not sent, the replay of the record is still there', Scalar('SELECT GROUP_CONCAT(run_id, ' +
    '''/'', bytes > 0 ORDER BY run_id) FROM zs_climb_replays WHERE server_id=' + IntToStr(SID)) = '1/1');
  { Removing the historical team run leaves the SOLO board untouched. }
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.DB.Climb.RemoveRun(TeamRunId);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  { a deleted run leaves the tables at once, not with the next whole pass }
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin) VALUES (' + IntToStr(SID) +
    ', 2, ''delete'', ''test'', ''webadmin'')');
  Check('delete: the run leaves zs_climb_runs', WaitFor('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ' +
    IntToStr(SID), '2', 30));
  Check('delete: Bob''s time is gone from the board', WaitFor('SELECT COUNT(*) FROM zs_climb_times WHERE server_id = ' +
    IntToStr(SID) + ' AND best_ticks > 0', '1', 20));

  Check('deleting a run removes only its own membership rows',
    (Scalar('SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=' + IntToStr(SID) + ' AND run_id=2') = '0') and
    (Scalar('SELECT COUNT(*) FROM zs_climb_run_members WHERE server_id=8888 AND run_id=2') = '1'));
  Engine.Free;
  C.Exec('DELETE FROM zs_climb_decisions WHERE server_id IN (' + IntToStr(SID) + ', 8888)');
  DropTables;
  C.Free;
  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
