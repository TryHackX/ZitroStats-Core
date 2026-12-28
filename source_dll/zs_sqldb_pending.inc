{ zs_sqldb_pending.inc - what waits for the database, beside the files (part of zs_sqldb) }

const
  PENDING_MAGIC = $4853535A;   { "ZSSH" }
  PENDING_FORMAT = 1;

type
  TPendAccount = record
    Id: LongInt;
    IsNew: Boolean;
    Base: AnsiString;
  end;
  TPendMap = record
    Name, Base: AnsiString;
  end;
  TPendPM = record
    AccountId: LongInt;
    MapName: AnsiString;
    IsNew: Boolean;
    Base: AnsiString;
  end;
  TPending = record
    Checkpoint: AnsiString;
    Accounts: array of TPendAccount;
    Maps: array of TPendMap;
    HasServer: Boolean;
    ServerBase: AnsiString;
    Seasons: array of LongInt;
    Deleted: TSyncDeletedArray;
    { the player-on-map records and their removals, after everything above (a file of an older
      library ends before them) }
    PlayerMaps: array of TPendPM;
    PMGone: TPMGoneArray;
  end;

function PendingPath(E: TZSEngine): AnsiString;
begin
  Result := StorePath(E.DataDir, ChangeFileExt(E.Cfg.SnapshotFile, '.shared'));
end;

const
  UNSURE_MAGIC = $5553535A;   { "ZSSU" }

{ the push whose COMMIT was not answered before the stop (TSqlState.UnsureSeq), beside the list of
  changes: its seq and what it sent of each record }
function UnsurePath(E: TZSEngine): AnsiString;
begin
  Result := PendingPath(E) + '.unsure';
end;

function WriteUnsure(E: TZSEngine; St: TSqlState): Boolean;
var
  FS: TFileStream;
  k, L: LongInt;
  V: Int64;

  procedure PutStr(const S: AnsiString);
  begin
    L := Length(S);
    FS.WriteBuffer(L, SizeOf(L));
    if L > 0 then
      FS.WriteBuffer(S[1], L);
  end;

begin
  Result := False;
  try
    FS := TFileStream.Create(UnsurePath(E) + '.tmp', fmCreate, &600);
    try
      L := LongInt(UNSURE_MAGIC);
      FS.WriteBuffer(L, SizeOf(L));
      L := E.Cfg.MySQLServerID;
      FS.WriteBuffer(L, SizeOf(L));
      V := St.UnsureSeq;
      FS.WriteBuffer(V, SizeOf(V));
      L := St.UnsureSent.Count;
      FS.WriteBuffer(L, SizeOf(L));
      for k := 0 to St.UnsureSent.Count - 1 do
      begin
        PutStr(St.UnsureSent[k]);
        PutStr(TSnapObj(St.UnsureSent.Objects[k]).Data);
      end;
    finally
      FS.Free;
    end;
    Result := ReplaceFile(UnsurePath(E) + '.tmp', UnsurePath(E));
  except
    on Ex: Exception do
      E.WriteServer('[ZitroStats] shared database: could not write ' + UnsurePath(E) + ' (' + Ex.Message + ')');
  end;
end;

procedure ReadUnsure(E: TZSEngine; St: TSqlState);
var
  FS: TFileStream;
  k, n, L: LongInt;
  V: Int64;
  Key: AnsiString;
  Snap: TSnapObj;

  function GetStr(out S: AnsiString): Boolean;
  begin
    S := '';
    Result := (FS.Read(L, SizeOf(L)) = SizeOf(L)) and (L >= 0) and (L <= 64 * 1024 * 1024);
    if Result and (L > 0) then
    begin
      SetLength(S, L);
      Result := FS.Read(S[1], L) = L;
    end;
  end;

