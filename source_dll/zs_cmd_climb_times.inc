{ zs_commands: [Climb] - the times and runs of a map, the cards of a map, a player and the server, a map set by an admin }

const
  CLIMB_TOP_COLS: array[0..5] of LongInt = (5, 26, 13, 12, 18, 26);
  CLIMB_RUNS_COLS: array[0..5] of LongInt = (5, 24, 14, 12, 9, 18);
  CLIMB_ME_COLS: array[0..4] of LongInt = (5, 14, 13, 9, 18);
  CLIMB_PENDING_COLS: array[0..6] of LongInt = (8, 22, 6, 18, 11, 22, 13);
  CLIMB_RANK_COLS: array[0..5] of LongInt = (6, 26, 12, 14, 12, 30);
  CLIMB_MAPS_COLS: array[0..5] of LongInt = (24, 12, 12, 22, 10, 20);
  CLIMB_RECENT_COLS: array[0..5] of LongInt = (8, 22, 6, 20, 12, 32);

function ClimbTypeName(T: LongInt): AnsiString;
begin
  case T of
    CLIMB_TYPE_NADE: Result := 'nade';
    CLIMB_TYPE_COOP: Result := 'coop';
    CLIMB_TYPE_BROKEN: Result := 'broken';
  else
    Result := 'normal';
  end;
end;

function ClimbTierName(T: LongInt): AnsiString;
begin
  case T of
    1: Result := '1 Easy';
    2: Result := '2 Medium';
    3: Result := '3 Hard';
    4: Result := '4 Insane';
    5: Result := '5 Extreme';
    6: Result := '6 Godlike';
  else
    Result := 'not rated';
  end;
end;

{ the map a command is about: the text (as !mapstats finds it), or the map that runs }
function ClimbMapOf(E: TZSEngine; Slot: LongInt; const Text: AnsiString; out Map: AnsiString): Boolean;
var
  M: LongInt;
begin
  Result := False;
  Map := '';
  if Trim(Text) = '' then
  begin
    Map := E.Match.MapName;
    if Map = '' then
      Out(E, Slot, 'No map runs yet.', CLR_WARN)
    else
      Result := True;
    Exit;
  end;
  M := FindMapText(E, Text);
  if M < 0 then
  begin
    Out(E, Slot, Format('No map "%s" in the statistics yet.', [Clip(Trim(Text), 40)]), CLR_WARN);
    Exit;
  end;
  Map := E.DB.Maps[M].MapName;
  Result := True;
end;

function ClimbViewerId(E: TZSEngine; Slot: LongInt): LongInt;
var
  Idx: LongInt;
begin
  Result := 0;
  Idx := ViewerIndex(E, Slot);
  if E.DB.Valid(Idx) then
    Result := E.DB.Profiles[Idx]^.ID;
end;

