unit zs_store;

{ Persistent storage: snapshot + append-only journal, written by a dedicated IO thread.

  Files in the data directory:
    zitrostats.zsdb               last complete snapshot
    zitrostats.zsdb.prev          the snapshot before it
    zitrostats.zsdb.tmp           snapshot being written (used only if it is complete)
    zitrostats.<gen>.journal      changes made since snapshot <gen> started
    zitrostats.lock               held while a server uses the directory

  Every file starts with a 28 byte header (magic, format, generation, date, crc) followed by
  records framed as  type u8 | length u32 | payload | crc32 u32.
  A snapshot must end with an END record. A journal simply stops; a damaged record at its
  tail is the normal result of a crash and ends the replay of that journal.

  Journal records replace whole objects, so replaying the journals of a snapshot's
  generation and later ones, in order, reproduces the last flushed state even though the
  snapshot itself is written in chunks while the game keeps changing data. }

{$mode objfpc}{$H+}
{$Q-}{$R-}

interface

uses
  SysUtils, Classes, zs_types, zs_util, zs_fields, zs_fileio, zs_crash, zs_climbrec;

const
  REC_SERVER = 1;
  REC_PROFILE = 2;
  REC_MAP = 3;
  REC_SEASON = 4;
  REC_META = 5;
  REC_DEL_PROFILE = 6;
  REC_DEL_MAP = 7;
  { a player-on-map record ([Matrix], zs_matrix), and its removal: the account id (4 bytes) and the
    map name. Builds before 5.5 skip both. }
  REC_PLAYERMAP = 8;
  REC_DEL_PLAYERMAP = 9;
  { the time of an account on a climb map in one mode ([Climb], zs_climbrec), and its removal: the
    account id, the mode and the map name. Builds before the climb module skip both. }
  REC_CLIMB_TIME = 10;
  REC_DEL_CLIMB_TIME = 11;
  { a climb run that set a personal best (the review of records) and its removal: its number }
  REC_CLIMB_RUN = 12;
  REC_DEL_CLIMB_RUN = 13;
  { 7.5.0: an archived season removed (the website's season tools): its number (4 bytes). Builds
    before 7.5.0 skip it, as every record they do not know. }
  REC_DEL_SEASON = 14;
  { 7.5.0, mysql-primary only: the first record of the batch of a restored backup. Every record of
    this server in zs_game_records goes, in the same transaction as the records after it (the whole
    restored state). It never goes into a file. }
  REC_REPLACE_ALL = 15;
  REC_END = 255;

  { 7.5.0: the backups expire after [Database] BackupDays, but the newest ones of each kind always
    stay (a quiet month must not leave no backup at all) }
  BACKUP_KEEP_NEWEST = 5;

  STORE_FORMAT = 9;
  SNAPSHOT_MAGIC = $4244535A; { 'ZSDB' }
  JOURNAL_MAGIC = $4C4A535A;  { 'ZSJL' }
  STORE_HEADER_SIZE = 28;
  SNAPSHOT_CHUNK = 1024 * 1024;
  { a big batch of journal records (a new season touches every account) goes to the IO thread in
    portions of this size, in the same generation and order: neither the buffer nor its copy for
    the IO thread ever holds the whole batch }
  JOURNAL_PORTION = 4 * 1024 * 1024;
  { sjWritePart: the first and the last part of a file (a file of one part is both) }
  PART_FIRST = 1;
  PART_LAST = 2;
  MAX_STORE_ID = 20000000;

type
  TStoreState = record
    Server: TServerRecords;
    Profiles: TProfilePtrArray;
    ProfileCount: LongInt;
    Maps: TMapProfileArray;
    MapCount: LongInt;
    Seasons: TSeasonArchiveArray;
    { the player-on-map records; a nil place is one that was removed }
    PlayerMaps: TPlayerMapPtrArray;
    PlayerMapCount: LongInt;
    { the climb times; a place whose AccountId is 0 was removed }
    ClimbTimes: TClimbTimeArray;
    ClimbCount: LongInt;
    { the climb runs; a place whose RunId is 0 was removed }
    ClimbRuns: TClimbRunArray;
    ClimbRunCount: LongInt;
  end;

  TStoreLoadInfo = record
    Source: AnsiString;
    SnapshotGen: LongWord;
    { the date in the header of the snapshot that was read (0 = none): the engine counts the time to
      the next routine snapshot from it, so restarts do not start that time again }
    SnapshotCreated: Double;
    MaxGen: LongWord;
    SnapshotRecords: LongInt;
    JournalFiles: LongInt;
    JournalRecords: LongInt;
    JournalBytes: Int64;
    TornTails: LongInt;
    BadRecords: LongInt;
    Messages: AnsiString;
    { a snapshot of a newer store format is there: this build cannot read it, but the file is
      not damaged and must not be replaced by an older backup }
    NewerFormat: Boolean;
    { the files that are there and cannot be opened (their rights, another program): not damaged either, but the
      state lacks what they hold }
    Unread: AnsiString;
    { the files with records the state lacks, one a line (a record that does not decode, damage before the end):
      the next snapshots leave them out }
    BadFiles: AnsiString;
    { the next free numbers of the accounts, maps and climb runs, as far as any file tells them - also a damaged one }
    NextProfile, NextMap, NextRun: LongInt;
  end;

  TStoreLoadResult = (slEmpty, slLoaded, slFailed);

  { sjNotify does nothing and reports that it was reached: every job before it is done then.
    sjWritePart writes a file in parts, in order (Keep: PART_FIRST and/or PART_LAST): the parts go to
    <Path>.part and the last one puts it in place of the file at once, as sjWriteFile does; it
    reports like sjWriteFile (a failed part drops the rest, the file stays as it was).
    sjTrimText takes the lines of a log that begin with a day before Data (yyyy-mm-dd) out of it. }
  TStoreJobKind = (sjAppend, sjSnapshotBegin, sjSnapshotData, sjSnapshotCommit, sjSnapshotAbort,
    sjWriteFile, sjWritePart, sjAppendText, sjTrimText, sjPruneBackups, sjNotify, sjDeleteFile, sjMoveFile,
    sjExpireBackups, sjListBackups, sjStop);

  TStoreJob = record
    Kind: TStoreJobKind;
    Gen: LongWord;
    Tag: LongInt;
    Keep: LongInt;
    Sync: Boolean;   { sjWriteFile: flushed to the disk before it takes the place of the old file }
    Data: AnsiString;
    Path: AnsiString;
  end;

  TStoreResult = record
    Kind: TStoreJobKind;
    Tag: LongInt;
    Ok: Boolean;
    Bytes: Int64;
    Message: AnsiString;
  end;

  TStoreIO = class(TThread)
  private
    FLock: TRTLCriticalSection;
    FWake: PRTLEvent;
    FJobs: array of TStoreJob;
    FJobCount: LongInt;
    FResults: array of TStoreResult;
    FResultCount: LongInt;
    FPendingBytes: Int64;
    FBusy: Boolean;
    FDir, FSnapshotName, FJournalName: AnsiString;
    FLockFile: TFileStream;
    FLockError: AnsiString;
    FJournal: TFileStream;
    FJournalGen: LongWord;
    FJournalBroken: Boolean;
    FJournalKept: Boolean;   { an older journal of this number could not be moved aside }
    FSnap: TFileStream;
    FSnapGen: LongWord;
    FSnapFailed: Boolean;
    FPartPath: AnsiString;   { the file sjWritePart is writing, '' = none }
    FPartBytes: Int64;
    procedure Post(Kind: TStoreJobKind; Tag: LongInt; Ok: Boolean; const Msg: AnsiString; Bytes: Int64 = 0);
    procedure CloseJournal;
    function OpenJournal(Gen: LongWord): Boolean;
    procedure CloseSnapshot(DeleteFile: Boolean);
    procedure DeleteJournalsBelow(Gen: LongWord);
    function WriteBackup(const Main: AnsiString; Gen: LongWord; const EndRecord, Dest: AnsiString): Boolean;
    procedure DoAppend(const Job: TStoreJob);
    procedure DoSnapshotBegin(const Job: TStoreJob);
    procedure DoSnapshotData(const Job: TStoreJob);
    procedure DoSnapshotCommit(const Job: TStoreJob);
    procedure DoPrune(const Job: TStoreJob);
    procedure DoWritePart(const Job: TStoreJob);
    procedure DoTrimText(const Job: TStoreJob);
  protected
    procedure Execute; override;
  public
    constructor Create(const Dir, SnapshotName, JournalName: AnsiString);
    destructor Destroy; override;
    procedure Enqueue(const Job: TStoreJob);
    function PollResult(out R: TStoreResult): Boolean;
    function PendingBytes: Int64;
    function Idle: Boolean;
    procedure StopAndWait;
    property LockError: AnsiString read FLockError;
  end;

  { Used by the engine thread only. }
  TJournalSink = procedure(const Frames: AnsiString) of object;
  TStoreWriter = class
  private
    FIO: TStoreIO;
    FGen: LongWord;
    FJBuf: AnsiString;
    FJLen: LongInt;
    FSBuf: AnsiString;
    FSLen: LongInt;
    FSnapActive: Boolean;
    FSnapRecords: LongInt;
    FJournalBytes: Int64;
    procedure PushSnapshotChunk;
    procedure JournalFrame(RecType: Byte; const Payload: AnsiString);
    procedure PushJournal;
  public
    { mysql-primary: the journal goes to the queue of the database, not into a file; what changes while a snapshot is
      written goes into the snapshot as well }
    JournalSink: TJournalSink;
    { JournalBytes: the journal bytes on disk since the snapshot that was read (earlier runs); they
      count towards CompactJournalMB as if this run had written them }
    constructor Create(IO: TStoreIO; LastGen: LongWord; JournalBytes: Int64 = 0);
    procedure JournalProfile(const P: TPlayerProfile);
    procedure JournalMap(const M: TMapProfile);
    procedure JournalServer(const S: TServerRecords);
    procedure JournalSeason(const A: TSeasonArchive);
    procedure JournalDeleteProfile(Id: LongInt);
    procedure JournalPlayerMap(const R: TPlayerMapStats);
    procedure JournalDeletePlayerMap(AccountId: LongInt; const MapName: AnsiString);
    procedure JournalClimbTime(const R: TClimbTime);
    procedure JournalDeleteClimbTime(AccountId, Mode: LongInt; const MapName: AnsiString);
    procedure JournalClimbRun(const R: TClimbRunRec);
    procedure JournalDeleteClimbRun(RunId: LongInt);
    procedure JournalDeleteSeason(Id: LongInt);
    procedure Flush;
    procedure BeginSnapshot(ProfileCount, MapCount, SeasonCount: LongInt);
    procedure SnapshotProfile(const P: TPlayerProfile);
    procedure SnapshotMap(const M: TMapProfile);
    procedure SnapshotServer(const S: TServerRecords);
    procedure SnapshotSeason(const A: TSeasonArchive);
    procedure SnapshotPlayerMap(const R: TPlayerMapStats);
    procedure SnapshotClimbTime(const R: TClimbTime);
    procedure SnapshotClimbRun(const R: TClimbRunRec);
    procedure CommitSnapshot(Tag: LongInt; const BackupPath: AnsiString);
    procedure AbortSnapshot;
    property Generation: LongWord read FGen;
    property SnapshotActive: Boolean read FSnapActive;
    property JournalBytes: Int64 read FJournalBytes;
    property PendingJournal: LongInt read FJLen;
  end;

function NewJob(Kind: TStoreJobKind; Gen: LongWord = 0; Tag: LongInt = 0): TStoreJob;
procedure ClearStoreState(var St: TStoreState);
function StoreLoad(const Dir, SnapshotName, JournalName: AnsiString; var St: TStoreState;
  out Info: TStoreLoadInfo): TStoreLoadResult;
function StoreLoadFile(const Path: AnsiString; var St: TStoreState; out Info: TStoreLoadInfo): Boolean;
{ the highest number of the snapshots and journals in Dir, 0 = none: a writer that starts without reading them goes on
  above it, or StoreLoad would take an older journal for one of its own }
function StoreHighestGen(const Dir, SnapshotName, JournalName: AnsiString): LongWord;
function StorePath(const Dir, Name: AnsiString): AnsiString;
function JournalFileName(const Dir, JournalName: AnsiString; Gen: LongWord): AnsiString;
function FrameRecord(RecType: Byte; const Payload: AnsiString): AnsiString;
function ListBackups(const BackupDir: AnsiString): TStringList;
{ the store format of a file whose header is sound and of this kind, -1 otherwise }
function ReadHeaderFormat(const Path: AnsiString; Magic: LongWord): LongInt;
{ 7.5.0: the date in the name of a backup, of a copy of settings.ini or of a trash folder
  (zitrostats-yyyymmdd-hhnnss-..., settings-yyyymmdd-hhnnss..., trash-zitrostats-...) }
function BackupNameTime(const Name: AnsiString; out T: TDateTime): Boolean;
{ 7.5.0: the backups (not -auto: those rotate by BackupKeep), the copies of settings.ini and the
  trash folders of removed replays older than Days go, but never the BACKUP_KEEP_NEWEST newest
  backups or copies; the empty journals moved aside in DataDir (*.old, a header only) go after Days
  too. Days <= 0: nothing goes. The names that went, separated by ", " ('' = none). }
function ExpireBackups(const BackupDir, DataDir: AnsiString; Days: LongInt; NowT: TDateTime): AnsiString;
{ 7.5.0: the backups for the website (zs_server.backups), newest first, at most 100, as a JSON object:
  "days" (BackupDays), Extra (more members, '' = none) and "list" - each with name, kind (auto, before,
  manual, settings, other), op (what a before-* backup came before), bytes, time, expires (null: never,
  or kept among the newest), ok (this build can restore it: a snapshot of STORE_FORMAT) and trash (the
  removed replays its operation keeps) }
function BackupListJson(const BackupDir: AnsiString; Days: LongInt; const Extra: AnsiString): AnsiString;

type
  TIdIndex = array of LongInt;

  TApplyCtx = record
    ProfileIdx: TIdIndex;
    MapIdx: TIdIndex;
    { the player-on-map records by account and map: open addressing, place + 1 in
      St.PlayerMaps (0 = empty; a place that holds nil was removed and is passed over) }
    PMHash: TIdIndex;
    PMUsed: LongInt;
    { the climb times by account, mode and map, the same way (place + 1 in St.ClimbTimes) }
    CTHash: TIdIndex;
    CTUsed: LongInt;
    { the climb runs by their number: place + 1 in St.ClimbRuns }
    CRIdx: TIdIndex;
  end;
function NextRecord(const Data: AnsiString; var Offset: LongInt; out RecType: Byte;
  out PayloadOfs, PayloadLen: LongInt): Integer;
function ApplyRecord(var St: TStoreState; var Ctx: TApplyCtx; RecType: Byte; const Payload: AnsiString): Boolean;

implementation

{$IFDEF UNIX}
uses
  BaseUnix;
{$ENDIF}

type
  TStoreHeader = packed record
    Magic: LongWord;
    Format: LongWord;
    Gen: LongWord;
    Created: Double;
    Reserved: LongWord;
    Crc: LongWord;
  end;

  TGenArray = array of LongWord;


{ ---------------- helpers ---------------- }

function NewJob(Kind: TStoreJobKind; Gen: LongWord; Tag: LongInt): TStoreJob;
begin
  Result.Kind := Kind;
  Result.Gen := Gen;
  Result.Tag := Tag;
  Result.Keep := 0;
  Result.Sync := False;
  Result.Data := '';
  Result.Path := '';
end;

function StorePath(const Dir, Name: AnsiString): AnsiString;
begin
  if Dir = '' then
    Result := Name
  else
    Result := IncludeTrailingPathDelimiter(Dir) + Name;
end;

function JournalFileName(const Dir, JournalName: AnsiString; Gen: LongWord): AnsiString;
var
  Ext: AnsiString;
begin
  Ext := ExtractFileExt(JournalName);
  if Ext = '' then
    Ext := '.journal';
  Result := StorePath(Dir, ChangeFileExt(ExtractFileName(JournalName), '') + '.' +
    Format('%.8d', [Int64(Gen)]) + Ext);
end;

procedure AddMessage(var Info: TStoreLoadInfo; const S: AnsiString);
begin
  Info.Messages := Info.Messages + S + LineEnding;
end;

procedure ResetInfo(out Info: TStoreLoadInfo);
begin
  Info.Source := '';
  Info.SnapshotGen := 0;
  Info.SnapshotCreated := 0;
  Info.MaxGen := 0;
  Info.SnapshotRecords := 0;
  Info.JournalFiles := 0;
  Info.JournalRecords := 0;
  Info.JournalBytes := 0;
  Info.TornTails := 0;
  Info.BadRecords := 0;
  Info.Messages := '';
  Info.NewerFormat := False;
  Info.Unread := '';
  Info.BadFiles := '';
  Info.NextProfile := 0;
  Info.NextMap := 0;
  Info.NextRun := 0;
end;

procedure NoteNumbers(const St: TStoreState; var Info: TStoreLoadInfo);

  procedure Seen(var Next: LongInt; Free: LongInt);
  begin
    if Free > Next then
      Next := Free;
  end;

var
  i: LongInt;
begin
  Seen(Info.NextProfile, St.Server.NextProfileID);
  Seen(Info.NextMap, St.Server.NextMapID);
  Seen(Info.NextRun, St.Server.ClimbNextRun);
  for i := 0 to St.ProfileCount - 1 do
    if St.Profiles[i] <> nil then
      Seen(Info.NextProfile, St.Profiles[i]^.ID + 1);
  for i := 0 to St.MapCount - 1 do
    Seen(Info.NextMap, St.Maps[i].ID + 1);
  for i := 0 to St.ClimbRunCount - 1 do
    Seen(Info.NextRun, St.ClimbRuns[i].RunId + 1);
end;

{ a file another program holds for a moment (a backup, a virus scanner) gets some seconds }
function CanOpen(const Path: AnsiString): Boolean;
const
  TRIES = 5;
var
  k: LongInt;
begin
  Result := False;
  for k := 1 to TRIES do
    try
      TFileStream.Create(Path, fmOpenRead or fmShareDenyNone).Free;
      Exit(True);
    except
      if k < TRIES then
        Sleep(1000);
    end;
end;

function MakeHeader(Magic, Gen: LongWord): AnsiString;
var
  H: TStoreHeader;
begin
  FillChar(H, SizeOf(H), 0);
  H.Magic := Magic;
  H.Format := STORE_FORMAT;
  H.Gen := Gen;
  H.Created := Now;
  H.Crc := Crc32Buf(@H, SizeOf(H) - 4);
  SetLength(Result, SizeOf(H));
  Move(H, Result[1], SizeOf(H));
end;

function ParseHeader(const Data: AnsiString; Magic: LongWord; out Gen: LongWord): Boolean;
var
  H: TStoreHeader;
begin
  Gen := 0;
  Result := False;
  if Length(Data) < SizeOf(H) then
    Exit;
  Move(Data[1], H, SizeOf(H));
  if (H.Magic <> Magic) or (H.Format <> STORE_FORMAT) then
    Exit;
  if H.Crc <> Crc32Buf(@H, SizeOf(H) - 4) then
    Exit;
  Gen := H.Gen;
  Result := True;
end;

{ the date a file with a sound header was started (Now when it was made), 0 otherwise }
function HeaderCreated(const Data: AnsiString; Magic: LongWord): Double;
var
  H: TStoreHeader;
  Gen: LongWord;
begin
  Result := 0;
  if not ParseHeader(Data, Magic, Gen) then
    Exit;
  Move(Data[1], H, SizeOf(H));
  Result := H.Created;
end;

function ReadHeaderGen(const Path: AnsiString; Magic: LongWord; out Gen: LongWord): Boolean;
var
  F: TFileStream;
  S: AnsiString;
begin
  Result := False;
  Gen := 0;
  if not FileExists(Path) then
    Exit;
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      SetLength(S, STORE_HEADER_SIZE);
      if F.Read(S[1], STORE_HEADER_SIZE) <> STORE_HEADER_SIZE then
        Exit;
    finally
      F.Free;
    end;
    Result := ParseHeader(S, Magic, Gen);
  except
    Result := False;
  end;
end;

{ the store format of a file whose header is sound and of this kind, -1 otherwise: a header with a
  valid checksum and a higher format was written by a newer build, it is not damaged }
function ReadHeaderFormat(const Path: AnsiString; Magic: LongWord): LongInt;
var
  F: TFileStream;
  H: TStoreHeader;
begin
  Result := -1;
  if not FileExists(Path) then
    Exit;
  try
    FillChar(H, SizeOf(H), 0);
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      if F.Read(H, SizeOf(H)) <> SizeOf(H) then
        Exit;
    finally
      F.Free;
    end;
    if (H.Magic = Magic) and (H.Crc = Crc32Buf(@H, SizeOf(H) - 4)) then
      Result := LongInt(H.Format);
  except
    Result := -1;
  end;
end;

procedure AppendFrame(var Buf: AnsiString; var Len: LongInt; RecType: Byte; const Payload: AnsiString);
var
  PL, Crc: LongWord;
  Need: LongInt;
  P: PAnsiChar;
begin
  PL := Length(Payload);
  Need := Len + 9 + LongInt(PL);
  if Need > Length(Buf) then
  begin
    if Length(Buf) * 2 > Need then
      SetLength(Buf, Length(Buf) * 2)
    else
      SetLength(Buf, Need + 4096);
  end;
  UniqueString(Buf);
  P := PAnsiChar(Buf) + Len;
  P^ := AnsiChar(RecType);
  Move(PL, (P + 1)^, 4);
  if PL > 0 then
    Move(Payload[1], (P + 5)^, PL);
  Crc := Crc32Buf(PByte(P), 5 + PL);
  Move(Crc, (P + 5 + PL)^, 4);
  Len := Need;
end;

function FrameRecord(RecType: Byte; const Payload: AnsiString): AnsiString;
var
  Len: LongInt;
begin
  Result := '';
  Len := 0;
  AppendFrame(Result, Len, RecType, Payload);
  SetLength(Result, Len);
end;

{ 1 = record read, 0 = clean end of data, -1 = truncated or damaged record.
  Offset only advances past a valid record. }
function NextRecord(const Data: AnsiString; var Offset: LongInt; out RecType: Byte;
  out PayloadOfs, PayloadLen: LongInt): Integer;
var
  P: PAnsiChar;
  PL, Stored: LongWord;
  Remaining: Int64;
begin
  RecType := 0;
  PayloadOfs := 0;
  PayloadLen := 0;
  Remaining := Int64(Length(Data)) - Offset;
  if Remaining <= 0 then
    Exit(0);
  if Remaining < 9 then
    Exit(-1);
  P := PAnsiChar(Data) + Offset;
  RecType := Byte(P^);
  Move((P + 1)^, PL, 4);
  if Int64(PL) + 9 > Remaining then
    Exit(-1);
  Move((P + 5 + PL)^, Stored, 4);
  if Crc32Buf(PByte(P), 5 + PL) <> Stored then
    Exit(-1);
  PayloadOfs := Offset + 5;
  PayloadLen := PL;
  Offset := Offset + 9 + LongInt(PL);
  Result := 1;
end;

function ListJournalGens(const Dir, JournalName: AnsiString): TGenArray;
var
  L: TStringList;
  Base, Ext, Name, Mid, SearchDir: AnsiString;
  i, j, n: LongInt;
  G: Int64;
  T: LongWord;
begin
  Result := nil;
  Ext := ExtractFileExt(JournalName);
  if Ext = '' then
    Ext := '.journal';
  Base := ChangeFileExt(ExtractFileName(JournalName), '');
  SearchDir := Dir;
  if SearchDir = '' then
    SearchDir := '.';
  L := ListFiles(SearchDir, Base + '.*' + Ext);
  try
    for i := 0 to L.Count - 1 do
    begin
      Name := L[i];
      if Length(Name) <= Length(Base) + 1 + Length(Ext) then
        Continue;
      if not SameText(Copy(Name, 1, Length(Base) + 1), Base + '.') then
        Continue;
      if not SameText(Copy(Name, Length(Name) - Length(Ext) + 1, Length(Ext)), Ext) then
        Continue;
      Mid := Copy(Name, Length(Base) + 2, Length(Name) - Length(Base) - 1 - Length(Ext));
      G := StrToInt64Def(Mid, -1);
      if (G <= 0) or (G > High(LongWord)) then
        Continue;
      n := Length(Result);
      SetLength(Result, n + 1);
      Result[n] := G;
    end;
  finally
    L.Free;
  end;
  for i := 1 to High(Result) do
  begin
    T := Result[i];
    j := i - 1;
    while (j >= 0) and (Result[j] > T) do
    begin
      Result[j + 1] := Result[j];
      Dec(j);
    end;
    Result[j + 1] := T;
  end;
end;

function ListBackups(const BackupDir: AnsiString): TStringList;
begin
  Result := ListFiles(BackupDir, 'zitrostats-*.zsdb');
end;

function BackupNameTime(const Name: AnsiString; out T: TDateTime): Boolean;
var
  S: AnsiString;
  k: LongInt;
  Y, Mo, D, H, Mi, Se: Word;
begin
  T := 0;
  Result := False;
  S := LowerCase(ExtractFileName(Name));
  if Copy(S, 1, 6) = 'trash-' then
    Delete(S, 1, 6);
  if Copy(S, 1, 11) = 'zitrostats-' then
    Delete(S, 1, 11)
  else if Copy(S, 1, 9) = 'settings-' then
    Delete(S, 1, 9)
  else
    Exit;
  if (Length(S) < 15) or (S[9] <> '-') then
    Exit;
  for k := 1 to 15 do
    if (k <> 9) and not (S[k] in ['0'..'9']) then
      Exit;
  Y := StrToInt(Copy(S, 1, 4));
  Mo := StrToInt(Copy(S, 5, 2));
  D := StrToInt(Copy(S, 7, 2));
  H := StrToInt(Copy(S, 10, 2));
  Mi := StrToInt(Copy(S, 12, 2));
  Se := StrToInt(Copy(S, 14, 2));
  Result := TryEncodeDate(Y, Mo, D, T) and (H < 24) and (Mi < 60) and (Se < 60);
  if Result then
    T := T + EncodeTime(H, Mi, Se, 0)
  else
    T := 0;
end;

function BackupListJson(const BackupDir: AnsiString; Days: LongInt; const Extra: AnsiString): AnsiString;

  function Iso(T: TDateTime): AnsiString;
  var
    Y, Mo, D, H, Mi, S, Ms: Word;
  begin
    if T <= 0 then
      Exit('null');
    DecodeDate(T, Y, Mo, D);
    DecodeTime(T, H, Mi, S, Ms);
    Result := Format('"%.4d-%.2d-%.2dT%.2d:%.2d:%.2d"', [Y, Mo, D, H, Mi, S]);
  end;

  function TrashFiles(const Base: AnsiString): LongInt;
  var
    SR: TSearchRec;
  begin
    Result := 0;
    if FindFirst(StorePath(StorePath(BackupDir, 'trash-' + Base), '*'), faAnyFile, SR) = 0 then
    try
      repeat
        if SR.Attr and faDirectory = 0 then
          Inc(Result);
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
  end;

  { newest first (the names start with the date), at most 100; the newest ones never expire }
  function Items(L: TStringList; IsZ: Boolean): AnsiString;
  var
    k, First: LongInt;
    Name, Base, Rest, Kind, Op: AnsiString;
    T: TDateTime;
    Ok: Boolean;
  begin
    Result := '';
    First := L.Count - 100;
    if First < 0 then
      First := 0;
    for k := L.Count - 1 downto First do
    begin
      Name := L[k];
      if not BackupNameTime(Name, T) and not FileAge(StorePath(BackupDir, Name), T) then
        T := 0;
      Kind := 'settings';
      Op := '';
      Ok := False;
      Base := ChangeFileExt(Name, '');
      if IsZ then
      begin
        { zitrostats-yyyymmdd-hhnnss[-n]-reason }
        Kind := 'other';
        Rest := Copy(Base, 28, MaxInt);
        if (Rest <> '') and (Rest[1] in ['0'..'9']) and (Pos('-', Rest) > 0) then
          Rest := Copy(Rest, Pos('-', Rest) + 1, MaxInt);
        if Rest = 'auto' then
          Kind := 'auto'
        else if Rest = 'manual' then
          Kind := 'manual'
        else if Copy(Rest, 1, 7) = 'before-' then
        begin
          Kind := 'before';
          Op := Copy(Rest, 8, 40);
        end;
        Ok := ReadHeaderFormat(StorePath(BackupDir, Name), SNAPSHOT_MAGIC) = STORE_FORMAT;
      end;
      if Result <> '' then
        Result := Result + ', ';
      Result := Result + '{"name": ' + JsonStr(Name) + ', "kind": "' + Kind + '", "op": ' + JsonStr(Op) +
        ', "bytes": ' + IntToStr(FileSizeOf(StorePath(BackupDir, Name))) + ', "time": ' + Iso(T) + ', "expires": ';
      { -auto: rotated by BackupKeep }
      if (Days <= 0) or (Kind = 'auto') or (T <= 0) or (k >= L.Count - BACKUP_KEEP_NEWEST) then
        Result := Result + 'null'
      else
        Result := Result + Iso(T + Days);
      Result := Result + ', "ok": ' + BoolToStr(Ok, 'true', 'false');
      if IsZ then
        Result := Result + ', "trash": ' + IntToStr(TrashFiles(Base));
      Result := Result + '}';
    end;
  end;

var
  Z, S: TStringList;
begin
  Z := ListFiles(BackupDir, 'zitrostats-*.zsdb');
  S := ListFiles(BackupDir, 'settings-*.ini');
  try
    Z.Sort;
    S.Sort;
    Result := '{"days": ' + IntToStr(Days) + ', "keep_newest": ' + IntToStr(BACKUP_KEEP_NEWEST) + ', "count": ' +
      IntToStr(Z.Count);
    if Extra <> '' then
      Result := Result + ', ' + Extra;
    Result := Result + ', "list": [' + Items(Z, True) + '], "settings": [' + Items(S, False) + ']}';
  finally
    Z.Free;
    S.Free;
  end;
end;

function ExpireBackups(const BackupDir, DataDir: AnsiString; Days: LongInt; NowT: TDateTime): AnsiString;
var
  Gone: TStringList;

  function TimeOf(const SR: TSearchRec): TDateTime;
  begin
    if not BackupNameTime(SR.Name, Result) then
      Result := FileDateToDateTime(SR.Time);
  end;

  { the files of one kind, oldest first (the names start with the date); the newest ones stay }
  procedure ExpireFiles(const Mask: AnsiString; SkipAuto: Boolean);
  var
    L: TStringList;
    SR: TSearchRec;
    k: LongInt;
    T: TDateTime;
  begin
    L := TStringList.Create;
    try
      if FindFirst(StorePath(BackupDir, Mask), faAnyFile, SR) = 0 then
      try
        repeat
          if SR.Attr and faDirectory = 0 then
            L.Add(SR.Name);
        until FindNext(SR) <> 0;
      finally
        FindClose(SR);
      end;
      L.Sort;
      for k := 0 to L.Count - 1 - BACKUP_KEEP_NEWEST do
      begin
        if SkipAuto and (LowerCase(Copy(L[k], Length(L[k]) - 9, MaxInt)) = '-auto.zsdb') then
          Continue;
        if not BackupNameTime(L[k], T) and not FileAge(StorePath(BackupDir, L[k]), T) then
          Continue;
        if (NowT - T >= Days) and SysUtils.DeleteFile(StorePath(BackupDir, L[k])) then
          Gone.Add(L[k]);
      end;
    finally
      L.Free;
    end;
  end;

  procedure RemoveTree(const Dir: AnsiString);
  var
    SR: TSearchRec;
  begin
    if FindFirst(IncludeTrailingPathDelimiter(Dir) + '*', faAnyFile, SR) = 0 then
    try
      repeat
        if (SR.Name = '.') or (SR.Name = '..') then
          Continue;
        if SR.Attr and faDirectory <> 0 then
          RemoveTree(IncludeTrailingPathDelimiter(Dir) + SR.Name)
        else
          SysUtils.DeleteFile(IncludeTrailingPathDelimiter(Dir) + SR.Name);
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
    RemoveDir(Dir);
  end;

  { S[p - 15..p] = '.yyyymmdd-hhnnss' }
  function StampAt(const S: AnsiString; p: LongInt): Boolean;
  var
    k: LongInt;
  begin
    Result := False;
    if (p < 16) or (S[p - 15] <> '.') then
      Exit;
    for k := p - 14 to p do
      if k = p - 6 then
      begin
        if S[k] <> '-' then
          Exit;
      end
      else if not (S[k] in ['0'..'9']) then
        Exit;
    Result := True;
  end;

  { a journal the store moved aside (<journal>.yyyymmdd-hhnnss[-n].old), never another *.old of the folder }
  function JournalAside(const Name: AnsiString): Boolean;
  var
    S: AnsiString;
    k: LongInt;
  begin
    S := Copy(Name, 1, Length(Name) - 4);
    Result := StampAt(S, Length(S));
    if Result then
      Exit;
    k := Length(S);
    while (k > 0) and (S[k] in ['0'..'9']) do
      Dec(k);
    Result := (k > 0) and (k < Length(S)) and (S[k] = '-') and StampAt(S, k - 1);
  end;

var
  SR: TSearchRec;
  Path: AnsiString;
  T: TDateTime;
begin
  Result := '';
  if (Days <= 0) or (BackupDir = '') then
    Exit;
  Gone := TStringList.Create;
  try
    { -auto backups rotate by BackupKeep (sjPruneBackups), but count among the newest that stay }
    ExpireFiles('zitrostats-*.zsdb', True);
    ExpireFiles('settings-*.ini', False);
    { the removed replays of an operation stay as long as the backup before it }
    if FindFirst(StorePath(BackupDir, 'trash-*'), faDirectory, SR) = 0 then
    try
      repeat
        Path := StorePath(BackupDir, SR.Name);
        { only a folder named by the store (trash-zitrostats-<time>...), dated by its name: one of the operator's
          own with the same start stays }
        if (SR.Attr and faDirectory <> 0) and BackupNameTime(SR.Name, T) and (NowT - T >= Days) and
           not FileExists(StorePath(BackupDir, Copy(SR.Name, 7, MaxInt) + '.zsdb')) then
        begin
          RemoveTree(Path);
          if not DirectoryExists(Path) then
            Gone.Add(SR.Name + PathDelim);
        end;
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
    { mysql-primary writes no journal of its own: every restart moves an empty one aside }
    if (DataDir <> '') and (FindFirst(StorePath(DataDir, '*.old'), faAnyFile, SR) = 0) then
    try
      repeat
        if (SR.Attr and faDirectory = 0) and (SR.Size <= STORE_HEADER_SIZE) and JournalAside(SR.Name) and
           (NowT - FileDateToDateTime(SR.Time) >= Days) and SysUtils.DeleteFile(StorePath(DataDir, SR.Name)) then
          Gone.Add(SR.Name);
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
    Gone.Delimiter := ',';
    Gone.StrictDelimiter := True;
    Result := StringReplace(Gone.DelimitedText, ',', ', ', [rfReplaceAll]);
  finally
    Gone.Free;
  end;
end;

{ ---------------- loading ---------------- }

procedure ClearStoreState(var St: TStoreState);
begin
  ClearServer(St.Server);
  FreeProfiles(St.Profiles);
  St.ProfileCount := 0;
  St.Maps := nil;
  St.MapCount := 0;
  St.Seasons := nil;
  FreePlayerMaps(St.PlayerMaps);
  St.PlayerMapCount := 0;
  St.ClimbTimes := nil;
  St.ClimbCount := 0;
  St.ClimbRuns := nil;
  St.ClimbRunCount := 0;
end;

procedure GrowIndex(var Idx: TIdIndex; Id: LongInt);
var
  NewLen: LongInt;
begin
  if Id < Length(Idx) then
    Exit;
  NewLen := Length(Idx) * 2;
  if NewLen <= Id then
    NewLen := Id + 1024;
  SetLength(Idx, NewLen);
end;

function PMHashOf(AccountId: LongInt; const MapName: AnsiString): LongWord;
begin
  Result := Fnv1aLower(MapName) xor (LongWord(AccountId) * LongWord(2654435761));
end;

{ the place of the player-on-map record of this account and map in St.PlayerMaps, -1 for none }
function PMFind(const St: TStoreState; const Ctx: TApplyCtx; AccountId: LongInt; const MapName: AnsiString): LongInt;
var
  Mask, h, v: LongInt;
  P: PPlayerMapStats;
begin
  Result := -1;
  if Length(Ctx.PMHash) = 0 then
    Exit;
  Mask := High(Ctx.PMHash);
  h := LongInt(PMHashOf(AccountId, MapName) and LongWord(Mask));
  while Ctx.PMHash[h] <> 0 do
  begin
    v := Ctx.PMHash[h] - 1;
    P := St.PlayerMaps[v];
    if (P <> nil) and (P^.AccountId = AccountId) and SameText(P^.MapName, MapName) then
      Exit(v);
    h := (h + 1) and Mask;
  end;
end;

procedure PMHashPut(const St: TStoreState; var Ctx: TApplyCtx; Place: LongInt);
var
  Mask, h: LongInt;
begin
  Mask := High(Ctx.PMHash);
  h := LongInt(PMHashOf(St.PlayerMaps[Place]^.AccountId, St.PlayerMaps[Place]^.MapName) and LongWord(Mask));
  while Ctx.PMHash[h] <> 0 do
    h := (h + 1) and Mask;
  Ctx.PMHash[h] := Place + 1;
  Inc(Ctx.PMUsed);
end;

{ the record at Place joins the hash; the hash stays at most half full (a power of two long), and
  growing it leaves the removed places out }
procedure PMHashAdd(const St: TStoreState; var Ctx: TApplyCtx; Place: LongInt);
var
  Old: TIdIndex;
  NewLen, k: LongInt;
begin
  if (Length(Ctx.PMHash) = 0) or ((Ctx.PMUsed + 1) * 2 > Length(Ctx.PMHash)) then
  begin
    Old := Ctx.PMHash;
    NewLen := Length(Old) * 2;
    if NewLen < 1024 then
      NewLen := 1024;
    Ctx.PMHash := nil;
    SetLength(Ctx.PMHash, NewLen);
    Ctx.PMUsed := 0;
    for k := 0 to High(Old) do
      if (Old[k] > 0) and (St.PlayerMaps[Old[k] - 1] <> nil) then
        PMHashPut(St, Ctx, Old[k] - 1);
  end;
  PMHashPut(St, Ctx, Place);
end;

function CTHashOf(AccountId, Mode: LongInt; const MapName: AnsiString): LongWord;
begin
  Result := Fnv1aLower(MapName) xor (LongWord(AccountId) * LongWord(2654435761)) xor (LongWord(Mode) * LongWord(40503));
end;

{ the place of the climb time of this account, mode and map in St.ClimbTimes, -1 for none }
function CTFind(const St: TStoreState; const Ctx: TApplyCtx; AccountId, Mode: LongInt; const MapName: AnsiString): LongInt;
var
  Mask, h, v: LongInt;
begin
  Result := -1;
  if Length(Ctx.CTHash) = 0 then
    Exit;
  Mask := High(Ctx.CTHash);
  h := LongInt(CTHashOf(AccountId, Mode, MapName) and LongWord(Mask));
  while Ctx.CTHash[h] <> 0 do
  begin
    v := Ctx.CTHash[h] - 1;
    if (St.ClimbTimes[v].AccountId = AccountId) and (St.ClimbTimes[v].Mode = Mode) and
       SameText(St.ClimbTimes[v].MapName, MapName) then
      Exit(v);
    h := (h + 1) and Mask;
  end;
end;

procedure CTHashPut(const St: TStoreState; var Ctx: TApplyCtx; Place: LongInt);
var
  Mask, h: LongInt;
begin
  Mask := High(Ctx.CTHash);
  h := LongInt(CTHashOf(St.ClimbTimes[Place].AccountId, St.ClimbTimes[Place].Mode, St.ClimbTimes[Place].MapName) and
    LongWord(Mask));
  while Ctx.CTHash[h] <> 0 do
    h := (h + 1) and Mask;
  Ctx.CTHash[h] := Place + 1;
  Inc(Ctx.CTUsed);
end;

{ as PMHashAdd: at most half full; a removed place (AccountId 0) is left out when it grows }
procedure CTHashAdd(const St: TStoreState; var Ctx: TApplyCtx; Place: LongInt);
var
  Old: TIdIndex;
  NewLen, k: LongInt;
begin
  if (Length(Ctx.CTHash) = 0) or ((Ctx.CTUsed + 1) * 2 > Length(Ctx.CTHash)) then
  begin
    Old := Ctx.CTHash;
    NewLen := Length(Old) * 2;
    if NewLen < 1024 then
      NewLen := 1024;
    Ctx.CTHash := nil;
    SetLength(Ctx.CTHash, NewLen);
    Ctx.CTUsed := 0;
    for k := 0 to High(Old) do
      if (Old[k] > 0) and (St.ClimbTimes[Old[k] - 1].AccountId <> 0) then
        CTHashPut(St, Ctx, Old[k] - 1);
  end;
  CTHashPut(St, Ctx, Place);
end;

function ApplyRecord(var St: TStoreState; var Ctx: TApplyCtx; RecType: Byte;
  const Payload: AnsiString): Boolean;
var
  n, j, k, Id: LongInt;
  P: PPlayerProfile;
  PM: PPlayerMapStats;
  A: TSeasonArchive;
  Meta: array[0..3] of LongWord;
  CT: TClimbTime;
  CR: TClimbRunRec;
  Mode: LongInt;
  Name: AnsiString;
begin
  Result := True;
  case RecType of
    REC_META:
      begin
        FillChar(Meta, SizeOf(Meta), 0);
        if Length(Payload) >= SizeOf(Meta) then
          Move(Payload[1], Meta, SizeOf(Meta));
        if (Meta[0] <= MAX_STORE_ID) and (LongInt(Meta[0]) + 256 > Length(St.Profiles)) then
          SetLength(St.Profiles, LongInt(Meta[0]) + 256);
        if (Meta[1] <= 1000000) and (LongInt(Meta[1]) + 16 > Length(St.Maps)) then
          SetLength(St.Maps, LongInt(Meta[1]) + 16);
      end;

    REC_SERVER:
      Result := DecodeServer(Payload, St.Server);

    REC_PROFILE:
      begin
        P := NewProfile;
        if not DecodeProfile(Payload, P^) or (P^.ID <= 0) or (P^.ID > MAX_STORE_ID) then
        begin
          FreeProfile(P);
          Exit(False);
        end;
        Id := P^.ID;
        GrowIndex(Ctx.ProfileIdx, Id);
        j := Ctx.ProfileIdx[Id] - 1;
        if j >= 0 then
        begin
          FreeProfile(St.Profiles[j]);
          St.Profiles[j] := P;
        end
        else
        begin
          if St.ProfileCount >= Length(St.Profiles) then
            SetLength(St.Profiles, Length(St.Profiles) + 1024 + Length(St.Profiles) div 4);
          St.Profiles[St.ProfileCount] := P;
          Inc(St.ProfileCount);
          Ctx.ProfileIdx[Id] := St.ProfileCount;
        end;
      end;

    REC_MAP:
      begin
        if St.MapCount >= Length(St.Maps) then
          SetLength(St.Maps, Length(St.Maps) + 64 + Length(St.Maps) div 4);
        n := St.MapCount;
        if not DecodeMap(Payload, St.Maps[n]) or (St.Maps[n].ID <= 0) or (St.Maps[n].ID > MAX_STORE_ID) then
        begin
          ClearMap(St.Maps[n]);
          Exit(False);
        end;
        Id := St.Maps[n].ID;
        GrowIndex(Ctx.MapIdx, Id);
        j := Ctx.MapIdx[Id] - 1;
        if j >= 0 then
        begin
          St.Maps[j] := St.Maps[n];
          ClearMap(St.Maps[n]);
        end
        else
        begin
          Ctx.MapIdx[Id] := n + 1;
          Inc(St.MapCount);
        end;
      end;

    REC_SEASON:
      begin
        if not DecodeSeason(Payload, A) or (A.Id <= 0) then
          Exit(False);
        for k := 0 to High(St.Seasons) do
          if St.Seasons[k].Id = A.Id then
          begin
            St.Seasons[k] := A;
            Exit(True);
          end;
        k := Length(St.Seasons);
        SetLength(St.Seasons, k + 1);
        St.Seasons[k] := A;
      end;

    REC_DEL_PROFILE:
      begin
        if Length(Payload) < 4 then
          Exit(False);
        Move(Payload[1], Id, 4);
        if (Id > 0) and (Id < Length(Ctx.ProfileIdx)) then
        begin
          j := Ctx.ProfileIdx[Id] - 1;
          if j >= 0 then
          begin
            FreeProfile(St.Profiles[j]); { nil marks a hole, compacted after loading }
            Ctx.ProfileIdx[Id] := 0;
          end;
        end;
      end;

    REC_DEL_MAP:
      begin
        if Length(Payload) < 4 then
          Exit(False);
        Move(Payload[1], Id, 4);
        if (Id > 0) and (Id < Length(Ctx.MapIdx)) then
        begin
          j := Ctx.MapIdx[Id] - 1;
          if j >= 0 then
          begin
            ClearMap(St.Maps[j]);
            Ctx.MapIdx[Id] := 0;
          end;
        end;
      end;

    REC_PLAYERMAP:
      begin
        PM := NewPlayerMap;
        if not DecodePlayerMap(Payload, PM^) or (PM^.AccountId <= 0) or (PM^.AccountId > MAX_STORE_ID) or
           (Trim(PM^.MapName) = '') then
        begin
          FreePlayerMap(PM);
          Exit(False);
        end;
        j := PMFind(St, Ctx, PM^.AccountId, PM^.MapName);
        if j >= 0 then
        begin
          FreePlayerMap(St.PlayerMaps[j]);
          St.PlayerMaps[j] := PM;
        end
        else
        begin
          if St.PlayerMapCount >= Length(St.PlayerMaps) then
            SetLength(St.PlayerMaps, Length(St.PlayerMaps) + 1024 + Length(St.PlayerMaps) div 4);
          St.PlayerMaps[St.PlayerMapCount] := PM;
          PMHashAdd(St, Ctx, St.PlayerMapCount);
          Inc(St.PlayerMapCount);
        end;
      end;

    REC_DEL_PLAYERMAP:
      begin
        if Length(Payload) < 4 then
          Exit(False);
        Move(Payload[1], Id, 4);
        j := PMFind(St, Ctx, Id, Copy(Payload, 5, MaxInt));
        { nil marks a hole, compacted after loading }
        if j >= 0 then
          FreePlayerMap(St.PlayerMaps[j]);
      end;

    REC_CLIMB_TIME:
      begin
        if not DecodeClimbTime(Payload, CT) or (CT.AccountId <= 0) or (CT.AccountId > MAX_STORE_ID) then
          Exit(False);
        j := CTFind(St, Ctx, CT.AccountId, CT.Mode, CT.MapName);
        if j >= 0 then
          St.ClimbTimes[j] := CT
        else
        begin
          if St.ClimbCount >= Length(St.ClimbTimes) then
            SetLength(St.ClimbTimes, Length(St.ClimbTimes) + 1024 + Length(St.ClimbTimes) div 4);
          St.ClimbTimes[St.ClimbCount] := CT;
          CTHashAdd(St, Ctx, St.ClimbCount);
          Inc(St.ClimbCount);
        end;
      end;

    REC_DEL_CLIMB_TIME:
      begin
        if not DecodeClimbKey(Payload, Id, Mode, Name) then
          Exit(False);
        j := CTFind(St, Ctx, Id, Mode, Name);
        { account 0 marks a hole, compacted after loading }
        if j >= 0 then
          ClearClimbTime(St.ClimbTimes[j]);
      end;

    REC_CLIMB_RUN:
      begin
        { a number below 1 would index before the table (range checks are off here): an unreadable
          record, as for the other kinds }
        if not DecodeClimbRun(Payload, CR) or (CR.RunId <= 0) or (CR.RunId > MAX_STORE_ID) then
          Exit(False);
        GrowIndex(Ctx.CRIdx, CR.RunId);
        j := Ctx.CRIdx[CR.RunId] - 1;
        if j >= 0 then
          St.ClimbRuns[j] := CR
        else
        begin
          if St.ClimbRunCount >= Length(St.ClimbRuns) then
            SetLength(St.ClimbRuns, Length(St.ClimbRuns) + 256 + Length(St.ClimbRuns) div 4);
          St.ClimbRuns[St.ClimbRunCount] := CR;
          Inc(St.ClimbRunCount);
          Ctx.CRIdx[CR.RunId] := St.ClimbRunCount;
        end;
      end;

    REC_DEL_CLIMB_RUN:
      begin
        if Length(Payload) < 4 then
          Exit(False);
        Move(Payload[1], Id, 4);
        if (Id > 0) and (Id < Length(Ctx.CRIdx)) then
        begin
          j := Ctx.CRIdx[Id] - 1;
          { run 0 marks a hole, compacted after loading }
          if j >= 0 then
          begin
            ClearClimbRun(St.ClimbRuns[j]);
            Ctx.CRIdx[Id] := 0;
          end;
        end;
      end;

    REC_DEL_SEASON:
      begin
        if Length(Payload) < 4 then
          Exit(False);
        Move(Payload[1], Id, 4);
        for k := High(St.Seasons) downto 0 do
          if St.Seasons[k].Id = Id then
            Delete(St.Seasons, k, 1);
      end;
  end;
  { unknown record types come from newer builds and are skipped }
end;

procedure CompactState(var St: TStoreState);
var
  i, n: LongInt;
begin
  n := 0;
  for i := 0 to St.ProfileCount - 1 do
    if St.Profiles[i] <> nil then
    begin
      if n <> i then
      begin
        St.Profiles[n] := St.Profiles[i];
        St.Profiles[i] := nil;
      end;
      Inc(n);
    end;
  St.ProfileCount := n;
  n := 0;
  for i := 0 to St.MapCount - 1 do
    if St.Maps[i].ID > 0 then
    begin
      if n <> i then
      begin
        St.Maps[n] := St.Maps[i];
        ClearMap(St.Maps[i]);
      end;
      Inc(n);
    end;
  St.MapCount := n;
  n := 0;
  for i := 0 to St.PlayerMapCount - 1 do
    if St.PlayerMaps[i] <> nil then
    begin
      if n <> i then
      begin
        St.PlayerMaps[n] := St.PlayerMaps[i];
        St.PlayerMaps[i] := nil;
      end;
      Inc(n);
    end;
  St.PlayerMapCount := n;
  n := 0;
  for i := 0 to St.ClimbCount - 1 do
    if St.ClimbTimes[i].AccountId <> 0 then
    begin
      if n <> i then
      begin
        St.ClimbTimes[n] := St.ClimbTimes[i];
        ClearClimbTime(St.ClimbTimes[i]);
      end;
      Inc(n);
    end;
  St.ClimbCount := n;
  n := 0;
  for i := 0 to St.ClimbRunCount - 1 do
    if St.ClimbRuns[i].RunId <> 0 then
    begin
      if n <> i then
      begin
        St.ClimbRuns[n] := St.ClimbRuns[i];
        ClearClimbRun(St.ClimbRuns[i]);
      end;
      Inc(n);
    end;
  St.ClimbRunCount := n;
end;

function LoadSnapshotData(const Data: AnsiString; var St: TStoreState; var Ctx: TApplyCtx;
  var Info: TStoreLoadInfo; out Gen: LongWord): Boolean;
var
  Ofs, PO, PLen: LongInt;
  RT: Byte;
begin
  Result := False;
  if not ParseHeader(Data, SNAPSHOT_MAGIC, Gen) then
    Exit;
  Ofs := STORE_HEADER_SIZE;
  while NextRecord(Data, Ofs, RT, PO, PLen) > 0 do
  begin
    if RT = REC_END then
      Exit(Ofs = Length(Data));
    if ApplyRecord(St, Ctx, RT, Copy(Data, PO + 1, PLen)) then
      Inc(Info.SnapshotRecords)
    else
      Inc(Info.BadRecords);
  end;
end;

procedure ReplayJournal(const Path: AnsiString; ExpectedGen: LongWord; var St: TStoreState;
  var Ctx: TApplyCtx; var Info: TStoreLoadInfo);
var
  Data: AnsiString;
  Gen: LongWord;
  Ofs, PO, PLen, Rc, Fmt: LongInt;
  RT: Byte;
  Lost: Boolean;
begin
  if not ReadWholeFile(Path, Data) then
  begin
    Inc(Info.BadRecords);
    AddMessage(Info, 'cannot read ' + ExtractFileName(Path));
    Exit;
  end;
  Lost := False;
  if not ParseHeader(Data, JOURNAL_MAGIC, Gen) or (Gen <> ExpectedGen) then
  begin
    Inc(Info.BadRecords);
    { an empty one is what a crash just after its creation leaves: it held nothing }
    if Data <> '' then
      Info.BadFiles := Info.BadFiles + Path + LineEnding;
    Fmt := ReadHeaderFormat(Path, JOURNAL_MAGIC);
    if Fmt > STORE_FORMAT then
    begin
      Info.NewerFormat := True;
      AddMessage(Info, Format('%s was written by a newer ZitroStats (store format %d, this build reads %d)',
        [ExtractFileName(Path), Fmt, STORE_FORMAT]));
    end
    else
      AddMessage(Info, ExtractFileName(Path) + ' has no valid header, skipped');
    Exit;
  end;
  Inc(Info.JournalFiles);
  Inc(Info.JournalBytes, Length(Data));
  Ofs := STORE_HEADER_SIZE;
  repeat
    Rc := NextRecord(Data, Ofs, RT, PO, PLen);
    if Rc < 0 then
    begin
      Inc(Info.TornTails);
      { a write cut off at the end leaves less than one record; much more is damage in the middle,
        and the records after it are lost: the message says which }
      if Length(Data) - Ofs > 1024 * 1024 then
      begin
        Lost := True;
        AddMessage(Info, Format('%s: WARNING: a damaged record at byte %d - the %d bytes after it were not read. ' +
          'That is more than a cut-off write leaves: check the disk.',
          [ExtractFileName(Path), Ofs, Length(Data) - Ofs]));
      end
      else
        AddMessage(Info, Format('%s: %d damaged bytes at the end ignored',
          [ExtractFileName(Path), Length(Data) - Ofs]));
    end
    else if Rc > 0 then
    begin
      if ApplyRecord(St, Ctx, RT, Copy(Data, PO + 1, PLen)) then
        Inc(Info.JournalRecords)
      else
      begin
        Lost := True;
        Inc(Info.BadRecords);
      end;
    end;
  until Rc <= 0;
  if Lost then
    Info.BadFiles := Info.BadFiles + Path + LineEnding;
end;

function StoreLoad(const Dir, SnapshotName, JournalName: AnsiString; var St: TStoreState;
  out Info: TStoreLoadInfo): TStoreLoadResult;
var
  Cand: array[0..2] of AnsiString;
  CandGen: array[0..2] of LongWord;
  CandOk, CandOpen: array[0..2] of Boolean;
  Order: array[0..2] of LongInt;
  Gens: TGenArray;
  Ctx: TApplyCtx;
  Data: AnsiString;
  i, j, t, Fmt: LongInt;
  G: LongWord;
  AnySnapshot, Loaded: Boolean;
  Aside: TStringList;
begin
  ResetInfo(Info);
  ClearStoreState(St);
  Cand[0] := StorePath(Dir, SnapshotName);
  Cand[1] := Cand[0] + '.tmp';
  Cand[2] := Cand[0] + '.prev';
  AnySnapshot := False;
  for i := 0 to 2 do
  begin
    CandOpen[i] := not FileExists(Cand[i]) or CanOpen(Cand[i]);
    CandOk[i] := ReadHeaderGen(Cand[i], SNAPSHOT_MAGIC, CandGen[i]);
    if (i <> 1) and FileExists(Cand[i]) then
    begin
      AnySnapshot := True;
      if not CandOk[i] then
      begin
        Fmt := ReadHeaderFormat(Cand[i], SNAPSHOT_MAGIC);
        if Fmt > STORE_FORMAT then
        begin
          Info.NewerFormat := True;
          AddMessage(Info, Format('%s was written by a newer ZitroStats (store format %d, this build reads %d): ' +
            'use the newer library, the file is left as it is', [ExtractFileName(Cand[i]), Fmt, STORE_FORMAT]));
          Exit(slFailed);
        end;
      end;
    end;
    Order[i] := i;
  end;
  { newest readable snapshot first }
  for i := 0 to 1 do
    for j := i + 1 to 2 do
      if (CandOk[Order[j]] and not CandOk[Order[i]]) or
         ((CandOk[Order[j]] = CandOk[Order[i]]) and (CandGen[Order[j]] > CandGen[Order[i]])) then
      begin
        t := Order[i];
        Order[i] := Order[j];
        Order[j] := t;
      end;

  Loaded := False;
  for j := 0 to 2 do
  begin
    i := Order[j];
    if not CandOk[i] then
    begin
      if (i <> 1) and FileExists(Cand[i]) then
        AddMessage(Info, ExtractFileName(Cand[i]) + ' has no valid header');
      Continue;
    end;
    ClearStoreState(St);
    Ctx.ProfileIdx := nil;
    Ctx.MapIdx := nil;
    Ctx.PMHash := nil;
    Ctx.PMUsed := 0;
    Ctx.CTHash := nil;
    Ctx.CTUsed := 0;
    Ctx.CRIdx := nil;
    Info.SnapshotRecords := 0;
    Info.BadRecords := 0;
    if ReadWholeFile(Cand[i], Data) and LoadSnapshotData(Data, St, Ctx, Info, G) then
    begin
      Info.Source := Cand[i];
      Info.SnapshotGen := G;
      Info.SnapshotCreated := HeaderCreated(Data, SNAPSHOT_MAGIC);
      if Info.BadRecords > 0 then
        Info.BadFiles := Cand[i] + LineEnding;
      Loaded := True;
      Break;
    end;
    NoteNumbers(St, Info);
    if i = 1 then
      AddMessage(Info, 'unfinished snapshot ' + ExtractFileName(Cand[i]) + ' ignored')
    else
      AddMessage(Info, ExtractFileName(Cand[i]) + ' is incomplete or damaged');
  end;
  Data := '';

  { the numbers in use, also when nothing can be read: a store that goes on over these files (a
    backup restored after damage) has to continue above them, or it would take a journal left
    here for one of its own }
  Gens := ListJournalGens(Dir, JournalName);
  Info.MaxGen := Info.SnapshotGen;
  for i := 0 to High(Gens) do
    if Gens[i] > Info.MaxGen then
      Info.MaxGen := Gens[i];

  if not Loaded then
  begin
    ClearStoreState(St);
    Ctx.ProfileIdx := nil;
    Ctx.MapIdx := nil;
    Ctx.PMHash := nil;
    Ctx.PMUsed := 0;
    Ctx.CTHash := nil;
    Ctx.CTUsed := 0;
    Ctx.CRIdx := nil;
    Info.SnapshotRecords := 0;
  end;

  { without a snapshot the journals are read for the numbers they tell }
  for i := 0 to High(Gens) do
    if Gens[i] >= Info.SnapshotGen then
    begin
      if not CanOpen(JournalFileName(Dir, JournalName, Gens[i])) then
        Info.Unread := Trim(Info.Unread + ' ' + ExtractFileName(JournalFileName(Dir, JournalName, Gens[i])));
      ReplayJournal(JournalFileName(Dir, JournalName, Gens[i]), Gens[i], St, Ctx, Info);
      if Info.NewerFormat then
      begin
        ClearStoreState(St);
        Exit(slFailed);
      end;
    end;
  NoteNumbers(St, Info);

  if not Loaded then
  begin
    if AnySnapshot then
    begin
      for i := 0 to 2 do
        if (i <> 1) and not CandOpen[i] then
          Info.Unread := Trim(Info.Unread + ' ' + ExtractFileName(Cand[i]));
      AddMessage(Info, 'no usable snapshot: refusing to continue with empty data');
      ClearStoreState(St);
      Exit(slFailed);
    end;
    if (Info.JournalRecords = 0) and (Info.BadRecords = 0) and (Info.TornTails = 0) then
    begin
      ClearStoreState(St);
      { a start that put a damaged snapshot aside and ended before another one was there. The damaged files alone
        do not say so: somebody may have begun anew on purpose }
      if (Gens <> nil) or FileExists(Cand[1]) then
      begin
        Aside := ListFiles(Dir, SnapshotName + '.damaged-*');
        i := Aside.Count;
        Aside.Free;
        if i > 0 then
        begin
          AddMessage(Info, 'the snapshot was put aside as damaged and none took its place: refusing to start empty ' +
            '(to begin anew, remove the journals and ' + ExtractFileName(Cand[1]) + ' as well)');
          Exit(slFailed);
        end;
      end;
      Exit(slEmpty);
    end;
    AddMessage(Info, 'journals exist but no snapshot: refusing to rebuild partial data');
    ClearStoreState(St);
    Exit(slFailed);
  end;

  CompactState(St);
  Result := slLoaded;
end;

function StoreLoadFile(const Path: AnsiString; var St: TStoreState; out Info: TStoreLoadInfo): Boolean;
var
  Data: AnsiString;
  Ctx: TApplyCtx;
  G: LongWord;
begin
  ResetInfo(Info);
  ClearStoreState(St);
  Ctx.PMUsed := 0;
  Ctx.CTUsed := 0;
  Result := ReadWholeFile(Path, Data) and LoadSnapshotData(Data, St, Ctx, Info, G);
  if Result then
  begin
    Info.Source := Path;
    Info.SnapshotGen := G;
    Info.SnapshotCreated := HeaderCreated(Data, SNAPSHOT_MAGIC);
    Info.MaxGen := G;
    CompactState(St);
  end
  else
  begin
    ClearStoreState(St);
    if ReadHeaderFormat(Path, SNAPSHOT_MAGIC) > STORE_FORMAT then
    begin
      Info.NewerFormat := True;
      AddMessage(Info, ExtractFileName(Path) + ' was written by a newer ZitroStats: use the newer library');
    end;
  end;
end;

{ ---------------- IO thread ---------------- }

function StoreHighestGen(const Dir, SnapshotName, JournalName: AnsiString): LongWord;
const
  ENDINGS: array[0..2] of AnsiString = ('', '.tmp', '.prev');
var
  Gens: TGenArray;
  Gen: LongWord;
  k: LongInt;
begin
  Result := 0;
  for k := 0 to High(ENDINGS) do
    if ReadHeaderGen(StorePath(Dir, SnapshotName) + ENDINGS[k], SNAPSHOT_MAGIC, Gen) and (Gen > Result) then
      Result := Gen;
  Gens := ListJournalGens(Dir, JournalName);
  for k := 0 to High(Gens) do
    if Gens[k] > Result then
      Result := Gens[k];
end;

constructor TStoreIO.Create(const Dir, SnapshotName, JournalName: AnsiString);
begin
  inherited Create(True);
  FreeOnTerminate := False;
  InitCriticalSection(FLock);
  FWake := RTLEventCreate;
  FDir := Dir;
  FSnapshotName := SnapshotName;
  FJournalName := JournalName;
  try
    EnsureDir(Dir);
    { one server per data directory: a second instance would interleave its journal with ours }
    FLockFile := TFileStream.Create(StorePath(Dir, 'zitrostats.lock'), fmCreate or fmShareExclusive);
    {$IFDEF UNIX}
    { a program started from here (curl) would take the lock along and hold it after a crash of the server }
    fpFcntl(FLockFile.Handle, F_SetFd, 1 { FD_CLOEXEC });
    {$ENDIF}
  except
    on E: Exception do
    begin
      FLockFile := nil;
      FLockError := 'data directory ' + Dir + ' is locked or not writable (' + E.Message + ')';
    end;
  end;
  Start;
end;

destructor TStoreIO.Destroy;
begin
  StopAndWait;
  inherited Destroy;
  FreeAndNil(FLockFile);
  RTLEventDestroy(FWake);
  DoneCriticalSection(FLock);
end;

procedure TStoreIO.StopAndWait;
begin
  if Finished then
    Exit;
  Enqueue(NewJob(sjStop));
  WaitFor;
end;

procedure TStoreIO.Enqueue(const Job: TStoreJob);
begin
  EnterCriticalSection(FLock);
  try
    if FJobCount >= Length(FJobs) then
      SetLength(FJobs, Length(FJobs) * 2 + 16);
    FJobs[FJobCount] := Job;
    Inc(FJobCount);
    Inc(FPendingBytes, Length(Job.Data));
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TStoreIO.PollResult(out R: TStoreResult): Boolean;
var
  i: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    Result := FResultCount > 0;
    if not Result then
      Exit;
    R := FResults[0];
    for i := 1 to FResultCount - 1 do
      FResults[i - 1] := FResults[i];
    Dec(FResultCount);
    FResults[FResultCount].Message := '';
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TStoreIO.PendingBytes: Int64;
begin
  EnterCriticalSection(FLock);
  Result := FPendingBytes;
  LeaveCriticalSection(FLock);
end;

function TStoreIO.Idle: Boolean;
begin
  EnterCriticalSection(FLock);
  Result := (FJobCount = 0) and not FBusy;
  LeaveCriticalSection(FLock);
end;

procedure TStoreIO.Post(Kind: TStoreJobKind; Tag: LongInt; Ok: Boolean; const Msg: AnsiString; Bytes: Int64);
begin
  EnterCriticalSection(FLock);
  try
    { 7.7.0: an answer somebody waits for (a tag: a backup, a restore, an export, the end of a snapshot) is
      never dropped - only untagged notes over 1000 (an engine that has not read them for a long time). The
      end of a manual backup lost here kept the website waiting and refusing the next request. }
    if ((FResultCount >= 1000) and (Tag = 0) and (Kind <> sjSnapshotCommit)) or (FResultCount >= 100000) then
      Exit;
    if FResultCount >= Length(FResults) then
      SetLength(FResults, Length(FResults) * 2 + 8);
    FResults[FResultCount].Kind := Kind;
    FResults[FResultCount].Tag := Tag;
    FResults[FResultCount].Ok := Ok;
    FResults[FResultCount].Bytes := Bytes;
    FResults[FResultCount].Message := Msg;
    Inc(FResultCount);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TStoreIO.Execute;
var
  Batch: array of TStoreJob;
  Count, i: LongInt;
  Stop: Boolean;
begin
  GuardWorkerThread;
  CrashThread(CT_IO);
  Stop := False;
  repeat
    EnterCriticalSection(FLock);
    Batch := FJobs;
    Count := FJobCount;
    FJobs := nil;
    FJobCount := 0;
    FBusy := Count > 0;
    LeaveCriticalSection(FLock);

    if Count = 0 then
    begin
      if Terminated then
        Break;
      RTLEventWaitFor(FWake, 250);
      Continue;
    end;

    for i := 0 to Count - 1 do
    begin
      try
        case Batch[i].Kind of
          sjAppend: DoAppend(Batch[i]);
          sjSnapshotBegin: DoSnapshotBegin(Batch[i]);
          sjSnapshotData: DoSnapshotData(Batch[i]);
          sjSnapshotCommit: DoSnapshotCommit(Batch[i]);
          sjSnapshotAbort: CloseSnapshot(True);
          sjWriteFile:
            if not WriteFileAtomic(Batch[i].Path, Batch[i].Data, Batch[i].Sync) then
              Post(sjWriteFile, Batch[i].Tag, False, 'cannot write ' + Batch[i].Path)
            else if Batch[i].Tag <> 0 then
              { somebody waits for this file (/zs_export) }
              Post(sjWriteFile, Batch[i].Tag, True, Batch[i].Path, Length(Batch[i].Data));
          sjWritePart: DoWritePart(Batch[i]);
          sjNotify:
            Post(sjNotify, Batch[i].Tag, True, '');
          sjAppendText:
            if not AppendToFile(Batch[i].Path, Batch[i].Data) then
              Post(sjAppendText, Batch[i].Tag, False, 'cannot append to ' + Batch[i].Path);
          sjTrimText: DoTrimText(Batch[i]);
          sjPruneBackups: DoPrune(Batch[i]);
          { a file nobody needs any more (a replay of a run that was beaten) }
          sjDeleteFile:
            if FileExists(Batch[i].Path) then
              SysUtils.DeleteFile(Batch[i].Path);
          { a replay an operation removed goes to the trash folder of the backup before it (Data:
            the new path), and back again when that backup is restored; a file that is not there or
            whose new place is taken stays }
          sjMoveFile:
            if FileExists(Batch[i].Path) and not FileExists(Batch[i].Data) then
            begin
              EnsureDir(ExtractFileDir(Batch[i].Data));
              if not RenameFile(Batch[i].Path, Batch[i].Data) then
                Post(sjMoveFile, Batch[i].Tag, False, 'cannot move ' + Batch[i].Path + ' to ' + Batch[i].Data);
            end;
          sjExpireBackups:
            Post(sjExpireBackups, Batch[i].Tag, True, ExpireBackups(Batch[i].Path, Batch[i].Data, Batch[i].Keep, Now));
          sjListBackups:
            Post(sjListBackups, Batch[i].Tag, True, BackupListJson(Batch[i].Path, Batch[i].Keep, Batch[i].Data));
          sjStop: Stop := True;
        end;
      except
        on E: Exception do
          Post(Batch[i].Kind, Batch[i].Tag, False, E.ClassName + ': ' + E.Message);
      end;
      EnterCriticalSection(FLock);
      Dec(FPendingBytes, Length(Batch[i].Data));
      LeaveCriticalSection(FLock);
      Batch[i].Data := '';
    end;
    Batch := nil;
    EnterCriticalSection(FLock);
    FBusy := FJobCount > 0;
    LeaveCriticalSection(FLock);
  until Stop;
  CloseJournal;
  CloseSnapshot(True);
end;

procedure TStoreIO.CloseJournal;
begin
  if FJournal = nil then
    Exit;
  try
    SyncHandle(FJournal.Handle);
  except
  end;
  FreeAndNil(FJournal);
end;

function TStoreIO.OpenJournal(Gen: LongWord): Boolean;
var
  Path, H, Stamp, Old: AnsiString;
  n: LongInt;
begin
  CloseJournal;
  FJournalGen := Gen;
  FJournalBroken := False;
  FJournalKept := False;
  Path := JournalFileName(FDir, FJournalName, Gen);
  try
    if FileExists(Path) then
    begin
      { a journal with this number from an earlier run: never append behind a possibly torn tail,
        and never truncate it either. It is moved aside under a name no file has (a rename onto an
        existing file replaces it on Linux); when it cannot be moved (another program holds it
        open), it stays as it is and this number goes without a journal. }
      Stamp := Path + '.' + FormatDateTime('yyyymmdd-hhnnss', Now);
      Old := Stamp + '.old';
      n := 1;
      while FileExists(Old) do
      begin
        Inc(n);
        Old := Stamp + '-' + IntToStr(n) + '.old';
      end;
      if not RenameFile(Path, Old) then
      begin
        FJournalKept := True;
        raise EInOutError.Create('an older journal with this number cannot be moved aside, it is kept as it is');
      end;
    end;
    { the password checks of the accounts are in it, as in a snapshot: for the owner of the server only }
    FJournal := TFileStream.Create(Path, fmCreate or fmShareDenyWrite, &600);
    H := MakeHeader(JOURNAL_MAGIC, Gen);
    FJournal.WriteBuffer(H[1], Length(H));
    RequireSync(FJournal.Handle);
    SyncParentDirectory(Path);
    Result := True;
  except
    on E: Exception do
    begin
      FreeAndNil(FJournal);
      FJournalBroken := True;
      Post(sjAppend, 0, False, 'cannot create journal ' + Path + ': ' + E.Message);
      Result := False;
    end;
  end;
end;

procedure TStoreIO.CloseSnapshot(DeleteFile: Boolean);
begin
  if FSnap = nil then
    Exit;
  FreeAndNil(FSnap);
  if DeleteFile then
    SysUtils.DeleteFile(StorePath(FDir, FSnapshotName) + '.tmp');
end;

procedure TStoreIO.DeleteJournalsBelow(Gen: LongWord);
var
  Gens: TGenArray;
  i: LongInt;
begin
  Gens := ListJournalGens(FDir, FJournalName);
  for i := 0 to High(Gens) do
    if (Gens[i] < Gen) and (Gens[i] <> FJournalGen) then
      SysUtils.DeleteFile(JournalFileName(FDir, FJournalName, Gens[i]));
end;

procedure TStoreIO.DoAppend(const Job: TStoreJob);
begin
  if Job.Data = '' then
    Exit;
  if (FJournal = nil) or (FJournalGen <> Job.Gen) then
  begin
    if (FJournal = nil) and FJournalBroken and (FJournalGen = Job.Gen) then
    begin
      Post(sjAppend, Job.Tag, False, Format('journal %d unavailable, changes wait for the next snapshot', [Int64(Job.Gen)]));
      Exit;
    end;
    if not OpenJournal(Job.Gen) then
      Exit;
  end;
  try
    FJournal.WriteBuffer(Job.Data[1], Length(Job.Data));
    RequireSync(FJournal.Handle);
  except
    on E: Exception do
    begin
      CloseJournal;
      FJournalBroken := True;
      Post(sjAppend, Job.Tag, False, 'journal write failed: ' + E.Message);
      Exit;
    end;
  end;
  if Job.Tag <> 0 then
    Post(sjAppend, Job.Tag, True, '', Length(Job.Data));
end;

procedure TStoreIO.DoSnapshotBegin(const Job: TStoreJob);
var
  H: AnsiString;
begin
  { switch the journal first: every change queued after this job belongs to the new generation }
  OpenJournal(Job.Gen);
  CloseSnapshot(True);
  FSnapGen := Job.Gen;
  FSnapFailed := False;
  { the next start would replay that older journal over this snapshot: the snapshot waits for the
    next number (the commit reports it as not written) }
  if FJournalKept then
  begin
    FSnapFailed := True;
    Exit;
  end;
  try
    FSnap := TFileStream.Create(StorePath(FDir, FSnapshotName) + '.tmp', fmCreate, &600);
    H := MakeHeader(SNAPSHOT_MAGIC, Job.Gen);
    FSnap.WriteBuffer(H[1], Length(H));
  except
    on E: Exception do
    begin
      FreeAndNil(FSnap);
      FSnapFailed := True;
      Post(sjSnapshotBegin, Job.Tag, False, 'cannot create snapshot: ' + E.Message);
    end;
  end;
end;

procedure TStoreIO.DoSnapshotData(const Job: TStoreJob);
begin
  if (FSnap = nil) or FSnapFailed or (Job.Data = '') then
    Exit;
  try
    FSnap.WriteBuffer(Job.Data[1], Length(Job.Data));
  except
    on E: Exception do
    begin
      FSnapFailed := True;
      CloseSnapshot(True);
      Post(sjSnapshotData, Job.Tag, False, 'snapshot write failed: ' + E.Message);
    end;
  end;
end;

procedure TStoreIO.DoSnapshotCommit(const Job: TStoreJob);
var
  Main: AnsiString;
  PrevGen: LongWord;
  Size: Int64;
begin
  if (FSnap = nil) or FSnapFailed or FJournalBroken or (FSnapGen <> Job.Gen) then
  begin
    CloseSnapshot(True);
    Post(sjSnapshotCommit, Job.Tag, False, 'snapshot was not written completely');
    Exit;
  end;
  Main := StorePath(FDir, FSnapshotName);
  try
    FSnap.WriteBuffer(Job.Data[1], Length(Job.Data));
    RequireSync(FSnap.Handle);
    Size := FSnap.Size;
  except
    on E: Exception do
    begin
      CloseSnapshot(True);
      Post(sjSnapshotCommit, Job.Tag, False, 'snapshot write failed: ' + E.Message);
      Exit;
    end;
  end;
  FreeAndNil(FSnap);

  if FileExists(Main) and not ReplaceFile(Main, Main + '.prev') then
  begin
    Post(sjSnapshotCommit, Job.Tag, False, 'cannot preserve the previous snapshot ' + Main);
    Exit;
  end;
  if not ReplaceFile(Main + '.tmp', Main) then
  begin
    Post(sjSnapshotCommit, Job.Tag, False, 'cannot replace ' + Main);
    Exit;
  end;
  { Keep the journals required to recover the preserved snapshot. }
  if not ReadHeaderGen(Main + '.prev', SNAPSHOT_MAGIC, PrevGen) then
    PrevGen := Job.Gen;
  DeleteJournalsBelow(PrevGen);

  if Job.Path <> '' then
  begin
    if not WriteBackup(Main, Job.Gen, Job.Data, Job.Path) then
    begin
      Post(sjSnapshotCommit, Job.Tag, False, 'snapshot saved, but backup ' + Job.Path + ' failed');
      Exit;
    end;
    Post(sjSnapshotCommit, Job.Tag, True, Job.Path, Size);
  end
  else
    Post(sjSnapshotCommit, Job.Tag, True, '', Size);
end;

function TStoreIO.WriteBackup(const Main: AnsiString; Gen: LongWord; const EndRecord, Dest: AnsiString): Boolean;
var
  FOut, FIn: TFileStream;
  Journal, Tmp: AnsiString;
  Ofs, PO, PLen, Rc: LongInt;
  RT: Byte;
  JGen: LongWord;
begin
  Result := False;
  Tmp := Dest + '.tmp';
  try
    EnsureDir(ExtractFileDir(Dest));
    FOut := TFileStream.Create(Tmp, fmCreate);
    try
      {$IFDEF UNIX}
      { 7.5.0: a backup holds the password checks of the accounts: for the owner of the server only
        (set on the new, still empty file: the BaseUnix of FPC 3.2.2 has no fpFChmod) }
      fpChmod(Tmp, &600);
      {$ENDIF}
      FIn := TFileStream.Create(Main, fmOpenRead or fmShareDenyNone);
      try
        if FIn.Size - Length(EndRecord) > 0 then
          FOut.CopyFrom(FIn, FIn.Size - Length(EndRecord));
      finally
        FIn.Free;
      end;
      { changes made while the snapshot was being encoded are in the journal of its generation }
      if not ReadWholeFile(JournalFileName(FDir, FJournalName, Gen), Journal) or
         not ParseHeader(Journal, JOURNAL_MAGIC, JGen) or (JGen <> Gen) then
        raise EInOutError.Create('cannot read journal for backup');
      Ofs := STORE_HEADER_SIZE;
      repeat
        Rc := NextRecord(Journal, Ofs, RT, PO, PLen);
      until Rc <= 0;
      if Rc < 0 then
        raise EInOutError.Create('incomplete journal for backup');
      if Ofs > STORE_HEADER_SIZE then
        FOut.WriteBuffer(Journal[STORE_HEADER_SIZE + 1], Ofs - STORE_HEADER_SIZE);
      FOut.WriteBuffer(EndRecord[1], Length(EndRecord));
      RequireSync(FOut.Handle);
    finally
      FOut.Free;
    end;
    Result := ReplaceFile(Tmp, Dest);
  except
    Result := False;
  end;
  if not Result then
    SysUtils.DeleteFile(Tmp);
end;

procedure TStoreIO.DoPrune(const Job: TStoreJob);
const
  AUTO_SUFFIX = '-auto.zsdb';
var
  L: TStringList;
  i: LongInt;
begin
  if Job.Keep <= 0 then
    Exit;
  L := ListBackups(Job.Path);
  try
    { only automatic backups rotate; manual and pre-operation backups stay until an admin deletes them }
    for i := L.Count - 1 downto 0 do
      if LowerCase(Copy(L[i], Length(L[i]) - Length(AUTO_SUFFIX) + 1, MaxInt)) <> AUTO_SUFFIX then
        L.Delete(i);
    for i := 0 to L.Count - Job.Keep - 1 do
      SysUtils.DeleteFile(StorePath(Job.Path, L[i]));
  finally
    L.Free;
  end;
end;

procedure TStoreIO.DoTrimText(const Job: TStoreJob);
var
  Old, Kept: AnsiString;
  At, Stop: LongInt;
begin
  if not FileExists(Job.Path) then
    Exit;
  if not ReadWholeFile(Job.Path, Old) then
  begin
    Post(sjTrimText, Job.Tag, False, 'cannot read ' + Job.Path);
    Exit;
  end;
  Kept := '';
  At := 1;
  while At <= Length(Old) do
  begin
    Stop := At;
    while (Stop < Length(Old)) and (Old[Stop] <> #10) do
      Inc(Stop);
    if Copy(Old, At, Length(Job.Data)) >= Job.Data then
      Kept := Kept + Copy(Old, At, Stop - At + 1);
    At := Stop + 1;
  end;
  if (Length(Kept) < Length(Old)) and not WriteFileAtomic(Job.Path, Kept, False) then
    Post(sjTrimText, Job.Tag, False, 'cannot write ' + Job.Path);
end;

procedure TStoreIO.DoWritePart(const Job: TStoreJob);
var
  Tmp: AnsiString;
  F: TFileStream;
begin
  Tmp := Job.Path + '.part';
  if Job.Keep and PART_FIRST <> 0 then
  begin
    FPartPath := Job.Path;
    FPartBytes := 0;
  end
  else if FPartPath <> Job.Path then
    Exit; { an earlier part failed (and said so), or the first one never came }
  try
    EnsureDir(ExtractFileDir(Job.Path));
    if Job.Keep and PART_FIRST <> 0 then
      F := TFileStream.Create(Tmp, fmCreate)
    else
    begin
      F := TFileStream.Create(Tmp, fmOpenWrite or fmShareDenyWrite);
      F.Seek(0, soEnd);
    end;
    try
      if Job.Data <> '' then
        F.WriteBuffer(Job.Data[1], Length(Job.Data));
    finally
      F.Free;
    end;
    Inc(FPartBytes, Length(Job.Data));
    if Job.Keep and PART_LAST <> 0 then
    begin
      FPartPath := '';
      if not ReplaceFile(Tmp, Job.Path) then
        raise EInOutError.Create('cannot replace the file');
      if Job.Tag <> 0 then
        { somebody waits for this file (/zs_export) }
        Post(sjWriteFile, Job.Tag, True, Job.Path, FPartBytes);
    end;
  except
    FPartPath := '';
    SysUtils.DeleteFile(Tmp);
    Post(sjWriteFile, Job.Tag, False, 'cannot write ' + Job.Path);
  end;
end;

{ ---------------- writer ---------------- }

constructor TStoreWriter.Create(IO: TStoreIO; LastGen: LongWord; JournalBytes: Int64);
begin
  inherited Create;
  FIO := IO;
  FGen := LastGen + 1;
  if JournalBytes > 0 then
    FJournalBytes := JournalBytes;
end;

procedure TStoreWriter.JournalFrame(RecType: Byte; const Payload: AnsiString);
begin
  AppendFrame(FJBuf, FJLen, RecType, Payload);
  if FJLen >= JOURNAL_PORTION then
    PushJournal;
end;

procedure TStoreWriter.JournalProfile(const P: TPlayerProfile);
begin
  JournalFrame(REC_PROFILE, EncodeProfile(P));
end;

procedure TStoreWriter.JournalMap(const M: TMapProfile);
begin
  JournalFrame(REC_MAP, EncodeMap(M));
end;

procedure TStoreWriter.JournalServer(const S: TServerRecords);
begin
  JournalFrame(REC_SERVER, EncodeServer(S));
end;

procedure TStoreWriter.JournalSeason(const A: TSeasonArchive);
begin
  JournalFrame(REC_SEASON, EncodeSeason(A));
end;

procedure TStoreWriter.JournalDeleteProfile(Id: LongInt);
var
  S: AnsiString;
begin
  SetLength(S, 4);
  Move(Id, S[1], 4);
  JournalFrame(REC_DEL_PROFILE, S);
end;

procedure TStoreWriter.JournalDeleteSeason(Id: LongInt);
var
  S: AnsiString;
begin
  SetLength(S, 4);
  Move(Id, S[1], 4);
  JournalFrame(REC_DEL_SEASON, S);
end;

procedure TStoreWriter.JournalPlayerMap(const R: TPlayerMapStats);
begin
  JournalFrame(REC_PLAYERMAP, EncodePlayerMap(R));
end;

procedure TStoreWriter.JournalDeletePlayerMap(AccountId: LongInt; const MapName: AnsiString);
var
  S: AnsiString;
begin
  SetLength(S, 4 + Length(MapName));
  Move(AccountId, S[1], 4);
  if MapName <> '' then
    Move(MapName[1], S[5], Length(MapName));
  JournalFrame(REC_DEL_PLAYERMAP, S);
end;

procedure TStoreWriter.JournalClimbTime(const R: TClimbTime);
begin
  JournalFrame(REC_CLIMB_TIME, EncodeClimbTime(R));
end;

procedure TStoreWriter.JournalDeleteClimbTime(AccountId, Mode: LongInt; const MapName: AnsiString);
begin
  JournalFrame(REC_DEL_CLIMB_TIME, EncodeClimbKey(AccountId, Mode, MapName));
end;

procedure TStoreWriter.JournalClimbRun(const R: TClimbRunRec);
begin
  JournalFrame(REC_CLIMB_RUN, EncodeClimbRun(R));
end;

procedure TStoreWriter.JournalDeleteClimbRun(RunId: LongInt);
var
  S: AnsiString;
begin
  SetLength(S, 4);
  Move(RunId, S[1], 4);
  JournalFrame(REC_DEL_CLIMB_RUN, S);
end;

procedure TStoreWriter.PushJournal;
var
  Job: TStoreJob;
begin
  if FJLen = 0 then
    Exit;
  Job := NewJob(sjAppend, FGen);
  Job.Data := Copy(FJBuf, 1, FJLen);
  { the records leave the buffer only once the IO thread has them: a hand-over that fails (no
    memory) keeps them for the next try }
  if Assigned(JournalSink) then
  begin
    JournalSink(Job.Data);
    if FSnapActive then
    begin
      PushSnapshotChunk;
      Job.Kind := sjSnapshotData;
      FIO.Enqueue(Job);
    end;
  end
  else
    FIO.Enqueue(Job);
  Inc(FJournalBytes, FJLen);
  FJLen := 0;
end;

procedure TStoreWriter.Flush;
begin
  if FJLen = 0 then
    Exit;
  PushJournal;
  if Length(FJBuf) > 4 * 1024 * 1024 then
    SetLength(FJBuf, 65536);
end;

procedure TStoreWriter.BeginSnapshot(ProfileCount, MapCount, SeasonCount: LongInt);
var
  Meta: array[0..3] of LongWord;
  S: AnsiString;
begin
  if FSnapActive then
    AbortSnapshot;
  Flush;
  Inc(FGen);
  FIO.Enqueue(NewJob(sjSnapshotBegin, FGen));
  FSnapActive := True;
  FSnapRecords := 0;
  FJournalBytes := 0;
  FSLen := 0;
  Meta[0] := ProfileCount;
  Meta[1] := MapCount;
  Meta[2] := SeasonCount;
  Meta[3] := 0;
  SetLength(S, SizeOf(Meta));
  Move(Meta, S[1], SizeOf(Meta));
  AppendFrame(FSBuf, FSLen, REC_META, S);
end;

procedure TStoreWriter.PushSnapshotChunk;
var
  Job: TStoreJob;
begin
  if FSLen = 0 then
    Exit;
  Job := NewJob(sjSnapshotData, FGen);
  Job.Data := Copy(FSBuf, 1, FSLen);
  FSLen := 0;
  FIO.Enqueue(Job);
end;

procedure TStoreWriter.SnapshotProfile(const P: TPlayerProfile);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_PROFILE, EncodeProfile(P));
  Inc(FSnapRecords);
  if FSLen >= SNAPSHOT_CHUNK then
    PushSnapshotChunk;
end;

procedure TStoreWriter.SnapshotMap(const M: TMapProfile);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_MAP, EncodeMap(M));
  Inc(FSnapRecords);
  if FSLen >= SNAPSHOT_CHUNK then
    PushSnapshotChunk;
