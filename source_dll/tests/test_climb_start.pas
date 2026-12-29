{$mode objfpc}{$H+}
program test_climb_start;
{ Where a climber stands after a map change and after joining. The routines of main.pas that decide it are here word for
  word (the test compares them with main.pas), and a small model of the server and of the player's own game runs them:
  his game hears of everything after its delay, needs time for a new map, then puts him at a start of its own choice,
  and its packets decide where the server has him. }

uses
  SysUtils, Math, zs_testkit;

const
  TEAM_ALPHA = 1;
  TEAM_DELTA = 4;
  CF_ACTIVE = 1;
  CF_FIXED_START = 2;
  TICKS_PER_SECOND = 60;
  { of main.pas, compared below }
  PLACE_TICKS_MAP = 600;
  PLACE_TICKS_JOIN = 180;
  PLACE_EVERY = 6;
  PLACE_PAUSE = 12;
  PLACE_MOVES_MAX = 3;
  PLACE_NEAR = 48;
  PLACE_JUMP = 100;

type
  TVector = record
    X, Y: Single;
  end;
  TActivePlayer = class
    ID, Team, Ping: Integer;
    Active, Alive, Flagger: Boolean;
    X, Y: Single;
  end;

var
  Players: array[1..32] of TActivePlayer;
  Game: record
    CurrentMap: string;
    TickCount: Integer;
  end;
  Map: record
    Spawns: array[1..255] of record
      Active: Boolean;
      Style: Integer;
      X, Y: Single;
    end;
  end;
  ClimbFlags, HumanCount, PlaceEnd: Integer;
  HumanList, ClimbSpawnTeam: array[1..32] of Integer;
  ClimbStartX, ClimbStartY: array[1..4] of Single;
  ClimbStartFound: array[1..4] of Boolean;
  ClimbStartMap: string;
  ClimbOwnOn: array[1..32] of Boolean;
  ClimbOwnX, ClimbOwnY: array[1..32] of Single;
  PlaceUntil, PlaceNext, PlaceMoves: array[1..32] of Integer;
  PlaceX, PlaceY: array[1..32] of Single;
  PlaceSeen, PlaceAstray, FollowSpawn: array[1..32] of Boolean;
  FollowAny: Boolean;

procedure ClimbRespawn(Player: TActivePlayer; Flags: Integer); forward;

{ ---- main.pas: from here ---- }

procedure ReadClimbStarts();
var
  i, T: Integer;
begin
  ClimbStartMap := Game.CurrentMap;
  for T := TEAM_ALPHA to TEAM_DELTA do ClimbStartFound[T] := False;
  for i := 1 to 255 do
    if Map.Spawns[i].Active then
    begin
      T := Map.Spawns[i].Style;
      if (T >= TEAM_ALPHA) and (T <= TEAM_DELTA) then
        if not ClimbStartFound[T] then
        begin
          ClimbStartX[T] := Map.Spawns[i].X;
          ClimbStartY[T] := Map.Spawns[i].Y;
          ClimbStartFound[T] := True;
        end;
    end;
end;

function HandleClimbBeforeRespawn(Player: TActivePlayer): TVector;
var
  ID, T: Integer;
begin
  if Game.CurrentMap <> ClimbStartMap then
  begin
    for T := 1 to 32 do ClimbOwnOn[T] := False;
    ReadClimbStarts();
  end;
  ID := Player.ID;
  T := ClimbSpawnTeam[ID];
  Result.X := Player.X;
  Result.Y := Player.Y;
  if ClimbOwnOn[ID] then
  begin
    Result.X := ClimbOwnX[ID];
    Result.Y := ClimbOwnY[ID];
  end
  else if ((ClimbFlags and CF_FIXED_START) <> 0) and (T >= TEAM_ALPHA) and (T <= TEAM_DELTA) then
    if ClimbStartFound[T] then
    begin
      Result.X := ClimbStartX[T];
      Result.Y := ClimbStartY[T];
    end;
end;

procedure FollowRespawns();
var
  k, i: Integer;
