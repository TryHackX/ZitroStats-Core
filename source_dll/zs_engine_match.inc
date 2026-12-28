{ zs_engine_match.inc - maps, matches, rounds and per-second accounting (part of zs_engine) }

function TZSEngine.DailyEntry: LongInt;
var
  Today, n: LongInt;
begin
  Today := DayKey(Now);
  n := Length(DB.Server.Daily);
  if (n > 0) and (DB.Server.Daily[n - 1].Day = Today) then
    Exit(n - 1);
  { a year of daily history is kept }
  if n >= 366 then
  begin
    Move(DB.Server.Daily[1], DB.Server.Daily[0], (n - 1) * SizeOf(TDailyStat));
    Result := n - 1;
  end
  else
  begin
    SetLength(DB.Server.Daily, n + 1);
    Result := n;
  end;
  FillChar(DB.Server.Daily[Result], SizeOf(TDailyStat), 0);
  DB.Server.Daily[Result].Day := Today;
  DB.TouchServer;
end;

{ the team with the most ticks, the first of equal ones; 0 without any }
function MainTeam(const Ticks: TTeamTicks): LongInt;
var
  t, Best: LongInt;
begin
  Result := 0;
  Best := 0;
  for t := TEAM_ALPHA to TEAM_DELTA do
    if Ticks[t] > Best then
    begin
      Best := Ticks[t];
      Result := t;
    end;
end;

