{ zs_mysql_inbox.inc - the messages of the website in the game, on the game thread (part of zs_mysql) }

var
  InboxAskedMs: Int64 = 0;
  InboxGenNext: LongWord = 0;
  { after an answer "the database is not reachable now": the players not read yet are asked again from then on }
  InboxHoldMs: Int64 = 0;

function InboxOn(E: TZSEngine): Boolean;
begin
  Result := E.Cfg.MessageNotices and MirrorOn(E);
end;

{ a player whose messages may be read: a person on the server whose account is known and its own (not waiting for
  Steam, not a registered account before its /login) }
function InboxPlayer(E: TZSEngine; S: LongInt): Boolean;
begin
  Result := (S >= 1) and (S <= MAX_PLAYERS) and E.Live[S].Active and E.Live[S].Human and
    not E.Identity.IsPending(S) and not E.Identity.Slots[S].Locked and E.DB.Valid(E.Identity.ProfileIndex(S));
end;

{ the account whose messages the player of the slot may see now (0 = none) }
function InboxAccount(E: TZSEngine; S: LongInt): LongInt;
begin
  if InboxPlayer(E, S) then
    Result := E.DB.Profiles[E.Identity.ProfileIndex(S)]^.ID
  else
    Result := 0;
end;

{ what was read and told for the account that was in the slot goes }
procedure InboxForget(E: TZSEngine; S: LongInt);
begin
  E.Extra[S].InboxGen := 0;
  E.Extra[S].InboxState := IB_NONE;
  E.Extra[S].InboxUnread := 0;
  E.Extra[S].InboxSenders := 0;
  E.Extra[S].InboxNewest := 0;
  E.Extra[S].InboxTold := 0;
  E.Extra[S].InboxNames := '';
  E.Extra[S].InboxReadMs := 0;
end;

procedure SayLines(E: TZSEngine; S: LongInt; const Lines: TInboxLines; Color: LongInt);
var
  k: LongInt;
begin
  for k := 0 to High(Lines) do
    E.Say(S, Lines[k], Color);
end;

{ the answer of !checkmessages from what the last answer of the thread said }
procedure InboxAnswer(E: TZSEngine; S: LongInt);
var
  Url: AnsiString;
begin
  Url := E.Cfg.WebsiteUrl;
  if E.Extra[S].InboxReadMs = 0 then
    E.Say(S, InboxDownText, CLR_HINT)
  else
    case E.Extra[S].InboxState of
      IB_NOLINK: SayLines(E, S, InboxNoLinkLines(Url), CLR_HINT);
      IB_FAIL: SayLines(E, S, InboxFailLines(Url), CLR_HINT);
      IB_READ:
        if E.Extra[S].InboxUnread > 0 then
          SayLines(E, S, InboxListLines(E.Extra[S].InboxUnread, InboxUnpackNames(E.Extra[S].InboxNames),
            E.Extra[S].InboxSenders, Url), CLR_HINT)
        else
          E.Say(S, InboxNoneText, CLR_HINT);
    else
      E.Say(S, InboxDownText, CLR_HINT);
    end;
end;

{ an answer of the thread: kept for the player it was asked for; a newer message is told (after the welcome all the
  unread ones, later the newest) unless the member wants no notices or the player asked (then the answer tells) }
procedure InboxApply(E: TZSEngine; const N: TInboxNews; NowMs: Int64);
var
  S: LongInt;
  First, Waiting: Boolean;
