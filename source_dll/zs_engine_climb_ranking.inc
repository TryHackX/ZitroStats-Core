{ ---------------- the points ([Climb] TierBase ...) ---------------- }

{ what a time is worth: the base of the difficulty, half of it for the finish and the other half by
  how near the record it is, a bonus for the first places of a map enough players finished; SAVE
  times a share of that. Only the best time of a player counts, so finishing a map again adds nothing. }
function TZSEngine.ClimbValue(Tier, Rank, Finishers, Ticks, WrTicks, Mode: LongInt): Double;
var
  Base: Double;
begin
  Result := 0;
  if (Rank <= 0) or (Ticks <= 0) or (WrTicks <= 0) then
    Exit;
  Base := Cfg.ClimbTierBase[EnsureRange(Tier, 1, 6)];
  Result := Base * (0.5 + 0.5 * Power(Min(1, WrTicks / Ticks), Cfg.ClimbTimeExp));
  if Finishers >= Cfg.ClimbBonusMin then
  begin
    if Rank <= 3 then
      Result := Result + Base * Cfg.ClimbRankBonus[Rank] / 100
    else if Rank <= 10 then
      Result := Result + Base * Cfg.ClimbRankBonus[4] / 100;
  end;
  if Mode = CLIMB_SAVE then
    Result := Result * Cfg.ClimbSavePct / 100;
end;

function TZSEngine.ClimbAccPtr(AccountId: LongInt): Pointer;
begin
  if AccountId <= 0 then
    Exit(nil);
  if AccountId >= Length(FClimbAcc) then
    SetLength(FClimbAcc, AccountId * 2 + 64);
  Result := @FClimbAcc[AccountId];
end;

function TZSEngine.ClimbAccountOf(AccountId: LongInt): TClimbAccount;
begin
  if (AccountId > 0) and (AccountId < Length(FClimbAcc)) then
    Result := FClimbAcc[AccountId]
  else
    FillChar(Result, SizeOf(Result), 0);
end;

{ 7.9.0 (audit CMD-02, CMD-28): the points of the climb rankings compared to a millionth - the website sums them with
  ROUND(SUM(points), 6), and a sum kept up to date over many runs (ClimbRescoreMap) carries the dust of its additions -
  so two climbers with the same maps tie here when they tie there; 0 for no points }
function ClimbPointsKey(Points: Double): Int64;
begin
  if Points <= 0 then
    Exit(0);
  Result := Round(Points * 1000000);
end;

{ A comes before B on a climb ranking: more points, then more records of the mode, then the lower account number -
  the order of the website (pages/public.php, the climbers; pages/account.php, the place of an account) }
function ClimbBefore(KeyA: Int64; RecsA, IdA: LongInt; KeyB: Int64; RecsB, IdB: LongInt): Boolean;
begin
  if KeyA <> KeyB then
    Exit(KeyA > KeyB);
  if RecsA <> RecsB then
    Exit(RecsA > RecsB);
  Result := IdA < IdB;
end;

{ 7.9.0 (review PP-05): a shell sort - no quadratic time on many accounts - of keys read once, not computed at every
  comparison; ClimbBefore is a total order, so the result is the one of any sort }
procedure ClimbSortAccounts(var Keys: array of Int64; var Recs, Ids, Tag: array of LongInt; n: LongInt);
var
  Gap, i, j, TR, TI, TT: LongInt;
  TK: Int64;
begin
  Gap := n div 2;
  while Gap > 0 do
  begin
    for i := Gap to n - 1 do
    begin
      TK := Keys[i];
      TR := Recs[i];
      TI := Ids[i];
      TT := Tag[i];
      j := i;
      while (j >= Gap) and ClimbBefore(TK, TR, TI, Keys[j - Gap], Recs[j - Gap], Ids[j - Gap]) do
      begin
        Keys[j] := Keys[j - Gap];
        Recs[j] := Recs[j - Gap];
        Ids[j] := Ids[j - Gap];
        Tag[j] := Tag[j - Gap];
        Dec(j, Gap);
      end;
      Keys[j] := TK;
      Recs[j] := TR;
      Ids[j] := TI;
      Tag[j] := TT;
    end;
    Gap := Gap div 2;
  end;
