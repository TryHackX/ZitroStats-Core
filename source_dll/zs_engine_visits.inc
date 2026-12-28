{ zs_engine_visits.inc - the visits of the players (part of zs_engine): a player who dropped out because his game had to
  fetch the new map reads so when he is back, short visits go to short-visits.log ([General] ShortVisitDays), and the
  webhook hears that somebody plays on a server that was empty (the event "players").

  All of it is kept in memory only: a script that starts again (/recompile) knows nothing of before. The times are ticks
  of VisitNow, which stands still in a pause and does not start again with the tick counter of the server. }

const
  FETCH_LEAVE_TICKS = 25 * TICKS_PER_SECOND;   { a leave so soon after a map change: his game may fetch the map }
  FETCH_BACK_TICKS = 120 * TICKS_PER_SECOND;   { and he is back by then }
  SHORT_VISIT_TICKS = 180 * TICKS_PER_SECOND;
  VISIT_BACK_TICKS = 600 * TICKS_PER_SECOND;
  SHORT_VISITS_LOG = 'short-visits.log';

  { how far a visit got; a run is one of [Climb] }
  VST_JOINED = 0;
  VST_TEAM = 1;
  VST_SPAWNED = 2;
  VST_MOVED = 3;
  VST_RUN = 4;
  VST_NAMES: array[VST_JOINED..VST_RUN] of AnsiString = ('joined', 'chose a team', 'spawned', 'moved', 'started a run');

function TZSEngine.VisitNow: Int64;
begin
  Result := FVisitClock + Max(0, GameTick - FVisitTick);
end;

procedure TZSEngine.VisitStage(S, Stage: LongInt);
begin
  if Stage > Extra[S].Stage then
    Extra[S].Stage := Stage;
end;

