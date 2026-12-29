{ zs_commands: the climb commands ([Climb], zs_engine_climb.inc, zs_climb). zs_help.pas lists them all }

{$I zs_cmd_climb_times.inc}
{$I zs_cmd_climb_lists.inc}

{ !race, !trail [wr|pb|off]: alone it turns the record on, or off when it is on }
procedure CmdClimbRace(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray);
var
  Sub, What: AnsiString;
  Now, Kind: LongInt;
begin
  { the marker and the trail are drawn for a player in the game }
  if not E.SlotValid(Slot) then
  begin
    Out(E, Slot, Format('!%s is for players on the server.', [Cmd]), CLR_WARN);
    Exit;
  end;
  if Cmd = 'race' then
    Now := E.ClimbRaceKind(Slot)
  else
    Now := E.ClimbTrailKind(Slot);
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = 'wr') or (Sub = 'record') then
    Kind := RACE_WR
  else if (Sub = 'pb') or (Sub = 'best') then
    Kind := RACE_PB
  else if Sub = 'off' then
    Kind := 0
  else if Sub = '' then
  begin
    if Now = 0 then
      Kind := RACE_WR
    else
      Kind := 0;
  end
  else
  begin
    Out(E, Slot, Format('Usage: !%s [wr|pb|off]', [Cmd]), CLR_WARN);
    Exit;
  end;
  if Kind = RACE_PB then
    What := 'your best'
  else
    What := 'the record';
  if Cmd = 'race' then
  begin
    E.ClimbRaceSet(Slot, Kind);
    if Kind = 0 then
      Out(E, Slot, 'Race marker off.', CLR_GOOD)
    { in PURE mode without a replay the engine said that the marker shows once there is one: no second line }
    else if (E.ClimbModeOf(Slot) <> CLIMB_PURE) or E.ClimbRaceHasReplay(Slot, Kind) then
    begin
      if Kind = RACE_PB then
        Sub := 'PB'
      else
        Sub := 'WR';
      Out(E, Slot, Format('Race marker on: "%s" shows where %s was at this moment of your run (PURE mode). !race off.',
        [Sub, What]), CLR_GOOD);
    end;
  end
  else
  begin
    E.ClimbTrailSet(Slot, Kind);
    if Kind = 0 then
      Out(E, Slot, 'Trail off.', CLR_GOOD)
    else if not E.ClimbRaceHasReplay(Slot, Kind) then
      Out(E, Slot, Format('No replay of %s on this map yet: the trail shows once there is one (!trail off).', [What]),
        CLR_HINT)
    else
      Out(E, Slot, Format('Trail on: dots along the way of %s. !trail off.', [What]), CLR_GOOD);
  end;
end;

{ !replay [wr|pb|#run|player] [save], !replay stop|pause: a bot runs a replay of this map for the player,
  over and over, his line on the HUD shows the time of the replay and the keys it presses }
procedure CmdClimbReplay(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub, Who, Msg, What: AnsiString;
  Run, Idx, k, Mode, i: LongInt;
  Board: TIntArray;
begin
  if Slot <= 0 then
  begin
    Out(E, Slot, 'Only a player in the game watches a replay.', CLR_WARN);
    Exit;
  end;
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = 'stop') or (Sub = 'off') then
  begin
    if E.ClimbReplayOwner = Slot then
    begin
      E.ClimbReplayStop(Slot, False);
      Out(E, Slot, 'Replay off.', CLR_GOOD);
    end
    else
      Out(E, Slot, 'You watch no replay.', CLR_HINT);
    Exit;
  end;
  if (Sub = 'pause') or (Sub = 'restart') then
  begin
    E.ClimbReplayControl(Slot, Sub);
    Exit;
  end;
  Mode := CLIMB_PURE;
  Who := '';
  for i := 1 to High(W) do
    if SameText(W[i], 'save') then
      Mode := CLIMB_SAVE
    else if SameText(W[i], 'pure') then
      Mode := CLIMB_PURE
    else
      Who := Trim(Who + ' ' + W[i]);
  Run := 0;
  What := '';
  if (Who = '') or SameText(Who, 'wr') or SameText(Who, 'record') then
  begin
    Board := E.DB.Climb.Board(E.Match.MapName, Mode);
    if Length(Board) > 0 then
      Run := E.DB.Climb[Board[0]]^.BestRun;
    What := 'the record';
  end
  else if (Who[1] = '#') and (StrToIntDef(Copy(Who, 2, 12), 0) > 0) then
  begin
    Run := StrToIntDef(Copy(Who, 2, 12), 0);
    What := 'run ' + Who;
  end
  else
  begin
    if SameText(Who, 'pb') or SameText(Who, 'best') then
      Idx := ViewerIndex(E, Slot)
    else
      Idx := FindProfileText(E, Who, Slot);
    if not E.DB.Valid(Idx) then
    begin
      NotFound(E, Slot);
      Exit;
    end;
    k := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, Mode, E.Match.MapName);
    if (k >= 0) and ClimbCounts(E.DB.Climb[k]^) then
      Run := E.DB.Climb[k]^.BestRun;
    What := 'the best of ' + E.DB.Profiles[Idx]^.ActiveName;
  end;
  if Run <= 0 then
  begin
    Out(E, Slot, Format('No replay of %s on this map (%s).', [What, ClimbModeTitle(Mode)]), CLR_HINT);
    Exit;
  end;
  if not E.ClimbReplayStart(Slot, Run, REPLAY_LOOP, Msg) then
  begin
    Out(E, Slot, Msg, CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Format('Replay of %s (run #%d) requested. Controls: !watch, !replay pause|restart|stop.', [What, Run]), CLR_GOOD);
