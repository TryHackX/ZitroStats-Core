unit zs_fields;

{ Field registry and TLV (id / type / value) encoding of every persisted record.

  RULES
  - A field id, once released, is never reused or renumbered: files written by older
    builds must keep decoding. Remove a field by deleting its registration only.
  - Unknown ids are skipped on read, missing ids keep their default value (zero), so adding
    a field needs no migration code.
  - The same registry drives persistence, stat resets and account merges, so a field that
    is registered here is automatically saved, reset and merged. Two exceptions: a new field of
    TServerRecords also goes into ClearServerStats, MergeServerInto and Merge3ServerBody by hand,
    and lists, periods and rivals have code of their own. }

{$mode objfpc}{$H+}
{$Q-}{$R-}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util, zs_climb_histogram;

type
  TFieldKind = (fkInt32, fkInt64, fkSingle, fkDouble, fkBool, fkString,
    fkAliases, fkTrusted, fkBadges, fkAchievements, fkHeat, fkDaily,
    fkPMWeapons, fkPMRivals, fkPMMatchups, fkMatchups, fkFinishHistory);
  TMergeKind = (mkSum, mkMax, mkMinPos, mkKeep);

  TFieldDef = record
    Id: Word;
    Kind: TFieldKind;
    Offset: PtrUInt;
    Merge: TMergeKind;
    Stat: Boolean;
  end;
  TFieldDefArray = array of TFieldDef;

const
  { the most counters of a player-on-map record that follow a counter of the account (PMFollows) }
  PM_FOLLOW_MAX = 96;
  { the most trusted computers an account keeps (zs_identity); a three-way merge keeps no more }
  MAX_TRUSTED_DEVICES = 8;

