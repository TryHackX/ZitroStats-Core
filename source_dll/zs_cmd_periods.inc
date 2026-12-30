{ zs_commands: the day, the week, the month and the season, also by metrics }

type
  { what an account has of a day, a week, a month or a season: the points won or lost (on a climb server the climb
    points), the counters and the seconds played (climb: the time of the runs) }
  TPeriodRow = record
    Name: AnsiString;
    Mine: Boolean;
    Points, Seconds: Double;
    Kills, Deaths, HS, Caps, Wins: LongInt;
    Maps, Runs, Records: LongInt;
    Total: LongInt;          { a season: the points of the account, next to those of the season }
  end;
  TPeriodRows = array of TPeriodRow;

  { what a list of a period is sorted by, in the order the help names them }
  TPeriodMetric = (pmPoints, pmKills, pmDeaths, pmKD, pmHS, pmCaps, pmWins, pmMaps, pmRuns, pmRecords, pmTime, pmPace);
  TPeriodMetrics = set of TPeriodMetric;

  { !topdayby, !topweekby, !topmonthby, !topseasonby as they were typed }
  TPeriodAsk = record
    Which: AnsiString;       { day, week, month or season }
    Climb: Boolean;          { the climbers by their approved runs, as the plain list has them; else the fights }
    Season: LongInt;         { the number of an archived season, 0 = the one that runs }
    Place: LongInt;          { its place in DB.Seasons, -1 = the one that runs, -2 = there is none }
    Asked: TMetricAsk;
    Metrics: array of TPeriodMetric;   { those of Asked }
    LeftOut: AnsiString;     { metrics this list does not have, each with the reason }
  end;

const
  PERIOD_CLIMB = [pmPoints, pmMaps, pmRuns, pmRecords, pmTime];
  PERIOD_FIGHTS = [pmPoints..pmWins, pmTime, pmPace];
  { the kills an hour of less play than this say nothing yet (SampleNeed scales it like the others) }
  SAMPLE_PERIOD_SECONDS = 600;

  { Like: the metric of !topby whose names a metric takes, all of them, in a list of fights and (ClimbLike) in one of
    climb runs; More: names of its own; Help: how the short help shows it, for either list. A finish of a climb map is a
    capture, so caps are the finishes there; climbruns are the attempts, which no period keeps }
  PERIOD_METRICS: array[TPeriodMetric] of record
    Like, ClimbLike, More, Header, Help, ClimbHelp: AnsiString;
  end = (
    (Like: 'points'; ClimbLike: 'climbpoints'; More: ''; Header: 'Points'; Help: 'points'; ClimbHelp: 'points'),
    (Like: 'kills'; ClimbLike: ''; More: ''; Header: 'Kills'; Help: 'kills'; ClimbHelp: ''),
    (Like: 'deaths'; ClimbLike: ''; More: ''; Header: 'Deaths'; Help: 'deaths'; ClimbHelp: ''),
    (Like: 'kdr'; ClimbLike: ''; More: ''; Header: 'K/D'; Help: 'kdr'; ClimbHelp: ''),
    (Like: 'hs'; ClimbLike: ''; More: ''; Header: 'HS'; Help: 'hs (headshot kills)'; ClimbHelp: ''),
    (Like: 'caps'; ClimbLike: ''; More: ''; Header: 'Caps'; Help: 'caps (flags)'; ClimbHelp: ''),
    (Like: 'wins'; ClimbLike: ''; More: ''; Header: 'Wins'; Help: 'wins'; ClimbHelp: ''),
    (Like: ''; ClimbLike: 'climbmaps'; More: ' maps map results '; Header: 'Maps'; Help: '';
      ClimbHelp: 'maps (finished, each mode counts)'),
    (Like: ''; ClimbLike: 'climbfinishes caps'; More: ' runs run finishes '; Header: 'Finishes'; Help: '';
      ClimbHelp: 'finishes (approved)'),
    (Like: ''; ClimbLike: 'climbrecords'; More: ' records record wr '; Header: 'Records'; Help: '';
      ClimbHelp: 'records (runs that set one)'),
    (Like: 'time'; ClimbLike: 'climbtime'; More: ''; Header: 'Time'; Help: 'time (played)'; ClimbHelp: 'time (of the runs)'),
    (Like: 'pace'; ClimbLike: ''; More: ''; Header: 'Kills/h'; Help: 'pace (kills an hour)'; ClimbHelp: ''));

