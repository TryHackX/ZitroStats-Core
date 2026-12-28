{ zs_engine_load.inc - loading the statistics: the files, damaged ones, the newest backup, the files of older versions
  (part of zs_engine) }

{ <LogPath>not-saved.txt is there, with the reason, as long as nothing is saved: the monitor of the website reads it }
procedure TZSEngine.NoteNotSaved;
var
  Path: AnsiString;
begin
  if LogDir = '' then
    Exit;
  Path := StorePath(LogDir, 'not-saved.txt');
  if FReadOnly then
    WriteFileAtomic(Path, LoadMessage + LineEnding)
  else
  begin
    SysUtils.DeleteFile(Path);
    { while settings.ini could not be read LogPath was the built-in one }
    SysUtils.DeleteFile(ResolvePath('logs/zitrostats/not-saved.txt'));
  end;
end;

{ once to every admin who comes, or becomes one: nothing is saved, and why }
procedure TZSEngine.TellNotSaved;
var
  S: LongInt;
begin
  if not FReadOnly then
    Exit;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and Live[S].Admin and not Extra[S].NotSavedTold then
    begin
      Extra[S].NotSavedTold := True;
      Say(S, 'Nothing is saved: ' + LoadMessage, CLR_BAD);
      Say(S, 'Correct it and restart the server; the console says more.', CLR_BAD);
    end;
end;

{ ZS_Shutdown came while the data loads (a /recompile in the first seconds after the start): the load
  stops between its steps, and what it read so far is never written or sent anywhere - the engine is
  read-only from here on. }
function TZSEngine.StopLoading: Boolean;
begin
  Result := FStopping;
  if Result and not FLoadAborted then
  begin
    FLoadAborted := True;
    FReadOnly := True;
    LoadMessage := 'loading was stopped by the shutdown';
  end;
end;

function TZSEngine.LoadPause: Boolean;
var
  Retry: LongInt;
begin
  LeaveCriticalSection(StateLock);
  try
    for Retry := 1 to 30 do
    begin
      if FStopping then
        Break;
      Sleep(100);
    end;
  finally
    EnterCriticalSection(StateLock);
  end;
  ReportShedEvents;
  Result := not StopLoading;
end;

const
  { the events wait in memory while the worker cannot take them (Engine = mysql-primary waits for its
    database at the start; an operation that holds the state). A 32-bit game process must not run out of memory
    for them: over the first limit the high-volume events (samples, shots) are dropped and counted, over the
    second everything but what keeps the players, their teams, the map and the admins right. An event takes
    about 180 bytes: the first limit is about 35 MB (a stall of minutes on a full server; the 100010 samples
    of test_engine_lifecycle all stay), a full queue about 90 MB. What the website shows live is about 1.5 KB an
    event and worth nothing a second later: it goes first, over EVENTS_WEB_LIMIT, and is no loss to count. }
  EVENTS_WEB_LIMIT = 2000;
  EVENTS_SOFT_LIMIT = 200000;
  EVENTS_HARD_LIMIT = 500000;

{ the console hears of events PushEvent dropped over the limits of the queue (on the worker, never on
  the game thread): once when it starts and again for every further 10000 }
procedure TZSEngine.ReportShedEvents;
var
  Shed: LongInt;
begin
  Shed := InterlockedCompareExchange(FEventsShed, 0, 0);
  if (Shed = 0) or ((FShedReported > 0) and (Shed - FShedReported < 10000)) then
    Exit;
  FShedReported := Shed;
  WriteServer(Format('[ZitroStats] WARNING: %d events dropped so far: %d waited in memory while the statistics ' +
    'could not take them (see the database messages above)', [Shed, FEvents.Pending]));
  Audit(Format('events: %d dropped over the queue limit (%d / %d)', [Shed, EVENTS_SOFT_LIMIT, EVENTS_HARD_LIMIT]));
end;

procedure TZSEngine.LoadData;
var
  St: TStoreState;
  Info: TStoreLoadInfo;
  Res: TStoreLoadResult;
  L: TStringList;
  k: LongInt;
  Migrated: Boolean;
  SR: TSearchRec;
  QueueDir: AnsiString;
  LastError: AnsiString;
  Since: Int64;