begin
  FollowAny := False;
  for k := 1 to HumanCount do
  begin
    i := HumanList[k];
    if FollowSpawn[i] then
    begin
      FollowSpawn[i] := False;
      if Players[i].Active and Players[i].Alive then
        ClimbRespawn(Players[i], 0);
    end;
  end;
end;

procedure PausePlace(ID, Tick: Integer);
var
  Wait: Integer;
begin
  Wait := Players[ID].Ping * 6 div 100;
  if Wait > TICKS_PER_SECOND then Wait := TICKS_PER_SECOND;
  PlaceNext[ID] := Tick + PLACE_PAUSE + Wait;
end;

procedure KeepAtStart(Tick: Integer);
var
  k, i, T: Integer;
  X, Y, DX, DY: Single;
  Seen, Jumped, Away: Boolean;
begin
  for k := 1 to HumanCount do
  begin
    i := HumanList[k];
    if PlaceUntil[i] > 0 then
    begin
      Seen := False;
      if (Tick > PlaceUntil[i]) or ClimbOwnOn[i] then
        PlaceUntil[i] := 0
      else if Players[i].Active and Players[i].Alive then
      begin
        T := Players[i].Team;
        if Players[i].Flagger then
          PlaceUntil[i] := 0
        else if (T >= TEAM_ALPHA) and (T <= TEAM_DELTA) then
          if ClimbStartFound[T] then
          begin
            Seen := True;
            X := Players[i].X;
            Y := Players[i].Y;
            DX := X - PlaceX[i];
            DY := Y - PlaceY[i];
            Jumped := not PlaceSeen[i] or (DX * DX + DY * DY > PLACE_JUMP * PLACE_JUMP);
            PlaceX[i] := X;
            PlaceY[i] := Y;
            DX := X - ClimbStartX[T];
            DY := Y - ClimbStartY[T];
            Away := DX * DX + DY * DY > PLACE_NEAR * PLACE_NEAR;
            if not Away then
              PlaceAstray[i] := False
            else if Jumped then
              PlaceAstray[i] := True;
            if Tick >= PlaceNext[i] then
              if PlaceAstray[i] then
              begin
                PlaceMoves[i] := PlaceMoves[i] + 1;
                if PlaceMoves[i] = PLACE_MOVES_MAX then PlaceUntil[i] := 0;
                ClimbRespawn(Players[i], 0);
                PausePlace(i, Tick);
              end
              { sideways only: most starts hang above the ground }
              else if (DX > PLACE_NEAR) or (DX < -PLACE_NEAR) then
                PlaceUntil[i] := 0;
          end;
      end;
      PlaceSeen[i] := Seen;
    end;
  end;
end;

procedure WatchStart(ID, Tick, Ticks: Integer);
begin
  PlaceUntil[ID] := Tick + Ticks;
  PlaceMoves[ID] := 0;
  PlaceSeen[ID] := False;
  PlaceAstray[ID] := False;
  if PlaceEnd < PlaceUntil[ID] then PlaceEnd := PlaceUntil[ID];
end;

{ ---- main.pas: to here ---- }

type
  { what is on its way between the two; Kind: 1 a map change, 2 a respawn, 3 (to the server) where he is }
  TPacket = record
    At, Kind: Integer;
    X, Y: Single;
  end;
  TPackets = array of TPacket;

const
  P = 1;    { the only player }

var
  { his game: the ticks a packet takes, the ticks a map takes, walking off so many ticks after he stands somewhere }
  Lag, LoadTicks, WalkAfter: Integer;
  { a respawn that comes while the map is loading: does his game keep it }
  KeepsRespawn: Boolean;
  Loading: Boolean;
  { the ticks in which he falls out of the map, in his game and on the server; does main.pas follow the respawn }
  GameFalls, ServerFalls: Integer;
  Follows: Boolean;
  LoadedAt, StandsSince, Respawns, TakenBack: Integer;
  CX, CY: Single;
  ToGame, ToServer: TPackets;

function ReadText(const Path: string): string;
var
  F: file;
  n: LongInt;
