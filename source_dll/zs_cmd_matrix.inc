{ zs_commands: what the players did on the maps - the player-on-map records of [Matrix] (zs_matrix):
  a player on one map (!mapplayerstats, !mapplayerotherstats, !mapplayerweapstats, !mapplayerrivals,
  !mapplayermatchup, !playerheatmap), a player over all his maps (!playermaps, !rivals, !versus,
  !playermatchup) and one map with all its players (!maprivals, !mapmatchup, !mapweapstats, !mapwep).

  The words of a command, in this order: the map, when the first word names a map of the statistics -
  its exact name, else the closest one as the map vote finds it -, unless the word is a number, a sort
  flag of the view, the start of a weapon's name (the views that take a weapon) or exactly the name of
  a player on the server and of no map; then the weapon; then the sort flags (asc turns the order
  round); then the page number; then the player - or, in the "i" form of a command, the position in
  the points ranking (the last number). A text without a map is the map played now. The lists also take
  the order "[p] [pg]": a number at the end is the page.

  A record exists since 5.5, once something was counted for the account on the map while the
  statistics counted ([Matrix] Enabled); the records of an account go after [Matrix] MatrixPruneDays
  days without play. The lists page with /zs_next and the others: their query keeps the account ids,
  the order and the map. }

{$I zs_cmd_matrix_args.inc}
{$I zs_cmd_matrix_player.inc}
{$I zs_cmd_matrix_rivals.inc}
{$I zs_cmd_matrix_maps.inc}

{ ---------------- the help of the sort flags ---------------- }

{ <cmd> help of the lists with sort flags: how the commands of a set are used, and its flags }
procedure MxFlagsHelp(E: TZSEngine; Slot, FlagSet: LongInt);
var
  Items: TStringArray;
  F: TMxFlag;
  k: LongInt;
