{ the website's tab "Server data" (rows of zs_climb_decisions with run_id 0, read on every server
  and handed to ClimbWebDecision): resets, seasons and backups, each the operation an admin confirms in
  the game with /yes - a backup first (Pending, SNAP_PREOP), then RunPendingOp, audit.log and the admins
  told. The row gets two answers: "ok: ..." when the operation is accepted (or "refused: ..."), then
  "done: ..." or "failed: ..." once it ran or was given up (WebAnswer; the copy writes both with its
  next pass, the second one replaces the first). }

const
  { a backup before an operation that never reports back (a stuck disk) gives the operation up }
  WEB_BACKUP_WATCH_MS = 10 * 60 * 1000;

procedure TZSEngine.WebAnswer(Id: Int64; const Answer: AnsiString);
var
  n: LongInt;
begin
  if Id <= 0 then
    Exit;
  n := Length(FWebAnswers);
  SetLength(FWebAnswers, n + 1);
  FWebAnswers[n].Id := Id;
  FWebAnswers[n].Answer := Copy(Answer, 1, 255);
end;

function TZSEngine.TakeWebAnswers(out A: TWebAnswers): Boolean;
begin
  A := FWebAnswers;
  FWebAnswers := nil;
  Result := Length(A) > 0;
end;

{ an operation of the website: refused while another one waits or runs (in the game or from the
  website) or while a save runs; else a backup first, then RunPendingOp. What: what happens, for the
  answer and the console }
function TZSEngine.WebOperation(Kind: LongInt; const Arg: AnsiString; IntArg, IntArg2: LongInt;
  const By, What: AnsiString): AnsiString;
begin
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  if Pending.WaitingBackup or ((Pending.Kind <> OP_NONE) and (MonoMs <= Pending.Expires)) then
    Exit('refused: another operation is running, try again in a minute');
  if DB.SnapshotActive then
    Exit('refused: a save is in progress, try again in a minute');
  ClearPending;
  Pending.Kind := Kind;
  Pending.Arg := Arg;
  Pending.IntArg := IntArg;
  Pending.IntArg2 := IntArg2;
  Pending.AdminSlot := 0;
  Pending.AdminName := By;
  Pending.WebId := FWebDecisionId;
  Pending.Expires := MonoMs + Int64(Max(5, Cfg.AdminConfirmSeconds)) * 1000;
  Pending.WaitingBackup := True;
  Pending.BackupName := BackupFileName('before-' + OpDescription(Kind));
  StartSnapshot(SNAP_PREOP, Pending.BackupName);
  Result := 'ok: a backup first, then ' + What;
  Audit('admin ' + By + ': ' + Copy(Result, 5, MaxInt));
  WriteServer('[ZitroStats] ' + Copy(Result, 5, MaxInt) + ' (website, ' + By + ')');
end;

{ the statistics of map MapName (All: of every map) as /resetmapstats and /resetallmapsstats do
  after /yes. The climb times and runs of the map stay, as with the commands. }
function TZSEngine.WebMapReset(All: Boolean; const MapName, By: AnsiString): AnsiString;
var
  Idx: LongInt;
begin
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  if All then
    Exit(WebOperation(OP_RESET_ALL_MAPS, '', 0, 0, By, 'the statistics of all maps are reset'));
  Idx := DB.FindMap(Trim(MapName), False);
  if Idx < 0 then
    Exit('refused: no statistics of map ' + Copy(Trim(MapName), 1, 64));
  Result := WebOperation(OP_RESET_MAP, DB.Maps[Idx].MapName, 0, 0, By,
    'the statistics of map ' + DB.Maps[Idx].MapName + ' are reset');
end;

{ a backup of this server (a file name the library wrote: zitrostats-*.zsdb in BackupDir, no path) }
function TZSEngine.BackupKnown(const Name: AnsiString): Boolean;
var
  k: LongInt;
  L: TStringList;
begin
  Result := False;
  if (Length(Name) < 16) or (Length(Name) > 120) or (LowerCase(Copy(Name, 1, 11)) <> 'zitrostats-') or
     (LowerCase(ExtractFileExt(Name)) <> '.zsdb') then
    Exit;
  for k := 1 to Length(Name) do
    if not (Name[k] in ['A'..'Z', 'a'..'z', '0'..'9', '.', '_', '-']) then
      Exit;
  L := ListBackups(BackupDir);
  try
    Result := L.IndexOf(Name) >= 0;
  finally
    L.Free;
  end;
end;

function TZSEngine.WebBackupNow(const By: AnsiString): AnsiString;
begin
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  if SnapshotBusy or (BackupAsker >= 0) or (FBackupWebId <> 0) then
    Exit('refused: a save is in progress, try again in a minute');
  { the server console hears it (0), the row gets "done:" with the file (PollResults) }
  BackupAsker := 0;
  FBackupWebId := FWebDecisionId;
  StartSnapshot(SNAP_MANUAL, BackupFileName('manual'));
  Result := 'ok: a backup is being written';
  Audit('admin ' + By + ': a backup is being written (website)');
  WriteServer('[ZitroStats] a backup is being written (website, ' + By + ')');
end;

function TZSEngine.WebRestore(const FileName, By: AnsiString): AnsiString;
var
  Name: AnsiString;