end;

procedure TStoreWriter.SnapshotServer(const S: TServerRecords);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_SERVER, EncodeServer(S));
  Inc(FSnapRecords);
end;

procedure TStoreWriter.SnapshotSeason(const A: TSeasonArchive);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_SEASON, EncodeSeason(A));
  Inc(FSnapRecords);
  if FSLen >= SNAPSHOT_CHUNK then
    PushSnapshotChunk;
end;

procedure TStoreWriter.SnapshotPlayerMap(const R: TPlayerMapStats);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_PLAYERMAP, EncodePlayerMap(R));
  Inc(FSnapRecords);
  if FSLen >= SNAPSHOT_CHUNK then
    PushSnapshotChunk;
end;

procedure TStoreWriter.SnapshotClimbTime(const R: TClimbTime);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_CLIMB_TIME, EncodeClimbTime(R));
  Inc(FSnapRecords);
  if FSLen >= SNAPSHOT_CHUNK then
    PushSnapshotChunk;
end;

procedure TStoreWriter.SnapshotClimbRun(const R: TClimbRunRec);
begin
  if not FSnapActive then
    Exit;
  AppendFrame(FSBuf, FSLen, REC_CLIMB_RUN, EncodeClimbRun(R));
  Inc(FSnapRecords);
  if FSLen >= SNAPSHOT_CHUNK then
    PushSnapshotChunk;
end;

procedure TStoreWriter.CommitSnapshot(Tag: LongInt; const BackupPath: AnsiString);
var
  Job: TStoreJob;
  Counts: array[0..1] of LongWord;
  S: AnsiString;
begin
  if not FSnapActive then
    Exit;
  PushSnapshotChunk;
  Counts[0] := FSnapRecords;
  Counts[1] := 0;
  SetLength(S, SizeOf(Counts));
  Move(Counts, S[1], SizeOf(Counts));
  Job := NewJob(sjSnapshotCommit, FGen, Tag);
  Job.Data := FrameRecord(REC_END, S);
  Job.Path := BackupPath;
  FIO.Enqueue(Job);
  FSnapActive := False;
  if Length(FSBuf) > 4 * 1024 * 1024 then
    SetLength(FSBuf, 0);
end;

procedure TStoreWriter.AbortSnapshot;
begin
  if not FSnapActive then
    Exit;
  FSLen := 0;
  FSnapActive := False;
  FIO.Enqueue(NewJob(sjSnapshotAbort, FGen));
end;

end.
