{ zs_engine_fight.inc - !lastfight: the fight events of the humans and the records of their deaths
  (part of zs_engine, runtime only). zs_fight keeps the data in TSlotExtra.Fight, so a join or a
  leave clears it; zs_cmd_fight.inc shows it. EvDamage, EvKill, HudEvent and EvTick call in here.
  7.12.0: the same records go to the fight log ([FightLog], zs_fightlog) when they close - also at a
  leave, at the new start of the tick counter and at the stop; the recorder runs for either of them. }

{ 7.12.0 (KL-11): the recorder runs for !lastfight or for the fight log; the command and the lines after
  a death stay with [LastFight] alone }
function FightRecorderOn(E: TZSEngine): Boolean;
begin
  Result := E.Cfg.LastFightEnabled or E.FightLogActive;
end;

{ the events of a slot are kept: a human, while the recorder runs }
function FightOn(E: TZSEngine; S: LongInt): Boolean;
begin
  Result := FightRecorderOn(E) and (S >= 1) and (S <= MAX_PLAYERS) and E.Live[S].Active and E.Live[S].Human;
end;

{ 7.12.0 (KL-10): the account of the player in slot S as the fight log names it - zs_players.profile_id of
  the account whose statistics count -, 0 for none: a bot, a player without an account yet or one who did
  not log in to his registered account. Two reads of the slot, no search: it runs for every new entry. }
function FightAccount(E: TZSEngine; S: LongInt): LongInt;
begin
  Result := 0;
  if (S >= 1) and (S <= MAX_PLAYERS) and E.Live[S].Human and E.Identity.Slots[S].InUse and
     E.Identity.Slots[S].StatsEnabled and (E.Identity.Slots[S].ProfileId > 0) then
    Result := E.Identity.Slots[S].ProfileId;
end;

{ the account has its final number (TFightQueue.Settle): with the shared database (Engine = mysql) an
  account made here has none until the database confirmed it (its SyncBase is set); an account that is
  gone keeps the number it had }
function FightConfirmed(Ctx: Pointer; Id: LongInt): Boolean;
var
  E: TZSEngine;
  Idx: LongInt;
begin
  E := TZSEngine(Ctx);
  Idx := E.DB.IndexOfId(Id);
  Result := not E.DB.Valid(Idx) or (E.DB.Profiles[Idx]^.SyncBase <> '');
end;

function TZSEngine.FightLogActive: Boolean;
begin
  { nothing takes the fights to the database while nothing is saved }
  Result := FlServerOn(Cfg) and not FReadOnly;
end;

{ a closed record that the gate wants goes to the list of the fight log, once }
procedure FightLogRecord(E: TZSEngine; var R: TLfRecord);
var
  Row: TFightRow;
begin
  if R.Logged or not E.FightLogActive or not FlWanted(R, E.Cfg.FightLogTeamKills, E.Cfg.FightLogOnlyCounted) then
    Exit;
  R.Logged := True;
  FlPack(R, E.Cfg.SourceCodepage, E.Cfg.LastFightBeforeSeconds, E.Cfg.LastFightAfterSeconds, Row);
  { the shared database may still give an account of it another number: it waits for them (Settle) }
  E.FightQueue.Add(Row, E.SqlState <> nil, MonoMs);
end;

{ the accounts FirstId to LastId become NewId in the rings, the records and the list of the fight log (NewId -1: each
  keeps its number, negative) }
procedure FightRenumberAll(E: TZSEngine; FirstId, LastId, NewId: LongInt);
var
  S: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
    LfRenumber(E.Extra[S].Fight, FirstId, LastId, NewId);
  E.FightQueue.Renumber(FirstId, LastId, NewId);
end;

procedure TZSEngine.FightLogRenumber(OldId, NewId: LongInt);
begin
  if (OldId <= 0) or (OldId = NewId) then
    Exit;
  FightRenumberAll(Self, OldId, OldId, Max(0, NewId));
end;

procedure FightCloseAll(E: TZSEngine); forward;

