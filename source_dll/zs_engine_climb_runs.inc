{ ---------------- the runs: the finish, the tape and the replay, the decisions ---------------- }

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
  ClimbSeasonRecount(R^.Date);
  DB.TouchServer;
  ClimbRescoreMap(R^.MapName);
  ClimbRaceRefresh;
  ClimbTellRunners(R, RUN_WAITS, CLR_HINT);
  Msg := Format('Run #%d | %s | %s | %s returned to review', [RunId, R^.PlayerName, R^.MapName, FormatClimbTicks(R^.Ticks)]);
  Audit('climb: '+Msg+' by '+By);
end;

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

{ an admin decides a run: approved, its time counts without a mark; rejected, the player goes back to
  his approved best (a coop run: every member of the squad) }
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
  ClimbSeasonRecount(CR^.Date);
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
