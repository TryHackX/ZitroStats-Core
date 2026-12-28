{ ---------------- the race marker, the trail, the ghost (!race, !trail, /climb_ghost) ---------------- }

procedure TZSEngine.ClimbReadReset;
var
  S: LongInt;
begin
  Inc(FReadEpoch);
  FReadViewer.Slot := 0;
  FReadWr := 0;
  FReadWanted := False;
  FWrRun := -1;
  FWrFrames := nil;
  FRaceWr := Default(TRacePath);
  FTrailCachePath := Default(TRacePath);
  FTrailCacheDots := Default(TRacePath);
  FRpCacheRun := 0;
  FRpCache := nil;
  for S := 1 to MAX_PLAYERS do
  begin
    FReadPb[S] := 0;
    FRacePb[S] := Default(TRacePath);
  end;
end;

function TZSEngine.ClimbReadable(RunNo: LongInt): Boolean;
var
  CR: PClimbRunRec;
begin
  CR := DB.Climb.Run(RunNo);
  Result := (CR <> nil) and CR^.Replay and SameText(CR^.MapName, Match.MapName);
end;

{ Called under StateLock. The reader only uses the immutable job and its own mailbox. }
procedure TZSEngine.ClimbReadPump;
var
  Job: TReplayRead;
  Data: TReplayData;
  S: LongInt;
  CR: PClimbRunRec;
begin
  if FReadBusy then
  begin
    if not FReplayReader.Take(Data) then Exit;
    FReadBusy := False;
    if ClimbOn and (Data.Job.Epoch = FReadEpoch) then ClimbReadApply(Data);
  end;
  if not FReadWanted then Exit;
  if not ClimbOn then
  begin
    ClimbReadReset;
    Exit;
  end;
  Job.Run := FReadViewer.Run;
  if FReadViewer.Slot = 0 then Job.Run := FReadWr;
  if Job.Run = 0 then
    for S := 1 to MAX_PLAYERS do
      if FReadPb[S] <> 0 then
      begin
        Job.Run := FReadPb[S];
        Break;
      end;
  if Job.Run = 0 then
  begin
    FReadWanted := False;
    Exit;
  end;
  Job.Epoch := FReadEpoch;
  Job.MapName := Match.MapName;
  Job.FileName := ClimbReplayFile(Job.Run);
  Job.DemoName := ClimbRunDemoFile(Job.Run);
  CR := DB.Climb.Run(Job.Run);
  if CR <> nil then
  begin
    Job.RunTicks := CR^.Ticks;
    Job.Mode := CR^.Mode;
  end;
  Job.TrailSpacing := 0;
  for S := 1 to MAX_PLAYERS do
    if ((FTrailKind[S] = RACE_WR) and (FReadWr = Job.Run)) or
       ((FTrailKind[S] = RACE_PB) and (FReadPb[S] = Job.Run)) then
    begin
      Job.TrailSpacing := Cfg.ClimbTrailSpacing;
      Break;
    end;
  if FReplayReader = nil then FReplayReader := TReplayReader.Create;
  FReplayReader.Submit(Job);
  FReadBusy := True;
end;

procedure TZSEngine.ClimbReadApply(const Data: TReplayData);
var
  RunNo, S: LongInt;
  CR: PClimbRunRec;
  Valid, Wr, Pb: Boolean;
  Msg: AnsiString;