{ the number of a player's account, 0 = none or not known yet }
function TZSEngine.VisitAccount(S: LongInt): LongInt;
var
  Idx: LongInt;
begin
  Idx := Identity.ProfileIndex(S);
  if DB.Valid(Idx) then
    Result := DB.Profiles[Idx]^.ID
  else
    Result := 0;
end;

{ the past visit of that account or computer, -1 = none }
function TZSEngine.VisitFind(Account: LongInt; const Hwid: AnsiString): LongInt;
var
  k: LongInt;
begin
  for k := High(FPast) downto 0 do
    if ((Account > 0) and (FPast[k].Account = Account)) or ((Hwid <> '') and SameText(FPast[k].Hwid, Hwid)) then
      Exit(k);
  Result := -1;
end;

{ a player leaves; his account, his computer and his place are still known }
procedure TZSEngine.VisitEnd(S: LongInt; Kicked: Boolean);
var
  V: TPastVisit;
  k, n, Idx, Others, Tries: LongInt;
  AtChange: Boolean;
  Got, How: AnsiString;
begin
  { the demo recorder of the server, or a player turned away at the door }
  if (Identity.Slots[S].IP = '') or (Identity.Slots[S].IP = '0.0.0.0') then
    Exit;
  V.Account := VisitAccount(S);
  V.Hwid := Identity.Slots[S].Hwid;
  V.Left := VisitNow;
  AtChange := (FMapChangeAt > 0) and (V.Left - FMapChangeAt <= FETCH_LEAVE_TICKS);
  V.AtMapChange := AtChange and not Kicked;
  V.Short := (Cfg.ShortVisitDays > 0) and not Extra[S].VisitOld and (GameTick - Live[S].JoinTick < SHORT_VISIT_TICKS);
  V.Told := False;
  if V.Short then
  begin
    Got := VST_NAMES[Extra[S].Stage];
    if Extra[S].Stage = VST_RUN then
    begin
      Tries := 0;
      Idx := Identity.ProfileIndex(S);
      if DB.Valid(Idx) then
        Tries := Max(0, DB.Profiles[Idx]^.ClimbAttempts - Live[S].SessionStartAttempts);
      Got := Got + Format(', attempts: %d', [Tries]);
    end;
    Others := HumansPlaying;
    if not Live[S].PendingKick and (Live[S].Team <> TEAM_SPEC) then
      Dec(Others);
    if Kicked then
      How := 'kicked'
    else if AtChange then
      How := 'left at a map change'
    else
      How := 'left';
    AppendLog(SHORT_VISITS_LOG, Format('%s | %s | %d s | %s | others in teams: %d | %s | %s', [ServerLabel(Self),
      Match.MapName, (GameTick - Live[S].JoinTick) div TICKS_PER_SECOND, Got, Others, How, Live[S].Name]), TAG_VISITS);
  end;

  k := VisitFind(V.Account, V.Hwid);
  if k >= 0 then
  begin
    if V.Account = 0 then
      V.Account := FPast[k].Account;
    V.Told := FPast[k].Told;
    FPast[k] := V;
    Exit;
  end;
  if not V.AtMapChange and not V.Short then
    Exit;
  { the visits nobody comes back from any more go; who read the line stays, he reads it once }
  n := 0;
  for k := 0 to High(FPast) do
    if FPast[k].Told or (V.Left - FPast[k].Left <= VISIT_BACK_TICKS) then
    begin
      FPast[n] := FPast[k];
      Inc(n);
    end;
  SetLength(FPast, n + 1);
  FPast[n] := V;
end;

{ a player whose account is known by now (or who has none): was he here a moment ago? }
procedure TZSEngine.VisitLook(S: LongInt);
var
  k: LongInt;
  Away: Int64;
  Text: AnsiString;
begin
  Extra[S].VisitLooked := True;
  k := VisitFind(VisitAccount(S), Identity.Slots[S].Hwid);
  if k < 0 then
    Exit;
  Away := Max(0, VisitNow - (GameTick - Live[S].JoinTick) - FPast[k].Left);
  if FPast[k].Short and (Away <= VISIT_BACK_TICKS) then
  begin
    FPast[k].Short := False;
    if Away < 60 * TICKS_PER_SECOND then
      Text := Format('%d s', [Away div TICKS_PER_SECOND])
    else
      Text := Format('%d min', [Away div (60 * TICKS_PER_SECOND)]);
    AppendLog(SHORT_VISITS_LOG, Format('%s | back after %s | %s', [ServerLabel(Self), Text, Live[S].Name]), TAG_VISITS);
  end;
  Extra[S].Refetched := FPast[k].AtMapChange and not FPast[k].Told and (Away <= FETCH_BACK_TICKS);
end;

{ after the welcome: why the player dropped out }
procedure TZSEngine.VisitTell(S: LongInt);
var
  k: LongInt;
  Lines: TInboxLines;
begin
  if not Extra[S].Refetched then
    Exit;
  Extra[S].Refetched := False;
  k := VisitFind(VisitAccount(S), Identity.Slots[S].Hwid);
  if k >= 0 then
    FPast[k].Told := True;
  Say(S, 'Your game had to fetch this map, so it reconnected.', CLR_HINT);
  Lines := SiteWelcomeLines(True, 'Starter maps in one ZIP: {url}', Cfg.StarterMapsUrl);
  for k := 0 to High(Lines) do
    Say(S, Lines[k], CLR_HINT);
end;

{ once a second (EvTick): the clock of the visits, and who plays: the webhook hears it once until nobody does, the
  accounts of PlayersIgnore being nobody }
procedure TZSEngine.VisitsSecond(Paused: Boolean);
var
  S: LongInt;
  Somebody, Stayed: Boolean;
begin
  if not Paused then
    Inc(FVisitClock, Max(0, GameTick - FVisitTick));
  FVisitTick := GameTick;
  Somebody := False;
  Stayed := False;
  for S := 1 to MAX_PLAYERS do
    if not Live[S].Active or not Live[S].Human or Live[S].PendingKick or (Live[S].Team = TEAM_SPEC) then
      Extra[S].TeamSince := 0
    else
    begin
      if Extra[S].TeamSince = 0 then
        Extra[S].TeamSince := Max(1, FVisitClock);
      if Pos(',' + IntToStr(VisitAccount(S)) + ',', Cfg.WebhookPlayersIgnore) > 0 then
        Continue;
      Somebody := True;
      { whether PlayersIgnore names him is known only with his account }
      if not Identity.IsPending(S) and
        (FVisitClock - Extra[S].TeamSince >= Int64(Cfg.WebhookPlayersAfter) * TICKS_PER_SECOND) then
        Stayed := True;
    end;
  if not Somebody then
    FPlayersTold := False
  else if Stayed and not FPlayersTold and ((FPlayersAt = 0) or
    (FVisitClock - FPlayersAt >= Int64(Cfg.WebhookPlayersPause) * 60 * TICKS_PER_SECOND)) then
    if WebhookPlayers(Self) then
    begin
      FPlayersTold := True;
      FPlayersAt := Max(1, FVisitClock);
    end;
end;

{ after the start and once a day: the lines of short-visits.log older than ShortVisitDays go }
procedure TZSEngine.VisitsTrim(Today: LongInt);
var
  Job: TStoreJob;
begin
  if (Cfg.ShortVisitDays <= 0) or (FVisitDay = Today) or FReadOnly or (IO = nil) or (LogDir = '') then
    Exit;
  FVisitDay := Today;
  Job := NewJob(sjTrimText, 0, TAG_VISITS);
  Job.Path := StorePath(LogDir, SHORT_VISITS_LOG);
  Job.Data := FormatDateTime('yyyy-mm-dd', Date - Cfg.ShortVisitDays);
  IO.Enqueue(Job);
end;
