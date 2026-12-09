program test_maplists_mysql;

{ [MapVote] ListCommands end to end (7.5.0): the mirror thread reads the public map lists of the
  website (zs_web_lists, zs_web_list_items, zs_web_members) of its server, the engine answers !lists
  and !list from them and the server's JSON says the game knows them (map_lists). Private, hidden and
  other servers' lists stay out; the order is the website's (popular first, the maps as added). A
  missing table is said once and the lists are tried again after /zs_reload. Needs a MySQL or
  MariaDB server and a test database whose user may create tables:

    test_maplists_mysql <host> <port> <database> <user> <password>

  It drops and makes the three tables of the website's lists in that database, so give it a database
  of its own. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_engine, zs_mysql, mysqlwire;

const
  SID = 7791;
  TABLES: array[0..2] of AnsiString = ('zs_web_list_items', 'zs_web_lists', 'zs_web_members');

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  C: TMyConnection;
  Said: TStringList;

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

{ what the engine said since the last call: the console lines of slot 1 and the server lines }
procedure Collect;
var
  A: TZSAction;
begin
  while Engine.PopAction(A) do
    if ((A.Kind = ACT_CONSOLE) and (A.Slot = 1)) or (A.Kind = ACT_WRITELN) then
      Said.Add(A.Text);
end;

procedure Settle;
var
  T0: QWord;
begin
  T0 := GetTickCount64;
  while (Engine.Processed < Pushed) and (GetTickCount64 - T0 < 10000) do
    Sleep(5);
  Sleep(50);
  Collect;
end;

procedure Push(Ev: TZSEvent);
begin
  Engine.PushEvent(Ev);
  Inc(Pushed);
end;

procedure Chat(const Text: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := 1;
  Ev.S1 := Text;
  Ev.I[0] := SRC_CHAT;
  Push(Ev);
end;

procedure Console(const Text: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := 0;
  Ev.S1 := Text;
  Ev.I[0] := SRC_CONSOLE;
  Ev.I[1] := 1;
  Push(Ev);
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

function ListsState: LongInt;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.WebListsState;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ the lists as the engine has them: "id:title:author:pins:map,map|..." }
function ListsText: AnsiString;
var
  k, j: LongInt;
begin
  Result := '';
  EnterCriticalSection(Engine.StateLock);
  try
    for k := 0 to High(Engine.WebLists) do
    begin
      if k > 0 then
        Result := Result + '|';
      with Engine.WebLists[k] do
      begin
        Result := Result + IntToStr(Id) + ':' + Title + ':' + Author + ':' + IntToStr(Pins) + ':';
        for j := 0 to High(Maps) do
        begin
          if j > 0 then
            Result := Result + ',';
          Result := Result + Maps[j];
        end;
      end;
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ waits until the engine's lists are in State and read as Want ('' = any), the mirror writing every 5 s }
function WaitLists(State: LongInt; const Want: AnsiString; Seconds: LongInt): Boolean;
var
  T0: QWord;
begin
  T0 := GetTickCount64;
  repeat
    Collect;
    if (ListsState = State) and ((Want = '') or (ListsText = Want)) then
      Exit(True);
    Sleep(200);
  until GetTickCount64 - T0 > QWord(Seconds) * 1000;
  Result := False;
  WriteLn('       lists: state ', ListsState, ', ', ListsText);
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

{ the fingerprint of the lists as the game reads it (MapListsPrintSQL), its first four parts (the count and the
  sums, all of it before 7.5.0) or all five (which lists as well) }
function ListsPrint(Parts: LongInt): AnsiString;
var
  R: TMyResult;
  k: LongInt;
begin
  R := C.Query(MapListsPrintSQL(SID));
  try
    Result := '';
    for k := 0 to Parts - 1 do
      Result := Result + R.Str(0, k) + '/';
  finally
    R.Free;
  end;
end;

procedure DropTables;
var
  k: LongInt;
begin
  for k := 0 to High(TABLES) do
    C.Exec('DROP TABLE IF EXISTS ' + TABLES[k]);
end;

{ the tables as the website's community.sql makes them }
procedure MakeTables;
begin
  C.Exec('CREATE TABLE zs_web_members (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, owner BINARY(32) NOT NULL, ' +
    'display VARCHAR(64) NOT NULL DEFAULT '''', UNIQUE KEY (owner)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  C.Exec('CREATE TABLE zs_web_lists (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, owner BINARY(32) NOT NULL, ' +
    'server_id INT NOT NULL, title VARCHAR(60) NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '''', ' +
    'visibility ENUM(''private'',''public'') NOT NULL DEFAULT ''private'', state ENUM(''ok'',''hidden'') NOT NULL DEFAULT ''ok'', ' +
    'items SMALLINT UNSIGNED NOT NULL DEFAULT 0, pins INT UNSIGNED NOT NULL DEFAULT 0, created INT UNSIGNED NOT NULL, ' +
    'updated INT UNSIGNED NOT NULL, KEY by_server (server_id,visibility,state,updated)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  C.Exec('CREATE TABLE zs_web_list_items (list_id INT UNSIGNED NOT NULL, target VARBINARY(320) NOT NULL, ' +
    'name VARCHAR(120) NOT NULL, created INT UNSIGNED NOT NULL, PRIMARY KEY (list_id,target), KEY by_time (list_id,created)) ' +
    'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
end;

procedure AddList(Id, Server: LongInt; const Owner, Title, Vis, State: AnsiString; Pins, Updated: LongInt;
  const Maps: array of AnsiString);
var
  k: LongInt;
begin
  C.Exec(Format('INSERT INTO zs_web_lists (id, owner, server_id, title, visibility, state, items, pins, created, updated) ' +
    'VALUES (%d, UNHEX(SHA2(''%s'', 256)), %d, ''%s'', ''%s'', ''%s'', %d, %d, 1000, %d)',
    [Id, Owner, Server, Title, Vis, State, Length(Maps), Pins, Updated]));
  for k := 0 to High(Maps) do
    C.Exec(Format('INSERT INTO zs_web_list_items (list_id, target, name, created) VALUES (%d, LOWER(''%s''), ''%s'', %d)',
      [Id, Maps[k], Maps[k], 2000 + k]));
end;

var
  Root, Sums, Print: AnsiString;
  L: TStringList;
  k: LongInt;
begin
  if ParamCount < 5 then
  begin
    WriteLn('test_maplists_mysql <host> <port> <database> <user> <password>');
    Halt(2);
  end;
  C := TMyConnection.Create;
  C.Host := ParamStr(1);
  C.Port := StrToIntDef(ParamStr(2), 3306);
  C.Database := ParamStr(3);
  C.User := ParamStr(4);
  C.Password := ParamStr(5);
  C.Connect;
  C.Exec('SET NAMES utf8mb4');
  DropTables;
  MakeTables;
  C.Exec('INSERT INTO zs_web_members (owner, display) VALUES (UNHEX(SHA2(''ann'', 256)), ''Ann''), ' +
    '(UNHEX(SHA2(''bo'', 256)), ''B' + #$C3#$B3 + ''')');
  { the maps are added in the order of the array (created goes up): b_map before a_map shows the order is
    the one of created, not of the names }
  AddList(21, SID, 'ann', 'Jumps', 'public', 'ok', 2, 5000, ['b_map', 'a_map', 'c_map']);
  AddList(22, SID, 'bo', 'Z' + #$C3#$B3 + 'lw', 'public', 'ok', 7, 5001, ['x_map']);
  AddList(23, SID, 'ann', 'Mine only', 'private', 'ok', 9, 5002, ['a_map']);
  AddList(24, SID, 'ann', 'Hidden one', 'public', 'hidden', 9, 5003, ['a_map']);
  AddList(25, SID + 1, 'ann', 'Other server', 'public', 'ok', 9, 5004, ['a_map']);
  AddList(26, SID, 'nobody', 'No member', 'public', 'ok', 0, 5005, []);
  { 7.5.0: hidden, with the pins, the maps and the time of list 22: their swap leaves the sums as they were }
  AddList(27, SID, 'bo', 'Swap', 'public', 'hidden', 7, 5001, ['y_map']);

  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'maplists_mysql_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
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
    L.Add('FullJson = 1');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);
  Said := TStringList.Create;

  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready', WaitReady and not Engine.IsReadOnly);
  Check('the public lists of the server, popular first, the maps as added, the authors in the codepage',
    WaitLists(1, '22:Z' + #$F3 + 'lw:B' + #$F3 + ':7:x_map|21:Jumps:Ann:2:b_map,a_map,c_map|26:No member::0:', 40));
  Check('zs_server.data: the game answers !list (map_lists)',
    WaitFor('SELECT JSON_EXTRACT(data, ''$.map_lists'') FROM zs_server WHERE server_id = ' + IntToStr(SID), 'true', 30));

  { a change on the website and /zs_reload: read again at once }
  C.Exec('UPDATE zs_web_lists SET title = ''Jumps 2'', updated = 6000 WHERE id = 21');
  C.Exec('UPDATE zs_web_lists SET visibility = ''private'', updated = 6001 WHERE id = 26');
  Console('/zs_reload');
  Settle;
  Check('/zs_reload: the lists are read again (a title changed, a list went private)',
    WaitLists(1, '22:Z' + #$F3 + 'lw:B' + #$F3 + ':7:x_map|21:Jumps 2:Ann:2:b_map,a_map,c_map', 30));

  { 7.5.0: the moderation hides one list and restores another (it does not touch updated): the count and the
    sums stay as they were, the fingerprint changes all the same, so the next read (every 5 minutes) takes the
    lists again; /zs_reload then shows the swap }
  Sums := ListsPrint(4);
  Print := ListsPrint(5);
  C.Exec('UPDATE zs_web_lists SET state = ''hidden'' WHERE id = 22');
  C.Exec('UPDATE zs_web_lists SET state = ''ok'' WHERE id = 27');
  Check('a swap of two lists: the count and the sums as they were', ListsPrint(4) = Sums);
  Check('a swap of two lists: another fingerprint', ListsPrint(5) <> Print);
  Console('/zs_reload');
  Settle;
  Check('a swap of two lists: read as swapped',
    WaitLists(1, '27:Swap:B' + #$F3 + ':7:y_map|21:Jumps 2:Ann:2:b_map,a_map,c_map', 30));
  C.Exec('UPDATE zs_web_lists SET state = ''hidden'' WHERE id = 27');
  C.Exec('UPDATE zs_web_lists SET state = ''ok'' WHERE id = 22');
  Check('swapped back: the fingerprint as before', ListsPrint(5) = Print);
  Console('/zs_reload');
  Settle;
  Check('swapped back: read as before',
    WaitLists(1, '22:Z' + #$F3 + 'lw:B' + #$F3 + ':7:x_map|21:Jumps 2:Ann:2:b_map,a_map,c_map', 30));

  { no table: said once, nothing for the commands, read again after /zs_reload }
  C.Exec('DROP TABLE zs_web_list_items');
  Console('/zs_reload');
  Settle;
  Said.Clear;
  Check('a missing table: the lists cannot be read', WaitLists(2, '', 30));
  Sleep(12000);
  Collect;
  for k := Said.Count - 1 downto 0 do
    if Pos('map lists of the website cannot be read', Said[k]) = 0 then
      Said.Delete(k);
  Check('the missing table is said once, not every pass', Said.Count = 1);
  Check('zs_server.data: map_lists false while the lists cannot be read',
    WaitFor('SELECT JSON_EXTRACT(data, ''$.map_lists'') FROM zs_server WHERE server_id = ' + IntToStr(SID), 'false', 30));
  C.Exec('CREATE TABLE zs_web_list_items (list_id INT UNSIGNED NOT NULL, target VARBINARY(320) NOT NULL, ' +
    'name VARCHAR(120) NOT NULL, created INT UNSIGNED NOT NULL, PRIMARY KEY (list_id,target), KEY by_time (list_id,created)) ' +
    'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  C.Exec('INSERT INTO zs_web_list_items (list_id, target, name, created) VALUES (21, ''d_map'', ''d_map'', 1)');
  Console('/zs_reload');
  Settle;
  Check('the table back and /zs_reload: read again',
    WaitLists(1, '22:Z' + #$F3 + 'lw:B' + #$F3 + ':7:|21:Jumps 2:Ann:2:d_map', 30));

  Engine.Free;
  DropTables;
  C.Exec('DELETE FROM zs_server WHERE server_id = ' + IntToStr(SID));
  C.Free;
  Said.Free;
  SetCurrentDir(ExtractFileDir(ExtractFileDir(Root)));
  DeleteTree(Root);
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Failures);
end.
