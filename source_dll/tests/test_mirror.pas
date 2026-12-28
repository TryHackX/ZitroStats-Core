program test_mirror;

{ The thread of the copy to MySQL (zs_mysql) when the database fails: a database of a few lines answers every
  statement with OK and no rows, except the ones the test lets it refuse. A step that failed leaves no connection to
  the next one, which has to make its own; a database that is gone is tried once a pass; the replays and demos not
  sent go with a later pass. The passes are driven here (MirrorTick with a clock that runs ahead), so nothing waits
  for MirrorIntervalSeconds. The end of the game: the answers to the website and the requests nobody carried out. No
  database is needed. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, sockets, zs_types, zs_util, zs_db, zs_engine, zs_climbrec, zs_climb, zs_fileio, zs_fightlog,
  zs_mysql;

const
  SEND_FLAGS = {$IFDEF UNIX}$4000{$ELSE}0{$ENDIF};   { MSG_NOSIGNAL: a closed connection is no signal }

type
  TRefusal = record
    Part: AnsiString;       { the statements that hold this text }
    Code, Times: LongInt;   { the error, how often (-1: always) }
  end;

  TOneRow = record
    Part, Packets: AnsiString;   { the first statement that holds Part gets this row }
  end;

  TFakeDatabase = class(TThread)
  private
    FListen: LongInt;
    FLock: TRTLCriticalSection;
    FSeen: TStringList;
    FRefusals: array of TRefusal;
    FRows: array of TOneRow;
    FLogins: LongInt;
    procedure Serve(C: LongInt);
    function Verdict(const SQL: AnsiString): LongInt;
    function RowFor(const SQL: AnsiString; out Packets: AnsiString): Boolean;
  protected
    procedure Execute; override;
  public
    Port: Word;
    Ready: Boolean;
    Down: Boolean;          { every login is refused }
    Mute: Boolean;          { no statement is answered any more }
    constructor Create;
    destructor Destroy; override;
    procedure Refuse(const Part: AnsiString; Code: LongInt; Times: LongInt = 1);
    procedure GiveRow(const Part: AnsiString; const Fields: array of AnsiString);
    { the statements and logins are counted from here on }
    procedure Forget;
    function Seen(const Part: AnsiString): LongInt;
    { the first of them that holds Part }
    function Statement(const Part: AnsiString): AnsiString;
    { the text the last answer to request Id of a table gave, '' = none }
    function AnswerTo(const Table: AnsiString; Id: LongInt): AnsiString;
    function Logins: LongInt;
    procedure Cut;
  end;

var
  Failures: Integer = 0;
  Engine: TZSEngine = nil;
  Fake: TFakeDatabase;
  Messages: TStringList;
  Ahead: Int64 = 0;
  Root: AnsiString;

procedure Check(const Name: string; Ok: Boolean);
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
  end;
end;

{ ---------------- the database ---------------- }

function WirePacket(Seq: Byte; const Payload: AnsiString): AnsiString;
var
  L: LongInt;
begin
  L := Length(Payload);
  Result := AnsiChar(L and $FF) + AnsiChar((L shr 8) and $FF) + AnsiChar((L shr 16) and $FF) + AnsiChar(Seq) + Payload;
end;

function ErrorPacket(Seq: Byte; Code: LongInt): AnsiString;
begin
  Result := WirePacket(Seq, #$FF + AnsiChar(Code and $FF) + AnsiChar(Code shr 8) + '#HY000refused by the test');
end;

procedure SendText(S: LongInt; const Data: AnsiString);
begin
  fpSend(S, @Data[1], Length(Data), SEND_FLAGS);
end;

function RecvPacket(S: LongInt; out Payload: AnsiString): Boolean;

  function All(P: PByte; Count: LongInt): Boolean;
  var
    Got: LongInt;
  begin
    while Count > 0 do
    begin
      Got := fpRecv(S, P, Count, 0);
      if Got <= 0 then
        Exit(False);
      Inc(P, Got);
      Dec(Count, Got);
    end;
    Result := True;
  end;

var
  Hd: array[0..3] of Byte;
begin
  Payload := '';
  Result := All(@Hd[0], 4);
  if not Result then
    Exit;
  SetLength(Payload, Hd[0] or (Hd[1] shl 8) or (Hd[2] shl 16));
  Result := (Payload = '') or All(@Payload[1], Length(Payload));
end;

{ an answer of one row: the number of columns, the columns, their end, the row, the end }
function RowPackets(const Fields: array of AnsiString): AnsiString;
const
  END_MARK = #$FE#0#0#2#0;
var
  k, Seq: LongInt;
  Row: AnsiString;
begin
  Result := WirePacket(1, AnsiChar(Length(Fields)));
  Seq := 2;
  Row := '';
  for k := 0 to High(Fields) do
  begin
    Result := Result + WirePacket(Seq, #3'def'#0#0#0#1'c');
    Row := Row + AnsiChar(Length(Fields[k])) + Fields[k];
    Inc(Seq);
  end;
  Result := Result + WirePacket(Seq, END_MARK) + WirePacket(Seq + 1, Row) + WirePacket(Seq + 2, END_MARK);
end;

constructor TFakeDatabase.Create;
var
  A: TInetSockAddr;
  Len: TSockLen;
begin
  inherited Create(True);
  FreeOnTerminate := False;
  InitCriticalSection(FLock);
  FSeen := TStringList.Create;
  FListen := fpSocket(AF_INET, SOCK_STREAM, 0);
  FillChar(A, SizeOf(A), 0);
  A.sin_family := AF_INET;
  A.sin_port := 0;
  A.sin_addr := StrToNetAddr('127.0.0.1');
  Ready := (FListen >= 0) and (fpBind(FListen, @A, SizeOf(A)) = 0) and (fpListen(FListen, 4) = 0);
  Len := SizeOf(A);
  Ready := Ready and (fpGetSockName(FListen, @A, @Len) = 0);
  Port := NToHs(A.sin_port);
end;

destructor TFakeDatabase.Destroy;
begin
  FSeen.Free;
  DoneCriticalSection(FLock);
  inherited Destroy;
end;

procedure TFakeDatabase.Execute;
var
  C: LongInt;
begin
  repeat
    C := fpAccept(FListen, nil, nil);
    if C < 0 then
      Exit;
    Serve(C);
    CloseSocket(C);
  until False;
end;

procedure TFakeDatabase.Serve(C: LongInt);
const
  GREETING = #10'8.0.99-fake'#0#7#0#0#0'12345678'#0#$09#$A2#45#2#0#$08#$00#21#0#0#0#0#0#0#0#0#0#0 +
    'abcdefghijkl'#0'mysql_native_password'#0;
  OK = #0#0#0#2#0#0#0;
  OK_ONE = #0#1#0#2#0#0#0;      { one row changed: a request was taken }
var
  Packet, Reply: AnsiString;
  Code: LongInt;
begin
  InterlockedIncrement(FLogins);
  if Down then
  begin
    SendText(C, ErrorPacket(0, 1040));
    Exit;
  end;
  SendText(C, WirePacket(0, GREETING));
  if not RecvPacket(C, Packet) then
    Exit;
  SendText(C, WirePacket(2, OK));
  while RecvPacket(C, Packet) and (Packet <> '') and (Packet[1] = #3) do
  begin
    Code := Verdict(Copy(Packet, 2, MaxInt));
    if Mute then
      Continue;
    if RowFor(Packet, Reply) then
      SendText(C, Reply)
    else if (Code = 0) and (Pos('SET result = ''running''', Packet) > 0) then
      SendText(C, WirePacket(1, OK_ONE))
    else if Code = 0 then
      SendText(C, WirePacket(1, OK))
    else
      SendText(C, ErrorPacket(1, Code));
    { a packet too big for it is the last one MySQL reads from a client }
    if Code = 1153 then
      Exit;
  end;
end;

function TFakeDatabase.Verdict(const SQL: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  EnterCriticalSection(FLock);
  try
    FSeen.Add(SQL);
    for k := 0 to High(FRefusals) do
      if (FRefusals[k].Times <> 0) and (Pos(FRefusals[k].Part, SQL) > 0) then
      begin
        if FRefusals[k].Times > 0 then
          Dec(FRefusals[k].Times);
        Exit(FRefusals[k].Code);
      end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFakeDatabase.RowFor(const SQL: AnsiString; out Packets: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  EnterCriticalSection(FLock);
  try
    for k := 0 to High(FRows) do
      if (FRows[k].Part <> '') and (Pos(FRows[k].Part, SQL) > 0) then
      begin
        Packets := FRows[k].Packets;
        FRows[k].Part := '';
        Exit(True);
      end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFakeDatabase.GiveRow(const Part: AnsiString; const Fields: array of AnsiString);
begin
  EnterCriticalSection(FLock);
  try
    SetLength(FRows, Length(FRows) + 1);
    FRows[High(FRows)].Part := Part;
    FRows[High(FRows)].Packets := RowPackets(Fields);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFakeDatabase.Refuse(const Part: AnsiString; Code: LongInt; Times: LongInt);
begin
  EnterCriticalSection(FLock);
  try
    SetLength(FRefusals, Length(FRefusals) + 1);
    FRefusals[High(FRefusals)].Part := Part;
    FRefusals[High(FRefusals)].Code := Code;
    FRefusals[High(FRefusals)].Times := Times;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFakeDatabase.Forget;
begin
  EnterCriticalSection(FLock);
  try
    FSeen.Clear;
    FLogins := 0;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFakeDatabase.Seen(const Part: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  EnterCriticalSection(FLock);
  try
    for k := 0 to FSeen.Count - 1 do
      if Pos(Part, FSeen[k]) > 0 then
        Inc(Result);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFakeDatabase.Statement(const Part: AnsiString): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  EnterCriticalSection(FLock);
  try
    for k := 0 to FSeen.Count - 1 do
      if Pos(Part, FSeen[k]) > 0 then
        Exit(FSeen[k]);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFakeDatabase.AnswerTo(const Table: AnsiString; Id: LongInt): AnsiString;
const
  MARK = 'SET applied_at = NOW(), result = _utf8mb4 X''';
var
  k, p: LongInt;
begin
  Result := '';
  EnterCriticalSection(FLock);
  try
    for k := FSeen.Count - 1 downto 0 do
    begin
      p := Pos(MARK, FSeen[k]);
      if (p = 0) or (Pos('UPDATE ' + Table + ' ', FSeen[k]) = 0) or
         (Pos(' WHERE id = ' + IntToStr(Id) + ' AND', FSeen[k]) = 0) then
        Continue;
      Inc(p, Length(MARK));
      Exit(HexToBytes(Copy(FSeen[k], p, Pos('''', FSeen[k], p) - p)));
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFakeDatabase.Logins: LongInt;
begin
  Result := InterlockedExchangeAdd(FLogins, 0);
end;

procedure TFakeDatabase.Cut;
begin
  fpShutdown(FListen, 2);
  CloseSocket(FListen);
end;

{ ---------------- the server ---------------- }

procedure DeleteTree(const Dir: AnsiString);
var
  SR: TSearchRec;
  P: AnsiString;
begin
  if FindFirst(Dir + PathDelim + '*', faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Name = '.') or (SR.Name = '..') then
        Continue;
      P := Dir + PathDelim + SR.Name;
      if (SR.Attr and faDirectory) <> 0 then
        DeleteTree(P)
      else
        DeleteFile(P);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  RemoveDir(Dir);
end;

{ the thread has written its batch, and what it said is in Messages }
function PassDone: Boolean;
var
  T0: Int64;
  A: TZSAction;
begin
  Result := False;
  T0 := MonoMs;
  while not Result and (MonoMs - T0 < 20000) do
  begin
    Sleep(5);
    EnterCriticalSection(Engine.StateLock);
    try
      Result := Pos('| idle', MirrorStatusLine(Engine, MonoMs)) > 0;
      if Result then
        MirrorTick(Engine, MonoMs);
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
  end;
  while Engine.PopAction(A) do
    if A.Kind = ACT_WRITELN then
      Messages.Add(A.Text);
end;

{ one pass of the copy, without the wait between two of them; the statements and messages are those of this pass }
procedure Pass;
begin
  Fake.Forget;
  Messages.Clear;
  Inc(Ahead, 20000);
  EnterCriticalSection(Engine.StateLock);
  try
    MirrorTick(Engine, MonoMs + Ahead);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  if not PassDone then
    Check('a pass of the copy ends within 20 s', False);
end;

procedure StartServer(const Name: AnsiString; const Settings: array of AnsiString);
var
  Dir: AnsiString;
  L: TStringList;
  k: LongInt;
  T0: Int64;
begin
  { the folders of the settings (the demos of the runs) are those of the server: the current folder }
  Dir := Root + PathDelim + Name;
  ForceDirectories(Dir + PathDelim + 'script');
  SetCurrentDir(Dir);
  L := TStringList.Create;
  try
    L.Add('[MySQL]');
    L.Add('Enabled = 1');
    L.Add('Host = 127.0.0.1');
    L.Add('Port = ' + IntToStr(Fake.Port));
    L.Add('Database = zs');
    L.Add('User = zs');
    L.Add('Password = zs');
    L.Add('ServerID = 1');
    L.Add('MirrorIntervalSeconds = 5');
    for k := 0 to High(Settings) do
      L.Add(Settings[k]);
    L.SaveToFile(Dir + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  Fake.Forget;
  Messages.Clear;
  Ahead := 0;
  Engine := TZSEngine.Create(Dir + PathDelim + 'script');
  Engine.Start;
  T0 := MonoMs;
  while (Fake.Seen('INTO zs_server (') = 0) and (MonoMs - T0 < 20000) do
    Sleep(5);
  Check(Name + ': the first pass is written', PassDone and (Fake.Seen('INTO zs_server (') = 1));
end;

function Said(const Part: AnsiString): Boolean;
begin
  Result := Pos(Part, Messages.Text) > 0;
end;

{ ---------------- the tests ---------------- }

const
  { what reads the requests of the website }
  DECISIONS = 'payload FROM zs_climb_decisions';
  SETTINGS_ASKED = 'payload FROM zs_settings_requests';

{ a server without [Climb]: its steps are the fight log, the requests, the map lists and the other servers }
procedure StepTests;
begin
  Fake.Refuse('zs_web_lists', 1146);
  StartServer('steps', ['SharedProfiles = 1', '[FightLog]', 'Enabled = 1']);
  Check('no map lists on the website: said, and the other servers are read all the same',
    Said('map lists of the website cannot be read') and not Said('ccess violation') and
    (Fake.Seen('FROM zs_players WHERE server_id <>') > 0));

  Fake.Refuse('zs_fight_state', 1205);
  Pass;
  Check('the fight log fails: the requests of the website are read on a new connection',
    Said('fight log: MySQL error 1205') and not Said('ccess violation') and (Fake.Logins = 1) and
    (Fake.Seen(DECISIONS) = 1) and (Fake.Seen(SETTINGS_ASKED) = 1) and
    (Fake.Seen('FROM zs_players WHERE server_id <>') > 0));

  Fake.Refuse(DECISIONS, 1205);
  Pass;
  Check('the decisions fail: the settings requests are read on a new connection',
    Said('reading zs_climb_decisions: MySQL error 1205') and not Said('ccess violation') and (Fake.Logins = 1) and
    (Fake.Seen(SETTINGS_ASKED) = 1));

  { 1053: the database says that it stops, and closes }
  Fake.Refuse('zs_fight_state', 1053);
  Fake.Down := True;
  Pass;
  Check('the database is gone: one try in the pass, not one a step', Said('fight log: MySQL error 1053') and
    Said('MySQL error 1040') and not Said('ccess violation') and (Fake.Logins = 1) and (Fake.Seen(DECISIONS) = 0));
  Fake.Down := False;
  Pass;
  Check('and the next pass goes on by itself', (Fake.Logins = 1) and (Fake.Seen(DECISIONS) = 1) and
    (Fake.Seen(SETTINGS_ASKED) = 1) and not Said('MySQL error'));
  FreeAndNil(Engine);
end;

{ a pass while the engine stands still (the caller holds its lock): what the thread takes stays with the thread }
procedure PassUnseen;
var
  T0: Int64;
begin
  Fake.Forget;
  Inc(Ahead, 20000);
  repeat
    MirrorTick(Engine, MonoMs + Ahead);
  until not MirrorPreparing(Engine);
  T0 := MonoMs;
  while (Pos('| idle', MirrorStatusLine(Engine, MonoMs)) = 0) and (MonoMs - T0 < 20000) do
    Sleep(5);
end;

{ the end of the game: the answers no pass has written yet, the requests taken and not carried out, a backup that
  an operation waits for, a database that does not answer }
procedure StopTests;
var
  T0: Int64;
  Log: AnsiString;
begin
  { an answer that waits for the next pass }
  StartServer('stop', []);
  Fake.GiveRow(DECISIONS, ['31', '0', 'playerreset', '', 'QA', '', '4711', '']);
  Pass;
  Check('a request of the website: carried out, its answer waits for the next pass',
    (Fake.Seen('SET result = ''running'' WHERE id = 31') = 1) and (Fake.AnswerTo('zs_climb_decisions', 31) = ''));
  FreeAndNil(Engine);
  Check('the game stops: the answer is written', Fake.AnswerTo('zs_climb_decisions', 31) = 'refused: no account #4711');

  { requests the thread took and the engine never got }
  StartServer('stop', []);
  Fake.GiveRow(DECISIONS, ['32', '0', 'playerreset', '', 'QA', '', '4711', '']);
  Fake.GiveRow(SETTINGS_ASKED, ['7', 'QA', '00000000', '']);
  EnterCriticalSection(Engine.StateLock);
  try
    PassUnseen;
    MirrorLastStep(Engine);
    Check('requests taken that nobody carried out go back to the ones waiting, in both tables',
      (Fake.Seen('SET result = ''running''') = 2) and
      (Fake.Seen('UPDATE zs_climb_decisions SET result = NULL WHERE id = 32 AND server_id = 1 AND applied_at IS NULL ' +
        'AND result = ''running''') = 1) and
      (Fake.Seen('UPDATE zs_settings_requests SET result = NULL WHERE id = 7 AND server_id = 1 AND applied_at IS NULL ' +
        'AND result = ''running''') = 1) and
      (Fake.AnswerTo('zs_climb_decisions', 32) = '') and (Fake.AnswerTo('zs_settings_requests', 7) = ''));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  FreeAndNil(Engine);

  { an operation that waits for the backup before it }
  StartServer('stop', []);
  Fake.GiveRow(DECISIONS, ['33', '0', 'serverreset', '', 'QA', '', '', '']);
  { the first snapshot of the start would hold the operation off }
  T0 := MonoMs;
  while Engine.DB.SnapshotActive and (MonoMs - T0 < 10000) do
    Sleep(20);
  EnterCriticalSection(Engine.StateLock);
  try
    PassUnseen;
    MirrorTick(Engine, MonoMs);
    MirrorLastStep(Engine);
    Check('an operation that still waits for its backup: it was accepted, then failed, nothing was changed',
      (Fake.Seen(' WHERE id = 33 AND server_id = 1') = 3) and
      (Fake.AnswerTo('zs_climb_decisions', 33) = 'failed: the game stopped, nothing was changed'));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  FreeAndNil(Engine);

  { [MySQL] changed by /zs_reload: another thread }
  StartServer('stop', []);
  Fake.GiveRow(DECISIONS, ['34', '0', 'playerreset', '', 'QA', '', '4712', '']);
  EnterCriticalSection(Engine.StateLock);
  try
    PassUnseen;
    Engine.Cfg.MySQLUser := 'other';
    MirrorTick(Engine, MonoMs);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Pass;
  Check('a reload that starts the copy again: a request taken before it is carried out, the new thread answers it',
    Fake.AnswerTo('zs_climb_decisions', 34) = 'refused: no account #4712');

  { the pass that carries the answer has just begun: it is waited for, or the last step writes it }
  Fake.GiveRow(DECISIONS, ['36', '0', 'playerreset', '', 'QA', '', '4714', '']);
  Pass;
  EnterCriticalSection(Engine.StateLock);
  try
    Inc(Ahead, 20000);
    repeat
      MirrorTick(Engine, MonoMs + Ahead);
    until not MirrorPreparing(Engine);
    MirrorLastStep(Engine);
    Check('an answer on its way when the game stops', Fake.AnswerTo('zs_climb_decisions', 36) = 'refused: no account #4714');
    MirrorTick(Engine, MonoMs);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;

  { the database stops answering: an answer and a merge of the fight log cannot be written }
  Fake.GiveRow(DECISIONS, ['35', '0', 'playerreset', '', 'QA', '', '4713', '']);
  Pass;
  Fake.Mute := True;
  Engine.FightQueue.AddOp(FLOP_MERGE, 12, 12, 5);
  T0 := MonoMs;
  FreeAndNil(Engine);
  T0 := MonoMs - T0;
  Fake.Mute := False;
  Check(Format('the database does not answer: the game waits 3 seconds, not more (%d ms)', [T0]),
    (T0 >= 2900) and (T0 < 4500));
  if not ReadWholeFile('logs' + PathDelim + 'zitrostats' + PathDelim + 'errors.log', Log) then
    Log := '';
  Check('errors.log says what was not written: the answer, the merge with its accounts',
    (Pos('the answer to request 35 of the website could not be written before the stop: refused: no account #4713', Log) > 0) and
    (Pos('stay as they were: merge of #12 into #5', Log) > 0));
  StartServer('stop', []);
  Check('after a /recompile the first pass writes the answer', Fake.AnswerTo('zs_climb_decisions', 35) =
    'refused: no account #4713');
  FreeAndNil(Engine);
end;

function NewRun(const Map: AnsiString; const Demo: AnsiString = ''): LongInt;
var
  R: TClimbRunRec;
begin
  R := Default(TClimbRunRec);
  R.AccountId := 1;
  R.Mode := CLIMB_PURE;
  R.MapName := Map;
  R.PlayerName := 'Ann';
  R.Ticks := 1000;
  R.Date := Now;
  R.Status := CLIMB_APPROVED;
  R.Replay := True;
  R.Demo := Demo;
  EnterCriticalSection(Engine.StateLock);
  try
    Result := Engine.DB.Climb.AddRun(R);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure PutFile(const Path: AnsiString);
begin
  ForceDirectories(ExtractFilePath(Path));
  WriteFileAtomic(Path, 'the ticks of a run', False);
end;

function NewRunWithReplay(const Map: AnsiString): LongInt;
begin
  Result := NewRun(Map);
  PutFile(Engine.ClimbReplayFile(Result));
end;

{ how often the file of the run was sent in the last pass }
function Sent(RunId: LongInt; const Table: AnsiString = 'zs_climb_replays'): LongInt;
begin
  Result := Fake.Seen('INTO ' + Table + ' (server_id, run_id, format, bytes, data, updated_at) VALUES (1, ' +
    IntToStr(RunId) + ', 1,');
end;

{ a climb server: a run is named to the thread once, when it changes, so what was not sent then must be kept }
procedure ReplayTests;
var
  A, B, k: LongInt;
begin
  StartServer('climb', ['[Climb]', 'Enabled = 1']);

  A := NewRun('climb_one', 'autorecord.sdm');
  Pass;
  Check('a run whose files are not written yet', (Fake.Seen('INTO zs_climb_runs') = 1) and (Sent(A) = 0) and
    (Sent(A, 'zs_climb_demos') = 0));
  PutFile(Engine.ClimbReplayFile(A));
  Pass;
  Check('its replay goes with the next pass, though the run did not change', (Fake.Seen('INTO zs_climb_runs') = 0) and
    (Sent(A) = 1) and (Sent(A, 'zs_climb_demos') = 0));
  PutFile(Engine.ClimbRunDemoFile(A));
  Pass;
  Check('its demo as well, and the replay does not go twice', (Sent(A) = 0) and (Sent(A, 'zs_climb_demos') = 1));

  A := NewRunWithReplay('climb_two');
  B := NewRunWithReplay('climb_two');
  Fake.Refuse('INTO zs_climb_replays', 1205);
  Pass;
  Check('sending breaks off at the first replay', Said('zs_climb_replays: MySQL error 1205') and (Sent(A) + Sent(B) = 1));
  Pass;
  Check('both go with the next pass', (Sent(A) = 1) and (Sent(B) = 1));

  { the newest goes first: it is the one refused }
  A := NewRunWithReplay('climb_three');
  B := NewRunWithReplay('climb_three');
  Fake.Refuse('VALUES (1, ' + IntToStr(B) + ', 1,', 1406);
  Pass;
  Check('a replay the table refuses: said, and the others go in the same pass', (Sent(B) = 1) and (Sent(A) = 1) and
    (Fake.Logins = 0) and Said(Format('the replay of run #%d is refused', [B])));
  Pass;
  Check('and it is not tried again', (Sent(B) = 0) and (Sent(A) = 0));

  A := NewRunWithReplay('climb_four');
  B := NewRunWithReplay('climb_four');
  Fake.Refuse('VALUES (1, ' + IntToStr(B) + ', 1,', 1153);
  Pass;
  Check('a replay too big for the database, which closes the connection', (Sent(B) = 1) and (Sent(A) = 0) and
    Said(Format('the replay of run #%d is refused', [B])));
  Pass;
  Check('the others go with the next pass, not this one', (Sent(B) = 0) and (Sent(A) = 1));

  A := NewRunWithReplay('climb_five');
  Fake.Refuse(DECISIONS, 1053);
  Fake.Down := True;
  Pass;
  Check('the pass ends before the replays', (Sent(A) = 0) and (Fake.Logins = 1) and not Said('ccess violation'));
  Fake.Down := False;
  Pass;
  Check('its replay goes with the next one', Sent(A) = 1);

  A := NewRun('climb_six');
  Pass;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.DB.Climb.RemoveRun(A);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  { the engine deletes the files of the run in the meantime; a late one is written after that }
  Sleep(500);
  PutFile(Engine.ClimbReplayFile(A));
  Pass;
  Check('a deleted run leaves the table', Fake.Seen('DELETE FROM zs_climb_replays WHERE server_id = 1 AND run_id IN (' +
    IntToStr(A) + ')') = 1);
  Check('and its replay is not sent after it', Sent(A) = 0);
  Pass;
  Check('nor in the pass after', Sent(A) = 0);

  { a file that never comes is not looked for forever }
  A := NewRun('climb_seven');
  for k := 1 to 25 do
    Pass;
  PutFile(Engine.ClimbReplayFile(A));
  Pass;
  Check('a file missing for many passes waits for the next whole pass', Sent(A) = 0);
  FreeAndNil(Engine);
end;

{ the runs read at the start are no changes: after the first pass only the runs of a map that changed are written }
procedure LoadedRunsTest;
var
  Old, k, M: LongInt;
  Rows: AnsiString;
begin
  StartServer('again', ['[Climb]', 'Enabled = 1']);
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.DB.CreateProfile('Ann', 'S7001', 'HW-7001', '192.0.2.7', 1000);
    for k := 0 to 3 do
    begin
      M := Engine.DB.FindMap('climb_' + IntToStr(k), True);
      Engine.DB.Maps[M].ClimbTier := 1;
      Engine.DB.TouchMap(M);
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  for k := 1 to 40 do
    NewRun('climb_' + IntToStr(k mod 4));
  FreeAndNil(Engine);
  StartServer('again', ['[Climb]', 'Enabled = 1']);
  EnterCriticalSection(Engine.StateLock);
  try
    Old := Engine.DB.Climb.RunPlaces;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Rows := Fake.Statement('INTO zs_climb_runs');
  Check('the runs are read again and all of them written in the first pass', (Old = 40) and
    (Pos('(1, 1, 1, ', Rows) > 0) and (Pos('(1, 40, 1, ', Rows) > 0));
  k := NewRun('climb_new');
  Pass;
  Rows := Fake.Statement('INTO zs_climb_runs');
  Check('a new run: only it is written, not every run of the server again', (k = 41) and
    (Pos('(1, 41, 1, ', Rows) > 0) and (Pos('(1, 1, 1, ', Rows) = 0) and (Pos('(1, 40, 1, ', Rows) = 0));
  Pass;
  Check('and nothing in the pass after', Fake.Seen('INTO zs_climb_runs') = 0);
  FreeAndNil(Engine);
end;

begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'mirror_tmp');
  DeleteTree(Root);
  Messages := TStringList.Create;
  Fake := TFakeDatabase.Create;
  Check('the test database listens', Fake.Ready);
  if Fake.Ready then
  begin
    Fake.Start;
    StepTests;
    StopTests;
    ReplayTests;
    LoadedRunsTest;
  end;
  Fake.Cut;
  Fake.WaitFor;
  Fake.Free;
  Messages.Free;
  SetCurrentDir(ExtractFilePath(Root));
  DeleteTree(Root);
  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
