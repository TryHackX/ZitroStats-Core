{ ---------------- the website: MySQL tables, decisions, geometry, demos ---------------- }

function DecodeClimbPolicy(const Value: AnsiString; out Mode: AnsiString; out Ticks: LongInt): Boolean;
var
  I, Delimiter: LongInt;
begin
  Result := False;
  Delimiter := Pos(':', Value);
  if (Delimiter < 2) or (Delimiter >= Length(Value)) then Exit;
  Mode := Copy(Value, 1, Delimiter - 1);
  if (Mode <> 'legacy') and (Mode <> 'manual') and (Mode <> 'top1') and (Mode <> 'top3') then Exit;
  for I := Delimiter + 1 to Length(Value) do
    if not (Value[I] in ['0'..'9']) then Exit;
  Result := TryStrToInt(Copy(Value, Delimiter + 1, MaxInt), Ticks) and
    (Ticks >= 0) and (Ticks <= 86400 * TICKS_PER_SECOND) and
    ((Ticks = 0) or (Mode = 'top1') or (Mode = 'top3'));
end;

function TZSEngine.ClimbPolicyFile: AnsiString;
begin
  Result := StorePath(DataDir, 'climb-review-' + IntToStr(Cfg.MySQLServerID) + '.cfg');
end;

procedure TZSEngine.LoadClimbPolicy;
var
  Raw, Mode: AnsiString;
  Ticks: LongInt;
begin
  FReviewPolicy := 'legacy';
  FProtectionTicks := 0;
  if not Cfg.ClimbEnabled or not FileExists(ClimbPolicyFile) then Exit;
  if ReadWholeFile(ClimbPolicyFile, Raw, 64) and DecodeClimbPolicy(Trim(Raw), Mode, Ticks) then
  begin
    FReviewPolicy := Mode;
    FProtectionTicks := Ticks;
  end
  else
  begin
    FReviewPolicy := 'manual';
    WriteServer('[ZitroStats] Cannot read Climb review policy. All new runs require review until the policy is saved again.');
  end;
end;

function TZSEngine.ClimbTakeDirty(All: Boolean): TStringArray;
var
  k, n: LongInt;
  Names: TStringList;
begin
  Result := nil;
  Names := TStringList.Create;
  try
    Names.Sorted := True;
    Names.Duplicates := dupIgnore;
    if All then
    begin
      { a map marked or rated but never played as well - the pass deletes the rows it did not write }
      for k := 0 to DB.MapCount - 1 do
        if ClimbMapListed(k) then
          Names.Add(LowerCase(DB.Maps[k].MapName));
    end
    else
    begin
      Names.AddStrings(FClimbDirty);
      { the counters of the map that runs change every second }
      if ClimbOn and (Match.MapName <> '') then
        Names.Add(LowerCase(Match.MapName));
    end;
    FClimbDirty.Clear;
    SetLength(Result, Names.Count);
    n := 0;
    for k := 0 to Names.Count - 1 do
    begin
      Result[n] := Names[k];
      Inc(n);
    end;
  finally
    Names.Free;
  end;
end;

function TZSEngine.ClimbTakeGoneRuns: TIntArray;
begin
  Result := FClimbGoneRuns;
  FClimbGoneRuns := nil;
end;

procedure TZSEngine.ClimbMapChanged(M: LongInt);
begin
  if (M < 0) or (M >= DB.MapCount) then
    Exit;
  DB.TouchMap(M);
  if FClimbDirty <> nil then
    FClimbDirty.Add(LowerCase(DB.Maps[M].MapName));
end;

{ the map of a decision of the website: one of the statistics, or one nobody played yet that stands on the maps list or
  in the maps folder (it gets its place in the statistics here); -1 = the server does not know it }
function TZSEngine.ClimbDecisionMap(const Name: AnsiString): LongInt;
var
  k: LongInt;
  Known: AnsiString;