begin
  St.UnsureSeq := 0;
  St.UnsureSent.Clear;
  if not FileExists(UnsurePath(E)) then
    Exit;
  try
    FS := TFileStream.Create(UnsurePath(E), fmOpenRead or fmShareDenyWrite);
    try
      if (FS.Read(L, SizeOf(L)) <> SizeOf(L)) or (L <> LongInt(UNSURE_MAGIC)) then Exit;
      if (FS.Read(L, SizeOf(L)) <> SizeOf(L)) or (L <> E.Cfg.MySQLServerID) then Exit;
      if (FS.Read(V, SizeOf(V)) <> SizeOf(V)) or (V <= 0) then Exit;
      if (FS.Read(n, SizeOf(n)) <> SizeOf(n)) or (n < 0) or (n > FS.Size) then Exit;
      for k := 1 to n do
      begin
        Snap := TSnapObj.Create;
        if not GetStr(Key) or not GetStr(Snap.Data) then
        begin
          Snap.Free;
          St.UnsureSent.Clear;
          Exit;
        end;
        St.UnsureSent.AddObject(Key, Snap);
      end;
      St.UnsureSeq := V;
    finally
      FS.Free;
    end;
  except
    St.UnsureSeq := 0;
    St.UnsureSent.Clear;
  end;
  if St.UnsureSeq = 0 then
    E.WriteServer('[ZitroStats] shared database: ' + UnsurePath(E) + ' could not be read - the push it names is ' +
      'taken as not gone in');
end;

{ the push of before the last stop was looked up (R.UnsureDone): when it went in, the records it carried
  that this push did not carry go from what it sent from now on; the file goes }
procedure SettleUnsure(E: TZSEngine; St: TSqlState; Landed: Boolean);
var
  k, Idx, Bar: LongInt;
  Key, Data: AnsiString;
  PR: PPlayerMapStats;
begin
  if Landed then
    for k := 0 to St.UnsureSent.Count - 1 do
    begin
      Key := St.UnsureSent[k];
      if (Key = '') or (St.InFlight.IndexOf(Key) >= 0) then
        Continue;
      Data := TSnapObj(St.UnsureSent.Objects[k]).Data;
      case Key[1] of
        'A':
          begin
            Idx := E.DB.IndexOfId(StrToIntDef(Copy(Key, 2, MaxInt), 0));
            if E.DB.Valid(Idx) then
              E.DB.Profiles[Idx]^.SyncBase := Data;
          end;
        'M':
          begin
            Idx := E.DB.FindMap(Copy(Key, 2, MaxInt), False);
            if Idx >= 0 then
              E.DB.Maps[Idx].SyncBase := Data;
          end;
        'S':
          E.DB.Server.SyncBase := Data;
        'P':
          begin
            Bar := Pos('|', Key);
            if Bar > 2 then
            begin
              PR := E.DB.PM.Find(StrToIntDef(Copy(Key, 2, Bar - 2), 0), Copy(Key, Bar + 1, MaxInt));
              if PR <> nil then
                PR^.SyncBase := Data;
            end;
          end;
      end;
    end;
  if Landed then
    E.WriteServer('[ZitroStats] shared database: the push that was not answered before the last stop had gone in')
  else
    E.WriteServer('[ZitroStats] shared database: the push that was not answered before the last stop had not gone ' +
      'in - its changes went in now');
  St.UnsureSeq := 0;
  St.UnsureSent.Clear;
  if FileExists(UnsurePath(E)) then
    SysUtils.DeleteFile(UnsurePath(E));
end;

{ Every record marked for the next exchange or on its way, with the state the database had
  before; nothing waiting removes the file. The engine thread calls it. }
function WritePending(E: TZSEngine; St: TSqlState): Boolean;
var
  Pend: TPending;
  k, n, Idx, Bar: LongInt;
  P: PPlayerProfile;
  PR: PPlayerMapStats;
  SI: TIntArray;
  D: TSyncDeletedArray;
  FS: TFileStream;
  Path, Key: AnsiString;

  function RemovePending: Boolean;
  begin
    Result := True;
    if FileExists(Path) and not SysUtils.DeleteFile(Path) then
    begin
      St.PendingOnDisk := True;
      Result := False;
      E.WriteServer('[ZitroStats] shared database: could not remove ' + Path);
    end
    else
      St.PendingOnDisk := False;
  end;

  procedure PutStr(const V: AnsiString);
  var
    L: LongInt;
  begin
    L := Length(V);
    FS.WriteBuffer(L, SizeOf(L));
    if L > 0 then FS.WriteBuffer(V[1], L);
  end;

  procedure PutInt(V: LongInt);
  begin
    FS.WriteBuffer(V, SizeOf(V));
  end;