begin
  LastError:='';
  if StopLoading then
    Exit;
  EnsureDir(DataDir);
  if LogDir <> '' then
    EnsureDir(LogDir);
  { it is not known where the statistics belong: the files are read to show what they hold, but nothing is saved,
    imported or replaced by a backup }
  if Cfg.NoSave <> '' then
  begin
    FReadOnly := True;
    LoadMessage := Cfg.NoSave;
    WriteServer('[ZitroStats] ERROR: ' + LoadMessage + '. Statistics are NOT saved: correct settings.ini (or its ' +
      'rights) and restart the server.');
  end;
  IO := TStoreIO.Create(DataDir, Cfg.SnapshotFile, Cfg.JournalFile);
  { the server before this one may be ending still. mysql-primary waits for the folder as long as for its database:
    without either there is nothing to show }
  if (IO.LockError <> '') and not FReadOnly then
  begin
    WriteServer('[ZitroStats] WARNING: ' + IO.LockError + '. ZitroStats waits for it; until then nothing is loaded ' +
      'and nothing is saved.');
    Since := MonoMs;
    repeat
      if not LoadPause then
        Exit;
      FreeAndNil(IO);
      IO := TStoreIO.Create(DataDir, Cfg.SnapshotFile, Cfg.JournalFile);
    until (IO.LockError = '') or ((Cfg.MySQLEngine <> MYSQL_PRIMARY) and (MonoMs - Since >= DataLockWaitMs));
    if IO.LockError <> '' then
    begin
      FReadOnly := True;
      LoadMessage := IO.LockError;
      WriteServer('[ZitroStats] ERROR: ' + IO.LockError + ' - statistics are NOT saved');
    end;
  end;

  if (Cfg.MySQLEngine = MYSQL_PRIMARY) and (Cfg.NoSave = '') then begin
    repeat
      FPrimary:=TPrimaryStore.Create(DataDir,Cfg);
      try
        FPrimary.Open(St,DataDir,Cfg,@FStopping);
        Break;
      except on Ex:Exception do begin
        ClearStoreState(St); FreeAndNil(FPrimary);
        if not FStopping and (LastError<>Ex.Message) then begin
          LastError:=Ex.Message;
          WriteServer('[ZitroStats] Waiting for authoritative SQL: '+LastError);
        end;
      end; end;
    until not LoadPause;
    if StopLoading then begin ClearStoreState(St); Exit; end;
    DB.TakeState(St);
    repeat
      try Identity.OpenDirectory(FPrimary.StoreEpoch); Break;
      except on Ex:Exception do begin
        if LastError<>Ex.Message then begin
          LastError:=Ex.Message;
          WriteServer('[ZitroStats] Waiting for the shared account directory: '+LastError);
        end;
      end; end;
    until not LoadPause;
    if StopLoading then Exit;
    Writer:=TStoreWriter.Create(IO,StoreHighestGen(DataDir,Cfg.SnapshotFile,Cfg.JournalFile));
    Writer.JournalSink:=@FPrimary.Queue;
    WriteServer(Format('[ZitroStats] SQL ServerID %d loaded %d profiles and %d maps',[Cfg.MySQLServerID,DB.LiveProfiles,DB.MapCount]));
  end else begin
  Migrated := False;
  Res := StoreLoad(DataDir, Cfg.SnapshotFile, Cfg.JournalFile, St, Info);
  FLoadInfo := Info;
  L := TStringList.Create;
  try
    L.Text := Info.Messages;
    for k := 0 to L.Count - 1 do
      if Trim(L[k]) <> '' then
        WriteServer('[ZitroStats] storage: ' + L[k]);
  finally
    L.Free;
  end;
  if StopLoading then
    Exit;

  case Res of
    slLoaded:
      begin
        DB.TakeState(St);
        WriteServer(Format('[ZitroStats] %d accounts, %d maps loaded (snapshot %d + %d journal records)',
          [DB.LiveProfiles, DB.MapCount, Int64(Info.SnapshotGen), Info.JournalRecords]));
        { a date more than a day ahead (the clock was wrong when it was written) makes the next
          routine snapshot due }
        if Info.SnapshotCreated > Now + 1 then
          FSnapshotAgeMs := Int64(3650) * 86400000
        else if Info.SnapshotCreated > 0 then
          FSnapshotAgeMs := Round(EnsureRange(Now - Info.SnapshotCreated, 0.0, 3650.0) * 86400000.0);
      end;
    slEmpty:
      if not Info.NewerFormat and not StopLoading and (Cfg.NoSave = '') then
        Migrated := MigrateLegacy(St);
    slFailed:
      begin
        FReadOnly := True;
        FLoadFailed := (Cfg.NoSave = '') and (Info.Unread = '');
        if FLoadFailed then
          LoadMessage := 'the database could not be read';
        if Info.Unread = '' then
          WriteServer('[ZitroStats] ERROR: the database in ' + DataDir +
            ' could not be read. Statistics are NOT saved until it is repaired or restored.');
        if FLoadFailed and Cfg.RestoreOnDamage and (IO.LockError = '') and not Info.NewerFormat and not StopLoading and
           AutoRestoreBackup then
        begin
          FReadOnly := False;
          FLoadFailed := False;
        end
        else if FLoadFailed and not Info.NewerFormat then
          WriteServer('[ZitroStats] an admin can load a backup with /zs_backups and /zs_restore <file>.');
      end;
  end;
  { a file that is there and cannot be opened is not damaged: no backup takes its place, and nothing is saved over
    what it holds }
  if Info.Unread <> '' then
  begin
    FReadOnly := True;
    if Cfg.NoSave = '' then
      LoadMessage := 'cannot open ' + Info.Unread + ' in the data folder';
    WriteServer('[ZitroStats] ERROR: cannot open ' + Info.Unread + ' in ' + DataDir + ' (its rights, or another ' +
      'program holds it). Statistics are NOT saved: correct it and restart the server.');
  end;
  { a database of a newer ZitroStats is never overwritten or replaced by a backup of this older
    library, whatever else could be read: the statistics stay off until the newer one runs }
  if Info.NewerFormat then
  begin
    FReadOnly := True;
    if Cfg.NoSave = '' then
      LoadMessage := 'the database was written by a newer ZitroStats';
    WriteServer('[ZitroStats] ERROR: the database in ' + DataDir + ' was written by a newer ZitroStats. ' +
      'Statistics are NOT saved: use main.pas and zitrostats_dll of that release.');
  end;
  { A data folder that ran with Engine = mysql-primary keeps its statistics in SQL: the files here
    are the last backup made then (without one, they are from before), and what would be saved on top of
    them now would be lost again on the way back to SQL. The statistics stay off until Engine is
    mysql-primary again, or the queue folder is renamed to go back to these files on purpose. }
  if not FReadOnly then
  begin
    QueueDir := '';
    if FindFirst(IncludeTrailingPathDelimiter(DataDir) + 'sql-queue-*', faDirectory, SR) = 0 then
    try
      repeat
        if (SR.Attr and faDirectory <> 0) and
           FileExists(IncludeTrailingPathDelimiter(DataDir) + SR.Name + PathDelim + 'origin') then
          QueueDir := IncludeTrailingPathDelimiter(DataDir) + SR.Name;
      until (QueueDir <> '') or (FindNext(SR) <> 0);
    finally
      FindClose(SR);
    end;
    if QueueDir <> '' then
    begin
      FReadOnly := True;
      LoadMessage := 'this data folder ran with Engine = mysql-primary';
      WriteServer('[ZitroStats] ERROR: ' + QueueDir + ' shows that this server ran with Engine = ' +
        'mysql-primary: its statistics are in SQL and the files here are as old as its last backup. Statistics are ' +
        'NOT saved. Set Engine = mysql-primary again, or rename that folder to go back to these files on purpose.');
    end;
  end;

  if StopLoading then
    Exit;
  if not FReadOnly and (Writer = nil) then
  begin
    KeepBadFiles(Info);
    { the journals replayed after the snapshot count towards CompactJournalMB as if this run had
      written them (their headers aside) }
    Writer := TStoreWriter.Create(IO, Info.MaxGen, Info.JournalBytes - Int64(Info.JournalFiles) * STORE_HEADER_SIZE);
    if Migrated or (Res = slEmpty) then
    begin
      { store the imported or fresh database before the first change }
      DB.BeginSnapshot(Writer);
      while not DB.ContinueSnapshot(Writer, MaxInt) do ;
      Writer.CommitSnapshot(SNAP_ROUTINE, '');
    end;
  end;

  { Engine = mysql: the shared database replaces what the files hold, and the files keep a copy }
  if StopLoading then
    Exit;
  if (Cfg.MySQLEngine = MYSQL_SHARED) and not FReadOnly and (Writer <> nil) then
    if SqlStart(Self) then
      StartSnapshot(SNAP_ROUTINE, '');
  end;
  LoadSuspects;
  BalLoadHistory;
  UpdateLeagues(DB, Cfg);
  if SeasonDue(DB, Cfg) and (DB.Server.SeasonId <= 0) and (SqlState = nil) then
    StartSeason(DB, Cfg);
