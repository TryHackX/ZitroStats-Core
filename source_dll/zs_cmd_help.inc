{ zs_commands: !zitro - of the commands of zs_help those this server and this player have: the topics on one
  screen, the commands of a topic or a word, one command by its name, and every command in pages }

const
  { the arguments an example takes when none must be given, the most telling first }
  HELP_EXAMPLES: array[0..5] of AnsiString = ('m', 'p', 'w', 'map', 't', 'season');
  { the commands on a page: with the title, the letters and the hint of the pages it is as long as a page of !top }
  HELP_LINES = 14;

{ what this server has - Climb, the mode played, the switches of its settings - and who asks }
function HelpHas(E: TZSEngine; Slot: LongInt; Admin: Boolean): TCmdNeeds;
var
  Idx: LongInt;
  Known: Boolean;

  procedure Put(Need: TCmdNeed; Ok: Boolean);
  begin
    if Ok then
      Include(Result, Need);
  end;

begin
  Result := [];
  Put(cnClimb, E.ClimbOn);
  Put(cnMapTop, E.ClimbOn and E.Cfg.ClimbTopCommand);
  Put(cnNoFights, ClimbRanking(E));
  Put(cnFights, not ClimbRanking(E));
  Put(cnReplays, E.Cfg.ClimbReplayBots > 0);
  Put(cnTele, E.Cfg.ClimbTele);
  { ReviewSource = web: the runs are decided on the website }
  Put(cnReview, E.Cfg.ClimbReviewSource <> 1);
  Put(cnHud, E.Cfg.HudEnabled);
  Put(cnMatrix, E.Cfg.MatrixEnabled);
  Put(cnPlayerHeat, E.Cfg.MatrixPlayerHeatmap);
  Put(cnLastFight, E.Cfg.LastFightEnabled);
  Put(cnSeasons, E.Cfg.SeasonsEnabled or (E.DB.Server.SeasonId > 0) or (Length(E.DB.Seasons) > 0));
  Put(cnInbox, InboxOn(E));
  Put(cnTeamMode, E.TeamGame);
  Put(cnTeams, E.TeamGame and not E.ClimbOn);
  Put(cnPM, E.Match.GameStyle = GS_PM);
  Put(cnRM, E.Match.GameStyle = GS_RM);
  Put(cnVote, MvOn(E, MVC_VOTE));
  Put(cnNextMap, MvOn(E, MVC_NEXTMAP));
  Put(cnLastMap, MvOn(E, MVC_LASTMAP));
  Put(cnRandomMap, MvOn(E, MVC_RANDOMMAP));
  Put(cnMap, MvOn(E, MVC_MAP));
  Put(cnVoteMap, MvOn(E, MVC_VOTEMAP));
  Put(cnSlashVoteMap, MvOn(E, MVC_SLASHVOTEMAP));
  Put(cnMaps, MvOn(E, MVC_MAPS));
  Put(cnAllMaps, MvOn(E, MVC_ALLMAPS));
  Put(cnSearchMap, MvOn(E, MVC_SEARCHMAP));
  { the flags go back where the mode has team flags }
  Put(cnFlagReset, MvOn(E, MVC_RESFLAG) and CaptureStyle(E.Match.GameStyle));
  Put(cnLists, ListsOn(E));
  Put(cnAdmin, Admin);
  { the password commands are for a player without Steam whose account is known by now (AccountHelp) }
  Put(cnPlayer, Slot > 0);
  if (Slot > 0) and not E.Identity.IsPending(Slot) and not E.Identity.IsSteamSession(Slot) and not E.Identity.OnHelper(Slot) then
  begin
    Idx := E.Identity.ProfileIndex(Slot);
    Known := E.DB.Valid(Idx);
    Put(cnPassword, True);
    Put(cnNewAccount, Known and not IsRegistered(E.DB.Profiles[Idx]^));
    Put(cnLoggedIn, Known and IsRegistered(E.DB.Profiles[Idx]^) and not E.Identity.Slots[Slot].Locked);
    Put(cnMail, E.Cfg.MailEnabled);
    Put(cnDropPassword, E.Cfg.AllowPasswordRemoval);
  end;
end;

{ the commands this server and this player have, as they are here, in the order of the help: topic by topic }
function HelpShown(E: TZSEngine; const Has: TCmdNeeds): TCmdHelps;
var
  T: TCmdTopic;
  k, n: LongInt;
  H: TCmdHelp;
  Key: AnsiString;
