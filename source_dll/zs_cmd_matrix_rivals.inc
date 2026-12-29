{ zs_commands: [Matrix] - the rivals, and weapon against weapon }

{ ---------------- the rivals ---------------- }

{ the rivals of an account over all its maps, a rival met on several maps once }
function AccountRivals(E: TZSEngine; AccountId: LongInt): TPMRivalArray;
var
  L: TPMRefArray;
  All: TPMRivalArray;
  Keys: array of Int64;
  Order: TIntArray;
  k, j, n: LongInt;
  Rv: TPMRival;
begin
  Result := nil;
  L := E.DB.PM.OfAccount(AccountId);
  n := 0;
  for k := 0 to High(L) do
    Inc(n, Length(L[k]^.Rivals));
  All := nil;
  SetLength(All, n);
  n := 0;
  for k := 0 to High(L) do
    for j := 0 to High(L[k]^.Rivals) do
    begin
      All[n] := L[k]^.Rivals[j];
      Inc(n);
    end;
  { by the rival: one pass adds up the maps of each }
  Keys := nil;
  SetLength(Keys, n);
  Order := nil;
  SetLength(Order, n);
  for k := 0 to n - 1 do
  begin
    Keys[k] := All[k].Id;
    Order[k] := k;
  end;
  SortByKeys(Keys, Order);
  SetLength(Result, n);
  j := 0;
  for k := 0 to n - 1 do
  begin
    Rv := All[Order[k]];
    if (j > 0) and (Result[j - 1].Id = Rv.Id) then
    begin
      Inc(Result[j - 1].Kills, Rv.Kills);
      Inc(Result[j - 1].Deaths, Rv.Deaths);
      Result[j - 1].DamageDealt := Result[j - 1].DamageDealt + Rv.DamageDealt;
      Result[j - 1].DamageTaken := Result[j - 1].DamageTaken + Rv.DamageTaken;
      Result[j - 1].LastFight := Max(Result[j - 1].LastFight, Rv.LastFight);
      Inc(Result[j - 1].PointsWon, Rv.PointsWon);
      Inc(Result[j - 1].PointsLost, Rv.PointsLost);
    end
    else
    begin
      Result[j] := Rv;
      Inc(j);
    end;
  end;
  SetLength(Result, j);
end;

{ the sort keys of a rival (also a map line of !versus in the shape of one) for a flag of MXF_RIVALS:
  its value, then a second one and the last fight or the damage; the K/D of fewer fights than Need comes last }
procedure RivalSortKeys(Row: LongInt; const X: TPMRival; Sort: LongInt; Asc: Boolean; Need: Double);
var
  Fights: Double;
begin
  Fights := Int64(X.Kills) + X.Deaths;
  case Sort of
    RVS_KILLS: SetSortKeys(Row, X.Kills, X.LastFight, X.DamageDealt, Asc);
    RVS_DEATHS: SetSortKeys(Row, X.Deaths, X.LastFight, X.DamageTaken, Asc);
    RVS_KD:
      if Fights < Need then
        FewSortKeys(Row, Fights, Asc)
      else
        SetSortKeys(Row, X.Kills / Max(1, X.Deaths), Fights, X.LastFight, Asc);
    RVS_DELTA: SetSortKeys(Row, Int64(X.PointsWon) - X.PointsLost, X.PointsWon, X.LastFight, Asc);
    RVS_WON: SetSortKeys(Row, X.PointsWon, X.Kills, X.LastFight, Asc);
    RVS_LOST: SetSortKeys(Row, X.PointsLost, X.Deaths, X.LastFight, Asc);
    RVS_DMG: SetSortKeys(Row, X.DamageDealt, X.Kills, X.LastFight, Asc);
    RVS_DMGIN: SetSortKeys(Row, X.DamageTaken, X.Deaths, X.LastFight, Asc);
    RVS_LAST: SetSortKeys(Row, X.LastFight, Fights, X.DamageDealt + X.DamageTaken, Asc);
    else SetSortKeys(Row, Fights, X.LastFight, X.DamageDealt + X.DamageTaken, Asc);
  end;
end;

{ the rivals of an account - over all its maps (MapName '') or on one map - in an order of the rival
  lists (MXF_RIVALS); the points won from each and lost to each with their difference }
procedure ListRivals(E: TZSEngine; Slot, Idx: LongInt; const MapName: AnsiString; Sort: LongInt; Asc: Boolean;
  Page: LongInt);
