{ zs_engine_mapvote.inc - the map vote (part of zs_engine)

  Players ask for a map with the commands (zs_cmd_mapvote.inc), with Soldat's vote menu and the
  server's /votemap (OnVoteMapStart: ZS_Ev_Vote kind 1; main.pas cancels Soldat's own vote) and vote
  with !v, F12 and /votemap <map> (the command, or OnVoteMap: kind 3). One vote runs at a time. It
  passes once [MapVote] VotePercent % of the players on the teams and the spectators (with
  CountSpectators = 0 only the spectators who started it or voted for it) voted for it, and fails
  after VoteSeconds. main.pas shows it to the clients as
  Soldat's own vote (ACT_VOTE_START: Game.StartVoteMap with a vote percent of 200, so that Soldat
  never lets it pass by itself while F12 still works), puts the percent back once that vote is over
  (ACT_VOTE_END) and changes the map (ACT_MAP_CHANGE). The maps come from the maps list main.pas
  sends (ZS_Ev_Map_List) and from the maps folder (zs_maps, read on a thread of its own). A vote
  counts VoteStarts on the map it started on, and VotesPassed there and VotedIn on the map it chose
  when it passes. }

{ "Also matching: a, b, c (+4 more)." - the other maps of the same kind of match, '' for none }
function MapOthersText(const Names: TStringArray; const S: TMapSearch): AnsiString;
var
  k, Shown, Rest: LongInt;
  Line, N: AnsiString;
begin
  Result := '';
  Line := '';
  Shown := 0;
  Rest := S.OtherCount;
  for k := 0 to High(S.Others) do
  begin
    N := Names[S.Others[k]];
    { the same map twice in the list is one map }
    if SameText(N, Names[S.Best]) then
    begin
      Dec(Rest);
      Continue;
    end;
    { the line stays short whatever the names are }
    if (Shown > 0) and (Length(Line) + Length(N) > 70) then
      Break;
    if Line <> '' then
      Line := Line + ', ';
    Line := Line + N;
    Inc(Shown);
    Dec(Rest);
  end;
  if Shown = 0 then
    Exit;
  Result := 'Also matching: ' + Line;
  if Rest > 0 then
    Result := Result + Format(' (+%d more)', [Rest]);
  Result := Result + '.';
end;

{ ---------------- helpers ---------------- }

{ "1 map", "7 maps" }
function CountOf(N: LongInt; const One, Many: AnsiString): AnsiString;
begin
  if N = 1 then
    Result := '1 ' + One
  else
    Result := IntToStr(N) + ' ' + Many;
end;

{ a player the vote counts: a human on a team, a spectator with CountSpectators = 1, and with 0 a
  spectator who started the vote or voted for it (a voter and a yes of that vote); every human
  may vote }
function TZSEngine.MvEligible(S: LongInt): Boolean;
begin
  Result := (S >= 1) and (S <= MAX_PLAYERS) and Live[S].Active and Live[S].Human and not Live[S].PendingKick and
    ((Live[S].Team <> TEAM_SPEC) or Cfg.MapVoteCountSpectators or MV.Voted[S]);
end;

procedure TZSEngine.MvCount(out Yes, Voters: LongInt);
var
  S: LongInt;
begin
  Yes := 0;
  Voters := 0;
  for S := 1 to MAX_PLAYERS do
    if MvEligible(S) then
    begin
      Inc(Voters);
      if MV.Voted[S] then
        Inc(Yes);
    end;
end;

{ VotePercent of the players who may vote, and never without a vote }
function TZSEngine.MvPasses(Yes, Voters: LongInt): Boolean;
begin
  Result := (Voters > 0) and (Yes > 0) and (Int64(Yes) * 100 >= Int64(Cfg.MapVotePercent) * Voters);
end;

function TZSEngine.MvCountText(Yes, Voters: LongInt): AnsiString;
begin
  Result := Format('%d/%d, %d%% needed', [Yes, Voters, Cfg.MapVotePercent]);
end;

{ a command of the map vote that answers on this server }
function TZSEngine.MvCmdOn(Bit: LongInt): Boolean;
begin
  Result := Cfg.MapVoteEnabled and (Cfg.MapVoteCommands and Bit <> 0);
end;

{ how a player votes; F12 works whatever the switches say }
function TZSEngine.MvVoteKeys: AnsiString;
begin
  if MvCmdOn(MVC_VOTE) then
    Result := '!v or F12'
  else
    Result := 'F12';
end;

procedure TZSEngine.MvAction(Kind, P1: LongInt; const Text: AnsiString);
var
  A: TZSAction;
begin
  A := NewAction(Kind, 0, 0, Text);
  A.P1 := P1;
  EmitAction(A);
end;

function TZSEngine.MapVoteCurrentMap: AnsiString;
begin
  Result := MV.CurMap;
  if Result = '' then
    Result := Match.MapName;
end;

function TZSEngine.MapVoteSecondsLeft: LongInt;
begin
  Result := 0;
  if MV.Active then
    Result := Max(0, (MV.StartTick + Cfg.MapVoteSeconds * TICKS_PER_SECOND - GameTick + TICKS_PER_SECOND - 1) div
      TICKS_PER_SECOND);
end;

function TZSEngine.MapVoteYesCount(out Voters: LongInt): LongInt;
begin
  MvCount(Result, Voters);
end;

{ the commands that start a vote, "!nextmap, !lastmap, !randommap or !map <part>" }
function TZSEngine.MapVoteStartHint: AnsiString;
var
  Parts: array[0..3] of AnsiString;
  n, k: LongInt;
begin
  n := 0;
  if MvCmdOn(MVC_NEXTMAP) then
  begin
    Parts[n] := '!nextmap';
    Inc(n);
  end;
  if MvCmdOn(MVC_LASTMAP) then
  begin
    Parts[n] := '!lastmap';
    Inc(n);
  end;
  if MvCmdOn(MVC_RANDOMMAP) then
  begin
    Parts[n] := '!randommap';
    Inc(n);
  end;
  if MvCmdOn(MVC_MAP) then
  begin
    Parts[n] := '!map <part>';
    Inc(n);
  end
  else if MvCmdOn(MVC_VOTEMAP) then
  begin
    Parts[n] := '!votemap <part>';
    Inc(n);
  end;
  Result := '';
  for k := 0 to n - 1 do
  begin
    if k > 0 then
    begin
      if k = n - 1 then
        Result := Result + ' or '
      else
        Result := Result + ', ';
    end;
    Result := Result + Parts[k];
  end;
end;

{ ---------------- the maps ---------------- }

function TZSEngine.MapVoteFolder: AnsiString;
begin
  if Trim(Cfg.MapVoteMapsFolder) <> '' then
    Result := ExcludeTrailingPathDelimiter(ExpandFileName(ResolvePath(Cfg.MapVoteMapsFolder)))
  else
    Result := DefaultMapsFolder(ScriptDir);
end;

procedure TZSEngine.MvScan(const Folder: AnsiString; NowMs: Int64);
begin
  if MapCat = nil then
    MapCat := TMapCatalog.Create;
  MapCat.RequestScan(Folder);
  MV.FolderAsked := Folder;
  if Cfg.MapVoteRescanMinutes > 0 then
    MV.NextScanMs := NowMs + Int64(Cfg.MapVoteRescanMinutes) * 60000
  else
    MV.NextScanMs := High(Int64);
end;

{ /zs_maps rescan: Asker hears how it went }
procedure TZSEngine.MapVoteRescan(Asker: LongInt);
begin
  MV.ScanAsker := Asker;
  MvScan(MapVoteFolder, MonoMs);
end;

{ the engine's timers: the maps folder is read at the start, every RescanMinutes and when its
  setting changes, and a finished scan is taken over }
procedure TZSEngine.MapVoteTimers(NowMs: Int64);
var
  D: TMapCatalogData;
  Folder: AnsiString;
  Added, Removed, Odd, k: LongInt;
