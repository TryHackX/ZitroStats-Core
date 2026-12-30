{ zs_engine_timers.inc - what the engine does by the clock: the timers, the journal, the snapshots, the backups
  (part of zs_engine) }

{ Every step on its own: an error that repeats in one of them stops none of the others - the
  journal (PersistenceTimers) is written whatever happens before it. }
procedure TZSEngine.Timers;
var
  NowMs: Int64;
begin
  NowMs := MonoMs;
  DB.SetNow(Now);
  if NowMs - FLastSecondMs >= 1000 then
  begin
    FLastSecondMs := NowMs;
    try
      Identity.Tick;
    except
      on Ex: Exception do
        ReportError('timers (identity)', Ex);
    end;
    try
      WallSecond;
    except
      on Ex: Exception do
        ReportError('timers (second)', Ex);
    end;
    if (FErrorKeys <> nil) and (NowMs - FErrorWindowMs > 60000) then
      ErrorSummary;
  end;
  try
    WatchersPass;
  except
    on Ex: Exception do
      ReportError('timers (watchers)', Ex);
  end;
  try
    PollResults;
  except
    on Ex: Exception do
      ReportError('timers (results)', Ex);
  end;
  try
    PollWebCommands(NowMs);
  except
    on Ex: Exception do
      ReportError('timers (website commands)', Ex);
  end;
  try
    MapVoteTimers(NowMs);
  except
    on Ex: Exception do
      ReportError('timers (map vote)', Ex);
  end;
  try
    ClimbTimers(NowMs);
  except
    on Ex: Exception do
      ReportError('timers (climb)', Ex);
  end;
  if not FReadOnly and (Writer <> nil) then
    try
      PersistenceTimers(NowMs);
    except
      on Ex: Exception do
        ReportError('timers (journal)', Ex);
    end;
  { a read-only engine holds data it may not save; exporting it could overwrite the files of the
    server that owns the data }
  if not FReadOnly then
  begin
    try
      ExportTick(Self, NowMs);
    except
      on Ex: Exception do
        ReportError('timers (export)', Ex);
    end;
    try
      MirrorTick(Self, NowMs);
    except
      on Ex: Exception do
        ReportError('timers (mirror)', Ex);
    end;
    if SqlState <> nil then
      try
        SqlTick(Self, NowMs);
      except
        on Ex: Exception do
          ReportError('timers (mysql)', Ex);
      end;
  end;
end;

procedure TZSEngine.WallSecond;
var
  Rep: TBalanceReport;
  H, M, S, MS: Word;
  Today: LongInt;
  NowMs: Int64;
  Line: AnsiString;

  { a big line above the HUD for the admin who has to answer /yes or /no; it fades by itself }
  procedure ConfirmCountdown(const Text: AnsiString);
  var
    A: TZSAction;
  begin
    if not SlotValid(Pending.AdminSlot) or not Live[Pending.AdminSlot].Human then
      Exit;
    A := NewAction(ACT_BIGTEXT, Pending.AdminSlot, CLR_WARN, Text);
    A.P1 := Cfg.HudLayer + 1;
    A.P2 := Cfg.HudX;
    A.P3 := Max(0, Cfg.HudY - 26);
    A.F1 := Cfg.HudScale;
    A.F2 := TICKS_PER_SECOND + TICKS_PER_SECOND div 3;
    EmitAction(A);
  end;