procedure TZSEngine.FightLogOp(Kind, A, B: LongInt);
begin
  case Kind of
    FLOP_MERGE:
      begin
        if (A <= 0) or (B <= 0) or (A = B) then
          Exit;
        FightRenumberAll(Self, A, A, B);
        if FlOpsOn(Cfg) then
          FightQueue.AddOp(FLOP_MERGE, A, A, B);
      end;
    FLOP_DETACH:
      begin
        if (A <= 0) or (B < A) then
          Exit;
        { -1: the numbers stay, negative, in the open records and the list (RunAccounts keeps them so in the table) }
        FightRenumberAll(Self, A, B, -1);
        if FlOpsOn(Cfg) then
          FightQueue.AddOp(FLOP_DETACH, A, B, 0);
      end;
    FLOP_RESET:
      if FlOpsOn(Cfg) then
      begin
        { the deaths still open belong to the time before the reset: closed now, they take numbers below it and go
          with it }
        FightCloseAll(Self);
        FightQueue.AddOp(FLOP_RESET, 0, 0, 0);
      end;
  end;
end;

{ /zs_status: the line of the fight log }
function FightLogStatusText(E: TZSEngine): AnsiString;
var
  S: TFightStatus;
begin
  if not E.Cfg.MySQLEnabled then
    Exit('[FightLog] Enabled, but off: it needs the website''s database ([MySQL] Engine = mirror, or mysql / ' +
      'mysql-primary with WebsiteTables = 1)');
  if not E.FightLogActive then
    Exit('[FightLog] Enabled, but off on a [Climb] server that does not count fights');
  S := E.FightQueue.Status;
  if not S.Known then
    Result := Format('[FightLog] on: %d fight(s) waiting, the database not read yet', [S.Waiting])
  else
  begin
    Result := Format('[FightLog] %d fights, %s MB of %d MB, kept %d days', [S.Fights,
      FloatStr((S.Bytes + S.Fights * FL_ROW_COST) / 1048576, 1), E.Cfg.FightLogMaxSizeMB, E.Cfg.FightLogKeepDays]);
    if S.OldestAt > 0 then
      Result := Result + ', oldest ' + FormatDateTime('yyyy-mm-dd', S.OldestAt);
    Result := Result + Format(', waiting %d, lost %d', [S.Waiting, S.Lost]);
  end;
  if S.Held > 0 then
    Result := Result + Format(' (%d wait for an account)', [S.Held]);
  if S.LostRun > 0 then
    Result := Result + Format('; lost in this run: %d', [S.LostRun]);
end;

{ 7.14.0 (CMD-ZS-15): /zs_fightbudget - the fights against both limits (by size from 70% of MaxSizeMB, by age after
  KeepDays): the one nearer to its end trims first; and whether trimming works }
procedure FightBudgetLines(E: TZSEngine; Slot: LongInt);
var
  S: TFightStatus;
  Size, Budget: Double;
  Age: LongInt;
  Bound: AnsiString;
begin
  if not E.Cfg.FightLogEnabled or not E.Cfg.MySQLEnabled or not E.FightLogActive then
  begin
    E.Say(Slot, 'The fight log is off here ([FightLog] Enabled, the website''s database, fights counted).', CLR_WARN);
    Exit;
  end;
  S := E.FightQueue.Status;
  if not S.Known then
  begin
    E.Say(Slot, Format('Fight log: %d waiting, the database not read yet - try again in a minute.', [S.Waiting]), CLR_HINT);
    Exit;
  end;
  Size := (S.Bytes + S.Fights * FL_ROW_COST) / 1048576;
  Budget := E.Cfg.FightLogMaxSizeMB * FL_BUDGET_SHARE;
  Age := 0;
  if S.OldestAt > 0 then
    Age := Max(0, Trunc(Now - S.OldestAt));
  if SafeDivD(Size, Budget) >= SafeDivD(Age, E.Cfg.FightLogKeepDays) then
    Bound := 'size'
  else
    Bound := 'age';
  E.Say(Slot, Format('Fights %d | size %s of %s MB | age %d of %d days | trims first: %s', [S.Fights, FloatStr(Size, 1),
    FloatStr(Budget, 1), Age, E.Cfg.FightLogKeepDays, Bound]), CLR_HINT);
  if E.Cfg.FightLogPaused then
    E.Say(Slot, 'Trimming is paused: a value of [FightLog] is wrong (' + E.Cfg.LimitErrors + ').', CLR_WARN)
  else
    E.Say(Slot, Format('Trimming works | waiting %d | lost %d (this run %d)', [S.Waiting, S.Lost, S.LostRun]), CLR_GOOD);