begin
  Name := Trim(FileName);
  if not BackupKnown(Name) then
    Exit('refused: no backup ' + Copy(Name, 1, 80) + ' on this server');
  if (SqlState <> nil) or (Cfg.MySQLEngine = MYSQL_SHARED) then
    Exit('refused: Engine = mysql-shared keeps the statistics in the shared database; restore the database itself');
  if ReadHeaderFormat(StorePath(BackupDir, Name), SNAPSHOT_MAGIC) <> STORE_FORMAT then
    Exit('refused: backup ' + Name + ' was written in another store format, this version cannot restore it');
  Result := WebOperation(OP_RESTORE, Name, 0, 0, By, 'the statistics are replaced with backup ' + Name);
end;

{ the archives of the seasons, removed and numbered again: RemoveEmpty - the archives without a player
  in their tables go; DeleteId - that archive goes (DeleteStart: its start as the website saw it, the
  archive is refused when it is not that one any more). The archives left are numbered from 1 by their
  start, the season running gets the next number. Apply = False only plans. Result: -1 = refused (What
  says why), 0 = nothing to change, 1 = changed (Apply) or to change }
function TZSEngine.SeasonsRework(Apply, RemoveEmpty: Boolean; DeleteId: LongInt; const DeleteStart: AnsiString;
  out What: AnsiString): LongInt;
var
  Keep: TSeasonArchiveArray;
  OldIds: TIntArray;
  k, j, n, Removed, OldCurrent, NewCurrent, Badges, Stale, Touched: LongInt;
  T: TSeasonArchive;
  P: PPlayerProfile;
  Changed: Boolean;

  function NewIdOf(Old: LongInt): LongInt;
  var
    i: LongInt;
  begin
    Result := 0;
    for i := 0 to High(OldIds) do
      if OldIds[i] = Old then
        Exit(i + 1);
  end;

begin
  What := '';
  Keep := nil;
  n := 0;
  Removed := 0;
  for k := 0 to High(DB.Seasons) do
  begin
    if (DeleteId > 0) and (DB.Seasons[k].Id = DeleteId) then
    begin
      if IsoTime(DB.Seasons[k].StartDate) <> Trim(DeleteStart) then
      begin
        What := Format('season %d is not the archive the website showed any more, reload the page', [DeleteId]);
        Exit(-1);
      end;
      Inc(Removed);
      Continue;
    end;
    if RemoveEmpty and (Length(DB.Seasons[k].Entries) = 0) and (Length(DB.Seasons[k].Climb) = 0) then
    begin
      Inc(Removed);
      Continue;
    end;
    SetLength(Keep, n + 1);
    Keep[n] := DB.Seasons[k];
    Inc(n);
  end;
  if (DeleteId > 0) and (Removed = 0) then
  begin
    What := Format('no archived season %d', [DeleteId]);
    Exit(-1);
  end;
  { by their start; two archives of one start keep their order }
  for k := 1 to n - 1 do
  begin
    T := Keep[k];
    j := k - 1;
    while (j >= 0) and ((Keep[j].StartDate > T.StartDate) or
          ((Keep[j].StartDate = T.StartDate) and (Keep[j].Id > T.Id))) do
    begin
      Keep[j + 1] := Keep[j];
      Dec(j);
    end;
    Keep[j + 1] := T;
  end;
  SetLength(OldIds, n);
  Changed := Removed > 0;
  for k := 0 to n - 1 do
  begin
    OldIds[k] := Keep[k].Id;
    if Keep[k].Id <> k + 1 then
      Changed := True;
    Keep[k].Id := k + 1;
  end;
  OldCurrent := DB.Server.SeasonId;
  if OldCurrent > 0 then
    NewCurrent := n + 1
  else
    NewCurrent := 0;
  if NewCurrent <> OldCurrent then
    Changed := True;
  if not Changed then
  begin
    What := 'the seasons are numbered from 1 and no archive is empty: nothing to change';
    Exit(0);
  end;
  Result := 1;
  What := Format('%d archived season(s) removed, the seasons numbered from 1', [Removed]);
  if OldCurrent > 0 then
    What := What + Format(' (the running season %d is season %d now)', [OldCurrent, NewCurrent]);
  if not Apply then
    Exit;
  { the accounts: the numbers of their season and of their badges; a badge of a season that has no
    archive any more goes, and the numbers of a season that is gone count for no season }
  Badges := 0;
  Stale := 0;
  Touched := 0;
  for k := 0 to DB.ProfileCount - 1 do
  begin
    P := DB.Profiles[k];
    if P = nil then
      Continue;
    Changed := False;
    if (OldCurrent > 0) and (P^.SeasonId = OldCurrent) then
    begin
      if NewCurrent <> OldCurrent then
      begin
        P^.SeasonId := NewCurrent;
        Changed := True;
      end;
    end
    else if P^.SeasonId <> 0 then
    begin
      j := NewIdOf(P^.SeasonId);
      if j > 0 then
      begin
        if j <> P^.SeasonId then
        begin
          P^.SeasonId := j;
          Changed := True;
        end;
      end
      else
      begin
        RollSeason(P^, 0);
        Inc(Stale);
        Changed := True;
      end;
    end;
    for j := High(P^.Badges) downto 0 do
    begin
      n := NewIdOf(P^.Badges[j].SeasonId);
      if n = 0 then
      begin
        Delete(P^.Badges, j, 1);
        Inc(Badges);
        Changed := True;
      end
      else if n <> P^.Badges[j].SeasonId then
      begin
        P^.Badges[j].SeasonId := n;
        Changed := True;
      end;
    end;
    if Changed then
    begin
      DB.Touch(k);
      Inc(Touched);
    end;
  end;
  DB.ReplaceSeasons(Keep);
  DB.Server.SeasonId := NewCurrent;
  if NewCurrent > 0 then
    DB.Server.NextSeasonId := NewCurrent + 1
  else
    DB.Server.NextSeasonId := Length(Keep) + 1;
  DB.TouchServer;
  DB.RebuildRanks;
  { the climb board of the season is worked out again under its new number }
  FSeasonCacheId := 0;
  Inc(FClimbScoreGen);
  What := What + Format('; %d account(s) updated', [Touched]);
  if Badges > 0 then
    What := What + Format(', %d badge(s) of removed seasons taken away', [Badges]);
  if Stale > 0 then
    What := What + Format(', %d account(s) with numbers of a removed season set to none', [Stale]);
