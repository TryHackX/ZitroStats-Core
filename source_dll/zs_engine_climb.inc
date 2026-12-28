{ [Climb]: a climb server. Every map is timed: a run starts with the first move after a spawn
  (zs_climb_live sees it on the game thread, CL_START) and ends with the capture of the flag. R starts
  again (CL_RESET, main.pas respawns the player in the same tick), a death ends the run (CL_DEATH).
  The best time of every account on every map and mode is a record of zs_climb; the map keeps its
  own counters (ClimbAttempts, ClimbFinishes ...) and the account its own.

  Two modes on one map (!mode): PURE - no saves, a finished run changes the map after
  AdvanceDelaySeconds, as a capture did on the old climb servers (the library changes it, not the
  score limit, which main.pas sets high); SAVE - !s (or the save key) saves where the player stands,
  R and a death take him back to his last save (main.pas respawns him there: ACT_CLIMB_SPAWNPOS), R
  held starts over; the run goes on through the loads, its time counts from the start, it has a
  board of its own and a finish changes no map. A change of the mode starts over.

  Every measured finish gets its own run number (zs_climb, TClimbRunRec): its replay is
  cut from the tape of the game thread (CL_TAPE) and written as <number>.zrep, and [Climb] Review
  decides which runs wait for an admin (a record, a top 3, every one) - as does a run far better than
  the record, under the shortest time of the map, or with a jump no soldier makes (MaxStepPixels).
  A run that waits counts (marked ?) until an admin approves or rejects it; a rejection takes the
  player back to his approved best.

  Combat statistics do not count on a climb server (CountCombatStats): a fall is no selfkill. }

function TZSEngine.ClimbOn: Boolean;
begin
  Result := FReady and Cfg.ClimbEnabled;
end;

function TZSEngine.ClimbModeOf(S: LongInt): LongInt;
begin
  if SlotValid(S) then
    Result := FClimb[S].Chosen
  else
    Result := CLIMB_PURE;
end;

{ what the player loses when he starts over, in words: his saves, or a run that is more than a first try; '' = nothing }
function TZSEngine.ClimbAtStake(S: LongInt): AnsiString;
var
  Ticks: LongInt;
begin
  Result := '';
  if not SlotValid(S) then
    Exit;
  Ticks := GameTick - FClimb[S].StartTick;
  if FClimb[S].SaveCount = 1 then
    Result := '1 save'
  else if FClimb[S].SaveCount > 1 then
    Result := IntToStr(FClimb[S].SaveCount) + ' saves'
  else if FClimb[S].Running and (Ticks > Max(5, Cfg.ClimbAttemptMinSeconds) * TICKS_PER_SECOND) then
    Result := 'your run: ' + FormatClimbTicks(Ticks);
end;

{ what main.pas needs for a climb server: sent at the start, after a reload of the script or of the
  settings, and at every map (main.pas looks for the start spawn of the map itself) }
procedure TZSEngine.SendClimbConfig;
var
  A: TZSAction;
begin
  A := NewAction(ACT_CLIMB_MAP, 0, 0, '');
  A.P1 := 0;
  A.P2 := -1;
  A.P3 := -1;
  ClimbTeamNo := ClimbMapTeam;
  A.P4 := ClimbTeamNo;
  if Cfg.ClimbEnabled then
  begin
    A.P1 := CF_ACTIVE;
    if ClimbWebFrames<>0 then A.P1:=A.P1 or CF_WEB_OBJECTS;
    if Cfg.ClimbBoostGrenadeKits then A.P1 := A.P1 or CF_BOOST_KITS;
    if Cfg.ClimbFixedStart then
      A.P1 := A.P1 or CF_FIXED_START;
    if Cfg.ClimbResetKill then
      A.P1 := A.P1 or CF_RESET_KILL;
    if Cfg.ClimbRespawnOnCap then
      A.P1 := A.P1 or CF_CAP_RESPAWN;
    A.P2 := Cfg.ClimbScoreLimit;
    { Soldat's check of mass flag cheats starts a kick vote against a player who takes the flag in
      its base and captures within a second of the server - every run of a short climb map }
    if not FMassFlagWarned and (ServerIniInt('server.ini', 'AntiMassFlag', 0, 0, 1) = 1) then
    begin
      FMassFlagWarned := True;
      WriteServer('[ZitroStats] climb: server.ini AntiMassFlag=1 starts a kick vote ("Server: Possible cheating") ' +
        'against a capture within a second of the grab - a run of a short map. main.pas stops such votes; ' +
        'AntiMassFlag=0 in server.ini turns the check off.');
    end;
    A.P3 := Cfg.ClimbRespawnTicks;
  end;
  { the race marker: its layer, and how long one stays (two moves) }
  A.P5 := Cfg.ClimbWtLayer;
  A.F2 := Cfg.ClimbRaceTicks * 2 + 2;
  EmitAction(A);
end;

