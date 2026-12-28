unit zs_primary;

{ Server-scoped authoritative game records. A flushed batch is durable on disk
  before the publisher sees it. The state changes and their receipt commit together. }
{$mode objfpc}{$H+}

interface

uses Classes, SysUtils, zs_store, zs_config, mysqlwire;

type
  TPrimaryStore = class(TThread)
  private
    Conn: TMyConnection;
    Sid, Root, Epoch, CursorFile: AnsiString;
    LastQueued, LastSent, LastPublished: Int64;
    QueueWriteUncertain: Boolean;
    Wake: PRTLEvent;
    StatusLock: TRTLCriticalSection;
    ErrorText: AnsiString;
    Started: Boolean;
    procedure Connect;
    procedure EnsureTables;
    procedure WriteObject(Kind: Byte; const Data: AnsiString; NewOnly: Boolean = False);
    procedure ImportLocal(const Dir: AnsiString; const Cfg: TZSConfig);
    function QueuePath(N: Int64): AnsiString;
    procedure Publish(N: Int64; const Data: AnsiString);
    procedure Drain;
    procedure NoteError(const Msg: AnsiString);
  protected
    procedure Execute; override;
  public
    constructor Create(const Dir: AnsiString; const Cfg: TZSConfig);
    destructor Destroy; override;
    { Stop^: the engine is stopping - the start ends with an exception instead of going on; the batches not sent
      yet stay for the next one }
    procedure Open(var St: TStoreState; const Dir: AnsiString; const Cfg: TZSConfig; Stop: PBoolean = nil);
    procedure Queue(const Data: AnsiString);
    function Status: AnsiString;
    property StoreEpoch:AnsiString read Epoch;
  end;

{ 7.5.0: the batch that replaces the whole state of this server in zs_game_records with St (a restored
  backup): REC_REPLACE_ALL, then every record as ImportLocal writes them. A record WriteObject would
  refuse makes the whole batch refused (Why), before anything is queued. }
function PrimaryRestoreBatch(const St: TStoreState; out Batch, Why: AnsiString): Boolean;

implementation

uses zs_util, zs_types, zs_fields, zs_climbrec, zs_fileio{$ifdef unix}, BaseUnix{$endif};

