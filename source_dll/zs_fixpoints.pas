unit zs_fixpoints;

{ /zs_fixpoints (5.8): the one-time repair of the points that the daily balance and check points of
  the versions before 5.8 paid to accounts that only joined. They paid every account that joined
  within InactivityDays (check points: CheckPointsActiveDays), so a visitor who came once for a
  minute was paid every day for weeks and ended up above the best players. 5.8 pays only the
  accounts with a session that counts ([Inactivity] BalanceRecipientDays) and leaves what was paid
  before as it is, until an admin runs this.

  The rules are those that repaired a copy of the data of the RSCS server on 2026-11-21 (the tool
  zs_reset.pas: Chosen, Covered with ExactPass, ModelChosen with ModelPoints). An account goes by the
  first rule it meets, only accounts above StartingPoints are taken, and points only go down:

  1 start   never a session that counts (ActivityForProtectDays = 0) and fewer than 20 kills and
            deaths together: StartingPoints.
  2 matrix  [Matrix] saw the whole account - its kills, deaths, selfkills, teamkills and captures on
            the maps add up to those of the profile -, and StartingPoints + its matrix points (what it
            won and lost on the maps: the kills and deaths, the penalties, the flag points and the
            shares of the capture pools all go into them) is less than it has: that sum, at least
            MinimumPoints. It runs once: the check points of 5.8 pay what it takes back out to the
            active players over the next days, and a second run would take those payouts back as
            well, so apply is refused once it ran (TServerRecord.PointsFixedAt).
  3 model   any other account that played less than 5 hours in all: the points its fights would have
            given by the kill formula of [Ranking], from StartingPoints against opponents of 1000
            points (FixModelPoints), when that is less than it has. An account that played more is a
            player the balance paid by its design and stays as it is.

  What an account loses comes off its day, week and month (PointsDelta, after RollPeriods) and its
  season (SeasonPoints, after RollSeason) as well, each at most down to zero, as the payouts had
  added it there; Touch and RefreshRanks take the change to the journal, the shared database
  (Engine = mysql) and the website's copy. Everything runs on the engine thread under the state
  lock (or on a TStatsDB nobody else uses). }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Math, zs_types, zs_config, zs_db, zs_rating, zs_rules, zs_matrix;

const
  FIX_NONE = 0;
  FIX_START = 1;
  FIX_MATRIX = 2;
  FIX_MODEL = 3;
  { rule 1: fewer kills and deaths together than this }
  FIX_START_EVENTS = 20;
  { rule 3: the points of the opponents of the model (the least error on the accounts [Matrix] saw
    whole: 48 points on average, at most about 250) and the play time from which an account is a
    player, not a visitor }
  FIX_MODEL_OPPONENT = 1000;
  FIX_MODEL_SECONDS = 5 * 3600;

type
  TFixChange = record
    Index: LongInt;       { in DB.Profiles }
    Id: LongInt;
    Name: AnsiString;
    Rule: LongInt;        { FIX_START, FIX_MATRIX, FIX_MODEL }
    Before: LongInt;
    After: LongInt;
    Kills: LongInt;
    Deaths: LongInt;
  end;
  TFixChanges = array of TFixChange;

  TFixPlan = record
    Changes: TFixChanges;                           { by rule, then by account number }
    Count: array[FIX_START..FIX_MODEL] of LongInt;  { accounts of each rule }
    Removed: array[FIX_START..FIX_MODEL] of Int64;  { the points each rule takes }
    Total: Int64;                                   { all points taken }
  end;

{ start, matrix, model ('' for FIX_NONE) }
function FixRuleName(Rule: LongInt): AnsiString;
{ the points of an account from its fights alone, by the formula of [Ranking] against opponents of
  Opponent points: it starts at StartingPoints, its kills, deaths, selfkills under fire and the
  selfkills it forced come evenly mixed, each paid as the formula pays it at the points the account
  has at that moment (a selfkill: SelfkillAssistShare % of a kill), never below MinimumPoints }
function FixModelPoints(const Cfg: TZSConfig; const P: TPlayerProfile; Opponent: LongInt): LongInt;
{ [Matrix] saw every kill, death, selfkill, teamkill and capture of the account: S = its records added
  up (DB.PM.SumAccount), Records = how many there are (one per map) }
