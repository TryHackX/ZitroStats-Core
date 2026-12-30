{ zs_engine_webcmd.inc - the commands typed in the chat of the website, [MySQL] WebCommands (part of zs_engine)

  tools/map_rotation.py writes a command as webcmd-<job>.txt beside the library, eight lines in UTF-8:
    1, "player", "admin" or "moderator" (an admin's command a moderator may use), when it was sent (Unix seconds), the
    account of the one who asks (0 = none here), the key of that person (32 hex digits: their own page of a list), their
    name, "!" or "/" and the command, the page of the list it shows (empty = as the command says)
  and takes the answer back from webcmd-<job>.ans, one JSON object:
    v, state (WEB_STATES), cmd, page, pages, who (the accounts a player's command named), cut (more lines than fit),
    lines: [[colour as six hex digits, text], ...]
  webcmd.json beside the library lists the commands this server has, for the hints of the website; without that file
  the website offers none.

  A command runs as one of the console, with Slot 0: what the console may not do, nor may the website. What makes it
  another caller is WebAsk.Running - the lines are collected instead of written to the log, "you" is the account of the
  one who asks, and the lists that go through every account count with those of the players. A player's command only
  shows something (zs_help: HelpWebKind); passwords, votes and everything of a player in the game are refused. }

const
  WEB_CMD_MS = 200;            { how often the files are looked for }
  WEB_LIST_MS = 5000;          { how often the list of the commands is compared with what the server has }
  WEB_CMD_AGE = 30;            { a command that waited longer (seconds) is thrown away: nobody waits for it any more }
  WEB_CMD_FILES = 4;           { of one look }
  WEB_CMD_TEXT = 200;          { the longest command }
  WEB_LINES = 150;             { the longest answer }
  WEB_PEOPLE = 32;             { whose last list is remembered for /zs_next }
  WEB_BAN_MOST = 525600;       { the longest ban in minutes: a year }
  WEB_BAN_MOD = 10080;         { ... of a moderator: a week }

{ a line of the answer }
procedure TZSEngine.WebLine(const Text: AnsiString; Color: LongInt);
var
  n: LongInt;
begin
  n := Length(WebAsk.Lines);
  if n >= WEB_LINES then
  begin
    WebAsk.Cut := True;
    Exit;
  end;
  SetLength(WebAsk.Lines, n + 1);
  WebAsk.Lines[n].Text := Copy(Text, 1, 240);
  WebAsk.Lines[n].Color := Color;
end;

{ the command named this account }
procedure TZSEngine.WebNamed(Idx: LongInt);
var
  k, Id: LongInt;
begin
  if not WebAsk.Running or not DB.Valid(Idx) then
    Exit;
  Id := DB.Profiles[Idx]^.ID;
  for k := 0 to High(WebAsk.Who) do
    if WebAsk.Who[k] = Id then
      Exit;
  if Length(WebAsk.Who) < 8 then
  begin
    SetLength(WebAsk.Who, Length(WebAsk.Who) + 1);
    WebAsk.Who[High(WebAsk.Who)] := Id;
  end;
end;

{ the last list of the one who asks, for /zs_next: put into WebAsk.State before the command, kept after it }
procedure TZSEngine.WebPerson(const Key: AnsiString; Keep: Boolean);
var
  k, Place: LongInt;
begin
  Place := 0;
  for k := 0 to High(FWebPeople) do
    if FWebPeople[k].Key = Key then
    begin
      Place := k;
      Break;
    end
    { else the one who asked longest ago gives the place }
    else if FWebPeople[k].Used < FWebPeople[Place].Used then
      Place := k;
  if FWebPeople = nil then
  begin
    SetLength(FWebPeople, WEB_PEOPLE);
    Place := 0;
  end;
  if FWebPeople[Place].Key <> Key then
  begin
    FWebPeople[Place] := Default(TWebPerson);
    FWebPeople[Place].Key := Key;
  end;
  FWebPeople[Place].Used := MonoMs;
  if Keep then
  begin
    FWebPeople[Place].Kind := WebAsk.State.LastQueryKind;
    FWebPeople[Place].Query := WebAsk.State.LastQuery;
    FWebPeople[Place].Page := WebAsk.State.Page;
    FWebPeople[Place].Pages := WebAsk.State.Pages;
  end
  else
  begin
    WebAsk.State.LastQueryKind := FWebPeople[Place].Kind;
    WebAsk.State.LastQuery := FWebPeople[Place].Query;
    WebAsk.State.Page := FWebPeople[Place].Page;
    WebAsk.State.Pages := FWebPeople[Place].Pages;
  end;
end;

{ minutes of "30m", "12h", "7d" or a number of minutes; 0 = none of them }
function WebBanMinutes(const S: AnsiString): LongInt;
var
  T: AnsiString;
  Times: LongInt;
begin
  Result := 0;
  T := LowerCase(Trim(S));
  if T = '' then
    Exit;
  Times := 1;
  case T[Length(T)] of
    'm': Delete(T, Length(T), 1);
    'h': begin Times := 60; Delete(T, Length(T), 1); end;
    'd': begin Times := 1440; Delete(T, Length(T), 1); end;
  end;
  if (T = '') or (Length(T) > 6) or not AllDigits(T) then
    Exit;
  Result := Min(StrToIntDef(T, 0), WEB_BAN_MOST) * Times;
  if Result > WEB_BAN_MOST then
    Result := WEB_BAN_MOST;
end;

{ one of WEB_SERVER }
function WebServerHas(const Cmd: AnsiString): Boolean;
var
  k: LongInt;
begin
  for k := 0 to High(WEB_SERVER) do
    if HelpCommand(WEB_SERVER[k].Use) = '/' + Cmd then
      Exit(True);
  Result := False;
end;

{ one of WEB_SERVER; False = none of them. By: the player who has the right by their SteamID ([Rights]), 0 = somebody on
  the website. In the game nobody reads the name of an admin of the website: it is the name of a login. audit.log has it }
function TZSEngine.WebServerCommand(const Cmd: AnsiString; const W: TStringArray; By: LongInt): Boolean;
var
  Rest, Target, Why, Others, Title, Somebody: AnsiString;
  S, Minutes: LongInt;
  A: TZSAction;
  Moderator: Boolean;

  { a moderator does nothing to an admin of the server or of [Rights] }
  function Above(S: LongInt): Boolean;
  begin
    Result := Moderator and (Live[S].Admin or (StaffRole(S) = 'admin'));
    if Result then
      Say(By, Live[S].Name + ' is an admin: a moderator cannot do that.', CLR_WARN);
  end;

begin
  Result := True;
  if By > 0 then
    Moderator := StaffRole(By) <> 'admin'
  else
    Moderator := WebAsk.Moderator;
  Title := BoolToStr(Moderator, 'Moderator', 'Admin');
  Somebody := BoolToStr(Moderator, 'A moderator', 'An admin');
  Rest := Trim(RestAfterWords(JoinWords(W), 1));
  if Cmd = 'players' then
    CmdWebPlayers(Self, By)
  else if Cmd = 'say' then
  begin
    if Rest = '' then
      Say(By, 'Usage: /say <text>', CLR_WARN)
    else
    begin
      Broadcast('[' + Title + '] ' + Rest, CLR_YOU);
      if By = 0 then
        Say(0, 'Said in the game: [' + Title + '] ' + Rest, CLR_GOOD);
    end;
  end
  else if (Cmd = 'pm') and (Length(W) > 2) then
  begin
    S := ResolvePlayerSlot(Self, W[1], Why);
    if S < 1 then
      Say(By, Why, CLR_WARN)
    else
    begin
      Rest := Trim(RestAfterWords(JoinWords(W), 2));
      Say(S, '[Message from ' + LowerCase(Somebody) + '] ' + Rest, CLR_YOU);
      Say(By, Format('Sent to %s: %s', [Live[S].Name, Rest]), CLR_GOOD);
    end;
  end
  else if Cmd = 'pm' then
    Say(By, 'Usage: /pm <player> <text> - a slot, #account or a part of the name in one word', CLR_WARN)
  else if (Cmd = 'nextmap') or ((Cmd = 'map') and (Rest <> '')) then
  begin
    Others := '';
    if Cmd = 'nextmap' then
    begin
      Target := MapVoteNextMap;
      Why := 'The maps list of the server is not known yet or is empty.';
    end
    else if not MapVoteFind(Rest, Target, Why, Others) then
      Target := '';
    if Target = '' then
      Say(By, Why, CLR_WARN)
    else
    begin
      MapVoteCancel;
      Broadcast(Somebody + ' changes the map to ' + Target + '.', CLR_HINT);
      MvAction(ACT_MAP_CHANGE, Ord(Cmd = 'nextmap'), Target);
      if By = 0 then
        Say(0, 'The map changes to ' + Target + '.', CLR_GOOD);
      if Others <> '' then
        Say(By, Others, CLR_HINT);
    end;
  end
  else if Cmd = 'restart' then
  begin
    Broadcast(Somebody + ' starts this map again.', CLR_HINT);
    MvAction(ACT_RESTART, 0, '');
    if By = 0 then
      Say(0, 'The map starts again.', CLR_GOOD);
  end
  else if Cmd = 'kick' then
  begin
    if Rest = '' then
      Say(By, 'Usage: /kick <player> - a slot, #account or a part of the name; /players lists them', CLR_WARN)
    else
    begin
      S := ResolvePlayerSlot(Self, Rest, Why);
      if S < 1 then
        Say(By, Why, CLR_WARN)
      else if not Above(S) then
      begin
        KickPlayer(S, Somebody + ' removed you from the server.');
        Say(By, Live[S].Name + ' was removed from the server.', CLR_GOOD);
      end;
    end;
  end
  else if Cmd = 'ban' then
  begin
    Minutes := 0;
    if Length(W) > 2 then
      Minutes := WebBanMinutes(W[2]);
    if Minutes < 1 then
      Say(By, 'Usage: /ban <player> <time: 30m, 12h or 7d> [reason] - a slot, #account or a part of the name in one word',
        CLR_WARN)
    else if Moderator and (Minutes > WEB_BAN_MOD) then
      Say(By, 'A moderator can ban for at most 7 days; an admin can ban for longer.', CLR_WARN)
    else
    begin
      S := ResolvePlayerSlot(Self, W[1], Why);
      if S < 1 then
        Say(By, Why, CLR_WARN)
      else if not Above(S) then
      begin
        Rest := Trim(RestAfterWords(JoinWords(W), 3));
        if Rest = '' then
          Rest := LowerCase(Somebody) + '''s decision';
        A := NewAction(ACT_BAN, S, 0, Rest);
        A.P1 := Minutes;
        if EmitAction(A) then
          Live[S].PendingKick := True;
        Say(By, Format('%s is banned for %s: %s', [Live[S].Name, FormatDurationShort(Minutes * 60), Rest]), CLR_GOOD);
      end;
    end;
  end
  else
    Result := False;
end;

{ runs one command (the eight lines of a file); '' = no answer: nobody waits for it, or it is no command at all }
function TZSEngine.WebRun(const Raw: AnsiString): AnsiString;
const
  { v, state, cmd, page, pages, who, cut, lines }
  ANSWER = '{"v":1,"state":%s,"cmd":%s,"page":%d,"pages":%d,"who":[%s],"cut":%s,"lines":[';
var
  L: TStringList;
  W: TStringArray;
  Text, Cmd, State, Who, Line, Hex: AnsiString;
  Admin, Known: Boolean;
  Src, k, Page, Pages, Wanted: LongInt;
  Kind: TWebKind;
begin
  Result := '';
  L := TStringList.Create;
  try
    L.Text := Raw;
    if (L.Count < 7) or (L[0] <> '1') or (Abs(UnixNow - StrToInt64Def(L[2], 0)) > WEB_CMD_AGE) then
      Exit;
    Text := '';
    for k := 1 to Length(L[6]) do
      if L[6][k] >= ' ' then
        Text := Text + L[6][k];
    Text := Copy(Trim(Utf8ToCp(Text, Cfg.SourceCodepage)), 1, WEB_CMD_TEXT);
    if (Length(Text) < 2) or not (Text[1] in ['!', '/']) then
      Exit;
    Admin := (L[1] = 'admin') or (L[1] = 'moderator');
    Wanted := 0;
    if L.Count > 7 then
      Wanted := StrToIntDef(L[7], 0);
    W := SplitWords(Text);
    W[0] := NormalizeCommand(W[0]);
    Cmd := BareCommand(W[0]);
    if Text[1] = '!' then
      Src := SRC_CHAT
    else
      Src := SRC_COMMAND;

    WebAsk := Default(TWebAsk);
    WebAsk.Thread := GetCurrentThreadId;
    WebAsk.Admin := Admin;
    WebAsk.Moderator := L[1] = 'moderator';
    WebAsk.Name := Copy(Trim(Utf8ToCp(L[5], Cfg.SourceCodepage)), 1, 40);
    WebAsk.Viewer := DB.IndexOfId(StrToIntDef(L[3], 0));
    WebPerson(Copy(L[4], 1, 64) + BoolToStr(Admin, 'a', 'p'), False);

    State := 'ok';
    Known := True;
    Kind := WebKindOf(Cmd, Admin);
    if Cfg.WebCommands < 1 then
      State := 'off'
    else if Admin and (Cfg.WebCommands < 2) then
      State := 'admin'
    else if not Admin and (Src = SRC_COMMAND) and ((Cmd = 'pm') or (Cmd = 'info')) then
      { Soldat's own commands of a player in the game }
      State := 'game'
    else
    begin
      { as in the game: what a player may ask as well is no command of an admin }
      if Admin and (WebServerHas(Cmd) or (Kind in [wkAdmin, wkPanel])) then
      begin
        Line := '/' + Cmd;
        for k := 1 to High(W) do
          if k >= AuditHiddenFrom(Cmd) then
          begin
            Line := Line + ' ***';
            Break;
          end
          else
            Line := Line + ' ' + W[k];
        Audit(Format('admin command via website by %s: %s', [WebAsk.Name, Line]));
      end;
      WebAsk.Running := True;
      try
        try
          if Admin and WebServerCommand(Cmd, W) then
          else if Kind = wkAccount then
            State := 'account'
          else if Kind = wkPanel then
            State := BoolToStr(Admin, 'panel', 'admin')
          else if Kind = wkGame then
            State := 'game'
          else if (Kind = wkAdmin) and not Admin then
            State := 'admin'
          else if Kind = wkNone then
            State := 'unknown'
          else if Admin and AdminCommand(0, W, SRC_COMMAND) then
          else
            Known := ExecuteCommand(Self, 0, W, Src, Admin);
          { the page the website asked for instead of the one the list opened with }
          if Known and WebAsk.Listed and (Wanted > 0) and (Wanted <> WebAsk.State.Page) and (WebAsk.State.Pages > 1) then
          begin
            WebAsk.Lines := nil;
            WebAsk.Cut := False;
            ExecuteCommand(Self, 0, SplitWords('/zs_page ' + IntToStr(Wanted)), SRC_COMMAND, Admin);
          end;
        except
          on Ex: Exception do
          begin
            ReportError('website command ' + Cmd, Ex);
            WebLine('The command failed; the log of the server says why.', CLR_BAD);
          end;
        end;
      finally
        WebAsk.Running := False;
      end;
      if not Known then
        State := 'unknown'
      else if (State = 'ok') and (WebAsk.Lines = nil) then
        WebLine('Done.', CLR_GOOD);
    end;
    WebPerson(Copy(L[4], 1, 64) + BoolToStr(Admin, 'a', 'p'), True);

    { a page only of the list this command showed }
    Page := 0;
    Pages := 0;
    if WebAsk.Listed then
    begin
      Page := WebAsk.State.Page;
      Pages := WebAsk.State.Pages;
    end;
    Who := '';
    for k := 0 to High(WebAsk.Who) do
    begin
      if k > 0 then
        Who := Who + ',';
      Who := Who + IntToStr(WebAsk.Who[k]);
    end;
    Result := Format(ANSWER, [JsonStr(State), JsonStr(CpToUtf8(Cmd, Cfg.SourceCodepage)), Page, Pages, Who,
      BoolToStr(WebAsk.Cut, 'true', 'false')]);
    for k := 0 to High(WebAsk.Lines) do
    begin
      if k > 0 then
        Result := Result + ',';
      Hex := LowerCase(HexStr(WebAsk.Lines[k].Color and $FFFFFF, 6));
      Result := Result + '["' + Hex + '",' + JsonStr(CpToUtf8(WebAsk.Lines[k].Text, Cfg.SourceCodepage)) + ']';
    end;
    Result := Result + ']}';
  finally
    WebAsk := Default(TWebAsk);
    L.Free;
    for k := 0 to High(W) do
      WipeString(W[k]);
  end;
end;

{ the list again when something of it changed: the mode, a setting, the season }
procedure TZSEngine.WebListWrite;
var
  Text: AnsiString;
begin
  if Cfg.WebCommands < 1 then
  begin
    if FWebList <> '-' then
      DeleteFile(ScriptDir + 'webcmd.json');
    FWebList := '-';
    Exit;
  end;
  Text := WebCommandsJson(Self);
  if Text = FWebList then
    Exit;
  if WriteFileAtomic(ScriptDir + 'webcmd.json', Text, False) then
    FWebList := Text;
end;

{ from Timers }
procedure TZSEngine.PollWebCommands(NowMs: Int64);
var
  Files: TStringList;
  Raw, Answer: AnsiString;
  k: LongInt;
begin
  if NowMs < FWebCmdNext then
    Exit;
  FWebCmdNext := NowMs + WEB_CMD_MS;
  if NowMs >= FWebListNext then
  begin
    FWebListNext := NowMs + WEB_LIST_MS;
    WebListWrite;
  end;
  Files := ListFiles(ScriptDir, 'webcmd-*.txt');
  try
    for k := 0 to Min(Files.Count, WEB_CMD_FILES) - 1 do
    begin
      { the long lists of this second are given out: the players in the game go first, this one waits }
      if not WebListsFree(Self) then
        Break;
      Answer := '';
      if ReadWholeFile(ScriptDir + Files[k], Raw, 4096) then
        Answer := WebRun(Raw);
      WipeString(Raw);
      { the answer before the question goes, as the other files of the website (PollWebChat) }
      if Answer <> '' then
        WriteFileAtomic(ScriptDir + ChangeFileExt(Files[k], '.ans'), Answer + #10, False);
      DeleteFile(ScriptDir + Files[k]);
    end;
  finally
    Files.Free;
  end;
end;