end;

{ the files with records the state lacks (they do not decode, or stand behind a damaged place): the next snapshots leave
  those out and the journals go, so the files are copied aside first. Once: a restart before the next snapshot finds
  the same files again }
procedure TZSEngine.KeepBadFiles(const Info: TStoreLoadInfo);
var
  Bad, Copies: TStringList;
  i, k: LongInt;
  Names, Lost: AnsiString;
begin
  if Info.BadFiles = '' then
    Exit;
  Names := '';
  Lost := '';
  Bad := TStringList.Create;
  try
    Bad.Text := Info.BadFiles;
    for i := 0 to Bad.Count - 1 do
    begin
      Names := Names + ' ' + ExtractFileName(Bad[i]);
      Copies := ListFiles(DataDir, ExtractFileName(Bad[i]) + '.damaged-*');
      k := Copies.Count - 1;
      while (k >= 0) and (FileSizeOf(StorePath(DataDir, Copies[k])) <> FileSizeOf(Bad[i])) do
        Dec(k);
      Copies.Free;
      if (k < 0) and not CopyFileDurable(Bad[i], Bad[i] + '.damaged-' + FormatDateTime('yyyymmdd-hhnnss', Now)) then
        Lost := Lost + ' ' + ExtractFileName(Bad[i]);
    end;
  finally
    Bad.Free;
  end;
  Names := 'damaged data were left out, in' + Names;
  if Info.BadRecords > 0 then
    Names := Names + Format(' (%d record(s))', [Info.BadRecords]);
  if Lost = '' then
    Names := Names + '; the files are kept as *.damaged-<date>'
  else
    Names := Names + '; NOT kept as *.damaged-<date>:' + Lost;
  WriteServer('[ZitroStats] WARNING: ' + Names);
  Audit('load: ' + Names);