end;

procedure TZSEngine.ClimbScore(AccountId, Mode: LongInt; out Points: Double; out Recs: LongInt);
var
  A: TClimbAccount;
begin
  A := ClimbAccountOf(AccountId);
  case Mode of
    CLIMB_SAVE:
      begin
        Points := A.Save;
        Recs := A.SaveRecords;
      end;
    CLIMB_COOP:
      begin
        Points := A.Coop;
        Recs := A.CoopRecords;
      end;
    else
      begin
        Points := A.Pure;
        Recs := A.Records;
      end;
  end;
end;

{ the place of an account on the ranking of a mode, 0 without points; 7.9.0: the place of the list - 1, 2, 3, a tie
  in the order of ClimbBefore - so !climb, !rank, the welcome and !climbtop (ClimbRankOrder) say the same as the
  website }
function TZSEngine.ClimbAccountRank(AccountId, Mode: LongInt; out Points: Double): LongInt;
var
  k, Id, Recs, OtherRecs: LongInt;
  Key: Int64;
  Other: Double;
begin
  ClimbScore(AccountId, Mode, Points, Recs);
  Key := ClimbPointsKey(Points);
  if Key <= 0 then
    Exit(0);
  Result := 1;
  for k := 0 to DB.ProfileCount - 1 do
    if DB.Valid(k) then
    begin
      Id := DB.Profiles[k]^.ID;
      if Id = AccountId then
        Continue;
      ClimbScore(Id, Mode, Other, OtherRecs);
      if ClimbBefore(ClimbPointsKey(Other), OtherRecs, Id, Key, Recs, AccountId) then
        Inc(Result);
    end;
end;