function FixMatrixCovers(const P: TPlayerProfile; const S: TPlayerMapStats; Records: LongInt): Boolean;
{ the rule the account at Index goes by (FIX_NONE: it stays as it is) and its new points }
function FixRuleOf(DB: TStatsDB; const Cfg: TZSConfig; Index: LongInt; out NewPoints: LongInt): LongInt;
{ every account that would change; changes nothing }
procedure FixBuildPlan(DB: TStatsDB; const Cfg: TZSConfig; out Plan: TFixPlan);
{ the account at Index goes down to NewPoints: its day, week, month and season lose as much (at most
  what they hold above zero), then Touch and RefreshRanks }
procedure FixLowerPoints(DB: TStatsDB; Index, NewPoints: LongInt);
{ every change of the plan made (FixBuildPlan just before, under the same lock); how many }
function FixApplyPlan(DB: TStatsDB; const Plan: TFixPlan): LongInt;
{ the Count changes that take the most points, the most first }
function FixBiggest(const Plan: TFixPlan; Count: LongInt): TFixChanges;
{ the plan as a CSV file: id,name,rule,before,after,kills,deaths - one line per account }
function FixPlanCsv(const Plan: TFixPlan): AnsiString;

implementation

function FixRuleName(Rule: LongInt): AnsiString;
begin
  case Rule of
    FIX_START: Result := 'start';
    FIX_MATRIX: Result := 'matrix';
    FIX_MODEL: Result := 'model';
    else Result := '';
  end;
end;

function FixModelPoints(const Cfg: TZSConfig; const P: TPlayerProfile; Opponent: LongInt): LongInt;
var
  Q: array[0..3] of LongInt;
  Done: array[0..3] of LongInt;
  N, i, t, Best: LongInt;
  Events: Int64;
  Need, BestNeed: Double;
  Pts, V: Int64;
begin
  Q[0] := P.Kills;
  Q[1] := P.Deaths;
  Q[2] := P.SelfkillsUnderFire;
  Q[3] := P.ForcedSelfkills;
  Events := Int64(Q[0]) + Q[1] + Q[2] + Q[3];
  { A legacy counter outside the range of this reconstruction cannot justify a deduction. }
  if (Events < 0) or (Events > High(LongInt)) then Exit(P.Points);
  N := LongInt(Events);
  for t := 0 to 3 do
    Done[t] := 0;
  Pts := Cfg.StartingPoints;
  for i := 1 to N do
  begin
    { the kind of event furthest behind its share so far comes next (the first of equals) }
    Best := -1;
    BestNeed := -1e9;
    for t := 0 to 3 do
      if Done[t] < Q[t] then
      begin
        Need := Int64(i) * Q[t] / N - Done[t];
        if Need > BestNeed then
        begin
          BestNeed := Need;
          Best := t;
        end;
      end;
    if Best < 0 then
      Break;
    Inc(Done[Best]);
    case Best of
      0: Inc(Pts, EloKillPoints(Pts, Opponent, Cfg.MaxPointGive, Cfg.MinimumPointDivider, Cfg.Divider, Cfg.PowerDivider,
           Cfg.MinPointGive));
      1: Dec(Pts, EloKillPoints(Opponent, Pts, Cfg.MaxPointGive, Cfg.MinimumPointDivider, Cfg.Divider, Cfg.PowerDivider,
           Cfg.MinPointGive));
      { a selfkill under fire and a selfkill forced on an opponent, as the engine pays them (zero-sum,
        EvKill): the share of the kill points of the one who pushed, rounded }
      2:
        begin
          V := EloKillPoints(Opponent, Pts, Cfg.MaxPointGive, Cfg.MinimumPointDivider, Cfg.Divider, Cfg.PowerDivider,
            Cfg.MinPointGive);
          Dec(Pts, (V * Cfg.SelfkillAssistShare + 50) div 100);
        end;
      3:
        begin
          V := EloKillPoints(Pts, Opponent, Cfg.MaxPointGive, Cfg.MinimumPointDivider, Cfg.Divider, Cfg.PowerDivider,
            Cfg.MinPointGive);
          Inc(Pts, (V * Cfg.SelfkillAssistShare + 50) div 100);
        end;
    end;
    if Pts < Cfg.MinimumPoints then
      Pts := Cfg.MinimumPoints;
  end;
  Result := EnsureRange(Pts, Int64(Low(LongInt)), Int64(High(LongInt)));
