{ zs_engine_balance_view.inc - team balance: what the game thread reads, and how good the predictions are
  (part of zs_engine) }

{ ---------------- the game thread's view ---------------- }

procedure TZSEngine.BalRefreshSnapshot;
var
  Snap: TBalSnapshot;
  S: LongInt;
begin
  Bal.Dirty := False;
  Snap.Valid := True;
  Snap.Assign := BalanceActive and Cfg.BalanceAssignJoins;
  Snap.TeamCount := BalTeams(Snap.TeamNo);
  Snap.Params := BalParamsFor(Snap.TeamCount);
  Snap.Tolerance := Cfg.BalanceJoinTolerance / 100;
  Snap.MaxSpread := Cfg.BalanceMaxCountDiff;
  Snap.MinPlayers := Cfg.BalanceMinPlayers;
  for S := 1 to MAX_PLAYERS do
  begin
    Snap.Players[S].Active := Live[S].Active;
    Snap.Players[S].Team := Live[S].Team;
    Snap.Players[S].Counts := Live[S].Active and (Live[S].Human or Cfg.BalanceCountBots);
    Snap.Players[S].Human := Live[S].Active and Live[S].Human;
    if Snap.Assign and Snap.Players[S].Counts then
      Snap.Players[S].Power := BalPowerOf(S)
    else
      Snap.Players[S].Power := 0;
    Snap.Players[S].LockTeam := Bal.Slots[S].LockTeam;
    Snap.Players[S].Locked := Bal.Slots[S].LockUntil > GameTick;
  end;
  Snap.Expected := Copy(Bal.Expected);
  Snap.SeenId := Bal.SeenId;
  EnterCriticalSection(FBalLock);
  try
    FBalPublished := Snap;
  finally
    LeaveCriticalSection(FBalLock);
  end;
end;

{ how many players the biggest team has more than the smallest, with one more player in team Plus }
function BalSpreadWith(Cnt: TBalTeamCounts; TeamCount, Plus: LongInt): LongInt;
begin
  Inc(Cnt[Plus]);
  Result := BalSpread(Cnt, TeamCount);
end;

{ Called by main.pas on the game thread before a player enters Team. The answer is the team to use,
  or -1 to keep a player who already plays where they are. It never waits for the engine. }
function TZSEngine.TeamJoinAdvice(Slot, Team, OldTeam, Tick: LongInt): LongInt;
var
  Pow, After: TBalTeamValues;
  Cnt: TBalTeamCounts;
  k, t, S, Req, Best, Id, Humans, Old, Spread, Keep: LongInt;
  JoinPower, BestOther: Double;
  IsNew, Known, Locked: Boolean;
  Ev: TZSEvent;
begin
  Result := Team;
  { whoever waits for the login or for Steam goes on watching; the team is noted, they get there afterwards }
  if (Slot >= 1) and (Slot <= MAX_PLAYERS) and (Team <> TEAM_SPEC) and (OldTeam >= 0) and (OldTeam <= TEAM_SPEC) then
    if FHeld[Slot] <> 0 then
    begin
      InterlockedExchange(FTeamAsk[Slot], Team + 1);
      Exit(-1);
    end;
  { [Climb]: every climber plays in one team (the spectators stay where they are) }
  if (ClimbWant <> 0) and (Team >= TEAM_ALPHA) and (Team <= TEAM_DELTA) and (Team <> ClimbTeamNo) and
     (ClimbTeamNo >= TEAM_ALPHA) and (ClimbTeamNo <= TEAM_DELTA) then
    Exit(ClimbTeamNo);
  if (ClimbWant <> 0) and (ClimbTeamNo = 0) and (Team in [TEAM_CHARLIE, TEAM_DELTA]) then
    Exit(TEAM_ALPHA);
  Id := 0;
  JoinPower := 1;
  { Soldat needs its answer before the callback returns. If the worker is in the
    middle of publishing, use the previous complete snapshot for this decision. }
  if TryEnterCriticalSection(FBalLock) <> 0 then
    try
      FBalSnap := FBalPublished;
    finally
      LeaveCriticalSection(FBalLock);
    end;
  if FBalSnap.Valid and FBalSnap.Assign then
  begin
    Req := BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, Team);
    { the spectators and team 0 are nobody's business }
    if Req < 0 then
      Exit;
    IsNew := (OldTeam < 0) or (OldTeam > TEAM_SPEC);
    Known := (Slot >= 1) and (Slot <= MAX_PLAYERS) and FBalSnap.Players[Slot].Active and not IsNew;
    for t := 0 to BAL_MAX_TEAMS - 1 do
    begin
      Pow[t] := 0;
      Cnt[t] := 0;
    end;
    for S := 1 to MAX_PLAYERS do
    begin
      if (S = Slot) or not FBalSnap.Players[S].Active or not FBalSnap.Players[S].Counts then
        Continue;
      t := BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, FBalSnap.Players[S].Team);
      if t < 0 then
        Continue;
      Pow[t] := Pow[t] + FBalSnap.Players[S].Power;
      Inc(Cnt[t]);
    end;
    { joins that are on their way: seen by the engine, or asked since its last look }
    for k := 0 to High(FBalSnap.Expected) do
    begin
      S := FBalSnap.Expected[k].Slot;
      if (S > 0) and (S = Slot) then
        Continue;
      { already counted as a player of that team }
      if (S >= 1) and (S <= MAX_PLAYERS) and FBalSnap.Players[S].Active and
         (FBalSnap.Players[S].Team = FBalSnap.Expected[k].Team) then
        Continue;
      t := BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, FBalSnap.Expected[k].Team);
      if t >= 0 then
      begin
        Pow[t] := Pow[t] + FBalSnap.Expected[k].Power;
        Inc(Cnt[t]);
      end;
    end;
    Keep := 0;
    for k := 0 to High(FJoinReqs) do
    begin
      if (FJoinReqs[k].Id <= FBalSnap.SeenId) or (Tick - FJoinReqs[k].Tick > BAL_EXPECT_TICKS) then
        Continue;
      if Keep <> k then FJoinReqs[Keep] := FJoinReqs[k];
      Inc(Keep);
      if (FJoinReqs[k].Slot > 0) and (FJoinReqs[k].Slot = Slot) then Continue;
      t := BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, FJoinReqs[k].Team);
      if t >= 0 then
      begin
        Pow[t] := Pow[t] + FJoinReqs[k].Power;
        Inc(Cnt[t]);
      end;
    end;
    if Keep <> Length(FJoinReqs) then SetLength(FJoinReqs, Keep);
    { a player on the server is known; a new one is taken for the median until the engine knows more }
    if Known then
      JoinPower := FBalSnap.Players[Slot].Power;
    { fewer humans in the teams than MinPlayers: no strength is judged and no lock holds (three players:
      the strongest may play alone against the other two). The team asked for is kept unless it leaves
      the numbers more uneven than MaxCountDiff and than they are; then the smallest team. }
    Humans := 0;
    for S := 1 to MAX_PLAYERS do
      if (S <> Slot) and FBalSnap.Players[S].Active and FBalSnap.Players[S].Human and
         (BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, FBalSnap.Players[S].Team) >= 0) then
        Inc(Humans);
    if not Known or FBalSnap.Players[Slot].Human then
      Inc(Humans);
    if Humans < FBalSnap.MinPlayers then
    begin
      Best := 0;
      for t := 1 to FBalSnap.TeamCount - 1 do
        if Cnt[t] < Cnt[Best] then
          Best := t;
      Old := BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, OldTeam);
      if Old < 0 then
        Old := Best;
      Spread := BalSpreadWith(Cnt, FBalSnap.TeamCount, Old);
      if Spread < FBalSnap.MaxSpread then
        Spread := FBalSnap.MaxSpread;
      if BalSpreadWith(Cnt, FBalSnap.TeamCount, Req) <= Spread then
        Result := Team
      else
        Result := FBalSnap.TeamNo[Best];
    end
    else
    begin
      Best := BalBestJoin(Pow, Cnt, FBalSnap.TeamCount, FBalSnap.Params, JoinPower, True, FBalSnap.MaxSpread, Req, After);
      Locked := Known and FBalSnap.Players[Slot].Locked and (FBalSnap.Players[Slot].LockTeam = Team);
      if not Locked and (After[Req] <= After[Best] + FBalSnap.Tolerance) then
        Result := Team
      else if Best <> Req then
        Result := FBalSnap.TeamNo[Best]
      else
      begin
        { the team asked for is the best, but locked: the best of the others }
        Result := -1;
        BestOther := 9;
        for t := 0 to FBalSnap.TeamCount - 1 do
          if (t <> Req) and (After[t] < BestOther) then
          begin
            BestOther := After[t];
            Result := FBalSnap.TeamNo[t];
          end;
      end;
    end;
    { a player who plays in a team stays there instead of being sent somewhere not asked for; one
      who leaves a team the balance does not even (Charlie or Delta in CTF, where a script moves him
      out of it) goes on to the team the balance prefers: a refusal would keep him where he is }
    if (Result <> Team) and (BalTeamIndexOf(FBalSnap.TeamNo, FBalSnap.TeamCount, OldTeam) >= 0) then
      Result := -1;
    { a new player is never refused: the server would treat that as a full server }
    if IsNew and (Result < TEAM_ALPHA) then
      Result := FBalSnap.TeamNo[Best];
    if ((Result >= TEAM_ALPHA) and (Result <> OldTeam)) or (Result <> Team) then
    begin
      Inc(FJoinReqId);
      Id := FJoinReqId;
      k := Length(FJoinReqs);
      SetLength(FJoinReqs, k + 1);
      FJoinReqs[k].Id := Id;
      FJoinReqs[k].Slot := Slot;
      FJoinReqs[k].Team := Result;
      FJoinReqs[k].Power := JoinPower;
      FJoinReqs[k].Tick := Tick;
      FJoinReqs[k].Requested := Team;
      FJoinReqs[k].Note := Result <> Team;
    end;
  end;
  if Id > 0 then
  begin
    Ev := NewEvent(zeTeamRequest);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Id;
    Ev.I[1] := Team;
    Ev.I[2] := Result;
    Ev.I[3] := OldTeam;
    Ev.F[0] := JoinPower;
    PushEvent(Ev);
  end;
