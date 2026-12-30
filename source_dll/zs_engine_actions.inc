{ zs_engine_actions.inc - the events on their way into the engine and the actions on their way to main.pas
  (part of zs_engine) }

function TZSEngine.GetEventsQueued: LongInt;
begin
  Result := FEvents.Pending;
end;

procedure TZSEngine.PushEvent(const E: TZSEvent);
var
  Event: TZSEvent;
  Waiting: LongInt;
begin
  if InterlockedCompareExchange(FInputClosed, 0, 0) <> 0 then begin
    InterlockedIncrement(FEventsDropped);
    Exit;
  end;
  Waiting := FEvents.Pending;
  if (Waiting >= EVENTS_WEB_LIMIT) and (E.Kind = zeClimb) and
     ((E.I[0] = CL_WEB_FRAMES) or (E.I[0] = CL_WEB_OBJECTS)) then
    Exit;
  if (Waiting >= EVENTS_SOFT_LIMIT) and
     ((E.Kind in [zeSample, zeTick, zeShot, zeBullet, zeRay, zeAmmo, zeLife, zeHeal, zeDamage, zeGrenade,
       zeKnifeThrow, zeWeapon, zeKit]) or
      ((Waiting >= EVENTS_HARD_LIMIT) and not (E.Kind in [zeJoin, zeLeave, zeTeam, zeSteamAuth, zeTeamRequest,
       zeMoveResult, zeMapBefore, zeMapAfter, zeCommand, zeAdmin, zeReloadConfig, zeBridge]))) then
  begin
    InterlockedIncrement(FEventsDropped);
    InterlockedIncrement(FEventsShed);
    Exit;
  end;
  Event := E;
  if (E.Kind in [zeJoin, zeLeave]) and (E.Slot >= 1) and (E.Slot <= MAX_PLAYERS) then
    Event.Serial := LongWord(InterlockedIncrement(FInputSession[E.Slot]));
  FEvents.Push(Event);
end;

{ False when the action was dropped: text above its limits (ACTION_LIMIT, SLOT_TEXT_LIMIT) }
function TZSEngine.EmitAction(const A: TZSAction): Boolean;
var
  n, i, Own: LongInt;
begin
  CrashTrail('emit', A.Kind, A.Slot);
  Result := False;
  { the player a console line or a big text is for, 0 = none }
  Own := 0;
  if (A.Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT]) and (A.Slot >= 1) and (A.Slot <= MAX_PLAYERS) then
    Own := A.Slot;
  EnterCriticalSection(FActionLock);
  try
    if A.Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT, ACT_BROADCAST, ACT_WRITELN] then
    begin
      if FPendingActions >= ACTION_LIMIT then
        Exit;
      if (Own > 0) and (FSlotText[Own] >= SLOT_TEXT_LIMIT) then
        Exit;
    end;
    if FActionCount >= Length(FActions) then
    begin
      { move what is still waiting to the front; the places the paced output already took
        (Kind 0) go }
      n := 0;
      FillChar(FStreamHead, SizeOf(FStreamHead), 0);
      FillChar(FStreamTail, SizeOf(FStreamTail), 0);
      for i := 0 to FActionCount - 1 do
        if FActions[i].Kind <> ACT_NONE then
        begin
          if i <> n then
            FActions[n] := FActions[i];
          LinkAction(n);
          Inc(n);
        end;
      for i := n to FActionCount - 1 do
      begin
        FActions[i].Kind := ACT_NONE;
        FActions[i].Text := '';
      end;
      FActionCount := n;
      if FActionCount >= Length(FActions) - Length(FActions) div 4 then
        SetLength(FActions, Length(FActions) * 2 + 256);
    end;
    FActions[FActionCount] := A;
    FActions[FActionCount].SlotSession := -1;
    if (A.Slot >= 1) and (A.Slot <= MAX_PLAYERS) and (A.Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT,
      ACT_KICK, ACT_BAN, ACT_MOVE, ACT_SETTEAM, ACT_CLIMB_RESPAWN, ACT_CLIMB_SPAWNPOS]) then
      FActions[FActionCount].SlotSession := FEngineSession[A.Slot];
    LinkAction(FActionCount);
    Inc(FActionCount);
    Inc(FPendingActions);
    if Own > 0 then
      Inc(FSlotText[Own]);
    Result := True;
  finally
    LeaveCriticalSection(FActionLock);
  end;
end;

{ which queue an action waits in: every player has one, so the output of one player keeps its
  order; lines to everybody and to the console share one, ray casts have one, and the settings
  of the score guard are never held back }
procedure TZSEngine.LinkAction(Index: LongInt);
var
  Stream, Tail: LongInt;
begin
  Stream := PaceStream(FActions[Index]);
  Tail := FStreamTail[Stream];
  if Tail = 0 then FStreamHead[Stream] := Index + 1
  else FActions[Tail - 1].NextInStream := Index + 1;
  FActions[Index].NextInStream := 0;
  FStreamTail[Stream] := Index + 1;
end;

function TZSEngine.PaceStream(const A: TZSAction): LongInt;
begin
  case A.Kind of
    ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT, ACT_KICK, ACT_BAN, ACT_SETTEAM, ACT_MOVE:
      if (A.Slot >= 1) and (A.Slot <= MAX_PLAYERS) then
        Result := A.Slot
      else
        Result := 0;
    ACT_BROADCAST, ACT_WRITELN:
      Result := PACE_SERVER_TEXT;
    ACT_RAYCAST:
      Result := PACE_RAY_STREAM;
  else
    Result := PACE_STREAMS;
  end;
end;