begin
  { the key that saves too ([Climb] SaveKey) }
  if E.Cfg.ClimbSaveKey = 'throw' then
    Key := ', or the throw weapon key'
  else if E.Cfg.ClimbSaveKey = 'changeweapon' then
    Key := ', or the change weapon key'
  else if E.Cfg.ClimbSaveKey = 'flagthrow' then
    Key := ', or the flag throw key'
  else
    Key := '';
  Result := nil;
  SetLength(Result, Length(CMD_HELP));
  n := 0;
  for T := Succ(ctNone) to High(TCmdTopic) do
    for k := 0 to High(CMD_HELP) do
    begin
      if not (CMD_HELP[k].Needs <= Has) then
        Continue;
      { !zitro on the website: what runs there }
      if E.WebAsk.Running and not (HelpWebKind(CMD_HELP[k]) in [wkPublic, wkAdmin]) then
        Continue;
      H := HelpHere(CMD_HELP[k], Has);
      if H.Home <> T then
        Continue;
      H.What := StringReplace(H.What, '<key>', Key, []);
      Result[n] := H;
      Inc(n);
    end;
  SetLength(Result, n);
end;

function HelpColor(const H: TCmdHelp): LongInt;
begin
  if cnAdmin in H.Needs then
    Result := CLR_OBJECTIVE
  else
    Result := WHITE;
end;

{ a command as it could be typed, '' for one that is typed alone or takes a secret: what must be given
  filled in, or the first thing that may be. ByPlace: the form that takes a place of the ranking instead
  of the player (!wep w* [p] is !wepi ak 3) }
function HelpExample(E: TZSEngine; const H: TCmdHelp; ByPlace: Boolean): AnsiString;
var
  W: TStringArray;
  k, i: LongInt;
  S: AnsiString;

  { something the command takes for a letter on this server; Again: the second of its kind }
  function Sample(const Letter: AnsiString; Again: Boolean = False): AnsiString;
  var
    C: AnsiString;
  begin
    Result := '';
    C := HelpCommand(H.Use);
    if Letter = 'm' then
    begin
      if Pos('weapons', C) > 0 then
        Result := 'acc'
      else if E.ClimbOn and (C = '!topmapsby') then
        Result := 'caps'
      { the lists of a period count climbing where the plain ones do }
      else if (E.ClimbOn and (Copy(C, 1, 10) = '!topseason')) or (ClimbRanking(E) and ((Copy(C, 1, 7) = '!topday') or
         (Copy(C, 1, 8) = '!topweek') or (Copy(C, 1, 9) = '!topmonth'))) then
        Result := 'maps'
      else if ClimbRanking(E) then
        Result := 'climbmaps'
      else
        Result := 'kills';
    end
    else if (Letter = 'p') and ByPlace then
      Result := '3'
    { the names everybody starts with }
    else if Letter = 'p' then
      Result := BoolToStr(Again, 'Boogie', 'Major')
    else if Letter = 'w' then
      Result := 'ak'
    else if Letter = 'map' then
      Result := E.Match.MapName
    else if Letter = 't' then
    begin
      if Pos('map', H.Use) > 0 then
        Result := 'ctf'
      else if Pos('zitro', H.Use) > 0 then
        Result := 'map'
      else
        Result := 'maj';
    end
    else if Letter = 'season' then
      Result := '2'
    else if Letter = 'n' then
      Result := '3'
    else if (Letter = 'nr') or (Letter = 'run') then
      Result := BoolToStr(Again, '15', '12')
    else if Letter = 'team' then
      Result := 'spec'
    else if Letter = 'pg' then
      Result := '2';
  end;