begin
  case FlagSet of
    MXF_RIVALS:
      begin
        Header(E, Slot, 'ZitroStats Rivals - !rivals Help', LINE_W);
        Out(E, Slot, 'Usage: !rivals [flag] [pg] [p]   !rivalsi [flag] [pg] <n>   !versus [flag] [pg] <p> [p2]', CLR_HINT);
        Out(E, Slot, '       !mapplayerrivals [map] [flag] [pg] [p]   !mapplayerrivalsi [map] [flag] [pg] <n>', CLR_HINT);
        Out(E, Slot, '       !versusi [flag] <n> [n2]   n = a position of the points ranking', CLR_HINT);
      end;
    MXF_PAIRS:
      begin
        Header(E, Slot, 'ZitroStats Rivalries of a Map - !maprivals Help', LINE_W);
        Out(E, Slot, 'Usage: !maprivals [map] [flag] [pg]   (the map played now when left out)', CLR_HINT);
      end;
    MXF_DUELS:
      begin
        Header(E, Slot, 'ZitroStats Weapon Matchups - !playermatchup Help', LINE_W);
        Out(E, Slot, 'Usage: !playermatchup [w] [flag] [pg] [p]   !playermatchupi [w] [flag] [pg] <n>', CLR_HINT);
        Out(E, Slot, '       !mapplayermatchup [map] [flag] [pg] [p]   !mapplayermatchupi [map] [flag] [pg] <n>', CLR_HINT);
        Out(E, Slot, '       !mapmatchup [map] [w] [flag] [pg]   n = a position of the points ranking', CLR_HINT);
      end;
    MXF_MAPS:
      begin
        Header(E, Slot, 'ZitroStats Maps of a Player - !playermaps Help', LINE_W);
        Out(E, Slot, 'Usage: !playermaps [flag] [pg] [p]   !playermapsi [flag] [pg] <n>   (n = a ranking position)', CLR_HINT);
      end;
    else
      begin
        Header(E, Slot, 'ZitroStats Weapons of a Map - !mapweapstats Help', LINE_W);
        Out(E, Slot, 'Usage: !mapweapstats [map] [flag] [pg]   one weapon: !mapwep <weapon> [map]', CLR_HINT);
      end;
  end;
  Out(E, Slot, 'The most first by the flag; asc turns the order round. Without a flag: the first one.', CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Items := nil;
  for k := 0 to High(MX_FLAGS) do
    if MX_FLAGS[k].Kind = FlagSet then
    begin
      F := MX_FLAGS[k];
      SetLength(Items, Length(Items) + 1);
      if F.Help <> '' then
        Items[High(Items)] := SplitWords(F.Words)[0] + ' (' + F.Help + ')'
      else
        Items[High(Items)] := SplitWords(F.Words)[0];
    end;
  SetLength(Items, Length(Items) + 1);
  Items[High(Items)] := 'asc (turns the order round)';
  WrapList(E, Slot, '  ', Items, WHITE);
  Footer(E, Slot, LINE_W);
  case FlagSet of
    MXF_RIVALS, MXF_PAIRS:
      begin
        Out(E, Slot, 'Pts Won: what killing the rival paid (after the inactive-victim rule and MinimumPoints) and, with',
          CLR_HINT);
        Out(E, Slot, 'SelfkillMode = zerosum, his selfkills under the player''s fire. Pts Lost: the same the other way.',
          CLR_HINT);
        Out(E, Slot, 'Penalties of teamkills and selfkills and the capture pool move no points between two players.', CLR_HINT);
      end;
    MXF_DUELS:
      begin
        Out(E, Slot, '!mapmatchup without a weapon lists pairs of weapons: wins, losses and rate are the first weapon''s.',
          CLR_HINT);
        Out(E, Slot, 'The same commands: !playermatrix[i], !mapplayermatrix[i], !mapmatrix (matrix = matchup).', CLR_HINT);
      end;
    MXF_WEAPONS:
      begin
        Out(E, Slot, 'Kills and picks: the map''s own counters, all time; the others: the per-map records.', CLR_HINT);
        Out(E, Slot, 'The same commands: !mapweapsstats, !mapwepstats, !mapwepsstats (wep or weap, either works).',
          CLR_HINT);
      end;
  end;
end;

{ ---------------- the commands ---------------- }

{ !playermaps [flag] [pg] [p], !playermapsi [flag] [pg] <n>: every map of a player }
procedure CmdPlayerMaps(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  A: TMxArgs;
  Idx: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_MAPS);
    Exit;
  end;
  if not MxParse(E, Rest, MXA_PAGE or MXA_PLAYER, MXF_MAPS, ByRank, A) then
  begin
    MxRankUsage(E, Slot, '!playermapsi [flag] [pg] <n>');
    Exit;
  end;
  Idx := MxAccount(E, Slot, A.Who, ByRank, '!playermaps <player>', False, A.FlagSet);
  if Idx >= 0 then
    ListPlayerMaps(E, Slot, Idx, A.Sort, A.Asc, A.Page);
end;

{ !rivals [flag] [pg] [p], !rivalsi [flag] [pg] <n>: the rivals of a player over all his maps }
procedure CmdRivals(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  A: TMxArgs;
  Idx: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_RIVALS);
    Exit;
  end;
  if not MxParse(E, Rest, MXA_PAGE or MXA_PLAYER, MXF_RIVALS, ByRank, A) then
  begin
    MxRankUsage(E, Slot, '!rivalsi [flag] [pg] <n>');
    Exit;
  end;
  Idx := MxAccount(E, Slot, A.Who, ByRank, '!rivals <player>', False, A.FlagSet);
  if Idx >= 0 then
    ListRivals(E, Slot, Idx, '', A.Sort, A.Asc, A.Page);
end;

{ !mapplayerrivals [map] [flag] [pg] [p], !mapplayerrivalsi [map] [flag] [pg] <n>: the rivals of a
  player on one map }
procedure CmdMapPlayerRivals(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  A: TMxArgs;
  Idx: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_RIVALS);
    Exit;
  end;
  if not MxParse(E, Rest, MXA_MAP or MXA_PAGE or MXA_PLAYER, MXF_RIVALS, ByRank, A) then
  begin
    MxRankUsage(E, Slot, '!mapplayerrivalsi [map] [flag] [pg] <n>');
    Exit;
  end;
  if MxMapAccount(E, Slot, A, ByRank, '!mapplayerrivals', Idx) then
    ListRivals(E, Slot, Idx, A.MapName, A.Sort, A.Asc, A.Page);
end;

{ the map of a view of one map (A from MxParse): words no part took name it when no map came first
  (a map after the flags), else they are said to be ignored; False after saying why there is none }
function MxMapOfView(E: TZSEngine; Slot: LongInt; var A: TMxArgs; const Cmd: AnsiString): Boolean;
var
  MI: LongInt;
begin
  Result := False;
  if A.Rest <> '' then
  begin
    if A.MapGiven then
      Out(E, Slot, Format('[Note] Ignored: %s (%s help lists the sort flags)', [Copy(A.Rest, 1, 40), Cmd]), CLR_HINT)
    else
    begin
      MI := MatrixMapIndex(E, A.Rest);
      if MI < 0 then
      begin
        Out(E, Slot, 'Map not found: ' + Copy(A.Rest, 1, 40), CLR_BAD);
        Exit;
      end;
      A.MapName := E.DB.Maps[MI].MapName;
      A.MapGiven := True;
    end;
  end;
  if A.MapName = '' then
  begin
    Out(E, Slot, 'No map is being played: name one, e.g. ' + Cmd + ' <map>.', CLR_WARN);
    Exit;
  end;
  Result := True;
end;

{ !maprivals [map] [flag] [pg]: the pairs of players of a map. It goes through every record of the
  map, so it counts toward the list limits - once the map is known. }
procedure CmdMapRivals(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; Admin: Boolean);
var
  A: TMxArgs;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_PAIRS);
    Exit;
  end;
  MxParse(E, Rest, MXA_MAP or MXA_PAGE, MXF_PAIRS, False, A);
  if MxMapOfView(E, Slot, A, '!maprivals') and HeavyAllowed(E, Slot, Admin) then
    ListMapRivals(E, Slot, A.MapName, A.Sort, A.Asc, A.Page);
