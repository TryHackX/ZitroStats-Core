{ zs_commands: [Matrix] - columns and sort flags, the words of a command, names and notes }

const
  { !playermaps: place, map, time, kills, deaths, K/D, won/lost and points; the last game (and the
    mark of the map played now) ends the line - at most 97 of LINE_W }
  PM_MAPS_COLS: array[0..8] of LongInt = (5, 25, 9, 7, 7, 7, 12, 8, 17);
  { the rivals, and the maps of !versus: place, rival or map, kills, deaths, K/D, the points won and
    lost and their difference, the damage both ways; the last fight ends the line - at most 98 of
    LINE_W }
  PM_RIVAL_COLS: array[0..10] of LongInt = (5, 17, 6, 7, 7, 8, 9, 10, 8, 7, 14);
  { !maprivals: place, the two players, their kills, the points won - lost of the first and their
    difference, the damage (the first player's - the second's); the day of the last fight ends the
    line - LINE_W }
  PM_PAIR_COLS: array[0..6] of LongInt = (5, 33, 14, 14, 10, 14, 10);
  { !mapweapstats: weapon, kills, share of the kills, share of the picks of its group, shots, hits,
    Acc%, HS%, damage and players; the time ends the line - at most 90 of LINE_W }
  PM_MAP_WEAPON_COLS: array[0..10] of LongInt = (17, 7, 7, 7, 7, 7, 7, 7, 8, 8, 9);
  { the range of the weapons of a map (!mapweapstats, !mapplayerweapstats): weapon, the longest hit, the
    average distance and air time of the hits, the air time of the kills (the names of the metrics); the
    hits measured end the line - at most 75 of LINE_W }
  PM_RANGE_COLS: array[0..5] of LongInt = (17, 10, 10, 10, 10, 10);
  { the players with the most kills with one weapon on a map (!mapwep): place, nick, kills, deaths,
    K/D, Acc%, HS%, damage; the time ends the line - at most 92 of LINE_W }
  PM_WEAPON_PLAYER_COLS: array[0..8] of LongInt = (5, 22, 8, 8, 8, 8, 7, 8, 10);
  PM_WEAPON_PLAYERS = 5;

  { the parts of the text a view takes (MxParse) }
  MXA_MAP = 1;       { a map first, when the first word names one }
  MXA_WEAPON = 2;    { a weapon after the map: its exact name, of up to three words }
  MXA_PAGE = 4;      { a page number }
  MXA_PLAYER = 8;    { a player, or in the "i" form a position of the ranking }
  MXA_TWO = 16;      { a second player (!versus) }

  { the sets of sort flags: the rivals (!rivals, !mapplayerrivals, the maps of !versus), the pairs of
    a map (!maprivals), the weapon duels (!playermatchup, !mapplayermatchup, !mapmatchup), the maps
    of a player (!playermaps) and the weapons of a map (!mapweapstats) }
  MXF_NONE = -1;
  MXF_RIVALS = 0;
  MXF_PAIRS = 1;
  MXF_DUELS = 2;
  MXF_MAPS = 3;
  MXF_WEAPONS = 4;

  { the flags of each set by their place in it; the first one (0: fights, fights, duels, time, kills)
    is the default }
  RVS_KILLS = 1;
  RVS_DEATHS = 2;
  RVS_KD = 3;
  RVS_DELTA = 4;
  RVS_WON = 5;
  RVS_LOST = 6;
  RVS_DMG = 7;
  RVS_DMGIN = 8;
  RVS_LAST = 9;
  PRS_DMG = 1;
  PRS_POINTS = 2;
  PRS_DELTA = 3;
  PRS_LAST = 4;
  MPS_KILLS = 1;
  MPS_DEATHS = 2;
  MPS_KD = 3;
  MPS_POINTS = 4;
  MPS_WINS = 5;
  MPS_LAST = 6;
  WPS_PICKS = 1;
  WPS_SHOTS = 2;
  WPS_HITS = 3;
  WPS_ACC = 4;
  WPS_HS = 5;
  WPS_DMG = 6;
  WPS_TIME = 7;
  WPS_PLAYERS = 8;
  WPS_HITDIST = 9;
  WPS_LONGHIT = 10;
  WPS_HITAIR = 11;
  WPS_KILLAIR = 12;

  { what the rivals of a record are picked by (TopRivalsText) }
  TRV_VICTIMS = 0;
  TRV_NEMESES = 1;
  TRV_WON = 2;
  TRV_LOST = 3;

