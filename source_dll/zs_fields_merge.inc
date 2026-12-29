{ zs_fields_merge.inc - records cleared, reset and merged, for a shared database three ways (part of zs_fields) }

{ ---------------- reset / merge ---------------- }

procedure ClearProfile(var P: TPlayerProfile);
begin
  Finalize(P);
  FillChar(P, SizeOf(P), 0);
end;

procedure ClearMap(var M: TMapProfile);
begin
  Finalize(M);
  FillChar(M, SizeOf(M), 0);
end;

procedure ClearServer(var S: TServerRecords);
begin
  Finalize(S);
  FillChar(S, SizeOf(S), 0);
end;

procedure ClearPlayerMap(var R: TPlayerMapStats);
begin
  Finalize(R);
  FillChar(R, SizeOf(R), 0);
end;

function NewPlayerMap: PPlayerMapStats;
begin
  New(Result);
  FillChar(Result^, SizeOf(TPlayerMapStats), 0);
end;

procedure FreePlayerMap(var P: PPlayerMapStats);
begin
  if P <> nil then
  begin
    Dispose(P);
    P := nil;
  end;
end;

procedure FreePlayerMaps(var Arr: TPlayerMapPtrArray);
var
  i: LongInt;
begin
  for i := 0 to High(Arr) do
    FreePlayerMap(Arr[i]);
  Arr := nil;
end;

function NewProfile: PPlayerProfile;
begin
  New(Result);
  FillChar(Result^, SizeOf(TPlayerProfile), 0);
end;

procedure FreeProfile(var P: PPlayerProfile);
begin
  if P <> nil then
  begin
    Dispose(P);
    P := nil;
  end;
end;

procedure FreeProfiles(var Arr: TProfilePtrArray);
var
  i: LongInt;
begin
  for i := 0 to High(Arr) do
    FreeProfile(Arr[i]);
  Arr := nil;
end;

procedure ZeroStatFields(Base: Pointer; const Defs: TFieldDefArray);
var
  i: LongInt;
  Ptr: Pointer;
begin
  for i := 0 to High(Defs) do
  begin
    if not Defs[i].Stat then Continue;
    Ptr := Pointer(PtrUInt(Base) + Defs[i].Offset);
    case Defs[i].Kind of
      fkInt32: PLongInt(Ptr)^ := 0;
      fkInt64: PInt64(Ptr)^ := 0;
      fkSingle: PSingle(Ptr)^ := 0;
      fkDouble: PDouble(Ptr)^ := 0;
      fkBool: PBoolean(Ptr)^ := False;
      fkString: PAnsiString(Ptr)^ := '';
      fkHeat: SetLength(THeatCellArray(Ptr^), 0);
      fkFinishHistory: SetLength(TFinishHistory(Ptr^), 0);
      fkMatchups: SetLength(TMatchupCellArray(Ptr^), 0);
      fkPMWeapons: SetLength(TPMWeaponArray(Ptr^), 0);
      fkPMRivals: SetLength(TPMRivalArray(Ptr^), 0);
      fkPMMatchups: SetLength(TPMMatchupArray(Ptr^), 0);
    end;
  end;
end;

{ these do not set Dirty: the caller marks the record with TStatsDB.Touch / TouchMap, which puts it on the
  journal's list only while Dirty is still False. A flag set here would keep a reset or a merge out of the
  journal (and out of the SQL primary) until the next full snapshot. }
{ a mark for one reset of statistics - another reset (here or on another server) has another one }
function NewResetStamp: Int64;
begin
  Result := Int64(Trunc((Now - 25569.0) * 86400000.0)) * 1000 + Random(1000);
  if Result <= 0 then
    Result := 1 + Random(MaxInt);
end;

procedure ResetProfileStats(var P: TPlayerProfile);
begin
  ZeroStatFields(@P, ProfileFields);
  P.StatsResetStamp := NewResetStamp;
end;

procedure ResetMapStats(var M: TMapProfile);
begin
  ZeroStatFields(@M, MapFields);
  M.StatsResetStamp := NewResetStamp;
end;

{ the server statistics gone, the bookkeeping kept: the numbering, the season, the days of the daily work, the
  hit model, the marks of done repairs and the exchange with a shared database (without its base the database
  would keep the old statistics); Stamp 0 = no new mark }
procedure ClearServerStats(var S: TServerRecords; Stamp: Int64);
var
  Keep: TServerRecords;
begin
  Keep := S;
  ClearServer(S);
  S.NextProfileID := Keep.NextProfileID;
  S.NextMapID := Keep.NextMapID;
  { the numbers of climb runs are never given twice, and /zs_fixpoints apply runs once }
  S.ClimbNextRun := Keep.ClimbNextRun;
  S.PointsFixedAt := Keep.PointsFixedAt;
  S.NextSeasonId := Keep.NextSeasonId;
  S.SeasonId := Keep.SeasonId;
  S.SeasonStart := Keep.SeasonStart;
  S.SeasonEnd := Keep.SeasonEnd;
  S.LastBalanceDay := Keep.LastBalanceDay;
  S.LastCheckpointsDay := Keep.LastCheckpointsDay;
  S.LastAutoBackup := Keep.LastAutoBackup;
  { the wait of the check points is bookkeeping of the balance, not a statistic }
  S.CheckWaitSince := Keep.CheckWaitSince;
  S.MatchupsFixed := True;
  S.MatchLengthsSplit := True;
  S.ScoresSplit := True;
  S.HitModel := Keep.HitModel;
  S.SyncBase := Keep.SyncBase;
  S.SyncVersion := Keep.SyncVersion;
  S.SyncDirty := Keep.SyncDirty;
  if Stamp <> 0 then
    S.StatsResetStamp := Stamp
  else
    S.StatsResetStamp := Keep.StatsResetStamp;
end;

{ the statistics were reset here and on another server since Base (both marks differ from Base's and
  from each other): each side holds only what came after its reset }
function ResetOnBothSides(CurStamp, BaseStamp, RemoteStamp: Int64): Boolean;
begin
  Result := (CurStamp <> BaseStamp) and (RemoteStamp <> BaseStamp) and (CurStamp <> RemoteStamp);
end;

procedure MergeAliasArrays(var Dst: TOtherDataArray; const Src: TOtherDataArray);
var
  i, j, n: LongInt;
  Found: Boolean;
begin
  for i := 0 to High(Src) do
  begin
    Found := False;
    for j := 0 to High(Dst) do
      if SameText(OtherDataToString(Dst[j]), OtherDataToString(Src[i])) then
      begin
        Inc(Dst[j].LoginCount, Src[i].LoginCount);
        Inc(Dst[j].TimePlayed, Src[i].TimePlayed);
        Inc(Dst[j].TimeOnSpectator, Src[i].TimeOnSpectator);
        if (Src[i].FirstUsedDate > 0) and ((Dst[j].FirstUsedDate = 0) or (Src[i].FirstUsedDate < Dst[j].FirstUsedDate)) then
          Dst[j].FirstUsedDate := Src[i].FirstUsedDate;
        if Src[i].LastUsedDate > Dst[j].LastUsedDate then
          Dst[j].LastUsedDate := Src[i].LastUsedDate;
        Found := True;
        Break;
      end;
    if not Found then
    begin
      n := Length(Dst);
      SetLength(Dst, n + 1);
      Dst[n] := Src[i];
      Dst[n].FirstUsed := False;
    end;
  end;
end;

