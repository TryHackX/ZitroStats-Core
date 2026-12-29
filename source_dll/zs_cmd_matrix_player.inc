{ zs_commands: [Matrix] - a player on one map }

{ every life of a record that ended, as LivesEnded of an account: a death is a death, whoever caused
  it }
function PMLivesEnded(const R: TPlayerMapStats): Int64;
begin
  Result := Int64(R.Deaths) + R.TeamkillDeaths + R.Selfkills;
end;

{ the entry of a weapon slot in a record, all zero when the record has none }
function PMWeaponStat(const R: TPlayerMapStats; Slot: LongInt): TPMWeapon;
var
  p: LongInt;
begin
  if PMWeaponPos(R.Weapons, Slot, p) then
    Result := R.Weapons[p]
  else
  begin
    FillChar(Result, SizeOf(Result), 0);
    Result.Slot := Slot;
  end;
end;

{ !mapplayerstats [map] [p]: the rows of !stats in their places, with what a record of one map has;
  the rows of a mode (flags, rounds, teamkills, Rambo) in that mode or when the record has such
  counters. The rank, the rating and the season of the account have no map: the map's points, time
  and dates stand there. }
procedure CmdMapPlayerStats(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  MapName, Name, Third: AnsiString;
  Idx, Style: LongInt;
  R: PPlayerMapStats;
  Shots: Int64;
  TeamStyle, Rounds, FFRows: Boolean;
begin
  if not MatrixRecord(E, Slot, Rest, '!mapplayerstats', ByRank, MapName, Idx, R) then
    Exit;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  Style := MapObjectiveStyle(E, MapName);
  TeamStyle := IsTeamStyle(E.Match.GameStyle);
  Rounds := E.Match.Survival or (R^.RoundsWon + R^.RoundsLost > 0);
  Shots := Max(Int64(R^.Shots), Int64(R^.Hits));
  { friendly fire hits teammates only: its rows need a team mode with it on, or counters of it }
  FFRows := (TeamStyle and E.Match.FriendlyFire) or (R^.DamageFriendly > 0) or (R^.Teamkills > 0);
  Header(E, Slot, '[ ' + MatrixTitle('Map Stats', Name, MapName) + ' ]', LINE_W);
  Row(E, Slot, ['Map Points: ' + Signed(R^.Points), 'Played: ' + FormatDuration(R^.TimePlayed),
    'Kills/h: ' + FloatStr(SafeDivD(R^.Kills * 3600.0, R^.TimePlayed), 1)], COLS3, CLR_RANK_LINE);
  Row(E, Slot, ['Kills: ' + Num(R^.Kills), 'Deaths: ' + Num(R^.Deaths), 'K/D Ratio: ' + KD(R^.Kills, R^.Deaths)], COLS3,
    WHITE);
  Row(E, Slot, ['Best Streak: ' + IntToStr(R^.BestStreak),
    'Avg Life: ' + FormatDurationShort(R^.TimeAlive div Max(Int64(1), PMLivesEnded(R^))),
    'Dmg Ratio: ' + RatioOrDash(R^.DamageDealt, R^.DamageReceived, 2)], COLS3, WHITE);
  if (R^.DamageDealt > 0) or (R^.DamageReceived > 0) then
  begin
    { the team modes show the assists in a row of their own (below) }
    if TeamStyle and FFRows then
      Third := 'TK Dmg: ' + Dmg(R^.DamageFriendly)
    else if not TeamStyle then
      Third := 'Assists: ' + Num(R^.Assists)
    else
      Third := '';
    Row(E, Slot, [Format('Dealt: %s (~%s kills)', [Dmg(R^.DamageDealt), KillEq(E, R^.DamageDealt)]),
      Format('Taken: %s (~%s deaths)', [Dmg(R^.DamageReceived), KillEq(E, R^.DamageReceived)]), Third], COLS3, WHITE);
  end;
  { health got back on the healing fields of the map and from the kits picked up here }
  if R^.HealRegen + R^.HealKits > 0 then
    Row(E, Slot, ['Healed: ' + Dmg(R^.HealRegen + R^.HealKits) + ' HP', 'Regen: ' + Dmg(R^.HealRegen) + ' HP',
      Format('Heal Kits: %s (%s HP)', [Num(R^.HealKitCount), Dmg(R^.HealKits)])], COLS3, WHITE);
  if R^.TimeAlive > 0 then
    Row(E, Slot, ['Dmg/min alive: ' + FloatStr(R^.DamageDealt * 60.0 / R^.TimeAlive, 1),
      'Kills/min alive: ' + FloatStr(R^.Kills * 60.0 / R^.TimeAlive, 2),
      'Longest Life: ' + FormatDurationShort(R^.LongestLife)], COLS3, WHITE);
  if R^.LongestKill > 0 then
    Row(E, Slot, ['Longest: ' + FloatStr(R^.LongestKill, 1) + 'm', 'Barrett: ' + FloatStr(R^.LongestBarrett, 1) + 'm',
      'Avg Dist: ' + AvgMetersText(R^.KillDistSum, R^.KillDistCount)], COLS3, WHITE);
  Row(E, Slot, ['Accuracy: ' + Pct(R^.Hits, Shots), Format('Hits: %s/%s', [Num(R^.Hits), Num(Shots)]),
    Format('Headshots: %s (%s)%s', [Num(R^.HitsHead), Pct(R^.HitsHead, R^.Hits),
      ZoneEst(R^.HitsUnknown, R^.HitsHead, R^.HitsBody, R^.HitsLegs)])], COLS3, WHITE);
  { the matches played here and their results; the draws of team matches }
  CellRows(E, Slot, [Format('Matches: %s (%sW / %sL)', [Num(R^.Matches), Num(R^.Wins), Num(R^.Losses)]),
    'Win%: ' + Pct(R^.Wins, Int64(R^.Wins) + R^.Losses),
    IfText(TeamStyle or (R^.Draws > 0), 'Draws: ' + Num(R^.Draws))], COLS3, WHITE);
  { the rounds of survival }
  if Rounds then
    Row(E, Slot, [Format('Rounds: %sW / %sL', [Num(R^.RoundsWon), Num(R^.RoundsLost)]),
      'Round Win%: ' + Pct(R^.RoundsWon, Int64(R^.RoundsWon) + R^.RoundsLost),
      'Round First Bloods: ' + Num(R^.RoundFirstBloods)], COLS3, WHITE);
  if (Style = GS_HTF) or ((Style < 0) and (R^.HtfPoints + R^.HtfHoldTime + R^.HtfTeamHoldTime > 0)) then
    HoldStats(E, Slot, R^.HtfPoints, R^.HtfHoldTime, R^.HtfTeamHoldTime);
  if CaptureStyle(Style) or ((Style < 0) and (R^.Caps + R^.Returns > 0)) then
    Row(E, Slot, ['Flag Caps: ' + Num(R^.Caps), 'Returns: ' + Num(R^.Returns),
      Format('Held: %s (Grabs: %s)', [FormatDurationShort(R^.FlagHoldTime), Num(R^.Grabs)])], COLS3, WHITE);
  if TeamStyle then
  begin
    if FFRows then
      Row(E, Slot, ['Teamkills: ' + Num(R^.Teamkills), 'TK Deaths: ' + Num(R^.TeamkillDeaths),
        'Assists: ' + Num(R^.Assists)], COLS3, WHITE)
    else
    begin
      if E.Match.Survival then
        Third := 'Clutches: ' + Num(R^.ClutchesWon)
      else
        Third := 'First Dmg: ' + Num(R^.FirstDamages);
      Row(E, Slot, ['Assists: ' + Num(R^.Assists), 'First Blood: ' + Num(R^.FirstBloods), Third], COLS3, WHITE);
    end;
  end;
  if R^.KnifeThrows + R^.KnifeStabs > 0 then
    Row(E, Slot, ['Knife Throws: ' + Num(R^.KnifeThrows), 'Knife Hits: ' + Num(R^.KnifeThrowHits),
      'Knife Stabs: ' + Num(R^.KnifeStabs)], COLS3, WHITE);
  if (Style = GS_RM) or ((Style < 0) and (R^.RamboKills + R^.BowKills > 0)) then
    Row(E, Slot, ['Bow Kills: ' + Num(R^.BowKills), 'Bow Time: ' + FormatDurationShort(R^.BowTime),
      'Rambo Kills: ' + Num(R^.RamboKills)], COLS3, WHITE);
  { what the map adds where !stats has the account's season: the first bloods (the team modes have
    them above), the round first bloods without a rounds row, the last stands of survival, the
    teamkills a team mode counted when a free-for-all runs now, the selfkills }
  CellRows(E, Slot, [IfText(not TeamStyle or FFRows, 'First Bloods: ' + Num(R^.FirstBloods)),
    IfText(not Rounds and (R^.RoundFirstBloods > 0), 'Round First Bloods: ' + Num(R^.RoundFirstBloods)),
    IfText(E.Match.Survival or (R^.LastStands > 0), 'Last Stands: ' + Num(R^.LastStands)),
    IfText(not TeamStyle and (R^.Teamkills > 0), 'Teamkills: ' + Num(R^.Teamkills)),
    'Selfkills: ' + Num(R^.Selfkills)], COLS3, WHITE);
  Row(E, Slot, ['First Played: ' + DateText(R^.FirstPlayed, 'dd.mm.yyyy'),
    'Last Played: ' + DateText(R^.LastPlayed, 'dd.mm.yyyy hh:nn')], COLS3, CLR_MATCHES);
  Footer(E, Slot, LINE_W);
  Out(E, Slot, 'The same map: !mapplayerotherstats  !mapplayerweapstats  !mapplayerrivals  !mapplayermatchup', CLR_HINT);
