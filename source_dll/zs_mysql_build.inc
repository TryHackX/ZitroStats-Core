{ zs_mysql_build.inc - the engine side: the rows of a batch, and the requests of the website carried out
  (part of zs_mysql) }

function MirrorRecordDue(Full, Active: Boolean; LastPlayed, Since: TDateTime): Boolean;
begin
  Result := Full or (Since <= 0) or Active or (LastPlayed >= Since - 5 / 1440);
end;

{ what the mirror thread takes from the settings when it is made (the password only as a
  fingerprint) }
function MirrorKey(E: TZSEngine): AnsiString;
begin
  Result := Format('%s|%d|%s|%s|%s|%s|%d|%d|%d|%d%d%d%d%d%d', [E.Cfg.MySQLHost, E.Cfg.MySQLPort, E.Cfg.MySQLDatabase,
    E.Cfg.MySQLUser, MD5Print(MD5String(E.Cfg.MySQLPassword)), E.Cfg.MySQLServerPublicKey, E.Cfg.MySQLServerID,
    E.Cfg.SourceCodepage,
    E.Cfg.StartingPoints, Ord(E.Cfg.MySQLShareProfiles or E.Cfg.MySQLShareRankings), Ord(E.Cfg.MySQLShareMaps),
    Ord(E.Cfg.MySQLShareWeapons or E.Cfg.MySQLShareServer), Ord(E.Cfg.MatrixEnabled),
    Ord(E.Cfg.ClimbEnabled and E.Cfg.ClimbMySQL), Ord(E.Cfg.MySQLFullJson)]);
end;

function SquadJson(const Q: TCoopMembers): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  if Length(Q) = 0 then
    Exit;
  Result := '[';
  for k := 0 to High(Q) do
  begin
    if k > 0 then
      Result := Result + ', ';
    Result := Result + Format('{"id": %d, "name": %s, "share_permille": %d, "carried_px": %d, "height_px": %d, ' +
      '"held_ticks": %d, "passes": %d, "capped": %s}', [Q[k].AccountId, JsonStr(Q[k].Name), Q[k].Share, Q[k].Carried,
      Q[k].Height, Q[k].Holds, Q[k].Passes, BoolToStr(Q[k].Capped, 'true', 'false')]);
  end;
  Result := Result + ']';
end;

procedure TMirrorBuild.StartClimb(E: TZSEngine);
var
  Names: TStringArray;
  k: LongInt;
begin
  ClimbVersion := E.DB.Climb.KeyVersion;
  RunRevision := E.DB.Climb.RunRevision;
  ClimbNames := TStringList.Create;
  ClimbNames.CaseSensitive := False;
  Names := E.ClimbTakeDirty(Batch.Full);
  for k := 0 to High(Names) do
    ClimbNames.Add(Names[k]);
  ClimbNames.Sorted := True;
  SetLength(Batch.ClimbMaps, ClimbNames.Count);
  if (ClimbNames.Count > 0) or (RunRevision <> LastRunRevision) then
    RunLimit := E.DB.Climb.RunPlaces;
end;

procedure TMirrorBuild.StartClimbMap(E: TZSEngine);
var
  M: LongInt;
begin
  with Batch.ClimbMaps[NextClimbMap] do
  begin
    Name := ClimbNames[NextClimbMap];
    Kind := 'normal';
    E.TeleMapInfo(Name, TeleSet, TeleState);
    M := E.DB.FindMap(Name, False);
    Scores := Ord(E.ClimbMapScores(M));
    if M >= 0 then
    begin
      Name := E.DB.Maps[M].MapName;
      case E.DB.Maps[M].ClimbType of
        CLIMB_TYPE_NADE: Kind := 'nade';
        CLIMB_TYPE_COOP: Kind := 'coop';
        CLIMB_TYPE_BROKEN: Kind := 'broken';
      end;
      Tier := E.DB.Maps[M].ClimbTier;
      Ranked := E.DB.Maps[M].ClimbRanked;
      Runs := E.DB.Maps[M].ClimbAttempts;
      Finishes := E.DB.Maps[M].ClimbFinishes;
      Resets := E.DB.Maps[M].ClimbResets;
      Seconds := E.DB.Maps[M].ClimbSeconds;
      FirstId := E.DB.Maps[M].ClimbFirstId;
      FirstDate := E.DB.Maps[M].ClimbFirstTime;
      ReviewPercent := E.Cfg.ClimbReviewImprove;
      MinTicks := E.DB.Maps[M].ClimbMinTicks;
      Zones := E.DB.Maps[M].ClimbZones;
      FinishHistory := E.DB.Maps[M].ClimbFinishHistory;
    end;
    MapTimes := E.DB.Climb.OfMap(Name);
  end;
  Best[CLIMB_PURE] := Default(TClimbTime);
  Best[CLIMB_SAVE] := Default(TClimbTime);
  NextTime := 0;
  MapStarted := True;
