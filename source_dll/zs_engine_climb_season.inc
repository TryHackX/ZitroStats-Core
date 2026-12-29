{ A season ranks the best eligible run per account, map and mode within its own dates. }
function CompareSeasonRuns(A, B: Pointer): LongInt;
var X,Y: PClimbRunRec;
begin
  X := A; Y := B;
  Result := CompareText(X^.MapName,Y^.MapName);
  if Result = 0 then Result := X^.Mode-Y^.Mode;
  if Result = 0 then Result := CompareValue(X^.Ticks,Y^.Ticks);
  if Result = 0 then Result := CompareValue(X^.RunId,Y^.RunId);
end;

function CompareClimbScores(A,B: Pointer): LongInt;
var X,Y: PClimbSeasonEntry;
begin
  X := A; Y := B;
  { the points to a millionth, as the climb rankings compare them (ClimbPointsKey). The website shows this board
    as the game sends it (pages/seasons.php keeps its order and its places), so the order is the game's own: the
    points, then the map / mode boards that gave points (Results), then the account number }
  Result := CompareValue(ClimbPointsKey(Y^.Points),ClimbPointsKey(X^.Points));
  if Result=0 then Result := Y^.Results-X^.Results;
  if Result=0 then Result := CompareValue(X^.Id,Y^.Id);
end;

{ a run the board of a season or of a period counts: approved, made since Since (and before Before, 0 = no end), on
  a map that gives points ([Climb] RankedMaps: a map without points is no part of the season) }
function TZSEngine.ClimbRunInPeriod(R: PClimbRunRec; Since: TDateTime; Before: TDateTime): Boolean;
begin
  Result := (R<>nil) and (R^.Status=CLIMB_APPROVED) and (R^.Ticks>0) and (R^.Date>=Since) and
    ((Before=0) or (R^.Date<Before)) and ClimbMapScores(DB.FindMap(R^.MapName,False));
end;

{ the board of the approved runs made since Since on the maps that give points: the best run of an account on a map
  and mode, its place among those runs and its value as a time of the boards (ClimbValue) - the boards of the
  season, the day, the week and the month. KeepBest notes the best time of the season of every record
  (ClimbReplaysTrim). }
function TZSEngine.ClimbBoardOf(Since: TDateTime; KeepBest: Boolean; Before: TDateTime): TClimbSeasonEntries;
type
  TPick = record Profile, Rank, Ticks, Share: LongInt end;
var
  Runs, Ranking: TList;
  Seen: TIntArray;
  Picks: array of TPick;
  Scores: TClimbSeasonEntries;
  R, First: PClimbRunRec;
  I,J,K,BeforeRun,N,Places,Tier,Marker,Slot: LongInt;
  V: Double;

  procedure Pick(Account, Share: LongInt);
  var Idx, RecordIndex: LongInt;
  begin
    Idx := DB.IndexOfId(Account);
    if not DB.Valid(Idx) or (Seen[Idx]=Marker) then Exit;
    Seen[Idx] := Marker;
    RecordIndex:=DB.Climb.Find(Account,R^.Mode,R^.MapName);
    if KeepBest and (RecordIndex>=0) and (RecordIndex<Length(FSeasonBest)) then FSeasonBest[RecordIndex]:=R^.Ticks;
    if N=Length(Picks) then SetLength(Picks,2*N+16);
    Picks[N].Profile:=Idx; Picks[N].Rank:=Places+1;
    Picks[N].Ticks:=R^.Ticks; Picks[N].Share:=Share;
    Inc(N);
  end;

