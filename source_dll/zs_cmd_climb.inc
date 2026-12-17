{ zs_commands: the climb commands ([Climb], zs_engine_climb.inc, zs_climb)

  !top [pure|save] [map] [page]   the times of a map (on a climb server with TopCommand = map; the
                                  ranking of the points is !toppoints then)
  !wr [map]                       the record of a map in every mode
  !pb [save] [p]                  a player's best time on the map that runs
  !mode [pure|save]               the mode to climb in (a change starts over)
  !s (!save), !l (!load), !prev   SAVE: save where you stand, back to the last save, to the one before
  !mapinfo [map]                  the climb numbers of a map
  !climb [p] (!cstats)            a player's runs, finishes and records over all maps
  !r (!reset)                     start again, as R does
  /climb_type map* normal|nade|coop, /climb_tier map* 0-6, /climb_mintime map* seconds*   (admins)
  /climb_pending [page], /climb_run id*, /climb_approve id*, /climb_reject id* [reason],
  /climb_delrun id*                                         (admins: the runs that wait for a check)
  !climbtop [save] [page] (!ctop)  the players by the points of their climb times
  !cmaps [page], !unbeaten [page]  the climb maps played here; those nobody finished in PURE mode
  !recent [page]                   the last runs that set a personal best
  /climb_cp add [radius] | del <n> | list | clear   (admins: the checkpoints of the map that runs)
  !coop [run]                      the chain of the flag on a coop map now, or the parts of a coop run
  !race [wr|pb|off]                a marker where the record (or your best) was at this moment of your run
  !trail [wr|pb|off]               dots along the way of the record (or your best)
  /climb_ghost [on|off]            (admins: a dummy bot runs the record of the map over and over)
  !topruns [pure|save|coop] [map] [page]   every saved run of a map, the fastest first (a player can
                                   be on it more than once: every timed finish is saved)
  !topme [pure|save|coop] [p] [page]       (TopCommand = map; !mytimes always) the saved runs of a
                                   player (you without p) on the map that runs, with his best and place }

const
  CLIMB_TOP_COLS: array[0..5] of LongInt = (5, 26, 13, 12, 14, 30);
  CLIMB_RUNS_COLS: array[0..5] of LongInt = (5, 24, 14, 12, 9, 18);
  CLIMB_ME_COLS: array[0..4] of LongInt = (5, 14, 13, 9, 18);
  CLIMB_PENDING_COLS: array[0..6] of LongInt = (8, 22, 6, 18, 11, 22, 13);
  CLIMB_RANK_COLS: array[0..5] of LongInt = (6, 26, 12, 14, 12, 30);
  CLIMB_MAPS_COLS: array[0..5] of LongInt = (24, 12, 12, 22, 10, 20);
  CLIMB_RECENT_COLS: array[0..5] of LongInt = (8, 22, 6, 20, 12, 32);

function ClimbModeName(Mode: LongInt): AnsiString;
begin
  Result := ClimbModeTitle(Mode);
end;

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

{ COOP: the squads of a map, best first - one line a run }
function ClimbRouteNote(CR: PClimbRunRec): AnsiString;
begin
  Result := '';
  if CR = nil then Exit;
  Result := ClimbFlagsText(ClimbDisplayFlags(CR^.Flags, CR^.Status) and not (CRF_WR or CRF_REVIEW));
  if Result <> '' then Result := ' [' + Result + ']';
end;

{ 7.9.0 (audit CMD-22): what the marks after a time mean, said under every list that showed one }
procedure ClimbMarksLegend(E: TZSEngine; Slot: LongInt; Pending, Replaced: Boolean);
begin
  if Pending and Replaced then
    Out(E, Slot, '? = waits for a check, ~ = replaced while waiting.', CLR_HINT)
  else if Pending then
    Out(E, Slot, '? = waits for a check.', CLR_HINT)
  else if Replaced then
    Out(E, Slot, '~ = replaced while waiting.', CLR_HINT);