begin
  S := N.Slot;
  if (S < 1) or (S > MAX_PLAYERS) or (N.Gen = 0) or not E.Live[S].Active or (E.Extra[S].InboxGen <> N.Gen) or
     (E.Extra[S].InboxProfile <> N.Profile) then
    Exit;
  { the answer is for the account that is in the slot now - after a /login to another account (or a
    lock) in the same connection, the senders and the number of the other account's messages are not told }
  if InboxAccount(E, S) <> N.Profile then
  begin
    InboxForget(E, S);
    Exit;
  end;
  Waiting := E.Extra[S].InboxWaitMs > 0;
  if N.State = IB_DOWN then
  begin
    { not read yet (a join while the connection was being made again): asked again in a moment, not in 20 s }
    if E.Extra[S].InboxReadMs = 0 then
    begin
      E.Extra[S].InboxDue := True;
      InboxHoldMs := NowMs + 3000;
    end;
  end
  else
  begin
    First := E.Extra[S].InboxReadMs = 0;
    E.Extra[S].InboxState := N.State;
    E.Extra[S].InboxQuiet := N.Quiet;
    E.Extra[S].InboxUnread := N.Unread;
    E.Extra[S].InboxSenders := N.Senders;
    E.Extra[S].InboxNewest := N.Newest;
    E.Extra[S].InboxNames := InboxPackNames(N.Names);
    E.Extra[S].InboxReadMs := NowMs;
    if (N.State = IB_READ) and (N.Unread > 0) and (N.Newest > E.Extra[S].InboxTold) then
    begin
      if not N.Quiet and not Waiting and E.Cfg.MessageNotices then
      begin
        if First then
          SayLines(E, S, InboxListLines(N.Unread, N.Names, N.Senders, E.Cfg.WebsiteUrl), CLR_GOOD)
        else
          SayLines(E, S, InboxNewLines(N.Unread, N.Names[0], E.Cfg.WebsiteUrl), CLR_GOOD);
      end;
      E.Extra[S].InboxTold := N.Newest;
    end;
  end;
  if Waiting then
  begin
    E.Extra[S].InboxWaitMs := 0;
    InboxAnswer(E, S);
  end;
end;

{ every tick of the mirror: the answers of the thread, the commands that waited too long, and the asks - every
  INBOX_EVERY_MS for every player, at once for one who came (after its welcome) or asked. The players to ask are
  kept in Slots; the list for the thread is made only when it goes (this runs many times a second) }
procedure InboxTick(E: TZSEngine; NowMs: Int64);
var
  L: TInboxNewsList;
  Ask: TInboxAsks;
  Slots: array[1..MAX_PLAYERS] of LongInt;
  k, S, n, Id: LongInt;
  Due: Boolean;
begin
  if Mirror.TakeInbox(L) then
    for k := 0 to High(L) do
      InboxApply(E, L[k], NowMs);
  for S := 1 to MAX_PLAYERS do
    if (E.Extra[S].InboxWaitMs > 0) and (NowMs - E.Extra[S].InboxWaitMs >= INBOX_WAIT_MS) then
    begin
      E.Extra[S].InboxWaitMs := 0;
      { what was read for another account of the slot is not the answer }
      if (E.Extra[S].InboxGen <> 0) and (E.Extra[S].InboxProfile <> InboxAccount(E, S)) then
        InboxForget(E, S);
      if E.Live[S].Active then
        InboxAnswer(E, S);
    end;
  if not E.Cfg.MessageNotices then
    Exit;
  Due := (InboxAskedMs = 0) or (NowMs - InboxAskedMs >= INBOX_EVERY_MS);
  n := 0;
  for S := 1 to MAX_PLAYERS do
  begin
    if not InboxPlayer(E, S) then
      Continue;
    { the notices come after the welcome (a spectator gets none: then at once); a command does not wait for it }
    if not E.Extra[S].Welcomed and (E.Live[S].Team <> TEAM_SPEC) and (E.Extra[S].InboxWaitMs = 0) then
      Continue;
    Id := E.DB.Profiles[E.Identity.ProfileIndex(S)]^.ID;
    { another account in the slot (a /login): what was read and told was the other one's }
    if (E.Extra[S].InboxGen <> 0) and (E.Extra[S].InboxProfile <> Id) then
      InboxForget(E, S);
    if E.Extra[S].InboxGen = 0 then
    begin
      Inc(InboxGenNext);
      if InboxGenNext = 0 then
        InboxGenNext := 1;
      E.Extra[S].InboxGen := InboxGenNext;
      E.Extra[S].InboxProfile := Id;
      Due := True;
    end;
    if E.Extra[S].InboxDue and (NowMs >= InboxHoldMs) then
      Due := True;
    Inc(n);
    Slots[n] := S;
  end;
  if not Due or (n = 0) then
    Exit;
  SetLength(Ask, n);
  for k := 0 to n - 1 do
  begin
    S := Slots[k + 1];
    Ask[k].Slot := S;
    Ask[k].Gen := E.Extra[S].InboxGen;
    { the profile of the slot now: InboxProfile was set to it above with the number }
    Ask[k].Profile := E.Extra[S].InboxProfile;
    E.Extra[S].InboxDue := False;
  end;
  InboxAskedMs := NowMs;
  Mirror.SubmitInbox(Ask, E.ConfigReloads);
end;

procedure InboxCommand(E: TZSEngine; Slot: LongInt);
begin
  if (Slot < 1) or (Slot > MAX_PLAYERS) then
    Exit;
  if not InboxOn(E) then
    SayLines(E, Slot, InboxOffLines(E.Cfg.WebsiteUrl), CLR_HINT)
  else if E.Identity.IsPending(Slot) then
    E.Say(Slot, 'Waiting for account identification. Try again in a moment.', CLR_HINT)
  else if not InboxPlayer(E, Slot) then
    E.Say(Slot, 'Log in first: /login <password>', CLR_WARN)
  else if (Mirror = nil) or (Owner <> E) then
    E.Say(Slot, InboxDownText, CLR_HINT)
  { read now (a message may have come a moment ago); while the answer to the last one is on its way, nothing more }
  else if E.Extra[Slot].InboxWaitMs = 0 then
  begin
    E.Extra[Slot].InboxWaitMs := MonoMs;
    E.Extra[Slot].InboxDue := True;
  end;
end;