begin
  Result := nil;
  Runs:=TList.Create; Ranking:=TList.Create;
  try
    for I:=0 to DB.Climb.RunPlaces-1 do begin
      R:=DB.Climb.RunItems[I];
      if ClimbRunInPeriod(R,Since,Before) then Runs.Add(R);
    end;
    Runs.Sort(@CompareSeasonRuns);
    if KeepBest then begin FSeasonBest:=nil; SetLength(FSeasonBest,DB.Climb.Places); end;
    SetLength(Seen,DB.ProfileCount); SetLength(Scores,DB.ProfileCount);
    I:=0; Marker:=0;
    while I<Runs.Count do begin
      First:=Runs[I]; N:=0; Places:=0; Inc(Marker);
      Tier:=ClimbTierOf(DB.FindMap(First^.MapName,False));
      repeat
        R:=Runs[I]; BeforeRun:=N;
        if (R^.Mode=CLIMB_COOP) and (Length(R^.Squad)>0) then begin
          for J:=0 to High(R^.Squad) do
            Pick(R^.Squad[J].AccountId, CoopShare(R^.RunId,R^.Squad[J].AccountId));
        end else Pick(R^.AccountId,1000);
        if N>BeforeRun then Inc(Places);
        Inc(I);
        if I>=Runs.Count then Break;
        R:=Runs[I];
      until (R^.Mode<>First^.Mode) or not SameText(R^.MapName,First^.MapName);
      for K:=0 to N-1 do begin
        Slot:=Picks[K].Profile;
        V:=ClimbValue(Tier,Picks[K].Rank,Places,Picks[K].Ticks,Picks[0].Ticks,First^.Mode)*Picks[K].Share/1000;
        Scores[Slot].Points:=Scores[Slot].Points+V;
        Inc(Scores[Slot].Results);
      end;
    end;
    for I:=0 to High(Scores) do if Scores[I].Results>0 then begin
      Scores[I].Id:=DB.Profiles[I]^.ID;
      Scores[I].Name:=DB.Profiles[I]^.ActiveName;
      Ranking.Add(@Scores[I]);
    end;
    Ranking.Sort(@CompareClimbScores);
    SetLength(Result,Ranking.Count);
    for I:=0 to High(Result) do Result[I]:=PClimbSeasonEntry(Ranking[I])^;
  finally Runs.Free; Ranking.Free end;
end;

{ the board of the running season, kept until a run changes (with the best time of the season of every record) }
function TZSEngine.ClimbSeasonBoard: TClimbSeasonEntries;
begin
  Result := nil;
  if not Cfg.SeasonsEnabled or (DB.Server.SeasonId<=0) then Exit;
  if (FSeasonCacheId=DB.Server.SeasonId) and (FSeasonRevision=DB.Climb.RunRevision) then Exit(FSeasonBoard);
  Result := ClimbBoardOf(DB.Server.SeasonStart, True);
  FSeasonBoard:=Result; FSeasonCacheId:=DB.Server.SeasonId; FSeasonRevision:=DB.Climb.RunRevision;
end;

{ the runs of a season that wait for a check: they give no climb points until an admin decides }
function TZSEngine.ClimbSeasonWaiting(Since, Before: TDateTime): LongInt;
var
  Ids: TIntArray;
  R: PClimbRunRec;
  k: LongInt;
begin
  Result := 0;
  Ids := DB.Climb.PendingRuns;
  for k := 0 to High(Ids) do
  begin
    R := DB.Climb.Run(Ids[k]);
    if (R <> nil) and (R^.Date >= Since) and ((Before = 0) or (R^.Date < Before)) and
       ClimbMapScores(DB.FindMap(R^.MapName, False)) then
      Inc(Result);
  end;
end;

{ in the last day of a season an admin hears once a visit how many of its runs still wait }
procedure TZSEngine.ClimbSeasonRemind;
var
  S, n: LongInt;
begin
  if not ClimbOn or not Cfg.SeasonsEnabled or (DB.Server.SeasonId <= 0) or (DB.NowValue < DB.Server.SeasonEnd - 1) then
    Exit;
  n := -1;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and Live[S].Admin and (Live[S].SeasonAsked <> DB.Server.SeasonId) then
    begin
      if n < 0 then
        n := ClimbSeasonWaiting(DB.Server.SeasonStart, 0);
      if n = 0 then
        Exit;
      Live[S].SeasonAsked := DB.Server.SeasonId;
      Say(S, Format('Season %d ends soon and %d of its climb runs still wait for a check: /climb_pending',
        [DB.Server.SeasonId, n]), CLR_WARN);
    end;
end;

{ the first three of the climb board of a season, for audit.log }
function ClimbPodium(const Board: TClimbSeasonEntries): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to Min(2, High(Board)) do
  begin
    if k > 0 then
      Result := Result + ', ';
    Result := Result + Format('%d. %s %.1f', [k + 1, Board[k].Name, Board[k].Points]);
  end;
  if Result = '' then
    Result := 'nobody';
end;

{ A run belongs to the season it was made in, also when it is decided after that season ended: the board of the
  season archived last is counted again from the runs as they are now. An older one stays as it was archived. }
procedure TZSEngine.ClimbSeasonRecount(const RunDate: TDateTime);
var
  S: LongInt;
  Was, Now3: AnsiString;
begin
  S := High(DB.Seasons);
  if (S < 0) or not Cfg.ClimbEnabled or (RunDate < DB.Seasons[S].StartDate) or (RunDate >= DB.Seasons[S].EndDate) then
    Exit;
  Was := ClimbPodium(DB.Seasons[S].Climb);
  DB.Seasons[S].Climb := Copy(ClimbBoardOf(DB.Seasons[S].StartDate, False, DB.Seasons[S].EndDate), 0, Cfg.SeasonArchiveTop);
  DB.TouchSeason(S);
  Now3 := ClimbPodium(DB.Seasons[S].Climb);
  if Now3 <> Was then
    Audit(Format('climb: the podium of season %d changed after its end: %s -> %s', [DB.Seasons[S].Id, Was, Now3]));