{ Skip1 and Skip2 (0 = none): the two accounts being merged, which are one player afterwards and
  cannot be that player's own victim or nemesis }
procedure MergeNemesis(var Dst: TNemesisArray; const Src: TNemesisArray; Skip1, Skip2: LongInt);
var
  Tmp: array[0..5] of TNemesisEntry;
  n, i, j: LongInt;
  T: TNemesisEntry;
begin
  n := 0;
  for i := 0 to 2 do
    if (Dst[i].TargetPlayerID > 0) and (Dst[i].TargetPlayerID <> Skip1) and (Dst[i].TargetPlayerID <> Skip2) then
    begin
      Tmp[n] := Dst[i];
      Inc(n);
    end;
  for i := 0 to 2 do
  begin
    if (Src[i].TargetPlayerID <= 0) or (Src[i].TargetPlayerID = Skip1) or (Src[i].TargetPlayerID = Skip2) then
      Continue;
    j := 0;
    while (j < n) and (Tmp[j].TargetPlayerID <> Src[i].TargetPlayerID) do Inc(j);
    if j < n then
      Inc(Tmp[j].KillCount, Src[i].KillCount)
    else
    begin
      Tmp[n] := Src[i];
      Inc(n);
    end;
  end;
  for i := 0 to n - 2 do
    for j := i + 1 to n - 1 do
      if Tmp[j].KillCount > Tmp[i].KillCount then
      begin
        T := Tmp[i]; Tmp[i] := Tmp[j]; Tmp[j] := T;
      end;
  FillChar(Dst, SizeOf(Dst), 0);
  for i := 0 to Min(2, n - 1) do Dst[i] := Tmp[i];
end;

procedure SumFields(Dst, Src: Pointer; const Defs: TFieldDefArray);
var
  i: LongInt;
  PD, PS: Pointer;
begin
  for i := 0 to High(Defs) do
  begin
    if Defs[i].Merge = mkKeep then Continue;
    PD := Pointer(PtrUInt(Dst) + Defs[i].Offset);
    PS := Pointer(PtrUInt(Src) + Defs[i].Offset);
    case Defs[i].Kind of
      fkInt32:
        case Defs[i].Merge of
          mkSum: Inc(PLongInt(PD)^, PLongInt(PS)^);
          mkMax: if PLongInt(PS)^ > PLongInt(PD)^ then PLongInt(PD)^ := PLongInt(PS)^;
          mkMinPos: if (PLongInt(PS)^ > 0) and ((PLongInt(PD)^ <= 0) or (PLongInt(PS)^ < PLongInt(PD)^)) then PLongInt(PD)^ := PLongInt(PS)^;
        end;
      fkInt64:
        case Defs[i].Merge of
          mkSum: Inc(PInt64(PD)^, PInt64(PS)^);
          mkMax: if PInt64(PS)^ > PInt64(PD)^ then PInt64(PD)^ := PInt64(PS)^;
          mkMinPos: if (PInt64(PS)^ > 0) and ((PInt64(PD)^ <= 0) or (PInt64(PS)^ < PInt64(PD)^)) then PInt64(PD)^ := PInt64(PS)^;
        end;
      fkSingle:
        case Defs[i].Merge of
          mkSum: PSingle(PD)^ := PSingle(PD)^ + PSingle(PS)^;
          mkMax: if PSingle(PS)^ > PSingle(PD)^ then PSingle(PD)^ := PSingle(PS)^;
          mkMinPos: if (PSingle(PS)^ > 0) and ((PSingle(PD)^ <= 0) or (PSingle(PS)^ < PSingle(PD)^)) then PSingle(PD)^ := PSingle(PS)^;
        end;
      fkDouble:
        case Defs[i].Merge of
          mkSum: PDouble(PD)^ := PDouble(PD)^ + PDouble(PS)^;
          mkMax: if PDouble(PS)^ > PDouble(PD)^ then PDouble(PD)^ := PDouble(PS)^;
          mkMinPos: if (PDouble(PS)^ > 0) and ((PDouble(PD)^ <= 0) or (PDouble(PS)^ < PDouble(PD)^)) then PDouble(PD)^ := PDouble(PS)^;
        end;
    end;
  end;
end;

procedure SumProfileCounters(var Dst: TPlayerProfile; const Src: TPlayerProfile);
begin
  SumFields(@Dst, @Src, ProfileFields);
end;

procedure UniqueProfileLists(var P: TPlayerProfile);
begin
  P.OtherNames := Copy(P.OtherNames);
  P.TrustedDevices := Copy(P.TrustedDevices);
  P.Badges := Copy(P.Badges);
  P.Achievements := Copy(P.Achievements);
end;

procedure SortHeat(var A: THeatCellArray; L, R: LongInt);
var
  i, j, Pivot: LongInt;
  T: THeatCell;
begin
  while L < R do
  begin
    i := L;
    j := R;
    Pivot := A[(L + R) shr 1].Cell;
    repeat
      while A[i].Cell < Pivot do
        Inc(i);
      while A[j].Cell > Pivot do
        Dec(j);
      if i <= j then
      begin
        T := A[i];
        A[i] := A[j];
        A[j] := T;
        Inc(i);
        Dec(j);
      end;
    until i > j;
    if j - L < R - j then
    begin
      SortHeat(A, L, j);
      L := i;
    end
    else
    begin
      SortHeat(A, i, R);
      R := j;
    end;
  end;
end;

procedure MergeMapInto(var Dst: TMapProfile; const Src: TMapProfile; Heat: Boolean = True);
var
  i, Lo, Hi, Mid, n, Base: LongInt;
  Found: Boolean;
begin
  SumFields(@Dst, @Src, MapFields);
  Dst.ClimbFinishHistory := MergeFinishHistory(Dst.ClimbFinishHistory, nil, Src.ClimbFinishHistory);
  if (Src.FirstPlayedTime > 0) and ((Dst.FirstPlayedTime <= 0) or (Src.FirstPlayedTime < Dst.FirstPlayedTime)) then
    Dst.FirstPlayedTime := Src.FirstPlayedTime;
  if Src.LastPlayedTime > Dst.LastPlayedTime then
    Dst.LastPlayedTime := Src.LastPlayedTime;
  if (Src.FastestCapSeconds > 0) and ((Dst.FastestCapSeconds <= 0) or (Src.FastestCapSeconds < Dst.FastestCapSeconds)) then
  begin
    Dst.FastestCapSeconds := Src.FastestCapSeconds;
    Dst.FastestCapHolder := Src.FastestCapHolder;
  end;
  if (Dst.AlphaFlagX = 0) and (Dst.AlphaFlagY = 0) then
  begin
    Dst.AlphaFlagX := Src.AlphaFlagX;
    Dst.AlphaFlagY := Src.AlphaFlagY;
  end;
  if (Dst.BravoFlagX = 0) and (Dst.BravoFlagY = 0) then
  begin
    Dst.BravoFlagX := Src.BravoFlagX;
    Dst.BravoFlagY := Src.BravoFlagY;
  end;
  if (Src.MinX <> 0) or (Src.MaxX <> 0) or (Src.MinY <> 0) or (Src.MaxY <> 0) then
  begin
    if (Dst.MinX = 0) and (Dst.MaxX = 0) and (Dst.MinY = 0) and (Dst.MaxY = 0) then
    begin
      Dst.MinX := Src.MinX;
      Dst.MinY := Src.MinY;
      Dst.MaxX := Src.MaxX;
      Dst.MaxY := Src.MaxY;
    end
    else
    begin
      Dst.MinX := Min(Dst.MinX, Src.MinX);
      Dst.MinY := Min(Dst.MinY, Src.MinY);
      Dst.MaxX := Max(Dst.MaxX, Src.MaxX);
      Dst.MaxY := Max(Dst.MaxY, Src.MaxY);
    end;
  end;
  { the weapon matchups of the map, by the pair of weapons }
  MergeMatchupCells(Dst.Matchups, Src.Matchups);
  { the heat cells are places on the map, the same on every server: the cells of Src are added to
    the same cell of Dst, found by halving the sorted cells of Dst }
  if not Heat or (Length(Src.Heat) = 0) then
    Exit;
  if Length(Dst.Heat) > 1 then
    SortHeat(Dst.Heat, 0, High(Dst.Heat));
  Base := Length(Dst.Heat);
  for i := 0 to High(Src.Heat) do
  begin
    Lo := 0;
    Hi := Base - 1;
    Found := False;
    while Lo <= Hi do
    begin
      Mid := (Lo + Hi) shr 1;
      if Dst.Heat[Mid].Cell = Src.Heat[i].Cell then
      begin
        Inc(Dst.Heat[Mid].Kills, Src.Heat[i].Kills);
        Inc(Dst.Heat[Mid].Deaths, Src.Heat[i].Deaths);
        Found := True;
        Break;
      end
      else if Dst.Heat[Mid].Cell < Src.Heat[i].Cell then
        Lo := Mid + 1
      else
        Hi := Mid - 1;
    end;
    if not Found then
    begin
      n := Length(Dst.Heat);
      SetLength(Dst.Heat, n + 1);
      Dst.Heat[n] := Src.Heat[i];
    end;
  end;
end;

procedure MergeServerInto(var Dst: TServerRecords; const Src: TServerRecords);
var
  i, j, n: LongInt;
  Found: Boolean;
begin
  if Src.PeakOnlineCount > Dst.PeakOnlineCount then
  begin
    Dst.PeakOnlineCount := Src.PeakOnlineCount;
    Dst.PeakOnlineDurationSec := Src.PeakOnlineDurationSec;
    Dst.PeakOnlineDate := Src.PeakOnlineDate;
  end;
  for i := 0 to 23 do
    Inc(Dst.HourlyActivity[i], Src.HourlyActivity[i]);
  for i := 0 to 6 do
    for j := 0 to 23 do
      Inc(Dst.WeekdayHour[i, j], Src.WeekdayHour[i, j]);
  for i := 0 to WSLOT_COUNT - 1 do
    for j := 0 to WSLOT_COUNT - 1 do
      Inc(Dst.Matchups[i, j], Src.Matchups[i, j]);
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    for j := 0 to 4 do
      Inc(Dst.WeaponGlobal[i].DistBucket[j], Src.WeaponGlobal[i].DistBucket[j]);
    Dst.WeaponGlobal[i].KillDistSum := Dst.WeaponGlobal[i].KillDistSum + Src.WeaponGlobal[i].KillDistSum;
    Inc(Dst.WeaponGlobal[i].KillDistCount, Src.WeaponGlobal[i].KillDistCount);
    Inc(Dst.WeaponGlobal[i].TTKSumTicks, Src.WeaponGlobal[i].TTKSumTicks);
    Inc(Dst.WeaponGlobal[i].TTKCount, Src.WeaponGlobal[i].TTKCount);
    Inc(Dst.WeaponGlobal[i].VestKills, Src.WeaponGlobal[i].VestKills);
    Inc(Dst.WeaponGlobal[i].Picks, Src.WeaponGlobal[i].Picks);
    for j := 1 to 4 do
      Inc(Dst.WeaponGlobal[i].PicksTeam[j], Src.WeaponGlobal[i].PicksTeam[j]);
  end;
  for i := 0 to 3 do
    for j := 0 to 2 do
    begin
      Inc(Dst.HitModel[i, j].N, Src.HitModel[i, j].N);
      Dst.HitModel[i, j].SumX := Dst.HitModel[i, j].SumX + Src.HitModel[i, j].SumX;
      Dst.HitModel[i, j].SumY := Dst.HitModel[i, j].SumY + Src.HitModel[i, j].SumY;
      Dst.HitModel[i, j].SumXX := Dst.HitModel[i, j].SumXX + Src.HitModel[i, j].SumXX;
      Dst.HitModel[i, j].SumYY := Dst.HitModel[i, j].SumYY + Src.HitModel[i, j].SumYY;
      Dst.HitModel[i, j].SumXY := Dst.HitModel[i, j].SumXY + Src.HitModel[i, j].SumXY;
    end;
  for i := 0 to High(Src.Daily) do
  begin
    Found := False;
    for j := 0 to High(Dst.Daily) do
      if Dst.Daily[j].Day = Src.Daily[i].Day then
      begin
        Inc(Dst.Daily[j].Uniques, Src.Daily[i].Uniques);
        Inc(Dst.Daily[j].NewPlayers, Src.Daily[i].NewPlayers);
        Inc(Dst.Daily[j].Sessions, Src.Daily[i].Sessions);
        Inc(Dst.Daily[j].PlaySeconds, Src.Daily[i].PlaySeconds);
        Inc(Dst.Daily[j].Kills, Src.Daily[i].Kills);
        if Src.Daily[i].PeakOnline > Dst.Daily[j].PeakOnline then
          Dst.Daily[j].PeakOnline := Src.Daily[i].PeakOnline;
        Found := True;
        Break;
      end;
    if not Found then
    begin
      n := Length(Dst.Daily);
      SetLength(Dst.Daily, n + 1);
      Dst.Daily[n] := Src.Daily[i];
    end;
  end;
  Inc(Dst.TotalMatches, Src.TotalMatches);
  Inc(Dst.ScoreFixes, Src.ScoreFixes);
  Inc(Dst.VoidedCaptures, Src.VoidedCaptures);
  Inc(Dst.BalPredCount, Src.BalPredCount);
  Dst.BalBrierSum := Dst.BalBrierSum + Src.BalBrierSum;
  for i := 0 to 9 do
  begin
    Inc(Dst.BalBinCount[i], Src.BalBinCount[i]);
    Inc(Dst.BalBinWins[i], Src.BalBinWins[i]);
  end;
end;

{ ---------------- three-way merges ---------------- }

{ A record (the larger value wins) or a best time (the smaller positive one) three ways: C this
  server's value, B the database's when this server last saw it, R the database's now; True when R
  replaces C. Unchanged here: the database's value, also when another server lowered it (a reset
  there). Better here: the better of the two. Worse here - a record that went down, a best time
  that went up or was cleared - is a reset and stays: the better of the two would bring the old
  value back. }
