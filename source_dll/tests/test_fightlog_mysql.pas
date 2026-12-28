program test_fightlog_mysql;

{ 7.12.0 (KL-14 ... KL-17, KL-22): the SQL of the fight log against a real MariaDB / MySQL.
  test_fightlog_mysql host port database user password - a database for tests only: the three tables of
  the fight log are dropped at the start, the engine's run fills the website's tables.
  The tables and their counters, the numbers (a new run, a table that came back empty, a lost answer to a
  COMMIT), a row the database refuses, the size and the age with two servers, the operations on accounts
  in portions and after a new start, the database away and back; then the size of the file of zs_fights
  (InnoDB, file per table) while 5 times what a log of 64 MB (the smallest MaxSizeMB) holds goes through it
  (the deleted rows purged before the next pass, as on a server with a pass a minute); then the engine
  with the copy to SQL: the mirror thread writes the fights, and the stop writes what is left. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_fight, zs_config, zs_fightlog, zs_engine, mysqlwire;

var
  Failures: Integer = 0;
  Host, Db, User, Pass: AnsiString;
  Port: LongInt;
  C: TMyConnection;
  MaxPacket: Int64;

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

function NewConn: TMyConnection;
begin
  Result := TMyConnection.Create;
  Result.Host := Host;
  Result.Port := Port;
  Result.User := User;
  Result.Password := Pass;
  Result.Database := Db;
  Result.ConnectTimeoutMs := 5000;
  Result.IOTimeoutMs := 120000;
  Result.Connect;
end;

function Q1(const SQL: AnsiString): Int64;
var
  R: TMyResult;
begin
  R := C.Query(SQL);
  try
    if (R.RowCount > 0) and not R.IsNull(0, 0) then
      Result := R.Int(0, 0)
    else
      Result := 0;
  finally
    R.Free;
  end;
end;

function S1(const SQL: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  R := C.Query(SQL);
  try
    if (R.RowCount > 0) and not R.IsNull(0, 0) then
      Result := R.Str(0, 0)
    else
      Result := '';
  finally
    R.Free;
  end;
end;

{ a fight of Victim by Killer with Hits hits in detail }
function MakeRow(Victim, Killer, Hits: LongInt): TFightRow;
var
  R: TLfRecord;
  k: LongInt;
begin
  R := Default(TLfRecord);
  R.Used := True;
  R.Closed := True;
  R.When := Now;
  R.MapName := 'ctf_Ash';
  R.Kind := LFD_ENEMY;
  R.VictimName := 'V' + IntToStr(Victim);
  R.VictimId := Victim;
  R.KillerName := 'K' + IntToStr(Killer);
  R.KillerId := Killer;
  R.KillerWeapon := WEP_AK74;
  R.DeathTick := 10000;
  R.FromTick := 9400;
  R.EndTick := 10240;
  R.CloseTick := 10240;
  R.LifeTick := 9000;
  R.Counted := True;
  R.Lost := 5;
  R.Gained := 5;
  for k := 0 to Min(Hits, LF_EVENTS) - 1 do
  begin
    R.Events[k] := Default(TLfEvent);
    R.Events[k].Kind := LFE_TAKEN;
    R.Events[k].Other := 2 + k mod 3;
    R.Events[k].OtherId := Killer + k mod 3;
    R.Events[k].Weapon := WEP_AK74;
    R.Events[k].Tick := 9500 + k * 10;
    R.Events[k].LastTick := R.Events[k].Tick;
    R.Events[k].Count := 1;
    R.Events[k].Damage := 10;
    R.Events[k].Health := 100;
    R.Events[k].Dist := 300;
    R.Events[k].Flight := 0.3;
    R.Events[k].Speed := 2;
    R.Events[k].LastZone := HZ_BODY;
    R.Events[k].Zones[HZ_BODY] := 1;
    R.Events[k].Text := 'P' + IntToStr(Killer + k mod 3);
    Inc(R.Count);
  end;
  if R.Count > 0 then
    R.Events[R.Count - 1].Flags := LFF_LETHAL;
  FlPack(R, 1252, 10, 4, Result);
end;

procedure AddRows(Q: TFightQueue; N, Victim, Killer, Hits: LongInt);
var
  k: LongInt;
  Row: TFightRow;
begin
  for k := 1 to N do
  begin
    Row := MakeRow(Victim, Killer, Hits);
    Q.Add(Row, False, MonoMs);
  end;
end;

procedure Say(W: TFightWriter);
var
  k: LongInt;
begin
  for k := 0 to W.Messages.Count - 1 do
    WriteLn('  ', W.Messages[k]);
  W.Messages.Clear;
end;

{ one pass; False when it failed (the message is shown) }
function Drive(W: TFightWriter; Active: Boolean; Keep, Mb: LongInt): Boolean;
begin
  Result := True;
  try
    W.Pass(C, Active, Keep, Mb, MaxPacket);
  except
    on E: Exception do
    begin
      WriteLn('  (pass failed: ', E.Message, ')');
      Result := False;
    end;
  end;
  Say(W);
end;

{ the counters of a server are those of its rows }
function Counted(Sid: LongInt): Boolean;
var
  S: AnsiString;
begin
  S := IntToStr(Sid);
  Result := (Q1('SELECT fights FROM zs_fight_state WHERE server_id = ' + S) =
      Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = ' + S)) and
    (Q1('SELECT bytes FROM zs_fight_state WHERE server_id = ' + S) =
      Q1('SELECT COALESCE(SUM(bytes), 0) FROM zs_fights WHERE server_id = ' + S)) and
    (Q1('SELECT oldest_id FROM zs_fight_state WHERE server_id = ' + S) =
      Q1('SELECT COALESCE(MIN(fight_id), 0) FROM zs_fights WHERE server_id = ' + S)) and
    (Q1('SELECT bytes FROM zs_fight_state WHERE server_id = ' + S) =
      Q1('SELECT COALESCE(SUM(LENGTH(detail)), 0) FROM zs_fights WHERE server_id = ' + S));
  if not Result then
    WriteLn('  (counters of server ', Sid, ': ', S1('SELECT CONCAT(fights, '' '', bytes, '' '', oldest_id) FROM ' +
      'zs_fight_state WHERE server_id = ' + S), ', rows: ', S1('SELECT CONCAT(COUNT(*), '' '', COALESCE(SUM(bytes), 0), ' +
      ''' '', COALESCE(MIN(fight_id), 0)) FROM zs_fights WHERE server_id = ' + S), ')');
end;

procedure DropTables;
begin
  C.Exec('DROP TABLE IF EXISTS zs_fights, zs_fight_state, zs_fight_accounts');
end;

procedure BasicTests;
var
  Q: TFightQueue;
  W: TFightWriter;
  Row: TFightRow;
  Lost0: Int64;
begin
  { the tables, the numbers, the counters }
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 1);
  try
    AddRows(Q, 5, 1001, 1002, 6);
    Check('a first pass makes the tables and writes the fights', Drive(W, True, 365, 2048) and (Q.Count = 0) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1 AND fight_id BETWEEN 1 AND 5') = 5));
    Check('... the counters of the server in the same transaction', Counted(1) and
      (Q1('SELECT newest_id FROM zs_fight_state WHERE server_id = 1') = 5) and
      (Q1('SELECT enabled FROM zs_fight_state WHERE server_id = 1') = 1) and
      (Q1('SELECT keep_days FROM zs_fight_state WHERE server_id = 1') = 365) and
      (Q1('SELECT limit_mb FROM zs_fight_state WHERE server_id = 1') = 2048) and
      (S1('SELECT oldest_at FROM zs_fight_state WHERE server_id = 1') <> '') and
      (S1('SELECT newest_at FROM zs_fight_state WHERE server_id = 1') <> ''));
    Check('... and the status for /zs_status', Q.Status.Known and (Q.Status.Fights = 5) and (Q.Status.NewestId = 5));
    Check('the row as written: the detail and the summary', (Q1('SELECT LENGTH(detail) FROM zs_fights WHERE ' +
      'server_id = 1 AND fight_id = 3') = Length(MakeRow(1001, 1002, 6).Detail)) and
      (S1('SELECT victim_name FROM zs_fights WHERE server_id = 1 AND fight_id = 3') = 'V1001') and
      (Q1('SELECT killer_id FROM zs_fights WHERE server_id = 1 AND fight_id = 3') = 1002));
  finally
    W.Free;
    Q.Free;
  end;

  { a new run of the library: the numbers go on }
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 1);
  try
    AddRows(Q, 2, 1001, 1002, 3);
    Check('a new run: the numbers go on after the table (#6, #7)', Drive(W, True, 365, 2048) and
      (Q1('SELECT MAX(fight_id) FROM zs_fights WHERE server_id = 1') = 7) and Counted(1));
  finally
    W.Free;
    Q.Free;
  end;

  { the table came back empty (a restored copy without it): the counters are counted again, the numbers
    still go on after the last one given }
  C.Exec('DELETE FROM zs_fights WHERE server_id = 1');
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 1);
  try
    AddRows(Q, 1, 1001, 1002, 3);
    Check('an emptied table: no number given twice (#8), the counters counted again', Drive(W, True, 365, 2048) and
      (Q1('SELECT MAX(fight_id) FROM zs_fights WHERE server_id = 1') = 8) and Counted(1) and
      (Q1('SELECT fights FROM zs_fight_state WHERE server_id = 1') = 1));

    { the COMMIT went in, its answer did not come: the next connection takes them off the list }
    W.FailAfterCommit := True;
    AddRows(Q, 3, 1001, 1002, 3);
    Check('a lost answer: the pass fails after the COMMIT', not Drive(W, True, 365, 2048) and (Q.Count = 3));
    W.Reset;
    AddRows(Q, 1, 1001, 1002, 3);
    Check('... the next connection finds them in the table: nothing twice, nothing skipped',
      Drive(W, True, 365, 2048) and (Q.Count = 0) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1') = 5) and
      (Q1('SELECT MAX(fight_id) FROM zs_fights WHERE server_id = 1') = 12) and Counted(1));

    { a row the database refuses: left out and counted, the others go }
    C.Exec('SET SESSION sql_mode = ''STRICT_TRANS_TABLES''');
    Lost0 := Q1('SELECT lost FROM zs_fight_state WHERE server_id = 1');
    AddRows(Q, 1, 1001, 1002, 3);
    Row := MakeRow(1001, 1002, 3);
    Row.Detail := Row.Detail + StringOfChar('x', 5000);
    Q.Add(Row, False, MonoMs);
    AddRows(Q, 1, 1001, 1002, 3);
    Check('a row too long for the table: left out, said, counted as lost; the others written',
      Drive(W, True, 365, 2048) and (Q.Count = 0) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1 AND fight_id IN (13, 15)') = 2) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1 AND fight_id = 14') = 0) and
      (Q1('SELECT lost FROM zs_fight_state WHERE server_id = 1') = Lost0 + 1) and (Q.Status.LostRun = 1) and Counted(1));

    { the database away and back }
    C.Close;
    AddRows(Q, 2, 1001, 1002, 3);
    Check('the database away: the pass fails, the fights wait', not Drive(W, True, 365, 2048) and (Q.Count = 2));
    C.Free;
    C := NewConn;
    W.Reset;
    Check('... and back: they are written', Drive(W, True, 365, 2048) and (Q.Count = 0) and
      (Q1('SELECT MAX(fight_id) FROM zs_fights WHERE server_id = 1') = 17) and Counted(1));
  finally
    W.Free;
    Q.Free;
  end;
end;

procedure LimitTests;
var
  Q1s, Q2s: TFightQueue;
  W1, W2: TFightWriter;
  n1, n2, Each, k: LongInt;
begin
  Q1s := TFightQueue.Create;
  W1 := TFightWriter.Create(Q1s, 1);
  Q2s := TFightQueue.Create;
  W2 := TFightWriter.Create(Q2s, 2);
  try
    AddRows(Q1s, 40, 1001, 1002, 6);
    AddRows(Q2s, 50, 2001, 2002, 6);
    Drive(W1, True, 365, 2048);
    Drive(W2, True, 365, 2048);
    n1 := Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1');
    n2 := Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 2');
    Each := Length(MakeRow(1001, 1002, 6).Detail) + FL_ROW_COST;
    { a budget of 10 fights for server 1 }
    W1.BudgetBytes := 10 * Each;
    Check('over its size: the oldest fights of the server go down to the budget, the other server''s stay',
      Drive(W1, True, 365, 2048) and (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1') = 10) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 2') = n2) and Counted(1) and Counted(2) and
      (Q1('SELECT MIN(fight_id) FROM zs_fights WHERE server_id = 1') =
        Q1('SELECT MAX(fight_id) FROM zs_fights WHERE server_id = 1') - 9));
    WriteLn('  server 1 had ', n1, ' fights, the budget took them to 10');
    W1.BudgetBytes := 0;

    { too old: KeepDays }
    C.Exec('UPDATE zs_fights SET at_time = NOW() - INTERVAL 400 DAY WHERE server_id = 1 ORDER BY fight_id LIMIT 3');
    C.Exec('UPDATE zs_fight_state SET oldest_at = NOW() - INTERVAL 400 DAY WHERE server_id = 1');
    Check('older than KeepDays: they go, the oldest left is the next one', Drive(W1, True, 365, 2048) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1') = 7) and Counted(1) and
      (Q1('SELECT COUNT(*) FROM zs_fight_state WHERE server_id = 1 AND oldest_at > NOW() - INTERVAL 1 DAY') = 1));

    { many at once: 500 a pass }
    for k := 1 to 4 do
    begin
      AddRows(Q2s, 200, 2001, 2002, 2);
      Drive(W2, True, 365, 2048);
    end;
    n2 := Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 2');
    C.Exec('UPDATE zs_fights SET at_time = NOW() - INTERVAL 400 DAY WHERE server_id = 2');
    C.Exec('UPDATE zs_fight_state SET oldest_at = NOW() - INTERVAL 400 DAY WHERE server_id = 2');
    Check('more than 500 too old: 500 in a pass', Drive(W2, True, 365, 2048) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 2') = n2 - FL_CLEAN_MAX) and Counted(2));
    Check('... the rest at the next', Drive(W2, True, 365, 2048) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 2') = 0) and Counted(2) and
      (Q1('SELECT fights FROM zs_fight_state WHERE server_id = 2') = 0) and
      (S1('SELECT oldest_at FROM zs_fight_state WHERE server_id = 2') = ''));
  finally
    W1.Free;
    Q1s.Free;
    W2.Free;
    Q2s.Free;
  end;
end;

procedure OpTests;
var
  Q: TFightQueue;
  W: TFightWriter;
  U: Int64;
  Passes: LongInt;
begin
  C.Exec('DELETE FROM zs_fights WHERE server_id = 3');
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 3);
  try
    AddRows(Q, 5, 3001, 3002, 3);
    AddRows(Q, 3, 3003, 3002, 3);
    Q.AddOp(FLOP_MERGE, 3001, 3001, 3101);
    Q.AddOp(FLOP_DETACH, 3003, 3003, 0);
    AddRows(Q, 2, 3001, 3002, 3);
    W.PortionLimit := 1;
    Drive(W, True, 365, 2048);
    U := Q1('SELECT upto_fight FROM zs_fight_accounts WHERE server_id = 3 AND first_id = 3001');
    Check('the operations: a row each, with a number between the fights (after #8, before #11)',
      (U = Q1('SELECT MIN(fight_id) FROM zs_fights WHERE server_id = 3') + 8) and
      (Q1('SELECT upto_fight FROM zs_fight_accounts WHERE server_id = 3 AND first_id = 3003') = U + 1) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND fight_id > ' + IntToStr(U)) = 2));
    Check('... in portions: one statement in this pass', (Q1('SELECT COUNT(*) FROM zs_fight_accounts WHERE ' +
      'server_id = 3 AND done = 0') = 2));
  finally
    W.Free;
    Q.Free;
  end;
  { the library starts again in the middle: the next run goes on from the table }
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 3);
  try
    W.PortionLimit := 1;
    Passes := 0;
    repeat
      Drive(W, False, 365, 2048);
      Inc(Passes);
    until (Q1('SELECT COUNT(*) FROM zs_fight_accounts WHERE server_id = 3 AND done = 0') = 0) or (Passes > 20);
    WriteLn('  the operations took ', Passes, ' more pass(es) after the new start');
    Check('a new start goes on with them, also with [FightLog] off; the merged account''s fights up to it name the ' +
      'other, the later ones keep theirs', (Passes > 1) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = 3101') = 5) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = 3001') = 2) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = 3001 AND fight_id <= ' + IntToStr(U)) = 0));
    Check('the detached account: its fights keep its number, negative (no page links it, forgetting still finds them)',
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = -3003') = 3) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = 3003') = 0));

    { a reset of the server: every fight before it goes, the later ones stay }
    W.PortionLimit := 1;
    AddRows(Q, 4, 3001, 3002, 3);
    Drive(W, True, 365, 2048);
    Q.AddOp(FLOP_RESET, 0, 0, 0);
    AddRows(Q, 2, 3005, 3006, 3);
    Drive(W, True, 365, 2048);
    U := Q1('SELECT reset_upto FROM zs_fight_state WHERE server_id = 3');
    Check('a reset: its number is kept in zs_fight_state until it is done', U > 0);
    Passes := 0;
    repeat
      Drive(W, True, 365, 2048);
      Inc(Passes);
    until (Q1('SELECT reset_upto FROM zs_fight_state WHERE server_id = 3') = 0) or (Passes > 20);
    Check('... the fights up to it are deleted, the later ones and the counters stay right',
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3') = 2) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND fight_id <= ' + IntToStr(U)) = 0) and Counted(3) and
      (Q1('SELECT COUNT(*) FROM zs_fight_accounts WHERE server_id = 3') = 0) and
      (Q1('SELECT lost FROM zs_fight_state WHERE server_id = 3') = 0) and
      (Q1('SELECT newest_id FROM zs_fight_state WHERE server_id = 3') = U + 2));
    Check('the other servers'' fights are untouched', Counted(1) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 1') > 0));

    { AFL-02 (the audit of 7.12.0): [FightLog] switched off while fights wait - they were recorded while it was on and
      go in all the same (the state stays off), so the operation behind them still reaches the fights in the database;
      before, they stayed on the list for good and the operation with them (O-E9-10) }
    AddRows(Q, 3, 3007, 3008, 3);
    Q.AddOp(FLOP_DETACH, 3005, 3005, 0);
    Passes := 0;
    repeat
      Drive(W, False, 365, 2048);
      Inc(Passes);
    until (Q1('SELECT COUNT(*) FROM zs_fight_accounts WHERE server_id = 3 AND done = 0') = 0) or (Passes > 20);
    Check('AFL-02: [FightLog] off while fights wait: they are written, the log stays off, and the operation behind ' +
      'them reaches the fights in the database', (Q.Count = 0) and not Q.HasOps and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = 3007') = 3) and
      (Q1('SELECT COUNT(*) FROM zs_fight_accounts WHERE server_id = 3 AND first_id = 3005 AND done = 1') = 1) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 3 AND victim_id = 3005') = 0) and
      (Q1('SELECT enabled FROM zs_fight_state WHERE server_id = 3') = 0) and Counted(3));
  finally
    W.Free;
    Q.Free;
  end;
  { without the tables nothing is made for an operation }
  DropTables;
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 4);
  try
    Q.AddOp(FLOP_MERGE, 1, 1, 2);
    Check('[FightLog] off and no tables: the operations are dropped, no table is made', Drive(W, False, 365, 2048) and
      not Q.HasOps and (Q1('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ' +
      'TABLE_NAME LIKE ''zs\_fight%''') = 0));
  finally
    W.Free;
    Q.Free;
  end;