end;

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
    Out(E, Slot, Format('Nobody has finished %s yet (%s).', [Map, ClimbModeName(Mode)]), CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Lead := E.DB.Climb[Board[0]]^.BestTicks;
  Viewer := ClimbViewerId(E, Slot);
  Marked := False;
  Header(E, Slot, Format('Top Times: %s - %s [Page %d/%d] (%d finished)', [Map, ClimbModeName(Mode), Page, Pages, Count]),
    LINE_W);
  Row(E, Slot, ['#', 'Player', 'Time', 'Gap', 'Finished/Runs', 'Set on'], CLIMB_TOP_COLS, CLR_SUBHEADER);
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
    { 7.9.0 (audit CMD-19): 0 and a number below it are the first page, as on the other lists, not a map }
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
    Out(E, Slot, Format('No saved run of %s yet (%s).', [Map, ClimbModeName(Mode)]), CLR_HEADER);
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
  Header(E, Slot, Format('All Runs: %s - %s [Page %d/%d] (%s)', [Map, ClimbModeName(Mode), Page, Pages, Count]), LINE_W);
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
      Out(E, Slot, Format('%s has not finished %s yet in %s mode (%d attempts).', [Name, Map, ClimbModeName(Mode),
        E.DB.Climb[Rec]^.Attempts]), CLR_HINT)
    else
      Out(E, Slot, Format('%s has not climbed %s yet in %s mode.', [Name, Map, ClimbModeName(Mode)]), CLR_HINT);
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
  Header(E, Slot, Format('Times of %s on %s - %s', [Clip(Name, 24), Map, ClimbModeName(Mode)]), LINE_W);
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

{ 7.15.0 (CMD-ZS-02, IDEA-06): !mytimes recent [pure|save|coop] - the typical time of the player on the map that runs:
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
      Line := Format('%s  %s  by %s  (%s, %d squad(s))', [ClimbModeName(Mode), FormatClimbTicks(R^.BestTicks), Clip(Who, 50),
        DateText(R^.BestDate, 'yyyy-mm-dd'), E.CoopPlaces(Board)[Length(Board)]]);
    end
    else
    begin
      Line := Format('%s  %s  by %s  (%s, %d finished)', [ClimbModeName(Mode), FormatClimbTicks(R^.BestTicks),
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
      Out(E, Slot, Format('%s has not finished %s yet in %s mode (%d attempts).', [Name, Map, ClimbModeName(Mode),
        E.DB.Climb[k]^.Attempts]), CLR_HINT)
    else
      Out(E, Slot, Format('%s has not climbed %s yet in %s mode.', [Name, Map, ClimbModeName(Mode)]), CLR_HINT);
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
  Header(E, Slot, Format('Personal Best: %s on %s - %s', [Name, Map, ClimbModeName(Mode)]), LINE_W);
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
  { the players with an attempt or a time in PURE, as the map's page counts them (7.5.0) }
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
    Out(E, Slot, Format('Suggested difficulty: %s (%s runs to one finish, %d players tried); the points use %s.',
      [ClimbTierName(Sug), FloatStr(Per, 1), Triers, ClimbTierName(E.ClimbTierOf(M))]), CLR_HINT)
  else
    Out(E, Slot, Format('No suggested difficulty yet (%d of 5 players tried); the points use %s.', [Triers,
      ClimbTierName(E.ClimbTierOf(M))]), CLR_HINT);
  if E.Match.MapName = Map then
    Out(E, Slot, Format('Checkpoints: %d', [E.ClimbZoneCount]), CLR_HINT);
end;

{ the place of an account in the climb ranking of a mode (1 = best), 0 = no points }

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
  { 7.9.0 (audit CMD-09): the counts of the profile on the website (pages/player.php) - the maps finished in any mode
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
    'Mode now: ' + ClimbModeName(ClimbModeNow(E, Id))], COLS3, CLR_ACTIVITY);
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
  M, V, k, Old: LongInt;
  Low, MapText: AnsiString;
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
  M := FindMapText(E, MapText);
  if M < 0 then
  begin
    Out(E, Slot, Format('No map "%s" in the statistics yet (it gets there when it is played).', [Clip(MapText, 40)]), CLR_WARN);
    Exit;
  end;
  Low := LowerCase(W[High(W)]);
  if Cmd = 'climb_type' then
  begin
    if Low = 'normal' then
      V := CLIMB_TYPE_NORMAL
    else if Low = 'nade' then
      V := CLIMB_TYPE_NADE
    else if Low = 'coop' then
      V := CLIMB_TYPE_COOP
    else if Low = 'broken' then
      V := CLIMB_TYPE_BROKEN
    else
    begin
      Out(E, Slot, 'The kind is normal, nade, coop or broken (not playable: the random picks skip it).', CLR_WARN);
      Exit;
    end;
    Old := E.DB.Maps[M].ClimbType;
    E.DB.Maps[M].ClimbType := V;
    { a broken map gives no points (7.5.0) }
    if (Old = CLIMB_TYPE_BROKEN) <> (V = CLIMB_TYPE_BROKEN) then
      E.ClimbRankedChanged;
    Out(E, Slot, Format('%s is a %s map now.', [E.DB.Maps[M].MapName, ClimbTypeName(V)]), CLR_GOOD);
  end
  else if Cmd = 'climb_ranked' then
  begin
    if (Low = 'on') or (Low = '1') or (Low = 'yes') then
      V := 1
    else if (Low = 'off') or (Low = '0') or (Low = 'no') then
      V := 0
    else
    begin
      Out(E, Slot, 'on = the map gives points with [Climb] RankedMaps = marked, off = it does not.', CLR_WARN);
      Exit;
    end;
    if E.DB.Maps[M].ClimbRanked <> V then
    begin
      E.DB.Maps[M].ClimbRanked := V;
      E.ClimbRankedChanged;
    end;
    if not E.Cfg.ClimbRankedMarked then
    begin
      if V = 1 then
        MapText := '%s is marked: it gives points with RankedMaps = marked (now all: every map but a broken one does).'
      else
        MapText := '%s is not marked: no points with RankedMaps = marked (now all: every map but a broken one gives them).';
    end
    else if V = 0 then
      MapText := '%s gives no points now.'
    else if E.DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN then
      MapText := '%s is marked, but gives points only once it is no longer broken (/climb_type).'
    else
      MapText := '%s gives points now.';
    Out(E, Slot, Format(MapText, [E.DB.Maps[M].MapName]), CLR_GOOD);
  end
  else
  begin
    V := StrToIntDef(Low, -1);
    if (V < 0) or (V > 6) then
    begin
      Out(E, Slot, 'The difficulty is 0 (not rated) to 6.', CLR_WARN);
      Exit;
    end;
    E.DB.Maps[M].ClimbTier := V;
    E.ClimbRescoreMap(E.DB.Maps[M].MapName);
    Out(E, Slot, Format('%s: difficulty %s.', [E.DB.Maps[M].MapName, ClimbTierName(V)]), CLR_GOOD);
  end;
  { as a decision of the website: also a map that does not run reaches the next part of the copy }
  E.ClimbMapChanged(M);
end;

{ accounts in the order of the climb rankings (7.9.0, audit CMD-02: ClimbBefore - the points to a millionth, the records
  of the mode, the account number - the order of the website, so every list and place agrees; a shell sort: no
  quadratic time on many accounts, and the order is total, so it does not matter that it is not stable) }
procedure ClimbSortByPoints(var Ids: TIntArray; var Pts: array of Double; var Recs: TIntArray; n: LongInt);
var
  Keys: array of Int64;
  Tag: TIntArray;
  Old: array of Double;
  i: LongInt;
begin
  { review PP-05: each key once (ClimbSortAccounts), not at every comparison; the points follow their accounts }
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

{ Mark (7.9.0): a place to show - its page when Page is 0 - and to mark with <*>; a place past the end is the last }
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
    { 7.9.0 (audit CMD-25): the mode that has none, when it is not PURE }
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
  Header(E, Slot, Format('Climb Ranking - %s [Page %d/%d] (%d players)', [ClimbModeName(Mode), Page, Pages, n]), LINE_W);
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

{ 7.9.0: on a climb server that does not count combat (CountCombatStats = 0) the ranking of the points is the climb
  ranking (PURE), as on the website: !toppoints, !topp, !topi, !topid and !topme - and !top where TopCommand = points
  leaves !top to the ranking - list and place the climb points. The points of combat do not move there, so their
  ranking showed a player or two with numbers that meant nothing. With CountCombatStats = 1 they keep the ranking of
  combat, and the climb ranking is !climbtop. A list of metrics (!toppoints kills) stays !topby, as everywhere. }
function ClimbPointsCommand(E: TZSEngine; Slot: LongInt; const Cmd, Arg, Rest: AnsiString; Admin: Boolean): Boolean;
var
  Idx, N: LongInt;

  { the place of a profile on the PURE ranking, as the list counts it (the order of ClimbAccountRank and of the
    website: the points, the records, the account number); 0 = none }
  function PlaceOf(Index: LongInt): LongInt;
  var
    Ids: TIntArray;
    Pts: TClimbScores;
    k, Count: LongInt;
  begin
    Result := 0;
    Count := ClimbRankOrder(E, CLIMB_PURE, Ids, Pts);
    for k := 0 to Count - 1 do
      if Ids[k] = E.DB.Profiles[Index]^.ID then
        Exit(k + 1);
  end;

  procedure Around(Index: LongInt; const Missing: AnsiString);
  var
    Place: LongInt;
  begin
    Place := PlaceOf(Index);
    if Place > 0 then
      ClimbRankList(E, Slot, CLIMB_PURE, 0, Place)
    else
      Out(E, Slot, Missing, CLR_WARN);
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
    { a whole number is a page: 0 and below the first, one too big the last (audit CMD-19) }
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
    { !topme <player> is the place of that player, as !top <player> (audit CMD-18) }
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
    { !topid [slot]: the player in that slot, else the caller; #id is an account, any other text no slot (CMD-18) }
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

{ NearMap: the page of that map; Mark (7.9.0): the page of that place when Page is 0 (!topmapsi), a place past the end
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
  { 7.9.0 (review of CMD-20): the order in words, not the key it was asked by }
  if (Mode < 0) and Asc then
    OrderText := 'fewest caps first'
  else if Mode < 0 then
    OrderText := 'most caps first'
  else if Asc then
    OrderText := 'fastest ' + ClimbModeTitle(Mode) + ' WR first'
  else
    OrderText := 'slowest ' + ClimbModeTitle(Mode) + ' WR first';
  Header(E,Slot,Format('Top Climb Maps - %s [Page %d/%d]',[OrderText,Page,Pages]),LINE_W);
  Row(E,Slot,['#','Map','Caps','PURE WR','SAVE WR','COOP WR'],Widths,CLR_SUBHEADER);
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
  Out(E,Slot,'WR = approved time. !topmapsby capsasc | capsdesc | timeasc | timedesc',CLR_HINT);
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
      Row(E, Slot, ['#' + IntToStr(CR^.RunId), Clip(CR^.MapName, 20), ClimbModeName(CR^.Mode), Clip(CR^.PlayerName, 18),
        FormatClimbTicks(CR^.Ticks), Note + ClimbRouteNote(CR)], CLIMB_RECENT_COLS, CLR_TOP1)
    else
      Row(E, Slot, ['#' + IntToStr(CR^.RunId), Clip(CR^.MapName, 20), ClimbModeName(CR^.Mode), Clip(CR^.PlayerName, 18),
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
    Row(E, Slot, ['#' + IntToStr(CR^.RunId), Clip(CR^.MapName, 20), ClimbModeName(CR^.Mode), Clip(CR^.PlayerName, 16),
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
    'Mode: ' + ClimbModeName(CR^.Mode)], COLS3, CLR_SUBHEADER);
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
    RunId := StrToIntDef(Trim(StringReplace(W[1], '#', '', [])), 0)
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

{ !race, !trail [wr|pb|off]: alone it turns the record on, or off when it is on }
procedure CmdClimbRace(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray);
var
  Sub, What: AnsiString;
  Now, Kind: LongInt;
begin
  { 7.9.0 (audit CMD-23): the marker and the trail are drawn for a player in the game }
  if not E.SlotValid(Slot) then
  begin
    Out(E, Slot, Format('!%s is for players on the server.', [Cmd]), CLR_WARN);
    Exit;
  end;
  if Cmd = 'race' then
    Now := E.ClimbRaceKind(Slot)
  else
    Now := E.ClimbTrailKind(Slot);
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = 'wr') or (Sub = 'record') then
    Kind := RACE_WR
  else if (Sub = 'pb') or (Sub = 'best') then
    Kind := RACE_PB
  else if Sub = 'off' then
    Kind := 0
  else if Sub = '' then
  begin
    if Now = 0 then
      Kind := RACE_WR
    else
      Kind := 0;
  end
  else
  begin
    Out(E, Slot, Format('Usage: !%s [wr|pb|off]', [Cmd]), CLR_WARN);
    Exit;
  end;
  if Kind = RACE_PB then
    What := 'your best'
  else
    What := 'the record';
  if Cmd = 'race' then
  begin
    E.ClimbRaceSet(Slot, Kind);
    if Kind = 0 then
      Out(E, Slot, 'Race marker off.', CLR_GOOD)
    { in PURE mode without a replay the engine said that the marker shows once there is one: no second line }
    else if (E.ClimbModeOf(Slot) <> CLIMB_PURE) or E.ClimbRaceHasReplay(Slot, Kind) then
    begin
      if Kind = RACE_PB then
        Sub := 'PB'
      else
        Sub := 'WR';
      Out(E, Slot, Format('Race marker on: "%s" shows where %s was at this moment of your run (PURE mode). !race off.',
        [Sub, What]), CLR_GOOD);
    end;
  end
  else
  begin
    E.ClimbTrailSet(Slot, Kind);
    if Kind = 0 then
      Out(E, Slot, 'Trail off.', CLR_GOOD)
    else if not E.ClimbRaceHasReplay(Slot, Kind) then
      Out(E, Slot, Format('No replay of %s on this map yet: the trail shows once there is one (!trail off).', [What]),
        CLR_HINT)
    else
      Out(E, Slot, Format('Trail on: dots along the way of %s. !trail off.', [What]), CLR_GOOD);
  end;
end;

{ !replay [wr|pb|#run|player] [save], !replay stop|pause: a bot runs a replay of this map for the player,
  over and over, his line on the HUD shows the time of the replay and the keys it presses }
procedure CmdClimbReplay(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub, Who, Msg, What: AnsiString;
  Run, Idx, k, Mode, i: LongInt;
  Board: TIntArray;
begin
  if Slot <= 0 then
  begin
    Out(E, Slot, 'Only a player in the game watches a replay.', CLR_WARN);
    Exit;
  end;
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = 'stop') or (Sub = 'off') then
  begin
    if E.ClimbReplayOwner = Slot then
    begin
      E.ClimbReplayStop(Slot, False);
      Out(E, Slot, 'Replay off.', CLR_GOOD);
    end
    else
      Out(E, Slot, 'You watch no replay.', CLR_HINT);
    Exit;
  end;
  if (Sub = 'pause') or (Sub = 'restart') then
  begin
    E.ClimbReplayControl(Slot, Sub);
    Exit;
  end;
  Mode := CLIMB_PURE;
  Who := '';
  for i := 1 to High(W) do
    if SameText(W[i], 'save') then
      Mode := CLIMB_SAVE
    else if SameText(W[i], 'pure') then
      Mode := CLIMB_PURE
    else
      Who := Trim(Who + ' ' + W[i]);
  Run := 0;
  What := '';
  if (Who = '') or SameText(Who, 'wr') or SameText(Who, 'record') then
  begin
    Board := E.DB.Climb.Board(E.Match.MapName, Mode);
    if Length(Board) > 0 then
      Run := E.DB.Climb[Board[0]]^.BestRun;
    What := 'the record';
  end
  else if (Who[1] = '#') and (StrToIntDef(Copy(Who, 2, 12), 0) > 0) then
  begin
    Run := StrToIntDef(Copy(Who, 2, 12), 0);
    What := 'run ' + Who;
  end
  else
  begin
    if SameText(Who, 'pb') or SameText(Who, 'best') then
      Idx := ViewerIndex(E, Slot)
    else
      Idx := FindProfileText(E, Who, Slot);
    if not E.DB.Valid(Idx) then
    begin
      NotFound(E, Slot);
      Exit;
    end;
    k := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, Mode, E.Match.MapName);
    if (k >= 0) and ClimbCounts(E.DB.Climb[k]^) then
      Run := E.DB.Climb[k]^.BestRun;
    What := 'the best of ' + E.DB.Profiles[Idx]^.ActiveName;
  end;
  if Run <= 0 then
  begin
    Out(E, Slot, Format('No replay of %s on this map (%s).', [What, ClimbModeName(Mode)]), CLR_HINT);
    Exit;
  end;
  if not E.ClimbReplayStart(Slot, Run, REPLAY_LOOP, Msg) then
  begin
    Out(E, Slot, Msg, CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Format('Replay of %s (run #%d) requested. Controls: !watch, !replay pause|restart|stop.', [What, Run]), CLR_GOOD);
end;

{ !ghost [pb|wr|off]: a bot runs a replay along your own runs - it starts with your first move and is back at
  the start when you start again: race your best (or the record) in the game }
procedure CmdClimbRaceGhost(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub, Msg, What: AnsiString;
  Run, Idx, k, Kind: LongInt;
  Board: TIntArray;
begin
  Kind := RACE_PB;
  if Slot <= 0 then
  begin
    Out(E, Slot, 'Only a player races a ghost.', CLR_WARN);
    Exit;
  end;
  Sub := 'pb';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = 'off') or (Sub = 'stop') then
  begin
    if E.ClimbReplayOwner = Slot then
    begin
      E.ClimbReplayStop(Slot, False);
      Out(E, Slot, 'Your ghost is off.', CLR_GOOD);
    end
    else
      Out(E, Slot, 'You race no ghost.', CLR_HINT);
    Exit;
  end;
  Run := 0;
  if (Sub = 'wr') or (Sub = 'record') then
  begin
    Kind := RACE_WR;
    Board := E.DB.Climb.Board(E.Match.MapName, CLIMB_PURE);
    if Length(Board) > 0 then
      Run := E.DB.Climb[Board[0]]^.BestRun;
    What := 'the record';
  end
  else if (Sub = 'pb') or (Sub = 'best') then
  begin
    Idx := ViewerIndex(E, Slot);
    if E.DB.Valid(Idx) then
    begin
      k := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, CLIMB_PURE, E.Match.MapName);
      if (k >= 0) and ClimbCounts(E.DB.Climb[k]^) then
        Run := E.DB.Climb[k]^.BestRun;
    end;
    What := 'your best';
  end
  else
  begin
    Out(E, Slot, 'Usage: !ghost [pb|wr|off]', CLR_WARN);
    Exit;
  end;
  if Run <= 0 then
  begin
    Out(E, Slot, Format('No replay of %s on this map yet (PURE).', [What]), CLR_HINT);
    Exit;
  end;
  if not E.ClimbReplayStart(Slot, Run, REPLAY_RACE, Msg, Kind) then
  begin
    Out(E, Slot, Msg, CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Format('Ghost of %s (run #%d) requested. Move to start and press R to reset. !ghost off.', [What, Run]), CLR_GOOD);
end;

procedure CmdClimbGhost(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub: AnsiString;
begin
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if Sub = 'on' then
    E.ClimbGhostSet(True)
  else if Sub = 'off' then
    E.ClimbGhostSet(False)
  else if Sub <> '' then
  begin
    Out(E, Slot, 'Usage: /climb_ghost [on|off]', CLR_WARN);
    Exit;
  end;
  if E.ClimbGhostWanted then
    Out(E, Slot, 'The ghost is on: a dummy bot runs the PURE record of every map that has its replay (not on nade maps). ' +
      'Until settings.ini is read again ([Climb] Ghost).', CLR_GOOD)
  else
    Out(E, Slot, 'The ghost is off.', CLR_GOOD);
end;

{ /climb_hud [preview]: the layers, places and sizes of the texts of a climber, and with preview a sample
  of each on the admin's screen for NoteSeconds - to tune [HUD] / [Climb] Timer* / Note* without a run }
procedure CmdClimbHud(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Layout, Notes: AnsiString;

  { a scale with three decimals and a dot, whatever the locale }
  function Sc(V: Single): AnsiString;
  var
    M: LongInt;
  begin
    M := Round(V * 1000);
    Result := Format('%d.%.3d', [M div 1000, M mod 1000]);
  end;

begin
  if E.Cfg.ClimbHudSplit then
    Layout := 'split'
  else
    Layout := 'in the line';
  if E.Cfg.ClimbNotes then
    Notes := 'on'
  else
    Notes := 'off';
  Out(E, Slot, Format('HUD line: layer %d at %d,%d scale %s; running time (%s): layer %d at %d,%d scale %s',
    [E.Cfg.HudLayer, E.Cfg.HudX, E.Cfg.HudY, Sc(E.Cfg.HudScale), Layout, E.Cfg.ClimbTimerLayer, E.Cfg.ClimbTimerX,
    E.Cfg.ClimbTimerY, Sc(E.Cfg.ClimbTimerScale)]), CLR_HINT);
  Out(E, Slot, Format('notes in the middle: %s, layers %d-%d, y %d, scale %s, %d s; race marker layer %d, trail %d-%d',
    [Notes, E.Cfg.ClimbNoteLayer, E.Cfg.ClimbNoteLayer + 1, E.Cfg.ClimbNoteY, Sc(E.Cfg.ClimbNoteScale),
    E.Cfg.ClimbNoteSeconds, E.Cfg.ClimbWtLayer, E.Cfg.ClimbWtLayer + 1, E.Cfg.ClimbWtLayer + E.Cfg.ClimbTrailPoints]),
    CLR_HINT);
  if (Length(W) < 2) or not SameText(W[1], 'preview') then
  begin
    Out(E, Slot, '/climb_hud preview shows a sample of every text on your screen.', CLR_HINT);
    Exit;
  end;
  if Slot <= 0 then
  begin
    Out(E, Slot, 'The preview is for a player in the game.', CLR_WARN);
    Exit;
  end;
  if not E.ClimbOn then
  begin
    Out(E, Slot, 'This is no climb server.', CLR_WARN);
    Exit;
  end;
  E.ClimbHudPreview(Slot);
  if not E.Cfg.ClimbNotes then
    Out(E, Slot, 'The notes in the middle are off ([Climb] Notes = 0).', CLR_HINT);
end;

{ 7.13.0: !showtele (the points of the tele objects for 30 s, again: hidden) and !tplist (their places, 160 letters
  a line: zs_tele.TeleListLines) }
procedure CmdTele(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; Admin: Boolean);
var
  Lines: TStringArray;
  k, Color: LongInt;
  T: AnsiString;
begin
  if Cmd = 'showtele' then
  begin
    T := E.TeleShow(Slot, Admin, Color);
    Out(E, Slot, T, Color);
    Exit;
  end;
  if not E.TeleList(Slot, Admin, Lines) then
  begin
    Out(E, Slot, Lines[0], CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Lines[0], CLR_HINT);
  for k := 1 to High(Lines) do
    Out(E, Slot, Lines[k], WHITE);
end;

procedure CmdClimbCp(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub, Msg: AnsiString;
  k: LongInt;
begin
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = '') or (Sub = 'list') then
  begin
    Header(E, Slot, Format('Checkpoints of %s (%d)', [E.Match.MapName, E.ClimbZoneCount]), LINE_W);
    for k := 0 to E.ClimbZoneCount - 1 do
      Out(E, Slot, E.ClimbZoneText(k), CLR_ACTIVITY);
    Out(E, Slot, '/climb_cp add [radius] where you stand, /climb_cp del <n>, /climb_cp clear. A run passes them in this order.',
      CLR_HINT);
    Exit;
  end;
  if (Sub <> 'add') and (Sub <> 'del') and (Sub <> 'clear') then
  begin
    Out(E, Slot, 'Usage: /climb_cp add [radius] | del <n> | list | clear', CLR_WARN);
    Exit;
  end;
  if Length(W) > 2 then
    k := StrToIntDef(W[2], 0)
  else
    k := 0;
  if E.ClimbZoneEdit(Slot, Sub, k, Msg) then
    Out(E, Slot, Msg, CLR_GOOD)
  else
    Out(E, Slot, Msg, CLR_WARN);
end;

function ClimbAdminName(E: TZSEngine; Slot: LongInt): AnsiString;
begin
  if (Slot >= 1) and (Slot <= MAX_PLAYERS) then
    Result := E.Live[Slot].Name
  else
    Result := 'console';
end;

{ 7.14.0 (CMD-ZS-07): /climb_pending age - how long the runs wait (the oldest first) and how many have a replay }
procedure ClimbPendingAge(E: TZSEngine; Slot: LongInt);
var
  Ids: TIntArray;
  k, Day, Older, Rep: LongInt;
  CR: PClimbRunRec;
  Age, Oldest: Double;
  Clr: LongInt;
  First: AnsiString;
begin
  Ids := E.DB.Climb.PendingRuns;
  if Length(Ids) = 0 then
  begin
    Out(E, Slot, 'No climb run waits for a check.', CLR_GOOD);
    Exit;
  end;
  Day := 0;
  Older := 0;
  Rep := 0;
  Oldest := -1;
  First := '';
  for k := 0 to High(Ids) do
  begin
    CR := E.DB.Climb.Run(Ids[k]);
    if CR = nil then
      Continue;
    Age := Max(0.0, Now - CR^.Date);
    if Age <= 1 then
      Inc(Day)
    else
      Inc(Older);
    if CR^.Replay then
      Inc(Rep);
    if Age > Oldest then
    begin
      Oldest := Age;
      First := Format('#%d %s', [CR^.RunId, Clip(CR^.MapName, 20)]);
    end;
  end;
  if Older > 0 then
    Clr := CLR_WARN
  else
    Clr := CLR_GOOD;
  Out(E, Slot, Format('Waiting %d | up to 24 h %d | older %d | oldest %s (%s) | replay %d/%d',
    [Length(Ids), Day, Older, FormatDurationShort(Round(Max(0.0, Oldest) * 86400)), First, Rep, Length(Ids)]),
    Clr);
  Out(E, Slot, 'Replay = its file was written, not checked. /climb_pending lists the runs.', CLR_HINT);
end;

{ 7.14.0 (CMD-ZS-06): !mapinfo attempts [map] - what an attempt is, and why there are fewer of them than restarts }
procedure CmdClimbMapAttempts(E: TZSEngine; Slot: LongInt; const Rest: AnsiString);
var
  Map, PerMin, Dist: AnsiString;
  M: LongInt;
begin
  if not ClimbMapOf(E, Slot, Rest, Map) then
    Exit;
  M := E.DB.FindMap(Map, False);
  Header(E, Slot, 'Climb attempts: ' + Map, LINE_W);
  if M >= 0 then
    Out(E, Slot, Format('Attempts %d | finishes %d | restarts (R) %d', [E.DB.Maps[M].ClimbAttempts,
      E.DB.Maps[M].ClimbFinishes, E.DB.Maps[M].ClimbResets]), WHITE);
  if E.Cfg.ClimbAttemptsPerMinute > 0 then
    PerMin := Format('at most %d a minute', [E.Cfg.ClimbAttemptsPerMinute])
  else
    PerMin := 'no limit a minute';
  if E.Cfg.ClimbAttemptMinDistance > 0 then
    Dist := Format(' or %d px from the start', [E.Cfg.ClimbAttemptMinDistance])
  else
    Dist := '';
  Out(E, Slot, Format('An attempt: after %d s%s | %s | a finish always counts', [E.Cfg.ClimbAttemptMinSeconds, Dist,
    PerMin]), CLR_HINT);
  Out(E, Slot, 'A quick R adds a restart, not an attempt.', CLR_HINT);
end;

{ 7.14.0 (CMD-ZS-04): !routeinfo - the checkpoints and the tele set of this map now, and whether your best PURE (or
  SAVE) time was made on them, so whether the times compare }
procedure CmdRouteInfo(E: TZSEngine; Slot: LongInt);
var
  Map, State, Tele, Route, Diff: AnsiString;
  SetId, Idx, Place, Mode: LongInt;
  T: PClimbTime;
  R: PClimbRunRec;
begin
  Map := E.Match.MapName;
  if Map = '' then
  begin
    Out(E, Slot, 'No map.', CLR_WARN);
    Exit;
  end;
  E.TeleMapInfo(Map, SetId, State);
  if SetId > 0 then
    Tele := Format('tele set #%d (%s)', [SetId, State])
  else
    Tele := 'no tele set';
  Route := E.ClimbRouteNow;
  Out(E, Slot, Format('%s: %d checkpoint(s) | %s', [Map, E.ClimbZoneCount, Tele]), WHITE);
  Idx := E.Identity.ProfileIndex(Slot);
  if not E.DB.Valid(Idx) then
    Exit;
  R := nil;
  Mode := CLIMB_PURE;
  repeat
    Place := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, Mode, Map);
    if Place >= 0 then
    begin
      T := E.DB.Climb[Place];
      if (T <> nil) and (T^.BestRun > 0) then
        R := E.DB.Climb.Run(T^.BestRun);
    end;
    if (R <> nil) or (Mode = CLIMB_SAVE) then
      Break;
    Mode := CLIMB_SAVE;
  until False;
  if R = nil then
  begin
    Out(E, Slot, 'You have no time here yet.', CLR_HINT);
    Exit;
  end;
  Diff := '';
  if (R^.RouteId = '') or (R^.RouteId = 'mixed') or (R^.RouteId <> Route) then
    Diff := 'checkpoints';
  if R^.TeleSet <> SetId then
  begin
    if Diff <> '' then
      Diff := Diff + ' and ';
    Diff := Diff + 'tele set';
  end;
  if Diff = '' then
    Out(E, Slot, Format('Your %s best (run #%d): same route - the times compare.', [ClimbModeTitle(Mode), R^.RunId]),
      CLR_GOOD)
  else
    Out(E, Slot, Format('Your %s best (run #%d) had other %s - compare with care.', [ClimbModeTitle(Mode), R^.RunId,
      Diff]), CLR_WARN);
end;

{ 7.14.0 (CMD-ZS-05): !coopme <run> <run> - your part of two approved COOP runs of one map }
procedure CmdCoopMe(E: TZSEngine; Slot: LongInt; const W: TStringArray);

  function RunArg(const S: AnsiString): PClimbRunRec;
  begin
    Result := E.DB.Climb.Run(StrToIntDef(StringReplace(S, '#', '', [rfReplaceAll]), 0));
  end;

  function MemberOf(R: PClimbRunRec; Id: LongInt): LongInt;
  var
    k: LongInt;
  begin
    Result := -1;
    for k := 0 to High(R^.Squad) do
      if R^.Squad[k].AccountId = Id then
        Exit(k);
  end;

var
  Idx, Me, A, B: LongInt;
  R1, R2: PClimbRunRec;
begin
  if Length(W) < 3 then
  begin
    Out(E, Slot, 'Usage: !coopme <run> <run>  (two approved COOP runs of one map, from !coop or the website)', CLR_WARN);
    Exit;
  end;
  Idx := E.Identity.ProfileIndex(Slot);
  if not E.DB.Valid(Idx) then
  begin
    Out(E, Slot, 'Statistics are off for this session.', CLR_WARN);
    Exit;
  end;
  Me := E.DB.Profiles[Idx]^.ID;
  R1 := RunArg(W[1]);
  R2 := RunArg(W[2]);
  if (R1 = nil) or (R2 = nil) then
  begin
    Out(E, Slot, 'There is no such run.', CLR_WARN);
    Exit;
  end;
  if (R1^.Mode <> CLIMB_COOP) or (R2^.Mode <> CLIMB_COOP) or (R1^.Status <> CLIMB_APPROVED) or
     (R2^.Status <> CLIMB_APPROVED) then
  begin
    Out(E, Slot, 'Both must be approved COOP runs.', CLR_WARN);
    Exit;
  end;
  if not SameText(R1^.MapName, R2^.MapName) then
  begin
    Out(E, Slot, 'The runs are on different maps.', CLR_WARN);
    Exit;
  end;
  A := MemberOf(R1, Me);
  B := MemberOf(R2, Me);
  if (A < 0) or (B < 0) then
  begin
    Out(E, Slot, 'You are not in both squads.', CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Format('COOP %s | #%d -> #%d | part %s%% -> %s%% | flag %s -> %s s | passes %d -> %d | time %s -> %s',
    [R1^.MapName, R1^.RunId, R2^.RunId, FloatStr(R1^.Squad[A].Share / 10, 1), FloatStr(R2^.Squad[B].Share / 10, 1),
     FloatStr(R1^.Squad[A].Holds / TICKS_PER_SECOND, 1), FloatStr(R2^.Squad[B].Holds / TICKS_PER_SECOND, 1),
     R1^.Squad[A].Passes, R2^.Squad[B].Passes, FormatClimbTicks(R1^.Ticks), FormatClimbTicks(R2^.Ticks)]), WHITE);
  if R1^.RouteId <> R2^.RouteId then
    Out(E, Slot, 'The checkpoints differ between the runs - compare with care.', CLR_HINT);
end;

procedure CmdClimbAdmin(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray);
var
  Id, M, k: LongInt;
  Msg, Reason, MapText: AnsiString;
begin
  if Cmd = 'climb_pending' then
  begin
    if (Length(W) > 1) and SameText(W[1], 'age') then
      ClimbPendingAge(E, Slot)
    else if Length(W) > 1 then
      ClimbPendingList(E, Slot, StrToIntDef(W[1], 1))
    else
      ClimbPendingList(E, Slot, 1);
    Exit;
  end;
  if Cmd = 'climb_mintime' then
  begin
    if Length(W) < 3 then
    begin
      Out(E, Slot, 'Usage: /climb_mintime <map> <seconds>  (a faster run waits for a check; 0 = none)', CLR_WARN);
      Exit;
    end;
    MapText := '';
    for k := 1 to High(W) - 1 do
      MapText := Trim(MapText + ' ' + W[k]);
    M := FindMapText(E, MapText);
    if M < 0 then
    begin
      Out(E, Slot, 'Usage: /climb_mintime <map> <seconds>  (a map of the statistics; 0 = none)', CLR_WARN);
      Exit;
    end;
    if E.ClimbWebMapDecision('mintime', E.DB.Maps[M].MapName, W[High(W)], Msg) then
      Out(E, Slot, Msg, CLR_GOOD)
    else
      Out(E, Slot, Msg, CLR_WARN);
    Exit;
  end;
  { ReviewSource = web: the runs are decided on the website (zs_climb_decisions) }
  if (E.Cfg.ClimbReviewSource = 1) and ((Cmd = 'climb_approve') or (Cmd = 'climb_reject') or (Cmd = 'climb_delrun')) then
  begin
    Out(E, Slot, 'The runs are decided on the website here ([Climb] ReviewSource = web).', CLR_WARN);
    Exit;
  end;
  if Length(W) < 2 then
  begin
    Out(E, Slot, Format('Usage: /%s <run>  (/climb_pending lists them)', [Cmd]), CLR_WARN);
    Exit;
  end;
  Id := StrToIntDef(StringReplace(W[1], '#', '', []), 0);
  if Cmd = 'climb_run' then
    CmdClimbRun(E, Slot, Id)
  else if Cmd = 'climb_delrun' then
  begin
    if E.ClimbDeleteRun(Id, ClimbAdminName(E, Slot), Msg) then
      Out(E, Slot, Msg, CLR_GOOD)
    else
      Out(E, Slot, Msg, CLR_WARN);
  end
  else
  begin
    Reason := '';
    for k := 2 to High(W) do
      Reason := Trim(Reason + ' ' + W[k]);
    if E.ClimbDecide(Id, Cmd = 'climb_approve', ClimbAdminName(E, Slot), Clip(Reason, 120), Msg) then
      Out(E, Slot, Msg, CLR_GOOD)
    else
      Out(E, Slot, Msg, CLR_WARN);
  end;
end;

{ True when Cmd is a climb command (and was answered) }
{ !zitro on a climb server: what a climber uses, each command with what it does, in the order a run
  needs them (the commands of every server: !zitro all) }
procedure CmdClimbHelp(E: TZSEngine; Slot: LongInt; Admin, Full: Boolean);
const
  { the column of the descriptions }
  UW = 32;
var
  Key, Save: AnsiString;
  Votes: TStringArray;

  procedure Item(const Cmd, What: AnsiString; Color: LongInt);
  begin
    Row(E, Slot, [Cmd, What], [UW], Color);
  end;

begin
  Header(E, Slot, 'ZitroStats ' + ZS_VERSION_STR + ' - climb commands', LINE_W);
  Out(E, Slot, 'A run starts with your first move and ends when you capture the flag. Time: m:ss.mmm', CLR_HINT);

  Section(E, Slot, 'Your run', LINE_W);
  Item('R (reload key)', 'start again at once; in SAVE mode back to your last save', WHITE);
  Item('!r', 'start over from the spawn (the saves go)', WHITE);
  Item('!mode [pure|save]', 'PURE = no saves (the records), SAVE = with saves; alone: switch', WHITE);
  { the key that saves too ([Climb] SaveKey) }
  if E.Cfg.ClimbSaveKey = 'throw' then
    Key := 'throw weapon key'
  else if E.Cfg.ClimbSaveKey = 'changeweapon' then
    Key := 'change weapon key'
  else if E.Cfg.ClimbSaveKey = 'flagthrow' then
    Key := 'flag throw key'
  else
    Key := '';
  Save := '!s';
  if Key <> '' then
    Save := '!s or the ' + Key;
  Item(Save, 'SAVE: save where you stand (on the ground, slow)', WHITE);
  Item('!l', 'SAVE: back to your last save (as R; hold R to start over)', WHITE);
  Item('!prev', 'SAVE: the last save goes, back to the one before', WHITE);
  Item('!race [wr|pb|off]', 'WR (or PB) in the world: where the record was at your time', WHITE);
  Item('!trail [wr|pb|off]', 'dots along the way of the record (or of your best)', WHITE);
  if E.Cfg.ClimbReplayBots > 0 then
  begin
    Item('!ghost [pb|wr|off]', 'a bot runs your best (or the record) along your runs', WHITE);
    Item('!replay [wr|pb|#run|p]', 'a bot replays a run of this map; !replay pause|restart|stop', WHITE);
    Item('!watch', 'switch to spectator to follow your theatre replay', WHITE);
  end;
  if E.Cfg.HudEnabled then Item('!hud', 'show or hide your line: mode, running time, best, record', WHITE);

  Section(E, Slot, 'Times and records', LINE_W);
  if E.Cfg.ClimbTopCommand then
    Item('!top [save|coop] [map] [pg]', 'the times of a map: place, time, gap to the record, date', WHITE)
  else
    Item('!times [save|coop] [map] [pg]', 'the times of a map: place, time, gap to the record, date', WHITE);
  Item('!topruns [save|coop] [map] [pg]', 'every saved run of a map, the fastest first', WHITE);
  Item('!topmeall [save|coop] [p] [pg]', 'all your timed finishes on this map, fastest first', WHITE);
  if E.Cfg.ClimbTopCommand then
    Item('!topme [save|coop] [p] [pg]', 'your (or p''s) saved runs on this map, best and place', WHITE)
  else
    Item('!mytimes [save|coop] [p] [pg]', 'your (or p''s) saved runs on this map, best and place', WHITE);
    Item('!mytimes recent [save|coop]', 'your typical time: the median of your last 10 finishes', WHITE);
  Item('!wr [map]', 'the record of a map and the second best', WHITE);
  Item('!pb [save|coop] [p]', 'a best time on this map: place, gap to the record, runs', WHITE);
  Item('!recent [pg]', 'the last personal bests on the server', WHITE);
  Item('!mapinfo [map]', 'kind, difficulty, runs, finishes, first finish, checkpoints', WHITE);
  Item('!mapinfo attempts', 'what counts as an attempt, and the restarts', WHITE);
  Item('!routeinfo', 'is your best made on today''s route and teleports', WHITE);
  Item('!coop [run]', 'coop map: who carried the flag so far, or the parts of a run', WHITE);
  Item('!coopme <run> <run>', 'your part of two COOP runs side by side', WHITE);

  Section(E, Slot, 'Players and maps', LINE_W);
  Item('!climb [p]', 'a climber: points, place, maps finished, records, runs', WHITE);
  Item('!climbtop [save|coop] [pg]', 'the climbers by points', WHITE);
  Item('!cmaps [pg]', 'the climb maps: difficulty, record, your place', WHITE);
  Item('!topmaps [pg]', 'approved PURE, SAVE and COOP records and capture counts', WHITE);
  Item('!topmapsby <metric> [pg]', 'sort by caps, pure, save or coop; add asc or desc', WHITE);
  Item('!unbeaten [pg]', 'the maps nobody has finished in PURE mode', WHITE);
  if MvOn(E, MVC_MAPS) then
    Item('!rankedmaps [pg]', 'the maps of the list that give points, with their difficulty', WHITE);
  Item('!mapday [vote]', 'the map of the day: the best PURE times of today', WHITE);
  if E.Cfg.ClimbTele then
  begin
    Item('!showtele', 'the teleports and launch pads of this map for 30 s (again: off)', WHITE);
    Item('!tplist', 'their places and settings in the console', WHITE);
  end;
  { the random map votes with a filter (zs_cmd_mapvote.inc), from the maps list }
  if MvOn(E, MVC_RANDOMMAP) then
  begin
    Section(E, Slot, 'Vote for a random map of the list', LINE_W);
    Item('!randommapunplayed', 'one you have no attempt on', WHITE);
    Item('!randomuncaped', 'one where you have no time yet', WHITE);
    Item('!randomuncapedall', 'one nobody has finished yet', WHITE);
    Item('!randomuncapedhere', 'one nobody on the server has finished', WHITE);
    Item('!randomunfinished', 'one you tried and have no time on', WHITE);
    Item('!randomeasy, !randomhard', 'difficulty 1-2, or 3-6 (set by the admins)', WHITE);
    Item('!randomrated', '4 stars or more from the votes on the website', WHITE);
    Item('!randomchase', Format('your best is at most %d%% slower than the record', [MV_CHASE_PERCENT]), WHITE);
    Item('!randomranked', 'one that gives points (!rankedmaps)', WHITE);
  end;

  { what every server answers, in the columns of !zitro all }
  Section(E, Slot, 'More', LINE_W);
  CmdGrid(E, Slot, WithInbox(E, ['!stats [p]', '!rank [p]', '!session [p]', '!server', '!reginfo', '!mapstats [map]',
    '!contact']), 5, LINE_W div 5, WHITE);
  Votes := MapVoteHelpItems(E);
  if Length(Votes) > 0 then
    CmdGrid(E, Slot, Votes, 5, LINE_W div 5, WHITE);
  CmdGrid(E, Slot, ['/zs_next', '/zs_prev', '/zs_page n*', '/zs_first', '/zs_end'], 5, LINE_W div 5, WHITE);
  if Full then
  begin
    Section(E, Slot, 'Profiles and lists', LINE_W);
    CmdGrid(E, Slot, ['!status [p]', '!statsi n*', '!ranki n*', '!statusi n*', '!sessioni n*', '!zs_search t*',
      '!times [save|coop] [map] [pg]', '!mytimes [save|coop] [p] [pg]', '!topmapsi n*', '!activity'], 5, LINE_W div 5, WHITE);
    { 7.9.0 (review U-02): an "i" command takes a place of the ranking of !toppoints and !topi (PositionIndex) - the
      PURE one here: the whole climb help is the one of a server that counts no combat (with CountCombatStats = 1
      !zitro all is the help of combat) }
    Out(E, Slot, 'Profile commands ending in i take a place on !toppoints and !topi: the PURE ranking of !climbtop.',
      CLR_HINT);
    if Slot > 0 then AccountHelp(E, Slot);
  end;

  if Admin then
  begin
    Section(E, Slot, 'Admin', LINE_W);
    Item('/climb_pending [pg]', 'the runs that wait for a decision', CLR_OBJECTIVE);
    Item('/climb_pending age', 'how long they wait, with replays', CLR_OBJECTIVE);
    Item('/climb_run run*', 'one run: its marks, replay, demo and decision', CLR_OBJECTIVE);
    if E.Cfg.ClimbReviewSource = 1 then
      Out(E, Slot, 'The runs are decided on the website here ([Climb] ReviewSource = web).', CLR_HINT)
    else
    begin
      Item('/climb_approve run*', 'approve a run (also one rejected by mistake)', CLR_OBJECTIVE);
      Item('/climb_reject run* [why]', 'reject a run: the player goes back to the best before it', CLR_OBJECTIVE);
      Item('/climb_delrun run*', 'delete a run', CLR_OBJECTIVE);
    end;
    Item('/climb_type map* kind*', 'normal, nade, coop (a squad) or broken (no random pick)', CLR_OBJECTIVE);
    Item('/climb_tier map* 0-6*', 'difficulty: 0 not rated, 1 Easy ... 6 Godlike', CLR_OBJECTIVE);
    Item('/climb_ranked [map* on|off]', 'the map gives points ([Climb] RankedMaps = marked)', CLR_OBJECTIVE);
    Item('/climb_mintime map* sec*', 'a faster run of the map waits for a check (0 = none)', CLR_OBJECTIVE);
    Item('/climb_cp add|del n|list|clear', 'the checkpoints of this map (the splits)', CLR_OBJECTIVE);
    Item('/climb_ghost [on|off]', 'a bot that runs the record of the map', CLR_OBJECTIVE);
    Item('/climb_hud [preview]', 'the layers and places of the HUD texts (a sample on screen)', CLR_OBJECTIVE);
    Item('/tele_off, /tele_on', 'the teleports and launch pads of this map off or on', CLR_OBJECTIVE);
    Item('/tele_reload', 'data/climb-teles.txt read again', CLR_OBJECTIVE);
    if Full then CommonAdminHelp(E, Slot);
  end;

  Rule(E, Slot, LINE_W);
  Out(E, Slot, '* required  [ ] optional  a|b = one of them  p = nick, part of it or #id  pg = page', CLR_HINT);
  if Admin then
    Out(E, Slot, 'map = map name or part of it  run = run number (/climb_pending)  sec = seconds', CLR_HINT)
  else
    Out(E, Slot, 'map = map name or part of it  save|coop = the times of that mode (PURE without)', CLR_HINT);
  if not Full then Out(E, Slot, 'More commands for this server: !zitro all   Account help: !reginfo', CLR_HINT);
  Out(E, Slot, Frame('ZitroStats ' + ZS_VERSION_STR + ' by TryHackX', LINE_W, '='), CLR_HEADER);
end;

{ !mapday [vote]: the map of the day with the best PURE times of today, or a vote for it }
procedure CmdClimbDayMap(E: TZSEngine; Slot: LongInt; const Rest: AnsiString);
var
  Map, Line: AnsiString;
  Board: TIntArray;
  Items: TStringArray;
  k, M: LongInt;
  R: PClimbRunRec;
  Pending: Boolean;
begin
  Map := E.ClimbDayMap;
  if Map = '' then
  begin
    Out(E, Slot, 'There is no map of the day yet: no map of the list has a PURE time.', CLR_WARN);
    Exit;
  end;
  if SameText(Rest, 'vote') then
  begin
    if (Slot < 1) or (Slot > MAX_PLAYERS) then
      Out(E, Slot, 'The map vote is for players on the server.', CLR_WARN)
    else if SameText(Map, E.Match.MapName) then
      Out(E, Slot, Map + ' is the map being played.', CLR_HINT)
    else if not MvOn(E, MVC_MAP) then
      Out(E, Slot, 'The map vote of !map is off on this server.', CLR_WARN)
    else
      E.MapVoteRequest(Slot, Map);
    Exit;
  end;
  M := E.DB.FindMap(Map, False);
  Line := 'Map of the day: ' + Map;
  if (M >= 0) and (E.DB.Maps[M].ClimbTier > 0) then
    Line := Line + ' (' + ClimbTierName(E.DB.Maps[M].ClimbTier) + ')';
  if SameText(Map, E.Match.MapName) then
    Line := Line + ' - being played now'
  else if MvOn(E, MVC_MAP) then
    Line := Line + ' - !mapday vote';
  Out(E, Slot, Line, CLR_HEADER);
  Board := E.ClimbTodayBoard(Map, 5);
  if Length(Board) = 0 then
  begin
    Out(E, Slot, 'Nobody has finished it in PURE today yet.', CLR_HINT);
    Exit;
  end;
  Items := nil;
  Pending := False;
  SetLength(Items, Length(Board));
  for k := 0 to High(Board) do
  begin
    R := E.DB.Climb.Run(Board[k]);
    { a run that waits for a check counts, as in the rankings, but is marked: it may still be rejected }
    Items[k] := Format('%d. %s %s%s', [k + 1, Clip(E.ClimbAccountName(R^.AccountId), 16), FormatClimbTicks(R^.Ticks),
      ClimbRunMark(R^)]);
    Pending := Pending or (R^.Status = CLIMB_PENDING);
  end;
  WrapList(E, Slot, 'Today (PURE): ', Items, CLR_GOOD);
  ClimbMarksLegend(E, Slot, Pending, False);
end;

function ClimbCommand(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray; const Rest: AnsiString;
  Admin: Boolean): Boolean;
const
  TOPMAPSBY_USAGE = 'Usage: !topmapsby caps|time|pure|save|coop [asc|desc] [page], e.g. !topmapsby capsdesc';
var
  k, Mode, Page: LongInt;
  Asc: Boolean;
  Metric: AnsiString;
begin
  Result := True;
  if not E.ClimbOn and ((Pos(' ' + Cmd + ' ', CLIMB_COMMANDS) > 0) or (Copy(Cmd, 1, 6) = 'climb_') or
     (Copy(Cmd, 1, 5) = 'tele_')) then
  begin
    Out(E, Slot, 'This command needs Climb. Use !zitro for the commands on this server.', CLR_HINT);
    Exit;
  end;
  if E.ClimbOn and ((Cmd='topmaps') or (Cmd='topmapsp') or (Cmd='topmapsi')) then begin
    if not HeavyAllowed(E,Slot,Admin) then Exit;
    { 7.9.0: a whole number is a page, 0 and below the first (audit CMD-19); !topmapsi <n> and !topmaps <map> mark
      their row (CMD-21) }
    if (Cmd='topmaps') and (Rest<>'') and not IsWholeNumber(Rest) then begin
      k := FindMapText(E,Rest);
      if k < 0 then Out(E,Slot,'Map not found: '+Clip(Rest,LINE_W-15),CLR_BAD)
      else ClimbTopMaps(E,Slot,'capsdesc',1,k);
    end else if Cmd='topmapsi' then ClimbTopMaps(E,Slot,'capsdesc',0,-1,PageNumber(Rest))
    else ClimbTopMaps(E,Slot,'capsdesc',PageNumber(Rest));
  end else if E.ClimbOn and (Cmd='topmapsby') then begin
    { 7.9.0 (audit CMD-20): "pure desc" is "puredesc", as the help says; one usage; a page below 1 is the first }
    Metric := '';
    if Length(W) > 1 then Metric := LowerCase(W[1]);
    k := 2;
    if (Length(W) > 2) and ((LowerCase(W[2]) = 'asc') or (LowerCase(W[2]) = 'desc')) then begin
      Metric := Metric + LowerCase(W[2]);
      k := 3;
    end;
    if (Metric='') or (Metric='help') then begin
      Out(E,Slot,'!topmapsby capsasc | capsdesc | timeasc | timedesc [page]',CLR_HINT);
      Out(E,Slot,'time = approved PURE WR. Also: pure, save, coop with asc or desc.',CLR_HINT);
    end else if not ClimbMapSort(Metric,Mode,Asc) then begin
      if E.Cfg.ClimbCountCombat then Exit(False);
      Out(E, Slot, TOPMAPSBY_USAGE, CLR_WARN);
    end else if (Length(W) > k + 1) or ((Length(W) > k) and not IsWholeNumber(W[k])) then
      Out(E, Slot, TOPMAPSBY_USAGE, CLR_WARN)
    else if HeavyAllowed(E,Slot,Admin) then begin
      Page := 1;
      if Length(W) > k then Page := PageNumber(W[k]);
      ClimbTopMaps(E,Slot,Metric,Page);
    end;
  end else if (Cmd = 'top') and E.ClimbOn and E.Cfg.ClimbTopCommand then
    CmdClimbTop(E, Slot, W)
  { !topruns walks every saved run of a map; !topme on a climb server with TopCommand = map is the
    player's times on the map (the ranking around him stays !rank); !mytimes is that everywhere }
  else if E.ClimbOn and (Cmd = 'topruns') then
  begin
    if HeavyAllowed(E, Slot, Admin) then
      CmdClimbRuns(E, Slot, W);
  end
  { 7.15.0 (CMD-ZS-02): !mytimes recent - the typical time (a player named recent: !mytimes #id) }
  else if E.ClimbOn and (Cmd = 'mytimes') and (Length(W) > 1) and SameText(W[1], 'recent') then
    CmdClimbRecent(E, Slot, W)
  else if E.ClimbOn and ((Cmd = 'topmeall') or (Cmd = 'mytimes') or ((Cmd = 'topme') and E.Cfg.ClimbTopCommand)) then
  begin
    if HeavyAllowed(E, Slot, Admin) then CmdClimbMe(E, Slot, W);
  end
  else if Cmd = 'wr' then
    CmdClimbWr(E, Slot, Rest)
  else if (Cmd = 'mapday') or (Cmd = 'daymap') then
    CmdClimbDayMap(E, Slot, Rest)
  else if Cmd = 'pb' then
    CmdClimbPb(E, Slot, W)
  else if Cmd = 'mapinfo' then
  begin
    if (Length(W) > 1) and SameText(W[1], 'attempts') then
      CmdClimbMapAttempts(E, Slot, Trim(Copy(Trim(Rest), 9, MaxInt)))
    else
      CmdClimbMapInfo(E, Slot, Rest);
  end
  else if Cmd = 'routeinfo' then
    CmdRouteInfo(E, Slot)
  else if Cmd = 'coopme' then
    CmdCoopMe(E, Slot, W)
  else if (Cmd = 'climb') or (Cmd = 'cstats') then
    CmdClimbProfile(E, Slot, TargetIndex(E, Slot, Rest), Admin)
  else if (Cmd = 'climbtop') or (Cmd = 'ctop') then
  begin
    if HeavyAllowed(E, Slot, Admin) then
    begin
      if (Length(W) > 1) and (SameText(W[1], 'save') or SameText(W[1], 'coop')) then
      begin
        if SameText(W[1], 'coop') then
          k := CLIMB_COOP
        else
          k := CLIMB_SAVE;
        if Length(W) > 2 then
          ClimbRankList(E, Slot, k, StrToIntDef(W[2], 1))
        else
          ClimbRankList(E, Slot, k, 1);
      end
      else
        ClimbRankList(E, Slot, CLIMB_PURE, StrToIntDef(Rest, 1));
    end;
  end
  else if (Cmd = 'cmaps') or (Cmd = 'unbeaten') then
  begin
    if HeavyAllowed(E, Slot, Admin) then
      ClimbMapsList(E, Slot, Cmd = 'unbeaten', StrToIntDef(Rest, 1));
  end
  else if Cmd = 'recent' then
  begin
    if HeavyAllowed(E, Slot, Admin) then
      ClimbRecentList(E, Slot, StrToIntDef(Rest, 1));
  end
  { !times: the times of a map whatever TopCommand says }
  else if Cmd = 'times' then
    CmdClimbTop(E, Slot, W)
  else if (Cmd = 'race') or (Cmd = 'trail') then
    CmdClimbRace(E, Slot, Cmd, W)
  else if (Cmd = 'replay') or (Cmd = 'ghost') or (Cmd = 'watch') then
  begin
    if not E.ClimbOn then
      Out(E, Slot, 'This is no climb server.', CLR_WARN)
    else if Cmd = 'watch' then
      E.ClimbReplayControl(Slot, Cmd)
    else if Cmd = 'replay' then
      CmdClimbReplay(E, Slot, W)
    else
      CmdClimbRaceGhost(E, Slot, W);
  end
  else if Cmd = 'coop' then
    CmdClimbCoop(E, Slot, W)
  else if Cmd = 'climb_ghost' then
  begin
    if not Admin then
      Out(E, Slot, 'This command is for admins.', CLR_BAD)
    else
      CmdClimbGhost(E, Slot, W);
  end
  else if Cmd = 'climb_hud' then
  begin
    if not Admin then
      Out(E, Slot, 'This command is for admins.', CLR_BAD)
    else
      CmdClimbHud(E, Slot, W);
  end
  else if (Cmd = 'r') or (Cmd = 'reset') or (Cmd = 'mode') or (Cmd = 's') or (Cmd = 'save') or (Cmd = 'l') or
    (Cmd = 'load') or (Cmd = 'prev') then
  begin
    if Slot <= 0 then
      Out(E, Slot, 'Only a player climbs.', CLR_WARN)
    else if not E.ClimbOn then
      Out(E, Slot, 'This is no climb server.', CLR_WARN)
    else if (Cmd = 'r') or (Cmd = 'reset') then
      E.ClimbReset(Slot)
    else if Cmd = 'mode' then
    begin
      if SameText(Rest, 'save') then
        E.ClimbSetMode(Slot, CLIMB_SAVE)
      else if SameText(Rest, 'pure') then
        E.ClimbSetMode(Slot, CLIMB_PURE)
      else if Rest = '' then
      begin
        { alone: the other mode }
        if E.ClimbModeOf(Slot) = CLIMB_SAVE then
          E.ClimbSetMode(Slot, CLIMB_PURE)
        else
          E.ClimbSetMode(Slot, CLIMB_SAVE);
      end
      else
        Out(E, Slot, 'Usage: !mode [pure|save]', CLR_WARN);
    end
    else if (Cmd = 's') or (Cmd = 'save') then
      E.ClimbSave(Slot)
    else if (Cmd = 'l') or (Cmd = 'load') then
      E.ClimbLoad(Slot)
    else
      E.ClimbPrev(Slot);
  end
  else if (Cmd = 'climb_type') or (Cmd = 'climb_tier') or (Cmd = 'climb_ranked') then
  begin
    if Admin then
      CmdClimbSetMap(E, Slot, Cmd, W)
    else
      Out(E, Slot, 'This command is for admins.', CLR_BAD);
  end
  else if Cmd = 'climb_cp' then
  begin
    if not Admin then
      Out(E, Slot, 'This command is for admins.', CLR_BAD)
    else
      CmdClimbCp(E, Slot, W);
  end
  else if (Cmd = 'showtele') or (Cmd = 'tplist') then
    CmdTele(E, Slot, Cmd, Admin)
  else if (Cmd = 'tele_on') or (Cmd = 'tele_off') or (Cmd = 'tele_reload') then
  begin
    if Admin then
      Out(E, Slot, E.TeleAdmin(Slot, Cmd), CLR_HINT)
    else
      Out(E, Slot, 'This command is for admins.', CLR_BAD);
  end
  else if (Cmd = 'climb_pending') or (Cmd = 'climb_run') or (Cmd = 'climb_approve') or (Cmd = 'climb_reject') or
    (Cmd = 'climb_delrun') or (Cmd = 'climb_mintime') then
  begin
    if Admin then
      CmdClimbAdmin(E, Slot, Cmd, W)
    else
      Out(E, Slot, 'This command is for admins.', CLR_BAD);
  end
  else
    Result := False;
end;
