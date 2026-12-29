{ zs_mysql_write.inc - the mirror thread: a batch written, the climb tables, the files of the replays and demos
  (part of zs_mysql) }

procedure TMirrorThread.WriteBatch(const B: TMirrorBatch);
var
  Rows, Whole: TMyBatch;
  k, n: LongInt;
  Stamp, Sid, Line, Cols, Tail, Ids, Id: AnsiString;
  Secs: Int64;
begin
  { a second later than any pass before (LastStampSec); the half second keeps the formatting in it }
  Secs := Trunc(Now * 86400);
  if Secs <= LastStampSec then
    Secs := LastStampSec + 1;
  LastStampSec := Secs;
  Stamp := MyDate((Secs + 0.5) / 86400);
  Sid := MyInt(FServerId);
  Cols := SQL_PLAYER_COLS + ', site_steam';
  Tail := SQL_PLAYER_TAIL + ', site_steam = VALUES(site_steam)';
  if B.FullJson then
  begin
    Cols := Cols + ', data';
    Tail := Tail + ', data = VALUES(data)';
  end;
  if B.SharePlayers then
  begin
    Cols := Cols + ', steam_id';
    Tail := Tail + ', steam_id = VALUES(steam_id)';
  end;
  FConn.Exec('START TRANSACTION');
  try
    { two shapes of row: the accounts whose whole record goes along (Shared switches) and the rest }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_players (' + Cols + ') VALUES', Tail, 1024 * 1024);
    Whole := TMyBatch.Create(FConn, 'INSERT INTO zs_players (' + Cols + ', shared_data, shared_at) VALUES',
      Tail + ', shared_data = VALUES(shared_data), shared_at = VALUES(shared_at)', 1024 * 1024);
    try
      for k := 0 to High(B.Players) do
      begin
        if FStop then
          Break;
        Line := '(' + Sid + ', ' + MyInt(B.Players[k].ProfileId) + ', ' +
          MyStrMax(CpToUtf8(B.Players[k].Name, FCodepage), 64) + ', ' + MyInt(B.Players[k].Points) + ', ' +
          MyInt(B.Players[k].RankPos) + ', ' + MyFloat(B.Players[k].Rating) + ', ' + MyInt(B.Players[k].Kills) + ', ' +
          MyInt(B.Players[k].Deaths) + ', ' + MyInt(B.Players[k].Assists) + ', ' + MyInt(B.Players[k].Headshots) + ', ' +
          MyInt(B.Players[k].Shots) + ', ' + MyInt(B.Players[k].Hits) + ', ' + MyInt(B.Players[k].Wins) + ', ' +
          MyInt(B.Players[k].Loses) + ', ' + MyInt(B.Players[k].Caps) + ', ' + MyInt(B.Players[k].PlaySeconds) + ', ' +
          MyDate(B.Players[k].LastSeen) + ', ' + Stamp + ', NULLIF(' + MyStr(B.Players[k].SiteSteam) + ', '''')';
        if B.FullJson then
          Line := Line + ', ' + MyStr(B.Players[k].Json);
        if B.SharePlayers then
        begin
          if B.Players[k].SteamId = '' then
            Line := Line + ', NULL'
          else
            Line := Line + ', ' + MyStr(B.Players[k].SteamId);
        end;
        if B.SharePlayers and (B.Players[k].Shared <> '') then
          Whole.Add(Line + ', ' + MyStr(B.Players[k].Shared) + ', NOW())')
        else
          Rows.Add(Line + ')');
      end;
      Rows.Flush;
      Whole.Flush;
    finally
      Rows.Free;
      Whole.Free;
    end;

    { Every complete traversal collects the password-registered accounts, including offline ones.
      Reconciliation in the same transaction revokes changed, merged and removed registrations: the
      rows of the accounts not in the list go. A row whose values stay the same is not written again
      (seen_at is the first time the row was seen), so a pass without changes costs no writes. }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_player_credentials ' +
      '(server_id,profile_id,account_stamp,salt,iterations,verifier,codepage,seen_at) VALUES',
      'ON DUPLICATE KEY UPDATE account_stamp=VALUES(account_stamp),salt=VALUES(salt),' +
      'iterations=VALUES(iterations),verifier=VALUES(verifier),codepage=VALUES(codepage)', 1024 * 1024);
    try
      for k := 0 to High(B.Credentials) do
        with B.Credentials[k] do
          Rows.Add('(' + Sid + ',' + MyInt(ProfileId) + ',SHA2(' + MyStr(Registration) + ',256),' +
            MyStr(Salt) + ',' + MyInt(Iterations) + ',' + MyStr(Verifier) + ',' + MyInt(FCodepage) + ',' + Stamp + ')');
      Rows.Flush;
    finally
      Rows.Free;
    end;
    if Length(B.Credentials) = 0 then
      FConn.Exec('DELETE FROM zs_player_credentials WHERE server_id=' + Sid)
    else
    begin
      { the numbers of the list, written once into a string of the size they need }
      SetLength(Ids, Length(B.Credentials) * 12);
      n := 0;
      for k := 0 to High(B.Credentials) do
      begin
        Id := IntToStr(B.Credentials[k].ProfileId);
        if k > 0 then
        begin
          Inc(n);
          Ids[n] := ',';
        end;
        Move(Id[1], Ids[n + 1], Length(Id));
        Inc(n, Length(Id));
      end;
      SetLength(Ids, n);
      FConn.Exec('DELETE FROM zs_player_credentials WHERE server_id=' + Sid + ' AND profile_id NOT IN (' + Ids + ')');
    end;

    { the verified recovery addresses, for the e-mails of the website (lib/mail.php) - from the same
      complete list: an address that was removed or changed goes in the same pass; updated: when it changed }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_mail_contacts (server_id,profile_id,email,updated) VALUES',
      'ON DUPLICATE KEY UPDATE updated=IF(email=VALUES(email),updated,VALUES(updated)),email=VALUES(email)', 256 * 1024);
    Ids := '';
    try
      for k := 0 to High(B.Credentials) do
        if B.Credentials[k].Email <> '' then
        begin
          Rows.Add('(' + Sid + ',' + MyInt(B.Credentials[k].ProfileId) + ',' + MyStr(B.Credentials[k].Email) + ',' +
            Stamp + ')');
          if Ids <> '' then
            Ids := Ids + ',';
          Ids := Ids + IntToStr(B.Credentials[k].ProfileId);
        end;
      Rows.Flush;
    finally
      Rows.Free;
    end;
    if Ids = '' then
      FConn.Exec('DELETE FROM zs_mail_contacts WHERE server_id=' + Sid)
    else
      FConn.Exec('DELETE FROM zs_mail_contacts WHERE server_id=' + Sid + ' AND profile_id NOT IN (' + Ids + ')');

    { FullJson: the whole record of a map goes with the maps played since the last pass (every map in a
      whole pass); a row without it keeps the one it has }
    Cols := SQL_MAP_COLS;
    Tail := SQL_MAP_TAIL;
    if B.FullJson then
    begin
      Cols := Cols + ', data';
      Tail := Tail + ', data = COALESCE(VALUES(data), data)';
    end;
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_maps (' + Cols + ') VALUES', Tail, 1024 * 1024);
    Whole := TMyBatch.Create(FConn, 'INSERT INTO zs_maps (' + Cols + ', shared_data, shared_at) VALUES',
      Tail + ', shared_data = VALUES(shared_data), shared_at = VALUES(shared_at)', 1024 * 1024);
    try
      for k := 0 to High(B.Maps) do
      begin
        if FStop then
          Break;
        Line := '(' + Sid + ', ' + MyInt(B.Maps[k].MapId) + ', ' + MyStrMax(CpToUtf8(B.Maps[k].Name, FCodepage), 64) +
          ', ' + MyInt(B.Maps[k].Plays) + ', ' + MyInt(B.Maps[k].Kills) + ', ' + MyInt(B.Maps[k].Caps) + ', ' +
          MyInt(B.Maps[k].PlaySeconds) + ', ' + MyDate(B.Maps[k].LastPlayed) + ', ' + Stamp;
        if B.FullJson then
        begin
          if B.Maps[k].Json = '' then
            Line := Line + ', NULL'
          else
            Line := Line + ', ' + MyStr(B.Maps[k].Json);
        end;
        if B.ShareMaps and (B.Maps[k].Shared <> '') then
          Whole.Add(Line + ', ' + MyStr(B.Maps[k].Shared) + ', NOW())')
        else
          Rows.Add(Line + ')');
      end;
      Rows.Flush;
      Whole.Flush;
    finally
      Rows.Free;
      Whole.Free;
    end;

    { [Matrix]: the player-on-map records }
    if B.SendPM then
    begin
      Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_player_map_stats (' + SQL_PM_COLS + ') VALUES', SQL_PM_TAIL,
        1024 * 1024);
      try
        for k := 0 to High(B.PlayerMaps) do
        begin
          if FStop then
            Break;
          Rows.Add('(' + Sid + ', ' + MyInt(B.PlayerMaps[k].AccountId) + ', ' +
            MyStrMax(CpToUtf8(B.PlayerMaps[k].MapName, FCodepage), 64) + ', ' + MyInt(B.PlayerMaps[k].Matches) + ', ' +
            MyInt(B.PlayerMaps[k].Wins) + ', ' + MyInt(B.PlayerMaps[k].Losses) + ', ' + MyInt(B.PlayerMaps[k].Draws) + ', ' +
            MyInt(B.PlayerMaps[k].RoundsWon) + ', ' + MyInt(B.PlayerMaps[k].RoundsLost) + ', ' +
            MyInt(B.PlayerMaps[k].Kills) + ', ' + MyInt(B.PlayerMaps[k].Deaths) + ', ' + MyInt(B.PlayerMaps[k].Assists) +
            ', ' + MyInt(B.PlayerMaps[k].Selfkills) + ', ' + MyInt(B.PlayerMaps[k].Teamkills) + ', ' +
            MyInt(B.PlayerMaps[k].Points) + ', ' + MyInt(B.PlayerMaps[k].Caps) + ', ' + MyInt(B.PlayerMaps[k].Shots) +
            ', ' + MyInt(B.PlayerMaps[k].Hits) + ', ' + MyInt(B.PlayerMaps[k].Headshots) + ', ' +
            MyFloat(B.PlayerMaps[k].DamageDealt) + ', ' + MyFloat(B.PlayerMaps[k].DamageReceived) + ', ' +
            MyInt(B.PlayerMaps[k].PlaySeconds) + ', ' + MyDate(B.PlayerMaps[k].FirstPlayed) + ', ' +
            MyDate(B.PlayerMaps[k].LastPlayed) + ', ' + Stamp + ')');
        end;
        Rows.Flush;
      finally
        Rows.Free;
      end;
    end;

    Line := ' (' + Sid + ', ' + MyInt(B.Accounts) + ', ' + MyInt(B.PeakOnline) + ', ' + MyInt(B.TotalMatches) + ', ' + Stamp;
    { FullJson: the whole record of the server (its weapons, activity, days, seasons) }
    Cols := SQL_SERVER_COLS;
    Tail := SQL_SERVER_TAIL;
    if B.SendClimb and FWriteClimb then
    begin
      Cols := Cols + ', run_members_at, climb_review_mode, climb_protection_ticks, climb_review_web';
      Tail := Tail + ', run_members_at = VALUES(run_members_at), climb_review_mode = VALUES(climb_review_mode)' +
        ', climb_protection_ticks = VALUES(climb_protection_ticks), climb_review_web = VALUES(climb_review_web)';
      Line := Line + ', ' + Stamp + ', ' + MyStr(B.ClimbReviewMode) + ', ' + MyInt(B.ClimbProtectionTicks) +
        ', ' + MyInt(Ord(B.ClimbReviewWeb));
    end;
    if B.FullJson and (B.ServerJson <> '') then
    begin
      Cols := Cols + ', data';
      Tail := Tail + ', data = VALUES(data)';
      Line := Line + ', ' + MyStr(B.ServerJson);
    end;
    if B.BackupsJson <> '' then
    begin
      Cols := Cols + ', backups';
      Tail := Tail + ', backups = VALUES(backups)';
      Line := Line + ', ' + MyStr(CpToUtf8(B.BackupsJson, FCodepage));
    end;
    if B.SettingsJson <> '' then
    begin
      Cols := Cols + ', settings';
      Tail := Tail + ', settings = VALUES(settings)';
      Line := Line + ', ' + MyStr(CpToUtf8(B.SettingsJson, FCodepage));
    end;
    if B.ShareServer then
      FConn.Exec('INSERT INTO zs_server (' + Cols + ', shared_data, shared_sum, shared_at) VALUES' + Line +
        ', ' + MyStr(B.ServerBlob) + ', ' + MyStr(B.SumBlob) + ', NOW()) ' + Tail +
        ', shared_data = VALUES(shared_data), shared_sum = VALUES(shared_sum), shared_at = VALUES(shared_at)')
    else
      FConn.Exec('INSERT INTO zs_server (' + Cols + ') VALUES' + Line + ') ' + Tail);

    if B.SendClimb and FWriteClimb then
      WriteClimb(B, Sid, Stamp);
    WriteAnswers(B.Decided, Sid);

    { this pass wrote every account and map of this server, so older rows are accounts that were
      deleted or merged in the meantime }
    if B.Full and not FStop then
    begin
      FConn.Exec('DELETE FROM zs_players WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
        ' OR updated_at IS NULL)');
      FConn.Exec('DELETE FROM zs_maps WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
        ' OR updated_at IS NULL)');
      { records pruned, reset or merged away here }
      if B.SendPM then
        FConn.Exec('DELETE FROM zs_player_map_stats WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
      { times and runs that are gone (accounts removed or merged, runs deleted) }
      if B.SendClimb and FWriteClimb then
      begin
        FConn.Exec('DELETE FROM zs_climb_maps WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
        FConn.Exec('DELETE FROM zs_climb_times WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
        FConn.Exec('DELETE FROM zs_climb_runs WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
      end;
    end;
    { Account for time in the worker queue and the transaction before advertising this sample as fresh. }
    WriteLive(B.LiveJson, B.LiveSampleMs, B.LiveTTL);
    if FStop then
      raise EAbort.Create('mirror stopped');
    FConn.Exec('COMMIT');
    FRetryGone := nil;
    { the answers to the decisions went in with it }
    FRetryDecided := nil;
  except
    try
      if FConn.Connected then
        FConn.Exec('ROLLBACK');
    except
    end;
    raise;
  end;
end;

{ the first column of the first row of a query, '' when there is none }
function TMirrorThread.Scalar1(const SQL: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  R := FConn.Query(SQL);
  try
    if R.RowCount > 0 then
      Result := R.Str(0, 0)
    else
      Result := '';
  finally
    R.Free;
  end;
end;

function ClimbMs(Ticks: LongInt): Int64;
begin
  Result := (Int64(Ticks) * 1000 + TICKS_PER_SECOND div 2) div TICKS_PER_SECOND;
end;

function SplitsText(const Splits: TClimbSplits): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to High(Splits) do
  begin
    if k > 0 then
      Result := Result + ',';
    Result := Result + IntToStr(Splits[k]);
  end;
end;

function NullOr(const Utf8: AnsiString; MaxChars: LongInt): AnsiString;
begin
  if Utf8 = '' then
    Result := 'NULL'
  else
    Result := MyStrMax(Utf8, MaxChars);
end;

procedure TMirrorThread.WriteRunMembers(const B: TMirrorBatch; const Sid: AnsiString);
var
  Rows: TMyBatch;
  k, j, n: LongInt;
  Ids: AnsiString;
begin
  if B.Full then
    FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid)
  else
  begin
    { Only new/edited runs need their participants replaced. Bound the size of each IN list. }
    Ids := '';
    n := 0;
    for k := 0 to High(B.ClimbRuns) do
      if B.ClimbRuns[k].WriteMembers then
      begin
        if n > 0 then Ids := Ids + ',';
        Ids := Ids + MyInt(B.ClimbRuns[k].RunId);
        Inc(n);
        if n = 256 then
        begin
          FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid + ' AND run_id IN (' + Ids + ')');
          Ids := '';
          n := 0;
        end;
      end;
    if n > 0 then
      FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid + ' AND run_id IN (' + Ids + ')');
  end;
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_run_members (server_id, account_id, run_id) VALUES',
    'ON DUPLICATE KEY UPDATE run_id = VALUES(run_id)');
  try
    for k := 0 to High(B.ClimbRuns) do
      with B.ClimbRuns[k] do
        if WriteMembers then
        begin
          if FStop then raise EAbort.Create('mirror stopped');
          if AccountId > 0 then Rows.Add('(' + Sid + ',' + MyInt(AccountId) + ',' + MyInt(RunId) + ')');
          for j := 0 to High(Members) do
            if (Members[j] > 0) and (Members[j] <> AccountId) then
              Rows.Add('(' + Sid + ',' + MyInt(Members[j]) + ',' + MyInt(RunId) + ')');
        end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
end;

{ [Climb]: the maps, times and runs of this pass, the geometry, and the answers to the decisions }
procedure TMirrorThread.WriteClimb(const B: TMirrorBatch; const Sid, Stamp: AnsiString);
var
  Rows: TMyBatch;
  k, i: LongInt;
  Gone: AnsiString;
begin
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_maps (' + SQL_CM_COLS + ') VALUES', SQL_CM_TAIL);
  try
    for k := 0 to High(B.ClimbMaps) do
      with B.ClimbMaps[k] do
        Rows.Add('(' + Sid + ', ' + MyStrMax(CpToUtf8(Name, FCodepage), 64) + ', ' + MyStr(Kind) + ', ' + MyInt(Tier) + ', ' +
          MyInt(TierUsed) + ', ' + MyInt(TierSug) + ', ' + MyInt(Runs) + ', ' + MyInt(Finishes) + ', ' + MyInt(Resets) + ', ' +
          MyInt(Seconds) + ', ' + MyInt(FirstId) + ', ' + MyDate(FirstDate) + ', ' + MyInt(MinTicks) + ', ' +
          MyStrMax(Zones, 1024) + ', ' + MyInt(PureWr) + ', ' + MyInt(PureWrId) + ', ' + MyInt(PureN) + ', ' +
          MyInt(SaveWr) + ', ' + MyInt(SaveWrId) + ', ' + MyInt(SaveN) + ', ' + Stamp + ', ' +
          MyInt(ReviewPercent) + ', ' + MyStr(FinishHistoryJSON(FinishHistory, FServerId)) + ', ' + MyInt(Ranked) + ', ' +
          MyInt(Scores) + ', ' + MyInt(TeleSet) + ', ' + MyStrMax(TeleState, 16) + ')');
    Rows.Flush;
  finally
    Rows.Free;
  end;
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_times (' + SQL_CT_COLS + ') VALUES', SQL_CT_TAIL, 1024 * 1024);
  try
    for k := 0 to High(B.ClimbTimes) do
    begin
      if FStop then
        Break;
      with B.ClimbTimes[k] do
        Rows.Add('(' + Sid + ', ' + MyInt(AccountId) + ', ' + MyStrMax(CpToUtf8(MapName, FCodepage), 64) + ', ' +
          MyStr(LowerCase(ClimbModeTitle(Mode))) + ', ' + MyInt(BestTicks) + ', ' + MyInt(ClimbMs(BestTicks)) + ', ' +
          MyDate(BestDate) + ', ' + MyInt(Finishes) + ', ' + MyInt(Attempts) + ', ' + MyDate(LastDate) + ', ' +
          MyStr(ClimbStatusTitle(Status)) + ', ' + MyInt(ApprovedTicks) + ', ' + MyInt(Rank) + ', ' + MyFloat(Points) +
          ', ' + MyInt(BestRun) + ', ' + MyStrMax(Splits, 255) + ', ' + Stamp + ')');
    end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_runs (' + SQL_CR_COLS + ') VALUES', SQL_CR_TAIL, 1024 * 1024);
  try
    for k := 0 to High(B.ClimbRuns) do
    begin
      if FStop then
        Break;
      with B.ClimbRuns[k] do
        Rows.Add('(' + Sid + ', ' + MyInt(RunId) + ', ' + MyInt(AccountId) + ', ' +
          MyStrMax(CpToUtf8(MapName, FCodepage), 64) + ', ' + MyStr(LowerCase(ClimbModeTitle(Mode))) + ', ' +
          MyStrMax(CpToUtf8(PlayerName, FCodepage), 64) + ', ' + MyInt(Ticks) + ', ' + MyInt(ClimbMs(Ticks)) + ', ' +
          MyDate(Date) + ', ' + MyStr(ClimbStatusTitle(Status)) + ', ' + MyStrMax(ClimbFlagsText(Flags), 128) + ', ' +
          MyInt(Flags) + ', ' + MyInt(Loads) + ', ' + MyInt(Saves) + ', ' + MyFloat(MaxStep / 10) + ', ' +
          MyInt(PrevTicks) + ', ' + MyStrMax(Splits, 255) + ', ' + MyInt(Ord(Replay)) + ', ' +
          NullOr(CpToUtf8(Demo, FCodepage), 128) + ', ' + MyInt(DemoAt) + ', ' +
          NullOr(CpToUtf8(DecidedBy, FCodepage), 64) + ', ' + MyDate(DecidedDate) + ', ' +
          NullOr(CpToUtf8(Reason, FCodepage), 255) + ', ' + Stamp + ', ' + NullOr(CpToUtf8(Squad, FCodepage), 60000) + ', ' +
          NullOr(RouteId, 25) + ', ' + MyStrMax(RouteZones, 1024) + ', ' + MyInt(GameViews) + ', ' +
          MyInt(Min(Teles, 32767)) + ', ' + MyInt(Min(Pads, 32767)) + ', ' + MyInt(TeleSet) + ', ' +
          NullOr(TeleEvents, 65000) + ', ' + MyInt(PrevRun) + ', ' + MyInt(PrevBest) + ', ' + MyStrMax(PrevSplits, 255) + ', ' +
          MyStrMax(AutoSplits, 255) + ')');
    end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
  WriteRunMembers(B, Sid);
  if Length(B.ClimbGone) > 0 then
  begin
    Gone := '';
    for k := 0 to High(B.ClimbGone) do
    begin
      if k > 0 then
        Gone := Gone + ', ';
      Gone := Gone + MyInt(B.ClimbGone[k]);
      i := FReplaysUp.IndexOf(IntToStr(B.ClimbGone[k]));
      if i >= 0 then
        FReplaysUp.Delete(i);
      i := FDemosUp.IndexOf(IntToStr(B.ClimbGone[k]));
      if i >= 0 then
        FDemosUp.Delete(i);
    end;
    FConn.Exec('DELETE FROM zs_climb_runs WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
    FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
    FConn.Exec('DELETE FROM zs_climb_replays WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
    FConn.Exec('DELETE FROM zs_climb_demos WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
  end;
  for k := 0 to High(B.ClimbGeo) do
    FConn.Exec('INSERT INTO zs_climb_mapgeo (server_id, map_name, geo_hash, geometry, updated_at) VALUES (' + Sid + ', ' +
      MyStrMax(CpToUtf8(B.ClimbGeo[k].Name, FCodepage), 64) + ', ' + MyStr(B.ClimbGeo[k].Hash) + ', ' +
      MyStr(B.ClimbGeo[k].Json) + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE geo_hash = VALUES(geo_hash), ' +
      'geometry = VALUES(geometry), updated_at = VALUES(updated_at)');
  for k := 0 to High(B.ClimbGeo) do
    FGeoUp.Add(LowerCase(B.ClimbGeo[k].Name));
end;

{ the answers to the website's decisions: the ones a failed pass left and the ones of this pass (Fresh) }
procedure TMirrorThread.WriteAnswers(const Fresh: TMirrorDecisions; const Sid: AnsiString);
var
  D: TMirrorDecisions;
  k: LongInt;
  Changes: AnsiString;
begin
  D := Concat(FRetryDecided, Fresh);
  for k := 0 to High(D) do
    if D[k].Table = 1 then
    begin
      if D[k].Changes <> '' then
        Changes := MyStr(CpToUtf8(D[k].Changes, FCodepage))
      else
        Changes := 'NULL';
      FConn.Exec('UPDATE zs_settings_requests SET applied_at = NOW(), result = ' +
        MyStrMax(CpToUtf8(D[k].Answer, FCodepage), 255) + ', changes = ' + Changes + ' WHERE id = ' + MyInt(D[k].Id) +
        ' AND server_id = ' + Sid);
    end
    else
      FConn.Exec('UPDATE zs_climb_decisions SET applied_at = NOW(), result = ' + MyStrMax(CpToUtf8(D[k].Answer, FCodepage), 255) +
        ' WHERE id = ' + MyInt(D[k].Id) + ' AND server_id = ' + Sid);
end;

{ the files of the runs of this pass join the ones an earlier pass left; a whole pass names every file there is, so the
  list starts again with it. A run deleted in the meantime goes from the list: its file is not sent back }
procedure TMirrorThread.QueueRunFiles(var Left: TMirrorReplays; const Items: TMirrorReplays; const B: TMirrorBatch);
var
  Was: TMirrorReplays;
  k, n: LongInt;

  function Named(RunId: LongInt): Boolean;
  var
    i: LongInt;
  begin
    for i := 0 to High(Items) do
      if Items[i].RunId = RunId then
        Exit(True);
    Result := False;
  end;

  procedure Add(const Item: TMirrorReplay);
  var
    i: LongInt;
  begin
    for i := 0 to High(B.ClimbGone) do
      if B.ClimbGone[i] = Item.RunId then
        Exit;
    Left[n] := Item;
    Inc(n);
  end;

begin
  Was := nil;
  if not B.Full then
    Was := Left;
  Left := nil;
  SetLength(Left, Length(Was) + Length(Items));
  n := 0;
  for k := 0 to High(Was) do
    if not Named(Was[k].RunId) then
      Add(Was[k]);
  for k := 0 to High(Items) do
    Add(Items[k]);
  SetLength(Left, n);
end;

{ the file of one run; True when no other pass is needed for it: it is in the table, or never will be }
function TMirrorThread.SendRunFile(const Table, What: AnsiString; var Item: TMirrorReplay; Up, Bad: TStringList): Boolean;
var
  Id, Data: AnsiString;
begin
  Id := IntToStr(Item.RunId);
  if (Up.IndexOf(Id) >= 0) or (Bad.IndexOf(Id) >= 0) then
    Exit(True);
  { not written yet (the store's thread, the cutter): the next pass }
  if not ReadWholeFile(Item.Path, Data, REPLAY_SQL_MAX) then
  begin
    Inc(Item.Tries);
    Exit(Item.Tries >= RUN_FILE_TRIES);
  end;
  Result := True;
  { what a crash left of a file: nothing the table could use }
  if Data = '' then
  begin
    Bad.Add(Id);
    Report(Format('the %s of run #%d is an empty file: not in %s', [What, Item.RunId, Table]), False);
    Exit;
  end;
  { as hex it is twice as long, and has to fit into one packet of the server }
  if Int64(Length(Data)) * 2 + 1024 > FMaxPacket then
  begin
    Bad.Add(Id);
    Report(Format('the %s of run #%d (%d KB) does not fit into max_allowed_packet (%d KB): not in %s',
      [What, Item.RunId, Length(Data) div 1024, FMaxPacket div 1024, Table]), False);
    Exit;
  end;
  try
    FConn.Exec('INSERT INTO ' + Table + ' (server_id, run_id, format, bytes, data, updated_at) VALUES (' +
      MyInt(FServerId) + ', ' + MyInt(Item.RunId) + ', 1, ' + MyInt(Length(Data)) + ', ' + MyBin(Data) + ', NOW()) ' +
      'ON DUPLICATE KEY UPDATE format = VALUES(format), bytes = VALUES(bytes), data = VALUES(data), ' +
      'updated_at = VALUES(updated_at)');
  except
    on Ex: EMyError do
    begin
      { only a refusal of this file itself marks it for good (too big, a value the column cannot hold), and the
        others go on; a lost connection, a lock wait or a restart of the database tries again next pass }
      case Ex.Code of
        1118, 1153, 1264, 1292, 1366, 1406: Bad.Add(Id);
      else
        raise;
      end;
      Report(Format('the %s of run #%d is refused, it stays out of %s: %s', [What, Item.RunId, Table, Ex.Message]), False);
      { after a packet too big for it the database closes the connection }
      if Ex.Code = 1153 then
        raise;
      Exit;
    end;
  end;
  Up.Add(Id);
end;

{ [Climb] ReplaysToMySQL: the files of the runs the table does not have yet - the replays (.zrep,
  zs_climb_replays) and the demos cut out of the server's (.sdm, zs_climb_demos) - one statement each
  (after the pass: a big one does not hold the transaction). Left: the files to send (QueueRunFiles); what could
  not be sent stays there. Items: the files of this pass; a whole pass names every file there is, the others leave
  the table }
procedure TMirrorThread.SendRunFiles(const Table, What: AnsiString; const Items: TMirrorReplays; Full: Boolean;
  Up, Bad: TStringList; var Left: TMirrorReplays; var Read: Boolean);
var
  C: TMyCursor;
  Sid, Gone: AnsiString;
  Keep: TStringList;
  k: LongInt;
begin
  Sid := MyInt(FServerId);
  if not Read then
  begin
    Up.Clear;
    C := FConn.Open('SELECT run_id FROM ' + Table + ' WHERE server_id = ' + Sid);
    try
      while C.Next do
        Up.Add(IntToStr(C.Int(0)));
    finally
      C.Free;
    end;
    Read := True;
  end;
  { the newest runs first; the place of a file that is done goes to the last one, which waits for another pass }
  for k := High(Left) downto 0 do
  begin
    if FStop then
      Exit;
    if SendRunFile(Table, What, Left[k], Up, Bad) then
    begin
      Left[k] := Left[High(Left)];
      SetLength(Left, High(Left));
    end;
  end;
  if not Full or FStop then
    Exit;
  Keep := TStringList.Create;
  try
    Keep.Sorted := True;
    Keep.Duplicates := dupIgnore;
    for k := 0 to High(Items) do
      if (What <> 'demo') or FileExists(Items[k].Path) then
        Keep.Add(IntToStr(Items[k].RunId));
    Gone := '';
    for k := Up.Count - 1 downto 0 do
      if Keep.IndexOf(Up[k]) < 0 then
      begin
        if Gone <> '' then
          Gone := Gone + ', ';
        Gone := Gone + Up[k];
        Up.Delete(k);
      end;
  finally
    Keep.Free;
  end;
  if Gone <> '' then
    FConn.Exec('DELETE FROM ' + Table + ' WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
end;

procedure TMirrorThread.SendReplays(const B: TMirrorBatch);
begin
  SendRunFiles('zs_climb_replays', 'replay', B.ClimbReplays, B.Full, FReplaysUp, FReplayBad, FReplaysLeft, FReplaysRead);
  if not FStop then
    SendRunFiles('zs_climb_demos', 'demo', B.ClimbDemos, B.Full, FDemosUp, FDemoBad, FDemosLeft, FDemosRead);
end;

{ [Climb], a whole pass: the walls of the climb maps played before (nickreg/climb/maps/<map>.json,
  written when a map loads) that zs_climb_mapgeo does not have - a website can draw every map
  played, not only the ones that ran while the copy was on; at most 100 a pass }
procedure TMirrorThread.SendGeoFiles(const B: TMirrorBatch);
const
  GEO_FILE_MAX = 4 * 1024 * 1024;
  PER_PASS = 100;
var
  C: TMyCursor;
  SR: TSearchRec;
  Sid, Data, Name, Key: AnsiString;
  p, q, Sent: LongInt;
begin
  if B.ClimbGeoDir = '' then
    Exit;
  Sid := MyInt(FServerId);
  if not FGeoRead then
  begin
    FGeoUp.Clear;
    C := FConn.Open('SELECT map_name FROM zs_climb_mapgeo WHERE server_id = ' + Sid);
    try
      while C.Next do
        FGeoUp.Add(LowerCase(Utf8ToCodepage(C.Str(0), FCodepage)));
    finally
      C.Free;
    end;
    FGeoRead := True;
  end;
  Sent := 0;
  if FindFirst(B.ClimbGeoDir + '*.json', faAnyFile, SR) <> 0 then
    Exit;
  try
    repeat
      if FStop or (Sent >= PER_PASS) then
        Exit;
      Key := LowerCase(ChangeFileExt(SR.Name, ''));
      if (SR.Attr and faDirectory <> 0) or (Key = '') or (FGeoUp.IndexOf(Key) >= 0) then
        Continue;
      if not ReadWholeFile(B.ClimbGeoDir + SR.Name, Data, GEO_FILE_MAX) or (Copy(Data, 1, 10) <> '{"format":') or
         (Int64(Length(Data)) * 2 + 1024 > FMaxPacket) then
      begin
        FGeoUp.Add(Key);
        Continue;
      end;
      { the map's own name, as the file has it in lower case }
      Name := Key;
      p := Pos('"map": "', Data);
      if p > 0 then
      begin
        q := Pos('"', Data, p + 8);
        if (q > p + 8) and SameText(Copy(Data, p + 8, q - p - 8), Key) then
          Name := Copy(Data, p + 8, q - p - 8);
      end;
      FConn.Exec('INSERT IGNORE INTO zs_climb_mapgeo (server_id, map_name, geo_hash, geometry, updated_at) VALUES (' + Sid + ', ' +
        MyStrMax(CpToUtf8(Name, FCodepage), 64) + ', ' + MyStr(IntToHex(Crc32Str(Data), 8)) + ', ' + MyStr(Data) + ', NOW())');
      FGeoUp.Add(Key);
      Inc(Sent);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
end;

{ the rows of Table taken before this thread and never answered: the game stopped between
  taking one and the pass that writes its answer. Whether it was applied is not known here (audit.log of
  the game knows), so it is not applied again: its answer says so. }
procedure TMirrorThread.SweepRunning(const Table: AnsiString);
begin
  FConn.Exec('UPDATE ' + Table + ' SET applied_at = NOW(), result = ' +
    MyStr('unknown: the game server stopped before it answered; check audit.log of the server') +
    ' WHERE server_id = ' + MyInt(FServerId) + ' AND applied_at IS NULL AND result = ''running''');