begin
  NowMs := MonoMs;
  DecodeTime(Now, H, M, S, MS);
  Today := DayKey(Now);
  if (Pending.Kind <> OP_NONE) and not Pending.WaitingBackup then
    if MonoMs > Pending.Expires then
    begin
      { a confirmation nobody answered must not keep a new password in memory }
      Say(Pending.AdminSlot, 'The time to confirm is over, nothing was changed.', CLR_WARN);
      ClearPending;
    end
    else
      ConfirmCountdown(Format('Confirm: /yes <password> or /no  (%d s)', [Max(1, (Pending.Expires - MonoMs + 999) div 1000)]));
  TellNotSaved;
  { a backup before an operation that never finished; the backups that expire, their list }
  WatchPendingBackup;
  BackupTimers(Today);
  VisitsTrim(Today);
  ClimbReplaysTrim(Today);
  { the archive and the next season (also the website's "end the season now", RollSeasonNow), before the daily
    balance: a balance due on the first day of the season (BalanceHour 0, or a start after a break) charges the new
    season and leaves the archived one as it ended }
  SeasonStartCheck;
  ClimbSeasonRemind;
  if not FReadOnly and SeasonDue(DB, Cfg) and
     ((SqlState = nil) or SqlJob(Self, 'season', DB.Server.SeasonId)) then
    RollSeasonNow;
  { with one database for several servers only one of them does it (zs_sqldb) }
  if (DB.Server.LastBalanceDay <> Today) and (H >= Cfg.BalanceHour) and FReady and not FReadOnly and
     ((SqlState = nil) or SqlJob(Self, 'balance', Today)) then
  begin
    DB.Server.LastBalanceDay := Today;
    DB.TouchServer;
    DailyMaintenance(DB, Cfg, Rep);
    { kept up to date even while the tiers are shown instead of the leagues }
    UpdateLeagues(DB, Cfg);
    ScanForSuspects;
    Line := Format('daily balance (%s): %d accounts, %d active, %d inactive, protection used %d, collected %d, paid %d to %d; check points +%d -%d',
      [Cfg.InactivityMode, Rep.Accounts, Rep.Active, Rep.Inactive, Rep.ProtectionUsed, Rep.Collected, Rep.Paid,
       Rep.Recipients, Rep.CheckPaid, Rep.CheckTaken]);
    if Rep.CheckForced > 0 then
      Line := Line + Format(', %d of it from the least active accounts after the surplus waited %d days ' +
        '(CheckPointsMaxWaitDays)', [Rep.CheckForced, Rep.CheckWaitDays]);
    if Rep.CheckWaiting > 0 then
    begin
      Line := Line + Format(' (%d more is left over, waiting %d day(s): it is taken from inactive accounts without ' +
        'protection days, a little every day', [Rep.CheckWaiting, Rep.CheckWaitDays]);
      if Cfg.CheckPointsMaxWaitDays > 0 then
        Line := Line + Format(', and after %d days from the least active accounts', [Cfg.CheckPointsMaxWaitDays]);
      Line := Line + ')';
    end;
    if Rep.MatrixPruned > 0 then
      Line := Line + Format('; %d player-on-map records removed ([Matrix] MatrixPruneDays %d, MatrixMapPruneDays %d)',
        [Rep.MatrixPruned, Cfg.MatrixPruneDays, Cfg.MatrixMapPruneDays]);
    WriteServer('[ZitroStats] ' + Line);
    AppendLog('balance.log', Line);
    if DB.HideAfterDays > 0 then
      DB.RebuildRanks;
  end;

  if (Cfg.InfoBroadcastSeconds > 0) and (Trim(Cfg.InfoBroadcastText) <> '') and
     (NowMs - FLastInfoMs >= Int64(Cfg.InfoBroadcastSeconds) * 1000) then
  begin
    FLastInfoMs := NowMs;
    if HumansOnline > 0 then
      Broadcast(Cfg.InfoBroadcastText, CLR_HINT);
  end;
end;

function TZSEngine.SnapshotBusy: Boolean;
begin
  Result := (Writer = nil) or DB.SnapshotActive or (Pending.WaitingBackup);
end;

procedure TZSEngine.StartSnapshot(Tag: LongInt; const BackupPath: AnsiString);
begin
  if (Writer = nil) or FReadOnly or DB.SnapshotActive then
    Exit;
  FSnapTag := Tag;
  FSnapBackupPath := BackupPath;
  try
    DB.BeginSnapshot(Writer);
  except
    on Ex: Exception do
    begin
      { the SQL queue did not take what goes before it (a full disk) }
      DB.AbortSnapshot(Writer);
      SnapshotFailed(Tag, Ex.Message);
      raise;
    end;
  end;
  FLastSnapshotMs := MonoMs;
  FSnapshotAgeMs := 0;
end;

function TZSEngine.BackupFileName(const Reason: AnsiString): AnsiString;
var
  Stamp: AnsiString;
begin
  { two backups in one second (two /zs_backup, an automatic and a manual one) get numbers: the file of
    the first may not be written yet, so the name is told apart here, not on the disk alone }
  Stamp := FormatDateTime('yyyymmdd-hhnnss', Now);
  if Stamp = FBackupStamp then
    Inc(FBackupSeq)
  else
  begin
    FBackupStamp := Stamp;
    FBackupSeq := 1;
  end;
  Result := StorePath(BackupDir, 'zitrostats-' + Stamp + '-' + Reason + '.zsdb');
  while (FBackupSeq > 1) or FileExists(Result) do
  begin
    if FBackupSeq < 2 then
      FBackupSeq := 2;
    Result := StorePath(BackupDir, 'zitrostats-' + Stamp + '-' + IntToStr(FBackupSeq) + '-' + Reason + '.zsdb');
    if not FileExists(Result) then
      Break;
    Inc(FBackupSeq);
  end;
end;

{ starts the automatic backup when it is due. A date of the last one more than a day ahead (the clock was
  wrong) would stop the backups, and the snapshots they write, for good: a backup is due then }
function TZSEngine.AutoBackup: Boolean;
begin
  Result := (Cfg.AutoBackupDays > 0) and not FBackupInFlight and
    ((Now - DB.Server.LastAutoBackup >= Cfg.AutoBackupDays) or (DB.Server.LastAutoBackup > Now + 1));
  if not Result then
    Exit;
  { the date is stored once the IO thread confirms the file; until then no second backup }
  FBackupInFlight := True;
  StartSnapshot(SNAP_BACKUP, BackupFileName('auto'));
end;

procedure TZSEngine.PersistenceTimers(NowMs: Int64);
var
  Shared: Boolean;
begin
  if DB.SnapshotActive then
  begin
    if IO.PendingBytes < SNAPSHOT_IO_HIGH_WATER then
      if DB.ContinueSnapshot(Writer, SNAPSHOT_BUDGET) then
      begin
        { the accounts written first have changed since: the changes go in before it is closed }
        try
          DB.FlushJournal(Writer, True);
        except
          on Ex: Exception do
          begin
            Writer.AbortSnapshot;
            SnapshotFailed(FSnapTag, Ex.Message);
            raise;
          end;
        end;
        Writer.CommitSnapshot(FSnapTag, FSnapBackupPath);
      end;
  end;

  if NowMs - FLastFlushMs >= Int64(Max(1, Cfg.JournalFlushSeconds)) * 1000 then
  begin
    Shared := (FPrimary<>nil) or (NowMs - FLastSharedFlushMs >= 60000);
    { the times are set first: a flush that fails (a full disk) keeps its records and is tried
      again after the same pause, not on every pass of the timers }
    FLastFlushMs := NowMs;
    if Shared then
      FLastSharedFlushMs := NowMs;
    DB.FlushJournal(Writer, Shared);
  end;

  if DB.SnapshotActive or (NowMs < FSnapRetryMs) then
    Exit;
  if FPrimary<>nil then begin
    if FPrimary.Status<>FPrimaryError then begin
      FPrimaryError:=FPrimary.Status;
      if FPrimaryError<>'' then WriteServer('[ZitroStats] SQL queue pending: '+FPrimaryError)
      else WriteServer('[ZitroStats] SQL queue synchronized');
    end;
    { the automatic backups are written in mysql-primary too (a file of this server, as the backups before an
      operation): without them a quiet month would leave no backup at all }
    AutoBackup;
    Exit;
  end;
  if AutoBackup then
    Exit;
  { a restored state whose snapshot failed is written again (once a minute, FSnapRetryMs), also on a quiet server
    whose journal stays empty }
  if FRestoreUnsaved then
    StartSnapshot(SNAP_RESTORED, '')
  { what a failed journal write lost is in memory only, also when the next journal works again }
  else if FDiskBehind then
    StartSnapshot(SNAP_ROUTINE, '')
  else if (Writer.JournalBytes >= Int64(Max(1, Cfg.CompactJournalMB)) * 1024 * 1024) or
          ((Writer.JournalBytes > 0) and (NowMs - FLastSnapshotMs >= Int64(Max(5, Cfg.CompactIntervalMinutes)) * 60000)) then
    StartSnapshot(SNAP_ROUTINE, '');
end;

{ a snapshot that is not on the disk and will not be: who waits for it hears why, the next one is tried in a minute }
procedure TZSEngine.SnapshotFailed(Tag: LongInt; const Why: AnsiString);
begin
  FSnapRetryMs := MonoMs + SnapRetryMs;
  if Tag = SNAP_BACKUP then
    FBackupInFlight := False;
  if Tag = SNAP_RESTORED then
  begin
    { the restored state is in memory, not on the disk: a restart now would start from the state
      before the restore. The routine snapshot tries again; the website hears the truth meanwhile. }
    if not FRestoreUnsaved then
      NotifyAdmins('[ZitroStats] The restored database could not be saved (' + Why + '): it is used ' +
        'until a restart, the next snapshot tries again.', CLR_BAD);
    WebAnswer(FRestoreWebId, 'failed: ' + FRestoreWhat + ', but it could not be saved (' + Why +
      '): the game uses it until a restart and tries to save it again');
    FRestoreWebId := 0;
    FRestoreSaving := False;
    FRestoreUnsaved := True;
  end;
  if (Tag = SNAP_MANUAL) and (BackupAsker >= 0) then
  begin
    if BackupAsker > 0 then
      Say(BackupAsker, '[ZitroStats] The backup failed: ' + Why, CLR_BAD);
    BackupAsker := -1;
    WebAnswer(FBackupWebId, 'failed: the backup failed: ' + Why);
    FBackupWebId := 0;
  end;
  if (Tag = SNAP_PREOP) and Pending.WaitingBackup then
  begin
    NotifyAdmins('[ZitroStats] The backup failed, the operation was cancelled.', CLR_BAD);
    Audit('admin ' + Pending.AdminName + ': ' + OpDescription(Pending.Kind) + ' cancelled, the backup failed: ' + Why);
    WebAnswer(Pending.WebId, 'failed: the backup failed (' + Why + '), nothing was changed');
    ClearPending;
  end;
end;

procedure TZSEngine.PollResults;
var
  SaveIndex: LongInt;
  R: TStoreResult;
  SR: TServiceResult;
  Job: TStoreJob;
  Idx: LongInt;
begin
  if IO <> nil then
    while IO.PollResult(R) do
    begin
      if R.Kind = sjSnapshotCommit then
      begin
        if R.Tag = SNAP_BACKUP then
          FBackupInFlight := False;
        if R.Ok then
        begin
          FDiskBehind := False;
          case R.Tag of
            SNAP_BACKUP, SNAP_MANUAL, SNAP_PREOP:
              begin
                WriteServer('[ZitroStats] backup saved: ' + R.Message);
                if (R.Tag = SNAP_MANUAL) and (BackupAsker > 0) then
                  Say(BackupAsker, Format('[ZitroStats] Backup saved: %s (%d KB, %d accounts).',
                    [ExtractFileName(R.Message), R.Bytes div 1024, DB.LiveProfiles]), CLR_GOOD);
                if R.Tag = SNAP_MANUAL then
                begin
                  BackupAsker := -1;
                  { the website asked for it }
                  WebAnswer(FBackupWebId, 'done: backup saved: ' + ExtractFileName(R.Message));
                  FBackupWebId := 0;
                end;
                RequestBackupList;
                if R.Tag = SNAP_BACKUP then
                begin
                  DB.Server.LastAutoBackup := Now;
                  DB.TouchServer;
                  { only automatic backups rotate; manual and pre-operation backups stay. BackupKeep 0: the
                    setting is wrong and nothing rotates until it is fixed }
                  if Cfg.BackupKeep > 0 then
                  begin
                    Job := NewJob(sjPruneBackups);
                    Job.Path := BackupDir;
                    Job.Keep := Cfg.BackupKeep;
                    IO.Enqueue(Job);
                  end;
                end;
                { the backup of the operation that waits: a late one of an operation given up is not it }
                if (R.Tag = SNAP_PREOP) and Pending.WaitingBackup and
                   SameText(ExtractFileName(R.Message), ExtractFileName(Pending.BackupName)) then
                  RunPendingOpGuarded;
              end;
            SNAP_RESTORED:
              begin
                NotifyAdmins('[ZitroStats] restored database saved.', CLR_GOOD);
                { the website hears "done" only now }
                WebAnswer(FRestoreWebId, 'done: ' + FRestoreWhat + ', saved');
                FRestoreWebId := 0;
                FRestoreSaving := False;
                FRestoreUnsaved := False;
              end;
          end;
        end
        else
        begin
          WriteServer('[ZitroStats] ERROR: snapshot failed: ' + R.Message);
          SnapshotFailed(R.Tag, R.Message);
        end;
      end
      else if (R.Kind = sjWriteFile) and (R.Tag = TAG_EXPORT) then
      begin
        { /zs_export: every file that was asked for is written, or says why not }
        if R.Ok then
        begin
          if ExportAsker >= 0 then
            Say(ExportAsker, Format('[ZitroStats] Export written: %s (%d KB).', [R.Message, R.Bytes div 1024]),
              CLR_GOOD);
        end
        else
        begin
          WriteServer('[ZitroStats] storage: ' + R.Message);
          if ExportAsker > 0 then
            Say(ExportAsker, '[ZitroStats] The export failed: ' + R.Message, CLR_BAD);
        end;
      end
      else if (R.Kind = sjNotify) and (R.Tag = TAG_EXPORT_DONE) then
        ExportAsker := -1
      { the backups that expired ([Database] BackupDays), the list of the backups for the website }
      else if (R.Kind = sjExpireBackups) and R.Ok then
      begin
        if R.Message <> '' then
        begin
          Audit(Format('backups expired after %d days: %s', [Cfg.BackupDays, R.Message]));
          WriteServer(Format('[ZitroStats] backups older than %d days removed: %s', [Cfg.BackupDays, R.Message]));
        end;
      end
      else if (R.Kind = sjListBackups) and R.Ok then
        FBackupsJson := R.Message
      else if (R.Kind = sjNotify) and (R.Tag = TAG_SAVE) then
      begin
        { /zs_save: everything before this mark has been written }
        if Length(SaveRequests) > 0 then
        begin
          if SaveRequests[0].Asker >= 0 then
            if SaveRequests[0].Failed then
              Say(SaveRequests[0].Asker, '[ZitroStats] Some changes could not be saved. See the server console and retry /zs_save.', CLR_BAD)
            else
              Say(SaveRequests[0].Asker, '[ZitroStats] All changes are written.', CLR_GOOD);
          Delete(SaveRequests, 0, 1);
        end;
      end
      { the replay of a climb run (tag -RunId, ClimbOnTape): a write that failed takes the replay back }
      else if (R.Kind = sjWriteFile) and (R.Tag < 0) then
      begin
        if not R.Ok then
          ClimbReplayNotWritten(-R.Tag, R.Message);
      end
      else if R.Tag = TAG_VISITS then
      begin
        if not FVisitLogBad then
          WriteServer('[ZitroStats] short visits: ' + R.Message);
        FVisitLogBad := True;
      end
      else if not R.Ok then
      begin
        if R.Kind = sjAppend then
          for SaveIndex := 0 to High(SaveRequests) do
            SaveRequests[SaveIndex].Failed := True;
        WriteServer('[ZitroStats] storage: ' + R.Message);
        if (R.Kind = sjAppend) and (FPrimary = nil) then
          FDiskBehind := True;
        { a journal that cannot be written holds no change until the next snapshot, so write one
          now, at most one attempt per minute }
        if (R.Kind = sjAppend) and not FReadOnly and (Writer <> nil) and not DB.SnapshotActive and
           (MonoMs >= FSnapRetryMs) then
        begin
          FSnapRetryMs := MonoMs + SnapRetryMs;
          WriteServer('[ZitroStats] the journal failed, writing a full snapshot instead.');
          StartSnapshot(SNAP_ROUTINE, '');
        end;
      end;
    end;
  if Service <> nil then
    while Service.PollResult(SR) do
    begin
      Identity.HandleServiceResult(SR);
      { /zs_setpass: the new password counts from here, once its hash is made and stored }
      if (SR.Kind = svHash) and (SR.Op = AUTH_ADMINSET) then
      begin
        Idx := DB.IndexOfId(SR.ProfileId);
        if SR.Ok and DB.Valid(Idx) and (SR.Hash <> '') and (DB.Profiles[Idx]^.PassHash = SR.Hash) then
          NotifyAdmins(Format('[ZitroStats] password of #%d %s was changed.', [SR.ProfileId,
            DB.Profiles[Idx]^.ActiveName]), CLR_GOOD)
        else
        begin
          Audit(Format('account #%d: the password set by an admin could not be stored', [SR.ProfileId]));
          NotifyAdmins(Format('[ZitroStats] password of #%d was not changed: the account is gone or its hash ' +
            'failed.', [SR.ProfileId]), CLR_BAD);
        end;
      end;
    end;
end;