function TakeRemoteBest(C, B, R: Int64; Smaller: Boolean): Boolean; overload;
begin
  if C = B then
    Result := True
  else if not Smaller then
    Result := (C > B) and (R > C)
  else
    Result := (C > 0) and ((B <= 0) or (C < B)) and (R > 0) and (R < C);
end;

function TakeRemoteBest(C, B, R: Double; Smaller: Boolean): Boolean; overload;
begin
  if C = B then
    Result := True
  else if not Smaller then
    Result := (C > B) and (R > C)
  else
    Result := (C > 0) and ((B <= 0) or (C < B)) and (R > 0) and (R < C);
end;

procedure Merge3Fields(Cur, Base, Remote: Pointer; const Defs: TFieldDefArray);
var
  i: LongInt;
  PC, PB, PR: Pointer;
  Smaller: Boolean;
begin
  for i := 0 to High(Defs) do
  begin
    PC := Pointer(PtrUInt(Cur) + Defs[i].Offset);
    PB := Pointer(PtrUInt(Base) + Defs[i].Offset);
    PR := Pointer(PtrUInt(Remote) + Defs[i].Offset);
    Smaller := Defs[i].Merge = mkMinPos;
    case Defs[i].Kind of
      fkInt32:
        case Defs[i].Merge of
          mkSum: PLongInt(PC)^ := PLongInt(PR)^ + (PLongInt(PC)^ - PLongInt(PB)^);
          mkMax, mkMinPos:
            if TakeRemoteBest(Int64(PLongInt(PC)^), PLongInt(PB)^, PLongInt(PR)^, Smaller) then
              PLongInt(PC)^ := PLongInt(PR)^;
          mkKeep: if PLongInt(PC)^ = PLongInt(PB)^ then PLongInt(PC)^ := PLongInt(PR)^;
        end;
      fkInt64:
        case Defs[i].Merge of
          mkSum: PInt64(PC)^ := PInt64(PR)^ + (PInt64(PC)^ - PInt64(PB)^);
          mkMax, mkMinPos:
            if TakeRemoteBest(PInt64(PC)^, PInt64(PB)^, PInt64(PR)^, Smaller) then
              PInt64(PC)^ := PInt64(PR)^;
          mkKeep: if PInt64(PC)^ = PInt64(PB)^ then PInt64(PC)^ := PInt64(PR)^;
        end;
      fkSingle:
        case Defs[i].Merge of
          mkSum: PSingle(PC)^ := PSingle(PR)^ + (PSingle(PC)^ - PSingle(PB)^);
          mkMax, mkMinPos:
            if TakeRemoteBest(PSingle(PC)^, PSingle(PB)^, PSingle(PR)^, Smaller) then
              PSingle(PC)^ := PSingle(PR)^;
          mkKeep: if PSingle(PC)^ = PSingle(PB)^ then PSingle(PC)^ := PSingle(PR)^;
        end;
      fkDouble:
        case Defs[i].Merge of
          mkSum: PDouble(PC)^ := PDouble(PR)^ + (PDouble(PC)^ - PDouble(PB)^);
          mkMax, mkMinPos:
            if TakeRemoteBest(PDouble(PC)^, PDouble(PB)^, PDouble(PR)^, Smaller) then
              PDouble(PC)^ := PDouble(PR)^;
          mkKeep: if PDouble(PC)^ = PDouble(PB)^ then PDouble(PC)^ := PDouble(PR)^;
        end;
      fkBool:
        if PBoolean(PC)^ = PBoolean(PB)^ then PBoolean(PC)^ := PBoolean(PR)^;
      fkString:
        if PAnsiString(PC)^ = PAnsiString(PB)^ then PAnsiString(PC)^ := PAnsiString(PR)^;
    end;
  end;
