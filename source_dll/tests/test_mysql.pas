program test_mysql;

{ The MySQL copy end to end: the engine runs with [MySQL] switched on, and what reaches the
  tables is read back. Needs a MySQL or MariaDB server and a user that may create tables:

    test_mysql <host> <port> <database> <user> <password>

  It works in its own server ids (7777, and 7778 to 7780 after a change of the number) and removes its
  tables at the end. The player-on-map records ([Matrix]) go to zs_player_map_stats: written,
  written again after a game, and a whole pass deletes the rows of records that are gone. A reset of a
  map's statistics from the website (a row of zs_climb_decisions, without [Climb]) is answered, and the
  map's player rows leave with the next pass. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, base64, md5, zs_types, zs_util, zs_db, zs_fields, zs_weapons, zs_engine, zs_shared, zs_matrix, zs_live,
  mysqlwire;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  CurTick: LongInt;
  WebAuthTest: AnsiString;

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

procedure MapAfter(const Name: AnsiString; Style, Limit: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := Style;
  Ev.I[1] := Limit;
  Push(Ev);
end;

procedure Join(Slot: LongInt; const Name, Steam, Hwid, IP: AnsiString; Team: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := Hwid;
  Ev.S4 := IP;
  Ev.I[0] := Team;
  Ev.I[1] := 1;
  Ev.I[2] := 0;
  Push(Ev);
end;

procedure Kill(K, V, Weapon: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeKill);
  Ev.Slot := K;
  Ev.Slot2 := V;
  Ev.I[0] := 5;
  Ev.I[1] := Weapon;
  Ev.I[2] := EF_BULLET or EF_A_ALIVE or EF_A_ONGROUND;
  Ev.I[3] := WEP_MP5;
  Ev.F[0] := 100;
  Ev.F[1] := 100;
  Ev.F[2] := 400;
  Ev.F[3] := 100;
  Push(Ev);
end;

function Conn: TMyConnection;
begin
  Result := TMyConnection.Create;
  Result.Host := ParamStr(1);
  Result.Port := StrToIntDef(ParamStr(2), 3306);
  Result.Database := ParamStr(3);
  Result.User := ParamStr(4);
  Result.Password := ParamStr(5);
end;

function Scalar(C: TMyConnection; const SQL: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  R := C.Query(SQL);
  try
    Result := R.Str(0, 0);
  finally
    R.Free;
  end;
end;

procedure WriteSettings(const Root: AnsiString; ServerId: LongInt; Chat: Boolean = False);
var
  L: TStringList;
begin
  L := TStringList.Create;
  try
    L.Add('[General]');
    L.Add('SourceCodepage = 1250');
    { a player without Steam counts at once }
    L.Add('[Identity]');
    L.Add('SteamAuthWaitSeconds = 0');
    L.Add('[Accounts]');
    L.Add('PasswordIterations = 10000');
    L.Add('AllowPasswordRemoval = 1');
    L.Add('[MySQL]');
    L.Add('Enabled = 1');
    L.Add('Host = ' + ParamStr(1));
    L.Add('Port = ' + ParamStr(2));
    L.Add('Database = ' + ParamStr(3));
    L.Add('User = ' + ParamStr(4));
    L.Add('Password = ' + ParamStr(5));
    L.Add('ServerID = ' + IntToStr(ServerId));
    L.Add('MirrorIntervalSeconds = 5');
    L.Add('FullJson = 1');
    L.Add('SharedProfiles = 1');
    L.Add('SharedRankings = 1');
    L.Add('SharedMaps = 1');
    L.Add('SharedWeapons = 1');
    L.Add('SharedServer = 1');
    if Chat then
      L.Add('WebLiveChat = 1');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
end;

{ The number of the server changes only with a restart (the fights that wait are numbered for it), so a reload alone
  keeps the old one. For the copy the restart is this: the settings are read while the engine already has the new
  number, the thread made with the old one stops and one with the new one starts. }
procedure StartAs(const Root: AnsiString; ServerId: LongInt);
begin
  EnterCriticalSection(Engine.StateLock);
  try
    WriteSettings(Root, ServerId);
    Engine.Cfg.MySQLServerID := ServerId;
    Push(NewEvent(zeReloadConfig));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ An optional PHP CLI exercises the public login against this same mirror. }
procedure TestPlayerCredentials(C: TMyConnection; AccountId: LongInt);
var
  Ev: TZSEvent;
  Start: Int64;
  Filter, Salt, Hash: AnsiString;
  procedure Command(const Text: AnsiString);
  begin
    Ev := NewEvent(zeCommand);
    Ev.Slot := 3;
    Ev.S1 := Text;
    Ev.I[0] := SRC_COMMAND;
    Push(Ev);
  end;
  procedure WebCheck(const Phase: AnsiString);
  begin
    if ParamStr(6) <> '' then
      Check('PHP player login, ' + Phase, ExecuteProcess(ParamStr(6),
        [WebAuthTest, Phase, ParamStr(1), ParamStr(2), ParamStr(3), ParamStr(4), IntToStr(AccountId)]) = 0);
  end;
begin
  Filter := ' FROM zs_player_credentials WHERE server_id=7777 AND profile_id=' + MyInt(AccountId);
  Command('/register GameTest!987 GameTest!987');
  Start := MonoMs;
  repeat
    Sleep(100);
    Salt := Scalar(C, 'SELECT COALESCE(MAX(salt),'''')' + Filter);
  until (Salt <> '') or (MonoMs - Start > 20000);
  if Salt = '' then
  begin
    Check('registered game account reaches the login mirror', False);
    Exit;
  end;
  Hash := BytesToHex(Pbkdf2Sha256('GameTest!987', HexToBytes(Salt), 10000, 32));
  Check('registered game account reaches the login mirror with separate digest',
    Scalar(C, 'SELECT verifier' + Filter) = BytesToHex(DigestToStr(Sha256Str(Hash))));
  WebCheck('registered');
  Sleep(2100);
  Command('/removemypass GameTest!987');
  Start := MonoMs;
  repeat
    Sleep(100);
    Hash := Scalar(C, 'SELECT COUNT(*)' + Filter);
  until (Hash = '0') or (MonoMs - Start > 20000);
  Check('native password removal revokes the web credential', Hash = '0');
  WebCheck('removed');
end;

{ an entry of a ranking whose account (with the other servers' numbers) has this name }
function EntryNamed(E: TZSEngine; const Entries: TRankEntryArray; const Name: AnsiString): Boolean;
var
  k: LongInt;
  Tmp: TPlayerProfile;
  P: PPlayerProfile;
begin
  Result := False;
  Tmp := Default(TPlayerProfile);
  for k := 0 to High(Entries) do
  begin
    P := RankingView(E, Entries[k], Tmp);
    if (P <> nil) and (P^.ActiveName = Name) then
      Exit(True);
  end;
end;

function EntryOf(const Entries: TRankEntryArray; Idx: LongInt): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to High(Entries) do
    if Entries[k].Idx = Idx then
      Exit(True);
end;

{ [Matrix]: the number of the account of a name, -1 when there is none }
function AccountNamed(const Name: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := -1;
  EnterCriticalSection(Engine.StateLock);
  try
    for k := 0 to Engine.DB.ProfileCount - 1 do
      if Engine.DB.Valid(k) and (Engine.DB.Profiles[k]^.ActiveName = Name) then
        Result := Engine.DB.Profiles[k]^.ID;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ the record of an account on a map in memory as 'kills deaths points', '' when there is none }
function RecordText(AccountId: LongInt; const Map: AnsiString): AnsiString;
var
  R: PPlayerMapStats;
begin
  Result := '';
  EnterCriticalSection(Engine.StateLock);
  try
    R := Engine.DB.PM.Find(AccountId, Map);
    if R <> nil then
      Result := Format('%d %d %d', [R^.Kills, R^.Deaths, R^.Points]);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ the same from the row of zs_player_map_stats, '' when there is none }
function RowText(C: TMyConnection; ServerId, AccountId: LongInt; const Map: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  Result := '';
  R := C.Query(Format('SELECT CONCAT(kills, '' '', deaths, '' '', points) FROM zs_player_map_stats WHERE ' +
    'server_id = %d AND account_id = %d AND map_name = %s', [ServerId, AccountId, MyStr(Map)]));
  try
    if R.RowCount > 0 then
      Result := R.Str(0, 0);
  finally
    R.Free;
  end;
end;

{ a start of the server number 7790 on Map, which ends with its shutdown: a line of the chat (when there is one)
  and the live sample in the database once it has Want }
function LiveAfterStart(C: TMyConnection; const Root, Map: AnsiString; Chat: Boolean; const Text, Want: AnsiString): AnsiString;
var
  Ev: TZSEvent;
  T0: Int64;
  Said: Boolean;
begin
  WriteSettings(Root, 7790, Chat);
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  WaitReady;
  MapAfter(Map, GS_CTF, 10);
  Join(1, 'Ola', 'S2009', 'HW9', '9.9.9.9', TEAM_ALPHA);
  T0 := MonoMs;
  Said := Text = '';
  repeat
    Sleep(100);
    Result := Scalar(C, 'SELECT data FROM zs_server_live WHERE server_id = 7790');
    { the first sample of this start is there: the chat of the last one has come back }
    if not Said and (Pos('"map":"' + Map + '"', Result) > 0) and (Pos('"text":', Result) > 0) then
    begin
      Said := True;
      Ev := NewEvent(zeCommand);
      Ev.Slot := 1;
      Ev.I[0] := SRC_SAY;
      Ev.S1 := Text;
      Push(Ev);
    end;
  until ((Pos('"map":"' + Map + '"', Result) > 0) and (Pos(Want, Result) > 0)) or (MonoMs - T0 > 20000);
  Engine.Shutdown;
  Engine.Free;
end;

{ the files in Dir whose name has Part }
function FilesLike(const Dir, Part: AnsiString): LongInt;
var
  SR: TSearchRec;
begin
  Result := 0;
  if FindFirst(Dir + PathDelim + '*' + Part + '*', faAnyFile, SR) = 0 then
  begin
    repeat
      Inc(Result);
    until FindNext(SR) <> 0;
    FindClose(SR);
  end;
end;

var
  Root: AnsiString;
  C: TMyConnection;
  T0: Int64;
  Rows, k, Idx: LongInt;
  Name, Got, Steam, Note: AnsiString;
  Other, Tmp, Sums: TPlayerProfile;
  V: PPlayerProfile;
  LocalPoints, MI, LocalMapKills, Combined, FarPoints: LongInt;
  OtherMap, MapTmp: TMapProfile;
  OtherSrv, SrvTmp: TServerRecords;
  LocalMatches: Int64;
  Order, Entries: TRankEntryArray;
  MapOk, SrvOk, SumOk, RankOk: Boolean;
  HanaKills: LongInt;
  SawFailure, StartedBuild, SawPartial: Boolean;
  ExpectedRows: LongInt = 0;
  BobIdx, ZbIdx, BobPlace, ZbPoints, ZbLocal: LongInt;
  BobLast, ZbLast: Double;
  OldIn, BobIn, ZbIn, AllIn: Boolean;
  { [Matrix] }
  ZbNo, BobNo: LongInt;
  Mem, Row, BobRow: AnsiString;
  QR: TMyResult;
  Act: TZSAction;
begin
  if ParamCount < 4 then
  begin
    WriteLn('Usage: test_mysql <host> <port> <disposable database> <user> [password] [PHP executable]');
    Halt(2);
  end;
  WebAuthTest := ExpandFileName('..' + PathDelim + 'tests' + PathDelim + 'website' + PathDelim + 'native_player_auth.php');
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'mysql_tmp');
  if ParamStr(6) <> '' then
  begin
    if (Pos('zs_test_playerauth_', ParamStr(3)) <> 1) or (ParamStr(1) <> '127.0.0.1') then
      Halt(2);
    Root := Root + '_player_auth';
  end;
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  SetCurrentDir(Root);

  { a table from another layout (no JSON column) and a row of an account that no longer exists }
  C := Conn;
  try
    C.Connect;
    C.Exec('DROP TABLE IF EXISTS zs_players');
    C.Exec('DROP TABLE IF EXISTS zs_maps');
    C.Exec('DROP TABLE IF EXISTS zs_server');
    C.Exec('DROP TABLE IF EXISTS zs_player_map_stats');
    C.Exec('DROP TABLE IF EXISTS zs_climb_decisions');
    C.Exec('CREATE TABLE zs_players (server_id INT NOT NULL, profile_id INT NOT NULL, name VARCHAR(64) NOT NULL, ' +
      'points INT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (server_id, profile_id)) ENGINE=InnoDB');
    C.Exec('INSERT INTO zs_players VALUES (7777, 999, ''Gone'', 1000, ''2020-01-01 00:00:00'')');
    C.Exec('INSERT INTO zs_players VALUES (8888, 1, ''Another server'', 1000, ''2020-01-01 00:00:00'')');
  finally
    C.Free;
  end;

  WriteSettings(Root, 7777);

  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready', WaitReady);
  CurTick := 0;
  MapAfter('ctf_Ash', GS_CTF, 10);
  { a Polish name as the game sends it, in code page 1250: Zbyszek with an l with stroke }
  Name := 'Zbyszek '#$B3#$F3#$BF' ''q'' \x';
  Join(1, Name, 'S2001', 'HW1', '1.1.1.1', TEAM_ALPHA);
  Join(2, 'Bob', 'S2002', 'HW2', '2.2.2.2', TEAM_BRAVO);
  CurTick := 100;
  Kill(1, 2, WEP_AK74);

  { the first run of the copy is a whole one; it comes within MirrorIntervalSeconds }
  C := Conn;
  try
    C.Connect;
    T0 := MonoMs;
    Rows := 0;
    repeat
      Sleep(250);
      try
        Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7777'), 0);
      except
        Rows := 0;
      end;
    until (Rows >= 2) or (MonoMs - T0 > 20000);
    Check('both accounts reached the table', Rows = 2);
    Check('the missing JSON column was added to the old table',
      Scalar(C, 'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND ' +
        'table_name = ''zs_players'' AND column_name = ''data''') = '1');
    Got := Scalar(C, 'SELECT name FROM zs_players WHERE server_id = 7777 AND kills = 1');
    Check('the name arrives as UTF-8', Got = 'Zbyszek '#$C5#$82#$C3#$B3#$C5#$BC' ''q'' \x');
    if Got <> 'Zbyszek '#$C5#$82#$C3#$B3#$C5#$BC' ''q'' \x' then
      WriteLn('       got: ', Got, ' (', Length(Got), ' bytes)');
    Check('the numbers arrive', (Scalar(C, 'SELECT kills FROM zs_players WHERE server_id = 7777 AND kills = 1') = '1') and
      (StrToIntDef(Scalar(C, 'SELECT points FROM zs_players WHERE server_id = 7777 AND kills = 1'), 0) > 1000));
    Check('the complete statistics as JSON', Pos('"kills"', Scalar(C, 'SELECT data FROM zs_players WHERE server_id = 7777 ' +
      'AND kills = 1')) > 0);
    Check('the account that is gone was removed', Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7777 AND ' +
      'profile_id = 999') = '0');
    Check('another server''s rows stay', Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 8888') = '1');
    Check('the map and the server rows', (Scalar(C, 'SELECT name FROM zs_maps WHERE server_id = 7777') = 'ctf_Ash') and
      (Scalar(C, 'SELECT accounts FROM zs_server WHERE server_id = 7777') = '2'));

    Got := Scalar(C, 'SELECT data FROM zs_server_live WHERE server_id=7777');
    Check('the public snapshot contains the current map and both connected names in UTF-8',
      (Pos('"map":"ctf_Ash"', Got) > 0) and (Pos('"name":"Bob"', Got) > 0) and
      (Pos('Zbyszek '#$C5#$82#$C3#$B3#$C5#$BC, Got) > 0));
    Check('the live roster omits connection and authentication identifiers', (Pos('HW1', Got) = 0) and
      (Pos('S2001', Got) = 0) and (Pos('1.1.1.1', Got) = 0));
    EnterCriticalSection(Engine.StateLock);
    try
      Engine.Live[31].Active := True;
      Engine.Live[31].Human := False;
      Engine.Live[31].Name := 'PrivateGhostQA';
      Engine.Live[32].Active := True;
      Engine.Live[32].Human := True;
      Engine.Live[32].PendingKick := True;
      Engine.Live[32].Name := 'PendingRemovalQA';
      Got := Engine.PublicLiveJson;
      Engine.Live[32].PendingKick := False;
      Engine.Live[32].Team := TEAM_SPEC;
      Engine.Live[32].Name := 'AudienceQA';
      Row := Engine.PublicLiveJson;
    finally
      Engine.Live[31] := Default(TLiveSlot);
      Engine.Live[32] := Default(TLiveSlot);
      LeaveCriticalSection(Engine.StateLock);
    end;
    Check('bots and pending kicks are excluded while human spectators are labelled',
      (Pos('PrivateGhostQA', Got) = 0) and (Pos('PendingRemovalQA', Got) = 0) and
      (Pos('"name":"AudienceQA","status":"spectating"', Row) > 0));
    Check('sample expiry uses the database clock and the configured publish interval',
      Scalar(C, 'SELECT ttl_seconds = 15 AND TIMESTAMPDIFF(SECOND,sampled_at,UTC_TIMESTAMP()) BETWEEN 0 AND 15 ' +
      'FROM zs_server_live WHERE server_id=7777') = '1');

    { [Matrix]: the records of both players on ctf_Ash, as memory has them }
    ZbNo := AccountNamed(Name);
    BobNo := AccountNamed('Bob');
    T0 := MonoMs;
    repeat
      Sleep(250);
      Mem := RecordText(ZbNo, 'ctf_Ash');
      try
        Row := RowText(C, 7777, ZbNo, 'ctf_Ash');
        BobRow := RowText(C, 7777, BobNo, 'ctf_Ash');
      except
        Row := '';
        BobRow := '';
      end;
    until ((Mem <> '') and (Row = Mem) and (Pos('1 ', Row) = 1) and (BobRow = RecordText(BobNo, 'ctf_Ash'))) or
      (MonoMs - T0 > 20000);
    WriteLn('       zs_player_map_stats: ', Name, ' "', Row, '", Bob "', BobRow, '" (kills deaths points)');
    Check('the records of every account on every map reach zs_player_map_stats', (Mem <> '') and (Row = Mem) and
      (Pos('1 ', Row) = 1) and (BobRow <> '') and (BobRow = RecordText(BobNo, 'ctf_Ash')) and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = 7777') = '2'));
    { a row of a record that is gone, and a row of another server }
    C.Exec('INSERT INTO zs_player_map_stats (server_id, account_id, map_name, kills, updated_at) VALUES ' +
      '(7777, 999, ''ctf_Gone'', 5, ''2020-01-01 00:00:00''), (8888, 1, ''ctf_Ash'', 3, ''2020-01-01 00:00:00'')');

    { a player who has been on the server for a long time: the time of the last game is only
      written at join and leave, and the next (partial) pass sends the new kill all the same }
    EnterCriticalSection(Engine.StateLock);
    try
      for k := 0 to Engine.DB.ProfileCount - 1 do
        if Engine.DB.Valid(k) then
          Engine.DB.Profiles[k]^.LastPlayedTime := Now - 1 / 24;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    CurTick := 200;
    Kill(1, 2, WEP_AK74);
    T0 := MonoMs;
    repeat
      Sleep(250);
      Got := Scalar(C, 'SELECT MAX(kills) FROM zs_players WHERE server_id = 7777');
    until (Got = '2') or (MonoMs - T0 > 20000);
    Check('a player on the server for long reaches the copy in the next partial pass', Got = '2');
    { [Matrix]: the record played again is written again in a partial pass }
    T0 := MonoMs;
    repeat
      Sleep(250);
      Mem := RecordText(ZbNo, 'ctf_Ash');
      Row := RowText(C, 7777, ZbNo, 'ctf_Ash');
    until ((Pos('2 ', Mem) = 1) and (Row = Mem)) or (MonoMs - T0 > 20000);
    Check('a record played again is written again in the next partial pass', (Pos('2 ', Mem) = 1) and (Row = Mem) and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = 7777 AND account_id = 999') = '1'));

    { Another server of this database (8888) wrote what it shares: the same Steam account with 5
      kills there, a Steam player who never played here, the map ctf_Ash with 7 kills, and its
      server record with the sum of its accounts. Every Shared switch is on here. }
    Steam := Scalar(C, 'SELECT steam_id FROM zs_players WHERE server_id = 7777 AND kills = 2');
    Check('the website receives the same Steam identity without publishing the hardware key',
      (Steam <> '') and (Scalar(C, 'SELECT site_steam FROM zs_players WHERE server_id=7777 AND kills=2') = Steam) and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id=7777 AND site_steam LIKE ''H:%''') = '0'));
    Check('the SteamID and the whole record reach the table', (Steam <> '') and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7777 AND shared_data IS NOT NULL') = '2') and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7777 AND shared_at IS NOT NULL') = '2'));
    Check('the map and the server share their records',
      (Scalar(C, 'SELECT COUNT(*) FROM zs_maps WHERE server_id = 7777 AND shared_data IS NOT NULL') = '1') and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_server WHERE server_id = 7777 AND shared_sum IS NOT NULL') = '1'));
    ClearProfile(Other);
    Other.Kills := 5;
    Other.Deaths := 3;
    Other.Points := 5000;
    C.Exec('UPDATE zs_players SET steam_id = ' + MyStr(Steam) + ', shared_data = ' +
      MyStr(EncodeStringBase64(EncodeProfile(Other))) + ', shared_at = NOW() WHERE server_id = 8888');
    ClearProfile(Other);
    Other.ActiveName := 'Farplayer';
    Other.Kills := 9;
    Other.Points := 1500;
    C.Exec('INSERT INTO zs_players (server_id, profile_id, name, points, updated_at, steam_id, shared_data, shared_at) ' +
      'VALUES (8888, 2, ''Farplayer'', 1500, NOW(), ''S9999'', ' + MyStr(EncodeStringBase64(EncodeProfile(Other))) + ', NOW())');
    ClearMap(OtherMap);
    OtherMap.MapName := 'ctf_Ash';
    OtherMap.Kills := 7;
    OtherMap.ActiveMapPlays := 2;
    C.Exec('INSERT INTO zs_maps (server_id, map_id, name, updated_at, shared_data, shared_at) VALUES (8888, 1, ''ctf_Ash'', NOW(), ' +
      MyStr(EncodeStringBase64(EncodeMap(OtherMap))) + ', NOW())');
    { and a map this server never played }
    OtherMap.MapName := 'ctf_Faraway';
    C.Exec('INSERT INTO zs_maps (server_id, map_id, name, updated_at, shared_data, shared_at) VALUES (8888, 2, ''ctf_Faraway'', ' +
      'NOW(), ' + MyStr(EncodeStringBase64(EncodeMap(OtherMap))) + ', NOW())');
    ClearServer(OtherSrv);
    OtherSrv.TotalMatches := 5;
    OtherSrv.PeakOnlineCount := 99;
    OtherSrv.WeaponGlobal[WepSlot(WEP_AK74)].Picks := 4;
    ClearProfile(Other);
    Other.Kills := 11;
    C.Exec('INSERT INTO zs_server (server_id, updated_at, shared_data, shared_sum, shared_at) VALUES (8888, NOW(), ' +
      MyStr(EncodeStringBase64(EncodeServer(OtherSrv))) + ', ' + MyStr(EncodeStringBase64(EncodeProfile(Other))) + ', NOW())');
    T0 := MonoMs;
    LocalPoints := -1;
    repeat
      Sleep(250);
      Got := '';
      MapOk := False;
      SrvOk := False;
      SumOk := False;
      RankOk := False;
      EnterCriticalSection(Engine.StateLock);
      try
        Idx := -1;
        for k := 0 to Engine.DB.ProfileCount - 1 do
          if Engine.DB.Valid(k) and (Engine.DB.Profiles[k]^.Kills = 2) then
            Idx := k;
        if Idx >= 0 then
        begin
          V := SharedView(Engine, Idx, Tmp, Note);
          Got := IntToStr(V^.Kills) + ' ' + V^.ActiveName;
          if V^.Points = Engine.DB.Profiles[Idx]^.Points then
            LocalPoints := V^.Points;
          { the ranking of every server: 4000 points won there, and the player of the other server }
          Order := RankingOrder(Engine);
          Combined := -1;
          FarPoints := -1;
          for k := 0 to High(Order) do
          begin
            if Order[k].Idx = Idx then
              Combined := Order[k].Points;
            if Order[k].Idx < 0 then
              FarPoints := Order[k].Points;
          end;
          RankOk := (Combined = Engine.DB.Profiles[Idx]^.Points + 4000) and (FarPoints = 1500) and
            (RankingPosition(Engine, Idx) = 1);
        end;
        MI := Engine.DB.FindMap('ctf_Ash', False);
        if MI >= 0 then
        begin
          LocalMapKills := Engine.DB.Maps[MI].Kills;
          MapOk := (SharedMapView(Engine, MI, MapTmp)^.Kills = LocalMapKills + 7) and
            (FindPoolMap(Engine, 'faraway') = 'ctf_faraway') and (PoolMapView(Engine, 'ctf_faraway', MapTmp) <> nil) and
            (MapTmp.Kills = 7);
        end;
        LocalMatches := Engine.DB.Server.TotalMatches;
        SrvOk := (SharedServerView(Engine, True, SrvTmp)^.TotalMatches = LocalMatches + 5) and
          (SrvTmp.PeakOnlineCount = 99) and (SrvTmp.WeaponGlobal[WepSlot(WEP_AK74)].Picks >=
          Engine.DB.Server.WeaponGlobal[WepSlot(WEP_AK74)].Picks + 4);
        SumOk := SharedAccountSums(Engine, True, Sums) and (Sums.Kills = 11);
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    until ((Pos('7 ', Got) = 1) and RankOk and MapOk and SrvOk and SumOk) or (MonoMs - T0 > 20000);
    WriteLn('       shared view: ', Got);
    Check('SharedProfiles adds the kills of the other server', Pos('7 ', Got) = 1);
    Check('and names the number of servers', Pos('[2 servers]', Got) > 0);
    Check('the points of the profile stay this server''s', (LocalPoints > 0) and (LocalPoints < 5000));
    Check('SharedRankings: the points won everywhere, and the player who never played here', RankOk);
    Check('SharedMaps: the same map on the other server is added, and a map never played here is known', MapOk);
    Check('SharedServer: the matches, the peak and the picks of the other server', SrvOk);
    Check('SharedWeapons: the accounts of the other server added up', SumOk);
    { the original record is not touched by the views }
    EnterCriticalSection(Engine.StateLock);
    try
      Check('the views leave this server''s account alone', (Idx >= 0) and (Engine.DB.Profiles[Idx]^.Kills = 2) and
        (Pos('servers', Engine.DB.Profiles[Idx]^.ActiveName) = 0));
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;

    { an account without Steam is the account of its computer, on the other servers as well: the row
      of the same computer adds up, a row of the same name from another computer does not }
    Join(3, 'Hana', '', 'HW3', '3.3.3.3', TEAM_ALPHA);
    CurTick := 300;
    Kill(3, 2, WEP_AK74);
    ClearProfile(Other);
    Other.ActiveName := 'Hana';
    Other.Kills := 4;
    C.Exec('INSERT INTO zs_players (server_id, profile_id, name, points, updated_at, steam_id, shared_data, shared_at) ' +
      'VALUES (8888, 3, ''Hana'', 1000, NOW(), ' + MyStr('H:' + MD5Print(MD5String('HW3'))) + ', ' +
      MyStr(EncodeStringBase64(EncodeProfile(Other))) + ', NOW())');
    Other.Kills := 50;
    C.Exec('INSERT INTO zs_players (server_id, profile_id, name, points, updated_at, steam_id, shared_data, shared_at) ' +
      'VALUES (8888, 4, ''Hana'', 1000, NOW(), ' + MyStr('H:' + MD5Print(MD5String('HW9'))) + ', ' +
      MyStr(EncodeStringBase64(EncodeProfile(Other))) + ', NOW())');
    T0 := MonoMs;
    HanaKills := -1;
    repeat
      Sleep(250);
      EnterCriticalSection(Engine.StateLock);
      try
        for k := 0 to Engine.DB.ProfileCount - 1 do
          if Engine.DB.Valid(k) and (Engine.DB.Profiles[k]^.ActiveHWID = 'HW3') and (Engine.DB.Profiles[k]^.Kills = 1) then
            HanaKills := SharedView(Engine, k, Tmp, Note)^.Kills;
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    until (HanaKills = 5) or (MonoMs - T0 > 20000);
    WriteLn('       Hana (no Steam, computer HW3): ', HanaKills, ' kills in the shared view');
    Check('SharedProfiles: an account without Steam adds the account of the same computer, not of the same name',
      HanaKills = 5);
    TestPlayerCredentials(C, AccountNamed('Hana'));

    { SharedRankings leaves out, as this server's ranking does (InactivityMode = decay), who has
      played on no server for DecayHideAfterDays: an account of this server, and a player of the
      other server only; the lists that go through every account still have them }
    ClearProfile(Other);
    Other.ActiveName := 'Oldfar';
    Other.Kills := 3;
    Other.Points := 1200;
    Other.LastPlayedTime := Now - 100;
    C.Exec('INSERT INTO zs_players (server_id, profile_id, name, points, updated_at, steam_id, shared_data, shared_at) ' +
      'VALUES (8888, 5, ''Oldfar'', 1200, NOW(), ''S9998'', ' + MyStr(EncodeStringBase64(EncodeProfile(Other))) + ', NOW())');
    T0 := MonoMs;
    OldIn := False;
    repeat
      Sleep(250);
      EnterCriticalSection(Engine.StateLock);
      try
        OldIn := EntryNamed(Engine, RankingEntries(Engine), 'Oldfar');
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    until OldIn or (MonoMs - T0 > 20000);
    Check('the player of the other server who stopped playing long ago is known', OldIn);
    BobIdx := -1;
    ZbIdx := -1;
    BobLast := 0;
    ZbLast := 0;
    EnterCriticalSection(Engine.StateLock);
    try
      for k := 0 to Engine.DB.ProfileCount - 1 do
        if Engine.DB.Valid(k) then
        begin
          if Engine.DB.Profiles[k]^.ActiveName = 'Bob' then
            BobIdx := k;
          if Engine.DB.Profiles[k]^.ActiveSteam = Steam then
            ZbIdx := k;
        end;
      if (BobIdx >= 0) and (ZbIdx >= 0) then
      begin
        BobLast := Engine.DB.Profiles[BobIdx]^.LastPlayedTime;
        ZbLast := Engine.DB.Profiles[ZbIdx]^.LastPlayedTime;
        Engine.DB.HideAfterDays := 30;
        Engine.DB.Profiles[BobIdx]^.LastPlayedTime := Now - 100;
        Engine.DB.Profiles[ZbIdx]^.LastPlayedTime := Now - 100;
        Engine.DB.RebuildRanks;
      end;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    { the ranking of every server is built again after a few seconds }
    Sleep(3500);
    BobIn := True;
    ZbIn := True;
    AllIn := False;
    BobPlace := -1;
    ZbPoints := -1;
    ZbLocal := -2;
    EnterCriticalSection(Engine.StateLock);
    try
      if (BobIdx >= 0) and (ZbIdx >= 0) then
      begin
        Order := RankingOrder(Engine);
        BobIn := EntryOf(Order, BobIdx);
        ZbIn := EntryOf(Order, ZbIdx);
        OldIn := EntryNamed(Engine, Order, 'Oldfar');
        Entries := RankingEntries(Engine);
        AllIn := EntryOf(Entries, BobIdx) and EntryOf(Entries, ZbIdx) and EntryNamed(Engine, Entries, 'Oldfar');
        BobPlace := RankingPosition(Engine, BobIdx);
        ZbPoints := RankingPoints(Engine, ZbIdx);
        ZbLocal := Engine.DB.Profiles[ZbIdx]^.Points;
        { back as it was }
        Engine.DB.HideAfterDays := 0;
        Engine.DB.Profiles[BobIdx]^.LastPlayedTime := BobLast;
        Engine.DB.Profiles[ZbIdx]^.LastPlayedTime := ZbLast;
        Engine.DB.RebuildRanks;
      end;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    Check('SharedRankings leaves out who played on no server for too long, here or there',
      not BobIn and not ZbIn and not OldIn and (BobPlace = 0));
    Check('the lists that go through every account still have them', AllIn);
    Check('an account left out keeps the points of every server', ZbPoints = ZbLocal + 4000);

    { an account of an old import whose "SteamID" is longer than the column: the copy goes on
      (strict mode would refuse the whole pass) and the row goes in without it }
    EnterCriticalSection(Engine.StateLock);
    try
      for k := 0 to Engine.DB.ProfileCount - 1 do
        if Engine.DB.Valid(k) and (Engine.DB.Profiles[k]^.ActiveName = 'Bob') then
        begin
          Engine.DB.BeginIdentityChange(k);
          Engine.DB.Profiles[k]^.ActiveSteam := 'S' + StringOfChar('8', 50);
          Engine.DB.EndIdentityChange(k);
          Engine.DB.Touch(k);
        end;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    CurTick := 400;
    Kill(2, 1, WEP_AK74);
    T0 := MonoMs;
    repeat
      Sleep(250);
      Got := Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7777 AND name = ''Bob'' AND kills = 1 AND ' +
        'steam_id IS NULL');
    until (Got = '1') or (MonoMs - T0 > 20000);
    Check('a SteamID longer than its column does not stop the copy', Got = '1');

    { a reload of settings.ini with another number of the server: the console says that it takes a restart, the copy
      stays where it is }
    while Engine.PopAction(Act) do ;
    WriteSettings(Root, 7778);
    Push(NewEvent(zeReloadConfig));
    T0 := MonoMs;
    SawFailure := False;
    repeat
      Sleep(100);
      while Engine.PopAction(Act) do
        if Pos('ServerID, Host, Port or Database changed', Act.Text) > 0 then
          SawFailure := True;
    until SawFailure or (MonoMs - T0 > 20000);
    Sleep(1500);
    Check('a reload with another ServerID: the console asks for a restart, the copy keeps the old number', SawFailure and
      (Engine.Cfg.MySQLServerID = 7777) and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7778') = '0'));

    { a start with other [MySQL] settings moves the copy to them: the thread made with the old ones stops and one with
      the new ones starts }
    StartAs(Root, 7778);
    T0 := MonoMs;
    Rows := 0;
    repeat
      Sleep(250);
      Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7778'), 0);
    until (Rows >= 3) or (MonoMs - T0 > 20000);
    Check('a start with another ServerID moves the copy to it', Rows >= 3);

    { [Matrix]: the records went along; then Bob's records go here (a reset of his statistics), and
      the whole pass of the copy that starts again under 7777 deletes the rows of the records that
      are gone - Bob's and the one inserted by hand - and leaves the other server's row alone }
    T0 := MonoMs;
    repeat
      Sleep(250);
      Row := Scalar(C, 'SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = 7778');
    until (StrToIntDef(Row, 0) >= 3) or (MonoMs - T0 > 20000);
    Check('the records went along to the other ServerID', StrToIntDef(Row, 0) >= 3);
    EnterCriticalSection(Engine.StateLock);
    try
      Engine.DB.PM.RemoveRecordsOf(BobNo);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    Check('Bob had a row before', RowText(C, 7777, BobNo, 'ctf_Ash') <> '');
    StartAs(Root, 7777);
    T0 := MonoMs;
    repeat
      Sleep(250);
      Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = 7777 AND ' +
        '(account_id = 999 OR account_id = ' + IntToStr(BobNo) + ')'), -1);
      Mem := RecordText(ZbNo, 'ctf_Ash');
      Row := RowText(C, 7777, ZbNo, 'ctf_Ash');
    until ((Rows = 0) and (Row = Mem) and (Mem <> '')) or (MonoMs - T0 > 20000);
    WriteLn('       after the whole pass: ', Rows, ' row(s) of records that are gone, ', Name, ' "', Row, '"');
    if Rows <> 0 then
    begin
      { what is left, and what the copy said }
      QR := C.Query('SELECT account_id, map_name, updated_at FROM zs_player_map_stats WHERE server_id = 7777');
      try
        for k := 0 to QR.RowCount - 1 do
          WriteLn('       left: #', QR.Str(k, 0), ' ', QR.Str(k, 1), ' ', QR.Str(k, 2));
      finally
        QR.Free;
      end;
      while Engine.PopAction(Act) do
        if Pos('MySQL', Act.Text) > 0 then
          WriteLn('       console: ', Act.Text);
    end;
    Check('the whole pass deletes the rows of records that are gone, and writes the others', (Rows = 0) and
      (Mem <> '') and (Row = Mem) and (RowText(C, 7777, BobNo, 'ctf_Ash') = ''));
    Check('the rows of another server stay', Scalar(C, 'SELECT kills FROM zs_player_map_stats WHERE server_id = 8888 ' +
      'AND account_id = 1') = '3');
    { the whole pass after the restart of the copy may come within the second of the last pass
      before it: every pass writes a later second, or that pass would keep the rows of that second }
    Check('every pass of the copy writes a later time than the passes before it, also after a restart',
      Scalar(C, 'SELECT (SELECT MIN(updated_at) FROM zs_player_map_stats WHERE server_id = 7777) > ' +
        '(SELECT MAX(updated_at) FROM zs_player_map_stats WHERE server_id = 7778)') = '1');

    { 7.4.0: the website resets the statistics of a map on a server without [Climb]. The library made
      zs_climb_decisions, reads the request and answers it; the player rows of the map leave
      zs_player_map_stats with the next pass (a whole one at once), not within the hour. }
    Check('zs_climb_decisions: made by the library on a server without [Climb]', Scalar(C, 'SELECT COUNT(*) FROM ' +
      'information_schema.tables WHERE table_schema = DATABASE() AND table_name = ''zs_climb_decisions''') = '1');
    Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = 7777 AND ' +
      'map_name = ''ctf_Ash'''), 0);
    WriteLn('       before the website''s reset of ctf_Ash: ', Rows, ' player row(s)');
    Check('ctf_Ash has player rows before the reset', Rows > 0);
    C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES ' +
      '(7777, 0, ''mapreset'', NULL, ''Admin'', ''ctf_Nowhere'', NULL), (7777, 5, ''approve'', NULL, ''Admin'', NULL, NULL)');
    T0 := MonoMs;
    repeat
      Sleep(250);
      Got := Scalar(C, 'SELECT COUNT(*) FROM zs_climb_decisions WHERE server_id = 7777 AND applied_at IS NOT NULL');
    until (Got = '2') or (MonoMs - T0 > 20000);
    Check('a reset of a map without statistics is refused, and so is a decision of [Climb]',
      (Scalar(C, 'SELECT result FROM zs_climb_decisions WHERE server_id = 7777 AND map_name = ''ctf_Nowhere''') =
        'refused: no statistics of map ctf_Nowhere') and
      (Scalar(C, 'SELECT result FROM zs_climb_decisions WHERE server_id = 7777 AND action = ''approve''') =
        'refused: [Climb] is off'));
    C.Exec('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES ' +
      '(7777, 0, ''mapreset'', NULL, ''Admin'', ''ctf_Ash'', NULL)');
    T0 := MonoMs;
    repeat
      Sleep(250);
      Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = 7777 AND ' +
        'map_name = ''ctf_Ash'''), -1);
      Got := Scalar(C, 'SELECT CONCAT(plays, '' '', kills) FROM zs_maps WHERE server_id = 7777 AND name = ''ctf_Ash''');
    until ((Rows = 0) and (Got = '0 0')) or (MonoMs - T0 > 30000);
    WriteLn('       after the website''s reset of ctf_Ash: ', Rows, ' player row(s), plays and kills "', Got, '"');
    { The row first hears "ok: a backup first, ..." and, once the reset ran, the final answer. }
    T0 := MonoMs;
    repeat
      Got := Scalar(C, 'SELECT result FROM zs_climb_decisions WHERE server_id = 7777 AND map_name = ''ctf_Ash''');
      if Pos('done:', Got) = 1 then Break;
      Sleep(250);
    until MonoMs - T0 > 20000;
    Check('the website''s reset of a map is answered: ' + Got, Got = 'done: statistics of map ctf_Ash were reset');
    Got := Scalar(C, 'SELECT CONCAT(plays, '' '', kills) FROM zs_maps WHERE server_id = 7777 AND name = ''ctf_Ash''');
    Check('the reset map has no player rows and zeroed numbers after the next pass, not within the hour',
      (Rows = 0) and (Got = '0 0'));
    Check('a backup was made before the reset', FilesLike(Root + PathDelim + 'nickreg' + PathDelim + 'backup',
      'before-reset') = 1);
    Check('the rows of another server stay after the reset', Scalar(C, 'SELECT kills FROM zs_player_map_stats ' +
      'WHERE server_id = 8888 AND account_id = 1') = '3');
    { An account that has been offline since yesterday can lose its place in today's game. }
    EnterCriticalSection(Engine.StateLock);
    try
      Idx := Engine.DB.CreateProfile('OfflineLeader', '', '', '', 80000);
      Engine.DB.Profiles[Idx]^.LastPlayedTime := Now - 1;
      Engine.DB.RefreshRanks(Idx);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    StartAs(Root, 7779);
    T0 := MonoMs;
    repeat
      Sleep(200);
      Got := Scalar(C, 'SELECT rank_pos FROM zs_players WHERE server_id=7779 AND name=''OfflineLeader''');
    until (Got = '1') or (MonoMs - T0 > 20000);
    Check('the offline leader starts at rank one', Got = '1');
    C.Exec('CREATE TRIGGER qa_interrupt_mirror BEFORE UPDATE ON zs_server FOR EACH ROW ' +
      'SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT=''qa interrupted mirror''');
    try
      EnterCriticalSection(Engine.StateLock);
      try
        Engine.DB.Profiles[BobIdx]^.Points := 90000;
        Engine.DB.RefreshRanks(BobIdx);
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
      T0 := MonoMs;
      SawFailure := False;
      repeat
        Sleep(200);
        while Engine.PopAction(Act) do
          if Pos('qa interrupted mirror', Act.Text) > 0 then
            SawFailure := True;
      until SawFailure or (MonoMs - T0 > 20000);
      Check('a refused mirror transaction is reported', SawFailure);
      Check('a rejected pass publishes no partial player changes',
        Scalar(C, 'SELECT points FROM zs_players WHERE server_id=7779 AND name=''Bob''') <> '90000');
    finally
      C.Exec('DROP TRIGGER qa_interrupt_mirror');
    end;
    T0 := MonoMs;
    repeat
      Sleep(200);
      Got := Scalar(C, 'SELECT CONCAT(rank_pos,''/'',JSON_EXTRACT(data,''$.rank'')) FROM zs_players ' +
        'WHERE server_id=7779 AND name=''OfflineLeader''');
    until (Got = '2/2') or (MonoMs - T0 > 25000);
    Check('the retry publishes the displaced offline rank in both SQL and public JSON', Got = '2/2');

    EnterCriticalSection(Engine.StateLock);
    try
      Engine.DB.Profiles[BobIdx]^.Points := 1000;
      Engine.DB.RefreshRanks(BobIdx);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    T0 := MonoMs;
    repeat
      Sleep(200);
      Got := Scalar(C, 'SELECT CONCAT(rank_pos,''/'',JSON_EXTRACT(data,''$.rank'')) FROM zs_players ' +
        'WHERE server_id=7779 AND name=''OfflineLeader''');
    until (Got = '1/1') or (MonoMs - T0 > 15000);
    Check('an ordinary incremental pass promotes the offline player again', (Got = '1/1') and
      (Scalar(C, 'SELECT points FROM zs_players WHERE server_id=7779 AND name=''Bob''') = '1000'));
    EnterCriticalSection(Engine.StateLock);
    try
      Engine.DB.Profiles[Idx]^.Assist := 77;
      Engine.DB.Profiles[Idx]^.Email := 'private-mirror-test@example.invalid';
      Engine.DB.BeginIdentityChange(Idx);
      Engine.DB.Profiles[Idx]^.ActiveSteam := 'S98760';
      Engine.DB.EndIdentityChange(Idx);
      Engine.DB.Touch(Idx);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    T0 := MonoMs;
    repeat
      Sleep(200);
      Got := Scalar(C, 'SELECT assists FROM zs_players WHERE server_id=7779 AND name=''OfflineLeader''');
    until (Got = '77') or (MonoMs - T0 > 15000);
    Check('an offline edit reaches SQL without a change of rank or last-played time', Got = '77');

    Got := DecodeStringBase64(Scalar(C, 'SELECT shared_data FROM zs_players WHERE server_id=7779 AND name=''OfflineLeader'''));
    Check('the stored shared record contains updated stats and omits the private email',
      DecodeProfile(Got, Tmp) and (Tmp.Assist = 77) and (Tmp.Email = '') and
      (Pos('private-mirror-test@example.invalid', Got) = 0));

    { A real full copy spans several engine turns. Remove an account after a slice and observe
      that only the complete replacement generation becomes visible to SQL readers. }
    EnterCriticalSection(Engine.StateLock);
    try
      for k := 1 to 512 do
        Engine.DB.CreateProfile('Load' + IntToStr(k), '', '', '', 1000);
      Engine.PerfMirrorSlices := 0;
      Engine.PerfMirrorMaxMicros := 0;
      StartAs(Root, 7780);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    T0 := MonoMs;
    repeat
      Sleep(5);
      EnterCriticalSection(Engine.StateLock);
      try
        StartedBuild := (Engine.Cfg.MySQLServerID = 7780) and (Engine.PerfMirrorSlices > 0);
        if StartedBuild then
        begin
          Engine.DB.DeleteProfile(Idx);
          ExpectedRows := Engine.DB.LiveProfiles;
        end;
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    until StartedBuild or (MonoMs - T0 > 15000);
    Check('engine state can change between full snapshot slices', StartedBuild);
    SawPartial := False;
    T0 := MonoMs;
    repeat
      Sleep(40);
      Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id=7780'), 0);
      if (Rows <> 0) and (Rows <> ExpectedRows) then SawPartial := True;
    until ((ExpectedRows > 0) and (Rows = ExpectedRows)) or (MonoMs - T0 > 60000);
    Check('the full copy contains all surviving accounts and readers see no partial set',
      (Rows = ExpectedRows) and not SawPartial and
      (Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id=7780 AND name=''OfflineLeader''') = '0'));
    EnterCriticalSection(Engine.StateLock);
    try
      WriteLn('       full mirror, ', Rows, ' accounts: ', Engine.PerfMirrorSlices, ' engine slices, max ',
        Engine.PerfMirrorMaxMicros, ' us including final serialization/submission');
      Check('a large mirror yields the engine between slices', Engine.PerfMirrorSlices > 2);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
  finally
    C.Free;
  end;

  Engine.Shutdown;
  Engine.Free;

  C := Conn;
  try
    C.Connect;
    { [MySQL] WebLiveChat: the chat in the last sample of the server goes on after a start }
    Mem := Format('{"n":41,"t":%d,"name":"Ela","text":"gg \u003C3"}', [UnixNow - 60]);
    C.Exec('REPLACE INTO zs_server_live (server_id, sampled_at, ttl_seconds, data) VALUES (7790, UTC_TIMESTAMP(), 12, ' +
      MyStr('{"map":"ctf_Before","players":[],"chat":[' + Mem + ']}') + '), (8888, UTC_TIMESTAMP(), 12, ' +
      MyStr('{"map":"ctf_Far","players":[],"chat":[' + StringReplace(Mem, 'Ela', 'Far', []) + ']}') + ')');
    Got := LiveAfterStart(C, Root, 'ctf_First', True, 'hello', '"text":"hello"');
    Check('the live chat goes on after a start, a new line with the next number', (Pos('"chat":[' + Mem + ',{"n":42,', Got) > 0) and
      (Pos('"name":"Ola","text":"hello"}]}', Got) > 0));
    Row := LiveAfterStart(C, Root, 'ctf_Second', True, '', '"text":"hello"');
    Check('... and once more, as this library wrote it itself', (Got <> '') and
      (Copy(Row, Pos('"chat":', Row), MaxInt) = Copy(Got, Pos('"chat":', Got), MaxInt)));
    Row := LiveAfterStart(C, Root, 'ctf_Third', False, '', '"players":[{');
    Check('no chat comes back with WebLiveChat = 0', (Pos('"map":"ctf_Third"', Row) > 0) and (Pos('"chat"', Row) = 0));
    WriteLn('       ', Got);

    C.Exec('DROP TABLE IF EXISTS zs_players');
    C.Exec('DROP TABLE IF EXISTS zs_maps');
    C.Exec('DROP TABLE IF EXISTS zs_server');
    C.Exec('DROP TABLE IF EXISTS zs_player_map_stats');
    C.Exec('DROP TABLE IF EXISTS zs_climb_decisions');
  finally
    C.Free;
  end;
  WriteLn;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  if Failures > 0 then
    Halt(1);
end.