function BinarySQL(const Data: AnsiString): AnsiString;
begin
  Result:='X'''+BytesToHex(Data)+'''';
end;

constructor TPrimaryStore.Create(const Dir: AnsiString; const Cfg: TZSConfig);
begin
  inherited Create(True);
  FreeOnTerminate:=False;
  InitCriticalSection(StatusLock);
  Wake:=RTLEventCreate;
  Sid:=IntToStr(Cfg.MySQLServerID);
  Root:=IncludeTrailingPathDelimiter(Dir)+'sql-queue-'+Sid;
  CursorFile:=IncludeTrailingPathDelimiter(Root)+'origin';
  Conn:=TMyConnection.Create;
  Conn.Host:=Cfg.MySQLHost; Conn.Port:=Cfg.MySQLPort;
  Conn.User:=Cfg.MySQLUser; Conn.Password:=Cfg.MySQLPassword; Conn.Database:=Cfg.MySQLDatabase;
  Conn.ServerPublicKey:=Cfg.MySQLServerPublicKey;
  Conn.ConnectTimeoutMs:=2500; Conn.IOTimeoutMs:=5000;
end;

destructor TPrimaryStore.Destroy;
begin
  Terminate;
  if Wake<>nil then RTLEventSetEvent(Wake);
  if Started then begin Conn.Abort; WaitFor; end;
  Conn.Free;
  if Wake<>nil then RTLEventDestroy(Wake);
  DoneCriticalSection(StatusLock);
  inherited Destroy;
end;

{ The connection holds the ServerID lock for as long as it lives. A connection this process lost
  without a goodbye (a cut network, an answer that never came) can leave the database holding the
  old session - and the lock - until it notices: that session is ended here (KILL) and the lock taken
  over, a lock of another process is never touched. }
procedure TPrimaryStore.Connect;
var R:TMyResult; Old,Owner:Int64; Name:AnsiString; Got:Boolean;
begin
  if Conn.Usable then Exit;
  Old:=Conn.ConnectionId;
  Conn.Close; Conn.Connect;
  try
    Name:='CONCAT(''zs:'',LEFT(SHA2(DATABASE(),256),32),'':'','+Sid+')';
    R:=Conn.Query('SELECT GET_LOCK('+Name+',0)');
    try Got:=R.Int(0,0)=1; finally R.Free; end;
    Owner:=0;
    if not Got then begin
      R:=Conn.Query('SELECT IS_USED_LOCK('+Name+')');
      try Owner:=R.Int(0,0); finally R.Free; end;
      if (Old>0) and (Owner=Old) then begin
        try Conn.Exec('KILL '+IntToStr(Old));
        except on E:EMyError do if E.Code=0 then raise; end;
        { shorter than the read timeout of the connection }
        R:=Conn.Query('SELECT GET_LOCK('+Name+',3)');
        try Got:=R.Int(0,0)=1; finally R.Free; end;
      end;
    end;
    if not Got then
      raise Exception.Create('another game process owns ServerID '+Sid+' (database session '+IntToStr(Owner)+')');
  except Conn.Close; raise; end;
end;

procedure TPrimaryStore.EnsureTables;
begin
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_game_stores (server_id INT UNSIGNED PRIMARY KEY,epoch CHAR(32) NOT NULL,'+
    'format_id INT NOT NULL,last_batch BIGINT NOT NULL,last_hash CHAR(64) NOT NULL) ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_game_records (server_id INT UNSIGNED NOT NULL,kind TINYINT UNSIGNED NOT NULL,'+
    'entity INT NOT NULL,mode_id INT NOT NULL,map_key VARBINARY(255) NOT NULL,payload LONGBLOB NOT NULL,'+
    'PRIMARY KEY(server_id,kind,entity,mode_id,map_key)) ENGINE=InnoDB');
end;

{ the key of a record in zs_game_records: Kind becomes the kind of the row a removal removes; False =
  no record of the store (WriteObject refuses the batch then) }
function RecordKey(var Kind: Byte; const Data: AnsiString; out Id, Mode: LongInt; out Name: AnsiString;
  out Remove: Boolean): Boolean;
var Ok:Boolean;
  P:PPlayerProfile; M:TMapProfile; A:TSeasonArchive; PM:PPlayerMapStats; CT:TClimbTime; CR:TClimbRunRec;
begin
  Id:=0; Mode:=0; Name:=''; Remove:=False; Ok:=True;
  case Kind of
    REC_SERVER: ;
    REC_PROFILE: begin
      P:=NewProfile;
      try Ok:=DecodeProfile(Data,P^); Id:=P^.ID; finally FreeProfile(P); end;
    end;
    REC_MAP: begin Ok:=DecodeMap(Data,M); Id:=M.ID; end;
    REC_SEASON: begin Ok:=DecodeSeason(Data,A); Id:=A.Id; end;
    REC_PLAYERMAP: begin
      PM:=NewPlayerMap;
      try Ok:=DecodePlayerMap(Data,PM^); Id:=PM^.AccountId; Name:=PM^.MapName; finally FreePlayerMap(PM); end;
    end;
    REC_CLIMB_TIME: begin Ok:=DecodeClimbTime(Data,CT); Id:=CT.AccountId; Mode:=CT.Mode; Name:=CT.MapName; end;
    REC_CLIMB_RUN: begin Ok:=DecodeClimbRun(Data,CR); Id:=CR.RunId; end;
    REC_DEL_PROFILE,REC_DEL_MAP,REC_DEL_CLIMB_RUN,REC_DEL_PLAYERMAP: begin
      Remove:=True; Ok:=Length(Data)>=4;
      if Ok then Move(Data[1],Id,4);
      case Kind of
        REC_DEL_PROFILE: Kind:=REC_PROFILE;
        REC_DEL_MAP: Kind:=REC_MAP;
        REC_DEL_CLIMB_RUN: Kind:=REC_CLIMB_RUN;
        REC_DEL_PLAYERMAP: begin Kind:=REC_PLAYERMAP; Name:=Copy(Data,5,MaxInt); end;
      end;
    end;
    REC_DEL_CLIMB_TIME: begin
      Remove:=True; Kind:=REC_CLIMB_TIME; Ok:=DecodeClimbKey(Data,Id,Mode,Name);
    end;
    { 7.5.0: an archived season removed (the website's season tools) }
    REC_DEL_SEASON: begin
      Remove:=True; Kind:=REC_SEASON; Ok:=Length(Data)>=4;
      if Ok then Move(Data[1],Id,4);
    end;
    else Ok:=False;
  end;
  Result:=Ok and ((Kind=REC_SERVER) or (Id>0)) and (Length(Name)<=255);
end;

procedure TPrimaryStore.WriteObject(Kind: Byte; const Data: AnsiString; NewOnly: Boolean);
var Id,Mode:LongInt; Name,Key,Sql:AnsiString; Remove:Boolean;
begin
  { 7.5.0: a restored backup - the records after this one, in the same transaction, are the whole state }
  if Kind=REC_REPLACE_ALL then begin
    Conn.Exec('DELETE FROM zs_game_records WHERE server_id='+Sid);
    Exit;
  end;
  if not RecordKey(Kind,Data,Id,Mode,Name,Remove) then
    raise EConvertError.Create('invalid game record in SQL batch');
  Key:=Sid+','+IntToStr(Kind)+','+IntToStr(Id)+','+IntToStr(Mode)+','+BinarySQL(LowerCase(Name));
  if Remove then
    Conn.Exec('DELETE FROM zs_game_records WHERE (server_id,kind,entity,mode_id,map_key)=('+Key+')')
  else begin
    Sql:='INSERT INTO zs_game_records(server_id,kind,entity,mode_id,map_key,payload) VALUES ('+Key+','+BinarySQL(Data)+')';
    if not NewOnly then Sql:=Sql+' ON DUPLICATE KEY UPDATE payload=VALUES(payload)';
    Conn.Exec(Sql);
  end;
end;

procedure TPrimaryStore.ImportLocal(const Dir: AnsiString; const Cfg: TZSConfig);
var St:TStoreState; Info:TStoreLoadInfo; K:LongInt; SR:TStoreLoadResult;
begin
  if FileExists(CursorFile) then raise Exception.Create('SQL store missing for an existing queue origin');
  SR:=StoreLoad(Dir,Cfg.SnapshotFile,Cfg.JournalFile,St,Info);
  try
    if (SR=slFailed) or Info.NewerFormat or (Info.BadRecords<>0) or (Info.TornTails<>0) then
      raise Exception.Create('local source requires repair before import');
    if FileExists(StorePath(Dir,Cfg.SnapshotFile)) and
       SameFileName(Info.Source,StorePath(Dir,Cfg.SnapshotFile)+'.prev') then
      raise Exception.Create('current snapshot unreadable; verify the recovery before SQL import');
    if (SR=slEmpty) and (FileExists(ResolvePath(Cfg.LegacyAccountsBin)) or
       FileExists(ResolvePath(Cfg.LegacyAccountsDb)) or FileExists(ResolvePath(Cfg.LegacyMapsBin)) or
       FileExists(ResolvePath(Cfg.LegacyMapsDb)) or FileExists(ResolvePath(Cfg.LegacyServerRecords))) then
      raise Exception.Create('import existing legacy files once in local mode before switching to mysql-primary');
    Epoch:=BytesToHex(SecureRandomBytes(16));
    Conn.Exec('START TRANSACTION');
    try
      Conn.Exec('INSERT INTO zs_game_stores VALUES ('+Sid+','+MyStr(Epoch)+','+IntToStr(STORE_FORMAT)+',0,'''')');
      WriteObject(REC_SERVER,EncodeServer(St.Server),True);
      for K:=0 to St.ProfileCount-1 do if St.Profiles[K]<>nil then WriteObject(REC_PROFILE,EncodeProfile(St.Profiles[K]^),True);
      for K:=0 to St.MapCount-1 do if St.Maps[K].ID>0 then WriteObject(REC_MAP,EncodeMap(St.Maps[K]),True);
      for K:=0 to High(St.Seasons) do if St.Seasons[K].Id>0 then WriteObject(REC_SEASON,EncodeSeason(St.Seasons[K]),True);
      for K:=0 to St.PlayerMapCount-1 do if St.PlayerMaps[K]<>nil then WriteObject(REC_PLAYERMAP,EncodePlayerMap(St.PlayerMaps[K]^),True);
      for K:=0 to St.ClimbCount-1 do if St.ClimbTimes[K].AccountId>0 then WriteObject(REC_CLIMB_TIME,EncodeClimbTime(St.ClimbTimes[K]),True);
      for K:=0 to St.ClimbRunCount-1 do if St.ClimbRuns[K].RunId>0 then WriteObject(REC_CLIMB_RUN,EncodeClimbRun(St.ClimbRuns[K]),True);
      Conn.Exec('COMMIT');
    except Conn.Close; raise; end;
  finally ClearStoreState(St); end;