end;

{ ---------------- how good the predictions are ---------------- }

procedure TZSEngine.BalAddHistory(const R: TBalRecord; Save: Boolean);
begin
  if Length(Bal.History) < BAL_HISTORY_MAX then
    SetLength(Bal.History, BAL_HISTORY_MAX);
  Bal.History[Bal.HistoryNext] := R;
  Bal.History[Bal.HistoryNext].Strength := Copy(R.Strength);
  Bal.History[Bal.HistoryNext].Team := Copy(R.Team);
  Bal.History[Bal.HistoryNext].Weight := Copy(R.Weight);
  Bal.HistoryNext := (Bal.HistoryNext + 1) mod BAL_HISTORY_MAX;
  if Bal.HistoryCount < BAL_HISTORY_MAX then
    Inc(Bal.HistoryCount);
  if Save then
    AppendLog('teambalance-history.log', BalRecordText(R));
  { tune again every ten matches; with a full history the count no longer grows, so the matches
    are counted separately }
  Inc(Bal.SinceFit);
  if (Bal.HistoryCount >= 30) and (Bal.SinceFit >= 10) then
  begin
    BalFit(Bal.History, Bal.HistoryCount, Bal.FitSize, Bal.FitDouble, Bal.FitBrier);
    Bal.FitCount := Bal.HistoryCount;
    Bal.SinceFit := 0;
  end;
