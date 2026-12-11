{ ---------------- coop maps: the chain of the flag ---------------- }

const
  { a throw caught by another player this soon is a pass }
  COOP_PASS_TICKS = 5 * TICKS_PER_SECOND;
  { a chain nobody touched for this long is over }
  COOP_STALE_TICKS = 10 * 60 * TICKS_PER_SECOND;
  { a grab this close to the base of the flag starts a new chain (the flag went back) }
  COOP_BASE_PIXELS = 40;

function TZSEngine.ClimbCoopMap: Boolean;
var
  M: LongInt;
begin
  M := Match.MapIndex;
  Result := (M >= 0) and (M < DB.MapCount) and (DB.Maps[M].ClimbType = CLIMB_TYPE_COOP);
end;

function TZSEngine.ClimbCoopSide(S: LongInt): LongInt;
var
  Team: LongInt;
begin
  if SlotValid(S) and (Live[S].Team in [TEAM_ALPHA..TEAM_DELTA]) then Exit(Live[S].Team);
  for Team := TEAM_ALPHA to TEAM_DELTA do
    if FCoop[Team].Active then Exit(Team);
  Result := ClimbBotTeam;
end;

procedure TZSEngine.ClimbCoopReset(var Chain: TCoopChain);
begin
  Chain.Active := False;
  Chain.Held := False;
  Chain.Thrown := False;
  Chain.Paused := False;
  Chain.Count := 0;
  Chain.Links := nil;
end;

function TZSEngine.ClimbCoopLastRun: LongInt;
begin
  Result := FCoopLastRun;
end;