end;

function PrimaryRestoreBatch(const St: TStoreState; out Batch, Why: AnsiString): Boolean;
var
  Parts: TStringList;
  Count: LongInt;

  function Add(Kind: Byte; const Data: AnsiString): Boolean;
  var K: Byte; Id, Mode: LongInt; Name: AnsiString; Remove: Boolean;
  begin
    K := Kind;
    Result := RecordKey(K, Data, Id, Mode, Name, Remove) and not Remove;
    if Result then
    begin
      Parts.Add(FrameRecord(Kind, Data));
      Inc(Count);
    end
    else if Why = '' then
      Why := Format('record %d of kind %d cannot be stored', [Count + 1, Kind]);
  end;

var
  K: LongInt;
  Head: AnsiString;
begin
  Batch := '';
  Why := '';
  Count := 0;
  Parts := TStringList.Create;
  try
    Add(REC_SERVER, EncodeServer(St.Server));
    for K := 0 to St.ProfileCount - 1 do
      if St.Profiles[K] <> nil then Add(REC_PROFILE, EncodeProfile(St.Profiles[K]^));
    for K := 0 to St.MapCount - 1 do
      if St.Maps[K].ID > 0 then Add(REC_MAP, EncodeMap(St.Maps[K]));
    for K := 0 to High(St.Seasons) do
      if St.Seasons[K].Id > 0 then Add(REC_SEASON, EncodeSeason(St.Seasons[K]));
    for K := 0 to St.PlayerMapCount - 1 do
      if St.PlayerMaps[K] <> nil then Add(REC_PLAYERMAP, EncodePlayerMap(St.PlayerMaps[K]^));
    for K := 0 to St.ClimbCount - 1 do
      if St.ClimbTimes[K].AccountId > 0 then Add(REC_CLIMB_TIME, EncodeClimbTime(St.ClimbTimes[K]));
    for K := 0 to St.ClimbRunCount - 1 do
      if St.ClimbRuns[K].RunId > 0 then Add(REC_CLIMB_RUN, EncodeClimbRun(St.ClimbRuns[K]));
    Result := Why = '';
    if not Result then
      Exit;
    { the number of records after the mark: a batch cut short is no restore }
    SetLength(Head, 4);
    Move(Count, Head[1], 4);
    Parts.Insert(0, FrameRecord(REC_REPLACE_ALL, Head));
    Parts.LineBreak := '';
    Batch := Parts.Text;
  finally
    Parts.Free;
  end;
