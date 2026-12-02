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

function TZSEngine.ClimbAccountRank(AccountId, Mode: LongInt; out Points: Double): LongInt;
var
  k: LongInt;
  function Score(Id: LongInt): Double;
  var
    A: TClimbAccount;
  begin
    A := ClimbAccountOf(Id);
    case Mode of
      CLIMB_SAVE: Result := A.Save;
      CLIMB_COOP: Result := A.Coop;
      else Result := A.Pure;
    end;
  end;
begin
  Points := Score(AccountId);
  if Points <= 0 then Exit(0);
  Result := 1;
  for k := 0 to DB.ProfileCount - 1 do
    if DB.Valid(k) and (Score(DB.Profiles[k]^.ID) > Points) then Inc(Result);
end;

function TZSEngine.ClimbSuggestTier(M: LongInt; out RunsPerFinish: Double; out Triers: LongInt): LongInt;
var
  Recs: TIntArray;
  k: LongInt;
  T: PClimbTime;
begin
  Result := 0;
  RunsPerFinish := 0;
  Triers := 0;
  if (M < 0) or (M >= DB.MapCount) then
    Exit;
  Recs := DB.Climb.OfMap(DB.Maps[M].MapName);
  for k := 0 to High(Recs) do
  begin
    T := DB.Climb[Recs[k]];
    if (T <> nil) and (T^.Mode = CLIMB_PURE) and (T^.Attempts > 0) then
      Inc(Triers);
  end;
  RunsPerFinish := DB.Maps[M].ClimbAttempts / Max(1, DB.Maps[M].ClimbFinishes);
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
procedure TZSEngine.ClimbRescoreMap(const MapName: AnsiString);
var
  Places: TIntArray;
  Recs, Board, PlaceOf: TIntArray;
  Mode, k, j, Rank, Tier, Wr, M: LongInt;
  T: PClimbTime;
  A: ^TClimbAccount;
  V: Double;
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
  Tier := ClimbTierOf(M);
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
      A := ClimbAccPtr(T^.AccountId);
      if A <> nil then
      begin
        if Mode = CLIMB_PURE then
        begin
          A^.Pure := A^.Pure + V - T^.Points;
          A^.Maps := A^.Maps + Ord(Rank > 0) - Ord(T^.Rank > 0);
          A^.Records := A^.Records + Ord(Rank = 1) - Ord(T^.Rank = 1);
          A^.Top3 := A^.Top3 + Ord((Rank >= 1) and (Rank <= 3)) - Ord((T^.Rank >= 1) and (T^.Rank <= 3));
        end
        else if Mode = CLIMB_COOP then
          A^.Coop := A^.Coop + V - T^.Points
        else
          A^.Save := A^.Save + V - T^.Points;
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