begin
  RunNo := Data.Job.Run;
  CR := DB.Climb.Run(RunNo);
  Valid := ClimbReadable(RunNo) and (Length(Data.Frames) >= 2) and (CR^.Mode = Data.Mode);
  if Valid and (Data.Job.TrailSpacing > 0) then
  begin
    FTrailCachePath := Data.Path;
    FTrailCacheDots := Data.Dots;
    FTrailCacheSpacing := Data.Job.TrailSpacing;
  end;
  Wr := FReadWr = RunNo;
  if Wr then
  begin
    FReadWr := 0;
    if Valid and (ClimbRaceRun(0, RACE_WR) = RunNo) then
    begin
      FWrFrames := Data.Frames;
      FRaceWr := Data.Path;
    end;
  end;
  for S := 1 to MAX_PLAYERS do
  begin
    Pb := FReadPb[S] = RunNo;
    if Pb then
    begin
      FReadPb[S] := 0;
      if Valid and Live[S].Human and (ClimbRaceRun(S, RACE_PB) = RunNo) then
        FRacePb[S] := Data.Path;
    end;
    if (Wr and ((FRaceKind[S] = RACE_WR) or (FTrailKind[S] = RACE_WR))) or
       (Pb and ((FRaceKind[S] = RACE_PB) or (FTrailKind[S] = RACE_PB))) then
    begin
      ClimbRaceApply(S, True);
      if not Valid then Say(S, Format('The replay of run #%d cannot be read.', [RunNo]), CLR_HINT);
    end;
  end;
  if Wr then ClimbGhostApply(False);
  S := FReadViewer.Slot;
  if (S = 0) or (FReadViewer.Run <> RunNo) then Exit;
  FReadViewer.Slot := 0;
  if not Live[S].Active or not Live[S].Human or (FEngineSession[S] <> FReadViewer.Serial) or
     (InterlockedCompareExchange(FInputSession[S], 0, 0) <> FReadViewer.Serial) then Exit;
  if not Valid then
    Msg := Format('The replay of run #%d cannot be read.', [RunNo])
  else if (FReadViewer.Mode = REPLAY_RACE) and (ClimbRaceRun(S, FReadViewer.Kind) <> RunNo) then
    Msg := 'The race record changed while loading. Use !ghost to select it again.'
  else
  begin
    FRpCacheRun := RunNo;
    FRpCache := Data.Frames;
    if ClimbReplayStart(S, RunNo, FReadViewer.Mode, Msg, FReadViewer.Kind, True) then Exit;
  end;
  Say(S, Msg, CLR_WARN);
end;

{ the run a marker follows on the map that runs: the PURE record, or the PURE best of the player of S }
function TZSEngine.ClimbRaceRun(S, Kind: LongInt): LongInt;
var
  Board: TIntArray;
  Idx: LongInt;
  T: PClimbTime;
begin
  Result := 0;
  if Kind = RACE_WR then
  begin
    Board := DB.Climb.Board(Match.MapName, CLIMB_PURE);
    if Length(Board) > 0 then
      Result := DB.Climb[Board[0]]^.BestRun;
  end
  else if (Kind = RACE_PB) and SlotValid(S) then
  begin
    Idx := Identity.ProfileIndex(S);
    if DB.Valid(Idx) then
    begin
      T := DB.Climb[DB.Climb.Find(DB.Profiles[Idx]^.ID, CLIMB_PURE, Match.MapName)];
      if (T <> nil) and (T^.BestTicks > 0) then
        Result := T^.BestRun;
    end;
  end;
end;

{ the record of the map that runs: its frames (the ghost) and its path (the markers, the trails),
  read from its replay once }
procedure TZSEngine.ClimbWrLoad(RunNo: LongInt);
begin
  if FWrRun = RunNo then
    Exit;
  FWrRun := RunNo;
  FWrFrames := nil;
  FRaceWr.P := nil;
  FRaceWr.Run := RunNo;
  FReadWr := 0;
  if ClimbReadable(RunNo) then
  begin
    FReadWr := RunNo;
    FReadWanted := True;
  end;
end;

{ the path a marker or a trail of S follows: the record's (shared), or the player's best (once a slot) }
function TZSEngine.ClimbRacePathFor(S, Kind: LongInt): TRacePath;
var
  RunNo: LongInt;
begin
  RunNo := ClimbRaceRun(S, Kind);
  if (Kind = RACE_PB) and SlotValid(S) then
  begin
    if FRacePb[S].Run <> RunNo then
    begin
      FReadPb[S] := 0;
      FRacePb[S].Run := RunNo;
      FRacePb[S].P := nil;
      if (RunNo = FWrRun) and (Length(FRaceWr.P) > 0) then
        FRacePb[S] := FRaceWr
      else if ClimbReadable(RunNo) then
      begin
        FReadPb[S] := RunNo;
        FReadWanted := True;
      end;
    end;
    Result := FRacePb[S];
  end
  else
  begin
    ClimbWrLoad(RunNo);
    Result := FRaceWr;
  end;
end;

function RaceWhat(Kind: LongInt): AnsiString;
begin
  if Kind = RACE_PB then
    Result := 'your best'
  else
    Result := 'the record';
end;

{ the marker of S (PURE mode only) and its trail, for the game thread }
procedure TZSEngine.ClimbRaceApply(S: LongInt; Quiet: Boolean);
var
  Path: TRacePath;
  Kind: LongInt;
