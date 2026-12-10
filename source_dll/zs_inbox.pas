unit zs_inbox;

{ 7.6.0: the private messages of the website told in the game.

  The website writes which of its members each profile of the game is (zs_web_member_profiles: the owner of a profile
  is a keyed hash the game cannot make). The mirror thread (zs_mysql, ReadInbox) reads, for the players online, their
  members and the unread messages of those members, counted as the website counts them (website/lib/messages.php,
  messages_unread_count), with the names of the senders; the game thread (zs_mysql, InboxTick) tells a player after
  the welcome and whenever a newer message came, and !checkmessages / !newmessages answer. A member who turned the
  notices off on the website (zs_web_members.pm_game = 0) hears only what it asks for.

  Here: what the two threads hand each other and the texts, without a database or an engine (tests/test_inbox.pas).
  A text is one line of at most INBOX_LINE characters, or two when it does not fit (the address on the second). }

{$mode objfpc}{$H+}

interface

const
  { the state of a player's messages in an answer of the thread }
  IB_NONE = 0;      { not read yet }
  IB_NOLINK = 1;    { the website does not know this profile: nobody signed in with it, nobody wrote to it }
  IB_READ = 2;      { read: Unread, Newest, Last, Names, Senders }
  IB_FAIL = 3;      { the tables cannot be read (the website's community.sql of 7.6.0 not applied, a grant missing) }
  IB_DOWN = 4;      { the database is not reachable now; what was read before stays }
  { the names a line tells at most; the length of one name; the width of a line (zs_commands: LINE_W) }
  INBOX_NAMES = 3;
  INBOX_NAME_LEN = 24;
  INBOX_LINE = 100;
  { the engine asks for every player this often, and answers a command from what it knows after this long }
  INBOX_EVERY_MS = 20000;
  INBOX_WAIT_MS = 6000;

type
  TInboxNames = array[0..INBOX_NAMES - 1] of AnsiString;
  TInboxLines = array of AnsiString;

  TInboxAsk = record
    Slot: LongInt;
    Gen: LongWord;        { the number the engine gave this player in the slot: an answer for one who left is dropped }
    Profile: LongInt;     { the profile's ID on this server (zs_players.profile_id) }
  end;
  TInboxAsks = array of TInboxAsk;

  TInboxNews = record
    Slot: LongInt;
    Gen: LongWord;
    Profile: LongInt;     { the profile asked for (a /login in between makes the answer another account's) }
    State: LongInt;
    Quiet: Boolean;       { the member does not want the notices in the game (zs_web_members.pm_game = 0) }
    Unread: LongInt;
    Newest: Int64;        { the ID of the newest unread message, 0 = none }
    Names: TInboxNames;   { who sent the unread ones, newest first (the code page of the game; '' after the last) }
    Senders: LongInt;     { how many sent them }
  end;
  TInboxNewsList = array of TInboxNews;

{ a name for a line: no control characters, at most INBOX_NAME_LEN characters, '?' when nothing is left }
function InboxName(const S: AnsiString): AnsiString;
{ the names kept in one string (TSlotExtra.InboxNames): joined by #1, which InboxName never leaves in a name }
function InboxPackNames(const Names: TInboxNames): AnsiString;
function InboxUnpackNames(const S: AnsiString): TInboxNames;
{ the first Count of Names: "A", "A and B", "A, B and C", "A, B, C and 2 others" (Total: how many senders) }
function InboxNamesText(const Names: TInboxNames; Count, Total: LongInt): AnsiString;
{ one line when Head and Tail fit INBOX_LINE together, else Head and then Tail }
function InboxFit(const Head, Tail: AnsiString): TInboxLines;
{ the notice after the welcome and the answer of !checkmessages: "You have 3 new messages on the website from A
  and B." then "Read them: <url>" (as many names as the line takes, at least one) }
function InboxListLines(Unread: LongInt; const Names: TInboxNames; Senders: LongInt; const Url: AnsiString): TInboxLines;
{ the notice of a newer message: "New message on the website from A (3 unread)." then "Read it: <url>" }
function InboxNewLines(Unread: LongInt; const Last, Url: AnsiString): TInboxLines;
{ the other answers of !checkmessages }
function InboxNoneText: AnsiString;
function InboxNoLinkLines(const Url: AnsiString): TInboxLines;
function InboxFailLines(const Url: AnsiString): TInboxLines;
function InboxDownText: AnsiString;
function InboxOffLines(const Url: AnsiString): TInboxLines;
(* the line about the website at a join ([Messages] SiteWelcome, SiteWelcomeText, WebsiteUrl): {url} (any case)
   becomes the address; nothing when it is off, the text is empty, or the text has {url} and there is no address;
   a text longer than INBOX_LINE is broken at spaces *)
function SiteWelcomeLines(Enabled: Boolean; const Text, Url: AnsiString): TInboxLines;

implementation

uses
  SysUtils;

function InboxName(const S: AnsiString): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 1 to Length(S) do
    if (Ord(S[k]) >= 32) and (Ord(S[k]) <> 127) then
      Result := Result + S[k];
  Result := Trim(Result);
  if Length(Result) > INBOX_NAME_LEN then
    Result := TrimRight(Copy(Result, 1, INBOX_NAME_LEN));
  if Result = '' then
    Result := '?';
end;

function InboxPackNames(const Names: TInboxNames): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to INBOX_NAMES - 1 do
  begin
    if Names[k] = '' then
      Break;
    if k > 0 then
      Result := Result + #1;
    Result := Result + Names[k];
  end;
end;

function InboxUnpackNames(const S: AnsiString): TInboxNames;
var
  k, At: LongInt;
  Rest: AnsiString;
begin
  for k := 0 to INBOX_NAMES - 1 do
    Result[k] := '';
  Rest := S;
  k := 0;
  while (Rest <> '') and (k < INBOX_NAMES) do
  begin
    At := Pos(#1, Rest);
    if At = 0 then
      At := Length(Rest) + 1;
    Result[k] := Copy(Rest, 1, At - 1);
    Delete(Rest, 1, At);
    Inc(k);
  end;
end;

function InboxNamesText(const Names: TInboxNames; Count, Total: LongInt): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  if Count > INBOX_NAMES then
    Count := INBOX_NAMES;
  while (Count > 0) and (Names[Count - 1] = '') do
    Dec(Count);
  if Count <= 0 then
    Exit;
  if Total < Count then
    Total := Count;
  for k := 0 to Count - 1 do
  begin
    if k > 0 then
    begin
      if (k = Count - 1) and (Total = Count) then
        Result := Result + ' and '
      else
        Result := Result + ', ';
    end;
    Result := Result + Names[k];
  end;
  if Total > Count then
    Result := Result + Format(' and %d other%s', [Total - Count, Copy('s', 1, Ord(Total - Count <> 1))]);
end;

function InboxFit(const Head, Tail: AnsiString): TInboxLines;
begin
  Result := nil;
  if Tail = '' then
  begin
    SetLength(Result, 1);
    Result[0] := Head;
  end
  else if Length(Head) + 1 + Length(Tail) <= INBOX_LINE then
  begin
    SetLength(Result, 1);
    Result[0] := Head + ' ' + Tail;
  end
  else
  begin
    SetLength(Result, 2);
    Result[0] := Head;
    Result[1] := Tail;
  end;
end;

{ "Read it: <url>", "Read them: <url>", or without an address "Read it on the website." }
function ReadThere(Many: Boolean; const Url: AnsiString): AnsiString;
begin
  if Many then
    Result := 'Read them'
  else
    Result := 'Read it';
  if Url <> '' then
    Result := Result + ': ' + Url
  else
    Result := Result + ' on the website.';
end;

function InboxListLines(Unread: LongInt; const Names: TInboxNames; Senders: LongInt; const Url: AnsiString): TInboxLines;
var
  Lead, Head, Who: AnsiString;
  n: LongInt;
begin
  if Unread = 1 then
    Lead := 'You have 1 new message on the website'
  else
    Lead := Format('You have %d new messages on the website', [Unread]);
  Head := Lead + '.';
  for n := INBOX_NAMES downto 1 do
  begin
    Who := InboxNamesText(Names, n, Senders);
    if Who = '' then
      Continue;
    Head := Lead + ' from ' + Who + '.';
    if Length(Head) <= INBOX_LINE then
      Break;
  end;
  Result := InboxFit(Head, ReadThere(Unread <> 1, Url));
end;

function InboxNewLines(Unread: LongInt; const Last, Url: AnsiString): TInboxLines;
var
  Head: AnsiString;
begin
  Head := 'New message on the website';
  if Last <> '' then
    Head := Head + ' from ' + Last;
  if Unread > 1 then
    Head := Head + Format(' (%d unread)', [Unread]);
  Result := InboxFit(Head + '.', ReadThere(False, Url));
end;

function InboxNoneText: AnsiString;
begin
  Result := 'No new messages on the website.';
end;

function InboxNoLinkLines(const Url: AnsiString): TInboxLines;
begin
  if Url <> '' then
    Result := InboxFit('The website does not know this profile yet.', 'Sign in there once: ' + Url)
  else
    Result := InboxFit('The website does not know this profile yet.', 'Sign in there once.');
end;

function InboxFailLines(const Url: AnsiString): TInboxLines;
begin
  if Url <> '' then
    Result := InboxFit('This server cannot read the messages of the website.', 'Read them on ' + Url)
  else
    Result := InboxFit('This server cannot read the messages of the website.', '');
end;

function InboxDownText: AnsiString;
begin
  Result := 'The messages of the website cannot be checked right now. Try again in a moment.';
end;

function InboxOffLines(const Url: AnsiString): TInboxLines;
begin
  if Url <> '' then
    Result := InboxFit('This server does not check the messages of the website.', 'Read them on ' + Url)
  else
    Result := InboxFit('This server does not check the messages of the website.', '');
end;

function SiteWelcomeLines(Enabled: Boolean; const Text, Url: AnsiString): TInboxLines;
var
  At, Cut: LongInt;
  Line, Rest: AnsiString;
begin
  Result := nil;
  if not Enabled or (Trim(Text) = '') then
    Exit;
  Rest := Text;
  Line := '';
  At := Pos('{url}', LowerCase(Rest));
  if (At > 0) and (Url = '') then
    Exit;
  while At > 0 do
  begin
    Line := Line + Copy(Rest, 1, At - 1) + Url;
    Delete(Rest, 1, At + 4);
    At := Pos('{url}', LowerCase(Rest));
  end;
  Rest := Trim(Line + Rest);
  { broken at the last space that keeps a line within INBOX_LINE; a word longer than that is cut }
  while Rest <> '' do
  begin
    if Length(Rest) <= INBOX_LINE then
      Cut := Length(Rest)
    else
    begin
      Cut := INBOX_LINE + 1;
      while (Cut > 1) and (Rest[Cut] <> ' ') do
        Dec(Cut);
      if Cut <= 1 then
        Cut := INBOX_LINE;
    end;
    SetLength(Result, Length(Result) + 1);
    Result[High(Result)] := TrimRight(Copy(Rest, 1, Cut));
    Rest := TrimLeft(Copy(Rest, Cut + 1, MaxInt));
  end;
end;

end.