end;

{ !ghost [pb|wr|off]: a bot runs a replay along your own runs - it starts with your first move and is back at
  the start when you start again: race your best (or the record) in the game }
procedure CmdClimbRaceGhost(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub, Msg, What: AnsiString;
  Run, Idx, k, Kind: LongInt;
  Board: TIntArray;
begin
  Kind := RACE_PB;
  if Slot <= 0 then
  begin
    Out(E, Slot, 'Only a player races a ghost.', CLR_WARN);
    Exit;
  end;
  Sub := 'pb';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if (Sub = 'off') or (Sub = 'stop') then
  begin
    if E.ClimbReplayOwner = Slot then
    begin
      E.ClimbReplayStop(Slot, False);
      Out(E, Slot, 'Your ghost is off.', CLR_GOOD);
    end
    else
      Out(E, Slot, 'You race no ghost.', CLR_HINT);
    Exit;
  end;
  Run := 0;
  if (Sub = 'wr') or (Sub = 'record') then
  begin
    Kind := RACE_WR;
    Board := E.DB.Climb.Board(E.Match.MapName, CLIMB_PURE);
    if Length(Board) > 0 then
      Run := E.DB.Climb[Board[0]]^.BestRun;
    What := 'the record';
  end
  else if (Sub = 'pb') or (Sub = 'best') then
  begin
    Idx := ViewerIndex(E, Slot);
    if E.DB.Valid(Idx) then
    begin
      k := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, CLIMB_PURE, E.Match.MapName);
      if (k >= 0) and ClimbCounts(E.DB.Climb[k]^) then
        Run := E.DB.Climb[k]^.BestRun;
    end;
    What := 'your best';
  end
  else
  begin
    Out(E, Slot, 'Usage: !ghost [pb|wr|off]', CLR_WARN);
    Exit;
  end;
  if Run <= 0 then
  begin
    Out(E, Slot, Format('No replay of %s on this map yet (PURE).', [What]), CLR_HINT);
    Exit;
  end;
  if not E.ClimbReplayStart(Slot, Run, REPLAY_RACE, Msg, Kind) then
  begin
    Out(E, Slot, Msg, CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Format('Ghost of %s (run #%d) requested. Move to start and press R to reset. !ghost off.', [What, Run]), CLR_GOOD);
end;

