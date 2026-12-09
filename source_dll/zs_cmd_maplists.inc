{ zs_commands: the map lists of the website (7.5.0) - !lists [text] [page], !list <number> [page]
  (also !maplistid) and !randomlist <number>. These are the public lists of this server, as the
  website's directory shows them (popular first); the mirror thread reads them every 5 minutes
  (zs_mysql ReadLists). [MapVote] ListCommands switches them off; on a server that writes no tables
  of the website ([MySQL]) they give no answer either (ListsOn), so another script may answer them. }

const
  MAPLIST_COMMANDS = ' lists list maplistid randomlist ';
  WEBLISTS_PER_PAGE = 10;

function IsMapListCommand(const Cmd: AnsiString): Boolean;
begin
  Result := (Cmd <> '') and (Pos(' ' + Cmd + ' ', MAPLIST_COMMANDS) > 0);
end;

{ the lists are there to show; else the player hears why not }
function ListsReady(E: TZSEngine; Slot: LongInt): Boolean;
begin
  Result := E.WebListsState = 1;
  if E.WebListsState = 0 then
    Out(E, Slot, 'The map lists of the website are not read yet, try again in a moment.', CLR_WARN)
  else if E.WebListsState <> 1 then
    Out(E, Slot, 'The map lists of the website cannot be read on this server now.', CLR_WARN);
end;

function FindWebList(E: TZSEngine; Id: LongInt): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(E.WebLists) do
    if E.WebLists[k].Id = Id then
      Exit(k);
  Result := -1;
end;