end;

function TZSEngine.WebSeasonAction(const A, Value, Reason, By: AnsiString): AnsiString;
var
  Id, Plan: LongInt;
  Msg: AnsiString;
begin
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  if (SqlState <> nil) or (Cfg.MySQLEngine = MYSQL_SHARED) then
    Exit('refused: Engine = mysql-shared: the seasons are shared by the servers of the database');
  if A = 'seasonend' then
  begin
    if not Cfg.SeasonsEnabled then
      Exit('refused: [Seasons] Enabled = 0');
    if DB.Server.SeasonId <= 0 then
      Exit('refused: no season is running');
    { the season the website showed: one that ended meanwhile does not end the next one as well }
    Id := StrToIntDef(Trim(Value), 0);
    if Id <= 0 then
      Exit('refused: no season number');
    if Id <> DB.Server.SeasonId then
      Exit(Format('refused: season %d is not the running season (season %d runs now)', [Id, DB.Server.SeasonId]));
    Exit(WebOperation(OP_SEASON_END, '', DB.Server.SeasonId, 0, By,
      Format('season %d ends now and season %d starts', [DB.Server.SeasonId,
      Max(DB.Server.NextSeasonId, DB.Server.SeasonId + 1)])));
  end;
  if A = 'seasonfix' then
  begin
    Plan := SeasonsRework(False, True, 0, '', Msg);
    if Plan <= 0 then
      Exit('refused: ' + Msg);
    Exit(WebOperation(OP_SEASON_FIX, '', 0, 0, By, Msg));
  end;
  { seasondel }
  Id := StrToIntDef(Trim(Value), 0);
  if Id <= 0 then
    Exit('refused: no season number');
  Plan := SeasonsRework(False, False, Id, Reason, Msg);
  if Plan < 0 then
    Exit('refused: ' + Msg);
  Result := WebOperation(OP_SEASON_DELETE, Trim(Reason), Id, 0, By, Msg);
end;

{ a season that began in the future: the clock of the computer was years ahead when it did (a start with a wrong date).
  It would not end for years, and the climb season would be empty until then. A day is left for servers of one
  database in different time zones }
procedure TZSEngine.SeasonStartCheck;
begin
  if FReadOnly or not Cfg.SeasonsEnabled or (DB.Server.SeasonId <= 0) or (DB.Server.SeasonStart <= DB.NowValue + 1) or
     not ((SqlState = nil) or SqlJob(Self, 'season-start', DB.Server.SeasonId)) then
    Exit;
  WriteServer(Format('[ZitroStats] season %d was to begin on %s: the clock of this computer was wrong then. It begins ' +
    'today and ends on %s.', [DB.Server.SeasonId, FormatDateTime('yyyy-mm-dd', DB.Server.SeasonStart),
    FormatDateTime('yyyy-mm-dd', SeasonEndFor(Cfg, DB.NowValue))]));
  DB.Server.SeasonStart := DB.NowValue;
  DB.Server.SeasonEnd := SeasonEndFor(Cfg, DB.NowValue);
  DB.TouchServer;
  FSeasonCacheId := 0;
end;

{ ends the running season now, as its end date would: the archive, its climb board, the webhook and the
  broadcast, then the next season (SeasonPointsReset changes the points of the players online too) }
procedure TZSEngine.RollSeasonNow;
var
  Idx, k, Waiting: LongInt;
  Line: AnsiString;