begin
  Result := DB.FindMap(Name, False);
  if Result >= 0 then
    Exit;
  Known := '';
  k := FindInList(MV.List, MV.ListOrder, Name);
  if k >= 0 then
    Known := MV.List[k]
  else if MV.FilesKnown then
  begin
    k := FindCatalog(MV.Files.Maps, Name);
    if k >= 0 then
      Known := MV.Files.Maps[k].Name;
  end;
  if Known = '' then
    Exit;
  Result := DB.FindMap(Known, True);
  { its first game is still to come (BeginMatch) }
  if Result >= 0 then
    DB.Maps[Result].FirstPlayedTime := 0;
end;

{ a decision of the website about a map, or of /climb_tier, /climb_type, /climb_ranked and /climb_mintime:
  the difficulty 0-6, the kind normal|nade|coop|broken, 1|0 the map gives points, the seconds under
  which a run waits for a check }
function TZSEngine.ClimbWebMapDecision(const A, MapName, Value: AnsiString; out Msg: AnsiString): Boolean;
var
  M, V, Old: LongInt;
  Sec: Double;
  Low: AnsiString;
  FS: TFormatSettings;
begin
  Result := False;
  M := ClimbDecisionMap(Trim(MapName));
  if M < 0 then
  begin
    Msg := 'no map "' + Copy(MapName, 1, 64) + '" in the statistics, on the maps list or in the maps folder';
    Exit;
  end;
  Low := LowerCase(Trim(Value));
  if A = 'tier' then
  begin
    V := StrToIntDef(Low, -1);
    if (V < 0) or (V > 6) then
    begin
      Msg := 'the difficulty is 0 (not rated) to 6';
      Exit;
    end;
    DB.Maps[M].ClimbTier := V;
    ClimbRescoreMap(DB.Maps[M].MapName);
    Msg := Format('%s: difficulty %d', [DB.Maps[M].MapName, V]);
  end
  else if A = 'kind' then
  begin
    if Low = 'normal' then
      V := CLIMB_TYPE_NORMAL
    else if Low = 'nade' then
      V := CLIMB_TYPE_NADE
    else if Low = 'coop' then
      V := CLIMB_TYPE_COOP
    else if Low = 'broken' then
      V := CLIMB_TYPE_BROKEN
    else
    begin
      Msg := 'the kind is normal, nade, coop or broken';
      Exit;
    end;
    Old := DB.Maps[M].ClimbType;
    DB.Maps[M].ClimbType := V;
    { a broken map gives no points: every account counted again, once after the decisions of the pass }
    if (Old = CLIMB_TYPE_BROKEN) <> (V = CLIMB_TYPE_BROKEN) then
      ClimbRankedLater;
    Msg := Format('%s is a %s map now', [DB.Maps[M].MapName, Low]);
  end
  else if A = 'ranked' then
  begin
    if (Low = '1') or (Low = 'on') then
      V := 1
    else if (Low = '0') or (Low = 'off') then
      V := 0
    else
    begin
      Msg := 'ranked is 1 (the map gives points) or 0';
      Exit;
    end;
    if DB.Maps[M].ClimbRanked <> V then
    begin
      DB.Maps[M].ClimbRanked := V;
      ClimbRankedLater;
    end;
    if V = 1 then
      Msg := Format('%s gives points with RankedMaps = marked', [DB.Maps[M].MapName])
    else
      Msg := Format('%s gives no points with RankedMaps = marked', [DB.Maps[M].MapName]);
  end
  else
  begin
    FS := DefaultFormatSettings;
    FS.DecimalSeparator := '.';
    if not TryStrToFloat(StringReplace(Low, ',', '.', []), Sec, FS) or
       IsNan(Sec) or IsInfinite(Sec) or (Sec < 0) or (Sec > 86400) then
    begin
      Msg := 'the minimum time is 0 to 86400 seconds';
      Exit;
    end;
    DB.Maps[M].ClimbMinTicks := Round(Sec * TICKS_PER_SECOND);
    Msg := Format('%s: a run under %s waits for a check', [DB.Maps[M].MapName, FormatClimbTicks(DB.Maps[M].ClimbMinTicks)]);
  end;
  ClimbMapChanged(M);
  Result := True;