end;

const
  { a request of the website waits an hour for the game server at most (ExpireOld) }
  WEB_REQUEST_EXPIRE_S = 3600;
  { the operations of the tab "Server data" and the reset of a map expire; the decisions of [Climb] do not, nor the word
    that a player described a lost account ("accounttold") }
  WEB_SERVER_OPS = '''mapreset'', ''mapsreset'', ''playerreset'', ''playersreset'', ''serverreset'', ' +
    '''removeolder'', ''backupnow'', ''restore'', ''seasonfix'', ''seasondel'', ''seasonend'', ''merge'', ' +
    '''accountback'', ''accountkeep''';

{ a request of the website the game server did not take within the hour (it was off, or its copy
  failed) is refused, not applied when the server comes back hours later: the admin who sent it may have
  forgotten it by then. The website shows it expired after the same hour (both by the clock of the
  database). Only: more conditions of the rows. }
procedure TMirrorThread.ExpireOld(const Table, Only: AnsiString);
var
  n: Int64;
begin
  FConn.Exec('UPDATE ' + Table + ' SET applied_at = NOW(), result = ' +
    MyStr('refused: expired: the game server did not take it within an hour') + ' WHERE server_id = ' +
    MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL AND created_at < NOW() - INTERVAL ' +
    IntToStr(WEB_REQUEST_EXPIRE_S) + ' SECOND' + Only);
  n := FConn.AffectedRows;
  if n > 0 then
    Report(Format('%d request(s) of the website in %s waited more than an hour for this server: refused, ' +
      'not applied', [n, Table]), False);
end;