end;

{ !versus [flag] [pg] <p> [p2], !versusi [flag] <n> [n2] }
procedure VersusUsage(E: TZSEngine; Slot: LongInt);
begin
  Out(E, Slot, 'Usage: !versus [flag] [pg] <player> [player2]   !versusi [flag] <n> [n2]   (!versus help: the flags)',
    CLR_WARN);
  Out(E, Slot, 'player2 = you when left out; a name with spaces: its #id; n = a position of the points ranking', CLR_HINT);
end;

{ !versus [flag] [pg] <p> [p2]: two players head to head, p2 = the caller when left out; the whole text
  is one player when it is exactly the name of a player on the server or of an account, else the first
  word is p and the rest p2. !versusi [flag] <n> [n2]: the same by ranking positions. }
procedure CmdVersus(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  A: TMxArgs;
  T, A1, A2: AnsiString;
  W: TStringArray;
  IA, IB: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_RIVALS);
    Exit;
  end;
  if not MxParse(E, Rest, MXA_PAGE or MXA_PLAYER or MXA_TWO, MXF_RIVALS, ByRank, A) or (A.Who = '') then
  begin
    VersusUsage(E, Slot);
    Exit;
  end;
  if ByRank then
  begin
    IA := PositionIndex(E, Slot, A.Who);
    if not E.DB.Valid(IA) then
    begin
      NotFound(E, Slot);
      Exit;
    end;
    if A.Who2 = '' then
      IB := MxAccount(E, Slot, '', False, '!versusi <n> <n2>')
    else
      IB := MxAccount(E, Slot, A.Who2, True, '');
  end
  else
  begin
    T := A.Who;
    if (Pos(' ', T) = 0) or OnlineNameIs(E, T) or (Length(E.DB.IndexesOfName(T)) > 0) then
    begin
      A1 := T;
      A2 := '';
    end
    else
    begin
      W := SplitWords(T, 2);
      A1 := W[0];
      A2 := Trim(W[1]);
    end;
    IA := FindProfileText(E, A1, Slot);
    if not E.DB.Valid(IA) then
    begin
      NotFound(E, Slot);
      Exit;
    end;
    IB := MxAccount(E, Slot, A2, False, '!versus <player> <player2>');
  end;
  if IB < 0 then
    Exit;
  if IA = IB then
  begin
    Out(E, Slot, 'Two different players, please: !versus <player> [player2].', CLR_WARN);
    Exit;
  end;
  ListVersus(E, Slot, E.DB.Profiles[IA]^.ID, E.DB.Profiles[IB]^.ID, A.Sort, A.Asc, A.Page);
end;

{ !playermatchup [w] [flag] [pg] [p] (also !playermatrix; the order [p] [w] works as well),
  !playermatchupi [w] [flag] [pg] <n>: the weapon matchups of a player over all his maps }
procedure CmdPlayerMatchup(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  A: TMxArgs;
  Who: AnsiString;
  S, Idx: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_DUELS);
    Exit;
  end;
  if not MxParse(E, Rest, MXA_WEAPON or MXA_PAGE or MXA_PLAYER, MXF_DUELS, ByRank, A) then
  begin
    MxRankUsage(E, Slot, '!playermatchupi [w] [flag] [pg] <n>');
    Exit;
  end;
  if not ByRank then
    MxTailPage(E, A);
  Who := A.Who;
  S := A.WeaponSlot;
  if not ByRank and (S < 0) then
    SplitWhoWeapon(E, A.Who, Who, S);
  Idx := MxAccount(E, Slot, Who, ByRank, '!playermatchup [w] <player>', False, A.FlagSet);
  if Idx >= 0 then
    ListPlayerDuels(E, Slot, Idx, '', S, A.Sort, A.Asc, A.Page);