end;

{ the website's "mark many maps" (Admin panel - Maps): rotation = every map of the maps list that is
  not broken, tiered = every map with a difficulty from an admin (1-6), clear = no map marked. Marking adds,
  only clear takes marks away. }
function TZSEngine.ClimbWebRankedBulk(const Value: AnsiString; out Msg: AnsiString): Boolean;
var
  Low: AnsiString;
  k, M, n: LongInt;

  procedure Mark(Index: LongInt; V: LongInt);
  begin
    if (Index < 0) or (DB.Maps[Index].ClimbRanked = V) then
      Exit;
    DB.Maps[Index].ClimbRanked := V;
    DB.TouchMap(Index);
    Inc(n);
  end;

begin
  Result := False;
  Low := LowerCase(Trim(Value));
  n := 0;
  if Low = 'rotation' then
  begin
    if not MV.ListKnown then
    begin
      Msg := 'the maps list is not known yet, try again in a moment';
      Exit;
    end;
    for k := 0 to High(MV.List) do
      if MV.List[k] <> '' then
      begin
        M := ClimbDecisionMap(MV.List[k]);
        if (M >= 0) and (DB.Maps[M].ClimbType <> CLIMB_TYPE_BROKEN) then
          Mark(M, 1);
      end;
    Msg := Format('%d map(s) of the maps list marked as giving points', [n]);
  end
  else if Low = 'tiered' then
  begin
    for M := 0 to DB.MapCount - 1 do
      if (DB.Maps[M].ClimbTier >= 1) and (DB.Maps[M].ClimbTier <= 6) then
        Mark(M, 1);
    Msg := Format('%d map(s) with a difficulty marked as giving points', [n]);
  end
  else if Low = 'clear' then
  begin
    for M := 0 to DB.MapCount - 1 do
      Mark(M, 0);
    Msg := Format('the mark taken from %d map(s)', [n]);
  end
  else
  begin
    Msg := 'rankedbulk is rotation, tiered or clear';
    Exit;
  end;
  if n > 0 then
    ClimbRankedLater;
  Result := True;
end;

{ a row of zs_climb_decisions: approve, reject or delete a run, or set a map, as an admin of the
  website would in the game (journal, audit.log, the admins told); the answer goes into the row }
function TZSEngine.ClimbWebDecision(RunId: LongInt; const Action, Admin, Reason, MapName, Value: AnsiString): AnsiString;
var
  A, By, Msg: AnsiString;
  Ok: Boolean;
  CR: PClimbRunRec;
  Bit: LongInt;
  Raw: AnsiString;
  Info: TZrepInfo;
  Frames: TTapeFrameArray;
  Step: Single;
  ReviewGeo: TGeoMap;
  MapFile, PolicyMode: AnsiString;
  PolicyTicks: LongInt;
  Skip: TTapeSkip;