begin
  W := SplitWords(H.Use);
  Result := W[0];
  if ByPlace then
    Result := W[0][1] + SplitWords(H.Places)[0];
  { what must be given (and the place) }
  for k := 1 to High(W) do
    if (W[k][Length(W[k])] = '*') or (ByPlace and ((W[k] = '[p]') or (Copy(W[k], 1, 3) = '[p|'))) then
    begin
      if W[k][1] = '[' then
        S := Sample('p')
      else
        S := Sample(Copy(W[k], 1, Length(W[k]) - 1), W[k] = W[k - 1]);
      if S = '' then
        Exit('');
      Result := Result + ' ' + S;
    end;
  if Result <> W[0] then
    Exit;
  { nothing must: a metric, else the first of the rest that has an example ([map on|off] is no single word) }
  for i := 0 to High(HELP_EXAMPLES) do
    for k := 1 to High(W) do
      if (W[k][1] = '[') and (W[k][Length(W[k])] = ']') and HelpHasLetter(W[0] + ' ' + W[k], HELP_EXAMPLES[i]) and
         (Sample(HELP_EXAMPLES[i]) <> '') then
        Exit(Result + ' ' + Sample(HELP_EXAMPLES[i]));
  Result := '';
end;

{ under commands: how those that show a player take a place of the ranking, and what the letters of the
  usages mean - only what is there }
procedure HelpLegend(E: TZSEngine; Slot: LongInt; const List: array of TCmdHelp);
var
  Parts, Places: TStringArray;
  k, i: LongInt;
  Used: Boolean;

  { the command whose help lists what Letter can be: the first that has it, for a metric that may be left
    out its command by metrics (!topday kills is !topdayby kills, !toppoints kills is !topby kills). Of
    several commands each has a list of its own: an example }
  function HelpOf(const Letter: AnsiString): AnsiString;
  var
    j, Count: LongInt;
    ByMetrics: AnsiString;
  begin
    Result := '';
    ByMetrics := '';
    Count := 0;
    for j := 0 to High(List) do
    begin
      if not HelpHasLetter(List[j].Use, Letter) then
        Continue;
      Inc(Count);
      if (Letter <> 'm') or (Pos(' m*', List[j].Use) > 0) then
      begin
        if Result = '' then
          Result := HelpCommand(List[j].Use);
      end
      else if ByMetrics = '' then
      begin
        ByMetrics := HelpCommand(List[j].Use) + 'by';
        if not IsZitroCommand(ByMetrics) then
          ByMetrics := '!topby';
      end;
    end;
    if Result = '' then
      Result := ByMetrics;
    if Count > 1 then
      Result := 'e.g. ' + Result;
  end;

  procedure Sign(const Text, Means: AnsiString);
  var
    j: LongInt;
  begin
    for j := 0 to High(List) do
      if Pos(Text, List[j].Use) > 0 then
      begin
        SetLength(Parts, Length(Parts) + 1);
        Parts[High(Parts)] := Means;
        Exit;
      end;
  end;

begin
  Places := nil;
  for k := 0 to High(List) do
    if List[k].Places <> '' then
    begin
      SetLength(Places, Length(Places) + 1);
      Places[High(Places)] := HelpExample(E, List[k], True);
    end;
  WrapList(E, Slot, 'By place in the ranking: ', Places, CLR_HINT);
  Parts := nil;
  for i := 0 to High(HELP_LETTERS) do
  begin
    Used := False;
    for k := 0 to High(List) do
      Used := Used or HelpHasLetter(List[k].Use, HELP_LETTERS[i].Letter);
    if not Used then
      Continue;
    SetLength(Parts, Length(Parts) + 1);
    Parts[High(Parts)] := StringReplace(StringReplace(HELP_LETTERS[i].Means, '<m>', HelpOf('m'), []),
      '<flag>', HelpOf('flag'), []);
  end;
  Sign('*', '* needed');
  Sign('[', '[ ] optional');
  Sign('|', '| or');
  OutParts(E, Slot, Parts, CLR_HINT);
end;

{ commands with their sentences, one a line, the sentences in a column; Titled: under the names of their topics }
procedure HelpRows(E: TZSEngine; Slot: LongInt; const List: array of TCmdHelp; Titled: Boolean);
var
  k, W: LongInt;
  Fits: Boolean;
begin
  W := 0;
  for k := 0 to High(List) do
    W := Max(W, Length(List[k].Use) + 2);
  { a long usage would push a long sentence out of the line: the column gives way to it }
  repeat
    Fits := True;
    for k := 0 to High(List) do
      if Max(W, Length(List[k].Use) + 1) + Length(List[k].What) > LINE_W then
        Fits := False;
    if not Fits then
      Dec(W);
  until Fits or (W <= 1);
  for k := 0 to High(List) do
  begin
    if Titled and ((k = 0) or (List[k].Home <> List[k - 1].Home)) then
      Section(E, Slot, Format('%s: !zitro %s', [HELP_TOPICS[List[k].Home].Title, HELP_TOPICS[List[k].Home].Word]), LINE_W);
    Row(E, Slot, [List[k].Use, List[k].What], [W], HelpColor(List[k]));
  end;