end;

{ a weapon number as the events keep it: -1 for anything that is none }
function FightWeapon(W: LongInt): LongInt;
begin
  if (W < 0) or (W > 255) then
    Result := WEP_WORLD
  else
    Result := W;
end;

{ Where the shot of a hit came from, never from where the players stand: Dist = pixels from where
  it was fired to where it hit (as for the kill distance), Flight = seconds in the air, -1 when not
  known. The shot main.pas saw - a human's ammunition went down, with his position - gives the
  distance, and the flight follows from it. A shot nobody saw (bots report no shots, the stationary
  gun is not followed) is worked out from the bullet (Est, LfBulletFlight): its velocity at the hit
  and the shooter's own velocity, which went into it at the shot - a dead shooter's body says
  nothing of that; no flight then for what does not fly straight (explosions, a thrown knife).
  Nothing for a blade, a hit of his own or no weapon, and never a flight for a flame. }
procedure FightShot(E: TZSEngine; var Ev: TZSEvent; S, W, Tick: LongInt; out Dist, Flight: Single; out Est: Boolean);
var
  HX, HY, BVX, BVY, SX, SY, SVX, SVY, Ticks: Single;
  Bullet: Boolean;
begin
  Dist := -1;
  Flight := -1;
  Est := False;
  if (S = Ev.Slot2) or IsMeleeWeapon(W) or (W = WEP_WORLD) then
    Exit;
  Bullet := Ev.I[2] and EF_BULLET <> 0;
  if Bullet then
  begin
    HX := Ev.F[2];
    HY := Ev.F[3];
    BVX := Ev.F[4];
    BVY := Ev.F[5];
  end
  else
  begin
    HX := Ev.F[6];
    HY := Ev.F[7];
    BVX := 0;
    BVY := 0;
  end;
  { [Bridges]: the bullet itself says where and when it was fired (its Initial and StartUpTime), the
    numbers of the server's own kill message - for every weapon and every shooter, bots too; no
    flight for a flame }
  if Ev.I[2] and EF_ORIGIN <> 0 then
  begin
    Dist := Hypot(HX - Ev.F[13], HY - Ev.F[14]);
    if (W <> WEP_FLAMER) and (Tick >= Ev.I[4]) and (Tick - Ev.I[4] <= MAX_FLIGHT_TICKS) then
      Flight := (Tick - Ev.I[4]) / TICKS_PER_SECOND;
    Exit;
  end;
  if LiveFindShot(E.Live[S], W, Tick, HX, HY, BVX, BVY, SX, SY) then
  begin
    Dist := Hypot(HX - SX, HY - SY);
    if LfStraightFlight(W) then
      Flight := LfFlightSeconds(W, Dist);
    Exit;
  end;
  if not Bullet then
    Exit;
  SVX := 0;
  SVY := 0;
  if Ev.I[2] and EF_A_ALIVE <> 0 then
  begin
    SVX := Ev.F[11];
    SVY := Ev.F[12];
  end;
  if LfBulletFlight(W, BVX, BVY, SVX, SVY, Dist, Ticks) then
  begin
    Flight := Ticks / TICKS_PER_SECOND;
    Est := True;
  end;
end;

function FightEntry(Kind, Other, OtherId, W, Tick, Flags: LongInt; Dmg: Single; Zone: LongInt; Health, Dist, Flight,
  Speed: Single; Est: Boolean; const Name: AnsiString): TLfEvent;