end;

function FixMatrixCovers(const P: TPlayerProfile; const S: TPlayerMapStats; Records: LongInt): Boolean;
begin
  Result := (Records > 0) and (S.Kills = P.Kills) and (S.Deaths = P.Deaths) and (S.Selfkills = P.Selfkills) and
    (S.Teamkills = P.Teamkills) and (S.Caps = P.FlagsScore);
end;

function FixRuleOf(DB: TStatsDB; const Cfg: TZSConfig; Index: LongInt; out NewPoints: LongInt): LongInt;
var
  P: PPlayerProfile;
  S: TPlayerMapStats;
  Start: LongInt;
begin
  Result := FIX_NONE;
  NewPoints := 0;
  if not DB.Valid(Index) then
    Exit;
  P := DB.Profiles[Index];
  NewPoints := P^.Points;
  Start := Cfg.StartingPoints;
  { every rule takes only accounts above the start: the payouts put them there }
  if P^.Points <= Start then
    Exit;
  { 1: never a session that counts, hardly a fight }
  if (P^.ActivityForProtectDays = 0) and (Int64(P^.Kills) + P^.Deaths < FIX_START_EVENTS) then
  begin
    NewPoints := Start;
    Exit(FIX_START);
  end;
  { 2: [Matrix] saw all of it - its points from play are the start and what it won and lost there }
  DB.PM.SumAccount(P^.ID, S);
  if FixMatrixCovers(P^, S, Length(DB.PM.OfAccount(P^.ID))) then
  begin
    NewPoints := EnsureRange(Int64(Start) + S.Points, Int64(Cfg.MinimumPoints), Int64(High(LongInt)));
    if NewPoints < P^.Points then
      Result := FIX_MATRIX
    else
      NewPoints := P^.Points;
    Exit;
  end;
  { 3: the rest of the visitors, by the model of their fights }
  if P^.TimePlayed >= FIX_MODEL_SECONDS then
    Exit;
  NewPoints := FixModelPoints(Cfg, P^, FIX_MODEL_OPPONENT);
  if NewPoints < P^.Points then
    Result := FIX_MODEL
  else
    NewPoints := P^.Points;
end;

{ by rule, then by account number }
function FixBefore(const A, B: TFixChange): Boolean;
begin
  if A.Rule <> B.Rule then
    Result := A.Rule < B.Rule
  else
    Result := A.Id < B.Id;
end;

{ the most points taken first, then by account number }
function FixBigger(const A, B: TFixChange): Boolean;
begin
  if A.Before - A.After <> B.Before - B.After then
    Result := A.Before - A.After > B.Before - B.After
  else
    Result := A.Id < B.Id;
end;

type
  TFixOrder = function(const A, B: TFixChange): Boolean;

{ insertion sort: a few hundred changes at most }
procedure SortChanges(var C: TFixChanges; Order: TFixOrder);
var
  i, j: LongInt;
  T: TFixChange;
begin
  for i := 1 to High(C) do
  begin
    T := C[i];
    j := i - 1;
    while (j >= 0) and Order(T, C[j]) do
    begin
      C[j + 1] := C[j];
      Dec(j);
    end;
    C[j + 1] := T;
  end;
end;

procedure FixBuildPlan(DB: TStatsDB; const Cfg: TZSConfig; out Plan: TFixPlan);
var
  k, n, Rule, NewPts: LongInt;
  P: PPlayerProfile;
