unit zs_climb;

{ The climb times ([Climb]): the best run of every account on every map in every mode, with the runs
  it finished and started there. Owned by the engine thread (TStatsDB.Climb), like the player-on-map
  records of zs_matrix, and saved the same way: a changed record goes to the journal with the next
  flush of the accounts (JournalFlushSeconds), a snapshot writes them all.

  A record leaves a hole when it goes (AccountId 0): the places of the others never move while the
  engine runs, so a place may be kept for a moment; the holes go when the files are read again. The
  hash finds a record by account, mode and map; every map keeps the places of its records, so the
  board of a map is built from that map's records alone. }

{$mode objfpc}{$H+}
{$Q-}{$R-}

interface

uses
  SysUtils, Classes, contnrs, zs_util, zs_climbrec, zs_store;

type
  { 0 when the account does not exist (DropOrphans) }
  TClimbAccountFunc = function(AccountId: LongInt): Double of object;

  { the places of the records of one map }
  TClimbMapList = class
  public
    Items: array of LongInt;
    Count: LongInt;
    RunPlaces: TIntArray;
    RunCount: LongInt;
    ReviewRankValid: array[CLIMB_PURE..CLIMB_COOP] of Boolean;
    ReviewTicks: array[CLIMB_PURE..CLIMB_COOP, 1..3] of LongInt;
    procedure AddRun(Place: LongInt);
    procedure Add(Place: LongInt);
    procedure Remove(Place: LongInt);
  end;

  TClimbGone = record
    AccountId, Mode: LongInt;
    MapName: AnsiString;
  end;

  TClimbApprovedTimes = array[CLIMB_PURE..CLIMB_COOP] of LongInt;

  TClimbTable = class
  private
    FRecs: TClimbTimeArray;
    FCount: LongInt;
    FLive: LongInt;
    FHash: TIntArray;
    FHashUsed: LongInt;
    FMaps: TFPHashObjectList;
    FDirty: TIntArray;
    FDirtyCount: LongInt;
    FGone: array of TClimbGone;
    FGoneCount: LongInt;
    FSnapPos: LongInt;
    FVersion, FKeyVersion: LongWord;
    FRunRevision: QWord;
    { saved finishes by number, pending writes and removals }
    FRuns: TClimbRunArray;
    FRunCount: LongInt;
    FRunIdx: TIntArray;
    FRunDirty: TIntArray;
    FRunDirtyCount: LongInt;
    FRunGone: TIntArray;
    FRunGoneCount: LongInt;
    FRemoved: TIntArray;
    FNeedRescore: Boolean;
    FRunSnapPos: LongInt;
    FNextRunId: LongInt;
    procedure SquadIds(OldId, NewId: LongInt);
    function GetRunItem(Place: LongInt): PClimbRunRec;
    function HashOf(AccountId, Mode: LongInt; const MapName: AnsiString): LongWord;
    procedure HashPut(Place: LongInt);
    procedure HashAdd(Place: LongInt);
    function MapList(const MapName: AnsiString; Add: Boolean): TClimbMapList;
    function Append(const R: TClimbTime): LongInt;
    procedure Release(Place: LongInt; Journal: Boolean);
    function GetItem(Place: LongInt): PClimbTime;
  public
    constructor Create;
    destructor Destroy; override;
    procedure Clear;
    { the records read from the files; St keeps none of them afterwards }
    procedure TakeState(var St: TStoreState);
    { 7.7.0: every climb time and run copied into St (SqlStart keeps them through the shared state) }
    procedure CopyToState(var St: TStoreState);
    { the records of accounts that are gone }
    function DropOrphans(Exists: TClimbAccountFunc): LongInt;

    property Count: LongInt read FLive;
    property Places: LongInt read FCount;
    property Items[Place: LongInt]: PClimbTime read GetItem; default;
    { raised whenever a best time, a record or its status changes: a cached board is old then }
    property KeyVersion: LongWord read FKeyVersion;
    property Version: LongWord read FVersion;

    { the place of the record, -1 for none }
    function Find(AccountId, Mode: LongInt; const MapName: AnsiString): LongInt;
    { the place of the record, made empty when missing }
    function Obtain(AccountId, Mode: LongInt; const MapName: AnsiString): LongInt;
    { the record at Place changed: it goes into the journal; Ranking = its best time or status
      changed, so the boards change too }
    procedure Touch(Place: LongInt; Ranking: Boolean = False);
    procedure Remove(Place: LongInt);
    { Exists: an heir of a coop run must still have an account (an inactive squad removed one by one) }
    procedure RemoveAccount(AccountId: LongInt; Exists: TClimbAccountFunc = nil);
    { what goes with the accounts of Goes (by their numbers): the runs and the records of the maps, whatever the mode }
    procedure CountLoss(const Goes: array of Boolean; Exists: TClimbAccountFunc; out Runs, Records: LongInt);
    { the account finished a climb map or has a run (an account that only climbs is no short visit) }
    function HasAccount(AccountId: LongInt): Boolean;
    procedure RemoveMap(const MapName: AnsiString);
    { 7.5.0: the records of the map with attempts only (no time, no approved time, no finish, no saved run of
      the account there) go - a reset of the map's statistics; the number gone }
    function RemoveIdle(const MapName: AnsiString): LongInt;
    { the records of SrcId go to DstId: the better time stays, the counters add up }
    procedure MergeAccount(SrcId, DstId: LongInt);
    procedure RenumberAccount(OldId, NewId: LongInt);

    { the places of every record of a map (all modes) }
    function MapTimeCount(const MapName: AnsiString): LongInt;
    function ApprovedTimes(const MapName: AnsiString): TClimbApprovedTimes;
    function ReviewedRankTicks(const MapName: AnsiString; Mode, Rank: LongInt): LongInt;
    function OfMap(const MapName: AnsiString): TIntArray;
    { the records of a map in a mode with a time that counts, the best first (ties: the earlier) }
    function Board(const MapName: AnsiString; Mode: LongInt): TIntArray;
    { the maps that have records, in no order }
    function MapNames: TStringArray;

    { the runs: the number the next one gets (kept in the server record as well) }
    property RunRevision: QWord read FRunRevision;
    property NextRunId: LongInt read FNextRunId write FNextRunId;
    property RunPlaces: LongInt read FRunCount;
    property RunItems[Place: LongInt]: PClimbRunRec read GetRunItem;
    { a run by its number, nil for none }
    function Run(RunId: LongInt): PClimbRunRec;
    { the run gets the next number (R.RunId) and is kept; the number is the result }
    function AddRun(var R: TClimbRunRec): LongInt;
    procedure TouchRun(RunId: LongInt);
    { 7.8.1: a file of the run came after the run went to the SQL mirror (its demo, cut once the map changed):
      a new revision only, so the mirror's next pass takes the run with the file }
    procedure RunFilesChanged(RunId: LongInt);
    procedure RemoveRun(RunId: LongInt);
    { before a run is deleted: the later runs that keep its time as the one before them (PrevTicks) keep what was
      before it instead - else its time came back, without a run, when such a later run goes as well }
    procedure ForgetRunTime(RunId: LongInt);
    { the numbers of the runs that wait for a check, the oldest first }
    function PendingRuns: TIntArray;
    { the runs of a map in a mode, the newest first }
    function RunsOfMap(const MapName: AnsiString; Mode: LongInt): TIntArray;
    { the first finish of a map that counts (a PURE or a COOP run, whatever the map is now), nil = none }
    function FirstRun(const MapName: AnsiString): PClimbRunRec;
    { the runs removed since the last call (a deleted run, a removed or merged account): the engine
      deletes their replays and the website's rows }
    function TakeRemovedRuns: TIntArray;
    { True after an account got another number, was merged or removed: the points are worked out again }
    property NeedRescore: Boolean read FNeedRescore write FNeedRescore;

    procedure FlushJournal(W: TStoreWriter);
    function PendingRemovals: Boolean;
    procedure SnapshotBegin;
    function SnapshotStep(W: TStoreWriter; var Budget: LongInt): Boolean;
  end;

{ A ranks before B on a board: a time that counts, the shorter one, the one set earlier }
function SuggestedClimbTier(Triers: LongInt; RunsPerFinish: Double): LongInt;
function ClimbBetter(const A, B: TClimbTime): Boolean;
{ a time on a board: approved or waiting for the review (shown with a mark), never a rejected one }
function ClimbCounts(const R: TClimbTime): Boolean;
function ClimbRunIncludes(const R: TClimbRunRec; AccountId: LongInt): Boolean;
{ ticks of the server (60 a second) as m:ss.mmm, h:mm:ss.mmm from an hour }
function FormatClimbTicks(Ticks: LongInt): AnsiString;
{ the difference of two times with its sign: -0.512, +1.034 }
function FormatClimbDelta(Ticks: LongInt): AnsiString;

implementation

const
  TICKS_PER_SECOND = 60;

function ClimbCounts(const R: TClimbTime): Boolean;
begin
  Result := (R.AccountId > 0) and (R.BestTicks > 0) and (R.Status <> CLIMB_REJECTED);
end;

function ClimbRunIncludes(const R: TClimbRunRec; AccountId: LongInt): Boolean;
var
  Member: LongInt;
begin
  if AccountId <= 0 then Exit(False);
  if R.AccountId = AccountId then Exit(True);
  if R.Mode = CLIMB_COOP then
    for Member := 0 to High(R.Squad) do
      if R.Squad[Member].AccountId = AccountId then Exit(True);
  Result := False;
end;

function SuggestedClimbTier(Triers: LongInt; RunsPerFinish: Double): LongInt;
begin
  if Triers < 5 then
    Exit(0);
  if RunsPerFinish < 3 then
    Result := 1
  else if RunsPerFinish < 8 then
    Result := 2
  else if RunsPerFinish < 20 then
    Result := 3
  else if RunsPerFinish < 50 then
    Result := 4
  else if RunsPerFinish < 150 then
    Result := 5
  else
    Result := 6;
end;

function ClimbBetter(const A, B: TClimbTime): Boolean;
begin
  if A.BestTicks <> B.BestTicks then
    Result := A.BestTicks < B.BestTicks
  else if A.BestDate <> B.BestDate then
    Result := A.BestDate < B.BestDate
  else
    Result := A.AccountId < B.AccountId;
end;

function FormatClimbTicks(Ticks: LongInt): AnsiString;
var
  Ms, H, M, S: Int64;
begin
  if Ticks < 0 then
    Ticks := 0;
  Ms := (Int64(Ticks) * 1000 + TICKS_PER_SECOND div 2) div TICKS_PER_SECOND;
  H := Ms div 3600000;
  M := (Ms div 60000) mod 60;
  S := (Ms div 1000) mod 60;
  Ms := Ms mod 1000;
  if H > 0 then
    Result := Format('%d:%.2d:%.2d.%.3d', [H, M, S, Ms])
  else
    Result := Format('%d:%.2d.%.3d', [M, S, Ms]);
end;

function FormatClimbDelta(Ticks: LongInt): AnsiString;
var
  Ms: Int64;
begin
  Ms := (Int64(Abs(Ticks)) * 1000 + TICKS_PER_SECOND div 2) div TICKS_PER_SECOND;
  if Ticks < 0 then
    Result := '-'
  else
    Result := '+';
  if Ms >= 60000 then
    Result := Result + FormatClimbTicks(Abs(Ticks))
  else
    Result := Result + Format('%d.%.3d', [Ms div 1000, Ms mod 1000]);
end;


{ ---------------- TClimbMapList ---------------- }

procedure TClimbMapList.Add(Place: LongInt);
begin
  if Count >= Length(Items) then
    SetLength(Items, Length(Items) * 2 + 8);
  Items[Count] := Place;
  Inc(Count);
end;

procedure TClimbMapList.Remove(Place: LongInt);
var
  k: LongInt;
begin
  for k := 0 to Count - 1 do
    if Items[k] = Place then
    begin
      Items[k] := Items[Count - 1];
      Dec(Count);
      Exit;
    end;
end;

procedure TClimbMapList.AddRun(Place: LongInt);
begin
  if RunCount >= Length(RunPlaces) then
    SetLength(RunPlaces, RunCount * 2 + 8);
  RunPlaces[RunCount] := Place;
  Inc(RunCount);
end;

{ ---------------- TClimbTable ---------------- }

constructor TClimbTable.Create;
begin
  inherited Create;
  FMaps := TFPHashObjectList.Create(True);
  FNextRunId := 1;
end;

destructor TClimbTable.Destroy;
begin
  Clear;
  FMaps.Free;
  inherited Destroy;
end;

procedure TClimbTable.Clear;
begin
  Inc(FKeyVersion);
  Inc(FRunRevision);
  FRuns := nil;
  FRunCount := 0;
  FRunIdx := nil;
  FRunDirty := nil;
  FRunDirtyCount := 0;
  FRunGone := nil;
  FRunGoneCount := 0;
  FRunSnapPos := 0;
  FNextRunId := 1;
  FRecs := nil;
  FCount := 0;
  FLive := 0;
  FHash := nil;
  FHashUsed := 0;
  FMaps.Clear;
  FDirty := nil;
  FDirtyCount := 0;
  FGone := nil;
  FGoneCount := 0;
  { 7.5.0: the replays of runs removed before a restore stay: the restored state may have them again }
  FRemoved := nil;
  FSnapPos := 0;
  Inc(FVersion);
end;

function TClimbTable.GetItem(Place: LongInt): PClimbTime;
begin
  if (Place >= 0) and (Place < FCount) and (FRecs[Place].AccountId <> 0) then
    Result := @FRecs[Place]
  else
    Result := nil;
end;

function TClimbTable.HashOf(AccountId, Mode: LongInt; const MapName: AnsiString): LongWord;
begin
  Result := Fnv1aLower(MapName) xor (LongWord(AccountId) * LongWord(2654435761)) xor (LongWord(Mode) * LongWord(40503));
end;

procedure TClimbTable.HashPut(Place: LongInt);
var
  Mask, h: LongInt;
begin
  Mask := High(FHash);
  h := LongInt(HashOf(FRecs[Place].AccountId, FRecs[Place].Mode, FRecs[Place].MapName) and LongWord(Mask));
  while FHash[h] <> 0 do
    h := (h + 1) and Mask;
  FHash[h] := Place + 1;
  Inc(FHashUsed);
end;

{ at most half full; growing it leaves the holes out (a hole stays in the hash until then and
  matches nothing) }
procedure TClimbTable.HashAdd(Place: LongInt);
var
  NewLen, k: LongInt;
begin
  if (Length(FHash) = 0) or ((FHashUsed + 1) * 2 > Length(FHash)) then
  begin
    NewLen := 1024;
    while NewLen < (FLive + 1) * 4 do
      NewLen := NewLen * 2;
    FHash := nil;
    SetLength(FHash, NewLen);
    FHashUsed := 0;
    for k := 0 to FCount - 1 do
      if (FRecs[k].AccountId <> 0) and (k <> Place) then
        HashPut(k);
  end;
  HashPut(Place);
end;

function TClimbTable.MapList(const MapName: AnsiString; Add: Boolean): TClimbMapList;
var
  Key: ShortString;
begin
  Key := LowerCase(Copy(MapName, 1, 255));
  Result := TClimbMapList(FMaps.Find(Key));
  if (Result = nil) and Add then
  begin
    Result := TClimbMapList.Create;
    FMaps.Add(Key, Result);
  end;
end;

function TClimbTable.Append(const R: TClimbTime): LongInt;
begin
  if FCount >= Length(FRecs) then
    SetLength(FRecs, Length(FRecs) + 256 + Length(FRecs) div 4);
  Result := FCount;
  FRecs[Result] := R;
  FRecs[Result].Dirty := False;
  Inc(FCount);
  Inc(FLive);
  HashAdd(Result);
  MapList(R.MapName, True).Add(Result);
end;

{ 7.7.0: a copy of every climb time and run into St (Engine = mysql: the shared state replaces the rest, the
  climb is this server's own). The squads are copies of their own: the numbers in St may change. }
procedure TClimbTable.CopyToState(var St: TStoreState);
var
  i, n: LongInt;
begin
  n := St.ClimbCount;
  SetLength(St.ClimbTimes, n + FCount);
  for i := 0 to FCount - 1 do
    if FRecs[i].AccountId <> 0 then
    begin
      St.ClimbTimes[n] := FRecs[i];
      St.ClimbTimes[n].Splits := Copy(FRecs[i].Splits);
      Inc(n);
    end;
  SetLength(St.ClimbTimes, n);
  St.ClimbCount := n;
  n := St.ClimbRunCount;
  SetLength(St.ClimbRuns, n + FRunCount);
  for i := 0 to FRunCount - 1 do
    if FRuns[i].RunId <> 0 then
    begin
      St.ClimbRuns[n] := FRuns[i];
      St.ClimbRuns[n].Squad := Copy(FRuns[i].Squad);
      St.ClimbRuns[n].Splits := Copy(FRuns[i].Splits);
      Inc(n);
    end;
  SetLength(St.ClimbRuns, n);
  St.ClimbRunCount := n;
end;

procedure TClimbTable.TakeState(var St: TStoreState);
var
  i: LongInt;
begin
  Clear;
  for i := 0 to St.ClimbCount - 1 do
    if (St.ClimbTimes[i].AccountId > 0) and (Find(St.ClimbTimes[i].AccountId, St.ClimbTimes[i].Mode,
       St.ClimbTimes[i].MapName) < 0) then
      Append(St.ClimbTimes[i]);
  St.ClimbTimes := nil;
  St.ClimbCount := 0;
  for i := 0 to St.ClimbRunCount - 1 do
    if (St.ClimbRuns[i].RunId > 0) and (Run(St.ClimbRuns[i].RunId) = nil) then
    begin
      if FRunCount >= Length(FRuns) then
        SetLength(FRuns, Length(FRuns) + 256 + Length(FRuns) div 4);
      FRuns[FRunCount] := St.ClimbRuns[i];
      FRuns[FRunCount].Dirty := False;
      if FRuns[FRunCount].RunId >= Length(FRunIdx) then
        SetLength(FRunIdx, FRuns[FRunCount].RunId * 2 + 256);
      FRunIdx[FRuns[FRunCount].RunId] := FRunCount + 1;
      MapList(FRuns[FRunCount].MapName, True).AddRun(FRunCount);
      if FRuns[FRunCount].RunId >= FNextRunId then
        FNextRunId := FRuns[FRunCount].RunId + 1;
      Inc(FRunCount);
    end;
  St.ClimbRuns := nil;
  St.ClimbRunCount := 0;
  Inc(FVersion);
end;

function TClimbTable.DropOrphans(Exists: TClimbAccountFunc): LongInt;
var
  i: LongInt;
begin
  Result := 0;
  for i := 0 to FCount - 1 do
    if (FRecs[i].AccountId <> 0) and (Exists(FRecs[i].AccountId) <= 0) then
    begin
      Release(i, True);
      Inc(Result);
    end;
  for i := 0 to FRunCount - 1 do
    if (FRuns[i].RunId <> 0) and (Exists(FRuns[i].AccountId) <= 0) then
      RemoveRun(FRuns[i].RunId);
end;

function TClimbTable.Find(AccountId, Mode: LongInt; const MapName: AnsiString): LongInt;
var
  Mask, h, v: LongInt;
begin
  Result := -1;
  if (Length(FHash) = 0) or (AccountId = 0) then
    Exit;
  Mask := High(FHash);
  h := LongInt(HashOf(AccountId, Mode, MapName) and LongWord(Mask));
  while FHash[h] <> 0 do
  begin
    v := FHash[h] - 1;
    if (FRecs[v].AccountId = AccountId) and (FRecs[v].Mode = Mode) and SameText(FRecs[v].MapName, MapName) then
      Exit(v);
    h := (h + 1) and Mask;
  end;
end;

function TClimbTable.Obtain(AccountId, Mode: LongInt; const MapName: AnsiString): LongInt;
var
  R: TClimbTime;
begin
  Result := Find(AccountId, Mode, MapName);
  if Result >= 0 then
    Exit;
  ClearClimbTime(R);
  R.AccountId := AccountId;
  R.Mode := Mode;
  R.MapName := MapName;
  Result := Append(R);
end;

procedure TClimbTable.Touch(Place: LongInt; Ranking: Boolean);
begin
  if GetItem(Place) = nil then
    Exit;
  if Ranking then
    Inc(FVersion);
  if FRecs[Place].Dirty then
    Exit;
  FRecs[Place].Dirty := True;
  if FDirtyCount >= Length(FDirty) then
    SetLength(FDirty, Length(FDirty) * 2 + 64);
  FDirty[FDirtyCount] := Place;
  Inc(FDirtyCount);
end;

procedure TClimbTable.Release(Place: LongInt; Journal: Boolean);
var
  L: TClimbMapList;
begin
  if GetItem(Place) = nil then
    Exit;
  if Journal then
  begin
    if FGoneCount >= Length(FGone) then
      SetLength(FGone, Length(FGone) * 2 + 16);
    FGone[FGoneCount].AccountId := FRecs[Place].AccountId;
    FGone[FGoneCount].Mode := FRecs[Place].Mode;
    FGone[FGoneCount].MapName := FRecs[Place].MapName;
    Inc(FGoneCount);
  end;
  L := MapList(FRecs[Place].MapName, False);
  if L <> nil then
    L.Remove(Place);
  Inc(FKeyVersion);
  ClearClimbTime(FRecs[Place]);
  Dec(FLive);
  Inc(FVersion);
end;

procedure TClimbTable.Remove(Place: LongInt);
begin
  Release(Place, True);
end;

procedure TClimbTable.RemoveAccount(AccountId: LongInt; Exists: TClimbAccountFunc);
var
  i, k, Heir, Place: LongInt;
begin
  if AccountId = 0 then
    Exit;
  for i := 0 to FCount - 1 do
    if FRecs[i].AccountId = AccountId then
    begin
      Release(i, True);
      FNeedRescore := True;
    end;
  for i := 0 to FRunCount - 1 do
    if (FRuns[i].RunId <> 0) and (FRuns[i].AccountId = AccountId) then
    begin
      { a coop run belongs to its squad - the other members keep it as their time (BestRun). It goes to
        one of them (the first whose best it is, else the first other member) instead of leaving their times
        pointing at a run that is gone. A run of one account goes with it, as before. }
      Heir := -1;
      if FRuns[i].Mode = CLIMB_COOP then
        for k := 0 to High(FRuns[i].Squad) do
          if (FRuns[i].Squad[k].AccountId > 0) and (FRuns[i].Squad[k].AccountId <> AccountId) and
             (not Assigned(Exists) or (Exists(FRuns[i].Squad[k].AccountId) > 0)) then
          begin
            if Heir < 0 then
              Heir := k;
            Place := Find(FRuns[i].Squad[k].AccountId, CLIMB_COOP, FRuns[i].MapName);
            if (Place >= 0) and (FRecs[Place].BestRun = FRuns[i].RunId) then
            begin
              Heir := k;
              Break;
            end;
          end;
      if Heir >= 0 then
      begin
        FRuns[i].AccountId := FRuns[i].Squad[Heir].AccountId;
        if FRuns[i].Squad[Heir].Name <> '' then
          FRuns[i].PlayerName := FRuns[i].Squad[Heir].Name;
        TouchRun(FRuns[i].RunId);
      end
      else
        RemoveRun(FRuns[i].RunId);
    end;
end;

procedure TClimbTable.CountLoss(const Goes: array of Boolean; Exists: TClimbAccountFunc; out Runs, Records: LongInt);

  function Leaves(AccountId: LongInt): Boolean;
  begin
    Result := (AccountId > 0) and (AccountId <= High(Goes)) and Goes[AccountId];
  end;

  { a member of the squad who stays keeps a coop run (RemoveAccount) }
  function Stays(const R: TClimbRunRec): Boolean;
  var
    k: LongInt;
  begin
    Result := False;
    if R.Mode = CLIMB_COOP then
      for k := 0 to High(R.Squad) do
        if not Leaves(R.Squad[k].AccountId) and (Exists(R.Squad[k].AccountId) > 0) then
          Exit(True);
  end;

var
  i: LongInt;
  R: PClimbRunRec;
begin
  Runs := 0;
  Records := 0;
  for i := 0 to FRunCount - 1 do
    if (FRuns[i].RunId <> 0) and Leaves(FRuns[i].AccountId) and not Stays(FRuns[i]) then
      Inc(Runs);
  for i := 0 to FCount - 1 do
    if (FRecs[i].Rank = 1) and Leaves(FRecs[i].AccountId) then
    begin
      { the record of a squad is one, whoever of it goes }
      R := nil;
      if FRecs[i].Mode = CLIMB_COOP then
        R := Run(FRecs[i].BestRun);
      if (R = nil) or ((R^.AccountId = FRecs[i].AccountId) and not Stays(R^)) then
        Inc(Records);
    end;
end;

function TClimbTable.HasAccount(AccountId: LongInt): Boolean;
var
  i: LongInt;
begin
  Result := False;
  if AccountId = 0 then
    Exit;
  for i := 0 to FCount - 1 do
    if (FRecs[i].AccountId = AccountId) and ((FRecs[i].Finishes > 0) or (FRecs[i].BestTicks > 0)) then
      Exit(True);
  for i := 0 to FRunCount - 1 do
    if (FRuns[i].RunId <> 0) and (FRuns[i].AccountId = AccountId) then
      Exit(True);
end;

procedure TClimbTable.RemoveMap(const MapName: AnsiString);
var
  Recs: TIntArray;
  k: LongInt;
begin
  Recs := OfMap(MapName);
  for k := 0 to High(Recs) do
    Release(Recs[k], True);
end;

function TClimbTable.RemoveIdle(const MapName: AnsiString): LongInt;
var
  L: TClimbMapList;
  Recs: TIntArray;
  k, i, Place: LongInt;
  R: PClimbTime;
  Keep: Boolean;
begin
  Result := 0;
  L := MapList(MapName, False);
  if L = nil then
    Exit;
  Recs := Copy(L.Items, 0, L.Count);
  for k := 0 to High(Recs) do
  begin
    R := GetItem(Recs[k]);
    if (R = nil) or (R^.BestTicks > 0) or (R^.ApprovedTicks > 0) or (R^.Finishes > 0) or (R^.BestRun > 0) then
      Continue;
    Keep := False;
    for i := 0 to L.RunCount - 1 do
    begin
      Place := L.RunPlaces[i];
      if (FRuns[Place].RunId <> 0) and (FRuns[Place].Mode = R^.Mode) and SameText(FRuns[Place].MapName, R^.MapName) and
         ClimbRunIncludes(FRuns[Place], R^.AccountId) then
      begin
        Keep := True;
        Break;
      end;
    end;
    if Keep then
      Continue;
    Release(Recs[k], True);
    Inc(Result);
  end;
end;

procedure TClimbTable.MergeAccount(SrcId, DstId: LongInt);
var
  i, d: LongInt;
  R: TClimbTime;
  Src, Dst: PClimbTime;
begin
  if (SrcId = DstId) or (SrcId = 0) or (DstId = 0) then
    Exit;
  for i := 0 to FCount - 1 do
  begin
    if FRecs[i].AccountId <> SrcId then
      Continue;
    R := FRecs[i];
    Release(i, True);
    d := Obtain(DstId, R.Mode, R.MapName);
    Dst := @FRecs[d];
    Src := @R;
    if ClimbCounts(Src^) and (not ClimbCounts(Dst^) or (Src^.BestTicks < Dst^.BestTicks)
      or ((Src^.BestTicks = Dst^.BestTicks) and ((Src^.Status < Dst^.Status)
        or ((Src^.Status = Dst^.Status) and (Src^.BestDate < Dst^.BestDate))))) then
    begin
      Dst^.BestTicks := Src^.BestTicks;
      Dst^.BestDate := Src^.BestDate;
      Dst^.Status := Src^.Status;
      Dst^.BestRun := Src^.BestRun;
      Dst^.Splits := Copy(Src^.Splits);
    end;
    Inc(Dst^.Finishes, Src^.Finishes);
    Inc(Dst^.Attempts, Src^.Attempts);
    if Src^.LastDate > Dst^.LastDate then
      Dst^.LastDate := Src^.LastDate;
    if (Src^.ApprovedTicks > 0) and ((Dst^.ApprovedTicks = 0) or (Src^.ApprovedTicks < Dst^.ApprovedTicks)) then
    begin
      Dst^.ApprovedTicks := Src^.ApprovedTicks;
      Dst^.ApprovedDate := Src^.ApprovedDate;
    end;
    Touch(d, True);
  end;
  { the runs go with the account }
  for i := 0 to FRunCount - 1 do
    if (FRuns[i].RunId <> 0) and (FRuns[i].AccountId = SrcId) then
    begin
      FRuns[i].AccountId := DstId;
      TouchRun(FRuns[i].RunId);
    end;
  SquadIds(SrcId, DstId);
end;

procedure TClimbTable.RenumberAccount(OldId, NewId: LongInt);
var
  i, d: LongInt;
  R: TClimbTime;
begin
  if (OldId = NewId) or (OldId = 0) or (NewId = 0) then
    Exit;
  for i := 0 to FCount - 1 do
    if FRecs[i].AccountId = OldId then
    begin
      R := FRecs[i];
      Release(i, True);
      R.AccountId := NewId;
      d := Find(NewId, R.Mode, R.MapName);
      if d >= 0 then
        Release(d, False);
      d := Append(R);
      Touch(d, True);
    end;
  for i := 0 to FRunCount - 1 do
    if (FRuns[i].RunId <> 0) and (FRuns[i].AccountId = OldId) then
    begin
      FRuns[i].AccountId := NewId;
      TouchRun(FRuns[i].RunId);
    end;
  SquadIds(OldId, NewId);
end;

function TClimbTable.MapTimeCount(const MapName: AnsiString): LongInt;
var
  L: TClimbMapList;
begin
  L := MapList(MapName, False);
  if L = nil then Exit(0);
  Result := L.Count;
end;

function TClimbTable.ApprovedTimes(const MapName: AnsiString): TClimbApprovedTimes;
var
  L: TClimbMapList;
  i: LongInt;
  R: PClimbTime;
begin
  FillChar(Result, SizeOf(Result), 0);
  L := MapList(MapName, False);
  if L = nil then Exit;
  for i := 0 to L.Count - 1 do
  begin
    R := @FRecs[L.Items[i]];
    if (R^.Mode in [CLIMB_PURE, CLIMB_SAVE, CLIMB_COOP]) and (R^.ApprovedTicks > 0) and
       ((Result[R^.Mode] = 0) or (R^.ApprovedTicks < Result[R^.Mode])) then
      Result[R^.Mode] := R^.ApprovedTicks;
  end;
end;

{ Manual reference boards count each runner once, or each distinct squad in COOP.
  Neither the order of the flag passes nor repeated runs add another place. }
function ReviewCompetitor(const R: TClimbRunRec): AnsiString;
var
  I: LongInt;
  Members: TStringList;
begin
  if (R.Mode <> CLIMB_COOP) or (Length(R.Squad) = 0) then Exit('p' + IntToStr(R.AccountId));
  Members := TStringList.Create;
  try
    Members.Sorted := True;
    Members.Duplicates := dupIgnore;
    for I := 0 to High(R.Squad) do
      if R.Squad[I].AccountId > 0 then Members.Add('p' + IntToStr(R.Squad[I].AccountId))
      else Members.Add('g' + LowerCase(R.Squad[I].Name));
    Result := Members.DelimitedText;
  finally
    Members.Free;
  end;
end;

function TClimbTable.ReviewedRankTicks(const MapName: AnsiString; Mode, Rank: LongInt): LongInt;
type
  TRankIds = array[1..3] of AnsiString;
var
  L: TClimbMapList;
  R: PClimbRunRec;
  Ids: TRankIds;
  I, Slot, J: LongInt;
  Competitor: AnsiString;
begin
  if not (Mode in [CLIMB_PURE,CLIMB_SAVE,CLIMB_COOP]) or not (Rank in [1,3]) then Exit(0);
  L := MapList(MapName, False);
  if L = nil then Exit(0);
  if not L.ReviewRankValid[Mode] then
  begin
    Ids := Default(TRankIds);
    FillChar(L.ReviewTicks[Mode], SizeOf(L.ReviewTicks[Mode]), 0);
    for I := 0 to L.RunCount - 1 do
    begin
      R := @FRuns[L.RunPlaces[I]];
      if (R^.RunId = 0) or (R^.Mode <> Mode) or (R^.Status <> CLIMB_APPROVED) or
         (R^.DecidedBy = '') or (R^.Ticks <= 0) then Continue;
      if (L.ReviewTicks[Mode,3] > 0) and (R^.Ticks >= L.ReviewTicks[Mode,3]) then Continue;
      Competitor := ReviewCompetitor(R^);
      Slot := 1;
      while (Slot < 3) and (Ids[Slot] <> '') and (Ids[Slot] <> Competitor) do Inc(Slot);
      if (Ids[Slot] = Competitor) and (L.ReviewTicks[Mode,Slot] <= R^.Ticks) then Continue;
      J := Slot;
      while (J > 1) and (L.ReviewTicks[Mode,J-1] > R^.Ticks) do
      begin
        L.ReviewTicks[Mode,J] := L.ReviewTicks[Mode,J-1];
        Ids[J] := Ids[J-1];
        Dec(J);
      end;
      L.ReviewTicks[Mode,J] := R^.Ticks;
      Ids[J] := Competitor;
    end;
    L.ReviewRankValid[Mode] := True;
  end;
  Result := L.ReviewTicks[Mode,Rank];
end;

function TClimbTable.OfMap(const MapName: AnsiString): TIntArray;
var
  L: TClimbMapList;
begin
  Result := nil;
  L := MapList(MapName, False);
  if L <> nil then
    Result := Copy(L.Items, 0, L.Count);
end;

function TClimbTable.Board(const MapName: AnsiString; Mode: LongInt): TIntArray;
var
  All, Tmp: TIntArray;
  k, n, Width, Lo, Mid, Hi, a, b, t: LongInt;
begin
  Result := nil;
  All := OfMap(MapName);
  SetLength(Result, Length(All));
  n := 0;
  for k := 0 to High(All) do
    if (FRecs[All[k]].Mode = Mode) and ClimbCounts(FRecs[All[k]]) then
    begin
      Result[n] := All[k];
      Inc(n);
    end;
  SetLength(Result, n);
  if n < 2 then
    Exit;
  { 7.7.0: a merge sort, n log n (the insertion before it took 0.1 s on the engine's thread for a map of
    10000 climbers). ClimbBetter is a total order - time, date, account - so the board is the same. }
  SetLength(Tmp, n);
  Width := 1;
  while Width < n do
  begin
    Lo := 0;
    while Lo < n do
    begin
      if Lo + Width < n then Mid := Lo + Width else Mid := n;
      if Mid + Width < n then Hi := Mid + Width else Hi := n;
      a := Lo;
      b := Mid;
      t := Lo;
      while (a < Mid) and (b < Hi) do
      begin
        if ClimbBetter(FRecs[Result[b]], FRecs[Result[a]]) then
        begin
          Tmp[t] := Result[b];
          Inc(b);
        end
        else
        begin
          Tmp[t] := Result[a];
          Inc(a);
        end;
        Inc(t);
      end;
      while a < Mid do
      begin
        Tmp[t] := Result[a];
        Inc(a);
        Inc(t);
      end;
      while b < Hi do
      begin
        Tmp[t] := Result[b];
        Inc(b);
        Inc(t);
      end;
      Lo := Hi;
    end;
    All := Result;
    Result := Tmp;
    Tmp := All;
    Width := Width * 2;
  end;
end;

function TClimbTable.MapNames: TStringArray;
var
  k, n: LongInt;
begin
  Result := nil;
  SetLength(Result, FMaps.Count);
  n := 0;
  for k := 0 to FMaps.Count - 1 do
    if TClimbMapList(FMaps[k]).Count > 0 then
    begin
      Result[n] := FRecs[TClimbMapList(FMaps[k]).Items[0]].MapName;
      Inc(n);
    end;
  SetLength(Result, n);
end;

function TClimbTable.GetRunItem(Place: LongInt): PClimbRunRec;
begin
  if (Place >= 0) and (Place < FRunCount) and (FRuns[Place].RunId <> 0) then
    Result := @FRuns[Place]
  else
    Result := nil;
end;

function TClimbTable.Run(RunId: LongInt): PClimbRunRec;
begin
  Result := nil;
  if (RunId > 0) and (RunId < Length(FRunIdx)) and (FRunIdx[RunId] > 0) then
    Result := GetRunItem(FRunIdx[RunId] - 1);
end;

function TClimbTable.AddRun(var R: TClimbRunRec): LongInt;
begin
  { 0 is no run (a hole) }
  if FNextRunId < 1 then
    FNextRunId := 1;
  R.RunId := FNextRunId;
  Inc(FNextRunId);
  if FRunCount >= Length(FRuns) then
    SetLength(FRuns, Length(FRuns) + 256 + Length(FRuns) div 4);
  FRuns[FRunCount] := R;
  FRuns[FRunCount].Dirty := False;
  if R.RunId >= Length(FRunIdx) then
    SetLength(FRunIdx, R.RunId * 2 + 256);
  FRunIdx[R.RunId] := FRunCount + 1;
  MapList(R.MapName, True).AddRun(FRunCount);
  Inc(FRunCount);
  Result := R.RunId;
  TouchRun(Result);
end;

procedure TClimbTable.TouchRun(RunId: LongInt);
var
  P: PClimbRunRec;
begin
  P := Run(RunId);
  if P = nil then
    Exit;
  if (P^.DecidedBy <> '') and (P^.Mode in [CLIMB_PURE,CLIMB_SAVE,CLIMB_COOP]) then
    MapList(P^.MapName, True).ReviewRankValid[P^.Mode] := False;
  Inc(FVersion);
  Inc(FRunRevision);
  P^.ChangedAt := FRunRevision;
  if P^.Dirty then
    Exit;
  P^.Dirty := True;
  if FRunDirtyCount >= Length(FRunDirty) then
    SetLength(FRunDirty, Length(FRunDirty) * 2 + 32);
  FRunDirty[FRunDirtyCount] := RunId;
  Inc(FRunDirtyCount);
end;

{ the record itself did not change: nothing to save, no rank to count again }
procedure TClimbTable.RunFilesChanged(RunId: LongInt);
var
  P: PClimbRunRec;
begin
  P := Run(RunId);
  if P = nil then
    Exit;
  Inc(FRunRevision);
  P^.ChangedAt := FRunRevision;
end;

procedure TClimbTable.RemoveRun(RunId: LongInt);
var
  P: PClimbRunRec;
begin
  P := Run(RunId);
  if P = nil then
    Exit;
  if (P^.DecidedBy <> '') and (P^.Mode in [CLIMB_PURE,CLIMB_SAVE,CLIMB_COOP]) then
    MapList(P^.MapName, True).ReviewRankValid[P^.Mode] := False;
  Inc(FKeyVersion);
  Inc(FRunRevision);
  ClearClimbRun(P^);
  FRunIdx[RunId] := 0;
  if FRunGoneCount >= Length(FRunGone) then
    SetLength(FRunGone, Length(FRunGone) * 2 + 16);
  FRunGone[FRunGoneCount] := RunId;
  Inc(FRunGoneCount);
  SetLength(FRemoved, Length(FRemoved) + 1);
  FRemoved[High(FRemoved)] := RunId;
  Inc(FVersion);
end;

procedure TClimbTable.ForgetRunTime(RunId: LongInt);
var
  Gone, R: PClimbRunRec;
  Runs: TIntArray;
  i, k, g: LongInt;
begin
  Gone := Run(RunId);
  if Gone = nil then
    Exit;
  Runs := RunsOfMap(Gone^.MapName, Gone^.Mode);
  for i := 0 to High(Runs) do
  begin
    R := Run(Runs[i]);
    if (R^.AccountId = Gone^.AccountId) and (R^.PrevTicks = Gone^.Ticks) then
    begin
      R^.PrevTicks := Gone^.PrevTicks;
      R^.PrevDate := Gone^.PrevDate;
      TouchRun(R^.RunId);
    end;
    { a coop run keeps it member by member }
    for k := 0 to High(R^.Squad) do
      for g := 0 to High(Gone^.Squad) do
        if (R^.Squad[k].AccountId > 0) and (R^.Squad[k].AccountId = Gone^.Squad[g].AccountId) and
           (R^.Squad[k].PrevTicks = Gone^.Ticks) then
        begin
          R^.Squad[k].PrevTicks := Gone^.Squad[g].PrevTicks;
          R^.Squad[k].PrevRun := Gone^.Squad[g].PrevRun;
          R^.Squad[k].PrevDate := Gone^.Squad[g].PrevDate;
          TouchRun(R^.RunId);
          Break;
        end;
  end;
end;

{ a member of a coop squad got another account number }
procedure TClimbTable.SquadIds(OldId, NewId: LongInt);
var
  i, k: LongInt;
begin
  for i := 0 to FRunCount - 1 do
    if FRuns[i].RunId <> 0 then
      for k := 0 to High(FRuns[i].Squad) do
        if FRuns[i].Squad[k].AccountId = OldId then
        begin
          FRuns[i].Squad[k].AccountId := NewId;
          TouchRun(FRuns[i].RunId);
        end;
  FNeedRescore := True;
end;

function TClimbTable.PendingRuns: TIntArray;
var
  k, n: LongInt;
begin
  Result := nil;
  SetLength(Result, FRunCount);
  n := 0;
  for k := 0 to FRunCount - 1 do
    if (FRuns[k].RunId <> 0) and (FRuns[k].Status = CLIMB_PENDING) then
    begin
      Result[n] := FRuns[k].RunId;
      Inc(n);
    end;
  SetLength(Result, n);
end;

function TClimbTable.TakeRemovedRuns: TIntArray;
begin
  Result := FRemoved;
  FRemoved := nil;
end;

function TClimbTable.FirstRun(const MapName: AnsiString): PClimbRunRec;
var
  L: TClimbMapList;
  R: PClimbRunRec;
  i: LongInt;
begin
  Result := nil;
  L := MapList(MapName, False);
  if L = nil then Exit;
  for i := 0 to L.RunCount - 1 do
  begin
    R := @FRuns[L.RunPlaces[i]];
    { by the numbers: the clock of the machine may have been set back in between }
    if (R^.RunId <> 0) and (R^.Mode in [CLIMB_PURE, CLIMB_COOP]) and (R^.Ticks > 0) and
       (R^.Status <> CLIMB_REJECTED) and SameText(R^.MapName, MapName) and
       ((Result = nil) or (R^.RunId < Result^.RunId)) then
      Result := R;
  end;
end;

function TClimbTable.RunsOfMap(const MapName: AnsiString; Mode: LongInt): TIntArray;
var
  L: TClimbMapList;
  i, k, n: LongInt;
begin
  Result := nil;
  L := MapList(MapName, False);
  if L = nil then Exit;
  SetLength(Result, L.RunCount);
  n := 0;
  for i := L.RunCount - 1 downto 0 do
  begin
    k := L.RunPlaces[i];
    if (FRuns[k].RunId <> 0) and (FRuns[k].Mode = Mode) and SameText(FRuns[k].MapName, MapName) then
    begin
      Result[n] := FRuns[k].RunId;
      Inc(n);
    end;
  end;
  SetLength(Result, n);
end;

procedure TClimbTable.FlushJournal(W: TStoreWriter);
var
  k, i: LongInt;
  P: PClimbRunRec;
begin
  for k := 0 to FRunGoneCount - 1 do
    W.JournalDeleteClimbRun(FRunGone[k]);
  FRunGoneCount := 0;
  for k := 0 to FRunDirtyCount - 1 do
  begin
    P := Run(FRunDirty[k]);
    if (P <> nil) and P^.Dirty then
    begin
      W.JournalClimbRun(P^);
      P^.Dirty := False;
    end;
  end;
  FRunDirtyCount := 0;
  { removals first: a record that went and came back in the same interval ends as it is now }
  for k := 0 to FGoneCount - 1 do
    W.JournalDeleteClimbTime(FGone[k].AccountId, FGone[k].Mode, FGone[k].MapName);
  FGoneCount := 0;
  for k := 0 to FDirtyCount - 1 do
  begin
    i := FDirty[k];
    if (GetItem(i) <> nil) and FRecs[i].Dirty then
    begin
      W.JournalClimbTime(FRecs[i]);
      FRecs[i].Dirty := False;
    end;
  end;
  FDirtyCount := 0;
end;

function TClimbTable.PendingRemovals: Boolean;
begin
  Result := (FGoneCount > 0) or (FRunGoneCount > 0);
end;

procedure TClimbTable.SnapshotBegin;
begin
  FSnapPos := 0;
  FRunSnapPos := 0;
end;

function TClimbTable.SnapshotStep(W: TStoreWriter; var Budget: LongInt): Boolean;
begin
  while (FSnapPos < FCount) and (Budget > 0) do
  begin
    if FRecs[FSnapPos].AccountId <> 0 then
    begin
      W.SnapshotClimbTime(FRecs[FSnapPos]);
      Dec(Budget);
    end;
    Inc(FSnapPos);
  end;
  if FSnapPos < FCount then
    Exit(False);
  while (FRunSnapPos < FRunCount) and (Budget > 0) do
  begin
    if FRuns[FRunSnapPos].RunId <> 0 then
    begin
      W.SnapshotClimbRun(FRuns[FRunSnapPos]);
      Dec(Budget);
    end;
    Inc(FRunSnapPos);
  end;
  Result := FRunSnapPos >= FRunCount;
end;

end.