begin
  Result := Default(TLfEvent);
  Result.Tick := Tick;
  Result.LastTick := Tick;
  Result.Kind := Kind;
  Result.Other := Other;
  Result.OtherId := OtherId;
  Result.Count := 1;
  Result.Weapon := FightWeapon(W);
  Result.Flags := Flags;
  Result.LastZone := -1;
  if (Zone >= 0) and (Zone <= 3) then
  begin
    Result.Zones[Zone] := 1;
    Result.LastZone := Zone;
  end;
  Result.Damage := Dmg;
  if Health > 0 then
    Result.Health := Health;
  Result.Dist := Dist;
  if Est then
    Result.Flags := Result.Flags or LFF_DIST_EST;
  Result.Flight := Flight;
  Result.Speed := Speed;
  Result.Text := Name;
end;

{ EvDamage: a hit, Dmg at most the health that was left, Zone as EvDamage told it. The one who was
  hit gets a line "hit you", the shooter "you hit"; the hits of one burst are one line. Both lines
  get the same distance, flight and speed - the speed of the one who was hit, from his velocity at
  the hit (main.pas sends it) -, worked out only for a new line. }
procedure LastFightHit(E: TZSEngine; var Ev: TZSEvent; Dmg: Single; Zone: LongInt);
var
  S, V, W, Tick, Base, Mine: LongInt;
  Take, Deal, Measured, Est: Boolean;
  Dist, Flight, Speed: Single;
  P: PLfEvent;
  N: TLfEvent;
begin
  S := Ev.Slot;
  V := Ev.Slot2;
  Take := FightOn(E, V);
  Deal := (S <> V) and FightOn(E, S);
  if not Take and not Deal then
    Exit;
  W := FightWeapon(Ev.I[1]);
  Tick := E.GameTick;
  { zones only for the bullets whose zone can be told }
  if not ZoneClassifiableStyle(W) then
    Zone := -1;
  Base := 0;
  if Ev.F[1] > 0 then
    Base := Base or LFF_VEST;
  if (Zone >= HZ_HEAD) and (Zone <= HZ_LEGS) and not WeaponHasDistinctZones(W) and (Ev.I[2] and EF_ZONE = 0) then
    Base := Base or LFF_ZONE_EST;
  if S = V then
    Base := Base or LFF_SELF
  else
  begin
    if E.TeamGame and (E.Live[S].Team = E.Live[V].Team) then
      Base := Base or LFF_MATE;
    { the shooter was dead: his bullet was still flying }
    if Ev.I[2] and EF_A_ALIVE = 0 then
      Base := Base or LFF_AFTER;
  end;
  Measured := False;
  Dist := -1;
  Flight := -1;
  Est := False;
  Speed := Hypot(Ev.F[9], Ev.F[10]) * TICKS_PER_SECOND / PIXELS_PER_METER;
  if IsNan(Speed) or IsInfinite(Speed) then
    Speed := -1;
  if Take then
  begin
    Mine := Base;
    if not E.Live[S].Human then
      Mine := Mine or LFF_BOT;
    P := LfBurst(E.Extra[V].Fight, LFE_TAKEN, S, W, Tick, Mine and LFF_AFTER);
    if P <> nil then
      LfAddHit(P, Tick, Dmg, Zone, Mine)
    else
    begin
      FightShot(E, Ev, S, W, Tick, Dist, Flight, Est);
      Measured := True;
      N := FightEntry(LFE_TAKEN, S, FightAccount(E, S), W, Tick, Mine, Dmg, Zone, Ev.F[8], Dist, Flight, Speed, Est,
        E.Live[S].Name);
      LfAppend(E.Extra[V].Fight, N);
    end;
  end;
  if Deal then
  begin
    Mine := Base;
    if not E.Live[V].Human then
      Mine := Mine or LFF_BOT;
    P := LfBurst(E.Extra[S].Fight, LFE_DEALT, V, W, Tick, Mine and LFF_AFTER);
    if P <> nil then
      LfAddHit(P, Tick, Dmg, Zone, Mine)
    else
    begin
      if not Measured then
        FightShot(E, Ev, S, W, Tick, Dist, Flight, Est);
      N := FightEntry(LFE_DEALT, V, FightAccount(E, V), W, Tick, Mine, Dmg, Zone, Ev.F[8], Dist, Flight, Speed, Est,
        E.Live[V].Name);
      LfAppend(E.Extra[S].Fight, N);
    end;
  end;
