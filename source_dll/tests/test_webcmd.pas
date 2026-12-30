program test_webcmd;

{ The commands typed in the chat of the website (zs_engine_webcmd.inc): the files of the worker answered as the game
  answers in its console; what a player may ask, what stays in the game, what an admin of the website may do. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, StrUtils, Classes, zs_types, zs_util, zs_config, zs_fileio, zs_db, zs_engine, zs_commands, zs_help,
  zs_testkit, zs_testengine;

const
  KEY_A = '0123456789abcdef0123456789abcdef';
  KEY_B = 'fedcba9876543210fedcba9876543210';

var
  Dir: AnsiString;
  Job: LongInt = 0;
  { the actions the game got while the last command ran }
  Kinds: array of TZSAction;

procedure Settle;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while (Engine.Processed < Pushed) and (MonoMs - T0 < 20000) do
    Sleep(5);
  Sleep(100);
end;

procedure Drain;
var
  A: TZSAction;
begin
  while Engine.PopAction(A) do
  begin
    SetLength(Kinds, Length(Kinds) + 1);
    Kinds[High(Kinds)] := A;
  end;
end;

procedure Join(Slot: LongInt; const Name, Steam, Hwid, IP: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := Hwid;
  Ev.S4 := IP;
  Ev.I[0] := TEAM_NONE;
  Ev.I[1] := 1;
  Push(Ev);
end;

function IdOf(Slot: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  k := Engine.Identity.ProfileIndex(Slot);
  if Engine.DB.Valid(k) then
    Result := Engine.DB.Profiles[k]^.ID;
end;

{ what the library answers to a command of the website; '' = nothing within three seconds. Page: the page of its list }
function Ask(const Text: AnsiString; Admin: Boolean = False; Viewer: LongInt = 0; const Key: AnsiString = KEY_A;
  Age: LongInt = 0; Page: LongInt = 0): AnsiString;
var
  Name: AnsiString;
  T0: Int64;
begin
  Drain;
  Kinds := nil;
  Inc(Job);
  Name := Dir + Format('webcmd-%.32x', [Job]);
  WriteFileAtomic(Name + '.txt', '1'#10 + BoolToStr(Admin, 'admin', 'player') + #10 + IntToStr(UnixNow - Age) + #10 +
    IntToStr(Viewer) + #10 + Key + #10 + 'Zenek'#10 + Text + #10 + IfThen(Page > 0, IntToStr(Page)) + #10, False);
  T0 := MonoMs;
  Result := '';
  while MonoMs - T0 < 3000 do
  begin
    if not FileExists(Name + '.txt') then
    begin
      if ReadWholeFile(Name + '.ans', Result) then
        DeleteFile(Name + '.ans');
      Break;
    end;
    Sleep(10);
  end;
  Drain;
end;

function Has(const Answer, Part: AnsiString): Boolean;
begin
  Result := Pos(Part, Answer) > 0;
end;

function Is_(const Answer, State: AnsiString): Boolean;
begin
  Result := Has(Answer, '"state":"' + State + '"');
  if not Result then
    WriteLn('        answered: ', Copy(Answer, 1, 300));
end;

function Action(Kind: LongInt; out A: TZSAction): Boolean;
var
  k: LongInt;
begin
  Result := False;
  A := Default(TZSAction);
  for k := 0 to High(Kinds) do
    if Kinds[k].Kind = Kind then
    begin
      A := Kinds[k];
      Exit(True);
    end;
end;

procedure SetLevel(Level: LongInt);
begin
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.Cfg.WebCommands := Level;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

{ audit.log holds the words; another thread writes it }
function Audited(const Words: AnsiString): Boolean;
var
  Log: AnsiString;
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    if ReadWholeFile(IncludeTrailingPathDelimiter(Engine.LogDir) + 'audit.log', Log) and Has(Log, Words) then
      Exit(True);
    Sleep(50);
  until MonoMs - T0 > 5000;
  Result := False;
end;

{ every name of every command has its kind, and no admin's or account command counts as a player's }
procedure TestKinds;
var
  W: TStringArray;
  k: LongInt;
  Wrong, Bare: AnsiString;

  procedure Each(const List: AnsiString; Admin: Boolean; Allowed: array of TWebKind);
  var
    i, j: LongInt;
    Kind: TWebKind;
    Ok: Boolean;
  begin
    W := SplitWords(List);
    for i := 0 to High(W) do
    begin
      Bare := BareCommand(W[i]);
      Kind := WebKindOf(Bare, Admin);
      Ok := False;
      for j := 0 to High(Allowed) do
        Ok := Ok or (Kind = Allowed[j]);
      if not Ok then
        Wrong := Wrong + ' ' + W[i];
    end;
  end;

begin
  Wrong := '';
  Each(PLAYER_COMMANDS, False, [wkPublic, wkGame]);
  Check('every command of a player is shown or stays in the game:' + Wrong, Wrong = '');
  Wrong := '';
  Each(ADMIN_COMMANDS, True, [wkAdmin, wkPanel]);
  Each(ADMIN_COMMANDS, False, [wkAdmin, wkPanel]);
  Check('every command of an admin is one of an admin:' + Wrong, Wrong = '');
  Wrong := '';
  Each(IDENTITY_COMMANDS, False, [wkAccount]);
  Check('the passwords and the account stay out of the chat:' + Wrong, Wrong = '');
  Wrong := '';
  Each('yes no zs_restore zs_merge zs_setpass zs_unregister resetplayerstats resetmapstats resetserverstats ' +
    'resetallplayersstats resetallmapsstats removeolderthan zs_fixpoints climb_delrun', True, [wkPanel]);
  Check('what deletes or takes the confirm password is for the panel:' + Wrong, Wrong = '');
  { a name in a list of the website that no command has }
  Wrong := '';
  for k := 0 to High(CMD_HELP) do
    if (cnAdmin in CMD_HELP[k].Needs) and (HelpWebKind(CMD_HELP[k]) = wkPublic) then
      Wrong := Wrong + ' ' + CMD_HELP[k].Use;
  Check('no row of an admin is public:' + Wrong, Wrong = '');
end;

procedure TestList;
var
  T: AnsiString;
begin
  Check('the list of the commands is there', ReadWholeFile(Dir + 'webcmd.json', T));
  Check('it says whose it is and how far it goes', Has(T, '{"v":1,"script":"zs","level":1,"version":"' + ZS_VERSION_STR + '"'));
  Check('with what the commands do', Has(T, '{"n":["rank"') and Has(T, '"u":"!rank [p]","w":"your place in the ranking'));
  Check('the ones of a player in the game are marked', Has(T, '"n":["hud"]') or Has(T, '"k":"g"'));
  Check('and none of an admin', not Has(T, 'zs_status') and not Has(T, '/kick') and not Has(T, '"k":"a"'));
  { 7.31.0: the words the website offers while a command is typed }
  Check('a request may name a page', Has(T, '"paging":true'));
  Check('every m and flag has its words', Has(T, '"u":"!topby m* [pg]"') and Has(T, '"s":"players"') and
    Has(T, '"s":"rivals"') and not Has(T, '"s":""'));
  Check('the ones most people want first', Has(T, '"players":["kills","deaths","kdr",') and
    Has(T, '"period":["points","kills",') and Has(T, '"rivals":["fights","kills",') and Has(T, '"w":["socom","deagle",') and
    Has(T, '"topic":["top","stats",'));
  Check('what no player has is not among those of one', Has(T, '"picks","pick%"') and
    not Has(Copy(T, Pos('"ownweapons":', T), Pos(']', Copy(T, Pos('"ownweapons":', T), MaxInt))), 'picks'));
  SetLevel(2);
  Sleep(5600);
  Check('the list follows the setting', ReadWholeFile(Dir + 'webcmd.json', T) and Has(T, '"level":2') and
    Has(T, '"n":["zs_status"') and Has(T, '"u":"/kick p*"') and Has(T, '"k":"x"'));
  SetLevel(1);
end;

procedure TestPlayer;
var
  A, B: AnsiString;
  k: LongInt;
begin
  A := Ask('!topo');
  Check('!topo is answered', Is_(A, 'ok') and Has(A, '"cmd":"topo"') and Has(A, 'Alice') and Has(A, 'Bob'));
  Check('each line has its colour', Has(A, '"lines":[["' + LowerCase(HexStr(CLR_HEADER, 6)) + '",'));
  Check('nothing of it went to the log of the server or to a player', Length(Kinds) = 0);

  A := Ask('!top 1');
  Check('a list says its page', Is_(A, 'ok') and Has(A, '"page":1,"pages":1'));
  { a list of several pages: the help of every command }
  A := Ask('!zitro all');
  Check('!zitro all is a list of pages', Is_(A, 'ok') and Has(A, '"page":1,') and not Has(A, '"pages":1,'));
  Check('and names what runs here, no vote and no account', not Has(A, '!randommap ') and not Has(A, '/register'));
  B := Ask('/zs_next');
  Check('/zs_next goes on in it', Is_(B, 'ok') and Has(B, '"page":2,'));
  Check('for that person only', Has(Ask('/zs_next', False, 0, KEY_B), 'Nothing to page through yet'));
  A := Ask('!zitro all', False, 0, KEY_B, 0, 3);
  Check('7.31.0: any page of a list at once', Is_(A, 'ok') and Has(A, '"page":3,') and Has(A, '[Page 3/') and
    not Has(A, '[Page 1/'));
  Check('/zs_prev goes on from there', Has(Ask('/zs_prev', False, 0, KEY_B), '"page":2,'));
  Check('back to the first', Has(Ask('!zitro all', False, 0, KEY_B, 0, 1), '"page":1,'));
  A := Ask('!zitro all', False, 0, KEY_B, 0, 999);
  Check('a page past the end is the last one', Is_(A, 'ok') and Has(A, '"pages":') and not Has(A, '"page":999') and
    not Has(A, '"page":1,'));
  Check('a page of what is no list changes nothing', Has(Ask('!status bob', False, 0, KEY_B, 0, 4), 'First Seen'));
  Check('and the console has its own', Has(Ask('/zs_prev'), '"page":1,'));

  A := Ask('!stats', False, IdOf(1));
  Check('!stats alone is the own account', Is_(A, 'ok') and Has(A, 'Alice') and Has(A, Format('"who":[%d]', [IdOf(1)])));
  A := Ask('!stats');
  Check('without one it asks for a name', Is_(A, 'ok') and Has(A, 'You have no account on this server') and
    not Has(A, 'console'));
  A := Ask('!rank bob', False, IdOf(1));
  Check('a command says whom it named', Is_(A, 'ok') and Has(A, Format('"who":[%d]', [IdOf(2)])));
  A := Ask('!status bob');
  Check('!status leaves out the kind of the account', Is_(A, 'ok') and Has(A, 'First Seen') and not Has(A, 'Account:'));
  A := Ask('!stats <b>"x"</b> \');
  Check('odd signs are text', Is_(A, 'ok') and Has(A, 'x'));

  Check('a vote stays in the game', Is_(Ask('!v'), 'game') and Is_(Ask('!nextmap'), 'game') and Is_(Ask('/hud'), 'game'));
  Check('Soldat''s /pm is no list of ours', Is_(Ask('/pm bob hello'), 'game'));
  Check('a password too', Is_(Ask('/login secret'), 'account') and Is_(Ask('!register a a'), 'account'));
  Check('a word nobody knows', Is_(Ask('/abrakadabra'), 'unknown'));
  Check('an admin''s command asked as a player', Is_(Ask('/zs_status'), 'admin') and Is_(Ask('/yes pw'), 'admin'));
  Check('an admin of the website while the game does not let them', Is_(Ask('/zs_status', True), 'admin'));
  Check('a map is not changed by a player', Ask('/map ctf_Ash') <> '');
  for k := 0 to High(Kinds) do
    Check('no action', not (Kinds[k].Kind in [ACT_MAP_CHANGE, ACT_VOTE_START, ACT_KICK]));
  Check('a command nobody waits for any more is not run', Ask('!top', False, 0, KEY_A, 60) = '');
  Check('no command: no answer', Ask('hello') = '');
  SetLevel(0);
  Check('switched off', Is_(Ask('!top'), 'off'));
  SetLevel(1);
end;

procedure TestAdmin;
var
  A, Log: AnsiString;
  X: TZSAction;
begin
  SetLevel(2);
  A := Ask('/zs_status', True);
  Check('/zs_status of an admin', Is_(A, 'ok') and Has(A, 'accounts'));
  Check('audit.log has who asked', Audited('admin command via website by Zenek: /zs_status'));
  Check('an admin sees the kind of an account', Has(Ask('!status bob', True), 'Account:'));
  Ask('/rank bob', True);
  Check('a player still gets no admin command', Is_(Ask('/zs_status'), 'admin'));
  Check('a reset goes through the panel', Is_(Ask('/resetallplayersstats', True), 'panel') and
    Is_(Ask('/yes secret', True), 'panel') and Is_(Ask('/zs_setpass 1 secret', True), 'panel'));
  A := Ask('/players', True);
  Check('and leaves no password in the log', Audited('by Zenek: /players') and
    ReadWholeFile(IncludeTrailingPathDelimiter(Engine.LogDir) + 'audit.log', Log) and not Has(Log, 'secret'));
  Check('7.31.0: what a player may ask as well is no command of an admin', not Has(Log, '/rank') and not Has(Log, '/status'));
  Check('/players has the slots', Is_(A, 'ok') and Has(A, 'Alice') and Has(A, 'Carl') and Has(A, 'Slot'));
  A := Ask('/kick bo', True);
  Check('/kick by a part of the name', Is_(A, 'ok') and Action(ACT_KICK, X) and (X.Slot = 2));
  A := Ask('/ban 3 2h spam in the chat', True);
  Check('/ban for two hours', Is_(A, 'ok') and Action(ACT_BAN, X) and (X.Slot = 3) and (X.P1 = 120) and
    (X.Text = 'spam in the chat'));
  A := Ask('/ban 1 spam', True);
  Check('/ban without a time bans nobody', Is_(A, 'ok') and Has(A, 'Usage: /ban') and not Action(ACT_BAN, X));
  A := Ask('/say hello', True);
  Check('/say to everybody, without the name of the login', Is_(A, 'ok') and Action(ACT_BROADCAST, X) and
    (X.Text = '[Admin] hello'));
  A := Ask('/pm 1 come to the forum', True);
  Check('/pm to one player', Is_(A, 'ok') and Action(ACT_CONSOLE, X) and (X.Slot = 1) and Has(X.Text, 'come to the forum'));
  A := Ask('/restart', True);
  Check('/restart', Is_(A, 'ok') and Action(ACT_RESTART, X));
  A := Ask('/map nosuchmap', True);
  Check('/map of a map that is not there changes nothing', Is_(A, 'ok') and not Action(ACT_MAP_CHANGE, X));
  A := Ask('/zs_reload', True);
  Check('a command that says nothing here is answered', Is_(A, 'ok') and Has(A, '"lines":[["'));
end;

var
  Root: AnsiString;
begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'webcmd_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  SetCurrentDir(Root);
  Dir := Root + PathDelim + 'script' + PathDelim;

  TestKinds;

  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready and writable', WaitReady and not Engine.IsReadOnly);
  CurTick := 0;
  Join(1, 'Alice', 'S3001', 'HWA', '1.1.1.1');
  Join(2, 'Bob', 'S3002', 'HWB', '2.2.2.2');
  Join(3, 'Carl', 'S3003', 'HWC', '3.3.3.3');
  Settle;
  TestList;
  TestPlayer;
  TestAdmin;

  Engine.Free;
  SetCurrentDir(ExtractFileDir(Root));
  DeleteTree(Root);
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Failures);
end.
