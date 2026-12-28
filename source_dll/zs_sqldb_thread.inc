{ zs_sqldb_thread.inc - the thread that exchanges the changes with the database (part of zs_sqldb) }

constructor TSqlThread.Create(E: TZSEngine);
begin
  InitCriticalSection(FLock);
  FWake := RTLEventCreate;
  FHost := E.Cfg.MySQLHost;
  FPort := E.Cfg.MySQLPort;
  FDatabase := E.Cfg.MySQLDatabase;
  FUser := E.Cfg.MySQLUser;
  FPassword := E.Cfg.MySQLPassword;
  FServerKey := E.Cfg.MySQLServerPublicKey;
  FServerId := E.Cfg.MySQLServerID;
  FCodepage := E.Cfg.SourceCodepage;
  FreeOnTerminate := False;
  inherited Create(False);
end;

destructor TSqlThread.Destroy;
begin
  Disconnect;
  RTLEventDestroy(FWake);
  DoneCriticalSection(FLock);
  WipeString(FPassword);
  inherited Destroy;
end;

procedure TSqlThread.Connect;
var
  C: TMyConnection;
begin
  { a connection the database ended while it waited (a restart, wait_timeout) is made again here,
    instead of failing the exchange that finds it }
  if (FConn <> nil) and FConn.Usable then
    Exit;
  Disconnect;
  C := TMyConnection.Create;
  C.Host := FHost;
  C.Port := FPort;
  C.Database := FDatabase;
  C.User := FUser;
  C.Password := FPassword;
  C.ServerPublicKey := FServerKey;
  EnterCriticalSection(FLock);
  try
    FConn := C;
  finally
    LeaveCriticalSection(FLock);
  end;
  if FStop then
    FConn.Abort;
  FConn.Connect;
end;

procedure TSqlThread.Disconnect;
var
  C: TMyConnection;
begin
  EnterCriticalSection(FLock);
  try
    C := FConn;
    FConn := nil;
  finally
    LeaveCriticalSection(FLock);
  end;
  if C <> nil then
  begin
    try
      C.Close;
    except
    end;
    WipeString(C.Password);
    C.Free;
  end;
end;

procedure TSqlThread.Add(const O: TSyncOut);
begin
  if FOutCount >= Length(FRes.Rows) then
    SetLength(FRes.Rows, FOutCount * 2 + 64);
  FRes.Rows[FOutCount] := O;
  Inc(FOutCount);
end;

procedure TSqlThread.BadRow(Kind: Byte; Id: Int64; const Key: AnsiString);
begin
  SetLength(FRes.BadRows, Length(FRes.BadRows) + 1);
  FRes.BadRows[High(FRes.BadRows)] := RowName(Kind, Id, Key);
end;

function TSqlThread.ReadReceipt: Boolean;
var
  R: TMyResult;
  O: TSyncOut;
  i: LongInt;
begin
  Result := False;
  R := FConn.Query('SELECT row_no,kind,local_id,new_id,record_key,data,version,deleted,merged_into' +
    ' FROM zs_db_recovery WHERE server_id=' + MyInt(FServerId) + ' AND checkpoint=' +
    MyStr(FCheckpoint) + ' ORDER BY row_no');
  try
    if R.RowCount = 0 then Exit;
    for i := 0 to R.RowCount - 1 do
    begin
      if R.Int(i, 0) <> i then
        raise Exception.Create('incomplete offline recovery receipt');
      if i = 0 then Continue;
      O.Kind := R.Int(i, 1);
      O.Id := R.Int(i, 2);
      O.NewId := R.Int(i, 3);
      O.Key := R.Str(i, 4);
      O.Data := R.Str(i, 5);
      O.Version := R.Int(i, 6);
      O.Deleted := R.Int(i, 7) <> 0;
      O.MergedInto := R.Int(i, 8);
      O.Pushed := True;
      Add(O);
    end;
    if R.Int(0, 2) <> FOutCount then raise Exception.Create('incomplete offline recovery receipt');
    Result := True;
  finally
    R.Free;
  end;
end;

procedure TSqlThread.WriteReceipt;
var
  Rows: TMyBatch;
  Prefix: AnsiString;
  i: LongInt;
  O: TSyncOut;
begin
  FConn.Exec('DELETE FROM zs_db_recovery WHERE server_id=' + MyInt(FServerId));
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_db_recovery (server_id,row_no,checkpoint,kind,local_id,' +
    'new_id,record_key,data,version,deleted,merged_into) VALUES', '', 1024 * 1024);
  try
    Prefix := '(' + MyInt(FServerId) + ',';
    Rows.Add(Prefix + '0,' + MyStr(FCheckpoint) + ',0,' + MyInt(FOutCount) + ',0,' + MyBin('') + ',' +
      MyBin('') + ',0,0,0)');
    for i := 0 to FOutCount - 1 do
    begin
      O := FRes.Rows[i];
      Rows.Add(Prefix + MyInt(i + 1) + ',' + MyStr(FCheckpoint) + ',' + MyInt(O.Kind) + ',' +
        MyInt(O.Id) + ',' + MyInt(O.NewId) + ',' + MyBin(O.Key) + ',' + MyBin(O.Data) + ',' +
        MyInt(O.Version) + ',' + MyInt(Ord(O.Deleted)) + ',' + MyInt(O.MergedInto) + ')');
    end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
