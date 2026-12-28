unit zs_fightlog;

{ 7.12.0 (KL-13 ... KL-17): the fight log - every death of a human by a human, as !lastfight shows it
  (zs_fight), kept in the website's database for up to [FightLog] KeepDays and at most MaxSizeMB.

  The way of a fight:
  - engine thread (zs_engine_fight.inc): the record of a death closes (also when the victim leaves, when
    the server's tick counter starts again and when the library stops); FlWanted decides whether it goes
    to the log, FlPack makes its row - the summary in columns, the details in a binary block (below) -
    and TFightQueue.Add gives it the next number and puts it on the list of fights to write (at most
    FL_QUEUE_MAX: when it is full, the oldest fight not sent yet goes and is counted as lost);
  - mirror thread (zs_mysql, after every pass of the statistics): TFightWriter.Pass takes portions of up to
    FL_SEND_MAX fights that are ready (more of them within a second while fights wait), writes each with one
    INSERT and corrects the counters of the server
    in zs_fight_state in the same transaction; after the COMMIT they leave the list. A row the database
    refuses (its content) is left out, counted as lost and said once, so one fight never holds the others
    back. Then the oldest fights go while the log is over its budget or older than KeepDays, and the
    operations on accounts (merges, resets, a restore) are carried out in small portions.

  Numbers. fight_id = Base + Seq: the engine gives Seq once, when the fight closes; the mirror thread
  sets Base the first time it reads the table in this run of the library - the larger of MAX(fight_id)
  and zs_fight_state.newest_id -, so the numbers of a server only grow, also after a crash and after a
  table that came back empty. When the answer to a COMMIT was lost, the next connection reads
  MAX(fight_id) and takes the fights up to it off the list: nothing twice, nothing skipped. An operation
  on accounts takes a number of its own that no fight has: it covers the fights below it, and its place
  among the numbers orders it against the fights and the other operations (the website follows the rows
  of zs_fight_accounts by it).

  With Engine = mysql (one database for every server) a new account gets its final number from the
  database a moment later (ChangeProfileId): a fight waits while one of its accounts is not confirmed yet
  (an empty SyncBase), at most FL_HOLD_MS, and then goes with that player as one without an account.
  Engine = mirror and mysql-primary number their accounts themselves: those numbers are final at once.

  The size. Neither the file of the table (it never shrinks) nor information_schema (an estimate) tells
  what the log takes; it counts what it wrote: used = SUM(bytes) + fights * FL_ROW_COST, kept under
  MaxSizeMB * FL_BUDGET_SHARE - the rest covers the pages, their free space and the indexes (KL-22
  measured it). A smaller MaxSizeMB or KeepDays deletes the oldest fights at the next pass, for good; the
  space they leave is used by the next fights and is not given back to the disk (OPTIMIZE TABLE
  zs_fights does that, by hand, and needs free space as large as the table).

  detail, format FL_FORMAT = 1 (numbers little-endian, texts UTF-8):
    header (10 bytes): ver u8 = 1, flags u8 (1 = more than 16 players took part), n_part u8, n_ev u8,
      before_s u8, after_s u8, from_dt i16, end_dt i16 (ticks from the death, 60 a second)
    player (n_part times; 0 = the victim, 1 = the killer, then the players with an assist and the others
      in the order they come): account i32 (0 = none), flags u8 (1 bot, 2 of the victim's team, 4 the
      killer, 8 an assist), name_len u8, name
    event (n_ev times, oldest first), a hit or a kill (26 bytes): kind u8 (1 hit the victim, 2 the victim
      hit, 3 the victim killed), who u8 (the player; 254 = a player past the 16th, 255 = none), dt i16,
      span u16 (ticks from the first to the last hit of the entry), count u16, weapon u8 (Soldat's number,
      255 = fists; 254 = no weapon), flags u8 (LFF_* of zs_fight), last_zone u8 (0 head, 1 body, 2 legs,
      3 unknown; 255 = none), zones 4 x u8 (the hits on the head, body, legs, unknown), damage u16
      (tenths), health u16 (tenths of the health before the first hit, 0 = unknown), dist u16 (pixels from
      where the shot was fired, 65535 = unknown), flight u16 (ms, 65535 = unknown), speed u16 (tenths of
      m/s of the one who was hit, 65535 = unknown), dodge u8 (LfDodgeClass; 0 for a kill)
    event, a note (8 bytes + text): kind u8 = 4, text_len u8, dt i16, points i32, text }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util, zs_fight, zs_config, mysqlwire;

const
  FL_FORMAT = 1;
  FL_MAX_PART = 16;
  FL_DETAIL_MAX = 4096;           { detail is VARBINARY(4096) }
  FL_QUEUE_MAX = 2000;            { fights waiting for the database }
  FL_SEND_MAX = 200;              { fights one pass writes }
  FL_HOLD_MS = 10 * 60 * 1000;    { the longest wait for an account the shared database has not confirmed }
  { the bytes a row takes besides its detail: the columns, the record's own, the part of a page it leaves
    free and its two index entries - measured (KL-22): about 370 for a detail of 680 bytes }
  FL_ROW_COST = 400;
  FL_BUDGET_SHARE = 0.70;         { of MaxSizeMB the counted bytes may fill }
  FL_CLEAN_MAX = 500;             { fights one pass deletes for the size or the age }
  FL_JOB_ROWS = 1000;             { rows one statement of an operation on accounts changes }
  FL_RESET_RANGE = 5000;          { numbers one statement of a reset deletes }
  FL_FINAL_MS = 3000;             { the last try to write at the stop }

  { kinds of events in detail }
  FLE_TAKEN = 1;
  FLE_DEALT = 2;
  FLE_KILL = 3;
  FLE_NOTE = 4;
  FL_WHO_OTHER = 254;
  FL_WHO_NONE = 255;
  FL_WEAPON_NONE = 254;
  FL_ZONE_NONE = 255;
  FL_UNKNOWN16 = 65535;
  { flags of the players in detail }
  FLP_BOT = 1;
  FLP_MATE = 2;
  FLP_KILLER = 4;
  FLP_ASSIST = 8;
  { flags of the header }
  FLH_MORE_PLAYERS = 1;
  { zs_fights.flags }
  FLF_COUNTED = 1;
  FLF_AFTER = 2;
  FLF_DIST_EST = 4;
  FLF_ZONE_EST = 8;
  FLF_VEST = 16;
  FLF_BOTS = 32;
  { operations on accounts (TZSEngine.FightLogOp) }
  FLOP_MERGE = 1;      { the account First was merged into NewId }
  FLOP_DETACH = 2;     { the accounts First to Last lose their fights so far (NewId 0) }
  FLOP_RESET = 3;      { every fight of the server so far is deleted }
  { FlUnpack }
  FLU_OK = 0;
  FLU_BROKEN = 1;
  FLU_VERSION = 2;

type
  { one fight on its way to zs_fights; the texts are UTF-8 }
  TFightRow = record
    Seq: Int64;
    QueuedMs: Int64;
    Ready: Boolean;           { every account is final: it may go }
    Tried: Boolean;           { the mirror thread sent it at least once }
    AtTime: TDateTime;
    MapName, VictimName, KillerName: AnsiString;
    VictimId, KillerId: LongInt;
    Kind, Weapon, Flags, Zone, DistPx, FlightMs, Dodge, Lost, Gained, Assists, Events, Missed: LongInt;
    LifeMs: Int64;
    Detail: AnsiString;
    NPart: LongInt;
    PartAt: array[0..FL_MAX_PART - 1] of LongInt;   { where the account of each player is in Detail (1-based) }
  end;
  PFightRow = ^TFightRow;
  TFightRows = array of TFightRow;

  TFightOp = record
    Kind, FirstId, LastId, NewId: LongInt;
    Seq: Int64;
  end;

  { what the mirror thread read of zs_fight_state at its last pass, and the list }
  TFightStatus = record
    Known: Boolean;
    Fights, Bytes, Lost, NewestId: Int64;
    OldestAt, NewestAt: TDateTime;
    Waiting, Held: LongInt;     { on the list; of them waiting for an account }
    LostRun: Int64;             { lost in this run: a full list, rows the database refused, the stop }
  end;

  { the decoded detail (FlUnpack): the reference for the website's decoder }
  TFlPlayer = record
    Account: LongInt;
    Flags: LongInt;
    Name: AnsiString;
  end;
  TFlEvent = record
    Kind, Who, Dt, Span, Count, Weapon, Flags, LastZone: LongInt;
    Zones: array[0..3] of LongInt;
    Damage, Health, Dist, Flight, Speed, Dodge: LongInt;
    Points: LongInt;
    Text: AnsiString;
  end;
  TFlDetail = record
    Ver, Flags, BeforeS, AfterS, FromDt, EndDt: LongInt;
    Players: array of TFlPlayer;
    Events: array of TFlEvent;
  end;

  { Confirm(Ctx, Id): the account has its final number (engine thread) }
  TFlConfirm = function(Ctx: Pointer; Id: LongInt): Boolean;

  { The fights waiting for the database and the operations on accounts, shared by the engine thread
    (Add, Renumber, Settle, AddOp) and the mirror thread (the rest), under a short lock of its own; no
    other lock is taken while it is held (Settle's Confirm reads the engine's own data). }
  TFightQueue = class
  private
    FLock: TRTLCriticalSection;
    FRing: array of TFightRow;
    FHead, FCount: LongInt;
    FSeq: Int64;
    FBase: Int64;
    FLostNew, FLostRun: Int64;
    FOps: array of TFightOp;
    FStatus: TFightStatus;
    FChecked: Boolean;
    function Item(k: LongInt): PFightRow;
    procedure DropFront;
  public
    constructor Create;
    destructor Destroy; override;
    { engine thread: a new fight (Hold: an account may still change its number); Seq is given here }
    procedure Add(var Row: TFightRow; Hold: Boolean; NowMs: Int64);
    { the accounts FirstId to LastId become NewId (0 = none) in every fight on the list }
    procedure Renumber(FirstId, LastId, NewId: LongInt);
    { the fights that waited for their accounts: ready when they are all confirmed, or after FL_HOLD_MS
      with the ones still not confirmed as players without an account }
    procedure Settle(NowMs: Int64; Confirm: TFlConfirm; Ctx: Pointer);
    procedure AddOp(Kind, FirstId, LastId, NewId: LongInt);
    procedure AddLost(N: Int64);
    function Status: TFightStatus;
    function Count: LongInt;
    function Snapshot: TFightRows;
    { mirror thread }
    function Base: Int64;
    { a connection read MAX(fight_id) and newest_id: the first time Base is set; later the fights sent
      before and found in the table leave the list (Removed), and a list that would reuse numbers of the
      table is moved past them (Rebased) }
    procedure Reconcile(MaxId, NewestId: Int64; out Removed: LongInt; out Rebased: Boolean);
    function Take(MaxRows: LongInt; MaxBytes: Int64; out Rows: TFightRows): LongInt;
    procedure Written(UptoSeq: Int64);
    function TakeLost: Int64;
    procedure ReturnLost(N: Int64);
    function NextOp(out Op: TFightOp): Boolean;
    procedure OpDone;
    procedure DropOps;
    function HasOps: Boolean;
    { the operations waiting, with their accounts, for a log }
    function OpsText: AnsiString;
    procedure Publish(const S: TFightStatus);
    { True once in a run: the counters are compared with the table }
    function TakeCheck: Boolean;
  end;

  { The SQL of the fight log, run by the mirror thread on its connection. }
  TFightWriter = class
  private
    FQ: TFightQueue;
    FSid: AnsiString;
    FStarted, FTable, FJobs: Boolean;
    FLastActive: LongInt;
    FLastKeep, FLastLimit: LongInt;
    FPortions: LongInt;
    { the operation on accounts a pass left in the middle, and its column (0 victim_id, 1 killer_id) }
    FAccFirst, FAccCol: LongInt;
    FAccUpto: Int64;
    procedure Say(const Msg: AnsiString);
    procedure Start(C: TMyConnection; Active: Boolean);
    procedure Recount(C: TMyConnection);
    procedure CheckCounters(C: TMyConnection);
    procedure MarkState(C: TMyConnection; Active: Boolean; KeepDays, MaxSizeMB: LongInt);
    function WriteFights(C: TMyConnection; MaxPacket: Int64; KeepDays, MaxSizeMB: LongInt; Active: Boolean): LongInt;
    procedure ReadOldest(C: TMyConnection; var NextId: Int64; var NextAt: AnsiString);
    procedure StoredLimits(C: TMyConnection; out KeepDays, MaxSizeMB: LongInt);
    procedure Clean(C: TMyConnection; KeepDays: LongInt; Budget: Int64);
    procedure SaveOps(C: TMyConnection);
    function RunReset(C: TMyConnection; UntilMs: Int64): Boolean;
    function RunAccounts(C: TMyConnection; UntilMs: Int64): Boolean;
    function PortionDue(UntilMs: Int64): Boolean;
    procedure ReadStatus(C: TMyConnection);
  public
    Messages: TStringList;
    { tests: at most this many statements of the operations in one pass (0 = only the time limit); fail
      once right after the next COMMIT of fights, as a connection that broke before its answer; a budget
      in bytes instead of MaxSizeMB * FL_BUDGET_SHARE }
    PortionLimit: LongInt;
    FailAfterCommit: Boolean;
    BudgetBytes: Int64;
    constructor Create(Q: TFightQueue; ServerId: LongInt);
    destructor Destroy; override;
    { a new connection: the next pass reads the table again }
    procedure Reset;
    { one pass: Active = [FightLog] on (writes and cleans); without it the fights still waiting from before (AFL-02),
      what the operations on accounts need and the limits the log last recorded with, when the tables are there.
      KeepDays 0: nothing is deleted by age or size }
    procedure Pass(C: TMyConnection; Active: Boolean; KeepDays, MaxSizeMB: LongInt; MaxPacket: Int64);
    { the stop: what is ready, until UntilMs (MonoMs), then the rows of the operations waiting }
    procedure Final(C: TMyConnection; Active: Boolean; KeepDays, MaxSizeMB: LongInt; MaxPacket: Int64; UntilMs: Int64);
  end;

const
  FIGHT_COLS: array[0..22] of AnsiString = (
    'server_id INT NOT NULL', 'fight_id BIGINT NOT NULL', 'at_time DATETIME NOT NULL',
    'map_name VARCHAR(40) NOT NULL DEFAULT ''''', 'victim_id INT NOT NULL DEFAULT 0',
    'victim_name VARCHAR(24) NOT NULL DEFAULT ''''', 'killer_id INT NOT NULL DEFAULT 0',
    'killer_name VARCHAR(24) NOT NULL DEFAULT ''''', 'kind TINYINT NOT NULL', 'weapon SMALLINT NOT NULL DEFAULT -1',
    'flags SMALLINT UNSIGNED NOT NULL DEFAULT 0', 'zone TINYINT NOT NULL DEFAULT -1',
    'dist_px SMALLINT UNSIGNED NOT NULL DEFAULT 65535', 'flight_ms SMALLINT UNSIGNED NOT NULL DEFAULT 65535',
    'dodge TINYINT UNSIGNED NOT NULL DEFAULT 0', 'lost INT NOT NULL DEFAULT 0', 'gained INT NOT NULL DEFAULT 0',
    'assists TINYINT UNSIGNED NOT NULL DEFAULT 0', 'life_ms INT UNSIGNED NOT NULL DEFAULT 0',
    'events TINYINT UNSIGNED NOT NULL DEFAULT 0', 'missed TINYINT UNSIGNED NOT NULL DEFAULT 0',
    'bytes SMALLINT UNSIGNED NOT NULL DEFAULT 0', 'detail VARBINARY(4096) NOT NULL');
  FIGHT_KEYS = 'PRIMARY KEY (server_id, fight_id), KEY idx_victim (server_id, victim_id, fight_id), ' +
    'KEY idx_killer (server_id, killer_id, fight_id)';
  FIGHT_STATE_COLS: array[0..12] of AnsiString = (
    'server_id INT NOT NULL', 'enabled TINYINT NOT NULL DEFAULT 0', 'fights BIGINT NOT NULL DEFAULT 0',
    'bytes BIGINT NOT NULL DEFAULT 0', 'oldest_id BIGINT NOT NULL DEFAULT 0', 'oldest_at DATETIME NULL',
    'newest_id BIGINT NOT NULL DEFAULT 0', 'newest_at DATETIME NULL', 'lost BIGINT NOT NULL DEFAULT 0',
    'keep_days INT NOT NULL DEFAULT 0', 'limit_mb INT NOT NULL DEFAULT 0', 'reset_upto BIGINT NOT NULL DEFAULT 0',
    'updated_at DATETIME NOT NULL');
  FIGHT_STATE_KEYS = 'PRIMARY KEY (server_id)';
  FIGHT_ACC_COLS: array[0..7] of AnsiString = (
    'server_id INT NOT NULL', 'first_id INT NOT NULL', 'last_id INT NOT NULL', 'upto_fight BIGINT NOT NULL',
    'new_id INT NOT NULL DEFAULT 0', 'hide_name TINYINT NOT NULL DEFAULT 0', 'done TINYINT NOT NULL DEFAULT 0',
    'at_time DATETIME NOT NULL');
  FIGHT_ACC_KEYS = 'PRIMARY KEY (server_id, first_id, upto_fight)';

{ [FightLog] works on this server: Enabled, the copy to SQL, not a climb server that counts no fights }
function FlServerOn(const C: TZSConfig): Boolean;
{ why [FightLog] Enabled = 1 does nothing on this server ('' when it works) }
function FlOffReason(const C: TZSConfig): AnsiString;
{ the server may have fights in the database: the operations on accounts reach them (also with the log off) }
function FlOpsOn(const C: TZSConfig): Boolean;
{ the KeepDays the mirror thread deletes by: 0 = deleting paused (a value of [FightLog] is wrong) }
function FlKeepDays(const C: TZSConfig): LongInt;
{ the record of a closed death goes to the log (the gate of 9.4, points 3-5): a death by an enemy, by a
  killer who left when the hit that killed tells who it was, by a teammate with TeamKills; never his own,
  the world's or the server's; a human killer; with OnlyCounted only a death the statistics counted }
function FlWanted(const R: TLfRecord; TeamKills, OnlyCounted: Boolean): Boolean;
{ the row of a closed record: the summary and detail; the names, the map and the notes from Codepage to
  UTF-8; Before/AfterSeconds of [LastFight] go into the header }
procedure FlPack(const R: TLfRecord; Codepage, BeforeSeconds, AfterSeconds: LongInt; out Row: TFightRow);
{ detail as the website reads it: FLU_OK, FLU_BROKEN (cut or damaged), FLU_VERSION (a newer format) }
function FlUnpack(const Data: AnsiString; out D: TFlDetail): LongInt;
{ the account of player P of a row }
function FlRowAccount(const Row: TFightRow; P: LongInt): LongInt;
{ the values of one row for INSERT INTO zs_fights (the columns of FL_INSERT_COLS) }
function FlRowValues(const Row: TFightRow; const Sid: AnsiString; FightId: Int64): AnsiString;

const
  FL_INSERT_COLS = 'server_id, fight_id, at_time, map_name, victim_id, victim_name, killer_id, killer_name, kind, ' +
    'weapon, flags, zone, dist_px, flight_ms, dodge, lost, gained, assists, life_ms, events, missed, bytes, detail';

implementation

{ ---------------- the gate ---------------- }

function FlServerOn(const C: TZSConfig): Boolean;
begin
  Result := C.FightLogEnabled and FlOpsOn(C);
end;

function FlOffReason(const C: TZSConfig): AnsiString;
begin
  if not C.FightLogEnabled or FlServerOn(C) then
    Result := ''
  else if not C.MySQLEnabled then
    Result := '[FightLog] Enabled needs the website''s database ([MySQL] Engine = mirror, or mysql / ' +
      'mysql-primary with WebsiteTables = 1): the fight log is off'
  else
    Result := '[FightLog] Enabled is ignored on a [Climb] server that does not count fights ' +
      '(CountCombatStats = 0): the fight log is off';
end;

function FlOpsOn(const C: TZSConfig): Boolean;
begin
  Result := C.MySQLEnabled and not (C.ClimbEnabled and not C.ClimbCountCombat);
end;

function FlKeepDays(const C: TZSConfig): LongInt;
begin
  if C.FightLogPaused then
    Result := 0
  else
    Result := C.FightLogKeepDays;
end;

function FlWanted(const R: TLfRecord; TeamKills, OnlyCounted: Boolean): Boolean;
begin
  Result := False;
  if not R.Used or R.Logged then
    Exit;
  case R.Kind of
    LFD_ENEMY: ;
    LFD_TEAM:
      if not TeamKills then
        Exit;
    LFD_LEFT:
      if R.KillerName = '' then
        Exit;
  else
    Exit;
  end;
  if R.KillerBot or (R.KillerFlags and LFF_BOT <> 0) then
    Exit;
  if OnlyCounted and not R.Counted then
    Exit;
  Result := True;
end;

{ ---------------- packing ---------------- }

procedure PutU8(var S: AnsiString; V: LongInt);
begin
  S := S + AnsiChar(Byte(EnsureRange(V, 0, 255)));
end;

procedure PutU16(var S: AnsiString; V: Int64);
var
  W: LongInt;
begin
  W := EnsureRange(V, 0, 65535);
  S := S + AnsiChar(W and $FF) + AnsiChar(W shr 8);
end;

procedure PutI16(var S: AnsiString; V: Int64);
begin
  PutU16(S, Word(SmallInt(EnsureRange(V, -32768, 32767))));
end;

procedure PutI32(var S: AnsiString; V: LongInt);
var
  W: LongWord;
begin
  W := LongWord(V);
  S := S + AnsiChar(W and $FF) + AnsiChar((W shr 8) and $FF) + AnsiChar((W shr 16) and $FF) + AnsiChar(W shr 24);
end;

function GetI32At(const S: AnsiString; At: LongInt): LongInt;
begin
  Result := LongInt(LongWord(Ord(S[At])) or (LongWord(Ord(S[At + 1])) shl 8) or (LongWord(Ord(S[At + 2])) shl 16) or
    (LongWord(Ord(S[At + 3])) shl 24));
end;

procedure SetI32At(var S: AnsiString; At, V: LongInt);
var
  W: LongWord;
begin
  W := LongWord(V);
  S[At] := AnsiChar(W and $FF);
  S[At + 1] := AnsiChar((W shr 8) and $FF);
  S[At + 2] := AnsiChar((W shr 16) and $FF);
  S[At + 3] := AnsiChar(W shr 24);
end;

{ a text of the game (Codepage) as UTF-8 a server takes, at most MaxChars characters and 255 bytes }
function Utf8Of(const Raw: AnsiString; Codepage, MaxChars: LongInt): AnsiString;
var
  n: LongInt;
begin
  Result := Utf8Left(CleanUtf8(CpToUtf8(Raw, Codepage)), MaxChars);
  n := MaxChars;
  while (Length(Result) > 255) and (n > 1) do
  begin
    Dec(n);
    Result := Utf8Left(Result, n);
  end;
end;

{ a measure of an event: unknown below 0 (or not a number), else Scale times it, at most 65534 }
function Measure16(V: Single; Scale: Double): LongInt;
begin
  if IsNan(V) or IsInfinite(V) or (V < 0) then
    Exit(FL_UNKNOWN16);
  Result := Round(Min(Double(V) * Scale, 65534));
end;

function FlRowAccount(const Row: TFightRow; P: LongInt): LongInt;
begin
  if (P < 0) or (P >= Row.NPart) or (Row.PartAt[P] < 1) or (Row.PartAt[P] + 3 > Length(Row.Detail)) then
    Exit(0);
  Result := GetI32At(Row.Detail, Row.PartAt[P]);
end;

procedure FlPack(const R: TLfRecord; Codepage, BeforeSeconds, AfterSeconds: LongInt; out Row: TFightRow);
type
  TPart = record
    Id: LongInt;
    Raw: AnsiString;
    Bot: Boolean;
    Flags: LongInt;
  end;
var
  Parts: array[0..FL_MAX_PART - 1] of TPart;
  Enc: array[0..LF_EVENTS - 1] of AnsiString;
  NPart, k, a, Who, Lethal, Total, First, Dropped, Dz: LongInt;
  More, Bots: Boolean;
  Head, Body, E, Txt, Name: AnsiString;

  { the player of an event, added the first time; an account names him (below 0: the one it was before a
    reset of the player), else his name and whether he is a bot }
  function PartOf(Id: LongInt; const Raw: AnsiString; Bot: Boolean): LongInt;
  var
    p: LongInt;
  begin
    for p := 0 to NPart - 1 do
      if (Parts[p].Id = Id) and ((Id <> 0) or ((Parts[p].Bot = Bot) and (Parts[p].Raw = Raw))) then
        Exit(p);
    if NPart >= FL_MAX_PART then
    begin
      More := True;
      Exit(FL_WHO_OTHER);
    end;
    Parts[NPart].Id := Id;
    Parts[NPart].Raw := Raw;
    Parts[NPart].Bot := Bot;
    Parts[NPart].Flags := 0;
    if Bot then
      Parts[NPart].Flags := FLP_BOT;
    Result := NPart;
    Inc(NPart);
  end;

begin
  Row := Default(TFightRow);
  NPart := 2;
  More := False;
  Parts[0].Id := R.VictimId;
  Parts[0].Raw := R.VictimName;
  Parts[0].Bot := False;
  Parts[0].Flags := 0;
  Parts[1].Id := R.KillerId;
  Parts[1].Raw := R.KillerName;
  Parts[1].Bot := R.KillerBot or (R.KillerFlags and LFF_BOT <> 0);
  Parts[1].Flags := FLP_KILLER;
  if Parts[1].Bot then
    Parts[1].Flags := Parts[1].Flags or FLP_BOT;
  if R.Kind = LFD_TEAM then
    Parts[1].Flags := Parts[1].Flags or FLP_MATE;
  for a := 0 to Min(R.AssistCount, LF_ASSISTS) - 1 do
  begin
    Who := PartOf(R.AssistIds[a], R.AssistNames[a], False);
    if Who < FL_MAX_PART then
      Parts[Who].Flags := Parts[Who].Flags or FLP_ASSIST;
  end;

  { the events, each with its player; the hit that killed him for the summary }
  Lethal := -1;
  Bots := Parts[1].Bot;
  for k := 0 to R.Count - 1 do
    with R.Events[k] do
    begin
      E := '';
      if Kind = LFE_NOTE then
      begin
        Txt := Utf8Of(Text, Codepage, 31);
        PutU8(E, FLE_NOTE);
        PutU8(E, Length(Txt));
        PutI16(E, Int64(Tick) - R.DeathTick);
        PutI32(E, Points);
        E := E + Txt;
        Enc[k] := E;
        Continue;
      end;
      if (Other = 0) and (OtherId <= 0) and (Text = '') then
        Who := FL_WHO_NONE
      else
        Who := PartOf(OtherId, Text, Flags and LFF_BOT <> 0);
      if Who < FL_MAX_PART then
      begin
        if Flags and LFF_BOT <> 0 then
          Parts[Who].Flags := Parts[Who].Flags or FLP_BOT;
        if (Flags and LFF_MATE <> 0) and (Who > 0) then
          Parts[Who].Flags := Parts[Who].Flags or FLP_MATE;
      end;
      if Flags and LFF_BOT <> 0 then
        Bots := True;
      case Kind of
        LFE_TAKEN: PutU8(E, FLE_TAKEN);
        LFE_DEALT: PutU8(E, FLE_DEALT);
      else
        PutU8(E, FLE_KILL);
      end;
      PutU8(E, Who);
      PutI16(E, Int64(Tick) - R.DeathTick);
      PutU16(E, Int64(LastTick) - Tick);
      PutU16(E, Count);
      if (Weapon < 0) or (Weapon > 255) then
        PutU8(E, FL_WEAPON_NONE)
      else
        PutU8(E, Weapon);
      PutU8(E, Flags and $FF);
      if (LastZone < 0) or (LastZone > 3) then
        PutU8(E, FL_ZONE_NONE)
      else
        PutU8(E, LastZone);
      for Dz := 0 to 3 do
        PutU8(E, Zones[Dz]);
      if IsNan(Damage) or (Damage < 0) then
        PutU16(E, 0)
      else
        PutU16(E, Round(Min(Double(Damage) * 10, 65535)));
      if IsNan(Health) or (Health <= 0) then
        PutU16(E, 0)
      else
        PutU16(E, Max(1, Round(Min(Double(Health) * 10, 65535))));
      PutU16(E, Measure16(Dist, 1));
      PutU16(E, Measure16(Flight, 1000));
      PutU16(E, Measure16(Speed, 10));
      if Kind = LFE_KILL then
        PutU8(E, 0)
      else
        PutU8(E, LfDodgeClass(R.Events[k]));
      Enc[k] := E;
      if (Kind = LFE_TAKEN) and (Flags and LFF_LETHAL <> 0) then
        Lethal := k;
    end;

  { the players }
  Body := '';
  Row.NPart := NPart;
  for k := 0 to NPart - 1 do
  begin
    if Parts[k].Bot then
      Bots := True;
    Name := Utf8Of(Parts[k].Raw, Codepage, 24);
    Row.PartAt[k] := 10 + Length(Body) + 1;
    PutI32(Body, Parts[k].Id);
    PutU8(Body, Parts[k].Flags);
    PutU8(Body, Length(Name));
    Body := Body + Name;
  end;

  { the oldest events go when the whole does not fit the column }
  Total := 10 + Length(Body);
  for k := 0 to R.Count - 1 do
    Inc(Total, Length(Enc[k]));
  First := 0;
  while (Total > FL_DETAIL_MAX) and (First < R.Count) do
  begin
    Dec(Total, Length(Enc[First]));
    Inc(First);
  end;
  Dropped := First;

  Head := '';
  PutU8(Head, FL_FORMAT);
  if More then
    PutU8(Head, FLH_MORE_PLAYERS)
  else
    PutU8(Head, 0);
  PutU8(Head, NPart);
  PutU8(Head, R.Count - First);
  PutU8(Head, BeforeSeconds);
  PutU8(Head, AfterSeconds);
  PutI16(Head, Int64(R.FromTick) - R.DeathTick);
  if R.CloseTick <> 0 then
    PutI16(Head, Int64(R.CloseTick) - R.DeathTick)
  else
    PutI16(Head, Int64(R.EndTick) - R.DeathTick);
  Row.Detail := Head + Body;
  for k := First to R.Count - 1 do
    Row.Detail := Row.Detail + Enc[k];

  { the summary }
  Row.AtTime := R.When;
  Row.MapName := Utf8Of(R.MapName, Codepage, 40);
  Row.VictimId := Parts[0].Id;
  Row.VictimName := Utf8Of(R.VictimName, Codepage, 24);
  Row.KillerId := Parts[1].Id;
  Row.KillerName := Utf8Of(R.KillerName, Codepage, 24);
  Row.Kind := R.Kind;
  Row.Weapon := R.KillerWeapon;
  if (Row.Weapon < -1) or (Row.Weapon > 255) then
    Row.Weapon := -1;
  Row.Flags := 0;
  if R.Counted then
    Row.Flags := Row.Flags or FLF_COUNTED;
  if R.KillerFlags and LFF_AFTER <> 0 then
    Row.Flags := Row.Flags or FLF_AFTER;
  if Bots then
    Row.Flags := Row.Flags or FLF_BOTS;
  Row.Zone := -1;
  Row.DistPx := FL_UNKNOWN16;
  Row.FlightMs := FL_UNKNOWN16;
  Row.Dodge := 0;
  if Lethal >= 0 then
    with R.Events[Lethal] do
    begin
      if Flags and LFF_DIST_EST <> 0 then
        Row.Flags := Row.Flags or FLF_DIST_EST;
      if Flags and LFF_ZONE_EST <> 0 then
        Row.Flags := Row.Flags or FLF_ZONE_EST;
      if Flags and LFF_VEST <> 0 then
        Row.Flags := Row.Flags or FLF_VEST;
      if (LastZone >= 0) and (LastZone <= 3) then
        Row.Zone := LastZone;
      Row.DistPx := Measure16(Dist, 1);
      Row.FlightMs := Measure16(Flight, 1000);
      Row.Dodge := LfDodgeClass(R.Events[Lethal]);
    end;
  Row.Lost := R.Lost;
  Row.Gained := R.Gained;
  Row.Assists := EnsureRange(R.AssistCount, 0, 255);
  if (R.LifeTick > 0) and (R.DeathTick >= R.LifeTick) then
    Row.LifeMs := (Int64(R.DeathTick) - R.LifeTick) * 1000 div TICKS_PER_SECOND;
  Row.Events := R.Count - First;
  Row.Missed := EnsureRange(R.Missed + Dropped, 0, 255);
end;

{ ---------------- the decoder (the reference of the website's) ---------------- }

function FlUnpack(const Data: AnsiString; out D: TFlDetail): LongInt;
var
  P, k, n, Len: LongInt;

  function Need(Count: LongInt): Boolean;
  begin
    Result := P + Count - 1 <= Length(Data);
  end;

  function U8: LongInt;
  begin
    Result := Ord(Data[P]);
    Inc(P);
  end;

  function U16: LongInt;
  begin
    Result := Ord(Data[P]) or (Ord(Data[P + 1]) shl 8);
    Inc(P, 2);
  end;

  function I16: LongInt;
  begin
    Result := SmallInt(Word(U16));
  end;

  function I32: LongInt;
  begin
    Result := GetI32At(Data, P);
    Inc(P, 4);
  end;

begin
  D := Default(TFlDetail);
  P := 1;
  if not Need(10) then
    Exit(FLU_BROKEN);
  D.Ver := U8;
  if D.Ver <> FL_FORMAT then
    Exit(FLU_VERSION);
  D.Flags := U8;
  n := U8;
  SetLength(D.Players, n);
  k := U8;
  SetLength(D.Events, k);
  D.BeforeS := U8;
  D.AfterS := U8;
  D.FromDt := I16;
  D.EndDt := I16;
  for k := 0 to n - 1 do
  begin
    if not Need(6) then
      Exit(FLU_BROKEN);
    D.Players[k].Account := I32;
    D.Players[k].Flags := U8;
    Len := U8;
    if not Need(Len) then
      Exit(FLU_BROKEN);
    D.Players[k].Name := Copy(Data, P, Len);
    Inc(P, Len);
  end;
  for k := 0 to High(D.Events) do
  begin
    if not Need(1) then
      Exit(FLU_BROKEN);
    D.Events[k].Kind := U8;
    if D.Events[k].Kind = FLE_NOTE then
    begin
      if not Need(7) then
        Exit(FLU_BROKEN);
      Len := U8;
      D.Events[k].Dt := I16;
      D.Events[k].Points := I32;
      if not Need(Len) then
        Exit(FLU_BROKEN);
      D.Events[k].Text := Copy(Data, P, Len);
      Inc(P, Len);
      D.Events[k].Who := FL_WHO_NONE;
      D.Events[k].Weapon := FL_WEAPON_NONE;
      D.Events[k].LastZone := FL_ZONE_NONE;
      Continue;
    end;
    if (D.Events[k].Kind < FLE_TAKEN) or (D.Events[k].Kind > FLE_KILL) or not Need(25) then
      Exit(FLU_BROKEN);
    D.Events[k].Who := U8;
    D.Events[k].Dt := I16;
    D.Events[k].Span := U16;
    D.Events[k].Count := U16;
    D.Events[k].Weapon := U8;
    D.Events[k].Flags := U8;
    D.Events[k].LastZone := U8;
    for n := 0 to 3 do
      D.Events[k].Zones[n] := U8;
    D.Events[k].Damage := U16;
    D.Events[k].Health := U16;
    D.Events[k].Dist := U16;
    D.Events[k].Flight := U16;
    D.Events[k].Speed := U16;
    D.Events[k].Dodge := U8;
  end;
  if P <> Length(Data) + 1 then
    Exit(FLU_BROKEN);
  Result := FLU_OK;
end;

{ ---------------- the list ---------------- }

constructor TFightQueue.Create;
begin
  inherited Create;
  InitCriticalSection(FLock);
  SetLength(FRing, FL_QUEUE_MAX);
  FBase := -1;
end;

destructor TFightQueue.Destroy;
begin
  FRing := nil;
  FOps := nil;
  DoneCriticalSection(FLock);
  inherited Destroy;
end;

function TFightQueue.Item(k: LongInt): PFightRow;
begin
  Result := @FRing[(FHead + k) mod FL_QUEUE_MAX];
end;

procedure TFightQueue.DropFront;
begin
  FRing[FHead] := Default(TFightRow);
  FHead := (FHead + 1) mod FL_QUEUE_MAX;
  Dec(FCount);
end;

procedure TFightQueue.Add(var Row: TFightRow; Hold: Boolean; NowMs: Int64);
var
  j, i: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    if FCount >= FL_QUEUE_MAX then
    begin
      { full: the oldest fight not sent yet goes (one being sent may be in the table already) }
      j := 0;
      while (j < FCount - 1) and Item(j)^.Tried do
        Inc(j);
      for i := j downto 1 do
        Item(i)^ := Item(i - 1)^;
      DropFront;
      Inc(FLostNew);
      Inc(FLostRun);
    end;
    Inc(FSeq);
    Row.Seq := FSeq;
    Row.QueuedMs := NowMs;
    Row.Ready := not Hold;
    Row.Tried := False;
    Item(FCount)^ := Row;
    Inc(FCount);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure RenumberRow(P: PFightRow; FirstId, LastId, NewId: LongInt);
var
  p2, Id: LongInt;
  { NewId < 0: detached by a reset, the number kept negative (as RunAccounts keeps it in the table) }
  function Moved(V: LongInt): LongInt;
  begin
    if NewId < 0 then
      Result := -V
    else
      Result := NewId;
  end;

begin
  if (P^.VictimId > 0) and (P^.VictimId >= FirstId) and (P^.VictimId <= LastId) then
    P^.VictimId := Moved(P^.VictimId);
  if (P^.KillerId > 0) and (P^.KillerId >= FirstId) and (P^.KillerId <= LastId) then
    P^.KillerId := Moved(P^.KillerId);
  for p2 := 0 to P^.NPart - 1 do
  begin
    Id := FlRowAccount(P^, p2);
    if (Id > 0) and (Id >= FirstId) and (Id <= LastId) then
    begin
      { a copy the mirror thread holds keeps its bytes }
      UniqueString(P^.Detail);
      SetI32At(P^.Detail, P^.PartAt[p2], Moved(Id));
    end;
  end;
end;

procedure TFightQueue.Renumber(FirstId, LastId, NewId: LongInt);
var
  k: LongInt;
begin
  if FirstId > LastId then
    Exit;
  EnterCriticalSection(FLock);
  try
    for k := 0 to FCount - 1 do
      RenumberRow(Item(k), FirstId, LastId, NewId);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.Settle(NowMs: Int64; Confirm: TFlConfirm; Ctx: Pointer);
var
  k, p, Id: LongInt;
  R: PFightRow;
  Wait, Late: Boolean;
begin
  EnterCriticalSection(FLock);
  try
    for k := 0 to FCount - 1 do
    begin
      R := Item(k);
      if R^.Ready then
        Continue;
      Late := NowMs - R^.QueuedMs >= FL_HOLD_MS;
      Wait := False;
      for p := 0 to R^.NPart - 1 do
      begin
        Id := FlRowAccount(R^, p);
        if (Id > 0) and not Confirm(Ctx, Id) then
          if Late then
            RenumberRow(R, Id, Id, 0)
          else
            Wait := True;
      end;
      if not Wait then
        R^.Ready := True;
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.AddOp(Kind, FirstId, LastId, NewId: LongInt);
var
  n: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    { the operation takes a number of its own: the fights before it are below it }
    Inc(FSeq);
    n := Length(FOps);
    SetLength(FOps, n + 1);
    FOps[n].Kind := Kind;
    FOps[n].FirstId := FirstId;
    FOps[n].LastId := LastId;
    FOps[n].NewId := NewId;
    FOps[n].Seq := FSeq;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.AddLost(N: Int64);
begin
  EnterCriticalSection(FLock);
  try
    Inc(FLostRun, N);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.Status: TFightStatus;
var
  k: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    Result := FStatus;
    Result.Waiting := FCount;
    Result.Held := 0;
    for k := 0 to FCount - 1 do
      if not Item(k)^.Ready then
        Inc(Result.Held);
    Result.LostRun := FLostRun;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.Count: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    Result := FCount;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.Snapshot: TFightRows;
var
  k: LongInt;
begin
  Result := nil;
  EnterCriticalSection(FLock);
  try
    SetLength(Result, FCount);
    for k := 0 to FCount - 1 do
      Result[k] := Item(k)^;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.Base: Int64;
begin
  EnterCriticalSection(FLock);
  try
    Result := FBase;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.Reconcile(MaxId, NewestId: Int64; out Removed: LongInt; out Rebased: Boolean);
begin
  Removed := 0;
  Rebased := False;
  EnterCriticalSection(FLock);
  try
    if FBase < 0 then
    begin
      FBase := Max(Int64(0), Max(MaxId, NewestId));
      Exit;
    end;
    { sent before, and in the table: the COMMIT went in, its answer did not come }
    while (FCount > 0) and Item(0)^.Tried and (FBase + Item(0)^.Seq <= MaxId) do
    begin
      DropFront;
      Inc(Removed);
    end;
    { numbers the table has already (another database, another writer): the list moves past them }
    if (FCount > 0) and (FBase + Item(0)^.Seq <= MaxId) then
    begin
      FBase := MaxId - Item(0)^.Seq + 1;
      Rebased := True;
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.Take(MaxRows: LongInt; MaxBytes: Int64; out Rows: TFightRows): LongInt;
var
  k: LongInt;
  Bytes: Int64;
begin
  Result := 0;
  Rows := nil;
  EnterCriticalSection(FLock);
  try
    if FBase < 0 then
      Exit;
    Bytes := 0;
    SetLength(Rows, Min(MaxRows, FCount));
    for k := 0 to Min(MaxRows, FCount) - 1 do
    begin
      { in their order: a fight that waits for an account holds the later ones back }
      if not Item(k)^.Ready then
        Break;
      Inc(Bytes, 2 * Length(Item(k)^.Detail) + Length(Item(k)^.MapName) + Length(Item(k)^.VictimName) +
        Length(Item(k)^.KillerName) + 400);
      if (Result > 0) and (Bytes > MaxBytes) then
        Break;
      Item(k)^.Tried := True;
      Rows[Result] := Item(k)^;
      Inc(Result);
    end;
    SetLength(Rows, Result);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.Written(UptoSeq: Int64);
begin
  EnterCriticalSection(FLock);
  try
    while (FCount > 0) and (Item(0)^.Seq <= UptoSeq) do
      DropFront;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.TakeLost: Int64;
begin
  EnterCriticalSection(FLock);
  try
    Result := FLostNew;
    FLostNew := 0;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.ReturnLost(N: Int64);
begin
  EnterCriticalSection(FLock);
  try
    Inc(FLostNew, N);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.NextOp(out Op: TFightOp): Boolean;
begin
  Op := Default(TFightOp);
  EnterCriticalSection(FLock);
  try
    { only when every fight before it is in the table (or gone): it covers them }
    Result := (Length(FOps) > 0) and (FBase >= 0) and ((FCount = 0) or (Item(0)^.Seq > FOps[0].Seq));
    if Result then
      Op := FOps[0];
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.OpDone;
begin
  EnterCriticalSection(FLock);
  try
    if Length(FOps) > 0 then
      Delete(FOps, 0, 1);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.DropOps;
begin
  EnterCriticalSection(FLock);
  try
    FOps := nil;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.HasOps: Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := Length(FOps) > 0;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.OpsText: AnsiString;
var
  k: LongInt;
  S: AnsiString;
begin
  Result := '';
  EnterCriticalSection(FLock);
  try
    for k := 0 to High(FOps) do
    begin
      case FOps[k].Kind of
        FLOP_MERGE: S := Format('merge of #%d into #%d', [FOps[k].FirstId, FOps[k].NewId]);
        FLOP_DETACH:
          if FOps[k].FirstId = FOps[k].LastId then
            S := Format('reset of #%d', [FOps[k].FirstId])
          else
            S := Format('reset of #%d to #%d', [FOps[k].FirstId, FOps[k].LastId]);
      else
        S := 'reset of every player';
      end;
      if Result <> '' then
        Result := Result + ', ';
      Result := Result + S;
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TFightQueue.Publish(const S: TFightStatus);
begin
  EnterCriticalSection(FLock);
  try
    FStatus := S;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TFightQueue.TakeCheck: Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := not FChecked;
    FChecked := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

{ ---------------- the SQL ---------------- }

function HexBlob(const Data: AnsiString): AnsiString;
const
  Digits: array[0..15] of AnsiChar = '0123456789ABCDEF';
var
  k: LongInt;
begin
  if Data = '' then
    Exit('''''');
  SetLength(Result, 2 + Length(Data) * 2);
  Result[1] := '0';
  Result[2] := 'x';
  for k := 1 to Length(Data) do
  begin
    Result[1 + k * 2] := Digits[Ord(Data[k]) shr 4];
    Result[2 + k * 2] := Digits[Ord(Data[k]) and 15];
  end;
end;

function FlRowValues(const Row: TFightRow; const Sid: AnsiString; FightId: Int64): AnsiString;
begin
  Result := '(' + Sid + ',' + IntToStr(FightId) + ',' + MyDate(Row.AtTime) + ',' + MyStrMax(Row.MapName, 40) + ',' +
    IntToStr(Row.VictimId) + ',' + MyStrMax(Row.VictimName, 24) + ',' + IntToStr(Row.KillerId) + ',' +
    MyStrMax(Row.KillerName, 24) + ',' + IntToStr(Row.Kind) + ',' + IntToStr(Row.Weapon) + ',' + IntToStr(Row.Flags) +
    ',' + IntToStr(Row.Zone) + ',' + IntToStr(Row.DistPx) + ',' + IntToStr(Row.FlightMs) + ',' + IntToStr(Row.Dodge) +
    ',' + IntToStr(Row.Lost) + ',' + IntToStr(Row.Gained) + ',' + IntToStr(Row.Assists) + ',' + IntToStr(Row.LifeMs) +
    ',' + IntToStr(Row.Events) + ',' + IntToStr(Row.Missed) + ',' + IntToStr(Length(Row.Detail)) + ',' +
    HexBlob(Row.Detail) + ')';
end;

{ the content of one row was refused (too long, a wrong text, a number out of range, a missing value): the
  row is left out, the others go }
function RowError(Code: LongInt): Boolean;
begin
  Result := (Code = 1048) or (Code = 1264) or (Code = 1265) or (Code = 1292) or (Code = 1366) or (Code = 1406);
end;

function Scalar(C: TMyConnection; const SQL: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  R := C.Query(SQL);
  try
    if (R.RowCount > 0) and not R.IsNull(0, 0) then
      Result := R.Str(0, 0)
    else
      Result := '';
  finally
    R.Free;
  end;
end;

function ScalarInt(C: TMyConnection; const SQL: AnsiString): Int64;
begin
  Result := StrToInt64Def(Scalar(C, SQL), 0);
end;

constructor TFightWriter.Create(Q: TFightQueue; ServerId: LongInt);
begin
  inherited Create;
  FQ := Q;
  FSid := IntToStr(ServerId);
  Messages := TStringList.Create;
  FLastActive := -1;
end;

destructor TFightWriter.Destroy;
begin
  Messages.Free;
  inherited Destroy;
end;

procedure TFightWriter.Say(const Msg: AnsiString);
begin
  Messages.Add('fight log: ' + Msg);
end;

procedure TFightWriter.Reset;
begin
  FStarted := False;
end;

procedure TFightWriter.Start(C: TMyConnection; Active: Boolean);
var
  MaxId, Newest: Int64;
  Removed: LongInt;
  Rebased: Boolean;
begin
  if Active then
  begin
    MyPrepareTable(C, 'zs_fights', FIGHT_COLS, FIGHT_KEYS);
    MyPrepareTable(C, 'zs_fight_state', FIGHT_STATE_COLS, FIGHT_STATE_KEYS);
    MyPrepareTable(C, 'zs_fight_accounts', FIGHT_ACC_COLS, FIGHT_ACC_KEYS);
    FTable := True;
  end
  else
    FTable := ScalarInt(C, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ' +
      'TABLE_NAME IN (''zs_fights'', ''zs_fight_state'', ''zs_fight_accounts'')') = 3;
  FStarted := True;
  FLastActive := -1;
  if not FTable then
    Exit;
  C.Exec('INSERT IGNORE INTO zs_fight_state (server_id, updated_at) VALUES (' + FSid + ', NOW())');
  MaxId := ScalarInt(C, 'SELECT COALESCE(MAX(fight_id), 0) FROM zs_fights WHERE server_id = ' + FSid);
  { every number given: fights, and operations (a library before this one did not count those in newest_id) }
  Newest := ScalarInt(C, 'SELECT GREATEST(s.newest_id, s.reset_upto, COALESCE((SELECT MAX(a.upto_fight) FROM ' +
    'zs_fight_accounts a WHERE a.server_id = s.server_id), 0)) FROM zs_fight_state s WHERE s.server_id = ' + FSid);
  FQ.Reconcile(MaxId, Newest, Removed, Rebased);
  if Removed > 0 then
    Say(Format('%d fight(s) sent before the connection broke were in the table already', [Removed]));
  if Rebased then
    Say(Format('the table has numbers up to #%d already: the fights waiting go on after it', [MaxId]));
  if FQ.TakeCheck then
    CheckCounters(C);
  FJobs := True;
end;

procedure TFightWriter.Recount(C: TMyConnection);
var
  R: TMyResult;
  n, Bytes, MinId, MaxId, Newest: Int64;
  OldestAt, NewestAt: AnsiString;
begin
  R := C.Query('SELECT COUNT(*), COALESCE(SUM(bytes), 0), COALESCE(MIN(fight_id), 0), COALESCE(MAX(fight_id), 0) ' +
    'FROM zs_fights WHERE server_id = ' + FSid);
  try
    n := R.Int(0, 0);
    Bytes := R.Int(0, 1);
    MinId := R.Int(0, 2);
    MaxId := R.Int(0, 3);
  finally
    R.Free;
  end;
  Newest := ScalarInt(C, 'SELECT newest_id FROM zs_fight_state WHERE server_id = ' + FSid);
  OldestAt := 'NULL';
  if MinId > 0 then
    OldestAt := '(SELECT at_time FROM zs_fights WHERE server_id = ' + FSid + ' AND fight_id = ' + IntToStr(MinId) + ')';
  NewestAt := 'newest_at';
  if MaxId > Newest then
    NewestAt := '(SELECT at_time FROM zs_fights WHERE server_id = ' + FSid + ' AND fight_id = ' + IntToStr(MaxId) + ')';
  C.Exec('UPDATE zs_fight_state SET fights = ' + IntToStr(n) + ', bytes = ' + IntToStr(Bytes) + ', oldest_id = ' +
    IntToStr(MinId) + ', oldest_at = ' + OldestAt + ', newest_at = ' + NewestAt + ', newest_id = ' +
    IntToStr(Max(MaxId, Newest)) + ', updated_at = NOW() WHERE server_id = ' + FSid);
  Say(Format('the counters did not match the table (a restored copy?) and were counted again: %d fight(s), %d bytes',
    [n, Bytes]));
end;

procedure TFightWriter.CheckCounters(C: TMyConnection);
var
  R: TMyResult;
  Fights, OldestId, NewestId, MinId, MaxId: Int64;
  Bad: Boolean;
begin
  R := C.Query('SELECT fights, oldest_id, newest_id FROM zs_fight_state WHERE server_id = ' + FSid);
  try
    if R.RowCount = 0 then
      Exit;
    Fights := R.Int(0, 0);
    OldestId := R.Int(0, 1);
    NewestId := R.Int(0, 2);
  finally
    R.Free;
  end;
  { the ends of the primary key: at once, whatever the size of the table }
  MinId := ScalarInt(C, 'SELECT COALESCE(MIN(fight_id), 0) FROM zs_fights WHERE server_id = ' + FSid);
  MaxId := ScalarInt(C, 'SELECT COALESCE(MAX(fight_id), 0) FROM zs_fights WHERE server_id = ' + FSid);
  { newest_id may be above the newest fight: an operation took a number, or the newest fights went }
  if MaxId = 0 then
    Bad := (Fights <> 0) or (OldestId <> 0)
  else
    Bad := (Fights <= 0) or (MinId <> OldestId) or (MaxId > NewestId);
  if Bad then
    Recount(C);
end;

procedure TFightWriter.MarkState(C: TMyConnection; Active: Boolean; KeepDays, MaxSizeMB: LongInt);
begin
  if (FLastActive = Ord(Active)) and (not Active or ((FLastKeep = KeepDays) and (FLastLimit = MaxSizeMB))) then
    Exit;
  { KeepDays 0: deleting is paused (a value of [FightLog] is wrong), the limits said stay the last good ones }
  if Active and (KeepDays > 0) then
    C.Exec('UPDATE zs_fight_state SET enabled = 1, keep_days = ' + IntToStr(KeepDays) + ', limit_mb = ' +
      IntToStr(MaxSizeMB) + ', updated_at = NOW() WHERE server_id = ' + FSid)
  else
    C.Exec('UPDATE zs_fight_state SET enabled = ' + IntToStr(Ord(Active)) + ', updated_at = NOW() WHERE server_id = ' +
      FSid);
  FLastActive := Ord(Active);
  FLastKeep := KeepDays;
  FLastLimit := MaxSizeMB;
end;

{ Active = False (AFL-02, the audit of 7.12.0): [FightLog] was switched off while these fights waited - they were
  recorded while it was on and go in all the same, but the state of the log stays off }
function TFightWriter.WriteFights(C: TMyConnection; MaxPacket: Int64; KeepDays, MaxSizeMB: LongInt; Active: Boolean): LongInt;
var
  Rows: TFightRows;
  Ok: array of Boolean;
  n, k, Bad, Ins: LongInt;
  Base, Lost, Bytes, FirstId, LastId: Int64;
  FirstAt, LastAt: TDateTime;
  SQL, Head: AnsiString;
begin
  Result := 0;
  n := FQ.Take(FL_SEND_MAX, Max(Int64(64 * 1024), Min(MaxPacket - 64 * 1024, Int64(8 * 1024 * 1024))), Rows);
  Lost := FQ.TakeLost;
  if (n = 0) and (Lost = 0) then
    Exit;
  Base := FQ.Base;
  Head := 'INSERT INTO zs_fights (' + FL_INSERT_COLS + ') VALUES ';
  SetLength(Ok, n);
  Bad := 0;
  try
    C.Exec('START TRANSACTION');
  except
    { nothing was sent: the lost ones are counted at the next try }
    FQ.ReturnLost(Lost);
    raise;
  end;
  try
    if n > 0 then
    begin
      SQL := Head;
      for k := 0 to n - 1 do
      begin
        if k > 0 then
          SQL := SQL + ',';
        SQL := SQL + FlRowValues(Rows[k], FSid, Base + Rows[k].Seq);
      end;
      try
        C.Exec(SQL);
        for k := 0 to n - 1 do
          Ok[k] := True;
      except
        on Ex: EMyError do
        begin
          if not RowError(Ex.Code) and (Ex.Code <> 1062) then
            raise;
          { one at a time: the rows the database refuses are left out }
          for k := 0 to n - 1 do
            try
              C.Exec(Head + FlRowValues(Rows[k], FSid, Base + Rows[k].Seq));
              Ok[k] := True;
            except
              on Ex2: EMyError do
              begin
                Ok[k] := False;
                if RowError(Ex2.Code) then
                begin
                  Inc(Bad);
                  Say(Format('fight #%d (%s killed by %s) was refused and is left out: %s',
                    [Base + Rows[k].Seq, Rows[k].VictimName, Rows[k].KillerName, Ex2.Message]));
                end
                else if Ex2.Code <> 1062 then
                  raise;
              end;
            end;
        end;
      end;
    end;
    Ins := 0;
    Bytes := 0;
    FirstId := 0;
    LastId := 0;
    FirstAt := 0;
    LastAt := 0;
    for k := 0 to n - 1 do
      if Ok[k] then
      begin
        if Ins = 0 then
        begin
          FirstId := Base + Rows[k].Seq;
          FirstAt := Rows[k].AtTime;
        end;
        Inc(Ins);
        Inc(Bytes, Length(Rows[k].Detail));
        LastId := Base + Rows[k].Seq;
        LastAt := Rows[k].AtTime;
      end;
    { the counters in the same transaction: oldest_* first, while fights still holds the count before }
    if Ins > 0 then
    begin
      SQL := 'UPDATE zs_fight_state SET oldest_id = IF(fights = 0, ' + IntToStr(FirstId) + ', oldest_id), ' +
        'oldest_at = IF(fights = 0, ' + MyDate(FirstAt) + ', oldest_at), fights = fights + ' + IntToStr(Ins) +
        ', bytes = bytes + ' + IntToStr(Bytes) + ', newest_id = GREATEST(newest_id, ' + IntToStr(LastId) +
        '), newest_at = ' + MyDate(LastAt) + ', lost = lost + ' + IntToStr(Lost + Bad);
      if Active then
        SQL := SQL + ', enabled = 1';
      if Active and (KeepDays > 0) then
        SQL := SQL + ', keep_days = ' + IntToStr(KeepDays) + ', limit_mb = ' + IntToStr(MaxSizeMB);
      C.Exec(SQL + ', updated_at = NOW() WHERE server_id = ' + FSid);
    end
    else
      C.Exec('UPDATE zs_fight_state SET lost = lost + ' + IntToStr(Lost + Bad) + ', updated_at = NOW() ' +
        'WHERE server_id = ' + FSid);
    C.Exec('COMMIT');
  except
    try
      C.Exec('ROLLBACK');
    except
    end;
    FQ.ReturnLost(Lost);
    raise;
  end;
  if Bad > 0 then
    FQ.AddLost(Bad);
  if FailAfterCommit then
  begin
    { tests: the COMMIT went in, its answer did not come }
    FailAfterCommit := False;
    raise EMyError.CreateCode(2013, 'Lost connection to server during query (test)');
  end;
  if n > 0 then
    FQ.Written(Rows[n - 1].Seq);
  Result := Ins;
end;

{ the oldest fight of the server now (inside the transaction of the caller); none: the values stay }
procedure TFightWriter.ReadOldest(C: TMyConnection; var NextId: Int64; var NextAt: AnsiString);
var
  R: TMyResult;
begin
  R := C.Query('SELECT fight_id, at_time FROM zs_fights WHERE server_id = ' + FSid + ' ORDER BY fight_id LIMIT 1');
  try
    if R.RowCount > 0 then
    begin
      NextId := R.Int(0, 0);
      NextAt := MyDate(R.Date(0, 1));
    end;
  finally
    R.Free;
  end;
end;

procedure TFightWriter.StoredLimits(C: TMyConnection; out KeepDays, MaxSizeMB: LongInt);
var
  R: TMyResult;
begin
  KeepDays := 0;
  MaxSizeMB := 0;
  R := C.Query('SELECT keep_days, limit_mb FROM zs_fight_state WHERE server_id = ' + FSid);
  try
    if R.RowCount > 0 then
    begin
      KeepDays := R.Int(0, 0);
      MaxSizeMB := R.Int(0, 1);
    end;
  finally
    R.Free;
  end;
end;

procedure TFightWriter.Clean(C: TMyConnection; KeepDays: LongInt; Budget: Int64);
var
  R: TMyResult;
  Fights, Bytes, Used, SumB, LastId, NextId, Gone: Int64;
  OldestAt, Cutoff: TDateTime;
  k, n, Rows: LongInt;
  NextAt: AnsiString;
begin
  R := C.Query('SELECT fights, bytes, oldest_at FROM zs_fight_state WHERE server_id = ' + FSid);
  try
    if R.RowCount = 0 then
      Exit;
    Fights := R.Int(0, 0);
    Bytes := R.Int(0, 1);
    OldestAt := R.Date(0, 2);
  finally
    R.Free;
  end;
  Cutoff := Now - KeepDays;
  Used := Bytes + Fights * FL_ROW_COST;
  if (Fights <= 0) or ((Used <= Budget) and ((OldestAt <= 0) or (OldestAt >= Cutoff))) then
    Exit;
  { one look at the oldest fights serves both limits }
  R := C.Query('SELECT fight_id, at_time, bytes FROM zs_fights WHERE server_id = ' + FSid +
    ' ORDER BY fight_id LIMIT ' + IntToStr(FL_CLEAN_MAX + 1));
  try
    Rows := R.RowCount;
    k := 0;
    n := 0;
    SumB := 0;
    LastId := 0;
    while (k < Min(Rows, FL_CLEAN_MAX)) and ((Used > Budget) or (R.Date(k, 1) < Cutoff)) do
    begin
      Dec(Used, R.Int(k, 2) + FL_ROW_COST);
      Inc(SumB, R.Int(k, 2));
      LastId := R.Int(k, 0);
      Inc(n);
      Inc(k);
    end;
    NextId := 0;
    NextAt := 'NULL';
    if k < Rows then
    begin
      NextId := R.Int(k, 0);
      NextAt := MyDate(R.Date(k, 1));
    end;
  finally
    R.Free;
  end;
  if n = 0 then
    Exit;
  C.Exec('START TRANSACTION');
  try
    C.Exec('DELETE FROM zs_fights WHERE server_id = ' + FSid + ' AND fight_id <= ' + IntToStr(LastId));
    Gone := C.AffectedRows;
    if k >= Rows then
      ReadOldest(C, NextId, NextAt);
    if Gone <> n then
    begin
      C.Exec('ROLLBACK');
      Recount(C);
      Exit;
    end;
    C.Exec('UPDATE zs_fight_state SET fights = fights - ' + IntToStr(n) + ', bytes = bytes - ' + IntToStr(SumB) +
      ', oldest_id = ' + IntToStr(NextId) + ', oldest_at = ' + NextAt + ', updated_at = NOW() WHERE server_id = ' + FSid);
    C.Exec('COMMIT');
  except
    try
      C.Exec('ROLLBACK');
    except
    end;
    raise;
  end;
end;

procedure TFightWriter.SaveOps(C: TMyConnection);
var
  Op: TFightOp;
  U: Int64;
begin
  while FQ.NextOp(Op) do
  begin
    U := FQ.Base + Op.Seq;
    { the number of the operation counts as given (newest_id), in the same transaction: after a restart the next fight
      takes a number above it, never one the operation covers }
    case Op.Kind of
      FLOP_MERGE, FLOP_DETACH:
        begin
          C.Exec('START TRANSACTION');
          try
            C.Exec('INSERT IGNORE INTO zs_fight_accounts (server_id, first_id, last_id, upto_fight, new_id, hide_name, ' +
              'done, at_time) VALUES (' + FSid + ', ' + IntToStr(Op.FirstId) + ', ' + IntToStr(Op.LastId) + ', ' +
              IntToStr(U) + ', ' + IntToStr(Op.NewId) + ', 0, 0, NOW())');
            C.Exec('UPDATE zs_fight_state SET newest_id = GREATEST(newest_id, ' + IntToStr(U) + ') WHERE server_id = ' +
              FSid);
            C.Exec('COMMIT');
          except
            try
              C.Exec('ROLLBACK');
            except
            end;
            raise;
          end;
        end;
      FLOP_RESET:
        C.Exec('UPDATE zs_fight_state SET reset_upto = GREATEST(reset_upto, ' + IntToStr(U) + '), newest_id = ' +
          'GREATEST(newest_id, ' + IntToStr(U) + '), updated_at = NOW() WHERE server_id = ' + FSid);
    end;
    FQ.OpDone;
    FJobs := True;
  end;
end;

function TFightWriter.PortionDue(UntilMs: Int64): Boolean;
begin
  Result := ((PortionLimit > 0) and (FPortions >= PortionLimit)) or ((FPortions > 0) and (MonoMs > UntilMs));
end;

{ a reset of every player or of the server: the fights up to reset_upto go in ranges of the key, the rows of
  zs_fight_accounts about them after them; False = not done in this pass }
function TFightWriter.RunReset(C: TMyConnection; UntilMs: Int64): Boolean;
var
  R: TMyResult;
  Upto, Lo, Hi, n, Bytes, NextId: Int64;
  NextAt: AnsiString;
begin
  Result := True;
  repeat
    Upto := ScalarInt(C, 'SELECT reset_upto FROM zs_fight_state WHERE server_id = ' + FSid);
    if Upto <= 0 then
      Exit;
    if PortionDue(UntilMs) then
      Exit(False);
    Inc(FPortions);
    Lo := ScalarInt(C, 'SELECT COALESCE(MIN(fight_id), 0) FROM zs_fights WHERE server_id = ' + FSid +
      ' AND fight_id <= ' + IntToStr(Upto));
    C.Exec('START TRANSACTION');
    try
      if Lo > 0 then
      begin
        Hi := Min(Upto, Lo + FL_RESET_RANGE - 1);
        R := C.Query('SELECT COUNT(*), COALESCE(SUM(bytes), 0) FROM zs_fights WHERE server_id = ' + FSid +
          ' AND fight_id BETWEEN ' + IntToStr(Lo) + ' AND ' + IntToStr(Hi));
        try
          n := R.Int(0, 0);
          Bytes := R.Int(0, 1);
        finally
          R.Free;
        end;
        C.Exec('DELETE FROM zs_fights WHERE server_id = ' + FSid + ' AND fight_id BETWEEN ' + IntToStr(Lo) + ' AND ' +
          IntToStr(Hi));
      end
      else
      begin
        n := 0;
        Bytes := 0;
        C.Exec('DELETE FROM zs_fight_accounts WHERE server_id = ' + FSid + ' AND upto_fight <= ' + IntToStr(Upto));
      end;
      NextId := 0;
      NextAt := 'NULL';
      ReadOldest(C, NextId, NextAt);
      if Lo > 0 then
        C.Exec('UPDATE zs_fight_state SET fights = fights - ' + IntToStr(n) + ', bytes = bytes - ' + IntToStr(Bytes) +
          ', oldest_id = ' + IntToStr(NextId) + ', oldest_at = ' + NextAt + ', updated_at = NOW() WHERE server_id = ' +
          FSid)
      else
        { done: the counters start again, the numbering goes on (newest_id stays) }
        C.Exec('UPDATE zs_fight_state SET reset_upto = IF(reset_upto <= ' + IntToStr(Upto) + ', 0, reset_upto), ' +
          'lost = 0, oldest_id = ' + IntToStr(NextId) + ', oldest_at = ' + NextAt + ', updated_at = NOW() ' +
          'WHERE server_id = ' + FSid);
      C.Exec('COMMIT');
    except
      try
        C.Exec('ROLLBACK');
      except
      end;
      raise;
    end;
    if Lo <= 0 then
      Say(Format('the fights of the server up to #%d were deleted (a reset of the statistics)', [Upto]));
  until False;
end;

{ the merges and detachments of accounts, oldest first: the columns of the summary in portions, then done }
function TFightWriter.RunAccounts(C: TMyConnection; UntilMs: Int64): Boolean;
const
  COLS: array[0..1] of AnsiString = ('victim_id', 'killer_id');
var
  R: TMyResult;
  FirstId, LastId, NewId: LongInt;
  Upto: Int64;
  k, k0: LongInt;
  Found: Boolean;
  SetTo: AnsiString;
begin
  Result := True;
  FirstId := 0;
  LastId := 0;
  NewId := 0;
  Upto := 0;
  repeat
    R := C.Query('SELECT first_id, last_id, upto_fight, new_id FROM zs_fight_accounts WHERE server_id = ' + FSid +
      ' AND done = 0 ORDER BY upto_fight LIMIT 1');
    try
      Found := R.RowCount > 0;
      if Found then
      begin
        FirstId := R.Int(0, 0);
        LastId := R.Int(0, 1);
        Upto := R.Int(0, 2);
        NewId := R.Int(0, 3);
      end;
    finally
      R.Free;
    end;
    if not Found then
      Exit;
    { the column a pass of this run left it at }
    k0 := 0;
    if (FirstId = FAccFirst) and (Upto = FAccUpto) then
      k0 := FAccCol;
    for k := k0 to 1 do
      repeat
        if PortionDue(UntilMs) then
        begin
          FAccFirst := FirstId;
          FAccUpto := Upto;
          FAccCol := k;
          Exit(False);
        end;
        Inc(FPortions);
        { detached: the number stays, negative - no page links it, and a request to forget the account still finds
          the fights by it }
        if NewId > 0 then
          SetTo := IntToStr(NewId)
        else
          SetTo := '-' + COLS[k];
        C.Exec('UPDATE zs_fights SET ' + COLS[k] + ' = ' + SetTo + ' WHERE server_id = ' + FSid + ' AND ' +
          COLS[k] + ' BETWEEN ' + IntToStr(FirstId) + ' AND ' + IntToStr(LastId) + ' AND fight_id <= ' +
          IntToStr(Upto) + ' LIMIT ' + IntToStr(FL_JOB_ROWS));
      until C.AffectedRows < FL_JOB_ROWS;
    C.Exec('UPDATE zs_fight_accounts SET done = 1 WHERE server_id = ' + FSid + ' AND first_id = ' + IntToStr(FirstId) +
      ' AND upto_fight = ' + IntToStr(Upto));
    if NewId > 0 then
      Say(Format('the fights of account #%d up to #%d now name #%d', [FirstId, Upto, NewId]))
    else if LastId = FirstId then
      Say(Format('account #%d was detached from its fights up to #%d', [FirstId, Upto]))
    else
      Say(Format('accounts #%d and up were detached from their fights up to #%d', [FirstId, Upto]));
  until False;
end;

procedure TFightWriter.ReadStatus(C: TMyConnection);
var
  R: TMyResult;
  S: TFightStatus;
begin
  S := Default(TFightStatus);
  R := C.Query('SELECT fights, bytes, lost, newest_id, oldest_at, newest_at FROM zs_fight_state WHERE server_id = ' + FSid);
  try
    if R.RowCount > 0 then
    begin
      S.Known := True;
      S.Fights := R.Int(0, 0);
      S.Bytes := R.Int(0, 1);
      S.Lost := R.Int(0, 2);
      S.NewestId := R.Int(0, 3);
      S.OldestAt := R.Date(0, 4);
      S.NewestAt := R.Date(0, 5);
    end;
  finally
    R.Free;
  end;
  FQ.Publish(S);
end;

procedure TFightWriter.Pass(C: TMyConnection; Active: Boolean; KeepDays, MaxSizeMB: LongInt; MaxPacket: Int64);
var
  Budget, UntilMs: Int64;
begin
  if not FStarted or (Active and not FTable) then
    Start(C, Active);
  if not FTable then
  begin
    { no table: no fight to change }
    FQ.DropOps;
    Exit;
  end;
  MarkState(C, Active, KeepDays, MaxSizeMB);
  { AFL-02 (the audit of 7.12.0): the fights on the list go in also when [FightLog] was switched off meanwhile - they
    were recorded while it was on, and an operation on accounts waits for every fight before it (NextOp), so without
    them a merge or a reset would never reach the fights in the database (O-E9-10) }
  if Active or (FQ.Count > 0) then
  begin
    { more portions while fights wait, within a second: more than FL_SEND_MAX fights between two passes would fill
      the list (FL_QUEUE_MAX) and lose the oldest with a working database }
    UntilMs := MonoMs + 1000;
    while (WriteFights(C, MaxPacket, KeepDays, MaxSizeMB, Active) > 0) and (FQ.Count > 0) and (MonoMs < UntilMs) do ;
  end;
  SaveOps(C);
  { the limits: those of [FightLog] while it records; switched off, the ones it last recorded with (the page Privacy
    says them), so its fights still go when they reach them; KeepDays 0 = deleting paused (a value of [FightLog] is
    wrong) }
  if not Active and (KeepDays > 0) then
    StoredLimits(C, KeepDays, MaxSizeMB);
  if (KeepDays > 0) and (MaxSizeMB > 0) then
  begin
    Budget := BudgetBytes;
    if Budget <= 0 then
      Budget := Round(Int64(MaxSizeMB) * 1024 * 1024 * FL_BUDGET_SHARE);
    Clean(C, KeepDays, Budget);
  end;
  if FJobs then
  begin
    FPortions := 0;
    UntilMs := MonoMs + 2000;
    if RunReset(C, UntilMs) and RunAccounts(C, UntilMs) then
      FJobs := False;
  end;
  ReadStatus(C);
end;

procedure TFightWriter.Final(C: TMyConnection; Active: Boolean; KeepDays, MaxSizeMB: LongInt; MaxPacket: Int64;
  UntilMs: Int64);
begin
  if not FStarted or (Active and not FTable) then
    Start(C, Active);
  if not FTable then
    Exit;
  while (MonoMs < UntilMs) and (WriteFights(C, MaxPacket, KeepDays, MaxSizeMB, Active) > 0) do ;
  { the operations whose fights are all in get their rows: the work on the fights is left to the next run }
  SaveOps(C);
end;

end.
