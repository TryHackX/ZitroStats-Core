{ zs_engine_logs.inc - the log files, the duplicate and the suspicious accounts, the errors (part of zs_engine) }

procedure TZSEngine.AppendLog(const FileName, Line: AnsiString; Tag: LongInt);
var
  Job: TStoreJob;
  Text: AnsiString;
  k: LongInt;
begin
  if (IO = nil) or (LogDir = '') then
    Exit;
  { a name or a message with control characters (a line break, ESC) would start a line of its own or
    drive the terminal that shows the log: each becomes '?', so the fields stay apart }
  Text := Line;
  for k := 1 to Length(Text) do
    if (Text[k] < ' ') or (Text[k] = #127) then
      Text[k] := '?';
  Job := NewJob(sjAppendText, 0, Tag);
  Job.Path := StorePath(LogDir, FileName);
  Job.Data := FormatDateTime('yyyy-mm-dd hh:nn:ss', Now) + '  ' + Text + LineEnding;
  IO.Enqueue(Job);
end;

{ One line saying exactly which library file the server runs, plus a note about copies left over
  from older versions. }
procedure TZSEngine.NoteLibrary(const Path: AnsiString);
var
  F: TFileStream;
  Ctx: TSha256Ctx;
  D: TSha256Digest;
  Buf: array[0..32767] of Byte;
  n: LongInt;
  Hash, Root, Own, Dir: AnsiString;

  procedure NoteOldCopy(const P: AnsiString);
  begin
    if FileExists(P) and (CompareText(ExpandFileName(P), Own) <> 0) then
      WriteServer('[ZitroStats] note: ' + P + ' is an unused copy of the library and can be deleted.');
  end;

begin
  if FLibraryNoted or (Path = '') then
    Exit;
  FLibraryNoted := True;
  Own := ExpandFileName(Path);
  Hash := '';
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      Sha256Init(Ctx);
      repeat
        n := F.Read(Buf, SizeOf(Buf));
        if n > 0 then
          Sha256Update(Ctx, @Buf[0], n);
      until n <= 0;
      Sha256Final(Ctx, D);
      Hash := BytesToHex(DigestToStr(D));
    finally
      F.Free;
    end;
  except
    Hash := '';
  end;
  if Hash <> '' then
    WriteServer(Format('[ZitroStats] library %s (%d bytes, sha256 %s)', [Own, FileSizeOf(Path), Hash]))
  else
    WriteServer('[ZitroStats] library ' + Own);

  Dir := ExcludeTrailingPathDelimiter(ExpandFileName(ScriptDir));
  Root := ExtractFileDir(ExtractFileDir(Dir));
  if Root <> '' then
  begin
    NoteOldCopy(StorePath(Root, 'zitrostats_dll.dll'));
    NoteOldCopy(StorePath(Root, 'zitrostats_dll.so'));
  end;
  if CompareText(ExcludeTrailingPathDelimiter(ExtractFileDir(Own)), Dir) <> 0 then
    WriteServer('[ZitroStats] WARNING: the library runs from ' + ExtractFileDir(Own) +
      ' instead of the script folder ' + Dir + '.');
end;

{ A second player on the same computer (Kind 1), address (2) or Steam account (3). Mode allow does
  nothing, warn tells the admins, kick removes the player who joined later. False = kicked. }
function TZSEngine.CheckDuplicate(S: LongInt; const What, Mode: AnsiString; Kind: LongInt; const Value: AnsiString): Boolean;
var
  k: LongInt;
  V, Other: AnsiString;
begin
  Result := True;
  V := Copy(Trim(Value), 1, MAX_STRING_LEN - 1);
  if Kind = 3 then
  begin
    V := NormalizeSteam(V);
    if not IsRealSteam(V) then
      Exit;
  end;
  if (V = '') or SameText(Mode, 'allow') then
    Exit;
  for k := 1 to MAX_PLAYERS do
  begin
    if (k = S) or not Live[k].Active or not Live[k].Human or not Identity.Slots[k].InUse then
      Continue;
    case Kind of
      1: Other := Identity.Slots[k].Hwid;
      2: Other := Identity.Slots[k].IP;
      else Other := NormalizeSteam(Identity.Slots[k].Steam);
    end;
    if (Other = '') or not SameText(Other, V) then
      Continue;
    if SameText(Mode, 'kick') then
    begin
      Audit(Format('identity: %s kicked, same %s as %s', [Live[S].Name, What, Live[k].Name]));
      KickPlayer(S, 'A player with the same ' + What + ' is already on this server.');
      Exit(False);
    end;
    NotifyAdmins(Format('[ZitroStats] %s uses the same %s as %s.', [Live[S].Name, What, Live[k].Name]), CLR_WARN);
    Exit;
  end;
end;

{ one line for /zs_suspects and suspicious.log }
procedure TZSEngine.NoteSuspect(const Text: AnsiString; Notify: Boolean);
begin
  Suspects.Add(FormatDateTime('yyyy-mm-dd hh:nn', Now) + '  ' + Text);
  while Suspects.Count > SUSPECTS_MAX do
    Suspects.Delete(0);
  AppendLog('suspicious.log', Text);
  if Notify and Cfg.SuspiciousNotifyAdmins then
    NotifyAdmins('[ZitroStats] ' + Text, CLR_WARN);
end;

{ the newest lines of suspicious.log: /zs_suspects is not empty after a restart, and the daily report knows what it
  has said (SuspectKeys) }
procedure TZSEngine.LoadSuspects;
const
  TAIL = 128 * 1024;
var
  F: TFileStream;
  L: TStringList;
  Data: AnsiString;
  Path: AnsiString;
  k: LongInt;
  Cut: Boolean;
begin
  if LogDir = '' then
    Exit;
  Path := StorePath(LogDir, 'suspicious.log');
  if not FileExists(Path) then
    Exit;
  Data := '';
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      Cut := F.Size > TAIL;
      if Cut then
        F.Position := F.Size - TAIL;
      SetLength(Data, F.Size - F.Position);
      if Length(Data) > 0 then
        F.ReadBuffer(Data[1], Length(Data));
    finally
      F.Free;
    end;
  except
    Exit;
  end;
  L := TStringList.Create;
  try
    L.Text := Data;
    if Cut and (L.Count > 0) then
      L.Delete(0);
    for k := Max(0, L.Count - SUSPECTS_MAX) to L.Count - 1 do
      if Trim(L[k]) <> '' then
        Suspects.Add(L[k]);
  finally
    L.Free;
  end;
end;

const
  { the notes of the daily report, as SuspectKeys finds them }
  NOTE_COMPUTER = ' accounts last used the same computer';
  NOTE_ADDRESS = ' accounts last came from the same address';
  NOTE_BOTH = ' and address';
  NOTE_HEADSHOTS = ': headshots at least ';
  NOTE_ACCURACY = ': accuracy at least ';

{ what a line of the daily report is about, whatever the names and the shares in it are today: its kind, how many
  accounts and the numbers written - two for a group that shares the computer and the address; none for another line }
function SuspectKeys(const Line: AnsiString): TStringArray;

  function DigitsFrom(k: LongInt): AnsiString;
  begin
    Result := '';
    while (k <= Length(Line)) and (Line[k] in ['0'..'9']) do
    begin
      Result := Result + Line[k];
      Inc(k);
    end;
  end;

  procedure Add(const Kind, Rest: AnsiString);
  begin
    SetLength(Result, Length(Result) + 1);
    Result[High(Result)] := Kind + ' ' + Rest;
  end;

var
  p, k: LongInt;
  Rest: AnsiString;
  Address: Boolean;
begin
  Result := nil;
  Address := False;
  p := Pos(NOTE_COMPUTER, Line);
  if p = 0 then
  begin
    p := Pos(NOTE_ADDRESS, Line);
    Address := p > 0;
  end;
  if p > 0 then
  begin
    k := p;
    while (k > 1) and (Line[k - 1] in ['0'..'9']) do
      Dec(k);
    Rest := DigitsFrom(k) + ':';
    for k := p + 1 to Length(Line) do
      if (Line[k] = '#') and (Line[k - 1] = ' ') then
        Rest := Rest + ' ' + DigitsFrom(k + 1);
    if not Address then
      Add('computer', Rest);
    if Address or (Copy(Line, p + Length(NOTE_COMPUTER), Length(NOTE_BOTH)) = NOTE_BOTH) then
      Add('address', Rest);
    Exit;
  end;
  { "#12 name: headshots at least 41% of ..." }
  Address := Pos(NOTE_HEADSHOTS, Line) = 0;
  p := Max(Pos(NOTE_HEADSHOTS, Line), Pos(NOTE_ACCURACY, Line));
  k := Pos('#', Line);
  if (p > 0) and (k > 0) and (k < p) then
    if Address then
      Add('accuracy', DigitsFrom(k + 1))
    else
      Add('headshots', DigitsFrom(k + 1));
end;

{ Once a day: accounts that share a computer or an address, and accounts whose headshot share or
  accuracy stands far above the server. Both are hints for an admin, never an automatic penalty;
  the share is judged by the lower end of its confidence interval, so a short lucky series of a
  new account does not land here. What /zs_suspects holds already is not said again. }
procedure TZSEngine.ScanForSuspects;
const
  MIN_HITS = 200;
  MIN_SHOTS = 500;
  REPORT_MAX = 12;             { new notes of a kind a day }
  BY_COMPUTER = 1;
  BY_ADDRESS = 2;
type
  TNote = record
    Text: AnsiString;
    Last: Double;              { when one of its accounts was seen last }
  end;
var
  Known: TStringArray;         { the SuspectKeys of the notes /zs_suspects holds }
  Notes: array of TNote;
  NoteCount: LongInt;

  function NamesOf(const A: TIntArray): AnsiString;
  var
    k: LongInt;
  begin
    Result := '';
    for k := 0 to High(A) do
    begin
      if k = 4 then
        Exit(Result + Format(' and %d more', [Length(A) - 4]));
      if Result <> '' then
        Result := Result + ', ';
      Result := Result + Format('#%d %s', [DB.Profiles[A[k]]^.ID, DB.Profiles[A[k]]^.ActiveName]);
    end;
  end;

  function IsKnown(const Key: AnsiString): Boolean;
  var
    k: LongInt;
  begin
    Result := True;
    for k := 0 to High(Known) do
      if Known[k] = Key then
        Exit;
    Result := False;
  end;

  procedure Collect(const Text: AnsiString; const Accounts: TIntArray);
  var
    Keys: TStringArray;
    k: LongInt;
    IsNew: Boolean;
  begin
    Keys := SuspectKeys(Text);
    IsNew := False;
    for k := 0 to High(Keys) do
      IsNew := IsNew or not IsKnown(Keys[k]);
    if not IsNew then
      Exit;
    if NoteCount >= Length(Notes) then
      SetLength(Notes, NoteCount * 2 + 16);
    Notes[NoteCount].Text := Text;
    Notes[NoteCount].Last := 0;
    for k := 0 to High(Accounts) do
      Notes[NoteCount].Last := Max(Notes[NoteCount].Last, DB.Profiles[Accounts[k]]^.LastPlayedTime);
    Inc(NoteCount);
  end;

  { the notes of the accounts seen last first; What the others are, that wait for the next days }
  procedure Report(const What: AnsiString);
  var
    k, j, Best: LongInt;
    T: TNote;
  begin
    for k := 0 to Min(REPORT_MAX, NoteCount) - 1 do
    begin
      Best := k;
      for j := k + 1 to NoteCount - 1 do
        if Notes[j].Last > Notes[Best].Last then
          Best := j;
      T := Notes[k];
      Notes[k] := Notes[Best];
      Notes[Best] := T;
      NoteSuspect(Notes[k].Text, k < 3);
    end;
    if NoteCount > REPORT_MAX then
      NoteSuspect(Format('%d more %s: %d new notes a day, the players seen last first', [NoteCount - REPORT_MAX, What,
        REPORT_MAX]), False);
    NoteCount := 0;
  end;

var
  ByHwid, ByIp: TStrIndex;
  Group, One: TIntArray;
  Done: array of Byte;         { the groups of an account looked at }
  Keys: TStringArray;
  i, k: LongInt;
  P: PPlayerProfile;
  Hits, Head, Shots, SumHits, SumHead, SumShots: Int64;
  HsAvg, AccAvg, Bound: Double;
  Both: Boolean;
begin
  if not Cfg.SuspiciousEnabled then
    Exit;
  Notes := nil;
  NoteCount := 0;
  Known := nil;
  for i := 0 to Suspects.Count - 1 do
  begin
    Keys := SuspectKeys(Suspects[i]);
    for k := 0 to High(Keys) do
    begin
      SetLength(Known, Length(Known) + 1);
      Known[High(Known)] := Keys[k];
    end;
  end;
  if Cfg.SuspiciousSharedDevices then
  begin
    ByHwid := TStrIndex.Create(4096);
    ByIp := TStrIndex.Create(4096);
    try
      for i := 0 to DB.ProfileCount - 1 do
      begin
        P := DB.Profiles[i];
        if P = nil then
          Continue;
        if P^.ActiveHWID <> '' then
          ByHwid.Add(LowerCase(P^.ActiveHWID), i);
        if P^.ActiveIP <> '' then
          ByIp.Add(P^.ActiveIP, i);
      end;
      Done := nil;
      SetLength(Done, DB.ProfileCount);
      for i := 0 to DB.ProfileCount - 1 do
      begin
        P := DB.Profiles[i];
        if P = nil then
          Continue;
        if (P^.ActiveHWID <> '') and (Done[i] and BY_COMPUTER = 0) then
        begin
          Group := ByHwid.Find(LowerCase(P^.ActiveHWID));
          { the very same accounts by the address: one note says both }
          Both := (P^.ActiveIP <> '') and (Length(Group) > 1) and (Length(ByIp.Find(P^.ActiveIP)) = Length(Group));
          for k := 0 to High(Group) do
          begin
            Done[Group[k]] := Done[Group[k]] or BY_COMPUTER;
            Both := Both and (DB.Profiles[Group[k]]^.ActiveIP = P^.ActiveIP);
          end;
          if Both then
          begin
            for k := 0 to High(Group) do
              Done[Group[k]] := Done[Group[k]] or BY_ADDRESS;
            Collect(Format('%d%s: %s', [Length(Group), NOTE_COMPUTER + NOTE_BOTH, NamesOf(Group)]), Group);
          end
          else if Length(Group) > 1 then
            Collect(Format('%d%s: %s', [Length(Group), NOTE_COMPUTER, NamesOf(Group)]), Group);
        end;
        if (P^.ActiveIP <> '') and (Done[i] and BY_ADDRESS = 0) then
        begin
          Group := ByIp.Find(P^.ActiveIP);
          for k := 0 to High(Group) do
            Done[Group[k]] := Done[Group[k]] or BY_ADDRESS;
          if Length(Group) > 1 then
            Collect(Format('%d%s: %s', [Length(Group), NOTE_ADDRESS, NamesOf(Group)]), Group);
        end;
      end;
    finally
      ByHwid.Free;
      ByIp.Free;
    end;
    Report('groups of accounts with one computer or address');
  end;

  if not Cfg.SuspiciousOutliers then
    Exit;
  SumHits := 0;
  SumHead := 0;
  SumShots := 0;
  for i := 0 to DB.ProfileCount - 1 do
  begin
    P := DB.Profiles[i];
    if P = nil then
      Continue;
    Inc(SumHits, P^.ShotsHits);
    Inc(SumHead, P^.ShotsHitsHead);
    Inc(SumShots, Max(P^.Shots, P^.ShotsHits));
  end;
  if (SumHits < MIN_HITS * 10) or (SumShots < MIN_SHOTS * 10) then
    Exit;
  HsAvg := SumHead / SumHits;
  AccAvg := SumHits / SumShots;
  One := nil;
  SetLength(One, 1);
  for i := 0 to DB.ProfileCount - 1 do
  begin
    P := DB.Profiles[i];
    if P = nil then
      Continue;
    One[0] := i;
    Hits := P^.ShotsHits;
    Head := P^.ShotsHitsHead;
    Shots := Max(P^.Shots, P^.ShotsHits);
    if Hits >= MIN_HITS then
    begin
      Bound := WilsonLower(Head, Hits);
      if (HsAvg > 0) and (Bound > HsAvg * 2.0) and (Bound > 0.35) then
      begin
        Collect(Format('#%d %s%s%.0f%% of %d hits (server %.0f%%)',
          [P^.ID, P^.ActiveName, NOTE_HEADSHOTS, Bound * 100, Hits, HsAvg * 100]), One);
        Continue;
      end;
    end;
    if Shots >= MIN_SHOTS then
    begin
      Bound := WilsonLower(Hits, Shots);
      if (AccAvg > 0) and (Bound > AccAvg * 1.8) and (Bound > 0.6) then
      begin
        Collect(Format('#%d %s%s%.0f%% of %d shots (server %.0f%%)',
          [P^.ID, P^.ActiveName, NOTE_ACCURACY, Bound * 100, Shots, AccAvg * 100]), One);
      end;
    end;
  end;
  Report('accounts with a high share of headshots or hits');
end;

procedure TZSEngine.ReportError(const Where: AnsiString; E: Exception);
begin
  ReportErrorDetail(Where, E.ClassName, E.Message);
end;

procedure TZSEngine.ReportErrorDetail(const Where, Kind, Detail: AnsiString);
var
  NowMs: Int64;
  Key: AnsiString;
  k: LongInt;
begin
  NowMs := MonoMs;
  if NowMs - FErrorWindowMs > 60000 then
  begin
    ErrorSummary;
    FErrorWindowMs := NowMs;
    FErrorCount := 0;
  end;
  Inc(FErrorCount);
  if FErrorCount <= 10 then
    WriteServer('[ZitroStats] internal error in ' + Where + ': ' + Kind + ': ' + Detail);
  { an error that comes with every event of a kind would write the disk full: errors.log takes the
    first ERROR_LOG_LINES of each place and kind a minute (ErrorSummary counts the rest) }
  Key := Where + ': ' + Kind;
  k := High(FErrorKeys);
  while (k >= 0) and (FErrorKeys[k] <> Key) do
    Dec(k);
  if k < 0 then
  begin
    k := Length(FErrorKeys);
    { more kinds than that in one minute: the last place counts all the others }
    if k >= ERROR_KEYS_MAX - 1 then
    begin
      Key := 'other errors';
      k := ERROR_KEYS_MAX - 1;
    end;
    if k >= Length(FErrorKeys) then
    begin
      SetLength(FErrorKeys, k + 1);
      SetLength(FErrorKeyCounts, k + 1);
      FErrorKeys[k] := Key;
      FErrorKeyCounts[k] := 0;
    end;
  end;
  Inc(FErrorKeyCounts[k]);
  if FErrorKeyCounts[k] <= ERROR_LOG_LINES then
    AppendLog('errors.log', Where + ': ' + Kind + ': ' + Detail);
end;

{ the end of a minute of errors: how many of each kind errors.log did not take }
procedure TZSEngine.ErrorSummary;
var
  k: LongInt;
begin
  for k := 0 to High(FErrorKeys) do
    if FErrorKeyCounts[k] > ERROR_LOG_LINES then
      AppendLog('errors.log', Format('%s: %d more in the same minute, not written',
        [FErrorKeys[k], FErrorKeyCounts[k] - ERROR_LOG_LINES]));
  FErrorKeys := nil;
  FErrorKeyCounts := nil;
end;