end;

{ Files that could not be read are renamed, never deleted, so they can still be repaired or examined after the
  server has continued from a backup, and Backup takes the place of the snapshot at once: a crash before the next
  snapshot is on the disk must not leave a folder that looks like a new server's. The damaged snapshot goes last, when
  the copy lies ready as .tmp - which a start reads as well. }
procedure TZSEngine.ArchiveDamagedFiles(const Backup: AnsiString);
var
  L: TStringList;
  k, c: LongInt;
  Stamp, Path, Base, Ext, Name, Gen, Failed: AnsiString;
  Journal, Ready: Boolean;
begin
  Stamp := '.damaged-' + FormatDateTime('yyyymmdd-hhnnss', Now);
  { a file another program holds open cannot be renamed: it is named in the console, and the
    store never empties or replays such a journal }
  Failed := '';
  Path := StorePath(DataDir, Cfg.SnapshotFile);
  if FileExists(Path + '.prev') and not RenameFile(Path + '.prev', Path + '.prev' + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path + '.prev');
  if FileExists(Path + '.tmp') and not RenameFile(Path + '.tmp', Path + '.tmp' + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path + '.tmp');
  { Engine = mysql: what waited for the shared database belonged to those files }
  Path := StorePath(DataDir, ChangeFileExt(Cfg.SnapshotFile, '.shared'));
  if FileExists(Path) and not RenameFile(Path, Path + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path);
  { Journals are named <base>.<generation><extension> (JournalFileName in zs_store), and only they
    are renamed: <base>.* alone also takes the lock file this server holds (zitrostats.lock -
    renamed on Linux, it lets a second server lock the same folder) and the files renamed above. }
  Ext := ExtractFileExt(Cfg.JournalFile);
  if Ext = '' then
    Ext := '.journal';
  Base := ChangeFileExt(ExtractFileName(Cfg.JournalFile), '');
  L := ListFiles(DataDir, Base + '.*' + Ext);
  Ready := True;
  try
    for k := 0 to L.Count - 1 do
    begin
      Name := L[k];
      Gen := Copy(Name, Length(Base) + 2, Length(Name) - Length(Base) - 1 - Length(Ext));
      Journal := (Gen <> '') and SameText(Copy(Name, 1, Length(Base) + 1), Base + '.') and
        SameText(Copy(Name, Length(Name) - Length(Ext) + 1, Length(Ext)), Ext);
      for c := 1 to Length(Gen) do
        if not (Gen[c] in ['0'..'9']) then
          Journal := False;
      if Journal then
        if not RenameFile(StorePath(DataDir, Name), StorePath(DataDir, Name) + Stamp) then
        begin
          Failed := Failed + ' ' + Name;
          { the next start would replay it over the backup }
          Ready := False;
        end;
    end;
  finally
    L.Free;
  end;
  Path := StorePath(DataDir, Cfg.SnapshotFile);
  Ready := Ready and CopyFileDurable(Backup, Path + '.tmp');
  if FileExists(Path) and not RenameFile(Path, Path + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path)
  else if Ready then
    ReplaceFile(Path + '.tmp', Path);
  WriteServer('[ZitroStats] the unreadable files were renamed to *' + Stamp);
  if Failed <> '' then
    WriteServer('[ZitroStats] WARNING: could not rename (held open by another program?):' + Failed);