end;

{ !mapplayermatchup [map] [flag] [pg] [p] (also !mapplayermatrix), !mapplayermatchupi [map] [flag]
  [pg] <n>: the weapon matchups of a player on one map }
procedure CmdMapPlayerMatchup(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; ByRank: Boolean);
var
  A: TMxArgs;
  Idx: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_DUELS);
    Exit;
  end;
  if not MxParse(E, Rest, MXA_MAP or MXA_PAGE or MXA_PLAYER, MXF_DUELS, ByRank, A) then
  begin
    MxRankUsage(E, Slot, '!mapplayermatchupi [map] [flag] [pg] <n>');
    Exit;
  end;
  if MxMapAccount(E, Slot, A, ByRank, '!mapplayermatchup', Idx) then
    ListPlayerDuels(E, Slot, Idx, A.MapName, -1, A.Sort, A.Asc, A.Page);
end;

{ !mapmatchup [map] [w] [flag] [pg] (also !mapmatrix): the weapon matchups of a map; a text that is
  exactly a weapon's name is the weapon on the map played now, unless a map is called so. The words no
  part took are the map (after a weapon or the flags), else a weapon by a part or a typo of its name. }
procedure CmdMapMatchup(E: TZSEngine; Slot: LongInt; const Rest: AnsiString);
var
  A: TMxArgs;
  S, MI: LongInt;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_DUELS);
    Exit;
  end;
  MxParse(E, Rest, MXA_MAP or MXA_WEAPON or MXA_PAGE, MXF_DUELS, False, A);
  if A.Rest <> '' then
  begin
    MI := -1;
    if not A.MapGiven then
      MI := MatrixMapIndex(E, A.Rest);
    if MI >= 0 then
    begin
      A.MapName := E.DB.Maps[MI].MapName;
      A.MapGiven := True;
    end
    else if A.WeaponSlot < 0 then
    begin
      S := WeaponSlotOrSay(E, Slot, A.Rest, '!wep');
      if S < 0 then
        Exit;
      A.WeaponSlot := S;
    end
    else if not A.MapGiven then
    begin
      Out(E, Slot, 'Map not found: ' + Copy(A.Rest, 1, 40), CLR_BAD);
      Exit;
    end
    else
      Out(E, Slot, Format('[Note] Ignored: %s (!mapmatchup help lists the sort flags)', [Copy(A.Rest, 1, 40)]), CLR_HINT);
  end;
  if A.MapName = '' then
  begin
    Out(E, Slot, 'No map is being played: name one, e.g. !mapmatchup <map> [weapon].', CLR_WARN);
    Exit;
  end;
  ShowMapMatchups(E, Slot, A.MapName, A.WeaponSlot, A.Sort, A.Asc, A.Page);
end;

{ !mapweapstats [map] [flag] [pg] (also !mapweapsstats): every weapon used on a map. It goes through
  every record of the map, so it counts toward the list limits - once the map is known. }
procedure CmdMapWeapStats(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; Admin: Boolean);
var
  A: TMxArgs;
begin
  if SameText(Rest, 'help') then
  begin
    MxFlagsHelp(E, Slot, MXF_WEAPONS);
    Exit;
  end;
  MxParse(E, Rest, MXA_MAP or MXA_PAGE, MXF_WEAPONS, False, A);
  if MxMapOfView(E, Slot, A, '!mapweapstats') and HeavyAllowed(E, Slot, Admin) then
    ListMapWeapons(E, Slot, A.MapName, A.Sort, A.Asc, A.Page);
end;

{ !mapwep <weapon> [map] (also !mapweapon): one weapon on a map; the weapon is the longest start of
  the text (up to three words) that names one - whole names first, then a part or a typo of a single
  word -, the rest is the map (the one played now when left out). A heavy list, as !mapweapstats. }
procedure CmdMapWeapon(E: TZSEngine; Slot: LongInt; const Rest: AnsiString; Admin: Boolean);
var
  W: TStringArray;
  At: TIntArray;
  n, h, k, Pass, Wep, S, MI: LongInt;
  Head, MapText, MapName: AnsiString;