{ the place of a record on its board, 0 = none }
function ClimbRankOf(const Board: TIntArray; Place: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to High(Board) do
    if Board[k] = Place then
      Exit(k + 1);
end;

function ClimbRouteNote(CR: PClimbRunRec): AnsiString;
begin
  Result := '';
  if CR = nil then Exit;
  Result := ClimbFlagsText(ClimbDisplayFlags(CR^.Flags, CR^.Status) and not (CRF_WR or CRF_REVIEW));
  if Result <> '' then Result := ' [' + Result + ']';
end;

{ what the marks after a time mean, said under every list that showed one }
procedure ClimbMarksLegend(E: TZSEngine; Slot: LongInt; Pending, Replaced: Boolean);
begin
  if Pending and Replaced then
    Out(E, Slot, '? = waits for a check, ~ = replaced while waiting.', CLR_HINT)
  else if Pending then
    Out(E, Slot, '? = waits for a check.', CLR_HINT)
  else if Replaced then
    Out(E, Slot, '~ = replaced while waiting.', CLR_HINT);
end;

{ COOP: the squads of a map, best first - one line a run }
procedure ClimbCoopTop(E: TZSEngine; Slot: LongInt; const Map: AnsiString; Page: LongInt);
var
  Board, Runs: TIntArray;
  PerPage, Pages, First, k, n, Lead, Color: LongInt;
  CR: PClimbRunRec;
  Mark: AnsiString;
  Marked: Boolean;
begin
  Board := E.DB.Climb.Board(Map, CLIMB_COOP);
  Runs := nil;
  SetLength(Runs, Length(Board));
  n := 0;
  for k := 0 to High(Board) do
    if (E.DB.Climb[Board[k]]^.BestRun > 0) and (E.DB.Climb.Run(E.DB.Climb[Board[k]]^.BestRun) <> nil) and
       ((n = 0) or (Runs[n - 1] <> E.DB.Climb[Board[k]]^.BestRun)) then
    begin
      Runs[n] := E.DB.Climb[Board[k]]^.BestRun;
      Inc(n);
    end;
  if n = 0 then
  begin
    Out(E, Slot, Format('No squad has captured %s yet (COOP).', [Map]), CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  CR := E.DB.Climb.Run(Runs[0]);
  if CR = nil then
  begin
    Out(E, Slot, Format('No squad has captured %s yet (COOP).', [Map]), CLR_HEADER);
    Exit;
  end;
  Lead := CR^.Ticks;
  Marked := False;
  Header(E, Slot, Format('Top Squads: %s - COOP [Page %d/%d] (%d)', [Map, Page, Pages, n]), LINE_W);
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    CR := E.DB.Climb.Run(Runs[k]);
    if CR = nil then
      Continue;
    Mark := '';
    if CR^.Status = CLIMB_PENDING then
    begin
      Mark := ' ?';
      Marked := True;
    end;
    Mark := Mark + ClimbRouteNote(CR);
    if k = 0 then
      Color := CLR_TOP1
    else
      Color := CLR_OTHER_ROW;
    if k = 0 then
      Out(E, Slot, Format('%d. %s%s  %s  (run #%d, %s)', [k + 1, FormatClimbTicks(CR^.Ticks), Mark, Clip(CR^.PlayerName, 60),
        CR^.RunId, DateText(CR^.Date, 'yyyy-mm-dd')]), Color)
    else
      Out(E, Slot, Format('%d. %s%s  %s  %s  (run #%d, %s)', [k + 1, FormatClimbTicks(CR^.Ticks), Mark,
        FormatClimbDelta(CR^.Ticks - Lead), Clip(CR^.PlayerName, 50), CR^.RunId, DateText(CR^.Date, 'yyyy-mm-dd')]), Color);
  end;
  ClimbMarksLegend(E, Slot, Marked, False);
  PageHint(E, Slot, Page, Pages, 'squads');
  Remember(E, Slot, QK_CLIMBTOP, IntToStr(CLIMB_COOP) + '|' + Map, Page, Pages);
  Out(E, Slot, '!coop <run> shows the part of every member.', CLR_HINT);
end;

procedure ClimbTopList(E: TZSEngine; Slot: LongInt; const Map: AnsiString; Mode, Page: LongInt);
var
  Board: TIntArray;
  PerPage, Count, Pages, First, k, Lead, Viewer, Color, Own: LongInt;
  R: PClimbTime;
  Gap, Mark: AnsiString;
  Marked: Boolean;
begin
  if Mode = CLIMB_COOP then
  begin
    ClimbCoopTop(E, Slot, Map, Page);
    Exit;
  end;
  Board := E.DB.Climb.Board(Map, Mode);
  Count := Length(Board);
  if Count = 0 then
  begin
    Out(E, Slot, Format('Nobody has finished %s yet (%s).', [Map, ClimbModeTitle(Mode)]), CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Lead := E.DB.Climb[Board[0]]^.BestTicks;
  Viewer := ClimbViewerId(E, Slot);
  Marked := False;
  Header(E, Slot, Format('Top Times: %s - %s [Page %d/%d] (%d finished)', [Map, ClimbModeTitle(Mode), Page, Pages, Count]),
    LINE_W);
  Row(E, Slot, ['#', 'Player', 'Time', 'Gap', 'Finished/Attempts', 'Set on'], CLIMB_TOP_COLS, CLR_SUBHEADER);
  for k := First to Min(Count, First + PerPage) - 1 do
  begin
    R := E.DB.Climb[Board[k]];
    if k = 0 then
      Gap := ''
    else
      Gap := FormatClimbDelta(R^.BestTicks - Lead);
    Mark := '';
    if R^.Status = CLIMB_PENDING then
    begin
      Mark := ' ?';
      Marked := True;
    end;
    if R^.AccountId = Viewer then
      Color := CLR_YOU
    else if k = 0 then
      Color := CLR_TOP1
    else if k = 1 then
      Color := CLR_TOP2
    else if k = 2 then
      Color := CLR_TOP3
    else
      Color := CLR_OTHER_ROW;
    Row(E, Slot, [IntToStr(k + 1), Clip(E.ClimbAccountName(R^.AccountId), 24), FormatClimbTicks(R^.BestTicks) + Mark, Gap,
      Num(R^.Finishes) + '/' + Num(R^.Attempts), DateText(R^.BestDate, 'yyyy-mm-dd hh:nn') + ClimbRouteNote(E.DB.Climb.Run(R^.BestRun))], CLIMB_TOP_COLS, Color);
  end;
  { the viewer's own place when it is not on the page }
  Own := E.DB.Climb.Find(Viewer, Mode, Map);
  k := ClimbRankOf(Board, Own);
  if (k > 0) and ((k - 1 < First) or (k - 1 >= First + PerPage)) then
    Out(E, Slot, Format('You: #%d  %s  (%s)', [k, FormatClimbTicks(E.DB.Climb[Own]^.BestTicks),
      FormatClimbDelta(E.DB.Climb[Own]^.BestTicks - Lead)]), CLR_YOU);
  ClimbMarksLegend(E, Slot, Marked, False);
  PageHint(E, Slot, Page, Pages, 'times');
  Remember(E, Slot, QK_CLIMBTOP, IntToStr(Mode) + '|' + Map, Page, Pages);
end;

procedure ClimbTopPage(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
var
  p: LongInt;
begin
  p := Pos('|', Query);
  if p > 0 then
    ClimbTopList(E, Slot, Copy(Query, p + 1, MaxInt), StrToIntDef(Copy(Query, 1, p - 1), CLIMB_PURE), Page);
end;

{ the words of a climb list: a mode (pure, save, coop), a page (digits as the last word) and the rest
  as one text, a map or a player. With PageMayBeMap a last word of digits that is the whole text and
  the name of a map is that map, not a page. }
procedure ClimbListWords(E: TZSEngine; const W: TStringArray; var Mode: LongInt; out ModeGiven: Boolean;
  out Page: LongInt; out Text: AnsiString; PageMayBeMap: Boolean);
var
  k: LongInt;
  Low: AnsiString;
begin
  ModeGiven := False;
  Page := 1;
  Text := '';
  for k := 1 to High(W) do
  begin
    Low := LowerCase(W[k]);
    if (Low = 'pure') or (Low = 'save') or (Low = 'coop') then
    begin
      ModeGiven := True;
      if Low = 'save' then
        Mode := CLIMB_SAVE
      else if Low = 'coop' then
        Mode := CLIMB_COOP
      else
        Mode := CLIMB_PURE;
    end
    { 0 and a number below it are the first page, as on the other lists, not a map }
    else if (k = High(W)) and IsWholeNumber(Low) and
      ((Text <> '') or not PageMayBeMap or (E.DB.FindMap(W[k], False) < 0)) then
      Page := PageNumber(Low)
    else
      Text := Trim(Text + ' ' + W[k]);
  end;
end;

{ the mode a list of a map shows when none was asked for: COOP on a coop map, else PURE }
function ClimbDefaultMode(E: TZSEngine; const Map: AnsiString): LongInt;
var
  M: LongInt;
begin
  Result := CLIMB_PURE;
  M := E.DB.FindMap(Map, False);
  if (M >= 0) and (E.DB.Maps[M].ClimbType = CLIMB_TYPE_COOP) then
    Result := CLIMB_COOP;
end;

procedure CmdClimbTop(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Mode, Page: LongInt;
  ModeGiven: Boolean;
  MapText, Map: AnsiString;
begin
  Mode := CLIMB_PURE;
  ClimbListWords(E, W, Mode, ModeGiven, Page, MapText, True);
  if ClimbMapOf(E, Slot, MapText, Map) then
  begin
    if not ModeGiven then
      Mode := ClimbDefaultMode(E, Map);
    ClimbTopList(E, Slot, Map, Mode, Page);
  end;
  { !top is the points ranking where TopCommand = points: name the commands that work here }
  if MapText = '' then
    if E.Cfg.ClimbTopCommand then
      Out(E, Slot, '!top <map> for another map, !topruns for every saved run, !toppoints for the points.', CLR_HINT)
    else
      Out(E, Slot, '!times <map> for another map, !topruns for every saved run, !top for the points.', CLR_HINT);
end;

{ ' ?' for a run that waits for a check, ' ~' for one that waited when a better run of the player came }
function ClimbRunMark(const CR: TClimbRunRec): AnsiString;
begin
  if CR.Status = CLIMB_PENDING then
    Result := ' ?'
  else if CR.Status = CLIMB_SUPERSEDED then
    Result := ' ~'
  else
    Result := '';
end;

{ the saved runs of a map in a mode that count (rejected ones never do), only those of AccountId when
  it is above 0 (a coop run counts for every member), the fastest first; ties: the earlier run }
function ClimbSortedRuns(E: TZSEngine; const Map: AnsiString; Mode, AccountId: LongInt): TIntArray;
var
  All, Keep, Order: TIntArray;
  k, n: LongInt;
  CR: PClimbRunRec;
begin
  All := E.DB.Climb.RunsOfMap(Map, Mode);
  Keep := nil;
  SetLength(Keep, Length(All));
  n := 0;
  for k := 0 to High(All) do
  begin
    CR := E.DB.Climb.Run(All[k]);
    if (CR = nil) or (CR^.Status = CLIMB_REJECTED) or (CR^.Ticks <= 0) then
      Continue;
    if (AccountId > 0) and not ClimbRunIncludes(CR^, AccountId) then
      Continue;
    Keep[n] := All[k];
    Inc(n);
  end;
  PrepareSort(n, 1);
  for k := 0 to n - 1 do
  begin
    CR := E.DB.Climb.Run(Keep[k]);
    SortKeys[k] := -CR^.Ticks;
    SortTie[k] := -CR^.RunId;
  end;
  Order := OrderedRows(n);
  Result := nil;
  SetLength(Result, n);
  for k := 0 to n - 1 do
    Result[k] := Keep[Order[k]];
end;

{ !topruns: one row for every saved finish, fastest first. }
procedure ClimbRunsList(E: TZSEngine; Slot: LongInt; const Map: AnsiString; Mode, Page: LongInt);
var
  Runs: TIntArray;
  n, k, PerPage, Pages, First, Lead, Viewer, Mine: LongInt;
  CR: PClimbRunRec;
  Who, Gap, Note, Count: AnsiString;
  Players: TStringList;
begin
  Runs := ClimbSortedRuns(E, Map, Mode, 0);
  n := Length(Runs);
  if n = 0 then
  begin
    Out(E, Slot, Format('No saved run of %s yet (%s).', [Map, ClimbModeTitle(Mode)]), CLR_HEADER);
    Exit;
  end;
  Count := Format('%d runs', [n]);
  if Mode <> CLIMB_COOP then
  begin
    Players := TStringList.Create;
    try
      Players.Sorted := True;
      Players.Duplicates := dupIgnore;
      for k := 0 to n - 1 do
        Players.Add(IntToStr(E.DB.Climb.Run(Runs[k])^.AccountId));
      Count := Format('%d runs, %d players', [n, Players.Count]);
    finally
      Players.Free;
    end;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Lead := E.DB.Climb.Run(Runs[0])^.Ticks;
  Viewer := ClimbViewerId(E, Slot);
  Header(E, Slot, Format('All Runs: %s - %s [Page %d/%d] (%s)', [Map, ClimbModeTitle(Mode), Page, Pages, Count]), LINE_W);
  Row(E, Slot, ['#', 'Player', 'Time', 'Gap', 'Run', 'Set on'], CLIMB_RUNS_COLS, CLR_SUBHEADER);
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    CR := E.DB.Climb.Run(Runs[k]);
    if Mode = CLIMB_COOP then
      Who := CR^.PlayerName
    else
      Who := E.ClimbAccountName(CR^.AccountId);
    if k = 0 then
      Gap := ''
    else
      Gap := FormatClimbDelta(CR^.Ticks - Lead);
    Note := DateText(CR^.Date, 'yyyy-mm-dd hh:nn');
    if CR^.Flags and CRF_WR <> 0 then
      Note := Note + ' record';
    Note := Note + ClimbRouteNote(CR);
    Row(E, Slot, [IntToStr(k + 1), Clip(Who, 22), FormatClimbTicks(CR^.Ticks) + ClimbRunMark(CR^), Gap,
      '#' + IntToStr(CR^.RunId), Note], CLIMB_RUNS_COLS, RowColor(k + 1, ClimbRunIncludes(CR^, Viewer)));
  end;
  { the viewer's fastest run when it is not on the page }
  Mine := -1;
  if Viewer > 0 then
    for k := 0 to n - 1 do
      if ClimbRunIncludes(E.DB.Climb.Run(Runs[k])^, Viewer) then
      begin
        Mine := k;
        Break;
      end;
  if (Mine >= 0) and ((Mine < First) or (Mine >= First + PerPage)) then
  begin
    CR := E.DB.Climb.Run(Runs[Mine]);
    Out(E, Slot, Format('Your fastest run: #%d  %s  (%s)', [Mine + 1, FormatClimbTicks(CR^.Ticks),
      FormatClimbDelta(CR^.Ticks - Lead)]), CLR_YOU);
  end;
  PageHint(E, Slot, Page, Pages, 'runs');
  Out(E, Slot, '? = waits for a check, ~ = replaced while waiting. Every timed finish is saved.', CLR_HINT);
  Remember(E, Slot, QK_CLIMBRUNS, IntToStr(Mode) + '|' + Map, Page, Pages);
end;

procedure ClimbRunsPage(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
var
  p: LongInt;
begin
  p := Pos('|', Query);
  if p > 0 then
    ClimbRunsList(E, Slot, Copy(Query, p + 1, MaxInt), StrToIntDef(Copy(Query, 1, p - 1), CLIMB_PURE), Page);
end;

procedure CmdClimbRuns(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Mode, Page: LongInt;
  ModeGiven: Boolean;
  MapText, Map: AnsiString;
begin
  Mode := CLIMB_PURE;
  ClimbListWords(E, W, Mode, ModeGiven, Page, MapText, True);
  if not ClimbMapOf(E, Slot, MapText, Map) then
    Exit;
  if not ModeGiven then
    Mode := ClimbDefaultMode(E, Map);
  ClimbRunsList(E, Slot, Map, Mode, Page);
end;

{ !topme / !mytimes: the saved runs of one account on a map in a mode, the fastest first, below its
  best time, its place on the board and the gap to the record }
procedure ClimbMeList(E: TZSEngine; Slot, AccountId: LongInt; const Map: AnsiString; Mode, Page: LongInt);
var
  Runs, Board, Places: TIntArray;
  n, k, PerPage, Pages, First, Rec, Rank, Total, Color, Best, BestRun: LongInt;
  CR: PClimbRunRec;
  R: PClimbTime;
  Name, Note, Gap: AnsiString;
  Pending, Replaced: Boolean;
begin
  Name := E.ClimbAccountName(AccountId);
  Rec := E.DB.Climb.Find(AccountId, Mode, Map);
  Runs := ClimbSortedRuns(E, Map, Mode, AccountId);
  n := Length(Runs);
  if (n = 0) and ((Rec < 0) or not ClimbCounts(E.DB.Climb[Rec]^)) then
  begin
    if Rec >= 0 then
      Out(E, Slot, Format('%s has not finished %s yet in %s mode (%d attempts).', [Name, Map, ClimbModeTitle(Mode),
        E.DB.Climb[Rec]^.Attempts]), CLR_HINT)
    else
      Out(E, Slot, Format('%s has not climbed %s yet in %s mode.', [Name, Map, ClimbModeTitle(Mode)]), CLR_HINT);
    Exit;
  end;
  R := nil;
  if Rec >= 0 then R := E.DB.Climb[Rec];
  Board := E.DB.Climb.Board(Map, Mode);
  Rank := ClimbRankOf(Board, Rec);
  Total := Length(Board);
  if (Mode = CLIMB_COOP) and (Rank > 0) then
  begin
    Places := E.CoopPlaces(Board);
    Rank := Places[Rank - 1];
    Total := Places[Length(Board)];
  end;
  Header(E, Slot, Format('Times of %s on %s - %s', [Clip(Name, 24), Map, ClimbModeTitle(Mode)]), LINE_W);
  if (R <> nil) and (Rank > 0) then
  begin
    Best := R^.BestTicks;
    BestRun := R^.BestRun;
    Row(E, Slot, ['Best: ' + FormatClimbTicks(Best), Format('Place: #%d of %d', [Rank, Total]),
      'Record: ' + FormatClimbDelta(Best - E.DB.Climb[Board[0]]^.BestTicks)], COLS3, CLR_GOOD);
  end else begin
    if n = 0 then Exit;
    BestRun := Runs[0];
    Best := E.DB.Climb.Run(BestRun)^.Ticks;
    Out(E, Slot, 'Fastest saved time: ' + FormatClimbTicks(Best), CLR_GOOD);
  end;
  if R <> nil then
    Row(E, Slot, ['Finished: ' + Num(R^.Finishes) + ' of ' + Num(R^.Attempts) + ' attempts', 'Saved runs: ' + Num(n),
      'Last run: ' + DateText(R^.LastDate, 'yyyy-mm-dd hh:nn')], COLS3, CLR_ACTIVITY)
  else Out(E, Slot, 'Saved runs: ' + Num(n), CLR_ACTIVITY);
  if n = 0 then
  begin
    Out(E, Slot, 'No run of this time was saved (it is older than the saved runs).', CLR_HINT);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Row(E, Slot, ['#', 'Time', 'vs best', 'Run', 'Set on'], CLIMB_ME_COLS, CLR_SUBHEADER);
  Pending := False;
  Replaced := False;
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    CR := E.DB.Climb.Run(Runs[k]);
    Pending := Pending or (CR^.Status = CLIMB_PENDING);
    Replaced := Replaced or (CR^.Status = CLIMB_SUPERSEDED);
    if CR^.Ticks = Best then
      Gap := ''
    else
      Gap := FormatClimbDelta(CR^.Ticks - Best);
    Note := DateText(CR^.Date, 'yyyy-mm-dd hh:nn');
    if CR^.Flags and CRF_WR <> 0 then
      Note := Note + ' record';
    Note := Note + ClimbRouteNote(CR);
    if CR^.RunId = BestRun then
      Color := CLR_TOP1
    else
      Color := CLR_OTHER_ROW;
    Row(E, Slot, [IntToStr(k + 1), FormatClimbTicks(CR^.Ticks) + ClimbRunMark(CR^), Gap, '#' + IntToStr(CR^.RunId), Note],
      CLIMB_ME_COLS, Color);
  end;
  ClimbMarksLegend(E, Slot, Pending, Replaced);
  PageHint(E, Slot, Page, Pages, 'runs');
  Out(E, Slot, 'Every timed finish is saved. !topruns lists the runs of every player.', CLR_HINT);
  Remember(E, Slot, QK_CLIMBME, Format('%d|%d|%s', [Mode, AccountId, Map]), Page, Pages);
end;

procedure ClimbMePage(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
var
  p, q: LongInt;
  Rest: AnsiString;
begin
  p := Pos('|', Query);
  if p = 0 then
    Exit;
  Rest := Copy(Query, p + 1, MaxInt);
  q := Pos('|', Rest);
  if q = 0 then
    Exit;
  ClimbMeList(E, Slot, StrToIntDef(Copy(Rest, 1, q - 1), 0), Copy(Rest, q + 1, MaxInt),
    StrToIntDef(Copy(Query, 1, p - 1), CLIMB_PURE), Page);
end;

{ !mytimes recent [pure|save|coop] - the typical time of the player on the map that runs:
  the median of the newest RECENT_RUNS approved finishes on the route of now (a coop run counts for its squad; ties of date:
  the higher run number first), next to the best; with twice as many, how the ones before compare }
const
  RECENT_RUNS = 10;

function ClimbMedian(const A: TIntArray; From, Count: LongInt): LongInt;
var
  B: TIntArray;
  i, j, t: LongInt;
begin
  SetLength(B, Count);
  for i := 0 to Count - 1 do
    B[i] := A[From + i];
  for i := 1 to Count - 1 do
  begin
    t := B[i];
    j := i - 1;
    while (j >= 0) and (B[j] > t) do
    begin
      B[j + 1] := B[j];
      Dec(j);
    end;
    B[j + 1] := t;
  end;
  if Count mod 2 = 1 then
    Result := B[Count div 2]
  else
    Result := (B[Count div 2 - 1] + B[Count div 2]) div 2;
end;

procedure CmdClimbRecent(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Mode, Idx, Acc, k, j, n, Best, Med, Before: LongInt;
  Map, Route, Line: AnsiString;
  All, Pick, Ticks: TIntArray;
  CR, Other: PClimbRunRec;
  Newer: Boolean;
begin
  Mode := -1;
  if Length(W) > 2 then
    if SameText(W[2], 'pure') then Mode := CLIMB_PURE
    else if SameText(W[2], 'save') then Mode := CLIMB_SAVE
    else if SameText(W[2], 'coop') then Mode := CLIMB_COOP;
  if (Length(W) > 3) or ((Length(W) > 2) and (Mode < 0)) then
  begin
    Out(E, Slot, 'Usage: !mytimes recent [pure|save|coop]  (your own finishes only)', CLR_WARN);
    Exit;
  end;
  Idx := ViewerIndex(E, Slot);
  if not E.DB.Valid(Idx) then
  begin
    Out(E, Slot, 'You have no account here yet: !mytimes recent shows your own finishes.', CLR_WARN);
    Exit;
  end;
  if not ClimbMapOf(E, Slot, '', Map) then
    Exit;
  if Mode < 0 then
    Mode := ClimbDefaultMode(E, Map);
  Acc := E.DB.Profiles[Idx]^.ID;
  Route := E.ClimbRouteNow;
  { the newest 2 x RECENT_RUNS approved finishes of the route, newest first }
  All := E.DB.Climb.RunsOfMap(Map, Mode);
  Pick := nil;
  for k := 0 to High(All) do
  begin
    CR := E.DB.Climb.Run(All[k]);
    if (CR = nil) or (CR^.Status <> CLIMB_APPROVED) or (CR^.Ticks <= 0) or not ClimbRunIncludes(CR^, Acc) then
      Continue;
    { only the runs known to be of another route stay out (an older run has none, a mixed one is unknown) }
    if (Route <> 'mixed') and (CR^.RouteId <> '') and (CR^.RouteId <> 'mixed') and (CR^.RouteId <> Route) then
      Continue;
    n := Length(Pick);
    SetLength(Pick, n + 1);
    Pick[n] := All[k];
    { keep them newest first: the date, then the run number }
    j := n;
    while j > 0 do
    begin
      Other := E.DB.Climb.Run(Pick[j - 1]);
      Newer := (CR^.Date > Other^.Date) or ((CR^.Date = Other^.Date) and (CR^.RunId > Other^.RunId));
      if not Newer then
        Break;
      Pick[j] := Pick[j - 1];
      Dec(j);
    end;
    Pick[j] := All[k];
    if Length(Pick) > 2 * RECENT_RUNS then
      SetLength(Pick, 2 * RECENT_RUNS);
  end;
  if Length(Pick) = 0 then
  begin
    Out(E, Slot, Format('%s %s: no approved finish of yours on this route yet.', [ClimbModeTitle(Mode), Map]), CLR_HINT);
    Exit;
  end;
  SetLength(Ticks, Length(Pick));
  Best := MaxInt;
  for k := 0 to High(Pick) do
  begin
    Ticks[k] := E.DB.Climb.Run(Pick[k])^.Ticks;
    if Ticks[k] < Best then
      Best := Ticks[k];
  end;
  n := Min(RECENT_RUNS, Length(Pick));
  Med := ClimbMedian(Ticks, 0, n);
  Line := Format('%s %s | last %d | median %s | best of them %s', [ClimbModeTitle(Mode), Map, n, FormatClimbTicks(Med),
    FormatClimbTicks(Best)]);
  if Length(Pick) = 2 * RECENT_RUNS then
  begin
    Before := ClimbMedian(Ticks, RECENT_RUNS, RECENT_RUNS);
    Line := Line + Format(' | the %d before %s', [RECENT_RUNS, FormatClimbDelta(Before - Med)]);
  end;
  Out(E, Slot, Line, CLR_OBJECTIVE);
  if Length(Pick) < 2 * RECENT_RUNS then
    Out(E, Slot, Format('With %d finishes the median of the %d before is compared too.', [2 * RECENT_RUNS, RECENT_RUNS]), CLR_HINT);
end;

procedure CmdClimbMe(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Mode, Page, Idx: LongInt;
  ModeGiven: Boolean;
  Who, Map: AnsiString;
begin
  Mode := CLIMB_PURE;
  ClimbListWords(E, W, Mode, ModeGiven, Page, Who, False);
  if Who = '' then
    Idx := ViewerIndex(E, Slot)
  else
    Idx := FindProfileText(E, Who, Slot);
  if not E.DB.Valid(Idx) then
  begin
    if Who <> '' then
      NotFound(E, Slot)
    else if Slot > 0 then
      { !mytimes opens the times with any TopCommand (!topme is the ranking with TopCommand = points) }
      Out(E, Slot, 'You have no account here yet. !mytimes <player> shows the times of another player.', CLR_WARN)
    else
      Out(E, Slot, 'Usage: !topmeall [pure|save|coop] <player> [page]', CLR_WARN);
    Exit;
  end;
  if not ClimbMapOf(E, Slot, '', Map) then
    Exit;
  if not ModeGiven then
    Mode := ClimbDefaultMode(E, Map);
  ClimbMeList(E, Slot, E.DB.Profiles[Idx]^.ID, Map, Mode, Page);
end;

procedure CmdClimbWr(E: TZSEngine; Slot: LongInt; const Rest: AnsiString);
var
  Map, Line, Who: AnsiString;
  CR: PClimbRunRec;
  Mode, M: LongInt;
  Board: TIntArray;
  R: PClimbTime;
  Any: Boolean;
begin
  if not ClimbMapOf(E, Slot, Rest, Map) then
    Exit;
  Header(E, Slot, 'Map Records: ' + Map, LINE_W);
  Any := False;
  for Mode := CLIMB_PURE to CLIMB_MODES - 1 do
  begin
    Board := E.DB.Climb.Board(Map, Mode);
    if Length(Board) = 0 then
      Continue;
    Any := True;
    R := E.DB.Climb[Board[0]];
    if Mode = CLIMB_COOP then
    begin
      CR := E.DB.Climb.Run(R^.BestRun);
      if CR <> nil then
        Who := CR^.PlayerName
      else
        Who := E.ClimbAccountName(R^.AccountId);
      Line := Format('%s  %s  by %s  (%s, %d squad(s))', [ClimbModeTitle(Mode), FormatClimbTicks(R^.BestTicks),
        Clip(Who, 50), DateText(R^.BestDate, 'yyyy-mm-dd'), E.CoopPlaces(Board)[Length(Board)]]);
    end
    else
    begin
      Line := Format('%s  %s  by %s  (%s, %d finished)', [ClimbModeTitle(Mode), FormatClimbTicks(R^.BestTicks),
        E.ClimbAccountName(R^.AccountId), DateText(R^.BestDate, 'yyyy-mm-dd'), Length(Board)]);
      if Length(Board) > 1 then
        Line := Line + Format(', 2nd %s (%s)', [E.ClimbAccountName(E.DB.Climb[Board[1]]^.AccountId),
          FormatClimbDelta(E.DB.Climb[Board[1]]^.BestTicks - R^.BestTicks)]);
    end;
    if R^.Status = CLIMB_PENDING then
      Line := Line + ' - waits for a check';
    Out(E, Slot, Line, CLR_TOP1);
  end;
  if not Any then
    Out(E, Slot, 'Nobody has finished it yet.', CLR_HINT);
  M := E.DB.FindMap(Map, False);
  if (M >= 0) and (E.DB.Maps[M].ClimbAttempts > 0) then
    Out(E, Slot, Format('Attempts: %s, finished: %s.', [Num(E.DB.Maps[M].ClimbAttempts), Num(E.DB.Maps[M].ClimbFinishes)]),
      CLR_HINT);
end;

procedure CmdClimbPb(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Idx, k, Rank, Mode, i, Total: LongInt;
  Map, Name, Who: AnsiString;
  Board, Places: TIntArray;
  R: PClimbTime;
begin
  Mode := CLIMB_PURE;
  if E.ClimbCoopMap then
    Mode := CLIMB_COOP;
  Who := '';
  for i := 1 to High(W) do
    if SameText(W[i], 'save') then
      Mode := CLIMB_SAVE
    else if SameText(W[i], 'pure') then
      Mode := CLIMB_PURE
    else if SameText(W[i], 'coop') then
      Mode := CLIMB_COOP
    else
      Who := Trim(Who + ' ' + W[i]);
  if Who = '' then
    Idx := ViewerIndex(E, Slot)
  else
    Idx := FindProfileText(E, Who, Slot);
  if not E.DB.Valid(Idx) then
  begin
    NotFound(E, Slot);
    Exit;
  end;
  if not ClimbMapOf(E, Slot, '', Map) then
    Exit;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  k := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, Mode, Map);
  if (k < 0) or not ClimbCounts(E.DB.Climb[k]^) then
  begin
    if k >= 0 then
      Out(E, Slot, Format('%s has not finished %s yet in %s mode (%d attempts).', [Name, Map, ClimbModeTitle(Mode),
        E.DB.Climb[k]^.Attempts]), CLR_HINT)
    else
      Out(E, Slot, Format('%s has not climbed %s yet in %s mode.', [Name, Map, ClimbModeTitle(Mode)]), CLR_HINT);
    Exit;
  end;
  R := E.DB.Climb[k];
  Board := E.DB.Climb.Board(Map, Mode);
  Rank := ClimbRankOf(Board, k);
  Total := Length(Board);
  { COOP: a squad is one place, as on !top coop }
  if (Mode = CLIMB_COOP) and (Rank > 0) then
  begin
    Places := E.CoopPlaces(Board);
    Rank := Places[Rank - 1];
    Total := Places[Length(Board)];
  end;
  Header(E, Slot, Format('Personal Best: %s on %s - %s', [Name, Map, ClimbModeTitle(Mode)]), LINE_W);
  Row(E, Slot, ['Time: ' + FormatClimbTicks(R^.BestTicks), Format('Place: #%d of %d', [Rank, Total]),
    'Record: ' + FormatClimbDelta(R^.BestTicks - E.DB.Climb[Board[0]]^.BestTicks)], COLS3, CLR_GOOD);
  Row(E, Slot, ['Finished: ' + Num(R^.Finishes) + ' of ' + Num(R^.Attempts) + ' attempts', 'Set on: ' +
    DateText(R^.BestDate, 'yyyy-mm-dd hh:nn'), 'Last run: ' + DateText(R^.LastDate, 'yyyy-mm-dd hh:nn')], COLS3, CLR_ACTIVITY);
  if R^.Status = CLIMB_PENDING then
    Out(E, Slot, Format('This time waits for a check by an admin (run #%d).', [R^.BestRun]), CLR_HINT);
end;

procedure CmdClimbMapInfo(E: TZSEngine; Slot: LongInt; const Rest: AnsiString);
var
  Map, First, Line: AnsiString;
  M, Sug, Triers, TriedN, k: LongInt;
  Per: Double;
  Board: TIntArray;
  Tried: TIntArray;
begin
  if not ClimbMapOf(E, Slot, Rest, Map) then
    Exit;
  M := E.DB.FindMap(Map, False);
  Header(E, Slot, 'Climb: ' + Map, LINE_W);
  if M < 0 then
  begin
    Out(E, Slot, 'Nothing was counted here yet.', CLR_HINT);
    Exit;
  end;
  Board := E.DB.Climb.Board(Map, CLIMB_PURE);
  { the players with an attempt or a time in PURE, as the map's page counts them }
  Tried := E.DB.Climb.OfMap(Map);
  TriedN := 0;
  for k := 0 to High(Tried) do
    if (E.DB.Climb[Tried[k]] <> nil) and (E.DB.Climb[Tried[k]]^.Mode = CLIMB_PURE) and
       ((E.DB.Climb[Tried[k]]^.Attempts > 0) or (E.DB.Climb[Tried[k]]^.BestTicks > 0)) then
      Inc(TriedN);
  TriedN := Max(TriedN, Length(Board));
  if E.DB.Maps[M].ClimbFirstId > 0 then
    First := E.ClimbAccountName(E.DB.Maps[M].ClimbFirstId) + ' (' + DateText(E.DB.Maps[M].ClimbFirstTime, 'yyyy-mm-dd') + ')'
  else
    First := 'nobody yet';
  Row(E, Slot, ['Kind: ' + ClimbTypeName(E.DB.Maps[M].ClimbType), 'Difficulty: ' + ClimbTierName(E.DB.Maps[M].ClimbTier),
    'First finish: ' + First], COLS3, CLR_SUBHEADER);
  Row(E, Slot, ['Attempts: ' + Num(E.DB.Maps[M].ClimbAttempts) + ', finished ' + Num(E.DB.Maps[M].ClimbFinishes),
    'Finished: ' + FloatStr(SafeDivD(E.DB.Maps[M].ClimbFinishes * 100.0, E.DB.Maps[M].ClimbAttempts), 1) + '% of attempts',
    'Resets (R): ' + Num(E.DB.Maps[M].ClimbResets)], COLS3, CLR_ACTIVITY);
  Row(E, Slot, ['PURE players: ' + Num(TriedN) + ' tried, ' + Num(Length(Board)) + ' finished',
    'Climbed: ' + FormatDuration(E.DB.Maps[M].ClimbSeconds), 'Loads: ' + Num(E.DB.Maps[M].LoadCount)], COLS3, CLR_ACTIVITY);
  if Length(Board) > 0 then
  begin
    Line := Format('Record: %s by %s', [FormatClimbTicks(E.DB.Climb[Board[0]]^.BestTicks),
      E.ClimbAccountName(E.DB.Climb[Board[0]]^.AccountId)]);
    { as !wr: a record that waits for a check may still be rejected }
    if E.DB.Climb[Board[0]]^.Status = CLIMB_PENDING then
      Line := Line + ' - waits for a check';
    Out(E, Slot, Line, CLR_TOP1);
  end;
  Sug := E.ClimbSuggestTier(M, Per, Triers);
  if Sug > 0 then
    Out(E, Slot, Format('Suggested difficulty: %s (%s attempts to one finish, %d players); the points use %s.',
      [ClimbTierName(Sug), FloatStr(Per, 1), Triers, ClimbTierName(E.ClimbTierOf(M))]), CLR_HINT)
  else
    Out(E, Slot, Format('No suggested difficulty yet (%d of 5 players tried); the points use %s.', [Triers,
      ClimbTierName(E.ClimbTierOf(M))]), CLR_HINT);
  if E.Match.MapName = Map then
    Out(E, Slot, Format('Checkpoints: %d', [E.ClimbZoneCount]), CLR_HINT);
end;

function ClimbModeNow(E: TZSEngine; AccountId: LongInt): LongInt;
var
  S: LongInt;
begin
  Result := E.Cfg.ClimbDefaultMode;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and (E.DB.Valid(E.Identity.ProfileIndex(S))) and
       (E.DB.Profiles[E.Identity.ProfileIndex(S)]^.ID = AccountId) then
    begin
      if E.ClimbCoopMap then Exit(CLIMB_COOP);
      Exit(E.ClimbModeOf(S));
    end;
end;

procedure CmdClimbProfile(E: TZSEngine; Slot, Idx: LongInt; Admin: Boolean; RankedLookup: Boolean = False);
var
  k, Id, Maps, Rank, Finished, Firsts, Top3: LongInt;
  Points: Double;
  P: PPlayerProfile;
  R: PClimbTime;
  Account: TClimbAccount;
  Place, Low: AnsiString;
  Tried, Done: TStringList;
begin
  if not E.DB.Valid(Idx) then
  begin
    NotFound(E, Slot);
    Exit;
  end;
  if not RankedLookup and not HeavyAllowed(E, Slot, Admin) then
    Exit;
  P := E.DB.Profiles[Idx];
  Id := P^.ID;
  Account := E.ClimbAccountOf(Id);
  { the counts of the profile on the website (pages/player.php) - the maps finished in any mode
    of the maps tried, each map once, and the first places of every mode, of the maps that count (RankedMaps =
    marked: the ones that give points); the places 1-3 of every map and mode, as its podium }
  Firsts := 0;
  Top3 := 0;
  Tried := TStringList.Create;
  Done := TStringList.Create;
  try
    Tried.Sorted := True;
    Tried.Duplicates := dupIgnore;
    Done.Sorted := True;
    Done.Duplicates := dupIgnore;
    for k := 0 to E.DB.Climb.Places - 1 do
    begin
      R := E.DB.Climb[k];
      if (R = nil) or (R^.AccountId <> Id) then
        Continue;
      if (R^.BestTicks > 0) and (R^.Rank >= 1) and (R^.Rank <= 3) then
        Inc(Top3);
      if not E.ClimbMapCounted(E.DB.FindMap(R^.MapName, False)) then
        Continue;
      Low := LowerCase(R^.MapName);
      if (R^.Attempts > 0) or (R^.BestTicks > 0) then
        Tried.Add(Low);
      if R^.BestTicks > 0 then
      begin
        Done.Add(Low);
        if R^.Rank = 1 then
          Inc(Firsts);
      end;
    end;
    Maps := Tried.Count;
    Finished := Done.Count;
  finally
    Tried.Free;
    Done.Free;
  end;
  Header(E, Slot, 'Climb: ' + P^.ActiveName, LINE_W);
  Rank := E.ClimbAccountRank(Id, CLIMB_PURE, Points);
  if Rank > 0 then
    Place := ' (#' + IntToStr(Rank) + ')'
  else
    Place := '';
  Row(E, Slot, ['Points: ' + FloatStr(Points, 1) + Place,
    'SAVE / coop points: ' + FloatStr(Account.Save, 1) + ' / ' + FloatStr(Account.Coop, 1),
    'Climbed: ' + FormatDuration(P^.ClimbSeconds)], COLS3, CLR_RANK_LINE);
  Row(E, Slot, ['Maps finished: ' + Num(Finished) + ' of ' + Num(Max(Maps, Finished)) + ' tried', 'Map records: ' + Num(Firsts),
    'Top 3 places: ' + Num(Top3)], COLS3, CLR_TOP1);
  Row(E, Slot, ['Attempts: ' + Num(P^.ClimbAttempts) + ', finished ' + Num(P^.ClimbFinishes), 'Resets (R): ' + Num(P^.ClimbResets),
    'Mode now: ' + ClimbModeTitle(ClimbModeNow(E, Id))], COLS3, CLR_ACTIVITY);
end;

procedure CmdClimbServer(E: TZSEngine; Slot: LongInt);
var
  k, Maps: LongInt;
  Attempts, Finishes, Seconds: Int64;
begin
  Attempts := 0;
  Finishes := 0;
  Seconds := 0;
  Maps := 0;
  for k := 0 to E.DB.MapCount - 1 do
    with E.DB.Maps[k] do
    begin
      if (ClimbAttempts > 0) or (ClimbFinishes > 0) or (ClimbSeconds > 0) then Inc(Maps);
      Inc(Attempts, ClimbAttempts);
      Inc(Finishes, ClimbFinishes);
      Inc(Seconds, ClimbSeconds);
    end;
  Header(E, Slot, 'Climb server: ' + E.Match.MapName, LINE_W);
  Row(E, Slot, ['Attempts: ' + Num(Attempts), 'Finishes: ' + Num(Finishes), 'Time climbing: ' + FormatDuration(Seconds)],
    COLS3, CLR_ACTIVITY);
  Out(E, Slot, 'Maps with climb activity: ' + Num(Maps) + '  |  !mapstats [map]  !climbtop  !recent', CLR_HINT);
end;

procedure CmdClimbSetMap(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray);
var
  M, k: LongInt;
  What, Value, MapText, Msg: AnsiString;
begin
  { /climb_ranked alone: which maps give points }
  if (Cmd = 'climb_ranked') and (Length(W) = 1) then
  begin
    if E.Cfg.ClimbRankedMarked then
      Out(E, Slot, Format('[Climb] RankedMaps = marked: only the %d map(s) marked here give points (!rankedmaps).',
        [E.ClimbRankedCount]), CLR_HINT)
    else
      Out(E, Slot, Format('[Climb] RankedMaps = all: every map but a broken one gives points; %d map(s) marked for ' +
        'RankedMaps = marked.', [E.ClimbRankedCount]), CLR_HINT);
    Out(E, Slot, 'Usage: /climb_ranked <map> on|off', CLR_HINT);
    Exit;
  end;
  if Length(W) < 3 then
  begin
    if Cmd = 'climb_type' then
      Out(E, Slot, 'Usage: /climb_type <map> normal|nade|coop|broken', CLR_WARN)
    else if Cmd = 'climb_ranked' then
      Out(E, Slot, 'Usage: /climb_ranked <map> on|off', CLR_WARN)
    else
      Out(E, Slot, 'Usage: /climb_tier <map> <0-6>  (0 = not rated, 1 Easy ... 6 Godlike)', CLR_WARN);
    Exit;
  end;
  MapText := '';
  for k := 1 to High(W) - 1 do
    MapText := Trim(MapText + ' ' + W[k]);
  M := ExactMapOrSay(E, Slot, MapText);
  if M < 0 then
    Exit;
  Value := LowerCase(W[High(W)]);
  if Cmd = 'climb_type' then
    What := 'kind'
  else if Cmd = 'climb_ranked' then
  begin
    What := 'ranked';
    if Value = 'yes' then
      Value := 'on'
    else if Value = 'no' then
      Value := 'off';
  end
  else
    What := 'tier';
  { the same decision as on the website, with the words of the game }
  if not E.ClimbWebMapDecision(What, E.DB.Maps[M].MapName, Value, Msg) then
  begin
    if What = 'kind' then
      Out(E, Slot, 'The kind is normal, nade, coop or broken (not playable: the random picks skip it).', CLR_WARN)
    else if What = 'ranked' then
      Out(E, Slot, 'on = the map gives points with [Climb] RankedMaps = marked, off = it does not.', CLR_WARN)
    else
      Out(E, Slot, 'The difficulty is 0 (not rated) to 6.', CLR_WARN);
    Exit;
  end;
  if What = 'kind' then
    MapText := '%s is a ' + ClimbTypeName(E.DB.Maps[M].ClimbType) + ' map now.'
  else if What = 'tier' then
    MapText := '%s: difficulty ' + ClimbTierName(E.DB.Maps[M].ClimbTier) + '.'
  else if not E.Cfg.ClimbRankedMarked then
  begin
    if E.DB.Maps[M].ClimbRanked = 1 then
      MapText := '%s is marked: it gives points with RankedMaps = marked (now all: every map but a broken one does).'
    else
      MapText := '%s is not marked: no points with RankedMaps = marked (now all: every map but a broken one gives them).';
  end
  else if E.DB.Maps[M].ClimbRanked = 0 then
    MapText := '%s gives no points now.'
  else if E.DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN then
    MapText := '%s is marked, but gives points only once it is no longer broken (/climb_type).'
  else
    MapText := '%s gives points now.';
  Out(E, Slot, Format(MapText, [E.DB.Maps[M].MapName]), CLR_GOOD);
end;