end;

{ The players who get an assist for this death, by the rule of KillEnemy: the enemies of the victim
  other than the killer whose damage in his life reached AssistMinDamagePercent of the health within
  AssistSeconds - between humans with accounts, while the statistics count. Bit (slot - 1). }
function FightAssists(E: TZSEngine; K, V: LongInt): LongWord;
var
  A: LongInt;
  Need: Double;
begin
  Result := 0;
  if not (E.Live[K].Human and E.Live[V].Human and E.StatsOn and E.DB.Valid(E.Identity.StatsIndex(K)) and
     E.DB.Valid(E.Identity.StatsIndex(V))) then
    Exit;
  Need := E.Cfg.AssistMinDamagePercent / 100 * E.EffectiveMaxHealth;
  for A := 1 to MAX_PLAYERS do
    if (A <> K) and (A <> V) and E.Live[A].Active and E.Live[A].Human and LiveIsEnemy(E.Live, A, V, E.TeamGame) and
       (E.Live[A].Pair[V].LastDamageTick > 0) and
       (Int64(E.GameTick) - E.Live[A].Pair[V].LastDamageTick <= Round(E.Cfg.AssistSeconds * TICKS_PER_SECOND)) and
       (E.Live[A].Pair[V].DamageThisLife >= Need) and E.DB.Valid(E.Identity.StatsIndex(A)) then
      Result := Result or (LongWord(1) shl (A - 1));
end;

{ 7.12.0 (KL-10): the players of the assist bits of a record by account and name, while they are on the
  server: all of them counted, the first LF_ASSISTS kept }
procedure FightAssistList(E: TZSEngine; var R: TLfRecord);
var
  A: LongInt;
begin
  R.AssistCount := 0;
  for A := 1 to MAX_PLAYERS do
    if R.Assists and (LongWord(1) shl (A - 1)) <> 0 then
    begin
      if R.AssistCount < LF_ASSISTS then
      begin
        R.AssistIds[R.AssistCount] := FightAccount(E, A);
        R.AssistNames[R.AssistCount] := E.Live[A].Name;
      end;
      Inc(R.AssistCount);
    end;
end;

{ 7.12.0 (KL-10): KillEnemy and KillTeammate, right after the points: what the victim lost and the killer
  won (a teamkill: his penalty, negative), into the record the death opened a moment ago }
procedure FightPoints(E: TZSEngine; V, Lost, Gained: LongInt);
var
  R: PLfRecord;
begin
  if (V < 1) or (V > MAX_PLAYERS) then
    Exit;
  R := LfOpenRecord(E.Extra[V].Fight);
  if (R <> nil) and (R^.DeathTick = E.GameTick) then
  begin
    R^.Lost := Lost;
    R^.Gained := Gained;
  end;
end;

{ The seconds after a death are over, or the player is back in the game: the record takes its
  events (up to NowTick), goes to the fight log when [FightLog] wants it, and with [LastFight]
  DeathSummary the player gets one or two lines about it - through the paced output like any answer.
  Nothing for a spectator: he has left the game. Quiet (7.12.0): the record closes without the lines - the
  player leaves, the tick counter starts again, the server stops (KL-12). }
procedure FightCloseAt(E: TZSEngine; S, NowTick: LongInt; Quiet: Boolean);
var
  F: PLfSlot;
  R: PLfRecord;
  L1, L2: AnsiString;
begin
  if (S < 1) or (S > MAX_PLAYERS) then
    Exit;
  F := @E.Extra[S].Fight;
  R := LfOpenRecord(F^);
  if R = nil then
    Exit;
  R^.CloseTick := LfWindowEnd(R^, E.Live[S].SpawnTick, NowTick);
  LfCollect(F^, R^, R^.CloseTick);
  R^.Closed := True;
  FightLogRecord(E, R^);
  if Quiet or R^.Silent or not E.Cfg.LastFightEnabled or not E.Cfg.LastFightSummary or not E.Live[S].Active or
     not E.Live[S].Human or (E.Live[S].Team = TEAM_SPEC) then
    Exit;
  LfSummary(R^, E.Cfg.LastFightBeforeSeconds, L1, L2);
  E.Say(S, L1, CLR_BAD);
  if L2 <> '' then
    E.Say(S, L2, CLR_COMBAT);