begin
  if not SlotValid(S) then
    Exit;
  Kind := FRaceKind[S];
  Path.Step := 1;
  Path.Run := 0;
  Path.P := nil;
  if ClimbOn and (Kind <> 0) and (FClimb[S].Chosen = CLIMB_PURE) then
    Path := ClimbRacePathFor(S, Kind);
  ShowSetRace(S, Kind, Path);
  if not Quiet and (Kind <> 0) then
  begin
    if FClimb[S].Chosen <> CLIMB_PURE then
      Say(S, 'The race marker runs in PURE mode only.', CLR_HINT)
    else if (Length(Path.P) = 0) and not (((Kind = RACE_WR) and (FReadWr > 0)) or
             ((Kind = RACE_PB) and (FReadPb[S] > 0))) then
      Say(S, Format('No replay of %s on this map yet: the race marker shows once there is one (!race off).',
        [RaceWhat(Kind)]), CLR_HINT);
  end;
  ClimbTrailSend(S);
end;

{ the trail of S: a dot every TrailSpacing pixels of the way; the game thread shows the ones near
  the player }
procedure TZSEngine.ClimbTrailSend(S: LongInt);
var
  Dots, Path: TRacePath;
begin
  if not SlotValid(S) then
    Exit;
  Dots.Step := 0;
  Dots.Run := 0;
  Dots.P := nil;
  if ClimbOn and (FTrailKind[S] <> 0) then
  begin
    Path := ClimbRacePathFor(S, FTrailKind[S]);
    if Length(Path.P) > 1 then
    begin
      if (Pointer(FTrailCachePath.P) <> Pointer(Path.P)) or (FTrailCacheSpacing <> Cfg.ClimbTrailSpacing) then
      begin
        FTrailCacheDots := ClimbTrailDots(Path, Cfg.ClimbTrailSpacing);
        FTrailCachePath := Path;
        FTrailCacheSpacing := Cfg.ClimbTrailSpacing;
      end;
      Dots := FTrailCacheDots;
    end;
  end;
  ShowSetTrail(S, FTrailKind[S], Dots);
end;

{ the tape of a new best came: a new record, or a new best of a racer, takes its path from the
  frames (the replay file is still being written) }
procedure TZSEngine.ClimbRaceOnTape(const CR: TClimbRunRec; const F: TTapeFrameArray);
var
  S, Idx: LongInt;
  Smooth: TTapeFrameArray;
  Path: TRacePath;
  IsWr, Mine: Boolean;
begin
  if (CR.Mode <> CLIMB_PURE) or not SameText(CR.MapName, Match.MapName) or (Length(F) = 0) then
    Exit;
  Smooth := TapeSmoothed(F);
  Path := ClimbRacePath(Smooth, 1, CR.RunId);
  IsWr := ClimbRaceRun(0, RACE_WR) = CR.RunId;
  if IsWr then
  begin
    FReadWr := 0;
    FWrRun := CR.RunId;
    FWrFrames := Smooth;
    FRaceWr := Path;
  end;
  for S := 1 to MAX_PLAYERS do
  begin
    if (FRaceKind[S] = 0) and (FTrailKind[S] = 0) then
      Continue;
    Idx := Identity.ProfileIndex(S);
    Mine := DB.Valid(Idx) and (DB.Profiles[Idx]^.ID = CR.AccountId);
    if Mine and (ClimbRaceRun(S, RACE_PB) = CR.RunId) then
    begin
      FReadPb[S] := 0;
      FRacePb[S] := Path;
    end;
    if (IsWr and ((FRaceKind[S] = RACE_WR) or (FTrailKind[S] = RACE_WR))) or
       (Mine and ((FRaceKind[S] = RACE_PB) or (FTrailKind[S] = RACE_PB))) then
      ClimbRaceApply(S, True);
  end;
  if IsWr then
    ClimbGhostApply(False);
end;

{ the record of the map may be another one (a decision, a deleted run): who follows it gets the new one }
procedure TZSEngine.ClimbRaceRefresh;
var
  S: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
    if (FRaceKind[S] <> 0) or (FTrailKind[S] <> 0) then
      ClimbRaceApply(S, True);
  ClimbGhostApply(False);
end;

{ a map with kits the ghost would take from the climbers (grenades, clusters, vests, the bonus kits);
  an unknown map (no geometry) counts as one without }
function TZSEngine.ClimbKitMap: Boolean;
var
  k: LongInt;
begin
  Result := False;
  if (FGeo = nil) or not FGeo.Loaded then
    Exit;
  for k := 0 to FGeo.SpawnCount - 1 do
    if FGeo.SpawnStyle(k) in [7, 9, 10, 11, 12, 13] then
      Exit(True);
end;

{ the places the ghost must stay away from: the flag it could take - in its base, or where a
  climber dropped it (until it goes back by itself) }
