{ zs_engine_balance_cmd.inc - team balance: the commands (part of zs_engine) }

{ ---------------- player commands ---------------- }

procedure TZSEngine.BalSwitch(S: LongInt);
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, Me, k, Best, Spread0, BestSpread, Fav: LongInt;
  P: TBalParams;
  Ch, Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D0, BestD, TargetD: Double;
  Requested, Helped, Closer, Locked, Other: Boolean;
  Allowed: array[0..BAL_MAX_TEAMS - 1] of Boolean;
begin
  if not TeamGame then
  begin
    Say(S, '[Balance] This game mode has no teams.', CLR_WARN);
    Exit;
  end;
  if not Cfg.BalanceEnabled or Bal.Paused then
  begin
    Say(S, '[Balance] The team balance is off: change the team from the menu.', CLR_WARN);
    Exit;
  end;
  if (Live[S].Team < TEAM_ALPHA) or (Live[S].Team > TEAM_DELTA) then
  begin
    Say(S, '[Balance] You are not in a team. !join puts you where a player is needed.', CLR_WARN);
    Exit;
  end;
  if Live[S].Alive and (Live[S].Flags and EF_A_FLAGGER <> 0) then
  begin
    Say(S, '[Balance] Drop the flag first.', CLR_WARN);
    Exit;
  end;
  if BalInPending(S) or (Bal.Slots[S].MoveKind <> BK_NONE) or (Bal.Slots[S].WaitTeam > 0) then
  begin
    Say(S, '[Balance] You are being moved already.', CLR_WARN);
    Exit;
  end;
  { the teams change in a moment: two switches at once would both be judged on the teams before }
  if BalMoveUnderWay(Bal) then
  begin
    Say(S, '[Balance] A team change is on its way, try again in a moment.', CLR_WARN);
    Exit;
  end;
  { survival kills a player who changes team, and the team would lose a living player in the
    middle of the round: the switch is made while dead, like every move of the balance there }
  if Match.Survival and Live[S].Alive then
  begin
    Say(S, '[Balance] In survival a team change costs your life: type !switch again once you are dead.', CLR_WARN);
    Exit;
  end;
  D0 := BalGather(Cands, TeamNo, N, P, Ch);
  Me := -1;
  for k := 0 to High(Cands) do
    if Cands[k].Id = S then
      Me := k;
  { a team the balance does not even (alone in Charlie or Delta with TeammatchTeams = auto) }
  if Me < 0 then
  begin
    Say(S, '[Balance] The balance does not even your team: change the team from the menu.', CLR_WARN);
    Exit;
  end;
  Fav := BalFavored(Ch, N);
  BalTotals(Cands, N, Pow, Cnt);
  Spread0 := BalSpread(Cnt, N);
  TargetD := (Cfg.BalanceTarget - 50) / 100;
  Requested := (Bal.RequestUntil > GameTick) and (Live[S].Team = Bal.RequestFrom);
  { one !switch of a player every BAL_SWITCH_GAP; a volunteer the balance asks for is always heard }
  if not Requested and (Bal.Slots[S].SwitchUntil > GameTick) then
  begin
    Say(S, Format('[Balance] You changed team a moment ago: !switch again in %d s.',
      [(Bal.Slots[S].SwitchUntil - GameTick + TICKS_PER_SECOND - 1) div TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  { never back to a locked team, and only to the team asked for while a volunteer is asked for }
  Locked := False;
  Other := False;
  for k := 0 to BAL_MAX_TEAMS - 1 do
  begin
    Allowed[k] := (k < N) and not (Requested and (TeamNo[k] <> Bal.RequestTo));
    if Allowed[k] and (Bal.Slots[S].LockTeam = TeamNo[k]) and (Bal.Slots[S].LockUntil > GameTick) then
    begin
      Allowed[k] := False;
      Locked := True;
    end
    else if Allowed[k] and (k <> Cands[Me].Team) then
      Other := True;
  end;
  { the lock is the reason, not the teams }
  if Locked and not Other then
  begin
    Say(S, BalLockText(S), CLR_WARN);
    Exit;
  end;
  Best := BalBestSwitch(Cands, N, P, Me, Allowed, Cfg.BalanceMaxCountDiff, BestD, BestSpread, Closer);
  { a volunteer asked for because of the numbers goes for the numbers, whatever the chances: the balance
    itself would move somebody a moment later }
  Closer := Closer and Requested;
  if (Best < 0) or ((BestD > Max(D0, TargetD) + 1e-9) and not Closer) then
  begin
    Say(S, Format('[Balance] A switch now would make the teams uneven (%s).', [BalChanceText(Ch, TeamNo, N)]), CLR_WARN);
    Exit;
  end;
  Helped := Closer or BalSwitchHelps(D0, BestD, Spread0, BestSpread);
  { a volunteer who would only turn the sides around is not taken }
  if Requested and not Helped then
  begin
    Say(S, Format('[Balance] Your switch would not even the teams (%s).', [BalChanceText(Ch, TeamNo, N)]), CLR_WARN);
    Exit;
  end;
  if Requested then
    Bal.RequestUntil := 0;
  Bal.Slots[S].MoveHelped := Helped;
  { in survival only while dead: a new round may have begun before main.pas makes the move }
  BalSend(S, TeamNo[Best], BK_VOLUNTEER, Match.Survival, TeamNo[Fav], Ch[Fav], BestD, 0);
end;

procedure TZSEngine.BalJoinTeam(S: LongInt);
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, Best, Fav, t: LongInt;
  P: TBalParams;
  Ch, Pow, After: TBalTeamValues;
  Cnt: TBalTeamCounts;
begin
  if not TeamGame then
  begin
    Say(S, '[Balance] This game mode has no teams.', CLR_WARN);
    Exit;
  end;
  if not Cfg.BalanceEnabled or Bal.Paused then
  begin
    Say(S, '[Balance] The team balance is off: choose a team from the menu.', CLR_WARN);
    Exit;
  end;
  if Live[S].Team <> TEAM_SPEC then
  begin
    Say(S, '[Balance] You are playing already. !switch moves you to the team that needs a player.', CLR_WARN);
    Exit;
  end;
  if Bal.Slots[S].MoveKind <> BK_NONE then
    Exit;
  { the teams change in a moment: two joins at once would both go to the team short of a player }
  if BalMoveUnderWay(Bal) then
  begin
    Say(S, '[Balance] A team change is on its way, try again in a moment.', CLR_WARN);
    Exit;
  end;
  BalGather(Cands, TeamNo, N, P, Ch);
  BalTotals(Cands, N, Pow, Cnt);
  Best := BalBestJoin(Pow, Cnt, N, P, BalPowerOf(S), True, Cfg.BalanceMaxCountDiff, -1, After);
  { a player moved a moment ago may not go straight back }
  if (Best >= 0) and (Bal.Slots[S].LockTeam = TeamNo[Best]) and (Bal.Slots[S].LockUntil > GameTick) then
  begin
    Best := -1;
    for t := 0 to N - 1 do
      if (TeamNo[t] <> Bal.Slots[S].LockTeam) and ((Best < 0) or (After[t] < After[Best])) then
        Best := t;
  end;
  Fav := BalFavored(Ch, N);
  BalSend(S, TeamNo[Best], BK_JOIN, False, TeamNo[Fav], Ch[Fav], After[Best], 0);
end;

{ ---------------- admin commands ---------------- }

procedure TZSEngine.BalAdminCheck(AdminSlot: LongInt);
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, Spread, i, k, S: LongInt;
  P: TBalParams;
  Ch, Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D, TargetD: Double;
  Move: TBalMove;
  Fav: LongInt;
  Busy, CountFix, Found: Boolean;
  Who: AnsiString;
begin
  if not TeamGame or not Match.Active then
  begin
    Say(AdminSlot, '[Balance] There are no teams in this game mode.', CLR_WARN);
    Exit;
  end;
  { a planned change that is under way (half of a swap done, or a move on its way) is finished,
    not replaced }
  Busy := BalPlanStarted(Bal.Pending);
  if Bal.Pending.Active then
    for k := 0 to Bal.Pending.Count - 1 do
      if not Bal.Pending.Done[k] and (Bal.Slots[Bal.Pending.Slot[k]].MoveKind <> BK_NONE) then
        Busy := True;
  if Busy then
  begin
    for k := 0 to Bal.Pending.Count - 1 do
    begin
      S := Bal.Pending.Slot[k];
      if Bal.Pending.Done[k] then
        Continue;
      if Bal.Slots[S].MoveKind <> BK_NONE then
        Say(AdminSlot, Format('[Balance] %s is on the way to %s.', [Live[S].Name, TeamTitle(Bal.Pending.Team[k])]),
          CLR_HINT)
      else if Live[S].Alive and (Live[S].Flags and EF_A_FLAGGER <> 0) then
      begin
        Say(AdminSlot, Format('[Balance] %s carries a flag: the planned move to %s follows at the next death.',
          [Live[S].Name, TeamTitle(Bal.Pending.Team[k])]), CLR_HINT);
        BalNote(Format('/bal: the planned swap waits for %s, who carries a flag', [Live[S].Name]));
      end
      else
      begin
        BalSend(S, Bal.Pending.Team[k], BK_ADMIN, Match.Survival, Bal.Pending.FavTeam, Bal.Pending.Before,
          Bal.Pending.After, AdminSlot);
        Say(AdminSlot, Format('[Balance] %s moves to %s now, which finishes the planned swap.', [Live[S].Name,
          TeamTitle(Bal.Pending.Team[k])]), CLR_GOOD);
        BalNote(Format('/bal: finishes the planned swap, %s moves to %s', [Live[S].Name, TeamTitle(Bal.Pending.Team[k])]));
      end;
    end;
    Exit;
  end;
  D := BalGather(Cands, TeamNo, N, P, Ch);
  { /bal replaces the planned change, so its players are as free as anybody else }
  for i := 0 to High(Cands) do
    Cands[i].Movable := BalProtection(Self, Cands[i].Id, True, Cands[i].Soft) = '';
  BalTotals(Cands, N, Pow, Cnt);
  Spread := BalSpread(Cnt, N);
  TargetD := (Cfg.BalanceTarget - 50) / 100;
  if (D <= TargetD) and (Spread <= Cfg.BalanceMaxCountDiff) then
  begin
    Say(AdminSlot, Format('[Balance] The teams are even: %s.', [BalChanceText(Ch, TeamNo, N)]), CLR_GOOD);
    Exit;
  end;
  CountFix := Spread > Cfg.BalanceMaxCountDiff;
  Found := BalBestChange(Cands, N, P, Cfg.BalanceMaxCountDiff, TargetD, 0.01, CountFix, not CountFix, Move);
  { uneven numbers: a protection that is no hard rule gives way when nobody free can go }
  if not Found and CountFix then
    Found := BalBestCountFix(Cands, N, P, Cfg.BalanceMaxCountDiff, Move);
  if not Found then
  begin
    Who := BalProtectedText(Self, Cands, N, Ch, CountFix, True);
    { nobody can go now: the planned change stays and waits for its death }
    if Bal.Pending.Active then
    begin
      Say(AdminSlot, Format('[Balance] Nobody can be moved now: %s.', [Who]), CLR_WARN);
      for k := 0 to Bal.Pending.Count - 1 do
        if not Bal.Pending.Done[k] then
          Say(AdminSlot, Format('[Balance] The planned change stays: %s moves to %s at the next death.',
            [Live[Bal.Pending.Slot[k]].Name, TeamTitle(Bal.Pending.Team[k])]), CLR_HINT);
      BalNote(Format('/bal: nobody can be moved now, the planned change stays; protected: %s', [Who]));
      Exit;
    end;
    { only a flag carrier can even the numbers: he goes at his next death }
    if CountFix and BalCarrierMove(Self, Cands, N, P, True, Move) then
    begin
      BalSchedule(Move, Cands, TeamNo, N, Ch, True);
      Say(AdminSlot, Format('[Balance] Only %s, who carries a flag, can even the numbers: the move to %s follows at ' +
        'the next death.', [Live[Cands[Move.A].Id].Name, TeamTitle(TeamNo[Move.ToTeam])]), CLR_HINT);
      Exit;
    end;
    Say(AdminSlot, Format('[Balance] No fair change found for %s. Protected: %s.', [BalChanceText(Ch, TeamNo, N), Who]),
      CLR_WARN);
    BalNote(Format('/bal: no fair change for %s, protected: %s', [BalChanceText(Ch, TeamNo, N), Who]));
    Exit;
  end;
  Fav := BalFavored(Ch, N);
  BalSend(Cands[Move.A].Id, TeamNo[Move.ToTeam], BK_ADMIN, Match.Survival, TeamNo[Fav], Ch[Fav], Move.After, AdminSlot);
  if Move.Kind = BM_SWAP then
    BalSend(Cands[Move.B].Id, TeamNo[Cands[Move.A].Team], BK_ADMIN, Match.Survival, TeamNo[Fav], Ch[Fav], Move.After,
      AdminSlot);
  { the planned change is dropped only now that a move replaces it }
  if Bal.Pending.Active then
    BalCancelPending('replaced by /bal');
  k := Move.A;
  BalNote(Format('/bal: %s moves to %s (%s)', [Live[Cands[k].Id].Name, TeamTitle(TeamNo[Move.ToTeam]),
    BalChanceText(Ch, TeamNo, N)]));
end;

procedure TZSEngine.BalMix(AdminSlot: LongInt);
var
  Cands, Work: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, i, Moved: LongInt;
  P: TBalParams;
  Ch, ChAfter: TBalTeamValues;
  NewTeams: array of LongInt;
  Seed: LongWord;
begin
  if not TeamGame or not Match.Active then
  begin
    Say(AdminSlot, '[Balance] There are no teams in this game mode.', CLR_WARN);
    Exit;
  end;
  BalGather(Cands, TeamNo, N, P, Ch);
  if BalHumans(Cands) < 2 then
  begin
    Say(AdminSlot, '[Balance] There are fewer than two players in the teams, nothing to mix.', CLR_WARN);
    Exit;
  end;
  { new teams: everybody but the bots, excluded players, players carrying a flag and players
    whose last move is still on its way may change; a move that waited for a death is replaced }
  for i := 0 to High(Cands) do
  begin
    Bal.Slots[Cands[i].Id].WaitTeam := 0;
    Cands[i].Movable := Live[Cands[i].Id].Human and not (Live[Cands[i].Id].Alive and
      (Live[Cands[i].Id].Flags and EF_A_FLAGGER <> 0)) and not Bal.Slots[Cands[i].Id].Excluded and
      not BalExcludedAccount(Cands[i].Id) and (Bal.Slots[Cands[i].Id].MoveKind = BK_NONE);
  end;
  SetLength(NewTeams, Length(Cands));
  for i := 0 to High(Cands) do
    NewTeams[i] := Cands[i].Team;
  Seed := LongWord(MonoMs and $FFFFFFFF) xor LongWord((Int64(GameTick) * Int64(2654435761)) and $FFFFFFFF);
  BalMixTeams(Cands, N, P, Cfg.BalanceMaxCountDiff, BAL_MIX_TRIES, (Cfg.BalanceTarget - 50) / 100, Seed, NewTeams);
  Moved := BalApplyTeams(Cands, NewTeams, TeamNo, N, Ch, BK_ADMIN, AdminSlot);
  if Bal.Pending.Active then
    BalCancelPending('replaced by /mix');
  Work := Copy(Cands);
  for i := 0 to High(Work) do
    Work[i].Team := NewTeams[i];
  BalMatchImbalance(Work, N, P, ChAfter);
  Say(AdminSlot, Format('[Balance] New teams: %d player(s) change team; chances %s (before %s).',
    [Moved, BalChanceText(ChAfter, TeamNo, N), BalChanceText(Ch, TeamNo, N)]), CLR_GOOD);
  BalNote(Format('/mix: %d players change team (%s before, %s after)', [Moved, BalChanceText(Ch, TeamNo, N),
    BalChanceText(ChAfter, TeamNo, N)]));
  if Cfg.BalanceAnnounce and (Moved > 0) then
    Broadcast(Format('[Balance] An admin mixed the teams (%s).', [BalChanceText(ChAfter, TeamNo, N)]), CLR_HINT);
end;

procedure TZSEngine.BalMoveTo(AdminSlot, S, Team: LongInt);
begin
  if not SlotValid(S) then
  begin
    Say(AdminSlot, '[Balance] No such player.', CLR_WARN);
    Exit;
  end;
  if Live[S].Team = Team then
  begin
    { the way to take back a move that waits for the player's death (survival) }
    if Bal.Slots[S].WaitTeam > 0 then
    begin
      Say(AdminSlot, Format('[Balance] %s stays in %s: the change to %s that waited for the next death is off.',
        [Live[S].Name, TeamTitle(Team), TeamTitle(Bal.Slots[S].WaitTeam)]), CLR_GOOD);
      BalNote(Format('admin keeps %s in %s, the waiting move is off', [Live[S].Name, TeamTitle(Team)]));
      Bal.Slots[S].WaitTeam := 0;
    end
    else if Team = TEAM_SPEC then
      Say(AdminSlot, Format('[Balance] %s is a spectator already.', [Live[S].Name]), CLR_WARN)
    else
      Say(AdminSlot, Format('[Balance] %s plays for %s already.', [Live[S].Name, TeamTitle(Team)]), CLR_WARN);
    Exit;
  end;
  if (Team <> TEAM_SPEC) and (not TeamGame or (Team < TEAM_ALPHA) or (Team > TEAM_DELTA) or
     ((Match.GameStyle <> GS_TM) and (Team > TEAM_BRAVO))) then
  begin
    Say(AdminSlot, '[Balance] This team does not exist in this game mode.', CLR_WARN);
    Exit;
  end;
  { a move of this player the game has not answered yet is replaced: the admin hears it (its answer
    is ignored when it comes, EvMoveResult) }
  if (Bal.Slots[S].MoveKind <> BK_NONE) and (Bal.Slots[S].MoveTeam <> Team) then
    Say(AdminSlot, Format('[Balance] This replaces the move of %s to %s that is still under way.', [Live[S].Name,
      TeamTitle(Bal.Slots[S].MoveTeam)]), CLR_HINT);
  { survival kills a living player who changes team: a move into another team waits for the death,
    as with /swap and /bal; a move to the spectators goes at once }
  BalSend(S, Team, BK_ADMIN, Match.Survival and (Team <> TEAM_SPEC), 0, 0, 0, AdminSlot);
  if BalInPending(S) then
    BalCancelPending('an admin moved ' + Live[S].Name);
  BalNote(Format('admin moves %s to %s', [Live[S].Name, TeamTitle(Team)]));
end;

procedure TZSEngine.BalSwap(AdminSlot, A, B: LongInt);
var
  TA, TB, k, S: LongInt;
begin
  if not TeamGame or not Match.Active then
  begin
    Say(AdminSlot, '[Balance] There are no teams in this game mode.', CLR_WARN);
    Exit;
  end;
  if not SlotValid(A) or not SlotValid(B) then
  begin
    Say(AdminSlot, '[Balance] That player is not on the server any more.', CLR_WARN);
    Exit;
  end;
  if A = B then
  begin
    Say(AdminSlot, Format('[Balance] Both names are %s (slot %d): give two different players.', [Live[A].Name, A]), CLR_WARN);
    Exit;
  end;
  TA := Live[A].Team;
  TB := Live[B].Team;
  if (TA < TEAM_ALPHA) or (TA > TEAM_DELTA) then
  begin
    Say(AdminSlot, Format('[Balance] %s (slot %d) is not in a team: /move %d <team> puts them in one.', [Live[A].Name, A, A]),
      CLR_WARN);
    Exit;
  end;
  if (TB < TEAM_ALPHA) or (TB > TEAM_DELTA) then
  begin
    Say(AdminSlot, Format('[Balance] %s (slot %d) is not in a team: /move %d <team> puts them in one.', [Live[B].Name, B, B]),
      CLR_WARN);
    Exit;
  end;
  if TA = TB then
  begin
    Say(AdminSlot, Format('[Balance] %s and %s both play for %s: a swap needs two teams.', [Live[A].Name, Live[B].Name,
      TeamTitle(TA)]), CLR_WARN);
    Exit;
  end;
  { the game moves no flag carrier: half a swap would leave the teams two players apart }
  for k := 0 to 1 do
  begin
    if k = 0 then
      S := A
    else
      S := B;
    if Live[S].Alive and (Live[S].Flags and EF_A_FLAGGER <> 0) then
    begin
      Say(AdminSlot, Format('[Balance] %s carries a flag, so nobody is swapped. Try again without the flag.', [Live[S].Name]),
        CLR_WARN);
      Exit;
    end;
  end;
  Say(AdminSlot, Format('[Balance] Swapping %s (%s) and %s (%s)...', [Live[A].Name, TeamTitle(TA), Live[B].Name,
    TeamTitle(TB)]), CLR_HINT);
  BalSend(A, TB, BK_ADMIN, Match.Survival, 0, 0, 0, AdminSlot);
  BalSend(B, TA, BK_ADMIN, Match.Survival, 0, 0, 0, AdminSlot);
  if BalInPending(A) or BalInPending(B) then
    BalCancelPending('replaced by /swap');
  BalNote(Format('admin swaps %s and %s', [Live[A].Name, Live[B].Name]));
end;

procedure TZSEngine.BalToggleExclude(AdminSlot, S: LongInt);
begin
  if not SlotValid(S) then
  begin
    Say(AdminSlot, '[Balance] No such player.', CLR_WARN);
    Exit;
  end;
  Bal.Slots[S].Excluded := not Bal.Slots[S].Excluded;
  if Bal.Slots[S].Excluded then
    Say(AdminSlot, Format('[Balance] %s is not moved by the balance until they leave.', [Live[S].Name]), CLR_GOOD)
  else
    Say(AdminSlot, Format('[Balance] %s may be moved by the balance again.', [Live[S].Name]), CLR_GOOD);
  BalNote(Format('exclusion of %s: %s', [Live[S].Name, BoolToStr(Bal.Slots[S].Excluded, 'on', 'off')]));
  { a change planned for the player is off; the balance looks for another one }
  if Bal.Slots[S].Excluded and BalInPending(S) then
    BalCancelPending(Live[S].Name + ' was excluded');
end;

procedure TZSEngine.BalSetPaused(AdminSlot: LongInt; Paused: Boolean);
begin
  Bal.Paused := Paused;
  if Paused then
  begin
    BalCancelPending('paused by an admin');
    Say(AdminSlot, '[Balance] Paused: no automatic moves and no placing of joins until /bal on.', CLR_WARN);
  end
  else if Cfg.BalanceEnabled then
    Say(AdminSlot, '[Balance] Running again.', CLR_GOOD)
  else
    Say(AdminSlot, '[Balance] Enabled = 0 in settings.ini: set it to 1 and use /zs_reload.', CLR_WARN);
  BalNote(BoolToStr(Paused, 'paused', 'resumed') + ' by an admin');
  Bal.Dirty := True;
end;