begin
  Result := False;
  Path := PendingPath(E);
  St.PendingAt := MonoMs;
  { the list the start could neither read nor move aside stays as it is until it can be moved }
  if PendingStuck <> '' then
  begin
    if FileExists(PendingStuck) and
       not RenameFile(PendingStuck, PendingStuck + '.unreadable-' + FormatDateTime('yyyymmdd-hhnnss', Now)) then
      Exit(False);
    E.WriteServer('[ZitroStats] shared database: the unreadable list of changes was moved aside (*.unreadable-*)');
    PendingStuck := '';
  end;
  { a server that is not in the database by the numbers of its files keeps no list: its next start
    joins it with everything the files hold, and a list would go in by the wrong numbers }
  if St.Blocked <> '' then
  begin
    Exit(St.ListStays or RemovePending);
  end;
  Pend.Accounts := nil;
  Pend.Maps := nil;
  Pend.Seasons := nil;
  Pend.Deleted := nil;
  Pend.PlayerMaps := nil;
  Pend.PMGone := nil;
  { the player-on-map records marked or on their way, and the removals waiting or on their way }
  n := 0;
  for k := 0 to E.DB.PM.Places - 1 do
  begin
    PR := E.DB.PM.Items[k];
    if (PR = nil) or (not PR^.SyncDirty and (St.InFlight.IndexOf('P' + PMKey(PR^.AccountId, PR^.MapName)) < 0)) then
      Continue;
    if n >= Length(Pend.PlayerMaps) then
      SetLength(Pend.PlayerMaps, n * 2 + 16);
    Pend.PlayerMaps[n].AccountId := PR^.AccountId;
    Pend.PlayerMaps[n].MapName := PR^.MapName;
    Pend.PlayerMaps[n].IsNew := PR^.SyncBase = '';
    Pend.PlayerMaps[n].Base := PR^.SyncBase;
    Inc(n);
  end;
  SetLength(Pend.PlayerMaps, n);
  Pend.PMGone := E.DB.PM.GonePending;
  for k := 0 to St.InFlight.Count - 1 do
  begin
    Key := St.InFlight[k];
    Bar := Pos('|', Key);
    if (Key = '') or (Key[1] <> 'Q') or (Bar <= 2) then
      Continue;
    n := Length(Pend.PMGone);
    SetLength(Pend.PMGone, n + 1);
    Pend.PMGone[n].AccountId := StrToIntDef(Copy(Key, 2, Bar - 2), 0);
    Pend.PMGone[n].MapName := Copy(Key, Bar + 1, MaxInt);
    Pend.PMGone[n].Base := TSnapObj(St.InFlight.Objects[k]).Base;
  end;
  n := 0;
  for k := 0 to E.DB.ProfileCount - 1 do
  begin
    if not E.DB.Valid(k) then
      Continue;
    P := E.DB.Profiles[k];
    if not P^.SyncDirty and (St.InFlight.IndexOf('A' + IntToStr(P^.ID)) < 0) then
      Continue;
    if n >= Length(Pend.Accounts) then
      SetLength(Pend.Accounts, n * 2 + 16);
    Pend.Accounts[n].Id := P^.ID;
    Pend.Accounts[n].IsNew := P^.SyncBase = '';
    Pend.Accounts[n].Base := P^.SyncBase;
    Inc(n);
  end;
  SetLength(Pend.Accounts, n);
  n := 0;
  for k := 0 to E.DB.MapCount - 1 do
    if E.DB.Maps[k].SyncDirty or (St.InFlight.IndexOf('M' + E.DB.Maps[k].MapName) >= 0) then
    begin
      SetLength(Pend.Maps, n + 1);
      Pend.Maps[n].Name := E.DB.Maps[k].MapName;
      Pend.Maps[n].Base := E.DB.Maps[k].SyncBase;
      Inc(n);
    end;
  Pend.HasServer := E.DB.SyncServerPending or (St.InFlight.IndexOf('S') >= 0);
  Pend.ServerBase := E.DB.Server.SyncBase;
  SI := E.DB.SyncSeasonsPending;
  for k := 0 to High(SI) do
    if (SI[k] >= 0) and (SI[k] <= High(E.DB.Seasons)) then
    begin
      SetLength(Pend.Seasons, Length(Pend.Seasons) + 1);
      Pend.Seasons[High(Pend.Seasons)] := E.DB.Seasons[SI[k]].Id;
    end;
  D := E.DB.SyncDeletedPending;
  for k := 0 to St.InFlight.Count - 1 do
    case St.InFlight[k][1] of
      'N':
        begin
          SetLength(Pend.Seasons, Length(Pend.Seasons) + 1);
          Pend.Seasons[High(Pend.Seasons)] := StrToIntDef(Copy(St.InFlight[k], 2, MaxInt), 0);
        end;
      'D':
        begin
          Idx := Length(D);
          SetLength(D, Idx + 1);
          D[Idx].Id := TSnapObj(St.InFlight.Objects[k]).Id;
          D[Idx].MergedInto := TSnapObj(St.InFlight.Objects[k]).MergedInto;
        end;
    end;
  Pend.Deleted := D;
  try
    if (Length(Pend.Accounts) = 0) and (Length(Pend.Maps) = 0) and not Pend.HasServer and (Length(Pend.Seasons) = 0) and
       (Length(Pend.Deleted) = 0) and (Length(Pend.PlayerMaps) = 0) and (Length(Pend.PMGone) = 0) then
    begin
      Exit(RemovePending);
    end;
    FS := TFileStream.Create(Path + '.tmp', fmCreate, &600);
    try
      PutInt(LongInt(PENDING_MAGIC));
      PutInt(PENDING_FORMAT);
      PutInt(E.Cfg.MySQLServerID);
      PutStr(LowerCase(E.Cfg.MySQLDatabase));
      PutInt(Length(Pend.Accounts));
      for k := 0 to High(Pend.Accounts) do
      begin
        PutInt(Pend.Accounts[k].Id);
        PutInt(Ord(Pend.Accounts[k].IsNew));
        PutStr(Pend.Accounts[k].Base);
      end;
      PutInt(Length(Pend.Maps));
      for k := 0 to High(Pend.Maps) do
      begin
        PutStr(Pend.Maps[k].Name);
        PutStr(Pend.Maps[k].Base);
      end;
      PutInt(Ord(Pend.HasServer));
      PutStr(Pend.ServerBase);
      PutInt(Length(Pend.Seasons));
      for k := 0 to High(Pend.Seasons) do
        PutInt(Pend.Seasons[k]);
      PutInt(Length(Pend.Deleted));
      for k := 0 to High(Pend.Deleted) do
      begin
        PutInt(Pend.Deleted[k].Id);
        PutInt(Pend.Deleted[k].MergedInto);
      end;
      { [Matrix], after the rest: an older library reads the file up to here }
      PutInt(Length(Pend.PlayerMaps));
      for k := 0 to High(Pend.PlayerMaps) do
      begin
        PutInt(Pend.PlayerMaps[k].AccountId);
        PutStr(Pend.PlayerMaps[k].MapName);
        PutInt(Ord(Pend.PlayerMaps[k].IsNew));
        PutStr(Pend.PlayerMaps[k].Base);
      end;
      PutInt(Length(Pend.PMGone));
      for k := 0 to High(Pend.PMGone) do
      begin
        PutInt(Pend.PMGone[k].AccountId);
        PutStr(Pend.PMGone[k].MapName);
        PutStr(Pend.PMGone[k].Base);
      end;
      { Old readers ignore this trailer. Each durable publication has its own identity. }
      PutStr(MD5Print(MD5String(SecureRandomBytes(16))));
      RequireSync(FS.Handle);
    finally
      FS.Free;
    end;
    if not zs_fileio.ReplaceFile(Path + '.tmp', Path) then
      raise EInOutError.Create('cannot replace the pending file');
    St.PendingOnDisk := True;
    Result := True;
  except
    on Ex: Exception do
      E.WriteServer('[ZitroStats] shared database: ' + Path + ' could not be written (' + Ex.Message + ')');
  end;
