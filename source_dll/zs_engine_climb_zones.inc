{ ---------------- the checkpoints (/climb_cp) ---------------- }

{ the checkpoints of the map that runs, from its record; the game thread gets them too }
procedure TZSEngine.ClimbLoadZones;
var
  Parts, Nums: TStringArray;
  k, M: LongInt;
  NewRoute: LongWord;

  function Transition(OldRoute: LongWord): LongWord;
  begin
    Result := Crc32Str('edit/' + IntToHex(OldRoute, 8) + '/' + IntToHex(NewRoute, 8));
  end;

begin
  FClimbZoneN := 0;
  NewRoute := 0;
  FCheckpointZones := '';
  M := Match.MapIndex;
  if ClimbOn and (M >= 0) and (M < DB.MapCount) and (DB.Maps[M].ClimbZones <> '') then
  begin
    FCheckpointZones := DB.Maps[M].ClimbZones;
    NewRoute := Crc32Str(FCheckpointZones);
    Parts := FCheckpointZones.Split([';']);
    for k := 0 to High(Parts) do
    begin
      Nums := Parts[k].Split([',']);
      if (Length(Nums) <> 3) or (FClimbZoneN >= CLIMB_CP_MAX) then
        Continue;
      FClimbZoneX[FClimbZoneN] := StrToIntDef(Nums[0], 0);
      FClimbZoneY[FClimbZoneN] := StrToIntDef(Nums[1], 0);
      FClimbZoneR[FClimbZoneN] := Max(8, StrToIntDef(Nums[2], 48));
      Inc(FClimbZoneN);
    end;
  end;
  if NewRoute <> FCheckpointRoute then
  begin
    for k := 1 to MAX_PLAYERS do
      if FClimb[k].Running then FClimb[k].CheckpointRoute := Transition(FClimb[k].CheckpointRoute);
    for k := TEAM_ALPHA to TEAM_DELTA do
      if FCoop[k].Active then FCoop[k].Route := Transition(FCoop[k].Route);
    FCheckpointRoute := NewRoute;
  end;
  ClimbLiveSetZones(FClimbZoneX, FClimbZoneY, FClimbZoneR, FClimbZoneN);
end;

function TZSEngine.ClimbZoneCount: LongInt;
begin
  Result := FClimbZoneN;
end;

function TZSEngine.ClimbZoneText(k: LongInt): AnsiString;
begin
  if (k >= 0) and (k < FClimbZoneN) then
    Result := Format('%d: x %d, y %d, radius %d', [k + 1, FClimbZoneX[k], FClimbZoneY[k], FClimbZoneR[k]])
  else
    Result := '';
end;

{ /climb_cp add [radius] (where the admin stands), del <n>, clear: the checkpoints of the map that runs. What del and
  clear take away is in audit.log: "x,y,radius" each }
function TZSEngine.ClimbZoneEdit(Slot: LongInt; const What: AnsiString; Arg: LongInt; out Msg: AnsiString): Boolean;
var
  M, k: LongInt;
  Text: AnsiString;
begin
  Result := False;
  M := Match.MapIndex;
  if (M < 0) or (M >= DB.MapCount) then
  begin
    Msg := 'No map runs.';
    Exit;
  end;
  if What = 'add' then
  begin
    if not SlotValid(Slot) or not Live[Slot].Alive then
    begin
      Msg := 'Stand where the checkpoint goes (alive, in the game) and type it again.';
      Exit;
    end;
    if FClimbZoneN >= CLIMB_CP_MAX then
    begin
      Msg := Format('A map has %d checkpoints at most.', [CLIMB_CP_MAX]);
      Exit;
    end;
    if Arg <= 0 then
      Arg := Cfg.ClimbCpRadius;
    FClimbZoneX[FClimbZoneN] := Round(Live[Slot].X);
    FClimbZoneY[FClimbZoneN] := Round(Live[Slot].Y);
    FClimbZoneR[FClimbZoneN] := EnsureRange(Arg, 8, 2000);
    Inc(FClimbZoneN);
    Msg := Format('Checkpoint %d of %s - %s', [FClimbZoneN, DB.Maps[M].MapName, ClimbZoneText(FClimbZoneN - 1)]);
  end
  else if What = 'del' then
  begin
    if (Arg < 1) or (Arg > FClimbZoneN) then
    begin
      Msg := Format('The map has checkpoints 1-%d.', [FClimbZoneN]);
      Exit;
    end;
    Audit(Format('climb: the checkpoints of %s were %s', [DB.Maps[M].MapName, DB.Maps[M].ClimbZones]));
    for k := Arg - 1 to FClimbZoneN - 2 do
    begin
      FClimbZoneX[k] := FClimbZoneX[k + 1];
      FClimbZoneY[k] := FClimbZoneY[k + 1];
      FClimbZoneR[k] := FClimbZoneR[k + 1];
    end;
    Dec(FClimbZoneN);
    Msg := Format('Checkpoint %d of %s is gone.', [Arg, DB.Maps[M].MapName]);
  end
  else
  begin
    if FClimbZoneN > 0 then
      Audit(Format('climb: the checkpoints of %s were %s', [DB.Maps[M].MapName, DB.Maps[M].ClimbZones]));
    FClimbZoneN := 0;
    Msg := Format('%s has no checkpoints now.', [DB.Maps[M].MapName]);
  end;
  Text := '';
  for k := 0 to FClimbZoneN - 1 do
  begin
    if Text <> '' then
      Text := Text + ';';
    Text := Text + Format('%d,%d,%d', [FClimbZoneX[k], FClimbZoneY[k], FClimbZoneR[k]]);
  end;
  DB.Maps[M].ClimbZones := Text;
  DB.TouchMap(M);
  ClimbLoadZones;
  Result := True;
