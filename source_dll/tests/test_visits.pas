program test_visits;

{ The visits of the players (zs_engine_visits.inc) and the maps an empty climb server waits on ([Climb] WelcomeMaps,
  zs_engine_climb.inc), through the engine: the line for a player whose game had to fetch the new map, the file
  short-visits.log and its trimming, the event "players" of the webhook, and the map changes of a server without
  players. The engine posts with curl: this program stands in for it (its own path in [Mail] CurlPath) and keeps the
  body of every post. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_config, zs_fileio, zs_maps, zs_engine, zs_live, zs_export, zs_fightlog;

const
  FETCHED = 'Your game had to fetch this map, so it reconnected.';
  ZIP = 'Starter maps in one ZIP: https://maps.example.org/starter.zip';
  BASE_SETTINGS = '[MySQL]'#10'Engine = local'#10'[MapVote]'#10'GapSeconds = 0'#10'BlockAfterChangeSeconds = 0'#10;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  CurTick: LongInt;
  Acts: TStringList;
  Base, Root: AnsiString;

procedure Check(const Name: string; Ok: Boolean);
var
  k: LongInt;
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    for k := 0 to Acts.Count - 1 do
      WriteLn('       > ', Acts[k]);
    Inc(Failures);
  end;
end;

{ ---------------- this program as curl ---------------- }

function PostsFile: AnsiString;
begin
  Result := ParamStr(0) + '.posts';
end;

procedure TakePost;
var
  k: LongInt;
  Line, Body: AnsiString;
begin
  while not Eof(Input) do
    ReadLn(Input, Line);
  for k := 1 to ParamCount do
    if (Copy(ParamStr(k), 1, 1) = '@') and ReadWholeFile(Copy(ParamStr(k), 2, MaxInt), Body) then
      AppendToFile(PostsFile, Body + LineEnding);
end;

{ the posts so far, waiting for this many at most some seconds }
function Posts(Expected: LongInt): TStringList;
var
  T0: Int64;
begin
  Result := TStringList.Create;
  T0 := MonoMs;
  repeat
    if FileExists(PostsFile) then
      try
        Result.LoadFromFile(PostsFile);
      except
      end;
    if Result.Count >= Expected then
      Exit;
    Sleep(20);
  until MonoMs - T0 > 10000;
end;

{ exactly so many posts, the last one with this body }
function Posted(Expected: LongInt; const Body: AnsiString): Boolean;
var
  L: TStringList;
begin
  L := Posts(Expected);
  try
    Result := (L.Count = Expected) and (L[L.Count - 1] = Body);
    if not Result then
      WriteLn('       posts: ', L.Count, ', wanted ', Expected, ': ', Body, LineEnding, L.Text);
  finally
    L.Free;
  end;
end;

{ ---------------- the engine ---------------- }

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

{ the events are in and answered; Acts: "kind|slot|p1|text" of everything the engine asked for since it was cleared }
procedure Step;
var
  T0: Int64;
  A: TZSAction;
begin
  T0 := MonoMs;
  while (Engine.Processed < Pushed) and (MonoMs - T0 < 30000) do
    Sleep(1);
  Sleep(30);
  while Engine.PopAction(A) do
    Acts.Add(Format('%d|%d|%d|%s', [A.Kind, A.Slot, A.P1, A.Text]));
end;

procedure TickEv(Paused: Boolean = False);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeTick);
  Ev.I[4] := 600;
  Ev.I[5] := GS_CTF;
  Ev.I[6] := Ord(Paused);
  Push(Ev);
end;

{ so many seconds of the game }
procedure Pass(Seconds: LongInt; Paused: Boolean = False);
var
  k: LongInt;
begin
  for k := 1 to Seconds do
  begin
    Inc(CurTick, TICKS_PER_SECOND);
    TickEv(Paused);
  end;
  Step;
end;

{ any state but 0: he plays without Steam }
procedure SteamAnswers(Slot: LongInt; const Steam: AnsiString = '');
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSteamAuth);
  Ev.Slot := Slot;
  Ev.S1 := Steam;
  Ev.I[0] := Ord(Steam = '');
  Push(Ev);
end;

procedure Join(Slot: LongInt; const Name, Computer: AnsiString; Team: LongInt; const Steam: AnsiString = '';
  Known: Boolean = True);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := Computer;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  { the demo recorder of the server }
  if Computer = '' then
    Ev.S4 := '0.0.0.0';
  Ev.I[0] := Team;
  Ev.I[1] := 1;
  Push(Ev);
  if Known then
    SteamAnswers(Slot, Steam);
end;

procedure Leave(Slot: LongInt; Kicked: Boolean = False);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeLeave);
  Ev.Slot := Slot;
  Ev.I[0] := Ord(Kicked);
  Push(Ev);
end;

procedure Team(Slot, Number: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeTeam);
  Ev.Slot := Slot;
  Ev.I[0] := Number;
  Push(Ev);
end;

