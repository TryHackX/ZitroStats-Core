program test_climb;

{ [Climb]: the record of a time and its file format, the times as they are shown, the table of
  times (boards, merged and renumbered accounts), and the engine on a climb server: a run started by
  the first move and finished by a capture, records, a reset, a pause, a death, the profile of the
  map (team balance and score guard off, combat statistics off), the commands, the change of the map
  after a finish, and the times after a restart. Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_db, zs_engine, zs_climbrec, zs_climb, zs_store, zs_config,
  zs_climb_live, zs_mem, zs_climb_replay, zs_climb_show, zs_fileio, zs_fields, zs_climb_histogram, zstream,
  fpjson, jsonparser, base64, zs_geo, zs_demo, zs_commands, zs_tele, zs_rules, zs_maps, zs_testkit, zs_testengine;

var
  Console: TStringList = nil;
  LastClimbMap, LastIntegrity, LastMapChange, SpawnPos, LastGhost: TZSAction;
  ChatSample: AnsiString;
  MailPass: LongInt;
  Respawns, ReplayStarts: LongInt;
  { ACT_WORLDTEXT (the trail): how many, and the highest layer }
  WtCount, WtMaxLayer: LongInt;
  { the notes in the middle of the screen: slot|line (0 the big one, 1 below)|text }
  Notes: TStringList = nil;
  { 7.9.0: the answers to the players with their colour: slot|colour|text }
  Colored: TStringList = nil;
  { 7.13.0: the WorldTexts of !showtele (the layers below the trail's): layer|x|y|scale x 100|text }
  TeleWt: TStringList = nil;

procedure Check(const Name: string; Ok: Boolean);
var
  k: LongInt;
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
    { what the engine said since the last clear, to see why }
    if Console <> nil then
      for k := 0 to Min(Console.Count, 40) - 1 do
        WriteLn('       > ', Console[k]);
  end;
end;

function WaitProcessed: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while Engine.Processed < Pushed do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(5);
  end;
  Sleep(150);
  Result := True;
end;

procedure DrainActions;
var
  A: TZSAction;
begin
  while Engine.PopAction(A) do
  begin
    case A.Kind of
      ACT_CLIMB_MAP: LastClimbMap := A;
      ACT_INTEGRITY: LastIntegrity := A;
      ACT_MAP_CHANGE: LastMapChange := A;
      ACT_CLIMB_RESPAWN: Inc(Respawns);
      ACT_CLIMB_SPAWNPOS: SpawnPos := A;
      ACT_CLIMB_GHOST:
        begin
          LastGhost := A;
          if (A.P3 = TRACK_REPLAY) and (A.P1 = 1) then Inc(ReplayStarts);
        end;
      ACT_WORLDTEXT:
        begin
          Inc(WtCount);
          if A.P1 > WtMaxLayer then
            WtMaxLayer := A.P1;
          if (TeleWt <> nil) and (A.P1 >= Engine.Cfg.ClimbTeleTextLayer) and (A.P1 < Engine.Cfg.ClimbWtLayer) then
            TeleWt.Add(Format('%d|%d|%d|%d|%s', [A.P1, A.P2, A.P3, Round(A.F1 * 100), A.Text]));
        end;
      { the notes in the middle of the screen ([Climb] Notes): the layer and the text, to look for }
      ACT_BIGTEXT:
        if (A.P1 = Engine.Cfg.ClimbNoteLayer) or (A.P1 = Engine.Cfg.ClimbNoteLayer + 1) then
          Notes.Add(Format('%d|%d|%s', [A.Slot, A.P1 - Engine.Cfg.ClimbNoteLayer, A.Text]));
    end;
    if (Colored <> nil) and (A.Kind = ACT_CONSOLE) then
      Colored.Add(Format('%d|%d|%s', [A.Slot, A.Color, A.Text]));
    Console.Add(Format('%d|%d|%s', [A.Kind, A.Slot, A.Text]));
  end;
end;

{ a line of the website's chat as tools/map_rotation.py leaves it beside the library }
procedure WebChatFile(const Name, Data: AnsiString);
var
  F: TFileStream;
begin
  F := TFileStream.Create(Engine.ScriptDir + Name, fmCreate);
  try
    if Data <> '' then
      F.WriteBuffer(Data[1], Length(Data));
  finally
    F.Free;
  end;
end;

function Seen(const Part: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to Console.Count - 1 do
    if Pos(Part, Console[k]) > 0 then
      Exit(True);
end;

function SeenCount(const Part: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to Console.Count - 1 do
    if Pos(Part, Console[k]) > 0 then
      Inc(Result);
end;

function HasName(const Names: TStringArray; const Name: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to High(Names) do
    if SameText(Names[k], Name) then
      Exit(True);
end;

procedure Settle;
begin
  WaitProcessed;
  DrainActions;
end;

procedure MapAfter(const Name: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := GS_CTF;
  Ev.I[1] := 99;
  Push(Ev);
end;

procedure MapList(const Names: AnsiString; Current: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapList);
  Ev.I[1] := Current;
  Ev.I[2] := MAPLIST_START;
  Ev.S1 := Names;
  Push(Ev);
end;

procedure Join(Slot: LongInt; const Name, Steam: AnsiString; Team: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := 'HW' + Steam;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  Ev.I[0] := Team;
  Ev.I[1] := 1;
  Push(Ev);
end;

procedure Spawn(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSpawn);
  Ev.Slot := Slot;
  Ev.I[0] := 255;
  Ev.I[1] := 255;
  Push(Ev);
end;

procedure SpawnXY(Slot: LongInt; X, Y: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSpawn);
  Ev.Slot := Slot;
  Ev.I[0] := 255;
  Ev.I[1] := 255;
  Ev.F[0] := X;
  Ev.F[1] := Y;
  Push(Ev);
end;

procedure Climb(Slot, Kind: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Push(Ev);
end;

procedure ClimbAt(Slot, Kind: LongInt; X, Y: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Ev.F[0] := X;
  Ev.F[1] := Y;
  Push(Ev);
end;

procedure ClimbAtInfo(Slot, Kind, Info: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Ev.I[1] := Info;
  Push(Ev);
end;

procedure Cap(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := FLAG_SCORE;
  Ev.I[1] := TEAM_BRAVO;
  Push(Ev);
end;

procedure FlagEv(Slot, Kind, Team: LongInt; X, Y: Single);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := Kind;
  Ev.I[1] := Team;
  Ev.F[0] := X;
  Ev.F[1] := Y;
  Push(Ev);
end;

procedure TickEv(Paused: Boolean);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeTick);
  Ev.I[4] := 600;
  Ev.I[5] := GS_CTF;
  Ev.I[6] := Ord(Paused);
  Push(Ev);
end;

procedure Cmd(Slot: LongInt; const Text: AnsiString; Admin: LongInt = 0);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := SRC_CHAT;
  Ev.I[1] := Admin;
  Push(Ev);
end;

{ what ZS_Frame tells when the state of its reading changes: 2 = the soldiers are read from the server's memory }
procedure Bridge(State: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeBridge);
  Ev.I[0] := State;
  Push(Ev);
end;

{ tunnel A of a set moves a climber in this tick; the server saw him at its exit three ticks later }
procedure TeleA(Slot, SetId: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeClimb);
  Ev.Slot := Slot;
  Ev.I[0] := CL_TELE;
  Ev.I[1] := 1;
  Ev.I[2] := SetId;
  Ev.I[3] := 30;
  Push(Ev);
  Ev.I[0] := CL_TELE_DONE;
  Ev.I[2] := 0;
  Ev.I[3] := TE_CONFIRMED;
  Ev.I[4] := 3;
  Ev.I[6] := SetId;
  Ev.I[7] := CurTick;
  Push(Ev);
end;

procedure CheckLargeLiveSample;
var
  I: LongInt;
  Ev: TZSEvent;
  Sample, Frames, Weapons: AnsiString;
  Data: TJSONObject;
  Players: TJSONArray;
  OK: Boolean;
begin
  Engine.Cfg.ClimbMySQL := True;
  Engine.Cfg.ClimbWebMotion := True;
  for I := 1 to MAX_PLAYERS do
  begin
    Join(I, 'Live' + IntToStr(I), 'S' + IntToStr(5000 + I), TEAM_ALPHA);
    Spawn(I);
  end;
  Settle;
  for I := 1 to 10 do
  begin
    Ev := NewEvent(zeClimb);
    Ev.I[0] := CL_WEB_OBJECTS;
    Ev.S1 := StringOfChar('o', 900);
    Push(Ev);
  end;
  Frames := StringOfChar('b', 12 * 19);
  Weapons := StringOfChar('w', 12 * 3);
  for I := 1 to MAX_PLAYERS do
  begin
    Ev := NewEvent(zeClimb);
    Ev.Slot := I;
    Ev.I[0] := CL_WEB_FRAMES;
    Ev.S1 := StringOfChar('a', 48 * 19) + Frames;
    Ev.S2 := StringOfChar('z', 48 * 3) + Weapons;
    Ev.S3 := StringOfChar('s', 96 * 25);
    Push(Ev);
  end;
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try Sample := Engine.PublicLiveJson finally LeaveCriticalSection(Engine.StateLock) end;
  Data := TJSONObject(GetJSON(Sample));
  try
    Players := Data.Arrays['players'];
    OK := Players.Count = MAX_PLAYERS;
    for I := 0 to Players.Count - 1 do
      OK := OK and (Players.Objects[I].Get('frames','') = EncodeStringBase64(Frames))
               and (Players.Objects[I].Get('weapons','') = EncodeStringBase64(Weapons));
    Check('a crowded sample keeps the newest twelve aligned frames for every player', OK);
    Check('a crowded sample fits the SQL budget after omitting shots', (Length(Sample) <= 60000) and (Pos('"shots":', Sample) = 0));
  finally Data.Free end;
end;

{ a public chat line as main.pas sends it (SRC_SAY): never a command }
procedure Say(Slot: LongInt; const Text: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := SRC_SAY;
  Push(Ev);
end;

{ the first mark of this tick of a kind and a slot, -1 = none }
function FindMark(Kind, Slot: LongInt): LongInt;
var
  k: LongInt;
begin
  for k := 0 to ShowMarkCount - 1 do
    if (ShowMark(k, 3) = Kind) and (ShowMark(k, 0) = Slot) then
      Exit(k);
  Result := -1;
end;

{ the marks of this tick of a kind and a slot (a dot taken away or one shown) }
function CountMarks(Kind, Slot: LongInt; Cleared: Boolean): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to ShowMarkCount - 1 do
    if (ShowMark(k, 3) = Kind) and (ShowMark(k, 0) = Slot) and ((ShowMark(k, 8) = 1) = Cleared) then
      Inc(Result);
end;

function FileText(const Path: AnsiString): AnsiString;
var
  L: TStringList;
begin
  Result := '';
  if not FileExists(Path) then
    Exit;
  L := TStringList.Create;
  try
    L.LoadFromFile(Path);
    Result := L.Text;
  finally
    L.Free;
  end;
end;

{ climb.json of a new export, once it is on the disk (a busy computer takes its time) }
function NewClimbJson(const Root: AnsiString): AnsiString;
var
  Path: AnsiString;
  k: LongInt;
begin
  Path := Root + PathDelim + 'nickreg' + PathDelim + 'climb.json';
  DeleteFile(Path);
  Cmd(1, '/zs_export', 1);
  Settle;
  for k := 1 to 100 do
    if FileExists(Path) then
      Break
    else
      Sleep(100);
  Result := FileText(Path);
end;

function Prof(const Steam: AnsiString): PPlayerProfile;
var
  Idx: LongInt;
begin
  Idx := Engine.DB.IndexOfSteam(Steam);
  if Engine.DB.Valid(Idx) then
    Result := Engine.DB.Profiles[Idx]
  else
    Result := nil;
end;

function TimeOf(const Steam, Map: AnsiString): PClimbTime;
var
  P: PPlayerProfile;
  k: LongInt;
begin
  Result := nil;
  P := Prof(Steam);
  if P = nil then
    Exit;
  k := Engine.DB.Climb.Find(P^.ID, CLIMB_PURE, Map);
  if k >= 0 then
    Result := Engine.DB.Climb[k];
end;

{ the results of an account on the board of the running season }
function SeasonResults(Account: LongInt): LongInt;
var
  Board: TClimbSeasonEntries;
  k: LongInt;
begin
  Result := 0;
  Board := Engine.ClimbSeasonBoard;
  for k := 0 to High(Board) do
    if Board[k].Id = Account then
      Inc(Result, Board[k].Results);
end;

function CoopOf(const Steam, Map: AnsiString): PClimbTime;
var
  P: PPlayerProfile;
  k: LongInt;
begin
  Result := nil;
  P := Prof(Steam);
  if P = nil then
    Exit;
  k := Engine.DB.Climb.Find(P^.ID, CLIMB_COOP, Map);
  if k >= 0 then
    Result := Engine.DB.Climb[k];
end;

procedure TestRecord;
var
  R, D: TClimbTime;
  S: AnsiString;
  Id, Mode: LongInt;
  Name: AnsiString;
begin
  ClearClimbTime(R);
  R.AccountId := 42;
  R.Mode := CLIMB_SAVE;
  R.MapName := 'ctf_Kampf Climb';
  R.BestTicks := 2563;
  R.BestDate := 46000.5;
  R.Finishes := 7;
  R.Attempts := 120;
  R.LastDate := 46001.25;
  R.Status := CLIMB_PENDING;
  S := EncodeClimbTime(R);
  Check('record: decodes to what was encoded', DecodeClimbTime(S, D) and (D.AccountId = 42) and (D.Mode = CLIMB_SAVE) and
    (D.MapName = 'ctf_Kampf Climb') and (D.BestTicks = 2563) and (D.BestDate = 46000.5) and (D.Finishes = 7) and
    (D.Attempts = 120) and (D.LastDate = 46001.25) and (D.Status = CLIMB_PENDING));
  Check('record: fields of a newer build after the name are skipped', DecodeClimbTime(S + #1#2#3#4, D) and
    (D.MapName = 'ctf_Kampf Climb') and (D.Attempts = 120));
  Check('record: a cut record is refused', not DecodeClimbTime(Copy(S, 1, 20), D));
  { a record of version 1 (no review yet): its best time counts as approved }
  R.Status := CLIMB_APPROVED;
  S := EncodeClimbTime(R);
  S := Copy(S, 1, Length(S) - 16);
  S[1] := #1;
  Check('record: version 1 is read, its best is the approved time', DecodeClimbTime(S, D) and (D.ApprovedTicks = 2563) and
    (D.ApprovedDate = 46000.5) and (D.BestRun = 0));
  Check('record: an empty one is refused', not DecodeClimbTime('', D));
  Check('key: decodes', DecodeClimbKey(EncodeClimbKey(42, CLIMB_PURE, 'kz_x'), Id, Mode, Name) and (Id = 42) and
    (Mode = CLIMB_PURE) and (Name = 'kz_x'));
  Check('time: 3000 ticks = 0:50.000', FormatClimbTicks(3000) = '0:50.000');
  Check('time: 61 ticks = 0:01.017', FormatClimbTicks(61) = '0:01.017');
  Check('time: an hour', FormatClimbTicks(216000) = '1:00:00.000');
  Check('delta: -0.500 and +1:00.000', (FormatClimbDelta(-30) = '-0.500') and (FormatClimbDelta(3600) = '+1:00.000'));
end;

{ ---- the game thread (zs_climb_live): what it tells the engine ---- }

var
  LiveEv: array of TZSEvent;

procedure CollectLive(var E: TZSEvent);
begin
  SetLength(LiveEv, Length(LiveEv) + 1);
  LiveEv[High(LiveEv)] := E;
end;

procedure ReplaceZonesDuringCrossing(var E: TZSEvent);
begin
  CollectLive(E);
  if (E.I[0] = CL_ZONE) and (E.I[1] = 0) then
    ClimbLiveSetZones([500], [200], [30], 1);
end;

function LiveCount(Kind: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to High(LiveEv) do
    if LiveEv[k].I[0] = Kind then
      Inc(Result);
end;

function LiveLast(Kind: LongInt): TZSEvent;
var
  k: LongInt;
begin
  FillChar(Result, SizeOf(Result), 0);
  for k := 0 to High(LiveEv) do
    if LiveEv[k].I[0] = Kind then
      Result := LiveEv[k];
end;

procedure Soldier(out S: TMemSoldier; Keys: LongInt; Ground: Boolean; VX: Single = 0);
begin
  FillChar(S, SizeOf(S), 0);
  S.Active := True;
  S.Alive := True;
  S.Human := True;
  S.OnGround := Ground;
  S.Team := TEAM_ALPHA;
  S.Keys := Keys;
  S.X := 100;
  S.Y := 200;
  S.VX := VX;
end;

procedure TestWebFrameCadence;
var
  S: TMemSoldier;
  Tick, Slot, I, Burst, Peak, LastSample: LongInt;
  Sent, LastSent: array[1..32] of LongInt;
  CadenceOK, ContentOK: Boolean;
  OldWant, OldMax, OldWeb: LongInt;
  OldPush: TClimbPush;
begin
  OldPush := ClimbPush; OldWant := ClimbWant; OldMax := ClimbTapeMax; OldWeb := ClimbWebFrames;
  ClimbPush := @CollectLive; ClimbWant := 1; ClimbTapeMax := 60; ClimbWebFrames := 1;
  FillChar(Sent, SizeOf(Sent), 0);
  FillChar(LastSent, SizeOf(LastSent), 0);
  Peak := 0; CadenceOK := True; ContentOK := True;
  Soldier(S, 0, True);
  for Tick := 90000 to 90074 do
  begin
    LiveEv := nil;
    for Slot := 1 to 32 do ClimbLiveFrame(Slot, Tick, S);
    Burst := 0;
    for I := 0 to High(LiveEv) do
      if LiveEv[I].I[0] = CL_WEB_FRAMES then
      begin
        Inc(Burst);
        Slot := LiveEv[I].Slot;
        if (Sent[Slot] > 0) and (Tick - LastSent[Slot] <> 15) then CadenceOK := False;
        LastSent[Slot] := Tick;
        Inc(Sent[Slot]);
        if Tick >= 90060 then
          if (Length(LiveEv[I].S1) <> 60*19) or (Length(LiveEv[I].S2) <> 60*3) then ContentOK := False
          else begin
            Move(LiveEv[I].S1[1+59*19], LastSample, SizeOf(LastSample));
            if LastSample <> Tick then ContentOK := False;
          end;
      end;
    if Burst > Peak then Peak := Burst;
  end;
  for Slot := 1 to 32 do
  begin
    CadenceOK := CadenceOK and (Sent[Slot] = 5);
    ClimbLiveForget(Slot);
  end;
  Check('live web: all 32 players publish every 15 ticks, with at most three windows per tick', CadenceOK and (Peak <= 3));
  Check('live web: staggered windows keep all 60 timed samples and their loadouts', ContentOK);
  ClimbPush := OldPush; ClimbWant := OldWant; ClimbTapeMax := OldMax; ClimbWebFrames := OldWeb;
  LiveEv := nil;
end;

{ the HUD text of slot Slot among the marks of this tick ('' = none) }
function HudTextOf(Slot: LongInt): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to ShowMarkCount - 1 do
    if (ShowMark(k, 3) = MARK_HUD) and (ShowMark(k, 0) = Slot) then
      Result := ShowMarkText(k);
end;

{ the mark of the replay bot (track 1) of this tick, -1 = none }
function ReplayMark: LongInt;
var
  k: LongInt;
begin
  Result := -1;
  for k := 0 to ShowMarkCount - 1 do
    if (ShowMark(k, 3) = MARK_GHOST) and (ShowMark(k, 0) = TRACK_REPLAY) then
      Exit(k);
end;

{ the replay bot (track 1 of the ghost): !replay runs a replay over and over with a line for its player,
  !ghost runs it along the runs of its player }
procedure TestReplayBot;
var
  F, Demo: TTapeFrameArray;
  S: TMemSoldier;
  k, T, m, Forced, Led, Standing, Lying: LongInt;
begin
  F := nil;
  SetLength(F, 601);
  for k := 0 to 600 do
  begin
    FillChar(F[k], SizeOf(F[k]), 0);
    F[k].Tick := 50000 + k;
    F[k].X := 1000 + k;
    F[k].Y := 500;
    F[k].Keys := MK_RIGHT;
    F[k].State := TF_VEL;
    F[k].VX := 1;
  end;
  ClimbPush := @CollectLive;
  ClimbWant := 1;
  ClimbLiveForget(9);
  Demo := Copy(F, 0, 20);
  for k := 0 to High(Demo) do Demo[k].Pad := SDM_UPDATE;
  Demo[4].Pad := SDM_PREDICT;
  Demo[5].Keys := MK_LEFT or MK_JET;
  Demo[5].AimX := 75;
  Demo[6].State := Demo[6].State or TF_SPAWN;
  ShowSetReplay(9, REPLAY_LOOP, Demo, 'SDM');
  ShowTick(69000);
  ShowTick(69000 + GHOST_WAIT_TICKS + 4);
  m := ReplayMark;
  Check('SDM: a one-tick control at the end of a packet gap reaches the outgoing step',
    (m >= 0) and (ShowMark(m, 6) = (MK_LEFT or MK_JET)) and (ShowMark(m, 7) = 75));
  Check('SDM: the last predicted step leads into the recorded position and speed',
    (m >= 0) and (ShowMark(m, 1) + ShowMark(m, 4) div 100 = Round(Demo[5].X)));
  ShowTick(69000 + GHOST_WAIT_TICKS + 5);
  m := ReplayMark;
  Check('SDM: controls from the next life never leak into the current life',
    (m >= 0) and (ShowMark(m, 6) = (MK_LEFT or MK_JET)));
  ShowTick(69000 + GHOST_WAIT_TICKS + 6);
  Check('SDM: respawn stays on the recorded tick', ShowMark(ReplayMark, 9) = 1);
  { as a server sends it: a snapshot with the stance every third tick, prone from tick 99 on }
  Demo := Copy(F, 0, 200);
  for k := 0 to High(Demo) do
  begin
    Demo[k].Pad := SDM_PREDICT;
    if k mod 3 = 0 then Demo[k].Pad := SDM_UPDATE or SDM_STANCE;
    if k >= 99 then Demo[k].State := Demo[k].State or TF_PRONE;
  end;
  ShowSetReplay(9, REPLAY_LOOP, Demo, 'SDM');
  ShowTick(69500);
  Forced := 0;
  Led := 0;
  Standing := 0;
  Lying := 0;
  for T := 1 to 198 do
  begin
    ShowTick(69500 + GHOST_WAIT_TICKS + T);
    m := ReplayMark;
    if m < 0 then Continue;
    Inc(Forced, ShowMark(m, 9));
    if T mod 3 = 2 then Inc(Led);
    if (T mod 3 = 0) and (ShowMark(m, 11) = 1) and (T < 99) then Inc(Standing);
    if (T mod 3 = 0) and (ShowMark(m, 11) = 2) and (T >= 99) then Inc(Lying);
  end;
  Check(Format('SDM: 66 snapshots, none puts the bot by force (%d), each is led into a tick before (%d)', [Forced, Led]),
    (Forced = 0) and (Led = 66));
  Check(Format('SDM: every snapshot sets the posture, standing (%d) and prone (%d)', [Standing, Lying]),
    (Standing = 32) and (Lying = 34));
  { REPLAY_LOOP: at the start for a while, then tick by tick, with the line of the replay for player 9 }
  ShowSetReplay(9, REPLAY_LOOP, F, 'REPLAY Bob 0:10.000');
  ShowTick(70000);
  m := ReplayMark;
  Check('replay: the bot is put at the start of the replay first (track 1)', (m >= 0) and (ShowMark(m, 1) = 1000) and
    (ShowMark(m, 9) = 1));
  k := FindMark(MARK_REPLAY, 9);
  Check('replay: its player sees the line of the replay', (k >= 0) and (Pos('REPLAY Bob 0:10.000', ShowMarkText(k)) = 1));
  ShowTick(70000 + GHOST_WAIT_TICKS);
  m := ReplayMark;
  Check('replay: tick zero plays the keys and position of the first frame',
    (m >= 0) and (ShowMark(m, 1) = 1000) and (ShowMark(m, 6) = MK_RIGHT));
  ShowTick(70000 + GHOST_WAIT_TICKS + 1);
  Check('replay: tick one plays the second frame', ShowMark(ReplayMark, 1) = 1001);
  ShowTick(70000 + GHOST_WAIT_TICKS + 60);
  m := ReplayMark;
  Check('replay: then the keys and the way of the replay, 60 ticks in at x 1060 (' + IntToStr(ShowMark(m, 1)) + ')',
    (m >= 0) and (ShowMark(m, 1) = 1060) and (ShowMark(m, 6) = MK_RIGHT) and (ShowMark(m, 4) = 100));
  { pause: the bot holds where it is }
  ShowSetReplayPause(True);
  ShowTick(70200);
  ShowTick(70201);
  m := ReplayMark;
  k := FindMark(MARK_REPLAY, 9);
  Check('replay: pause holds the last displayed position without keys or speed', (m >= 0) and
    (ShowMark(m, 1) = 1060) and (ShowMark(m, 6) = 0) and (ShowMark(m, 4) = 0));
  ShowSetReplayPause(False);
  ShowTick(70202);
  Check('replay: resume advances one tick from the paused position', ShowMark(ReplayMark, 1) = 1061);
  { A SAVE recording has no frames while the runner is dead. }
  for k := 63 to High(F) do
    Inc(F[k].Tick, 5);
  ShowSetReplay(9, REPLAY_LOOP, F, 'SAVE');
  ShowTick(70400);
  ShowTick(70400 + GHOST_WAIT_TICKS + 67);
  m := ReplayMark;
  Check('replay: a gap holds frame 62 until tick 68', (m >= 0) and (ShowMark(m, 1) = 1062) and
    (ShowMark(m, 4) = 0) and (ShowMark(m, 6) = 0));
  ShowTick(70400 + GHOST_WAIT_TICKS + 68);
  Check('replay: first sample after a gap on its original tick', ShowMark(ReplayMark, 1) = 1063);
  { REPLAY_RACE: the bot stands at the start until the player's first move, then runs along his run }
  ShowSetReplay(9, REPLAY_RACE, F, '');
  ClimbLiveSpawn(9, 71000, 100, 200);
  Soldier(S, 0, True);
  ShowTick(71000);
  ClimbLiveFrame(9, 71000, S);
  ShowTick(71001);
  ClimbLiveFrame(9, 71001, S);
  ShowRaceBot(71001);
  m := ReplayMark;
  Check('!ghost: the bot waits at the start before the first move', (m >= 0) and (ShowMark(m, 1) = 1000) and
    (ShowMark(m, 6) = 0));
  Soldier(S, MK_RIGHT, True);
  ShowTick(71002);
  ClimbLiveFrame(9, 71002, S);
  ShowRaceBot(71002);
  m := ReplayMark;
  Check('!ghost: the first move plays frame zero in the same tick', (m >= 0) and (ShowMark(m, 1) = 1000) and
    (ShowMark(m, 6) = MK_RIGHT));
  for T := 71003 to 71032 do
  begin
    ShowTick(T);
    ClimbLiveFrame(9, T, S);
    ShowRaceBot(T);
  end;
  m := ReplayMark;
  Check('!ghost: 30 ticks into the run the bot is 30 ticks into the replay (' + IntToStr(ShowMark(m, 1)) + ')',
    (m >= 0) and (ShowMark(m, 1) = 1030) and (ShowMark(m, 6) = MK_RIGHT));
  { R: back at the start }
  Soldier(S, MK_RELOAD, True);
  ShowTick(71040);
  ClimbLiveFrame(9, 71040, S);
  ShowRaceBot(71040);
  m := ReplayMark;
  Check('!ghost: R puts the bot back in the reset tick', (m >= 0) and (ShowMark(m, 1) = 1000) and (ShowMark(m, 9) = 1));
  ClimbLiveTakeResets;
  ShowTick(71041);
  Soldier(S, 0, True);
  ClimbLiveFrame(9, 71041, S);
  ShowRaceBot(71041);
  m := ReplayMark;
  Check('!ghost: waiting after reset with no movement', (m >= 0) and (ShowMark(m, 1) = 1000) and (ShowMark(m, 6) = 0));
  ShowLiveFlags(2, 0, 0, 1125, 500);
  for T := 71042 to 71054 do
  begin
    ShowTick(T);
    ShowOwner(9, True, 71042);
    ShowRaceBot(T);
  end;
  Check('personal race avoids a dropped flag ahead', ShowMark(ReplayMark, 1) = 1000);
  ShowLiveFlags(0, 0, 0, 0, 0);
  ShowTick(71055);
  ShowOwner(9, True, 71042);
  ShowRaceBot(71055);
  Check('race stays parked until its runner restarts', ShowMark(ReplayMark, 1) = 1000);
  { off: no bot, the line goes }
  ShowSetReplay(0, REPLAY_OFF, nil, '');
  ShowTick(71056);
  Check('replay off: no mark of the bot', ReplayMark < 0);
  ClimbLiveForget(9);
  ShowForget(9);
end;

{ the clock foretold by the game thread: the first move, R, a death and the capture move it in the tick
  they happen; the engine's line takes over once it handled that tick (ShowHudAck) }
procedure TestHudForetold;
var
  S: TMemSoldier;
  k, n: LongInt;
  Txt: AnsiString;
begin
  ClimbPush := @CollectLive;
  ClimbWant := 1;
  ClimbTapeMax := 0;
  ClimbHudTicks := 6;
  ClimbHudDigits := 1;
  ClimbLiveSetZones([0], [0], [0], 0);
  ClimbLiveForget(7);
  ShowSetHudPredict(7, HUD_PRED_ALL);
  ShowHudAck(7, 0);
  { the engine shows a standing line: no run yet }
  ShowSetHud(7, True, False, 0, 0, 'PURE', ' | PB - | WR -');
  ShowTick(20000);
  Check('HUD foretold: a standing line before the run', HudTextOf(7) = 'PURE 0:00.000 | PB - | WR -');
  ClimbLiveSpawn(7, 20000, 100, 200);
  Soldier(S, 0, True);
  ShowTick(20001);
  ClimbLiveFrame(7, 20001, S);
  { the first move: the clock runs in this very tick, the engine has not heard of it }
  ShowTick(20002);
  Soldier(S, MK_RIGHT, True);
  ClimbLiveFrame(7, 20002, S);
  Check('HUD foretold: the first move runs the clock in its tick (' + HudTextOf(7) + ')',
    HudTextOf(7) = 'PURE 0:00.0 | PB - | WR -');
  { every step of the clock as long as the others: 6 ticks from the start, not from the last send }
  n := 0;
  Txt := '';
  for k := 20003 to 20014 do
  begin
    ShowTick(k);
    ClimbLiveFrame(7, k, S);
    if HudTextOf(7) <> '' then
    begin
      Inc(n);
      Txt := HudTextOf(7);
    end;
  end;
  Check('HUD foretold: sent in step with the start, twice in 12 ticks (' + IntToStr(n) + ', ' + Txt + ')',
    (n = 2) and (Txt = 'PURE 0:00.2 | PB - | WR -'));
  { the engine publishes the run and acknowledges it: nothing changes on the screen }
  ShowSetHud(7, True, True, 20002, 0, 'PURE', ' | PB - | WR -');
  ShowHudAck(7, 20002);
  ShowTick(20015);
  ClimbLiveFrame(7, 20015, S);
  Check('HUD foretold: the engine''s line takes over with the same clock', HudTextOf(7) = '');
  { R: the clock stops in that tick }
  ShowTick(20030);
  Soldier(S, MK_RELOAD, True);
  ClimbLiveFrame(7, 20030, S);
  Check('HUD foretold: R stops the clock in its tick (' + HudTextOf(7) + ')', HudTextOf(7) = 'PURE 0:00.000 | PB - | WR -');
  { the engine never answers (an event lost): a second later its own line (still running) is shown again }
  Txt := '';
  for k := 20031 to 20100 do
  begin
    ShowTick(k);
    Soldier(S, 0, True);
    ClimbLiveFrame(7, k, S);
    if HudTextOf(7) <> '' then
      Txt := HudTextOf(7);
  end;
  Check('HUD foretold: without an answer the engine''s line comes back after a second (' + Txt + ')',
    Txt = 'PURE 0:01.6 | PB - | WR -');
  { a capture: the clock stands at the time of the run on the next HUD }
  ClimbLiveForget(7);
  ShowSetHud(7, True, True, 21000, 0, 'PURE', ' | PB - | WR -');
  ShowHudAck(7, 21000);
  ClimbLiveSpawn(7, 21000, 100, 200);
  ShowTick(21000);
  Soldier(S, 0, True);
  ClimbLiveFrame(7, 21000, S);
  Soldier(S, MK_RIGHT, True);
  ShowTick(21001);
  ClimbLiveFrame(7, 21001, S);
  ShowSetHud(7, True, True, 21001, 0, 'PURE', ' | PB - | WR -');
  ShowHudAck(7, 21001);
  ClimbLiveCaptured(7, 21601);
  ShowTick(21602);
  Check('HUD foretold: a capture stops the clock at the time of the run (' + HudTextOf(7) + ')',
    HudTextOf(7) = 'PURE 0:10.000 | PB - | WR -');
  { SAVE: a reset or a death is a load, the clock goes on - only the capture is foretold }
  ClimbLiveForget(7);
  ShowSetHudPredict(7, HUD_PRED_CAPTURE);
  ShowSetHud(7, True, True, 22000, 0, 'SAVE (1)', ' | PB - | WR -');
  ShowHudAck(7, 22000);
  ClimbLiveSpawn(7, 22000, 100, 200);
  Soldier(S, 0, True);
  ShowTick(22000);
  ClimbLiveFrame(7, 22000, S);
  Soldier(S, MK_RIGHT, True);
  ShowTick(22001);
  ClimbLiveFrame(7, 22001, S);
  ShowTick(22060);
  Soldier(S, MK_RELOAD, True);
  ClimbLiveFrame(7, 22060, S);
  Check('HUD foretold: in SAVE mode R is a load, the clock goes on', Pos('SAVE (1) 0:01.0', HudTextOf(7)) = 1);
  { a fall from the start before the first move: the clock starts with its ticks }
  ClimbLiveForget(7);
  ShowSetHudPredict(7, HUD_PRED_ALL);
  ShowHudAck(7, 0);
  ShowSetHud(7, True, False, 0, 0, 'PURE', ' | PB - | WR -');
  ClimbLiveSpawn(7, 23000, 100, 200);
  Soldier(S, 0, False);
  for k := 1 to 100 do
  begin
    ShowTick(23000 + k);
    S.Y := Min(200 + 0.03 * k * (k + 1), 246);
    S.OnGround := S.Y = 246;
    ClimbLiveFrame(7, 23000 + k, S);
  end;
  Check('HUD foretold: standing at the start after the fall, the clock stands', HudTextOf(7) = '');
  Soldier(S, MK_RIGHT, True);
  S.Y := 246;
  ShowTick(23101);
  ClimbLiveFrame(7, 23101, S);
  Txt := HudTextOf(7);
  ShowTick(23108);
  ClimbLiveFrame(7, 23108, S);
  Check('HUD foretold: the first move starts it with the 29 ticks of the fall (' + Txt + ', ' + HudTextOf(7) + ')',
    (Txt = 'PURE 0:00.4 | PB - | WR -') and (HudTextOf(7) = 'PURE 0:00.6 | PB - | WR -'));
  ClimbLiveForget(7);
  ShowSetHud(7, False, False, 0, 0, '', '');
  ShowTick(22100);
  ShowForget(7);
  { HudLayout = split: the time big on a layer of its own, the line of the mode, best and record alone
    and only when it changes; the colour of a checkpoint }
  ClimbHudSplit := 1;
  ClimbTimerLayer := 16;
  ClimbTimerColor := $FFFFFF;
  ShowSetHudPredict(7, HUD_PRED_ALL);
  ShowSetHud(7, True, True, 23000, 0, 'PURE', ' | PB 0:30.000 (#2) | WR 0:20.000 Bob');
  ShowHudAck(7, 23000);
  ShowTick(23060);
  k := FindMark(MARK_TIMER, 7);
  Check('split HUD: the running time on its own layer (' + IntToStr(k) + ')', (k >= 0) and (ShowMarkText(k) = '0:01.0') and
    (ShowMark(k, 6) = 16) and (ShowMark(k, 8) = $FFFFFF));
  Check('split HUD: the line without the time', HudTextOf(7) = 'PURE | PB 0:30.000 (#2) | WR 0:20.000 Bob');
  ShowTick(23066);
  Check('split HUD: the next step sends the time only', (FindMark(MARK_TIMER, 7) >= 0) and (HudTextOf(7) = ''));
  ShowSetTimerTint(7, $55FF55);
  ShowTick(23067);
  k := FindMark(MARK_TIMER, 7);
  Check('split HUD: a checkpoint ahead of the best colours the time at once', (k >= 0) and (ShowMark(k, 8) = $55FF55));
  ShowSetHud(7, True, False, 0, 600, 'PURE', ' | PB 0:10.000 (#1) | WR 0:10.000 Bob');
  ShowTick(23070);
  k := FindMark(MARK_TIMER, 7);
  Check('split HUD: the finish stands with the new line', (k >= 0) and (ShowMarkText(k) = '0:10.000') and
    (HudTextOf(7) = 'PURE | PB 0:10.000 (#1) | WR 0:10.000 Bob'));
  ShowSetHud(7, False, False, 0, 0, '', '');
  ShowTick(23071);
  k := FindMark(MARK_TIMER, 7);
  Check('split HUD: off - both texts go', (k >= 0) and (ShowMarkText(k) = ' ') and (HudTextOf(7) = ' '));
  ShowForget(7);
  ClimbHudSplit := 0;
  ClimbHudTicks := 3;
  ClimbHudDigits := 3;
  TestReplayBot;
  { the layers of the race marker and the dots: never beyond 254 }
  Check('text layers: WorldTextLayer 200 with 60 dots moves down to 194', ClimbTextLayer(200, 60) = TEXT_LAYER_MAX - 60);
  Check('text layers: a layer that fits stays', ClimbTextLayer(100, 40) = 100);
  { an idle climber's tape stays short; a run's tape is whole }
  ClimbLiveForget(8);
  ClimbTapeMax := 30 * 60 * 60;
  LiveEv := nil;
  ClimbLiveSpawn(8, 30000, 100, 200);
  Soldier(S, 0, True);
  for k := 0 to 3000 do
    ClimbLiveFrame(8, 30000 + k, S);
  ClimbLiveRequestTape(8, 11, 0, 999999);
  ClimbLiveTick(33001);
  Check('tape: standing at the start keeps the last 2 s only (' + IntToStr(Length(RecordedFrames(LiveLast(CL_TAPE)))) + ')',
    Length(RecordedFrames(LiveLast(CL_TAPE))) = 120);
  Soldier(S, MK_RIGHT, True);
  for k := 3001 to 6000 do
    ClimbLiveFrame(8, 30000 + k, S);
  ClimbLiveRequestTape(8, 12, 33001, 36000);
  ClimbLiveTick(36001);
  Check('tape: a run keeps every tick from its first move (' + IntToStr(Length(RecordedFrames(LiveLast(CL_TAPE)))) + ')',
    Length(RecordedFrames(LiveLast(CL_TAPE))) = 3000);
  { the run ended (R): its tape is there for the engine a while longer }
  Soldier(S, MK_RELOAD, True);
  ClimbLiveFrame(8, 36001, S);
  ClimbLiveTakeResets;
  Soldier(S, 0, True);
  for k := 6002 to 6300 do
    ClimbLiveFrame(8, 30000 + k, S);
  ClimbLiveRequestTape(8, 13, 33001, 36000);
  ClimbLiveTick(36301);
  Check('tape: a run that ended is kept 10 s for the engine', Length(RecordedFrames(LiveLast(CL_TAPE))) = 3000);
  ClimbLiveForget(8);
  ClimbTapeMax := 0;
end;

procedure TestTrailLookup;
var
  Path: TRacePath;
  I, Q, J, Best, Count: LongInt;
  X, Y, Dist, BestDist, SavedScale: Single;
  Pool, Behind: LongInt;
  OK: Boolean;
begin
  Pool := ClimbTrailPool; Behind := ClimbTrailBehind; SavedScale := ClimbTrailScale;
  ClimbTrailPool := 1; ClimbTrailBehind := 0; ClimbTrailScale := 0;
  SetLength(Path.P, 259);
  for I := 0 to High(Path.P) do begin
    Path.P[I].X := 150 + (I * 71) mod 341;
    Path.P[I].Y := 130 + (I * 53) mod 283;
  end;
  Path.P[3].X := -1; Path.P[3].Y := 0;
  Path.P[245].X := 1; Path.P[245].Y := 0;
  OK := True;
  for Q := 0 to 90 do begin
    X := (Q * 17) mod 500; Y := (Q * 29) mod 400;
    Best := 0; BestDist := 1e30;
    for I := 0 to High(Path.P) do begin
      Dist := Sqr(Path.P[I].X - X) + Sqr(Path.P[I].Y - Y);
      if Dist < BestDist then begin Best := I; BestDist := Dist; end;
    end;
    ShowSetTrail(17, MARK_WR, Path);
    ShowTick(Q + 1);
    ShowFrame(17, Q + 1, X, Y, True, False, 0);
    Count := 0;
    for J := 0 to ShowMarkCount - 1 do
      if ShowMark(J, 3) = MARK_TRAIL then begin
        Inc(Count);
        OK := OK and (ShowMark(J, 1) = Round(Path.P[Best].X)) and
          (ShowMark(J, 2) = Round(Path.P[Best].Y));
      end;
    OK := OK and (Count = 1);
  end;
  ShowForget(17);
  Path.P := nil; ShowSetTrail(17, 0, Path);
  ClimbTrailPool := Pool; ClimbTrailBehind := Behind; ClimbTrailScale := SavedScale;
  Check('trail index agrees with the full scan on crossings, distant points and ties', OK);
end;

procedure TestLive;
var
  S: TMemSoldier;
  T, k, Resets: LongInt;
  F, G: TTapeFrameArray;
  Path, NoPath, Dots: TRacePath;
  HeldTape: TZSEvent;
  Reloaded: TLiveClimb;
  j, First: LongInt;
begin
  ClimbPush := @CollectLive;
  ClimbWant := 1;
  ClimbHoldTicks := 45;
  ClimbSaveGround := 3;
  ClimbSaveSpeedMilli := 500;
  ClimbSaveKey := MK_THROW;
  ClimbLiveForget(1);
  ClimbLiveSpawn(1, 1000, 100, 200);
  LiveEv := nil;
  T := 1000;
  Soldier(S, 0, True);
  ClimbLiveFrame(1, T, S);
  Check('live: standing at the start starts nothing', Length(LiveEv) = 0);
  Inc(T);
  Soldier(S, MK_RIGHT, True);
  ClimbLiveFrame(1, T, S);
  Check('live: the first move starts the run', (LiveCount(CL_START) = 1) and (LiveLast(CL_START).Tick = T));
  { R: a reset, and the slot for main.pas }
  Inc(T);
  Soldier(S, MK_RELOAD, True);
  ClimbLiveFrame(1, T, S);
  Resets := ClimbLiveTakeResets;
  Check('live: R resets at once', (LiveCount(CL_RESET) = 1) and (Resets = 1) and (ClimbLiveTakeResets = 0));
  { the respawn clears the keys, the client sends the R it still holds: no second reset, ever, while
    R is held - and held long enough it is a full restart, once }
  ClimbLiveSpawn(1, T, 100, 200);
  for k := 1 to 60 do
  begin
    Inc(T);
    if k <= 4 then
      Soldier(S, 0, True)
    else
      Soldier(S, MK_RELOAD, True);
    ClimbLiveFrame(1, T, S);
  end;
  Check('live: R held after the respawn makes no reset loop', (LiveCount(CL_RESET) = 1) and (ClimbLiveTakeResets = 0));
  Check('live: R held 45 ticks is one full restart', LiveCount(CL_FULLRESET) = 1);
  { let go long enough, press again: a new reset }
  for k := 1 to 10 do
  begin
    Inc(T);
    Soldier(S, 0, True);
    ClimbLiveFrame(1, T, S);
  end;
  Inc(T);
  Soldier(S, MK_RELOAD, True);
  ClimbLiveFrame(1, T, S);
  Check('live: let go and pressed again, R resets again', (LiveCount(CL_RESET) = 2) and (ClimbLiveTakeResets = 1));
  { two quick taps: the second within RESET_GAP_TICKS of the first does nothing }
  for k := 1 to 9 do
  begin
    Inc(T);
    Soldier(S, 0, True);
    ClimbLiveFrame(1, T, S);
  end;
  Inc(T);
  Soldier(S, MK_RELOAD, True);
  ClimbLiveFrame(1, T, S);
  Check('live: a second reset needs a quarter of a second', LiveCount(CL_RESET) = 2);
  { saves: the key only for a SAVE climber, on the ground, still, without a flag }
  ClimbLiveForget(1);
  ClimbLiveSpawn(1, T, 100, 200);
  LiveEv := nil;
  ClimbSlotSave[1] := 0;
  Inc(T);
  Soldier(S, MK_THROW, True);
  ClimbLiveFrame(1, T, S);
  Check('live: the save key does nothing in PURE mode', Length(LiveEv) = 0);
  ClimbSlotSave[1] := 1;
  Inc(T);
  Soldier(S, 0, False);
  ClimbLiveFrame(1, T, S);
  Inc(T);
  Soldier(S, MK_THROW, False);
  ClimbLiveFrame(1, T, S);
  Check('live: no save in the air', (LiveCount(CL_SAVEFAIL) = 1) and (LiveLast(CL_SAVEFAIL).I[1] = CSF_AIR));
  for k := 1 to 4 do
  begin
    Inc(T);
    Soldier(S, 0, True, 3);
    ClimbLiveFrame(1, T, S);
  end;
  Inc(T);
  Soldier(S, MK_THROW, True, 3);
  ClimbLiveFrame(1, T, S);
  Check('live: no save while moving', (LiveCount(CL_SAVEFAIL) = 2) and (LiveLast(CL_SAVEFAIL).I[1] = CSF_MOVING));
  Inc(T);
  Soldier(S, 0, True);
  S.Holded := 2;
  ClimbLiveRequestSave(1);
  ClimbLiveFrame(1, T, S);
  Check('live: no save with the flag (!s)', (LiveCount(CL_SAVEFAIL) = 3) and (LiveLast(CL_SAVEFAIL).I[1] = CSF_FLAG));
  Inc(T);
  Soldier(S, MK_THROW, True);
  ClimbLiveFrame(1, T, S);
  Check('live: the save key on the ground, standing: a save with the place', (LiveCount(CL_SAVE) = 1) and
    (LiveLast(CL_SAVE).F[0] = 100) and (LiveLast(CL_SAVE).F[1] = 200));
  { the tape: every tick of a climber; the engine gets the ticks of a run with the next frame }
  ClimbLiveForget(1);
  ClimbTapeMax := 1000;
  ClimbLiveSpawn(1, 5000, 10, 200);
  LiveEv := nil;
  for k := 0 to 10 do
  begin
    Soldier(S, MK_RIGHT, True);
    S.X := 10 + k;
    ClimbLiveFrame(1, 5000 + k, S);
  end;
  ClimbLiveRequestTape(1, 7, 5002, 5006);
  ClimbLiveTick(5011);
  Check('live: the tape of a run goes to the engine: 5 frames of the ticks asked for', (LiveCount(CL_TAPE) = 1) and
    (LiveLast(CL_TAPE).I[1] = 7) and (Length(RecordedFrames(LiveLast(CL_TAPE))) = 5) and
    (RecordedFrames(LiveLast(CL_TAPE))[0].Tick = 5002) and (RecordedFrames(LiveLast(CL_TAPE))[0].X = 12));
  ClimbLiveRequestTape(1, 8, 5000, 5000);
  ClimbLiveTick(5012);
  Check('live: the first frame after a spawn is marked', TF_SPAWN and RecordedFrames(LiveLast(CL_TAPE))[0].State <> 0);
  { the tape keeps ClimbTapeMax ticks }
  ClimbTapeMax := 50;
  for k := 11 to 200 do
  begin
    Soldier(S, 0, True);
    ClimbLiveFrame(1, 5000 + k, S);
  end;
  ClimbLiveRequestTape(1, 9, 0, 999999);
  ClimbLiveTick(5201);
  Check('live: the tape keeps the last ticks only', (Length(RecordedFrames(LiveLast(CL_TAPE))) = 50) and
    (RecordedFrames(LiveLast(CL_TAPE))[0].Tick = 5151));
  { Duplicate timestamps remain inclusive. A backward clock keeps the contiguous
    ordering of the original recording. Both requests are delivered in FIFO order. }
  ClimbLiveFrame(1, 5200, S);
  ClimbLiveRequestTape(1, 10, 5200, 5200);
  ClimbLiveRequestTape(1, 11, 5300, 5300);
  LiveEv := nil;
  ClimbLiveTick(5202);
  Check('live: inclusive duplicate tick range and FIFO tape requests', (Length(LiveEv) = 2) and
    (LiveEv[0].I[1] = 10) and (Length(RecordedFrames(LiveEv[0])) = 2) and
    (LiveEv[1].I[1] = 11) and (Length(RecordedFrames(LiveEv[1])) = 0));
  ClimbLiveFrame(1, 5190, S);
  ClimbLiveForget(1);
  ClimbLiveRequestTape(1, 12, 5200, 5200);
  ClimbLiveTick(5801);
  F := RecordedFrames(LiveLast(CL_TAPE));
  Check('live: unsorted tape still available after leave up to expiry', (Length(F) = 3) and (F[2].Tick = 5190));
  ClimbLiveRequestTape(1, 13, 5200, 5200);
  ClimbLiveTick(5802);
  Check('live: expired tape is no longer returned', (LiveLast(CL_TAPE).I[1] = 13) and (Length(RecordedFrames(LiveLast(CL_TAPE))) = 0));
  ClimbLiveForget(7);
  ClimbLiveSpawn(7, 7000, 100, 200);
  for k := 1 to 50 do ClimbLiveFrame(7, 7000 + k, S);
  ClimbLiveRequestTape(7, 21, 7003, 7020);
  ClimbLiveTick(7051);
  HeldTape := LiveLast(CL_TAPE);
  Soldier(S, MK_RIGHT, True);
  ClimbLiveFrame(7, 7051, S);
  Check('live: take active runner for reload', ClimbLiveTakeForReload(7, Reloaded));
  ClimbLiveForget(7);
  ClimbLiveResume(7, Reloaded);
  Check('live: restored tape has a single append cursor', Reloaded.TCount = 0);
  for k := 51 to 3000 do ClimbLiveFrame(7, 7000 + k, S);
  ClimbLiveForget(7);
  ClimbLiveSpawn(7, 10001, 100, 200);
  ClimbLiveFrame(7, 10002, S);
  F := RecordedFrames(HeldTape);
  Check('live: queued recording survives compaction and slot reuse',
    (Length(F) = 18) and (F[0].Tick = 7003) and (F[17].Tick = 7020));
  ClimbTapeMax := 0;
  { the checkpoints: entering one sends CL_ZONE once, until the soldier leaves it }
  ClimbLiveSetZones([100], [200], [30], 1);
  LiveEv := nil;
  Soldier(S, 0, True);
  ClimbLiveFrame(1, 6000, S);
  ClimbLiveFrame(1, 6001, S);
  Check('live: a checkpoint entered is one CL_ZONE with its number', (LiveCount(CL_ZONE) = 1) and
    (LiveLast(CL_ZONE).I[1] = 0) and (LiveLast(CL_ZONE).Tick = 6000));
  S.X := 500;
  ClimbLiveFrame(1, 6002, S);
  S.X := 110;
  ClimbLiveFrame(1, 6003, S);
  Check('live: out and in again is a second CL_ZONE', LiveCount(CL_ZONE) = 2);
  S.X := 0;
  ClimbLiveFrame(1, 6004, S);
  ClimbLiveSetZones([100, 100], [200, 200], [30, 30], 2);
  ClimbPush := @ReplaceZonesDuringCrossing;
  S.X := 100;
  LiveEv := nil;
  ClimbLiveFrame(1, 6005, S);
  Check('live: a publication during a crossing cannot split the checkpoint set',
    (LiveCount(CL_ZONE) = 2) and (LiveLast(CL_ZONE).I[1] = 1));
  ClimbPush := @CollectLive;
  ClimbLiveFrame(1, 6006, S);
  S.X := 500;
  ClimbLiveFrame(1, 6007, S);
  Check('live: next frame checks the newly published checkpoint', (LiveCount(CL_ZONE) = 3) and
    (LiveLast(CL_ZONE).Tick = 6007) and (LiveLast(CL_ZONE).I[1] = 0));
  ClimbLiveSetZones([600], [200], [30], 1);
  ClimbLiveForgetAll;
  LiveEv := nil;
  ClimbLiveFrame(1, 6008, S);
  S.X := 600;
  ClimbLiveFrame(1, 6009, S);
  Check('live: map change discards active and pending checkpoints', LiveCount(CL_ZONE) = 0);
  { ---- what the climbers see (zs_climb_show): the frames of a run 2400 ticks long, x = the tick ---- }
  F := nil;
  SetLength(F, 2401);
  for k := 0 to 2400 do
  begin
    FillChar(F[k], SizeOf(F[k]), 0);
    F[k].Tick := 9000 + k;
    F[k].X := k;
    F[k].Keys := MK_RIGHT or MK_FIRE;
    F[k].AimX := 1000;
    F[k].AimY := -50;
  end;
  Path := ClimbRacePath(F, 1, 5);
  Check('a path keeps every tick of the tape', (Length(Path.P) = 2401) and (Path.P[10].X = 10) and (Path.Run = 5));
  Check('the place between two points, the last one after the end', SameValue(ClimbPathAt(Path, 9).X, 9, 0.001) and
    SameValue(ClimbPathAt(Path, 5000).X, 2400, 0.001));
  { the HUD time: counted from the server's ticks, m:ss.mmm }
  Check('the clock: rounded to the ms as the times of the finishes', (ClimbClock(61, 3) = '0:01.017') and
    (ClimbClock(3600, 3) = '1:00.000') and (ClimbClock(3, 3) = '0:00.050') and (ClimbClock(66, 1) = '0:01.1') and
    (ClimbClock(66, 0) = '0:01'));
  ClimbHudTicks := 3;
  ClimbHudDigits := 3;
  ShowSetHud(5, True, True, 1000, 0, 'PURE', ' | PB - | WR -');
  ShowTick(1600);
  Check('HUD: a running time from the tick the run started', (ShowMarkCount = 1) and (ShowMark(0, 3) = MARK_HUD) and
    (ShowMark(0, 0) = 5) and (ShowMarkText(0) = 'PURE 0:10.000 | PB - | WR -'));
  ShowTick(1601);
  Check('HUD: not every tick', ShowMarkCount = 0);
  ShowTick(1603);
  Check('HUD: every HudTimerTicks, with the ms of that tick', (ShowMarkCount = 1) and
    (ShowMarkText(0) = 'PURE 0:10.050 | PB - | WR -'));
  ShowSetHud(5, True, False, 0, 1234, 'PURE', ' | PB 0:20.567 (#1) | WR -');
  ShowTick(1604);
  Check('HUD: after a finish its time stands', (ShowMarkCount = 1) and (ShowMarkText(0) = 'PURE 0:20.567 | PB 0:20.567 (#1) | WR -'));
  ShowTick(1610);
  Check('HUD: a line that stands is not sent again at once', ShowMarkCount = 0);
  ShowSetHud(5, False, False, 0, 0, '', '');
  ShowTick(1611);
  Check('HUD: off - taken away', (ShowMarkCount = 1) and (ShowMarkText(0) = ' '));
  ShowTick(1612);
  Check('HUD: and only once', ShowMarkCount = 0);
  ShowForget(5);
  TestHudForetold;
  { the race marker: where the record was as many ticks into its run }
  ClimbLiveForget(2);
  ShowSetRace(2, RACE_WR, Path);
  ClimbLiveSpawn(2, 7000, 100, 200);
  ShowTick(7000);
  Soldier(S, 0, True);
  ClimbLiveFrame(2, 7000, S);
  Check('race: before the first move the marker waits at the start (above the head), in its colour and size',
    (ShowMarkCount = 1) and (ShowMark(0, 0) = 2) and (ShowMark(0, 3) = MARK_WR) and
    (ShowMark(0, 1) = Round(-0.675 * 128 * ClimbRaceScale)) and (ShowMark(0, 2) = Round(-(12 + 1.24 * 128 * ClimbRaceScale))) and
    (ShowMark(0, 4) = Round(ClimbRaceScale * 10000)) and (ShowMark(0, 8) = ClimbRaceColorWR));
  ShowTick(7001);
  ClimbLiveFrame(2, 7001, S);
  Check('race: the marker moves every RaceRefreshTicks, not every tick', ShowMarkCount = 0);
  ShowTick(7010);
  Soldier(S, MK_RIGHT, True);
  ClimbLiveFrame(2, 7010, S);
  ShowTick(7040);
  ClimbLiveFrame(2, 7040, S);
  Check('race: 30 ticks into the run the marker is where the record was 30 ticks in', (ShowMarkCount = 1) and
    (ShowMark(0, 1) = Round(30 - 0.675 * 128 * ClimbRaceScale)));
  NoPath.P := nil;
  ShowSetRace(2, 0, NoPath);
  ShowTick(7100);
  ClimbLiveFrame(2, 7100, S);
  Check('race: off, no marker', ShowMarkCount = 0);
  { a run starts without a key too: pushed off the place the soldier stood }
  LiveEv := nil;
  ClimbLiveSpawn(2, 7200, 100, 200);
  Soldier(S, 0, True);
  for k := 0 to 40 do
    ClimbLiveFrame(2, 7200 + k, S);
  S.X := 106;
  S.VX := 6;
  ClimbLiveFrame(2, 7241, S);
  Check('live: a soldier blown off his place (a grenade at his feet) starts the run', (LiveCount(CL_START) = 1) and
    (LiveLast(CL_START).Tick = 7241) and (LiveLast(CL_START).I[1] = 0));
  LiveEv := nil;
  ClimbLiveSpawn(2, 7300, 100, 200);
  Soldier(S, 0, True);
  ClimbLiveFrame(2, 7300, S);
  Soldier(S, MK_NADE, True);
  ClimbLiveFrame(2, 7301, S);
  Check('live: throwing a grenade starts the run', LiveCount(CL_START) = 1);
  ClimbLiveForget(2);
  { the trail: a dot every 24 px; a window of 40 dots moves with the player }
  Dots := ClimbTrailDots(Path, 24);
  Check('trail: a dot every 24 pixels of the way', (Length(Dots.P) = 101) and SameValue(Dots.P[3].X, 72, 0.01));
  ClimbTrailPool := 40;
  ShowSetTrail(6, RACE_WR, Dots);
  T := 0;
  for k := 0 to 2 do
  begin
    ShowTick(8000 + k);
    Soldier(S, 0, True);
    S.X := 100;
    S.Y := 0;
    ClimbLiveFrame(6, 8000 + k, S);
    for j := 0 to ShowMarkCount - 1 do
      if ShowMark(j, 3) = MARK_TRAIL then
        Inc(T);
  end;
  Check('trail: the 40 dots around the player go out, 16 a tick (' + IntToStr(T) + ')', T = 40);
  ShowTick(8003);
  ClimbLiveFrame(6, 8003, S);
  Check('trail: then nothing until the player moves on', ShowMarkCount = 0);
  T := 0;
  First := MaxLongInt;
  for k := 0 to 2 do
  begin
    ShowTick(8020 + k);
    S.X := 1200;
    ClimbLiveFrame(6, 8020 + k, S);
    for j := 0 to ShowMarkCount - 1 do
      if ShowMark(j, 3) = MARK_TRAIL then
      begin
        Inc(T);
        if ShowMark(j, 1) < First then
          First := ShowMark(j, 1);
      end;
  end;
  Check('trail: further on, the dots of the new window (a few behind him) take the layers (' + IntToStr(First) + ')',
    (T = 40) and (First = Round(46 * 24 - 0.12 * 128 * 0.3)));
  ShowSetTrail(6, 0, NoPath);
  T := 0;
  for k := 0 to 3 do
  begin
    ShowTick(8040 + k);
    ClimbLiveFrame(6, 8040 + k, S);
    for j := 0 to ShowMarkCount - 1 do
      if (ShowMark(j, 3) = MARK_TRAIL) and (ShowMark(j, 8) = 1) then
        Inc(T);
  end;
  Check('trail: off - its 40 dots are taken away', T = 40);
  ClimbLiveForget(6);
  { the ghost: the keys and the aim of the record, tick by tick; at the start first }
  ClimbGhostSnap := 24;
  ShowSetGhost(F);
  ShowTick(9000);
  Check('ghost: put at the start first', (ShowMarkCount = 1) and (ShowMark(0, 3) = MARK_GHOST) and (ShowMark(0, 0) = 0) and
    (ShowMark(0, 1) = 0) and (ShowMark(0, 9) = 1) and (ShowMark(0, 6) = 0));
  for k := 1 to GHOST_WAIT_TICKS + 21 do
    ShowTick(9000 + k);
  Check('ghost: then plays the keys of the record (no fire) and its aim, 21 ticks in at x 21', (ShowMarkCount = 1) and
    (ShowMark(0, 1) = 21) and (ShowMark(0, 6) = MK_RIGHT) and (ShowMark(0, 7) = 1000) and (ShowMark(0, 8) = -50) and
    (ShowMark(0, 4) = 100) and (ShowMark(0, 9) = 0) and (ShowMark(0, 10) = 24));
  { the flag it could take lies at x 500: its run ends before it comes near }
  ShowSetGuards([500], [0], [0], 1);
  ShowSetGhost(F);
  T := 0;
  for k := 1 to 1200 do
  begin
    ShowTick(10000 + k);
    if (ShowMarkCount = 1) and (ShowMark(0, 1) > T) then
      T := ShowMark(0, 1);
  end;
  Check('ghost: never closer to the flag than GhostFlagGuard (' + IntToStr(T) + ')', (T > 300) and (T < 500 - 90));
  ShowSetGuards([0], [0], [0], 0);
  { no guard known (a map just loaded), but the record took the flag at its frame 300: the ghost
    turns back GHOST_LOOK_TICKS before that, every loop }
  G := Copy(F);
  for k := 300 to High(G) do
    G[k].State := G[k].State or TF_FLAG;
  ShowSetGhost(G);
  T := 0;
  for k := 1 to 1500 do
  begin
    ShowTick(10000 + k);
    if (ShowMarkCount = 1) and (ShowMark(0, 1) > T) then
      T := ShowMark(0, 1);
  end;
  Check('ghost: without a guard it never plays the record with the flag (' + IntToStr(T) + ')',
    (T > 200) and (T <= Round(G[300 - GHOST_LOOK_TICKS].X)));
  { a replay of version 2: the ghost gets the speed the runner had, not the move to the next frame }
  G := Copy(F);
  for k := 0 to High(G) do
  begin
    G[k].VX := 3.5;
    G[k].VY := -0.75;
    G[k].State := G[k].State or TF_VEL;
  end;
  ShowSetGhost(G);
  for k := 1 to GHOST_WAIT_TICKS + 10 do
    ShowTick(11000 + k);
  Check('ghost: the recorded speed of the runner (' + IntToStr(ShowMark(0, 4)) + ', ' + IntToStr(ShowMark(0, 5)) + ')',
    (ShowMarkCount = 1) and (ShowMark(0, 4) = 350) and (ShowMark(0, 5) = -75));
  ShowSetGhost(nil);
  ShowTick(12000);
  Check('ghost: gone', ShowMarkCount = 0);
  ClimbLiveForget(2);
  ClimbLiveForget(1);
  ClimbSlotSave[1] := 0;
  ClimbSaveKey := 0;
  ClimbWant := 0;
  ClimbPush := nil;
end;

{ the start of a run: what happens to a soldier between his respawn and his first move }
procedure TestLiveStart;
var
  S: TMemSoldier;
  T, SpawnT, k: LongInt;
  Air: Single;

  procedure Step(Keys: LongInt);
  begin
    Inc(T);
    S.Keys := Keys;
    ClimbLiveFrame(1, T, S);
  end;

  { the respawn at 100, 200 the script tells of }
  procedure Respawn;
  begin
    Inc(T, 1000);
    ClimbLiveForget(1);
    Soldier(S, 0, False);
    ClimbLiveSpawn(1, T, S.X, S.Y);
    SpawnT := T;
    LiveEv := nil;
  end;

  { he falls as the game lets him, until he lands so many pixels lower or the ticks are over }
  procedure Fall(Pixels: Single; Keys: LongInt = 0; Ticks: LongInt = MaxLongInt);
  var
    Ground: Single;
  begin
    Ground := S.Y + Pixels;
    S.OnGround := False;
    while (Ticks > 0) and not S.OnGround do
    begin
      S.VY := S.VY + 0.06;
      S.Y := S.Y + S.VY;
      S.OnGround := S.Y >= Ground;
      if S.OnGround then
      begin
        S.Y := Ground;
        S.VY := 0;
      end;
      Step(Keys);
      Dec(Ticks);
    end;
  end;

  procedure Stand(Ticks: LongInt; Keys: LongInt = 0);
  var
    k: LongInt;
  begin
    S.VX := 0;
    S.VY := 0;
    S.OnGround := True;
    for k := 1 to Ticks do
      Step(Keys);
  end;

  { a packet of his game puts him there }
  procedure Packet(X, Y, VX, VY: Single; Keys: LongInt = 0; Ground: Boolean = False);
  begin
    S.X := X;
    S.Y := Y;
    S.VX := VX;
    S.VY := VY;
    S.OnGround := Ground;
    Step(Keys);
  end;

  { one start, sent in this tick, with so many ticks before it }
  function Started(Back: LongInt): Boolean;
  begin
    Result := (LiveCount(CL_START) = 1) and (LiveLast(CL_START).Tick = T) and (LiveLast(CL_START).I[1] = Back);
  end;

  function None: Boolean;
  begin
    Result := LiveCount(CL_START) = 0;
  end;

  { one start at that place, whose time counts from that tick }
  function StartedAt(ClockFrom: LongInt; X, Y: Single): Boolean;
  begin
    Result := (LiveCount(CL_START) = 1) and (LiveLast(CL_START).Tick - LiveLast(CL_START).I[1] = ClockFrom) and
      SameValue(LiveLast(CL_START).F[0], X, 1) and SameValue(LiveLast(CL_START).F[1], Y, 1);
  end;

begin
  ClimbPush := @CollectLive;
  ClimbWant := 1;
  ClimbHoldTicks := 45;
  ClimbTapeMax := 0;
  ClimbLiveSetZones([0], [0], [0], 0);
  T := 300000;
  { the fall leaves 4 pixels behind in its tick 12; 8 pixels take 16 ticks, 46 pixels 39, and he rests with the
    third tick on the ground }
  Respawn;
  Fall(8);
  Stand(300);
  Check('start: a fall of 8 pixels and 5 seconds of standing start nothing', None);
  Stand(1, MK_RIGHT);
  Check('start: the first key does, and the run has the 6 ticks of the fall, not the standing', Started(6));
  Check('start: its place is the one of the respawn', StartedAt(T - 6, 100, 200));
  Respawn;
  Fall(46);
  Stand(1000);
  Stand(1, MK_JET);
  Check('start: a fall of 46 pixels: its 29 ticks', Started(29));
  Respawn;
  Stand(1000);
  Stand(1, MK_LEFT);
  Check('start: a start on the ground: standing costs nothing', Started(0));
  Respawn;
  Fall(46, 0, 11);
  Fall(46, MK_RIGHT, 1);
  Check('start: a key in the air starts at once, from the tick he left the start', Started(0));
  Respawn;
  Fall(46, 0, 20);
  Fall(46, MK_RIGHT, 1);
  Check('start: a later key in the air: the fall before it counts', Started(21 - 12));
  Respawn;
  Fall(1000, 0, 57);
  Check('start: a long flight waits up to 100 pixels', None);
  Fall(1000, 0, 1);
  Check('start: then the run goes on since he left the start', Started(58 - 12));
  Respawn;
  for k := 1 to 4 do
  begin
    { the ground of the place he was before is still told for some ticks }
    S.VY := 0.06 * k;
    S.Y := S.Y + S.VY;
    S.OnGround := True;
    Step(0);
  end;
  Fall(200 + 8 - S.Y);
  Stand(100);
  Stand(1, MK_RIGHT);
  Check('start: ground told while he falls is no rest', Started(6));
  { without a key: pushed after he rested, sliding before }
  Respawn;
  Fall(8);
  Stand(100);
  Packet(S.X + 6, S.Y - 1, 6, -1);
  Check('start: a push after he rested starts the run, with the fall', Started(6));
  Respawn;
  Stand(5);
  for k := 1 to 40 do
    Packet(S.X + 5, S.Y - 1, 5, -1);
  Check('start: blown away right after the respawn: the run counts from that tick', StartedAt(SpawnT + 6, 100, 200));
  Respawn;
  for k := 1 to 30 do
    Packet(S.X + 1, S.Y + 0.3, 1, 0.3, 0, True);
  Stand(300);
  Check('start: a slide of 30 pixels to a place where he rests starts nothing', None);
  Stand(1, MK_RIGHT);
  Check('start: its ticks are in the run', Started(26));
  { the packets his game sent before it heard of the respawn }
  Respawn;
  Fall(8, 0, 1);
  for k := 1 to 4 do
    Packet(1600 + 5 * k, 500, 5, 0, MK_RIGHT, True);
  Check('start: a late packet from far away with a key held starts nothing', None);
  Packet(100.1, 200.1, 0.1, 0.1, MK_RIGHT);
  Check('start: back at the start the run begins', Started(0) and StartedAt(T, 100, 200));
  Respawn;
  for k := 1 to 4 do
    Packet(100, -5000, 0, 3, MK_JET);
  Packet(100, 200.1, 0, 0.1, MK_RIGHT);
  Check('start: the same when he was never seen at the start before', Started(0) and StartedAt(T, 100, 200));
  Respawn;
  Stand(4);
  for k := 1 to 6 do
    Packet(130 + 5 * k, 190 + 2 * k, 5, 2);
  Packet(100, 200, 0, 0.06, 0, True);
  Stand(300);
  Check('start: a late packet from beside the start, no key: standing starts nothing', None);
  Stand(1, MK_RIGHT);
  Check('start: and nothing of it is in the run', Started(0) and StartedAt(T, 100, 200));
  Respawn;
  Fall(8);
  Stand(6);
  { a slow connection: the server has let him land already }
  Packet(100, 200.1, 0, 0.1);
  Fall(7.9);
  Stand(300);
  Check('start: his game has him fall once more: nothing starts', None);
  Stand(1, MK_RIGHT);
  Check('start: the run has falls, no standing', (LiveCount(CL_START) = 1) and (LiveLast(CL_START).I[1] in [6..40]));
  Respawn;
  Fall(8);
  Stand(400);
  { a new map his game took long to load }
  Packet(98, 198, 0, 0.1);
  Fall(10);
  Stand(300);
  Check('start: the same long after the respawn', None);
  Stand(1, MK_RIGHT);
  Check('start: and the run has the falls only', (LiveCount(CL_START) = 1) and (LiveLast(CL_START).I[1] in [6..40]));
  { moved without a respawn the script told of }
  Respawn;
  Stand(2);
  for k := 0 to 60 do
    Packet(1000 + 3 * k, 200, 3, 0, MK_RIGHT, True);
  Check('start: put elsewhere with a key held: the run counts from his first tick there', StartedAt(SpawnT + 3, 1000, 200));
  Respawn;
  Stand(100);
  Packet(160, 200, 0, 0, 0, True);
  Stand(100);
  Check('start: put elsewhere without a key: armed there', None);
  Stand(1, MK_RIGHT);
  Check('start: the run starts there', Started(0) and StartedAt(T, 160, 200));
  { a checkpoint around the start }
  ClimbLiveSetZones([100], [200], [50], 1);
  Respawn;
  Stand(100);
  Check('start: a checkpoint around the start is told before the run', None and (LiveCount(CL_ZONE) = 1));
  Stand(2, MK_RIGHT);
  Check('start: and once more after its start, so it counts', (LiveCount(CL_START) = 1) and (LiveCount(CL_ZONE) = 2) and
    (LiveLast(CL_ZONE).Tick = LiveLast(CL_START).Tick + 1));
  Stand(20, MK_RIGHT);
  Check('start: only once', LiveCount(CL_ZONE) = 2);
  ClimbLiveSetZones([0], [0], [0], 0);
  { ResetMethod = kill: R kills him, and he holds it through his death }
  Respawn;
  Stand(60, MK_RIGHT);
  for k := 1 to 2 do
  begin
    LiveEv := nil;
    Stand(1, MK_RELOAD);
    Check('kill: R is a reset', LiveCount(CL_RESET) = 1);
    S.Alive := False;
    Stand(200, MK_RELOAD);
    S.Alive := True;
    ClimbLiveSpawn(1, T, S.X, S.Y);
    SpawnT := T;
    Stand(6);
    if k = 1 then
    begin
      Stand(300, MK_RELOAD);
      Check('kill: held on, it starts over once, counted from the respawn', (LiveCount(CL_RESET) = 1) and
        (LiveCount(CL_FULLRESET) = 1) and (LiveLast(CL_FULLRESET).Tick = SpawnT + 45));
      Stand(60);
    end
    else
    begin
      Stand(300);
      Check('kill: let go, it is a reset only', (LiveCount(CL_RESET) = 1) and (LiveCount(CL_FULLRESET) = 0));
    end;
  end;
  { no fall of the game is lost or counted twice: whatever the height and however long he stands, a run with a rest
    has the time of one whose key came with the landing }
  Air := 0;
  for k := 5 to 95 do
  begin
    Respawn;
    Fall(k);
    Stand(2 + k * 3 mod 40);
    Stand(1, MK_RIGHT);
    if not Started(LiveLast(CL_START).I[1]) or (LiveLast(CL_START).I[1] < Air) or
       (Abs(LiveLast(CL_START).I[1] - (Sqrt(k / 0.03) - 12 + 2)) > 1.5) then
    begin
      Check(Format('start: a fall of %d pixels: %d ticks', [k, LiveLast(CL_START).I[1]]), False);
      Break;
    end;
    Air := LiveLast(CL_START).I[1];
  end;
  Check('start: the falls of 5 to 95 pixels are counted as long as they take', Air > 40);
  ClimbLiveForget(1);
  ClimbWant := 0;
  ClimbPush := nil;
end;

function MakeFrames(N, FromTick, JumpAt: LongInt; Jump: Single; SpawnAt: LongInt = -1): TTapeFrameArray;
var
  F: TTapeFrameArray;
  k: LongInt;
begin
  F := nil;
  SetLength(F, N);
  for k := 0 to N - 1 do
  begin
    FillChar(F[k], SizeOf(F[k]), 0);
    F[k].Tick := FromTick + k;
    F[k].X := 100 + k * 2.5;
    F[k].Y := 300 - k;
    if (JumpAt >= 0) and (k >= JumpAt) then
      F[k].X := F[k].X + Jump;
    if k = SpawnAt then
      F[k].State := TF_SPAWN;
    F[k].Keys := MK_RIGHT;
    F[k].AimX := 10;
    F[k].AimY := -5;
  end;
  Result := F;
end;

{ the tape of a run as the game thread hands it over }
procedure GiveTape(var Ev: TZSEvent; const F: TTapeFrameArray);
begin
  Ev.Tape := F;
  Ev.I[2] := 0;
  Ev.I[3] := Length(F);
end;

{ a replay as version 1 wrote it: no speeds in the frames }
function ZrepV1(const Info: TZrepInfo; const F: TTapeFrameArray): AnsiString;
var
  Raw, Packed_: AnsiString;
  k, PX, PY, IX, IY: LongInt;
  Dst: TStringStream;
  C: TCompressionStream;
  Dbl: Double;

  procedure Add(const V; Len: LongInt);
  var
    T: AnsiString;
  begin
    T := '';
    SetLength(T, Len);
    Move(V, T[1], Len);
    Raw := Raw + T;
  end;

  procedure AddI(V: LongInt; Len: LongInt);
  begin
    Add(V, Len);
  end;

begin
  Raw := '';
  PX := 0;
  PY := 0;
  for k := 0 to High(F) do
  begin
    IX := Round(F[k].X * 8);
    IY := Round(F[k].Y * 8);
    if (k = 0) or (Abs(IX - PX) > 30000) or (Abs(IY - PY) > 30000) then
    begin
      AddI(0, 1);
      AddI(F[k].Tick, 4);
      AddI(IX, 4);
      AddI(IY, 4);
    end
    else
    begin
      AddI(F[k].Tick - F[k - 1].Tick, 1);
      AddI(IX - PX, 2);
      AddI(IY - PY, 2);
    end;
    AddI(F[k].Keys, 2);
    AddI(F[k].AimX, 2);
    AddI(F[k].AimY, 2);
    AddI(F[k].State, 1);
    PX := IX;
    PY := IY;
  end;
  Dst := TStringStream.Create('');
  try
    C := TCompressionStream.Create(cldefault, Dst);
    try
      C.WriteBuffer(Raw[1], Length(Raw));
    finally
      C.Free;
    end;
    Packed_ := Dst.DataString;
  finally
    Dst.Free;
  end;
  k := Length(Raw);
  Raw := 'ZREP';
  AddI(1, 2);
  AddI(1, 2);
  AddI(Info.RunId, 4);
  AddI(Info.AccountId, 4);
  AddI(Info.Mode, 1);
  AddI(Info.Ticks, 4);
  AddI(Info.StartTick, 4);
  Dbl := Info.Date;
  Add(Dbl, 8);
  AddI(Info.Loads, 2);
  AddI(Info.Saves, 2);
  AddI(Length(F), 4);
  Raw := Raw + Chr(Length(Info.MapName)) + Info.MapName + Chr(Length(Info.PlayerName)) + Info.PlayerName;
  AddI(k, 4);
  AddI(Length(Packed_), 4);
  Result := Raw + Packed_;
end;

{ he is somewhere else at once: the engine is told, unless a respawn or R explains it }
procedure TestAwayJump;
var
  S: TMemSoldier;
  OldWant, T: LongInt;
begin
  OldWant := ClimbWant;
  ClimbWant := 1;
  ClimbPush := @CollectLive;
  ClimbLiveForget(5);
  ClimbLiveSpawn(5, 40000, 100, 200);
  Soldier(S, 0, True);
  for T := 40001 to 40100 do
    ClimbLiveFrame(5, T, S);
  SetLength(LiveEv, 0);
  S.X := 340;
  ClimbLiveFrame(5, 40101, S);
  Check('240 pixels at once are a late packet', LiveCount(CL_JUMPED) = 0);
  S.X := 1500;
  S.Y := 900;
  ClimbLiveFrame(5, 40102, S);
  Check('further than that: told, with the place', (LiveCount(CL_JUMPED) = 1) and (LiveLast(CL_JUMPED).F[0] = 1500) and
    (LiveLast(CL_JUMPED).F[1] = 900));
  ClimbLiveFrame(5, 40103, S);
  Check('... once', LiveCount(CL_JUMPED) = 1);
  ClimbLiveSpawn(5, 40103, 100, 200);
  S.X := 100;
  S.Y := 200;
  ClimbLiveFrame(5, 40104, S);
  S.X := 1500;
  ClimbLiveFrame(5, 40110, S);
  S.X := 100;
  ClimbLiveFrame(5, 40116, S);
  Check('the packets after a respawn are not', LiveCount(CL_JUMPED) = 1);
  S.Alive := False;
  ClimbLiveFrame(5, 40200, S);
  S.Alive := True;
  S.X := 3000;
  ClimbLiveFrame(5, 40201, S);
  Check('... nor is a life after a death', LiveCount(CL_JUMPED) = 1);
  ClimbLiveForget(5);
  ClimbWant := OldWant;
end;

procedure TestDelayedSpawn;
var Geo: TGeoMap; F: TTapeFrameArray; I, J: LongInt; MapFile: AnsiString;
begin
  MapFile := GeoMapFile(IncludeTrailingPathDelimiter(ExpandFileName('../../../maps')), 'AL_Easy');
  if MapFile = '' then Exit;
  Geo := TGeoMap.Create;
  try
    Geo.Load(MapFile);
    J := 0;
    while (J < Geo.SpawnCount) and not (Geo.SpawnStyle(J) in [0,1,2]) do Inc(J);
    Check('delayed spawn: map has an active player spawn', J < Geo.SpawnCount);
    SetLength(F,32);
    for I := 0 to High(F) do begin
      F[I].Tick := I; F[I].State := TF_VEL;
      F[I].X := Geo.SpawnX(J); F[I].Y := Geo.SpawnY(J);
      if I < 21 then F[I].X := F[I].X+150;
    end;
    F[0].Keys := 512;
    Check('delayed reload lands at verified player spawn', TapeMaxStep(F,Geo)=0);
    Check('unknown geometry cannot excuse the jump', TapeMaxStep(F)=150);
    F[0].Keys := 0;
    Check('unmarked jump at spawn stays visible', TapeMaxStep(F,Geo)=150);
    F[0].State := TF_VEL or TF_SPAWN;
    Check('delayed spawn snapshot at verified spawn', TapeMaxStep(F,Geo)=0);
    for I := 0 to High(F) do F[I].Y := F[I].Y+100000;
    Check('a different destination stays visible', TapeMaxStep(F,Geo)=150);
    for I := 0 to High(F) do begin
      F[I].Y := Geo.SpawnY(J); F[I].X := Geo.SpawnX(J);
      if I < 27 then F[I].X := F[I].X+150;
    end;
    Check('late jump at verified spawn stays visible', TapeMaxStep(F,Geo)=150);
    { #224: the old soldier was moving and released reload on the landing tick. }
    F[0].Keys:=517;
    for I:=0 to High(F) do begin
      F[I].X:=Geo.SpawnX(J)+3; F[I].Y:=Geo.SpawnY(J)-1;
      if I<3 then F[I].X:=F[I].X-215-3*I;
    end;
    Check('moving respawn at tick three', TapeMaxStep(F,Geo)=3);
    Check('moving start without map evidence', TapeMaxStep(F)>220);
    F[8].X:=F[8].X+110;
    Check('another jump survives spawn correction', TapeMaxStep(F,Geo)=110);
    { a SAVE run: out at the edge, his save (a respawn), the start his own game picked, the save again }
    SetLength(F,80);
    for I:=0 to High(F) do begin
      F[I].Tick:=I; F[I].State:=TF_VEL; F[I].Keys:=0;
      F[I].X:=Geo.SpawnX(J)+3000; F[I].Y:=Geo.SpawnY(J)-900;
      if I>=30 then begin F[I].X:=Geo.SpawnX(J)+1000; F[I].Y:=Geo.SpawnY(J)-500 end;
      if (I>=33) and (I<41) then begin F[I].X:=Geo.SpawnX(J)+4; F[I].Y:=Geo.SpawnY(J)+9 end;
    end;
    F[30].State:=TF_VEL or TF_SPAWN; F[31].State:=TF_VEL or TF_SPAWN;
    Check('out of the map: the start his own game picked is no jump', TapeMaxStep(F,Geo)=0);
    Check('... which needs the map', TapeMaxStep(F)>1000);
    { the late packet of R: where he was before the respawn }
    for I:=33 to 40 do begin F[I].X:=F[29].X; F[I].Y:=F[29].Y end;
    Check('a late packet after R is no jump', TapeMaxStep(F)=0);
    { somewhere he never was, close to a respawn: that is one }
    for I:=33 to 40 do F[I].X:=F[29].X+700;
    Check('... but a place of its own is', TapeMaxStep(F,Geo)>1000);
    { his own game was first: the start, and only then the respawn }
    for I:=0 to High(F) do begin
      F[I].State:=TF_VEL; F[I].X:=Geo.SpawnX(J)+3000; F[I].Y:=Geo.SpawnY(J)-900;
      if I>=30 then begin F[I].X:=Geo.SpawnX(J)-2; F[I].Y:=Geo.SpawnY(J)+5 end;
      if I>=34 then begin F[I].X:=Geo.SpawnX(J)+1000; F[I].Y:=Geo.SpawnY(J)-500 end;
    end;
    F[34].State:=TF_VEL or TF_SPAWN;
    Check('a start before the respawn is no jump either', TapeMaxStep(F,Geo)=0);
    F[34].State:=TF_VEL;
    Check('... a start without a respawn stays visible', TapeMaxStep(F,Geo)>1000);
  finally
    Geo.Free;
  end;
end;

procedure TestReplay;
var
  F, G, F2, Tape: TTapeFrameArray;
  Parts: TClimbSplits;
  Info, Back: TZrepInfo;
  Data: AnsiString;
  k: LongInt;
  Same: Boolean;
  CR, D: TClimbRunRec;
begin
  F := MakeFrames(600, 1000, 300, 5000, 300);
  F[400].X := F[400].X + 70;
  Info.RunId := 9;
  Info.AccountId := 3;
  Info.Mode := CLIMB_SAVE;
  Info.Ticks := 599;
  Info.StartTick := 1000;
  Info.Loads := 2;
  Info.Saves := 3;
  Info.Date := 46100.25;
  Info.MapName := 'kz_test';
  Info.PlayerName := 'Alice';
  Data := ZrepEncode(Info, F);
  Check('replay: 600 ticks in a small file (' + IntToStr(Length(Data)) + ' bytes)', (Length(Data) > 40) and (Length(Data) < 4000));
  Same := ZrepDecode(Data, Back, G) and (Length(G) = 600) and (Back.RunId = 9) and (Back.MapName = 'kz_test') and
    (Back.PlayerName = 'Alice') and (Back.Loads = 2) and (Back.Saves = 3) and (Back.Mode = CLIMB_SAVE) and (Back.Date = 46100.25);
  if Same then
    for k := 0 to 599 do
      if (G[k].Tick <> F[k].Tick) or (Abs(G[k].X - F[k].X) > 0.13) or (Abs(G[k].Y - F[k].Y) > 0.13) or (G[k].Keys <> F[k].Keys) or
         (G[k].AimX <> 10) or (G[k].AimY <> -5) or (G[k].State <> F[k].State) then
        Same := False;
  Check('replay: decodes to the frames (a jump of 5000 px written as a full frame)', Same);
  { version 2: the soldier's speed of every frame, to 1/256 pixel a tick }
  G := Copy(F);
  for k := 0 to High(G) do
  begin
    G[k].VX := 2.5 + k / 100;
    G[k].VY := -7.25 + k / 1000;
    G[k].State := G[k].State or TF_VEL;
  end;
  Same := ZrepDecode(ZrepEncode(Info, G), Back, F2) and (Length(F2) = Length(G));
  if Same then
    for k := 0 to High(G) do
      if (Abs(F2[k].VX - G[k].VX) > 1 / 256) or (Abs(F2[k].VY - G[k].VY) > 1 / 256) or (F2[k].State and TF_VEL = 0) then
        Same := False;
  Check('replay: the speeds of version 2 come back', Same);
  { a replay of version 1 (no speeds): the same frames without the four bytes of a speed }
  Data := ZrepV1(Info, F);
  Same := ZrepDecode(Data, Back, F2) and (Length(F2) = 600) and (F2[10].State and TF_VEL = 0) and (F2[10].VX = 0) and
    (Abs(F2[10].X - F[10].X) < 0.13) and (F2[10].Keys = F[10].Keys);
  Check('replay: a file of version 1 is still read', Same);
  Check('replay: a damaged file is refused', not ZrepDecode(Copy(Data, 1, Length(Data) - 10), Back, G) and
    not ZrepDecode('ZREX' + Copy(Data, 5, MaxInt), Back, G));
  Check('replay: size must describe the entire file', not ZrepDecode(Data + #0, Back, G) and (Length(G) = 0));
  { The count is smaller than the intact stream by one frame. }
  k := Length(F) - 1;
  Move(k, Data[38], SizeOf(k));
  Check('replay: extra decoded frames invalidate the whole tape', not ZrepDecode(Data, Back, G) and (Length(G) = 0));
  Check('replay: the longest step leaves the respawn out and finds the 70 px jump',
    (TapeMaxStep(F) > 70) and (TapeMaxStep(F) < 75));
  G:=nil; SetLength(G,20);
  for k:=0 to High(G) do begin G[k].Tick:=k; G[k].State:=TF_VEL; if k>=2 then G[k].X:=-117 end;
  G[0].State:=TF_VEL or TF_SPAWN;
  Check('al_easy: opening correction two ticks after marked spawn',TapeMaxStep(G)=0);
  G[0].State:=TF_VEL;
  Check('unmarked jump without reload stays visible',TapeMaxStep(G)=117);
  G[0].Keys:=512; G[2].Keys:=512;
  Check('reload snapshot settles at spawn',TapeMaxStep(G)=0);
  G[12].X:=0;
  Check('later jumps remain visible',TapeMaxStep(G)=117);
  for k:=0 to High(G) do begin G[k].VX:=14; G[k].X:=k*14 end;
  Check('sustained per-axis velocity and displacement',(TapeRouteFlags(G,nil) and CRF_EXTENDED)<>0);
  for k:=0 to High(G) do begin G[k].X:=0; G[k].Y:=k*8; G[k].VX:=0; G[k].VY:=8 end;
  G[12].VX:=30;
  Check('single velocity spike is not extended',(TapeRouteFlags(G,nil) and CRF_EXTENDED)=0);
  { the server's corrections: a step of nothing and two steps in one tick on a straight way at
    3 px a tick; a respawn (a jump with TF_SPAWN) and a gap are never averaged over }
  SetLength(G, 40);
  for k := 0 to 39 do
  begin
    G[k].Tick := 100 + k;
    G[k].X := 3 * k;
    G[k].Y := 0;
    G[k].Keys := 2;
    G[k].State := 0;
  end;
  for k := 10 to 19 do
    G[k].X := G[k].X - 3;
  G[25].State := TF_SPAWN;
  for k := 25 to 39 do
    G[k].X := G[k].X + 500;
  G[33].Tick := G[33].Tick + 5;
  for k := 33 to 39 do
    G[k].Tick := G[33].Tick + k - 33;
  F := TapeSmoothed(G);
  Same := Length(F) = 40;
  { the worst step change on the way before the respawn: 3 px raw (0 then 6), under 1 px smoothed }
  if Same then
    for k := 1 to 22 do
      if Abs((F[k + 1].X - F[k].X) - (F[k].X - F[k - 1].X)) > 0.8 then
        Same := False;
  Check('replay: smoothing takes out a stall and a double step', Same);
  Check('replay: smoothing keeps the respawn, the gap, the ends and the frames of the file',
    (F[25].X = G[25].X) and (F[24].X = G[24].X) and (F[33].X = G[33].X) and (F[32].X = G[32].X) and
    (F[0].X = G[0].X) and (F[39].X = G[39].X) and (G[11].X = 3 * 11 - 3) and (F[28].X > 500) and (F[28].Tick = G[28].Tick) and
    (F[28].Keys = 2));
  ClearClimbRun(CR);
  CR.RunId := 77;
  CR.AccountId := 5;
  CR.Mode := CLIMB_PURE;
  CR.MapName := 'climb_x';
  CR.Ticks := 4321;
  CR.Date := 46000;
  CR.Status := CLIMB_PENDING;
  CR.Flags := CRF_WR or CRF_TELEPORT;
  CR.Loads := 1;
  CR.Saves := 2;
  CR.Replay := True;
  CR.MaxStep := 812;
  CR.PrevTicks := 5000;
  CR.PrevDate := 45999;
  CR.PlayerName := 'Bob';
  CR.DecidedBy := 'admin';
  CR.DecidedDate := 46001;
  CR.Reason := 'checked';
  Check('run: decodes to what was encoded', DecodeClimbRun(EncodeClimbRun(CR), D) and (D.RunId = 77) and (D.AccountId = 5) and
    (D.MapName = 'climb_x') and (D.Ticks = 4321) and (D.Status = CLIMB_PENDING) and (D.Flags = CRF_WR or CRF_TELEPORT) and
    D.Replay and (D.MaxStep = 812) and (D.PrevTicks = 5000) and (D.PrevDate = 45999) and (D.PlayerName = 'Bob') and
    (D.DecidedBy = 'admin') and (D.Reason = 'checked') and (D.Loads = 1) and (D.Saves = 2));
  Check('run: the flags in words', ClimbFlagsText(CRF_WR or CRF_TOO_FAST) = 'record, too fast');
  Check('run: pending time warning is visible', ClimbDisplayFlags(CRF_WR or CRF_TOO_FAST, CLIMB_PENDING) = CRF_WR or CRF_TOO_FAST);
  Check('run: approval retires the time warning and keeps the route flags',
    ClimbDisplayFlags(CRF_WR or CRF_TOO_FAST or CRF_REVIEW or CRF_EXPLOITED or CRF_EXTENDED, CLIMB_APPROVED) = CRF_WR or CRF_EXPLOITED or CRF_EXTENDED);
  Check('run: rejected and superseded times have left the review queue',
    (ClimbDisplayFlags(CRF_TOO_FAST, CLIMB_REJECTED) = 0) and (ClimbDisplayFlags(CRF_TOO_FAST, CLIMB_SUPERSEDED) = 0));
  D.ChangedAt := 999;
  Check('run: a record that is read is no change for the copy to SQL', DecodeClimbRun(EncodeClimbRun(CR), D) and
    (D.ChangedAt = 0));
  CR.Demo := '2026-11-01_18-00-00_climb_x.sdm';
  CR.DemoAt := 754;
  Check('run: version 2 keeps the demo of the server and the second in it', DecodeClimbRun(EncodeClimbRun(CR), D) and
    (D.Demo = '2026-11-01_18-00-00_climb_x.sdm') and (D.DemoAt = 754));
  CR.Demo := '';
  CR.DemoAt := 0;
  { version 1 ended with the splits: an empty demo is 2 + 4 bytes, an empty squad (version 3) 1 }
  Data := EncodeClimbRun(CR);
  SetLength(Data, Length(Data) - 4);
  Data[1] := #5;
  Check('version 5 starts with no play history', DecodeClimbRun(Data,D) and (D.GameViews=0));
  SetLength(Data, Length(Data) - 4); { version 4 ended before the two route strings }
  Data[1] := #4;
  Check('version 4 keeps its splits with unknown route provenance', DecodeClimbRun(Data, D) and (D.RouteId = ''));
  Data[1] := #1;
  Check('run: version 1 (no demo, no squad) is read', DecodeClimbRun(Copy(Data, 1, Length(Data) - 7), D) and (D.Demo = '') and
    (D.Reason = 'checked') and (Length(D.Squad) = 0));
  CR.RouteId := '0000000000000001-00000023';
  CR.RouteZones := '12,34,48';
  CR.GameViews := 19;
  Check('run keeps the route and original checkpoint positions', DecodeClimbRun(EncodeClimbRun(CR), D) and
    (D.GameViews = 19) and (D.RouteId = CR.RouteId) and (D.RouteZones = CR.RouteZones));
  { version 8 keeps the best the run raced against and the parts of the way }
  CR.PrevRun := 41;
  CR.PrevBest := 6000;
  SetLength(CR.PrevSplits, 2);
  CR.PrevSplits[0] := 1000;
  CR.PrevSplits[1] := 2500;
  SetLength(CR.AutoSplits, 4);
  for k := 0 to 3 do
    CR.AutoSplits[k] := (k + 1) * 11;
  Check('7.15.0: version 8 keeps the best before and the parts of the way', DecodeClimbRun(EncodeClimbRun(CR), D) and
    (D.PrevRun = 41) and (D.PrevBest = 6000) and (Length(D.PrevSplits) = 2) and (D.PrevSplits[1] = 2500) and
    (Length(D.AutoSplits) = 4) and (D.AutoSplits[3] = 44));
  { the parts of the way from a tape: straight up 1000 px in 100 ticks - 20, 40, 60 and 80% at 20, 40, 60 and 80 ticks }
  SetLength(Tape, 101);
  for k := 0 to 100 do
  begin
    FillChar(Tape[k], SizeOf(Tape[k]), 0);
    Tape[k].Tick := 5000 + k;
    Tape[k].X := 300;
    Tape[k].Y := 2000 - 10 * k;
  end;
  Parts := TapeAutoSplits(Tape, 100);
  Check('7.15.0: the parts of the way of a straight climb', (Length(Parts) = 4) and (Parts[0] = 20) and (Parts[1] = 40) and
    (Parts[2] = 60) and (Parts[3] = 80));
  { a step back counts the first time a part is reached; a way shorter than 100 px has no parts }
  Tape[30].Y := 2000;
  Parts := TapeAutoSplits(Tape, 100);
  Check('7.15.0: a part counts when it is first reached', (Length(Parts) = 4) and (Parts[0] = 20) and (Parts[1] = 40));
  for k := 0 to 100 do
    Tape[k].Y := 2000 - k / 2;
  Check('7.15.0: no parts on a way shorter than 100 px', Length(TapeAutoSplits(Tape, 100)) = 0);
  SetLength(CR.Squad, 2);
  CR.Squad[0].AccountId := 4;
  CR.Squad[0].Name := 'Ann';
  CR.Squad[0].Share := 300;
  CR.Squad[0].Passes := 2;
  CR.Squad[1].AccountId := 9;
  CR.Squad[1].Name := 'Ben';
  CR.Squad[1].Share := 700;
  CR.Squad[1].Capped := True;
  CR.Squad[1].Height := 1234;
  Check('run: version 3 keeps the squad of a coop run', DecodeClimbRun(EncodeClimbRun(CR), D) and (Length(D.Squad) = 2) and
    (D.Squad[0].Name = 'Ann') and (D.Squad[0].Passes = 2) and (D.Squad[1].Share = 700) and D.Squad[1].Capped and
    (D.Squad[1].Height = 1234));
  CR.Teles := 2;
  CR.Pads := 1;
  CR.TeleSet := 14;
  CR.TeleEvents := '5,t,A,14,0,30,3;40,p,P1,14,1,30,-1';
  Data := EncodeClimbRun(CR);
  Check('run: version 7 keeps the teleports, the pads, the set and the events', DecodeClimbRun(Data, D) and
    (D.Teles = 2) and (D.Pads = 1) and (D.TeleSet = 14) and (D.TeleEvents = CR.TeleEvents) and (Length(D.Squad) = 2));
  Data[1] := #6;
  Check('run: an older reader takes version 7 as 6 and leaves the tail', DecodeClimbRun(Data, D) and (D.Teles = 0) and
    (D.TeleEvents = '') and (D.GameViews = 19));
  D.Mode := CLIMB_COOP;
  Check('a previous coop time belongs to its owner and squad only', ClimbRunIncludes(D, 9) and
    ClimbRunIncludes(D, 4) and not ClimbRunIncludes(D, 9009) and not ClimbRunIncludes(D, 0));
end;

procedure TestTable;
var
  T: TClimbTable;
  a, b, c: LongInt;
  Rev: QWord;
  B1: TIntArray;
  CR: TClimbRunRec;
begin
  T := TClimbTable.Create;
  try
    a := T.Obtain(1, CLIMB_PURE, 'Map1');
    T[a]^.BestTicks := 500;
    T[a]^.BestDate := 10;
    T[a]^.Attempts := 3;
    b := T.Obtain(2, CLIMB_PURE, 'map1');
    T[b]^.BestTicks := 400;
    T[b]^.BestDate := 11;
    c := T.Obtain(3, CLIMB_PURE, 'MAP1');
    T[c]^.BestTicks := 400;
    T[c]^.BestDate := 12;
    T.Obtain(4, CLIMB_PURE, 'map1');
    T.Obtain(1, CLIMB_SAVE, 'map1');
    B1 := T.Board('Map1', CLIMB_PURE);
    Check('board: the finished ones of the mode, best first, a tie to the earlier',
      (Length(B1) = 3) and (B1[0] = b) and (B1[1] = c) and (B1[2] = a));
    Check('find: the case of the map name does not matter', T.Find(3, CLIMB_PURE, 'map1') = c);
    T[c]^.Status := CLIMB_REJECTED;
    T.Touch(c, True);
    Check('board: a rejected time is left out', Length(T.Board('map1', CLIMB_PURE)) = 2);
    { account 2 goes into account 1: the better time stays, the counters add up }
    T[b]^.Attempts := 5;
    T[b]^.Finishes := 1;
    T.MergeAccount(2, 1);
    Check('merge: one record left, the better time, the runs added',
      (T.Find(2, CLIMB_PURE, 'map1') < 0) and (T[T.Find(1, CLIMB_PURE, 'map1')]^.BestTicks = 400) and
      (T[T.Find(1, CLIMB_PURE, 'map1')]^.Attempts = 8) and (T[T.Find(1, CLIMB_PURE, 'map1')]^.Finishes = 1));
    { a coop run with account 1 in its squad }
    ClearClimbRun(CR);
    CR.AccountId := 1;
    CR.Mode := CLIMB_COOP;
    CR.MapName := 'map1';
    CR.Ticks := 900;
    SetLength(CR.Squad, 2);
    CR.Squad[0].AccountId := 1;
    CR.Squad[0].Share := 400;
    CR.Squad[1].AccountId := 3;
    CR.Squad[1].Share := 600;
    a := T.AddRun(CR);
    T.NeedRescore := False;
    T.RenumberAccount(1, 9);
    Check('renumber: the records follow the account', (T.Find(1, CLIMB_PURE, 'map1') < 0) and
      (T.Find(9, CLIMB_PURE, 'map1') >= 0) and (T.Find(9, CLIMB_SAVE, 'map1') >= 0));
    Check('renumber: the member of a squad too, and the points are worked out again', (T.Run(a)^.Squad[0].AccountId = 9) and
      (T.Run(a)^.Squad[1].AccountId = 3) and T.NeedRescore);
    { a run of account 9 alone }
    ClearClimbRun(CR);
    CR.AccountId := 9;
    CR.Mode := CLIMB_PURE;
    CR.MapName := 'map1';
    CR.Ticks := 700;
    c := T.AddRun(CR);
    B1 := T.TakeRemovedRuns;
    T.RemoveAccount(9);
    Check('remove: the account''s records go', (T.Find(9, CLIMB_PURE, 'map1') < 0) and (T.Count = 2));
    B1 := T.TakeRemovedRuns;
    Check('remove: its own runs are told (their replays and website rows go)', (Length(B1) = 1) and (B1[0] = c) and
      (Length(T.TakeRemovedRuns) = 0));
    { 7.7.0 (G-12): a coop run belongs to its squad - account 3 keeps it }
    Check('remove: a coop run stays with the rest of its squad', (T.Run(a) <> nil) and (T.Run(a)^.AccountId = 3));
    Check('removals wait for the journal', T.PendingRemovals);
    { 7.8.1: a demo written after the run went to the mirror: a new revision, nothing else }
    Rev := T.RunRevision;
    T.RunFilesChanged(a);
    Check('7.8.1: a demo written after the run gives it a new revision for the mirror', (T.RunRevision = Rev + 1) and
      (T.Run(a)^.ChangedAt = T.RunRevision));
    T.RunFilesChanged(999999);
    Check('7.8.1: an unknown run changes nothing', T.RunRevision = Rev + 1);
    a := T.Obtain(11, CLIMB_PURE, 'merge_tie');
    b := T.Obtain(12, CLIMB_PURE, 'merge_tie');
    T[a]^.BestTicks := 600; T[a]^.BestRun := 17; T[a]^.Status := CLIMB_APPROVED;
    T[b]^.BestTicks := 600; T[b]^.BestRun := 18; T[b]^.Status := CLIMB_PENDING;
    T.MergeAccount(12, 11);
    a := T.Find(11, CLIMB_PURE, 'merge_tie');
    Check('merging tied personal bests keeps the verified run reference and status together',
      (a >= 0) and (T[a]^.BestRun = 17) and (T[a]^.Status = CLIMB_APPROVED));
  finally
    T.Free;
  end;
end;

type
  { the accounts that are there: 1-5 }
  TAccounts = class
    function Exists(AccountId: LongInt): Double;
  end;

function TAccounts.Exists(AccountId: LongInt): Double;
begin
  Result := Ord((AccountId >= 1) and (AccountId <= 5));
end;

{ the runs and records /removeolderthan announces are those RemoveAccount takes }
procedure TestLoss;
var
  T: TClimbTable;
  A: TAccounts;
  Runs, Records, Kept: LongInt;

  { a run, the best time of everybody in it; Rank its place }
  function Add(Mode: LongInt; const Map: AnsiString; Ticks, Rank: LongInt; const Squad: array of LongInt): LongInt;
  var
    CR: TClimbRunRec;
    k, Place: LongInt;
  begin
    ClearClimbRun(CR);
    CR.AccountId := Squad[0];
    CR.Mode := Mode;
    CR.MapName := Map;
    CR.Ticks := Ticks;
    if Mode = CLIMB_COOP then
      SetLength(CR.Squad, Length(Squad));
    for k := 0 to High(CR.Squad) do
      CR.Squad[k].AccountId := Squad[k];
    Result := T.AddRun(CR);
    for k := 0 to High(Squad) do
    begin
      Place := T.Obtain(Squad[k], Mode, Map);
      T[Place]^.BestTicks := Ticks;
      T[Place]^.BestRun := Result;
      T[Place]^.Rank := Rank;
    end;
  end;

begin
  T := TClimbTable.Create;
  A := TAccounts.Create;
  try
    Add(CLIMB_PURE, 'one', 500, 1, [1]);
    Add(CLIMB_PURE, 'one', 600, 2, [2]);
    Add(CLIMB_PURE, 'two', 700, 2, [1]);
    { an old record without a run }
    T[T.Obtain(1, CLIMB_SAVE, 'one')]^.BestTicks := 900;
    T[T.Obtain(1, CLIMB_SAVE, 'one')]^.Rank := 1;
    { squads: of 1 and 2, of 1 and an account that is gone, of 3 and 1 }
    Add(CLIMB_COOP, 'team', 400, 1, [1, 2]);
    Add(CLIMB_COOP, 'alone', 400, 1, [1, 9]);
    Kept := Add(CLIMB_COOP, 'third', 400, 1, [3, 1]);
    T.TakeRemovedRuns;
    T.CountLoss([False, True], @A.Exists, Runs, Records);
    Check('what goes with one account: a run of a squad stays with the others', (Runs = 3) and (Records = 3));
    T.CountLoss([False, True, True], @A.Exists, Runs, Records);
    Check('... with two: the run and the record of their squad go once', (Runs = 5) and (Records = 4));
    T.CountLoss([False, False, False, False, True], @A.Exists, Runs, Records);
    Check('... nothing with an account that never climbed', (Runs = 0) and (Records = 0));
    T.RemoveAccount(1, @A.Exists);
    Check('RemoveAccount takes those of the first', Length(T.TakeRemovedRuns) = 3);
    T.RemoveAccount(2, @A.Exists);
    { 1 and 2 one after the other: the run of their squad has no heir any more }
    Check('... and of the second', T.Run(Kept) <> nil);
  finally
    A.Free;
    T.Free;
  end;
end;

procedure TestFinishDistribution;
var
  Key: TFinishSeries;
  B, L, R, M: TMapProfile;
  H: TFinishHistory;
  J: AnsiString;
begin
  B := Default(TMapProfile);
  Key := Default(TFinishSeries);
  Key.ServerId := 1;
  Key.Geometry := 73;
  CountFinish(B.ClimbFinishHistory, Key, 899, 46000);
  L := B;
  R := B;
  CountFinish(L.ClimbFinishHistory, Key, 900, 46001);
  Check('a queued mirror snapshot keeps its old finish counters', B.ClimbFinishHistory[0].Bins[1] = 0);
  CountFinish(R.ClimbFinishHistory, Key, 216000, 46002);
  Key.Checkpoints := 4;
  CountFinish(L.ClimbFinishHistory, Key, 600, 46003);
  Key.ServerId := 2;
  CountFinish(R.ClimbFinishHistory, Key, 1800, 46001);
  Merge3Map(L, B, R);
  Check('finish times merge per server and route, including exact bin boundaries',
    (Length(L.ClimbFinishHistory) = 3) and (L.ClimbFinishHistory[0].Bins[0] = 1) and
    (L.ClimbFinishHistory[0].Bins[1] = 1) and (L.ClimbFinishHistory[0].Bins[8] = 1) and
    (L.ClimbFinishHistory[1].Bins[0] = 1) and (L.ClimbFinishHistory[2].Bins[2] = 1));
  Check('finish histogram survives a binary round trip', DecodeMap(EncodeMap(L), M) and
    (FinishHistoryJSON(M.ClimbFinishHistory, 1) = FinishHistoryJSON(L.ClimbFinishHistory, 1)));
  H := MergeFinishHistory(L.ClimbFinishHistory, L.ClimbFinishHistory, M.ClimbFinishHistory);
  J := FinishHistoryJSON(H, 2);
  Check('three-way retry does not recount finishes or expose another server', (Length(H) = 3) and
    (H[0].Bins[1] = 1) and (Pos('"bins":[0,0,1,0,0,0,0,0,0]', J) > 0) and
    (Pos('"bins":[1,1', J) = 0));
  Check('a legacy map has no start date or measured zeros', DecodeMap('', M) and
    (FinishHistoryJSON(M.ClimbFinishHistory, 1) = '[]'));
end;

{ The restarted engine has no in-memory frames. Hold StateLock across the request
  and cancellation so even a fast local disk cannot publish the old result first. }
procedure TestColdReplay;
const
  Run = 3;
var
  Msg, Path, Original: AnsiString;
  Info: TZrepInfo;
  Frames: TTapeFrameArray;
  Starts, k, Marks, Markers: LongInt;
  SoldierState: TMemSoldier;
  Accepted, Reserved: Boolean;
  Deadline: Int64;

  procedure WaitResult(ExpectStart: Boolean);
  begin
    Deadline := MonoMs + 3000;
    repeat
      DrainActions;
      if ExpectStart and (ReplayStarts > Starts) then Exit;
      if not ExpectStart and Seen('cannot be read') then Exit;
      Sleep(5);
    until MonoMs >= Deadline;
  end;

begin
  MapAfter('climb_one');
  Join(1, 'Alice', 'S2001', TEAM_ALPHA);
  Join(2, 'Bob', 'S2002', TEAM_ALPHA);
  Settle;
  Path := Engine.ClimbReplayFile(Run);
  if not ReadWholeFile(Path, Original) or not ZrepDecode(Original, Info, Frames) then
  begin
    Check('cold replay fixture is readable', False);
    Exit;
  end;
  Starts := ReplayStarts;
  Console.Clear;
  EnterCriticalSection(Engine.StateLock);
  try
    Accepted := Engine.ClimbReplayStart(1, Run, REPLAY_LOOP, Msg);
    Reserved := not Engine.ClimbReplayStart(2, Run, REPLAY_LOOP, Msg);
    Engine.ClimbReplayControl(1, 'watch');
    Check('cold read reserves the viewer without starting a bot', Accepted and Reserved and
      (Engine.ClimbReplayOwner = 1) and (Engine.ClimbReplayRun = 0));
    Engine.ClimbReplayStop(1, False);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Settle;
  Check('stopping a pending replay prevents the bot from spawning', Seen('Your replay is loading') and
    (Engine.ClimbReplayOwner = 0) and (ReplayStarts = Starts));

  Console.Clear;
  EnterCriticalSection(Engine.StateLock);
  try
    Accepted := Engine.ClimbReplayStart(1, Run, REPLAY_LOOP, Msg);
    Join(1, 'Carl', 'S2003', TEAM_ALPHA);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Settle;
  Check('a new occupant cannot inherit the pending replay or its reply', Accepted and
    (Engine.ClimbReplayOwner = 0) and (ReplayStarts = Starts) and not Seen('cannot be read'));

  Console.Clear;
  EnterCriticalSection(Engine.StateLock);
  try
    Cmd(1, '!replay #3');
    MapAfter('climb_one');
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Settle;
  Check('a reload of the same map ends the old replay request', Seen('run #3') and
    (Engine.ClimbReplayOwner = 0) and (Engine.ClimbReplayRun = 0));

  { A syntactically valid file belonging to another run must not enter a cache. }
  Inc(Info.RunId);
  Check('prepare a mismatched replay in the private test directory', WriteFileAtomic(Path, ZrepEncode(Info, Frames)));
  Starts := ReplayStarts;
  Console.Clear;
  Cmd(2, '!replay #3');
  WaitResult(False);
  Check('mismatched replay releases the viewer and starts no bot', Seen('cannot be read') and
    (Engine.ClimbReplayOwner = 0) and (ReplayStarts = Starts));
  Check('restore the original replay', WriteFileAtomic(Path, Original));
  Console.Clear;
  Cmd(2, '!replay #3');
  WaitResult(True);
  Check('retry loads the restored recording and starts exactly one bot for Bob', (ReplayStarts = Starts + 1) and
    (Engine.ClimbReplayOwner = 2) and (Engine.ClimbReplayRun = Run) and (Pos('[RP] Bob', LastGhost.Text) = 1));
  Cmd(2, '!replay stop');
  Settle;

  MapAfter('climb_cp');
  Settle;
  Cmd(2, '!race pb');
  Cmd(1, '!trail wr');
  Cmd(1, '/climb_ghost on', 1);
  Settle;
  Deadline := MonoMs + 3000;
  repeat
    DrainActions;
    if (LastGhost.P3 = TRACK_WR) and (LastGhost.P1 = 1) then Break;
    Sleep(5);
  until MonoMs >= Deadline;
  Check('a cold record starts the global ghost', (LastGhost.P3 = TRACK_WR) and (LastGhost.P1 = 1));
  Soldier(SoldierState, 0, True);
  ClimbLiveSpawn(1, 90000, 100, 200);
  ClimbLiveSpawn(2, 90000, 100, 200);
  Marks := 0;
  Markers := 0;
  for k := 0 to 5 do
  begin
    ClimbLiveTick(90000 + k);
    ClimbLiveFrame(1, 90000 + k, SoldierState);
    Inc(Marks, CountMarks(MARK_TRAIL, 1, False));
    ClimbLiveFrame(2, 90000 + k, SoldierState);
    if FindMark(MARK_PB, 2) >= 0 then Inc(Markers);
  end;
  Check('a cold PB and WR trail both reach the game thread', (Markers > 0) and (Marks > 0));
end;

{ the words of the climb commands: "attempts" are the tries and "finishes" the runs that got there, a word that is left
  out is said, and a command that only asks takes nothing away }
procedure TestClimbWords;
const
  WHO: array[0..5] of AnsiString = ('Wanda', 'Wanja', 'Warda', 'Wasyl', 'Wedel', 'Wilga');
  HUD_HINT = 'Type !hud to see the running clock, your best and the record.';
var
  k, j, Id: LongInt;
  Shown: Boolean;

  procedure Ask(const Line: AnsiString);
  begin
    Settle;
    Engine.HeavyWindowMs := MonoMs - 1000;
    Console.Clear;
    Cmd(1, Line, 1);
    Settle;
  end;

  { the marked row of a list holds Name }
  function Marked(const Name: AnsiString): Boolean;
  var
    i: LongInt;
  begin
    Result := False;
    for i := 0 to Console.Count - 1 do
      if Pos('<*>', Console[i]) > 0 then
        Exit(Pos(Name, Console[i]) > 0);
  end;

  { the clock of slot 10 in this tick }
  function Clock(Tick: LongInt): Boolean;
  begin
    ShowTick(Tick);
    Result := (FindMark(MARK_HUD, 10) >= 0) or (FindMark(MARK_TIMER, 10) >= 0);
  end;

  procedure Leave(Slot: LongInt);
  var
    Ev: TZSEvent;
  begin
    ClimbLiveForget(Slot);
    Ev := NewEvent(zeLeave);
    Ev.Slot := Slot;
    Push(Ev);
  end;

begin
  Join(1, 'Alice', 'S2001', TEAM_ALPHA);
  Spawn(1);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    k := Engine.DB.FindMap('words_map', True);
    Engine.DB.Maps[k].ClimbAttempts := 24;
    Engine.DB.Maps[k].ClimbFinishes := 6;
    for k := 0 to High(WHO) do
    begin
      Id := Engine.DB.Profiles[Engine.DB.CreateProfile(WHO[k], '', 'HWW' + IntToStr(k), '10.9.8.' + IntToStr(k), 0)]^.ID;
      j := Engine.DB.Climb.Obtain(Id, CLIMB_PURE, 'words_map');
      Engine.DB.Climb[j]^.Attempts := 4;
      Engine.DB.Climb[j]^.Finishes := 1;
      Engine.DB.Climb[j]^.BestTicks := 2000 + 100 * k;
      Engine.DB.Climb[j]^.Status := CLIMB_APPROVED;
      Engine.DB.Climb.Touch(j, True);
    end;
    Engine.ClimbRescoreMap('words_map');
    Engine.Cfg.TopDisplayLinesCount := 5;
    Engine.Cfg.HudDefaultOn := False;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Ask('!climbtop pure 2');
  Check('!climbtop pure 2: the second page, as !top pure 2', Seen('Climb Ranking - PURE [Page 2/'));
  Ask('!climbtop Wilga');
  Check('!climbtop <player>: the page with the player, marked', Seen('Climb Ranking - PURE') and Marked('Wilga'));
  Ask('!climbtop save Wilga');
  Check('!climbtop save <player>: said when there are no points of that mode', Seen('Wilga has no SAVE points yet.'));
  Ask('!climbtop nobodyhere');
  Check('!climbtop with a name nobody has: no list', not Seen('Climb Ranking'));
  Ask('!cmaps Wilga');
  Check('!cmaps with a word that is no page', Seen('Usage: !cmaps [page]') and not Seen('Climb maps'));
  Ask('!unbeaten Wilga');
  Check('!unbeaten too', Seen('Usage: !unbeaten [page]'));
  Ask('!recent Wilga');
  Check('!recent too', Seen('Usage: !recent [page]') and not Seen('Recent climb bests'));
  Ask('!recent 0');
  Check('... a number is a page, 0 the first', Seen('Recent climb bests [Page 1/'));
  Ask('!coop Wilga');
  Check('!coop with a word that is no run', Seen('Usage: !coop [run number], e.g. !coop 12') and not Seen('No coop run'));
  Ask('!mytimes recent Wilga');
  Check('!mytimes recent <player>: it shows the own finishes only', Seen('(your own finishes only)'));
  Ask('!top words_map');
  Check('!top: finishes and attempts', Seen('Finished/Attempts') and Seen('1/4'));
  Ask('!mapinfo words_map');
  Check('!mapinfo: attempts to one finish', Seen('attempts to one finish, 6 players); the points use'));
  Ask('!topby climbruns');
  Check('!topby climbruns: the attempts', Seen('Attempts') and not Seen('ClimbRuns'));

  { !mode alone }
  CurTick := CurTick + 100000;
  MapAfter('words_mode');
  Spawn(1);
  Cmd(1, '!mode pure');
  Settle;
  Inc(CurTick, 1000);
  Climb(1, CL_START);
  Inc(CurTick, 200);
  Ask('!mode');
  Check('!mode alone in the first seconds of a run: the other mode', Seen('SAVE mode: !s') and
    (Engine.ClimbModeOf(1) = CLIMB_SAVE));
  Spawn(1);
  Inc(CurTick, 1000);
  Climb(1, CL_START);
  Inc(CurTick, 400);
  Ask('!mode');
  Check('... on a longer run: only what it would cost', (Engine.ClimbModeOf(1) = CLIMB_SAVE) and
    Seen('You climb in SAVE mode (your run: 0:06.667). !mode pure switches and starts over.'));
  ClimbAt(1, CL_SAVE, 640, 480);
  ClimbAt(1, CL_SAVE, 700, 480);
  Ask('!mode');
  Check('... and with saves', (Engine.ClimbModeOf(1) = CLIMB_SAVE) and
    Seen('You climb in SAVE mode (2 saves). !mode pure switches and starts over.'));
  Ask('!mode pure');
  Check('the name of the mode switches at once', Seen('PURE mode: no saves') and (Engine.ClimbModeOf(1) = CLIMB_PURE));

  { the HUD is off for a new account: the first spawn says how to see the clock }
  Console.Clear;
  Join(10, 'Newby', 'S2010', TEAM_ALPHA);
  Spawn(10);
  Settle;
  Check('the first spawn of an account without the HUD: !hud is named', Seen(HUD_HINT));
  Console.Clear;
  Spawn(10);
  Settle;
  Check('... once a visit', not Seen(HUD_HINT));
  Cmd(10, '!hud');
  Settle;
  Inc(CurTick, 1000);
  Climb(10, CL_START);
  Inc(CurTick, 400);
  Cmd(10, '!pb');
  Settle;
  Shown := Clock(CurTick);
  { the clock of a player who left does not go on for whoever gets the slot }
  Leave(10);
  Settle;
  Check('a player who left takes the clock of the run with him', Shown and not Clock(CurTick + 60));
  EnterCriticalSection(Engine.StateLock);
  Prof('S2010')^.DisplayHUD := False;
  Prof('S2010')^.ClimbFinishes := 1;
  LeaveCriticalSection(Engine.StateLock);
  Console.Clear;
  Join(10, 'Newby', 'S2010', TEAM_ALPHA);
  Spawn(10);
  Settle;
  Check('an account with a finish that has the HUD off knows of it', not Seen(HUD_HINT));
end;

{ the first minutes: an account without a finish reads what to do, everybody else what they read before; and whoever
  plays alone may stay on the map of his finish with R }
procedure TestNewcomer;
const
  HINT = 'Reach the flag at the end of the map. R = start again.';
var
  k, n: LongInt;
  Ev: TZSEvent;

  procedure Leave(Slot: LongInt);
  begin
    ClimbLiveForget(Slot);
    Ev := NewEvent(zeLeave);
    Ev.Slot := Slot;
    Push(Ev);
  end;

  procedure Finish(Slot, Ticks: LongInt);
  begin
    Console.Clear;
    LastMapChange.Kind := 0;
    Inc(CurTick, 120);
    Climb(Slot, CL_START);
    Inc(CurTick, Ticks);
    Cap(Slot);
    Settle;
  end;

  procedure Later(Ticks: LongInt);
  begin
    Inc(CurTick, Ticks);
    TickEv(False);
    Settle;
  end;

  procedure Change(const Name: AnsiString);
  var
    S: LongInt;
  begin
    Ev := NewEvent(zeMapBefore);
    Ev.S1 := Name;
    Ev.I[4] := 500;
    Push(Ev);
    Inc(CurTick, 240);
    MapAfter(Name);
    for S := 1 to MAX_PLAYERS do
      if Engine.Live[S].Active then
        Spawn(S);
    Later(60);
  end;

begin
  for k := 1 to MAX_PLAYERS do
    if Engine.Live[k].Active then
      Leave(k);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.WelcomeBroadcast := False;
    Engine.Cfg.ClimbSpawnHint := True;
    Engine.Cfg.ClimbAdvanceOnCap := True;
    Engine.Cfg.ClimbAdvanceDelay := 5;
    Engine.Cfg.ClimbAdvanceMinMap := 0;
    Engine.Cfg.MapVoteEnabled := True;
    Engine.Cfg.MapVoteBlockAfterChange := 0;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  MapList('stay_one' + #10 + 'stay_two' + #10 + 'stay_voted' + #10, 0);
  Change('stay_one');
  Console.Clear;
  Notes.Clear;
  Join(1, 'Newby', 'S2901', TEAM_ALPHA);
  Spawn(1);
  Later(60);
  Check('no finish yet: the welcome says what to do instead of the rank', Seen('1|1|Welcome Newby! ' + HINT) and
    not Seen('Climb PURE'));
  Check('no finish yet: and so does the first spawn', (Notes.IndexOf('1|1|' + HINT) >= 0) and
    (Pos('move = the clock runs', Notes.Text) = 0));
  { without Steam the account is known only after some seconds }
  Notes.Clear;
  Join(4, 'Late', '', TEAM_ALPHA);
  Spawn(4);
  Later(60);
  Check('an account not known at the first spawn: nothing yet', Notes.Count = 0);
  Ev := NewEvent(zeSteamAuth);
  Ev.Slot := 4;
  Ev.I[0] := 1;
  Push(Ev);
  Later(60);
  Spawn(4);
  Later(60);
  Check('... it comes with the welcome, once', Seen('1|4|Welcome Late! ' + HINT) and (Notes.Count = 1) and
    (Notes[0] = '4|1|' + HINT) and Seen('1|4|Type !hud to see the running clock'));
  Leave(4);
  Settle;

  Finish(1, 1500);
  Check('alone in a team: the change after a finish says how to stay', Seen('Next map in 5 s: stay_two - press R to stay'));
  { the start of the map is his again at once: a key he still holds starts the next run by itself }
  Inc(CurTick, 60);
  Climb(1, CL_START);
  Settle;
  Check('the next run alone takes no change back', not Seen('You stay on this map.'));
  Inc(CurTick, 60);
  Climb(1, CL_RESET);
  Inc(CurTick, 30);
  Climb(1, CL_RESET);
  Settle;
  n := 0;
  for k := 0 to Console.Count - 1 do
    if Pos('You stay on this map.', Console[k]) > 0 then
      Inc(n);
  Later(600);
  Check('R before the change: the player stays and reads it once', (n = 1) and (LastMapChange.Kind = 0));
  Finish(1, 1400);
  Later(300);
  Check('without R the next map comes', Seen('press R to stay') and (LastMapChange.Kind = ACT_MAP_CHANGE) and
    (LastMapChange.Text = 'stay_two') and (LastMapChange.P1 = 1));
  Climb(1, CL_RESET);
  Settle;
  Check('a change that is under way is not taken back', not Seen('You stay on this map.') and
    (Engine.MV.ChangeTarget = 'stay_two'));
  Change('stay_two');

  { a vote the only player wins during the countdown }
  Finish(1, 1300);
  Cmd(1, '!map stay_voted');
  Settle;
  Climb(1, CL_RESET);
  Later(60);
  Check('R does not take back a map that was voted for', Seen('press R to stay') and not Seen('You stay on this map.') and
    (LastMapChange.Kind = ACT_MAP_CHANGE) and (LastMapChange.Text = 'stay_voted'));
  Change('stay_voted');

  { a second player comes while the change is counted down: it is no longer his alone }
  Finish(1, 1290);
  Join(2, 'Other', 'S2902', TEAM_ALPHA);
  Spawn(2);
  Climb(1, CL_RESET);
  Settle;
  Check('with a second player R takes no change back', Seen('press R to stay') and not Seen('You stay on this map.'));
  Later(300);
  Check('and the next map comes', LastMapChange.Kind = ACT_MAP_CHANGE);
  Change('stay_one');
  Finish(1, 1280);
  Check('two in teams: the announcement as before', Seen('Next map in 5 s: ') and not Seen('press R'));
  Climb(1, CL_RESET);
  Later(300);
  Check('two in teams: R only starts again', not Seen('You stay on this map.') and (LastMapChange.Kind = ACT_MAP_CHANGE));
  Change('stay_two');

  { the maps list did not reach the library }
  EnterCriticalSection(Engine.StateLock);
  Engine.MV.ListKnown := False;
  LeaveCriticalSection(Engine.StateLock);
  Finish(1, 1270);
  Check('no next map known, two in teams: the announcement as before', Seen('The map changes in 5 s.'));
  Leave(2);
  Later(400);
  Finish(1, 1260);
  Check('no next map known, alone: how to stay', Seen('The map changes in 5 s - press R to stay'));
  EnterCriticalSection(Engine.StateLock);
  Engine.MV.ListKnown := True;
  LeaveCriticalSection(Engine.StateLock);
  Climb(1, CL_RESET);
  Join(2, 'Other', 'S2902', TEAM_ALPHA);
  Later(60);

  { the next visit of somebody with a finish, and WelcomeBroadcast }
  Leave(1);
  Settle;
  Console.Clear;
  Notes.Clear;
  Join(1, 'Newby', 'S2901', TEAM_ALPHA);
  Spawn(1);
  Later(60);
  Check('with a finish: the rank and the short hint as before', Seen('1|1|Welcome Newby! Climb PURE: #') and
    (Notes.IndexOf('1|1|move = the clock runs   R = start again') >= 0) and not Seen(HINT));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.WelcomeBroadcast := True;
  LeaveCriticalSection(Engine.StateLock);
  Console.Clear;
  Join(3, 'Rookie', 'S2903', TEAM_ALPHA);
  Later(60);
  Check('WelcomeBroadcast: the others read what they read before, the new one what to do',
    Seen('1|1|Welcome Rookie! Climb PURE: unranked.') and Seen('1|2|Welcome Rookie! Climb PURE: unranked.') and
    Seen('1|3|Welcome Rookie! ' + HINT) and not Seen('1|3|Welcome Rookie! Climb'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.WelcomeBroadcast := False;
  LeaveCriticalSection(Engine.StateLock);
end;

{ [Climb] RecordReplays = 0 beside the live picture of the website, and a server whose memory is not read }
procedure TestNoReplaysNoReads;
var
  OldPush: TClimbPush;
  OldMax, k: LongInt;
  A: PClimbTime;

  procedure Finish(Ticks: LongInt);
  begin
    Inc(CurTick, 120);
    Climb(1, CL_START);
    Inc(CurTick, Ticks);
    Cap(1);
    Settle;
    ClimbLiveTick(CurTick + 1);
  end;

  procedure Config(Replays: Boolean);
  begin
    EnterCriticalSection(Engine.StateLock);
    Engine.Cfg.ClimbRecordReplays := Replays;
    LeaveCriticalSection(Engine.StateLock);
  end;

begin
  MapAfter('tape_one');
  Spawn(1);
  Settle;
  OldPush := ClimbPush;
  OldMax := ClimbTapeMax;
  ClimbPush := @CollectLive;
  { WebLiveMotion keeps the last second of every climber }
  ClimbTapeMax := 60;
  ClimbLiveTick(CurTick);
  LiveEv := nil;
  Config(False);
  Finish(1500);
  A := TimeOf('S2901', 'tape_one');
  Check('RecordReplays = 0: the last second is no replay, nobody asks for it', (A <> nil) and (A^.BestTicks = 1500) and
    (LiveCount(CL_TAPE) = 0));
  Config(True);
  Finish(1400);
  Check('RecordReplays = 1: the run is asked for its replay', LiveCount(CL_TAPE) = 1);
  ClimbPush := OldPush;
  ClimbTapeMax := OldMax;
  LiveEv := nil;

  Inc(CurTick, 120);
  Cap(1);
  Settle;
  Check('a capture without a run', Seen('your run was not timed (it did not start after your last spawn)'));
  Bridge(0);
  Settle;
  Console.Clear;
  Cap(1);
  Settle;
  Check('without the reading of the memory: not the player''s fault', Seen('runs are not timed here') and
    not Seen('Press R') and not Seen('last spawn'));
  for k := 1 to 9 do
  begin
    Inc(CurTick, 60);
    TickEv(False);
  end;
  Settle;
  Check('... the console waits for the reading ten seconds', not Seen('They need [Bridges] MemoryReads = 1'));
  for k := 1 to 12 do
  begin
    Inc(CurTick, 60);
    TickEv(False);
  end;
  Settle;
  Check('... and says once what a climb server needs', SeenCount('They need [Bridges] MemoryReads = 1') = 1);
  Bridge(2);
  Settle;
end;

{ the replays of the runs (ReplayKeepDays) and the ghost whose bot is gone }
procedure TestReplayFiles;
var
  k, R1, R2, W1, W2, W3, W4, W5, W6, X1, X2, X3: LongInt;
  Ev: TZSEvent;
  F: TFileStream;

  procedure Leave(Slot: LongInt);
  begin
    ClimbLiveForget(Slot);
    Ev := NewEvent(zeLeave);
    Ev.Slot := Slot;
    Push(Ev);
  end;

  procedure Seconds(n: LongInt);
  var
    i: LongInt;
  begin
    for i := 1 to n do
    begin
      Inc(CurTick, 60);
      TickEv(False);
    end;
    Settle;
  end;

  { a run with its replay and its demo, Days old; Status -1 = as the review left it }
  function Finish(Slot, Ticks, Days: LongInt; Status: LongInt = -1): LongInt;
  var
    R: PClimbRunRec;
  begin
    Result := Engine.DB.Climb.NextRunId;
    Inc(CurTick, 120);
    Climb(Slot, CL_START);
    Inc(CurTick, Ticks);
    Cap(Slot);
    Settle;
    EnterCriticalSection(Engine.StateLock);
    try
      R := Engine.DB.Climb.Run(Result);
      R^.Replay := True;
      R^.Date := Now - Days;
      if Status >= 0 then
        R^.Status := Status;
      ForceDirectories(ExtractFileDir(Engine.ClimbReplayFile(Result)));
      F := TFileStream.Create(Engine.ClimbReplayFile(Result), fmCreate);
      F.Free;
      ForceDirectories(ExtractFileDir(Engine.ClimbRunDemoFile(Result)));
      F := TFileStream.Create(Engine.ClimbRunDemoFile(Result), fmCreate);
      F.Free;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
  end;

  function Kept(Id: LongInt): Boolean;
  begin
    Result := Engine.DB.Climb.Run(Id)^.Replay and FileExists(Engine.ClimbReplayFile(Id)) and
      FileExists(Engine.ClimbRunDemoFile(Id));
  end;

  function Gone(Id: LongInt): Boolean;
  begin
    Result := not Engine.DB.Climb.Run(Id)^.Replay and not FileExists(Engine.ClimbReplayFile(Id)) and
      not FileExists(Engine.ClimbRunDemoFile(Id));
  end;

  function Web(Id: LongInt; const Action: AnsiString): Boolean;
  begin
    EnterCriticalSection(Engine.StateLock);
    try
      Result := Pos('ok:', Engine.ClimbWebDecision(Id, Action, 'QA', '', '', '')) = 1;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    DrainActions;
  end;

  { how often the bot of the record was asked to join since the last look }
  function Asked: LongInt;
  var
    i: LongInt;
  begin
    Result := 0;
    for i := 0 to Console.Count - 1 do
      if Pos(Format('%d|0|[WR] ', [ACT_CLIMB_GHOST]), Console[i]) = 1 then
        Inc(Result);
    Console.Clear;
  end;

begin
  for k := 1 to MAX_PLAYERS do
    if Engine.Live[k].Active then
      Leave(k);
  Settle;
  Inc(CurTick, 300);
  MapAfter('keep_files');
  Join(1, 'Vera', 'S3201', TEAM_ALPHA);
  Join(2, 'Walt', 'S3202', TEAM_ALPHA);
  Join(3, 'Xena', 'S3203', TEAM_ALPHA);
  for k := 1 to 3 do
    Spawn(k);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.SeasonsEnabled := True;
    Engine.DB.Server.SeasonId := 700;
    Engine.DB.Server.SeasonStart := Now - 100;
    Engine.DB.Server.SeasonEnd := Now + 10;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  R1 := Finish(1, 1000, 40);
  R2 := Finish(1, 900, 40);
  W1 := Finish(2, 1200, 200);
  W2 := Finish(2, 1100, 40);
  EnterCriticalSection(Engine.StateLock);
  Engine.DB.Climb.Run(W2)^.DecidedBy := '';
  LeaveCriticalSection(Engine.StateLock);
  Check('a better run came and is rejected: the best before it still has its replay and its demo', Web(W2, 'reject') and
    (TimeOf('S3202', 'keep_files')^.BestRun = W1) and Kept(W1));
  W3 := Finish(2, 1300, 40);
  W4 := Finish(2, 1250, 40, CLIMB_PENDING);
  W5 := Finish(2, 1310, 20);
  W6 := Finish(2, 1280, 40);
  X1 := Finish(3, 1500, 40);
  X2 := Finish(3, 1450, 40, CLIMB_SUPERSEDED);
  X3 := Finish(3, 1400, 40);
  Check('the best of Xena waits', Web(X3, 'recheck') and (TimeOf('S3203', 'keep_files')^.Status = CLIMB_PENDING));
  Seconds(3);
  Check('ReplayKeepDays = 0: every run keeps its files', Kept(R1) and Kept(R2) and Kept(W1) and Kept(W2) and Kept(W3) and
    Kept(W4) and Kept(W5) and Kept(W6) and Kept(X1) and Kept(X2) and Kept(X3));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbReplayKeepDays := 30;
  LeaveCriticalSection(Engine.StateLock);
  for k := 1 to 100 do
  begin
    Seconds(1);
    if Gone(W3) then
      Break;
    Sleep(50);
  end;
  Check('ReplayKeepDays = 30: a run of 40 days nobody needs loses them, one of 20 days not', Gone(W3) and Kept(W5));
  Check('... the records of the map keep them, also a beaten one', Kept(R1) and Kept(R2));
  Check('... a best from before the season and the best of the season', Kept(W1) and Kept(W6));
  Check('... a run that waits and a rejected one', Kept(W4) and Kept(W2));
  Check('... and everything under a best that waits', Kept(X1) and Kept(X2) and Kept(X3));
  Engine.Cfg.ClimbReplayKeepDays := 0;
  Engine.Cfg.SeasonsEnabled := False;

  { ---- the bot of the record: the script says where it is (ZS_Climb_GhostTrack), 0 = it left ---- }
  Ev := NewEvent(zeClimb);
  Ev.I[0] := CL_TAPE;
  Ev.I[1] := R2;
  GiveTape(Ev, MakeFrames(900, 5000, -1, 0));
  Push(Ev);
  Settle;
  Seconds(2);
  ShowSetBotSlot(TRACK_WR, 0);
  Console.Clear;
  Cmd(1, '/climb_ghost on', 1);
  Seconds(1);
  Check('/climb_ghost on: the bot of the record is asked for', Seen('The ghost is on: a dummy bot') and (Asked = 1));
  ShowSetBotSlot(TRACK_WR, 9);
  Seconds(40);
  Check('it stands there: nothing more', Asked = 0);
  Cmd(1, '/climb_ghost on', 1);
  Seconds(1);
  Check('/climb_ghost on asks again, whatever became of the bot', Asked = 1);
  ShowSetBotSlot(TRACK_WR, 0);
  Seconds(28);
  k := Asked;
  Cmd(1, '/climb_ghost', 1);
  Settle;
  Check('kicked: not at once, and /climb_ghost says it is missing', (k = 0) and
    Seen('The ghost is on, but its bot is missing (kicked, or no free slot). It joins again by itself.'));
  Seconds(3);
  Check('... after 30 seconds it joins again', Asked = 1);
  Seconds(600);
  k := Asked;
  Cmd(1, '/climb_ghost', 1);
  Settle;
  Check(Format('no free slot for ten minutes: 5 tries in all (%d more)', [k]), (k = 4) and
    Seen('its bot cannot join (no free slot?). /climb_ghost on tries again.'));
  Console.Clear;
  Cmd(1, '/climb_ghost on', 1);
  Seconds(31);
  Check('/climb_ghost on: at once, and the tries start over', Asked = 2);
  { a while in the game: the next time it goes it has all its tries again }
  ShowSetBotSlot(TRACK_WR, 9);
  Seconds(31);
  ShowSetBotSlot(TRACK_WR, 0);
  Seconds(600);
  Check('it stood there for 30 seconds: 5 tries again', Asked = 5);
  { a flag at its start }
  Cmd(1, '/climb_ghost on', 1);
  Settle;
  FlagEv(1, FLAG_DROP, TEAM_BRAVO, 110, 310);
  FlagEv(1, FLAG_DROP, TEAM_ALPHA, 110, 310);
  Console.Clear;
  Cmd(1, '/climb_ghost', 1);
  Settle;
  Check('a flag at its start: /climb_ghost says so', Seen('The ghost is on, but waits: a flag lies at the start of the record.'));
  FlagEv(1, FLAG_DROP, TEAM_BRAVO, 110, 310);
  FlagEv(1, FLAG_DROP, TEAM_ALPHA, 110, 310);
  Console.Clear;
  Seconds(25);
  FlagEv(1, FLAG_DROP, TEAM_BRAVO, 110, 310);
  FlagEv(1, FLAG_DROP, TEAM_ALPHA, 110, 310);
  Seconds(20);
  Check('... no try while it lies there', Asked = 0);
  FlagEv(1, FLAG_RETURN, TEAM_BRAVO, 5000, 5000);
  FlagEv(1, FLAG_RETURN, TEAM_ALPHA, 5000, 5000);
  Seconds(2);
  Check('... then it joins again', Asked = 1);
  Cmd(1, '/climb_ghost off', 1);
  Seconds(60);
  Check('/climb_ghost off: it stays away', Asked = 0);
  Console.Clear;
  Ev := NewEvent(zeCommand);
  Ev.S1 := '/watch';
  Ev.I[0] := SRC_CONSOLE;
  Ev.I[1] := 1;
  Push(Ev);
  Settle;
  Check('/watch in the console', Seen('Only a player in the game watches a replay.') and not Seen('loading'));
end;

{ runs that are rejected, deleted or approved again, accounts that go: the time that counts then, the first finish of
  the map, the places, and what the runner reads }
procedure TestDecidedRuns;
var
  k, M, X, Y, Z, Rita, Sven, Timo: LongInt;
  Ev: TZSEvent;
  T, U: PClimbTime;
  R: PClimbRunRec;
  When: Double;
  F: TFileStream;
  Name: AnsiString;

  procedure Leave(Slot: LongInt);
  begin
    ClimbLiveForget(Slot);
    Ev := NewEvent(zeLeave);
    Ev.Slot := Slot;
    Push(Ev);
  end;

  procedure Later(Ticks: LongInt);
  begin
    Inc(CurTick, Ticks);
    TickEv(False);
    Settle;
  end;

  procedure Change(const Name: AnsiString);
  var
    S: LongInt;
  begin
    Inc(CurTick, 300);
    MapAfter(Name);
    for S := 1 to MAX_PLAYERS do
      if Engine.Live[S].Active then
        Spawn(S);
    Later(60);
  end;

  { the number of the run }
  function Finish(Slot, Ticks: LongInt): LongInt;
  begin
    Result := Engine.DB.Climb.NextRunId;
    Console.Clear;
    Notes.Clear;
    Inc(CurTick, 120);
    Climb(Slot, CL_START);
    Inc(CurTick, Ticks);
    Cap(Slot);
    Settle;
  end;

  { Rita throws the flag to Sven, who captures it - or captures it herself }
  function Together(Ticks: LongInt; Alone: Boolean = False): LongInt;
  begin
    Result := Engine.DB.Climb.NextRunId;
    Console.Clear;
    Inc(CurTick, 600);
    FlagEv(0, FLAG_BASE, TEAM_BRAVO, 500, 100);
    Climb(1, CL_START);
    FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 500, 100);
    Inc(CurTick, Ticks - 100);
    if not Alone then
    begin
      FlagEv(1, FLAG_THROWN, TEAM_BRAVO, 520, 60);
      Inc(CurTick, 10);
      FlagEv(2, FLAG_GRAB, TEAM_BRAVO, 530, 50);
      Dec(CurTick, 10);
    end;
    Inc(CurTick, 100);
    FlagEv(2 - Ord(Alone), FLAG_SCORE, TEAM_BRAVO, 800, -400);
    Settle;
  end;

  function Web(Id: LongInt; const Action: AnsiString; const Reason: AnsiString = ''): Boolean;
  begin
    Console.Clear;
    EnterCriticalSection(Engine.StateLock);
    try
      Result := Pos('ok:', Engine.ClimbWebDecision(Id, Action, 'QA', Reason, '', '')) = 1;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    DrainActions;
  end;

  function NoTime(T: PClimbTime): Boolean;
  begin
    Result := (T <> nil) and (T^.BestTicks = 0) and (T^.ApprovedTicks = 0) and (T^.BestRun = 0);
  end;

  function FirstOf(const Map: AnsiString): LongInt;
  begin
    Result := Engine.DB.Maps[Engine.DB.FindMap(Map, False)].ClimbFirstId;
  end;

  function FirstDate(const Map: AnsiString): Double;
  begin
    Result := Engine.DB.Maps[Engine.DB.FindMap(Map, False)].ClimbFirstTime;
  end;

  function Pioneer(const Steam: AnsiString): Boolean;
  begin
    Result := HasAchievement(Prof(Steam)^, ACH_PIONEER);
  end;

  procedure Touch(const Path: AnsiString);
  begin
    ForceDirectories(ExtractFileDir(Path));
    F := TFileStream.Create(Path, fmCreate);
    F.Free;
  end;

  procedure Announce(Level: LongInt);
  begin
    EnterCriticalSection(Engine.StateLock);
    Engine.Cfg.ClimbAnnounce := Level;
    LeaveCriticalSection(Engine.StateLock);
  end;

  function SeenCount(const Part: AnsiString): LongInt;
  var
    i: LongInt;
  begin
    Result := 0;
    for i := 0 to Console.Count - 1 do
      Inc(Result, Ord(Pos(Part, Console[i]) > 0));
  end;

  { audit.log is written by another thread }
  function InAudit(const Text: AnsiString): Boolean;
  var
    i: LongInt;
  begin
    for i := 1 to 60 do
    begin
      try
        if Pos(Text, FileText(IncludeTrailingPathDelimiter(Engine.LogDir) + 'audit.log')) > 0 then
          Exit(True);
      except
        on Exception do ;
      end;
      Sleep(50);
    end;
    Result := False;
  end;

begin
  for k := 1 to MAX_PLAYERS do
    if Engine.Live[k].Active then
      Leave(k);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbAdvanceOnCap := False;
    Engine.Cfg.ClimbReview := 0;
    Engine.Cfg.ClimbReviewSource := 2;
    Engine.Cfg.ClimbReviewImprove := 0;
    Engine.Cfg.ClimbMaxStep := 100;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Join(1, 'Rita', 'S3101', TEAM_ALPHA);
  Join(2, 'Sven', 'S3102', TEAM_ALPHA);
  Change('gone_solo');
  Rita := Prof('S3101')^.ID;
  Sven := Prof('S3102')^.ID;

  { ---- the time of a deleted run stays away ---- }
  X := Finish(1, 1000);
  Y := Finish(1, 900);
  Check('two runs, the faster one keeps the time before it', (Engine.DB.Climb.Run(X)^.Status = CLIMB_APPROVED) and
    (Engine.DB.Climb.Run(Y)^.PrevTicks = 1000));
  Check('both deleted, the oldest first: no time comes back', Web(X, 'delete') and Web(Y, 'delete') and
    NoTime(TimeOf('S3101', 'gone_solo')) and (Length(Engine.DB.Climb.Board('gone_solo', CLIMB_PURE)) = 0));
  X := Finish(1, 1000);
  Y := Finish(1, 900);
  Check('the same with the oldest rejected before', Web(X, 'reject') and Web(X, 'delete') and Web(Y, 'delete') and
    NoTime(TimeOf('S3101', 'gone_solo')));
  { a time from before the runs were kept }
  When := Now - 30;
  EnterCriticalSection(Engine.StateLock);
  try
    T := TimeOf('S3101', 'gone_solo');
    T^.BestTicks := 1200;
    T^.BestDate := When;
    T^.Status := CLIMB_APPROVED;
    T^.ApprovedTicks := 1200;
    T^.ApprovedDate := When;
    Engine.DB.Climb.Touch(Engine.DB.Climb.Find(Rita, CLIMB_PURE, 'gone_solo'), True);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  X := Finish(1, 1000);
  Y := Finish(1, 900);
  Check('an old time without a run under them does come back', (Engine.DB.Climb.Run(X)^.PrevTicks = 1200) and
    (Engine.DB.Climb.Run(Y)^.PrevTicks = 1000) and Web(X, 'delete') and
    (TimeOf('S3101', 'gone_solo')^.BestTicks = 900) and Web(Y, 'delete') and
    (TimeOf('S3101', 'gone_solo')^.BestTicks = 1200) and (TimeOf('S3101', 'gone_solo')^.ApprovedTicks = 1200) and
    SameValue(TimeOf('S3101', 'gone_solo')^.ApprovedDate, When, 1e-6) and (TimeOf('S3101', 'gone_solo')^.BestRun = 0));

  { ---- the commands of the admins that take something away ask first ---- }
  Join(3, 'Uma', 'S3109', TEAM_ALPHA);
  X := Finish(1, 1100);
  Console.Clear;
  Cmd(3, Format('/climb_delrun #%d', [X]), 1);
  Settle;
  Check('/climb_delrun without yes shows the run and deletes nothing', Seen(Format('Climb run #%d', [X])) and
    Seen('Player: Rita') and Seen(Format('/climb_delrun %d yes deletes it', [X])) and (Engine.DB.Climb.Run(X) <> nil));
  Console.Clear;
  Cmd(3, '/climb_delrun 987654', 1);
  Settle;
  Check('... no question about a run that does not exist', Seen('There is no run #987654.') and not Seen('deletes it'));
  Cmd(3, Format('/climb_delrun %d yes', [X]), 1);
  Settle;
  Check('... and with yes it goes', Seen(Format('Run #%d of Rita on gone_solo is deleted.', [X])) and
    (Engine.DB.Climb.Run(X) = nil));
  SpawnXY(3, 500, 100);
  Cmd(3, '/climb_cp add', 1);
  Cmd(3, '/climb_cp add 60', 1);
  Settle;
  Console.Clear;
  Cmd(3, '/climb_cp clear', 1);
  Settle;
  Check('/climb_cp clear without yes lists the checkpoints and keeps them', (Engine.ClimbZoneCount = 2) and
    Seen('Checkpoints of gone_solo (2)') and Seen('2: x 500, y 100, radius 60') and Seen('/climb_cp clear yes takes'));
  Cmd(3, '/climb_cp del 1', 1);
  Cmd(3, '/climb_cp clear yes', 1);
  Settle;
  Check('... with yes they go, and audit.log keeps where they were', (Engine.ClimbZoneCount = 0) and
    Seen('gone_solo has no checkpoints now.') and InAudit('checkpoints of gone_solo were 500,100,48;500,100,60') and
    InAudit('checkpoints of gone_solo were 500,100,60'));
  Console.Clear;
  Cmd(3, '/climb_cp clear', 1);
  Settle;
  Check('... none are left to ask about', Seen('gone_solo has no checkpoints now.') and not Seen('clear yes'));

  { ---- and those that change a map take its whole name ---- }
  Console.Clear;
  Cmd(3, '/climb_type gone_so broken', 1);
  Cmd(3, '/climb_tier solo 5', 1);
  Cmd(3, '/climb_ranked Gone_S on', 1);
  Cmd(3, '/climb_mintime one_so 3', 1);
  Settle;
  M := Engine.DB.FindMap('gone_solo', False);
  Check('a part of the name of a map changes none and names those it fits', (Engine.DB.Maps[M].ClimbType = 0) and
    (Engine.DB.Maps[M].ClimbTier = 0) and (Engine.DB.Maps[M].ClimbRanked = 0) and (Engine.DB.Maps[M].ClimbMinTicks = 0) and
    (SeenCount('nothing changed. Type the whole name.') = 4) and (SeenCount('Did you mean: gone_solo') = 4));
  Console.Clear;
  Cmd(3, '/climb_type gone_nowhere broken', 1);
  Cmd(3, '/climb_mintime gone_nowhere 3', 1);
  Cmd(3, '/climb_tier GONE_SOLO 5', 1);
  Cmd(3, '/climb_mintime Gone_Solo 3', 1);
  Settle;
  Check('... one that fits none is no map yet, small and big letters are the same',
    (SeenCount('No map "gone_nowhere" in the statistics yet') = 2) and (Engine.DB.Maps[M].ClimbTier = 5) and
    (Engine.DB.Maps[M].ClimbMinTicks = 180));
  Cmd(3, '/climb_tier gone_solo 0', 1);
  Cmd(3, '/climb_mintime gone_solo 0', 1);
  Settle;
  Leave(3);

  Change('gone_team');
  Cmd(1, '/climb_type gone_team coop', 1);
  Settle;
  X := Together(1000);
  Y := Together(900);
  Z := Together(800);
  Check('a squad: the middle run deleted, the last one keeps what was before it', Web(Y, 'delete') and
    (Engine.DB.Climb.Run(Z)^.Squad[0].PrevTicks = 1000) and (Engine.DB.Climb.Run(Z)^.Squad[0].PrevRun = X) and
    (Engine.DB.Climb.Run(Z)^.Squad[1].PrevTicks = 1000) and (Engine.DB.Climb.Run(Z)^.Squad[1].PrevRun = X));
  Check('every member reads of it', Seen(Format('1|1|Your run #%d on gone_team (0:15.000) was deleted by an admin - ' +
    'your COOP best is 0:13.333 now.', [Y])) and Seen(Format('1|2|Your run #%d on gone_team (0:15.000) was deleted', [Y])));
  Check('the first finish of a coop map is its capper''s', FirstOf('gone_team') = Sven);
  Y := Together(700, True);
  When := FirstDate('gone_team');
  Check('a squad: the oldest deleted, then the last: no time of it comes back', Web(X, 'delete') and
    (FirstOf('gone_team') = Sven) and (FirstDate('gone_team') = When) and Web(Z, 'delete') and
    NoTime(CoopOf('S3102', 'gone_team')) and (CoopOf('S3101', 'gone_team')^.BestTicks = 700));
  Check('... and Rita, who captured alone later, is the first', (FirstOf('gone_team') = Rita) and
    (FirstDate('gone_team') = Engine.DB.Climb.Run(Y)^.Date));
  Check('her run deleted as well: nothing is left', Web(Y, 'delete') and NoTime(CoopOf('S3101', 'gone_team')) and
    (FirstOf('gone_team') = 0));

  { ---- the first finish of a map ---- }
  Change('first_one');
  X := Finish(1, 1000);
  Y := Finish(2, 1100);
  Check('Rita is the first', (FirstOf('first_one') = Rita) and Pioneer('S3101') and not Pioneer('S3102'));
  Check('her run rejected: the next one that counts is the first', Web(X, 'reject', 'through' + #10 + ' the wall') and
    (FirstOf('first_one') = Sven) and (FirstDate('first_one') = Engine.DB.Climb.Run(Y)^.Date) and
    not Pioneer('S3101') and Pioneer('S3102'));
  Check('... she reads it with the reason, nobody else does', Seen(Format('1|1|Your run #%d on first_one (0:16.667) was ' +
    'rejected - you have no PURE time there now.', [X])) and Seen('1|1|Reason: through the wall') and not Seen('1|2|'));
  Announce(1);
  Check('approved again: she is the first again', Web(X, 'approve') and (FirstOf('first_one') = Rita) and
    (FirstDate('first_one') = Engine.DB.Climb.Run(X)^.Date) and Pioneer('S3101') and not Pioneer('S3102'));
  Check('... a record everybody hears of needs no line of its own', Seen(Format('%d|0|Approved #%d', [ACT_BROADCAST, X])) and
    not Seen('Your run'));
  Check('the second run rejected and approved again changes nothing', Web(Y, 'reject') and (FirstOf('first_one') = Rita) and
    Web(Y, 'approve') and (FirstOf('first_one') = Rita));
  Check('... an approval nobody else hears of is told to the runner', not Seen(Format('%d|0|Approved', [ACT_BROADCAST])) and
    Seen(Format('1|2|Your run #%d on first_one (0:18.333) was approved.', [Y])));
  Announce(2);
  Check('... and one everybody hears of is not told twice', Web(Y, 'reject') and Web(Y, 'approve') and
    Seen(Format('%d|0|Approved #%d', [ACT_BROADCAST, Y])) and not Seen('Your run'));
  Check('deleted: the runner reads of the deletion', Web(X, 'delete') and (FirstOf('first_one') = Sven) and
    Seen(Format('1|1|Your run #%d on first_one (0:16.667) was deleted by an admin - you have no PURE time there now.', [X])) and
    not Seen('Reason') and not Seen('was rejected'));
  Check('no run left: nobody is the first', Web(Y, 'delete') and (FirstOf('first_one') = 0) and
    (FirstDate('first_one') = 0) and not Pioneer('S3102'));
  X := Finish(1, 1050);
  Check('... and the next finish is it', (FirstOf('first_one') = Rita) and Seen('Rita is the first ever to finish first_one!'));
  Y := Finish(2, 1100);
  When := FirstDate('first_one');
  Z := Finish(1, 1000);
  Check('the first with another time that counts stays the first', Web(X, 'reject') and (FirstOf('first_one') = Rita) and
    (FirstDate('first_one') = When) and Pioneer('S3101'));

  { ---- a slower finish ---- }
  Z := Finish(1, 1300);
  Check('slower than the best and than the second: the place that stays', Seen(Format('- your best is 0:16.667 (+5.000) - ' +
    'run #%d, you stay #1 of 2.', [Z])) and (Pos('PB 0:16.667 (+5.000)  #1/2', Notes.Text) > 0));
  Check('... and the others read no place', Seen('Rita finished in 0:21.667') and not Seen('0:21.667 (#'));
  Finish(2, 1080);
  Check('a personal best with its place as before', Seen(', #2 of 2.') and Seen('Sven finished in 0:18.000 (#2)'));

  { ---- an approved run that has to wait after all ---- }
  Y := Finish(2, 1070);
  Check('returned to review: its runner reads it', Web(Y, 'recheck') and
    Seen(Format('1|2|Your run #%d on first_one (0:17.833) waits for a check: it counts, marked ?, until then.', [Y])) and
    not Seen('1|1|Your run'));
  Y := Finish(2, 1060);
  Console.Clear;
  Ev := NewEvent(zeClimb);
  Ev.I[0] := CL_TAPE;
  Ev.I[1] := Y;
  GiveTape(Ev, MakeFrames(1060, 5000, 600, 400));
  Push(Ev);
  Settle;
  Check('a jump on the tape: so does this one', (Engine.DB.Climb.Run(Y)^.Status = CLIMB_PENDING) and
    Seen(Format('1|2|Your run #%d on first_one (0:17.667) waits for a check', [Y])));
  { a folder in the place of the replay: it cannot be written, and a record without a replay waits }
  X := Finish(1, 900);
  ForceDirectories(Engine.ClimbReplayFile(X));
  Console.Clear;
  Ev.I[1] := X;
  GiveTape(Ev, MakeFrames(900, 5000, -1, 0));
  Push(Ev);
  for k := 1 to 100 do
  begin
    Later(6);
    if Engine.DB.Climb.Run(X)^.Status = CLIMB_PENDING then
      Break;
    Sleep(50);
  end;
  Check('a record whose replay cannot be written: and this one', (Engine.DB.Climb.Run(X)^.Status = CLIMB_PENDING) and
    Seen(Format('1|1|Your run #%d on first_one (0:15.000) waits for a check', [X])));
  RemoveDir(Engine.ClimbReplayFile(X));

  { ---- accounts that are merged, get another number or go ---- }
  Leave(1);
  Settle;
  Join(1, 'Timo', 'S3103', TEAM_ALPHA);
  Change('first_two');
  Timo := Prof('S3103')^.ID;
  Finish(1, 1000);
  Leave(1);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Check('the first of a map is merged into another account', FirstOf('first_two') = Timo);
    Engine.DB.MergeProfile(Engine.DB.IndexOfId(Rita), Engine.DB.IndexOfId(Timo), 1000);
    Check('... which is the first now', FirstOf('first_two') = Rita);
    Engine.DB.ChangeProfileId(Engine.DB.IndexOfId(Rita), 90001);
    Check('another number of the account: the first finishes follow', (FirstOf('first_two') = 90001) and
      (FirstOf('first_one') = 90001) and (Prof('S3101')^.ID = 90001));
    { a first finish from before the runs were kept, of an account that is gone }
    M := Engine.DB.FindMap('first_old', True);
    Engine.DB.Maps[M].ClimbFirstId := 90002;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Join(1, 'Ulla', 'S3104', TEAM_ALPHA);
  Change('first_three');
  X := Finish(1, 900);
  Finish(2, 1000);
  Leave(1);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    T := TimeOf('S3104', 'first_three');
    U := TimeOf('S3102', 'first_three');
    Check('Ulla holds the record, Sven the second place', (T^.Rank = 1) and (U^.Rank = 2) and
      (FirstOf('first_three') = Prof('S3104')^.ID));
    When := U^.Points;
    Name := Engine.ClimbRunDemoFile(X);
    Touch(Engine.ClimbReplayFile(X));
    Touch(Name);
    { as the exchange with a shared database removes an account another server deleted }
    Engine.DB.DeleteProfile(Engine.DB.IndexOfSteam('S3104'));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  for k := 1 to 40 do
  begin
    Later(60);
    if not FileExists(Name) then
      Break;
    Sleep(50);
  end;
  U := TimeOf('S3102', 'first_three');
  R := Engine.DB.Climb.Run(U^.BestRun);
  Check('her account goes: Sven has the record, its points and the first finish', (U^.Rank = 1) and (U^.Points > When) and
    (FirstOf('first_three') = Sven) and (FirstDate('first_three') = R^.Date));
  Check('... all counted again once', not Engine.DB.Climb.NeedRescore);
  Check('... and her replay and demo are deleted', not FileExists(Engine.ClimbReplayFile(X)) and not FileExists(Name));
  Check('a map without a run keeps the number', FirstOf('first_old') = 90002);
end;

procedure TestWebReviewPolicy(const Root: AnsiString);
var
  I, First, Second, Anchor, M: LongInt;
  Marks: TClimbTable;
  R: TClimbRunRec;
  function Decide(Id: LongInt; const Action, Value: AnsiString): Boolean;
  begin
    EnterCriticalSection(Engine.StateLock);
    try Result := Pos('ok:', Engine.ClimbWebDecision(Id, Action, 'policy test', '', '', Value)) = 1;
    finally LeaveCriticalSection(Engine.StateLock) end;
  end;
  function Finish(Ticks: LongInt; Expected: LongInt): LongInt;
  begin
    Result := Engine.DB.Climb.NextRunId;
    Inc(CurTick, 180);
    Spawn(1); Climb(1, CL_START); Inc(CurTick,Ticks); Cap(1); Settle;
    Check(Format('policy %s at %d ticks, status %d', [Engine.ClimbReviewPolicy,Ticks,Expected]),
      (Engine.DB.Climb.Run(Result) <> nil) and (Engine.DB.Climb.Run(Result)^.Status = Expected));
  end;
  function SeedSquad(Ticks, A, B: LongInt): LongInt;
  begin
    ClearClimbRun(R);
    R.Mode := CLIMB_COOP; R.MapName := 'team_ref'; R.AccountId := A;
    R.Ticks := Ticks; R.DecidedBy := 'admin'; R.DecidedDate := Now; R.Status := CLIMB_APPROVED;
    SetLength(R.Squad,2); R.Squad[0].AccountId := A; R.Squad[1].AccountId := B;
    Result := Marks.AddRun(R);
  end;
  procedure CoopFinish(Ticks, Expected: LongInt);
  var Id: LongInt;
  begin
    Id := Engine.DB.Climb.NextRunId;
    Inc(CurTick,180);
    Spawn(1); FlagEv(0,FLAG_BASE,TEAM_BRAVO,500,100); Climb(1,CL_START);
    FlagEv(1,FLAG_GRAB,TEAM_BRAVO,500,100);
    Inc(CurTick,Ticks); FlagEv(1,FLAG_SCORE,TEAM_BRAVO,800,-400); Settle;
    Check('COOP policy at '+IntToStr(Ticks)+' ticks', (Engine.DB.Climb.Run(Id) <> nil) and
      (Engine.DB.Climb.Run(Id)^.Mode = CLIMB_COOP) and (Engine.DB.Climb.Run(Id)^.Status = Expected));
  end;
begin
  MapAfter('review_policy'); Join(1,'Alice','S2001',TEAM_ALPHA); Settle;
  Engine.Cfg.ClimbReviewSource := 0;
  Check('game-only source rejects a web policy',not Decide(0,'policy','manual:0'));
  Engine.Cfg.ClimbReviewSource := 2;
  Check('enable explicit manual policy',Decide(0,'policy','manual:0'));
  First := Finish(3300,CLIMB_PENDING);
  Second := Finish(3000,CLIMB_PENDING);
  Check('later PB does not remove a pending manual finish',Engine.DB.Climb.Run(First)^.Status=CLIMB_PENDING);
  Check('no run or map target on policy rows', not Decide(Second,'policy','top1:180'));
  Check('invalid or out-of-range values preserve the old policy',
    not Decide(0,'policy','top1:1e2') and not Decide(0,'policy','top4:0') and
    not Decide(0,'policy','top1:5184001') and not Decide(0,'policy','manual:25') and (Engine.ClimbReviewPolicy='manual'));
  Check('Top 1 can be applied twice', Decide(0,'policy','top1:180') and Decide(0,'policy','top1:180'));
  Finish(4000,CLIMB_PENDING);
  Check('manually approve the 50 second anchor', Decide(Second,'approve',''));
  Finish(2700,CLIMB_PENDING); Finish(2940,CLIMB_PENDING); Finish(3000,CLIMB_PENDING);
  Finish(3120,CLIMB_PENDING); Finish(3180,CLIMB_PENDING); Finish(3181,CLIMB_APPROVED); Finish(3300,CLIMB_APPROVED);
  M := Engine.DB.FindMap('review_policy',False);
  Engine.DB.Maps[M].ClimbMinTicks := 3500;
  I := Finish(3300,CLIMB_PENDING);
  Check('manual map minimum overrides automatic acceptance',Engine.DB.Climb.Run(I)^.Flags and CRF_TOO_FAST <> 0);
  Check('Top 3 setting',Decide(0,'policy','top3:180'));
  Finish(3800,CLIMB_PENDING);
  MapAfter('policy_coop'); Settle; Cmd(1,'/climb_type policy_coop coop',1); Settle;
  Check('zero protection is valid',Decide(0,'policy','top1:0'));
  Anchor := Engine.DB.Climb.NextRunId;
  CoopFinish(1200,CLIMB_PENDING);
  Check('approve COOP anchor',Decide(Anchor,'approve',''));
  CoopFinish(1200,CLIMB_PENDING); CoopFinish(1201,CLIMB_APPROVED);
  Marks := TClimbTable.Create;
  try
    SeedSquad(2000,11,12); SeedSquad(1500,12,11); SeedSquad(1750,11,13);
    Check('reversed squad is one place',Marks.ReviewedRankTicks('team_ref',CLIMB_COOP,3)=0);
    I := SeedSquad(1600,12,13);
    Check('Top 3 uses three distinct squads',Marks.ReviewedRankTicks('team_ref',CLIMB_COOP,3)=1750);
    Marks.RemoveRun(I);
    Check('removing a reference invalidates the board',Marks.ReviewedRankTicks('team_ref',CLIMB_COOP,3)=0);
  finally Marks.Free end;
  Check('save policy before restart',Decide(0,'policy','top3:1'));
  Engine.Free;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Pushed := 0; Engine.Start;
  Check('server restart reloads policy and protection',WaitReady and (Engine.ClimbReviewPolicy='top3') and
    (Engine.ClimbProtectionTicks=1));
  Bridge(2);
  Engine.Cfg.ClimbReviewSource := 2;
  Check('return to settings.ini policy',Decide(0,'policy','legacy:0') and (Engine.ClimbReviewPolicy='legacy'));
end;

{ a server that saves nothing (here: a typo in [MySQL]) forgets with the restart what it plays and deletes now, so
  every file stays as it is. The same day on a server that saves shows that there was something to do }
procedure TestNothingSaved(const Root: AnsiString);
const
  OLD_DEMO = '2026-01-02_10-00-00_old_map.sdm';
var
  Before, After: TStringList;
  Gone, Mine: LongInt;
  Replay: AnsiString;

  { every file of the server but its logs, the settings and the lock: size and time }
  procedure Files(const Dir: AnsiString; Into: TStrings);
  var
    SR: TSearchRec;
  begin
    if FindFirst(Dir + '*', faAnyFile, SR) = 0 then
    try
      repeat
        if (SR.Name = '.') or (SR.Name = '..') or (SR.Name = 'logs') or (SR.Name = 'script') or (SR.Name = 'zitrostats.lock') then
          Continue;
        if (SR.Attr and faDirectory) <> 0 then
          Files(Dir + SR.Name + PathDelim, Into)
        else
          Into.Add(Format('%s %d %d', [Dir + SR.Name, SR.Size, SR.Time]));
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
  end;

  procedure Day(const Store: AnsiString);
  var
    Ev: TZSEvent;
    k: LongInt;
    T0: Int64;
  begin
    WriteFileAtomic(Root + PathDelim + 'script' + PathDelim + 'settings.ini', '[MySQL]'#10'Engine = ' + Store +
      #10'[Climb]'#10'Enabled = 1'#10'LinkServerDemos = 1'#10'DemoKeepDays = 1'#10'[Ranking]'#10'MinHumansForStats = 1'#10, False);
    Engine := TZSEngine.Create(Root + PathDelim + 'script');
    Pushed := 0;
    Engine.Start;
    WaitReady;
    Bridge(2);
    CurTick := 200000;
    MapAfter('quiet_one');
    Join(1, 'Vera', 'S3201', TEAM_ALPHA);
    Spawn(1);
    Settle;
    Gone := 0;
    for k := 1 to Engine.DB.Climb.NextRunId - 1 do
      if (Engine.DB.Climb.Run(k) <> nil) and FileExists(Engine.ClimbReplayFile(k)) then
        Gone := k;
    Replay := Engine.ClimbReplayFile(Gone);
    Ev := NewEvent(zeCommand);
    Ev.S1 := Format('/climb_delrun %d yes', [Gone]);
    Ev.I[0] := SRC_CONSOLE;
    Ev.I[1] := 1;
    Push(Ev);
    Inc(CurTick, 100);
    Climb(1, CL_START);
    Inc(CurTick, 900);
    Cap(1);
    Settle;
    Mine := Engine.DB.Climb.NextRunId - 1;
    Ev := NewEvent(zeClimb);
    Ev.I[0] := CL_TAPE;
    Ev.I[1] := Mine;
    GiveTape(Ev, MakeFrames(900, CurTick - 900, -1, 0));
    Push(Ev);
    MapAfter('quiet_two');
    Settle;
    T0 := MonoMs;
    while not Engine.IO.Idle and (MonoMs - T0 < 10000) do
      Sleep(5);
  end;

begin
  Before := TStringList.Create;
  After := TStringList.Create;
  try
    ForceDirectories(Root + PathDelim + 'demos');
    WriteFileAtomic(Root + PathDelim + 'demos' + PathDelim + OLD_DEMO, 'demo', False);
    FileSetDate(Root + PathDelim + 'demos' + PathDelim + OLD_DEMO, DateTimeToFileDate(Now - 40));
    Files(Root + PathDelim, Before);
    Day('mysqll');
    Check('nothing is saved: a run is played and one is deleted all the same', Engine.IsReadOnly and (Gone > 0) and
      (Engine.DB.Climb.Run(Gone) = nil) and (Engine.DB.Climb.Run(Mine) <> nil) and not Engine.DB.Climb.Run(Mine)^.Replay);
    Engine.Free;
    Files(Root + PathDelim, After);
    Check('... and every file is as it was', (Before.Count > 5) and (After.Text = Before.Text));
    if After.Text <> Before.Text then
      WriteLn('       before:', LineEnding, Before.Text, '       after:', LineEnding, After.Text);
    Day('local');
    Check('on a server that saves the replay of the deleted run and the old demo go, the new replay comes',
      not Engine.IsReadOnly and (Engine.DB.Climb.Run(Gone) = nil) and not FileExists(Replay) and
      not FileExists(Root + PathDelim + 'demos' + PathDelim + OLD_DEMO) and FileExists(Engine.ClimbReplayFile(Mine)));
    Engine.Free;
  finally
    Before.Free;
    After.Free;
  end;
end;

{ 7.9.0, the review of the fixes of the audit of the commands: the record of today in the daily history of the server
  (zero when there is none yet) and the activity of all hours }
function TodayStat: TDailyStat;
var
  n: LongInt;
begin
  FillChar(Result, SizeOf(Result), 0);
  n := Length(Engine.DB.Server.Daily);
  if (n > 0) and (Engine.DB.Server.Daily[n - 1].Day = DayKey(Now)) then
    Result := Engine.DB.Server.Daily[n - 1];
end;

function ActivitySum: Int64;
var
  h: LongInt;
begin
  Result := 0;
  for h := 0 to 23 do
    Inc(Result, Engine.DB.Server.HourlyActivity[h]);
end;

{ the events pushed are handled and their answers drained (the answers of a command are out before it counts as
  handled), without the pause of Settle }
procedure Answered;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while (Engine.Processed < Pushed) and (MonoMs - T0 < 20000) do
    Sleep(1);
  DrainActions;
end;

{ an admin's / command from the game console (SRC_COMMAND), as /bal, /mix and /balinfo come }
procedure AdminCmd(Slot: LongInt; const Text: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := SRC_COMMAND;
  Ev.I[1] := 1;
  Push(Ev);
end;

{ the only answer to Slot since Colored was cleared, as colour|text; '' when there was not exactly one }
function OneLine(Slot: LongInt): AnsiString;
var
  j, n: LongInt;
  Prefix: AnsiString;
begin
  Result := '';
  n := 0;
  Prefix := IntToStr(Slot) + '|';
  for j := 0 to Colored.Count - 1 do
    if Pos(Prefix, Colored[j]) = 1 then
    begin
      Inc(n);
      Result := Copy(Colored[j], Length(Prefix) + 1, MaxInt);
    end;
  if n <> 1 then
    Result := '';
end;

{ 7.9.0 (audit CMD-06, review PP-06): a second of a climb server that does not count combat - the activity and the play
  time of the day grow by the players in the game, each of them is a player of the day once (the new accounts new
  players), their periods of combat stay as they are, and below MinHumansForStats nothing counts }
procedure CheckClimbSeconds;
var
  Humans, Fresh, Joined, F0, N0, Day0, Keep, Marked, Periods0, Periods1: LongInt;
  Act0, Act1: Int64;
  D0, D1: TDailyStat;

  { the players in the game with an account: how many the climb counted today (ClimbDayKey), how many its combat
    did not (Fresh, the new accounts among them Joined), the sum of the days of their periods of combat (Period[0], the
    day); Clear: as at the first second of the day, none counted by the climb yet }
  procedure Players(Clear: Boolean; out Counted, Periods: LongInt);
  var
    S, Idx: LongInt;
    P: PPlayerProfile;
  begin
    Counted := 0;
    Periods := 0;
    Fresh := 0;
    Joined := 0;
    for S := 1 to MAX_PLAYERS do
      if Engine.Live[S].Active and Engine.Live[S].Human and (Engine.Live[S].Team <> TEAM_SPEC) then
      begin
        Idx := Engine.Identity.StatsIndex(S);
        if not Engine.DB.Valid(Idx) then
          Continue;
        P := Engine.DB.Profiles[Idx];
        if Clear then
          P^.ClimbDayKey := 0;
        if P^.ClimbDayKey = Day0 then
          Inc(Counted);
        if P^.Period[0].Key <> Day0 then
        begin
          Inc(Fresh);
          if P^.RegisterTime >= Trunc(Now) then
            Inc(Joined);
        end;
        Inc(Periods, P^.Period[0].Key);
      end;
  end;

begin
  EnterCriticalSection(Engine.StateLock);
  try
    Day0 := DayKey(Now);
    Humans := Engine.HumansPlaying;
    Players(True, Marked, Periods0);
    F0 := Fresh;
    N0 := Joined;
    Act0 := ActivitySum;
    D0 := TodayStat;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  TickEv(False);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Act1 := ActivitySum;
    D1 := TodayStat;
    Players(False, Marked, Periods1);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check(Format('7.9.0 CMD-06: a second of %d climbers - the activity and the play time of the day grow by them (%d, %d)',
    [Humans, Act1 - Act0, D1.PlaySeconds - D0.PlaySeconds]), (DayKey(Now) <> Day0) or ((Humans >= 2) and
    (Act1 - Act0 = Humans) and (D1.PlaySeconds - D0.PlaySeconds = Humans)));
  Check(Format('7.9.0 PP-06: and they are the players of the day, %d of them new (%d, %d), counted by the climb (%d), ' +
    'their periods of combat untouched', [F0, N0, D1.Uniques - D0.Uniques, D1.NewPlayers - D0.NewPlayers, Marked]),
    (DayKey(Now) <> Day0) or ((F0 > 0) and (N0 > 0) and (D1.Uniques - D0.Uniques = F0) and
    (D1.NewPlayers - D0.NewPlayers = N0) and (Marked = Humans) and (Periods1 = Periods0)));
  EnterCriticalSection(Engine.StateLock);
  try
    Act0 := ActivitySum;
    D0 := TodayStat;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  TickEv(False);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Act1 := ActivitySum;
    D1 := TodayStat;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('7.9.0 PP-06: the next second counts its play time again, not its players', (DayKey(Now) <> Day0) or
    ((Act1 - Act0 = Humans) and (D1.PlaySeconds - D0.PlaySeconds = Humans) and (D1.Uniques = D0.Uniques) and
    (D1.NewPlayers = D0.NewPlayers)));
  EnterCriticalSection(Engine.StateLock);
  try
    Keep := Engine.Cfg.MinHumansForStats;
    Engine.Cfg.MinHumansForStats := Humans + 1;
    Players(True, Marked, Periods0);
    Act0 := ActivitySum;
    D0 := TodayStat;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  TickEv(False);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Act1 := ActivitySum;
    D1 := TodayStat;
    Players(False, Marked, Periods1);
    Engine.Cfg.MinHumansForStats := Keep;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('7.9.0 CMD-06: below MinHumansForStats a second counts nothing - no activity, no play time, no player of the day',
    (DayKey(Now) <> Day0) or ((Act1 = Act0) and (D1.PlaySeconds = D0.PlaySeconds) and (D1.Uniques = D0.Uniques) and
    (Marked = 0)));
end;

{ 7.9.0 (audit CMD-12, review PP-02): on a climb server that does not count combat every name of the lists and the cards
  of combat answers one line - one missing from COMBAT_ONLY_COMMANDS shows its card of zeros instead; (audit CMD-07,
  CMD-26, review PP-03) every command of the team balance says one line in the same words and colour, also with
  CountCombatStats = 1 (the admin commands /bal, /mix and /swap with the [Balance] of their other answers) }
procedure TestAudit790Combat;
const
  COMBAT_NAMES: array[0..83] of AnsiString = (
    'rambo', 'ramboi', 'spree', 'spreei', 'pointmatch', 'pm', 'heatmap', 'heat', 'playerheatmap', 'playerheatmapi',
    'mapplayerstats', 'mapplayerstatsi', 'mapplayerotherstats', 'mapplayerotherstatsi', 'mapplayerweapstats',
    'mapplayerweapstatsi', 'mapplayerwepstats', 'mapplayerwepstatsi', 'mapplayerrivals', 'mapplayerrivalsi',
    'mapplayermatchup', 'mapplayermatchupi', 'mapplayermatrix', 'mapplayermatrixi', 'playermaps', 'playermapsi',
    'rivals', 'rivalsi', 'versus', 'versusi', 'playermatchup', 'playermatchupi', 'playermatrix', 'playermatrixi',
    'maprivals', 'mapmatchup', 'mapmatrix', 'mapweapstats', 'mapweapsstats', 'mapwepstats', 'mapwepsstats', 'mapwep',
    'mapweapon', 'mapweap', 'allweapons', 'weapons', 'allweaponsi', 'weaponsi', 'allweaponsby', 'weaponsby',
    'allweaponsbyi', 'weaponsbyi', 'wep', 'weap', 'weapon', 'wepi', 'weapi', 'weaponi', 'serverweapons',
    'serverweps', 'serverweaps', 'srvweapons', 'srvweps', 'srvweaps', 'serverweaponsby', 'serverwepsby',
    'serverweapsby', 'srvweaponsby', 'srvwepsby', 'srvweapsby', 'serverwep', 'serverweapon', 'serverweap', 'srvwep',
    'srvweap', 'matchup', 'matchups', 'matrix', 'topweapons', 'topweps', 'topweaps', 'topweaponsby', 'topwepsby',
    'topweapsby');
  BALANCE_CMDS: array[0..5] of AnsiString = ('!bal', '!teams', '/bal', '/mix', '/swap Alice Bob', '/balinfo');
  REFUSAL = 'This server counts climbing, not fights: !zitro lists the climb commands.';
var
  k, Pass, Slot: LongInt;
  Wrong, Unknown, Want: AnsiString;
begin
  Wrong := '';
  Unknown := '';
  for k := 0 to High(COMBAT_NAMES) do
  begin
    if not IsZitroCommandFrom('!' + COMBAT_NAMES[k], SRC_CHAT) then
      Unknown := Unknown + ' ' + COMBAT_NAMES[k];
    Colored.Clear;
    Cmd(2, '!' + COMBAT_NAMES[k]);
    Answered;
    if OneLine(2) <> Format('%d|%s', [CLR_HINT, REFUSAL]) then
      Wrong := Wrong + ' ' + COMBAT_NAMES[k];
    { [Commands] CommandsPerSecond = 50 here }
    Sleep(25);
  end;
  Check(Format('7.9.0 CMD-12: each of the %d names of the cards of combat answers one line%s',
    [Length(COMBAT_NAMES), Wrong]), Wrong = '');
  Check('7.9.0 CMD-12: and each of them is a command of the players' + Unknown, Unknown = '');
  for Pass := 0 to 1 do
  begin
    EnterCriticalSection(Engine.StateLock);
    Engine.Cfg.ClimbCountCombat := Pass = 1;
    LeaveCriticalSection(Engine.StateLock);
    Wrong := '';
    for k := 0 to High(BALANCE_CMDS) do
    begin
      Colored.Clear;
      Want := CLIMB_NO_BALANCE;
      if BALANCE_CMDS[k][1] = '!' then
      begin
        Slot := 2;
        Cmd(Slot, BALANCE_CMDS[k]);
      end
      else
      begin
        Slot := 1;
        if BALANCE_CMDS[k] <> '/balinfo' then
          Want := '[Balance] ' + Want;
        AdminCmd(Slot, BALANCE_CMDS[k]);
      end;
      Answered;
      if OneLine(Slot) <> Format('%d|%s', [CLR_WARN, Want]) then
        Wrong := Wrong + ' ' + BALANCE_CMDS[k];
      Sleep(25);
    end;
    Check(Format('7.9.0 CMD-07/26 (CountCombatStats = %d): every command of the team balance says one line, the ' +
      'same%s', [Pass, Wrong]), Wrong = '');
  end;
  Console.Clear;
  Colored.Clear;
  Cmd(2, '!rambo');
  Answered;
  Check('7.9.0 CMD-12: with CountCombatStats = 1 the cards of combat are back',
    (Colored.Count > 0) and not Seen('This server counts climbing'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbCountCombat := False;
  LeaveCriticalSection(Engine.StateLock);
end;

{ 7.9.0 (review U-02): every "i" command takes the place of the ranking !toppoints and !topi show - the PURE climb ranking
  (Bob first) with CountCombatStats = 0, the ranking of the points of combat (Dave first here) with 1; past its end that
  ranking says its size }
procedure TestAudit790Positions;
const
  POS_CMDS: array[0..4] of AnsiString = ('!statsi 1', '!statusi 1', '!ranki 1', '!sessioni 1', '!achi 1');
  HEADS: array[0..4] of AnsiString = ('Climb: ', '[ Status: ', 'Climb rank: ', 'Session Stats: ', 'Achievements of ');
var
  k, Pass, DIdx, Keep, PureFirst, CombatFirst: LongInt;
  Names: array[0..1] of AnsiString;
  Wrong: AnsiString;
  V: Double;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    DIdx := Engine.DB.IndexOfSteam('S2004');
    Keep := Engine.DB.Profiles[DIdx]^.Points;
    Engine.DB.Profiles[DIdx]^.Points := 1000000;
    Engine.DB.RefreshRanks(DIdx);
    CombatFirst := Engine.DB.Ranks[RANK_POINTS].At(1);
    PureFirst := -1;
    for k := 0 to Engine.DB.ProfileCount - 1 do
      if Engine.DB.Valid(k) and (Engine.ClimbAccountRank(Engine.DB.Profiles[k]^.ID, CLIMB_PURE, V) = 1) then
        PureFirst := k;
    Names[0] := '?';
    Names[1] := '?';
    if Engine.DB.Valid(PureFirst) then
      Names[0] := Engine.DB.Profiles[PureFirst]^.ActiveName;
    if Engine.DB.Valid(CombatFirst) then
      Names[1] := Engine.DB.Profiles[CombatFirst]^.ActiveName;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  for Pass := 0 to 1 do
  begin
    EnterCriticalSection(Engine.StateLock);
    Engine.Cfg.ClimbCountCombat := Pass = 1;
    LeaveCriticalSection(Engine.StateLock);
    Wrong := '';
    Sleep(1100);
    for k := 0 to High(POS_CMDS) do
    begin
      { an admin opens four lists a second }
      if k = 3 then
        Sleep(1100);
      Console.Clear;
      Cmd(3, POS_CMDS[k], 1);
      Settle;
      if not Seen(HEADS[k] + Names[Pass]) then
        Wrong := Wrong + ' ' + POS_CMDS[k];
    end;
    Check(Format('7.9.0 U-02 (CountCombatStats = %d): every "i" command takes place 1 of the ranking of !toppoints: %s%s',
      [Pass, Names[Pass], Wrong]), (Names[0] <> Names[1]) and (Wrong = ''));
  end;
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!statusi 999', 1);
  Settle;
  Check('7.9.0 PP-07: past the end with CountCombatStats = 1, the size of the ranking of the points',
    Seen('The ranking has ') and Seen(' places.') and not Seen('PURE'));
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbCountCombat := False;
    Engine.DB.Profiles[DIdx]^.Points := Keep;
    Engine.DB.RefreshRanks(DIdx);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Console.Clear;
  Cmd(3, '!statusi 999', 1);
  Settle;
  Check('7.9.0 PP-07: and with CountCombatStats = 0 the size of the PURE ranking',
    Seen('The PURE climb ranking has ') and Seen(' places.'));
end;

{ the commands of a climb server that does not count combat: the climb ranking and the numbers of climbing (Alice, Bob,
  Carl and Dave are on the server; Dave has a SAVE record only) }
procedure TestAudit790Commands;
begin
  Console.Clear;
  Cmd(4, '!mode save');
  Cmd(4, '!rank');
  Settle;
  Check('7.9.0 CMD-01: !rank is the place of PURE, the place of the mode climbed in beside it',
    Seen('Climb PURE: unranked') and Seen('SAVE: #1, 3.0 points') and not Seen('Climb SAVE:'));
  Console.Clear;
  Cmd(4, '!mode');
  Cmd(4, '!rank');
  Settle;
  Check('7.9.0 CMD-01: in PURE mode the PURE place alone', Seen('Climb PURE: unranked') and not Seen('SAVE: #'));
  Console.Clear;
  Sleep(1100);
  Cmd(4, '!climb', 1);
  Settle;
  Check('7.9.0 CMD-09: !climb counts the maps and the records of every mode, as the profile on the website',
    Seen('Maps finished: 1 of 1 tried') and Seen('Map records: 1') and Seen('Top 3 places: 1'));
  Console.Clear;
  Sleep(1100);
  Cmd(4, '!status', 1);
  Settle;
  Check('7.9.0 CMD-10: !status shows the time climbed, no play time and no protection',
    Seen('Climbed: ') and not Seen('Play: ') and not Seen('Protect:'));
  Console.Clear;
  Sleep(1100);
  Cmd(2, '!achlist', 1);
  Settle;
  Check('7.9.0 CMD-11: !achlist lists the climb achievements, not 57 with 50 out of reach',
    Seen('Summit') and not Seen('First Blood') and not Seen('/57'));
  Console.Clear;
  Cmd(2, '!rambo');
  Cmd(2, '!matchup');
  Cmd(2, '!bal');
  Settle;
  Check('7.9.0 CMD-12: the cards of combat say that the server counts climbing',
    Seen('This server counts climbing, not fights') and Seen('No team balance on a climb server') and
    not Seen('Rambomatch Stats') and not Seen('Weapon Matchups'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topo', 1);
  Settle;
  Sleep(1100);
  Cmd(3, '!topskill', 1);
  Settle;
  Check('7.9.0 CMD-03: !topo by the climb points with the place on !climbtop, no skill ranking',
    Seen('Online Climb Ranking') and Seen('Sorted by climb points (PURE)') and
    Seen('No skill ranking on a climb server'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topby climbpoints', 1);
  Settle;
  Check('7.9.0 CMD-13: !topby climbpoints - the columns of !climbtop, nobody without climb points',
    Seen('Maps    Records') and not Seen('Rating') and not Seen('Dave'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topby kills', 1);
  Settle;
  Check('!topby kills where only climbing counts: no list of zeros',
    Seen('This server counts climbing: !topby climbpoints, !climbtop.') and not Seen('Top by'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topby achievements;kills', 1);
  Settle;
  Check('... what an account has there without a fight is listed', Seen('Top by Achiev > Kills') and Seen('1    Bob'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topby badges', 1);
  Settle;
  Check('... without the accounts that have none of it', Seen('Nobody has any yet.'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topby ach', 1);
  Settle;
  Check('... next to the columns of !climbtop', Seen('ClimbPts') and Seen('Maps    Records') and not Seen('Rating'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topby help', 1);
  Settle;
  Check('... and the help names what there is', Seen('[Climb] climbpoints') and Seen('achievements, badges') and
    not Seen('[Core & Rating]') and not Seen('[Weapons]'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!topday', 1);
  Settle;
  Check('7.9.0 CMD-05: !topday on a climb server: the climbers of the day',
    (Seen('Top Climbers Today') or Seen('No approved climb run today yet')) and not Seen('Nobody has played today'));
  CheckClimbSeconds;
  TestAudit790Combat;
  TestAudit790Positions;
end;

{ 7.9.0, the audit of the commands (CMD-02, CMD-28): one order of the climb rankings, the website's - the points to a
  millionth, then the records, then the lower account number - and the places 1, 2, 3 in it everywhere }
procedure TestAudit790Order;
var
  PF, PG: PPlayerProfile;
  RF, RG, k, n, R: LongInt;
  VF, VG, V: Double;
  Used: array of Boolean;
  Places, Ok: Boolean;
  Seq, SeqG: AnsiString;

  procedure PutPure(Id: LongInt; const Map: AnsiString; Ticks: LongInt);
  var
    j: LongInt;
  begin
    j := Engine.DB.Climb.Obtain(Id, CLIMB_PURE, Map);
    Engine.DB.Climb[j]^.Attempts := 1;
    Engine.DB.Climb[j]^.Finishes := 1;
    Engine.DB.Climb[j]^.BestTicks := Ticks;
    Engine.DB.Climb[j]^.Status := CLIMB_APPROVED;
    Engine.DB.Climb.Touch(j, True);
  end;

  { the row !topi marks <*> holds Name }
  function MarkedRow(const Name: AnsiString): Boolean;
  var
    j: LongInt;
  begin
    Result := False;
    for j := 0 to Console.Count - 1 do
      if Pos('<*>', Console[j]) > 0 then
        Exit(Pos(Name, Console[j]) > 0);
  end;

  { the places of the rows of !topo to slot 8 in their order ("#n", "-" for none): rising, the rows without one last,
    Frank at RF and Gina at RG, in the order of these places }
  function TopoOrder(out Cells: AnsiString): Boolean;
  var
    j, Row, Place, Last, RowF, RowG: LongInt;
    W: TStringArray;
    Prefix: AnsiString;
    NoPlace: Boolean;
  begin
    Result := True;
    Cells := '';
    Prefix := Format('%d|8|', [ACT_CONSOLE]);
    Row := 0;
    Last := 0;
    RowF := 0;
    RowG := 0;
    NoPlace := False;
    for j := 0 to Console.Count - 1 do
    begin
      if Pos(Prefix, Console[j]) <> 1 then
        Continue;
      W := SplitWords(Copy(Console[j], Length(Prefix) + 1, MaxInt));
      if (Length(W) < 7) or (W[0] <> IntToStr(Row + 1)) then
        Continue;
      Inc(Row);
      Cells := Cells + W[3] + ' ';
      if W[3] = '-' then
        Place := 0
      else if Copy(W[3], 1, 1) = '#' then
        Place := StrToIntDef(Copy(W[3], 2, MaxInt), -1)
      else
        Place := -1;
      if (Place < 0) or ((Place > 0) and (NoPlace or (Place <= Last))) then
        Result := False;
      if Place = 0 then
        NoPlace := True
      else
        Last := Place;
      if W[1] = 'Frank' then
      begin
        RowF := Row;
        Result := Result and (Place = RF);
      end;
      if W[1] = 'Gina' then
      begin
        RowG := Row;
        Result := Result and (Place = RG);
      end;
    end;
    Cells := Trim(Cells);
    Result := Result and (RowF > 0) and (RowG > 0) and ((RowF < RowG) = (RF < RG));
  end;

  { the Place of the first row of !zs_search to slot 8 when it is Name's }
  function SearchPlace(const Name: AnsiString): AnsiString;
  var
    j: LongInt;
    W: TStringArray;
    Prefix: AnsiString;
  begin
    Result := '?';
    Prefix := Format('%d|8|', [ACT_CONSOLE]);
    for j := 0 to Console.Count - 1 do
      if Pos(Prefix, Console[j]) = 1 then
      begin
        W := SplitWords(Copy(Console[j], Length(Prefix) + 1, MaxInt));
        if (Length(W) >= 4) and (W[0] = '1') and (W[1] = Name) then
          Exit(W[3]);
      end;
  end;

begin
  Check('7.9.0 CMD-28: climb points compared to a millionth, as the website''s ROUND(SUM(points), 6)',
    (ClimbPointsKey(10.0) = ClimbPointsKey(10.0 + 1E-9)) and (ClimbPointsKey(10.0) < ClimbPointsKey(10.00001)) and
    (ClimbPointsKey(0) = 0) and (ClimbPointsKey(-2.5) = 0));
  Check('7.9.0 CMD-02: the order of the climb rankings - the points, the records, the lower account number',
    ClimbBefore(ClimbPointsKey(10.1), 0, 9, ClimbPointsKey(10.0), 5, 1) and
    ClimbBefore(ClimbPointsKey(10.0), 2, 9, ClimbPointsKey(10.0), 1, 1) and
    ClimbBefore(ClimbPointsKey(10.0), 1, 1, ClimbPointsKey(10.0 + 1E-9), 1, 4) and
    not ClimbBefore(ClimbPointsKey(10.0), 1, 4, ClimbPointsKey(10.0), 1, 1));
  { a real tie: Frank and Gina, each the only finisher of a map of the same difficulty - its base, a record each }
  Join(8, 'Frank', 'S2008', TEAM_ALPHA);
  Join(9, 'Gina', 'S2009', TEAM_ALPHA);
  Settle;
  PF := nil;
  PG := nil;
  for k := 1 to 40 do
  begin
    EnterCriticalSection(Engine.StateLock);
    try
      PF := Prof('S2008');
      PG := Prof('S2009');
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    if (PF <> nil) and (PG <> nil) then
      Break;
    Sleep(50);
  end;
  if (PF = nil) or (PG = nil) then
  begin
    Check('7.9.0 CMD-02: the two accounts of the tie', False);
    Exit;
  end;
  n := 0;
  Places := True;
  EnterCriticalSection(Engine.StateLock);
  try
    PutPure(PF^.ID, 'tie_one', 2000);
    PutPure(PG^.ID, 'tie_two', 3000);
    Engine.ClimbRescoreMap('tie_one');
    Engine.ClimbRescoreMap('tie_two');
    RF := Engine.ClimbAccountRank(PF^.ID, CLIMB_PURE, VF);
    RG := Engine.ClimbAccountRank(PG^.ID, CLIMB_PURE, VG);
    { every account with points has a place of its own: 1 .. n, none twice }
    Used := nil;
    SetLength(Used, Engine.DB.ProfileCount + 1);
    for k := 0 to Engine.DB.ProfileCount - 1 do
      if Engine.DB.Valid(k) then
      begin
        R := Engine.ClimbAccountRank(Engine.DB.Profiles[k]^.ID, CLIMB_PURE, V);
        if R = 0 then
          Continue;
        Inc(n);
        if (R > High(Used)) or Used[R] then
          Places := False
        else
          Used[R] := True;
      end;
    for k := 1 to Min(n, High(Used)) do
      Places := Places and Used[k];
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('7.9.0 CMD-02: a tie of the points and the records - the lower account first, the next place for the other (' +
    IntToStr(RF) + ', ' + IntToStr(RG) + ')', (VF > 0) and (ClimbPointsKey(VF) = ClimbPointsKey(VG)) and
    (Abs(RF - RG) = 1) and ((RF < RG) = (PF^.ID < PG^.ID)));
  Check('7.9.0 CMD-02: the places of the climb ranking are 1, 2, 3 ... (' + IntToStr(n) + ' accounts)', Places and (n >= 2));
  Console.Clear;
  Sleep(1100);
  Cmd(8, '!climb', 1);
  Settle;
  Check('7.9.0 CMD-02: !climb says that place', Seen(Format('(#%d)', [RF])));
  Console.Clear;
  Sleep(1100);
  Cmd(9, '!topi ' + IntToStr(RF), 1);
  Settle;
  Check('7.9.0 CMD-02: !climbtop holds that account at that place', MarkedRow('Frank'));
  Console.Clear;
  Sleep(1100);
  Cmd(8, '!topi ' + IntToStr(RG), 1);
  Settle;
  Check('7.9.0 CMD-02: and the other at the next', MarkedRow('Gina'));
  { review section 5 (CMD-03): !topo lists the players online in the order of the climb ranking with their places on
    !climbtop, and !zs_search shows those places }
  Console.Clear;
  Sleep(1100);
  Cmd(8, '!topo', 1);
  Settle;
  Ok := TopoOrder(Seq);
  Check('7.9.0 CMD-03: !topo in the order of !climbtop, with its places (' + Seq + ')', Ok);
  Console.Clear;
  Sleep(1100);
  Cmd(8, '!zs_search Frank', 1);
  Settle;
  Seq := SearchPlace('Frank');
  Console.Clear;
  Sleep(1100);
  Cmd(8, '!zs_search Gina', 1);
  Settle;
  SeqG := SearchPlace('Gina');
  Check('7.9.0 CMD-03: !zs_search shows the places on !climbtop (' + Seq + ', ' + SeqG + ')',
    (Seq = IntToStr(RF)) and (SeqG = IntToStr(RG)));
end;

{ 7.9.0 (audit CMD-05, review section 5): !topday, !topweek and !topmonth count the approved runs from midnight, from
  Monday 00:00 and from the first of the month (local time): a run a second before each start is out, a second after it
  in (six accounts of their own, one run each on a map that gives points, taken away again) }
procedure TestAudit790Periods;
const
  WHO: array[0..5] of AnsiString = ('DayOut', 'DayIn', 'WeekOut', 'WeekIn', 'MonthOut', 'MonthIn');
var
  Runs: array[0..5] of LongInt;
  Starts: array[0..2] of TDateTime;
  Map: AnsiString;
  k, M, Dow, Keep: LongInt;
  Y, Mo, D: Word;
  R: TClimbRunRec;
  DayOk, WeekOk, MonthOk: Boolean;
begin
  Starts[0] := Trunc(Now);
  Dow := DayOfWeek(Now); { 1 = Sunday }
  if Dow = 1 then
    Dow := 7
  else
    Dec(Dow);
  Starts[1] := Trunc(Now) - (Dow - 1);
  DecodeDate(Now, Y, Mo, D);
  Starts[2] := EncodeDate(Y, Mo, 1);
  EnterCriticalSection(Engine.StateLock);
  try
    Keep := Engine.Cfg.TopDisplayLinesCount;
    Engine.Cfg.TopDisplayLinesCount := 50;
    Map := '';
    for M := 0 to Engine.DB.MapCount - 1 do
      if Engine.ClimbMapScores(M) then
      begin
        Map := Engine.DB.Maps[M].MapName;
        Break;
      end;
    for k := 0 to 5 do
    begin
      ClearClimbRun(R);
      R.AccountId := Engine.DB.Profiles[Engine.DB.CreateProfile(WHO[k], '', 'HWP' + IntToStr(k), '10.9.9.' + IntToStr(k),
        0)]^.ID;
      R.PlayerName := WHO[k];
      R.Mode := CLIMB_PURE;
      R.MapName := Map;
      R.Ticks := 3000 + k;
      if Odd(k) then
        R.Date := Starts[k div 2] + 1 / SecsPerDay
      else
        R.Date := Starts[k div 2] - 1 / SecsPerDay;
      R.Status := CLIMB_APPROVED;
      Runs[k] := Engine.DB.Climb.AddRun(R);
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Console.Clear;
  Sleep(1100);
  Cmd(1, '!topday', 1);
  Settle;
  DayOk := Seen('Top Climbers Today') and Seen('DayIn') and not Seen('DayOut');
  Console.Clear;
  Cmd(1, '!topweek', 1);
  Settle;
  WeekOk := Seen('WeekIn') and not Seen('WeekOut') and Seen('DayIn');
  Console.Clear;
  Cmd(1, '!topmonth', 1);
  Settle;
  MonthOk := Seen('MonthIn') and not Seen('MonthOut') and Seen('DayIn');
  EnterCriticalSection(Engine.StateLock);
  try
    for k := 0 to 5 do
      Engine.DB.Climb.RemoveRun(Runs[k]);
    Engine.Cfg.TopDisplayLinesCount := Keep;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('7.9.0 CMD-05: !topday counts from midnight (' + Map + ')', (Map <> '') and DayOk);
  Check('7.9.0 CMD-05: !topweek counts from Monday 00:00', WeekOk);
  Check('7.9.0 CMD-05: !topmonth counts from the first of the month', MonthOk);
end;

{ /removeolderthan says before /yes how many runs and records of maps go with the accounts }
{ 7.29.0: the website marks a map nobody played yet; the maps list and the maps folder say that it is there }
procedure TestUnplayedMarks;
var
  Lists, Folder, Said: AnsiString;
  KeepList: TStringArray;
  KeepOrder: TIntArray;
  KeepFiles: TCatalogMapArray;
  KeepKnown: Boolean;
  M, Maps: LongInt;
  Names: TStringArray;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    KeepList := Engine.MV.List;
    KeepOrder := Engine.MV.ListOrder;
    KeepFiles := Engine.MV.Files.Maps;
    KeepKnown := Engine.MV.FilesKnown;
    Engine.MV.List := SplitMapList('Climb_Listed' + #10 + 'climb_other');
    Engine.MV.ListOrder := ListOrderOf(Engine.MV.List);
    SetLength(Engine.MV.Files.Maps, 1);
    Engine.MV.Files.Maps[0].Name := 'Climb_InFolder';
    Engine.MV.Files.Maps[0].Ext := '.pms';
    Engine.MV.FilesKnown := True;
    Engine.ClimbTakeDirty(False);
    Maps := Engine.DB.MapCount;

    Lists := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_listed', 'nade');
    M := Engine.DB.FindMap('climb_listed', False);
    Check('a map of the list nobody played is marked: ' + Lists, (Pos('ok: Climb_Listed is a nade map now', Lists) = 1) and (M >= 0));
    Check('... under the name of the list, its first game still to come', (M >= 0) and (Engine.DB.Maps[M].MapName = 'Climb_Listed') and
      (Engine.DB.Maps[M].ClimbType = CLIMB_TYPE_NADE) and (Engine.DB.Maps[M].FirstPlayedTime = 0) and (Engine.DB.Maps[M].LoadCount = 0));
    Names := Engine.ClimbTakeDirty(False);
    Check('... and the website gets its row', Engine.ClimbMapListed(M) and (Length(Names) >= 1) and (Names[0] = 'climb_listed'));

    Folder := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_infolder', 'coop');
    M := Engine.DB.FindMap('Climb_InFolder', False);
    Check('a map of the folder too: ' + Folder, (Pos('ok: Climb_InFolder is a coop map now', Folder) = 1) and (M >= 0) and
      (Engine.DB.Maps[M].ClimbType = CLIMB_TYPE_COOP));
    Said := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_infolder', 'normal');
    Check('back to normal: no row for a map without anything', (Pos('ok: ', Said) = 1) and not Engine.ClimbMapListed(M));

    Said := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_nowhere', 'nade');
    Check('a map the server does not have is refused, nothing is made: ' + Said, (Pos('refused: no map "climb_nowhere"', Said) = 1) and
      (Engine.DB.FindMap('climb_nowhere', False) < 0) and (Engine.DB.MapCount = Maps + 2));
    Said := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_listed', 'pink');
    Check('a wrong kind changes nothing', (Pos('refused: the kind is', Said) = 1) and
      (Engine.DB.Maps[Engine.DB.FindMap('climb_listed', False)].ClimbType = CLIMB_TYPE_NADE));
    Engine.MV.FilesKnown := False;
    SetLength(Engine.MV.Files.Maps, 0);
    Check('before the folder is read only the list counts', Pos('refused: no map', Engine.ClimbWebDecision(0, 'tier', 'web', '', 'climb_unread', '3')) = 1);

    Engine.MV.List := KeepList;
    Engine.MV.ListOrder := KeepOrder;
    Engine.MV.Files.Maps := KeepFiles;
    Engine.MV.FilesKnown := KeepKnown;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  { its first game }
  Inc(CurTick, 300);
  MapAfter('climb_listed');
  Settle;
  M := Engine.DB.FindMap('climb_listed', False);
  Check('its first game is noted when it runs', (M >= 0) and (Engine.DB.Maps[M].FirstPlayedTime > 0) and (Engine.DB.Maps[M].LoadCount >= 1));
end;

procedure TestRemovedClimbers;
var
  Before, After: TStringList;
  k, RunsBefore, RunsAfter, Lost: LongInt;
  Ev: TZSEvent;
  Said: AnsiString;

  { the runs, and the record of every map with a time in every mode }
  function Count(Into: TStringList): LongInt;
  var
    i: LongInt;
    T: PClimbTime;
    Board: TIntArray;
  begin
    Into.Clear;
    Into.Sorted := True;
    Into.Duplicates := dupIgnore;
    Result := 0;
    EnterCriticalSection(Engine.StateLock);
    try
      for i := 1 to Engine.DB.Climb.NextRunId - 1 do
        Inc(Result, Ord(Engine.DB.Climb.Run(i) <> nil));
      for i := 0 to Engine.DB.Climb.Places - 1 do
      begin
        T := Engine.DB.Climb[i];
        if (T = nil) or (T^.AccountId = 0) then
          Continue;
        Board := Engine.DB.Climb.Board(T^.MapName, T^.Mode);
        if Length(Board) > 0 then
          Into.Add(Format('%s|%d|%d|%d', [LowerCase(T^.MapName), T^.Mode, Engine.DB.Climb[Board[0]]^.BestTicks,
            Engine.DB.Climb[Board[0]]^.BestRun]));
      end;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
  end;

  procedure Command(const Text: AnsiString);
  begin
    Console.Clear;
    Ev := NewEvent(zeCommand);
    Ev.S1 := Text;
    Ev.I[0] := SRC_CONSOLE;
    Ev.I[1] := 1;
    Push(Ev);
    Settle;
  end;

begin
  for k := 1 to MAX_PLAYERS do
    if Engine.Live[k].Active then
    begin
      ClimbLiveForget(k);
      Ev := NewEvent(zeLeave);
      Ev.Slot := k;
      Push(Ev);
    end;
  Settle;
  Before := TStringList.Create;
  After := TStringList.Create;
  try
    EnterCriticalSection(Engine.StateLock);
    try
      Engine.Cfg.AdminConfirmPassword := 'secret';
      { every account but those of three climbers with the fewest numbers }
      for k := 3 to Engine.DB.ProfileCount - 1 do
        if Engine.DB.Valid(k) then
        begin
          Engine.DB.Profiles[k]^.LastPlayedTime := Now - 400;
          Engine.DB.Profiles[k]^.ProtectionDays := 0;
        end;
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
    RunsBefore := Count(Before);
    Command('/removeolderthan 365');
    Said := Console.Text;
    Command('/yes secret');
    for k := 1 to 200 do
    begin
      if Engine.Pending.Kind = 0 then
        Break;
      Sleep(50);
    end;
    Settle;
    RunsAfter := Count(After);
    Lost := 0;
    for k := 0 to Before.Count - 1 do
      Inc(Lost, Ord(After.IndexOf(Before[k]) < 0));
    Check('/removeolderthan on a climb server: the runs and the records that go are said before', (RunsAfter > 0) and
      (RunsBefore > RunsAfter) and (Lost > 0) and (Pos(Format('Their climb times go with them: %d runs with their ' +
      'replays, %d records of maps.', [RunsBefore - RunsAfter, Lost]), Said) > 0));
  finally
    Before.Free;
    After.Free;
  end;
end;

{ "rank" of the players of climb.json is the place on !climbtop - the place ClimbAccountRank gives
  every account with PURE points, 0 for one with SAVE points only (an account of its own with a SAVE record on a map of
  its own) }
procedure TestAudit790ClimbJson(const Root: AnsiString);
var
  Id, k, Ranked, Zero: LongInt;
  Text: AnsiString;
  A: TClimbAccount;
  V: Double;
  Data: TJSONObject;
  Players: TJSONArray;
  Ok, SaveOnly: Boolean;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Id := Engine.DB.Profiles[Engine.DB.CreateProfile('SaveOnly', '', 'HWSAVE', '10.9.8.7', 0)]^.ID;
    k := Engine.DB.Climb.Obtain(Id, CLIMB_SAVE, 'save_only_map');
    Engine.DB.Climb[k]^.Attempts := 1;
    Engine.DB.Climb[k]^.Finishes := 1;
    Engine.DB.Climb[k]^.BestTicks := 2400;
    Engine.DB.Climb[k]^.BestDate := Now;
    Engine.DB.Climb[k]^.LastDate := Now;
    Engine.DB.Climb[k]^.Status := CLIMB_APPROVED;
    Engine.DB.Climb.Touch(k, True);
    Engine.ClimbRescoreMap('save_only_map');
    A := Engine.ClimbAccountOf(Id);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Text := NewClimbJson(Root);
  Ok := Text <> '';
  SaveOnly := False;
  Ranked := 0;
  Zero := 0;
  if Ok then
  begin
    Data := TJSONObject(GetJSON(Text));
    try
      Players := Data.Arrays['players'];
      EnterCriticalSection(Engine.StateLock);
      try
        for k := 0 to Players.Count - 1 do
        begin
          if Players.Objects[k].Integers['rank'] <> Engine.ClimbAccountRank(Players.Objects[k].Integers['id'], CLIMB_PURE,
            V) then
            Ok := False;
          if Players.Objects[k].Integers['rank'] > 0 then
            Inc(Ranked)
          else
            Inc(Zero);
          if Players.Objects[k].Integers['id'] = Id then
            SaveOnly := Players.Objects[k].Integers['rank'] = 0;
        end;
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    finally
      Data.Free;
    end;
  end;
  Check(Format('7.9.0 U-03: "rank" of climb.json is the place on !climbtop (%d places, %d without one)', [Ranked, Zero]),
    Ok and (Ranked >= 2));
  Check('7.9.0 U-03: an account with SAVE points only has none ("rank": 0)', SaveOnly and (A.Save > 0) and
    (ClimbPointsKey(A.Pure) = 0));
end;

var
  Root, SettingsText: AnsiString;
  A, B: PClimbTime;
  PA: PPlayerProfile;
  M, k: LongInt;
  L, Shipped: TStringList;
  Cfg0: TZSConfig;
  RunA, RunB, RunC: PClimbRunRec;
  AB, AA, AD: TClimbAccount;
  SeasonArchive, DecodedSeason: TSeasonArchive;
  Results: LongInt;
  LS: TMemSoldier;
  T: LongInt;
  Names: TStringArray;
  MapsDir, GeoName, GeoHash, GeoJson: AnsiString;
  IdA, IdB, IdD, IdE: LongInt;
  Bonus: Boolean;
  TapeEv: TZSEvent;
  BadWas: AnsiString;
  JsonText: AnsiString;
  OldTier, OldType, OldMin, OldFlags: LongInt;
  RkRec: PClimbTime;
  RkAcc, RkMaps, RkBoard: LongInt;
  RkPts, RkVal: Double;
  DemoRev, DemoDeadline: QWord;
  DemoMoved: Boolean;
begin
  TestRecord;
  TestTable;
  TestLoss;
  TestWebFrameCadence;
  TestTrailLookup;
  TestLive;
  TestLiveStart;
  TestReplay;
  TestAwayJump;
  TestDelayedSpawn;
  TestFinishDistribution;
  { The public reference configuration is neutral. install.py enables Climb for that mode. }
  Shipped := TStringList.Create;
  try
    SetConfigDefaults(Cfg0);
    Check('public settings example exists',LoadConfigFile(ExpandFileName('..' + PathDelim + 'settings.example.ini'), Cfg0, Shipped));
    Check('public settings: no warnings and neutral game mode',
      (Shipped.Count = 0) and not Cfg0.ClimbEnabled and (Cfg0.ClimbScoreLimit = 99) and
      not Cfg0.ClimbResetKill and Cfg0.ClimbFixedStart and (Cfg0.ClimbTeam = 0) and Cfg0.BridgeTimer);
    Check('settings.ini as shipped: the points of the difficulties and the bonus of the places',
      (Cfg0.ClimbTierBase[1] = 10) and (Cfg0.ClimbTierBase[6] = 250) and (Cfg0.ClimbRankBonus[1] = 50) and
      (Cfg0.ClimbRankBonus[4] = 10) and (Cfg0.ClimbSavePct = 30) and (Cfg0.ClimbCpRadius = 48));
    Check('settings.ini as shipped: the HUD time in milliseconds, the race marker 10 times a second, 40 dots, no ghost',
      (Cfg0.ClimbHudDigits = 3) and (Cfg0.ClimbHudTicks = 3) and (Cfg0.ClimbRaceTicks = 6) and (Cfg0.ClimbTrailPoints = 40) and
      (Cfg0.ClimbTrailSpacing = 24) and (Cfg0.ClimbWtLayer = 200) and not Cfg0.ClimbGhost and (Cfg0.ClimbGhostSnap = 24));
    Check('settings.ini as shipped: the split HUD (the timer on layer 16), the notes in the middle (17), the spawn hint',
      Cfg0.ClimbHudSplit and (Cfg0.ClimbTimerLayer = 16) and Cfg0.ClimbNotes and (Cfg0.ClimbNoteLayer = 17) and
      Cfg0.ClimbSpawnHint and (Cfg0.ClimbTintAhead = $55FF55) and (Cfg0.ClimbRaceColorWR = $FF00FF) and
      SameValue(Cfg0.ClimbRaceScale, 0.12, 0.0001));
    for k := 0 to Shipped.Count - 1 do
      WriteLn('       > ', Shipped[k]);
  finally
    Shipped.Free;
  end;

  { the maps of the server, for the geometry of a map (the website) }
  MapsDir := ExpandFileName('..' + PathDelim + '..' + PathDelim + '..' + PathDelim + 'maps');
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'climb_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  SettingsText := '[Climb]' + LineEnding + 'Enabled = 1' + LineEnding + 'AdvanceDelaySeconds = 2' + LineEnding +
    'StartRadius = 0' + LineEnding + '[Ranking]' + LineEnding + 'MinHumansForStats = 1' + LineEnding +
    '[Commands]' + LineEnding + 'CommandsPerSecond = 50' + LineEnding + '[HUD]' + LineEnding + 'DefaultOn = 1' + LineEnding +
    '[MapVote]' + LineEnding + 'MapsFolder = ' + MapsDir + LineEnding;
  L := TStringList.Create;
  try
    L.Text := SettingsText;
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);
  Console := TStringList.Create;
  Notes := TStringList.Create;
  Colored := TStringList.Create;

  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready and writable', WaitReady and not Engine.IsReadOnly);
  Bridge(2);
  Check('[Climb] read: on, the balance off, the score guard takes no capture without opponents',
    Engine.Cfg.ClimbEnabled and not Engine.Cfg.BalanceEnabled and (Engine.Cfg.IntegrityMinOpponents = 0));
  Check('a climber joining Bravo is sent to Alpha, a spectator stays',
    (Engine.TeamJoinAdvice(5, TEAM_BRAVO, 255, 0) = TEAM_ALPHA) and (Engine.TeamJoinAdvice(5, TEAM_SPEC, 255, 0) = TEAM_SPEC));

  CurTick := 0;
  MapList('climb_one' + #10 + 'climb_two' + #10, 0);
  MapAfter('climb_one');
  Join(1, 'Alice', 'S2001', TEAM_ALPHA);
  Join(2, 'Bob', 'S2002', TEAM_ALPHA);
  Join(3, 'Carl', 'S2003', TEAM_ALPHA);
  Spawn(1);
  Spawn(2);
  Spawn(3);
  CurTick := 60;
  TickEv(False);
  Settle;
  Check('a new climber reads what to do instead of a rank', Seen('Welcome Alice! Reach the flag at the end of the map. R = start again.') and
    not Seen('Welcome Alice! Rank') and not Seen('unranked'));
  Check('main.pas got the climb settings: on, fixed start, score limit 99',
    (LastClimbMap.Kind = ACT_CLIMB_MAP) and (LastClimbMap.P1 and CF_ACTIVE <> 0) and
    (LastClimbMap.P1 and CF_FIXED_START <> 0) and (LastClimbMap.P2 = 99) and (LastClimbMap.P4 = TEAM_ALPHA));
  Check('the score guard: no IG_SOLO, no IG_DOUBLECAP', (LastIntegrity.Kind = ACT_INTEGRITY) and
    (LastIntegrity.P1 and IG_SOLO = 0) and (LastIntegrity.P1 and IG_DOUBLECAP = 0) and (LastIntegrity.P2 = 0));
  Check('combat statistics are off on a climb server', not Engine.StatsOn);

  { Alice: a run of 3000 ticks, the first finish of the map and its record }
  CurTick := 100;
  Climb(1, CL_START);
  CurTick := 3100;
  Respawns := 0;
  Cap(1);
  Settle;
  Check('a capture: main.pas sends the capper back in OnFlagScore (CF_CAP_RESPAWN), the library asks for no second respawn',
    (LastClimbMap.P1 and CF_CAP_RESPAWN <> 0) and (Respawns = 0));
  A := TimeOf('S2001', 'climb_one');
  PA := Prof('S2001');
  M := Engine.DB.FindMap('climb_one', False);
  Check('Alice: 0:50.000, one run, one finish', (A <> nil) and (A^.BestTicks = 3000) and (A^.Finishes = 1) and
    (A^.Attempts = 1));
  Check('Alice: her account counted the run', (PA <> nil) and (PA^.ClimbAttempts = 1) and (PA^.ClimbFinishes = 1));
  Check('notes: the finish in the middle of her screen - the record big, the place and the points below (' +
    Notes.CommaText + ')', (Notes.IndexOf('1|0|RECORD  0:50.000') >= 0) and
    (Pos('1|1|first finish  #1/1  +', Notes.Text) > 0));
  Check('notes: the layers of the HUD texts are apart (HUD line, timer, notes)',
    (Engine.Cfg.ClimbTimerLayer > Engine.Cfg.HudLayer + 3) and (Engine.Cfg.ClimbNoteLayer > Engine.Cfg.ClimbTimerLayer));
  Notes.Clear;
  Check('the map: one run, one finish, Alice was the first', (M >= 0) and (Engine.DB.Maps[M].ClimbAttempts = 1) and
    (Engine.DB.Maps[M].ClimbFinishes = 1) and (PA <> nil) and (Engine.DB.Maps[M].ClimbFirstId = PA^.ID));
  Check('Alice hears her time, everybody the record and the first finish', Seen('Finished in 0:50.000') and
    Seen('NEW MAP RECORD: Alice - 0:50.000') and Seen('Alice is the first ever to finish climb_one'));
  Check('the map changes in 2 s: the next map is named', Seen('Next map in 2 s: climb_two'));

  { Bob: slower, then the record }
  CurTick := 3200;
  Climb(2, CL_START);
  CurTick := 6800;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbRespawnOnCap := False;
    Engine.SendClimbConfig;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Settle;
  Check('RespawnOnCapture = 0: main.pas leaves the capper where he is', LastClimbMap.P1 and CF_CAP_RESPAWN = 0);
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbRespawnOnCap := True;
    Engine.SendClimbConfig;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Cap(2);
  Settle;
  B := TimeOf('S2002', 'climb_one');
  Check('Bob: 1:00.000, second', (B <> nil) and (B^.BestTicks = 3600) and Seen('#2 of 2'));
  CurTick := 7000;
  Climb(2, CL_START);
  CurTick := 9400;
  Cap(2);
  Settle;
  B := TimeOf('S2002', 'climb_one');
  Check('Bob: 0:40.000 is his best and the record', (B <> nil) and (B^.BestTicks = 2400) and (B^.Finishes = 2) and
    Seen('new personal best (-20.000)') and Seen('NEW MAP RECORD: Bob - 0:40.000 (old record 0:50.000 by Alice, -10.000)'));
  { 7.15.0 (IDEA-04): the new best keeps the one it beat - its run and its time - for good }
  EnterCriticalSection(Engine.StateLock);
  try
    Check('7.15.0: the new best keeps the best it beat (run and time)', (B <> nil) and (Engine.DB.Climb.Run(B^.BestRun) <> nil) and
      (Engine.DB.Climb.Run(B^.BestRun)^.PrevBest = 3600) and (Engine.DB.Climb.Run(B^.BestRun)^.PrevRun > 0) and
      (Engine.DB.Climb.Run(B^.BestRun)^.PrevRun <> B^.BestRun) and
      (Engine.DB.Climb.Run(Engine.DB.Climb.Run(B^.BestRun)^.PrevRun)^.Ticks = 3600));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Cmd(2, '!mytimes recent');
  Settle;
  Check('7.15.0: !mytimes recent counts approved finishes only (both of Bob wait)', Seen('PURE climb_one: no approved finish of yours on this route yet.'));
  Check('the HUD of the finisher: his time stands, with the new record (' + Engine.ClimbHudText(2) + ')',
    (Pos('|2400|PURE| | PB 0:40.000 (#1) | WR 0:40.000 Bob', Engine.ClimbHudText(2)) > 0) and (Copy(Engine.ClimbHudText(2), 1, 2) = '0|'));

  { Alice: R ends her run; a capture after it is not timed }
  CurTick := 9500;
  Climb(1, CL_START);
  CurTick := 9600;
  Climb(1, CL_RESET);
  CurTick := 9700;
  Cap(1);
  Settle;
  A := TimeOf('S2001', 'climb_one');
  PA := Prof('S2001');
  { 7.5.0: R 1.67 s after the start, where it started, is no attempt (AttemptMinSeconds 3, AttemptMinDistance
    120): the attempts stay at the one of her finish }
  Check('a reset ends the run: the capture is not timed, nothing finished, the short run is no attempt', (A <> nil) and
    (A^.Finishes = 1) and (A^.Attempts = 1) and (PA^.ClimbResets = 1) and Seen('your run was not timed'));

  { Carl: a death ends the run; a pause of 10 s in the next run is not in the time }
  CurTick := 9800;
  Climb(3, CL_START);
  CurTick := 9900;
  Climb(3, CL_DEATH);
  CurTick := 10000;
  Climb(3, CL_START);
  CurTick := 10060;
  TickEv(True);
  CurTick := 10660;
  TickEv(False);
  CurTick := 13000;
  Cap(3);
  Settle;
  Check('Carl: the pause of 600 ticks is not in his time (2400 ticks)', (TimeOf('S2003', 'climb_one') <> nil) and
    (TimeOf('S2003', 'climb_one')^.BestTicks = 2400) and Seen('The game was paused during your run'));

  { the map changes once the 2 seconds are over }
  CurTick := 9400 + 3 * TICKS_PER_SECOND;
  TickEv(False);
  Settle;
  Check('the map change goes to main.pas: the next map of the list', (LastMapChange.Kind = ACT_MAP_CHANGE) and
    (LastMapChange.Text = 'climb_two') and (LastMapChange.P1 = 1) and (LastMapChange.P2 = 1) and (LastMapChange.P3 = 0));

  { the commands }
  Console.Clear;
  Cmd(1, '!top');
  Settle;
  Check('!top: the times of the map, Bob first', Seen('Top Times: climb_one - PURE') and Seen('Bob') and Seen('0:40.000'));
  Console.Clear;
  Cmd(1, '!toppoints');
  Settle;
  Check('!toppoints: the ranking of the points, here the climb ranking (CountCombatStats = 0)',
    Seen('Climb Ranking - PURE') and not Seen('Top Ranking'));
  Console.Clear;
  Cmd(1, '!wr');
  Settle;
  Check('!wr: the record and the second', Seen('PURE  0:40.000  by Bob') and Seen('2nd'));
  Console.Clear;
  Cmd(1, '!pb');
  Settle;
  Check('!pb: Alice is third of three', Seen('Personal Best: Alice on climb_one') and Seen('Place: #3 of 3'));
  { the saved runs: Alice 0:50.000; Bob 1:00.000 then 0:40.000 (the record); Carl 0:40.000 }
  Console.Clear;
  Cmd(1, '!topruns', 1);
  Settle;
  Check('!topruns: every saved run of the map, the fastest first, Bob twice',
    Seen('All Runs: climb_one - PURE') and Seen('4 runs, 3 players') and Seen('0:40.000') and Seen('1:00.000') and
    Seen('+20.000') and Seen('record'));
  Console.Clear;
  Cmd(2, '!topme', 1);
  Settle;
  Check('!topme: Bob''s saved runs on the map, his best and his place',
    Seen('Times of Bob on climb_one - PURE') and Seen('Best: 0:40.000') and Seen('Place: #1 of 3') and
    Seen('Saved runs: 2') and Seen('+20.000'));
  Console.Clear;
  Cmd(1, '!mytimes bob', 1);
  Settle;
  Check('!mytimes <player>: the times of another player', Seen('Times of Bob on climb_one') and Seen('Saved runs: 2'));
  Console.Clear;
  Cmd(1, '!topme nobodywiththisname', 1);
  Settle;
  Check('!topme <unknown>: nobody found, no list', not Seen('Times of'));
  Console.Clear;
  { This next independent list starts outside the one-second rate-limit window. }
  Engine.HeavyWindowMs := MonoMs - 1000;
  Cmd(1, '!topruns save', 1);
  Settle;
  Check('!topruns save: no SAVE run on the map yet', Seen('No saved run of climb_one yet (SAVE)'));
  Console.Clear;
  Cmd(1, '!pb coop', 1);
  Settle;
  Check('!pb coop: the mode, not a player called coop', Seen('has not climbed climb_one yet in COOP mode'));
  Console.Clear;
  Cmd(1, '!top', 1);
  Settle;
  Check('!top: the hint names !topruns', Seen('!topruns for every saved run'));

  { [MySQL] WebLiveChat: the public chat goes to the live sample, team chat and commands never }
  ChatSample := Engine.PublicLiveJson;
  Check('the live sample has no chat while WebLiveChat is off', Pos('"chat"', ChatSample) = 0);
  Check('the live sample of a climb server: no teams, kills and deaths', (Pos(',"mode":3,', ChatSample) > 0) and
    (Pos('"players":[{', ChatSample) > 0) and (Pos('"team"', ChatSample) = 0) and (Pos('"kills"', ChatSample) = 0) and
    (Pos('"deaths"', ChatSample) = 0));
  Say(1, 'hello <b>world</b>');
  Settle;
  Check('a chat line with WebLiveChat off is not kept', Pos('hello', Engine.PublicLiveJson) = 0);
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.WebLiveChat := True;
    Engine.Cfg.WebLiveChatLines := 2;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Say(1, 'gg everyone');
  Say(2, '^team secret');
  Say(2, '!login me hunter2');
  Say(3, 'first');
  Say(3, 'second "quoted"');
  Settle;
  ChatSample := Engine.PublicLiveJson;
  Check('the live chat keeps the newest lines (' + ChatSample + ')', (Pos('"chat":[', ChatSample) > 0) and
    (Pos('first', ChatSample) > 0) and (Pos('second \"quoted\"', ChatSample) > 0) and (Pos('gg everyone', ChatSample) = 0));
  Check('team chat and commands never reach the website', (Pos('secret', ChatSample) = 0) and
    (Pos('hunter2', ChatSample) = 0) and (Pos('login', ChatSample) = 0));
  { 7.3.0: a line of the website's chat (tools/map_rotation.py writes it beside the library): said in the
    server's code page, kept for the live chat with the badge, the file gone; a file without its second line
    is dropped unsaid, the oldest five go in one second }
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.WebLiveChatLines := 10;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  WebChatFile('webchat-0000000000001-aaaa.txt', 'Ola'#$C5#$BC#10'cze'#$C5#$9B#$C4#$87' "wszystkim"'#10);
  WebChatFile('webchat-0000000000002-bbbb.txt', 'broken');
  for k := 3 to 8 do
    WebChatFile(Format('webchat-000000000000%d-cccc.txt', [k]), Format('Web%d'#10'line %d'#10, [k, k]));
  Console.Clear;
  CurTick := CurTick + 60;
  TickEv(False);
  Settle;
  ChatSample := Engine.PublicLiveJson;
  Check('a web line is said in cp1250', Seen('[WWW] Ola'#$BF': cze'#$9C#$E6' "wszystkim"'));
  Check('a web line reaches the live chat in UTF-8 with its badge (' + ChatSample + ')',
    Pos('"name":"Ola'#$C5#$BC'","text":"cze'#$C5#$9B#$C4#$87' \"wszystkim\"","web":1', ChatSample) > 0);
  Check('a file without a text is dropped unsaid', not Seen('broken') and not FileExists(Root + PathDelim + 'script' + PathDelim + 'webchat-0000000000002-bbbb.txt'));
  Check('five files a second: the oldest first, the rest wait', Seen('[WWW] Web5: line 5') and not Seen('Web6') and
    FileExists(Root + PathDelim + 'script' + PathDelim + 'webchat-0000000000006-cccc.txt'));
  CurTick := CurTick + 60;
  TickEv(False);
  Settle;
  Check('the next second says the rest', Seen('[WWW] Web8: line 8') and
    not FileExists(Root + PathDelim + 'script' + PathDelim + 'webchat-0000000000008-cccc.txt'));
  { 7.8.0: a message the website wrapped at its words: each line said after "[WWW] Name: ", no more than three; the
    live chat keeps one message with the start of the website's job (wid), which a name without one leaves out }
  WebChatFile('webchat-0000000000009-abcdef12.txt', 'Ala'#10'Ala ma kota w'#10'duzym lesie'#10'trzecia'#10'czwarta'#10);
  WebChatFile('webchat-0000000000010-XYZ.txt', 'Ola'#10'bez numeru'#10);
  Console.Clear;
  CurTick := CurTick + 60;
  TickEv(False);
  Settle;
  ChatSample := Engine.PublicLiveJson;
  Check('a message of lines: each said after the name', Seen('[WWW] Ala: Ala ma kota w') and Seen('[WWW] Ala: duzym lesie') and
    Seen('[WWW] Ala: trzecia') and not Seen('czwarta'));
  Check('the live chat keeps one message with its job (' + ChatSample + ')',
    Pos('"name":"Ala","text":"Ala ma kota w duzym lesie trzecia","web":1,"wid":"abcdef12"}', ChatSample) > 0);
  Check('a file name without the job: no wid', (Pos('"text":"bez numeru","web":1}', ChatSample) > 0) and Seen('[WWW] Ola: bez numeru'));
  { 7.8.0: the button of a verification e-mail: the request beside the library is taken and answered in a file of the
    job for the worker (no such account here: unknown; a request without an account: unknown too) }
  WebChatFile('mailverify-0123456789abcdef0123456789abcdef.txt', '999999'#10'ABCDEF123456'#10);
  WebChatFile('mailverify-fedcba9876543210fedcba9876543210.txt', 'nonsense');
  CurTick := CurTick + 60;
  TickEv(False);
  Settle;
  Check('a verification request is answered for the worker',
    not FileExists(Engine.ScriptDir + 'mailverify-0123456789abcdef0123456789abcdef.txt') and
    ReadWholeFile(Engine.ScriptDir + 'mailverify-0123456789abcdef0123456789abcdef.ans', ChatSample, 64) and (ChatSample = 'unknown'#10));
  Check('a request without an account is answered too',
    not FileExists(Engine.ScriptDir + 'mailverify-fedcba9876543210fedcba9876543210.txt') and
    ReadWholeFile(Engine.ScriptDir + 'mailverify-fedcba9876543210fedcba9876543210.ans', ChatSample, 64) and (ChatSample = 'unknown'#10));
  DeleteFile(Engine.ScriptDir + 'mailverify-0123456789abcdef0123456789abcdef.ans');
  DeleteFile(Engine.ScriptDir + 'mailverify-fedcba9876543210fedcba9876543210.ans');
  { 7.28.0: a new password from the website, seven lines: the account with the hash of its password of now gets the new one;
    a request that lacks a line is answered too }
  MailPass := Engine.DB.Profiles[Engine.DB.CreateProfile('MailPass', '', 'HWMAILPASS', '10.9.7.1', 0)]^.ID;
  with Engine.DB.Profiles[Engine.DB.IndexOfId(MailPass)]^ do
  begin
    PassHash := StringOfChar('a', 64);
    PassSalt := StringOfChar('b', 32);
    PassIter := 100000;
  end;
  WebChatFile('newpass-0123456789abcdef0123456789abcdef.txt', IntToStr(MailPass) + #10'old'#10 + StringOfChar('a', 64) + #10 +
    StringOfChar('C', 64) + #10 + StringOfChar('d', 32) + #10'100000'#10'9'#10);
  WebChatFile('newpass-fedcba9876543210fedcba9876543210.txt', IntToStr(MailPass) + #10'old'#10);
  CurTick := CurTick + 60;
  TickEv(False);
  Settle;
  Check('a new password of the website is saved and answered',
    ReadWholeFile(Engine.ScriptDir + 'newpass-0123456789abcdef0123456789abcdef.ans', ChatSample, 64) and (ChatSample = 'changed'#10) and
    not FileExists(Engine.ScriptDir + 'newpass-0123456789abcdef0123456789abcdef.txt') and
    (Engine.DB.Profiles[Engine.DB.IndexOfId(MailPass)]^.PassHash = StringOfChar('c', 64)));
  Check('... one that is not whole changes nothing',
    ReadWholeFile(Engine.ScriptDir + 'newpass-fedcba9876543210fedcba9876543210.ans', ChatSample, 64) and (ChatSample = 'unknown'#10));
  DeleteFile(Engine.ScriptDir + 'newpass-0123456789abcdef0123456789abcdef.ans');
  DeleteFile(Engine.ScriptDir + 'newpass-fedcba9876543210fedcba9876543210.ans');
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.WebLiveChat := False;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Console.Clear;
  Cmd(1, '!mapinfo');
  Settle;
  Check('!mapinfo: the runs and the first finish', Seen('Climb: climb_one') and Seen('First finish: Alice'));
  Console.Clear;
  Cmd(2, '!climb');
  Settle;
  Check('!climb: Bob holds the record', Seen('Climb: Bob') and Seen('Map records: 1'));
  Console.Clear;
  Respawns := 0;
  Cmd(1, '!r');
  Settle;
  Check('!r asks main.pas for a respawn', Respawns = 1);
  Console.Clear;
  Cmd(1, '/climb_type climb_one coop', 1);
  Settle;
  Check('/climb_type: an admin marks the map coop', (Engine.DB.Maps[Engine.DB.FindMap('climb_one', False)].ClimbType =
    CLIMB_TYPE_COOP) and Seen('is a coop map now'));
  Console.Clear;
  Cmd(1, '!help', 1);
  Settle;
  Check('!help on a climb server: the topics of a climber first, the admin ones for an admin',
    Seen(' - commands ') and Seen('run      Your run') and Seen('time     Times and records') and
    Seen('A run starts with your first move') and Seen('/climb_pending') and Seen('!zitro all') and
    not Seen('Weapons'));
  Console.Clear;
  Cmd(2, '!zitro');
  Settle;
  Check('!zitro for a player: no admin commands', Seen(' - commands ') and not Seen('/climb_pending'));
  Console.Clear;
  Cmd(1, '!zitro run', 1);
  Cmd(1, '!zitro review', 1);
  Settle;
  Check('!zitro run and !zitro review: the commands with what they do', Seen('!race [wr|pb|off]') and
    Seen('PURE = no saves, SAVE = with saves') and Seen('/climb_pending [pg|age]') and Seen('/climb_approve run*'));
  Console.Clear;
  Cmd(1, '!zitro all', 1);
  Settle;
  Check('!zitro all: every command in pages, without inactive combat commands',
    Seen('Every command (') and Seen('Your run: !zitro run') and Seen('/zs_next or /zs_page 2') and not Seen('Weapons'));
  Console.Clear;
  Cmd(2, '!reginfo');
  Settle;
  Check('Steam climb registration help', Seen('Steam signs you in') and Seen('your climb profile') and not Seen('/register pw'));
  Console.Clear;
  Cmd(1, '!statsi 1', 1);
  Settle;
  Check('climb !statsi follows PURE climb ranking', Seen('Climb: Bob') and Seen('Map records: 1') and not Seen('Kills:'));
  Console.Clear;
  Cmd(2, '!rank');
  Cmd(2, '!session');
  Cmd(1, '!server', 1);
  Settle;
  Check('climb rank, session and server use climb totals', Seen('Climb rank: Bob') and Seen('Time online:') and
    Seen('Climb server: climb_one') and Seen('Time climbing:') and not Seen('Kills:'));
  Console.Clear;
  Cmd(1, '!topmapsby kills', 1);
  Settle;
  Check('invalid climb map sort gives climb help', Seen('caps|time|pure|save|coop') and not Seen('Top Maps by Kills'));

  { ---- SAVE mode: Dave on the map that runs ---- }
  Console.Clear;
  CurTick := 20000;
  MapAfter('climb_save');
  Join(4, 'Dave', 'S2004', TEAM_ALPHA);
  Spawn(4);
  Settle;
  Respawns := 0;
  Cmd(4, '!s');
  Settle;
  Check('!s in PURE mode: the player is told about !mode save', Seen('You are in PURE mode'));
  Cmd(4, '!mode save');
  Settle;
  Check('!mode save: SAVE mode, the player starts over', Seen('SAVE mode: !s') and (Respawns = 1) and
    (Engine.ClimbModeOf(4) = CLIMB_SAVE) and (ClimbSlotSave[4] = 1));
  CurTick := 20100;
  Climb(4, CL_START);
  Settle;
  Console.Clear;
  SpawnPos.Kind := 0;
  ClimbAt(4, CL_SAVE, 640, 480);
  Settle;
  Check('a save: told, and main.pas respawns the player there from now on (8 pixels higher)', Seen('Saved (1)') and
    (SpawnPos.Kind = ACT_CLIMB_SPAWNPOS) and (SpawnPos.Slot = 4) and (SpawnPos.P1 = 1) and (SpawnPos.P2 = 640) and
    (SpawnPos.P3 = 472));
  ClimbAt(4, CL_SAVE, 900, 300);
  Settle;
  Check('a second save: main.pas has the newer one', Seen('Saved (2)') and (SpawnPos.P2 = 900));
  Respawns := 0;
  Cmd(4, '!prev');
  Settle;
  Check('!prev: back to the first save, at once', Seen('Back to save 1') and (SpawnPos.P2 = 640) and (Respawns = 1));
  { a death and R are loads: the run goes on from the save, its start stays }
  CurTick := 20500;
  Climb(4, CL_DEATH);
  Spawn(4);
  CurTick := 20510;
  Climb(4, CL_START);
  CurTick := 20700;
  Climb(4, CL_RESET);
  Spawn(4);
  CurTick := 20710;
  Climb(4, CL_START);
  Console.Clear;
  CurTick := 21300;
  Cap(4);
  Settle;
  A := TimeOf('S2004', 'climb_save');
  Check('Dave: no PURE time on climb_save', A = nil);
  Check('a SAVE finish: the time from the first start (1200 ticks), with the loads (!prev, a death, R)', Seen('Finished in 0:20.000 (SAVE, 3 loads)') and
    Seen('NEW SAVE RECORD: Dave - 0:20.000'));
  Check('a SAVE finish changes no map, and the saves go', not Seen('Next map in') and Seen('Your saves are gone') and
    (SpawnPos.P1 = 0));
  PA := Prof('S2004');
  M := -1;
  if PA <> nil then
    M := Engine.DB.Climb.Find(PA^.ID, CLIMB_SAVE, 'climb_save');
  Check('Dave: the SAVE board has 0:20.000', (M >= 0) and (Engine.DB.Climb[M]^.BestTicks = 1200));
  { R held: a full restart }
  CurTick := 21400;
  Climb(4, CL_START);
  ClimbAt(4, CL_SAVE, 700, 400);
  Respawns := 0;
  CurTick := 21500;
  Climb(4, CL_FULLRESET);
  Settle;
  Check('R held: back to the start, the saves gone', Seen('Back to the start') and (Respawns = 1) and (SpawnPos.P1 = 0));
  Console.Clear;
  ClimbAtInfo(4, CL_SAVEFAIL, CSF_AIR);
  Settle;
  Check('a refused save says why', Seen('Stand on the ground to save'));
  Console.Clear;
  Cmd(4, '!top save');
  Settle;
  Check('!top save: the SAVE times of the map', Seen('Top Times: climb_save - SAVE') and Seen('Dave'));
  Console.Clear;
  Cmd(4, '!pb save');
  Settle;
  Check('!pb save: Dave''s SAVE time', Seen('Personal Best: Dave on climb_save - SAVE') and Seen('0:20.000'));
  Console.Clear;
  Cmd(4, '!mode');
  Settle;
  Check('!mode alone: back to PURE', Seen('PURE mode: no saves') and (Engine.ClimbModeOf(4) = CLIMB_PURE) and
    (ClimbSlotSave[4] = 0));
  Check('[LastFight] is off on a climb server', not Engine.Cfg.LastFightEnabled);

  { ---- the runs and their review (Review = wr) ---- }
  EnterCriticalSection(Engine.StateLock);
  try
    RunA := Engine.DB.Climb.Run(1);
    RunB := Engine.DB.Climb.Run(3);
    RunC := Engine.DB.Climb.Run(4);
    Check('runs: Alice''s first record waits, Bob''s slower pending PB was superseded, his record awaits review',
      (RunA <> nil) and (RunA^.Status = CLIMB_PENDING) and (RunA^.Flags and CRF_WR <> 0) and
      (Engine.DB.Climb.Run(2) <> nil) and (Engine.DB.Climb.Run(2)^.Status = CLIMB_SUPERSEDED) and
      (RunB <> nil) and (RunB^.Status = CLIMB_PENDING) and (RunB^.Flags and CRF_REVIEW <> 0) and (RunB^.PrevTicks = 0));
    Check('runs: Carl''s 2400, a tie, no record, but with a pause in it: it waits', (RunC <> nil) and
      (RunC^.Status = CLIMB_PENDING) and (RunC^.Flags and CRF_PAUSED <> 0) and (RunC^.Flags and CRF_WR = 0) and
      (RunC^.PlayerName = 'Carl'));
    Check('runs: the counter of the server follows', Engine.DB.Server.ClimbNextRun = Engine.DB.Climb.NextRunId);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Console.Clear;
  Cmd(1, '/climb_pending', 1);
  Settle;
  Check('/climb_pending lists the runs that wait', Seen('Climb runs waiting for a check') and Seen('#3') and Seen('Bob'));
  Console.Clear;
  Cmd(1, '!wr climb_one');
  Settle;
  Check('!wr marks a record that waits', Seen('waits for a check'));
  { the tape of Bob's record: a clean run - the replay is written }
  TapeEv := NewEvent(zeClimb);
  TapeEv.I[0] := CL_TAPE;
  TapeEv.I[1] := 3;
  GiveTape(TapeEv, MakeFrames(2400, 7000, -1, 0));
  Push(TapeEv);
  { Carl's: a jump of 400 pixels between two ticks - his approved run waits after all }
  TapeEv.I[1] := 4;
  GiveTape(TapeEv, MakeFrames(2400, 10000, 1200, 400));
  Push(TapeEv);
  Settle;
  Sleep(500);
  EnterCriticalSection(Engine.StateLock);
  try
    RunB := Engine.DB.Climb.Run(3);
    RunC := Engine.DB.Climb.Run(4);
    Check('a tape: the replay of Bob''s record is written, its longest step is 2.7 px', (RunB <> nil) and RunB^.Replay and
      (RunB^.MaxStep >= 26) and (RunB^.MaxStep <= 28) and FileExists(Engine.ClimbReplayFile(3)));
    Check('a jump of 400 px: Carl''s run waits now (teleport), his time is marked', (RunC <> nil) and
      (RunC^.Status = CLIMB_PENDING) and (RunC^.Flags and CRF_TELEPORT <> 0) and
      (TimeOf('S2003', 'climb_one')^.Status = CLIMB_PENDING) and (TimeOf('S2003', 'climb_one')^.ApprovedTicks = 0));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('the admins hear about the teleport', Seen('run #4 of Carl') and Seen('teleport'));
  Console.Clear;
  Cmd(1, '/climb_approve 3', 1);
  Cmd(1, '/climb_reject 4 flew through the wall', 1);
  Settle;
  Check('approve and reject: told', Seen('Approved #3 | PURE | 0:40.000 | Bob | climb_one | WR') and
    Seen('Rejected #4 | PURE | 0:40.000 | Carl | climb_one'));
  Check('approved: Bob''s time counts without a mark; rejected: Carl has no time any more',
    (TimeOf('S2002', 'climb_one')^.Status = CLIMB_APPROVED) and (TimeOf('S2002', 'climb_one')^.ApprovedTicks = 2400) and
    (TimeOf('S2003', 'climb_one')^.BestTicks = 0) and (Length(Engine.DB.Climb.Board('climb_one', CLIMB_PURE)) = 2));
  Console.Clear;
  Cmd(1, '/climb_run 4', 1);
  Settle;
  Check('/climb_run: the details and who decided', Seen('Climb run #4') and Seen('teleport') and Seen('flew through the wall'));
  Console.Clear;
  Cmd(2, '/climb_approve 1');
  Settle;
  Check('a player cannot decide runs', Seen('This command is for admins.'));
  { ---- the points (F4): the state of the boards ---- }
  EnterCriticalSection(Engine.StateLock);
  try
    IdA := Prof('S2001')^.ID;
    IdB := Prof('S2002')^.ID;
    IdD := Prof('S2004')^.ID;
    AA := Engine.ClimbAccountOf(IdA);
    AB := Engine.ClimbAccountOf(IdB);
    AD := Engine.ClimbAccountOf(IdD);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('points: Bob holds the record of a difficulty-1 map: the whole base, 10', SameValue(AB.Pure, 10, 0.001) and
    (AB.Maps = 1) and (AB.Records = 1) and (AB.Top3 = 1));
  Check('points: Alice, 0:50 against 0:40: 10 x (0.5 + 0.5 x 0.8^2) = 8.2, no bonus with 2 finishers',
    SameValue(AA.Pure, 8.2, 0.001) and (AA.Records = 0));
  Check('points: Dave''s SAVE record is worth 30 percent', SameValue(AD.Save, 3, 0.001) and SameValue(AD.Pure, 0, 0.001));
  Console.Clear;
  Cmd(1, '/climb_tier climb_one 3', 1);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    AA := Engine.ClimbAccountOf(IdA);
    AB := Engine.ClimbAccountOf(IdB);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('/climb_tier moves the points of the map at once: 50 and 41', SameValue(AB.Pure, 50, 0.001) and
    SameValue(AA.Pure, 41, 0.001));
  Console.Clear;
  Cmd(3, '!climbtop', 1);
  Settle;
  Check('!climbtop: the ranking of the points, Bob first', Seen('Climb Ranking - PURE') and Seen('Bob') and Seen('50.0'));
  Console.Clear;
  Cmd(3, '!ctop save', 1);
  Settle;
  Check('!ctop save: the SAVE points, Dave', Seen('Climb Ranking - SAVE') and Seen('Dave') and Seen('3.0'));
  Console.Clear;
  Cmd(3, '!topby climbpoints', 1);
  Settle;
  Check('!topby climbpoints: the climb metric', Seen('ClimbPts') and Seen('Bob'));
  { 7.9.0: CountCombatStats = 0 - the ranking of the points is the climb ranking: !toppoints showed the points of
    combat, which do not move here (Carl asks; Bob is first, Alice second, Carl has no climb points) }
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!toppoints', 1);
  Settle;
  Check('!toppoints on a climb server without combat: the climb ranking', Seen('Climb Ranking - PURE') and Seen('Bob') and
    not Seen('Top Ranking'));
  Console.Clear;
  Cmd(3, '!topi 2', 1);
  Settle;
  Check('!topi 2: the climb ranking, the second place marked', Seen('Climb Ranking - PURE') and Seen('<*>'));
  Console.Clear;
  Sleep(1100);
  Cmd(3, '!toppoints Bob', 1);
  Settle;
  Check('!toppoints <player>: the climb ranking with Bob marked', Seen('Climb Ranking - PURE') and Seen('<*>'));
  Console.Clear;
  Cmd(3, '!topid 3', 1);
  Settle;
  Check('!topid: a player without climb points is told so', Seen('Carl has no climb points yet.'));
  Console.Clear;
  Sleep(1100);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbCountCombat := True;
  LeaveCriticalSection(Engine.StateLock);
  Cmd(3, '!toppoints', 1);
  Settle;
  Check('!toppoints with CountCombatStats = 1: the ranking of combat', not Seen('Climb Ranking') and
    (Seen('Top Ranking') or Seen('No players in the ranking yet.')));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbCountCombat := False;
  LeaveCriticalSection(Engine.StateLock);
  TestAudit790Commands;
  Console.Clear;
  Sleep(1100);  { a few lists a second for the whole server }
  Cmd(3, '!cmaps', 1);
  Settle;
  Check('!cmaps: the climb maps played', Seen('Climb maps [Page 1/1] (2)') and Seen('climb_one') and Seen('climb_save'));
  Console.Clear;
  Cmd(3, '!unbeaten', 1);
  Settle;
  Check('!unbeaten: the map without a PURE finish', Seen('Climb maps nobody finished [Page 1/1] (1)') and Seen('climb_save'));
  Console.Clear;
  Cmd(3, '!recent', 1);
  Settle;
  Check('!recent: the last bests, the record marked', Seen('Recent climb bests') and Seen('record'));
  Console.Clear;
  Sleep(1100);
  Cmd(2, '!climb');
  Settle;
  Check('!climb: the points and the place', Seen('Points: 50.0 (#1)'));
  Console.Clear;
  Cmd(2, '!mapinfo climb_one');
  Settle;
  Check('!mapinfo: no suggested difficulty with 3 players, the difficulty used', Seen('3 of 5 players tried') and
    Seen('the points use 3 Hard'));

  { ---- the checkpoints (/climb_cp) and the splits ---- }
  CurTick := 30000;
  MapAfter('climb_cp');
  Join(5, 'Eve', 'S2005', TEAM_ALPHA);
  SpawnXY(1, 100, 200);
  Spawn(2);
  Spawn(3);
  Spawn(4);
  Spawn(5);
  Settle;
  Console.Clear;
  Cmd(1, '/climb_cp add', 1);
  Settle;
  SpawnXY(1, 300, 400);
  Cmd(1, '/climb_cp add 60', 1);
  Settle;
  M := Engine.DB.FindMap('climb_cp', False);
  Check('/climb_cp add: two checkpoints where the admin stood, kept with the map', (Engine.ClimbZoneCount = 2) and
    Seen('Checkpoint 1 of climb_cp - 1: x 100, y 200, radius 48') and (M >= 0) and
    (Engine.DB.Maps[M].ClimbZones = '100,200,48;300,400,60'));
  Console.Clear;
  Cmd(2, '/climb_cp add');
  Settle;
  Check('/climb_cp is for admins', Seen('This command is for admins.') and (Engine.ClimbZoneCount = 2));
  { Alice: both checkpoints, 1200 ticks }
  Console.Clear;
  CurTick := 30100;
  Climb(1, CL_START);
  CurTick := 30400;
  ClimbAtInfo(1, CL_ZONE, 0);
  CurTick := 30700;
  ClimbAtInfo(1, CL_ZONE, 1);
  CurTick := 31300;
  Cap(1);
  Settle;
  A := TimeOf('S2001', 'climb_cp');
  Check('a run through the checkpoints: the splits told and kept with the best', Seen('Checkpoint 1/2: 0:05.000') and
    (A <> nil) and (A^.BestTicks = 1200) and (Length(A^.Splits) = 2) and (A^.Splits[0] = 300) and (A^.Splits[1] = 600));
  { Bob: the second checkpoint missed - no time }
  Console.Clear;
  CurTick := 31400;
  Climb(2, CL_START);
  CurTick := 31500;
  ClimbAtInfo(2, CL_ZONE, 0);
  CurTick := 31600;
  Cap(2);
  Settle;
  Check('a checkpoint missed: the capture is not timed', Seen('checkpoint 2 of 2 was missed') and
    ((TimeOf('S2002', 'climb_cp') = nil) or (TimeOf('S2002', 'climb_cp')^.BestTicks = 0)));
  { Bob again: the second checkpoint first counts for nothing; then in order, 1000 ticks, ahead of the record }
  Console.Clear;
  CurTick := 32000;
  Climb(2, CL_START);
  CurTick := 32100;
  ClimbAtInfo(2, CL_ZONE, 1);
  CurTick := 32200;
  ClimbAtInfo(2, CL_ZONE, 0);
  CurTick := 32500;
  ClimbAtInfo(2, CL_ZONE, 1);
  CurTick := 33000;
  Cap(2);
  Settle;
  Check('the splits against the record: 1.667 s ahead at the first checkpoint', Seen('Checkpoint 1/2: 0:03.333 | WR -1.667') and
    not Seen('Checkpoint 2/2: 0:01.667'));
  Check('Bob: 1000 ticks with both checkpoints', (TimeOf('S2002', 'climb_cp') <> nil) and
    (TimeOf('S2002', 'climb_cp')^.BestTicks = 1000));
  Cmd(1,'/climb_approve 7',1); Settle;
  Check('checkpoint map has a verified time before the slower finishers',
    TimeOf('S2002','climb_cp')^.ApprovedTicks=1000);
  { Carl, Dave and Eve: five finishers - the places get their bonus }
  for k := 3 to 5 do
  begin
    CurTick := 33000 + k * 2000;
    Climb(k, CL_START);
    ClimbAtInfo(k, CL_ZONE, 0);
    ClimbAtInfo(k, CL_ZONE, 1);
    CurTick := CurTick + 1000 + (k - 2) * 100;
    Cap(k);
  end;
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    B := TimeOf('S2002', 'climb_cp');
    A := TimeOf('S2005', 'climb_cp');
    Bonus := (B <> nil) and SameValue(B^.Points, 15, 0.001) and (B^.Rank = 1) and (A <> nil) and (A^.Rank = 5) and
      SameValue(A^.Points, 10 * (0.5 + 0.5 * Sqr(1000 / 1300)) + 1, 0.001);
    IdE := Prof('S2005')^.ID;
    AB := Engine.ClimbAccountOf(IdB);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('five finishers: the record gets 50 percent on top (15), the 5th 10 percent', Bonus);
  Check('Bob: the points of both maps (50 + 15), two records', SameValue(AB.Pure, 65, 0.001) and (AB.Records = 2) and
    (AB.Maps = 2) and (IdE > 0));

  { ---- the race marker, the trail and the ghost (F5) ---- }
  Console.Clear;
  Cmd(3, '!race');
  Settle;
  { 7.9.0 (audit CMD-23): one line, no "on" beside it }
  Check('!race without a replay of the record: the marker shows once there is one',
    Seen('No replay of the record on this map yet: the race marker shows once there is one') and not Seen('Race marker on'));
  { 7.9.0 (review PP-04): !trail and !trail off beside that marker - one line each, of the trail }
  Colored.Clear;
  Cmd(3, '!trail');
  Settle;
  Check('!trail beside !race without a replay: one line, of the trail (' + OneLine(3) + ')',
    Pos('|No replay of the record on this map yet: the trail shows once there is one (!trail off).', OneLine(3)) > 0);
  Colored.Clear;
  Cmd(3, '!trail off');
  Settle;
  Check('!trail off beside !race: one line, of the trail (' + OneLine(3) + ')', Pos('|Trail off.', OneLine(3)) > 0);
  TapeEv := NewEvent(zeClimb);
  TapeEv.I[0] := CL_TAPE;
  TapeEv.I[1] := 7;
  GiveTape(TapeEv, MakeFrames(1000, 32000, -1, 0));
  Push(TapeEv);
  Settle;
  Sleep(300);
  ClimbLiveSpawn(3, 60000, 100, 300);
  ClimbLiveTick(60000);
  Soldier(LS, 0, True);
  LS.X := 100;
  LS.Y := 300;
  ClimbLiveFrame(3, 60000, LS);
  k := FindMark(MARK_WR, 3);
  Check('the tape of the record came: Carl''s marker waits above the start of Bob''s run', (k >= 0) and
    (ShowMark(k, 1) = 90) and (ShowMark(k, 2) = 269));
  Console.Clear;
  Cmd(3, '!trail');
  Settle;
  T := 0;
  for k := 1 to 4 do
  begin
    ClimbLiveTick(60000 + k);
    ClimbLiveFrame(3, 60000 + k, LS);
    T := T + CountMarks(MARK_TRAIL, 3, False);
  end;
  Check('!trail: the 40 dots near the player along the record (' + IntToStr(T) + ')', Seen('Trail on') and (T = 40));
  Cmd(3, '!trail off');
  Settle;
  T := 0;
  for k := 5 to 8 do
  begin
    ClimbLiveTick(60000 + k);
    ClimbLiveFrame(3, 60000 + k, LS);
    T := T + CountMarks(MARK_TRAIL, 3, True);
  end;
  Check('!trail off: the dots go', Seen('Trail off') and (T = 40));
  Console.Clear;
  Cmd(1, '/climb_ghost on', 1);
  Settle;
  ClimbLiveTick(60011);
  k := FindMark(MARK_GHOST, 0);
  Check('/climb_ghost on: a dummy bot named after the record, put at the start of it', Seen('The ghost is on') and
    (LastGhost.Kind = ACT_CLIMB_GHOST) and (LastGhost.P1 = 1) and (LastGhost.Text = '[WR] Bob 0:16.667') and
    (k >= 0) and (ShowMark(k, 1) = 100) and (ShowMark(k, 9) = 1));
  Cmd(1, '/climb_ghost off', 1);
  Settle;
  ClimbLiveTick(60012);
  Check('/climb_ghost off: the bot goes', (LastGhost.P1 = 0) and (FindMark(MARK_GHOST, 0) < 0));
  { !replay: a bot of its own (track 1, "[RP] ...") runs the record for the player who asked, with his line }
  Console.Clear;
  Cmd(3, '!replay');
  Settle;
  ClimbLiveTick(60013);
  k := FindMark(MARK_REPLAY, 3);
  Check('!replay: the cyan bot "[RP] Bob" of track 1 runs the record for Carl, his line shows it (' +
    LastGhost.Text + ')', Seen('Replay of the record') and (LastGhost.P1 = 1) and (LastGhost.P3 = TRACK_REPLAY) and
    (Pos('[RP] Bob', LastGhost.Text) = 1) and (Engine.ClimbReplayOwner = 3) and (k >= 0));
  Cmd(3, '!watch');
  Settle;
  Check('a pending bot cannot move its viewer', Seen('still joining'));
  TapeEv := NewEvent(zeClimb);
  TapeEv.I[0] := CL_REPLAY_BOT;
  TapeEv.I[1] := LastGhost.P4;
  TapeEv.I[2] := 31;
  Push(TapeEv);
  Settle;
  Check('SC3 confirms that the bot is ready', Seen('Replay bot ready'));
  Check('confirmed !replay counts one game play', Engine.DB.Climb.Run(Engine.ClimbReplayRun)^.GameViews=1);
  Push(TapeEv);
  Settle;
  Check('duplicate bot acknowledgement does not count twice', Engine.DB.Climb.Run(Engine.ClimbReplayRun)^.GameViews=1);
  Cmd(3, '!mapstats');
  Settle;
  Check('mapstats uses Climb counters', Seen('Resets (R)'));
  Cmd(3, '!watch');
  Cmd(3, '!replay restart');
  Cmd(3, '!replay pause');
  Settle;
  Check('confirmed theatre controls', Seen('select the cyan') and Seen('Replay restarted') and Seen('Replay paused'));
  Cmd(2, '!replay');
  Settle;
  Check('!replay: one replay bot at a time', Seen('watches a replay now'));
  Console.Clear;
  Cmd(3, '!replay #999999');
  Settle;
  Check('!replay #run: a run without a replay is refused', Seen('has no replay'));
  Cmd(3, '!replay stop');
  Settle;
  Check('!replay stop: the bot goes', Seen('Replay off') and (LastGhost.P1 = 0) and (LastGhost.P3 = TRACK_REPLAY) and
    (Engine.ClimbReplayOwner = 0));
  Console.Clear;
  Cmd(2, '!ghost');
  Settle;
  Check('!ghost: Bob races his best - a "[PB]" bot along his runs', Seen('Ghost of your best') and
    (Pos('[PB] Bob', LastGhost.Text) = 1) and (Engine.ClimbReplayOwner = 2));
  Cmd(2, '!ghost wr');
  Settle;
  Check('WR race is labelled separately from the PB', Pos('[RWR] Bob', LastGhost.Text) = 1);
  TapeEv.I[2] := 0;
  Push(TapeEv);
  Settle;
  Check('stale theatre leave cannot remove a newer race', Engine.ClimbReplayOwner = 2);
  TapeEv.I[1] := LastGhost.P4;
  Push(TapeEv);
  Settle;
  Check('failed bot join releases its request', (Engine.ClimbReplayOwner = 0) and Seen('Replay bot unavailable'));
  Cmd(2, '!ghost');
  Settle;
  Cmd(2, '!ghost off');
  Settle;
  Check('!ghost off: the bot goes', Seen('Your ghost is off') and (LastGhost.P1 = 0) and (Engine.ClimbReplayOwner = 0));
  Console.Clear;
  Cmd(2, '!race pb');
  Settle;
  ClimbLiveSpawn(2, 60020, 100, 200);
  ClimbLiveTick(60020);
  Soldier(LS, 0, True);
  ClimbLiveFrame(2, 60020, LS);
  k := FindMark(MARK_PB, 2);
  Check('!race pb: Bob races his best, read from its replay file', Seen('where your best was') and (k >= 0) and
    (ShowMark(k, 1) = 90));
  Cmd(2, '!race off');
  Cmd(3, '!race off');
  Settle;
  ClimbLiveForget(2);
  ClimbLiveForget(3);

  { a rejected run that was approved: back to the best before it, and to the run of that best }
  CurTick := 70000;
  Climb(3, CL_START);
  ClimbAtInfo(3, CL_ZONE, 0);
  ClimbAtInfo(3, CL_ZONE, 1);
  CurTick := 71050;
  Cap(3);
  Settle;
  A := TimeOf('S2003', 'climb_cp');
  Check('Carl: 1050 ticks, a new best approved at once (run 11)', (A <> nil) and (A^.BestTicks = 1050) and
    (A^.BestRun = 11) and (Engine.DB.Climb.Run(11) <> nil) and (Engine.DB.Climb.Run(11)^.Status = CLIMB_APPROVED) and
    (Engine.DB.Climb.Run(11)^.PrevTicks = 1100));
  Console.Clear;
  { 7.15.0 (IDEA-04): on a map with checkpoints the best keeps the splits of the best it beat; !mytimes recent }
  EnterCriticalSection(Engine.StateLock);
  try
    Check('7.15.0: a best on a map with checkpoints keeps the splits of the best it beat (' +
      IntToStr(Engine.DB.Climb.Run(11)^.PrevBest) + ', ' + IntToStr(Length(Engine.DB.Climb.Run(11)^.PrevSplits)) + ')',
      (Engine.DB.Climb.Run(11)^.PrevBest = 1100) and (Engine.DB.Climb.Run(11)^.PrevRun > 0) and
      (Length(Engine.DB.Climb.Run(11)^.PrevSplits) = Length(Engine.DB.Climb.Run(11)^.Splits)) and (Length(Engine.DB.Climb.Run(11)^.Splits) > 0));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Cmd(3, '!mytimes recent');
  Settle;
  Check('7.15.0: !mytimes recent of Carl, his approved finishes', Seen('PURE climb_cp | last ') and Seen('| median '));
  Console.Clear;
  Cmd(1, '/climb_reject 11 test', 1);
  Settle;
  A := TimeOf('S2003', 'climb_cp');
  Check('rejecting an approved best: back to the best before it (1100) and its run', (A <> nil) and
    (A^.BestTicks = 1100) and (A^.ApprovedTicks = 1100) and (A^.BestRun = 8) and (Length(A^.Splits) = 2));

  { ---- a coop map: the chain of the flag, the squad's time, the parts ---- }
  CurTick := 79000;
  MapAfter('climb_team');
  Settle;
  Cmd(1, '/climb_type climb_team coop', 1);
  FlagEv(0, FLAG_BASE, TEAM_BRAVO, 500, 100);
  Spawn(1);
  Spawn(2);
  Settle;
  Console.Clear;
  CurTick := 80000;
  Climb(1, CL_START);
  CurTick := 80300;
  FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 500, 100);
  CurTick := 80600;
  FlagEv(1, FLAG_THROWN, TEAM_BRAVO, 520, 60);
  CurTick := 80660;
  FlagEv(2, FLAG_GRAB, TEAM_BRAVO, 530, 50);
  CurTick := 81200;
  FlagEv(2, FLAG_SCORE, TEAM_BRAVO, 800, -400);
  Settle;
  Check('coop: the squad''s time from the run of the first carrier, a record that waits',
    Seen('NEW COOP RECORD: Alice + Bob - 0:20.000 on climb_team - waits for a check') and (CoopOf('S2001', 'climb_team') <> nil) and
    (CoopOf('S2001', 'climb_team')^.BestTicks = 1200) and (CoopOf('S2002', 'climb_team')^.BestTicks = 1200) and
    (CoopOf('S2001', 'climb_team')^.BestRun = CoopOf('S2002', 'climb_team')^.BestRun));
  Check('coop: every member hears his part - Alice threw the pass, Bob carried it up and capped',
    Seen('Your part: 21% - carried 45 px (40 up), held 0:05.000, 1 pass(es).') and
    Seen('Your part: 79% - carried 525 px (450 up), held 0:09.000, the capture.'));
  EnterCriticalSection(Engine.StateLock);
  try
    k := Engine.DB.IndexOfSteam('S2002');
    Check('coop (7.5.0): the capper without a run of his own has an attempt with the squad''s finish on his profile',
      Engine.DB.Valid(k) and (Engine.DB.Profiles[k]^.ClimbFinishes >= 1) and
      (Engine.DB.Profiles[k]^.ClimbAttempts >= Engine.DB.Profiles[k]^.ClimbFinishes));
    k := Engine.DB.IndexOfSteam('S2001');
    Check('coop (7.5.0): and so has every member of the squad', Engine.DB.Valid(k) and
      (Engine.DB.Profiles[k]^.ClimbAttempts >= Engine.DB.Profiles[k]^.ClimbFinishes));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  RunA := Engine.DB.Climb.Run(CoopOf('S2001', 'climb_team')^.BestRun);
  Check('coop: the run keeps the squad and the parts (per mille, 1000 together)', (RunA <> nil) and (RunA^.Mode = CLIMB_COOP) and
    (Length(RunA^.Squad) = 2) and (RunA^.Squad[0].Share = 208) and (RunA^.Squad[1].Share = 792) and RunA^.Squad[1].Capped and
    (RunA^.Squad[0].Passes = 1) and (RunA^.PlayerName = 'Alice + Bob'));
  EnterCriticalSection(Engine.StateLock);
  try
    AA := Engine.ClimbAccountOf(IdA);
    AB := Engine.ClimbAccountOf(IdB);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('coop points: the place of the squad, each member his part of it (2.08 and 7.92)', SameValue(AA.Coop, 2.08, 0.001) and
    SameValue(AB.Coop, 7.92, 0.001));
  Console.Clear;
  Cmd(3, '!top coop', 1);
  Settle;
  Check('!top coop: a squad is one line', Seen('Top Squads: climb_team - COOP [Page 1/1] (1)') and Seen('Alice + Bob'));
  Console.Clear;
  Cmd(3, '!coop');
  Settle;
  Check('!coop: the parts of the last coop run', Seen('Alice: 21% - carried 45 px (40 up), held 0:05.000, 1 pass(es)') and
    Seen('Bob: 79%'));
  { a new chain: Bob takes the flag, drops it; it goes back to its base, and Alice alone takes it from
    there - a chain of its own, her old run does not start it }
  CurTick := 82000;
  FlagEv(2, FLAG_GRAB, TEAM_BRAVO, 500, 100);
  Settle;
  Console.Clear;
  Cmd(3, '!coop');
  Settle;
  Check('!coop during a chain: who has the flag', Seen('The chain of the flag:') and Seen('1. Bob has it now'));
  CurTick := 82100;
  FlagEv(2, FLAG_DROP, TEAM_BRAVO, 510, 90);
  CurTick := 82500;
  FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 501, 101);
  CurTick := 83100;
  FlagEv(1, FLAG_SCORE, TEAM_BRAVO, 800, -400);
  Settle;
  Check('coop: the flag back at its base starts a new chain - Alice alone, 600 ticks', (CoopOf('S2001', 'climb_team')^.BestTicks = 600) and
    (CoopOf('S2002', 'climb_team')^.BestTicks = 1200) and (Engine.DB.Climb.Run(CoopOf('S2001', 'climb_team')^.BestRun)^.PlayerName = 'Alice'));
  EnterCriticalSection(Engine.StateLock);
  try
    AA := Engine.ClimbAccountOf(IdA);
    AB := Engine.ClimbAccountOf(IdB);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('coop points: Alice''s squad first (10), Bob''s squad second (6.25 x 79.2%)', SameValue(AA.Coop, 10, 0.001) and
    SameValue(AB.Coop, 6.25 * 0.792, 0.001));
  Check('coop: no map change after a coop capture', not Seen('Next map in'));
  { decisions on a coop run are for every member of its squad }
  RunB := Engine.DB.Climb.Run(CoopOf('S2002', 'climb_team')^.BestRun);
  k := RunB^.RunId;
  Console.Clear;
  Cmd(1, '/climb_approve ' + IntToStr(k), 1);
  Settle;
  Check('coop approve: Bob''s time of the squad counts without a mark', (CoopOf('S2002', 'climb_team')^.Status = CLIMB_APPROVED) and
    (CoopOf('S2002', 'climb_team')^.ApprovedTicks = 1200));
  Cmd(1, '/climb_reject ' + IntToStr(k) + ' test', 1);
  Settle;
  Check('coop reject: Bob goes back to his coop best before the run (none), Alice keeps her own run',
    (CoopOf('S2002', 'climb_team')^.BestTicks = 0) and (CoopOf('S2001', 'climb_team')^.BestTicks = 600));
  Cmd(1, '/climb_approve ' + IntToStr(k), 1);
  Settle;
  Check('approving a rejected run brings its time back', (CoopOf('S2002', 'climb_team')^.BestTicks = 1200) and
    (CoopOf('S2002', 'climb_team')^.BestRun = k) and (CoopOf('S2002', 'climb_team')^.Status = CLIMB_APPROVED));

  { the website (F6): the climb maps for the MySQL copy, a decision, the demo of a run }
  Names := Engine.ClimbTakeDirty(False);
  Check('the maps whose times changed go to the copy, with the map that runs', (Length(Names) >= 1) and
    (Names[0] = 'climb_cp'));
  Check('then none but the map that runs', (Length(Engine.ClimbTakeDirty(False)) = 1));
  Names := Engine.ClimbTakeDirty(True);
  Check('a whole pass: every climb map (climb_cp, climb_one, climb_save, climb_team)', (Length(Names) = 4) and
    (Names[3] = 'climb_team'));
  Check('ReviewSource = game: a decision of the website is refused', Pos('refused: [Climb] ReviewSource = game',
    Engine.ClimbWebDecision(9, 'approve', 'web', '', '', '')) = 1);
  { the website sets a map: the difficulty, the kind, the minimum time }
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbReviewSource := 2;
    Engine.ClimbTakeDirty(False);
    RunA:=Engine.DB.Climb.Run(k);
    OldFlags:=RunA^.Flags;
    Check('web adds teleport without changing accepted status',
      (Pos('ok:',Engine.ClimbWebDecision(k,'tp_on','web','','',''))=1) and
      (RunA^.Flags=(OldFlags or CRF_TELEPORT)) and (RunA^.Status=CLIMB_APPROVED));
    Check('web clears teleport and preserves every other flag',
      (Pos('ok:',Engine.ClimbWebDecision(k,'tp_off','web','','',''))=1) and
      (RunA^.Flags=(OldFlags and not CRF_TELEPORT)) and (RunA^.Status=CLIMB_APPROVED));
    M := Engine.DB.FindMap('climb_one', False);
    OldTier := Engine.DB.Maps[M].ClimbTier;
    OldType := Engine.DB.Maps[M].ClimbType;
    OldMin := Engine.DB.Maps[M].ClimbMinTicks;
    JsonText := Engine.ClimbWebDecision(0, 'tier', 'web', '', 'climb_one', '4');
    Names := Engine.ClimbTakeDirty(False);
    Check('website: the difficulty of a map, the map goes to the copy at once', (Pos('ok: climb_one: difficulty 4', JsonText) = 1) and
      (Engine.DB.Maps[M].ClimbTier = 4) and (Length(Names) >= 1) and (Names[0] = 'climb_one'));
    JsonText := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_one', 'nade');
    Check('website: the kind of a map', (Pos('ok: ', JsonText) = 1) and (Engine.DB.Maps[M].ClimbType = CLIMB_TYPE_NADE));
    JsonText := Engine.ClimbWebDecision(0, 'mintime', 'web', '', 'climb_one', '12,5');
    Check('website: the minimum time of a map (a comma is a point)', (Pos('ok: ', JsonText) = 1) and
      (Engine.DB.Maps[M].ClimbMinTicks = 750));
    Check('a nonfinite minimum leaves the previous threshold intact',
      (Pos('refused:', Engine.ClimbWebDecision(0, 'mintime', 'web', '', 'climb_one', 'NaN')) = 1)
      and (Engine.DB.Maps[M].ClimbMinTicks = 750));
    Check('website: a wrong value and a map that is not there are refused',
      (Pos('refused: the difficulty is 0', Engine.ClimbWebDecision(0, 'tier', 'web', '', 'climb_one', '9')) = 1) and
      (Pos('refused: no map', Engine.ClimbWebDecision(0, 'tier', 'web', '', 'climb_nothere', '2')) = 1) and
      (Pos('refused: the action is', Engine.ClimbWebDecision(0, 'rename', 'web', '', 'climb_one', 'x')) = 1) and
      (Engine.DB.Maps[M].ClimbTier = 4));
    { as it was: the rest of the test counts on it }
    Engine.DB.Maps[M].ClimbType := OldType;
    Engine.DB.Maps[M].ClimbMinTicks := OldMin;
    Engine.DB.Maps[M].ClimbTier := OldTier;
    Engine.ClimbRescoreMap('climb_one');
    Engine.Cfg.ClimbReviewSource := 0;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;

  { [Climb] RankedMaps (7.5.0): a broken map gives no points; with marked only the marked maps do, and
    a map without points counts for no maps, records or top 3 places of an account }
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbReviewSource := 2;
    M := Engine.DB.FindMap('climb_one', False);
    RkBoard := Length(Engine.DB.Climb.Board('climb_one', CLIMB_PURE));
    RkRec := nil;
    if RkBoard > 0 then
      RkRec := Engine.DB.Climb[Engine.DB.Climb.Board('climb_one', CLIMB_PURE)[0]];
    Check('RankedMaps: climb_one has a record that gives points', (RkRec <> nil) and (RkRec^.Points > 0) and
      (RkRec^.Rank = 1) and Engine.ClimbMapScores(M) and not Engine.Cfg.ClimbRankedMarked);
    if RkRec <> nil then
    begin
      RkAcc := RkRec^.AccountId;
      RkVal := RkRec^.Points;
      RkPts := Engine.ClimbAccountOf(RkAcc).Pure;
      RkMaps := Engine.ClimbAccountOf(RkAcc).Maps;
      OldType := Engine.DB.Maps[M].ClimbType;
      JsonText := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_one', 'broken');
      Check('website (7.5.0): the kind at once, the points counted again once after the decisions of the pass',
        (Pos('ok: ', JsonText) = 1) and (Engine.DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN) and (RkRec^.Points = RkVal));
      Engine.ClimbRankedFlush;
      Check('all: a map marked broken gives no points, its place stays and counts for the maps of the account',
        (Pos('ok: ', JsonText) = 1) and (RkRec^.Points = 0) and (RkRec^.Rank = 1) and not Engine.ClimbMapScores(M) and
        (Abs(Engine.ClimbAccountOf(RkAcc).Pure - (RkPts - RkVal)) < 0.001) and (Engine.ClimbAccountOf(RkAcc).Maps = RkMaps));
      JsonText := Engine.ClimbWebDecision(0, 'kind', 'web', '', 'climb_one', 'normal');
      Engine.ClimbRankedFlush;
      Check('all: no longer broken, the points come back', (RkRec^.Points = RkVal) and
        (Abs(Engine.ClimbAccountOf(RkAcc).Pure - RkPts) < 0.001));
      { the kind it had: the rest of the test counts on it }
      Engine.DB.Maps[M].ClimbType := OldType;
      Engine.Cfg.ClimbRankedMarked := True;
      Engine.DB.ClimbRankedOnly := True;
      Engine.ClimbRankedChanged;
      Check('marked without a marked map: no points, no maps, records or top 3 places',
        (RkRec^.Points = 0) and (RkRec^.Rank = 1) and (Engine.ClimbAccountOf(RkAcc).Pure = 0) and
        (Engine.ClimbAccountOf(RkAcc).Maps = 0) and (Engine.ClimbAccountOf(RkAcc).Records = 0) and
        (Engine.ClimbAccountOf(RkAcc).Top3 = 0) and (Engine.ClimbRankedCount = 0));
      Engine.ClimbTakeDirty(False);
      JsonText := Engine.ClimbWebDecision(0, 'ranked', 'web', '', 'climb_one', '1');
      Engine.ClimbRankedFlush;
      Names := Engine.ClimbTakeDirty(False);
      Check('website: ranked 1 marks the map, its points and its place count again, the maps go to the copy',
        (Pos('ok: climb_one gives points', JsonText) = 1) and (Engine.DB.Maps[M].ClimbRanked = 1) and
        (RkRec^.Points = RkVal) and (Engine.ClimbAccountOf(RkAcc).Maps = 1) and (Engine.ClimbAccountOf(RkAcc).Records = 1) and
        (Length(Names) >= 2));
      Check('website: a wrong ranked value is refused', (Pos('refused: ranked is 1', Engine.ClimbWebDecision(0, 'ranked',
        'web', '', 'climb_one', 'yes')) = 1) and (Engine.DB.Maps[M].ClimbRanked = 1));
      JsonText := Engine.ClimbWebDecision(0, 'rankedbulk', 'web', '', '', 'clear');
      Engine.ClimbRankedFlush;
      Check('website: rankedbulk clear takes every mark', (Pos('ok: the mark taken from 1 map(s)', JsonText) = 1) and
        (Engine.ClimbRankedCount = 0) and (RkRec^.Points = 0));
      Engine.DB.Maps[M].ClimbTier := 3;
      JsonText := Engine.ClimbWebDecision(0, 'rankedbulk', 'web', '', '', 'tiered');
      Engine.ClimbRankedFlush;
      Check('website: rankedbulk tiered marks the maps with a difficulty',
        (Pos('ok: 1 map(s) with a difficulty marked', JsonText) = 1) and
        (Engine.DB.Maps[M].ClimbRanked = 1) and (RkRec^.Points > 0));
      Engine.DB.Maps[M].ClimbType := CLIMB_TYPE_BROKEN;
      Check('a marked map that is broken (7.5.0): not one of the maps that give points, counts for no maps of an account',
        (Engine.ClimbRankedCount = 0) and not Engine.ClimbMapCounted(M));
      Engine.DB.Maps[M].ClimbType := OldType;
      Engine.DB.Maps[M].ClimbTier := OldTier;
      Engine.ClimbWebDecision(0, 'rankedbulk', 'web', '', '', 'clear');
      JsonText := Engine.ClimbWebDecision(0, 'rankedbulk', 'web', '', '', 'rotation');
      Check('website: rankedbulk rotation marks the maps of the maps list that are not broken',
        (Pos('ok: 2 map(s) of the maps list marked', JsonText) = 1) and (Engine.DB.Maps[M].ClimbRanked = 1) and
        (Engine.DB.FindMap('climb_two', False) >= 0) and (Engine.DB.Maps[Engine.DB.FindMap('climb_two', False)].ClimbRanked = 1));
      Names := Engine.ClimbTakeDirty(True);
      Check('a whole pass of the copy (7.5.0) keeps a marked map nobody played (climb_two): it deletes the rows it does not write',
        HasName(Names, 'climb_two') and HasName(Names, 'climb_one'));
      Check('website: an unknown rankedbulk is refused', Pos('refused: rankedbulk is rotation',
        Engine.ClimbWebDecision(0, 'rankedbulk', 'web', '', '', 'everything')) = 1);
      Engine.DB.Maps[Engine.DB.FindMap('climb_two', False)].ClimbRanked := 0;
      Engine.ClimbRankedChanged;
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Console.Clear;
  Cmd(1, '!rankedmaps', 1);
  Cmd(1, '/climb_ranked', 1);
  Cmd(1, '/climb_ranked climb_one off', 1);
  Cmd(2, '/climb_ranked climb_one on', 0);
  Settle;
  Check('!rankedmaps: the maps of the list that give points with their difficulty',
    Seen('Maps that give points: 1 of 2 in the list [Page 1/1]') and Seen('climb_one (3)') and
    Seen('(n) = the difficulty of its points'));
  Check('/climb_ranked alone: the setting and the marked maps; on/off for admins only',
    Seen('[Climb] RankedMaps = marked: only the 1 map(s) marked here give points (!rankedmaps).') and
    Seen('climb_one gives no points now.') and Seen('This command is for admins.'));
  Console.Clear;
  Cmd(1, '!rankedmaps', 1);
  Settle;
  Check('!rankedmaps with marked and nothing marked', Seen('No map of the maps list gives points yet: the admins mark them'));
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.ClimbRankedMarked := False;
    Engine.DB.ClimbRankedOnly := False;
    Engine.ClimbRankedChanged;
    Check('all again: the points as before', (RkRec <> nil) and (RkRec^.Points = RkVal) and
      (Abs(Engine.ClimbAccountOf(RkAcc).Pure - RkPts) < 0.001) and (Engine.ClimbAccountOf(RkAcc).Maps = RkMaps));
    Engine.Cfg.ClimbReviewSource := 0;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;

  { climb.json with the export }
  JsonText := NewClimbJson(Root);
  Check('climb.json: the maps, the times, the runs that wait', (Pos('"name": "climb_one"', JsonText) > 0) and
    (Pos('"time": "0:40.000"', JsonText) > 0) and (Pos('"pending": [', JsonText) > 0) and (Pos('"mode": "save"', JsonText) > 0));
  { the geometry of a map the server has, for the website: nickreg/climb/maps/<map>.json and the copy }
  if FileExists(MapsDir + PathDelim + 'AL_Easy.pms') then
  begin
    MapAfter('AL_Easy');
    Settle;
    Sleep(500);
    JsonText := FileText(Root + PathDelim + 'nickreg' + PathDelim + 'climb' + PathDelim + 'maps' + PathDelim + 'al_easy.json');
    Check('the geometry of a climb map: its polygons, colliders and spawn points as JSON', (Pos('"map": "AL_Easy"', JsonText) > 0) and
      (Pos('"polygons": [', JsonText) > 0) and (Pos('"spawns": [', JsonText) > 0) and
      (Pos('[0,0,0,0,0,0,0]', JsonText) = 0) and Engine.ClimbGeoTake(False, GeoName, GeoHash, GeoJson) and
      (GeoName = 'al_easy') and (Length(GeoJson) > 1000) and (GeoHash = IntToHex(Crc32Str(GeoJson), 8)) and
      not Engine.ClimbGeoTake(False, GeoName, GeoHash, GeoJson));
  end
  else
    WriteLn('       (no maps/AL_Easy.pms: the geometry is not checked)');
  JsonText := FileText(Root + PathDelim + 'nickreg' + PathDelim + 'climb.json');
  Check('climb.json: the players by points, the points of the times, the difficulty and the checkpoints',
    (Pos('"players": [{"rank": 1', JsonText) > 0) and (Pos('"points": 65.0', JsonText) > 0) and
    (Pos('"tier_used": 3', JsonText) > 0) and (Pos('"checkpoints": "100,200,48;300,400,60"', JsonText) > 0));
  Engine.Free;

  { the times after a restart }
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Pushed := 0;
  Engine.Start;
  Check('restart', WaitReady and not Engine.IsReadOnly);
  EnterCriticalSection(Engine.StateLock);
  try
    A := TimeOf('S2001', 'climb_one');
    B := TimeOf('S2002', 'climb_one');
    M := Engine.DB.FindMap('climb_one', False);
    Check('after the restart: the times, the runs and the map are back', (A <> nil) and (A^.BestTicks = 3000) and
      (A^.Attempts = 1) and (B <> nil) and (B^.BestTicks = 2400) and (B^.Finishes = 2) and (M >= 0) and
      (Engine.DB.Maps[M].ClimbFinishes = 4) and (Engine.DB.Maps[M].ClimbType = CLIMB_TYPE_COOP) and
      (Engine.DB.Climb.Count = 12));
    Check('after the restart: the runs, their decisions and replays are back', (Engine.DB.Climb.Run(3) <> nil) and
      (Engine.DB.Climb.Run(3)^.Status = CLIMB_APPROVED) and Engine.DB.Climb.Run(3)^.Replay and
      (Engine.DB.Climb.Run(4)^.Status = CLIMB_REJECTED) and (Engine.DB.Climb.Run(4)^.Reason = 'flew through the wall') and
      (Engine.DB.Climb.NextRunId = 14));
    M := Engine.DB.FindMap('climb_team', False);
    Check('each timed COOP capture survives once regardless of squad size or moderation',
      (M >= 0) and (Length(Engine.DB.Maps[M].ClimbFinishHistory) = 1) and
      (Engine.DB.Maps[M].ClimbFinishHistory[0].Mode = CLIMB_COOP) and
      (Engine.DB.Maps[M].ClimbFinishHistory[0].Bins[0] = 1) and (Engine.DB.Maps[M].ClimbFinishHistory[0].Bins[1] = 1));
    A := TimeOf('S2001', 'climb_cp');
    M := Engine.DB.FindMap('climb_cp', False);
    Check('after the restart: the checkpoints of the map and the splits of the times', (M >= 0) and
      (Engine.DB.Maps[M].ClimbZones = '100,200,48;300,400,60') and (A <> nil) and (Length(A^.Splits) = 2) and
      (A^.Splits[1] = 600));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Sleep(300);
  EnterCriticalSection(Engine.StateLock);
  try
    AB := Engine.ClimbAccountOf(IdB);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Check('after the restart: the points are worked out again from the boards', SameValue(AB.Pure, 65, 0.001) and
    (AB.Records = 2));
  TestColdReplay;

  Console.Clear;
  CurTick := 95000;
  MapAfter('climb_route_qa');
  Spawn(2);
  Climb(2, CL_START);
  CurTick := 95300;
  SpawnXY(1, 500, 100);
  Cmd(1, '/climb_cp add', 1);
  ClimbAtInfo(2, CL_ZONE, 0);
  CurTick := 95700;
  Cap(2);
  CurTick := 96000;
  Climb(2, CL_START);
  ClimbAtInfo(2, CL_ZONE, 0);
  CurTick := 96690;
  Cap(2);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    M := Engine.DB.FindMap('climb_route_qa', False);
    RunA := Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId - 2);
    RunB := Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId - 1);
    Check('checkpoints from a mixed run are not the PB or WR comparison for the new route',
      (RunA <> nil) and (RunB <> nil) and (RunA^.RouteId = 'mixed') and (RunA^.RouteZones = '') and
      (Length(RunB^.RouteId) = 25) and (RunB^.RouteZones = '500,100,48') and Seen('Checkpoint 1/1:') and
      not Seen('Checkpoint 1/1: 0:00.000 |'));
    Check('a mid-run checkpoint edit separates the mixed route from a whole run on the new layout',
      (M >= 0) and (Length(Engine.DB.Maps[M].ClimbFinishHistory) = 2) and
      (Engine.DB.Maps[M].ClimbFinishHistory[0].Bins[0] = 1) and (Engine.DB.Maps[M].ClimbFinishHistory[1].Bins[0] = 1));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  CurTick := 97000;
  Climb(2, CL_START);
  CurTick := 97030;
  TeleA(2, 3);
  CurTick := 97060;
  ClimbAtInfo(2, CL_ZONE, 0);
  Settle;
  Engine.Shutdown;
  Check('active SOLO run available after worker shutdown', Engine.ClimbReloadEvent(2, TapeEv));
  Engine.Free;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Pushed := 0;
  Engine.Start;
  Check('reload engine ready', WaitReady);
  MapAfter('climb_route_qa');
  Join(2, 'Bob', 'S2002', TEAM_ALPHA);
  Push(TapeEv);
  CurTick := 97600;
  Cap(2);
  Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    RunB := Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId - 1);
    Check('capture after reload keeps the original start and passed checkpoint',
      (RunB <> nil) and (RunB^.Ticks = 600) and (Length(RunB^.Splits) = 1) and (RunB^.Splits[0] = 60));
    Check('and its official teleport, the reason of a jump on its tape',
      (RunB <> nil) and (RunB^.Teles = 1) and (RunB^.Pads = 0) and (RunB^.TeleSet = 3) and
      (RunB^.TeleEvents = '30,t,A,3,0,30,3'));
    k := 0;
    DemoRev := 0;
    if RunB <> nil then
    begin
      k := RunB^.RunId;
      DemoRev := RunB^.ChangedAt;
    end;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  { 7.8.1: the cutter tells of the run's demo; the engine's timers give the run a new revision, so the SQL
    mirror's next pass sends the run again, with its demo }
  DemoMoved := False;
  if k > 0 then
  begin
    DemoCutterDone(k);
    DemoDeadline := GetTickCount64 + 10000;
    repeat
      Sleep(20);
      EnterCriticalSection(Engine.StateLock);
      try
        RunB := Engine.DB.Climb.Run(k);
        DemoMoved := (RunB <> nil) and (RunB^.ChangedAt > DemoRev);
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    until DemoMoved or (GetTickCount64 > DemoDeadline);
  end;
  Check('7.8.1: a demo written after the run gives the run a new revision for the mirror', DemoMoved);
  Engine.Free;
  L := TStringList.Create;
  try
    L.Text := StringReplace(SettingsText, 'StartRadius = 0', 'Team = 0' + LineEnding + 'StartRadius = 80', []);
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Pushed := 0;
  Engine.Start;
  Check('map team selection engine ready', WaitReady);
  if FileExists(MapsDir + PathDelim + '111.pms') then
  begin
    MapAfter('111');
    Settle;
    Check('only Bravo starts: Alpha joins Bravo, spectators stay',
      (Engine.TeamJoinAdvice(0, TEAM_ALPHA, 255, 0) = TEAM_BRAVO) and
      (Engine.TeamJoinAdvice(0, TEAM_SPEC, 255, 0) = TEAM_SPEC));
  end;
  if FileExists(MapsDir + PathDelim + '1772544.pms') then
  begin
    MapAfter('1772544');
    Settle;
    Check('only Alpha starts: Bravo joins Alpha', Engine.TeamJoinAdvice(0, TEAM_BRAVO, 255, 0) = TEAM_ALPHA);
  end;
  if FileExists(MapsDir + PathDelim + 'ss_kithell.pms') then
  begin
    MapAfter('ss_kithell');
    Join(1, 'Alice', 'S2001', TEAM_ALPHA);
    Join(2, 'Bob', 'S2002', TEAM_BRAVO);
    Settle;
    Check('both starts: both choices respected', (Engine.TeamJoinAdvice(0, TEAM_ALPHA, 255, 0) = TEAM_ALPHA)
      and (Engine.TeamJoinAdvice(0, TEAM_BRAVO, 255, 0) = TEAM_BRAVO));
    CurTick := 98000;
    ClimbAt(2, CL_START, -726, 206);
    CurTick := 98060;
    FlagEv(2, FLAG_SCORE, TEAM_ALPHA, -726, 206);
    Settle;
    Check('Bravo cannot start from the Alpha spawn', TimeOf('S2002', 'ss_kithell') = nil);
    ClimbAt(2, CL_START, -566, 559);
    CurTick := 98120;
    FlagEv(2, FLAG_SCORE, TEAM_ALPHA, -726, 206);
    Settle;
    B := TimeOf('S2002', 'ss_kithell');
    Check('Bravo finishes from its own spawn', (B <> nil) and (B^.BestTicks = 60));
    { he left the map, and his own game put him at a start of his team: the respawn of R follows }
    Respawns := 0;
    ClimbAt(2, CL_JUMPED, -570, 552);
    Settle;
    Check('out of the map at a start of his team: he respawns', Respawns = 1);
    ClimbAt(2, CL_JUMPED, -726, 206);
    ClimbAt(2, CL_JUMPED, 100, 100);
    Settle;
    Check('at a start of the others or anywhere else: a late packet, nothing happens', Respawns = 1);
    Cmd(1, '/climb_type ss_kithell coop', 1);
    Settle;
    CurTick := 98200;
    FlagEv(0, FLAG_BASE, TEAM_ALPHA, 32, 40);
    FlagEv(0, FLAG_BASE, TEAM_BRAVO, 500, 100);
    FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 500, 100);
    FlagEv(2, FLAG_GRAB, TEAM_ALPHA, 32, 40);
    Inc(CurTick, 5);
    FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 500, 100);
    CurTick := 98320;
    FlagEv(2, FLAG_SCORE, TEAM_ALPHA, 500, 100);
    CurTick := 98400;
    FlagEv(1, FLAG_SCORE, TEAM_BRAVO, 32, 40);
    Settle;
    A := CoopOf('S2001','ss_kithell');
    B := CoopOf('S2002','ss_kithell');
    Check('simultaneous red and blue coop chains finish independently', (A <> nil) and (B <> nil)
      and (A^.BestTicks = 200) and (B^.BestTicks = 120) and (A^.BestRun <> B^.BestRun));
    RunA := Engine.DB.Climb.Run(A^.BestRun);
    Check('duplicate grab preserves the full carry once', (Length(RunA^.Squad) = 1)
      and (RunA^.Squad[0].Holds = 200) and (RunA^.Squad[0].Carried = Round(Hypot(500-32,100-40))));
    Engine.Cfg.ClimbReview := 3;
    CurTick := 99000; FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 500, 100);
    Inc(CurTick, 90); FlagEv(1, FLAG_SCORE, TEAM_BRAVO, 32, 40); Settle;
    Engine.Cfg.ClimbReview := 0;
    CurTick := 99200; FlagEv(1, FLAG_GRAB, TEAM_BRAVO, 500, 100);
    Inc(CurTick, 150); FlagEv(1, FLAG_SCORE, TEAM_BRAVO, 32, 40); Settle;
    Check('coop approved PB updates even when a faster time is still pending',
      (A^.BestTicks = 90) and (A^.Status = CLIMB_PENDING) and (A^.ApprovedTicks = 150));
  end;
  { The new season starts with no map time. A slower run qualifies exclusively for the
    season, survives the archive codec and never replaces the permanent record. }
  MapAfter('season_test'); Join(1,'Alice','S2001',TEAM_ALPHA); Settle;
  Spawn(1); Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.SeasonsEnabled:=True; Engine.Cfg.ClimbReview:=0;
    Engine.DB.Server.SeasonId:=501; Engine.DB.Server.SeasonStart:=Now-1;
    Engine.DB.Server.SeasonEnd:=Now+1;
  finally LeaveCriticalSection(Engine.StateLock) end;
  CurTick:=110000; Climb(1,CL_START); CurTick:=110900; Cap(1); Settle;
  A:=TimeOf('S2001','season_test');
  Check('permanent PB stored for the old season',(A<>nil) and (A^.BestTicks=900));
  if A<>nil then begin
    EnterCriticalSection(Engine.StateLock);
    try
      RunA:=Engine.DB.Climb.Run(A^.BestRun);
      RunA^.Date:=Now-0.5; Engine.DB.Climb.TouchRun(RunA^.RunId);
      SeasonArchive.Id:=501; SeasonArchive.Climb:=Engine.ClimbSeasonBoard;
      Check('archived Climb entries round trip',DecodeSeason(EncodeSeason(SeasonArchive),DecodedSeason)
        and (Length(DecodedSeason.Climb)=Length(SeasonArchive.Climb)) and (Length(DecodedSeason.Climb)>0));
      Engine.DB.Server.SeasonId:=502; Engine.DB.Server.SeasonStart:=Now-0.001;
      Engine.DB.Server.SeasonEnd:=Now-0.00001; { deadline passed, rollover job still pending }
      Results:=SeasonResults(A^.AccountId);
      { Keep this synthetic season active for the remaining assertions while the worker is running. }
      Engine.DB.Server.SeasonEnd:=Now+1;
    finally LeaveCriticalSection(Engine.StateLock) end;
    Spawn(1); CurTick:=112000; Climb(1,CL_START); CurTick:=113200; Cap(1); Settle;
    A:=TimeOf('S2001','season_test');
    RunA:=Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId-1);
    Check('new season accepts a slower run and preserves all-time record',
      (A^.BestTicks=900) and (RunA<>nil) and (RunA^.Ticks=1200) and (A^.BestRun<>RunA^.RunId));
    EnterCriticalSection(Engine.StateLock);
    try
      Check('the run gives its player one result more in the new season',SeasonResults(A^.AccountId)=Results+1);
    finally LeaveCriticalSection(Engine.StateLock) end;
    Console.Clear; Cmd(1,'!topseason',1); Settle;
    Check('climb !topseason selects the new board',Seen('Climb season 502'));
    Console.Clear; Cmd(1,'!top',1); Settle;
    Check('!top continues to show the earlier record',Seen('0:15.000'));
  end;
  { A season-only result can arrive while a faster PB is still under review. }
  MapAfter('review_lines'); Spawn(1); Settle;
  Engine.Cfg.ClimbReview:=1; Engine.Cfg.ClimbReviewSource:=1;
  CurTick:=120000; Climb(1,CL_START); CurTick:=122405; Cap(1); Settle;
  k:=Engine.DB.Climb.NextRunId-1;
  Spawn(1); CurTick:=123000; Climb(1,CL_START); CurTick:=124992; Cap(1); Settle;
  Spawn(1); CurTick:=126000; Climb(1,CL_START); CurTick:=128001; Cap(1); Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    A:=TimeOf('S2001','review_lines');
    Check('lines: replaced pending, provisional PB, season fallback also awaits review',
      (Engine.DB.Climb.Run(k)^.Status=CLIMB_SUPERSEDED) and (A^.BestRun=k+1)
      and (Engine.DB.Climb.Run(k+2)^.Status=CLIMB_PENDING));
    Check('lines: after deleting provisional WR the surviving candidate waits',
      (Pos('ok:',Engine.ClimbWebDecision(k+1,'delete','QA','','',''))=1)
      and (A^.BestRun=k+2) and (A^.BestTicks=2001) and (A^.ApprovedTicks=0)
      and (A^.Status=CLIMB_PENDING) and (Engine.DB.Climb.Run(k+2)^.Status=CLIMB_PENDING)
      and (Engine.DB.Climb.Run(k)^.Status=CLIMB_SUPERSEDED) and (A^.Finishes=3));
    { 7.24.0: the season of this run ends before the decision. It counts there, in the archive, and not in the season
      that runs now }
    SetLength(Engine.DB.Seasons,Length(Engine.DB.Seasons)+1);
    SeasonArchive:=Default(TSeasonArchive);
    SeasonArchive.Id:=Engine.DB.Server.SeasonId;
    SeasonArchive.StartDate:=Engine.DB.Climb.Run(k+2)^.Date-1/86400;
    SeasonArchive.EndDate:=Engine.DB.Climb.Run(k+2)^.Date+1/86400;
    Engine.DB.Seasons[High(Engine.DB.Seasons)]:=SeasonArchive;
    Engine.DB.Server.SeasonId:=503; Engine.DB.Server.SeasonStart:=SeasonArchive.EndDate;
    Check('lines: explicit approval counts the replacement',
      (Pos('ok:',Engine.ClimbWebDecision(k+2,'approve','QA','','',''))=1)
      and (A^.ApprovedTicks=2001) and (A^.Status=CLIMB_APPROVED));
    SeasonArchive:=Engine.DB.Seasons[High(Engine.DB.Seasons)];
    Check('a run approved after the end of its season counts in that season',
      (Length(SeasonArchive.Climb)=1) and (SeasonArchive.Climb[0].Id=A^.AccountId) and (SeasonResults(A^.AccountId)=0));
    SetLength(Engine.DB.Seasons,Length(Engine.DB.Seasons)-1);
    Check('lines: recheck preserves an explicit approval',
      Pos('refused:',Engine.ClimbWebDecision(k+2,'recheck','QA','','',''))=1);
  finally LeaveCriticalSection(Engine.StateLock) end;
  Console.Clear; Cmd(1,'!topmaps',1); Settle;
  Check('topmaps on Climb includes the finishes and the verified WR by mode',
    Seen('Top Climb Maps - most finishes first') and Seen('Finishes') and Seen('COOP WR') and Seen('0:33.350'));
  Console.Clear; Cmd(1,'!topmapsby capsasc',1); Settle;
  Check('topmapsby accepts ascending caps',Seen('Top Climb Maps - fewest finishes first'));
  Console.Clear; Cmd(1,'!topmapsby timedesc',1); Settle;
  Check('topmapsby accepts descending times',Seen('Top Climb Maps - slowest PURE WR first') and Seen('0:33.350'));
  Join(2,'Bob','S2002',TEAM_ALPHA); Spawn(2); Settle;
  CurTick:=128100; Climb(2,CL_START); CurTick:=130200; Cap(2); Settle;
  Check('a clean slower PB behind a verified record can still be accepted automatically',
    Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId-1)^.Status=CLIMB_APPROVED);
  Spawn(2); CurTick:=130300; Climb(2,CL_START); CurTick:=132295; Cap(2); Settle;
  Check('a small improvement over the certified WR waits without a too-fast warning',
    (Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId-1)^.Status=CLIMB_PENDING) and
    (Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId-1)^.Flags and CRF_TOO_FAST=0) and
    (Engine.DB.Climb.ApprovedTimes('review_lines')[CLIMB_PURE]=2001));
  { The vote is still open when the capture timer expires. After it wins the server first
    reports BeforeMapChange, then loads the chosen map several seconds later. }
  CurTick := 132000;
  MapList('vote_start' + #10 + 'automatic_next' + #10 + 'players_choice' + #10, 0);
  MapAfter('vote_start');
  Join(2, 'Bob', 'S2002', TEAM_ALPHA);
  Join(3, 'Carl', 'S2003', TEAM_ALPHA);
  Spawn(1); Settle;
  Engine.Cfg.MapVoteEnabled := True;
  Engine.Cfg.MapVoteBlockAfterChange := 0;
  Engine.Cfg.MapVotePercent := 100;
  Engine.Cfg.ClimbAdvanceMinMap := 0;
  Engine.Cfg.ClimbAdvanceOnCap := True;
  Engine.Cfg.ClimbAdvanceDelay := 2;
  CurTick := 133000; Climb(1, CL_START);
  CurTick := 134000; Cap(1); Settle;
  Console.Clear;
  Engine.Extra[1].Welcomed := False;
  LastMapChange.Kind := 0;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.MapVoteRequest(1,'players_choice');
    Check('vote opens during capture countdown',Engine.MV.Active);
  finally LeaveCriticalSection(Engine.StateLock) end;
  Inc(CurTick,180); TickEv(False); Settle;
  Check('an existing climber sees ranked climb points',Seen('Welcome Alice! Climb PURE: #') and Seen('points.'));
  Check('automatic rotation waits for the open vote', LastMapChange.Kind = 0);
  EnterCriticalSection(Engine.StateLock);
  try
    for k := 1 to MAX_PLAYERS do
      if Engine.Live[k].Active and Engine.Live[k].Human then Engine.MapVoteYes(k);
  finally LeaveCriticalSection(Engine.StateLock) end;
  Inc(CurTick,60); TickEv(False); Settle;
  Check('the vote selects the players map', (LastMapChange.Kind=ACT_MAP_CHANGE) and
    (LastMapChange.Text='players_choice') and (LastMapChange.P2=0));
  LastMapChange.Kind := 0;
  TapeEv := NewEvent(zeMapBefore); TapeEv.S1 := 'players_choice'; Push(TapeEv);
  Inc(CurTick,240); TickEv(False); Settle;
  MapAfter('players_choice'); Inc(CurTick,240); TickEv(False); Settle;
  Check('the old cap does not advance the voted map',LastMapChange.Kind=0);
  MapAfter('review_chain'); Spawn(1); Settle;
  CurTick:=140000; Climb(1,CL_START); CurTick:=141700; Cap(1); Settle;
  k:=Engine.DB.Climb.NextRunId-1;
  Spawn(1); CurTick:=142000; Climb(1,CL_START); CurTick:=143406; Cap(1); Settle;
  Spawn(1); CurTick:=144000; Climb(1,CL_START); CurTick:=145200; Cap(1); Settle;
  EnterCriticalSection(Engine.StateLock);
  try
    A:=TimeOf('S2001','review_chain');
    Check('three progressively faster provisional PBs leave one pending',
      (A^.BestRun=k+2) and (Engine.DB.Climb.Run(k)^.Status=CLIMB_SUPERSEDED)
      and (Engine.DB.Climb.Run(k+1)^.Status=CLIMB_SUPERSEDED));
    Check('deleting the fastest restores the next PB for manual review',
      (Pos('ok:',Engine.ClimbWebDecision(k+2,'delete','QA','','',''))=1)
      and (A^.BestRun=k+1) and (A^.BestTicks=1406) and (A^.ApprovedTicks=0)
      and (Engine.DB.Climb.Run(k+1)^.Status=CLIMB_PENDING)
      and (Engine.DB.Climb.Run(k)^.Status=CLIMB_SUPERSEDED));
    Check('rejecting that candidate restores only its eligible predecessor',
      (Pos('ok:',Engine.ClimbWebDecision(k+1,'reject','QA','','',''))=1)
      and (A^.BestRun=k) and (A^.Status=CLIMB_PENDING) and (A^.ApprovedTicks=0));
    Check('removing the final candidate leaves rejected runs outside the board',
      (Pos('ok:',Engine.ClimbWebDecision(k,'delete','QA','','',''))=1)
      and (A^.BestTicks=0) and (A^.BestRun=0) and (A^.Finishes=3));
  finally LeaveCriticalSection(Engine.StateLock) end;
  MapAfter('review_lines'); Join(2,'Bob','S2002',TEAM_ALPHA); Spawn(2); Settle;
  CurTick:=150000; Climb(2, CL_START); Inc(CurTick,2050); Cap(2); Settle;
  k := Engine.DB.Climb.NextRunId - 1;
  A := TimeOf('S2002','review_lines');
  Check('verified PB improves behind a faster pending personal best',
    (A <> nil) and (A^.BestTicks = 1995) and (A^.Status = CLIMB_PENDING) and
    (A^.ApprovedTicks = 2050) and (Engine.DB.Climb.Run(k)^.Status = CLIMB_APPROVED));
  TapeEv := NewEvent(zeClimb);
  TapeEv.I[0] := CL_TAPE;
  TapeEv.I[1] := k;
  GiveTape(TapeEv, MakeFrames(2050,150000,1000,400));
  Push(TapeEv); Settle;
  Check('late tape warning restores the previous verified time and keeps the provisional PB',
    (A <> nil) and (A^.BestTicks = 1995) and (A^.ApprovedTicks = 2100) and
    (Engine.DB.Climb.Run(k)^.Flags and CRF_TELEPORT <> 0) and (Engine.DB.Climb.Run(k)^.Status = CLIMB_PENDING));
  { 7.13.0: tunnel A of set #5 takes Bob from 2600,-700 to 3000,-700; the step of the tape it explains is no jump,
    the run keeps its event; an event of a set the file does not hold explains nothing }
  MapAfter('tele_one'); Spawn(2); Settle;
  { what a crash leaves of the file (nothing, or zeros) asks for the decisions of the website again; a file that keeps
    nothing on purpose, and one of an older version, do not }
  for T := 0 to 3 do
  begin
    case T of
      0: WriteFileAtomic(Engine.TeleFile, '');
      1: WriteFileAtomic(Engine.TeleFile, StringOfChar(#0, 300));
      2: WriteFileAtomic(Engine.TeleFile, '#teles'#10);
      3: WriteFileAtomic(Engine.TeleFile, 'off'#9'tele_two'#10);
    end;
    EnterCriticalSection(Engine.StateLock);
    Engine.TeleTakeRebuild;
    LeaveCriticalSection(Engine.StateLock);
    Console.Clear; Cmd(1,'/tele_reload',1); Settle;
    EnterCriticalSection(Engine.StateLock);
    Check(Format('climb-teles.txt after a crash or on purpose without a set (%d)', [T]),
      (Engine.TeleTakeRebuild = (T < 2)) and (Seen('cannot be read') = (T = 1)));
    LeaveCriticalSection(Engine.StateLock);
  end;
  with TStringList.Create do
  try
    Add('set'#9'tele_one'#9'5'#9#9'v2;5;;T,A,a,a,10,10,c,2600,-700,20,3000,-700');
    SaveToFile(Engine.TeleFile);
  finally
    Free;
  end;
  Console.Clear; Cmd(1,'/tele_reload',1); Settle;
  Check('/tele_reload reads the file and puts the set on the map',
    Seen('climb-teles.txt read again: 1 versions of 1 maps.') and Seen('[Tele] tele_one: set #5, 1 tunnels, 0 pads'));
  { the server does not read the soldiers: the objects cannot work }
  Bridge(0); Settle;
  Console.Clear; Cmd(2,'!tplist'); Settle;
  Check('!tplist without the reading of the memory says why nothing works',
    Seen('The tele objects do not work here: the server cannot read') and not Seen('A:IN'));
  Console.Clear; Cmd(1,'/tele_on',1); Settle;
  Check('/tele_on says it as well', Seen('are on (set #5). The tele objects do not work here'));
  Bridge(2); Settle;
  Console.Clear; Cmd(1,'/tele_on',1); Settle;
  Check('... and not when it is read', Seen('are on (set #5).') and not Seen('do not work here'));
  Console.Clear; Cmd(2,'!tplist'); Settle;
  Check('!tplist: the tunnel of the map', Seen('Tele on tele_one, set #5: 1 tunnel, 0 pads') and Seen('A:IN'));
  { 7.13.0 (the owner's trial): a point takes two layers - its dot (scale 0.3, its middle on the point, as the
    trail's) and its words (0.07, 6 px to the right, in the middle of the dot's height); two layers for two points:
    the nearest to Bob (0,0), and a note; !showtele again clears both layers }
  Engine.Cfg.ClimbTeleTextLayers := 2;
  Engine.Cfg.ClimbTeleCmdSeconds := 0;
  TeleWt := TStringList.Create;
  Console.Clear; Cmd(2,'!showtele'); Settle;
  T := Engine.Cfg.ClimbTeleTextLayer;
  Check('!showtele on two layers: the nearest point as a dot and its words',
    Seen('Showing 1 of 2 points (nearest)') and (TeleWt.Count = 2) and
    (TeleWt[0] = Format('%d|2595|-728|30|.', [T])) and (TeleWt[1] = Format('%d|2606|-707|7|A:IN', [T + 1])));
  TeleWt.Clear; Cmd(2,'!showtele'); Settle;
  Check('!showtele again clears both layers of the point', Seen('The tele points are hidden.') and (TeleWt.Count = 2) and
    (Pos(Format('%d|', [T]), TeleWt[0]) = 1) and (Pos(Format('%d|', [T + 1]), TeleWt[1]) = 1));
  FreeAndNil(TeleWt);
  Engine.Cfg.ClimbTeleTextLayers := 156;
  for T := 0 to 1 do
  begin
    CurTick := 160000 + T * 5000; Climb(2, CL_START);
    CurTick := 160999 + T * 5000;
    TapeEv := NewEvent(zeClimb); TapeEv.Slot := 2;
    TapeEv.I[0] := CL_TELE; TapeEv.I[1] := 1; TapeEv.I[2] := 5 + T; TapeEv.I[3] := 30;
    Push(TapeEv);
    CurTick := 161003 + T * 5000;
    TapeEv := NewEvent(zeClimb); TapeEv.Slot := 2;
    TapeEv.I[0] := CL_TELE_DONE; TapeEv.I[1] := 1; TapeEv.I[3] := TE_CONFIRMED; TapeEv.I[4] := 3;
    TapeEv.I[6] := 5 + T; TapeEv.I[7] := 160999 + T * 5000;
    Push(TapeEv);
    CurTick := 162050 - T * 50 + T * 5000; Cap(2); Settle;
    k := Engine.DB.Climb.NextRunId - 1;
    TapeEv := NewEvent(zeClimb);
    TapeEv.I[0] := CL_TAPE;
    TapeEv.I[1] := k;
    GiveTape(TapeEv, MakeFrames(2050 - T * 50, 160000 + T * 5000, 1000, 400));
    Push(TapeEv); Settle;
    Sleep(300);
    EnterCriticalSection(Engine.StateLock);
    try
      RunA := Engine.DB.Climb.Run(k);
      if RunA = nil then
        Check('the run of the teleport is there', False)
      else if T = 0 then
        Check('a teleport of the set: the run keeps it, the step is no jump (' + IntToStr(RunA^.MaxStep) + ', ' +
          RunA^.TeleEvents + ')', (RunA <> nil) and (RunA^.Teles = 1) and (RunA^.Pads = 0) and (RunA^.TeleSet = 5) and
          (RunA^.TeleEvents = '999,t,A,5,0,30,3') and (RunA^.Flags and CRF_TELEPORT = 0) and (RunA^.MaxStep < 30))
      else
        Check('an event of a set the file does not hold: the step is a jump', (RunA <> nil) and (RunA^.Teles = 1) and
          (RunA^.Flags and CRF_TELEPORT <> 0));
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
  end;
  Check('the server data counts the teleports', Pos('"tunnels": {"events": 2, "confirmed": 2, "confirm_sum": 6',
    Engine.TeleJson) > 0);
  { a run belongs to the set it started with (5), whatever happens to the objects meanwhile: 0 - switched off, 1 -
    started while they were off and used one that came back, 2 - started while they were off, 3 - another set }
  for T := 0 to 3 do
  begin
    if T = 2 then
      Cmd(1, '/tele_off', 1);
    CurTick := 170200 + T * 2200;
    Climb(2, CL_START);
    Inc(CurTick, 500);
    case T of
      0: Cmd(1, '/tele_off', 1);
      1:
        begin
          Cmd(1, '/tele_on', 1);
          TeleA(2, 5);
        end;
      2: Cmd(1, '/tele_on', 1);
      3:
        begin
          Settle;
          while not Engine.IO.Idle do
            Sleep(5);
          WriteFileAtomic(Engine.TeleFile, 'set'#9'tele_one'#9'5'#9#9'v2;5;;T,A,a,a,10,10,c,2600,-700,20,3000,-700'#10 +
            'set'#9'tele_one'#9'7'#9#9'v2;7;;T,B,a,a,10,10,c,2600,-700,20,3000,-700'#10);
          Cmd(1, '/tele_reload', 1);
        end;
    end;
    CurTick := 172200 + T * 2200; Cap(2); Settle;
    EnterCriticalSection(Engine.StateLock);
    try
      RunA := Engine.DB.Climb.Run(Engine.DB.Climb.NextRunId - 1);
      Check(Format('the set of a run is the one it started with (%d)', [T]), (RunA <> nil) and (RunA^.Ticks = 2000) and
        (RunA^.TeleSet = 5 * Ord(T <> 2)) and (RunA^.Teles = Ord(T = 1)));
    finally
      LeaveCriticalSection(Engine.StateLock);
    end;
  end;
  { a line written by hand with a mistake: told, and kept before the file is written again }
  WriteFileAtomic(Engine.TeleFile, '#teles'#10'set'#9'tele_one'#9'5'#9#9'v2;5;;T,A,a,a,10,10,c,2600,-700,20,3000,-700'#10 +
    'set'#9'tele_one'#9'8'#9#9'v2;8;;P,P123,a,a,10,s,90,60,c,300,0,20'#10);
  Console.Clear; Cmd(1, '/tele_reload', 1); Settle;
  Check('/tele_reload names a line it cannot read',
    Seen('1 versions of 1 maps, 1 line(s) left out (line 3: name P123).') and
    Seen('[Tele] climb-teles.txt: 1 line(s) left out, line 3: name P123'));
  Cmd(1, '/tele_on', 1); Settle;
  while not Engine.IO.Idle do
    Sleep(5);
  Check('... and the file with it is kept as climb-teles.txt.bad', ReadWholeFile(Engine.TeleFile, BadWas) and
    (Pos('P123', BadWas) = 0) and ReadWholeFile(Engine.TeleFile + '.bad', BadWas) and (Pos('P123', BadWas) > 0));
  { what the one before in a slot asked for is not the next one's }
  Engine.Cfg.ClimbTeleCmdSeconds := 5;
  Cmd(2, '!showtele');
  TapeEv := NewEvent(zeLeave); TapeEv.Slot := 2;
  Push(TapeEv);
  Join(2, 'Cleo', 'S2097', TEAM_ALPHA); Spawn(2); Settle;
  Console.Clear; Cmd(2, '!showtele'); Settle;
  Check('a new player in a slot sees the tele points at once', Seen('The tele objects of tele_one for 30 s') and
    not Seen('The tele points are hidden') and not Seen('Please wait'));
  Push(TapeEv);
  Join(2, 'Bob', 'S2002', TEAM_ALPHA); Spawn(2); Settle;
  Engine.Cfg.ClimbTeleCmdSeconds := 0;
  { a start above the ground: the ticks of the fall are in the time of the run, and its replay begins with them.
    Here he falls a pixel a tick and presses a key 40 ticks after he was 5 pixels off his place }
  MapAfter('start_fall'); Spawn(1); Settle;
  ClimbPush := @CollectLive;
  LiveEv := nil;
  ClimbLiveForget(1);
  ClimbLiveSpawn(1, 179955, 100, 200);
  for k := 0 to 645 do
  begin
    Soldier(LS, MK_RIGHT * Ord(k >= 45), False);
    LS.X := 100 + 5 * Max(0, k - 45);
    LS.Y := 200 + Min(k, 45);
    ClimbLiveFrame(1, 179955 + k, LS);
  end;
  CurTick := 180000; ClimbAtInfo(1, CL_START, LiveLast(CL_START).I[1]);
  CurTick := 180600; Cap(1); Settle;
  ClimbLiveTick(180601);
  A := TimeOf('S2001', 'start_fall');
  Check('a run with a fall of 40 ticks before its first move: they are in its time', (LiveCount(CL_START) = 1) and
    (LiveLast(CL_START).I[1] = 40) and (A <> nil) and (A^.BestTicks = 640));
  Check('and its replay begins 40 ticks before the move (' + IntToStr(Length(RecordedFrames(LiveLast(CL_TAPE)))) + ')',
    (Length(RecordedFrames(LiveLast(CL_TAPE))) = 641) and (RecordedFrames(LiveLast(CL_TAPE))[0].Tick = 179960));
  ClimbLiveForget(1);
  ClimbPush := nil;
  { a respawn of the script (the start after a map change) ends a SAVE run as well, unless a save brings it back:
    started, respawned after 600 ticks, started again, finished 600 ticks later }
  Cmd(1, '!mode save');
  for k := 0 to 1 do
  begin
    CurTick := 182000 + 10000 * k;
    MapAfter('save_again_' + IntToStr(k)); Spawn(1);
    Climb(1, CL_START);
    if k = 1 then
      ClimbAt(1, CL_SAVE, 640, 480);
    Inc(CurTick, 600);
    Spawn(1); Climb(1, CL_START);
    Inc(CurTick, 600);
    Cap(1); Settle;
    EnterCriticalSection(Engine.StateLock);
    M := Engine.DB.Climb.Find(Prof('S2001')^.ID, CLIMB_SAVE, 'save_again_' + IntToStr(k));
    if k = 0 then
      Check('SAVE: respawned by the script without a save, the time counts from the second start',
        (M >= 0) and (Engine.DB.Climb[M]^.BestTicks = 600))
    else
      Check('SAVE: with a save the run goes on', (M >= 0) and (Engine.DB.Climb[M]^.BestTicks = 1200));
    LeaveCriticalSection(Engine.StateLock);
  end;
  Cmd(1, '!mode pure');
  Settle;
  MapAfter('all_finishes');
  Engine.Cfg.TopDisplayLinesCount := 10;
  Engine.Cfg.ClimbReview := 0;
  for k := 1 to 35 do
  begin
    Spawn(1);
    CurTick := 200000 + k * 3000;
    Climb(1, CL_START);
    Inc(CurTick, 900 + k);
    Cap(1);
    Settle;
  end;
  A := TimeOf('S2001', 'all_finishes');
  Check('slower finishes preserve the PB and increment the finish count',
    (A <> nil) and (A^.BestTicks = 901) and (A^.Finishes = 35));
  Console.Clear;
  Cmd(1, '!topruns', 1);
  Settle;
  Check('all 35 finishes appear in the map history', Seen('[Page 1/4]') and Seen('35 runs'));
  Console.Clear;
  Cmd(1, '/zs_page 4', 1);
  Settle;
  Check('direct page navigation reaches finish 35', Seen('[Page 4/4]') and Seen('0:15.583'));
  Console.Clear;
  Cmd(1, '!topmeall 3', 1);
  Settle;
  Check('personal history keeps all 35 finishes', Seen('Saved runs: 35') and Seen('Page 3/4'));
  Console.Clear;
  Cmd(1, '/zs_next', 1);
  Settle;
  Check('next page of personal history reaches the slowest finish', Seen('0:15.583') and Seen('Page 4/4'));
  EnterCriticalSection(Engine.StateLock);
  try
    RunA:=Engine.DB.Climb.Run(A^.BestRun);
    RunA^.Flags:=RunA^.Flags or CRF_TOO_FAST or CRF_EXPLOITED or CRF_EXTENDED;
  finally LeaveCriticalSection(Engine.StateLock) end;
  Engine.HeavyWindowMs := MonoMs - 1000;
  Console.Clear; Cmd(1,'!topruns 1',1); Settle;
  Check('all-run table displays wall and speed warnings',Seen('exploited, extended velocity'));
  Check('all-run table hides resolved time warnings',not Seen('too fast'));
  Console.Clear; Cmd(1,'!topmeall 1',1); Settle;
  Check('personal run table displays route warnings',Seen('exploited, extended velocity'));
  Console.Clear; Cmd(1,'!top',1); Settle;
  Check('map leaderboard displays route warnings',Seen('exploited, extended velocity'));
  TestAudit790Order;
  TestAudit790Periods;
  TestAudit790ClimbJson(Root);
  CheckLargeLiveSample;
  TestWebReviewPolicy(Root);
  TestClimbWords;
  TestNewcomer;
  TestNoReplaysNoReads;
  TestDecidedRuns;
  TestReplayFiles;
  TestUnplayedMarks;
  TestRemovedClimbers;
  Engine.Free;
  TestNothingSaved(Root);
  Console.Free;

  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