end;

{ the file of zs_fights while 5 times what a log of 16 MB holds goes through it }
{ the deleted fights are purged before the next pass, as on a server where a pass comes once a minute }
procedure WaitPurge;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while (MonoMs - T0 < 5000) and (Q1('SELECT COUNT FROM information_schema.INNODB_METRICS WHERE ' +
    'NAME = ''trx_rseg_history_len''') > 20) do
    Sleep(5);
end;

procedure SizeTest(LIMIT_MB, Turns: LongInt);
var
  Q: TFightQueue;
  W: TFightWriter;
  Dir, Path: AnsiString;
  SR: TSearchRec;
  Each, PerTurn, k, Biggest: Int64;
  Turn: LongInt;
  Size: Int64;
  T0: Int64;

  function FileBytes: Int64;
  begin
    Result := -1;
    if FindFirst(Path, faAnyFile, SR) = 0 then
    begin
      Result := SR.Size;
      FindClose(SR);
    end;
  end;

begin
  Dir := S1('SELECT @@datadir');
  if S1('SELECT @@innodb_file_per_table') <> '1' then
  begin
    WriteLn('  (innodb_file_per_table is off: the size of the file is not measured)');
    Exit;
  end;
  DropTables;
  Q := TFightQueue.Create;
  W := TFightWriter.Create(Q, 9);
  try
    AddRows(Q, 1, 9001, 9002, 24);
    Drive(W, True, 365, LIMIT_MB);
    Path := IncludeTrailingPathDelimiter(Dir) + Db + PathDelim + 'zs_fights.ibd';
    if FileBytes < 0 then
    begin
      WriteLn('  (', Path, ' cannot be read here: the size of the file is not measured)');
      Exit;
    end;
    Each := Length(MakeRow(9001, 9002, 24).Detail);
    PerTurn := Round(LIMIT_MB * 1048576.0 * FL_BUDGET_SHARE / (Each + FL_ROW_COST));
    WriteLn(Format('  a fight of %d bytes of detail: the log of %d MB holds %d of them', [Each, LIMIT_MB, PerTurn]));
    Biggest := 0;
    T0 := MonoMs;
    for Turn := 1 to Turns do
    begin
      k := 0;
      while k < PerTurn do
      begin
        AddRows(Q, FL_SEND_MAX, 9001 + k mod 50, 9100 + k mod 70, 24);
        Inc(k, FL_SEND_MAX);
        Drive(W, True, 365, LIMIT_MB);
        WaitPurge;
        Biggest := Max(Biggest, FileBytes);
      end;
      Size := FileBytes;
      C.Exec('ANALYZE TABLE zs_fights');
      WriteLn(Format('  turn %d: %d fights, %.1f MB counted, the file %.1f MB (pages: %s)', [Turn,
        Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 9'),
        (Q1('SELECT bytes + fights * ' + IntToStr(FL_ROW_COST) + ' FROM zs_fight_state WHERE server_id = 9')) / 1048576,
        Size / 1048576, S1('SELECT CONCAT(''data '', ROUND(DATA_LENGTH / 1048576, 1), '' MB, indexes '', ' +
        'ROUND(INDEX_LENGTH / 1048576, 1), '' MB, free '', ROUND(DATA_FREE / 1048576, 1), '' MB'') FROM ' +
        'information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ''zs_fights''')]));
    end;
    WriteLn(Format('  %d s for %d turns', [(MonoMs - T0) div 1000, Turns]));
    Check(Format('the file of zs_fights stays within MaxSizeMB = %d (at most %.1f MB)', [LIMIT_MB, Biggest / 1048576]),
      Biggest <= LIMIT_MB * 1048576);
    Check('... and the counters are those of the rows', Counted(9));
  finally
    W.Free;
    Q.Free;
  end;
