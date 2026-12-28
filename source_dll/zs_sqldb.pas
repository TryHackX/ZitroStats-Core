unit zs_sqldb;

{ [MySQL] Engine = mysql: one statistics database for every game server.

  The tables hold the accounts, maps, server record and seasons of all servers together. Every
  server keeps the whole of it in memory - commands, rankings and the HUD read memory,
  so nothing waits for the database - and exchanges its changes with the tables every
  SyncSeconds, on a thread of its own:
  - what changed here goes in as a three-way merge (zs_fields, Merge3*): the thread locks the
    rows, reads what the other servers wrote, puts this server's changes since the last exchange
    on top and writes the result. Counters of several servers add up and nothing is overwritten,
    however many servers write at the same time. The writers take turns on one row of zs_db_meta,
    which also numbers the changes (seq);
  - what the other servers wrote since the last exchange (a higher seq) comes back and is merged
    the same way into memory, on the engine thread.
  The game thread never waits: the engine thread hands a batch over and takes the answer on a
  later tick. The files stay as a cache: a server that cannot reach the database starts from them
  and sends what it collected once the database answers again.

  The first time a server uses the database it brings its own data along: an account of the same
  SteamID - or, without Steam, of the same computer (HWID), as on one server - is added to the one
  that is there, every other account gets a number of the database. Two accounts with a password
  each stay apart: two owners, two passwords.

  What changed here and has not reached the database yet is kept beside the files
  (zitrostats.shared) when the server stops, and every half a minute while the database does not
  answer, with the state the database had before it. A server that stops without the database
  sends it at its next start, before the database is read.

  A server that starts without the database exchanges by the numbers of its files only once it
  finds its join mark in the database: one that never joined it (or whose join went in while the
  rest of its start failed) writes nothing until its next start, which joins it, instead of
  writing its accounts over the accounts that have those numbers in the database.

  The player-on-map records ([Matrix], zs_matrix) go the same way in a table of their own
  (zs_db_player_maps, one row per account number and map name): merged three ways inside the push
  behind a savepoint - whatever goes wrong there is taken back alone and the rest of the exchange
  goes in - and read back from a seq of their own. A record of an account the database has no
  number for yet waits until the account went in; a removed record is a row with deleted = 1 and
  no data, so the other servers learn of the removal. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util, zs_config, zs_fields, zs_db, zs_store, zs_engine;

var
  { how long a start waits while another session of the database holds its ServerID (MyTakeLock: the one of a server
    that vanished ends after two minutes); the tests set less }
  SqlIdWaitMs: LongInt = 130000;

{ LoadData, on the engine thread before the engine is ready. True when the shared database is
  in memory now; False when it could not be reached (the files are used, and the exchange starts
  as soon as it answers). }
function SqlStart(E: TZSEngine): Boolean;
procedure SqlTick(E: TZSEngine; NowMs: Int64);
function SqlSaveCheckpoint(E: TZSEngine): Boolean;
{ at shutdown: what is left goes in, waiting a few seconds at most }
procedure SqlShutdown(E: TZSEngine);
{ a job of the whole database (the daily balance, the season): True for the one server that got
  it; asked on the next exchange, so the first calls say False }
function SqlJob(E: TZSEngine; const Name: AnsiString; Key: LongInt): Boolean;
function SqlStatusText(E: TZSEngine): AnsiString;

implementation

uses
  zs_fileio, DateUtils, md5, mysqlwire, zs_crash, zs_service, zs_matrix, zs_fightlog;

var
  { the numbers the first join gave the accounts of this server (old number -> new number, the
    objects), until SqlStart has moved the climb times and runs over to them }
  JoinIdMap: TStringList = nil;
  { a list of changes that could neither be read nor moved aside at the start: no list is written
    over it, or removed, until it can be moved (WritePending) }
  PendingStuck: AnsiString = '';

const
  SK_ACCOUNT = 1;
  SK_MAP = 2;
  SK_SERVER = 3;
  SK_SEASON = 4;
  SK_DELETE = 5;
  SK_PLAYERMAP = 6;       { a player-on-map record ([Matrix]); Snap = '' is its removal }
  ID_BLOCK = 200;
  ID_LOW = 50;
  PUSH_CHUNK = 200;
  PM_PUSH_CHUNK = 400;    { player-on-map records in one exchange }

  ACC_COLS: array[0..15] of AnsiString = (
    'id INT NOT NULL', 'steam VARCHAR(40) NULL', 'hwid_key VARCHAR(32) NULL', 'name VARCHAR(64) NOT NULL DEFAULT ''''',
    'points INT NOT NULL DEFAULT 0', 'kills INT NOT NULL DEFAULT 0', 'deaths INT NOT NULL DEFAULT 0',
    'playtime_sec BIGINT NOT NULL DEFAULT 0', 'last_seen DATETIME NULL', 'data MEDIUMBLOB NULL',
    'version BIGINT NOT NULL DEFAULT 0', 'seq BIGINT NOT NULL DEFAULT 0', 'deleted TINYINT NOT NULL DEFAULT 0',
    'merged_into INT NOT NULL DEFAULT 0', 'updated_by INT NOT NULL DEFAULT 0', 'updated_at DATETIME NULL');
  ACC_KEYS = 'PRIMARY KEY (id), KEY idx_seq (seq), KEY idx_steam (steam), KEY idx_hwid (hwid_key), KEY idx_name (name), ' +
    'KEY idx_points (points)';
  MAP_COLS: array[0..9] of AnsiString = (
    'name VARCHAR(64) NOT NULL', 'id INT NOT NULL DEFAULT 0', 'plays INT NOT NULL DEFAULT 0',
    'kills INT NOT NULL DEFAULT 0', 'playtime_sec BIGINT NOT NULL DEFAULT 0', 'data MEDIUMBLOB NULL',
    'version BIGINT NOT NULL DEFAULT 0', 'seq BIGINT NOT NULL DEFAULT 0', 'updated_by INT NOT NULL DEFAULT 0',
    'updated_at DATETIME NULL');
  MAP_KEYS = 'PRIMARY KEY (name), KEY idx_seq (seq)';
  SRV_COLS: array[0..5] of AnsiString = (
    'id INT NOT NULL', 'data MEDIUMBLOB NULL', 'version BIGINT NOT NULL DEFAULT 0', 'seq BIGINT NOT NULL DEFAULT 0',
    'updated_by INT NOT NULL DEFAULT 0', 'updated_at DATETIME NULL');
  SRV_KEYS = 'PRIMARY KEY (id)';
  SEASON_COLS: array[0..4] of AnsiString = (
    'id INT NOT NULL', 'data MEDIUMBLOB NULL', 'seq BIGINT NOT NULL DEFAULT 0', 'updated_by INT NOT NULL DEFAULT 0',
    'updated_at DATETIME NULL');
  SEASON_KEYS = 'PRIMARY KEY (id), KEY idx_seq (seq)';
  META_COLS: array[0..1] of AnsiString = ('name VARCHAR(40) NOT NULL', 'value BIGINT NOT NULL DEFAULT 0');
  META_KEYS = 'PRIMARY KEY (name)';
  JOB_COLS: array[0..3] of AnsiString = ('job VARCHAR(32) NOT NULL', 'day INT NOT NULL DEFAULT 0',
    'server_id INT NOT NULL DEFAULT 0', 'taken_at DATETIME NULL');
  JOB_KEYS = 'PRIMARY KEY (job)';
  { The last offline checkpoint accepted from each server and the answers needed to rebase
    its local account numbers. Row zero identifies a complete receipt, even for no answers. }
  REC_COLS: array[0..10] of AnsiString = (
    'server_id INT NOT NULL', 'row_no INT NOT NULL', 'checkpoint CHAR(32) NOT NULL',
    'kind INT NOT NULL', 'local_id INT NOT NULL', 'new_id INT NOT NULL',
    'record_key VARBINARY(255) NOT NULL', 'data MEDIUMBLOB NOT NULL', 'version BIGINT NOT NULL',
    'deleted TINYINT NOT NULL', 'merged_into INT NOT NULL');
  REC_KEYS = 'PRIMARY KEY (server_id,row_no)';
  { [Matrix]: the player-on-map records, by account and map name; a removed record is a row with
    deleted = 1 and no data, so the other servers learn of the removal }
  PM_COLS: array[0..11] of AnsiString = (
    'account_id INT NOT NULL', 'map_name VARCHAR(64) NOT NULL', 'kills INT NOT NULL DEFAULT 0',
    'deaths INT NOT NULL DEFAULT 0', 'playtime_sec BIGINT NOT NULL DEFAULT 0', 'last_played DATETIME NULL',
    'data MEDIUMBLOB NULL', 'version BIGINT NOT NULL DEFAULT 0', 'seq BIGINT NOT NULL DEFAULT 0',
    'deleted TINYINT NOT NULL DEFAULT 0', 'updated_by INT NOT NULL DEFAULT 0', 'updated_at DATETIME NULL');
  PM_KEYS = 'PRIMARY KEY (account_id, map_name), KEY idx_seq (seq)';

type
  TSyncItem = record
    Kind: Byte;
    Id: LongInt;            { account or season number }
    Key: AnsiString;        { map name }
    Snap, Base: AnsiString; { the record now, and as the database had it (a new one: as it began) }
    { what the push of before the last stop sent of it (HasLanded): its base when that push went in }
    Landed: AnsiString;
    HasLanded: Boolean;
    IsNew: Boolean;         { made here, the database does not know it yet }
    Steam, Name: AnsiString;
    Hwid: AnsiString;       { the key of an account without Steam: its computer (HwidKey) }
    Points, Kills, Deaths: LongInt;
    PlaySeconds: Int64;
    LastSeen: Double;
    MergedInto: LongInt;
  end;
  TSyncItems = array of TSyncItem;

  TSyncOut = record
    Kind: Byte;
    Id, NewId: LongInt;     { NewId: the number in the database when it is not Id; a player-on-map
                              record that did not go in (its account is gone there): -1 }
    Key: AnsiString;
    Data: AnsiString;
    Version: Int64;
    Deleted: Boolean;
    MergedInto: LongInt;
    Pushed: Boolean;        { the answer to an item of this server }
  end;
  TSyncOuts = array of TSyncOut;

  TSyncJob = record
    Job: AnsiString;
    Day: LongInt;
    Granted: LongInt;       { 1 this server, -1 another one }
  end;
  TSyncJobs = array of TSyncJob;

  TSyncResult = record
    Ok: Boolean;
    Error: AnsiString;
    Rows: TSyncOuts;
    Seq: Int64;
    IdFrom, IdTo: LongInt;
    Jobs: TSyncJobs;
    Joined, NotJoined: Boolean;  { the answer to CheckJoin: this server's join mark is there, or not }
    SeqBack: Boolean;            { the seq of the database is below the one this server read last }
    CommitUnsure: Boolean;       { the push failed after its COMMIT was sent: it may be in }
    UnsureSeq: Int64;            { its seq (CommitUnsure) }
    { the push of before the last stop (Submit's UnsureSeq) was looked up in this push (UnsureDone),
      and it had gone in (UnsureLanded) }
    UnsureDone, UnsureLanded: Boolean;
    { the player-on-map records: where their reading got to, and what the database answered when
      their part of the exchange failed (the rest of it went on) }
    PMSeq: Int64;
    PMError: AnsiString;
    BadRows: array of AnsiString;  { the rows that could not be read (RowName): nothing went in there }
  end;

  TSqlThread = class(TThread)
  private
    FLock: TRTLCriticalSection;
    FWake: PRTLEvent;
    FHost, FDatabase, FUser, FPassword, FServerKey: AnsiString;
    FPort, FServerId, FCodepage: LongInt;
    FConn: TMyConnection;
    FStop: Boolean;
    FHave, FDone: Boolean;
    FItems: TSyncItems;
    FJobs: TSyncJobs;
    FPullSeq: Int64;
    FPMPullSeq: Int64;      { the player-on-map records are read from their own place }
    FPullTop: Int64;        { the seq of the database the pull read up to }
    FNeedIds: Boolean;
    FCheckJoin: Boolean;
    FCheckpoint: AnsiString;
    FCommitSeq: Int64;      { the seq of a push whose COMMIT was sent and not answered yet }
    FUnsureSeq: Int64;      { a push of before the last stop that may be in (TSqlState.UnsureSeq) }
    FRes: TSyncResult;
    FOutCount: LongInt;
    FIdSession: Int64;      { the session that took the ServerID last (MyTakeLock) }
    procedure Connect;
    procedure Disconnect;
    procedure Add(const O: TSyncOut);
    procedure BadRow(Kind: Byte; Id: Int64; const Key: AnsiString = '');
    procedure Push;
    function ReadReceipt: Boolean;
    procedure WriteReceipt;
    procedure PushPlayerMaps(const SeqText, Sid, Stamp: AnsiString);
    procedure Pull;
    procedure PullPlayerMaps;
    procedure TakeIds;
    procedure ClaimJobs;
    function Landed(Seq, OldConnection: Int64; out Known: Boolean): Boolean;
  protected
    procedure Execute; override;
  public
    constructor Create(E: TZSEngine);
    destructor Destroy; override;
    procedure Submit(const Items: TSyncItems; const Jobs: TSyncJobs; PullSeq, PMPullSeq: Int64; NeedIds,
      CheckJoin: Boolean; const Checkpoint: AnsiString; UnsureSeq: Int64);
    function TakeResult(out R: TSyncResult): Boolean;
    procedure StopAndWait;
  end;

  TSnapObj = class
    Data: AnsiString;
    Base: AnsiString;
    Id: LongInt;
    MergedInto: LongInt;
  end;

  TSqlState = class
    Thread: TSqlThread;
    Engine: TZSEngine;
    Busy: Boolean;
    InFlight: TStringList;     { 'A<id>', 'M<name>', 'S', 'N<season>', 'D<id>', 'P<id>|<map>' (a player-on-map
                                 record), 'Q<id>|<map>' (its removal) -> TSnapObj }
    PullSeq: Int64;
    PMPullSeq: Int64;          { the seq the player-on-map records were read up to }
    PMWarned: AnsiString;      { the last failure of their part of the exchange that was reported }
    NeedFull: Boolean;         { read the whole database again on the next exchange }
    Online: Boolean;
    EverOnline: Boolean;
    Fresh: AnsiString;         { a new account as it begins: the base of an account the database does not know }
    LastCycleMs: Int64;
    LastOkMs: Int64;
    IdNext, IdEnd: LongInt;
    Jobs: TStringList;         { 'job|key' -> 0 asked, 1 granted, -1 refused }
    LastError: AnsiString;
    Cycles, Pushed, Pulled: Int64;
    PendingOnDisk: Boolean;    { zitrostats.shared holds changes }
    PendingAt: Int64;
    Joined: Boolean;           { the numbers in memory are the database's: it was read at the start, or
                                 the join mark of this server was found }
    Blocked: AnsiString;       { why nothing is exchanged until the next start, '' while it runs }
    ListStays: Boolean;        { Blocked, as another server has the ServerID: zitrostats.shared waits for the next start }
    BadTold: TStringList;      { the rows that could not be read, each reported once }
    Fails: LongInt;            { exchanges in a row that did not reach the database }
    SeqWarned, CfgWarned: Boolean;
    CfgKey: AnsiString;        { the [MySQL] settings the exchange runs with (SqlKey) }
    { a push whose COMMIT was not answered before the server stopped: its seq and what it sent of
      each record (key as InFlight -> TSnapObj, Data) - the next push looks up whether it went in and goes
      from what it sent when it did (zitrostats.shared.unsure beside the list of changes) }
    UnsureSeq: Int64;
    UnsureSent: TStringList;
    constructor Create(E: TZSEngine);
    destructor Destroy; override;
    function NextProfileId: LongInt;
  end;

{ ---------------- little helpers ---------------- }

function State(E: TZSEngine): TSqlState;
begin
  if (E <> nil) and (E.SqlState is TSqlState) then
    Result := TSqlState(E.SqlState)
  else
    Result := nil;
end;

function DecodeP(const Data: AnsiString; var P: TPlayerProfile): Boolean;
begin
  ClearProfile(P);
  Result := (Data = '') or DecodeProfile(Data, P);
end;

function DecodeM(const Data: AnsiString; var M: TMapProfile): Boolean;
begin
  ClearMap(M);
  Result := (Data = '') or DecodeMap(Data, M);
end;

function DecodeS(const Data: AnsiString; var S: TServerRecords): Boolean;
begin
  ClearServer(S);
  Result := (Data = '') or DecodeServer(Data, S);
end;

{ a player-on-map record; '' is an empty one (a new record, a removal, a removed row) }
function DecodePM(const Data: AnsiString; var R: TPlayerMapStats): Boolean;
begin
  ClearPlayerMap(R);
  Result := (Data = '') or DecodePlayerMap(Data, R);
end;

{ the name of a player-on-map record among the batch on its way (InFlight: 'P' + this, the removal
  'Q' + this) }
function PMKey(AccountId: LongInt; const MapName: AnsiString): AnsiString;
begin
  Result := IntToStr(AccountId) + '|' + MapName;
end;

{ An account without Steam is the account of a computer, as on one server: the key of its HWID,
  hashed, so the key column shows no HWID. '' for a Steam account. The whole record in the data
  column holds the login data (shared by every server): a website gets the statistics columns only. }
function HwidKey(const P: TPlayerProfile): AnsiString;
begin
  Result := '';
  if IsRealSteam(P.ActiveSteam) or (Trim(P.ActiveHWID) = '') then
    Exit;
  Result := MD5Print(MD5String(UpperCase(Trim(P.ActiveHWID))));
end;

function KeyValue(const Key: AnsiString): AnsiString;
begin
  if Key = '' then
    Result := 'NULL'
  else
    Result := MyStr(Key);
end;

{ a new account as it begins: its points and ratings are not something it won }
function FreshProfile(E: TZSEngine): AnsiString;
var
  P: TPlayerProfile;
begin
  ClearProfile(P);
  P.Points := E.Cfg.StartingPoints;
  E.DB.InitRatings(P);
  Result := EncodeProfile(P);
end;

procedure PrepareTables(C: TMyConnection); forward;
function MetaValue(C: TMyConnection; const Name: AnsiString; Lock: Boolean): Int64; forward;

{ Count account numbers of the database inside the caller's transaction, the first one returned:
  past the counter, and past every number a row has - a counter set back by hand must not hand
  out a number another account has, which the write would take over (ON DUPLICATE KEY UPDATE) }
function TakeAccountIds(C: TMyConnection; Count: LongInt): LongInt;
var
  R: TMyResult;
  First, Top: Int64;
begin
  First := MetaValue(C, 'next_account', True);
  if First < 0 then
    raise EMyError.CreateCode(0, 'the row next_account of zs_db_meta is missing');
  R := C.Query('SELECT MAX(id) FROM zs_db_accounts');
  try
    Top := R.Int(0, 0);
  finally
    R.Free;
  end;
  First := Max(Max(First, Top + 1), 1);
  if First + Count > High(LongInt) then
    raise EMyError.CreateCode(0, 'the account numbers of the shared database are used up');
  C.Exec('UPDATE zs_db_meta SET value = ' + MyInt(First + Count) + ' WHERE name = ''next_account''');
  Result := LongInt(First);
end;

{ The changes of a server are told apart by its ServerID: of two that run with one number each would take the other's
  for its own. The running one holds this lock as long as its session lives (another one than mysql-primary, whose
  tables are others). }
function IdLock(ServerId: LongInt): AnsiString;
begin
  Result := 'CONCAT(''zsdb:'',LEFT(SHA2(DATABASE(),256),32),'':' + IntToStr(ServerId) + ''')';
end;

function IdHeld(ServerId: LongInt; Owner: Int64): AnsiString;
begin
  Result := Format('another running server uses ServerID %d (session %d of the database)', [ServerId, Owner]);
end;

{ a row as the messages name it }
function RowName(Kind: Byte; Id: Int64; const Key: AnsiString): AnsiString;
begin
  case Kind of
    SK_ACCOUNT: Result := Format('account #%d (zs_db_accounts)', [Id]);
    SK_MAP: Result := 'map ' + Key + ' (zs_db_maps)';
    SK_SEASON: Result := Format('season %d (zs_db_seasons)', [Id]);
    SK_PLAYERMAP: Result := Format('account #%d on %s (zs_db_player_maps)', [Id, Key]);
    else Result := 'the server record (zs_db_server)';
  end;
end;

{ a row that cannot be read stops the join of a server: written over, nothing of it could be saved any more }
function UnreadableRow(Kind: Byte; Id: Int64; const Key: AnsiString = ''): Exception;
begin
  Result := Exception.Create(RowName(Kind, Id, Key) + ' cannot be read: repair or remove that row');
end;

{ the steam column of an account: NULL without Steam, and for a value longer than the column,
  which is no SteamID and would make the whole exchange fail (strict mode) }
function SteamValue(const Steam: AnsiString): AnsiString;
begin
  if IsRealSteam(Steam) and (Length(Steam) <= 40) then
    Result := MyStr(Steam)
  else
    Result := 'NULL';
end;

{ the settings the exchange takes at the start (the password only as a fingerprint): a reload of
  settings.ini cannot move it to others }
function SqlKey(E: TZSEngine): AnsiString;
begin
  Result := Format('%d|%s|%d|%s|%s|%s|%s|%d|%d', [E.Cfg.MySQLEngine, E.Cfg.MySQLHost, E.Cfg.MySQLPort, E.Cfg.MySQLDatabase,
    E.Cfg.MySQLUser, MD5Print(MD5String(E.Cfg.MySQLPassword)), E.Cfg.MySQLServerPublicKey, E.Cfg.MySQLServerID,
    E.Cfg.SourceCodepage]);
end;

{$I zs_sqldb_thread.inc}
{$I zs_sqldb_apply.inc}
{$I zs_sqldb_pending.inc}

{ nothing is exchanged any more until the server starts again: the numbers in memory are not the
  database's. Why is short (the status shows it), Text says it all once on the console. }
procedure Block(E: TZSEngine; St: TSqlState; const Why, Text: AnsiString);
begin
  if St.Blocked <> '' then
    Exit;
  St.Blocked := Why;
  St.Online := False;
  St.InFlight.Clear;
  { nothing is marked for an exchange that does not come }
  E.DB.SyncOn := False;
  E.WriteServer('[ZitroStats] shared database: ' + Text);
  WritePending(E, St);
end;

procedure ApplyResult(E: TZSEngine; St: TSqlState; const R: TSyncResult);
var
  i, k, AgainCount: LongInt;
  Again: TIntArray;
  Answered: TStringList;
begin
  if R.Joined then
    St.Joined := True;
  if R.NotJoined then
  begin
    Block(E, St, 'this server has not joined it yet', 'this server has not joined the database yet (it started ' +
      'without it), so nothing is exchanged until it is started again while the database answers - that start ' +
      'joins it with everything its files hold');
    Exit;
  end;
  if R.SeqBack and not St.SeqWarned then
  begin
    St.SeqWarned := True;
    E.WriteServer('[ZitroStats] shared database: its change counter (zs_db_meta seq) went back - a database restored ' +
      'from a backup? The exchange goes on from where it stands now; restart this server to read the database again');
  end;
  if not R.Ok then
  begin
    if St.Online or (St.LastError <> R.Error) then
      E.WriteServer('[ZitroStats] shared database: ' + R.Error + ' - the changes wait and go in once it answers');
    St.Online := False;
    St.LastError := R.Error;
    Inc(St.Fails);
    Requeue(E, St);
    St.InFlight.Clear;
    St.NeedFull := True;
    { what waits is kept beside the files every half a minute, so a server that stops before the
      database answers again still sends it after its next start }
    if MonoMs - St.PendingAt > 30000 then
      WritePending(E, St);
    Exit;
  end;
  St.Fails := 0;
  if not St.Online then
    E.WriteServer('[ZitroStats] shared database: connected, the exchange runs');
  St.Online := True;
  St.EverOnline := True;
  St.LastOkMs := MonoMs;
  if R.Error <> '' then
    St.LastError := R.Error
  else
    St.LastError := '';
  Inc(St.Cycles);
  for i := 0 to High(R.BadRows) do
    if St.BadTold.IndexOf(R.BadRows[i]) < 0 then
    begin
      St.BadTold.Add(R.BadRows[i]);
      E.WriteServer('[ZitroStats] shared database: WARNING: ' + R.BadRows[i] + ' cannot be read, so what this server ' +
        'has for it does not go in. Repair or remove that row');
    end;
  if R.IdTo > R.IdFrom then
  begin
    St.IdNext := R.IdFrom;
    St.IdEnd := R.IdTo;
  end;
  Again := nil;
  AgainCount := 0;
  Answered := TStringList.Create;
  try
    Answered.Sorted := True;
    Answered.Duplicates := dupIgnore;
    Answered.CaseSensitive := True;
    E.DB.BeginRemote;
    { accounts another server removed by the thousand: the rival entries naming them go once }
    E.DB.PM.HoldRivalRemovals;
    try
      for i := 0 to High(R.Rows) do
      begin
        if R.Rows[i].Pushed then
          Inc(St.Pushed)
        else
          Inc(St.Pulled);
        case R.Rows[i].Kind of
          SK_ACCOUNT: ApplyAccount(E, St, R.Rows[i], Again, AgainCount);
          SK_MAP: ApplyMap(E, St, R.Rows[i]);
          SK_SERVER: ApplyServer(E, St, R.Rows[i]);
          SK_SEASON: ApplySeason(E, R.Rows[i]);
          SK_PLAYERMAP:
            begin
              if R.Rows[i].Pushed and (R.Rows[i].MergedInto = 1) then
                Answered.Add('Q' + PMKey(R.Rows[i].Id, R.Rows[i].Key))
              else if R.Rows[i].Pushed then
                Answered.Add('P' + PMKey(R.Rows[i].Id, R.Rows[i].Key));
              { a record that cannot be applied stays as it is here: the accounts, maps and the rest of
                the exchange go on }
              try
                ApplyPlayerMap(E, St, R.Rows[i]);
              except
                on Ex: Exception do
                  E.WriteServer('[ZitroStats] shared database: a player-on-map record of #' +
                    IntToStr(R.Rows[i].Id) + ' was not applied (' + Ex.Message + ')');
              end;
            end;
        end;
      end;
    finally
      try
        E.DB.PM.ReleaseRivalRemovals(True);
      finally
        E.DB.EndRemote;
      end;
    end;
    for i := 0 to AgainCount - 1 do
      E.DB.SyncMark(Again[i]);
    { the player-on-map part of the push was taken back: its records go again next time }
    if R.PMError <> '' then
    begin
      RequeuePlayerMaps(E, St, Answered);
      if R.PMError <> St.PMWarned then
        E.WriteServer('[ZitroStats] shared database: the player-on-map records wait for the next exchange (' +
          R.PMError + ')');
    end;
    St.PMWarned := R.PMError;
  finally
    Answered.Free;
  end;
  { a seq that went back is taken as it is, or nothing would be read until it passes the old one.
    High(Int64) asked for nothing (PushPending): an answer of it that comes late, after the start
    gave up waiting for it, must not stop the reading for good }
  if (R.Seq <> High(Int64)) and (R.SeqBack or (R.Seq > St.PullSeq)) then
    St.PullSeq := R.Seq;
  { High(Int64) asked for nothing (PushPending) - also when that answer comes late }
  if (R.PMSeq <> High(Int64)) and (R.SeqBack or (R.PMSeq > St.PMPullSeq)) then
    St.PMPullSeq := R.PMSeq;
  for i := 0 to High(R.Jobs) do
  begin
    k := St.Jobs.IndexOf(R.Jobs[i].Job + '|' + IntToStr(R.Jobs[i].Day));
    if k >= 0 then
      St.Jobs.Objects[k] := TObject(PtrInt(R.Jobs[i].Granted));
  end;
  { the push of before the last stop was looked up in this one (it went in with it) }
  if R.UnsureDone and (St.UnsureSeq > 0) then
    SettleUnsure(E, St, R.UnsureLanded);
  St.InFlight.Clear;
  { what waited beside the files is in: the file says so }
  if St.PendingOnDisk then
    WritePending(E, St);
end;

{ what is marked goes to the thread. A long list (after hours without the database) goes in
  PUSH_CHUNK accounts at a time: one exchange holds the turn of every server only that long, and
  the rest stays marked for the next one. All sends everything at once (PushPending: the database
  is read right after it). }
procedure SubmitBatch(E: TZSEngine; St: TSqlState; All: Boolean = False; const Checkpoint: AnsiString = '');
var
  PIdx, MIdx, SIdx, PMIdx: TIntArray;
  Del: TSyncDeletedArray;
  PMGone: TPMGoneArray;
  Srv: Boolean;
  Items: TSyncItems;
  Jobs: TSyncJobs;
  n, k, j, m, AIdx: LongInt;
  P: PPlayerProfile;
  PR: PPlayerMapStats;
  Snap: TSnapObj;
  Key, Receipt: AnsiString;
  Hash: TMD5Context;
  Digest: TMD5Digest;

  procedure HashString(const S: AnsiString);
  var
    L: LongInt;
  begin
    L := Length(S);
    MD5Update(Hash, L, SizeOf(L));
    if L > 0 then MD5Update(Hash, PAnsiChar(S)^, L);
  end;

begin
  E.DB.TakeSyncWork(PIdx, MIdx, Srv, SIdx, Del);
  E.DB.PM.TakeSyncWork(PMIdx, PMGone);
  SetLength(Items, Length(PIdx) + Length(MIdx) + Length(SIdx) + Length(Del) + Length(PMIdx) + Length(PMGone) + 1);
  n := 0;
  St.InFlight.Clear;
  for k := 0 to High(PIdx) do
  begin
    if not E.DB.Valid(PIdx[k]) then
      Continue;
    P := E.DB.Profiles[PIdx[k]];
    P^.SyncDirty := False;
    if not All and (n >= PUSH_CHUNK) then
    begin
      E.DB.SyncMark(PIdx[k]);
      Continue;
    end;
    if St.InFlight.IndexOf('A' + IntToStr(P^.ID)) >= 0 then
      Continue;
    Items[n].Kind := SK_ACCOUNT;
    Items[n].Id := P^.ID;
    Items[n].Snap := EncodeProfile(P^);
    Items[n].IsNew := P^.SyncBase = '';
    if Items[n].IsNew then
      Items[n].Base := St.Fresh
    else
      Items[n].Base := P^.SyncBase;
    if IsRealSteam(P^.ActiveSteam) then
      Items[n].Steam := P^.ActiveSteam
    else
      Items[n].Steam := '';
    Items[n].Name := P^.ActiveName;
    Items[n].Hwid := HwidKey(P^);
    Snap := TSnapObj.Create;
    Snap.Data := Items[n].Snap;
    Snap.Id := P^.ID;
    St.InFlight.AddObject('A' + IntToStr(P^.ID), Snap);
    Inc(n);
  end;
  for k := 0 to High(MIdx) do
  begin
    if (MIdx[k] < 0) or (MIdx[k] >= E.DB.MapCount) then
      Continue;
    E.DB.Maps[MIdx[k]].SyncDirty := False;
    if St.InFlight.IndexOf('M' + E.DB.Maps[MIdx[k]].MapName) >= 0 then
      Continue;
    Items[n].Kind := SK_MAP;
    Items[n].Key := E.DB.Maps[MIdx[k]].MapName;
    Items[n].Snap := EncodeMap(E.DB.Maps[MIdx[k]]);
    Items[n].Base := E.DB.Maps[MIdx[k]].SyncBase;
    Snap := TSnapObj.Create;
    Snap.Data := Items[n].Snap;
    St.InFlight.AddObject('M' + Items[n].Key, Snap);
    Inc(n);
  end;
  if Srv then
  begin
    Items[n].Kind := SK_SERVER;
    Items[n].Snap := EncodeServer(E.DB.Server);
    Items[n].Base := E.DB.Server.SyncBase;
    Snap := TSnapObj.Create;
    Snap.Data := Items[n].Snap;
    St.InFlight.AddObject('S', Snap);
    Inc(n);
  end;
  for k := 0 to High(SIdx) do
  begin
    if (SIdx[k] < 0) or (SIdx[k] > High(E.DB.Seasons)) then
      Continue;
    Items[n].Kind := SK_SEASON;
    Items[n].Id := E.DB.Seasons[SIdx[k]].Id;
    Items[n].Snap := EncodeSeason(E.DB.Seasons[SIdx[k]]);
    Snap := TSnapObj.Create;
    St.InFlight.AddObject('N' + IntToStr(Items[n].Id), Snap);
    Inc(n);
  end;
  for k := 0 to High(Del) do
  begin
    Items[n].Kind := SK_DELETE;
    Items[n].Id := Del[k].Id;
    Items[n].MergedInto := Del[k].MergedInto;
    Snap := TSnapObj.Create;
    Snap.Id := Del[k].Id;
    Snap.MergedInto := Del[k].MergedInto;
    St.InFlight.AddObject('D' + IntToStr(Del[k].Id), Snap);
    Inc(n);
  end;
  { the player-on-map records ([Matrix]): the removals first, then the records - a record of an
    account the database has no number for yet waits until the account went in, and PM_PUSH_CHUNK
    records go at a time }
  for k := 0 to High(PMGone) do
  begin
    Key := PMKey(PMGone[k].AccountId, PMGone[k].MapName);
    if St.InFlight.IndexOf('Q' + Key) >= 0 then
      Continue;
    Items[n].Kind := SK_PLAYERMAP;
    Items[n].Id := PMGone[k].AccountId;
    Items[n].Key := PMGone[k].MapName;
    Items[n].Snap := '';
    Items[n].Base := PMGone[k].Base;
    Snap := TSnapObj.Create;
    Snap.Id := PMGone[k].AccountId;
    Snap.Base := PMGone[k].Base;
    St.InFlight.AddObject('Q' + Key, Snap);
    Inc(n);
  end;
  m := 0;
  for k := 0 to High(PMIdx) do
  begin
    PR := E.DB.PM.Items[PMIdx[k]];
    if (PR = nil) or not PR^.SyncDirty then
      Continue;
    PR^.SyncDirty := False;
    AIdx := E.DB.IndexOfId(PR^.AccountId);
    if not E.DB.Valid(AIdx) then
      Continue;
    Key := PMKey(PR^.AccountId, PR^.MapName);
    if (E.DB.Profiles[AIdx]^.SyncBase = '') or (not All and (m >= PM_PUSH_CHUNK)) or
       (St.InFlight.IndexOf('P' + Key) >= 0) then
    begin
      E.DB.PM.SyncMark(PMIdx[k]);
      Continue;
    end;
    Items[n].Kind := SK_PLAYERMAP;
    Items[n].Id := PR^.AccountId;
    Items[n].Key := PR^.MapName;
    Items[n].Snap := EncodePlayerMap(PR^);
    Items[n].Base := PR^.SyncBase;
    Items[n].IsNew := PR^.SyncBase = '';
    Snap := TSnapObj.Create;
    Snap.Data := Items[n].Snap;
    Snap.Base := PR^.SyncBase;
    Snap.Id := PR^.AccountId;
    St.InFlight.AddObject('P' + Key, Snap);
    Inc(n);
    Inc(m);
  end;
  SetLength(Items, n);
  { the records the push of before the last stop carried, with what it sent of them: the thread looks up whether
    that push went in and goes from that when it did (a removal that is in is not done again: PushPlayerMaps) }
  if St.UnsureSeq > 0 then
    for k := 0 to n - 1 do
    begin
      case Items[k].Kind of
        SK_ACCOUNT: Key := 'A' + IntToStr(Items[k].Id);
        SK_MAP: Key := 'M' + Items[k].Key;
        SK_SERVER: Key := 'S';
        SK_PLAYERMAP:
          if Items[k].Snap <> '' then
            Key := 'P' + PMKey(Items[k].Id, Items[k].Key)
          else
            Key := '';
        else Key := '';
      end;
      j := -1;
      if Key <> '' then
        j := St.UnsureSent.IndexOf(Key);
      if j >= 0 then
      begin
        Items[k].Landed := TSnapObj(St.UnsureSent.Objects[j]).Data;
        Items[k].HasLanded := True;
      end;
    end;
  Jobs := nil;
  for k := 0 to St.Jobs.Count - 1 do
    if PtrInt(St.Jobs.Objects[k]) = 0 then
    begin
      j := Length(Jobs);
      SetLength(Jobs, j + 1);
      Jobs[j].Job := Copy(St.Jobs[k], 1, Pos('|', St.Jobs[k]) - 1);
      Jobs[j].Day := StrToIntDef(Copy(St.Jobs[k], Pos('|', St.Jobs[k]) + 1, MaxInt), 0);
      Jobs[j].Granted := 0;
    end;
  Receipt := '';
  if Checkpoint <> '' then
  begin
    { The side file names the bases; the snapshot and journals supply the current values. }
    MD5Init(Hash);
    HashString(Checkpoint);
    for k := 0 to High(Items) do
    begin
      MD5Update(Hash, Items[k].Kind, SizeOf(Items[k].Kind));
      MD5Update(Hash, Items[k].Id, SizeOf(Items[k].Id));
      MD5Update(Hash, Items[k].MergedInto, SizeOf(Items[k].MergedInto));
      HashString(Items[k].Key);
      HashString(Items[k].Base);
      HashString(Items[k].Snap);
    end;
    MD5Final(Hash, Digest);
    Receipt := MD5Print(Digest);
  end;
  if St.NeedFull then
  begin
    St.Thread.Submit(Items, Jobs, 0, 0, St.IdEnd - St.IdNext < ID_LOW, not St.Joined, Receipt, St.UnsureSeq);
    St.NeedFull := False;
  end
  else
    St.Thread.Submit(Items, Jobs, St.PullSeq, St.PMPullSeq, St.IdEnd - St.IdNext < ID_LOW, not St.Joined, Receipt,
      St.UnsureSeq);
  St.Busy := True;
end;

{$I zs_sqldb_join.inc}

function SqlStart(E: TZSEngine): Boolean;
var
  St: TSqlState;
  C: TMyConnection;
  S: TStoreState;
  Seq: Int64;
  Note, JoinNote, Why: AnsiString;
  k: LongInt;
  Pend: TPending;
  HavePend, JoinTried, JoinOk, Told: Boolean;
  CarryKeys: TPMKeyArray;
  CarryGone: TPMGoneArray;
  Since, Held, Owner: Int64;
begin
  Result := False;
  JoinTried := False;
  JoinOk := False;
  St := TSqlState.Create(E);
  E.SqlState := St;
  St.CfgKey := SqlKey(E);
  HavePend := ReadPending(E, Pend);
  { a list of the changes collected without the database that is there but cannot be read (held open
    by another program, damaged, of another server or database) is never taken for "no list" - the start
    would replace the state and the list would be written over or removed with what it holds. A second
    for a lock to go, then the file is moved aside and kept (KeepUnreadablePending). }
  if not HavePend and FileExists(PendingPath(E)) then
  begin
    for k := 1 to 10 do
    begin
      Sleep(100);
      HavePend := ReadPending(E, Pend);
      if HavePend or not FileExists(PendingPath(E)) then
        Break;
    end;
    if not HavePend and FileExists(PendingPath(E)) then
      KeepUnreadablePending(E);
  end;
  { the push cut at the last stop (KeepUnsure) - only with the list of changes that holds its records }
  if HavePend then
    ReadUnsure(E, St)
  else if FileExists(UnsurePath(E)) then
    SysUtils.DeleteFile(UnsurePath(E));
  St.PendingOnDisk := HavePend;
  C := TMyConnection.Create;
  try
    C.Host := E.Cfg.MySQLHost;
    C.Port := E.Cfg.MySQLPort;
    C.Database := E.Cfg.MySQLDatabase;
    C.User := E.Cfg.MySQLUser;
    C.Password := E.Cfg.MySQLPassword;
    C.ServerPublicKey := E.Cfg.MySQLServerPublicKey;
    try
      C.Connect;
      Since := MonoMs;
      Held := 0;
      Told := False;
      while not MyTakeLock(C, IdLock(E.Cfg.MySQLServerID), Held, Owner) do
      begin
        St.ListStays := MonoMs - Since >= SqlIdWaitMs;
        if St.ListStays then
          raise Exception.Create(IdHeld(E.Cfg.MySQLServerID, Owner));
        if not Told then
          E.WriteServer('[ZitroStats] shared database: ' + IdHeld(E.Cfg.MySQLServerID, Owner) + '. ZitroStats waits ' +
            'for it: the number of a server that vanished is free after two minutes');
        Told := True;
        if not E.LoadPause then
          Exit;
      end;
      PrepareTables(C);
      FreeAndNil(JoinIdMap);
      JoinOk := JoinDatabase(E, C, JoinNote, JoinTried);
      if not JoinOk then
        raise Exception.Create(JoinNote);
      { a server that was in the database before: the numbers of its files are the database's }
      St.Joined := not JoinTried;
      { a server that has just joined brought everything along; one that was here before sends what
        it collected while the database could not be reached }
      if JoinNote <> '' then
      begin
        HavePend := False;
        { a server that has just joined brought everything along: no push of before can count twice }
        St.UnsureSeq := 0;
        St.UnsureSent.Clear;
        if FileExists(UnsurePath(E)) then
          SysUtils.DeleteFile(UnsurePath(E));
      end
      else if HavePend then
      begin
        { the thread of the exchange takes the ServerID on its own connection }
        C.Exec('DO RELEASE_LOCK(' + IdLock(E.Cfg.MySQLServerID) + ')');
        if not PushPending(E, St, Pend, Why) then
          raise Exception.Create(Why);
        HavePend := False;
        E.WriteServer(Format('[ZitroStats] shared database: %d accounts collected without it went in',
          [Length(Pend.Accounts)]));
      end;
      if not LoadDatabase(E, C, S, Seq, Note) then
        raise Exception.Create(Note);
      { a block of account numbers for this server }
      C.Exec('START TRANSACTION');
      St.IdNext := TakeAccountIds(C, ID_BLOCK);
      C.Exec('COMMIT');
      St.IdEnd := St.IdNext + ID_BLOCK;
      CarryPlayerMaps(E, S, CarryKeys, CarryGone);
      { the climb times and runs are this server's own - the shared database holds none - so they
        stay through the change of the state, with the numbers the first join gave the accounts }
      E.DB.Climb.CopyToState(S);
      if JoinIdMap <> nil then
        RemapClimbIds(S, JoinIdMap);
      FreeAndNil(JoinIdMap);
      E.DB.TakeState(S);
      MarkCarried(E, CarryKeys, CarryGone);
      St.Joined := True;
      St.PullSeq := Seq;
      St.PMPullSeq := Seq;
      if St.PendingOnDisk or FileExists(PendingPath(E)) then
        WritePending(E, St);
      St.Online := True;
      St.EverOnline := True;
      St.LastOkMs := MonoMs;
      if JoinNote <> '' then
        E.WriteServer('[ZitroStats] shared database: ' + JoinNote);
      E.WriteServer(Format('[ZitroStats] shared database %s:%d/%s (%s): %s read, the exchange runs every %d s',
        [E.Cfg.MySQLHost, E.Cfg.MySQLPort, E.Cfg.MySQLDatabase, C.ServerVersion, Note, E.Cfg.MySQLSyncSeconds]));
      Result := True;
    except
      on Ex: Exception do
      begin
        St.LastError := Ex.Message;
        St.Online := False;
        if St.ListStays then
          Block(E, St, 'another running server uses this ServerID', Ex.Message + ', so nothing is exchanged until this ' +
            'server is started again. Give every server a ServerID of its own in [MySQL]: with a new one this server ' +
            'joins the database with everything its files hold')
        else if JoinTried and JoinOk then
          { the join went in, the rest of the start did not: the files still hold the numbers of
            before the join }
          Block(E, St, 'joined, but reading it failed', 'this server joined the database, but reading it back ' +
            'failed (' + Ex.Message + '), so nothing is exchanged until it is started again while the database ' +
            'answers - what it collects until then does not reach the database')
        else if JoinTried then
          { this server was not in the database: its files have no numbers of the database }
          Block(E, St, 'joining it failed', 'joining the database failed (' + Ex.Message + '), so nothing is ' +
            'exchanged until the server is started again while the database answers - that start joins it with ' +
            'everything its files hold')
        else
        begin
          E.WriteServer('[ZitroStats] shared database: ' + Ex.Message + ' - started from the files, the exchange starts ' +
            'once the database answers');
          { what the files hold counts as known to the database: only what changes from now on goes in
            (by the numbers of the files - the first exchange makes sure this server joined before) }
          for k := 0 to E.DB.ProfileCount - 1 do
            if E.DB.Valid(k) then
              E.DB.Profiles[k]^.SyncBase := EncodeProfile(E.DB.Profiles[k]^);
          for k := 0 to E.DB.MapCount - 1 do
            E.DB.Maps[k].SyncBase := EncodeMap(E.DB.Maps[k]);
          E.DB.Server.SyncBase := EncodeServer(E.DB.Server);
          E.DB.PM.SetBasesFromRecords;
          { but what waited beside the files still has to go in, from the state before it }
          if HavePend then
          begin
            StartExchange(E, St);
            ApplyPending(E, Pend);
          end;
        end;
      end;
    end;
  finally
    try
      C.Close;
    except
    end;
    WipeString(C.Password);
    C.Free;
  end;
  StartExchange(E, St);
end;

procedure SqlTick(E: TZSEngine; NowMs: Int64);
var
  St: TSqlState;
  R: TSyncResult;
  Wait: Int64;
begin
  St := State(E);
  if (St = nil) or (St.Thread = nil) or (St.Blocked <> '') then
    Exit;
  if St.Busy then
  begin
    if not St.Thread.TakeResult(R) then
      Exit;
    St.Busy := False;
    ApplyResult(E, St, R);
    if St.Blocked <> '' then
      Exit;
  end;
  { while the database does not answer the pause doubles after every failed exchange, up to half a
    minute: every exchange encodes every record that waits for it }
  Wait := Int64(Max(1, E.Cfg.MySQLSyncSeconds)) * 1000;
  if St.Fails > 0 then
    Wait := Max(Wait, Min(Int64(30000), Wait shl Min(St.Fails, 5)));
  if NowMs - St.LastCycleMs < Wait then
    Exit;
  St.LastCycleMs := NowMs;
  { a reload of settings.ini does not move the running exchange to other settings }
  if not St.CfgWarned and (SqlKey(E) <> St.CfgKey) then
  begin
    St.CfgWarned := True;
    E.WriteServer('[ZitroStats] shared database: the [MySQL] settings changed - they are used from the next start ' +
      'of the server on');
  end;
  SubmitBatch(E, St);
end;

{ the push cut at the stop may have gone in (its COMMIT was not answered): its seq and what it sent go
  beside the list of changes, and its records wait in the list with the bases they had (SubmitBatch, Push) }
procedure KeepUnsure(E: TZSEngine; St: TSqlState; Seq: Int64);
var
  k: LongInt;
  Key: AnsiString;
  Snap: TSnapObj;
begin
  if Seq <= 0 then
  begin
    Requeue(E, St);
    Exit;
  end;
  if St.UnsureSeq > 0 then
    E.WriteServer('[ZitroStats] shared database: an earlier push that was not answered was not looked up yet - ' +
      'the last one takes its place');
  St.UnsureSent.Clear;
  for k := 0 to St.InFlight.Count - 1 do
  begin
    Key := St.InFlight[k];
    if (Key = '') or not (Key[1] in ['A', 'M', 'S', 'P']) then
      Continue;
    Snap := TSnapObj.Create;
    Snap.Data := TSnapObj(St.InFlight.Objects[k]).Data;
    St.UnsureSent.AddObject(Key, Snap);
  end;
  St.UnsureSeq := Seq;
  WriteUnsure(E, St);
  Requeue(E, St);
  E.WriteServer('[ZitroStats] shared database: the last push was cut before the database answered whether it went ' +
    'in - its changes wait, and the next start looks it up so nothing counts twice');
end;

procedure SqlShutdown(E: TZSEngine);
var
  St: TSqlState;
  R: TSyncResult;
  T0: Int64;
  Got: Boolean;
begin
  St := State(E);
  if St = nil then
    Exit;
  if St.Thread <> nil then
  begin
    { the answer of a running exchange, then what is left (PUSH_CHUNK accounts at most, the rest
      waits beside the files), a few seconds at most each }
    T0 := MonoMs;
    while St.Busy and (MonoMs - T0 < 5000) do
      if St.Thread.TakeResult(R) then
      begin
        St.Busy := False;
        ApplyResult(E, St, R);
      end
      else
        SysUtils.Sleep(20);
    if not St.Busy and St.Online then
    begin
      SubmitBatch(E, St);
      T0 := MonoMs;
      while St.Busy and (MonoMs - T0 < 5000) do
        if St.Thread.TakeResult(R) then
        begin
          St.Busy := False;
          ApplyResult(E, St, R);
        end
        else
          SysUtils.Sleep(20);
    end;
  end;
  { what could not go in waits beside the files for the next start. A batch still on its way is
    cut, and then it is known whether it went in (applied), did not (kept), or may have - its
    COMMIT was sent and not answered. That one is kept too, with its seq and what it sent: the next push
    looks up whether it went in and goes from what it sent when it did, so nothing counts twice. }
  if St.Thread <> nil then
  begin
    if St.Busy then
    begin
      { waited for once and freed here: a second wait for the same thread (TSqlState.Destroy) is
        not allowed on Linux }
      St.Thread.StopAndWait;
      Got := St.Thread.TakeResult(R);
      FreeAndNil(St.Thread);
      St.Busy := False;
      if not Got then
        { the thread stopped before it began the batch: nothing of it was sent }
        Requeue(E, St)
      else if R.Ok or not R.CommitUnsure then
        ApplyResult(E, St, R)
      else
        KeepUnsure(E, St, R.UnsureSeq);
      St.InFlight.Clear;
    end;
    WritePending(E, St);
  end;
  E.DB.SyncOn := False;
  E.DB.NextProfileIdHook := nil;
  E.SqlState := nil;
  St.Free;
end;

function SqlJob(E: TZSEngine; const Name: AnsiString; Key: LongInt): Boolean;
var
  St: TSqlState;
  k: LongInt;
  Id: AnsiString;
begin
  St := State(E);
  if St = nil then
    Exit(True);
  Id := Name + '|' + IntToStr(Key);
  k := St.Jobs.IndexOf(Id);
  if k < 0 then
  begin
    St.Jobs.AddObject(Id, TObject(PtrInt(0)));
    Exit(False);
  end;
  Result := PtrInt(St.Jobs.Objects[k]) = 1;
  if Result then
    St.Jobs.Delete(k);
end;

function SqlStatusText(E: TZSEngine): AnsiString;
var
  St: TSqlState;
begin
  St := State(E);
  if St = nil then
    Exit('');
  if St.Blocked <> '' then
    Result := 'shared database: off until the next start - ' + St.Blocked
  else if St.Online then
    Result := Format('shared database: connected, %d exchanges, %d changes written, %d read, last %d s ago',
      [St.Cycles, St.Pushed, St.Pulled, (MonoMs - St.LastOkMs) div 1000])
  else if St.EverOnline then
    Result := 'shared database: not answering (' + St.LastError + '), the changes wait'
  else
    Result := 'shared database: not reached yet (' + St.LastError + '), working from the files';
end;

end.
