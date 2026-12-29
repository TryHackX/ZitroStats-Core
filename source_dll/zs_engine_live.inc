{ zs_engine_live.inc - the public chat and the players of the match for the live page of the website
  (part of zs_engine) }

{ [MySQL] WebLiveChat: a line of the public chat goes to the website as everybody on the server saw
  it. Team chat (^), commands (! and /: a password may follow) and lines of bots, spectators that
  were kicked or an empty text never do; control characters go, a line is at most 160 bytes. "pid": the account
  the player is on (none while they have not logged in), so the website can lead from the name to the profile. }
procedure TZSEngine.WebChatLine(Slot: LongInt; const Text: AnsiString);
var
  T, Line: AnsiString;
  k, Idx: LongInt;
begin
  if not Cfg.WebLiveChat or not SlotValid(Slot) or not Live[Slot].Active or not Live[Slot].Human or
     Live[Slot].PendingKick then
    Exit;
  T := Text;
  for k := 1 to Length(T) do
    if T[k] < ' ' then
      T[k] := ' ';
  T := Trim(T);
  if (T = '') or (T[1] in ['^', '!', '/']) then
    Exit;
  if Length(T) > 160 then
    T := Copy(T, 1, 160);
  Inc(FWebChatSeq);
  Line := '{"n":' + IntToStr(FWebChatSeq) + ',"t":' + IntToStr(UnixNow) + ',"name":' +
    JsonStr(CpToUtf8(Live[Slot].Name, Cfg.SourceCodepage)) + ',"text":' + JsonStr(CpToUtf8(T, Cfg.SourceCodepage));
  Idx := Identity.StatsIndex(Slot);
  if DB.Valid(Idx) then
    Line := Line + ',"pid":' + IntToStr(DB.Profiles[Idx]^.ID);
  if Live[Slot].Team = TEAM_SPEC then
    Line := Line + ',"spec":1';
  Line := Line + '}';
  WebChatKeep(Line, UnixNow);
end;

const
  { a line of the live chat stays this many seconds at most, over the maps and a restart of the server }
  WEB_CHAT_SECONDS = 7 * SecsPerDay;

{ the newest line of the live chat (a JSON object); the oldest go past [MySQL] WebLiveChatLines }
procedure TZSEngine.WebChatKeep(const Line: AnsiString; At: Int64);
var
  k, Keep: LongInt;
begin
  Keep := Max(1, Cfg.WebLiveChatLines);
  if Length(FWebChat) >= Keep then
  begin
    for k := 0 to Keep - 2 do
      FWebChat[k] := FWebChat[Length(FWebChat) - Keep + 1 + k];
    SetLength(FWebChat, Keep - 1);
  end;
  SetLength(FWebChat, Length(FWebChat) + 1);
  FWebChat[High(FWebChat)].Line := Line;
  FWebChat[High(FWebChat)].At := At;
end;

{ a line of the website's chat (lib/webchat.php: a signed-in player, the name of their profile, a
  flood guard): said to everybody as "[WWW] Name: text" in the server's code page and, with WebLiveChat,
  kept for the live chat with the badge of the website ("web":1). Name and Text come in UTF-8.
  Text holds up to three lines (line feeds: the website wraps a longer message at its words), each said
  as a line of its own after the same "[WWW] Name: "; the live chat keeps them as one message, with the start of
  the id of the website's job ("wid": the website sees its message arrive) }
procedure TZSEngine.WebChatSay(const Name, Text: AnsiString; const Wid: AnsiString = '');
const
  GAME_LINES = 3;
var
  N, T, Rest, Prefix, Joined, Line: AnsiString;
  P, Said: LongInt;
