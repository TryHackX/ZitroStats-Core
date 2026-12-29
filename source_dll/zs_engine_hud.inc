{ zs_engine_hud.inc - the HUD and the welcome of a player (part of zs_engine) }

procedure TZSEngine.RefreshHud(Slot: LongInt; Force: Boolean);
var
  Idx, k, n: LongInt;
  Text, Ev: AnsiString;
  A: TZSAction;
begin
  Idx := Identity.ProfileIndex(Slot);
  if not Cfg.HudEnabled or not DB.Valid(Idx) or not DB.Profiles[Idx]^.DisplayHUD or (Live[Slot].Team = TEAM_SPEC) then
  begin
    if ClimbOn then
      ClimbHudPublish(Slot, False, '');
    if Extra[Slot].HudText <> '' then
    begin
      A := NewAction(ACT_BIGTEXT, Slot, Cfg.HudColor, ' ');
      A.P1 := Cfg.HudLayer;
      A.P2 := Cfg.HudX;
      A.P3 := Cfg.HudY;
      A.F1 := Cfg.HudScale;
      A.F2 := 1;
      EmitAction(A);
      Extra[Slot].HudText := '';
    end;
    Extra[Slot].HudEvents := nil;
    Extra[Slot].HudUntil := nil;
    Exit;
  end;
  { the notes on one line: each stays [HUD] EventSeconds from the refresh that first shows it (a
    refresh a second; half a second of slack keeps a late or early tick from adding or taking one) }
  FitHudUntil(Extra[Slot]);
  Ev := '';
  n := 0;
  for k := 0 to High(Extra[Slot].HudEvents) do
  begin
    if Extra[Slot].HudUntil[k] = 0 then
      Extra[Slot].HudUntil[k] := GameTick + Max(1, Cfg.HudEventSeconds) * TICKS_PER_SECOND - TICKS_PER_SECOND div 2
    else if GameTick >= Extra[Slot].HudUntil[k] then
      Continue;
    Ev := Ev + '  ' + Extra[Slot].HudEvents[k];
    Extra[Slot].HudEvents[n] := Extra[Slot].HudEvents[k];
    Extra[Slot].HudUntil[n] := Extra[Slot].HudUntil[k];
    Inc(n);
  end;
  SetLength(Extra[Slot].HudEvents, n);
  SetLength(Extra[Slot].HudUntil, n);
  if Identity.Slots[Slot].Locked then
  begin
    if ClimbOn then
      ClimbHudPublish(Slot, False, '');
    Text := 'Not logged in - stats are not saved';
  end
  { [Climb]: the game thread draws the line - the time counted from the server's ticks }
  else if ClimbOn then
  begin
    ClimbHudPublish(Slot, True, Ev);
    Extra[Slot].HudText := '';
    Exit;
  end
  else
    Text := Format('Rank: %d/%d  Points: %d%s', [PlayerRank(Idx), DB.Ranks[RANK_POINTS].Count, DB.Profiles[Idx]^.Points, Ev]);
  if Force or (Text <> Extra[Slot].HudText) or
     (GameTick - Extra[Slot].HudSentTick >= Max(1, Cfg.HudRefreshSeconds) * TICKS_PER_SECOND) then
  begin
    A := NewAction(ACT_BIGTEXT, Slot, Cfg.HudColor, Text);
    A.P1 := Cfg.HudLayer;
    A.P2 := Cfg.HudX;
    A.P3 := Cfg.HudY;
    A.F1 := Cfg.HudScale;
    A.F2 := (Max(1, Cfg.HudRefreshSeconds) + 3) * TICKS_PER_SECOND;
    EmitAction(A);
    Extra[Slot].HudText := Text;
    Extra[Slot].HudSentTick := GameTick;
  end;
end;

const
  { R is the key of a restart whatever [Climb] ResetMethod says }
  CLIMB_FIRST_HINT = 'Reach the flag at the end of the map. R = start again.';

procedure TZSEngine.WelcomePlayer(Slot: LongInt);
var
  Idx, Mode, Rank, k: LongInt;
  Points: Double;
  Text: AnsiString;
  Lines: TInboxLines;
begin
  { while an account stands in for the Steam account there is no rank to tell: the welcome comes with Steam's answer }
  if Identity.IsPending(Slot) or Identity.OnHelper(Slot) or (Live[Slot].Team = TEAM_SPEC) then
    Exit;
  Extra[Slot].Welcomed := True;
  Idx := Identity.ProfileIndex(Slot);
  if Cfg.WelcomeEnabled and DB.Valid(Idx) and not Identity.Slots[Slot].Locked then
  begin
    if ClimbOn then
    begin
      { the PURE place (!climbtop, the website) whatever the map or the mode; the mode the player climbs in now adds
        its own place when it has points }
      Rank := ClimbAccountRank(DB.Profiles[Idx]^.ID, CLIMB_PURE, Points);
      Text := Format('Welcome %s! Climb %s: ', [Live[Slot].Name, ClimbModeTitle(CLIMB_PURE)]);
      if Rank > 0 then
        Text := Text + Format('#%d, %s points.', [Rank, FloatStr(Points, 1)])
      else
        Text := Text + 'unranked.';
      Mode := ClimbModeOf(Slot);
      if ClimbCoopMap then Mode := CLIMB_COOP;
      if Mode <> CLIMB_PURE then
      begin
        k := ClimbAccountRank(DB.Profiles[Idx]^.ID, Mode, Points);
        if k > 0 then
          Text := Text + Format(' %s: #%d, %s points.', [ClimbModeTitle(Mode), k, FloatStr(Points, 1)]);
      end;
    end
    else
      Text := Format('Welcome %s! Rank %d/%d, %d points.', [Live[Slot].Name, PlayerRank(Idx), DB.Ranks[RANK_POINTS].Count,
        DB.Profiles[Idx]^.Points]);
    { who never finished a climb map has no rank to read about: he hears what to do }
    if ClimbOn and (DB.Profiles[Idx]^.ClimbFinishes = 0) then
    begin
      if Cfg.WelcomeBroadcast then
        for k := 1 to MAX_PLAYERS do
          if k <> Slot then
            Say(k, Text, CLR_GOOD);
      Say(Slot, Format('Welcome %s! ', [Live[Slot].Name]) + CLIMB_FIRST_HINT, CLR_GOOD);
    end
    else if Cfg.WelcomeBroadcast then
      Broadcast(Text, CLR_GOOD)
    else
      Say(Slot, Text, CLR_GOOD);
    { a password and the Steam version are for players without Steam; later TIdentityManager.AccountHint says it again }
    if not FReadOnly and not Identity.IsSteamSession(Slot) and not Identity.WaitsForSteam(Slot) and
       not IsRegistered(DB.Profiles[Idx]^) then
    begin
      Say(Slot, 'Your stats belong to this computer. Protect them with a password: /register', CLR_HINT);
      Say(Slot, 'Or play the free Steam version: Steam protects your account, without a password.', CLR_HINT);
    end;
  end;
  VisitTell(Slot);
  { he spawned before his account was known }
  if Live[Slot].Alive then
    ClimbFirstNote(Slot);
  { the line about the website ([Messages] SiteWelcome), to the player only and also without the welcome;
    the new messages of the website follow when the mirror thread has read them (zs_mysql: InboxTick) }
  Lines := SiteWelcomeLines(Cfg.SiteWelcome, Cfg.SiteWelcomeText, Cfg.WebsiteUrl);
  for k := 0 to High(Lines) do
    Say(Slot, Lines[k], CLR_HINT);
end;