procedure CmdClimbGhost(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub: AnsiString;
begin
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  if Sub = 'on' then
    E.ClimbGhostSet(True)
  else if Sub = 'off' then
    E.ClimbGhostSet(False)
  else if Sub <> '' then
  begin
    Out(E, Slot, 'Usage: /climb_ghost [on|off]', CLR_WARN);
    Exit;
  end;
  if E.ClimbGhostWanted and (E.ClimbGhostWaits <> '') then
    Out(E, Slot, 'The ghost is on, but ' + E.ClimbGhostWaits, CLR_WARN)
  else if E.ClimbGhostWanted then
    Out(E, Slot, 'The ghost is on: a dummy bot runs the PURE record of every map that has its replay (not on nade maps). ' +
      'Until settings.ini is read again ([Climb] Ghost).', CLR_GOOD)
  else
    Out(E, Slot, 'The ghost is off.', CLR_GOOD);
end;

{ /climb_hud [preview]: the layers, places and sizes of the texts of a climber, and with preview a sample
  of each on the admin's screen for NoteSeconds - to tune [HUD] / [Climb] Timer* / Note* without a run }
procedure CmdClimbHud(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Layout, Notes: AnsiString;

  { a scale with three decimals and a dot, whatever the locale }
  function Sc(V: Single): AnsiString;
  var
    M: LongInt;
  begin
    M := Round(V * 1000);
    Result := Format('%d.%.3d', [M div 1000, M mod 1000]);
  end;

begin
  if E.Cfg.ClimbHudSplit then
    Layout := 'split'
  else
    Layout := 'in the line';
  if E.Cfg.ClimbNotes then
    Notes := 'on'
  else
    Notes := 'off';
  Out(E, Slot, Format('HUD line: layer %d at %d,%d scale %s; running time (%s): layer %d at %d,%d scale %s',
    [E.Cfg.HudLayer, E.Cfg.HudX, E.Cfg.HudY, Sc(E.Cfg.HudScale), Layout, E.Cfg.ClimbTimerLayer, E.Cfg.ClimbTimerX,
    E.Cfg.ClimbTimerY, Sc(E.Cfg.ClimbTimerScale)]), CLR_HINT);
  Out(E, Slot, Format('notes in the middle: %s, layers %d-%d, y %d, scale %s, %d s; race marker layer %d, trail %d-%d',
    [Notes, E.Cfg.ClimbNoteLayer, E.Cfg.ClimbNoteLayer + 1, E.Cfg.ClimbNoteY, Sc(E.Cfg.ClimbNoteScale),
    E.Cfg.ClimbNoteSeconds, E.Cfg.ClimbWtLayer, E.Cfg.ClimbWtLayer + 1, E.Cfg.ClimbWtLayer + E.Cfg.ClimbTrailPoints]),
    CLR_HINT);
  if (Length(W) < 2) or not SameText(W[1], 'preview') then
  begin
    Out(E, Slot, '/climb_hud preview shows a sample of every text on your screen.', CLR_HINT);
    Exit;
  end;
  if Slot <= 0 then
  begin
    Out(E, Slot, 'The preview is for a player in the game.', CLR_WARN);
    Exit;
  end;
  if not E.ClimbOn then
  begin
    Out(E, Slot, 'This is no climb server.', CLR_WARN);
    Exit;
  end;
  E.ClimbHudPreview(Slot);
  if not E.Cfg.ClimbNotes then
    Out(E, Slot, 'The notes in the middle are off ([Climb] Notes = 0).', CLR_HINT);
end;

{ !showtele (the points of the tele objects for 30 s, again: hidden) and !tplist (their places, 160 letters
  a line: zs_tele.TeleListLines) }
procedure CmdTele(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; Admin: Boolean);
var
  Lines: TStringArray;
  k, Color: LongInt;
  T: AnsiString;
begin
  if Cmd = 'showtele' then
  begin
    T := E.TeleShow(Slot, Admin, Color);
    Out(E, Slot, T, Color);
    Exit;
  end;
  if not E.TeleList(Slot, Admin, Lines) then
  begin
    Out(E, Slot, Lines[0], CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Lines[0], CLR_HINT);
  for k := 1 to High(Lines) do
    Out(E, Slot, Lines[k], WHITE);
end;

procedure CmdClimbCp(E: TZSEngine; Slot: LongInt; const W: TStringArray);
var
  Sub, Msg: AnsiString;
  k: LongInt;
  Ask: Boolean;
begin
  Sub := '';
  if Length(W) > 1 then
    Sub := LowerCase(W[1]);
  { a checkpoint is placed by standing there: all of them do not go by one word }
  Ask := (Sub = 'clear') and (E.ClimbZoneCount > 0) and ((Length(W) < 3) or not SameText(W[2], 'yes'));
  if (Sub = '') or (Sub = 'list') or Ask then
  begin
    Header(E, Slot, Format('Checkpoints of %s (%d)', [E.Match.MapName, E.ClimbZoneCount]), LINE_W);
    for k := 0 to E.ClimbZoneCount - 1 do
      Out(E, Slot, E.ClimbZoneText(k), CLR_ACTIVITY);
    if Ask then
      Out(E, Slot, '/climb_cp clear yes takes them all away.', CLR_WARN)
    else
      Out(E, Slot, '/climb_cp add [radius] where you stand, /climb_cp del <n>, /climb_cp clear. A run passes them in this order.',
        CLR_HINT);
    Exit;
  end;
  if (Sub <> 'add') and (Sub <> 'del') and (Sub <> 'clear') then
  begin
    Out(E, Slot, 'Usage: /climb_cp add [radius] | del <n> | list | clear', CLR_WARN);
    Exit;
  end;
  if Length(W) > 2 then
    k := StrToIntDef(W[2], 0)
  else
    k := 0;
  if E.ClimbZoneEdit(Slot, Sub, k, Msg) then
    Out(E, Slot, Msg, CLR_GOOD)
  else
    Out(E, Slot, Msg, CLR_WARN);
end;

function ClimbAdminName(E: TZSEngine; Slot: LongInt): AnsiString;
begin
  if (Slot >= 1) and (Slot <= MAX_PLAYERS) then
    Result := E.Live[Slot].Name
  else
    Result := 'console';
end;

{ /climb_pending age - how long the runs wait (the oldest first) and how many have a replay }
procedure ClimbPendingAge(E: TZSEngine; Slot: LongInt);
var
  Ids: TIntArray;
  k, Day, Older, Rep: LongInt;
  CR: PClimbRunRec;
  Age, Oldest: Double;
  Clr: LongInt;
  First: AnsiString;
begin
  Ids := E.DB.Climb.PendingRuns;
  if Length(Ids) = 0 then
  begin
    Out(E, Slot, 'No climb run waits for a check.', CLR_GOOD);
    Exit;
  end;
  Day := 0;
  Older := 0;
  Rep := 0;
  Oldest := -1;
  First := '';
  for k := 0 to High(Ids) do
  begin
    CR := E.DB.Climb.Run(Ids[k]);
    if CR = nil then
      Continue;
    Age := Max(0.0, Now - CR^.Date);
    if Age <= 1 then
      Inc(Day)
    else
      Inc(Older);
    if CR^.Replay then
      Inc(Rep);
    if Age > Oldest then
    begin
      Oldest := Age;
      First := Format('#%d %s', [CR^.RunId, Clip(CR^.MapName, 20)]);
    end;
  end;
  if Older > 0 then
    Clr := CLR_WARN
  else
    Clr := CLR_GOOD;
  Out(E, Slot, Format('Waiting %d | up to 24 h %d | older %d | oldest %s (%s) | replay %d/%d',
    [Length(Ids), Day, Older, FormatDurationShort(Round(Max(0.0, Oldest) * 86400)), First, Rep, Length(Ids)]),
    Clr);
  Out(E, Slot, 'Replay = its file was written, not checked. /climb_pending lists the runs.', CLR_HINT);
end;

{ !mapinfo attempts [map] - what an attempt is, and why there are fewer of them than restarts }
procedure CmdClimbMapAttempts(E: TZSEngine; Slot: LongInt; const Rest: AnsiString);
var
  Map, PerMin, Dist: AnsiString;
  M: LongInt;
begin
  if not ClimbMapOf(E, Slot, Rest, Map) then
    Exit;
  M := E.DB.FindMap(Map, False);
  Header(E, Slot, 'Climb attempts: ' + Map, LINE_W);
  if M >= 0 then
    Out(E, Slot, Format('Attempts %d | finishes %d | restarts (R) %d', [E.DB.Maps[M].ClimbAttempts,
      E.DB.Maps[M].ClimbFinishes, E.DB.Maps[M].ClimbResets]), WHITE);
  if E.Cfg.ClimbAttemptsPerMinute > 0 then
    PerMin := Format('at most %d a minute', [E.Cfg.ClimbAttemptsPerMinute])
  else
    PerMin := 'no limit a minute';
  if E.Cfg.ClimbAttemptMinDistance > 0 then
    Dist := Format(' or %d px from the start', [E.Cfg.ClimbAttemptMinDistance])
  else
    Dist := '';
  Out(E, Slot, Format('An attempt: after %d s%s | %s | a finish always counts', [E.Cfg.ClimbAttemptMinSeconds, Dist,
    PerMin]), CLR_HINT);
  Out(E, Slot, 'A quick R adds a restart, not an attempt.', CLR_HINT);
end;

{ !routeinfo - the checkpoints and the tele set of this map now, and whether your best PURE (or
  SAVE) time was made on them, so whether the times compare }
procedure CmdRouteInfo(E: TZSEngine; Slot: LongInt);
var
  Map, State, Tele, Route, Diff: AnsiString;
  SetId, Idx, Place, Mode: LongInt;
  T: PClimbTime;
  R: PClimbRunRec;
begin
  Map := E.Match.MapName;
  if Map = '' then
  begin
    Out(E, Slot, 'No map.', CLR_WARN);
    Exit;
  end;
  E.TeleMapInfo(Map, SetId, State);
  if SetId > 0 then
    Tele := Format('tele set #%d (%s)', [SetId, State])
  else
    Tele := 'no tele set';
  Route := E.ClimbRouteNow;
  Out(E, Slot, Format('%s: %d checkpoint(s) | %s', [Map, E.ClimbZoneCount, Tele]), WHITE);
  Idx := E.Identity.ProfileIndex(Slot);
  if not E.DB.Valid(Idx) then
    Exit;
  R := nil;
  Mode := CLIMB_PURE;
  repeat
    Place := E.DB.Climb.Find(E.DB.Profiles[Idx]^.ID, Mode, Map);
    if Place >= 0 then
    begin
      T := E.DB.Climb[Place];
      if (T <> nil) and (T^.BestRun > 0) then
        R := E.DB.Climb.Run(T^.BestRun);
    end;
    if (R <> nil) or (Mode = CLIMB_SAVE) then
      Break;
    Mode := CLIMB_SAVE;
  until False;
  if R = nil then
  begin
    Out(E, Slot, 'You have no time here yet.', CLR_HINT);
    Exit;
  end;
  Diff := '';
  if (R^.RouteId = '') or (R^.RouteId = 'mixed') or (R^.RouteId <> Route) then
    Diff := 'checkpoints';
  if R^.TeleSet <> SetId then
  begin
    if Diff <> '' then
      Diff := Diff + ' and ';
    Diff := Diff + 'tele set';
  end;
  if Diff = '' then
    Out(E, Slot, Format('Your %s best (run #%d): same route - the times compare.', [ClimbModeTitle(Mode), R^.RunId]),
      CLR_GOOD)
  else
    Out(E, Slot, Format('Your %s best (run #%d) had other %s - compare with care.', [ClimbModeTitle(Mode), R^.RunId,
      Diff]), CLR_WARN);
end;

{ !coopme <run> <run> - your part of two approved COOP runs of one map }
procedure CmdCoopMe(E: TZSEngine; Slot: LongInt; const W: TStringArray);

  function RunArg(const S: AnsiString): PClimbRunRec;
  begin
    Result := E.DB.Climb.Run(StrToIntDef(StringReplace(S, '#', '', [rfReplaceAll]), 0));
  end;

  function MemberOf(R: PClimbRunRec; Id: LongInt): LongInt;
  var
    k: LongInt;
  begin
    Result := -1;
    for k := 0 to High(R^.Squad) do
      if R^.Squad[k].AccountId = Id then
        Exit(k);
  end;

var
  Idx, Me, A, B: LongInt;
  R1, R2: PClimbRunRec;
begin
  if Length(W) < 3 then
  begin
    Out(E, Slot, 'Usage: !coopme <run> <run>  (two approved COOP runs of one map, from !coop or the website)', CLR_WARN);
    Exit;
  end;
  Idx := E.Identity.ProfileIndex(Slot);
  if not E.DB.Valid(Idx) then
  begin
    Out(E, Slot, 'Statistics are off for this session.', CLR_WARN);
    Exit;
  end;
  Me := E.DB.Profiles[Idx]^.ID;
  R1 := RunArg(W[1]);
  R2 := RunArg(W[2]);
  if (R1 = nil) or (R2 = nil) then
  begin
    Out(E, Slot, 'There is no such run.', CLR_WARN);
    Exit;
  end;
  if (R1^.Mode <> CLIMB_COOP) or (R2^.Mode <> CLIMB_COOP) or (R1^.Status <> CLIMB_APPROVED) or
     (R2^.Status <> CLIMB_APPROVED) then
  begin
    Out(E, Slot, 'Both must be approved COOP runs.', CLR_WARN);
    Exit;
  end;
  if not SameText(R1^.MapName, R2^.MapName) then
  begin
    Out(E, Slot, 'The runs are on different maps.', CLR_WARN);
    Exit;
  end;
  A := MemberOf(R1, Me);
  B := MemberOf(R2, Me);
  if (A < 0) or (B < 0) then
  begin
    Out(E, Slot, 'You are not in both squads.', CLR_WARN);
    Exit;
  end;
  Out(E, Slot, Format('COOP %s | #%d -> #%d | part %s%% -> %s%% | flag %s -> %s s | passes %d -> %d | time %s -> %s',
    [R1^.MapName, R1^.RunId, R2^.RunId, FloatStr(R1^.Squad[A].Share / 10, 1), FloatStr(R2^.Squad[B].Share / 10, 1),
     FloatStr(R1^.Squad[A].Holds / TICKS_PER_SECOND, 1), FloatStr(R2^.Squad[B].Holds / TICKS_PER_SECOND, 1),
     R1^.Squad[A].Passes, R2^.Squad[B].Passes, FormatClimbTicks(R1^.Ticks), FormatClimbTicks(R2^.Ticks)]), WHITE);
  if R1^.RouteId <> R2^.RouteId then
    Out(E, Slot, 'The checkpoints differ between the runs - compare with care.', CLR_HINT);
end;

procedure CmdClimbAdmin(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray);
var
  Id, M, k: LongInt;
  Msg, Reason, MapText: AnsiString;
begin
  if Cmd = 'climb_pending' then
  begin
    if (Length(W) > 1) and SameText(W[1], 'age') then
      ClimbPendingAge(E, Slot)
    else if Length(W) > 1 then
      ClimbPendingList(E, Slot, StrToIntDef(W[1], 1))
    else
      ClimbPendingList(E, Slot, 1);
    Exit;
  end;
  if Cmd = 'climb_mintime' then
  begin
    if Length(W) < 3 then
    begin
      Out(E, Slot, 'Usage: /climb_mintime <map> <seconds>  (a faster run waits for a check; 0 = none)', CLR_WARN);
      Exit;
    end;
    MapText := '';
    for k := 1 to High(W) - 1 do
      MapText := Trim(MapText + ' ' + W[k]);
    M := ExactMapOrSay(E, Slot, MapText);
    if M < 0 then
      Exit;
    if E.ClimbWebMapDecision('mintime', E.DB.Maps[M].MapName, W[High(W)], Msg) then
      Out(E, Slot, Msg, CLR_GOOD)
    else
      Out(E, Slot, Msg, CLR_WARN);
    Exit;
  end;
  { ReviewSource = web: the runs are decided on the website (zs_climb_decisions) }
  if (E.Cfg.ClimbReviewSource = 1) and ((Cmd = 'climb_approve') or (Cmd = 'climb_reject') or (Cmd = 'climb_delrun')) then
  begin
    Out(E, Slot, 'The runs are decided on the website here ([Climb] ReviewSource = web).', CLR_WARN);
    Exit;
  end;
  if Length(W) < 2 then
  begin
    Out(E, Slot, Format('Usage: /%s <run>  (/climb_pending lists them)', [Cmd]), CLR_WARN);
    Exit;
  end;
  Id := StrToIntDef(StringReplace(W[1], '#', '', []), 0);
  if Cmd = 'climb_run' then
    CmdClimbRun(E, Slot, Id)
  else if Cmd = 'climb_delrun' then
  begin
    { a wrong number would take the run of somebody else with its replay: the run is shown first }
    if (Length(W) < 3) or not SameText(W[2], 'yes') then
    begin
      CmdClimbRun(E, Slot, Id);
      if E.DB.Climb.Run(Id) <> nil then
        Out(E, Slot, Format('/climb_delrun %d yes deletes it, its replay and its demo.', [Id]), CLR_WARN);
    end
    else if E.ClimbDeleteRun(Id, ClimbAdminName(E, Slot), Msg) then
      Out(E, Slot, Msg, CLR_GOOD)
    else
      Out(E, Slot, Msg, CLR_WARN);
  end
  else
  begin
    Reason := '';
    for k := 2 to High(W) do
      Reason := Trim(Reason + ' ' + W[k]);
    if E.ClimbDecide(Id, Cmd = 'climb_approve', ClimbAdminName(E, Slot), Clip(Reason, 120), Msg) then
      Out(E, Slot, Msg, CLR_GOOD)
    else
      Out(E, Slot, Msg, CLR_WARN);
  end;
end;

{ !mapday [vote], !mapweek [vote]: the map of the day (the week) with the best PURE times of today (this week), or a
  vote for it }
procedure CmdClimbDayMap(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; Week: Boolean);
const
  OF_WHAT: array[Boolean] of AnsiString = ('day', 'week');
var
  Map, Line: AnsiString;
  Board: TIntArray;
  Items: TStringArray;
  k, M: LongInt;
  R: PClimbRunRec;
  Pending: Boolean;
begin
  Map := E.ClimbDayMap(Week);
  if Map = '' then
  begin
    Out(E, Slot, Format('There is no map of the %s yet: no map of the list has a PURE time.', [OF_WHAT[Week]]), CLR_WARN);
    Exit;
  end;
  if SameText(Rest, 'vote') then
  begin
    if (Slot < 1) or (Slot > MAX_PLAYERS) then
      Out(E, Slot, 'The map vote is for players on the server.', CLR_WARN)
    else if SameText(Map, E.Match.MapName) then
      Out(E, Slot, Map + ' is the map being played.', CLR_HINT)
    else if not MvOn(E, MVC_MAP) then
      Out(E, Slot, 'The map vote of !map is off on this server.', CLR_WARN)
    else
      E.MapVoteRequest(Slot, Map);
    Exit;
  end;
  M := E.DB.FindMap(Map, False);
  Line := Format('Map of the %s: %s', [OF_WHAT[Week], Map]);
  if (M >= 0) and (E.DB.Maps[M].ClimbTier > 0) then
    Line := Line + ' (' + ClimbTierName(E.DB.Maps[M].ClimbTier) + ')';
  if SameText(Map, E.Match.MapName) then
    Line := Line + ' - being played now'
  else if MvOn(E, MVC_MAP) then
    Line := Line + Format(' - !map%s vote', [OF_WHAT[Week]]);
  Out(E, Slot, Line, CLR_HEADER);
  Board := E.ClimbDayBoard(Map, 5, Week);
  if Length(Board) = 0 then
  begin
    if Week then
      Out(E, Slot, 'Nobody has finished it in PURE this week yet.', CLR_HINT)
    else
      Out(E, Slot, 'Nobody has finished it in PURE today yet.', CLR_HINT);
    Exit;
  end;
  Items := nil;
  Pending := False;
  SetLength(Items, Length(Board));
  for k := 0 to High(Board) do
  begin
    R := E.DB.Climb.Run(Board[k]);
    { a run that waits for a check counts, as in the rankings, but is marked: it may still be rejected }
    Items[k] := Format('%d. %s %s%s', [k + 1, Clip(E.ClimbAccountName(R^.AccountId), 16), FormatClimbTicks(R^.Ticks),
      ClimbRunMark(R^)]);
    Pending := Pending or (R^.Status = CLIMB_PENDING);
  end;
  if Week then
    WrapList(E, Slot, 'This week (PURE): ', Items, CLR_GOOD)
  else
    WrapList(E, Slot, 'Today (PURE): ', Items, CLR_GOOD);
  ClimbMarksLegend(E, Slot, Pending, False);
end;

{ True when Cmd is a climb command (and was answered) }
function ClimbCommand(E: TZSEngine; Slot: LongInt; const Cmd: AnsiString; const W: TStringArray; const Rest: AnsiString;
  Admin: Boolean): Boolean;
const
  TOPMAPSBY_USAGE = 'Usage: !topmapsby caps|time|pure|save|coop [asc|desc] [page], e.g. !topmapsby capsdesc';
var
  k, Mode, Page: LongInt;
  Asc: Boolean;
  Metric, Stake: AnsiString;
begin
  Result := True;
  if not E.ClimbOn and ((Pos(' ' + Cmd + ' ', CLIMB_COMMANDS) > 0) or (Copy(Cmd, 1, 6) = 'climb_') or
     (Copy(Cmd, 1, 5) = 'tele_')) then
  begin
    Out(E, Slot, 'This command needs Climb. Use !zitro for the commands on this server.', CLR_HINT);
    Exit;
  end;
  if E.ClimbOn and ((Cmd='topmaps') or (Cmd='topmapsp') or (Cmd='topmapsi')) then begin
    if not HeavyAllowed(E,Slot,Admin) then Exit;
    { a whole number is a page, 0 and below the first; !topmapsi <n> and !topmaps <map> mark their row }
    if (Cmd='topmaps') and (Rest<>'') and not IsWholeNumber(Rest) then begin
      k := FindMapText(E,Rest);
      if k < 0 then Out(E,Slot,'Map not found: '+Clip(Rest,LINE_W-15),CLR_BAD)
      else ClimbTopMaps(E,Slot,'capsdesc',1,k);
    end else if Cmd='topmapsi' then ClimbTopMaps(E,Slot,'capsdesc',0,-1,PageNumber(Rest))
    else ClimbTopMaps(E,Slot,'capsdesc',PageNumber(Rest));
  end else if E.ClimbOn and (Cmd='topmapsby') then begin
    { "pure desc" is "puredesc", as the help says; one usage; a page below 1 is the first }
    Metric := '';
    if Length(W) > 1 then Metric := LowerCase(W[1]);
    k := 2;
    if (Length(W) > 2) and ((LowerCase(W[2]) = 'asc') or (LowerCase(W[2]) = 'desc')) then begin
      Metric := Metric + LowerCase(W[2]);
      k := 3;
    end;
    if (Metric='') or (Metric='help') then begin
      Out(E,Slot,'!topmapsby capsasc | capsdesc | timeasc | timedesc [page]',CLR_HINT);
      Out(E,Slot,'caps = finishes, time = approved PURE WR. Also: pure, save, coop with asc or desc.',CLR_HINT);
    end else if not ClimbMapSort(Metric,Mode,Asc) then begin
      if E.Cfg.ClimbCountCombat then Exit(False);
      Out(E, Slot, TOPMAPSBY_USAGE, CLR_WARN);
    end else if (Length(W) > k + 1) or ((Length(W) > k) and not IsWholeNumber(W[k])) then
      Out(E, Slot, TOPMAPSBY_USAGE, CLR_WARN)
    else if HeavyAllowed(E,Slot,Admin) then begin
      Page := 1;
      if Length(W) > k then Page := PageNumber(W[k]);
      ClimbTopMaps(E,Slot,Metric,Page);
    end;
  end else if (Cmd = 'top') and E.ClimbOn and E.Cfg.ClimbTopCommand then
    CmdClimbTop(E, Slot, W)
  { !topruns walks every saved run of a map; !topme on a climb server with TopCommand = map is the
    player's times on the map (the ranking around him stays !rank); !mytimes is that everywhere }
  else if E.ClimbOn and (Cmd = 'topruns') then
  begin
    if HeavyAllowed(E, Slot, Admin) then
      CmdClimbRuns(E, Slot, W);
  end
  { !mytimes recent - the typical time (a player named recent: !mytimes #id) }
  else if E.ClimbOn and (Cmd = 'mytimes') and (Length(W) > 1) and SameText(W[1], 'recent') then
    CmdClimbRecent(E, Slot, W)
  else if E.ClimbOn and ((Cmd = 'topmeall') or (Cmd = 'mytimes') or ((Cmd = 'topme') and E.Cfg.ClimbTopCommand)) then
  begin
    if HeavyAllowed(E, Slot, Admin) then CmdClimbMe(E, Slot, W);
  end
  else if Cmd = 'wr' then
    CmdClimbWr(E, Slot, Rest)
  else if (Cmd = 'mapday') or (Cmd = 'daymap') then
    CmdClimbDayMap(E, Slot, Rest, False)
  else if (Cmd = 'mapweek') or (Cmd = 'weekmap') then
    CmdClimbDayMap(E, Slot, Rest, True)
  else if Cmd = 'pb' then
    CmdClimbPb(E, Slot, W)
  else if Cmd = 'mapinfo' then
  begin
    if (Length(W) > 1) and SameText(W[1], 'attempts') then
      CmdClimbMapAttempts(E, Slot, Trim(Copy(Trim(Rest), 9, MaxInt)))
    else
      CmdClimbMapInfo(E, Slot, Rest);
  end
  else if Cmd = 'routeinfo' then
    CmdRouteInfo(E, Slot)
  else if Cmd = 'coopme' then
    CmdCoopMe(E, Slot, W)
  else if (Cmd = 'climb') or (Cmd = 'cstats') then
    CmdClimbProfile(E, Slot, TargetIndex(E, Slot, Rest), Admin)
  else if (Cmd = 'climbtop') or (Cmd = 'ctop') then
  begin
    if HeavyAllowed(E, Slot, Admin) then
      CmdClimbRanking(E, Slot, W);
  end
  else if (Cmd = 'cmaps') or (Cmd = 'unbeaten') or (Cmd = 'recent') then
  begin
    if (Rest <> '') and not IsWholeNumber(Rest) then
      Out(E, Slot, Format('Usage: !%s [page]', [Cmd]), CLR_WARN)
    else if HeavyAllowed(E, Slot, Admin) then
      if Cmd = 'recent' then
        ClimbRecentList(E, Slot, PageNumber(Rest))
      else
        ClimbMapsList(E, Slot, Cmd = 'unbeaten', PageNumber(Rest));
  end
  { !times: the times of a map whatever TopCommand says }
  else if Cmd = 'times' then
    CmdClimbTop(E, Slot, W)
  else if (Cmd = 'race') or (Cmd = 'trail') then
    CmdClimbRace(E, Slot, Cmd, W)
  else if (Cmd = 'replay') or (Cmd = 'ghost') or (Cmd = 'watch') then
  begin
    if not E.ClimbOn then
      Out(E, Slot, 'This is no climb server.', CLR_WARN)
    else if Cmd = 'watch' then
      E.ClimbReplayControl(Slot, Cmd)
    else if Cmd = 'replay' then
      CmdClimbReplay(E, Slot, W)
    else
      CmdClimbRaceGhost(E, Slot, W);
  end
  else if Cmd = 'coop' then
    CmdClimbCoop(E, Slot, W)
  else if Cmd = 'climb_ghost' then
  begin
    if not Admin then
      Out(E, Slot, 'This command is for admins.', CLR_BAD)
    else
      CmdClimbGhost(E, Slot, W);
  end
  else if Cmd = 'climb_hud' then
  begin
    if not Admin then
      Out(E, Slot, 'This command is for admins.', CLR_BAD)
    else
      CmdClimbHud(E, Slot, W);
  end
  else if (Cmd = 'r') or (Cmd = 'reset') or (Cmd = 'mode') or (Cmd = 's') or (Cmd = 'save') or (Cmd = 'l') or
    (Cmd = 'load') or (Cmd = 'prev') then
  begin
    if Slot <= 0 then
      Out(E, Slot, 'Only a player climbs.', CLR_WARN)
    else if not E.ClimbOn then
      Out(E, Slot, 'This is no climb server.', CLR_WARN)
    else if (Cmd = 'r') or (Cmd = 'reset') then
      E.ClimbReset(Slot)
    else if Cmd = 'mode' then
    begin
      if SameText(Rest, 'save') then
        E.ClimbSetMode(Slot, CLIMB_SAVE)
      else if SameText(Rest, 'pure') then
        E.ClimbSetMode(Slot, CLIMB_PURE)
      else if Rest = '' then
      begin
        { alone: the other mode, unless that costs a run - then only its name switches }
        if E.ClimbModeOf(Slot) = CLIMB_SAVE then
          Mode := CLIMB_PURE
        else
          Mode := CLIMB_SAVE;
        Stake := E.ClimbAtStake(Slot);
        if Stake = '' then
          E.ClimbSetMode(Slot, Mode)
        else
          Out(E, Slot, Format('You climb in %s mode (%s). !mode %s switches and starts over.',
            [ClimbModeTitle(E.ClimbModeOf(Slot)), Stake, LowerCase(ClimbModeTitle(Mode))]), CLR_HINT);
      end
      else
        Out(E, Slot, 'Usage: !mode [pure|save]', CLR_WARN);
    end
    else if (Cmd = 's') or (Cmd = 'save') then
      E.ClimbSave(Slot)
    else if (Cmd = 'l') or (Cmd = 'load') then
      E.ClimbLoad(Slot)
    else
      E.ClimbPrev(Slot);
  end
  else if (Cmd = 'climb_type') or (Cmd = 'climb_tier') or (Cmd = 'climb_ranked') then
  begin
    if Admin then
      CmdClimbSetMap(E, Slot, Cmd, W)
    else
      Out(E, Slot, 'This command is for admins.', CLR_BAD);
  end
  else if Cmd = 'climb_cp' then
  begin
    if not Admin then
      Out(E, Slot, 'This command is for admins.', CLR_BAD)
    else
      CmdClimbCp(E, Slot, W);
  end
  else if (Cmd = 'showtele') or (Cmd = 'tplist') then
    CmdTele(E, Slot, Cmd, Admin)
  else if (Cmd = 'tele_on') or (Cmd = 'tele_off') or (Cmd = 'tele_reload') then
  begin
    if Admin then
      Out(E, Slot, E.TeleAdmin(Slot, Cmd), CLR_HINT)
    else
      Out(E, Slot, 'This command is for admins.', CLR_BAD);
  end
  else if (Cmd = 'climb_pending') or (Cmd = 'climb_run') or (Cmd = 'climb_approve') or (Cmd = 'climb_reject') or
    (Cmd = 'climb_delrun') or (Cmd = 'climb_mintime') then
  begin
    if Admin then
      CmdClimbAdmin(E, Slot, Cmd, W)
    else
      Out(E, Slot, 'This command is for admins.', CLR_BAD);
  end
  else
    Result := False;
end;