var
  Rv, Keep: TPMRivalArray;
  R: PPlayerMapStats;
  Rows: TIntArray;
  Id, MeId, n, k, PerPage, Pages, First, Last: LongInt;
  Name, Title, Who: AnsiString;
  X: TPMRival;
begin
  Id := E.DB.Profiles[Idx]^.ID;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  if MapName = '' then
    Rv := AccountRivals(E, Id)
  else
  begin
    R := E.DB.PM.Find(Id, MapName);
    if R = nil then
    begin
      NoMatrixData(E, Slot, Format('No per-map data yet for %s on %s.', [Name, Copy(MapName, 1, 40)]));
      Exit;
    end;
    Rv := R^.Rivals;
  end;
  { an account is no rival of its own (two accounts merged into one) }
  Keep := nil;
  SetLength(Keep, Length(Rv));
  n := 0;
  for k := 0 to High(Rv) do
    if Rv[k].Id <> Id then
    begin
      Keep[n] := Rv[k];
      Inc(n);
    end;
  if n = 0 then
  begin
    if MapName = '' then
      NoMatrixData(E, Slot, Format('No rivals of %s recorded yet.', [Name]))
    else
      NoMatrixData(E, Slot, Format('No rivals of %s on %s recorded yet.', [Name, Copy(MapName, 1, 40)]));
    Exit;
  end;
  MatrixOldNote(E, Slot);
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
    RivalSortKeys(k, Keep[k], Sort, Asc, SampleNeed(E, SAMPLE_EVENTS));
  Rows := OrderedRows(n);
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Last := Min(n, First + PerPage) - 1;
  MeId := ViewerId(E, Slot);
  if MapName = '' then
    Title := Format('Rivals of %s, all maps', [Copy(Name, 1, 16)])
  else
    Title := Format('Rivals of %s on %s', [Copy(Name, 1, 16), Copy(MapName, 1, 20)]);
  Header(E, Slot, Format('%s, by %s [Page %d/%d] (%d)', [Title, MxSortText(MXF_RIVALS, Sort, Asc), Page, Pages, n]), LINE_W);
  Row(E, Slot, ['#', 'Rival', 'Kills', 'Deaths', 'K/D', 'Pts Won', 'Pts Lost', 'Pts Delta', 'Dmg Out', 'Dmg In',
    'Last Fight'], PM_RIVAL_COLS, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for k := First to Last do
  begin
    X := Keep[Rows[k]];
    { a rival this server has no account of any more is his number }
    Who := E.ClimbAccountName(X.Id);
    if not E.DB.Valid(E.DB.IndexOfId(X.Id)) then
      Who := Who + ' (gone)';
    Row(E, Slot, [IntToStr(k + 1), Copy(Who, 1, PM_RIVAL_COLS[1] - 1), Num(X.Kills), Num(X.Deaths), KD(X.Kills, X.Deaths),
      Num(X.PointsWon), Num(X.PointsLost), Signed(Int64(X.PointsWon) - X.PointsLost), Dmg(X.DamageDealt),
      Dmg(X.DamageTaken), DateText(X.LastFight, 'dd.mm.yy hh:nn')], PM_RIVAL_COLS,
      RowColor(k + 1, (MeId > 0) and (X.Id = MeId)));
  end;
  Out(E, Slot, Format('Kills, Pts Won, Dmg Out: by %s   Deaths, Pts Lost, Dmg In: by him', [Copy(Name, 1, 16)]), CLR_HINT);
  if Sort = RVS_KD then
    FewNote(E, Slot, SAMPLE_EVENTS, 'fights (kills and deaths)');
  PageHint(E, Slot, Page, Pages, 'rivals');
  if MapName = '' then
    MatrixKept(E, Slot)
  else if (E.DB.PM.MaxRivals > 0) and (n >= E.DB.PM.MaxRivals) then
    Out(E, Slot, Format('Only the %d rivals fought the most are kept on a map ([Matrix] MaxRivals).', [E.DB.PM.MaxRivals]),
      CLR_HINT);
  Remember(E, Slot, QK_RIVALS, IntToStr(Id) + '|' + IntToStr(MxCode(Sort, Asc)) + '|' + MapName, Page, Pages);
end;

{ the sort keys of a pair of players of a map for a flag of MXF_PAIRS }
procedure PairSortKeys(Row: LongInt; const P: TPMPair; Sort: LongInt; Asc: Boolean);
var
  Fights, Damage: Double;
begin
  Fights := Int64(P.AKills) + P.BKills;
  Damage := P.ADamage + P.BDamage;
  case Sort of
    PRS_DMG: SetSortKeys(Row, Damage, Fights, P.LastFight, Asc);
    PRS_POINTS: SetSortKeys(Row, Int64(P.AWon) + P.BWon, Fights, P.LastFight, Asc);
    PRS_DELTA: SetSortKeys(Row, Abs(Int64(P.AWon) - P.ALost), Int64(P.AWon) + P.BWon, P.LastFight, Asc);
    PRS_LAST: SetSortKeys(Row, P.LastFight, Fights, Damage, Asc);
    else SetSortKeys(Row, Fights, P.LastFight, Damage, Asc);
  end;
end;

{ the pairs of players of a map (!maprivals) in an order of MXF_PAIRS }
procedure ListMapRivals(E: TZSEngine; Slot: LongInt; const MapName: AnsiString; Sort: LongInt; Asc: Boolean; Page: LongInt);
var
  Pairs: TPMPairArray;
  Rows: TIntArray;
  n, k, PerPage, Pages, First, Last, MeId: LongInt;
  P: TPMPair;
begin
  Pairs := E.DB.PM.MapPairs(MapName);
  n := Length(Pairs);
  if n = 0 then
  begin
    NoMatrixData(E, Slot, Format('No rivalries recorded on %s yet.', [Copy(MapName, 1, 40)]));
    Exit;
  end;
  MatrixOldNote(E, Slot);
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
    PairSortKeys(k, Pairs[k], Sort, Asc);
  Rows := OrderedRows(n);
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Last := Min(n, First + PerPage) - 1;
  MeId := ViewerId(E, Slot);
  Header(E, Slot, Format('Rivalries on %s, by %s [Page %d/%d] (%d pairs)', [Copy(MapName, 1, 32),
    MxSortText(MXF_PAIRS, Sort, Asc), Page, Pages, n]), LINE_W);
  Row(E, Slot, ['#', 'Players', 'Kills', 'Points', 'Pts Delta', 'Damage', 'Last Fight'], PM_PAIR_COLS, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for k := First to Last do
  begin
    P := Pairs[Rows[k]];
    Row(E, Slot, [IntToStr(k + 1), Copy(E.ClimbAccountName(P.A), 1, 14) + ' vs ' + Copy(E.ClimbAccountName(P.B), 1, 14),
      Num(P.AKills) + ' - ' + Num(P.BKills), Num(P.AWon) + ' - ' + Num(P.ALost), Signed(Int64(P.AWon) - P.ALost),
      Dmg(P.ADamage) + ' - ' + Dmg(P.BDamage), DateText(P.LastFight, 'dd.mm.yy')], PM_PAIR_COLS,
      RowColor(k + 1, (MeId > 0) and ((P.A = MeId) or (P.B = MeId))));
  end;
  Out(E, Slot, 'Kills, Damage: the first player''s - the second''s   Points, Pts Delta: won - lost by the first', CLR_HINT);
  Out(E, Slot, 'One player''s own: !mapplayerrivals   other orders: !maprivals help', CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'pairs');
  Remember(E, Slot, QK_MAPRIVALS, IntToStr(MxCode(Sort, Asc)) + '|' + MapName, Page, Pages);
end;

{ a map of !versus: the entry of one side (Swap: the entry B keeps of A); both sides count the same
  kills and damage, so of a map the larger of each count holds - one side may have lost its entry to
  MaxRivals -, and each side keeps the points it won and lost itself }
procedure VersusAdd(var V: TVersusMapArray; var n: LongInt; Index: TStringList; const MapName: AnsiString;
  const Rv: TPMRival; Swap: Boolean);
var
  k, AK, BK: LongInt;
  AD, BD: Double;
begin
  if Swap then
  begin
    AK := Rv.Deaths;
    BK := Rv.Kills;
    AD := Rv.DamageTaken;
    BD := Rv.DamageDealt;
  end
  else
  begin
    AK := Rv.Kills;
    BK := Rv.Deaths;
    AD := Rv.DamageDealt;
    BD := Rv.DamageTaken;
  end;
  { the map by a sorted index (case-insensitive, as SameText): a scan of the list for every entry would
    take 0.17 s for 4000 maps on the engine's thread }
  if Index.Find(MapName, k) then
    k := PtrInt(Index.Objects[k])
  else
  begin
    k := n;
    Index.AddObject(MapName, TObject(PtrInt(n)));
    if n >= Length(V) then
      SetLength(V, n * 2 + 8);
    V[n].MapName := MapName;
    V[n].AKills := 0;
    V[n].BKills := 0;
    V[n].ADamage := 0;
    V[n].BDamage := 0;
    V[n].LastFight := 0;
    V[n].AWon := 0;
    V[n].ALost := 0;
    V[n].BWon := 0;
    V[n].BLost := 0;
    V[n].HasA := False;
    V[n].HasB := False;
    Inc(n);
  end;
  V[k].AKills := Max(V[k].AKills, AK);
  V[k].BKills := Max(V[k].BKills, BK);
  V[k].ADamage := Max(V[k].ADamage, AD);
  V[k].BDamage := Max(V[k].BDamage, BD);
  V[k].LastFight := Max(V[k].LastFight, Rv.LastFight);
  if Swap then
  begin
    V[k].BWon := Max(V[k].BWon, Rv.PointsWon);
    V[k].BLost := Max(V[k].BLost, Rv.PointsLost);
    V[k].HasB := True;
  end
  else
  begin
    V[k].AWon := Max(V[k].AWon, Rv.PointsWon);
    V[k].ALost := Max(V[k].ALost, Rv.PointsLost);
    V[k].HasA := True;
  end;
end;

{ a map of !versus in the shape of the first player's entry of the second: his own points, or the
  second one's turned round when he has no entry there }
function VersusAsRival(const X: TVersusMap): TPMRival;
begin
  Result := Default(TPMRival);
  Result.Kills := X.AKills;
  Result.Deaths := X.BKills;
  Result.DamageDealt := X.ADamage;
  Result.DamageTaken := X.BDamage;
  Result.LastFight := X.LastFight;
  if X.HasA then
  begin
    Result.PointsWon := X.AWon;
    Result.PointsLost := X.ALost;
  end
  else
  begin
    Result.PointsWon := X.BLost;
    Result.PointsLost := X.BWon;
  end;
end;

{ !versus: two accounts head to head - all their maps together, then a line per map in an order of
  MXF_RIVALS; the points are the first player's }
procedure ListVersus(E: TZSEngine; Slot, IdA, IdB, Sort: LongInt; Asc: Boolean; Page: LongInt);
var
  V: TVersusMapArray;
  L: TPMRefArray;
  Rows: TIntArray;
  n, k, p, IA, IB, PerPage, Pages, First, Last, Color: LongInt;
  NA, NB, Lead, MapNow: AnsiString;
  TAK, TBK, TWon, TLost: Int64;
  TAD, TBD, TLast: Double;
  X: TVersusMap;
  Y: TPMRival;
  Index: TStringList;
begin
  IA := E.DB.IndexOfId(IdA);
  IB := E.DB.IndexOfId(IdB);
  if not E.DB.Valid(IA) or not E.DB.Valid(IB) then
  begin
    NotFound(E, Slot);
    Exit;
  end;
  NA := E.DB.Profiles[IA]^.ActiveName;
  NB := E.DB.Profiles[IB]^.ActiveName;
  V := nil;
  n := 0;
  Index := TStringList.Create;
  try
    Index.CaseSensitive := False;
    Index.Sorted := True;
    L := E.DB.PM.OfAccount(IdA);
    for k := 0 to High(L) do
      if PMRivalPos(L[k]^.Rivals, IdB, p) then
        VersusAdd(V, n, Index, L[k]^.MapName, L[k]^.Rivals[p], False);
    L := E.DB.PM.OfAccount(IdB);
    for k := 0 to High(L) do
      if PMRivalPos(L[k]^.Rivals, IdA, p) then
        VersusAdd(V, n, Index, L[k]^.MapName, L[k]^.Rivals[p], True);
  finally
    Index.Free;
  end;
  if n = 0 then
  begin
    NoMatrixData(E, Slot, Format('%s and %s have not fought each other yet.', [NA, NB]));
    Exit;
  end;
  MatrixOldNote(E, Slot);
  TAK := 0;
  TBK := 0;
  TAD := 0;
  TBD := 0;
  TLast := 0;
  TWon := 0;
  TLost := 0;
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
  begin
    Y := VersusAsRival(V[k]);
    Inc(TAK, V[k].AKills);
    Inc(TBK, V[k].BKills);
    TAD := TAD + V[k].ADamage;
    TBD := TBD + V[k].BDamage;
    TLast := Max(TLast, V[k].LastFight);
    Inc(TWon, Y.PointsWon);
    Inc(TLost, Y.PointsLost);
    RivalSortKeys(k, Y, Sort, Asc, SampleNeed(E, SAMPLE_EVENTS));
  end;
  Rows := OrderedRows(n);
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Last := Min(n, First + PerPage) - 1;
  Header(E, Slot, Format('[ %s vs %s - head to head ]', [Copy(NA, 1, 24), Copy(NB, 1, 24)]), LINE_W);
  Row(E, Slot, [Format('%s: %s kills', [Copy(NA, 1, 20), Num(TAK)]), Format('%s: %s kills', [Copy(NB, 1, 20), Num(TBK)]),
    'K/D: ' + KD(TAK, TBK)], COLS3, CLR_RANK_LINE);
  Row(E, Slot, [Format('Dmg by %s: %s', [Copy(NA, 1, 16), Dmg(TAD)]), Format('Dmg by %s: %s', [Copy(NB, 1, 16), Dmg(TBD)]),
    'Maps: ' + IntToStr(n)], COLS3, WHITE);
  { the points the first player won from the second and lost to him }
  Row(E, Slot, [Format('Pts won by %s: %s', [Copy(NA, 1, 16), Num(TWon)]),
    Format('Pts lost by %s: %s', [Copy(NA, 1, 14), Num(TLost)]), 'Pts Delta: ' + Signed(TWon - TLost)], COLS3, WHITE);
  if TAK > TBK then
    Lead := Format('Ahead: %s by %s', [Copy(NA, 1, 16), Num(TAK - TBK)])
  else if TBK > TAK then
    Lead := Format('Ahead: %s by %s', [Copy(NB, 1, 16), Num(TBK - TAK)])
  else
    Lead := 'Even';
  Row(E, Slot, ['Last Fight: ' + DateText(TLast, 'dd.mm.yy hh:nn'), Lead], COLS3, WHITE);
  Section(E, Slot, Format('Per map by %s - the numbers of %s first', [MxSortText(MXF_RIVALS, Sort, Asc),
    Copy(NA, 1, 24)]), LINE_W);
  Row(E, Slot, ['#', 'Map', 'Kills', 'Deaths', 'K/D', 'Pts Won', 'Pts Lost', 'Pts Delta', 'Dmg Out', 'Dmg In',
    'Last Fight'], PM_RIVAL_COLS, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  MapNow := MatrixMapNow(E);
  for k := First to Last do
  begin
    X := V[Rows[k]];
    Y := VersusAsRival(X);
    if SameText(X.MapName, MapNow) then
      Color := CLR_YOU
    else
      Color := CLR_OTHER_ROW;
    Row(E, Slot, [IntToStr(k + 1), Copy(X.MapName, 1, PM_RIVAL_COLS[1] - 1), Num(X.AKills), Num(X.BKills),
      KD(X.AKills, X.BKills), Num(Y.PointsWon), Num(Y.PointsLost), Signed(Int64(Y.PointsWon) - Y.PointsLost), Dmg(X.ADamage),
      Dmg(X.BDamage), DateText(X.LastFight, 'dd.mm.yy hh:nn')], PM_RIVAL_COLS, Color);
  end;
  Footer(E, Slot, LINE_W);
  Out(E, Slot, Format('Kills, Pts Won, Dmg Out: by %s   Deaths, Pts Lost, Dmg In: by %s', [Copy(NA, 1, 16),
    Copy(NB, 1, 16)]), CLR_HINT);
  if Sort = RVS_KD then
    FewNote(E, Slot, SAMPLE_EVENTS, 'fights (kills and deaths)');
  PageHint(E, Slot, Page, Pages, 'maps');
  MatrixKept(E, Slot);
  Remember(E, Slot, QK_VERSUS, IntToStr(IdA) + '|' + IntToStr(IdB) + '|' + IntToStr(MxCode(Sort, Asc)), Page, Pages);
end;

{ ---------------- weapon against weapon ---------------- }

{ the duels an account won and lost by its weapon and the other's - over all its maps (MapName '') or
  on one map; False when there are none }
function AccountDuels(E: TZSEngine; AccountId: LongInt; const MapName: AnsiString; out Won, Lost: TDuelGrid): Boolean;
var
  L: TPMRefArray;
  R: PPlayerMapStats;
  k, j: LongInt;
  X: TPMMatchup;
begin
  Won := Default(TDuelGrid);
  Lost := Default(TDuelGrid);
  L := nil;
  if MapName = '' then
    L := E.DB.PM.OfAccount(AccountId)
  else
  begin
    R := E.DB.PM.Find(AccountId, MapName);
    if R <> nil then
    begin
      SetLength(L, 1);
      L[0] := R;
    end;
  end;
  Result := False;
  for k := 0 to High(L) do
    for j := 0 to High(L[k]^.Matchups) do
    begin
      X := L[k]^.Matchups[j];
      if (X.Mine < 0) or (X.Mine >= WSLOT_COUNT) or (X.Theirs < 0) or (X.Theirs >= WSLOT_COUNT) then
        Continue;
      Inc(Won[X.Mine, X.Theirs], X.Wins);
      Inc(Lost[X.Mine, X.Theirs], X.Losses);
      if X.Wins + X.Losses > 0 then
        Result := True;
    end;
end;

{ the weapon matchups of an account (over all its maps, or on one map) in the style of !matchup: S < 0
  every pair of his weapon and the other's; else his weapon S against every weapon it met (also the
  same one); in an order of MXF_DUELS (the most duels first by default) }
procedure ListPlayerDuels(E: TZSEngine; Slot, Idx: LongInt; const MapName: AnsiString; S, Sort: LongInt; Asc: Boolean;
  Page: LongInt);
var
  Won, Lost: TDuelGrid;
  A, B, Rows: TIntArray;
  Id, n, k, i, j, W, L, Total, Color, PerPage, Pages, First, Last: LongInt;
  Name, Where, Edge, By: AnsiString;
begin
  Id := E.DB.Profiles[Idx]^.ID;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  if MapName = '' then
    Where := ', all maps'
  else
    Where := ' on ' + Copy(MapName, 1, 20);
  if not AccountDuels(E, Id, MapName, Won, Lost) then
  begin
    if MapName = '' then
      NoMatrixData(E, Slot, Format('No weapon duels of %s recorded yet.', [Name]))
    else
      NoMatrixData(E, Slot, Format('No weapon duels of %s on %s recorded yet.', [Name, Copy(MapName, 1, 40)]));
    Exit;
  end;
  MatrixOldNote(E, Slot);
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  A := nil;
  B := nil;
  SetLength(A, WSLOT_COUNT * WSLOT_COUNT);
  SetLength(B, WSLOT_COUNT * WSLOT_COUNT);
  n := 0;
  for i := 0 to WSLOT_COUNT - 1 do
    if (S < 0) or (i = S) then
      for j := 0 to WSLOT_COUNT - 1 do
        if Won[i, j] + Lost[i, j] > 0 then
        begin
          A[n] := i;
          B[n] := j;
          Inc(n);
        end;
  if n = 0 then
  begin
    if MapName = '' then
      Out(E, Slot, Format('No duels of %s with the %s recorded yet.', [Name, SlotName(S)]), CLR_HINT)
    else
      Out(E, Slot, Format('No duels of %s with the %s on %s recorded yet.', [Name, SlotName(S), Copy(MapName, 1, 40)]),
        CLR_HINT);
    Exit;
  end;
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
    DuelSortKeys(k, Won[A[k], B[k]], Lost[A[k], B[k]], Sort, Asc, Won[A[k], B[k]], SampleNeed(E, SAMPLE_DUELS));
  Rows := OrderedRows(n);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Last := Min(n, First + PerPage) - 1;
  By := MxSortText(MXF_DUELS, Sort, Asc);
  if S < 0 then
  begin
    Header(E, Slot, Format('Weapon Matchups of %s%s, by %s [Page %d/%d] (%d)', [Copy(Name, 1, 16), Where, By, Page, Pages, n]),
      LINE_W);
    Row(E, Slot, ['#', 'Own Weapon vs Theirs', 'Duels', 'Won', 'Lost', 'Edge'], DUEL_COLS, CLR_SUBHEADER);
  end
  else
  begin
    Header(E, Slot, Format('Matchups of %s: %s%s, by %s [Page %d/%d]', [Copy(Name, 1, 14), SlotName(S),
      Copy(Where, 1, 20), By, Page, Pages]), LINE_W);
    Row(E, Slot, ['Opponent Weapon', 'Kills', 'Deaths', 'Win Rate', '95% Range', 'Ratio', 'Matchup Edge'], WEAPON_DUEL_COLS,
      CLR_SUBHEADER);
  end;
  Rule(E, Slot, LINE_W);
  for k := First to Last do
  begin
    i := A[Rows[k]];
    j := B[Rows[k]];
    W := Won[i, j];
    L := Lost[i, j];
    Total := W + L;
    Edge := MatchupEdge(W, Total, Color);
    if S < 0 then
      Row(E, Slot, [IntToStr(k + 1), SlotShortName(i) + ' vs ' + SlotShortName(j), Num(Total),
        Format('%s (%s)', [Num(W), Pct(W, Total)]), Format('%s (%s)', [Num(L), Pct(L, Total)]), Edge], DUEL_COLS, Color)
    else
      Row(E, Slot, [SlotName(j), Num(W), Num(L), Pct(W, Total), WilsonRangeText(W, Total), FloatStr(W / Max(1, L), 2), Edge],
        WEAPON_DUEL_COLS, Color);
  end;
  Out(E, Slot, Format('Won: %s killed a player who held the other weapon; Lost: such a player killed %s.',
    [Copy(Name, 1, 16), Copy(Name, 1, 16)]), CLR_HINT);
  if S < 0 then
    Out(E, Slot, 'Edge: only when 50% is outside the 95% range of the win rate.  One weapon: ' +
      '!playermatchup <w> [p]', CLR_HINT)
  else
    Out(E, Slot, 'Range: the real win rate is in it with 95% certainty. An edge only when 50% is outside the range.',
      CLR_HINT);
  if Sort = DUEL_BY_RATE then
    FewNote(E, Slot, SAMPLE_DUELS, 'duels');
  PageHint(E, Slot, Page, Pages, 'matchups');
  if MapName = '' then
    MatrixKept(E, Slot);
  Remember(E, Slot, QK_PMATCHUP, IntToStr(Id) + '|' + IntToStr(S) + '|' + IntToStr(MxCode(Sort, Asc)) + '|' + MapName, Page,
    Pages);
end;

{ the weapon matchups of a map (all-time) in the style of !matchup: S < 0 every pair, else one weapon;
  in an order of MXF_DUELS }
procedure ShowMapMatchups(E: TZSEngine; Slot: LongInt; const MapName: AnsiString; S, Sort: LongInt; Asc: Boolean;
  Page: LongInt);
var
  MI, k: LongInt;
  M: PMapProfile;
  Tmp: TMapProfile;
  MU: TMatchupTable;
  C: TMatchupCell;
begin
  MI := E.DB.FindMap(MapName, False);
  if MI < 0 then
  begin
    Out(E, Slot, 'Map not found: ' + MapName, CLR_BAD);
    Exit;
  end;
  if (S < -1) or (S >= WSLOT_COUNT) then
    S := -1;
  { SharedMaps: the other servers' duels of the map added }
  Tmp := Default(TMapProfile);
  M := SharedMapView(E, MI, Tmp);
  if Length(M^.Matchups) = 0 then
  begin
    if not E.Cfg.MatrixEnabled then
      Out(E, Slot, 'The weapon matchups of the maps are not recorded on this server ([Matrix] Enabled = 0).', CLR_WARN)
    else
      Out(E, Slot, 'No weapon duels recorded on ' + Copy(M^.MapName, 1, 40) + ' yet.', CLR_OTHER_ROW);
    Exit;
  end;
  MatrixOldNote(E, Slot);
  MU := Default(TMatchupTable);
  for k := 0 to High(M^.Matchups) do
  begin
    C := M^.Matchups[k];
    if (C.Killer >= 0) and (C.Killer < WSLOT_COUNT) and (C.Victim >= 0) and (C.Victim < WSLOT_COUNT) then
      Inc(MU[C.Killer, C.Victim], C.Kills);
  end;
  MatchupList(E, Slot, @MU, S, ' on ' + Copy(M^.MapName, 1, 24), '!mapmatchup <map> <weapon> shows one weapon; ' +
    '!mapmatchup help lists the orders.', Page, QK_MAPMATCHUP, IntToStr(S) + '|' + IntToStr(MxCode(Sort, Asc)) + '|' +
    M^.MapName, Sort, Asc, ', by ' + MxSortText(MXF_DUELS, Sort, Asc));
end;