procedure TZSEngine.ClimbGhostGuards;
var
  n, M, k: LongInt;
  BX, BY: Single;
begin
  n := 0;
  M := Match.MapIndex;
  if (M >= 0) and (M < DB.MapCount) then
  begin
    if ClimbBotTeam = TEAM_BRAVO then
    begin
      BX := DB.Maps[M].AlphaFlagX;
      BY := DB.Maps[M].AlphaFlagY;
    end
    else
    begin
      BX := DB.Maps[M].BravoFlagX;
      BY := DB.Maps[M].BravoFlagY;
    end;
    { not reported yet (main.pas: 3 s after a map start, then every 5 s): the spawn point of that flag }
    if (BX = 0) and (BY = 0) and (FGeo <> nil) and FGeo.Loaded then
      for k := 0 to FGeo.SpawnCount - 1 do
        if ((ClimbBotTeam = TEAM_BRAVO) and (FGeo.SpawnStyle(k) = 5)) or
           ((ClimbBotTeam <> TEAM_BRAVO) and (FGeo.SpawnStyle(k) = 6)) then
        begin
          BX := FGeo.SpawnX(k);
          BY := FGeo.SpawnY(k);
          Break;
        end;
    if (BX <> 0) or (BY <> 0) then
    begin
      FGuardX[n] := BX;
      FGuardY[n] := BY;
      FGuardUntil[n] := 0;
      Inc(n);
    end;
  end;
  for k := TEAM_ALPHA to TEAM_BRAVO do
    if FLooseOn[k] then
    begin
      FGuardX[n] := FLooseX[k];
      FGuardY[n] := FLooseY[k];
      FGuardUntil[n] := FLooseUntil[k];
      Inc(n);
    end;
  FGuardCount := n;
  ShowSetGuards(FGuardX, FGuardY, FGuardUntil, n);
end;

{ a flag event of a climber: where the flag the ghost could take lies loose }
procedure TZSEngine.ClimbGhostFlag(Kind, FlagTeam, Tick: LongInt; X, Y: Single);
begin
  if not (FlagTeam in [TEAM_ALPHA, TEAM_BRAVO]) then
    Exit;
  case Kind of
    FLAG_DROP, FLAG_THROWN:
      begin
        FLooseOn[FlagTeam] := True;
        FLooseX[FlagTeam] := X;
        FLooseY[FlagTeam] := Y;
        { the flag goes back by itself after 25 seconds }
        FLooseUntil[FlagTeam] := Tick + 26 * TICKS_PER_SECOND;
      end;
    FLAG_GRAB, FLAG_SCORE, FLAG_RETURN:
      FLooseOn[FlagTeam] := False;
  else
    Exit;
  end;
  if FGhostShown or FRpShown then
    ClimbGhostGuards;
end;

{ the ghost: a dummy bot that runs the PURE record of the map by its keys, over and over; not on
  nade maps nor on maps with kits it would take }
function TZSEngine.ClimbBotMapAllowed: Boolean;
var
  M: LongInt;
begin
  M := Match.MapIndex;
  Result := ClimbOn and not ((M >= 0) and (M < DB.MapCount) and (DB.Maps[M].ClimbType = CLIMB_TYPE_NADE))
    and not ClimbKitMap;
end;

procedure TZSEngine.ClimbGhostApply(Force: Boolean);
var
  A: TZSAction;
  Want: Boolean;
  Board: TIntArray;
  T: PClimbTime;
  Name: AnsiString;
begin
  Want := FGhostOn and (Cfg.ClimbReplayBots > Ord(FRpShown)) and ClimbBotMapAllowed;
  if Want then
  begin
    ClimbWrLoad(ClimbRaceRun(0, RACE_WR));
    Want := Length(FWrFrames) >= 2;
  end;
  if not Force and (Want = FGhostShown) and (not Want or (FWrRun = FGhostRun)) then
    Exit;
  Name := '';
  if Want then
  begin
    Board := DB.Climb.Board(Match.MapName, CLIMB_PURE);
    T := DB.Climb[Board[0]];
    Name := '[WR] ' + Copy(ClimbAccountName(T^.AccountId), 1, 10) + ' ' + FormatClimbTicks(T^.BestTicks);
  end;
  if Want or FGhostShown or Force then
  begin
    A := NewAction(ACT_CLIMB_GHOST, 0, 0, Name);
    A.P1 := Ord(Want);
    A.P2 := ClimbBotTeam;
    A.P3 := TRACK_WR;
    EmitAction(A);
  end;
  FGhostShown := Want;
  FGhostRun := FWrRun;
  ClimbGhostGuards;
  if Want then
    ShowSetGhost(FWrFrames)
  else
    ShowSetGhost(nil);