end;

function TPrimaryStore.QueuePath(N:Int64): AnsiString;
begin
  Result:=IncludeTrailingPathDelimiter(Root)+Format('%.18d.wal',[N]);
end;

procedure TPrimaryStore.Publish(N:Int64; const Data:AnsiString);
var R:TMyResult; Hash:AnsiString; Ack:Int64; Ofs,PayloadAt,Len,RC,Declared,Seen:LongInt; Kind:Byte;
  First:Boolean;
begin
  { 7.7.0: a restored backup replaces the whole state, and its mark says how many records follow. A batch
    that holds fewer (a queue file that lost frames after it was written) or a mark anywhere but first is
    refused before anything is deleted: the server's records are never replaced by a part of a backup. }
  Ofs:=0; Declared:=-1; Seen:=0; First:=True;
  repeat
    RC:=NextRecord(Data,Ofs,Kind,PayloadAt,Len);
    if RC<0 then raise Exception.Create('incomplete or corrupt SQL queue batch');
    if RC>0 then begin
      if Kind=REC_REPLACE_ALL then begin
        if (not First) or (Len<4) then raise Exception.Create('misplaced restore mark in SQL queue batch');
        Move(Data[PayloadAt+1],Declared,4);
      end else Inc(Seen);
      First:=False;
    end;
  until RC=0;
  if (Declared>=0) and (Seen<>Declared) then
    raise Exception.Create(Format('SQL queue restore batch holds %d of its %d records',[Seen,Declared]));
  Hash:=BytesToHex(DigestToStr(Sha256Str(Data)));
  Connect;
  Conn.Exec('START TRANSACTION');
  try
    R:=Conn.Query('SELECT epoch,format_id,last_batch,last_hash FROM zs_game_stores WHERE server_id='+Sid+' FOR UPDATE');
    try
      if (R.RowCount<>1) or (R.Str(0,0)<>Epoch) or (R.Int(0,1)<>STORE_FORMAT) then
        raise Exception.Create('SQL queue belongs to a different store');
      Ack:=R.Int(0,2);
      if (Ack=N) and (Hash<>R.Str(0,3)) then raise Exception.Create('SQL receipt differs from queued data');
      if (Ack<>N) and (Ack<>N-1) then raise Exception.Create('SQL queue sequence differs from database');
    finally R.Free; end;
    if Ack<N then begin
      Ofs:=0;
      repeat
        RC:=NextRecord(Data,Ofs,Kind,PayloadAt,Len);
        if RC<0 then raise Exception.Create('incomplete or corrupt SQL queue batch');
        if RC>0 then WriteObject(Kind,Copy(Data,PayloadAt+1,Len));
      until RC=0;
      Conn.Exec('UPDATE zs_game_stores SET last_batch='+IntToStr(N)+',last_hash='+MyStr(Hash)+' WHERE server_id='+Sid);
    end;
    Conn.Exec('COMMIT');
  except Conn.Close; raise; end;
end;

procedure TPrimaryStore.Open(var St:TStoreState; const Dir:AnsiString; const Cfg:TZSConfig; Stop:PBoolean);
var R:TMyResult; Rows:TMyCursor; Files:TStringList; Ctx:TApplyCtx; Origin,Data:AnsiString;
  Ack,N:Int64; K:LongInt;

  procedure CheckStop;
  begin
    if (Stop<>nil) and Stop^ then raise EAbort.Create('the server stops');
  end;

begin
  ClearStoreState(St);
  if not EnsureDir(Root) then raise EInOutError.Create('cannot create SQL queue directory');
  {$ifdef unix}
  if fpChmod(Root,&700)<>0 then RaiseLastOSError;
  {$endif}
  if not FileExists(CursorFile) then begin
    Files:=ListFiles(Root,'*.wal');
    try
      if Files.Count>0 then raise Exception.Create('origin missing from a populated SQL queue');
    finally Files.Free; end;
  end;
  Connect;
  EnsureTables;
  R:=Conn.Query('SELECT epoch FROM zs_game_stores WHERE server_id='+Sid);
  try if R.RowCount=0 then ImportLocal(Dir,Cfg); finally R.Free; end;
  R:=Conn.Query('SELECT epoch,format_id,last_batch FROM zs_game_stores WHERE server_id='+Sid);
  try
    if (R.RowCount<>1) or (R.Int(0,1)<>STORE_FORMAT) then raise Exception.Create('unsupported SQL store');
    Epoch:=R.Str(0,0); Ack:=R.Int(0,2);
  finally R.Free; end;
  if FileExists(CursorFile) then begin
    if not ReadWholeFile(CursorFile,Origin,128) or (Origin<>Epoch) then raise Exception.Create('SQL queue origin mismatch');
  end else if not WriteFileAtomic(CursorFile,Epoch) then raise Exception.Create('cannot identify durable queue');
  Files:=ListFiles(Root,'*.wal');
  try
    Files.Sort;
    for K:=0 to Files.Count-1 do begin
      CheckStop;
      N:=StrToInt64Def(ChangeFileExt(Files[K],''),-1);
      if (N<1) or (ExtractFileName(QueuePath(N))<>Files[K]) or not ReadWholeFile(QueuePath(N),Data) or (Data='') then
        raise Exception.Create('invalid SQL queue file');
      Publish(N,Data);
      RemoveFileDurable(QueuePath(N));
      Ack:=N;
    end;
  finally Files.Free; end;
  Ctx:=Default(TApplyCtx);
  Rows:=Conn.Open('SELECT kind,payload FROM zs_game_records WHERE server_id='+Sid+' ORDER BY kind,entity,mode_id,map_key');
  try
    K:=0;
    while Rows.Next do begin
      if not ApplyRecord(St,Ctx,Rows.Int(0),Rows.Str(1)) then raise Exception.Create('unreadable authoritative SQL record');
      Inc(K);
      { the rest of the rows is not read either (Rows.Free would) }
      if (K mod 500=0) and (Stop<>nil) and Stop^ then begin Conn.Close; CheckStop; end;
    end;
  finally Rows.Free; end;
  LastSent:=Ack; LastPublished:=Ack; LastQueued:=Ack;
  Start; Started:=True;
end;

procedure TPrimaryStore.Queue(const Data:AnsiString);
var N:Int64; Path,Previous:AnsiString;
begin
  if Data='' then Exit;
  EnterCriticalSection(StatusLock);
  try
    N:=LastQueued+1;
    Path:=QueuePath(N);
    if FileExists(Path) then begin
      { A failed directory sync can leave our rename visible. The writer retains its
        original frames on failure and may have appended more before this retry. }
      if not QueueWriteUncertain or not ReadWholeFile(Path,Previous) or (Previous='') or
         (Length(Previous)>Length(Data)) or not CompareMem(@Previous[1],@Data[1],Length(Previous)) then
        raise EInOutError.Create('unexpected file in SQL queue: '+Path);
    end;
    if not WriteFileAtomic(Path,Data) then begin
      QueueWriteUncertain:=True;
      raise EInOutError.Create('cannot persist '+Path);
    end;
    QueueWriteUncertain:=False;
    LastQueued:=N;
  finally LeaveCriticalSection(StatusLock); end;
  RTLEventSetEvent(Wake);
end;

procedure TPrimaryStore.Drain;
var Last,N:Int64; Data,Path:AnsiString;
begin
  EnterCriticalSection(StatusLock);
  try Last:=LastQueued; finally LeaveCriticalSection(StatusLock); end;
  while (LastSent<Last) and not Terminated do begin
    N:=LastSent+1; Path:=QueuePath(N);
    if LastPublished<N then begin
      if not ReadWholeFile(Path,Data) or (Data='') then raise Exception.Create('cannot read '+Path);
      Publish(N,Data);
      LastPublished:=N;
    end;
    RemoveFileDurable(Path);
    LastSent:=N;
  end;
end;

procedure TPrimaryStore.NoteError(const Msg:AnsiString);
begin
  EnterCriticalSection(StatusLock);
  try ErrorText:=Msg; finally LeaveCriticalSection(StatusLock); end;
end;

function TPrimaryStore.Status:AnsiString;
begin
  EnterCriticalSection(StatusLock);
  try Result:=ErrorText; finally LeaveCriticalSection(StatusLock); end;
end;

procedure TPrimaryStore.Execute;
var RetryAt:Int64;
begin
  GuardWorkerThread;
  RetryAt:=0;
  while not Terminated do begin
    RTLEventWaitFor(Wake,1000);
    if Terminated or (MonoMs<RetryAt) then Continue;
    try Drain; NoteError('');
    except on E:Exception do begin NoteError(E.Message); RetryAt:=MonoMs+3000; end; end;
  end;
end;

end.