end;

function SqlSaveCheckpoint(E: TZSEngine): Boolean;
var
  St: TSqlState;
begin
  St := State(E);
  if (St = nil) or (St.Online and not St.PendingOnDisk) then Exit(True);
  Result := WritePending(E, St);
end;

{ what waited beside the files, when it belongs to this server and this database }
function ReadPending(E: TZSEngine; out Pend: TPending): Boolean;
var
  FS: TFileStream;
  n, k, V: LongInt;
  S: AnsiString;

  function GetInt(out X: LongInt): Boolean;
  begin
    Result := FS.Read(X, SizeOf(X)) = SizeOf(X);
  end;

  function GetStr(out X: AnsiString): Boolean;
  var
    L: LongInt;
  begin
    X := '';
    Result := GetInt(L) and (L >= 0) and (L <= 64 * 1024 * 1024);
    if not Result or (L = 0) then
      Exit;
    SetLength(X, L);
    Result := FS.Read(X[1], L) = L;
  end;

begin
  Result := False;
  Pend.Accounts := nil;
  Pend.Maps := nil;
  Pend.HasServer := False;
  Pend.ServerBase := '';
  Pend.Seasons := nil;
  Pend.Deleted := nil;
  Pend.PlayerMaps := nil;
  Pend.PMGone := nil;
  if not FileExists(PendingPath(E)) then
    Exit;
  try
    FS := TFileStream.Create(PendingPath(E), fmOpenRead or fmShareDenyWrite);
    try
      if not GetInt(V) or (V <> LongInt(PENDING_MAGIC)) then Exit;
      if not GetInt(V) or (V <> PENDING_FORMAT) then Exit;
      if not GetInt(V) or (V <> E.Cfg.MySQLServerID) then Exit;
      if not GetStr(S) or (S <> LowerCase(E.Cfg.MySQLDatabase)) then Exit;
      { a count larger than the file is a damaged file, not a reason to reserve that much memory }
      if not GetInt(n) or (n < 0) or (n > FS.Size) then Exit;
      SetLength(Pend.Accounts, n);
      for k := 0 to n - 1 do
      begin
        if not GetInt(Pend.Accounts[k].Id) or not GetInt(V) or not GetStr(Pend.Accounts[k].Base) then Exit;
        Pend.Accounts[k].IsNew := V <> 0;
      end;
      if not GetInt(n) or (n < 0) or (n > FS.Size) then Exit;
      SetLength(Pend.Maps, n);
      for k := 0 to n - 1 do
        if not GetStr(Pend.Maps[k].Name) or not GetStr(Pend.Maps[k].Base) then Exit;
      if not GetInt(V) or not GetStr(Pend.ServerBase) then Exit;
      Pend.HasServer := V <> 0;
      if not GetInt(n) or (n < 0) or (n > FS.Size) then Exit;
      SetLength(Pend.Seasons, n);
      for k := 0 to n - 1 do
        if not GetInt(Pend.Seasons[k]) then Exit;
      if not GetInt(n) or (n < 0) or (n > FS.Size) then Exit;
      SetLength(Pend.Deleted, n);
      for k := 0 to n - 1 do
        if not GetInt(Pend.Deleted[k].Id) or not GetInt(Pend.Deleted[k].MergedInto) then Exit;
      { the player-on-map records ([Matrix]); a file an older library wrote ends before them }
      if FS.Position < FS.Size then
      begin
        if not GetInt(n) then Exit;
        if (n < 0) or (n > FS.Size) then Exit;
        SetLength(Pend.PlayerMaps, n);
        for k := 0 to n - 1 do
        begin
          if not GetInt(Pend.PlayerMaps[k].AccountId) or not GetStr(Pend.PlayerMaps[k].MapName) or not GetInt(V) or
             not GetStr(Pend.PlayerMaps[k].Base) then Exit;
          Pend.PlayerMaps[k].IsNew := V <> 0;
        end;
        if not GetInt(n) or (n < 0) or (n > FS.Size) then Exit;
        SetLength(Pend.PMGone, n);
        for k := 0 to n - 1 do
          if not GetInt(Pend.PMGone[k].AccountId) or not GetStr(Pend.PMGone[k].MapName) or
             not GetStr(Pend.PMGone[k].Base) then Exit;
      end;
      if FS.Position < FS.Size then
      begin
        if not GetStr(Pend.Checkpoint) or (Length(Pend.Checkpoint) <> 32) or (FS.Position <> FS.Size) then Exit;
      end
      else
        Pend.Checkpoint := MD5Print(MD5File(PendingPath(E)));
      Result := True;
    finally
      FS.Free;
    end;
  except
    Result := False;
  end;