end;

procedure FightClose(E: TZSEngine; S: LongInt);
begin
  FightCloseAt(E, S, E.GameTick, False);
end;

{ the stop: every record still open, without lines (KL-12) }
procedure FightCloseAll(E: TZSEngine);
var
  S: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
    FightCloseAt(E, S, E.GameTick, True);
end;

{ EvKill, before the kill is counted, while the hits of the life are still known: the kill for the
  killer, a record of the death for the one who died. The server's own kills (the end of a survival
  round, a team change) are no deaths and leave nothing. }
procedure LastFightKill(E: TZSEngine; var Ev: TZSEvent; ServerKill: Boolean);
var
  K, V, W, Tick: LongInt;
  KValid: Boolean;
  P: PLfEvent;
  R: PLfRecord;
  F: PLfSlot;
  N: TLfEvent;
begin
  if ServerKill or not FightRecorderOn(E) then
    Exit;
  K := Ev.Slot;
  V := Ev.Slot2;
  W := FightWeapon(Ev.I[1]);
  Tick := E.GameTick;
  KValid := E.SlotValid(K);
  if KValid and (K <> V) and FightOn(E, K) then
  begin
    N := Default(TLfEvent);
    N.Tick := Tick;
    N.LastTick := Tick;
    N.Kind := LFE_KILL;
    N.Other := V;
    N.Count := 1;
    N.Weapon := W;
    N.LastZone := -1;
    N.Dist := -1;
    N.Flight := -1;
    N.Speed := -1;
    N.Text := E.Live[V].Name;
    N.OtherId := FightAccount(E, V);
    if Ev.I[2] and EF_A_ALIVE = 0 then
      N.Flags := N.Flags or LFF_AFTER;
    if not E.Live[V].Human then
      N.Flags := N.Flags or LFF_BOT;
    if E.TeamGame and (E.Live[K].Team = E.Live[V].Team) then
      N.Flags := N.Flags or LFF_MATE;
    { the hit that did it: his last hit on the victim a moment ago }
    P := LfLatest(E.Extra[K].Fight, LFE_DEALT, V, Tick - 2);
    if P <> nil then
    begin
      P^.Flags := P^.Flags or LFF_LETHAL;
      N.Dist := P^.Dist;
      N.Flight := P^.Flight;
      N.Speed := P^.Speed;
      N.LastZone := P^.LastZone;
      N.Flags := N.Flags or (P^.Flags and (LFF_DIST_EST or LFF_ZONE_EST));
    end;
    LfAppend(E.Extra[K].Fight, N);
  end;

  if not FightOn(E, V) or (E.Live[V].Team = TEAM_SPEC) then
    Exit;
  F := @E.Extra[V].Fight;
  { a death in the seconds after the last one (a quick respawn): that one is complete now }
  if LfOpenRecord(F^) <> nil then
    FightClose(E, V);
  R := LfNewRecord(F^);
  R^.DeathTick := Tick;
  if (E.Live[V].SpawnTick > 0) and (E.Live[V].SpawnTick <= Tick) then
    R^.LifeTick := E.Live[V].SpawnTick;
  R^.FromTick := Max(Tick - E.Cfg.LastFightBeforeSeconds * TICKS_PER_SECOND, R^.LifeTick);
  R^.EndTick := Tick + E.Cfg.LastFightAfterSeconds * TICKS_PER_SECOND;
  R^.When := Now;
  R^.StatsOn := E.StatsOn;
  R^.MapName := E.Match.MapName;
  R^.KillerWeapon := W;
  R^.VictimId := FightAccount(E, V);
  R^.VictimName := E.Live[V].Name;
  R^.Silent := not E.Cfg.LastFightEnabled;
  if K = V then
  begin
    { his own weapon, or nothing of anybody: a fall, a deadly polygon, the kill command, a script }
    if W = WEP_WORLD then
      R^.Kind := LFD_WORLD
    else
    begin
      R^.Kind := LFD_SELF;
      R^.Killer := V;
      R^.KillerName := E.Live[V].Name;
    end;
  end
  else if not KValid then
  begin
    { the killer left the server in that moment: the last hit of that slot a moment ago says who }
    R^.Kind := LFD_LEFT;
    if (K >= 1) and (K <= MAX_PLAYERS) then
    begin
      P := LfLatest(F^, LFE_TAKEN, K, Tick - 2);
      if P <> nil then
      begin
        R^.Killer := K;
        R^.KillerName := P^.Text;
        { 7.12.0: his account and whether he was a bot, as the entry of the hit kept them }
        R^.KillerId := P^.OtherId;
        R^.KillerBot := P^.Flags and LFF_BOT <> 0;
      end;
    end;
  end
  else
  begin
    R^.Killer := K;
    R^.KillerName := E.Live[K].Name;
    R^.KillerId := FightAccount(E, K);
    R^.KillerBot := not E.Live[K].Human;
    if E.TeamGame and (E.Live[K].Team = E.Live[V].Team) then
    begin
      R^.Kind := LFD_TEAM;
      R^.KillerFlags := LFF_MATE;
    end
    else
    begin
      R^.Kind := LFD_ENEMY;
      R^.Assists := FightAssists(E, K, V);
      FightAssistList(E, R^);
    end;
    if Ev.I[2] and EF_A_ALIVE = 0 then
      R^.KillerFlags := R^.KillerFlags or LFF_AFTER;
    if not E.Live[K].Human then
      R^.KillerFlags := R^.KillerFlags or LFF_BOT;
    { the rule of KillEnemy and KillTeammate: two humans with accounts while the statistics count }
    R^.Counted := E.Live[K].Human and E.Live[V].Human and R^.StatsOn and E.DB.Valid(E.Identity.StatsIndex(K)) and
      E.DB.Valid(E.Identity.StatsIndex(V));
  end;
  { the hit that killed him }
  if R^.Killer > 0 then
  begin
    P := LfLatest(F^, LFE_TAKEN, R^.Killer, Tick - 2);
    if P <> nil then
      P^.Flags := P^.Flags or LFF_LETHAL;
  end;
