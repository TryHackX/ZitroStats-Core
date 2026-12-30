{ zs_commands: player rankings, custom metric leaderboards and search }

{$I zs_cmd_metrics.inc}

{ ---------------- points ranking ---------------- }

{ the tier of an entry: this server's, '-' for a player of the other servers only }
function EntryTier(E: TZSEngine; Idx: LongInt): AnsiString;
begin
  if Idx >= 0 then
    Result := E.PlainTierName(Idx)
  else
    Result := '-';
end;

procedure TopRows(E: TZSEngine; Slot: LongInt; const Title: AnsiString; const Order: TRankEntryArray;
  First, Last, Mark: LongInt);
const
  { place, nick, tier, points, rating, K/D, kills, deaths (+ the mark): at most 90 of LINE_W }
  C: array[0..7] of LongInt = (5, 24, 16, 9, 9, 8, 8, 8);
var
  r, Idx, Me, Color: LongInt;
  P: PPlayerProfile;
  Tmp: TPlayerProfile;
  Suffix: AnsiString;
begin
  Header(E, Slot, Title, LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Tier', 'Points', 'Rating', 'K/D', 'Kills', 'Deaths'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Me := ViewerIndex(E, Slot);
  for r := First to Last do
  begin
    Idx := Order[r - 1].Idx;
    P := RankingView(E, Order[r - 1], Tmp);
    if P = nil then
      Continue;
    Suffix := '';
    if (Idx >= 0) and (Idx = Me) then
      Suffix := ' <YOU>';
    Color := RowColor(r, (Idx >= 0) and (Idx = Me));
    if r = Mark then
    begin
      { the own row keeps <YOU>, which marks it already }
      if Suffix = '' then
        Suffix := ' <*>';
      if (Idx < 0) or (Idx <> Me) then
        Color := CLR_SUBHEADER;
    end;
    Row(E, Slot, [IntToStr(r), Copy(P^.ActiveName, 1, C[1] - 1), Copy(EntryTier(E, Idx), 1, C[2] - 1), Num(P^.Points),
      FloatStr(PerfRating(E, P^), 1), KD(P^.Kills, P^.Deaths), Num(P^.Kills), Num(P^.Deaths) + Suffix], C, Color);
  end;
end;

procedure ListTop(E: TZSEngine; Slot, Page: LongInt);
var
  PerPage, Count, Pages, First: LongInt;
  Order: TRankEntryArray;
begin
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Order := RankingOrder(E);
  Count := Length(Order);
  if Count = 0 then
  begin
    Out(E, Slot, 'No players in the ranking yet.', CLR_HEADER);
    Exit;
  end;
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage + 1;
  TopRows(E, Slot, Format('Top Ranking%s [Page %d/%d] (Total: %d)', [AllServers(E), Page, Pages, Count]), Order,
    First, Min(Count, First + PerPage - 1), 0);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOP, '', Page, Pages);
end;

procedure ListTopAround(E: TZSEngine; Slot, Rank: LongInt);
var
  PerPage, Count, First, Last: LongInt;
  Order: TRankEntryArray;
begin
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Order := RankingOrder(E);
  Count := Length(Order);
  if Count = 0 then
  begin
    Out(E, Slot, 'No players in the ranking yet.', CLR_HEADER);
    Exit;
  end;
  Rank := EnsureRange(Rank, 1, Count);
  First := Max(1, Rank - PerPage div 2);
  Last := Min(Count, First + PerPage - 1);
  First := Max(1, Last - PerPage + 1);
  TopRows(E, Slot, Format('Top Ranking%s [Rank #%d-%d of %d]', [AllServers(E), First, Last, Count]), Order, First, Last, Rank);
  Out(E, Slot, 'Move with /zs_next and /zs_prev, or jump with !topi <position>.', CLR_HINT);
  Remember(E, Slot, QK_TOP, '', (First - 1) div PerPage + 1, PageCount(Count, PerPage));
end;

{ !topo on a climb server that does not count combat - the players online by their climb points
  (PURE) in the order of the climb rankings, with their place on !climbtop, as the website ranks them:
  the places of all of them from one pass over the accounts (ClimbPlaces), a list that goes through every account and
  counts as one (HeavyAllowed) }
procedure ClimbTopOnline(E: TZSEngine; Slot: LongInt);
const
  { place, nick, points, place on !climbtop, maps, records, top 3: 90 of LINE_W }
  C: array[0..6] of LongInt = (5, 26, 12, 12, 12, 12, 11);
var
  List, Recs, Ids, Places: array[0..MAX_PLAYERS - 1] of LongInt;
  Keys: array[0..MAX_PLAYERS - 1] of Int64;
  Pts: array[0..MAX_PLAYERS - 1] of Double;
  n, S, Idx, i, j, T, R, Id: LongInt;
  K: Int64;
  V: Double;
  A: TClimbAccount;
  P: PPlayerProfile;
  PlaceCell: AnsiString;
begin
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human then
    begin
      Idx := E.Identity.ProfileIndex(S);
      if E.DB.Valid(Idx) then
      begin
        List[n] := Idx;
        Ids[n] := E.DB.Profiles[Idx]^.ID;
        E.ClimbScore(Ids[n], CLIMB_PURE, Pts[n], Recs[n]);
        Keys[n] := ClimbPointsKey(Pts[n]);
        Inc(n);
      end;
    end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players online.', CLR_HEADER);
    Exit;
  end;
  if not HeavyAllowed(E, Slot, CallerAdmin) then
    Exit;
  for i := 1 to n - 1 do
  begin
    T := List[i];
    K := Keys[i];
    R := Recs[i];
    Id := Ids[i];
    V := Pts[i];
    j := i - 1;
    while (j >= 0) and ClimbBefore(K, R, Id, Keys[j], Recs[j], Ids[j]) do
    begin
      List[j + 1] := List[j];
      Keys[j + 1] := Keys[j];
      Recs[j + 1] := Recs[j];
      Ids[j + 1] := Ids[j];
      Pts[j + 1] := Pts[j];
      Dec(j);
    end;
    List[j + 1] := T;
    Keys[j + 1] := K;
    Recs[j + 1] := R;
    Ids[j + 1] := Id;
    Pts[j + 1] := V;
  end;
  { their places on !climbtop, all from one pass over the accounts }
  ClimbPlaces(E, Ids, n, Places);
  Header(E, Slot, Format('Online Climb Ranking (%d Players)', [n]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Points', 'Place', 'Maps', 'Records', 'Top 3'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for i := 0 to n - 1 do
  begin
    P := E.DB.Profiles[List[i]];
    A := E.ClimbAccountOf(Ids[i]);
    if Places[i] > 0 then
      PlaceCell := '#' + IntToStr(Places[i])
    else
      PlaceCell := '-';
    Row(E, Slot, [IntToStr(i + 1), Copy(P^.ActiveName, 1, C[1] - 1), FloatStr(Pts[i], 1), PlaceCell, Num(A.Maps),
      Num(A.Records), Num(A.Top3)], C, RowColor(i + 1, List[i] = ViewerIndex(E, Slot)));
  end;
  Out(E, Slot, 'Sorted by climb points (PURE); Place is the place on !climbtop.', CLR_HINT);
end;

procedure ListTopOnline(E: TZSEngine; Slot: LongInt);
const
  { place, nick, tier, points, rank, rating, K/D, kills: 88 of LINE_W }
  C: array[0..7] of LongInt = (5, 24, 16, 9, 9, 9, 8, 8);
var
  List, Pts: array[0..MAX_PLAYERS - 1] of LongInt;
  n, S, Idx, i, j, T, V: LongInt;
  P: PPlayerProfile;
  RankCell: AnsiString;
begin
  if ClimbRanking(E) then
  begin
    ClimbTopOnline(E, Slot);
    Exit;
  end;
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human then
    begin
      Idx := E.Identity.ProfileIndex(S);
      if E.DB.Valid(Idx) then
      begin
        List[n] := Idx;
        Inc(n);
      end;
    end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players online.', CLR_HEADER);
    Exit;
  end;
  for i := 0 to n - 1 do
    Pts[i] := RankingPoints(E, List[i]);
  for i := 1 to n - 1 do
  begin
    T := List[i];
    V := Pts[i];
    j := i - 1;
    while (j >= 0) and (Pts[j] < V) do
    begin
      List[j + 1] := List[j];
      Pts[j + 1] := Pts[j];
      Dec(j);
    end;
    List[j + 1] := T;
    Pts[j + 1] := V;
  end;
  Header(E, Slot, Format('Online Ranking (%d Players)', [n]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Tier', 'Points', 'Rank', 'Rating', 'K/D', 'Kills'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for i := 0 to n - 1 do
  begin
    P := E.DB.Profiles[List[i]];
    { an account not in the ranking (yet) has no place: '-', not '#-' }
    RankCell := RankText(E, List[i]);
    if RankCell <> '-' then
      RankCell := '#' + RankCell;
    Row(E, Slot, [IntToStr(i + 1), Copy(P^.ActiveName, 1, C[1] - 1), Copy(E.PlainTierName(List[i]), 1, C[2] - 1), Num(Pts[i]),
      RankCell, FloatStr(PerfRating(E, P^), 1), KD(P^.Kills, P^.Deaths), Num(P^.Kills)], C,
      RowColor(i + 1, List[i] = ViewerIndex(E, Slot)));
  end;
  if RankingShared(E) then
    Out(E, Slot, 'Sorted by the points of every server; Rank is the place in the ranking of all servers.', CLR_HINT)
  else
    Out(E, Slot, 'Sorted by points; Rank is the place in the whole ranking.', CLR_HINT);
end;

{ ---------------- custom metric leaderboards ---------------- }

{ a climb server where no account has fights, not even those of other servers: a list by a metric of combat would be
  rows of 0 }
function ClimbsOnly(E: TZSEngine): Boolean;
begin
  Result := ClimbRanking(E) and not RankingShared(E);
end;

type
  { where a group of metrics means something: everywhere, on a climb server, on one that counts no fights, on every other;
    in the modes with a flag to carry, with flags of teams, with captures, Hold the Flag, Pointmatch, Rambomatch; with
    rounds, with rounds of teams, with teams, with friendly fire; mwServer: for the whole server, not for one player }
  TMetricWhen = (mwAlways, mwClimb, mwClimbOnly, mwFights, mwCarrier, mwFlags, mwCaps, mwHtf, mwPM, mwRM, mwRounds,
    mwTeamRounds, mwTeams, mwFriendlyFire, mwServer);
  { the metrics a help names under one title: "name, name (what it is)". The website offers the same names while a command
    is typed (WebWords), so the ones most people want come first }
  TMetricGroup = record
    Title, Names: AnsiString;
    Color: PLongInt;          { nil = white }
    When: TMetricWhen;
  end;

const
  { the weapons as most players type them }
  WEAPON_WORDS = 'socom, deagle, mp5, ak, aug, spas, ruger, m79, barrett, minimi, minigun, knife, saw, law, flamer, bow, grenade';

  TOPBY_GROUPS: array[0..23] of TMetricGroup = (
    (Title: 'Climb'; Names: 'climbpoints, climbmaps, climbrecords, climbruns (attempts), climbfinishes, climbtime';
      Color: @CLR_HEADER; When: mwClimb),
    (Title: 'Activity'; Names: 'spec (time as a spectator), achievements, badges'; Color: @CLR_ACTIVITY; When: mwClimbOnly),
    (Title: 'Core & Rating'; Names: 'kills, deaths, kdr, assists, points, rating, tier, skill, selfkills, forced, ' +
      'underfire, mmr, glicko, openskill, cover, covershot, favvictim, nemesis'; Color: @CLR_HEADER; When: mwFights),
    (Title: 'Accuracy & Damage'; Names: 'acc, hs, hsacc, shots, hits, dmg, dmgtaken, dmgratio, dmgkills, dmgdeaths, ' +
      'body, bodyacc, legs, legacc'; Color: @CLR_COMBAT; When: mwFights),
    (Title: 'Healing & Kits'; Names: 'healed, regen, healkits (kits that healed), kits (every kit picked up), medkits, ' +
      'nadekits, clusterkits, vestkits, berserkkits, predatorkits, flamerkits'; Color: @CLR_COMBAT; When: mwFights),
    (Title: 'Distance & Timing'; Names: 'longkill, barretkill, avgdist, long100, barrettlong, ttk, bestttk, longestlife';
      Color: @CLR_SHOOTING; When: mwFights),
    (Title: 'Read from the server'; Names: 'collaterals, backkills, backdeaths, longesths, longestair (bullet flight), ' +
      'accstand, acccrouch, accprone, accair (accuracy by how the shooter stood), longesthit, ' +
      'hitdist (the hits'' distance), hitair, killair (how long the bullets of hits and kills flew)';
      Color: @CLR_SHOOTING; When: mwFights),
    (Title: 'Streaks & Feats'; Names: 'maxstreak, streak5, streak10, streak15, streak20, streak25, shutdowns, finishers, ' +
      'firstblood, firstdmg, dom, revenge, posthumous'; Color: @CLR_FEATS; When: mwFights),
    (Title: 'Movement'; Names: 'prone, camp, bink, airkills, heightkills, vestkills, spawnkills, spawndeaths, flytime';
      Color: @CLR_MATCHES; When: mwFights),
    (Title: 'Flag carrier'; Names: 'grabs, drops, fkills, flagtime, killswithflag, juggles'; Color: @CLR_OBJECTIVE;
      When: mwCarrier),
    (Title: 'Flag teamplay'; Names: 'flagassist, fdefense, escort'; Color: @CLR_OBJECTIVE; When: mwFlags),
    (Title: 'Captures'; Names: 'caps, returns, fastcap, fastcaps'; Color: @CLR_OBJECTIVE; When: mwCaps),
    (Title: 'Hold the Flag'; Names: 'htfpoints, htftime, htfteamtime, contested'; Color: @CLR_OBJECTIVE; When: mwHtf),
    (Title: 'Pointmatch'; Names: 'pmscore'; Color: @CLR_OBJECTIVE; When: mwPM),
    (Title: 'Rambomatch'; Names: 'rambo, bowkills, bowtime'; Color: @CLR_OBJECTIVE; When: mwRM),
    (Title: 'Matches'; Names: 'wins, losses, draws, winrate'; Color: @CLR_SUBHEADER; When: mwFights),
    (Title: 'Rounds'; Names: 'rwins, rlost, roundwr, roundratio, advrounds, advwins, roundfirstblood, laststand';
      Color: @CLR_SUBHEADER; When: mwRounds),
    (Title: 'Rounds of teams'; Names: 'clutches'; Color: @CLR_SUBHEADER; When: mwTeamRounds),
    (Title: 'Teamplay'; Names: 'savior, avenger, comebacks, leaverlosses, balmoves, volunteered (the team balance)';
      Color: @CLR_SUBHEADER; When: mwTeams),
    (Title: 'Activity'; Names: 'time, timealive, lifespan, timedead, spec, days, protect, pace, traveled, seasonpoints, ' +
      'achievements, badges'; Color: @CLR_ACTIVITY; When: mwFights),
    (Title: 'Multi-Kills'; Names: 'double, triple, multi, multix2, serial, insane, multi57, gimme, masta, stopit, mercy, ' +
      'cheater, explomulti'; Color: @CLR_TOP2; When: mwFights),
    (Title: 'Weapons'; Names: WEAPON_WORDS + ' (kills with it; add time, acc, hs or dmg: aktime, spasacc, lawdmg)';
      Color: @CLR_TOP1; When: mwFights),
    (Title: 'Special'; Names: 'stabs, throws, knifehits, knifeacc, knifestreak, sawhits, sawtime, nades, nadehits, ' +
      'nadeacc, nadekills, cluster, clusterhits, m79shots, m79hits, m79acc, lawshots, lawhits, lawacc, flamershots, ' +
      'flamerhits, flameracc, statgun (stationary gun hits), fists (punch hits)'; Color: @CLR_TEAMPLAY; When: mwFights),
    (Title: 'Friendly fire'; Names: 'tk, tked, friendlyhits, friendlyhitsby, tkdmg, tkdmgrec'; Color: @CLR_TEAMPLAY;
      When: mwFriendlyFire));

{ AllModes: also what only another mode has (help all) }
function MetricsHere(E: TZSEngine; When: TMetricWhen; AllModes: Boolean): Boolean;
begin
  if ClimbsOnly(E) then
    Exit(When in [mwAlways, mwClimb, mwClimbOnly, mwServer]);
  case When of
    mwClimb: Result := E.ClimbOn;
    mwClimbOnly: Result := False;
    mwCarrier: Result := AllModes or ObjectiveMode(E) or (E.Match.GameStyle = GS_PM);
    mwFlags: Result := AllModes or ObjectiveMode(E);
    mwCaps: Result := AllModes or CaptureStyle(E.Match.GameStyle);
    mwHtf: Result := AllModes or (E.Match.GameStyle = GS_HTF);
    mwPM: Result := AllModes or (E.Match.GameStyle = GS_PM);
    mwRM: Result := AllModes or (E.Match.GameStyle = GS_RM);
    mwRounds: Result := AllModes or E.Match.Survival;
    mwTeamRounds: Result := AllModes or (E.TeamGame and E.Match.Survival);
    mwTeams: Result := AllModes or E.TeamGame;
    mwFriendlyFire: Result := AllModes or (E.TeamGame and E.Match.FriendlyFire);
    else Result := True;
  end;
end;

{ "a, b (one, two), c" in its items: a comma between brackets belongs to the item }
function MetricItems(const Names: AnsiString): TStringArray;
var
  k, Depth, From: LongInt;
begin
  Result := nil;
  Depth := 0;
  From := 1;
  for k := 1 to Length(Names) + 1 do
    if (k > Length(Names)) or ((Names[k] = ',') and (Depth = 0)) then
    begin
      PushNeed(Result, Trim(Copy(Names, From, k - From)));
      From := k + 1;
    end
    else if Names[k] = '(' then
      Inc(Depth)
    else if Names[k] = ')' then
      Dec(Depth);
end;

{ the groups that mean something here: "[Title] name, name (what it is), ..." with its next lines two spaces in, or
  (Apart) the title on a line of its own. Server: also what only the whole server has }
procedure MetricGroups(E: TZSEngine; Slot: LongInt; const Groups: array of TMetricGroup; AllModes, Server, Apart: Boolean);
var
  g, k, Color: LongInt;
  Items: TStringArray;
  Line: AnsiString;
begin
  for g := 0 to High(Groups) do
  begin
    if not MetricsHere(E, Groups[g].When, AllModes) or ((Groups[g].When = mwServer) and not Server) then
      Continue;
    Color := WHITE;
    if Groups[g].Color <> nil then
      Color := Groups[g].Color^;
    Line := '[' + Groups[g].Title + '] ';
    if Apart then
    begin
      Out(E, Slot, TrimRight(Line), CLR_HEADER);
      Line := '  ';
    end;
    Items := MetricItems(Groups[g].Names);
    for k := 0 to High(Items) do
    begin
      if (Trim(Line) <> '') and (Length(Line) + Length(Items[k]) + Ord(k < High(Items)) > LINE_W) then
      begin
        Out(E, Slot, TrimRight(Line), Color);
        Line := '  ';
      end;
      Line := Line + Items[k] + IfText(k < High(Items), ', ');
    end;
    Out(E, Slot, Line, Color);
  end;
end;

{ the names of these groups alone, each once }
function MetricNames(E: TZSEngine; const Groups: array of TMetricGroup; Server: Boolean): TStringArray;
var
  g, k: LongInt;
  Items: TStringArray;
  Name, Seen: AnsiString;
begin
  Result := nil;
  Seen := ' ';
  for g := 0 to High(Groups) do
    if MetricsHere(E, Groups[g].When, False) and ((Groups[g].When <> mwServer) or Server) then
    begin
      Items := MetricItems(Groups[g].Names);
      for k := 0 to High(Items) do
      begin
        Name := SplitWords(Items[k])[0];
        if Pos(' ' + Name + ' ', Seen) > 0 then
          Continue;
        Seen := Seen + Name + ' ';
        PushNeed(Result, Name);
      end;
    end;
end;

procedure TopByHelp(E: TZSEngine; Slot: LongInt; AllModes: Boolean = False);
begin
  Header(E, Slot, 'ZitroStats Custom Leaderboards - !topby Help', LINE_W);
  Out(E, Slot, 'Usage: !topby <metric1;metric2;...> [page]  (up to 5, separated by , ; or space)', CLR_HINT);
  Out(E, Slot, 'Sorted by the first metric, ties broken by the next ones.', CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  MetricGroups(E, Slot, TOPBY_GROUPS, AllModes, True, False);
  Footer(E, Slot, LINE_W);
  if ClimbsOnly(E) then
  begin
    Out(E, Slot, 'Example: !topby climbmaps;climbrecords  or  !topby achievements 2', CLR_HINT);
    Exit;
  end;
  Out(E, Slot, 'Example: !topby rating;kdr  or  !topby dmg,kills,acc 2', CLR_HINT);
  if not AllModes then Out(E, Slot, 'Metrics for every game mode: !topby help all', CLR_HINT);
  if E.Cfg.MinSamplePercent > 0 then
    Out(E, Slot, Format('A share or an average of too few (acc: %d shots, winrate: %d matches) is "-", listed last.',
      [Ceil(SampleNeed(E, SAMPLE_SHOTS)), Ceil(SampleNeed(E, SAMPLE_GAMES))]), CLR_HINT);
end;

procedure ListTopBy(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
const
  PER_PAGE = 15;
  { one metric: place 5, nick, tier, the metric, points 9, rating 9, K/D 8 and kills - 90 of LINE_W }
  NICK_W = 24;
  TIER_W = 16;
  METRIC_W = 14;
var
  Tokens, Heads, Needed: TStringArray;
  Asked: TMetricAsk;
  Ids, Rows: TIntArray;
  Widths: array[0..4] of LongInt;
  Needs: array[0..4] of Double;
  Short: array[0..4] of Boolean;
  k, f, n, Pages, First, Last, NameW, Me, Idx, j: LongInt;
  Title, Line, What: AnsiString;
  P: PPlayerProfile;
  Tmp: TPlayerProfile;
  Entries: TRankEntryArray;
  ShowTier, ShowPoints, ShowRating, ShowKD, ShowKills, Climb, ShowCPts, ShowCMaps, ShowCRecs: Boolean;
  A: TClimbAccount;
  { the ids of the climb metrics, looked up once a list (not twice an account and metric), and which of the metrics
    asked for are of Climb }
  ClimbPtsId, ClimbTimeId: LongInt;
  IsClimb: array[0..4] of Boolean;

  { the metrics of Climb (climbpoints .. climbtime, zs_cmd_metrics.inc) }
  function IsClimbMetric(Id: LongInt): Boolean;
  begin
    Result := (Id >= ClimbPtsId) and (Id <= ClimbTimeId);
  end;

  { the value a climb list sorts by: the points to a millionth, as the climb rankings compare them }
  function ClimbSortValue(Id: LongInt; const Pr: TPlayerProfile): Double;
  begin
    Result := PlayerMetricValue(E, Pr, Id);
    if Id = ClimbPtsId then
      Result := ClimbPointsKey(Result);
  end;

  { the cell of a metric: "-" for an account below its need (Short says the page has one) }
  function Cell(f: LongInt): AnsiString;
  begin
    if PlayerMetricShort(E, P^, Ids[f], Needs[f]) then
    begin
      Short[f] := True;
      Result := '-';
    end
    else
      Result := PlayerMetricText(E, Ids[f], PlayerMetricValue(E, P^, Ids[f]));
  end;

begin
  ClimbPtsId := PlayerMetricId('climbpoints');
  ClimbTimeId := PlayerMetricId('climbtime');
  Tokens := MetricTokens(Query, Page);
  Asked := Default(TMetricAsk);
  for k := 0 to High(Tokens) do
    TakeMetric(Asked, Tokens[k], PlayerMetricId(Tokens[k]));
  Ids := Asked.Ids;
  if Length(Ids) = 0 then
  begin
    Out(E, Slot, 'No valid metric given.', CLR_BAD);
    MetricNotes(E, Slot, Asked);
    TopByHelp(E, Slot);
    Exit;
  end;
  for f := 0 to High(Ids) do
    IsClimb[f] := IsClimbMetric(Ids[f]);
  { without Climb every climb metric is 0 - no list of zeros }
  for f := 0 to High(Ids) do
    if IsClimb[f] and not E.ClimbOn then
    begin
      Out(E, Slot, 'Climb metrics exist on a climb server only.', CLR_WARN);
      Exit;
    end;
  Climb := IsClimb[0];
  if not Climb and ClimbsOnly(E) then
  begin
    { what an account has there without a fight is listed as the metrics of Climb are }
    Climb := (Ids[0] = PlayerMetricId('achievements')) or (Ids[0] = PlayerMetricId('badges')) or
      (Ids[0] = PlayerMetricId('spec'));
    if not Climb then
    begin
      Out(E, Slot, 'This server counts climbing: !topby climbpoints, !climbtop.', CLR_HINT);
      Exit;
    end;
  end;

  { a share or an average of too few: "-", after every account ranked by it }
  for f := 0 to High(Ids) do
  begin
    Needs[f] := SampleNeed(E, PlayerMetricNeed(Ids[f], What));
    Short[f] := False;
  end;

  { the accounts of this server, and with SharedRankings of every server }
  Entries := RankingEntries(E);
  n := Length(Entries);
  { a list by a climb metric holds the climbers who have it, as !climbtop holds those with points - no rows of 0 }
  if Climb and (n > 0) then
  begin
    j := 0;
    for k := 0 to n - 1 do
    begin
      P := RankingView(E, Entries[k], Tmp);
      if (P <> nil) and (ClimbSortValue(Ids[0], P^) > 0) then
      begin
        Entries[j] := Entries[k];
        Inc(j);
      end;
    end;
    SetLength(Entries, j);
    n := j;
    if n = 0 then
    begin
      Out(E, Slot, BoolToStr(IsClimb[0], 'Nobody has climbed yet.', 'Nobody has any yet.'), CLR_HEADER);
      Exit;
    end;
  end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players yet.', CLR_HEADER);
    Exit;
  end;
  PrepareSort(n, Length(Ids));
  for k := 0 to n - 1 do
  begin
    P := RankingView(E, Entries[k], Tmp);
    for f := 0 to High(Ids) do
      if P = nil then
        SortKeys[k * SortCols + f] := -MaxDouble
      else if PlayerMetricShort(E, P^, Ids[f], Needs[f]) then
        SortKeys[k * SortCols + f] := -MaxDouble
      else if IsClimb[f] then
        SortKeys[k * SortCols + f] := SortValue(ClimbSortValue(Ids[f], P^), PlayerMetricAsc(Ids[f]))
      else
        SortKeys[k * SortCols + f] := SortValue(PlayerMetricValue(E, P^, Ids[f]), PlayerMetricAsc(Ids[f]));
    { a tie of a climb list goes by the climb records, then the lower account number - the order of the climb rankings
      - not by the points of combat }
    if Climb and (P <> nil) then
      SortTie[k] := E.ClimbAccountOf(P^.ID).Records * 1.0e9 - P^.ID
    else
      SortTie[k] := Entries[k].Points;
  end;
  Pages := PageCount(n, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Last := Min(n - 1, First + PER_PAGE - 1);
  Rows := BestRows(n, Last + 1);
  Me := ViewerIndex(E, Slot);
  Heads := nil;
  SetLength(Heads, Length(Ids));
  for f := 0 to High(Ids) do
    Heads[f] := PlayerMetricHeader(Ids[f]);
  Title := Format('%s [Page %d/%d]', [AllServers(E), Page, Pages]);
  Header(E, Slot, 'Top by ' + MetricTitle(Heads, LINE_W - 4 - Length('Top by ' + Title)) + Title, LINE_W);
  if Length(Ids) = 1 then
  begin
    { the fixed columns leave out whatever the list is already sorted by }
    ShowTier := Ids[0] <> PlayerMetricId('tier');
    ShowPoints := Ids[0] <> PlayerMetricId('points');
    ShowRating := Ids[0] <> PlayerMetricId('rating');
    ShowKD := Ids[0] <> PlayerMetricId('kdr');
    ShowKills := Ids[0] <> PlayerMetricId('kills');
    { next to a climb metric the columns of !climbtop, not those of combat }
    ShowCPts := Climb and (Ids[0] <> ClimbPtsId);
    ShowCMaps := Climb and (Ids[0] <> PlayerMetricId('climbmaps'));
    ShowCRecs := Climb and (Ids[0] <> PlayerMetricId('climbrecords'));
    if Climb then
    begin
      ShowTier := False;
      ShowPoints := False;
      ShowRating := False;
      ShowKD := False;
      ShowKills := False;
    end;
    Line := PadR('#', 5) + PadR('Nick', NICK_W);
    if ShowTier then
      Line := Line + PadR('Tier', TIER_W);
    Line := Line + PadR(PlayerMetricHeader(Ids[0]), METRIC_W);
    if ShowPoints then
      Line := Line + PadR('Points', 9);
    if ShowRating then
      Line := Line + PadR('Rating', 9);
    if ShowKD then
      Line := Line + PadR('K/D', 8);
    if ShowKills then
      Line := Line + 'Kills';
    if ShowCPts then
      Line := Line + PadR('ClimbPts', 10);
    if ShowCMaps then
      Line := Line + PadR('Maps', 8);
    if ShowCRecs then
      Line := Line + 'Records';
    Out(E, Slot, TrimRight(Line), CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for k := First to Last do
    begin
      Idx := Entries[Rows[k]].Idx;
      P := RankingView(E, Entries[Rows[k]], Tmp);
      if P = nil then
        Continue;
      Line := PadR(IntToStr(k + 1), 5) + PadR(Copy(P^.ActiveName, 1, NICK_W - 1), NICK_W);
      { the tier of the lists, as in !top (and as the metric tier sorts) }
      if ShowTier then
        Line := Line + PadR(Copy(EntryTier(E, Idx), 1, TIER_W - 1), TIER_W);
      Line := Line + PadR(Copy(Cell(0), 1, METRIC_W - 1), METRIC_W);
      if ShowPoints then
        Line := Line + PadR(Num(P^.Points), 9);
      if ShowRating then
        Line := Line + PadR(FloatStr(PerfRating(E, P^), 1), 9);
      if ShowKD then
        Line := Line + PadR(KD(P^.Kills, P^.Deaths), 8);
      if ShowKills then
        Line := Line + Num(P^.Kills);
      if Climb then
      begin
        A := E.ClimbAccountOf(P^.ID);
        if ShowCPts then
          Line := Line + PadR(FloatStr(A.Pure, 1), 10);
        if ShowCMaps then
          Line := Line + PadR(Num(A.Maps), 8);
        if ShowCRecs then
          Line := Line + Num(A.Records);
      end;
      Out(E, Slot, TrimRight(Line), RowColor(k + 1, (Idx >= 0) and (Idx = Me)));
    end;
  end
  else
  begin
    ColumnWidths(Length(Ids), NameW, Widths);
    Line := PadR('#', 5) + PadR('Nick', NameW);
    for f := 0 to High(Ids) do
      Line := Line + PadR(PlayerMetricHeader(Ids[f]), Widths[f]);
    Out(E, Slot, TrimRight(Line), CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for k := First to Last do
    begin
      Idx := Entries[Rows[k]].Idx;
      P := RankingView(E, Entries[Rows[k]], Tmp);
      if P = nil then
        Continue;
      Line := PadR(IntToStr(k + 1), 5) + PadR(Copy(P^.ActiveName, 1, NameW - 1), NameW);
      for f := 0 to High(Ids) do
        Line := Line + PadR(Copy(Cell(f), 1, Widths[f] - 1), Widths[f]);
      Out(E, Slot, TrimRight(Line), RowColor(k + 1, (Idx >= 0) and (Idx = Me)));
    end;
  end;
  Needed := nil;
  for f := 0 to High(Ids) do
    if Short[f] then
    begin
      PlayerMetricNeed(Ids[f], What);
      PushNeed(Needed, NeedItem(PlayerMetricHeader(Ids[f]), What, Max(1, Needs[f])));
    end;
  NeedNote(E, Slot, Needed);
  MetricNotes(E, Slot, Asked);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPBY, Asked.Words, Page, Pages);
end;

{ ---------------- skill ratings, seasons, periods ---------------- }

procedure ListTopSkill(E: TZSEngine; Slot, Page: LongInt);
const
  { place, nick, skill, games, points, K/D, kills: 80 of LINE_W }
  C: array[0..6] of LongInt = (5, 27, 11, 9, 10, 9, 9);
var
  F, L, Count, PerPage, Pages, First, r, Idx, Me, Games, Decimals: LongInt;
  P: PPlayerProfile;
begin
  { no fights are rated there }
  if ClimbRanking(E) then
  begin
    Out(E, Slot, 'No skill ranking on a climb server: !climbtop lists the climbers.', CLR_HINT);
    Exit;
  end;
  if E.RatingSystem = RS_ELO then
  begin
    Out(E, Slot, Format('The ranking uses points (RankingSystem = elo); this is the MMR list of %s modes.',
      [FamilyName(E.CurrentFamily)]), CLR_HINT);
    ListTopBy(E, Slot, 'mmr', Page);
    Exit;
  end;
  F := E.CurrentFamily;
  L := RANK_RATING_FFA + F;
  Count := E.DB.Ranks[L].Count;
  if Count = 0 then
  begin
    Out(E, Slot, Format('No rated %s matches yet.', [FamilyName(F)]), CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage + 1;
  Me := ViewerIndex(E, Slot);
  Header(E, Slot, Format('Top %s %s [Page %d/%d] (Total: %d)', [SkillSystemName(E), FamilyName(F), Page, Pages, Count]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Skill', 'Games', 'Points', 'K/D', 'Kills'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for r := First to Min(Count, First + PerPage - 1) do
  begin
    Idx := E.DB.Ranks[L].At(r);
    if not E.DB.Valid(Idx) then
      Continue;
    P := E.DB.Profiles[Idx];
    Decimals := 0;
    case E.RatingSystem of
      RS_GLICKO2: Games := P^.Glicko[F].Games;
      RS_MMR: Games := P^.Mmr[F].Games;
      else
        begin
          Games := P^.OpenSkill[F].Games;
          Decimals := 1;
        end;
    end;
    Row(E, Slot, [IntToStr(r), Copy(P^.ActiveName, 1, C[1] - 1), FloatStr(SkillValue(E, P^, F), Decimals), Num(Games),
      Num(P^.Points), KD(P^.Kills, P^.Deaths), Num(P^.Kills)], C, RowColor(r, Idx = Me));
  end;
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPSKILL, '', Page, Pages);
end;

const
  CLIMB_BOARD_COLS: array[0..3] of LongInt = (8, 36, 18, 18);

{ the rows of a climb board (a season, a day, a week, a month): its order is ClimbBoardOf's; the viewer's row marked }
procedure ClimbBoardRows(E: TZSEngine; Slot: LongInt; const Entries: TClimbSeasonEntries; First, Last: LongInt);
var
  I, Me, MeId: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  if E.DB.Valid(Me) then
    MeId := E.DB.Profiles[Me]^.ID
  else
    MeId := 0;
  Row(E, Slot, ['#', 'Nick', 'Climb points', 'Map / mode results'], CLIMB_BOARD_COLS, CLR_SUBHEADER);
  for I := First to Last do
    Row(E, Slot, [IntToStr(I + 1), Entries[I].Name, FloatStr(Entries[I].Points, 1), IntToStr(Entries[I].Results)],
      CLIMB_BOARD_COLS, RowColor(I + 1, (MeId <> 0) and (Entries[I].Id = MeId)));
end;

{ the points as every other climb list writes them (FloatStr: a dot whatever the locale), a
  number that is no season said so, the pages and the own row as on the other lists }
procedure ListClimbSeason(E: TZSEngine; Slot, Id, Page: LongInt);
var Entries: TClimbSeasonEntries; I, Per, First, Pages: LongInt; Found: Boolean;
begin
  Entries := nil;
  if (Id=0) or (Id=E.DB.Server.SeasonId) then begin
    Id:=E.DB.Server.SeasonId; Entries:=E.ClimbSeasonBoard;
  end else begin
    Found := False;
    for I:=0 to High(E.DB.Seasons) do if E.DB.Seasons[I].Id=Id then begin Entries:=E.DB.Seasons[I].Climb; Found:=True; end;
    if not Found then begin Out(E,Slot,Format('No season %d: !seasons lists them.',[Id]),CLR_BAD); Exit end;
  end;
  if Id<=0 then begin Out(E,Slot,'No season is running.',CLR_HINT); Exit end;
  Per:=Max(5,E.Cfg.TopDisplayLinesCount); Pages:=PageCount(Length(Entries),Per);
  Page:=EnsureRange(Page,1,Pages); First:=(Page-1)*Per;
  Header(E,Slot,Format('Climb season %d [Page %d/%d]',[Id,Page,Pages]),LINE_W);
  if Length(Entries)=0 then Out(E,Slot,'No ranked climb times in this season.',CLR_HINT)
  else ClimbBoardRows(E,Slot,Entries,First,Min(High(Entries),First+Per-1));
  PageHint(E,Slot,Page,Pages,'players');
  Remember(E,Slot,QK_TOPSEASON,IntToStr(Id),Page,Pages);
end;

procedure SayNoClimbRuns(E: TZSEngine; Slot: LongInt; const Title: AnsiString);
begin
  Out(E, Slot, Format('No approved climb run %s yet: !mapday has the best times of the day, !recent the last bests.',
    [LowerCase(Title)]), CLR_HEADER);
end;

{ !topday, !topweek and !topmonth on a climb server that does not count combat (its periods
  hold no fights): the climbers of the day, the week (from Monday) or the month - the points of their approved runs
  since its start on the maps that give points, counted as a season's }
procedure ListClimbPeriod(E: TZSEngine; Slot: LongInt; const Which, Title: AnsiString; Since: TDateTime; Page: LongInt);
var
  Entries: TClimbSeasonEntries;
  Per, First, Pages: LongInt;
begin
  Entries := E.ClimbBoardSince(Since);
  if Length(Entries) = 0 then
  begin
    SayNoClimbRuns(E, Slot, Title);
    Exit;
  end;
  Per := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Length(Entries), Per);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * Per;
  Header(E, Slot, Format('Top Climbers %s [Page %d/%d] (%d players)', [Title, Page, Pages, Length(Entries)]), LINE_W);
  ClimbBoardRows(E, Slot, Entries, First, Min(High(Entries), First + Per - 1));
  Out(E, Slot, 'The points of the approved runs of the ' + Which + ', counted as !topseason counts a season.', CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPPERIOD, Which, Page, Pages);
end;

procedure SayNoSeason(E: TZSEngine; Slot: LongInt);
begin
  Out(E, Slot, 'No archived season with that number.', CLR_BAD);
  if Length(E.DB.Seasons) > 0 then
    Out(E, Slot, Format('Archived seasons: %d-%d', [E.DB.Seasons[0].Id, E.DB.Seasons[High(E.DB.Seasons)].Id]), CLR_HINT);
end;

procedure ListTopSeason(E: TZSEngine; Slot: LongInt; const Arg: AnsiString; Page: LongInt);
const
  { place, nick, season points, points, K/D, caps, wins, time: 90 of LINE_W }
  C: array[0..7] of LongInt = (5, 27, 10, 10, 9, 9, 9, 11);
var
  Id, k, S, Count, PerPage, Pages, First, r, Idx, Me, MeId: LongInt;
  P: PPlayerProfile;
  SE: ^TSeasonEntry;
  Category: AnsiString;
begin
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Id := StrToIntDef(Trim(Arg), 0);
  { a number below 0 is no season; the number of the running season is that season,
    as !seasons lists it ("1*") }
  if Id < 0 then
  begin
    Out(E, Slot, 'Usage: !topseason [season id]   (!seasons lists them)', CLR_WARN);
    Exit;
  end;
  if E.ClimbOn then begin ListClimbSeason(E,Slot,Id,Page); Exit end;
  if Id = E.DB.Server.SeasonId then
    Id := 0;
  if Id > 0 then
  begin
    S := -1;
    for k := 0 to High(E.DB.Seasons) do
      if E.DB.Seasons[k].Id = Id then
        S := k;
    if S < 0 then
    begin
      SayNoSeason(E, Slot);
      Exit;
    end;
    Count := Length(E.DB.Seasons[S].Entries);
    Pages := PageCount(Count, PerPage);
    Page := EnsureRange(Page, 1, Pages);
    First := (Page - 1) * PerPage;
    { the entries of an archived season keep the account number: the viewer's own row is marked }
    Me := ViewerIndex(E, Slot);
    if E.DB.Valid(Me) then
      MeId := E.DB.Profiles[Me]^.ID
    else
      MeId := 0;
    Header(E, Slot, Format('Season %d  %s - %s [Page %d/%d]', [Id, FormatDateTime('yyyy-mm-dd', E.DB.Seasons[S].StartDate),
      FormatDateTime('yyyy-mm-dd', E.DB.Seasons[S].EndDate), Page, Pages]), LINE_W);
    if Count = 0 then
      Out(E, Slot, 'Nobody played in this season.', CLR_HINT)
    else
    begin
      Row(E, Slot, ['#', 'Nick', 'Season', 'Points', 'K/D', 'Caps', 'Wins', 'Time'], C, CLR_SUBHEADER);
      Rule(E, Slot, LINE_W);
    end;
    for k := First to Min(Count - 1, First + PerPage - 1) do
    begin
      SE := @E.DB.Seasons[S].Entries[k];
      Row(E, Slot, [IntToStr(SE^.Place), Copy(SE^.Name, 1, C[1] - 1), Signed(SE^.SeasonPoints), Num(SE^.Points),
        KD(SE^.Kills, SE^.Deaths), Num(SE^.Caps), Num(SE^.Wins), FormatDurationShort(SE^.TimePlayed)], C,
        RowColor(SE^.Place, (MeId <> 0) and (SE^.ProfileId = MeId)));
    end;
    PageHint(E, Slot, Page, Pages, 'players');
    Remember(E, Slot, QK_TOPSEASON, IntToStr(Id), Page, Pages);
    Exit;
  end;

  if E.DB.Server.SeasonId <= 0 then
  begin
    Out(E, Slot, 'No season is running on this server.', CLR_WARN);
    Exit;
  end;
  Count := E.DB.Ranks[RANK_SEASON].Count;
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage + 1;
  Me := ViewerIndex(E, Slot);
  Header(E, Slot, Format('Season %d - ends %s [Page %d/%d]', [E.DB.Server.SeasonId, FormatDateTime('yyyy-mm-dd', E.DB.Server.SeasonEnd),
    Page, Pages]), LINE_W);
  if Count = 0 then
    Out(E, Slot, 'Nobody has played in this season yet.', CLR_HINT)
  else
  begin
    Category := BoolToStr(CaptureStyle(E.Match.GameStyle), 'Caps', 'Kills');
    Row(E, Slot, ['#', 'Nick', 'Season', 'Points', 'K/D', Category, 'Wins', 'Time'], C, CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for r := First to Min(Count, First + PerPage - 1) do
    begin
      Idx := E.DB.Ranks[RANK_SEASON].At(r);
      if not E.DB.Valid(Idx) then
        Continue;
      P := E.DB.Profiles[Idx];
      if CaptureStyle(E.Match.GameStyle) then Category := Num(P^.SeasonCaps)
      else Category := Num(P^.SeasonKills);
      Row(E, Slot, [IntToStr(r), Copy(P^.ActiveName, 1, C[1] - 1), Signed(P^.SeasonPoints), Num(P^.Points),
        KD(P^.SeasonKills, P^.SeasonDeaths), Category, Num(P^.SeasonWins), FormatDurationShort(P^.SeasonTime)], C,
        RowColor(r, Idx = Me));
    end;
  end;
  if Length(E.DB.Seasons) > 0 then
    Out(E, Slot, Format('Past seasons: !topseason <%d-%d>', [E.DB.Seasons[0].Id, E.DB.Seasons[High(E.DB.Seasons)].Id]), CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPSEASON, '', Page, Pages);
end;

{ every season, newest first, so the number for !topseason can be looked up, with the podium: the
  final one of an archived season, the current standings of the running one }
procedure ListSeasons(E: TZSEngine; Slot, Page: LongInt);
const
  PER_PAGE = 10;
  { id, from, to and the three places: 96 of LINE_W }
  C: array[0..5] of LongInt = (6, 12, 12, 22, 22, 22);
var
  Count, Pages, First, Shown, k, Pos, Place, Idx: LongInt;
  Podium: array[1..3] of AnsiString;
  Live: TClimbSeasonEntries;

  procedure SeasonLine(const Id: AnsiString; StartT, EndT: Double; Color: LongInt);
  begin
    Row(E, Slot, [Id, DateText(StartT, 'yyyy-mm-dd'), DateText(EndT, 'yyyy-mm-dd'), Copy(Podium[1], 1, C[3] - 1),
      Copy(Podium[2], 1, C[4] - 1), Copy(Podium[3], 1, C[5] - 1)], C, Color);
  end;

begin
  Count := Length(E.DB.Seasons);
  if E.DB.Server.SeasonId > 0 then
    Inc(Count);
  if Count = 0 then
  begin
    Out(E, Slot, 'No seasons yet ([Seasons] Enabled starts them).', CLR_WARN);
    Exit;
  end;
  Pages := PageCount(Count, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Header(E, Slot, Format('Seasons [Page %d/%d]', [Page, Pages]), LINE_W);
  Row(E, Slot, ['ID', 'From', 'To', '1st place', '2nd place', '3rd place'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Pos := 0;
  Shown := 0;
  if E.DB.Server.SeasonId > 0 then
  begin
    if (Pos >= First) and (Shown < PER_PAGE) then
    begin
      { a climb server's podium is the one of its climb season (!topseason shows it in detail) }
      if E.ClimbOn then
        Live := E.ClimbSeasonBoard;
      for Place := 1 to 3 do
      begin
        Podium[Place] := '-';
        if E.ClimbOn then
        begin
          if Place <= Length(Live) then
            Podium[Place] := Live[Place - 1].Name;
        end
        else if Place <= E.DB.Ranks[RANK_SEASON].Count then
        begin
          Idx := E.DB.Ranks[RANK_SEASON].At(Place);
          if E.DB.Valid(Idx) then
            Podium[Place] := E.DB.Profiles[Idx]^.ActiveName;
        end;
      end;
      SeasonLine(IntToStr(E.DB.Server.SeasonId) + '*', E.DB.Server.SeasonStart, E.DB.Server.SeasonEnd, CLR_YOU);
      Inc(Shown);
    end;
    Inc(Pos);
  end;
  for k := High(E.DB.Seasons) downto 0 do
  begin
    if (Pos >= First) and (Shown < PER_PAGE) then
    begin
      for Place := 1 to 3 do
        if E.ClimbOn and (Length(E.DB.Seasons[k].Climb) > 0) then
        begin
          { the climb board the season kept, as !topseason <ID> shows it (a season from before the
            climb keeps its combat podium) }
          if Place <= Length(E.DB.Seasons[k].Climb) then
            Podium[Place] := E.DB.Seasons[k].Climb[Place - 1].Name
          else
            Podium[Place] := '-';
        end
        else if Place <= Length(E.DB.Seasons[k].Entries) then
          Podium[Place] := E.DB.Seasons[k].Entries[Place - 1].Name
        else
          Podium[Place] := '-';
      SeasonLine(IntToStr(E.DB.Seasons[k].Id), E.DB.Seasons[k].StartDate, E.DB.Seasons[k].EndDate, RowColor(Pos + 1, False));
      Inc(Shown);
    end;
    Inc(Pos);
  end;
  Out(E, Slot, '* = running now, current standings.  One season in detail: !topseason <ID>', CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'seasons');
  Remember(E, Slot, QK_SEASONS, '', Page, Pages);
end;

{$I zs_cmd_periods.inc}

{ ---------------- search ---------------- }

function AliasMatch(const Arr: TOtherDataArray; const Low: AnsiString; PrefixOnly: Boolean): Boolean;
var
  k, p: LongInt;
begin
  for k := 0 to High(Arr) do
  begin
    p := Pos(Low, LowerCase(OtherDataToString(Arr[k])));
    if (p = 1) or ((p > 1) and not PrefixOnly) then
      Exit(True);
  end;
  Result := False;
end;

{ Public: current names only. Admin: also former names, #id, the last IP (prefix), HWID and
  SteamID. The closest kind of match comes first (NameMatchRank): the whole name, then its
  beginning, the beginning of a word, any part; within a kind the one seen last first. One letter
  is enough - a nick can be one letter long. }
procedure ListSearch(E: TZSEngine; Slot: LongInt; const Phrase: AnsiString; Page: LongInt; AdminView: Boolean);
const
  PER_PAGE = 10;
  { what an admin finds by something other than the current name comes after every name }
  OTHER_MATCH = 5000;
  { place, nick, points, rank, last seen: 78 of LINE_W }
  CP: array[0..4] of LongInt = (5, 32, 12, 11, 18);
  { place, account, nick, points, rank, found by, last seen: 97 of LINE_W }
  CA: array[0..6] of LongInt = (5, 9, 29, 11, 10, 15, 18);
var
  Low, How, Shown, PtsHead, RankHead: AnsiString;
  Found, Rows, Rank: TIntArray;
  Why: TStringArray;
  k, n, Pages, First, Last, Idx, Me, R: LongInt;
  P: PPlayerProfile;
  { the accounts of the page and their places on !climbtop }
  PageIds, PagePlaces: array[0..PER_PAGE - 1] of LongInt;
  Place: AnsiString;
begin
  Low := LowerCase(Trim(Phrase));
  if Low = '' then
  begin
    Out(E, Slot, 'Type a name or a part of it to search.', CLR_WARN);
    Exit;
  end;
  SetLength(Found, E.DB.ProfileCount);
  SetLength(Why, E.DB.ProfileCount);
  SetLength(Rank, E.DB.ProfileCount);
  n := 0;
  for k := 0 to E.DB.ProfileCount - 1 do
  begin
    if not E.DB.Valid(k) then
      Continue;
    P := E.DB.Profiles[k];
    How := '';
    R := NameMatchRank(P^.ActiveName, Low);
    if R >= 0 then
      How := 'name'
    else if AdminView then
    begin
      if (Low[1] = '#') and (StrToIntDef(Copy(Low, 2, MaxInt), -1) = P^.ID) then
        How := 'id'
      else if AliasMatch(P^.OtherNames, Low, False) then
        How := 'old name'
      else if StartsLower(P^.ActiveIP, Low) then
        How := 'last IP'
      else if ContainsLower(P^.ActiveHWID, Low) then
        How := 'HWID'
      else if ContainsLower(P^.ActiveSteam, Low) then
        How := 'SteamID';
    end;
    if How <> '' then
    begin
      Found[n] := k;
      Why[n] := How;
      if R >= 0 then
        Rank[n] := R
      else
        Rank[n] := OTHER_MATCH;
      Inc(n);
    end;
  end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players found matching: ' + Clip(Phrase, LINE_W - 27), CLR_BAD);
    Exit;
  end;
  PrepareSort(n, 1);
  for k := 0 to n - 1 do
  begin
    SortKeys[k] := -(Rank[k] div 1000);
    SortTie[k] := E.DB.Profiles[Found[k]]^.LastPlayedTime;
  end;
  Pages := PageCount(n, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Rows := BestRows(n, Min(n, First + PER_PAGE));
  Me := ViewerIndex(E, Slot);
  { a long text would push the title out of the frame }
  Shown := Copy(Trim(Phrase), 1, 40);
  { on a climb server that does not count combat the climb points (PURE) and the place on
    !climbtop }
  if ClimbRanking(E) then
  begin
    PtsHead := 'ClimbPts';
    RankHead := 'Place';
  end
  else
  begin
    PtsHead := 'Points';
    RankHead := 'Rank';
  end;
  if AdminView then
  begin
    Header(E, Slot, Format('Admin Search: "%s" (%d matches) [Page %d/%d]', [Shown, n, Page, Pages]), LINE_W);
    Row(E, Slot, ['#', 'ID', 'Nick', PtsHead, RankHead, 'Found by', 'Last seen'], CA, CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
  end
  else
  begin
    Header(E, Slot, Format('Search: "%s" (%d matches) [Page %d/%d]', [Shown, n, Page, Pages]), LINE_W);
    Row(E, Slot, ['#', 'Nick', PtsHead, RankHead, 'Last seen'], CP, CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
  end;
  Last := Min(n - 1, First + PER_PAGE - 1);
  { the places of the page on !climbtop from one pass over the accounts, not one a row }
  if ClimbRanking(E) then
  begin
    for k := First to Last do
      PageIds[k - First] := E.DB.Profiles[Found[Rows[k]]]^.ID;
    ClimbPlaces(E, PageIds, Last - First + 1, PagePlaces);
  end;
  for k := First to Last do
  begin
    Idx := Found[Rows[k]];
    P := E.DB.Profiles[Idx];
    if not ClimbRanking(E) then
      Place := ListPlaceText(E, Idx)
    else if PagePlaces[k - First] > 0 then
      Place := IntToStr(PagePlaces[k - First])
    else
      Place := '-';
    { the points of the ranking whose place is shown next to them }
    if AdminView then
      Row(E, Slot, [IntToStr(k + 1), IntToStr(P^.ID), Copy(P^.ActiveName, 1, CA[2] - 1), ListPointsText(E, Idx),
        Place, Why[Rows[k]], DateText(P^.LastPlayedTime, 'dd.mm.yyyy hh:nn')], CA, RowColor(0, Idx = Me))
    else
      Row(E, Slot, [IntToStr(k + 1), Copy(P^.ActiveName, 1, CP[1] - 1), ListPointsText(E, Idx), Place,
        DateText(P^.LastPlayedTime, 'dd.mm.yyyy hh:nn')], CP, RowColor(0, Idx = Me));
  end;
  PageHint(E, Slot, Page, Pages, 'matches');
  if AdminView then
    Remember(E, Slot, QK_SEARCH_ADMIN, Phrase, Page, Pages)
  else
    Remember(E, Slot, QK_SEARCH, Phrase, Page, Pages);
end;