{ the number of a list as typed: 12 or #12; 0 = none }
function WebListNumber(const S: AnsiString): LongInt;
var
  T: AnsiString;
begin
  T := Trim(S);
  if (T <> '') and (T[1] = '#') then
    Delete(T, 1, 1);
  if (T = '') or not AllDigits(T) or (Length(T) > 9) then
    Exit(0);
  Result := StrToIntDef(T, 0);
end;

function WebListNotFound(Id: LongInt): AnsiString;
begin
  Result := Format('No public list #%d on this server (!lists shows them; the lists are read again every 5 minutes).',
    [Id]);
end;

{ "1 pin", "2 pins", "12.3k pins" }
function PinCount(N: LongInt): AnsiString;
begin
  if N = 1 then
    Result := '1 pin'
  else
    Result := Num(N) + ' pins';
end;

{ !lists [text] [page]: the public lists, popular first; a text keeps those whose title or author holds
  it }
procedure ListWebLists(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
var
  Shown: TIntArray;
  n, k, Pages, First, Last: LongInt;
  Low, Line, Head: AnsiString;
  L: ^TWebMapList;
begin
  if not ListsReady(E, Slot) then
    Exit;
  Low := LowerCase(Trim(Query));
  Shown := nil;
  SetLength(Shown, Length(E.WebLists));
  n := 0;
  for k := 0 to High(E.WebLists) do
    if (Low = '') or ContainsLower(E.WebLists[k].Title, Low) or ContainsLower(E.WebLists[k].Author, Low) then
    begin
      Shown[n] := k;
      Inc(n);
    end;
  if n = 0 then
  begin
    if Low <> '' then
      Out(E, Slot, Format('No public map list matches "%s" - !lists shows them all.', [Clip(Trim(Query), 30)]), CLR_WARN)
    else
      Out(E, Slot, 'No public map lists for this server yet: make one on the website (the + next to a map).', CLR_HINT);
    Exit;
  end;
  Pages := PageCount(n, WEBLISTS_PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * WEBLISTS_PER_PAGE;
  Last := Min(n, First + WEBLISTS_PER_PAGE) - 1;
  if Low <> '' then
    Head := Format('Map lists with "%s": %d [Page %d/%d]', [Clip(Trim(Query), 20), n, Page, Pages])
  else
    Head := Format('Map lists of the website: %d [Page %d/%d]', [n, Page, Pages]);
  Header(E, Slot, Head, LINE_W);
  for k := First to Last do
  begin
    L := @E.WebLists[Shown[k]];
    Line := Format('#%-5d %s (%s', [L^.Id, Clip(L^.Title, 48), MapCount(Length(L^.Maps))]);
    if L^.Pins > 0 then
      Line := Line + ', ' + PinCount(L^.Pins);
    Line := Line + ')';
    if L^.Author <> '' then
      Line := Line + ' - ' + L^.Author;
    Out(E, Slot, Clip(Line, LINE_W), WHITE);
  end;
  OutParts(E, Slot, ['!list <number> = the maps of a list', IfText(MvOn(E, MVC_RANDOMMAP),
    '!randomlist <number> = a vote for a random map of it')], CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'lists');
  Remember(E, Slot, QK_WEBLISTS, Trim(Query), Page, Pages);
end;

{ the maps of a list this server has a file of (all of them while the maps folder is not known), in the
  order of the list, and how many have none }
function WebListMaps(E: TZSEngine; const L: TWebMapList; out Missing: LongInt): TStringArray;
var
  n, k, i: LongInt;
  Files: Boolean;
begin
  Result := nil;
  SetLength(Result, Length(L.Maps));
  n := 0;
  Missing := 0;
  Files := E.MV.FilesKnown and E.MV.Files.Found and (E.MV.Files.Error = '');
  for k := 0 to High(L.Maps) do
  begin
    if not Files then
    begin
      Result[n] := L.Maps[k];
      Inc(n);
      Continue;
    end;
    i := FindCatalog(E.MV.Files.Maps, L.Maps[k]);
    if i < 0 then
      Inc(Missing)
    else
    begin
      { as the folder writes it: the vote and Linux need that case }
      Result[n] := E.MV.Files.Maps[i].Name;
      Inc(n);
    end;
  end;
  SetLength(Result, n);
end;

{ !list <number> [page]: the maps of a list, laid out as !allmaps (* = not in the maps list, [ ] = the
  map being played); maps without a file on this server are left out and counted }
procedure ListWebList(E: TZSEngine; Slot, Id, Page: LongInt);
var
  Names, Items: TStringArray;
  i, n, k, Pages, First, Last, Marked, Missing: LongInt;
  Cur, Name, Line, Legend, Hint: AnsiString;
  CurShown: Boolean;
begin
  if not ListsReady(E, Slot) then
    Exit;
  i := FindWebList(E, Id);
  if i < 0 then
  begin
    Out(E, Slot, WebListNotFound(Id), CLR_WARN);
    Exit;
  end;
  Names := WebListMaps(E, E.WebLists[i], Missing);
  n := Length(Names);
  Pages := PageCount(n, MAPS_PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  Header(E, Slot, Format('List #%d: %s [Page %d/%d]', [Id, Clip(E.WebLists[i].Title, 60), Page, Pages]), LINE_W);
  Line := MapCount(Length(E.WebLists[i].Maps));
  if E.WebLists[i].Author <> '' then
    Line := 'by ' + E.WebLists[i].Author + ', ' + Line;
  if Missing > 0 then
    Line := Line + Format(' (%d without a file on this server, not shown)', [Missing]);
  Out(E, Slot, Clip(Line, LINE_W), CLR_HINT);
  if n = 0 then
  begin
    if Length(E.WebLists[i].Maps) = 0 then
      Out(E, Slot, 'The list has no maps yet.', CLR_WARN)
    else
      Out(E, Slot, 'None of its maps has a file on this server.', CLR_WARN);
    Exit;
  end;
  First := (Page - 1) * MAPS_PER_PAGE;
  Last := Min(n, First + MAPS_PER_PAGE) - 1;
  Cur := E.MapVoteCurrentMap;
  Marked := 0;
  CurShown := False;
  Items := nil;
  SetLength(Items, Last - First + 1);
  for k := First to Last do
  begin
    Name := Names[k];
    if E.MV.ListKnown and (FindInList(E.MV.List, E.MV.ListOrder, Name) < 0) then
    begin
      Name := Name + '*';
      Inc(Marked);
    end;
    if SameText(Names[k], Cur) then
    begin
      Name := '[' + Name + ']';
      CurShown := True;
    end;
    Items[k - First] := Name;
  end;
  CmdGrid(E, Slot, Items, MAPS_COLS, LINE_W div MAPS_COLS, WHITE);
  Legend := '';
  if Marked > 0 then
  begin
    if E.Cfg.MapVoteAllowAnyMap then
      Legend := '* = not in the maps list, can be voted too'
    else
      Legend := '* = not in the maps list, cannot be voted';
  end;
  Hint := '';
  if MvOn(E, MVC_RANDOMMAP) then
    Hint := Format('!randomlist %d = a vote for a random one', [Id])
  else if MvOn(E, MVC_MAP) then
    Hint := '!map <part> starts a vote'
  else if MvOn(E, MVC_VOTEMAP) then
    Hint := '!votemap <part> starts a vote';
  OutParts(E, Slot, [Legend, IfText(CurShown, '[ ] = the map being played'), Hint], CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'maps');
  Remember(E, Slot, QK_WEBLIST, IntToStr(Id), Page, Pages);
end;

{ !randomlist <number>: a vote for a random map of a list - one with a file on this server, of the style
  played (FilterByGameStyle), not marked broken, not the map being played, and with AllowAnyMap = 0 one
  of the maps list. The pool is picked from before, so the vote never refuses the map it drew. }
procedure CmdRandomWebList(E: TZSEngine; Slot, Id: LongInt);
var
  Names, Pool: TStringArray;
  i, n, k, M, Missing, Outside: LongInt;
  Cur, Target: AnsiString;
begin
  if not ListsReady(E, Slot) then
    Exit;
  i := FindWebList(E, Id);
  if i < 0 then
  begin
    Out(E, Slot, WebListNotFound(Id), CLR_WARN);
    Exit;
  end;
  if not E.MV.ListKnown then
  begin
    Out(E, Slot, 'The maps list is not known yet, try again in a moment.', CLR_WARN);
    Exit;
  end;
  Names := WebListMaps(E, E.WebLists[i], Missing);
  Cur := E.MapVoteCurrentMap;
  Pool := nil;
  SetLength(Pool, Length(Names));
  n := 0;
  Outside := 0;
  for k := 0 to High(Names) do
  begin
    if SameText(Names[k], Cur) then
      Continue;
    if E.Cfg.MapVoteFilterByStyle and not MapFitsStyle(Names[k], E.Match.GameStyle) then
      Continue;
    M := E.DB.FindMap(Names[k], False);
    if (M >= 0) and (E.DB.Maps[M].ClimbType = CLIMB_TYPE_BROKEN) then
      Continue;
    if FindInList(E.MV.List, E.MV.ListOrder, Names[k]) < 0 then
    begin
      { a map outside the maps list loads only from a file (AllowAnyMap) }
      if not E.Cfg.MapVoteAllowAnyMap or not E.MV.FilesKnown then
      begin
        Inc(Outside);
        Continue;
      end;
    end;
    Pool[n] := Names[k];
    Inc(n);
  end;
  if n = 0 then
  begin
    if Outside > 0 then
      Out(E, Slot, Format('No map of list #%d can be voted here: only maps of the maps list can be voted.', [Id]),
        CLR_WARN)
    else if E.Cfg.MapVoteFilterByStyle then
      Out(E, Slot, Format('List #%d has no other map of this game mode to vote for.', [Id]), CLR_WARN)
    else
      Out(E, Slot, Format('List #%d has no other map to vote for.', [Id]), CLR_WARN);
    Exit;
  end;
  Target := Pool[RandomIndex(n)];
  if E.MapVoteRequest(Slot, Target) = MVR_STARTED then
    E.Broadcast(Format('Random pick from list #%d (%s): %s.', [Id, Clip(E.WebLists[i].Title, 40), Target]), CLR_HINT);
end;

procedure CmdMapLists(E: TZSEngine; Slot: LongInt; const Cmd, Rest: AnsiString);
var
  Words: TStringArray;
  Id, Page: LongInt;
begin
  if not ListsOn(E) then
    Exit;
  Words := SplitWords(Rest);
  if Cmd = 'lists' then
  begin
    { a number is a page; a text, with a page after it, a search: !lists jump 2 }
    if Length(Words) = 0 then
      ListWebLists(E, Slot, '', 1)
    else if (Length(Words) = 1) and AllDigits(Words[0]) then
      ListWebLists(E, Slot, '', Max(1, StrToIntDef(Words[0], 1)))
    else if (Length(Words) > 1) and AllDigits(Words[High(Words)]) then
      ListWebLists(E, Slot, Copy(Rest, 1, Length(Rest) - Length(Words[High(Words)])),
        Max(1, StrToIntDef(Words[High(Words)], 1)))
    else
      ListWebLists(E, Slot, Rest, 1);
    Exit;
  end;
  Id := 0;
  if Length(Words) > 0 then
    Id := WebListNumber(Words[0]);
  if Cmd = 'randomlist' then
  begin
    if not MvOn(E, MVC_RANDOMMAP) then
      Exit;
    if (Length(Words) <> 1) or (Id <= 0) then
      Out(E, Slot, 'Usage: !randomlist <number> - !lists shows the numbers of the lists.', CLR_WARN)
    else if (Slot < 1) or (Slot > MAX_PLAYERS) then
      Out(E, Slot, 'The map vote is for players on the server.', CLR_WARN)
    else
      CmdRandomWebList(E, Slot, Id);
    Exit;
  end;
  { !list and !maplistid }
  Page := 1;
  if Length(Words) > 1 then
    Page := StrToIntDef(Words[1], 0);
  if (Id <= 0) or (Length(Words) > 2) or (Page < 1) then
    Out(E, Slot, 'Usage: !' + Cmd + ' <number> [page] - !lists shows the numbers of the lists.', CLR_WARN)
  else
    ListWebList(E, Slot, Id, Page);
end;
