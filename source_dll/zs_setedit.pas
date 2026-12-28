unit zs_setedit;

{ 7.5.0: the keys of settings.ini the website's tab "Game settings" may change, and the changes.

  Only the keys of SETTINGS_ALLOWED (gameplay, messages and limits) are shown to the website and
  changed: never paths, commands, passwords, accounts, code pages, bridges, the database, the keeping of
  data or the keys that reset data - with one deliberate exception (7.12.0, the owner's decision): the
  five keys of [FightLog], whose KeepDays and MaxSizeMB keep and delete fights; the website warns in its
  review step that a smaller value deletes the oldest fights at once and for good. The table is the one
  source of what a key is (type, limits,
  choices, default); the website only shows it. A change is checked by the parser of the library itself
  (a trial load of the new file), the old file is copied to BackupDir first, then the file is replaced
  at once (a temporary file, then a rename) with its rights, owner and line endings, and the comments
  and the order of the lines stay. Only the last assignment of a key counts (as for the parser); a key
  set back to its default has every assignment of it commented out. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, zs_config;

type
  TSetKind = (stBool, stInt, stFloat, stChoice, stText);
  { Scope: 0 = every server, 1 = climb servers only, 2 = servers without [Climb] }
  TSetMeta = record
    Section, Key: AnsiString;
    Kind: TSetKind;
    Lo, Hi: Double;           { int, float; text: Hi = the longest value }
    Choices: AnsiString;      { a|b }
    Def: AnsiString;          { the default of the library, as the file would say it }
    Scope: Byte;
  end;

const
  { settings.ini is read up to this size for the website (the file of the library has about 80 KB) }
  SETTINGS_MAX_BYTES = 1024 * 1024;

  SETTINGS_ALLOWED: array[0..71] of TSetMeta = (
    (Section: 'Messages'; Key: 'WelcomeEnabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Messages'; Key: 'WelcomeBroadcast'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 0),
    (Section: 'Messages'; Key: 'InfoBroadcastMinutes'; Kind: stFloat; Lo: 0; Hi: 1440; Choices: ''; Def: '7.5'; Scope: 0),
    (Section: 'Messages'; Key: 'InfoBroadcastText'; Kind: stText; Lo: 0; Hi: 120; Choices: '';
      Def: 'Enter !zitro to see statistics commands. Information: !contact'; Scope: 0),
    (Section: 'Messages'; Key: 'ContactText'; Kind: stText; Lo: 0; Hi: 200; Choices: '';
      Def: 'Contact the server administrator on the community forum.'; Scope: 0),
    (Section: 'Messages'; Key: 'AchievementBroadcast'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Messages'; Key: 'RoundWinBroadcast'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Messages'; Key: 'SeasonBroadcast'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    { 7.6.0: the website's address, its line at a join, new messages of the website told in the game }
    (Section: 'Messages'; Key: 'WebsiteUrl'; Kind: stText; Lo: 0; Hi: 80; Choices: ''; Def: ''; Scope: 0),
    (Section: 'Messages'; Key: 'SiteWelcome'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Messages'; Key: 'SiteWelcomeText'; Kind: stText; Lo: 0; Hi: 150; Choices: '';
      Def: 'Statistics, records, replays and messages: {url}'; Scope: 0),
    (Section: 'Messages'; Key: 'MessageNotices'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Messages'; Key: 'StarterMapsUrl'; Kind: stText; Lo: 0; Hi: 80; Choices: ''; Def: ''; Scope: 0),
    (Section: 'HUD'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'HUD'; Key: 'DefaultOn'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 0),
    (Section: 'HUD'; Key: 'RefreshSeconds'; Kind: stInt; Lo: 1; Hi: 60; Choices: ''; Def: '3'; Scope: 0),
    (Section: 'Achievements'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Sprees'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'LastFight'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'LastFight'; Key: 'DeathSummary'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'MapVote'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'MapVote'; Key: 'VotePercent'; Kind: stInt; Lo: 1; Hi: 100; Choices: ''; Def: '60'; Scope: 0),
    (Section: 'MapVote'; Key: 'VoteSeconds'; Kind: stInt; Lo: 5; Hi: 120; Choices: ''; Def: '20'; Scope: 0),
    (Section: 'MapVote'; Key: 'StarterCooldownSeconds'; Kind: stInt; Lo: 0; Hi: 3600; Choices: ''; Def: '45'; Scope: 0),
    (Section: 'MapVote'; Key: 'MinTimeLeftSeconds'; Kind: stInt; Lo: 0; Hi: 3600; Choices: ''; Def: '26'; Scope: 0),
    (Section: 'MapVote'; Key: 'MinPlayers'; Kind: stInt; Lo: 1; Hi: 32; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'MapVote'; Key: 'CountSpectators'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'MapVote'; Key: 'AllowAnyMap'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Balance'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 2),
    (Section: 'Balance'; Key: 'MinPlayers'; Kind: stInt; Lo: 2; Hi: 32; Choices: ''; Def: '4'; Scope: 2),
    (Section: 'Balance'; Key: 'AssignJoins'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Balance'; Key: 'MaxMovesPerMap'; Kind: stInt; Lo: 0; Hi: 100; Choices: ''; Def: '6'; Scope: 2),
    (Section: 'Balance'; Key: 'CooldownSeconds'; Kind: stInt; Lo: 0; Hi: 3600; Choices: ''; Def: '90'; Scope: 2),
    (Section: 'Balance'; Key: 'Announce'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Seasons'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 0),
    (Section: 'Seasons'; Key: 'Length'; Kind: stChoice; Lo: 0; Hi: 0; Choices: 'monthly|days'; Def: 'monthly'; Scope: 0),
    (Section: 'Seasons'; Key: 'Days'; Kind: stInt; Lo: 1; Hi: 3650; Choices: ''; Def: '30'; Scope: 0),
    (Section: 'Seasons'; Key: 'MinSeasonMinutes'; Kind: stInt; Lo: 0; Hi: 100000; Choices: ''; Def: '30'; Scope: 2),
    (Section: 'Integrity'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Integrity'; Key: 'FixJoinScore'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Integrity'; Key: 'VoidDoubleCaptures'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Ranking'; Key: 'MaxPointGive'; Kind: stInt; Lo: 1; Hi: 10000; Choices: ''; Def: '45'; Scope: 2),
    (Section: 'Ranking'; Key: 'MinPointGive'; Kind: stInt; Lo: 0; Hi: 1000; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'Ranking'; Key: 'TopDisplayLinesCount'; Kind: stInt; Lo: 5; Hi: 30; Choices: ''; Def: '15'; Scope: 0),
    (Section: 'Ranking'; Key: 'SelfkillPenalty'; Kind: stInt; Lo: 0; Hi: 1000; Choices: ''; Def: '2'; Scope: 2),
    (Section: 'Ranking'; Key: 'MinHumansForStats'; Kind: stInt; Lo: 1; Hi: 32; Choices: ''; Def: '2'; Scope: 2),
    (Section: 'Matches'; Key: 'CountAbortedMatches'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 2),
    (Section: 'Matches'; Key: 'MinParticipationPercent'; Kind: stInt; Lo: 0; Hi: 100; Choices: ''; Def: '40'; Scope: 2),
    (Section: 'Climb'; Key: 'Ghost'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 1),
    (Section: 'Climb'; Key: 'RankedMaps'; Kind: stChoice; Lo: 0; Hi: 0; Choices: 'all|marked'; Def: 'all'; Scope: 1),
    (Section: 'Climb'; Key: 'AttemptMinSeconds'; Kind: stInt; Lo: 0; Hi: 30; Choices: ''; Def: '3'; Scope: 1),
    (Section: 'Climb'; Key: 'AttemptMinDistance'; Kind: stInt; Lo: 0; Hi: 2000; Choices: ''; Def: '120'; Scope: 1),
    (Section: 'Climb'; Key: 'AttemptsPerMinute'; Kind: stInt; Lo: 0; Hi: 60; Choices: ''; Def: '6'; Scope: 1),
    (Section: 'Climb'; Key: 'SaveSlots'; Kind: stInt; Lo: 1; Hi: 50; Choices: ''; Def: '10'; Scope: 1),
    (Section: 'Climb'; Key: 'TopCommand'; Kind: stChoice; Lo: 0; Hi: 0; Choices: 'map|points'; Def: 'map'; Scope: 1),
    (Section: 'Climb'; Key: 'SpawnHint'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 1),
    (Section: 'Climb'; Key: 'WelcomeMaps'; Kind: stText; Lo: 0; Hi: 500; Choices: ''; Def: ''; Scope: 1),
    (Section: 'Climb'; Key: 'WelcomeAfterMinutes'; Kind: stInt; Lo: 0; Hi: 1440; Choices: ''; Def: '5'; Scope: 1),
    { 7.12.0: the fight log (zs_fightlog) - servers without [Climb], as [LastFight] }
    (Section: 'FightLog'; Key: 'Enabled'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 2),
    (Section: 'FightLog'; Key: 'KeepDays'; Kind: stInt; Lo: 1; Hi: 365; Choices: ''; Def: '90'; Scope: 2),
    (Section: 'FightLog'; Key: 'MaxSizeMB'; Kind: stInt; Lo: 64; Hi: 16384; Choices: ''; Def: '256'; Scope: 2),
    (Section: 'FightLog'; Key: 'TeamKills'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 2),
    (Section: 'FightLog'; Key: 'OnlyCounted'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '0'; Scope: 2),
    { 7.13.0: the review of climb runs, and the tunnels and launch pads of the maps (zs_tele) }
    (Section: 'Climb'; Key: 'Review'; Kind: stChoice; Lo: 0; Hi: 0; Choices: 'off|wr|top3|all'; Def: 'wr'; Scope: 1),
    (Section: 'Climb'; Key: 'ReviewImprovePercent'; Kind: stInt; Lo: 0; Hi: 90; Choices: ''; Def: '10'; Scope: 1),
    (Section: 'Climb'; Key: 'MaxStepPixels'; Kind: stInt; Lo: 0; Hi: 10000; Choices: ''; Def: '60'; Scope: 1),
    (Section: 'Climb'; Key: 'Tele'; Kind: stBool; Lo: 0; Hi: 1; Choices: ''; Def: '1'; Scope: 1),
    (Section: 'Climb'; Key: 'TeleKey'; Kind: stChoice; Lo: 0; Hi: 0; Choices: 'throw|changeweapon|flagthrow';
      Def: 'changeweapon'; Scope: 1),
    (Section: 'Climb'; Key: 'TeleWindowTicks'; Kind: stInt; Lo: 5; Hi: 120; Choices: ''; Def: '30'; Scope: 1),
    (Section: 'Climb'; Key: 'TeleRetryTicks'; Kind: stInt; Lo: 2; Hi: 40; Choices: ''; Def: '8'; Scope: 1),
    (Section: 'Climb'; Key: 'TeleCmdSeconds'; Kind: stInt; Lo: 0; Hi: 60; Choices: ''; Def: '5'; Scope: 1),
    (Section: 'Climb'; Key: 'TeleTextLayers'; Kind: stInt; Lo: 2; Hi: 156; Choices: ''; Def: '156'; Scope: 1));

  { a change asked by the website }
type
  TSetChange = record
    Index: LongInt;
    Value: AnsiString;   { normalized (SettingValid) }
    Remove: Boolean;     { back to the default: every assignment commented out }
  end;
  TSetChanges = array of TSetChange;

{ the index of Section.Key in SETTINGS_ALLOWED (any case), -1 = not allowed }
function SettingIndex(const Section, Key: AnsiString): LongInt;
{ the key is used on this server (Climb: a server with [Climb] Enabled) }
function SettingInScope(Index: LongInt; Climb: Boolean): Boolean;
{ the value of the key in C (what the parser made of the file), as the file would say it }
function SettingValue(const C: TZSConfig; Index: LongInt): AnsiString;
{ Value is a value of the key; Norm: as it is written to the file; Why: why not }
function SettingValid(Index: LongInt; const Value: AnsiString; out Norm, Why: AnsiString): Boolean;
{ two values of the key mean the same (floats: to the second of a minute) }
function SettingSame(Index: LongInt; const A, B: AnsiString): Boolean;
{ the changes of a request: one line per key, "Section.Key=value", or "Section.Key" alone = back to the
  default. False: Why says what is wrong (a key that is not allowed, a value out of its limits) }
function ParseSettingChanges(const Payload: AnsiString; Climb: Boolean; out Changes: TSetChanges;
  out Why: AnsiString): Boolean;
{ which allowed keys the file sets (any assignment that is not a comment) }
procedure SettingsSetInFile(const Text: AnsiString; out IsSet: array of Boolean);
{ the text of the file with the changes (see the head of the unit) }
function SettingsApplyText(const Text: AnsiString; const Changes: TSetChanges): AnsiString;
{ the SHA-256 of the text, hex }
function SettingsHash(const Text: AnsiString): AnsiString;
{ the keys for the website (zs_server.settings): the hash of the file, whether [Climb] is on, the lines
  the parser did not use, Extra (more members, '' = none) and every key of this server with its value
  (what the parser made of it), whether the file sets it, its type, limits, choices and default }
function SettingsJson(const Text: AnsiString; const C: TZSConfig; Warnings: LongInt; const Extra: AnsiString): AnsiString;
{ the file replaced at once by Data, keeping its rights and owner (unix); False: the old file stays }
function ReplaceKeepingRights(const Path, Data: AnsiString): Boolean;
{ a file only the owner of the server reads (0600 on unix): the copies of settings.ini }
function WritePrivateFile(const Path, Data: AnsiString): Boolean;

implementation

uses
  {$IFDEF UNIX}BaseUnix, {$ENDIF}Math, zs_util, zs_fileio;

function DotFS: TFormatSettings;
begin
  Result := DefaultFormatSettings;
  Result.DecimalSeparator := '.';
end;

function FloatText(V: Double): AnsiString;
begin
  Result := FloatToStrF(V, ffGeneral, 12, 0, DotFS);
end;

{ as the parser of zs_config reads 1/0 }
function IsTrue(const V: AnsiString): Boolean;
var
  L: AnsiString;
begin
  L := LowerCase(Trim(V));
  Result := (L = '1') or (L = 'true') or (L = 'yes') or (L = 'on');
end;

function IsFalse(const V: AnsiString): Boolean;
var
  L: AnsiString;
begin
  L := LowerCase(Trim(V));
  Result := (L = '0') or (L = 'false') or (L = 'no') or (L = 'off');
end;

function B01(V: Boolean): AnsiString;
begin
  if V then
    Result := '1'
  else
    Result := '0';
end;

function SettingIndex(const Section, Key: AnsiString): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(SETTINGS_ALLOWED) do
    if SameText(SETTINGS_ALLOWED[k].Section, Trim(Section)) and SameText(SETTINGS_ALLOWED[k].Key, Trim(Key)) then
      Exit(k);
  Result := -1;
end;

function SettingInScope(Index: LongInt; Climb: Boolean): Boolean;
begin
  case SETTINGS_ALLOWED[Index].Scope of
    1: Result := Climb;
    2: Result := not Climb;
  else
    Result := True;
  end;
end;

function SettingValue(const C: TZSConfig; Index: LongInt): AnsiString;
begin
  case Index of
    0: Result := B01(C.WelcomeEnabled);
    1: Result := B01(C.WelcomeBroadcast);
    2: Result := FloatText(C.InfoBroadcastSeconds / 60);
    3: Result := C.InfoBroadcastText;
    4: Result := C.ContactText;
    5: Result := B01(C.AchievementBroadcast);
    6: Result := B01(C.RoundWinBroadcast);
    7: Result := B01(C.SeasonBroadcast);
    8: Result := C.WebsiteUrl;
    9: Result := B01(C.SiteWelcome);
    10: Result := C.SiteWelcomeText;
    11: Result := B01(C.MessageNotices);
    12: Result := C.StarterMapsUrl;
    13: Result := B01(C.HudEnabled);
    14: Result := B01(C.HudDefaultOn);
    15: Result := IntToStr(C.HudRefreshSeconds);
    16: Result := B01(C.AchievementsEnabled);
    17: Result := B01(C.SpreesEnabled);
    18: Result := B01(C.LastFightEnabled);
    19: Result := B01(C.LastFightSummary);
    20: Result := B01(C.MapVoteEnabled);
    21: Result := IntToStr(C.MapVotePercent);
    22: Result := IntToStr(C.MapVoteSeconds);
    23: Result := IntToStr(C.MapVoteStarterCooldown);
    24: Result := IntToStr(C.MapVoteMinTimeLeft);
    25: Result := IntToStr(C.MapVoteMinPlayers);
    26: Result := B01(C.MapVoteCountSpectators);
    27: Result := B01(C.MapVoteAllowAnyMap);
    28: Result := B01(C.BalanceEnabled);
    29: Result := IntToStr(C.BalanceMinPlayers);
    30: Result := B01(C.BalanceAssignJoins);
    31: Result := IntToStr(C.BalanceMaxMovesPerMap);
    32: Result := IntToStr(C.BalanceCooldownSeconds);
    33: Result := B01(C.BalanceAnnounce);
    34: Result := B01(C.SeasonsEnabled);
    35: Result := C.SeasonLength;
    36: Result := IntToStr(C.SeasonDays);
    37: Result := IntToStr(C.SeasonMinMinutes);
    38: Result := B01(C.IntegrityEnabled);
    39: Result := B01(C.IntegrityFixJoinScore);
    40: Result := B01(C.IntegrityVoidDoubleCaptures);
    41: Result := IntToStr(C.MaxPointGive);
    42: Result := IntToStr(C.MinPointGive);
    43: Result := IntToStr(C.TopDisplayLinesCount);
    44: Result := IntToStr(C.SelfkillPenalty);
    45: Result := IntToStr(C.MinHumansForStats);
    46: Result := B01(C.CountAbortedMatches);
    47: Result := IntToStr(C.MinParticipationPercent);
    48: Result := B01(C.ClimbGhost);
    49: if C.ClimbRankedMarked then Result := 'marked' else Result := 'all';
    50: Result := IntToStr(C.ClimbAttemptMinSeconds);
    51: Result := IntToStr(C.ClimbAttemptMinDistance);
    52: Result := IntToStr(C.ClimbAttemptsPerMinute);
    53: Result := IntToStr(C.ClimbSaveSlots);
    54: if C.ClimbTopCommand then Result := 'map' else Result := 'points';
    55: Result := B01(C.ClimbSpawnHint);
    56: Result := C.ClimbWelcomeMaps;
    57: Result := IntToStr(C.ClimbWelcomeMinutes);
    58: Result := B01(C.FightLogEnabled);
    59: Result := IntToStr(C.FightLogKeepDays);
    60: Result := IntToStr(C.FightLogMaxSizeMB);
    61: Result := B01(C.FightLogTeamKills);
    62: Result := B01(C.FightLogOnlyCounted);
    63: case C.ClimbReview of
          0: Result := 'off';
          2: Result := 'top3';
          3: Result := 'all';
        else
          Result := 'wr';
        end;
    64: Result := IntToStr(C.ClimbReviewImprove);
    65: Result := IntToStr(C.ClimbMaxStep);
    66: Result := B01(C.ClimbTele);
    67: Result := C.ClimbTeleKey;
    68: Result := IntToStr(C.ClimbTeleWindow);
    69: Result := IntToStr(C.ClimbTeleRetryTicks);
    70: Result := IntToStr(C.ClimbTeleCmdSeconds);
    71: Result := IntToStr(C.ClimbTeleTextLayers);
  else
    Result := '';
  end;
end;

function SettingValid(Index: LongInt; const Value: AnsiString; out Norm, Why: AnsiString): Boolean;
var
  M: TSetMeta;
  V: AnsiString;
  I: LongInt;
  F: Double;
  k: LongInt;
  L: TStringList;
begin
  Result := False;
  Norm := '';
  Why := '';
  if (Index < 0) or (Index > High(SETTINGS_ALLOWED)) then
  begin
    Why := 'not a key the website may change';
    Exit;
  end;
  M := SETTINGS_ALLOWED[Index];
  V := Trim(Value);
  case M.Kind of
    stBool:
      if IsTrue(V) then
        Norm := '1'
      else if IsFalse(V) then
        Norm := '0'
      else
      begin
        Why := 'not 1 or 0';
        Exit;
      end;
    stInt:
      begin
        if not TryStrToInt(V, I) then
        begin
          Why := 'not a whole number';
          Exit;
        end;
        if (I < M.Lo) or (I > M.Hi) then
        begin
          Why := Format('out of range %s..%s', [FloatText(M.Lo), FloatText(M.Hi)]);
          Exit;
        end;
        Norm := IntToStr(I);
      end;
    stFloat:
      begin
        if not TryStrToFloat(StringReplace(V, ',', '.', []), F, DotFS) or IsNan(F) or IsInfinite(F) then
        begin
          Why := 'not a number';
          Exit;
        end;
        if (F < M.Lo) or (F > M.Hi) then
        begin
          Why := Format('out of range %s..%s', [FloatText(M.Lo), FloatText(M.Hi)]);
          Exit;
        end;
        Norm := FloatText(F);
      end;
    stChoice:
      begin
        L := TStringList.Create;
        try
          L.Delimiter := '|';
          L.StrictDelimiter := True;
          L.DelimitedText := M.Choices;
          if L.IndexOf(LowerCase(V)) < 0 then
          begin
            Why := 'not one of ' + StringReplace(M.Choices, '|', ', ', [rfReplaceAll]);
            Exit;
          end;
          Norm := LowerCase(V);
        finally
          L.Free;
        end;
      end;
    stText:
      begin
        { one line of text: a line break would put another key into the file }
        for k := 1 to Length(Value) do
          if (Value[k] < ' ') or (Value[k] = #127) then
          begin
            Why := 'a control character or a line break';
            Exit;
          end;
        if Length(V) > M.Hi then
        begin
          Why := Format('longer than %d characters', [Round(M.Hi)]);
          Exit;
        end;
        Norm := V;
      end;
  end;
  Result := True;
end;

function SettingSame(Index: LongInt; const A, B: AnsiString): Boolean;
var
  FA, FB: Double;
begin
  if SETTINGS_ALLOWED[Index].Kind = stFloat then
    Result := TryStrToFloat(A, FA, DotFS) and TryStrToFloat(B, FB, DotFS) and (Abs(FA - FB) <= 0.01)
  else if SETTINGS_ALLOWED[Index].Kind = stChoice then
    Result := SameText(A, B)
  else
    Result := A = B;
end;

function ParseSettingChanges(const Payload: AnsiString; Climb: Boolean; out Changes: TSetChanges;
  out Why: AnsiString): Boolean;
var
  L: TStringList;
  k, j, Dot, Eq, Idx: LongInt;
  Line, Name, Norm, Msg: AnsiString;
begin
  Result := False;
  Changes := nil;
  Why := '';
  L := TStringList.Create;
  try
    L.Text := Payload;
    for k := 0 to L.Count - 1 do
    begin
      Line := L[k];
      if Trim(Line) = '' then
        Continue;
      Eq := Pos('=', Line);
      if Eq > 0 then
        Name := Trim(Copy(Line, 1, Eq - 1))
      else
        Name := Trim(Line);
      Dot := Pos('.', Name);
      Idx := -1;
      if Dot > 1 then
        Idx := SettingIndex(Copy(Name, 1, Dot - 1), Copy(Name, Dot + 1, MaxInt));
      if Idx < 0 then
      begin
        Why := Copy(Name, 1, 60) + ' cannot be changed from the website';
        Exit;
      end;
      if not SettingInScope(Idx, Climb) then
      begin
        Why := Name + ' is not used on this server';
        Exit;
      end;
      for j := 0 to High(Changes) do
        if Changes[j].Index = Idx then
        begin
          Why := Name + ' is given twice';
          Exit;
        end;
      SetLength(Changes, Length(Changes) + 1);
      Changes[High(Changes)].Index := Idx;
      Changes[High(Changes)].Remove := Eq = 0;
      if Eq > 0 then
      begin
        if not SettingValid(Idx, Copy(Line, Eq + 1, MaxInt), Norm, Msg) then
        begin
          Why := Name + ': ' + Msg;
          Exit;
        end;
        Changes[High(Changes)].Value := Norm;
      end;
    end;
    if Length(Changes) = 0 then
    begin
      Why := 'no change';
      Exit;
    end;
    if Length(Changes) > Length(SETTINGS_ALLOWED) then
    begin
      Why := 'too many changes';
      Exit;
    end;
    Result := True;
  finally
    L.Free;
  end;
end;

type
  TIniLine = record
    Text: AnsiString;   { without its line ending }
    Section: AnsiString; { lower case, of the section the line is in }
    Key: AnsiString;     { lower case, '' = no assignment }
    Header: Boolean;
  end;
  TIniLines = array of TIniLine;

{ the lines of the file as the parser of zs_config reads them: comments (; or # first), [section], Key = value }
procedure SplitIni(const Text: AnsiString; out Lines: TIniLines; out EOL: AnsiString; out Bom: AnsiString;
  out EndsWithEOL: Boolean);
var
  S, Line, T, Section: AnsiString;
  p, q, n, Eq: LongInt;
begin
  Lines := nil;
  S := Text;
  Bom := '';
  if Copy(S, 1, 3) = #$EF#$BB#$BF then
  begin
    Bom := Copy(S, 1, 3);
    Delete(S, 1, 3);
  end;
  if Pos(#13#10, S) > 0 then
    EOL := #13#10
  else
    EOL := #10;
  EndsWithEOL := (S <> '') and (S[Length(S)] = #10);
  Section := '';
  n := 0;
  p := 1;
  while p <= Length(S) do
  begin
    q := p;
    while (q <= Length(S)) and (S[q] <> #10) do
      Inc(q);
    Line := Copy(S, p, q - p);
    if (Line <> '') and (Line[Length(Line)] = #13) then
      SetLength(Line, Length(Line) - 1);
    p := q + 1;
    SetLength(Lines, n + 1);
    Lines[n].Text := Line;
    Lines[n].Key := '';
    Lines[n].Header := False;
    T := Trim(Line);
    if (T <> '') and not (T[1] in [';', '#']) then
    begin
      if T[1] = '[' then
        T := BeforeComment(T);
      if (T[1] = '[') and (T[Length(T)] = ']') then
      begin
        Section := LowerCase(Trim(Copy(T, 2, Length(T) - 2)));
        Lines[n].Header := True;
      end
      else
      begin
        Eq := Pos('=', T);
        if Eq > 0 then
          Lines[n].Key := LowerCase(Trim(Copy(T, 1, Eq - 1)));
      end;
    end;
    Lines[n].Section := Section;
    Inc(n);
  end;
end;

procedure SettingsSetInFile(const Text: AnsiString; out IsSet: array of Boolean);
var
  Lines: TIniLines;
  EOL, Bom: AnsiString;
  Ends: Boolean;
  k, Idx: LongInt;
begin
  for k := 0 to High(IsSet) do
    IsSet[k] := False;
  SplitIni(Text, Lines, EOL, Bom, Ends);
  for k := 0 to High(Lines) do
    if Lines[k].Key <> '' then
    begin
      Idx := SettingIndex(Lines[k].Section, Lines[k].Key);
      if (Idx >= 0) and (Idx <= High(IsSet)) then
        IsSet[Idx] := True;
    end;
end;

function SettingsApplyText(const Text: AnsiString; const Changes: TSetChanges): AnsiString;
var
  Lines: TIniLines;
  EOL, Bom, Sec, Key, Indent, Tail: AnsiString;
  Ends: Boolean;
  c, k, Last, Ins, SecEnd: LongInt;
  M: TSetMeta;
begin
  SplitIni(Text, Lines, EOL, Bom, Ends);
  for c := 0 to High(Changes) do
  begin
    M := SETTINGS_ALLOWED[Changes[c].Index];
    Sec := LowerCase(M.Section);
    Key := LowerCase(M.Key);
    Last := -1;
    for k := 0 to High(Lines) do
      if (Lines[k].Section = Sec) and (Lines[k].Key = Key) then
      begin
        if Changes[c].Remove then
        begin
          Lines[k].Text := '; ' + Lines[k].Text;
          Lines[k].Key := '';
        end
        else
          Last := k;
      end;
    if Changes[c].Remove then
      Continue;
    if Last >= 0 then
    begin
      { the key as the file writes it, and its indentation, stay, and a comment behind a value that is no text }
      Indent := Copy(Lines[Last].Text, 1, Length(Lines[Last].Text) - Length(TrimLeft(Lines[Last].Text)));
      Tail := Trim(Copy(Lines[Last].Text, Pos('=', Lines[Last].Text) + 1, MaxInt));
      Delete(Tail, 1, Length(BeforeComment(Tail)));
      if (Tail <> '') and (M.Kind <> stText) then
        Tail := ' ' + Trim(Tail)
      else
        Tail := '';
      Lines[Last].Text := Indent + Trim(Copy(TrimLeft(Lines[Last].Text), 1, Pos('=', TrimLeft(Lines[Last].Text)) - 1)) +
        ' = ' + Changes[c].Value + Tail;
      Continue;
    end;
    { not in the file: after the last line that is no empty line of the last block of the section }
    SecEnd := -1;
    for k := 0 to High(Lines) do
      if Lines[k].Header and (Lines[k].Section = Sec) then
      begin
        SecEnd := k;
        while (SecEnd + 1 <= High(Lines)) and not Lines[SecEnd + 1].Header do
          Inc(SecEnd);
        Ins := SecEnd;
        while (Ins > k) and (Trim(Lines[Ins].Text) = '') do
          Dec(Ins);
        SecEnd := Ins;
      end;
    if SecEnd < 0 then
    begin
      { no such section: a new one at the end }
      if (Length(Lines) > 0) and (Trim(Lines[High(Lines)].Text) <> '') then
      begin
        SetLength(Lines, Length(Lines) + 1);
        Lines[High(Lines)].Text := '';
        Lines[High(Lines)].Section := Lines[High(Lines) - 1].Section;
      end;
      SetLength(Lines, Length(Lines) + 1);
      Lines[High(Lines)].Text := '[' + M.Section + ']';
      Lines[High(Lines)].Header := True;
      Lines[High(Lines)].Section := Sec;
      Lines[High(Lines)].Key := '';
      SecEnd := High(Lines);
    end;
    SetLength(Lines, Length(Lines) + 1);
    for k := High(Lines) downto SecEnd + 2 do
      Lines[k] := Lines[k - 1];
    Lines[SecEnd + 1].Text := M.Key + ' = ' + Changes[c].Value;
    Lines[SecEnd + 1].Section := Sec;
    Lines[SecEnd + 1].Key := Key;
    Lines[SecEnd + 1].Header := False;
  end;
  Result := Bom;
  for k := 0 to High(Lines) do
  begin
    Result := Result + Lines[k].Text;
    if (k < High(Lines)) or Ends then
      Result := Result + EOL;
  end;
end;

function SettingsHash(const Text: AnsiString): AnsiString;
begin
  Result := LowerCase(BytesToHex(DigestToStr(Sha256Str(Text))));
end;

function SettingsJson(const Text: AnsiString; const C: TZSConfig; Warnings: LongInt; const Extra: AnsiString): AnsiString;
const
  KINDS: array[TSetKind] of AnsiString = ('bool', 'int', 'float', 'choice', 'text');
var
  IsSet: array of Boolean;
  k: LongInt;
  M: TSetMeta;
  S, Ch: AnsiString;
begin
  SetLength(IsSet, Length(SETTINGS_ALLOWED));
  SettingsSetInFile(Text, IsSet);
  S := '';
  for k := 0 to High(SETTINGS_ALLOWED) do
  begin
    if not SettingInScope(k, C.ClimbEnabled) then
      Continue;
    M := SETTINGS_ALLOWED[k];
    if S <> '' then
      S := S + ', ';
    Ch := '';
    if M.Choices <> '' then
      Ch := '"' + StringReplace(M.Choices, '|', '", "', [rfReplaceAll]) + '"';
    S := S + '{"section": ' + JsonStr(M.Section) + ', "key": ' + JsonStr(M.Key) + ', "type": "' + KINDS[M.Kind] +
      '", "value": ' + JsonStr(SettingValue(C, k)) + ', "set": ' + BoolToStr(IsSet[k], 'true', 'false') +
      ', "def": ' + JsonStr(M.Def);
    if M.Kind in [stInt, stFloat] then
      S := S + ', "min": ' + FloatText(M.Lo) + ', "max": ' + FloatText(M.Hi)
    else if M.Kind = stText then
      S := S + ', "max": ' + FloatText(M.Hi);
    if Ch <> '' then
      S := S + ', "choices": [' + Ch + ']';
    S := S + '}';
  end;
  Result := '{"hash": "' + SettingsHash(Text) + '", "climb": ' + BoolToStr(C.ClimbEnabled, 'true', 'false') +
    ', "warnings": ' + IntToStr(Warnings);
  if Extra <> '' then
    Result := Result + ', ' + Extra;
  Result := Result + ', "keys": [' + S + ']}';
end;

function WriteWithMode(const Path, Data: AnsiString; Mode: LongInt; KeepOf: AnsiString): Boolean;
var
  Tmp: AnsiString;
  F: TFileStream;
  {$IFDEF UNIX}
  St: Stat;
  {$ENDIF}
begin
  Result := False;
  Tmp := Path + '.zs-new';
  try
    F := TFileStream.Create(Tmp, fmCreate);
    try
      {$IFDEF UNIX}
      { the rights go on the new, still empty file before its text (the BaseUnix of FPC 3.2.2 has
        no fpFChmod and no fpFChown, only the calls on a path) }
      { rights that cannot be set stop the write - the new file would be more open than the old one
        (or than a private file must be); nothing is replaced then }
      if (KeepOf <> '') and (fpStat(KeepOf, St) = 0) then
      begin
        if fpChmod(Tmp, St.st_mode and &7777) <> 0 then
          raise EInOutError.Create('cannot set the rights of ' + Tmp);
        { the owner and the group of the old file (only possible for its owner or root: else the
          new file is the game's own, with the same rights) }
        fpChown(Tmp, St.st_uid, St.st_gid);
      end
      else if fpChmod(Tmp, Mode) <> 0 then
        raise EInOutError.Create('cannot set the rights of ' + Tmp);
      {$ENDIF}
      if Data <> '' then
        F.WriteBuffer(Data[1], Length(Data));
      RequireSync(F.Handle);
    finally
      F.Free;
    end;
    Result := ReplaceFile(Tmp, Path);
  except
    Result := False;
  end;
  if not Result then
    SysUtils.DeleteFile(Tmp);
end;

function ReplaceKeepingRights(const Path, Data: AnsiString): Boolean;
begin
  Result := WriteWithMode(Path, Data, &640, Path);
end;

function WritePrivateFile(const Path, Data: AnsiString): Boolean;
begin
  EnsureDir(ExtractFileDir(Path));
  Result := WriteWithMode(Path, Data, &600, '');
end;

end.
