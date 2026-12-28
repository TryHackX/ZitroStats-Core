{ zs_engine_balance.inc - team balance (part of zs_engine)

  The balance judges teams by the strength of their players, not by the score of the map:

  - strength   the player's long-term rating (MMR by default) pulled towards the median of the
               server while it rests on few matches, plus how the player does on this map
               (Method = blend), only one of the two (global, map);
  - joins      main.pas asks TeamJoinAdvice from the game thread before a player enters a team;
               the answer comes from a snapshot the engine refreshes, never from the engine state;
  - checks     every CheckSeconds; a team that stays above Threshold for SustainSeconds, or
               numbers further apart than MaxCountDiff for LeaveGraceSeconds, get one correction:
               a volunteer first, then the move or swap with the best result, carried out when the
               player dies next (in survival only while dead); once half of a swap is done the other
               half follows at once, and uneven numbers are fixed even when only protected players
               can go (only a hard rule keeps a player);
  - memory     locks, immunity and form belong to the account and survive leaving the server for
               RejoinMemoryMinutes, so rejoining or going to the spectators changes nothing. }

const
  BK_NONE = 0;
  BK_AUTO = 1;         { a correction of the balance }
  BK_VOLUNTEER = 2;    { !switch }
  BK_ADMIN = 3;        { /bal, /move, /swap, /mix }
  BK_JOIN = 4;         { !join of a spectator }
  BK_REVIEW = 5;       { a join placed again once the player's account was known }
  BK_START = 6;        { the start of a map }
  BK_MIX = 7;          { the start of a map with MapStart = mix }
  BAL_MIX_TRIES = 40;  { line-ups a mix tries }

  BAL_MOVE_TIMEOUT = 3 * TICKS_PER_SECOND;     { a move main.pas did not answer is forgotten }
  BAL_EXPECT_TICKS = 3 * TICKS_PER_SECOND;     { how long an announced join is waited for }
  BAL_SAMPLE_TICKS = 10 * TICKS_PER_SECOND;    { predictions of the running match }
  BAL_REFERENCE_TICKS = 300 * TICKS_PER_SECOND;
  BAL_SWITCH_GAP = 60 * TICKS_PER_SECOND;      { between two !switch of one player }
  BAL_HISTORY_MAX = 400;
  BAL_NEVER = -1000000000;

function BalTeamIndexOf(const TeamNo: TBalTeamNos; TeamCount, Team: LongInt): LongInt;
var
  t: LongInt;
begin
  Result := -1;
  for t := 0 to TeamCount - 1 do
    if TeamNo[t] = Team then
      Exit(t);
end;

procedure SortDoubles(var A: array of Double; L, R: LongInt);
var
  i, j: LongInt;
  P, T: Double;
begin
  while L < R do
  begin
    i := L;
    j := R;
    P := A[(L + R) div 2];
    repeat
      while A[i] < P do
        Inc(i);
      while A[j] > P do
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
    if j - L < R - i then
    begin
      if L < j then
        SortDoubles(A, L, j);
      L := i;
    end
    else
    begin
      if i < R then
        SortDoubles(A, i, R);
      R := j;
    end;
  end;
end;

function PercentText(V: Double): AnsiString;
begin
  Result := IntToStr(Round(V * 100)) + '%';
end;

{ ---------------- state ---------------- }

procedure TZSEngine.BalResetSlot(S: LongInt);
begin
  if (S < 1) or (S > MAX_PLAYERS) then
    Exit;
  Finalize(Bal.Slots[S]);
  FillChar(Bal.Slots[S], SizeOf(TBalSlot), 0);
  Bal.Slots[S].FormSince := GameTick;
  Bal.Slots[S].TeamSince := GameTick;
  Bal.Slots[S].ImmuneUntil := BAL_NEVER;
  Bal.Slots[S].LockUntil := BAL_NEVER;
end;

procedure TZSEngine.BalInit;
var
  S: LongInt;
begin
  Bal.Paused := False;
  for S := 1 to MAX_PLAYERS do
    BalResetSlot(S);
  Bal.Memory := nil;
  Bal.Expected := nil;
  Bal.Pending.Active := False;
  Bal.SeenId := 0;
  Bal.ChanceSince := 0;
  Bal.CountSince := 0;
  Bal.LastMoveTick := BAL_NEVER;
  Bal.LastCheckTick := BAL_NEVER;
  Bal.MovesThisMap := 0;
  Bal.RequestUntil := 0;
  Bal.RequestDone := False;
  Bal.MapStartTick := 0;
  Bal.Median := 1500;
  Bal.BotStrength := 1400;
  Bal.RefDone := False;
  Bal.RefTick := BAL_NEVER;
  Bal.PredSum := 0;
  Bal.PredCount := 0;
  Bal.PredTick := BAL_NEVER;
  Bal.LogNext := 0;
  Bal.History := nil;
  Bal.HistoryCount := 0;
  Bal.HistoryNext := 0;
  Bal.FitCount := 0;
  Bal.FitSize := 1.5;
  Bal.FitDouble := 400;
  Bal.FitBrier := 0.25;
  Bal.Dirty := True;
  InitCriticalSection(FBalLock);
  FBalSnap.Valid := False;
  FJoinReqs := nil;
  FJoinReqId := 0;
end;

function BalKindText(Kind: LongInt): AnsiString;
begin
  case Kind of
    BK_AUTO: Result := 'balance';
    BK_VOLUNTEER: Result := 'volunteer';
    BK_ADMIN: Result := 'admin';
    BK_JOIN: Result := 'join';
    BK_REVIEW: Result := 'join review';
    BK_START: Result := 'map start';
    BK_MIX: Result := 'map start mix';
    else Result := 'other';
  end;
end;

procedure TZSEngine.BalNote(const Text: AnsiString);
begin
  Bal.Log[Bal.LogNext] := FormatDateTime('hh:nn:ss', Now) + '  ' + Text;
  Bal.LogNext := (Bal.LogNext + 1) mod Length(Bal.Log);
  AppendLog('teambalance.log', Text);
end;

function TZSEngine.BalanceActive: Boolean;
begin
  Result := Cfg.BalanceEnabled and not Bal.Paused and FReady and Match.Active and TeamGame;
end;

function TZSEngine.BalTeams(out TeamNo: TBalTeamNos): LongInt;
var
  S, T, n, Highest: LongInt;
begin
  TeamNo[0] := TEAM_ALPHA;
  TeamNo[1] := TEAM_BRAVO;
  TeamNo[2] := TEAM_CHARLIE;
  TeamNo[3] := TEAM_DELTA;
  Result := 2;
  if Match.GameStyle <> GS_TM then
    Exit;
  if Cfg.BalanceTeammatchTeams >= 2 then
    Exit(Cfg.BalanceTeammatchTeams);
  { the teams in use, at least Alpha and Bravo; Charlie and Delta from two players on: one player
    alone in a team nobody else plays for would make the balance move others into it }
  Highest := TEAM_BRAVO;
  for T := TEAM_CHARLIE to TEAM_DELTA do
  begin
    n := 0;
    for S := 1 to MAX_PLAYERS do
      if Live[S].Active and (Live[S].Team = T) and (Live[S].Human or Cfg.BalanceCountBots) then
        Inc(n);
    if n >= 2 then
      Highest := T;
  end;
  Result := Highest;
end;

function TZSEngine.BalSizeImpact: Double;
begin
  if Cfg.BalanceAutoTune and (Bal.FitCount >= 50) then
    Result := Bal.FitSize
  else
    Result := Cfg.BalanceSizeImpact;
end;

function TZSEngine.BalSkillPerDouble: Double;
begin
  if Cfg.BalanceAutoTune and (Bal.FitCount >= 50) then
    Result := Bal.FitDouble
  else
    Result := Cfg.BalanceSkillPerDouble;
end;

{ the side advantage of the map, from its Alpha and Bravo wins; five even matches are added so a
  short history says little }
function TZSEngine.BalAlphaBias: Double;
var
  M, A, B: LongInt;
  P: Double;
begin
  Result := 1;
  M := Match.MapIndex;
  if not Cfg.BalanceUseMapBias or (M < 0) or (M >= DB.MapCount) then
    Exit;
  A := DB.Maps[M].AlphaWins;
  B := DB.Maps[M].BravoWins;
  if A + B < 10 then
    Exit;
  P := EnsureRange((A + 5) / (A + B + 10), 0.35, 0.65);
  Result := P / (1 - P);
end;

function TZSEngine.BalParamsFor(TeamCount: LongInt): TBalParams;
var
  t: LongInt;
begin
  Result.SizeImpact := BalSizeImpact;
  for t := 0 to BAL_MAX_TEAMS - 1 do
    Result.Bias[t] := 1;
  if TeamCount = 2 then
    Result.Bias[0] := BalAlphaBias;
end;

{ ---------------- strength ---------------- }

{ a rating on the MMR scale; Games tells how much it rests on }
function TZSEngine.BalSkill(const P: TPlayerProfile; Family: LongInt; out Games: LongInt): Double;
var
  Method: AnsiString;
  Lo, Hi, Mid, n: LongInt;
  Scale: Double;
begin
  Method := LowerCase(Trim(Cfg.BalanceSkill));
  if Method = 'glicko2' then
  begin
    Games := P.Glicko[Family].Games;
    Result := P.Glicko[Family].R;
  end
  else if Method = 'openskill' then
  begin
    Games := P.OpenSkill[Family].Games;
    { beta is the skill gap of a 76% favourite, 200 points on the Elo scale }
    Scale := 200 / Max(0.1, Cfg.OSBeta);
    Result := 1500 + (P.OpenSkill[Family].Mu - Cfg.OSMu) * Scale;
  end
  else if Method = 'points' then
  begin
    Games := P.Wins + P.Loses;
    n := Length(Bal.RefPoints);
    if n = 0 then
      Exit(1500);
    { the place among the active accounts, as a normal distribution around 1500 }
    Lo := 0;
    Hi := n;
    while Lo < Hi do
    begin
      Mid := (Lo + Hi) div 2;
      if Bal.RefPoints[Mid] < P.Points then
        Lo := Mid + 1
      else
        Hi := Mid;
    end;
    Result := 1500 + 200 * EnsureRange(NormalQuantile((Lo + 0.5) / (n + 1)), -3.0, 3.0);
  end
  else
  begin
    Games := P.Mmr[Family].Games;
    Result := P.Mmr[Family].R;
    if Result <= 0 then
      Result := DB.MmrStart;
  end;
end;

procedure TZSEngine.BalEnsureReference;
var
  Vals: array of Double;
  i, n, Games, Family: LongInt;
  Points: Boolean;
  P: PPlayerProfile;
  Cutoff, V: Double;
begin
  if Bal.RefDone and (GameTick >= Bal.RefTick) and
     (Int64(GameTick) - Bal.RefTick < BAL_REFERENCE_TICKS) then
    Exit;
  Family := CurrentFamily;
  Cutoff := Now - 30;
  Points := SameText(Trim(Cfg.BalanceSkill), 'points');
  SetLength(Vals, DB.ProfileCount);
  n := 0;
  for i := 0 to DB.ProfileCount - 1 do
  begin
    P := DB.Profiles[i];
    if (P = nil) or (P^.LastPlayedTime < Cutoff) then
      Continue;
    if Points then
      V := P^.Points
    else
    begin
      V := BalSkill(P^, Family, Games);
      if Games <= 0 then
        Continue;
    end;
    Vals[n] := V;
    Inc(n);
  end;
  SetLength(Vals, n);
  if n > 1 then
    SortDoubles(Vals, 0, n - 1);
  if Points then
    Bal.RefPoints := Vals
  else
    Bal.RefPoints := nil;
  if Points or (n = 0) then
  begin
    Bal.Median := 1500;
    Bal.BotStrength := 1500 + 200 * EnsureRange(NormalQuantile(Cfg.BalanceBotSkill / 100), -3.0, 3.0);
  end
  else
  begin
    if n mod 2 = 1 then
      Bal.Median := Vals[n div 2]
    else
      Bal.Median := (Vals[n div 2 - 1] + Vals[n div 2]) / 2;
    Bal.BotStrength := Vals[EnsureRange(Round((n - 1) * Cfg.BalanceBotSkill / 100), 0, n - 1)];
  end;
  Bal.RefTick := GameTick;
  Bal.RefDone := True;
end;

{ the long-term strength, pulled towards the median while it rests on few matches }
function TZSEngine.BalBase(S: LongInt; out Skill: Double; out Games: LongInt): Double;
var
  Idx, U: LongInt;
begin
  BalEnsureReference;
  Games := 0;
  Skill := Bal.Median;
  if not Live[S].Human then
  begin
    Skill := Bal.BotStrength;
    Exit(Bal.BotStrength);
  end;
  Idx := Identity.StatsIndex(S);
  if not DB.Valid(Idx) then
    Exit(Bal.Median);
  Skill := BalSkill(DB.Profiles[Idx]^, CurrentFamily, Games);
  U := Max(0, Cfg.BalanceUncertaintyGames);
  if Games + U <= 0 then
    Result := Skill
  else
    Result := Bal.Median + (Skill - Bal.Median) * Games / (Games + U);
end;

function TZSEngine.BalFormWeight(S: LongInt): Double;
begin
  if Cfg.BalanceFormFullMinutes <= 0 then
    Result := 1
  else
    Result := Min(1.0, Max(0, GameTick - Bal.Slots[S].FormSince) /
      (Cfg.BalanceFormFullMinutes * 60 * TICKS_PER_SECOND));
  Result := Result * Cfg.BalanceFormWeight;
end;

function TZSEngine.BalStrength(S: LongInt): Double;
var
  Skill: Double;
  Games: LongInt;
  Method: AnsiString;
begin
  BalEnsureReference;
  if not Live[S].Human then
    Exit(Bal.BotStrength);
  Method := LowerCase(Trim(Cfg.BalanceMethod));
  if Method = 'map' then
    Result := Bal.Median + Bal.Slots[S].Form
  else if Method = 'global' then
    Result := BalBase(S, Skill, Games)
  else
    Result := BalBase(S, Skill, Games) + BalFormWeight(S) * Bal.Slots[S].Form;
end;

function TZSEngine.BalAfk(S: LongInt): Boolean;
var
  Last: LongInt;
begin
  { only a living player can be judged: in survival the dead wait for the next round }
  Last := Max(Max(Live[S].LastMoveTick, Live[S].LastShotTick), Max(Live[S].SpawnTick, Bal.Slots[S].TeamSince));
  Result := Live[S].Human and Live[S].Alive and (GameTick - Last >= Cfg.BalanceAfkSeconds * TICKS_PER_SECOND);
end;

function TZSEngine.BalPowerOf(S: LongInt): Double;
begin
  Result := BalStrength(S);
  Result := BalPower(Result, Bal.Median, BalSkillPerDouble);
  if BalAfk(S) then
    Result := Result * Cfg.BalanceAfkFactor;
end;

{ ---------------- who may be moved ---------------- }

function TZSEngine.BalExcludedAccount(S: LongInt): Boolean;
var
  Idx: LongInt;
begin
  Result := False;
  if Trim(Cfg.BalanceExclude) = '' then
    Exit;
  Idx := Identity.ProfileIndex(S);
  if DB.Valid(Idx) then
    Result := Pos(' #' + IntToStr(DB.Profiles[Idx]^.ID) + ' ',
      ' ' + StringReplace(StringReplace(Cfg.BalanceExclude, ',', ' ', [rfReplaceAll]), ';', ' ', [rfReplaceAll]) + ' ') > 0;
end;

function TZSEngine.BalInPending(S: LongInt): Boolean;
var
  k: LongInt;
begin
  Result := False;
  if Bal.Pending.Active then
    for k := 0 to Bal.Pending.Count - 1 do
      if (Bal.Pending.Slot[k] = S) and not Bal.Pending.Done[k] then
        Exit(True);
end;

{ half of a swap is done: the other half has to follow }
function BalPlanStarted(const Pending: TBalPending): Boolean;
var
  k: LongInt;
begin
  Result := False;
  if Pending.Active then
    for k := 0 to Pending.Count - 1 do
      if Pending.Done[k] then
        Exit(True);
end;

{ a move sent to main.pas and not answered yet: the teams change in a moment, so nothing that
  counts the players of the teams should plan another change before (main.pas answers in a tick) }
function BalMoveUnderWay(const Bal: TBalState): Boolean;
var
  S: LongInt;
begin
  Result := False;
  for S := 1 to MAX_PLAYERS do
    if Bal.Slots[S].MoveKind <> BK_NONE then
      Exit(True);
end;

{ A count fix, or a swap with half of it done or on its way, is not given up because a player of it
  carries a flag or does not die in time: the move waits for the death instead. }
function BalPlanMustFinish(const Bal: TBalState): Boolean;
var
  k: LongInt;
begin
  Result := Bal.Pending.Active and (Bal.Pending.CountFix or BalPlanStarted(Bal.Pending));
  if Bal.Pending.Active then
    for k := 0 to Bal.Pending.Count - 1 do
      if not Bal.Pending.Done[k] and (Bal.Slots[Bal.Pending.Slot[k]].MoveKind <> BK_NONE) then
        Result := True;
end;

{ the player who does most for the team on this map }
function TZSEngine.BalIsTop(S: LongInt): Boolean;
var
  A: LongInt;
  F: Double;
begin
  F := Bal.Slots[S].Form;
  Result := (F >= 2 * Cfg.BalanceFormStep) and (GameTick - Bal.Slots[S].FormSince >= 120 * TICKS_PER_SECOND);
  if not Result then
    Exit;
  for A := 1 to MAX_PLAYERS do
    if (A <> S) and Live[A].Active and Live[A].Human and (Live[A].Team = Live[S].Team) and
       ((Bal.Slots[A].Form > F) or ((Bal.Slots[A].Form = F) and (A < S))) then
      Exit(False);
end;

{ Why the balance may not move S now, '' when nothing stands in the way. The hard reasons come first
  and always hold: a bot, an excluded player, a move that is planned or under way, and a living flag
  carrier. The others give way when the numbers are uneven and nobody free can go; Soft is the price
  of overruling them (0 for a free player, -1 after a hard reason). IgnorePlan leaves out the planned
  change, for /bal, which replaces it. }
function BalProtection(E: TZSEngine; S: LongInt; IgnorePlan: Boolean; out Soft: Double): AnsiString;
begin
  Soft := -1;
  if not E.Live[S].Human then
    Exit('bot');
  if E.Bal.Slots[S].Excluded or E.BalExcludedAccount(S) then
    Exit('excluded');
  if (E.Bal.Slots[S].MoveKind <> BK_NONE) or (E.Bal.Slots[S].WaitTeam > 0) or
     (not IgnorePlan and E.BalInPending(S)) then
    Exit('being moved');
  if E.Live[S].Alive and (E.Live[S].Flags and EF_A_FLAGGER <> 0) then
    Exit('carries a flag');
  Result := '';
  Soft := 0;
  if E.Bal.Slots[S].ImmuneUntil > E.GameTick then
  begin
    Result := 'moved recently';
    Soft := 0.10;
    { while the way back is locked as well, going back is dearer still }
    if E.Bal.Slots[S].LockUntil > E.GameTick then
      Soft := Soft + 0.15;
  end;
  if E.Cfg.BalanceProtectTop and E.BalIsTop(S) then
  begin
    if Result = '' then
      Result := 'carries the team';
    Soft := Soft + 0.05;
  end;
end;

function TZSEngine.BalBlocker(S: LongInt): AnsiString;
var
  Soft: Double;
begin
  Result := BalProtection(Self, S, False, Soft);
end;

{ what a move costs the player, in imbalance points }
function TZSEngine.BalCost(S: LongInt): Double;
begin
  if GameTick - Live[S].JoinTick < 60 * TICKS_PER_SECOND then
    Result := 0.005
  else if Live[S].Alive then
    Result := 0.03
  else
    Result := 0.01;
  Result := Result + Min(0.03, 0.01 * Max(0, GameTick - Bal.Slots[S].TeamSince) / (300.0 * TICKS_PER_SECOND));
  if Match.Survival and Live[S].Alive then
    Result := Result + 0.05;
end;

function TZSEngine.BalGather(out Cands: TBalCandArray; out TeamNo: TBalTeamNos; out TeamCount: LongInt;
  out Params: TBalParams; out Chances: TBalTeamValues): Double;
var
  S, T, n: LongInt;
begin
  BalEnsureReference;
  TeamCount := BalTeams(TeamNo);
  Params := BalParamsFor(TeamCount);
  Cands := nil;
  n := 0;
  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active then
      Continue;
    T := BalTeamIndexOf(TeamNo, TeamCount, Live[S].Team);
    if (T < 0) or (not Live[S].Human and not Cfg.BalanceCountBots) then
      Continue;
    SetLength(Cands, n + 1);
    Cands[n].Id := S;
    Cands[n].Team := T;
    Cands[n].Power := BalPowerOf(S);
    Cands[n].Counts := True;
    Cands[n].Movable := BalProtection(Self, S, False, Cands[n].Soft) = '';
    Cands[n].Cost := BalCost(S);
    Inc(n);
  end;
  Result := BalMatchImbalance(Cands, TeamCount, Params, Chances);
end;

function TZSEngine.BalHumans(const Cands: TBalCandArray): LongInt;
var
  i: LongInt;
begin
  Result := 0;
  for i := 0 to High(Cands) do
    if Live[Cands[i].Id].Human then
      Inc(Result);
end;

function TZSEngine.BalHumansOnTeams: LongInt;
var
  S: LongInt;
  TeamNo: TBalTeamNos;
  N: LongInt;
begin
  Result := 0;
  N := BalTeams(TeamNo);
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and (BalTeamIndexOf(TeamNo, N, Live[S].Team) >= 0) then
      Inc(Result);
end;

{ decided matches of the running map, the history behind its side factor }
function TZSEngine.MapDecided: LongInt;
begin
  Result := 0;
  if (Match.MapIndex >= 0) and (Match.MapIndex < DB.MapCount) then
    Result := DB.Maps[Match.MapIndex].AlphaWins + DB.Maps[Match.MapIndex].BravoWins;
end;

function TZSEngine.BalChanceText(const Ch: TBalTeamValues; const TeamNo: TBalTeamNos; TeamCount: LongInt): AnsiString;
var
  t: LongInt;
begin
  if TeamCount = 2 then
    Exit(Format('%s %s : %s %s', [TeamTitle(TeamNo[0]), PercentText(Ch[0]), PercentText(Ch[1]), TeamTitle(TeamNo[1])]));
  Result := '';
  for t := 0 to TeamCount - 1 do
  begin
    if t > 0 then
      Result := Result + ', ';
    Result := Result + TeamTitle(TeamNo[t]) + ' ' + PercentText(Ch[t]);
  end;
end;

function TZSEngine.BalMatchDecided: Boolean;
var
  T, Hi, Second, Limit: LongInt;
begin
  Result := False;
  Limit := Match.ScoreLimit;
  if Limit <= 0 then
    Exit;
  Hi := 0;
  Second := 0;
  for T := 1 to 4 do
    if Match.TeamScore[T] > Hi then
    begin
      Second := Hi;
      Hi := Match.TeamScore[T];
    end
    else if Match.TeamScore[T] > Second then
      Second := Match.TeamScore[T];
  Result := (Limit - Hi <= Max(1, Limit div 10)) and (Hi - Second >= Max(2, Limit * 3 div 10));
end;

function TZSEngine.BalMayMove(CountFix: Boolean; out Why: AnsiString): Boolean;
var
  Cooldown: LongInt;
begin
  Result := False;
  if CountFix then
    Cooldown := 10 * TICKS_PER_SECOND
  else
    Cooldown := Cfg.BalanceCooldownSeconds * TICKS_PER_SECOND;
  if (Match.TimeLeft > 0) and (Match.TimeLeft < Cfg.BalanceMinTimeLeftSeconds) then
    Why := 'the map is about to end'
  else if BalMatchDecided then
    Why := 'the match is decided'
  else if Bal.MovesThisMap >= Cfg.BalanceMaxMovesPerMap then
    Why := 'enough moves on this map'
  else if GameTick - Bal.LastMoveTick < Cooldown then
    Why := 'a move was made a moment ago'
  else
  begin
    Why := '';
    Result := True;
  end;
end;