end;

{ a flag the ghost could take lies near its start: its bot would be taken away again at once }
function TZSEngine.ClimbGhostGuarded: Boolean;
var
  k: LongInt;
begin
  Result := False;
  if Length(FWrFrames) = 0 then
    Exit;
  for k := 0 to FGuardCount - 1 do
    if ((FGuardUntil[k] = 0) or (GameTick < FGuardUntil[k])) and
       (Sqr(FWrFrames[0].X - FGuardX[k]) + Sqr(FWrFrames[0].Y - FGuardY[k]) < Sqr(1.0 * Cfg.ClimbGhostGuard)) then
      Exit(True);
end;

const
  GHOST_AGAIN_SECONDS = 30;
  GHOST_TRIES = 5;

{ once a second: the bot of the record that is gone (a flag lay at its start, somebody kicked it, no slot was free)
  joins again, GHOST_TRIES times in a row at most; the script tells the library of a bot that left (ShowSetBotSlot) }
procedure TZSEngine.ClimbGhostSecond;
begin
  if not FGhostShown or (ClimbGhostSlot > 0) then
  begin
    FGhostGone := 0;
    Inc(FGhostStood);
    if FGhostStood >= GHOST_AGAIN_SECONDS then
      FGhostTries := 0;
    Exit;
  end;
  FGhostStood := 0;
  Inc(FGhostGone);
  if (FGhostGone < GHOST_AGAIN_SECONDS) or (FGhostTries >= GHOST_TRIES) or ClimbGhostGuarded then
    Exit;
  FGhostGone := 0;
  Inc(FGhostTries);
  ClimbGhostApply(True);
end;

function TZSEngine.ClimbGhostWaits: AnsiString;
begin
  Result := '';
  if not FGhostShown or (ClimbGhostSlot > 0) then
    Exit;
  if ClimbGhostGuarded then
    Result := 'waits: a flag lies at the start of the record.'
  else if FGhostTries >= GHOST_TRIES then
    Result := 'its bot cannot join (no free slot?). /climb_ghost on tries again.'
  else if (FGhostTries > 0) or (FGhostGone > 1) then
    Result := 'its bot is missing (kicked, or no free slot). It joins again by itself.';
end;

{ An explicit selection retries a file that may now be available. }
procedure TZSEngine.ClimbRaceRetry(S, Kind: LongInt);
begin
  if (Kind = RACE_WR) and (FReadWr = 0) and (Length(FRaceWr.P) = 0) then FWrRun := -1;
  if (Kind = RACE_PB) and (FReadPb[S] = 0) and (Length(FRacePb[S].P) = 0) then FRacePb[S].Run := -1;
  if (FRaceKind[S] <> RACE_PB) and (FTrailKind[S] <> RACE_PB) then
  begin
    FReadPb[S] := 0;
    FRacePb[S] := Default(TRacePath);
  end;
end;

procedure TZSEngine.ClimbRaceSet(S, Kind: LongInt);
begin
  if not SlotValid(S) then
    Exit;
  FRaceKind[S] := Kind;
  ClimbRaceRetry(S, Kind);
  ClimbRaceApply(S, False);
end;

procedure TZSEngine.ClimbTrailSet(S, Kind: LongInt);
begin
  if not SlotValid(S) then
    Exit;
  FTrailKind[S] := Kind;
  ClimbRaceRetry(S, Kind);
  { 7.9.0 (review PP-04): quiet - !trail says what the trail shows (CmdClimbRace); the marker of !race is not its
    matter }
  ClimbRaceApply(S, True);
end;

{ 7.9.0 (audit CMD-23): what ClimbRaceApply tells the player when it is missing - a path of Kind, or its replay being
  read - so !race and !trail say "on" only where there is something to show }
function TZSEngine.ClimbRaceHasReplay(S, Kind: LongInt): Boolean;
begin
  Result := False;
  if not SlotValid(S) or (Kind = 0) then
    Exit;
  Result := (Length(ClimbRacePathFor(S, Kind).P) > 0) or ((Kind = RACE_WR) and (FReadWr > 0)) or
    ((Kind = RACE_PB) and (FReadPb[S] > 0));
end;

function TZSEngine.ClimbRaceKind(S: LongInt): LongInt;
begin
  Result := 0;
  if SlotValid(S) then
    Result := FRaceKind[S];
