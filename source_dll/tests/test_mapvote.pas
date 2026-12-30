program test_mapvote;

{ The map vote (zs_maps, zs_engine_mapvote.inc, zs_cmd_mapvote.inc): the scan of the maps folder
  (.pms in any case, other files left out), the search, the maps list main.pas sends, and the vote
  through the engine - starts, votes, the percent with and without spectators, the rules (starter
  wait, time left, the first seconds of a map, kick votes, players), the actions for main.pas
  (VotePercent start and end, the map change), the statistics, the admin views and the notice of a
  /recompile. Every answer is checked to come once. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_config, zs_maps, zs_engine, zs_commands, zs_climbrec, zs_climb, zs_export,
  zs_testkit, zs_testengine;

var
  Acts, AllActs: TStringList;
  Root, MapsDir: AnsiString;

procedure MakeFile(const Path, Text: AnsiString);
var
  L: TStringList;
begin
  L := TStringList.Create;
  try
    L.Text := Text;
    L.SaveToFile(Path);
  finally
    L.Free;
  end;
end;

{ ---------------- the engine ---------------- }

function WaitProcessed: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while Engine.Processed < Pushed do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(2);
  end;
  Sleep(60);
  Result := True;
end;

{ everything the engine asked for since the last step: "kind|slot|p1|p2|text" }
procedure Drain;
var
  A: TZSAction;
  S: AnsiString;
begin
  while Engine.PopAction(A) do
  begin
    S := Format('%d|%d|%d|%d|%s', [A.Kind, A.Slot, A.P1, A.P2, A.Text]);
    Acts.Add(S);
    AllActs.Add(S);
  end;
end;

{ the events of a step are in and answered: Acts holds what they caused }
procedure Step;
begin
  WaitProcessed;
  Drain;
end;

function Field(const Entry: AnsiString; Index: LongInt): AnsiString;
var
  k, p: LongInt;
  S: AnsiString;
begin
  S := Entry;
  for k := 1 to Index do
  begin
    p := Pos('|', S);
    if p = 0 then
      Exit('');
    Delete(S, 1, p);
  end;
  if Index < 4 then
  begin
    p := Pos('|', S);
    if p > 0 then
      S := Copy(S, 1, p - 1);
  end;
  Result := S;
end;

function KindOf(const Entry: AnsiString): LongInt;
begin
  Result := StrToIntDef(Field(Entry, 0), -1);
end;

function SlotOf(const Entry: AnsiString): LongInt;
begin
  Result := StrToIntDef(Field(Entry, 1), -1);
end;

function P1Of(const Entry: AnsiString): LongInt;
begin
  Result := StrToIntDef(Field(Entry, 2), -1);
end;

function P2Of(const Entry: AnsiString): LongInt;
begin
  Result := StrToIntDef(Field(Entry, 3), -1);
end;

function TextOf(const Entry: AnsiString): AnsiString;
begin
  Result := Field(Entry, 4);
end;

{ Part = '' holds for any text (Pos of '' is 0) }
function Holds(const Text, Part: AnsiString): Boolean;
begin
  Result := (Part = '') or (Pos(Part, Text) > 0);
end;

{ the actions of the last step of a kind (and a slot, -1 = any) whose text holds Part }
function Count(L: TStringList; Kind, Slot: LongInt; const Part: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to L.Count - 1 do
    if (KindOf(L[k]) = Kind) and ((Slot < 0) or (SlotOf(L[k]) = Slot)) and Holds(TextOf(L[k]), Part) then
      Inc(Result);
end;

function IndexOfAct(L: TStringList; Kind: LongInt; const Part: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := -1;
  for k := 0 to L.Count - 1 do
    if (KindOf(L[k]) = Kind) and Holds(TextOf(L[k]), Part) then
      Exit(k);
end;

function Said(Slot: LongInt; const Part: AnsiString): Boolean;
begin
  Result := Count(Acts, ACT_CONSOLE, Slot, Part) = 1;
end;

{ exactly this line, once }
function SaidLine(Slot: LongInt; const Line: AnsiString): Boolean;
var
  k, n: LongInt;
begin
  n := 0;
  for k := 0 to Acts.Count - 1 do
    if (KindOf(Acts[k]) = ACT_CONSOLE) and (SlotOf(Acts[k]) = Slot) and (TextOf(Acts[k]) = Line) then
      Inc(n);
  Result := n = 1;
end;

function Told(const Part: AnsiString): Boolean;
begin
  Result := Count(Acts, ACT_BROADCAST, -1, Part) = 1;
end;

{ the console lines to a slot in the last step }
function LinesTo(Slot: LongInt): LongInt;
begin
  Result := Count(Acts, ACT_CONSOLE, Slot, '');
end;

function Broadcasts: LongInt;
begin
  Result := Count(Acts, ACT_BROADCAST, -1, '');
end;

function Written(const Part: AnsiString): Boolean;
begin
  Result := Count(Acts, ACT_WRITELN, -1, Part) >= 1;
end;

{ every line the players saw so far, and every server line of the map vote, fits LINE_W (the
  folder of /zs_maps as well: it is named from the server folder, a long one by its end) }
function AllFit(out Worst: AnsiString): Boolean;
var
  k: LongInt;
  T: AnsiString;
begin
  Result := True;
  Worst := '';
  for k := 0 to AllActs.Count - 1 do
    if (KindOf(AllActs[k]) = ACT_CONSOLE) or ((KindOf(AllActs[k]) = ACT_WRITELN) and
       ((Copy(TextOf(AllActs[k]), 1, 4) = '[Map') or (Pos('map vote', TextOf(AllActs[k])) > 0))) then
    begin
      T := TextOf(AllActs[k]);
      if Length(T) > LINE_W then
      begin
        if Result then
          Worst := Format('(%d) %s', [Length(T), T]);
        Result := False;
      end;
    end;
end;

procedure MapAfter(const Name: AnsiString; Style: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := Style;
  Ev.I[1] := 10;
  { a time limit of 10 minutes }
  Ev.I[2] := 10;
  Push(Ev);
end;

procedure MapBefore(const Next: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapBefore);
  Ev.S1 := Next;
  Ev.I[4] := 300;
  Push(Ev);
end;

procedure MapList(const Names: AnsiString; Current, Reason: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapList);
  Ev.I[1] := Current;
  Ev.I[2] := Reason;
  Ev.S1 := Names;
  Push(Ev);
end;

procedure TickEv(TimeLeft: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeTick);
  Ev.I[4] := TimeLeft;
  Ev.I[5] := GS_CTF;
  Push(Ev);
end;

procedure Join(Slot: LongInt; const Name, Steam: AnsiString; Team, Human, Admin: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := 'HW-' + Name;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  if Human = 0 then
  begin
    Ev.S2 := '';
    Ev.S3 := '';
    Ev.S4 := '';
  end;
  Ev.I[0] := Team;
  Ev.I[1] := Human;
  Ev.I[2] := Admin;
  Push(Ev);
end;

procedure Leave(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeLeave);
  Ev.Slot := Slot;
  Push(Ev);
end;

{ Alice (slot 1) is an admin: every command of hers says so, as main.pas does }
procedure Cmd(Slot: LongInt; const Text: AnsiString; Source: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := Source;
  Ev.I[1] := Ord((Source = SRC_CONSOLE) or (Slot = 1));
  Push(Ev);
end;

procedure Chat(Slot: LongInt; const Text: AnsiString);
begin
  Cmd(Slot, Text, SRC_CHAT);
end;

{ ZS_Ev_Vote: 1 = the vote menu or the server's /votemap asked for a map, 2 = a kick vote started,
  3 = F12 for the vote that shows }
procedure SoldatVote(Slot, Kind: LongInt; const Map: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeVote);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Ev.S1 := Map;
  Push(Ev);
end;

{ a flag event of main.pas: a player's (Slot > 0) or one without a player (FLAG_INBASE, FLAG_RESET) }
procedure FlagEv(Slot, Kind, I1, I2: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Ev.I[1] := I1;
  Ev.I[2] := I2;
  Push(Ev);
end;

{ a file with exactly these bytes (no line end) }
procedure MakeRaw(const Path, Text: AnsiString);
var
  F: TFileStream;
begin
  F := TFileStream.Create(Path, fmCreate);
  try
    if Text <> '' then
      F.WriteBuffer(Text[1], Length(Text));
  finally
    F.Free;
  end;
end;

function MapStat(const Name: AnsiString; What: LongInt): LongInt;
var
  M: LongInt;
begin
  Result := -1;
  EnterCriticalSection(Engine.StateLock);
  try
    M := Engine.DB.FindMap(Name, False);
    if M >= 0 then
      case What of
        0: Result := Engine.DB.Maps[M].VoteStarts;
        1: Result := Engine.DB.Maps[M].VotesPassed;
        2: Result := Engine.DB.Maps[M].VotedIn;
      end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

function VoteActive: Boolean;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.MV.Active;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure SetCfg(Kind, Value: LongInt);
begin
  EnterCriticalSection(Engine.StateLock);
  try
    case Kind of
      0: Engine.Cfg.MapVoteCountSpectators := Value <> 0;
      1: Engine.Cfg.MapVoteMinPlayers := Value;
      2: Engine.Cfg.MapVoteAllowAnyMap := Value <> 0;
      3: Engine.Cfg.MapVoteCommands := Value;
      4: Engine.Cfg.MapVoteFilterByStyle := Value <> 0;
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ ---------------- the parts of zs_maps on their own ---------------- }

{ [MapVote] ShuffleMapList = Value in settings.ini, read again }
procedure ShuffleSetting(const Value: AnsiString);
begin
  MakeFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini', '[MapVote]' + LineEnding + 'MapsFolder = ' + MapsDir +
    LineEnding + 'GapSeconds = 0' + LineEnding + 'ShuffleMapList = ' + Value);
  Cmd(0, '/zs_reload', SRC_CONSOLE);
  Step;
end;

{ the list of the server with the place of its map comes to the library; True: it sends a new random order }
function Loads(const Names: AnsiString; Current, Reason: LongInt): Boolean;
begin
  Acts.Clear;
  MapList(Names, Current, Reason);
  Step;
  Result := Count(Acts, ACT_MAPLIST_LOAD, -1, '') = 1;
end;

{ the random order in the server's folder, as main.pas sends it }
function RandomList: AnsiString;
var
  L: TStringList;
  k: LongInt;
begin
  Result := '';
  L := TStringList.Create;
  try
    if FileExists(Root + PathDelim + 'mapslist_random.txt') then
      L.LoadFromFile(Root + PathDelim + 'mapslist_random.txt');
    for k := 0 to L.Count - 1 do
      Result := Result + L[k] + #10;
  finally
    L.Free;
  end;
end;

{ what the website hears of the order: "maplist_random_at" of the server's record, unix time, 0 = as in mapslist.txt }
function RandomSaid: Int64;
const
  KEY = '"maplist_random_at": ';
var
  Totals: array[0..WSLOT_COUNT - 1] of TWeaponTotals;
  S: AnsiString;
begin
  FillChar(Totals, SizeOf(Totals), 0);
  EnterCriticalSection(Engine.StateLock);
  try
    S := ServerJson(Engine, Totals);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Delete(S, 1, Pos(KEY, S) + Length(KEY) - 1);
  Result := StrToInt64Def(Copy(S, 1, Pos(',', S) - 1), -1);
end;

{ the last random order was made so many seconds ago, on another map }
procedure ShuffledAgo(Seconds: Int64);
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.MV.ShuffleMs := Int64(GetTickCount64) - Seconds * 1000;
    Engine.MV.RoundSerial := -1;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure TestUnits;
var
  D: TMapCatalogData;
  S: TMapSearch;
  L: TStringArray;
  O: TIntArray;
  C: TMapCatalog;
  Maps, Maps2: TCatalogMapArray;
  k, Added, Removed, R: LongInt;
  T0: Int64;
  Ok: Boolean;
  Names: AnsiString;
begin
  { the scan: .pms in any case, the case of the name kept; no other file, no folder, no empty name }
  D := ScanMapsFolder(MapsDir);
  Names := '';
  for k := 0 to High(D.Maps) do
    Names := Names + D.Maps[k].Name + ' ';
  Check('scan: the maps folder is found', D.Found and (D.Error = ''));
  Check('scan: every .pms, .PMS and .Pms file and nothing else, sorted by name: ' + Names,
    Names = 'Arena Arena2 ctf_Ash ctf_cs_Ashbury ctf_Run dm_Other inf_Moon ');
  Ok := Length(D.Maps) = 7;
  if Ok then
    Ok := not D.Maps[0].OddExt and (D.Maps[4].Ext = '.PMS') and D.Maps[4].OddExt and (D.Maps[6].Ext = '.Pms') and
      D.Maps[6].OddExt and (D.Maps[2].Ext = '.pms');
  Check('scan: an extension in another case is flagged, with its spelling', Ok);
  D := ScanMapsFolder(MapsDir + PathDelim + 'nothing-here');
  Check('scan: a folder that is not there is found empty', not D.Found and (Length(D.Maps) = 0));

  { the kind of a match first, then the length }
  Check('rank: the whole name beats its beginning', MapMatchRank('ctf_Ash', 'ctf_ash') < MapMatchRank('ctf_Ashbury', 'ctf_ash'));
  Check('rank: the beginning beats the beginning of a word', MapMatchRank('ashes', 'ash') < MapMatchRank('ctf_Ash', 'ash'));
  Check('rank: the beginning of a word beats a part', MapMatchRank('ctf_cs_Ashbury', 'ash') < MapMatchRank('ctf_Clash', 'ash'));
  Check('rank: words split at "_", "-" and spaces', (MapMatchRank('big-ash', 'ash') div MAP_RANK_KIND = MK_WORD) and
    (MapMatchRank('big ash', 'ash') div MAP_RANK_KIND = MK_WORD) and (MapMatchRank('bigash', 'ash') div MAP_RANK_KIND = MK_PART));
  Check('rank: the shorter of the same kind first', MapMatchRank('ctf_Ash', 'ash') < MapMatchRank('ctf_cs_Ashbury', 'ash'));
  Check('rank: no match, no empty text', (MapMatchRank('ctf_Run', 'ash') = -1) and (MapMatchRank('ctf_Run', '') = -1));

  { the search: the best, then the others of its kind, in their order }
  L := ['ctf_Run', 'ctf_Ash', 'ctf_Missing', 'ctf_Arena', 'ctf_cs_Ashbury', 'Mashed', 'ctf_X', 'ctf_Y', 'ctf_Z'];
  S := SearchNames(L, 'ash', 5);
  Check('search: ctf_Ash for "ash", ctf_cs_Ashbury also a word start, Mashed only a part', (S.Best = 1) and
    (S.OtherCount = 1) and (Length(S.Others) = 1) and (S.Others[0] = 4));
  S := SearchNames(L, 'ctf', 3);
  Check('search: equal ones in the order of the list, the others by length and order, counted all', (S.Best = 6) and
    (S.OtherCount = 7) and (Length(S.Others) = 3) and (S.Others[0] = 7) and (S.Others[1] = 8) and (S.Others[2] = 0));
  S := SearchNames(L, 'zzz', 5);
  Check('search: nothing for a text no name holds', (S.Best = -1) and (S.OtherCount = 0));

  { the list main.pas sends }
  L := SplitMapList('ctf_Ash' + #10 + 'ctf_Run' + #13#10 + #10 + 'arena' + #10);
  Check('list: the names in their places, an empty line kept, the last line break ends it', (Length(L) = 4) and
    (L[0] = 'ctf_Ash') and (L[1] = 'ctf_Run') and (L[2] = '') and (L[3] = 'arena'));
  Check('list: no names', Length(SplitMapList('')) = 0);
  L := ['ctf_Run', 'ctf_Ash', 'CTF_ASH', 'arena'];
  O := ListOrderOf(L);
  Check('list: a name in any case, the first place of a name that is there twice', (FindInList(L, O, 'ctf_ash') = 1) and
    (FindInList(L, O, 'ARENA') = 3) and (FindInList(L, O, 'ctf_Run') = 0) and (FindInList(L, O, 'nope') = -1) and
    (FindInList(L, O, '') = -1));

  { the folder: any case, the same case first }
  SetLength(Maps, 3);
  Maps[0].Name := 'arena';
  Maps[1].Name := 'Arena';
  Maps[2].Name := 'ctf_Ash';
  SortCatalog(Maps);
  Check('folder: a name in any case, the same case first', (Maps[FindCatalog(Maps, 'Arena')].Name = 'Arena') and
    (Maps[FindCatalog(Maps, 'arena')].Name = 'arena') and (Maps[FindCatalog(Maps, 'ARENA')].Name <> '') and
    (FindCatalog(Maps, 'ctf_ash') = 2) and (FindCatalog(Maps, 'x') = -1));
  Maps2 := Copy(Maps, 0, 2);
  SetLength(Maps2, 3);
  Maps2[2].Name := 'ctf_New';
  SortCatalog(Maps2);
  CatalogDiff(Maps, Maps2, Added, Removed);
  Check('folder: what a new scan added and what is gone', (Added = 1) and (Removed = 1));

  Check('style: ctf_/inf_/htf_ maps for their mode, the others for the rest', MapFitsStyle('ctf_Ash', GS_CTF) and
    not MapFitsStyle('ctf_Ash', GS_DM) and MapFitsStyle('Arena', GS_DM) and not MapFitsStyle('Arena', GS_CTF) and
    MapFitsStyle('INF_Moon', GS_INF) and MapFitsStyle('htf_Tower', GS_HTF) and not MapFitsStyle('htf_Tower', GS_INF));
  Ok := True;
  for k := 1 to 200 do
  begin
    R := RandomIndex(7);
    if (R < 0) or (R > 6) then
      Ok := False;
  end;
  Check('random: always a place of the list', Ok and (RandomIndex(1) = 0) and (RandomIndex(0) = 0));
  Check('the command of F12 and the vote menu', IsVoteMapWord('votemap') and IsVoteMapWord('/VoteMap') and
    not IsVoteMapWord('!votemap') and not IsVoteMapWord('map'));
  Check('the maps folder of the server is two levels above the script folder',
    DefaultMapsFolder(ExpandFileName('srv') + PathDelim + 'scripts' + PathDelim + 'ZitroStats-Core' + PathDelim) =
    ExpandFileName('srv') + PathDelim + 'maps');

  { the thread: asked, it reads the folder and hands the result over once }
  C := TMapCatalog.Create;
  try
    C.RequestScan(MapsDir);
    T0 := MonoMs;
    Ok := False;
    while MonoMs - T0 < 10000 do
    begin
      if C.TakeResult(D) then
      begin
        Ok := True;
        Break;
      end;
      Sleep(5);
    end;
    Check('the thread reads the folder', Ok and (Length(D.Maps) = 7) and (D.Serial = 1));
    Check('a result is handed over once', not C.TakeResult(D));
  finally
    C.Free;
  end;
end;

{ ---------------- the vote through the engine ---------------- }

const
  { the maps list of the server: ctf_Missing has no file, arena is Arena.pms in another case }
  LIST5 = 'ctf_Ash' + #10 + 'ctf_Run' + #10 + 'ctf_Missing' + #10 + 'arena' + #10 + 'ctf_cs_Ashbury' + #10;

{ a climb time of an account (A1 tests): attempts, finishes, best ticks (0 = none) }
{ a saved PURE run of an account (the map of the day): its ticks and date, approved }
procedure AddRun(Id: LongInt; const Map: AnsiString; Ticks: LongInt; When: TDateTime);
var
  R: TClimbRunRec;
begin
  ClearClimbRun(R);
  R.AccountId := Id;
  R.Mode := CLIMB_PURE;
  R.MapName := Map;
  R.Ticks := Ticks;
  R.Date := When;
  R.Status := CLIMB_APPROVED;
  Engine.DB.Climb.AddRun(R);
end;

procedure PutTime(Id, Mode: LongInt; const Map: AnsiString; Attempts, Finishes, Best: LongInt);
var
  k: LongInt;
begin
  k := Engine.DB.Climb.Obtain(Id, Mode, Map);
  Engine.DB.Climb[k]^.Attempts := Attempts;
  Engine.DB.Climb[k]^.Finishes := Finishes;
  Engine.DB.Climb[k]^.BestTicks := Best;
  Engine.DB.Climb[k]^.Status := CLIMB_APPROVED;
  Engine.DB.Climb.Touch(k, True);
end;

{ the map lists of the website as the mirror thread hands them over (zs_mysql ApplyDecisions): #12 with
  a map in lower case, one without a file, the map being played and two outside the maps list; #7 with one
  map to vote for; #5 with only a map outside the maps list; #30 with the longest title and author and
  no map }
procedure SetLists(State: LongInt);
var
  L: TWebMapLists;

  procedure Put(k, Id, Pins: LongInt; const Title, Author: AnsiString; const Maps: array of AnsiString);
  var
    j: LongInt;
  begin
    L[k].Id := Id;
    L[k].Pins := Pins;
    L[k].Title := Title;
    L[k].Author := Author;
    SetLength(L[k].Maps, Length(Maps));
    for j := 0 to High(Maps) do
      L[k].Maps[j] := Maps[j];
  end;

begin
  L := nil;
  SetLength(L, 4);
  Put(0, 12, 3, 'Hard jumps for the evening', 'WeZzZzdy', ['ctf_ash', 'ctf_Run', 'ctf_Missing', 'dm_Other', 'inf_Moon']);
  Put(1, 7, 0, 'Only one to vote', '', ['ctf_Run', 'ctf_Missing', 'ctf_Ash']);
  Put(2, 5, 1, 'Outside the list', 'Kim', ['ctf_Run', 'dm_Other']);
  Put(3, 30, 0, StringOfChar('T', 60), StringOfChar('A', 64), []);
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.WebLists := L;
    Engine.WebListsState := State;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ the maps a random filter picks for a player in 60 tries, sorted, comma separated }
function PickSet(Slot, Filter: LongInt): AnsiString;
var
  L: TStringList;
  k: LongInt;
  W, R, T: AnsiString;
begin
  L := TStringList.Create;
  try
    L.Sorted := True;
    L.Duplicates := dupIgnore;
    for k := 1 to 60 do
    begin
      T := Engine.MapVoteRandomFiltered(Slot, Filter, W, R);
      if T <> '' then
        L.Add(T);
    end;
    Result := L.CommaText;
  finally
    L.Free;
  end;
end;

var
  Worst, Why, Others, Target, S, Reason: AnsiString;
  Alice, Bob: LongInt;
  Board: TIntArray;
  T0, k, i: LongInt;
  Ok: Boolean;
  Picks: TStringList;
begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'mapvote_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  MapsDir := Root + PathDelim + 'maps';
  ForceDirectories(MapsDir);
  ForceDirectories(MapsDir + PathDelim + 'dir.pms');
  MakeFile(MapsDir + PathDelim + 'ctf_Ash.pms', 'map');
  MakeFile(MapsDir + PathDelim + 'ctf_Run.PMS', 'map');
  MakeFile(MapsDir + PathDelim + 'inf_Moon.Pms', 'map');
  MakeFile(MapsDir + PathDelim + 'ctf_cs_Ashbury.pms', 'map');
  MakeFile(MapsDir + PathDelim + 'Arena.pms', 'map');
  MakeFile(MapsDir + PathDelim + 'Arena2.pms', 'map');
  MakeFile(MapsDir + PathDelim + 'dm_Other.pms', 'map');
  MakeFile(MapsDir + PathDelim + 'readme.txt', 'no map');
  MakeFile(MapsDir + PathDelim + 'x.pms.bak', 'no map');
  MakeFile(MapsDir + PathDelim + 'noext', 'no map');
  MakeFile(MapsDir + PathDelim + '.pms', 'no name');
  SetCurrentDir(Root);
  Acts := TStringList.Create;
  AllActs := TStringList.Create;
  Picks := TStringList.Create;
  Picks.Sorted := True;
  Picks.Duplicates := dupIgnore;

  TestUnits;

  { the votes here follow each other on purpose: no gap between them (test_play_rules has the gap) }
  MakeFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini', '[MapVote]' + LineEnding + 'MapsFolder = ' +
    MapsDir + LineEnding + 'GapSeconds = 0');
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready and writable', WaitReady and not Engine.IsReadOnly);
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.CommandsPerSecond := 100000;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('/votemap belongs to the map vote while it is on', Engine.MapVoteSlash = 1);
  EnterCriticalSection(Engine.StateLock);
  try
    Ok := Engine.Cfg.MapVoteCountSpectators;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('CountSpectators is on by default', Ok);
  { the votes below run with CountSpectators = 0 up to the part that switches it on }
  SetCfg(0, 0);

  { five players on the teams (Alice is an admin), a spectator and a bot; the script starts in the
    middle of ctf_Ash and sends the maps list }
  T0 := 60000;
  CurTick := T0;
  MapAfter('ctf_Ash', GS_CTF);
  Join(1, 'Alice', 'S3001', TEAM_ALPHA, 1, 1);
  Join(2, 'Bob', 'S3002', TEAM_BRAVO, 1, 0);
  Join(3, 'Carl', 'S3003', TEAM_ALPHA, 1, 0);
  Join(4, 'Dora', 'S3004', TEAM_BRAVO, 1, 0);
  Join(5, 'Emil', 'S3005', TEAM_ALPHA, 1, 0);
  Join(6, 'Spec', 'S3006', TEAM_SPEC, 1, 0);
  Join(7, 'Bot Boogie', '', TEAM_BRAVO, 0, 0);
  MapList(LIST5, 0, MAPLIST_START);
  CurTick := T0 + 60;
  TickEv(599);
  Step;
  { the folder is read on a thread of its own }
  k := 0;
  repeat
    EnterCriticalSection(Engine.StateLock);
    try
      Ok := Engine.MV.FilesKnown;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    if not Ok then
    begin
      Sleep(20);
      Inc(k);
    end;
  until Ok or (k > 500);
  { the timers write the first scan to the console }
  Sleep(200);
  Drain;
  Check('the settings of the map vote go to main.pas: on, percent 60 to put back', Count(AllActs, ACT_MAPVOTE, -1, '') >= 1);
  k := IndexOfAct(AllActs, ACT_MAPVOTE, '');
  Check('ACT_MAPVOTE carries MV_ENABLED and RestoreVotePercent', (k >= 0) and (P1Of(AllActs[k]) = MV_ENABLED) and
    (P2Of(AllActs[k]) = 60));
  Check('the script started while people play: the console hears it',
    Count(AllActs, ACT_WRITELN, -1, 'ZitroStats ' + ZS_VERSION_STR + ': script compiled and running, loaded ') = 1);
  Check('... and the admin in the game, the others not', (Count(AllActs, ACT_CONSOLE, 1, 'script compiled and running') = 1) and
    (Count(AllActs, ACT_CONSOLE, 2, 'script compiled and running') = 0));
  Check('the first read of the maps folder goes to the console, without the path',
    Count(AllActs, ACT_WRITELN, -1, '[ZitroStats] map vote: 7 maps in the maps folder, 2 not ending in ".pms" (/zs_maps)') = 1);

  { ---- the search of the engine: the list first, then the folder ---- }
  EnterCriticalSection(Engine.StateLock);
  try
    Check('find: "run" is ctf_Run of the list', Engine.MapVoteFind('run', Target, Why, Others) and (Target = 'ctf_Run') and
      (Others = ''));
    Check('find: "ash" is ctf_Ash, and ctf_cs_Ashbury is named', Engine.MapVoteFind('ash', Target, Why, Others) and
      (Target = 'ctf_Ash') and (Others = 'Also matching: ctf_cs_Ashbury.'));
    Check('find: "ctf" names the others of the same kind', Engine.MapVoteFind('ctf', Target, Why, Others) and
      (Target = 'ctf_Ash') and (Others = 'Also matching: ctf_Run, ctf_Missing, ctf_cs_Ashbury.'));
    Check('find: "moon" is inf_Moon of the folder (not in the list)', Engine.MapVoteFind('moon', Target, Why, Others) and
      (Target = 'inf_Moon'));
    Check('find: "arena" is the entry of the list as the list writes it', Engine.MapVoteFind('arena', Target, Why, Others) and
      (Target = 'arena'));
    Check('find: "ARENA2" is Arena2 of the folder', Engine.MapVoteFind('ARENA2', Target, Why, Others) and (Target = 'Arena2'));
    Check('find: "ctf ash" with a space for the "_"', Engine.MapVoteFind('ctf ash', Target, Why, Others) and
      (Target = 'ctf_Ash'));
    Check('find: "ctf_run.pms" without the extension', Engine.MapVoteFind('ctf_run.pms', Target, Why, Others) and
      (Target = 'ctf_Run'));
    Check('find: nothing for "xyz", and where to look', not Engine.MapVoteFind('xyz', Target, Why, Others) and
      (Why = 'No map matches "xyz" - see !maps or !allmaps.'));
    Engine.Cfg.MapVoteAllowAnyMap := False;
    Check('find: a map of the folder alone with AllowAnyMap = 0 says why', not Engine.MapVoteFind('moon', Target, Why, Others)
      and (Why = 'inf_Moon is not in the maps list (only those maps can be voted).'));
    Engine.Cfg.MapVoteAllowAnyMap := True;
    Check('the next map is the entry after the current one', Engine.MapVoteNextMap = 'ctf_Run');
    Check('no map before this one yet (the statistics know none)', Engine.MapVoteLastMap = '');
    { !randommap with FilterByGameStyle: ctf_ maps only, never the one played }
    Engine.Cfg.MapVoteFilterByStyle := True;
    for k := 1 to 60 do
      Picks.Add(Engine.MapVoteRandomMap(Why));
    Engine.Cfg.MapVoteFilterByStyle := False;
    { ---- the random maps of a climb server with a filter (!randomuncaped ...) ---- }
    Engine.Cfg.ClimbEnabled := True;
    Alice := Engine.DB.Profiles[Engine.Identity.ProfileIndex(1)]^.ID;
    Bob := Engine.DB.Profiles[Engine.Identity.ProfileIndex(2)]^.ID;
    { Alice: a time on ctf_Run, runs without a time on arena, 8% behind Bob's record on ctf_cs_Ashbury }
    PutTime(Alice, CLIMB_PURE, 'ctf_Run', 3, 1, 6000);
    PutTime(Alice, CLIMB_SAVE, 'arena', 2, 0, 0);
    PutTime(Bob, CLIMB_PURE, 'ctf_cs_Ashbury', 1, 1, 5000);
    PutTime(Alice, CLIMB_PURE, 'ctf_cs_Ashbury', 2, 1, 5400);
    Engine.DB.Maps[Engine.DB.FindMap('ctf_Run', True)].ClimbTier := 2;
    Engine.DB.Maps[Engine.DB.FindMap('arena', True)].ClimbTier := 5;
    { the map's own counter of the attempts there (Alice's two) }
    Engine.DB.Maps[Engine.DB.FindMap('arena', True)].ClimbAttempts := 2;
    Engine.MapRatingsSet(['ctf_run', 'arena'], [17, 5], [2, 1]);
    Check('random filter: unplayed by Alice is ctf_Missing only', PickSet(1, MVF_UNPLAYED) = 'ctf_Missing');
    Check('random filter: no time of Alice: ctf_Missing and arena', PickSet(1, MVF_UNCAPPED) = 'arena,ctf_Missing');
    Check('random filter: nobody has a time: ctf_Missing and arena', PickSet(1, MVF_UNCAPPED_ALL) = 'arena,ctf_Missing');
    Check('random filter: nobody here has a time: ctf_Missing and arena', PickSet(1, MVF_UNCAPPED_HERE) = 'arena,ctf_Missing');
    Check('random filter: tried without a time: arena', PickSet(1, MVF_UNFINISHED) = 'arena');
    Check('random filter: easy (1-2) is ctf_Run, hard (3-6) is arena',
      (PickSet(1, MVF_EASY) = 'ctf_Run') and (PickSet(1, MVF_HARD) = 'arena'));
    Check('random filter: 4 stars or more is ctf_Run (8.5 of 10), not arena (5 of 10)', PickSet(1, MVF_RATED) = 'ctf_Run');
    Target := Engine.MapVoteRandomFiltered(1, MVF_RATED, Why, Reason);
    Check('random filter: the stars and votes in the reason: ' + Reason,
      Reason = 'ctf_Run has 4.3 stars from 2 votes on the website (the only map that fits)');
    Target := Engine.MapVoteRandomFiltered(1, MVF_CHASE, Why, Reason);
    Check('random filter: chase is ctf_cs_Ashbury, 8.0% behind Bob: ' + Reason, (Target = 'ctf_cs_Ashbury') and
      (Pos('Alice is 8.0% behind the PURE record of ctf_cs_Ashbury', Reason) = 1));
    Check('random filter: Bob holds the record, nothing to chase',
      (Engine.MapVoteRandomFiltered(2, MVF_CHASE, Why, Reason) = '') and (Why = 'None of your times is within 10% of a record.'));
    Target := Engine.MapVoteRandomFiltered(1, MVF_UNCAPPED_ALL, Why, Reason);
    Check('random filter: the reason names the map and how many fit: ' + Reason,
      ((Target = 'arena') and (Reason = 'nobody has finished arena yet (2 attempts) (1 of 2 maps that fit)')) or
      ((Target = 'ctf_Missing') and (Reason = 'nobody has finished ctf_Missing yet (1 of 2 maps that fit)')));
    { a map an admin marked broken is no pick, of any random command }
    Engine.DB.Maps[Engine.DB.FindMap('arena', True)].ClimbType := CLIMB_TYPE_BROKEN;
    Check('random filter: a broken map is never picked', PickSet(1, MVF_UNCAPPED_ALL) = 'ctf_Missing');
    Ok := True;
    for k := 1 to 40 do
      if Engine.MapVoteRandomMap(Why) = 'arena' then
        Ok := False;
    Check('!randommap skips the broken map too', Ok);
    Engine.DB.Maps[Engine.DB.FindMap('arena', True)].ClimbType := CLIMB_TYPE_NORMAL;
    Check('random filter: the console has no account to read', (Engine.MapVoteRandomFiltered(0, MVF_UNPLAYED, Why, Reason) = '') and
      (Why = 'Your climb history is not known yet (no account): use !randommap.'));
    { ---- the map of the day: a map of the list with a PURE time, the same all day; today's board ---- }
    Target := Engine.ClimbDayMap;
    Check('map of the day: a map of the list with a PURE time (' + Target + ')',
      (Target = 'ctf_Run') or (Target = 'ctf_cs_Ashbury'));
    Check('map of the day: the same at the next look', Engine.ClimbDayMap = Target);
    AddRun(Alice, 'ctf_Run', 6000, Now);
    AddRun(Alice, 'ctf_Run', 5800, Now);
    AddRun(Bob, 'ctf_Run', 7000, Now);
    Check('map of the week: a map of the list, the same at the next look and never the day''s',
      (Engine.ClimbDayMap(True) <> '') and (Engine.ClimbDayMap(True) = Engine.ClimbDayMap(True)) and
      not SameText(Engine.ClimbDayMap(True), Target));
    Board := Engine.ClimbDayBoard('ctf_Run', 5);
    Check('today''s board: the best run of each player, the fastest first',
      (Length(Board) = 2) and (Engine.DB.Climb.Run(Board[0])^.Ticks = 5800) and (Engine.DB.Climb.Run(Board[1])^.Ticks = 7000));
    AddRun(Bob, 'ctf_Run', 4000, Now - 1);
    Check('today''s board: a run of yesterday is no part of it', Length(Engine.ClimbDayBoard('ctf_Run', 5)) = 2);
    Engine.Cfg.ClimbEnabled := False;
    Check('random filter: only on a climb server', (Engine.MapVoteRandomFiltered(1, MVF_UNCAPPED_ALL, Why, Reason) = '') and
      (Why = 'This command needs Climb.'));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Ok := True;
  for k := 0 to Picks.Count - 1 do
    if (Copy(Picks[k], 1, 4) <> 'ctf_') or (Picks[k] = 'ctf_Ash') then
      Ok := False;
  S := Picks.CommaText;
  Check('random map of the mode played, never the one played: ' + S, Ok and (Pos('ctf_Run', S) > 0) and
    (Pos('ctf_cs_Ashbury', S) > 0));

  { ---- no vote yet ---- }
  Acts.Clear;
  CurTick := T0 + 120;
  Chat(2, '!v');
  Step;
  Check('!v without a vote: how to start one, once, to that player only',
    Said(2, 'No map vote is running. Start one with !nextmap, !lastmap, !randommap or !map <part>.') and
    (LinesTo(2) = 1) and (Broadcasts = 0));

  { ---- a vote that passes: Alice asks, Bob votes, Carl presses F12 ---- }
  Acts.Clear;
  CurTick := T0 + 180;
  Chat(1, '!map run');
  Step;
  Check('!map run starts the vote for ctf_Run: Soldat shows it to the clients',
    (Count(Acts, ACT_VOTE_START, -1, 'ctf_Run') = 1) and VoteActive);
  Check('everybody hears who wants which map, how to vote, the time and the percent, the players on the teams only',
    Told('Alice wants ctf_Run: !v or F12 to vote, 20 s, 60% needed (1/5).') and (Broadcasts = 1) and (LinesTo(1) = 0));
  Check('the vote counts for the map it started on', MapStat('ctf_Ash', 0) = 1);

  Acts.Clear;
  CurTick := T0 + 240;
  Chat(2, '!v');
  Step;
  Check('!v: one line to everybody with the count', Told('Bob voted for ctf_Run (2/5, 60% needed).') and
    (Broadcasts = 1) and (LinesTo(2) = 0));
  Acts.Clear;
  Chat(2, '!vote');
  Step;
  Check('a second vote: the player hears it once, nobody else', Said(2, 'You voted for ctf_Run already (2/5, 60% needed, 19 s left).')
    and (LinesTo(2) = 1) and (Broadcasts = 0));
  Acts.Clear;
  Chat(6, '!v');
  Step;
  Check('CountSpectators = 0: a spectator who votes joins the voters of this vote, a voter and a yes',
    Told('Spec voted for ctf_Run (3/6, 60% needed).') and (Broadcasts = 1) and (LinesTo(6) = 0) and VoteActive);
  Acts.Clear;
  Chat(6, '!v');
  Step;
  Check('... and counts as one of them when voting again',
    Said(6, 'You voted for ctf_Run already (3/6, 60% needed, 19 s left).') and (Broadcasts = 0));
  Acts.Clear;
  Chat(4, '!map arena2');
  Step;
  Check('another map while a vote runs: which one runs and how to vote for it',
    Said(4, 'A vote for ctf_Run is running (19 s left): !v or F12 to vote for it.') and (Count(Acts, ACT_VOTE_START, -1, '') = 0));

  Acts.Clear;
  CurTick := T0 + 300;
  SoldatVote(3, 3, 'ctf_Run');
  Step;
  Check('F12 (OnVoteMap) is a vote', Told('Carl voted for ctf_Run (4/6, 60% needed).'));
  Check('4 of 6 is 60% or more: the vote passes', Told('ctf_Run won the vote (4/6).') and not VoteActive);
  k := IndexOfAct(Acts, ACT_MAP_CHANGE, 'ctf_Run');
  i := IndexOfAct(Acts, ACT_VOTE_END, '');
  Check('the map changes (Map.NextMap: it is the next map of the list), then the vote percent goes back',
    (k >= 0) and (P1Of(Acts[k]) = 1) and (i > k) and (P1Of(Acts[i]) = 60) and (Count(Acts, ACT_VOTE_END, -1, '') = 1));
  Check('statistics: won on ctf_Ash, voted in on ctf_Run', (MapStat('ctf_Ash', 1) = 1) and (MapStat('ctf_Run', 2) = 1) and
    (MapStat('ctf_Ash', 0) = 1));

  Acts.Clear;
  CurTick := T0 + 400;
  Cmd(5, 'votemap ctf_Run', SRC_COMMAND);
  Chat(5, '!map arena2');
  Step;
  Check('a late F12 (/votemap of the map of the vote that just ended) starts nothing and says so',
    Said(5, 'The vote for ctf_Run is over (passed).') and (Count(Acts, ACT_VOTE_START, -1, '') = 0));
  Check('while the map changes no vote starts', Said(5, 'The map is changing, wait a moment.'));

  { ---- the map changes; the first seconds of a map, the starter's wait ---- }
  Acts.Clear;
  CurTick := T0 + 420;
  MapBefore('ctf_Run');
  CurTick := T0 + 720;
  MapAfter('ctf_Run', GS_CTF);
  MapList(LIST5, 1, MAPLIST_MAPCHANGE);
  TickEv(599);
  CurTick := T0 + 780;
  Chat(1, '!lastmap');
  Step;
  Check('no vote in the first seconds of a map', Said(1, 'No map vote in the first 20 s of a map (19 s left).'));
  Acts.Clear;
  CurTick := T0 + 720 + 1201;
  Chat(1, '!lastmap');
  Step;
  Check('the starter waits StarterCooldownSeconds after the start of the vote',
    Said(1, 'Wait 16 s before you start another map vote.'));
  Check('after the change the list moves on: the next map is the one after ctf_Run', Engine.MapVoteNextMap = 'ctf_Missing');

  { ---- a vote that fails: Bob asks for the last map, nobody else votes ---- }
  Acts.Clear;
  Chat(2, '!votelast');
  Step;
  Check('!votelast (!lastmap) asks for the map before this one', (Count(Acts, ACT_VOTE_START, -1, 'ctf_Ash') = 1) and
    Told('Bob wants ctf_Ash: !v or F12 to vote, 20 s, 60% needed (1/5).'));
  Acts.Clear;
  CurTick := T0 + 1921 + 1140;
  TickEv(500);
  Step;
  Check('19 seconds into the vote it still runs', VoteActive and (Count(Acts, ACT_VOTE_END, -1, '') = 0));
  Acts.Clear;
  CurTick := T0 + 1921 + 1200;
  TickEv(499);
  Step;
  Check('after VoteSeconds it fails, once, and the percent goes back',
    Told('The vote for ctf_Ash failed (1/5, 60% needed).') and (Count(Acts, ACT_VOTE_END, -1, '') = 1) and not VoteActive and
    (Count(Acts, ACT_MAP_CHANGE, -1, '') = 0));
  Check('statistics: a start on ctf_Run and nothing won', (MapStat('ctf_Run', 0) = 1) and (MapStat('ctf_Run', 1) = 0) and
    (MapStat('ctf_Ash', 2) = 0));

  { ---- CountSpectators = 1: the spectator counts and votes; a map change that does not come ---- }
  SetCfg(0, 1);
  Acts.Clear;
  CurTick := T0 + 3200;
  Chat(3, '!nextmap');
  Step;
  Check('!nextmap asks for the next map of the list; with CountSpectators the spectator counts',
    (Count(Acts, ACT_VOTE_START, -1, 'ctf_Missing') = 1) and Told('Carl wants ctf_Missing: !v or F12 to vote, 20 s, 60% needed (1/6).'));
  Acts.Clear;
  Chat(4, '!v');
  Chat(6, '!v');
  Step;
  Check('the spectator votes', Told('Spec voted for ctf_Missing (3/6, 60% needed).') and VoteActive);
  Acts.Clear;
  Chat(5, '!v');
  Step;
  Check('4 of 6 is 60% or more: passed', Told('ctf_Missing won the vote (4/6).') and
    (Count(Acts, ACT_MAP_CHANGE, -1, 'ctf_Missing') = 1));
  SetCfg(0, 0);
  Acts.Clear;
  CurTick := T0 + 3200 + 660;
  TickEv(400);
  Step;
  Check('a map change that does not come: everybody hears it, the admins what to look at',
    Told('The server could not change the map to ctf_Missing.') and
    Said(1, '[ZitroStats] map vote: the map did not change to ctf_Missing.') and
    Written('On Linux the server looks for exactly "ctf_Missing.pms".'));

  { ---- the time left, a kick vote, the players ---- }
  Acts.Clear;
  CurTick := T0 + 4000;
  TickEv(20);
  Chat(1, '!map arena2');
  Step;
  Check('no vote with less than MinTimeLeftSeconds left', Said(1, 'Only 20 s of the map are left: a map vote needs 26 s.'));
  Acts.Clear;
  CurTick := T0 + 4060;
  TickEv(500);
  SoldatVote(4, 2, 'Bob');
  Chat(1, '!map arena2');
  Step;
  Check('no map vote while a kick vote of Soldat may run', Said(1, 'A kick vote is running: try again in 21 s.'));
  Acts.Clear;
  CurTick := T0 + 4060 + 1261;
  SetCfg(1, 10);
  Chat(1, '!map arena2');
  Step;
  Check('MinPlayers: the players on the teams', Said(1, 'A map vote needs 10 players on the teams (5 now).'));
  Acts.Clear;
  Chat(6, '!map arena2');
  Step;
  Check('MinPlayers: a spectator who asks for a vote is one of its voters (CountSpectators = 0)',
    Said(6, 'A map vote needs 10 players (6 now: the players on the teams and you).'));
  SetCfg(1, 1);
  Acts.Clear;
  Chat(6, '!map arena2');
  Step;
  Check('CountSpectators = 0: a spectator starts a vote as its voter and a yes, the other spectators do not count',
    (Count(Acts, ACT_VOTE_START, -1, 'Arena2') = 1) and
    Told('Spec wants Arena2: !v or F12 to vote, 20 s, 60% needed (1/6).'));
  Acts.Clear;
  Cmd(0, '/zs_mapvote cancel', SRC_CONSOLE);
  Step;
  Check('the vote of the spectator is cancelled', Told('An admin cancelled the vote for Arena2.') and not VoteActive);

  { ---- AllowAnyMap: a map of the folder; the admin's view and cancel ---- }
  SetCfg(2, 0);
  Acts.Clear;
  Chat(1, '!map arena2');
  Step;
  Check('AllowAnyMap = 0: a map that is only in the folder is refused',
    Said(1, 'Arena2 is not in the maps list (only those maps can be voted).'));
  SetCfg(2, 1);
  Acts.Clear;
  Chat(1, '!map arena2');
  Step;
  Check('AllowAnyMap = 1: the map of the folder is voted', Count(Acts, ACT_VOTE_START, -1, 'Arena2') = 1);
  Acts.Clear;
  Cmd(0, '/zs_mapvote', SRC_CONSOLE);
  Step;
  Check('/zs_mapvote: the settings and the vote that runs',
    Written('[Map vote] on: passes with 60% of the players on the teams and voting spectators, fails after 20 s') and
    Written('[Map vote] running: Arena2, 20 s left, 1/5') and
    Written('[Map vote] asked by Alice just now - /zs_mapvote cancel ends it.') and
    Written('[Map vote] maps list: 5 maps, next ctf_Missing') and Written('[Map vote] maps folder: 7 maps (/zs_maps)'));
  Acts.Clear;
  Cmd(0, '/zs_mapvote cancel', SRC_CONSOLE);
  Step;
  Check('/zs_mapvote cancel: everybody hears it, the console once, the percent goes back',
    Told('An admin cancelled the vote for Arena2.') and Written('[Map vote] The vote was cancelled.') and
    (Count(Acts, ACT_VOTE_END, -1, '') = 1) and not VoteActive);
  Acts.Clear;
  Chat(2, '!zs_mapvote');
  Step;
  Check('/zs_mapvote is for admins', Said(2, 'This command is for admins.'));

  { ---- the vote menu (kind 1) asks for a map of the list; a map change ends a vote ---- }
  Acts.Clear;
  CurTick := T0 + 5500;
  SoldatVote(4, 1, 'CTF_CS_ASHBURY');
  Step;
  Check('the vote menu: a vote for that map, as the list writes it', Count(Acts, ACT_VOTE_START, -1, 'ctf_cs_Ashbury') = 1);
  Acts.Clear;
  CurTick := T0 + 5600;
  MapBefore('ctf_Ash');
  Step;
  Check('a map change ends the vote that runs', Told('The map is changing: the vote for ctf_cs_Ashbury is over.') and
    (Count(Acts, ACT_VOTE_END, -1, '') = 1) and not VoteActive);
  CurTick := T0 + 5900;
  MapAfter('ctf_Ash', GS_CTF);
  MapList(LIST5, 0, MAPLIST_MAPCHANGE);
  TickEv(599);
  Step;

  { ---- nobody left to vote ---- }
  Acts.Clear;
  CurTick := T0 + 5900 + 1300;
  Chat(5, '!map moon');
  Step;
  Check('a map of the folder by a part of its name', Count(Acts, ACT_VOTE_START, -1, 'inf_Moon') = 1);
  Acts.Clear;
  for k := 1 to 5 do
    Leave(k);
  CurTick := CurTick + 60;
  TickEv(500);
  Step;
  Check('everybody on the teams left: the vote ends', Told('The vote for inf_Moon ended: nobody is left to vote.') and
    not VoteActive);

  { ---- one player: the vote passes at once, the clients never see it ---- }
  Acts.Clear;
  Join(8, 'Finn', 'S3008', TEAM_ALPHA, 1, 0);
  CurTick := CurTick + 60;
  TickEv(500);
  Chat(8, '!map arena2');
  Step;
  Check('alone on the teams: passed at once, no vote on the screens, nothing to put back',
    Told('Finn wants Arena2: the vote passed at once (1/1).') and (Count(Acts, ACT_VOTE_START, -1, '') = 0) and
    (Count(Acts, ACT_VOTE_END, -1, '') = 0) and (Count(Acts, ACT_MAP_CHANGE, -1, 'Arena2') = 1));
  k := IndexOfAct(Acts, ACT_MAP_CHANGE, 'Arena2');
  Check('a map that is not the next one: Map.SetMap', (k >= 0) and (P1Of(Acts[k]) = 0));
  CurTick := CurTick + 60;
  MapBefore('Arena2');
  CurTick := CurTick + 300;
  MapAfter('Arena2', GS_DM);
  MapList(LIST5, 0, MAPLIST_MAPCHANGE);
  Step;

  { ---- a voter who leaves takes the vote along; the new player of the slot has not voted ---- }
  Join(1, 'Alice', 'S3001', TEAM_ALPHA, 1, 1);
  Join(2, 'Bob', 'S3002', TEAM_BRAVO, 1, 0);
  Join(3, 'Carl', 'S3003', TEAM_ALPHA, 1, 0);
  Join(4, 'Dora', 'S3004', TEAM_BRAVO, 1, 0);
  CurTick := CurTick + 1300;
  TickEv(500);
  Step;
  Acts.Clear;
  Chat(3, '!map ctf_run');
  Chat(2, '!v');
  Step;
  Check('a vote with five players', Told('Bob voted for ctf_Run (2/5, 60% needed).'));
  Acts.Clear;
  Leave(2);
  CurTick := CurTick + 60;
  TickEv(499);
  Join(2, 'Gina', 'S3009', TEAM_BRAVO, 1, 0);
  Chat(1, '!v');
  Step;
  Check('the vote of the player who left is gone, the new player of the slot has not voted',
    Told('Alice voted for ctf_Run (2/5, 60% needed).') and VoteActive);
  Acts.Clear;
  Cmd(2, 'votemap ctf_Run', SRC_COMMAND);
  Step;
  Check('/votemap <map of the vote> (F12 through the command) is a vote; 3 of 5 passes',
    Told('Gina voted for ctf_Run (3/5, 60% needed).') and Told('ctf_Run won the vote (3/5).'));
  CurTick := CurTick + 60;
  MapBefore('ctf_Run');
  CurTick := CurTick + 300;
  MapAfter('ctf_Run', GS_CTF);
  MapList(LIST5, 1, MAPLIST_MAPCHANGE);
  CurTick := CurTick + 1300;
  TickEv(500);
  Step;

  { ---- the views ---- }
  Acts.Clear;
  Chat(4, '!map');
  Chat(4, '!maps');
  Chat(4, '!allmaps');
  Step;
  Check('!map: the map now, the time left, the next and the last map',
    Said(4, 'Now: ctf_Run (8:20 left)  Next: ctf_Missing  Last: Arena2'));
  Check('!maps: the list with the map being played in brackets, the next and the last map',
    Said(4, 'Maps list: 5 maps [Page 1/1]') and
    Said(4, 'ctf_Ash             [ctf_Run]           ctf_Missing         arena               ctf_cs_Ashbury') and
    SaidLine(4, '[ ] = the map being played  Next: ctf_Missing  Last: Arena2  !map <part> starts a vote'));
  Check('!allmaps: every map of the folder, * = not in the list',
    Said(4, 'All maps of the server: 7 [Page 1/1]') and
    Said(4, 'Arena               Arena2*             ctf_Ash             ctf_cs_Ashbury      [ctf_Run]') and
    Said(4, 'dm_Other*           inf_Moon*') and
    Said(4, '* = not in the maps list, can be voted too  [ ] = the map being played'));

  { !maps and !allmaps with a map: the page that has it, the map marked > < }
  Acts.Clear;
  Chat(4, '!maplist ash');
  Step;
  Check('a player can browse the rotation by name with !maplist',
    IsZitroCommandFrom('!maplist', SRC_CHAT) and IsZitroCommandFrom('/maplist', SRC_CONSOLE) and
    Said(4, 'Maps list: 5 maps [Page 1/1]') and Said(4, '>ctf_Ash<'));
  Acts.Clear;
  Chat(4, '!allmaps ash');
  Step;
  Check('!allmaps <map>: the whole folder at the page of the map, the map marked',
    Said(4, 'All maps of the server: 7 [Page 1/1]') and
    SaidLine(4, 'Arena               Arena2*             >ctf_Ash<           ctf_cs_Ashbury      [ctf_Run]') and
    SaidLine(4, '* = not in the maps list, can be voted too  [ ] = the map being played  > < = the map you asked for'));
  Acts.Clear;
  Chat(4, '!maps ash');
  Step;
  Check('!maps <map>: the page of the map, the map marked; a legend too long for one line takes two',
    SaidLine(4, '>ctf_Ash<           [ctf_Run]           ctf_Missing         arena               ctf_cs_Ashbury') and
    SaidLine(4, '[ ] = the map being played  > < = the map you asked for  Next: ctf_Missing  Last: Arena2') and
    SaidLine(4, '!map <part> starts a vote'));
  Acts.Clear;
  Chat(4, '!maps ctf cs');
  Chat(4, '!maps zzz.pms');
  Chat(4, '!allmaps zzz');
  Step;
  Check('!maps: a space for the "_" of a name; a map the list does not have; !allmaps the same',
    SaidLine(4, 'ctf_Ash             [ctf_Run]           ctf_Missing         arena               >ctf_cs_Ashbury<') and
    SaidLine(4, 'No map of the maps list matches "zzz" - try !searchmap.') and
    SaidLine(4, 'No map of the server matches "zzz".'));
  { a maps list of 70: the page of the map asked for, then the pages of the whole list }
  S := 'dm_Map01';
  for k := 2 to 70 do
    S := S + #10 + Format('dm_Map%.2d', [k]);
  MapList(S, 0, MAPLIST_CHANGED);
  Acts.Clear;
  Chat(4, '!maps map65');
  Step;
  Check('!maps <map> in a list of 70: page 2 of 2, the map marked', Said(4, 'Maps list: 70 maps [Page 2/2]') and
    Said(4, '>dm_Map65<') and Said(4, 'Page 2/2 - /zs_prev goes back'));
  Acts.Clear;
  Cmd(4, '/zs_first', SRC_COMMAND);
  Step;
  Check('... then /zs_first: page 1 of the whole list, nothing marked', Said(4, 'Maps list: 70 maps [Page 1/2]') and
    (Count(Acts, ACT_CONSOLE, 4, '> < =') = 0) and (Count(Acts, ACT_CONSOLE, 4, '>dm_Map') = 0));
  MapList(LIST5, 1, MAPLIST_CHANGED);
  Step;

  { !searchmap: the maps list and the folder, in the order of the vote's search }
  Acts.Clear;
  Chat(4, '!searchmap ash');
  Step;
  Check('!searchmap ash: the maps of the list with the text, the closest first',
    Said(4, 'Map search "ash": 2 maps [Page 1/1]') and SaidLine(4, 'ctf_Ash             ctf_cs_Ashbury') and
    (LinesTo(4) = 2));
  Acts.Clear;
  Chat(4, '!searchmap ctf_');
  Step;
  Check('!searchmap ctf_: every ctf_ map, the shorter first, then the order of the list; the map being played marked',
    Said(4, 'Map search "ctf_": 4 maps [Page 1/1]') and
    SaidLine(4, 'ctf_Ash             [ctf_Run]           ctf_Missing         ctf_cs_Ashbury') and
    SaidLine(4, '[ ] = the map being played'));
  Acts.Clear;
  Chat(4, '!searchmap ar');
  Step;
  Check('!searchmap ar: the maps list first, then a map only the folder has, marked *',
    Said(4, 'Map search "ar": 2 maps [Page 1/1]') and SaidLine(4, 'arena               Arena2*') and
    SaidLine(4, '* = not in the maps list, can be voted too'));
  Acts.Clear;
  Chat(4, '!searchmap o');
  Step;
  EnterCriticalSection(Engine.StateLock);
  try
    Ok := Engine.MapVoteFind('o', Target, Why, Others) and (Target = 'dm_Other');
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('!searchmap o: only the folder has it; the beginning of a word before a part, as the vote picks',
    Said(4, 'Map search "o": 2 maps [Page 1/1]') and SaidLine(4, 'dm_Other*           inf_Moon*') and Ok);
  Acts.Clear;
  Chat(4, '!searchmap ctf cs');
  Chat(4, '!searchmap ctf 2');
  Chat(4, '!searchmap');
  Chat(4, '!searchmap zzz');
  Step;
  Check('!searchmap: a space for the "_", a number at the end is the page, a usage line, nothing found',
    Said(4, 'Map search "ctf cs": 1 map [Page 1/1]') and Said(4, 'Map search "ctf": 4 maps [Page 1/1]') and
    SaidLine(4, 'Usage: !searchmap <part of a map name> [page]') and SaidLine(4, 'No map of the server matches "zzz".'));
  Acts.Clear;
  Chat(4, '!searchmap arena');
  Cmd(4, '/zs_next', SRC_COMMAND);
  Step;
  Check('/zs_next after !searchmap: the search again (one page)', Count(Acts, ACT_CONSOLE, 4, 'Map search "arena": 2 maps') = 2);
  SetCfg(3, MVC_ALL and not MVC_SEARCHMAP);
  Acts.Clear;
  Chat(4, '!searchmap ash');
  Step;
  Check('SearchMapCommand = 0: !searchmap gets no answer', LinesTo(4) = 0);
  SetCfg(3, MVC_ALL);
  Acts.Clear;
  Cmd(0, '/zs_maps', SRC_CONSOLE);
  Step;
  Check('/zs_maps: the folder (from the server folder, no path of the disk) and its maps', Written('[Maps] folder: maps') and
    not Written('[Maps] folder: ' + MapsDir) and Written('[Maps] 7 maps, read at '));
  Check('/zs_maps: the files Linux may not load', Written('[Maps] 2 file(s) not ending in ".pms"') and
    Written('  ctf_Run.PMS, inf_Moon.Pms'));
  Check('/zs_maps: the maps of the list without a file, and in another case than their file',
    Written('[Maps] 1 map(s) of the list have no file in the folder:') and Written('  ctf_Missing') and
    Written('[Maps] 1 map(s) of the list differ from their file in case') and Written('  arena (file Arena.pms)'));
  MakeFile(MapsDir + PathDelim + 'ctf_New.pms', 'map');
  Acts.Clear;
  Cmd(0, '/zs_maps rescan', SRC_CONSOLE);
  Step;
  Check('/zs_maps rescan: the folder is read again', Written('[Maps] Reading the maps folder; you hear when it is done.'));
  k := 0;
  repeat
    Sleep(20);
    Drain;
    Inc(k);
  until Written('[Maps] 8 maps in the folder (1 new, 0 gone), read in ') or (k > 300);
  Check('... and the console hears what changed', Written('[Maps] 8 maps in the folder (1 new, 0 gone), read in '));
  { a folder of two pages: !allmaps <map> opens the second one (the folder is sorted as CompareText
    sorts, "_" after the letters: Arena, Arena2, a_Fill01 ...) }
  for k := 1 to 60 do
    MakeFile(MapsDir + PathDelim + Format('a_Fill%.2d.pms', [k]), 'map');
  Acts.Clear;
  Cmd(0, '/zs_maps rescan', SRC_CONSOLE);
  Step;
  k := 0;
  repeat
    Sleep(20);
    Drain;
    Inc(k);
  until Written('[Maps] 68 maps in the folder (60 new, 0 gone), read in ') or (k > 300);
  Acts.Clear;
  Chat(4, '!allmaps moon');
  Step;
  Check('!allmaps <map> in a folder of 68: page 2 of 2, the map marked',
    Said(4, 'All maps of the server: 68 [Page 2/2]') and
    SaidLine(4, 'a_Fill59*           a_Fill60*           ctf_Ash             ctf_cs_Ashbury      ctf_New*') and
    SaidLine(4, '[ctf_Run]           dm_Other*           >inf_Moon*<'));

  { a long name: !map says it on two lines rather than on one wider than the tables }
  S := 'ctf_A_Very_Long_Name_Of_A_Map_That_Somebody_Made_Up_For_This_Test';
  Acts.Clear;
  MapList('ctf_Run' + #10 + S + #10 + LIST5, 0, MAPLIST_CHANGED);
  Chat(4, '!map');
  Step;
  Check('!map with a long name: two lines', SaidLine(4, 'Now: ctf_Run (8:20 left)') and
    SaidLine(4, 'Next: ' + S + '  Last: Arena2'));
  MapList(LIST5, 1, MAPLIST_CHANGED);
  Step;

  { ---- the switches: !v off (F12 still works), then the whole map vote off ---- }
  SetCfg(3, MVC_ALL and not MVC_VOTE);
  Acts.Clear;
  Chat(4, '!v');
  Step;
  Check('!v switched off: no answer at all (another script may have one)', (LinesTo(4) = 0) and (Broadcasts = 0));
  Acts.Clear;
  Chat(4, '!zitro vote');
  Step;
  Check('!zitro vote without !v: the other commands of the vote', (Count(Acts, ACT_CONSOLE, 4, '!v  ') = 0) and
    Said(4, 'vote for the next map of the list') and Said(4, 'vote for the map played before this one') and
    Said(4, 'vote for a random map') and Said(4, '!map [map]') and Said(4, '!votemap map*') and Said(4, '/votemap map*'));
  SetCfg(3, MVC_ALL and not MVC_MAPS);
  Acts.Clear;
  Chat(4, '!zitro map');
  Step;
  Check('!zitro map with MapsCommand = 0: !maps left out', (Count(Acts, ACT_CONSOLE, 4, '!maps ') = 0) and
    Said(4, '!allmaps [pg|map]') and Said(4, '!searchmap t* [pg]') and Said(4, '!map [map]'));
  SetCfg(3, MVC_ALL);
  Acts.Clear;
  Chat(4, '!zitro vote');
  Chat(4, '!zitro map');
  Step;
  Check('!zitro with every map command on: !v with F12, and !maps', Said(4, 'yes to the vote that runs; the F12 key does it too') and
    Said(4, '!maps [pg|map]'));
  MakeFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini', '[MapVote]' + LineEnding + 'Enabled = 0' + LineEnding +
    'MapsFolder = ' + MapsDir);
  Acts.Clear;
  Cmd(0, '/zs_reload', SRC_CONSOLE);
  Step;
  k := IndexOfAct(Acts, ACT_MAPVOTE, '');
  Check('Enabled = 0: main.pas hears it (Soldat''s own vote runs again), /votemap is the server''s',
    (k >= 0) and (P1Of(Acts[k]) = 0) and (Engine.MapVoteSlash = 0));
  Acts.Clear;
  CurTick := CurTick + 60;
  i := MapStat('ctf_Run', 0);
  Chat(3, '!nextmap');
  SoldatVote(3, 1, 'ctf_Missing');
  Step;
  Check('Enabled = 0: the commands are left to other scripts, Soldat''s vote only counted',
    (LinesTo(3) = 0) and (Count(Acts, ACT_VOTE_START, -1, '') = 0) and (MapStat('ctf_Run', 0) = i + 1));
  MakeFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini', '[MapVote]' + LineEnding + 'MapsFolder = ' + MapsDir +
    LineEnding + 'GapSeconds = 0');
  Cmd(0, '/zs_reload', SRC_CONSOLE);
  Step;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.CommandsPerSecond := 100000;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;

  { ---- the script is loaded again while the library keeps running ---- }
  Acts.Clear;
  CurTick := CurTick + 60;
  Chat(4, '!map ash');
  Step;
  Check('a vote before the reload', Count(Acts, ACT_VOTE_START, -1, 'ctf_Ash') = 1);
  Acts.Clear;
  Engine.NoteScriptReloaded;
  MapAfter('ctf_Run', GS_CTF);
  MapList(LIST5, 1, MAPLIST_START);
  Step;
  Check('the vote of the script before is over', Told('The script was loaded again: the vote for ctf_Ash is over.') and
    (Count(Acts, ACT_VOTE_END, -1, '') = 1));
  Check('the admins hear that the script runs again with the data the library kept',
    Written('ZitroStats ' + ZS_VERSION_STR + ': script compiled and running (library kept its data: ') and
    Said(1, 'script compiled and running (library kept its data: '));
  Acts.Clear;
  CurTick := CurTick + 60;
  Chat(8, '!map ash');
  Step;
  Check('after a reload in the middle of a map a vote starts at once', Count(Acts, ACT_VOTE_START, -1, 'ctf_Ash') = 1);
  { nobody online: no notice }
  Acts.Clear;
  for k := 1 to 8 do
    Leave(k);
  MapList(LIST5, 1, MAPLIST_START);
  Step;
  Check('a start with nobody online says nothing', Count(Acts, ACT_WRITELN, -1, 'script compiled and running') = 0);

  { ---- [MapVote] ShuffleMapList and /randomizemaplist: the list in a random order, the map that runs at its place ---- }
  Acts.Clear;
  DeleteFile(Root + PathDelim + 'mapslist_random.txt');
  Cmd(0, '/randomizemaplist', SRC_CONSOLE);
  Step;
  { the list in the order of the file (Picks is sorted) }
  Picks.Clear;
  Picks.Sorted := False;
  if FileExists(Root + PathDelim + 'mapslist_random.txt') then
    Picks.LoadFromFile(Root + PathDelim + 'mapslist_random.txt');
  S := '';
  for k := 0 to Picks.Count - 1 do
    S := S + Picks[k] + #10;
  Check('/randomizemaplist: the list goes to mapslist_random.txt and main.pas loads it',
    (Count(Acts, ACT_MAPLIST_LOAD, -1, 'mapslist_random') = 1) and (Picks.Count = 5));
  Check('/randomizemaplist: every map once, the one that runs (ctf_Run) keeps its place',
    (Picks.Count = 5) and (Picks[1] = 'ctf_Run') and (Picks.IndexOf('ctf_Ash') >= 0) and (Picks.IndexOf('ctf_Missing') >= 0) and
    (Picks.IndexOf('arena') >= 0) and (Picks.IndexOf('ctf_cs_Ashbury') >= 0));
  Check('/randomizemaplist: the console hears it and the next map',
    Count(Acts, ACT_WRITELN, -1, 'The maps list is shuffled: 5 maps in a random order, next: ') +
    Count(Acts, ACT_CONSOLE, -1, 'The maps list is shuffled: 5 maps in a random order, next: ') = 1);
  Picks.Clear;
  Picks.Sorted := True;
  Join(5, 'Eve', 'S9005', TEAM_ALPHA, 1, 0);
  Step;
  Acts.Clear;
  Cmd(5, '/randomizemaplist', SRC_COMMAND);
  Step;
  Check('/randomizemaplist of a player who is no admin: refused, nothing loaded',
    Said(5, 'This command is for admins.') and (Count(Acts, ACT_MAPLIST_LOAD, -1, '') = 0));
  { ---- [MapVote] ShuffleMapList = off, start, hours, round ---- }
  { hours, the default (1 in the files of 7.23.0 and before): at the start of the server and every ShuffleHours }
  ShuffleSetting('1');
  Check('hours: a start of the server shuffles the list', Loads(LIST5, 1, MAPLIST_START) and
    Written('maps list shuffled (ShuffleMapList): 5 maps'));
  S := RandomList;
  Check('hours: the list main.pas sends back once loaded is no start, no second shuffle', not Loads(S, 1, MAPLIST_CHANGED));
  Check('hours: /recompile keeps the random order', not Loads(S, 1, MAPLIST_START) and
    Written('maps list kept in its random order (ShuffleMapList = hours)'));
  Check('hours: the last map of the list changes nothing', not Loads(S, 4, MAPLIST_MAPCHANGE));
  ShuffledAgo(24 * 3600 - 60);
  Check('hours: nothing a minute before the 24 h are over', not Loads(S, 2, MAPLIST_MAPCHANGE));
  Acts.Clear;
  Cmd(0, '/zs_mapvote', SRC_CONSOLE);
  Step;
  Check('/zs_mapvote says when the next order comes', Written('[Map vote] order of the list: random, another one every 24 h: the next in '));
  ShuffledAgo(24 * 3600 + 1);
  Check('hours: after 24 h it waits for a map change', not Loads(S, 2, MAPLIST_CHANGED));
  Check('hours: the first map change after 24 h brings another order', Loads(S, 2, MAPLIST_MAPCHANGE) and
    Written('maps list shuffled after 24 h (ShuffleMapList): 5 maps'));
  S := RandomList;
  Check('hours: ... and the 24 h begin again', not Loads(S, 3, MAPLIST_MAPCHANGE));
  { ShuffleHours of the file }
  ShuffleSetting('hours' + LineEnding + 'ShuffleHours = 2');
  ShuffledAgo(2 * 3600 + 1);
  Check('ShuffleHours = 2', Loads(S, 1, MAPLIST_MAPCHANGE) and Written('maps list shuffled after 2 h (ShuffleMapList): 5 maps'));
  { start: only then }
  ShuffleSetting('start');
  S := RandomList;
  ShuffledAgo(2000 * 3600);
  Check('start: no other order while the server runs', not Loads(S, 2, MAPLIST_MAPCHANGE) and not Loads(S, 4, MAPLIST_MAPCHANGE));
  Check('start: another one at the start', Loads(LIST5, 1, MAPLIST_START) and Written('maps list shuffled (ShuffleMapList): 5 maps'));
  { round: the last map of the list, once }
  ShuffleSetting('round');
  Check('round: a start of the server shuffles the list', Loads(LIST5, 1, MAPLIST_START));
  S := RandomList;
  ShuffledAgo(2000 * 3600);
  Check('round: the map before the last one changes nothing', not Loads(S, 3, MAPLIST_MAPCHANGE));
  Check('round: the last map of the list shuffles it for the next round', Loads(S, 4, MAPLIST_MAPCHANGE) and
    Written('maps list shuffled for its next round (ShuffleMapList): 5 maps'));
  Check('round: the list that comes back on the same map is not shuffled again', not Loads(RandomList, 4, MAPLIST_CHANGED));
  Check('the website hears when the list went in its random order', Abs(UnixNow - RandomSaid) <= 60);
  { off: the order of the file comes back at once, and stays }
  Acts.Clear;
  ShuffleSetting('off');
  Check('off: mapslist.txt is loaded again at once', (Count(Acts, ACT_MAPLIST_LOAD, -1, 'mapslist') = 1) and
    (Count(Acts, ACT_MAPLIST_LOAD, -1, 'mapslist_random') = 0) and
    Written('maps list in the order of mapslist.txt again (ShuffleMapList = off)'));
  Check('off: no random order at a start or later', not Loads(LIST5, 1, MAPLIST_START) and not Loads(LIST5, 4, MAPLIST_MAPCHANGE));
  Check('off: the website hears that the order is the one of mapslist.txt', RandomSaid = 0);
  Acts.Clear;
  ShuffleSetting('off');
  Check('off: a reload without a change loads nothing', Count(Acts, ACT_MAPLIST_LOAD, -1, '') = 0);
  { switched on while the server runs: with the next map }
  Acts.Clear;
  ShuffleSetting('1');
  Check('hours, switched on while the server runs: the map being played stays as it is', Count(Acts, ACT_MAPLIST_LOAD, -1, '') = 0);
  Check('hours, switched on while the server runs: a random order with the next map', Loads(LIST5, 2, MAPLIST_MAPCHANGE) and
    Written('maps list shuffled (ShuffleMapList): 5 maps'));

  { ---- the map lists of the website (7.5.0): !lists, !list (!maplistid), !randomlist ---- }
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.CommandsPerSecond := 100000;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  CurTick := CurTick + 1300;
  TickEv(500);
  Step;
  Acts.Clear;
  Chat(5, '!lists');
  Step;
  Check('!lists without the website (no [MySQL], no lists): no answer, the help leaves them out',
    LinesTo(5) = 0);
  Acts.Clear;
  Chat(5, '!zitro map');
  Chat(5, '!zitro vote');
  Step;
  Check('!zitro without the lists: no !lists', (Count(Acts, ACT_CONSOLE, 5, '!lists') = 0) and
    (Count(Acts, ACT_CONSOLE, 5, '!randomlist') = 0) and Said(5, 'Commands for "map"'));
  SetLists(1);
  Acts.Clear;
  Chat(5, '!lists');
  Step;
  Check('!lists: popular first (as read), maps, pins and the author, the commands below',
    Said(5, 'Map lists of the website: 4 [Page 1/1]') and
    SaidLine(5, '#12    Hard jumps for the evening (5 maps, 3 pins) - WeZzZzdy') and
    SaidLine(5, '#7     Only one to vote (3 maps)') and
    SaidLine(5, '#5     Outside the list (2 maps, 1 pin) - Kim') and
    Said(5, '#30    ' + StringOfChar('T', 45) + '... (0 maps) - AAAA') and
    SaidLine(5, '!list <number> = the maps of a list  !randomlist <number> = a vote for a random map of it'));
  Acts.Clear;
  Chat(5, '!lists only 2');
  Chat(5, '!lists qqq');
  Step;
  Check('!lists <text> [page]: the lists whose title or author holds it, the page kept in range',
    Said(5, 'Map lists with "only": 1 [Page 1/1]') and SaidLine(5, '#7     Only one to vote (3 maps)') and
    SaidLine(5, 'No public map list matches "qqq" - !lists shows them all.'));
  Acts.Clear;
  Chat(5, '!list 12');
  Step;
  Check('!list: the maps with a file in the case of the folder, * outside the maps list, [ ] the map played',
    Said(5, 'List #12: Hard jumps for the evening [Page 1/1]') and
    SaidLine(5, 'by WeZzZzdy, 5 maps (1 without a file on this server, not shown)') and
    SaidLine(5, 'ctf_Ash             [ctf_Run]           dm_Other*           inf_Moon*') and
    SaidLine(5, '* = not in the maps list, can be voted too  [ ] = the map being played') and
    SaidLine(5, '!randomlist 12 = a vote for a random one'));
  Acts.Clear;
  Chat(5, '!maplistid #7');
  Chat(5, '!list 30');
  Step;
  Check('!maplistid #7 = !list 7; a list without maps says so',
    Said(5, 'List #7: Only one to vote [Page 1/1]') and SaidLine(5, '3 maps (1 without a file on this server, not shown)') and
    SaidLine(5, '[ctf_Run]           ctf_Ash') and SaidLine(5, 'The list has no maps yet.'));
  Acts.Clear;
  Chat(5, '!list');
  Chat(5, '!list x');
  Chat(5, '!list 999');
  Chat(5, '!list 12 0');
  Step;
  Check('!list: the usage, an unknown list, a page that is no page',
    (Count(Acts, ACT_CONSOLE, 5, 'Usage: !list <number> [page] - !lists shows the numbers of the lists.') = 3) and
    SaidLine(5, 'No public list #999 on this server (!lists shows them; the lists are read again every 5 minutes).'));
  SetCfg(2, 0);
  Acts.Clear;
  Chat(5, '!randomlist 5');
  Step;
  Check('!randomlist with AllowAnyMap = 0: a list of maps outside the maps list has none to vote for',
    SaidLine(5, 'No map of list #5 can be voted here: only maps of the maps list can be voted.') and
    (Count(Acts, ACT_VOTE_START, -1, '') = 0));
  SetCfg(2, 1);
  Acts.Clear;
  Chat(5, '!randomlist');
  Cmd(0, '/randomlist 7', SRC_CONSOLE);
  Step;
  Check('!randomlist: the usage; the console cannot vote',
    SaidLine(5, 'Usage: !randomlist <number> - !lists shows the numbers of the lists.') and
    Written('The map vote is for players on the server.'));
  Acts.Clear;
  Chat(5, '!randomlist 7');
  Step;
  Check('!randomlist 7: neither the map played nor the map without a file, the reason to everyone',
    Told('Eve wants ctf_Ash') and Told('Random pick from list #7 (Only one to vote): ctf_Ash.'));
  SetCfg(3, MVC_ALL and not MVC_LISTS);
  Acts.Clear;
  Chat(5, '!lists');
  Chat(5, '!list 12');
  Step;
  Check('ListCommands = 0: no answer (another script may have one)', LinesTo(5) = 0);
  SetCfg(3, MVC_ALL and not MVC_RANDOMMAP);
  Acts.Clear;
  Chat(5, '!randomlist 7');
  Chat(5, '!lists');
  Step;
  Check('RandomMapCommand = 0: !randomlist gives no answer, !lists does not offer it',
    (Count(Acts, ACT_CONSOLE, 5, 'randomlist') = 0) and SaidLine(5, '!list <number> = the maps of a list'));
  SetCfg(3, MVC_ALL);
  Acts.Clear;
  Chat(5, '!zitro map');
  Step;
  Check('!zitro with the lists: !lists and !list with the maps', Said(5, '!lists [t] [pg]') and Said(5, '!list nr* [pg]'));
  Acts.Clear;
  Chat(5, '!zitro vote');
  Step;
  Check('... and !randomlist with the votes', Said(5, '!randomlist nr*'));
  SetLists(2);
  Acts.Clear;
  Chat(5, '!lists');
  Step;
  Check('lists that cannot be read: said', SaidLine(5, 'The map lists of the website cannot be read on this server now.'));

  { ---- 7.5.3: a rotation the website changed (mapslist.txt loaded again) is shuffled again with ShuffleMapList = 1 ---- }
  MakeFile(Root + PathDelim + 'mapslist.txt', LIST5);
  DeleteFile(Root + PathDelim + 'script' + PathDelim + 'rotation.ack');
  MakeRaw(Root + PathDelim + 'script' + PathDelim + 'rotation.request', '0123456789abcdef0123456789abcdef');
  { PollRotation reads the request at most every 5 s }
  Sleep(5300);
  Acts.Clear;
  CurTick := CurTick + 60;
  TickEv(450);
  Step;
  k := IndexOfAct(Acts, ACT_MAPLIST_LOAD, 'mapslist');
  Check('7.5.3 rotation: the request of the website loads mapslist.txt', (k >= 0) and (TextOf(Acts[k]) = 'mapslist'));
  Acts.Clear;
  MapList(LIST5, 1, MAPLIST_CHANGED);
  Step;
  Check('7.5.3 rotation: the list of the file is confirmed, then shuffled again (ShuffleMapList = 1)',
    FileExists(Root + PathDelim + 'script' + PathDelim + 'rotation.ack') and
    (Count(Acts, ACT_MAPLIST_LOAD, -1, 'mapslist_random') = 1) and
    Written('maps list shuffled after the change of the rotation (ShuffleMapList): 5 maps'));
  Acts.Clear;
  MapList(LIST5, 1, MAPLIST_CHANGED);
  Step;
  Check('7.5.3 rotation: a confirmed request is not shuffled twice', Count(Acts, ACT_MAPLIST_LOAD, -1, '') = 0);

  { ---- 7.5.3: !resflag, a vote of the chat to put the flags back in their bases ---- }
  { the vote of !randomlist 7 above passed: its map change comes now }
  MapBefore('ctf_Ash');
  CurTick := CurTick + 60;
  MapAfter('ctf_Ash', GS_CTF);
  Join(6, 'Finn', 'S9006', TEAM_BRAVO, 1, 0);
  Join(7, 'Gina', 'S9007', TEAM_ALPHA, 1, 0);
  CurTick := CurTick + 60;
  TickEv(440);
  Step;
  Acts.Clear;
  Chat(5, '!resflag');
  Step;
  Check('!resflag before main.pas 7.5.3 said which flags the map has: refused',
    SaidLine(5, 'The flag reset needs main.pas 7.5.3 or newer on this server.') and not VoteActive);
  FlagEv(0, FLAG_INBASE, 3, 3 or FLAG_INFO_EXISTS);
  Acts.Clear;
  Chat(5, '!resflag');
  Step;
  Check('7.5.4: !resflag with both flags in their bases can reset them (the cooldown of Eve''s map vote holds here)',
    Said(5, 'before you start another vote.') and not Said(5, 'nothing to reset') and not VoteActive);
  FlagEv(0, FLAG_INBASE, 2, 3 or FLAG_INFO_EXISTS);
  Acts.Clear;
  Chat(5, '!resflag');
  Step;
  Check('!resflag keeps the cooldown of the starter of a map vote', Said(5, 'before you start another vote.') and
    not VoteActive);
  Acts.Clear;
  Chat(6, '!resflag');
  Step;
  Check('!resflag: a vote of the chat for both flags (7.5.4: the blue one in its base too), no dialog of Soldat',
    Told('Finn wants the flags back in the base: !v or !resflag to vote, 20 s, 60% needed (1/3).') and VoteActive and
    (Count(Acts, ACT_VOTE_START, -1, '') = 0));
  Acts.Clear;
  Chat(7, '!map run');
  Step;
  Check('a map vote waits for the flag reset, with the keys of that vote',
    Said(7, 'A vote for the flag reset is running (') and Said(7, '!v or !resflag to vote for it.') and
    (Count(Acts, ACT_VOTE_START, -1, '') = 0));
  Acts.Clear;
  Chat(5, '!v');
  Step;
  k := IndexOfAct(Acts, ACT_FLAG_RESET, '');
  Check('!v passes the flag reset: main.pas is asked for both flags, no map change',
    Told('Eve voted for the flag reset (2/3, 60% needed).') and Told('The flag reset passed (2/3).') and (k >= 0) and
    (P1Of(Acts[k]) = 3) and (Count(Acts, ACT_MAP_CHANGE, -1, '') = 0) and (Count(Acts, ACT_VOTE_END, -1, '') = 0) and
    not VoteActive);
  Acts.Clear;
  FlagEv(0, FLAG_RESET, 1, 3);
  Step;
  Check('main.pas put the red flag back, the blue one was taken meanwhile: everybody hears both',
    Told('The red flag is back in its base.') and Told('The flag reset left the blue flag as it was: taken meanwhile.'));
  { both out: Gina starts, Eve says yes with !resflag (her cooldown does not hold a yes) }
  FlagEv(0, FLAG_INBASE, 0, 3 or FLAG_INFO_EXISTS);
  Acts.Clear;
  Chat(7, '!resflag');
  Chat(5, '!resflag');
  Step;
  k := IndexOfAct(Acts, ACT_FLAG_RESET, '');
  Check('!resflag of a second player is a yes: both flags asked for', Told('Gina wants the flags back in the base') and
    (k >= 0) and (P1Of(Acts[k]) = 3));
  Acts.Clear;
  FlagEv(0, FLAG_RESET, 2, 3 or 4);
  Step;
  Check('the answer of main.pas: the blue flag back, the red one without a spawn point (no line for the players)',
    Told('The blue flag is back in its base.') and (Count(Acts, ACT_BROADCAST, -1, 'red flag') = 0));
  Acts.Clear;
  FlagEv(0, FLAG_RESET, 0, 1);
  Step;
  Check('a flag taken meanwhile: left as it was', Told('The flag reset left the red flag as it was: taken meanwhile.'));
  { a carried flag stays with its carrier }
  CurTick := CurTick + 60 * 50;
  TickEv(380);
  FlagEv(6, FLAG_GRAB, TEAM_ALPHA, 0);
  FlagEv(7, FLAG_GRAB, TEAM_BRAVO, 0);
  FlagEv(0, FLAG_INBASE, 0, 3 or FLAG_INFO_EXISTS);
  Acts.Clear;
  Chat(5, '!resflag');
  Step;
  Check('!resflag with both flags carried: nothing to reset',
    SaidLine(5, 'Every flag is carried: nothing to reset.') and not VoteActive);
  FlagEv(6, FLAG_DROP, TEAM_ALPHA, 0);
  FlagEv(7, FLAG_DROP, TEAM_BRAVO, 0);
  SetCfg(3, MVC_ALL and not MVC_RESFLAG);
  Acts.Clear;
  Chat(5, '!resflag');
  Chat(5, '!zitro');
  Step;
  Check('FlagResetCommand = 0: no answer, !zitro leaves it out', (Count(Acts, ACT_CONSOLE, 5, '!resflag') = 0) and
    (Count(Acts, ACT_CONSOLE, 5, 'reset') = 0) and (Count(Acts, ACT_BROADCAST, -1, '') = 0) and not VoteActive);
  SetCfg(3, MVC_ALL);
  Acts.Clear;
  Chat(5, '!zitro');
  Step;
  Check('!zitro names !resflag', Said(5, '!resflag'));
  Acts.Clear;
  Chat(5, '!resflag');
  Step;
  Check('!resflag after the drops: the vote starts', Told('Eve wants the flags back in the base') and VoteActive);
  Acts.Clear;
  MapBefore('ctf_Ash');
  Step;
  Check('a map change ends the flag reset like a map vote', Told('The map is changing: the vote for the flag reset is over.') and
    not VoteActive and (Count(Acts, ACT_VOTE_END, -1, '') = 0));
  { 7.12.0: !fixflag and !fixflags are other names of !resflag - the same vote, switch and rules }
  CurTick := CurTick + 60;
  MapAfter('ctf_Ash', GS_CTF);
  CurTick := CurTick + 60 * 50;
  TickEv(380);
  FlagEv(0, FLAG_INBASE, 0, 3 or FLAG_INFO_EXISTS);
  Step;
  SetCfg(3, MVC_ALL and not MVC_RESFLAG);
  Acts.Clear;
  Chat(6, '!fixflag');
  Chat(6, '!fixflags');
  Step;
  Check('7.12.0: FlagResetCommand = 0 silences !fixflag and !fixflags as well',
    (Count(Acts, ACT_CONSOLE, 6, 'reset') = 0) and (Count(Acts, ACT_BROADCAST, -1, '') = 0) and not VoteActive);
  SetCfg(3, MVC_ALL);
  Acts.Clear;
  Chat(6, '!zitro fixflag');
  Step;
  Check('7.12.0: !zitro names !fixflag and !fixflags beside !resflag', Said(6, 'ZitroStats - !resflag') and
    Said(6, 'Other names: !fixflag, !fixflags'));
  Acts.Clear;
  Chat(6, '!FixFlag');
  Step;
  Check('7.12.0: !fixflag starts the flag reset like !resflag', Told('Finn wants the flags back in the base: !v or !resflag') and
    VoteActive);
  Acts.Clear;
  Chat(7, '!fixflags');
  Step;
  k := IndexOfAct(Acts, ACT_FLAG_RESET, '');
  Check('7.12.0: !fixflags of a second player is a yes: the reset passes, both flags asked for', (k >= 0) and
    (P1Of(Acts[k]) = 3) and not VoteActive);

  Check('every line fits LINE_W', AllFit(Worst));
  if Worst <> '' then
    WriteLn('       too wide: ', Worst);
  AllActs.SaveToFile(Root + PathDelim + 'actions.txt');

  Engine.Free;
  Picks.Free;
  Acts.Free;
  AllActs.Free;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Failures);
end.