end;

{ the day, week and month, and the season: the numbers of the newest one add up; an older one
  is gone for everybody }
procedure Merge3Periods(var Cur: TPlayerProfile; const Base, Remote: TPlayerProfile; const Saved: TPlayerProfile);
var
  i: LongInt;
  K: LongInt;
  C, B, R: TPeriodStats;
begin
  for i := 0 to 2 do
  begin
    K := Max(Saved.Period[i].Key, Remote.Period[i].Key);
    FillChar(C, SizeOf(C), 0);
    FillChar(B, SizeOf(B), 0);
    FillChar(R, SizeOf(R), 0);
    if Saved.Period[i].Key = K then C := Saved.Period[i];
    if Base.Period[i].Key = K then B := Base.Period[i];
    if Remote.Period[i].Key = K then R := Remote.Period[i];
    Cur.Period[i].Key := K;
    Cur.Period[i].Kills := R.Kills + (C.Kills - B.Kills);
    Cur.Period[i].Deaths := R.Deaths + (C.Deaths - B.Deaths);
    Cur.Period[i].PointsDelta := R.PointsDelta + (C.PointsDelta - B.PointsDelta);
    Cur.Period[i].Caps := R.Caps + (C.Caps - B.Caps);
    Cur.Period[i].Wins := R.Wins + (C.Wins - B.Wins);
    Cur.Period[i].Headshots := R.Headshots + (C.Headshots - B.Headshots);
    Cur.Period[i].TimePlayed := R.TimePlayed + (C.TimePlayed - B.TimePlayed);
  end;
  K := Max(Saved.SeasonId, Remote.SeasonId);
  Cur.SeasonId := K;
  Cur.SeasonPoints := 0;
  Cur.SeasonKills := 0;
  Cur.SeasonDeaths := 0;
  Cur.SeasonCaps := 0;
  Cur.SeasonWins := 0;
  Cur.SeasonTime := 0;
  if Remote.SeasonId = K then
  begin
    Cur.SeasonPoints := Remote.SeasonPoints;
    Cur.SeasonKills := Remote.SeasonKills;
    Cur.SeasonDeaths := Remote.SeasonDeaths;
    Cur.SeasonCaps := Remote.SeasonCaps;
    Cur.SeasonWins := Remote.SeasonWins;
    Cur.SeasonTime := Remote.SeasonTime;
  end;
  if Saved.SeasonId = K then
  begin
    Inc(Cur.SeasonPoints, Saved.SeasonPoints);
    Inc(Cur.SeasonKills, Saved.SeasonKills);
    Inc(Cur.SeasonDeaths, Saved.SeasonDeaths);
    Inc(Cur.SeasonCaps, Saved.SeasonCaps);
    Inc(Cur.SeasonWins, Saved.SeasonWins);
    Inc(Cur.SeasonTime, Saved.SeasonTime);
  end;
  if Base.SeasonId = K then
  begin
    Dec(Cur.SeasonPoints, Base.SeasonPoints);
    Dec(Cur.SeasonKills, Base.SeasonKills);
    Dec(Cur.SeasonDeaths, Base.SeasonDeaths);
    Dec(Cur.SeasonCaps, Base.SeasonCaps);
    Dec(Cur.SeasonWins, Base.SeasonWins);
    Dec(Cur.SeasonTime, Base.SeasonTime);
  end;
end;

function AliasIndex(const Arr: TOtherDataArray; const Key: AnsiString): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(Arr) do
    if SameText(OtherDataToString(Arr[k]), Key) then
      Exit(k);
  Result := -1;
end;

{ the names of an account: what this server added to a name since Base goes on top of the name in
  Remote; a name only this server knows is added, one the database dropped stays dropped, and one
  this server dropped (NameHistoryLimit) is dropped there too - unless another server used it
  since. NameLimit > 0 cuts the list to that many, the least recently used go first. }
function Merge3Aliases(const Cur, Base, Remote: TOtherDataArray; NameLimit: LongInt): TOtherDataArray;
var
  i, b, r, n: LongInt;
  Key: AnsiString;
begin
  Result := nil;
  SetLength(Result, Length(Remote));
  n := 0;
  for i := 0 to High(Remote) do
  begin
    Key := OtherDataToString(Remote[i]);
    b := AliasIndex(Base, Key);
    if (b >= 0) and (AliasIndex(Cur, Key) < 0) and (Remote[i].LastUsedDate <= Base[b].LastUsedDate) then
      Continue;
    Result[n] := Remote[i];
    Inc(n);
  end;
  SetLength(Result, n);
  for i := 0 to High(Cur) do
  begin
    Key := OtherDataToString(Cur[i]);
    b := AliasIndex(Base, Key);
    r := AliasIndex(Result, Key);
    if r >= 0 then
    begin
      if b >= 0 then
      begin
        Inc(Result[r].LoginCount, Cur[i].LoginCount - Base[b].LoginCount);
        Inc(Result[r].TimePlayed, Cur[i].TimePlayed - Base[b].TimePlayed);
        Inc(Result[r].TimeOnSpectator, Cur[i].TimeOnSpectator - Base[b].TimeOnSpectator);
        if Cur[i].IsActive <> Base[b].IsActive then Result[r].IsActive := Cur[i].IsActive;
        if Cur[i].LastUsed <> Base[b].LastUsed then Result[r].LastUsed := Cur[i].LastUsed;
      end
      else
      begin
        Inc(Result[r].LoginCount, Cur[i].LoginCount);
        Inc(Result[r].TimePlayed, Cur[i].TimePlayed);
        Inc(Result[r].TimeOnSpectator, Cur[i].TimeOnSpectator);
      end;
      if (Cur[i].FirstUsedDate > 0) and ((Result[r].FirstUsedDate <= 0) or (Cur[i].FirstUsedDate < Result[r].FirstUsedDate)) then
        Result[r].FirstUsedDate := Cur[i].FirstUsedDate;
      if Cur[i].LastUsedDate > Result[r].LastUsedDate then
        Result[r].LastUsedDate := Cur[i].LastUsedDate;
    end
    else if b < 0 then
    begin
      n := Length(Result);
      SetLength(Result, n + 1);
      Result[n] := Cur[i];
    end;
  end;
  while (NameLimit > 0) and (Length(Result) > NameLimit) do
  begin
    r := 0;
    for i := 1 to High(Result) do
      if Result[i].LastUsedDate < Result[r].LastUsedDate then
        r := i;
    for i := r to High(Result) - 1 do
      Result[i] := Result[i + 1];
    SetLength(Result, Length(Result) - 1);
  end;
end;

function TrustedIndex(const Arr: TTrustedDeviceArray; const D: TTrustedDevice): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(Arr) do
    if SameText(Arr[k].HWID, D.HWID) and (Arr[k].IPPrefix = D.IPPrefix) then
      Exit(k);
  Result := -1;