end;

{ three rivals of a record, the most of one kind first (What: TRV_... - his kills of them, their kills
  of him, the points won from them or lost to them): "Bob (12), Carl (5)", None without any }
function TopRivalsText(E: TZSEngine; const Rv: TPMRivalArray; Own, What: LongInt): AnsiString;
var
  Used: array of Boolean;
  k, n, Best, V, BestV: LongInt;
begin
  Result := '';
  Used := nil;
  SetLength(Used, Length(Rv));
  for n := 1 to 3 do
  begin
    Best := -1;
    BestV := 0;
    for k := 0 to High(Rv) do
    begin
      if Used[k] or (Rv[k].Id = Own) then
        Continue;
      case What of
        TRV_NEMESES: V := Rv[k].Deaths;
        TRV_WON: V := Rv[k].PointsWon;
        TRV_LOST: V := Rv[k].PointsLost;
        else V := Rv[k].Kills;
      end;
      if (V > 0) and ((Best < 0) or (V > BestV) or ((V = BestV) and (Rv[k].LastFight > Rv[Best].LastFight))) then
      begin
        Best := k;
        BestV := V;
      end;
    end;
    if Best < 0 then
      Break;
    Used[Best] := True;
    if Result <> '' then
      Result := Result + ', ';
    Result := Result + Format('%s (%s)', [Copy(E.ClimbAccountName(Rv[Best].Id), 1, 18), Num(BestV)]);
  end;
  if Result = '' then
    Result := 'None';