end;

procedure TZSEngine.BalLoadHistory;
var
  F: TFileStream;
  L: TStringList;
  Data, Path: AnsiString;
  k: LongInt;
  R: TBalRecord;
begin
  if LogDir = '' then
    Exit;
  Path := StorePath(LogDir, 'teambalance-history.log');
  if not FileExists(Path) then
    Exit;
  Data := '';
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      if F.Size > 256 * 1024 then
        F.Position := F.Size - 256 * 1024;
      SetLength(Data, F.Size - F.Position);
      if Length(Data) > 0 then
        F.ReadBuffer(Data[1], Length(Data));
    finally
      F.Free;
    end;
  except
    Exit;
  end;
  L := TStringList.Create;
  try
    L.Text := Data;
    { one fit after the whole file instead of one every ten lines of it: a full history would
      otherwise be fitted some 37 times at start-up, half a second of the engine thread }
    Bal.SinceFit := -2 * BAL_HISTORY_MAX;
    for k := Max(0, L.Count - BAL_HISTORY_MAX) to L.Count - 1 do
      if BalParseRecord(L[k], R) then
        BalAddHistory(R, False);
    if Bal.HistoryCount >= 30 then
    begin
      BalFit(Bal.History, Bal.HistoryCount, Bal.FitSize, Bal.FitDouble, Bal.FitBrier);
      Bal.FitCount := Bal.HistoryCount;
      Bal.SinceFit := 0;
    end
    else
      Bal.SinceFit := Bal.HistoryCount;
  finally
    L.Free;
  end;