begin
  A := LowerCase(Trim(Action));
  By := 'web:' + Copy(Trim(Admin), 1, 40);
  { the statistics of maps, players and the server, the seasons and the backups, on every
  server (WebServerAction, zs_engine_webops.inc) }
  Msg := WebServerAction(A, MapName, Value, Reason, By, Ok);
  if Ok then
    Exit(Msg);
  if not Cfg.ClimbEnabled then
    Exit('refused: [Climb] is off');
  { the tele sets of the website, whoever decides the runs }
  Msg := TeleDecision(A, MapName, Value, Ok);
  if Ok then
    Exit(Msg);
  if Cfg.ClimbReviewSource = 0 then
    Exit('refused: [Climb] ReviewSource = game');
  if A = 'policy' then
  begin
    if (RunId <> 0) or (MapName <> '') or not DecodeClimbPolicy(Value, PolicyMode, PolicyTicks) then
      Exit('refused: invalid Climb review policy');
    if not WriteFileAtomic(ClimbPolicyFile, Value + LineEnding) then
      Exit('refused: could not save Climb review policy');
    FReviewPolicy := PolicyMode;
    FProtectionTicks := PolicyTicks;
    Msg := 'Climb review policy ' + PolicyMode + ', protection ' + FormatClimbTicks(PolicyTicks);
    Audit(Msg + ' by ' + By);
    Ok := True;
  end
  else if (A = 'approve') or (A = 'approved') or (A = 'accept') then
    Ok := ClimbDecide(RunId, True, By, Reason, Msg)
  else if (A = 'reject') or (A = 'rejected') then
    Ok := ClimbDecide(RunId, False, By, Reason, Msg)
  else if A = 'recheck' then
    Ok := ClimbReturnToReview(RunId, By, Msg)
  else if (A='spawncheck') or (A='routecheck') or (A='wallcheck') then
  begin
    CR:=DB.Climb.Run(RunId);
    Ok:=(CR<>nil) and ReadWholeFile(ClimbReplayFile(RunId),Raw,ZREP_MAX_BYTES) and
      ZrepDecode(Raw,Info,Frames) and (Info.RunId=RunId) and (Info.Ticks=CR^.Ticks) and
      SameText(Info.MapName,CR^.MapName);
    if Ok then begin
      ReviewGeo := nil;
      Skip := TeleSkip(Frames, CR^);
      try
        if Assigned(FGeo) and SameText(FGeo.Name,CR^.MapName) then ReviewGeo := FGeo
        else begin
          ReviewGeo := TGeoMap.Create;
          MapFile := GeoMapFile(IncludeTrailingPathDelimiter(MapVoteFolder),CR^.MapName);
          if MapFile <> '' then ReviewGeo.Load(MapFile);
        end;
        if ReviewGeo.Loaded and (Length(CR^.RouteId)=25) and (CR^.RouteId[17]='-') and
             not SameText(Copy(CR^.RouteId,1,16),IntToHex(Int64(ReviewGeo.Checksum)+1,16)) then
            Exit('refused: map revision differs from the recorded route');
        if (A='routecheck') or (A='wallcheck') then begin
          if not ReviewGeo.Loaded then Exit('refused: map geometry unavailable');
          Bit := TapeRouteFlags(Frames,ReviewGeo,Skip);
          if Bit and CRF_CLASSIFIED = 0 then Exit('refused: too few usable replay frames');
          if A='wallcheck' then
            CR^.Flags := (CR^.Flags and not (CRF_CLASSIFIED or CRF_EXPLOITED)) or (Bit and (CRF_CLASSIFIED or CRF_EXPLOITED))
          else
            CR^.Flags := (CR^.Flags and not (CRF_CLASSIFIED or CRF_EXPLOITED or CRF_EXTENDED)) or Bit;
          DB.Climb.TouchRun(RunId);
          Msg := Format('run #%d: route checked [%s]',[RunId,ClimbFlagsText(Bit)]);
          Audit('climb: '+Msg+' by '+By);
          Exit('ok: '+Msg);
        end;
        Step := TapeMaxStep(Frames,ReviewGeo,Skip);
      finally
        if ReviewGeo <> FGeo then ReviewGeo.Free;
      end;
      if (Cfg.ClimbMaxStep>0) and (CR^.Flags and CRF_TELEPORT<>0) and
         (Step<=Cfg.ClimbMaxStep) and (CR^.MaxStep>Round(Step*10)+3) then begin
        CR^.MaxStep:=Round(Step*10);
        CR^.Flags:=CR^.Flags and not CRF_TELEPORT;
        DB.Climb.TouchRun(RunId);
      end;
      Msg:=Format('run #%d: spawn correction check complete',[RunId]);
      Audit('climb: '+Msg+' by '+By);
    end else Msg:='matching replay unavailable';
  end
  else if (A='wall_on') or (A='wall_off') or (A='vel_on') or (A='vel_off') or (A='tp_on') or (A='tp_off') then
  begin
    CR := DB.Climb.Run(RunId);
    Ok := CR<>nil;
    if Ok then begin
      case A of
        'tp_on','tp_off': Bit:=CRF_TELEPORT;
        'vel_on','vel_off': Bit:=CRF_EXTENDED;
        else Bit:=CRF_EXPLOITED;
      end;
      if Pos('_on',A)>0 then CR^.Flags:=CR^.Flags or Bit else CR^.Flags:=CR^.Flags and not Bit;
      if Bit=CRF_EXPLOITED then CR^.Flags:=CR^.Flags or CRF_CLASSIFIED;
      DB.Climb.TouchRun(RunId);
      Msg:=Format('run #%d: %s',[RunId,A]);
      Audit('climb: '+Msg+' by '+By);
    end else Msg:='run not found';
  end
  else if A = 'delete' then
    Ok := ClimbDeleteRun(RunId, By, Msg)
  else if (A = 'tier') or (A = 'kind') or (A = 'mintime') or (A = 'ranked') then
    Ok := ClimbWebMapDecision(A, MapName, Value, Msg)
  else if A = 'rankedbulk' then
    Ok := ClimbWebRankedBulk(Value, Msg)
  else
  begin
    Ok := False;
    Msg := 'the action is approve, reject, recheck, delete, tier, kind, ranked, rankedbulk or mintime, not "' +
      Copy(Action, 1, 20) + '"';
  end;
  if Ok then
  begin
    Result := 'ok: ' + Msg;
    NotifyAdmins('[ZitroStats] climb (website, ' + Copy(Trim(Admin), 1, 40) + '): ' + Msg, CLR_WARN);
  end
  else
    Result := 'refused: ' + Msg;
