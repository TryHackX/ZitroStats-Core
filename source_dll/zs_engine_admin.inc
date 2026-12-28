{ zs_engine_admin.inc - commands, admin operations, HUD and the developer API (part of zs_engine) }

function FindProfileArg(DB: TStatsDB; const Arg: AnsiString): LongInt;
var
  C: TIntArray;
  k: LongInt;
begin
  Result := -1;
  if Arg = '' then
    Exit;
  if Arg[1] = '#' then
    Exit(DB.IndexOfId(StrToIntDef(Copy(Arg, 2, MaxInt), 0)));
  if StrToIntDef(Arg, 0) > 0 then
  begin
    Result := DB.IndexOfId(StrToIntDef(Arg, 0));
    if Result >= 0 then
      Exit;
  end;
  C := DB.IndexesOfName(Arg);
  for k := 0 to High(C) do
    if DB.Valid(C[k]) and ((Result < 0) or (DB.Profiles[C[k]]^.LastPlayedTime > DB.Profiles[Result]^.LastPlayedTime)) then
      Result := C[k];
end;

function AdminLabel(E: TZSEngine; Slot: LongInt): AnsiString;
begin
  if E.SlotValid(Slot) then
    Result := E.Live[Slot].Name
  else
    Result := 'console';
end;

function OpDescription(Kind: LongInt): AnsiString;
begin
  case Kind of
    OP_RESET_ALL_PLAYERS: Result := 'reset-all-players';
    OP_RESET_ALL_MAPS: Result := 'reset-all-maps';
    OP_RESET_PLAYER: Result := 'reset-player';
    OP_RESET_MAP: Result := 'reset-map';
    OP_RESET_SERVER: Result := 'reset-server';
    OP_REMOVE_OLDER: Result := 'remove-inactive';
    OP_RESTORE: Result := 'restore';
    OP_MERGE: Result := 'merge';
    OP_UNREGISTER: Result := 'unregister';
    OP_SETPASS: Result := 'set-password';
    OP_FIXPOINTS: Result := 'fix-points';
    OP_SEASON_FIX: Result := 'season-fix';
    OP_SEASON_DELETE: Result := 'season-delete';
    OP_SEASON_END: Result := 'season-end';
    else Result := 'operation';
  end;
end;

const
  FIX_NO_DATE = 'A server repaired before 6.2 has no date of it: do not run apply there again.';

{ one audit.log line per admin command: who, from which address and what; passwords never }
function AdminCommandLine(E: TZSEngine; Slot, Src: LongInt; const W: TStringArray): AnsiString;
const
  SOURCES: array[0..2] of AnsiString = ('chat', 'command', 'console');
var
  Cmd, Who: AnsiString;
  k, Idx: LongInt;
begin
  Cmd := LowerCase(W[0]);
  if (Cmd <> '') and (Cmd[1] in ['/', '!']) then
    Delete(Cmd, 1, 1);
  if Src = SRC_CONSOLE then
    Who := 'console'
  else
  begin
    Who := Format('%s (IP %s', [E.Live[Slot].Name, E.Identity.Slots[Slot].IP]);
    Idx := E.Identity.ProfileIndex(Slot);
    if E.DB.Valid(Idx) then
      Who := Who + Format(', account #%d', [E.DB.Profiles[Idx]^.ID]);
    Who := Who + ')';
  end;
  Result := Format('admin command via %s by %s: /%s', [SOURCES[EnsureRange(Src, 0, 2)], Who, Cmd]);
  if IsSoldatAdminCommand(Cmd) then
    Result := Result + ' (Soldat)';
  for k := 1 to High(W) do
    if k >= AuditHiddenFrom(Cmd) then
    begin
      Result := Result + ' ***';
      Break;
    end
    else
      Result := Result + ' ' + W[k];
end;

procedure TZSEngine.EvCommand(var E: TZSEvent);
var
  S, Src, k: LongInt;
  W: TStringArray;
  Admin: Boolean;
  NowMs: Int64;
  Bare: AnsiString;
begin
  S := E.Slot;
  Src := E.I[0];
  if Src = SRC_SAY then
  begin
    WebChatLine(S, E.S1);
    Exit;
  end;
  Admin := (E.I[1] <> 0) or (Src = SRC_CONSOLE);
  W := SplitWords(E.S1);
  if Length(W) = 0 then
    Exit;
  { old spellings such as /zs-status or /zsstatus reach the same command }
  W[0] := NormalizeCommand(W[0]);
  try
    { a Soldat admin command: the server runs it, only the audit line is left to write }
    if E.I[2] <> 0 then
    begin
      if Src = SRC_CONSOLE then
        S := 0;
      if Admin and ((S = 0) or (SlotValid(S) and Live[S].Human)) then
        Audit(AdminCommandLine(Self, S, Src, W));
      { the server is about to read another weapons file: the reload times follow it }
      Bare := LowerCase(W[0]);
      if Copy(Bare, 1, 1) = '/' then
        Delete(Bare, 1, 1);
      if Admin and (Bare = 'loadwep') then
        NoteLoadWeapons(W);
      Exit;
    end;
    if Src = SRC_CONSOLE then
      S := 0
    else
    begin
      if not SlotValid(S) or not Live[S].Human then
        Exit;
      Live[S].Admin := Admin;
      NowMs := MonoMs;
      if NowMs - Extra[S].CmdWindowMs >= 1000 then
      begin
        Extra[S].CmdWindowMs := NowMs;
        Extra[S].CmdCount := 0;
      end;
      Inc(Extra[S].CmdCount);
      if Extra[S].CmdCount > Max(1, Cfg.CommandsPerSecond) then
      begin
        if Extra[S].CmdCount = Max(1, Cfg.CommandsPerSecond) + 1 then
          Say(S, 'Too many commands, slow down.', CLR_WARN);
        Exit;
      end;
      { the answers to the player's last commands still wait for the game thread: a new one waits
        for them, so a crowd asking for long lists cannot fill the output (ZSC-02) }
      if FSlotText[S] >= SLOT_TEXT_WAIT then
      begin
        Say(S, 'Wait a moment - your last answers are still being sent.', CLR_WARN);
        Exit;
      end;
    end;
    { a password or an address given now would be gone after the restart }
    if (S > 0) and FReadOnly and (Src <> SRC_CHAT) and (Pos(' ' + StringReplace(LowerCase(W[0]), '/', '', []) + ' ',
      ' register changepass setemail verifyemail forgotpass resetpass removemypass ') > 0) then
    begin
      Say(S, 'Accounts cannot be changed now: the server saves nothing at the moment.', CLR_WARN);
      Exit;
    end;
    if (S > 0) and Identity.HandleCommand(S, W, Src = SRC_CHAT) then
      Exit;
    if Admin and IsAdminCommand(W[0]) then
      Audit(AdminCommandLine(Self, S, Src, W));
    if Admin and AdminCommand(S, W, Src) then
      Exit;
    ExecuteCommand(Self, S, W, Src, Admin);
  finally
    for k := 0 to High(W) do
      WipeString(W[k]);
  end;
end;

procedure TZSEngine.EvReloadConfig(var E: TZSEvent);
var
  NewCfg: TZSConfig;
  k: LongInt;
  WasMarked: Boolean;
begin
  SetConfigDefaults(NewCfg);
  Warnings.Clear;
  if not LoadConfigFile(ScriptDir + 'settings.ini', NewCfg, Warnings) then
  begin
    NotifyAdmins('[ZitroStats] settings.ini could not be read, the old settings stay active.', CLR_BAD);
    Exit;
  end;
  NewCfg.ScriptDir := ScriptDir;
  Bal.RefDone := False;
  Bal.Dirty := True;
  if (ResolvePath(NewCfg.DataPath) <> ResolvePath(Cfg.DataPath)) or (NewCfg.SnapshotFile <> Cfg.SnapshotFile) or
     (NewCfg.JournalFile <> Cfg.JournalFile) then
  begin
    NotifyAdmins('[ZitroStats] data paths changed: restart the server to use them.', CLR_WARN);
    NewCfg.DataPath := Cfg.DataPath;
    NewCfg.SnapshotFile := Cfg.SnapshotFile;
    NewCfg.JournalFile := Cfg.JournalFile;
  end;
  if NewCfg.MySQLWrong <> '' then
  begin
    NotifyAdmins('[ZitroStats] ' + NewCfg.MySQLWrong + ':', CLR_BAD);
    NotifyAdmins('[ZitroStats] the running settings of [MySQL] stay. Correct it before the next restart.', CLR_BAD);
    KeepMySQL(Cfg, NewCfg);
  end;
  { mysql-primary: the threads of the statistics and of the accounts keep the login they were made with }
  if (FPrimary <> nil) and ((NewCfg.MySQLUser <> Cfg.MySQLUser) or (NewCfg.MySQLPassword <> Cfg.MySQLPassword) or
     (NewCfg.MySQLServerPublicKey <> Cfg.MySQLServerPublicKey)) then
    NotifyAdmins('[ZitroStats] [MySQL] User, Password or ServerPublicKey changed: the statistics use it after a restart.',
      CLR_WARN);
  { the fights and operations waiting for the fight log are numbered for this server in this database: another
    server number or database takes a restart (the copy for the website takes another user and password at once) }
  if Cfg.MySQLEnabled and NewCfg.MySQLEnabled and ((NewCfg.MySQLServerID <> Cfg.MySQLServerID) or
     (NewCfg.MySQLHost <> Cfg.MySQLHost) or (NewCfg.MySQLPort <> Cfg.MySQLPort) or
     (NewCfg.MySQLDatabase <> Cfg.MySQLDatabase)) then
  begin
    NotifyAdmins('[ZitroStats] [MySQL] ServerID, Host, Port or Database changed: restart the server to use them.',
      CLR_WARN);
    NewCfg.MySQLServerID := Cfg.MySQLServerID;
    NewCfg.MySQLHost := Cfg.MySQLHost;
    NewCfg.MySQLPort := Cfg.MySQLPort;
    NewCfg.MySQLDatabase := Cfg.MySQLDatabase;
  end;
  KeepLimits(Cfg, NewCfg);
  if NewCfg.LimitErrors <> '' then
    NotifyAdmins('[ZitroStats] settings.ini: a limit of deleting is wrong (' + NewCfg.LimitErrors + '): it deletes ' +
      'nothing more, the value before stays until it is fixed.', CLR_WARN);
  WasMarked := Cfg.ClimbRankedMarked;
  Cfg := NewCfg;
  { the boards of the day, week and month may count otherwise now ([Climb] AutoTier, RankedMaps) }
  Inc(FClimbScoreGen);
  Inc(ConfigReloads);
  SettingsLoaded;
  ApplyPalette(Cfg);
  ApplyConfig;
  SendIntegrityConfig;
  SendClimbConfig;
  { TierBase, RankBonus ... may have changed; RankedMaps changes which maps count }
  if Cfg.ClimbRankedMarked <> WasMarked then
    ClimbRankedChanged
  else
    ClimbRescoreAll;
  ClimbLoadZones;
  TeleApply(False);
  DB.RebuildRanks;
  if Service <> nil then
    Service.SetMailSettings(MailSettingsOf(Cfg));
  { the first five reach the admins in the game as well; NotifyAdmins also writes the console }
  for k := 0 to Warnings.Count - 1 do
    if k < 5 then
      NotifyAdmins('[ZitroStats] settings.ini: ' + WarningText(Warnings, k), CLR_WARN)
    else
      WriteServer('[ZitroStats] settings.ini: ' + WarningText(Warnings, k));
  if Warnings.Count > 5 then
    NotifyAdmins(Format('[ZitroStats] Settings reloaded, %d lines of settings.ini were not used (the server console ' +
      'lists them all).', [Warnings.Count]), CLR_WARN)
  else if Warnings.Count > 0 then
    NotifyAdmins(Format('[ZitroStats] Settings reloaded, %d line(s) of settings.ini were not used (see above).',
      [Warnings.Count]), CLR_WARN)
  else
    NotifyAdmins('[ZitroStats] Settings reloaded.', CLR_GOOD);
  if FReadOnly then
  begin
    NotifyAdmins('[ZitroStats] Nothing is saved still: ' + LoadMessage, CLR_BAD);
    if not FLoadFailed then
      NotifyAdmins('[ZitroStats] The statistics are saved again after a restart of the server.', CLR_BAD);
  end;
  if Cfg.ClimbEnabled and Cfg.ClimbRankedMarked and (ClimbRankedCount = 0) then
    NotifyAdmins('[ZitroStats] [Climb] RankedMaps = marked, but no map is marked: nobody gets points (/climb_ranked ' +
      '<map> on, or the website: Admin panel - Maps).', CLR_WARN);