function TZSEngine.LeaverIndex(ProfileId: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := -1;
  for k := 0 to High(Match.Leavers) do
    if Match.Leavers[k].ProfileId = ProfileId then
      Exit(k);
end;

{ The account of slot S leaves the running match: its time on each team is kept for the end of the
  match. Leaving, coming back and leaving again is one match: the stays add up in one entry. }
procedure TZSEngine.NoteLeaver(S, ProfileId: LongInt);
var
  k, t, Played: LongInt;
begin
  Played := 0;
  for t := TEAM_ALPHA to TEAM_DELTA do
    Inc(Played, Live[S].TeamTicks[t]);
  if Played <= 0 then
    Exit;
  k := LeaverIndex(ProfileId);
  if k < 0 then
  begin
    k := Length(Match.Leavers);
    SetLength(Match.Leavers, k + 1);
    Match.Leavers[k].ProfileId := ProfileId;
    FillChar(Match.Leavers[k].TeamTicks, SizeOf(Match.Leavers[k].TeamTicks), 0);
  end;
  for t := TEAM_ALPHA to TEAM_DELTA do
    Inc(Match.Leavers[k].TeamTicks[t], Live[S].TeamTicks[t]);
end;

{ the ticks the player of Slot spent on each team in this match: this stay, and the stays the account
  left earlier in the match }
procedure TZSEngine.MatchTicks(Slot: LongInt; out Ticks: TTeamTicks);
var
  t, k, Idx: LongInt;
begin
  for t := TEAM_ALPHA to TEAM_DELTA do
  begin
    Ticks[t] := Live[Slot].TeamTicks[t];
    if Live[Slot].Team = t then
      Inc(Ticks[t], Max(0, GameTick - Live[Slot].TeamSinceTick));
  end;
  Idx := Identity.StatsIndex(Slot);
  if not DB.Valid(Idx) then
    Exit;
  k := LeaverIndex(DB.Profiles[Idx]^.ID);
  if k >= 0 then
    for t := TEAM_ALPHA to TEAM_DELTA do
      Inc(Ticks[t], Match.Leavers[k].TeamTicks[t]);
end;

function TZSEngine.MatchTeamOf(Slot: LongInt): LongInt;
var
  Ticks: TTeamTicks;
begin
  Result := 0;
  if not SlotValid(Slot) then
    Exit;
  MatchTicks(Slot, Ticks);
  Result := MainTeam(Ticks);
end;

{ Hold the Flag scores a point for the team that holds the yellow flag at that moment, and the score
  is looked at once a second. The point goes to the human of Team who carried the flag since that
  last look (Since): the carrier now, else the one who lost it after Since - a point scored a moment
  before the carrier died or threw the flag is still his. The flag events give the grab and the drop
  to the tick; the position samples (five a second) cover a carrier whose grab the script did not
  see. 0 = no human carried it (a bot). }
function TZSEngine.HtfCarrier(Team, Since: LongInt): LongInt;
var
  S, Lost: LongInt;
begin
  Result := 0;
  Lost := 0;
  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active or not Live[S].Human or (Live[S].Team <> Team) then
      Continue;
    { carrying it now: a grab after the last sample and no drop since, or the last sample says so
      and no drop came after it }
    if Live[S].Alive and
       (((Live[S].FlagGrabTick > Live[S].FlagDropTick) and (Live[S].FlagGrabTick >= Live[S].SampleTick)) or
        ((Live[S].Flags and EF_A_FLAGGER <> 0) and (Live[S].FlagDropTick < Live[S].SampleTick))) then
      Exit(S);
    if (Live[S].FlagDropTick > Since) and (Live[S].FlagDropTick >= Live[S].FlagGrabTick) and
       (Live[S].FlagDropTick > Lost) then
    begin
      Lost := Live[S].FlagDropTick;
      Result := S;
    end;
  end;
end;

{ Whether players stay after a map: the players on the teams when it ended are looked at again
  STAY_CHECK_TICKS into the next map. A player who left and came back in between did not stay. }
procedure TZSEngine.StartStayCheck;
var
  S: LongInt;
begin
  FStay.MapIndex := -1;
  if (Match.MapIndex < 0) or (Match.MapIndex >= DB.MapCount) or not StatsOn then
    Exit;
  FStay.Humans := 0;
  for S := 1 to MAX_PLAYERS do
  begin
    FStay.Present[S] := Live[S].Active and Live[S].Human and (Live[S].Team <> TEAM_SPEC);
    if FStay.Present[S] then
      Inc(FStay.Humans);
  end;
  if FStay.Humans > 0 then
  begin
    FStay.MapIndex := Match.MapIndex;
    FStay.EndTick := GameTick;
  end;
end;

procedure TZSEngine.FinishStayCheck;
var
  S, M, Stayed: LongInt;
begin
  M := FStay.MapIndex;
  FStay.MapIndex := -1;
  if (M < 0) or (M >= DB.MapCount) then
    Exit;
  Stayed := 0;
  for S := 1 to MAX_PLAYERS do
    if FStay.Present[S] and Live[S].Active and Live[S].Human and (Live[S].JoinTick <= FStay.EndTick) then
      Inc(Stayed);
  Inc(DB.Maps[M].EndHumansSum, FStay.Humans);
  Inc(DB.Maps[M].StayedHumansSum, Stayed);
  Inc(DB.Maps[M].RetentionCount);
  DB.TouchMap(M);
end;

procedure TZSEngine.UpdatePeakOnline;
var
  Count, D, Dur: LongInt;
begin
  Count := HumansOnline;
  D := DailyEntry;
  if Count > DB.Server.Daily[D].PeakOnline then
  begin
    DB.Server.Daily[D].PeakOnline := Count;
    DB.TouchServer;
  end;
  if Count > DB.Server.PeakOnlineCount then
  begin
    DB.Server.PeakOnlineCount := Count;
    DB.Server.PeakOnlineDate := Now;
    DB.Server.PeakOnlineDurationSec := 1;
    FPeakSince := Now;
    DB.TouchServer;
  end
  else if (Count = DB.Server.PeakOnlineCount) and (Count > 0) and (FPeakSince > 0) then
  begin
    Dur := Round((Now - FPeakSince) * 86400);
    if Dur > DB.Server.PeakOnlineDurationSec then
    begin
      DB.Server.PeakOnlineDurationSec := Dur;
      DB.TouchServer;
    end;
  end
  else if Count < DB.Server.PeakOnlineCount then
    FPeakSince := 0;
end;

procedure TZSEngine.BeginMatch(const MapName: AnsiString; GameStyle, ScoreLimit, TimeLimit, Flags: LongInt);
var
  S, M, T: LongInt;
  Running: Boolean;
begin
  if Match.Active then
    EndMatch(False);
  { MF_RUNNING: the script started in the middle of the map (a /recompile starts a new engine). The
    score so far is no point of the last second, the first blood of the match was drawn, the round
    that runs is no round of this engine, and the map was loaded once already. }
  Running := Flags and MF_RUNNING <> 0;
  Inc(FMapSerial);
  Match.Active := True;
  Match.MapName := MapName;
  Match.MapIndex := DB.FindMap(MapName, True);
  Match.GameStyle := GameStyle;
  Match.ScoreLimit := ScoreLimit;
  Match.TimeLimit := TimeLimit;
  Match.Survival := Flags and MF_SURVIVAL <> 0;
  Match.Realistic := Flags and MF_REALISTIC <> 0;
  Match.Advance := Flags and MF_ADVANCE <> 0;
  Match.FriendlyFire := Flags and MF_FRIENDLYFIRE <> 0;
  Match.StartTick := GameTick;
  Match.StartTime := Now;
  Match.Resumed := Running;
  FillChar(Match.TeamScore, SizeOf(Match.TeamScore), 0);
  Match.ScoreKnown := not Running;
  Match.ScoreTick := GameTick;
  FillChar(Match.MaxDeficit, SizeOf(Match.MaxDeficit), 0);
  Match.TimeLeft := 0;
  Match.EndsAt := 0;
  Match.FirstBlood := Running;
  Match.RoundFirstBlood := Running;
  Match.FirstDamage := False;
  FillChar(Match.LastStandGiven, SizeOf(Match.LastStandGiven), 0);
  Match.ClutchSlot := 0;
  Match.ClutchProfile := 0;
  { a round cut short by the map change is no round; the spawns on the new map start the next. In a
    running map the next round starts once two teams stand again (EvTick) or with a spawn. }
  Match.RoundOver := Running;
  Match.RoundPending := False;
  FillChar(Match.RoundIn, SizeOf(Match.RoundIn), 0);
  Match.Leavers := nil;
  Match.HumansMax := HumansOnline;
  Match.LastVoteMap := '';
  Match.LastVoteTick := 0;
  Match.TotalSeconds := 0;
  Match.CaptureTick := 0;
  Match.RoundLive := False;
  { the flags stand in their bases when a map starts; in a map that runs nobody knows since when a flag
    is out (FlagReport settles it once the flag is home again) }
  for T := TEAM_ALPHA to TEAM_BRAVO do
  begin
    Match.FlagInBase[T] := True;
    Match.FlagCarrier[T] := 0;
    if Running then
      Match.FlagOutTick[T] := FLAG_OUT_UNKNOWN
    else
      Match.FlagOutTick[T] := 0;
  end;
  M := Match.MapIndex;
  if M >= 0 then
  begin
    if not Running then
      Inc(DB.Maps[M].LoadCount);
    { the map runs, whoever plays; LastPlayedTime follows the seconds played with the statistics
      on (SecondAccounting) }
    DB.Maps[M].LastLoadedTime := Now;
    DB.TouchMap(M);
  end;
  LiveResetMatch(Live, GameTick);
  { the session (!session) goes on across maps; only the match counters start again. The players
    the map change respawned (still alive after LiveResetMatch) are in the first round. }
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active then
    begin
      if DB.Valid(Identity.ProfileIndex(S)) then
        Live[S].MatchStartPoints := DB.Profiles[Identity.ProfileIndex(S)]^.Points;
      if Live[S].Alive then
        RoundJoin(S);
    end;
  LoadWeaponsForMode;
  ReloadForgetAll;
  BalMapStart;
  { the teams of a map that runs are not mixed again as at its start }
  if Running then
    Bal.MapStartTick := 0;
  { [Bridges] MapGeometry: the walls of this map for the engine's rays }
  GeoLoad(MapName);
  { [Climb]: no run goes over a map change; main.pas gets the settings for the new map }
  ClimbMapStart;
end;

procedure TZSEngine.EvMapAfter(var E: TZSEvent);
var I:LongInt;
begin
  for I:=Low(FWebObjects) to High(FWebObjects) do FWebObjects[I]:='';
  FClimbMapTick := E.Tick;
  if E.I[3] and MF_RUNNING <> 0 then
    FScriptTick := E.Tick
  else
    FMapChangeAt := Max(1, VisitNow);
  MapVoteOnMapAfter(E.S1);
  BeginMatch(E.S1, E.I[0], E.I[1], E.I[2], E.I[3]);
end;

procedure TZSEngine.EvPlayerScore(var E: TZSEvent);
begin
  if E.Slot = 0 then
    FPlaces := EnsureRange(E.I[0], 0, MAX_PLAYERS)
  else if SlotValid(E.Slot) then
  begin
    Live[E.Slot].MatchScore := E.I[0];
    { the deaths of the scoreboard too - a tie of a free-for-all is decided by them }
    Live[E.Slot].MatchBoardDeaths := E.I[1];
    Live[E.Slot].MatchBoardSent := True;
  end;
end;

procedure TZSEngine.EvMapBefore(var E: TZSEvent);
var
  T, S, Best, M: LongInt;
  Completed: Boolean;
begin
  FMapChangeAt := Max(1, VisitNow);
  { a map a vote or an admin asked for while nobody plays: the server waits on it ([Climb] WelcomeMaps) }
  FWelcomeHold := (HumansPlaying = 0) and (E.I[4] > 2) and not (MV.ChangeOwn and SameText(E.S1, MV.ChangeTarget));
  { the map vote: a vote that runs is over, a passed one has its change }
  MapVoteOnMapBefore;
  if not Match.Active then
    Exit;
  { the map changes to the map a vote asked for: the vote was won }
  if (Match.LastVoteMap <> '') and SameText(Trim(E.S1), Match.LastVoteMap) and
     (GameTick - Match.LastVoteTick <= VOTE_PASS_TICKS) then
  begin
    M := Match.MapIndex;
    if (M >= 0) and (M < DB.MapCount) then
    begin
      Inc(DB.Maps[M].VotesPassed);
      DB.TouchMap(M);
    end;
    M := DB.FindMap(Match.LastVoteMap, True);
    if M >= 0 then
    begin
      Inc(DB.Maps[M].VotedIn);
      DB.TouchMap(M);
    end;
  end;
  Match.LastVoteMap := '';
  { a map shorter than the check: the previous map's players are counted now }
  FinishStayCheck;
  StartStayCheck;
  { Survival CTF: the point that ended the match may have come after the last look of EvTick: its
    round is counted here, once (EvTick stored the scores it counted), before the scores of this event
    replace them. MxMapBefore then sees the point and records no round cut short. }
  if StatsOn and TeamGame and Match.Survival and (Match.GameStyle = GS_CTF) and Match.ScoreKnown then
    for T := 1 to 4 do
      if E.I[T - 1] > Match.TeamScore[T] then
        RoundEnd(T);
  MxMapBefore(Self, E);
  for T := 1 to 4 do
    Match.TeamScore[T] := E.I[T - 1];
  Match.TimeLeft := E.I[4];
  if E.I[5] > 0 then
    Match.ScoreLimit := E.I[5];
  Best := 0;
  if TeamGame then
  begin
    for T := 1 to 4 do
      Best := Max(Best, Match.TeamScore[T]);
  end
  else
    for S := 1 to MAX_PLAYERS do
      if Live[S].Active then
        Best := Max(Best, LiveScore(Live[S]));
  { a map left before the time or the score limit was reached is not a finished match }
  Completed := (Match.TimeLeft <= 2) or ((Match.ScoreLimit > 0) and (Best >= Match.ScoreLimit));
  EndMatch(Completed);
end;

procedure TZSEngine.PersistResult;
begin
  if (FPrimary<>nil) and (Writer<>nil) and not FReadOnly then
    { a disk that takes nothing now: the records stay, the timer tries again, and the match ends as always }
    try
      DB.FlushJournal(Writer,True);
    except
      on Ex: Exception do
        ReportError('save the result', Ex);
    end;
end;

procedure TZSEngine.EndMatch(Completed: Boolean);
var
  S, T, U, Idx, k, n, M, WinTeam, Best, Second, BestSlot, BestScore, BestDeaths, Deaths, Family, Score, Rated: LongInt;
  DurTicks, Need, PlayTicks, KeptTicks: LongInt;
  IsDraw, Tied: Boolean;
  Players, Teams, Scores: TIntArray;
  Weights: array of Double;
  P: PPlayerProfile;
  TeamScores: array[0..3] of LongInt;
  Ticks: TTeamTicks;
begin
  { a survival round decided in the last tick of the map still counts }
  RoundSettle;
  if not Match.Active then
    Exit;
  Match.Active := False;
  ClimbReadReset;
  M := Match.MapIndex;
  if M >= DB.MapCount then
    M := -1;
  DurTicks := Max(0, GameTick - Match.StartTick);
  if M >= 0 then
  begin
    { the length of a match is learned from finished matches: a map left after a few seconds
      says nothing about how long a match on it lasts }
    if Completed then
    begin
      Inc(DB.Maps[M].MatchDurationSum, DurTicks div TICKS_PER_SECOND);
      Inc(DB.Maps[M].MatchDurationCount);
    end
    else
      Inc(DB.Maps[M].MatchesAborted);
    DB.TouchMap(M);
  end;
  if not (Completed or Cfg.CountAbortedMatches) or not StatsOn or
     (DurTicks < Cfg.MinParticipationSeconds * TICKS_PER_SECOND) then begin
    PersistResult;
    Exit;
  end;

  for S := 1 to MAX_PLAYERS do
    if Live[S].Active then
      LiveCloseTeamTime(Live[S], GameTick);
  Need := Max(Cfg.MinParticipationSeconds * TICKS_PER_SECOND, DurTicks * Cfg.MinParticipationPercent div 100);
  Family := FamilyFor(Cfg, Match.GameStyle);
  Players := nil;
  Teams := nil;
  Weights := nil;
  Rated := 0;
  BalanceMatchEnd(Completed);

  if TeamGame then
  begin
    WinTeam := 0;
    Best := -1;
    IsDraw := False;
    for T := 1 to 4 do
      if Match.TeamScore[T] > Best then
      begin
        Best := Match.TeamScore[T];
        WinTeam := T;
        IsDraw := False;
      end
      else if Match.TeamScore[T] = Best then
        IsDraw := True;
    Second := -1;
    for T := 1 to 4 do
      if (T <> WinTeam) and (Match.TeamScore[T] > Second) then
        Second := Match.TeamScore[T];

    for S := 1 to MAX_PLAYERS do
    begin
      if not Live[S].Active or not Live[S].Human then
        Continue;
      Idx := Identity.StatsIndex(S);
      { this stay and the ones the account left earlier in the match count together }
      MatchTicks(S, Ticks);
      T := MatchTeamOf(S);
      PlayTicks := 0;
      for U := TEAM_ALPHA to TEAM_DELTA do
        Inc(PlayTicks, Ticks[U]);
      { the playing time counts on all teams together; the result goes to the team played longest }
      if not DB.Valid(Idx) or (T < TEAM_ALPHA) or (PlayTicks < Need) then
        Continue;
      P := DB.Profiles[Idx];
      if IsDraw then
      begin
        Inc(P^.Draws);
        AddActivity(DB, Idx, Match.GameStyle, 0, 0, 0, 0, 0, 1, 0, 0);
      end
      else if T = WinTeam then
      begin
        Inc(P^.Wins);
        Inc(Live[S].SessionWins);
        case T of
          TEAM_ALPHA: Inc(P^.AlphaWins);
          TEAM_BRAVO: Inc(P^.BravoWins);
          TEAM_CHARLIE: Inc(P^.CharlieWins);
          TEAM_DELTA: Inc(P^.DeltaWins);
        end;
        if Match.MaxDeficit[T] >= 2 then
          Inc(P^.ComebackWins);
        AddActivity(DB, Idx, Match.GameStyle, 0, 0, 0, 1, 0, 0, 0, 0);
      end
      else
      begin
        Inc(P^.Loses);
        case T of
          TEAM_ALPHA: Inc(P^.AlphaLoses);
          TEAM_BRAVO: Inc(P^.BravoLoses);
          TEAM_CHARLIE: Inc(P^.CharlieLoses);
          TEAM_DELTA: Inc(P^.DeltaLoses);
        end;
        AddActivity(DB, Idx, Match.GameStyle, 0, 0, 0, 0, 1, 0, 0, 0);
      end;
      MxMatchResult(Self, Idx, IsDraw, T = WinTeam, T);
      { the rating counts every team the player played for, by the share of the time spent there
        (a part under 5% is left out) }
      KeptTicks := 0;
      for U := TEAM_ALPHA to TEAM_DELTA do
        if Ticks[U] * 20 >= PlayTicks then
          Inc(KeptTicks, Ticks[U]);
      for U := TEAM_ALPHA to TEAM_DELTA do
        if (Ticks[U] * 20 >= PlayTicks) and (KeptTicks > 0) then
        begin
          n := Length(Players);
          SetLength(Players, n + 1);
          SetLength(Teams, n + 1);
          SetLength(Weights, n + 1);
          Players[n] := Idx;
          Teams[n] := U;
          Weights[n] := Ticks[U] / KeptTicks;
        end;
      Inc(Rated);
      DB.Touch(Idx);
      AfterProfileChange(Idx);
    end;

    { leaving a lost match after playing a good part of it still counts as a loss. Leaving, coming
      back and leaving again is one match and one loss: the stays of an account are one entry, their
      time adds up, and the team is the one played longest. An account that is back on the server is
      judged above instead, with these stays added to the one it plays now. }
    if Cfg.LeaverCountsAsLoss and not IsDraw then
      for k := 0 to High(Match.Leavers) do
      begin
        T := MainTeam(Match.Leavers[k].TeamTicks);
        if (T < TEAM_ALPHA) or (T = WinTeam) or
           (Match.Leavers[k].TeamTicks[T] < DurTicks * Cfg.LeaverMinProgressPercent div 100) then
          Continue;
        Idx := DB.IndexOfId(Match.Leavers[k].ProfileId);
        if not DB.Valid(Idx) or (Identity.SlotOfProfile(Match.Leavers[k].ProfileId) > 0) then
          Continue;
        P := DB.Profiles[Idx];
        Inc(P^.Loses);
        Inc(P^.LeaveLosses);
        case T of
          TEAM_ALPHA: Inc(P^.AlphaLoses);
          TEAM_BRAVO: Inc(P^.BravoLoses);
          TEAM_CHARLIE: Inc(P^.CharlieLoses);
          TEAM_DELTA: Inc(P^.DeltaLoses);
        end;
        AddActivity(DB, Idx, Match.GameStyle, 0, 0, 0, 0, 1, 0, 0, 0);
        MxMatchResult(Self, Idx, False, False, T, True);
        DB.Touch(Idx);
      end;

    for T := 0 to 3 do
      TeamScores[T] := Match.TeamScore[T + 1];
    if Rated >= 2 then
      RateTeams(DB, Cfg, Family, Players, Teams, Weights, TeamScores);

    if M >= 0 then
    begin
      if IsDraw then
        Inc(DB.Maps[M].Draws)
      else
        case WinTeam of
          TEAM_ALPHA: Inc(DB.Maps[M].AlphaWins);
          TEAM_BRAVO: Inc(DB.Maps[M].BravoWins);
          TEAM_CHARLIE: Inc(DB.Maps[M].CharlieWins);
          TEAM_DELTA: Inc(DB.Maps[M].DeltaWins);
        end;
      if IsDraw or (Best - Second <= 1) then
        Inc(DB.Maps[M].CloseMatches);
      Inc(DB.Maps[M].ScoreSum, Max(0, Best));
      Inc(DB.Maps[M].ScoreCount);
      if not IsDraw and (Match.MaxDeficit[WinTeam] >= 2) then
        Inc(DB.Maps[M].ComebackMatches);
    end;
    if Cfg.RoundWinBroadcast and not IsDraw and (WinTeam > 0) then
      Broadcast(Format('Match over: %s wins %d:%d', [TeamTitle(WinTeam), Best, Max(Second, 0)]), CLR_MATCHES);
  end
  else
  begin
    BestSlot := 0;
    BestScore := -1;
    BestDeaths := MaxInt;
    Tied := False;
    for S := 1 to MAX_PLAYERS do
    begin
      if not Live[S].Active or not Live[S].Human then
        Continue;
      Idx := Identity.StatsIndex(S);
      PlayTicks := 0;
      for T := 0 to 4 do
        Inc(PlayTicks, Live[S].TeamTicks[T]);
      if not DB.Valid(Idx) or (PlayTicks < Need) then
        Continue;
      Score := LiveScore(Live[S]);
      { Pointmatch pays bonus points for special kills; the scoreboard shows them, the kill
        counter does not, so the difference is the bonus this player earned }
      if (Match.GameStyle = GS_PM) and (Live[S].MatchScore > Live[S].MatchKills) then
      begin
        Inc(DB.Profiles[Idx]^.PointmatchMode.ExtraPoints, Live[S].MatchScore - Live[S].MatchKills);
        DB.Touch(Idx);
      end;
      n := Length(Players);
      SetLength(Players, n + 1);
      SetLength(Scores, n + 1);
      SetLength(Teams, n + 1);
      Players[n] := Idx;
      Scores[n] := Score;
      Teams[n] := S;
      { the deaths of the game's scoreboard when it was sent (a script that started in the middle of
        the map counted only its own part), else the engine's own count }
      Deaths := Live[S].MatchDeaths;
      if Live[S].MatchBoardSent then
        Deaths := Live[S].MatchBoardDeaths;
      if (Score > BestScore) or ((Score = BestScore) and (Deaths < BestDeaths)) then
      begin
        { a new leader: whoever was tied before is behind now }
        Tied := False;
        BestSlot := S;
        BestScore := Score;
        BestDeaths := Deaths;
      end
      else if (Score = BestScore) and (Deaths = BestDeaths) then
        Tied := True;
    end;
    if Tied and (Length(Players) >= 2) then
    begin
      { nobody was better than the rest: everybody gets a draw }
      for k := 0 to High(Players) do
      begin
        Inc(DB.Profiles[Players[k]]^.Draws);
        AddActivity(DB, Players[k], Match.GameStyle, 0, 0, 0, 0, 0, 1, 0, 0);
        MxMatchResult(Self, Players[k], True, False);
        DB.Touch(Players[k]);
        AfterProfileChange(Players[k]);
      end;
      if Cfg.RoundWinBroadcast then
        Broadcast(Format('Match over: a draw with %d', [Max(0, BestScore)]), CLR_MATCHES);
    end
    else if (BestSlot > 0) and (Length(Players) >= 2) then
    begin
      for k := 0 to High(Players) do
      begin
        P := DB.Profiles[Players[k]];
        if Teams[k] = BestSlot then
        begin
          Inc(P^.Wins);
          Inc(Live[BestSlot].SessionWins);
          AddActivity(DB, Players[k], Match.GameStyle, 0, 0, 0, 1, 0, 0, 0, 0);
        end
        else
        begin
          Inc(P^.Loses);
          AddActivity(DB, Players[k], Match.GameStyle, 0, 0, 0, 0, 1, 0, 0, 0);
        end;
        MxMatchResult(Self, Players[k], False, Teams[k] = BestSlot);
        DB.Touch(Players[k]);
        AfterProfileChange(Players[k]);
      end;
      RateFFA(DB, Cfg, Family, Players, Scores);
      if M >= 0 then
      begin
        Inc(DB.Maps[M].ScoreSum, Max(0, BestScore));
        Inc(DB.Maps[M].ScoreCount);
      end;
      if Cfg.RoundWinBroadcast then
        Broadcast(Format('Match over: %s wins with %d', [Live[BestSlot].Name, BestScore]), CLR_MATCHES);
    end;
  end;

  if M >= 0 then
  begin
    Inc(DB.Maps[M].ActiveMapPlays);
    DB.Maps[M].LastPlayedTime := Now;
    DB.TouchMap(M);
  end;
  if not FReadOnly then
    WebhookMatch(Self);
  Inc(DB.Server.TotalMatches);
  DB.TouchServer;
  Match.Leavers := nil;
  PersistResult;
end;

procedure TZSEngine.RoundEnd(WinTeam: LongInt);
var
  S, Idx, T, M: LongInt;
  P: PPlayerProfile;
  Opponents: Boolean;
begin
  { how the round ended, for the map (zs_engine_matrix.inc) }
  MxRoundEnd(Self, WinTeam);
  { the server also hands a round to a team that plays alone: a round against nobody is none }
  Opponents := False;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and (Live[S].Team >= TEAM_ALPHA) and (Live[S].Team <= TEAM_DELTA) and
       (Live[S].Team <> WinTeam) then
      Opponents := True;
  if StatsOn and Opponents then
  begin
    for S := 1 to MAX_PLAYERS do
    begin
      if not Live[S].Active or not Live[S].Human then
        Continue;
      T := Live[S].Team;
      if (T < TEAM_ALPHA) or (T > TEAM_DELTA) then
        Continue;
      Idx := Identity.StatsIndex(S);
      if not DB.Valid(Idx) then
        Continue;
      P := DB.Profiles[Idx];
      if T = WinTeam then
      begin
        Inc(P^.RoundsWins);
        Inc(Live[S].SessionRoundWins);
        Inc(Live[S].MatchRoundWins);
        case T of
          TEAM_ALPHA: Inc(P^.RoundsAlphaWins);
          TEAM_BRAVO: Inc(P^.RoundsBravoWins);
          TEAM_CHARLIE: Inc(P^.RoundsCharlieWins);
          TEAM_DELTA: Inc(P^.RoundsDeltaWins);
        end;
        if Match.Advance then
          Inc(P^.AdvanceRoundsWon);
        { the account has to be the one that survived: the slot may hold somebody else by now }
        if (S = Match.ClutchSlot) and (Match.ClutchProfile <> 0) and (P^.ID = Match.ClutchProfile) then
        begin
          Inc(P^.ClutchesWon);
          HudEvent(S, 'Clutch won!');
        end;
        { round and clutch achievements unlock with the round, not with the next kill }
        AfterProfileChange(Idx);
      end
      else
      begin
        Inc(P^.RoundsLose);
        case T of
          TEAM_ALPHA: Inc(P^.RoundsAlphaLoses);
          TEAM_BRAVO: Inc(P^.RoundsBravoLoses);
          TEAM_CHARLIE: Inc(P^.RoundsCharlieLoses);
          TEAM_DELTA: Inc(P^.RoundsDeltaLoses);
        end;
      end;
      MxRound(Self, Idx, T = WinTeam, S);
      if Match.Advance then
        Inc(P^.AdvanceRoundsPlayed);
      DB.Touch(Idx);
    end;
    M := Match.MapIndex;
    if (M >= 0) and (M < DB.MapCount) then
    begin
      case WinTeam of
        TEAM_ALPHA: Inc(DB.Maps[M].AlphaRoundWins);
        TEAM_BRAVO: Inc(DB.Maps[M].BravoRoundWins);
        TEAM_CHARLIE: Inc(DB.Maps[M].CharlieRoundWins);
        TEAM_DELTA: Inc(DB.Maps[M].DeltaRoundWins);
      end;
      DB.TouchMap(M);
    end;
    if Cfg.RoundWinBroadcast and (WinTeam >= TEAM_ALPHA) and (WinTeam <= TEAM_DELTA) then
    begin
      if SlotValid(Match.ClutchSlot) and (Live[Match.ClutchSlot].Team = WinTeam) and
         (Match.ClutchProfile <> 0) and DB.Valid(Identity.StatsIndex(Match.ClutchSlot)) and
         (DB.Profiles[Identity.StatsIndex(Match.ClutchSlot)]^.ID = Match.ClutchProfile) then
        Broadcast(Format('Round won by %s - clutch by %s!', [TeamTitle(WinTeam), Live[Match.ClutchSlot].Name]), CLR_MATCHES)
      else
        Broadcast('Round won by ' + TeamTitle(WinTeam), CLR_MATCHES);
    end;
  end;
  RoundReset;
end;

{ what belongs to one survival round: the round's first blood, first damage and the last stands
  start again; the first blood of the match stays given until the next match }
procedure TZSEngine.RoundReset;
begin
  Match.ClutchSlot := 0;
  Match.ClutchProfile := 0;
  FillChar(Match.LastStandGiven, SizeOf(Match.LastStandGiven), 0);
  Match.RoundFirstBlood := False;
  Match.FirstDamage := False;
end;

{ Free-for-all survival: the humans who spawn in a round take part in it; the first spawn after a
  round ended starts the next one. }
procedure TZSEngine.RoundJoin(S: LongInt);
begin
  if not Match.Survival or TeamGame or not Live[S].Human then
    Exit;
  { a spawn in the very tick that decided the last round: that round is settled first }
  RoundSettle;
  if Match.RoundOver then
  begin
    Match.RoundOver := False;
    FillChar(Match.RoundIn, SizeOf(Match.RoundIn), 0);
  end;
  if not Match.RoundIn[S] then
    Match.RoundJoinTick[S] := GameTick;
  Match.RoundIn[S] := True;
end;

{ the humans of the running free-for-all round who are still on the server }
function TZSEngine.RoundHumans: LongInt;
var
  S: LongInt;
begin
  Result := 0;
  for S := 1 to MAX_PLAYERS do
    if Match.RoundIn[S] and Live[S].Active and Live[S].Human then
      Inc(Result);
end;

{ somebody left the server or went to the spectators: one of the others may be the last one standing. Not with fewer
  than two in the round: when a map starts the first one waits alone until the others spawn }
procedure TZSEngine.RoundLeft;
begin
  if RoundHumans >= 2 then
    RoundCheck(0);
end;

{ Free-for-all survival (Deathmatch, Pointmatch, Rambomatch): after every death the server ends the
  round once at most one player is left standing, and kills that one itself five seconds later. So
  the round is over when at most one of the humans who spawned in it still lives; who that is, is
  settled once the other deaths of the same tick are in (two players can kill each other at once).
  Bots send no spawn and no position, so without [Bridges] MemoryReads whether a bot lives is not
  known: with a bot in the game the round is over only when none of the humans lives any more, and
  the one the server killed at its end (ServerWinner, 0 = the check after a death) is the last one
  standing. With the reading the bots' lives are known (EvLife) and a bot counts like anybody: a
  living bot keeps the round going, and a round a bot outlives is won by nobody. Team games count
  their rounds in EvTick; here only from that kill of the server. }
procedure TZSEngine.RoundCheck(ServerWinner: LongInt);
var
  S, T, Alive: LongInt;
  Bots: Boolean;
begin
  if not Match.Active or not Match.Survival or Match.RoundOver then
    Exit;
  if TeamGame then
  begin
    { Teammatch and Hold the Flag: the server kills the survivors of the winning team when the
      round is over. EvTick sees the end first unless a bot keeps the losing team standing in its
      count. Capture the Flag and Infiltration kill both teams after a capture, so such a kill
      says nothing there: their rounds come from the score and the capture. }
    if (ServerWinner > 0) and ((Match.GameStyle = GS_TM) or (Match.GameStyle = GS_HTF)) and StatsOn then
    begin
      T := Live[ServerWinner].Team;
      if (T >= TEAM_ALPHA) and (T <= TEAM_DELTA) then
      begin
        RoundEnd(T);
        Match.RoundOver := True;
      end;
    end;
    Exit;
  end;
  { a player whose spawn in this round was not seen did not take part in it }
  if (ServerWinner > 0) and not Match.RoundIn[ServerWinner] then
    ServerWinner := 0;
  Alive := 0;
  Bots := False;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and (Live[S].Team <> TEAM_SPEC) then
    begin
      { [Bridges] MemoryReads: the bots' lives are read from the server (EvLife); a bot sends no
        spawn, so it takes part in every round it lives in }
      if not Live[S].Human then
      begin
        if not FBrMem then
          Bots := True
        else if Live[S].Alive then
          Inc(Alive);
      end
      else if Match.RoundIn[S] and Live[S].Alive then
        Inc(Alive);
    end;
  if ServerWinner > 0 then
  begin
    { the server kills the last one standing only; with others of the round still alive this is
      no end of a round the engine can tell the winner of }
    if Alive > 0 then
      Exit;
    Match.RoundOver := True;
    RoundEndFfa(ServerWinner);
    Exit;
  end;
  if (Alive >= 2) or ((Alive = 1) and Bots) then
    Exit;
  Match.RoundOver := True;
  Match.RoundPending := True;
  Match.RoundTick := GameTick;
end;

{ the round RoundCheck decided: the one of it still alive won, nobody when none is }
procedure TZSEngine.RoundSettle;
var
  S, Alive, Survivor: LongInt;
begin
  if not Match.RoundPending then
    Exit;
  Match.RoundPending := False;
  Alive := 0;
  Survivor := 0;
  for S := 1 to MAX_PLAYERS do
    if Match.RoundIn[S] and Live[S].Active and Live[S].Human and Live[S].Alive and (Live[S].Team <> TEAM_SPEC) then
    begin
      Inc(Alive);
      Survivor := S;
    end;
  if Alive <> 1 then
    Survivor := 0;
  RoundEndFfa(Survivor);
end;

{ Free-for-all survival: the last one standing (WinSlot, 0 = nobody: the last ones died together,
  or a bot won) won the round, every other human who took part lost it. Only with at least two
  humans in the round and the survival statistics on (MinHumansForSurvival). With at least
  [Mechanics] LastStandMinPlayers of them the winner is also the last man standing (LastStand): one
  against one is a round won, no last stand. A clutch - the last of a team winning against the
  odds - has no meaning without teams. }
procedure TZSEngine.RoundEndFfa(WinSlot: LongInt);
var
  S, Idx, Players: LongInt;
  P: PPlayerProfile;
begin
  Players := RoundHumans;
  if (Players >= 2) and SurvivalOn then
  begin
    for S := 1 to MAX_PLAYERS do
    begin
      if not Match.RoundIn[S] or not Live[S].Active or not Live[S].Human then
        Continue;
      Idx := Identity.StatsIndex(S);
      if not DB.Valid(Idx) then
        Continue;
      P := DB.Profiles[Idx];
      if S = WinSlot then
      begin
        Inc(P^.RoundsWins);
        Inc(Live[S].SessionRoundWins);
        Inc(Live[S].MatchRoundWins);
        if Players >= Cfg.LastStandMinPlayers then
        begin
          Inc(P^.LastStand);
          HudEvent(S, 'Last man standing!');
        end;
        if Match.Advance then
          Inc(P^.AdvanceRoundsWon);
      end
      else
        Inc(P^.RoundsLose);
      MxRound(Self, Idx, S = WinSlot);
      if (S = WinSlot) and (Players >= Cfg.LastStandMinPlayers) then
        MxLastStand(Self, Idx);
      if Match.Advance then
        Inc(P^.AdvanceRoundsPlayed);
      DB.Touch(Idx);
      if S = WinSlot then
        AfterProfileChange(Idx);
    end;
    MxRoundEndFfa(Self, WinSlot);
    if Cfg.RoundWinBroadcast and (WinSlot > 0) then
      Broadcast('Round won by ' + Live[WinSlot].Name, CLR_MATCHES);
  end;
  RoundReset;
end;

procedure TZSEngine.EvTick(var E: TZSEvent);
var
  T, S, MaxLead, Delta, Holder, Idx, k: LongInt;
  NewScore: array[1..4] of LongInt;
  P: PPlayerProfile;
  Paused: Boolean;
begin
  { /pause (API 17): the game stands, so its seconds count for nothing; once it goes on, the windows
    of the game time move on by the length of the pause }
  Paused := E.I[6] <> 0;
  if Paused and (FPausedSince = 0) then
    FPausedSince := Max(1, GameTick)
  else if not Paused and (FPausedSince <> 0) then
  begin
    ShiftTicks(GameTick - FPausedSince, False);
    FPausedSince := 0;
  end;
  if not Paused then
    ReloadDeadlines(E.Tick);
  for T := 1 to 4 do
    NewScore[T] := E.I[T - 1];
  { a match the script started in (MF_RUNNING): the first look at the scores only learns them }
  if not Match.ScoreKnown then
  begin
    Match.ScoreKnown := True;
    for T := 1 to 4 do
      Match.TeamScore[T] := NewScore[T];
  end;
  Match.TimeLeft := E.I[4];
  { Game.TimeLeft is 60 * minutes + seconds, so the whole match lasts the time left plus the time
    already played }
  if Match.Active and (E.I[4] > 0) and not Paused then
  begin
    Match.TotalSeconds := E.I[4] + Max(0, GameTick - Match.StartTick) div TICKS_PER_SECOND;
    { the seconds of the game and of the clock do not step together: the end stays as found until it is off }
    if Abs(UnixNow + E.I[4] - Match.EndsAt) > 2 then
      Match.EndsAt := UnixNow + E.I[4];
  end
  else
    Match.EndsAt := 0;
  if (FStay.MapIndex >= 0) and (GameTick - FStay.EndTick >= STAY_CHECK_TICKS) then
    FinishStayCheck;

  if Match.Active and StatsOn and TeamGame then
  begin
    if Match.Survival then
    begin
      if Match.GameStyle = GS_CTF then
      begin
        { a survival round of CTF ends with a capture or with a wiped out team, and the server
          gives the team a point for both }
        for T := 1 to 4 do
          if NewScore[T] > Match.TeamScore[T] then
            RoundEnd(T);
      end
      else
      begin
        { Infiltration and Hold the Flag score by time, Teammatch by kills, so the score says
          nothing about the rounds: the round is over when only one team is still standing. Without
          [Bridges] MemoryReads a team with a bot may still stand (MxTeamsStanding); a round such a
          team loses ends with the server's kill of the winners (RoundCheck), and a capture in
          Infiltration ends one at once (EvFlag). }
        k := MxTeamsStanding(Self, Holder);
        if k >= 2 then
          Match.RoundOver := False
        else if (k = 1) and not Match.RoundOver then
        begin
          RoundEnd(Holder);
          Match.RoundOver := True;
        end;
      end;
      { a round with nobody left standing, for the map (zs_engine_matrix.inc) }
      MxSurvivalTick(Self);
    end;

    { HTF points: credited to the human of the scoring team who carried the flag since the last look
      at the score }
    if Match.GameStyle = GS_HTF then
      for T := TEAM_ALPHA to TEAM_BRAVO do
      begin
        Delta := NewScore[T] - Match.TeamScore[T];
        if Delta <= 0 then
          Continue;
        Holder := HtfCarrier(T, Match.ScoreTick);
        for S := 1 to MAX_PLAYERS do
        begin
          if not Live[S].Active or not Live[S].Human or (Live[S].Team <> T) then
            Continue;
          Idx := Identity.StatsIndex(S);
          if not DB.Valid(Idx) then
            Continue;
          P := DB.Profiles[Idx];
          if S = Holder then
          begin
            Inc(P^.HTFMode.PointsScored, Delta);
            Inc(Live[S].SessionHtfPoints, Delta);
            if T = TEAM_ALPHA then
              Inc(P^.HTFMode.AlphaPointsScored, Delta)
            else
              Inc(P^.HTFMode.BravoPointsScored, Delta);
            MxHtfPoints(Self, Idx, Delta);
          end;
          Inc(P^.HTFMode.TeamPointsScored, Delta);
          if T = TEAM_ALPHA then
            Inc(P^.HTFMode.AlphaTeamPointsScored, Delta)
          else
            Inc(P^.HTFMode.BravoTeamPointsScored, Delta);
          DB.Touch(Idx);
        end;
      end;

    MaxLead := 0;
    for T := 1 to 4 do
      MaxLead := Max(MaxLead, NewScore[T]);
    for T := 1 to 4 do
      Match.MaxDeficit[T] := Max(Match.MaxDeficit[T], MaxLead - NewScore[T]);
  end;
  for T := 1 to 4 do
    Match.TeamScore[T] := NewScore[T];
  Match.ScoreTick := GameTick;

  if not Paused then
    SecondAccounting;
  UpdatePeakOnline;
  if not Paused then
    BalanceSecond;
  VisitsSecond(Paused);
  MapVoteSecond;
  ClimbSecond(Paused);
  { !lastfight: the deaths whose seconds after them are over }
  LastFightSecond(Self);
  for k := 1 to MAX_PLAYERS do
    if Live[k].Active and Live[k].Human then
    begin
      if not Extra[k].VisitLooked and not Identity.IsPending(k) then
        VisitLook(k);
      if not Extra[k].Welcomed then
        WelcomePlayer(k);
      RefreshHud(k, False);
    end;
end;

{ The game time of the engine moves on by Delta against the ticks of the server: at the end of a
  /pause by its length, so inactivity, camping, the windows of assists, spawn kills and multi kills,
  reloads and the balance do not see the pause; and by a negative Delta when the tick counter of the
  server starts again (Wrap), with every tick the engine keeps. GameTick is the tick of now. }
procedure TZSEngine.ShiftTicks(Delta: LongInt; Wrap: Boolean);
var
  S, k: LongInt;
begin
  if Delta = 0 then
    Exit;
  { the counter starts again: the records of deaths still open are complete up to the last tick of the old
    counter (GameTick - Delta) and go to the fight log, before the ticks move and the rings are cleared below }
  if Wrap then
    for S := 1 to MAX_PLAYERS do
      FightCloseAt(Self, S, GameTick - Delta, True);
  LiveShiftTicks(Live, Delta, GameTick);
  { [Climb]: a run does not count the pause }
  for S := 1 to MAX_PLAYERS do
    if FClimb[S].Running then
    begin
      FClimb[S].StartTick := ShiftTick(FClimb[S].StartTick, Delta, GameTick);
      if not Wrap then
        FClimb[S].Paused := True;
    end;
  if FClimbAdvanceTick > 0 then
    FClimbAdvanceTick := Max(1, ShiftTick(FClimbAdvanceTick, Delta, MaxLongInt));
  for k := TEAM_ALPHA to TEAM_DELTA do
    with FCoop[k] do
    begin
      if Active then StartTick := ShiftTick(StartTick, Delta, GameTick);
      if Wrap then
      begin
        Ended := ShiftTick(Ended, Delta, GameTick);
        LastTick := ShiftTick(LastTick, Delta, GameTick);
        DropTick := ShiftTick(DropTick, Delta, GameTick);
        { the carriers' times of the chain move with the counter of the server too }
        for S := 0 to Count - 1 do
        begin
          Links[S].GrabTick := ShiftTick(Links[S].GrabTick, Delta, GameTick);
          Links[S].EndTick := ShiftTick(Links[S].EndTick, Delta, GameTick);
        end;
      end
      else if Active then
      begin
        { a pause is no time with the flag and no time of a throw: the carrier holding it now and the window of a
          pass go on after it as before it, and the run is marked as paused, as a solo run }
        Paused := True;
        if Held and (Count > 0) and not Links[Count - 1].Ended then
          Links[Count - 1].GrabTick := ShiftTick(Links[Count - 1].GrabTick, Delta, GameTick);
        if not Held then
          DropTick := ShiftTick(DropTick, Delta, GameTick);
        LastTick := ShiftTick(LastTick, Delta, GameTick);
      end;
    end;
  if Wrap then
  begin
    for S := 1 to MAX_PLAYERS do
      FClimb[S].RawStart := ShiftTick(FClimb[S].RawStart, Delta, GameTick);
    for k := 0 to High(FAttemptBuckets) do
      FAttemptBuckets[k].Tick := ShiftTick(FAttemptBuckets[k].Tick, Delta, GameTick);
    FDemoMapTick := ShiftTick(FDemoMapTick, Delta, GameTick);
    for k := TEAM_ALPHA to TEAM_BRAVO do
      FLooseUntil[k] := ShiftTick(FLooseUntil[k], Delta, MaxLongInt);
    if FLooseOn[TEAM_ALPHA] or FLooseOn[TEAM_BRAVO] then
      ClimbGhostGuards;
  end;
  { the game thread counts the times from the new starts }
  if ClimbOn then
    ClimbHudAll;
  Match.StartTick := ShiftTick(Match.StartTick, Delta, GameTick);
  Match.ScoreTick := ShiftTick(Match.ScoreTick, Delta, GameTick);
  Match.RoundTick := ShiftTick(Match.RoundTick, Delta, GameTick);
  for S := 1 to MAX_PLAYERS do
    Match.RoundJoinTick[S] := ShiftTick(Match.RoundJoinTick[S], Delta, GameTick);
  Match.CaptureTick := ShiftTick(Match.CaptureTick, Delta, GameTick);
  for k := TEAM_ALPHA to TEAM_BRAVO do
    if Match.FlagOutTick[k] > 0 then
      Match.FlagOutTick[k] := Max(1, ShiftTick(Match.FlagOutTick[k], Delta, GameTick));
  Match.LastVoteTick := ShiftTick(Match.LastVoteTick, Delta, GameTick);
  for S := 1 to MAX_PLAYERS do
  begin
    Extra[S].RlStart := ShiftTick(Extra[S].RlStart, Delta, GameTick);
    Extra[S].RlEarlyUntil := ShiftTick(Extra[S].RlEarlyUntil, Delta, MaxLongInt);
    Extra[S].RlDeathTick := ShiftTick(Extra[S].RlDeathTick, Delta, GameTick);
    Bal.Slots[S].FormSince := ShiftTick(Bal.Slots[S].FormSince, Delta, GameTick);
    Bal.Slots[S].TeamSince := ShiftTick(Bal.Slots[S].TeamSince, Delta, GameTick);
    Bal.Slots[S].ImmuneUntil := ShiftTick(Bal.Slots[S].ImmuneUntil, Delta, MaxLongInt);
    Bal.Slots[S].LockUntil := ShiftTick(Bal.Slots[S].LockUntil, Delta, MaxLongInt);
    Bal.Slots[S].ReviewUntil := ShiftTick(Bal.Slots[S].ReviewUntil, Delta, MaxLongInt);
    Bal.Slots[S].SwitchUntil := ShiftTick(Bal.Slots[S].SwitchUntil, Delta, MaxLongInt);
    Bal.Slots[S].MoveSent := ShiftTick(Bal.Slots[S].MoveSent, Delta, GameTick);
  end;
  for k := 0 to High(Bal.Memory) do
    Bal.Memory[k].FormSince := ShiftTick(Bal.Memory[k].FormSince, Delta, GameTick);
  Bal.ChanceSince := ShiftTick(Bal.ChanceSince, Delta, GameTick);
  Bal.CountSince := ShiftTick(Bal.CountSince, Delta, GameTick);
  Bal.LastMoveTick := ShiftTick(Bal.LastMoveTick, Delta, GameTick);
  Bal.LastCheckTick := ShiftTick(Bal.LastCheckTick, Delta, GameTick);
  Bal.RequestUntil := ShiftTick(Bal.RequestUntil, Delta, MaxLongInt);
  Bal.MapStartTick := ShiftTick(Bal.MapStartTick, Delta, MaxLongInt);
  Bal.RefTick := ShiftTick(Bal.RefTick, Delta, GameTick);
  Bal.PredTick := ShiftTick(Bal.PredTick, Delta, GameTick);
  Bal.Pending.Created := ShiftTick(Bal.Pending.Created, Delta, GameTick);
  Bal.Pending.Deadline := ShiftTick(Bal.Pending.Deadline, Delta, MaxLongInt);
  Bal.Pending.JoinTick[0] := ShiftTick(Bal.Pending.JoinTick[0], Delta, GameTick);
  Bal.Pending.JoinTick[1] := ShiftTick(Bal.Pending.JoinTick[1], Delta, GameTick);
  for k := 0 to High(Bal.Expected) do
    Bal.Expected[k].Tick := ShiftTick(Bal.Expected[k].Tick, Delta, GameTick);
  { the tick counter started again: also what runs on through a pause - the HUD, the map vote, the
    check who stayed after a map; !lastfight keeps ticks in every entry and forgets the time before }
  if Wrap then
  begin
    for S := 1 to MAX_PLAYERS do
    begin
      Extra[S].HudSentTick := ShiftTick(Extra[S].HudSentTick, Delta, GameTick);
      for k := 0 to High(Extra[S].HudUntil) do
        Extra[S].HudUntil[k] := ShiftTick(Extra[S].HudUntil[k], Delta, MaxLongInt);
      Finalize(Extra[S].Fight);
      FillChar(Extra[S].Fight, SizeOf(Extra[S].Fight), 0);
    end;
    MV.ListTick := ShiftTick(MV.ListTick, Delta, GameTick);
    MV.StartTick := ShiftTick(MV.StartTick, Delta, GameTick);
    MV.LastEndTick := ShiftTick(MV.LastEndTick, Delta, GameTick);
    MV.GapUntil := ShiftTick(MV.GapUntil, Delta, MaxLongInt);
    MV.SoldatUntil := ShiftTick(MV.SoldatUntil, Delta, MaxLongInt);
    MV.ChangeDue := ShiftTick(MV.ChangeDue, Delta, MaxLongInt);
    MV.ChangingUntil := ShiftTick(MV.ChangingUntil, Delta, MaxLongInt);
    MV.MapStartTick := ShiftTick(MV.MapStartTick, Delta, GameTick);
    MV.KickVoteUntil := ShiftTick(MV.KickVoteUntil, Delta, MaxLongInt);
    for k := 0 to High(MV.Starters) do
      MV.Starters[k].UntilTick := ShiftTick(MV.Starters[k].UntilTick, Delta, MaxLongInt);
    FStay.EndTick := ShiftTick(FStay.EndTick, Delta, GameTick);
    if FPausedSince <> 0 then
      FPausedSince := Max(1, ShiftTick(FPausedSince, Delta, GameTick));
  end;
end;

procedure TZSEngine.SecondAccounting;
var
  S, Idx, D, M, W, Humans, T, B: LongInt;
  P: PPlayerProfile;
  H, Mi, Se, Ms: Word;
  Dow, Today: LongInt;
  TeamFlag: array[0..5] of Boolean;
  On, Survive, ClimbCount: Boolean;
  { [Matrix]: the counters of the player before the second counts }
  MxS: TMxSnap;
begin
  Humans := HumansPlaying;
  On := StatsOn;
  Survive := SurvivalOn;
  M := Match.MapIndex;
  if M >= DB.MapCount then
    M := -1;
  DecodeTime(Now, H, Mi, Se, Ms);
  Dow := DayOfWeek(Now) - 1;
  Today := DayKey(Now);
  D := DailyEntry;
  { how many play at which part of the match, counted whenever somebody plays }
  if Match.Active and (M >= 0) and (Match.TotalSeconds > 0) and (Humans > 0) then
  begin
    B := EnsureRange(Max(0, GameTick - Match.StartTick) div TICKS_PER_SECOND * 10 div Match.TotalSeconds, 0, 9);
    Inc(DB.Maps[M].CurveSum[B], Humans);
    Inc(DB.Maps[M].CurveSecs[B]);
    DB.TouchMap(M);
  end;
  if On then
  begin
    if M >= 0 then
    begin
      Inc(DB.Maps[M].ActiveTimePlays);
      Inc(DB.Maps[M].HumansSampleSum, Humans);
      Inc(DB.Maps[M].HumansSampleCount);
      { played with the statistics on (LastLoadedTime: the map ran at all) }
      DB.Maps[M].LastPlayedTime := Now;
      DB.TouchMap(M);
    end;
  end;
  { 7.9.0 (audit CMD-06): the activity (!activity, the hours of the website) counts the players of a climb server too,
    from as many players as the statistics need: it counts no combat, but its players are there all the same - and
    (review PP-06) the record of the day counts them with their play time (below) }
  ClimbCount := ClimbOn and (Humans >= Max(1, Cfg.MinHumansForStats));
  if On or ClimbCount then
  begin
    Inc(DB.Server.HourlyActivity[H], Humans);
    Inc(DB.Server.WeekdayHour[Dow, H], Humans);
    Inc(DB.Server.Daily[D].PlaySeconds, Humans);
    DB.TouchServer;
  end;

  FillChar(TeamFlag, SizeOf(TeamFlag), 0);
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Alive and (Live[S].Flags and EF_A_FLAGGER <> 0) and (Live[S].Team >= 0) and (Live[S].Team <= 5) then
      TeamFlag[Live[S].Team] := True;

  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active or not Live[S].Human then
      Continue;
    if Live[S].Team = TEAM_SPEC then
      Inc(Extra[S].SpecSeconds)
    else
      Inc(Extra[S].PlaySeconds);
    if Extra[S].PlaySeconds + Extra[S].SpecSeconds >= NAME_TIME_FLUSH_SECONDS then
      NoteNameTime(S);
    Idx := Identity.StatsIndex(S);
    if not DB.Valid(Idx) then
      Continue;
    P := DB.Profiles[Idx];
    if Live[S].Team = TEAM_SPEC then
    begin
      Inc(P^.TimeOnSpectator);
      DB.Touch(Idx);
      Continue;
    end;
    if not On then
    begin
      { 7.9.0 (review PP-06): the players of the day of a climb server, counted with its activity (ClimbCount): an
        account once a day by a mark of its own (ClimbDayKey) - the periods of combat are not touched there - and
        not when the statistics of combat counted it that day already (CountCombatStats = 1) }
      if ClimbCount and (P^.ClimbDayKey <> Today) then
      begin
        { combat counted him today when the day has seconds of play: points paid or a kill before the first second
          move the day of the periods as well }
        if (P^.Period[PERIOD_DAY].Key <> Today) or (P^.Period[PERIOD_DAY].TimePlayed = 0) then
        begin
          Inc(DB.Server.Daily[D].Uniques);
          if P^.RegisterTime >= Trunc(Now) then
            Inc(DB.Server.Daily[D].NewPlayers);
        end;
        P^.ClimbDayKey := Today;
        DB.Touch(Idx);
      end;
      Continue;
    end;
    { ... and those of combat once - at the first second of play of the day, not at points paid or a kill before it,
      which move the day of the periods too -, also when the climb counted them that day (ClimbDayKey: 0 without
      Climb) }
    if ((P^.Period[PERIOD_DAY].Key <> Today) or (P^.Period[PERIOD_DAY].TimePlayed = 0)) and
       (P^.ClimbDayKey <> Today) then
    begin
      Inc(DB.Server.Daily[D].Uniques);
      if P^.RegisterTime >= Trunc(Now) then
        Inc(DB.Server.Daily[D].NewPlayers);
    end;
    Inc(P^.TimePlayed);
    MxSecond(Self, S, Idx);
    MxSnap(Self, Idx, MxS);
    if Live[S].Alive then
    begin
      if Survive then
        Inc(P^.TimeAlive);
      W := WepSlot(Live[S].Weapon);
      if (W >= 0) and (Live[S].Weapon <> WEP_NONE) then
        Inc(P^.Weapons[W].TimeUsedSeconds);
      if Live[S].Weapon = WEP_CHAINSAW then
        Inc(P^.ChainsawTimeUsedSeconds);
      if Match.GameStyle = GS_RM then
      begin
        if IsBow(Live[S].Weapon) then
          Inc(P^.RamboMode.TimeWithBow)
        else
          Inc(P^.RamboMode.TimeWithoutBow);
      end;
      if Live[S].Flags and EF_A_FLAGGER <> 0 then
        Inc(P^.TimeHoldingFlags);
      if Match.GameStyle = GS_HTF then
      begin
        T := Live[S].Team;
        if Live[S].Flags and EF_A_FLAGGER <> 0 then
          Inc(P^.HTFMode.TimeWhenHaveFlag)
        else
          Inc(P^.HTFMode.TimeWhenNotHaveFlag);
        if (T >= 0) and (T <= 5) and TeamFlag[T] then
          Inc(P^.HTFMode.TimeWhenTeamHaveFlag)
        else
          Inc(P^.HTFMode.TimeWhenTeamNotHaveFlag);
        if (Live[S].Flags and EF_A_FLAGGER <> 0) and (Live[S].ContestedSinceTick > 0) and
           (GameTick - Live[S].ContestedSinceTick >= Round(Cfg.ContestedHoldSeconds * TICKS_PER_SECOND)) then
        begin
          Inc(P^.ContestedHolds);
          Live[S].ContestedSinceTick := 0;
          HudEvent(S, 'Held the flag under fire');
        end;
      end;
      { only the seconds that counted: a life begun on an empty server does not turn into a record
        the moment a second player joins }
      if Survive then
      begin
        Inc(Live[S].LifeSeconds);
        if Live[S].LifeSeconds > P^.LongestLifeSec then
          P^.LongestLifeSec := Live[S].LifeSeconds;
      end;
    end
    else if Survive then
      Inc(P^.TimeDeath);
    if Live[S].Flags and EF_A_FLAGGER = 0 then
      Live[S].ContestedSinceTick := 0;
    MxSecondEnd(Self, S, MxS);
    AddActivity(DB, Idx, Match.GameStyle, 0, 0, 0, 0, 0, 0, 0, 1);
    NoteProtectionActivity(DB, Idx, Cfg);
    DB.Touch(Idx);
  end;
end;

{ The seconds of the session on the name the player uses (OtherNames: TimePlayed, TimeOnSpectator,
  "Most played" of the profile) go to the account and start again from 0: every
  NAME_TIME_FLUSH_SECONDS and at the shutdown; a leave writes them itself (EvLeave). }
procedure TZSEngine.NoteNameTime(S: LongInt);
var
  Idx: LongInt;
begin
  Idx := Identity.StatsIndex(S);
  if not DB.Valid(Idx) or ((Extra[S].PlaySeconds = 0) and (Extra[S].SpecSeconds = 0)) then
    Exit;
  DB.NoteName(Idx, Live[S].Name, False, Extra[S].PlaySeconds, Extra[S].SpecSeconds, Cfg.NameHistoryLimit);
  Extra[S].PlaySeconds := 0;
  Extra[S].SpecSeconds := 0;
end;