end;

procedure TZSEngine.BalanceMatchEnd(Completed: Boolean);
var
  TeamNo: TBalTeamNos;
  S, T, n, Bin, DurTicks, Games: LongInt;
  P, O, Skill: Double;
  R: TBalRecord;
  AlphaWon: Boolean;
begin
  { a match cut short by a vote or an admin says little about the teams }
  if not Completed or not TeamGame or (BalTeams(TeamNo) <> 2) or (Bal.PredCount < 6) or
     (Match.TeamScore[TEAM_ALPHA] = Match.TeamScore[TEAM_BRAVO]) then
    Exit;
  AlphaWon := Match.TeamScore[TEAM_ALPHA] > Match.TeamScore[TEAM_BRAVO];
  P := Bal.PredSum / Bal.PredCount;
  if AlphaWon then
    O := 1
  else
    O := 0;
  Inc(DB.Server.BalPredCount);
  DB.Server.BalBrierSum := DB.Server.BalBrierSum + Sqr(P - O);
  Bin := EnsureRange(Trunc(P * 10), 0, 9);
  Inc(DB.Server.BalBinCount[Bin]);
  if AlphaWon then
    Inc(DB.Server.BalBinWins[Bin]);
  DB.TouchServer;

  { the line-up for tuning: everybody by the share of the match played in Alpha and Bravo }
  DurTicks := Max(1, GameTick - Match.StartTick);
  BalEnsureReference;
  R.Median := Bal.Median;
  R.Bias := BalAlphaBias;
  R.AlphaWon := AlphaWon;
  R.Strength := nil;
  R.Team := nil;
  R.Weight := nil;
  n := 0;
  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active or (not Live[S].Human and not Cfg.BalanceCountBots) then
      Continue;
    for T := TEAM_ALPHA to TEAM_BRAVO do
      if Live[S].TeamTicks[T] > 0 then
      begin
        SetLength(R.Strength, n + 1);
        SetLength(R.Team, n + 1);
        SetLength(R.Weight, n + 1);
        R.Strength[n] := BalBase(S, Skill, Games);
        R.Team[n] := T - 1;
        R.Weight[n] := Min(1.0, Live[S].TeamTicks[T] / DurTicks);
        Inc(n);
      end;
  end;
  if n >= 2 then
    BalAddHistory(R, not FReadOnly);
end;

{ another balancer on the server would fight this one }
procedure TZSEngine.BalCheckOthers;
var
  SR: TSearchRec;
  Root: AnsiString;
begin
  if not Cfg.BalanceEnabled then
    Exit;
  Root := ExtractFileDir(ExcludeTrailingPathDelimiter(ExpandFileName(ScriptDir)));
  if FindFirst(IncludeTrailingPathDelimiter(Root) + '*', faDirectory, SR) = 0 then
  try
    repeat
      if (SR.Attr and faDirectory <> 0) and (Pos('cube', LowerCase(SR.Name)) > 0) then
        WriteServer('[ZitroStats] WARNING: scripts/' + SR.Name + ' looks like another team balancer. ' +
          'Two balancers move players against each other: turn one of them off.');
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
end;