end;

{ ---------------- score guard (see [Integrity] and main.pas) ---------------- }

{ what main.pas has to watch }
function TZSEngine.IntegrityFlags: LongInt;
begin
  Result := 0;
  if not Cfg.IntegrityEnabled then
    Exit;
  Result := IG_ENABLED;
  if Cfg.IntegrityFixJoinScore then
    Result := Result or IG_JOINSCORE;
  if Cfg.IntegrityVoidDoubleCaptures then
    Result := Result or IG_DOUBLECAP;
  if Cfg.IntegrityMinOpponents > 0 then
    Result := Result or IG_SOLO;
  if Cfg.IntegrityRespawnAfterMapChange then
    Result := Result or IG_RESPAWN;
  if Cfg.IntegrityProtectMapChange then
    Result := Result or IG_MAPCHANGE;
  if Cfg.IntegrityAnnounce then
    Result := Result or IG_ANNOUNCE;
end;

procedure TZSEngine.SendIntegrityConfig;
var
  A: TZSAction;
begin
  A := NewAction(ACT_INTEGRITY, 0, 0, '');
  A.P1 := IntegrityFlags;
  A.P2 := Cfg.IntegrityMinOpponents;
  EmitAction(A);
  { the settings of the map vote go to main.pas at the same moments (start, reload of the script or
    of the settings) }
  SendMapVoteConfig;
end;

{ main.pas took a point back, put players back on their feet or saved a map change }
procedure TZSEngine.EvIntegrity(var E: TZSEvent);
var
  Kind, Team, Value, S: LongInt;
  Who, Text: AnsiString;
begin
  Kind := E.I[0];
  Team := E.I[1];
  Value := E.I[2];
  S := E.Slot;
  Who := '';
  if SlotValid(S) then
    Who := Live[S].Name;
  case Kind of
    IGE_JOINSCORE:
      begin
        Text := Format('%s is back at %d: a join or a team change gave it the round', [TeamTitle(Team), Value]);
        if Who <> '' then
          Text := Text + ' (' + Who + ')';
      end;
    IGE_DOUBLECAP:
      Text := Format('capture of %s taken back: %s is back at %d (the round or the match was over)',
        [Who, TeamTitle(Team), Value]);
    IGE_SOLO:
      begin
        Text := Format('%s is back at %d: there was no opposing team', [TeamTitle(Team), Value]);
        if Who <> '' then
          Text := Text + ' (' + Who + ')';
      end;
    IGE_RESPAWN:
      Text := Format('%d player(s) were put back on their feet after the map change', [Value]);
    IGE_PAUSE:
      begin
        Text := 'pause refused while the map was changing';
        if Who <> '' then
          Text := Text + ' (' + Who + ')';
      end;
    IGE_MAPCHANGE:
      Text := 'the map change to ' + E.S1 + ' was lost (a pause) and was repeated';
    else
      Text := Format('score guard: kind %d, team %d, value %d', [Kind, Team, Value]);
  end;
  AppendLog('integrity.log', Text);
  if Kind in [IGE_JOINSCORE, IGE_DOUBLECAP, IGE_SOLO] then
  begin
    Inc(DB.Server.ScoreFixes);
    if E.I[3] <> 0 then
      Inc(DB.Server.VoidedCaptures);
    DB.TouchServer;
  end;
  if Kind = IGE_MAPCHANGE then
    WriteServer('[ZitroStats] ' + Text + '.');
end;

{ everything that changes many accounts gets a backup first; a single password does not }
function OpNeedsBackup(Kind: LongInt): Boolean;
begin
  Result := Kind <> OP_SETPASS;
end;

procedure TZSEngine.ClearPending;
begin
  { /zs_setpass keeps the new password here until it is confirmed }
  WipeString(Pending.Arg);
  Pending.Kind := OP_NONE;
  Pending.WaitingBackup := False;
  Pending.WebId := 0;
  Pending.BackupName := '';
  Pending.Answered := False;
end;

{ Note: a line after "This will ...", what else the admin should know before /yes ('' = none) }
procedure TZSEngine.AskConfirmation(Slot, Kind: LongInt; const Arg: AnsiString; IntArg, IntArg2: LongInt; const What: AnsiString;
  const Note: AnsiString; const Note2: AnsiString);
begin
  { after a damaged database only the restore is allowed, it is the way back to saving }
  if (FReadOnly or (Writer = nil)) and
     not ((Kind = OP_RESTORE) and FLoadFailed and (IO <> nil) and (IO.LockError = '')) then
  begin
    Say(Slot, 'This is disabled, nothing is saved: ' + LoadMessage, CLR_BAD);
    Exit;
  end;
  if Trim(Cfg.AdminConfirmPassword) = '' then
  begin
    Say(Slot, 'Set ConfirmPassword in the [Admin] section of settings.ini to allow this operation.', CLR_BAD);
    Exit;
  end;
  if MonoMs < FYesLockUntil then
  begin
    Say(Slot, Format('/yes is locked for %d more min (a wrong password, or the password typed in chat).',
      [(FYesLockUntil - MonoMs) div 60000 + 1]), CLR_BAD);
    Exit;
  end;
  if Pending.WaitingBackup then
  begin
    Say(Slot, 'Another operation is running, wait until it finishes.', CLR_WARN);
    Exit;
  end;
  { another admin's operation that still waits for /yes is not taken over: that admin would only
    hear at his /yes that it is gone (the console and every TCP admin are one admin, slot 0) }
  if (Pending.Kind <> OP_NONE) and (Pending.AdminSlot <> Slot) and (MonoMs <= Pending.Expires) then
  begin
    Say(Slot, Format('%s of %s waits for /yes (%d s left): try again then.', [OpDescription(Pending.Kind),
      Pending.AdminName, (Pending.Expires - MonoMs) div 1000 + 1]), CLR_WARN);
    Exit;
  end;
  if (Pending.Kind <> OP_NONE) and (MonoMs <= Pending.Expires) then
    Say(Slot, Format('The %s that waited for your /yes is replaced.', [OpDescription(Pending.Kind)]), CLR_WARN);
  { what waited before goes, a new password of /zs_setpass wiped }
  ClearPending;
  Pending.Kind := Kind;
  Pending.AdminSlot := Slot;
  if Slot > 0 then
    Pending.AdminName := Live[Slot].Name
  else
    Pending.AdminName := 'console';
  Pending.Arg := Arg;
  Pending.IntArg := IntArg;
  Pending.IntArg2 := IntArg2;
  Pending.Expires := MonoMs + Int64(Max(5, Cfg.AdminConfirmSeconds)) * 1000;
  Pending.WaitingBackup := False;
  Say(Slot, 'This will ' + What + '.', CLR_WARN);
  if Note <> '' then
    Say(Slot, Note, CLR_WARN);
  if Note2 <> '' then
    Say(Slot, Note2, CLR_WARN);
  Say(Slot, Format('Confirm with /yes <confirm password> within %d s, or /no.', [Max(5, Cfg.AdminConfirmSeconds)]), CLR_WARN);
end;

{ The words after /yes with one space between them, the way a confirm password with a space in it
  arrives; built in one piece, so no partial copy of the password stays behind in freed memory. }
function TypedPassword(const W: TStringArray): AnsiString;
var
  k, n, p: LongInt;
begin
  Result := '';
  n := 0;
  for k := 1 to High(W) do
  begin
    if k > 1 then
      Inc(n);
    Inc(n, Length(W[k]));
  end;
  SetLength(Result, n);
  p := 1;
  for k := 1 to High(W) do
  begin
    if k > 1 then
    begin
      Result[p] := ' ';
      Inc(p);
    end;
    if W[k] <> '' then
      Move(W[k][1], Result[p], Length(W[k]));
    Inc(p, Length(W[k]));
  end;
end;

procedure TZSEngine.Confirm(Slot: LongInt; const W: TStringArray; Source: LongInt);
var
  Cmd, Typed: AnsiString;
  Ok: Boolean;
begin
  Cmd := LowerCase(W[0]);
  if (Cmd <> '') and (Cmd[1] in ['/', '!']) then
    Delete(Cmd, 1, 1);
  { a password typed in public chat has been read by everybody on the server, whatever waited for
    it and whoever typed it: /yes is locked until the password is changed. An operation that was
    confirmed already and waits for its backup goes on. }
  if (Source = SRC_CHAT) and (Cmd = 'yes') and (Length(W) >= 2) then
  begin
    FYesLockUntil := MonoMs + Int64(Max(1, Cfg.AdminConfirmLockMinutes)) * 60000;
    if (Pending.Kind <> OP_NONE) and not Pending.WaitingBackup then
    begin
      if Pending.AdminSlot <> Slot then
        Say(Pending.AdminSlot, 'The operation waiting for /yes was cancelled: the confirm password was typed in chat.',
          CLR_BAD);
      ClearPending;
      Say(Slot, 'Never type the confirm password in chat! Operation cancelled, /yes locked. Change the password.', CLR_BAD);
    end
    else
      Say(Slot, 'Never type the confirm password in chat! /yes is locked. Change the password.', CLR_BAD);
    Audit('admin ' + AdminLabel(Self, Slot) + ': confirm password typed in public chat');
    Exit;
  end;
  if Pending.Kind = OP_NONE then
  begin
    Say(Slot, 'Nothing is waiting for confirmation.', CLR_WARN);
    Exit;
  end;
  if Pending.WaitingBackup then
  begin
    Say(Slot, 'The operation is already running.', CLR_WARN);
    Exit;
  end;
  if Pending.AdminSlot <> Slot then
  begin
    Say(Slot, 'Only the admin who started the operation can confirm it.', CLR_BAD);
    Exit;
  end;
  if Cmd = 'no' then
  begin
    ClearPending;
    Say(Slot, 'Cancelled.', CLR_GOOD);
    Exit;
  end;
  if MonoMs > Pending.Expires then
  begin
    ClearPending;
    Say(Slot, 'The confirmation time is over, start again.', CLR_BAD);
    Exit;
  end;
  if MonoMs < FYesLockUntil then
  begin
    Say(Slot, Format('/yes is locked for %d more min.', [(FYesLockUntil - MonoMs) div 60000 + 1]), CLR_BAD);
    Exit;
  end;
  { /yes alone (a !yes in chat without a password among them) guessed nothing: it is no wrong
    password and locks nothing, the operation still waits }
  if Length(W) < 2 then
  begin
    Say(Slot, 'Confirm with the command /yes <confirm password> (never in chat), or /no.', CLR_WARN);
    Exit;
  end;
  { a password with a space in it arrives as several words }
  Typed := TypedPassword(W);
  Ok := ConstantTimeEquals(W[1], Cfg.AdminConfirmPassword) or ConstantTimeEquals(Typed, Cfg.AdminConfirmPassword);
  WipeString(Typed);
  if not Ok then
  begin
    FYesLockUntil := MonoMs + Int64(Max(1, Cfg.AdminConfirmLockMinutes)) * 60000;
    Audit(Format('admin %s: wrong confirm password for %s, /yes locked for %d min',
      [Pending.AdminName, OpDescription(Pending.Kind), Cfg.AdminConfirmLockMinutes]));
    ClearPending;
    Say(Slot, Format('Wrong password. /yes is locked for %d min.', [Max(1, Cfg.AdminConfirmLockMinutes)]), CLR_BAD);
    Exit;
  end;
  if DB.SnapshotActive then
  begin
    Say(Slot, 'A save is in progress, type /yes again in a few seconds.', CLR_WARN);
    Exit;
  end;
  if not OpNeedsBackup(Pending.Kind) or FReadOnly or (Writer = nil) then
  begin
    RunPendingOpGuarded;
    Exit;
  end;
  Pending.WaitingBackup := True;
  Pending.BackupName := BackupFileName('before-' + OpDescription(Pending.Kind));
  StartSnapshot(SNAP_PREOP, Pending.BackupName);
  Say(Slot, 'Confirmed. Making a backup first...', CLR_GOOD);