begin
  if DB.Server.SeasonId > 0 then
  begin
    Waiting := 0;
    Idx := ArchiveSeason(DB, Cfg);
    if (Idx >= 0) and Cfg.ClimbEnabled then
    begin
      DB.Seasons[Idx].Climb := Copy(ClimbSeasonBoard, 0, Cfg.SeasonArchiveTop);
      DB.TouchSeason(Idx);
      Waiting := ClimbSeasonWaiting(DB.Seasons[Idx].StartDate, DB.Seasons[Idx].EndDate);
      if Waiting > 0 then
        NotifyAdmins(Format('[ZitroStats] climb: season %d is over and %d of its runs still wait for a check; approved ' +
          'later, they count in it - /climb_pending', [DB.Seasons[Idx].Id, Waiting]), CLR_WARN);
    end;
    if (Idx >= 0) and not FReadOnly then
      WebhookSeason(Self, Idx);
    if (Idx >= 0) and Cfg.SeasonBroadcast then
    begin
      Broadcast(Format('Season %d is over!', [DB.Seasons[Idx].Id]), CLR_HEADER);
      if Cfg.ClimbEnabled and (Length(DB.Seasons[Idx].Climb) > 0) then
        { a climb server announces the podium of its climb season, as !seasons and !topseason show it }
        for k := 0 to Min(2, High(DB.Seasons[Idx].Climb)) do
          Broadcast(Format('  %d. %s  %.1f climb points', [k + 1, DB.Seasons[Idx].Climb[k].Name,
            DB.Seasons[Idx].Climb[k].Points]), CLR_TOP1)
      else
        for k := 0 to Min(2, High(DB.Seasons[Idx].Entries)) do
        begin
          { Format of FPC has no "+" flag: it printed the name again instead of the points }
          Line := IntToStr(DB.Seasons[Idx].Entries[k].SeasonPoints);
          if DB.Seasons[Idx].Entries[k].SeasonPoints >= 0 then
            Line := '+' + Line;
          Broadcast(Format('  %d. %s  %s pts', [k + 1, DB.Seasons[Idx].Entries[k].Name, Line]), CLR_TOP1);
        end;
      if Waiting > 0 then
        Broadcast(Format('  Runs that still wait for a check: %d - the board may change.', [Waiting]), CLR_HINT);
    end;
  end;
  { SeasonPointsReset = soft or hard changes the points of the players online too }
  NoteSessionPoints;
  StartSeason(DB, Cfg);
  KeepSessionPoints;
  if Cfg.SeasonBroadcast then
    Broadcast(Format('Season %d has started. Standings: !topseason', [DB.Server.SeasonId]), CLR_SUBHEADER);
end;

{ the trash folder of a backup: the replays an operation after it removed (BackupDir/trash-<backup>) }
function TZSEngine.TrashDirOf(const BackupName: AnsiString): AnsiString;
begin
  Result := StorePath(BackupDir, 'trash-' + ChangeFileExt(ExtractFileName(BackupName), ''));
end;

{ the replays of the runs an operation removed go to the trash folder of the backup before it, not away:
  that backup (or an older one with their runs) restored brings them back (RestoreTrash) }
procedure TZSEngine.TrashRemovedReplays(const BackupName: AnsiString);
var
  Gone: TIntArray;
  k: LongInt;
  Dir: AnsiString;
  Job: TStoreJob;
begin
  if (BackupName = '') or (IO = nil) then
    Exit;
  Gone := DB.Climb.TakeRemovedRuns;
  if Length(Gone) = 0 then
    Exit;
  Dir := TrashDirOf(BackupName);
  for k := 0 to High(Gone) do
  begin
    Job := NewJob(sjMoveFile);
    Job.Path := ClimbReplayFile(Gone[k]);
    Job.Data := StorePath(Dir, ExtractFileName(Job.Path));
    IO.Enqueue(Job);
    { the demo cut for the run goes along (<run>.sdm beside <run>.zrep in the trash folder) }
    if (FClimbRunDemoDir <> '') and FileExists(ClimbRunDemoFile(Gone[k])) then
    begin
      Job := NewJob(sjMoveFile);
      Job.Path := ClimbRunDemoFile(Gone[k]);
      Job.Data := StorePath(Dir, ExtractFileName(Job.Path));
      IO.Enqueue(Job);
    end;
    SetLength(FClimbGoneRuns, Length(FClimbGoneRuns) + 1);
    FClimbGoneRuns[High(FClimbGoneRuns)] := Gone[k];
  end;
end;

{ after a restore: the replays of the runs the statistics have again come back from the trash folders -
  the one of the backup restored and the ones of the backups after it (a run a later operation removed is
  in the backup restored as well). A replay whose run is not in the statistics stays in the trash; a file
  that is there again stays. }
procedure TZSEngine.RestoreTrash;
var
  SR: TSearchRec;
  Dirs, L: TStringList;
  d, k, RunId: LongInt;
  Dir: AnsiString;
  Job: TStoreJob;
begin
  if (IO = nil) or (FClimbReplayDir = '') or (BackupDir = '') then
    Exit;
  Dirs := TStringList.Create;
  try
    if FindFirst(StorePath(BackupDir, 'trash-*'), faDirectory, SR) = 0 then
    try
      repeat
        if SR.Attr and faDirectory <> 0 then
          Dirs.Add(SR.Name);
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
    Dirs.Sort;
    for d := 0 to Dirs.Count - 1 do
    begin
      Dir := StorePath(BackupDir, Dirs[d]);
      L := ListFiles(Dir, '*.zrep');
      try
        for k := 0 to L.Count - 1 do
        begin
          RunId := StrToIntDef(ChangeFileExt(L[k], ''), 0);
          if DB.Climb.Run(RunId) = nil then
            Continue;
          Job := NewJob(sjMoveFile);
          Job.Path := StorePath(Dir, L[k]);
          Job.Data := FClimbReplayDir + L[k];
          IO.Enqueue(Job);
          { and its cut demo, when it went along }
          if (FClimbRunDemoDir <> '') and FileExists(StorePath(Dir, IntToStr(RunId) + '.sdm')) then
          begin
            Job := NewJob(sjMoveFile);
            Job.Path := StorePath(Dir, IntToStr(RunId) + '.sdm');
            Job.Data := ClimbRunDemoFile(RunId);
            IO.Enqueue(Job);
          end;
        end;
      finally
        L.Free;
      end;
    end;
  finally
    Dirs.Free;
  end;
