program test_webops_mysql;

{ 7.5.0 on a real database (a throwaway one, named zs_webops_test: every table in it is dropped first),
  with Engine = mysql-primary and the website tables: the rows of zs_climb_decisions are taken before
  they are applied ('running'); a row taken by a game that stopped before its answer gets "unknown:"
  after the restart and is not applied again; a row of another server stays untouched; a manual backup
  and a restore through the website rows ("ok:", then "done:"); the restore replaces the state of this
  server in zs_game_records in one batch of the SQL queue (a restart reads exactly the backup back,
  the numbers given out stay given out); the season tools remove archives through the SQL queue
  (REC_DEL_SEASON); automatic backups are written in mysql-primary; the list of the backups reaches
  zs_server.backups. The game settings: zs_server.settings carries the settings the website may change;
  a row of zs_settings_requests with an old hash is refused, a good one changes settings.ini (Polish
  text through cp1250 and back), loads it and answers with the changes; a row left 'running' by a game
  that stopped gets "unknown:". A request older than an hour (an operation or a change of settings) is
  refused as expired, a decision of [Climb] as old is not; the end of a season that is not the running
  one is refused. Run from source_dll:
  test_webops_mysql <host> <port> zs_webops_test <user> <password> }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, mysqlwire, zs_types, zs_util, zs_db, zs_engine, zs_testkit;

const
  SID = 9101;

var
  Engine: TZSEngine;
  C: TMyConnection;
  Root: AnsiString;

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
  A: TZSAction;
begin
  T0 := GetTickCount64;
  repeat
    if Engine <> nil then
      while Engine.PopAction(A) do ;
    try
      if Scalar(SQL) = Want then
        Exit(True);
    except
    end;
    Sleep(250);
  until GetTickCount64 - T0 > QWord(Seconds) * 1000;
  Result := False;
end;

{ the people of zs_web_staff as the engine has them, waited for }
function Staff(const Want: AnsiString; Seconds: LongInt): Boolean;
var
  T0: QWord;
  A: TZSAction;
  S: AnsiString;
  k: LongInt;
begin
  T0 := GetTickCount64;
  repeat
    while Engine.PopAction(A) do ;
    S := '';
    for k := 0 to High(Engine.StaffWeb) do
      S := S + Engine.StaffWeb[k].Steam + ':' + BoolToStr(Engine.StaffWeb[k].Admin, 'admin', 'moderator') + ':' +
        Engine.StaffWeb[k].Words + '|';
    Result := S = Want;
    if not Result then
      Sleep(250);
  until Result or (GetTickCount64 - T0 > QWord(Seconds) * 1000);
end;

function Ask(const Action, Value, Reason: AnsiString): Int64;
begin
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (' +
    IntToStr(SID) + ', 0, ' + MyStr(Action) + ', ' + MyStr(Reason) + ', ''Admin'', NULL, ' + MyStr(Value) + ')');
  Result := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
end;