end;

{ a page of commands; Titled: under the names of their topics }
procedure HelpPage(E: TZSEngine; Slot: LongInt; const List: TCmdHelps; Titled: Boolean; const Title, Query: AnsiString;
  Page: LongInt);
var
  PageOf: TIntArray;
  Here: array of TCmdHelp;
  k, n, Used, Pages: LongInt;
  Head: Boolean;
begin
  { the page of every command: a topic starts with its name, also where it goes on }
  PageOf := nil;
  SetLength(PageOf, Length(List));
  Pages := 1;
  Used := 0;
  for k := 0 to High(List) do
  begin
    Head := Titled and ((Used = 0) or (List[k].Home <> List[k - 1].Home));
    if Used + 1 + Ord(Head) > HELP_LINES then
    begin
      Inc(Pages);
      Used := 0;
      Head := Titled;
    end;
    PageOf[k] := Pages;
    Inc(Used, 1 + Ord(Head));
  end;
  Page := EnsureRange(Page, 1, Pages);
  Here := nil;
  SetLength(Here, Length(List));
  n := 0;
  for k := 0 to High(List) do
    if PageOf[k] = Page then
    begin
      Here[n] := List[k];
      Inc(n);
    end;
  SetLength(Here, n);
  Header(E, Slot, Format('%s [Page %d/%d]', [Title, Page, Pages]), LINE_W);
  HelpRows(E, Slot, Here, Titled);
  HelpLegend(E, Slot, Here);
  PageHint(E, Slot, Page, Pages, 'commands');
  Remember(E, Slot, QK_HELP, Query, Page, Pages);
end;

{ !zitro alone: a line for every topic with its first commands }
procedure HelpFront(E: TZSEngine; Slot: LongInt; const List: TCmdHelps);
const
  { the word to type, the name of the topic; its commands fill the line }
  C: array[0..1] of LongInt = (9, 20);
var
  T: TCmdTopic;
  k, Color: LongInt;
  Line, Name: AnsiString;
begin
  Header(E, Slot, 'ZitroStats ' + ZS_VERSION_STR + ' by TryHackX - commands', LINE_W);
  if E.ClimbOn then
    Out(E, Slot, 'A run starts with your first move and ends when you capture the flag. R (reload) = start again.',
      CLR_HINT);
  for T := Succ(ctNone) to High(TCmdTopic) do
  begin
    Line := '';
    Color := WHITE;
    for k := 0 to High(List) do
      if List[k].Home = T then
      begin
        Name := HelpCommand(List[k].Use);
        if Line = '' then
          Color := HelpColor(List[k])
        else if C[0] + C[1] + Length(Line) + 2 + Length(Name) > LINE_W then
          Break
        else
          Line := Line + '  ';
        Line := Line + Name;
      end;
    if Line <> '' then
      Row(E, Slot, [HELP_TOPICS[T].Word, HELP_TOPICS[T].Title, Line], C, Color);
  end;
  Out(E, Slot, '!zitro map = the map commands and what they do (any word from the left, or any other to search)',
    CLR_HINT);
  Out(E, Slot, '!zitro topby = one command   !zitro all = every command, page by page', CLR_HINT);
end;

{ the commands a word names: with ! or / the one typed so, when there is one (!bal and /bal are two) }
function HelpFind(const List: TCmdHelps; const Word: AnsiString): TCmdHelps;
var
  k, i, Pass, n: LongInt;
  Bare: AnsiString;
  L: TStringArray;
  Hit: Boolean;
begin
  Result := nil;
  Bare := BareCommand(Word);
  { the name as typed, then one of the same word: !resflags is !resflag }
  for Pass := 1 to 3 do
  begin
    for k := 0 to High(List) do
    begin
      if (Pass = 1) and (List[k].Use[1] <> Word[1]) then
        Continue;
      L := HelpNames(List[k]);
      Hit := False;
      for i := 0 to High(L) do
        if Pass < 3 then
          Hit := Hit or (BareCommand(L[i]) = Bare)
        else
          Hit := Hit or (HelpWord(L[i]) = HelpWord(Bare));
      if Hit then
      begin
        n := Length(Result);
        SetLength(Result, n + 1);
        Result[n] := List[k];
      end;
    end;
    if Length(Result) > 0 then
      Exit;
  end;