type
  { A counter of the player-on-map record that counts what a counter of the account counts: the
    engine adds what an event added to the account's counter to the record of the map
    (zs_engine_matrix.inc). Both are of the same Kind (fkInt32, fkInt64 or fkDouble); Id is the
    record's field in PlayerMapFields. }
  TPMFollow = record
    Id: Word;
    Kind: TFieldKind;
    ProfileOffset: PtrUInt;
    RecordOffset: PtrUInt;
  end;

var
  ProfileFields: TFieldDefArray;
  MapFields: TFieldDefArray;
  ServerFields: TFieldDefArray;
  { the player-on-map records (zs_matrix) have ids of their own, and so has every entry of their
    lists and of the weapon matchups of a map: each entry is a small record of its own }
  PlayerMapFields: TFieldDefArray;
  PMWeaponFields: TFieldDefArray;
  PMRivalFields: TFieldDefArray;
  PMMatchupFields: TFieldDefArray;
  MatchupCellFields: TFieldDefArray;
  { the counters of a player-on-map record that follow the account's own (at most PM_FOLLOW_MAX) }
  PMFollows: array of TPMFollow;

function EncodeProfile(const P: TPlayerProfile): AnsiString;
function DecodeProfile(const Data: AnsiString; var P: TPlayerProfile): Boolean;
{ The record of an account for a copy other servers and websites read (Engine = mirror,
  zs_players.shared_data): without the fields that identify the person or open the account - the
  SteamID, HWID and IP (ids 3-5), the password, e-mail, codes, mail and login counters and the
  trusted computers (20-38). DecodeProfile reads it; those fields stay empty. }
function EncodeSharedProfile(const P: TPlayerProfile): AnsiString;
{ True for the fields EncodeSharedProfile leaves out }
function IsLoginField(Id: Word): Boolean;
function EncodeMap(const M: TMapProfile): AnsiString;
function DecodeMap(const Data: AnsiString; var M: TMapProfile): Boolean;
function EncodeServer(const S: TServerRecords): AnsiString;
function DecodeServer(const Data: AnsiString; var S: TServerRecords): Boolean;
function EncodeSeason(const A: TSeasonArchive): AnsiString;
function DecodeSeason(const Data: AnsiString; var A: TSeasonArchive): Boolean;

procedure ClearProfile(var P: TPlayerProfile);
procedure ClearMap(var M: TMapProfile);
procedure ClearServer(var S: TServerRecords);
function NewProfile: PPlayerProfile;
procedure FreeProfile(var P: PPlayerProfile);
procedure FreeProfiles(var Arr: TProfilePtrArray);
procedure ResetProfileStats(var P: TPlayerProfile);
procedure ResetMapStats(var M: TMapProfile);
{ a mark for one reset of statistics (StatsResetStamp) }
function NewResetStamp: Int64;
{ the server statistics gone, the bookkeeping and the exchange base kept; Stamp 0 = the mark stays }
procedure ClearServerStats(var S: TServerRecords; Stamp: Int64);
procedure MergeProfileInto(var Dst: TPlayerProfile; const Src: TPlayerProfile; StartingPoints: LongInt);
{ before two accounts of this server become one, the newer season and the newer day, week and month
  of the two is the one of the merged account (MergeProfileInto adds up equal ones only) }
procedure AdoptNewerPeriods(var Dst: TPlayerProfile; const Src: TPlayerProfile);
{ the entries of Src added into Dst (one entry per account, the three largest kept); Skip1 and
  Skip2 (0 = none) are left out }
procedure MergeNemesis(var Dst: TNemesisArray; const Src: TNemesisArray; Skip1, Skip2: LongInt);
{ the number fields alone, each by its rule (added, the larger, the smaller): totals of many accounts }
procedure SumProfileCounters(var Dst: TPlayerProfile; const Src: TPlayerProfile);
procedure MergeAliasArrays(var Dst: TOtherDataArray; const Src: TOtherDataArray);
{ A copy of a record shares its lists with the original, and a merge changes lists in place: this
  gives the copy lists of its own first, so the original stays as it was. }
procedure UniqueProfileLists(var P: TPlayerProfile);
{ the same map on two servers added up: the counters by their rule, the fastest capture with its
  holder, the heat cells by cell; the bases and the size of the map stay Dst's when it knows them }
procedure MergeMapInto(var Dst: TMapProfile; const Src: TMapProfile; Heat: Boolean = True);
{ the records of two servers added up: activity, weapons, matchups, hit model and the days; the
  online peak is the higher one; numbering, seasons and the marks of done work stay Dst's }
procedure MergeServerInto(var Dst: TServerRecords; const Src: TServerRecords);
{ Three-way merges for one database shared by several servers (zs_sqldb): Cur is this server's
  record, Base the one the database had when this server last saw it, Remote the one it has now.
  Cur becomes Remote with this server's changes since Base put on top: counters add up, a record
  or a best time keeps the better value (one that got worse here is a reset, and it stays), and
  a setting, a name or a rating takes this server's value when it changed here, otherwise the
  database's. Nothing another server wrote in the meantime is lost, whatever the order. Base
  empty (all zero) means "everything is new". The trusted computers and the names are sets: what
  one side removed stays removed. NameLimit > 0 ([Identity] NameHistoryLimit) cuts the names to
  that many, the least recently used go first. }
procedure Merge3Profile(var Cur: TPlayerProfile; const Base, Remote: TPlayerProfile; NameLimit: LongInt = 0);
procedure Merge3Map(var Cur: TMapProfile; const Base, Remote: TMapProfile);
procedure Merge3Server(var Cur: TServerRecords; const Base, Remote: TServerRecords);
{ the streaks of P that reached Kills kills (1-50, 50 = 50 or more), read from SpreeLives together
  with the five counters of the fixed levels before it (5, 10, 15, 20 and 25 kills) }
function SpreeLivesAt(const P: TPlayerProfile; Kills: LongInt): LongInt;

{ ---- the player-on-map records ([Matrix], zs_matrix) ---- }
function EncodePlayerMap(const R: TPlayerMapStats): AnsiString;
{ the lists come back sorted by their keys, whatever order the data had }
function DecodePlayerMap(const Data: AnsiString; var R: TPlayerMapStats): Boolean;
procedure ClearPlayerMap(var R: TPlayerMapStats);
function NewPlayerMap: PPlayerMapStats;
procedure FreePlayerMap(var P: PPlayerMapStats);
procedure FreePlayerMaps(var Arr: TPlayerMapPtrArray);
{ nothing counted: every statistic zero and every list empty (the key and the dates aside) }
function PlayerMapEmpty(const R: TPlayerMapStats): Boolean;
{ Src added to Dst: the numbers by their rule, the lists entry by entry; with MaxRivals > 0 the
  rivals are cut to that many (PMTrimRivals). The keys (account, map) stay Dst's. }
procedure MergePlayerMapInto(var Dst: TPlayerMapStats; const Src: TPlayerMapStats; MaxRivals: LongInt);
{ three ways, as Merge3Map: Cur becomes Remote with Cur's changes since Base on top, entry by entry
  in the lists; a count never goes below 0, an entry with nothing left goes. Cur's lists are new
  lists afterwards, the keys and the runtime fields stay Cur's. }
procedure Merge3PlayerMap(var Cur: TPlayerMapStats; const Base, Remote: TPlayerMapStats);
{ the place of a key in a sorted list: True when it is there, else False and the place it belongs }
function PMWeaponPos(const A: TPMWeaponArray; Slot: LongInt; out Pos: LongInt): Boolean;
function PMRivalPos(const A: TPMRivalArray; Id: LongInt; out Pos: LongInt): Boolean;
function PMMatchupPos(const A: TPMMatchupArray; Mine, Theirs: LongInt; out Pos: LongInt): Boolean;
function MatchupCellPos(const A: TMatchupCellArray; Killer, Victim: LongInt; out Pos: LongInt): Boolean;
function HeatCellPos(const A: THeatCellArray; Cell: LongInt; out Pos: LongInt): Boolean;
{ the rival that goes first from a full list: the fewest fights (kills and deaths), of those the
  oldest last fight; -1 for an empty list }
function PMWeakestRival(const A: TPMRivalArray): LongInt;
{ drops the weakest rivals until at most MaxRivals are left (0 = no limit) }
procedure PMTrimRivals(var A: TPMRivalArray; MaxRivals: LongInt);
{ the weapon matchups of maps: Src added to Dst cell by cell, and three ways as the heat cells }
procedure MergeMatchupCells(var Dst: TMatchupCellArray; const Src: TMatchupCellArray);
function Merge3MatchupCells(const Cur, Base, Remote: TMatchupCellArray): TMatchupCellArray;
{ the fields of Src added to Dst by the rule of each (Defs: a registry above; one entry of a list
  with PMRivalFields ...) }
procedure SumFields(Dst, Src: Pointer; const Defs: TFieldDefArray);
{ Places (0 .. n-1) put in the order of their keys, the smallest first; the keys stay }
procedure SortByKeys(const Keys: array of Int64; var Places: array of LongInt);

implementation

const
  T_I32 = 1;
  T_I64 = 2;
  T_F32 = 3;
  T_F64 = 4;
  T_BOOL = 5;
  T_STR = 6;
  T_BLOB = 7;

type
  TWriter = record
    Buf: AnsiString;
    Len: LongInt;
  end;

  TReader = record
    P: PByte;
    Remaining: LongInt;
    Ok: Boolean;
  end;

var
  DP: TPlayerProfile;
  DM: TMapProfile;
  DS: TServerRecords;
  DPM: TPlayerMapStats;
  DPW: TPMWeapon;
  DPR: TPMRival;
  DPX: TPMMatchup;
  DMC: TMatchupCell;

{ ---------------- low level writer / reader ---------------- }

procedure WInit(out W: TWriter; Capacity: LongInt);
begin
  SetLength(W.Buf, Capacity);
  W.Len := 0;
end;

procedure WRaw(var W: TWriter; Src: Pointer; Count: LongInt);
var
  NewCap: LongInt;
begin
  if Count <= 0 then Exit;
  if W.Len + Count > Length(W.Buf) then
  begin
    NewCap := Length(W.Buf) * 2;
    if NewCap < W.Len + Count then NewCap := W.Len + Count + 256;
    SetLength(W.Buf, NewCap);
  end;
  Move(Src^, W.Buf[W.Len + 1], Count);
  Inc(W.Len, Count);
end;

procedure WU8(var W: TWriter; V: Byte); begin WRaw(W, @V, 1); end;
procedure WU16(var W: TWriter; V: Word); begin WRaw(W, @V, 2); end;
procedure WI32(var W: TWriter; V: LongInt); begin WRaw(W, @V, 4); end;
procedure WU32(var W: TWriter; V: LongWord); begin WRaw(W, @V, 4); end;
procedure WI64(var W: TWriter; V: Int64); begin WRaw(W, @V, 8); end;
procedure WF32(var W: TWriter; V: Single); begin WRaw(W, @V, 4); end;
procedure WF64(var W: TWriter; V: Double); begin WRaw(W, @V, 8); end;

procedure WStr16(var W: TWriter; const S: AnsiString);
var
  L: LongInt;
begin
  L := Length(S);
  if L > 65535 then L := 65535;
  WU16(W, L);
  if L > 0 then WRaw(W, @S[1], L);
end;

function WDone(var W: TWriter): AnsiString;
begin
  SetLength(W.Buf, W.Len);
  Result := W.Buf;
end;

procedure RInit(out R: TReader; const Data: AnsiString);
begin
  R.P := PByte(PAnsiChar(Data));
  R.Remaining := Length(Data);
  R.Ok := True;
end;

function RNeed(var R: TReader; Count: LongInt): Boolean; inline;
begin
  if (Count < 0) or (R.Remaining < Count) then R.Ok := False;
  Result := R.Ok;
end;

procedure RRaw(var R: TReader; Dst: Pointer; Count: LongInt);
begin
  if not RNeed(R, Count) then Exit;
  Move(R.P^, Dst^, Count);
  Inc(R.P, Count);
  Dec(R.Remaining, Count);
end;

procedure RSkip(var R: TReader; Count: LongInt);
begin
  if not RNeed(R, Count) then Exit;
  Inc(R.P, Count);
  Dec(R.Remaining, Count);
end;

function RU8(var R: TReader): Byte; begin Result := 0; RRaw(R, @Result, 1); end;
function RU16(var R: TReader): Word; begin Result := 0; RRaw(R, @Result, 2); end;
function RI32(var R: TReader): LongInt; begin Result := 0; RRaw(R, @Result, 4); end;
function RU32(var R: TReader): LongWord; begin Result := 0; RRaw(R, @Result, 4); end;
function RI64(var R: TReader): Int64; begin Result := 0; RRaw(R, @Result, 8); end;

{ Floats are checked on their bit pattern before they reach the FPU: a NaN or an infinity from a
  damaged record (or a Linux build, where a worker thread may compute one) would raise on
  Windows or spread through every sum, so it is read as 0. }
function RF32(var R: TReader): Single;
var
  Bits: LongWord;
begin
  Result := 0;
  Bits := 0;
  RRaw(R, @Bits, 4);
  if (Bits and $7F800000) <> $7F800000 then
    Move(Bits, Result, 4);
end;

function RF64(var R: TReader): Double;
var
  Bits: QWord;
begin
  Result := 0;
  Bits := 0;
  RRaw(R, @Bits, 8);
  if (Bits and QWord($7FF0000000000000)) <> QWord($7FF0000000000000) then
    Move(Bits, Result, 8);
end;

function RStr16(var R: TReader): AnsiString;
var
  L: Word;
begin
  Result := '';
  L := RU16(R);
  if not RNeed(R, L) then Exit;
  SetLength(Result, L);
  if L > 0 then RRaw(R, @Result[1], L);
end;

{ ---------------- registry ---------------- }

procedure AddDef(var Arr: TFieldDefArray; Base: Pointer; Id: Word; Kind: TFieldKind; Addr: Pointer;
  Merge: TMergeKind; Stat: Boolean);
var
  n, i: LongInt;
begin
  for i := 0 to High(Arr) do
    if Arr[i].Id = Id then
      raise Exception.CreateFmt('zs_fields: duplicate field id %d', [Id]);
  n := Length(Arr);
  SetLength(Arr, n + 1);
  Arr[n].Id := Id;
  Arr[n].Kind := Kind;
  Arr[n].Offset := PtrUInt(Addr) - PtrUInt(Base);
  Arr[n].Merge := Merge;
  Arr[n].Stat := Stat;
end;

procedure P32(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(ProfileFields, @DP, Id, fkInt32, Addr, Merge, Stat); end;
procedure P64(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(ProfileFields, @DP, Id, fkInt64, Addr, Merge, Stat); end;
procedure PF32(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(ProfileFields, @DP, Id, fkSingle, Addr, Merge, Stat); end;
procedure PF64(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(ProfileFields, @DP, Id, fkDouble, Addr, Merge, Stat); end;
procedure PB(Id: Word; Addr: Pointer; Stat: Boolean = False);
begin AddDef(ProfileFields, @DP, Id, fkBool, Addr, mkKeep, Stat); end;
procedure PS(Id: Word; Addr: Pointer);
begin AddDef(ProfileFields, @DP, Id, fkString, Addr, mkKeep, False); end;
procedure PX(Id: Word; Kind: TFieldKind; Addr: Pointer);
begin AddDef(ProfileFields, @DP, Id, Kind, Addr, mkKeep, False); end;

procedure M32(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(MapFields, @DM, Id, fkInt32, Addr, Merge, Stat); end;
procedure M64(Id: Word; Addr: Pointer; Stat: Boolean = True);
begin AddDef(MapFields, @DM, Id, fkInt64, Addr, mkSum, Stat); end;
procedure MF32(Id: Word; Addr: Pointer; Stat: Boolean = True);
begin AddDef(MapFields, @DM, Id, fkSingle, Addr, mkKeep, Stat); end;
procedure MF64(Id: Word; Addr: Pointer; Stat: Boolean = True);
begin AddDef(MapFields, @DM, Id, fkDouble, Addr, mkSum, Stat); end;

procedure S32(Id: Word; Addr: Pointer);
begin AddDef(ServerFields, @DS, Id, fkInt32, Addr, mkKeep, False); end;
procedure S64(Id: Word; Addr: Pointer);
begin AddDef(ServerFields, @DS, Id, fkInt64, Addr, mkKeep, False); end;
procedure SF64(Id: Word; Addr: Pointer);
begin AddDef(ServerFields, @DS, Id, fkDouble, Addr, mkKeep, False); end;

procedure RegisterProfileFields;
var
  i, k: LongInt;
begin
  { identity & account (ids 1..99) }
  P32(1, @DP.ID, mkKeep, False);
  PS(2, @DP.ActiveName);
  PS(3, @DP.ActiveSteam);
  PS(4, @DP.ActiveHWID);
  PS(5, @DP.ActiveIP);
  PB(6, @DP.DisplayHUD);
  PF64(7, @DP.RegisterTime, mkKeep, False);
  P64(14, @DP.StatsResetStamp, mkKeep, False);
  PF64(8, @DP.LastPlayedTime, mkMax, False);
  P32(9, @DP.MergedInto, mkKeep, False);
  PX(10, fkAliases, @DP.OtherNames);
  { ids 11..13 held former SteamIDs, HWIDs and IPs; retired in 5.1 and skipped when read }
  PS(20, @DP.PassHash);
  PS(21, @DP.PassSalt);
  P32(22, @DP.PassIter, mkKeep, False);
  PF64(23, @DP.PassSetTime, mkKeep, False);
  PS(24, @DP.Email);
  PB(25, @DP.EmailVerified);
  PS(26, @DP.EmailPending);
  PS(27, @DP.EmailCodeHash);
  PF64(28, @DP.EmailCodeExpire, mkKeep, False);
  PS(29, @DP.ResetCodeHash);
  PF64(30, @DP.ResetCodeExpire, mkKeep, False);
  PF64(31, @DP.MailLastSent, mkKeep, False);
  P32(32, @DP.MailDayKey, mkKeep, False);
  P32(33, @DP.MailSentToday, mkKeep, False);
  P32(34, @DP.LoginFailCount, mkKeep, False);
  PF64(35, @DP.LoginLockUntil, mkKeep, False);
  PX(36, fkTrusted, @DP.TrustedDevices);
  PB(37, @DP.NoTrustedDevices);
  PF64(38, @DP.LoginFailSince, mkKeep, False);
  PF64(39, @DP.MailDue, mkKeep, False);
  P32(40, @DP.ProtectionDays, mkMax);
  P32(41, @DP.ActivityForProtectDays, mkMax);
  P64(42, @DP.TimePlayed);
  P64(43, @DP.TimeAlive);
  P64(44, @DP.TimeDeath);
  P64(45, @DP.TimeOnSpectator);
  P32(46, @DP.DaysPlayed);
  P32(47, @DP.LastDayKey, mkMax, False);
  { the day a climb server counted the account among the players of the day - the later one, kept by a reset }
  P32(48, @DP.ClimbDayKey, mkMax, False);

  { core combat, objectives, matches (100..199) }
  P32(100, @DP.Points, mkKeep);
  P32(101, @DP.Kills);
  P32(102, @DP.Deaths);
  P32(103, @DP.Selfkills);
  P32(104, @DP.Assist);
  P32(105, @DP.Teamkills);
  P32(106, @DP.DeathsByFriendly);
  P32(107, @DP.PosthumousKills);
  P32(108, @DP.RevengeKills);
  P32(109, @DP.AvengerKills);
  P32(110, @DP.SaviorKills);
  P32(120, @DP.FlagsScore);
  P32(121, @DP.AlphaScore);
  P32(122, @DP.AlphaTeamScore);
  P32(123, @DP.BravoScore);
  P32(124, @DP.BravoTeamScore);
  P32(125, @DP.FlagsReturn);
  P32(126, @DP.FlagsGrab);
  P32(127, @DP.FlagsDrop);
  P32(128, @DP.FlagsThrown);
  P32(129, @DP.FlaggerKills);
  P32(130, @DP.FlaggerKillsAssist);
  P32(131, @DP.SaviorFlaggerKills);
  P32(132, @DP.FlaggerTeamkills);
  P32(133, @DP.KillsWhenHaveFlag);
  P32(134, @DP.TeamkillsWhenHaveFlag);
  P32(135, @DP.TimeHoldingFlags);
  P32(140, @DP.Wins);
  P32(141, @DP.Loses);
  P32(142, @DP.Draws);
  P32(143, @DP.LeaveLosses);
  P32(144, @DP.AlphaWins);
  P32(145, @DP.AlphaLoses);
  P32(146, @DP.BravoWins);
  P32(147, @DP.BravoLoses);
  P32(148, @DP.CharlieWins);
  P32(149, @DP.CharlieLoses);
  P32(150, @DP.DeltaWins);
  P32(151, @DP.DeltaLoses);
  P32(152, @DP.RoundsWins);
  P32(153, @DP.RoundsLose);
  P32(154, @DP.RoundsAlphaWins);
  P32(155, @DP.RoundsAlphaLoses);
  P32(156, @DP.RoundsBravoWins);
  P32(157, @DP.RoundsBravoLoses);
  P32(158, @DP.RoundsCharlieWins);
  P32(159, @DP.RoundsCharlieLoses);
  P32(160, @DP.RoundsDeltaWins);
  P32(161, @DP.RoundsDeltaLoses);

  { shooting & special weapons (200..299) }
  P32(200, @DP.Shots);
  P32(201, @DP.ShotsHits);
  P32(202, @DP.ShotsHitsFriendly);
  P32(203, @DP.ShotsHitsByFriendly);
  P32(204, @DP.ShotsHitsSelf);
  P32(205, @DP.ShotsHitsHead);
  P32(206, @DP.ShotsHitsBody);
  P32(207, @DP.ShotsHitsLeg);
  P32(208, @DP.ShotsHitsUnknown);
  P32(209, @DP.ShotsHitsFriendlyHead);
  P32(210, @DP.ShotsHitsFriendlyBody);
  P32(211, @DP.ShotsHitsFriendlyLeg);
  P32(212, @DP.ShotsHitsByFriendlyHead);
  P32(213, @DP.ShotsHitsByFriendlyBody);
  P32(214, @DP.ShotsHitsByFriendlyLeg);
  P32(215, @DP.ShotsHitsSelfHead);
  P32(216, @DP.ShotsHitsSelfBody);
  P32(217, @DP.ShotsHitsSelfLeg);
  P32(220, @DP.KnivesThrows);
  P32(221, @DP.KnivesThrowsHitsEnemy);
  P32(222, @DP.KnivesThrowsHitsSelf);
  P32(223, @DP.KnivesThrowsHitsFriends);
  P32(224, @DP.KnivesThrowsHitsByFriends);
  P32(225, @DP.KnivesStabsEnemy);
  P32(226, @DP.KnivesStabsFriendly);
  P32(227, @DP.KnivesStabsByFriendly);
  P32(228, @DP.ChainsawTimeUsedSeconds);
  P32(229, @DP.ChainsawHurtsEnemy);
  P32(230, @DP.ChainsawHurtsFriendly);
  P32(231, @DP.ChainsawHurtsByFriendly);
  P32(232, @DP.FlamethrowerShots);
  P32(233, @DP.FlamethrowerHitsEnemy);
  P32(234, @DP.FlamethrowerHitsFriendly);
  P32(235, @DP.FlamethrowerHitsSelf);
  P32(236, @DP.FlamethrowerHitsByFriendly);
  P32(237, @DP.HandsHurtsEnemy);
  P32(238, @DP.HandsHurtsFriendly);
  P32(239, @DP.HandsHurtsByFriendly);
  P32(240, @DP.NadesThrows);
  P32(241, @DP.NadeHurtsEnemy);
  P32(242, @DP.NadeHurtsFriendly);
  P32(243, @DP.NadeHurtsSelf);
  P32(244, @DP.NadeHurtsByFriendly);
  P32(245, @DP.ClusterNadesThrows);
  P32(246, @DP.ClusterNadesHurtsEnemy);
  P32(247, @DP.ClusterNadesHurtsFriendly);
  P32(248, @DP.ClusterNadesHurtsSelf);
  P32(249, @DP.ClusterNadesHurtsByFriendly);
  P32(250, @DP.M79Shots);
  P32(251, @DP.M79HurtsEnemy);
  P32(252, @DP.M79HurtsFriendly);
  P32(253, @DP.M79HurtsSelf);
  P32(254, @DP.M79HurtsByFriendly);
  P32(255, @DP.M72LAWShots);
  P32(256, @DP.M72LAWHurtsEnemy);
  P32(257, @DP.M72LAWHurtsFriendly);
  P32(258, @DP.M72LAWHurtsSelf);
  P32(259, @DP.M72LAWHurtsByFriendly);
  P32(260, @DP.BowFlamedArrowsShots);
  P32(261, @DP.BowFlamedArrowsHurtsEnemy);
  P32(262, @DP.BowFlamedArrowsHurtsFriendly);
  P32(263, @DP.BowFlamedArrowsHurtsSelf);
  P32(264, @DP.BowFlamedArrowsHurtsByFriendly);
  P32(265, @DP.M2MGHitsEnemy);
  P32(266, @DP.M2MGHitsFriendly);
  P32(267, @DP.M2MGHitsByFriendly);

  { game mode records (300..349) }
  P32(300, @DP.RamboMode.KillRamboCount);
  P32(301, @DP.RamboMode.KillsByBow);
  P32(302, @DP.RamboMode.GetsBow);
  P32(303, @DP.RamboMode.DropBow);
  P32(304, @DP.RamboMode.KillsWhenNoRambo);
  P32(305, @DP.RamboMode.DeathsWhenNoRambo);
  P64(306, @DP.RamboMode.TimeWithBow);
  P64(307, @DP.RamboMode.TimeWithoutBow);
  P32(310, @DP.HTFMode.PointsScored);
  P32(311, @DP.HTFMode.TeamPointsScored);
  P32(312, @DP.HTFMode.AlphaPointsScored);
  P32(313, @DP.HTFMode.BravoPointsScored);
  P32(314, @DP.HTFMode.AlphaTeamPointsScored);
  P32(315, @DP.HTFMode.BravoTeamPointsScored);
  P64(316, @DP.HTFMode.TimeWhenHaveFlag);
  P64(317, @DP.HTFMode.TimeWhenTeamHaveFlag);
  P64(318, @DP.HTFMode.TimeWhenNotHaveFlag);
  P64(319, @DP.HTFMode.TimeWhenTeamNotHaveFlag);
  P32(320, @DP.PointmatchMode.ExtraPoints);
  P32(321, @DP.PointmatchMode.Multi.DOUBLE_KILL);
  P32(322, @DP.PointmatchMode.Multi.TRIPLE_KILL);
  P32(323, @DP.PointmatchMode.Multi.MULTI_KILL);
  P32(324, @DP.PointmatchMode.Multi.MULTI_KILL_X2);
  P32(325, @DP.PointmatchMode.Multi.SERIAL_KILL);
  P32(326, @DP.PointmatchMode.Multi.INSANE_KILLS);
  P32(327, @DP.PointmatchMode.Multi.GIMME_MORE);
  P32(328, @DP.PointmatchMode.Multi.MASTA_KILLA);
  P32(329, @DP.PointmatchMode.Multi.STOP_IT);
  P32(330, @DP.PointmatchMode.Multi.MERCY);
  P32(331, @DP.PointmatchMode.Multi.CHEATER);

  { feats (350..399) }
  P32(350, @DP.LastStand);
  P32(351, @DP.ClutchesWon);
  P32(352, @DP.DominatingCount);
  P32(353, @DP.RevengeFeats);
  P32(354, @DP.AdvanceRoundsWon);
  P32(355, @DP.AdvanceRoundsPlayed);
  P32(356, @DP.MaxKillStreak, mkMax);
  PF32(357, @DP.LongestKillDistance, mkMax);
  PF32(358, @DP.LongestBarrettDistance, mkMax);
  PF64(359, @DP.TotalKillDistance);
  P64(360, @DP.KillDistanceCount);
  P32(361, @DP.FirstBloodCount);
  P32(362, @DP.FirstDamageCount);
  { the first kill of a survival round; 361 is the first kill of the match }
  P32(700, @DP.RoundFirstBloodCount);
  PF64(363, @DP.DamageDealt);
  PF64(364, @DP.DamageReceived);
  PF64(365, @DP.DamageFriendly);
  PF64(366, @DP.DamageFriendlyReceived);
  P32(367, @DP.ProneKills);
  P64(368, @DP.JetFlyTimeSeconds);
  P32(369, @DP.CampKills);
  P32(370, @DP.BinkRecoveryKills);
  P32(371, @DP.SpreeKills);
  P32(372, @DP.RampageKills);
  P32(373, @DP.DominatingSpreeKills);
  P32(374, @DP.UnstoppableKills);
  P32(375, @DP.GodlikeKills);
  P32(376, @DP.ShutDownKills);
  P32(377, @DP.FinisherKills);
  PF32(378, @DP.FastestCapSeconds, mkMinPos);
  P32(379, @DP.CarrierEscortKills);
  P32(380, @DP.FlagJuggles);
  P32(381, @DP.ContestedHolds);

  { v9 telemetry (400..499) }
  P32(400, @DP.LongestLifeSec, mkMax);
  P64(401, @DP.TTKSumTicks);
  P32(402, @DP.TTKCount);
  P32(403, @DP.BestTTKTicks, mkMinPos);
  P32(404, @DP.SpawnKills);
  P32(405, @DP.SpawnDeaths);
  P32(406, @DP.AirKills);
  P32(407, @DP.HeightKills);
  P32(408, @DP.VestKills);
  P32(409, @DP.GrenadeKills);
  P32(410, @DP.ExplosionMultiKills);
  P32(411, @DP.KnifeKillsLifeBest, mkMax);
  PF64(412, @DP.DistanceTraveledM);
  P32(413, @DP.BarrettLongKills);
  P32(414, @DP.LongKills100);
  P32(415, @DP.CapsUnder10s);
  P32(416, @DP.ComebackWins);
  { the league is recomputed every day, a merge keeps the one of the surviving account }
  P32(417, @DP.LeagueTier, mkKeep);
  P32(418, @DP.LeagueDivision, mkKeep);
  P32(419, @DP.LeaguePromille, mkKeep);
  P32(420, @DP.WallKills);
  P32(421, @DP.BaseDefenseKills);
  P32(422, @DP.BaseAttackKills);
  PF32(423, @DP.BestLifeDistanceM, mkMax);
  P32(424, @DP.ForcedSelfkills);
  P32(425, @DP.SelfkillsUnderFire);
  P32(426, @DP.CoverShotKills);
  P32(427, @DP.BalanceMoves);
  P32(428, @DP.BalanceVolunteers);
  PF64(429, @DP.HealRegen);
  PF64(430, @DP.HealKits);
  P32(431, @DP.HealKitCount);
  { [Bridges]: 432-444 }
  P32(432, @DP.CollateralKills);
  P32(433, @DP.BackKills);
  P32(434, @DP.BackDeaths);
  PF32(435, @DP.LongestHeadshotM, mkMax);
  PF32(436, @DP.LongestFlightKill, mkMax);
  for i := 0 to 3 do
  begin
    P32(437 + i, @DP.StanceShots[i]);
    P32(441 + i, @DP.StanceHits[i]);
  end;
  { the hits' distance and air time, the kills' air time (445-451) }
  PF64(445, @DP.HitDistSum);
  P64(446, @DP.HitDistCount);
  PF32(447, @DP.LongestHitM, mkMax);
  P64(448, @DP.HitAirTicks);
  P64(449, @DP.HitAirCount);
  P64(450, @DP.KillAirTicks);
  P64(451, @DP.KillAirCount);

  { nemesis lists are merged by a dedicated routine }
  for i := 0 to 2 do
  begin
    P32(500 + i * 2, @DP.TopVictims[i].TargetPlayerID, mkKeep);
    P32(501 + i * 2, @DP.TopVictims[i].KillCount, mkKeep);
    P32(510 + i * 2, @DP.TopNemeses[i].TargetPlayerID, mkKeep);
    P32(511 + i * 2, @DP.TopNemeses[i].KillCount, mkKeep);
  end;

  { kill streaks by their length: 600 + N, the streaks that reached N kills (650: 50 or more) }
  for i := 1 to SPREE_MAX_KILLS do
    P32(600 + i, @DP.SpreeLives[i]);

  { the kits picked up, by kind: 651 + the place in KIT_KIND_STYLES (651 medical, 652 grenade,
    653 cluster, 654 vest, 655 berserker, 656 predator, 657 flamer) }
  for i := 0 to KIT_KINDS - 1 do
    P32(651 + i, @DP.KitPickups[i]);

  { [Climb] (2400..): the runs of the account; its best times are records of their own (zs_climb) }
  P32(2400, @DP.ClimbAttempts);
  P32(2401, @DP.ClimbFinishes);
  P32(2402, @DP.ClimbResets);
  P64(2403, @DP.ClimbSeconds);

  { weapons: 1000 + slot * 16 + k }
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    k := 1000 + i * 16;
    P32(k + 0, @DP.Weapons[i].Kills);
    P32(k + 1, @DP.Weapons[i].Deaths);
    P32(k + 2, @DP.Weapons[i].Shots);
    P32(k + 3, @DP.Weapons[i].Hits);
    P32(k + 4, @DP.Weapons[i].Headshots);
    P32(k + 5, @DP.Weapons[i].HitsBody);
    P32(k + 6, @DP.Weapons[i].HitsLegs);
    P32(k + 7, @DP.Weapons[i].HitsUnknown);
    P32(k + 8, @DP.Weapons[i].HSKills);
    PF64(k + 9, @DP.Weapons[i].Damage);
    PF64(k + 10, @DP.Weapons[i].DamageReceived);
    P64(k + 11, @DP.Weapons[i].TimeUsedSeconds);
    PF32(k + 12, @DP.Weapons[i].LongestKill, mkMax);
  end;

  { reloading: 2000 + slot * 16 + k }
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    k := 2000 + i * 16;
    P32(k + 0, @DP.Weapons[i].Reloads);
    P32(k + 1, @DP.Weapons[i].ReloadsManual);
    P32(k + 2, @DP.Weapons[i].RoundsDropped);
    P32(k + 3, @DP.Weapons[i].ReloadsDone);
    P32(k + 4, @DP.Weapons[i].ReloadsCut);
    P32(k + 5, @DP.Weapons[i].ReloadDeaths);
    P32(k + 6, @DP.Weapons[i].ReloadTimed);
    P64(k + 7, @DP.Weapons[i].ReloadTicks);
    P64(k + 8, @DP.Weapons[i].ReloadNormTicks);
    P32(k + 9, @DP.Weapons[i].ReloadEnds);
    P64(k + 10, @DP.Weapons[i].ReloadDoneMille);
    P64(k + 11, @DP.Weapons[i].ReloadDeathMille);
    P64(k + 12, @DP.Weapons[i].ReloadTicksAll);
  end;

  { rating systems: kept on merge, reset with stats }
  for i := 0 to RF_COUNT - 1 do
  begin
    k := 1400 + i * 8;
    PF64(k + 0, @DP.Glicko[i].R, mkKeep);
    PF64(k + 1, @DP.Glicko[i].RD, mkKeep);
    PF64(k + 2, @DP.Glicko[i].Vol, mkKeep);
    PF64(k + 3, @DP.Glicko[i].LastUpdate, mkKeep);
    P32(k + 4, @DP.Glicko[i].Games, mkKeep);
    k := 1430 + i * 4;
    PF64(k + 0, @DP.OpenSkill[i].Mu, mkKeep);
    PF64(k + 1, @DP.OpenSkill[i].Sigma, mkKeep);
    P32(k + 2, @DP.OpenSkill[i].Games, mkKeep);
    k := 1441 + i * 3;   { 1441..1448, the gap between OpenSkill and the mode statistics }
    PF64(k + 0, @DP.Mmr[i].R, mkKeep);
    P32(k + 1, @DP.Mmr[i].Games, mkKeep);
  end;

  for i := 0 to 6 do
  begin
    k := 1450 + i * 8;
    P32(k + 0, @DP.ModeStats[i].Kills);
    P32(k + 1, @DP.ModeStats[i].Deaths);
    P32(k + 2, @DP.ModeStats[i].Wins);
    P32(k + 3, @DP.ModeStats[i].Loses);
    P32(k + 4, @DP.ModeStats[i].Draws);
    P32(k + 5, @DP.ModeStats[i].Caps);
    P64(k + 6, @DP.ModeStats[i].TimePlayed);
  end;

  for i := 0 to 2 do
  begin
    k := 1510 + i * 8;
    P32(k + 0, @DP.Period[i].Key, mkKeep);
    P32(k + 1, @DP.Period[i].Kills, mkKeep);
    P32(k + 2, @DP.Period[i].Deaths, mkKeep);
    P32(k + 3, @DP.Period[i].PointsDelta, mkKeep);
    P32(k + 4, @DP.Period[i].Caps, mkKeep);
    P32(k + 5, @DP.Period[i].Wins, mkKeep);
    P32(k + 6, @DP.Period[i].Headshots, mkKeep);
    P64(k + 7, @DP.Period[i].TimePlayed, mkKeep);
  end;

  P32(1540, @DP.SeasonId, mkKeep, False);
  P32(1541, @DP.SeasonPoints, mkKeep);
  P32(1542, @DP.SeasonKills, mkKeep);
  P32(1543, @DP.SeasonDeaths, mkKeep);
  P32(1544, @DP.SeasonCaps, mkKeep);
  P32(1545, @DP.SeasonWins, mkKeep);
  P64(1546, @DP.SeasonTime, mkKeep);
  PX(1550, fkBadges, @DP.Badges);
  PX(1551, fkAchievements, @DP.Achievements);
  PS(1560, @DP.Claims);
  PF64(1561, @DP.MovedAt, mkKeep, False);
  PS(1562, @DP.SteamClaim);
  PF64(1563, @DP.NetSince, mkKeep, False);
  PS(1564, @DP.ClaimOut);
end;

procedure RegisterMapFields;
var
  i: LongInt;
begin
  M32(1, @DM.ID, mkKeep, False);
  AddDef(MapFields, @DM, 2, fkString, @DM.MapName, mkKeep, False);
  AddDef(MapFields, @DM, 3, fkDouble, @DM.FirstPlayedTime, mkKeep, False);
  AddDef(MapFields, @DM, 4, fkDouble, @DM.LastPlayedTime, mkKeep, False);
  AddDef(MapFields, @DM, 5, fkInt64, @DM.StatsResetStamp, mkKeep, False);
  M32(10, @DM.Kills);
  M32(11, @DM.Selfkills);
  M32(12, @DM.ActiveMapPlays);
  M32(13, @DM.ActiveTimePlays);
  M32(14, @DM.AlphaWins);
  M32(15, @DM.BravoWins);
  M32(16, @DM.CharlieWins);
  M32(17, @DM.DeltaWins);
  M32(18, @DM.Draws);
  M32(19, @DM.AlphaRoundWins);
  M32(20, @DM.BravoRoundWins);
  M32(21, @DM.CharlieRoundWins);
  M32(22, @DM.DeltaRoundWins);
  M32(23, @DM.FlagsGrabs);
  M32(24, @DM.FlagsReturns);
  M32(25, @DM.FlagsDrop);
  M32(26, @DM.FlagsThrown);
  M32(27, @DM.FlagsScore);
  M32(28, @DM.JoinGameCount);
  M32(29, @DM.LeaveGameCount);
  M32(30, @DM.KickedCount);
  M32(31, @DM.JoinToSpectator);
  MF32(32, @DM.FastestCapSeconds);
  AddDef(MapFields, @DM, 33, fkString, @DM.FastestCapHolder, mkKeep, True);
  M32(34, @DM.ComebackMatches);
  M32(35, @DM.CloseMatches);
  M32(36, @DM.MatchesAborted);
  M32(37, @DM.LoadCount);
  { [Climb] (300..): the kind and the difficulty are the admin's, and the first finisher is history:
    a reset of the statistics keeps them }
  M32(300, @DM.ClimbType, mkKeep, False);
  M32(301, @DM.ClimbTier, mkKeep, False);
  M32(302, @DM.ClimbAttempts);
  M32(303, @DM.ClimbFinishes);
  M32(304, @DM.ClimbResets);
  M64(305, @DM.ClimbSeconds);
  M32(306, @DM.ClimbFirstId, mkKeep, False);
  AddDef(MapFields, @DM, 307, fkDouble, @DM.ClimbFirstTime, mkKeep, False);
  M32(308, @DM.ClimbMinTicks, mkKeep, False);
  AddDef(MapFields, @DM, 309, fkString, @DM.ClimbZones, mkKeep, False);
  AddDef(MapFields, @DM, 310, fkFinishHistory, @DM.ClimbFinishHistory, mkKeep, True);
  { the map gives points with [Climb] RankedMaps = marked - the admin's, kept like the tier }
  M32(311, @DM.ClimbRanked, mkKeep, False);
  MF64(38, @DM.CapTimeSum);
  M32(39, @DM.CapTimeCount);
  M64(40, @DM.MatchDurationSum);
  M64(41, @DM.HumansSampleSum);
  M32(42, @DM.HumansSampleCount);
  M32(43, @DM.VoteStarts);
  M32(240, @DM.VotesPassed);
  M32(241, @DM.VotedIn);
  M64(242, @DM.EndHumansSum);
  M64(243, @DM.StayedHumansSum);
  M32(244, @DM.RetentionCount);
  MF64(245, @DM.HealRegen);
  M32(246, @DM.ScoreCount);
  M64(247, @DM.ScoreBase);
  for i := 0 to 9 do
  begin
    M64(220 + i, @DM.CurveSum[i]);
    M32(230 + i, @DM.CurveSecs[i]);
  end;
  M64(48, @DM.ScoreSum);
  M32(49, @DM.MatchDurationCount);
  M64(51, @DM.MatchDurationBase);
  MF32(60, @DM.AlphaFlagX, False);
  MF32(61, @DM.AlphaFlagY, False);
  MF32(62, @DM.BravoFlagX, False);
  MF32(63, @DM.BravoFlagY, False);
  MF32(44, @DM.MinX, False);
  MF32(45, @DM.MinY, False);
  MF32(46, @DM.MaxX, False);
  MF32(47, @DM.MaxY, False);
  AddDef(MapFields, @DM, 50, fkHeat, @DM.Heat, mkKeep, True);
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    M32(100 + i, @DM.WeaponKills[i]);
    M32(130 + i, @DM.WeaponPicks[i]);
    M32(160 + i, @DM.WeaponPicksTeam[1, i]);
    M32(190 + i, @DM.WeaponPicksTeam[2, i]);
  end;
end;

procedure RegisterServerFields;
var
  i, j, k: LongInt;
begin
  S32(1, @DS.PeakOnlineCount);
  S64(2, @DS.PeakOnlineDurationSec);
  SF64(3, @DS.PeakOnlineDate);
  S64(4, @DS.StatsResetStamp);
  for i := 0 to 23 do
    S64(10 + i, @DS.HourlyActivity[i]);
  for i := 0 to 6 do
    for j := 0 to 23 do
      S64(40 + i * 24 + j, @DS.WeekdayHour[i, j]);
  for i := 0 to WSLOT_COUNT - 1 do
    for j := 0 to WSLOT_COUNT - 1 do
      S32(300 + i * WSLOT_COUNT + j, @DS.Matchups[i, j]);
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    k := 800 + i * 10;
    for j := 0 to 4 do
      S64(k + j, @DS.WeaponGlobal[i].DistBucket[j]);
    SF64(k + 5, @DS.WeaponGlobal[i].KillDistSum);
    S64(k + 6, @DS.WeaponGlobal[i].KillDistCount);
    S64(k + 7, @DS.WeaponGlobal[i].TTKSumTicks);
    S64(k + 8, @DS.WeaponGlobal[i].TTKCount);
    S64(k + 9, @DS.WeaponGlobal[i].VestKills);
    S64(1020 + i, @DS.WeaponGlobal[i].Picks);
    for j := 1 to 4 do
      S64(1400 + i * 4 + j - 1, @DS.WeaponGlobal[i].PicksTeam[j]);
  end;
  for i := 0 to 3 do
    for j := 0 to 2 do
    begin
      k := 1100 + i * 18 + j * 6;
      S64(k + 0, @DS.HitModel[i, j].N);
      SF64(k + 1, @DS.HitModel[i, j].SumX);
      SF64(k + 2, @DS.HitModel[i, j].SumY);
      SF64(k + 3, @DS.HitModel[i, j].SumXX);
      SF64(k + 4, @DS.HitModel[i, j].SumYY);
      SF64(k + 5, @DS.HitModel[i, j].SumXY);
    end;
  AddDef(ServerFields, @DS, 1200, fkDaily, @DS.Daily, mkKeep, False);
  S32(1300, @DS.NextProfileID);
  S32(1301, @DS.NextMapID);
  S32(2100, @DS.ClimbNextRun);
  S32(1302, @DS.NextSeasonId);
  S32(1303, @DS.SeasonId);
  SF64(1304, @DS.SeasonStart);
  SF64(1305, @DS.SeasonEnd);
  S32(1306, @DS.LastBalanceDay);
  S32(1307, @DS.LastCheckpointsDay);
  SF64(1308, @DS.LastAutoBackup);
  SF64(1312, @DS.CheckWaitSince);
  S64(1309, @DS.TotalMatches);
  AddDef(ServerFields, @DS, 1310, fkBool, @DS.MatchupsFixed, mkKeep, False);
  AddDef(ServerFields, @DS, 1311, fkBool, @DS.MatchLengthsSplit, mkKeep, False);
  AddDef(ServerFields, @DS, 1313, fkBool, @DS.ScoresSplit, mkKeep, False);
  S64(1318, @DS.ScoreFixes);
  S64(1319, @DS.VoidedCaptures);
  S64(1320, @DS.BalPredCount);
  SF64(1321, @DS.BalBrierSum);
  SF64(1322, @DS.PointsFixedAt);
  for i := 0 to 9 do
  begin
    S64(1330 + i, @DS.BalBinCount[i]);
    S64(1340 + i, @DS.BalBinWins[i]);
  end;
end;

procedure PM32(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(PlayerMapFields, @DPM, Id, fkInt32, Addr, Merge, Stat); end;
procedure PMF64(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(PlayerMapFields, @DPM, Id, fkDouble, Addr, Merge, Stat); end;
procedure PMF32(Id: Word; Addr: Pointer; Merge: TMergeKind = mkSum; Stat: Boolean = True);
begin AddDef(PlayerMapFields, @DPM, Id, fkSingle, Addr, Merge, Stat); end;

{ a counter of the player-on-map record (added up, a statistic) that follows the account's counter
  at PAddr, of the same Kind (PMFollows) }
procedure PMFollow(Id: Word; RAddr, PAddr: Pointer; Kind: TFieldKind);
var
  n: LongInt;
begin
  AddDef(PlayerMapFields, @DPM, Id, Kind, RAddr, mkSum, True);
  n := Length(PMFollows);
  if n >= PM_FOLLOW_MAX then
    raise Exception.CreateFmt('zs_fields: more than %d counters follow the account''s', [PM_FOLLOW_MAX]);
  SetLength(PMFollows, n + 1);
  PMFollows[n].Id := Id;
  PMFollows[n].Kind := Kind;
  PMFollows[n].ProfileOffset := PtrUInt(PAddr) - PtrUInt(@DP);
  PMFollows[n].RecordOffset := PtrUInt(RAddr) - PtrUInt(@DPM);
end;

{ [Matrix]: the distances and times to kill of an account's weapons, the fields of maps added with
  it, the player-on-map records and the entries of their lists }
procedure RegisterMatrixFields;
var
  i, j, k: LongInt;
begin
  { the kills of the account with each weapon as the server keeps them (TWeaponGlobal):
    3000 + slot * 16 + k }
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    k := 3000 + i * 16;
    for j := 0 to 4 do
      P32(k + j, @DP.Weapons[i].DistBucket[j]);
    PF64(k + 5, @DP.Weapons[i].KillDistSum);
    P32(k + 6, @DP.Weapons[i].KillDistCount);
    P64(k + 7, @DP.Weapons[i].TTKSumTicks);
    P32(k + 8, @DP.Weapons[i].TTKCount);
    P32(k + 9, @DP.Weapons[i].VestKills);
  end;
  { [Bridges]: the hits' distance and air time and the kills' air time of each weapon:
    4000 + slot * 16 + k }
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    k := 4000 + i * 16;
    PF64(k + 0, @DP.Weapons[i].HitDistSum);
    P32(k + 1, @DP.Weapons[i].HitDistCount);
    PF32(k + 2, @DP.Weapons[i].LongestHit, mkMax);
    P64(k + 3, @DP.Weapons[i].HitAirTicks);
    P32(k + 4, @DP.Weapons[i].HitAirCount);
    P64(k + 5, @DP.Weapons[i].KillAirTicks);
    P32(k + 6, @DP.Weapons[i].KillAirCount);
  end;

  { maps (260..299): the date is no statistic, a reset keeps it }
  AddDef(MapFields, @DM, 260, fkDouble, @DM.LastLoadedTime, mkMax, False);
  for i := 1 to 4 do
    M32(260 + i, @DM.RoundsElimination[i]);
  M32(265, @DM.RoundsLastStanding);
  M32(266, @DM.RoundsCapture);
  M32(267, @DM.RoundsNoSurvivor);
  M32(268, @DM.RoundsMapChange);
  for i := 1 to 4 do
    M32(268 + i, @DM.KillsByTeam[i]);
  AddDef(MapFields, @DM, 273, fkMatchups, @DM.Matchups, mkKeep, True);
  { [Bridges]: the hits and kills of the map measured from where their bullet was made }
  MF64(274, @DM.HitDistSum);
  M64(275, @DM.HitDistCount);
  AddDef(MapFields, @DM, 276, fkSingle, @DM.LongestHit, mkMax, True);
  M64(277, @DM.HitAirTicks);
  M64(278, @DM.HitAirCount);
  M64(279, @DM.KillAirTicks);
  M64(280, @DM.KillAirCount);

  { the player-on-map record: the key, the dates, the counters, the lists }
  PM32(1, @DPM.AccountId, mkKeep, False);
  AddDef(PlayerMapFields, @DPM, 2, fkString, @DPM.MapName, mkKeep, False);
  PMF64(3, @DPM.FirstPlayed, mkMinPos, False);
  PMF64(4, @DPM.LastPlayed, mkMax, False);
  AddDef(PlayerMapFields, @DPM, 10, fkInt64, @DPM.TimePlayed, mkSum, True);
  PM32(11, @DPM.Matches);
  PM32(12, @DPM.Wins);
  PM32(13, @DPM.Losses);
  PM32(14, @DPM.Draws);
  PM32(15, @DPM.RoundsWon);
  PM32(16, @DPM.RoundsLost);
  PM32(17, @DPM.Kills);
  PM32(18, @DPM.Deaths);
  PM32(19, @DPM.Selfkills);
  PM32(20, @DPM.Teamkills);
  PM32(21, @DPM.Assists);
  PM32(22, @DPM.Points);
  PM32(23, @DPM.Caps);
  PM32(24, @DPM.Returns);
  PM32(25, @DPM.Grabs);
  PM32(26, @DPM.Shots);
  PM32(27, @DPM.Hits);
  PM32(28, @DPM.HitsHead);
  PM32(29, @DPM.HitsBody);
  PM32(30, @DPM.HitsLegs);
  PMF64(31, @DPM.DamageDealt);
  PMF64(32, @DPM.DamageReceived);
  PMF64(33, @DPM.HealRegen);
  PM32(34, @DPM.BestStreak, mkMax);
  PM32(35, @DPM.FirstBloods);
  PM32(36, @DPM.RoundFirstBloods);
  PM32(37, @DPM.LastStands);
  AddDef(PlayerMapFields, @DPM, 38, fkSingle, @DPM.LongestKill, mkMax, True);
  AddDef(PlayerMapFields, @DPM, 50, fkPMWeapons, @DPM.Weapons, mkKeep, True);
  AddDef(PlayerMapFields, @DPM, 51, fkPMRivals, @DPM.Rivals, mkKeep, True);
  AddDef(PlayerMapFields, @DPM, 52, fkPMMatchups, @DPM.Matchups, mkKeep, True);
  AddDef(PlayerMapFields, @DPM, 53, fkHeat, @DPM.Heat, mkKeep, True);

  { what else the account's own statistics count, the same way on the map (60-199): the counters
    that follow the account's (PMFollow), and the bests and counts the engine keeps itself
    (zs_engine_matrix.inc) }
  { lives, time and movement (60-69) }
  PMFollow(60, @DPM.TimeAlive, @DP.TimeAlive, fkInt64);
  PM32(61, @DPM.LongestLife, mkMax);
  PM32(62, @DPM.TeamkillDeaths);
  PMFollow(63, @DPM.Traveled, @DP.DistanceTraveledM, fkDouble);
  PMF32(64, @DPM.BestLifeDistance, mkMax);
  PMFollow(65, @DPM.JetTime, @DP.JetFlyTimeSeconds, fkInt64);
  { damage, hits and healing (70-89) }
  PMFollow(70, @DPM.DamageFriendly, @DP.DamageFriendly, fkDouble);
  PMFollow(71, @DPM.DamageFriendlyReceived, @DP.DamageFriendlyReceived, fkDouble);
  PMFollow(72, @DPM.HitsUnknown, @DP.ShotsHitsUnknown, fkInt32);
  PMFollow(73, @DPM.FriendlyHits, @DP.ShotsHitsFriendly, fkInt32);
  PMFollow(74, @DPM.FriendlyHitsHead, @DP.ShotsHitsFriendlyHead, fkInt32);
  PMFollow(75, @DPM.FriendlyHitsBody, @DP.ShotsHitsFriendlyBody, fkInt32);
  PMFollow(76, @DPM.FriendlyHitsLegs, @DP.ShotsHitsFriendlyLeg, fkInt32);
  PMFollow(77, @DPM.HitsByFriendly, @DP.ShotsHitsByFriendly, fkInt32);
  PMFollow(78, @DPM.SelfHits, @DP.ShotsHitsSelf, fkInt32);
  PMFollow(79, @DPM.FirstDamages, @DP.FirstDamageCount, fkInt32);
  PMF64(80, @DPM.HealKits);
  PM32(81, @DPM.HealKitCount);
  { the kits by kind: 82 + the place in KIT_KIND_STYLES (82 medical ... 88 flamer) }
  for i := 0 to KIT_KINDS - 1 do
    PM32(82 + i, @DPM.KitPickups[i]);
  { kills (90-139) }
  PMFollow(90, @DPM.PosthumousKills, @DP.PosthumousKills, fkInt32);
  PMFollow(91, @DPM.RevengeKills, @DP.RevengeKills, fkInt32);
  PMFollow(92, @DPM.AvengerKills, @DP.AvengerKills, fkInt32);
  PMFollow(93, @DPM.SaviorKills, @DP.SaviorKills, fkInt32);
  PMFollow(94, @DPM.Dominations, @DP.DominatingCount, fkInt32);
  PMFollow(95, @DPM.DominationsEnded, @DP.RevengeFeats, fkInt32);
  PMFollow(96, @DPM.ShutDowns, @DP.ShutDownKills, fkInt32);
  PMFollow(97, @DPM.Finishers, @DP.FinisherKills, fkInt32);
  PMFollow(98, @DPM.GrenadeKills, @DP.GrenadeKills, fkInt32);
  PMFollow(99, @DPM.ExplosionMultiKills, @DP.ExplosionMultiKills, fkInt32);
  PMFollow(100, @DPM.WallKills, @DP.WallKills, fkInt32);
  PM32(101, @DPM.CoverShotKills);
  PMFollow(102, @DPM.BinkRecoveryKills, @DP.BinkRecoveryKills, fkInt32);
  PMFollow(103, @DPM.ProneKills, @DP.ProneKills, fkInt32);
  PMFollow(104, @DPM.AirKills, @DP.AirKills, fkInt32);
  PMFollow(105, @DPM.HeightKills, @DP.HeightKills, fkInt32);
  PMFollow(106, @DPM.CampKills, @DP.CampKills, fkInt32);
  PMFollow(107, @DPM.VestKills, @DP.VestKills, fkInt32);
  PMFollow(108, @DPM.SpawnKills, @DP.SpawnKills, fkInt32);
  PMFollow(109, @DPM.SpawnDeaths, @DP.SpawnDeaths, fkInt32);
  PMFollow(110, @DPM.LongKills100, @DP.LongKills100, fkInt32);
  PMFollow(111, @DPM.BarrettLongKills, @DP.BarrettLongKills, fkInt32);
  PMF32(112, @DPM.LongestBarrett, mkMax);
  PMFollow(113, @DPM.KillDistSum, @DP.TotalKillDistance, fkDouble);
  PMFollow(114, @DPM.KillDistCount, @DP.KillDistanceCount, fkInt64);
  PMFollow(115, @DPM.TTKSumTicks, @DP.TTKSumTicks, fkInt64);
  PMFollow(116, @DPM.TTKCount, @DP.TTKCount, fkInt32);
  PM32(117, @DPM.BestTTKTicks, mkMinPos);
  PM32(118, @DPM.KnifeStreak, mkMax);
  PM32(119, @DPM.ForcedSelfkills);
  PM32(120, @DPM.SelfkillsUnderFire);
  PMFollow(121, @DPM.BaseDefenseKills, @DP.BaseDefenseKills, fkInt32);
  PMFollow(122, @DPM.BaseAttackKills, @DP.BaseAttackKills, fkInt32);
  PMFollow(123, @DPM.DoubleKills, @DP.PointmatchMode.Multi.DOUBLE_KILL, fkInt32);
  PMFollow(124, @DPM.TripleKills, @DP.PointmatchMode.Multi.TRIPLE_KILL, fkInt32);
  PMFollow(125, @DPM.MultiKills, @DP.PointmatchMode.Multi.MULTI_KILL, fkInt32);
  PMFollow(126, @DPM.MultiKillsX2, @DP.PointmatchMode.Multi.MULTI_KILL_X2, fkInt32);
  PMFollow(127, @DPM.SerialKills, @DP.PointmatchMode.Multi.SERIAL_KILL, fkInt32);
  PMFollow(128, @DPM.InsaneKills, @DP.PointmatchMode.Multi.INSANE_KILLS, fkInt32);
  PMFollow(129, @DPM.GimmeMore, @DP.PointmatchMode.Multi.GIMME_MORE, fkInt32);
  PMFollow(130, @DPM.MastaKilla, @DP.PointmatchMode.Multi.MASTA_KILLA, fkInt32);
  PMFollow(131, @DPM.StopIt, @DP.PointmatchMode.Multi.STOP_IT, fkInt32);
  { flags (140-159) }
  PMFollow(140, @DPM.FlagDrops, @DP.FlagsDrop, fkInt32);
  PMFollow(141, @DPM.FlagThrows, @DP.FlagsThrown, fkInt32);
  PMFollow(142, @DPM.FlaggerKills, @DP.FlaggerKills, fkInt32);
  PM32(143, @DPM.FlaggerAssists);
  PMFollow(144, @DPM.FlagDefenses, @DP.SaviorFlaggerKills, fkInt32);
  PMFollow(145, @DPM.KillsWithFlag, @DP.KillsWhenHaveFlag, fkInt32);
  PM32(146, @DPM.FlaggerTeamkills);
  PM32(147, @DPM.TeamkillsWithFlag);
  PMFollow(148, @DPM.FlagHoldTime, @DP.TimeHoldingFlags, fkInt32);
  PMF32(149, @DPM.FastestCap, mkMinPos);
  PMFollow(150, @DPM.CapsUnder10s, @DP.CapsUnder10s, fkInt32);
  PMFollow(151, @DPM.EscortKills, @DP.CarrierEscortKills, fkInt32);
  PMFollow(152, @DPM.FlagJuggles, @DP.FlagJuggles, fkInt32);
  PMFollow(153, @DPM.ContestedHolds, @DP.ContestedHolds, fkInt32);
  PM32(154, @DPM.HtfPoints);
  PMFollow(155, @DPM.HtfHoldTime, @DP.HTFMode.TimeWhenHaveFlag, fkInt64);
  PMFollow(156, @DPM.HtfTeamHoldTime, @DP.HTFMode.TimeWhenTeamHaveFlag, fkInt64);
  { matches and rounds (160-169) }
  PM32(160, @DPM.LeaveLosses);
  PM32(161, @DPM.AlphaWins);
  PM32(162, @DPM.AlphaLosses);
  PM32(163, @DPM.BravoWins);
  PM32(164, @DPM.BravoLosses);
  PM32(165, @DPM.ComebackWins);
  PM32(166, @DPM.ClutchesWon);
  PM32(167, @DPM.AdvanceRoundsWon);
  PM32(168, @DPM.AdvanceRoundsPlayed);
  { the special weapons (170-179) }
  PM32(170, @DPM.KnifeThrows);
  PMFollow(171, @DPM.KnifeThrowHits, @DP.KnivesThrowsHitsEnemy, fkInt32);
  PMFollow(172, @DPM.KnifeStabs, @DP.KnivesStabsEnemy, fkInt32);
  PMFollow(173, @DPM.NadeSelfHits, @DP.NadeHurtsSelf, fkInt32);
  PMFollow(174, @DPM.BowKills, @DP.RamboMode.KillsByBow, fkInt32);
  PMFollow(175, @DPM.BowTime, @DP.RamboMode.TimeWithBow, fkInt64);
  PMFollow(176, @DPM.RamboKills, @DP.RamboMode.KillRamboCount, fkInt32);
  { [Bridges]: 200-210 }
  PMFollow(200, @DPM.CollateralKills, @DP.CollateralKills, fkInt32);
  PMFollow(201, @DPM.BackKills, @DP.BackKills, fkInt32);
  PMFollow(202, @DPM.BackDeaths, @DP.BackDeaths, fkInt32);
  for i := 0 to 3 do
  begin
    PMFollow(203 + i, @DPM.StanceShots[i], @DP.StanceShots[i], fkInt32);
    PMFollow(207 + i, @DPM.StanceHits[i], @DP.StanceHits[i], fkInt32);
  end;
  { the hits' distance and air time, the kills' air time (211-216) }
  PMFollow(211, @DPM.HitDistSum, @DP.HitDistSum, fkDouble);
  PMFollow(212, @DPM.HitDistCount, @DP.HitDistCount, fkInt64);
  PMFollow(213, @DPM.HitAirTicks, @DP.HitAirTicks, fkInt64);
  PMFollow(214, @DPM.HitAirCount, @DP.HitAirCount, fkInt64);
  PMFollow(215, @DPM.KillAirTicks, @DP.KillAirTicks, fkInt64);
  PMFollow(216, @DPM.KillAirCount, @DP.KillAirCount, fkInt64);
  PMF32(217, @DPM.LongestHit, mkMax);

  { the entries of the lists: the key is kept, the counters add up, a date takes the later one }
  AddDef(PMWeaponFields, @DPW, 1, fkInt32, @DPW.Slot, mkKeep, False);
  AddDef(PMWeaponFields, @DPW, 2, fkInt32, @DPW.Kills, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 3, fkInt32, @DPW.Deaths, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 4, fkInt32, @DPW.Shots, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 5, fkInt32, @DPW.Hits, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 6, fkInt32, @DPW.Headshots, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 7, fkDouble, @DPW.Damage, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 8, fkInt32, @DPW.TimeUsed, mkSum, True);
  { [Bridges]: the weapon's hits and kills measured from where their bullet was made }
  AddDef(PMWeaponFields, @DPW, 9, fkDouble, @DPW.HitDistSum, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 10, fkInt32, @DPW.HitDistCount, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 11, fkSingle, @DPW.LongestHit, mkMax, True);
  AddDef(PMWeaponFields, @DPW, 12, fkInt32, @DPW.HitAirTicks, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 13, fkInt32, @DPW.HitAirCount, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 14, fkInt32, @DPW.KillAirTicks, mkSum, True);
  AddDef(PMWeaponFields, @DPW, 15, fkInt32, @DPW.KillAirCount, mkSum, True);
  AddDef(PMRivalFields, @DPR, 1, fkInt32, @DPR.Id, mkKeep, False);
  AddDef(PMRivalFields, @DPR, 2, fkInt32, @DPR.Kills, mkSum, True);
  AddDef(PMRivalFields, @DPR, 3, fkInt32, @DPR.Deaths, mkSum, True);
  AddDef(PMRivalFields, @DPR, 4, fkSingle, @DPR.DamageDealt, mkSum, True);
  AddDef(PMRivalFields, @DPR, 5, fkSingle, @DPR.DamageTaken, mkSum, True);
  AddDef(PMRivalFields, @DPR, 6, fkDouble, @DPR.LastFight, mkMax, False);
  { the points won from the rival and lost to him }
  AddDef(PMRivalFields, @DPR, 7, fkInt32, @DPR.PointsWon, mkSum, True);
  AddDef(PMRivalFields, @DPR, 8, fkInt32, @DPR.PointsLost, mkSum, True);
  AddDef(PMMatchupFields, @DPX, 1, fkInt32, @DPX.Mine, mkKeep, False);
  AddDef(PMMatchupFields, @DPX, 2, fkInt32, @DPX.Theirs, mkKeep, False);
  AddDef(PMMatchupFields, @DPX, 3, fkInt32, @DPX.Wins, mkSum, True);
  AddDef(PMMatchupFields, @DPX, 4, fkInt32, @DPX.Losses, mkSum, True);
  AddDef(MatchupCellFields, @DMC, 1, fkInt32, @DMC.Killer, mkKeep, False);
  AddDef(MatchupCellFields, @DMC, 2, fkInt32, @DMC.Victim, mkKeep, False);
  AddDef(MatchupCellFields, @DMC, 3, fkInt32, @DMC.Kills, mkSum, True);
end;

{ ---------------- generic encode / decode ---------------- }

procedure EncodeEntries(var W: TWriter; First: Pointer; Count, Size: LongInt; const Defs: TFieldDefArray); forward;

procedure EncodeFields(var W: TWriter; Base: Pointer; const Defs: TFieldDefArray);
var
  i, j: LongInt;
  Ptr: Pointer;
  V32: LongInt;
  V64: Int64;
  VF32: Single;
  VF64: Double;
  Sub: TWriter;
  Aliases: ^TOtherDataArray;
  Trusted: ^TTrustedDeviceArray;
  Badges: ^TSeasonBadgeArray;
  Ach: ^TAchievementArray;
  Heat: ^THeatCellArray;
  Daily: ^TDailyStatArray;
  Weps: ^TPMWeaponArray;
  Rivs: ^TPMRivalArray;
  Mups: ^TPMMatchupArray;
  Cells: ^TMatchupCellArray;
  Blob: AnsiString;
begin
  for i := 0 to High(Defs) do
  begin
    Ptr := Pointer(PtrUInt(Base) + Defs[i].Offset);
    case Defs[i].Kind of
      fkInt32:
        begin
          V32 := PLongInt(Ptr)^;
          if V32 = 0 then Continue;
          WU16(W, Defs[i].Id); WU8(W, T_I32); WI32(W, V32);
        end;
      fkInt64:
        begin
          V64 := PInt64(Ptr)^;
          if V64 = 0 then Continue;
          WU16(W, Defs[i].Id); WU8(W, T_I64); WI64(W, V64);
        end;
      fkSingle:
        begin
          VF32 := PSingle(Ptr)^;
          if VF32 = 0 then Continue;
          WU16(W, Defs[i].Id); WU8(W, T_F32); WF32(W, VF32);
        end;
      fkDouble:
        begin
          VF64 := PDouble(Ptr)^;
          if VF64 = 0 then Continue;
          WU16(W, Defs[i].Id); WU8(W, T_F64); WF64(W, VF64);
        end;
      fkBool:
        begin
          if not PBoolean(Ptr)^ then Continue;
          WU16(W, Defs[i].Id); WU8(W, T_BOOL); WU8(W, 1);
        end;
      fkString:
        begin
          if PAnsiString(Ptr)^ = '' then Continue;
          WU16(W, Defs[i].Id); WU8(W, T_STR); WStr16(W, PAnsiString(Ptr)^);
        end;
      fkAliases, fkTrusted, fkBadges, fkAchievements, fkHeat, fkDaily, fkPMWeapons, fkPMRivals, fkPMMatchups,
      fkMatchups, fkFinishHistory:
        begin
          WInit(Sub, 256);
          case Defs[i].Kind of
            fkFinishHistory:
              begin
                if Length(TFinishHistory(Ptr^)) = 0 then Continue;
                WU32(Sub, Length(TFinishHistory(Ptr^)));
                WRaw(Sub, @TFinishHistory(Ptr^)[0], Length(TFinishHistory(Ptr^)) * SizeOf(TFinishSeries));
              end;
            fkPMWeapons:
              begin
                Weps := Ptr;
                if Length(Weps^) = 0 then Continue;
                EncodeEntries(Sub, @Weps^[0], Length(Weps^), SizeOf(TPMWeapon), PMWeaponFields);
              end;
            fkPMRivals:
              begin
                Rivs := Ptr;
                if Length(Rivs^) = 0 then Continue;
                EncodeEntries(Sub, @Rivs^[0], Length(Rivs^), SizeOf(TPMRival), PMRivalFields);
              end;
            fkPMMatchups:
              begin
                Mups := Ptr;
                if Length(Mups^) = 0 then Continue;
                EncodeEntries(Sub, @Mups^[0], Length(Mups^), SizeOf(TPMMatchup), PMMatchupFields);
              end;
            fkMatchups:
              begin
                Cells := Ptr;
                if Length(Cells^) = 0 then Continue;
                EncodeEntries(Sub, @Cells^[0], Length(Cells^), SizeOf(TMatchupCell), MatchupCellFields);
              end;
            fkAliases:
              begin
                Aliases := Ptr;
                if Length(Aliases^) = 0 then Continue;
                WU32(Sub, Length(Aliases^));
                for j := 0 to High(Aliases^) do
                  WRaw(Sub, @Aliases^[j], SizeOf(TOtherData));
              end;
            fkTrusted:
              begin
                Trusted := Ptr;
                if Length(Trusted^) = 0 then Continue;
                WU32(Sub, Length(Trusted^));
                for j := 0 to High(Trusted^) do
                begin
                  WStr16(Sub, Trusted^[j].HWID);
                  WStr16(Sub, Trusted^[j].IPPrefix);
                  WF64(Sub, Trusted^[j].Expire);
                  WF64(Sub, Trusted^[j].LastUsed);
                end;
              end;
            fkBadges:
              begin
                Badges := Ptr;
                if Length(Badges^) = 0 then Continue;
                WU32(Sub, Length(Badges^));
                for j := 0 to High(Badges^) do
                begin
                  WI32(Sub, Badges^[j].SeasonId);
                  WI32(Sub, Badges^[j].Place);
                end;
              end;
            fkAchievements:
              begin
                Ach := Ptr;
                if Length(Ach^) = 0 then Continue;
                WU32(Sub, Length(Ach^));
                for j := 0 to High(Ach^) do
                begin
                  WI32(Sub, Ach^[j].Id);
                  WF64(Sub, Ach^[j].Date);
                end;
              end;
            fkHeat:
              begin
                Heat := Ptr;
                if Length(Heat^) = 0 then Continue;
                WU32(Sub, Length(Heat^));
                for j := 0 to High(Heat^) do
                begin
                  WI32(Sub, Heat^[j].Cell);
                  WI32(Sub, Heat^[j].Kills);
                  WI32(Sub, Heat^[j].Deaths);
                end;
              end;
            fkDaily:
              begin
                Daily := Ptr;
                if Length(Daily^) = 0 then Continue;
                WU32(Sub, Length(Daily^));
                for j := 0 to High(Daily^) do
                begin
                  WI32(Sub, Daily^[j].Day);
                  WI32(Sub, Daily^[j].Uniques);
                  WI32(Sub, Daily^[j].NewPlayers);
                  WI32(Sub, Daily^[j].Sessions);
                  WI64(Sub, Daily^[j].PlaySeconds);
                  WI32(Sub, Daily^[j].PeakOnline);
                  WI32(Sub, Daily^[j].Kills);
                end;
              end;
          end;
          Blob := WDone(Sub);
          WU16(W, Defs[i].Id); WU8(W, T_BLOB); WU32(W, Length(Blob));
          if Blob <> '' then WRaw(W, @Blob[1], Length(Blob));
        end;
    end;
  end;
end;

{ the entries of a list, each a small record of its own: the count, then per entry its length (two
  bytes) and its fields, so a field added to an entry later needs no migration either }
procedure EncodeEntries(var W: TWriter; First: Pointer; Count, Size: LongInt; const Defs: TFieldDefArray);
var
  j, At: LongInt;
  L: Word;
begin
  WU32(W, Count);
  for j := 0 to Count - 1 do
  begin
    At := W.Len;
    WU16(W, 0);
    EncodeFields(W, Pointer(PtrUInt(First) + PtrUInt(j) * PtrUInt(Size)), Defs);
    { the fields of one entry take a few dozen bytes, far from the limit of the length }
    L := Word(Min(W.Len - At - 2, 65535));
    Move(L, W.Buf[At + 1], 2);
  end;
end;

type
  TDefLookup = array of SmallInt;

var
  ProfileLookup, MapLookup, ServerLookup: TDefLookup;
  SharedProfileFields: TFieldDefArray;   { ProfileFields without the login fields }
  PlayerMapLookup, PMWeaponLookup, PMRivalLookup, PMMatchupLookup, MatchupCellLookup: TDefLookup;

procedure BuildLookup(const Defs: TFieldDefArray; out Lookup: TDefLookup);
var
  i, MaxId: LongInt;
begin
  MaxId := 0;
  for i := 0 to High(Defs) do
    if Defs[i].Id > MaxId then MaxId := Defs[i].Id;
  SetLength(Lookup, MaxId + 1);
  for i := 0 to MaxId do Lookup[i] := -1;
  for i := 0 to High(Defs) do Lookup[Defs[i].Id] := i;
end;

function FindDef(const Lookup: TDefLookup; Id: Word): LongInt; inline;
begin
  if Id < Length(Lookup) then Result := Lookup[Id] else Result := -1;
end;

function DecodeFieldsAt(Data: PByte; Len: LongInt; Base: Pointer; const Defs: TFieldDefArray;
  const Lookup: TDefLookup): Boolean; forward;

{ Places (0..n-1) put in the order of their keys; the keys stay where they are }
procedure SortPlaces(const Keys: array of Int64; var Places: array of LongInt; L, R: LongInt);
var
  i, j, T: LongInt;
  Pivot: Int64;
begin
  while L < R do
  begin
    i := L;
    j := R;
    Pivot := Keys[Places[(L + R) shr 1]];
    repeat
      while Keys[Places[i]] < Pivot do
        Inc(i);
      while Keys[Places[j]] > Pivot do
        Dec(j);
      if i <= j then
      begin
        T := Places[i];
        Places[i] := Places[j];
        Places[j] := T;
        Inc(i);
        Dec(j);
      end;
    until i > j;
    if j - L < R - i then
    begin
      SortPlaces(Keys, Places, L, j);
      L := i;
    end
    else
    begin
      SortPlaces(Keys, Places, i, R);
      R := j;
    end;
  end;
end;

procedure SortByKeys(const Keys: array of Int64; var Places: array of LongInt);
begin
  if Length(Places) > 1 then
    SortPlaces(Keys, Places, 0, High(Places));
end;

{ The order a list of n entries with these keys needs, nil when it is in order already (each key
  larger than the one before) }
function OrderOf(const Keys: array of Int64): TIntArray;
var
  i: LongInt;
  Sorted: Boolean;
begin
  Result := nil;
  Sorted := True;
  for i := 1 to High(Keys) do
    if Keys[i] <= Keys[i - 1] then
      Sorted := False;
  if Sorted then
    Exit;
  SetLength(Result, Length(Keys));
  for i := 0 to High(Result) do
    Result[i] := i;
  SortPlaces(Keys, Result, 0, High(Result));
end;

{ A list as the data brought it: the entries whose key is no weapon slot (or no account) go, the
  rest is put in the order of the keys, and an entry that is there twice is added up into one. The
  lists this library writes are in order already. }
procedure NormalizeWeapons(var A: TPMWeaponArray);
var
  Keys: array of Int64;
  Order: TIntArray;
  B: TPMWeaponArray;
  i, n: LongInt;
begin
  n := 0;
  for i := 0 to High(A) do
    if (A[i].Slot >= 0) and (A[i].Slot < WSLOT_COUNT) then
    begin
      A[n] := A[i];
      Inc(n);
    end;
  SetLength(A, n);
  SetLength(Keys, n);
  for i := 0 to n - 1 do
    Keys[i] := A[i].Slot;
  Order := OrderOf(Keys);
  if Order = nil then
    Exit;
  SetLength(B, n);
  for i := 0 to n - 1 do
    B[i] := A[Order[i]];
  n := 0;
  for i := 0 to High(B) do
    if (n > 0) and (B[n - 1].Slot = B[i].Slot) then
      SumFields(@B[n - 1], @B[i], PMWeaponFields)
    else
    begin
      B[n] := B[i];
      Inc(n);
    end;
  SetLength(B, n);
  A := B;
end;

procedure NormalizeRivals(var A: TPMRivalArray);
var
  Keys: array of Int64;
  Order: TIntArray;
  B: TPMRivalArray;
  i, n: LongInt;
begin
  n := 0;
  for i := 0 to High(A) do
    if A[i].Id > 0 then
    begin
      A[n] := A[i];
      Inc(n);
    end;
  SetLength(A, n);
  SetLength(Keys, n);
  for i := 0 to n - 1 do
    Keys[i] := A[i].Id;
  Order := OrderOf(Keys);
  if Order = nil then
    Exit;
  SetLength(B, n);
  for i := 0 to n - 1 do
    B[i] := A[Order[i]];
  n := 0;
  for i := 0 to High(B) do
    if (n > 0) and (B[n - 1].Id = B[i].Id) then
      SumFields(@B[n - 1], @B[i], PMRivalFields)
    else
    begin
      B[n] := B[i];
      Inc(n);
    end;
  SetLength(B, n);
  A := B;
end;

procedure NormalizeMatchups(var A: TPMMatchupArray);
var
  Keys: array of Int64;
  Order: TIntArray;
  B: TPMMatchupArray;
  i, n: LongInt;
begin
  n := 0;
  for i := 0 to High(A) do
    if (A[i].Mine >= 0) and (A[i].Mine < WSLOT_COUNT) and (A[i].Theirs >= 0) and (A[i].Theirs < WSLOT_COUNT) then
    begin
      A[n] := A[i];
      Inc(n);
    end;
  SetLength(A, n);
  SetLength(Keys, n);
  for i := 0 to n - 1 do
    Keys[i] := A[i].Mine * 64 + A[i].Theirs;
  Order := OrderOf(Keys);
  if Order = nil then
    Exit;
  SetLength(B, n);
  for i := 0 to n - 1 do
    B[i] := A[Order[i]];
  n := 0;
  for i := 0 to High(B) do
    if (n > 0) and (B[n - 1].Mine = B[i].Mine) and (B[n - 1].Theirs = B[i].Theirs) then
      SumFields(@B[n - 1], @B[i], PMMatchupFields)
    else
    begin
      B[n] := B[i];
      Inc(n);
    end;
  SetLength(B, n);
  A := B;
end;

procedure NormalizeCells(var A: TMatchupCellArray);
var
  Keys: array of Int64;
  Order: TIntArray;
  B: TMatchupCellArray;
  i, n: LongInt;
begin
  n := 0;
  for i := 0 to High(A) do
    if (A[i].Killer >= 0) and (A[i].Killer < WSLOT_COUNT) and (A[i].Victim >= 0) and (A[i].Victim < WSLOT_COUNT) then
    begin
      A[n] := A[i];
      Inc(n);
    end;
  SetLength(A, n);
  SetLength(Keys, n);
  for i := 0 to n - 1 do
    Keys[i] := A[i].Killer * 64 + A[i].Victim;
  Order := OrderOf(Keys);
  if Order = nil then
    Exit;
  SetLength(B, n);
  for i := 0 to n - 1 do
    B[i] := A[Order[i]];
  n := 0;
  for i := 0 to High(B) do
    if (n > 0) and (B[n - 1].Killer = B[i].Killer) and (B[n - 1].Victim = B[i].Victim) then
      SumFields(@B[n - 1], @B[i], MatchupCellFields)
    else
    begin
      B[n] := B[i];
      Inc(n);
    end;
  SetLength(B, n);
  A := B;
end;

{ the heat cells of a map, or of a player on it, in the order of the cells (HeatCellPos halves the list); a cell
  that is there twice becomes one }
procedure NormalizeHeat(var A: THeatCellArray);
var
  Keys: array of Int64;
  Order: TIntArray;
  B: THeatCellArray;
  i, n: LongInt;
begin
  SetLength(Keys, Length(A));
  for i := 0 to High(A) do
    Keys[i] := A[i].Cell;
  Order := OrderOf(Keys);
  if Order = nil then
    Exit;
  SetLength(B, Length(A));
  for i := 0 to High(A) do
    B[i] := A[Order[i]];
  n := 0;
  for i := 0 to High(B) do
    if (n > 0) and (B[n - 1].Cell = B[i].Cell) then
    begin
      Inc(B[n - 1].Kills, B[i].Kills);
      Inc(B[n - 1].Deaths, B[i].Deaths);
    end
    else
    begin
      B[n] := B[i];
      Inc(n);
    end;
  SetLength(B, n);
  A := B;
end;

{ Count entries of a list, each with its length in front (EncodeEntries), into the fresh (zeroed)
  entries at First }
function DecodeEntries(var R: TReader; First: Pointer; Count, Size: LongInt; const Defs: TFieldDefArray;
  const Lookup: TDefLookup): Boolean;
var
  j: LongInt;
  L: Word;
begin
  Result := False;
  for j := 0 to Count - 1 do
  begin
    L := RU16(R);
    if not RNeed(R, L) then
      Exit;
    if not DecodeFieldsAt(R.P, L, Pointer(PtrUInt(First) + PtrUInt(j) * PtrUInt(Size)), Defs, Lookup) then
      Exit;
    RSkip(R, L);
  end;
  Result := R.Ok;
end;

function DecodeBlob(Kind: TFieldKind; Ptr: Pointer; const Blob: AnsiString): Boolean;
var
  R: TReader;
  Count: LongWord;
  j, n: LongInt;
  Aliases: ^TOtherDataArray;
  Trusted: ^TTrustedDeviceArray;
  Badges: ^TSeasonBadgeArray;
  Ach: ^TAchievementArray;
  Heat: ^THeatCellArray;
  Daily: ^TDailyStatArray;
  Weps: ^TPMWeaponArray;
  Rivs: ^TPMRivalArray;
  Mups: ^TPMMatchupArray;
  Cells: ^TMatchupCellArray;
begin
  RInit(R, Blob);
  Count := RU32(R);
  if not R.Ok or (Count > 1000000) then Exit(False);
  n := LongInt(Count);
  { every entry of these lists takes two bytes at least (its length) }
  if (Kind in [fkPMWeapons, fkPMRivals, fkPMMatchups, fkMatchups]) and (R.Remaining < Int64(Count) * 2) then
    Exit(False);
  case Kind of
    fkFinishHistory:
      begin
        if R.Remaining <> Int64(n) * SizeOf(TFinishSeries) then Exit(False);
        SetLength(TFinishHistory(Ptr^), n);
        if n > 0 then RRaw(R, @TFinishHistory(Ptr^)[0], n * SizeOf(TFinishSeries));
        if not ValidFinishHistory(TFinishHistory(Ptr^)) then Exit(False);
      end;
    fkPMWeapons:
      begin
        Weps := Ptr;
        Weps^ := nil;
        SetLength(Weps^, n);
        if (n > 0) and not DecodeEntries(R, @Weps^[0], n, SizeOf(TPMWeapon), PMWeaponFields, PMWeaponLookup) then
          Exit(False);
        NormalizeWeapons(Weps^);
      end;
    fkPMRivals:
      begin
        Rivs := Ptr;
        Rivs^ := nil;
        SetLength(Rivs^, n);
        if (n > 0) and not DecodeEntries(R, @Rivs^[0], n, SizeOf(TPMRival), PMRivalFields, PMRivalLookup) then
          Exit(False);
        NormalizeRivals(Rivs^);
      end;
    fkPMMatchups:
      begin
        Mups := Ptr;
        Mups^ := nil;
        SetLength(Mups^, n);
        if (n > 0) and not DecodeEntries(R, @Mups^[0], n, SizeOf(TPMMatchup), PMMatchupFields, PMMatchupLookup) then
          Exit(False);
        NormalizeMatchups(Mups^);
      end;
    fkMatchups:
      begin
        Cells := Ptr;
        Cells^ := nil;
        SetLength(Cells^, n);
        if (n > 0) and not DecodeEntries(R, @Cells^[0], n, SizeOf(TMatchupCell), MatchupCellFields, MatchupCellLookup) then
          Exit(False);
        NormalizeCells(Cells^);
      end;
    fkAliases:
      begin
        Aliases := Ptr;
        if R.Remaining < Int64(Count) * SizeOf(TOtherData) then Exit(False);
        SetLength(Aliases^, Count);
        for j := 0 to n - 1 do
        begin
          RRaw(R, @Aliases^[j], SizeOf(TOtherData));
          Aliases^[j].DataString[MAX_STRING_LEN - 1] := #0;
        end;
      end;
    fkTrusted:
      begin
        Trusted := Ptr;
        if R.Remaining < Int64(Count) * 20 then Exit(False);
        SetLength(Trusted^, Count);
        for j := 0 to n - 1 do
        begin
          Trusted^[j].HWID := RStr16(R);
          Trusted^[j].IPPrefix := RStr16(R);
          Trusted^[j].Expire := RF64(R);
          Trusted^[j].LastUsed := RF64(R);
          if not R.Ok then Break;
        end;
      end;
    fkBadges:
      begin
        Badges := Ptr;
        if R.Remaining < Int64(Count) * 8 then Exit(False);
        SetLength(Badges^, Count);
        for j := 0 to n - 1 do
        begin
          Badges^[j].SeasonId := RI32(R);
          Badges^[j].Place := RI32(R);
        end;
      end;
    fkAchievements:
      begin
        Ach := Ptr;
        if R.Remaining < Int64(Count) * 12 then Exit(False);
        SetLength(Ach^, Count);
        for j := 0 to n - 1 do
        begin
          Ach^[j].Id := RI32(R);
          Ach^[j].Date := RF64(R);
        end;
      end;
    fkHeat:
      begin
        Heat := Ptr;
        if R.Remaining < Int64(Count) * 12 then Exit(False);
        SetLength(Heat^, Count);
        for j := 0 to n - 1 do
        begin
          Heat^[j].Cell := RI32(R);
          Heat^[j].Kills := RI32(R);
          Heat^[j].Deaths := RI32(R);
        end;
      end;
    fkDaily:
      begin
        Daily := Ptr;
        if R.Remaining < Int64(Count) * 32 then Exit(False);
        SetLength(Daily^, Count);
        for j := 0 to n - 1 do
        begin
          Daily^[j].Day := RI32(R);
          Daily^[j].Uniques := RI32(R);
          Daily^[j].NewPlayers := RI32(R);
          Daily^[j].Sessions := RI32(R);
          Daily^[j].PlaySeconds := RI64(R);
          Daily^[j].PeakOnline := RI32(R);
          Daily^[j].Kills := RI32(R);
        end;
      end;
  end;
  Result := R.Ok;
end;

{ the fields in the Len bytes at Data (a record, or one entry of a list) }
function DecodeFieldsAt(Data: PByte; Len: LongInt; Base: Pointer; const Defs: TFieldDefArray;
  const Lookup: TDefLookup): Boolean;
var
  R: TReader;
  Id: Word;
  T: Byte;
  Idx: LongInt;
  Ptr: Pointer;
  V32: LongInt;
  V64: Int64;
  VF32: Single;
  VF64: Double;
  B: Byte;
  S: AnsiString;
  BlobLen: LongWord;
  Blob: AnsiString;
begin
  R.P := Data;
  R.Remaining := Len;
  R.Ok := Len >= 0;
  while R.Ok and (R.Remaining > 0) do
  begin
    Id := RU16(R);
    T := RU8(R);
    if not R.Ok then Break;
    Idx := FindDef(Lookup, Id);
    if Idx >= 0 then Ptr := Pointer(PtrUInt(Base) + Defs[Idx].Offset) else Ptr := nil;
    case T of
      T_I32:
        begin
          V32 := RI32(R);
          if Ptr <> nil then
            case Defs[Idx].Kind of
              fkInt32: PLongInt(Ptr)^ := V32;
              fkInt64: PInt64(Ptr)^ := V32;
              fkSingle: PSingle(Ptr)^ := V32;
              fkDouble: PDouble(Ptr)^ := V32;
              fkBool: PBoolean(Ptr)^ := V32 <> 0;
            end;
        end;
      T_I64:
        begin
          V64 := RI64(R);
          if Ptr <> nil then
            case Defs[Idx].Kind of
              fkInt32: PLongInt(Ptr)^ := LongInt(EnsureRange(V64, Low(LongInt), High(LongInt)));
              fkInt64: PInt64(Ptr)^ := V64;
              fkDouble: PDouble(Ptr)^ := V64;
            end;
        end;
      T_F32:
        begin
          VF32 := RF32(R);
          if Ptr <> nil then
            case Defs[Idx].Kind of
              fkSingle: PSingle(Ptr)^ := VF32;
              fkDouble: PDouble(Ptr)^ := VF32;
            end;
        end;
      T_F64:
        begin
          VF64 := RF64(R);
          if Ptr <> nil then
            case Defs[Idx].Kind of
              fkSingle: PSingle(Ptr)^ := VF64;
              fkDouble: PDouble(Ptr)^ := VF64;
            end;
        end;
      T_BOOL:
        begin
          B := RU8(R);
          if (Ptr <> nil) and (Defs[Idx].Kind = fkBool) then PBoolean(Ptr)^ := B <> 0;
        end;
      T_STR:
        begin
          S := RStr16(R);
          if (Ptr <> nil) and (Defs[Idx].Kind = fkString) then PAnsiString(Ptr)^ := S;
        end;
      T_BLOB:
        begin
          BlobLen := RU32(R);
          if not RNeed(R, BlobLen) then Break;
          if (Ptr <> nil) and (Defs[Idx].Kind in [fkAliases, fkTrusted, fkBadges, fkAchievements, fkHeat, fkDaily,
            fkPMWeapons, fkPMRivals, fkPMMatchups, fkMatchups, fkFinishHistory]) then
          begin
            SetLength(Blob, BlobLen);
            if BlobLen > 0 then RRaw(R, @Blob[1], BlobLen);
            if not DecodeBlob(Defs[Idx].Kind, Ptr, Blob) then Exit(False);
          end
          else
            RSkip(R, BlobLen);
        end;
      else
        Exit(False); { unknown wire type: the record is corrupt }
    end;
  end;
  Result := R.Ok;
end;

function DecodeFields(const Data: AnsiString; Base: Pointer; const Defs: TFieldDefArray;
  const Lookup: TDefLookup): Boolean;
begin
  Result := DecodeFieldsAt(PByte(PAnsiChar(Data)), Length(Data), Base, Defs, Lookup);
end;

function EncodeProfile(const P: TPlayerProfile): AnsiString;
var
  W: TWriter;
begin
  WInit(W, 1024);
  EncodeFields(W, @P, ProfileFields);
  Result := WDone(W);
end;

function DecodeProfile(const Data: AnsiString; var P: TPlayerProfile): Boolean;
begin
  ClearProfile(P);
  Result := DecodeFields(Data, @P, ProfileFields, ProfileLookup);
end;

function IsLoginField(Id: Word): Boolean;
begin
  Result := ((Id >= 3) and (Id <= 5)) or ((Id >= 20) and (Id <= 38));
end;

procedure BuildSharedProfileFields;
var
  i, n: LongInt;
begin
  SetLength(SharedProfileFields, Length(ProfileFields));
  n := 0;
  for i := 0 to High(ProfileFields) do
    if not IsLoginField(ProfileFields[i].Id) then
    begin
      SharedProfileFields[n] := ProfileFields[i];
      Inc(n);
    end;
  SetLength(SharedProfileFields, n);
end;

function EncodeSharedProfile(const P: TPlayerProfile): AnsiString;
var
  W: TWriter;
begin
  WInit(W, 1024);
  EncodeFields(W, @P, SharedProfileFields);
  Result := WDone(W);
end;

function EncodeMap(const M: TMapProfile): AnsiString;
var
  W: TWriter;
begin
  WInit(W, 512);
  EncodeFields(W, @M, MapFields);
  Result := WDone(W);
end;

function DecodeMap(const Data: AnsiString; var M: TMapProfile): Boolean;
begin
  ClearMap(M);
  Result := DecodeFields(Data, @M, MapFields, MapLookup);
  if Result then
    NormalizeHeat(M.Heat);
end;

function EncodeServer(const S: TServerRecords): AnsiString;
var
  W: TWriter;
begin
  WInit(W, 4096);
  EncodeFields(W, @S, ServerFields);
  Result := WDone(W);
end;

function DecodeServer(const Data: AnsiString; var S: TServerRecords): Boolean;
begin
  ClearServer(S);
  Result := DecodeFields(Data, @S, ServerFields, ServerLookup);
end;

function EncodePlayerMap(const R: TPlayerMapStats): AnsiString;
var
  W: TWriter;
begin
  WInit(W, 256);
  EncodeFields(W, @R, PlayerMapFields);
  Result := WDone(W);
end;

function DecodePlayerMap(const Data: AnsiString; var R: TPlayerMapStats): Boolean;
begin
  ClearPlayerMap(R);
  Result := DecodeFields(Data, @R, PlayerMapFields, PlayerMapLookup);
  if Result then
    NormalizeHeat(R.Heat);
end;

function EncodeSeason(const A: TSeasonArchive): AnsiString;
var
  W, Sub: TWriter;
  j: LongInt;
  Blob: AnsiString;
begin
  WInit(W, 1024);
  WU16(W, 1); WU8(W, T_I32); WI32(W, A.Id);
  WU16(W, 2); WU8(W, T_F64); WF64(W, A.StartDate);
  WU16(W, 3); WU8(W, T_F64); WF64(W, A.EndDate);
  WInit(Sub, 1024);
  WU32(Sub, Length(A.Entries));
  for j := 0 to High(A.Entries) do
  begin
    WI32(Sub, A.Entries[j].Place);
    WI32(Sub, A.Entries[j].ProfileId);
    WStr16(Sub, A.Entries[j].Name);
    WI32(Sub, A.Entries[j].Points);
    WI32(Sub, A.Entries[j].SeasonPoints);
    WI32(Sub, A.Entries[j].Kills);
    WI32(Sub, A.Entries[j].Deaths);
    WI32(Sub, A.Entries[j].Caps);
    WI32(Sub, A.Entries[j].Wins);
    WI64(Sub, A.Entries[j].TimePlayed);
    WF32(Sub, A.Entries[j].Rating);
  end;
  Blob := WDone(Sub);
  WU16(W, 10); WU8(W, T_BLOB); WU32(W, Length(Blob));
  WRaw(W, @Blob[1], Length(Blob));
  WInit(Sub,256); WU32(Sub,Length(A.Climb));
  for j:=0 to High(A.Climb) do begin
    WI32(Sub,A.Climb[j].Id); WI32(Sub,A.Climb[j].Results);
    WF64(Sub,A.Climb[j].Points); WStr16(Sub,A.Climb[j].Name);
  end;
  Blob:=WDone(Sub);
  WU16(W,11); WU8(W,T_BLOB); WU32(W,Length(Blob)); WRaw(W,@Blob[1],Length(Blob));
  Result := WDone(W);
end;

function DecodeSeason(const Data: AnsiString; var A: TSeasonArchive): Boolean;
var
  R, Sub: TReader;
  Id: Word;
  T: Byte;
  L, Count: LongWord;
  j: LongInt;
  Blob: AnsiString;
begin
  A.Id := 0;
  A.StartDate := 0;
  A.EndDate := 0;
  SetLength(A.Entries, 0); A.Climb:=nil;
  RInit(R, Data);
  while R.Ok and (R.Remaining > 0) do
  begin
    Id := RU16(R);
    T := RU8(R);
    case T of
      T_I32: if Id = 1 then A.Id := RI32(R) else RSkip(R, 4);
      T_I64: RSkip(R, 8);
      T_F32: RSkip(R, 4);
      T_F64:
        if Id = 2 then A.StartDate := RF64(R)
        else if Id = 3 then A.EndDate := RF64(R)
        else RSkip(R, 8);
      T_BOOL: RSkip(R, 1);
      T_STR: RStr16(R);
      T_BLOB:
        begin
          L := RU32(R);
          if not RNeed(R, L) then Break;
          SetLength(Blob, L);
          if L > 0 then RRaw(R, @Blob[1], L);
          if Id = 10 then
          begin
            RInit(Sub, Blob);
            Count := RU32(Sub);
            if (Count > 100000) or (Sub.Remaining < Int64(Count) * 46) then Exit(False);
            SetLength(A.Entries, Count);
            for j := 0 to LongInt(Count) - 1 do
            begin
              A.Entries[j].Place := RI32(Sub);
              A.Entries[j].ProfileId := RI32(Sub);
              A.Entries[j].Name := RStr16(Sub);
              A.Entries[j].Points := RI32(Sub);
              A.Entries[j].SeasonPoints := RI32(Sub);
              A.Entries[j].Kills := RI32(Sub);
              A.Entries[j].Deaths := RI32(Sub);
              A.Entries[j].Caps := RI32(Sub);
              A.Entries[j].Wins := RI32(Sub);
              A.Entries[j].TimePlayed := RI64(Sub);
              A.Entries[j].Rating := RF32(Sub);
            end;
            if not Sub.Ok then Exit(False);
          end else if Id=11 then begin
            RInit(Sub,Blob); Count:=RU32(Sub);
            if (Count>100000) or (Sub.Remaining<Int64(Count)*18) then Exit(False);
            SetLength(A.Climb,Count);
            for j:=0 to LongInt(Count)-1 do begin
              A.Climb[j].Id:=RI32(Sub); A.Climb[j].Results:=RI32(Sub);
              A.Climb[j].Points:=RF64(Sub); A.Climb[j].Name:=RStr16(Sub);
            end;
            if not Sub.Ok then Exit(False);
          end;
        end;
      else Exit(False);
    end;
  end;
  Result := R.Ok;
end;

{$I zs_fields_merge.inc}
{$I zs_fields_playermap.inc}

procedure SortDefs(var Defs: TFieldDefArray);
var
  i, j: LongInt;
  T: TFieldDef;
begin
  for i := 1 to High(Defs) do
  begin
    T := Defs[i];
    j := i - 1;
    while (j >= 0) and (Defs[j].Id > T.Id) do
    begin
      Defs[j + 1] := Defs[j];
      Dec(j);
    end;
    Defs[j + 1] := T;
  end;
end;

initialization
  RegisterProfileFields;
  RegisterMapFields;
  RegisterServerFields;
  RegisterMatrixFields;
  SortDefs(ProfileFields);
  SortDefs(MapFields);
  SortDefs(ServerFields);
  BuildLookup(ProfileFields, ProfileLookup);
  BuildSharedProfileFields;
  BuildLookup(MapFields, MapLookup);
  BuildLookup(ServerFields, ServerLookup);
  SortDefs(PlayerMapFields);
  SortDefs(PMWeaponFields);
  SortDefs(PMRivalFields);
  SortDefs(PMMatchupFields);
  SortDefs(MatchupCellFields);
  BuildLookup(PlayerMapFields, PlayerMapLookup);
  BuildLookup(PMWeaponFields, PMWeaponLookup);
  BuildLookup(PMRivalFields, PMRivalLookup);
  BuildLookup(PMMatchupFields, PMMatchupLookup);
  BuildLookup(MatchupCellFields, MatchupCellLookup);

end.
