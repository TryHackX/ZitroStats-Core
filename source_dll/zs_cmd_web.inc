{ zs_commands: what the website may run of the commands and the list of them it offers (zs_engine_webcmd.inc runs them) }

{ the long lists of this second leave room for one of the website: the players in the game keep the last one }
function WebListsFree(E: TZSEngine): Boolean;
begin
  Result := (MonoMs - E.HeavyWindowMs >= 1000) or (E.HeavyInWindow < HEAVY_PER_SECOND - 1);
end;

type
  { the words a command takes for the m or the flag of its usage; the flags in the order of MXF_ }
  TWebWords = (wwPlayers, wwPeriod, wwSeason, wwMaps, wwWeapons, wwOwnWeapons, wwRivals, wwPairs, wwDuels, wwPlayerMaps,
    wwMapWeapons);

const
  WEB_WORDS: array[TWebWords] of record
    Name, Commands: AnsiString;
  end = (
    (Name: 'players'; Commands: ' top toppoints topby '),
    (Name: 'period'; Commands: ' topday topweek topmonth topdayby topweekby topmonthby '),
    (Name: 'season'; Commands: ' topseason topseasonby '),
    (Name: 'maps'; Commands: ' topmapsby '),
    (Name: 'weapons'; Commands: ' topweaponsby serverweaponsby '),
    (Name: 'ownweapons'; Commands: ' allweaponsby '),
    (Name: 'rivals'; Commands: ' rivals versus mapplayerrivals '),
    (Name: 'pairs'; Commands: ' maprivals '),
    (Name: 'duels'; Commands: ' playermatchup mapplayermatchup mapmatchup '),
    (Name: 'playermaps'; Commands: ' playermaps '),
    (Name: 'mapweapons'; Commands: ' mapweapstats '));

{ those that mean something on this server now, in the order of the help }
function WebWords(E: TZSEngine; Which: TWebWords): TStringArray;
var
  k, Page: LongInt;
begin
  Result := nil;
  case Which of
    wwPlayers: Result := MetricNames(E, TOPBY_GROUPS, True);
    wwPeriod, wwSeason:
      begin
        Page := 1;
        Result := PeriodItems(E, ReadPeriodAsk(E, BoolToStr(Which = wwSeason, 'season', 'day'), '', Page));
        for k := 0 to High(Result) do
          Result[k] := SplitWords(Result[k])[0];
      end;
    wwMaps:
      if E.ClimbOn then
        Result := SplitWords('caps time pure save coop')
      else
        Result := MetricNames(E, TOPMAPS_GROUPS, True);
    wwWeapons: Result := MetricNames(E, WEAPON_GROUPS, True);
    wwOwnWeapons: Result := MetricNames(E, WEAPON_GROUPS, False);
    else
      begin
        for k := 0 to High(MX_FLAGS) do
          if MX_FLAGS[k].Kind = Ord(Which) - Ord(wwRivals) + MXF_RIVALS then
            PushNeed(Result, SplitWords(MX_FLAGS[k].Words)[0]);
        PushNeed(Result, 'asc');
      end;
  end;
end;

{ webcmd.json: the commands of this server as the website offers them - n: every name, the first one first; u: how it is
  typed; w: what it does; t: its topic; k: p = a player's, its answer may be shown to everybody, g = only in the game,
  a = an admin's, s = one of Soldat's own for an admin, x = an admin's that only the panel or the console has; s: the set
  of words its m or flag takes. sets: these words, the weapons (w) and the topics of !zitro (topic). paging: a request may
  name a page (zs_engine_webcmd.inc) }
function WebCommandsJson(E: TZSEngine): AnsiString;
const
  KINDS: array[TWebKind] of AnsiString = ('', 'p', 'g', '', 'a', 'x');
