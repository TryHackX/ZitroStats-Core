{ zs_commands: [Climb] - the rankings, the lists of maps, the newest and the waiting runs, one run, coop runs }

{ accounts in the order of the climb rankings (ClimbBefore: the points to a millionth, the records
  of the mode, the account number - the order of the website, so every list and place agrees; a shell sort: no
  quadratic time on many accounts, and the order is total, so it does not matter that it is not stable) }
procedure ClimbSortByPoints(var Ids: TIntArray; var Pts: array of Double; var Recs: TIntArray; n: LongInt);
var
  Keys: array of Int64;
  Tag: TIntArray;
  Old: array of Double;
  i: LongInt;
begin
  { each key once (ClimbSortAccounts), not at every comparison; the points follow their accounts }
  Keys := nil;
  Tag := nil;
  Old := nil;
  SetLength(Keys, n);
  SetLength(Tag, n);
  SetLength(Old, n);
  for i := 0 to n - 1 do
  begin
    Keys[i] := ClimbPointsKey(Pts[i]);
    Tag[i] := i;
    Old[i] := Pts[i];
  end;
  ClimbSortAccounts(Keys, Recs, Ids, Tag, n);
  for i := 0 to n - 1 do
    Pts[i] := Old[Tag[i]];
end;

{ the players by the points of their climb times }
type TClimbScores = array of Double;

function ClimbRankOrder(E: TZSEngine; Mode: LongInt; out Ids: TIntArray; out Pts: TClimbScores): LongInt;
var
  n, k, R: LongInt;
  Recs: TIntArray;
  V: Double;
begin
  n := 0;
  Ids := nil;
  Pts := nil;
  Recs := nil;
  SetLength(Ids, E.DB.ProfileCount);
  SetLength(Pts, E.DB.ProfileCount);
  SetLength(Recs, E.DB.ProfileCount);
  for k := 0 to E.DB.ProfileCount - 1 do
    if E.DB.Valid(k) then
    begin
      E.ClimbScore(E.DB.Profiles[k]^.ID, Mode, V, R);
      { the accounts ClimbAccountRank places (points to a millionth above 0) }
      if ClimbPointsKey(V) <= 0 then
        Continue;
      Pts[n] := V;
      Ids[n] := E.DB.Profiles[k]^.ID;
      Recs[n] := R;
      Inc(n);
    end;
  ClimbSortByPoints(Ids, Pts, Recs, n);
  Result := n;
end;

function ProfileIndexAtRank(E: TZSEngine; Slot: LongInt; const Arg: AnsiString): LongInt;
var
  Ids: TIntArray;
  Points: TClimbScores;
  Place, Count: LongInt;
begin
  if not E.ClimbOn then Exit(IndexAtRank(E, Arg));
  if Arg = '' then Place := 1 else Place := StrToIntDef(Arg, 0);
  if Place < 1 then
  begin
    RankRefusal := 'Use a position on !climbtop, e.g. !statsi 3.';
    Exit(-1);
  end;
  if not HeavyAllowed(E, Slot, CallerAdmin) then
  begin
    FindRefused := True;
    Exit(-1);
  end;
  Count := ClimbRankOrder(E, CLIMB_PURE, Ids, Points);
  if Place > Count then
  begin
    RankRefusal := RankSizeText('PURE climb ranking', Count);
    Exit(-1);
  end;
  Result := E.DB.IndexOfId(Ids[Place - 1]);
end;

{ Mark: a place to show - its page when Page is 0 - and to mark with <*>; a place past the end is the last }
procedure ClimbRankList(E: TZSEngine; Slot, Mode, Page: LongInt; Mark: LongInt = 0);
var
  Ids: TIntArray;
  Pts: TClimbScores;
  n, k, PerPage, Pages, First, Viewer, Color, Id: LongInt;
  A: TClimbAccount;
  T: Double;
  Suffix: AnsiString;
