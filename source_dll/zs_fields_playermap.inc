{ zs_fields_playermap.inc - the lists of the player-on-map records ([Matrix]) and their merges (part of zs_fields) }

const
  PM_POINTS_ID = 22;   { the points won and lost on a map may be below 0 }

function PMWeaponPos(const A: TPMWeaponArray; Slot: LongInt; out Pos: LongInt): Boolean;
var
  Lo, Hi, Mid: LongInt;
begin
  Lo := 0;
  Hi := High(A);
  while Lo <= Hi do
  begin
    Mid := (Lo + Hi) shr 1;
    if A[Mid].Slot = Slot then
    begin
      Pos := Mid;
      Exit(True);
    end;
    if A[Mid].Slot < Slot then
      Lo := Mid + 1
    else
      Hi := Mid - 1;
  end;
  Pos := Lo;
  Result := False;
end;

function PMRivalPos(const A: TPMRivalArray; Id: LongInt; out Pos: LongInt): Boolean;
var
  Lo, Hi, Mid: LongInt;
begin
  Lo := 0;
  Hi := High(A);
  while Lo <= Hi do
  begin
    Mid := (Lo + Hi) shr 1;
    if A[Mid].Id = Id then
    begin
      Pos := Mid;
      Exit(True);
    end;
    if A[Mid].Id < Id then
      Lo := Mid + 1
    else
      Hi := Mid - 1;
  end;
  Pos := Lo;
  Result := False;
end;

function PMMatchupPos(const A: TPMMatchupArray; Mine, Theirs: LongInt; out Pos: LongInt): Boolean;
var
  Lo, Hi, Mid, Key, K: LongInt;
begin
  Key := Mine * 64 + Theirs;
  Lo := 0;
  Hi := High(A);
  while Lo <= Hi do
  begin
    Mid := (Lo + Hi) shr 1;
    K := A[Mid].Mine * 64 + A[Mid].Theirs;
    if K = Key then
    begin
      Pos := Mid;
      Exit(True);
    end;
    if K < Key then
      Lo := Mid + 1
    else
      Hi := Mid - 1;
  end;
  Pos := Lo;
  Result := False;
end;

function MatchupCellPos(const A: TMatchupCellArray; Killer, Victim: LongInt; out Pos: LongInt): Boolean;
var
  Lo, Hi, Mid, Key, K: LongInt;
begin
  Key := Killer * 64 + Victim;
  Lo := 0;
  Hi := High(A);
  while Lo <= Hi do
  begin
    Mid := (Lo + Hi) shr 1;
    K := A[Mid].Killer * 64 + A[Mid].Victim;
    if K = Key then
    begin
      Pos := Mid;
      Exit(True);
    end;
    if K < Key then
      Lo := Mid + 1
    else
      Hi := Mid - 1;
  end;
  Pos := Lo;
  Result := False;
end;

function HeatCellPos(const A: THeatCellArray; Cell: LongInt; out Pos: LongInt): Boolean;
var
  Lo, Hi, Mid: LongInt;
begin
  Lo := 0;
  Hi := High(A);
  while Lo <= Hi do
  begin
    Mid := (Lo + Hi) shr 1;
    if A[Mid].Cell = Cell then
    begin
      Pos := Mid;
      Exit(True);
    end;
    if A[Mid].Cell < Cell then
      Lo := Mid + 1
    else
      Hi := Mid - 1;
  end;
  Pos := Lo;
  Result := False;
end;

{ the counters (the fields added up on a merge) of a record or an entry that went below 0 are 0;
  SkipId is a counter that may be below 0 (0 = none) }
procedure ClampSums(Base: Pointer; const Defs: TFieldDefArray; SkipId: Word);
var
  i: LongInt;
  Ptr: Pointer;
begin
  for i := 0 to High(Defs) do
  begin
    if (Defs[i].Merge <> mkSum) or (Defs[i].Id = SkipId) then
      Continue;
    Ptr := Pointer(PtrUInt(Base) + Defs[i].Offset);
    case Defs[i].Kind of
      fkInt32: if PLongInt(Ptr)^ < 0 then PLongInt(Ptr)^ := 0;
      fkInt64: if PInt64(Ptr)^ < 0 then PInt64(Ptr)^ := 0;
      fkSingle: if PSingle(Ptr)^ < 0 then PSingle(Ptr)^ := 0;
      fkDouble: if PDouble(Ptr)^ < 0 then PDouble(Ptr)^ := 0;
    end;
  end;
