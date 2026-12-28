program test_fightlog;

{ 7.12.0 (KL-13 ... KL-17, KL-22): the fight log without a database - the gate (which deaths go to the
  log), the packer and the decoder of detail (players, hits, kills, notes, the 16 players, the oldest
  events that go when a record does not fit 4096 bytes, texts from the game's code page), the list of
  the fights waiting (its numbers, a full list, a lost answer, an account the shared database has not
  confirmed, a new number, the order of the operations) and the values of a row for INSERT.
  The golden records for the website's decoder are in tests/website/fixtures/fightlog (the repository's
  root): NAME.bin is detail as the library packs it, NAME.json what it says and the columns of the row.
  They are compared with what the packer makes now; --write-fixtures writes them again. Without the
  folder (the Linux bundle) the comparison is left out. The deaths through the engine are in
  test_lastfight (its second run), the database in test_fightlog_mysql. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_fight, zs_config, zs_fightlog, mysqlwire;

const
  CP = 1250;
  DEATH = 10000;

var
  Failures: Integer = 0;
  WriteFixtures: Boolean = False;
  FixDir: AnsiString;
  FixCount: LongInt = 0;

procedure Check(const Name: string; Ok: Boolean);
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
  end;
end;

function Rec(Kind: LongInt; const Victim, Killer: AnsiString; VictimId, KillerId: LongInt): TLfRecord;
begin
  Result := Default(TLfRecord);
  Result.Used := True;
  Result.Closed := True;
  Result.When := EncodeDate(2026, 12, 15) + EncodeTime(20, 30, 0, 0);
  Result.MapName := 'ctf_Ash';
  Result.Kind := Kind;
  Result.VictimName := Victim;
  Result.VictimId := VictimId;
  Result.KillerName := Killer;
  Result.KillerId := KillerId;
  Result.KillerWeapon := WEP_AK74;
  Result.DeathTick := DEATH;
  Result.FromTick := DEATH - 600;
  Result.EndTick := DEATH + 240;
  Result.CloseTick := DEATH + 240;
  Result.LifeTick := DEATH - 1800;
  Result.StatsOn := True;
  Result.Counted := True;
  Result.Lost := 12;
  Result.Gained := 12;
end;

function Ev(Kind, Other, OtherId, Weapon, Tick, Flags: LongInt; Dmg: Single; const Name: AnsiString): TLfEvent;
begin
  Result := Default(TLfEvent);
  Result.Kind := Kind;
  Result.Other := Other;
  Result.OtherId := OtherId;
  Result.Weapon := Weapon;
  Result.Tick := Tick;
  Result.LastTick := Tick;
  Result.Flags := Flags;
  Result.Count := 1;
  Result.Damage := Dmg;
  Result.Health := 0;
  Result.Dist := -1;
  Result.Flight := -1;
  Result.Speed := -1;
  Result.LastZone := HZ_BODY;
  Result.Zones[HZ_BODY] := 1;
  Result.Text := Name;
end;

function Note(Tick, Points: LongInt; const Text: AnsiString): TLfEvent;
begin
  Result := Default(TLfEvent);
  Result.Kind := LFE_NOTE;
  Result.Tick := Tick;
  Result.LastTick := Tick;
  Result.Weapon := -1;
  Result.LastZone := -1;
  Result.Points := Points;
  Result.Text := Text;
end;

procedure Put(var R: TLfRecord; const E: TLfEvent);
begin
  R.Events[R.Count] := E;
  Inc(R.Count);
end;

procedure Measures(var E: TLfEvent; Dist, Flight, Speed, Health: Single);
begin
  E.Dist := Dist;
  E.Flight := Flight;
  E.Speed := Speed;
  E.Health := Health;
end;

{ ---- JSON of a fixture ---- }

function JStr(const S: AnsiString): AnsiString;
var
  k: LongInt;
begin
  Result := '"';
  for k := 1 to Length(S) do
    case S[k] of
      '"': Result := Result + '\"';
      '\': Result := Result + '\\';
      #0..#31: Result := Result + '\u' + LowerCase(IntToHex(Ord(S[k]), 4));
    else
      Result := Result + S[k];
    end;
  Result := Result + '"';
end;

function RowJson(const Row: TFightRow): AnsiString;
begin
  Result := '  "row": {"at_time": ' + JStr(FormatDateTime('yyyy-mm-dd hh:nn:ss', Row.AtTime)) +
    ', "map_name": ' + JStr(Row.MapName) + ', "victim_id": ' + IntToStr(Row.VictimId) + ', "victim_name": ' +
    JStr(Row.VictimName) + ', "killer_id": ' + IntToStr(Row.KillerId) + ', "killer_name": ' + JStr(Row.KillerName) +
    ', "kind": ' + IntToStr(Row.Kind) + ', "weapon": ' + IntToStr(Row.Weapon) + ', "flags": ' + IntToStr(Row.Flags) +
    ', "zone": ' + IntToStr(Row.Zone) + ', "dist_px": ' + IntToStr(Row.DistPx) + ', "flight_ms": ' +
    IntToStr(Row.FlightMs) + ', "dodge": ' + IntToStr(Row.Dodge) + ', "lost": ' + IntToStr(Row.Lost) +
    ', "gained": ' + IntToStr(Row.Gained) + ', "assists": ' + IntToStr(Row.Assists) + ', "life_ms": ' +
    IntToStr(Row.LifeMs) + ', "events": ' + IntToStr(Row.Events) + ', "missed": ' + IntToStr(Row.Missed) +
    ', "bytes": ' + IntToStr(Length(Row.Detail)) + '}';
end;

function DetailJson(const D: TFlDetail): AnsiString;
var
  k: LongInt;
begin
  Result := '  "detail": {"ver": ' + IntToStr(D.Ver) + ', "flags": ' + IntToStr(D.Flags) + ', "before_s": ' +
    IntToStr(D.BeforeS) + ', "after_s": ' + IntToStr(D.AfterS) + ', "from_dt": ' + IntToStr(D.FromDt) +
    ', "end_dt": ' + IntToStr(D.EndDt) + ',' + LineEnding + '    "players": [';
  for k := 0 to High(D.Players) do
  begin
    if k > 0 then
      Result := Result + ',';
    Result := Result + LineEnding + '      {"account": ' + IntToStr(D.Players[k].Account) + ', "flags": ' +
      IntToStr(D.Players[k].Flags) + ', "name": ' + JStr(D.Players[k].Name) + '}';
  end;
  Result := Result + '],' + LineEnding + '    "events": [';
  for k := 0 to High(D.Events) do
  begin
    if k > 0 then
      Result := Result + ',';
    with D.Events[k] do
      if Kind = FLE_NOTE then
        Result := Result + LineEnding + '      {"kind": 4, "dt": ' + IntToStr(Dt) + ', "points": ' + IntToStr(Points) +
          ', "text": ' + JStr(Text) + '}'
      else
        Result := Result + LineEnding + '      {"kind": ' + IntToStr(Kind) + ', "who": ' + IntToStr(Who) + ', "dt": ' +
          IntToStr(Dt) + ', "span": ' + IntToStr(Span) + ', "count": ' + IntToStr(Count) + ', "weapon": ' +
          IntToStr(Weapon) + ', "flags": ' + IntToStr(Flags) + ', "last_zone": ' + IntToStr(LastZone) +
          ', "zones": [' + IntToStr(Zones[0]) + ', ' + IntToStr(Zones[1]) + ', ' + IntToStr(Zones[2]) + ', ' +
          IntToStr(Zones[3]) + '], "damage": ' + IntToStr(Damage) + ', "health": ' + IntToStr(Health) + ', "dist": ' +
          IntToStr(Dist) + ', "flight": ' + IntToStr(Flight) + ', "speed": ' + IntToStr(Speed) + ', "dodge": ' +
          IntToStr(Dodge) + '}';
  end;
  Result := Result + ']}';
end;

function ReadBytes(const Path: AnsiString): AnsiString;
var
  F: TFileStream;
begin
  Result := '';
  if not FileExists(Path) then
    Exit;
  F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
  try
    SetLength(Result, F.Size);
    if F.Size > 0 then
      F.ReadBuffer(Result[1], F.Size);
  finally
    F.Free;
  end;
end;

procedure WriteBytes(const Path, Data: AnsiString);
var
  F: TFileStream;
begin
  F := TFileStream.Create(Path, fmCreate);
  try
    if Data <> '' then
      F.WriteBuffer(Data[1], Length(Data));
  finally
    F.Free;
  end;
end;

{ a golden record: detail as bytes and as JSON (LF), with the columns of its row }
procedure Fixture(const Name: AnsiString; const Row: TFightRow; const Detail: AnsiString);
var
  D: TFlDetail;
  Res: LongInt;
  Json: AnsiString;
begin
  Res := FlUnpack(Detail, D);
  Json := '{' + LineEnding + '  "name": ' + JStr(Name) + ',' + LineEnding + '  "result": ' + IntToStr(Res) + ',' +
    LineEnding + RowJson(Row);
  if Res = FLU_OK then
    Json := Json + ',' + LineEnding + DetailJson(D);
  Json := StringReplace(Json + LineEnding + '}' + LineEnding, #13#10, #10, [rfReplaceAll]);
  Inc(FixCount);
  if FixDir = '' then
    Exit;
  if WriteFixtures then
  begin
    WriteBytes(FixDir + PathDelim + Name + '.bin', Detail);
    WriteBytes(FixDir + PathDelim + Name + '.json', Json);
  end
  else
    Check('golden record ' + Name + ': the packer makes the same bytes and the decoder reads the same',
      (ReadBytes(FixDir + PathDelim + Name + '.bin') = Detail) and (ReadBytes(FixDir + PathDelim + Name + '.json') = Json));
end;

{ ---- the records ---- }

function RecBasic: TLfRecord;
var
  E: TLfEvent;
begin
  Result := Rec(LFD_ENEMY, 'Alice', 'Bob', 101, 102);
  E := Ev(LFE_DEALT, 2, 102, WEP_AK74, DEATH - 200, 0, 55.5, 'Bob');
  E.LastTick := DEATH - 170;
  E.Count := 3;
  E.Zones[HZ_BODY] := 2;
  E.Zones[HZ_HEAD] := 1;
  E.LastZone := HZ_HEAD;
  Measures(E, 420, 0.29, 3.1, 100);
  Put(Result, E);
  E := Ev(LFE_TAKEN, 2, 102, WEP_AK74, DEATH - 100, LFF_LETHAL, 100, 'Bob');
  E.LastTick := DEATH - 10;
  E.Count := 4;
  E.Zones[HZ_BODY] := 3;
  E.Zones[HZ_LEGS] := 1;
  Measures(E, 490, 0.33, 0, 100);
  Put(Result, E);
end;

function RecBots: TLfRecord;
var
  E: TLfEvent;
begin
  Result := Rec(LFD_ENEMY, 'Ewa', 'Fryderyk', 201, 202);
  Result.KillerWeapon := WEP_BARRETT;
  Result.Assists := (1 shl 2) or (1 shl 3);
  Result.AssistCount := 2;
  Result.AssistIds[0] := 203;
  Result.AssistNames[0] := 'Gosia';
  Result.AssistIds[1] := 204;
  Result.AssistNames[1] := 'Henryk';
  E := Ev(LFE_TAKEN, 7, 0, WEP_MINIMI, DEATH - 400, LFF_BOT or LFF_DIST_EST, 12, 'Bot Boogie');
  Measures(E, 530, 0.34, 1.2, 100);
  Put(Result, E);
  E := Ev(LFE_TAKEN, 3, 203, WEP_DEAGLES, DEATH - 300, 0, 28, 'Gosia');
  Measures(E, 290, 0.25, 1.2, 88);
  Put(Result, E);
  E := Ev(LFE_TAKEN, 4, 204, WEP_SPAS, DEATH - 150, LFF_ZONE_EST, 30, 'Henryk');
  E.LastZone := HZ_UNKNOWN;
  E.Zones[HZ_BODY] := 0;
  E.Zones[HZ_UNKNOWN] := 1;
  Put(Result, E);
  E := Ev(LFE_DEALT, 7, 0, WEP_AK74, DEATH - 120, LFF_BOT, 22.9, 'Bot Boogie');
  Put(Result, E);
  E := Ev(LFE_TAKEN, 2, 202, WEP_BARRETT, DEATH, LFF_LETHAL or LFF_VEST, 30, 'Fryderyk');
  E.LastZone := HZ_HEAD;
  E.Zones[HZ_BODY] := 0;
  E.Zones[HZ_HEAD] := 1;
  Measures(E, 900, 0.21, 4.5, 30);
  Put(Result, E);
end;

function RecNotes: TLfRecord;
var
  E: TLfEvent;
begin
  { cp1250: Łukasz, "Zażółć gęślą" }
  Result := Rec(LFD_ENEMY, #$A3'ukasz', 'Ola', 301, 302);
  Result.KillerFlags := LFF_AFTER;
  Result.KillerWeapon := WEP_M79;
  Put(Result, Note(DEATH - 500, 20, 'Flag captured'));
  Put(Result, Note(DEATH - 250, -5, 'Za'#$BF#$F3#$B3#$E6' g'#$EA#$9C'l'#$B9));
  E := Ev(LFE_KILL, 2, 302, WEP_AK74, DEATH - 50, 0, 0, 'Ola');
  Put(Result, E);
  E := Ev(LFE_TAKEN, 2, 302, WEP_M79, DEATH, LFF_LETHAL or LFF_AFTER, 150, 'Ola');
  Measures(E, 300, 0.5, 2, 70);
  Put(Result, E);
end;

function RecLongest: TLfRecord;
var
  E: TLfEvent;
  k, p: LongInt;
begin
  Result := Rec(LFD_ENEMY, StringOfChar('V', 24), StringOfChar('K', 24), 401, 402);
  for k := 0 to LF_EVENTS - 2 do
  begin
    p := k mod 20;
    E := Ev(LFE_TAKEN + k mod 2, 1 + p mod 31, 410 + p, k mod 17, DEATH - 590 + k * 12, LFF_MATE * Ord(p mod 5 = 0),
      1 + k, 'Player' + Format('%.2d', [p]) + StringOfChar('x', 16));
    E.LastTick := E.Tick + 5;
    E.Count := 1 + k mod 3;
    Measures(E, 100 + k * 10, 0.01 * k, 0.5 * k, 100);
    Put(Result, E);
  end;
  E := Ev(LFE_TAKEN, 2, 402, WEP_AK74, DEATH, LFF_LETHAL, 20, StringOfChar('K', 24));
  Put(Result, E);
  Result.Missed := 7;
end;

function RecDodge: TLfRecord;
var
  E: TLfEvent;
  T: LongInt;
begin
  Result := Rec(LFD_ENEMY, 'Marta', 'Norbert', 501, 502);
  T := DEATH - 590;
  E := Ev(LFE_TAKEN, 1, 501, WEP_FRAG, T, LFF_SELF, 10, 'Marta');
  Put(Result, E);
  Put(Result, Ev(LFE_TAKEN, 2, 502, WEP_KNIFE, T + 20, 0, 10, 'Norbert'));
  Put(Result, Ev(LFE_TAKEN, 2, 502, WEP_LAW, T + 40, 0, 10, 'Norbert'));
  Put(Result, Ev(LFE_TAKEN, 2, 502, WEP_FLAMER, T + 60, 0, 10, 'Norbert'));
  Put(Result, Ev(LFE_TAKEN, 2, 502, WEP_THROWNKNIFE, T + 80, 0, 10, 'Norbert'));
  Put(Result, Ev(LFE_TAKEN, 2, 502, WEP_AK74, T + 100, 0, 10, 'Norbert'));
  E := Ev(LFE_TAKEN, 2, 502, WEP_AK74, T + 120, 0, 10, 'Norbert');
  Measures(E, 30, 0.02, 3, 50);
  Put(Result, E);
  E := Ev(LFE_TAKEN, 2, 502, WEP_RUGER, T + 140, 0, 10, 'Norbert');
  Measures(E, 600, 0.3, 3, 40);
  Put(Result, E);
  E := Ev(LFE_DEALT, 2, 502, WEP_BARRETT, T + 160, 0, 10, 'Norbert');
  Measures(E, 1500, 2.5, 0, 100);
  Put(Result, E);
  E := Ev(LFE_TAKEN, 2, 502, WEP_BARRETT, DEATH, LFF_LETHAL, 10, 'Norbert');
  Measures(E, 1500, 2.5, 0, 30);
  Put(Result, E);
end;

function RecTeam: TLfRecord;
var
  E: TLfEvent;
begin
  Result := Rec(LFD_TEAM, 'Iga', 'Jan', 601, 602);
  Result.KillerFlags := LFF_MATE;
  Result.KillerWeapon := WEP_FRAG;
  Result.Lost := 0;
  Result.Gained := -50;
  E := Ev(LFE_TAKEN, 2, 602, WEP_FRAG, DEATH, LFF_LETHAL or LFF_MATE, 100, 'Jan');
  Measures(E, 80, 1.1, 0.4, 100);
  Put(Result, E);
end;

function RecLeft: TLfRecord;
var
  E: TLfEvent;
begin
  Result := Rec(LFD_LEFT, 'Kasia', 'Quitter', 701, 702);
  Result.KillerWeapon := WEP_RUGER;
  Result.Counted := False;
  Result.Lost := 0;
  Result.Gained := 0;
  E := Ev(LFE_TAKEN, 5, 702, WEP_RUGER, DEATH - 3, LFF_LETHAL, 90, 'Quitter');
  Measures(E, 700, 0.25, 6, 90);
  Put(Result, E);
end;

function RecTruncated: TLfRecord;
var
  k: LongInt;
begin
  { cp1250 #$80 is the euro sign: 3 bytes in UTF-8 }
  Result := Rec(LFD_ENEMY, StringOfChar(#$80, 24), StringOfChar(#$A3, 24), 801, 802);
  for k := 0 to LF_EVENTS - 1 do
    Put(Result, Note(DEATH - 590 + k * 12, k, StringOfChar(#$80, 31)));
  Result.Missed := 3;
end;

{ ---- the checks ---- }

procedure GateTests;
var
  R: TLfRecord;
  C: TZSConfig;
begin
  R := RecBasic;
  Check('gate: a death by an enemy goes to the log', FlWanted(R, True, False));
  R.Logged := True;
  Check('gate: a record goes once', not FlWanted(R, True, False));
  R := RecBasic;
  R.Used := False;
  Check('gate: an empty record does not', not FlWanted(R, True, False));
  R := RecTeam;
  Check('gate: a teamkill goes with TeamKills = 1, not with 0', FlWanted(R, True, False) and not FlWanted(R, False, False));
  R := RecLeft;
  Check('gate: a killer who left goes when the hit tells who he was', FlWanted(R, True, False));
  R.KillerName := '';
  Check('gate: ... and not without his name', not FlWanted(R, True, False));
  R := RecBasic;
  R.Kind := LFD_SELF;
  Check('gate: a death by his own hand does not', not FlWanted(R, True, False));
  R.Kind := LFD_WORLD;
  Check('gate: a death by the world does not', not FlWanted(R, True, False));
  R := RecBasic;
  R.KillerBot := True;
  Check('gate: a death by a bot does not', not FlWanted(R, True, False));
  R := RecBasic;
  R.KillerFlags := LFF_BOT;
  Check('gate: ... also when only the flags of the killer say so', not FlWanted(R, True, False));
  R := RecLeft;
  Check('gate: OnlyCounted = 1 leaves out a death the statistics did not count',
    not FlWanted(R, True, True) and FlWanted(RecBasic, True, True));

  C := Default(TZSConfig);
  C.FightLogEnabled := True;
  C.MySQLEnabled := True;
  Check('gate: [FightLog] Enabled with the copy to SQL - on', FlServerOn(C) and FlOpsOn(C) and (FlOffReason(C) = ''));
  C.MySQLEnabled := False;
  Check('gate: without the copy to SQL - off, no operations either, the start line says the database is missing',
    not FlServerOn(C) and not FlOpsOn(C) and (Pos('needs the website''s database', FlOffReason(C)) > 0));
  C.MySQLEnabled := True;
  C.ClimbEnabled := True;
  Check('gate: a [Climb] server that counts no fights - off, no operations, the start line says why',
    not FlServerOn(C) and not FlOpsOn(C) and (Pos('CountCombatStats = 0', FlOffReason(C)) > 0));
  C.ClimbCountCombat := True;
  Check('gate: a [Climb] server that counts the fights - on', FlServerOn(C) and (FlOffReason(C) = ''));
  C.ClimbEnabled := False;
  C.FightLogEnabled := False;
  Check('gate: Enabled = 0 - off, the operations still reach the fights in the database, no start line',
    not FlServerOn(C) and FlOpsOn(C) and (FlOffReason(C) = ''));
end;

procedure PackTests;
var
  R: TLfRecord;
  F: PLfSlot;
  Row, Row2: TFightRow;
  D: TFlDetail;
  E: TLfEvent;
  k, n, Who254: LongInt;
  T0: Int64;
begin
  WriteLn('  TLfEvent: ', SizeOf(TLfEvent), ' bytes, TLfRecord: ', SizeOf(TLfRecord), ' bytes, TLfSlot: ',
    SizeOf(TLfSlot), ' bytes');
  Check('the ring of a slot stays small: an event of the ring at most 96 bytes', SizeOf(TLfEvent) <= 96);

  R := RecBasic;
  FlPack(R, CP, 10, 4, Row);
  Check('pack: the summary - the time, the map, the accounts, the names, the kind, the weapon, counted',
    (Row.AtTime = R.When) and (Row.MapName = 'ctf_Ash') and (Row.VictimId = 101) and (Row.KillerId = 102) and
    (Row.VictimName = 'Alice') and (Row.KillerName = 'Bob') and (Row.Kind = LFD_ENEMY) and (Row.Weapon = WEP_AK74) and
    (Row.Flags = FLF_COUNTED) and (Row.Lost = 12) and (Row.Gained = 12));
  Check('pack: the hit that killed - its zone, distance, flight and the dodge class (still: +16)',
    (Row.Zone = HZ_BODY) and (Row.DistPx = 490) and (Row.FlightMs = 330) and (Row.Dodge = LfDodgeClass(R.Events[1])) and
    (Row.Dodge and LF_DODGE_STILL <> 0));
  Check('pack: the life (1800 ticks = 30 s), 2 events, none missed', (Row.LifeMs = 30000) and (Row.Events = 2) and
    (Row.Missed = 0));
  Check('unpack: the header', (FlUnpack(Row.Detail, D) = FLU_OK) and (D.Ver = FL_FORMAT) and (D.Flags = 0) and
    (D.BeforeS = 10) and (D.AfterS = 4) and (D.FromDt = -600) and (D.EndDt = 240));
  Check('unpack: the players - the victim, the killer', (Length(D.Players) = 2) and (D.Players[0].Account = 101) and
    (D.Players[0].Name = 'Alice') and (D.Players[0].Flags = 0) and (D.Players[1].Account = 102) and
    (D.Players[1].Flags = FLP_KILLER) and (D.Players[1].Name = 'Bob'));
  Check('unpack: the hits both ways with their measures', (Length(D.Events) = 2) and
    (D.Events[0].Kind = FLE_DEALT) and (D.Events[0].Who = 1) and (D.Events[0].Dt = -200) and (D.Events[0].Span = 30) and
    (D.Events[0].Count = 3) and (D.Events[0].Weapon = WEP_AK74) and (D.Events[0].LastZone = HZ_HEAD) and
    (D.Events[0].Zones[HZ_HEAD] = 1) and (D.Events[0].Zones[HZ_BODY] = 2) and (D.Events[0].Damage = 555) and
    (D.Events[0].Health = 1000) and (D.Events[0].Dist = 420) and (D.Events[0].Flight = 290) and
    (D.Events[0].Speed = 31) and (D.Events[1].Kind = FLE_TAKEN) and (D.Events[1].Flags = LFF_LETHAL) and
    (D.Events[1].Dt = -100) and (D.Events[1].Span = 90) and (D.Events[1].Speed = 0));
  Check('pack: 10 + 2 players (6 + name) + 2 events of 26 bytes', Length(Row.Detail) = 10 + 11 + 9 + 52);
  Check('row: the account of each player where detail keeps it', (FlRowAccount(Row, 0) = 101) and
    (FlRowAccount(Row, 1) = 102) and (FlRowAccount(Row, 2) = 0));
  Fixture('basic', Row, Row.Detail);

  R := RecBots;
  FlPack(R, CP, 10, 4, Row);
  FlUnpack(Row.Detail, D);
  Check('bots and assists: the assists by account, the bot by name, its flags, the vest and the estimates',
    (Length(D.Players) = 5) and (D.Players[2].Account = 203) and (D.Players[2].Flags = FLP_ASSIST) and
    (D.Players[3].Account = 204) and (D.Players[3].Flags = FLP_ASSIST) and (D.Players[4].Account = 0) and
    (D.Players[4].Flags = FLP_BOT) and (D.Players[4].Name = 'Bot Boogie') and (D.Events[0].Who = 4) and
    (D.Events[3].Who = 4) and (D.Events[1].Who = 2) and (Row.Assists = 2) and (Row.Flags and FLF_BOTS <> 0) and
    (Row.Flags and FLF_VEST <> 0) and (Row.Zone = HZ_HEAD) and (D.Events[2].LastZone = HZ_UNKNOWN));
  Fixture('bots_assists', Row, Row.Detail);

  R := RecNotes;
  FlPack(R, CP, 10, 4, Row);
  FlUnpack(Row.Detail, D);
  Check('notes: the code page of the game becomes UTF-8 - the name and the note',
    (Row.VictimName = #$C5#$81'ukasz') and (D.Players[0].Name = #$C5#$81'ukasz') and
    (D.Events[1].Text = 'Za'#$C5#$BC#$C3#$B3#$C5#$82#$C4#$87' g'#$C4#$99#$C5#$9B'l'#$C4#$85));
  Check('notes: the points, the kill, the hit after the killer''s death (FLF_AFTER), the blast class',
    (D.Events[0].Kind = FLE_NOTE) and (D.Events[0].Points = 20) and (D.Events[0].Dt = -500) and
    (D.Events[1].Points = -5) and (D.Events[2].Kind = FLE_KILL) and (D.Events[2].Dodge = 0) and
    (Row.Flags and FLF_AFTER <> 0) and (Row.Dodge = 6) and (Row.Weapon = WEP_M79));
  Fixture('notes', Row, Row.Detail);

  R := RecLongest;
  FlPack(R, CP, 10, 4, Row);
  FlUnpack(Row.Detail, D);
  Who254 := 0;
  for k := 0 to High(D.Events) do
    if D.Events[k].Who = FL_WHO_OTHER then
      Inc(Who254);
  WriteLn('  the longest record: ', Length(Row.Detail), ' bytes, ', Length(D.Players), ' players, ', Length(D.Events),
    ' events, ', Who254, ' by players past the 16th');
  Check('the longest record: 48 events, 16 players, the rest as "another player", the flag of the header',
    (Length(D.Events) = LF_EVENTS) and (Length(D.Players) = FL_MAX_PART) and (Who254 > 0) and
    (D.Flags and FLH_MORE_PLAYERS <> 0) and (Length(Row.Detail) <= FL_DETAIL_MAX) and (Row.Missed = 7));
  Check('the longest record: teammates are marked', (D.Players[2].Flags and FLP_MATE <> 0));
  Fixture('longest', Row, Row.Detail);
  T0 := MonoMs;
  for k := 1 to 20000 do
    FlPack(R, CP, 10, 4, Row2);
  WriteLn(Format('  FlPack of the longest record: %.1f us (engine thread, once a death)',
    [(MonoMs - T0) * 1000.0 / 20000]));

  R := RecDodge;
  FlPack(R, CP, 10, 4, Row);
  FlUnpack(Row.Detail, D);
  Check('dodge: his own blast 4, melee 5, blast 6, flame 7, thrown 8, flight unknown 9, too fast 1',
    (D.Events[0].Dodge = 4) and (D.Events[1].Dodge = 5) and (D.Events[2].Dodge = 6) and (D.Events[3].Dodge = 7) and
    (D.Events[4].Dodge = 8) and (D.Events[5].Dodge = 9) and (D.Events[6].Dodge = 1));
  Check('dodge: a long flight (3) at a stand (+16), the same for a hit he dealt',
    (D.Events[8].Dodge = 3 + LF_DODGE_STILL) and (Row.Dodge = 3 + LF_DODGE_STILL));
  for k := 0 to R.Count - 1 do
  begin
    E := R.Events[k];
    if (k <> 7) and (LfDodgeClass(E) <> D.Events[k].Dodge) then
      Check('dodge: the class of event ' + IntToStr(k), False);
  end;
  Fixture('dodge', Row, Row.Detail);

  { a reset of players while their record is open: detached, their numbers kept below 0 }
  New(F);
  try
    F^ := Default(TLfSlot);
    F^.Recs[0] := RecBasic;
    LfRenumber(F^, 101, 102, -1);
    FlPack(F^.Recs[0], CP, 10, 4, Row);
    Check('a reset with the record open: the numbers below 0, in the columns and in the details',
      (Row.VictimId = -101) and (Row.KillerId = -102) and (FlUnpack(Row.Detail, D) = FLU_OK) and (Length(D.Players) = 2) and
      (D.Players[0].Account = -101) and (D.Players[1].Account = -102));
  finally
    Dispose(F);
  end;
  R := RecBasic;
  R.Events[0].OtherId := -7;
  R.Events[0].Text := 'Twin';
  R.Events[1].OtherId := -8;
  R.Events[1].Text := 'Twin';
  FlPack(R, CP, 10, 4, Row);
  Check('two detached players of one name are two', (FlUnpack(Row.Detail, D) = FLU_OK) and (Length(D.Players) = 4) and
    (D.Players[2].Account = -7) and (D.Players[3].Account = -8));
  R.Events[1].OtherId := -7;
  R.Events[1].Text := 'Renamed';
  FlPack(R, CP, 10, 4, Row);
  Check('... and one who changed his name is one', (FlUnpack(Row.Detail, D) = FLU_OK) and (Length(D.Players) = 3));

  R := RecTeam;
  FlPack(R, CP, 10, 4, Row);
  FlUnpack(Row.Detail, D);
  Check('teamkill: kind 2, the killer a teammate, his penalty as negative points, the victim loses nothing',
    (Row.Kind = LFD_TEAM) and (D.Players[1].Flags = FLP_KILLER or FLP_MATE) and (Row.Gained = -50) and
    (Row.Lost = 0) and (Row.Weapon = WEP_FRAG));
  Fixture('teamkill', Row, Row.Detail);

  R := RecLeft;
  FlPack(R, CP, 10, 4, Row);
  Check('a killer who left: kind 5, his account from the hit, not counted', (Row.Kind = LFD_LEFT) and
    (Row.KillerId = 702) and (Row.KillerName = 'Quitter') and (Row.Flags and FLF_COUNTED = 0));
  Fixture('left', Row, Row.Detail);

  R := RecTruncated;
  FlPack(R, CP, 10, 4, Row);
  n := FlUnpack(Row.Detail, D);
  WriteLn('  a record over the limit: ', Length(Row.Detail), ' bytes, ', Length(D.Events), ' of ', R.Count, ' events');
  Check('over 4096 bytes: the oldest events go, counted as missed, the rest reads back', (n = FLU_OK) and
    (Length(Row.Detail) <= FL_DETAIL_MAX) and (Length(D.Events) < LF_EVENTS) and
    (Row.Missed = 3 + LF_EVENTS - Length(D.Events)) and (Row.Events = Length(D.Events)) and
    (D.Events[High(D.Events)].Points = LF_EVENTS - 1) and (Length(D.Players[0].Name) = 72));
  Fixture('truncated', Row, Row.Detail);

  R := RecBasic;
  FlPack(R, CP, 10, 4, Row);
  Row2 := Row;
  Row2.Detail := Row.Detail;
  Row2.Detail[1] := #2;
  Check('a newer format: the decoder says so', FlUnpack(Row2.Detail, D) = FLU_VERSION);
  Fixture('future_version', Row, Row2.Detail);
  Row2.Detail := Copy(Row.Detail, 1, Length(Row.Detail) - 3);
  Check('a cut record: broken', FlUnpack(Row2.Detail, D) = FLU_BROKEN);
  Check('a record with bytes past its end: broken', FlUnpack(Row.Detail + #0, D) = FLU_BROKEN);
  Check('nothing at all: broken', FlUnpack('', D) = FLU_BROKEN);
  Fixture('broken', Row, Row2.Detail);

  Check('INSERT values: the server, the number, the hex of detail and its length',
    (Pos('(1,77,' + MyDate(Row.AtTime) + ',' + MyStr('ctf_Ash') + ',101,' + MyStr('Alice') + ',102,' + MyStr('Bob') +
      ',1,3,1,1,490,330,', FlRowValues(Row, '1', 77)) = 1)
    and (Pos(',' + IntToStr(Length(Row.Detail)) + ',0x01', FlRowValues(Row, '1', 77)) > 0));
end;

function NoneConfirmed(Ctx: Pointer; Id: LongInt): Boolean;
begin
  Result := Id = 102;
end;

procedure QueueTests;
var
  Q: TFightQueue;
  Row: TFightRow;
  Rows, Snap: TFightRows;
  Op: TFightOp;
  k, Removed: LongInt;
  Rebased, Ok: Boolean;
begin
  FlPack(RecBasic, CP, 10, 4, Row);

  Q := TFightQueue.Create;
  try
    for k := 1 to FL_QUEUE_MAX + 5 do
      Q.Add(Row, False, 0);
    Check('a full list: 2000 fights wait, the 5 oldest are lost', (Q.Count = FL_QUEUE_MAX) and (Q.Status.LostRun = 5) and
      (Q.TakeLost = 5) and (Q.TakeLost = 0));
    Snap := Q.Snapshot;
    Check('... the numbers go on in their order', (Snap[0].Seq = 6) and (Snap[High(Snap)].Seq = FL_QUEUE_MAX + 5));
    Check('nothing goes before the table was read', Q.Take(10, 1 shl 20, Rows) = 0);
  finally
    Q.Free;
  end;

  Q := TFightQueue.Create;
  try
    for k := 1 to 10 do
      Q.Add(Row, False, 0);
    Q.Reconcile(40, 52, Removed, Rebased);
    Check('the first reading: the numbers go on after the larger of MAX(fight_id) and newest_id', Q.Base = 52);
    Check('a portion: in order, marked as sent', (Q.Take(4, 1 shl 20, Rows) = 4) and (Rows[0].Seq = 1) and
      (Rows[3].Seq = 4) and Q.Snapshot[0].Tried);
    Q.Reconcile(52 + 4, 52 + 4, Removed, Rebased);
    Check('a lost answer: the fights the table has leave the list, nothing twice', (Removed = 4) and (Q.Count = 6) and
      not Rebased and (Q.Base = 52));
    Check('the next portion goes on from #5 (52 + 5 = 57)', (Q.Take(2, 1 shl 20, Rows) = 2) and (Rows[0].Seq = 5) and
      (Q.Base + Rows[0].Seq = 57));
    Q.Reconcile(52, 52, Removed, Rebased);
    Check('sent, not in the table: they stay and go again', (Removed = 0) and (Q.Count = 6));
    Q.Written(6);
    Check('written: they leave the list', (Q.Count = 4) and (Q.Snapshot[0].Seq = 7));
    Q.Reconcile(100, 100, Removed, Rebased);
    Check('numbers the table has already: the list moves past them', Rebased and (Q.Base + 7 = 101));
    Check('a portion is cut by its bytes, one fight always goes',
      (Q.Take(4, 10, Rows) = 1) and (Q.Take(4, 3 * (2 * Length(Row.Detail) + 420), Rows) >= 2));
  finally
    Q.Free;
  end;

  Q := TFightQueue.Create;
  try
    Q.Reconcile(0, 0, Removed, Rebased);
    Q.Add(Row, True, 1000);
    Q.Add(Row, False, 1000);
    Check('an account not confirmed: the fight waits and holds the later ones back',
      (Q.Take(10, 1 shl 20, Rows) = 0) and (Q.Status.Held = 1));
    Q.Settle(1000 + FL_HOLD_MS - 1, @NoneConfirmed, nil);
    Check('... until it is confirmed or the time is up', Q.Take(10, 1 shl 20, Rows) = 0);
    Snap := Q.Snapshot;
    Q.Settle(1000 + FL_HOLD_MS, @NoneConfirmed, nil);
    Ok := Q.Take(10, 1 shl 20, Rows) = 2;
    Check('after 10 minutes it goes, the account not confirmed as none, the one confirmed kept', Ok and
      (Rows[0].VictimId = 0) and (FlRowAccount(Rows[0], 0) = 0) and (Rows[0].KillerId = 102) and
      (FlRowAccount(Rows[0], 1) = 102));
    Check('... a copy taken before keeps its bytes', FlRowAccount(Snap[0], 0) = 101);
  finally
    Q.Free;
  end;

  Q := TFightQueue.Create;
  try
    Q.Add(Row, False, 0);
    Q.Renumber(101, 101, 555);
    Snap := Q.Snapshot;
    Check('a new number: the fight waiting follows it in the summary and in detail', (Snap[0].VictimId = 555) and
      (FlRowAccount(Snap[0], 0) = 555) and (Snap[0].KillerId = 102));
    Q.Renumber(500, 600, 0);
    Check('a range detached: none', (Q.Snapshot[0].VictimId = 0) and (FlRowAccount(Q.Snapshot[0], 0) = 0));
    Q.AddOp(FLOP_MERGE, 102, 102, 103);
    Q.Add(Row, False, 0);
    Check('an operation waits for the table to be read', not Q.NextOp(Op));
    Q.Reconcile(0, 0, Removed, Rebased);
    Check('... and for the fights before it', not Q.NextOp(Op));
    Q.Take(1, 1 shl 20, Rows);
    Q.Written(Rows[0].Seq);
    Ok := Q.NextOp(Op);
    Check('then it goes with a number of its own between the fights', Ok and (Op.Seq = 2) and (Op.Kind = FLOP_MERGE) and
      (Op.FirstId = 102) and (Op.NewId = 103) and (Q.Snapshot[0].Seq = 3));
    Q.OpDone;
    Check('done', not Q.HasOps and not Q.NextOp(Op));
  finally
    Q.Free;
  end;
end;

begin
  WriteFixtures := ParamStr(1) = '--write-fixtures';
  FixDir := ExpandFileName('..' + PathDelim + 'tests' + PathDelim + 'website' + PathDelim + 'fixtures' + PathDelim +
    'fightlog');
  if WriteFixtures then
    ForceDirectories(FixDir)
  else if not DirectoryExists(FixDir) then
  begin
    WriteLn('  (no ', FixDir, ': the golden records are not compared)');
    FixDir := '';
  end;
  GateTests;
  PackTests;
  QueueTests;
  if WriteFixtures then
    WriteLn('  ', FixCount, ' golden records written to ', FixDir);
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  if Failures <> 0 then
    Halt(1);
end.