end;

function GeoNum(V: Single): AnsiString;
begin
  { whole pixels without a point, else one decimal }
  if Round(V * 10) mod 10 = 0 then
    Result := IntToStr(Round(V))
  else
    Result := FloatStr(V, 1);
end;

{ the geometry of the loaded map for a website: every polygon (three corners and its kind), every
  collider (its centre and radius) and every spawn point (its place and kind), in map pixels }
function TZSEngine.ClimbGeoJson: AnsiString;
var
  L: TStringList;
  k, j: LongInt;
  P: TGeoPoly;
  X, Y, R: Single;
  Line: AnsiString;
begin
  Result := '';
  if (FGeo = nil) or not FGeo.Loaded then
    Exit;
  L := TStringList.Create;
  try
    L.Add('{"format": 1, "map": ' + JsonStr(FGeo.Name) + ', "polygons": [');
    for k := 1 to FGeo.Polys do
    begin
      P := FGeo.Poly(k);
      Line := '[';
      for j := 1 to 3 do
        Line := Line + GeoNum(P.X[j]) + ',' + GeoNum(P.Y[j]) + ',';
      Line := Line + IntToStr(P.T) + ']';
      if k < FGeo.Polys then
        Line := Line + ',';
      L.Add(Line);
    end;
    L.Add('], "colliders": [');
    for k := 0 to FGeo.Colliders - 1 do
    begin
      FGeo.Collider(k, X, Y, R);
      Line := '[' + GeoNum(X) + ',' + GeoNum(Y) + ',' + GeoNum(R) + ']';
      if k < FGeo.Colliders - 1 then
        Line := Line + ',';
      L.Add(Line);
    end;
    L.Add('], "spawns": [');
    for k := 0 to FGeo.SpawnCount - 1 do
    begin
      Line := '[' + GeoNum(FGeo.SpawnX(k)) + ',' + GeoNum(FGeo.SpawnY(k)) + ',' + IntToStr(FGeo.SpawnStyle(k)) + ']';
      if k < FGeo.SpawnCount - 1 then
        Line := Line + ',';
      L.Add(Line);
    end;
    L.Add(']}');
    L.LineBreak := #10;
    Result := L.Text;
  finally
    L.Free;
  end;