end;

{ /removeolderthan: 1 = the account goes (not seen since Cutoff), 2 = it is as old but stays (registered,
  with protection days or online), 0 = it is not that old }
function InactiveVerdict(E: TZSEngine; P: PPlayerProfile; Cutoff: Double): LongInt;
begin
  Result := 0;
  if (P = nil) or (P^.LastPlayedTime <= 0) or (P^.LastPlayedTime >= Cutoff) then
    Exit;
  { old enough, but registered, protected by its protection days or playing right now }
  if (P^.ProtectionDays > 0) or IsRegistered(P^) or (E.Identity.SlotOfProfile(P^.ID) > 0) then
    Result := 2
  else
    Result := 1;
end;

{ /removeolderthan: the climb runs and records that go with the accounts, '' when there are none }
function InactiveClimbNote(E: TZSEngine; Cutoff: Double): AnsiString;
var
  Goes: array of Boolean;
  k, Id, Runs, Records: LongInt;
begin
  Result := '';
  if not E.ClimbOn then
    Exit;
  Goes := nil;
  for k := 0 to E.DB.ProfileCount - 1 do
    if InactiveVerdict(E, E.DB.Profiles[k], Cutoff) = 1 then
    begin
      Id := E.DB.Profiles[k]^.ID;
      if Id >= Length(Goes) then
        SetLength(Goes, Id * 2);
      Goes[Id] := True;
    end;
  E.DB.Climb.CountLoss(Goes, @E.DB.AccountExists, Runs, Records);
  if Runs + Records > 0 then
    Result := Format('Their climb times go with them: %d runs with their replays, %d records of maps.', [Runs, Records]);
end;