end;

{ the list of the backups for the website, written by the IO thread after the jobs before it
  (PollResults keeps it for the copy: zs_server.backups) }
procedure TZSEngine.RequestBackupList;
var
  Job: TStoreJob;
begin
  if (IO = nil) or (BackupDir = '') then
    Exit;
  FBackupsListedMs := MonoMs;
  Job := NewJob(sjListBackups);
  Job.Path := BackupDir;
  Job.Keep := Cfg.BackupDays;
  Job.Data := Format('"auto_days": %d, "auto_keep": %d, "engine": "%s"', [Cfg.AutoBackupDays, Cfg.BackupKeep,
    StoreEngineName]);
  IO.Enqueue(Job);
end;

function TZSEngine.StoreEngineName: AnsiString;
begin
  if FPrimary <> nil then
    Result := 'mysql-primary'
  else if (SqlState <> nil) or (Cfg.MySQLEngine = MYSQL_SHARED) then
    Result := 'mysql-shared'
  else
    Result := 'local';
end;

{ once a day (and after the start) the old backups expire; once an hour the list is written again }
procedure TZSEngine.BackupTimers(Today: LongInt);
var
  Job: TStoreJob;
begin
  if not FReady or FReadOnly or (IO = nil) or (BackupDir = '') then
    Exit;
  if FExpireDay <> Today then
  begin
    FExpireDay := Today;
    Job := NewJob(sjExpireBackups);
    Job.Path := BackupDir;
    Job.Data := DataDir;
    Job.Keep := Cfg.BackupDays;
    IO.Enqueue(Job);
    RequestBackupList;
  end
  else if (FBackupsListedMs = 0) or (MonoMs - FBackupsListedMs >= 3600000) then
    RequestBackupList;
end;

{ a backup before an operation that never came back gives the operation up (the row hears it) }
procedure TZSEngine.WatchPendingBackup;
begin
  if not Pending.WaitingBackup or (MonoMs <= Pending.Expires + WEB_BACKUP_WATCH_MS) or DB.SnapshotActive then
    Exit;
  NotifyAdmins('[ZitroStats] The backup before the operation did not finish, the operation was cancelled.', CLR_BAD);
  Audit('admin ' + Pending.AdminName + ': ' + OpDescription(Pending.Kind) +
    ' cancelled, the backup before it did not finish');
  WebAnswer(Pending.WebId, 'failed: the backup before the operation did not finish, nothing was changed');
  ClearPending;
end;

{ the game stops: an operation of the website still waiting for the backup before it does not run }
procedure TZSEngine.WebOperationStop;
begin
  if (Pending.WebId <= 0) or not Pending.WaitingBackup then
    Exit;
  WebAnswer(Pending.WebId, 'failed: the game stopped, nothing was changed');
  ClearPending;
end;

{ the actions of the tab "Server data"; Handled = False: no such action (a decision of [Climb]) }
function TZSEngine.WebServerAction(const A, MapName, Value, Reason, By: AnsiString; out Handled: Boolean): AnsiString;
var
  Id, Idx, Days: LongInt;
begin
  Handled := True;
  if (A = 'mapreset') or (A = 'mapsreset') then
    Exit(WebMapReset(A = 'mapsreset', MapName, By));
  if A = 'playerreset' then
  begin
    Id := StrToIntDef(Trim(Value), 0);
    Idx := DB.IndexOfId(Id);
    if (Id <= 0) or not DB.Valid(Idx) then
      Exit('refused: no account #' + Copy(Trim(Value), 1, 12));
    if FReadOnly or (Writer = nil) then
      Exit('refused: the database is read-only');
    Exit(WebOperation(OP_RESET_PLAYER, '', Id, 0, By,
      Format('the statistics of #%d %s are reset', [Id, DB.Profiles[Idx]^.ActiveName])));
  end;
  if A = 'playersreset' then
    Exit(WebOperation(OP_RESET_ALL_PLAYERS, '', 0, 0, By, 'the statistics of all players are reset'));
  if A = 'serverreset' then
    Exit(WebOperation(OP_RESET_SERVER, '', 0, 0, By, 'the server statistics are reset'));
  if A = 'removeolder' then
  begin
    Days := StrToIntDef(Trim(Value), 0);
    if (Days < 30) or (Days > 3650) then
      Exit('refused: the days must be 30-3650');
    Exit(WebOperation(OP_REMOVE_OLDER, '', Days, 0, By,
      Format('the accounts inactive for %d days are removed', [Days])));
  end;
  if A = 'backupnow' then
    Exit(WebBackupNow(By));
  if A = 'restore' then
    Exit(WebRestore(Reason, By));
  if (A = 'seasonfix') or (A = 'seasondel') or (A = 'seasonend') then
    Exit(WebSeasonAction(A, Value, Reason, By));
  if A = 'merge' then
    Exit(WebMerge(Value, By, MapName = 'known'));
  if (A = 'accountback') or (A = 'accountkeep') then
    Exit(WebAccountClaim(A = 'accountback', Value, By));
  if A = 'accounttold' then
    Exit(WebAccountTold(Value));
  Handled := False;
  Result := '';
end;

