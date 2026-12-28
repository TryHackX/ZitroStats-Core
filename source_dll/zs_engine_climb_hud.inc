{ ---------------- the HUD line (drawn by the game thread, zs_climb_show) ---------------- }

{ once a second: the lines of the climbers (a pause, a save, the board may have changed) }
procedure TZSEngine.ClimbTimers(NowMs: Int64);
var
  Msg: AnsiString;
  RunId: LongInt;
begin
  ClimbReadPump;
  { what the cutting of the runs' demos says }
  while DemoCutterTake(Msg) do
    WriteServer('[ZitroStats] climb: ' + Msg);
  { a run whose demo was just written goes to the SQL mirror again, with the demo: it went at its
    finish, before the cut, and would get the demo only with the hourly whole pass }
  while DemoCutterTakeDone(RunId) do
    DB.Climb.RunFilesChanged(RunId);
  if not ClimbOn or (NowMs - FClimbHudMs < 1000) then
    Exit;
  FClimbHudMs := NowMs;
  ClimbHudAll;
end;

{ the line of S for the game thread: its mode, the tick the run started (the game thread counts the
  time from it), the time to show while no run goes (the last finish, or 0), the best and the record.
  Only what changed is published. }
procedure TZSEngine.ClimbHudPublish(S: LongInt; Show: Boolean; const Ev: AnsiString);
var
  Idx, k, Mode, n, Rank, StartAt, Frozen: LongInt;
  Board: TIntArray;
  Head, Tail, PB, WR, Key: AnsiString;
  Running: Boolean;
  CR: PClimbRunRec;
begin
  if not SlotValid(S) then
    Exit;
  { what the game thread may foretell of the clock: everything in PURE, only the capture in SAVE (a
    load goes on with the run), nothing on a coop map (the clock is the team's) }
  if ClimbCoopMap then
    ShowSetHudPredict(S, HUD_PRED_NONE)
  else if ClimbModeOf(S) = CLIMB_PURE then
    ShowSetHudPredict(S, HUD_PRED_ALL)
  else
    ShowSetHudPredict(S, HUD_PRED_CAPTURE);
  if not Show then
  begin
    if FClimbHudKey[S] <> '-' then
    begin
      FClimbHudKey[S] := '-';
      ShowSetHud(S, False, False, 0, 0, '', '');
    end;
    Exit;
  end;
  if ClimbCoopMap then
  begin
    Head := 'COOP';
    with FCoop[ClimbCoopSide(S)] do
    begin
      Running := Active and (FPausedSince = 0);
      StartAt := StartTick;
      Frozen := LastTicks;
      if Active and (FPausedSince <> 0) then
        Frozen := FPausedSince - StartTick;
    end;
    Board := ClimbCurrentBoard(CLIMB_COOP);
    WR := '-';
    if Length(Board) > 0 then
    begin
      CR := DB.Climb.Run(DB.Climb[Board[0]]^.BestRun);
      WR := FormatClimbTicks(DB.Climb[Board[0]]^.BestTicks);
      if CR <> nil then
        WR := WR + ' ' + Copy(CR^.PlayerName, 1, 40);
    end;
    Tail := ' | WR ' + WR + Ev;
  end
  else
  begin
    Running := FClimb[S].Running and (FClimb[S].MapSerial = FMapSerial);
    if Running then
      Mode := FClimb[S].Mode
    else
      Mode := ClimbModeOf(S);
    StartAt := FClimb[S].StartTick;
    Frozen := FClimb[S].LastTicks;
    { a pause: the time stands }
    if Running and (FPausedSince <> 0) then
    begin
      Running := False;
      Frozen := Max(0, FPausedSince - FClimb[S].StartTick);
    end;
    Head := ClimbModeTitle(Mode);
    if (Mode = CLIMB_SAVE) and (FClimb[S].SaveCount > 0) then
      Head := Head + Format(' (%d)', [FClimb[S].SaveCount]);
    Board := ClimbCurrentBoard(Mode);
    PB := '-';
    Idx := Identity.ProfileIndex(S);
    if DB.Valid(Idx) then
    begin
      k := DB.Climb.Find(DB.Profiles[Idx]^.ID, Mode, Match.MapName);
      if (k >= 0) and ClimbCounts(DB.Climb[k]^) then
      begin
        Rank := 0;
        for n := 0 to High(Board) do
          if Board[n] = k then
            Rank := n + 1;
        PB := Format('%s (#%d)', [FormatClimbTicks(DB.Climb[k]^.BestTicks), Rank]);
      end;
    end;
    if Length(Board) > 0 then
      WR := FormatClimbTicks(DB.Climb[Board[0]]^.BestTicks) + ' ' + ClimbAccountName(DB.Climb[Board[0]]^.AccountId)
    else
      WR := '-';
    Tail := Format(' | PB %s | WR %s', [PB, WR]) + Ev;
  end;
  Key := Format('%d|%d|%d|%s|%s', [Ord(Running), StartAt, Frozen, Head, Tail]);
  if Key = FClimbHudKey[S] then
    Exit;
  FClimbHudKey[S] := Key;
  ShowSetHud(S, True, Running, StartAt, Frozen, Head, Tail);
end;

{ the line as text, for the tests: what the game thread shows now, give or take the time }
function TZSEngine.ClimbHudText(S: LongInt): AnsiString;
begin
  Result := FClimbHudKey[S];
end;

procedure TZSEngine.ClimbHudAll;
var
  S: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human then
      RefreshHud(S, False);
end;

{ ---------------- the engine loop ---------------- }

{ a reload of the script: the ghost and the saves of the players again }
procedure TZSEngine.ClimbResend;
var
  k: LongInt;
begin
  if FRpSlot = 0 then
    ClimbReplayBot(False, '', True)
  else if not ClimbOn or (Cfg.ClimbReplayBots = 0) or not ClimbBotMapAllowed then
    ClimbReplayStop(FRpSlot, True);
  ClimbGhostApply(True);
  for k := 1 to MAX_PLAYERS do
  begin
    if (FRaceKind[k] <> 0) or (FTrailKind[k] <> 0) then ClimbRaceApply(k, True);
    if ClimbOn and (FClimb[k].SaveCount > 0) then ClimbSpawnAt(k);
  end;
end;

{ an account got another number, was merged or removed: the points again; removed runs: their replays and demos go,
  and their rows on the website }
procedure TZSEngine.ClimbHousekeeping;
var
  Gone: TIntArray;
  k: LongInt;
begin
  { the maps that give points changed (a shared database): everything counted again, once }
  if FReady and FClimbRankedLater then
    ClimbRankedFlush;
  if FReady and DB.Climb.NeedRescore then
    ClimbRescoreAll;
  Gone := DB.Climb.TakeRemovedRuns;
  for k := 0 to High(Gone) do
  begin
    ClimbDeleteFile(Self, ClimbReplayFile(Gone[k]));
    ClimbDeleteFile(Self, ClimbRunDemoFile(Gone[k]));
    SetLength(FClimbGoneRuns, Length(FClimbGoneRuns) + 1);
    FClimbGoneRuns[High(FClimbGoneRuns)] := Gone[k];
  end;
end;