end;

{ the waiting changes go into the next exchange, from the state the database had before them }
procedure ApplyPending(E: TZSEngine; const Pend: TPending);
var
  k, i, Idx: LongInt;
begin
  for k := 0 to High(Pend.Accounts) do
  begin
    Idx := E.DB.IndexOfId(Pend.Accounts[k].Id);
    if not E.DB.Valid(Idx) then
      Continue;
    if Pend.Accounts[k].IsNew then
      E.DB.Profiles[Idx]^.SyncBase := ''
    else
      E.DB.Profiles[Idx]^.SyncBase := Pend.Accounts[k].Base;
    E.DB.Profiles[Idx]^.SyncDirty := False;
    E.DB.SyncMark(Idx);
  end;
  for k := 0 to High(Pend.Maps) do
  begin
    Idx := E.DB.FindMap(Pend.Maps[k].Name, False);
    if Idx < 0 then
      Continue;
    E.DB.Maps[Idx].SyncBase := Pend.Maps[k].Base;
    E.DB.Maps[Idx].SyncDirty := False;
    E.DB.SyncMarkMap(Idx);
  end;
  if Pend.HasServer then
  begin
    E.DB.Server.SyncBase := Pend.ServerBase;
    E.DB.SyncMarkServer;
  end;
  for k := 0 to High(Pend.Seasons) do
    for i := 0 to High(E.DB.Seasons) do
      if E.DB.Seasons[i].Id = Pend.Seasons[k] then
        E.DB.TouchSeason(i);
  E.DB.RequeueDeleted(Pend.Deleted);
  for k := 0 to High(Pend.PlayerMaps) do
  begin
    Idx := E.DB.PM.FindNo(Pend.PlayerMaps[k].AccountId, E.DB.PM.MapNumber(Pend.PlayerMaps[k].MapName, False));
    if Idx < 0 then
      Continue;
    if Pend.PlayerMaps[k].IsNew then
      E.DB.PM.Items[Idx]^.SyncBase := ''
    else
      E.DB.PM.Items[Idx]^.SyncBase := Pend.PlayerMaps[k].Base;
    E.DB.PM.Items[Idx]^.SyncDirty := False;
    E.DB.PM.SyncMark(Idx);
  end;
  E.DB.PM.RequeueGone(Pend.PMGone);