end;

{ the trusted computers of an account, a set: one this server took the trust from (/changepass and /resetpass
  trust only the current computer, /account untrust none) is trusted no more, one the database removed
  stays removed, one added on either side is kept; a computer on both sides keeps the later
  dates. At most MAX_TRUSTED_DEVICES, the least recently added go first. }
function Merge3Trusted(const Cur, Base, Remote: TTrustedDeviceArray): TTrustedDeviceArray;
var
  i, b, c, n: LongInt;
begin
  Result := nil;
  SetLength(Result, Length(Remote) + Length(Cur));
  n := 0;
  for i := 0 to High(Remote) do
  begin
    c := TrustedIndex(Cur, Remote[i]);
    if (c < 0) and (TrustedIndex(Base, Remote[i]) >= 0) then
      Continue;
    Result[n] := Remote[i];
    if c >= 0 then
    begin
      if Cur[c].LastUsed > Result[n].LastUsed then
        Result[n].LastUsed := Cur[c].LastUsed;
      { a computer that is known but no longer trusted (Expire 0) on one of the two is trusted on neither }
      b := TrustedIndex(Base, Remote[i]);
      if (b >= 0) and (Base[b].Expire > 0) and ((Cur[c].Expire = 0) or (Remote[i].Expire = 0)) then
        Result[n].Expire := 0
      else if Cur[c].Expire > Result[n].Expire then
        Result[n].Expire := Cur[c].Expire;
    end;
    Inc(n);
  end;
  for i := 0 to High(Cur) do
    if (TrustedIndex(Remote, Cur[i]) < 0) and (TrustedIndex(Base, Cur[i]) < 0) then
    begin
      Result[n] := Cur[i];
      Inc(n);
    end;
  SetLength(Result, n);
  while Length(Result) > MAX_TRUSTED_DEVICES do
  begin
    c := 0;
    for i := 1 to High(Result) do
      if Result[i].LastUsed < Result[c].LastUsed then
        c := i;
    for i := c to High(Result) - 1 do
      Result[i] := Result[i + 1];
    SetLength(Result, Length(Result) - 1);
  end;
end;

procedure Merge3ProfileBody(var Cur: TPlayerProfile; const Base, Remote: TPlayerProfile; NameLimit: LongInt);
var
  Saved: TPlayerProfile;
  i, j, n: LongInt;
  Found: Boolean;
  Victims, Nemeses: TNemesisArray;
  SameVictims, SameNemeses: Boolean;
