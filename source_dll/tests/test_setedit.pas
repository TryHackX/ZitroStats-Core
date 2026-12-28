program test_setedit;

{ 7.5.0: the keys of settings.ini the website may change (zs_setedit) and the changes it asks for
  (TZSEngine.WebSettingsRequest). Every allowed key is read by the parser of the library at its default,
  its limits and its choices without a warning and as written, and the defaults of the table are those
  of the library; values are checked and written as the file says them; a request is refused for a key
  that is not allowed or not used on the server, a bad value or a file changed since the website read
  it; the file keeps its comments, the order of its lines, its line endings and its BOM; a change is
  kept in BackupDir first, written, loaded at once and audited. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads, BaseUnix,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_config, zs_setedit, zs_engine;

var
  Failures: Integer = 0;
  Root: AnsiString;
  Engine: TZSEngine;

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

procedure PutFile(const Path, Text: AnsiString);
begin
  ForceDirectories(ExtractFileDir(Path));
  with TFileStream.Create(Path, fmCreate) do
  try
    if Text <> '' then
      WriteBuffer(Text[1], Length(Text));
  finally
    Free;
  end;
end;

function GetFile(const Path: AnsiString): AnsiString;
begin
  Result := '';
  if not FileExists(Path) then
    Exit;
  with TFileStream.Create(Path, fmOpenRead or fmShareDenyNone) do
  try
    SetLength(Result, Size);
    if Size > 0 then
      ReadBuffer(Result[1], Size);
  finally
    Free;
  end;
end;

{ what the parser of the library makes of Text }
function Parse(const Text: AnsiString; out C: TZSConfig; W: TStringList): Boolean;
var
  P: AnsiString;
begin
  P := Root + PathDelim + 'parse.ini';
  PutFile(P, Text);
  SetConfigDefaults(C);
  W.Clear;
  Result := LoadConfigFile(P, C, W);
end;

{ Value of key k, alone in its section: valid, read without a warning and as written }
function Reads(k: LongInt; const Value: AnsiString; out Why: AnsiString): Boolean;
var
  C: TZSConfig;
  W: TStringList;
  M: TSetMeta;
  Norm, Msg: AnsiString;
begin
  Result := False;
  M := SETTINGS_ALLOWED[k];
  if not SettingValid(k, Value, Norm, Msg) then
  begin
    Why := Value + ' refused: ' + Msg;
    Exit;
  end;
  W := TStringList.Create;
  try
    { the least points of a kill stand below the most }
    Msg := '';
    if M.Key = 'MinPointGive' then
      Msg := 'MaxPointGive = 10000' + LineEnding;
    if not Parse('[' + M.Section + ']' + LineEnding + Msg + M.Key + ' = ' + Norm + LineEnding, C, W) then
    begin
      Why := Value + ': not read';
      Exit;
    end;
    if W.Count > 0 then
    begin
      Why := Value + ': ' + W[0];
      Exit;
    end;
    if not SettingSame(k, SettingValue(C, k), Norm) then
    begin
      Why := Value + ' reads as ' + SettingValue(C, k);
      Exit;
    end;
  finally
    W.Free;
  end;
  Result := True;
end;

procedure TestKeys;
var
  k, j: LongInt;
  M: TSetMeta;
  Why, Bad: AnsiString;
  Ok: Boolean;
  C: TZSConfig;
  L: TStringList;
begin
  for k := 0 to High(SETTINGS_ALLOWED) do
  begin
    M := SETTINGS_ALLOWED[k];
    Check(Format('%s.%s is found again by its name', [M.Section, M.Key]),
      (SettingIndex(UpperCase(M.Section), ' ' + LowerCase(M.Key)) = k));
    Ok := Reads(k, M.Def, Why);
    case M.Kind of
      stBool:
        Ok := Ok and Reads(k, '0', Why) and Reads(k, '1', Why);
      stInt, stFloat:
        Ok := Ok and Reads(k, FloatToStr(M.Lo, DefaultFormatSettings), Why) and
          Reads(k, StringReplace(FloatToStr(M.Hi, DefaultFormatSettings), ',', '.', []), Why);
      stChoice:
        begin
          L := TStringList.Create;
          try
            L.Delimiter := '|';
            L.StrictDelimiter := True;
            L.DelimitedText := M.Choices;
            for j := 0 to L.Count - 1 do
              Ok := Ok and Reads(k, L[j], Why);
          finally
            L.Free;
          end;
        end;
      stText:
        Ok := Ok and Reads(k, StringOfChar('x', Round(M.Hi)), Why) and Reads(k, '', Why);
    end;
    if not Ok then
      WriteLn('       ', Why);
    Check(Format('%s.%s: the default, the limits and the choices are read as written', [M.Section, M.Key]), Ok);
  end;
  { the defaults of the table are those of the library }
  SetConfigDefaults(C);
  Bad := '';
  for k := 0 to High(SETTINGS_ALLOWED) do
    if not SettingSame(k, SettingValue(C, k), SETTINGS_ALLOWED[k].Def) then
      Bad := Bad + ' ' + SETTINGS_ALLOWED[k].Section + '.' + SETTINGS_ALLOWED[k].Key + '=' + SettingValue(C, k);
  if Bad <> '' then
    WriteLn('       ', Bad);
  Check('the defaults of the table are the defaults of the library', Bad = '');
  { two keys never share a place }
  Bad := '';
  for k := 0 to High(SETTINGS_ALLOWED) do
    for j := k + 1 to High(SETTINGS_ALLOWED) do
      if SameText(SETTINGS_ALLOWED[k].Section, SETTINGS_ALLOWED[j].Section) and
         SameText(SETTINGS_ALLOWED[k].Key, SETTINGS_ALLOWED[j].Key) then
        Bad := Bad + ' ' + SETTINGS_ALLOWED[k].Key;
  Check('every key is listed once', Bad = '');
end;

procedure TestValues;
var
  Norm, Why: AnsiString;
  Ch: TSetChanges;
  Hud, Ghost, Info, Contact, Len: LongInt;
begin
  Hud := SettingIndex('HUD', 'RefreshSeconds');
  Ghost := SettingIndex('Climb', 'Ghost');
  Info := SettingIndex('Messages', 'InfoBroadcastMinutes');
  Contact := SettingIndex('Messages', 'ContactText');
  Len := SettingIndex('Seasons', 'Length');
  Check('paths, passwords and commands are not allowed', (SettingIndex('Database', 'BackupPath') < 0) and
    (SettingIndex('MySQL', 'Password') < 0) and (SettingIndex('Mail', 'CommandTemplate') < 0) and
    (SettingIndex('Database', 'BackupDays') < 0) and (SettingIndex('General', 'DataPath') < 0));
  Check('a switch: yes is written 1, off 0', SettingValid(Ghost, 'yes', Norm, Why) and (Norm = '1') and
    SettingValid(Ghost, ' off ', Norm, Why) and (Norm = '0'));
  Check('a switch: 2 is refused', not SettingValid(Ghost, '2', Norm, Why) and (Why = 'not 1 or 0'));
  Check('a whole number: spaces go', SettingValid(Hud, ' 15 ', Norm, Why) and (Norm = '15'));
  Check('a whole number: 1.5, 0 and 61 are refused', not SettingValid(Hud, '1.5', Norm, Why) and
    not SettingValid(Hud, '0', Norm, Why) and not SettingValid(Hud, '61', Norm, Why) and (Why = 'out of range 1..60'));
  Check('a number: 7,5 is written 7.5', SettingValid(Info, '7,5', Norm, Why) and (Norm = '7.5'));
  Check('a number: abc, NaN and 1441 are refused', not SettingValid(Info, 'abc', Norm, Why) and
    not SettingValid(Info, 'NaN', Norm, Why) and not SettingValid(Info, '1441', Norm, Why));
  Check('a number: the same to the second of a minute', SettingSame(Info, '7.5', '7.50001') and
    not SettingSame(Info, '7.5', '7.6'));
  Check('a choice: Days is written days, weekly is refused', SettingValid(Len, 'Days', Norm, Why) and (Norm = 'days') and
    not SettingValid(Len, 'weekly', Norm, Why) and (Why = 'not one of monthly, days'));
  Check('a text: a line break, a tab or a control character is refused',
    not SettingValid(Contact, 'one'#10'[MySQL]', Norm, Why) and not SettingValid(Contact, 'a'#9'b', Norm, Why) and
    not SettingValid(Contact, 'a'#27'b', Norm, Why));
  Check('a text: 201 characters are refused, 200 kept', not SettingValid(Contact, StringOfChar('x', 201), Norm, Why) and
    SettingValid(Contact, StringOfChar('x', 200), Norm, Why));
  Check('a text: spaces around go, = stays', SettingValid(Contact, '  a = b  ', Norm, Why) and (Norm = 'a = b'));

  Check('a request: two keys, any case, one back to its default',
    ParseSettingChanges('messages.welcomeenabled = 0'#13#10'HUD.RefreshSeconds'#13#10, False, Ch, Why) and
    (Length(Ch) = 2) and (Ch[0].Index = 0) and (Ch[0].Value = '0') and not Ch[0].Remove and (Ch[1].Index = Hud) and
    Ch[1].Remove);
  Check('a request: a key that is not allowed', not ParseSettingChanges('Database.BackupPath=/tmp', False, Ch, Why) and
    (Why = 'Database.BackupPath cannot be changed from the website'));
  Check('a request: a key without a section', not ParseSettingChanges('Enabled=1', False, Ch, Why) and
    (Why = 'Enabled cannot be changed from the website'));
  Check('a request: a climb key on a server without [Climb]', not ParseSettingChanges('Climb.Ghost=1', False, Ch, Why) and
    (Why = 'Climb.Ghost is not used on this server'));
  Check('a request: a key of a match server on a climb server',
    not ParseSettingChanges('Balance.Enabled=1', True, Ch, Why) and ParseSettingChanges('Climb.Ghost=1', True, Ch, Why));
  Check('a request: a key twice', not ParseSettingChanges('HUD.Enabled=1'#10'hud.enabled=0', False, Ch, Why) and
    (Why = 'hud.enabled is given twice'));
  Check('a request: a bad value', not ParseSettingChanges('HUD.RefreshSeconds=0', False, Ch, Why) and
    (Why = 'HUD.RefreshSeconds: out of range 1..60'));
  Check('a request: nothing', not ParseSettingChanges(#10'  '#10, False, Ch, Why) and (Why = 'no change'));
end;

function Change(const Section, Key, Value: AnsiString; Remove: Boolean): TSetChange;
begin
  Result.Index := SettingIndex(Section, Key);
  Result.Value := Value;
  Result.Remove := Remove;
end;

procedure TestWriter;
var
  Ch: TSetChanges;
  Src, Want, Got: AnsiString;
  C: TZSConfig;
  W: TStringList;
  IsSet: array of Boolean;
begin
  Src := #$EF#$BB#$BF'; head'#13#10'[Messages]'#13#10'; WelcomeEnabled = 1'#13#10'WelcomeEnabled=1'#13#10 +
    '  welcomeenabled = 0'#13#10'InfoBroadcastMinutes = 5'#13#10#13#10'[HUD]'#13#10'Enabled = 1'#13#10#13#10 +
    '[messages]'#13#10'ContactText = x'#13#10#13#10;
  SetLength(Ch, 6);
  Ch[0] := Change('Messages', 'WelcomeEnabled', '1', False);
  Ch[1] := Change('Messages', 'InfoBroadcastMinutes', '', True);
  Ch[2] := Change('HUD', 'RefreshSeconds', '5', False);
  Ch[3] := Change('Messages', 'ContactText', 'hello there', False);
  Ch[4] := Change('MapVote', 'VotePercent', '70', False);
  Ch[5] := Change('Messages', 'WelcomeBroadcast', '1', False);
  Want := #$EF#$BB#$BF'; head'#13#10'[Messages]'#13#10'; WelcomeEnabled = 1'#13#10'WelcomeEnabled=1'#13#10 +
    '  welcomeenabled = 1'#13#10'; InfoBroadcastMinutes = 5'#13#10#13#10'[HUD]'#13#10'Enabled = 1'#13#10 +
    'RefreshSeconds = 5'#13#10#13#10'[messages]'#13#10'ContactText = hello there'#13#10'WelcomeBroadcast = 1'#13#10 +
    #13#10'[MapVote]'#13#10'VotePercent = 70'#13#10;
  Got := SettingsApplyText(Src, Ch);
  if Got <> Want then
    WriteLn('       got: ', StringReplace(StringReplace(Got, #13, '\r', [rfReplaceAll]), #10, '\n', [rfReplaceAll]));
  Check('the writer: the last assignment changes, comments, order, CRLF and the BOM stay, missing keys and sections ' +
    'are added', Got = Want);
  W := TStringList.Create;
  try
    Check('the parser reads the written file as asked', Parse(Got, C, W) and (W.Count = 0) and C.WelcomeEnabled and
      (C.InfoBroadcastSeconds = 450) and (C.HudRefreshSeconds = 5) and (C.ContactText = 'hello there') and
      (C.MapVotePercent = 70) and C.WelcomeBroadcast);
  finally
    W.Free;
  end;
  SetLength(IsSet, Length(SETTINGS_ALLOWED));
  SettingsSetInFile(Got, IsSet);
  Check('the keys the file sets', IsSet[0] and not IsSet[SettingIndex('Messages', 'InfoBroadcastMinutes')] and
    IsSet[SettingIndex('HUD', 'RefreshSeconds')] and not IsSet[SettingIndex('HUD', 'DefaultOn')]);

  SetLength(Ch, 1);
  Ch[0] := Change('HUD', 'RefreshSeconds', '9', False);
  Check('the writer: LF and no line ending at the end stay', SettingsApplyText('[HUD]'#10'Enabled = 0', Ch) =
    '[HUD]'#10'Enabled = 0'#10'RefreshSeconds = 9');
  Ch[0] := Change('Seasons', 'Length', 'days', False);
  Check('the writer: an empty file gets the section', SettingsApplyText('', Ch) = '[Seasons]'#10'Length = days');
  Ch[0] := Change('Climb', 'Ghost', '', True);
  Check('the writer: back to the default comments out every assignment',
    SettingsApplyText('[Climb]'#10'Ghost = 1'#10'# Ghost = 1'#10'Ghost=0'#10, Ch) =
    '[Climb]'#10'; Ghost = 1'#10'# Ghost = 1'#10'; Ghost=0'#10);
  Ch[0] := Change('HUD', 'RefreshSeconds', '9', False);
  Check('the writer: a comment behind the value stays, and one behind the name of the section changes nothing',
    SettingsApplyText('[HUD] ; the line'#10'RefreshSeconds = 3  ; seconds; no less'#10, Ch) =
    '[HUD] ; the line'#10'RefreshSeconds = 9 ; seconds; no less'#10);
  Ch[0] := Change('Messages', 'ContactText', 'x ; y', False);
  Check('the writer: in a text the ; is a part of the value', SettingsApplyText('[Messages]'#10'ContactText = a ; b'#10, Ch) =
    '[Messages]'#10'ContactText = x ; y'#10);
  Ch[0] := Change('Climb', 'Ghost', '1', False);
  Check('the writer: a key of another section is not touched', SettingsApplyText('[HUD]'#10'Ghost = 0'#10, Ch) =
    '[HUD]'#10'Ghost = 0'#10#10'[Climb]'#10'Ghost = 1'#10);

  Check('the hash of the file (SHA-256)', SettingsHash('abc') =
    'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
end;

{ a settings.ini made of a short example and the few lines an installation has }
procedure TestShortFile;
var
  Ch: TSetChanges;
  Dir, Src, Got: AnsiString;
  C: TZSConfig;
  W: TStringList;
begin
  Dir := ExpandFileName(ExtractFilePath(ParamStr(0)) + '..' + PathDelim + '..' + PathDelim + '..' + PathDelim);
  Src := GetFile(Dir + 'Example-configs' + PathDelim + 'ctf.ini') + #10'[MySQL]'#10'ServerID = 7'#10;
  SetLength(Ch, 3);
  Ch[0] := Change('Balance', 'Enabled', '0', False);
  Ch[1] := Change('MapVote', 'VotePercent', '70', False);
  Ch[2] := Change('HUD', 'RefreshSeconds', '9', False);
  Got := SettingsApplyText(Src, Ch);
  Check('a short file: each change goes into its section, the comments and the other lines stay', (Got =
    StringReplace(StringReplace(Src, #10'Enabled = 1'#10, #10'Enabled = 0'#10, []),
    #10'FilterByGameStyle = 1'#10, #10'FilterByGameStyle = 1'#10'VotePercent = 70'#10, []) +
    #10'[HUD]'#10'RefreshSeconds = 9'#10) and (Pos('; ZitroStats - example settings', Got) = 1));
  W := TStringList.Create;
  try
    Check('... and reads as asked', Parse(Got, C, W) and (W.Count = 0) and not C.BalanceEnabled and
      (C.MapVotePercent = 70) and C.MapVoteFilterByStyle and (C.HudRefreshSeconds = 9) and (C.MySQLServerID = 7));
  finally
    W.Free;
  end;
end;

function Count(const Sub, S: AnsiString): LongInt;
var
  p: LongInt;
begin
  Result := 0;
  p := Pos(Sub, S);
  while p > 0 do
  begin
    Inc(Result);
    p := Pos(Sub, S, p + 1);
  end;
end;

procedure TestJson;
var
  C: TZSConfig;
  W: TStringList;
  J: AnsiString;
  k, NoClimb, Climb: LongInt;
begin
  NoClimb := 0;
  Climb := 0;
  for k := 0 to High(SETTINGS_ALLOWED) do
  begin
    if SettingInScope(k, False) then
      Inc(NoClimb);
    if SettingInScope(k, True) then
      Inc(Climb);
  end;
  W := TStringList.Create;
  try
    Parse('[HUD]'#10'Enabled = 0'#10, C, W);
    J := SettingsJson('[HUD]'#10'Enabled = 0'#10, C, W.Count, '"active": true');
    Check('the keys of a match server', (Count('"section": ', J) = NoClimb) and (Pos('"climb": false', J) > 0) and
      (Pos('"active": true', J) > 0) and (Pos('"Climb"', J) = 0) and (Pos('"key": "MaxPointGive"', J) > 0));
    Check('a key the file sets', Pos('{"section": "HUD", "key": "Enabled", "type": "bool", "value": "0", "set": true, ' +
      '"def": "1"}', J) > 0);
    Check('a key the file does not set, with its limits', Pos('{"section": "HUD", "key": "RefreshSeconds", "type": "int", ' +
      '"value": "3", "set": false, "def": "3", "min": 1, "max": 60}', J) > 0);
    Check('a choice and a text', (Pos('"key": "Length", "type": "choice", "value": "monthly", "set": false, ' +
      '"def": "monthly", "choices": ["monthly", "days"]}', J) > 0) and (Pos('"key": "ContactText", "type": "text"', J) > 0) and
      (Pos('"min": 0, "max": 1440', J) > 0));
    Check('the hash of the text', Pos('"hash": "' + SettingsHash('[HUD]'#10'Enabled = 0'#10) + '"', J) > 0);
    Parse('[Climb]'#10'Enabled = 1'#10, C, W);
    J := SettingsJson('[Climb]'#10'Enabled = 1'#10, C, W.Count, '');
    Check('the keys of a climb server', (Count('"section": ', J) = Climb) and (Pos('"climb": true', J) > 0) and
      (Pos('"key": "AttemptMinDistance"', J) > 0) and (Pos('"Balance"', J) = 0) and (Pos('"active"', J) = 0));
  finally
    W.Free;
  end;
end;

{ the copies of settings.ini are for the owner only, a changed settings.ini keeps the rights of the
  old file (the rights are checked on Unix) and no temporary file stays }
procedure TestModes;
var
  P: AnsiString;
  {$IFDEF UNIX}
  St: Stat;
  {$ENDIF}
begin
  P := Root + PathDelim + 'modes' + PathDelim + 'copy.ini';
  Check('a private copy is written', WritePrivateFile(P, 'a = 1'#13#10) and (GetFile(P) = 'a = 1'#13#10));
  {$IFDEF UNIX}
  Check('a private copy is for its owner only', (fpStat(P, St) = 0) and ((St.st_mode and &777) = &600));
  {$ENDIF}
  P := Root + PathDelim + 'modes' + PathDelim + 'settings.ini';
  PutFile(P, 'b = 1'#13#10);
  {$IFDEF UNIX}
  fpChmod(P, &604);
  {$ENDIF}
  Check('a replaced file has the new text', ReplaceKeepingRights(P, 'b = 2'#13#10) and (GetFile(P) = 'b = 2'#13#10));
  {$IFDEF UNIX}
  Check('a replaced file keeps the rights of the old one', (fpStat(P, St) = 0) and ((St.st_mode and &777) = &604));
  {$ENDIF}
  Check('no temporary file stays', not FileExists(P + '.zs-new') and
    not FileExists(Root + PathDelim + 'modes' + PathDelim + 'copy.ini.zs-new'));
end;

{ ---------------- the engine: the requests of the website ---------------- }

procedure StartEngine;
var
  T0: Int64;
begin
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 20000) do
    Sleep(10);
end;

function Ask(const Hash, Payload: AnsiString; out Changes: AnsiString): AnsiString;
var
  A: TZSAction;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.WebSettingsRequest('Admin', Hash, Payload, Changes);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  while Engine.PopAction(A) do
    ;
end;

function JsonNow: AnsiString;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.SettingsJsonNow;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

function HashOf(const J: AnsiString): AnsiString;
var
  p: LongInt;
begin
  p := Pos('"hash": "', J);
  if p = 0 then
    Exit('');
  Result := Copy(J, p + 9, 64);
end;

function FindFile(const Dir, Mask: AnsiString): AnsiString;
var
  SR: TSearchRec;
begin
  Result := '';
  if FindFirst(IncludeTrailingPathDelimiter(Dir) + Mask, faAnyFile, SR) = 0 then
  begin
    Result := SR.Name;
    FindClose(SR);
  end;
end;

procedure TestEngine;
var
  Ini, Old, J, Hash, Ans, Changes, Copy1, Text: AnsiString;
  Ready: Boolean;
begin
  Ini := Root + PathDelim + 'script' + PathDelim + 'settings.ini';
  Old := '; ZitroStats (test)'#13#10'[General]'#13#10'LogPath = logs/'#13#10'[Database]'#13#10'BackupPath = backup/'#13#10 +
    'AutoBackupDays = 0'#13#10'[Inactivity]'#13#10'Mode = none'#13#10'CheckPointsEnabled = 0'#13#10'[Messages]'#13#10 +
    '; the welcome'#13#10'WelcomeBroadcast = 0'#13#10'[HUD]'#13#10'Enabled = 1'#13#10;
  PutFile(Ini, Old);
  StartEngine;
  Ready := Engine.IsReady and not Engine.IsReadOnly;
  Check('engine ready', Ready);
  if not Ready then
    Exit;
  J := JsonNow;
  Hash := HashOf(J);
  Check('the keys for the website: the hash of the file, the game runs it', (Hash = SettingsHash(Old)) and
    (Pos('"active": true', J) > 0) and (Pos('"warnings": 0', J) > 0));
  Check('a request with an old hash is refused', Pos('refused: settings.ini was changed on the game server after the ' +
    'website read it', Ask(StringOfChar('0', 64), 'HUD.RefreshSeconds=7', Changes)) = 1);
  Check('a climb key is refused', Ask(Hash, 'Climb.Ghost=1', Changes) = 'refused: Climb.Ghost is not used on this server');
  Check('a path is refused', Ask(Hash, 'Database.BackupPath=/tmp', Changes) =
    'refused: Database.BackupPath cannot be changed from the website');
  Check('a value out of range is refused', Ask(Hash, 'HUD.RefreshSeconds=99', Changes) =
    'refused: HUD.RefreshSeconds: out of range 1..60');
  Check('nothing changed so far', (GetFile(Ini) = Old) and (FindFile(Root + PathDelim + 'backup', 'settings-*.ini') = ''));

  Ans := Ask(Hash, 'Messages.WelcomeBroadcast=1'#10'HUD.RefreshSeconds=7', Changes);
  Check('two keys: ' + Ans, Pos('done: 2 setting(s) changed and loaded (the old file: settings-', Ans) = 1);
  Check('the game uses them at once', Engine.Cfg.WelcomeBroadcast and (Engine.Cfg.HudRefreshSeconds = 7));
  Text := GetFile(Ini);
  Check('the file: the line changed, the key added in its section, comments and CRLF stay',
    Text = StringReplace(Old, 'WelcomeBroadcast = 0', 'WelcomeBroadcast = 1', []) + 'RefreshSeconds = 7'#13#10);
  Copy1 := FindFile(Root + PathDelim + 'backup', 'settings-*.ini');
  Check('the old file is kept in BackupDir', (Copy1 <> '') and (Pos(Copy1, Ans) > 0) and
    (GetFile(Root + PathDelim + 'backup' + PathDelim + Copy1) = Old));
  Check('no trial file is left', not FileExists(Root + PathDelim + 'backup' + PathDelim + 'settings-check.tmp') and
    not FileExists(Ini + '.zs-new'));
  Check('the changes for the history of the website',
    (Pos('"HUD.RefreshSeconds": {"old": "3", "old_set": false, "new": "7", "new_set": true}', Changes) > 0) and
    (Pos('"Messages.WelcomeBroadcast": {"old": "0", "old_set": true, "new": "1", "new_set": true}', Changes) > 0));
  J := JsonNow;
  Check('the keys again: the new file, the game runs it', (HashOf(J) = SettingsHash(Text)) and (Pos('"active": true', J) > 0) and
    (Pos('"key": "RefreshSeconds", "type": "int", "value": "7", "set": true', J) > 0));
  Check('the old hash is refused now', Pos('refused: settings.ini was changed', Ask(Hash, 'HUD.RefreshSeconds=8', Changes)) = 1);
  Hash := HashOf(J);
  Check('the same value again changes nothing', Ask(Hash, 'Messages.WelcomeBroadcast=1', Changes) =
    'refused: nothing to change, settings.ini already says so');
  Ans := Ask(Hash, 'HUD.RefreshSeconds', Changes);
  Check('back to the default: ' + Ans, Pos('done: 1 setting(s) changed and loaded', Ans) = 1);
  Check('the default is used, the line is a comment', (Engine.Cfg.HudRefreshSeconds = 3) and
    (Pos('; RefreshSeconds = 7'#13#10, GetFile(Ini)) > 0));
  Check('the change for the history: set back to the default',
    Pos('"HUD.RefreshSeconds": {"old": "7", "old_set": true, "new": "3", "new_set": false}', Changes) > 0);
  { the most and the least points of a kill: the reader would use another value than the one asked for }
  Hash := HashOf(JsonNow);
  Ans := Ask(Hash, 'Ranking.MinPointGive=60', Changes);
  Check('the least points above the most are refused: ' + Ans, (Pos('refused: [Ranking] MinPointGive is larger', Ans) = 1) and
    (Engine.Cfg.MinPointGive = 1));
  { a wrong key of [FightLog] keeps the values in use before: the answer does not say they are loaded }
  Text := GetFile(Ini);
  PutFile(Ini, Text + '[FightLog]'#13#10'KeepDay = 30'#13#10);
  Ans := Ask(HashOf(JsonNow), 'FightLog.KeepDays=40'#10'HUD.RefreshSeconds=9', Changes);
  Check('a wrong line of [FightLog]: ' + Ans, (Pos('done: 2 setting(s) written', Ans) = 1) and
    (Pos('not in use until the wrong line of settings.ini is corrected ([fightlog] keepday): FightLog.KeepDays', Ans) > 0) and
    (Pos('HUD.RefreshSeconds', Ans) = 0) and (Engine.Cfg.HudRefreshSeconds = 9) and (Engine.Cfg.FightLogKeepDays = 90));
  { a file with a byte order mark: only the letters outside ASCII are a trouble }
  PutFile(Ini, #$EF#$BB#$BF + Text);
  Hash := HashOf(JsonNow);
  Ans := Ask(Hash, 'Messages.ContactText=pytaj '#$BF'aby', Changes);
  Check('letters outside ASCII into a file with a byte order mark: ' + Ans,
    (Pos('refused: settings.ini begins with a byte order mark', Ans) = 1) and (GetFile(Ini) = #$EF#$BB#$BF + Text));
  Check('... a number goes in, and the mark stays', (Pos('done: 1 setting(s) changed and loaded',
    Ask(Hash, 'HUD.RefreshSeconds=8', Changes)) = 1) and (Copy(GetFile(Ini), 1, 3) = #$EF#$BB#$BF) and
    (Engine.Cfg.HudRefreshSeconds = 8));
  PutFile(Ini, Text);
  { the file changed by hand: the website sees it, the game still runs the old one }
  PutFile(Ini, GetFile(Ini) + '; a note'#13#10);
  J := JsonNow;
  Check('a file changed by hand: shown, not run yet', (HashOf(J) = SettingsHash(GetFile(Ini))) and
    (Pos('"active": false', J) > 0));
  Engine.Free;
  Engine := nil;
  Text := GetFile(Root + PathDelim + 'logs' + PathDelim + 'audit.log');
  Check('audit.log keeps every key changed', (Pos('website: Admin set [HUD] RefreshSeconds: 3 (default) -> 7', Text) > 0) and
    (Pos('website: Admin set [Messages] WelcomeBroadcast: 0 -> 1', Text) > 0) and
    (Pos('website: Admin set [HUD] RefreshSeconds: 7 -> 3 (default)', Text) > 0));
end;

var
  Home: AnsiString;
begin
  Home := GetCurrentDir;
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'setedit_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  TestKeys;
  TestValues;
  TestWriter;
  TestShortFile;
  TestJson;
  TestModes;
  SetCurrentDir(Root);
  try
    TestEngine;
  finally
    if Engine <> nil then
      Engine.Free;
    SetCurrentDir(Home);
  end;
  DeleteTree(Root);
  WriteLn;
  if Failures = 0 then
    WriteLn('All settings editor tests passed.')
  else
    WriteLn(Failures, ' settings editor test(s) FAILED.');
  if Failures > 0 then
    Halt(1);
end.
