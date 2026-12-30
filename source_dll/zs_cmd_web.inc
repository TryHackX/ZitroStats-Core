{ zs_commands: what the website may run of the commands and the list of them it offers (zs_engine_webcmd.inc runs them) }

{ the long lists of this second leave room for one of the website: the players in the game keep the last one }
function WebListsFree(E: TZSEngine): Boolean;
begin
  Result := (MonoMs - E.HeavyWindowMs >= 1000) or (E.HeavyInWindow < HEAVY_PER_SECOND - 1);
end;

{ webcmd.json: the commands of this server as the website offers them - n: every name, the first one first; u: how it is
  typed; w: what it does; t: its topic; k: p = a player's, its answer may be shown to everybody, g = only in the game,
  a = an admin's, s = one of Soldat's own for an admin, x = an admin's that only the panel or the console has }
function WebCommandsJson(E: TZSEngine): AnsiString;
const
  KINDS: array[TWebKind] of AnsiString = ('', 'p', 'g', '', 'a', 'x');
var
  List: TCmdHelps;
  k: LongInt;
  Rows: AnsiString;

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
      ',"k":' + JsonStr(Kind) + '}';
  end;

begin
  Rows := '';
  List := HelpShown(E, HelpHas(E, 0, E.Cfg.WebCommands >= 2));
  for k := 0 to High(List) do
    Add(List[k].Use, List[k].What, HELP_TOPICS[List[k].Home].Word, KINDS[HelpWebKind(List[k])], HelpNames(List[k]));
  if E.Cfg.WebCommands >= 2 then
    for k := 0 to High(WEB_SERVER) do
      Add(WEB_SERVER[k].Use, WEB_SERVER[k].What, 'game', 's', SplitWords(Copy(HelpCommand(WEB_SERVER[k].Use), 2, MaxInt)));
  Result := '{"v":1,"script":"zs","level":' + IntToStr(E.Cfg.WebCommands) + ',"version":' + JsonStr(ZS_VERSION_STR) + ',"commands":[' +
    #10 + Rows + #10 + ']}' + #10;
end;

{ /players of an admin of the website: the slots the other commands take }
procedure CmdWebPlayers(E: TZSEngine);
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
  Header(E, 0, Format('Players on the server: %d', [n]), LINE_W);
  if n = 0 then
  begin
    Out(E, 0, 'Nobody is on the server now.', CLR_HINT);
    Exit;
  end;
  Row(E, 0, ['Slot', 'Name', 'Team', 'Kills/deaths', 'Account', 'Here for'], C, CLR_SUBHEADER);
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
      Row(E, 0, [IntToStr(S), E.Live[S].Name, BalTeamName(E.Live[S].Team),
        Format('%d/%d', [E.Live[S].MatchKills, E.Live[S].MatchDeaths]), Account,
        FormatDurationShort(Max(0, E.GameTick - E.Live[S].JoinTick) div TICKS_PER_SECOND)], C, WHITE);
    end;
  Out(E, 0, '/kick, /ban and /pm take the slot, #account or a part of the name.', CLR_HINT);
end;
