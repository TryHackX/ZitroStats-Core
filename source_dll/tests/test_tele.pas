program test_tele;

{ zs_tele (7.13.0): the text of a set, the shapes and their label points, !tplist, the events of a run and the
  steps they excuse, the store, and the game thread - an event, its confirmation with the ping, a move again
  after a late packet, the protection after leaving an object, a two-way tunnel landing in its other end, pads,
  the key and the flag. }

{$mode objfpc}{$H+}

uses
  SysUtils, Classes, Math, zs_types, zs_mem, zs_climb_replay, zs_tele;

var
  Failures: LongInt = 0;
  Checks: LongInt = 0;
  Got: array of TZSEvent;

procedure Check(Cond: Boolean; const What: AnsiString);
begin
  Inc(Checks);
  if Cond then
    WriteLn('[ OK ] ', What)
  else
  begin
    WriteLn('[FAIL] ', What);
    Inc(Failures);
  end;
end;

procedure Capture(var E: TZSEvent);
begin
  SetLength(Got, Length(Got) + 1);
  Got[High(Got)] := E;
end;

function LastOf(Kind: LongInt; out E: TZSEvent): Boolean;
var
  k: LongInt;
begin
  for k := High(Got) downto 0 do
    if Got[k].I[0] = Kind then
    begin
      E := Got[k];
      Exit(True);
    end;
  E := Default(TZSEvent);
  Result := False;
end;

const
  RUINS = 'v2;14;1a2b3c4d;' +
    'T,A,a,a,10,10,c,120.5,-340,40,900,-120;' +
    'T,B1,k,n,10,15,r,10,20,64,32,420,-40;' +
    'T,B2,k,n,10,15,p,3,400,0,440,0,420,30,42,70;' +
    'T,C,a,f,10,20,p,6,1000,-500,1080,-500,1080,-480,1020,-480,1020,-420,1000,-420,1500,-900;' +
    'P,P1,a,a,10,s,45,80,c,300,-50,24;' +
    'P,P2,k,f,10,m,90,15,r,500,-80,48,16;' +
    'P,P3,a,n,10,s,180,110,p,3,-200,100,-160,100,-180,60';
  PLAY = 'v2;7;;' +
    'T,A,a,a,10,10,c,0,0,20,1000,0;' +
    'T,B1,a,a,5,10,r,2000,-20,40,40,3000,0;' +
    'T,B2,a,a,5,10,r,2980,-20,40,40,2020,0;' +
    'T,K,k,a,0,10,c,-500,0,20,-1000,0;' +
    'T,N,a,n,0,10,c,0,500,20,0,1500;' +
    'P,P1,a,a,0,s,90,60,c,500,500,20;' +
    'P,P2,a,a,0,m,0,20,c,800,800,20';

var
  S: TTeleSet;
  Sets: TTeleSetArray;
  Why: AnsiString;
  Lines: TStringArray;
  Ev, Ev2: TTeleEventArray;
  F: TTapeFrameArray;
  Skip: TTapeSkip;
  E: TZSEvent;
  Store: TTeleStore;
  Item: TTeleStored;
  k, m, Mask, n: LongInt;
  VX, VY, X, Y: Single;
  Txt: AnsiString;

function Soldier(PX, PY, PVX, PVY: Single; Keys: LongInt = 0; Holded: LongInt = 0): TMemSoldier;
begin
  Result := Default(TMemSoldier);
  Result.Active := True;
  Result.Alive := True;
  Result.Human := True;
  Result.Team := 1;
  Result.X := PX;
  Result.Y := PY;
  Result.VX := PVX;
  Result.VY := PVY;
  Result.Keys := Keys;
  Result.Holded := Holded;
end;

{ one tick of a player: the frame, then what main.pas does with the mask }
function Tick(Slot, T: LongInt; PX, PY: Single; PVX: Single = 0; PVY: Single = 0; Keys: LongInt = 0;
  Holded: LongInt = 0; Ping: LongInt = 0): Boolean;
var
  M: LongInt;
begin
  Result := TeleFrame(Slot, T, Soldier(PX, PY, PVX, PVY, Keys, Holded), True);
  M := TeleTakeMask;
  Mask := M;
  if M and LongInt(LongWord(1) shl (Slot - 1)) <> 0 then
    TeleDone(Slot, T, 1, Ping);
end;

function TeleParseOk(const Txt: AnsiString): TTeleSet;
var
  W: AnsiString;
begin
  if not TeleParse(Txt, Result, W) then
  begin
    WriteLn('[FAIL] the set ', Txt, ': ', W);
    Inc(Failures);
  end;
end;

{ the text of a set again from the numbers it was read as }
function Written(const S: TTeleSet): AnsiString;

  function N(V: Single): AnsiString;
  begin
    Result := FormatFloat('0.#', V, TeleFS);
  end;

const
  FLAG: array[TFR_ANY..TFR_FLAG] of Char = ('a', 'n', 'f');
var
  O: TTeleObject;
  k, i: LongInt;