end;

{ one command (or two of one name): how it is typed, what it does, an example, its other names, what the
  letters mean }
procedure HelpCard(E: TZSEngine; Slot: LongInt; const Found: TCmdHelps);
var
  k, i: LongInt;
  Title, Example: AnsiString;
  Names: TStringArray;
  Named: Boolean;
begin
  Title := HelpCommand(Found[0].Use);
  for k := 1 to High(Found) do
    Title := Title + ' and ' + HelpCommand(Found[k].Use);
  Header(E, Slot, 'ZitroStats - ' + Title, LINE_W);
  HelpRows(E, Slot, Found, False);
  Named := False;
  for k := 0 to High(Found) do
  begin
    Example := HelpExample(E, Found[k], False);
    if Example <> '' then
      Out(E, Slot, 'Example: ' + Example, CLR_ACTIVITY);
    Names := SplitWords(Found[k].Others);
    for i := 0 to High(Names) do
      Names[i] := Found[k].Use[1] + Names[i];
    WrapList(E, Slot, 'Other names: ', Names, CLR_ACTIVITY);
    { the resets and the account commands take a whole name only }
    Named := Named or ((HelpHasLetter(Found[k].Use, 'p') or HelpHasLetter(Found[k].Use, 'map')) and
      not (Found[k].Home in [ctReset, ctAccount]));
  end;
  HelpLegend(E, Slot, Found);
  if Named then
    Out(E, Slot, 'A part of a name is enough.', CLR_HINT);
  Out(E, Slot, Format('More like it: !zitro %s', [HELP_TOPICS[Found[0].Home].Word]), CLR_HINT);
end;

{ no command has the word: up to three with a name like it, and the topics }
procedure HelpNothing(E: TZSEngine; Slot: LongInt; const List: TCmdHelps; const Words: TStringArray);
const
  SIMILAR = 3;
var
  Order: TIntArray;
  Near, Topics: TStringArray;
  k: LongInt;
  Word: AnsiString;
begin
  Out(E, Slot, Format('No command here for "%s".', [Clip(JoinWords(Words), 40)]), CLR_WARN);
  Near := nil;
  if Length(Words) = 1 then
  begin
    Word := HelpWord(Words[0]);
    PrepareSort(Length(List), 1);
    for k := 0 to High(List) do
    begin
      SortKeys[k] := -HelpNearness(List[k], Word);
      SortTie[k] := -k;
    end;
    { the closest, and those a letter further }
    Order := BestRows(Length(List), SIMILAR);
    for k := 0 to High(Order) do
      if (SortKeys[Order[k]] > -MaxInt) and (SortKeys[Order[k]] >= SortKeys[Order[0]] - 1) then
      begin
        SetLength(Near, Length(Near) + 1);
        Near[High(Near)] := HelpCommand(List[Order[k]].Use);
      end;
  end;
  WrapList(E, Slot, 'Close to it: ', Near, CLR_HINT);
  Topics := nil;
  for k := 0 to High(List) do
    if (k = 0) or (List[k].Home <> List[k - 1].Home) then
    begin
      SetLength(Topics, Length(Topics) + 1);
      Topics[High(Topics)] := HELP_TOPICS[List[k].Home].Word;
    end;
  WrapList(E, Slot, 'Topics: ', Topics, CLR_HINT);
  Out(E, Slot, 'The commands of a topic: !zitro map. Every command: !zitro all', CLR_HINT);
end;

{ the topic a word means on this server: one that has commands here }
function HelpTopicHere(const List: TCmdHelps; const Word: AnsiString): TCmdTopic;
var
  k: LongInt;
begin
  Result := HelpTopicOf(HelpWord(Word));
  for k := 0 to High(List) do
    if List[k].Home = Result then
      Exit;
  Result := ctNone;
end;