end;

{ a climb map was loaded: its geometry for the MySQL copy, and nickreg/climb/maps/<map>.json once (JsonExport) }
procedure TZSEngine.ClimbGeoExport(const MapName: AnsiString);
var
  Job: TStoreJob;
begin
  FClimbGeoJson := ClimbGeoJson;
  FClimbGeoName := LowerCase(MapName);
  FClimbGeoHash := IntToHex(Crc32Str(FClimbGeoJson), 8);
  FClimbGeoTaken := False;
  if (FClimbGeoJson = '') or not Cfg.ClimbJsonExport or FReadOnly or (IO = nil) or (FClimbGeoFiles.IndexOf(FClimbGeoName) >= 0) then
    Exit;
  FClimbGeoFiles.Add(FClimbGeoName);
  Job := NewJob(sjWriteFile);
  Job.Path := ExtractFilePath(ResolvePath(Cfg.ClimbJsonPath)) + 'climb' + PathDelim + 'maps' + PathDelim + FClimbGeoName + '.json';
  Job.Data := FClimbGeoJson;
  IO.Enqueue(Job);
end;

function TZSEngine.ClimbGeoTake(Again: Boolean; out Name, Hash, Json: AnsiString): Boolean;
begin
  Name := FClimbGeoName;
  Hash := FClimbGeoHash;
  Json := FClimbGeoJson;
  Result := (Json <> '') and (Again or not FClimbGeoTaken);
  if Result then
    FClimbGeoTaken := True;
end;

{ a demo the server named itself (AutoRecord: yyyy-mm-dd_hh-nn-ss_<map>.sdm) }
function IsAutoDemoName(const N: AnsiString): Boolean;
var
  i: LongInt;
begin
  Result := (Length(N) > 24) and (LowerCase(ExtractFileExt(N)) = '.sdm') and (N[5] = '-') and (N[8] = '-') and
    (N[11] = '_') and (N[14] = '-') and (N[17] = '-') and (N[20] = '_');
  for i := 1 to 19 do
    if Result and not (i in [5, 8, 11, 14, 17]) and not (N[i] in ['0'..'9']) then
      Result := False;
end;

{ the time an AutoRecord name says the recording started, 0 when none }
function AutoDemoTime(const N: AnsiString): TDateTime;
var
  Y, Mo, Dd, Hh, Mi, Ss: Word;
  D0, T0: TDateTime;
begin
  Result := 0;
  if not IsAutoDemoName(N) then
    Exit;
  Y := StrToIntDef(Copy(N, 1, 4), 0);
  Mo := StrToIntDef(Copy(N, 6, 2), 0);
  Dd := StrToIntDef(Copy(N, 9, 2), 0);
  Hh := StrToIntDef(Copy(N, 12, 2), 0);
  Mi := StrToIntDef(Copy(N, 15, 2), 0);
  Ss := StrToIntDef(Copy(N, 18, 2), 0);
  if TryEncodeDate(Y, Mo, Dd, D0) and TryEncodeTime(Hh, Mi, Ss, 0, T0) then
    Result := D0 + T0;
end;

{ the newest demo of the server (*.sdm in DemoPath) begun since this map started and named after it;
  a look at most every 30 s while there is none }
function TZSEngine.ClimbDemoNow: AnsiString;
var
  SR: TSearchRec;
  Dir, Maybe: AnsiString;
  Best, MaybeAt: TDateTime;
  Age: TDateTime;