end;

{ the board of the day, the week or the month on a climb server (!topday, !topweek, !topmonth) }
function TZSEngine.ClimbBoardSince(Since: TDateTime): TClimbSeasonEntries;
var
  k: LongInt;
begin
  { the next page of the same board does not read the whole history of runs again }
  for k := 0 to High(FBoardCache) do
    if (FBoardCache[k].AtMs <> 0) and (FBoardCache[k].Since = Since) and (FBoardCache[k].Rev = DB.Climb.RunRevision) and
       (FBoardCache[k].Gen = FClimbScoreGen) and (MonoMs - FBoardCache[k].AtMs < 60000) then
      Exit(FBoardCache[k].Board);
  Result := ClimbBoardOf(Since, False);
  k := FBoardNext;
  FBoardNext := (FBoardNext + 1) mod Length(FBoardCache);
  FBoardCache[k].Since := Since;
  FBoardCache[k].Rev := DB.Climb.RunRevision;
  FBoardCache[k].Gen := FClimbScoreGen;
  FBoardCache[k].AtMs := MonoMs;
  FBoardCache[k].Board := Result;
end;

{ a run counts for its player, a coop run whole for every member of its squad (as the achievement of the records does);
  a record is a run that was one when it was made (CRF_WR) }
function TZSEngine.ClimbTotalsSince(Since: TDateTime; Season: Boolean): TClimbTotals;
var
  Board: TClimbSeasonEntries;
  R: PClimbRunRec;
  { by the index of the account: its row + 1, and the last run counted for it + 1 }
  Row, Last: TIntArray;
  k, j, Idx: LongInt;

  procedure Count(Account: LongInt);
  begin
    Idx := DB.IndexOfId(Account);
    if not DB.Valid(Idx) or (Row[Idx] = 0) or (Last[Idx] = k + 1) then
      Exit;
    Last[Idx] := k + 1;
    with Result[Row[Idx] - 1] do
    begin
      Inc(Runs);
      Inc(Ticks, R^.Ticks);
      if R^.Flags and CRF_WR <> 0 then
        Inc(Records);
    end;
  end;

begin
  { no season runs: ClimbSeasonBoard has none either, while a month may be kept with the same start }
  if Season and (not Cfg.SeasonsEnabled or (DB.Server.SeasonId <= 0)) then
    Exit(nil);
  for k := 0 to High(FTotalsCache) do
    if (FTotalsCache[k].AtMs <> 0) and (FTotalsCache[k].Since = Since) and
       (FTotalsCache[k].Rev = DB.Climb.RunRevision) and (FTotalsCache[k].Gen = FClimbScoreGen) and
       (MonoMs - FTotalsCache[k].AtMs < 60000) then
      Exit(FTotalsCache[k].Totals);
  if Season then
    Board := ClimbSeasonBoard
  else
    Board := ClimbBoardSince(Since);
  Result := nil;
  Row := nil;
  Last := nil;
  SetLength(Result, Length(Board));
  SetLength(Row, DB.ProfileCount);
  SetLength(Last, DB.ProfileCount);
  for k := 0 to High(Board) do
  begin
    Result[k].Id := Board[k].Id;
    Result[k].Name := Board[k].Name;
    Result[k].Points := Board[k].Points;
    Result[k].Results := Board[k].Results;
    Idx := DB.IndexOfId(Board[k].Id);
    if DB.Valid(Idx) then
      Row[Idx] := k + 1;
  end;
  for k := 0 to DB.Climb.RunPlaces - 1 do
  begin
    R := DB.Climb.RunItems[k];
    if not ClimbRunInPeriod(R, Since) then
      Continue;
    if (R^.Mode = CLIMB_COOP) and (Length(R^.Squad) > 0) then
      for j := 0 to High(R^.Squad) do
        Count(R^.Squad[j].AccountId)
    else
      Count(R^.AccountId);
  end;
  k := FTotalsNext;
  FTotalsNext := (FTotalsNext + 1) mod Length(FTotalsCache);
  FTotalsCache[k].Since := Since;
  FTotalsCache[k].Rev := DB.Climb.RunRevision;
  FTotalsCache[k].Gen := FClimbScoreGen;
  FTotalsCache[k].AtMs := MonoMs;
  FTotalsCache[k].Totals := Result;
end;
