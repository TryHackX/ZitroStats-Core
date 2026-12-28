{ 7.13.0: the tunnels and launch pads of the climb maps (zs_tele, .backups/tele/PLAN-TELE.md). The sets come from
  the website as decisions (tele_set with the text of the set in payload, tele_off, tele_on) and stay in
  data/climb-teles.txt with their older versions; the set of the map that runs goes to the game thread. The events
  of a run (CL_TELE, CL_TELE_DONE) are kept with it and excuse its jumps in the checks of its tape; the counters of
  the events go to the console and to the website's server data; !showtele and !tplist show the objects. }

const
  TELE_FILE = 'climb-teles.txt';
  TELE_SHOW_TICKS = 30 * TICKS_PER_SECOND;
  TELE_TEXT_SCALE = 0.3;
  { WorldText is drawn from its top left corner: the middle of a "." is this far from it at scale 1 (zs_climb_show) }
  TELE_DOT_DX = 0.12 * 128;
  TELE_DOT_DY = 0.74 * 128;
  { the words of a point: small, beside its dot (6 px to the right, in the middle of its height), on the next layer }
  TELE_LABEL_SCALE = 0.07;
  TELE_LABEL_DX = 6;
  TELE_COLORS: array[0..5] of LongInt = ($40E0FF, $FF80FF, $80FF80, $FFD040, $FF8080, $A0A0FF);
  TELE_PAD_COLOR = $FFA500;
  TELE_DAYS = 30;

function TZSEngine.TeleFile: AnsiString;
begin
  Result := StorePath(DataDir, TELE_FILE);
end;

procedure TZSEngine.TeleLoad;
var
  Data: AnsiString;
begin
  FTeleLoaded := True;
  FTeleStore.Clear;
  if not ReadWholeFile(TeleFile, Data, 64 * 1024 * 1024) then
  begin
    { no file (a new server, a lost data folder): the MySQL copy reads this server's set decisions again }
    FTeleRebuild := True;
    Exit;
  end;
  { a file without its first line that names no set was cut off by a crash: empty, or all zeros }
  if (FTeleStore.LoadText(Data) = 0) and (Copy(Data, 1, Length(TELE_HEAD)) <> TELE_HEAD) then
  begin
    { an older version left an empty one when there was nothing to keep }
    if Data <> '' then
      WriteServer('[ZitroStats] [Tele] ' + TELE_FILE + ' cannot be read: the sets come again from the decisions of the website');
    FTeleRebuild := True;
  end
  else if FTeleStore.Skipped > 0 then
    WriteServer(Format('[ZitroStats] [Tele] %s: %d line(s) left out, %s', [TELE_FILE, FTeleStore.Skipped,
      FTeleStore.SkippedWhy]));
end;

procedure TZSEngine.TeleSave;
var
  Job: TStoreJob;
begin
  { the lines that could not be read go with this write }
  if (FTeleStore.Skipped > 0) and not CopyFileDurable(TeleFile, TeleFile + '.bad') then
    WriteServer('[ZitroStats] [Tele] ' + TeleFile + ' could not be copied to *.bad');
  FTeleStore.Skipped := 0;
  if IO <> nil then
  begin
    Job := NewJob(sjWriteFile);
    Job.Path := TeleFile;
    Job.Data := FTeleStore.SaveText;
    Job.Sync := True;
    IO.Enqueue(Job);
  end
  else if not WriteFileAtomic(TeleFile, FTeleStore.SaveText) then
    WriteServer('[ZitroStats] [Tele] cannot write ' + TeleFile);
end;

{ the settings of the game thread (with the climb ones, every time settings.ini is read) }
procedure TZSEngine.TeleSettings;
var
  Key: LongInt;
begin
  if Cfg.ClimbTeleKey = 'throw' then
    Key := MK_THROW
  else if Cfg.ClimbTeleKey = 'flagthrow' then
    Key := MK_FLAGTHROW
  else
    Key := MK_CHANGE;
  if Key = ClimbSaveKey then
  begin
    if Cfg.ClimbEnabled and Cfg.ClimbTele then
      WriteServer('[ZitroStats] [Climb] TeleKey is SaveKey as well: the tele objects of the key do nothing');
    Key := 0;
  end;
  TeleKeyMask := Key;
  TeleWindow := Cfg.ClimbTeleWindow;
  TeleRetryBase := Cfg.ClimbTeleRetryTicks;
  TeleRetries := Cfg.ClimbTeleRetries;
  TeleConfirm := Cfg.ClimbTeleConfirm;
  TeleTolerance := Cfg.ClimbTeleTolerance;
  if Cfg.ClimbEnabled and Cfg.ClimbTele and not Cfg.BridgeMemory then
    WriteServer('[ZitroStats] [Climb] Tele needs [Bridges] MemoryReads = 1: the tunnels and launch pads do nothing');
  TeleOn := Ord(Cfg.ClimbEnabled and Cfg.ClimbTele and Cfg.BridgeMemory);
  TeleLayers;
  if Cfg.ClimbEnabled and Cfg.ClimbTele and (FTeleLayerWhy <> '') then
    WriteServer(FTeleLayerWhy);
end;

{ /showtele: the WorldText layers TeleTextLayer .. + TeleTextLayers - 1 (40-195), two a point - its dot and its
  words - so 78 points at once; a set with more points shows the ones nearest to the player. Never on the layers of ZitroStats' race marker and
  trail (its only other WorldText), never past the last layer of the game; other scripts keep their own lists, the
  range is the admin's choice }
procedure TZSEngine.TeleLayers;
var
  First, Last, TrailLo, TrailHi: LongInt;
begin
  FTeleLayerWhy := '';
  First := Cfg.ClimbTeleTextLayer;
  Last := First + Cfg.ClimbTeleTextLayers - 1;
  TrailLo := Cfg.ClimbWtLayer;
  TrailHi := Cfg.ClimbWtLayer + Cfg.ClimbTrailPoints;
  if Last > 254 then
    FTeleLayerWhy := Format('[Tele] TeleTextLayer %d + TeleTextLayers %d go past layer 254 (%d): /showtele is off',
      [First, Cfg.ClimbTeleTextLayers, Last])
  else if (First <= TrailHi) and (Last >= TrailLo) then
    FTeleLayerWhy := Format('[Tele] the layers %d-%d of /showtele overlap the trail layers %d-%d: /showtele is off',
      [First, Last, TrailLo, TrailHi]);
end;

procedure TeleCountLine(const C: TTeleCount; const What: AnsiString; var Line: AnsiString);
begin
  if C.Events = 0 then
    Exit;
  if Line <> '' then
    Line := Line + '; ';
  Line := Line + Format('%d %s, confirmed %d (avg %.1f, max %d ticks), rollbacks %d, retries %d, unconfirmed %d, ' +
    'broken off %d', [C.Events, What, C.Confirmed, C.ConfirmSum / Max(C.Confirmed, 1), C.ConfirmMax, C.Rollbacks,
    C.Retries, C.Unconfirmed, C.Aborted], TeleFS);
end;

{ a map starts: the counters of the map before to the console, the set of this one to the game thread }
procedure TZSEngine.TeleMapStart;
var
  Line: AnsiString;
  k: LongInt;
begin
  Line := '';
  TeleCountLine(FTeleMapCount[0], 'tunnels', Line);
  TeleCountLine(FTeleMapCount[1], 'pads', Line);
  if (Line <> '') and (FTeleMap <> '') then
    WriteServer('[Tele] ' + FTeleMap + ': ' + Line);
  FTeleMapCount[0] := Default(TTeleCount);
  FTeleMapCount[1] := Default(TTeleCount);
  for k := 1 to MAX_PLAYERS do
    FTeleShown[k] := 0;
  FTeleMap := Match.MapName;
  TeleApply(True);
end;

procedure TZSEngine.TeleApply(Announce: Boolean);
var
  Item: TTeleStored;
  S: TTeleSet;
  Why, Hash, Map: AnsiString;
begin
  if not FTeleLoaded then
    TeleLoad;
  FTeleSet := Default(TTeleSet);
  FTeleState := '';
  Map := Match.MapName;
  if ClimbOn and (Map <> '') then
  begin
    if FTeleStore.IsOff(Map) then
      FTeleState := 'off'
    else if FTeleStore.Current(Map, Item) then
    begin
      if not TeleParse(Item.Text, S, Why) then
      begin
        FTeleState := 'off';
        WriteServer(Format('[Tele] %s: set #%d cannot be read (%s)', [Map, Item.Id, Why]));
      end
      else
      begin
        { the revision of the map the set was drawn on: another one (the map file changed) waits for a check }
        Hash := '';
        if SameText(FClimbGeoName, Map) and (FClimbGeoJson <> '') then
          Hash := LowerCase(FClimbGeoHash);
        if (S.Geo <> '') and (Hash <> '') and (S.Geo <> Hash) then
          FTeleState := 'stale'
        else
        begin
          FTeleState := 'on';
          FTeleSet := S;
        end;
      end;
    end;
    FClimbDirty.Add(LowerCase(Map));
  end;
  TelePublish(FTeleSet);
  if not Announce or (FTeleState = '') then
    Exit;
  if FTeleState = 'on' then
  begin
    WriteServer(Format('[Tele] %s: set #%d, %d tunnels, %d pads, %d points, /showtele layers %d-%d (2 a point: %d at once)',
      [Map, FTeleSet.Id, FTeleSet.Tunnels, FTeleSet.Pads, TelePointCount(FTeleSet), Cfg.ClimbTeleTextLayer,
      Cfg.ClimbTeleTextLayer + Cfg.ClimbTeleTextLayers - 1, Cfg.ClimbTeleTextLayers div 2]));
  end
  else if FTeleState = 'stale' then
    WriteServer(Format('[Tele] %s: set #%d was drawn on another revision of the map: it waits for a check', [Map, Item.Id]))
  else
    WriteServer('[Tele] ' + Map + ': the tele objects are switched off');
end;

{ the decisions of the website about the sets (Handled = False: none of them) }
function TZSEngine.TeleDecision(const Action, MapName, Value: AnsiString; out Handled: Boolean): AnsiString;
var
  S: TTeleSet;
  Why, Hash: AnsiString;
  Id: LongInt;
  Here: Boolean;
begin
  Result := '';
  Handled := (Action = 'tele_set') or (Action = 'tele_off') or (Action = 'tele_on');
  if not Handled then
    Exit;
  if not FTeleLoaded then
    TeleLoad;
  if (Trim(MapName) = '') or (Length(MapName) > 64) then
    Exit('refused: no map');
  Here := SameText(MapName, Match.MapName);
  if Action = 'tele_set' then
  begin
    Id := StrToIntDef(Trim(Value), 0);
    if not TeleParse(FWebDecisionPayload, S, Why) then
      Exit('refused: the set cannot be read (' + Why + ')');
    if (Id <= 0) or (S.Id <> Id) then
      Exit('refused: the set number differs');
    if Here then
    begin
      Hash := '';
      if SameText(FClimbGeoName, MapName) and (FClimbGeoJson <> '') then
        Hash := LowerCase(FClimbGeoHash);
      if (S.Geo <> '') and (Hash <> '') and (S.Geo <> Hash) then
        Exit('refused: map revision differs');
    end;
    FTeleStore.Put(MapName, Id, S.Geo, FWebDecisionPayload);
    FTeleStore.SetOff(MapName, False);
    Result := Format('ok: set #%d of %s, %d tunnels, %d pads', [Id, MapName, S.Tunnels, S.Pads]);
  end
  else
  begin
    FTeleStore.SetOff(MapName, Action = 'tele_off');
    Result := 'ok: the tele objects of ' + MapName + ' are ' + Copy(Action, 6, 3);
  end;
  TeleSave;
  Audit('tele: ' + Result + ' by web');
  if Here then
    TeleApply(True)
  else
    FClimbDirty.Add(LowerCase(MapName));
end;

{ the MySQL copy read the set decisions of this server again (a lost file): "action<TAB>map<TAB>value<TAB>payload",
  the oldest first }
procedure TZSEngine.TeleRebuild(const Rows: TStringArray);
var
  k, Id, n: LongInt;
  P: TStringArray;
  S: TTeleSet;
  Why: AnsiString;
begin
  n := 0;
  for k := 0 to High(Rows) do
  begin
    P := Rows[k].Split([#9]);
    if Length(P) < 3 then
      Continue;
    if (P[0] = 'tele_set') and (Length(P) = 4) then
    begin
      Id := StrToIntDef(P[2], 0);
      if TeleParse(P[3], S, Why) and (S.Id = Id) then
      begin
        FTeleStore.Put(P[1], Id, S.Geo, P[3]);
        FTeleStore.SetOff(P[1], False);
        Inc(n);
      end;
    end
    else if (P[0] = 'tele_off') or (P[0] = 'tele_on') then
      FTeleStore.SetOff(P[1], P[0] = 'tele_off');
  end;
  WriteServer(Format('[Tele] %s made again from %d decisions of the website (%d sets)', [TELE_FILE, Length(Rows), n]));
  TeleSave;
  TeleApply(False);
end;

function TZSEngine.TeleTakeRebuild: Boolean;
begin
  if not FTeleLoaded then
    TeleLoad;
  Result := FTeleRebuild;
  FTeleRebuild := False;
end;

{ the row of a map in zs_climb_maps }
procedure TZSEngine.TeleMapInfo(const MapName: AnsiString; out SetId: LongInt; out State: AnsiString);
var
  Item: TTeleStored;
begin
  SetId := 0;
  State := '';
  if not FTeleLoaded then
    TeleLoad;
  if FTeleStore.Current(MapName, Item) then
  begin
    SetId := Item.Id;
    State := 'on';
  end;
  if FTeleStore.IsOff(MapName) then
    State := 'off';
  if SameText(MapName, Match.MapName) and (FTeleState <> '') then
    State := FTeleState;
end;

procedure TeleCountAdd(var C: TTeleCount; const E: TZSEvent);
begin
  Inc(C.Retries, E.I[2]);
  if E.I[5] > 0 then
    Inc(C.Rollbacks);
  case E.I[3] of
    TE_CONFIRMED:
      begin
        Inc(C.Confirmed);
        Inc(C.ConfirmSum, E.I[4]);
        C.ConfirmMax := Max(C.ConfirmMax, E.I[4]);
      end;
    TE_UNCONFIRMED: Inc(C.Unconfirmed);
    else Inc(C.Aborted);
  end;
end;

{ the counters of today (the newest day last, TELE_DAYS of them) }
function TZSEngine.TeleToday: LongInt;
var
  Day: AnsiString;
begin
  Day := FormatDateTime('yyyy"-"mm"-"dd', Now);
  Result := High(FTeleDays);
  if (Result >= 0) and (FTeleDays[Result].Day = Day) then
    Exit;
  if Length(FTeleDays) >= TELE_DAYS then
    Delete(FTeleDays, 0, Length(FTeleDays) - TELE_DAYS + 1);
  SetLength(FTeleDays, Length(FTeleDays) + 1);
  Result := High(FTeleDays);
  FTeleDays[Result] := Default(TTeleDay);
  FTeleDays[Result].Day := Day;
end;

procedure TZSEngine.TeleOnEvent(S: LongInt; var E: TZSEvent);
var
  Kind, k, d: LongInt;
  Name, How: AnsiString;
  R: ^TTeleRun;
  Ev: TTeleEvent;
begin
  Kind := Ord(E.I[1] > TELE_PAD_CODE);
  Name := TeleCodeName(E.I[1]);
  R := @FTeleRun[S];
  d := TeleToday;
  if E.I[0] = CL_TELE then
  begin
    Inc(FTeleCount[Kind].Events);
    Inc(FTeleMapCount[Kind].Events);
    Inc(FTeleDays[d].Count[Kind].Events);
    { the run that goes on keeps its events (a SAVE run through its loads) }
    if not FClimb[S].Running or (FClimb[S].MapSerial <> FMapSerial) then
      Exit;
    if (R^.RawStart <> FClimb[S].RawStart) or (R^.Serial <> FMapSerial) then
    begin
      R^.Ev := nil;
      R^.Teles := 0;
      R^.Pads := 0;
      R^.RawStart := FClimb[S].RawStart;
      R^.Serial := FMapSerial;
    end;
    if Kind = 1 then
      Inc(R^.Pads)
    else
      Inc(R^.Teles);
    if Length(R^.Ev) < TELE_MAX_EVENTS then
    begin
      Ev := Default(TTeleEvent);
      Ev.Tick := E.Tick - FClimb[S].RawStart;
      Ev.Pad := Kind = 1;
      Ev.Name := Name;
      Ev.SetId := E.I[2];
      Ev.Window := E.I[3];
      Ev.Confirm := -1;
      SetLength(R^.Ev, Length(R^.Ev) + 1);
      R^.Ev[High(R^.Ev)] := Ev;
    end;
    Exit;
  end;
  { CL_TELE_DONE: I[2] moves again, I[3] how it ended, I[4] ticks to the confirmation, I[5] ticks back at the
    source, I[6] the set, I[7] the tick of the event }
  if R^.Serial = FMapSerial then
    for k := High(R^.Ev) downto 0 do
      if (R^.Ev[k].Name = Name) and (R^.Ev[k].Tick = E.I[7] - R^.RawStart) then
      begin
        R^.Ev[k].Retries := E.I[2];
        if E.I[3] = TE_CONFIRMED then
          R^.Ev[k].Confirm := E.I[4];
        Break;
      end;
  TeleCountAdd(FTeleCount[Kind], E);
  TeleCountAdd(FTeleMapCount[Kind], E);
  TeleCountAdd(FTeleDays[d].Count[Kind], E);
  if (E.I[2] = 0) and (E.I[5] = 0) and (E.I[3] = TE_CONFIRMED) then
    Exit;
  How := '';
  if E.I[5] > 0 then
    How := Format('back at the source %d ticks, ', [E.I[5]]);
  if E.I[2] > 0 then
    How := How + Format('retry %d, ', [E.I[2]]);
  case E.I[3] of
    TE_CONFIRMED: How := How + Format('confirmed after %d ticks', [E.I[4]]);
    TE_UNCONFIRMED: How := How + 'not confirmed';
    else How := How + Format('broken off after %d ticks', [E.Tick - E.I[7]]);
  end;
  WriteServer(Format('[Tele] %s %s slot %d: %s', [Match.MapName, Name, S, How]));
end;

{ a finished run: its teleports, pads and events, and the set it started with - without one, that of the first object
  it used. A set published meanwhile is another one for the boards. }
procedure TZSEngine.TeleRunFill(S: LongInt; var CR: TClimbRunRec);
begin
  CR.TeleSet := FClimb[S].TeleSet;
  if (FTeleRun[S].RawStart <> FClimb[S].RawStart) or (FTeleRun[S].Serial <> FClimb[S].MapSerial) then
    Exit;
  CR.Teles := FTeleRun[S].Teles;
  CR.Pads := FTeleRun[S].Pads;
  CR.TeleEvents := TeleEventsText(FTeleRun[S].Ev);
  if (CR.TeleSet = 0) and (Length(FTeleRun[S].Ev) > 0) then
    CR.TeleSet := FTeleRun[S].Ev[0].SetId;
end;

{ a run that goes on over a /recompile takes them along ("teleports pads events", '' for none): without them the jumps
  on its tape would have no reason }
function TZSEngine.TeleRunText(S: LongInt): AnsiString;
begin
  Result := '';
  if (FTeleRun[S].RawStart = FClimb[S].RawStart) and (FTeleRun[S].Serial = FClimb[S].MapSerial) then
    Result := Format('%d %d %s', [FTeleRun[S].Teles, FTeleRun[S].Pads, TeleEventsText(FTeleRun[S].Ev)]);
end;

procedure TZSEngine.TeleRunTake(S: LongInt; const Text: AnsiString);
var
  P: TStringArray;
begin
  FTeleRun[S] := Default(TTeleRun);
  P := Text.Split([' ']);
  if (Length(P) <> 3) or not TeleEventsParse(P[2], FTeleRun[S].Ev) then
    Exit;
  FTeleRun[S].Teles := StrToIntDef(P[0], 0);
  FTeleRun[S].Pads := StrToIntDef(P[1], 0);
  FTeleRun[S].RawStart := FClimb[S].RawStart;
  FTeleRun[S].Serial := FClimb[S].MapSerial;
end;

{ the steps of a run's tape its official teleports excuse (the sets of its events from the file) }
function TZSEngine.TeleSkip(const F: TTapeFrameArray; const CR: TClimbRunRec): TTapeSkip;
var
  Ev: TTeleEventArray;
  Sets: TTeleSetArray;
  Tried: TIntArray;
  k, j: LongInt;
  Item: TTeleStored;
  S: TTeleSet;
  Why: AnsiString;
  Seen: Boolean;
begin
  Result := nil;
  if (CR.Teles <= 0) or (CR.TeleEvents = '') or not TeleEventsParse(CR.TeleEvents, Ev) then
    Exit;
  if not FTeleLoaded then
    TeleLoad;
  Sets := nil;
  Tried := nil;
  for k := 0 to High(Ev) do
  begin
    if Ev[k].Pad then
      Continue;
    Seen := False;
    for j := 0 to High(Tried) do
      if Tried[j] = Ev[k].SetId then
        Seen := True;
    if Seen then
      Continue;
    SetLength(Tried, Length(Tried) + 1);
    Tried[High(Tried)] := Ev[k].SetId;
    if FTeleStore.Find(CR.MapName, Ev[k].SetId, Item) and TeleParse(Item.Text, S, Why) then
    begin
      SetLength(Sets, Length(Sets) + 1);
      Sets[High(Sets)] := S;
    end;
  end;
  Result := TeleOfficialSteps(F, Ev, Sets, Cfg.ClimbTeleTolerance);
end;

{ why !showtele and !tplist have nothing to show ('' = they have) }
function TZSEngine.TeleNothing: AnsiString;
begin
  if not Cfg.ClimbTele then
    Result := 'Tele is off on this server.'
  else if FTeleState = 'stale' then
    Result := 'The tele objects of this map wait for a check (the map file changed).'
  else if FTeleState = 'off' then
    Result := 'The tele objects of this map are switched off.'
  else if Length(FTeleSet.Objects) = 0 then
    Result := 'No tele objects on this map.'
  else if (TeleOn = 0) or not FBrMem then
    Result := 'The tele objects do not work here: the server cannot read the players'' movement.'
  else
    Result := '';
end;

{ a player's !showtele and !tplist: once in TeleCmdSeconds (an admin at once) }
function TZSEngine.TeleWait(S: LongInt; Admin: Boolean; out Msg: AnsiString): Boolean;
var
  NowMs: Int64;
begin
  Msg := '';
  Result := True;
  if Admin or (Cfg.ClimbTeleCmdSeconds <= 0) or not SlotValid(S) then
    Exit;
  NowMs := MonoMs;
  if NowMs < FTeleCmdMs[S] then
  begin
    Msg := Format('Please wait %d s.', [(FTeleCmdMs[S] - NowMs + 999) div 1000]);
    Exit(False);
  end;
  FTeleCmdMs[S] := NowMs + Int64(Cfg.ClimbTeleCmdSeconds) * 1000;
end;

function TZSEngine.TeleShow(S: LongInt; Admin: Boolean; out Color: LongInt): AnsiString;
var
  k, j, n, Shown, Code: LongInt;
  X, Y: Single;
  T: AnsiString;
  A: TZSAction;
  Pick: array of LongInt;
  Dist: array of Single;
begin
  Color := CLR_HINT;
  if not SlotValid(S) then
    Exit('The tele points show in the game only.');
  { the points still shown: hidden (that never waits) }
  if (FTeleShown[S] > 0) and (GameTick < FTeleShowEnd[S]) then
  begin
    for k := 0 to FTeleShown[S] - 1 do
    begin
      A := NewAction(ACT_WORLDTEXT, S, 0, ' ');
      A.P1 := Min(Cfg.ClimbTeleTextLayer + k, 254);
      A.F1 := 0.1;
      A.F2 := 1;
      EmitAction(A);
    end;
    FTeleShown[S] := 0;
    Exit('The tele points are hidden.');
  end;
  FTeleShown[S] := 0;
  Color := CLR_WARN;
  Result := TeleNothing;
  if Result <> '' then
    Exit;
  if FTeleLayerWhy <> '' then
    Exit(FTeleLayerWhy);
  if not TeleWait(S, Admin, Result) then
    Exit;
  { more points than pairs of layers: the nearest to him (his last sample), nearest first }
  n := TelePointCount(FTeleSet);
  Shown := Min(n, Cfg.ClimbTeleTextLayers div 2);
  Pick := nil;
  Dist := nil;
  SetLength(Pick, n);
  SetLength(Dist, n);
  for k := 0 to n - 1 do
  begin
    TelePoint(FTeleSet, k, X, Y, T);
    Pick[k] := k;
    Dist[k] := Sqr(X - Live[S].X) + Sqr(Y - Live[S].Y);
  end;
  if Shown < n then
    for k := 1 to n - 1 do
    begin
      j := k;
      while (j > 0) and (Dist[Pick[j]] < Dist[Pick[j - 1]]) do
      begin
        Code := Pick[j];
        Pick[j] := Pick[j - 1];
        Pick[j - 1] := Code;
        Dec(j);
      end;
    end;
  for k := 0 to Shown - 1 do
  begin
    TelePoint(FTeleSet, Pick[k], X, Y, T);
    Code := TeleCode(FTeleSet.Objects[Pick[k] div 2]);
    if Code > TELE_PAD_CODE then
      Code := TELE_PAD_COLOR
    else
      Code := TELE_COLORS[((Code - 1) div 3) mod Length(TELE_COLORS)];
    { the dot: its middle on the point, as the trail's }
    A := NewAction(ACT_WORLDTEXT, S, Code, '.');
    A.P1 := Cfg.ClimbTeleTextLayer + 2 * k;
    A.P2 := Round(X - TELE_DOT_DX * TELE_TEXT_SCALE);
    A.P3 := Round(Y - TELE_DOT_DY * TELE_TEXT_SCALE);
    A.F1 := TELE_TEXT_SCALE;
    A.F2 := TELE_SHOW_TICKS;
    EmitAction(A);
    { its words ("A:IN K", "P1 45 8.0"; the head of a pad's arrow has none) }
    if Length(T) > 2 then
    begin
      A := NewAction(ACT_WORLDTEXT, S, Code, Copy(T, 3, MaxInt));
      A.P1 := Cfg.ClimbTeleTextLayer + 2 * k + 1;
      A.P2 := Round(X + TELE_LABEL_DX);
      A.P3 := Round(Y - TELE_DOT_DY * TELE_LABEL_SCALE);
      A.F1 := TELE_LABEL_SCALE;
      A.F2 := TELE_SHOW_TICKS;
      EmitAction(A);
    end;
  end;
  { the layers to clear when he hides them }
  FTeleShown[S] := 2 * Shown;
  FTeleShowEnd[S] := GameTick + TELE_SHOW_TICKS;
  Color := CLR_HINT;
  Result := Format('The tele objects of %s for 30 s (!tplist: their places); !showtele again hides them.',
    [Match.MapName]);
  if Shown < n then
    Result := Result + Format(' Showing %d of %d points (nearest).', [Shown, n]);
end;

function TZSEngine.TeleList(S: LongInt; Admin: Boolean; out Lines: TStringArray): Boolean;
var
  Why, Key: AnsiString;
  k: LongInt;
  Keyed: Boolean;
begin
  Lines := nil;
  Why := TeleNothing;
  Result := Why = '';
  if Result then
    Result := TeleWait(S, Admin, Why);
  if not Result then
  begin
    SetLength(Lines, 1);
    Lines[0] := Why;
    Exit;
  end;
  if Cfg.ClimbTeleKey = 'throw' then
    Key := 'throw-weapon key'
  else if Cfg.ClimbTeleKey = 'flagthrow' then
    Key := 'flag-throw key'
  else
    Key := 'weapon-change key';
  Lines := TeleListLines(FTeleSet, Match.MapName, Key);
  Keyed := False;
  for k := 0 to High(FTeleSet.Objects) do
    Keyed := Keyed or FTeleSet.Objects[k].Key;
  if Keyed and (TeleKeyMask = 0) then
  begin
    SetLength(Lines, Length(Lines) + 1);
    Lines[High(Lines)] := 'The objects of the key (K) do nothing here: TeleKey is the SaveKey of this server.';
  end;
end;

{ /tele_off, /tele_on (this map, through the file), /tele_reload (the file again) }
function TZSEngine.TeleAdmin(S: LongInt; const Cmd: AnsiString): AnsiString;
var
  Map, Who: AnsiString;
begin
  if not FTeleLoaded then
    TeleLoad;
  Map := Match.MapName;
  if SlotValid(S) then
    Who := Live[S].Name
  else
    Who := 'console';
  if Cmd = 'tele_reload' then
  begin
    TeleLoad;
    TeleApply(True);
    Result := Format('%s read again: %d versions of %d maps', [TELE_FILE, FTeleStore.Count, FTeleStore.MapCount]);
    if FTeleStore.Skipped > 0 then
      Result := Result + Format(', %d line(s) left out (%s)', [FTeleStore.Skipped, FTeleStore.SkippedWhy]);
    Exit(Result + '.');
  end;
  if Map = '' then
    Exit('No map.');
  FTeleStore.SetOff(Map, Cmd = 'tele_off');
  TeleSave;
  TeleApply(True);
  Audit(Format('tele: %s on %s by %s', [Cmd, Map, Who]));
  if Cmd = 'tele_off' then
    Result := 'The tele objects of ' + Map + ' are switched off.'
  else if FTeleState = 'on' then
    Result := Trim(Format('The tele objects of %s are on (set #%d). %s', [Map, FTeleSet.Id, TeleNothing]))
  else
    Result := 'Switched on; ' + TeleNothing;
end;

function TeleCountJson(const C: TTeleCount): AnsiString;
begin
  Result := Format('{"events": %d, "confirmed": %d, "confirm_sum": %d, "confirm_max": %d, "rollbacks": %d, ' +
    '"retries": %d, "unconfirmed": %d, "aborted": %d}', [C.Events, C.Confirmed, C.ConfirmSum, C.ConfirmMax, C.Rollbacks,
    C.Retries, C.Unconfirmed, C.Aborted]);
end;

{ the key "tele" of the server data (zs_export): since the library started, and by day }
function TZSEngine.TeleJson: AnsiString;
var
  k: LongInt;
begin
  Result := '{"since": ' + JsonStr(FormatDateTime('yyyy"-"mm"-"dd hh":"nn":"ss', FTeleSince)) + ', "tunnels": ' +
    TeleCountJson(FTeleCount[0]) + ', "pads": ' + TeleCountJson(FTeleCount[1]) + ', "days": [';
  for k := 0 to High(FTeleDays) do
  begin
    if k > 0 then
      Result := Result + ', ';
    Result := Result + '{"day": ' + JsonStr(FTeleDays[k].Day) + ', "tunnels": ' + TeleCountJson(FTeleDays[k].Count[0]) +
      ', "pads": ' + TeleCountJson(FTeleDays[k].Count[1]) + '}';
  end;
  Result := Result + ']}';
end;