begin
  if not FReady then
    Exit;
  if Cfg.MapVoteEnabled then
  begin
    Folder := MapVoteFolder;
    if (Folder <> MV.FolderAsked) or (NowMs >= MV.NextScanMs) then
      MvScan(Folder, NowMs);
  end;
  if (MapCat = nil) or not MapCat.TakeResult(D) then
    Exit;
  CatalogDiff(MV.Files.Maps, D.Maps, Added, Removed);
  Odd := 0;
  for k := 0 to High(D.Maps) do
    if D.Maps[k].OddExt then
      Inc(Odd);
  MV.Files := D;
  MV.FilesKnown := True;
  { the first scan goes to the console, without the path, which /zs_maps shows }
  if not MV.ScanReported then
  begin
    MV.ScanReported := True;
    if D.Error <> '' then
      WriteServer('[ZitroStats] map vote: the maps folder could not be read (/zs_maps): ' + Copy(D.Error, 1, 40))
    else if not D.Found then
      WriteServer('[ZitroStats] map vote: the maps folder was not found, only the maps list can be voted (/zs_maps)')
    else if Odd > 0 then
      WriteServer(Format('[ZitroStats] map vote: %d maps in the maps folder, %d not ending in ".pms" (/zs_maps)',
        [Length(D.Maps), Odd]))
    else
      WriteServer(Format('[ZitroStats] map vote: %d maps in the maps folder', [Length(D.Maps)]));
  end;
  if MV.ScanAsker >= 0 then
  begin
    { without the path of the folder, which /zs_maps names from the server folder }
    if D.Error <> '' then
      Say(MV.ScanAsker, '[Maps] The maps folder could not be read: ' + Copy(D.Error, 1, 56), CLR_BAD)
    else if not D.Found then
      Say(MV.ScanAsker, '[Maps] The maps folder was not found (/zs_maps names it).', CLR_BAD)
    else
      Say(MV.ScanAsker, Format('[Maps] %d maps in the folder (%d new, %d gone), read in %d ms.', [Length(D.Maps), Added,
        Removed, D.ScanMs]), CLR_GOOD);
    MV.ScanAsker := -1;
  end;
end;

{ the maps list of the server: at the start of the script, after every map change, after /addmap,
  /delmap and /loadlist, and when the check of main.pas sees another list }
procedure TZSEngine.PollRotation;
var Token, Ack: AnsiString;
    K: Integer;
begin
  if GetTickCount64 < QWord(FRotationRetry) then Exit;
  FRotationRetry := GetTickCount64 + 5000;
  if not ReadWholeFile(ScriptDir + 'rotation.request',Token,32) or (Length(Token) <> 32) then Exit;
  for K := 1 to 32 do if not (Token[K] in ['0'..'9','a'..'f']) then Exit;
  if ReadWholeFile(ScriptDir + 'rotation.ack',Ack,32) and (Ack = Token) then Exit;
  if Token = FRotationGaveUp then Exit;
  if Token <> FRotationRequest then FRotationTries := 0;
  { a list the server reads otherwise than the file says (an odd line, a byte order mark) would be
    loaded again every half a minute, taking back every /addmap and shuffle: three loads, then a word }
  Inc(FRotationTries);
  if FRotationTries > 3 then
  begin
    FRotationGaveUp := Token;
    FRotationRequest := '';
    WriteServer('[ZitroStats] map rotation: the server''s list still differs from mapslist.txt after 3 loads ' +
      '(an odd line or name in the file?) - not loaded again until the next request');
    Exit;
  end;
  FRotationRequest := Token;
  FRotationRetry := GetTickCount64 + 30000;
  MvAction(ACT_MAPLIST_LOAD, 0, 'mapslist');
end;

{ the start of the id of the website's job in the name of a chat file (webchat-<ms>-<id>.txt): up to 32 small hex
  digits, else '' }
function WebChatWid(const FileName: AnsiString): AnsiString;
var
  S: AnsiString;
  k: LongInt;
begin
  Result := '';
  S := ChangeFileExt(FileName, '');
  k := Length(S);
  while (k > 0) and (S[k] <> '-') do
    Dec(k);
  if k = 0 then
    Exit;
  S := Copy(S, k + 1, MaxInt);
  if (S = '') or (Length(S) > 32) then
    Exit;
  for k := 1 to Length(S) do
    if not (S[k] in ['0'..'9', 'a'..'f']) then
      Exit;
  Result := S;
end;

