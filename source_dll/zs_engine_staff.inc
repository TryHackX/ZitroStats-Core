{ zs_engine_staff.inc - [Rights]: commands of the admins for people who are no admins of the server, by their SteamID
  (part of zs_engine)

  Who: the people of the website's panel (zs_web_staff, "Moderators and admins": each with the commands their role may
  use; the mirror thread reads it every 30 seconds) and those [Rights] of settings.ini names. The rights come only with
  the answer of Steam in this visit: a name, a computer or a SteamID the game merely claims gives none.

  The words are commands of both scripts without ! and /. One of ours then runs as an admin's (EvCommand); those of the
  server the website has too (WEB_SERVER: /kick, /map ...) the library does itself, as the server refuses them to a
  player; AntiFake asks ZS_API_Staff_May for its own. Nothing else of an admin comes with them: no notices to the
  admins, no other command of the server. }

const
  { "*" does not mean these - they delete, change an account or confirm it: a list has to name them. The last ones are
    AntiFake's }
  STAFF_NAMED = ' yes no climb_delrun zs_restore zs_merge zs_setpass zs_unregister resetallplayersstats resetallmapsstats ' +
    'resetserverstats resetplayerstats resetmapstats removeolderthan zs_fixpoints af_forget afforget storage afstorage ';

{ "Kick, /say" as ' kick say '; '' = nothing }
function StaffWords(const S: AnsiString): AnsiString;
var
  W: TStringArray;
  C: AnsiString;
  k: LongInt;
begin
  Result := '';
  W := SplitWords(StringReplace(LowerCase(S), ',', ' ', [rfReplaceAll]));
  for k := 0 to High(W) do
  begin
    C := W[k];
    while (C <> '') and (C[1] in ['/', '!']) do
      Delete(C, 1, 1);
    if (C = '') or (Pos(' ' + C + ' ', Result) > 0) then
      Continue;
    if Result = '' then
      Result := ' ';
    Result := Result + C + ' ';
  end;
end;

{ a SteamID in any of its forms - 7656..., STEAM_0:y:z, [U:1:n], the address of a profile - as NormalizeSteam gives it }
function StaffSteam(const S: AnsiString): AnsiString;
var
  T: AnsiString;
  P: LongInt;
begin
  T := Trim(S);
  P := Pos('/profiles/', LowerCase(T));
  if P > 0 then
  begin
    T := Copy(T, P + 10, MaxInt);
    P := Pos('/', T);
    if P > 0 then
      SetLength(T, P - 1);
  end
  else if (Length(T) > 10) and (Length(T) < 21) and SameText(Copy(T, 1, 6), 'STEAM_') and (T[8] = ':') and
     (T[9] in ['0', '1']) and (T[10] = ':') and AllDigits(Copy(T, 11, MaxInt)) then
    T := IntToStr(StrToInt64Def(Copy(T, 11, MaxInt), 0) * 2 + Ord(T[9]) - Ord('0'));
  Result := NormalizeSteam(T);
end;

{ [Rights] as settings.ini has it now }
procedure TZSEngine.StaffSettings;

  procedure Take(const People, Words: AnsiString; Admin: Boolean);
  var
    W: TStringArray;
    Id: AnsiString;
    k, n: LongInt;
  begin
    W := SplitWords(StringReplace(People, ',', ' ', [rfReplaceAll]));
    for k := 0 to High(W) do
    begin
      Id := StaffSteam(W[k]);
      if Id = '' then
      begin
        WriteServer('[ZitroStats] settings.ini [Rights]: "' + Copy(W[k], 1, 40) + '" is no SteamID and is left out.');
        Continue;
      end;
      n := Length(FStaffFile);
      SetLength(FStaffFile, n + 1);
      FStaffFile[n].Steam := Id;
      FStaffFile[n].Admin := Admin;
      FStaffFile[n].Words := StaffWords(Words);
    end;
  end;

var
  S: LongInt;
begin
  FStaffFile := nil;
  Take(Cfg.StaffAdmins, Cfg.StaffAdminWords, True);
  Take(Cfg.StaffModerators, Cfg.StaffModWords, False);
  for S := 1 to MAX_PLAYERS do
    StaffSlot(S);
end;

{ the people of the website, read again }
procedure TZSEngine.StaffSet(const Rows: TStaffRows);
var
  S, k: LongInt;
begin
  StaffWeb := Copy(Rows);
  for k := 0 to High(StaffWeb) do
  begin
    StaffWeb[k].Steam := NormalizeSteam(StaffWeb[k].Steam);
    StaffWeb[k].Words := StaffWords(StaffWeb[k].Words);
  end;
  for S := 1 to MAX_PLAYERS do
    StaffSlot(S);
end;

{ what the player of the slot may use now; they are told once in a visit that it is something }
procedure TZSEngine.StaffSlot(S: LongInt);
var
  Id, Words: AnsiString;
  Admin: Boolean;

  procedure Look(const Rows: TStaffRows);
  var
    k: LongInt;
  begin
    for k := 0 to High(Rows) do
      if (Rows[k].Steam = Id) and (Rows[k].Words <> '') then
      begin
        Words := Words + Rows[k].Words;
        Admin := Admin or Rows[k].Admin;
      end;
  end;

begin
  Words := '';
  Admin := False;
  if SlotValid(S) and Live[S].Human and Extra[S].SteamSaid and Identity.IsSteamSession(S) then
  begin
    Id := Identity.Slots[S].Steam;
    if Cfg.StaffFromWebsite then
      Look(StaffWeb);
    Look(FStaffFile);
  end;
  EnterCriticalSection(FStaffLock);
  try
    FStaffSlots[S].Words := Words;
    FStaffSlots[S].Admin := Admin;
  finally
    LeaveCriticalSection(FStaffLock);
  end;
  if (Words = '') or Live[S].Admin or Extra[S].StaffTold then
    Exit;
  Extra[S].StaffTold := True;
  Say(S, Format('You are %s of this server: !zitro admin lists your commands.', [BoolToStr(Admin, 'an admin', 'a moderator')]),
    CLR_GOOD);
end;

{ the player of the slot has gone: the game thread says it before it queues the event }
procedure TZSEngine.StaffForget(S: LongInt);
begin
  if (S < 1) or (S > MAX_PLAYERS) then
    Exit;
  EnterCriticalSection(FStaffLock);
  try
    FStaffSlots[S].Words := '';
    FStaffSlots[S].Admin := False;
  finally
    LeaveCriticalSection(FStaffLock);
  end;
end;

{ '' = none, 'moderator' or 'admin' }
function TZSEngine.StaffRole(S: LongInt): AnsiString;
begin
  Result := '';
  if (S < 1) or (S > MAX_PLAYERS) then
    Exit;
  EnterCriticalSection(FStaffLock);
  try
    if FStaffSlots[S].Words <> '' then
      Result := BoolToStr(FStaffSlots[S].Admin, 'admin', 'moderator');
  finally
    LeaveCriticalSection(FStaffLock);
  end;
end;

{ the player of the slot may use this command of the admins, of either script }
function TZSEngine.StaffMay(S: LongInt; const Word: AnsiString): Boolean;
var
  C, Words: AnsiString;
begin
  Result := False;
  if (S < 1) or (S > MAX_PLAYERS) then
    Exit;
  C := LowerCase(Trim(Word));
  if (C <> '') and (C[1] in ['/', '!']) then
    Delete(C, 1, 1);
  if (C = '') or (C = '*') or (Pos(' ', C) > 0) then
    Exit;
  C := ' ' + C + ' ';
  EnterCriticalSection(FStaffLock);
  try
    Words := FStaffSlots[S].Words;
    UniqueString(Words);
  finally
    LeaveCriticalSection(FStaffLock);
  end;
  Result := (Pos(C, Words) > 0) or ((Pos(' * ', Words) > 0) and (Pos(C, STAFF_NAMED) = 0));
end;

{ ... one of the server's own, which the library does for them }
function TZSEngine.StaffServer(S: LongInt; const Word: AnsiString): Boolean;
begin
  Result := StaffMay(S, Word) and WebServerHas(BareCommand(Word));
end;

{ this command of the player runs as an admin's: one of the admins' or /bal, or a page of a list only admins have }
function TZSEngine.StaffUses(S: LongInt; const Word: AnsiString): Boolean;
var
  C: AnsiString;
begin
  C := BareCommand(Word);
  if Pos(' ' + C + ' ', ' zs_next zs_prev zs_page zs_first zs_end ') > 0 then
    C := OpenAdminList(Self, S)
  else if not IsAdminCommand(C) and (C <> 'bal') then
    Exit(False);
  Result := StaffMay(S, C);
end;