end;

{ HudEvent: a note of the player's HUD - points, an assist, a feat }
procedure LastFightNote(E: TZSEngine; Slot: LongInt; const Text: AnsiString);
var
  N: TLfEvent;
begin
  if (Text = '') or not FightOn(E, Slot) then
    Exit;
  N := Default(TLfEvent);
  N.Tick := E.GameTick;
  N.LastTick := N.Tick;
  N.Kind := LFE_NOTE;
  N.Count := 1;
  N.Weapon := WEP_WORLD;
  N.LastZone := -1;
  N.Dist := -1;
  N.Flight := -1;
  N.Speed := -1;
  N.Points := LfNotePoints(Text);
  N.Text := Text;
  LfAppend(E.Extra[Slot].Fight, N);
end;

{ EvTick, once a second: the records whose seconds after the death are over, or whose player is
  back; also when [LastFight] was switched off in between, so no record stays open }
procedure LastFightSecond(E: TZSEngine);
var
  S: LongInt;
  R: PLfRecord;
begin
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and (E.Extra[S].Fight.Deaths > 0) then
    begin
      R := LfOpenRecord(E.Extra[S].Fight);
      if (R <> nil) and ((E.GameTick >= R^.EndTick) or (E.Live[S].SpawnTick > R^.DeathTick)) then
        FightClose(E, S);
    end;
  { 7.12.0: the fights of the log that wait for an account of the shared database (Engine = mysql) }
  if (E.SqlState <> nil) and (E.FightQueue.Count > 0) then
    E.FightQueue.Settle(MonoMs, @FightConfirmed, E);
end;