end;

{ the batch could not be written: its changes wait for the next one }
procedure Requeue(E: TZSEngine; St: TSqlState);
var
  k, Idx: LongInt;
  Key: AnsiString;
  D: TSyncDeletedArray;
  Empty: TStringList;
begin
  D := nil;
  for k := 0 to St.InFlight.Count - 1 do
  begin
    Key := St.InFlight[k];
    case Key[1] of
      'A':
        begin
          Idx := E.DB.IndexOfId(StrToIntDef(Copy(Key, 2, MaxInt), 0));
          if E.DB.Valid(Idx) then
          begin
            E.DB.Profiles[Idx]^.SyncDirty := False;
            E.DB.SyncMark(Idx);
          end;
        end;
      'M':
        begin
          Idx := E.DB.FindMap(Copy(Key, 2, MaxInt), False);
          if Idx >= 0 then
          begin
            E.DB.Maps[Idx].SyncDirty := False;
            E.DB.SyncMarkMap(Idx);
          end;
        end;
      'S':
        E.DB.SyncMarkServer;
      'N':
        for Idx := 0 to High(E.DB.Seasons) do
          if E.DB.Seasons[Idx].Id = StrToIntDef(Copy(Key, 2, MaxInt), 0) then
            E.DB.TouchSeason(Idx);
      'D':
        begin
          SetLength(D, Length(D) + 1);
          D[High(D)].Id := TSnapObj(St.InFlight.Objects[k]).Id;
          D[High(D)].MergedInto := TSnapObj(St.InFlight.Objects[k]).MergedInto;
        end;
    end;
  end;
  E.DB.RequeueDeleted(D);
  { the player-on-map records and their removals }
  Empty := TStringList.Create;
  try
    RequeuePlayerMaps(E, St, Empty);
  finally
    Empty.Free;
  end;
end;