begin
  Result := Format('v2;%d;%s', [S.Id, S.Geo]);
  for k := 0 to High(S.Objects) do
  begin
    O := S.Objects[k];
    Result := Result + Format(';%s,%s,%s,%s,%d,', [Copy('TP', O.Kind, 1), O.Name, Copy('ak', Ord(O.Key) + 1, 1),
      FLAG[O.FlagRule], O.Arm10]);
    if O.Kind = TO_TUNNEL then
      Result := Result + IntToStr(O.K10)
    else if O.PadBoost then
    begin
      Result := Result + 'b';
      if (O.BoostX <> 'a') or (O.BoostY <> 'a') then
        Result := Result + O.BoostX + O.BoostY;
      Result := Result + Format(',%d,%d', [O.Value10, O.ValueY10]);
    end
    else
      Result := Result + Format('%s,%d,%d', [Copy('ms', Ord(O.PadSet) + 1, 1), O.Angle, O.Value10]);
    case O.Shape.Kind of
      TS_CIRCLE: Result := Result + Format(',c,%s,%s,%s', [N(O.Shape.X), N(O.Shape.Y), N(O.Shape.R)]);
      TS_RECT: Result := Result + Format(',r,%s,%s,%s,%s', [N(O.Shape.X), N(O.Shape.Y), N(O.Shape.W), N(O.Shape.H)]);
    else
      Result := Result + Format(',p,%d', [O.Shape.N]);
      for i := 0 to O.Shape.N - 1 do
        Result := Result + ',' + N(O.Shape.PX[i]) + ',' + N(O.Shape.PY[i]);
    end;
    if O.Kind = TO_TUNNEL then
      Result := Result + ',' + N(O.OutX) + ',' + N(O.OutY);
  end;
end;

{ the texts the website makes (its tests/website/tele_marks.php), one a line: read and written again as they were }
procedure WebsiteTexts;
var
  Lines: TStringList;
  Name, W: AnsiString;
  S: TTeleSet;
  k: LongInt;
begin
  Name := ExpandFileName('..' + PathDelim + 'tests' + PathDelim + 'website' + PathDelim + 'fixtures' + PathDelim +
    'tele' + PathDelim + 'cases.txt');
  if not FileExists(Name) then
  begin
    WriteLn('  (no ', Name, ': the texts of the website are not read)');
    Exit;
  end;
  Lines := TStringList.Create;
  try
    Lines.LoadFromFile(Name);
    Check(Lines.Count >= 8, 'the texts of the website');
    for k := 0 to Lines.Count - 1 do
      Check(TeleParse(Lines[k], S, W) and (Written(S) = Lines[k]), 'as the website wrote it: ' + Lines[k] + ' (' + W + ')');
  finally
    Lines.Free;
  end;
end;

procedure Frames(out A: TTapeFrameArray; const Xs: array of Single);
var
  k: LongInt;
begin
  SetLength(A, Length(Xs));
  for k := 0 to High(Xs) do
  begin
    A[k] := Default(TTapeFrame);
    A[k].Tick := 500 + k;
    A[k].X := Xs[k];
    A[k].Y := 0;
    A[k].State := TF_VEL;
    A[k].VX := 3;
  end;
end;