procedure Spawn(Slot: LongInt; X: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSpawn);
  Ev.Slot := Slot;
  Ev.I[0] := 255;
  Ev.I[1] := 255;
  Ev.F[0] := X;
  Push(Ev);
end;

procedure Sample(Slot: LongInt; X, Y: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSample);
  Ev.Slot := Slot;
  Ev.I[0] := EF_A_ALIVE;
  Ev.I[1] := 255;
  Ev.F[0] := X;
  Ev.F[1] := Y;
  Push(Ev);
end;

procedure Climb(Slot, Kind: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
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

procedure MapList(const Names: AnsiString; Current: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapList);
  Ev.I[1] := Current;
  Ev.I[2] := MAPLIST_START;
  Ev.S1 := Names;
  Push(Ev);
end;

procedure MapBefore(const Next: AnsiString; TimeLeft: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapBefore);
  Ev.S1 := Next;
  Ev.I[4] := TimeLeft;
  Push(Ev);
end;

procedure MapAfter(const Name: AnsiString; Flags: LongInt = 0);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := GS_CTF;
  Ev.I[1] := 10;
  Ev.I[2] := 10;
  Ev.I[3] := Flags;
  Push(Ev);
end;

{ the server announces the next map, five seconds later it runs; TimeLeft 0: the time of the old map was over }
procedure ChangeMap(const Name: AnsiString; TimeLeft: LongInt = 300);
begin
  MapBefore(Name, TimeLeft);
  Pass(5);
  MapAfter(Name);
  Step;
end;

{ ... and runs for a minute }
procedure ArriveAt(const Name: AnsiString);
begin
  ChangeMap(Name);
  Pass(60);
end;

function Count(Kind, Slot: LongInt; const Text: AnsiString): LongInt;
var
  k: LongInt;
  Head: AnsiString;
begin
  Result := 0;
  Head := Format('%d|%d|', [Kind, Slot]);
  for k := 0 to Acts.Count - 1 do
    if (Copy(Acts[k], 1, Length(Head)) = Head) and (Pos(Text, Acts[k]) > 0) then
      Inc(Result);
end;

function Heard(Slot: LongInt; const Text: AnsiString): LongInt;
begin
  Result := Count(ACT_CONSOLE, Slot, Text);
end;

function Written(const Text: AnsiString): LongInt;
begin
  Result := Count(ACT_WRITELN, 0, Text);
end;

procedure StartServer(const Name, Settings: AnsiString);
var
  T0: Int64;
begin
  Root := Base + Name;
  ForceDirectories(Root + '/scripts/zs');
  WriteFileAtomic(Root + '/scripts/zs/settings.ini', BASE_SETTINGS + Settings, False);
  SetCurrentDir(Root);
  Acts.Clear;
  Pushed := 0;
  Engine := TZSEngine.Create(Root + PathDelim + 'scripts' + PathDelim + 'zs');
  Engine.Start;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 20000) do
    Sleep(5);
  Check(Name + ': the engine is ready', Engine.IsReady);
end;

function LogFile: AnsiString;
begin
  Result := Root + '/logs/zitrostats/short-visits.log';
end;

{ the last lines of short-visits.log without their times, the newest first; Total: how many it has }
function LogLine(FromEnd: LongInt; out Total: LongInt): AnsiString;
var
  L: TStringList;
  T0: Int64;
begin
  T0 := MonoMs;
  while not Engine.IO.Idle and (MonoMs - T0 < 10000) do
    Sleep(5);
  Result := '';
  L := TStringList.Create;
  try
    if FileExists(LogFile) then
      L.LoadFromFile(LogFile);
    Total := L.Count;
    if FromEnd < L.Count then
      Result := Copy(L[L.Count - 1 - FromEnd], 22, MaxInt);
  finally
    L.Free;
  end;
end;

function Logged(const Line: AnsiString; FromEnd: LongInt = 0): Boolean;
var
  Total: LongInt;
  Got: AnsiString;
begin
  Got := LogLine(FromEnd, Total);
  Result := Got = Line;
  if not Result then
    WriteLn('       in the log: ', Got);
end;

function LogCount: LongInt;
begin
  LogLine(0, Result);
end;

{ ---------------- the settings ---------------- }

procedure TestSettings;
var
  C: TZSConfig;
  W: TStringList;
  Path: AnsiString;