begin
  N := Trim(CpToUtf8(Copy(Name, 1, 96), 65001));
  if N = '' then
    Exit;
  Prefix := '[WWW] ' + Utf8ToCp(N, Cfg.SourceCodepage) + ': ';
  Rest := Text;
  Joined := '';
  Said := 0;
  while (Rest <> '') and (Said < GAME_LINES) do
  begin
    P := Pos(#10, Rest);
    if P = 0 then
      P := Length(Rest) + 1;
    T := Trim(CpToUtf8(Copy(Rest, 1, Min(P - 1, 600)), 65001));
    Delete(Rest, 1, P);
    if T = '' then
      Continue;
    Broadcast(Prefix + Utf8ToCp(T, Cfg.SourceCodepage), CLR_HINT);
    Inc(Said);
    if Joined <> '' then
      Joined := Joined + ' ';
    Joined := Joined + T;
  end;
  if (Said = 0) or not Cfg.WebLiveChat then
    Exit;
  Inc(FWebChatSeq);
  Line := '{"n":' + IntToStr(FWebChatSeq) + ',"t":' + IntToStr(UnixNow) + ',"name":' + JsonStr(N) +
    ',"text":' + JsonStr(Joined) + ',"web":1';
  if Wid <> '' then
    Line := Line + ',"wid":' + JsonStr(Wid);
  WebChatKeep(Line + '}', UnixNow);
end;

{ [MySQL] WebLiveChat: the chat of the last sample this server published before it was started again (Data) goes
  on, unless a line came in already. A line is taken only as WebChatLine and WebChatSay write it and not too old;
  the numbers go on after the largest one, as the website shows a line once by its number }
procedure TZSEngine.WebChatRestore(const Data: AnsiString);
const
  HEAD = ',"chat":[';
var
  P, From: LongInt;
  N, T, Id: Int64;

  function Take(const S: AnsiString): Boolean;
  begin
    Result := Copy(Data, P, Length(S)) = S;
    if Result then
      Inc(P, Length(S));
  end;

  function Number(out V: Int64): Boolean;
  var
    At: LongInt;
  begin
    At := P;
    while (P <= Length(Data)) and (Data[P] in ['0'..'9']) do
      Inc(P);
    Result := (P - At <= 15) and TryStrToInt64(Copy(Data, At, P - At), V);
  end;

  { a text in quotes as JsonStr writes it }
  function Quoted: Boolean;
  var
    k: LongInt;
  begin
    Result := False;
    if not Take('"') then
      Exit;
    while (P <= Length(Data)) and (Data[P] >= ' ') and (Data[P] <> '"') do
    begin
      if Take('\u') then
      begin
        for k := P to P + 3 do
          if (k > Length(Data)) or not (Data[k] in ['0'..'9', 'a'..'f', 'A'..'F']) then
            Exit;
        Inc(P, 4);
      end
      else if not Take('\') then
        Inc(P)
      else if (P <= Length(Data)) and (Data[P] in ['"', '\', 'b', 'f', 'n', 'r', 't']) then
        Inc(P)
      else
        Exit;
    end;
    Result := Take('"');
  end;

begin
  P := Pos(HEAD, Data);
  if (P = 0) or (FWebChatSeq > 0) or not Cfg.WebLiveChat then
    Exit;
  Inc(P, Length(HEAD));
  repeat
    From := P;
    if not (Take('{"n":') and Number(N) and Take(',"t":') and Number(T) and Take(',"name":') and Quoted and
      Take(',"text":') and Quoted) then
      Break;
    if Take(',"pid":') and not Number(Id) then
      Break;
    if not Take(',"spec":1') then
      if Take(',"web":1') and Take(',"wid":') and not Quoted then
        Break;
    if not Take('}') or (N <= FWebChatSeq) then
      Break;
    FWebChatSeq := N;
    if (T > UnixNow - WEB_CHAT_SECONDS) and (T < UnixNow + 300) then
      WebChatKeep(Copy(Data, From, P - From), T);
  until not Take(',');
end;

{ Keep the payload compatible with older TEXT columns. Under load every active player still
  has recent motion frames; spectators never receive private identifiers. }
function TZSEngine.PublicLiveJson: AnsiString;
const
  LIVE_MAX_BYTES = 60000;
var
  Detail, Chat: LongInt;
begin
  while (FWebChat <> nil) and (FWebChat[0].At <= UnixNow - WEB_CHAT_SECONDS) do
    Delete(FWebChat, 0, 1);
  Chat := Length(FWebChat);
  for Detail := 2 downto 0 do
  begin
    Result := PublicLiveJsonPart(Detail, Chat);
    while (Detail = 0) and (Length(Result) > LIVE_MAX_BYTES) and (Chat > 0) do
    begin
      Chat := Chat div 2;
      Result := PublicLiveJsonPart(Detail, Chat);
    end;
    if Length(Result) <= LIVE_MAX_BYTES then
      Exit;
  end;
end;

{ Detail 2: full; 1: no shots; 0: only the latest twelve motion and weapon frames. }
function TZSEngine.PublicLiveJsonPart(Detail, Chat: LongInt): AnsiString;
var
  S, Idx, Id: LongInt;
  Status, Next: AnsiString;
  First, Motion: Boolean;

  function TailFrames(const Encoded: AnsiString; FrameBytes: LongInt): AnsiString;
  var Raw: AnsiString;
  begin
    if (Detail > 0) or (Length(Encoded) <= 16 * FrameBytes) then Exit(Encoded);
    Raw := DecodeStringBase64(Encoded);
    Result := EncodeStringBase64(Copy(Raw, Length(Raw) - 12 * FrameBytes + 1, 12 * FrameBytes));
  end;
begin
  Motion := ClimbOn and Cfg.ClimbMySQL and Cfg.ClimbWebMotion;
  Result := '{"map":' + JsonStr(CpToUtf8(Match.MapName, Cfg.SourceCodepage));
  if Match.MapName <> '' then Result := Result + ',"mode":' + IntToStr(Match.GameStyle);
  if FPlaces > 0 then Result := Result + ',"max":' + IntToStr(FPlaces);
  if Match.EndsAt > 0 then Result := Result + ',"ends":' + IntToStr(Match.EndsAt);
  Next := MapVoteNextMap;
  if Next <> '' then Result := Result + ',"next":' + JsonStr(CpToUtf8(Next, Cfg.SourceCodepage));
  if TeamGame then
    Result := Result + Format(',"score":[%d,%d,%d,%d]', [Match.TeamScore[1], Match.TeamScore[2], Match.TeamScore[3],
      Match.TeamScore[4]]);
  if Motion then begin
    Result := Result + ',"motion":1,"objects":[';
    First := True;
    for S:=Low(FWebObjects) to High(FWebObjects) do if FWebObjects[S]<>'' then begin
      if not First then Result:=Result+',';
      First:=False; Result:=Result+FWebObjects[S];
    end;
    Result:=Result+']';
  end;
  Result := Result + ',"players":[';
  First := True;
  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active or not Live[S].Human or Live[S].PendingKick then Continue;
    if not First then Result := Result + ',';
    First := False;
    Idx := Identity.ProfileIndex(S);
    Id := 0;
    if DB.Valid(Idx) then Id := Max(0, DB.Profiles[Idx]^.ID);
    if Live[S].Team = TEAM_SPEC then Status := 'spectating'
    else if ClimbOn and FClimb[S].Running then Status := LowerCase(ClimbModeTitle(FClimb[S].Mode))
    else Status := 'playing';
    Result := Result + '{"id":' + IntToStr(Id) + ',"name":' + JsonStr(CpToUtf8(Live[S].Name, Cfg.SourceCodepage)) +
      ',"status":' + JsonStr(Status);
    if not ClimbOn then
    begin
      if TeamGame and (Live[S].Team in [TEAM_ALPHA..TEAM_SPEC]) then
        Result := Result + ',"team":' + IntToStr(Live[S].Team);
      Result := Result + ',"kills":' + IntToStr(Live[S].MatchKills) + ',"deaths":' + IntToStr(Live[S].MatchDeaths);
    end;
    if Motion and (Id > 0) and Live[S].Alive and (Live[S].Team <> TEAM_SPEC) and
       (Live[S].SampleTick > 0) and (GameTick >= Live[S].SampleTick) and (GameTick - Live[S].SampleTick <= 120) and
       (Abs(Live[S].X) <= 1000000) and (Abs(Live[S].Y) <= 1000000) then
      Result := Result + ',"x":' + IntToStr(Round(Live[S].X)) + ',"y":' + IntToStr(Round(Live[S].Y));
    if Motion and (Id > 0) and Live[S].Alive and (Live[S].Team <> TEAM_SPEC) and
       (FWebFrames[S] <> '') and (MonoMs - FWebFrameAt[S] < 1200) then
    begin
      Result := Result + ',"frames":' + JsonStr(TailFrames(FWebFrames[S],19));
      if FWebWeapons[S]<>'' then Result:=Result+',"weapons":'+JsonStr(TailFrames(FWebWeapons[S],3));
      if (Detail >= 2) and (FWebShots[S]<>'') then Result:=Result+',"shots":'+JsonStr(FWebShots[S]);
      if FWebColors[S]<>'' then Result:=Result+',"colors":'+JsonStr(FWebColors[S]);
    end;
    Result := Result + '}';
  end;
  Result := Result + ']';
  if Cfg.WebLiveChat then
  begin
    Result := Result + ',"chat":[';
    for S := Max(0, Length(FWebChat) - Chat) to High(FWebChat) do
    begin
      if S > Max(0, Length(FWebChat) - Chat) then
        Result := Result + ',';
      Result := Result + FWebChat[S].Line;
    end;
    Result := Result + ']';
  end;
  Result := Result + '}';
end;