{ the day, the week (from Monday) or the month that runs: its counters in an account (PERIOD_*), the key they have while
  they are of now, its name in a title and its start }
procedure PeriodNow(const Which: AnsiString; out PI, Key: LongInt; out Title: AnsiString; out Since: TDateTime);
var
  Dow: LongInt;
  Y, M, D: Word;
begin
  if Which = 'day' then
  begin
    PI := PERIOD_DAY;
    Key := DayKey(Now);
    Title := 'Today';
    Since := Trunc(Now);
  end
  else if Which = 'week' then
  begin
    PI := PERIOD_WEEK;
    Key := WeekKey(Now);
    Title := 'This Week';
    Dow := DayOfWeek(Now); { 1 = Sunday }
    if Dow = 1 then Dow := 7 else Dec(Dow);
    Since := Trunc(Now) - (Dow - 1);
  end
  else
  begin
    PI := PERIOD_MONTH;
    Key := MonthKey(Now);
    Title := 'This Month';
    DecodeDate(Now, Y, M, D);
    Since := EncodeDate(Y, M, 1);
  end;
end;

{ who has something of the day, the week or the month: the accounts of this server, and with SharedRankings of every
  server - their period is kept with the name, so the view is built once }
function PeriodRows(E: TZSEngine; Slot, PI, Key: LongInt): TPeriodRows;
var
  Entries: TRankEntryArray;
  P: PPlayerProfile;
  Tmp: TPlayerProfile;
  PS: ^TPeriodStats;
  k, n, Me: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  Entries := RankingEntries(E);
  Result := nil;
  SetLength(Result, Length(Entries));
  n := 0;
  for k := 0 to High(Entries) do
  begin
    P := RankingView(E, Entries[k], Tmp);
    if P = nil then
      Continue;
    PS := @P^.Period[PI];
    { a period only counts while its key is the current day, week or month }
    if (PS^.Key <> Key) or (PS^.Kills + PS^.Deaths + PS^.Caps + PS^.Wins <= 0) then
      Continue;
    Result[n].Name := P^.ActiveName;
    Result[n].Mine := (Entries[k].Idx >= 0) and (Entries[k].Idx = Me);
    Result[n].Points := PS^.PointsDelta;
    Result[n].Kills := PS^.Kills;
    Result[n].Deaths := PS^.Deaths;
    Result[n].HS := PS^.Headshots;
    Result[n].Caps := PS^.Caps;
    Result[n].Wins := PS^.Wins;
    Result[n].Seconds := PS^.TimePlayed;
    Inc(n);
  end;
  SetLength(Result, n);
end;

{ kills an hour of play }
function PeriodPace(const R: TPeriodRow): Double;
begin
  Result := SafeDivD(R.Kills * 3600.0, R.Seconds);
end;

function AnyCaps(const Rows: TPeriodRows): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to High(Rows) do
    if Rows[k].Caps > 0 then
      Exit(True);
end;

procedure ListTopPeriod(E: TZSEngine; Slot: LongInt; const Which: AnsiString; Page: LongInt);
const
  PER_PAGE = 15;
  { place, nick, points, kills, deaths, K/D, HS, caps, wins, time: 95 of LINE_W }
  C: array[0..9] of LongInt = (5, 24, 9, 8, 8, 8, 8, 7, 7, 11);
var
  PI, Key, k, n, Pages, First: LongInt;
  Title, Activity: AnsiString;
  Since: TDateTime;
  ShowCaps: Boolean;
  Order: TIntArray;
  Rows: TPeriodRows;
  R: ^TPeriodRow;
