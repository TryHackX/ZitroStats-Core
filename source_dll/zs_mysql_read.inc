{ zs_mysql_read.inc - the mirror thread: what the website asks for is read - decisions, settings, ratings, map lists,
  messages (part of zs_mysql) }

{ each row is taken before the engine applies it (result 'running'; the website still sees it
  waiting, applied_at stays empty until the answer): a game that stops before the answer is written
  never applies it a second time after its restart, and a row taken is not read again. The rows taken
  go to the engine, also when taking the next one fails (a row not taken is read again next pass). }
procedure TMirrorThread.ClaimRows(const Table: AnsiString; const Cand: TMirrorDecisions);
var
  Got: TMirrorDecisions;
  k: LongInt;
begin
  if Cand = nil then
    Exit;
  Got := nil;
  EnterCriticalSection(FLock);
  FClaiming := True;
  LeaveCriticalSection(FLock);
  try
    for k := 0 to High(Cand) do
    begin
      FConn.Exec('UPDATE ' + Table + ' SET result = ''running'' WHERE id = ' + MyInt(Cand[k].Id) +
        ' AND server_id = ' + MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL');
      if FConn.AffectedRows = 1 then
      begin
        SetLength(Got, Length(Got) + 1);
        Got[High(Got)] := Cand[k];
      end;
    end;
  finally
    EnterCriticalSection(FLock);
    try
      FDecisions := Concat(FDecisions, Got);
      FClaiming := False;
    finally
      LeaveCriticalSection(FLock);
    end;
  end;
end;

{ the tele set decisions this server applied ("action<TAB>map<TAB>value<TAB>payload", the oldest first) }
procedure TMirrorThread.ReadTeleRows;
var
  C: TMyCursor;
  Rows: TStringArray;
begin
  Rows := nil;
  C := FConn.Open('SELECT action, map_name, value, payload FROM zs_climb_decisions WHERE server_id = ' +
    MyInt(FServerId) + ' AND action IN (''tele_set'', ''tele_off'', ''tele_on'') AND result LIKE ''ok%'' ORDER BY id');
  try
    while C.Next do
    begin
      SetLength(Rows, Length(Rows) + 1);
      Rows[High(Rows)] := C.Str(0) + #9 + Utf8ToCodepage(C.Str(1), FCodepage) + #9 + C.Str(2) + #9 +
        StringReplace(StringReplace(C.Str(3), #9, '', [rfReplaceAll]), #10, '', [rfReplaceAll]);
    end;
  finally
    C.Free;
  end;
  EnterCriticalSection(FLock);
  try
    FTeleRows := Rows;
    FTeleNew := True;
    FTeleAsk := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.AskTeleRows;
begin
  EnterCriticalSection(FLock);
  try
    FTeleAsk := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeTeleRows(out Rows: TStringArray): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FTeleNew;
    Rows := FTeleRows;
    FTeleRows := nil;
    FTeleNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

{ [Climb]: the decisions of the website not taken yet, the oldest first; each one goes to the engine
  once (ClaimRows). The operations of the website older than an hour expire first (ExpireOld). }
procedure TMirrorThread.ReadDecisions;
var
  C: TMyCursor;
  D: TMirrorDecision;
  Cand: TMirrorDecisions;
begin
  Cand := nil;
  if not FDecisionsSwept then
  begin
    SweepRunning('zs_climb_decisions');
    FDecisionsSwept := True;
  end;
  ExpireOld('zs_climb_decisions', ' AND run_id = 0 AND action IN (' + WEB_SERVER_OPS + ')');
  { every decision not taken yet: two admins saving at once can commit a higher id first, so the newest
    id read is no mark to go on from }
  C := FConn.Open('SELECT id, run_id, action, reason, admin, map_name, value, payload FROM zs_climb_decisions WHERE server_id = ' +
    MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL ORDER BY id LIMIT 100');
  try
    while C.Next do
    begin
      D := Default(TMirrorDecision);
      D.Id := C.Int(0);
      D.RunId := C.Int(1);
      D.Action := C.Str(2);
      D.Reason := Utf8ToCodepage(C.Str(3), FCodepage);
      D.Admin := Utf8ToCodepage(C.Str(4), FCodepage);
      D.MapName := Utf8ToCodepage(C.Str(5), FCodepage);
      D.Value := C.Str(6);
      { the text of a tele set (ASCII) }
      if D.Action = 'tele_set' then
        D.Payload := C.Str(7);
      SetLength(Cand, Length(Cand) + 1);
      Cand[High(Cand)] := D;
    end;
  finally
    C.Free;
  end;
  ClaimRows('zs_climb_decisions', Cand);
end;

{ the changes of settings.ini the website asked for and not applied yet, the oldest first, taken
  as the decisions are and handed to the engine with them (TMirrorDecision.Table = 1) }
procedure TMirrorThread.ReadSettingsRequests;
var
  C: TMyCursor;
  D: TMirrorDecision;
  Cand: TMirrorDecisions;
begin
  Cand := nil;
  if not FSettingsSwept then
  begin
    SweepRunning('zs_settings_requests');
    FSettingsSwept := True;
  end;
  ExpireOld('zs_settings_requests', '');
  C := FConn.Open('SELECT id, admin, file_hash, payload FROM zs_settings_requests WHERE server_id = ' +
    MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL ORDER BY id LIMIT 10');
  try
    while C.Next do
    begin
      D := Default(TMirrorDecision);
      D.Id := C.Int(0);
      D.Table := 1;
      D.Admin := Utf8ToCodepage(C.Str(1), FCodepage);
      D.Value := C.Str(2);
      D.Payload := Utf8ToCodepage(C.Str(3), FCodepage);
      SetLength(Cand, Length(Cand) + 1);
      Cand[High(Cand)] := D;
    end;
  finally
    C.Free;
  end;
  ClaimRows('zs_settings_requests', Cand);
end;

{ [Climb]: the mean score of each map from the votes of the website; a website that keeps no votes (no
  table) leaves the list empty }
procedure TMirrorThread.ReadRatings;
var
  C: TMyCursor;
  Names: TStringArray;
  Sums, Counts: TIntArray;
  n: LongInt;
begin
  Names := nil;
  Sums := nil;
  Counts := nil;
  n := 0;
  if Scalar1('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ' +
    'TABLE_NAME = ''zs_web_ratings''') = '1' then
  begin
    C := FConn.Open('SELECT target, SUM(score), COUNT(*) FROM zs_web_ratings WHERE server_id = ' + MyInt(FServerId) +
      ' AND kind = ''map'' GROUP BY target LIMIT 50000');
    try
      while C.Next do
      begin
        if n >= Length(Names) then
        begin
          SetLength(Names, n * 2 + 64);
          SetLength(Sums, n * 2 + 64);
          SetLength(Counts, n * 2 + 64);
        end;
        Names[n] := Utf8ToCodepage(C.Str(0), FCodepage);
        Sums[n] := LongInt(Min(C.Int(1), High(LongInt)));
        Counts[n] := LongInt(Min(C.Int(2), High(LongInt)));
        Inc(n);
      end;
    finally
      C.Free;
    end;
  end;
  EnterCriticalSection(FLock);
  try
    FRatingNames := Copy(Names, 0, n);
    FRatingSums := Copy(Sums, 0, n);
    FRatingCounts := Copy(Counts, 0, n);
    FRatingsNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeRatings(out Names: TStringArray; out Sums, Counts: TIntArray): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FRatingsNew;
    Names := FRatingNames;
    Sums := FRatingSums;
    Counts := FRatingCounts;
    FRatingNames := nil;
    FRatingSums := nil;
    FRatingCounts := nil;
    FRatingsNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function MapListsPrintSQL(ServerId: LongInt; Official: Boolean): AnsiString;
begin
  { which lists as well: the moderation hiding one and restoring another (it does not touch updated) leaves the
    count and the sums as they were; and which of them an admin made the server's own (Official: the column is there) }
  Result := 'SELECT COUNT(*), COALESCE(MAX(updated), 0), COALESCE(SUM(pins), 0), COALESCE(SUM(items), 0), ' +
    'COALESCE(BIT_XOR(CRC32(' + BoolToStr(Official, 'CONCAT(id, ''/'', official)', 'id') + ')), 0) FROM zs_web_lists ' +
    'WHERE server_id = ' + MyInt(ServerId) +
    ' AND visibility = ''public'' AND state = ''ok''';
end;

{ [MapVote] ListCommands: the public map lists of this server, as the website shows them in
  its directory (popular first, the maps in the order they were added). A cheap fingerprint first:
  unchanged, nothing more is read (but once an hour, for the names of the authors). At most 500 lists;
  the maps come in a second query, so no LIMIT cuts a list in two. }
procedure TMirrorThread.ReadLists;
const
  LISTS_MAX = 500;
var
  C: TMyCursor;
  L: TWebMapLists;
  Print, Ids, Author: AnsiString;
  Index: TStringList;
  n, k, At: LongInt;
  Official: Boolean;
begin
  { a list of the server itself has the server for its author, as on the website (its column came with 7.20.0) }
  Official := Scalar1('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ' +
    'TABLE_NAME = ''zs_web_lists'' AND COLUMN_NAME = ''official''') = '1';
  Author := 'COALESCE(m.display, '''')';
  if Official then
    Author := 'IF(l.official = 1, ''the server'', ' + Author + ')';
  Print := '';
  C := FConn.Open(MapListsPrintSQL(FServerId, Official));
  try
    if C.Next then
      Print := C.Str(0) + '/' + C.Str(1) + '/' + C.Str(2) + '/' + C.Str(3) + '/' + C.Str(4);
  finally
    C.Free;
  end;
  if (Print = FListsPrint) and (FListsFullMs > 0) and (MonoMs - FListsFullMs < 60 * 60 * 1000) then
    Exit;
  L := nil;
  n := 0;
  Index := TStringList.Create;
  try
    Index.Sorted := True;
    Index.Duplicates := dupIgnore;
    C := FConn.Open('SELECT l.id, l.title, l.pins, ' + Author + ' FROM zs_web_lists l ' +
      'LEFT JOIN zs_web_members m ON m.owner = l.owner WHERE l.server_id = ' + MyInt(FServerId) +
      ' AND l.visibility = ''public'' AND l.state = ''ok'' ORDER BY l.pins DESC, l.items DESC, l.updated DESC, l.id DESC ' +
      'LIMIT ' + IntToStr(LISTS_MAX));
    try
      SetLength(L, LISTS_MAX);
      Ids := '';
      while C.Next do
      begin
        L[n].Id := LongInt(C.Int(0));
        L[n].Title := Utf8ToCodepage(C.Str(1), FCodepage);
        L[n].Pins := LongInt(Min(C.Int(2), High(LongInt)));
        L[n].Author := Utf8ToCodepage(C.Str(3), FCodepage);
        L[n].Maps := nil;
        Index.AddObject(IntToStr(L[n].Id), TObject(PtrInt(n)));
        if Ids <> '' then
          Ids := Ids + ',';
        Ids := Ids + IntToStr(L[n].Id);
        Inc(n);
      end;
    finally
      C.Free;
    end;
    SetLength(L, n);
    if n > 0 then
    begin
      C := FConn.Open('SELECT list_id, name FROM zs_web_list_items WHERE list_id IN (' + Ids + ') ' +
        'ORDER BY list_id, created, target');
      try
        while C.Next do
        begin
          k := Index.IndexOf(C.Str(0));
          if k < 0 then
            Continue;
          At := LongInt(PtrInt(Index.Objects[k]));
          SetLength(L[At].Maps, Length(L[At].Maps) + 1);
          L[At].Maps[High(L[At].Maps)] := Utf8ToCodepage(C.Str(1), FCodepage);
        end;
      finally
        C.Free;
      end;
    end;
  finally
    Index.Free;
  end;
  FListsPrint := Print;
  FListsFullMs := MonoMs;
  PutLists(L, 1);
end;

{ [Rights]: the people of the website's panel, each with the commands their role may use, as they are there (StaffSet) }
procedure TMirrorThread.ReadStaff;
const
  STAFF_MAX = 500;
var
  C: TMyCursor;
  Rows: TStaffRows;
  Print: AnsiString;
  n: LongInt;
begin
  Rows := nil;
  Print := '=';
  C := FConn.Open('SELECT steam_id64, role, commands FROM zs_web_staff ORDER BY steam_id64 LIMIT ' + IntToStr(STAFF_MAX));
  try
    while C.Next do
    begin
      n := Length(Rows);
      SetLength(Rows, n + 1);
      Rows[n].Steam := C.Str(0);
      Rows[n].Admin := C.Str(1) = 'admin';
      Rows[n].Words := C.Str(2);
      Print := Print + C.Str(0) + #9 + C.Str(1) + #9 + C.Str(2) + #10;
    end;
  finally
    C.Free;
  end;
  if Print = FStaffPrint then
    Exit;
  FStaffPrint := Print;
  EnterCriticalSection(FLock);
  try
    FStaff := Rows;
    FStaffNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeStaff(out Rows: TStaffRows): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FStaffNew;
    Rows := FStaff;
    FStaff := nil;
    FStaffNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.PutLists(const L: TWebMapLists; State: LongInt);
begin
  EnterCriticalSection(FLock);
  try
    FLists := L;
    FListsState := State;
    FListsNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeLists(out L: TWebMapLists; out State: LongInt): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FListsNew;
    L := FLists;
    State := FListsState;
    FLists := nil;
    FListsNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function InboxUnreadSQL(const Members: AnsiString): AnsiString;
begin
  { both sides of a conversation (lib/messages.php: pm_mine_sql): what the member deleted (cleared, trash) hides the
    messages up to there; a message counts while unread, not removed and not the member's own }
  Result := 'SELECT x.me, m.sender_id, COUNT(*), MAX(m.id) FROM (' +
    'SELECT t.id, t.u_low AS me, t.low_cleared AS cleared, t.low_trash AS trash, t.last_id ' +
    'FROM zs_web_pm_threads t WHERE t.u_low IN (' + Members + ') UNION ALL ' +
    'SELECT t.id, t.u_high, t.high_cleared, t.high_trash, t.last_id ' +
    'FROM zs_web_pm_threads t WHERE t.u_high IN (' + Members + ')) x ' +
    'JOIN zs_web_pm_messages m ON m.thread_id = x.id AND m.id > GREATEST(x.cleared, x.trash) ' +
    'WHERE x.last_id > GREATEST(x.cleared, x.trash) AND m.sender_id <> x.me AND m.read_at = 0 AND m.removed = '''' ' +
    'GROUP BY x.me, m.sender_id';
end;

{ the members of the profiles asked (zs_web_member_profiles, written by the website), their unread messages
  by sender and the senders' names as the website shows them (lib/people.php: people_cards). A profile the website
  does not know is IB_NOLINK; the others IB_READ, Quiet when the member wants no notices in the game. }
procedure TMirrorThread.ReadInbox(const Ask: TInboxAsks; var L: TInboxNewsList);
type
  TSent = record
    Member, Sender, Count: LongInt;
    Newest: Int64;
  end;
var
  C: TMyCursor;
  Pids, Mids, Sids: AnsiString;
  Member: array of LongInt;
  Sent: array of TSent;
  SenderId: array of LongInt;
  SenderName: array of AnsiString;
  Mine: array of LongInt;
  k, j, i, n, Pid, Best: LongInt;
  T: LongInt;

  function NameOf(Id: LongInt): AnsiString;
  var
    q: LongInt;
  begin
    for q := 0 to High(SenderId) do
      if SenderId[q] = Id then
        Exit(SenderName[q]);
    Result := '#' + IntToStr(Id);
  end;

  procedure AddId(var List: AnsiString; Id: LongInt);
  begin
    if Pos(',' + IntToStr(Id) + ',', ',' + List + ',') > 0 then
      Exit;
    if List <> '' then
      List := List + ',';
    List := List + IntToStr(Id);
  end;

begin
  SetLength(L, Length(Ask));
  SetLength(Member, Length(Ask));
  Pids := '';
  for k := 0 to High(Ask) do
  begin
    L[k] := Default(TInboxNews);
    L[k].Slot := Ask[k].Slot;
    L[k].Gen := Ask[k].Gen;
    L[k].Profile := Ask[k].Profile;
    L[k].State := IB_NOLINK;
    Member[k] := 0;
    AddId(Pids, Ask[k].Profile);
  end;
  if Pids = '' then
    Exit;
  C := FConn.Open('SELECT mp.profile_id, mp.member_id, m.pm_game FROM zs_web_member_profiles mp ' +
    'JOIN zs_web_members m ON m.id = mp.member_id WHERE mp.server_id = ' + MyInt(FServerId) +
    ' AND mp.profile_id IN (' + Pids + ')');
  try
    while C.Next do
    begin
      Pid := LongInt(C.Int(0));
      for k := 0 to High(Ask) do
        if Ask[k].Profile = Pid then
        begin
          Member[k] := LongInt(C.Int(1));
          L[k].State := IB_READ;
          L[k].Quiet := C.Int(2) = 0;
        end;
    end;
  finally
    C.Free;
  end;
  Mids := '';
  for k := 0 to High(Ask) do
    if Member[k] > 0 then
      AddId(Mids, Member[k]);
  if Mids = '' then
    Exit;
  Sent := nil;
  Sids := '';
  C := FConn.Open(InboxUnreadSQL(Mids));
  try
    while C.Next do
    begin
      n := Length(Sent);
      SetLength(Sent, n + 1);
      Sent[n].Member := LongInt(C.Int(0));
      Sent[n].Sender := LongInt(C.Int(1));
      Sent[n].Count := LongInt(Min(C.Int(2), Int64(High(LongInt))));
      Sent[n].Newest := C.Int(3);
      AddId(Sids, Sent[n].Sender);
    end;
  finally
    C.Free;
  end;
  if Sids = '' then
    Exit;
  SenderId := nil;
  SenderName := nil;
  C := FConn.Open('SELECT m.id, COALESCE(NULLIF(TRIM(p.name), ''''), NULLIF(TRIM(m.display), ''''), ' +
    'CONCAT(''#'', m.id)) FROM zs_web_members m LEFT JOIN zs_players p ' +
    'ON p.server_id = IF(m.social_pid > 0, m.social_sid, m.home_sid) ' +
    'AND p.profile_id = IF(m.social_pid > 0, m.social_pid, m.home_pid) WHERE m.id IN (' + Sids + ')');
  try
    while C.Next do
    begin
      n := Length(SenderId);
      SetLength(SenderId, n + 1);
      SetLength(SenderName, n + 1);
      SenderId[n] := LongInt(C.Int(0));
      SenderName[n] := InboxName(Utf8ToCodepage(C.Str(1), FCodepage));
    end;
  finally
    C.Free;
  end;
  for k := 0 to High(Ask) do
  begin
    if Member[k] <= 0 then
      Continue;
    { this member's senders, newest first }
    Mine := nil;
    for j := 0 to High(Sent) do
      if Sent[j].Member = Member[k] then
      begin
        SetLength(Mine, Length(Mine) + 1);
        Mine[High(Mine)] := j;
      end;
    for i := 0 to High(Mine) - 1 do
    begin
      Best := i;
      for j := i + 1 to High(Mine) do
        if Sent[Mine[j]].Newest > Sent[Mine[Best]].Newest then
          Best := j;
      T := Mine[i];
      Mine[i] := Mine[Best];
      Mine[Best] := T;
    end;
    if Length(Mine) = 0 then
      Continue;
    for i := 0 to High(Mine) do
    begin
      L[k].Unread := L[k].Unread + Sent[Mine[i]].Count;
      if i < INBOX_NAMES then
        L[k].Names[i] := NameOf(Sent[Mine[i]].Sender);
    end;
    L[k].Newest := Sent[Mine[0]].Newest;
    L[k].Senders := Length(Mine);
  end;
end;

procedure TMirrorThread.InboxPass(const Ask: TInboxAsks; Epoch: LongInt);
var
  L: TInboxNewsList;
  State, k: LongInt;
begin
  if Epoch <> FInboxEpoch then
  begin
    FInboxEpoch := Epoch;
    FInboxOff := False;
  end;
  L := nil;
  State := IB_READ;
  if FInboxOff then
    State := IB_FAIL
  else if (FConn = nil) or not FConn.Connected then
    State := IB_DOWN
  else
    try
      ReadInbox(Ask, L);
    except
      on Ex: Exception do
      begin
        { no table or column (the website's community.sql not applied) or no right: said once }
        if (Ex is EMyError) and ((EMyError(Ex).Code = 1054) or (EMyError(Ex).Code = 1142) or
           (EMyError(Ex).Code = 1146)) then
        begin
          FInboxOff := True;
          State := IB_FAIL;
          Report('the messages of the website cannot be read (' + Ex.Message + '): players are not told of new ' +
            'messages until /zs_reload', True);
        end
        else
        begin
          State := IB_DOWN;
          Report('reading the messages of the website: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    end;
  if State <> IB_READ then
  begin
    SetLength(L, Length(Ask));
    for k := 0 to High(Ask) do
    begin
      L[k] := Default(TInboxNews);
      L[k].Slot := Ask[k].Slot;
      L[k].Gen := Ask[k].Gen;
      L[k].Profile := Ask[k].Profile;
      L[k].State := State;
    end;
  end;
  PutInbox(L);
end;

procedure TMirrorThread.PutInbox(const L: TInboxNewsList);
var
  k, n: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    { answers the engine did not take yet stay: the newer ones come after them }
    n := Length(FInboxNews);
    SetLength(FInboxNews, n + Length(L));
    for k := 0 to High(L) do
      FInboxNews[n + k] := L[k];
    FInboxNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeInbox(out L: TInboxNewsList): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FInboxNew;
    L := FInboxNews;
    FInboxNews := nil;
    FInboxNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.SubmitInbox(const Ask: TInboxAsks; Epoch: LongInt);
begin
  EnterCriticalSection(FLock);
  try
    FInboxAsk := Copy(Ask);
    FInboxAskEpoch := Epoch;
    FInboxHasAsk := True;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TMirrorThread.TakeDecisions(out D: TMirrorDecisions): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    D := FDecisions;
    FDecisions := nil;
  finally
    LeaveCriticalSection(FLock);
  end;
  Result := Length(D) > 0;
end;