{ may this action still go out in this tick; if so, it is counted }
function TZSEngine.PaceAllows(const A: TZSAction; Stream: LongInt): Boolean;
begin
  Result := False;
  case A.Kind of
    ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT:
      begin
        if (FPaceLines >= PACE_LINES) or (FPaceSlotLines[Stream] >= PACE_PLAYER_LINES) then
          Exit;
        Inc(FPaceLines);
        Inc(FPaceSlotLines[Stream]);
      end;
    { a kick rewrites the ban lists and runs every script's OnLeave: counted like a move }
    ACT_MOVE, ACT_SETTEAM, ACT_KICK, ACT_BAN:
      begin
        if FPaceMoves >= PACE_MOVES then
          Exit;
        Inc(FPaceMoves);
      end;
    ACT_BROADCAST:
      begin
        if FPaceBroadcasts >= PACE_BROADCASTS then
          Exit;
        Inc(FPaceBroadcasts);
      end;
    ACT_WRITELN:
      begin
        if FPaceWrites >= PACE_WRITES then
          Exit;
        Inc(FPaceWrites);
      end;
    ACT_RAYCAST:
      begin
        if FPaceRays >= PACE_RAYS then
          Exit;
        Inc(FPaceRays);
      end;
  end;
  Result := True;
end;

function TZSEngine.BridgeReport: AnsiString;
var
  G: AnsiString;
begin
  Result := BridgeStatus;
  if not Cfg.BridgeGeometry then
    G := 'map walls: off ([Bridges] MapGeometry = 0)'
  else if (FGeo <> nil) and FGeo.Loaded then
    G := Format('map walls: %s, %d polygons, %d colliders; Cover rays %d', [FGeo.Name, FGeo.Polys, FGeo.Colliders,
      FGeoRays])
  else
    G := Format('map walls: not read (%d) - the script casts the rays', [FGeoResult]);
  if Result <> '' then
    Result := Result + #10;
  Result := Result + G;
  if FZoneSame + FZoneDiff > 0 then
    Result := Result + #10 + Format('zones where the damage tells it too: %d the same, %d different', [FZoneSame,
      FZoneDiff]);
end;

function TZSEngine.TryOutputPoll: Boolean;
begin
  Result := TryEnterCriticalSection(FActionLock) <> 0;
  if not Result then Inc(FDeferredOutputPolls); { only the game thread writes this counter }
end;

{ The script opens every tick with this (ZS_Action_Begin); from then on PopAction keeps to the
  limits of a tick. Returns how many actions wait, so an empty tick costs one call - and 0 for a
  tick that comes right after the last one (Soldat catching up after a stall). A script that
  never calls it gets every action in order, without limits. }
function TZSEngine.BeginActions: LongInt;
var
  T: Int64;
begin
  Result := 0;
  { If the producer is growing or compacting the queue, leave the entire
    batch for a later tick. Only a successful poll resets the pace limits. }
  if not TryOutputPoll then Exit;
  try
    T := MicroNow;
    if FPaceOn and (T - FPaceLastUs < PACE_TICK_US) then
      Exit;
    FPaceLastUs := T;
    FPaceOn := True;
    FPaceStaleLeft := PACE_STALE_LIMIT;
    FPaceLines := 0;
    FPaceMoves := 0;
    FPaceBroadcasts := 0;
    FPaceWrites := 0;
    FPaceRays := 0;
    FillChar(FPaceSlotLines, SizeOf(FPaceSlotLines), 0);
    FillChar(FPaceHeld, SizeOf(FPaceHeld), 0);
    Result := FPendingActions;
  finally
    LeaveCriticalSection(FActionLock);
  end;
end;

function TZSEngine.PopAction(out A: TZSAction): Boolean;
var
  I, S, Stream, Head: LongInt;
  Stale: Boolean;
begin
  Result := False;
  if FPaceOn then begin
    if not TryOutputPoll then Exit;
  end else
    EnterCriticalSection(FActionLock);
  try
    while FPendingActions > 0 do begin
      { Pick the oldest eligible head. A thousand held lines for one player
        cost one comparison and cannot hide another player's move. }
      Head := 0;
      Stream := 0;
      for S := 0 to PACE_STREAMS do
        if (FStreamHead[S] <> 0) and (not FPaceOn or not FPaceHeld[S]) and
          ((Head = 0) or (FStreamHead[S] < Head)) then begin
          Head := FStreamHead[S];
          Stream := S;
        end;
      if Head = 0 then Exit;
      I := Head - 1;
      S := FActions[I].Slot;
      Stale := (FActions[I].SlotSession <> -1) and
        (FActions[I].SlotSession <> InterlockedCompareExchange(FInputSession[S], 0, 0));
      if FPaceOn then begin
        if Stale then begin
          if FPaceStaleLeft = 0 then begin
            FPaceHeld[Stream] := True;
            Continue;
          end;
          Dec(FPaceStaleLeft);
        end else if not PaceAllows(FActions[I], Stream) then begin
          FPaceHeld[Stream] := True;
          Continue;
        end;
      end;
      FStreamHead[Stream] := FActions[I].NextInStream;
      if FStreamHead[Stream] = 0 then FStreamTail[Stream] := 0;
      if (FActions[I].Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT]) and
        (S >= 1) and (S <= MAX_PLAYERS) and (FSlotText[S] > 0) then Dec(FSlotText[S]);
      if not Stale then A := FActions[I];
      FActions[I].Kind := ACT_NONE;
      FActions[I].Text := '';
      Dec(FPendingActions);
      if FPendingActions = 0 then FActionCount := 0;
      if not Stale then Exit(True);
    end;
  finally
    LeaveCriticalSection(FActionLock);
  end;
end;