var
  List: TCmdHelps;
  k: LongInt;
  Rows, Sets: AnsiString;
  Used: set of TWebWords;
  Which: TWebWords;
  T: TCmdTopic;
  Topics: TStringArray;

  procedure AddSet(const Name: AnsiString; const Words: TStringArray);
  var
    j: LongInt;
  begin
    if Sets <> '' then
      Sets := Sets + ',';
    Sets := Sets + JsonStr(Name) + ':[';
    for j := 0 to High(Words) do
      Sets := Sets + IfText(j > 0, ',') + JsonStr(Words[j]);
    Sets := Sets + ']';
  end;

  { the set of words of a command, '' = none }
  function SetOf(const Name: AnsiString): AnsiString;
  var
    S: TWebWords;
  begin
    Result := '';
    for S := Low(TWebWords) to High(TWebWords) do
      if Pos(' ' + Name + ' ', WEB_WORDS[S].Commands) > 0 then
      begin
        Include(Used, S);
        Exit(WEB_WORDS[S].Name);
      end;
  end;

  procedure Add(const Use, What, Topic, Kind: AnsiString; const N: TStringArray);
  var
    j: LongInt;
    Names: AnsiString;
  begin
    if Kind = '' then
      Exit;
    Names := '';
    for j := 0 to High(N) do
    begin
      if j > 0 then
        Names := Names + ',';
      Names := Names + JsonStr(N[j]);
    end;
    if Rows <> '' then
      Rows := Rows + ',' + #10;
    Rows := Rows + '{"n":[' + Names + '],"u":' + JsonStr(Use) + ',"w":' + JsonStr(What) + ',"t":' + JsonStr(Topic) +
      ',"k":' + JsonStr(Kind);
    if HelpHasLetter(Use, 'm') or HelpHasLetter(Use, 'flag') then
      Rows := Rows + ',"s":' + JsonStr(SetOf(N[0]));
    Rows := Rows + '}';
  end;

begin
  Rows := '';
  Sets := '';
  Used := [];
  List := HelpShown(E, HelpHas(E, 0, E.Cfg.WebCommands >= 2));
  for k := 0 to High(List) do
    Add(List[k].Use, List[k].What, HELP_TOPICS[List[k].Home].Word, KINDS[HelpWebKind(List[k])], HelpNames(List[k]));
  if E.Cfg.WebCommands >= 2 then
    for k := 0 to High(WEB_SERVER) do
      Add(WEB_SERVER[k].Use, WEB_SERVER[k].What, 'game', 's', SplitWords(Copy(HelpCommand(WEB_SERVER[k].Use), 2, MaxInt)));
  for Which := Low(TWebWords) to High(TWebWords) do
    if Which in Used then
      AddSet(WEB_WORDS[Which].Name, WebWords(E, Which));
  if not ClimbRanking(E) then
    AddSet('w', SplitWords(StringReplace(WEAPON_WORDS, ',', '', [rfReplaceAll])));
  Topics := nil;
  for T := Succ(ctNone) to High(TCmdTopic) do
    for k := 0 to High(List) do
      if (List[k].Home = T) and not (cnAdmin in List[k].Needs) then
      begin
        PushNeed(Topics, HELP_TOPICS[T].Word);
        Break;
      end;
  AddSet('topic', Topics);
  Result := '{"v":1,"script":"zs","level":' + IntToStr(E.Cfg.WebCommands) + ',"version":' + JsonStr(ZS_VERSION_STR) +
    ',"paging":true,"sets":{' + Sets + '},"commands":[' + #10 + Rows + #10 + ']}' + #10;
end;

{ /players of an admin of the website: the slots the other commands take }
procedure CmdWebPlayers(E: TZSEngine; Slot: LongInt);
const
  C: array[0..5] of LongInt = (6, 26, 12, 16, 18, 14);
var
  S, Idx, n: LongInt;
  Account: AnsiString;
begin
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human then
      Inc(n);
  Header(E, Slot, Format('Players on the server: %d', [n]), LINE_W);
  if n = 0 then
  begin
    Out(E, Slot, 'Nobody is on the server now.', CLR_HINT);
    Exit;
  end;
  Row(E, Slot, ['Slot', 'Name', 'Team', 'Kills/deaths', 'Account', 'Here for'], C, CLR_SUBHEADER);
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human then
    begin
      Idx := E.Identity.ProfileIndex(S);
      Account := '-';
      if E.DB.Valid(Idx) then
      begin
        Account := '#' + IntToStr(E.DB.Profiles[Idx]^.ID);
        if IsRealSteam(E.DB.Profiles[Idx]^.ActiveSteam) then
          Account := Account + ' Steam';
      end;
      Row(E, Slot, [IntToStr(S), E.Live[S].Name, BalTeamName(E.Live[S].Team),
        Format('%d/%d', [E.Live[S].MatchKills, E.Live[S].MatchDeaths]), Account,
        FormatDurationShort(Max(0, E.GameTick - E.Live[S].JoinTick) div TICKS_PER_SECOND)], C, WHITE);
    end;
  Out(E, Slot, '/kick, /ban and /pm take the slot, #account or a part of the name.', CLR_HINT);
end;