begin
  WebsiteTexts;
  { ---------------- the text ---------------- }
  Check(TeleParse(RUINS, S, Why), 'the set of the plan parses (' + Why + ')');
  Check((S.Id = 14) and (S.Geo = '1a2b3c4d') and (S.Tunnels = 3) and (S.Pads = 3) and (Length(S.Objects) = 7),
    'set 14: 3 tunnels (4 directions), 3 pads');
  k := TeleObjectByName(S, 'B2');
  Check((k >= 0) and S.Objects[k].Key and (S.Objects[k].FlagRule = TFR_NOFLAG) and (S.Objects[k].K10 = 15) and
    (S.Objects[k].Arm10 = 10), 'B2: key, without the flag, x1.5, 1.0 s');
  k := TeleObjectByName(S, 'P2');
  Check((k >= 0) and not S.Objects[k].PadSet and (S.Objects[k].Angle = 90) and (S.Objects[k].Value10 = 15),
    'P2 multiplies x1.5 at 90 degrees');
  Check(not TeleParse('v2;1;;T,A,a,a,10,10,c,0,0,20,5,5;T,B1,a,a,10,10,c,100,0,20,5,5', S, Why), 'B1 without B2: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,51,10,c,0,0,20,5,5', S, Why), 'protection over 5.0 s: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,10,41,c,0,0,20,5,5', S, Why), 'speed over x4.0: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,10,10,p,4,0,0,10,10,10,0,0,10,5,5', S, Why), 'a polygon that crosses itself: ' + Why);
  Check(not TeleParse('v2;1;;P,P1,a,a,10,s,45,4,c,0,0,20', S, Why), 'a pad under 0.5 px/tick: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,10,10,c,0,0,20,5,5;T,A,a,a,10,10,c,90,0,20,5,5', S, Why), 'a name twice: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,10,10,c,0,0,20,5,5;x', S, Why), 'a broken object: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,10,10,c,0,0,20,5,5 ', S, Why), 'a character outside the format: ' + Why);
  Check(not TeleParse('v2;1;;T,A,a,a,10,10,c,1e3,0,20,5,5', S, Why), 'no exponents: ' + Why);

  { ---------------- the shapes ---------------- }
  TeleParse(RUINS, S, Why);
  k := TeleObjectByName(S, 'C');
  Check(not TeleInShape(S.Objects[k].Shape, S.Objects[k].Shape.CX, S.Objects[k].Shape.CY),
    'the centroid of the L lies outside it');
  Check(SameValue(S.Objects[k].Shape.LX, 1010, 0.01) and SameValue(S.Objects[k].Shape.LY, S.Objects[k].Shape.CY, 0.01),
    'its label: the middle of the widest piece at the centroid''s height (v2.1 #6)');
  Check(TeleInShape(S.Objects[k].Shape, 1000, -450) and TeleInShape(S.Objects[k].Shape, 1050, -490) and
    not TeleInShape(S.Objects[k].Shape, 1050, -450), 'inside the L, outside its corner');
  Check(SameValue(TeleShapeDistance(S.Objects[k].Shape, 1050, -450), 30, 0.01), 'the distance to the L');
  k := TeleObjectByName(S, 'B1');
  Check(TeleInShape(S.Objects[k].Shape, 10, 20) and TeleInShape(S.Objects[k].Shape, 74, 52) and
    not TeleInShape(S.Objects[k].Shape, 75, 30), 'a rectangle with its edges');
  Check(TeleFind(S, 120.5, -305) = TeleObjectByName(S, 'A'), 'the circle of A with its edge');

  { ---------------- !tplist ---------------- }
  Lines := TeleListLines(S, 'climb_Ruins', 'weapon-change key');
  Check(Length(Lines) = 5, 'five lines');
  if Length(Lines) = 5 then
  begin
    Check(Lines[0] = 'Tele on climb_Ruins, set #14: 3 tunnels, 3 pads. K = weapon-change key, F = with the flag only, ' +
      'N = without the flag only, x = speed multiplier', 'the header');
    Check(Lines[1] = 'A:IN       120.5   -340.0               A:OUT      900.0   -120.0               ' +
      'B1:IN       42.0     36.0 K N x1.5      B1:OUT     420.0    -40.0', 'tunnels, line 1: ' + Lines[1]);
    Check(Lines[2] = 'B2:IN      420.0     10.0 K N x1.5      B2:OUT      42.0     70.0               ' +
      'C:IN      1010.0   -472.9 F x2.0        C:OUT     1500.0   -900.0', 'tunnels, line 2: ' + Lines[2]);
    Check(Lines[3] = 'Pads: angle (0 = right, 90 = up), power in px/tick or x = multiplier along the angle', 'the pads');
    Check(Lines[4] = 'P1         300.0    -50.0  45  8.0      P2         524.0    -72.0  90 x1.5 K F  ' +
      'P3        -180.0     86.7 180 11.0 N', 'pads: ' + Lines[4]);
  end;
  Check(TelePointCount(S) = 14, 'fourteen points for /showtele');
  TelePoint(S, 2 * TeleObjectByName(S, 'B1'), X, Y, Txt);
  Check((Txt = '. B1:IN K N x1.5') and SameValue(X, 42, 0.01), 'the point of B1:IN');
  TelePoint(S, 2 * TeleObjectByName(S, 'P1') + 1, X, Y, Txt);
  Check((Txt = '.') and SameValue(X, 300 + 32 * Cos(Pi / 4), 0.01) and SameValue(Y, -50 - 32 * Sin(Pi / 4), 0.01),
    'the head of P1''s arrow');

  { ---------------- velocities ---------------- }
  TeleVelocity(S.Objects[TeleObjectByName(S, 'C')], 8, -2, VX, VY);
  Check(SameValue(VX, 11, 0.001) and SameValue(VY, -2.75, 0.001), 'x2.0 of (8, -2) is held to 11 a side, its way kept');
  TeleVelocity(S.Objects[TeleObjectByName(S, 'P1')], 3, 3, VX, VY);
  Check(SameValue(VX, 8 * Cos(Pi / 4), 0.001) and SameValue(VY, -8 * Sin(Pi / 4), 0.001), 'P1 gives 8 at 45 degrees');
  Check(not TeleVelocity(S.Objects[TeleObjectByName(S, 'P2')], 2, 3, VX, VY), 'P2 flown down does nothing');
  Check(TeleVelocity(S.Objects[TeleObjectByName(S, 'P2')], 2, -4, VX, VY) and SameValue(VX, 2, 0.001) and
    SameValue(VY, -6, 0.001), 'P2 makes the part along it x1.5, the rest stays');
  Check((TeleCodeName(TeleCode(S.Objects[TeleObjectByName(S, 'B2')])) = 'B2') and
    (TeleCodeName(TeleCode(S.Objects[TeleObjectByName(S, 'P3')])) = 'P3') and
    (TeleCodeName(TeleCode(S.Objects[TeleObjectByName(S, 'A')])) = 'A'), 'object numbers there and back');

  { ---------------- the boost zone (7.16.0) ---------------- }
  Check(TeleParse('v2;15;;P,P1,a,a,10,b,15,12,r,0,0,40,40;P,P2,k,a,0,b,20,20,c,200,0,30', S, Why),
    'boost zones parse (' + Why + ')');
  k := TeleObjectByName(S, 'P1');
  Check((k >= 0) and S.Objects[k].PadBoost and not S.Objects[k].PadSet and (S.Objects[k].Value10 = 15) and
    (S.Objects[k].ValueY10 = 12) and (S.Pads = 2), 'P1: a boost x1.5 across, x1.2 up and down');
  Check(not TeleParse('v2;15;;P,P1,a,a,10,b,41,10,r,0,0,40,40', S, Why), 'a boost over x4.0: ' + Why);
  Check(not TeleParse('v2;15;;P,P1,a,a,10,x,15,12,r,0,0,40,40', S, Why), 'an unknown mode: ' + Why);
  Check(TeleParse('v2;15;;P,P1,a,a,10,b,15,12,r,0,0,40,40;P,P2,k,a,0,b,20,20,c,200,0,30', S, Why), 'parse again');
  Check(TeleVelocity(S.Objects[TeleObjectByName(S, 'P1')], -4, -2, VX, VY) and SameValue(VX, -6, 0.001) and
    SameValue(VY, -2.4, 0.001), 'P1 makes (-4, -2) (-6, -2.4): its way kept');
  Check(TeleVelocity(S.Objects[TeleObjectByName(S, 'P2')], 3, 8, VX, VY) and SameValue(VX, 4.125, 0.001) and
    SameValue(VY, 11, 0.001), 'P2 x2.0 of (3, 8) is held to 11 a side');
  Check(not TeleVelocity(S.Objects[TeleObjectByName(S, 'P1')], 0.3, 0.2, VX, VY) and SameValue(VX, 0.3, 0.001),
    'a boost does nothing when he hardly moves');
  Lines := TeleListLines(S, 'climb_Boost', 'weapon-change key');
  Check((Length(Lines) = 3) and (Lines[1] = 'Pads: angle (0 = right, 90 = up), power in px/tick or x = multiplier ' +
    'along the angle, B = boost: the whole speed times x (across/up and down)'), 'the boost legend');
  if Length(Lines) = 3 then
    Check(Lines[2] = 'P1          20.0     20.0   B x1.5/1.2  P2         200.0      0.0   B x2.0 K', 'boosts: ' + Lines[2]);
  TelePoint(S, 2 * TeleObjectByName(S, 'P1'), X, Y, Txt);
  Check(Txt = '. P1 B x1.5/1.2', 'the label of a boost: ' + Txt);
  TelePoint(S, 2 * TeleObjectByName(S, 'P1') + 1, X, Y, Txt);
  Check((Txt = '.') and SameValue(X, 20, 0.01) and SameValue(Y, 20, 0.01), 'a boost''s second dot on its label');

  { 7.17.0: a way of its own for each part of a boost - across a/l/r, up and down a/u/d ("b" = "baa") }
  Check(not TeleParse('v2;16;;P,P1,a,a,10,bxu,20,25,r,0,0,40,40', S, Why) and
    not TeleParse('v2;16;;P,P1,a,a,10,bau1,20,25,r,0,0,40,40', S, Why) and
    not TeleParse('v2;16;;P,P1,a,a,10,bu,20,25,r,0,0,40,40', S, Why) and
    not TeleParse('v2;16;;P,P1,a,a,10,sau,90,25,r,0,0,40,40', S, Why), 'a boost with a wrong way: ' + Why);
  Check(TeleParse('v2;16;;P,P1,a,a,10,bau,20,25,r,0,0,40,40;P,P2,a,a,10,bra,20,10,r,100,0,40,40;' +
    'P,P3,a,a,10,bld,10,20,r,200,0,40,40;P,P4,a,a,10,baa,15,15,r,300,0,40,40', S, Why), 'boosts with ways parse (' + Why + ')');
  k := TeleObjectByName(S, 'P1');
  Check((k >= 0) and S.Objects[k].PadBoost and (S.Objects[k].BoostX = 'a') and (S.Objects[k].BoostY = 'u'), 'P1: up only');
  Check(TeleVelocity(S.Objects[k], -3, -2, VX, VY) and SameValue(VX, -6, 0.001) and SameValue(VY, -5, 0.001),
    'up only, going up: both parts');
  Check(TeleVelocity(S.Objects[k], -3, 2, VX, VY) and SameValue(VX, -6, 0.001) and SameValue(VY, 2, 0.001),
    'up only, falling: across only, the fall stays');
  k := TeleObjectByName(S, 'P2');
  Check(not TeleVelocity(S.Objects[k], -3, 1, VX, VY) and SameValue(VX, -3, 0.001) and SameValue(VY, 1, 0.001),
    'right only (x1.0 up and down), going left: nothing');
  Check(TeleVelocity(S.Objects[k], 3, 1, VX, VY) and SameValue(VX, 6, 0.001) and SameValue(VY, 1, 0.001),
    'right only, going right');
  Check(not TeleVelocity(S.Objects[k], 0.4, 1, VX, VY), 'right only, 0.4 to the right is not going right');
  k := TeleObjectByName(S, 'P3');
  Check(TeleVelocity(S.Objects[k], 0, 3, VX, VY) and SameValue(VX, 0, 0.001) and SameValue(VY, 6, 0.001),
    'left and down only, falling');
  Check(not TeleVelocity(S.Objects[k], 0, -3, VX, VY), 'left and down only, going up: nothing');
  Check(TeleVelocity(S.Objects[TeleObjectByName(S, 'P4')], 2, -2, VX, VY) and SameValue(VX, 3, 0.001) and
    SameValue(VY, -3, 0.001), 'baa as b');
  Lines := TeleListLines(S, 'climb_Boost', 'weapon-change key');
  Check((Length(Lines) = 3) and (Pos(', B = boost: speed times x (across/up+down; < > ^ v = that way only)', Lines[1]) > 0)
    and (Length(Lines[1]) <= 160), 'the legend of the ways');
  if Length(Lines) = 3 then
    Check((Pos('  B^ x2.0/2.5', Lines[2]) > 0) and (Pos('  B> x2.0/1.0', Lines[2]) > 0) and
      (Pos(' B<v x1.0/2.0', Lines[2]) > 0) and (Pos('   B x1.5', Lines[2]) > 0), 'ways in the list: ' + Lines[2]);
  TelePoint(S, 2 * TeleObjectByName(S, 'P1'), X, Y, Txt);
  Check(Txt = '. P1 B^ x2.0/2.5', 'the label of a boost up only: ' + Txt);
  Check(TeleParse(RUINS, S, Why), 'the set of the plan again');

  { ---------------- the events of a run ---------------- }
  SetLength(Ev, 2);
  Ev[0] := Default(TTeleEvent);
  Ev[0].Tick := 5; Ev[0].Name := 'A'; Ev[0].SetId := 7; Ev[0].Window := 30; Ev[0].Confirm := 3;
  Ev[1] := Default(TTeleEvent);
  Ev[1].Tick := 40; Ev[1].Pad := True; Ev[1].Name := 'P1'; Ev[1].SetId := 7; Ev[1].Retries := 1; Ev[1].Window := 30;
  Ev[1].Confirm := -1;
  Txt := TeleEventsText(Ev);
  Check(Txt = '5,t,A,7,0,30,3;40,p,P1,7,1,30,-1', 'the events as text: ' + Txt);
  Check(TeleEventsParse(Txt, Ev2) and (Length(Ev2) = 2) and Ev2[1].Pad and (Ev2[1].Confirm = -1) and
    (Ev2[0].Window = 30), 'and back');
  Check(not TeleEventsParse('5,t,A,7,0,30', Ev2) and not TeleEventsParse('5,x,A,7,0,30,3', Ev2), 'broken events');

  Check(TeleParse(PLAY, S, Why), 'the test set parses (' + Why + ')');
  SetLength(Sets, 1);
  Sets[0] := S;
  { moving right at 3 a tick; the tunnel A takes him from x = 15 to its exit at 1000; a late packet puts him back
    once; much later another jump }
  Frames(F, [0, 3, 6, 9, 12, 15, 1003, 1006, 18, 1009, 1012, 1015, 1018, 1021, 1024, 1027, 1030, 1033, 1036, 1039,
    1042, 1045, 1048, 1051, 1054, 1057, 1060, 1063, 1066, 1069, 1072, 1075, 1078, 1081, 1084, 1087, 1090, 1093, 1096,
    1099, 1102, 1105, 1108, 1111, 1500]);
  F[6].State := F[6].State or TF_TELE;
  SetLength(Ev, 1);
  Skip := TeleOfficialSteps(F, Ev, Sets, 16);
  Check(Skip[6] and Skip[8] and Skip[9] and not Skip[5] and not Skip[44], 'the jump, the late packet and its repair');
  Check(SameValue(TapeMaxStep(F, nil, Skip), 389, 0.01), 'the longest step left is the jump after the window');
  Check(TapeMaxStep(F) > 980, 'without the events the jump counts');
  Ev[0].SetId := 8;
  Skip := TeleOfficialSteps(F, Ev, Sets, 16);
  Check(not Skip[6], 'an event of a set not known excuses nothing');
  Ev[0].SetId := 7;
  Ev[0].Name := 'B1';
  Skip := TeleOfficialSteps(F, Ev, Sets, 16);
  Check(not Skip[6], 'another tunnel''s event excuses nothing');

  { ---------------- the store ---------------- }
  Store := TTeleStore.Create;
  try
    Store.Put('Climb_X', 3, 'AB', 'v2;3;ab;T,A,a,a,10,10,c,0,0,20,5,5');
    Store.Put('climb_x', 5, 'ab', 'v2;5;ab;T,A,a,a,10,10,c,0,0,30,5,5');
    Store.SetOff('climb_y', True);
    Txt := Store.SaveText;
    Store.Clear;
    Check(Store.LoadText(Txt + 'set'#9'climb_z'#9'9'#9'x'#9'broken'#10) = 3, 'the file back, the broken line left out');
    Check((Store.Skipped = 1) and (Store.SkippedWhy = 'line 5: format (v2;id;geo;...)') and (Store.Count = 2) and
      (Store.MapCount = 1), '... and named: ' + Store.SkippedWhy);
    Check(Store.SaveText = Txt, 'the same file again');
    Check((Store.LoadText('of'#9'climb_x'#10#10'# by hand'#10'set'#9'climb_z'#9'9'#9#9'v2;8;;T,A,a,a,10,10,c,0,0,20,5,5') = 0) and
      (Store.Skipped = 2) and (Store.SkippedWhy = 'line 1: fields (set, map, number, revision, text)'),
      'an empty line and one that begins with # are no mistakes');
    Check((Store.LoadText('set'#9'climb_z'#9'9'#9#9'v2;8;;T,A,a,a,10,10,c,0,0,20,5,5') = 0) and
      (Store.SkippedWhy = 'line 1: set number'), 'another number in the text');
    Check((Store.LoadText(Txt) = 3) and (Store.Skipped = 0) and (Store.SkippedWhy = ''), 'a good file leaves nothing out');
    Check(Store.LoadText(Copy(Txt, Length(TELE_HEAD) + 2, MaxInt)) = 3, 'an older file has no first line of its own');
    Check(Store.Current('CLIMB_X', Item) and (Item.Id = 5) and Store.Find('climb_x', 3, Item) and
      Store.IsOff('Climb_Y') and not Store.IsOff('climb_x'), 'the newest version, an old one, a map switched off');
    for k := 1 to TELE_KEEP_VERSIONS + 5 do
      Store.Put('climb_w', k, '', Format('v2;%d;;T,A,a,a,10,10,c,0,0,20,5,5', [k]));
    Check(not Store.Find('climb_w', 5, Item) and Store.Find('climb_w', 6, Item) and Store.Current('climb_w', Item) and
      (Item.Id = TELE_KEEP_VERSIONS + 5), 'the oldest versions of a map go');
  finally
    Store.Free;
  end;

  { ---------------- the game thread ---------------- }
  TelePush := @Capture;
  TeleOn := 1;
  TelePublish(S);
  Check(not Tick(1, 100, -100, 0, 3, 0), 'outside: nothing');
  Check(Tick(1, 101, -10, 0, 3, 0) and (Mask = 1), 'into A: an event, slot 1 in the mask');
  Check(LastOf(CL_TELE, E) and (E.I[1] = TeleCode(S.Objects[0])) and (E.I[2] = 7) and (E.I[3] = 30) and
    (E.Tick = 101) and SameValue(E.F[0], -10, 0.01) and SameValue(E.F[2], 1000, 0.01) and SameValue(E.F[6], 3, 0.01),
    'CL_TELE: A, set 7, window 30, from -10 to 1000 at 3 a tick');
  Check(TeleBusy(1) and TeleTakeMark(1) and not TeleTakeMark(1), 'in progress; the next tape frame is marked once');
  Tick(1, 102, 1003, 0, 3, 0);
  Tick(1, 103, 1006, 0, 3, 0);
  Check(TeleBusy(1), 'not confirmed before ping + 3 ticks');
  Tick(1, 104, 1009, 0, 3, 0);
  Check(not TeleBusy(1) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED) and (E.I[4] = 3) and (E.I[2] = 0),
    'confirmed after 3 ticks, no move again');
  { A worked: it waits until he left it and 1.0 s went by (and at least to the end of its window) }
  Check(not Tick(1, 150, 0, 0, 3, 0), 'back in A within its protection: nothing');
  Tick(1, 151, -100, 0);
  Check(not Tick(1, 205, 0, 0, 3, 0), 'back in A 0.9 s after leaving it: nothing, it waits again');
  Tick(1, 206, -100, 0);
  Check(not Tick(1, 265, 0, 0, 3, 0), '59 ticks after leaving: still nothing');
  Tick(1, 266, -100, 0);
  Check(Tick(1, 327, 0, 0, 3, 0), 'a full second after leaving it: A works again');
  TeleCancel(1, 328);
  Check(not TeleBusy(1) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_ABORTED), 'R: the event ends');

  { a two-way tunnel: B1 lands him in B2, which waits until he left it and 0.5 s went by }
  Tick(2, 99, 1900, 0, 2, 0);
  Check(Tick(2, 100, 2010, 0, 2, 0), 'into B1');
  for k := 101 to 110 do
    Check(not Tick(2, k, 3000 + (k - 100) * 2, 0, 2, 0), 'in B2 after landing, tick ' + IntToStr(k));
  Check(not TeleBusy(2), 'B1 confirmed');
  Tick(2, 120, 3100, 0);
  Check(not Tick(2, 140, 3000, 0), 'back in B2 0.33 s after leaving it: nothing');
  Tick(2, 141, 3100, 0);
  Check(not Tick(2, 170, 3000, 0), 'and again 29 ticks after leaving it');
  Tick(2, 171, 3100, 0);
  Check(Tick(2, 202, 3000, 0), 'B2 works 31 ticks after leaving it');
  TeleCancel(2, 203);

  { a late packet with 40 ms of ping: K = 8 + 4, the window 39, a move again after 12 ticks at the source }
  Got := nil;
  Tick(3, 999, -100, 0, 3, 0);
  Check(Tick(3, 1000, -5, 0, 3, 0, 0, 0, 40), 'into A with 40 ms');
  Check(LastOf(CL_TELE, E) and (E.I[3] = 39) and (E.I[4] = 40), 'the window follows the ping');
  Tick(3, 1001, 1003, 0, 3, 0, 0, 0, 40);
  n := 0;
  for k := 1002 to 1012 do
  begin
    Tick(3, k, -4, 0, 0, 0, 0, 0, 40);
    if Mask <> 0 then
      Inc(n);
  end;
  Check((n = 1) and (Mask = 4), 'one move again, 12 ticks after the event');
  Check(TeleValue(3, 0) = 0, 'carried out');
  for k := 1013 to 1015 do
    Tick(3, k, 1004 + 3 * (k - 1013), 0, 3, 0, 0, 0, 40);
  Check(LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED) and (E.I[2] = 1) and (E.I[4] = 15) and (E.I[5] = 11) and
    (E.I[7] = 1000), 'confirmed after 15 ticks, 1 move again, 11 ticks back at the source');
  k := 0;
  for n := 0 to High(Got) do
    if Got[n].I[0] = CL_TELE then
      Inc(k);
  Check(k = 1, 'one CL_TELE for the event and its move again');

  { seen far from both ends: the event ends without a move again }
  Tick(4, 10, -100, 0, 3, 0);
  Tick(4, 11, -5, 0, 3, 0);
  Tick(4, 12, 1003, 0, 3, 0);
  Tick(4, 13, 700, -900, 3, 0);
  Check(not TeleBusy(4) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_ABORTED), 'elsewhere: the event is over');

  { pads }
  Tick(5, 10, 500, 560, 0, 0);
  Check(Tick(5, 11, 500, 515, 0, -1) and (Mask = 16) and (TeleValue(5, 0) = 0), 'P1: an event, carried out');
  Check(LastOf(CL_TELE, E) and SameValue(E.F[7], -6, 0.01) and (Abs(E.F[6]) < 0.01), 'P1 gives 6 upwards');
  Tick(5, 12, 500, 509, 0, -5.9);
  Tick(5, 13, 500, 503, 0, -5.8);
  Tick(5, 14, 500, 497, 0, -5.8);
  Check(not TeleBusy(5) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED), 'P1 confirmed by the velocity');
  Tick(6, 10, 900, 800, -3, 0);
  Check(not Tick(6, 11, 815, 800, -3, 0), 'P2 flown against: nothing');
  Check(not Tick(6, 12, 805, 800, 3, 0), 'turned round inside it: still nothing');
  Tick(6, 13, 700, 800, 3, 0);
  Check(Tick(6, 14, 785, 800, 3, 0) and (TeleValue(6, 3) = 600), 'entered again its way: an event');
  Check(LastOf(CL_TELE, E) and SameValue(E.F[6], 6, 0.01), 'x2.0 of 3');
  TeleCancel(6, 15);

  { the key, the flag }
  Tick(7, 10, -600, 0);
  Check(not Tick(7, 11, -500, 0), 'K without the key: nothing');
  Check(Tick(7, 12, -500, 0, 0, 0, MK_CHANGE), 'the key in K: an event');
  TeleCancel(7, 13);
  Tick(8, 10, 0, 600);
  Check(not Tick(8, 11, 0, 505, 0, 0, 0, 1), 'N with the flag: nothing');
  Tick(8, 12, 0, 600);
  Check(Tick(8, 13, 0, 505), 'N again without it: an event');
  TeleCancel(8, 14);
  TeleKeyMask := 0;
  Tick(9, 10, -600, 0);
  Check(not Tick(9, 12, -500, 0, 0, 0, MK_CHANGE), 'the key objects do nothing with TeleKey = SaveKey');
  TeleKeyMask := MK_CHANGE;

  { a spawn in a shape, bots, Tele = 0 }
  TeleSpawn(10, 10);
  Check(not Tick(10, 11, 0, 0), 'appearing in A: nothing');
  Tick(10, 12, -100, 0);
  Check(not Tick(10, 40, 0, 0), 'back in it before its protection went by');
  Check(not TeleFrame(11, 10, Soldier(-100, 0, 3, 0), True) and not TeleFrame(11, 11, Soldier(0, 0, 3, 0), False),
    'the dead set nothing off');
  TeleOn := 0;
  Tick(12, 10, -100, 0);
  Check(not Tick(12, 11, 0, 0), 'Tele = 0: nothing');
  TeleOn := 1;

  { audit B1, 140 ms: P1 (6 up) into a ceiling 11 px above him - he flew one tick, then stood under it and fell back
    into the pad; K = 21, ConfirmFrom = T0 + 12: one SetVelocity, confirmed from ConfirmFrom }
  Got := nil;
  Tick(13, 10, 500, 560, 0, 0);
  Check(Tick(13, 11, 500, 515, 0, -1, 0, 0, 140), 'P1 with 140 ms');
  n := 0;
  Tick(13, 12, 500, 509, 0, -5.9, 0, 0, 140);
  if Mask <> 0 then
    Inc(n);
  for k := 13 to 80 do
  begin
    if TeleBusy(13) then
      Tick(13, k, 500, 504 + Min(k - 13, 10), 0, Min(k - 13, 10) * 0.1, 0, 0, 140);
    if Mask <> 0 then
      Inc(n);
  end;
  Check((n = 0) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED) and (E.I[2] = 0) and (E.I[4] = 12),
    'a low ceiling: no second launch, confirmed after 12 ticks (' + IntToStr(n) + ', ' + IntToStr(E.I[3]) + ', ' +
    IntToStr(E.I[4]) + ')');
  { 110 ms, the launch never reached him (no flight, he stays on the pad): again at K = 18 (ConfirmFrom T0 + 10) }
  Got := nil;
  Tick(15, 10, 500, 560, 0, 0);
  Tick(15, 11, 500, 515, 0, -1, 0, 0, 110);
  n := -1;
  for k := 12 to 40 do
  begin
    Tick(15, k, 500, 515, 0, 0, 0, 0, 110);
    if (Mask <> 0) and (n < 0) then
      n := k;
  end;
  Check(n = 29, 'a launch that never reached him: once more at K = 18 ticks (' + IntToStr(n) + ')');
  TeleCancel(15, 41);

  { 7.16.1: a boost zone is confirmed along the way of the speed it gave (7.16.0 took 0 degrees, to the right): x3.0
    to the left, 110 ms, the boost never reached him (he keeps -2 a tick inside the zone) - once more at K = 18 }
  TelePublish(TeleParseOk('v2;16;;P,P1,a,a,10,b,30,10,r,0,0,400,100'));
  Got := nil;
  Tick(16, 10, 500, 50, -2, 0);
  Check(Tick(16, 11, 398, 50, -2, 0, 0, 0, 110), 'a boost to the left starts');
  n := -1;
  for k := 12 to 40 do
  begin
    Tick(16, k, 398 - 2 * (k - 11), 50, -2, 0, 0, 0, 110);
    if (Mask <> 0) and (n < 0) then
      n := k;
  end;
  Check(n = 29, 'a boost to the left that never reached him: once more at K = 18 ticks (' + IntToStr(n) + ')');
  TeleCancel(16, 41);
  { a slow boost upwards (x2.5 of -1) that reached him: the gravity takes 0.12 a tick and he stays in the tall zone -
    confirmed, never sent again }
  TelePublish(TeleParseOk('v2;17;;P,P1,a,a,10,b,10,25,r,0,-400,100,500'));
  Got := nil;
  Tick(17, 10, 50, 150, 0, -1);
  Check(Tick(17, 11, 50, 99, 0, -1, 0, 0, 110), 'a slow boost upwards starts');
  n := 0;
  for k := 12 to 60 do
  begin
    if TeleBusy(17) then
      Tick(17, k, 50, 99 - 2 * (k - 11), 0, -2.5 + 0.12 * (k - 11), 0, 0, 110);
    if Mask <> 0 then
      Inc(n);
  end;
  Check((n = 0) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED) and (E.I[2] = 0),
    'a slow boost upwards: confirmed, not sent again (' + IntToStr(n) + ')');

  { audit B1, 120 ms: a short tunnel (out 60 px from its edge), entered at 1 a tick; he turns back at 8 a tick and
    stands 10 px from the entry: K = 19 - no move again, confirmed from ConfirmFrom (T0 + 11) }
  TelePublish(TeleParseOk('v2;8;;T,A,a,a,10,10,c,0,0,20,80,0'));
  Got := nil;
  Tick(14, 10, -100, 0, 1, 0);
  Check(Tick(14, 11, -15, 0, 1, 0, 0, 0, 120), 'a short tunnel with 120 ms');
  n := 0;
  for k := 12 to 80 do
  begin
    if TeleBusy(14) then
      Tick(14, k, Max(80 - 8 * (k - 12), 30), 0, -8 * Ord(k < 19), 0, 0, 0, 120);
    if Mask <> 0 then
      Inc(n);
  end;
  Check((n = 0) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED) and (E.I[2] = 0) and (E.I[5] = 0) and
    (E.I[4] = 11), 'a quick turn back: no move again, confirmed after 11 ticks (' + IntToStr(n) + ', ' +
    IntToStr(E.I[3]) + ', ' + IntToStr(E.I[4]) + ')');
  { the same tunnel, a late snapshot puts him back at the entry: that is a jump - he gets the move again at K }
  Got := nil;
  Tick(16, 10, -100, 0, 1, 0);
  Tick(16, 11, -15, 0, 1, 0, 0, 0, 120);
  Tick(16, 12, 80, 0, 1, 0, 0, 0, 120);
  n := -1;
  for k := 13 to 40 do
  begin
    Tick(16, k, -14, 0, 1, 0, 0, 0, 120);
    if (Mask <> 0) and (n < 0) then
      n := k;
  end;
  Check(n = 30, 'jumped back to the entry: moved again at K = 19 ticks (' + IntToStr(n) + ')');
  TeleCancel(16, 41);

  { 200 ms: K = 26, ConfirmFrom = T0 + 15. The exit is 150 px from where he enters at 10 a tick: a late snapshot puts
    him back there 4 ticks after the event, or 14 - the circle round the exit has grown over the entry by then, and he
    gets the move again all the same }
  TelePublish(TeleParseOk('v2;8;;T,A,a,a,10,10,c,0,0,20,135,0'));
  for m := 0 to 1 do
  begin
    Got := nil;
    Tick(18 + m, 10, -100, 0, 10, 0);
    Check(Tick(18 + m, 11, -15, 0, 10, 0, 0, 0, 200), 'a tunnel of 150 px with 200 ms');
    n := -1;
    for k := 12 to 40 do
    begin
      if k < 15 + 10 * m then
        Tick(18 + m, k, 135 + 10 * (k - 12), 0, 10, 0, 0, 0, 200)
      else
        Tick(18 + m, k, -14, 0, 0, 0, 0, 0, 200);
      if (Mask <> 0) and (n < 0) then
        n := k;
    end;
    Check(n = 37, Format('put back at its entry after %d ticks: moved again at K = 26 ticks (%d)', [4 + 10 * m, n]));
    TeleCancel(18 + m, 41);
  end;
  { an exit 20 px beside the entry, and his speed takes him from it back into the entry: that is the way he flies }
  TelePublish(TeleParseOk('v2;8;;T,A,a,a,10,10,r,0,-100,300,200,-20,0'));
  Got := nil;
  Tick(20, 10, -60, 50, 11, 0);
  Check(Tick(20, 11, 5, 0, 11, 0, 0, 0, 200), 'a tunnel with its exit beside its entry');
  n := 0;
  for k := 12 to 60 do
  begin
    if TeleBusy(20) then
      Tick(20, k, -20 + 11 * (k - 11), 0, 11, 0, 0, 0, 200);
    if Mask <> 0 then
      Inc(n);
  end;
  Check((n = 0) and LastOf(CL_TELE_DONE, E) and (E.I[3] = TE_CONFIRMED) and (E.I[2] = 0),
    'flown back into it: confirmed, not moved again (' + IntToStr(n) + ')');

  { a one-way tunnel P beside the pads P1 and P2 (their names are no directions of it); a two-way P would repeat them }
  Check(TeleParse('v2;9;;T,P,a,a,10,10,c,0,0,20,80,0;P,P1,a,a,10,s,90,60,c,300,0,20;P,P2,a,a,10,s,90,60,c,400,0,20', S, Why) and
    (S.Tunnels = 1) and (S.Pads = 2), 'tunnel P with the pads P1 and P2 is read (' + Why + ')');
  Check(not TeleParse('v2;9;;T,P1,a,a,10,10,c,0,0,20,80,0;T,P2,a,a,10,10,c,600,0,20,80,0;P,P1,a,a,10,s,90,60,c,300,0,20', S, Why),
    'a two-way tunnel P beside the pad P1 is refused (' + Why + ')');
  k := Ord(TeleParse('v2;9;;P,P12,a,a,10,s,90,60,c,300,0,20;P,P123,a,a,10,s,90,60,c,400,0,20', S, Why));
  Check((k = 0) and (Why = 'name P123'), 'no pad P123 (' + Why + ')');
  Txt := 'v2;9;';
  for k := 0 to 25 do
  begin
    Txt := Txt + Format(';P,P%d,a,a,10,s,90,60,c,%d,0,20', [k + 1, 100 * k]);
    if k <> 15 then
      Txt := Txt + Format(';T,%s,a,a,10,10,c,%d,99,20,0,0;T,%0:s1,a,a,10,10,c,%1:d,200,20,0,0;T,%0:s2,a,a,10,10,c,%1:d,300,20,0,0',
        [Chr(Ord('A') + k), 100 * k]);
  end;
  k := Ord(TeleParse(Txt, S, Why));
  Check((k = 0) and (Why = 'more than 78 objects'), 'no more objects than the slots have room for (' + Why + ')');

  WriteLn;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED (', Checks, ' checks)')
  else
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
end.