end;

{ CL_ZONE: a checkpoint passed in its order - the split, with the player's best and the record }
procedure TZSEngine.ClimbOnZone(S, Zone, Tick: LongInt);
var
  Idx, k, T, Vs, Tint: LongInt;
  Line, Note, Route: AnsiString;
  R: PClimbTime;
  ComparedRun: PClimbRunRec;
  Board: TIntArray;
  HasVs: Boolean;
begin
  if not FClimb[S].Running or (Zone <> FClimb[S].NextCp) or (Zone >= FClimbZoneN) or (Zone >= CLIMB_CP_MAX) then
    Exit;
  T := Max(0, Tick - FClimb[S].StartTick);
  FClimb[S].Splits[Zone] := T;
  Inc(FClimb[S].NextCp);
  Line := Format('Checkpoint %d/%d: %s', [Zone + 1, FClimbZoneN, FormatClimbTicks(T)]);
  Note := Format('CP %d/%d', [Zone + 1, FClimbZoneN]);
  Route := ClimbSplitRoute(FClimb[S].CheckpointRoute);
  { the note and the colour of the clock compare with the best of the player, else with the record }
  HasVs := False;
  Vs := 0;
  Idx := Identity.ProfileIndex(S);
  if DB.Valid(Idx) then
  begin
    k := DB.Climb.Find(DB.Profiles[Idx]^.ID, FClimb[S].Mode, Match.MapName);
    R := DB.Climb[k];
    ComparedRun := nil;
    if R <> nil then ComparedRun := DB.Climb.Run(R^.BestRun);
    if (ComparedRun <> nil) and (Route <> 'mixed') and (ComparedRun^.RouteId = Route) and (Zone < Length(ComparedRun^.Splits)) then
    begin
      Line := Line + ' | PB ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      Note := Note + '  PB ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      HasVs := True;
      Vs := T - ComparedRun^.Splits[Zone];
    end;
  end;
  Board := ClimbCurrentBoard(FClimb[S].Mode);
  if Length(Board) > 0 then
  begin
    R := DB.Climb[Board[0]];
    ComparedRun := DB.Climb.Run(R^.BestRun);
    if (ComparedRun <> nil) and (Route <> 'mixed') and (ComparedRun^.RouteId = Route) and (Zone < Length(ComparedRun^.Splits)) then
    begin
      Line := Line + ' | WR ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      Note := Note + '  WR ' + FormatClimbDelta(T - ComparedRun^.Splits[Zone]);
      if not HasVs then
      begin
        HasVs := True;
        Vs := T - ComparedRun^.Splits[Zone];
      end;
    end;
  end;
  Say(S, Line, CLR_HINT);
  Tint := 0;
  if HasVs and (Vs <= 0) then
    Tint := Cfg.ClimbTintAhead
  else if HasVs then
    Tint := Cfg.ClimbTintBehind;
  if Tint <> 0 then
    ClimbNote(S, Note, Tint, True)
  else
    ClimbNote(S, Note + '  ' + FormatClimbTicks(T), CLR_HINT, True);
  if Cfg.ClimbHudSplit then
    ShowSetTimerTint(S, Tint);
end;