{ AutoTier: the attempts per finish of the accounts on the map, from their records (7.5.0: an attempt of a
  guest counts for nothing, and the account with the most attempts counts for twice the second one at most, so
  one player's spam does not make a map harder), and the players with an attempt in PURE (Triers) }
function TZSEngine.ClimbSuggestTier(M: LongInt; out RunsPerFinish: Double; out Triers: LongInt): LongInt;
var
  Recs: TIntArray;
  k, md, j: LongInt;
  T, O: PClimbTime;
  First: Boolean;
  A, F, SumA, SumF, Top, Second: Int64;
begin
  Result := 0;
  RunsPerFinish := 0;
  Triers := 0;
  if (M < 0) or (M >= DB.MapCount) then
    Exit;
  SumA := 0;
  SumF := 0;
  Top := 0;
  Second := 0;
  Recs := DB.Climb.OfMap(DB.Maps[M].MapName);
  for k := 0 to High(Recs) do
  begin
    T := DB.Climb[Recs[k]];
    if T = nil then
      Continue;
    if (T^.Mode = CLIMB_PURE) and (T^.Attempts > 0) then
      Inc(Triers);
    { an account once, at its record of the lowest mode on the map: its attempts and finishes in every mode }
    First := True;
    for md := CLIMB_PURE to T^.Mode - 1 do
      if DB.Climb.Find(T^.AccountId, md, T^.MapName) >= 0 then
        First := False;
    if not First then
      Continue;
    A := 0;
    F := 0;
    for md := T^.Mode to CLIMB_COOP do
    begin
      j := DB.Climb.Find(T^.AccountId, md, T^.MapName);
      if j < 0 then
        Continue;
      O := DB.Climb[j];
      if O = nil then
        Continue;
      Inc(A, Max(O^.Attempts, O^.Finishes));
      Inc(F, O^.Finishes);
    end;
    Inc(SumA, A);
    Inc(SumF, F);
    if A > Top then
    begin
      Second := Top;
      Top := A;
    end
    else if A > Second then
      Second := A;
  end;
  if Top > 2 * Second then
    Dec(SumA, Top - 2 * Second);
  RunsPerFinish := SumA / Max(Int64(1), SumF);
  Result := SuggestedClimbTier(Triers, RunsPerFinish);
end;

function TZSEngine.ClimbTierOf(M: LongInt): LongInt;
var
  Per: Double;
  Triers: LongInt;
begin
  Result := 1;
  if (M < 0) or (M >= DB.MapCount) then
    Exit;
  if (DB.Maps[M].ClimbTier >= 1) and (DB.Maps[M].ClimbTier <= 6) then
    Result := DB.Maps[M].ClimbTier
  else if Cfg.ClimbAutoTier then
    Result := Max(1, ClimbSuggestTier(M, Per, Triers));
end;

function TZSEngine.ClimbMapScores(M: LongInt): Boolean;
begin
  if (M < 0) or (M >= DB.MapCount) then
    Exit(not Cfg.ClimbRankedMarked);
  if DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN then
    Exit(False);
  Result := not Cfg.ClimbRankedMarked or (DB.Maps[M].ClimbRanked = 1);
end;

function TZSEngine.ClimbRankedCount: LongInt;
var
  M: LongInt;
begin
  Result := 0;
  for M := 0 to DB.MapCount - 1 do
    if (DB.Maps[M].ClimbRanked = 1) and (DB.Maps[M].ClimbType <> CLIMB_TYPE_BROKEN) then
      Inc(Result);
end;

{ a map that gives points or not counts for the maps, records and top 3 places of an account (with
  marked), so the sums are made again from nothing; every map with climb activity goes to the website
  again (its "ranked" and "scores") }
procedure TZSEngine.ClimbRankedChanged;
var
  k: LongInt;
begin
  FClimbRankedLater := False;
  ClimbRescoreAll;
  if FClimbDirty <> nil then
    for k := 0 to DB.MapCount - 1 do
      if ClimbMapListed(k) then
        FClimbDirty.Add(LowerCase(DB.Maps[k].MapName));
  FSeasonCacheId := 0;
  Inc(FClimbScoreGen);
end;

procedure TZSEngine.ClimbRankedLater;
begin
  FClimbRankedLater := True;
end;

procedure TZSEngine.ClimbRankedFlush;
begin
  { not before the data is in: the first count of the points (FClimbScored) comes then anyway }
  if FClimbRankedLater and FReady then
    ClimbRankedChanged;
end;

function TZSEngine.ClimbMapCounted(M: LongInt): Boolean;
begin
  Result := not Cfg.ClimbRankedMarked or ClimbMapScores(M);
end;

{ the maps the full pass of the copy writes (and keeps): with climb activity or a time, and the ones an admin
  marked, rated, gave a kind, a shortest time or checkpoints before anybody played them }
function TZSEngine.ClimbMapListed(M: LongInt): Boolean;
begin
  if (M < 0) or (M >= DB.MapCount) then
    Exit(False);
  with DB.Maps[M] do
    Result := (ClimbAttempts > 0) or (Length(ClimbFinishHistory) > 0) or (ClimbRanked <> 0) or (ClimbTier > 0) or
      (ClimbType <> CLIMB_TYPE_NORMAL) or (ClimbMinTicks > 0) or (ClimbZones <> '') or
      (DB.Climb.MapTimeCount(MapName) > 0);
end;

{ COOP: the places of a board where a squad is one place - Result[j] is the place of Board[j], and the
  last one the number of squads }
function TZSEngine.CoopPlaces(const Board: TIntArray): TIntArray;
var
  j, Place, LastRun: LongInt;
begin
  Result := nil;
  SetLength(Result, Length(Board) + 1);
  Place := 0;
  LastRun := -1;
  for j := 0 to High(Board) do
  begin
    if (DB.Climb[Board[j]]^.BestRun <> LastRun) or (LastRun <= 0) then
      Inc(Place);
    LastRun := DB.Climb[Board[j]]^.BestRun;
    Result[j] := Place;
  end;
  Result[High(Result)] := Place;
end;

{ COOP: the part of an account in a run, per mille (no squad: all of it) }
function TZSEngine.CoopShare(RunId, AccountId: LongInt): LongInt;
var
  CR: PClimbRunRec;
  k: LongInt;
begin
  Result := 0;
  CR := DB.Climb.Run(RunId);
  if CR = nil then
    Exit;
  Result := 1000;
  if Length(CR^.Squad) = 0 then
    Exit;
  Result := 0;
  for k := 0 to High(CR^.Squad) do
    if CR^.Squad[k].AccountId = AccountId then
      Inc(Result, CR^.Squad[k].Share);
end;

{ the times of one map are worth something else now (a new time, a decision, a difficulty): every
  account keeps the sum of its times, each moved by what its time gained or lost. The place of every
  record of the map on its board is looked up once (PlaceOf: record of the map -> its place) }
{ [Climb] AutoTier: the points of a map without a tier of its own are worked out again when the attempts or the
  finishes moved the tier they were worked out with }
procedure TZSEngine.ClimbAutoTierCheck(const MapName: AnsiString);
var
  M: LongInt;
begin
  if not Cfg.ClimbAutoTier then
    Exit;
  M := DB.FindMap(MapName, False);
  if (M < 0) or ((DB.Maps[M].ClimbTier >= 1) and (DB.Maps[M].ClimbTier <= 6)) then
    Exit;
  if (M <= High(FClimbTierScored)) and (FClimbTierScored[M] = ClimbTierOf(M)) then
    Exit;
  ClimbRescoreMap(MapName);
end;

procedure TZSEngine.ClimbRescoreMap(const MapName: AnsiString);
var
  Places: TIntArray;
  Recs, Board, PlaceOf: TIntArray;
  Mode, k, j, Rank, Tier, Wr, M: LongInt;
  T: PClimbTime;
  A: ^TClimbAccount;
  V: Double;
  Scores, Counted: Boolean;
  { the records of the map sorted by their number, with their index in Recs: a place of the board is
    found by a binary search }
  Sorted, SortedAt: TIntArray;

  { a bottom-up merge sort of the numbers with their indexes: n log n however the records lie }
  procedure SortRecs;
  var
    n, Width, Lo, Mid, Hi, a, b, o: LongInt;
    TmpV, TmpI: TIntArray;
  begin
    n := Length(Recs);
    SetLength(Sorted, n);
    SetLength(SortedAt, n);
    for a := 0 to n - 1 do
    begin
      Sorted[a] := Recs[a];
      SortedAt[a] := a;
    end;
    TmpV := nil;
    TmpI := nil;
    SetLength(TmpV, n);
    SetLength(TmpI, n);
    Width := 1;
    while Width < n do
    begin
      Lo := 0;
      while Lo < n do
      begin
        Mid := Min(Lo + Width, n);
        Hi := Min(Lo + 2 * Width, n);
        a := Lo;
        b := Mid;
        o := Lo;
        while (a < Mid) or (b < Hi) do
        begin
          if (b >= Hi) or ((a < Mid) and (Sorted[a] <= Sorted[b])) then
          begin
            TmpV[o] := Sorted[a];
            TmpI[o] := SortedAt[a];
            Inc(a);
          end
          else
          begin
            TmpV[o] := Sorted[b];
            TmpI[o] := SortedAt[b];
            Inc(b);
          end;
          Inc(o);
        end;
        Lo := Hi;
      end;
      for a := 0 to n - 1 do
      begin
        Sorted[a] := TmpV[a];
        SortedAt[a] := TmpI[a];
      end;
      Width := Width * 2;
    end;
  end;

  function RecIndex(Rec: LongInt): LongInt;
  var
    Lo, Hi, Mid: LongInt;
  begin
    Lo := 0;
    Hi := High(Sorted);
    while Lo <= Hi do
    begin
      Mid := (Lo + Hi) div 2;
      if Sorted[Mid] = Rec then
        Exit(SortedAt[Mid]);
      if Sorted[Mid] < Rec then
        Lo := Mid + 1
      else
        Hi := Mid - 1;
    end;
    Result := -1;
  end;

begin
  M := DB.FindMap(MapName, False);
  FSeasonCacheId:=0;
  Inc(FClimbScoreGen);
  Tier := ClimbTierOf(M);
  { the tier these points are worked out with (ClimbAutoTierCheck) }
  if M >= 0 then
  begin
    if M > High(FClimbTierScored) then
      SetLength(FClimbTierScored, M + 1);
    FClimbTierScored[M] := Tier;
  end;
  { [Climb] RankedMaps (7.5.0): a map without points keeps its places and records on its own boards;
    with marked it counts for no maps, records or top 3 places of an account either (with all a map
    marked broken still does, as before). Which maps count changes only through ClimbRankedChanged,
    which counts everything again, so what a record added before is what it adds now. }
  Scores := ClimbMapScores(M);
  Counted := ClimbMapCounted(M);
  Recs := DB.Climb.OfMap(MapName);
  if FClimbDirty <> nil then
    FClimbDirty.Add(LowerCase(MapName));
  Sorted := nil;
  SortedAt := nil;
  SortRecs;
  PlaceOf := nil;
  SetLength(PlaceOf, Length(Recs));
  for Mode := CLIMB_PURE to CLIMB_COOP do
  begin
    Board := DB.Climb.Board(MapName, Mode);
    Wr := 0;
    if Length(Board) > 0 then
      Wr := DB.Climb[Board[0]]^.BestTicks;
    { COOP: a squad is one place - its members share it }
    if Mode = CLIMB_COOP then
      Places := CoopPlaces(Board)
    else
      Places := nil;
    for k := 0 to High(PlaceOf) do
      PlaceOf[k] := 0;
    for j := 0 to High(Board) do
    begin
      k := RecIndex(Board[j]);
      if k < 0 then
        Continue;
      if Mode = CLIMB_COOP then
        PlaceOf[k] := Places[j]
      else
        PlaceOf[k] := j + 1;
    end;
    for k := 0 to High(Recs) do
    begin
      T := DB.Climb[Recs[k]];
      if (T = nil) or (T^.Mode <> Mode) then
        Continue;
      Rank := PlaceOf[k];
      if Mode = CLIMB_COOP then
      begin
        { the value of the squad's place, the member's part of it }
        V := 0;
        if Rank > 0 then
          V := ClimbValue(Tier, Rank, Places[High(Places)], T^.BestTicks, Wr, CLIMB_PURE) * CoopShare(T^.BestRun,
            T^.AccountId) / 1000;
      end
      else
        V := ClimbValue(Tier, Rank, Length(Board), T^.BestTicks, Wr, Mode);
      if not Scores then
        V := 0;
      A := ClimbAccPtr(T^.AccountId);
      if A <> nil then
      begin
        if Mode = CLIMB_PURE then
        begin
          A^.Pure := A^.Pure + V - T^.Points;
          if Counted then
          begin
            A^.Maps := A^.Maps + Ord(Rank > 0) - Ord(T^.Rank > 0);
            A^.Records := A^.Records + Ord(Rank = 1) - Ord(T^.Rank = 1);
            A^.Top3 := A^.Top3 + Ord((Rank >= 1) and (Rank <= 3)) - Ord((T^.Rank >= 1) and (T^.Rank <= 3));
          end;
        end
        else if Mode = CLIMB_COOP then
        begin
          A^.Coop := A^.Coop + V - T^.Points;
          { 7.9.0: the records of the SAVE and the COOP boards, the second key of their rankings (as the website's) }
          if Counted then
            A^.CoopRecords := A^.CoopRecords + Ord(Rank = 1) - Ord(T^.Rank = 1);
        end
        else
        begin
          A^.Save := A^.Save + V - T^.Points;
          if Counted then
            A^.SaveRecords := A^.SaveRecords + Ord(Rank = 1) - Ord(T^.Rank = 1);
        end;
      end;
      T^.Points := V;
      T^.Rank := Rank;
    end;
  end;
end;

procedure TZSEngine.ClimbRescoreAll;
var
  k: LongInt;
  T: PClimbTime;
  Names: TStringArray;
begin
  DB.Climb.NeedRescore := False;
  if Cfg.ClimbEnabled and not FReadOnly then
    ClimbRepairFirsts;
  FClimbAcc := nil;
  for k := 0 to DB.Climb.Places - 1 do
  begin
    T := DB.Climb[k];
    if T <> nil then
    begin
      T^.Points := 0;
      T^.Rank := 0;
    end;
  end;
  Names := DB.Climb.MapNames;
  for k := 0 to High(Names) do
    ClimbRescoreMap(Names[k]);
end;
