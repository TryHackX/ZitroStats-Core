{ zs_commands: [Matrix] - the maps of a player, the weapons of a map, where a player kills and dies }

{ ---------------- where a player kills and dies ---------------- }

{ !playerheatmap [map] [p]: !heatmap of one player - his kills and deaths on the map, in the frame of
  the map's own picture so both show the map the same way }
procedure CmdPlayerHeatmap(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  MapName, Name: AnsiString;
  Idx, MI, k, KillSpots, DeathSpots: LongInt;
  Kills, Deaths: Int64;
  R: PPlayerMapStats;
  M: PMapProfile;
begin
  if not MatrixRecord(E, Slot, Rest, '!playerheatmap', ByRank, MapName, Idx, R) then
    Exit;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  if Length(R^.Heat) = 0 then
  begin
    if not E.Cfg.MatrixPlayerHeatmap then
      Out(E, Slot, 'Where each player kills and dies is not recorded on this server ([Matrix] PlayerHeatmap = 0).',
        CLR_WARN)
    else
      Out(E, Slot, Format('No kills or deaths of %s on %s yet.', [Name, Copy(MapName, 1, 40)]), CLR_WARN);
    Exit;
  end;
  if E.Cfg.MatrixEnabled and not E.Cfg.MatrixPlayerHeatmap then
    Out(E, Slot, 'Not recorded any more ([Matrix] PlayerHeatmap = 0): this was recorded before.', CLR_WARN);
  MI := E.DB.FindMap(MapName, False);
  M := nil;
  if MI >= 0 then
    M := @E.DB.Maps[MI];
  Kills := 0;
  Deaths := 0;
  KillSpots := 0;
  DeathSpots := 0;
  for k := 0 to High(R^.Heat) do
  begin
    Inc(Kills, R^.Heat[k].Kills);
    Inc(Deaths, R^.Heat[k].Deaths);
    if R^.Heat[k].Kills > 0 then
      Inc(KillSpots);
    if R^.Heat[k].Deaths > 0 then
      Inc(DeathSpots);
  end;
  Header(E, Slot, Format('[ Where %s kills and dies: %s ]', [Copy(Name, 1, 24), Copy(MapName, 1, 32)]), LINE_W);
  HeatPicture(E, Slot, R^.Heat, M, Format('Kills: %s at %d spots   Deaths: %s at %d spots', [Num(Kills), KillSpots,
    Num(Deaths), DeathSpots]));
  Footer(E, Slot, LINE_W);
  Out(E, Slot, 'Every player on this map: !heatmap <map>', CLR_HINT);
end;

{ ---------------- the maps of a player ---------------- }

{ the sort keys of a map of a player for a flag of MXF_MAPS }
procedure PlayerMapSortKeys(Row: LongInt; const R: TPlayerMapStats; Sort: LongInt; Asc: Boolean);
begin
  case Sort of
    MPS_KILLS: SetSortKeys(Row, R.Kills, R.TimePlayed, R.LastPlayed, Asc);
    MPS_DEATHS: SetSortKeys(Row, R.Deaths, R.TimePlayed, R.LastPlayed, Asc);
    MPS_KD: SetSortKeys(Row, R.Kills / Max(1, R.Deaths), R.Kills, R.TimePlayed, Asc);
    MPS_POINTS: SetSortKeys(Row, R.Points, R.TimePlayed, R.LastPlayed, Asc);
    MPS_WINS: SetSortKeys(Row, R.Wins, -1.0 * R.Losses, R.TimePlayed, Asc);
    MPS_LAST: SetSortKeys(Row, R.LastPlayed, R.TimePlayed, R.Kills, Asc);
    else SetSortKeys(Row, R.TimePlayed, R.LastPlayed, R.Kills, Asc);
  end;
end;

{ !playermaps [flag] [pg] [p]: every map of a player, in an order of MXF_MAPS (the one played longest
  first by default) }
procedure ListPlayerMaps(E: TZSEngine; Slot, Idx, Sort: LongInt; Asc: Boolean; Page: LongInt);
var
  L: TPMRefArray;
  Rows: TIntArray;
  R: PPlayerMapStats;
  Id, n, k, PerPage, Pages, First, Last, Color: LongInt;
  Name, MapNow, Suffix: AnsiString;
  TTime, TK, TD, TW, TL, TP: Int64;
begin
  Id := E.DB.Profiles[Idx]^.ID;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  L := E.DB.PM.OfAccount(Id);
  n := Length(L);
  if n = 0 then
  begin
    NoMatrixData(E, Slot, Format('No per-map data yet for %s.', [Name]));
    Exit;
  end;
  MatrixOldNote(E, Slot);
  TTime := 0;
  TK := 0;
  TD := 0;
  TW := 0;
  TL := 0;
  TP := 0;
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
  begin
    PlayerMapSortKeys(k, L[k]^, Sort, Asc);
    Inc(TTime, L[k]^.TimePlayed);
    Inc(TK, L[k]^.Kills);
    Inc(TD, L[k]^.Deaths);
    Inc(TW, L[k]^.Wins);
    Inc(TL, L[k]^.Losses);
    Inc(TP, L[k]^.Points);
  end;
  Rows := OrderedRows(n);
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Last := Min(n, First + PerPage) - 1;
  MapNow := MatrixMapNow(E);
  Header(E, Slot, Format('Maps of %s, by %s [Page %d/%d] (%s)', [Copy(Name, 1, 24), MxSortText(MXF_MAPS, Sort, Asc), Page,
    Pages, MapCount(n)]), LINE_W);
  Row(E, Slot, ['#', 'Map', 'Time', 'Kills', 'Deaths', 'K/D', 'Won/Lost', 'Points', 'Last Played'], PM_MAPS_COLS,
    CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for k := First to Last do
  begin
    R := L[Rows[k]];
    Color := CLR_OTHER_ROW;
    Suffix := '';
    if SameText(R^.MapName, MapNow) then
    begin
      Color := CLR_YOU;
      Suffix := ' <actual>';
    end;
    Row(E, Slot, [IntToStr(k + 1), Copy(R^.MapName, 1, PM_MAPS_COLS[1] - 1), FormatDurationShort(R^.TimePlayed),
      Num(R^.Kills), Num(R^.Deaths), KD(R^.Kills, R^.Deaths), Num(R^.Wins) + '/' + Num(R^.Losses), Signed(R^.Points),
      DateText(R^.LastPlayed, 'dd.mm.yy') + Suffix], PM_MAPS_COLS, Color);
  end;
  { every map of the player together }
  Rule(E, Slot, LINE_W);
  Row(E, Slot, ['', 'All ' + MapCount(n), FormatDurationShort(TTime), Num(TK), Num(TD), KD(TK, TD),
    Num(TW) + '/' + Num(TL), Signed(TP)], PM_MAPS_COLS, CLR_SUBHEADER);
  PageHint(E, Slot, Page, Pages, 'maps');
  MatrixKept(E, Slot);
  Remember(E, Slot, QK_PLAYERMAPS, IntToStr(Id) + '|' + IntToStr(MxCode(Sort, Asc)), Page, Pages);
end;

{ ---------------- the weapons of a map ---------------- }

{ an entry of a record that shows the weapon in the player's hands, not only deaths by it }
function PMWeaponUsed(const W: TPMWeapon): Boolean;
begin
  Result := (Int64(W.Kills) + W.Shots + W.Hits + W.TimeUsed > 0) or (W.Damage > 0);
end;

{ the weapons of a map: the counters of its record M (with SharedMaps the other servers' added) and
  every player-on-map record of it added up; Records: how many records the map has }
procedure CollectMapWeapons(E: TZSEngine; const M: TMapProfile; out T: TMapWeaponArray; out Records: LongInt);
var
  L: TPMRefArray;
  k, j, S: LongInt;
  W: TPMWeapon;
begin
  for S := 0 to WSLOT_COUNT - 1 do
  begin
    T[S] := Default(TMapWeapon);
    T[S].Slot := S;
    T[S].Kills := M.WeaponKills[S];
    T[S].Picks := M.WeaponPicks[S];
  end;
  L := E.DB.PM.OfMap(M.MapName);
  Records := Length(L);
  for k := 0 to High(L) do
    for j := 0 to High(L[k]^.Weapons) do
    begin
      W := L[k]^.Weapons[j];
      S := W.Slot;
      if (S < 0) or (S >= WSLOT_COUNT) then
        Continue;
      Inc(T[S].RKills, W.Kills);
      Inc(T[S].Deaths, W.Deaths);
      Inc(T[S].Shots, W.Shots);
      Inc(T[S].Hits, W.Hits);
      Inc(T[S].Headshots, W.Headshots);
      Inc(T[S].Time, W.TimeUsed);
      T[S].Damage := T[S].Damage + W.Damage;
      T[S].HitDistSum := T[S].HitDistSum + W.HitDistSum;
      Inc(T[S].HitDistCount, W.HitDistCount);
      if W.LongestHit > T[S].LongestHit then
        T[S].LongestHit := W.LongestHit;
      Inc(T[S].HitAirTicks, W.HitAirTicks);
      Inc(T[S].HitAirCount, W.HitAirCount);
      Inc(T[S].KillAirTicks, W.KillAirTicks);
      Inc(T[S].KillAirCount, W.KillAirCount);
      if PMWeaponUsed(W) then
        Inc(T[S].Players);
    end;
end;

{ a weapon has something counted on the map }
function MapWeaponShown(const T: TMapWeapon): Boolean;
begin
  Result := (T.Kills + T.Picks + T.RKills + T.Deaths + T.Shots + T.Hits + T.Time > 0) or (T.Damage > 0);
end;

{ the share of a weapon in the picks of its group on the map (the primaries, or the secondaries),
  '-' for a weapon nobody spawned with there }
function MapPickShare(const T: TMapWeaponArray; S: LongInt): AnsiString;
var
  k: LongInt;
  Group: Int64;
begin
  if T[S].Picks <= 0 then
    Exit('-');
  Group := 0;
  for k := 0 to WSLOT_COUNT - 1 do
    if IsSecondarySlot(k) = IsSecondarySlot(S) then
      Inc(Group, T[k].Picks);
  Result := Pct(T[S].Picks, Group);
end;

{ what an order of MXF_WEAPONS by a share or an average needs of a weapon ('' and 0 = nothing) }
function MapWeaponNeed(Sort: LongInt; out What: AnsiString): LongInt;
begin
  What := '';
  Result := SAMPLE_EVENTS;
  case Sort of
    WPS_ACC: begin What := 'shots'; Result := SAMPLE_SHOTS; end;
    WPS_HS: begin What := 'hits'; Result := SAMPLE_HITS; end;
    WPS_HITDIST: What := 'measured hits';
    WPS_HITAIR: What := 'timed hits';
    WPS_KILLAIR: What := 'timed kills';
    else Result := 0;
  end;
end;

{ the sort keys of a weapon of a map for a flag of MXF_WEAPONS; a value that means nothing for the
  weapon (the accuracy of a knife) or is made of less than Need comes last either way }
procedure MapWeaponSortKeys(Row: LongInt; const T: TMapWeapon; Sort: LongInt; Asc: Boolean; Need: Double);
var
  Wep: LongInt;
  Shots: Int64;
  V: Double;
  Defined: Boolean;
begin
  Wep := SlotWeapon(T.Slot);
  Shots := Max(T.Shots, T.Hits);
  Defined := True;
  case Sort of
    WPS_PICKS: V := T.Picks;
    WPS_SHOTS:
      begin
        V := Shots;
        Defined := ShotsCounted(Wep);
      end;
    WPS_HITS: V := T.Hits;
    WPS_ACC:
      begin
        V := SafeDivD(T.Hits * 100.0, Shots);
        Defined := CountsForAccuracy(Wep) and (Shots > 0) and (Shots >= Need);
      end;
    WPS_HS:
      begin
        V := SafeDivD(T.Headshots * 100.0, T.Hits);
        Defined := (ZoneClassifiableStyle(Wep) or (T.Headshots > 0)) and (T.Hits > 0) and (T.Hits >= Need);
      end;
    WPS_DMG: V := T.Damage;
    WPS_TIME: V := T.Time;
    WPS_PLAYERS: V := T.Players;
    WPS_HITDIST:
      begin
        V := SafeDivD(T.HitDistSum, T.HitDistCount);
        Defined := (T.HitDistCount > 0) and (T.HitDistCount >= Need);
      end;
    WPS_LONGHIT:
      begin
        V := T.LongestHit;
        Defined := T.HitDistCount > 0;
      end;
    WPS_HITAIR:
      begin
        V := SafeDivD(T.HitAirTicks, T.HitAirCount);
        Defined := (T.HitAirCount > 0) and (T.HitAirCount >= Need);
      end;
    WPS_KILLAIR:
      begin
        V := SafeDivD(T.KillAirTicks, T.KillAirCount);
        Defined := (T.KillAirCount > 0) and (T.KillAirCount >= Need);
      end;
    else V := T.Kills;
  end;
  if Defined then
    SetSortKeys(Row, V, T.Kills, T.Damage, Asc)
  else
    FewSortKeys(Row, T.Kills, Asc);
end;

{ !mapweapstats [map] [flag] [pg]: every weapon used on a map in the table of !serverweapons - the
  kills, their share and the share of the picks of its group from the map's own counters (all time),
  the shots, hits, accuracy, headshots, damage, players and time from the per-map records; in an
  order of MXF_WEAPONS }
procedure ListMapWeapons(E: TZSEngine; Slot: LongInt; const MapName: AnsiString; Sort: LongInt; Asc: Boolean; Page: LongInt);
var
  MI, k, n, S, Records, PerPage, Pages, First, Last, Best: LongInt;
  M: PMapProfile;
  Tmp: TMapProfile;
  T: TMapWeaponArray;
  Shown, Rows: TIntArray;
  AllKills, Shots: Int64;
  AllDmg: Double;
  Picks: array[0..WSLOT_COUNT - 1] of Int64;
  Cells: TStringArray;
  X: TMapWeapon;
  Any: Boolean;
  Need: LongInt;
  NeedWhat: AnsiString;
begin
  MI := E.DB.FindMap(MapName, False);
  if MI < 0 then
  begin
    Out(E, Slot, 'Map not found: ' + Copy(MapName, 1, 40), CLR_BAD);
    Exit;
  end;
  Tmp := Default(TMapProfile);
  M := SharedMapView(E, MI, Tmp);
  CollectMapWeapons(E, M^, T, Records);
  Shown := nil;
  n := 0;
  AllKills := 0;
  AllDmg := 0;
  Best := 0;
  for S := 0 to WSLOT_COUNT - 1 do
  begin
    Inc(AllKills, T[S].Kills);
    AllDmg := AllDmg + T[S].Damage;
    Picks[S] := T[S].Picks;
    if T[S].Kills > T[Best].Kills then
      Best := S;
    if MapWeaponShown(T[S]) then
    begin
      SetLength(Shown, n + 1);
      Shown[n] := S;
      Inc(n);
    end;
  end;
  if n = 0 then
  begin
    Out(E, Slot, 'No weapon counted on ' + Copy(M^.MapName, 1, 40) + ' yet.', CLR_WARN);
    if not E.Cfg.MatrixEnabled then
      Out(E, Slot, 'Per-map player data is not recorded on this server ([Matrix] Enabled = 0).', CLR_WARN);
    Exit;
  end;
  if Records > 0 then
    MatrixOldNote(E, Slot);
  PrepareSort(n, 2);
  Need := MapWeaponNeed(Sort, NeedWhat);
  for k := 0 to n - 1 do
    MapWeaponSortKeys(k, T[Shown[k]], Sort, Asc, SampleNeed(E, Need));
  Rows := OrderedRows(n);
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Last := Min(n, First + PerPage) - 1;
  Header(E, Slot, Format('Weapons on %s, by %s [Page %d/%d] (%d)', [Copy(M^.MapName, 1, 32),
    MxSortText(MXF_WEAPONS, Sort, Asc), Page, Pages, n]), LINE_W);
  Row(E, Slot, ['Weapon', 'Kills', 'Share', 'Pick%', 'Shots', 'Hits', 'Acc%', 'HS%', 'DmgOut', 'Players', 'Time'],
    PM_MAP_WEAPON_COLS, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for k := First to Last do
  begin
    X := T[Shown[Rows[k]]];
    { a hit without a shot counted (a stab) is one as well, as in !allweapons }
    Shots := Max(X.Shots, X.Hits);
    Row(E, Slot, [SlotName(X.Slot), Num(X.Kills), ShareOrDash(X.Kills, AllKills), MapPickShare(T, X.Slot),
      WeaponShotsText(X.Slot, Shots), Num(X.Hits), WeaponAccText(X.Slot, X.Hits, Shots),
      WeaponHSText(X.Slot, X.Headshots, X.Hits), Dmg(X.Damage), Num(X.Players), FormatDurationShort(X.Time)],
      PM_MAP_WEAPON_COLS, RowColor(k + 1, False));
  end;
  Section(E, Slot, 'Map totals', LINE_W);
  Cells := nil;
  PushCell(Cells, 'Kills: ' + Num(AllKills));
  if AllKills > 0 then
    PushCell(Cells, 'Deadliest: ' + SlotShortName(Best))
  else
    PushCell(Cells, 'Deadliest: -');
  PushCell(Cells, 'Players: ' + Num(Records));
  { everybody spawns with a secondary as well, so the most picked weapon is named for each group }
  PushCell(Cells, TopPickText('Top primary', Picks, False, True));
  PushCell(Cells, TopPickText('Top secondary', Picks, True, True));
  PushCell(Cells, Format('Damage: %s (~%s kills)', [Dmg(AllDmg), KillEq(E, AllDmg)]));
  if M^.HitDistCount > 0 then
    PushCell(Cells, 'Avg Hit Dist: ' + AvgMetersText(M^.HitDistSum, M^.HitDistCount));
  FlowCells(E, Slot, Cells, 3, WHITE);
  { [Bridges]: how far the hits of the weapons of this page flew, as far as they were measured }
  Any := False;
  for k := First to Last do
  begin
    X := T[Shown[Rows[k]]];
    if X.HitDistCount + X.KillAirCount = 0 then
      Continue;
    if not Any then
      RangeHead(E, Slot);
    Any := True;
    RangeLine(E, Slot, X.Slot, X.LongestHit, X.HitDistSum, X.HitDistCount, X.HitAirTicks, X.HitAirCount, X.KillAirTicks,
      X.KillAirCount, WHITE);
  end;
  Footer(E, Slot, LINE_W);
  Out(E, Slot, 'Kills, Share, Pick%: the map''s own counters, all time. Shots to Time, Players: the per-map records.',
    CLR_HINT);
  if M <> @E.DB.Maps[MI] then
    Out(E, Slot, 'The map''s own counters add those of the other servers of the database (SharedMaps).', CLR_HINT);
  if not E.Cfg.MatrixEnabled and (Records = 0) then
    Out(E, Slot, 'Per-map player data is not recorded on this server ([Matrix] Enabled = 0).', CLR_WARN)
  else
    MatrixKept(E, Slot);
  if Need > 0 then
    FewNote(E, Slot, Need, NeedWhat);
  PageHint(E, Slot, Page, Pages, 'weapons');
  Out(E, Slot, 'One weapon here: !mapwep <weapon> [map]   other orders: !mapweapstats help', CLR_HINT);
  Remember(E, Slot, QK_MAPWEAPONS, IntToStr(MxCode(Sort, Asc)) + '|' + M^.MapName, Page, Pages);
end;

{ !mapwep <weapon> [map]: one weapon on one map in the style of !serverwep - the map's own counters
  and duels (all time), what the per-map records hold of it, and the players with the most kills
  with it there }
procedure ShowMapWeapon(E: TZSEngine; Slot: LongInt; const MapName: AnsiString; S: LongInt);
var
  MI, k, j, Wep, Nem, Vic, Records, u, Me, Idx: LongInt;
  NemCount, VicCount, AllKills, Shots, TeamPicks: Int64;
  M: PMapProfile;
  Tmp: TMapProfile;
  T: TMapWeaponArray;
  X: TMapWeapon;
  L: TPMRefArray;
  Users: array of TPMWeapon;
  UserIds: TIntArray;
  Rows: TIntArray;
  C: TMatchupCell;
  Cells: TStringArray;
  W: TPMWeapon;
begin
  MI := E.DB.FindMap(MapName, False);
  if MI < 0 then
  begin
    Out(E, Slot, 'Map not found: ' + Copy(MapName, 1, 40), CLR_BAD);
    Exit;
  end;
  Tmp := Default(TMapProfile);
  M := SharedMapView(E, MI, Tmp);
  CollectMapWeapons(E, M^, T, Records);
  X := T[S];
  Wep := SlotWeapon(S);
  if not MapWeaponShown(X) then
  begin
    Out(E, Slot, Format('Nothing of the %s counted on %s yet.', [SlotName(S), Copy(M^.MapName, 1, 40)]), CLR_WARN);
    if not E.Cfg.MatrixEnabled then
      Out(E, Slot, 'Per-map player data is not recorded on this server ([Matrix] Enabled = 0).', CLR_WARN);
    Exit;
  end;
  AllKills := 0;
  for k := 0 to WSLOT_COUNT - 1 do
    Inc(AllKills, T[k].Kills);
  Header(E, Slot, 'Weapon: ' + SlotName(S) + ' on ' + Copy(M^.MapName, 1, 40), LINE_W);
  { the map's own counters }
  Cells := nil;
  PushCell(Cells, 'Kills: ' + Num(X.Kills));
  PushCell(Cells, 'Share: ' + ShareOrDash(X.Kills, AllKills) + ' of kills');
  if (S <= WEP_LAW) or (X.Picks > 0) then
  begin
    PushCell(Cells, 'Picks: ' + Num(X.Picks));
    if IsSecondarySlot(S) then
      PushCell(Cells, 'Of secondaries: ' + MapPickShare(T, S))
    else
      PushCell(Cells, 'Of primaries: ' + MapPickShare(T, S));
  end;
  { the split by the team of the player, in the team modes }
  TeamPicks := Int64(M^.WeaponPicksTeam[1, S]) + M^.WeaponPicksTeam[2, S];
  if E.TeamGame and (TeamPicks > 0) then
  begin
    PushCell(Cells, Format('Alpha picks: %s (%s)', [Num(M^.WeaponPicksTeam[1, S]), Pct(M^.WeaponPicksTeam[1, S], TeamPicks)]));
    PushCell(Cells, Format('Bravo picks: %s (%s)', [Num(M^.WeaponPicksTeam[2, S]), Pct(M^.WeaponPicksTeam[2, S], TeamPicks)]));
  end;
  { the weapon that killed this one most on the map and the one it killed most; itself is left out
    as in !serverwep }
  Nem := -1;
  Vic := -1;
  NemCount := 0;
  VicCount := 0;
  for k := 0 to High(M^.Matchups) do
  begin
    C := M^.Matchups[k];
    if (C.Killer = C.Victim) or (C.Killer < 0) or (C.Killer >= WSLOT_COUNT) or (C.Victim < 0) or
       (C.Victim >= WSLOT_COUNT) then
      Continue;
    if (C.Victim = S) and (C.Kills > NemCount) then
    begin
      NemCount := C.Kills;
      Nem := C.Killer;
    end;
    if (C.Killer = S) and (C.Kills > VicCount) then
    begin
      VicCount := C.Kills;
      Vic := C.Victim;
    end;
  end;
  if Nem >= 0 then
    PushCell(Cells, Format('Nemesis: %s (%s)', [SlotShortName(Nem), Num(NemCount)]));
  if Vic >= 0 then
    PushCell(Cells, Format('Top Victim: %s (%s)', [SlotShortName(Vic), Num(VicCount)]));
  FlowCells(E, Slot, Cells, 3, CLR_SHOOTING);

  Section(E, Slot, 'The per-map records of the players', LINE_W);
  if Records = 0 then
  begin
    if not E.Cfg.MatrixEnabled then
      Out(E, Slot, 'Per-map player data is not recorded on this server ([Matrix] Enabled = 0).', CLR_WARN)
    else
      Out(E, Slot, 'No per-map data of this map yet.', CLR_OTHER_ROW);
  end
  else
  begin
    MatrixOldNote(E, Slot);
    Shots := Max(X.Shots, X.Hits);
    Cells := nil;
    PushCell(Cells, 'Kills: ' + Num(X.RKills));
    PushCell(Cells, 'Deaths by it: ' + Num(X.Deaths));
    PushCell(Cells, 'Players: ' + Num(X.Players));
    PushCell(Cells, Format('Dmg Out: %s (~%s kills)', [Dmg(X.Damage), KillEq(E, X.Damage)]));
    PushCell(Cells, 'Dmg/Kill: ' + PerUnit(X.Damage, X.RKills, 0, ' HP'));
    PushCell(Cells, 'Dmg/Hit: ' + PerUnit(X.Damage, X.Hits, 1, ' HP'));
    PushCell(Cells, 'Shots: ' + WeaponShotsText(S, Shots));
    if CountsForAccuracy(Wep) then
      PushCell(Cells, Format('Hits: %s (%s)', [Num(X.Hits), ShareOrDash(X.Hits, Shots)]))
    else
      PushCell(Cells, 'Hits: ' + Num(X.Hits));
    PushCell(Cells, 'Time: ' + FormatDurationShort(X.Time));
    { only bullets, pellets, arrows and the stationary gun have hit zones }
    if ZoneClassifiableStyle(Wep) or (X.Headshots > 0) then
      PushCell(Cells, Format('Headshots: %s (%s)', [Num(X.Headshots), ShareOrDash(X.Headshots, X.Hits)]));
    PushCell(Cells, 'Hits/Kill: ' + RatioOrDash(X.Hits, X.RKills, 2));
    { [Bridges]: how far its hits here flew and for how long }
    if SlotHitMeasured(S) and (X.HitDistCount > 0) then
    begin
      PushCell(Cells, 'Longest Hit: ' + MetersText(X.LongestHit));
      PushCell(Cells, 'Avg Hit Dist: ' + AvgMetersText(X.HitDistSum, X.HitDistCount));
    end;
    if SlotAirTimed(S) and (X.HitAirCount + X.KillAirCount > 0) then
    begin
      PushCell(Cells, 'Avg Hit Air: ' + AvgAirText(X.HitAirTicks, X.HitAirCount));
      PushCell(Cells, 'Avg Kill Air: ' + AvgAirText(X.KillAirTicks, X.KillAirCount));
    end;
    FlowCells(E, Slot, Cells, 3, WHITE);
  end;

  { the players with the most kills with it there, then the most damage }
  L := E.DB.PM.OfMap(M^.MapName);
  Users := nil;
  UserIds := nil;
  SetLength(Users, Length(L));
  SetLength(UserIds, Length(L));
  u := 0;
  for k := 0 to High(L) do
    if PMWeaponPos(L[k]^.Weapons, S, j) and PMWeaponUsed(L[k]^.Weapons[j]) then
    begin
      Users[u] := L[k]^.Weapons[j];
      UserIds[u] := L[k]^.AccountId;
      Inc(u);
    end;
  if u > 0 then
  begin
    Section(E, Slot, 'Best players with the ' + SlotName(S) + ' here', LINE_W);
    PrepareSort(u, 2);
    for k := 0 to u - 1 do
      SetSortKeys(k, Users[k].Kills, Users[k].Damage, -1.0 * Users[k].Deaths, False);
    Rows := BestRows(u, PM_WEAPON_PLAYERS);
    Row(E, Slot, ['#', 'Nick', 'Kills', 'Deaths', 'K/D', 'Acc%', 'HS%', 'Damage', 'Time'], PM_WEAPON_PLAYER_COLS,
      CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    Me := ViewerIndex(E, Slot);
    for k := 0 to High(Rows) do
    begin
      W := Users[Rows[k]];
      Idx := E.DB.IndexOfId(UserIds[Rows[k]]);
      Shots := Max(Int64(W.Shots), Int64(W.Hits));
      Row(E, Slot, [IntToStr(k + 1), Copy(E.ClimbAccountName(UserIds[Rows[k]]), 1, PM_WEAPON_PLAYER_COLS[1] - 1),
        Num(W.Kills), Num(W.Deaths), KD(W.Kills, W.Deaths), WeaponAccText(S, W.Hits, Shots),
        WeaponHSText(S, W.Headshots, W.Hits), Dmg(W.Damage), FormatDurationShort(W.TimeUsed)], PM_WEAPON_PLAYER_COLS,
        RowColor(k + 1, (Idx >= 0) and (Idx = Me)));
    end;
  end;
  Footer(E, Slot, LINE_W);
  Out(E, Slot, 'Kills, Share, Picks and the duels: the map''s own counters, all time; the rest: the per-map records.',
    CLR_HINT);
  if M <> @E.DB.Maps[MI] then
    Out(E, Slot, 'The map''s own counters add those of the other servers of the database (SharedMaps).', CLR_HINT);
  if Records > 0 then
    MatrixKept(E, Slot);
  Out(E, Slot, Format('The whole server: !serverwep %s   every weapon here: !mapweapstats %s',
    [LowerCase(SlotShortName(S)), Copy(M^.MapName, 1, 32)]), CLR_HINT);
end;