begin
  Result := '';
  if not FileExists(Path) then
    Exit;
  AssignFile(F, Path);
  FileMode := 0;
  Reset(F, 1);
  SetLength(Result, FileSize(F));
  if Result <> '' then
    BlockRead(F, Result[1], Length(Result), n);
  CloseFile(F);
  Result := StringReplace(Result, #13, '', [rfReplaceAll]);
end;

procedure Send(var Q: TPackets; Kind: Integer; X, Y: Single);
begin
  SetLength(Q, Length(Q) + 1);
  Q[High(Q)].At := Game.TickCount + Lag;
  Q[High(Q)].Kind := Kind;
  Q[High(Q)].X := X;
  Q[High(Q)].Y := Y;
end;

{ the packets that are due, the others stay }
function Due(var Q: TPackets): TPackets;
var
  k, n: Integer;
begin
  Result := nil;
  n := 0;
  for k := 0 to High(Q) do
    if Q[k].At <= Game.TickCount then
    begin
      SetLength(Result, Length(Result) + 1);
      Result[High(Result)] := Q[k];
    end
    else
    begin
      Q[n] := Q[k];
      Inc(n);
    end;
  SetLength(Q, n);
end;

{ a start of the map as the server and his game pick one: any }
function AnyStart: TVector;
var
  n, k: Integer;
begin
  n := 0;
  for k := 1 to 255 do
    Inc(n, Ord(Map.Spawns[k].Active));
  n := Random(n);
  for k := 1 to 255 do
    if Map.Spawns[k].Active then
    begin
      if n = 0 then
      begin
        Result.X := Map.Spawns[k].X + Random(8) - 4;
        Result.Y := Map.Spawns[k].Y - Random(4);
        Exit;
      end;
      Dec(n);
    end;
end;

{ the server respawns him: its own pick first, then OnBeforeRespawn }
procedure ServerRespawn(Handler: Boolean);
var
  V: TVector;
begin
  V := AnyStart;
  Players[P].X := V.X;
  Players[P].Y := V.Y;
  if Handler then
  begin
    V := HandleClimbBeforeRespawn(Players[P]);
    Players[P].X := V.X;
    Players[P].Y := V.Y;
  end;
  Inc(Respawns);
  Send(ToGame, 2, Players[P].X, Players[P].Y);
end;

procedure ClimbRespawn(Player: TActivePlayer; Flags: Integer);
begin
  ServerRespawn(True);
end;

procedure SetMap(const Name: string; const X: array of Single);
var
  k: Integer;
begin
  for k := 1 to 255 do
    Map.Spawns[k].Active := False;
  for k := 0 to High(X) do
  begin
    Map.Spawns[k * 3 + 2].Active := True;
    Map.Spawns[k * 3 + 2].Style := TEAM_ALPHA;
    Map.Spawns[k * 3 + 2].X := X[k];
    Map.Spawns[k * 3 + 2].Y := 100 * k;
  end;
  Game.CurrentMap := Name;
end;

procedure Ticks(Count: Integer);
var
  n, k: Integer;
  Q: TPackets;
  V: TVector;
begin
  for n := 1 to Count do
  begin
    Inc(Game.TickCount);
    Q := Due(ToServer);
    for k := 0 to High(Q) do
    begin
      Players[P].X := Q[k].X;
      Players[P].Y := Q[k].Y;
    end;
    { his game }
    if Loading and (Game.TickCount >= LoadedAt) then
    begin
      Loading := False;
      V := AnyStart;
      CX := V.X;
      CY := V.Y;
      StandsSince := Game.TickCount;
    end;
    Q := Due(ToGame);
    for k := 0 to High(Q) do
      if Q[k].Kind = 1 then
      begin
        Loading := True;
        LoadedAt := Game.TickCount + LoadTicks;
      end
      else if not Loading or KeepsRespawn then
      begin
        if not Loading and (WalkAfter > 0) and (Game.TickCount - StandsSince > WalkAfter + 12) then
          Inc(TakenBack);
        CX := Q[k].X;
        CY := Q[k].Y;
        StandsSince := Game.TickCount;
        { he is somewhere else: he does not fall any more }
        GameFalls := 0;
      end;
    if not Loading then
    begin
      if (WalkAfter > 0) and (Game.TickCount - StandsSince >= WalkAfter) then
        CX := CX + 4;
      if Odd(Game.TickCount) then
        Send(ToServer, 3, CX, CY);
    end;
    { he left the map: his game puts him at a start by itself; the server gives him his place, which his game does not
      hear of, and HandleRespawn asks for one more }
    if Game.TickCount = GameFalls then
    begin
      V := AnyStart;
      CX := V.X;
      CY := V.Y;
    end;
    if Game.TickCount = ServerFalls then
    begin
      V := HandleClimbBeforeRespawn(Players[P]);
      Players[P].X := V.X;
      Players[P].Y := V.Y;
      FollowSpawn[P] := Follows;
      FollowAny := Follows;
    end;
    { HandleClock of main.pas }
    if FollowAny then
      FollowRespawns();
    if (Game.TickCount <= PlaceEnd) and (Game.TickCount mod PLACE_EVERY = 0) then
      if (ClimbFlags and CF_FIXED_START) <> 0 then KeepAtStart(Game.TickCount);
  end;
end;

{ the server changes the map: everybody respawns twice on the new one, then OnAfterMapChange }
procedure ChangeMap(const Name: string; const X: array of Single);
begin
  Inc(Game.TickCount);
  SetMap(Name, X);
  Send(ToGame, 1, 0, 0);
  ServerRespawn(True);
  ServerRespawn(True);
  ClimbOwnOn[P] := False;
  WatchStart(P, Game.TickCount, PLACE_TICKS_MAP);
  PausePlace(P, Game.TickCount);
end;

{ a fresh player on a map with one start at 0,0, his game with the delay Ticks and the time Load for a map }
procedure Fresh(Delay, Load: Integer);
begin
  ToGame := nil;
  ToServer := nil;
  Lag := Delay;
  LoadTicks := Load;
  WalkAfter := 0;
  Loading := False;
  Players[P].Ping := Delay * 2 * 1000 div 60;
  Players[P].Active := True;
  Players[P].Alive := True;
  Players[P].Flagger := False;
  Players[P].Team := TEAM_ALPHA;
  ClimbSpawnTeam[P] := TEAM_ALPHA;
  ClimbOwnOn[P] := False;
  PlaceUntil[P] := 0;
  SetMap('old', [0]);
  ReadClimbStarts();
  Players[P].X := 0;
  Players[P].Y := 0;
  CX := 0;
  CY := 0;
  StandsSince := Game.TickCount;
  Ticks(60);
  Respawns := 0;
  TakenBack := 0;
end;

function AtStart: Boolean;
begin
  Result := Sqr(Players[P].X - ClimbStartX[TEAM_ALPHA]) + Sqr(Players[P].Y - ClimbStartY[TEAM_ALPHA]) <= Sqr(PLACE_NEAR);
end;

{ the routines here are those of main.pas }
procedure TestSame;
var
  MainPas, Own, Code: string;
  k, From, Till: LongInt;
const
  NAMES: array[0..6] of string = ('PLACE_TICKS_MAP = 600;', 'PLACE_TICKS_JOIN = 180;', 'PLACE_EVERY = 6;',
    'PLACE_PAUSE = 12;', 'PLACE_MOVES_MAX = 3;', 'PLACE_NEAR = 48;', 'PLACE_JUMP = 100;');
begin
  { the runner starts the tests in source_dll; main.pas lies one level up }
  MainPas := ReadText('..' + PathDelim + 'main.pas');
  Own := ReadText('tests' + PathDelim + 'test_climb_start.pas');
  Check('main.pas and this test found', (MainPas <> '') and (Own <> ''));
  for k := 0 to High(NAMES) do
    Check('main.pas: ' + NAMES[k], Pos('  ' + NAMES[k] + #10, MainPas) > 0);
  From := Pos('{ ---- main.pas: from here ---- }'#10, Own) + 34;
  Till := Pos(#10'end;'#10, Own, From);
  while (Till > 0) and (Till < Pos('{ ---- main.pas: to here ---- }'#10, Own)) do
  begin
    Code := Trim(Copy(Own, From, Till + 6 - From));
    Check('main.pas has ' + Copy(Code, 1, Pos('(', Code) - 1) + ' as tested here', Pos(#10 + Code + #10, MainPas) > 0);
    From := Till + 6;
    Till := Pos(#10'end;'#10, Own, From);
  end;
  Code := Copy(MainPas, Pos('procedure HandleClock(Ticks: Integer);', MainPas), MaxInt);
  Check('main.pas looks in every sixth tick, with FixedStart only',
    Pos('    if (Tick <= PlaceEnd) and (Tick mod PLACE_EVERY = 0) then'#10 +
    '      if (ClimbFlags and CF_FIXED_START) <> 0 then KeepAtStart(Tick);'#10, Code) > 0);
  Code := Copy(MainPas, Pos('procedure HandleAfterMapChange(', MainPas), MaxInt);
  Check('main.pas follows a respawn of the server on the next tick',
    Pos('      ClimbResets(Resets);'#10'    if FollowAny then'#10'      FollowRespawns();'#10, MainPas) > 0);
  Check('... but none of R, of a change of the team, or without a place for him',
    Pos('  if ClimbHandler[ID] and not Resurrect[ID] and (JoinTick[ID] <> RespawnTick[ID]) then'#10, MainPas) > 0);
  Check('... from a map change on', Pos('      WatchStart(i, MapChangeTick, PLACE_TICKS_MAP);'#10 +
    '      PausePlace(i, MapChangeTick);'#10, Code) > 0);
  Check('a script that is loaded in the middle of a map keeps the saves', Pos('  ClimbStartMap := Game.CurrentMap;'#10 +
    '  ClimbTeamKnown := False;'#10, MainPas) > 0);
  Code := Copy(MainPas, Pos('procedure FixJoinSpawns(', MainPas), 1200);
  Check('a joining player given another team respawns on a climb server',
    Pos('                  ClimbRespawn(Players[i], 0);'#10, Code) > 0);
  Code := Copy(MainPas, Pos('procedure FindClimbStart(', MainPas), 1200);
  Check('nobody changes the team before the library named that of the new map',
    Pos('        if ClimbTeamKnown and Players[i].Human ', Code) > 0);
end;

procedure TestStands;
var
  n, k, Bad, Often, Wrong, BadSaved: Integer;
  V: TVector;
begin
  { whatever the delay (to 800 ms there and back) and the time his game takes, and whichever start it picks }
  Bad := 0;
  Often := 0;
  Wrong := 0;
  for n := 0 to 2999 do
  begin
    Fresh(n mod 25, (n div 25) mod 31 * 4);
    KeepsRespawn := Odd(n div 775);
    ChangeMap('new', [2000, 2600, 900]);
    { the change tick already: not a place of the old map }
    if not AtStart then
      Inc(Wrong);
    Ticks(PLACE_TICKS_MAP);
    if not AtStart then
      Inc(Bad);
    if PlaceMoves[P] > 2 then
      Inc(Often);
  end;
  Check(Format('a map change: at the start of the new map in the tick of the change (%d are not)', [Wrong]), Wrong = 0);
  Check(Format('... and there after 10 seconds, whatever his game did (%d are not)', [Bad]), Bad = 0);
  Check(Format('... put back twice at most (%d more often)', [Often]), Often = 0);

  { a map with one start: his game is right by itself; nobody on his way is taken back (to 330 ms) }
  Bad := 0;
  for n := 0 to 999 do
  begin
    Fresh(n mod 11, (n div 11) mod 31 * 4);
    KeepsRespawn := False;
    ChangeMap('single', [2000]);
    WalkAfter := 20;
    Ticks(PLACE_TICKS_MAP);
    if (TakenBack > 0) or (Players[P].X < 2100) then
      Inc(Bad);
  end;
  Check(Format('a map with one start: who walks off is let go (%d were taken back)', [Bad]), Bad = 0);

  { joining: the server puts him at any start and asks for no place }
  Bad := 0;
  Often := 0;
  for n := 0 to 999 do
  begin
    Fresh(n mod 25, 10);
    SetMap('joined', [2000, 2600, 900]);
    ReadClimbStarts();
    ServerRespawn(False);
    CX := Players[P].X;
    CY := Players[P].Y;
    ToGame := nil;
    ToServer := nil;
    WatchStart(P, Game.TickCount, PLACE_TICKS_JOIN);
    PlaceNext[P] := Game.TickCount + 2;
    Respawns := 0;
    Ticks(300);
    if not AtStart then
      Inc(Bad);
    if Respawns > 1 then
      Inc(Often);
  end;
  Check(Format('joining: at the first start (%d are not), put there once at most (%d more often)', [Bad, Often]),
    (Bad = 0) and (Often = 0));

  { SAVE }
  Fresh(3, 10);
  ClimbOwnOn[P] := True;
  ClimbOwnX[P] := 700;
  ClimbOwnY[P] := 30;
  V := HandleClimbBeforeRespawn(Players[P]);
  Check('SAVE: back at the last save', (V.X = 700) and (V.Y = 30));
  SetMap('next', [2000, 2600]);
  V := HandleClimbBeforeRespawn(Players[P]);
  Check('SAVE: a save of the map before is no place on the next', (V.X = 2000) and not ClimbOwnOn[P]);
  WatchStart(P, Game.TickCount, PLACE_TICKS_MAP);
  Players[P].X := 5000;
  ClimbOwnOn[P] := True;
  Respawns := 0;
  Ticks(12);
  Check('SAVE: a save on the new map ends the looking', (Respawns = 0) and (PlaceUntil[P] = 0));

  { SAVE: he falls out of the map. His game puts him at a start first or last, whatever the delay (to 800 ms) }
  for k := 0 to 1 do
  begin
    Bad := 0;
    Follows := k = 0;
    for n := 0 to 999 do
    begin
      Fresh(n mod 25, 10);
      SetMap('fall', [2000, 2600, 900]);
      ReadClimbStarts();
      ClimbOwnOn[P] := True;
      ClimbOwnX[P] := 5000;
      ClimbOwnY[P] := 30;
      GameFalls := Game.TickCount + 10;
      ServerFalls := GameFalls + (n div 25) mod 32 - 6;
      Ticks(150);
      if (Players[P].X <> 5000) or (Players[P].Y <> 30) then
        Inc(Bad);
    end;
    GameFalls := 0;
    ServerFalls := 0;
    if Follows then
      Check(Format('SAVE: out of the map, back at the save (%d are not)', [Bad]), Bad = 0)
    else
      Check(Format('... which the server alone does not manage (%d of 1000 stand at a start)', [Bad]), Bad > 900);
  end;

  { without a start of ours the server's pick stays }
  Fresh(3, 10);
  Players[P].X := 77;
  Players[P].Y := 88;
  ClimbSpawnTeam[P] := 2;
  V := HandleClimbBeforeRespawn(Players[P]);
  BadSaved := Ord((V.X <> 77) or (V.Y <> 88));
  ClimbSpawnTeam[P] := TEAM_ALPHA;
  ClimbFlags := CF_ACTIVE;
  V := HandleClimbBeforeRespawn(Players[P]);
  Inc(BadSaved, Ord((V.X <> 77) or (V.Y <> 88)));
  ClimbFlags := CF_ACTIVE or CF_FIXED_START;
  Check('no start of the team, or FixedStart = 0: the place the server picked', BadSaved = 0);
end;

begin
  RandSeed := 20261228;
  Players[P] := TActivePlayer.Create;
  Players[P].ID := P;
  HumanCount := 1;
  HumanList[1] := P;
  ClimbFlags := CF_ACTIVE or CF_FIXED_START;
  TestSame;
  TestStands;
  WriteLn;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Ord(Failures > 0));
end.