begin
  Plan.Changes := nil;
  for Rule := FIX_START to FIX_MODEL do
  begin
    Plan.Count[Rule] := 0;
    Plan.Removed[Rule] := 0;
  end;
  Plan.Total := 0;
  n := 0;
  for k := 0 to DB.ProfileCount - 1 do
  begin
    Rule := FixRuleOf(DB, Cfg, k, NewPts);
    if Rule = FIX_NONE then
      Continue;
    P := DB.Profiles[k];
    if n >= Length(Plan.Changes) then
      SetLength(Plan.Changes, n * 2 + 16);
    Plan.Changes[n].Index := k;
    Plan.Changes[n].Id := P^.ID;
    Plan.Changes[n].Name := P^.ActiveName;
    Plan.Changes[n].Rule := Rule;
    Plan.Changes[n].Before := P^.Points;
    Plan.Changes[n].After := NewPts;
    Plan.Changes[n].Kills := P^.Kills;
    Plan.Changes[n].Deaths := P^.Deaths;
    Inc(Plan.Count[Rule]);
    Inc(Plan.Removed[Rule], Int64(P^.Points) - NewPts);
    Inc(Plan.Total, Int64(P^.Points) - NewPts);
    Inc(n);
  end;
  SetLength(Plan.Changes, n);
  SortChanges(Plan.Changes, @FixBefore);
end;

procedure FixLowerPoints(DB: TStatsDB; Index, NewPoints: LongInt);
var
  P: PPlayerProfile;
  T: Double;
  j: LongInt;
  R, Take: Int64;
begin
  if not DB.Valid(Index) then
    Exit;
  P := DB.Profiles[Index];
  if NewPoints >= P^.Points then
    Exit;
  T := DB.NowValue;
  if T < 40000 then
    T := Now;
  { the periods and the season as AddPoints sees them: a past day, week, month or season starts
    again from zero }
  RollPeriods(P^, T);
  RollSeason(P^, DB.Server.SeasonId);
  R := Int64(P^.Points) - NewPoints;
  P^.Points := NewPoints;
  for j := 0 to 2 do
  begin
    Take := Min(R, Max(Int64(0), Int64(P^.Period[j].PointsDelta)));
    Dec(P^.Period[j].PointsDelta, LongInt(Take));
  end;
  Take := Min(R, Max(Int64(0), Int64(P^.SeasonPoints)));
  Dec(P^.SeasonPoints, LongInt(Take));
  DB.Touch(Index);
  DB.RefreshRanks(Index);
end;

function FixApplyPlan(DB: TStatsDB; const Plan: TFixPlan): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to High(Plan.Changes) do
    if DB.Valid(Plan.Changes[k].Index) and (DB.Profiles[Plan.Changes[k].Index]^.ID = Plan.Changes[k].Id) and
       (DB.Profiles[Plan.Changes[k].Index]^.Points = Plan.Changes[k].Before) then
    begin
      FixLowerPoints(DB, Plan.Changes[k].Index, Plan.Changes[k].After);
      Inc(Result);
    end;
end;

function FixBiggest(const Plan: TFixPlan; Count: LongInt): TFixChanges;
begin
  Result := Copy(Plan.Changes);
  SortChanges(Result, @FixBigger);
  if Length(Result) > Count then
    SetLength(Result, Max(0, Count));
end;

function CsvField(const S: AnsiString): AnsiString;
var
  k: LongInt;
begin
  { a control character would start a line of its own: it becomes '?', as in the logs }
  Result := S;
  for k := 1 to Length(Result) do
    if (Result[k] < ' ') or (Result[k] = #127) then
      Result[k] := '?';
  k := 1;
  while (k <= Length(Result)) and (Result[k] = ' ') do Inc(k);
  if (k <= Length(Result)) and (Result[k] in ['=', '+', '-', '@']) then
    Result := '''' + Result;
  Result := '"' + StringReplace(Result, '"', '""', [rfReplaceAll]) + '"';
end;

function FixPlanCsv(const Plan: TFixPlan): AnsiString;
var
  k: LongInt;
begin
  Result := 'id,name,rule,before,after,kills,deaths' + LineEnding;
  for k := 0 to High(Plan.Changes) do
    with Plan.Changes[k] do
      Result := Result + IntToStr(Id) + ',' + CsvField(Name) + ',' + FixRuleName(Rule) + ',' + IntToStr(Before) + ',' +
        IntToStr(After) + ',' + IntToStr(Kills) + ',' + IntToStr(Deaths) + LineEnding;
end;

end.