{ the files of Mask beside the library, sorted (the oldest first: their names start with the time or are the
  job's own) }
function ScriptFiles(const Dir, Mask: AnsiString): TStringList;
var
  SR: TSearchRec;
begin
  Result := TStringList.Create;
  if FindFirst(Dir + Mask, faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Attr and faDirectory) = 0 then
        Result.Add(SR.Name);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  Result.Sort;
end;

{ 7.3.0: the lines of the website's chat. tools/map_rotation.py writes each as webchat-<ms>-<id>.txt beside
  the library (the name, a line feed, the text; UTF-8); the oldest five a second are said and deleted. A file
  that is not at least two lines is deleted unsaid.
  7.8.0: the text is up to three lines (WebChatSay), a file up to 4 KiB; <id> goes with the line to the live
  chat. And mailverify-<job>.txt (the account, a line feed, the code): the button of a verification e-mail
  (TIdentityManager.WebVerifyEmail), five a second; its answer, one word, goes to mailverify-<job>.ans, which the
  worker takes back to the website. }
procedure TZSEngine.PollWebChat;
var
  Files: TStringList;
  Raw, Answer: AnsiString;
  K, P, Id: LongInt;
begin
  Files := ScriptFiles(ScriptDir, 'webchat-*.txt');
  try
    for K := 0 to Min(Files.Count, 5) - 1 do
    begin
      if ReadWholeFile(ScriptDir + Files[K], Raw, 4096) then
      begin
        P := Pos(#10, Raw);
        if P > 0 then
          WebChatSay(Copy(Raw, 1, P - 1), Copy(Raw, P + 1, MaxInt), WebChatWid(Files[K]));
      end;
      DeleteFile(ScriptDir + Files[K]);
    end;
  finally
    Files.Free;
  end;
  Files := ScriptFiles(ScriptDir, 'mailverify-*.txt');
  try
    for K := 0 to Min(Files.Count, 5) - 1 do
    begin
      Answer := 'unknown';
      if ReadWholeFile(ScriptDir + Files[K], Raw, 256) then
      begin
        P := Pos(#10, Raw);
        Id := 0;
        if P > 0 then
          Id := StrToIntDef(Trim(Copy(Raw, 1, P - 1)), 0);
        if Id > 0 then
          Answer := Identity.WebVerifyEmail(Id, Trim(Copy(Raw, P + 1, MaxInt)));
        WipeString(Raw);
      end;
      { the answer before the request goes: the worker writes a request again while it sees neither }
      WriteFileAtomic(ScriptDir + ChangeFileExt(Files[K], '.ans'), Answer + #10, False);
      DeleteFile(ScriptDir + Files[K]);
    end;
  finally
    Files.Free;
  end;
end;

procedure TZSEngine.ConfirmRotation;
var Expected: TStringArray;
    Raw, Request: AnsiString;
    K: Integer;
begin
  if FRotationRequest = '' then Exit;
  if not ReadWholeFile(ScriptDir + 'rotation.request',Request,32) or
     (Request <> FRotationRequest) or not ReadWholeFile(ResolvePath('mapslist.txt'),Raw,1048576) then Exit;
  Expected := SplitMapList(Raw);
  if Length(Expected) <> Length(MV.List) then Exit;
  for K := 0 to High(Expected) do if not SameText(Expected[K],MV.List[K]) then Exit;
  if not WriteFileAtomic(ScriptDir + 'rotation.ack',Request) then Exit;
  FRotationRequest := '';
  { 7.5.3: [MapVote] ShuffleMapList - the list the website changed came from mapslist.txt in the order of the
    file: it goes in a random order again, as at the start of the script }
  if Cfg.MapVoteShuffle then
  begin
    if MapListShuffle(Raw) then
      WriteServer('[ZitroStats] maps list shuffled after the change of the rotation (ShuffleMapList): ' + Raw)
    else
      WriteServer('[ZitroStats] maps list not shuffled after the change of the rotation: ' + Raw);
  end;
end;

procedure TZSEngine.EvMapList(var E: TZSEvent);
var
  Line: AnsiString;
begin
  MV.List := SplitMapList(E.S1);
  MV.ListOrder := ListOrderOf(MV.List);
  MV.ListCurrent := E.I[1];
  MV.ListReason := E.I[2];
  MV.ListTick := GameTick;
  MV.ListKnown := True;
  ConfirmRotation;
  if E.I[2] <> MAPLIST_START then
    Exit;
  { the script started: in the middle of a map, which no vote has to wait for; the vote of the
    script that ran before is gone with it (Soldat's vote, the vote percent it kept) }
  MV.MapStartTick := GameTick - Cfg.MapVoteBlockAfterChange * TICKS_PER_SECOND - 1;
  MV.ChangingUntil := 0;
  if MV.Active then
    MvFinish('cancelled', Format('The script was loaded again: the vote for %s is over.', [MV.Target]), CLR_WARN);
  { a vote the reload ended was no vote of the players: the next one need not wait }
  MV.GapUntil := 0;
  { a /recompile (or a reload) while people play: the admins in the game hear that it worked }
  if HumansOnline > 0 then
  begin
    if FScriptKept then
      Line := Format('ZitroStats %s: script compiled and running (library kept its data: %s, %s)',
        [ZS_VERSION_STR, CountOf(DB.LiveProfiles, 'account', 'accounts'), CountOf(DB.MapCount, 'map', 'maps')])
    else
      Line := Format('ZitroStats %s: script compiled and running, loaded %s, %s in %d ms',
        [ZS_VERSION_STR, CountOf(DB.LiveProfiles, 'account', 'accounts'), CountOf(DB.MapCount, 'map', 'maps'),
         FLoadMs]);
    NotifyAdmins(Line, CLR_GOOD);
  end;
  FScriptKept := False;
  { [MapVote] ShuffleMapList: every start of the script (the server's start, /recompile) the list goes in
    a random order; the list main.pas sends back after loading it is no start, so it stays }
  if Cfg.MapVoteShuffle then
  begin
    if MapListShuffle(Line) then
      WriteServer('[ZitroStats] maps list shuffled (ShuffleMapList): ' + Line)
    else
      WriteServer('[ZitroStats] maps list not shuffled: ' + Line);
  end;
end;

{ The maps list in a random order: the map that runs keeps its place in it, since the server goes on from
  that place (the next map is the entry after it), every other entry goes to a random place. Written to
  mapslist_random.txt in the server's folder and loaded by main.pas (Game.LoadList = /loadlist): the
  server's mapslist.txt stays as it is and is the list of the next start; /addmap and /delmap after a
  shuffle change mapslist_random.txt, the list loaded. }
function TZSEngine.MapListShuffle(out Info: AnsiString): Boolean;
const
  RANDOM_LIST = 'mapslist_random';
var
  n, i, j, k, Cur: LongInt;
  Others: TStringArray;
  OutputList: TStringList;
  Tmp, Entropy, NextName: AnsiString;
  Draw: LongWord;

begin
  Result := False;
  n := Length(MV.List);
  if not MV.ListKnown or (n < 3) then
  begin
    Info := 'the maps list has fewer than 3 maps';
    Exit;
  end;
  Cur := MV.ListCurrent;
  if (Cur < 0) or (Cur >= n) then
    Cur := -1;
  SetLength(Others, n);
  k := 0;
  for i := 0 to n - 1 do
    if i <> Cur then
    begin
      Others[k] := MV.List[i];
      Inc(k);
    end;
  SetLength(Others, k);
  Entropy := SecureRandomBytes(4 * High(Others));
  for i := High(Others) downto 1 do
  begin
    Move(Entropy[4*(i-1)+1], Draw, SizeOf(Draw));
    j := Draw mod LongWord(i + 1);
    Tmp := Others[i];
    Others[i] := Others[j];
    Others[j] := Tmp;
  end;
  OutputList := TStringList.Create;
  try
    OutputList.Capacity := n;
    OutputList.LineBreak := #13#10;
    k := 0;
    for i := 0 to n - 1 do
    begin
      if i = Cur then OutputList.Add(MV.List[i])
      else
      begin
        OutputList.Add(Others[k]);
        Inc(k);
      end;
    end;
    if not WriteFileAtomic(ResolvePath(RANDOM_LIST + '.txt'), OutputList.Text, False) then
    begin
      Info := 'cannot write ' + ResolvePath(RANDOM_LIST + '.txt');
      Exit;
    end;
    NextName := OutputList[(Cur + 1) mod n];
  finally
    OutputList.Free;
  end;
  MvAction(ACT_MAPLIST_LOAD, 0, RANDOM_LIST);
  if Cur >= 0 then
    Info := Format('%d maps in a random order, next: %s', [n, NextName])
  else
    Info := Format('%d maps in a random order', [n]);
  Result := True;
end;

function TZSEngine.MapVoteNextMap: AnsiString;
var
  n, i: LongInt;
begin
  { the way Soldat picks it (Game.NextMap): the entry after CurrentMapId, the first after the last }
  Result := '';
  n := Length(MV.List);
  if not MV.ListKnown or (n = 0) then
    Exit;
  i := MV.ListCurrent + 1;
  if (i < 0) or (i >= n) then
    i := 0;
  Result := MV.List[i];
end;

function TZSEngine.MapVoteLastMap: AnsiString;
var
  k, Best: LongInt;
  Cur: AnsiString;
begin
  Result := MV.PrevMap;
  if Result <> '' then
    Exit;
  { no map change seen since the library started: the map the statistics saw running last (loaded,
    or played before LastLoadedTime was kept) }
  Cur := MapVoteCurrentMap;
  Best := -1;
  for k := 0 to DB.MapCount - 1 do
    if (Max(DB.Maps[k].LastLoadedTime, DB.Maps[k].LastPlayedTime) > 0) and not SameText(DB.Maps[k].MapName, Cur) and
       ((Best < 0) or (Max(DB.Maps[k].LastLoadedTime, DB.Maps[k].LastPlayedTime) >
        Max(DB.Maps[Best].LastLoadedTime, DB.Maps[Best].LastPlayedTime))) then
      Best := k;
  if Best >= 0 then
    Result := DB.Maps[Best].MapName;
end;

function TZSEngine.MapVoteRandomMap(out Why: AnsiString): AnsiString;
var
  Pool: TStringArray;
  n, k, Count, M: LongInt;
  Cur, Name: AnsiString;
  FromFolder: Boolean;
begin
  Result := '';
  Why := '';
  Cur := MapVoteCurrentMap;
  { AllowAnyMap: every map of the folder (a map of the list without a file could not load);
    otherwise the maps list }
  FromFolder := Cfg.MapVoteAllowAnyMap and MV.FilesKnown and (Length(MV.Files.Maps) > 0);
  if not FromFolder and not MV.ListKnown then
  begin
    Why := 'The maps of the server are not known yet, try again in a moment.';
    Exit;
  end;
  if FromFolder then
    Count := Length(MV.Files.Maps)
  else
    Count := Length(MV.List);
  Pool := nil;
  SetLength(Pool, Count);
  n := 0;
  for k := 0 to Count - 1 do
  begin
    if FromFolder then
      Name := MV.Files.Maps[k].Name
    else
      Name := MV.List[k];
    if (Name = '') or SameText(Name, Cur) then
      Continue;
    if Cfg.MapVoteFilterByStyle and not MapFitsStyle(Name, Match.GameStyle) then
      Continue;
    { an admin marked it broken (/climb_type, the website): a pick nobody can play }
    M := DB.FindMap(Name, False);
    if (M >= 0) and (DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN) then
      Continue;
    Pool[n] := Name;
    Inc(n);
  end;
  if n = 0 then
  begin
    if Cfg.MapVoteFilterByStyle then
      Why := 'There is no other map of this game mode to pick.'
    else
      Why := 'There is no other map to pick.';
    Exit;
  end;
  Result := Pool[RandomIndex(n)];
end;

{ !random<filter> on a climb server: a map of the maps list (the folder is no pool here, also with
  AllowAnyMap: it can hold thousands of maps nobody plays), never the one played, one an admin marked
  broken or one of another style (FilterByStyle); the filter reads the climb records in memory. The
  reason names the map and why it was picked, for everyone when the vote starts. }
function TZSEngine.MapVoteRandomFiltered(Slot, Filter: LongInt; out Why, Reason: AnsiString): AnsiString;
const
  TIERS: array[1..6] of AnsiString = ('Easy', 'Medium', 'Hard', 'Insane', 'Extreme', 'Godlike');
var
  Pool, Notes: TStringArray;
  Here, Board: TIntArray;
  n, k, j, M, Me, Votes, Rating, Runs, Mode, Place, Best, Wr, Gap, BestGap, Stars: LongInt;
  Started, Timed, Keep: Boolean;
  Cur, Name, Note, Who: AnsiString;

  function RunWord(Count: LongInt): AnsiString;
  begin
    if Count = 1 then
      Result := '1 attempt'
    else
      Result := IntToStr(Count) + ' attempts';
  end;

  { the records of an account on a map in every mode: an attempt, a time that counts, the attempts }
  procedure TimesOf(Id: LongInt; const Map: AnsiString; out AnyRun, AnyTime: Boolean; out Count: LongInt);
  var
    Md, Pl: LongInt;
  begin
    AnyRun := False;
    AnyTime := False;
    Count := 0;
    for Md := CLIMB_PURE to CLIMB_COOP do
    begin
      Pl := DB.Climb.Find(Id, Md, Map);
      if Pl < 0 then
        Continue;
      Inc(Count, DB.Climb[Pl]^.Attempts);
      if DB.Climb[Pl]^.Attempts > 0 then
        AnyRun := True;
      if ClimbCounts(DB.Climb[Pl]^) then
        AnyTime := True;
    end;
  end;

  function SomebodyTimed(const Map: AnsiString): Boolean;
  var
    All: TIntArray;
    i: LongInt;
  begin
    Result := False;
    All := DB.Climb.OfMap(Map);
    for i := 0 to High(All) do
      if ClimbCounts(DB.Climb[All[i]]^) then
        Exit(True);
  end;

begin
  Result := '';
  Why := '';
  Reason := '';
  if not ClimbOn then
  begin
    Why := 'This command needs Climb.';
    Exit;
  end;
  if not MV.ListKnown then
  begin
    Why := 'The maps list is not known yet, try again in a moment.';
    Exit;
  end;
  Me := 0;
  Who := 'You';
  if SlotValid(Slot) then
  begin
    k := Identity.ProfileIndex(Slot);
    if DB.Valid(k) then
      Me := DB.Profiles[k]^.ID;
    Who := Live[Slot].Name;
  end;
  { a player without an account has no history: a pick from the whole list would lie about him }
  if (Me <= 0) and (Filter in [MVF_UNPLAYED, MVF_UNCAPPED, MVF_UNFINISHED, MVF_CHASE]) then
  begin
    Why := 'Your climb history is not known yet (no account): use !randommap.';
    Exit;
  end;
  Here := nil;
  if Filter = MVF_UNCAPPED_HERE then
    for j := 1 to MAX_PLAYERS do
      if SlotValid(j) and Live[j].Human then
      begin
        k := Identity.ProfileIndex(j);
        if DB.Valid(k) then
        begin
          SetLength(Here, Length(Here) + 1);
          Here[High(Here)] := DB.Profiles[k]^.ID;
        end;
      end;
  Cur := MapVoteCurrentMap;
  Pool := nil;
  Notes := nil;
  SetLength(Pool, Length(MV.List));
  SetLength(Notes, Length(MV.List));
  n := 0;
  for k := 0 to High(MV.List) do
  begin
    Name := MV.List[k];
    if (Name = '') or SameText(Name, Cur) then
      Continue;
    if Cfg.MapVoteFilterByStyle and not MapFitsStyle(Name, Match.GameStyle) then
      Continue;
    M := DB.FindMap(Name, False);
    if (M >= 0) and (DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN) then
      Continue;
    Keep := False;
    Note := '';
    case Filter of
      MVF_UNPLAYED:
        begin
          TimesOf(Me, Name, Started, Timed, Runs);
          Keep := not Started and not Timed;
          if (M >= 0) and (DB.Maps[M].ClimbAttempts > 0) then
            Note := Format('%s has not played %s yet (others made %s there)', [Who, Name,
              RunWord(DB.Maps[M].ClimbAttempts)])
          else
            Note := Format('%s has not played %s yet', [Who, Name]);
        end;
      MVF_UNCAPPED:
        begin
          TimesOf(Me, Name, Started, Timed, Runs);
          Keep := not Timed;
          if Runs > 0 then
            Note := Format('%s has no time on %s yet (%s)', [Who, Name, RunWord(Runs)])
          else
            Note := Format('%s has no time on %s yet', [Who, Name]);
        end;
      MVF_UNCAPPED_ALL:
        begin
          Keep := not SomebodyTimed(Name);
          if (M >= 0) and (DB.Maps[M].ClimbAttempts > 0) then
            Note := Format('nobody has finished %s yet (%s)', [Name, RunWord(DB.Maps[M].ClimbAttempts)])
          else
            Note := Format('nobody has finished %s yet', [Name]);
        end;
      MVF_UNCAPPED_HERE:
        begin
          Keep := True;
          for j := 0 to High(Here) do
          begin
            TimesOf(Here[j], Name, Started, Timed, Runs);
            if Timed then
            begin
              Keep := False;
              Break;
            end;
          end;
          Note := Format('nobody on the server has finished %s yet', [Name]);
        end;
      MVF_UNFINISHED:
        begin
          TimesOf(Me, Name, Started, Timed, Runs);
          Keep := Started and not Timed;
          Note := Format('%s started %s on %s and has no time yet', [Who, RunWord(Runs), Name]);
        end;
      MVF_EASY, MVF_HARD:
        if (M >= 0) and (DB.Maps[M].ClimbTier >= 1) and (DB.Maps[M].ClimbTier <= 6) then
        begin
          Keep := (Filter = MVF_EASY) = (DB.Maps[M].ClimbTier <= 2);
          Note := Format('%s is rated %d %s', [Name, DB.Maps[M].ClimbTier, TIERS[DB.Maps[M].ClimbTier]]);
        end;
      MVF_RATED:
        begin
          Rating := MapRating(Name, Votes);
          Keep := (Votes > 0) and (Rating >= MV_RATED_MIN);
          { a score of 1-10 is half stars: tenths of the score / 2 = tenths of a star }
          Stars := (Rating + 1) div 2;
          if Votes = 1 then
            Note := Format('%s has %d.%d stars from 1 vote on the website', [Name, Stars div 10, Stars mod 10])
          else
            Note := Format('%s has %d.%d stars from %d votes on the website', [Name, Stars div 10, Stars mod 10, Votes]);
        end;
      MVF_RANKED:
        begin
          Keep := ClimbMapScores(M);
          Note := Format('%s gives points (difficulty %d)', [Name, ClimbTierOf(M)]);
        end;
      MVF_CHASE:
        begin
          { the mode where the player is closest to the record (COOP needs a squad) }
          BestGap := MaxInt;
          for Mode := CLIMB_PURE to CLIMB_SAVE do
          begin
            Place := DB.Climb.Find(Me, Mode, Name);
            if (Place < 0) or not ClimbCounts(DB.Climb[Place]^) then
              Continue;
            Board := DB.Climb.Board(Name, Mode);
            if (Length(Board) = 0) or (Board[0] = Place) then
              Continue;
            Wr := DB.Climb[Board[0]]^.BestTicks;
            Best := DB.Climb[Place]^.BestTicks;
            if Wr <= 0 then
              Continue;
            { per mille behind the record }
            Gap := LongInt((Int64(Best - Wr) * 1000) div Wr);
            if (Gap <= MV_CHASE_PERCENT * 10) and (Gap < BestGap) then
            begin
              BestGap := Gap;
              Keep := True;
              Note := Format('%s is %d.%d%% behind the %s record of %s (%s, the record %s)', [Who, Max(0, Gap) div 10,
                Max(0, Gap) mod 10, ClimbModeTitle(Mode), Name, FormatClimbTicks(Best), FormatClimbTicks(Wr)]);
            end;
          end;
        end;
    end;
    if not Keep then
      Continue;
    Pool[n] := Name;
    Notes[n] := Note;
    Inc(n);
  end;
  if n = 0 then
  begin
    case Filter of
      MVF_UNPLAYED: Why := 'You have an attempt on every map of the list';
      MVF_UNCAPPED: Why := 'You have a time on every map of the list';
      MVF_UNCAPPED_ALL: Why := 'Every map of the list has been finished';
      MVF_UNCAPPED_HERE: Why := 'Every map of the list has been finished by a player here';
      MVF_UNFINISHED: Why := 'You have no map you tried without a time';
      MVF_EASY: Why := 'No map of the list is rated easy (difficulty 1-2) by the admins';
      MVF_HARD: Why := 'No map of the list is rated hard (difficulty 3-6) by the admins';
      MVF_RATED: Why := 'No map of the list has 4 stars from the votes on the website yet';
      MVF_CHASE: Why := Format('None of your times is within %d%% of a record', [MV_CHASE_PERCENT]);
      MVF_RANKED: Why := 'No other map of the list gives points';
    else
      Why := 'There is no map to pick';
    end;
    if Cfg.MapVoteFilterByStyle then
      Why := Why + ' (maps of this game mode)';
    Why := Why + '.';
    Exit;
  end;
  k := RandomIndex(n);
  Result := Pool[k];
  if n = 1 then
    Reason := Notes[k] + ' (the only map that fits)'
  else
    Reason := Notes[k] + Format(' (1 of %d maps that fit)', [n]);
end;

function TZSEngine.MapRating(const MapName: AnsiString; out Votes: LongInt): LongInt;
var
  i: LongInt;
  V: PtrInt;
begin
  Result := 0;
  Votes := 0;
  if (FMapRatings = nil) or not FMapRatings.Find(LowerCase(MapName), i) then
    Exit;
  V := PtrInt(FMapRatings.Objects[i]);
  Result := LongInt(V shr 16);
  Votes := LongInt(V and $FFFF);
end;

procedure TZSEngine.MapRatingsSet(const Names: TStringArray; const Sums, Counts: TIntArray);
var
  k, Mean: LongInt;
begin
  FMapRatings.Clear;
  for k := 0 to Min(High(Names), Min(High(Sums), High(Counts))) do
  begin
    if (Counts[k] <= 0) or (Names[k] = '') then
      Continue;
    { tenths of the mean score, rounded }
    Mean := LongInt((Int64(Sums[k]) * 10 + Counts[k] div 2) div Counts[k]);
    FMapRatings.AddObject(LowerCase(Names[k]), TObject(PtrInt((PtrInt(Max(0, Min(Mean, 1000))) shl 16) or
      PtrInt(Min(Counts[k], $FFFF)))));
  end;
end;

function TZSEngine.MapVoteFind(const Text: AnsiString; out Target, Why, Others: AnsiString): Boolean;
var
  T, Low: AnsiString;
  Pass, k, n: LongInt;
  S: TMapSearch;
  Outside: TStringArray;
  FromFolder: Boolean;
begin
  Result := False;
  Target := '';
  Why := '';
  Others := '';
  T := Trim(Text);
  if SameText(ExtractFileExt(T), '.pms') then
    T := Trim(Copy(T, 1, Length(T) - 4));
  if T = '' then
  begin
    Why := 'Which map? Give its name or a part of it.';
    Exit;
  end;
  if not MV.ListKnown and not MV.FilesKnown then
  begin
    Why := 'The maps of the server are not known yet, try again in a moment.';
    Exit;
  end;
  { the maps of the folder that are not in the list come second }
  Outside := nil;
  SetLength(Outside, Length(MV.Files.Maps));
  n := 0;
  for k := 0 to High(MV.Files.Maps) do
    if FindInList(MV.List, MV.ListOrder, MV.Files.Maps[k].Name) < 0 then
    begin
      Outside[n] := MV.Files.Maps[k].Name;
      Inc(n);
    end;
  SetLength(Outside, n);
  for Pass := 1 to 2 do
  begin
    { a space may stand for the "_" of a name: "!map ctf ash" }
    if Pass = 1 then
      Low := LowerCase(T)
    else if Pos(' ', T) > 0 then
      Low := LowerCase(StringReplace(T, ' ', '_', [rfReplaceAll]))
    else
      Break;
    FromFolder := False;
    S := SearchNames(MV.List, Low, MV_OTHERS_SHOWN);
    if S.Best < 0 then
    begin
      S := SearchNames(Outside, Low, MV_OTHERS_SHOWN);
      FromFolder := True;
    end;
    if S.Best < 0 then
      Continue;
    if FromFolder then
    begin
      if not Cfg.MapVoteAllowAnyMap then
      begin
        Why := Outside[S.Best] + ' is not in the maps list (only those maps can be voted).';
        Exit;
      end;
      Target := Outside[S.Best];
      Others := MapOthersText(Outside, S);
    end
    else
    begin
      Target := MV.List[S.Best];
      Others := MapOthersText(MV.List, S);
    end;
    Exit(True);
  end;
  Why := Format('No map matches "%s"', [Copy(T, 1, 30)]);
  if MvCmdOn(MVC_MAPS) and MvCmdOn(MVC_ALLMAPS) then
    Why := Why + ' - see !maps or !allmaps.'
  else if MvCmdOn(MVC_MAPS) then
    Why := Why + ' - see !maps.'
  else if MvCmdOn(MVC_ALLMAPS) then
    Why := Why + ' - see !allmaps.'
  else
    Why := Why + '.';
end;

{ ---------------- the vote ---------------- }

{ "the red flag", "the blue flag", "the flags" (bit 0 the flag of Alpha, bit 1 of Bravo) }
function FlagsName(Mask: LongInt): AnsiString;
begin
  case Mask and 3 of
    1: Result := 'the red flag';
    2: Result := 'the blue flag';
  else
    Result := 'the flags';
  end;
end;

function TZSEngine.MvStarterKey(Slot: LongInt): LongInt;
var
  Idx: LongInt;
begin
  Idx := Identity.ProfileIndex(Slot);
  if DB.Valid(Idx) then
    Result := DB.Profiles[Idx]^.ID
  else
    Result := -Slot;
end;

{ the ticks the starter Key still has to wait }
function TZSEngine.MvCooldownLeft(Key: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to High(MV.Starters) do
    if MV.Starters[k].Key = Key then
      Exit(Max(0, MV.Starters[k].UntilTick - GameTick));
end;

procedure TZSEngine.MvNoteStarter(Key: LongInt);
var
  k, n: LongInt;
begin
  { the waits that are over go }
  n := 0;
  for k := 0 to High(MV.Starters) do
    if (MV.Starters[k].UntilTick > GameTick) and (MV.Starters[k].Key <> Key) then
    begin
      MV.Starters[n] := MV.Starters[k];
      Inc(n);
    end;
  SetLength(MV.Starters, n + 1);
  MV.Starters[n].Key := Key;
  MV.Starters[n].UntilTick := GameTick + Cfg.MapVoteStarterCooldown * TICKS_PER_SECOND;
end;

procedure TZSEngine.SendMapVoteConfig;
var
  A: TZSAction;
begin
  A := NewAction(ACT_MAPVOTE, 0, 0, '');
  if Cfg.MapVoteEnabled then
    A.P1 := MV_ENABLED;
  A.P2 := Cfg.MapVoteRestorePercent;
  EmitAction(A);
end;

{ the vote is over: Outcome for /zs_mapvote and a late F12, Line for everybody }
procedure TZSEngine.MvFinish(const Outcome, Line: AnsiString; Color: LongInt);
begin
  MV.Active := False;
  MV.LastTarget := MV.Target;
  MV.LastResult := Outcome;
  MV.LastEndTick := GameTick;
  MV.GapUntil := GameTick + Cfg.MapVoteGapSeconds * TICKS_PER_SECOND;
  if MV.Shown then
    MvAction(ACT_VOTE_END, Cfg.MapVoteRestorePercent, '');
  MV.Shown := False;
  FillChar(MV.Voted, SizeOf(MV.Voted), 0);
  if Line <> '' then
    Broadcast(Line, Color);
end;

procedure TZSEngine.MvPass(const Line: AnsiString);
var
  M: LongInt;
  Next: AnsiString;
begin
  { !resflag: main.pas puts back the flags that still need it and answers with FLAG_RESET }
  if MV.Kind = MVK_FLAGS then
  begin
    M := FlagResetMask;
    if M = 0 then
    begin
      MvFinish('passed', Line + ' No flag needs it any more.', CLR_HINT);
      Exit;
    end;
    MvAction(ACT_FLAG_RESET, M, '');
    MvFinish('passed', Line, CLR_GOOD);
    Exit;
  end;
  M := Match.MapIndex;
  if (M >= 0) and (M < DB.MapCount) then
  begin
    Inc(DB.Maps[M].VotesPassed);
    DB.TouchMap(M);
  end;
  M := DB.FindMap(MV.Target, True);
  if M >= 0 then
  begin
    Inc(DB.Maps[M].VotedIn);
    DB.TouchMap(M);
  end;
  FClimbAdvanceTick := 0;
  MV.ChangeTarget := MV.Target;
  MV.ChangeOwn := False;
  MV.ChangeDue := GameTick + MV_CHANGE_WAIT_TICKS;
  { the next map of the list goes with Map.NextMap: the list goes on after it instead of coming
    back to it }
  Next := MapVoteNextMap;
  MvAction(ACT_MAP_CHANGE, Ord((Next <> '') and (Next = MV.Target)), MV.Target);
  MvFinish('passed', Line, CLR_GOOD);
end;

procedure TZSEngine.MvStart(Slot: LongInt; const Target: AnsiString; Key, Kind: LongInt);
var
  M, Yes, Voters: LongInt;
begin
  MV.Active := True;
  MV.Kind := Kind;
  MV.Target := Target;
  MV.StarterName := Live[Slot].Name;
  MV.StartTick := GameTick;
  MV.Shown := False;
  FillChar(MV.Voted, SizeOf(MV.Voted), 0);
  { who asks for a map votes for it }
  MV.Voted[Slot] := True;
  MvNoteStarter(Key);
  M := Match.MapIndex;
  if (Kind = MVK_MAP) and (M >= 0) and (M < DB.MapCount) then
  begin
    Inc(DB.Maps[M].VoteStarts);
    DB.TouchMap(M);
  end;
  MvCount(Yes, Voters);
  if MvPasses(Yes, Voters) then
  begin
    { nobody else to ask: the clients never see a vote }
    if Kind = MVK_FLAGS then
      MvPass(Format('%s asked for the flag reset: the vote passed at once (%d/%d).', [MV.StarterName, Yes, Voters]))
    else
      MvPass(Format('%s wants %s: the vote passed at once (%d/%d).', [MV.StarterName, Target, Yes, Voters]));
    Exit;
  end;
  { the flag reset is a vote of the chat: Soldat's vote dialog shows maps only }
  if Kind = MVK_FLAGS then
  begin
    Broadcast(Format('%s wants %s back in the base: %s to vote, %d s, %d%% needed (%d/%d).', [MV.StarterName,
      FlagsName(FlagResetMask), FlagVoteKeys, Cfg.MapVoteSeconds, Cfg.MapVotePercent, Yes, Voters]), CLR_GOOD);
    Exit;
  end;
  MV.Shown := True;
  MV.SoldatUntil := GameTick + MV_SOLDAT_VOTE_TICKS;
  MvAction(ACT_VOTE_START, 0, Target);
  Broadcast(Format('%s wants %s: %s to vote, %d s, %d%% needed (%d/%d).', [MV.StarterName, Target, MvVoteKeys,
    Cfg.MapVoteSeconds, Cfg.MapVotePercent, Yes, Voters]), CLR_GOOD);
end;

{ what a vote with no vote running gets: a late F12 for the vote that just ended, or how to start one }
procedure TZSEngine.MvSayNoVote(Slot: LongInt);
var
  Hint: AnsiString;
begin
  if (MV.LastTarget <> '') and (GameTick < MV.SoldatUntil) then
    Say(Slot, Format('The vote for %s is over (%s).', [MV.LastTarget, MV.LastResult]), CLR_WARN)
  else
  begin
    Hint := MapVoteStartHint;
    if Hint <> '' then
      Say(Slot, 'No map vote is running. Start one with ' + Hint + '.', CLR_WARN)
    else
      Say(Slot, 'No map vote is running.', CLR_WARN);
  end;
end;

{ F12 and the vote menu send /votemap <map>: the map of a vote of ours that ended while Soldat's vote
  still shows it on the clients gets a late vote, never a new vote }
function TZSEngine.MapVoteLate(Slot: LongInt; const Text: AnsiString): Boolean;
begin
  Result := not MV.Active and (MV.LastTarget <> '') and (GameTick < MV.SoldatUntil) and
    SameText(Trim(Text), MV.LastTarget);
  if Result then
    Say(Slot, Format('The vote for %s is over (%s).', [MV.LastTarget, MV.LastResult]), CLR_WARN);
end;

procedure TZSEngine.MapVoteYes(Slot: LongInt);
var
  Yes, Voters: LongInt;
begin
  if not SlotValid(Slot) or not Live[Slot].Human then
    Exit;
  if not MV.Active then
  begin
    MvSayNoVote(Slot);
    Exit;
  end;
  { a player the server is kicking counts for nothing }
  if Live[Slot].PendingKick then
    Exit;
  MvCount(Yes, Voters);
  if MV.Voted[Slot] then
  begin
    Say(Slot, Format('You voted for %s already (%s, %d s left).', [MV.Target, MvCountText(Yes, Voters),
      MapVoteSecondsLeft]), CLR_WARN);
    Exit;
  end;
  { a spectator who votes joins the voters of this vote with CountSpectators = 0 }
  MV.Voted[Slot] := True;
  MvCount(Yes, Voters);
  Broadcast(Format('%s voted for %s (%s).', [Live[Slot].Name, MV.Target, MvCountText(Yes, Voters)]), CLR_HINT);
  if MvPasses(Yes, Voters) then
    MvPass(MvWonLine(Yes, Voters));
end;

{ Slot asks for a vote for Target (as the maps list or the folder writes it). A vote for the map of
  the vote that runs is a yes vote. }
function TZSEngine.MapVoteRequest(Slot: LongInt; const Target: AnsiString): LongInt;
var
  Yes, Voters, Left, Key: LongInt;
  Spec: AnsiString;
begin
  Result := MVR_REFUSED;
  if not Cfg.MapVoteEnabled or not SlotValid(Slot) or not Live[Slot].Human or (Trim(Target) = '') then
    Exit;
  if MV.Active then
  begin
    if (MV.Kind = MVK_MAP) and SameText(Target, MV.Target) then
    begin
      MapVoteYes(Slot);
      Exit(MVR_VOTED);
    end;
    Say(Slot, Format('A vote for %s is running (%d s left): %s to vote for it.', [MV.Target, MapVoteSecondsLeft,
      MvKeysNow]), CLR_WARN);
    Exit;
  end;
  if (MV.ChangeTarget <> '') or (GameTick < MV.ChangingUntil) then
  begin
    Say(Slot, 'The map is changing, wait a moment.', CLR_WARN);
    Exit;
  end;
  if SameText(Target, MapVoteCurrentMap) then
  begin
    Say(Slot, Target + ' is the map being played.', CLR_WARN);
    Exit;
  end;
  if FindInList(MV.List, MV.ListOrder, Target) < 0 then
  begin
    if not MV.FilesKnown or (FindCatalog(MV.Files.Maps, Target) < 0) then
    begin
      Say(Slot, Target + ' is not a map of this server.', CLR_WARN);
      Exit;
    end;
    if not Cfg.MapVoteAllowAnyMap then
    begin
      Say(Slot, Target + ' is not in the maps list (only those maps can be voted).', CLR_WARN);
      Exit;
    end;
  end;
  { a player the server is kicking counts for nothing }
  if Live[Slot].PendingKick then
    Exit;
  Left := MV.MapStartTick + Cfg.MapVoteBlockAfterChange * TICKS_PER_SECOND - GameTick;
  if Left > 0 then
  begin
    Say(Slot, Format('No map vote in the first %d s of a map (%d s left).', [Cfg.MapVoteBlockAfterChange,
      (Left + TICKS_PER_SECOND - 1) div TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  { Game.TimeLeft is known from the first second of the map on; without a time limit it says nothing }
  if (Match.TimeLimit > 0) and (Match.TotalSeconds > 0) and (Match.TimeLeft < Cfg.MapVoteMinTimeLeft) then
  begin
    Say(Slot, Format('Only %d s of the map are left: a map vote needs %d s.', [Max(0, Match.TimeLeft),
      Cfg.MapVoteMinTimeLeft]), CLR_WARN);
    Exit;
  end;
  Left := MV.KickVoteUntil - GameTick;
  if Left > 0 then
  begin
    Say(Slot, Format('A kick vote is running: try again in %d s.', [(Left + TICKS_PER_SECOND - 1) div
      TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  { GapSeconds after a vote, whoever starts the next (MvFinish): players who take turns would keep
    a vote (and Soldat's vote dialog, which blocks a kick vote) on the screens without a pause }
  Left := MV.GapUntil - GameTick;
  if Left > 0 then
  begin
    Say(Slot, Format('A map vote ended a moment ago: the next one can start in %d s.',
      [(Left + TICKS_PER_SECOND - 1) div TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  Key := MvStarterKey(Slot);
  Left := MvCooldownLeft(Key);
  if Left > 0 then
  begin
    Say(Slot, Format('Wait %d s before you start another map vote.', [(Left + TICKS_PER_SECOND - 1) div
      TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  MvCount(Yes, Voters);
  { a spectator who starts the vote is one of its voters (CountSpectators = 0) }
  Spec := '';
  if not MvEligible(Slot) then
  begin
    Inc(Voters);
    Spec := ': the players on the teams and you';
  end;
  if Voters < Cfg.MapVoteMinPlayers then
  begin
    if Spec <> '' then
      Say(Slot, Format('A map vote needs %d players (%d now%s).', [Cfg.MapVoteMinPlayers, Voters, Spec]), CLR_WARN)
    else if Cfg.MapVoteCountSpectators then
      Say(Slot, Format('A map vote needs %d players (%d now).', [Cfg.MapVoteMinPlayers, Voters]), CLR_WARN)
    else
      Say(Slot, Format('A map vote needs %d players on the teams (%d now).', [Cfg.MapVoteMinPlayers, Voters]),
        CLR_WARN);
    Exit;
  end;
  MvStart(Slot, Target, Key, MVK_MAP);
  Result := MVR_STARTED;
end;

{ ---------------- !resflag (7.5.3) ---------------- }

function TZSEngine.MvWonLine(Yes, Voters: LongInt): AnsiString;
begin
  if MV.Kind = MVK_FLAGS then
    Result := Format('The flag reset passed (%d/%d).', [Yes, Voters])
  else
    Result := Format('%s won the vote (%d/%d).', [MV.Target, Yes, Voters]);
end;

function TZSEngine.FlagVoteKeys: AnsiString;
begin
  if MvCmdOn(MVC_VOTE) then
    Result := '!v or !resflag'
  else
    Result := '!resflag';
end;

function TZSEngine.MvKeysNow: AnsiString;
begin
  if MV.Active and (MV.Kind = MVK_FLAGS) then
    Result := FlagVoteKeys
  else
    Result := MvVoteKeys;
end;

{ the flags of the map that nobody carries: 7.5.4 also those still in their bases (Soldat's base radius is wide, and
  a blast or a fall may have moved a flag a little) }
function TZSEngine.FlagResetMask: LongInt;
var
  T, Bit: LongInt;
begin
  Result := 0;
  if not MV.FlagsKnown or not ((Match.GameStyle = GS_CTF) or (Match.GameStyle = GS_INF)) then
    Exit;
  for T := TEAM_ALPHA to TEAM_BRAVO do
  begin
    Bit := 1 shl (T - TEAM_ALPHA);
    if (MV.FlagExists and Bit <> 0) and (Match.FlagCarrier[T] = 0) then
      Result := Result or Bit;
  end;
end;

{ !resflag: a vote of the chat with the rules of the map vote (VotePercent, VoteSeconds, MinPlayers, GapSeconds,
  StarterCooldownSeconds); a yes when the flag reset runs already }
function TZSEngine.FlagVoteRequest(Slot: LongInt): LongInt;
var
  Yes, Voters, Left, Key: LongInt;
  Spec: AnsiString;
begin
  Result := MVR_REFUSED;
  if not Cfg.MapVoteEnabled or not SlotValid(Slot) or not Live[Slot].Human then
    Exit;
  if MV.Active then
  begin
    if MV.Kind = MVK_FLAGS then
    begin
      MapVoteYes(Slot);
      Exit(MVR_VOTED);
    end;
    Say(Slot, Format('A vote for %s is running (%d s left): the flag reset can start after it.', [MV.Target,
      MapVoteSecondsLeft]), CLR_WARN);
    Exit;
  end;
  if not ((Match.GameStyle = GS_CTF) or (Match.GameStyle = GS_INF)) then
  begin
    Say(Slot, 'The flag reset is for Capture the Flag and Infiltration.', CLR_WARN);
    Exit;
  end;
  if (MV.ChangeTarget <> '') or (GameTick < MV.ChangingUntil) then
  begin
    Say(Slot, 'The map is changing, wait a moment.', CLR_WARN);
    Exit;
  end;
  if not MV.FlagsKnown then
  begin
    Say(Slot, 'The flag reset needs main.pas 7.5.3 or newer on this server.', CLR_WARN);
    Exit;
  end;
  if FlagResetMask = 0 then
  begin
    if MV.FlagExists = 0 then
      Say(Slot, 'This map has no team flags.', CLR_WARN)
    else
      Say(Slot, 'Every flag is carried: nothing to reset.', CLR_WARN);
    Exit;
  end;
  { a player the server is kicking counts for nothing }
  if Live[Slot].PendingKick then
    Exit;
  Left := MV.GapUntil - GameTick;
  if Left > 0 then
  begin
    Say(Slot, Format('A vote ended a moment ago: the next one can start in %d s.',
      [(Left + TICKS_PER_SECOND - 1) div TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  Key := MvStarterKey(Slot);
  Left := MvCooldownLeft(Key);
  if Left > 0 then
  begin
    Say(Slot, Format('Wait %d s before you start another vote.', [(Left + TICKS_PER_SECOND - 1) div
      TICKS_PER_SECOND]), CLR_WARN);
    Exit;
  end;
  MvCount(Yes, Voters);
  Spec := '';
  if not MvEligible(Slot) then
  begin
    Inc(Voters);
    Spec := ': the players on the teams and you';
  end;
  if Voters < Cfg.MapVoteMinPlayers then
  begin
    Say(Slot, Format('A vote needs %d players (%d now%s).', [Cfg.MapVoteMinPlayers, Voters, Spec]), CLR_WARN);
    Exit;
  end;
  MvStart(Slot, MV_FLAGS_TARGET, Key, MVK_FLAGS);
  Result := MVR_STARTED;
end;

procedure TZSEngine.FlagResetDone(Done, Asked: LongInt);
var
  Left, NoSpawn: LongInt;
begin
  NoSpawn := (Asked shr 2) and 3;
  Left := Asked and 3 and not Done and not NoSpawn and not ((Asked shr 4) and 3) and not ((Asked shr 6) and 3);
  Done := Done and 3;
  if Done = 3 then
    Broadcast('Both flags are back in their bases.', CLR_GOOD)
  else if Done = 1 then
    Broadcast('The red flag is back in its base.', CLR_GOOD)
  else if Done = 2 then
    Broadcast('The blue flag is back in its base.', CLR_GOOD);
  if Left <> 0 then
    Broadcast(Format('The flag reset left %s as it was: taken meanwhile.', [FlagsName(Left)]),
      CLR_HINT);
  if NoSpawn <> 0 then
    NotifyAdmins(Format('[ZitroStats] !resflag: the map has no spawn point for %s.', [FlagsName(NoSpawn)]), CLR_WARN);
  if (Asked shr 4) and 3 <> 0 then
    NotifyAdmins(Format('[ZitroStats] !resflag: %s was not moved (its object slot could not be kept).',
      [FlagsName((Asked shr 4) and 3)]), CLR_WARN);
  { 7.7.0 (G-05): main.pas of 7.7.0 tells when the old flag was taken away and the new one did not come, or stands
    in another object slot }
  if (Asked shr 6) and 3 <> 0 then
    NotifyAdmins(Format('[ZitroStats] !resflag: %s was taken away, but the server did not put the new one in its ' +
      'object slot - if a flag is missing or does not count, /restart the map.', [FlagsName((Asked shr 6) and 3)]),
      CLR_BAD);
end;

function TZSEngine.MapVoteCancel: Boolean;
begin
  Result := MV.Active;
  if Result then
    MvFinish('cancelled by an admin', Format('An admin cancelled the vote for %s.', [MV.Target]), CLR_WARN);
end;

{ Soldat's vote of the clients: the vote menu and the server's /votemap asked for a map of the maps
  list (kind 1, Soldat's own vote was cancelled), F12 or /votemap <map> voted for the vote that
  shows (kind 3) }
procedure TZSEngine.MapVoteSoldat(Slot, Kind: LongInt; const Map: AnsiString);
var
  Name: AnsiString;
  Idx: LongInt;
begin
  if not SlotValid(Slot) or not Live[Slot].Human then
    Exit;
  Name := Trim(Map);
  if Kind = 3 then
  begin
    if MV.Active and (MV.Kind = MVK_MAP) and SameText(Name, MV.Target) then
      MapVoteYes(Slot)
    else if MV.Active and (MV.Kind = MVK_FLAGS) then
      Say(Slot, Format('A vote for %s is running (%d s left): %s to vote for it.', [MV.Target, MapVoteSecondsLeft,
        FlagVoteKeys]), CLR_WARN)
    else
      MvSayNoVote(Slot);
    Exit;
  end;
  Idx := FindInList(MV.List, MV.ListOrder, Name);
  if Idx >= 0 then
    Name := MV.List[Idx];
  if Name <> '' then
    MapVoteRequest(Slot, Name);
end;

{ once a second (EvTick): the time of the vote, players who left, a change that did not come }
procedure TZSEngine.MapVoteSecond;
var
  Yes, Voters: LongInt;
begin
  PollRotation;
  PollWebChat;
  if MV.Active then
  begin
    MvCount(Yes, Voters);
    if not Cfg.MapVoteEnabled then
      MvFinish('cancelled', Format('The map vote was switched off: the vote for %s is over.', [MV.Target]), CLR_WARN)
    else if Voters = 0 then
      MvFinish('ended', Format('The vote for %s ended: nobody is left to vote.', [MV.Target]), CLR_WARN)
    else if MvPasses(Yes, Voters) then
      MvPass(MvWonLine(Yes, Voters))
    else if GameTick - MV.StartTick >= Cfg.MapVoteSeconds * TICKS_PER_SECOND then
      MvFinish('failed', Format('The vote for %s failed (%s).', [MV.Target, MvCountText(Yes, Voters)]), CLR_BAD);
  end;
  if (MV.ChangeTarget <> '') and (GameTick > MV.ChangeDue) then
  begin
    Broadcast(Format('The server could not change the map to %s.', [MV.ChangeTarget]), CLR_BAD);
    NotifyAdmins(Format('[ZitroStats] map vote: the map did not change to %s.', [MV.ChangeTarget]), CLR_WARN);
    NotifyAdmins(Format('[ZitroStats] Is its file there (/zs_maps)? On Linux the server looks for exactly "%s.pms".',
      [MV.ChangeTarget]), CLR_WARN);
    MV.ChangeTarget := '';
  end;
end;

{ the server announced a map change: whatever vote runs is over, and no new one starts before the
  new map (or before the change is given up) }
procedure TZSEngine.MapVoteOnMapBefore;
begin
  FClimbAdvanceTick := 0;
  MV.ChangingUntil := GameTick + MV_CHANGING_TICKS;
  { 7.7.0: the new map is known only at MapAfter - the passed vote waits there to be compared }
  if MV.ChangeTarget <> '' then
    MV.ChangeExpect := MV.ChangeTarget;
  MV.ChangeTarget := '';
  if MV.Active then
    MvFinish('cancelled', Format('The map is changing: the vote for %s is over.', [MV.Target]), CLR_WARN);
end;

procedure TZSEngine.MapVoteOnMapAfter(const NewMap: AnsiString);
begin
  MV.ChangingUntil := 0;
  { another change came first (an admin, the end of the match): the players know what they voted
    for, the admins hear once that it was not carried out }
  if (MV.ChangeExpect <> '') and (NewMap <> '') and not SameText(MV.ChangeExpect, NewMap) then
  begin
    NotifyAdmins(Format('[ZitroStats] map vote: the server changed to %s instead of %s, the map the vote passed for.',
      [NewMap, MV.ChangeExpect]), CLR_WARN);
    WriteServer(Format('[ZitroStats] map vote: the server changed to %s instead of %s, the map the vote passed for.',
      [NewMap, MV.ChangeExpect]));
  end;
  MV.ChangeExpect := '';
  MV.ChangeTarget := '';
  { a script that starts sends the map it finds, the one already played: no change. With [Climb] WelcomeMaps the
    maps an empty server went through are not what !lastmap means: the last one somebody played on stays }
  if (MV.CurMap <> '') and not SameText(MV.CurMap, NewMap) then
  begin
    if MV.CurPlayed or (FWelcomeMaps = nil) or (MV.PrevMap = '') or SameText(MV.PrevMap, NewMap) then
      MV.PrevMap := MV.CurMap;
    MV.CurPlayed := False;
  end;
  MV.CurMap := NewMap;
  MV.MapStartTick := GameTick;
  { a new map waits BlockAfterChangeSeconds, not the gap after the vote of the map before }
  MV.GapUntil := 0;
end;