end;

{ The changes of this server go in: one transaction, after the turn on the seq row. Every row
  is read with a lock, merged with what this server changed since it last saw it, and written
  back with the next seq. }
procedure TSqlThread.Push;
var
  Seq: Int64;
  R: TMyResult;
  i, k, Target, Hops, Mark: LongInt;
  Cur, Base, Remote: TPlayerProfile;
  MC, MB, MR: TMapProfile;
  SC, SB, SR: TServerRecords;
  O: TSyncOut;
  Version: Int64;
  Data, Stamp, Sid, SeqText, Line: AnsiString;
  RowDeleted: Boolean;
  RowMerged: LongInt;
  Rows: TMyBatch;
  Written: TStringList;

  { the row of one account, locked: its version, data, and where it went when it is gone }
  function LockAccount(Id: LongInt; out V: Int64; out D: AnsiString; out Del: Boolean; out Merged: LongInt): Boolean;
  var
    Q: TMyResult;
  begin
    Q := FConn.Query('SELECT version, data, deleted, merged_into FROM zs_db_accounts WHERE id = ' + MyInt(Id) + ' FOR UPDATE');
    try
      Result := Q.RowCount > 0;
      if Result then
      begin
        V := Q.Int(0, 0);
        D := Q.Str(0, 1);
        Del := Q.Int(0, 2) <> 0;
        Merged := Q.Int(0, 3);
      end
      else
      begin
        V := 0;
        D := '';
        Del := False;
        Merged := 0;
      end;
    finally
      Q.Free;
    end;
  end;

  { a new account: the one the database already has for the same SteamID or, without Steam, the
    same computer; 0 = none }
  function SameAccount(const Steam, Hwid: AnsiString): LongInt;
  var
    Q: TMyResult;
  begin
    Result := 0;
    if Steam <> '' then
      Q := FConn.Query('SELECT id FROM zs_db_accounts WHERE steam = ' + MyStr(Steam) +
        ' AND deleted = 0 ORDER BY id LIMIT 1 FOR UPDATE')
    else if Hwid <> '' then
      Q := FConn.Query('SELECT id FROM zs_db_accounts WHERE steam IS NULL AND hwid_key = ' + MyStr(Hwid) +
        ' AND deleted = 0 ORDER BY id LIMIT 1 FOR UPDATE')
    else
      Exit;
    try
      if Q.RowCount > 0 then
        Result := Q.Int(0, 0);
    finally
      Q.Free;
    end;
  end;

  function NewAccountId: LongInt;
  begin
    Result := TakeAccountIds(FConn, 1);
  end;

