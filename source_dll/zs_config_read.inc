{ zs_config_read.inc - the sections of settings.ini, one procedure each, and the checks after the last line
  (part of zs_config, inside LoadConfigFile: Section, Key and Val are the line that is read, C takes the value,
  D holds the defaults) }

  procedure ReadGeneral;
  begin
    if Key = 'datapath' then C.DataPath := Val
    else if Key = 'logpath' then C.LogPath := Val
    else if Key = 'shortvisitdays' then C.ShortVisitDays := IntVal(D.ShortVisitDays, 0, 365)
    else if Key = 'sourcecodepage' then C.SourceCodepage := CodepageVal
    else Unknown;
  end;

  procedure ReadDatabase;
  begin
    if Key = 'snapshotfile' then C.SnapshotFile := Val
    else if Key = 'journalfile' then C.JournalFile := Val
    else if Key = 'backuppath' then C.BackupPath := Val
    else if (Key = 'legacyaccountsfile') or (Key = 'legacyaccountsdb') then C.LegacyAccountsDb := Val
    else if (Key = 'legacymapsfile') or (Key = 'legacymapsdb') then C.LegacyMapsDb := Val
    else if (Key = 'accountsfile') or (Key = 'legacyaccountsbin') then C.LegacyAccountsBin := Val
    else if (Key = 'mapsfile') or (Key = 'legacymapsbin') then C.LegacyMapsBin := Val
    else if Key = 'legacyserverrecords' then C.LegacyServerRecords := Val
    else if Key = 'journalflushseconds' then C.JournalFlushSeconds := IntVal(D.JournalFlushSeconds, 1, 60)
    else if Key = 'compactintervalminutes' then C.CompactIntervalMinutes := IntVal(D.CompactIntervalMinutes, 10, 10080)
    else if Key = 'compactjournalmb' then C.CompactJournalMB := IntVal(D.CompactJournalMB, 1, 1024)
    else if Key = 'autobackupdays' then C.AutoBackupDays := IntVal(D.AutoBackupDays, 0, 365)
    else if Key = 'backupkeep' then C.BackupKeep := LimitVal(1, 1000, zlBackupKeep)
    else if Key = 'backupdays' then C.BackupDays := LimitVal(0, 3650, zlBackupDays)
    else if Key = 'restoreondamage' then C.RestoreOnDamage := BoolVal(C.RestoreOnDamage)
    else if Key = 'type' then
    begin
      { the switch of 4.x: file or mysql }
      CutComment;
      if (LowerCase(Val) = 'mysql') and not C.MySQLEngineGiven then
        C.MySQLEngine := MYSQL_MIRROR
      else if (LowerCase(Val) <> 'mysql') and (LowerCase(Val) <> 'file') then
        Warn(Format('[%s] %s=%s is not file or mysql and is ignored', [Section, Key, Val]));
    end
    else if Key = 'saveintervalseconds' then { legacy key, journal replaces periodic saves }
    else Unknown;
  end;

  procedure ReadMySQL;
  var
    n: LongInt;
  begin
    if Key = 'enabled' then
    begin
      { the older switch: on is the mirror, unless Engine says otherwise }
      if not C.MySQLEngineGiven then
        if BoolVal(C.MySQLEngine = MYSQL_MIRROR) then C.MySQLEngine := MYSQL_MIRROR else C.MySQLEngine := MYSQL_LOCAL;
    end
    else if Key = 'engine' then
    begin
      CutComment;
      { beside a value that is none of them the older Enabled = 1 counts, else nothing is saved }
      if (LowerCase(Val) = 'mirror') then C.MySQLEngine := MYSQL_MIRROR
      else if LowerCase(Val) = 'mysql-primary' then C.MySQLEngine := MYSQL_PRIMARY
      else if (LowerCase(Val) = 'mysql') or (LowerCase(Val) = 'shared') then C.MySQLEngine := MYSQL_SHARED
      else if (LowerCase(Val) = 'local') or (LowerCase(Val) = 'bin') or (LowerCase(Val) = 'files') then
        C.MySQLEngine := MYSQL_LOCAL
      else
      begin
        EngineWrong := Format('[MySQL] Engine = %s is not local, mirror, mysql or mysql-primary', [Val]);
        Warn(EngineWrong);
        Exit;
      end;
      C.MySQLEngineGiven := True;
    end
    else if Key = 'syncseconds' then C.MySQLSyncSeconds := IntVal(D.MySQLSyncSeconds, 1, 60)
    else if Key = 'host' then C.MySQLHost := Val
    else if Key = 'port' then C.MySQLPort := IntVal(D.MySQLPort, 1, 65535)
    else if Key = 'database' then C.MySQLDatabase := Val
    else if Key = 'user' then C.MySQLUser := Val
    else if Key = 'password' then C.MySQLPassword := Val
    else if Key = 'serverpublickey' then C.MySQLServerPublicKey := Val
    else if Key = 'serverid' then
    begin
      CutComment;
      if TryStrToInt(Val, n) and (n >= 1) and (n <= 65535) then
      begin
        C.MySQLServerID := n;
        ServerWrong := '';
      end
      else
      begin
        ServerWrong := Format('[MySQL] ServerID = %s is not a number from 1 to 65535', [Val]);
        Warn(ServerWrong);
      end;
    end
    else if Key = 'mirrorintervalseconds' then C.MySQLMirrorSeconds := IntVal(D.MySQLMirrorSeconds, 5, 3600)
    else if Key = 'fulljson' then C.MySQLFullJson := BoolVal(C.MySQLFullJson)
    else if Key = 'websitetables' then C.MySQLWebsiteTables := BoolVal(C.MySQLWebsiteTables)
    else if Key = 'weblivechat' then C.WebLiveChat := BoolVal(C.WebLiveChat)
    else if Key = 'weblivechatlines' then C.WebLiveChatLines := IntVal(D.WebLiveChatLines, 1, 50)
    else if Key = 'webcommands' then C.WebCommands := IntVal(D.WebCommands, 0, 2)
    else if (Key = 'sharedprofiles') or (Key = 'sharedstats') then C.MySQLShareProfiles := BoolVal(C.MySQLShareProfiles)
    else if Key = 'sharedrankings' then C.MySQLShareRankings := BoolVal(C.MySQLShareRankings)
    else if Key = 'sharedmaps' then C.MySQLShareMaps := BoolVal(C.MySQLShareMaps)
    else if Key = 'sharedweapons' then C.MySQLShareWeapons := BoolVal(C.MySQLShareWeapons)
    else if Key = 'sharedserver' then C.MySQLShareServer := BoolVal(C.MySQLShareServer)
    else Unknown;
  end;

  procedure ReadColors;
  begin
    if Key = 'colorheader' then C.ColHeader := ColVal(D.ColHeader)
    else if Key = 'colorsubheader' then C.ColSubHeader := ColVal(D.ColSubHeader)
    else if Key = 'colorcombat' then C.ColCombat := ColVal(D.ColCombat)
    else if Key = 'colorshooting' then C.ColShooting := ColVal(D.ColShooting)
    else if Key = 'colorfeats' then C.ColFeats := ColVal(D.ColFeats)
    else if Key = 'colorobjective' then C.ColObjective := ColVal(D.ColObjective)
    else if Key = 'colorteamplay' then C.ColTeamplay := ColVal(D.ColTeamplay)
    else if Key = 'colormatches' then C.ColMatches := ColVal(D.ColMatches)
    else if Key = 'coloractivity' then C.ColActivity := ColVal(D.ColActivity)
    else if Key = 'colorhint' then C.ColHint := ColVal(D.ColHint)
    else if Key = 'colortop1' then C.ColTop1 := ColVal(D.ColTop1)
    else if Key = 'colortop2' then C.ColTop2 := ColVal(D.ColTop2)
    else if Key = 'colortop3' then C.ColTop3 := ColVal(D.ColTop3)
    else if Key = 'coloryou' then C.ColYou := ColVal(D.ColYou)
    else if Key = 'colorotherrow' then C.ColOtherRow := ColVal(D.ColOtherRow)
    else if Key = 'colorbad' then C.ColBad := ColVal(D.ColBad)
    else if Key = 'colorgood' then C.ColGood := ColVal(D.ColGood)
    else if Key = 'colorwarn' then C.ColWarn := ColVal(D.ColWarn)
    else if Key = 'colorrankline' then C.ColRankLine := ColVal(D.ColRankLine)
    else Unknown;
  end;

  procedure ReadDebug;
  begin
    if Key = 'raycastlog' then C.DebugRayCast := BoolVal(C.DebugRayCast)
    else Unknown;
  end;

  procedure ReadBridges;
  begin
    if Key = 'serverhook' then C.BridgeHook := BoolVal(C.BridgeHook)
    else if Key = 'memoryreads' then C.BridgeMemory := BoolVal(C.BridgeMemory)
    else if Key = 'mapgeometry' then C.BridgeGeometry := BoolVal(C.BridgeGeometry)
    else if Key = 'timerresolution' then C.BridgeTimer := BoolVal(C.BridgeTimer)
    else Unknown;
  end;

  procedure ReadClimb;
  var
    V: AnsiString;
  begin
    if Key = 'enabled' then C.ClimbEnabled := BoolVal(C.ClimbEnabled)
    else if Key = 'team' then C.ClimbTeam := IntVal(D.ClimbTeam, 0, 4)
    else if Key = 'resetmethod' then C.ClimbResetKill := OneOf('rejoin', ['rejoin', 'kill']) = 'kill'
    else if Key = 'fixedstart' then C.ClimbFixedStart := BoolVal(C.ClimbFixedStart)
    else if Key = 'scorelimit' then C.ClimbScoreLimit := IntVal(D.ClimbScoreLimit, -1, 255)
    else if Key = 'respawnticks' then C.ClimbRespawnTicks := IntVal(D.ClimbRespawnTicks, -1, 3600)
    else if Key = 'countcombatstats' then C.ClimbCountCombat := BoolVal(C.ClimbCountCombat)
    else if Key = 'advanceonpurecap' then C.ClimbAdvanceOnCap := BoolVal(C.ClimbAdvanceOnCap)
    else if Key = 'advancedelayseconds' then C.ClimbAdvanceDelay := IntVal(D.ClimbAdvanceDelay, 0, 120)
    else if Key = 'respawnoncapture' then C.ClimbRespawnOnCap := BoolVal(C.ClimbRespawnOnCap)
    else if Key = 'advanceminmapseconds' then C.ClimbAdvanceMinMap := IntVal(D.ClimbAdvanceMinMap, 0, 7200)
    else if Key = 'startradius' then C.ClimbStartRadius := IntVal(D.ClimbStartRadius, 0, 100000)
    else if Key = 'hudtimer' then
    begin
      V := OneOf('ms', ['ms', 'tenths', 'seconds']);
      if V = 'seconds' then C.ClimbHudDigits := 0
      else if V = 'tenths' then C.ClimbHudDigits := 1
      else C.ClimbHudDigits := 3;
    end
    else if Key = 'hudtimerticks' then C.ClimbHudTicks := IntVal(D.ClimbHudTicks, 1, 60)
    else if Key = 'trailspacing' then C.ClimbTrailSpacing := IntVal(D.ClimbTrailSpacing, 8, 400)
    else if Key = 'ghostsnappixels' then C.ClimbGhostSnap := IntVal(D.ClimbGhostSnap, 4, 400)
    else if Key = 'ghostflagguard' then C.ClimbGhostGuard := IntVal(D.ClimbGhostGuard, 20, 1000)
    else if Key = 'defaultmode' then
    begin
      if OneOf('pure', ['pure', 'save']) = 'save' then
        C.ClimbDefaultMode := 1
      else
        C.ClimbDefaultMode := 0;
    end
    else if Key = 'saveslots' then C.ClimbSaveSlots := IntVal(D.ClimbSaveSlots, 1, 50)
    else if Key = 'savemingroundticks' then C.ClimbSaveGround := IntVal(D.ClimbSaveGround, 0, 120)
    else if Key = 'savemaxspeed' then C.ClimbSaveSpeed := FltVal(D.ClimbSaveSpeed, 0, 50)
    else if Key = 'savekey' then C.ClimbSaveKey := OneOf(D.ClimbSaveKey, ['none', 'throw', 'changeweapon', 'flagthrow'])
    else if Key = 'fullrestartholdticks' then C.ClimbHoldTicks := IntVal(D.ClimbHoldTicks, 15, 600)
    else if Key = 'review' then
    begin
      V := OneOf('wr', ['off', 'wr', 'top3', 'all']);
      if V = 'off' then C.ClimbReview := 0
      else if V = 'top3' then C.ClimbReview := 2
      else if V = 'all' then C.ClimbReview := 3
      else C.ClimbReview := 1;
    end
    else if Key = 'reviewimprovepercent' then C.ClimbReviewImprove := IntVal(D.ClimbReviewImprove, 0, 90)
    else if Key = 'maxsteppixels' then C.ClimbMaxStep := IntVal(D.ClimbMaxStep, 0, 10000)
    else if Key = 'boostgrenadekits' then C.ClimbBoostGrenadeKits := BoolVal(C.ClimbBoostGrenadeKits)
    else if Key = 'recordreplays' then C.ClimbRecordReplays := BoolVal(C.ClimbRecordReplays)
    else if Key = 'replaypath' then C.ClimbReplayPath := Val
    else if Key = 'replaykeepdays' then C.ClimbReplayKeepDays := LimitVal(0, 3650, zlReplayKeep)
    else if Key = 'replaymaxminutes' then C.ClimbReplayMinutes := IntVal(D.ClimbReplayMinutes, 1, 180)
    else if Key = 'jsonexport' then C.ClimbJsonExport := BoolVal(C.ClimbJsonExport)
    else if Key = 'weblivemotion' then C.ClimbWebMotion := BoolVal(C.ClimbWebMotion)
    else if Key = 'jsonpath' then C.ClimbJsonPath := Val
    else if Key = 'jsontop' then C.ClimbJsonTop := IntVal(D.ClimbJsonTop, 1, 1000)
    else if Key = 'tierbase' then
    begin
      CutComment;
      if not NumberList(Val, C.ClimbTierBase, 0, 100000) then
        Warn('[climb] TierBase=' + Val + ': six whole numbers are needed, the default is used');
    end
    else if Key = 'timeexponent' then C.ClimbTimeExp := FltVal(D.ClimbTimeExp, 0.1, 10)
    else if Key = 'rankbonus' then
    begin
      CutComment;
      if not NumberList(Val, C.ClimbRankBonus, 0, 1000) then
        Warn('[climb] RankBonus=' + Val + ': four whole numbers are needed, the default is used');
    end
    else if Key = 'rankbonusminfinishers' then C.ClimbBonusMin := IntVal(D.ClimbBonusMin, 1, 1000)
    else if Key = 'savepointspercent' then C.ClimbSavePct := IntVal(D.ClimbSavePct, 0, 100)
    else if Key = 'autotier' then C.ClimbAutoTier := BoolVal(C.ClimbAutoTier)
    else if Key = 'rankedmaps' then
    begin
      CutComment;
      if SameText(Val, 'marked') then
        C.ClimbRankedMarked := True
      else if SameText(Val, 'all') then
        C.ClimbRankedMarked := False
      else
        Warn('[climb] RankedMaps=' + Val + ': all or marked, all is used');
    end
    else if Key = 'attemptminseconds' then C.ClimbAttemptMinSeconds := IntVal(D.ClimbAttemptMinSeconds, 0, 30)
    else if Key = 'attemptmindistance' then C.ClimbAttemptMinDistance := IntVal(D.ClimbAttemptMinDistance, 0, 2000)
    else if Key = 'attemptsperminute' then C.ClimbAttemptsPerMinute := IntVal(D.ClimbAttemptsPerMinute, 0, 60)
    else if Key = 'checkpointradius' then C.ClimbCpRadius := IntVal(D.ClimbCpRadius, 8, 2000)
    else if Key = 'racerefreshticks' then C.ClimbRaceTicks := IntVal(D.ClimbRaceTicks, 2, 60)
    else if Key = 'trailpoints' then C.ClimbTrailPoints := IntVal(D.ClimbTrailPoints, 4, 60)
    else if Key = 'trailseconds' then C.ClimbTrailSeconds := IntVal(D.ClimbTrailSeconds, 10, 600)
    else if Key = 'worldtextlayer' then C.ClimbWtLayer := IntVal(D.ClimbWtLayer, 1, 200)
    else if Key = 'tele' then C.ClimbTele := BoolVal(C.ClimbTele)
    else if Key = 'telekey' then C.ClimbTeleKey := OneOf(D.ClimbTeleKey, ['throw', 'changeweapon', 'flagthrow'])
    else if Key = 'telewindowticks' then C.ClimbTeleWindow := IntVal(D.ClimbTeleWindow, 5, 120)
    else if Key = 'teleretryticks' then C.ClimbTeleRetryTicks := IntVal(D.ClimbTeleRetryTicks, 2, 40)
    else if Key = 'teleretries' then C.ClimbTeleRetries := IntVal(D.ClimbTeleRetries, 0, 2)
    else if Key = 'teleconfirmticks' then C.ClimbTeleConfirm := IntVal(D.ClimbTeleConfirm, 1, 20)
    else if Key = 'teletolerance' then C.ClimbTeleTolerance := IntVal(D.ClimbTeleTolerance, 4, 64)
    else if Key = 'teletextlayer' then C.ClimbTeleTextLayer := IntVal(D.ClimbTeleTextLayer, 1, 254)
    else if Key = 'teletextlayers' then C.ClimbTeleTextLayers := IntVal(D.ClimbTeleTextLayers, 2, 156)
    else if Key = 'telecmdseconds' then C.ClimbTeleCmdSeconds := IntVal(D.ClimbTeleCmdSeconds, 0, 60)
    else if Key = 'replaybots' then C.ClimbReplayBots := IntVal(D.ClimbReplayBots, 0, 2)
    else if Key = 'replayidleseconds' then C.ClimbReplayIdleSeconds := IntVal(D.ClimbReplayIdleSeconds, 10, 86400)
    else if Key = 'ghost' then C.ClimbGhost := BoolVal(C.ClimbGhost)
    else if Key = 'mysqltables' then C.ClimbMySQL := BoolVal(C.ClimbMySQL)
    else if Key = 'replaystomysql' then C.ClimbReplaysSql := BoolVal(C.ClimbReplaysSql)
    else if Key = 'reviewsource' then
    begin
      CutComment;
      V := LowerCase(Val);
      if V = 'web' then C.ClimbReviewSource := 1
      else if V = 'both' then C.ClimbReviewSource := 2
      else
      begin
        C.ClimbReviewSource := 0;
        if V <> 'game' then
          Warn('[climb] ReviewSource=' + Val + ': game, web or both - game is used');
      end;
    end
    else if Key = 'linkserverdemos' then C.ClimbDemos := BoolVal(C.ClimbDemos)
    else if Key = 'demopath' then C.ClimbDemoPath := Val
    else if Key = 'demokeepdays' then C.ClimbDemoKeepDays := LimitVal(0, 3650, zlDemoKeep)
    else if Key = 'rundemopath' then C.ClimbRunDemoPath := Val
    else if Key = 'deletedemoswithoutruns' then C.ClimbDemoDropUnused := BoolVal(C.ClimbDemoDropUnused)
    else if Key = 'announcefinishes' then
    begin
      V := OneOf('all', ['all', 'records', 'none']);
      if V = 'all' then C.ClimbAnnounce := 2
      else if V = 'records' then C.ClimbAnnounce := 1
      else C.ClimbAnnounce := 0;
    end
    else if Key = 'topcommand' then C.ClimbTopCommand := OneOf('map', ['map', 'points']) = 'map'
    else if Key = 'hudlayout' then C.ClimbHudSplit := OneOf('split', ['split', 'line']) = 'split'
    else if Key = 'timerlayer' then C.ClimbTimerLayer := IntVal(D.ClimbTimerLayer, 0, 254)
    else if Key = 'timerx' then C.ClimbTimerX := IntVal(D.ClimbTimerX, 0, 4000)
    else if Key = 'timery' then C.ClimbTimerY := IntVal(D.ClimbTimerY, 0, 4000)
    else if Key = 'timerscale' then C.ClimbTimerScale := FltVal(D.ClimbTimerScale, 0.005, 1)
    else if Key = 'timercolor' then C.ClimbTimerColor := ColVal(D.ClimbTimerColor)
    else if Key = 'timerahead' then C.ClimbTintAhead := ColVal(D.ClimbTintAhead)
    else if Key = 'timerbehind' then C.ClimbTintBehind := ColVal(D.ClimbTintBehind)
    else if Key = 'notes' then C.ClimbNotes := BoolVal(C.ClimbNotes)
    else if Key = 'notelayer' then C.ClimbNoteLayer := IntVal(D.ClimbNoteLayer, 0, 253)
    else if Key = 'notey' then C.ClimbNoteY := IntVal(D.ClimbNoteY, 0, 480)
    else if Key = 'notescale' then C.ClimbNoteScale := FltVal(D.ClimbNoteScale, 0.01, 1)
    else if Key = 'noteseconds' then C.ClimbNoteSeconds := IntVal(D.ClimbNoteSeconds, 1, 30)
    else if Key = 'spawnhint' then C.ClimbSpawnHint := BoolVal(C.ClimbSpawnHint)
    else if Key = 'racescale' then C.ClimbRaceScale := FltVal(D.ClimbRaceScale, 0.02, 1)
    else if Key = 'racecolorwr' then C.ClimbRaceColorWR := ColVal(D.ClimbRaceColorWR)
    else if Key = 'racecolorpb' then C.ClimbRaceColorPB := ColVal(D.ClimbRaceColorPB)
    else if Key = 'trailcolorwr' then C.ClimbTrailColorWR := ColVal(D.ClimbTrailColorWR)
    else if Key = 'trailcolorpb' then C.ClimbTrailColorPB := ColVal(D.ClimbTrailColorPB)
    else Unknown;
  end;

  procedure ReadMmr;
  begin
    if Key = 'start' then C.MmrStart := FltVal(D.MmrStart, 100, 10000)
    else if Key = 'step' then C.MmrK := FltVal(D.MmrK, 1, 200)
    else if Key = 'placementmatches' then C.MmrPlacementGames := IntVal(D.MmrPlacementGames, 0, 100)
    else Unknown;
  end;

  procedure ReadBalance;
  begin
    if Key = 'enabled' then C.BalanceEnabled := BoolVal(C.BalanceEnabled)
    else if Key = 'method' then C.BalanceMethod := OneOf(D.BalanceMethod, ['blend', 'global', 'map'])
    else if Key = 'skill' then C.BalanceSkill := OneOf(D.BalanceSkill, ['mmr', 'glicko2', 'openskill', 'points'])
    else if Key = 'minplayers' then C.BalanceMinPlayers := IntVal(D.BalanceMinPlayers, 2, 32)
    else if Key = 'assignjoins' then C.BalanceAssignJoins := BoolVal(C.BalanceAssignJoins)
    else if Key = 'jointolerance' then C.BalanceJoinTolerance := FltVal(D.BalanceJoinTolerance, 0, 50)
    else if Key = 'joinreviewseconds' then C.BalanceJoinReviewSeconds := IntVal(D.BalanceJoinReviewSeconds, 0, 120)
    else if Key = 'threshold' then C.BalanceThreshold := FltVal(D.BalanceThreshold, 51, 95)
    else if Key = 'target' then C.BalanceTarget := FltVal(D.BalanceTarget, 50, 90)
    else if Key = 'mingain' then C.BalanceMinGain := FltVal(D.BalanceMinGain, 0, 50)
    else if Key = 'sustainseconds' then C.BalanceSustainSeconds := IntVal(D.BalanceSustainSeconds, 0, 3600)
    else if Key = 'checkseconds' then C.BalanceCheckSeconds := IntVal(D.BalanceCheckSeconds, 1, 600)
    else if Key = 'cooldownseconds' then C.BalanceCooldownSeconds := IntVal(D.BalanceCooldownSeconds, 0, 3600)
    else if Key = 'maxmovespermap' then C.BalanceMaxMovesPerMap := IntVal(D.BalanceMaxMovesPerMap, 0, 100)
    else if Key = 'maxcountdiff' then C.BalanceMaxCountDiff := IntVal(D.BalanceMaxCountDiff, 1, 8)
    else if Key = 'leavegraceseconds' then C.BalanceLeaveGraceSeconds := IntVal(D.BalanceLeaveGraceSeconds, 0, 600)
    else if Key = 'mintimeleftseconds' then C.BalanceMinTimeLeftSeconds := IntVal(D.BalanceMinTimeLeftSeconds, 0, 3600)
    else if Key = 'moveondeath' then C.BalanceMoveOnDeath := BoolVal(C.BalanceMoveOnDeath)
    else if Key = 'pendingmaxseconds' then C.BalancePendingMaxSeconds := IntVal(D.BalancePendingMaxSeconds, 0, 600)
    else if Key = 'protecttop' then C.BalanceProtectTop := BoolVal(C.BalanceProtectTop)
    else if Key = 'lockminutes' then C.BalanceLockMinutes := FltVal(D.BalanceLockMinutes, 0, 120)
    else if Key = 'immunityminutes' then C.BalanceImmunityMinutes := FltVal(D.BalanceImmunityMinutes, 0, 600)
    else if Key = 'rejoinmemoryminutes' then C.BalanceRejoinMemoryMinutes := FltVal(D.BalanceRejoinMemoryMinutes, 0, 600)
    else if Key = 'sizeimpact' then C.BalanceSizeImpact := FltVal(D.BalanceSizeImpact, 0.5, 4)
    else if Key = 'skillperdouble' then C.BalanceSkillPerDouble := FltVal(D.BalanceSkillPerDouble, 50, 5000)
    else if Key = 'uncertaintygames' then C.BalanceUncertaintyGames := IntVal(D.BalanceUncertaintyGames, 0, 1000)
    else if Key = 'formweight' then C.BalanceFormWeight := FltVal(D.BalanceFormWeight, 0, 5)
    else if Key = 'formfullminutes' then C.BalanceFormFullMinutes := FltVal(D.BalanceFormFullMinutes, 0, 120)
    else if Key = 'formstep' then C.BalanceFormStep := FltVal(D.BalanceFormStep, 1, 200)
    else if Key = 'mapwarmupminutes' then C.BalanceMapWarmupMinutes := FltVal(D.BalanceMapWarmupMinutes, 0, 60)
    else if Key = 'usemapbias' then C.BalanceUseMapBias := BoolVal(C.BalanceUseMapBias)
    else if Key = 'mapstart' then C.BalanceMapStart := OneOf(D.BalanceMapStart, ['keep', 'fix', 'shuffle', 'mix'])
    else if Key = 'mapstartseconds' then C.BalanceMapStartSeconds := IntVal(D.BalanceMapStartSeconds, 0, 60)
    else if Key = 'volunteers' then C.BalanceVolunteers := BoolVal(C.BalanceVolunteers)
    else if Key = 'volunteerseconds' then C.BalanceVolunteerSeconds := IntVal(D.BalanceVolunteerSeconds, 1, 120)
    else if Key = 'afkseconds' then C.BalanceAfkSeconds := IntVal(D.BalanceAfkSeconds, 10, 3600)
    else if Key = 'afkfactor' then C.BalanceAfkFactor := FltVal(D.BalanceAfkFactor, 0, 1)
    else if Key = 'botskill' then C.BalanceBotSkill := IntVal(D.BalanceBotSkill, 0, 100)
    else if Key = 'countbots' then C.BalanceCountBots := BoolVal(C.BalanceCountBots)
    else if Key = 'teammatchteams' then
    begin
      CutComment;
      if SameText(Trim(Val), 'auto') then
        C.BalanceTeammatchTeams := 0
      else
        C.BalanceTeammatchTeams := IntVal(D.BalanceTeammatchTeams, 0, 4);
    end
    else if Key = 'exclude' then C.BalanceExclude := Val
    else if Key = 'autotune' then C.BalanceAutoTune := BoolVal(C.BalanceAutoTune)
    else if Key = 'announce' then C.BalanceAnnounce := BoolVal(C.BalanceAnnounce)
    else Unknown;
  end;

  procedure ReadIntegrity;
  begin
    if Key = 'enabled' then C.IntegrityEnabled := BoolVal(C.IntegrityEnabled)
    else if Key = 'fixjoinscore' then C.IntegrityFixJoinScore := BoolVal(C.IntegrityFixJoinScore)
    else if Key = 'voiddoublecaptures' then C.IntegrityVoidDoubleCaptures := BoolVal(C.IntegrityVoidDoubleCaptures)
    else if Key = 'minopponents' then C.IntegrityMinOpponents := IntVal(D.IntegrityMinOpponents, 0, 16)
    else if Key = 'respawnaftermapchange' then C.IntegrityRespawnAfterMapChange := BoolVal(C.IntegrityRespawnAfterMapChange)
    else if Key = 'protectmapchange' then C.IntegrityProtectMapChange := BoolVal(C.IntegrityProtectMapChange)
    else if Key = 'announce' then C.IntegrityAnnounce := BoolVal(C.IntegrityAnnounce)
    else Unknown;
  end;

  procedure ReadMatrix;
  begin
    if Key = 'enabled' then C.MatrixEnabled := BoolVal(C.MatrixEnabled)
    else if Key = 'matrixprunedays' then C.MatrixPruneDays := LimitVal(0, 3650, zlMatrixPrune)
    else if Key = 'matrixmapprunedays' then C.MatrixMapPruneDays := LimitVal(0, 3650, zlMatrixMapPrune)
    else if Key = 'playerheatmap' then C.MatrixPlayerHeatmap := BoolVal(C.MatrixPlayerHeatmap)
    else if Key = 'maxrivals' then C.MatrixMaxRivals := IntVal(D.MatrixMaxRivals, 1, 10000)
    else Unknown;
  end;

  procedure ReadMapVote;
  var
    n: LongInt;
  begin
    if Key = 'enabled' then C.MapVoteEnabled := BoolVal(C.MapVoteEnabled)
    else if Key = 'votepercent' then C.MapVotePercent := IntVal(D.MapVotePercent, 1, 100)
    else if Key = 'voteseconds' then C.MapVoteSeconds := IntVal(D.MapVoteSeconds, 5, 120)
    else if Key = 'startercooldownseconds' then C.MapVoteStarterCooldown := IntVal(D.MapVoteStarterCooldown, 0, 3600)
    else if Key = 'gapseconds' then C.MapVoteGapSeconds := IntVal(D.MapVoteGapSeconds, 0, 3600)
    else if Key = 'mintimeleftseconds' then C.MapVoteMinTimeLeft := IntVal(D.MapVoteMinTimeLeft, 0, 3600)
    else if Key = 'blockafterchangeseconds' then C.MapVoteBlockAfterChange := IntVal(D.MapVoteBlockAfterChange, 0, 600)
    else if Key = 'minplayers' then C.MapVoteMinPlayers := IntVal(D.MapVoteMinPlayers, 1, 32)
    else if Key = 'countspectators' then C.MapVoteCountSpectators := BoolVal(C.MapVoteCountSpectators)
    else if Key = 'allowanymap' then C.MapVoteAllowAnyMap := BoolVal(C.MapVoteAllowAnyMap)
    else if Key = 'filterbygamestyle' then C.MapVoteFilterByStyle := BoolVal(C.MapVoteFilterByStyle)
    else if Key = 'mapsfolder' then C.MapVoteMapsFolder := Val
    else if Key = 'rescanminutes' then C.MapVoteRescanMinutes := IntVal(D.MapVoteRescanMinutes, 0, 1440)
    else if Key = 'restorevotepercent' then C.MapVoteRestorePercent := IntVal(D.MapVoteRestorePercent, 0, 100)
    else if Key = 'shufflemaplist' then
    begin
      { up to 7.23.0 this was a switch: 0 = off, 1 = the default }
      CutComment;
      if IsFalse(Val) then C.MapVoteShuffle := 'off'
      else if IsTrue(Val) then C.MapVoteShuffle := D.MapVoteShuffle
      else C.MapVoteShuffle := OneOf(D.MapVoteShuffle, ['off', 'start', 'hours', 'round']);
    end
    else if Key = 'shufflehours' then C.MapVoteShuffleHours := IntVal(D.MapVoteShuffleHours, 1, 720)
    else
    begin
      { VoteCommand = 1 ... SearchMapCommand = 1: one switch per command }
      n := MapVoteCommandSwitch(Key);
      if n = 0 then
        Unknown
      else if BoolVal(C.MapVoteCommands and n <> 0) then
        C.MapVoteCommands := C.MapVoteCommands or n
      else
        C.MapVoteCommands := C.MapVoteCommands and not n;
    end;
  end;

  { [Leagues] Percents: whole numbers from 1 to 100, none smaller than the one before }
  function PercentsRight: Boolean;
  var
    W: TStringArray;
    k, Last: LongInt;
  begin
    W := SplitWords(StringReplace(StringReplace(StringReplace(Val, ',', ' ', [rfReplaceAll]), ';', ' ',
      [rfReplaceAll]), '%', ' ', [rfReplaceAll]));
    Result := Length(W) > 0;
    Last := 1;
    for k := 0 to High(W) do
    begin
      Result := Result and (StrToIntDef(W[k], 0) >= Last) and (StrToIntDef(W[k], 0) <= 100);
      Last := StrToIntDef(W[k], 0);
    end;
  end;

  procedure ReadLeagues;
  begin
    if Key = 'enabled' then C.LeaguesEnabled := BoolVal(C.LeaguesEnabled)
    else if Key = 'divisions' then C.LeagueDivisions := IntVal(D.LeagueDivisions, 1, 20)
    else if Key = 'placementmatches' then C.LeaguePlacementMatches := IntVal(D.LeaguePlacementMatches, 0, 1000)
    else if Key = 'percents' then
    begin
      if not PercentsRight then
        CutComment;
      if not PercentsRight then
        Warn(Format('[%s] %s=%s: whole numbers from 1 to 100 are needed, none smaller than the one before',
          [Section, Key, Val]));
      C.LeaguePercents := Val;
    end
    else if Key = 'source' then C.LeagueSource := OneOf(D.LeagueSource, ['mmr', 'rating'])
    else Unknown;
  end;

  procedure ReadRanking;
  begin
    if Key = 'startingpoints' then C.StartingPoints := IntVal(D.StartingPoints, 0, 1000000)
    else if Key = 'maxpointgive' then C.MaxPointGive := IntVal(D.MaxPointGive, 1, 10000)
    else if Key = 'minimumpointdivider' then C.MinimumPointDivider := IntVal(D.MinimumPointDivider, 0, 1000)
    else if Key = 'divider' then C.Divider := IntVal(D.Divider, 2, 1000)
    else if Key = 'powerdivider' then C.PowerDivider := IntVal(D.PowerDivider, 1, 1000000)
    else if Key = 'minpointgive' then C.MinPointGive := IntVal(D.MinPointGive, 0, 1000)
    else if Key = 'minimumpoints' then C.MinimumPoints := IntVal(D.MinimumPoints, 0, 1000000)
    else if Key = 'topdisplaylinescount' then C.TopDisplayLinesCount := IntVal(D.TopDisplayLinesCount, 5, 30)
    else if Key = 'rankingsystem' then C.RankingSystem := OneOf(D.RankingSystem, ['elo', 'mmr', 'glicko2', 'openskill'])
    else if Key = 'rankingfamily' then C.RankingFamily := OneOf(D.RankingFamily, ['auto', 'ffa', 'team', 'ctf'])
    else if Key = 'ratingmode' then C.RatingMode := OneOf(D.RatingMode, ['skill', 'gamemode', 'unified'])
    else if Key = 'tierby' then
      C.TierBy := OneOf(D.TierBy, ['points', 'rating', 'mmr', 'glicko2', 'openskill', 'both', 'all'])
    else if Key = 'selfkillmode' then C.SelfkillMode := OneOf(D.SelfkillMode, ['penalty', 'zerosum'])
    else if Key = 'selfkillpenalty' then C.SelfkillPenalty := IntVal(D.SelfkillPenalty, 0, 1000)
    else if Key = 'selfkillassistshare' then C.SelfkillAssistShare := IntVal(D.SelfkillAssistShare, 0, 100)
    else if Key = 'teamkillpenalty' then C.TeamkillPenalty := IntVal(D.TeamkillPenalty, 0, 1000)
    else if Key = 'minhumansforstats' then C.MinHumansForStats := IntVal(D.MinHumansForStats, 1, 32)
    else if Key = 'teamswitchcountseconds' then C.TeamSwitchCountSeconds := IntVal(D.TeamSwitchCountSeconds, 0, 600)
    else if Key = 'selfkillpercentbase' then C.SelfkillPercentBase := OneOf(D.SelfkillPercentBase, ['all', 'enemy'])
    else if Key = 'minhumansforsurvival' then C.MinHumansForSurvival := IntVal(D.MinHumansForSurvival, 1, 32)
    else if Key = 'minteamperside' then C.MinTeamPerSide := IntVal(D.MinTeamPerSide, 0, 16)
    else if Key = 'minffahumans' then C.MinFFAHumans := IntVal(D.MinFFAHumans, 0, 32)
    else if Key = 'inactivitydays' then C.InactivityDays := IntVal(D.InactivityDays, 1, 3650)
    else if Key = 'balancepointsactive' then begin if not BoolVal(True) then C.InactivityMode := 'none'; end
    else if Key = 'balancepointswhencount' then C.BalanceMinAccounts := IntVal(D.BalanceMinAccounts, 0, 10000000)
    else Unknown;
  end;

  procedure ReadInactivity;
  begin
    if Key = 'mode' then C.InactivityMode := OneOf(D.InactivityMode, ['protection', 'decay', 'none'])
    else if Key = 'inactivitydays' then C.InactivityDays := IntVal(D.InactivityDays, 1, 3650)
    else if Key = 'balancehour' then C.BalanceHour := IntVal(D.BalanceHour, 0, 23)
    else if Key = 'balanceminaccounts' then C.BalanceMinAccounts := IntVal(D.BalanceMinAccounts, 0, 10000000)
    else if Key = 'balanceminrecipients' then C.BalanceMinRecipients := IntVal(D.BalanceMinRecipients, 1, 1000000)
    else if Key = 'balancefloorpoints' then C.BalanceFloorPoints := IntVal(D.BalanceFloorPoints, 0, 1000000)
    else if Key = 'balancerecipientmaxpoints' then
      C.BalanceRecipientMaxPoints := IntVal(D.BalanceRecipientMaxPoints, 0, 10000000)
    else if Key = 'balancerecipientdays' then C.BalanceRecipientDays := IntVal(D.BalanceRecipientDays, 1, 365)
    else if Key = 'balancemaxpayout' then C.BalanceMaxPayout := IntVal(D.BalanceMaxPayout, 1, 100000)
    else if Key = 'checkpointsenabled' then C.CheckPointsEnabled := BoolVal(C.CheckPointsEnabled)
    else if Key = 'checkpointsactivedays' then C.CheckPointsActiveDays := IntVal(D.CheckPointsActiveDays, 1, 3650)
    else if Key = 'checkpointsmaxwaitdays' then C.CheckPointsMaxWaitDays := IntVal(D.CheckPointsMaxWaitDays, 0, 3650)
    else if Key = 'protectsessionseconds' then C.ProtectSessionSeconds := IntVal(D.ProtectSessionSeconds, 0, 86400)
    else if Key = 'protecteventsperday' then C.ProtectEventsPerDay := IntVal(D.ProtectEventsPerDay, 1, 1000)
    else if Key = 'protectmaxdays' then C.ProtectMaxDays := IntVal(D.ProtectMaxDays, 1, 3650)
    else if Key = 'decayhideafterdays' then C.DecayHideAfterDays := IntVal(D.DecayHideAfterDays, 0, 3650)
    else Unknown;
  end;

  procedure ReadGlicko2;
  begin
    if Key = 'tau' then C.GlickoTau := FltVal(D.GlickoTau, 0.2, 1.2)
    else if Key = 'initialrating' then C.GlickoRating := FltVal(D.GlickoRating, 0, 10000)
    else if Key = 'initialrd' then C.GlickoRD := FltVal(D.GlickoRD, 30, 500)
    else if Key = 'initialvolatility' then C.GlickoVolatility := FltVal(D.GlickoVolatility, 0.001, 0.5)
    else if Key = 'conservativefactor' then C.GlickoConservative := FltVal(D.GlickoConservative, 0, 3)
    else Unknown;
  end;

  procedure ReadOpenSkill;
  begin
    if Key = 'mu' then C.OSMu := FltVal(D.OSMu, 1, 1000)
    else if Key = 'sigma' then C.OSSigma := FltVal(D.OSSigma, 0.1, 500)
    else if Key = 'beta' then C.OSBeta := FltVal(D.OSBeta, 0.1, 500)
    else if Key = 'kappa' then C.OSKappa := FltVal(D.OSKappa, 0.0000001, 0.1)
    else Unknown;
  end;

  procedure ReadAntiFarm;
  var
    n: LongInt;
    Multipliers: array of LongInt;
  begin
    if Key = 'inactivevictimseconds' then C.InactiveVictimSeconds := IntVal(D.InactiveVictimSeconds, 0, 3600)
    else if Key = 'inactivevictimmultipliers' then
    begin
      CutComment;
      Parts := SplitWords(StringReplace(Val, ',', ' ', [rfReplaceAll]));
      SetLength(Multipliers, Length(Parts));
      if (Length(Parts) = 0) or not NumberList(AnsiString.Join(',', Parts), Multipliers, 0, 100) then
        Warn(Format('[%s] %s=%s: whole numbers are needed, the line is ignored', [Section, Key, Val]))
      else
      begin
        SetLength(C.InactiveVictimMultipliers, Length(Parts));
        for n := 0 to High(Parts) do
          C.InactiveVictimMultipliers[n] := Multipliers[n];
      end;
    end
    else if Key = 'suspiciousenabled' then C.SuspiciousEnabled := BoolVal(C.SuspiciousEnabled)
    else if Key = 'suspiciousmaxhumans' then C.SuspiciousMaxHumans := IntVal(D.SuspiciousMaxHumans, 2, 32)
    else if Key = 'suspiciouskills' then C.SuspiciousKills := IntVal(D.SuspiciousKills, 2, 1000)
    else if Key = 'suspiciouswindowminutes' then C.SuspiciousWindowMinutes := IntVal(D.SuspiciousWindowMinutes, 1, 1440)
    else if Key = 'suspiciousvictimmaxkills' then
      C.SuspiciousVictimMaxKills := IntVal(D.SuspiciousVictimMaxKills, 0, 1000)
    else if Key = 'notifyadmins' then C.SuspiciousNotifyAdmins := BoolVal(C.SuspiciousNotifyAdmins)
    else if Key = 'shareddevices' then C.SuspiciousSharedDevices := BoolVal(C.SuspiciousSharedDevices)
    else if Key = 'outliers' then C.SuspiciousOutliers := BoolVal(C.SuspiciousOutliers)
    else Unknown;
  end;

  procedure ReadMatches;
  begin
    if Key = 'countabortedmatches' then C.CountAbortedMatches := BoolVal(C.CountAbortedMatches)
    else if Key = 'minparticipationpercent' then C.MinParticipationPercent := IntVal(D.MinParticipationPercent, 0, 100)
    else if Key = 'minparticipationseconds' then C.MinParticipationSeconds := IntVal(D.MinParticipationSeconds, 0, 36000)
    else if Key = 'leavercountsasloss' then C.LeaverCountsAsLoss := BoolVal(C.LeaverCountsAsLoss)
    else if Key = 'leaverminprogresspercent' then
      C.LeaverMinProgressPercent := IntVal(D.LeaverMinProgressPercent, 0, 100)
    else Unknown;
  end;

  procedure ReadCaptureTheFlag;
  begin
    if Key = 'cappoolpoints' then C.CapPoolPoints := IntVal(D.CapPoolPoints, 0, 10000)
    else if Key = 'baseradius' then C.BaseRadiusMeters := IntVal(D.BaseRadiusMeters, 1, 500)
    else if Key = 'capwinnersharepercent' then C.CapWinnerSharePct := IntVal(D.CapWinnerSharePct, 0, 100)
    else if Key = 'flagscorefallbackpoints' then C.FlagScoreFallbackPoints := IntVal(D.FlagScoreFallbackPoints, 0, 10000)
    else if Key = 'capteamsharepercent' then { legacy key: the team gets what the capper does not }
    else Unknown;
  end;

  procedure ReadMechanics;
  begin
    if Key = 'visitcooldownminutes' then C.VisitCooldownMinutes := IntVal(D.VisitCooldownMinutes, 0, 1440)
    else if (Key = 'saviortime') or (Key = 'saviorseconds') then C.SaviorSeconds := FltVal(D.SaviorSeconds, 0, 60)
    else if (Key = 'avengertime') or (Key = 'avengerseconds') then C.AvengerSeconds := FltVal(D.AvengerSeconds, 0, 60)
    else if (Key = 'assisttime') or (Key = 'assistseconds') then C.AssistSeconds := FltVal(D.AssistSeconds, 0, 60)
    else if (Key = 'assistminimumdamagepercent') or (Key = 'assistmindamagepercent') then
      C.AssistMinDamagePercent := FltVal(D.AssistMinDamagePercent, 1, 100)
    else if Key = 'multikillwindowseconds' then C.MultiKillWindowSeconds := FltVal(D.MultiKillWindowSeconds, 0.5, 30)
    else if Key = 'spawnkillseconds' then C.SpawnKillSeconds := FltVal(D.SpawnKillSeconds, 0, 30)
    else if Key = 'campseconds' then C.CampSeconds := IntVal(D.CampSeconds, 1, 600)
    else if Key = 'campradius' then C.CampRadius := IntVal(D.CampRadius, 5, 2000)
    else if Key = 'binkdamage' then C.BinkDamage := FltVal(D.BinkDamage, 1, 1000)
    else if Key = 'binkseconds' then C.BinkSeconds := FltVal(D.BinkSeconds, 0.1, 10)
    else if Key = 'finisherseconds' then C.FinisherSeconds := FltVal(D.FinisherSeconds, 0.1, 30)
    else if Key = 'escortradius' then C.EscortRadius := IntVal(D.EscortRadius, 10, 5000)
    else if Key = 'juggleseconds' then C.JuggleSeconds := FltVal(D.JuggleSeconds, 0.1, 30)
    else if Key = 'contestedholdseconds' then C.ContestedHoldSeconds := FltVal(D.ContestedHoldSeconds, 1, 120)
    else if Key = 'heightadvantagepixels' then C.HeightAdvantagePixels := IntVal(D.HeightAdvantagePixels, 0, 5000)
    else if Key = 'steamauthwaitseconds' then  { in [Identity] now }
      C.SteamAuthWaitSeconds := IntVal(D.SteamAuthWaitSeconds, 0, 60)
    else if Key = 'maxhealth' then C.MaxHealth := IntVal(D.MaxHealth, 1, 10000)
    else if Key = 'maxhealthrealistic' then C.MaxHealthRealistic := IntVal(D.MaxHealthRealistic, 0, 10000)
    else if Key = 'laststandminplayers' then C.LastStandMinPlayers := IntVal(D.LastStandMinPlayers, 2, 32)
    else Unknown;
  end;

  procedure ReadIdentity;
  begin
    if Key = 'steamauthwaitseconds' then C.SteamAuthWaitSeconds := IntVal(D.SteamAuthWaitSeconds, 0, 60)
    else if Key = 'steamspectatorseconds' then C.SteamSpectatorSeconds := IntVal(D.SteamSpectatorSeconds, 0, 86400)
    else if Key = 'namehistorylimit' then C.NameHistoryLimit := IntVal(D.NameHistoryLimit, 1, 1000)
    else if Key = 'duplicatehwid' then C.DuplicateHWID := OneOf(D.DuplicateHWID, ['allow', 'warn', 'kick'])
    else if Key = 'duplicateip' then C.DuplicateIP := OneOf(D.DuplicateIP, ['allow', 'warn', 'kick'])
    else if Key = 'duplicatesteam' then C.DuplicateSteam := OneOf(D.DuplicateSteam, ['allow', 'warn', 'kick'])
    else if Key = 'kickduplicatehwid' then begin if BoolVal(False) then C.DuplicateHWID := 'kick'; end { 5.1 key }
    else if Key = 'kickduplicateip' then begin if BoolVal(False) then C.DuplicateIP := 'kick'; end { 5.1 key }
    else if (Key = 'automergehwidintosteam') or (Key = 'matchbynameforunregistered') or
      (Key = 'aliaslimitperkind') or (Key = 'aliasexpiredays') then { legacy keys: since 5.1 accounts follow only the SteamID or the HWID }
    else Unknown;
  end;

  procedure ReadAccounts;
  begin
    if Key = 'minpasswordlength' then C.MinPasswordLength := IntVal(D.MinPasswordLength, 4, 20)
    else if Key = 'maxpasswordlength' then C.MaxPasswordLength := IntVal(D.MaxPasswordLength, 4, 20)
    else if Key = 'passworditerations' then C.PasswordIterations := IntVal(D.PasswordIterations, 10000, 2000000)
    else if Key = 'trusteddevicedays' then C.TrustedDeviceDays := IntVal(D.TrustedDeviceDays, 0, 3650)
    else if Key = 'trustdevicesameip' then C.TrustDeviceSameIP := BoolVal(C.TrustDeviceSameIP)
    else if Key = 'loginmaxattempts' then C.LoginMaxAttempts := IntVal(D.LoginMaxAttempts, 1, 100)
    else if Key = 'loginlockminutes' then C.LoginLockMinutes := IntVal(D.LoginLockMinutes, 1, 10080)
    else if Key = 'loginmaxattemptsaccount' then C.LoginMaxAttemptsAccount := IntVal(D.LoginMaxAttemptsAccount, 1, 1000)
    else if Key = 'unauthenticatedaction' then
      C.UnauthenticatedAction := OneOf(D.UnauthenticatedAction, ['none', 'spectator', 'kick'])
    else if Key = 'logingraceseconds' then C.LoginGraceSeconds := IntVal(D.LoginGraceSeconds, 0, 3600)
    else if Key = 'loginreturntogame' then C.LoginReturnToGame := BoolVal(C.LoginReturnToGame)
    else if Key = 'trusteddevices' then C.TrustedDevicesEnabled := BoolVal(C.TrustedDevicesEnabled)
    else if Key = 'allowtrustchoice' then C.AllowTrustChoice := BoolVal(C.AllowTrustChoice)
    else if Key = 'allowpasswordremoval' then C.AllowPasswordRemoval := BoolVal(C.AllowPasswordRemoval)
    else if Key = 'loginreminderseconds' then C.LoginReminderSeconds := IntVal(D.LoginReminderSeconds, 5, 3600)
    else if Key = 'passwordwithoutemaildays' then
      C.PasswordWithoutEmailDays := IntVal(D.PasswordWithoutEmailDays, 0, 3650)
    else if Key = 'emailreminderminutes' then C.EmailReminderMinutes := IntVal(D.EmailReminderMinutes, 0, 1440)
    else if Key = 'newcomputerdays' then C.NewComputerDays := IntVal(D.NewComputerDays, 0, 365)
    else if Key = 'accounthintminutes' then C.AccountHintMinutes := IntVal(D.AccountHintMinutes, 0, 1440)
    else if Key = 'steamhintvisits' then C.SteamHintVisits := IntVal(D.SteamHintVisits, 0, 1000)
    else if Key = 'accountreports' then C.AccountReports := BoolVal(C.AccountReports)
    else if Key = 'accountplacesdays' then C.AccountPlacesDays := IntVal(D.AccountPlacesDays, 0, 3650)
    else if Key = 'clearhwidsadminonly' then { legacy key: /clearhwids was removed in 5.1 }
    else Unknown;
  end;

  procedure ReadMail;
  begin
    if Key = 'enabled' then C.MailEnabled := BoolVal(C.MailEnabled)
    else if Key = 'method' then
    begin
      C.MailMethod := OneOf(D.MailMethod, ['website', 'curl', 'sendmail', 'command']);
      C.MailMethodGiven := True;
    end
    else if Key = 'securitynotices' then C.MailSecurityNotices := BoolVal(C.MailSecurityNotices)
    else if Key = 'curlpath' then C.MailCurlPath := Val
    else if Key = 'smtpurl' then C.MailSmtpUrl := Val
    else if Key = 'smtpuser' then C.MailSmtpUser := Val
    else if Key = 'smtppassword' then C.MailSmtpPassword := Val
    else if Key = 'fromaddress' then C.MailFrom := Val
    else if Key = 'fromname' then C.MailFromName := SanitizeText(Val, 60)
    else if Key = 'sendmailpath' then C.MailSendmailPath := Val
    else if Key = 'commandtemplate' then C.MailCommand := Val
    else if Key = 'codelifetimeminutes' then C.MailCodeMinutes := IntVal(D.MailCodeMinutes, 1, 1440)
    else if Key = 'minintervalminutes' then C.MailMinIntervalMinutes := IntVal(D.MailMinIntervalMinutes, 0, 1440)
    else if Key = 'maxperday' then C.MailMaxPerDay := IntVal(D.MailMaxPerDay, 1, 100)
    else if Key = 'maxperdayserver' then C.MailMaxPerDayServer := IntVal(D.MailMaxPerDayServer, 1, 100000)
    else if Key = 'maxperdaysource' then C.MailMaxPerDaySource := IntVal(D.MailMaxPerDaySource, 1, 1000)
    else if Key = 'timeoutseconds' then C.MailTimeoutSeconds := IntVal(D.MailTimeoutSeconds, 5, 300)
    else if Key = 'servername' then C.MailServerName := SanitizeText(Val, 60)
    else Unknown;
  end;

  procedure ReadAdmin;
  begin
    if Key = 'confirmpassword' then C.AdminConfirmPassword := Val
    else if Key = 'confirmseconds' then C.AdminConfirmSeconds := IntVal(D.AdminConfirmSeconds, 5, 600)
    else if Key = 'confirmlockminutes' then C.AdminConfirmLockMinutes := IntVal(D.AdminConfirmLockMinutes, 1, 10080)
    else if Key = 'auditlog' then C.AdminAuditLog := BoolVal(C.AdminAuditLog)
    else Unknown;
  end;

  { the SteamIDs and the names of the commands are looked at by the engine (StaffSettings) }
  procedure ReadRights;
  begin
    CutComment;
    if Key = 'admins' then C.StaffAdmins := Val
    else if Key = 'moderators' then C.StaffModerators := Val
    else if Key = 'commandsofadmins' then C.StaffAdminWords := Val
    else if Key = 'commandsofmoderators' then C.StaffModWords := Val
    else if Key = 'fromwebsite' then C.StaffFromWebsite := BoolVal(C.StaffFromWebsite)
    else Unknown;
  end;

  procedure ReadMessages;
  begin
    if Key = 'welcomeenabled' then C.WelcomeEnabled := BoolVal(C.WelcomeEnabled)
    else if Key = 'welcomebroadcast' then C.WelcomeBroadcast := BoolVal(C.WelcomeBroadcast)
    else if Key = 'infobroadcastminutes' then
      C.InfoBroadcastSeconds := Round(FltVal(D.InfoBroadcastSeconds / 60, 0, 1440) * 60)
    else if Key = 'infobroadcasttext' then C.InfoBroadcastText := SanitizeText(Val, 120)
    else if Key = 'contacttext' then C.ContactText := SanitizeText(Val, 200)
    else if Key = 'achievementbroadcast' then C.AchievementBroadcast := BoolVal(C.AchievementBroadcast)
    else if Key = 'roundwinbroadcast' then C.RoundWinBroadcast := BoolVal(C.RoundWinBroadcast)
    else if Key = 'seasonbroadcast' then C.SeasonBroadcast := BoolVal(C.SeasonBroadcast)
    else if Key = 'websiteurl' then C.WebsiteUrl := Trim(SanitizeText(Val, 80))
    else if Key = 'sitewelcome' then C.SiteWelcome := BoolVal(C.SiteWelcome)
    else if Key = 'sitewelcometext' then C.SiteWelcomeText := Trim(SanitizeText(Val, 150))
    else if Key = 'messagenotices' then C.MessageNotices := BoolVal(C.MessageNotices)
    else if Key = 'startermapsurl' then C.StarterMapsUrl := Trim(SanitizeText(Val, 80))
    else Unknown;
  end;

  procedure ReadHud;
  begin
    if Key = 'layer' then C.HudLayer := IntVal(D.HudLayer, 0, 255)
    else if Key = 'x' then C.HudX := IntVal(D.HudX, 0, 4000)
    else if Key = 'y' then C.HudY := IntVal(D.HudY, 0, 4000)
    else if Key = 'scale' then C.HudScale := FltVal(D.HudScale, 0.001, 1)
    else if Key = 'color' then C.HudColor := ColVal(D.HudColor)
    else if Key = 'refreshseconds' then C.HudRefreshSeconds := IntVal(D.HudRefreshSeconds, 1, 60)
    else if Key = 'eventseconds' then C.HudEventSeconds := IntVal(D.HudEventSeconds, 1, 10)
    else if Key = 'enabled' then C.HudEnabled := BoolVal(C.HudEnabled)
    else if Key = 'defaulton' then C.HudDefaultOn := BoolVal(C.HudDefaultOn)
    else Unknown;
  end;

  { [Sprees] LevelN = <kills>, <name>, <style>, <message>: the message is the rest of the line, commas
    and all; the style and the message may be left out (both, and "<player>: <NAME>!"). The first
    level of the file replaces the built-in levels. }
  procedure SpreeLevelLine(No: LongInt);
  var
    Part: array[0..3] of AnsiString;
    L: TSpreeLevel;
    Rest: AnsiString;
    n, p, k: LongInt;
  begin
    if (No < 1) or (No > MAX_SPREE_LEVELS) then
    begin
      Warn(Format('[%s] %s: the levels are Level1 to Level%d, the line is ignored', [Section, Key, MAX_SPREE_LEVELS]));
      Exit;
    end;
    if FirstSpree then
    begin
      C.SpreeLevelCount := 0;
      FirstSpree := False;
    end;
    if SpreeSeen[No] then
    begin
      Warn(Format('[%s] %s is given twice, the first one is used', [Section, Key]));
      Exit;
    end;
    SpreeSeen[No] := True;
    Rest := Val;
    n := 0;
    while n < 3 do
    begin
      p := Pos(',', Rest);
      if p = 0 then
        Break;
      Part[n] := Trim(Copy(Rest, 1, p - 1));
      Rest := Copy(Rest, p + 1, MaxInt);
      Inc(n);
    end;
    Part[n] := Trim(Rest);
    Inc(n);
    L.Kills := StrToIntDef(Part[0], 0);
    if (L.Kills < 1) or (L.Kills > SPREE_MAX_KILLS) then
    begin
      Warn(Format('[%s] %s=%s: the kills are a number from 1 to %d, the level is left out',
        [Section, Key, Val, SPREE_MAX_KILLS]));
      Exit;
    end;
    L.Name := '';
    if n > 1 then
      L.Name := Trim(SanitizeText(Part[1], 20));
    if L.Name = '' then
    begin
      Warn(Format('[%s] %s=%s: the level has no name and is left out', [Section, Key, Val]));
      Exit;
    end;
    L.Style := SPREE_BOTH;
    if (n > 2) and (Part[2] <> '') then
    begin
      L.Style := SpreeStyleOf(Part[2]);
      if L.Style < 0 then
      begin
        Warn(Format('[%s] %s: "%s" is not off, chat, bigtext or both, using both', [Section, Key, Part[2]]));
        L.Style := SPREE_BOTH;
      end;
    end;
    if (n > 3) and (Part[3] <> '') then
      L.Text := SanitizeText(Part[3], 100)
    else
      L.Text := '%s: ' + UpperCase(L.Name) + '!';
    for k := 0 to C.SpreeLevelCount - 1 do
      if C.SpreeLevels[k].Kills = L.Kills then
      begin
        Warn(Format('[%s] %s: %s has %d kills already, the line is ignored', [Section, Key, C.SpreeLevels[k].Name,
          L.Kills]));
        Exit;
      end;
    C.SpreeLevels[C.SpreeLevelCount] := L;
    Inc(C.SpreeLevelCount);
  end;

  { [Sprees] ShutDown = <style>, <message> }
  procedure SpreeShutDownLine;
  var
    p, Style: LongInt;
    S, M: AnsiString;
  begin
    p := Pos(',', Val);
    if p > 0 then
    begin
      S := Trim(Copy(Val, 1, p - 1));
      M := Trim(Copy(Val, p + 1, MaxInt));
    end
    else
    begin
      S := Trim(Val);
      M := '';
    end;
    Style := SpreeStyleOf(S);
    if Style < 0 then
    begin
      Warn(Format('[%s] %s: "%s" is not off, chat, bigtext or both, using chat', [Section, Key, S]));
      Style := SPREE_CHAT;
    end;
    C.SpreeShutStyle := Style;
    if M <> '' then
      C.SpreeShutText := SanitizeText(M, 100);
  end;

  procedure ReadSprees;
  var
    SpreeNo: LongInt;
  begin
    if Key = 'enabled' then C.SpreesEnabled := BoolVal(C.SpreesEnabled)
    else if (Copy(Key, 1, 5) = 'level') and (Length(Key) > 5) and (Length(Key) <= 8) and
      TryStrToInt(Copy(Key, 6, 3), SpreeNo) then SpreeLevelLine(SpreeNo)
    else if Key = 'shutdown' then SpreeShutDownLine
    else if Key = 'color' then C.SpreeColor := ColVal(D.SpreeColor)
    else if Key = 'bigtextseconds' then C.SpreeBigSeconds := IntVal(D.SpreeBigSeconds, 1, 30)
    else if Key = 'bigtextscale' then C.SpreeBigScale := FltVal(D.SpreeBigScale, 0.02, 1)
    else if Key = 'bigtexty' then C.SpreeBigY := IntVal(D.SpreeBigY, 0, 480)
    else Unknown;
  end;

  procedure ReadCommands;
  begin
    if Key = 'heavycooldownseconds' then C.HeavyCooldownSeconds := IntVal(D.HeavyCooldownSeconds, 0, 600)
    else if Key = 'searchcooldownseconds' then C.SearchCooldownSeconds := IntVal(D.SearchCooldownSeconds, 0, 60)
    else if Key = 'commandspersecond' then C.CommandsPerSecond := IntVal(D.CommandsPerSecond, 1, 50)
    else if Key = 'minsamplepercent' then C.MinSamplePercent := IntVal(D.MinSamplePercent, 0, 1000)
    else Unknown;
  end;

  procedure ReadLastFight;
  begin
    if Key = 'enabled' then C.LastFightEnabled := BoolVal(C.LastFightEnabled)
    else if Key = 'deathsummary' then C.LastFightSummary := BoolVal(C.LastFightSummary)
    else if Key = 'beforeseconds' then C.LastFightBeforeSeconds := IntVal(D.LastFightBeforeSeconds, 3, 20)
    else if Key = 'afterseconds' then C.LastFightAfterSeconds := IntVal(D.LastFightAfterSeconds, 1, 8)
    else Unknown;
  end;

  procedure ReadFightLog;
  begin
    if Key = 'enabled' then C.FightLogEnabled := BoolVal(C.FightLogEnabled)
    else if Key = 'keepdays' then C.FightLogKeepDays := LimitVal(1, 365, zlFightLog)
    else if Key = 'maxsizemb' then C.FightLogMaxSizeMB := LimitVal(64, 16384, zlFightLog)
    else if Key = 'teamkills' then C.FightLogTeamKills := BoolVal(C.FightLogTeamKills)
    else if Key = 'onlycounted' then C.FightLogOnlyCounted := BoolVal(C.FightLogOnlyCounted)
    else
    begin
      { a misspelt KeepDays or MaxSizeMB would leave the default limit deleting }
      Unknown;
      LimitWrong(zlFightLog);
    end;
  end;

  procedure ReadSeasons;
  begin
    if Key = 'enabled' then C.SeasonsEnabled := BoolVal(C.SeasonsEnabled)
    else if Key = 'length' then C.SeasonLength := OneOf(D.SeasonLength, ['monthly', 'days'])
    else if Key = 'days' then C.SeasonDays := IntVal(D.SeasonDays, 1, 3650)
    else if Key = 'archivetop' then C.SeasonArchiveTop := IntVal(D.SeasonArchiveTop, 3, 500)
    else if Key = 'minseasonminutes' then C.SeasonMinMinutes := IntVal(D.SeasonMinMinutes, 0, 100000)
    else if Key = 'pointsreset' then C.SeasonPointsReset := OneOf(D.SeasonPointsReset, ['none', 'soft', 'hard'])
    else if Key = 'softresetfactor' then C.SeasonSoftFactor := FltVal(D.SeasonSoftFactor, 0, 1)
    else Unknown;
  end;

  procedure ReadAchievements;
  begin
    if Key = 'enabled' then C.AchievementsEnabled := BoolVal(C.AchievementsEnabled)
    else Unknown;
  end;

  procedure ReadExport;
  begin
    if Key = 'jsonexportenabled' then C.JSONExportEnabled := BoolVal(C.JSONExportEnabled)
    else if Key = 'jsonexportpath' then C.JSONExportPath := Val
    else if Key = 'jsonexporttopcount' then C.JSONExportTopCount := IntVal(D.JSONExportTopCount, 1, 100000)
    else if Key = 'fullexportenabled' then C.FullExportEnabled := BoolVal(C.FullExportEnabled)
    else if Key = 'fullexportpath' then C.FullExportPath := Val
    else if Key = 'exportintervalminutes' then C.ExportIntervalMinutes := IntVal(D.ExportIntervalMinutes, 1, 1440)
    else if Key = 'sourcecodepage' then C.SourceCodepage := CodepageVal
    else Unknown;
  end;

  procedure ReadWebhook;
  var
    n: LongInt;
    V: AnsiString;
  begin
    if Key = 'enabled' then C.WebhookEnabled := BoolVal(C.WebhookEnabled)
    else if Key = 'url' then C.WebhookUrl := Val
    else if Key = 'events' then
    begin
      CutComment;
      C.WebhookEvents := LowerCase(Val);
      Parts := C.WebhookEvents.Split([',']);
      for n := 0 to High(Parts) do
      begin
        V := Trim(Parts[n]);
        if (V <> '') and (V <> 'season') and (V <> 'record') and (V <> 'match') and (V <> 'export') and
          (V <> 'players') then
          Warn(Format('[%s] %s: %s is not season, record, match, export or players', [Section, Key, V]));
      end;
    end
    else if Key = 'format' then C.WebhookFormat := OneOf(D.WebhookFormat, ['json', 'discord'])
    else if Key = 'playersafterseconds' then C.WebhookPlayersAfter := IntVal(D.WebhookPlayersAfter, 0, 3600)
    else if Key = 'playerspauseminutes' then C.WebhookPlayersPause := IntVal(D.WebhookPlayersPause, 0, 10080)
    else if Key = 'playersignore' then C.WebhookPlayersIgnore := AccountsVal
    else if Key = 'playersnames' then C.WebhookPlayersNames := BoolVal(C.WebhookPlayersNames)
    else if Key = 'serveraddress' then C.WebhookServerAddress := Trim(SanitizeText(Val, 120))
    else Unknown;
  end;

  procedure ReadProtection;
  begin
    { legacy section of v4.x }
    if Key = 'maxprotectiondays' then C.ProtectMaxDays := IntVal(D.ProtectMaxDays, 1, 3650)
    else if (Key = 'requiredactiveplaytimeseconds') or (Key = 'requiredactivekillsdeaths') then
      { 4.x thresholds, replaced by the lower [Inactivity] ProtectSessionSeconds and ProtectEventsPerDay }
    else Unknown;
  end;

  { a limit of a line of [Ranks]; an empty or missing field leaves V as it is, False = it is no number }
  function TierLimit(No: LongInt; var V: Single): Boolean;
  var
    D: Double;
  begin
    if (No > High(Parts)) or (Trim(Parts[No]) = '') then
      Exit(True);
    D := FloatDef(Parts[No], NaN);
    Result := not IsNan(D);
    if Result then
      V := D
    else
      Warn(Format('[%s] %s: %s is not a number, the rank is left out', [Section, Key, Trim(Parts[No])]));
  end;

  procedure ReadRanks;
  var
    n, TierIdx: LongInt;
  begin
    if Copy(Key, 1, 4) <> 'tier' then
    begin
      Unknown;
      Exit;
    end;
    if FirstTier then
    begin
      C.RankTierCount := 0;
      FirstTier := False;
    end;
    if C.RankTierCount >= MAX_TIERS then
    begin
      Warn(Format('[%s] %s: there are %d ranks already, the line is ignored', [Section, Key, MAX_TIERS]));
      Exit;
    end;
    { a comment ends the numbers, not the name }
    n := Pos(',', Val);
    if n > 0 then
      Val := Copy(Val, 1, n) + BeforeComment(Copy(Val, n + 1, MaxInt));
    Parts := Val.Split([',']);
    TierIdx := C.RankTierCount;
    C.RankTiers[TierIdx].Name := SanitizeText(Trim(Parts[0]), 24);
    if C.RankTiers[TierIdx].Name = '' then Exit;
    C.RankTiers[TierIdx].MinPoints := 0;
    { a limit the line does not give stays unset (-100000): TierBy skips such a line }
    C.RankTiers[TierIdx].MinRating := -100000;
    C.RankTiers[TierIdx].MinGlicko := -100000;
    C.RankTiers[TierIdx].MinOpenSkill := -100000;
    C.RankTiers[TierIdx].MinMmr := -100000;
    C.RankTiers[TierIdx].Color := $FFFFFF;
    if (Length(Parts) > 1) and (Trim(Parts[1]) <> '') and
      not TryStrToInt(Trim(Parts[1]), C.RankTiers[TierIdx].MinPoints) then
    begin
      Warn(Format('[%s] %s: %s is not a whole number, the rank is left out', [Section, Key, Trim(Parts[1])]));
      Exit;
    end;
    if not TierLimit(2, C.RankTiers[TierIdx].MinRating) or not TierLimit(4, C.RankTiers[TierIdx].MinGlicko) or
      not TierLimit(5, C.RankTiers[TierIdx].MinOpenSkill) or not TierLimit(6, C.RankTiers[TierIdx].MinMmr) then
      Exit;
    if Length(Parts) > 3 then C.RankTiers[TierIdx].Color := ColorOf(Trim(Parts[3]), $FFFFFF);
    Inc(C.RankTierCount);
  end;

  { what is wrong or missing only once the whole file is known }
  procedure CheckConfig;
  var
    TierIdx: LongInt;
  begin
    if C.MinPasswordLength > C.MaxPasswordLength then
    begin
      Warn('[Accounts] MinPasswordLength is larger than MaxPasswordLength, both set to the maximum');
      C.MinPasswordLength := C.MaxPasswordLength;
    end;
    if C.MinPointGive > C.MaxPointGive then
    begin
      Warn(Format('[Ranking] MinPointGive is larger than MaxPointGive, both set to %d', [C.MaxPointGive]));
      C.MinPointGive := C.MaxPointGive;
    end;
    { level lines that were all refused leave no level: the built-in ones come back }
    if C.SpreeLevelCount = 0 then
    begin
      Warn('[Sprees] no valid level, the built-in levels are used');
      DefaultSpreeLevels(C);
    end;
    SortSpreeLevels(C);
    if C.RankTierCount = 0 then
    begin
      { the seven built-in ranks, as the warning says }
      Warn('[Ranks] no valid tiers, the built-in ranks are used');
      DefaultRankTiers(C);
    end;
    { a measure no tier line gives a limit for would put everybody in the last tier }
    if (C.TierBy = 'mmr') or (C.TierBy = 'glicko2') or (C.TierBy = 'openskill') then
    begin
      FirstTier := False;
      for TierIdx := 0 to C.RankTierCount - 1 do
        if ((C.TierBy = 'mmr') and (C.RankTiers[TierIdx].MinMmr > -99999)) or
           ((C.TierBy = 'glicko2') and (C.RankTiers[TierIdx].MinGlicko > -99999)) or
           ((C.TierBy = 'openskill') and (C.RankTiers[TierIdx].MinOpenSkill > -99999)) then
          FirstTier := True;
      if not FirstTier then
        Warn(Format('[Ranking] TierBy = %s, but no line of [Ranks] gives that limit: everybody gets the last tier', [C.TierBy]));
    end;
    { the default method is website; a settings file without the line Method that names its own SMTP server or a
      login keeps curl }
    if not C.MailMethodGiven and ((C.MailSmtpUser <> '') or (C.MailSmtpUrl <> 'smtps://smtp.example.com:465')) then
      C.MailMethod := 'curl';
    if C.MailEnabled and (C.MailMethod <> 'website') and not IsValidEmail(C.MailFrom) then
    begin
      Warn('[Mail] FromAddress is not a valid address, e-mail sending is disabled');
      C.MailEnabled := False;
    end;
    if (EngineWrong <> '') and not C.MySQLEngineGiven and (C.MySQLEngine = MYSQL_LOCAL) then
      C.MySQLWrong := EngineWrong;
    if (C.MySQLEngine = MYSQL_PRIMARY) and (Trim(C.MySQLHost) = '') then
      Warn('[MySQL] mysql-primary requires Host; waiting for a valid SQL connection')
    else if (C.MySQLEngine <> MYSQL_LOCAL) and (Trim(C.MySQLHost) = '') then
    begin
      Warn('[MySQL] Engine needs a Host: the statistics stay in the files only (Engine = local)');
      C.MySQLEngine := MYSQL_LOCAL;
    end;
    if (C.MySQLWrong = '') and (C.MySQLEngine <> MYSQL_LOCAL) then
      C.MySQLWrong := ServerWrong;
    { a mirror keeps its statistics in the files, whatever its number is }
    if C.MySQLEngine <> MYSQL_MIRROR then
      C.NoSave := C.MySQLWrong;
    { the copy for websites: Engine = mirror, and Engine = mysql with WebsiteTables. With the shared
      database the Shared switches are off: it adds the servers up itself, account by account }
    C.MySQLEnabled := ((C.MySQLEngine = MYSQL_MIRROR) and (C.MySQLWrong = '')) or
      ((C.MySQLEngine in [MYSQL_SHARED,MYSQL_PRIMARY]) and C.MySQLWebsiteTables);
    if C.MySQLEngine in [MYSQL_SHARED,MYSQL_PRIMARY] then
    begin
      C.MySQLShareProfiles := False;
      C.MySQLShareRankings := False;
      C.MySQLShareMaps := False;
      C.MySQLShareWeapons := False;
      C.MySQLShareServer := False;
    end;
    { the website sends the e-mails of Method = website: its database is the one of the website tables }
    if C.MailEnabled and (C.MailMethod = 'website') and not C.MySQLEnabled then
    begin
      if C.MySQLWrong = '' then
        Warn('[Mail] Method = website needs the website''s database ([MySQL] Engine = mirror, or mysql / ' +
          'mysql-primary with WebsiteTables = 1); e-mail sending is disabled - or choose Method = sendmail, curl or ' +
          'command');
      C.MailWaits := C.MySQLWrong <> '';
      C.MailEnabled := False;
    end;
  end;