end;

function TZSEngine.ClimbTrailKind(S: LongInt): LongInt;
begin
  Result := 0;
  if SlotValid(S) then
    Result := FTrailKind[S];
end;

procedure TZSEngine.ClimbGhostSet(On: Boolean);
begin
  FGhostOn := On;
  if On and (FReadWr = 0) and (Length(FWrFrames) = 0) then FWrRun := -1;
  FGhostGone := 0;
  FGhostTries := 0;
  { on: asked for again, whatever became of the bot }
  ClimbGhostApply(On);
end;

function TZSEngine.ClimbGhostWanted: Boolean;
begin
  Result := FGhostOn;
end;

{ ---------------- the replay bot (!replay, !ghost) ---------------- }

{ the frames of a run (smoothed, as the ghost runs them), the last one read kept }
function TZSEngine.ClimbReplayFrames(RunId: LongInt): TTapeFrameArray;
begin
  if (RunId > 0) and (RunId = FRpCacheRun) then
    Exit(FRpCache);
  if (RunId > 0) and (RunId = FWrRun) and (Length(FWrFrames) > 1) then
    Result := FWrFrames
  else
    Result := nil;
  if Length(Result) > 1 then
  begin
    FRpCacheRun := RunId;
    FRpCache := Result;
  end;
end;

{ main.pas: the replay bot joins (On, named Name) or goes; track 1 of ACT_CLIMB_GHOST (P3) }
procedure TZSEngine.ClimbReplayBot(On: Boolean; const Name: AnsiString; Force: Boolean);
var
  A: TZSAction;
begin
  if not On and not FRpShown and not Force then
    Exit;
  A := NewAction(ACT_CLIMB_GHOST, 0, 0, Name);
  A.P1 := Ord(On);
  A.P2 := ClimbBotTeam;
  A.P3 := TRACK_REPLAY;
  if FRpRequest = High(LongInt) then FRpRequest := 0;
  Inc(FRpRequest);
  A.P4 := FRpRequest;
  FRpBotSlot := 0;
  FRpJoinLeft := 8;
  EmitAction(A);
  FRpShown := On;
end;

function TZSEngine.ClimbReplayStart(S, RunId, Mode: LongInt; out Msg: AnsiString; RaceKind: LongInt;
  ReadComplete: Boolean): Boolean;
var
  CR: PClimbRunRec;
  F: TTapeFrameArray;
  Title, Name: AnsiString;
  Owner: LongInt;