function ResultOf(Id: Int64): AnsiString;
begin
  Result := Scalar('SELECT IFNULL(result, '''') FROM zs_climb_decisions WHERE id = ' + IntToStr(Id));
end;

procedure StartEngine;
var
  T0: Int64;
begin
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 30000) do
    Sleep(10);
end;

{ what a console command answers }
function Told(const Command, Part: AnsiString): Boolean;
var
  Ev: TZSEvent;
  A: TZSAction;
  T0: QWord;
begin
  while Engine.PopAction(A) do ;
  Ev := NewEvent(zeCommand);
  Ev.S1 := Command;
  Ev.I[0] := SRC_CONSOLE;
  Ev.I[1] := 1;
  Engine.PushEvent(Ev);
  Result := False;
  T0 := GetTickCount64;
  repeat
    Sleep(20);
    while Engine.PopAction(A) do
      Result := Result or (Pos(Part, A.Text) > 0);
  until Result or (GetTickCount64 - T0 > 3000);
end;

procedure StopEngine;
begin
  Engine.Free;
  Engine := nil;
end;

procedure NextMap(const Name: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Engine.PushEvent(Ev);
  Sleep(500);
end;

{ a batch that waits for the database }
function QueueFile(N: LongInt): AnsiString;
begin
  Result := Root + PathDelim + 'nickreg' + PathDelim + 'sql-queue-' + IntToStr(SID) + PathDelim + Format('%.18d.wal', [N]);
end;

function ProfileOf(const Name: AnsiString): PPlayerProfile;
var
  k: LongInt;
begin
  Result := nil;
  for k := 0 to Engine.DB.ProfileCount - 1 do
    if (Engine.DB.Profiles[k] <> nil) and (Engine.DB.Profiles[k]^.ActiveName = Name) then
      Exit(Engine.DB.Profiles[k]);
end;

var
  L: TStringList;
  R: TMyResult;
  k, Idx, NextId, Profiles: LongInt;
  Stale, Other, B, Rs, F, StaleSet, Bad, Good, OldOp, OldClimb, OldSet, Se: Int64;
  Name, Home, Ans, Hash: AnsiString;
  P: PPlayerProfile;
  A: TSeasonArchive;
  SR: TSearchRec;
  HasAuto, Restored: Boolean;
begin
  if (ParamCount < 5) or (ParamStr(3) <> 'zs_webops_test') then
  begin
    WriteLn('test_webops_mysql <host> <port> zs_webops_test <user> <password>');
    Halt(2);
  end;
  C := TMyConnection.Create;
  C.Host := ParamStr(1);
  C.Port := StrToIntDef(ParamStr(2), 3306);
  C.Database := ParamStr(3);
  C.User := ParamStr(4);
  C.Password := ParamStr(5);
  C.Connect;
  { a throwaway database: every table goes }
  L := TStringList.Create;
  try
    R := C.Query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
    try
      for k := 0 to R.RowCount - 1 do
        L.Add(R.Str(k, 0));
    finally
      R.Free;
    end;
    for k := 0 to L.Count - 1 do
      C.Exec('DROP TABLE IF EXISTS `' + L[k] + '`');
  finally
    L.Free;
  end;
  C.Exec('CREATE TABLE zs_climb_decisions (id BIGINT NOT NULL AUTO_INCREMENT, server_id INT NOT NULL, run_id INT NOT NULL, ' +
    'action VARCHAR(16) NOT NULL, reason VARCHAR(255) NULL, admin VARCHAR(64) NULL, created_at TIMESTAMP NOT NULL ' +
    'DEFAULT CURRENT_TIMESTAMP, applied_at DATETIME NULL, result VARCHAR(255) NULL, map_name VARCHAR(64) NULL, ' +
    'value VARCHAR(32) NULL, PRIMARY KEY (id), KEY idx_open (server_id, applied_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  { taken by a game that stopped before it answered, and a row of another server }
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, admin, result) VALUES (' + IntToStr(SID) +
    ', 0, ''playersreset'', ''Admin'', ''running'')');
  Stale := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, admin) VALUES (9999, 0, ''playersreset'', ''Admin'')');
  Other := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  { the requests of the tab "Game settings": one taken by a game that stopped before it answered }
  C.Exec('CREATE TABLE zs_settings_requests (id BIGINT NOT NULL AUTO_INCREMENT, server_id INT NOT NULL, admin VARCHAR(64) ' +
    'NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, file_hash CHAR(64) NOT NULL DEFAULT '''', payload ' +
    'MEDIUMTEXT NULL, applied_at DATETIME NULL, result VARCHAR(255) NULL, changes MEDIUMTEXT NULL, PRIMARY KEY (id), ' +
    'KEY idx_open (server_id, applied_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  C.Exec('INSERT INTO zs_settings_requests (server_id, admin, payload, result) VALUES (' + IntToStr(SID) +
    ', ''Admin'', ''HUD.RefreshSeconds=4'', ''running'')');
  StaleSet := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  { sent two hours ago and never taken: the server was off }
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, admin, created_at) VALUES (' + IntToStr(SID) +
    ', 0, ''playersreset'', ''Admin'', NOW() - INTERVAL 2 HOUR)');
  OldOp := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, admin, created_at) VALUES (' + IntToStr(SID) +
    ', 5, ''approve'', ''Admin'', NOW() - INTERVAL 2 HOUR)');
  OldClimb := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  C.Exec('INSERT INTO zs_settings_requests (server_id, admin, payload, created_at) VALUES (' + IntToStr(SID) +
    ', ''Admin'', ''HUD.RefreshSeconds=5'', NOW() - INTERVAL 2 HOUR)');
  OldSet := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));

  Home := GetCurrentDir;
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'webops_mysql_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
    L.Add('[General]');
    L.Add('LogPath = logs/');
    L.Add('[Database]');
    L.Add('BackupPath = backup/');
    L.Add('AutoBackupDays = 1');
    L.Add('[Inactivity]');
    L.Add('Mode = none');
    L.Add('CheckPointsEnabled = 0');
    L.Add('[Seasons]');
    L.Add('Enabled = 1');
    L.Add('SeasonBroadcast = 0');
    L.Add('[MySQL]');
    L.Add('Engine = mysql-primary');
    L.Add('Host = ' + ParamStr(1));
    L.Add('Port = ' + ParamStr(2));
    L.Add('Database = ' + ParamStr(3));
    L.Add('User = ' + ParamStr(4));
    L.Add('Password = ' + ParamStr(5));
    L.Add('ServerID = ' + IntToStr(SID));
    L.Add('MirrorIntervalSeconds = 5');
    L.Add('WebsiteTables = 1');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);
  { 7.32.0: the people the panel of the website gave a role, as website/tools/community.sql makes the table }
  C.Exec('CREATE TABLE zs_web_staff (steam_id64 BIGINT UNSIGNED NOT NULL PRIMARY KEY, role ENUM(''moderator'',''admin'') NOT NULL ' +
    'DEFAULT ''moderator'', commands TEXT NOT NULL, added_by VARCHAR(64) NOT NULL DEFAULT '''', created INT UNSIGNED NOT NULL) ' +
    'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  C.Exec('INSERT INTO zs_web_staff (steam_id64, role, commands, created) VALUES (76561197960268729, ''moderator'', ' +
    '''players kick'', 1), (76561197960268730, ''admin'', ''zs_perf searchall'', 1)');
  StartEngine;
  Check('a primary engine ready and writable', Engine.IsReady and not Engine.IsReadOnly);
  Check('the game reads the people of the panel', Staff('S3001:moderator: players kick |S3002:admin: zs_perf searchall |', 40));
  Check('a row taken before and never answered: unknown, not applied again',
    WaitFor('SELECT LEFT(result, 8) FROM zs_climb_decisions WHERE id = ' + IntToStr(Stale), 'unknown:', 40));
  Check('...and it has its date', Scalar('SELECT applied_at IS NOT NULL FROM zs_climb_decisions WHERE id = ' +
    IntToStr(Stale)) = '1');
  Check('an operation sent two hours ago expired, not applied', WaitFor('SELECT result FROM zs_climb_decisions WHERE id = ' +
    IntToStr(OldOp), 'refused: expired: the game server did not take it within an hour', 40));
  Check('a decision of [Climb] as old does not expire', WaitFor('SELECT result FROM zs_climb_decisions WHERE id = ' +
    IntToStr(OldClimb), 'refused: [Climb] is off', 40));
  Check('a change of settings sent two hours ago expired', WaitFor('SELECT result FROM zs_settings_requests WHERE id = ' +
    IntToStr(OldSet), 'refused: expired: the game server did not take it within an hour', 40));
  HasAuto := False;
  for k := 1 to 100 do
  begin
    if FindFirst(Root + PathDelim + 'backup' + PathDelim + '*-auto.zsdb', faAnyFile, SR) = 0 then
    begin
      HasAuto := True;
      FindClose(SR);
      Break;
    end;
    Sleep(100);
  end;
  Check('an automatic backup in mysql-primary', HasAuto);

  EnterCriticalSection(Engine.StateLock);
  try
    Idx := Engine.DB.CreateProfile('Alpha', '', 'HW-Alpha', '1.1.1.1', 1000);
    Engine.DB.Profiles[Idx]^.Kills := 10;
    Engine.DB.Touch(Idx);
    Idx := Engine.DB.CreateProfile('Beta', '', 'HW-Beta', '2.2.2.2', 1000);
    Engine.DB.Touch(Idx);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('two accounts in zs_game_records', WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE server_id = ' +
    IntToStr(SID) + ' AND kind = 2', '2', 30));

  B := Ask('backupnow', '', '');
  Check('a manual backup from the website is done', WaitFor('SELECT LEFT(result, 20) FROM zs_climb_decisions WHERE id = ' +
    IntToStr(B), 'done: backup saved: ', 60));
  Name := Copy(ResultOf(B), 21, MaxInt);
  Check('its file is there: ' + Name, FileExists(Root + PathDelim + 'backup' + PathDelim + Name));

  EnterCriticalSection(Engine.StateLock);
  try
    Idx := Engine.DB.CreateProfile('Gamma', '', 'HW-Gamma', '3.3.3.3', 1000);
    Engine.DB.Touch(Idx);
    P := ProfileOf('Alpha');
    P^.Kills := 99;
    Engine.DB.Touch(Engine.DB.IndexOfId(P^.ID));
    NextId := Engine.DB.Server.NextProfileID;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('three accounts in zs_game_records', WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE server_id = ' +
    IntToStr(SID) + ' AND kind = 2', '3', 30));

  Rs := Ask('restore', '', Name);
  Check('the restore is done', WaitFor('SELECT LEFT(result, 14) FROM zs_climb_decisions WHERE id = ' + IntToStr(Rs),
    'done: restored', 90));
  Ans := ResultOf(Rs);
  Check('done: ' + Ans, Ans = 'done: restored 2 accounts from ' + Name);
  EnterCriticalSection(Engine.StateLock);
  try
    Check('in memory: the later account is gone, the numbers of the backup are back',
      (ProfileOf('Gamma') = nil) and (ProfileOf('Alpha') <> nil) and (ProfileOf('Alpha')^.Kills = 10));
    Check('in memory: the numbers given out stay given out', Engine.DB.Server.NextProfileID >= NextId);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('in SQL: two accounts again', WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE server_id = ' +
    IntToStr(SID) + ' AND kind = 2', '2', 30));

  { an automatic backup becomes due while a restore waits for the backup before it: it starts just before the restore }
  EnterCriticalSection(Engine.StateLock);
  try
    for k := 1 to 1500 do
      Engine.DB.CreateProfile('Extra' + IntToStr(k), '', 'HW-Extra' + IntToStr(k), '4.4.4.4', 1000);
    Engine.WebDecisionId := 900001;
    Ans := Engine.ClimbWebDecision(0, 'restore', 'Admin', Name, '', '');
    Engine.WebDecisionId := 0;
    Engine.DB.Server.LastAutoBackup := Now - 3;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('another restore: ' + Ans, Pos('ok: a backup first', Ans) = 1);
  k := 0;
  repeat
    Sleep(100);
    Inc(k);
    EnterCriticalSection(Engine.StateLock);
    Restored := Engine.DB.LiveProfiles = 2;
    LeaveCriticalSection(Engine.StateLock);
  until Restored or (k > 600);
  Check('... the accounts made after the backup are gone, in SQL as well', Restored and
    WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE server_id = ' + IntToStr(SID) + ' AND kind = 2', '2', 30));
  Check('the automatic backup it met is not taken for one being written ever after',
    not Told('/zs_backups plan', 'being written now') and Told('/zs_backups plan', 'Auto every 1 day(s)'));

  { an empty archive and season 4: the season tools remove it through the SQL queue }
  EnterCriticalSection(Engine.StateLock);
  try
    A := Default(TSeasonArchive);
    A.Id := 3;
    A.StartDate := EncodeDate(2026, 11, 1);
    A.EndDate := EncodeDate(2026, 12, 1);
    SetLength(Engine.DB.Seasons, 1);
    Engine.DB.Seasons[0] := A;
    Engine.DB.TouchSeason(0);
    Engine.DB.Server.SeasonId := 4;
    Engine.DB.Server.NextSeasonId := 5;
    Engine.DB.TouchServer;
    for Idx := 0 to Engine.DB.ProfileCount - 1 do
      if Engine.DB.Profiles[Idx] <> nil then
      begin
        Engine.DB.Profiles[Idx]^.SeasonId := 4;
        Engine.DB.Touch(Idx);
      end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('the archive in zs_game_records', WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE server_id = ' +
    IntToStr(SID) + ' AND kind = 4', '1', 30));
  F := Ask('seasonfix', '', '');
  Check('the seasons fixed', WaitFor('SELECT LEFT(result, 13) FROM zs_climb_decisions WHERE id = ' + IntToStr(F),
    'done: seasons', 60));
  Check('the archive left zs_game_records', WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE server_id = ' +
    IntToStr(SID) + ' AND kind = 4', '0', 30));
  Check('the list of the backups reached zs_server.backups', WaitFor('SELECT backups LIKE ''%"engine": "mysql-primary"%'' ' +
    'AND backups LIKE ''%"op": "season-fix"%'' FROM zs_server WHERE server_id = ' + IntToStr(SID), '1', 40));
  Se := Ask('seasonend', '2', '');
  Check('the end of a season that is not the running one is refused', WaitFor('SELECT result FROM zs_climb_decisions ' +
    'WHERE id = ' + IntToStr(Se), 'refused: season 2 is not the running season (season 1 runs now)', 40));
  Check('the row of another server stays untouched', Scalar('SELECT CONCAT(IFNULL(applied_at, ''-''), ''/'', ' +
    'IFNULL(result, ''-'')) FROM zs_climb_decisions WHERE id = ' + IntToStr(Other)) = '-/-');

  { the tab "Game settings": the keys in zs_server.settings, a change through zs_settings_requests }
  Check('a settings request taken and never answered: unknown, not applied',
    (Scalar('SELECT LEFT(result, 8) FROM zs_settings_requests WHERE id = ' + IntToStr(StaleSet)) = 'unknown:') and
    (Engine.Cfg.HudRefreshSeconds = 3));
  Check('the keys of settings.ini reached zs_server.settings', WaitFor('SELECT settings LIKE ''%"active": true%'' AND ' +
    'settings LIKE ''%"key": "RefreshSeconds", "type": "int", "value": "3", "set": false%'' AND settings NOT LIKE ' +
    '''%Password%'' FROM zs_server WHERE server_id = ' + IntToStr(SID), '1', 30));
  Hash := Scalar('SELECT SUBSTRING(settings, LOCATE(''"hash": "'', settings) + 9, 64) FROM zs_server WHERE server_id = ' +
    IntToStr(SID));
  C.Exec('INSERT INTO zs_settings_requests (server_id, admin, file_hash, payload) VALUES (' + IntToStr(SID) +
    ', ''Admin'', ' + MyStr(StringOfChar('0', 64)) + ', ''HUD.RefreshSeconds=8'')');
  Bad := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  C.Exec('INSERT INTO zs_settings_requests (server_id, admin, file_hash, payload) VALUES (' + IntToStr(SID) +
    ', ''Admin'', ' + MyStr(Hash) + ', ' + MyStr('HUD.RefreshSeconds=9'#10'Messages.ContactText=Napisz: zażółć gęślą jaźń') +
    ')');
  Good := StrToInt64(Scalar('SELECT LAST_INSERT_ID()'));
  Check('a request with an old hash is refused', WaitFor('SELECT LEFT(result, 36) FROM zs_settings_requests WHERE id = ' +
    IntToStr(Bad), 'refused: settings.ini was changed on', 40));
  { a role taken away and commands changed on the website reach the running game too }
  C.Exec('DELETE FROM zs_web_staff WHERE steam_id64 = 76561197960268730');
  C.Exec('UPDATE zs_web_staff SET commands = ''players kick say pm'' WHERE steam_id64 = 76561197960268729');
  Check('... and what changed there since', Staff('S3001:moderator: players kick say pm |', 60));
  Check('a change of two keys is done', WaitFor('SELECT LEFT(result, 47) FROM zs_settings_requests WHERE id = ' +
    IntToStr(Good), 'done: 2 setting(s) changed and loaded (the old ', 40));
  Check('the changes for the history of the website', Scalar('SELECT changes LIKE ''%"HUD.RefreshSeconds": {"old": "3", ' +
    '"old_set": false, "new": "9", "new_set": true}%'' AND changes LIKE ''%"new": "Napisz: zażółć gęślą jaźń"%'' FROM ' +
    'zs_settings_requests WHERE id = ' + IntToStr(Good)) = '1');
  EnterCriticalSection(Engine.StateLock);
  try
    Check('the game uses them at once (not the expired change)', (Engine.Cfg.HudRefreshSeconds = 9) and
      (Pos('Napisz:', Engine.Cfg.ContactText) = 1));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('the new keys reached zs_server.settings', WaitFor('SELECT settings LIKE ''%"value": "Napisz: zażółć gęślą jaźń"%'' ' +
    'AND settings LIKE ''%"key": "RefreshSeconds", "type": "int", "value": "9", "set": true%'' AND settings NOT LIKE ' +
    '''%' + Hash + '%'' FROM zs_server WHERE server_id = ' + IntToStr(SID), '1', 30));
  Check('the old file is in the list of the backups', WaitFor('SELECT backups LIKE ''%"kind": "settings"%'' FROM zs_server ' +
    'WHERE server_id = ' + IntToStr(SID), '1', 30));

  StopEngine;
  StartEngine;
  EnterCriticalSection(Engine.StateLock);
  try
    Profiles := 0;
    for Idx := 0 to Engine.DB.ProfileCount - 1 do
      if Engine.DB.Profiles[Idx] <> nil then
        Inc(Profiles);
    Check('after a restart: the restored accounts from SQL', (Profiles = 2) and (ProfileOf('Gamma') = nil) and
      (ProfileOf('Alpha') <> nil) and (ProfileOf('Alpha')^.Kills = 10));
    Check('after a restart: the numbers given out stay given out', Engine.DB.Server.NextProfileID >= NextId);
    Check('after a restart: season 1 runs, no archive', (Engine.DB.Server.SeasonId = 1) and (Length(Engine.DB.Seasons) = 0));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  { the disk takes no batch when a match ends: the next match begins all the same, and the batch goes later }
  NextMap('dm_one');
  EnterCriticalSection(Engine.StateLock);
  k := StrToInt(Scalar('SELECT last_batch FROM zs_game_stores WHERE server_id = ' + IntToStr(SID)));
  for Idx := k + 1 to k + 200 do
    CreateDir(QueueFile(Idx));
  LeaveCriticalSection(Engine.StateLock);
  NextMap('dm_two');
  EnterCriticalSection(Engine.StateLock);
  Check('a full disk at the end of a match does not stop the next one', Engine.Match.Active and
    (Engine.Match.MapName = 'dm_two'));
  for Idx := k + 1 to k + 200 do
    RemoveDir(QueueFile(Idx));
  LeaveCriticalSection(Engine.StateLock);
  Check('... and the result is saved as soon as there is room', WaitFor('SELECT COUNT(*) FROM zs_game_records WHERE ' +
    'server_id = ' + IntToStr(SID) + ' AND kind = 3 AND payload LIKE ''%dm\_two%''', '1', 30));
  StopEngine;
  C.Free;
  SetCurrentDir(Home);
  DeleteTree(Root);
  WriteLn;
  if Failures = 0 then
    WriteLn('All web operation tests with MySQL passed.')
  else
    WriteLn(Failures, ' web operation test(s) with MySQL FAILED.');
  if Failures > 0 then
    Halt(1);
end.
