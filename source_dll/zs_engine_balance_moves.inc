{ zs_engine_balance_moves.inc - team balance: the moves, the events and checks that ask for one, the teams of a new map
  (part of zs_engine) }

{ ---------------- moves ---------------- }

procedure TZSEngine.BalSend(S, Team, Kind: LongInt; DeadOnly: Boolean; FavTeam: LongInt; Before, After: Double;
  By: LongInt);
var
  A: TZSAction;
begin
  A := NewAction(ACT_MOVE, S, 0, '');
  A.P1 := Team;
  { a move of the balance is not the player's own team change }
  Live[S].ScriptTeamTick := GameTick;
  if DeadOnly then
    A.P2 := MOVE_DEAD_ONLY;
  EmitAction(A);
  Bal.Slots[S].MoveKind := Kind;
  Bal.Slots[S].MoveTeam := Team;
  Bal.Slots[S].MoveFrom := Live[S].Team;
  Bal.Slots[S].MoveSent := GameTick;
  Bal.Slots[S].MoveFav := FavTeam;
  Bal.Slots[S].MoveBefore := Before;
  Bal.Slots[S].MoveAfter := After;
  Bal.Slots[S].MoveBy := By;
end;

procedure TZSEngine.BalCancelPending(const Why: AnsiString);
var
  k, S: LongInt;
  MustFinish: Boolean;
  Reason: AnsiString;
begin
  if not Bal.Pending.Active then
    Exit;
  MustFinish := BalPlanMustFinish(Bal);
  Bal.Pending.Active := False;
  if Why <> '' then
    BalNote('planned change dropped: ' + Why);
  { the players who waited for the change hear that it is off; one whose move is on its way (the
    /bal or /move that replaces the plan) hears about that move instead }
  if Why <> '' then
    Reason := ' (' + Why + ')'
  else
    Reason := '';
  if Match.Active then
    for k := 0 to Bal.Pending.Count - 1 do
    begin
      S := Bal.Pending.Slot[k];
      if not Bal.Pending.Done[k] and SlotValid(S) and (Live[S].JoinTick = Bal.Pending.JoinTick[k]) and
         (Live[S].Team >= TEAM_ALPHA) and (Live[S].Team <= TEAM_DELTA) and (Bal.Slots[S].MoveKind = BK_NONE) and
         (Bal.Slots[S].WaitTeam = 0) then
        Say(S, Format('[Balance] The planned team change is off%s: you stay in %s.', [Reason, TeamTitle(Live[S].Team)]),
          CLR_HINT);
    end;
  { half a swap or an unfinished count fix leaves the numbers apart: the count fix starts again at
    once, without a new grace time }
  if MustFinish then
  begin
    Bal.CountSince := Max(1, GameTick - Cfg.BalanceLeaveGraceSeconds * TICKS_PER_SECOND);
    Bal.NoChangeNoted := False;
  end;
end;

{ The rest of a started swap goes at once: the teams are uneven until it is done. Survival waits for
  the death, and so does a player who carries a flag. }
procedure BalSendRest(E: TZSEngine);
var
  k, S: LongInt;
begin
  if not E.BalanceActive or not BalPlanStarted(E.Bal.Pending) or E.Match.Survival then
    Exit;
  for k := 0 to E.Bal.Pending.Count - 1 do
  begin
    S := E.Bal.Pending.Slot[k];
    if E.Bal.Pending.Done[k] or (E.Bal.Slots[S].MoveKind <> BK_NONE) or
       (E.Live[S].Alive and (E.Live[S].Flags and EF_A_FLAGGER <> 0)) then
      Continue;
    E.BalPendingSend(k, False);
  end;
end;

{ the chance of a team right now }
function TZSEngine.BalTeamChance(Team: LongInt): Double;
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, t: LongInt;
  P: TBalParams;
  Ch: TBalTeamValues;
begin
  BalGather(Cands, TeamNo, N, P, Ch);
  t := BalTeamIndexOf(TeamNo, N, Team);
  if t < 0 then
    Result := 0
  else
    Result := Ch[t];
end;

procedure TZSEngine.BalRemember(S: LongInt);
var
  Idx, Id, k, n: LongInt;
begin
  Idx := Identity.ProfileIndex(S);
  if not DB.Valid(Idx) or (Cfg.BalanceRejoinMemoryMinutes <= 0) then
    Exit;
  Id := DB.Profiles[Idx]^.ID;
  k := -1;
  for n := 0 to High(Bal.Memory) do
    if Bal.Memory[n].ProfileId = Id then
    begin
      k := n;
      Break;
    end;
  if k < 0 then
  begin
    k := Length(Bal.Memory);
    SetLength(Bal.Memory, k + 1);
  end
  { a visit too short to get the memory back (or with the balance off) knows nothing new: the lock and
    the form of the visit before stay }
  else if not Bal.Slots[S].Recalled then
  begin
    Bal.Memory[k].Expires := Now + Cfg.BalanceRejoinMemoryMinutes / 1440;
    Exit;
  end;
  Bal.Memory[k].ProfileId := Id;
  Bal.Memory[k].Expires := Now + Cfg.BalanceRejoinMemoryMinutes / 1440;
  Bal.Memory[k].Team := Bal.Slots[S].LastTeam;
  Bal.Memory[k].LockTeam := Bal.Slots[S].LockTeam;
  Bal.Memory[k].LockUntil := Now + Max(0, Bal.Slots[S].LockUntil - GameTick) / TICKS_PER_SECOND / 86400;
  Bal.Memory[k].ImmuneUntil := Now + Max(0, Bal.Slots[S].ImmuneUntil - GameTick) / TICKS_PER_SECOND / 86400;
  Bal.Memory[k].Form := Bal.Slots[S].Form;
  Bal.Memory[k].FormSince := Bal.Slots[S].FormSince;
  Bal.Memory[k].MapSerial := FMapSerial;
end;

procedure TZSEngine.BalFinishMove(S, Kind: LongInt);
var
  Old, New, Idx, k, By: LongInt;
  Now1: Double;
  AllDone, Counted, Partial: Boolean;
  Change, Place: AnsiString;
begin
  Old := Bal.Slots[S].MoveFrom;
  New := Bal.Slots[S].MoveTeam;
  By := Bal.Slots[S].MoveBy;
  Bal.Slots[S].TeamSince := GameTick;
  { a move for the balance locks the way back; a spectator or a neutral switch does not }
  Counted := (Kind in [BK_AUTO, BK_ADMIN, BK_START, BK_MIX, BK_VOLUNTEER]) and (New >= TEAM_ALPHA) and (New <= TEAM_DELTA);
  if Kind = BK_VOLUNTEER then
    Counted := Counted and Bal.Slots[S].MoveHelped;
  if Counted then
  begin
    { the mix at a map start moves about half of everybody: it locks the way back, but it is
      nobody's own move, so it gives no immunity from the balance and no Balance Moves }
    if Kind <> BK_MIX then
      Bal.Slots[S].ImmuneUntil := GameTick + Round(Cfg.BalanceImmunityMinutes * 60 * TICKS_PER_SECOND);
    if (Old >= TEAM_ALPHA) and (Old <= TEAM_DELTA) then
    begin
      Bal.Slots[S].LockTeam := Old;
      Bal.Slots[S].LockUntil := GameTick + Round(Cfg.BalanceLockMinutes * 60 * TICKS_PER_SECOND);
    end;
  end;
  Idx := Identity.StatsIndex(S);
  if DB.Valid(Idx) and Counted and (Kind <> BK_MIX) then
  begin
    if Kind = BK_VOLUNTEER then
      Inc(DB.Profiles[Idx]^.BalanceVolunteers)
    else
      Inc(DB.Profiles[Idx]^.BalanceMoves);
    DB.Touch(Idx);
  end;
  { a correction, or a volunteer who evened the match, is a move of the balance: MaxMovesPerMap and
    the cooldown count it, and a lasting imbalance is counted again from now; a !switch that
    changed nothing does none of that, or one player could keep the balance away for the map }
  if (Kind = BK_AUTO) or ((Kind = BK_VOLUNTEER) and Counted) then
  begin
    Bal.LastMoveTick := GameTick;
    Inc(Bal.MovesThisMap);
    Bal.ChanceSince := 0;
    Bal.CountSince := 0;
  end;
  if Kind = BK_VOLUNTEER then
    Bal.Slots[S].SwitchUntil := GameTick + BAL_SWITCH_GAP;

  AllDone := True;
  if Bal.Pending.Active then
  begin
    for k := 0 to Bal.Pending.Count - 1 do
      if Bal.Pending.Slot[k] = S then
        Bal.Pending.Done[k] := True;
    for k := 0 to Bal.Pending.Count - 1 do
      if not Bal.Pending.Done[k] then
        AllDone := False;
    if AllDone then
      Bal.Pending.Active := False;
  end;

  { while other moves of the same change are still to come (the rest of a swap, the other half of
    a /bal swap, a mix), the chance of this moment says nothing: the last move gives it }
  Partial := not AllDone or BalMoveUnderWay(Bal);
  if not Partial and (Bal.Slots[S].MoveFav >= TEAM_ALPHA) and (Bal.Slots[S].MoveBefore > 0) then
  begin
    Now1 := BalTeamChance(Bal.Slots[S].MoveFav);
    Change := Format(' (%s %s -> %s)', [TeamTitle(Bal.Slots[S].MoveFav), PercentText(Bal.Slots[S].MoveBefore),
      PercentText(Now1)]);
  end
  else
    Change := '';
  case Kind of
    BK_AUTO:
      begin
        Say(S, Format('[Balance] You play for %s now%s. Thank you!', [TeamTitle(New), Change]), CLR_GOOD);
        if Cfg.BalanceAnnounce and AllDone then
          Broadcast(Format('[Balance] %s moved to %s%s.', [Live[S].Name, TeamTitle(New), Change]), CLR_HINT);
      end;
    BK_VOLUNTEER:
      begin
        if Counted then
        begin
          Say(S, Format('[Balance] You play for %s now%s. Thanks for helping!', [TeamTitle(New), Change]), CLR_GOOD);
          if Cfg.BalanceAnnounce then
            Broadcast(Format('[Balance] %s volunteered for %s%s.', [Live[S].Name, TeamTitle(New), Change]), CLR_HINT);
        end
        else
          Say(S, Format('[Balance] You play for %s now.', [TeamTitle(New)]), CLR_GOOD);
      end;
    BK_ADMIN:
      begin
        Say(S, Format('[Balance] An admin moved you to %s.', [TeamTitle(New)]), CLR_WARN);
        if New = TEAM_SPEC then
          Place := 'is a spectator now'
        else
          Place := 'plays for ' + TeamTitle(New) + ' now';
        if SlotValid(By) and (By <> S) then
          Say(By, Format('[Balance] %s %s%s.', [Live[S].Name, Place, Change]), CLR_GOOD)
        else if By = 0 then
          WriteServer(Format('[Balance] %s %s%s.', [Live[S].Name, Place, Change]));
      end;
    BK_JOIN:
      Say(S, Format('[Balance] You joined %s, the team that needed a player%s.', [TeamTitle(New), Change]), CLR_GOOD);
    BK_REVIEW:
      begin
        if Bal.Slots[S].JoinNote <> '' then
          Say(S, '[Balance] ' + Bal.Slots[S].JoinNote, CLR_HINT)
        else
          Say(S, Format('[Balance] You were placed in %s, where a player was needed%s.', [TeamTitle(New), Change]), CLR_HINT);
        Bal.Slots[S].JoinNote := '';
      end;
    BK_START:
      Say(S, Format('[Balance] New map: you play for %s to even the teams%s.', [TeamTitle(New), Change]), CLR_HINT);
    BK_MIX:
      Say(S, Format('[Balance] New map, new teams: you play for %s.', [TeamTitle(New)]), CLR_HINT);
  end;
  BalNote(Format('%s moved from %s to %s (%s)%s', [Live[S].Name, TeamTitle(Old), TeamTitle(New), BalKindText(Kind),
    Change]));
  Bal.Dirty := True;
  BalSendRest(Self);
end;

procedure TZSEngine.EvMoveResult(var E: TZSEvent);
var
  S, Kind, By, k: LongInt;
  Done: Boolean;
  Why: AnsiString;
begin
  S := E.Slot;
  if not SlotValid(S) then
    Exit;
  Kind := Bal.Slots[S].MoveKind;
  By := Bal.Slots[S].MoveBy;
  { the answer names the team of its own move (main.pas): the answer to an earlier move that a later
    one replaced (a second /move before the game answered the first) does not finish the later one - that
    one's own answer comes next and tells how it went }
  if (Kind <> BK_NONE) and (E.I[0] <> Bal.Slots[S].MoveTeam) then
  begin
    BalNote(Format('%s: the answer to an earlier move (to %s) came after a newer one, ignored', [Live[S].Name,
      TeamTitle(E.I[0])]));
    Exit;
  end;
  Bal.Slots[S].MoveKind := BK_NONE;
  if Kind = BK_NONE then
    Exit;
  case E.I[1] of
    MOVE_DONE:
      BalFinishMove(S, Kind);
    MOVE_ALREADY:
      { the player got there without us: finish the plan, but count no move and lock nothing }
      begin
        for k := 0 to Bal.Pending.Count - 1 do
          if Bal.Pending.Slot[k] = S then
            Bal.Pending.Done[k] := True;
        if Bal.Pending.Active then
        begin
          Done := True;
          for k := 0 to Bal.Pending.Count - 1 do
            if not Bal.Pending.Done[k] then
              Done := False;
          if Done then
            Bal.Pending.Active := False;
        end;
        Bal.Dirty := True;
        BalSendRest(Self);
      end;
    MOVE_ALIVE:
      { a planned move waits in Bal.Pending; an admin's move waits here }
      if Kind = BK_ADMIN then
      begin
        Bal.Slots[S].WaitTeam := Bal.Slots[S].MoveTeam;
        Bal.Slots[S].WaitBy := By;
        if SlotValid(By) then
          Say(By, Format('[Balance] %s is alive: the change to %s follows at the next death.', [Live[S].Name,
            TeamTitle(Bal.Slots[S].MoveTeam)]), CLR_HINT)
        else if By = 0 then
          WriteServer(Format('[Balance] %s is alive: the change to %s follows at the next death.', [Live[S].Name,
            TeamTitle(Bal.Slots[S].MoveTeam)]));
      end
      { a survival round began before the move of a volunteer or a join was made }
      else if Kind = BK_VOLUNTEER then
        Say(S, '[Balance] You were alive again, so the team change did not happen: type !switch once you are dead.',
          CLR_WARN)
      else if Kind = BK_REVIEW then
        Bal.Slots[S].JoinNote := '';
    else
    begin
      if E.I[1] = MOVE_FLAGGER then
        Why := 'carries a flag'
      else
        Why := 'the server refused the team change';
      { a count fix, or a swap already under way, waits for the carrier's death instead }
      if (E.I[1] = MOVE_FLAGGER) and BalInPending(S) and BalPlanMustFinish(Bal) then
        BalNote(Format('%s was not moved: %s, the move follows at the next death', [Live[S].Name, Why]))
      else
      begin
        BalNote(Format('%s was not moved: %s', [Live[S].Name, Why]));
        if BalInPending(S) and (E.I[1] = MOVE_FLAGGER) then
          BalCancelPending(Live[S].Name + ' carries a flag')
        else if BalInPending(S) then
          BalCancelPending('the server refused to move ' + Live[S].Name);
      end;
      if Kind in [BK_VOLUNTEER, BK_JOIN] then
        Say(S, '[Balance] The team change did not work: ' + Why + '.', CLR_WARN)
      else if (Kind = BK_ADMIN) and SlotValid(By) then
        Say(By, Format('[Balance] %s was not moved: %s.', [Live[S].Name, Why]), CLR_WARN)
      else if (Kind = BK_ADMIN) and (By = 0) then
        WriteServer(Format('[Balance] %s was not moved: %s.', [Live[S].Name, Why]));
    end;
  end;
end;

{ still worth doing? The situation may have changed while the move waited for a death. }
function TZSEngine.BalPendingHelps: Boolean;
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, i, k, t: LongInt;
  P: TBalParams;
  Ch: TBalTeamValues;
  Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D0, D1: Double;
  Spread0: LongInt;
begin
  if BalPlanStarted(Bal.Pending) then
    Exit(True);
  D0 := BalGather(Cands, TeamNo, N, P, Ch);
  BalTotals(Cands, N, Pow, Cnt);
  Spread0 := BalSpread(Cnt, N);
  if Bal.Pending.CountFix then
    Exit(Spread0 > Cfg.BalanceMaxCountDiff);
  for i := 0 to High(Cands) do
    for k := 0 to Bal.Pending.Count - 1 do
      if Cands[i].Id = Bal.Pending.Slot[k] then
      begin
        t := BalTeamIndexOf(TeamNo, N, Bal.Pending.Team[k]);
        if t >= 0 then
          Cands[i].Team := t;
      end;
  D1 := BalMatchImbalance(Cands, N, P, Ch);
  Result := D1 <= D0 - Cfg.BalanceMinGain / 200;
end;

procedure TZSEngine.BalPendingSend(k: LongInt; DeadOnly: Boolean);
var
  S: LongInt;
begin
  S := Bal.Pending.Slot[k];
  BalSend(S, Bal.Pending.Team[k], BK_AUTO, DeadOnly, Bal.Pending.FavTeam, Bal.Pending.Before, Bal.Pending.After, 0);
end;

procedure TZSEngine.BalSchedule(const Move: TBalMove; const Cands: TBalCandArray; const TeamNo: TBalTeamNos;
  TeamCount: LongInt; const Ch: TBalTeamValues; CountFix: Boolean);
var
  k, S, Fav: LongInt;
  Why: AnsiString;
begin
  Fav := BalFavored(Ch, TeamCount);
  Bal.Pending.Active := True;
  Bal.Pending.CountFix := CountFix;
  Bal.Pending.Slot[0] := Cands[Move.A].Id;
  Bal.Pending.Team[0] := TeamNo[Move.ToTeam];
  Bal.Pending.Count := 1;
  if Move.Kind = BM_SWAP then
  begin
    Bal.Pending.Slot[1] := Cands[Move.B].Id;
    Bal.Pending.Team[1] := TeamNo[Cands[Move.A].Team];
    Bal.Pending.Count := 2;
  end;
  for k := 0 to Bal.Pending.Count - 1 do
  begin
    Bal.Pending.JoinTick[k] := Live[Bal.Pending.Slot[k]].JoinTick;
    Bal.Pending.Done[k] := False;
  end;
  Bal.Pending.Created := GameTick;
  if Match.Survival then
    Bal.Pending.Deadline := GameTick + 180 * TICKS_PER_SECOND
  else
    Bal.Pending.Deadline := GameTick + Cfg.BalancePendingMaxSeconds * TICKS_PER_SECOND;
  Bal.Pending.FavTeam := TeamNo[Fav];
  Bal.Pending.Before := Ch[Fav];
  Bal.Pending.After := Move.After;
  if CountFix then
    Why := 'the teams have uneven numbers'
  else
    Why := Format('%s is stronger (%s)', [TeamTitle(TeamNo[Fav]), BalChanceText(Ch, TeamNo, TeamCount)]);
  if Move.Kind = BM_SWAP then
    BalNote(Format('%s: %s and %s swap teams', [Why, Live[Bal.Pending.Slot[0]].Name, Live[Bal.Pending.Slot[1]].Name]))
  else
    BalNote(Format('%s: %s moves to %s', [Why, Live[Bal.Pending.Slot[0]].Name, TeamTitle(Bal.Pending.Team[0])]));
  { a flag carrier is never moved alive: his move always waits for the death }
  for k := 0 to Bal.Pending.Count - 1 do
  begin
    S := Bal.Pending.Slot[k];
    if not Live[S].Alive then
      BalPendingSend(k, True)
    else if Cfg.BalanceMoveOnDeath or Match.Survival or (Live[S].Flags and EF_A_FLAGGER <> 0) then
      Say(S, Format('[Balance] %s: you will play for %s after your next death.', [Why, TeamTitle(Bal.Pending.Team[k])]),
        CLR_WARN)
    else
      BalPendingSend(k, False);
  end;
end;

procedure TZSEngine.BalPendingTimers;
var
  k, S: LongInt;
  MustFinish: Boolean;
begin
  if not Bal.Pending.Active then
    Exit;
  for k := 0 to Bal.Pending.Count - 1 do
  begin
    S := Bal.Pending.Slot[k];
    if Bal.Pending.Done[k] then
      Continue;
    if not SlotValid(S) or (Live[S].JoinTick <> Bal.Pending.JoinTick[k]) or (Live[S].Team = TEAM_SPEC) then
    begin
      BalCancelPending('a player of it left the game');
      Exit;
    end;
  end;
  { a carrier may have dropped the flag, or a player respawned before a move for the dead reached
    him: the rest of a started swap goes as soon as it can }
  BalSendRest(Self);
  if GameTick < Bal.Pending.Deadline then
    Exit;
  MustFinish := BalPlanMustFinish(Bal);
  if Match.Survival then
  begin
    { a living player is never moved in survival: a count fix or a swap under way waits for the deaths }
    if not MustFinish then
      BalCancelPending('nobody died in time');
    Exit;
  end;
  if not BalPendingHelps then
  begin
    BalCancelPending('the teams changed meanwhile');
    Exit;
  end;
  { a flag carrier is never moved alive: a plan that may still be given up goes before any part of
    it is sent, so no half of a swap is left behind }
  if not MustFinish then
    for k := 0 to Bal.Pending.Count - 1 do
    begin
      S := Bal.Pending.Slot[k];
      if not Bal.Pending.Done[k] and (Bal.Slots[S].MoveKind = BK_NONE) and Live[S].Alive and
         (Live[S].Flags and EF_A_FLAGGER <> 0) then
      begin
        BalCancelPending(Live[S].Name + ' carries a flag');
        Exit;
      end;
    end;
  for k := 0 to Bal.Pending.Count - 1 do
  begin
    S := Bal.Pending.Slot[k];
    if Bal.Pending.Done[k] or (Bal.Slots[S].MoveKind <> BK_NONE) or
       (Live[S].Alive and (Live[S].Flags and EF_A_FLAGGER <> 0)) then
      Continue;
    BalPendingSend(k, False);
  end;
end;

{ ---------------- events ---------------- }

procedure TZSEngine.BalOnKill(K, V, Tick: LongInt);
var
  SK, SV, Ex, D, Skill: Double;
  Games, j, T: LongInt;
begin
  if not SlotValid(V) then
    Exit;
  { the form: every kill between humans of different teams is a small Elo duel }
  if TeamGame and (K <> V) and SlotValid(K) and Live[K].Human and Live[V].Human and
     (Live[K].Team <> Live[V].Team) then
  begin
    SK := BalBase(K, Skill, Games) + Bal.Slots[K].Form;
    SV := BalBase(V, Skill, Games) + Bal.Slots[V].Form;
    Ex := 1 / (1 + Power(10, EnsureRange((SV - SK) / 400, -8.0, 8.0)));
    D := Cfg.BalanceFormStep * (1 - Ex);
    Bal.Slots[K].Form := Bal.Slots[K].Form + D;
    Bal.Slots[V].Form := Bal.Slots[V].Form - D;
  end;
  { a move that waited for this death happens now; survival kills a player who changed the team,
    that death belongs to the move itself }
  if Live[V].TeamSinceTick = Tick then
    Exit;
  if (Bal.Slots[V].WaitTeam > 0) and (Bal.Slots[V].MoveKind = BK_NONE) then
  begin
    T := Bal.Slots[V].WaitTeam;
    Bal.Slots[V].WaitTeam := 0;
    if Live[V].Team <> T then
      BalSend(V, T, BK_ADMIN, True, Bal.Slots[V].MoveFav, Bal.Slots[V].MoveBefore, Bal.Slots[V].MoveAfter,
        Bal.Slots[V].WaitBy);
  end;
  if not Bal.Pending.Active then
    Exit;
  for j := 0 to Bal.Pending.Count - 1 do
    if (Bal.Pending.Slot[j] = V) and not Bal.Pending.Done[j] and (Bal.Slots[V].MoveKind = BK_NONE) then
    begin
      if not BalanceActive or not BalPendingHelps then
      begin
        BalCancelPending('the teams changed meanwhile');
        Exit;
      end;
      BalPendingSend(j, True);
    end;
end;

procedure TZSEngine.BalOnFlag(S, Kind: LongInt);
begin
  if not SlotValid(S) or not Live[S].Human then
    Exit;
  case Kind of
    FLAG_SCORE: Bal.Slots[S].Form := Bal.Slots[S].Form + 1.5 * Cfg.BalanceFormStep;
    FLAG_RETURN: Bal.Slots[S].Form := Bal.Slots[S].Form + 0.5 * Cfg.BalanceFormStep;
    FLAG_GRAB:
      { a count fix, or a swap already under way, waits for the carrier's death instead }
      if BalInPending(S) and not BalPlanMustFinish(Bal) then
        BalCancelPending(Live[S].Name + ' took a flag');
  end;
end;

procedure TZSEngine.BalOnJoin(S: LongInt);
var
  k, n: LongInt;
begin
  BalResetSlot(S);
  Bal.Slots[S].ReviewUntil := GameTick + Cfg.BalanceJoinReviewSeconds * TICKS_PER_SECOND;
  if (Live[S].Team >= TEAM_ALPHA) and (Live[S].Team <= TEAM_DELTA) then
    Bal.Slots[S].LastTeam := Live[S].Team;
  { the game thread placed this join: the note waits here until the player exists }
  n := Length(Bal.Expected);
  for k := 0 to n - 1 do
    if ((Bal.Expected[k].Slot = S) or (Bal.Expected[k].Slot = 0)) and (Bal.Expected[k].Team = Live[S].Team) then
    begin
      if Bal.Expected[k].Note and Live[S].Human then
        Bal.Slots[S].JoinNote := Format('%s needed a player, so you play for %s.',
          [TeamTitle(Live[S].Team), TeamTitle(Live[S].Team)]);
      Bal.Expected[k] := Bal.Expected[n - 1];
      SetLength(Bal.Expected, n - 1);
      Break;
    end;
  if Bal.Slots[S].JoinNote <> '' then
  begin
    Say(S, '[Balance] ' + Bal.Slots[S].JoinNote, CLR_HINT);
    Bal.Slots[S].JoinNote := '';
  end;
  Bal.Dirty := True;
end;

procedure TZSEngine.BalOnLeave(S: LongInt);
begin
  if not SlotValid(S) then
    Exit;
  if Live[S].Human then
    BalRemember(S);
  if BalInPending(S) then
    BalCancelPending(Live[S].Name + ' left');
  BalResetSlot(S);
  Bal.Dirty := True;
end;

procedure TZSEngine.BalOnTeam(S, NewTeam: LongInt);
var
  k, n: LongInt;
begin
  Bal.Slots[S].TeamSince := GameTick;
  Bal.Slots[S].WaitTeam := 0;
  if (NewTeam >= TEAM_ALPHA) and (NewTeam <= TEAM_DELTA) then
    Bal.Slots[S].LastTeam := NewTeam;
  n := Length(Bal.Expected);
  for k := 0 to n - 1 do
    if (Bal.Expected[k].Slot = S) and (Bal.Expected[k].Team = NewTeam) then
    begin
      Bal.Expected[k] := Bal.Expected[n - 1];
      SetLength(Bal.Expected, n - 1);
      Break;
    end;
  if (NewTeam = TEAM_SPEC) and BalInPending(S) then
    BalCancelPending(Live[S].Name + ' went to the spectators');
  Bal.Dirty := True;
end;

{ why a player may not go back yet to the team the balance moved them from }
function TZSEngine.BalLockText(S: LongInt): AnsiString;
begin
  Result := Format('[Balance] You were moved from %s a moment ago: you can go back in %s.',
    [TeamTitle(Bal.Slots[S].LockTeam), FormatDurationShort((Bal.Slots[S].LockUntil - GameTick) div TICKS_PER_SECOND + 1)]);
end;

procedure TZSEngine.BalTellRedirect(S, Asked, Given: LongInt);
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N: LongInt;
  P: TBalParams;
  Ch: TBalTeamValues;
begin
  if not SlotValid(S) or not Live[S].Human then
    Exit;
  BalGather(Cands, TeamNo, N, P, Ch);
  if (Bal.Slots[S].LockTeam = Asked) and (Bal.Slots[S].LockUntil > GameTick) then
    Say(S, BalLockText(S), CLR_WARN)
  else if Given < TEAM_ALPHA then
    Say(S, Format('[Balance] %s would make the teams uneven, you stay (%s). !bal shows the teams.',
      [TeamTitle(Asked), BalChanceText(Ch, TeamNo, N)]), CLR_WARN)
  else
    Say(S, Format('[Balance] %s needs a player, so you play for %s (%s).',
      [TeamTitle(Given), TeamTitle(Given), BalChanceText(Ch, TeamNo, N)]), CLR_HINT);
end;

procedure TZSEngine.EvTeamRequest(var E: TZSEvent);
var
  n, S, Asked, Given: LongInt;
begin
  Bal.SeenId := Max(Bal.SeenId, E.I[0]);
  S := E.Slot;
  Asked := E.I[1];
  Given := E.I[2];
  if (Given >= TEAM_ALPHA) and (Given <= TEAM_DELTA) and not (SlotValid(S) and (Live[S].Team = Given)) then
  begin
    n := Length(Bal.Expected);
    SetLength(Bal.Expected, n + 1);
    Bal.Expected[n].Id := E.I[0];
    Bal.Expected[n].Slot := S;
    Bal.Expected[n].Team := Given;
    Bal.Expected[n].Power := E.F[0];
    Bal.Expected[n].Tick := GameTick;
    Bal.Expected[n].Requested := Asked;
    Bal.Expected[n].Note := Given <> Asked;
  end;
  { a player who is already on the server hears about it now, a new one once the join is done }
  if (Given <> Asked) and SlotValid(S) and (E.I[3] >= 0) and (E.I[3] <= TEAM_SPEC) then
    BalTellRedirect(S, Asked, Given);
  Bal.Dirty := True;
end;

procedure TZSEngine.BalExpire;
var
  k: LongInt;
begin
  k := 0;
  while k < Length(Bal.Expected) do
    if GameTick - Bal.Expected[k].Tick > BAL_EXPECT_TICKS then
    begin
      Bal.Expected[k] := Bal.Expected[High(Bal.Expected)];
      SetLength(Bal.Expected, Length(Bal.Expected) - 1);
      Bal.Dirty := True;
    end
    else
      Inc(k);
  k := 0;
  while k < Length(Bal.Memory) do
    if Bal.Memory[k].Expires < Now then
    begin
      Bal.Memory[k] := Bal.Memory[High(Bal.Memory)];
      SetLength(Bal.Memory, Length(Bal.Memory) - 1);
    end
    else
      Inc(k);
  for k := 1 to MAX_PLAYERS do
    if (Bal.Slots[k].MoveKind <> BK_NONE) and (GameTick - Bal.Slots[k].MoveSent > BAL_MOVE_TIMEOUT) then
      Bal.Slots[k].MoveKind := BK_NONE;
end;

{ ---------------- joins placed again ---------------- }

procedure TZSEngine.BalReviewJoins;
var
  S, Idx, Id, k, Mem, T, Me, Best, i: LongInt;
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N: LongInt;
  P: TBalParams;
  Ch: TBalTeamValues;
  Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D0, D1, BestD: Double;
  Spread0: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active or not Live[S].Human or Bal.Slots[S].Reviewed then
      Continue;
    { a slow Steam answer must not cost the player their locks: wait for the account }
    if Identity.IsPending(S) then
      Continue;
    { back within RejoinMemoryMinutes: the balance picks up where it left off as soon as the account is
      known - however long Steam took, and whether the player is in a team yet or not }
    if not Bal.Slots[S].Recalled then
    begin
      Bal.Slots[S].Recalled := True;
      Idx := Identity.ProfileIndex(S);
      Mem := -1;
      if DB.Valid(Idx) then
      begin
        Id := DB.Profiles[Idx]^.ID;
        for k := 0 to High(Bal.Memory) do
          if (Bal.Memory[k].ProfileId = Id) and (Bal.Memory[k].Expires >= Now) then
            Mem := k;
      end;
      if Mem >= 0 then
      begin
        if Bal.Memory[Mem].MapSerial = FMapSerial then
        begin
          Bal.Slots[S].Form := Bal.Memory[Mem].Form;
          Bal.Slots[S].FormSince := Bal.Memory[Mem].FormSince;
        end;
        if Bal.Memory[Mem].ImmuneUntil > Now then
          Bal.Slots[S].ImmuneUntil := GameTick + Round((Bal.Memory[Mem].ImmuneUntil - Now) * 86400 * TICKS_PER_SECOND);
        if Bal.Memory[Mem].LockUntil > Now then
        begin
          Bal.Slots[S].LockTeam := Bal.Memory[Mem].LockTeam;
          Bal.Slots[S].LockUntil := GameTick + Round((Bal.Memory[Mem].LockUntil - Now) * 86400 * TICKS_PER_SECOND);
        end;
        Bal.Slots[S].ReturnTeam := Bal.Memory[Mem].Team;
        Bal.Dirty := True;
      end;
    end;
    { an account of Exclude is not moved after the join either (asked only now: its number is known) }
    if BalExcludedAccount(S) then
    begin
      Bal.Slots[S].Reviewed := True;
      Continue;
    end;
    T := Live[S].Team;
    if (T < TEAM_ALPHA) or (T > TEAM_DELTA) then
    begin
      { not in a team yet: the join is looked at when the player enters one within JoinReviewSeconds;
        a lock holds by itself, the placing of joins keeps to it }
      if Bal.Slots[S].ReviewUntil < GameTick then
        Bal.Slots[S].Reviewed := True;
      Continue;
    end;
    Bal.Slots[S].Reviewed := True;
    { back in the team the balance moved the player away from: to the team played for before }
    if BalanceActive and (Bal.Slots[S].LockUntil > GameTick) and (Bal.Slots[S].LockTeam = T) and
       (BalHumansOnTeams >= Cfg.BalanceMinPlayers) and
       (Bal.Slots[S].ReturnTeam >= TEAM_ALPHA) and (Bal.Slots[S].ReturnTeam <> T) and
       (Live[S].Flags and EF_A_FLAGGER = 0) then
    begin
      Bal.Slots[S].JoinNote := Format('You played for %s before you left, so you play for %s again.',
        [TeamTitle(Bal.Slots[S].ReturnTeam), TeamTitle(Bal.Slots[S].ReturnTeam)]);
      { a survival round may have begun since the join: a living player is not moved }
      BalSend(S, Bal.Slots[S].ReturnTeam, BK_REVIEW, Match.Survival, 0, 0, 0, 0);
      Continue;
    end;
    { the join itself is placed again only within JoinReviewSeconds }
    if (Bal.Slots[S].ReviewUntil < GameTick) or not BalanceActive or not Cfg.BalanceAssignJoins then
      Continue;
    { the join was placed without knowing the player; now the account is known }
    if Live[S].MatchKills + Live[S].MatchDeaths + Live[S].MatchCaps > 0 then
      Continue;
    { a move on its way changes the teams in a moment: judged now, two joins of the same second
      would both be sent to the smaller team. This one is looked at again a second later. }
    if BalMoveUnderWay(Bal) then
    begin
      Bal.Slots[S].Reviewed := False;
      Continue;
    end;
    D0 := BalGather(Cands, TeamNo, N, P, Ch);
    if (BalHumans(Cands) < 2) or (BalHumans(Cands) < Cfg.BalanceMinPlayers) then
      Continue;
    Me := -1;
    for i := 0 to High(Cands) do
      if Cands[i].Id = S then
        Me := i;
    if Me < 0 then
      Continue;
    BalTotals(Cands, N, Pow, Cnt);
    Spread0 := BalSpread(Cnt, N);
    Best := -1;
    BestD := D0;
    for k := 0 to N - 1 do
    begin
      if k = Cands[Me].Team then
        Continue;
      Cands[Me].Team := k;
      BalTotals(Cands, N, Pow, Cnt);
      D1 := BalMatchImbalance(Cands, N, P, Ch);
      if (BalSpread(Cnt, N) <= Max(Cfg.BalanceMaxCountDiff, Spread0)) and (D1 < BestD) then
      begin
        BestD := D1;
        Best := k;
      end;
      Cands[Me].Team := BalTeamIndexOf(TeamNo, N, T);
    end;
    if (Best >= 0) and (BestD < D0 - Cfg.BalanceJoinTolerance / 100) and (Live[S].Flags and EF_A_FLAGGER = 0) then
    begin
      BalGather(Cands, TeamNo, N, P, Ch);
      Bal.Slots[S].JoinNote := '';
      BalSend(S, TeamNo[Best], BK_REVIEW, Match.Survival, TeamNo[BalFavored(Ch, N)], Ch[BalFavored(Ch, N)], BestD, 0);
    end;
  end;
end;

{ ---------------- corrections ---------------- }

{ a request for a volunteer goes from the biggest (or strongest) team to the smallest (or weakest) }
procedure BalRequestTeams(const Ch: TBalTeamValues; const Cnt: TBalTeamCounts; TeamCount: LongInt; CountFix: Boolean;
  out From, Into: LongInt);
var
  t: LongInt;
begin
  From := 0;
  Into := 0;
  for t := 1 to TeamCount - 1 do
    if CountFix then
    begin
      if Cnt[t] > Cnt[From] then
        From := t;
      if Cnt[t] < Cnt[Into] then
        Into := t;
    end
    else
    begin
      if Ch[t] > Ch[From] then
        From := t;
      if Ch[t] < Ch[Into] then
        Into := t;
    end;
end;

{ A switch helps when the chances even out by half of MinGain, when they get within Target from
  above it, or when the numbers get closer without making the chances worse than allowed. }
function TZSEngine.BalSwitchHelps(D0, D1: Double; Spread0, Spread1: LongInt): Boolean;
begin
  Result := BalSwitchHelpful(D0, D1, Spread0, Spread1, (Cfg.BalanceTarget - 50) / 100, Cfg.BalanceMinGain / 100);
end;

{ Could one human of team From even the match by going to Into? Three against two equal players,
  for example, cannot be helped by a volunteer: the switch only turns the sides around. }
function TZSEngine.BalVolunteerCanHelp(var Cands: TBalCandArray; TeamCount: LongInt; const P: TBalParams;
  const TeamNo: TBalTeamNos; From, Into: LongInt; D0: Double; Spread0: LongInt): Boolean;
var
  i, S, Spread1, Sq0, Sq1: LongInt;
  Ch, Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D1: Double;
  Closer: Boolean;
begin
  Result := False;
  BalTotals(Cands, TeamCount, Pow, Cnt);
  Sq0 := BalSumSq(Cnt, TeamCount);
  for i := 0 to High(Cands) do
  begin
    S := Cands[i].Id;
    { in survival only the dead are asked (a switch would cost a living player his life) }
    if (Cands[i].Team <> From) or not Live[S].Human or (Match.Survival and Live[S].Alive) then
      Continue;
    if (Bal.Slots[S].LockTeam = TeamNo[Into]) and (Bal.Slots[S].LockUntil > GameTick) then
      Continue;
    Cands[i].Team := Into;
    BalTotals(Cands, TeamCount, Pow, Cnt);
    Spread1 := BalSpread(Cnt, TeamCount);
    Sq1 := BalSumSq(Cnt, TeamCount);
    D1 := BalMatchImbalance(Cands, TeamCount, P, Ch);
    Cands[i].Team := From;
    Closer := BalSizesCloser(Spread0, Cfg.BalanceMaxCountDiff, Sq0, Sq1);
    if ((Spread1 <= Cfg.BalanceMaxCountDiff) or (Spread1 < Spread0) or Closer) and
       (BalSwitchHelps(D0, D1, Spread0, Spread1) or Closer) then
      Exit(True);
  end;
end;

procedure TZSEngine.BalAskVolunteers(const Ch: TBalTeamValues; const Cnt: TBalTeamCounts; const TeamNo: TBalTeamNos;
  TeamCount: LongInt; CountFix: Boolean);
var
  From, Into, S: LongInt;
  Text: AnsiString;
begin
  BalRequestTeams(Ch, Cnt, TeamCount, CountFix, From, Into);
  Bal.RequestDone := True;
  Bal.RequestFrom := TeamNo[From];
  Bal.RequestTo := TeamNo[Into];
  Bal.RequestUntil := GameTick + Cfg.BalanceVolunteerSeconds * TICKS_PER_SECOND;
  if CountFix then
    Text := Format('[Balance] %s has %d players, %s %d. Type !switch within %d s to play for %s.',
      [TeamTitle(TeamNo[From]), Cnt[From], TeamTitle(TeamNo[Into]), Cnt[Into], Cfg.BalanceVolunteerSeconds,
       TeamTitle(TeamNo[Into])])
  else
    Text := Format('[Balance] %s is stronger (%s). Type !switch within %d s to play for %s.',
      [TeamTitle(TeamNo[From]), BalChanceText(Ch, TeamNo, TeamCount), Cfg.BalanceVolunteerSeconds, TeamTitle(TeamNo[Into])]);
  { in survival a living player could only switch by dying: the dead are asked }
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and (Live[S].Team = Bal.RequestFrom) and
       not (Match.Survival and Live[S].Alive) then
      Say(S, Text, CLR_HINT);
  BalNote(Format('asked %s for a volunteer', [TeamTitle(TeamNo[From])]));
end;

{ Only flag carriers could even the numbers: the one whose move helps most goes at his next death,
  which a count fix waits for. }
function BalCarrierMove(E: TZSEngine; const Cands: TBalCandArray; TeamCount: LongInt; const P: TBalParams;
  IgnorePlan: Boolean; out Move: TBalMove): Boolean;
var
  Work: TBalCandArray;
  i: LongInt;
  Soft: Double;
begin
  Work := Copy(Cands);
  for i := 0 to High(Work) do
    Work[i].Movable := BalProtection(E, Work[i].Id, IgnorePlan, Soft) = 'carries a flag';
  Result := BalBestChange(Work, TeamCount, P, E.Cfg.BalanceMaxCountDiff, 0, 0, True, False, Move);
end;

{ who keeps the balance from a change: the protected players of the biggest team (CountFix) or of
  the stronger one, each with the reason }
function BalProtectedText(E: TZSEngine; const Cands: TBalCandArray; TeamCount: LongInt; const Ch: TBalTeamValues;
  CountFix, IgnorePlan: Boolean): AnsiString;
var
  Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  i, t, Hi, Fav: LongInt;
  Why: AnsiString;
  Soft: Double;
begin
  Result := '';
  BalTotals(Cands, TeamCount, Pow, Cnt);
  Hi := 0;
  for t := 0 to TeamCount - 1 do
    Hi := Max(Hi, Cnt[t]);
  Fav := BalFavored(Ch, TeamCount);
  for i := 0 to High(Cands) do
  begin
    t := Cands[i].Team;
    if (t < 0) or (t >= TeamCount) or (CountFix and (Cnt[t] <> Hi)) or (not CountFix and (t <> Fav)) then
      Continue;
    Why := BalProtection(E, Cands[i].Id, IgnorePlan, Soft);
    if Why = '' then
      Continue;
    if Result <> '' then
      Result := Result + ', ';
    Result := Result + Format('%s (%s)', [E.Live[Cands[i].Id].Name, Why]);
  end;
  if Result = '' then
    Result := 'nobody';
end;

procedure TZSEngine.BalCheck;
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, Spread, From, Into, S, k, t: LongInt;
  P: TBalParams;
  Ch, Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D, ThresholdD, TargetD, GainD: Double;
  CountFix, ChanceFix, Warmup, Found, Waits: Boolean;
  Move: TBalMove;
  Why: AnsiString;
begin
  Bal.LastCheckTick := GameTick;
  D := BalGather(Cands, TeamNo, N, P, Ch);
  { survival: an admin's move that waits for a death counts as made. Judged without it, the balance would
    move a third player, and the death would then leave the teams uneven the other way round. }
  Waits := False;
  for k := 0 to High(Cands) do
    if Bal.Slots[Cands[k].Id].WaitTeam > 0 then
    begin
      t := BalTeamIndexOf(TeamNo, N, Bal.Slots[Cands[k].Id].WaitTeam);
      if t < 0 then
        Continue;
      Cands[k].Team := t;
      Waits := True;
    end;
  if Waits then
    D := BalMatchImbalance(Cands, N, P, Ch);
  if BalHumans(Cands) < Cfg.BalanceMinPlayers then
  begin
    Bal.ChanceSince := 0;
    Bal.CountSince := 0;
    Exit;
  end;
  BalTotals(Cands, N, Pow, Cnt);
  Spread := BalSpread(Cnt, N);
  ThresholdD := (Cfg.BalanceThreshold - 50) / 100;
  TargetD := (Cfg.BalanceTarget - 50) / 100;
  GainD := Cfg.BalanceMinGain / 100;
  if Spread > Cfg.BalanceMaxCountDiff then
  begin
    if Bal.CountSince = 0 then
    begin
      Bal.CountSince := GameTick;
      { new uneven numbers get their own call for a volunteer, even when the chances had one }
      Bal.RequestDone := False;
    end;
  end
  else
    Bal.CountSince := 0;
  { Method = map knows nothing about the players at the start of a map }
  Warmup := SameText(Trim(Cfg.BalanceMethod), 'map') and
    (GameTick - Match.StartTick < Round(Cfg.BalanceMapWarmupMinutes * 60 * TICKS_PER_SECOND));
  if (D > ThresholdD) and not Warmup then
  begin
    if Bal.ChanceSince = 0 then
      Bal.ChanceSince := GameTick;
  end
  else
  begin
    { above Threshold all the time for SustainSeconds: a single moment above it is no reason to move anybody }
    Bal.ChanceSince := 0;
    if (D <= TargetD) and (Spread <= Cfg.BalanceMaxCountDiff) then
    begin
      Bal.RequestDone := False;
      Bal.NoChangeNoted := False;
    end;
  end;
  CountFix := (Bal.CountSince > 0) and (GameTick - Bal.CountSince >= Cfg.BalanceLeaveGraceSeconds * TICKS_PER_SECOND);
  ChanceFix := (Bal.ChanceSince > 0) and (GameTick - Bal.ChanceSince >= Cfg.BalanceSustainSeconds * TICKS_PER_SECOND);
  if not (CountFix or ChanceFix) then
    Exit;
  if Bal.Pending.Active or (Bal.RequestUntil > GameTick) then
    Exit;
  { a move on its way (an admin's, a volunteer's) changes the teams in a moment: the next check sees
    the teams it leaves }
  for S := 1 to MAX_PLAYERS do
    if Bal.Slots[S].MoveKind <> BK_NONE then
      Exit;
  if not BalMayMove(CountFix, Why) then
    Exit;
  if Cfg.BalanceVolunteers and not Bal.RequestDone then
  begin
    BalRequestTeams(Ch, Cnt, N, CountFix, From, Into);
    if BalVolunteerCanHelp(Cands, N, P, TeamNo, From, Into, D, Spread) then
    begin
      BalAskVolunteers(Ch, Cnt, TeamNo, N, CountFix);
      Exit;
    end;
    { nobody could do it alone: the balance chooses at once }
    Bal.RequestDone := True;
  end;
  Found := BalBestChange(Cands, N, P, Cfg.BalanceMaxCountDiff, TargetD, GainD, CountFix, not CountFix, Move);
  { uneven numbers are always fixed: a protection that is no hard rule gives way when nobody free can
    go, and when only a flag carrier can, he goes at his next death }
  if not Found and CountFix then
    Found := BalBestCountFix(Cands, N, P, Cfg.BalanceMaxCountDiff, Move);
  if not Found and CountFix then
    Found := BalCarrierMove(Self, Cands, N, P, False, Move);
  if not Found then
  begin
    if not Bal.NoChangeNoted then
    begin
      Bal.NoChangeNoted := True;
      if CountFix then
        BalNote(Format('no fair change for %s, protected: %s', [BalChanceText(Ch, TeamNo, N),
          BalProtectedText(Self, Cands, N, Ch, True, False)]))
      else
        BalNote(Format('no fair change for %s', [BalChanceText(Ch, TeamNo, N)]));
    end;
    Exit;
  end;
  BalSchedule(Move, Cands, TeamNo, N, Ch, CountFix);
end;

procedure TZSEngine.BalPredictionSample;
var
  Cands: TBalCandArray;
  TeamNo: TBalTeamNos;
  N: LongInt;
  P: TBalParams;
  Ch: TBalTeamValues;
begin
  if GameTick - Bal.PredTick < BAL_SAMPLE_TICKS then
    Exit;
  Bal.PredTick := GameTick;
  BalGather(Cands, TeamNo, N, P, Ch);
  if (N <> 2) or (BalHumans(Cands) < Cfg.BalanceMinPlayers) then
    Exit;
  Bal.PredSum := Bal.PredSum + Ch[0];
  Inc(Bal.PredCount);
end;

procedure TZSEngine.BalanceSecond;
begin
  BalExpire;
  if not BalanceActive then
  begin
    if Bal.Pending.Active then
      BalCancelPending('the balance is off');
    Bal.ChanceSince := 0;
    Bal.CountSince := 0;
    Bal.RequestUntil := 0;
    { the start of this map has passed: /bal on later in the map does not deal the teams anew }
    if (Bal.MapStartTick > 0) and (GameTick >= Bal.MapStartTick) then
      Bal.MapStartTick := 0;
    BalRefreshSnapshot;
    Exit;
  end;
  BalPredictionSample;
  BalReviewJoins;
  BalPendingTimers;
  if (Bal.RequestUntil > 0) and (GameTick >= Bal.RequestUntil) then
  begin
    { nobody volunteered in time: the next check chooses }
    Bal.RequestUntil := 0;
    Bal.LastCheckTick := BAL_NEVER;
  end;
  if (Bal.MapStartTick > 0) and (GameTick >= Bal.MapStartTick) then
    BalMapStartFix;
  if GameTick - Bal.LastCheckTick >= Cfg.BalanceCheckSeconds * TICKS_PER_SECOND then
    BalCheck;
  BalRefreshSnapshot;
end;

{ ---------------- map start ---------------- }

procedure TZSEngine.BalMapStart;
var
  S: LongInt;
begin
  { A move on its way stays: main.pas answers it on the new map, and the answer still locks the way
    back and counts the move (BalExpire forgets one that is never answered). So does an admin's move
    that waits for the player's death. }
  for S := 1 to MAX_PLAYERS do
  begin
    Bal.Slots[S].Form := 0;
    Bal.Slots[S].FormSince := GameTick;
  end;
  { a swap with one half done is finished on the new map, where its teams would otherwise stay
    uneven: the rest goes at once (in survival at the next death); any other plan is dropped, and
    the players who waited for it hear so }
  if not BalPlanStarted(Bal.Pending) then
    BalCancelPending('a new map started');
  Bal.Expected := nil;
  Bal.RequestUntil := 0;
  Bal.RequestDone := False;
  Bal.ChanceSince := 0;
  Bal.CountSince := 0;
  Bal.MovesThisMap := 0;
  Bal.NoChangeNoted := False;
  Bal.PredSum := 0;
  Bal.PredCount := 0;
  Bal.PredTick := GameTick;
  Bal.RefDone := False;
  Bal.MapStartTick := 0;
  { survival would kill every player the start moves }
  if Cfg.BalanceEnabled and TeamGame and not Match.Survival and not SameText(Trim(Cfg.BalanceMapStart), 'keep') then
    Bal.MapStartTick := GameTick + Max(1, Cfg.BalanceMapStartSeconds) * TICKS_PER_SECOND;
  Bal.Dirty := True;
end;

{ Moves every changed player at once. Kind BK_START or BK_ADMIN; returns how many were moved. }
function TZSEngine.BalApplyTeams(const Cands: TBalCandArray; const NewTeams: array of LongInt; const TeamNo: TBalTeamNos;
  TeamCount: LongInt; const ChBefore: TBalTeamValues; Kind, By: LongInt): LongInt;
var
  i, Fav: LongInt;
  Work: TBalCandArray;
  P: TBalParams;
  ChAfter: TBalTeamValues;
  DAfter: Double;
begin
  Result := 0;
  Work := Copy(Cands);
  for i := 0 to High(Work) do
    Work[i].Team := NewTeams[i];
  P := BalParamsFor(TeamCount);
  DAfter := BalMatchImbalance(Work, TeamCount, P, ChAfter);
  Fav := BalFavored(ChBefore, TeamCount);
  for i := 0 to High(Cands) do
    if (NewTeams[i] <> Cands[i].Team) and Live[Cands[i].Id].Human then
    begin
      BalSend(Cands[i].Id, TeamNo[NewTeams[i]], Kind, Match.Survival, TeamNo[Fav], ChBefore[Fav], DAfter, By);
      Inc(Result);
    end;
end;

procedure TZSEngine.BalMapStartFix;
var
  Cands, Work: TBalCandArray;
  TeamNo: TBalTeamNos;
  N, i, Step, Spread, Moved: LongInt;
  P: TBalParams;
  Ch, ChAfter, Pow: TBalTeamValues;
  Cnt: TBalTeamCounts;
  D, TargetD: Double;
  NewTeams, Alt: array of LongInt;
  Move: TBalMove;
  Tmp: LongInt;
  Mix, Found: Boolean;
  Seed: LongWord;
begin
  Bal.MapStartTick := 0;
  if not BalanceActive then
    Exit;
  { the rest of a swap from the last map, or a move on its way (a join placed again), changes the
    teams in a moment: the start looks at the teams it leaves, a second later - within the first
    half minute of the map; after that the regular checks see to the teams. Without the wait four
    against two became two against four: the join review and the start moved a player each. }
  if Bal.Pending.Active or BalMoveUnderWay(Bal) then
  begin
    if GameTick - Match.StartTick < 30 * TICKS_PER_SECOND then
      Bal.MapStartTick := GameTick + TICKS_PER_SECOND;
    Exit;
  end;
  D := BalGather(Cands, TeamNo, N, P, Ch);
  if BalHumans(Cands) < Cfg.BalanceMinPlayers then
    Exit;
  BalTotals(Cands, N, Pow, Cnt);
  Spread := BalSpread(Cnt, N);
  TargetD := (Cfg.BalanceTarget - 50) / 100;
  Mix := SameText(Trim(Cfg.BalanceMapStart), 'mix');
  { fix and shuffle leave even teams alone; mix gives every map new teams }
  if not Mix and (D <= TargetD) and (Spread <= Cfg.BalanceMaxCountDiff) then
    Exit;
  SetLength(NewTeams, Length(Cands));
  for i := 0 to High(Cands) do
    NewTeams[i] := Cands[i].Team;
  if Mix then
  begin
    { a new map starts fresh: every human may change team, except the excluded ones and a player
      whose last move is still on its way; a move that waited for a death is replaced }
    for i := 0 to High(Cands) do
    begin
      Bal.Slots[Cands[i].Id].WaitTeam := 0;
      Cands[i].Movable := Live[Cands[i].Id].Human and not Bal.Slots[Cands[i].Id].Excluded and
        not BalExcludedAccount(Cands[i].Id) and (Bal.Slots[Cands[i].Id].MoveKind = BK_NONE);
    end;
    Seed := LongWord(MonoMs and $FFFFFFFF) xor LongWord((Int64(GameTick) * Int64(2654435761)) and $FFFFFFFF);
    BalMixTeams(Cands, N, P, Cfg.BalanceMaxCountDiff, BAL_MIX_TRIES, TargetD, Seed, NewTeams);
    Moved := BalApplyTeams(Cands, NewTeams, TeamNo, N, Ch, BK_MIX, 0);
    Work := Copy(Cands);
    for i := 0 to High(Work) do
      Work[i].Team := NewTeams[i];
    BalMatchImbalance(Work, N, P, ChAfter);
    BalNote(Format('map start mix: %d players change team (%s before, %s after)', [Moved,
      BalChanceText(Ch, TeamNo, N), BalChanceText(ChAfter, TeamNo, N)]));
    if Cfg.BalanceAnnounce and (Moved > 0) then
      Broadcast(Format('[Balance] New map, new teams: %d player(s) change team (%s).',
        [Moved, BalChanceText(ChAfter, TeamNo, N)]), CLR_HINT);
    Exit;
  end;
  if SameText(Trim(Cfg.BalanceMapStart), 'shuffle') then
  begin
    { the best split with a price on every change, from the current line-up and from a fresh draft }
    SetLength(Alt, Length(Cands));
    for i := 0 to High(Cands) do
      Alt[i] := Cands[i].Team;
    BalRearrange(Cands, N, P, Cfg.BalanceMaxCountDiff, 0.02, False, NewTeams);
    BalRearrange(Cands, N, P, Cfg.BalanceMaxCountDiff, 0.02, True, Alt);
    Work := Copy(Cands);
    for i := 0 to High(Work) do
      Work[i].Team := Alt[i];
    Moved := 0;
    for i := 0 to High(Work) do
      if Alt[i] <> Cands[i].Team then
        Inc(Moved);
    D := BalMatchImbalance(Work, N, P, ChAfter) + 0.02 * Moved;
    for i := 0 to High(Work) do
      Work[i].Team := NewTeams[i];
    Moved := 0;
    for i := 0 to High(Work) do
      if NewTeams[i] <> Cands[i].Team then
        Inc(Moved);
    if D < BalMatchImbalance(Work, N, P, ChAfter) + 0.02 * Moved then
      for i := 0 to High(Alt) do
        NewTeams[i] := Alt[i];
  end
  else
  begin
    { the fewest changes that bring the chances to the target; uneven numbers are fixed even when
      a protection that is no hard rule has to give way }
    Work := Copy(Cands);
    for Step := 1 to 4 do
    begin
      BalTotals(Work, N, Pow, Cnt);
      Spread := BalSpread(Cnt, N);
      Found := BalBestChange(Work, N, P, Cfg.BalanceMaxCountDiff, TargetD, 0.02,
        Spread > Cfg.BalanceMaxCountDiff, Spread <= Cfg.BalanceMaxCountDiff, Move);
      if not Found and (Spread > Cfg.BalanceMaxCountDiff) then
        Found := BalBestCountFix(Work, N, P, Cfg.BalanceMaxCountDiff, Move);
      if not Found then
        Break;
      Tmp := Work[Move.A].Team;
      Work[Move.A].Team := Move.ToTeam;
      Work[Move.A].Movable := False;
      Work[Move.A].Soft := -1;
      if Move.Kind = BM_SWAP then
      begin
        Work[Move.B].Team := Tmp;
        Work[Move.B].Movable := False;
        Work[Move.B].Soft := -1;
      end;
      BalTotals(Work, N, Pow, Cnt);
      if (Move.After <= TargetD) and (BalSpread(Cnt, N) <= Cfg.BalanceMaxCountDiff) then
        Break;
    end;
    for i := 0 to High(Work) do
      NewTeams[i] := Work[i].Team;
  end;
  Moved := BalApplyTeams(Cands, NewTeams, TeamNo, N, Ch, BK_START, 0);
  if Moved > 0 then
  begin
    BalNote(Format('map start: %d players change team (%s)', [Moved, BalChanceText(Ch, TeamNo, N)]));
    if Cfg.BalanceAnnounce then
      Broadcast(Format('[Balance] New map: %d player(s) change team to even the match (%s before).',
        [Moved, BalChanceText(Ch, TeamNo, N)]), CLR_HINT);
  end;
end;