{ what an admin decided about a report that somebody took an account over (/stolen; the website's Admin -> Lost
  accounts). Value "<account>:<key of the report>". Give: the account goes to the player of the report, the code of
  the report is its password on every linked server (TIdentityManager.ReturnAccount); else the game forgets the report
  and everything stays as it is. Nothing of the statistics changes, so no backup is needed before it. }
function TZSEngine.WebAccountClaim(Give: Boolean; const Value, By: AnsiString): AnsiString;
var
  P, Id, Idx: LongInt;
  Key, Why: AnsiString;
begin
  P := Pos(':', Value);
  Id := StrToIntDef(Trim(Copy(Value, 1, P - 1)), 0);
  Key := LowerCase(Trim(Copy(Value, P + 1, 16)));
  Idx := DB.IndexOfId(Id);
  if (P = 0) or (Id <= 0) or not DB.Valid(Idx) then
    Exit('refused: no account #' + IntToStr(Max(0, Id)));
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  if not Give then
  begin
    Identity.ForgetClaim(Key);
    Audit(Format('admin %s: the report %s about account #%d (%s) was turned down', [By, Key, Id, DB.Profiles[Idx]^.ActiveName]));
    Exit('done: the report is closed');
  end;
  if not Identity.ReturnAccount(Idx, Key, Why) then
    Exit('refused: ' + Why);
  Why := Format('the account #%d %s was given back', [Id, DB.Profiles[Idx]^.ActiveName]);
  Audit(Format('admin %s: %s (report %s)', [By, Why, Key]));
  NotifyAdmins('[ZitroStats] ' + Why + '.', CLR_GOOD);
  Result := 'done: ' + Why;
end;