end;

procedure TMirrorBuild.AddClimbTime(T: PClimbTime);
begin
  if T = nil then Exit;
  if (T^.Mode in [CLIMB_PURE, CLIMB_SAVE]) and ClimbCounts(T^) then
  begin
    if (Best[T^.Mode].AccountId = 0) or ClimbBetter(T^, Best[T^.Mode]) then
      Best[T^.Mode] := T^;
    if T^.Mode = CLIMB_PURE then Inc(Batch.ClimbMaps[NextClimbMap].PureN)
    else Inc(Batch.ClimbMaps[NextClimbMap].SaveN);
  end;
  if TimeRows = Length(Batch.ClimbTimes) then
    SetLength(Batch.ClimbTimes, TimeRows * 2 + 32);
  with Batch.ClimbTimes[TimeRows] do
  begin
    AccountId := T^.AccountId;
    Mode := T^.Mode;
    MapName := T^.MapName;
    BestTicks := T^.BestTicks;
    BestDate := T^.BestDate;
    Finishes := T^.Finishes;
    Attempts := T^.Attempts;
    LastDate := T^.LastDate;
    Status := T^.Status;
    ApprovedTicks := T^.ApprovedTicks;
    Rank := T^.Rank;
    Points := T^.Points;
    BestRun := T^.BestRun;
    Splits := SplitsText(T^.Splits);
  end;
  Inc(TimeRows);
end;

procedure TMirrorBuild.FinishClimbMap(E: TZSEngine);
var
  M, Tried: LongInt;
  Per: Double;
begin
  with Batch.ClimbMaps[NextClimbMap] do
  begin
    PureWr := Best[CLIMB_PURE].BestTicks;
    PureWrId := Best[CLIMB_PURE].AccountId;
    SaveWr := Best[CLIMB_SAVE].BestTicks;
    SaveWrId := Best[CLIMB_SAVE].AccountId;
    { the difficulty as the engine has it: no copy of its rules here }
    M := E.DB.FindMap(Name, False);
    if M >= 0 then
    begin
      TierSug := E.ClimbSuggestTier(M, Per, Tried);
      TierUsed := E.ClimbTierOf(M);
    end;
  end;
  MapTimes := nil;
  MapStarted := False;
  Inc(NextClimbMap);
end;

procedure TMirrorBuild.AddClimbRun(E: TZSEngine; CR: PClimbRunRec);
var
  k: LongInt;