begin
  Result := FDemoFile;
  if (Result <> '') or ((FDemoLookMs <> 0) and (MonoMs - FDemoLookMs < 30000)) then
  begin
    if Result = '' then
      Result := FDemoMaybe;
    Exit;
  end;
  FDemoLookMs := MonoMs;
  Dir := IncludeTrailingPathDelimiter(ResolvePath(Cfg.ClimbDemoPath));
  Best := 0;
  Maybe := '';
  MaybeAt := 0;
  if FindFirst(Dir + '*.sdm', faAnyFile, SR) = 0 then
  try
    repeat
      { the demo of this map by its whole name (AutoRecord: yyyy-mm-dd_hh-nn-ss_<map>.sdm), not any name that holds
        it: climb_one must not take the demo of climb_one_extra recorded a moment before }
      if (SR.Attr and faDirectory <> 0) or not IsAutoDemoName(SR.Name) or
         not SameText(Copy(SR.Name, 21, Length(SR.Name) - 24), Match.MapName) then
        Continue;
      { begun with this map, by the time in its name: the demo of the same map played before may have been
        closed (and so written) a moment ago }
      Age := AutoDemoTime(SR.Name);
      if (Age >= FDemoMapTime - 30 / 86400) and (Age >= Best) then
      begin
        Best := Age;
        Result := SR.Name;
      end
      else if FileDateToDateTime(SR.Time) >= FDemoMapTime - 2 / 1440 then
        { written lately but begun before: the demo of this map after a reload of the script in its middle, or the
          one of the play before; taken only while there is no other, and looked for again }
        if AutoDemoTime(SR.Name) >= MaybeAt then
        begin
          MaybeAt := AutoDemoTime(SR.Name);
          Maybe := SR.Name;
        end;
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  FDemoMaybe := '';
  if Result <> '' then
    FDemoFile := Result
  else
  begin
    FDemoMaybe := Maybe;
    Result := Maybe;
  end;
end;

{ <DataPath>climb/demo_caps.txt: the demos of the server seen from their start and the captures made in each }
procedure TZSEngine.DemoCapsLoad;
var
  Path: AnsiString;
begin
  if FDemoCaps <> nil then
    Exit;
  FDemoCaps := TStringList.Create;
  FDemoCaps.CaseSensitive := False;
  FDemoCaps.NameValueSeparator := #9;
  Path := IncludeTrailingPathDelimiter(ResolvePath(Cfg.DataPath)) + 'climb' + PathDelim + 'demo_caps.txt';
  if FileExists(Path) then
  try
    FDemoCaps.LoadFromFile(Path);
  except
    FDemoCaps.Clear;
  end;
end;

procedure TZSEngine.DemoCapsSave;
var
  Job: TStoreJob;
begin
  if (FDemoCaps = nil) or (IO = nil) or FReadOnly then
    Exit;
  Job := NewJob(sjWriteFile);
  Job.Path := IncludeTrailingPathDelimiter(ResolvePath(Cfg.DataPath)) + 'climb' + PathDelim + 'demo_caps.txt';
  Job.Data := FDemoCaps.Text;
  IO.Enqueue(Job);
end;

procedure TZSEngine.DemoCapsNote(Capture: Boolean);
var
  N, Caps: AnsiString;
  T: TDateTime;
begin
  if not Cfg.ClimbDemos then
    Exit;
  if Capture then
  begin
    Inc(FDemoMapCaps);
    { a capture looks for the demo at once, not 30 s after the last look }
    if FDemoFile = '' then
      FDemoLookMs := 0;
  end;
  N := ClimbDemoNow;
  if N = '' then
    Exit;
  { seen from its start: the server began it with this map. A demo begun before the engine saw the map
    start goes in the list only with a capture (then it stays); without one it is not known, and stays too }
  T := AutoDemoTime(N);
  if (FDemoMapCaps = 0) and ((T = 0) or (T < FDemoMapTime - 120 / 86400)) then
    Exit;
  DemoCapsLoad;
  Caps := IntToStr(FDemoMapCaps);
  if FDemoCaps.Values[N] = Caps then
    Exit;
  FDemoCaps.Values[N] := Caps;
  DemoCapsSave;
