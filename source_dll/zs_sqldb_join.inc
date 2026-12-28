{ zs_sqldb_join.inc - the start: the tables, the data of this server joined to the database, all of it read
  (part of zs_sqldb) }

procedure PrepareTables(C: TMyConnection);
var
  R: TMyResult;
  i: LongInt;
begin
  MyPrepareTable(C, 'zs_db_accounts', ACC_COLS, ACC_KEYS);
  MyPrepareTable(C, 'zs_db_maps', MAP_COLS, MAP_KEYS);
  MyPrepareTable(C, 'zs_db_server', SRV_COLS, SRV_KEYS);
  MyPrepareTable(C, 'zs_db_seasons', SEASON_COLS, SEASON_KEYS);
  MyPrepareTable(C, 'zs_db_meta', META_COLS, META_KEYS);
  MyPrepareTable(C, 'zs_db_recovery', REC_COLS, REC_KEYS);
  MyPrepareTable(C, 'zs_db_jobs', JOB_COLS, JOB_KEYS);
  MyPrepareTable(C, 'zs_db_player_maps', PM_COLS, PM_KEYS);
  { the servers take turns by row locks inside transactions: a table made by hand with another
    engine (MyISAM has neither) would let them write over each other's changes }
  R := C.Query('SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE() AND ' +
    'table_name IN (''zs_db_accounts'', ''zs_db_maps'', ''zs_db_server'', ''zs_db_seasons'', ''zs_db_meta'', ' +
    '''zs_db_jobs'', ''zs_db_player_maps'', ''zs_db_recovery'')');
  try
    for i := 0 to R.RowCount - 1 do
      if not SameText(R.Str(i, 1), 'InnoDB') then
        raise EMyError.CreateCode(0, Format('the table %s uses the engine %s, the shared database needs InnoDB ' +
          '(ALTER TABLE %s ENGINE = InnoDB)', [R.Str(i, 0), R.Str(i, 1), R.Str(i, 0)]));
  finally
    R.Free;
  end;
  C.Exec('INSERT IGNORE INTO zs_db_meta (name, value) VALUES (''seq'', 0), (''next_account'', 1), (''next_map'', 1)');
end;

function MetaValue(C: TMyConnection; const Name: AnsiString; Lock: Boolean): Int64;
var
  R: TMyResult;
  Q: AnsiString;
begin
  Q := 'SELECT value FROM zs_db_meta WHERE name = ' + MyStr(Name);
  if Lock then
    Q := Q + ' FOR UPDATE';
  R := C.Query(Q);
  try
    if R.RowCount > 0 then
      Result := R.Int(0, 0)
    else
      Result := -1;
  finally
    R.Free;
  end;
end;

{ the rivals of a record under the numbers of the database (Numbers: this server's number -> the
  database's, sorted); a rival no account of this server stands for goes }
function JoinRivals(const A: TPMRivalArray; Numbers: TStringList): TPMRivalArray;
var
  Keys: array of Int64;
  Order: TIntArray;
  Tmp: TPMRivalArray;
  i, j, n: LongInt;
begin
  Result := nil;
  Tmp := nil;
  SetLength(Tmp, Length(A));
  n := 0;
  for i := 0 to High(A) do
  begin
    j := Numbers.IndexOf(IntToStr(A[i].Id));
    if j < 0 then
      Continue;
    Tmp[n] := A[i];
    Tmp[n].Id := LongInt(PtrInt(Numbers.Objects[j]));
    Inc(n);
  end;
  SetLength(Keys, n);
  SetLength(Order, n);
  for i := 0 to n - 1 do
  begin
    Keys[i] := Tmp[i].Id;
    Order[i] := i;
  end;
  SortByKeys(Keys, Order);
  SetLength(Result, n);
  j := 0;
  for i := 0 to n - 1 do
    if (j > 0) and (Result[j - 1].Id = Tmp[Order[i]].Id) then
      SumFields(@Result[j - 1], @Tmp[Order[i]], PMRivalFields)
    else
    begin
      Result[j] := Tmp[Order[i]];
      Inc(j);
    end;
  SetLength(Result, j);
end;

{ The first time: this server's data goes into the shared database. An account of the same
  SteamID, or without Steam of the same computer, gets this server's numbers added - unless both
  have a password - and every other one comes in with a number of the database; the first server
  keeps its own numbers. Tried: this server was not in the database yet, so the join was begun
  (whether it went in or not, the numbers of the files are not the database's any more). }
function JoinDatabase(E: TZSEngine; C: TMyConnection; out Note: AnsiString; out Tried: Boolean): Boolean;
var
  R: TMyResult;
  BySteam, ByHwid, Taken, Numbers: TStringList;
  k, i, Id, Added, Merged, NextId, MaxId: LongInt;
  Key: AnsiString;
  Empty: Boolean;
  P: PPlayerProfile;
  Cur, Base, Remote: TPlayerProfile;
  MC, MB, MR: TMapProfile;
  SC, SB, SR: TServerRecords;
  PR: PPlayerMapStats;
  PMC, PMB, PMR: TPlayerMapStats;
  PMEmpty: Boolean;
  Seq, TopId: Int64;
  Stamp, Sid, SeqText, Data, Line, Name: AnsiString;
  Version: Int64;
  Rows: TMyBatch;
begin
  Result := False;
  Tried := False;
  Note := '';
  Added := 0;
  Merged := 0;
  Stamp := MyDate(Now);
  Sid := MyInt(E.Cfg.MySQLServerID);
  BySteam := TStringList.Create;
  ByHwid := TStringList.Create;
  Taken := TStringList.Create;
  Numbers := TStringList.Create;
  C.Exec('START TRANSACTION');
  try
    Seq := MetaValue(C, 'seq', True);
    if Seq < 0 then
      raise EMyError.CreateCode(0, 'the row seq of zs_db_meta is missing');
    Inc(Seq);
    SeqText := MyInt(Seq);
    if MetaValue(C, 'joined_' + IntToStr(E.Cfg.MySQLServerID), False) >= 0 then
    begin
      C.Exec('ROLLBACK');
      BySteam.Free;
      ByHwid.Free;
      Taken.Free;
      Numbers.Free;
      Exit(True);
    end;
    Tried := True;
    BySteam.Sorted := True;
    BySteam.Duplicates := dupIgnore;
    ByHwid.Sorted := True;
    ByHwid.Duplicates := dupIgnore;
    Taken.Sorted := True;
    Taken.Duplicates := dupIgnore;
    Numbers.Sorted := True;
    Numbers.Duplicates := dupIgnore;
    { every row, the removed ones too: no number a row has is handed out again (the write would
      take that row over), and of two rows of one SteamID or computer the lower number is the
      account, as in SameAccount }
    R := C.Query('SELECT id, steam, hwid_key, deleted FROM zs_db_accounts ORDER BY id');
    try
      Empty := R.RowCount = 0;
      TopId := 0;
      for i := 0 to R.RowCount - 1 do
      begin
        if R.Int(i, 0) > TopId then
          TopId := R.Int(i, 0);
        if R.Int(i, 3) <> 0 then
          Continue;
        if not R.IsNull(i, 1) and (R.Str(i, 1) <> '') then
          BySteam.AddObject(R.Str(i, 1), TObject(PtrInt(R.Int(i, 0))))
        else if not R.IsNull(i, 2) and (R.Str(i, 2) <> '') then
          ByHwid.AddObject(R.Str(i, 2), TObject(PtrInt(R.Int(i, 0))));
      end;
    finally
      R.Free;
    end;
    NextId := LongInt(Max(MetaValue(C, 'next_account', True), TopId + 1));
    MaxId := 0;
    Rows := TMyBatch.Create(C, 'INSERT INTO zs_db_accounts (id, steam, hwid_key, name, points, kills, deaths, ' +
      'playtime_sec, last_seen, data, version, seq, deleted, merged_into, updated_by, updated_at) VALUES',
      'ON DUPLICATE KEY UPDATE steam = VALUES(steam), hwid_key = VALUES(hwid_key), name = VALUES(name), points = VALUES(points), ' +
      'kills = VALUES(kills), deaths = VALUES(deaths), playtime_sec = VALUES(playtime_sec), last_seen = VALUES(last_seen), ' +
      'data = VALUES(data), version = VALUES(version), seq = VALUES(seq), deleted = 0, merged_into = 0, ' +
      'updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)', 1024 * 1024);
    try
      DecodeP(FreshProfile(E), Base);
      for k := 0 to E.DB.ProfileCount - 1 do
      begin
        if not E.DB.Valid(k) then
          Continue;
        P := E.DB.Profiles[k];
        Id := 0;
        if IsRealSteam(P^.ActiveSteam) then
        begin
          i := BySteam.IndexOf(P^.ActiveSteam);
          if i >= 0 then
            Id := PtrInt(BySteam.Objects[i]);
        end
        else
        begin
          Key := HwidKey(P^);
          i := -1;
          if Key <> '' then
            i := ByHwid.IndexOf(Key);
          if i >= 0 then
            Id := PtrInt(ByHwid.Objects[i]);
        end;
        { one account of the database takes one account of this server }
        if (Id > 0) and (Taken.IndexOf(IntToStr(Id)) >= 0) then
          Id := 0;
        Cur := P^;
        Version := 0;
        if Id > 0 then
        begin
          R := C.Query('SELECT version, data FROM zs_db_accounts WHERE id = ' + MyInt(Id) + ' FOR UPDATE');
          try
            if R.RowCount > 0 then
            begin
              Version := R.Int(0, 0);
              Data := R.Str(0, 1);
            end
            else
              Data := '';
          finally
            R.Free;
          end;
          if (Data <> '') and not DecodeP(Data, Remote) then
            raise UnreadableRow(SK_ACCOUNT, Id);
          if Data <> '' then
          begin
            { two accounts of one computer that both have a password: two owners, they stay apart }
            if not IsRealSteam(P^.ActiveSteam) and (P^.PassHash <> '') and (Remote.PassHash <> '') then
            begin
              Id := 0;
              Version := 0;
            end
            else
            begin
              UniqueProfileLists(Cur);
              Merge3Profile(Cur, Base, Remote, E.Cfg.NameHistoryLimit);
            end;
          end;
          if Id > 0 then
          begin
            Taken.Add(IntToStr(Id));
            Inc(Merged);
          end;
        end;
        if Id <= 0 then
        begin
          { the first server keeps its numbers; the others get new ones }
          if Empty then
            Id := P^.ID
          else
          begin
            Id := NextId;
            Inc(NextId);
          end;
          Inc(Added);
        end;
        if Id > MaxId then
          MaxId := Id;
        Cur.ID := Id;
        Numbers.AddObject(IntToStr(P^.ID), TObject(PtrInt(Id)));
        Data := EncodeProfile(Cur);
        Line := '(' + MyInt(Id) + ', ' + SteamValue(Cur.ActiveSteam) + ', ' + KeyValue(HwidKey(Cur));
        Rows.Add(Line + ', ' + MyStrMax(CodepageToUtf8(Cur.ActiveName, E.Cfg.SourceCodepage), 64) + ', ' +
          MyInt(Cur.Points) + ', ' + MyInt(Cur.Kills) + ', ' + MyInt(Cur.Deaths) + ', ' + MyInt(Cur.TimePlayed) + ', ' +
          MyDate(Cur.LastPlayedTime) + ', ' + MyBin(Data) + ', ' + MyInt(Version + 1) + ', ' + SeqText + ', 0, 0, ' + Sid +
          ', ' + Stamp + ')');
      end;
      Rows.Flush;
    finally
      Rows.Free;
    end;
    if MaxId >= NextId then
      NextId := MaxId + 1;
    C.Exec('UPDATE zs_db_meta SET value = ' + MyInt(NextId) + ' WHERE name = ''next_account''');

    { the maps, by name }
    ClearMap(MB);
    for k := 0 to E.DB.MapCount - 1 do
    begin
      MC := E.DB.Maps[k];
      MC.Heat := Copy(MC.Heat);
      R := C.Query('SELECT id, version, data FROM zs_db_maps WHERE name = ' +
        MyStrMax(CodepageToUtf8(MC.MapName, E.Cfg.SourceCodepage), 64) + ' FOR UPDATE');
      try
        if R.RowCount > 0 then
        begin
          Id := R.Int(0, 0);
          Version := R.Int(0, 1);
          Data := R.Str(0, 2);
        end
        else
        begin
          Id := 0;
          Version := 0;
          Data := '';
        end;
      finally
        R.Free;
      end;
      if (Data <> '') and not DecodeM(Data, MR) then
        raise UnreadableRow(SK_MAP, Id, MC.MapName);
      if Data <> '' then
        Merge3Map(MC, MB, MR);
      if Id <= 0 then
      begin
        Id := MetaValue(C, 'next_map', True);
        C.Exec('UPDATE zs_db_meta SET value = value + 1 WHERE name = ''next_map''');
      end;
      MC.ID := Id;
      C.Exec('INSERT INTO zs_db_maps (name, id, plays, kills, playtime_sec, data, version, seq, updated_by, updated_at) VALUES (' +
        MyStrMax(CodepageToUtf8(MC.MapName, E.Cfg.SourceCodepage), 64) + ', ' + MyInt(Id) + ', ' + MyInt(MC.ActiveMapPlays) + ', ' +
        MyInt(MC.Kills) + ', ' + MyInt(MC.ActiveTimePlays) + ', ' + MyBin(EncodeMap(MC)) + ', ' + MyInt(Version + 1) + ', ' +
        SeqText + ', ' + Sid + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE id = VALUES(id), plays = VALUES(plays), ' +
        'kills = VALUES(kills), playtime_sec = VALUES(playtime_sec), data = VALUES(data), version = VALUES(version), ' +
        'seq = VALUES(seq), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
    end;

    { the server record }
    SC := E.DB.Server;
    SC.Daily := Copy(SC.Daily);
    ClearServer(SB);
    R := C.Query('SELECT version, data FROM zs_db_server WHERE id = 1 FOR UPDATE');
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
    if (Data <> '') and not DecodeS(Data, SR) then
      raise UnreadableRow(SK_SERVER, 1);
    if Data <> '' then
      Merge3Server(SC, SB, SR);
    C.Exec('INSERT INTO zs_db_server (id, data, version, seq, updated_by, updated_at) VALUES (1, ' + MyBin(EncodeServer(SC)) + ', ' +
      MyInt(Version + 1) + ', ' + SeqText + ', ' + Sid + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE data = VALUES(data), ' +
      'version = VALUES(version), seq = VALUES(seq), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');

    { the season archives it has and the database does not }
    for k := 0 to High(E.DB.Seasons) do
      C.Exec('INSERT IGNORE INTO zs_db_seasons (id, data, seq, updated_by, updated_at) VALUES (' + MyInt(E.DB.Seasons[k].Id) +
        ', ' + MyBin(EncodeSeason(E.DB.Seasons[k])) + ', ' + SeqText + ', ' + Sid + ', ' + Stamp + ')');

    { the player-on-map records ([Matrix]) under the numbers of the database, their rivals too; a
      record of an account that joined one the database had is added to what the database holds
      for it. Behind a savepoint: whatever goes wrong there, the join goes in without them. }
    C.Exec('SAVEPOINT zs_join_pm');
    try
      ClearPlayerMap(PMB);
      for k := 0 to E.DB.PM.Places - 1 do
      begin
        PR := E.DB.PM.Items[k];
        if PR = nil then
          Continue;
        i := Numbers.IndexOf(IntToStr(PR^.AccountId));
        if i < 0 then
          Continue;
        Id := LongInt(PtrInt(Numbers.Objects[i]));
        PMC := PR^;
        PMC.Rivals := JoinRivals(PR^.Rivals, Numbers);
        PMC.AccountId := Id;
        Name := MyStrMax(CodepageToUtf8(PMC.MapName, E.Cfg.SourceCodepage), 64);
        Version := 0;
        if Taken.IndexOf(IntToStr(Id)) >= 0 then
        begin
          R := C.Query('SELECT version, data, deleted FROM zs_db_player_maps WHERE account_id = ' + MyInt(Id) +
            ' AND map_name = ' + Name + ' FOR UPDATE');
          try
            if R.RowCount > 0 then
            begin
              Version := R.Int(0, 0);
              if (R.Int(0, 2) = 0) and not DecodePM(R.Str(0, 1), PMR) then
                raise UnreadableRow(SK_PLAYERMAP, Id, PMC.MapName);
              if R.Int(0, 2) = 0 then
                Merge3PlayerMap(PMC, PMB, PMR);
            end;
          finally
            R.Free;
          end;
        end;
        PMEmpty := PlayerMapEmpty(PMC);
        if PMEmpty then
          Data := 'NULL'
        else
          Data := MyBin(EncodePlayerMap(PMC));
        C.Exec('INSERT INTO zs_db_player_maps (account_id, map_name, kills, deaths, playtime_sec, last_played, data, ' +
          'version, seq, deleted, updated_by, updated_at) VALUES (' + MyInt(Id) + ', ' + Name + ', ' + MyInt(PMC.Kills) +
          ', ' + MyInt(PMC.Deaths) + ', ' + MyInt(PMC.TimePlayed) + ', ' + MyDate(PMC.LastPlayed) + ', ' + Data + ', ' +
          MyInt(Version + 1) + ', ' + SeqText + ', ' + MyInt(Ord(PMEmpty)) + ', ' + Sid + ', ' + Stamp +
          ') ON DUPLICATE KEY UPDATE kills = VALUES(kills), deaths = VALUES(deaths), playtime_sec = VALUES(playtime_sec), ' +
          'last_played = VALUES(last_played), data = VALUES(data), version = VALUES(version), seq = VALUES(seq), ' +
          'deleted = VALUES(deleted), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
      end;
      C.Exec('RELEASE SAVEPOINT zs_join_pm');
    except
      on Ex: Exception do
      begin
        if (Ex is EMyError) and (EMyError(Ex).Code = 0) then
          raise;
        { the join is one whole: with the records of the maps left out, the mark "joined" below would make
          the next start skip them for good. Nothing goes in now; the files keep everything and the next start
          tries the whole join again. }
        E.WriteServer('[ZitroStats] shared database: the player-on-map records of this server did not go in (' +
          Ex.Message + '), the join is tried again at the next start');
        raise;
      end;
    end;

    C.Exec('INSERT INTO zs_db_meta (name, value) VALUES (' + MyStr('joined_' + IntToStr(E.Cfg.MySQLServerID)) + ', ' +
      MyInt(DateTimeToUnix(Now)) + ') ON DUPLICATE KEY UPDATE value = VALUES(value)');
    C.Exec('UPDATE zs_db_meta SET value = ' + SeqText + ' WHERE name = ''seq''');
    C.Exec('COMMIT');
    Note := Format('this server joined: %d accounts added, %d joined to accounts of other servers', [Added, Merged]);
    Result := True;
    { the new numbers of the accounts, for the climb times and runs of this server (SqlStart) }
    FreeAndNil(JoinIdMap);
    JoinIdMap := Numbers;
    Numbers := nil;
  except
    on Ex: Exception do
    begin
      try
        C.Exec('ROLLBACK');
      except
      end;
      Note := 'joining failed: ' + Ex.Message;
    end;
  end;
  BySteam.Free;
  ByHwid.Free;
  Taken.Free;
  Numbers.Free;
end;

{ the list of changes at the start could not be read: it is moved aside and kept (its changes did not
  go in - the console says where it is), or, when it cannot even be moved, left alone (PendingStuck) }
procedure KeepUnreadablePending(E: TZSEngine);
var
  Aside: AnsiString;
begin
  Aside := PendingPath(E) + '.unreadable-' + FormatDateTime('yyyymmdd-hhnnss', Now);
  if RenameFile(PendingPath(E), Aside) then
    E.WriteServer('[ZitroStats] shared database: ' + PendingPath(E) + ' could not be read (damaged, of another ' +
      'server or database, or held open): kept as ' + ExtractFileName(Aside) + ' - the changes in it did not go in')
  else
  begin
    PendingStuck := PendingPath(E);
    E.WriteServer('[ZitroStats] shared database: ' + PendingPath(E) + ' can neither be read nor moved (held open ' +
      'by another program?): it is left as it is, and no new list of changes is written over it until it can be ' +
      'moved aside');
  end;
end;

{ the climb times and runs of this server with the numbers the first join gave its accounts (Map: old
  number -> new number, JoinDatabase) - owners and the members of coop squads }
procedure RemapClimbIds(var S: TStoreState; Map: TStringList);

  function NewId(Old: LongInt): LongInt;
  var
    i: LongInt;
  begin
    i := Map.IndexOf(IntToStr(Old));
    if i >= 0 then
      Result := LongInt(PtrInt(Map.Objects[i]))
    else
      Result := Old;
  end;

var
  k, m: LongInt;
begin
  for k := 0 to S.ClimbCount - 1 do
    S.ClimbTimes[k].AccountId := NewId(S.ClimbTimes[k].AccountId);
  for k := 0 to S.ClimbRunCount - 1 do
  begin
    S.ClimbRuns[k].AccountId := NewId(S.ClimbRuns[k].AccountId);
    for m := 0 to High(S.ClimbRuns[k].Squad) do
      S.ClimbRuns[k].Squad[m].AccountId := NewId(S.ClimbRuns[k].Squad[m].AccountId);
  end;
end;

{ Everything of the shared database, read in one consistent view. An account, a map or the server record that cannot be
  read is taken from the files of this server, as of the last exchange: without its account a climb time would be
  removed as well. }
function LoadDatabase(E: TZSEngine; C: TMyConnection; out St: TStoreState; out Seq: Int64; out Note: AnsiString): Boolean;
var
  Cur: TMyCursor;
  P: PPlayerProfile;
  n, m, w, Own, Bad: LongInt;
  A: TSeasonArchive;
  PR: PPlayerMapStats;
  BadNames: AnsiString;

  procedure Unread(Kind: Byte; Id: Int64; const Key: AnsiString = '');
  begin
    Inc(Bad);
    if Bad <= 5 then
      BadNames := BadNames + ', ' + RowName(Kind, Id, Key)
    else if Bad = 6 then
      BadNames := BadNames + ', ...';
  end;

begin
  Result := False;
  ClearStoreState(St);
  n := 0;
  m := 0;
  w := 0;
  Bad := 0;
  BadNames := '';
  C.Exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
  try
    Seq := MetaValue(C, 'seq', False);
    Cur := C.Open('SELECT id, version, data FROM zs_db_accounts WHERE deleted = 0 AND data IS NOT NULL');
    try
      while Cur.Next do
      begin
        P := NewProfile;
        if DecodeP(Cur.Str(2), P^) then
        begin
          P^.ID := Cur.Int(0);
          P^.SyncBase := Cur.Str(2);
          P^.SyncVersion := Cur.Int(1);
        end
        else
        begin
          Unread(SK_ACCOUNT, Cur.Int(0));
          { the files of a server that has just joined have other numbers }
          Own := E.DB.IndexOfId(Cur.Int(0));
          if (JoinIdMap <> nil) or not E.DB.Valid(Own) then
          begin
            FreeProfile(P);
            Continue;
          end;
          P^ := E.DB.Profiles[Own]^;
          if P^.SyncBase = '' then
            P^.SyncBase := EncodeProfile(P^);
        end;
        if n >= Length(St.Profiles) then
          SetLength(St.Profiles, n * 2 + 1024);
        St.Profiles[n] := P;
        Inc(n);
      end;
    finally
      Cur.Free;
    end;
    St.ProfileCount := n;
    SetLength(St.Profiles, n);
    Cur := C.Open('SELECT name, id, version, data FROM zs_db_maps WHERE data IS NOT NULL');
    try
      while Cur.Next do
      begin
        if m >= Length(St.Maps) then
          SetLength(St.Maps, m * 2 + 32);
        if DecodeM(Cur.Str(3), St.Maps[m]) then
        begin
          St.Maps[m].MapName := Utf8ToCodepage(Cur.Str(0), E.Cfg.SourceCodepage);
          St.Maps[m].SyncBase := Cur.Str(3);
          St.Maps[m].SyncVersion := Cur.Int(2);
        end
        else
        begin
          Unread(SK_MAP, 0, Utf8ToCodepage(Cur.Str(0), E.Cfg.SourceCodepage));
          Own := E.DB.FindMap(Utf8ToCodepage(Cur.Str(0), E.Cfg.SourceCodepage), False);
          if Own < 0 then
            Continue;
          St.Maps[m] := E.DB.Maps[Own];
          if St.Maps[m].SyncBase = '' then
            St.Maps[m].SyncBase := EncodeMap(St.Maps[m]);
        end;
        St.Maps[m].ID := Cur.Int(1);
        Inc(m);
      end;
    finally
      Cur.Free;
    end;
    St.MapCount := m;
    SetLength(St.Maps, m);
    Cur := C.Open('SELECT version, data FROM zs_db_server WHERE id = 1');
    try
      if Cur.Next then
      begin
        if DecodeS(Cur.Str(1), St.Server) then
        begin
          St.Server.SyncBase := Cur.Str(1);
          St.Server.SyncVersion := Cur.Int(0);
        end
        else
        begin
          Unread(SK_SERVER, 1);
          St.Server := E.DB.Server;
          if St.Server.SyncBase = '' then
            St.Server.SyncBase := EncodeServer(St.Server);
        end;
      end;
    finally
      Cur.Free;
    end;
    Cur := C.Open('SELECT data, id FROM zs_db_seasons ORDER BY id');
    try
      while Cur.Next do
        if DecodeSeason(Cur.Str(0), A) then
        begin
          SetLength(St.Seasons, Length(St.Seasons) + 1);
          St.Seasons[High(St.Seasons)] := A;
        end
        else
          Unread(SK_SEASON, Cur.Int(1));
    finally
      Cur.Free;
    end;
    { the player-on-map records ([Matrix]), by the key of their row }
    Cur := C.Open('SELECT account_id, map_name, version, data FROM zs_db_player_maps WHERE deleted = 0 AND ' +
      'data IS NOT NULL');
    try
      while Cur.Next do
      begin
        PR := NewPlayerMap;
        if not DecodePlayerMap(Cur.Str(3), PR^) then
        begin
          FreePlayerMap(PR);
          Unread(SK_PLAYERMAP, Cur.Int(0), Utf8ToCodepage(Cur.Str(1), E.Cfg.SourceCodepage));
          Continue;
        end;
        PR^.AccountId := Cur.Int(0);
        PR^.MapName := Utf8ToCodepage(Cur.Str(1), E.Cfg.SourceCodepage);
        PR^.SyncBase := Cur.Str(3);
        PR^.SyncVersion := Cur.Int(2);
        if w >= Length(St.PlayerMaps) then
          SetLength(St.PlayerMaps, w * 2 + 1024);
        St.PlayerMaps[w] := PR;
        Inc(w);
      end;
    finally
      Cur.Free;
    end;
    St.PlayerMapCount := w;
    SetLength(St.PlayerMaps, w);
    C.Exec('COMMIT');
    Note := Format('%d accounts, %d maps', [n, m]);
    if w > 0 then
      Note := Note + Format(', %d player-on-map records', [w]);
    if Bad > 0 then
      E.WriteServer(Format('[ZitroStats] shared database: WARNING: %d row(s) cannot be read: %s. This server uses the ' +
        'copy in its files where it has one. Repair those rows, or remove them while this server runs: it writes them ' +
        'again from the copy with their next change',
        [Bad, Copy(BadNames, 3, MaxInt)]));
    Result := True;
  except
    on Ex: Exception do
    begin
      try
        C.Exec('ROLLBACK');
      except
      end;
      ClearStoreState(St);
      Note := 'reading failed: ' + Ex.Message;
    end;
  end;
end;

procedure StartExchange(E: TZSEngine; St: TSqlState);
begin
  St.Fresh := FreshProfile(E);
  E.DB.NextProfileIdHook := @St.NextProfileId;
  E.DB.SyncOn := St.Blocked = '';
  if St.Thread = nil then
    St.Thread := TSqlThread.Create(E);
  St.LastCycleMs := MonoMs;
end;

{ at a start with the database: what waited beside the files goes in before the database is
  read, on the thread of the exchange, waiting half a minute at most }
function PushPending(E: TZSEngine; St: TSqlState; const Pend: TPending; out Why: AnsiString): Boolean;
var
  R: TSyncResult;
  T0: Int64;
  Got: Boolean;
begin
  Result := False;
  Why := '';
  StartExchange(E, St);
  ApplyPending(E, Pend);
  { nothing comes back: the whole database is read after this, so everything goes in at once }
  St.PullSeq := High(Int64);
  St.PMPullSeq := High(Int64);
  SubmitBatch(E, St, True, Pend.Checkpoint);
  T0 := MonoMs;
  Got := False;
  while MonoMs - T0 < 30000 do
  begin
    if St.Thread.TakeResult(R) then
    begin
      Got := True;
      Break;
    end;
    SysUtils.Sleep(20);
  end;
  if not Got then
  begin
    { the answer comes with a later tick }
    St.PullSeq := 0;
    St.PMPullSeq := 0;
    Why := 'the database did not answer in time';
    Exit;
  end;
  St.Busy := False;
  ApplyResult(E, St, R);
  St.PullSeq := 0;
  St.PMPullSeq := 0;
  Result := R.Ok;
  if not Result then
    Why := R.Error;
end;

type
  TPMKeyArray = array of TPMKey;

{ At a start with the database, before what it holds replaces memory (S, read after PushPending):
  a player-on-map record whose changes did not go in - one of an account that got its number in
  that push waited for the number, one whose part of the push failed waits for the next - keeps
  them on top of what the database holds for it now, and so does a removal that did not go in.
  The records named in Marked and the removals in Gone go with the first exchange (MarkCarried). }
procedure CarryPlayerMaps(E: TZSEngine; var S: TStoreState; out Marked: TPMKeyArray; out Gone: TPMGoneArray);
var
  Index: TStringList;
  Waiting: TIntArray;
  Removals: TPMGoneArray;
  k, i, n, g: LongInt;
  PR, SR: PPlayerMapStats;
  Cur, Base, Empty: TPlayerMapStats;
begin
  Marked := nil;
  Gone := nil;
  Waiting := E.DB.PM.SyncPending;
  Removals := E.DB.PM.GonePending;
  if (Length(Waiting) = 0) and (Length(Removals) = 0) then
    Exit;
  SetLength(Marked, Length(Waiting) + Length(Removals));
  n := 0;
  g := 0;
  ClearPlayerMap(Empty);
  Index := TStringList.Create;
  try
    { map names in any case are one map }
    Index.CaseSensitive := False;
    Index.Sorted := True;
    Index.Duplicates := dupIgnore;
    for i := 0 to S.PlayerMapCount - 1 do
      if S.PlayerMaps[i] <> nil then
        Index.AddObject(PMKey(S.PlayerMaps[i]^.AccountId, S.PlayerMaps[i]^.MapName), TObject(PtrInt(i)));
    { the removals first: a record removed and made again ends as the new one }
    for k := 0 to High(Removals) do
    begin
      i := Index.IndexOf(PMKey(Removals[k].AccountId, Removals[k].MapName));
      if (i < 0) or not DecodePM(Removals[k].Base, Base) then
        Continue;
      SR := S.PlayerMaps[PtrInt(Index.Objects[i])];
      { made anew after that removal went in (PushPlayerMaps) }
      if SR^.TimePlayed < Base.TimePlayed then
        Continue;
      ClearPlayerMap(Cur);
      Merge3PlayerMap(Cur, Base, SR^);
      if PlayerMapEmpty(Cur) then
      begin
        { nothing is left of it: the removal goes in from what the database has now }
        SetLength(Gone, g + 1);
        Gone[g].AccountId := SR^.AccountId;
        Gone[g].MapName := SR^.MapName;
        Gone[g].Base := SR^.SyncBase;
        Inc(g);
        FreePlayerMap(S.PlayerMaps[PtrInt(Index.Objects[i])]);
        Index.Delete(i);
        Continue;
      end;
      Cur.AccountId := SR^.AccountId;
      Cur.MapName := SR^.MapName;
      Cur.SyncBase := SR^.SyncBase;
      Cur.SyncVersion := SR^.SyncVersion;
      SR^ := Cur;
      Marked[n].AccountId := Cur.AccountId;
      Marked[n].MapName := Cur.MapName;
      Inc(n);
    end;
    for k := 0 to High(Waiting) do
    begin
      PR := E.DB.PM.Items[Waiting[k]];
      if (PR = nil) or not DecodePM(PR^.SyncBase, Base) then
        Continue;
      Cur := PR^;
      i := Index.IndexOf(PMKey(PR^.AccountId, PR^.MapName));
      if i >= 0 then
      begin
        SR := S.PlayerMaps[PtrInt(Index.Objects[i])];
        Merge3PlayerMap(Cur, Base, SR^);
        Cur.AccountId := SR^.AccountId;
        Cur.MapName := SR^.MapName;
        Cur.SyncBase := SR^.SyncBase;
        Cur.SyncVersion := SR^.SyncVersion;
        SR^ := Cur;
      end
      else
      begin
        { the database has no such record: what this server added makes a new one }
        Merge3PlayerMap(Cur, Base, Empty);
        if PlayerMapEmpty(Cur) then
          Continue;
        Cur.SyncBase := '';
        Cur.SyncVersion := 0;
        SR := NewPlayerMap;
        SR^ := Cur;
        if S.PlayerMapCount >= Length(S.PlayerMaps) then
          SetLength(S.PlayerMaps, S.PlayerMapCount * 2 + 16);
        S.PlayerMaps[S.PlayerMapCount] := SR;
        Index.AddObject(PMKey(SR^.AccountId, SR^.MapName), TObject(PtrInt(S.PlayerMapCount)));
        Inc(S.PlayerMapCount);
      end;
      Marked[n].AccountId := Cur.AccountId;
      Marked[n].MapName := Cur.MapName;
      Inc(n);
    end;
  finally
    Index.Free;
  end;
  SetLength(Marked, n);
end;

{ after the state was taken: what CarryPlayerMaps kept goes with the first exchange }
procedure MarkCarried(E: TZSEngine; const Marked: TPMKeyArray; const Gone: TPMGoneArray);
var
  k, Place: LongInt;
begin
  for k := 0 to High(Marked) do
  begin
    Place := E.DB.PM.FindNo(Marked[k].AccountId, E.DB.PM.MapNumber(Marked[k].MapName, False));
    if Place >= 0 then
      E.DB.PM.SyncMark(Place);
  end;
  E.DB.PM.RequeueGone(Gone);
end;