end;

{ a backup takes the place of a database that could not be read: the numbers given out since that backup are never given
  out again (replays, fights and the rows of the website carry them). The damaged files told some of them; the rest is
  covered by a margin }
procedure TZSEngine.SkipNumbers(var S: TServerRecords);
const
  MARGIN = 1000;
begin
  S.NextProfileID := Max(S.NextProfileID, FLoadInfo.NextProfile) + MARGIN;
  S.NextMapID := Max(S.NextMapID, FLoadInfo.NextMap) + MARGIN;
  S.ClimbNextRun := Max(S.ClimbNextRun, FLoadInfo.NextRun) + MARGIN;
end;

{ Newest backup first: the first one that reads completely becomes the live database. }
function TZSEngine.AutoRestoreBackup: Boolean;
var
  L: TStringList;
  St: TStoreState;
  Info: TStoreLoadInfo;
  k: LongInt;
begin
  Result := False;
  L := ListBackups(BackupDir);
  try
    for k := L.Count - 1 downto 0 do
    begin
      if not StoreLoadFile(StorePath(BackupDir, L[k]), St, Info) then
      begin
        WriteServer('[ZitroStats] backup ' + L[k] + ' cannot be read either, trying an older one.');
        Continue;
      end;
      ArchiveDamagedFiles(StorePath(BackupDir, L[k]));
      SkipNumbers(St.Server);
      DB.TakeState(St);
      { the raised numbers go into the journal, before the snapshot }
      DB.TouchServer;
      { above the number of the backup too: a start reads the snapshot with the highest one first }
      Writer := TStoreWriter.Create(IO, Max(Int64(FLoadInfo.MaxGen), Int64(Info.SnapshotGen)));
      DB.BeginSnapshot(Writer);
      while not DB.ContinueSnapshot(Writer, MaxInt) do ;
      Writer.CommitSnapshot(SNAP_ROUTINE, '');
      LoadMessage := 'the damaged database was replaced by backup ' + L[k];
      WriteServer(Format('[ZitroStats] %d accounts restored from backup %s, statistics are saved again.',
        [DB.LiveProfiles, L[k]]));
      if Info.BadRecords > 0 then
      begin
        WriteServer(Format('[ZitroStats] WARNING: %d damaged record(s) of that backup were left out.', [Info.BadRecords]));
        Audit(Format('load: %d damaged record(s) of backup %s were left out', [Info.BadRecords, L[k]]));
      end;
      Exit(True);
    end;
  finally
    L.Free;
  end;