end;

{ "Kits: Med 3, Nade 12, ...": the kits of a record by kind, written as !otherstats writes an
  account's (KitPickupsText) }
function PMKitsText(const R: TPlayerMapStats): AnsiString;
var
  P: TPlayerProfile;
begin
  P := Default(TPlayerProfile);
  Move(R.KitPickups, P.KitPickups, SizeOf(P.KitPickups));
  Result := KitPickupsText(P);
end;

{ !mapplayerotherstats [map] [p]: the sections of !otherstats in their order, with what a record of
  one map has; a section, row or cell of a mode in that mode or when the record has such counters.
  The ratings, the season, the achievements and the game modes of the account have no map; the
  rivals, the time and the weapons of the map are added. }
procedure CmdMapPlayerOtherStats(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  MapName, Name, Top, Held: AnsiString;
  Idx, k, TopW, HeldW, Style: LongInt;
  R: PPlayerMapStats;
  Shots, Base: Int64;
  TeamStyle, Rounds, Teams, Capture, Hold: Boolean;
  Frag, Cluster, M79, Law, Fists, Saw, Flamer, M2: TPMWeapon;
  Cells: TStringArray;
begin
  if not MatrixRecord(E, Slot, Rest, '!mapplayerotherstats', ByRank, MapName, Idx, R) then
    Exit;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  Style := MapObjectiveStyle(E, MapName);
  Capture := CaptureStyle(Style) or ((Style < 0) and ((R^.Caps + R^.BaseDefenseKills + R^.BaseAttackKills > 0) or (R^.FastestCap > 0)));
  Hold := (Style = GS_HTF) or ((Style < 0) and (R^.HtfPoints + R^.HtfHoldTime + R^.HtfTeamHoldTime + R^.ContestedHolds > 0));
  TeamStyle := IsTeamStyle(E.Match.GameStyle);
  Rounds := E.Match.Survival or (R^.RoundsWon + R^.RoundsLost > 0);
  Shots := Max(Int64(R^.Shots), Int64(R^.Hits));
  Header(E, Slot, '[ ' + MatrixTitle('Map Telemetry', Name, MapName) + ' ]', LINE_W);

  Section(E, Slot, 'Damage & Healing', LINE_W);
  Row(E, Slot, [Format('Dmg Dealt: %s (~%s kills)', [Dmg(R^.DamageDealt), KillEq(E, R^.DamageDealt)]),
    Format('Dmg Taken: %s (~%s deaths)', [Dmg(R^.DamageReceived), KillEq(E, R^.DamageReceived)]),
    'Dmg Ratio: ' + RatioOrDash(R^.DamageDealt, R^.DamageReceived, 2)], COLS3, WHITE);
  { the healing always, also at 0: a map without healing fields and a server without kits say so
    here (!mapplayerstats shows it once there is some) }
  Row(E, Slot, ['Healed: ' + Dmg(R^.HealRegen + R^.HealKits) + ' HP', 'Regen: ' + Dmg(R^.HealRegen) + ' HP',
    Format('Heal Kits: %s (%s HP)', [Num(R^.HealKitCount), Dmg(R^.HealKits)])], COLS3, WHITE);
  { every kit picked up here, by kind, also at 0 }
  Out(E, Slot, PMKitsText(R^), WHITE);
  { friendly fire hits teammates only, so the row is there when the record has such counters }
  if (R^.DamageFriendly > 0) or (R^.DamageFriendlyReceived > 0) or (R^.Teamkills > 0) or (R^.TeamkillDeaths > 0) then
    Row(E, Slot, ['TK Dmg Out: ' + Dmg(R^.DamageFriendly), 'TK Dmg In: ' + Dmg(R^.DamageFriendlyReceived),
      Format('TK Kills/Deaths: %s/%s', [Num(R^.Teamkills), Num(R^.TeamkillDeaths)])], COLS3, WHITE);
  Row(E, Slot, ['Dmg/Kill: ' + PerUnit(R^.DamageDealt, R^.Kills, 0, ' HP'),
    'Dmg/Death: ' + PerUnit(R^.DamageReceived, R^.Deaths, 0, ' HP')], COLS3, WHITE);

  { three names of up to 18 letters and their numbers fit the line }
  Section(E, Slot, 'Rivals on this Map', LINE_W);
  Out(E, Slot, 'Fav Victims: ' + TopRivalsText(E, R^.Rivals, R^.AccountId, TRV_VICTIMS), WHITE);
  Out(E, Slot, 'Top Nemeses: ' + TopRivalsText(E, R^.Rivals, R^.AccountId, TRV_NEMESES), WHITE);
  { on whom the player gains the most points, and who takes the most from him }
  Out(E, Slot, 'Pts Won From: ' + TopRivalsText(E, R^.Rivals, R^.AccountId, TRV_WON), WHITE);
  Out(E, Slot, 'Pts Lost To: ' + TopRivalsText(E, R^.Rivals, R^.AccountId, TRV_LOST), WHITE);
  if (E.DB.PM.MaxRivals > 0) and (Length(R^.Rivals) >= E.DB.PM.MaxRivals) then
    Out(E, Slot, Format('Players fought here: %s or more (the %0:s kept: !mapplayerrivals)', [Num(Length(R^.Rivals))]), WHITE)
  else
    Out(E, Slot, Format('Players fought here: %s (every one: !mapplayerrivals)', [Num(Length(R^.Rivals))]), WHITE);

  Section(E, Slot, 'Hitzones, Aim & Distance', LINE_W);
  Row(E, Slot, [Format('Head: %s (%s)', [Num(R^.HitsHead), Pct(R^.HitsHead, R^.Hits)]),
    Format('Body: %s (%s)', [Num(R^.HitsBody), Pct(R^.HitsBody, R^.Hits)]),
    Format('Legs: %s (%s)', [Num(R^.HitsLegs), Pct(R^.HitsLegs, R^.Hits)])], COLS3, WHITE);
  if R^.LongestKill > 0 then
    Top := FloatStr(R^.LongestKill, 1) + 'm'
  else
    Top := '-';
  Row(E, Slot, ['Longest Kill: ' + Top, 'Longest Barrett: ' + FloatStr(R^.LongestBarrett, 1) + 'm',
    'Avg Kill Dist: ' + AvgMetersText(R^.KillDistSum, R^.KillDistCount)], COLS3, WHITE);
  { [Bridges]: the hits and kills measured from where and when their bullet was made }
  if R^.HitDistCount + R^.KillAirCount > 0 then
  begin
    Cells := nil;
    PushCell(Cells, 'Longest Hit: ' + MetersText(R^.LongestHit));
    PushCell(Cells, 'Avg Hit Dist: ' + AvgMetersText(R^.HitDistSum, R^.HitDistCount));
    PushCell(Cells, 'Avg Hit Air: ' + AvgAirText(R^.HitAirTicks, R^.HitAirCount));
    PushCell(Cells, 'Avg Kill Air: ' + AvgAirText(R^.KillAirTicks, R^.KillAirCount));
    FlowCells(E, Slot, Cells, 3, WHITE);
  end;
  Row(E, Slot, ['100m+ Kills: ' + Num(R^.LongKills100), 'Barrett Long: ' + Num(R^.BarrettLongKills),
    'Unclear Zone: ' + Num(R^.HitsUnknown)], COLS3, WHITE);
  Row(E, Slot, ['Accuracy: ' + Pct(R^.Hits, Shots), Format('Hits: %s/%s', [Num(R^.Hits), Num(Shots)]),
    IfText(R^.CollateralKills > 0, 'Collaterals: ' + Num(R^.CollateralKills))], COLS3, WHITE);
  Top := StanceAccText(R^.StanceShots, R^.StanceHits);
  if Top <> '' then
    Out(E, Slot, Top, WHITE);

  Section(E, Slot, 'Timing, Movement & Positioning', LINE_W);
  Row(E, Slot, ['Avg TTK: ' + BoolToStr(R^.TTKCount > 0, FloatStr(SafeDivD(R^.TTKSumTicks, R^.TTKCount) / TICKS_PER_SECOND, 2) + 's', '-'),
    'Best TTK: ' + BoolToStr(R^.BestTTKTicks > 0, FloatStr(R^.BestTTKTicks / TICKS_PER_SECOND, 2) + 's', '-'),
    'Longest Life: ' + FormatDurationShort(R^.LongestLife)], COLS3, WHITE);
  { every life: those that ended, whoever ended them, and the one going on }
  Row(E, Slot, ['Traveled: ' + FloatStr(R^.Traveled / 1000, 1) + ' km',
    'Dist/Life: ' + FloatStr(SafeDivD(R^.Traveled, PMLivesEnded(R^) + 1), 0) + ' m',
    'Best Life: ' + FloatStr(R^.BestLifeDistance, 0) + ' m'], COLS3, WHITE);
  Row(E, Slot, ['Fly Time: ' + FormatDurationShort(R^.JetTime), 'Air Kills: ' + Num(R^.AirKills),
    'Height Kills: ' + Num(R^.HeightKills)], COLS3, WHITE);
  Row(E, Slot, ['Prone Kills: ' + Num(R^.ProneKills), 'Camp Kills: ' + Num(R^.CampKills),
    'Vest Kills: ' + Num(R^.VestKills)], COLS3, WHITE);
  { survival has no spawn kills: everybody spawns together and nobody respawns in a round }
  if not E.Match.Survival or (R^.SpawnKills + R^.SpawnDeaths > 0) then
    Row(E, Slot, ['Spawn Kills: ' + Num(R^.SpawnKills), 'Spawn Deaths: ' + Num(R^.SpawnDeaths)], COLS3, WHITE);

  { the selfkill share as !otherstats takes it ([Ranking] SelfkillPercentBase): of the enemies'
    kills, or of every life that ended }
  if SameText(E.Cfg.SelfkillPercentBase, 'enemy') then
    Base := R^.Deaths
  else
    Base := PMLivesEnded(R^);
  if E.Match.Realistic or (R^.BinkRecoveryKills > 0) then
    Held := 'Bink Recovery: ' + Num(R^.BinkRecoveryKills)
  else
    Held := 'Pace: ' + FloatStr(SafeDivD(R^.Kills * 3600.0, R^.TimePlayed), 1) + ' kills/h';
  { as !otherstats: round first bloods, last stands and clutches belong to survival, saviors,
    avengers and comebacks to the team modes; a feat of another mode shows only when the record has
    it. The selfkills under fire (only the admins' /zs_status shows an account's) tell how many of
    the selfkills came right after an enemy hit. }
  Section(E, Slot, 'Feats & Streaks', LINE_W);
  CellRows(E, Slot, ['Best Streak: ' + IntToStr(R^.BestStreak), 'First Bloods: ' + Num(R^.FirstBloods),
    IfText(E.Match.Survival or (R^.RoundFirstBloods > 0), 'Round First Bloods: ' + Num(R^.RoundFirstBloods)),
    'First Damage: ' + Num(R^.FirstDamages),
    'Dominations: ' + Num(R^.Dominations), 'Revenge Kills: ' + Num(R^.RevengeKills),
    'Dominations Ended: ' + Num(R^.DominationsEnded),
    IfText(E.Match.Survival or (R^.LastStands > 0), 'Last Stands: ' + Num(R^.LastStands)),
    IfText((E.Match.Survival and TeamStyle) or (R^.ClutchesWon > 0), 'Clutches Won: ' + Num(R^.ClutchesWon)),
    IfText(TeamStyle or (R^.SaviorKills > 0), 'Saviors: ' + Num(R^.SaviorKills)),
    IfText(TeamStyle or (R^.AvengerKills > 0), 'Avenger Kills: ' + Num(R^.AvengerKills)),
    IfText(TeamStyle or (R^.ComebackWins > 0), 'Comeback Wins: ' + Num(R^.ComebackWins)),
    'Assists: ' + Num(R^.Assists), 'Posthumous: ' + Num(R^.PosthumousKills),
    'Finishers: ' + Num(R^.Finishers), 'Shut Downs: ' + Num(R^.ShutDowns),
    'Nade Kills: ' + Num(R^.GrenadeKills), Held, 'Explosive Multi: ' + Num(R^.ExplosionMultiKills),
    'Knife Streak: ' + IntToStr(R^.KnifeStreak), 'Cover (live): ' + Num(R^.WallKills),
    'Cover (shot): ' + Num(R^.CoverShotKills), 'Forced Selfkills: ' + Num(R^.ForcedSelfkills),
    Format('Selfkills: %s (%s)', [Num(R^.Selfkills), Pct(R^.Selfkills, Base)]),
    IfText(R^.SelfkillsUnderFire > 0, Format('Under Fire: %s (%s)', [Num(R^.SelfkillsUnderFire),
      Pct(R^.SelfkillsUnderFire, R^.Selfkills)])),
    'Map Points: ' + Signed(R^.Points),
    IfText(R^.BackKills + R^.BackDeaths > 0, 'Back Kills: ' + Num(R^.BackKills)),
    IfText(R^.BackKills + R^.BackDeaths > 0, 'Back Deaths: ' + Num(R^.BackDeaths))], COLS3, WHITE);

  if Capture or Hold or (R^.Returns + R^.Grabs + R^.FlagDrops + R^.FlaggerKills + R^.FlagHoldTime > 0) then
  begin
    Section(E, Slot, 'Flags on this Map', LINE_W);
    CellRows(E, Slot, [IfText(Capture, 'Flag Caps: ' + Num(R^.Caps)), IfText(Capture or (R^.Returns > 0),
      'Flag Returns: ' + Num(R^.Returns)), 'Flag Grabs: ' + Num(R^.Grabs)], COLS3, WHITE);
    Row(E, Slot, [Format('Flag Drops: %s (%s thrown)', [Num(R^.FlagDrops), Num(R^.FlagThrows)]),
      'Flagger Kills: ' + Num(R^.FlaggerKills), 'Flagger Assists: ' + Num(R^.FlaggerAssists)], COLS3, WHITE);
    Row(E, Slot, ['Flag Defense: ' + Num(R^.FlagDefenses), 'Kills w/ Flag: ' + Num(R^.KillsWithFlag),
      'Flag Hold: ' + FormatDurationShort(R^.FlagHoldTime)], COLS3, WHITE);
    if Capture then
    begin
      if R^.FastestCap > 0 then
        Top := 'Fastest Cap: ' + FloatStr(R^.FastestCap, 1) + 's'
      else
        Top := 'Fastest Cap: -';
      Row(E, Slot, [Top, 'Caps under 10s: ' + Num(R^.CapsUnder10s), 'Escort Kills: ' + Num(R^.EscortKills)], COLS3, WHITE);
      Row(E, Slot, ['Base Defense: ' + Num(R^.BaseDefenseKills), 'Base Attack: ' + Num(R^.BaseAttackKills),
        'Base Radius: ' + IntToStr(E.Cfg.BaseRadiusMeters) + ' m'], COLS3, WHITE);
    end;
    if Hold then
      HoldStats(E, Slot, R^.HtfPoints, R^.HtfHoldTime, R^.HtfTeamHoldTime);
    { the teamkills around the flag need friendly fire }
    CellRows(E, Slot, ['Flag Juggles: ' + Num(R^.FlagJuggles), IfText(Hold, 'Contested Holds: ' + Num(R^.ContestedHolds)),
      IfText(Hold and not Capture, 'Escort Kills: ' + Num(R^.EscortKills)),
      IfText(E.Match.FriendlyFire or (R^.FlaggerTeamkills + R^.TeamkillsWithFlag > 0),
        Format('TK flagger: %s / w/flag: %s', [Num(R^.FlaggerTeamkills), Num(R^.TeamkillsWithFlag)]))], COLS3, WHITE);
  end;

  { the draws of team matches, the rounds of survival }
  if Rounds then
    Section(E, Slot, 'Matches & Rounds', LINE_W)
  else
    Section(E, Slot, 'Matches', LINE_W);
  Top := 'Win Rate: ' + Pct(R^.Wins, Int64(R^.Wins) + R^.Losses);
  if TeamStyle or (R^.Draws > 0) then
    Top := Top + ' (' + Num(R^.Draws) + ' draws)';
  Row(E, Slot, ['Matches Won: ' + Num(R^.Wins), 'Matches Lost: ' + Num(R^.Losses), Top], COLS3, WHITE);
  if Rounds then
    Row(E, Slot, ['Rounds Won: ' + Num(R^.RoundsWon), 'Rounds Lost: ' + Num(R^.RoundsLost),
      'Round WR: ' + Pct(R^.RoundsWon, Int64(R^.RoundsWon) + R^.RoundsLost)], COLS3, WHITE);
  { the advance rounds, the results by the team played for, and leaving a lost match - a loss in the
    team modes ([Matches] LeaverCountsAsLoss) }
  Teams := R^.AlphaWins + R^.AlphaLosses + R^.BravoWins + R^.BravoLosses > 0;
  CellRows(E, Slot, [IfText(R^.AdvanceRoundsPlayed > 0, Format('Adv Won: %s/%s', [Num(R^.AdvanceRoundsWon),
    Num(R^.AdvanceRoundsPlayed)])),
    IfText(Teams, Format('Alpha: %sW / %sL', [Num(R^.AlphaWins), Num(R^.AlphaLosses)])),
    IfText(Teams, Format('Bravo: %sW / %sL', [Num(R^.BravoWins), Num(R^.BravoLosses)])),
    IfText(TeamStyle or (R^.LeaveLosses > 0), 'Left Lost Matches: ' + Num(R^.LeaveLosses))], COLS3, WHITE);

  Section(E, Slot, 'Multi-Kill Medals', LINE_W);
  Row(E, Slot, ['Double Kills: ' + Num(R^.DoubleKills), 'Triple Kills: ' + Num(R^.TripleKills),
    'Multi Kills: ' + Num(R^.MultiKills)], COLS3, WHITE);
  Row(E, Slot, ['Multi x2: ' + Num(R^.MultiKillsX2), 'Serial Kills: ' + Num(R^.SerialKills),
    'Insane Kills: ' + Num(R^.InsaneKills)], COLS3, WHITE);
  if R^.GimmeMore + R^.MastaKilla + R^.StopIt > 0 then
    Row(E, Slot, ['Gimme More: ' + Num(R^.GimmeMore), 'Masta Killa: ' + Num(R^.MastaKilla),
      'Stop It: ' + Num(R^.StopIt)], COLS3, WHITE);

  { the special weapons as !otherstats counts them: the throws, the stabs and the own nades have
    counters of their own, the rest are the weapons' entries (shots, and hits on enemies) }
  Frag := PMWeaponStat(R^, WSLOT_FRAG);
  Cluster := PMWeaponStat(R^, WSLOT_CLUSTER);
  M79 := PMWeaponStat(R^, WEP_M79);
  Law := PMWeaponStat(R^, WEP_LAW);
  Fists := PMWeaponStat(R^, WSLOT_FISTS);
  Saw := PMWeaponStat(R^, WEP_CHAINSAW);
  Flamer := PMWeaponStat(R^, WEP_FLAMER);
  M2 := PMWeaponStat(R^, WSLOT_M2);
  Section(E, Slot, 'Melee, Explosives & Heavy Arsenal', LINE_W);
  Row(E, Slot, ['Knife Throws: ' + Num(R^.KnifeThrows), Format('Knife Hits: %s (%s)', [Num(R^.KnifeThrowHits),
    Pct(R^.KnifeThrowHits, R^.KnifeThrows)]), 'Knife Stabs: ' + Num(R^.KnifeStabs)], COLS3, WHITE);
  if Cluster.Shots > 0 then
    Top := Format('Cluster hits: %s/%s', [Num(Cluster.Hits), Num(Cluster.Shots)])
  else
    Top := 'Self Nades: ' + Num(R^.NadeSelfHits);
  Row(E, Slot, ['Nades Thrown: ' + Num(Frag.Shots), 'Nade Hits: ' + Num(Frag.Hits), Top], COLS3, WHITE);
  { no percentage: one blast may hurt several players }
  Row(E, Slot, [Format('M79 hits: %s/%s', [Num(M79.Hits), Num(M79.Shots)]),
    Format('LAW hits: %s/%s', [Num(Law.Hits), Num(Law.Shots)]),
    'Fist Hurts: ' + Num(Fists.Hits)], COLS3, WHITE);
  if (Saw.Hits > 0) or (Saw.TimeUsed > 0) or (Flamer.Hits > 0) or (M2.Hits > 0) then
    Row(E, Slot, [Format('Saw: %s, %s hits', [FormatDurationShort(Saw.TimeUsed), Num(Saw.Hits)]),
      Format('Flamer hits: %s/%s', [Num(Flamer.Hits), Num(Flamer.Shots)]), 'M2 MG Hits: ' + Num(M2.Hits)], COLS3, WHITE);

  { the teamkills and the friendly hits: in a team mode with friendly fire, or when the record has
    such counters }
  if (TeamStyle and E.Match.FriendlyFire) or (R^.Teamkills > 0) or (R^.TeamkillDeaths > 0) or (R^.FriendlyHits > 0) or
     (R^.HitsByFriendly > 0) then
  begin
    Section(E, Slot, 'Teamplay & Friendly Incidents', LINE_W);
    Row(E, Slot, ['Teamkills: ' + Num(R^.Teamkills), 'Deaths by Team: ' + Num(R^.TeamkillDeaths),
      'TK Ratio: ' + RatioOrDash(R^.Teamkills, R^.TeamkillDeaths, 2)], COLS3, WHITE);
    Row(E, Slot, ['Friendly Hits: ' + Num(R^.FriendlyHits), 'Hit by Team: ' + Num(R^.HitsByFriendly),
      'Self Hits: ' + Num(R^.SelfHits)], COLS3, WHITE);
    if R^.FriendlyHitsHead + R^.FriendlyHitsBody + R^.FriendlyHitsLegs > 0 then
      Row(E, Slot, ['TK Head: ' + Num(R^.FriendlyHitsHead), 'TK Body: ' + Num(R^.FriendlyHitsBody),
        'TK Legs: ' + Num(R^.FriendlyHitsLegs)], COLS3, WHITE);
  end;

  Section(E, Slot, 'Time on this Map', LINE_W);
  Row(E, Slot, ['Played: ' + FormatDuration(R^.TimePlayed), 'Matches Played: ' + Num(R^.Matches),
    'Kills/h: ' + FloatStr(SafeDivD(R^.Kills * 3600.0, R^.TimePlayed), 1)], COLS3, WHITE);
  Row(E, Slot, ['First Played: ' + DateText(R^.FirstPlayed, 'dd.mm.yyyy hh:nn'),
    'Last Played: ' + DateText(R^.LastPlayed, 'dd.mm.yyyy hh:nn'),
    'Dmg/min: ' + RatioOrDash(R^.DamageDealt * 60.0, R^.TimePlayed, 1)], COLS3, WHITE);

  { the weapon with the most kills and the one held longest }
  TopW := -1;
  HeldW := -1;
  for k := 0 to High(R^.Weapons) do
  begin
    if (R^.Weapons[k].Kills > 0) and ((TopW < 0) or (R^.Weapons[k].Kills > R^.Weapons[TopW].Kills)) then
      TopW := k;
    if (R^.Weapons[k].TimeUsed > 0) and ((HeldW < 0) or (R^.Weapons[k].TimeUsed > R^.Weapons[HeldW].TimeUsed)) then
      HeldW := k;
  end;
  if TopW >= 0 then
    Top := Format('Most Kills: %s (%s)', [SlotShortName(R^.Weapons[TopW].Slot), Num(R^.Weapons[TopW].Kills)])
  else
    Top := 'Most Kills: -';
  if HeldW >= 0 then
    Held := Format('Most Held: %s (%s)', [SlotShortName(R^.Weapons[HeldW].Slot),
      FormatDurationShort(R^.Weapons[HeldW].TimeUsed)])
  else
    Held := 'Most Held: -';
  Section(E, Slot, 'Weapons on this Map', LINE_W);
  Row(E, Slot, [Top, Held, 'Weapons Used: ' + IntToStr(Length(R^.Weapons))], COLS3, WHITE);
  Footer(E, Slot, LINE_W);
  Out(E, Slot, 'Every weapon: !mapplayerweapstats  weapon against weapon: !mapplayermatchup  where: !playerheatmap',
    CLR_HINT);
end;

{ [Bridges]: the head of the range table of the weapons of a map }
procedure RangeHead(E: TZSEngine; Slot: LongInt);
begin
  Section(E, Slot, 'Range: hits measured from where the bullet was made (since 5.6)', LINE_W);
  Row(E, Slot, ['Weapon', 'LongHit', 'HitDist', 'HitAir', 'KillAir', 'Measured'], PM_RANGE_COLS, CLR_SUBHEADER);
end;

{ one weapon of the range table: the longest hit and the averages, - where nothing was measured (the air
  time of a flame or a grenade); Measured: the hits with a distance }
procedure RangeLine(E: TZSEngine; Slot, S: LongInt; Longest: Single; DistSum: Double; DistCount, HitAirTicks,
  HitAirCount, KillAirTicks, KillAirCount: Int64; Color: LongInt);
begin
  Row(E, Slot, [SlotName(S), MetersText(Longest), AvgMetersText(DistSum, DistCount), AvgAirText(HitAirTicks, HitAirCount),
    AvgAirText(KillAirTicks, KillAirCount), Num(DistCount)], PM_RANGE_COLS, Color);
end;

{ !mapplayerweapstats [map] [p]: the weapon table of !allweapons for one map - only the weapons the
  record has; Share is the weapon's share of the kills there }
procedure CmdMapPlayerWeapStats(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  MapName, Name: AnsiString;
  Idx, k: LongInt;
  R: PPlayerMapStats;
  Wp: TPMWeapon;
  Shots: Int64;
  Any: Boolean;
begin
  if not MatrixRecord(E, Slot, Rest, '!mapplayerweapstats', ByRank, MapName, Idx, R) then
    Exit;
  Name := E.DB.Profiles[Idx]^.ActiveName;
  Header(E, Slot, MatrixTitle('Map Weapons', Name, MapName), LINE_W);
  if Length(R^.Weapons) = 0 then
    Out(E, Slot, 'No weapon counted here yet.', CLR_OTHER_ROW)
  else
  begin
    Row(E, Slot, ['Weapon', 'Kills', 'Deaths', 'K/D', 'Shots', 'Hits', 'Acc%', 'HS%', 'DmgOut', 'Share', 'Time'], WEAPON_COLS,
      CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for k := 0 to High(R^.Weapons) do
    begin
      Wp := R^.Weapons[k];
      if (Wp.Slot < 0) or (Wp.Slot >= WSLOT_COUNT) then
        Continue;
      { a hit without a shot counted (a stab) is one as well, as in !allweapons }
      Shots := Max(Int64(Wp.Shots), Int64(Wp.Hits));
      Row(E, Slot, [SlotName(Wp.Slot), Num(Wp.Kills), Num(Wp.Deaths), KD(Wp.Kills, Wp.Deaths), WeaponShotsText(Wp.Slot, Shots),
        Num(Wp.Hits), WeaponAccText(Wp.Slot, Wp.Hits, Shots), WeaponHSText(Wp.Slot, Wp.Headshots, Wp.Hits), Dmg(Wp.Damage),
        ShareOrDash(Wp.Kills, R^.Kills), FormatDurationShort(Wp.TimeUsed)], WEAPON_COLS, CLR_SHOOTING);
    end;
  end;
  Section(E, Slot, 'Damage on this Map', LINE_W);
  DamageRows(E, Slot, R^.DamageDealt, R^.DamageReceived, R^.Kills, R^.Deaths, CLR_SHOOTING);
  { [Bridges]: how far the player's hits here flew, by weapon }
  Any := False;
  for k := 0 to High(R^.Weapons) do
  begin
    Wp := R^.Weapons[k];
    if (Wp.Slot < 0) or (Wp.Slot >= WSLOT_COUNT) or (Int64(Wp.HitDistCount) + Wp.KillAirCount = 0) then
      Continue;
    if not Any then
      RangeHead(E, Slot);
    Any := True;
    RangeLine(E, Slot, Wp.Slot, Wp.LongestHit, Wp.HitDistSum, Wp.HitDistCount, Wp.HitAirTicks, Wp.HitAirCount,
      Wp.KillAirTicks, Wp.KillAirCount, CLR_SHOOTING);
  end;
  Out(E, Slot, 'Share = of the kills here. Every map together: !allweapons; one weapon in detail: !wep <name>', CLR_HINT);
  Footer(E, Slot, LINE_W);
end;