type
  { the duels a player won and lost, by his weapon slot and the one the other player held }
  TDuelGrid = array[0..WSLOT_COUNT - 1, 0..WSLOT_COUNT - 1] of LongInt;

  { one map of !versus: the kills, the damage and the points of each of the two against the other;
    HasA, HasB: that side has an entry of the other on the map }
  TVersusMap = record
    MapName: AnsiString;
    AKills, BKills: LongInt;
    ADamage, BDamage: Double;
    LastFight: Double;
    AWon, ALost, BWon, BLost: LongInt;
    HasA, HasB: Boolean;
  end;
  TVersusMapArray = array of TVersusMap;

  { a sort flag of a list: its set, its names, how a title says it ("by <Head>") and what it sorts by
    (<cmd> help) }
  TMxFlag = record
    Kind: LongInt;
    Words: AnsiString;
    Head: AnsiString;
    Help: AnsiString;
  end;

  { what a view of the per-map data was asked for (MxParse) }
  TMxArgs = record
    MapName: AnsiString;   { the map: the one played now when none was named ('' before the first map) }
    MapGiven: Boolean;
    WeaponSlot: LongInt;   { -1 = none }
    FlagSet: LongInt;      { the flags of the command (MXF_*) }
    Sort: LongInt;         { the place of the flag in its set, 0 = the first (the default) }
    Asc: Boolean;
    Page: LongInt;
    PageGiven: Boolean;
    Who, Who2: AnsiString; { the player ('' = the caller); in the "i" form the ranking position(s) }
    Rest: AnsiString;      { a view without a player: the words no part took }
  end;

  { one weapon on one map: the map's own counters (all time) and the per-map records added up }
  TMapWeapon = record
    Slot: LongInt;
    Kills, Picks: Int64;
    RKills, Deaths, Shots, Hits, Headshots, Time: Int64;
    Damage: Double;
    Players: LongInt;      { accounts that used it there }
    { [Bridges]: its hits and kills there measured from their bullet's origin }
    HitDistSum: Double;
    HitDistCount: Int64;
    LongestHit: Single;
    HitAirTicks, HitAirCount, KillAirTicks, KillAirCount: Int64;
  end;
  TMapWeaponArray = array[0..WSLOT_COUNT - 1] of TMapWeapon;

const
  MX_FLAGS: array[0..38] of TMxFlag = (
    (Kind: MXF_RIVALS; Words: ' fights fight '; Head: 'fights'; Help: 'kills both ways; the default'),
    (Kind: MXF_RIVALS; Words: ' kills kill '; Head: 'kills'; Help: 'the player killed the rival'),
    (Kind: MXF_RIVALS; Words: ' deaths death '; Head: 'deaths'; Help: 'the rival killed the player'),
    (Kind: MXF_RIVALS; Words: ' kd kdr '; Head: 'K/D'; Help: 'kills per death'),
    (Kind: MXF_RIVALS; Words: ' delta net '; Head: 'points delta'; Help: 'points won - lost, the best first'),
    (Kind: MXF_RIVALS; Words: ' won '; Head: 'points won'; Help: 'on whom the player gains the most'),
    (Kind: MXF_RIVALS; Words: ' lost '; Head: 'points lost'; Help: 'who takes the most points from the player'),
    (Kind: MXF_RIVALS; Words: ' dmg damage dmgout '; Head: 'damage out'; Help: 'dealt to the rival'),
    (Kind: MXF_RIVALS; Words: ' dmgin dmgtaken '; Head: 'damage in'; Help: 'taken from the rival'),
    (Kind: MXF_RIVALS; Words: ' last recent '; Head: 'last fight'; Help: 'the newest fight first'),
    (Kind: MXF_PAIRS; Words: ' fights fight kills '; Head: 'fights'; Help: 'kills both ways; the default'),
    (Kind: MXF_PAIRS; Words: ' dmg damage '; Head: 'damage'; Help: 'damage both ways'),
    (Kind: MXF_PAIRS; Words: ' points pts '; Head: 'points'; Help: 'points won both ways'),
    (Kind: MXF_PAIRS; Words: ' delta net '; Head: 'points delta'; Help: 'the most one-sided in points first'),
    (Kind: MXF_PAIRS; Words: ' last recent '; Head: 'last fight'; Help: 'the newest fight first'),
    (Kind: MXF_DUELS; Words: ' duels duel '; Head: 'duels'; Help: 'won and lost; the default'),
    (Kind: MXF_DUELS; Words: ' wins win won '; Head: 'wins'; Help: 'duels won'),
    (Kind: MXF_DUELS; Words: ' losses loss lost '; Head: 'losses'; Help: 'duels lost'),
    (Kind: MXF_DUELS; Words: ' rate winrate '; Head: 'win rate'; Help: 'the share of the duels won'),
    (Kind: MXF_MAPS; Words: ' time playtime '; Head: 'time'; Help: 'time played; the default'),
    (Kind: MXF_MAPS; Words: ' kills kill '; Head: 'kills'; Help: ''),
    (Kind: MXF_MAPS; Words: ' deaths death '; Head: 'deaths'; Help: ''),
    (Kind: MXF_MAPS; Words: ' kd kdr '; Head: 'K/D'; Help: 'kills per death'),
    (Kind: MXF_MAPS; Words: ' points pts '; Head: 'points'; Help: 'won - lost on the map'),
    (Kind: MXF_MAPS; Words: ' wins win won '; Head: 'wins'; Help: 'matches won'),
    (Kind: MXF_MAPS; Words: ' last recent '; Head: 'last game'; Help: 'the newest first'),
    (Kind: MXF_WEAPONS; Words: ' kills kill '; Head: 'kills'; Help: 'on the map, all time; the default'),
    (Kind: MXF_WEAPONS; Words: ' picks pick '; Head: 'picks'; Help: 'spawns with the weapon there'),
    (Kind: MXF_WEAPONS; Words: ' shots shot '; Head: 'shots'; Help: ''),
    (Kind: MXF_WEAPONS; Words: ' hits hit '; Head: 'hits'; Help: ''),
    (Kind: MXF_WEAPONS; Words: ' acc accuracy '; Head: 'accuracy'; Help: 'Acc%'),
    (Kind: MXF_WEAPONS; Words: ' hs headshots '; Head: 'headshot share'; Help: 'HS%'),
    (Kind: MXF_WEAPONS; Words: ' dmg damage '; Head: 'damage'; Help: ''),
    (Kind: MXF_WEAPONS; Words: ' time usage '; Head: 'time'; Help: 'time in hand'),
    (Kind: MXF_WEAPONS; Words: ' players users '; Head: 'players'; Help: 'players who used it there'),
    (Kind: MXF_WEAPONS; Words: ' hitdist avghitdist '; Head: 'hit distance'; Help: 'the hits'' average, since 5.6'),
    (Kind: MXF_WEAPONS; Words: ' longesthit longhit '; Head: 'longest hit'; Help: ''),
    (Kind: MXF_WEAPONS; Words: ' hitair avghitair '; Head: 'hit air time'; Help: 'how long the bullets of hits flew'),
    (Kind: MXF_WEAPONS; Words: ' killair avgkillair '; Head: 'kill air time'; Help: 'the same of the kills'));

{ ---------------- arguments ---------------- }

{ the map played now, '' before the first map }
function MatrixMapNow(E: TZSEngine): AnsiString;
begin
  if (E.Match.MapIndex >= 0) and (E.Match.MapIndex < E.DB.MapCount) then
    Result := E.DB.Maps[E.Match.MapIndex].MapName
  else
    Result := '';
end;

{ One map can be played under several styles. Only the running map has a known style. }
function MapObjectiveStyle(E: TZSEngine; const MapName: AnsiString): LongInt;
begin
  if SameText(MapName, MatrixMapNow(E)) then Result := E.Match.GameStyle
  else Result := -1;
end;

{ a map of the statistics by a text: its exact name (any case, a ".pms" left out), else the closest
  name as the map vote finds one (the whole name, its beginning, the beginning of a word, any part;
  the shorter first); -1 = none. A text that starts with # names an account, never a map. }
function MatrixMapIndex(E: TZSEngine; const Text: AnsiString): LongInt;
var
  Names: TStringArray;
  T: AnsiString;
  k: LongInt;
begin
  Result := -1;
  T := MapQuery(Text);
  if (T = '') or (T[1] = '#') then
    Exit;
  Result := E.DB.FindMap(T, False);
  if Result >= 0 then
    Exit;
  Names := nil;
  SetLength(Names, E.DB.MapCount);
  for k := 0 to E.DB.MapCount - 1 do
    Names[k] := E.DB.Maps[k].MapName;
  Result := FindMapIn(Names, T);
end;

{ Text is the name of a player on the server as he is called (any case) }
function OnlineNameIs(E: TZSEngine; const Text: AnsiString): Boolean;
var
  S: LongInt;
begin
  Result := False;
  if Text = '' then
    Exit;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human and SameText(E.Live[S].Name, Text) then
      Exit(True);
end;

{ the words of a text and where each of them starts in it, so that the words from one on can be
  taken as they were typed }
procedure MxWords(const Text: AnsiString; out W: TStringArray; out At: TIntArray);
var
  i, n: LongInt;
begin
  W := nil;
  At := nil;
  n := 0;
  i := 1;
  while i <= Length(Text) do
  begin
    while (i <= Length(Text)) and (Text[i] <= ' ') do
      Inc(i);
    if i > Length(Text) then
      Break;
    SetLength(W, n + 1);
    SetLength(At, n + 1);
    At[n] := i;
    while (i <= Length(Text)) and (Text[i] > ' ') do
      Inc(i);
    W[n] := Copy(Text, At[n], i - At[n]);
    Inc(n);
  end;
end;

{ the place in its set of the flag a word names, -1 for none }
function MxFlagIndex(FlagSet: LongInt; const Word: AnsiString): LongInt;
var
  k, n: LongInt;
  T: AnsiString;
begin
  Result := -1;
  if FlagSet < 0 then
    Exit;
  T := ' ' + LowerCase(Word) + ' ';
  n := 0;
  for k := 0 to High(MX_FLAGS) do
    if MX_FLAGS[k].Kind = FlagSet then
    begin
      if Pos(T, MX_FLAGS[k].Words) > 0 then
        Exit(n);
      Inc(n);
    end;
end;

{ the flag at a place of its set; the first one for a place the set does not have }
function MxFlagAt(FlagSet, Place: LongInt): TMxFlag;
var
  k, n: LongInt;
begin
  Result := Default(TMxFlag);
  n := 0;
  for k := 0 to High(MX_FLAGS) do
    if MX_FLAGS[k].Kind = FlagSet then
    begin
      if (n = 0) or (n = Place) then
        Result := MX_FLAGS[k];
      if n = Place then
        Exit;
      Inc(n);
    end;
end;

{ a word is a sort flag of the set, asc included }
function MxIsFlag(FlagSet: LongInt; const Word: AnsiString): Boolean;
begin
  Result := (FlagSet >= 0) and (SameText(Word, 'asc') or (MxFlagIndex(FlagSet, Word) >= 0));
end;

{ a word that is a sort flag of the set goes into A (the last one counts, asc turns the order round) }
function MxFlagWord(FlagSet: LongInt; const Word: AnsiString; var A: TMxArgs): Boolean;
var
  k: LongInt;
begin
  Result := False;
  if FlagSet < 0 then
    Exit;
  if SameText(Word, 'asc') then
  begin
    A.Asc := True;
    Exit(True);
  end;
  k := MxFlagIndex(FlagSet, Word);
  if k >= 0 then
  begin
    A.Sort := k;
    Result := True;
  end;
end;

{ "fights", "points lost (asc)": what the title of a list says it is sorted by }
function MxSortText(FlagSet, Sort: LongInt; Asc: Boolean): AnsiString;
begin
  Result := MxFlagAt(FlagSet, Sort).Head;
  if Asc then
    Result := Result + ' (asc)';
end;

{ the order of a list in the query the page commands keep, and back }
function MxCode(Sort: LongInt; Asc: Boolean): LongInt;
begin
  Result := Sort * 2 + Ord(Asc);
end;

function MxSortOf(Code: LongInt): LongInt;
begin
  Result := Max(0, Code) div 2;
end;

function MxAscOf(Code: LongInt): Boolean;
begin
  Result := Odd(Max(0, Code));
end;

procedure MxSetPage(var A: TMxArgs; const Word: AnsiString);
begin
  A.Page := Max(1, StrToIntDef(Word, MaxInt));
  A.PageGiven := True;
end;

{ the length (1-3 words) of the exact name of a weapon that starts at the word From - a number is a
  page or a ranking position here, never a weapon -, 0 for none; Slot is its weapon slot }
function MxWeaponAt(const W: TStringArray; From: LongInt; out Slot: LongInt): LongInt;
var
  h, k, Wep: LongInt;
  T: AnsiString;
begin
  Result := 0;
  Slot := -1;
  for h := Min(3, Length(W) - From) downto 1 do
  begin
    T := '';
    for k := From to From + h - 1 do
    begin
      if T <> '' then
        T := T + ' ';
      T := T + W[k];
    end;
    if AllDigits(T) then
      Continue;
    Wep := ResolveWeaponExact(T);
    if (Wep >= 0) and (WepSlot(Wep) >= 0) then
    begin
      Slot := WepSlot(Wep);
      Exit(h);
    end;
  end;
end;

{ the first word of a view names a map of the statistics: its exact name; else the closest one,
  unless the word is a number (a page or a ranking position), an #id, a sort flag of the view, the
  start of a weapon's name (in a view that takes one) or exactly the name of a player on the server }
function MxMapFirst(E: TZSEngine; const W: TStringArray; const Text: AnsiString; Parts, FlagSet: LongInt; ByRank: Boolean;
  out MI: LongInt): Boolean;
var
  T: AnsiString;
  S: LongInt;
begin
  Result := False;
  T := W[0];
  MI := E.DB.FindMap(MapQuery(T), False);
  if MI >= 0 then
    Exit(True);
  if AllDigits(T) or (T[1] = '#') or MxIsFlag(FlagSet, T) then
    Exit;
  if (Parts and MXA_WEAPON <> 0) and (MxWeaponAt(W, 0, S) > 0) then
    Exit;
  if not ByRank and (Parts and MXA_PLAYER <> 0) and (OnlineNameIs(E, T) or OnlineNameIs(E, Trim(Text))) then
    Exit;
  MI := MatrixMapIndex(E, T);
  Result := MI >= 0;
end;

{ The text of a view by the parts it takes (MXA_...) and the flags of its set (MXF_..., MXF_NONE for
  none): map, weapon, flags, page and player in this order, see the top of zs_cmd_matrix.inc. With ByRank
  the words after the flags are ranking positions: [pg] n (two players: n [n2], [pg] n n2); False
  when they are no numbers or too many. A view without a player takes the flags and the page after
  the map in any order and keeps the words that are none of them in Rest. }
function MxParse(E: TZSEngine; const Text: AnsiString; Parts, FlagSet: LongInt; ByRank: Boolean; out A: TMxArgs): Boolean;
var
  W: TStringArray;
  At: TIntArray;
  n, i, m, k, MI, S: LongInt;
begin
  Result := True;
  A := Default(TMxArgs);
  A.MapName := MatrixMapNow(E);
  A.WeaponSlot := -1;
  A.FlagSet := FlagSet;
  A.Page := 1;
  MxWords(Text, W, At);
  n := Length(W);
  i := 0;
  if (Parts and MXA_MAP <> 0) and (n > 0) and MxMapFirst(E, W, Text, Parts, FlagSet, ByRank, MI) then
  begin
    A.MapName := E.DB.Maps[MI].MapName;
    A.MapGiven := True;
    i := 1;
  end;
  { the weapon by its exact name; a single word that is all that is left and exactly the name of a
    player on the server stays the player }
  if (Parts and MXA_WEAPON <> 0) and (i < n) and not MxIsFlag(FlagSet, W[i]) then
  begin
    k := MxWeaponAt(W, i, S);
    if (k > 0) and ((k < n - i) or (k > 1) or ByRank or (Parts and MXA_PLAYER = 0) or not OnlineNameIs(E, W[i])) then
    begin
      A.WeaponSlot := S;
      Inc(i, k);
    end;
  end;
  while (i < n) and MxFlagWord(FlagSet, W[i], A) do
    Inc(i);
  m := n - i;
  if ByRank then
  begin
    for k := i to n - 1 do
      if not AllDigits(W[k]) then
        Exit(False);
    if Parts and MXA_TWO <> 0 then
      case m of
        1: A.Who := W[i];
        2:
          begin
            A.Who := W[i];
            A.Who2 := W[i + 1];
          end;
        3:
          begin
            if Parts and MXA_PAGE = 0 then
              Exit(False);
            MxSetPage(A, W[i]);
            A.Who := W[i + 1];
            A.Who2 := W[i + 2];
          end;
        else
          Exit(False);
      end
    else
      case m of
        0: A.Who := '';
        1: A.Who := W[i];
        2:
          begin
            if Parts and MXA_PAGE = 0 then
              Exit(False);
            MxSetPage(A, W[i]);
            A.Who := W[i + 1];
          end;
        else
          Exit(False);
      end;
    Exit;
  end;
  if Parts and MXA_PLAYER = 0 then
  begin
    while i < n do
    begin
      if (Parts and MXA_PAGE <> 0) and AllDigits(W[i]) then
        MxSetPage(A, W[i])
      else if not MxFlagWord(FlagSet, W[i], A) then
      begin
        if A.Rest <> '' then
          A.Rest := A.Rest + ' ';
        A.Rest := A.Rest + W[i];
      end;
      Inc(i);
    end;
    Exit;
  end;
  { the page before the player; a number alone is the page of the caller's list }
  if (Parts and MXA_PAGE <> 0) and (m >= 1) and AllDigits(W[i]) and ((m >= 2) or (Parts and MXA_TWO = 0)) then
  begin
    MxSetPage(A, W[i]);
    Inc(i);
    Dec(m);
  end;
  if i < n then
    A.Who := TrimRight(Copy(Text, At[i], MaxInt));
  { the order of before: the page after the player ("!rivals alice 2") }
  if (Parts and MXA_PAGE <> 0) and (Parts and (MXA_TWO or MXA_WEAPON) = 0) and not A.PageGiven and (m >= 2) and
     AllDigits(W[n - 1]) then
  begin
    MxSetPage(A, W[n - 1]);
    A.Who := TrimRight(Copy(Text, At[i], At[n - 1] - At[i]));
  end;
end;

{ an "i" form asked for with words that are no ranking position, or with too many }
procedure MxRankUsage(E: TZSEngine; Slot: LongInt; const Usage: AnsiString);
begin
  Out(E, Slot, 'Usage: ' + Usage + '  (n = a position of the points ranking)', CLR_WARN);
end;

{ a text of several words that is a player's whole name ("Old Law", "Agent 8"): nothing is taken from its end }
function WordsAreName(E: TZSEngine; const Text: AnsiString): Boolean;
begin
  Result := (Pos(' ', Text) > 0) and (OnlineNameIs(E, Text) or (Length(E.DB.IndexesOfName(Text)) > 0));
end;

{ the page after the player of !playermatchup ("alice 2", "ak alice 2"), as the other lists take it - unless the
  number belongs to a player's name or to a weapon's ("alice ak 47", "alice spas 12") }
procedure MxTailPage(E: TZSEngine; var A: TMxArgs);
var
  W: TStringArray;
  n: LongInt;
begin
  W := SplitWords(A.Who);
  n := Length(W);
  if A.PageGiven or (n < 2) or not AllDigits(W[n - 1]) or WordsAreName(E, Trim(A.Who)) then
    Exit;
  if A.WeaponSlot < 0 then
    if (ResolveWeaponExact(W[n - 2] + ' ' + W[n - 1]) >= 0) or
       ((n > 2) and (ResolveWeaponExact(W[n - 3] + ' ' + W[n - 2] + ' ' + W[n - 1]) >= 0)) then
      Exit;
  MxSetPage(A, W[n - 1]);
  SetLength(W, n - 1);
  A.Who := JoinWords(W);
end;

{ "[p] [weapon]" of !playermatchup as it was before the weapon came first: the weapon is the longest
  end of the text (up to three words) that is the name of one - a part or a typo of a name only after
  a player -, and a single word that is exactly the name of a player on the server stays the player;
  S = -1 without a weapon }
procedure SplitWhoWeapon(E: TZSEngine; const Rest: AnsiString; out Who: AnsiString; out S: LongInt);
var
  W: TStringArray;
  n, h, k, Wep, Pass: LongInt;
  Head, Tail: AnsiString;
begin
  Who := Trim(Rest);
  S := -1;
  if WordsAreName(E, Who) then
    Exit;
  W := SplitWords(Who);
  n := Length(W);
  for Pass := 1 to 2 do
    for h := Min(3, n) downto 1 do
    begin
      if (Pass = 2) and (h >= n) then
        Continue;
      Tail := '';
      for k := n - h to n - 1 do
      begin
        if Tail <> '' then
          Tail := Tail + ' ';
        Tail := Tail + W[k];
      end;
      { a number alone is a page or a part of a name, never a weapon }
      if AllDigits(Tail) then
        Continue;
      Head := '';
      for k := 0 to n - h - 1 do
      begin
        if Head <> '' then
          Head := Head + ' ';
        Head := Head + W[k];
      end;
      if Pass = 1 then
        Wep := ResolveWeaponExact(Tail)
      else
        Wep := ResolveWeapon(Tail);
      if (Wep < 0) or (WepSlot(Wep) < 0) then
        Continue;
      if (Head = '') and OnlineNameIs(E, Tail) then
        Continue;
      S := WepSlot(Wep);
      Who := Head;
      Exit;
    end;
end;

{ ---------------- names, notes ---------------- }

{ the account id of the caller, 0 for none }
function ViewerId(E: TZSEngine; Slot: LongInt): LongInt;
var
  Idx: LongInt;
begin
  Idx := ViewerIndex(E, Slot);
  if E.DB.Valid(Idx) then
    Result := E.DB.Profiles[Idx]^.ID
  else
    Result := 0;
end;

{ "Map Stats: Alice on ctf_Ash", the name and the map cut so that a title keeps to its frame }
function MatrixTitle(const What, Name, MapName: AnsiString): AnsiString;
begin
  Result := What + ': ' + Copy(Name, 1, 24) + ' on ' + Copy(MapName, 1, 32);
end;

{ how far back the per-map data goes, for the notes of the views }
procedure MatrixKept(E: TZSEngine; Slot: LongInt);
begin
  if E.Cfg.MatrixPruneDays > 0 then
    Out(E, Slot, Format('Per-map data: counted since 5.5 while the statistics count; deleted after %d days ' +
      'without play.', [E.Cfg.MatrixPruneDays]), CLR_HINT)
  else
    Out(E, Slot, 'Per-map data: counted since 5.5 while the statistics count.', CLR_HINT);
  if E.Cfg.MatrixMapPruneDays > 0 then
    Out(E, Slot, Format('A map not played for %d days loses its record.', [E.Cfg.MatrixMapPruneDays]), CLR_HINT);
end;

{ a view of records made before [Matrix] Enabled = 0 shows them with this line }
procedure MatrixOldNote(E: TZSEngine; Slot: LongInt);
begin
  if not E.Cfg.MatrixEnabled then
    Out(E, Slot, 'Not recorded any more ([Matrix] Enabled = 0): this was recorded before.', CLR_WARN);
end;

{ nothing recorded: What, or that nothing is recorded at all }
procedure NoMatrixData(E: TZSEngine; Slot: LongInt; const What: AnsiString);
begin
  if not E.Cfg.MatrixEnabled then
    Out(E, Slot, 'Per-map player data is not recorded on this server ([Matrix] Enabled = 0).', CLR_WARN)
  else
  begin
    Out(E, Slot, What, CLR_WARN);
    MatrixKept(E, Slot);
  end;
end;

{ the account of a view: Who (the caller when ''), or with ByRank the position Who of the points
  ranking; -1 after saying why there is none. Example is the command with a player, for the console;
  NoMap: Who may have been meant as a map }
function MxAccount(E: TZSEngine; Slot: LongInt; const Who: AnsiString; ByRank: Boolean; const Example: AnsiString;
  NoMap: Boolean = False; FlagSet: LongInt = -1): LongInt;
var
  Refused: Boolean;
  W: TStringArray;
begin
  if ByRank then
    Result := PositionIndex(E, Slot, Who)
  else
    Result := TargetIndex(E, Slot, Who);
  if E.DB.Valid(Result) then
    Exit;
  Result := -1;
  if not ByRank and (Slot < 1) and (Who = '') then
  begin
    Out(E, Slot, 'The console has no statistics of its own: name a player, e.g. ' + Example + '.', CLR_WARN);
    Exit;
  end;
  Refused := FindRefused;
  NotFound(E, Slot);
  { a word that is no map and no player: say both }
  if NoMap and not ByRank and not Refused and (Who <> '') then
    Out(E, Slot, Format('"%s" is no map of the statistics either (!topmaps lists them).', [Copy(SplitWords(Who)[0], 1, 24)]),
      CLR_HINT);
  { "!rivals bob kills" }
  W := SplitWords(Who);
  if not ByRank and not Refused and (Length(W) > 1) and MxIsFlag(FlagSet, W[High(W)]) then
    Out(E, Slot, Format('The flags go before the player: "%s %s", not "%1:s %0:s".', [W[High(W)], Copy(W[0], 1, 24)]), CLR_HINT);
end;

{ the map and the account of a view of one player on one map (A from MxParse); False after saying
  why there is none. Cmd is the command without its "i". }
function MxMapAccount(E: TZSEngine; Slot: LongInt; const A: TMxArgs; ByRank: Boolean; const Cmd: AnsiString;
  out Idx: LongInt): Boolean;
begin
  Result := False;
  Idx := -1;
  if A.MapName = '' then
  begin
    if ByRank then
      Out(E, Slot, 'No map is being played: name one, e.g. ' + Cmd + 'i <map> <n>.', CLR_WARN)
    else
      Out(E, Slot, 'No map is being played: name one, e.g. ' + Cmd + ' <map> <player>.', CLR_WARN);
    Exit;
  end;
  Idx := MxAccount(E, Slot, A.Who, ByRank, Cmd + ' <map> <player>', not A.MapGiven, A.FlagSet);
  Result := Idx >= 0;
end;

{ "[map] [p]" (the "i" form: "[map] <n>") of a view of one record: the map, the account and its
  record there; False after saying why there is none. Cmd is the command without its "i". }
function MatrixRecord(E: TZSEngine; Slot: LongInt; const Rest, Cmd: AnsiString; ByRank: Boolean; out MapName: AnsiString;
  out Idx: LongInt; out R: PPlayerMapStats): Boolean;
var
  A: TMxArgs;
begin
  Result := False;
  R := nil;
  Idx := -1;
  MapName := '';
  if not MxParse(E, Rest, MXA_MAP or MXA_PLAYER, MXF_NONE, ByRank, A) then
  begin
    MxRankUsage(E, Slot, Cmd + 'i [map] <n>');
    Exit;
  end;
  MapName := A.MapName;
  if not MxMapAccount(E, Slot, A, ByRank, Cmd, Idx) then
    Exit;
  R := E.DB.PM.Find(E.DB.Profiles[Idx]^.ID, MapName);
  if R = nil then
  begin
    NoMatrixData(E, Slot, Format('No per-map data yet for %s on %s.', [E.DB.Profiles[Idx]^.ActiveName,
      Copy(MapName, 1, 40)]));
    Exit;
  end;
  MatrixOldNote(E, Slot);
  Result := True;
end;