end;

function TZSEngine.MigrateLegacy(var St: TStoreState): Boolean;
var
  Path, Err: AnsiString;
  Profiles: TProfilePtrArray;
  Maps: TMapProfileArray;
  Count, Version, NextId, Reassigned, NextMap, k: LongInt;
  Phantoms: Int64;
  Imported: Boolean;
begin
  Result := False;
  ClearStoreState(St);

  Path := ResolvePath(Cfg.LegacyAccountsBin);
  if FileExists(Path) then
  begin
    if not LegacyLoadAccountsBin(Path, Profiles, Count, Version, Err) then
    begin
      FReadOnly := True;
      LoadMessage := Err;
      WriteServer('[ZitroStats] ERROR: import of ' + Path + ' failed: ' + Err +
        '. Nothing was written; fix or remove the file and restart.');
      DB.TakeState(St);
      Exit;
    end;
    if Err <> '' then
      WriteServer('[ZitroStats] import: ' + Err);
    WriteServer(Format('[ZitroStats] imported %d accounts from %s (format v%d)', [Count, Path, Version]));
  end
  else
  begin
    Path := ResolvePath(Cfg.LegacyAccountsDb);
    if FileExists(Path) then
    begin
      if not LegacyImportAccountsDb(Path, Profiles, Count, Err) then
      begin
        FReadOnly := True;
        LoadMessage := Err;
        WriteServer('[ZitroStats] ERROR: import of ' + Path + ' failed: ' + Err);
        DB.TakeState(St);
        Exit;
      end;
      { an import that worked may still say what it left out ("trailing lines ignored") }
      if Err <> '' then
        WriteServer('[ZitroStats] import: ' + Err);
      WriteServer(Format('[ZitroStats] imported %d accounts from %s', [Count, Path]));
    end
    else
      Count := 0;
  end;
  if Count > 0 then
  begin
    LegacyAssignProfileIds(Profiles, Count, NextId, Reassigned);
    if Reassigned > 0 then
      WriteServer(Format('[ZitroStats] import: %d duplicate or invalid account ids replaced', [Reassigned]));
    St.Profiles := Profiles;
    St.ProfileCount := Count;
    St.Server.NextProfileID := NextId;
    Result := True;
  end;

  Path := ResolvePath(Cfg.LegacyMapsBin);
  Count := 0;
  { a maps file that is there but cannot be read stops the import as the accounts file does: with no maps
    the first snapshot would end the migration for good, and the repaired file would never be read }
  if not FileExists(Path) then
    Path := ResolvePath(Cfg.LegacyMapsDb);
  if FileExists(Path) then
  begin
    if SameFileName(Path, ResolvePath(Cfg.LegacyMapsBin)) then
      Imported := LegacyLoadMapsBin(Path, Maps, Count, Version, Err)
    else
      Imported := LegacyImportMapsDb(Path, Maps, Count, Err);
    if not Imported then
    begin
      FReadOnly := True;
      LoadMessage := Err;
      WriteServer('[ZitroStats] ERROR: import of ' + Path + ' failed: ' + Err +
        '. Nothing was written; fix or remove the file and restart.');
      ClearStoreState(St);
      DB.TakeState(St);
      Exit(False);
    end;
    if Err <> '' then
      WriteServer('[ZitroStats] import: ' + Err);
    WriteServer(Format('[ZitroStats] imported %d maps from %s', [Count, Path]));
  end;
  if Count > 0 then
  begin
    LegacyAssignMapIds(Maps, Count, NextMap, Reassigned);
    St.Maps := Maps;
    St.MapCount := Count;
    St.Server.NextMapID := NextMap;
    for k := 0 to Count - 1 do
      St.Maps[k].LoadCount := St.Maps[k].ActiveMapPlays;
    Result := True;
  end;

  Path := ResolvePath(Cfg.LegacyServerRecords);
  if LegacyImportServerRecords(Path, St.Server, Phantoms) then
  begin
    WriteServer(Format('[ZitroStats] imported server records from %s (%d double-counted matchups removed)',
      [Path, Phantoms]));
    Result := True;
  end;
  DB.TakeState(St);
end;