begin
  Saved := Cur;
  Merge3Fields(@Cur, @Base, @Remote, ProfileFields);
  { the password is one thing in four fields (hash, salt, rounds, date): all four come from the
    side that changed it - field by field, two changes at once could mix the hash of one server
    with the rounds of the other, and no password would work }
  if (Saved.PassHash <> Base.PassHash) or (Saved.PassSalt <> Base.PassSalt) or (Saved.PassIter <> Base.PassIter) or
     (Saved.PassSetTime <> Base.PassSetTime) then
  begin
    Cur.PassHash := Saved.PassHash;
    Cur.PassSalt := Saved.PassSalt;
    Cur.PassIter := Saved.PassIter;
    Cur.PassSetTime := Saved.PassSetTime;
  end
  else
  begin
    Cur.PassHash := Remote.PassHash;
    Cur.PassSalt := Remote.PassSalt;
    Cur.PassIter := Remote.PassIter;
    Cur.PassSetTime := Remote.PassSetTime;
  end;
  { the points are won and lost in steps on every server: they add up like a counter }
  Cur.Points := Max(0, Remote.Points + (Saved.Points - Base.Points));
  { the protection days are earned a day at a time and spent by the daily balance: fewer here (a
    day spent, a reset) come off the database's days, more here keep the larger of the two (as
    when two accounts are merged, and at the first start with the database) }
  if Saved.ProtectionDays < Base.ProtectionDays then
    Cur.ProtectionDays := Max(0, Remote.ProtectionDays + (Saved.ProtectionDays - Base.ProtectionDays));
  Merge3Periods(Cur, Base, Remote, Saved);
  { the rivals are three pairs: this server's when they changed here, otherwise the database's }
  SameVictims := True;
  SameNemeses := True;
  for i := 0 to 2 do
  begin
    if (Saved.TopVictims[i].TargetPlayerID <> Base.TopVictims[i].TargetPlayerID) or
       (Saved.TopVictims[i].KillCount <> Base.TopVictims[i].KillCount) then
      SameVictims := False;
    if (Saved.TopNemeses[i].TargetPlayerID <> Base.TopNemeses[i].TargetPlayerID) or
       (Saved.TopNemeses[i].KillCount <> Base.TopNemeses[i].KillCount) then
      SameNemeses := False;
  end;
  if SameVictims then Victims := Remote.TopVictims else Victims := Saved.TopVictims;
  if SameNemeses then Nemeses := Remote.TopNemeses else Nemeses := Saved.TopNemeses;
  Cur.TopVictims := Victims;
  Cur.TopNemeses := Nemeses;
  Cur.OtherNames := Merge3Aliases(Saved.OtherNames, Base.OtherNames, Remote.OtherNames, NameLimit);
  { the trusted computers merge as a set with removals (Merge3Trusted); season badges and
    achievements are sets: everything either side has }
  Cur.TrustedDevices := Merge3Trusted(Saved.TrustedDevices, Base.TrustedDevices, Remote.TrustedDevices);
  Cur.Badges := Copy(Remote.Badges);
  for i := 0 to High(Saved.Badges) do
  begin
    Found := False;
    for j := 0 to High(Cur.Badges) do
      if Cur.Badges[j].SeasonId = Saved.Badges[i].SeasonId then
      begin
        if (Saved.Badges[i].Place > 0) and ((Cur.Badges[j].Place <= 0) or (Saved.Badges[i].Place < Cur.Badges[j].Place)) then
          Cur.Badges[j].Place := Saved.Badges[i].Place;
        Found := True;
      end;
    if not Found then
    begin
      n := Length(Cur.Badges);
      SetLength(Cur.Badges, n + 1);
      Cur.Badges[n] := Saved.Badges[i];
    end;
  end;
  Cur.Achievements := Copy(Remote.Achievements);
  for i := 0 to High(Saved.Achievements) do
  begin
    Found := False;
    for j := 0 to High(Cur.Achievements) do
      if Cur.Achievements[j].Id = Saved.Achievements[i].Id then
      begin
        if Saved.Achievements[i].Date < Cur.Achievements[j].Date then
          Cur.Achievements[j].Date := Saved.Achievements[i].Date;
        Found := True;
      end;
    if not Found then
    begin
      n := Length(Cur.Achievements);
      SetLength(Cur.Achievements, n + 1);
      Cur.Achievements[n] := Saved.Achievements[i];
    end;
  end;
  { the runtime fields stay this server's }
  Cur.Dirty := Saved.Dirty;
  Cur.SyncBase := Saved.SyncBase;
  Cur.SyncVersion := Saved.SyncVersion;
  Cur.SyncDirty := Saved.SyncDirty;
end;

function Merge3HeatCells(const Cur, Base, Remote: THeatCellArray): THeatCellArray; forward;

procedure Merge3MapBody(var Cur: TMapProfile; const Base, Remote: TMapProfile);
var
  Saved: TMapProfile;
begin
  Saved := Cur;
  Merge3Fields(@Cur, @Base, @Remote, MapFields);
  Cur.ID := Saved.ID;
  Cur.ClimbFinishHistory := MergeFinishHistory(Saved.ClimbFinishHistory, Base.ClimbFinishHistory, Remote.ClimbFinishHistory);
  if (Remote.FirstPlayedTime > 0) and ((Saved.FirstPlayedTime <= 0) or (Remote.FirstPlayedTime < Saved.FirstPlayedTime)) then
    Cur.FirstPlayedTime := Remote.FirstPlayedTime
  else
    Cur.FirstPlayedTime := Saved.FirstPlayedTime;
  Cur.LastPlayedTime := Max(Saved.LastPlayedTime, Remote.LastPlayedTime);
  { the fastest capture with its holder, as a best time: a reset here stays }
  Cur.FastestCapSeconds := Saved.FastestCapSeconds;
  Cur.FastestCapHolder := Saved.FastestCapHolder;
  if TakeRemoteBest(Saved.FastestCapSeconds, Base.FastestCapSeconds, Remote.FastestCapSeconds, True) then
  begin
    Cur.FastestCapSeconds := Remote.FastestCapSeconds;
    Cur.FastestCapHolder := Remote.FastestCapHolder;
  end;
  Cur.Heat := Merge3HeatCells(Saved.Heat, Base.Heat, Remote.Heat);
  { the weapon matchups add up pair by pair; the date of the last load is the later one }
  Cur.Matchups := Merge3MatchupCells(Saved.Matchups, Base.Matchups, Remote.Matchups);
  Cur.LastLoadedTime := Max(Saved.LastLoadedTime, Remote.LastLoadedTime);
  Cur.Dirty := Saved.Dirty;
  Cur.SyncBase := Saved.SyncBase;
  Cur.SyncVersion := Saved.SyncVersion;
  Cur.SyncDirty := Saved.SyncDirty;
end;

procedure Merge3ServerBody(var Cur: TServerRecords; const Base, Remote: TServerRecords);
var
  Saved: TServerRecords;
  i, j, k, n: LongInt;
  Found: Boolean;

  function S64(C, B, R: Int64): Int64;
  begin
    Result := R + (C - B);
  end;

  function SD(C, B, R: Double): Double;
  begin
    Result := R + (C - B);
  end;

begin
  Saved := Cur;
  Cur := Remote;
  Cur.Daily := Copy(Remote.Daily);
  { the online peak, a record: the database's while it is unchanged here (also when another server
    reset it), the higher one after a new peak here; a lower one here is a reset of the server
    statistics and stays }
  if (Saved.PeakOnlineCount <> Base.PeakOnlineCount) or (Saved.PeakOnlineDurationSec <> Base.PeakOnlineDurationSec) then
  begin
    if (Saved.PeakOnlineCount < Base.PeakOnlineCount) or ((Saved.PeakOnlineCount = Base.PeakOnlineCount) and
       (Saved.PeakOnlineDurationSec < Base.PeakOnlineDurationSec)) or (Saved.PeakOnlineCount > Cur.PeakOnlineCount) then
    begin
      Cur.PeakOnlineCount := Saved.PeakOnlineCount;
      Cur.PeakOnlineDurationSec := Saved.PeakOnlineDurationSec;
      Cur.PeakOnlineDate := Saved.PeakOnlineDate;
    end
    else if (Saved.PeakOnlineCount = Cur.PeakOnlineCount) and (Saved.PeakOnlineDurationSec > Cur.PeakOnlineDurationSec) then
      Cur.PeakOnlineDurationSec := Saved.PeakOnlineDurationSec;
  end;
  for i := 0 to 23 do
    Cur.HourlyActivity[i] := S64(Saved.HourlyActivity[i], Base.HourlyActivity[i], Remote.HourlyActivity[i]);
  for i := 0 to 6 do
    for j := 0 to 23 do
      Cur.WeekdayHour[i, j] := S64(Saved.WeekdayHour[i, j], Base.WeekdayHour[i, j], Remote.WeekdayHour[i, j]);
  for i := 0 to WSLOT_COUNT - 1 do
    for j := 0 to WSLOT_COUNT - 1 do
      Cur.Matchups[i, j] := Remote.Matchups[i, j] + (Saved.Matchups[i, j] - Base.Matchups[i, j]);
  for i := 0 to WSLOT_COUNT - 1 do
  begin
    for j := 0 to 4 do
      Cur.WeaponGlobal[i].DistBucket[j] := S64(Saved.WeaponGlobal[i].DistBucket[j], Base.WeaponGlobal[i].DistBucket[j],
        Remote.WeaponGlobal[i].DistBucket[j]);
    Cur.WeaponGlobal[i].KillDistSum := SD(Saved.WeaponGlobal[i].KillDistSum, Base.WeaponGlobal[i].KillDistSum,
      Remote.WeaponGlobal[i].KillDistSum);
    Cur.WeaponGlobal[i].KillDistCount := S64(Saved.WeaponGlobal[i].KillDistCount, Base.WeaponGlobal[i].KillDistCount,
      Remote.WeaponGlobal[i].KillDistCount);
    Cur.WeaponGlobal[i].TTKSumTicks := S64(Saved.WeaponGlobal[i].TTKSumTicks, Base.WeaponGlobal[i].TTKSumTicks,
      Remote.WeaponGlobal[i].TTKSumTicks);
    Cur.WeaponGlobal[i].TTKCount := S64(Saved.WeaponGlobal[i].TTKCount, Base.WeaponGlobal[i].TTKCount,
      Remote.WeaponGlobal[i].TTKCount);
    Cur.WeaponGlobal[i].VestKills := S64(Saved.WeaponGlobal[i].VestKills, Base.WeaponGlobal[i].VestKills,
      Remote.WeaponGlobal[i].VestKills);
    Cur.WeaponGlobal[i].Picks := S64(Saved.WeaponGlobal[i].Picks, Base.WeaponGlobal[i].Picks, Remote.WeaponGlobal[i].Picks);
    for j := 1 to 4 do
      Cur.WeaponGlobal[i].PicksTeam[j] := S64(Saved.WeaponGlobal[i].PicksTeam[j], Base.WeaponGlobal[i].PicksTeam[j],
        Remote.WeaponGlobal[i].PicksTeam[j]);
  end;
  for i := 0 to 3 do
    for j := 0 to 2 do
    begin
      Cur.HitModel[i, j].N := S64(Saved.HitModel[i, j].N, Base.HitModel[i, j].N, Remote.HitModel[i, j].N);
      Cur.HitModel[i, j].SumX := SD(Saved.HitModel[i, j].SumX, Base.HitModel[i, j].SumX, Remote.HitModel[i, j].SumX);
      Cur.HitModel[i, j].SumY := SD(Saved.HitModel[i, j].SumY, Base.HitModel[i, j].SumY, Remote.HitModel[i, j].SumY);
      Cur.HitModel[i, j].SumXX := SD(Saved.HitModel[i, j].SumXX, Base.HitModel[i, j].SumXX, Remote.HitModel[i, j].SumXX);
      Cur.HitModel[i, j].SumYY := SD(Saved.HitModel[i, j].SumYY, Base.HitModel[i, j].SumYY, Remote.HitModel[i, j].SumYY);
      Cur.HitModel[i, j].SumXY := SD(Saved.HitModel[i, j].SumXY, Base.HitModel[i, j].SumXY, Remote.HitModel[i, j].SumXY);
    end;
  { the days: counters of the same day add up }
  for i := 0 to High(Saved.Daily) do
  begin
    k := -1;
    for j := 0 to High(Base.Daily) do
      if Base.Daily[j].Day = Saved.Daily[i].Day then
        k := j;
    Found := False;
    for j := 0 to High(Cur.Daily) do
      if Cur.Daily[j].Day = Saved.Daily[i].Day then
      begin
        Found := True;
        if k >= 0 then
        begin
          Inc(Cur.Daily[j].Uniques, Saved.Daily[i].Uniques - Base.Daily[k].Uniques);
          Inc(Cur.Daily[j].NewPlayers, Saved.Daily[i].NewPlayers - Base.Daily[k].NewPlayers);
          Inc(Cur.Daily[j].Sessions, Saved.Daily[i].Sessions - Base.Daily[k].Sessions);
          Inc(Cur.Daily[j].PlaySeconds, Saved.Daily[i].PlaySeconds - Base.Daily[k].PlaySeconds);
          Inc(Cur.Daily[j].Kills, Saved.Daily[i].Kills - Base.Daily[k].Kills);
        end
        else
        begin
          Inc(Cur.Daily[j].Uniques, Saved.Daily[i].Uniques);
          Inc(Cur.Daily[j].NewPlayers, Saved.Daily[i].NewPlayers);
          Inc(Cur.Daily[j].Sessions, Saved.Daily[i].Sessions);
          Inc(Cur.Daily[j].PlaySeconds, Saved.Daily[i].PlaySeconds);
          Inc(Cur.Daily[j].Kills, Saved.Daily[i].Kills);
        end;
        { the peak of the day is a record: a lower one here (a reset) stays }
        if k >= 0 then
        begin
          if not TakeRemoteBest(Int64(Saved.Daily[i].PeakOnline), Base.Daily[k].PeakOnline, Cur.Daily[j].PeakOnline, False) then
            Cur.Daily[j].PeakOnline := Saved.Daily[i].PeakOnline;
        end
        else if Saved.Daily[i].PeakOnline > Cur.Daily[j].PeakOnline then
          Cur.Daily[j].PeakOnline := Saved.Daily[i].PeakOnline;
        Break;
      end;
    if not Found and (k < 0) then
    begin
      n := Length(Cur.Daily);
      SetLength(Cur.Daily, n + 1);
      Cur.Daily[n] := Saved.Daily[i];
    end;
  end;
  { a day this server does not have any more (a reset of the server statistics, or the oldest day
    dropped after a year) takes its part out of the database's day, and a day nothing is left of
    goes, as the heat cells of a map do; the other servers' part since then stays }
  for k := 0 to High(Base.Daily) do
  begin
    Found := False;
    for i := 0 to High(Saved.Daily) do
      if Saved.Daily[i].Day = Base.Daily[k].Day then
        Found := True;
    if Found then
      Continue;
    for j := High(Cur.Daily) downto 0 do
      if Cur.Daily[j].Day = Base.Daily[k].Day then
      begin
        Cur.Daily[j].Uniques := Max(0, Cur.Daily[j].Uniques - Base.Daily[k].Uniques);
        Cur.Daily[j].NewPlayers := Max(0, Cur.Daily[j].NewPlayers - Base.Daily[k].NewPlayers);
        Cur.Daily[j].Sessions := Max(0, Cur.Daily[j].Sessions - Base.Daily[k].Sessions);
        Cur.Daily[j].PlaySeconds := Max(Int64(0), Cur.Daily[j].PlaySeconds - Base.Daily[k].PlaySeconds);
        Cur.Daily[j].Kills := Max(0, Cur.Daily[j].Kills - Base.Daily[k].Kills);
        if Cur.Daily[j].PeakOnline <= Base.Daily[k].PeakOnline then
          Cur.Daily[j].PeakOnline := 0;
        if (Cur.Daily[j].Uniques = 0) and (Cur.Daily[j].NewPlayers = 0) and (Cur.Daily[j].Sessions = 0) and
           (Cur.Daily[j].PlaySeconds = 0) and (Cur.Daily[j].Kills = 0) and (Cur.Daily[j].PeakOnline = 0) then
        begin
          for n := j to High(Cur.Daily) - 1 do
            Cur.Daily[n] := Cur.Daily[n + 1];
          SetLength(Cur.Daily, Length(Cur.Daily) - 1);
        end;
      end;
  end;
  Cur.TotalMatches := S64(Saved.TotalMatches, Base.TotalMatches, Remote.TotalMatches);
  Cur.ScoreFixes := S64(Saved.ScoreFixes, Base.ScoreFixes, Remote.ScoreFixes);
  Cur.VoidedCaptures := S64(Saved.VoidedCaptures, Base.VoidedCaptures, Remote.VoidedCaptures);
  Cur.BalPredCount := S64(Saved.BalPredCount, Base.BalPredCount, Remote.BalPredCount);
  Cur.BalBrierSum := SD(Saved.BalBrierSum, Base.BalBrierSum, Remote.BalBrierSum);
  for i := 0 to 9 do
  begin
    Cur.BalBinCount[i] := S64(Saved.BalBinCount[i], Base.BalBinCount[i], Remote.BalBinCount[i]);
    Cur.BalBinWins[i] := S64(Saved.BalBinWins[i], Base.BalBinWins[i], Remote.BalBinWins[i]);
  end;
  { the settings of the whole database: this server's when it changed them }
  if Saved.NextProfileID <> Base.NextProfileID then Cur.NextProfileID := Max(Saved.NextProfileID, Remote.NextProfileID);
  if Saved.NextMapID <> Base.NextMapID then Cur.NextMapID := Max(Saved.NextMapID, Remote.NextMapID);
  Cur.ClimbNextRun := Max(Saved.ClimbNextRun, Remote.ClimbNextRun);
  if Saved.NextSeasonId <> Base.NextSeasonId then Cur.NextSeasonId := Max(Saved.NextSeasonId, Remote.NextSeasonId);
  { the running season is one: its number and its dates come from the same server - this one's
    when it began a season with a higher number than the database's (of two seasons, begun at the
    same time or brought along at the first start with the database, the higher number goes on), or
    put right the dates of the season the database still has as it was (SeasonStartCheck) }
  if ((Saved.SeasonId <> Base.SeasonId) or (Saved.SeasonStart <> Base.SeasonStart) or
     (Saved.SeasonEnd <> Base.SeasonEnd)) and ((Saved.SeasonId > Remote.SeasonId) or
     ((Saved.SeasonId = Remote.SeasonId) and (Remote.SeasonId = Base.SeasonId) and
     (Remote.SeasonStart = Base.SeasonStart))) then
  begin
    Cur.SeasonId := Saved.SeasonId;
    Cur.SeasonStart := Saved.SeasonStart;
    Cur.SeasonEnd := Saved.SeasonEnd;
  end;
  if Saved.LastBalanceDay <> Base.LastBalanceDay then Cur.LastBalanceDay := Max(Saved.LastBalanceDay, Remote.LastBalanceDay);
  if Saved.LastCheckpointsDay <> Base.LastCheckpointsDay then
    Cur.LastCheckpointsDay := Max(Saved.LastCheckpointsDay, Remote.LastCheckpointsDay);
  if Saved.CheckWaitSince <> Base.CheckWaitSince then Cur.CheckWaitSince := Saved.CheckWaitSince;
  if Saved.LastAutoBackup <> Base.LastAutoBackup then Cur.LastAutoBackup := Max(Saved.LastAutoBackup, Remote.LastAutoBackup);
  if Saved.MatchupsFixed <> Base.MatchupsFixed then Cur.MatchupsFixed := Saved.MatchupsFixed;
  if Saved.MatchLengthsSplit <> Base.MatchLengthsSplit then Cur.MatchLengthsSplit := Saved.MatchLengthsSplit;
  if Saved.ScoresSplit <> Base.ScoresSplit then Cur.ScoresSplit := Saved.ScoresSplit;
  if Saved.PointsFixedAt <> Base.PointsFixedAt then Cur.PointsFixedAt := Max(Saved.PointsFixedAt, Remote.PointsFixedAt);
  Cur.Dirty := Saved.Dirty;
  Cur.SyncBase := Saved.SyncBase;
  Cur.SyncVersion := Saved.SyncVersion;
  Cur.SyncDirty := Saved.SyncDirty;
end;

{ the statistics of a record were reset here and on another server at the same time: each side
  holds only what came after its own reset, so both add up from a base reset the same way (from the old base
  the reset would be taken away twice: 7 kills, two resets, -7). The newest mark of the two stays. }
procedure Merge3Profile(var Cur: TPlayerProfile; const Base, Remote: TPlayerProfile; NameLimit: LongInt);
var
  B0: TPlayerProfile;
  Stamp: Int64;
begin
  if ResetOnBothSides(Cur.StatsResetStamp, Base.StatsResetStamp, Remote.StatsResetStamp) then
  begin
    Stamp := Max(Cur.StatsResetStamp, Remote.StatsResetStamp);
    B0 := Base;
    ZeroStatFields(@B0, ProfileFields);
    B0.StatsResetStamp := Cur.StatsResetStamp;
    Merge3ProfileBody(Cur, B0, Remote, NameLimit);
    Cur.StatsResetStamp := Stamp;
  end
  else
    Merge3ProfileBody(Cur, Base, Remote, NameLimit);
end;

procedure Merge3Map(var Cur: TMapProfile; const Base, Remote: TMapProfile);
var
  B0: TMapProfile;
  Stamp: Int64;
begin
  if ResetOnBothSides(Cur.StatsResetStamp, Base.StatsResetStamp, Remote.StatsResetStamp) then
  begin
    Stamp := Max(Cur.StatsResetStamp, Remote.StatsResetStamp);
    B0 := Base;
    ZeroStatFields(@B0, MapFields);
    B0.StatsResetStamp := Cur.StatsResetStamp;
    Merge3MapBody(Cur, B0, Remote);
    Cur.StatsResetStamp := Stamp;
  end
  else
    Merge3MapBody(Cur, Base, Remote);
end;

procedure Merge3Server(var Cur: TServerRecords; const Base, Remote: TServerRecords);
var
  B0: TServerRecords;
  Stamp: Int64;
begin
  Stamp := Remote.StatsResetStamp;
  if Cur.StatsResetStamp <> Base.StatsResetStamp then
    Stamp := Cur.StatsResetStamp;
  if ResetOnBothSides(Cur.StatsResetStamp, Base.StatsResetStamp, Remote.StatsResetStamp) then
  begin
    Stamp := Max(Cur.StatsResetStamp, Remote.StatsResetStamp);
    B0 := Base;
    ClearServerStats(B0, 0);
    Merge3ServerBody(Cur, B0, Remote);
  end
  else
    Merge3ServerBody(Cur, Base, Remote);
  Cur.StatsResetStamp := Stamp;
end;

procedure MergeProfileInto(var Dst: TPlayerProfile; const Src: TPlayerProfile; StartingPoints: LongInt);
var
  i, j, n, Skip1, Skip2: LongInt;
  Found: Boolean;
begin
  SumProfileCounters(Dst, Src);
  { points: keep what both accounts earned above the starting value }
  Dst.Points := Max(0, Dst.Points + (Src.Points - StartingPoints));
  if (Src.RegisterTime > 0) and ((Dst.RegisterTime = 0) or (Src.RegisterTime < Dst.RegisterTime)) then
    Dst.RegisterTime := Src.RegisterTime;
  { two accounts of this database become one player: kills between them are no rivalry; the sums
    of other servers (no id or the same id) keep their lists as they are }
  Skip1 := 0;
  Skip2 := 0;
  if (Dst.ID > 0) and (Src.ID > 0) and (Dst.ID <> Src.ID) then
  begin
    Skip1 := Dst.ID;
    Skip2 := Src.ID;
  end;
  MergeNemesis(Dst.TopVictims, Src.TopVictims, Skip1, Skip2);
  MergeNemesis(Dst.TopNemeses, Src.TopNemeses, Skip1, Skip2);
  MergeAliasArrays(Dst.OtherNames, Src.OtherNames);
  { no e-mail of Src any more. The recovery address belongs to the password it recovers: an address
    verified for Src could reset the password of Dst. /zs_merge carries it with the password (CarryPassword). }
  if Src.SeasonId = Dst.SeasonId then
  begin
    Inc(Dst.SeasonPoints, Src.SeasonPoints);
    Inc(Dst.SeasonKills, Src.SeasonKills);
    Inc(Dst.SeasonDeaths, Src.SeasonDeaths);
    Inc(Dst.SeasonCaps, Src.SeasonCaps);
    Inc(Dst.SeasonWins, Src.SeasonWins);
    Inc(Dst.SeasonTime, Src.SeasonTime);
  end;
  for i := 0 to 2 do
    if (Src.Period[i].Key <> 0) and (Src.Period[i].Key = Dst.Period[i].Key) then
    begin
      Inc(Dst.Period[i].Kills, Src.Period[i].Kills);
      Inc(Dst.Period[i].Deaths, Src.Period[i].Deaths);
      Inc(Dst.Period[i].PointsDelta, Src.Period[i].PointsDelta);
      Inc(Dst.Period[i].Caps, Src.Period[i].Caps);
      Inc(Dst.Period[i].Wins, Src.Period[i].Wins);
      Inc(Dst.Period[i].Headshots, Src.Period[i].Headshots);
      Inc(Dst.Period[i].TimePlayed, Src.Period[i].TimePlayed);
    end;
  for i := 0 to High(Src.Badges) do
  begin
    Found := False;
    for j := 0 to High(Dst.Badges) do
      if Dst.Badges[j].SeasonId = Src.Badges[i].SeasonId then
      begin
        { the better place of the season; a badge without a place takes the other one's }
        if (Src.Badges[i].Place > 0) and ((Dst.Badges[j].Place <= 0) or (Src.Badges[i].Place < Dst.Badges[j].Place)) then
          Dst.Badges[j].Place := Src.Badges[i].Place;
        Found := True;
      end;
    if not Found then
    begin
      n := Length(Dst.Badges);
      SetLength(Dst.Badges, n + 1);
      Dst.Badges[n] := Src.Badges[i];
    end;
  end;
  for i := 0 to High(Src.Achievements) do
  begin
    Found := False;
    for j := 0 to High(Dst.Achievements) do
      if Dst.Achievements[j].Id = Src.Achievements[i].Id then
      begin
        if Src.Achievements[i].Date < Dst.Achievements[j].Date then
          Dst.Achievements[j].Date := Src.Achievements[i].Date;
        Found := True;
      end;
    if not Found then
    begin
      n := Length(Dst.Achievements);
      SetLength(Dst.Achievements, n + 1);
      Dst.Achievements[n] := Src.Achievements[i];
    end;
  end;
  { no Dirty here: TStatsDB.MergeProfile touches the account afterwards, see ResetProfileStats }
end;

procedure AdoptNewerPeriods(var Dst: TPlayerProfile; const Src: TPlayerProfile);
var
  j: LongInt;
begin
  if Src.SeasonId > Dst.SeasonId then
  begin
    { what Dst counted in an older season is over (its archive keeps it): the same as RollSeason }
    Dst.SeasonId := Src.SeasonId;
    Dst.SeasonPoints := 0;
    Dst.SeasonKills := 0;
    Dst.SeasonDeaths := 0;
    Dst.SeasonCaps := 0;
    Dst.SeasonWins := 0;
    Dst.SeasonTime := 0;
  end;
  for j := 0 to 2 do
    if Src.Period[j].Key > Dst.Period[j].Key then
    begin
      FillChar(Dst.Period[j], SizeOf(TPeriodStats), 0);
      Dst.Period[j].Key := Src.Period[j].Key;
    end;
end;

{ The counts by length came after five fixed levels, so an older account holds its streaks of 5,
  10, 15, 20 and 25 kills only in SpreeKills ... GodlikeKills, which still count up with them. The
  larger of the two is taken where they meet, never fewer than for a longer streak (a streak that
  reached 7 kills reached 5 as well), and at least one up to the best streak. This is read, never
  written back: with Engine = mysql every server would add what it filled in to the shared record. }
function SpreeLivesAt(const P: TPlayerProfile; Kills: LongInt): LongInt;
var
  k: LongInt;
begin
  Kills := EnsureRange(Kills, 1, SPREE_MAX_KILLS);
  Result := 0;
  for k := SPREE_MAX_KILLS downto Kills do
  begin
    Result := Max(Result, P.SpreeLives[k]);
    case k of
      5: Result := Max(Result, P.SpreeKills);
      10: Result := Max(Result, P.RampageKills);
      15: Result := Max(Result, P.DominatingSpreeKills);
      20: Result := Max(Result, P.UnstoppableKills);
      25: Result := Max(Result, P.GodlikeKills);
    end;
  end;
  if (Result = 0) and (P.MaxKillStreak >= Kills) then
    Result := 1;
end;