begin
  Path := Base + 'visits.ini';
  W := TStringList.Create;
  try
    SetConfigDefaults(C);
    Check('defaults: every part of it is off, the times stand ready', (C.ShortVisitDays = 0) and (C.StarterMapsUrl = '') and
      (C.ClimbWelcomeMaps = '') and (C.ClimbWelcomeMinutes = 5) and (Pos('players', C.WebhookEvents) = 0) and
      (C.WebhookPlayersAfter = 60) and (C.WebhookPlayersPause = 120) and (C.WebhookPlayersIgnore = '') and
      not C.WebhookPlayersNames and (C.WebhookServerAddress = ''));
    WriteFileAtomic(Path, '[General]'#10'ShortVisitDays = 400'#10'[Webhook]'#10'PlayersIgnore = #12, 34 Nick'#10 +
      'PlayersNames = 1'#10'ServerAddress =  soldat://play.example.org '#10'[Climb]'#10'WelcomeMaps = a, b'#10, False);
    LoadConfigFile(Path, C, W);
    Check('the values as the file says them, the account numbers in a row', (C.WebhookPlayersIgnore = ',12,34,') and
      C.WebhookPlayersNames and (C.WebhookServerAddress = 'soldat://play.example.org') and (C.ClimbWelcomeMaps = 'a, b'));
    Check('365 days at most, and a nickname is no account number: both said', (C.ShortVisitDays = 365) and (W.Count = 2) and
      (Pos('shortvisitdays=400 is out of range', W[0]) > 0) and
      (Pos('playersignore: Nick is not the number of an account', W[1]) > 0));
  finally
    W.Free;
  end;
end;

{ ---------------- the player whose game fetched the map ---------------- }

procedure TestFetched;
var
  k, Welcome, Line: LongInt;
begin
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Join(2, 'Bob', 'HW-B', TEAM_BRAVO);
  Pass(60);
  ChangeMap('ctf_Run');
  Pass(3);
  Leave(2);
  Pass(40);
  Acts.Clear;
  Join(2, 'Bob', 'HW-B', TEAM_SPEC);
  Pass(2);
  Check('back, but not in a team yet: nothing', Heard(2, FETCHED) = 0);
  Team(2, TEAM_BRAVO);
  Pass(1);
  Welcome := -1;
  Line := -1;
  for k := 0 to Acts.Count - 1 do
    if Pos('Welcome Bob!', Acts[k]) > 0 then
      Welcome := k
    else if Pos(FETCHED, Acts[k]) > 0 then
      Line := k;
  Check('he dropped out after a map change and is back: he reads why, with the address of the maps, after the welcome',
    (Heard(2, FETCHED) = 1) and (Heard(2, ZIP) = 1) and (Welcome >= 0) and (Line > Welcome));
  Pass(30);
  Check('... once', (Heard(2, FETCHED) = 1) and (Heard(1, FETCHED) = 0));

  ChangeMap('ctf_Ash');
  Leave(2);
  Pass(10);
  Acts.Clear;
  Join(2, 'Bob', 'HW-B', TEAM_BRAVO);
  Pass(2);
  Check('the same again: not a second time', (Heard(2, 'Welcome Bob!') = 1) and (Heard(2, FETCHED) = 0));

  { the limits: 25 seconds after the change, 2 minutes away }
  Join(3, 'Carl', 'HW-C', TEAM_ALPHA);
  Join(4, 'Dan', 'HW-D', TEAM_ALPHA);
  Pass(60);
  ChangeMap('ctf_Run');
  Pass(24);
  Leave(4);
  Pass(2);
  Leave(3);
  Pass(10);
  Acts.Clear;
  Join(3, 'Carl', 'HW-C', TEAM_ALPHA);
  Pass(109);
  Join(4, 'Dan', 'HW-D', TEAM_ALPHA);
  Pass(2);
  Check('he left 26 s after the change: nothing', (Heard(3, 'Welcome Carl!') = 1) and (Heard(3, FETCHED) = 0));
  Check('he came back after 121 s: nothing', (Heard(4, 'Welcome Dan!') = 1) and (Heard(4, FETCHED) = 0));

  { between the announcement and the new map; a kick; the name alone; the account alone }
  Join(5, 'Eve', 'HW-E', TEAM_ALPHA);
  Join(6, 'Fay', 'HW-F', TEAM_ALPHA);
  Join(7, 'Gus', 'HW-G', TEAM_ALPHA);
  Join(8, 'Hal', 'HW-H', TEAM_ALPHA, 'S9001');
  Pass(2);
  EnterCriticalSection(Engine.StateLock);
  try
    { something worth keeping: the account of a short visit goes otherwise }
    Engine.DB.Profiles[Engine.Identity.ProfileIndex(8)]^.Kills := 3;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  MapBefore('ctf_Ash', 300);
  Pass(2);
  Leave(5);
  Pass(3);
  MapAfter('ctf_Ash');
  Pass(1);
  Leave(6, True);
  Leave(7);
  Leave(8);
  Pass(5);
  Acts.Clear;
  Join(5, 'Eve', 'HW-E', TEAM_ALPHA);
  Join(6, 'Fay', 'HW-F', TEAM_ALPHA);
  Join(7, 'Gus', 'HW-X', TEAM_ALPHA);
  Join(8, 'Harry', 'HW-Y', TEAM_ALPHA, 'S9001');
  Join(9, 'August', 'HW-G', TEAM_ALPHA);
  Pass(3);
  Check('he left before the announced map was there: he reads it', Heard(5, FETCHED) = 1);
  Check('he was kicked: nothing', (Heard(6, 'Welcome Fay!') = 1) and (Heard(6, FETCHED) = 0));
  Check('somebody else of the same name: nothing', (Heard(7, 'Welcome Gus!') = 1) and (Heard(7, FETCHED) = 0));
  Check('the same account on another computer: he reads it', Heard(8, FETCHED) = 1);
  Check('the same computer with another name: he reads it', Heard(9, FETCHED) = 1);

  { no map change near, and no address }
  Pass(60);
  Leave(6);
  Pass(5);
  Acts.Clear;
  Join(6, 'Fay', 'HW-F', TEAM_ALPHA);
  Pass(2);
  Check('left and back without a map change: nothing', Heard(6, FETCHED) = 0);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.StarterMapsUrl := '';
  LeaveCriticalSection(Engine.StateLock);
  ChangeMap('ctf_Run');
  Leave(6);
  Pass(5);
  Acts.Clear;
  Join(6, 'Fay', 'HW-F', TEAM_ALPHA);
  Pass(2);
  Check('without StarterMapsUrl the first line alone', (Heard(6, FETCHED) = 1) and (Heard(6, 'ZIP') = 0));
  for k := 1 to 9 do
    Leave(k);
  Pass(1);
end;

{ ---------------- short-visits.log ---------------- }

procedure TestShortVisits;
var
  n: LongInt;
begin
  Check('ShortVisitDays = 0: no file so far', not FileExists(LogFile));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ShortVisitDays := 60;
  LeaveCriticalSection(Engine.StateLock);
  ChangeMap('ctf_Ash');
  Pass(60);

  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(180);
  Join(2, 'Bob', 'HW-B', TEAM_SPEC);
  Pass(12);
  Leave(2);
  Step;
  Check('a visit of 12 s, not even in a team', Logged('CTF | ctf_Ash | 12 s | joined | others in teams: 1 | left | Bob') and
    (LogCount = 1));
  Pass(40);
  Join(2, 'Bob', 'HW-B', TEAM_SPEC);
  Pass(2);
  Check('back within a minute: the seconds', Logged('CTF | back after 40 s | Bob') and (LogCount = 2));
  Team(2, TEAM_BRAVO);
  Pass(8);
  Leave(2);
  Step;
  Check('chose a team', Logged('CTF | ctf_Ash | 10 s | chose a team | others in teams: 1 | left | Bob'));
  Pass(150);
  Join(2, 'Bobby', 'HW-B', TEAM_BRAVO);
  Spawn(2, 100);
  Sample(2, 100, 0);
  Sample(2, 110, 60);
  Pass(5);
  Check('back after minutes, under the name of now', Logged('CTF | back after 2 min | Bobby'));
  Leave(2);
  Step;
  Check('spawned: the fall to the ground is no move', Logged('CTF | ctf_Ash | 5 s | spawned | others in teams: 1 | left | Bobby'));
  Pass(601);
  n := LogCount;
  Join(2, 'Bob', 'HW-B', TEAM_BRAVO);
  Pass(1);
  Check('more than 10 minutes later he is not back any more', LogCount = n);
  Spawn(2, 100);
  Sample(2, 110, 0);
  Sample(2, 130, 0);
  ChangeMap('ctf_Run');
  Pass(10);
  Leave(2);
  Step;
  Check('moved, and the map had just changed',
    Logged('CTF | ctf_Run | 16 s | moved | others in teams: 1 | left at a map change | Bob'));
  Pass(30);
  Join(2, 'Bob', 'HW-B', TEAM_BRAVO);
  Pass(20);
  Leave(2, True);
  Step;
  Check('kicked', Logged('CTF | ctf_Run | 20 s | chose a team | others in teams: 1 | kicked | Bob') and
    Logged('CTF | back after 30 s | Bob', 1));

  { 3 minutes are no short visit; the demo recorder is no visitor }
  n := LogCount;
  Leave(1);
  Step;
  Check('a longer visit is not written', LogCount = n);
  Join(3, 'Carl', 'HW-C', TEAM_ALPHA);
  Join(4, 'Demo Recorder', '', TEAM_SPEC);
  Pass(170);
  Leave(4);
  Pass(10);
  Leave(3);
  Step;
  Check('3 minutes are none either, nor is the demo recorder', LogCount = n);

  { a restarted script sends the map and everybody who is there again: their visits did not begin now }
  Join(5, 'Eve', 'HW-E', TEAM_ALPHA);
  Pass(400);
  Join(7, 'Gus', 'HW-7', TEAM_ALPHA);
  Pass(20);
  MapAfter('ctf_Run', MF_RUNNING);
  Join(5, 'Eve', 'HW-E', TEAM_ALPHA);
  Join(7, 'Gus', 'HW-7', TEAM_ALPHA);
  Pass(30);
  Check('a restarted script ends no visit', LogCount = n);
  Leave(5);
  Leave(7);
  Step;
  Check('... and starts none', LogCount = n);
  Join(6, 'A|b'#10'c', 'HW-6', TEAM_SPEC);
  Pass(1);
  Leave(6);
  Step;
  Check('a name comes last and stays on the line', Logged('CTF | ctf_Run | 1 s | joined | others in teams: 0 | left | A|b?c') and
    (LogCount = n + 1));
end;

{ the file of an earlier run, cut at the start: 60 days stay }
procedure TestTrim;
var
  Total: LongInt;
  T0: Int64;

  function Day(Ago: LongInt): AnsiString;
  begin
    Result := FormatDateTime('yyyy-mm-dd', Date - Ago);
  end;

begin
  Root := Base + 'visits_trim';
  ForceDirectories(Root + '/logs/zitrostats');
  WriteFileAtomic(LogFile, Day(400) + ' 10:00:00  one'#13#10 + Day(61) + ' 23:59:59  two'#10 + Day(60) + ' 00:00:01  three'#10 +
    Day(0) + ' 00:00:00  four'#10, False);
  StartServer('visits_trim', '[General]'#10'ShortVisitDays = 60'#10);
  T0 := MonoMs;
  while (LogCount <> 2) and (MonoMs - T0 < 10000) do
    Sleep(50);
  Check('the lines older than 60 days are gone, the others stand as they were', (LogLine(1, Total) = 'three') and
    (Total = 2) and (LogLine(0, Total) = 'four') and not FileExists(LogFile + '.tmp'));
  FreeAndNil(Engine);
end;

{ a server that saves nothing (here: a ServerID that is none): no line of the log goes, no fight is noted, and only who
  plays is news }
procedure TestNothingSaved;
var
  Events: TStringArray;
  k: LongInt;
  Wanted: AnsiString;
begin
  Root := Base + 'visits_none';
  ForceDirectories(Root + '/logs/zitrostats');
  WriteFileAtomic(LogFile, '2020-01-02 10:00:00  one'#10, False);
  StartServer('visits_none', '[General]'#10'ShortVisitDays = 60'#10'[MySQL]'#10'Engine = mysql'#10'Port = 1'#10 +
    'ServerID = 0'#10'[FightLog]'#10'Enabled = 1'#10'[Webhook]'#10'Enabled = 1'#10'Url = http://127.0.0.1:9/hook'#10 +
    'Events = season, record, match, export, players'#10);
  Sleep(2100);
  Check('nothing is saved: the old lines stay in the log', Engine.IsReadOnly and (LogCount = 1));
  Events := SplitWords('season record match export players');
  Wanted := '';
  for k := 0 to High(Events) do
    if WebhookWanted(Engine, Events[k]) then
      Wanted := Wanted + Events[k] + ' ';
  Check('... only the players are news: ' + Wanted, Wanted = 'players ');
  Check('... the fights go nowhere', FlServerOn(Engine.Cfg) and not Engine.FightLogActive);
  FreeAndNil(Engine);
end;

{ ---------------- the webhook: somebody plays ---------------- }

procedure TestPlayers;
const
  HEAD = '{"content": "';
  TAIL = '", "allowed_mentions": {"parse": []}}';
var
  Own: LongInt;

  procedure Setting(const Events, Format: AnsiString; Names: Boolean; const Ignore: AnsiString);
  begin
    EnterCriticalSection(Engine.StateLock);
    Engine.Cfg.WebhookEvents := Events;
    Engine.Cfg.WebhookFormat := Format;
    Engine.Cfg.WebhookPlayersNames := Names;
    Engine.Cfg.WebhookPlayersIgnore := Ignore;
    LeaveCriticalSection(Engine.StateLock);
  end;

begin
  { nobody asks for the event by default: the engine has the address and the switch from its start }
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(100);
  Leave(1);
  Pass(5);
  Setting('season, players', 'discord', False, '');

  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(50);
  Leave(1);
  Join(2, 'Bob', 'HW-B', TEAM_SPEC);
  Pass(200);
  Team(2, TEAM_BRAVO);
  Pass(59);
  Team(2, TEAM_SPEC);
  Pass(10);
  { neither the visit of 50 s, nor the spectator, nor 59 s in a team }
  Team(2, TEAM_BRAVO);
  Pass(61);
  Check('a minute in a team on an empty server: one message, and none before it',
    Posted(1, HEAD + 'CTF: 1 player on ctf\\_Run. Join: soldat://play.example.org:23073' + TAIL));

  { the same awakening, the next one within the pause, the next one after it }
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(300);
  Leave(1);
  Leave(2);
  Pass(60);
  Setting('players', 'json', True, '');
  Join(1, '*Ann*', 'HW-A', TEAM_ALPHA);
  Pass(120);
  Leave(1);
  Pass(120 * 60);
  Join(1, '*Ann*', 'HW-A', TEAM_ALPHA);
  Join(2, 'B"ob', 'HW-B', TEAM_BRAVO);
  Pass(61);
  Check('none in the pause of 120 minutes, then the next: as JSON with the names', Posted(2, '{"event": "players", ' +
    '"server": "CTF", "map": "ctf_Run", "count": 2, "names": ["*Ann*", "B\"ob"], "address": "soldat://play.example.org:23073"}'));
  Leave(1);
  Leave(2);
  Pass(1);

  { the script starts again while somebody plays, once with an account known only later; the pause is over each time }
  Pass(130 * 60);
  MapAfter('ctf_Run', MF_RUNNING);
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(200);
  Leave(1);
  Pass(1);
  MapAfter('ctf_Run', MF_RUNNING);
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA, '', False);
  Pass(3);
  SteamAnswers(1);
  Pass(200);
  Leave(1);
  Pass(1);
  Setting('players', 'discord', False, '');
  Join(2, 'Bob', 'HW-B', TEAM_ALPHA);
  Pass(61);
  Check('whoever plays when the script starts is no news, the next one is',
    Posted(3, HEAD + 'CTF: 1 player on ctf\\_Run. Join: soldat://play.example.org:23073' + TAIL));
  Leave(2);
  Pass(1);

  { the owner alone calls nobody; a second player does }
  Join(3, 'Own', 'HW-O', TEAM_ALPHA);
  Pass(2);
  EnterCriticalSection(Engine.StateLock);
  Own := Engine.DB.Profiles[Engine.Identity.ProfileIndex(3)]^.ID;
  Engine.DB.Profiles[Engine.Identity.ProfileIndex(3)]^.ClimbAttempts := 1;   { his account stays when he leaves }
  Engine.Cfg.WebhookServerAddress := '';
  LeaveCriticalSection(Engine.StateLock);
  Setting('players', 'discord', True, ',99999,' + IntToStr(Own) + ',');
  Pass(130 * 60);
  Join(1, '@every*one', 'HW-A', TEAM_ALPHA);
  Pass(61);
  Check('an account of PlayersIgnore is nobody until somebody else plays; no address: it is left out',
    Posted(4, HEAD + 'CTF: 2 players on ctf\\_Run (@every\\*one, Own).' + TAIL));
  Leave(1);
  Leave(3);
  Pass(130 * 60);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.WebhookPlayersAfter := 5;
  LeaveCriticalSection(Engine.StateLock);
  Join(3, 'Own', 'HW-O', TEAM_ALPHA, '', False);
  Pass(7);
  SteamAnswers(3);
  Pass(60);
  Leave(3);
  Pass(1);
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(10);
  Check('... nor is it somebody before it is known', Posted(5, HEAD + 'CTF: 1 player on ctf\\_Run (Ann).' + TAIL));
  Leave(1);
  Pass(1);
  Setting('', 'json', False, '');
end;

{ ---------------- the climb server without players ---------------- }

{ the map the engine asked main.pas for since Acts was cleared: '' = none, '?' = several }
function Asked: AnsiString;
var
  k: LongInt;
  Head: AnsiString;
begin
  Result := '';
  Head := Format('%d|0|', [ACT_MAP_CHANGE]);
  for k := 0 to Acts.Count - 1 do
    if Copy(Acts[k], 1, Length(Head)) = Head then
      if Result = '' then
        Result := Copy(Acts[k], Length(Head) + 3, MaxInt)
      else
        Result := '?';
end;

{ was it asked for as the next map of the list (Map.NextMap)? }
function AskedAsNext: Boolean;
begin
  Result := Count(ACT_MAP_CHANGE, 0, Format('%d|0|1|', [ACT_MAP_CHANGE])) > 0;
end;

function Welcoming(const Map: AnsiString): Boolean;
begin
  Result := (Map = 'climb_easy') or (Map = 'climb_low') or (Map = 'climb_soft');
end;

function LastMap: AnsiString;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.MapVoteLastMap;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure Reload(const Settings: AnsiString);
var
  Ev: TZSEvent;
begin
  WriteFileAtomic(Root + '/scripts/zs/settings.ini', BASE_SETTINGS + Settings, False);
  Ev := NewEvent(zeReloadConfig);
  Push(Ev);
  Step;
end;

procedure TestWelcomeMaps;
const
  ON_ = '[Climb]'#10'Enabled = 1'#10'AdvanceDelaySeconds = 5'#10;
  MAPS = 'WelcomeMaps = climb_easy, climb_low climb_soft,climb_gone'#10;
var
  k: LongInt;
  Map, Last: AnsiString;
  Same: Boolean;
begin
  Root := Base + 'visits_climb';
  ForceDirectories(Root + '/maps');
  for k := 0 to 2 do
    WriteFileAtomic(Root + '/maps/' + SplitWords('climb_easy climb_low climb_soft')[k] + '.pms', 'map', False);
  StartServer('visits_climb', ON_ + MAPS);
  Step;
  Check('a name without its file is said at the start, the others are not', (Written('climb_gone.pms is not in the maps folder') = 1) and
    (Written('is not in the maps folder') = 1));
  MapList('climb_hard'#10'climb_next'#10'climb_low'#10'climb_last'#10, 0);
  MapAfter('climb_hard', MF_RUNNING);

  { Ann climbs, leaves, and nobody comes }
  Acts.Clear;
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Spawn(1, 0);
  Pass(400);
  Check('somebody plays: the map stays', Asked = '');
  Leave(1);
  Pass(150);
  Pass(200, True);
  Pass(149);
  Check('nobody for less than 5 minutes, a pause left out: the map stays', Asked = '');
  Pass(2);
  Map := Asked;
  Check('after 5 minutes the server asks for a map of the list', Welcoming(Map) and not AskedAsNext and
    (Written('nobody plays, the map changes to ' + Map + ' (WelcomeMaps)') = 1));
  Acts.Clear;
  ArriveAt(Map);
  Pass(1700);
  Check('on a welcome map nothing more happens', Asked = '');
  Check('!lastmap is the map somebody played', LastMap = 'climb_hard');

  { the time of the map is over: the list goes on, and the next welcome map comes at once }
  Last := Map;
  MapList('climb_hard'#10'climb_next'#10'climb_low'#10'climb_last'#10, 1);
  ChangeMap('climb_next', 0);
  Acts.Clear;
  Pass(1);
  Map := Asked;
  Check('the time of the map was over: back at once, to another one than last', Welcoming(Map) and (Map <> Last) and
    (AskedAsNext = (Map = 'climb_low')));
  Check('... and !lastmap is still the one that was played', LastMap = 'climb_hard');
  EnterCriticalSection(Engine.StateLock);
  Check('!nextmap: the list goes on where it was', Engine.MapVoteNextMap = 'climb_low');
  LeaveCriticalSection(Engine.StateLock);
  ArriveAt(Map);

  { a spectator joins right before: a minute from then }
  ChangeMap('climb_last', 0);
  Join(2, 'Bob', 'HW-B', TEAM_SPEC);
  Acts.Clear;
  Pass(59);
  Check('somebody joined a moment ago: not yet', Asked = '');
  Pass(2);
  Map := Asked;
  Check('a minute after he joined, a spectator holds nothing up', Welcoming(Map));

  { it does not come: said, and not asked for again before the time is over, then another one }
  Acts.Clear;
  Pass(290);
  Check('the change did not come: said once, no new try for 5 minutes', (Asked = '') and
    (Count(ACT_BROADCAST, 0, 'The server could not change the map to ' + Map) = 1));
  Pass(12);
  Check('then another map is tried', Welcoming(Asked) and (Asked <> Map));
  ArriveAt(Asked);

  { a vote of one of two spectators runs out; the vote of the only one passes, and its map stays }
  Join(3, 'Carl', 'HW-C', TEAM_SPEC);
  Pass(70);
  ChangeMap('climb_hard', 0);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MapVotePercent := 100;
  Engine.MapVoteRequest(2, 'climb_last');
  LeaveCriticalSection(Engine.StateLock);
  Acts.Clear;
  Pass(15);
  Check('nothing while a vote runs', Asked = '');
  Pass(10);
  Check('... it failed: now', Welcoming(Asked));
  ArriveAt(Asked);
  Leave(3);
  ChangeMap('climb_hard', 0);
  EnterCriticalSection(Engine.StateLock);
  Engine.MapVoteRequest(2, 'climb_last');
  LeaveCriticalSection(Engine.StateLock);
  Acts.Clear;
  Pass(1);
  Check('a vote goes first', Asked = 'climb_last');
  ChangeMap('climb_last');
  Acts.Clear;
  Pass(1200);
  Check('the map of the vote stays though nobody plays', Asked = '');
  ChangeMap('climb_hard', 0);
  Acts.Clear;
  Pass(1);
  Check('... until its time is over', Welcoming(Asked));
  ArriveAt(Asked);

  { an admin's map }
  Acts.Clear;
  ChangeMap('climb_hard', 400);
  Pass(1200);
  Check('the map of an admin stays too', Asked = '');
  Team(2, TEAM_ALPHA);
  Pass(5);
  Team(2, TEAM_SPEC);
  Pass(302);
  Check('... until somebody has played on it', Welcoming(Asked));
  ArriveAt(Asked);

  { the player who finished left before the map changed: that change is the library's own }
  MapList('climb_hard'#10'climb_next'#10'climb_low'#10'climb_last'#10, 0);
  Team(2, TEAM_ALPHA);
  Spawn(2, 0);
  Pass(5);
  Climb(2, CL_START);
  Pass(20);
  Cap(2);
  Pass(1);
  Leave(2);
  Acts.Clear;
  Pass(6);
  Check('the map after a finish comes though the player left', Asked = 'climb_next');
  ChangeMap('climb_next');
  Acts.Clear;
  Pass(300);
  Check('... and does not hold the welcome map up', Welcoming(Asked));
  ArriveAt(Asked);

  { two maps by turns, one map again and again }
  Reload(ON_ + 'WelcomeMaps = climb_easy climb_low'#10);
  Same := False;
  Last := '';
  for k := 1 to 6 do
  begin
    ChangeMap('climb_hard', 0);
    Acts.Clear;
    Pass(1);
    Same := Same or (Asked = '') or (Asked = Last);
    Last := Asked;
    ArriveAt(Last);
  end;
  Check('two maps take turns', not Same);
  Reload(ON_ + 'WelcomeMaps = climb_soft'#10'WelcomeAfterMinutes = 1'#10);
  for k := 1 to 2 do
  begin
    ChangeMap('climb_hard', 0);
    Acts.Clear;
    Pass(1);
    Check('a single map every time', Asked = 'climb_soft');
    ArriveAt('climb_soft');
  end;

  { off }
  Acts.Clear;
  Reload(ON_ + 'WelcomeMaps = climb_gone'#10);
  Check('a reload says the missing name again', Written('climb_gone.pms is not in the maps folder') = 1);
  ChangeMap('climb_hard', 0);
  Pass(700);
  Check('none of the maps is there: off', Asked = '');
  Reload(ON_ + MAPS + 'WelcomeAfterMinutes = 0'#10);
  Pass(700);
  Check('WelcomeAfterMinutes = 0: off', Asked = '');
  Reload(ON_);
  Pass(700);
  Check('no WelcomeMaps: off', Asked = '');
  Reload(ON_ + MAPS);
  Pass(700, True);
  Check('nothing in a pause', Asked = '');
  Pass(1);
  Check('and right after it', Welcoming(Asked));
  FreeAndNil(Engine);
end;

{ short-visits.log of a climb server, and a file that cannot be written }
procedure TestClimbVisits;
var
  T0: Int64;
begin
  StartServer('visits_climb2', '[General]'#10'ShortVisitDays = 60'#10'[Climb]'#10'Enabled = 1'#10'AttemptMinSeconds = 0'#10);
  MapAfter('climb_one', MF_RUNNING);
  Pass(60);
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Spawn(1, 0);
  Sample(1, 0, 0);
  Sample(1, 400, 0);
  Pass(10);
  Leave(1);
  Step;
  Check('climb: a start put right is no move', Logged('Climb | climb_one | 10 s | spawned | others in teams: 0 | left | Ann'));
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Spawn(1, 0);
  Pass(5);
  Climb(1, CL_START);
  Pass(10);
  Climb(1, CL_RESET);
  Pass(1);
  Climb(1, CL_START);
  Pass(10);
  Leave(1);
  Step;
  Check('climb: the attempts of the visit',
    Logged('Climb | climb_one | 26 s | started a run, attempts: 2 | others in teams: 0 | left | Ann'));
  FreeAndNil(Engine);

  { a folder has the name of the file }
  Root := Base + 'visits_blocked';
  ForceDirectories(LogFile);
  StartServer('visits_blocked', '[General]'#10'ShortVisitDays = 60'#10);
  MapAfter('ctf_Ash', MF_RUNNING);
  Pass(60);
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(10);
  Leave(1);
  Pass(10);
  Join(1, 'Ann', 'HW-A', TEAM_ALPHA);
  Pass(10);
  Leave(1);
  T0 := MonoMs;
  repeat
    Sleep(300);
    Pass(1);
  until (Written('[ZitroStats] short visits: ') > 0) or (MonoMs - T0 > 10000);
  Sleep(1200);
  Pass(1);
  Check('a file that cannot be written is said once', Written('[ZitroStats] short visits: cannot append to') = 1);
  FreeAndNil(Engine);
end;

var
  k: LongInt;
begin
  if ParamStr(1) = '--silent' then
  begin
    TakePost;
    Halt(0);
  end;
  Base := ExpandFileName('build' + PathDelim + 'test') + PathDelim;
  ForceDirectories(Base);
  for k := 0 to 5 do
    DeleteTree(Base + SplitWords('visits_ctf visits_trim visits_climb visits_climb2 visits_blocked visits_none')[k]);
  DeleteFile(PostsFile);
  Acts := TStringList.Create;
  CurTick := 60000;

  TestSettings;
  StartServer('visits_ctf', '[Messages]'#10'StarterMapsUrl = https://maps.example.org/starter.zip'#10 +
    '[Mail]'#10'CurlPath = ' + ParamStr(0) + #10'[Webhook]'#10'Enabled = 1'#10'Url = http://127.0.0.1:9/hook'#10 +
    'ServerAddress = soldat://play.example.org:23073'#10);
  MapAfter('ctf_Ash', MF_RUNNING);
  TestFetched;
  TestShortVisits;
  TestPlayers;
  FreeAndNil(Engine);
  TestTrim;
  TestNothingSaved;
  TestWelcomeMaps;
  TestClimbVisits;

  Acts.Free;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Ord(Failures > 0));
end.
