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
  { 7.7.0: the map it is for (the tick of its start, as ACT_MAP_CHANGE): main.pas drops a place of the map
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

{ The map of the day (7.0): a map of the maps list with a PURE time that counts (it can be finished),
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

function TZSEngine.ClimbMode(S: LongInt): LongInt;
begin
  Result := FClimb[S].Chosen;
end;

{ a run starts this near a spawn point of the climbers at most: a reset main.pas could not carry out
  (another script took the respawn) never starts a run in the middle of the map }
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

{ [Climb] AttemptsPerMinute (7.5.0): one more attempt of the player may count while his bucket has a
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

{ [Climb] AttemptMinSeconds, AttemptMinDistance (7.5.0): the run of S is an attempt of the map once it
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
        FClimb[S].Mode := ClimbMode(S);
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

procedure TZSEngine.ClimbCountFinish(M, Mode, Ticks: LongInt; Route: LongWord);
var
  Key: TFinishSeries;
begin
  if (M < 0) or (M >= DB.MapCount) then Exit;
  Key := Default(TFinishSeries);
  Key.ServerId := Cfg.MySQLServerID;
  Key.Mode := Mode;
  Key.Geometry := ClimbRouteGeometry;
  Key.Checkpoints := Route;
  CountFinish(DB.Maps[M].ClimbFinishHistory, Key, Ticks, Now);
  DB.TouchMap(M);
  FClimbDirty.Add(LowerCase(DB.Maps[M].MapName));
end;

{ A verified time can improve even while a faster, provisional PB is under review. }
procedure ClimbKeepApproved(var Entry: TClimbTime; const Run: TClimbRunRec);
begin
  if (Run.Status = CLIMB_APPROVED) and ((Entry.ApprovedTicks = 0) or (Run.Ticks < Entry.ApprovedTicks)) then
  begin
    Entry.ApprovedTicks := Run.Ticks;
    Entry.ApprovedDate := Run.Date;
  end;
end;

procedure TZSEngine.ClimbClassifyFinish(var Finish: TClimbRunRec; MapIndex, Rank: LongInt);
var
  Reference, ProtectedRank: LongInt;
begin
  if (MapIndex >= 0) and (DB.Maps[MapIndex].ClimbMinTicks > Finish.Ticks) then
    Finish.Flags := Finish.Flags or CRF_TOO_FAST;
  if (FReviewPolicy = 'top1') or (FReviewPolicy = 'top3') then
  begin
    if FReviewPolicy = 'top3' then ProtectedRank := 3 else ProtectedRank := 1;
    Reference := DB.Climb.ReviewedRankTicks(Finish.MapName, Finish.Mode, ProtectedRank);
    if (Reference = 0) or (Finish.Ticks <= Int64(Reference) + FProtectionTicks) then
      Finish.Flags := Finish.Flags or CRF_REVIEW;
  end
  else if FReviewPolicy = 'manual' then
    Finish.Flags := Finish.Flags or CRF_REVIEW
  else
  begin
    Reference := DB.Climb.ApprovedTimes(Finish.MapName)[Finish.Mode];
    if (Reference > 0) and (Cfg.ClimbReviewImprove > 0) and
       (Int64(Finish.Ticks) * 100 < Int64(Reference) * (100 - Cfg.ClimbReviewImprove)) then
      Finish.Flags := Finish.Flags or CRF_TOO_FAST;
    case Cfg.ClimbReview of
      1: if (Reference = 0) or (Finish.Ticks < Reference) then Finish.Flags := Finish.Flags or CRF_REVIEW;
      2: if Rank <= 3 then Finish.Flags := Finish.Flags or CRF_REVIEW;
      3: Finish.Flags := Finish.Flags or CRF_REVIEW;
    end;
  end;
  if Finish.Flags and (CRF_TOO_FAST or CRF_REVIEW or CRF_PAUSED) <> 0 then Finish.Status := CLIMB_PENDING;
end;

procedure TZSEngine.ClimbFinish(S, Ticks, FinishTick: LongInt);
var
  Idx, M, k, j, Old, WrOld, Rank, Place, Mode, RunId, OldRun: LongInt;
  P: PPlayerProfile;
  R: PClimbTime;
  Board: TIntArray;
  Map, Line, Who, Holder, Title, Saves, Wait, Note2: AnsiString;
  NewPB, NewWR, First, Waits: Boolean;
  CR: TClimbRunRec;
  PR: PClimbRunRec;
  PtsBefore: Double;
begin
  PtsBefore := 0;
  Mode := FClimb[S].Mode;
  Map := Match.MapName;
  Who := Live[S].Name;
  M := Match.MapIndex;
  if M >= DB.MapCount then
    M := -1;
  Saves := '';
  if Mode = CLIMB_SAVE then
    Saves := Format(' (SAVE, %d loads)', [FClimb[S].Loads]);
  Board := DB.Climb.Board(Map, Mode);
  WrOld := 0;
  Holder := '';
  if Length(Board) > 0 then
  begin
    WrOld := DB.Climb[Board[0]]^.BestTicks;
    Holder := ClimbAccountName(DB.Climb[Board[0]]^.AccountId);
  end;
  { the first finish of a map is a PURE one }
  First := (Mode = CLIMB_PURE) and (M >= 0) and (DB.Maps[M].ClimbFirstId = 0) and (Length(Board) = 0);
  if M >= 0 then
  begin
    Inc(DB.Maps[M].ClimbFinishes);
    ClimbCountFinish(M, Mode, Ticks, FClimb[S].CheckpointRoute);
  end;
  Idx := Identity.StatsIndex(S);
  if not DB.Valid(Idx) then
  begin
    Audit(Format('climb: finish without a profile on %s, slot %d, time %s; no run saved',
      [Map, S, FormatClimbTicks(Ticks)]));
    Say(S, Format('Finished in %s%s - you are not logged in, so the time is not saved.', [FormatClimbTicks(Ticks), Saves]),
      CLR_WARN);
    ClimbNote(S, FormatClimbTicks(Ticks), CLR_GOOD);
    ClimbNote(S, 'not logged in: the time is not saved', CLR_WARN, True);
    if Cfg.ClimbAnnounce >= 2 then
      Broadcast(Format('%s finished in %s%s', [Who, FormatClimbTicks(Ticks), Saves]), CLR_GOOD);
    Exit;
  end;
  P := DB.Profiles[Idx];
  Inc(P^.ClimbFinishes);
  DB.Touch(Idx);
  { the climb points of the account before the finish, for the note: what it gained }
  if Mode = CLIMB_SAVE then
    PtsBefore := ClimbAccountOf(P^.ID).Save
  else
    PtsBefore := ClimbAccountOf(P^.ID).Pure;
  if First then
  begin
    DB.Maps[M].ClimbFirstId := P^.ID;
    DB.Maps[M].ClimbFirstTime := Now;
    DB.TouchMap(M);
  end;
  k := DB.Climb.Obtain(P^.ID, Mode, Map);
  R := DB.Climb[k];
  Old := 0;
  if ClimbCounts(R^) then
    Old := R^.BestTicks;
  Inc(R^.Finishes);
  R^.LastDate := Now;
  NewPB := (Old = 0) or (Ticks < Old);
  if NewPB then
  begin
    R^.BestTicks := Ticks;
    R^.BestDate := R^.LastDate;
    R^.Status := CLIMB_APPROVED;
  end;
  NewWR := NewPB and ((WrOld = 0) or (Ticks < WrOld));
  if NewPB then Board := DB.Climb.Board(Map, Mode);
  Rank := 1;
  { its own counter (j) - Idx is the profile, AfterProfileChange(Idx) at the end needs it }
  for j := 0 to High(Board) do
  begin
    if DB.Climb[Board[j]]^.BestTicks > Ticks then Break;
    if Board[j] <> k then Inc(Rank)
    else if NewPB then Break;
  end;
  { what the texts say: after a slower run the place of the best, which stays }
  Place := Rank;
  if not NewPB then
    for j := 0 to High(Board) do
      if Board[j] = k then
        Place := j + 1;
  { Every measured finish has its own run. Only a personal best replaces the board entry. }
  ClearClimbRun(CR);
  CR.AccountId := P^.ID;
  CR.Mode := Mode;
  CR.MapName := Map;
  CR.RouteId := ClimbSplitRoute(FClimb[S].CheckpointRoute);
  if CR.RouteId <> 'mixed' then CR.RouteZones := FCheckpointZones;
  CR.Ticks := Ticks;
  CR.Date := R^.LastDate;
  CR.Loads := FClimb[S].Loads;
  CR.Saves := FClimb[S].SavesMade;
  { its official teleports and launches }
  TeleRunFill(S, CR);
  CR.PlayerName := Who;
  CR.PrevTicks := R^.ApprovedTicks;
  CR.PrevDate := R^.ApprovedDate;
  { the best the player raced against (R^ still holds it: the new best comes below), with its parts of
    the way - the checkpoints of the same route, else its own parts on a map without checkpoints }
  if (Old > 0) and (R^.BestRun > 0) then
  begin
    CR.PrevRun := R^.BestRun;
    CR.PrevBest := Old;
    PR := DB.Climb.Run(R^.BestRun);
    if PR <> nil then
    begin
      if Length(PR^.Splits) > 0 then
      begin
        if PR^.RouteId = CR.RouteId then
          CR.PrevSplits := Copy(PR^.Splits);
      end
      else
        CR.PrevSplits := Copy(PR^.AutoSplits);
    end;
  end;
  SetLength(CR.Splits, Min(FClimb[S].NextCp, CLIMB_CP_MAX));
  for j := 0 to High(CR.Splits) do
    CR.Splits[j] := FClimb[S].Splits[j];
  { LinkServerDemos: the demo of this map, and where in it the run starts }
  if Cfg.ClimbDemos then
  begin
    CR.Demo := ClimbDemoNow;
    if CR.Demo <> '' then
      CR.DemoAt := Max(0, (FClimb[S].RawStart - FDemoMapTick) div TICKS_PER_SECOND);
  end;
  if NewWR then
    CR.Flags := CR.Flags or CRF_WR;
  if NewPB then
    CR.Flags := CR.Flags or CRF_PB;
  if FClimb[S].Paused then
    CR.Flags := CR.Flags or CRF_PAUSED;
  ClimbClassifyFinish(CR, M, Rank);
  Waits := CR.Status = CLIMB_PENDING;
  OldRun := R^.BestRun;
  RunId := ClimbAddRun(CR);
  R := DB.Climb[k];
  ClimbKeepApproved(R^, CR);
  if NewPB then begin
    R^.BestRun := RunId;
    R^.Status := CR.Status;
    R^.Splits := Copy(CR.Splits);
    if OldRun > 0 then ClimbRetireRun(OldRun);
  end;
  DB.Climb.Touch(k, NewPB);
  { the replay: the tape of the game thread, from the first move to the capture (WebLiveMotion alone keeps the last
    second only) }
  if Cfg.ClimbRecordReplays and (ClimbTapeMax > 0) then
    ClimbLiveRequestTape(S, RunId, FClimb[S].RawStart, FinishTick);
  if NewPB then
    ClimbRescoreMap(Map)
  else if Cfg.ClimbAutoTier then
    { a finish moves the tier of AutoTier as well }
    ClimbAutoTierCheck(Map);
  PersistResult;
  Wait := '';
  if Waits then
    Wait := ' - waits for a check';

  Line := 'Finished in ' + FormatClimbTicks(Ticks) + Saves;
  if NewPB and (Old > 0) then
    Line := Line + Format(' - new personal best (%s)', [FormatClimbDelta(Ticks - Old)])
  else if NewPB then
    Line := Line + ' - your first finish here'
  else
    Line := Line + Format(' - your best is %s (%s)', [FormatClimbTicks(Old), FormatClimbDelta(Ticks - Old)]);
  Line := Line + Format(' - run #%d', [RunId]);
  if NewPB then
    Line := Line + Format(', #%d of %d.', [Place, Length(Board)])
  else
    Line := Line + Format(', you stay #%d of %d.', [Place, Length(Board)]);
  Say(S, Line, CLR_GOOD);
  { the note in the middle: the time big, the best, the place and the points below }
  if NewPB and (Old > 0) then
    Note2 := 'PB ' + FormatClimbDelta(Ticks - Old)
  else if NewPB then
    Note2 := 'first finish'
  else
    Note2 := 'PB ' + FormatClimbTicks(Old) + ' (' + FormatClimbDelta(Ticks - Old) + ')';
  Note2 := Note2 + Format('  #%d/%d', [Place, Length(Board)]);
  if Mode = CLIMB_SAVE then
    PtsBefore := ClimbAccountOf(P^.ID).Save - PtsBefore
  else
    PtsBefore := ClimbAccountOf(P^.ID).Pure - PtsBefore;
  if PtsBefore >= 0.05 then
    Note2 := Note2 + Format('  +%d.%d pts', [Trunc(PtsBefore + 0.05), Trunc((PtsBefore + 0.05) * 10) mod 10]);
  if Waits then
    Note2 := Note2 + '  (?)';
  if NewWR then
    ClimbNote(S, 'RECORD  ' + FormatClimbTicks(Ticks), CLR_TOP1)
  else if NewPB then
    ClimbNote(S, FormatClimbTicks(Ticks), CLR_GOOD)
  else
    ClimbNote(S, FormatClimbTicks(Ticks), CLR_HINT);
  ClimbNote(S, Note2, CLR_HINT, True);
  if Waits then
  begin
    Say(S, Format('Your time waits for a check by an admin (run #%d): it counts, marked ?, until then.', [RunId]), CLR_HINT);
    NotifyAdmins(Format('[ZitroStats] climb: run #%d of %s on %s (%s, %s) waits for a check: %s - /climb_pending',
      [RunId, Who, Map, ClimbModeTitle(Mode), FormatClimbTicks(Ticks), ClimbFlagsText(CR.Flags)]), CLR_WARN);
  end;
  if Mode = CLIMB_SAVE then
    Title := 'NEW SAVE RECORD'
  else
    Title := 'NEW MAP RECORD';
  if NewWR then
  begin
    HudEvent(S, 'RECORD!');
    if Cfg.ClimbAnnounce >= 1 then
    begin
      if WrOld > 0 then
        Broadcast(Format('%s: %s - %s (old record %s by %s, %s)%s', [Title, Who, FormatClimbTicks(Ticks),
          FormatClimbTicks(WrOld), Holder, FormatClimbDelta(Ticks - WrOld), Wait]), CLR_TOP1)
      else
        Broadcast(Format('%s: %s - %s%s', [Title, Who, FormatClimbTicks(Ticks), Wait]), CLR_TOP1);
    end;
  end
  else
  begin
    Line := Format('%s finished in %s%s', [Who, FormatClimbTicks(Ticks), Saves]);
    if NewPB then
    begin
      HudEvent(S, 'PB!');
      Line := Line + Format(' (#%d)', [Place]);
    end;
    if Cfg.ClimbAnnounce >= 2 then
      Broadcast(Line, CLR_GOOD);
  end;
  if First and (Cfg.ClimbAnnounce >= 1) then
    Broadcast(Format('%s is the first ever to finish %s!', [Who, Map]), CLR_TOP1);
  { the climb achievements (a map finished, the first finish, a record) }
  AfterProfileChange(Idx);
end;

function TZSEngine.ClimbAddRun(var Rec: TClimbRunRec): LongInt;
var
  Candidate: LongInt;
begin
  { Restoring or resetting the database can leave recordings from a previous run
    with the same number. Reserve an unused number before publishing the run. }
  Candidate := Max(1, DB.Climb.NextRunId);
  while FileExists(ClimbReplayFile(Candidate)) or FileExists(ClimbRunDemoFile(Candidate)) do
    Inc(Candidate);
  DB.Climb.NextRunId := Candidate;
  Result := DB.Climb.AddRun(Rec);
  ClimbSyncRunCounter;
end;

procedure TZSEngine.ClimbSyncRunCounter;
begin
  if DB.Server.ClimbNextRun <> DB.Climb.NextRunId then
  begin
    DB.Server.ClimbNextRun := DB.Climb.NextRunId;
    DB.TouchServer;
  end;
end;

function TZSEngine.ClimbReplayFile(RunId: LongInt): AnsiString;
begin
  Result := FClimbReplayDir + IntToStr(RunId) + '.zrep';
end;

function TZSEngine.ClimbRunDemoFile(RunId: LongInt): AnsiString;
begin
  Result := FClimbRunDemoDir + IntToStr(RunId) + '.sdm';
end;

{ LinkServerDemos: every run that names a demo of the server and has its replay (the replay's ticks are
  the server's: they find the run in the demo) but no demo of its own yet: cut in the background, once
  the server let the demo go (the demo of the map that runs is the server's until the map changes) }
procedure TZSEngine.ClimbQueueDemoCuts;
var
  k: LongInt;
  CR: PClimbRunRec;
  Dir: AnsiString;
  Have: TStringList;
  SR: TSearchRec;
begin
  if not Cfg.ClimbEnabled or not Cfg.ClimbDemos or FReadOnly then
    Exit;
  DemoCutterStart;
  Dir := IncludeTrailingPathDelimiter(ResolvePath(Cfg.ClimbDemoPath));
  { the demos of the runs cut already: one look at their folder, not a look at the disk per run }
  Have := TStringList.Create;
  try
    Have.Sorted := True;
    Have.Duplicates := dupIgnore;
    Have.CaseSensitive := False;
    if FindFirst(FClimbRunDemoDir + '*.sdm', faAnyFile and not faDirectory, SR) = 0 then
    try
      repeat
        Have.Add(SR.Name);
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
    for k := 0 to DB.Climb.RunPlaces - 1 do
    begin
      CR := DB.Climb.RunItems[k];
      if (CR = nil) or (CR^.RunId = 0) or (CR^.Demo = '') or not CR^.Replay then
        Continue;
      if Have.IndexOf(IntToStr(CR^.RunId) + '.sdm') >= 0 then
        Continue;
      DemoCutterAdd(CR^.RunId, Dir + CR^.Demo, ClimbReplayFile(CR^.RunId), ClimbRunDemoFile(CR^.RunId));
    end;
  finally
    Have.Free;
  end;
end;

{ while nothing is saved the run is still there after the restart, so its files stay }
procedure ClimbDeleteFile(E: TZSEngine; const Path: AnsiString);
var
  Job: TStoreJob;
begin
  if (E.IO = nil) or E.FReadOnly then
    Exit;
  Job := NewJob(sjDeleteFile);
  Job.Path := Path;
  E.IO.Enqueue(Job);
end;

{ a better run of the same player came: a run that waited needs no check any more. Its files stay, as those of every
  run: a rejection of the better one brings it back }
procedure TZSEngine.ClimbRetireRun(RunId: LongInt);
var
  CR: PClimbRunRec;
begin
  CR := DB.Climb.Run(RunId);
  if (CR = nil) or (CR^.Status <> CLIMB_PENDING) then
    Exit;
  { Explicit web policies review each qualifying finish, even after a later PB. }
  if (FReviewPolicy <> '') and (FReviewPolicy <> 'legacy') then Exit;
  CR^.Status := CLIMB_SUPERSEDED;
  DB.Climb.TouchRun(RunId);
end;

{ [Climb] ReplayKeepDays, after the start and once a day: the replays and the cut demos of older runs go. Those of a
  record of the map, of a run that waits or was rejected stay, and those a player (of a squad: every member) needs:
  his best, his approved time, his best of the season, and all of them while his best waits - a rejection takes him
  back to one of them }
procedure TZSEngine.ClimbReplaysTrim(Today: LongInt);
var
  k, i: LongInt;
  R: PClimbRunRec;
  Keep: Boolean;

  function Needs(Account: LongInt): Boolean;
  var
    Place: LongInt;
    T: PClimbTime;
  begin
    Place := DB.Climb.Find(Account, R^.Mode, R^.MapName);
    T := DB.Climb[Place];
    Result := (T <> nil) and ((T^.BestRun = R^.RunId) or (T^.ApprovedTicks = R^.Ticks) or
      (T^.Status = CLIMB_PENDING) or ((Place <= High(FSeasonBest)) and (FSeasonBest[Place] = R^.Ticks)));
  end;

begin
  if (Cfg.ClimbReplayKeepDays <= 0) or (FReplayDay = Today) or not ClimbOn or FReadOnly or (IO = nil) then
    Exit;
  FReplayDay := Today;
  { works FSeasonBest out }
  ClimbSeasonBoard;
  for k := 0 to DB.Climb.RunPlaces - 1 do
  begin
    R := DB.Climb.RunItems[k];
    if (R = nil) or not R^.Replay or (R^.Date > Now - Cfg.ClimbReplayKeepDays) or (R^.Flags and CRF_WR <> 0) or
       not (R^.Status in [CLIMB_APPROVED, CLIMB_SUPERSEDED]) then
      Continue;
    Keep := Needs(R^.AccountId);
    for i := 0 to High(R^.Squad) do
      Keep := Keep or Needs(R^.Squad[i].AccountId);
    if Keep then
      Continue;
    ClimbDeleteFile(Self, ClimbReplayFile(R^.RunId));
    ClimbDeleteFile(Self, ClimbRunDemoFile(R^.RunId));
    R^.Replay := False;
    DB.Climb.TouchRun(R^.RunId);
  end;
end;

const
  RUN_WAITS = 'waits for a check: it counts, marked ?, until then';

{ a line about a run to its runner, to every member of a squad, who is on the server; a run that was rejected or
  deleted: with the time that counts for the player now, and the reason below it }
procedure TZSEngine.ClimbTellRunners(CR: PClimbRunRec; const What: AnsiString; Color: LongInt;
  const Reason: AnsiString);
var
  S, Idx: LongInt;
  T: PClimbTime;
  Line: AnsiString;
begin
  for S := 1 to MAX_PLAYERS do
  begin
    Idx := Identity.StatsIndex(S);
    if not Live[S].Active or not DB.Valid(Idx) or not ClimbRunIncludes(CR^, DB.Profiles[Idx]^.ID) then
      Continue;
    Line := Format('Your run #%d on %s (%s) %s', [CR^.RunId, CR^.MapName, FormatClimbTicks(CR^.Ticks), What]);
    if CR^.Status = CLIMB_REJECTED then
    begin
      T := DB.Climb[DB.Climb.Find(DB.Profiles[Idx]^.ID, CR^.Mode, CR^.MapName)];
      if (T <> nil) and ClimbCounts(T^) then
        Line := Line + Format(' - your %s best is %s now', [ClimbModeTitle(CR^.Mode), FormatClimbTicks(T^.BestTicks)])
      else
        Line := Line + Format(' - you have no %s time there now', [ClimbModeTitle(CR^.Mode)]);
    end;
    Say(S, Line + '.', Color);
    if Reason <> '' then
      Say(S, 'Reason: ' + SanitizeText(Reason, 82), Color);
  end;
end;

{ CL_TAPE: the frames of a run. The replay is written; a jump between two ticks longer than
  MaxStepPixels, or a record without a replay, makes the run wait for a check after all }
procedure TZSEngine.ClimbOnTape(var E: TZSEvent);
var
  CR: PClimbRunRec;
  F: TTapeFrameArray;
  Skip: TTapeSkip;
  Info: TZrepInfo;
  Step: Single;
  Geo: TGeoMap;
  Job: TStoreJob;
  Ask: Boolean;
begin
  CR := DB.Climb.Run(E.I[1]);
  if CR = nil then
    Exit;
  F := RecordedFrames(E);
  Ask := False;
  if (Length(F) < 2) or (Int64(F[High(F)].Tick) - F[0].Tick + 1 < CR^.Ticks - TICKS_PER_SECOND div 2) then
  begin
    CR^.Flags := CR^.Flags or CRF_NO_REPLAY;
    Ask := (CR^.Flags and CRF_WR <> 0) or ((FReviewPolicy <> '') and (FReviewPolicy <> 'legacy'));
  end
  else
  begin
    Geo := nil;
    if Assigned(FGeo) and SameText(FGeo.Name, CR^.MapName) then Geo := FGeo;
    { the steps of its official teleports are no jumps }
    Skip := TeleSkip(F, CR^);
    Step := TapeMaxStep(F, Geo, Skip);
    { without checkpoints, its parts of the way from the tape }
    if Length(CR^.Splits) = 0 then
      CR^.AutoSplits := TapeAutoSplits(F, CR^.Ticks);
    CR^.Flags := CR^.Flags or TapeRouteFlags(F, Geo, Skip);
    Ask := CR^.Flags and (CRF_EXPLOITED or CRF_EXTENDED) <> 0;
    CR^.MaxStep := Round(Step * 10);
    if (Cfg.ClimbMaxStep > 0) and (Step > Cfg.ClimbMaxStep) then
    begin
      CR^.Flags := CR^.Flags or CRF_TELEPORT;
      Ask := True;
    end;
    Info.RunId := CR^.RunId;
    Info.AccountId := CR^.AccountId;
    Info.Mode := CR^.Mode;
    Info.Ticks := CR^.Ticks;
    Info.StartTick := F[0].Tick;
    Info.Loads := CR^.Loads;
    Info.Saves := CR^.Saves;
    Info.Date := CR^.Date;
    Info.MapName := CR^.MapName;
    Info.PlayerName := CR^.PlayerName;
    if (IO <> nil) and not FReadOnly then
    begin
      Job := NewJob(sjWriteFile);
      Job.Path := ClimbReplayFile(CR^.RunId);
      Job.Data := ZrepEncode(Info, F);
      Job.Sync := True;
      { the IO thread answers this run (tag -RunId): a write that fails takes the replay back
        (ClimbReplayNotWritten) - the run is not published with a replay nobody can play }
      Job.Tag := -CR^.RunId;
      IO.Enqueue(Job);
      CR^.Replay := True;
    end;
  end;
  { the tape found something (a teleport, a record without a replay): the run waits, and the admins hear
    it - also when it waited already for another reason }
  if Ask and (CR^.DecidedBy = '') and (CR^.Status in [CLIMB_APPROVED, CLIMB_PENDING]) then
  begin
    if CR^.Status = CLIMB_APPROVED then
    begin
      CR^.Status := CLIMB_PENDING;
      ClimbRebuildRunTimes(CR);
      DB.TouchServer;
      ClimbTellRunners(CR, RUN_WAITS, CLR_HINT);
    end;
    NotifyAdmins(Format('[ZitroStats] climb: run #%d of %s on %s (%s) waits for a check: %s - /climb_pending',
      [CR^.RunId, CR^.PlayerName, CR^.MapName, FormatClimbTicks(CR^.Ticks), ClimbFlagsText(CR^.Flags)]), CLR_WARN);
  end;
  DB.Climb.TouchRun(CR^.RunId);
  if CR^.Flags and CRF_NO_REPLAY = 0 then
    ClimbRaceOnTape(CR^, F);
end;

{ the IO thread could not write the replay of run RunId (Why: the file and the reason). The run has no
  replay after all: CRF_NO_REPLAY, the website hears it with the next copy of the run, and a record (or every
  run of an explicit review policy) waits for a check, as a run whose tape never came does. }
procedure TZSEngine.ClimbReplayNotWritten(RunId: LongInt; const Why: AnsiString);
var
  CR: PClimbRunRec;
  Waits: Boolean;
begin
  WriteServer('[ZitroStats] storage: ' + Why);
  CR := DB.Climb.Run(RunId);
  if (CR = nil) or not CR^.Replay then
    Exit;
  CR^.Replay := False;
  CR^.Flags := CR^.Flags or CRF_NO_REPLAY;
  Waits := False;
  if (CR^.DecidedBy = '') and (CR^.Status in [CLIMB_APPROVED, CLIMB_PENDING]) and
     ((CR^.Flags and CRF_WR <> 0) or ((FReviewPolicy <> '') and (FReviewPolicy <> 'legacy'))) then
  begin
    Waits := True;
    if CR^.Status = CLIMB_APPROVED then
    begin
      CR^.Status := CLIMB_PENDING;
      ClimbRebuildRunTimes(CR);
      DB.TouchServer;
      ClimbTellRunners(CR, RUN_WAITS, CLR_HINT);
    end;
  end;
  if Waits then
    NotifyAdmins(Format('[ZitroStats] climb: the replay of run #%d of %s on %s (%s) could not be written; the ' +
      'run waits for a check - /climb_pending', [CR^.RunId, CR^.PlayerName, CR^.MapName,
      FormatClimbTicks(CR^.Ticks)]), CLR_BAD)
  else
    NotifyAdmins(Format('[ZitroStats] climb: the replay of run #%d of %s on %s (%s) could not be written.',
      [CR^.RunId, CR^.PlayerName, CR^.MapName, FormatClimbTicks(CR^.Ticks)]), CLR_BAD);
  DB.Climb.TouchRun(RunId);
end;

{ Moderation is infrequent. Read this map/mode's run list once, including season-only
  finishes that came after the original PB. Keep provisional and verified times separate. }
procedure TZSEngine.ClimbRebuildRunTimes(CR: PClimbRunRec);
var
  Runs, Times: TIntArray;
  Index, Member, PrevTicks: LongInt;
  PrevDate: Double;
  T: PClimbTime;

  function Earlier(A, B: PClimbRunRec): Boolean;
  begin
    if B = nil then Exit(True);
    if A^.Ticks <> B^.Ticks then Exit(A^.Ticks < B^.Ticks);
    if A^.Status <> B^.Status then Exit(A^.Status < B^.Status);
    Result := (A^.Date < B^.Date) or ((A^.Date = B^.Date) and (A^.RunId < B^.RunId));
  end;

  procedure Rebuild(Account, PrevTicks: LongInt; PrevDate: Double);
  var
    k, i, LegacyTicks: LongInt;
    LegacyDate: Double;
    T: PClimbTime;
    R, Best, Verified: PClimbRunRec;
  begin
    k := DB.Climb.Find(Account, CR^.Mode, CR^.MapName);
    if k < 0 then Exit;
    T := DB.Climb[k];
    { Old databases can have a verified time without a historical run. }
    LegacyTicks := T^.ApprovedTicks;
    LegacyDate := T^.ApprovedDate;
    if (LegacyTicks = CR^.Ticks) and (CR^.Status <> CLIMB_APPROVED) and ClimbRunIncludes(CR^, Account) then
    begin
      LegacyTicks := PrevTicks;
      LegacyDate := PrevDate;
    end;
    Best := nil;
    Verified := nil;
    for i := 0 to High(Runs) do
    begin
      R := DB.Climb.Run(Runs[i]);
      if (R = nil) or (R^.Ticks <= 0) or not ClimbRunIncludes(R^, Account) then Continue;
      if R^.Ticks = LegacyTicks then LegacyTicks := 0;
      if not (R^.Status in [CLIMB_PENDING, CLIMB_APPROVED, CLIMB_SUPERSEDED]) then Continue;
      if Earlier(R, Best) then Best := R;
      if (R^.Status = CLIMB_APPROVED) and Earlier(R, Verified) then Verified := R;
    end;
    T^.ApprovedTicks := LegacyTicks;
    if LegacyTicks > 0 then T^.ApprovedDate := LegacyDate else T^.ApprovedDate := 0;
    if (Verified <> nil) and ((LegacyTicks = 0) or (Verified^.Ticks < LegacyTicks)) then
    begin
      T^.ApprovedTicks := Verified^.Ticks;
      T^.ApprovedDate := Verified^.Date;
    end;
    T^.BestRun := 0;
    T^.BestTicks := T^.ApprovedTicks;
    T^.BestDate := T^.ApprovedDate;
    T^.Splits := nil;
    T^.Status := CLIMB_APPROVED;
    if (Best <> nil) and ((LegacyTicks = 0) or (Best^.Ticks < LegacyTicks)) then
    begin
      if Best^.Status = CLIMB_SUPERSEDED then
      begin
        Best^.Status := CLIMB_PENDING;
        Best^.Flags := Best^.Flags or CRF_REVIEW;
        DB.Climb.TouchRun(Best^.RunId);
        DB.TouchServer;
        Audit(Format('climb: run #%d of %s on %s returned to review as the surviving personal best',
          [Best^.RunId, Best^.PlayerName, Best^.MapName]));
      end;
      T^.BestRun := Best^.RunId;
      T^.BestTicks := Best^.Ticks;
      T^.BestDate := Best^.Date;
      T^.Splits := Copy(Best^.Splits);
      T^.Status := Best^.Status;
    end;
    DB.Climb.Touch(k, True);
  end;

begin
  Runs := DB.Climb.RunsOfMap(CR^.MapName, CR^.Mode);
  if CR^.Mode = CLIMB_COOP then
  begin
    { The restored squad can include a partner who was absent from the deleted run. }
    Times := DB.Climb.OfMap(CR^.MapName);
    for Index := 0 to High(Times) do
    begin
      T := DB.Climb[Times[Index]];
      if (T = nil) or (T^.Mode <> CLIMB_COOP) then Continue;
      PrevTicks := 0;
      PrevDate := 0;
      for Member := 0 to High(CR^.Squad) do
        if CR^.Squad[Member].AccountId = T^.AccountId then
        begin
          PrevTicks := CR^.Squad[Member].PrevTicks;
          PrevDate := CR^.Squad[Member].PrevDate;
          Break;
        end;
      Rebuild(T^.AccountId, PrevTicks, PrevDate);
    end;
  end
  else Rebuild(CR^.AccountId, CR^.PrevTicks, CR^.PrevDate);
end;

procedure TZSEngine.ClimbRecoverSuperseded;
var
  I, M: LongInt;
  R: PClimbRunRec;
  NeedsRepair: Boolean;

  function BeatsStoredBest(Account: LongInt): Boolean;
  var T: PClimbTime;
  begin
    T := DB.Climb[DB.Climb.Find(Account, R^.Mode, R^.MapName)];
    Result := (T <> nil) and ((T^.BestTicks = 0) or (R^.Ticks < T^.BestTicks));
  end;

begin
  for I := 0 to DB.Climb.RunPlaces - 1 do
  begin
    R := DB.Climb.RunItems[I];
    if (R = nil) or (R^.RunId <= 0) or (R^.Status <> CLIMB_SUPERSEDED) or (R^.Ticks <= 0) then Continue;
    NeedsRepair := BeatsStoredBest(R^.AccountId);
    for M := 0 to High(R^.Squad) do
      if not NeedsRepair then NeedsRepair := BeatsStoredBest(R^.Squad[M].AccountId);
    if NeedsRepair then ClimbRebuildRunTimes(R);
  end;
end;

function TZSEngine.ClimbReturnToReview(RunId: LongInt; const By: AnsiString; out Msg: AnsiString): Boolean;
var
  R: PClimbRunRec;
begin
  R := DB.Climb.Run(RunId);
  Result := (R <> nil) and (R^.Status = CLIMB_APPROVED) and (R^.DecidedBy = '');
  if not Result then
  begin
    Msg := Format('Run #%d is not an automatically approved run.', [RunId]);
    Exit;
  end;
  R^.Status := CLIMB_PENDING;
  R^.Flags := R^.Flags or CRF_REVIEW;
  DB.Climb.TouchRun(RunId);
  ClimbRebuildRunTimes(R);
  DB.TouchServer;
  ClimbRescoreMap(R^.MapName);
  ClimbRaceRefresh;
  ClimbTellRunners(R, RUN_WAITS, CLR_HINT);
  Msg := Format('Run #%d | %s | %s | %s returned to review', [RunId, R^.PlayerName, R^.MapName, FormatClimbTicks(R^.Ticks)]);
  Audit('climb: '+Msg+' by '+By);
end;

{ an admin decides a run: approved, its time counts without a mark; rejected, the player goes back to
  his approved best (a coop run: every member of the squad) }
procedure TZSEngine.ClimbRunAchievements(CR: PClimbRunRec);
var
  k, Idx: LongInt;
begin
  if CR = nil then
    Exit;
  Idx := DB.IndexOfId(CR^.AccountId);
  if DB.Valid(Idx) then
    AfterProfileChange(Idx);
  for k := 0 to High(CR^.Squad) do
    if (CR^.Squad[k].AccountId > 0) and (CR^.Squad[k].AccountId <> CR^.AccountId) then
    begin
      Idx := DB.IndexOfId(CR^.Squad[k].AccountId);
      if DB.Valid(Idx) then
        AfterProfileChange(Idx);
    end;
end;

procedure TZSEngine.ClimbTakeBack(Account, Ach: LongInt; const Why: AnsiString);
var
  Idx: LongInt;
begin
  Idx := DB.IndexOfId(Account);
  if RecheckClimbAch(DB, Idx, Ach) then
    Audit(Format('climb: %s taken back from %s (account #%d): %s', [AchievementName(Ach), DB.Profiles[Idx]^.ActiveName,
      Account, Why]));
end;

{ a run that no longer counts (rejected or deleted) takes Record Breaker back from its runner and every member
  of its squad whose other approved runs hold no record }
procedure TZSEngine.ClimbRecheckRecords(CR: PClimbRunRec);
const
  WHY = 'no approved record left';
var
  k: LongInt;
begin
  if CR = nil then
    Exit;
  ClimbTakeBack(CR^.AccountId, ACH_RECORD_BREAKER, WHY);
  for k := 0 to High(CR^.Squad) do
    if (CR^.Squad[k].AccountId > 0) and (CR^.Squad[k].AccountId <> CR^.AccountId) then
      ClimbTakeBack(CR^.Squad[k].AccountId, ACH_RECORD_BREAKER, WHY);
end;

{ the account has a time that counts in PURE or COOP, the modes that make a first finish }
function TZSEngine.ClimbHasTime(Account: LongInt; const MapName: AnsiString): Boolean;

  function Counts(Mode: LongInt): Boolean;
  var
    T: PClimbTime;
  begin
    T := DB.Climb[DB.Climb.Find(Account, Mode, MapName)];
    Result := (T <> nil) and ClimbCounts(T^);
  end;

begin
  Result := Counts(CLIMB_PURE) or Counts(CLIMB_COOP);
end;

procedure TZSEngine.ClimbSetFirst(M: LongInt; CR: PClimbRunRec);
begin
  DB.Maps[M].ClimbFirstId := 0;
  DB.Maps[M].ClimbFirstTime := 0;
  if CR <> nil then
  begin
    DB.Maps[M].ClimbFirstId := CR^.AccountId;
    DB.Maps[M].ClimbFirstTime := CR^.Date;
  end;
  ClimbMapChanged(M);
end;

{ The runner of a rejected (or deleted) run stays the first of the map as long as another time of the account counts
  there - it may be an old time without a run -, else the oldest run that counts takes its place. A run approved
  again takes the place back from a later one. }
procedure TZSEngine.ClimbRecheckFirst(CR: PClimbRunRec);
var
  M, Old: LongInt;
  First: PClimbRunRec;
begin
  M := DB.FindMap(CR^.MapName, False);
  if M < 0 then
    Exit;
  Old := DB.Maps[M].ClimbFirstId;
  First := DB.Climb.FirstRun(CR^.MapName);
  if CR^.Status = CLIMB_REJECTED then
  begin
    if (CR^.AccountId <> Old) or ClimbHasTime(Old, CR^.MapName) then
      Exit;
  end
  else if (First <> CR) or ((Old <> 0) and (CR^.Date >= DB.Maps[M].ClimbFirstTime)) then
    Exit;
  ClimbSetFirst(M, First);
  if First = nil then
    Audit(Format('climb: nobody is the first on %s any more', [CR^.MapName]))
  else
    Audit(Format('climb: the first finish of %s is now run #%d of %s', [CR^.MapName, First^.RunId, First^.PlayerName]));
  ClimbTakeBack(Old, ACH_PIONEER, 'no first finish left');
  AfterProfileChange(DB.IndexOfId(DB.Maps[M].ClimbFirstId));
end;

{ the maps whose first finish names an account that is gone (deleted, perhaps on another server of a shared
  database); a map without a run that counts keeps the number, nothing says who came after it }
procedure TZSEngine.ClimbRepairFirsts;
var
  M: LongInt;
  First: PClimbRunRec;
begin
  for M := 0 to DB.MapCount - 1 do
  begin
    if (DB.Maps[M].ClimbFirstId <= 0) or DB.Valid(DB.IndexOfId(DB.Maps[M].ClimbFirstId)) or
       ClimbHasTime(DB.Maps[M].ClimbFirstId, DB.Maps[M].MapName) then
      Continue;
    First := DB.Climb.FirstRun(DB.Maps[M].MapName);
    if First <> nil then
      ClimbSetFirst(M, First);
  end;
end;

function TZSEngine.ClimbDecide(RunId: LongInt; Approve: Boolean; const By, Reason: AnsiString; out Msg: AnsiString;
  Deleting: Boolean): Boolean;
var
  CR: PClimbRunRec;
  NewLeader: PClimbRunRec;
  ReviewMsg: AnsiString;
  Board: TIntArray;
  RemovedLeader, WR: Boolean;
begin
  Result := False;
  CR := DB.Climb.Run(RunId);
  if CR = nil then
  begin
    Msg := Format('There is no run #%d.', [RunId]);
    Exit;
  end;
  if Approve and (CR^.Status = CLIMB_APPROVED) then
  begin
    Msg := Format('Run #%d is approved already.', [RunId]);
    Exit;
  end;
  if not Approve and (CR^.Status = CLIMB_REJECTED) then
  begin
    Msg := Format('Run #%d is rejected already.', [RunId]);
    Exit;
  end;
  RemovedLeader := False;
  if not Approve and ((FReviewPolicy = '') or (FReviewPolicy = 'legacy')) and (Cfg.ClimbReview = 1) then
  begin
    Board := DB.Climb.Board(CR^.MapName, CR^.Mode);
    RemovedLeader := (Length(Board) > 0) and (DB.Climb[Board[0]]^.BestRun = RunId);
  end;
  CR^.DecidedBy := By;
  CR^.DecidedDate := Now;
  CR^.Reason := Reason;
  if Approve then
    CR^.Status := CLIMB_APPROVED
  else
    CR^.Status := CLIMB_REJECTED;
  ClimbRebuildRunTimes(CR);
  if RemovedLeader then
  begin
    Board := DB.Climb.Board(CR^.MapName, CR^.Mode);
    if Length(Board) > 0 then
    begin
      NewLeader := DB.Climb.Run(DB.Climb[Board[0]]^.BestRun);
      if (NewLeader <> nil) and (NewLeader^.Status = CLIMB_APPROVED) and (NewLeader^.DecidedBy = '') then
        if ClimbReturnToReview(NewLeader^.RunId, 'record promotion', ReviewMsg) then NotifyAdmins(ReviewMsg, CLR_WARN);
    end;
  end;
  if Approve then
  begin
    Msg := Format('Approved #%d | %s | %s | %s | %s', [RunId,ClimbModeTitle(CR^.Mode),FormatClimbTicks(CR^.Ticks),CR^.PlayerName,CR^.MapName]);
    Board := DB.Climb.Board(CR^.MapName, CR^.Mode);
    WR := (Length(Board)>0) and (DB.Climb[Board[0]]^.BestRun=RunId);
    if WR then Msg:=Msg+' | WR';
    if WR and (Cfg.ClimbAnnounce>=1) then Broadcast(Msg,CLR_TOP1)
    else if Cfg.ClimbAnnounce>=2 then Broadcast(Msg,CLR_GOOD)
    else ClimbTellRunners(CR, 'was approved', CLR_GOOD);
  end
  else
  begin
    Msg := Format('Rejected #%d | %s | %s | %s | %s', [RunId,ClimbModeTitle(CR^.Mode),FormatClimbTicks(CR^.Ticks),CR^.PlayerName,CR^.MapName]);
    if not Deleting then
      ClimbTellRunners(CR, 'was rejected', CLR_WARN, Reason);
  end;
  DB.TouchServer; { the published season board also changes after moderation }
  DB.Climb.TouchRun(RunId);
  ClimbRescoreMap(CR^.MapName);
  ClimbRaceRefresh;
  ClimbRecheckFirst(CR);
  { an approved record is the Record Breaker achievement of the runner (of every member of a squad) }
  if Approve then
    ClimbRunAchievements(CR)
  else
    ClimbRecheckRecords(CR);
  if Reason <> '' then
    Audit(Format('climb: %s by %s (%s)', [Msg, By, Reason]))
  else
    Audit(Format('climb: %s by %s', [Msg, By]));
  Result := True;
end;

function TZSEngine.ClimbDeleteRun(RunId: LongInt; const By: AnsiString; out Msg: AnsiString): Boolean;
var
  CR: PClimbRunRec;
  Text: AnsiString;
begin
  Result := False;
  CR := DB.Climb.Run(RunId);
  if CR = nil then
  begin
    Msg := Format('There is no run #%d.', [RunId]);
    Exit;
  end;
  { a time of the run that counts goes back as a rejection would take it }
  if CR^.Status <> CLIMB_REJECTED then
    ClimbDecide(RunId, False, By, 'deleted', Text, True)
  else
  begin
    { rejected before, perhaps by an older version that left the achievement and the first finish }
    ClimbRecheckRecords(CR);
    ClimbRecheckFirst(CR);
  end;
  ClimbTellRunners(CR, 'was deleted by an admin', CLR_WARN);
  if CR^.Replay then
    ClimbDeleteFile(Self, ClimbReplayFile(RunId));
  ClimbDeleteFile(Self, ClimbRunDemoFile(RunId));
  Msg := Format('Run #%d of %s on %s is deleted.', [RunId, CR^.PlayerName, CR^.MapName]);
  Text := CR^.MapName;
  DB.Climb.ForgetRunTime(RunId);
  DB.Climb.RemoveRun(RunId);
  ClimbRescoreMap(Text);
  ClimbRaceRefresh;
  Audit(Format('climb: %s by %s', [Msg, By]));
  Result := True;
end;

{ a capture: the end of a timed run (main.pas has sent the capper back to the start already in
  OnFlagScore, with RespawnOnCapture: CF_CAP_RESPAWN) }
procedure TZSEngine.ClimbOnFlag(S, Kind, FlagTeam, Tick: LongInt; X, Y: Single);
var
  Ticks, Mode: LongInt;
  Timed: Boolean;
  Again: AnsiString;
begin
  if not ClimbOn or not Live[S].Human then
    Exit;
  { a capture of a player: its demo stays (DeleteDemosWithoutRuns), with a run or without one }
  if Kind = FLAG_SCORE then
    DemoCapsNote(True);
  ClimbGhostFlag(Kind, FlagTeam, Tick, X, Y);
  { a coop map: the chain of the flag makes the run of the team }
  if ClimbCoopMap then
  begin
    ClimbCoopFlag(S, Kind, FlagTeam, Tick, X, Y);
    if Kind = FLAG_SCORE then
    begin
      { the capture of the squad ends the capper's run as a finish: its attempt counts }
      ClimbTryAttempt(S, Tick, X, Y, True, True);
      FClimb[S].Running := False;
      if FClimb[S].SaveCount > 0 then
        ClimbClearSaves(S);
      RefreshHud(S, True);
    end;
    Exit;
  end;
  if Kind <> FLAG_SCORE then
    Exit;
  if Cfg.ClimbRespawnOnCap then
    Again := ''
  else
    Again := ' Press R to start again.';
  Timed := False;
  Mode := FClimb[S].Chosen;
  if FClimb[S].Running and (FClimb[S].MapSerial = FMapSerial) and (FClimb[S].NextCp < FClimbZoneN) then
  begin
    Mode := FClimb[S].Mode;
    ClimbTryAttempt(S, Tick, X, Y, True, False);
    FClimb[S].Running := False;
    Say(S, Format('Captured, but not timed: checkpoint %d of %d was missed (the checkpoints go in their order).',
      [FClimb[S].NextCp + 1, FClimbZoneN]), CLR_WARN);
  end
  else if FClimb[S].Running and (FClimb[S].MapSerial = FMapSerial) then
  begin
    Mode := FClimb[S].Mode;
    { a finish is always an attempt, AttemptsPerMinute or not }
    ClimbTryAttempt(S, Tick, X, Y, True, True);
    FClimb[S].Running := False;
    Ticks := Max(1, Tick - FClimb[S].StartTick);
    FClimb[S].LastTicks := Ticks;
    Timed := True;
    ClimbFinish(S, Ticks, Tick);
    if FClimb[S].Paused then
      Say(S, 'The game was paused during your run: the pause is not in the time.', CLR_HINT);
  end
  else if not FBrMem then
    Say(S, 'Captured, but runs are not timed here: the server cannot read the players'' movement.', CLR_WARN)
  else
    Say(S, 'Captured, but your run was not timed (it did not start after your last spawn).' + Again, CLR_WARN);
  { the saves belonged to the run }
  if FClimb[S].SaveCount > 0 then
  begin
    ClimbClearSaves(S);
    if Cfg.ClimbRespawnOnCap then
      Say(S, 'Your saves are gone with the run.', CLR_HINT)
    else
      Say(S, 'Your saves are gone with the run: R starts over.', CLR_HINT);
  end;
  if (Mode = CLIMB_PURE) and Timed then
    ClimbScheduleAdvance(S);
  RefreshHud(S, True);
end;

{ once a second (EvTick): the seconds climbed, and the map change a finish asked for }
procedure TZSEngine.ClimbSecond(Paused: Boolean);
var
  S, Idx, M, n: LongInt;
begin
  if not ClimbOn then
    Exit;
  { the demo of this map, once the server writes it: in the list of the demos seen (DeleteDemosWithoutRuns) }
  if Cfg.ClimbDemos and (FDemoFile = '') and (Now - FDemoMapTime > 2 / 86400) then
    DemoCapsNote(False);
  if FClimbTierMap <> '' then
  begin
    ClimbAutoTierCheck(FClimbTierMap);
    FClimbTierMap := '';
  end;
  if Paused then
    Exit;
  { the change of map planned after a PURE finish: not during a pause (its time moves on with the pause, ShiftTicks) }
  if (FClimbAdvanceTick > 0) and (GameTick >= FClimbAdvanceTick) then
    ClimbAdvanceNow;
  ClimbWelcomeSecond;
  ClimbReplaySecond;
  ClimbGhostSecond;
  { a run that went on AttemptMinSeconds is an attempt (or is, once the player has a token again) }
  for S := 1 to MAX_PLAYERS do
    if FClimb[S].Running and not FClimb[S].Counted and Live[S].Active then
      ClimbTryAttempt(S, GameTick, 0, 0, False, False);
  M := Match.MapIndex;
  if M >= DB.MapCount then
    M := -1;
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and (Live[S].Team >= TEAM_ALPHA) and (Live[S].Team <= TEAM_DELTA) then
    begin
      Inc(n);
      Idx := Identity.StatsIndex(S);
      if DB.Valid(Idx) then
      begin
        Inc(DB.Profiles[Idx]^.ClimbSeconds);
        DB.Touch(Idx);
      end;
    end;
  { the reading begins with the first player: a climb server without it times nobody }
  if (n > 0) and not FBrMem and (FClimbBlind < 10) then
  begin
    Inc(FClimbBlind);
    if FClimbBlind = 10 then
      NotifyAdmins('[ZitroStats] climb: runs are not timed here. They need [Bridges] MemoryReads = 1 (/zs_perf tells ' +
        'more).', CLR_BAD);
  end;
  if (M >= 0) and (n > 0) then
  begin
    Inc(DB.Maps[M].ClimbSeconds, n);
    DB.Maps[M].LastPlayedTime := Now;
    DB.TouchMap(M);
  end;
end;

{ the tick of now, for what the engine says itself (!coop): GameTick moves on with the events of the
  game thread, and between them the clock says how far the game is (a pause stands still). The HUD
  never uses it: the game thread counts the running time from the server's own tick (zs_climb_show). }
function TZSEngine.ClimbEstTick: LongInt;
begin
  if FPausedSince <> 0 then
    Exit(FPausedSince);
  Result := GameTick + LongInt(Min(Max(MonoMs - FTickMs, 0) * TICKS_PER_SECOND div 1000, 10 * TICKS_PER_SECOND));
end;

{ the board of the map that runs, kept while nothing changes }
function TZSEngine.ClimbCurrentBoard(Mode: LongInt): TIntArray;
begin
  Mode := EnsureRange(Mode, 0, CLIMB_MODES - 1);
  if (FClimbBoardVers[Mode] <> DB.Climb.Version + 1) or not SameText(FClimbBoardMaps[Mode], Match.MapName) then
  begin
    FClimbBoards[Mode] := DB.Climb.Board(Match.MapName, Mode);
    FClimbBoardVers[Mode] := DB.Climb.Version + 1;
    FClimbBoardMaps[Mode] := Match.MapName;
  end;
  Result := FClimbBoards[Mode];
end;

{$I zs_engine_climb_ranking.inc}

{ ---------------- the checkpoints (/climb_cp) ---------------- }

{ the checkpoints of the map that runs, from its record; the game thread gets them too }
procedure TZSEngine.ClimbLoadZones;
var
  Parts, Nums: TStringArray;
  k, M: LongInt;
  NewRoute: LongWord;

  function Transition(OldRoute: LongWord): LongWord;
  begin
    Result := Crc32Str('edit/' + IntToHex(OldRoute, 8) + '/' + IntToHex(NewRoute, 8));
  end;

begin
  FClimbZoneN := 0;
  NewRoute := 0;
  FCheckpointZones := '';
  M := Match.MapIndex;
  if ClimbOn and (M >= 0) and (M < DB.MapCount) and (DB.Maps[M].ClimbZones <> '') then
  begin
    FCheckpointZones := DB.Maps[M].ClimbZones;
    NewRoute := Crc32Str(FCheckpointZones);
    Parts := FCheckpointZones.Split([';']);
    for k := 0 to High(Parts) do
    begin
      Nums := Parts[k].Split([',']);
      if (Length(Nums) <> 3) or (FClimbZoneN >= CLIMB_CP_MAX) then
        Continue;
      FClimbZoneX[FClimbZoneN] := StrToIntDef(Nums[0], 0);
      FClimbZoneY[FClimbZoneN] := StrToIntDef(Nums[1], 0);
      FClimbZoneR[FClimbZoneN] := Max(8, StrToIntDef(Nums[2], 48));
      Inc(FClimbZoneN);
    end;
  end;
  if NewRoute <> FCheckpointRoute then
  begin
    for k := 1 to MAX_PLAYERS do
      if FClimb[k].Running then FClimb[k].CheckpointRoute := Transition(FClimb[k].CheckpointRoute);
    for k := TEAM_ALPHA to TEAM_DELTA do
      if FCoop[k].Active then FCoop[k].Route := Transition(FCoop[k].Route);
    FCheckpointRoute := NewRoute;
  end;
  ClimbLiveSetZones(FClimbZoneX, FClimbZoneY, FClimbZoneR, FClimbZoneN);
end;

function TZSEngine.ClimbZoneCount: LongInt;
begin
  Result := FClimbZoneN;
end;

function TZSEngine.ClimbZoneText(k: LongInt): AnsiString;
begin
  if (k >= 0) and (k < FClimbZoneN) then
    Result := Format('%d: x %d, y %d, radius %d', [k + 1, FClimbZoneX[k], FClimbZoneY[k], FClimbZoneR[k]])
  else
    Result := '';
end;

{ /climb_cp add [radius] (where the admin stands), del <n>, clear: the checkpoints of the map that runs. What del and
  clear take away is in audit.log: "x,y,radius" each }
function TZSEngine.ClimbZoneEdit(Slot: LongInt; const What: AnsiString; Arg: LongInt; out Msg: AnsiString): Boolean;
var
  M, k: LongInt;
  Text: AnsiString;
begin
  Result := False;
  M := Match.MapIndex;
  if (M < 0) or (M >= DB.MapCount) then
  begin
    Msg := 'No map runs.';
    Exit;
  end;
  if What = 'add' then
  begin
    if not SlotValid(Slot) or not Live[Slot].Alive then
    begin
      Msg := 'Stand where the checkpoint goes (alive, in the game) and type it again.';
      Exit;
    end;
    if FClimbZoneN >= CLIMB_CP_MAX then
    begin
      Msg := Format('A map has %d checkpoints at most.', [CLIMB_CP_MAX]);
      Exit;
    end;
    if Arg <= 0 then
      Arg := Cfg.ClimbCpRadius;
    FClimbZoneX[FClimbZoneN] := Round(Live[Slot].X);
    FClimbZoneY[FClimbZoneN] := Round(Live[Slot].Y);
    FClimbZoneR[FClimbZoneN] := EnsureRange(Arg, 8, 2000);
    Inc(FClimbZoneN);
    Msg := Format('Checkpoint %d of %s - %s', [FClimbZoneN, DB.Maps[M].MapName, ClimbZoneText(FClimbZoneN - 1)]);
  end
  else if What = 'del' then
  begin
    if (Arg < 1) or (Arg > FClimbZoneN) then
    begin
      Msg := Format('The map has checkpoints 1-%d.', [FClimbZoneN]);
      Exit;
    end;
    Audit(Format('climb: the checkpoints of %s were %s', [DB.Maps[M].MapName, DB.Maps[M].ClimbZones]));
    for k := Arg - 1 to FClimbZoneN - 2 do
    begin
      FClimbZoneX[k] := FClimbZoneX[k + 1];
      FClimbZoneY[k] := FClimbZoneY[k + 1];
      FClimbZoneR[k] := FClimbZoneR[k + 1];
    end;
    Dec(FClimbZoneN);
    Msg := Format('Checkpoint %d of %s is gone.', [Arg, DB.Maps[M].MapName]);
  end
  else
  begin
    if FClimbZoneN > 0 then
      Audit(Format('climb: the checkpoints of %s were %s', [DB.Maps[M].MapName, DB.Maps[M].ClimbZones]));
    FClimbZoneN := 0;
    Msg := Format('%s has no checkpoints now.', [DB.Maps[M].MapName]);
  end;
  Text := '';
  for k := 0 to FClimbZoneN - 1 do
  begin
    if Text <> '' then
      Text := Text + ';';
    Text := Text + Format('%d,%d,%d', [FClimbZoneX[k], FClimbZoneY[k], FClimbZoneR[k]]);
  end;
  DB.Maps[M].ClimbZones := Text;
  DB.TouchMap(M);
  ClimbLoadZones;
  Result := True;
end;

{ CL_ZONE: a checkpoint passed in its order - the split, with the player's best and the record }
procedure TZSEngine.ClimbOnZone(S, Zone, Tick: LongInt);
var
  Idx, k, T, Vs, Tint: LongInt;
  Line, Note, Route: AnsiString;
  R: PClimbTime;
  ComparedRun: PClimbRunRec;
  Board: TIntArray;
  HasVs: Boolean;
begin
  if not FClimb[S].Running or (Zone <> FClimb[S].NextCp) or (Zone >= FClimbZoneN) or (Zone >= CLIMB_CP_MAX) then
    Exit;
  T := Max(0, Tick - FClimb[S].StartTick);
  FClimb[S].Splits[Zone] := T;
  Inc(FClimb[S].NextCp);
  Line := Format('Checkpoint %d/%d: %s', [Zone + 1, FClimbZoneN, FormatClimbTicks(T)]);
  Note := Format('CP %d/%d', [Zone + 1, FClimbZoneN]);
  Route := ClimbSplitRoute(FClimb[S].CheckpointRoute);
  { the note and the colour of the clock compare with the best of the player, else with the record }
  HasVs := False;
  Vs := 0;
  Idx := Identity.ProfileIndex(S);
  if DB.Valid(Idx) then
  begin
    k := DB.Climb.Find(DB.Profiles[Idx]^.ID, FClimb[S].Mode, Match.MapName);
    R := DB.Climb[k];
    ComparedRun := nil;
    if R <> nil then ComparedRun := DB.Climb.Run(R^.BestRun);
    if (ComparedRun <> nil) and (Route <> 'mixed') and (ComparedRun^.RouteId = Route) and (Zone < Length(ComparedRun^.Splits)) then
    begin
      Line := Line + ' | PB ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      Note := Note + '  PB ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      HasVs := True;
      Vs := T - ComparedRun^.Splits[Zone];
    end;
  end;
  Board := ClimbCurrentBoard(FClimb[S].Mode);
  if Length(Board) > 0 then
  begin
    R := DB.Climb[Board[0]];
    ComparedRun := DB.Climb.Run(R^.BestRun);
    if (ComparedRun <> nil) and (Route <> 'mixed') and (ComparedRun^.RouteId = Route) and (Zone < Length(ComparedRun^.Splits)) then
    begin
      Line := Line + ' | WR ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      Note := Note + '  WR ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      if not HasVs then
      begin
        HasVs := True;
        Vs := T - ComparedRun^.Splits[Zone];
      end;
    end;
  end;
  Say(S, Line, CLR_HINT);
  Tint := 0;
  if HasVs and (Vs <= 0) then
    Tint := Cfg.ClimbTintAhead
  else if HasVs then
    Tint := Cfg.ClimbTintBehind;
  if Tint <> 0 then
    ClimbNote(S, Note, Tint, True)
  else
    ClimbNote(S, Note + '  ' + FormatClimbTicks(T), CLR_HINT, True);
  if Cfg.ClimbHudSplit then
    ShowSetTimerTint(S, Tint);
end;

{$I zs_engine_climb_playback.inc}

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
  { 7.8.1: a run whose demo was just written goes to the SQL mirror again, with the demo (the run went at its
    finish, before the cut, and only the hourly whole pass took the demo then) }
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
  else if ClimbMode(S) = CLIMB_PURE then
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
      Mode := ClimbMode(S);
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

{ the line as text (the tests, /zs_hud): what the game thread shows now, give or take the time }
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

{$I zs_engine_climb_web.inc}

{$I zs_engine_climb_coop.inc}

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