{ the commands every word fits, the best first: of its topic, by a name, by a search word or the sentence }
procedure HelpSearch(E: TZSEngine; Slot: LongInt; const List: TCmdHelps; const Words: TStringArray; Page: LongInt);
var
  Found: TCmdHelps;
  { of every word: as it is compared, its topic here, and the topic's own word }
  Keys, Own: TStringArray;
  Topics: array of TCmdTopic;
  Order: TIntArray;
  k, i, n, S, Sum: LongInt;

  { another word of a topic finds what the topic's own finds: mapa as map }
  function Score(const H: TCmdHelp; Nth: LongInt): LongInt;
  var
    ByTopic: LongInt;
  begin
    Result := HelpScore(H, Keys[Nth], Topics[Nth]);
    if Own[Nth] = Keys[Nth] then
      Exit;
    ByTopic := HelpScore(H, Own[Nth], Topics[Nth]);
    if (Result < 0) or ((ByTopic >= 0) and (ByTopic < Result)) then
      Result := ByTopic;
  end;

begin
  Topics := nil;
  Keys := nil;
  Own := nil;
  SetLength(Topics, Length(Words));
  SetLength(Keys, Length(Words));
  SetLength(Own, Length(Words));
  for i := 0 to High(Words) do
  begin
    Topics[i] := HelpTopicHere(List, Words[i]);
    Keys[i] := HelpWord(Words[i]);
    Own[i] := Keys[i];
    if Topics[i] <> ctNone then
      Own[i] := HelpWord(HELP_TOPICS[Topics[i]].Word);
  end;
  PrepareSort(Length(List), 1);
  n := 0;
  for k := 0 to High(List) do
  begin
    Sum := 0;
    for i := 0 to High(Words) do
    begin
      S := Score(List[k], i);
      if S < 0 then
      begin
        Sum := -1;
        Break;
      end;
      Inc(Sum, S);
    end;
    if Sum >= 0 then
      Inc(n)
    else
      Sum := MaxInt;
    SortKeys[k] := -Sum;
    SortTie[k] := -k;
  end;
  if n = 0 then
  begin
    HelpNothing(E, Slot, List, Words);
    Exit;
  end;
  Order := BestRows(Length(List), n);
  Found := nil;
  SetLength(Found, n);
  for k := 0 to n - 1 do
    Found[k] := List[Order[k]];
  HelpPage(E, Slot, Found, False, Format('Commands for "%s" (%d)', [Clip(JoinWords(Words), 40), n]), JoinWords(Words), Page);
end;

{ !zitro [topic or word | command | all] [page]: a number alone is a page of every command. A word that names
  a topic of this server is the topic (map), with ! or / the command (!map) }
function HelpOfStaff(E: TZSEngine; Slot: LongInt; const List: TCmdHelps): TCmdHelps;
var
  k, n: LongInt;
begin
  Result := nil;
  SetLength(Result, Length(List));
  n := 0;
  for k := 0 to High(List) do
    if not (cnAdmin in List[k].Needs) or E.StaffMay(Slot, HelpCommand(List[k].Use)) then
    begin
      Result[n] := List[k];
      Inc(n);
    end;
  SetLength(Result, n);
end;

procedure CmdZitro(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; Page: LongInt; Admin: Boolean);
var
  List, Found: TCmdHelps;
  Words: TStringArray;
begin
  if Admin or (E.StaffRole(Slot) = '') then
    List := HelpShown(E, HelpHas(E, Slot, Admin))
  else
    { [Rights]: the commands of the admins this player may use, beside those of the players }
    List := HelpOfStaff(E, Slot, HelpShown(E, HelpHas(E, Slot, True)));
  Words := SplitWords(Rest);
  if (Length(Words) > 0) and IsWholeNumber(Words[High(Words)]) then
  begin
    Page := PageNumber(Words[High(Words)]);
    SetLength(Words, High(Words));
    if Length(Words) = 0 then
      Words := ['all'];
  end;
  if (Length(Words) = 0) or (HelpWord(Words[0]) = '') or ((Length(Words) = 1) and SameText(Words[0], 'help')) then
    HelpFront(E, Slot, List)
  else if (Length(Words) = 1) and SameText(Words[0], 'all') then
    HelpPage(E, Slot, List, True, Format('Every command (%d)', [Length(List)]), 'all', Page)
  else
  begin
    Found := nil;
    if (Length(Words) = 1) and ((Words[0][1] in ['!', '/']) or (HelpTopicHere(List, Words[0]) = ctNone)) then
      Found := HelpFind(List, Words[0]);
    if Length(Found) > 0 then
      HelpCard(E, Slot, Found)
    else
      HelpSearch(E, Slot, List, Words, Page);
  end;
end;