begin
  if CR = nil then Exit;
  if (ClimbNames.IndexOf(CR^.MapName) < 0) and (Batch.Full or (CR^.ChangedAt <= LastRunRevision)) then Exit;
  if RunRows = Length(Batch.ClimbRuns) then
    SetLength(Batch.ClimbRuns, RunRows * 2 + 32);
  Batch.ClimbRuns[RunRows].RunId := CR^.RunId;
  Batch.ClimbRuns[RunRows].AccountId := CR^.AccountId;
  Batch.ClimbRuns[RunRows].Mode := CR^.Mode;
  Batch.ClimbRuns[RunRows].MapName := CR^.MapName;
  Batch.ClimbRuns[RunRows].PlayerName := CR^.PlayerName;
  Batch.ClimbRuns[RunRows].Ticks := CR^.Ticks;
  Batch.ClimbRuns[RunRows].Date := CR^.Date;
  Batch.ClimbRuns[RunRows].Status := CR^.Status;
  Batch.ClimbRuns[RunRows].Flags := CR^.Flags;
  Batch.ClimbRuns[RunRows].Loads := CR^.Loads;
  Batch.ClimbRuns[RunRows].Saves := CR^.Saves;
  Batch.ClimbRuns[RunRows].MaxStep := CR^.MaxStep;
  Batch.ClimbRuns[RunRows].PrevTicks := CR^.PrevTicks;
  Batch.ClimbRuns[RunRows].Splits := SplitsText(CR^.Splits);
  Batch.ClimbRuns[RunRows].RouteId := CR^.RouteId;
  Batch.ClimbRuns[RunRows].GameViews := CR^.GameViews;
  Batch.ClimbRuns[RunRows].Teles := CR^.Teles;
  Batch.ClimbRuns[RunRows].Pads := CR^.Pads;
  Batch.ClimbRuns[RunRows].TeleSet := CR^.TeleSet;
  Batch.ClimbRuns[RunRows].TeleEvents := CR^.TeleEvents;
  Batch.ClimbRuns[RunRows].PrevRun := CR^.PrevRun;
  Batch.ClimbRuns[RunRows].PrevBest := CR^.PrevBest;
  Batch.ClimbRuns[RunRows].PrevSplits := SplitsText(CR^.PrevSplits);
  Batch.ClimbRuns[RunRows].AutoSplits := SplitsText(CR^.AutoSplits);
  Batch.ClimbRuns[RunRows].RouteZones := CR^.RouteZones;
  Batch.ClimbRuns[RunRows].Replay := CR^.Replay;
  Batch.ClimbRuns[RunRows].Demo := CR^.Demo;
  Batch.ClimbRuns[RunRows].DemoAt := CR^.DemoAt;
  Batch.ClimbRuns[RunRows].DecidedBy := CR^.DecidedBy;
  Batch.ClimbRuns[RunRows].DecidedDate := CR^.DecidedDate;
  Batch.ClimbRuns[RunRows].Reason := CR^.Reason;
  Batch.ClimbRuns[RunRows].Squad := SquadJson(CR^.Squad);
  with Batch.ClimbRuns[RunRows] do
  begin
    WriteMembers := Batch.Full or (CR^.ChangedAt > LastRunRevision);
    if WriteMembers and (Mode = CLIMB_COOP) then
    begin
      SetLength(Members, Length(CR^.Squad));
      for k := 0 to High(Members) do
        Members[k] := CR^.Squad[k].AccountId;
    end;
  end;
  Inc(RunRows);
  if CR^.Replay and Batch.SendReplays then
  begin
    if ReplayRows >= Length(Batch.ClimbReplays) then
      SetLength(Batch.ClimbReplays, ReplayRows * 2 + 16);
    Batch.ClimbReplays[ReplayRows].RunId := CR^.RunId;
    Batch.ClimbReplays[ReplayRows].Path := E.ClimbReplayFile(CR^.RunId);
    Inc(ReplayRows);
  end;
  { its demo, once cut out of the server's }
  if (CR^.Demo <> '') and Batch.SendReplays then
  begin
    if DemoRows >= Length(Batch.ClimbDemos) then
      SetLength(Batch.ClimbDemos, DemoRows * 2 + 16);
    Batch.ClimbDemos[DemoRows].RunId := CR^.RunId;
    Batch.ClimbDemos[DemoRows].Path := E.ClimbRunDemoFile(CR^.RunId);
    Inc(DemoRows);
  end;
end;

function TMirrorBuild.CollectClimbItem(E: TZSEngine): Boolean;
begin
  Result := True;
  if ClimbNames = nil then StartClimb(E)
  else if NextClimbMap < ClimbNames.Count then
  begin
    if not MapStarted then StartClimbMap(E)
    else if NextTime < Length(MapTimes) then
    begin
      AddClimbTime(E.DB.Climb[MapTimes[NextTime]]);
      Inc(NextTime);
    end
    else FinishClimbMap(E);
  end
  else if NextRun < RunLimit then
  begin
    AddClimbRun(E, E.DB.Climb.RunItems[NextRun]);
    Inc(NextRun);
  end
  else Result := False;
end;

destructor TMirrorBuild.Destroy;
begin
  ClimbNames.Free;
  inherited Destroy;
end;

{ the answers of the engine that come after the first one ("done: ...", "failed: ...") go after it, in the same or a
  later pass }
procedure TakeLaterAnswers(E: TZSEngine);
var
  Later: TWebAnswers;
  W: TMirrorDecision;
  k: LongInt;
begin
  if E.TakeWebAnswers(Later) then
    for k := 0 to High(Later) do
    begin
      W := Default(TMirrorDecision);
      W.Id := Later[k].Id;
      W.Answer := Later[k].Answer;
      SetLength(Decided, Length(Decided) + 1);
      Decided[High(Decided)] := W;
    end;
end;

procedure ApplyRequests(E: TZSEngine); forward;

{ what the thread read for the engine; the requests of the website are applied at once, their answers go with the
  next pass }
procedure ApplyDecisions(E: TZSEngine);
var
  State: LongInt;
  Names: TStringArray;
  Sums, Counts: TIntArray;
  Lists: TWebMapLists;
  Staff: TStaffRows;
begin
  { the map votes of the website, read again by the thread }
  if (Mirror <> nil) and Mirror.TakeRatings(Names, Sums, Counts) then
    E.MapRatingsSet(Names, Sums, Counts);
  { the map lists of the website: built by the thread, only handed over here }
  if (Mirror <> nil) and Mirror.TakeLists(Lists, State) then
  begin
    E.WebLists := Lists;
    E.WebListsState := State;
    E.WebListsTime := Now;
  end;
  if (Mirror <> nil) and Mirror.TakeStaff(Staff) then
    E.StaffSet(Staff);
  { data/climb-teles.txt was lost: the set decisions again }
  if (Mirror <> nil) and E.TeleTakeRebuild then
    Mirror.AskTeleRows;
  if (Mirror <> nil) and Mirror.TakeTeleRows(Names) then
    E.TeleRebuild(Names);
  ApplyRequests(E);
end;

procedure ApplyRequests(E: TZSEngine);
var
  D: TMirrorDecisions;
  k: LongInt;
begin
  if (Mirror <> nil) and Mirror.TakeDecisions(D) then
    for k := 0 to High(D) do
    begin
      { a row taken is answered whatever happens (else it stays 'running' until the next start) }
      try
        if D[k].Table = 1 then
          D[k].Answer := E.WebSettingsRequest(D[k].Admin, D[k].Value, D[k].Payload, D[k].Changes)
        else
        begin
          { an operation of the website remembers its row: "done:"/"failed:" come later (WebAnswer) }
          E.WebDecisionId := D[k].Id;
          E.WebDecisionPayload := D[k].Payload;
          try
            D[k].Answer := E.ClimbWebDecision(D[k].RunId, D[k].Action, D[k].Admin, D[k].Reason, D[k].MapName,
              D[k].Value);
          finally
            E.WebDecisionId := 0;
            E.WebDecisionPayload := '';
          end;
        end;
      except
        on Ex: Exception do
        begin
          D[k].Answer := 'failed: ' + Ex.Message;
          E.WriteServer('[ZitroStats] a request of the website failed: ' + Ex.Message);
        end;
      end;
      D[k].Payload := '';
      SetLength(Decided, Length(Decided) + 1);
      Decided[High(Decided)] := D[k];
    end;
  { the maps that give points changed with them (Admin - Maps): every account counted again, once }
  E.ClimbRankedFlush;
  TakeLaterAnswers(E);
end;

constructor TMirrorBuild.Create(E: TZSEngine; AFull: Boolean; ASince: TDateTime);
var
  k, Slot: LongInt;
begin
  inherited Create;
  Since := ASince;
  Batch.Stamp := E.DB.NowValue;
  Batch.Full := AFull;
  Batch.FullJson := E.Cfg.MySQLFullJson;
  Batch.SharePlayers := E.Cfg.MySQLShareProfiles or E.Cfg.MySQLShareRankings;
  Batch.ShareMaps := E.Cfg.MySQLShareMaps;
  Batch.ShareServer := E.Cfg.MySQLShareWeapons or E.Cfg.MySQLShareServer;
  Batch.SendClimb := E.Cfg.ClimbEnabled and E.Cfg.ClimbMySQL;
  Batch.SendReplays := Batch.SendClimb and E.Cfg.ClimbReplaysSql;
  { every server reads the website's requests: a map statistics reset comes on any server; a
    decision of [Climb] there is answered by ClimbWebDecision (refused without [Climb] or ReviewSource) }
  Batch.ReadDecisions := True;
  Batch.ReadLists := E.Cfg.MapVoteEnabled and (E.Cfg.MapVoteCommands and MVC_LISTS <> 0);
  Batch.ListsEpoch := E.ConfigReloads;
  Batch.ReadStaff := E.Cfg.StaffFromWebsite;
  Batch.SendPM := E.Cfg.MatrixEnabled;
  KeyVersion := E.DB.KeyVersion;
  PMVersion := E.DB.PM.KeyVersion;
  ChangeNumber := E.DB.ChangeNumber;
  PMChangeNumber := E.DB.PM.ChangeNumber;
  if Batch.SendPM then
    PMLimit := E.DB.PM.Places;
  SetLength(Batch.Maps, E.DB.MapCount);
  SetLength(Online, E.DB.ProfileCount);
  for Slot := 1 to MAX_PLAYERS do
  begin
    k := E.Identity.ProfileIndex(Slot);
    if (k >= 0) and (k < Length(Online)) then
      Online[k] := True;
  end;
  { Freeze the order once so a player cannot take two places while we build successive slices. }
  SetLength(Ranks, E.DB.ProfileCount);
  for k := 1 to E.DB.Ranks[RANK_POINTS].Count do
    Ranks[E.DB.Ranks[RANK_POINTS].At(k)] := k;
  Batch.Accounts := E.DB.LiveProfiles;
end;

procedure TMirrorBuild.AddPlayer(E: TZSEngine; k: LongInt);
var
  P: PPlayerProfile;
  Due: Boolean;
begin
  if not E.DB.Valid(k) then
    Exit;
  P := E.DB.Profiles[k];
  if not IsRealSteam(P^.ActiveSteam) and (Length(P^.PassHash) = 64) and
     (Length(P^.PassSalt) = 32) and (P^.PassIter > 0) then
  begin
    if CredentialRows = Length(Batch.Credentials) then
      SetLength(Batch.Credentials, CredentialRows * 2 + 8);
    with Batch.Credentials[CredentialRows] do
    begin
      ProfileId := P^.ID;
      Salt := LowerCase(P^.PassSalt);
      Verifier := BytesToHex(DigestToStr(Sha256Str(LowerCase(P^.PassHash))));
      Iterations := P^.PassIter;
      if P^.RegisterTime > 0 then
        Registration := IntToHex(PQWord(@P^.RegisterTime)^, 16)
      else
        Registration := Salt;
      Email := '';
      if P^.EmailVerified and IsValidEmail(P^.Email) then
        Email := P^.Email;
    end;
    Inc(CredentialRows);
  end;
  if Batch.ShareServer then
    SumProfileCounters(Sum, P^);
  if Batch.FullJson then
    AddWeaponTotals(Weapons, P^);
  Due := (P^.ChangedAt > LastChangeNumber) or MirrorRecordDue(Batch.Full, Online[k], P^.LastPlayedTime, Since);
  if not Due and (k < Length(LastRanks)) and (Ranks[k] = LastRanks[k]) then
    Exit;
  if PlayerRows = Length(Batch.Players) then
    SetLength(Batch.Players, Min(Length(Ranks), 2 * PlayerRows + 32));
  Batch.Players[PlayerRows].ProfileId := P^.ID;
  Batch.Players[PlayerRows].Name := P^.ActiveName;
  Batch.Players[PlayerRows].SiteSteam := Trim(P^.ActiveSteam);
  if (Length(Batch.Players[PlayerRows].SiteSteam) > 40) or (Batch.Players[PlayerRows].SiteSteam = '0') or
     (Batch.Players[PlayerRows].SiteSteam = 'S0') then
    Batch.Players[PlayerRows].SiteSteam := '';
  Batch.Players[PlayerRows].Points := P^.Points;
  Batch.Players[PlayerRows].RankPos := Ranks[k];
  Batch.Players[PlayerRows].Rating := PerformanceRating(P^, E.Match.GameStyle, E.Match.Survival, E.Match.FriendlyFire, E.Cfg.RatingMode);
  Batch.Players[PlayerRows].Kills := P^.Kills;
  Batch.Players[PlayerRows].Deaths := P^.Deaths;
  Batch.Players[PlayerRows].Assists := P^.Assist;
  Batch.Players[PlayerRows].Headshots := P^.ShotsHitsHead;
  Batch.Players[PlayerRows].Shots := Max(P^.Shots, P^.ShotsHits);
  Batch.Players[PlayerRows].Hits := P^.ShotsHits;
  Batch.Players[PlayerRows].Wins := P^.Wins;
  Batch.Players[PlayerRows].Loses := P^.Loses;
  Batch.Players[PlayerRows].Caps := P^.FlagsScore;
  Batch.Players[PlayerRows].PlaySeconds := P^.TimePlayed;
  Batch.Players[PlayerRows].LastSeen := P^.LastPlayedTime;
  if Batch.FullJson then
    Batch.Players[PlayerRows].Json := PlayerJson(E, k, Ranks[k]);
  { the record of an account (by SteamID, or by computer without Steam), for the other servers
    of this database (SharedProfiles, SharedRankings): MirrorRecordDue. Websites read this table,
    so the record goes without its login data (password, e-mail, HWID, IP, trusted computers):
    the other servers add up only its statistics. }
  if Batch.SharePlayers then
  begin
    Batch.Players[PlayerRows].SteamId := SharedIdentityOf(E.DB, k);
    if (Batch.Players[PlayerRows].SteamId <> '') and Due then
      Batch.Players[PlayerRows].Shared := EncodeStringBase64(EncodeSharedProfile(P^));
  end;
  Inc(PlayerRows);
end;

procedure TMirrorBuild.AddMap(E: TZSEngine; k: LongInt);
var
  Due: Boolean;
begin
  Due := (E.DB.Maps[k].ChangedAt > LastChangeNumber) or
    MirrorRecordDue(Batch.Full, k = E.Match.MapIndex, E.DB.Maps[k].LastPlayedTime, Since);
  Batch.Maps[k].MapId := E.DB.Maps[k].ID;
  Batch.Maps[k].Name := E.DB.Maps[k].MapName;
  Batch.Maps[k].Plays := E.DB.Maps[k].ActiveMapPlays;
  Batch.Maps[k].Kills := E.DB.Maps[k].Kills;
  Batch.Maps[k].Caps := E.DB.Maps[k].FlagsScore;
  Batch.Maps[k].PlaySeconds := E.DB.Maps[k].ActiveTimePlays;
  Batch.Maps[k].LastPlayed := E.DB.Maps[k].LastPlayedTime;
  { FullJson: the whole record of the maps played since the last pass (the running one always), of every
    map in a whole pass }
  if Batch.FullJson and Due then
    Batch.Maps[k].Json := MapJson(E, k);
  { SharedMaps: the whole map (MirrorRecordDue; the running map always) }
  if Batch.ShareMaps and Due then
    Batch.Maps[k].Shared := EncodeStringBase64(EncodeMap(E.DB.Maps[k]));
end;

procedure TMirrorBuild.AddPlayerMap(PR: PPlayerMapStats);
begin
  if (PR = nil) or ((PR^.ChangedAt <= LastPMChangeNumber) and
    not MirrorRecordDue(Batch.Full, False, PR^.LastPlayed, Since)) then
    Exit;
  if PMRows = Length(Batch.PlayerMaps) then
    SetLength(Batch.PlayerMaps, Min(PMLimit, 2 * PMRows + 64));
  Batch.PlayerMaps[PMRows].AccountId := PR^.AccountId;
  Batch.PlayerMaps[PMRows].MapName := PR^.MapName;
  Batch.PlayerMaps[PMRows].Matches := PR^.Matches;
  Batch.PlayerMaps[PMRows].Wins := PR^.Wins;
  Batch.PlayerMaps[PMRows].Losses := PR^.Losses;
  Batch.PlayerMaps[PMRows].Draws := PR^.Draws;
  Batch.PlayerMaps[PMRows].RoundsWon := PR^.RoundsWon;
  Batch.PlayerMaps[PMRows].RoundsLost := PR^.RoundsLost;
  Batch.PlayerMaps[PMRows].Kills := PR^.Kills;
  Batch.PlayerMaps[PMRows].Deaths := PR^.Deaths;
  Batch.PlayerMaps[PMRows].Assists := PR^.Assists;
  Batch.PlayerMaps[PMRows].Selfkills := PR^.Selfkills;
  Batch.PlayerMaps[PMRows].Teamkills := PR^.Teamkills;
  Batch.PlayerMaps[PMRows].Points := PR^.Points;
  Batch.PlayerMaps[PMRows].Caps := PR^.Caps;
  Batch.PlayerMaps[PMRows].Shots := PR^.Shots;
  Batch.PlayerMaps[PMRows].Hits := PR^.Hits;
  Batch.PlayerMaps[PMRows].Headshots := PR^.HitsHead;
  Batch.PlayerMaps[PMRows].DamageDealt := PR^.DamageDealt;
  Batch.PlayerMaps[PMRows].DamageReceived := PR^.DamageReceived;
  Batch.PlayerMaps[PMRows].PlaySeconds := PR^.TimePlayed;
  Batch.PlayerMaps[PMRows].FirstPlayed := PR^.FirstPlayed;
  Batch.PlayerMaps[PMRows].LastPlayed := PR^.LastPlayed;
  Inc(PMRows);
end;

function TMirrorBuild.CollectSlice(E: TZSEngine): Boolean;
var
  Deadline: Int64;
begin
  Deadline := MicroNow + MIRROR_SLICE_US;
  repeat
    if NextPlayer < Length(Ranks) then
    begin
      AddPlayer(E, NextPlayer);
      Inc(NextPlayer);
    end
    else if NextMap < Length(Batch.Maps) then
    begin
      AddMap(E, NextMap);
      Inc(NextMap);
    end
    else if NextPM < PMLimit then
    begin
      AddPlayerMap(E.DB.PM.Items[NextPM]);
      Inc(NextPM);
    end
    else if not Batch.SendClimb or not CollectClimbItem(E) then
      Exit(True);
  until MicroNow >= Deadline;
  Result := False;
end;

procedure TMirrorBuild.Finish(E: TZSEngine);
var
  G: TMirrorGeo;
begin
  SetLength(Batch.Players, PlayerRows);
  SetLength(Batch.Credentials, CredentialRows);
  SetLength(Batch.PlayerMaps, PMRows);
  if Batch.ShareServer then
  begin
    Batch.ServerBlob := EncodeStringBase64(EncodeServer(E.DB.Server));
    Batch.SumBlob := EncodeStringBase64(EncodeProfile(Sum));
  end;
  if Batch.FullJson then
    Batch.ServerJson := ServerJson(E, Weapons);
  Batch.PeakOnline := E.DB.Server.PeakOnlineCount;
  Batch.TotalMatches := E.DB.Server.TotalMatches;
  if Batch.SendClimb then
  begin
    Batch.ClimbReviewMode := E.ClimbReviewPolicy;
    Batch.ClimbProtectionTicks := E.ClimbProtectionTicks;
    Batch.ClimbReviewWeb := E.Cfg.ClimbReviewSource <> 0;
    SetLength(Batch.ClimbTimes, TimeRows);
    SetLength(Batch.ClimbRuns, RunRows);
    SetLength(Batch.ClimbReplays, ReplayRows);
    SetLength(Batch.ClimbDemos, DemoRows);
    if Batch.Full and E.Cfg.ClimbJsonExport then
      Batch.ClimbGeoDir := ExtractFilePath(ResolvePath(E.Cfg.ClimbJsonPath)) + 'climb' + PathDelim + 'maps' + PathDelim;
    if E.ClimbGeoTake(Batch.Full, G.Name, G.Hash, G.Json) then
    begin
      SetLength(Batch.ClimbGeo, 1);
      Batch.ClimbGeo[0] := G;
    end;
    Batch.ClimbGone := E.ClimbTakeGoneRuns;
  end;
  Batch.LiveJson := E.PublicLiveJson;
  Batch.LiveSampleMs := MonoMs;
  Batch.LiveTTL := Min(120, 2 * Max(5, E.Cfg.MySQLMirrorSeconds) + 5);
  Batch.Decided := Decided;
  Batch.BackupsJson := E.BackupsJson;
  Batch.SettingsJson := E.SettingsJsonNow;
  Batch.FightOn := E.FightLogActive;
  Batch.FightOps := FlOpsOn(E.Cfg);
  Batch.FightKeepDays := FlKeepDays(E.Cfg);
  Batch.FightMaxMB := E.Cfg.FightLogMaxSizeMB;
  Mirror.Submit(Batch);
  Decided := nil;
  LastRanks := Ranks;
  LastKeyVersion := KeyVersion;
  LastPMKeyVersion := PMVersion;
  if Batch.SendClimb and (ClimbNames <> nil) then LastClimbKeyVersion := ClimbVersion;
  LastChangeNumber := ChangeNumber;
  LastPMChangeNumber := PMChangeNumber;
  if Batch.SendClimb then LastRunRevision := RunRevision;
end;