begin
  Result := False;
  Msg := '';
  if not ClimbOn or not SlotValid(S) or not Live[S].Human then
  begin
    Msg := 'This is no climb server.';
    Exit;
  end;
  if not Match.Active then
  begin
    Msg := 'The map is changing. Try the replay again after it starts.';
    Exit;
  end;
  Owner := ClimbReplayOwner;
  if (Owner <> 0) and (Owner <> S) and Live[Owner].Active then
  begin
    Msg := Format('%s watches a replay now: one replay bot at a time (try again when it is over).', [Live[Owner].Name]);
    Exit;
  end;
  CR := DB.Climb.Run(RunId);
  if (CR = nil) or not CR^.Replay then
  begin
    Msg := 'That run has no replay.';
    Exit;
  end;
  if not SameText(CR^.MapName, Match.MapName) then
  begin
    Msg := Format('Run #%d is on %s, not on this map: watch it on the website.', [RunId, CR^.MapName]);
    Exit;
  end;
  if CR^.Mode = CLIMB_COOP then
  begin
    Msg := 'A coop run is the run of a squad: watch it on the website.';
    Exit;
  end;
  if Cfg.ClimbReplayBots <= Ord(FGhostShown) then
  begin
    Msg := 'No replay bot slot available. Use !race or view the run on the website.';
    Exit;
  end;
  if not ClimbBotMapAllowed then
  begin
    Msg := 'Replay bots are off on this map to leave its kits for the runners. Use !race or the website.';
    Exit;
  end;
  if (Mode = REPLAY_RACE) and not Cfg.BridgeMemory then
  begin
    Msg := 'Racing a bot needs live movement readings. Use !replay to watch the run.';
    Exit;
  end;
  F := ClimbReplayFrames(RunId);
  { A run's demo becomes readable once its map recording closes. Recheck an
    archived selection on an explicit request, outside the game thread. }
  if not ReadComplete and (Length(F) > 0) and (F[0].Pad = 0) then F := nil;
  if Length(F) < 2 then
  begin
    FReadViewer.Slot := S;
    FReadViewer.Serial := FEngineSession[S];
    FReadViewer.Run := RunId;
    FReadViewer.Mode := Mode;
    FReadViewer.Kind := RaceKind;
    FReadWanted := True;
    if not FReadBusy then ClimbReadPump;
    Exit(True);
  end;
  FReadViewer.Slot := 0;
  Title := Format('REPLAY %s %s', [Copy(CR^.PlayerName, 1, 16), FormatClimbTicks(CR^.Ticks)]);
  if F[0].Pad <> 0 then Title := Title + ' [SDM]' else Title := Title + ' [ZREP]';
  if (Mode = REPLAY_RACE) and (RaceKind = RACE_WR) then
    Name := '[RWR] ' + Copy(CR^.PlayerName, 1, 10) + ' ' + FormatClimbTicks(CR^.Ticks)
  else if Mode = REPLAY_RACE then
    Name := '[PB] ' + Copy(CR^.PlayerName, 1, 10) + ' ' + FormatClimbTicks(CR^.Ticks)
  else
    Name := '[RP] ' + Copy(CR^.PlayerName, 1, 10) + ' ' + FormatClimbTicks(CR^.Ticks);
  { a new bot for a new run (its name tells which), the old one goes }
  if FRpShown and ((FRpRun <> RunId) or (FRpMode <> Mode) or (FRpKind <> RaceKind)) then
    ClimbReplayBot(False, '');
  if not FRpShown then
    ClimbReplayBot(True, Name);
  FRpSlot := S;
  FRpRun := RunId;
  FRpMode := Mode;
  FRpKind := RaceKind;
  FRpLastStart := FClimb[S].StartTick;
  FRpLastX := Live[S].X;
  FRpLastY := Live[S].Y;
  FRpPaused := False;
  FRpIdleLeft := Cfg.ClimbReplayIdleSeconds;
  if Mode = REPLAY_LOOP then
    Inc(FRpIdleLeft, (GHOST_WAIT_TICKS + F[High(F)].Tick - F[0].Tick) div TICKS_PER_SECOND + 1);
  ClimbGhostGuards;
  ShowSetReplayPause(False);
  ShowSetReplay(S, Mode, F, Title);
  FRpCountPending := Mode = REPLAY_LOOP;
  ClimbRecordPlay;
  Result := True;
end;

procedure TZSEngine.ClimbReplayStop(S: LongInt; Force: Boolean);
begin
  if Force or (S = FReadViewer.Slot) then FReadViewer.Slot := 0;
  if Force or (S = FRpSlot) then ClimbReplayEnd;
end;

procedure TZSEngine.ClimbRecordPlay;
var CR: PClimbRunRec;
begin
  if not FRpCountPending or (FRpBotSlot = 0) then Exit;
  FRpCountPending := False;
  CR := DB.Climb.Run(FRpRun);
  if (CR <> nil) and (CR^.GameViews < High(LongInt)) then begin
    Inc(CR^.GameViews);
    DB.Climb.TouchRun(FRpRun);
  end;
end;

procedure TZSEngine.ClimbReplayEnd;
begin
  FRpCountPending := False;
  if FRpSlot = 0 then Exit;
  FRpSlot := 0;
  FRpRun := 0;
  FRpMode := REPLAY_OFF;
  FRpPaused := False;
  ShowSetReplay(0, REPLAY_OFF, nil, '');
  ClimbReplayBot(False, '');
end;

procedure TZSEngine.ClimbReplayPause(S: LongInt);
begin
  if (FRpSlot <> S) or (FRpMode <> REPLAY_LOOP) then
    Exit;
  FRpPaused := not FRpPaused;
  ShowSetReplayPause(FRpPaused);
  FRpIdleLeft := Cfg.ClimbReplayIdleSeconds;
  if not FRpPaused and (DB.Climb.Run(FRpRun) <> nil) then
    Inc(FRpIdleLeft, DB.Climb.Run(FRpRun)^.Ticks div TICKS_PER_SECOND + 1);
end;

procedure TZSEngine.ClimbReplayControl(S: LongInt; const Cmd: AnsiString);
var
  A: TZSAction;
  Msg: AnsiString;