{ /zs_merge: the merged account keeps the identity of #into (MergeProfileInto). When only #from has a
  password, it goes along with its trusted computers: else whoever plays on the computer of #into
  would play on an account its owner had locked. 7.7.0: its recovery e-mail goes with it - the address
  recovers the password it was verified for, never another one (an address of #from is never given to
  a password of #into). Codes on their way were keyed to the old salt and account: they go. }
procedure CarryPassword(var Dst: TPlayerProfile; const Src: TPlayerProfile);
begin
  Dst.PassHash := Src.PassHash;
  Dst.PassSalt := Src.PassSalt;
  Dst.PassIter := Src.PassIter;
  Dst.PassSetTime := Src.PassSetTime;
  Dst.TrustedDevices := Copy(Src.TrustedDevices);
  Dst.NoTrustedDevices := Src.NoTrustedDevices;
  Dst.Email := Src.Email;
  Dst.EmailVerified := Src.EmailVerified and (Src.Email <> '');
  Dst.EmailPending := '';
  Dst.EmailCodeHash := '';
  Dst.EmailCodeExpire := 0;
  Dst.ResetCodeHash := '';
  Dst.ResetCodeExpire := 0;
end;

{ what the confirmation of /zs_merge tells about the identities. SharedAccounts: the passwords are in the directory of
  the database (mysql-primary), where a merge moves none (RunPendingOp) }
function MergeNote(const Src, Dst: TPlayerProfile; SharedAccounts: Boolean): AnsiString;
begin
  if IsRealSteam(Dst.ActiveSteam) then
    Result := Format('#%d keeps its Steam ID', [Dst.ID])
  else
    Result := Format('#%d keeps its computer', [Dst.ID]);
  if IsRegistered(Src) and not IsRegistered(Dst) and SharedAccounts then
    Result := Result + Format('; the password of #%d is not carried over, set one with /zs_setpass', [Src.ID])
  else if IsRegistered(Src) and not IsRegistered(Dst) then
  begin
    Result := Result + Format(' and gets the password of #%d', [Src.ID]);
    if (Src.Email <> '') and Src.EmailVerified then
      Result := Result + ' with its recovery e-mail';
  end
  else if IsRegistered(Src) then
  begin
    Result := Result + Format(' and its own password (that of #%d goes)', [Src.ID]);
    if (Src.Email <> '') and Src.EmailVerified then
      Result := Result + Format('; the recovery e-mail of #%d is not carried over', [Src.ID]);
  end;
  if IsRealSteam(Src.ActiveSteam) and IsRealSteam(Dst.ActiveSteam) then
    Result := Result + Format('; the Steam ID of #%d gets a new account at its next join', [Src.ID]);
  Result := Result + '.';
end;

{ ---------------- /zs_fixpoints: the repair of the points paid before 5.8 (zs_fixpoints) ---------------- }

const
  FIX_RULE_TEXT: array[FIX_START..FIX_MODEL] of AnsiString = (
    'no session that counts, under 20 kills+deaths: StartingPoints',
    '[Matrix] saw all of it: StartingPoints + its points there',
    'under 5 h played: its fights by the kill formula vs 1000 pts');

{ the list of the changes goes to the log folder (the data folder when the logs are off) }
function FixCsvPath(E: TZSEngine; const Stamp: AnsiString): AnsiString;
var
  Dir: AnsiString;
begin
  Dir := E.LogDir;
  if Dir = '' then
    Dir := E.DataDir;
  Result := StorePath(Dir, 'fixpoints-' + Stamp + '.csv');
end;

{ /zs_fixpoints: the accounts of each rule with the points they lose, and the biggest changes }
procedure FixPointsReport(E: TZSEngine; Slot: LongInt; const Plan: TFixPlan);
var
  Top: TFixChanges;
  k: LongInt;
begin
  for k := FIX_START to FIX_MODEL do
    E.Say(Slot, Format(' %d %-6s %4d accounts %7d pts  %s', [k, FixRuleName(k), Plan.Count[k], -Plan.Removed[k],
      FIX_RULE_TEXT[k]]), CLR_HINT);
  Top := FixBiggest(Plan, 10);
  E.Say(Slot, Format('The %d biggest changes:', [Length(Top)]), CLR_HINT);
  for k := 0 to High(Top) do
    E.Say(Slot, Format('  #%-6d %-24s %6d -> %6d  %-6s  %d kills, %d deaths', [Top[k].Id, Copy(Top[k].Name, 1, 24),
      Top[k].Before, Top[k].After, FixRuleName(Top[k].Rule), Top[k].Kills, Top[k].Deaths]), CLR_HINT);
end;

{ /zs_fixpoints apply after its backup (RunPendingOp): every change of Plan (FixBuildPlan just
  before), the list of them to a CSV file; returns what audit.log and the admins are told }
function FixPointsApply(E: TZSEngine; const Plan: TFixPlan): AnsiString;
var
  Job: TStoreJob;
  Path: AnsiString;
  n: LongInt;
begin
  n := FixApplyPlan(E.DB, Plan);
  Path := FixCsvPath(E, FormatDateTime('yyyymmdd-hhnnss', Now));
  if E.IO <> nil then
  begin
    Job := NewJob(sjWriteFile);
    Job.Path := Path;
    Job.Data := FixPlanCsv(Plan);
    E.IO.Enqueue(Job);
  end;
  Result := Format('points repaired (/zs_fixpoints): %d accounts lost %d points (start %d, matrix %d, model %d), ' +
    'every change in %s', [n, Plan.Total, Plan.Count[FIX_START], Plan.Count[FIX_MATRIX], Plan.Count[FIX_MODEL], Path]);
end;

procedure TZSEngine.RunPendingOp;
var
  i, Idx, Src, Removed, Kept, Slot, Plan: LongInt;
  Names: TStringArray;
  P: PPlayerProfile;
  Cutoff: Double;
  What, Msg: AnsiString;
  Fix: TFixPlan;
  Failed: Boolean;
begin
  Pending.WaitingBackup := False;
  Slot := Pending.AdminSlot;
  What := '';
  Failed := False;
  { the points these change are no points the players online won or lost in their session }
  if Pending.Kind in [OP_RESET_ALL_PLAYERS, OP_RESET_PLAYER, OP_MERGE, OP_FIXPOINTS, OP_RESTORE] then
    NoteSessionPoints;
  case Pending.Kind of
    OP_RESET_ALL_PLAYERS:
      begin
        for i := 0 to DB.ProfileCount - 1 do
        begin
          P := DB.Profiles[i];
          if P = nil then
            Continue;
          ResetProfileStats(P^);
          P^.Points := Cfg.StartingPoints;
          DB.InitRatings(P^);
          DB.Touch(i);
        end;
        { what every player did on every map ([Matrix]) goes with it }
        DB.PM.RemoveAll;
        DB.RebuildRanks;
        What := 'all player statistics were reset';
      end;
    OP_RESET_ALL_MAPS:
      begin
        for i := 0 to DB.MapCount - 1 do
        begin
          ResetMapStats(DB.Maps[i]);
          DB.TouchMap(i);
        end;
        DB.PM.RemoveAll;
        { [Climb] (7.5.0): the records with attempts only go with the counters (no time, no finish, no saved
          run); every map counted again (AutoTier counts the players) and sent to the website }
        if Cfg.ClimbEnabled then
        begin
          Names := DB.Climb.MapNames;
          for i := 0 to High(Names) do
            DB.Climb.RemoveIdle(Names[i]);
          ClimbRankedChanged;
        end;
        What := 'all map statistics were reset';
      end;
    OP_RESET_PLAYER:
      begin
        Idx := DB.IndexOfId(Pending.IntArg);
        if DB.Valid(Idx) then
        begin
          P := DB.Profiles[Idx];
          ResetProfileStats(P^);
          P^.Points := Cfg.StartingPoints;
          DB.InitRatings(P^);
          DB.Touch(Idx);
          DB.RefreshRanks(Idx);
          DB.PM.RemoveRecordsOf(P^.ID);
          What := Format('statistics of #%d %s were reset', [P^.ID, P^.ActiveName]);
        end;
      end;
    OP_RESET_MAP:
      begin
        Idx := DB.FindMap(Pending.Arg, False);
        if Idx >= 0 then
        begin
          ResetMapStats(DB.Maps[Idx]);
          DB.TouchMap(Idx);
          DB.PM.RemoveMap(DB.Maps[Idx].MapName);
          { [Climb] (7.5.0): the records of the map with attempts only go with its counters; its points (AutoTier
            counts the players) and its row of the website again }
          if Cfg.ClimbEnabled then
          begin
            DB.Climb.RemoveIdle(DB.Maps[Idx].MapName);
            ClimbRescoreMap(DB.Maps[Idx].MapName);
          end;
          What := 'statistics of map ' + Pending.Arg + ' were reset';
        end;
      end;
    OP_RESET_SERVER:
      begin
        { 7.7.0: one place keeps the bookkeeping (ClearServerStats) - the numbers of climb runs, the mark of
          /zs_fixpoints and the base of the exchange with a shared database were lost here before }
        ClearServerStats(DB.Server, NewResetStamp);
        DB.TouchServer;
        What := 'server statistics were reset';
      end;
    OP_REMOVE_OLDER:
      begin
        Cutoff := Now - Pending.IntArg;
        Removed := 0;
        Kept := 0;
        DB.BeginBulkDelete;
        for i := 0 to DB.ProfileCount - 1 do
          case InactiveVerdict(Self, DB.Profiles[i], Cutoff) of
            1:
              begin
                DB.DeleteProfile(i);
                Inc(Removed);
              end;
            2: Inc(Kept);
          end;
        DB.EndBulkDelete;
        What := Format('%d accounts inactive for %d days were removed', [Removed, Pending.IntArg]);
        { the admin sees that the rest was kept on purpose, not overlooked }
        if Kept > 0 then
          What := What + Format(' (%d more kept: registered, with protection days or online)', [Kept]);
      end;
    OP_RESTORE:
      if RestoreBackup(Pending.Arg, Slot, Msg) then
      begin
        What := Msg;
        { the replays of its runs the operations after it put in the trash come back }
        RestoreTrash;
      end
      else
      begin
        What := 'backup ' + Pending.Arg + ' was not restored: ' + Msg;
        Failed := True;
      end;
    { 7.5.0: the website's season tools (zs_engine_webops.inc); checked again, the backup took a moment }
    OP_SEASON_FIX, OP_SEASON_DELETE:
      begin
        if Pending.Kind = OP_SEASON_DELETE then
          Plan := SeasonsRework(True, False, Pending.IntArg, Pending.Arg, Msg)
        else
          Plan := SeasonsRework(True, True, 0, '', Msg);
        if Plan > 0 then
          What := 'seasons: ' + Msg
        else
        begin
          What := 'seasons not changed: ' + Msg;
          Failed := Plan < 0;
        end;
      end;
    OP_SEASON_END:
      if Cfg.SeasonsEnabled and (DB.Server.SeasonId > 0) and (DB.Server.SeasonId = Pending.IntArg) then
      begin
        RollSeasonNow;
        What := Format('season %d was ended, season %d started', [Pending.IntArg, DB.Server.SeasonId]);
      end
      else
      begin
        What := Format('season %d was not ended: it is not the running season any more', [Pending.IntArg]);
        Failed := True;
      end;
    OP_MERGE:
      begin
        Src := DB.IndexOfId(Pending.IntArg);
        Idx := DB.IndexOfId(Pending.IntArg2);
        if DB.Valid(Src) and DB.Valid(Idx) and (Src <> Idx) and (Identity.SlotOfProfile(Pending.IntArg) = 0) then
        begin
          if (FPrimary=nil) and IsRegistered(DB.Profiles[Src]^) and not IsRegistered(DB.Profiles[Idx]^) then
          begin
            DB.BeginIdentityChange(Idx);
            CarryPassword(DB.Profiles[Idx]^, DB.Profiles[Src]^);
            DB.EndIdentityChange(Idx);
          end;
          DB.MergeProfile(Idx, Src, Cfg.StartingPoints);
          What := Format('account #%d was merged into #%d', [Pending.IntArg, Pending.IntArg2]);
        end
        else
        begin
          { 7.7.0: a merge that did not happen is a failure for the website and the admins, not "done" }
          What := 'merge skipped: accounts missing or the source is online';
          Failed := True;
        end;
      end;
    OP_UNREGISTER:
      begin
        Idx := DB.IndexOfId(Pending.IntArg);
        if DB.Valid(Idx) then
        begin
          { a refusal goes the whole way too: into the audit, to the admins, and the operation ends
            (another admin can start one at once; the timer would say "nothing was changed" late) }
          if Identity.AdminUnregister(Idx) then
            What := Format('registration of #%d was removed', [Pending.IntArg])
          else
          begin
            Say(Slot, 'Registration update refused by the global account policy or database.', CLR_WARN);
            What := Format('registration of #%d was not removed (refused by the account policy or the database)',
              [Pending.IntArg]);
          end;
        end;
      end;
    OP_SETPASS:
      begin
        Idx := DB.IndexOfId(Pending.IntArg);
        if DB.Valid(Idx) then
          { the hash is made on the service thread: the password counts once it is stored, and the
            admins hear it then (PollResults) }
          if Identity.AdminSetPassword(Idx, Pending.Arg, Msg) then
            What := Format('password of #%d %s is being set', [DB.Profiles[Idx]^.ID, DB.Profiles[Idx]^.ActiveName])
          else
          begin
            Say(Slot, Msg, CLR_BAD);
            What := Format('password of #%d was not changed (%s)', [Pending.IntArg, Msg]);
          end;
      end;
    OP_FIXPOINTS:
      begin
        { the accounts as they are now, after the backup: the plan the admin saw may have moved by a
          few kills since }
        FixBuildPlan(DB, Cfg, Fix);
        if Length(Fix.Changes) = 0 then
          What := 'points repair: no account to change any more, nothing changed'
        else
        begin
          What := FixPointsApply(Self, Fix);
          DB.Server.PointsFixedAt := Now;
          DB.TouchServer;
        end;
      end;
  end;
  if Pending.Kind in [OP_RESET_ALL_PLAYERS, OP_RESET_PLAYER, OP_MERGE, OP_FIXPOINTS, OP_RESTORE] then
    KeepSessionPoints;
  { accounts merged or deleted: the points of the climb times are worked out again }
  if ClimbOn then
    ClimbRescoreAll;
  if What = '' then
  begin
    What := OpDescription(Pending.Kind) + ': target not found';
    Failed := True;
  end;
  { 7.12.0 (KL-17): what the operation means for the fights of the fight log - a merged account's fights name
    the account it went into, a reset player is detached from his fights so far, a reset of every player or of
    the server deletes them. A restored backup changes nothing there: RestoreBackup keeps the larger counter of
    account numbers, so no number is given out again; removing inactive accounts or a registration neither. }
  if not Failed then
    case Pending.Kind of
      OP_MERGE: FightLogOp(FLOP_MERGE, Pending.IntArg, Pending.IntArg2);
      OP_RESET_PLAYER: FightLogOp(FLOP_DETACH, Pending.IntArg, Pending.IntArg);
      OP_RESET_ALL_PLAYERS, OP_RESET_SERVER: FightLogOp(FLOP_RESET, 0, 0);
    end;
  Audit('admin ' + Pending.AdminName + ': ' + What);
  if Failed then
    NotifyAdmins('[ZitroStats] ' + What + '.', CLR_BAD)
  else
    NotifyAdmins('[ZitroStats] ' + What + '.', CLR_GOOD);
  { 7.5.0: the website hears how it ended. 7.7.0: a restore of local files is done once its snapshot is on
    the disk - PollResults answers then (SNAP_RESTORED), "failed" when it could not be written }
  if Failed then
    WebAnswer(Pending.WebId, 'failed: ' + What)
  else if (Pending.Kind = OP_RESTORE) and FRestoreSaving then
  begin
    FRestoreWebId := Pending.WebId;
    FRestoreWhat := What;
  end
  else
    WebAnswer(Pending.WebId, 'done: ' + What);
  Pending.Answered := True;
  { the replays of the runs it removed wait in the trash of the backup before it }
  TrashRemovedReplays(Pending.BackupName);
  if (Pending.Kind <> OP_RESTORE) and (Writer <> nil) then
    DB.FlushJournal(Writer, True);
  RequestBackupList;
  ClearPending;
end;

{ 7.5.0: an operation that stops with an exception (a bug, memory) still ends: errors.log, audit.log, the
  admins and the website hear it failed - with the backup made before it - and the next operation is not
  held back. An exception after the answer (the trash, the journal) is only reported. }
procedure TZSEngine.RunPendingOpGuarded;
var
  What: AnsiString;
begin
  try
    RunPendingOp;
  except
    on Ex: Exception do
    begin
      ReportError('operation ' + OpDescription(Pending.Kind), Ex);
      if (Pending.Kind <> OP_NONE) and not Pending.Answered then
      begin
        What := OpDescription(Pending.Kind) + ' stopped with an error (' + Ex.Message + ')';
        if Pending.BackupName <> '' then
          What := What + '; the backup before it: ' + ExtractFileName(Pending.BackupName);
        Audit('admin ' + Pending.AdminName + ': ' + What);
        NotifyAdmins('[ZitroStats] ' + What + '.', CLR_BAD);
        WebAnswer(Pending.WebId, 'failed: ' + What);
      end;
      ClearPending;
    end;
  end;
end;

{ the backup becomes the statistics. Local: the state in memory, then a snapshot of it. mysql-primary:
  the whole state of this server in zs_game_records is replaced in one transaction of the SQL
  queue (REC_REPLACE_ALL), after the changes made before it, then the state in memory. The numbers given
  out since the backup are never given out again: accounts (the shared account directory knows them),
  maps and climb runs (their replays and the rows of the website). mysql-shared: refused, the shared
  database holds the statistics of every server. }
function TZSEngine.RestoreBackup(const FileName: AnsiString; AdminSlot: LongInt; out Msg: AnsiString): Boolean;
var
  St: TStoreState;
  Info: TStoreLoadInfo;
  Path, Batch, Why: AnsiString;
  S: LongInt;
  Names, Steams, Hwids, IPs: array[1..MAX_PLAYERS] of AnsiString;
begin
  Result := False;
  Msg := '';
  if (SqlState <> nil) or (Cfg.MySQLEngine = MYSQL_SHARED) or ((Cfg.MySQLEngine = MYSQL_PRIMARY) and (FPrimary = nil)) then
  begin
    Msg := 'Engine = mysql: the statistics live in the shared database, and a backup of this server''s files ' +
      'cannot take its place. Restore the database itself, or start with Engine = local first';
    NotifyAdmins('[ZitroStats] ' + Msg + '; damaged files: move them away and restart, the start reads the database.',
      CLR_BAD);
    { the shared database knows neither the times nor the runs }
    if Cfg.ClimbEnabled and (Cfg.MySQLEngine = MYSQL_SHARED) then
      NotifyAdmins('[ZitroStats] The climb times and runs are in the files only: copy the newest backup to ' +
        Cfg.SnapshotFile + ' before that restart, or make it with [Database] RestoreOnDamage = 1.', CLR_BAD);
    Exit;
  end;
  Path := StorePath(BackupDir, ExtractFileName(FileName));
  if not StoreLoadFile(Path, St, Info) then
  begin
    Msg := 'backup ' + ExtractFileName(Path) + ' could not be read, nothing changed';
    NotifyAdmins('[ZitroStats] ' + Msg + '.', CLR_BAD);
    Exit;
  end;
  try
    St.Server.NextProfileID := Max(St.Server.NextProfileID, DB.Server.NextProfileID);
    St.Server.NextMapID := Max(St.Server.NextMapID, DB.Server.NextMapID);
    St.Server.ClimbNextRun := Max(St.Server.ClimbNextRun, Max(DB.Server.ClimbNextRun, DB.Climb.NextRunId));
    if FLoadFailed then
      SkipNumbers(St.Server);
    { a snapshot of the state before the restore is dropped (an automatic backup comes again) }
    if (Writer <> nil) and DB.SnapshotActive then
    begin
      DB.AbortSnapshot(Writer);
      SnapshotFailed(FSnapTag, 'a restore stopped it');
    end;
    if FPrimary <> nil then
    begin
      if Info.BadRecords > 0 then
      begin
        Msg := Format('backup %s has %d damaged record(s), nothing changed', [ExtractFileName(Path), Info.BadRecords]);
        NotifyAdmins('[ZitroStats] ' + Msg + '.', CLR_BAD);
        Exit;
      end;
      if not PrimaryRestoreBatch(St, Batch, Why) then
      begin
        Msg := 'backup ' + ExtractFileName(Path) + ' cannot be stored in SQL (' + Why + '), nothing changed';
        NotifyAdmins('[ZitroStats] ' + Msg + '.', CLR_BAD);
        Exit;
      end;
      { the changes made before it go first: the queue keeps the order of its batches }
      if Writer <> nil then
        DB.FlushJournal(Writer, True);
      try
        FPrimary.Queue(Batch);
      except
        on Ex: Exception do
        begin
          Msg := 'the SQL queue did not take the restore (' + Ex.Message + '), nothing changed';
          NotifyAdmins('[ZitroStats] ' + Msg + '.', CLR_BAD);
          Exit;
        end;
      end;
    end
    else if (Writer <> nil) and not FReadOnly then
    begin
      { local: what is not on the disk yet goes there first, as changes of the state before the restore }
      DB.FlushJournal(Writer, True);
    end;
    for S := 1 to MAX_PLAYERS do
      if Live[S].Active and Live[S].Human then
      begin
        Names[S] := Identity.Slots[S].Name;
        Steams[S] := Identity.Slots[S].Steam;
        Hwids[S] := Identity.Slots[S].Hwid;
        IPs[S] := Identity.Slots[S].IP;
        Identity.Slots[S].InUse := False;
      end;
    DB.TakeState(St);
  finally
    ClearStoreState(St);
  end;
  { a restore is the way out of read-only after a damaged database }
  if FReadOnly and FLoadFailed and (IO <> nil) and (IO.LockError = '') and (FPrimary = nil) then
  begin
    ArchiveDamagedFiles(Path);
    if Writer = nil then
      Writer := TStoreWriter.Create(IO, Max(Int64(FLoadInfo.MaxGen), Int64(Info.SnapshotGen)));
    { the raised numbers go into the journal, before the snapshot }
    DB.TouchServer;
    FReadOnly := False;
    FLoadFailed := False;
    LoadMessage := 'restored from backup ' + ExtractFileName(Path);
    NoteNotSaved;
  end;
  { local: the restored state goes to the IO thread whole, as one snapshot, before anything else of
    it is written (the players online are counted on it below, their changes go into the journal after
    it): a crash or a shutdown before the snapshot is on the disk starts with the state before the
    restore, never with a mix of both. The snapshot of the local files says when it is saved. }
  FRestoreSaving := False;
  if FPrimary = nil then
  begin
    StartSnapshot(SNAP_RESTORED, '');
    if DB.SnapshotActive then
    begin
      while not DB.ContinueSnapshot(Writer, MaxInt) do ;
      Writer.CommitSnapshot(FSnapTag, FSnapBackupPath);
      { RunPendingOp leaves the website's answer to PollResults, which hears whether it was saved }
      FRestoreSaving := True;
    end;
  end;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human then
    begin
      Identity.Join(S, Names[S], Steams[S], Hwids[S], IPs[S], True);
      { Steam answered long ago for these players: without a SteamID they use the computer account }
      Identity.SteamAuthFailed(S);
    end;
  if Match.Active then
    Match.MapIndex := DB.FindMap(Match.MapName, True);
  { RunPendingOp tells the admins }
  Msg := Format('restored %d accounts from %s', [DB.LiveProfiles, ExtractFileName(Path)]);
  if Info.BadRecords > 0 then
    Msg := Msg + Format(' (%d damaged record(s) of it were left out)', [Info.BadRecords]);
  Result := True;
end;

{ 7.9.0 (audit CMD-07): the teams /move takes a climber to on a climb server - the spectators and the team the climbers
  play in (Alpha and Bravo on a map with starts of both); anything else leaves him where no run starts }
function ClimbMoveAllowed(Team: LongInt): Boolean;
begin
  Result := (Team = TEAM_SPEC) or (Team = ClimbTeamNo) or
    ((ClimbTeamNo = 0) and ((Team = TEAM_ALPHA) or (Team = TEAM_BRAVO)));
end;

function ClimbMoveTeams: AnsiString;
begin
  if (ClimbTeamNo >= TEAM_ALPHA) and (ClimbTeamNo <= TEAM_DELTA) then
    Result := TeamTitle(ClimbTeamNo)
  else
    Result := 'Alpha or Bravo';
end;

{ 7.14.0 (CMD-ZS-17): /zs_backups plan - when the next automatic backup is due and which rules keep the backups;
  a plan only, it does not say a file is there (/zs_backups lists them) }
procedure BackupPlanLines(E: TZSEngine; Slot: LongInt);
var
  Next: Double;
  Line, Keep, Days: AnsiString;
begin
  if E.Cfg.AutoBackupDays <= 0 then
    Line := 'Automatic backups: off (AutoBackupDays = 0)'
  else
  begin
    Next := E.DB.Server.LastAutoBackup + E.Cfg.AutoBackupDays - Now;
    if E.FBackupInFlight then
      Line := Format('Auto every %d day(s) | being written now', [E.Cfg.AutoBackupDays])
    else if (E.DB.Server.LastAutoBackup <= 0) or (Next <= 0) or (E.DB.Server.LastAutoBackup > Now + 1) then
      Line := Format('Auto every %d day(s) | the next one is due now', [E.Cfg.AutoBackupDays])
    else
      Line := Format('Auto every %d day(s) | next in %s', [E.Cfg.AutoBackupDays,
        FormatDurationShort(Round(Next * 86400))]);
  end;
  E.Say(Slot, Line, CLR_HINT);
  Keep := Format('keep the newest %d automatic', [E.Cfg.BackupKeep]);
  if E.Cfg.BackupDays > 0 then
    Days := Format('others go after %d days (the newest 5 stay)', [E.Cfg.BackupDays])
  else
    Days := 'others stay';
  E.Say(Slot, Keep + ' | ' + Days, CLR_HINT);
  if (zlBackupKeep in E.Cfg.LimitBad) or (zlBackupDays in E.Cfg.LimitBad) then
    E.Say(Slot, 'Deleting is paused: a value is wrong (' + E.Cfg.LimitErrors + ').', CLR_WARN);
end;

{ 7.15.0 (CMD-ZS-18) /zs_matrixpreview [days] [map days]: the settings MatrixPruneDays and MatrixMapPruneDays unless given }
var
  MatrixPreviewAt: Int64 = 0;

procedure MatrixPreviewLine(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Days, MapDays, Recs, Rivals: LongInt;
begin
  Days := E.Cfg.MatrixPruneDays;
  MapDays := E.Cfg.MatrixMapPruneDays;
  if (Length(W) > 1) and not TryStrToInt(W[1], Days) or (Length(W) > 2) and not TryStrToInt(W[2], MapDays) or
    (Days < 0) or (MapDays < 0) or (Days > 36500) or (MapDays > 36500) then
  begin
    E.Say(Slot, 'Usage: /zs_matrixpreview [days] [map days] (0 = that limit off)', CLR_WARN);
    Exit;
  end;
  if not E.Cfg.MatrixEnabled then
  begin
    E.Say(Slot, 'The matrix is off here ([Matrix] Enabled).', CLR_WARN);
    Exit;
  end;
  if (MatrixPreviewAt > 0) and (MonoMs - MatrixPreviewAt < 10000) then
  begin
    E.Say(Slot, 'Once in 10 s: try again in a moment.', CLR_WARN);
    Exit;
  end;
  MatrixPreviewAt := MonoMs;
  Recs := E.DB.PreviewPlayerMaps(Days, MapDays, Rivals);
  E.Say(Slot, Format('Matrix preview %d/%d days | records %d of %d | of the rest %d rivals | nothing removed',
    [Days, MapDays, Recs, E.DB.PM.Count, Rivals]), CLR_OBJECTIVE);
end;

function TZSEngine.AdminCommand(Slot: LongInt; const W: TStringArray; Source: LongInt): Boolean;
var
  Cmd, Arg, Why, Who, Website: AnsiString;
  Idx, Days, k, Src, Dst, Gone, GoneSteam, Stay: LongInt;
  L: TStringList;
  Fix: TFixPlan;
begin
  Result := True;
  Cmd := LowerCase(W[0]);
  if (Cmd <> '') and (Cmd[1] in ['/', '!']) then
    Delete(Cmd, 1, 1);
  if Length(W) > 1 then
    Arg := W[1]
  else
    Arg := '';

  if (Cmd = 'yes') or (Cmd = 'no') then
    Confirm(Slot, W, Source)
  else if (Cmd = 'zs_save') or (Cmd = 'zs_sync') then
  begin
    if (Writer <> nil) and not FReadOnly then
    begin
      { the changes go to the IO thread; the mark behind them says when they are on the disk }
      DB.FlushJournal(Writer, True);
      k := Length(SaveRequests);
      SetLength(SaveRequests, k + 1);
      SaveRequests[k].Asker := Slot;
      SaveRequests[k].Failed := not SqlSaveCheckpoint(Self);
      IO.Enqueue(NewJob(sjNotify, 0, TAG_SAVE));
      Say(Slot, '[ZitroStats] Writing the changes...', CLR_HINT);
    end
    else
      Say(Slot, '[ZitroStats] Nothing is saved: ' + LoadMessage, CLR_BAD);
  end
  else if Cmd = 'zs_backup' then
  begin
    if (Writer = nil) or FReadOnly then
      Say(Slot, '[ZitroStats] No backup can be written, nothing is saved: ' + LoadMessage, CLR_BAD)
    else if SnapshotBusy then
      Say(Slot, '[ZitroStats] A save is already running, try again in a moment.', CLR_WARN)
    else
    begin
      BackupAsker := Slot;
      StartSnapshot(SNAP_MANUAL, BackupFileName('manual'));
      Say(Slot, '[ZitroStats] Writing a backup; you hear when it is done.', CLR_HINT);
    end;
  end
  else if (Cmd = 'zs_backups') and SameText(Arg, 'plan') then
    BackupPlanLines(Self, Slot)
  else if Cmd = 'zs_backups' then
  begin
    L := ListBackups(BackupDir);
    try
      if L.Count = 0 then
        Say(Slot, 'No backups in ' + BackupDir, CLR_WARN)
      else if L.Count > 10 then
        { the names start with the date, so the list ends with the newest }
        Say(Slot, Format('%d backups in %s, the newest 10:', [L.Count, BackupDir]), CLR_HINT);
      for k := Max(0, L.Count - 10) to L.Count - 1 do
        Say(Slot, Format('%s  %d KB', [L[k], FileSizeOf(StorePath(BackupDir, L[k])) div 1024]), CLR_HINT);
    finally
      L.Free;
    end;
  end
  else if Cmd = 'zs_restore' then
  begin
    { refused before the confirmation and the backup that comes with it (RestoreBackup says why) }
    if SqlState <> nil then
      Say(Slot, '[ZitroStats] Engine = mysql: the statistics live in the shared database, and a backup of this ' +
        'server''s files cannot take its place. Restore the database itself, or start with Engine = local first.', CLR_BAD)
    else if (Arg = '') or not FileExists(StorePath(BackupDir, ExtractFileName(Arg))) then
      Say(Slot, 'Usage: /zs_restore <file from /zs_backups>', CLR_WARN)
    else
      AskConfirmation(Slot, OP_RESTORE, ExtractFileName(Arg), 0, 0, 'replace ALL statistics with backup ' + ExtractFileName(Arg));
  end
  else if Cmd = 'resetallplayersstats' then
    AskConfirmation(Slot, OP_RESET_ALL_PLAYERS, '', 0, 0, 'reset the statistics of ALL players')
  else if Cmd = 'resetallmapsstats' then
    AskConfirmation(Slot, OP_RESET_ALL_MAPS, '', 0, 0, 'reset the statistics of ALL maps')
  else if Cmd = 'resetserverstats' then
    AskConfirmation(Slot, OP_RESET_SERVER, '', 0, 0, 'reset the server statistics')
  else if Cmd = 'resetplayerstats' then
  begin
    Idx := FindProfileArg(DB, Trim(RestAfterWords(JoinWords(W), 1)));
    if DB.Valid(Idx) then
      AskConfirmation(Slot, OP_RESET_PLAYER, '', DB.Profiles[Idx]^.ID, 0,
        Format('reset the statistics of #%d %s', [DB.Profiles[Idx]^.ID, DB.Profiles[Idx]^.ActiveName]))
    else
      Say(Slot, 'Usage: /resetplayerstats <#id|name>', CLR_WARN);
  end
  else if Cmd = 'resetmapstats' then
  begin
    Arg := Trim(RestAfterWords(JoinWords(W), 1));
    if (Arg = '') and Match.Active then
      Arg := Match.MapName;
    if DB.FindMap(Arg, False) >= 0 then
      AskConfirmation(Slot, OP_RESET_MAP, Arg, 0, 0, 'reset the statistics of map ' + Arg)
    else
      Say(Slot, 'Usage: /resetmapstats <map>', CLR_WARN);
  end
  else if Cmd = 'removeolderthan' then
  begin
    Days := StrToIntDef(Arg, 0);
    if Days < 30 then
      Say(Slot, 'Usage: /removeolderthan <days, at least 30>', CLR_WARN)
    else
    begin
      { counted now as the operation counts: a Steam account has no password, so it is no
        registered account and goes too }
      Gone := 0;
      GoneSteam := 0;
      Stay := 0;
      for k := 0 to DB.ProfileCount - 1 do
        case InactiveVerdict(Self, DB.Profiles[k], Now - Days) of
          1:
            begin
              Inc(Gone);
              if IsRealSteam(DB.Profiles[k]^.ActiveSteam) then
                Inc(GoneSteam);
            end;
          2: Inc(Stay);
        end;
      if Gone = 0 then
        Say(Slot, Format('Nothing to delete (%d accounts not seen for %d days, all registered, protected or online).',
          [Stay, Days]), CLR_WARN)
      else
        AskConfirmation(Slot, OP_REMOVE_OLDER, '', Days, 0,
          Format('delete %d accounts not seen for %d days', [Gone, Days]),
          Format('%d of them are Steam accounts; %d as old stay (a password, protection days or online).',
            [GoneSteam, Stay]), InactiveClimbNote(Self, Now - Days));
    end;
  end
  else if Cmd = 'zs_merge' then
  begin
    if Length(W) >= 3 then
    begin
      Src := FindProfileArg(DB, W[1]);
      Dst := FindProfileArg(DB, W[2]);
    end
    else
    begin
      Src := -1;
      Dst := -1;
    end;
    { a Steam account merged into one without would be gone: the merged account keeps the identity
      of #into, and the next join with Steam makes a new, empty account }
    if DB.Valid(Src) and DB.Valid(Dst) and (Src <> Dst) and IsRealSteam(DB.Profiles[Src]^.ActiveSteam) and
       not IsRealSteam(DB.Profiles[Dst]^.ActiveSteam) then
      Say(Slot, Format('#%d is a Steam account, #%d is not: the merge would lose it. Use /zs_merge #%d #%d.',
        [DB.Profiles[Src]^.ID, DB.Profiles[Dst]^.ID, DB.Profiles[Dst]^.ID, DB.Profiles[Src]^.ID]), CLR_WARN)
    else if DB.Valid(Src) and DB.Valid(Dst) and (Src <> Dst) then
    begin
      { favourites, lists, friends and messages follow a merge of the panel only }
      if Cfg.MySQLEnabled then
        Website := Format('On a website the data of #%d stays behind; a merge in Admin -> Server data takes it along.',
          [DB.Profiles[Src]^.ID])
      else
        Website := '';
      AskConfirmation(Slot, OP_MERGE, '', DB.Profiles[Src]^.ID, DB.Profiles[Dst]^.ID,
        Format('merge #%d %s into #%d %s', [DB.Profiles[Src]^.ID, DB.Profiles[Src]^.ActiveName,
          DB.Profiles[Dst]^.ID, DB.Profiles[Dst]^.ActiveName]),
        MergeNote(DB.Profiles[Src]^, DB.Profiles[Dst]^, Cfg.MySQLEngine = MYSQL_PRIMARY), Website);
    end
    else
      Say(Slot, 'Usage: /zs_merge <#from> <#into>', CLR_WARN);
  end
  else if Cmd = 'zs_unregister' then
  begin
    Idx := FindProfileArg(DB, Arg);
    if DB.Valid(Idx) and IsRegistered(DB.Profiles[Idx]^) then
      AskConfirmation(Slot, OP_UNREGISTER, '', DB.Profiles[Idx]^.ID, 0,
        Format('remove the password and e-mail of #%d %s', [DB.Profiles[Idx]^.ID, DB.Profiles[Idx]^.ActiveName]))
    else
      Say(Slot, 'Usage: /zs_unregister <#id> (registered accounts only)', CLR_WARN);
  end
  else if Cmd = 'zs_setpass' then
  begin
    if Source = SRC_CHAT then
      Say(Slot, 'Use /zs_setpass, never in chat.', CLR_BAD)
    else if Length(W) = 3 then
    begin
      Idx := FindProfileArg(DB, W[1]);
      if not DB.Valid(Idx) then
        Say(Slot, 'No such account.', CLR_BAD)
      else
        AskConfirmation(Slot, OP_SETPASS, W[2], DB.Profiles[Idx]^.ID, 0,
          Format('set a new password for #%d %s', [DB.Profiles[Idx]^.ID, DB.Profiles[Idx]^.ActiveName]));
    end
    else
      Say(Slot, 'Usage: /zs_setpass <#id> <password>', CLR_WARN);
  end
  else if Cmd = 'zs_reload' then
    PushEvent(NewEvent(zeReloadConfig))
  { the repair of the points the balance paid before 5.8 (zs_fixpoints): a preview, or apply = a backup,
    then every change (RunPendingOp); no /yes - the rules take only what the payouts gave. It runs once:
    a second run would take back the check points paid out since (Server.PointsFixedAt) }
  else if Cmd = 'zs_fixpoints' then
  begin
    if (Length(W) > 2) or ((Length(W) = 2) and not SameText(Arg, 'apply')) then
      Say(Slot, 'Usage: /zs_fixpoints (what the repair of the points would change), /zs_fixpoints apply (do it)',
        CLR_WARN)
    else if DB.Server.PointsFixedAt > 0 then
    begin
      Say(Slot, Format('[ZitroStats] Points repair: applied on %s already, and it runs once.',
        [FormatDateTime('yyyy-mm-dd hh:nn', DB.Server.PointsFixedAt)]), CLR_WARN);
      Say(Slot, 'What it would take now are the check points and balance paid out since then.', CLR_WARN);
    end
    else
    begin
      FixBuildPlan(DB, Cfg, Fix);
      if Length(Fix.Changes) = 0 then
        Say(Slot, '[ZitroStats] Points repair: no account to change, nothing to do.', CLR_GOOD)
      else if Length(W) = 1 then
      begin
        Say(Slot, Format('[ZitroStats] Points repair, a preview (nothing changes): %d accounts would lose %d points.',
          [Length(Fix.Changes), Fix.Total]), CLR_WARN);
        FixPointsReport(Self, Slot, Fix);
        Say(Slot, 'It runs once: the check points pay the points taken back out to the active players', CLR_HINT);
        Say(Slot, 'over the next days, and a second run would take those payouts back again.', CLR_HINT);
        Say(Slot, FIX_NO_DATE, CLR_WARN);
        if Cfg.MySQLEngine = MYSQL_SHARED then
          Say(Slot, 'Engine = mysql: run it on one server of the database only, the others get the points from it.',
            CLR_WARN);
        Say(Slot, 'Do it: /zs_fixpoints apply (a backup first; the changes go to ' + FixCsvPath(Self, '<date>') + ')',
          CLR_HINT);
      end
      else if FReadOnly or (Writer = nil) then
        Say(Slot, 'Nothing is changed, because nothing is saved: ' + LoadMessage, CLR_BAD)
      else if Pending.WaitingBackup then
        Say(Slot, 'Another operation is running, wait until it finishes.', CLR_WARN)
      else if (Pending.Kind <> OP_NONE) and (MonoMs <= Pending.Expires) then
        Say(Slot, Format('%s of %s waits for /yes (%d s left): try again then.', [OpDescription(Pending.Kind),
          Pending.AdminName, (Pending.Expires - MonoMs) div 1000 + 1]), CLR_WARN)
      else if DB.SnapshotActive then
        Say(Slot, 'A save is in progress, type /zs_fixpoints apply again in a few seconds.', CLR_WARN)
      else
      begin
        ClearPending;
        Pending.Kind := OP_FIXPOINTS;
        Pending.AdminSlot := Slot;
        Pending.AdminName := AdminLabel(Self, Slot);
        Pending.Expires := MonoMs + Int64(Max(5, Cfg.AdminConfirmSeconds)) * 1000;
        Pending.WaitingBackup := True;
        Pending.BackupName := BackupFileName('before-' + OpDescription(OP_FIXPOINTS));
        StartSnapshot(SNAP_PREOP, Pending.BackupName);
        Say(Slot, Format('[ZitroStats] Points repair of %d accounts: making a backup first...', [Length(Fix.Changes)]),
          CLR_GOOD);
        Say(Slot, FIX_NO_DATE, CLR_WARN);
      end;
    end;
  end
  { team balance: /bal [on|off], /mix, /swap, /move, /balexclude, /balinfo }
  { a climb server has no team balance - [Climb] switches it off, whatever [Balance] Enabled says - so /bal, /mix and
    /swap move nobody there; they say it as !bal and /balinfo do }
  else if (((Cmd = 'bal') and (Source <> SRC_CHAT)) or (Cmd = 'mix') or (Cmd = 'swap')) and ClimbOn then
  begin
    if (Cmd = 'bal') and SameText(Arg, 'on') then
      Say(Slot, '[Balance] Climb switches the team balance off, whatever [Balance] Enabled says.', CLR_WARN)
    else
      Say(Slot, '[Balance] ' + CLIMB_NO_BALANCE, CLR_WARN);
  end
  else if (Cmd = 'bal') and (Source <> SRC_CHAT) then
  begin
    Audit(AdminCommandLine(Self, Slot, Source, W));
    if SameText(Arg, 'off') then
      BalSetPaused(Slot, True)
    else if SameText(Arg, 'on') then
      BalSetPaused(Slot, False)
    else if Arg = '' then
      BalAdminCheck(Slot)
    else
      Say(Slot, 'Usage: /bal (a change now), /bal off, /bal on', CLR_WARN);
  end
  else if Cmd = 'balinfo' then
    CmdBalanceInfo(Self, Slot)
  else if Cmd = 'mix' then
    BalMix(Slot)
  else if Cmd = 'swap' then
  begin
    if Length(W) <> 3 then
      Say(Slot, 'Usage: /swap <player> <player> (slot, #id or a part of the name; a name with a space: its slot)',
        CLR_WARN)
    else
    begin
      Src := ResolvePlayerSlot(Self, W[1], Why);
      if Src = 0 then
        Say(Slot, '[Balance] ' + Why, CLR_WARN)
      else
      begin
        Dst := ResolvePlayerSlot(Self, W[2], Why);
        if Dst = 0 then
          Say(Slot, '[Balance] ' + Why, CLR_WARN)
        else
          BalSwap(Slot, Src, Dst);
      end;
    end;
  end
  else if Cmd = 'move' then
  begin
    if Length(W) < 3 then
      Say(Slot, 'Usage: /move <player> <alpha|bravo|charlie|delta|spec>', CLR_WARN)
    else if TeamFromText(W[High(W)]) <= 0 then
      Say(Slot, Format('[Balance] "%s" is no team: alpha, bravo, charlie, delta or spec (1-5).', [W[High(W)]]), CLR_WARN)
    else if ClimbOn and not ClimbMoveAllowed(TeamFromText(W[High(W)])) then
      Say(Slot, '[Balance] On a climb server /move takes a player to spec or to the climbers'' team: ' + ClimbMoveTeams +
        '.', CLR_WARN)
    else
    begin
      Who := Trim(Copy(RestAfterWords(JoinWords(W), 1), 1, Length(RestAfterWords(JoinWords(W), 1)) - Length(W[High(W)])));
      Src := ResolvePlayerSlot(Self, Who, Why);
      if Src = 0 then
        Say(Slot, '[Balance] ' + Why, CLR_WARN)
      else
        BalMoveTo(Slot, Src, TeamFromText(W[High(W)]));
    end;
  end
  else if Cmd = 'balexclude' then
  begin
    if Arg = '' then
      Say(Slot, 'Usage: /balexclude <player>', CLR_WARN)
    else
    begin
      Src := ResolvePlayerSlot(Self, Trim(RestAfterWords(JoinWords(W), 1)), Why);
      if Src = 0 then
        Say(Slot, '[Balance] ' + Why, CLR_WARN)
      else
        BalToggleExclude(Slot, Src);
    end;
  end
  else if (Cmd = 'zs_status') and (Arg = '') then
  begin
    { with a player name the command is the account audit in zs_commands }
    Say(Slot, Format('[ZitroStats %s] %d accounts, %d maps, %d online, read-only: %s', [ZS_VERSION_STR, DB.LiveProfiles,
      DB.MapCount, HumansOnline, BoolToStr(FReadOnly, 'YES', 'no')]), CLR_HINT);
    if Writer <> nil then
      Say(Slot, Format('journal gen %d, %d KB since snapshot, IO queue %d KB, dropped events %d',
        [Int64(Writer.Generation), Writer.JournalBytes div 1024, IO.PendingBytes div 1024, FEventsDropped]), CLR_HINT);
    { [Matrix] grows with the accounts, their maps and their rivals: what it holds now }
    Say(Slot, Format('[Matrix] %d player-on-map records, about %s MB in memory', [DB.PM.Count,
      FloatStr(DB.PM.ApproxBytes / 1048576, 1)]), CLR_HINT);
    if (DB.Server.ScoreFixes > 0) or (DB.Server.VoidedCaptures > 0) then
      Say(Slot, Format('score guard: %d point(s) taken back, %d capture(s) of them (integrity.log)',
        [DB.Server.ScoreFixes, DB.Server.VoidedCaptures]), CLR_HINT);
    if FReadOnly then
      Say(Slot, 'NOTHING IS SAVED: ' + LoadMessage, CLR_BAD)
    else if LoadMessage <> '' then
      Say(Slot, 'load: ' + LoadMessage, CLR_WARN);
    if SqlState <> nil then
      Say(Slot, SqlStatusText(Self), CLR_HINT);
    { not the same as nothing saved: the changes are on the disk }
    if FPrimary <> nil then
      if FPrimary.Status <> '' then
      begin
        Say(Slot, Format('the database does not answer now, %d change(s) wait on the disk until it does:',
          [FPrimary.Waiting]), CLR_WARN);
        Say(Slot, FPrimary.Status, CLR_WARN);
      end
      else
        Say(Slot, Format('mysql-primary: the changes reach the database, %d on the way', [FPrimary.Waiting]), CLR_HINT);
    if Identity.DirectoryError <> '' then
      Say(Slot, 'the shared accounts do not answer: ' + Identity.DirectoryError, CLR_WARN);
    { the fight log, when [FightLog] is on in the file }
    if Cfg.FightLogEnabled then
      Say(Slot, FightLogStatusText(Self), CLR_HINT);
    if Cfg.FightLogPaused then
      Say(Slot, 'deleting old fights is paused: a value or key of [FightLog] is wrong (' + Cfg.LimitErrors + ')', CLR_WARN)
    else if Cfg.LimitErrors <> '' then
      Say(Slot, 'limits of deleting with a wrong value (nothing more is deleted by them; after /zs_reload the value ' +
        'before stays): ' + Cfg.LimitErrors, CLR_WARN);
  end
  else if Cmd = 'zs_fightbudget' then
    FightBudgetLines(Self, Slot)
  { the copy to the website, without waiting for the database }
  else if Cmd = 'zs_mirror' then
    Say(Slot, MirrorStatusLine(Self, MonoMs), CLR_OBJECTIVE)
  { what the pruning of the matrix would take today, counted only (once in 10 s) }
  else if Cmd = 'zs_matrixpreview' then
    MatrixPreviewLine(Self, Slot, W)
  else
    Result := False;
end;

{ ---------------- HUD and welcome ---------------- }

procedure TZSEngine.RefreshHud(Slot: LongInt; Force: Boolean);
var
  Idx, k, n: LongInt;
  Text, Ev: AnsiString;
  A: TZSAction;
begin
  Idx := Identity.ProfileIndex(Slot);
  if not Cfg.HudEnabled or not DB.Valid(Idx) or not DB.Profiles[Idx]^.DisplayHUD or (Live[Slot].Team = TEAM_SPEC) then
  begin
    if ClimbOn then
      ClimbHudPublish(Slot, False, '');
    if Extra[Slot].HudText <> '' then
    begin
      A := NewAction(ACT_BIGTEXT, Slot, Cfg.HudColor, ' ');
      A.P1 := Cfg.HudLayer;
      A.P2 := Cfg.HudX;
      A.P3 := Cfg.HudY;
      A.F1 := Cfg.HudScale;
      A.F2 := 1;
      EmitAction(A);
      Extra[Slot].HudText := '';
    end;
    Extra[Slot].HudEvents := nil;
    Extra[Slot].HudUntil := nil;
    Exit;
  end;
  { the notes on one line: each stays [HUD] EventSeconds from the refresh that first shows it (a
    refresh a second; half a second of slack keeps a late or early tick from adding or taking one) }
  FitHudUntil(Extra[Slot]);
  Ev := '';
  n := 0;
  for k := 0 to High(Extra[Slot].HudEvents) do
  begin
    if Extra[Slot].HudUntil[k] = 0 then
      Extra[Slot].HudUntil[k] := GameTick + Max(1, Cfg.HudEventSeconds) * TICKS_PER_SECOND - TICKS_PER_SECOND div 2
    else if GameTick >= Extra[Slot].HudUntil[k] then
      Continue;
    Ev := Ev + '  ' + Extra[Slot].HudEvents[k];
    Extra[Slot].HudEvents[n] := Extra[Slot].HudEvents[k];
    Extra[Slot].HudUntil[n] := Extra[Slot].HudUntil[k];
    Inc(n);
  end;
  SetLength(Extra[Slot].HudEvents, n);
  SetLength(Extra[Slot].HudUntil, n);
  if Identity.Slots[Slot].Locked then
  begin
    if ClimbOn then
      ClimbHudPublish(Slot, False, '');
    Text := 'Not logged in - stats are not saved';
  end
  { [Climb]: the game thread draws the line - the time counted from the server's ticks }
  else if ClimbOn then
  begin
    ClimbHudPublish(Slot, True, Ev);
    Extra[Slot].HudText := '';
    Exit;
  end
  else
    Text := Format('Rank: %d/%d  Points: %d%s', [PlayerRank(Idx), DB.Ranks[RANK_POINTS].Count, DB.Profiles[Idx]^.Points, Ev]);
  if Force or (Text <> Extra[Slot].HudText) or
     (GameTick - Extra[Slot].HudSentTick >= Max(1, Cfg.HudRefreshSeconds) * TICKS_PER_SECOND) then
  begin
    A := NewAction(ACT_BIGTEXT, Slot, Cfg.HudColor, Text);
    A.P1 := Cfg.HudLayer;
    A.P2 := Cfg.HudX;
    A.P3 := Cfg.HudY;
    A.F1 := Cfg.HudScale;
    A.F2 := (Max(1, Cfg.HudRefreshSeconds) + 3) * TICKS_PER_SECOND;
    EmitAction(A);
    Extra[Slot].HudText := Text;
    Extra[Slot].HudSentTick := GameTick;
  end;
end;

const
  { R is the key of a restart whatever [Climb] ResetMethod says }
  CLIMB_FIRST_HINT = 'Reach the flag at the end of the map. R = start again.';

procedure TZSEngine.WelcomePlayer(Slot: LongInt);
var
  Idx, Mode, Rank, k: LongInt;
  Points: Double;
  Text: AnsiString;
  Lines: TInboxLines;
begin
  if Identity.IsPending(Slot) or (Live[Slot].Team = TEAM_SPEC) then
    Exit;
  Extra[Slot].Welcomed := True;
  Idx := Identity.ProfileIndex(Slot);
  if Cfg.WelcomeEnabled and DB.Valid(Idx) and not Identity.Slots[Slot].Locked then
  begin
    if ClimbOn then
    begin
      { the PURE place (!climbtop, the website) whatever the map or the mode; the mode the player climbs in now adds
        its own place when it has points }
      Rank := ClimbAccountRank(DB.Profiles[Idx]^.ID, CLIMB_PURE, Points);
      Text := Format('Welcome %s! Climb %s: ', [Live[Slot].Name, ClimbModeTitle(CLIMB_PURE)]);
      if Rank > 0 then
        Text := Text + Format('#%d, %s points.', [Rank, FloatStr(Points, 1)])
      else
        Text := Text + 'unranked.';
      Mode := ClimbModeOf(Slot);
      if ClimbCoopMap then Mode := CLIMB_COOP;
      if Mode <> CLIMB_PURE then
      begin
        k := ClimbAccountRank(DB.Profiles[Idx]^.ID, Mode, Points);
        if k > 0 then
          Text := Text + Format(' %s: #%d, %s points.', [ClimbModeTitle(Mode), k, FloatStr(Points, 1)]);
      end;
    end
    else
      Text := Format('Welcome %s! Rank %d/%d, %d points.', [Live[Slot].Name, PlayerRank(Idx), DB.Ranks[RANK_POINTS].Count,
        DB.Profiles[Idx]^.Points]);
    { who never finished a climb map has no rank to read about: he hears what to do }
    if ClimbOn and (DB.Profiles[Idx]^.ClimbFinishes = 0) then
    begin
      if Cfg.WelcomeBroadcast then
        for k := 1 to MAX_PLAYERS do
          if k <> Slot then
            Say(k, Text, CLR_GOOD);
      Say(Slot, Format('Welcome %s! ', [Live[Slot].Name]) + CLIMB_FIRST_HINT, CLR_GOOD);
    end
    else if Cfg.WelcomeBroadcast then
      Broadcast(Text, CLR_GOOD)
    else
      Say(Slot, Text, CLR_GOOD);
    { passwords are offered only to players without Steam }
    if not FReadOnly and not Identity.IsSteamSession(Slot) and not IsRegistered(DB.Profiles[Idx]^) then
      Say(Slot, 'Your stats belong to this computer. Protect them with a password: /register', CLR_HINT);
  end;
  VisitTell(Slot);
  { he spawned before his account was known }
  if Live[Slot].Alive then
    ClimbFirstNote(Slot);
  { the line about the website ([Messages] SiteWelcome), to the player only and also without the welcome;
    the new messages of the website follow when the mirror thread has read them (zs_mysql: InboxTick) }
  Lines := SiteWelcomeLines(Cfg.SiteWelcome, Cfg.SiteWelcomeText, Cfg.WebsiteUrl);
  for k := 0 to High(Lines) do
    Say(Slot, Lines[k], CLR_HINT);
end;

{ ---------------- developer API (game thread) ---------------- }

function ProfileStatValue(Engine: TZSEngine; const P: TPlayerProfile; Index, StatId: LongInt): Double;
var
  s, HS: LongInt;
begin
  case StatId of
    0: Result := P.Points;
    1: Result := P.Kills;
    2: Result := P.Deaths;
    3: if P.Deaths > 0 then Result := P.Kills / P.Deaths else Result := P.Kills;
    4: Result := PerformanceRating(P, Engine.Match.GameStyle, Engine.Match.Survival, Engine.Match.FriendlyFire, Engine.Cfg.RatingMode);
    5: Result := Engine.PlayerRank(Index);
    6: Result := P.TimePlayed;
    7:
      begin
        HS := 0;
        for s := 0 to WSLOT_COUNT - 1 do
          Inc(HS, P.Weapons[s].HSKills);
        Result := HS;
      end;
    8: if P.Shots > 0 then Result := Min(100.0, P.ShotsHits * 100.0 / P.Shots) else Result := 0;
    9: Result := P.FlagsScore;
    10: Result := P.Assist;
    11: Result := P.ClutchesWon;
    12: Result := P.MaxKillStreak;
    13: Result := P.DamageDealt;
    14: Result := P.DamageReceived;
    15: Result := P.ProneKills;
    16: Result := P.JetFlyTimeSeconds;
    17: Result := P.CampKills;
    18: Result := P.BinkRecoveryKills;
    19: Result := P.SpreeKills;
    20: Result := P.RampageKills;
    21: Result := P.DominatingSpreeKills;
    22: Result := P.UnstoppableKills;
    23: Result := P.GodlikeKills;
    24: Result := P.ShutDownKills;
    25: Result := P.FinisherKills;
    26: Result := P.FastestCapSeconds;
    27: Result := P.CarrierEscortKills;
    28: Result := P.FlagJuggles;
    29: Result := P.ContestedHolds;
    30: Result := P.LongestKillDistance;
    31: Result := P.Wins;
    32: Result := P.Loses;
    33: Result := P.ProtectionDays;
    34: Result := P.SeasonPoints;
    35: Result := GlickoConservative(P.Glicko[Engine.CurrentFamily], Engine.Cfg.GlickoConservative);
    36: Result := OpenSkillOrdinal(P.OpenSkill[Engine.CurrentFamily]);
    37: Result := P.ID;
    38: Result := Ord(IsRegistered(P));
    39: Result := P.Mmr[Engine.CurrentFamily].R;
    else Result := 0;
  end;
end;

{ The game thread asks these while the engine thread may hold the state lock (an event batch or a
  piece of a snapshot). Waiting there would stop the whole server, so a reader tries the lock
  once. Global statistics can reuse a previous value. Slot data requires a current binding. }
const
  API_CACHE_SIZE = 128;
  API_PROFILE_STAT = 2;
  API_TOP_PLAYER = 5;
  API_PROFILE_COUNT = 6;
  API_SERVER_PEAK = 7;

type
  TApiCacheEntry = record
    Key: Int64;
    Value: Double;
    Text: AnsiString;
  end;

var
  ApiCache: array[0..API_CACHE_SIZE - 1] of TApiCacheEntry;   { read and written by the game thread only }

function ApiKey(Kind, A, B: LongInt): Int64;
begin
  Result := (Int64(Kind) shl 56) xor (Int64(LongWord(A)) shl 24) xor Int64(LongWord(B));
end;

function ApiCacheSlot(Key: Int64): LongInt;
begin
  Result := LongInt((Key xor (Key shr 32)) and (API_CACHE_SIZE - 1));
end;

procedure ApiCachePut(Key: Int64; Value: Double; const Text: AnsiString);
var
  i: LongInt;
begin
  i := ApiCacheSlot(Key);
  ApiCache[i].Key := Key;
  ApiCache[i].Value := Value;
  ApiCache[i].Text := Text;
end;

procedure ApiCacheGet(Key: Int64; out Value: Double; out Text: AnsiString);
var
  i: LongInt;
begin
  i := ApiCacheSlot(Key);
  if ApiCache[i].Key = Key then
  begin
    Value := ApiCache[i].Value;
    Text := ApiCache[i].Text;
  end
  else
  begin
    Value := 0;
    Text := '';
  end;
end;

{ no retries and no yielding: on a server with one CPU every yield could hand the engine thread
  a whole time slice }
function TZSEngine.ApiTryLock: Boolean;
begin
  Result := TryEnterCriticalSection(StateLock) <> 0;
end;

function TZSEngine.ApiTrySlotLock(Slot: LongInt): Boolean;
begin
  Result := False;
  if not FReady or (Slot < 1) or (Slot > MAX_PLAYERS) or not ApiTryLock then Exit;
  { Join and leave are queued by the game before the worker can update Live and Identity. }
  Result := SlotValid(Slot) and (FEngineSession[Slot] = InterlockedCompareExchange(FInputSession[Slot], 0, 0));
  if not Result then LeaveCriticalSection(StateLock);
end;

function TZSEngine.ApiPlayerStat(Slot, StatId: LongInt): Double;
var
  Idx: LongInt;
begin
  Result := 0;
  if not ApiTrySlotLock(Slot) then
    Exit;
  try
    { a session that has not logged in to its registered account gets nothing of the account }
    Idx := Identity.StatsIndex(Slot);
    if DB.Valid(Idx) then
      Result := ProfileStatValue(Self, DB.Profiles[Idx]^, Idx, StatId);
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiProfileStat(ProfileId, StatId: LongInt): Double;
var
  Idx: LongInt;
  Key: Int64;
  Txt: AnsiString;
begin
  Result := 0;
  if not FReady then
    Exit;
  Key := ApiKey(API_PROFILE_STAT, ProfileId, StatId);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, Result, Txt);
    Exit;
  end;
  try
    Idx := DB.IndexOfId(ProfileId);
    if DB.Valid(Idx) then
      Result := ProfileStatValue(Self, DB.Profiles[Idx]^, Idx, StatId);
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, Result, '');
end;

function TZSEngine.ApiPlayerRank(Slot: LongInt): LongInt;
begin
  Result := 0;
  if not ApiTrySlotLock(Slot) then
    Exit;
  try
    Result := PlayerRank(Identity.StatsIndex(Slot));
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiPlayerName(Slot: LongInt): AnsiString;
begin
  Result := '';
  if not ApiTrySlotLock(Slot) then Exit;
  try
    Result := Live[Slot].Name;
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiTopPlayer(Rank: LongInt): AnsiString;
var
  Idx: LongInt;
  Key: Int64;
  V: Double;
begin
  Result := '';
  if not FReady then
    Exit;
  Key := ApiKey(API_TOP_PLAYER, Rank, 0);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, V, Result);
    Exit;
  end;
  try
    Idx := DB.Ranks[RANK_POINTS].At(Rank);
    if DB.Valid(Idx) then
      Result := DB.Profiles[Idx]^.ActiveName;
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, 0, Result);
end;

{ the same for another library on a thread of its own (AntiFake): it waits for the statistics
  instead of taking an older answer, and adds the SteamID after a tab; WithHwid (API 17,
  ZS_API_Top_Player_Copy2) the computer (HWID) of the account after another tab }
function TZSEngine.ApiTopPlayerWait(Rank: LongInt; WithHwid: Boolean): AnsiString;
var
  Idx: LongInt;
begin
  Result := '';
  if not FReady then
    Exit;
  EnterCriticalSection(StateLock);
  try
    if (Rank < 1) or (Rank > DB.Ranks[RANK_POINTS].Count) then
      Exit;
    Idx := DB.Ranks[RANK_POINTS].At(Rank);
    if DB.Valid(Idx) then
    begin
      Result := DB.Profiles[Idx]^.ActiveName + #9 + DB.Profiles[Idx]^.ActiveSteam;
      if WithHwid then
        Result := Result + #9 + DB.Profiles[Idx]^.ActiveHWID;
    end;
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiProfileCount: LongInt;
var
  Key: Int64;
  V: Double;
  Txt: AnsiString;
begin
  Result := 0;
  if not FReady then
    Exit;
  Key := ApiKey(API_PROFILE_COUNT, 0, 0);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, V, Txt);
    Exit(Round(V));
  end;
  try
    Result := DB.LiveProfiles;
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, Result, '');
end;

function TZSEngine.ApiServerPeak: LongInt;
var
  Key: Int64;
  V: Double;
  Txt: AnsiString;
begin
  Result := 0;
  if not FReady then
    Exit;
  Key := ApiKey(API_SERVER_PEAK, 0, 0);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, V, Txt);
    Exit(Round(V));
  end;
  try
    Result := DB.Server.PeakOnlineCount;
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, Result, '');
end;

function TZSEngine.ApiPlayerHud(Slot: LongInt): Boolean;
var
  Idx: LongInt;
begin
  Result := False;
  if not ApiTrySlotLock(Slot) then
    Exit;
  try
    { with [HUD] Enabled = 0 nobody sees the HUD, whatever the account says }
    Idx := Identity.ProfileIndex(Slot);
    Result := Cfg.HudEnabled and DB.Valid(Idx) and DB.Profiles[Idx]^.DisplayHUD;
  finally
    LeaveCriticalSection(StateLock);
  end;
end;