{ the BigText layers of a climb server, each of its own: [HUD] Layer (the HUD line), Layer + 1 (the
  countdown of an admin's /yes), Layer + 2 and + 3 ([Sprees]); the running time ([Climb] TimerLayer)
  and the notes in the middle (NoteLayer, NoteLayer + 1) move to the next free layers when they would
  share one - a layer shared draws one text in place of the other }
procedure TZSEngine.ClimbFixLayers;
var
  Taken: array[0..255] of Boolean;
  k, Was: LongInt;

  procedure Take(L: LongInt);
  begin
    if (L >= 0) and (L <= 255) then
      Taken[L] := True;
  end;

  function Free(L, Width: LongInt): LongInt;
  var
    i, j: LongInt;
    Ok: Boolean;
  begin
    for i := 0 to 254 do
    begin
      Result := (L + i) mod (255 - Width + 1);
      Ok := True;
      for j := 0 to Width - 1 do
        if Taken[Result + j] then
          Ok := False;
      if Ok then
        Exit;
    end;
    Result := L;
  end;

begin
  for k := 0 to 255 do
    Taken[k] := False;
  for k := 0 to 3 do
    Take(Cfg.HudLayer + k);
  if Cfg.ClimbHudSplit then
  begin
    Was := Cfg.ClimbTimerLayer;
    Cfg.ClimbTimerLayer := Free(Cfg.ClimbTimerLayer, 1);
    if Was <> Cfg.ClimbTimerLayer then
      WriteServer(Format('[ZitroStats] [Climb] TimerLayer %d is taken by the HUD (its line, /yes, [Sprees]): %d is used',
        [Was, Cfg.ClimbTimerLayer]));
    Take(Cfg.ClimbTimerLayer);
  end;
  { the notes take two layers, the line of a replay (!replay) the one after them }
  Was := Cfg.ClimbNoteLayer;
  Cfg.ClimbNoteLayer := Free(Cfg.ClimbNoteLayer, 3);
  if Was <> Cfg.ClimbNoteLayer then
    WriteServer(Format('[ZitroStats] [Climb] NoteLayer %d is taken by another text of the HUD: %d is used',
      [Was, Cfg.ClimbNoteLayer]));
end;

{ a big text in the middle of the screen of one climber, centred by its length as the messages of
  [Sprees] are (427 is the middle of a 16:9 screen in Soldat's interface, kept within 640 for 4:3) }
procedure TZSEngine.ClimbNote(S: LongInt; const Text: AnsiString; Color: LongInt; Second: Boolean);
const
  CENTER_X = 427;
  CHAR_W = 140;
var
  A: TZSAction;
  W: LongInt;
begin
  if not ClimbOn or not Cfg.ClimbNotes or not SlotValid(S) or not Live[S].Human or (Text = '') then
    Exit;
  A := NewAction(ACT_BIGTEXT, S, Color, Text);
  W := Round(Length(Text) * Cfg.ClimbNoteScale * CHAR_W);
  A.P1 := Cfg.ClimbNoteLayer + Ord(Second);
  A.P2 := Max(0, Min(CENTER_X - W div 2, 640 - W));
  A.P3 := Cfg.ClimbNoteY;
  if Second then
    Inc(A.P3, Round(Cfg.ClimbNoteScale * 260));
  A.F1 := Cfg.ClimbNoteScale;
  A.F2 := Cfg.ClimbNoteSeconds * TICKS_PER_SECOND;
  EmitAction(A);
end;

{ /climb_hud preview: the HUD line, the running time (HudLayout = split) and the notes in the middle, each
  where and how settings.ini puts it, for NoteSeconds - to tune them without a run }
procedure TZSEngine.ClimbHudPreview(S: LongInt);
var
  A: TZSAction;
begin
  if not SlotValid(S) or not Live[S].Human then
    Exit;
  if Cfg.ClimbHudSplit then
    A := NewAction(ACT_BIGTEXT, S, Cfg.HudColor, 'PURE | PB 0:42.317 (#3) | WR 0:39.900 Name')
  else
    A := NewAction(ACT_BIGTEXT, S, Cfg.HudColor, 'PURE 0:23.4 | PB 0:42.317 (#3) | WR 0:39.900 Name');
  A.P1 := Cfg.HudLayer;
  A.P2 := Cfg.HudX;
  A.P3 := Cfg.HudY;
  A.F1 := Cfg.HudScale;
  A.F2 := Cfg.ClimbNoteSeconds * TICKS_PER_SECOND;
  EmitAction(A);
  if Cfg.ClimbHudSplit then
  begin
    A := NewAction(ACT_BIGTEXT, S, Cfg.ClimbTintAhead, '0:23.4');
    A.P1 := Cfg.ClimbTimerLayer;
    A.P2 := Cfg.ClimbTimerX;
    A.P3 := Cfg.ClimbTimerY;
    A.F1 := Cfg.ClimbTimerScale;
    A.F2 := Cfg.ClimbNoteSeconds * TICKS_PER_SECOND;
    EmitAction(A);
  end;
  ClimbNote(S, 'RECORD  0:39.900', CLR_TOP1);
  ClimbNote(S, 'PB -0.512  #1/12  +45.0 pts', CLR_HINT, True);
end;

{ main.pas: where the player respawns - at his last save in SAVE mode, else at the start }
procedure TZSEngine.ClimbSpawnAt(S: LongInt);
const
  { a little above the place: the soldier was saved standing, and drops onto the ground again }
  LIFT = 8;
var
  A: TZSAction;
  n: LongInt;
begin
  A := NewAction(ACT_CLIMB_SPAWNPOS, S, 0, '');
  { the map it is for (the tick of its start, as ACT_MAP_CHANGE): main.pas drops a place of the map
    before by it, and takes a save made in the first seconds of a new map }
  A.P4 := FClimbMapTick;
  n := FClimb[S].SaveCount;
  if (FClimb[S].Chosen = CLIMB_SAVE) and (n > 0) then
  begin
    A.P1 := 1;
    A.P2 := Round(FClimb[S].SaveX[n - 1]);
    A.P3 := Round(FClimb[S].SaveY[n - 1]) - LIFT;
  end;
  EmitAction(A);
end;

procedure TZSEngine.ClimbClearSaves(S: LongInt);
begin
  if FClimb[S].SaveCount = 0 then
    Exit;
  FClimb[S].SaveCount := 0;
  ClimbSpawnAt(S);
end;

{ main.pas respawns the player now (at his save or at the start) }
procedure TZSEngine.ClimbRespawnNow(S: LongInt);
var
  A: TZSAction;
begin
  A := NewAction(ACT_CLIMB_RESPAWN, S, 0, '');
  if Cfg.ClimbResetKill then
    A.P1 := CF_RESET_KILL;
  EmitAction(A);
end;

procedure TZSEngine.ClimbReleaseCarrier(S: LongInt);
var
  Team: LongInt;
begin
  Team := Live[S].Team;
  if not (Team in [TEAM_ALPHA..TEAM_DELTA]) then Exit;
  with FCoop[Team] do
    if Active and Held and (Count > 0) and (Links[Count - 1].Slot = S) then
    begin
      Links[Count - 1].EndTick := GameTick;
      Links[Count - 1].EX := Live[S].X;
      Links[Count - 1].EY := Live[S].Y;
      Links[Count - 1].Ended := True;
      Held := False;
      DropTick := GameTick;
      DropSlot := S;
      Thrown := False;
    end;
end;

procedure TZSEngine.ClimbForget(S: LongInt);
var
  k: LongInt;
begin
  if not SlotValid(S) then
    Exit;
  FWebFrames[S] := ''; FWebColors[S]:='';
  FWebWeapons[S]:=''; FWebShots[S]:='';
  { the run of a player who leaves is the attempt it was (the account is still known here) }
  if Live[S].Active then
    ClimbTryAttempt(S, GameTick, 0, 0, False, False);
  for k := High(FAttemptBuckets) downto 0 do
    if FAttemptBuckets[k].Key = -S then
    begin
      FAttemptBuckets[k] := FAttemptBuckets[High(FAttemptBuckets)];
      SetLength(FAttemptBuckets, Length(FAttemptBuckets) - 1);
    end;
  FClimb[S].Running := False;
  FClimb[S].Paused := False;
  FClimb[S].HudShown := -1;
  FClimb[S].SaveCount := 0;
  FClimb[S].Loads := 0;
  FClimb[S].Chosen := Cfg.ClimbDefaultMode;
  ClimbSlotSave[S] := Ord(FClimb[S].Chosen = CLIMB_SAVE);
  ClimbReleaseCarrier(S);
  FRaceKind[S] := 0;
  FTrailKind[S] := 0;
  FRacePb[S].P := nil;
  FRacePb[S].Run := -1;
  FClimb[S].LastTicks := 0;
  FClimb[S].Hinted := False;
  FTeleShown[S] := 0;
  FTeleShowEnd[S] := 0;
  FTeleCmdMs[S] := 0;
  if FClimbStaySlot = S then
    FClimbStaySlot := 0;
  FClimbHudKey[S] := '';
  { the clock of who left is not for the next player in the slot }
  ShowSetHud(S, False, False, 0, 0, '', '');
  ShowSetRace(S, 0, FRacePb[S]);
  ShowSetTrail(S, 0, FRacePb[S]);
  FReadPb[S] := 0;
  { the replay of a player who left goes with him }
  if (FRpSlot = S) or (FReadViewer.Slot = S) then
    ClimbReplayStop(S, True);
end;

{ a new map: no run and no save goes over (main.pas forgets the save places itself); the modes stay }
procedure TZSEngine.ClimbMapStart;
var
  S, k: LongInt;
begin
  ClimbReadReset;
  for S := 1 to MAX_PLAYERS do
  begin
    FClimb[S].Running := False;
    FClimb[S].Paused := False;
    FClimb[S].HudShown := -1;
    FClimb[S].SaveCount := 0;
    FClimb[S].Loads := 0;
  end;
  FClimbAdvanceTick := 0;
  for k := 0 to CLIMB_MODES - 1 do
    FClimbBoardVers[k] := 0;
  for k := TEAM_ALPHA to TEAM_DELTA do FCoop[k] := Default(TCoopChain);
  FillChar(FLooseOn, SizeOf(FLooseOn), 0);
  for S := 1 to MAX_PLAYERS do
    FClimb[S].LastTicks := 0;
  FDemoFile := '';
  FDemoMaybe := '';
  FDemoMapTick := GameTick;
  FDemoMapTime := Now;
  FDemoLookMs := 0;
  FDemoMapCaps := 0;
  ClimbDemoClean;
  ClimbQueueDemoCuts;
  SendClimbConfig;
  ClimbLoadZones;
  { the tunnels and launch pads of this map }
  TeleMapStart;
  { the markers, the trails and the ghost follow the record of this map }
  for S := 1 to MAX_PLAYERS do
    if (FRaceKind[S] <> 0) or (FTrailKind[S] <> 0) then
      ClimbRaceApply(S, False);
  FGhostGone := 0;
  FGhostTries := 0;
  ClimbGhostApply(True);
  { a replay was the old map's; a race with the ghost (!ghost) takes the best of the player on this one }
  ClimbReplayOnMap;
  if (ClimbDayMap <> '') and SameText(ClimbDayMap, Match.MapName) then
    Broadcast(Format('%s is the map of the day: the best PURE times of today with !mapday.', [Match.MapName]), CLR_HINT);
end;

{ The map of the day: a map of the maps list with a PURE time that counts (it can be finished),
  neither broken nor a squad map, the same all day: the names in order and the date decide, so a
  restart or a shuffled list keeps it. Read again on a new day, and every 10 minutes while no map fits. }
function TZSEngine.ClimbDayMap: AnsiString;
var
  Names: TStringList;
  k, M, Day: LongInt;
  H: LongWord;

  { the map chosen still fits: in the list, neither broken nor a squad map, with a PURE time }
  function StillFits(const Name: AnsiString): Boolean;
  var
    i, Mi: LongInt;
  begin
    Result := False;
    for i := 0 to High(MV.List) do
      if SameText(MV.List[i], Name) then
      begin
        Mi := DB.FindMap(Name, False);
        Result := not ((Mi >= 0) and ((DB.Maps[Mi].ClimbType = CLIMB_TYPE_BROKEN) or
          (DB.Maps[Mi].ClimbType = CLIMB_TYPE_COOP))) and (Length(DB.Climb.Board(Name, CLIMB_PURE)) > 0);
        Exit;
      end;
  end;

begin
  Result := '';
  if not ClimbOn or not MV.ListKnown then
    Exit;
  Day := Trunc(Now);
  if Day = FDayMapDay then
  begin
    { the same map all day while it fits; one marked broken or taken out of the list is chosen again }
    if (FDayMap <> '') and StillFits(FDayMap) then
      Exit(FDayMap);
    if (FDayMap = '') and (MonoMs - FDayMapTried < 10 * 60 * 1000) then
      Exit('');
  end;
  FDayMapDay := Day;
  FDayMapTried := MonoMs;
  FDayMap := '';
  Names := TStringList.Create;
  try
    Names.Sorted := True;
    Names.Duplicates := dupIgnore;
    Names.CaseSensitive := False;
    for k := 0 to High(MV.List) do
    begin
      if MV.List[k] = '' then
        Continue;
      M := DB.FindMap(MV.List[k], False);
      if (M >= 0) and ((DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN) or (DB.Maps[M].ClimbType = CLIMB_TYPE_COOP)) then
        Continue;
      if Length(DB.Climb.Board(MV.List[k], CLIMB_PURE)) = 0 then
        Continue;
      Names.Add(MV.List[k]);
    end;
    if Names.Count = 0 then
      Exit;
    { neighbouring days land far apart in the list }
    H := LongWord(Day) * LongWord(2654435761);
    H := H xor (H shr 15);
    FDayMap := Names[LongInt(H mod LongWord(Names.Count))];
    Result := FDayMap;
  finally
    Names.Free;
  end;
end;

{ the order of the website's card of the day: the time, then the date (to the second, as SQL keeps it), then the number }
function CompareDayRuns(A, B: Pointer): LongInt;
var
  X, Y: PClimbRunRec;
begin
  X := A;
  Y := B;
  Result := CompareValue(X^.Ticks, Y^.Ticks);
  if Result = 0 then
    Result := CompareValue(Round(X^.Date * 86400000.0) div 1000, Round(Y^.Date * 86400000.0) div 1000);
  if Result = 0 then
    Result := CompareValue(X^.RunId, Y^.RunId);
end;

{ the PURE runs of today (the server's date) on a map that count (approved or waiting for a check): the
  best of each account, the best first, at most Limit run numbers }
function TZSEngine.ClimbTodayBoard(const Map: AnsiString; Limit: LongInt): TIntArray;
var
  Ids, Who: TIntArray;
  Runs: TList;
  k, j, n: LongInt;
  Today: Double;
  R: PClimbRunRec;
begin
  Result := nil;
  if Limit <= 0 then
    Exit;
  Today := Trunc(Now);
  Ids := DB.Climb.RunsOfMap(Map, CLIMB_PURE);
  Runs := TList.Create;
  try
    { every run of the map: runs merged from another account need not lie in the order of their dates }
    for k := 0 to High(Ids) do
    begin
      R := DB.Climb.Run(Ids[k]);
      if R = nil then
        Continue;
      { today only: from its midnight up to (not with) the next one; a run dated later (a clock set back) stays out }
      if (R^.Date < Today) or (R^.Date >= Today + 1) or (R^.Ticks <= 0) then
        Continue;
      if (R^.Status <> CLIMB_APPROVED) and (R^.Status <> CLIMB_PENDING) then
        Continue;
      Runs.Add(R);
    end;
    { sorted once: the first run of an account is its best, and the accounts come in the order of their bests, so
      the first Limit accounts are the board (no search through every account) }
    Runs.Sort(@CompareDayRuns);
    SetLength(Result, Limit);
    SetLength(Who, Limit);
    n := 0;
    for k := 0 to Runs.Count - 1 do
    begin
      R := Runs[k];
      j := 0;
      while (j < n) and (Who[j] <> R^.AccountId) do
        Inc(j);
      if j < n then
        Continue;
      Who[n] := R^.AccountId;
      Result[n] := R^.RunId;
      Inc(n);
      if n = Limit then
        Break;
    end;
    SetLength(Result, n);
  finally
    Runs.Free;
  end;
end;

function TZSEngine.ClimbMapTeam: LongInt;
var
  k: LongInt;
  Alpha, Bravo: Boolean;
begin
  Result := Cfg.ClimbTeam;
  if (Result <> 0) or (FGeo = nil) or not FGeo.Loaded then Exit;
  Alpha := False;
  Bravo := False;
  for k := 0 to FGeo.SpawnCount - 1 do
    case FGeo.SpawnStyle(k) of
      TEAM_ALPHA: Alpha := True;
      TEAM_BRAVO: Bravo := True;
    end;
  if Alpha and not Bravo then Result := TEAM_ALPHA;
  if Bravo and not Alpha then Result := TEAM_BRAVO;
end;

function TZSEngine.ClimbBotTeam: LongInt;
begin
  Result := ClimbTeamNo;
  if Result = 0 then Result := TEAM_ALPHA;
end;

{ a run starts this near a spawn point of the climbers at most: a reset main.pas could not carry out
  (another script took the respawn) never starts a run in the middle of the map }
function TZSEngine.ClimbStartOk(Team: LongInt; X, Y: Single): Boolean;
var
  k: LongInt;
  DX, DY, R: Single;
begin
  Result := True;
  if (Cfg.ClimbStartRadius <= 0) or (FGeo = nil) or not FGeo.Loaded or (FGeo.SpawnCount = 0) then
    Exit;
  Result := False;
  R := Cfg.ClimbStartRadius;
  for k := 0 to FGeo.SpawnCount - 1 do
    if FGeo.SpawnStyle(k) = Team then
    begin
      DX := X - FGeo.SpawnX(k);
      DY := Y - FGeo.SpawnY(k);
      if DX * DX + DY * DY <= R * R then
        Exit(True);
      { FixedStart: only the first one (where main.pas puts every climber) }
      if Cfg.ClimbFixedStart then
        Exit;
    end;
  { a map without a spawn point of the climbers: anywhere }
  for k := 0 to FGeo.SpawnCount - 1 do
    if FGeo.SpawnStyle(k) = Team then
      Exit;
  Result := True;
end;

{ a SAVE run goes on after R or a death only when there is a save to go back to }
function ClimbGoesOn(const R: TClimbRun): Boolean;
begin
  Result := R.Running and (R.Mode = CLIMB_SAVE) and (R.SaveCount > 0);
end;

{ Called on the game thread after Shutdown drained the worker. Only plain run data
  goes into the event. The live tape stays in this process until the roster is rebound. }
function TZSEngine.ClimbReloadEvent(S: LongInt; out E: TZSEvent): Boolean;
begin
  Result := IsReady and ClimbOn and not ClimbCoopMap and Live[S].Active and Live[S].Human and
    FClimb[S].Running and (FClimb[S].MapSerial = FMapSerial) and (FPausedSince = 0);
  if not Result then Exit;
  E := NewEvent(zeClimb);
  E.Slot := S;
  E.I[0] := CL_RESUME;
  E.I[1] := FDemoMapTick;
  E.I[2] := FDemoMapCaps;
  E.I[3] := LongInt(FCheckpointRoute);
  SetString(E.S1, PAnsiChar(@FClimb[S]), SizeOf(TClimbRun));
  E.S2 := FDemoFile;
  SetString(E.S3, PAnsiChar(@FDemoMapTime), SizeOf(FDemoMapTime));
  E.S4 := TeleRunText(S);
end;

{ [Climb] AttemptsPerMinute: one more attempt of the player may count while his bucket has a
  token; a token comes back every 60 / AttemptsPerMinute seconds of the game, up to AttemptsPerMinute.
  A finish always counts and takes a token when there is one. }
function TZSEngine.ClimbAttemptToken(S, Tick: LongInt; Finish: Boolean): Boolean;
var
  k, n, Key, Idx, Cap: LongInt;
  B: ^TClimbAttemptBucket;
begin
  Cap := Cfg.ClimbAttemptsPerMinute;
  if Cap <= 0 then
    Exit(True);
  Idx := Identity.StatsIndex(S);
  if DB.Valid(Idx) then
    Key := DB.Profiles[Idx]^.ID
  else
    Key := -S;
  { the bucket of an account without an attempt for a minute is full again: it goes }
  for k := High(FAttemptBuckets) downto 0 do
    if (FAttemptBuckets[k].Key > 0) and (FAttemptBuckets[k].Key <> Key) and
       (Tick - FAttemptBuckets[k].Tick >= 60 * TICKS_PER_SECOND) then
    begin
      FAttemptBuckets[k] := FAttemptBuckets[High(FAttemptBuckets)];
      SetLength(FAttemptBuckets, Length(FAttemptBuckets) - 1);
    end;
  n := -1;
  for k := 0 to High(FAttemptBuckets) do
    if FAttemptBuckets[k].Key = Key then
      n := k;
  if n < 0 then
  begin
    n := Length(FAttemptBuckets);
    SetLength(FAttemptBuckets, n + 1);
    FAttemptBuckets[n].Key := Key;
    FAttemptBuckets[n].Tokens := Cap;
    FAttemptBuckets[n].Tick := Tick;
  end;
  B := @FAttemptBuckets[n];
  if Tick > B^.Tick then
  begin
    B^.Tokens := Min(1.0 * Cap, B^.Tokens + (Tick - B^.Tick) * Cap / (60.0 * TICKS_PER_SECOND));
    B^.Tick := Tick;
  end;
  Result := Finish or (B^.Tokens >= 1);
  if B^.Tokens >= 1 then
    B^.Tokens := B^.Tokens - 1;
end;

{ [Climb] AttemptMinSeconds, AttemptMinDistance: the run of S is an attempt of the map once it
  is real - it went on AttemptMinSeconds (0: right from its start), the player got AttemptMinDistance
  pixels from where it started (X, Y: where the player is, when the event knows it) or it finished - and the
  player's bucket has a token (AttemptsPerMinute). Once a run: the attempts of the map, of the profile
  and of the record of the account on the map, which the first attempt that counts makes. A run that
  is real but finds no token may still count later in the run (the second of ClimbSecond). }
procedure TZSEngine.ClimbTryAttempt(S, Tick: LongInt; X, Y: Single; HasPos, Finish: Boolean);
var
  M, Idx, k: LongInt;
  P: PPlayerProfile;
begin
  if not FClimb[S].Running or FClimb[S].Counted or (FClimb[S].MapSerial <> FMapSerial) then
    Exit;
  if not Finish and (Cfg.ClimbAttemptMinSeconds > 0) and
     (Int64(Tick) - FClimb[S].StartTick < Int64(Cfg.ClimbAttemptMinSeconds) * TICKS_PER_SECOND) and
     (not HasPos or (Cfg.ClimbAttemptMinDistance <= 0) or
      (Sqr(X - FClimb[S].StartX) + Sqr(Y - FClimb[S].StartY) < Sqr(1.0 * Cfg.ClimbAttemptMinDistance))) then
    Exit;
  if not ClimbAttemptToken(S, Tick, Finish) then
    Exit;
  FClimb[S].Counted := True;
  M := Match.MapIndex;
  if (M >= 0) and (M < DB.MapCount) then
  begin
    Inc(DB.Maps[M].ClimbAttempts);
    DB.TouchMap(M);
  end;
  { [Climb] AutoTier: the attempts move the tier of the map; ClimbSecond checks it }
  if Cfg.ClimbAutoTier then
  begin
    if (FClimbTierMap <> '') and (FClimbTierMap <> Match.MapName) then
      ClimbAutoTierCheck(FClimbTierMap);
    FClimbTierMap := Match.MapName;
  end;
  Idx := Identity.StatsIndex(S);
  if not DB.Valid(Idx) then
    Exit;
  P := DB.Profiles[Idx];
  Inc(P^.ClimbAttempts);
  DB.Touch(Idx);
  k := DB.Climb.Obtain(P^.ID, FClimb[S].Mode, Match.MapName);
  Inc(DB.Climb[k]^.Attempts);
  DB.Climb[k]^.LastDate := Now;
  DB.Climb.Touch(k);
end;

procedure TZSEngine.EvClimb(var E: TZSEvent);
var
  S, Idx, M, k: LongInt;
  P: PPlayerProfile;
begin
  { the replay of a run: also when its player has left in the meantime }
  if E.I[0]=CL_APPEARANCE then begin
    if SlotValid(E.Slot) and Live[E.Slot].Human then
      FWebColors[E.Slot]:=IntToHex(E.I[1],6)+IntToHex(E.I[2],6)+IntToHex(E.I[3],6);
    Exit;
  end;
  if E.I[0] = CL_WEB_OBJECTS then
  begin
    if ClimbOn and Cfg.ClimbWebMotion and (Length(E.S1)<=900) and (Length(E.S1) mod 10=0) then begin
      for k:=Low(FWebObjects) to High(FWebObjects)-1 do FWebObjects[k]:=FWebObjects[k+1];
      FWebObjects[High(FWebObjects)]:='['+IntToStr(E.Tick)+','+JsonStr(EncodeStringBase64(E.S1))+']';
    end;
    Exit;
  end;
  if E.I[0] = CL_WEB_FRAMES then
  begin
    if SlotValid(E.Slot) and ClimbOn and Cfg.ClimbWebMotion and Live[E.Slot].Human and
       (Length(E.S1) > 0) and (Length(E.S1) <= 1140) and (Length(E.S1) mod 19 = 0) then
    begin
      FWebFrames[E.Slot] := EncodeStringBase64(E.S1);
      FWebWeapons[E.Slot] := '';
      if Length(E.S2) = 3 * (Length(E.S1) div 19) then
        FWebWeapons[E.Slot] := EncodeStringBase64(E.S2);
      FWebShots[E.Slot] := '';
      if (Length(E.S3) <= 96 * 25) and (Length(E.S3) mod 25 = 0) then
        FWebShots[E.Slot] := EncodeStringBase64(E.S3);
      FWebFrameAt[E.Slot] := MonoMs;
    end;
    Exit;
  end;
  if E.I[0] = CL_TAPE then
  begin
    ClimbOnTape(E);
    Exit;
  end;
  if E.I[0] = CL_REPLAY_BOT then
  begin
    if (FRpSlot <> 0) and FRpShown and (E.I[1] = FRpRequest) then
    begin
      { SC3 owns the bot slot. The queued join event may still be pending. }
      if (E.I[2] >= 1) and (E.I[2] <= MAX_PLAYERS) then
      begin
        FRpBotSlot := E.I[2];
        ClimbRecordPlay;
        if FRpMode = REPLAY_LOOP then
          Say(FRpSlot, 'Replay bot ready. Use !watch to spectate.', CLR_GOOD)
        else
          Say(FRpSlot, 'Race ghost ready. Move to start.', CLR_GOOD);
      end
      else
      begin
        S := FRpSlot;
        ClimbReplayEnd;
        Say(S, 'Replay bot unavailable. Check for a free player slot and try again.', CLR_WARN);
      end;
    end;
    Exit;
  end;
  S := E.Slot;
  if not ClimbOn or not SlotValid(S) or not Live[S].Active or not Live[S].Human then
    Exit;
  M := Match.MapIndex;
  if M >= DB.MapCount then
    M := -1;
  Idx := Identity.StatsIndex(S);
  if DB.Valid(Idx) then
    P := DB.Profiles[Idx]
  else
    P := nil;
  case E.I[0] of
    CL_RESUME:
      begin
        if (Length(E.S1) <> SizeOf(TClimbRun)) or (Length(E.S3) <> SizeOf(FDemoMapTime)) or ClimbCoopMap then Exit;
        Move(E.S1[1], FClimb[S], SizeOf(TClimbRun));
        FClimb[S].MapSerial := FMapSerial;
        FClimb[S].HudShown := -1;
        TeleRunTake(S, E.S4);
        if LongWord(E.I[3]) <> FCheckpointRoute then
          FClimb[S].CheckpointRoute := Crc32Str('edit/' + IntToHex(FClimb[S].CheckpointRoute, 8) + '/' + IntToHex(FCheckpointRoute, 8));
        FDemoMapTick := E.I[1];
        FDemoMapCaps := E.I[2];
        FDemoFile := E.S2;
        Move(E.S3[1], FDemoMapTime, SizeOf(FDemoMapTime));
        ClimbSlotSave[S] := Ord(FClimb[S].Chosen = CLIMB_SAVE);
        ClimbSpawnAt(S);
        RefreshHud(S, True);
      end;
    CL_START:
      begin
        if (Live[S].Team < TEAM_ALPHA) or (Live[S].Team > TEAM_DELTA) then
          Exit;
        { a SAVE run goes on after a load }
        if FClimb[S].Running and (FClimb[S].Mode = CLIMB_SAVE) then
          Exit;
        VisitStage(S, VST_MOVED);
        if not ClimbStartOk(Live[S].Team, E.F[0], E.F[1]) then
        begin
          FClimb[S].Running := False;
          Say(S, 'Your run is not timed: it did not start at the start. Press R to start again.', CLR_WARN);
          Exit;
        end;
        VisitStage(S, VST_RUN);
        { saves belong to one run }
        ClimbClearSaves(S);
        { a new run: the clock in its own colour until the first checkpoint }
        ShowSetTimerTint(S, 0);
        FClimb[S].Running := True;
        FClimb[S].StartTick := E.Tick - E.I[1];
        FClimb[S].RawStart := FClimb[S].StartTick;
        FClimb[S].SavesMade := 0;
        FClimb[S].NextCp := 0;
        FClimb[S].CheckpointRoute := FCheckpointRoute;
        FClimb[S].MapSerial := FMapSerial;
        FClimb[S].Mode := ClimbModeOf(S);
        FClimb[S].Paused := False;
        FClimb[S].Loads := 0;
        FClimb[S].HudShown := -1;
        FClimb[S].StartX := E.F[0];
        FClimb[S].StartY := E.F[1];
        FClimb[S].Counted := False;
        FClimb[S].TeleSet := FTeleSet.Id;
        { an attempt of the map once it is real (AttemptMinSeconds = 0: right away, as every start) }
        ClimbTryAttempt(S, E.Tick, E.F[0], E.F[1], True, False);
        RefreshHud(S, True);
      end;
    CL_RESET:
      begin
        ClimbStay(S);
        if M >= 0 then
        begin
          Inc(DB.Maps[M].ClimbResets);
          DB.TouchMap(M);
        end;
        if P <> nil then
        begin
          Inc(P^.ClimbResets);
          DB.Touch(Idx);
        end;
        { the run is an attempt if it went far enough from its start (X, Y: where R was pressed) }
        ClimbTryAttempt(S, E.Tick, E.F[0], E.F[1], True, False);
        { SAVE: R is a load - main.pas respawns the player at his save, the run goes on }
        if ClimbGoesOn(FClimb[S]) then
          Inc(FClimb[S].Loads)
        else
        begin
          FClimb[S].Running := False;
          FClimb[S].LastTicks := 0;
        end;
        RefreshHud(S, True);
      end;
    CL_DEATH:
      begin
        ClimbTryAttempt(S, E.Tick, E.F[0], E.F[1], True, False);
        if ClimbGoesOn(FClimb[S]) then
          Inc(FClimb[S].Loads)
        else
        begin
          FClimb[S].Running := False;
          FClimb[S].LastTicks := 0;
        end;
        RefreshHud(S, True);
      end;
    CL_FULLRESET:
      if FClimb[S].Chosen = CLIMB_SAVE then
      begin
        ClimbTryAttempt(S, E.Tick, E.F[0], E.F[1], True, False);
        FClimb[S].Running := False;
        ClimbClearSaves(S);
        ClimbRespawnNow(S);
        Say(S, 'Back to the start: your saves are gone.', CLR_HINT);
        RefreshHud(S, True);
      end;
    CL_SAVE:
      ClimbStoreSave(S, E.F[0], E.F[1]);
    CL_ZONE:
      ClimbOnZone(S, E.I[1], E.Tick);
    CL_TELE, CL_TELE_DONE:
      TeleOnEvent(S, E);
    CL_SAVEFAIL:
      case E.I[1] of
        CSF_TELE: Say(S, 'Not during a teleport or a launch: a moment later.', CLR_WARN);
        CSF_DEAD: Say(S, 'You can save only while you play.', CLR_WARN);
        CSF_AIR: Say(S, 'Stand on the ground to save.', CLR_WARN);
        CSF_MOVING: Say(S, 'Stand still to save.', CLR_WARN);
        CSF_FLAG: Say(S, 'Not with the flag.', CLR_WARN);
      end;
  end;
end;

{ the first spawn of a visit tells the player how a run goes ([Climb] SpawnHint) - what to do at all while his account
  has no finish, and how to see the clock while it has the HUD off as well. Where the account is not known yet, it
  comes with the welcome }
procedure TZSEngine.ClimbFirstNote(S: LongInt);
var
  Idx: LongInt;
begin
  if not ClimbOn or not Cfg.ClimbSpawnHint or FClimb[S].Hinted or not Live[S].Human or Identity.IsPending(S) then
    Exit;
  FClimb[S].Hinted := True;
  Idx := Identity.ProfileIndex(S);
  if DB.Valid(Idx) and (DB.Profiles[Idx]^.ClimbFinishes = 0) then
  begin
    ClimbNote(S, CLIMB_FIRST_HINT, CLR_HINT, True);
    if Cfg.HudEnabled and not DB.Profiles[Idx]^.DisplayHUD then
      Say(S, 'Type !hud to see the running clock, your best and the record.', CLR_HINT);
  end
  else
    ClimbNote(S, 'move = the clock runs   R = start again', CLR_HINT, True);
end;

{ a respawn that was no load of a SAVE run (another script, a team change) ends the run }
procedure TZSEngine.ClimbOnSpawn(S: LongInt);
begin
  if not ClimbOn then
    Exit;
  ClimbFirstNote(S);
  if not FClimb[S].Running then
    Exit;
  if not ClimbGoesOn(FClimb[S]) then
  begin
    ClimbTryAttempt(S, GameTick, 0, 0, False, False);
    FClimb[S].Running := False;
    RefreshHud(S, True);
  end;
end;

procedure TZSEngine.ClimbStoreSave(S: LongInt; X, Y: Single);
var
  n, k, d, Slots: LongInt;
begin
  if FClimb[S].Chosen <> CLIMB_SAVE then
  begin
    Say(S, 'Saves are for the SAVE mode: !mode save (your run starts again).', CLR_WARN);
    Exit;
  end;
  if not FClimb[S].Running then
  begin
    Say(S, 'Start your run first (move from the start): saves belong to a run.', CLR_WARN);
    Exit;
  end;
  Slots := EnsureRange(Cfg.ClimbSaveSlots, 1, CLIMB_SAVE_MAX);
  n := FClimb[S].SaveCount;
  if n >= Slots then
  begin
    { the oldest go, as many as it takes (SaveSlots may have been lowered) }
    d := n - Slots + 1;
    for k := d to n - 1 do
    begin
      FClimb[S].SaveX[k - d] := FClimb[S].SaveX[k];
      FClimb[S].SaveY[k - d] := FClimb[S].SaveY[k];
    end;
    n := Slots - 1;
  end;
  FClimb[S].SaveX[n] := X;
  FClimb[S].SaveY[n] := Y;
  FClimb[S].SaveCount := n + 1;
  Inc(FClimb[S].SavesMade);
  ClimbSpawnAt(S);
  Say(S, Format('Saved (%d). R goes back to it, !prev to the one before, hold R to start over.',
    [FClimb[S].SaveCount]), CLR_GOOD);
  ClimbNote(S, Format('SAVE %d', [FClimb[S].SaveCount]), CLR_GOOD, True);
  RefreshHud(S, True);
end;

{ !r: start over (in SAVE mode the saves go); R itself goes straight from the game thread }
procedure TZSEngine.ClimbReset(S: LongInt);
begin
  if not ClimbOn or not SlotValid(S) then
    Exit;
  if (Live[S].Team < TEAM_ALPHA) or (Live[S].Team > TEAM_DELTA) then
  begin
    Say(S, 'Join a team first.', CLR_WARN);
    Exit;
  end;
  ClimbStay(S);
  ClimbTryAttempt(S, GameTick, 0, 0, False, False);
  FClimb[S].Running := False;
  ClimbClearSaves(S);
  ClimbRespawnNow(S);
end;

procedure TZSEngine.ClimbSetMode(S, Mode: LongInt);
var
  Key: AnsiString;
begin
  if not ClimbOn or not SlotValid(S) then
    Exit;
  if FClimb[S].Chosen = Mode then
  begin
    Say(S, Format('You climb in %s mode already.', [ClimbModeTitle(Mode)]), CLR_HINT);
    Exit;
  end;
  ClimbTryAttempt(S, GameTick, 0, 0, False, False);
  FClimb[S].Running := False;
  ClimbClearSaves(S);
  FClimb[S].Chosen := Mode;
  ClimbSlotSave[S] := Ord(Mode = CLIMB_SAVE);
  if (FRaceKind[S] <> 0) or (FTrailKind[S] <> 0) then
    ClimbRaceApply(S, True);
  if (Live[S].Team >= TEAM_ALPHA) and (Live[S].Team <= TEAM_DELTA) then
    ClimbRespawnNow(S);
  if Mode = CLIMB_SAVE then
  begin
    Key := '';
    if Cfg.ClimbSaveKey <> 'none' then
      Key := ' (or the ' + Cfg.ClimbSaveKey + ' key)';
    Say(S, 'SAVE mode: !s' + Key + ' saves where you stand, R goes back to your last save, hold R to start over.',
      CLR_GOOD);
    Say(S, 'Your times go to !top save; a finish in SAVE mode does not change the map. !mode pure goes back.', CLR_HINT);
  end
  else
    Say(S, 'PURE mode: no saves, the times of !top. R starts again.', CLR_GOOD);
  RefreshHud(S, True);
end;

{ !s: the game thread checks the soldier of the next tick (zs_climb_live) }
procedure TZSEngine.ClimbSave(S: LongInt);
begin
  if not ClimbOn or not SlotValid(S) then
    Exit;
  if FClimb[S].Chosen <> CLIMB_SAVE then
    Say(S, 'You are in PURE mode: !mode save first (your run starts again).', CLR_WARN)
  else if not FClimb[S].Running then
    Say(S, 'Start your run first (move from the start): saves belong to a run.', CLR_WARN)
  else
    ClimbLiveRequestSave(S);
end;

{ !l: back to the last save, as R }
procedure TZSEngine.ClimbLoad(S: LongInt);
begin
  if not ClimbOn or not SlotValid(S) then
    Exit;
  if FClimb[S].Chosen <> CLIMB_SAVE then
    Say(S, 'You are in PURE mode: there are no saves (!mode save).', CLR_WARN)
  else if FClimb[S].SaveCount = 0 then
    Say(S, 'No save yet: !s saves where you stand.', CLR_WARN)
  else
  begin
    { with ResetMethod = kill the death counts the load }
    if FClimb[S].Running and not Cfg.ClimbResetKill then
      Inc(FClimb[S].Loads);
    ClimbRespawnNow(S);
  end;
end;

{ !prev: the last save goes, back to the one before }
procedure TZSEngine.ClimbPrev(S: LongInt);
begin
  if not ClimbOn or not SlotValid(S) then
    Exit;
  if (FClimb[S].Chosen <> CLIMB_SAVE) or (FClimb[S].SaveCount = 0) then
  begin
    Say(S, 'No save to go back from.', CLR_WARN);
    Exit;
  end;
  Dec(FClimb[S].SaveCount);
  ClimbSpawnAt(S);
  if FClimb[S].SaveCount = 0 then
  begin
    Say(S, 'That was your first save: it is gone. R starts over now.', CLR_HINT);
    RefreshHud(S, True);
    Exit;
  end;
  if FClimb[S].Running and not Cfg.ClimbResetKill then
    Inc(FClimb[S].Loads);
  ClimbRespawnNow(S);
  Say(S, Format('Back to save %d.', [FClimb[S].SaveCount]), CLR_HINT);
  RefreshHud(S, True);
end;

{ a PURE finish of S: the map changes after AdvanceDelaySeconds. Whoever plays alone may stay with R (ClimbStay) }
procedure TZSEngine.ClimbScheduleAdvance(S: LongInt);
var
  M, k: LongInt;
  Next, Text: AnsiString;
begin
  if not Cfg.ClimbAdvanceOnCap or (FClimbAdvanceTick <> 0) or not Match.Active or
     (MV.ChangeTarget <> '') or (GameTick < MV.ChangingUntil) then
    Exit;
  M := Match.MapIndex;
  if (M >= 0) and (M < DB.MapCount) and (DB.Maps[M].ClimbType = CLIMB_TYPE_COOP) then
    Exit;
  if GameTick - Match.StartTick < Cfg.ClimbAdvanceMinMap * TICKS_PER_SECOND then
    Exit;
  FClimbAdvanceTick := Max(1, GameTick + Cfg.ClimbAdvanceDelay * TICKS_PER_SECOND);
  Next := MapVoteNextMap;
  if Next = '' then
    Text := Format('The map changes in %d s', [Cfg.ClimbAdvanceDelay])
  else
    Text := Format('Next map in %d s: %s', [Cfg.ClimbAdvanceDelay, Next]);
  FClimbStaySlot := 0;
  if (Cfg.ClimbAdvanceDelay > 0) and (HumansPlaying = 1) then
  begin
    FClimbStaySlot := S;
    Text := Text + ' - press R to stay';
  end
  else if Next = '' then
    Text := Text + '.';
  Broadcast(Text, CLR_HINT);
  { the others hear it in the middle of the screen too (the finisher reads his own finish there) }
  for k := 1 to MAX_PLAYERS do
    if (k <> S) and Live[k].Active and Live[k].Human and (Live[k].Team <> TEAM_SPEC) then
    begin
      if Next = '' then
        ClimbNote(k, Format('map change in %d s', [Cfg.ClimbAdvanceDelay]), CLR_HINT, True)
      else
        ClimbNote(k, Format('next map in %d s: %s', [Cfg.ClimbAdvanceDelay, Next]), CLR_HINT, True);
    end;
end;

{ R before the map change a finish asked for: the only player stays on this map }
procedure TZSEngine.ClimbStay(S: LongInt);
begin
  if (FClimbStaySlot <> S) or (FClimbAdvanceTick = 0) or (HumansPlaying <> 1) then
    Exit;
  FClimbStaySlot := 0;
  FClimbAdvanceTick := 0;
  Say(S, 'You stay on this map.', CLR_HINT);
end;

{ a map change nobody asked for: after a finish, or because nobody plays }
procedure TZSEngine.ClimbChangeMap(const Map: AnsiString);
var
  A: TZSAction;
begin
  MV.ChangeTarget := Map;
  MV.ChangeOwn := True;
  MV.ChangeDue := GameTick + MV_CHANGE_WAIT_TICKS;
  A := NewAction(ACT_MAP_CHANGE, 0, 0, Map);
  A.P1 := Ord(Map = MapVoteNextMap);
  { it belongs to the map it was decided on: main.pas drops it once another one is on its way }
  A.P2 := 1;
  A.P3 := FClimbMapTick;
  EmitAction(A);
end;

procedure TZSEngine.ClimbAdvanceNow;
var
  Next: AnsiString;
begin
  if MV.Active then Exit; { A pending vote gets its result before automatic rotation. }
  FClimbAdvanceTick := 0;
  { a vote or an admin is changing the map already }
  if not Match.Active or (MV.ChangeTarget <> '') or (GameTick < MV.ChangingUntil) then
    Exit;
  Next := MapVoteNextMap;
  if Next = '' then
  begin
    WriteServer('[ZitroStats] climb: the next map is not known (the maps list did not reach the library)');
    Exit;
  end;
  ClimbChangeMap(Next);
end;

{ [Climb] WelcomeMaps, at the start and at a reload of the settings: a name without its file is left out }
procedure TZSEngine.ClimbReadWelcomeMaps;
var
  Names: TStringArray;
  k: LongInt;
begin
  FWelcomeMaps := nil;
  if not Cfg.ClimbEnabled then
    Exit;
  Names := SplitWords(StringReplace(Cfg.ClimbWelcomeMaps, ',', ' ', [rfReplaceAll]));
  for k := 0 to High(Names) do
    if FileExists(MapVoteFolder + PathDelim + Names[k] + '.pms') then
    begin
      SetLength(FWelcomeMaps, Length(FWelcomeMaps) + 1);
      FWelcomeMaps[High(FWelcomeMaps)] := Names[k];
    end
    else
      WriteServer(Format('[ZitroStats] [Climb] WelcomeMaps: %s.pms is not in the maps folder, the name is left out.',
        [Names[k]]));
end;

{ once a second: an empty server waits on an easy map ([Climb] WelcomeMaps). The time without players goes on over a
  map change: when a map nobody played on ends, the next welcome map comes at once. }
procedure TZSEngine.ClimbWelcomeSecond;
var
  Pool: TStringArray;
  k, n: LongInt;
begin
  if HumansPlaying > 0 then
  begin
    MV.CurPlayed := True;
    FEmptySince := 0;
    FWelcomeWait := 0;
    FWelcomeHold := False;
    Exit;
  end;
  if FEmptySince = 0 then
    FEmptySince := Max(1, VisitNow);
  if (FWelcomeMaps = nil) or (Cfg.ClimbWelcomeMinutes = 0) or not Match.Active then
    Exit;
  for k := 0 to High(FWelcomeMaps) do
    if SameText(FWelcomeMaps[k], Match.MapName) then
    begin
      FWelcomeWait := 0;
      Exit;
    end;
  if FWelcomeHold or MV.Active or (MV.ChangeTarget <> '') or (GameTick < MV.ChangingUntil) or
     (FClimbAdvanceTick <> 0) or (VisitNow - FEmptySince < Int64(Cfg.ClimbWelcomeMinutes) * 60 * TICKS_PER_SECOND) or
     (VisitNow - FJoinedAt < 60 * TICKS_PER_SECOND) or (VisitNow < FWelcomeWait) then
    Exit;
  Pool := nil;
  SetLength(Pool, Length(FWelcomeMaps));
  n := 0;
  for k := 0 to High(FWelcomeMaps) do
    if not SameText(FWelcomeMaps[k], FWelcomeLast) then
    begin
      Pool[n] := FWelcomeMaps[k];
      Inc(n);
    end;
  { no other one: the same again }
  if n > 0 then
    FWelcomeLast := Pool[RandomIndex(n)];
  { until this one runs, no other try for as long }
  FWelcomeWait := VisitNow + Int64(Cfg.ClimbWelcomeMinutes) * 60 * TICKS_PER_SECOND;
  WriteServer(Format('[ZitroStats] climb: nobody plays, the map changes to %s (WelcomeMaps).', [FWelcomeLast]));
  ClimbChangeMap(FWelcomeLast);
end;

function TZSEngine.ClimbAccountName(AccountId: LongInt): AnsiString;
var
  Idx: LongInt;
begin
  Idx := DB.IndexOfId(AccountId);
  if DB.Valid(Idx) then
    Result := DB.Profiles[Idx]^.ActiveName
  else
    Result := '#' + IntToStr(AccountId);
end;

function TZSEngine.ClimbRouteGeometry: Int64;
begin
  if FGeo.Loaded then Result := Int64(FGeo.Checksum) + 1
  else Result := -Round(Match.StartTime * MSecsPerDay);
end;

function TZSEngine.ClimbSplitRoute(Route: LongWord): AnsiString;
begin
  if Route <> FCheckpointRoute then Exit('mixed');
  Result := IntToHex(ClimbRouteGeometry, 16) + '-' + IntToHex(Route, 8);
end;

function TZSEngine.ClimbRouteNow: AnsiString;
begin
  Result := ClimbSplitRoute(FCheckpointRoute);
end;