end;

{ every counter of an entry is 0: nothing is left of it }
function SumsZero(Base: Pointer; const Defs: TFieldDefArray): Boolean;
var
  i: LongInt;
  Ptr: Pointer;
begin
  Result := False;
  for i := 0 to High(Defs) do
  begin
    if Defs[i].Merge <> mkSum then
      Continue;
    Ptr := Pointer(PtrUInt(Base) + Defs[i].Offset);
    case Defs[i].Kind of
      fkInt32: if PLongInt(Ptr)^ <> 0 then Exit;
      fkInt64: if PInt64(Ptr)^ <> 0 then Exit;
      fkSingle: if PSingle(Ptr)^ <> 0 then Exit;
      fkDouble: if PDouble(Ptr)^ <> 0 then Exit;
    end;
  end;
  Result := True;
end;

function PlayerMapEmpty(const R: TPlayerMapStats): Boolean;
var
  i: LongInt;
  Ptr: Pointer;
begin
  Result := False;
  if (Length(R.Weapons) > 0) or (Length(R.Rivals) > 0) or (Length(R.Matchups) > 0) or (Length(R.Heat) > 0) then
    Exit;
  for i := 0 to High(PlayerMapFields) do
  begin
    if not PlayerMapFields[i].Stat then
      Continue;
    Ptr := Pointer(PtrUInt(@R) + PlayerMapFields[i].Offset);
    case PlayerMapFields[i].Kind of
      fkInt32: if PLongInt(Ptr)^ <> 0 then Exit;
      fkInt64: if PInt64(Ptr)^ <> 0 then Exit;
      fkSingle: if PSingle(Ptr)^ <> 0 then Exit;
      fkDouble: if PDouble(Ptr)^ <> 0 then Exit;
    end;
  end;
  Result := True;
end;

