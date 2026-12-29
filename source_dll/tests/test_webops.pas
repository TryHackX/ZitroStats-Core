program test_webops;

{ 7.5.0: the website's tab "Server data" (ClimbWebDecision with the actions of WebServerAction, on a
  server without [Climb]): every operation is refused or accepted at once ("ok: a backup first, ..."),
  then answered again when it ran ("done: ..." or "failed: ...", WebAnswer). A player reset, the removal
  of inactive accounts (their replays go to the trash of the backup before it), a manual backup, a
  restore (the accounts made after the backup go, the numbers given out stay given out, the trashed
  replays come back), the season tools (empty archives removed and the seasons numbered from 1, one
  archive removed, the running season ended) kept after a restart, the expiry of old backups (never the
  newest ones), the list of the backups for the website, a backup written while the game goes on and one that
  fails. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_db, zs_store, zs_climbrec, zs_identity, zs_engine, zs_testkit;

var
  Engine: TZSEngine;
  Root: AnsiString;
  Console, Answers: TStringList;

procedure Drain;
var
  A: TZSAction;
begin
  if Engine = nil then
    Exit;
  while Engine.PopAction(A) do
    if A.Kind in [ACT_WRITELN, ACT_CONSOLE] then
      Console.Add(Format('%d|%s', [A.Slot, A.Text]));
end;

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

{ a row of the website, as the copy hands it to the engine (under its lock, with its id) }
function Decide(Id: Int64; const Action, Map, Value, Reason: AnsiString; const By: AnsiString = 'Admin'): AnsiString;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.WebDecisionId := Id;
    try
      Result := Engine.ClimbWebDecision(0, Action, By, Reason, Map, Value);
    finally
      Engine.WebDecisionId := 0;
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ the later answer of row Id ('' = none within Ms) }
function AnswerOf(Id: Int64; Ms: Int64): AnsiString;
var
  A: TWebAnswers;
  k: LongInt;
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    EnterCriticalSection(Engine.StateLock);
    try
      if Engine.TakeWebAnswers(A) then
        for k := 0 to High(A) do
          Answers.Values[IntToStr(A[k].Id)] := A[k].Answer;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    Result := Answers.Values[IntToStr(Id)];
    if Result <> '' then
      Exit;
    Drain;
    Sleep(20);
  until MonoMs - T0 > Ms;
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

function Locked: Boolean;
begin
  EnterCriticalSection(Engine.StateLock);
  Result := True;
end;

procedure Unlock;
begin
  LeaveCriticalSection(Engine.StateLock);
end;

{ the start of an archive as the website has it (the JSON of the server) }
function StartText(T: TDateTime): AnsiString;
begin
  Result := FormatDateTime('yyyy"-"mm"-"dd"T"hh":"nn":"ss', T);
end;