begin
  PeriodNow(Which, PI, Key, Title, Since);
  if ClimbRanking(E) then
  begin
    ListClimbPeriod(E, Slot, Which, Title, Since, Page);
    Exit;
  end;
  Rows := PeriodRows(E, Slot, PI, Key);
  n := Length(Rows);
  if n = 0 then
  begin
    Out(E, Slot, Format('Nobody has played %s yet.', [LowerCase(Title)]), CLR_HEADER);
    Exit;
  end;
  ShowCaps := CaptureStyle(E.Match.GameStyle) or AnyCaps(Rows);
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
  begin
    SortKeys[k * 2] := Rows[k].Points;
    SortKeys[k * 2 + 1] := Rows[k].Kills;
    SortTie[k] := -Rows[k].Deaths;
  end;
  Pages := PageCount(n, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Order := BestRows(n, Min(n, First + PER_PAGE));
  Header(E, Slot, Format('Top %s%s [Page %d/%d] (%d players)', [Title, AllServers(E), Page, Pages, n]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Points', 'Kills', 'Deaths', 'K/D', 'HS', BoolToStr(ShowCaps, 'Caps', 'K/h'), 'Wins', 'Time'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for k := First to Min(n - 1, First + PER_PAGE - 1) do
  begin
    R := @Rows[Order[k]];
    if ShowCaps then Activity := Num(R^.Caps)
    else if R^.Seconds > 0 then Activity := Num(Round(PeriodPace(R^)))
    else Activity := '-';
    Row(E, Slot, [IntToStr(k + 1), Copy(R^.Name, 1, C[1] - 1), Signed(Round(R^.Points)), Num(R^.Kills), Num(R^.Deaths),
      KD(R^.Kills, R^.Deaths), Num(R^.HS), Activity, Num(R^.Wins), FormatDurationShort(Round(R^.Seconds))], C,
      RowColor(k + 1, R^.Mine));
  end;
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPPERIOD, Which, Page, Pages);
end;

{ the metrics a list of a period has: a season keeps no headshots, an archived climb season the points and the results
  only (TSeasonEntry, TClimbSeasonEntry) }
function PeriodAllowed(const A: TPeriodAsk): TPeriodMetrics;
begin
  if not A.Climb then
  begin
    Result := PERIOD_FIGHTS;
    if A.Which = 'season' then
      Exclude(Result, pmHS);
  end
  else if A.Season > 0 then
    Result := [pmPoints, pmMaps]
  else
    Result := PERIOD_CLIMB;
end;

{ the metric a word names, by the names it has in !topby, True when the list has it; else Why says why not, '' for a
  word that is no metric }
function PeriodMetricOf(const A: TPeriodAsk; const Token: AnsiString; out M: TPeriodMetric; out Why: AnsiString): Boolean;
var
  Id: LongInt;
  k: TPeriodMetric;
  Allowed: TPeriodMetrics;
  Pass: Boolean;

  { the word is one of the names !topby has for a metric of Likes }
  function Named(const Likes: AnsiString): Boolean;
  var
    L: TStringArray;
    i: LongInt;
  begin
    Result := False;
    if Id < 0 then
      Exit;
    L := SplitWords(Likes);
    for i := 0 to High(L) do
      if MetricIndex(PLAYER_METRICS, L[i]) = Id then
        Exit(True);
  end;

begin
  Result := False;
  Why := '';
  M := pmPoints;
  Id := MetricIndex(PLAYER_METRICS, Token);
  { the points of the season are its points }
  if (A.Which = 'season') and not A.Climb and Named('seasonpoints') then
    Exit(True);
  Allowed := PeriodAllowed(A);
  { the metrics of the list first, then the ones it does not have }
  for Pass := True downto False do
    for k := Low(TPeriodMetric) to High(TPeriodMetric) do
      if ((k in Allowed) = Pass) and (Named(PERIOD_METRICS[k].Like) or
         (A.Climb and Named(PERIOD_METRICS[k].ClimbLike)) or (Pos(' ' + Token + ' ', PERIOD_METRICS[k].More) > 0)) then
      begin
        M := k;
        Result := Pass;
        if Result then
          Exit;
        if A.Climb and (k in PERIOD_CLIMB) then
          Why := 'not kept of a past season'
        else if A.Climb then
          Why := 'this list counts climbing'
        else if k = pmHS then
          Why := 'not kept for a season'
        else
          Why := 'climb servers only';
        Exit;
      end;
  if not A.Climb and (Id >= MetricIndex(PLAYER_METRICS, 'climbpoints')) and
     (Id <= MetricIndex(PLAYER_METRICS, 'climbtime')) then
    Why := 'climb servers only'
  { a weapon counts by its whole name only: a typo of another metric is no weapon }
  else if PlayerMetricId(Token, True) >= 0 then
    Why := 'all time only: !topby';
end;

{ the words of a list of a period by metrics: for a season its number first (#3, or 3 before a metric), then up to five
  metrics and the page, separated as those of !topby }
function ReadPeriodAsk(E: TZSEngine; const Which, Query: AnsiString; var Page: LongInt): TPeriodAsk;
var
  Tokens: TStringArray;
  Number, Why: AnsiString;
  M: TPeriodMetric;
  k, First: LongInt;
begin
  Result := Default(TPeriodAsk);
  Result.Which := Which;
  Result.Place := -1;
  if Which = 'season' then
    Result.Climb := E.ClimbOn
  else
    Result.Climb := ClimbRanking(E);
  Tokens := MetricTokens(Query, Page);
  First := 0;
  if (Which = 'season') and (Length(Tokens) > 0) then
  begin
    Number := Tokens[0];
    if Number[1] = '#' then
      Delete(Number, 1, 1);
    if AllDigits(Number) then
    begin
      First := 1;
      Result.Season := StrToIntDef(Number, MaxInt);
      { the number of the running season is that season, as in !topseason }
      if Result.Season = E.DB.Server.SeasonId then
        Result.Season := 0;
      if Result.Season > 0 then
      begin
        Result.Place := -2;
        for k := 0 to High(E.DB.Seasons) do
          if E.DB.Seasons[k].Id = Result.Season then
            Result.Place := k;
      end;
    end;
  end;
  for k := First to High(Tokens) do
    if PeriodMetricOf(Result, Tokens[k], M, Why) then
      TakeMetric(Result.Asked, Tokens[k], Ord(M))
    else if Why <> '' then
      Result.LeftOut := Result.LeftOut + IfText(Result.LeftOut <> '', ', ') + Format('%s (%s)', [Tokens[k], Why])
    else
      TakeMetric(Result.Asked, Tokens[k], -1);
  SetLength(Result.Metrics, Length(Result.Asked.Ids));
  for k := 0 to High(Result.Metrics) do
    Result.Metrics[k] := TPeriodMetric(Result.Asked.Ids[k]);
end;

{ a text that names a metric of the list: only that costs a turn of the list limits }
function HasPeriodMetric(E: TZSEngine; const Which, Query: AnsiString): Boolean;
var
  Page: LongInt;
begin
  Page := 1;
  Result := Length(ReadPeriodAsk(E, Which, Query, Page).Metrics) > 0;
end;

{ numbers alone - a page, a season, also as #3 - and no metric: the plain list }
function OnlyNumbers(const Text: AnsiString): Boolean;
var
  W: TStringArray;
  k: LongInt;
begin
  W := SplitWords(StringReplace(Text, '#', '', [rfReplaceAll]));
  for k := 0 to High(W) do
    if not IsWholeNumber(W[k]) then
      Exit(False);
  Result := True;
end;

{ the metrics of the list A asks for as its help names them; captures only where they are played for }
function PeriodItems(E: TZSEngine; const A: TPeriodAsk): TStringArray;
var
  M: TPeriodMetric;
begin
  Result := nil;
  for M := Low(TPeriodMetric) to High(TPeriodMetric) do
    if (M in PeriodAllowed(A)) and ((M <> pmCaps) or CaptureStyle(E.Match.GameStyle)) then
      if A.Climb then
        PushNeed(Result, PERIOD_METRICS[M].ClimbHelp)
      else
        PushNeed(Result, PERIOD_METRICS[M].Help);
end;

{ the short help of the list A asks for: its metrics - those of a past season when A names one - and an example }
procedure TopPeriodHelp(E: TZSEngine; Slot: LongInt; const A: TPeriodAsk);
const
  { the least of the two metrics of a list of fights that are a ratio or a rate }
  LEAST = 'kdr of fewer than %d kills+deaths and pace of less than %s are "-" and come last.';
var
  Cmd, Season, Example, Older: AnsiString;
begin
  Cmd := '!top' + A.Which + 'by';
  Season := IfText(A.Which = 'season', ' [#season]');
  if A.Which = 'day' then
    Header(E, Slot, Cmd + ' - the best of today by what you choose', LINE_W)
  else if A.Season > 0 then
    Header(E, Slot, Format('%s - the best of season %d by what you choose', [Cmd, A.Season]), LINE_W)
  else
    Header(E, Slot, Cmd + ' - the best of this ' + A.Which + ' by what you choose', LINE_W);
  Out(E, Slot, Format('Usage: %s%s <metric1;metric2;...> [page]  (up to 5, separated by , ; or space)', [Cmd, Season]),
    CLR_HINT);
  Out(E, Slot, 'Sorted by the first metric, ties by the next ones, then by the points.', CLR_SUBHEADER);
  WrapList(E, Slot, 'Metrics: ', PeriodItems(E, A), WHITE);
  if not A.Climb and (E.Cfg.MinSamplePercent > 0) then
    Out(E, Slot, Format(LEAST, [Ceil(SampleNeed(E, SAMPLE_EVENTS)),
      FormatDurationShort(Ceil(SampleNeed(E, SAMPLE_PERIOD_SECONDS)))]), CLR_HINT);
  if A.Climb then
  begin
    Example := 'finishes;time';
    Older := 'maps';
  end
  else
  begin
    Example := 'kdr;kills';
    Older := 'kills';
  end;
  if A.Which <> 'season' then
    Out(E, Slot, Format('Example: %s %s   the same: !top%s %s', [Cmd, Example, A.Which, Example]), CLR_HINT)
  else if Length(E.DB.Seasons) > 0 then
    Out(E, Slot, Format('Example: %s %s   a past season: %s #%d %s', [Cmd, Example, Cmd,
      E.DB.Seasons[High(E.DB.Seasons)].Id, Older]), CLR_HINT)
  else
    Out(E, Slot, Format('Example: %s %s', [Cmd, Example]), CLR_HINT);
end;

{ the players of the season that runs, in the order of !topseason (this server's: a season is not shared) }
function SeasonRows(E: TZSEngine; Slot: LongInt): TPeriodRows;
var
  r, n, Idx, Me: LongInt;
  P: PPlayerProfile;
begin
  Me := ViewerIndex(E, Slot);
  Result := nil;
  SetLength(Result, E.DB.Ranks[RANK_SEASON].Count);
  n := 0;
  for r := 1 to E.DB.Ranks[RANK_SEASON].Count do
  begin
    Idx := E.DB.Ranks[RANK_SEASON].At(r);
    if not E.DB.Valid(Idx) then
      Continue;
    P := E.DB.Profiles[Idx];
    Result[n].Name := P^.ActiveName;
    Result[n].Mine := Idx = Me;
    Result[n].Points := P^.SeasonPoints;
    Result[n].Total := P^.Points;
    Result[n].Kills := P^.SeasonKills;
    Result[n].Deaths := P^.SeasonDeaths;
    Result[n].Caps := P^.SeasonCaps;
    Result[n].Wins := P^.SeasonWins;
    Result[n].Seconds := P^.SeasonTime;
    Inc(n);
  end;
  SetLength(Result, n);
end;

{ the players a season kept when it ended }
function ArchiveRows(E: TZSEngine; Slot, Place: LongInt): TPeriodRows;
var
  k, Me, MeId: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  MeId := 0;
  if E.DB.Valid(Me) then
    MeId := E.DB.Profiles[Me]^.ID;
  Result := nil;
  SetLength(Result, Length(E.DB.Seasons[Place].Entries));
  for k := 0 to High(Result) do
    with E.DB.Seasons[Place].Entries[k] do
    begin
      Result[k].Name := Name;
      Result[k].Mine := (MeId <> 0) and (ProfileId = MeId);
      Result[k].Points := SeasonPoints;
      Result[k].Total := Points;
      Result[k].Kills := Kills;
      Result[k].Deaths := Deaths;
      Result[k].Caps := Caps;
      Result[k].Wins := Wins;
      Result[k].Seconds := TimePlayed;
    end;
end;

{ the climbers of a period: those of the approved runs since its start, or what a past season kept of them }
function ClimbRows(E: TZSEngine; Slot: LongInt; const A: TPeriodAsk; Since: TDateTime): TPeriodRows;
var
  T: TClimbTotals;
  k, Me, MeId: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  MeId := 0;
  if E.DB.Valid(Me) then
    MeId := E.DB.Profiles[Me]^.ID;
  Result := nil;
  if A.Season > 0 then
  begin
    SetLength(Result, Length(E.DB.Seasons[A.Place].Climb));
    for k := 0 to High(Result) do
      with E.DB.Seasons[A.Place].Climb[k] do
      begin
        Result[k].Name := Name;
        Result[k].Mine := (MeId <> 0) and (Id = MeId);
        Result[k].Points := Points;
        Result[k].Maps := Results;
      end;
    Exit;
  end;
  T := E.ClimbTotalsSince(Since, A.Which = 'season');
  SetLength(Result, Length(T));
  for k := 0 to High(T) do
  begin
    Result[k].Name := T[k].Name;
    Result[k].Mine := (MeId <> 0) and (T[k].Id = MeId);
    Result[k].Points := T[k].Points;
    Result[k].Maps := T[k].Results;
    Result[k].Runs := T[k].Runs;
    Result[k].Records := T[k].Records;
    Result[k].Seconds := T[k].Ticks / TICKS_PER_SECOND;
  end;
end;

{ !topdayby, !topweekby, !topmonthby, !topseasonby: the columns of the plain list and one for every metric it has none
  for, sorted by the metrics, a tie by the points of the period and then the order of the plain list }
procedure ListPeriodBy(E: TZSEngine; Slot: LongInt; const Which, Query: AnsiString; Page: LongInt);
const
  { a column that is no metric: the points of the account in a season }
  COL_TOTAL = -1;
var
  A: TPeriodAsk;
  Asked: TPeriodMetrics;
  Rows: TPeriodRows;
  Order, Cols, Widths: TIntArray;
  Heads, Titles, Cells, Needed: TStringArray;
  Short: array[TPeriodMetric] of Boolean;
  k, c, n, PerPage, Pages, First, PI, Key: LongInt;
  M: TPeriodMetric;
  Title, Start, Tail, Period: AnsiString;
  Since: TDateTime;
  ShowCaps, Season: Boolean;
  R: ^TPeriodRow;

  function Value(const R: TPeriodRow; M: TPeriodMetric): Double;
  begin
    case M of
      pmKills: Result := R.Kills;
      pmDeaths: Result := R.Deaths;
      pmKD: Result := R.Kills / Max(1, R.Deaths);
      pmHS: Result := R.HS;
      pmCaps: Result := R.Caps;
      pmWins: Result := R.Wins;
      pmTime: Result := R.Seconds;
      pmPace: Result := PeriodPace(R);
      pmMaps: Result := R.Maps;
      pmRuns: Result := R.Runs;
      pmRecords: Result := R.Records;
      else Result := R.Points;
    end;
  end;

  { the least a ratio or a rate is made of before the list ranks it, and what an account has of it }
  function Need(M: TPeriodMetric): Double;
  begin
    case M of
      pmKD: Result := SampleNeed(E, SAMPLE_EVENTS);
      pmPace: Result := SampleNeed(E, SAMPLE_PERIOD_SECONDS);
      else Result := 0;
    end;
  end;

  function TooFew(const R: TPeriodRow; M: TPeriodMetric): Boolean;
  begin
    case M of
      pmKD: Result := R.Kills + R.Deaths < Need(M);
      pmPace: Result := R.Seconds < Need(M);
      else Result := False;
    end;
  end;

  procedure Col(Id, Width: LongInt; const Head: AnsiString);
  begin
    SetLength(Cols, Length(Cols) + 1);
    SetLength(Widths, Length(Cols) + 2);
    SetLength(Heads, Length(Cols) + 2);
    Cols[High(Cols)] := Id;
    Widths[High(Widths)] := Width;
    Heads[High(Heads)] := Head;
  end;

  function Cell(const R: TPeriodRow; Id: LongInt): AnsiString;
  begin
    if Id = COL_TOTAL then
      Exit(Num(R.Total));
    M := TPeriodMetric(Id);
    if (M in Asked) and TooFew(R, M) then
    begin
      Short[M] := True;
      Exit('-');
    end;
    case M of
      pmPoints:
        if A.Climb then
          Result := FloatStr(R.Points, 1)
        else
          Result := Signed(Round(R.Points));
      pmKD: Result := KD(R.Kills, R.Deaths);
      pmTime: Result := FormatDurationShort(Round(R.Seconds));
      pmPace:
        { by the pace with a decimal, as !topby shows it; else the round number of !topday }
        if M in Asked then
          Result := FloatStr(PeriodPace(R), 1)
        else if R.Seconds > 0 then
          Result := Num(Round(PeriodPace(R)))
        else
          Result := '-';
      else Result := Num(Round(Value(R, M)));
    end;
  end;

  { the words the list did not take, the unknown ones as !topby names them }
  procedure Notes;
  begin
    if A.LeftOut <> '' then
      Out(E, Slot, Clip('[Note] Left out: ' + A.LeftOut, LINE_W), CLR_HINT);
    MetricNotes(E, Slot, A.Asked);
  end;

begin
  Season := Which = 'season';
  A := ReadPeriodAsk(E, Which, Query, Page);
  if A.Place = -2 then
  begin
    SayNoSeason(E, Slot);
    Exit;
  end;
  if Length(A.Metrics) = 0 then
  begin
    Out(E, Slot, 'No valid metric given.', CLR_BAD);
    Notes;
    TopPeriodHelp(E, Slot, A);
    Exit;
  end;
  if Season and (A.Season = 0) and (E.DB.Server.SeasonId <= 0) then
  begin
    Out(E, Slot, 'No season is running on this server.', CLR_WARN);
    Exit;
  end;

  { the rows and the words of the title: what it is about, and what follows the metrics }
  Tail := '';
  Period := '';
  if Season then
  begin
    k := A.Season;
    if k = 0 then
      k := E.DB.Server.SeasonId;
    Start := 'Season ' + IntToStr(k);
    if A.Climb then
    begin
      Start := 'Climb season ' + IntToStr(k);
      Rows := ClimbRows(E, Slot, A, E.DB.Server.SeasonStart);
    end
    else if A.Season > 0 then
    begin
      Rows := ArchiveRows(E, Slot, A.Place);
      Tail := '  ' + FormatDateTime('yyyy-mm-dd', E.DB.Seasons[A.Place].StartDate) + ' - ' +
        FormatDateTime('yyyy-mm-dd', E.DB.Seasons[A.Place].EndDate);
    end
    else
    begin
      Rows := SeasonRows(E, Slot);
      Tail := ' - ends ' + FormatDateTime('yyyy-mm-dd', E.DB.Server.SeasonEnd);
    end;
  end
  else
  begin
    PeriodNow(Which, PI, Key, Period, Since);
    if A.Climb then
    begin
      Start := 'Top Climbers ' + Period;
      Rows := ClimbRows(E, Slot, A, Since);
    end
    else
    begin
      Start := 'Top ' + Period + AllServers(E);
      Rows := PeriodRows(E, Slot, PI, Key);
    end;
  end;
  n := Length(Rows);
  if n = 0 then
  begin
    if Season and A.Climb then
      Out(E, Slot, 'No ranked climb times in this season.', CLR_HEADER)
    else if Season and (A.Season > 0) then
      Out(E, Slot, 'Nobody played in this season.', CLR_HEADER)
    else if Season then
      Out(E, Slot, 'Nobody has played in this season yet.', CLR_HEADER)
    else if A.Climb then
      SayNoClimbRuns(E, Slot, Period)
    else
      Out(E, Slot, Format('Nobody has played %s yet.', [LowerCase(Period)]), CLR_HEADER);
    Exit;
  end;

  Asked := [];
  Titles := nil;
  SetLength(Titles, Length(A.Metrics));
  PrepareSort(n, Length(A.Metrics));
  for c := 0 to High(A.Metrics) do
  begin
    M := A.Metrics[c];
    Include(Asked, M);
    Short[M] := False;
    Titles[c] := PERIOD_METRICS[M].Header;
    for k := 0 to n - 1 do
      if TooFew(Rows[k], M) then
        SortKeys[k * SortCols + c] := -MaxDouble
      else
        SortKeys[k * SortCols + c] := Value(Rows[k], M);
  end;
  for k := 0 to n - 1 do
    SortTie[k] := Rows[k].Points;
  { the rows of a page as the plain list has them }
  if Season or A.Climb then
    PerPage := Max(5, E.Cfg.TopDisplayLinesCount)
  else
    PerPage := 15;
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Order := BestRows(n, Min(n, First + PerPage));

  { the columns after the place (5) and the nick; with both captures and kills an hour the nick gives way: at most 99 }
  Cols := nil;
  Heads := ['#', 'Nick'];
  Widths := nil;
  SetLength(Widths, 2);
  Widths[0] := 5;
  Widths[1] := 24;
  if A.Climb then
  begin
    Widths[1] := 28;
    Col(Ord(pmPoints), 14, 'Climb points');
    Col(Ord(pmMaps), 20, 'Map / mode results');
    if A.Season = 0 then
    begin
      Col(Ord(pmRuns), 10, 'Finishes');
      Col(Ord(pmRecords), 10, 'Records');
      Col(Ord(pmTime), 11, 'Time');
    end;
  end
  else
  begin
    ShowCaps := Season or (pmCaps in Asked) or CaptureStyle(E.Match.GameStyle) or AnyCaps(Rows);
    if ShowCaps and (pmPace in Asked) then
      Widths[1] := 20;
    if Season then
    begin
      Col(Ord(pmPoints), 9, 'Season');
      Col(COL_TOTAL, 9, 'Points');
    end
    else
      Col(Ord(pmPoints), 9, 'Points');
    Col(Ord(pmKills), 8, 'Kills');
    Col(Ord(pmDeaths), 8, 'Deaths');
    Col(Ord(pmKD), 8, 'K/D');
    if not Season then
      Col(Ord(pmHS), 8, 'HS');
    if ShowCaps then
      Col(Ord(pmCaps), 7, 'Caps');
    if not ShowCaps or (pmPace in Asked) then
      Col(Ord(pmPace), 7, 'K/h');
    Col(Ord(pmWins), 7, 'Wins');
    Col(Ord(pmTime), 11, 'Time');
  end;

  Tail := Format('%s [Page %d/%d] (%d players)', [Tail, Page, Pages, n]);
  Title := Start + ' by ';
  Header(E, Slot, Title + MetricTitle(Titles, LINE_W - 4 - Length(Title + Tail), ', ') + Tail, LINE_W);
  Row(E, Slot, Heads, Widths, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Cells := nil;
  SetLength(Cells, Length(Heads));
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    R := @Rows[Order[k]];
    Cells[0] := IntToStr(k + 1);
    Cells[1] := Copy(R^.Name, 1, Widths[1] - 1);
    for c := 0 to High(Cols) do
      Cells[c + 2] := Cell(R^, Cols[c]);
    Row(E, Slot, Cells, Widths, RowColor(k + 1, R^.Mine));
  end;
  Needed := nil;
  for c := 0 to High(A.Metrics) do
    if Short[A.Metrics[c]] then
    begin
      if A.Metrics[c] = pmPace then
        Title := 'played'
      else
        Title := 'kills+deaths';
      PushNeed(Needed, NeedItem(PERIOD_METRICS[A.Metrics[c]].Header, Title, Need(A.Metrics[c])));
    end;
  NeedNote(E, Slot, Needed);
  if A.Climb and (A.Season = 0) then
    Out(E, Slot, Format('From the approved runs of the %s on the maps that give points; Records = runs that set one.',
      [Which]), CLR_HINT);
  Notes;
  PageHint(E, Slot, Page, Pages, 'players');
  if not Season then
    Remember(E, Slot, QK_TOPPERIODBY, Which + '|' + A.Asked.Words, Page, Pages)
  else if A.Season > 0 then
    Remember(E, Slot, QK_TOPSEASONBY, Format('#%d %s', [A.Season, A.Asked.Words]), Page, Pages)
  else
    Remember(E, Slot, QK_TOPSEASONBY, A.Asked.Words, Page, Pages);
end;

{ !topdayby, !topweekby, !topmonthby, !topseasonby, and !topday, !topweek, !topmonth, !topseason with a metric }
procedure CmdTopPeriodBy(E: TZSEngine; Slot: LongInt; const Which, Rest: AnsiString; Admin: Boolean);
var
  Page: LongInt;
begin
  Page := 1;
  if (Rest = '') or SameText(Rest, 'help') then
    TopPeriodHelp(E, Slot, ReadPeriodAsk(E, Which, '', Page))
  { a text without a metric gets the help without a turn of the list limits }
  else if not HasPeriodMetric(E, Which, Rest) or HeavyAllowed(E, Slot, Admin) then
    ListPeriodBy(E, Slot, Which, Rest, 1);
end;

{ the next page of one of them }
procedure PeriodByPage(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
var
  p: LongInt;
begin
  p := Pos('|', Query);
  ListPeriodBy(E, Slot, Copy(Query, 1, p - 1), Copy(Query, p + 1, MaxInt), Page);
end;
