program test_fixpoints;

{ /zs_fixpoints (5.8, zs_fixpoints): the one-time repair of the points the daily balance and check
  points paid before 5.8 to accounts that only joined.
  Part 1 runs the rules on a TStatsDB of its own: the model against values a repair of an older copy
  found (7.7.0: cases A..I and made-up names, no players' names), each of the three rules and where each stops, their order,
  the plan and its CSV, the day, week, month and season, and a second run that finds nothing.
  Part 2 runs the command in an engine on a folder of its own (Engine = local): only admins, the
  preview changes nothing, apply waits for nobody's /yes but for the backup, changes the accounts,
  writes the CSV and one line of audit.log, a second apply is refused, and the journal keeps it
  all over a restart. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_config, zs_db, zs_rank, zs_rules, zs_matrix, zs_fixpoints,
  zs_engine;

var
  Failures: Integer = 0;
  Cfg: TZSConfig;
  DB: TStatsDB;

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

{ ---------------- part 1: the rules on a database of their own ---------------- }

{ an account: points, kills, deaths, seconds played and the day of its last session that counts (0 =
  none, as for a visitor before 5.8) }
function MkIn(D: TStatsDB; const Name: AnsiString; Points, Kills, Deaths: LongInt; Seconds: Int64;
  ActiveDay: LongInt): LongInt;
var
  P: PPlayerProfile;
begin
  Result := D.CreateProfile(Name, '', 'HW-' + Name, '1.1.1.1', 1000);
  P := D.Profiles[Result];
  P^.Points := Points;
  P^.Kills := Kills;
  P^.Deaths := Deaths;
  P^.TimePlayed := Seconds;
  P^.ActivityForProtectDays := ActiveDay;
  P^.LastPlayedTime := D.NowValue - 1;
  D.Touch(Result);
  D.RefreshRanks(Result);
end;

function Mk(const Name: AnsiString; Points, Kills, Deaths: LongInt; Seconds: Int64; ActiveDay: LongInt): LongInt;
begin
  Result := MkIn(DB, Name, Points, Kills, Deaths, Seconds, ActiveDay);
end;

{ a [Matrix] record of the account on Map }
procedure MapIn(D: TStatsDB; Index: LongInt; const Map: AnsiString; Kills, Deaths, Selfkills, Teamkills, Caps,
  Points: LongInt);
var
  R: PPlayerMapStats;
begin
  R := D.PM.Items[D.PM.Obtain(D.Profiles[Index]^.ID, D.PM.MapNumber(Map, True), D.NowValue)];
  R^.Kills := Kills;
  R^.Deaths := Deaths;
  R^.Selfkills := Selfkills;
  R^.Teamkills := Teamkills;
  R^.Caps := Caps;
  R^.Points := Points;
end;

procedure MkMap(Index: LongInt; const Map: AnsiString; Kills, Deaths, Selfkills, Teamkills, Caps, Points: LongInt);
begin
  MapIn(DB, Index, Map, Kills, Deaths, Selfkills, Teamkills, Caps, Points);
end;

function Pr(Index: LongInt): PPlayerProfile;
begin
  Result := DB.Profiles[Index];
end;

function RuleOf(Index: LongInt; out NewPts: LongInt): LongInt;
begin
  Result := FixRuleOf(DB, Cfg, Index, NewPts);
end;

function Gives(Index, Rule, Points: LongInt): Boolean;
var
  NewPts: LongInt;
begin
  Result := (RuleOf(Index, NewPts) = Rule) and (NewPts = Points);
  if not Result then
    WriteLn(Format('       #%d %s: rule %d, %d points (expected rule %d, %d)', [Pr(Index)^.ID, Pr(Index)^.ActiveName,
      RuleOf(Index, NewPts), NewPts, Rule, Points]));
end;

{ the model of an account with these fights, against opponents of 1000 points }
function Model(Kills, Deaths, UnderFire, Forced: LongInt): LongInt;
var
  k: LongInt;
begin
  k := Mk('model' + IntToStr(DB.ProfileCount), 1000, Kills, Deaths, 60, 0);
  Pr(k)^.SelfkillsUnderFire := UnderFire;
  Pr(k)^.ForcedSelfkills := Forced;
  Result := FixModelPoints(Cfg, Pr(k)^, FIX_MODEL_OPPONENT);
end;

procedure SetPeriods(Index: LongInt; T: Double; DayAgo, WeekAgo, MonthAgo: Double; Day, Week, Month: LongInt;
  Season, SeasonPts: LongInt);
begin
  Pr(Index)^.Period[PERIOD_DAY].Key := DayKey(T - DayAgo);
  Pr(Index)^.Period[PERIOD_DAY].PointsDelta := Day;
  Pr(Index)^.Period[PERIOD_WEEK].Key := WeekKey(T - WeekAgo);
  Pr(Index)^.Period[PERIOD_WEEK].PointsDelta := Week;
  Pr(Index)^.Period[PERIOD_MONTH].Key := MonthKey(T - MonthAgo);
  Pr(Index)^.Period[PERIOD_MONTH].PointsDelta := Month;
  Pr(Index)^.SeasonId := Season;
  Pr(Index)^.SeasonPoints := SeasonPts;
end;

procedure RulesPart;
var
  T: Double;
  Today, a, b, c, d, e, f, g, h, m, m2, m3, n, n2, o, q, r, s, w, Low, NewPts, k, Before: LongInt;
  Plan, Again: TFixPlan;
  Cfg2: TZSConfig;
  Csv: TStringList;
  Top: TFixChanges;
  Ok: Boolean;
begin
  SetConfigDefaults(Cfg);
  { a Wednesday in the middle of a month: yesterday is the same week and month }
  T := EncodeDate(2026, 11, 18) + EncodeTime(15, 0, 0, 0);
  DB := TStatsDB.Create;
  DB.SetNow(T);
  DB.Server.SeasonId := 3;
  Today := DayKey(T);

  { the model gives what a repair of an older copy found (zs_reset model, opponents 1000), but for the
    selfkills forced on an opponent: zs_reset paid them with the roles of the killer and the victim
    swapped and cut instead of rounded (case C 722, case G 1399); the model pays them as the
    engine does }
  Check('model: case A, 12 kills, 42 deaths, 3 selfkills under fire: 613', Model(12, 42, 3, 0) = 613);
  Check('model: case B, 87 kills, 109 deaths: 903', Model(87, 109, 0, 0) = 903);
  Check('model: case C, 4/20, 2 under fire, 1 forced: 725', Model(4, 20, 2, 1) = 725);
  Check('model: case D, 40/27: 1141', Model(40, 27, 0, 0) = 1141);
  Check('model: case E, 73/170/2/1: 637', Model(73, 170, 2, 1) = 637);
  Check('model: case F, 29/17/3: 1137', Model(29, 17, 3, 0) = 1137);
  Check('model: case G, 657/270/6/23: 1389', Model(657, 270, 6, 23) = 1389);
  Check('model: case H, 0/4: 914', Model(0, 4, 0, 0) = 914);
  Check('model: case I, 22/8: 1221', Model(22, 8, 0, 0) = 1221);
  Check('model: no fight = StartingPoints', Model(0, 0, 0, 0) = 1000);
  Cfg.MinimumPoints := 900;
  Check('model: never below MinimumPoints', Model(0, 200, 0, 0) = 900);
  Cfg.MinimumPoints := 0;
  { the rest of the part counts the accounts it makes itself }
  DB.Free;
  DB := TStatsDB.Create;
  DB.SetNow(T);
  DB.Server.SeasonId := 3;

  { rule 1: no session that counts, fewer than 20 kills and deaths }
  a := Mk('Visitor', 2296, 0, 4, 120, 0);
  b := Mk('Nineteen', 1500, 10, 9, 600, 0);
  c := Mk('Twenty', 1500, 10, 10, 600, 0);
  d := Mk('Counted', 1500, 10, 9, 600, Today - 30);
  e := Mk('AtStart', 1000, 0, 0, 0, 0);
  Low := Mk('Below', 990, 0, 2, 60, 0);
  Check('rule 1: a visitor without a session that counts goes to StartingPoints', Gives(a, FIX_START, 1000));
  Check('rule 1: 19 kills and deaths still are a visitor', Gives(b, FIX_START, 1000));
  Check('rule 1 stops at 20 kills and deaths: the model takes the account', Gives(c, FIX_MODEL, Model(10, 10, 0, 0)));
  Check('rule 1 stops at a session that counts: the model takes the account', Gives(d, FIX_MODEL, Model(10, 9, 0, 0)));
  Check('no rule takes an account at StartingPoints', Gives(e, FIX_NONE, 1000));
  Check('no rule takes an account below StartingPoints', Gives(Low, FIX_NONE, 990));

  { rule 2: [Matrix] saw the whole account, on two maps together }
  f := Mk('Viewer', 2519, 10, 2, 577, Today - 30);
  Pr(f)^.Selfkills := 8;
  Pr(f)^.FlagsScore := 1;
  MkMap(f, 'ctf_Ash', 6, 1, 5, 0, 1, -40);
  MkMap(f, 'ctf_Laos', 4, 1, 3, 0, 0, -25);
  Check('rule 2: covered on two maps: StartingPoints + the matrix points (2519 -> 935)', Gives(f, FIX_MATRIX, 935));
  { rule 1 comes first: a covered visitor goes to StartingPoints, not to its matrix points }
  g := Mk('Silent', 2296, 0, 4, 120, 0);
  MkMap(g, 'ctf_Ash', 0, 4, 0, 0, 0, -86);
  Check('rule 1 before rule 2: a covered visitor gets StartingPoints, not 914', Gives(g, FIX_START, 1000));
  { covered, but the matrix gives more than it has: it stays, and the model does not take it }
  h := Mk('Earned', 1100, 12, 10, 482, Today - 3);
  MkMap(h, 'ctf_Ash', 12, 10, 0, 0, 0, 150);
  Check('rule 2 never raises, and a covered account is no case for the model', Gives(h, FIX_NONE, 1100));
  { covered only in part: the model }
  m := Mk('Selfkills', 1388, 29, 17, 1283, Today - 3);
  Pr(m)^.SelfkillsUnderFire := 3;
  Pr(m)^.Selfkills := 3;
  MkMap(m, 'ctf_Ash', 29, 17, 2, 0, 0, 50);
  Check('a selfkill [Matrix] did not see: not covered, the model takes it', Gives(m, FIX_MODEL, 1137));
  m2 := Mk('Teamkill', 1388, 29, 17, 1283, Today - 3);
  Pr(m2)^.SelfkillsUnderFire := 3;
  Pr(m2)^.Teamkills := 1;
  MkMap(m2, 'ctf_Ash', 29, 17, 0, 0, 0, 50);
  Check('a teamkill [Matrix] did not see: the model', Gives(m2, FIX_MODEL, 1137));
  m3 := Mk('Capture', 1388, 29, 17, 1283, Today - 3);
  Pr(m3)^.SelfkillsUnderFire := 3;
  Pr(m3)^.FlagsScore := 2;
  MkMap(m3, 'ctf_Ash', 29, 17, 0, 0, 1, 50);
  Check('a capture [Matrix] did not see: the model', Gives(m3, FIX_MODEL, 1137));
  { MinimumPoints under the matrix sum }
  Cfg2 := Cfg;
  Cfg2.MinimumPoints := 950;
  w := Mk('Loser', 1500, 3, 15, 900, Today - 3);
  MkMap(w, 'ctf_Ash', 3, 15, 0, 0, 0, -200);
  Check('rule 2: never below MinimumPoints (800 -> 950)', (FixRuleOf(DB, Cfg2, w, NewPts) = FIX_MATRIX) and (NewPts = 950));
  Check('rule 2 with MinimumPoints 0: 800', Gives(w, FIX_MATRIX, 800));

  { rule 3: under 5 hours only, and only down }
  n := Mk('Regular', 2601, 657, 270, FIX_MODEL_SECONDS, Today - 1);
  n2 := Mk('AlmostRegular', 2601, 657, 270, FIX_MODEL_SECONDS - 1, Today - 1);
  Pr(n2)^.SelfkillsUnderFire := 6;
  Pr(n2)^.ForcedSelfkills := 23;
  o := Mk('Lurker77', 1117, 22, 8, 960, Today - 60);
  Check('rule 3 stops at 5 hours of play: a player the balance paid by its design', Gives(n, FIX_NONE, 2601));
  Check('rule 3: a second less than 5 hours is a visitor (2601 -> 1389)', Gives(n2, FIX_MODEL, 1389));
  Check('rule 3 never raises (the model gives 1221 to an account of 1117)', Gives(o, FIX_NONE, 1117));

  { the plan: every account once, by rule and number; the totals; the biggest first; the CSV }
  FixBuildPlan(DB, Cfg, Plan);
  Ok := (Length(Plan.Changes) = 11) and (Plan.Count[FIX_START] = 3) and (Plan.Count[FIX_MATRIX] = 2) and
    (Plan.Count[FIX_MODEL] = 6);
  Check('plan: 3 accounts of rule 1, 2 of rule 2, 6 of rule 3', Ok);
  if not Ok then
    WriteLn(Format('       %d changes: %d, %d, %d', [Length(Plan.Changes), Plan.Count[FIX_START], Plan.Count[FIX_MATRIX],
      Plan.Count[FIX_MODEL]]));
  Check('plan: the points of rule 1 (1296 + 500 + 1296)', Plan.Removed[FIX_START] = 3092);
  Check('plan: the points of rule 2 (1584 + 700)', Plan.Removed[FIX_MATRIX] = 2284);
  Check('plan: the total is the sum of the rules', Plan.Total = Plan.Removed[FIX_START] + Plan.Removed[FIX_MATRIX] +
    Plan.Removed[FIX_MODEL]);
  Ok := True;
  for k := 1 to High(Plan.Changes) do
    if (Plan.Changes[k].Rule < Plan.Changes[k - 1].Rule) or ((Plan.Changes[k].Rule = Plan.Changes[k - 1].Rule) and
       (Plan.Changes[k].Id <= Plan.Changes[k - 1].Id)) then
      Ok := False;
  Check('plan: by rule, then by account number', Ok);
  Top := FixBiggest(Plan, 3);
  Check('the biggest changes: the most points first, equals by number (Viewer 1584, Visitor 1296, Silent 1296)',
    (Length(Top) = 3) and (Top[0].Id = Pr(f)^.ID) and (Top[1].Id = Pr(a)^.ID) and (Top[2].Id = Pr(g)^.ID));
  Csv := TStringList.Create;
  try
    Pr(a)^.ActiveName := 'Gros, "Bich"';
    FixBuildPlan(DB, Cfg, Plan);
    Csv.Text := FixPlanCsv(Plan);
    Check('CSV: a header and one line per account', (Csv.Count = 12) and (Csv[0] = 'id,name,rule,before,after,kills,deaths'));
    Check('CSV: the line of a visitor, its name quoted', Csv.IndexOf(Format('%d,"Gros, ""Bich""",start,2296,1000,0,4',
      [Pr(a)^.ID])) > 0);
    Check('CSV: the line of a covered account', Csv.IndexOf(Format('%d,"Viewer",matrix,2519,935,10,2', [Pr(f)^.ID])) > 0);
    Check('CSV: the line of a model account', Csv.IndexOf(Format('%d,"Selfkills",model,1388,1137,29,17', [Pr(m)^.ID])) > 0);
    Plan.Changes[0].Name := '  =Label';
    Check('CSV: a formula-like name stays text in a spreadsheet', Pos('"''  =Label"', FixPlanCsv(Plan)) > 0);
  finally
    Csv.Free;
  end;

  { the day, week, month and season lose what the account loses, each at most down to zero }
  q := Mk('Paid', 1600, 0, 0, 60, 0);
  SetPeriods(q, T, 0, 0, 0, 300, 500, 800, 3, 1000);
  Pr(q)^.Dirty := False;
  Before := DB.Ranks[RANK_POINTS].RankOf(q);
  FixLowerPoints(DB, q, 1000);
  Check('periods: 600 points off a day of 300, a week of 500, a month of 800: 0, 0, 200',
    (Pr(q)^.Points = 1000) and (Pr(q)^.Period[PERIOD_DAY].PointsDelta = 0) and (Pr(q)^.Period[PERIOD_WEEK].PointsDelta = 0) and
    (Pr(q)^.Period[PERIOD_MONTH].PointsDelta = 200));
  Check('season: 600 points off a season of 1000: 400', (Pr(q)^.SeasonId = 3) and (Pr(q)^.SeasonPoints = 400));
  Check('the change goes to the journal (Touch)', Pr(q)^.Dirty);
  Check('and to the ranking (RefreshRanks): it drops', DB.Ranks[RANK_POINTS].RankOf(q) > Before);
  r := Mk('Negative', 1300, 0, 0, 60, 0);
  SetPeriods(r, T, 0, 0, 0, -50, 100, 250, 3, 250);
  FixLowerPoints(DB, r, 1000);
  Check('periods: a loss of the day stays as it is, the week and the month lose what they have',
    (Pr(r)^.Period[PERIOD_DAY].PointsDelta = -50) and (Pr(r)^.Period[PERIOD_WEEK].PointsDelta = 0) and
    (Pr(r)^.Period[PERIOD_MONTH].PointsDelta = 0) and (Pr(r)^.SeasonPoints = 0));
  s := Mk('Stale', 1400, 0, 0, 60, 0);
  SetPeriods(s, T, 1, 8, 0, 400, 400, 100, 2, 700);
  FixLowerPoints(DB, s, 1000);
  Check('periods: a past day and week start again from zero, the month loses its 100',
    (Pr(s)^.Period[PERIOD_DAY].Key = Today) and (Pr(s)^.Period[PERIOD_DAY].PointsDelta = 0) and
    (Pr(s)^.Period[PERIOD_WEEK].Key = WeekKey(T)) and (Pr(s)^.Period[PERIOD_WEEK].PointsDelta = 0) and
    (Pr(s)^.Period[PERIOD_MONTH].PointsDelta = 0));
  Check('season: a past season starts again from zero (season 3, 0 points)', (Pr(s)^.SeasonId = 3) and
    (Pr(s)^.SeasonPoints = 0));
  FixLowerPoints(DB, s, 1200);
  Check('FixLowerPoints never raises', Pr(s)^.Points = 1000);

  { apply, then a second run: nothing left; a covered visitor stays at StartingPoints }
  FixBuildPlan(DB, Cfg, Plan);
  k := FixApplyPlan(DB, Plan);
  Check('apply: every change of the plan', (k = Length(Plan.Changes)) and (Pr(a)^.Points = 1000) and (Pr(f)^.Points = 935) and
    (Pr(g)^.Points = 1000) and (Pr(m)^.Points = 1137) and (Pr(n2)^.Points = 1389) and (Pr(w)^.Points = 800));
  Check('apply: the accounts no rule takes stay', (Pr(n)^.Points = 2601) and (Pr(o)^.Points = 1117) and
    (Pr(h)^.Points = 1100) and (Pr(Low)^.Points = 990) and (Pr(e)^.Points = 1000));
  FixBuildPlan(DB, Cfg, Again);
  Check('a second run finds nothing to change', Length(Again.Changes) = 0);
  Check('a visitor [Matrix] covers stays at StartingPoints on the second run (not 914)',
    (Pr(g)^.Points = 1000) and (FixRuleOf(DB, Cfg, g, NewPts) = FIX_NONE));
  { a stale plan changes nothing: the account moved since }
  Pr(o)^.Points := 1500;
  Pr(o)^.TimePlayed := 60;
  FixBuildPlan(DB, Cfg, Plan);
  Pr(o)^.Points := 1499;
  Check('a plan whose account changed since leaves it alone', (Length(Plan.Changes) = 1) and (FixApplyPlan(DB, Plan) = 0) and
    (Pr(o)^.Points = 1499));
  DB.Free;
  DB := nil;
end;

{ ---------------- part 2: the command in an engine ---------------- }

var
  Engine: TZSEngine;
  Pushed: LongInt;
  Root: AnsiString;
  Console: TStringList;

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

procedure Push(Ev: TZSEvent);
var
  T0: Int64;
begin
  Engine.PushEvent(Ev);
  Inc(Pushed);
  T0 := MonoMs;
  while (Engine.Processed < Pushed) and (MonoMs - T0 < 20000) do
    Sleep(5);
  Sleep(100);
  Drain;
end;

procedure Cmd(Slot: LongInt; const Text: AnsiString; Source, Admin: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := Source;
  Ev.I[1] := Admin;
  Push(Ev);
end;

{ a console command; what it wrote, alone }
function Run(const Text: AnsiString): AnsiString;
begin
  Console.Clear;
  Cmd(0, Text, SRC_CONSOLE, 1);
  Result := Console.Text;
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

procedure StartEngine;
var
  T0: Int64;
begin
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Pushed := 0;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 20000) do
    Sleep(10);
  Check('engine ready and writable', Engine.IsReady and not Engine.IsReadOnly);
end;

function Files(const Mask: AnsiString): TStringList;
var
  SR: TSearchRec;
begin
  Result := TStringList.Create;
  if FindFirst(Mask, faAnyFile, SR) = 0 then
  begin
    repeat
      Result.Add(ExtractFilePath(Mask) + SR.Name);
    until FindNext(SR) <> 0;
    FindClose(SR);
  end;
end;

function FileText(const Path: AnsiString): AnsiString;
var
  L: TStringList;
begin
  Result := '';
  if not FileExists(Path) then
    Exit;
  L := TStringList.Create;
  try
    L.LoadFromFile(Path);
    Result := L.Text;
  finally
    L.Free;
  end;
end;

{ the files of Mask once there are Count of them (at most Ms): the thread of the files writes them }
function WaitFiles(const Mask: AnsiString; Count: LongInt; Ms: Int64): TStringList;
var
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    Result := Files(Mask);
    if (Result.Count >= Count) or (MonoMs - T0 > Ms) then
      Exit;
    Result.Free;
    Sleep(50);
  until False;
end;

{ the text of a file the thread of the files writes, once it holds Part (at most Ms) }
function WaitFileText(const Path, Part: AnsiString; Ms: Int64): AnsiString;
var
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    Result := FileText(Path);
    if Pos(Part, Result) > 0 then
      Exit;
    Sleep(50);
  until MonoMs - T0 > Ms;
end;

function PointsOfId(Id: LongInt): LongInt;
var
  k: LongInt;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    k := Engine.DB.IndexOfId(Id);
    if Engine.DB.Valid(k) then
      Result := Engine.DB.Profiles[k]^.Points
    else
      Result := -1;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure CommandPart;
var
  L, Csvs, Backups: TStringList;
  Visitor, Viewer, Ranger, Regular, Below: LongInt;
  VisitorIdx, k: LongInt;
  Text, Audit, Home: AnsiString;
  Ev: TZSEvent;
  Season: LongInt;
  Ok: Boolean;
  T: Double;
begin
  Home := GetCurrentDir;
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'fixpoints_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  L := TStringList.Create;
  try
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
  StartEngine;

  { the accounts, as the balance left them before 5.8 }
  EnterCriticalSection(Engine.StateLock);
  try
    T := Engine.DB.NowValue;
    if T < 40000 then
      T := Now;
    Season := Engine.DB.Server.SeasonId;
    VisitorIdx := MkIn(Engine.DB, 'Visitor', 2296, 0, 4, 120, 0);
    with Engine.DB.Profiles[VisitorIdx]^ do
    begin
      Period[PERIOD_DAY].Key := DayKey(T);
      Period[PERIOD_DAY].PointsDelta := 129;
      Period[PERIOD_WEEK].Key := WeekKey(T);
      Period[PERIOD_WEEK].PointsDelta := 348;
      Period[PERIOD_MONTH].Key := MonthKey(T);
      Period[PERIOD_MONTH].PointsDelta := 1598;
      SeasonId := Season;
      SeasonPoints := 2000;
    end;
    Visitor := Engine.DB.Profiles[VisitorIdx]^.ID;
    k := MkIn(Engine.DB, 'Viewer', 2519, 10, 2, 577, DayKey(T) - 30);
    Engine.DB.Profiles[k]^.Selfkills := 8;
    MapIn(Engine.DB, k, 'ctf_Ash', 10, 2, 8, 0, 0, -65);
    Viewer := Engine.DB.Profiles[k]^.ID;
    k := MkIn(Engine.DB, 'ranger', 2610, 12, 42, 2407, DayKey(T) - 40);
    Engine.DB.Profiles[k]^.SelfkillsUnderFire := 3;
    Ranger := Engine.DB.Profiles[k]^.ID;
    Regular := Engine.DB.Profiles[MkIn(Engine.DB, 'Regular', 2601, 657, 270, 33840, DayKey(T) - 1)]^.ID;
    Below := Engine.DB.Profiles[MkIn(Engine.DB, 'Below', 990, 0, 2, 60, 0)]^.ID;
    Engine.Cfg.SteamAuthWaitSeconds := 0;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;

  { a player without admin rights: refused, nothing changes }
  Ev := NewEvent(zeJoin);
  Ev.Slot := 1;
  Ev.S1 := 'Mallory';
  Ev.S2 := '';
  Ev.S3 := 'HW-Mallory';
  Ev.S4 := '10.0.0.1';
  Ev.I[0] := TEAM_ALPHA;
  Ev.I[1] := 1;
  Ev.I[2] := 0;
  Push(Ev);
  Console.Clear;
  Cmd(1, '/zs_fixpoints apply', SRC_COMMAND, 0);
  Check('a player without admin rights is refused', Pos('1|This command is for admins.', Console.Text) > 0);
  Check('and nothing changes', (PointsOfId(Visitor) = 2296) and (PointsOfId(Ranger) = 2610));

  Text := Run('/zs_fixpoints now');
  Check('/zs_fixpoints with another word: how to use it', Pos('Usage: /zs_fixpoints', Text) > 0);

  { the preview }
  Text := Run('/zs_fixpoints');
  Check('preview: 3 accounts lose 1296 + 1584 + 1997 points',
    Pos('a preview (nothing changes): 3 accounts would lose 4877 points', Text) > 0);
  Check('preview: one account of each rule', (Pos(' 1 start     1 accounts   -1296 pts', Text) > 0) and
    (Pos(' 2 matrix    1 accounts   -1584 pts', Text) > 0) and (Pos(' 3 model     1 accounts   -1997 pts', Text) > 0));
  Check('preview: the biggest changes, the most points first', (Pos('The 3 biggest changes:', Text) > 0) and
    (Pos('ranger', Text) > 0) and (Pos('ranger', Text) < Pos('Viewer', Text)) and (Pos('Viewer', Text) < Pos('Visitor', Text)) and
    (Pos('2610 ->    613  model   12 kills, 42 deaths', Text) > 0) and (Pos('2519 ->    935  matrix  10 kills, 2 deaths', Text) > 0) and
    (Pos('2296 ->   1000  start   0 kills, 4 deaths', Text) > 0));
  Check('preview: how to apply it', Pos('Do it: /zs_fixpoints apply (a backup first; the changes go to logs' + PathDelim +
    'fixpoints-<date>.csv)', Text) > 0);
  Check('preview: not on a server repaired before the date was kept', Pos('A server repaired before 6.2', Text) > 0);
  Ok := True;
  for k := 0 to Console.Count - 1 do
    if Length(Console[k]) - 2 > 100 then
    begin
      Ok := False;
      WriteLn('       too long: ', Console[k]);
    end;
  Check('preview: no line longer than 100 characters', Ok);
  Check('preview: nothing changes', (PointsOfId(Visitor) = 2296) and (PointsOfId(Viewer) = 2519) and
    (PointsOfId(Ranger) = 2610));

  { an operation waiting for /yes is not taken over }
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.AdminConfirmPassword := 'secret';
  LeaveCriticalSection(Engine.StateLock);
  Run('/resetserverstats');
  Text := Run('/zs_fixpoints apply');
  Check('apply waits for an operation that waits for /yes', (Pos('reset-server of console waits for /yes', Text) > 0) and
    (PointsOfId(Visitor) = 2296));
  Run('/no');

  { apply: the backup, then the changes, the CSV and audit.log }
  Console.Clear;
  Cmd(0, '/zs_fixpoints apply', SRC_CONSOLE, 1);
  Check('apply: a backup first', Pos('Points repair of 3 accounts: making a backup first...', Console.Text) > 0);
  Check('apply: the same warning', Pos('A server repaired before 6.2', Console.Text) > 0);
  Check('apply: the admins hear what changed', WaitFor('points repaired (/zs_fixpoints): 3 accounts lost 4877 points ' +
    '(start 1, matrix 1, model 1), every change in logs' + PathDelim + 'fixpoints-', 30000));
  Check('apply: the backup is saved before', (Pos('backup saved', Console.Text) > 0) and
    (Pos('backup saved', Console.Text) < Pos('points repaired', Console.Text)));
  Check('apply: rule 1, 2 and 3 accounts get 1000, 935 and 613', (PointsOfId(Visitor) = 1000) and
    (PointsOfId(Viewer) = 935) and (PointsOfId(Ranger) = 613));
  Check('apply: a player of 9 h and an account below the start stay', (PointsOfId(Regular) = 2601) and
    (PointsOfId(Below) = 990));
  EnterCriticalSection(Engine.StateLock);
  try
    with Engine.DB.Profiles[Engine.DB.IndexOfId(Visitor)]^ do
      Check('apply: the day, week and month lose up to what they hold, the season 1296 of its 2000',
        (Period[PERIOD_DAY].PointsDelta = 0) and (Period[PERIOD_WEEK].PointsDelta = 0) and
        (Period[PERIOD_MONTH].PointsDelta = 1598 - 1296) and (SeasonPoints = 2000 - 1296));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Csvs := WaitFiles(Root + PathDelim + 'logs' + PathDelim + 'fixpoints-*.csv', 1, 5000);
  Backups := Files(Root + PathDelim + 'backup' + PathDelim + 'zitrostats-*-before-fix-points.zsdb');
  try
    Check('apply: one CSV in the log folder', Csvs.Count = 1);
    if Csvs.Count > 0 then
    begin
      Text := FileText(Csvs[0]);
      Check('CSV: id, name, rule, before, after, kills, deaths of every change',
        (Pos('id,name,rule,before,after,kills,deaths', Text) = 1) and
        (Pos(Format('%d,"Visitor",start,2296,1000,0,4', [Visitor]), Text) > 0) and
        (Pos(Format('%d,"Viewer",matrix,2519,935,10,2', [Viewer]), Text) > 0) and
        (Pos(Format('%d,"ranger",model,2610,613,12,42', [Ranger]), Text) > 0) and (Pos('Regular', Text) = 0));
    end;
    Check('apply: a backup before-fix-points', Backups.Count = 1);
  finally
    Csvs.Free;
    Backups.Free;
  end;
  Audit := WaitFileText(Root + PathDelim + 'logs' + PathDelim + 'audit.log', 'points repaired', 5000);
  Check('audit.log: one line of the repair', (Pos('admin console: points repaired (/zs_fixpoints): 3 accounts lost 4877 points',
    Audit) > 0) and (Pos('points repaired', Copy(Audit, Pos('points repaired', Audit) + 1, MaxInt)) = 0));
  Check('audit.log: the commands themselves too', Pos('by console: /zs_fixpoints apply', Audit) > 0);

  { a second apply is refused: it runs once (the check points pay the deficit out again afterwards) }
  Text := Run('/zs_fixpoints apply');
  Check('a second apply is refused', Pos('Points repair: applied on ', Text) > 0);
  Sleep(500);
  Csvs := Files(Root + PathDelim + 'logs' + PathDelim + 'fixpoints-*.csv');
  Backups := Files(Root + PathDelim + 'backup' + PathDelim + 'zitrostats-*-before-fix-points.zsdb');
  Check('a second apply writes no CSV and no backup', (Csvs.Count = 1) and (Backups.Count = 1));
  Csvs.Free;
  Backups.Free;
  Check('a second apply changes nothing', (PointsOfId(Visitor) = 1000) and (PointsOfId(Viewer) = 935) and
    (PointsOfId(Ranger) = 613) and (PointsOfId(Regular) = 2601));

  { the journal keeps it }
  Engine.Free;
  StartEngine;
  Check('after a restart: the points stay repaired', (PointsOfId(Visitor) = 1000) and (PointsOfId(Viewer) = 935) and
    (PointsOfId(Ranger) = 613) and (PointsOfId(Regular) = 2601) and (PointsOfId(Below) = 990));
  Text := Run('/zs_fixpoints');
  Check('after a restart: the repair is still marked as done', Pos('already, and it runs once', Text) > 0);
  Engine.Free;
  Console.Free;
  SetCurrentDir(Home);
end;

begin
  RulesPart;
  CommandPart;
  if Failures = 0 then
    WriteLn('All fixpoints tests passed')
  else
    WriteLn(Failures, ' fixpoints test(s) FAILED');
  if Failures > 0 then
    Halt(1);
end.