end;

{ the engine with the copy to SQL: the mirror thread writes the fights; the stop writes what is left }
procedure EngineTest;
var
  Root, Script: AnsiString;
  Ini: TStringList;
  E: TZSEngine;
  Row: TFightRow;
  T0: Int64;
  k: LongInt;
begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'fightlog_mysql_tmp');
  Script := Root + PathDelim + 'script';
  ForceDirectories(Script);
  Ini := TStringList.Create;
  try
    Ini.Add('[MySQL]');
    Ini.Add('Enabled = 1');
    Ini.Add('Host = ' + Host);
    Ini.Add('Port = ' + IntToStr(Port));
    Ini.Add('Database = ' + Db);
    Ini.Add('User = ' + User);
    Ini.Add('Password = ' + Pass);
    Ini.Add('ServerID = 5');
    Ini.Add('MirrorIntervalSeconds = 5');
    Ini.Add('[FightLog]');
    Ini.Add('Enabled = 1');
    Ini.Add('KeepDays = 365');
    Ini.Add('MaxSizeMB = 2048');
    Ini.SaveToFile(Script + PathDelim + 'settings.ini');
  finally
    Ini.Free;
  end;
  E := TZSEngine.Create(Script);
  try
    E.Start;
    T0 := MonoMs;
    while not E.IsReady and (MonoMs - T0 < 30000) do
      Sleep(20);
    Check('engine: ready, [FightLog] on', E.IsReady and E.FightLogActive);
    for k := 1 to 3 do
    begin
      Row := MakeRow(5001, 5002, 4);
      E.FightQueue.Add(Row, False, MonoMs);
    end;
    T0 := MonoMs;
    while (MonoMs - T0 < 40000) and (E.FightQueue.Count > 0) do
      Sleep(100);
    Check('engine: the mirror thread writes the fights after its pass', (E.FightQueue.Count = 0) and
      (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 5') = 3) and Counted(5) and
      (Q1('SELECT enabled FROM zs_fight_state WHERE server_id = 5') = 1));
    for k := 1 to 2 do
    begin
      Row := MakeRow(5001, 5002, 4);
      E.FightQueue.Add(Row, False, MonoMs);
    end;
  finally
    E.Free;
  end;
  Check('engine: the stop writes the fights still waiting', (Q1('SELECT COUNT(*) FROM zs_fights WHERE server_id = 5') = 5)
    and Counted(5));
  DeleteFile(Script + PathDelim + 'settings.ini');
end;

begin
  if ParamCount < 5 then
  begin
    WriteLn('usage: test_fightlog_mysql host port database user password');
    Halt(2);
  end;
  Host := ParamStr(1);
  Port := StrToIntDef(ParamStr(2), 3306);
  Db := ParamStr(3);
  User := ParamStr(4);
  Pass := ParamStr(5);
  C := NewConn;
  try
    MaxPacket := StrToInt64Def(S1('SELECT @@max_allowed_packet'), 4 * 1024 * 1024);
    WriteLn('  ', C.ServerVersion);
    DropTables;
    BasicTests;
    LimitTests;
    OpTests;
    SizeTest(64, 5);
    EngineTest;
  finally
    C.Free;
  end;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  if Failures <> 0 then
    Halt(1);
end.