begin
  { the console: 0 is also the slot of nobody's replay }
  if S <= 0 then
  begin
    Say(S, 'Only a player in the game watches a replay.', CLR_WARN);
    Exit;
  end;
  if FReadViewer.Slot = S then
  begin
    Say(S, 'Your replay is loading. You can cancel it with !replay stop.', CLR_HINT);
    Exit;
  end;
  if (S <> FRpSlot) or (FRpMode <> REPLAY_LOOP) then
  begin
    Say(S, 'Start a theatre replay with !replay first.', CLR_HINT);
    Exit;
  end;
  if Cmd = 'restart' then
  begin
    if ClimbReplayStart(S, FRpRun, REPLAY_LOOP, Msg, 0, True) then
      Say(S, 'Replay restarted.', CLR_GOOD)
    else
      Say(S, Msg, CLR_WARN);
  end
  else if Cmd = 'pause' then
  begin
    ClimbReplayPause(S);
    if FRpPaused then Say(S, 'Replay paused. Use !replay pause to resume.', CLR_HINT)
    else Say(S, 'Replay resumed.', CLR_GOOD);
  end
  else if FRpBotSlot = 0 then
    Say(S, 'The replay bot is still joining. Try !watch again shortly.', CLR_HINT)
  else
  begin
    if Live[S].Team <> TEAM_SPEC then
    begin
      A := NewAction(ACT_SETTEAM, S, 0, '');
      A.P1 := TEAM_SPEC;
      A.P2 := FRpRequest;
      EmitAction(A);
    end;
    Say(S, 'In spectator mode, select the cyan [RP] bot to follow the replay.', CLR_HINT);
  end;
end;

function TZSEngine.ClimbReplayOwner: LongInt;
begin
  if FReadViewer.Slot <> 0 then Exit(FReadViewer.Slot);
  Result := FRpSlot;
end;

function TZSEngine.ClimbReplayRun: LongInt;
begin
  Result := FRpRun;
end;

{ a new map: a replay of the old map is over; a race with the best (!ghost) goes on with the best of the
  player on this map, when he has one with a replay }
procedure TZSEngine.ClimbReplayOnMap;
var
  S, RunNo: LongInt;
  Msg: AnsiString;
begin
  { the bot of the old map goes (a bot stays on the server over a map change; ShowForgetAll took its frames) }
  ClimbReplayBot(False, '');
  if FRpSlot = 0 then
    Exit;
  S := FRpSlot;
  if FRpMode = REPLAY_RACE then
  begin
    RunNo := ClimbRaceRun(S, FRpKind);
    FRpSlot := 0;
    FRpRun := 0;
    FRpMode := REPLAY_OFF;
    if (RunNo > 0) and ClimbReplayStart(S, RunNo, REPLAY_RACE, Msg, FRpKind) then
    begin
      Say(S, 'Requesting your race ghost on the new map.', CLR_HINT);
      Exit;
    end;
    Say(S, 'No matching race replay available on the new map. Your ghost is off.', CLR_HINT);
    FRpMode := REPLAY_OFF;
    FRpRun := 0;
    Exit;
  end;
  FRpSlot := 0;
  FRpRun := 0;
  FRpMode := REPLAY_OFF;
  ShowSetReplay(0, REPLAY_OFF, nil, '');
  Say(S, 'The replay ended with the map.', CLR_HINT);
end;

{ once a second: a replay nobody looks after goes by itself; a race of a player who stopped climbing too }
procedure TZSEngine.ClimbReplaySecond;
var
  S: LongInt;
begin
  if FRpSlot = 0 then
    Exit;
  S := FRpSlot;
  if not Live[S].Active then
  begin
    ClimbReplayStop(S, True);
    Exit;
  end;
  if FRpBotSlot = 0 then
  begin
    Dec(FRpJoinLeft);
    if FRpJoinLeft <= 0 then
    begin
      ClimbReplayEnd;
      Say(S, 'Replay bot did not join. Check for a free player slot and try again.', CLR_WARN);
      Exit;
    end;
  end;
  { a race goes on while its player climbs: every run of his keeps it }
  if (FRpMode = REPLAY_RACE) and FClimb[S].Running and ((FClimb[S].StartTick <> FRpLastStart) or
     (Sqr(Live[S].X - FRpLastX) + Sqr(Live[S].Y - FRpLastY) >= 1)) then
  begin
    FRpLastStart := FClimb[S].StartTick;
    FRpLastX := Live[S].X;
    FRpLastY := Live[S].Y;
    FRpIdleLeft := Cfg.ClimbReplayIdleSeconds;
  end
  else
    Dec(FRpIdleLeft);
  if FRpIdleLeft <= 0 then
  begin
    ClimbReplayEnd;
    Say(S, 'Replay session ended. Use !replay or !ghost to start another.', CLR_HINT);
  end;
end;