begin
  n := ClimbRankOrder(E, Mode, Ids, Pts);
  if n = 0 then
  begin
    { the mode that has none, when it is not PURE }
    if Mode = CLIMB_PURE then
      Out(E, Slot, 'Nobody has climb points yet.', CLR_HEADER)
    else
      Out(E, Slot, Format('Nobody has %s points yet.', [ClimbModeTitle(Mode)]), CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  if Mark > 0 then
  begin
    Mark := Min(Mark, n);
    if Page <= 0 then
      Page := (Mark - 1) div PerPage + 1;
  end;
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Viewer := ClimbViewerId(E, Slot);
  Header(E, Slot, Format('Climb Ranking - %s [Page %d/%d] (%d players)', [ClimbModeTitle(Mode), Page, Pages, n]), LINE_W);
  if Mode = CLIMB_PURE then
    Row(E, Slot, ['#', 'Player', 'Points', 'Maps', 'Records', 'Top 3'], CLIMB_RANK_COLS, CLR_SUBHEADER)
  else
    Row(E, Slot, ['#', 'Player', 'Points', '', '', ''], CLIMB_RANK_COLS, CLR_SUBHEADER);
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    Id := Ids[k];
    A := E.ClimbAccountOf(Id);
    T := Pts[k];
    Suffix := '';
    if Id = Viewer then
      Color := CLR_YOU
    else if k + 1 = Mark then
    begin
      { the place asked for, marked as !topi marks it on the ranking of other servers (the own row has its colour) }
      Color := CLR_SUBHEADER;
      Suffix := ' <*>';
    end
    else if k = 0 then
      Color := CLR_TOP1
    else if k = 1 then
      Color := CLR_TOP2
    else if k = 2 then
      Color := CLR_TOP3
    else
      Color := CLR_OTHER_ROW;
    if Mode = CLIMB_PURE then
      Row(E, Slot, [IntToStr(k + 1), Clip(E.ClimbAccountName(Id), 24), FloatStr(T, 1), Num(A.Maps), Num(A.Records),
        Num(A.Top3) + Suffix], CLIMB_RANK_COLS, Color)
    else
      Row(E, Slot, [IntToStr(k + 1), Clip(E.ClimbAccountName(Id), 24), FloatStr(T, 1), '', '', Suffix], CLIMB_RANK_COLS, Color);
  end;
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_CLIMBRANK, IntToStr(Mode), Page, Pages);
end;

{ the page of the climb ranking of a mode with the place of a profile, marked - the place as the list counts it (the
  order of ClimbAccountRank and of the website: the points, the records, the account number); Missing when it has none }
procedure ClimbRankAround(E: TZSEngine; Slot, Mode, Index: LongInt; const Missing: AnsiString);
var
  Ids: TIntArray;
  Pts: TClimbScores;
  k: LongInt;
begin
  for k := 1 to ClimbRankOrder(E, Mode, Ids, Pts) do
    if Ids[k - 1] = E.DB.Profiles[Index]^.ID then
    begin
      ClimbRankList(E, Slot, Mode, 0, k);
      Exit;
    end;
  Out(E, Slot, Missing, CLR_WARN);
end;