function HasName(const Name: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to Engine.DB.ProfileCount - 1 do
    if (Engine.DB.Profiles[k] <> nil) and (Engine.DB.Profiles[k]^.ActiveName = Name) then
      Exit(True);
end;

procedure TouchFile(const Path: AnsiString; Bytes: LongInt; When: TDateTime);
var
  S: AnsiString;
begin
  S := StringOfChar('x', Bytes);
  ForceDirectories(ExtractFileDir(Path));
  with TFileStream.Create(Path, fmCreate) do
  try
    if Bytes > 0 then
      WriteBuffer(S[1], Bytes);
  finally
    Free;
  end;
  FileSetDate(Path, DateTimeToFileDate(When));
end;

procedure TestExpiry;
var
  Dir, Data, Gone, Json: AnsiString;
  k: LongInt;
  T: TDateTime;
begin
  Dir := Root + PathDelim + 'expire';
  Data := Root + PathDelim + 'expdata';
  ForceDirectories(Dir);
  ForceDirectories(Data);
  Check('the date in a backup name', BackupNameTime('zitrostats-20250102-030405-before-reset-map.zsdb', T) and
    (FormatDateTime('yyyy-mm-dd hh:nn:ss', T) = '2025-01-02 03:04:05'));
  Check('the date in a trash folder and a copy of settings.ini',
    BackupNameTime('trash-zitrostats-20250102-030405-2-before-restore', T) and BackupNameTime('settings-20250102-030405.ini', T));
  Check('no date in another name', not BackupNameTime('zitrostats.zsdb', T) and not BackupNameTime('notes-20250102-030405.txt', T));
  { an automatic backup and 7 before operations, all a year old; 6 copies of settings.ini }
  TouchFile(Dir + PathDelim + 'zitrostats-20250101-000000-auto.zsdb', 10, Now - 400);
  for k := 1 to 7 do
    TouchFile(Dir + PathDelim + Format('zitrostats-20250101-00000%d-before-reset-map.zsdb', [k]), 10, Now - 400);
  for k := 1 to 6 do
    TouchFile(Dir + PathDelim + Format('settings-20250101-00000%d.ini', [k]), 10, Now - 400);
  TouchFile(Dir + PathDelim + 'trash-zitrostats-20250101-000001-before-reset-map' + PathDelim + '5.zrep', 10, Now - 400);
  TouchFile(Dir + PathDelim + 'trash-zitrostats-20250101-000007-before-reset-map' + PathDelim + '6.zrep', 10, Now - 400);
  TouchFile(Data + PathDelim + 'journal-1.zsj.20250101-000000.old', 28, Now - 400);
  TouchFile(Data + PathDelim + 'journal-2.zsj.20250101-000000.old', 100, Now - 400);
  Check('BackupDays = 0: nothing expires', ExpireBackups(Dir, Data, 0, Now) = '');
  Gone := ExpireBackups(Dir, Data, 30, Now);
  Check('the two oldest backups before an operation expired',
    not FileExists(Dir + PathDelim + 'zitrostats-20250101-000001-before-reset-map.zsdb') and
    not FileExists(Dir + PathDelim + 'zitrostats-20250101-000002-before-reset-map.zsdb'));
  Check('the five newest backups stay, however old',
    FileExists(Dir + PathDelim + 'zitrostats-20250101-000003-before-reset-map.zsdb') and
    FileExists(Dir + PathDelim + 'zitrostats-20250101-000007-before-reset-map.zsdb'));
  Check('an automatic backup is left to BackupKeep', FileExists(Dir + PathDelim + 'zitrostats-20250101-000000-auto.zsdb'));
  Check('the oldest copy of settings.ini expired, the five newest stay',
    not FileExists(Dir + PathDelim + 'settings-20250101-000001.ini') and
    FileExists(Dir + PathDelim + 'settings-20250101-000002.ini'));
  Check('the trash of an expired backup went, the trash of a kept one stays',
    not DirectoryExists(Dir + PathDelim + 'trash-zitrostats-20250101-000001-before-reset-map') and
    FileExists(Dir + PathDelim + 'trash-zitrostats-20250101-000007-before-reset-map' + PathDelim + '6.zrep'));
  Check('an empty journal moved aside went, one with records stays',
    not FileExists(Data + PathDelim + 'journal-1.zsj.20250101-000000.old') and
    FileExists(Data + PathDelim + 'journal-2.zsj.20250101-000000.old'));
  Check('the names that went are told', (Pos('zitrostats-20250101-000001-before-reset-map.zsdb', Gone) > 0) and
    (Pos('settings-20250101-000001.ini', Gone) > 0) and (Pos('journal-1.zsj.20250101-000000.old', Gone) > 0));
  Check('a second pass removes nothing', ExpireBackups(Dir, Data, 30, Now) = '');
  Json := BackupListJson(Dir, 30, '"engine": "local"');
  Check('the list: newest first, kinds and operations',
    (Pos('{"name": "zitrostats-20250101-000007-before-reset-map.zsdb", "kind": "before", "op": "reset-map"', Json) > 0) and
    (Pos('"kind": "auto"', Json) > 0) and (Pos('"engine": "local"', Json) > 0) and (Pos('"days": 30', Json) > 0));
  Check('the list: the newest never expire, a file that is no snapshot cannot be restored',
    (Pos('"expires": null, "ok": false, "trash": 1}', Json) > 0));
  Check('the list: the copies of settings.ini apart', Pos('"settings": [{"name": "settings-20250101-000006.ini", "kind": "settings"', Json) > 0);
end;

type
  { mysql-primary: the journal goes to the queue of the database, on a disk that can be full }
  TSqlQueue = class
    Full: Boolean;
    Refused: LongInt;
    procedure Take(const Frames: AnsiString);
  end;

var
  Queue: TSqlQueue;

procedure TSqlQueue.Take(const Frames: AnsiString);
begin
  if not Full then
    Exit;
  Inc(Refused);
  raise Exception.Create('the disk is full');
end;

procedure SumUp(const Profiles: TProfilePtrArray; Count: LongInt; out Accounts, Kills, Deaths: Int64);
var
  k: LongInt;
begin
  Accounts := 0;
  Kills := 0;
  Deaths := 0;
  for k := 0 to Count - 1 do
    if Profiles[k] <> nil then
    begin
      Inc(Accounts);
      Inc(Kills, Profiles[k]^.Kills);
      Inc(Deaths, Profiles[k]^.Deaths);
    end;
end;

{ a backup of many accounts, written in portions while the first one kills the last one and two are merged: it holds the
  statistics of the moment it was closed, with every kill and its death, and no account twice }
procedure TestBackupMoment(Id: LongInt; const Where: string);
var
  Ans: AnsiString;
  St: TStoreState;
  Info: TStoreLoadInfo;
  A, K, D, A2, K2, D2: Int64;
  Moves, First, Last: LongInt;
  Busy: Boolean;
begin
  First := 0;
  Moves := 0;
  Decide(Id, 'backupnow', '', '', '');
  repeat
    Locked;
    try
      Busy := Engine.DB.SnapshotActive;
      Last := Engine.DB.ProfileCount - 1;
      if Busy then
      begin
        Inc(Moves);
        Inc(Engine.DB.Profiles[First]^.Kills);
        Engine.DB.Touch(First);
        Inc(Engine.DB.Profiles[Last]^.Deaths);
        Engine.DB.Touch(Last);
        { an account of the first portion goes into one of the last }
        if Moves = 3 then
          Engine.DB.MergeProfile(Last, First + 10, 1000);
      end
      else
        SumUp(Engine.DB.Profiles, Engine.DB.ProfileCount, A, K, D);
    finally
      Unlock;
    end;
    Sleep(5);
  until not Busy;
  Ans := AnswerOf(Id, 20000);
  ClearStoreState(St);
  Check(Format('%s: a backup while the game goes on (%d kills): %s', [Where, Moves, Ans]), (Moves > 3) and (Pos('done: backup saved: ', Ans) = 1) and
    StoreLoadFile(Root + PathDelim + 'backup' + PathDelim + Copy(Ans, 21, MaxInt), St, Info));
  SumUp(St.Profiles, St.ProfileCount, A2, K2, D2);
  Check(Format('... holds one moment: %d accounts, %d kills, %d deaths (%d, %d, %d in it)', [A, K, D, A2, K2, D2]),
    (A = A2) and (K = K2) and (D = D2));
  ClearStoreState(St);
end;

{ what a console command answers }
function Told(const Command, Part: AnsiString): Boolean;
var
  Ev: TZSEvent;
  T0: Int64;
begin
  Drain;
  Console.Clear;
  Ev := NewEvent(zeCommand);
  Ev.S1 := Command;
  Ev.I[0] := SRC_CONSOLE;
  Ev.I[1] := 1;
  Engine.PushEvent(Ev);
  T0 := MonoMs;
  repeat
    Sleep(20);
    Drain;
    Result := Pos(Part, Console.Text) > 0;
  until Result or (MonoMs - T0 > 3000);
end;

function DecideFails(Id: Int64; const Action, Value: AnsiString): Boolean;
begin
  Result := False;
  try
    Decide(Id, Action, '', Value, '');
  except
    Result := True;
  end;
end;

procedure SetQueue(Full: Boolean);
begin
  Locked;
  try
    { something waits for the queue }
    Engine.DB.TouchServer;
    Queue.Full := Full;
  finally
    Unlock;
  end;
end;

{ an automatic backup becomes due while a restore waits for the backup before it: it starts just before the restore }
procedure TestRestoreMeetsBackup;
var
  Ans, Name, Said: AnsiString;
begin
  Decide(935, 'backupnow', '', '', '');
  Name := Copy(AnswerOf(935, 20000), 21, MaxInt);
  Said := Decide(936, 'restore', '', '', Name);
  Locked;
  try
    Engine.Cfg.AutoBackupDays := 1;
    Engine.DB.Server.LastAutoBackup := Now - 3;
  finally
    Unlock;
  end;
  Ans := AnswerOf(936, 20000);
  Check('a restore while an automatic backup starts: ' + Said + ' / ' + Ans, (Pos('ok: a backup first', Said) = 1) and
    (Pos('done: restored ', Ans) = 1));
  Check('... which is not taken for one being written ever after', not Told('/zs_backups plan', 'being written now'));
end;

procedure TestBackupFails;
var
  Ans: AnsiString;
begin
  Locked;
  try
    Engine.DB.TouchServer;
    Queue.Full := True;
    Queue.Refused := 0;
    Engine.Cfg.AutoBackupDays := 1;
    Engine.DB.Server.LastAutoBackup := Now - 3;
  finally
    Unlock;
  end;
  Sleep(1500);
  Check(Format('an automatic backup that cannot start is not tried all the time (%d refused)', [Queue.Refused]),
    (Queue.Refused >= 1) and (Queue.Refused <= 3));
  Check('... and is still due, not being written', Told('/zs_backups plan', 'the next one is due now'));
  Check('a backup of the website that cannot start', DecideFails(940, 'backupnow', '') and
    (AnswerOf(940, 3000) = 'failed: the backup failed: the disk is full'));
  Check('... holds back no other one', DecideFails(941, 'backupnow', ''));
  Check('an operation whose backup cannot start', DecideFails(942, 'playerreset', '1') and
    (AnswerOf(942, 3000) = 'failed: the backup failed (the disk is full), nothing was changed'));
  SetQueue(False);
  Check('there is room again: the next backup is written', Decide(943, 'backupnow', '', '', '') = 'ok: a backup is being written');
  { the disk is full again before it is closed }
  SetQueue(True);
  Ans := AnswerOf(943, 20000);
  Check('... which the disk stops at its end: ' + Ans, (Ans = 'failed: the backup failed: the disk is full') and
    not Engine.Writer.SnapshotActive);
  SetQueue(False);
  Check('... and the one after it', Decide(944, 'backupnow', '', '', '') = 'ok: a backup is being written');
  Ans := AnswerOf(944, 20000);
  Check('... is saved: ' + Ans, Pos('done: backup saved: ', Ans) = 1);
end;

var
  L: TStringList;
  Text, Ans, Name, ReplayPath, TrashName: AnsiString;
  RunAccount, Idx, RunId, NextId, Old, MergeFrom, MergeInto, LostId: LongInt;
  Claims: TAccountClaims;
  R: TClimbRunRec;
  P: PPlayerProfile;
  A: TSeasonArchive;
  Home: AnsiString;
begin
  Home := GetCurrentDir;
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'webops_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
    { paths count from the server's folder (the current one), as on a server }
    L.Add('[General]');
    L.Add('LogPath = logs/');
    L.Add('[Database]');
    L.Add('BackupPath = backup/');
    L.Add('AutoBackupDays = 0');
    L.Add('BackupDays = 30');
    L.Add('[Inactivity]');
    L.Add('Mode = none');
    L.Add('CheckPointsEnabled = 0');
    L.Add('[Seasons]');
    L.Add('Enabled = 1');
    L.Add('SeasonBroadcast = 0');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);
  Console := TStringList.Create;
  Answers := TStringList.Create;
  TestExpiry;

  StartEngine;
  Check('engine ready and writable', Engine.IsReady and not Engine.IsReadOnly);
  Locked;
  try
    Idx := Engine.DB.CreateProfile('Runner', '', 'HW-Runner', '1.1.1.1', 1000);
    Engine.DB.Profiles[Idx]^.Kills := 40;
    Engine.DB.Touch(Idx);
    Idx := Engine.DB.CreateProfile('Gone', '', 'HW-Gone', '2.2.2.2', 1000);
    P := Engine.DB.Profiles[Idx];
    P^.Kills := 7;
    P^.LastPlayedTime := Now - 400;
    RunAccount := P^.ID;
    Engine.DB.Touch(Idx);
    { a run of the account that goes, with its replay }
    R := Default(TClimbRunRec);
    R.AccountId := RunAccount;
    R.MapName := 'climb_Test';
    R.Ticks := 600;
    RunId := Engine.DB.Climb.AddRun(R);
    ReplayPath := Engine.ClimbReplayFile(RunId);
  finally
    Unlock;
  end;
  TouchFile(ReplayPath, 64, Now);

  Check('an unknown account is refused', Pos('refused: no account #99', Decide(10, 'playerreset', '', '99', '')) = 1);
  Check('no answer comes later for a refusal', AnswerOf(10, 300) = '');
  Text := Decide(11, 'playerreset', '', '1', '');
  Check('a player: a backup first', Text = 'ok: a backup first, then the statistics of #1 Runner are reset');
  Check('a second operation while the first runs is refused',
    Pos('refused: another operation is running', Decide(12, 'serverreset', '', '', '')) = 1);
  Ans := AnswerOf(11, 20000);
  Check('the row hears it is done: ' + Ans, Ans = 'done: statistics of #1 Runner were reset');
  Locked;
  try
    Check('the player lost his numbers', Engine.DB.Profiles[Engine.DB.IndexOfId(1)]^.Kills = 0);
  finally
    Unlock;
  end;
  Check('a backup before it', FindFile(Root + PathDelim + 'backup', '*-before-reset-player.zsdb') <> '');

  Check('too few days are refused', Pos('refused: the days must be 30-3650', Decide(13, 'removeolder', '', '10', '')) = 1);
  Text := Decide(14, 'removeolder', '', '365', '');
  Check('inactive accounts: a backup first', Text = 'ok: a backup first, then the accounts inactive for 365 days are removed');
  Ans := AnswerOf(14, 20000);
  Check('done with the number: ' + Ans, Ans = 'done: 1 accounts inactive for 365 days were removed');
  Name := FindFile(Root + PathDelim + 'backup', '*-before-remove-inactive.zsdb');
  TrashName := 'trash-' + ChangeFileExt(Name, '');
  Sleep(300);
  Check('the replay of its run went to the trash of the backup before it',
    not FileExists(ReplayPath) and FileExists(Root + PathDelim + 'backup' + PathDelim + TrashName + PathDelim +
    ExtractFileName(ReplayPath)));

  Text := Decide(15, 'backupnow', '', '', '');
  Check('a manual backup is being written', Text = 'ok: a backup is being written');
  Ans := AnswerOf(15, 20000);
  Check('done with its file: ' + Ans, (Pos('done: backup saved: zitrostats-', Ans) = 1) and (Pos('-manual.zsdb', Ans) > 0));

  { an account made after the backup before the removal }
  Locked;
  try
    Engine.DB.CreateProfile('Later', '', 'HW-Later', '3.3.3.3', 1000);
    NextId := Engine.DB.Server.NextProfileID;
  finally
    Unlock;
  end;
  Check('an unknown backup is refused', Pos('refused: no backup', Decide(16, 'restore', '', '', 'zitrostats-none.zsdb')) = 1);
  Check('a path is refused', Pos('refused: no backup', Decide(16, 'restore', '', '', '..' + PathDelim + Name)) = 1);
  Text := Decide(17, 'restore', '', '', Name);
  Check('a restore: a backup first', Text = 'ok: a backup first, then the statistics are replaced with backup ' + Name);
  Ans := AnswerOf(17, 20000);
  { 7.7.0 (B-04): "done" once the restored state is on the disk, and it says so }
  Check('done: ' + Ans, Ans = 'done: restored 2 accounts from ' + Name + ', saved');
  Locked;
  try
    Check('the removed account is back, the later one is gone',
      Engine.DB.Valid(Engine.DB.IndexOfId(RunAccount)) and not HasName('Later'));
    Check('the numbers given out stay given out', Engine.DB.Server.NextProfileID >= NextId);
  finally
    Unlock;
  end;
  Sleep(300);
  Check('the trashed replay is back', FileExists(ReplayPath));
  { the replay goes to the trash of a newer backup; an older backup that has its run brings it back from there }
  Old := 0;
  repeat
    Text := Decide(18, 'removeolder', '', '365', '');
    if Pos('refused: a save', Text) <> 1 then
      Break;
    Sleep(100);
    Inc(Old);
  until Old > 50;
  Ans := AnswerOf(18, 20000);
  Check('removed again: ' + Ans, Ans = 'done: 1 accounts inactive for 365 days were removed');
  Sleep(300);
  Check('its replay is in the trash again', not FileExists(ReplayPath));
  Name := FindFile(Root + PathDelim + 'backup', '*-before-reset-player.zsdb');
  Old := 0;
  repeat
    Text := Decide(19, 'restore', '', '', Name);
    if Pos('refused: a save', Text) <> 1 then
      Break;
    Sleep(100);
    Inc(Old);
  until Old > 50;
  Ans := AnswerOf(19, 20000);
  Check('an older backup restored: ' + Ans, Ans = 'done: restored 2 accounts from ' + Name + ', saved');
  Sleep(300);
  Check('the replay came back from the trash of the newer backup', FileExists(ReplayPath));
  { a restart right after a restore starts with the restored state (the snapshot of it went to the disk
    before the journal of what came after) }
  Engine.Free;
  Engine := nil;
  StartEngine;
  Locked;
  try
    Check('after a restart: the numbers of the older backup stay', Engine.DB.Valid(Engine.DB.IndexOfId(1)) and
      (Engine.DB.Profiles[Engine.DB.IndexOfId(1)]^.Kills = 40) and Engine.DB.Valid(Engine.DB.IndexOfId(RunAccount)));
  finally
    Unlock;
  end;

  { RSCS after its cleaning: one empty archive (3), season 4 runs, a badge of a season long gone }
  Locked;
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
        Engine.DB.Profiles[Idx]^.SeasonKills := 3;
        Engine.DB.Touch(Idx);
      end;
    P := Engine.DB.Profiles[Engine.DB.IndexOfId(1)];
    SetLength(P^.Badges, 1);
    P^.Badges[0].SeasonId := 2;
    P^.Badges[0].Place := 1;
  finally
    Unlock;
  end;
  Check('a season of another start is refused', Pos('refused: season 3 is not the archive',
    Decide(20, 'seasondel', '', '3', '2026-10-01T00:00:00')) = 1);
  Check('an unknown season is refused', Pos('refused: no archived season 9', Decide(20, 'seasondel', '', '9', '')) = 1);
  Text := Decide(21, 'seasonfix', '', '', '');
  Check('the seasons: a backup first: ' + Text, Pos('ok: a backup first, then 1 archived season(s) removed, the seasons numbered from 1 ' +
    '(the running season 4 is season 1 now)', Text) = 1);
  Ans := AnswerOf(21, 20000);
  Check('done: ' + Ans, Pos('done: seasons: 1 archived season(s) removed', Ans) = 1);
  Locked;
  try
    P := Engine.DB.Profiles[Engine.DB.IndexOfId(1)];
    Check('season 1 runs, no archive, the next one is 2', (Engine.DB.Server.SeasonId = 1) and
      (Engine.DB.Server.NextSeasonId = 2) and (Length(Engine.DB.Seasons) = 0));
    Check('the accounts play season 1 with their numbers', (P^.SeasonId = 1) and (P^.SeasonKills = 3));
    Check('the badge of a season that is gone went', Length(P^.Badges) = 0);
  finally
    Unlock;
  end;
  Check('nothing to fix any more', Pos('refused: the seasons are numbered from 1', Decide(22, 'seasonfix', '', '', '')) = 1);

  Check('the end of another season than the running one is refused', Decide(23, 'seasonend', '', '2', '') =
    'refused: season 2 is not the running season (season 1 runs now)');
  Check('...and one without its number', Decide(23, 'seasonend', '', '', '') = 'refused: no season number');
  Text := Decide(23, 'seasonend', '', '1', '');
  Check('the end of the season: a backup first', Text = 'ok: a backup first, then season 1 ends now and season 2 starts');
  Ans := AnswerOf(23, 20000);
  Check('done: ' + Ans, Ans = 'done: season 1 was ended, season 2 started');
  Locked;
  try
    Check('season 1 archived, season 2 runs', (Length(Engine.DB.Seasons) = 1) and (Engine.DB.Seasons[0].Id = 1) and
      (Engine.DB.Server.SeasonId = 2));
    Text := StartText(Engine.DB.Seasons[0].StartDate);
  finally
    Unlock;
  end;
  Text := Decide(24, 'seasondel', '', '1', Text);
  Check('one archive: a backup first', Pos('ok: a backup first, then 1 archived season(s) removed', Text) = 1);
  Ans := AnswerOf(24, 20000);
  Check('done: ' + Ans, Pos('done: seasons: 1 archived season(s) removed', Ans) = 1);
  Locked;
  try
    Check('no archive, season 1 runs again', (Length(Engine.DB.Seasons) = 0) and (Engine.DB.Server.SeasonId = 1));
  finally
    Unlock;
  end;
  { a restart reads the snapshot before the removal and its journal: the removal is in the journal }
  Engine.Free;
  Engine := nil;
  StartEngine;
  Locked;
  try
    Check('after a restart: the removed archive stays removed', (Length(Engine.DB.Seasons) = 0) and
      (Engine.DB.Server.SeasonId = 1) and (Engine.DB.Server.NextSeasonId = 2));
  finally
    Unlock;
  end;
  { one more archive that stays, then a restart: the store keeps exactly these seasons }
  Check('season 1 ends again', Pos('ok:', Decide(25, 'seasonend', '', '1', '')) = 1);
  Ans := AnswerOf(25, 20000);
  Check('done: ' + Ans, Ans = 'done: season 1 was ended, season 2 started');

  Text := '';
  Old := 0;
  while (Old < 100) and (Pos('"op": "season-end"', Engine.BackupsJson) = 0) do
  begin
    Sleep(50);
    Inc(Old);
  end;
  Check('the list of the backups for the website', (Pos('"kind": "before", "op": "season-end"', Engine.BackupsJson) > 0) and
    (Pos('"kind": "manual"', Engine.BackupsJson) > 0) and (Pos('"engine": "local"', Engine.BackupsJson) > 0));

  Engine.Free;
  Engine := nil;
  StartEngine;
  Locked;
  try
    Check('after a restart: season 2 runs, archive 1 only', (Engine.DB.Server.SeasonId = 2) and
      (Length(Engine.DB.Seasons) = 1) and (Engine.DB.Seasons[0].Id = 1) and (Engine.DB.Server.NextSeasonId = 3));
    Check('after a restart: the accounts in season 2', Engine.DB.Profiles[Engine.DB.IndexOfId(1)]^.SeasonId = 2);
  finally
    Unlock;
  end;
  Check('a decision of [Climb] is still refused without it', Pos('refused: [Climb] is off', Decide(30, 'approve', '', '', '')) = 1);
  { 7.5.3: two accounts in one from the website (Admin -> Server data; a player who moves an account to Steam) }
  Locked;
  try
    Idx := Engine.DB.CreateProfile('OldPc', '', 'HW-OldPc', '4.4.4.4', 1000);
    Engine.DB.Profiles[Idx]^.Kills := 5;
    MergeFrom := Engine.DB.Profiles[Idx]^.ID;
    Engine.DB.Touch(Idx);
    Idx := Engine.DB.CreateProfile('SteamMan', 'S777', 'HW-SteamMan', '5.5.5.5', 1000);
    Engine.DB.Profiles[Idx]^.Kills := 3;
    MergeInto := Engine.DB.Profiles[Idx]^.ID;
    Engine.DB.Touch(Idx);
  finally
    Unlock;
  end;
  Check('merge: two accounts are needed', Decide(920, 'merge', '', '12', '') = 'refused: two accounts are needed');
  Check('merge: an unknown account', Decide(921, 'merge', '', '99>' + IntToStr(MergeInto), '') = 'refused: no account #99');
  Check('merge: the same account twice', Decide(922, 'merge', '', Format('%d>%d', [MergeInto, MergeInto]), '') =
    'refused: the same account twice');
  Check('merge: a Steam account never goes into one without Steam',
    Decide(923, 'merge', '', Format('%d>%d', [MergeInto, MergeFrom]), '') =
    Format('refused: #%d is a Steam account and #%d is not', [MergeInto, MergeFrom]));
  Text := Decide(924, 'merge', '', Format('%d>%d', [MergeFrom, MergeInto]), '');
  Check('merge: a backup first: ' + Text, Text = Format('ok: a backup first, then account #%d OldPc is merged into #%d SteamMan',
    [MergeFrom, MergeInto]));
  Ans := AnswerOf(924, 20000);
  Check('merge: the row hears it is done: ' + Ans, Ans = Format('done: account #%d was merged into #%d', [MergeFrom, MergeInto]));
  Locked;
  try
    Check('merge: the numbers add up in the Steam account, the old one is gone',
      (Engine.DB.Profiles[Engine.DB.IndexOfId(MergeInto)]^.Kills = 8) and not Engine.DB.Valid(Engine.DB.IndexOfId(MergeFrom)));
  finally
    Unlock;
  end;
  Check('merge: a backup before it', FindFile(Root + PathDelim + 'backup', '*-before-merge.zsdb') <> '');

  { 7.26.0: a lost account (/stolen): given back with the code of its report, or the report turned down }
  Locked;
  try
    Idx := Engine.DB.CreateProfile('Vic', '', 'HW-Thief', '9.9.9.9', 1000);
    Engine.DB.Profiles[Idx]^.PassHash := 'of the thief';
    LostId := Engine.DB.Profiles[Idx]^.ID;
    SetLength(Claims, 2);
    for Old := 0 to 1 do
    begin
      Claims[Old] := Default(TAccountClaim);
      Claims[Old].Key := StringOfChar(Chr(Ord('a') + Old), 16);
      Claims[Old].Made := LocalToUtc(Now);
      Claims[Old].First := Claims[Old].Made;
      Claims[Old].Hwid := 'HW-Vic';
      Claims[Old].Net := '1.2.' + IntToStr(Old);
      Claims[Old].Hash := 'of the code';
      Claims[Old].Salt := 'salt';
      Claims[Old].Iterations := 500;
    end;
    WriteClaims(Engine.DB.Profiles[Idx]^, Claims);
    Engine.DB.Touch(Idx);
  finally
    Unlock;
  end;
  { 7.27.0: the player told the rest on the website; meanwhile nobody moves the account into theirs }
  Text := Decide(946, 'accounttold', '', Format('%d:%s', [LostId, StringOfChar('a', 16)]), '', 'website');
  Check('a report told on the website: ' + Text, Text = 'done: the report waits for an admin');
  Check('... one the game does not know', Pos('refused: the game does not know this report', Decide(947, 'accounttold', '',
    Format('%d:%s', [LostId, StringOfChar('c', 16)]), '', 'website')) = 1);
  Locked;
  try
    Claims := ReadClaims(Engine.DB.Profiles[Engine.DB.IndexOfId(LostId)]^, LocalToUtc(Now));
    Check('... the game keeps it', (Length(Claims) = 2) and Claims[0].Told and not Claims[1].Told);
  finally
    Unlock;
  end;
  Text := Decide(949, 'accounttold', '', Format('%d:%s:own', [LostId, StringOfChar('a', 16)]), '', 'website');
  Locked;
  try
    Claims := ReadClaims(Engine.DB.Profiles[Engine.DB.IndexOfId(LostId)]^, LocalToUtc(Now));
    Check('... the account it came from is the player''s too: ' + Text, (Text = 'done: the report waits for an admin') and
      (Claims[0].First < 25570) and (Claims[1].First > 40000));
  finally
    Unlock;
  end;
  Text := Decide(948, 'merge', '', Format('%d>%d', [LostId, MergeInto]), '', 'player:SteamMan');
  Check('a player cannot move a reported account: ' + Text, Text = Format('refused: somebody reported #%d as lost', [LostId]));
  Check('a lost account: none of this number', Decide(940, 'accountback', '', '99999:' + StringOfChar('a', 16), '') = 'refused: no account #99999');
  Text := Decide(941, 'accountback', '', Format('%d:%s', [LostId, StringOfChar('c', 16)]), '');
  Check('a report the game does not know: ' + Text, Text = 'refused: the game does not know this report any more');
  Text := Decide(942, 'accountkeep', '', Format('%d:%s', [LostId, StringOfChar('b', 16)]), '');
  Check('turned down: ' + Text, Text = 'done: the report is closed');
  Check('the game forgot it', Decide(943, 'accountback', '', Format('%d:%s', [LostId, StringOfChar('b', 16)]), '') =
    'refused: the game does not know this report any more');
  Text := Decide(944, 'accountback', '', Format('%d:%s', [LostId, StringOfChar('a', 16)]), '');
  Check('given back at once: ' + Text, Text = Format('done: the account #%d Vic was given back', [LostId]));
  Locked;
  try
    Idx := Engine.DB.IndexOfId(LostId);
    Check('with the password of the report, on the computer it came from', (Engine.DB.Profiles[Idx]^.PassHash = 'of the code') and
      (Engine.DB.Profiles[Idx]^.PassIter = 500) and (Engine.DB.Profiles[Idx]^.ActiveHWID = 'HW-Vic'));
  finally
    Unlock;
  end;
  Check('once only', Decide(945, 'accountback', '', Format('%d:%s', [LostId, StringOfChar('a', 16)]), '') =
    'refused: the game does not know this report any more');
  { a password somebody set from a new network a moment ago; a session that waits for the password is not one that plays }
  Locked;
  try
    Idx := Engine.DB.IndexOfId(LostId);
    Engine.DB.Profiles[Idx]^.PassSetTime := LocalToUtc(Now);
    Engine.DB.Profiles[Idx]^.NetSince := LocalToUtc(Now) - 1;
  finally
    Unlock;
  end;
  { 7.28.0: its owner answers an e-mail first, so without a confirmed address a player moves nothing }
  Text := Decide(959, 'merge', 'known', Format('%d>%d', [LostId, MergeInto]), '', 'player:SteamMan');
  Check('a player does not move an account without a confirmed address: ' + Text,
    Text = Format('refused: #%d has no confirmed e-mail address', [LostId]));
  Locked;
  try
    Idx := Engine.DB.IndexOfId(LostId);
    Engine.DB.Profiles[Idx]^.Email := 'vic@example.com';
    Engine.DB.Profiles[Idx]^.EmailVerified := True;
  finally
    Unlock;
  end;
  Text := Decide(949, 'merge', '', Format('%d>%d', [LostId, MergeInto]), '', 'player:SteamMan');
  Check('a player does not move an account with a new password: ' + Text, Pos(Format('refused: the password of #%d is new, it can move from ',
    [LostId]), Text) = 1);
  Text := Decide(950, 'merge', 'known', Format('%d>%d', [LostId, MergeInto]), '', 'player:SteamMan');
  Check('... one the website knows there does: ' + Text, Pos('ok: a backup first', Text) = 1);
  Check('... and it is done', Pos('done: account #', AnswerOf(950, 20000)) = 1);

  Locked;
  try
    for Idx := 1 to 4000 do
      Engine.DB.CreateProfile('Extra' + IntToStr(Idx), '', 'HW-Extra' + IntToStr(Idx), '6.6.6.6', 1000);
  finally
    Unlock;
  end;
  TestBackupMoment(930, 'files');
  TestRestoreMeetsBackup;
  { a failed or dropped snapshot holds the next one off for a minute: a new start for the next scenes }
  Engine.Free;
  Engine := nil;
  StartEngine;
  Queue := TSqlQueue.Create;
  Locked;
  try
    Engine.DB.FlushJournal(Engine.Writer, True);
    Engine.Writer.JournalSink := @Queue.Take;
  finally
    Unlock;
  end;
  TestBackupMoment(931, 'SQL journal');
  TestBackupFails;

  Engine.Free;
  Engine := nil;

  L := TStringList.Create;
  try
    L.LoadFromFile(Root + PathDelim + 'logs' + PathDelim + 'audit.log');
    Check('audit.log keeps the operations', (Pos('web:Admin: statistics of #1 Runner were reset', L.Text) > 0) and
      (Pos('web:Admin: restored 2 accounts from', L.Text) > 0) and (Pos('web:Admin: season 1 was ended', L.Text) > 0));
  except
    Check('audit.log keeps the operations', False);
  end;
  L.Free;
  Console.Free;
  Answers.Free;
  SetCurrentDir(Home);
  DeleteTree(Root);
  WriteLn;
  if Failures = 0 then
    WriteLn('All web operation tests passed.')
  else
    WriteLn(Failures, ' web operation test(s) FAILED.');
  if Failures > 0 then
    Halt(1);
end.