{ the kills and deaths between the two, the rival's weight in a full list }
function RivalFights(const E: TPMRival): Int64; inline;
begin
  Result := Int64(E.Kills) + E.Deaths;
end;

function PMWeakestRival(const A: TPMRivalArray): LongInt;
var
  k: LongInt;
begin
  Result := -1;
  for k := 0 to High(A) do
    if (Result < 0) or (RivalFights(A[k]) < RivalFights(A[Result])) or
       ((RivalFights(A[k]) = RivalFights(A[Result])) and (A[k].LastFight < A[Result].LastFight)) then
      Result := k;
end;

procedure PMTrimRivals(var A: TPMRivalArray; MaxRivals: LongInt);
var
  Keys: array of Int64;
  Order, Drop: TIntArray;
  i, n, Excess: LongInt;
begin
  Excess := Length(A) - MaxRivals;
  if (MaxRivals <= 0) or (Excess <= 0) then
    Exit;
  if Excess = 1 then
  begin
    Delete(A, PMWeakestRival(A), 1);
    Exit;
  end;
  { many at once (lists added up): the weakest first, by fights, then by the minute of the last one }
  SetLength(Keys, Length(A));
  for i := 0 to High(A) do
    Keys[i] := (RivalFights(A[i]) shl 32) + EnsureRange(Trunc(A[i].LastFight * 1440), 0, High(LongInt));
  SetLength(Order, Length(A));
  for i := 0 to High(Order) do
    Order[i] := i;
  SortPlaces(Keys, Order, 0, High(Order));
  SetLength(Drop, Length(A));
  for i := 0 to Excess - 1 do
    Drop[Order[i]] := 1;
  n := 0;
  for i := 0 to High(A) do
    if Drop[i] = 0 then
    begin
      A[n] := A[i];
      Inc(n);
    end;
  SetLength(A, n);
end;

procedure MergeMatchupCells(var Dst: TMatchupCellArray; const Src: TMatchupCellArray);
var
  i, p: LongInt;
begin
  if Length(Src) = 0 then
    Exit;
  Dst := Copy(Dst);
  for i := 0 to High(Src) do
    if MatchupCellPos(Dst, Src[i].Killer, Src[i].Victim, p) then
      Inc(Dst[p].Kills, Src[i].Kills)
    else
      Insert(Src[i], Dst, p);
end;

function Merge3MatchupCells(const Cur, Base, Remote: TMatchupCellArray): TMatchupCellArray;
var
  i, p, q, n: LongInt;
  E, Z: TMatchupCell;
begin
  Result := Copy(Remote);
  for i := 0 to High(Cur) do
  begin
    E := Cur[i];
    FillChar(Z, SizeOf(Z), 0);
    if MatchupCellPos(Base, E.Killer, E.Victim, q) then
      Z := Base[q];
    if MatchupCellPos(Result, E.Killer, E.Victim, p) then
      Inc(Result[p].Kills, E.Kills - Z.Kills)
    else
    begin
      Dec(E.Kills, Z.Kills);
      Insert(E, Result, p);
    end;
  end;
  { a pair this server does not have any more (a reset) takes its part out of the database's }
  for i := 0 to High(Base) do
    if not MatchupCellPos(Cur, Base[i].Killer, Base[i].Victim, q) and
       MatchupCellPos(Result, Base[i].Killer, Base[i].Victim, p) then
      Dec(Result[p].Kills, Base[i].Kills);
  n := 0;
  for i := 0 to High(Result) do
    if Result[i].Kills > 0 then
    begin
      Result[n] := Result[i];
      Inc(n);
    end;
  SetLength(Result, n);
end;

procedure MergePlayerMapInto(var Dst: TPlayerMapStats; const Src: TPlayerMapStats; MaxRivals: LongInt);
var
  i, p: LongInt;
begin
  SumFields(@Dst, @Src, PlayerMapFields);
  if Length(Src.Weapons) > 0 then
  begin
    Dst.Weapons := Copy(Dst.Weapons);
    for i := 0 to High(Src.Weapons) do
      if PMWeaponPos(Dst.Weapons, Src.Weapons[i].Slot, p) then
        SumFields(@Dst.Weapons[p], @Src.Weapons[i], PMWeaponFields)
      else
        Insert(Src.Weapons[i], Dst.Weapons, p);
  end;
  if Length(Src.Rivals) > 0 then
  begin
    Dst.Rivals := Copy(Dst.Rivals);
    for i := 0 to High(Src.Rivals) do
      if PMRivalPos(Dst.Rivals, Src.Rivals[i].Id, p) then
        SumFields(@Dst.Rivals[p], @Src.Rivals[i], PMRivalFields)
      else
        Insert(Src.Rivals[i], Dst.Rivals, p);
  end;
  if Length(Src.Matchups) > 0 then
  begin
    Dst.Matchups := Copy(Dst.Matchups);
    for i := 0 to High(Src.Matchups) do
      if PMMatchupPos(Dst.Matchups, Src.Matchups[i].Mine, Src.Matchups[i].Theirs, p) then
        SumFields(@Dst.Matchups[p], @Src.Matchups[i], PMMatchupFields)
      else
        Insert(Src.Matchups[i], Dst.Matchups, p);
  end;
  if Length(Src.Heat) > 0 then
  begin
    Dst.Heat := Copy(Dst.Heat);
    for i := 0 to High(Src.Heat) do
      if HeatCellPos(Dst.Heat, Src.Heat[i].Cell, p) then
      begin
        Inc(Dst.Heat[p].Kills, Src.Heat[i].Kills);
        Inc(Dst.Heat[p].Deaths, Src.Heat[i].Deaths);
      end
      else
        Insert(Src.Heat[i], Dst.Heat, p);
  end;
  PMTrimRivals(Dst.Rivals, MaxRivals);
end;

{ The lists three ways, entry by entry (Merge3Fields per entry): an entry of Cur puts its change
  since Base on top of Remote's entry (or on nothing, when Remote has none); an entry of Base that
  Cur does not have any more (a reset, a trimmed rival) takes its part out of Remote's. A count
  never goes below 0, and an entry with nothing left goes. }
function Merge3Weapons(const Cur, Base, Remote: TPMWeaponArray): TPMWeaponArray;
var
  i, p, q, n: LongInt;
  E, B0, R0: TPMWeapon;
begin
  Result := Copy(Remote);
  for i := 0 to High(Cur) do
  begin
    E := Cur[i];
    FillChar(B0, SizeOf(B0), 0);
    B0.Slot := E.Slot;
    if PMWeaponPos(Base, E.Slot, q) then
      B0 := Base[q];
    if PMWeaponPos(Result, E.Slot, p) then
    begin
      Merge3Fields(@E, @B0, @Result[p], PMWeaponFields);
      Result[p] := E;
    end
    else
    begin
      FillChar(R0, SizeOf(R0), 0);
      R0.Slot := E.Slot;
      Merge3Fields(@E, @B0, @R0, PMWeaponFields);
      Insert(E, Result, p);
    end;
  end;
  for i := 0 to High(Base) do
    if not PMWeaponPos(Cur, Base[i].Slot, q) and PMWeaponPos(Result, Base[i].Slot, p) then
    begin
      FillChar(E, SizeOf(E), 0);
      E.Slot := Base[i].Slot;
      Merge3Fields(@E, @Base[i], @Result[p], PMWeaponFields);
      Result[p] := E;
    end;
  n := 0;
  for i := 0 to High(Result) do
  begin
    ClampSums(@Result[i], PMWeaponFields, 0);
    if not SumsZero(@Result[i], PMWeaponFields) then
    begin
      Result[n] := Result[i];
      Inc(n);
    end;
  end;
  SetLength(Result, n);
end;

{ as Merge3Weapons; the last fight is the later of the two sides }
function Merge3Rivals(const Cur, Base, Remote: TPMRivalArray): TPMRivalArray;
var
  i, p, q, n: LongInt;
  E, B0, R0: TPMRival;
  Last: Double;
begin
  Result := Copy(Remote);
  for i := 0 to High(Cur) do
  begin
    E := Cur[i];
    FillChar(B0, SizeOf(B0), 0);
    B0.Id := E.Id;
    if PMRivalPos(Base, E.Id, q) then
      B0 := Base[q];
    if PMRivalPos(Result, E.Id, p) then
    begin
      Last := Max(E.LastFight, Result[p].LastFight);
      Merge3Fields(@E, @B0, @Result[p], PMRivalFields);
      E.LastFight := Last;
      Result[p] := E;
    end
    else
    begin
      Last := E.LastFight;
      FillChar(R0, SizeOf(R0), 0);
      R0.Id := E.Id;
      Merge3Fields(@E, @B0, @R0, PMRivalFields);
      E.LastFight := Last;
      Insert(E, Result, p);
    end;
  end;
  for i := 0 to High(Base) do
    if not PMRivalPos(Cur, Base[i].Id, q) and PMRivalPos(Result, Base[i].Id, p) then
    begin
      Last := Result[p].LastFight;
      FillChar(E, SizeOf(E), 0);
      E.Id := Base[i].Id;
      Merge3Fields(@E, @Base[i], @Result[p], PMRivalFields);
      E.LastFight := Last;
      Result[p] := E;
    end;
  n := 0;
  for i := 0 to High(Result) do
  begin
    ClampSums(@Result[i], PMRivalFields, 0);
    if not SumsZero(@Result[i], PMRivalFields) then
    begin
      Result[n] := Result[i];
      Inc(n);
    end;
  end;
  SetLength(Result, n);
end;

function Merge3Matchups(const Cur, Base, Remote: TPMMatchupArray): TPMMatchupArray;
var
  i, p, q, n: LongInt;
  E, B0, R0: TPMMatchup;
begin
  Result := Copy(Remote);
  for i := 0 to High(Cur) do
  begin
    E := Cur[i];
    FillChar(B0, SizeOf(B0), 0);
    B0.Mine := E.Mine;
    B0.Theirs := E.Theirs;
    if PMMatchupPos(Base, E.Mine, E.Theirs, q) then
      B0 := Base[q];
    if PMMatchupPos(Result, E.Mine, E.Theirs, p) then
    begin
      Merge3Fields(@E, @B0, @Result[p], PMMatchupFields);
      Result[p] := E;
    end
    else
    begin
      FillChar(R0, SizeOf(R0), 0);
      R0.Mine := E.Mine;
      R0.Theirs := E.Theirs;
      Merge3Fields(@E, @B0, @R0, PMMatchupFields);
      Insert(E, Result, p);
    end;
  end;
  for i := 0 to High(Base) do
    if not PMMatchupPos(Cur, Base[i].Mine, Base[i].Theirs, q) and
       PMMatchupPos(Result, Base[i].Mine, Base[i].Theirs, p) then
    begin
      FillChar(E, SizeOf(E), 0);
      E.Mine := Base[i].Mine;
      E.Theirs := Base[i].Theirs;
      Merge3Fields(@E, @Base[i], @Result[p], PMMatchupFields);
      Result[p] := E;
    end;
  n := 0;
  for i := 0 to High(Result) do
  begin
    ClampSums(@Result[i], PMMatchupFields, 0);
    if not SumsZero(@Result[i], PMMatchupFields) then
    begin
      Result[n] := Result[i];
      Inc(n);
    end;
  end;
  SetLength(Result, n);
end;

{ the heat cells three ways, of a map or of a player on it; all the lists are in the order of the cells }
function Merge3HeatCells(const Cur, Base, Remote: THeatCellArray): THeatCellArray;
var
  i, p, q, n, BK, BD: LongInt;
  E: THeatCell;
begin
  Result := Copy(Remote);
  for i := 0 to High(Cur) do
  begin
    BK := 0;
    BD := 0;
    if HeatCellPos(Base, Cur[i].Cell, q) then
    begin
      BK := Base[q].Kills;
      BD := Base[q].Deaths;
    end;
    if HeatCellPos(Result, Cur[i].Cell, p) then
    begin
      Inc(Result[p].Kills, Cur[i].Kills - BK);
      Inc(Result[p].Deaths, Cur[i].Deaths - BD);
    end
    else
    begin
      E.Cell := Cur[i].Cell;
      E.Kills := Cur[i].Kills - BK;
      E.Deaths := Cur[i].Deaths - BD;
      Insert(E, Result, p);
    end;
  end;
  for i := 0 to High(Base) do
    if not HeatCellPos(Cur, Base[i].Cell, q) and HeatCellPos(Result, Base[i].Cell, p) then
    begin
      Dec(Result[p].Kills, Base[i].Kills);
      Dec(Result[p].Deaths, Base[i].Deaths);
    end;
  n := 0;
  for i := 0 to High(Result) do
  begin
    if Result[i].Kills < 0 then
      Result[i].Kills := 0;
    if Result[i].Deaths < 0 then
      Result[i].Deaths := 0;
    if (Result[i].Kills > 0) or (Result[i].Deaths > 0) then
    begin
      Result[n] := Result[i];
      Inc(n);
    end;
  end;
  SetLength(Result, n);
end;

procedure Merge3PlayerMap(var Cur: TPlayerMapStats; const Base, Remote: TPlayerMapStats);
var
  Saved: TPlayerMapStats;
begin
  Saved := Cur;
  Merge3Fields(@Cur, @Base, @Remote, PlayerMapFields);
  ClampSums(@Cur, PlayerMapFields, PM_POINTS_ID);
  Cur.AccountId := Saved.AccountId;
  Cur.MapName := Saved.MapName;
  { the dates: the first one and the last one of both sides }
  if (Remote.FirstPlayed > 0) and ((Saved.FirstPlayed <= 0) or (Remote.FirstPlayed < Saved.FirstPlayed)) then
    Cur.FirstPlayed := Remote.FirstPlayed
  else
    Cur.FirstPlayed := Saved.FirstPlayed;
  Cur.LastPlayed := Max(Saved.LastPlayed, Remote.LastPlayed);
  Cur.Weapons := Merge3Weapons(Saved.Weapons, Base.Weapons, Remote.Weapons);
  Cur.Rivals := Merge3Rivals(Saved.Rivals, Base.Rivals, Remote.Rivals);
  Cur.Matchups := Merge3Matchups(Saved.Matchups, Base.Matchups, Remote.Matchups);
  Cur.Heat := Merge3HeatCells(Saved.Heat, Base.Heat, Remote.Heat);
end;