begin
  if (Rest = '') or SameText(Rest, 'help') then
  begin
    WeaponHelp(E, Slot, 'Map Weapon Lookup', 'Usage: !mapwep <weapon> [map]   (the map played now when left out)',
      'e.g. !mapwep ak   !mapwep barrett ctf_ash   !mapwep desert eagles ash   !mapwep 8');
    Exit;
  end;
  MxWords(Rest, W, At);
  n := Length(W);
  S := -1;
  MapText := '';
  for Pass := 1 to 2 do
  begin
    for h := Min(3, n) downto 1 do
    begin
      Head := '';
      for k := 0 to h - 1 do
      begin
        if Head <> '' then
          Head := Head + ' ';
        Head := Head + W[k];
      end;
      if Pass = 1 then
        Wep := ResolveWeaponExact(Head)
      else
        Wep := ResolveWeapon(Head);
      if (Wep >= 0) and (WepSlot(Wep) >= 0) then
      begin
        S := WepSlot(Wep);
        if h < n then
          MapText := TrimRight(Copy(Rest, At[h], MaxInt));
        Break;
      end;
    end;
    if S >= 0 then
      Break;
  end;
  if S < 0 then
  begin
    Out(E, Slot, WeaponProblem(W[0], '!mapwep'), CLR_BAD);
    Exit;
  end;
  if MapText = '' then
  begin
    MapName := MatrixMapNow(E);
    if MapName = '' then
    begin
      Out(E, Slot, 'No map is being played: name one, e.g. !mapwep ' + LowerCase(SlotShortName(S)) + ' <map>.', CLR_WARN);
      Exit;
    end;
  end
  else
  begin
    MI := MatrixMapIndex(E, MapText);
    if MI < 0 then
    begin
      Out(E, Slot, 'Map not found: ' + Copy(MapText, 1, 40), CLR_BAD);
      Exit;
    end;
    MapName := E.DB.Maps[MI].MapName;
  end;
  if HeavyAllowed(E, Slot, Admin) then
    ShowMapWeapon(E, Slot, MapName, S);
end;

{ the first field of the query of a list of the per-map data (the fields end with |); Q keeps the rest }
function CutField(var Q: AnsiString): AnsiString;
var
  p: LongInt;
begin
  p := Pos('|', Q);
  if p = 0 then
  begin
    Result := Q;
    Q := '';
  end
  else
  begin
    Result := Copy(Q, 1, p - 1);
    Delete(Q, 1, p);
  end;
end;

{ /zs_next and the others on a list of the per-map data, from what the list kept in its query: the
  account ids, a weapon slot, the order and the map (last, as it may hold anything) }
procedure MatrixPage(E: TZSEngine; Slot, Kind: LongInt; const Query: AnsiString; Page: LongInt);
var
  Q: AnsiString;
  Idx, S, Code, Other: LongInt;
begin
  Q := Query;
  if Kind = QK_MAPRIVALS then
  begin
    Code := StrToIntDef(CutField(Q), 0);
    ListMapRivals(E, Slot, Q, MxSortOf(Code), MxAscOf(Code), Page);
    Exit;
  end;
  if Kind = QK_MAPWEAPONS then
  begin
    Code := StrToIntDef(CutField(Q), 0);
    ListMapWeapons(E, Slot, Q, MxSortOf(Code), MxAscOf(Code), Page);
    Exit;
  end;
  if Kind = QK_MAPMATCHUP then
  begin
    S := StrToIntDef(CutField(Q), -1);
    Code := StrToIntDef(CutField(Q), 0);
    ShowMapMatchups(E, Slot, Q, S, MxSortOf(Code), MxAscOf(Code), Page);
    Exit;
  end;
  Idx := E.DB.IndexOfId(StrToIntDef(CutField(Q), 0));
  if not E.DB.Valid(Idx) then
  begin
    NotFound(E, Slot);
    Exit;
  end;
  case Kind of
    QK_PLAYERMAPS:
      begin
        Code := StrToIntDef(CutField(Q), 0);
        ListPlayerMaps(E, Slot, Idx, MxSortOf(Code), MxAscOf(Code), Page);
      end;
    QK_RIVALS:
      begin
        Code := StrToIntDef(CutField(Q), 0);
        ListRivals(E, Slot, Idx, Q, MxSortOf(Code), MxAscOf(Code), Page);
      end;
    QK_VERSUS:
      begin
        Other := StrToIntDef(CutField(Q), 0);
        Code := StrToIntDef(CutField(Q), 0);
        ListVersus(E, Slot, E.DB.Profiles[Idx]^.ID, Other, MxSortOf(Code), MxAscOf(Code), Page);
      end;
    QK_PMATCHUP:
      begin
        S := StrToIntDef(CutField(Q), -1);
        if (S < -1) or (S >= WSLOT_COUNT) then
          S := -1;
        Code := StrToIntDef(CutField(Q), 0);
        ListPlayerDuels(E, Slot, Idx, Q, S, MxSortOf(Code), MxAscOf(Code), Page);
      end;
  end;
end;
