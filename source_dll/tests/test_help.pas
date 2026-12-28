program test_help;

{ !zitro (zs_help: the table and the search, zs_cmd_help.inc: what a server and a player have).

  The table is complete: every name the library takes (the lists of zs_commands) is in it as a command,
  another name or the form for a ranking place; no name is there twice; every row is a command the engine
  answers; every line fits LINE_W. A command that is added to the library without a row fails here.

  Then the help itself on every kind of server: the topics on one screen, the pages, one command, the
  search (one and many, Polish words, the words players really typed), what is not there for this server
  or this player. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_config, zs_db, zs_engine, zs_commands, zs_help;

const
  { names of the lists of zs_commands that have no row on purpose, each with its reason: none so far }
  NO_ROW: array[0..0] of record Name, Reason: AnsiString end = (
    (Name: ''; Reason: ''));
  { a bare name of two rows on purpose: !bal shows the balance to everybody, /bal changes the teams (admins);
    !votemap and /votemap have a switch of [MapVote] each }
  TWO_ROWS = ' bal votemap ';

type
  TServer = (svDM, svPM, svRM, svCTF, svClimb, svClimbFights);

const
  SERVER_NAMES: array[TServer] of AnsiString = ('survival deathmatch', 'pointmatch', 'rambomatch', 'capture the flag',
    'climb', 'climb that counts fights');

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt = 0;
  Lines: TStringList;
  { the commands of the last walk through every page }
  Shown: TStringList;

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
    for k := 0 to Min(Lines.Count, 30) - 1 do
      WriteLn('       > ', Lines[k]);
  end;
end;

procedure DeleteTree(const Dir: AnsiString);
var
  SR: TSearchRec;
  P: AnsiString;
begin
  if not DirectoryExists(Dir) then
    Exit;
  if FindFirst(IncludeTrailingPathDelimiter(Dir) + '*', faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Name = '.') or (SR.Name = '..') then
        Continue;
      P := IncludeTrailingPathDelimiter(Dir) + SR.Name;
      if (SR.Attr and faDirectory) <> 0 then
        DeleteTree(P)
      else
        DeleteFile(P);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  RemoveDir(Dir);
end;

procedure Push(Ev: TZSEvent);
begin
  Engine.PushEvent(Ev);
  Inc(Pushed);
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
    Sleep(1);
  end;
  Result := True;
end;

procedure MapAfter(const Name: AnsiString; Style, Flags: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := Style;
  Ev.I[1] := 10;
  Ev.I[3] := Flags;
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
  Ev.S3 := 'HW' + Name;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  Ev.I[0] := Team;
  Ev.I[1] := 1;
  Push(Ev);
end;

{ the answer of the help, as the engine thread gives it }
procedure Ask(Slot: LongInt; const Text: AnsiString; Admin: Boolean = False);
var
  A: TZSAction;
  Source: LongInt;
begin
  while Engine.PopAction(A) do
    ;
  Source := SRC_CHAT;
  if Slot = 0 then
    Source := SRC_CONSOLE;
  EnterCriticalSection(Engine.StateLock);
  try
    ExecuteCommand(Engine, Slot, SplitWords(Text), Source, Admin or (Slot = 0));
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Lines.Clear;
  while Engine.PopAction(A) do
    if (A.Kind in [ACT_WRITELN, ACT_CONSOLE]) and (A.Slot = Slot) then
      Lines.Add(A.Text);
end;

function Has(const Part: AnsiString): Boolean;
begin
  Result := Pos(Part, Lines.Text) > 0;
end;

{ the line a usage starts, -1 = none }
function LineOf(const Use: AnsiString): LongInt;
var
  k: LongInt;
begin
  for k := 0 to Lines.Count - 1 do
    if (Lines[k] = Use) or (Pos(Use + ' ', Lines[k]) = 1) then
      Exit(k);
  Result := -1;
end;

function Lists(const Use: AnsiString): Boolean;
begin
  Result := LineOf(Use) >= 0;
end;

function Fits: Boolean;
var
  k: LongInt;
begin
  Result := Lines.Count > 0;
  for k := 0 to Lines.Count - 1 do
    if (Length(Lines[k]) > LINE_W) or ((Copy(Lines[k], 1, 2) = '==') and (Length(Lines[k]) <> LINE_W)) then
    begin
      WriteLn('       ', Length(Lines[k]), ': ', Lines[k]);
      Result := False;
    end;
end;

{ the answer without its first line, which quotes the word }
function Body: AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 1 to Lines.Count - 1 do
    Result := Result + Lines[k] + #10;
end;

function SameBody(Slot: LongInt; const A, B: AnsiString): Boolean;
var
  First: AnsiString;
begin
  Ask(Slot, A);
  First := Body;
  Ask(Slot, B);
  Result := (First <> '') and (First = Body);
end;

procedure SetServer(S: TServer);
begin
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbEnabled := S >= svClimb;
  Engine.Cfg.ClimbCountCombat := S = svClimbFights;
  Engine.Cfg.ClimbTopCommand := True;
  Engine.Cfg.ClimbReplayBots := 2;
  Engine.Cfg.ClimbTele := True;
  Engine.Cfg.LastFightEnabled := S < svClimb;
  LeaveCriticalSection(Engine.StateLock);
  case S of
    svDM: MapAfter('dm_test', GS_DM, MF_SURVIVAL);
    svPM: MapAfter('pm_test', GS_PM, 0);
    svRM: MapAfter('rm_test', GS_RM, 0);
    else MapAfter('ctf_test', GS_CTF, 0);
  end;
  WaitProcessed;
end;

{ ---------------- the table ---------------- }

procedure TestTable;
var
  Names, Bare: TStringList;
  All, L: TStringArray;
  k, i, n: LongInt;
  T: TCmdTopic;
  S, Twice, Missing, Unknown, Wide, Letters, Unused: AnsiString;
  Rows: array[TCmdTopic] of LongInt;
  Has: TCmdNeeds;

  { usage and sentence of a row fit a line, whatever its server }
  procedure Measure(const Use, What: AnsiString);
  begin
    { the longest words for the key that saves }
    if Length(Use) + 1 + Length(StringReplace(What, '<key>', ', or the change weapon key', [])) > LINE_W then
      Wide := Wide + ' ' + Use;
    if (What = '') or (Length(What) > 62) or (What[Length(What)] = '.') then
      Wide := Wide + ' "' + What + '"';
  end;

  { every argument that must be given has its letter in the legend }
  procedure Explained(const Use: AnsiString);
  var
    W: TStringArray;
    j, m: LongInt;
    Found: Boolean;
  begin
    W := SplitWords(Use);
    for j := 1 to High(W) do
    begin
      if (W[j][Length(W[j])] <> '*') or (W[j] = '0-6*') then
        Continue;
      Found := False;
      for m := 0 to High(HELP_LETTERS) do
        Found := Found or (HELP_LETTERS[m].Letter + '*' = W[j]);
      if not Found then
        Letters := Letters + ' ' + Use;
    end;
  end;

begin
  Names := TStringList.Create;
  Bare := TStringList.Create;
  try
    Names.CaseSensitive := True;
    Twice := '';
    Unknown := '';
    Wide := '';
    Letters := '';
    for T := Low(T) to High(T) do
      Rows[T] := 0;
    for k := 0 to High(CMD_HELP) do
    begin
      Inc(Rows[CMD_HELP[k].Home]);
      Measure(CMD_HELP[k].Use, CMD_HELP[k].What);
      Explained(CMD_HELP[k].Use);
      if CMD_HELP[k].Kind <> [] then
      begin
        Has := CMD_HELP[k].Kind;
        Measure(HelpHere(CMD_HELP[k], Has).Use, HelpHere(CMD_HELP[k], Has).What);
        Explained(HelpHere(CMD_HELP[k], Has).Use);
        if HelpCommand(HelpHere(CMD_HELP[k], Has).Use) <> HelpCommand(CMD_HELP[k].Use) then
          Wide := Wide + ' (another command) ' + CMD_HELP[k].Use;
      end;
      L := HelpNames(CMD_HELP[k]);
      for i := 0 to High(L) do
      begin
        { a name with its ! or /: one row has it }
        S := CMD_HELP[k].Use[1] + L[i];
        if Names.IndexOf(S) >= 0 then
          Twice := Twice + ' ' + S;
        Names.Add(S);
        if Bare.IndexOf(L[i]) < 0 then
          Bare.Add(L[i])
        else if Pos(' ' + L[i] + ' ', TWO_ROWS) = 0 then
          Twice := Twice + ' ' + L[i];
        { the game passes it on, and nobody is told of a command that is not there }
        if not IsZitroCommandFrom(S, SRC_CHAT) then
          Unknown := Unknown + ' ' + S;
        if (cnAdmin in CMD_HELP[k].Needs) <> (IsAdminCommand(L[i]) or (S = '/bal')) then
          Unknown := Unknown + ' (admin) ' + S;
      end;
    end;
    Missing := '';
    { PLAYER_COMMANDS ends with those of CLIMB_COMMANDS }
    All := SplitWords(PLAYER_COMMANDS + IDENTITY_COMMANDS + ADMIN_COMMANDS);
    if Pos(CLIMB_COMMANDS, PLAYER_COMMANDS) = 0 then
      Missing := ' (CLIMB_COMMANDS)';
    n := 0;
    for k := 0 to High(All) do
    begin
      if Bare.IndexOf(All[k]) >= 0 then
        Continue;
      S := '';
      for i := 0 to High(NO_ROW) do
        if NO_ROW[i].Name = All[k] then
          S := NO_ROW[i].Reason;
      if S = '' then
        Missing := Missing + ' ' + All[k]
      else
        Inc(n);
    end;
    Check(Format('every name of PLAYER_, CLIMB_, IDENTITY_ and ADMIN_COMMANDS is in the table (%d names, %d rows, %d left ' +
      'out with a reason)%s', [Length(All), Length(CMD_HELP), n, Missing]), Missing = '');
    Check('no name is in the table twice' + Twice, Twice = '');
    Check('every name of the table is a command the game passes on, the admin rows those of the admins' + Unknown,
      Unknown = '');
    Check('every usage with its sentence fits a line, no sentence is longer than 62 or ends with a dot' + Wide, Wide = '');
    Check('every argument that must be given has its letter explained' + Letters, Letters = '');
    Unused := '';
    for i := 0 to High(HELP_LETTERS) do
    begin
      n := 0;
      for k := 0 to High(CMD_HELP) do
        n := n + Ord(HelpHasLetter(CMD_HELP[k].Use, HELP_LETTERS[i].Letter)) +
          Ord(HelpHasLetter(CMD_HELP[k].KindUse, HELP_LETTERS[i].Letter));
      if n = 0 then
        Unused := Unused + ' ' + HELP_LETTERS[i].Letter;
    end;
    Check('no letter is explained that no usage has' + Unused, Unused = '');
    S := '';
    for T := Succ(ctNone) to High(T) do
    begin
      if Rows[T] = 0 then
        S := S + ' ' + HELP_TOPICS[T].Word;
      { the word of a topic, and its other words, mean that topic }
      L := SplitWords(HELP_TOPICS[T].Word + ' ' + HELP_TOPICS[T].More);
      for i := 0 to High(L) do
        if HelpTopicOf(HelpWord(L[i])) <> T then
          S := S + ' ' + L[i];
    end;
    Check('every topic has commands and words of its own' + S, (S = '') and (Rows[ctNone] = 0));
  finally
    Names.Free;
    Bare.Free;
  end;
end;

procedure TestWords;
begin
  Check('one and many are one word, ! and / are no part of it', (HelpWord('maps') = 'map') and (HelpWord('!Maps') = 'map') and
    (HelpWord('/stats') = 'stat') and (HelpWord('weapons') = HelpWord('weapon')) and (HelpWord('pass') = 'pass') and
    (HelpWord('  !topby ') = 'topby') and (HelpWord('!') = '') and (HelpWord('') = ''));
  { "bron" and "glosowanie" with the Polish letters, as UTF-8 and as the Windows code page 1250 }
  Check('Polish letters without their signs, in both encodings', (HelpWord('bro'#$C5#$84) = 'bron') and
    (HelpWord('bro'#$F1) = 'bron') and (HelpWord('G'#$C5#$82'osowanie') = 'glosowanie') and
    (HelpWord('g'#$B3'osowanie') = 'glosowanie') and (HelpWord('przeci'#$C4#$85'g') = 'przeciag') and
    (HelpWord(#$A3'ap') = 'lap') and (HelpWord(#$C5#$BB'aba') = 'zaba'));
  Check('Polish words of the topics', (HelpTopicOf('mapa') = ctMap) and (HelpTopicOf('mapy') = ctMap) and
    (HelpTopicOf(HelpWord('czas')) = ctTime) and (HelpTopicOf('czasy') = ctTime) and (HelpTopicOf('rekord') = ctTime) and
    (HelpTopicOf('rekordy') = ctTime) and (HelpTopicOf('ranking') = ctTop) and (HelpTopicOf('bron') = ctWeapon) and
    (HelpTopicOf('bronie') = ctWeapon) and (HelpTopicOf('konto') = ctAccount) and
    (HelpTopicOf('glosowanie') = ctVote) and (HelpTopicOf('serwer') = ctServer) and (HelpTopicOf('pomoc') = ctServer) and
    (HelpTopicOf('statystyki') = ctStats));
  Check('a letter of a usage is a word of its arguments, never a part of one or of the command',
    HelpHasLetter('!top [pg|p|m]', 'm') and HelpHasLetter('!top [pg|p|m]', 'pg') and
    not HelpHasLetter('!mapstats [map]', 'm') and not HelpHasLetter('!s', 's') and not HelpHasLetter('!topby m* [pg]', 'p') and
    HelpHasLetter('!top [save|coop] [map] [pg]', 'save|coop') and not HelpHasLetter('!topid [s|#id]', 'id') and
    HelpHasLetter('!versus [flag] [pg] p* [p2]', 'p2'));
end;

{ ---------------- the help on a server ---------------- }

{ every page of every command, in order; the commands shown go to Shown }
procedure WalkAll(S: TServer; Slot: LongInt; Admin: Boolean; out Pages, Rows, Longest: LongInt; out Ok: Boolean);
var
  k, p, i: LongInt;
  U: AnsiString;
begin
  Shown.Clear;
  Pages := 1;
  Rows := 0;
  Longest := 0;
  Ok := True;
  p := 1;
  repeat
    if p = 1 then
      Ask(Slot, '!zitro all', Admin)
    else
      Ask(Slot, '/zs_next', Admin);
    Ok := Ok and Fits;
    Longest := Max(Longest, Lines.Count);
    if p = 1 then
    begin
      i := Pos('[Page 1/', Lines[0]);
      Pages := StrToIntDef(Copy(Lines[0], i + 8, Pos(']', Lines[0]) - i - 8), 0);
    end;
    Ok := Ok and (Pos(Format('[Page %d/%d]', [p, Pages]), Lines[0]) > 0);
    for k := 1 to Lines.Count - 1 do
      if Lines[k][1] in ['!', '/'] then
      begin
        U := HelpCommand(Lines[k]);
        Ok := Ok and (Shown.IndexOf(U) < 0);
        Shown.Add(U);
        Inc(Rows);
      end;
    Inc(p);
  until p > Pages;
end;

{ the Polish words the owner asked for find commands on every kind of server (weapons where fights count) }
procedure TestPolish(S: TServer);
const
  WORDS: array[0..17] of AnsiString = ('mapa', 'mapy', 'czas', 'czasy', 'ranking', 'punkty', 'sezon', 'konto', 'glosowanie',
    'serwer', 'pomoc', 'statystyki', 'rekord', 'rekordy', 'bron', 'bronie', 'g'#$C5#$82'osowanie', 'komendy');
var
  k: LongInt;
  Bad: AnsiString;
begin
  Bad := '';
  for k := 0 to High(WORDS) do
  begin
    Ask(1, '!zitro ' + WORDS[k]);
    if not Fits or (Has('Commands for "') = ((S = svClimb) and (Copy(WORDS[k], 1, 4) = 'bron'))) then
      Bad := Bad + ' ' + WORDS[k];
  end;
  Check(SERVER_NAMES[S] + ': the Polish words find commands' + Bad, Bad = '');
end;

procedure TestServer(S: TServer);
var
  Pages, Rows, Longest, k: LongInt;
  Ok: Boolean;
  N, Bad: AnsiString;
  Before: LongInt;
  T: TCmdTopic;
  Last: LongInt;
begin
  SetServer(S);
  N := SERVER_NAMES[S];
  Ask(1, '!zitro');
  Check(Format('%s: !zitro is one screen (%d lines), the version first', [N, Lines.Count]), Fits and (Lines.Count <= 18) and
    (Pos('ZitroStats ' + ZS_VERSION_STR, Lines[0]) > 0) and Has('!zitro all') and not Has('/zs_reload'));
  Ask(1, '!zitro', True);
  Check(Format('%s: an admin sees the admin topics too (%d lines)', [N, Lines.Count]), Fits and
    (Lines.Count <= 18 + 2 * Ord(S = svClimbFights)) and Has('Admin: the library') and Has('Admin: accounts') and
    (Has('Admin: climb') = (S >= svClimb)));
  { the topics in their order, the ones of the runs first on a climb server only }
  Last := 0;
  Ok := True;
  for T := Succ(ctNone) to High(T) do
    for k := 1 to Lines.Count - 1 do
      if Pos(PadR(HELP_TOPICS[T].Word, 9) + HELP_TOPICS[T].Title, Lines[k]) = 1 then
      begin
        Ok := Ok and (k > Last);
        Last := k;
      end;
  Check(N + ': the topics in their order', Ok and (Last > 0) and
    ((Pos('run      Your run', Lines[2]) = 1) = (S >= svClimb)) and ((Pos('top      Rankings', Lines[1]) = 1) = (S < svClimb)));
  WalkAll(S, 1, False, Pages, Rows, Longest, Ok);
  Check(Format('%s: !zitro all, %d commands on %d pages of %d lines at most', [N, Rows, Pages, Longest]), Ok and
    (Longest <= 22));
  Before := Rows;
  WalkAll(S, 1, True, Pages, Rows, Longest, Ok);
  Check(Format('%s: ... %d for an admin, on %d pages', [N, Rows, Pages]), Ok and (Rows > Before) and (Longest <= 22));
  { a card for every command that is here, and for no other }
  Bad := '';
  for k := 0 to High(CMD_HELP) do
  begin
    Ask(1, '!zitro ' + HelpCommand(CMD_HELP[k].Use), True);
    Ok := Pos('ZitroStats - ' + HelpCommand(CMD_HELP[k].Use) + ' ', Lines[0]) > 0;
    if not Fits or (Ok <> (Shown.IndexOf(HelpCommand(CMD_HELP[k].Use)) >= 0)) then
      Bad := Bad + ' ' + HelpCommand(CMD_HELP[k].Use);
  end;
  Check(N + ': a card for every command that is here, and for no other' + Bad, Bad = '');
  TestPolish(S);
end;

{ ---------------- every row reaches the dispatcher ---------------- }

{ a command alone through the engine, as the game sends it: anything it answers - a line, a move, a respawn }
function Answered(Slot: LongInt; const Text: AnsiString): Boolean;
var
  Ev: TZSEvent;
  A: TZSAction;
begin
  while Engine.PopAction(A) do
    ;
  EnterCriticalSection(Engine.StateLock);
  Engine.Extra[Slot].HeavyUntilMs := 0;
  Engine.Extra[Slot].SearchUntilMs := 0;
  Engine.HeavyWindowMs := 0;
  LeaveCriticalSection(Engine.StateLock);
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := SRC_COMMAND;
  if Text[1] = '!' then
    Ev.I[0] := SRC_CHAT;
  Ev.I[1] := Ord(Slot = 1);
  Push(Ev);
  WaitProcessed;
  Result := False;
  while Engine.PopAction(A) do
    Result := Result or (A.Slot = Slot) or (A.Kind = ACT_BROADCAST);
  { !checkmessages waits for the database, which this test does not have }
  Result := Result or (Engine.Extra[Slot].InboxWaitMs <> 0);
end;

procedure TestDispatcher;
var
  S: TServer;
  k: LongInt;
  Silent, Never: AnsiString;
  Has: TCmdNeeds;
  Tried: array of Boolean;

  { what the row needs, from the server and the player as they are set up here }
  function Here(const H: TCmdHelp): Boolean;
  begin
    Ask(1 + 2 * Ord(cnPassword in H.Needs), '!zitro ' + HelpCommand(H.Use), cnAdmin in H.Needs);
    Result := Pos('ZitroStats - ' + HelpCommand(H.Use), Lines[0]) > 0;
  end;

begin
  SetLength(Tried, Length(CMD_HELP));
  Silent := '';
  for S := Low(S) to High(S) do
  begin
    SetServer(S);
    for k := 0 to High(CMD_HELP) do
    begin
      Has := CMD_HELP[k].Needs;
      { /zs_reload reads the settings of this test back: last }
      if Tried[k] or (CMD_HELP[k].Use = '/zs_reload') or not Here(CMD_HELP[k]) then
        Continue;
      Tried[k] := True;
      if not Answered(1 + 2 * Ord(cnPassword in Has), HelpCommand(CMD_HELP[k].Use)) then
        Silent := Silent + ' ' + HelpCommand(CMD_HELP[k].Use);
    end;
  end;
  Check('the engine answers every command of the table' + Silent, Silent = '');
  Never := '';
  for k := 0 to High(CMD_HELP) do
    if not Tried[k] and (CMD_HELP[k].Use <> '/zs_reload') then
      Never := Never + ' ' + CMD_HELP[k].Use;
  { /changepass is for a player who has set a password, which this test does not do }
  Check('no row that no server shows' + Never, Never = ' /changepass pw* npw* npw*');
end;

{ ---------------- the search and one command ---------------- }

procedure TestSearch;
var
  k: LongInt;
begin
  SetServer(svCTF);
  Check('map and maps, weapon and weapons, stat and stats give the same', SameBody(1, '!zitro map', '!zitro maps') and
    SameBody(1, '!zitro weapon', '!zitro weapons') and SameBody(1, '!zitro stat', '!zitro stats') and
    SameBody(1, '!zitro MAP', '!zitro maps'));
  Check('... and the Polish words', SameBody(1, '!zitro map', '!zitro mapa') and SameBody(1, '!zitro map', '!zitro mapy') and
    SameBody(1, '!zitro weapon', '!zitro bro'#$C5#$84) and SameBody(1, '!zitro weapon', '!zitro bro'#$F1) and
    SameBody(1, '!zitro vote', '!zitro glosowanie') and SameBody(1, '!zitro server', '!zitro serwer') and
    SameBody(1, '!zitro stats', '!zitro statystyki') and SameBody(1, '!zitro account', '!zitro konto'));
  Ask(1, '!zitro ranking');
  Check('ranking: the rankings, !top first, and what else speaks of a ranking', (LineOf('!top [pg|p|m]') = 1) and
    (LineOf('!topday [pg|m]') = 2) and Has('Commands for "ranking" ('));
  Ask(1, '!zitro sezon');
  Check('sezon: the commands of the seasons', Lists('!topseason [season] [m]') and Lists('!seasons [pg]') and Fits);
  Ask(1, '!zitro punkty');
  Check('punkty: the ranking', Lists('!top [pg|p|m]') and Lists('!rank [p]'));
  Ask(1, '!zitro pomoc');
  Check('pomoc: this help and the contact', Lists('!zitro [t|pg|all]') and Lists('!contact'));

  Ask(1, '!zitro map');
  Check('!zitro map: a page of the commands with their sentences, the topic first', Has('Commands for "map" (') and
    (LineOf('!map [map]') = 1) and (LineOf('!maps [pg|map]') = 2) and Has('vote for it') and Lists('!mapstats [map]') and
    not Lists('!nextmap') and Has('/zs_next') and Fits);
  Ask(1, '/zs_next');
  Check('/zs_next: then the names with the word, then the sentences', Has('Commands for "map" (') and Has('[Page 2/') and
    Lists('!nextmap') and (LineOf('!mapplayerstats [map] [p]') < LineOf('!nextmap')) and
    (LineOf('!nextmap') < LineOf('!randomlist nr*')) and Fits);
  Ask(1, '/zs_prev');
  Check('/zs_prev', Has('[Page 1/') and Lists('!map [map]'));
  Ask(1, '!zitro map 2');
  Check('!zitro map 2: the second page', Has('Commands for "map" (') and Has('[Page 2/') and Lists('!nextmap'));
  Ask(1, '/zs_end');
  Check('/zs_end: the last page', Has('Commands for "map" (') and Has('/zs_prev goes back'));
  Ask(1, '!zitro 2');
  Check('!zitro 2: the second page of every command', Has('Every command (') and Has('[Page 2/'));
  Ask(1, '!zitro all 2');
  Check('!zitro all 2: the same', Has('Every command (') and Has('[Page 2/'));
  Ask(1, '!zitro 99999999999');
  Check('a page past the end: the last', Has('Every command (') and Has('/zs_prev goes back'));
  Ask(1, '!zitro random map');
  Check('two words: the commands that have both', Lists('!randommap') and Lists('!randomlist nr*') and not Lists('!nextmap'));
  Ask(1, '!zitro kills');
  Check('a word of the sentences', Lists('!topby m* [pg]') and Lists('!session [p|rate]') and Lists('!spree [p]'));

  { ---- one command ---- }
  Ask(1, '!zitro topby');
  Check('!zitro topby: its usage, sentence, an example and what the letters mean', Lists('!topby m* [pg]') and
    Has('the best players by what you choose') and Has('Example: !topby kills') and Has('m = sort by (!topby help)') and
    Has('pg = page') and Has('* needed') and (Lines.Count <= 7) and Fits);
  Check('... the same as !topby', SameBody(1, '!zitro topby', '!zitro !topby'));
  Ask(1, '!zitro !map');
  Check('!zitro !map is the command, !zitro map the topic', Has('ZitroStats - !map ') and Has('Example: !map ctf_test') and
    Has('A part of a name is enough.'));
  Ask(1, '!zitro weap');
  Check('by another name: the command and its names', Has('ZitroStats - !wep ') and Has('Other names: !weapon, !weap') and
    Has('By place in the ranking: !wepi ak 3'));
  Ask(1, '!zitro statsi');
  Check('by the name that takes a place', Has('ZitroStats - !stats ') and Has('By place in the ranking: !statsi 3'));
  Ask(1, '!zitro topday');
  Check('a metric that may be left out: the help of the command by metrics', Has('Example: !topday kills') and
    Has('m = sort by (!topdayby help)'));
  Ask(1, '!zitro toppoints');
  Check('... which !toppoints has none of', Has('m = sort by (!topby help)') and not Has('toppointsby'));
  Ask(1, '!zitro rival');
  Check('several commands, each with its own list: the help of one as an example', Has('flag = order (e.g. !rivals help)') and
    Fits);
  Ask(1, '!zitro !rivals');
  Check('... of one command its own', Has('flag = order (!rivals help)'));
  Ask(1, '!zitro bal', True);
  Check('two commands of one name: both for an admin', Has('!bal and /bal') and Lists('!bal') and Lists('/bal [on|off]'));
  Ask(1, '!zitro /bal', True);
  Check('... the one typed with its sign', Has('ZitroStats - /bal ') and not Lists('!bal'));
  Ask(1, '!zitro bal');
  Check('... the one a player has', Has('ZitroStats - !bal ') and not Lists('/bal [on|off]'));

  { ---- what players really typed (the logs of a month) ---- }
  for k := 1 to 9 do
  begin
    case k of
      1: Ask(1, '!zitro topseasons');
      2: Ask(1, '!zitro topseazons');
      3: Ask(1, '!zitro resflags');
      4: Ask(1, '!zitro resetflags');
      5: Ask(1, '!zitro flagfix');
      6: Ask(1, '!zitro nm');
      7: Ask(1, '!zitro topplayers');
      8: Ask(1, '!zitro topall');
      9: Ask(1, '!zitro topsaeson');
    end;
    case k of
      1: Check('topseasons finds !topseason', Has('ZitroStats - !topseason '));
      2: Check('topseazons as well', Has('ZitroStats - !topseason '));
      3: Check('resflags is !resflag', Has('ZitroStats - !resflag ') and Has('!fixflag, !fixflags'));
      4: Check('resetflags finds !resflag', Lists('!resflag'));
      5: Check('flagfix finds !resflag', Lists('!resflag'));
      6: Check('nm finds !nextmap', Lists('!nextmap'));
      7: Check('topplayers is !toppoints', Has('ZitroStats - !toppoints ') and Has('the same as !top'));
      8: Check('topall as well', Has('ZitroStats - !toppoints '));
      9: Check('topsaeson: no command, close to !topseason', Has('No command here for "topsaeson".') and
        Has('Close to it: !topseason') and Has('Topics: top, stats, map, ') and Has('!zitro all') and Fits);
    end;
  end;
  Ask(1, '!zitro rules');
  Check('a word for nothing: said, with the topics and nothing far-fetched', Has('No command here for "rules".') and
    Has('Topics: ') and not Has('Close to it') and Fits);
  Ask(1, '!zitro ' + StringOfChar('w', 90));
  Check('a long word does not widen the line', Has('No command here for "www') and Fits);
  Check('a word of nobody''s command is left to the other scripts', not IsZitroCommandFrom('!topsaeson', SRC_CHAT) and
    not IsZitroCommandFrom('!restart', SRC_CHAT) and not IsZitroCommandFrom('!next', SRC_CHAT) and
    not IsZitroCommandFrom('!rules', SRC_CHAT) and not IsZitroCommandFrom('!commands', SRC_CHAT) and
    not IsZitroCommandFrom('!cmds', SRC_CHAT));

  { ---- the other names of !zitro ---- }
  Check('!help, !info, !credits, !autor and !tworca are !zitro', SameBody(1, '!zitro', '!help') and
    SameBody(1, '!zitro', '!info') and SameBody(1, '!zitro', '!credits') and SameBody(1, '!zitro', '!autor') and
    SameBody(1, '!zitro', '!tworca') and SameBody(1, '!zitro map', '!help map') and SameBody(1, '!zitro', '!zitro help'));

  { ---- the front page leaves the list opened before ---- }
  Ask(0, '/topdayby');
  Ask(0, '/zitro map');
  Ask(0, '/zitro');
  Ask(0, '/zs_next');
  Check('!zitro and a card are no list: /zs_next goes on with the last one', Has('Commands for "map" (') and Has('[Page 2/'));
end;

{ ---------------- what a server or a player does not have ---------------- }

procedure TestConditions;
begin
  SetServer(svDM);
  Ask(1, '!zitro all');
  Check('deathmatch: no teams, no flags to reset, no mode commands', not Has('!switch') and
    not Has('Teams: !zitro team'));
  Ask(1, '!zitro resflag');
  Check('... and none by its name', Has('No command here for "resflag".'));
  Ask(1, '!zitro rambo');
  Check('... !rambo only in Rambomatch', Has('No command here for "rambo".'));
  SetServer(svRM);
  Ask(1, '!zitro rambo');
  Check('Rambomatch has !rambo', Has('ZitroStats - !rambo '));
  SetServer(svPM);
  Ask(1, '!zitro spree');
  Check('Pointmatch: !spree has the flag bonus, !pm is a name of it', Has('the flag bonus of Pointmatch') and Has('!pm'));

  SetServer(svCTF);
  Ask(1, '!zitro climb');
  Check('no climb command on another server', Has('No command here for "climb".'));
  Ask(1, '!zitro backup');
  Check('no admin command for a player', Has('No command here for "backup".'));
  Ask(1, '!zitro zs_reload');
  Check('... nor by its name', Has('No command here for "zs_reload".'));
  Ask(1, '!zitro backup', True);
  Check('... for an admin', Lists('/zs_backup') and Lists('/zs_backups [plan]') and Lists('/zs_restore f*'));
  Ask(1, '!zitro all', True);
  Ask(1, '/zs_end', True);
  Check('an admin pages to the admin commands', Has('/yes cpw*'));
  Ask(1, '/zs_end');
  Check('... and no further once the right is gone', not Has('/yes cpw*') and Has('Every command ('));

  { the switches of [MapVote] }
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MapVoteCommands := MVC_ALL and not (MVC_LASTMAP or MVC_VOTEMAP);
  LeaveCriticalSection(Engine.StateLock);
  Ask(1, '!zitro vote');
  Check('a vote command switched off is not shown, /votemap has a switch of its own', not Has('!lastmap') and
    not Has('!votemap') and Has('/votemap') and Has('!nextmap'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MapVoteCommands := MVC_ALL;
  Engine.Cfg.MatrixEnabled := False;
  Engine.Cfg.LastFightEnabled := False;
  Engine.Cfg.HudEnabled := False;
  LeaveCriticalSection(Engine.StateLock);
  Ask(1, '!zitro');
  Check('without [Matrix], [LastFight] and [HUD] their commands are gone', not Has('rival') and not Has('!lastfight') and
    not Has('!hud'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MatrixEnabled := True;
  Engine.Cfg.LastFightEnabled := True;
  Engine.Cfg.HudEnabled := True;
  LeaveCriticalSection(Engine.StateLock);

  { ---- the account: Alice plays through Steam, Guest without }
  Ask(1, '!zitro account');
  Check('a Steam player has no password commands', Lists('/account') and not Has('/register') and not Has('/login'));
  Ask(3, '!zitro account');
  Check('a player without Steam: /register, /login, no /changepass before there is a password', Lists('/register pw* pw*') and
    Lists('/login [p] pw*') and not Has('/changepass') and not Has('/setemail') and Has('pw = password') and Fits);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MailEnabled := True;
  Engine.Cfg.AllowPasswordRemoval := True;
  LeaveCriticalSection(Engine.StateLock);
  Ask(3, '!zitro account');
  Check('... the e-mail commands with [Mail], /removemypass where it is allowed', Lists('/setemail mail*') and
    Lists('/forgotpass [p]') and Lists('/removemypass pw*'));
  Ask(0, '/zitro account');
  Check('the server console has no account', Lists('!reginfo') and not Has('/login') and Has('/zs_merge id* id*'));

  { ---- climb ---- }
  SetServer(svClimb);
  Ask(1, '!zitro time');
  Check('climb: !top lists the times and leads that topic', (LineOf('!top [save|coop] [map] [pg]') = 1) and
    Lists('!wr [map]') and Has('save, coop = that mode (else PURE)') and Fits);
  Ask(1, '!zitro !top');
  Check('... its example is a map', Has('Example: !top ctf_test') and Has('More like it: !zitro time'));
  Ask(1, '!zitro punkty');
  Check('climb: punkty is the ranking, not the times of !top', (LineOf('!climbtop [save|coop] [pg|p]') = 1) and
    Lists('!toppoints [pg|p|m]') and not Lists('!top [save|coop] [map] [pg]'));
  Ask(1, '!zitro topplayers');
  Check('... one of the names players tried', Lists('!toppoints [pg|p|m]') and
    Has('the best players by points; with a name: around that player'));
  Ask(1, '!zitro wep');
  Check('climb without fights: no weapon commands', Has('No command here for "wep".'));
  Ask(1, '!zitro restart');
  Check('climb: restart finds !r', Lists('!r') and Fits);
  Ask(1, '!zitro !topdayby');
  Check('climb: the example has a metric of climbing', Has('Example: !topdayby maps'));
  Ask(1, '!zitro climb');
  Check('climb: the word is the run, the names with it follow', (LineOf('!mode [pure|save]') = 1) and
    Lists('!climb [p]') and Lists('!climbtop [save|coop] [pg|p]'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbSaveKey := 'throw';
  Engine.Cfg.ClimbReplayBots := 0;
  Engine.Cfg.ClimbTele := False;
  Engine.Cfg.ClimbReviewSource := 1;
  LeaveCriticalSection(Engine.StateLock);
  Ask(1, '!zitro run');
  Check('climb: the key that saves, no replays without [Climb] ReplayBots', Has('save where you stand, or the throw weapon key') and
    not Has('!ghost') and not Has('!replay'));
  Ask(1, '!zitro showtele');
  Check('climb: no teleports without [Climb] Tele', Has('No command here for "showtele".'));
  Ask(1, '!zitro review', True);
  Check('climb: the website decides the runs, no /climb_approve', Has('/climb_pending') and not Has('/climb_approve') and Fits);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbSaveKey := 'none';
  Engine.Cfg.ClimbReviewSource := 0;
  Engine.Cfg.ClimbTopCommand := False;
  LeaveCriticalSection(Engine.StateLock);
  Ask(1, '!zitro !top');
  Check('climb with TopCommand = points: !top is the ranking', Lists('!top [pg|p|m]') and Has('Example: !top climbmaps'));
end;

var
  Root: AnsiString;
  T0: Int64;
  L: TWebMapLists;
  S: TServer;
begin
  Root := IncludeTrailingPathDelimiter(ExpandFileName(GetTempDir(False))) + 'zhelp-' + IntToStr(GetProcessID) + '-' +
    IntToStr(GetTickCount64);
  ForceDirectories(Root + PathDelim + 'script');
  ForceDirectories(Root + PathDelim + 'maps');
  SetCurrentDir(Root);
  Lines := TStringList.Create;
  Shown := TStringList.Create;
  TestTable;
  TestWords;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 20000) do
    Sleep(5);
  Check('engine ready and writable', Engine.IsReady and not Engine.IsReadOnly);
  MapAfter('ctf_test', GS_CTF, 0);
  Join(1, 'Alice', 'S1001', TEAM_ALPHA);
  Join(2, 'Bob', 'S1002', TEAM_BRAVO);
  Join(3, 'Guest', '', TEAM_ALPHA);
  WaitProcessed;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.CommandsPerSecond := 100000;
    { the guest is known by now: no Steam }
    Engine.Identity.Slots[3].SteamDeadline := 1;
    Engine.Identity.Tick;
    { a map list of the website, and its messages }
    L := nil;
    SetLength(L, 1);
    L[0].Id := 12;
    L[0].Title := 'Good maps';
    L[0].Maps := ['ctf_test'];
    Engine.WebLists := L;
    Engine.WebListsState := 1;
    Engine.Cfg.MySQLEnabled := True;
    Engine.Cfg.MessageNotices := True;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  for S := Low(S) to High(S) do
    TestServer(S);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MailEnabled := True;
  Engine.Cfg.AllowPasswordRemoval := True;
  LeaveCriticalSection(Engine.StateLock);
  TestDispatcher;
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MySQLEnabled := False;
  Engine.Cfg.MailEnabled := False;
  Engine.Cfg.AllowPasswordRemoval := False;
  LeaveCriticalSection(Engine.StateLock);
  TestSearch;
  TestConditions;
  Check('/zs_reload answers as well', Answered(1, '/zs_reload'));
  Engine.Free;
  Lines.Free;
  Shown.Free;
  SetCurrentDir(GetTempDir(False));
  DeleteTree(Root);
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  if Failures > 0 then
    Halt(1);
end.