begin
  if Length(FItems) = 0 then
    Exit;
  Stamp := MyDate(Now);
  Sid := MyInt(FServerId);
  FConn.Exec('START TRANSACTION');
  try
    { without the row the writers would not take turns, and the other servers would not read
      what goes in }
    Seq := MetaValue(FConn, 'seq', True);
    if Seq < 0 then
      raise EMyError.CreateCode(0, 'the row seq of zs_db_meta is missing');
    if (FCheckpoint <> '') and ReadReceipt then
    begin
      FConn.Exec('COMMIT');
      Exit;
    end;
    { a push of before the last stop whose COMMIT was not answered: its mark says whether it went in.
      When it did, the records it carried go from what it sent, or their changes would count twice; when not,
      from the bases they had. Only this server writes its mark, and this push writes it next. }
    if FUnsureSeq > 0 then
    begin
      FRes.UnsureLanded := MetaValue(FConn, 'push_' + IntToStr(FServerId), False) = FUnsureSeq;
      if FRes.UnsureLanded then
        for i := 0 to High(FItems) do
          if FItems[i].HasLanded then
            FItems[i].Base := FItems[i].Landed;
      FRes.UnsureDone := True;
    end;
    Inc(Seq);
    SeqText := MyInt(Seq);

    { accounts }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_db_accounts (id, steam, hwid_key, name, points, kills, deaths, ' +
      'playtime_sec, last_seen, data, version, seq, deleted, merged_into, updated_by, updated_at) VALUES',
      'ON DUPLICATE KEY UPDATE steam = VALUES(steam), hwid_key = VALUES(hwid_key), name = VALUES(name), points = VALUES(points), ' +
      'kills = VALUES(kills), deaths = VALUES(deaths), playtime_sec = VALUES(playtime_sec), last_seen = VALUES(last_seen), ' +
      'data = VALUES(data), version = VALUES(version), seq = VALUES(seq), deleted = VALUES(deleted), ' +
      'merged_into = VALUES(merged_into), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)', 1024 * 1024);
    { the account rows of this push so far, by number }
    Written := TStringList.Create;
    try
      Written.Sorted := True;
      Written.Duplicates := dupIgnore;
      for i := 0 to High(FItems) do
      begin
        if FStop then
          Break;
        if FItems[i].Kind <> SK_ACCOUNT then
          Continue;
        Target := FItems[i].Id;
        O.Kind := SK_ACCOUNT;
        O.Id := FItems[i].Id;
        O.NewId := 0;
        O.Key := '';
        O.Deleted := False;
        O.MergedInto := 0;
        O.Pushed := True;
        if not DecodeP(FItems[i].Snap, Cur) or not DecodeP(FItems[i].Base, Base) then
          Continue;
        k := 0;
        if FItems[i].IsNew then
        begin
          { new here: the same player may already be in the database }
          k := SameAccount(FItems[i].Steam, FItems[i].Hwid);
          if k > 0 then
            Target := k;
        end;
        { an account that was merged away on another server: its changes go to the one it went into }
        Hops := 0;
        while True do
        begin
          { a row this push has written already (two accounts of this server that go into one): the
            rows still waiting in the batch go in first, or this one would be merged onto the row
            as it was and the batch would write the first one's changes over }
          if Written.IndexOf(IntToStr(Target)) >= 0 then
            Rows.Flush;
          if not LockAccount(Target, Version, Data, RowDeleted, RowMerged) then
          begin
            Data := '';
            Version := 0;
            Break;
          end;
          if RowDeleted and (RowMerged > 0) and (Hops < 5) then
          begin
            Target := RowMerged;
            Inc(Hops);
            Continue;
          end;
          { a new account whose number another account has: it gets a number of its own }
          if FItems[i].IsNew and (k = 0) and (Data <> '') then
          begin
            Target := NewAccountId;
            Data := '';
            Version := 0;
          end;
          Break;
        end;
        { a new computer account goes into the account of the same computer, as at the first start
          (JoinDatabase) - a password set here comes along - unless that account has a password:
          the player of a registered account joins it by logging in, and a session here would play
          on it without one }
        if FItems[i].IsNew and (k > 0) and (FItems[i].Steam = '') and (Data <> '') then
          if not DecodeP(Data, Remote) or (Remote.PassHash <> '') then
          begin
            Target := NewAccountId;
            Data := '';
            Version := 0;
          end;
        if Data <> '' then
        begin
          if not DecodeP(Data, Remote) then
          begin
            BadRow(SK_ACCOUNT, Target);
            Continue;
          end;
          Merge3Profile(Cur, Base, Remote);
        end;
        Cur.ID := Target;
        Cur.MergedInto := 0;
        O.NewId := Target;
        O.Data := EncodeProfile(Cur);
        O.Version := Version + 1;
        Line := '(' + MyInt(Target) + ', ' + SteamValue(Cur.ActiveSteam) + ', ' + KeyValue(HwidKey(Cur));
        Line := Line + ', ' + MyStrMax(CodepageToUtf8(Cur.ActiveName, FCodepage), 64) + ', ' + MyInt(Cur.Points) + ', ' +
          MyInt(Cur.Kills) + ', ' + MyInt(Cur.Deaths) + ', ' + MyInt(Cur.TimePlayed) + ', ' + MyDate(Cur.LastPlayedTime) + ', ' +
          MyBin(O.Data) + ', ' + MyInt(O.Version) + ', ' + SeqText + ', 0, 0, ' + Sid + ', ' + Stamp + ')';
        Rows.Add(Line);
        Written.Add(IntToStr(Target));
        Add(O);
      end;
      Rows.Flush;
    finally
      Written.Free;
      Rows.Free;
    end;

    { accounts that are gone here }
    for i := 0 to High(FItems) do
      if (FItems[i].Kind = SK_DELETE) and not FStop then
        FConn.Exec('UPDATE zs_db_accounts SET deleted = 1, merged_into = ' + MyInt(FItems[i].MergedInto) +
          ', version = version + 1, seq = ' + SeqText + ', updated_by = ' + Sid + ', updated_at = ' + Stamp +
          ' WHERE id = ' + MyInt(FItems[i].Id));

    { maps, by name }
    for i := 0 to High(FItems) do
    begin
      if (FItems[i].Kind <> SK_MAP) or FStop then
        Continue;
      if not DecodeM(FItems[i].Snap, MC) or not DecodeM(FItems[i].Base, MB) then
        Continue;
      R := FConn.Query('SELECT id, version, data FROM zs_db_maps WHERE name = ' +
        MyStrMax(CodepageToUtf8(FItems[i].Key, FCodepage), 64) + ' FOR UPDATE');
      try
        if R.RowCount > 0 then
        begin
          k := R.Int(0, 0);
          Version := R.Int(0, 1);
          Data := R.Str(0, 2);
        end
        else
        begin
          k := 0;
          Version := 0;
          Data := '';
        end;
      finally
        R.Free;
      end;
      if Data <> '' then
      begin
        if not DecodeM(Data, MR) then
        begin
          BadRow(SK_MAP, k, FItems[i].Key);
          Continue;
        end;
        Merge3Map(MC, MB, MR);
      end;
      if k <= 0 then
      begin
        R := FConn.Query('SELECT value FROM zs_db_meta WHERE name = ''next_map'' FOR UPDATE');
        try
          k := R.Int(0, 0);
        finally
          R.Free;
        end;
        FConn.Exec('UPDATE zs_db_meta SET value = value + 1 WHERE name = ''next_map''');
      end;
      MC.ID := k;
      O.Kind := SK_MAP;
      O.Id := k;
      O.NewId := k;
      O.Key := FItems[i].Key;
      O.Data := EncodeMap(MC);
      O.Version := Version + 1;
      O.Deleted := False;
      O.MergedInto := 0;
      O.Pushed := True;
      FConn.Exec('INSERT INTO zs_db_maps (name, id, plays, kills, playtime_sec, data, version, seq, updated_by, updated_at) VALUES (' +
        MyStrMax(CodepageToUtf8(FItems[i].Key, FCodepage), 64) + ', ' + MyInt(k) + ', ' + MyInt(MC.ActiveMapPlays) + ', ' +
        MyInt(MC.Kills) + ', ' + MyInt(MC.ActiveTimePlays) + ', ' + MyBin(O.Data) + ', ' + MyInt(O.Version) + ', ' + SeqText +
        ', ' + Sid + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE id = VALUES(id), plays = VALUES(plays), kills = VALUES(kills), ' +
        'playtime_sec = VALUES(playtime_sec), data = VALUES(data), version = VALUES(version), seq = VALUES(seq), ' +
        'updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
      Add(O);
    end;

    { the server record: one row for all of them }
    for i := 0 to High(FItems) do
    begin
      if (FItems[i].Kind <> SK_SERVER) or FStop then
        Continue;
      if not DecodeS(FItems[i].Snap, SC) or not DecodeS(FItems[i].Base, SB) then
        Continue;
      R := FConn.Query('SELECT version, data FROM zs_db_server WHERE id = 1 FOR UPDATE');
      try
        if R.RowCount > 0 then
        begin
          Version := R.Int(0, 0);
          Data := R.Str(0, 1);
        end
        else
        begin
          Version := 0;
          Data := '';
        end;
      finally
        R.Free;
      end;
      if Data <> '' then
      begin
        if not DecodeS(Data, SR) then
        begin
          BadRow(SK_SERVER, 1);
          Continue;
        end;
        Merge3Server(SC, SB, SR);
      end;
      O.Kind := SK_SERVER;
      O.Id := 1;
      O.NewId := 1;
      O.Key := '';
      O.Data := EncodeServer(SC);
      O.Version := Version + 1;
      O.Deleted := False;
      O.MergedInto := 0;
      O.Pushed := True;
      FConn.Exec('INSERT INTO zs_db_server (id, data, version, seq, updated_by, updated_at) VALUES (1, ' + MyBin(O.Data) + ', ' +
        MyInt(O.Version) + ', ' + SeqText + ', ' + Sid + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE data = VALUES(data), ' +
        'version = VALUES(version), seq = VALUES(seq), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
      Add(O);
    end;

    { the season archives: written by the server that closed the season }
    for i := 0 to High(FItems) do
      if (FItems[i].Kind = SK_SEASON) and not FStop then
        FConn.Exec('INSERT INTO zs_db_seasons (id, data, seq, updated_by, updated_at) VALUES (' + MyInt(FItems[i].Id) + ', ' +
          MyBin(FItems[i].Snap) + ', ' + SeqText + ', ' + Sid + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE data = VALUES(data), ' +
          'seq = VALUES(seq), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');

    { the player-on-map records behind a savepoint: whatever goes wrong there is taken back alone,
      everything above goes in all the same, and the records wait for the next exchange - only a
      broken connection fails the whole push, as anywhere above }
    if not FStop then
    begin
      Mark := FOutCount;
      FConn.Exec('SAVEPOINT zs_pm');
      try
        PushPlayerMaps(SeqText, Sid, Stamp);
        FConn.Exec('RELEASE SAVEPOINT zs_pm');
      except
        on Ex: Exception do
        begin
          if (FCheckpoint <> '') or ((Ex is EMyError) and (EMyError(Ex).Code = 0)) then
            raise;
          FConn.Exec('ROLLBACK TO SAVEPOINT zs_pm');
          FOutCount := Mark;
          FRes.PMError := Ex.Message;
        end;
      end;
    end;

    if FCheckpoint <> '' then
    begin
      if FStop then raise Exception.Create('offline recovery interrupted');
      WriteReceipt;
    end;
    FConn.Exec('UPDATE zs_db_meta SET value = ' + SeqText + ' WHERE name = ''seq''');
    { the mark of this server's last write: a COMMIT whose answer is lost can be looked up (Landed) }
    FConn.Exec('INSERT INTO zs_db_meta (name, value) VALUES (' + MyStr('push_' + IntToStr(FServerId)) + ', ' + SeqText +
      ') ON DUPLICATE KEY UPDATE value = VALUES(value)');
    FCommitSeq := Seq;
    FConn.Exec('COMMIT');
    FCommitSeq := 0;
  except
    { an error the server answered with: the COMMIT, if it was sent, did not go in }
    if (ExceptObject is EMyError) and (EMyError(ExceptObject).Code <> 0) then
      FCommitSeq := 0;
    try
      if FConn.Connected then
        FConn.Exec('ROLLBACK');
    except
    end;
    raise;
  end;
  FRes.Seq := Max(FRes.Seq, Seq);
end;

{ The player-on-map records of this server go in, inside the push: each row read with a lock,
  merged three ways (Merge3PlayerMap) and written with the seq of the push; a record with nothing
  left becomes a removed row. A record of an account the database does not have (any more) does not
  go in - the exchange brings that account's removal - but a removal always does, once. }
procedure TSqlThread.PushPlayerMaps(const SeqText, Sid, Stamp: AnsiString);
var
  i, n: LongInt;
  R: TMyResult;
  Cur, Base, Remote: TPlayerMapStats;
  Version: Int64;
  Data, Name, Ids: AnsiString;
  Alive: TStringList;
  RowDeleted, Empty: Boolean;
  O: TSyncOut;

  { the accounts of the list that the database has }
  procedure AddAlive(const List: AnsiString);
  var
    Q: TMyResult;
    j: LongInt;
  begin
    Q := FConn.Query('SELECT id FROM zs_db_accounts WHERE deleted = 0 AND id IN (' + List + ')');
    try
      for j := 0 to Q.RowCount - 1 do
        Alive.Add(IntToStr(Q.Int(j, 0)));
    finally
      Q.Free;
    end;
  end;

begin
  Alive := TStringList.Create;
  try
    Alive.Sorted := True;
    Alive.Duplicates := dupIgnore;
    { one question per 500 accounts }
    Ids := '';
    n := 0;
    for i := 0 to High(FItems) do
      if (FItems[i].Kind = SK_PLAYERMAP) and (FItems[i].Snap <> '') then
      begin
        if Ids <> '' then
          Ids := Ids + ', ';
        Ids := Ids + MyInt(FItems[i].Id);
        Inc(n);
        if n >= 500 then
        begin
          AddAlive(Ids);
          Ids := '';
          n := 0;
        end;
      end;
    if Ids <> '' then
      AddAlive(Ids);

    for i := 0 to High(FItems) do
    begin
      if (FItems[i].Kind <> SK_PLAYERMAP) or FStop then
        Continue;
      if not DecodePM(FItems[i].Snap, Cur) or not DecodePM(FItems[i].Base, Base) then
        Continue;
      Name := MyStrMax(CodepageToUtf8(FItems[i].Key, FCodepage), 64);
      R := FConn.Query('SELECT version, data, deleted FROM zs_db_player_maps WHERE account_id = ' + MyInt(FItems[i].Id) +
        ' AND map_name = ' + Name + ' FOR UPDATE');
      try
        if R.RowCount > 0 then
        begin
          Version := R.Int(0, 0);
          Data := R.Str(0, 1);
          RowDeleted := R.Int(0, 2) <> 0;
        end
        else
        begin
          Version := 0;
          Data := '';
          RowDeleted := False;
        end;
      finally
        R.Free;
      end;
      if RowDeleted then
        Data := '';
      O.Kind := SK_PLAYERMAP;
      O.Id := FItems[i].Id;
      O.NewId := 0;
      O.Key := FItems[i].Key;
      { 1: the answer to a removal (a record and its removal may go in the same push) }
      O.MergedInto := Ord(FItems[i].Snap = '');
      O.Pushed := True;
      if (FItems[i].Snap <> '') and (Alive.IndexOf(IntToStr(FItems[i].Id)) < 0) then
      begin
        O.NewId := -1;
        O.Data := Data;
        O.Version := Version;
        O.Deleted := True;
        Add(O);
        Continue;
      end;
      if not DecodePM(Data, Remote) then
      begin
        BadRow(SK_PLAYERMAP, FItems[i].Id, FItems[i].Key);
        Continue;
      end;
      { a removal that is in already - made on two servers at once, or sent before the last stop - takes nothing away
        a second time: the row is gone, or made anew since, with less play time than the one that was removed }
      if (FItems[i].Snap = '') and ((Data = '') or (Remote.TimePlayed < Base.TimePlayed)) then
      begin
        O.Data := Data;
        O.Version := Version;
        O.Deleted := Data = '';
        Add(O);
        Continue;
      end;
      Merge3PlayerMap(Cur, Base, Remote);
      Cur.AccountId := FItems[i].Id;
      Cur.MapName := FItems[i].Key;
      Empty := PlayerMapEmpty(Cur);
      if Empty then
        O.Data := ''
      else
        O.Data := EncodePlayerMap(Cur);
      O.Version := Version + 1;
      O.Deleted := Empty;
      if Empty then
        Data := 'NULL'
      else
        Data := MyBin(O.Data);
      FConn.Exec('INSERT INTO zs_db_player_maps (account_id, map_name, kills, deaths, playtime_sec, last_played, data, ' +
        'version, seq, deleted, updated_by, updated_at) VALUES (' + MyInt(FItems[i].Id) + ', ' + Name + ', ' +
        MyInt(Cur.Kills) + ', ' + MyInt(Cur.Deaths) + ', ' + MyInt(Cur.TimePlayed) + ', ' + MyDate(Cur.LastPlayed) + ', ' +
        Data + ', ' + MyInt(O.Version) + ', ' + SeqText + ', ' + MyInt(Ord(Empty)) + ', ' + Sid + ', ' + Stamp +
        ') ON DUPLICATE KEY UPDATE kills = VALUES(kills), deaths = VALUES(deaths), playtime_sec = VALUES(playtime_sec), ' +
        'last_played = VALUES(last_played), data = VALUES(data), version = VALUES(version), seq = VALUES(seq), ' +
        'deleted = VALUES(deleted), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
      Add(O);
    end;
  finally
    Alive.Free;
  end;
end;

{ what the other servers wrote since the newest change this server knows }
procedure TSqlThread.Pull;
var
  C: TMyCursor;
  Top, From: Int64;
  O: TSyncOut;
  Since, Sid, Upto: AnsiString;
begin
  Top := MetaValue(FConn, 'seq', False);
  if Top < 0 then
    raise EMyError.CreateCode(0, 'the row seq of zs_db_meta is missing');
  FPullTop := Top;
  { the seq went back (a database restored from a backup, or another one): everything up to where
    it stands now is read again - the versions leave out what is known - and the engine says the
    server should be started again. High(Int64) asks for no changes at all (PushPending). }
  From := FPullSeq;
  if (Top < FPullSeq) and (FPullSeq <> High(Int64)) then
  begin
    FRes.SeqBack := True;
    From := 0;
  end;
  if Top <= From then
  begin
    if FRes.SeqBack then
      FRes.Seq := Top
    else
      FRes.Seq := Max(FRes.Seq, Top);
    Exit;
  end;
  Since := MyInt(From);
  Upto := MyInt(Top);
  Sid := MyInt(FServerId);
  C := FConn.Open('SELECT id, version, deleted, merged_into, data FROM zs_db_accounts WHERE seq > ' + Since +
    ' AND seq <= ' + Upto + ' AND updated_by <> ' + Sid);
  try
    while C.Next do
    begin
      O.Kind := SK_ACCOUNT;
      O.Id := C.Int(0);
      O.NewId := 0;
      O.Key := '';
      O.Version := C.Int(1);
      O.Deleted := C.Int(2) <> 0;
      O.MergedInto := C.Int(3);
      O.Data := C.Str(4);
      O.Pushed := False;
      Add(O);
    end;
  finally
    C.Free;
  end;
  C := FConn.Open('SELECT name, id, version, data FROM zs_db_maps WHERE seq > ' + Since + ' AND seq <= ' + Upto +
    ' AND updated_by <> ' + Sid);
  try
    while C.Next do
    begin
      O.Kind := SK_MAP;
      O.Key := Utf8ToCodepage(C.Str(0), FCodepage);
      O.Id := C.Int(1);
      O.NewId := 0;
      O.Version := C.Int(2);
      O.Data := C.Str(3);
      O.Deleted := False;
      O.MergedInto := 0;
      O.Pushed := False;
      Add(O);
    end;
  finally
    C.Free;
  end;
  C := FConn.Open('SELECT version, data FROM zs_db_server WHERE id = 1 AND seq > ' + Since + ' AND seq <= ' + Upto +
    ' AND updated_by <> ' + Sid);
  try
    while C.Next do
    begin
      O.Kind := SK_SERVER;
      O.Id := 1;
      O.NewId := 0;
      O.Key := '';
      O.Version := C.Int(0);
      O.Data := C.Str(1);
      O.Deleted := False;
      O.MergedInto := 0;
      O.Pushed := False;
      Add(O);
    end;
  finally
    C.Free;
  end;
  C := FConn.Open('SELECT id, data FROM zs_db_seasons WHERE seq > ' + Since + ' AND seq <= ' + Upto +
    ' AND updated_by <> ' + Sid);
  try
    while C.Next do
    begin
      O.Kind := SK_SEASON;
      O.Id := C.Int(0);
      O.NewId := 0;
      O.Key := '';
      O.Version := 0;
      O.Data := C.Str(1);
      O.Deleted := False;
      O.MergedInto := 0;
      O.Pushed := False;
      Add(O);
    end;
  finally
    C.Free;
  end;
  if FRes.SeqBack then
    FRes.Seq := Top
  else
    FRes.Seq := Max(FRes.Seq, Top);
end;

{ The player-on-map records the other servers wrote, read from a place of their own (FPMPullSeq)
  up to where Pull read: an error the database answers here leaves them for the next exchange and
  lets the rest of this one go on; a broken connection fails the pull as anywhere in it. }
procedure TSqlThread.PullPlayerMaps;
var
  C: TMyCursor;
  From: Int64;
  O: TSyncOut;
begin
  FRes.PMSeq := FPMPullSeq;
  { High(Int64): no changes asked for (PushPending) }
  if FPMPullSeq = High(Int64) then
    Exit;
  From := FPMPullSeq;
  { the seq went back: everything again (the versions leave out what is known) }
  if FPullTop < From then
    From := 0;
  if FPullTop <= From then
  begin
    FRes.PMSeq := FPullTop;
    Exit;
  end;
  try
    C := FConn.Open('SELECT account_id, map_name, version, deleted, data FROM zs_db_player_maps WHERE seq > ' +
      MyInt(From) + ' AND seq <= ' + MyInt(FPullTop) + ' AND updated_by <> ' + MyInt(FServerId));
    try
      while C.Next do
      begin
        O.Kind := SK_PLAYERMAP;
        O.Id := C.Int(0);
        O.NewId := 0;
        O.Key := Utf8ToCodepage(C.Str(1), FCodepage);
        O.Version := C.Int(2);
        O.Deleted := C.Int(3) <> 0;
        if O.Deleted then
          O.Data := ''
        else
          O.Data := C.Str(4);
        O.MergedInto := 0;
        O.Pushed := False;
        Add(O);
      end;
    finally
      C.Free;
    end;
    FRes.PMSeq := FPullTop;
  except
    on Ex: EMyError do
    begin
      if Ex.Code = 0 then
        raise;
      FRes.PMError := Ex.Message;
    end;
  end;
end;

{ a block of account numbers for the accounts this server makes }
procedure TSqlThread.TakeIds;
var
  First: LongInt;
begin
  FConn.Exec('START TRANSACTION');
  try
    First := TakeAccountIds(FConn, ID_BLOCK);
    FConn.Exec('COMMIT');
  except
    try
      if FConn.Connected then
        FConn.Exec('ROLLBACK');
    except
    end;
    raise;
  end;
  FRes.IdFrom := First;
  FRes.IdTo := First + ID_BLOCK;
end;

{ one server for a job of the day: whoever writes the new day first }
procedure TSqlThread.ClaimJobs;
var
  i: LongInt;
  R: TMyResult;
begin
  for i := 0 to High(FJobs) do
  begin
    FConn.Exec('INSERT INTO zs_db_jobs (job, day, server_id, taken_at) VALUES (' + MyStr(FJobs[i].Job) + ', ' +
      MyInt(FJobs[i].Day) + ', ' + MyInt(FServerId) + ', ' + MyDate(Now) + ') ON DUPLICATE KEY UPDATE ' +
      'server_id = IF(day < VALUES(day), VALUES(server_id), server_id), ' +
      'taken_at = IF(day < VALUES(day), VALUES(taken_at), taken_at), day = GREATEST(day, VALUES(day))');
    R := FConn.Query('SELECT day, server_id FROM zs_db_jobs WHERE job = ' + MyStr(FJobs[i].Job));
    try
      if (R.RowCount > 0) and (R.Int(0, 0) = FJobs[i].Day) and (R.Int(0, 1) = FServerId) then
        FJobs[i].Granted := 1
      else
        FJobs[i].Granted := -1;
    finally
      R.Free;
    end;
  end;
  FRes.Jobs := Copy(FJobs);
end;

{ after a COMMIT whose answer never came: True when that push is in the database (the mark of this
  server's last write holds its seq), False when it is not or when that cannot be known now. The
  session the database may still hold for the lost connection is ended first (KILL): a transaction
  it left open goes back, a COMMIT under way finishes, and the locked read of the mark waits for
  either - an unlocked read could see the mark from before a COMMIT that is still being written,
  and the push would then be sent and counted a second time }
function TSqlThread.Landed(Seq, OldConnection: Int64; out Known: Boolean): Boolean;
begin
  Result := False;
  Known := False;
  if FStop then
    Exit;
  try
    Connect;
    if OldConnection > 0 then
      try
        FConn.Exec('KILL ' + IntToStr(OldConnection));
      except
        { the session is gone already (1094) or belongs to someone else (1095); a broken
          connection (code 0) leaves the answer unknown }
        on Ex: EMyError do
          if Ex.Code = 0 then
            raise;
      end;
    FConn.Exec('START TRANSACTION');
    try
      Result := MetaValue(FConn, 'push_' + IntToStr(FServerId), True) = Seq;
      { the database answered - in or not in is known now }
      Known := True;
    finally
      FConn.Exec('ROLLBACK');
    end;
  except
    Result := False;
    Disconnect;
  end;
end;

procedure TSqlThread.Execute;
var
  Have, Pulled, InDb, Known: Boolean;
  OldConnection, Owner: Int64;
  Tries, k: LongInt;
begin
  GuardWorkerThread;
  CrashThread(CT_SQL);
  while not FStop do
  begin
    RTLEventWaitFor(FWake, 1000);
    EnterCriticalSection(FLock);
    try
      Have := FHave;
    finally
      LeaveCriticalSection(FLock);
    end;
    if not Have or FStop then
      Continue;
    FOutCount := 0;
    FRes.Rows := nil;
    FRes.Ok := False;
    FRes.Error := '';
    FRes.Seq := FPullSeq;
    FRes.IdFrom := 0;
    FRes.IdTo := 0;
    FRes.Jobs := nil;
    FRes.Joined := False;
    FRes.NotJoined := False;
    FRes.SeqBack := False;
    FRes.CommitUnsure := False;
    FRes.UnsureSeq := 0;
    FRes.UnsureDone := False;
    FRes.UnsureLanded := False;
    FRes.PMSeq := FPMPullSeq;
    FRes.PMError := '';
    FRes.BadRows := nil;
    FCommitSeq := 0;
    try
      Connect;
      if (FIdSession <> FConn.ConnectionId) and not MyTakeLock(FConn, IdLock(FServerId), FIdSession, Owner) then
        raise Exception.Create(IdHeld(FServerId, Owner));
      if FCheckJoin then
      begin
        { the server started without the database: the numbers of its files are the database's
          only when it joined the database before; otherwise nothing may go in by them }
        PrepareTables(FConn);
        FRes.NotJoined := MetaValue(FConn, 'joined_' + IntToStr(FServerId), False) < 0;
        FRes.Joined := not FRes.NotJoined;
      end;
      if not FRes.NotJoined then
      begin
        Push;
        FRes.Ok := True;
        { the answers of the push are in; a failure after it only loses the news of this round }
        Pulled := False;
        try
          Pull;
          Pulled := True;
          PullPlayerMaps;
          if FNeedIds then
            TakeIds;
          if Length(FJobs) > 0 then
            ClaimJobs;
        except
          on Ex: Exception do
          begin
            FRes.Error := Ex.Message;
            { the next round reads the other servers' changes from where this one began: the seq
              of this push would skip the ones below it that were not read }
            if not Pulled then
              FRes.Seq := FPullSeq;
            Disconnect;
          end;
        end;
      end;
    except
      on Ex: Exception do
      begin
        FRes.Error := Ex.Message;
        OldConnection := 0;
        if FConn <> nil then
          OldConnection := FConn.ConnectionId;
        Disconnect;
        { the answer to the COMMIT was lost - whether it went in is looked up until the database says
          it (a lookup it does not answer is no "not in": the batch would go a second time and its counters
          count twice), or until the server stops }
        InDb := False;
        Known := False;
        if FCommitSeq > 0 then
        begin
          InDb := Landed(FCommitSeq, OldConnection, Known);
          Tries := 0;
          while not Known and not FStop do
          begin
            Inc(Tries);
            { in short pieces: a stop of the server does not wait for the end of it }
            for k := 1 to Min(5000, 250 * Tries) div 50 do
              if not FStop then
                Sleep(50);
            InDb := Landed(FCommitSeq, 0, Known);
          end;
        end;
        if (FCommitSeq > 0) and InDb then
        begin
          { only the answer to the COMMIT was lost: the push is in and its answers stand; nothing
            was read }
          FRes.Ok := True;
          FRes.Seq := FPullSeq;
        end
        else
        begin
          FRes.Ok := False;
          FRes.CommitUnsure := (FCommitSeq > 0) and not Known;
          if FRes.CommitUnsure then
            FRes.UnsureSeq := FCommitSeq;
          FOutCount := 0;
        end;
        FCommitSeq := 0;
      end;
    end;
    SetLength(FRes.Rows, FOutCount);
    EnterCriticalSection(FLock);
    try
      FHave := False;
      FDone := True;
      FItems := nil;
    finally
      LeaveCriticalSection(FLock);
    end;
  end;
end;

procedure TSqlThread.Submit(const Items: TSyncItems; const Jobs: TSyncJobs; PullSeq, PMPullSeq: Int64; NeedIds,
  CheckJoin: Boolean; const Checkpoint: AnsiString; UnsureSeq: Int64);
begin
  EnterCriticalSection(FLock);
  try
    FCheckpoint := Checkpoint;
    FUnsureSeq := UnsureSeq;
    FItems := Items;
    FJobs := Copy(Jobs);
    FPullSeq := PullSeq;
    FPMPullSeq := PMPullSeq;
    FNeedIds := NeedIds;
    FCheckJoin := CheckJoin;
    FHave := True;
    FDone := False;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TSqlThread.TakeResult(out R: TSyncResult): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FDone;
    if Result then
    begin
      R := FRes;
      FRes.Rows := nil;
      FRes.Jobs := nil;
      FRes.BadRows := nil;
      FDone := False;
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TSqlThread.StopAndWait;
begin
  FStop := True;
  EnterCriticalSection(FLock);
  try
    if FConn <> nil then
      FConn.Abort;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
  WaitFor;
end;
