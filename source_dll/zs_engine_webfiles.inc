{ zs_engine_webfiles.inc - the files the workers of the website put beside the library: the maps list, the chat, the
  button of a verification e-mail (part of zs_engine) }

{ the rotation worker changed mapslist.txt and left a token in rotation.request: the server loads the list again;
  once it is the one in use, ConfirmRotation puts the token into rotation.ack }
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

{ the lines of the website's chat. tools/map_rotation.py writes each as webchat-<ms>-<id>.txt beside
  the library (the name, a line feed, the text; UTF-8); the oldest five a second are said and deleted. A file
  that is not at least two lines is deleted unsaid.
  The text is up to three lines (WebChatSay), a file up to 4 KiB; <id> goes with the line to the live
  chat. And mailverify-<job>.txt (the account, a line feed, the code): the button of a verification e-mail
  (TIdentityManager.WebVerifyEmail), five a second; its answer, one word, goes to mailverify-<job>.ans, which the
  worker takes back to the website. newpass-<job>.txt and .ans in the same way: a new password from the website
  (TIdentityManager.WebNewPassword), a line each for the account, "code" or "old", the code or the hash of the password
  of now, the new hash, its salt, the rounds and the length of the password. }
procedure TZSEngine.PollWebChat;
var
  Files, L: TStringList;
  Raw, Answer: AnsiString;
  K, P, Id: LongInt;
begin
  { sorted by name: the oldest first }
  Files := ListFiles(ScriptDir, 'webchat-*.txt');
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
  Files := ListFiles(ScriptDir, 'mailverify-*.txt');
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
  Files := ListFiles(ScriptDir, 'newpass-*.txt');
  L := TStringList.Create;
  try
    for K := 0 to Min(Files.Count, 5) - 1 do
    begin
      Answer := 'unknown';
      if ReadWholeFile(ScriptDir + Files[K], Raw, 512) then
      begin
        L.Text := Raw;
        if L.Count >= 7 then
        begin
          Id := StrToIntDef(L[0], 0);
          if L[1] = 'code' then
            Answer := Identity.WebNewPassword(Id, L[2], '', L[3], L[4], StrToIntDef(L[5], 0), StrToIntDef(L[6], 0))
          else if L[1] = 'old' then
            Answer := Identity.WebNewPassword(Id, '', L[2], L[3], L[4], StrToIntDef(L[5], 0), StrToIntDef(L[6], 0));
        end;
        WipeString(Raw);
      end;
      WriteFileAtomic(ScriptDir + ChangeFileExt(Files[K], '.ans'), Answer + #10, False);
      DeleteFile(ScriptDir + Files[K]);
    end;
  finally
    L.Free;
    Files.Free;
  end;
end;

procedure TZSEngine.ConfirmRotation;
var Raw, Request: AnsiString;
begin
  if FRotationRequest = '' then Exit;
  if not ReadWholeFile(ScriptDir + 'rotation.request',Request,32) or
     (Request <> FRotationRequest) or not MapListIsFile('mapslist.txt') then Exit;
  if not WriteFileAtomic(ScriptDir + 'rotation.ack',Request) then Exit;
  FRotationRequest := '';
  { [MapVote] ShuffleMapList - the list the website changed came from mapslist.txt in the order of the
    file: it goes in a random order again, as at the start of the server }
  if Cfg.MapVoteShuffle <> 'off' then
  begin
    if MapListShuffle(Raw) then
      WriteServer('[ZitroStats] maps list shuffled after the change of the rotation (ShuffleMapList): ' + Raw)
    else
      WriteServer('[ZitroStats] maps list not shuffled after the change of the rotation: ' + Raw);
  end;
end;
