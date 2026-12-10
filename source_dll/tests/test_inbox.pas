program test_inbox;

{ 7.6.0: the private messages of the website told in the game (zs_inbox; zs_mysql: ReadInbox, InboxTick,
  InboxCommand) and the line about the website at a join.

    test_inbox                                                   the texts and the settings
    test_inbox <host> <port> <disposable database> <user> [password]
                                                                 and end to end: the engine with [MySQL] reads the
                                                                 messages of members from tables shaped as the
                                                                 website's (tools/community.sql) and tells them

  End to end it works in server ids 7790 and 7791 and removes its tables at the end. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_config, zs_setedit, zs_inbox, zs_engine, zs_live, mysqlwire;

const
  URL = 'https://stats.example.com';
  SITE_LINE = 'Statistics, records, replays and messages: https://stats.example.com';

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  CurTick: LongInt;
  Console: TStringList;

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

function Names(const A, B, C: AnsiString): TInboxNames;
begin
  Result[0] := A;
  Result[1] := B;
  Result[2] := C;
end;

function Lines1(const L: TInboxLines; const Want: AnsiString): Boolean;
begin
  Result := (Length(L) = 1) and (L[0] = Want);
  if not Result and (Length(L) > 0) then
    WriteLn('       got: ', L[0], ' (', Length(L), ' lines)');
end;

function Within(const L: TInboxLines): Boolean;
var
  k: LongInt;
begin
  Result := Length(L) > 0;
  for k := 0 to High(L) do
    if (Length(L[k]) > INBOX_LINE) or (L[k] = '') then
      Exit(False);
end;

procedure TestTexts;
var
  L: TInboxLines;
  Long, LongUrl, Text, Back: AnsiString;
  N: TInboxNames;
  k: LongInt;
begin
  Check('a name loses control characters and the spaces around it', InboxName('  Al'#9'ice'#10' ') = 'Alice');
  Check('a name is cut at 24 characters', InboxName(StringOfChar('x', 30)) = StringOfChar('x', 24));
  Check('a name of nothing is ?', InboxName(#1#2'  ') = '?');
  N := Names('Dora', 'Bob', 'Carl');
  Check('one name', InboxNamesText(N, 1, 1) = 'Dora');
  Check('two names', InboxNamesText(N, 2, 2) = 'Dora and Bob');
  Check('three names', InboxNamesText(N, 3, 3) = 'Dora, Bob and Carl');
  Check('three of four senders', InboxNamesText(N, 3, 4) = 'Dora, Bob, Carl and 1 other');
  Check('three of five senders', InboxNamesText(N, 3, 5) = 'Dora, Bob, Carl and 2 others');
  Check('one of three senders', InboxNamesText(N, 1, 3) = 'Dora and 2 others');
  Check('the names there are', InboxNamesText(Names('Dora', '', ''), 3, 1) = 'Dora');
  Check('no names', InboxNamesText(Names('', '', ''), 3, 0) = '');
  N := InboxUnpackNames(InboxPackNames(Names('Dora', 'Bob', '')));
  Check('names kept in one string come back', (N[0] = 'Dora') and (N[1] = 'Bob') and (N[2] = ''));
  N := InboxUnpackNames('');
  Check('no names kept', (N[0] = '') and (N[1] = '') and (N[2] = ''));

  Check('the list in one line', Lines1(InboxListLines(3, Names('Dora', 'Bob', ''), 2, URL),
    'You have 3 new messages on the website from Dora and Bob. Read them: ' + URL));
  Check('one message without an address', Lines1(InboxListLines(1, Names('Bob', '', ''), 1, ''),
    'You have 1 new message on the website from Bob. Read it on the website.'));
  Check('a message of nobody named', Lines1(InboxListLines(2, Names('', '', ''), 0, URL),
    'You have 2 new messages on the website. Read them: ' + URL));
  Long := StringOfChar('W', INBOX_NAME_LEN);
  LongUrl := 'https://' + StringOfChar('a', 72);
  L := InboxListLines(999, Names(Long, Long, Long), 999, LongUrl);
  Check('long names: lines within ' + IntToStr(INBOX_LINE), Within(L));
  Check('long names: as many names as fit, the address on a line of its own', (Length(L) = 2) and
    (L[0] = 'You have 999 new messages on the website from ' + Long + ' and 998 others.') and
    (L[1] = 'Read them: ' + LongUrl));
  L := InboxListLines(5, Names('Alice', Long, 'Bob'), 3, LongUrl);
  Check('two names that fit', Within(L) and (L[0] = 'You have 5 new messages on the website from Alice, ' + Long +
    ' and Bob.'));
  Check('a newer message', Lines1(InboxNewLines(4, 'Dora', URL),
    'New message on the website from Dora (4 unread). Read it: ' + URL));
  Check('a newer message, the only one, without an address', Lines1(InboxNewLines(1, 'Bob', ''),
    'New message on the website from Bob. Read it on the website.'));
  Check('a newer message with long words stays within the lines', Within(InboxNewLines(99999, Long, LongUrl)));
  Check('nothing new', InboxNoneText = 'No new messages on the website.');
  Check('a profile the website does not know', Lines1(InboxNoLinkLines(URL),
    'The website does not know this profile yet. Sign in there once: ' + URL));
  Check('the tables cannot be read', Lines1(InboxFailLines(''), 'This server cannot read the messages of the website.'));
  Check('off on this server', Lines1(InboxOffLines(URL),
    'This server does not check the messages of the website. Read them on ' + URL));
  Check('every answer within the lines', Within(InboxNoLinkLines(LongUrl)) and Within(InboxFailLines(LongUrl)) and
    Within(InboxOffLines(LongUrl)) and (Length(InboxDownText) <= INBOX_LINE));

  Check('the line about the website', Lines1(SiteWelcomeLines(True, 'Statistics, records, replays and messages: {url}',
    URL), SITE_LINE));
  Check('the line about the website, off', Length(SiteWelcomeLines(False, 'See {url}', URL)) = 0);
  Check('the line about the website, empty text', Length(SiteWelcomeLines(True, '   ', URL)) = 0);
  Check('the line about the website, an address without an address', Length(SiteWelcomeLines(True, 'See {URL}', '')) = 0);
  Check('the line about the website, every {url} in any case', Lines1(SiteWelcomeLines(True, 'See {URL} or {url}!', 'u'),
    'See u or u!'));
  Check('the line about the website, a text without an address', Lines1(SiteWelcomeLines(True, 'Visit us', ''), 'Visit us'));
  Text := '';
  for k := 1 to 15 do
    Text := Text + 'word' + IntToStr(k) + ' ';
  Text := Text + 'and the address: {url}';
  L := SiteWelcomeLines(True, Text, LongUrl);
  Back := '';
  for k := 0 to High(L) do
    Back := Back + L[k] + ' ';
  Check('a long line about the website is broken at spaces', (Length(L) = 2) and Within(L) and
    (Trim(Back) = StringReplace(Trim(Text), '{url}', LongUrl, [])));
  L := SiteWelcomeLines(True, StringOfChar('z', 150), '');
  Check('a word longer than a line is cut', (Length(L) = 2) and (Length(L[0]) = INBOX_LINE) and Within(L));
end;

procedure TestSettings;
var
  C: TZSConfig;
  W: TStringList;
  Path, Norm, Why: AnsiString;
  F: TStringList;
  k: LongInt;
begin
  SetConfigDefaults(C);
  Check('defaults: no address, the line and the notices on', (C.WebsiteUrl = '') and C.SiteWelcome and C.MessageNotices and
    (C.SiteWelcomeText = 'Statistics, records, replays and messages: {url}'));
  Path := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'inbox_settings.ini');
  F := TStringList.Create;
  W := TStringList.Create;
  try
    F.Add('[Messages]');
    F.Add('WebsiteUrl =   https://stats.example.com/' + StringOfChar('p', 100) + '   ');
    F.Add('SiteWelcome = 0');
    F.Add('SiteWelcomeText = ' + StringOfChar('t', 200));
    F.Add('MessageNotices = 0');
    F.SaveToFile(Path);
    SetConfigDefaults(C);
    Check('the file is read', LoadConfigFile(Path, C, W));
    Check('the address is cut at 80 characters', C.WebsiteUrl = Copy('https://stats.example.com/' + StringOfChar('p', 100), 1, 80));
    Check('the text is cut at 150 characters', C.SiteWelcomeText = StringOfChar('t', 150));
    Check('the switches are read', not C.SiteWelcome and not C.MessageNotices);
    Check('no warnings', W.Count = 0);
  finally
    F.Free;
    W.Free;
    DeleteFile(Path);
  end;
  SetConfigDefaults(C);
  k := SettingIndex('Messages', 'WebsiteUrl');
  Check('the panel may change the four keys', (k >= 0) and (SettingIndex('Messages', 'SiteWelcome') >= 0) and
    (SettingIndex('messages', 'sitewelcometext') >= 0) and (SettingIndex('Messages', 'MessageNotices') >= 0));
  Check('the panel reads the defaults', (SettingValue(C, k) = '') and
    (SettingValue(C, SettingIndex('Messages', 'SiteWelcome')) = '1') and
    (SettingValue(C, SettingIndex('Messages', 'MessageNotices')) = '1') and
    (SettingValue(C, SettingIndex('Messages', 'SiteWelcomeText')) = C.SiteWelcomeText));
  Check('the panel takes an address of 80 characters', SettingValid(k, StringOfChar('a', 80), Norm, Why));
  Check('the panel refuses a longer one', not SettingValid(k, StringOfChar('a', 81), Norm, Why));
  Check('the panel refuses a line break', not SettingValid(SettingIndex('Messages', 'SiteWelcomeText'), 'a'#10'b', Norm, Why));
end;

{ ---------------- end to end ---------------- }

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
    if R.RowCount > 0 then
      Result := R.Str(0, 0)
    else
      Result := '';
  finally
    R.Free;
  end;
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

procedure Command(Slot: LongInt; const Text: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  if Slot = 0 then
    Ev.I[0] := SRC_CONSOLE
  else
    Ev.I[0] := SRC_COMMAND;
  Ev.I[1] := 0;
  Push(Ev);
end;

var
  LastTickMs: Int64 = 0;

{ what the engine said; and a second of the game every 250 ms (the welcome comes in the game's seconds) }
procedure Drain;
var
  A: TZSAction;
  Ev: TZSEvent;
begin
  while Engine.PopAction(A) do
    if A.Kind in [ACT_WRITELN, ACT_CONSOLE] then
      Console.Add(Format('%d|%s', [A.Slot, A.Text]));
  if MonoMs - LastTickMs >= 250 then
  begin
    LastTickMs := MonoMs;
    Inc(CurTick, 60);
    Ev := NewEvent(zeTick);
    Ev.I[4] := 600;
    Ev.I[5] := GS_CTF;
    Push(Ev);
  end;
end;

{ the line Slot|Text appeared within Ms (Console keeps everything said) }
function WaitLine(const Line: AnsiString; Ms: Int64): Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    Drain;
    if Console.IndexOf(Line) >= 0 then
      Exit(True);
    Sleep(25);
  until MonoMs - T0 > Ms;
  Result := False;
  WriteLn('       missing: ', Line);
end;

function WaitPart(const Part: AnsiString; Ms: Int64): Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    Drain;
    if Pos(Part, Console.Text) > 0 then
      Exit(True);
    Sleep(25);
  until MonoMs - T0 > Ms;
  Result := False;
  WriteLn('       missing: ', Part);
end;

function LinesOf(Slot: LongInt; const Part: AnsiString): LongInt;
var
  k: LongInt;
begin
  Drain;
  Result := 0;
  for k := 0 to Console.Count - 1 do
    if (Pos(IntToStr(Slot) + '|', Console[k]) = 1) and (Pos(Part, Console[k]) > 0) then
      Inc(Result);
end;

procedure DropTables(C: TMyConnection);
begin
  C.Exec('DROP TABLE IF EXISTS zs_web_member_profiles');
  C.Exec('DROP TABLE IF EXISTS zs_web_members');
  C.Exec('DROP TABLE IF EXISTS zs_web_pm_threads');
  C.Exec('DROP TABLE IF EXISTS zs_web_pm_messages');
end;

procedure WriteSettings(const Root: AnsiString);
var
  L: TStringList;
begin
  L := TStringList.Create;
  try
    L.Add('[General]');
    L.Add('SourceCodepage = 1250');
    L.Add('[Identity]');
    L.Add('SteamAuthWaitSeconds = 0');
    L.Add('[MySQL]');
    L.Add('Enabled = 1');
    L.Add('Host = ' + ParamStr(1));
    L.Add('Port = ' + ParamStr(2));
    L.Add('Database = ' + ParamStr(3));
    L.Add('User = ' + ParamStr(4));
    L.Add('Password = ' + ParamStr(5));
    L.Add('ServerID = 7790');
    L.Add('MirrorIntervalSeconds = 5');
    L.Add('[Messages]');
    L.Add('WebsiteUrl = ' + URL);
    L.Add('SiteWelcome = 1');
    L.Add('MessageNotices = 1');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
end;

procedure EndToEnd;
var
  Root: AnsiString;
  C: TMyConnection;
  T0: Int64;
  Rows: LongInt;
  Welcome, Notice: LongInt;
begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'inbox_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  SetCurrentDir(Root);
  Console := TStringList.Create;
  C := Conn;
  try
    C.Connect;
    DropTables(C);
    try
      C.Exec('DELETE FROM zs_players WHERE server_id IN (7790, 7791)');
    except
      { no table yet: the mirror makes it }
    end;
    { the website's tables (tools/community.sql), with the columns the game reads }
    C.Exec('CREATE TABLE zs_web_members (id INT UNSIGNED NOT NULL PRIMARY KEY, display VARCHAR(64) NOT NULL DEFAULT '''', ' +
      'home_sid INT NOT NULL DEFAULT 0, home_pid INT NOT NULL DEFAULT 0, social_sid INT NOT NULL DEFAULT 0, ' +
      'social_pid INT NOT NULL DEFAULT 0, pm_game TINYINT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    C.Exec('CREATE TABLE zs_web_member_profiles (server_id INT NOT NULL, profile_id INT NOT NULL, member_id INT UNSIGNED NOT NULL, ' +
      'seen INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (server_id, profile_id), KEY by_member (member_id, seen)) ' +
      'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    C.Exec('CREATE TABLE zs_web_pm_threads (id INT UNSIGNED NOT NULL PRIMARY KEY, u_low INT UNSIGNED NOT NULL, ' +
      'u_high INT UNSIGNED NOT NULL, last_id BIGINT UNSIGNED NOT NULL DEFAULT 0, low_archived TINYINT UNSIGNED NOT NULL DEFAULT 0, ' +
      'low_cleared BIGINT UNSIGNED NOT NULL DEFAULT 0, low_trash BIGINT UNSIGNED NOT NULL DEFAULT 0, ' +
      'high_archived TINYINT UNSIGNED NOT NULL DEFAULT 0, high_cleared BIGINT UNSIGNED NOT NULL DEFAULT 0, ' +
      'high_trash BIGINT UNSIGNED NOT NULL DEFAULT 0, UNIQUE KEY by_pair (u_low, u_high), KEY by_high (u_high)) ENGINE=InnoDB');
    C.Exec('CREATE TABLE zs_web_pm_messages (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, thread_id INT UNSIGNED NOT NULL, ' +
      'sender_id INT UNSIGNED NOT NULL, read_at INT UNSIGNED NOT NULL DEFAULT 0, removed ENUM('''',''mod'',''admin'') NOT NULL DEFAULT '''', ' +
      'KEY by_thread (thread_id, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    { Alice (member 1, profile 1), Bob (2, profile 2: the website does not know the profile), Carl (3, profile 3, no
      notices), Dora (4, no game profile), Eve (5, shown with a profile of another server) }
    C.Exec('INSERT INTO zs_web_members (id, display, home_sid, home_pid, social_sid, social_pid, pm_game) VALUES ' +
      '(1, ''Alice web'', 7790, 1, 0, 0, 1), (2, ''Bob'', 7790, 2, 0, 0, 1), (3, ''Carl'', 7790, 3, 0, 0, 0), ' +
      '(4, ''Dora'', 0, 0, 0, 0, 1), (5, ''Eve web'', 7790, 0, 7791, 50, 1)');
    C.Exec('INSERT INTO zs_web_member_profiles (server_id, profile_id, member_id) VALUES (7790, 1, 1), (7790, 3, 3), (7791, 1, 4)');
    { Alice-Bob: two from Bob and one of Alice's own; Alice-Dora: one deleted by Alice (cleared), one removed by the
      moderation, one new; Bob-Carl: one from Bob; Alice-Carl: in Alice's trash; Carl-Eve: nothing yet }
    C.Exec('INSERT INTO zs_web_pm_threads (id, u_low, u_high, last_id, low_cleared, low_trash) VALUES ' +
      '(1, 1, 2, 103, 0, 0), (2, 1, 4, 106, 104, 0), (3, 2, 3, 110, 0, 0), (4, 1, 3, 120, 0, 120), (5, 3, 5, 0, 0, 0)');
    C.Exec('INSERT INTO zs_web_pm_messages (id, thread_id, sender_id, read_at, removed) VALUES ' +
      '(101, 1, 2, 0, ''''), (102, 1, 1, 0, ''''), (103, 1, 2, 0, ''''), (104, 2, 4, 0, ''''), (105, 2, 4, 0, ''mod''), ' +
      '(106, 2, 4, 0, ''''), (110, 3, 2, 0, ''''), (120, 4, 3, 0, '''')');

    WriteSettings(Root);
    Engine := TZSEngine.Create(Root + PathDelim + 'script');
    Engine.Start;
    Check('engine ready', WaitReady);
    CurTick := 0;
    MapAfter('ctf_Ash', GS_CTF, 10);
    Join(1, 'Alice', 'S7901', 'HW7901', '1.1.1.1', TEAM_ALPHA);
    Join(2, 'Bob', 'S7902', 'HW7902', '2.2.2.2', TEAM_BRAVO);
    Join(3, 'Carl', 'S7903', 'HW7903', '3.3.3.3', TEAM_ALPHA);

    Check('the line about the website at the join', WaitLine('1|' + SITE_LINE, 15000));
    Check('Alice hears of her three messages after the welcome',
      WaitLine('1|You have 3 new messages on the website from Dora and Bob. Read them: ' + URL, 20000));
    Welcome := Console.IndexOf('1|' + SITE_LINE);
    Notice := Console.IndexOf('1|You have 3 new messages on the website from Dora and Bob. Read them: ' + URL);
    Check('the notice comes after the line about the website', (Welcome >= 0) and (Notice > Welcome));
    { the profiles the website was told of are the ones the engine made }
    T0 := MonoMs;
    repeat
      Sleep(250);
      try
        Rows := StrToIntDef(Scalar(C, 'SELECT COUNT(*) FROM zs_players WHERE server_id = 7790 AND ' +
          '((profile_id = 1 AND name = ''Alice'') OR (profile_id = 2 AND name = ''Bob'') OR (profile_id = 3 AND name = ''Carl''))'), 0);
      except
        Rows := 0;
      end;
    until (Rows = 3) or (MonoMs - T0 > 20000);
    Check('the profiles are 1, 2 and 3', Rows = 3);
    Check('Carl, who wants no notices, hears nothing by himself', LinesOf(3, 'new message') = 0);
    Check('Bob, whom the website does not know, hears nothing', LinesOf(2, 'new message') = 0);

    Command(3, '!checkmessages');
    Check('!checkmessages tells Carl anyway',
      WaitLine('3|You have 1 new message on the website from Bob. Read it: ' + URL, 10000));
    Command(2, '!newmessages');
    Check('!newmessages: the website does not know Bob''s profile',
      WaitLine('2|The website does not know this profile yet. Sign in there once: ' + URL, 10000));
    Command(0, '!checkmessages');
    Check('!checkmessages from the console', WaitPart('!checkmessages is for players on the server.', 5000));

    { a newer message: told within the next round of asks }
    C.Exec('INSERT INTO zs_web_pm_messages (id, thread_id, sender_id) VALUES (107, 2, 4)');
    C.Exec('UPDATE zs_web_pm_threads SET last_id = 107 WHERE id = 2');
    Check('a newer message is told',
      WaitLine('1|New message on the website from Dora (4 unread). Read it: ' + URL, INBOX_EVERY_MS + 10000));

    { the sender's name as the website shows it: the profile it chose, from UTF-8 into the code page of the game }
    C.Exec('INSERT INTO zs_players (server_id, profile_id, name, updated_at) VALUES (7791, 50, ''Ewa ' +
      #$C5#$81#$C3#$B3'd'#$C5#$BA''', NOW())');
    C.Exec('INSERT INTO zs_web_pm_messages (id, thread_id, sender_id) VALUES (130, 5, 5)');
    C.Exec('UPDATE zs_web_pm_threads SET last_id = 130 WHERE id = 5');
    Command(3, '!checkmessages');
    Check('the name of the profile a member shows, in the code page of the game',
      WaitLine('3|You have 2 new messages on the website from Ewa '#$A3#$F3'd'#$9F' and Bob. Read them: ' + URL, 10000));
    Check('nothing told to Carl by itself', LinesOf(3, 'New message') = 0);

    { read on the website }
    C.Exec('UPDATE zs_web_pm_messages SET read_at = 1 WHERE thread_id IN (1, 2) AND sender_id <> 1');
    Command(1, '!checkmessages');
    Check('everything read', WaitLine('1|No new messages on the website.', 10000));

    { the website's table gone: said once, the answer says so }
    C.Exec('DROP TABLE zs_web_member_profiles');
    Command(2, '!checkmessages');
    Check('the tables cannot be read', WaitLine('2|This server cannot read the messages of the website. Read them on ' + URL, 10000));
    Check('the server log says why', WaitPart('the messages of the website cannot be read', 5000));
    Notice := 0;
    for Rows := 0 to Console.Count - 1 do
      if (Pos('0|', Console[Rows]) <> 1) and (Length(Console[Rows]) - Pos('|', Console[Rows]) > INBOX_LINE) then
      begin
        WriteLn('       too wide: ', Console[Rows]);
        Inc(Notice);
      end;
    Check('no line to a player wider than ' + IntToStr(INBOX_LINE), Notice = 0);
    if Failures > 0 then
    begin
      WriteLn('       --- what the engine said ---');
      for Rows := 0 to Console.Count - 1 do
        WriteLn('       ', Console[Rows]);
    end;
  finally
    if Engine <> nil then
      Engine.Free;
    try
      DropTables(C);
      C.Exec('DELETE FROM zs_players WHERE server_id IN (7790, 7791)');
    except
      on Ex: Exception do
        WriteLn('       cleanup: ', Ex.Message);
    end;
    C.Free;
    Console.Free;
    SetCurrentDir(ExtractFilePath(ExcludeTrailingPathDelimiter(Root)));
    DeleteTree(Root);
  end;
end;

begin
  TestTexts;
  TestSettings;
  if ParamCount >= 4 then
    EndToEnd
  else
    WriteLn('(no database given: the texts and the settings only)');
  if Failures > 0 then
  begin
    WriteLn(Failures, ' FAILED');
    Halt(1);
  end;
  WriteLn('All inbox tests passed.');
end.