{ the player of a report told the rest on the website, and chose the account it is about where the game did not know it:
  it waits for an admin now, for CLAIM_DAYS instead of CLAIM_SILENT_DAYS. Value as in WebAccountClaim, with ":own" after it
  when the account the report was sent from is the player's too. }
function TZSEngine.WebAccountTold(const Value: AnsiString): AnsiString;
var
  P: LongInt;
  Why: AnsiString;
begin
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  P := Pos(':', Value);
  if Identity.ClaimTold(DB.IndexOfId(StrToIntDef(Trim(Copy(Value, 1, P - 1)), 0)), LowerCase(Trim(Copy(Value, P + 1, 16))), Why,
     Copy(Value, P + 17, 4) = ':own') then
    Result := 'done: the report waits for an admin'
  else
    Result := 'refused: ' + Why;
end;

{ two accounts in one, as /zs_merge does after /yes, with the backup before it: the admins' "Merge accounts"
  (Admin -> Server data) and a player who moves an account without Steam to his Steam account (the website checks
  the password of the old account; Known: it knows his network from that account since [Accounts] NewComputerDays, else
  a new password waits as long). Value "<#from>><#into>"; the merged account keeps the identity of #into, so a
  Steam account never goes into one without Steam, and #from must not be playing (RunPendingOp checks it again). }
function TZSEngine.WebMerge(const Value, By: AnsiString; Known: Boolean): AnsiString;
var
  P, FromId, IntoId, Src, Dst: LongInt;
  Why: AnsiString;
begin
  P := Pos('>', Value);
  if P = 0 then
    Exit('refused: two accounts are needed');
  FromId := StrToIntDef(Trim(Copy(Value, 1, P - 1)), 0);
  IntoId := StrToIntDef(Trim(Copy(Value, P + 1, 12)), 0);
  Src := DB.IndexOfId(FromId);
  Dst := DB.IndexOfId(IntoId);
  if (FromId <= 0) or not DB.Valid(Src) then
    Exit('refused: no account #' + IntToStr(Max(0, FromId)));
  if (IntoId <= 0) or not DB.Valid(Dst) then
    Exit('refused: no account #' + IntToStr(Max(0, IntoId)));
  if Src = Dst then
    Exit('refused: the same account twice');
  if FReadOnly or (Writer = nil) then
    Exit('refused: the database is read-only');
  if IsRealSteam(DB.Profiles[Src]^.ActiveSteam) and not IsRealSteam(DB.Profiles[Dst]^.ActiveSteam) then
    Exit(Format('refused: #%d is a Steam account and #%d is not', [FromId, IntoId]));
  if Identity.PlayedBy(FromId) > 0 then
    Exit(Format('refused: #%d is playing now', [FromId]));
  { ClimbWebDecision puts "web:" before the name of whoever asked }
  if Copy(By, 1, 11) = 'web:player:' then
  begin
    Why := Identity.MoveRefused(Src, Known);
    if Why <> '' then
      Exit('refused: ' + Why);
  end;
  Result := WebOperation(OP_MERGE, '', FromId, IntoId, By, Format('account #%d %s is merged into #%d %s',
    [FromId, DB.Profiles[Src]^.ActiveName, IntoId, DB.Profiles[Dst]^.ActiveName]));
end;

{ ---------------- the tab "Game settings" (zs_setedit, zs_settings_requests) ----------------
  The website shows the keys of SETTINGS_ALLOWED as the parser reads settings.ini now (zs_server.settings,
  with the hash of the file) and asks for changes; the library checks them (the allowed keys and their
  limits, the hash: a file changed in between refuses, a trial load of the changed file by the parser
  itself), keeps the old file (BackupDir/settings-*.ini), replaces the file at once and loads it as
  /zs_reload does. }

const
  { the keys for the website are built again at least this often: a change within the same second that
    keeps the size of the file is not seen by its time and size }
  SETTINGS_REBUILD_MS = 5 * 60 * 1000;

function SettingsFileStamp(const Path: AnsiString): AnsiString;
begin
  Result := IntToStr(FileAge(Path)) + ':' + IntToStr(FileSizeOf(Path));
end;

{ the game loaded settings.ini (the start, /zs_reload): the hash tells the website whether the file it
  shows is the one the game runs with; the keys are built again for the next pass }
procedure TZSEngine.SettingsLoaded;
var
  Text: AnsiString;
begin
  if ReadWholeFile(ScriptDir + 'settings.ini', Text, SETTINGS_MAX_BYTES) then
    FSettingsLoadedHash := SettingsHash(Text)
  else
    FSettingsLoadedHash := '';
  FSettingsStamp := '';
  StaffSettings;
end;

function TZSEngine.SettingsJsonNow: AnsiString;
var
  Path, Text, Again: AnsiString;
  C: TZSConfig;
  W: TStringList;
  Tries: LongInt;
begin
  Path := ScriptDir + 'settings.ini';
  if (FSettingsStamp <> '') and (FSettingsStamp = SettingsFileStamp(Path)) and
     (MonoMs - FSettingsBuiltMs < SETTINGS_REBUILD_MS) then
    Exit(FSettingsJson);
  FSettingsStamp := SettingsFileStamp(Path);
  FSettingsBuiltMs := MonoMs;
  FSettingsJson := '';
  W := TStringList.Create;
  try
    for Tries := 1 to 3 do
    begin
      if not ReadWholeFile(Path, Text, SETTINGS_MAX_BYTES) then
        Break;
      SetConfigDefaults(C);
      W.Clear;
      if not LoadConfigFile(Path, C, W) then
        Break;
      { the parser read this text, not a file changed in between }
      if ReadWholeFile(Path, Again, SETTINGS_MAX_BYTES) and (Again = Text) then
      begin
        FSettingsJson := SettingsJson(Text, C, W.Count, '"active": ' +
          BoolToStr(SettingsHash(Text) = FSettingsLoadedHash, 'true', 'false'));
        Break;
      end;
    end;
  finally
    W.Free;
  end;
  Result := FSettingsJson;
end;

{ what the parser of the library makes of Text: a file only the owner of the server reads (in BackupDir,
  with the copies of settings.ini), read by LoadConfigFile as /zs_reload reads settings.ini }
function TZSEngine.SettingsTrial(const Text: AnsiString; out C: TZSConfig; Warnings: TStrings): Boolean;
var
  Tmp: AnsiString;
begin
  SetConfigDefaults(C);
  Warnings.Clear;
  Tmp := StorePath(BackupDir, 'settings-check.tmp');
  Result := WritePrivateFile(Tmp, Text) and LoadConfigFile(Tmp, C, Warnings);
  SysUtils.DeleteFile(Tmp);
end;

{ the name of the copy of settings.ini before a change (settings-yyyymmdd-hhnnss[-n].ini) }
function TZSEngine.SettingsCopyPath: AnsiString;
var
  Stamp: AnsiString;
  n: LongInt;
begin
  Stamp := FormatDateTime('yyyymmdd-hhnnss', Now);
  Result := StorePath(BackupDir, 'settings-' + Stamp + '.ini');
  n := 2;
  while FileExists(Result) and (n < 100) do
  begin
    Result := StorePath(BackupDir, 'settings-' + Stamp + '-' + IntToStr(n) + '.ini');
    Inc(n);
  end;
end;

function TZSEngine.WebSettingsRequest(const Admin, Hash, Payload: AnsiString; out Changes: AnsiString): AnsiString;
var
  Path, Text, NewText, Again, Why, CopyPath, Who, Name, OldV, NewV, Want, Unused: AnsiString;
  Ch: TSetChanges;
  Cur, Next: TZSConfig;
  WOld, WNew: TStringList;
  OldSet, NewSet: array of Boolean;
  Ev: TZSEvent;
  k, Idx: LongInt;

  function Shown(const V: AnsiString; IsSet: Boolean): AnsiString;
  begin
    Result := V;
    if not IsSet then
      Result := Result + ' (default)';
  end;

begin
  Changes := '';
  Who := SanitizeText(Admin, 64);
  if Who = '' then
    Who := 'website';
  Path := ScriptDir + 'settings.ini';
  if BackupDir = '' then
    Exit('failed: [Database] BackupPath is empty, the old file could not be kept; nothing was changed');
  if not ReadWholeFile(Path, Text, SETTINGS_MAX_BYTES) then
    Exit('failed: settings.ini cannot be read on the game server');
  if not SameText(Trim(Hash), SettingsHash(Text)) then
  begin
    { the website gets the file as it is now with the next pass }
    FSettingsStamp := '';
    Exit('refused: settings.ini was changed on the game server after the website read it; load the page again ' +
      'and repeat the change');
  end;
  WOld := TStringList.Create;
  WNew := TStringList.Create;
  try
    if not SettingsTrial(Text, Cur, WOld) then
      Exit('failed: settings.ini could not be checked (BackupPath is not writable?); nothing was changed');
    if not ParseSettingChanges(Payload, Cur.ClimbEnabled, Ch, Why) then
      Exit('refused: ' + Why);
    { such a file is not read in SourceCodepage, in which the change comes }
    if Copy(Text, 1, 3) = #$EF#$BB#$BF then
      for k := 0 to High(Ch) do
        for Idx := 1 to Length(Ch[k].Value) do
          if Ch[k].Value[Idx] > #127 then
            Exit('refused: settings.ini begins with a byte order mark, letters outside ASCII would be read wrong; save ' +
              'it without the mark in the code page of SourceCodepage first');
    NewText := SettingsApplyText(Text, Ch);
    if NewText = Text then
      Exit('refused: nothing to change, settings.ini already says so');
    if not SettingsTrial(NewText, Next, WNew) then
      Exit('failed: the changed file could not be checked; nothing was changed');
    { a line the parser would not use that was not there before: the change made it }
    for k := 0 to WNew.Count - 1 do
      if WOld.IndexOf(WNew[k]) < 0 then
        Exit('refused: ' + Copy(WNew[k], 1, 200));
    { every key reads as asked (another line of the file could still set it) }
    for k := 0 to High(Ch) do
    begin
      Idx := Ch[k].Index;
      if Ch[k].Remove then
        Want := SETTINGS_ALLOWED[Idx].Def
      else
        Want := Ch[k].Value;
      NewV := SettingValue(Next, Idx);
      if not SettingSame(Idx, NewV, Want) then
        Exit(Format('refused: [%s] %s would read as "%s", not "%s"', [SETTINGS_ALLOWED[Idx].Section,
          SETTINGS_ALLOWED[Idx].Key, Copy(NewV, 1, 60), Copy(Want, 1, 60)]));
    end;
    { the old file first: BackupDir, expires with the backups (never the newest ones) }
    CopyPath := SettingsCopyPath;
    if not WritePrivateFile(CopyPath, Text) then
      Exit('failed: the copy of settings.ini could not be written to ' + BackupDir + '; nothing was changed');
    if not ReadWholeFile(Path, Again, SETTINGS_MAX_BYTES) or (Again <> Text) then
    begin
      FSettingsStamp := '';
      Exit('refused: settings.ini was changed on the game server meanwhile; load the page again and repeat the change');
    end;
    if not ReplaceKeepingRights(Path, NewText) then
      Exit('failed: settings.ini could not be written (the rights of the file or of its folder); nothing was changed');
    SetLength(OldSet, Length(SETTINGS_ALLOWED));
    SetLength(NewSet, Length(SETTINGS_ALLOWED));
    SettingsSetInFile(Text, OldSet);
    SettingsSetInFile(NewText, NewSet);
    for k := 0 to High(Ch) do
    begin
      Idx := Ch[k].Index;
      Name := SETTINGS_ALLOWED[Idx].Section + '.' + SETTINGS_ALLOWED[Idx].Key;
      OldV := SettingValue(Cur, Idx);
      NewV := SettingValue(Next, Idx);
      if Changes <> '' then
        Changes := Changes + ', ';
      Changes := Changes + JsonStr(Name) + ': {"old": ' + JsonStr(OldV) + ', "old_set": ' +
        BoolToStr(OldSet[Idx], 'true', 'false') + ', "new": ' + JsonStr(NewV) + ', "new_set": ' +
        BoolToStr(NewSet[Idx], 'true', 'false') + '}';
      Audit(Format('website: %s set [%s] %s: %s -> %s', [Who, SETTINGS_ALLOWED[Idx].Section, SETTINGS_ALLOWED[Idx].Key,
        Shown(OldV, OldSet[Idx]), Shown(NewV, NewSet[Idx])]));
    end;
    Changes := '{' + Changes + '}';
    NotifyAdmins(Format('[ZitroStats] %s changed %d setting(s) of settings.ini on the website.', [Who, Length(Ch)]),
      CLR_HINT);
    { in use at once, as after /zs_reload }
    Ev := NewEvent(zeReloadConfig);
    EvReloadConfig(Ev);
    RequestBackupList;
    { a wrong limit of the file keeps the values in use before (KeepLimits) }
    Unused := '';
    for k := 0 to High(Ch) do
    begin
      Idx := Ch[k].Index;
      if not SettingSame(Idx, SettingValue(Cfg, Idx), SettingValue(Next, Idx)) or
        (Cfg.FightLogPaused and (SETTINGS_ALLOWED[Idx].Section = 'FightLog')) then
        Unused := Unused + ', ' + SETTINGS_ALLOWED[Idx].Section + '.' + SETTINGS_ALLOWED[Idx].Key;
    end;
    if FSettingsLoadedHash <> SettingsHash(NewText) then
      Result := Format('done: %d setting(s) written (the old file: %s), but the game did not load them: /zs_reload',
        [Length(Ch), ExtractFileName(CopyPath)])
    else if Unused <> '' then
      Result := Format('done: %d setting(s) written (the old file: %s), but not in use until the wrong line of ' +
        'settings.ini is corrected (%s): %s', [Length(Ch), ExtractFileName(CopyPath), Cfg.LimitErrors, Copy(Unused, 3, MaxInt)])
    else
      Result := Format('done: %d setting(s) changed and loaded (the old file: %s)', [Length(Ch),
        ExtractFileName(CopyPath)]);
  finally
    WOld.Free;
    WNew.Free;
  end;
end;