{ !climbtop [pure|save|coop] [page|player] }
procedure CmdClimbRanking(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Mode, Page, Idx: LongInt;
  ModeGiven: Boolean;
  Who: AnsiString;
begin
  Mode := CLIMB_PURE;
  ClimbListWords(E, W, Mode, ModeGiven, Page, Who, False);
  if Who = '' then
  begin
    ClimbRankList(E, Slot, Mode, Page);
    Exit;
  end;
  { a number after a name is a part of it: a player has one place, not pages }
  if IsWholeNumber(W[High(W)]) then
    Who := Who + ' ' + W[High(W)];
  Idx := FindProfileText(E, Who, Slot);
  if E.DB.Valid(Idx) then
    ClimbRankAround(E, Slot, Mode, Idx, Format('%s has no %s points yet.', [E.DB.Profiles[Idx]^.ActiveName,
      BoolToStr(Mode = CLIMB_PURE, 'climb', ClimbModeTitle(Mode))]))
  else
    NotFound(E, Slot);
end;

{ on a climb server that does not count combat (CountCombatStats = 0) the ranking of the points is the climb
  ranking (PURE), as on the website: !toppoints, !topp, !topi, !topid and !topme - and !top where TopCommand = points
  leaves !top to the ranking - list and place the climb points. The points of combat do not move there, so their
  ranking would mean nothing. With CountCombatStats = 1 they keep the ranking of
  combat, and the climb ranking is !climbtop. A list of metrics (!toppoints kills) stays !topby, as everywhere. }
function ClimbPointsCommand(E: TZSEngine; Slot: LongInt; const Cmd, Arg, Rest: AnsiString; Admin: Boolean): Boolean;
var
  Idx, N: LongInt;

  procedure Around(Index: LongInt; const Missing: AnsiString);
  begin
    ClimbRankAround(E, Slot, CLIMB_PURE, Index, Missing);
  end;

begin
  Result := E.ClimbOn and not E.Cfg.ClimbCountCombat and ((Cmd = 'top') or (Cmd = 'toppoints') or (Cmd = 'topp') or
    (Cmd = 'topi') or (Cmd = 'topid') or (Cmd = 'topme'));
  if not Result then
    Exit;
  if ((Cmd = 'top') or (Cmd = 'toppoints')) and (Rest <> '') and (StrToIntDef(Rest, 1) > 0) and (StrToIntDef(Rest, -1) <= 0)
    and not AllDigits(Rest) and IsPlayerMetricList(Rest) and not OnlineNameIs(E, Rest) then
    Exit(False);
  if not HeavyAllowed(E, Slot, Admin) then
    Exit;
  if (Cmd = 'top') or (Cmd = 'toppoints') then
  begin
    if Rest = '' then
      ClimbRankList(E, Slot, CLIMB_PURE, 1)
    { a whole number is a page: 0 and below the first, one too big the last }
    else if IsWholeNumber(Rest) then
      ClimbRankList(E, Slot, CLIMB_PURE, PageNumber(Rest))
    else
    begin
      Idx := FindProfileText(E, Rest, Slot);
      if E.DB.Valid(Idx) then
        Around(Idx, E.DB.Profiles[Idx]^.ActiveName + ' has no climb points yet.')
      else
        NotFound(E, Slot);
    end;
  end
  else if Cmd = 'topp' then
    ClimbRankList(E, Slot, CLIMB_PURE, PageNumber(Arg))
  else if Cmd = 'topi' then
    ClimbRankList(E, Slot, CLIMB_PURE, 0, PageNumber(Arg))
  else if Cmd = 'topme' then
  begin
    { !topme <player> is the place of that player, as !top <player> }
    Idx := TargetIndex(E, Slot, Rest);
    if E.DB.Valid(Idx) and (Rest <> '') then
      Around(Idx, E.DB.Profiles[Idx]^.ActiveName + ' has no climb points yet.')
    else if E.DB.Valid(Idx) then
      Around(Idx, 'You have no climb points yet: a finish in PURE on a map that gives points brings them.')
    else if (Rest = '') and (OwnRefusal = '') then
      Out(E, Slot, 'You have no climb points yet.', CLR_WARN)
    else
      NotFound(E, Slot);
  end
  else
  begin
    { !topid [slot]: the player in that slot, else the caller; #id is an account, any other text no slot }
    Idx := -1;
    if (Arg <> '') and (Arg[1] = '#') then
      Idx := TargetIndex(E, Slot, Arg)
    else if (Arg = '') or AllDigits(Arg) then
    begin
      N := StrToIntDef(Arg, Slot);
      if E.SlotValid(N) and E.Live[N].Human then
        Idx := E.Identity.ProfileIndex(N);
    end;
    if E.DB.Valid(Idx) then
      Around(Idx, E.DB.Profiles[Idx]^.ActiveName + ' has no climb points yet.')
    else
      Out(E, Slot, 'Usage: !topid <player slot number>, or !topid #<account number>', CLR_WARN);
  end;
end;

function ClimbMapSort(const Text: AnsiString; out Mode: LongInt; out Asc: Boolean): Boolean;
var
  Metric: AnsiString;
begin
  Metric := LowerCase(Text);
  Asc := not (Copy(Metric,1,4) = 'caps');
  if Copy(Metric,Length(Metric)-2,3) = 'asc' then begin Asc := True; Delete(Metric,Length(Metric)-2,3); end
  else if Copy(Metric,Length(Metric)-3,4) = 'desc' then begin Asc := False; Delete(Metric,Length(Metric)-3,4); end;
  Result := True;
  if Metric = 'caps' then Mode := -1
  else if (Metric = 'time') or (Metric = 'pure') then Mode := CLIMB_PURE
  else if Metric = 'save' then Mode := CLIMB_SAVE
  else if Metric = 'coop' then Mode := CLIMB_COOP
  else Result := False;
end;

{ NearMap: the page of that map; Mark: the page of that place when Page is 0 (!topmapsi), a place past the end
  the last; both marked <*>, the map being played <actual> (as the lists of maps of a server without Climb) }
procedure ClimbTopMaps(E: TZSEngine; Slot: LongInt; const Order: AnsiString; Page: LongInt; NearMap: LongInt = -1;
  Mark: LongInt = 0);
const
  Widths: array[0..5] of LongInt = (6,30,10,15,15,18);
var
  Maps, Sorted: TIntArray;
  Times: array of TClimbApprovedTimes;
  k, m, n, i, Mode, Pages, PerPage, MarkRow, Color: LongInt;
  Asc: Boolean;
  Suffix, OrderText: AnsiString;
  function TimeText(Ticks: LongInt): AnsiString;
  begin
    if Ticks = 0 then Result := '-' else Result := FormatClimbTicks(Ticks);
  end;
begin
  if not ClimbMapSort(Order, Mode, Asc) then Exit;
  SetLength(Maps,E.DB.MapCount);
  SetLength(Times,E.DB.MapCount);
  PrepareSort(E.DB.MapCount,1);
  n := 0;
  for m := 0 to E.DB.MapCount-1 do
  begin
    if (E.DB.Maps[m].ClimbAttempts = 0) and (E.DB.Maps[m].ClimbFinishes = 0) and
       (E.DB.Climb.MapTimeCount(E.DB.Maps[m].MapName) = 0) then Continue;
    Maps[n] := m;
    Times[n] := E.DB.Climb.ApprovedTimes(E.DB.Maps[m].MapName);
    if Mode < 0 then begin
      SortKeys[n] := E.DB.Maps[m].ClimbFinishes;
      if Asc then SortKeys[n] := -SortKeys[n];
    end
    else if Times[n][Mode] = 0 then SortKeys[n] := -MaxDouble
    else SortKeys[n] := SortValue(Times[n][Mode],Asc);
    SortTie[n] := 0;
    Inc(n);
  end;
  if n = 0 then begin Out(E,Slot,'No climb map attempts yet.',CLR_HEADER); Exit; end;
  Sorted := OrderedRows(n);
  PerPage := Max(5,E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n,PerPage);
  MarkRow := 0;
  if NearMap >= 0 then begin
    k := 0;
    while (k < n) and (Maps[Sorted[k]] <> NearMap) do Inc(k);
    if k = n then begin Out(E,Slot,'No climb attempts on that map yet.',CLR_WARN); Exit; end;
    Page := 1 + k div PerPage;
    MarkRow := k + 1;
  end
  else if Mark > 0 then begin
    MarkRow := Min(Mark, n);
    if Page <= 0 then Page := 1 + (MarkRow - 1) div PerPage;
  end;
  Page := EnsureRange(Page,1,Pages);
  { the order in words, not the key it was asked by }
  if (Mode < 0) and Asc then
    OrderText := 'fewest finishes first'
  else if Mode < 0 then
    OrderText := 'most finishes first'
  else if Asc then
    OrderText := 'fastest ' + ClimbModeTitle(Mode) + ' WR first'
  else
    OrderText := 'slowest ' + ClimbModeTitle(Mode) + ' WR first';
  Header(E,Slot,Format('Top Climb Maps - %s [Page %d/%d]',[OrderText,Page,Pages]),LINE_W);
  Row(E,Slot,['#','Map','Finishes','PURE WR','SAVE WR','COOP WR'],Widths,CLR_SUBHEADER);
  for k := (Page-1)*PerPage to Min(Page*PerPage,n)-1 do begin
    i := Sorted[k]; m := Maps[i];
    Suffix := '';
    Color := RowColor(k+1,m=E.Match.MapIndex);
    if m = E.Match.MapIndex then Suffix := ' <actual>';
    if k + 1 = MarkRow then begin
      Suffix := Suffix + ' <*>';
      if m <> E.Match.MapIndex then Color := CLR_SUBHEADER;
    end;
    Row(E,Slot,[IntToStr(k+1),Clip(E.DB.Maps[m].MapName,28),Num(E.DB.Maps[m].ClimbFinishes),
      TimeText(Times[i][CLIMB_PURE]),TimeText(Times[i][CLIMB_SAVE]),TimeText(Times[i][CLIMB_COOP]) + Suffix],
      Widths,Color);
  end;
  Out(E,Slot,'WR = approved time, caps = finishes. !topmapsby capsasc | capsdesc | timeasc | timedesc',CLR_HINT);
  PageHint(E,Slot,Page,Pages,'maps');
  Remember(E,Slot,QK_CLIMBTOPMAPS,Order,Page,Pages);
end;

{ the climb maps played here (a run was started), by name; Unbeaten: those without a PURE finish }
procedure ClimbMapsList(E: TZSEngine; Slot: LongInt; Unbeaten: Boolean; Page: LongInt);
var
  L: TStringList;
  k, M, PerPage, Pages, First, Viewer, Own, Rank: LongInt;
  Board: TIntArray;
  Wr, Mine, Title: AnsiString;
begin
  L := TStringList.Create;
  try
    L.CaseSensitive := False;
    for M := 0 to E.DB.MapCount - 1 do
      if E.DB.Maps[M].ClimbAttempts > 0 then
        if not Unbeaten or ((Length(E.DB.Climb.Board(E.DB.Maps[M].MapName, CLIMB_PURE)) = 0) and
           (Length(E.DB.Climb.Board(E.DB.Maps[M].MapName, CLIMB_COOP)) = 0)) then
          L.AddObject(E.DB.Maps[M].MapName, TObject(PtrInt(M)));
    L.Sort;
    if Unbeaten then
      Title := 'Climb maps nobody finished'
    else
      Title := 'Climb maps';
    if L.Count = 0 then
    begin
      Out(E, Slot, Title + ': none yet.', CLR_HEADER);
      Exit;
    end;
    PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
    Pages := PageCount(L.Count, PerPage);
    Page := EnsureRange(Page, 1, Pages);
    First := (Page - 1) * PerPage;
    Viewer := ClimbViewerId(E, Slot);
    Header(E, Slot, Format('%s [Page %d/%d] (%d)', [Title, Page, Pages, L.Count]), LINE_W);
    Row(E, Slot, ['Map', 'Difficulty', 'Attempts', 'Record', 'Finished', 'You'], CLIMB_MAPS_COLS, CLR_SUBHEADER);
    for k := First to Min(L.Count, First + PerPage) - 1 do
    begin
      M := LongInt(PtrInt(L.Objects[k]));
      Board := E.DB.Climb.Board(E.DB.Maps[M].MapName, CLIMB_PURE);
      if Length(Board) > 0 then
        Wr := FormatClimbTicks(E.DB.Climb[Board[0]]^.BestTicks) + ' ' + Clip(E.ClimbAccountName(E.DB.Climb[Board[0]]^.AccountId), 10)
      else
        Wr := '-';
      Mine := '-';
      Own := E.DB.Climb.Find(Viewer, CLIMB_PURE, E.DB.Maps[M].MapName);
      Rank := ClimbRankOf(Board, Own);
      if Rank > 0 then
        Mine := Format('#%d %s', [Rank, FormatClimbTicks(E.DB.Climb[Own]^.BestTicks)]);
      Row(E, Slot, [Clip(E.DB.Maps[M].MapName, 22), Clip(ClimbTierName(E.DB.Maps[M].ClimbTier), 11),
        Num(E.DB.Maps[M].ClimbAttempts), Wr, Num(Length(Board)), Mine], CLIMB_MAPS_COLS, CLR_OTHER_ROW);
    end;
    PageHint(E, Slot, Page, Pages, 'maps');
    if Unbeaten then
      Remember(E, Slot, QK_CLIMBMAPS, 'unbeaten', Page, Pages)
    else
      Remember(E, Slot, QK_CLIMBMAPS, '', Page, Pages);
  finally
    L.Free;
  end;
end;

{ the last runs that set a personal best, the newest first. Every timed finish is saved, so the
  slower ones are left out: a run marked as a best (CRF_PB, or a record), or one a later best
  replaced (runs saved before CRF_PB existed show this way once they are beaten). }
procedure ClimbRecentList(E: TZSEngine; Slot, Page: LongInt);
var
  Ids: TIntArray;
  k, n, PerPage, Pages, First: LongInt;
  CR: PClimbRunRec;
  Note: AnsiString;
  Pending, Replaced: Boolean;
begin
  Ids := nil;
  SetLength(Ids, E.DB.Climb.RunPlaces);
  n := 0;
  for k := E.DB.Climb.RunPlaces - 1 downto 0 do
  begin
    CR := E.DB.Climb.RunItems[k];
    if (CR = nil) or (CR^.Status = CLIMB_REJECTED) or
       ((CR^.Flags and (CRF_PB or CRF_WR) = 0) and (CR^.Status <> CLIMB_SUPERSEDED)) then
      Continue;
    Ids[n] := CR^.RunId;
    Inc(n);
  end;
  if n = 0 then
  begin
    Out(E, Slot, 'No climb run set a best yet.', CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Header(E, Slot, Format('Recent climb bests [Page %d/%d] (%d)', [Page, Pages, n]), LINE_W);
  Row(E, Slot, ['Run', 'Map', 'Mode', 'Player', 'Time', 'When'], CLIMB_RECENT_COLS, CLR_SUBHEADER);
  Pending := False;
  Replaced := False;
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    CR := E.DB.Climb.Run(Ids[k]);
    if CR = nil then
      Continue;
    Note := DateText(CR^.Date, 'yyyy-mm-dd hh:nn');
    if CR^.Flags and CRF_WR <> 0 then
      Note := Note + ' record';
    { a run that waits (?) and one replaced while it waited (~), as !topruns marks them }
    Note := Note + ClimbRunMark(CR^);
    Pending := Pending or (CR^.Status = CLIMB_PENDING);
    Replaced := Replaced or (CR^.Status = CLIMB_SUPERSEDED);
    if CR^.Flags and CRF_WR <> 0 then
      Row(E, Slot, ['#' + IntToStr(CR^.RunId), Clip(CR^.MapName, 20), ClimbModeTitle(CR^.Mode), Clip(CR^.PlayerName, 18),
        FormatClimbTicks(CR^.Ticks), Note + ClimbRouteNote(CR)], CLIMB_RECENT_COLS, CLR_TOP1)
    else
      Row(E, Slot, ['#' + IntToStr(CR^.RunId), Clip(CR^.MapName, 20), ClimbModeTitle(CR^.Mode), Clip(CR^.PlayerName, 18),
        FormatClimbTicks(CR^.Ticks), Note + ClimbRouteNote(CR)], CLIMB_RECENT_COLS, CLR_OTHER_ROW);
  end;
  ClimbMarksLegend(E, Slot, Pending, Replaced);
  PageHint(E, Slot, Page, Pages, 'runs');
  Remember(E, Slot, QK_CLIMBRECENT, '', Page, Pages);
end;

{ the runs that wait for a check, the oldest first }
procedure ClimbPendingList(E: TZSEngine; Slot, Page: LongInt);
var
  Ids: TIntArray;
  PerPage, Pages, First, k: LongInt;
  CR: PClimbRunRec;
  Rep: AnsiString;
begin
  Ids := E.DB.Climb.PendingRuns;
  if Length(Ids) = 0 then
  begin
    Out(E, Slot, 'No climb run waits for a check.', CLR_GOOD);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Length(Ids), PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Header(E, Slot, Format('Climb runs waiting for a check [Page %d/%d] (%d)', [Page, Pages, Length(Ids)]), LINE_W);
  Row(E, Slot, ['Run', 'Map', 'Mode', 'Player', 'Time', 'Why', 'Replay'], CLIMB_PENDING_COLS, CLR_SUBHEADER);
  for k := First to Min(Length(Ids), First + PerPage) - 1 do
  begin
    CR := E.DB.Climb.Run(Ids[k]);
    if CR = nil then
      Continue;
    if CR^.Replay then
      Rep := Format('step %s', [FloatStr(CR^.MaxStep / 10, 1)])
    else
      Rep := 'none';
    Row(E, Slot, ['#' + IntToStr(CR^.RunId), Clip(CR^.MapName, 20), ClimbModeTitle(CR^.Mode), Clip(CR^.PlayerName, 16),
      FormatClimbTicks(CR^.Ticks), Clip(ClimbFlagsText(CR^.Flags and not CRF_REVIEW), 20), Rep], CLIMB_PENDING_COLS, CLR_WARN);
  end;
  { as the help says it: with ReviewSource = web the runs are decided on the website }
  if E.Cfg.ClimbReviewSource = 1 then
    Out(E, Slot, '/climb_run <id> for the details; the runs are decided on the website here ([Climb] ReviewSource = web).',
      CLR_HINT)
  else
    Out(E, Slot, '/climb_run <id> for the details, /climb_approve <id>, /climb_reject <id> [reason].', CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'runs');
  Remember(E, Slot, QK_CLIMBPENDING, '', Page, Pages);
end;

procedure CmdClimbRun(E: TZSEngine; Slot, RunId: LongInt);
var
  CR: PClimbRunRec;
  Rep, Marks: AnsiString;
begin
  CR := E.DB.Climb.Run(RunId);
  if CR = nil then
  begin
    Out(E, Slot, Format('There is no run #%d.', [RunId]), CLR_WARN);
    Exit;
  end;
  Header(E, Slot, Format('Climb run #%d', [RunId]), LINE_W);
  Row(E, Slot, ['Player: ' + CR^.PlayerName + ' (#' + IntToStr(CR^.AccountId) + ')', 'Map: ' + CR^.MapName,
    'Mode: ' + ClimbModeTitle(CR^.Mode)], COLS3, CLR_SUBHEADER);
  Row(E, Slot, ['Time: ' + FormatClimbTicks(CR^.Ticks), 'Finished: ' + DateText(CR^.Date, 'yyyy-mm-dd hh:nn'),
    'Status: ' + ClimbStatusTitle(CR^.Status)], COLS3, CLR_ACTIVITY);
  if CR^.Replay then
    Rep := ExtractFileName(E.ClimbReplayFile(RunId))
  else
    Rep := 'none';
  Row(E, Slot, ['Saves/loads: ' + IntToStr(CR^.Saves) + '/' + IntToStr(CR^.Loads),
    'Longest step: ' + FloatStr(CR^.MaxStep / 10, 1) + ' px', 'Replay: ' + Rep], COLS3, CLR_ACTIVITY);
  Marks := ClimbFlagsText(ClimbDisplayFlags(CR^.Flags, CR^.Status));
  if Marks <> '' then
    Out(E, Slot, 'Marked: ' + Marks, CLR_WARN);
  if CR^.PrevTicks > 0 then
    Out(E, Slot, 'The player''s approved best before: ' + FormatClimbTicks(CR^.PrevTicks), CLR_HINT);
  if CR^.Demo <> '' then
    Out(E, Slot, Format('Demo of the server: %s, the run starts at %d:%.2d', [CR^.Demo, CR^.DemoAt div 60,
      CR^.DemoAt mod 60]), CLR_HINT);
  if CR^.DecidedBy <> '' then
  begin
    Rep := '';
    if CR^.Reason <> '' then
      Rep := ': ' + CR^.Reason;
    Out(E, Slot, Format('Decided by %s on %s%s', [CR^.DecidedBy, DateText(CR^.DecidedDate, 'yyyy-mm-dd hh:nn'), Rep]),
      CLR_HINT);
  end;
end;

{ !coop: the chain of the flag now (a coop map), else the parts of the last coop run; !coop <run>: the
  parts of that run }
procedure CmdClimbCoop(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Lines: TStringArray;
  k, RunId: LongInt;
  CR: PClimbRunRec;
  Line: AnsiString;
begin
  RunId := 0;
  if Length(W) > 1 then
  begin
    RunId := StrToIntDef(Trim(StringReplace(W[1], '#', '', [])), 0);
    if RunId <= 0 then
    begin
      Out(E, Slot, 'Usage: !coop [run number], e.g. !coop 12', CLR_WARN);
      Exit;
    end;
  end
  else
  begin
    Lines := E.ClimbCoopChain(Slot);
    if Length(Lines) > 0 then
    begin
      Header(E, Slot, 'Coop: ' + E.Match.MapName, LINE_W);
      for k := 0 to High(Lines) do
        Out(E, Slot, Lines[k], CLR_ACTIVITY);
      Exit;
    end;
    RunId := E.ClimbCoopLastRun;
  end;
  CR := E.DB.Climb.Run(RunId);
  if (CR = nil) or (CR^.Mode <> CLIMB_COOP) then
  begin
    if RunId = 0 then
      Out(E, Slot, 'No coop run yet. On a coop map: carry the flag, throw it to a mate, cap it together.', CLR_HINT)
    else if CR = nil then
      Out(E, Slot, Format('No run #%d.', [RunId]), CLR_WARN)
    else
      Out(E, Slot, Format('Run #%d is no coop run.', [RunId]), CLR_WARN);
    Exit;
  end;
  Header(E, Slot, Format('Coop run #%d: %s - %s', [CR^.RunId, CR^.MapName, FormatClimbTicks(CR^.Ticks)]), LINE_W);
  for k := 0 to High(CR^.Squad) do
  begin
    Line := Format('%s: %d%% - carried %d px (%d up), held %s', [CR^.Squad[k].Name, (CR^.Squad[k].Share + 5) div 10,
      CR^.Squad[k].Carried, CR^.Squad[k].Height, FormatClimbTicks(CR^.Squad[k].Holds)]);
    if CR^.Squad[k].Passes > 0 then
      Line := Line + Format(', %d pass(es)', [CR^.Squad[k].Passes]);
    if CR^.Squad[k].Capped then
      Line := Line + ', the capture';
    Out(E, Slot, Line, CLR_ACTIVITY);
  end;
  Out(E, Slot, Format('Status: %s, %s', [ClimbStatusTitle(CR^.Status), DateText(CR^.Date, 'yyyy-mm-dd hh:nn')]), CLR_HINT);
end;
