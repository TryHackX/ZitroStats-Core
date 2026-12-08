program test_webreset;

{ 7.4.0: the website resets the statistics of a map, or of all maps (ClimbWebDecision 'mapreset' and
  'mapsreset', TZSEngine.WebMapReset), on every server: [Climb] off here. A backup is written first, as
  after /yes, then the map loses its counters and the records of its players, the other maps keep
  theirs, the admins and audit.log hear it; an unknown map and a second request while the first runs are
  refused. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_db, zs_matrix, zs_engine;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Root: AnsiString;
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

procedure Drain;
var
  A: TZSAction;
begin
  while Engine.PopAction(A) do
    if A.Kind in [ACT_WRITELN, ACT_CONSOLE] then
      Console.Add(Format('%d|%s', [A.Slot, A.Text]));
end;

function WaitFor(const Part: AnsiString; Ms: Int64): Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    Drain;
    if Pos(Part, Console.Text) > 0 then
      Exit(True);
    Sleep(20);
  until MonoMs - T0 > Ms;
  Result := False;
end;

{ a decision of the website, as the copy hands it to the engine (under its lock) }
function Decide(const Action, Map: AnsiString): AnsiString;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.ClimbWebDecision(0, Action, 'Admin', '', Map, '');
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ a map with numbers and a player's record on it }
procedure MkMap(const Map: AnsiString; Kills, Plays: LongInt);
var
  M, P: LongInt;
  R: PPlayerMapStats;
begin
  M := Engine.DB.FindMap(Map, True);
  Engine.DB.Maps[M].Kills := Kills;
  Engine.DB.Maps[M].ActiveMapPlays := Plays;
  Engine.DB.Maps[M].FlagsScore := 3;
  Engine.DB.TouchMap(M);
  if Engine.DB.ProfileCount = 0 then
    P := Engine.DB.CreateProfile('Runner', '', 'HW-Runner', '1.1.1.1', 1000)
  else
    P := 0;
  R := Engine.DB.PM.Items[Engine.DB.PM.Obtain(Engine.DB.Profiles[P]^.ID, Engine.DB.PM.MapNumber(Map, True), Engine.DB.NowValue)];
  R^.Kills := Kills;
end;

function MapKills(const Map: AnsiString): LongInt;
var
  M: LongInt;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    M := Engine.DB.FindMap(Map, False);
    if M < 0 then
      Result := -1
    else
      Result := Engine.DB.Maps[M].Kills + Engine.DB.Maps[M].ActiveMapPlays + Engine.DB.Maps[M].FlagsScore;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

function PlayerRecords(const Map: AnsiString): LongInt;
var
  k, N: LongInt;
begin
  Result := 0;
  EnterCriticalSection(Engine.StateLock);
  try
    N := Engine.DB.PM.MapNumber(Map, False);
    for k := 0 to Engine.DB.PM.Places - 1 do
      if (N >= 0) and (Engine.DB.PM.Items[k] <> nil) and (Engine.DB.PM.Items[k]^.MapNo = N) then
        Inc(Result);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

function Backups: LongInt;
var
  SR: TSearchRec;
begin
  Result := 0;
  if FindFirst(Root + PathDelim + 'backup' + PathDelim + '*before-reset*', faAnyFile, SR) = 0 then
  begin
    repeat
      Inc(Result);
    until FindNext(SR) <> 0;
    FindClose(SR);
  end;
end;

var
  L: TStringList;
  T0: Int64;
  Text, Home: AnsiString;
begin
  Home := GetCurrentDir;
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'webreset_tmp');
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
    L.Add('[Inactivity]');
    L.Add('Mode = none');
    L.Add('CheckPointsEnabled = 0');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);
  Console := TStringList.Create;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 20000) do
    Sleep(10);
  Check('engine ready and writable', Engine.IsReady and not Engine.IsReadOnly);

  EnterCriticalSection(Engine.StateLock);
  try
    MkMap('ctf_Ash', 40, 5);
    MkMap('ctf_Laos', 70, 9);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('two maps with numbers', (MapKills('ctf_Ash') = 48) and (MapKills('ctf_Laos') = 82));

  Check('an unknown map is refused', Pos('refused: no statistics of map ctf_None', Decide('mapreset', 'ctf_None')) = 1);
  Text := Decide('mapreset', 'ctf_ash');
  Check('a map: a backup first (the name as the statistics have it)',
    Text = 'ok: a backup first, then the statistics of map ctf_Ash are reset');
  Check('a second request while the first runs is refused', Pos('refused: another operation is running', Decide('mapsreset', '')) = 1);
  Check('the admins hear it is done', WaitFor('statistics of map ctf_Ash were reset', 20000));
  Check('the map lost its numbers, the other kept them', (MapKills('ctf_Ash') = 0) and (MapKills('ctf_Laos') = 82));
  Check('the records of its players went, the other map''s stayed', (PlayerRecords('ctf_Ash') = 0) and (PlayerRecords('ctf_Laos') = 1));
  Check('a backup before the reset', Backups = 1);
  Check('the console says who asked', Pos('(website, web:Admin)', Console.Text) > 0);

  Text := Decide('mapsreset', '');
  Check('all maps: a backup first', Text = 'ok: a backup first, then the statistics of all maps are reset');
  Check('all maps reset', WaitFor('all map statistics were reset', 20000) and (MapKills('ctf_Laos') = 0) and (PlayerRecords('ctf_Laos') = 0));
  Check('a second backup', Backups = 2);
  Check('a decision of [Climb] is still refused without it', Pos('refused: [Climb] is off', Decide('approve', '')) = 1);

  Engine.Free;
  L := TStringList.Create;
  try
    L.LoadFromFile(Root + PathDelim + 'logs' + PathDelim + 'audit.log');
    Check('audit.log keeps both', (Pos('web:Admin: statistics of map ctf_Ash were reset', L.Text) > 0) and
      (Pos('web:Admin: all map statistics were reset', L.Text) > 0));
  except
    Check('audit.log keeps both', False);
  end;
  L.Free;
  Console.Free;
  SetCurrentDir(Home);
  DeleteTree(Root);
  WriteLn;
  if Failures = 0 then
    WriteLn('All web reset tests passed.')
  else
    WriteLn(Failures, ' web reset test(s) FAILED.');
  if Failures > 0 then
    Halt(1);
end.