end;

{ At a map start the demos of the server (AutoRecord names: yyyy-mm-dd_hh-nn-ss_<map>.sdm) are looked
  through. A demo a run names, the demo the server records now (begun with this map: the name's time,
  not the file's - the demo of the map before was written last a moment ago, when the server closed it)
  and a demo with a capture stay. DeleteDemosWithoutRuns: a demo the engine saw from its start to its end
  without a capture goes (not every demo no run names: those of runs deleted or lost have captures).
  DemoKeepDays: a demo older than that without a capture known goes, once an
  hour at most. The demos gone from the folder leave the list (a delete that failed is tried again).
  Not while nothing is saved: the runs that name a demo may not be known then. }
procedure TZSEngine.ClimbDemoClean;
var
  SR: TSearchRec;
  Dir, N, C: AnsiString;
  Keep, Present: TStringList;
  k: LongInt;
  CR: PClimbRunRec;
  Job: TStoreJob;
  Changed: Boolean;
begin
  if not Cfg.ClimbDemos or ((Cfg.ClimbDemoKeepDays <= 0) and not Cfg.ClimbDemoDropUnused) or (IO = nil) or
     FReadOnly then
    Exit;
  if not Cfg.ClimbDemoDropUnused and (FDemoCleanMs <> 0) and (MonoMs - FDemoCleanMs < 3600 * 1000) then
    Exit;
  FDemoCleanMs := MonoMs;
  DemoCapsLoad;
  Changed := False;
  Dir := IncludeTrailingPathDelimiter(ResolvePath(Cfg.ClimbDemoPath));
  { a directory that cannot be read now is not an empty one: nothing is deleted and the counts of captures stay }
  if not DirectoryExists(Dir) then
    Exit;
  Keep := TStringList.Create;
  Present := TStringList.Create;
  try
    Keep.Sorted := True;
    Keep.Duplicates := dupIgnore;
    Keep.CaseSensitive := False;
    Present.Sorted := True;
    Present.Duplicates := dupIgnore;
    Present.CaseSensitive := False;
    for k := 0 to DB.Climb.RunPlaces - 1 do
    begin
      CR := DB.Climb.RunItems[k];
      if (CR <> nil) and (CR^.Demo <> '') then
        Keep.Add(CR^.Demo);
    end;
    if FindFirst(Dir + '*.sdm', faAnyFile, SR) = 0 then
    try
      repeat
        N := SR.Name;
        if (SR.Attr and faDirectory <> 0) or not IsAutoDemoName(N) then
          Continue;
        Present.Add(N);
        if (Keep.IndexOf(N) >= 0) or (AutoDemoTime(N) >= FDemoMapTime - 30 / 86400) then
          Continue;
        C := FDemoCaps.Values[N];
        if StrToIntDef(C, 0) > 0 then
          Continue;
        if (Cfg.ClimbDemoDropUnused and (C <> '')) or
           ((Cfg.ClimbDemoKeepDays > 0) and (Now - FileDateToDateTime(SR.Time) > Cfg.ClimbDemoKeepDays)) then
        begin
          Job := NewJob(sjDeleteFile);
          Job.Path := Dir + N;
          IO.Enqueue(Job);
        end;
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
    { a scan that saw no demo at all (a directory that came back empty for a while) forgets nothing }
    if Present.Count > 0 then
      for k := FDemoCaps.Count - 1 downto 0 do
        if Present.IndexOf(FDemoCaps.Names[k]) < 0 then
        begin
          FDemoCaps.Delete(k);
          Changed := True;
        end;
  finally
    Present.Free;
    Keep.Free;
  end;
  if Changed then
    DemoCapsSave;
end;