{ the flag of a coop map: a grab starts the chain (the team's time from the run of the first carrier)
  or adds a carrier - a pass when another player threw it to him a moment before; a drop or a throw
  ends a carrier; the capture ends the run of the team }
procedure TZSEngine.ClimbCoopFlag(S, Kind, FlagTeam, Tick: LongInt; X, Y: Single);
var
  M, Idx, Team: LongInt;
  Chain: ^TCoopChain;
  BX, BY: Single;
  NearBase: Boolean;
begin
  Team := Live[S].Team;
  if not (Team in [TEAM_ALPHA..TEAM_DELTA]) then Exit;
  if Kind = FLAG_RETURN then
  begin
    if FlagTeam = TEAM_ALPHA then Team := TEAM_BRAVO
    else if FlagTeam = TEAM_BRAVO then Team := TEAM_ALPHA else Exit;
  end
  else if (Kind <> FLAG_SCORE) and (FlagTeam = Team) then Exit;
  Chain := @FCoop[Team];
  case Kind of
    FLAG_GRAB:
      begin
        M := Match.MapIndex;
        NearBase := False;
        BX := 0;
        BY := 0;
        if (M >= 0) and (M < DB.MapCount) then
        begin
          if FlagTeam = TEAM_ALPHA then
          begin
            BX := DB.Maps[M].AlphaFlagX;
            BY := DB.Maps[M].AlphaFlagY;
          end
          else
          begin
            BX := DB.Maps[M].BravoFlagX;
            BY := DB.Maps[M].BravoFlagY;
          end;
          NearBase := ((BX <> 0) or (BY <> 0)) and (Hypot(X - BX, Y - BY) < COOP_BASE_PIXELS);
        end;
        if Chain^.Active and not Chain^.Held and (NearBase or (Tick - Chain^.LastTick > COOP_STALE_TICKS) or (Chain^.MapSerial <> FMapSerial)) then
          ClimbCoopReset(Chain^);
        { a run of the team starts with the flag taken from its base (where the base is known) }
        if not Chain^.Active and ((BX <> 0) or (BY <> 0)) and not NearBase then
        begin
          Say(S, 'This flag was not taken from its base: no coop run is timed until it goes back there.', CLR_WARN);
          Exit;
        end;
        { the flag taken while somebody held it (his drop was not seen): his link ends here }
        if Chain^.Active and Chain^.Held and (Chain^.Count > 0) then
        begin
          if Chain^.Links[Chain^.Count - 1].Slot = S then Exit;
          Chain^.Links[Chain^.Count - 1].EndTick := Tick;
          Chain^.Links[Chain^.Count - 1].EX := X;
          Chain^.Links[Chain^.Count - 1].EY := Y;
          Chain^.Links[Chain^.Count - 1].Ended := True;
          Chain^.Held := False;
        end;
        if not Chain^.Active then
        begin
          Chain^.Active := True;
          Chain^.Count := 0;
          Chain^.MapSerial := FMapSerial;
          Chain^.StartTick := Tick;
          Chain^.Route := FCheckpointRoute;
          Chain^.Paused := False;
          if FClimb[S].Running and (FClimb[S].MapSerial = FMapSerial) and (FClimb[S].StartTick >= Chain^.Ended) then
          begin
            Chain^.StartTick := Min(Tick, FClimb[S].StartTick);
            Chain^.Route := FClimb[S].CheckpointRoute;
            { 7.7.0: the time of the team began with this run - a pause in it is a pause of the team's }
            Chain^.Paused := FClimb[S].Paused;
          end;
          Say(S, 'You have the flag: the coop run of your team is on. Carry it, throw it to a mate, cap it.', CLR_HINT);
          ClimbHudAll;
        end
        else if not Chain^.Held and Chain^.Thrown and (Chain^.DropSlot <> S) and (Tick - Chain^.DropTick <= COOP_PASS_TICKS) and
          (Chain^.Count > 0) then
          Chain^.Links[Chain^.Count - 1].Passed := True;
        if Chain^.Count >= Length(Chain^.Links) then
          SetLength(Chain^.Links, Chain^.Count * 2 + 8);
        FillChar(Chain^.Links[Chain^.Count], SizeOf(TCoopLink), 0);
        Chain^.Links[Chain^.Count].Slot := S;
        Idx := Identity.StatsIndex(S);
        if DB.Valid(Idx) then
          Chain^.Links[Chain^.Count].AccountId := DB.Profiles[Idx]^.ID;
        Chain^.Links[Chain^.Count].Name := Live[S].Name;
        Chain^.Links[Chain^.Count].GrabTick := Tick;
        Chain^.Links[Chain^.Count].GX := X;
        Chain^.Links[Chain^.Count].GY := Y;
        Inc(Chain^.Count);
        Chain^.Held := True;
        Chain^.LastTick := Tick;
      end;
    FLAG_DROP, FLAG_THROWN:
      if Chain^.Active and Chain^.Held and (Chain^.Count > 0) and (Chain^.Links[Chain^.Count - 1].Slot = S) then
      begin
        Chain^.Links[Chain^.Count - 1].EndTick := Tick;
        Chain^.Links[Chain^.Count - 1].EX := X;
        Chain^.Links[Chain^.Count - 1].EY := Y;
        Chain^.Links[Chain^.Count - 1].Ended := True;
        Chain^.Links[Chain^.Count - 1].Thrown := Kind = FLAG_THROWN;
        Chain^.Held := False;
        Chain^.Thrown := Kind = FLAG_THROWN;
        Chain^.DropTick := Tick;
        Chain^.DropSlot := S;
        Chain^.LastTick := Tick;
      end;
    FLAG_RETURN:
      if Chain^.Active and not Chain^.Held then
      begin
        ClimbCoopReset(Chain^);
        ClimbHudAll;
      end;
    FLAG_SCORE:
      if Chain^.Active and Chain^.Held and (Chain^.Count > 0) and (Chain^.Links[Chain^.Count - 1].Slot = S) and (Chain^.MapSerial = FMapSerial) then
        ClimbCoopFinish(Chain^, S, Tick, X, Y)
      else
        Say(S, 'Captured, but the chain of the flag was not seen from its first grab: no coop time.', CLR_WARN);
  end;
end;

{ the capture of a coop map: the team's time, every member's part - the way he carried the flag
  (straight lines from grab to drop, upwards counts twice), the time he held it, the passes he threw
  and the capture - and the times of the squad }
procedure TZSEngine.ClimbCoopFinish(var Chain: TCoopChain; S, Tick: LongInt; X, Y: Single);
var
  Ticks, k, j, n, M, Idx, RunId, WrOld, Biggest, Total, Place: LongInt;
  Q: TCoopMembers;
  Score: array of Double;
  Sum: Double;
  Map, Squad, Note, Part: AnsiString;
  CR: TClimbRunRec;
  R: PClimbTime;
  Board: TIntArray;
  NewWR, Waits, Better: Boolean;
  OldRuns: TIntArray;
begin
  OldRuns := nil;
  Map := Match.MapName;
  M := Match.MapIndex;
  if M >= DB.MapCount then
    M := -1;
  with Chain.Links[Chain.Count - 1] do
  begin
    EndTick := Tick;
    EX := X;
    EY := Y;
    Ended := True;
    Capped := True;
  end;
  Ticks := Max(1, Tick - Chain.StartTick);
  ClimbCountFinish(M, CLIMB_COOP, Ticks, Chain.Route);
  { the members, by account (a player without one is named, without a time) }
  Q := nil;
  for k := 0 to Chain.Count - 1 do
  begin
    n := -1;
    for j := 0 to High(Q) do
      if ((Chain.Links[k].AccountId > 0) and (Q[j].AccountId = Chain.Links[k].AccountId)) or
         ((Chain.Links[k].AccountId = 0) and (Q[j].AccountId = 0) and (Q[j].Name = Chain.Links[k].Name)) then
        n := j;
    if n < 0 then
    begin
      n := Length(Q);
      SetLength(Q, n + 1);
      FillChar(Q[n], SizeOf(Q[n]), 0);
      Q[n].AccountId := Chain.Links[k].AccountId;
      Q[n].Name := Chain.Links[k].Name;
    end;
    Inc(Q[n].Carried, Round(Hypot(Chain.Links[k].EX - Chain.Links[k].GX, Chain.Links[k].EY - Chain.Links[k].GY)));
    Inc(Q[n].Height, Max(0, Round(Chain.Links[k].GY - Chain.Links[k].EY)));
    Inc(Q[n].Holds, Max(0, Chain.Links[k].EndTick - Chain.Links[k].GrabTick));
    Inc(Q[n].Passes, Ord(Chain.Links[k].Passed));
    Q[n].Capped := Q[n].Capped or Chain.Links[k].Capped;
  end;
  { the parts: a pixel of the way 1, upwards 2 more, a second with the flag 10, a pass and the
    capture 300 each }
  Score := nil;
  SetLength(Score, Length(Q));
  Sum := 0;
  for k := 0 to High(Q) do
  begin
    Score[k] := 1 + Q[k].Carried + 2 * Q[k].Height + Q[k].Holds * 10 / TICKS_PER_SECOND + 300 * Q[k].Passes +
      300 * Ord(Q[k].Capped);
    Sum := Sum + Score[k];
  end;
  Total := 0;
  Biggest := 0;
  for k := 0 to High(Q) do
  begin
    Q[k].Share := Round(1000 * Score[k] / Sum);
    Inc(Total, Q[k].Share);
    if Q[k].Share > Q[Biggest].Share then
      Biggest := k;
  end;
  Inc(Q[Biggest].Share, 1000 - Total);
  Squad := '';
  for k := 0 to High(Q) do
  begin
    if Squad <> '' then
      Squad := Squad + ' + ';
    Squad := Squad + Q[k].Name;
  end;
  Squad := Copy(Squad, 1, 200);
  { the record of the map, the check of an admin (as for PURE runs) }
  Board := DB.Climb.Board(Map, CLIMB_COOP);
  WrOld := 0;
  if Length(Board) > 0 then
    WrOld := DB.Climb[Board[0]]^.BestTicks;
  NewWR := (WrOld = 0) or (Ticks < WrOld);
  { the place of the squad: the squads with a better time, one each }
  Place := 1;
  for k := 0 to High(Board) do
    if (DB.Climb[Board[k]]^.BestTicks < Ticks) and ((k = 0) or (DB.Climb[Board[k]]^.BestRun <> DB.Climb[Board[k - 1]]^.BestRun)) then
      Inc(Place);
  { every member's approved best before this run: a rejection takes him back to it }
  for k := 0 to High(Q) do
    if Q[k].AccountId > 0 then
    begin
      j := DB.Climb.Find(Q[k].AccountId, CLIMB_COOP, Map);
      if (j >= 0) and (DB.Climb[j]^.ApprovedTicks > 0) then
      begin
        Q[k].PrevTicks := DB.Climb[j]^.ApprovedTicks;
        Q[k].PrevDate := DB.Climb[j]^.ApprovedDate;
        if DB.Climb[j]^.BestTicks = DB.Climb[j]^.ApprovedTicks then
          Q[k].PrevRun := DB.Climb[j]^.BestRun;
      end;
    end;
  ClearClimbRun(CR);
  CR.AccountId := Chain.Links[Chain.Count - 1].AccountId;
  CR.Mode := CLIMB_COOP;
  CR.MapName := Map;
  CR.RouteId := ClimbSplitRoute(Chain.Route);
  if CR.RouteId <> 'mixed' then CR.RouteZones := FCheckpointZones;
  CR.Ticks := Ticks;
  CR.Date := Now;
  CR.PlayerName := Squad;
  CR.Squad := Q;
  if NewWR then
    CR.Flags := CR.Flags or CRF_WR;
  { 7.7.0 (G-10): a coop run with a pause waits for an admin as a solo one does }
  if Chain.Paused then
    CR.Flags := CR.Flags or CRF_PAUSED;
  ClimbClassifyFinish(CR, M, Place);
  Waits := CR.Status = CLIMB_PENDING;
  { the run belongs to the capper, or to the first member with an account; none: no run }
  if CR.AccountId = 0 then
    for k := 0 to High(Q) do
      if (CR.AccountId = 0) and (Q[k].AccountId > 0) then
        CR.AccountId := Q[k].AccountId;
  if CR.AccountId = 0 then
  begin
    Broadcast(Format('Coop: %s captured %s in %s (no account in the squad: no time)', [Squad, Map, FormatClimbTicks(Ticks)]),
      CLR_GOOD);
    ClimbCoopReset(Chain);
    Chain.Ended := Tick;
    Chain.LastTicks := Ticks;
    ClimbHudAll;
    Exit;
  end;
  RunId := ClimbAddRun(CR);
  FCoopLastRun := RunId;
  { the times of the members }
  for k := 0 to High(Q) do
  begin
    if Q[k].AccountId <= 0 then
      Continue;
    j := DB.Climb.Obtain(Q[k].AccountId, CLIMB_COOP, Map);
    R := DB.Climb[j];
    Inc(R^.Finishes);
    Inc(R^.Attempts);
    R^.LastDate := CR.Date;
    ClimbKeepApproved(R^, CR);
    Better := not ClimbCounts(R^) or (Ticks < R^.BestTicks);
    if Better then
    begin
      if R^.BestRun > 0 then
      begin
        SetLength(OldRuns, Length(OldRuns) + 1);
        OldRuns[High(OldRuns)] := R^.BestRun;
      end;
      R^.BestTicks := Ticks;
      R^.BestDate := CR.Date;
      R^.BestRun := RunId;
      R^.Status := CR.Status;
      R^.Splits := nil;
    end;
    DB.Climb.Touch(j, True);
    Idx := DB.IndexOfId(Q[k].AccountId);
    if not DB.Valid(Idx) then
      Continue;
    { an attempt and a finish, as on his COOP record above: a profile never has more finishes than attempts }
    Inc(DB.Profiles[Idx]^.ClimbFinishes);
    Inc(DB.Profiles[Idx]^.ClimbAttempts);
    DB.Touch(Idx);
    for n := 1 to MAX_PLAYERS do
      if Live[n].Active and (Identity.StatsIndex(n) = Idx) then
      begin
        Part := Format('Your part: %d%% - carried %d px (%d up), held %s', [(Q[k].Share + 5) div 10, Q[k].Carried,
          Q[k].Height, FormatClimbTicks(Q[k].Holds)]);
        if Q[k].Passes > 0 then
          Part := Part + Format(', %d pass(es)', [Q[k].Passes]);
        if Q[k].Capped then
          Part := Part + ', the capture';
        Say(n, Part + '.', CLR_HINT);
        Break;
      end;
  end;
  if M >= 0 then
  begin
    Inc(DB.Maps[M].ClimbFinishes);
    if DB.Maps[M].ClimbFirstId = 0 then
    begin
      DB.Maps[M].ClimbFirstId := CR.AccountId;
      DB.Maps[M].ClimbFirstTime := Now;
    end;
    DB.TouchMap(M);
  end;
  { a run of a squad that no member has as his best any more: superseded }
  for k := 0 to High(OldRuns) do
  begin
    Board := DB.Climb.OfMap(Map);
    Better := False;
    for j := 0 to High(Board) do
      if (DB.Climb[Board[j]] <> nil) and (DB.Climb[Board[j]]^.Mode = CLIMB_COOP) and (DB.Climb[Board[j]]^.BestRun = OldRuns[k]) then
        Better := True;
    if not Better then
      ClimbRetireRun(OldRuns[k]);
  end;
  ClimbRescoreMap(Map);
  PersistResult;
  Note := '';
  if Waits then
    Note := ' - waits for a check';
  if NewWR then
    Broadcast(Format('NEW COOP RECORD: %s - %s on %s%s', [Squad, FormatClimbTicks(Ticks), Map, Note]), CLR_TOP1)
  else
    Broadcast(Format('Coop: %s captured %s in %s (#%d)%s', [Squad, Map, FormatClimbTicks(Ticks), Place, Note]), CLR_GOOD);
  if Waits then
    NotifyAdmins(Format('[ZitroStats] climb: coop run #%d of %s on %s (%s) waits for a check: %s - /climb_pending',
      [RunId, Squad, Map, FormatClimbTicks(Ticks), ClimbFlagsText(CR.Flags)]), CLR_WARN);
  { the climb achievements of every member }
  for k := 0 to High(Q) do
    if Q[k].AccountId > 0 then
    begin
      Idx := DB.IndexOfId(Q[k].AccountId);
      if DB.Valid(Idx) then
        AfterProfileChange(Idx);
    end;
  ClimbCoopReset(Chain);
  Chain.Ended := Tick;
  Chain.LastTicks := Ticks;
  ClimbHudAll;
end;

{ !coop while a chain goes on: who carried the flag, how far, who threw it to whom }
function TZSEngine.ClimbCoopChain(S: LongInt): TStringArray;
var
  k, n: LongInt;
  Chain: ^TCoopChain;
  Line: AnsiString;
begin
  Result := nil;
  Chain := @FCoop[ClimbCoopSide(S)];
  if not Chain^.Active or (Chain^.Count = 0) then
    Exit;
  SetLength(Result, Chain^.Count + 1);
  Result[0] := Format('The chain of the flag: %s so far, %d carrier(s)', [FormatClimbTicks(Max(0, ClimbEstTick - Chain^.StartTick)),
    Chain^.Count]);
  n := 1;
  for k := 0 to Chain^.Count - 1 do
  begin
    Line := Format('%d. %s', [k + 1, Chain^.Links[k].Name]);
    if Chain^.Links[k].Ended then
    begin
      Line := Line + Format(' carried it %d px, %s', [Round(Hypot(Chain^.Links[k].EX - Chain^.Links[k].GX,
        Chain^.Links[k].EY - Chain^.Links[k].GY)), FormatClimbTicks(Chain^.Links[k].EndTick - Chain^.Links[k].GrabTick)]);
      if Chain^.Links[k].Passed then
        Line := Line + ' and passed it'
      else if Chain^.Links[k].Thrown then
        Line := Line + ' and threw it'
      else
        Line := Line + ' and dropped it';
    end
    else
      Line := Line + ' has it now';
    Result[n] := Line;
    Inc(n);
  end;
end;
