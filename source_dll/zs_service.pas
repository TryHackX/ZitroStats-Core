unit zs_service;

{ Service thread for work that must never run on the game or engine thread: password hashing
  (PBKDF2, about 0.1 s per hash), e-mail delivery and HTTP calls through external programs.
  Programs are started without a shell and every argument is passed separately, so player
  supplied values can neither inject options nor commands. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, process, base64, zs_util, zs_crash;

type
  TServiceJobKind = (svHash, svMail, svHttpPost, svSql, svStop);

  TServiceJob = record
    Kind: TServiceJobKind;
    Tag: LongInt;
    Slot: LongInt;
    ProfileId: LongInt;
    Op: LongInt;
    Password, Password2: AnsiString;
    Salt, Salt2: AnsiString;
    Iterations: LongInt;
    MailTo, Subject, Body: AnsiString;
    { [Mail] Method = website - what the website's mail worker writes the e-mail from: the kind (verify,
      reset, pass_changed, pass_reset, pass_admin, pass_removed, mail_changed) and its values as JSON }
    MailKind, MailData: AnsiString;
    Url, Payload: AnsiString;
    { svSql - rows for the website: the statements, one after the other }
    Sqls: array of AnsiString;
    { the rounds of Password2 (a new password takes the rounds of the settings, the old one is
      checked with the account's own); 0 = Iterations }
    Iterations2: LongInt;
  end;

  TServiceResult = record
    Kind: TServiceJobKind;
    Tag, Slot, ProfileId, Op: LongInt;
    Ok: Boolean;
    Hash, Hash2: AnsiString;
    Message: AnsiString;
    ElapsedMs: LongInt;
  end;

  TMailSettings = record
    Method: AnsiString;
    CurlPath: AnsiString;
    SmtpUrl, SmtpUser, SmtpPassword: AnsiString;
    FromAddress, FromName: AnsiString;
    SendmailPath: AnsiString;
    CommandTemplate: AnsiString;
    TimeoutSeconds: LongInt;
    { Method = website - the e-mails go to the outbox of the website (zs_web_mail) in the database of
      [MySQL], and its mail worker sends them; the server of the row is ServerId }
    SqlHost, SqlDatabase, SqlUser, SqlPassword, SqlServerKey: AnsiString;
    SqlPort, ServerId: LongInt;
  end;

  TServiceThread = class(TThread)
  private
    FLock: TRTLCriticalSection;
    FWake: PRTLEvent;
    FJobs: array of TServiceJob;
    FJobCount: LongInt;
    { the password hashes wait apart and go first: a player waits for them, a mail may take
      TimeoutSeconds }
    FHashJobs: array of TServiceJob;
    FHashCount: LongInt;
    FResults: array of TServiceResult;
    FResultCount: LongInt;
    FMail: TMailSettings;
    FPendingHashes: LongInt;
    FAbort: Boolean;
    { the tables of the website's mail were made (or found) by this thread }
    FOutboxReady: Boolean;
    { the connection of a mail being written to the website's outbox (under FLock): StopAndWait closes it }
    FMailConn: TObject;
    procedure Post(const R: TServiceResult);
    procedure RunJob(var Job: TServiceJob; var Stop: Boolean);
    procedure RunHashes(var Stop: Boolean);
    procedure DoHash(var Job: TServiceJob);
    procedure DoMail(const Job: TServiceJob);
    procedure WebsiteExec(const M: TMailSettings; const Sqls: array of AnsiString);
    procedure DoMailWebsite(const Job: TServiceJob; const M: TMailSettings; var R: TServiceResult);
    procedure DoSql(const Job: TServiceJob);
    procedure DoHttpPost(const Job: TServiceJob);
  protected
    procedure Execute; override;
  public
    constructor Create;
    destructor Destroy; override;
    procedure SetMailSettings(const M: TMailSettings);
    function Enqueue(const Job: TServiceJob; MaxPendingHashes: LongInt = 16): Boolean;
    function PollResult(out R: TServiceResult): Boolean;
    function PendingHashes: LongInt;
    procedure StopAndWait;
  end;

function NewServiceJob(Kind: TServiceJobKind): TServiceJob;
function RunProgram(const Exe: AnsiString; const Args: array of AnsiString; const StdIn: AnsiString;
  TimeoutMs: LongInt; Abort: PBoolean; out Output: AnsiString; out ExitCode: LongInt): Boolean;
function BuildMailMessage(const FromAddr, FromName, ToAddr, Subject, Body: AnsiString): AnsiString;
function MaskEmail(const Email: AnsiString): AnsiString;
procedure WipeString(var S: AnsiString);
{ a value for a curl config file (--config): quoted, with backslashes and quotes escaped }
function CurlQuote(const S: AnsiString): AnsiString;

implementation

uses
  mysqlwire;

function NewServiceJob(Kind: TServiceJobKind): TServiceJob;
begin
  Result.Kind := Kind;
  Result.Tag := 0;
  Result.Slot := 0;
  Result.ProfileId := 0;
  Result.Op := 0;
  Result.Iterations := 0;
  Result.Iterations2 := 0;
  Result.Password := '';
  Result.Password2 := '';
  Result.Salt := '';
  Result.Salt2 := '';
  Result.MailTo := '';
  Result.Subject := '';
  Result.Body := '';
  Result.MailKind := '';
  Result.MailData := '';
  Result.Url := '';
  Result.Payload := '';
end;

procedure WipeString(var S: AnsiString);
begin
  if Length(S) > 0 then
  begin
    UniqueString(S);
    FillChar(S[1], Length(S), 0);
  end;
  S := '';
end;

function StripCRLF(const S: AnsiString): AnsiString;
var
  i: LongInt;
begin
  Result := S;
  for i := Length(Result) downto 1 do
    if Result[i] in [#0, #10, #13] then
      Delete(Result, i, 1);
end;

function EncodeHeaderText(const S: AnsiString): AnsiString;
var
  i: LongInt;
begin
  for i := 1 to Length(S) do
    if (Ord(S[i]) < 32) or (Ord(S[i]) > 126) then
      Exit('=?UTF-8?B?' + EncodeStringBase64(S) + '?=');
  Result := S;
end;

function RfcDate(UTC: TDateTime): AnsiString;
const
  DayNames: array[1..7] of AnsiString = ('Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat');
  MonthNames: array[1..12] of AnsiString = ('Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug',
    'Sep', 'Oct', 'Nov', 'Dec');
var
  Y, M, D, H, N, S, MS: Word;
begin
  DecodeDate(UTC, Y, M, D);
  DecodeTime(UTC, H, N, S, MS);
  Result := Format('%s, %.2d %s %d %.2d:%.2d:%.2d +0000', [DayNames[DayOfWeek(UTC)], D, MonthNames[M], Y, H, N, S]);
end;

function BuildMailMessage(const FromAddr, FromName, ToAddr, Subject, Body: AnsiString): AnsiString;
var
  B, FromLine: AnsiString;
begin
  B := StringReplace(Body, #13#10, #10, [rfReplaceAll]);
  B := StringReplace(B, #13, #10, [rfReplaceAll]);
  B := StringReplace(B, #10, #13#10, [rfReplaceAll]);
  if StripCRLF(FromName) <> '' then
    FromLine := EncodeHeaderText(StripCRLF(FromName)) + ' <' + StripCRLF(FromAddr) + '>'
  else
    FromLine := '<' + StripCRLF(FromAddr) + '>';
  Result :=
    'From: ' + FromLine + #13#10 +
    'To: <' + StripCRLF(ToAddr) + '>' + #13#10 +
    'Subject: ' + EncodeHeaderText(StripCRLF(Subject)) + #13#10 +
    'Date: ' + RfcDate(Now + GetLocalTimeOffset / 1440) + #13#10 +
    'Message-ID: <' + BytesToHex(SecureRandomBytes(12)) + '@zitrostats>' + #13#10 +
    'MIME-Version: 1.0' + #13#10 +
    'Content-Type: text/plain; charset=UTF-8' + #13#10 +
    'Content-Transfer-Encoding: 8bit' + #13#10 +
    #13#10 + B + #13#10;
end;

function MaskEmail(const Email: AnsiString): AnsiString;
var
  At: LongInt;
begin
  At := Pos('@', Email);
  if At <= 1 then
    Exit('***');
  Result := Email[1] + StringOfChar('*', At - 2) + Copy(Email, At, MaxInt);
end;

{ a value for a curl config file: in double quotes, the backslash and the quote escaped, no line
  breaks }
function CurlQuote(const S: AnsiString): AnsiString;
var
  i: LongInt;
begin
  Result := '"';
  for i := 1 to Length(S) do
    case S[i] of
      '\', '"': Result := Result + '\' + S[i];
      #9: Result := Result + '\t';
      #10, #13: ;
    else
      Result := Result + S[i];
    end;
  Result := Result + '"';
end;

function TempFileName(const Kind, Ext: AnsiString): AnsiString;
begin
  Result := IncludeTrailingPathDelimiter(GetTempDir(False)) + 'zs-' + Kind + '-' +
    BytesToHex(SecureRandomBytes(8)) + Ext;
end;

{ the files for curl hold the mail password: on Linux only the server's user may read them }
function WriteTemp(const Path, Data: AnsiString): Boolean;
var
  F: TFileStream;
begin
  Result := False;
  try
    F := TFileStream.Create(Path, fmCreate, &600);
    try
      if Data <> '' then
        F.WriteBuffer(Data[1], Length(Data));
      Result := True;
    finally
      F.Free;
    end;
  except
    Result := False;
  end;
end;

{ Files a send left behind when the server stopped during it (a crash, a kill): a message may
  hold a reset code, and older versions put the mail login into zs-netrc/zs-curl files. Another
  server of this machine may be sending right now, so only files older than ten minutes go. }
procedure RemoveStaleTemp;
const
  MASKS: array[0..3] of AnsiString = ('zs-mail-*.eml', 'zs-netrc-*.txt', 'zs-curl-*.txt', 'zs-post-*.json');
var
  SR: TSearchRec;
  Dir: AnsiString;
  k: LongInt;
begin
  Dir := IncludeTrailingPathDelimiter(GetTempDir(False));
  for k := 0 to High(MASKS) do
    if FindFirst(Dir + MASKS[k], faAnyFile, SR) = 0 then
    try
      repeat
        if (SR.Attr and faDirectory = 0) and (Now - FileDateToDateTime(SR.Time) > 1 / 144) then
          DeleteFile(Dir + SR.Name);
      until FindNext(SR) <> 0;
    finally
      FindClose(SR);
    end;
end;

function RunProgram(const Exe: AnsiString; const Args: array of AnsiString; const StdIn: AnsiString;
  TimeoutMs: LongInt; Abort: PBoolean; out Output: AnsiString; out ExitCode: LongInt): Boolean;
var
  P: TProcess;
  i: LongInt;
  T0: Int64;
  Buf: array[0..4095] of Byte;

  procedure Drain;
  var
    Left, N, Keep, OldLen: LongInt;
  begin
    { A continuously writing child must still reach the deadline check. }
    Left := P.Output.NumBytesAvailable;
    while Left > 0 do
    begin
      N := Left;
      if N > SizeOf(Buf) then N := SizeOf(Buf);
      N := P.Output.Read(Buf, N);
      if N <= 0 then
        Break;
      Dec(Left, N);
      OldLen := Length(Output);
      Keep := 8192 - OldLen;
      if Keep > N then Keep := N;
      if Keep > 0 then
      begin
        SetLength(Output, OldLen + Keep);
        Move(Buf, Output[OldLen + 1], Keep);
      end;
    end;
  end;

begin
  Result := False;
  Output := '';
  ExitCode := -1;
  P := TProcess.Create(nil);
  try
    P.Executable := Exe;
    for i := 0 to High(Args) do
      P.Parameters.Add(Args[i]);
    P.Options := [poUsePipes, poStderrToOutPut, poNoConsole];
    P.ShowWindow := swoHide;
    try
      P.Execute;
    except
      on E: Exception do
      begin
        Output := 'cannot start ' + Exe + ': ' + E.Message;
        Exit;
      end;
    end;
    try
      if StdIn <> '' then
        P.Input.WriteBuffer(StdIn[1], Length(StdIn));
    except
      P.CloseInput;
      P.Terminate(255);
      Output := 'could not send the complete message to the helper';
      Exit;
    end;
    P.CloseInput;
    T0 := MonoMs;
    while P.Running do
    begin
      Drain;
      if (MonoMs - T0 > TimeoutMs) or ((Abort <> nil) and Abort^) then
      begin
        P.Terminate(255);
        Output := Trim(Output + ' (timed out)');
        Exit;
      end;
      Sleep(20);
    end;
    Drain;
    ExitCode := P.ExitCode;
    { Unix: a program that a signal ended has no exit code, and it is no success }
    if (ExitCode = 0) and (P.ExitStatus <> 0) then
      ExitCode := P.ExitStatus;
    Result := True;
  finally
    P.Free;
  end;
end;

{ ---------------- thread ---------------- }

constructor TServiceThread.Create;
begin
  inherited Create(True);
  FreeOnTerminate := False;
  InitCriticalSection(FLock);
  FWake := RTLEventCreate;
  FMail.Method := 'curl';
  FMail.CurlPath := 'curl';
  FMail.TimeoutSeconds := 30;
  Start;
end;

destructor TServiceThread.Destroy;
begin
  StopAndWait;
  inherited Destroy;
  RTLEventDestroy(FWake);
  DoneCriticalSection(FLock);
end;

procedure TServiceThread.StopAndWait;
begin
  if Finished then
    Exit;
  EnterCriticalSection(FLock);
  FAbort := True;
  { a mail being written to the website's outbox stops at once: a database that stopped answering would
    hold the game for the connect and answer times otherwise }
  if FMailConn <> nil then
    TMyConnection(FMailConn).Abort;
  LeaveCriticalSection(FLock);
  Enqueue(NewServiceJob(svStop));
  WaitFor;
end;

procedure TServiceThread.SetMailSettings(const M: TMailSettings);
begin
  EnterCriticalSection(FLock);
  { another database: its tables are looked for again }
  if (M.SqlHost <> FMail.SqlHost) or (M.SqlDatabase <> FMail.SqlDatabase) or (M.SqlPort <> FMail.SqlPort) then
    FOutboxReady := False;
  FMail := M;
  LeaveCriticalSection(FLock);
end;

function TServiceThread.Enqueue(const Job: TServiceJob; MaxPendingHashes: LongInt): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := not ((Job.Kind = svHash) and (FPendingHashes >= MaxPendingHashes));
    if Job.Kind in [svMail, svHttpPost, svSql] then
      Result := not FAbort and (FJobCount < 1000);
    if not Result then
      Exit;
    if Job.Kind = svHash then
    begin
      if FHashCount >= Length(FHashJobs) then
        SetLength(FHashJobs, Length(FHashJobs) * 2 + 8);
      FHashJobs[FHashCount] := Job;
      Inc(FHashCount);
      Inc(FPendingHashes);
    end
    else
    begin
      if FJobCount >= Length(FJobs) then
        SetLength(FJobs, Length(FJobs) * 2 + 8);
      FJobs[FJobCount] := Job;
      Inc(FJobCount);
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TServiceThread.PollResult(out R: TServiceResult): Boolean;
var
  i: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    Result := FResultCount > 0;
    if not Result then
      Exit;
    R := FResults[0];
    for i := 1 to FResultCount - 1 do
      FResults[i - 1] := FResults[i];
    Dec(FResultCount);
    FResults[FResultCount].Hash := '';
    FResults[FResultCount].Hash2 := '';
    FResults[FResultCount].Message := '';
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TServiceThread.PendingHashes: LongInt;
begin
  EnterCriticalSection(FLock);
  Result := FPendingHashes;
  LeaveCriticalSection(FLock);
end;

procedure TServiceThread.Post(const R: TServiceResult);
begin
  EnterCriticalSection(FLock);
  try
    { a player waits for the answer of a hash (/login, /register): without it the session says
      "previous request is still running" until the player leaves. So only mails and webhooks are
      dropped when nobody reads the results; hashes are few (Enqueue takes at most
      MaxPendingHashes at a time, from the thread that reads the results). }
    if (FResultCount >= 1000) and (R.Kind <> svHash) then
      Exit;
    if FResultCount >= Length(FResults) then
      SetLength(FResults, Length(FResults) * 2 + 8);
    FResults[FResultCount] := R;
    Inc(FResultCount);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function ResultFor(const Job: TServiceJob): TServiceResult;
begin
  Result.Kind := Job.Kind;
  Result.Tag := Job.Tag;
  Result.Slot := Job.Slot;
  Result.ProfileId := Job.ProfileId;
  Result.Op := Job.Op;
  Result.Ok := False;
  Result.Hash := '';
  Result.Hash2 := '';
  Result.Message := '';
  Result.ElapsedMs := 0;
end;

procedure TServiceThread.DoHash(var Job: TServiceJob);
var
  R: TServiceResult;
  T0: Int64;
begin
  R := ResultFor(Job);
  T0 := MonoMs;
  if Job.Iterations > 0 then
  begin
    R.Hash := BytesToHex(Pbkdf2Sha256(Job.Password, Job.Salt, Job.Iterations, 32));
    if Job.Password2 <> '' then
    begin
      if Job.Iterations2 > 0 then
        R.Hash2 := BytesToHex(Pbkdf2Sha256(Job.Password2, Job.Salt2, Job.Iterations2, 32))
      else
        R.Hash2 := BytesToHex(Pbkdf2Sha256(Job.Password2, Job.Salt2, Job.Iterations, 32));
    end;
    R.Ok := True;
  end;
  WipeString(Job.Password);
  WipeString(Job.Password2);
  R.ElapsedMs := MonoMs - T0;
  EnterCriticalSection(FLock);
  Dec(FPendingHashes);
  LeaveCriticalSection(FLock);
  Post(R);
end;

procedure TServiceThread.DoMail(const Job: TServiceJob);
var
  R: TServiceResult;
  M: TMailSettings;
  Msg, MsgFile, Login, Output, Method, Exe, Url: AnsiString;
  Args, Parts: array of AnsiString;
  i, n, ExitCode, TimeoutMs: LongInt;
  Started: Boolean;
  T0: Int64;

  procedure AddArg(const A: AnsiString);
  begin
    n := Length(Args);
    SetLength(Args, n + 1);
    Args[n] := A;
  end;

begin
  R := ResultFor(Job);
  T0 := MonoMs;
  EnterCriticalSection(FLock);
  M := FMail;
  LeaveCriticalSection(FLock);
  if M.TimeoutSeconds <= 0 then
    M.TimeoutSeconds := 30;
  TimeoutMs := (M.TimeoutSeconds + 5) * 1000;
  Method := LowerCase(Trim(M.Method));
  { the website sends it (its own sender address, templates and languages): only the recipient is checked }
  if Method = 'website' then
  begin
    if not IsValidEmail(Job.MailTo) then
      R.Message := 'invalid recipient address'
    else
      DoMailWebsite(Job, M, R);
    R.ElapsedMs := MonoMs - T0;
    Post(R);
    Exit;
  end;
  if not IsValidEmail(Job.MailTo) or not IsValidEmail(M.FromAddress) then
  begin
    R.Message := 'invalid sender or recipient address';
    Post(R);
    Exit;
  end;

  Msg := BuildMailMessage(M.FromAddress, M.FromName, Job.MailTo, Job.Subject, Job.Body);
  MsgFile := '';
  Login := '';
  Started := False;
  try
    if Method = 'sendmail' then
      Started := RunProgram(M.SendmailPath, ['-t', '-i'], Msg, TimeoutMs, @FAbort, Output, ExitCode)
    else
    begin
      MsgFile := TempFileName('mail', '.eml');
      if not WriteTemp(MsgFile, Msg) then
      begin
        R.Message := 'cannot write temporary message file';
        Post(R);
        Exit;
      end;
      if Method = 'command' then
      begin
        { the template is split into arguments before substitution }
        Parts := SplitWords(M.CommandTemplate);
        if Length(Parts) = 0 then
        begin
          R.Message := '[Mail] CommandTemplate is empty';
          Post(R);
          Exit;
        end;
        Exe := Parts[0];
        for i := 1 to High(Parts) do
          AddArg(StringReplace(StringReplace(StringReplace(StringReplace(Parts[i],
            '{to}', Job.MailTo, [rfReplaceAll]),
            '{from}', M.FromAddress, [rfReplaceAll]),
            '{subject}', StripCRLF(Job.Subject), [rfReplaceAll]),
            '{file}', MsgFile, [rfReplaceAll]));
        Started := RunProgram(Exe, Args, '', TimeoutMs, @FAbort, Output, ExitCode);
      end
      else
      begin
        Url := Trim(M.SmtpUrl);
        AddArg('--silent');
        AddArg('--show-error');
        AddArg('--url');
        AddArg(Url);
        if LowerCase(Copy(Url, 1, 7)) = 'smtp://' then
          AddArg('--ssl-reqd');
        AddArg('--mail-from');
        AddArg(M.FromAddress);
        AddArg('--mail-rcpt');
        AddArg(Job.MailTo);
        AddArg('--upload-file');
        AddArg(MsgFile);
        AddArg('--max-time');
        AddArg(IntToStr(M.TimeoutSeconds));
        if M.SmtpUser <> '' then
        begin
          { the login goes to curl on its standard input ("--config -", quoted, so spaces fit):
            never on the command line, which every user of a Linux machine can read, and never
            in a file that a crash during the send would leave behind }
          AddArg('--config');
          AddArg('-');
          Login := 'user = ' + CurlQuote(M.SmtpUser + ':' + M.SmtpPassword) + LineEnding;
        end;
        Started := RunProgram(M.CurlPath, Args, Login, TimeoutMs, @FAbort, Output, ExitCode);
      end;
    end;
    R.Ok := Started and (ExitCode = 0);
    if R.Ok then
      R.Message := 'sent'
    else
    begin
      R.Message := Trim(StripCRLF(Copy(Output, 1, 200)));
      if R.Message = '' then
        R.Message := 'mail program exited with code ' + IntToStr(ExitCode);
    end;
  finally
    if MsgFile <> '' then
      DeleteFile(MsgFile);
    WipeString(Login);
    for i := 0 to High(Args) do
      if Pos(':', Args[i]) > 0 then
        WipeString(Args[i]);
  end;
  R.ElapsedMs := MonoMs - T0;
  Post(R);
end;

const
  { the outbox of the website - website/tools/mail.sql makes the same table, and the website's mail
    worker (tools/mail-worker.php) sends its rows: state 0 waits, 1 is being sent, 2 sent, 3 failed, 4 not sent
    (a code that expired meanwhile, a member who switched the kind off). owner: the member of a website e-mail. }
  OUTBOX_TABLE = 'CREATE TABLE IF NOT EXISTS zs_web_mail (' +
    'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,' +
    'created INT UNSIGNED NOT NULL,' +
    'server_id INT NOT NULL DEFAULT 0,' +
    'source ENUM(''game'',''web'') NOT NULL DEFAULT ''web'',' +
    'kind VARCHAR(24) NOT NULL,' +
    'owner BINARY(32) NULL,' +
    'recipient VARCHAR(255) NOT NULL,' +
    'lang VARCHAR(5) NOT NULL DEFAULT '''',' +
    'data TEXT NOT NULL,' +
    'state TINYINT UNSIGNED NOT NULL DEFAULT 0,' +
    'tries TINYINT UNSIGNED NOT NULL DEFAULT 0,' +
    'next_try INT UNSIGNED NOT NULL DEFAULT 0,' +
    'sent INT UNSIGNED NOT NULL DEFAULT 0,' +
    'error VARCHAR(255) NOT NULL DEFAULT '''',' +
    'KEY by_state (state,next_try),' +
    'KEY by_owner (owner,kind,created),' +
    'KEY by_time (created)' +
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

{ runs Sqls one after the other in the database of the website tables, over a connection of its own; raises what went
  wrong. A CREATE that is refused stops nothing: a game account without that right uses the tables the website's
  setup made. }
procedure TServiceThread.WebsiteExec(const M: TMailSettings; const Sqls: array of AnsiString);
var
  C: TMyConnection;
  Stopping: Boolean;
  i: LongInt;
begin
  C := TMyConnection.Create;
  try
    C.Host := M.SqlHost;
    C.Port := M.SqlPort;
    C.Database := M.SqlDatabase;
    C.User := M.SqlUser;
    C.Password := M.SqlPassword;
    C.ServerPublicKey := M.SqlServerKey;
    C.IOTimeoutMs := M.TimeoutSeconds * 1000;
    EnterCriticalSection(FLock);
    Stopping := FAbort;
    if not Stopping then
      FMailConn := C;
    LeaveCriticalSection(FLock);
    if Stopping then
      raise Exception.Create('the server is stopping');
    C.Connect;
    for i := 0 to High(Sqls) do
      if Pos('CREATE ', Sqls[i]) = 1 then
        try
          C.Exec(Sqls[i]);
        except
        end
      else
        C.Exec(Sqls[i]);
  finally
    EnterCriticalSection(FLock);
    if FMailConn = TObject(C) then
      FMailConn := nil;
    LeaveCriticalSection(FLock);
    C.Free;
  end;
end;

{ [Mail] Method = website - the e-mail goes to the outbox of the website (zs_web_mail); the website's mail
  worker writes it from its kind and values (its sender, templates and language) and sends it. Ok: the row is in
  the outbox - whether the e-mail left the website, Admin -> Mail shows. A job without a kind goes as plain text. }
procedure TServiceThread.DoMailWebsite(const Job: TServiceJob; const M: TMailSettings; var R: TServiceResult);
var
  Ready: Boolean;
  Kind, Data, Sql: AnsiString;
begin
  if (Trim(M.SqlHost) = '') or (Trim(M.SqlDatabase) = '') then
  begin
    R.Message := '[Mail] Method = website needs the database of the website ([MySQL] Engine = mirror, or mysql / mysql-primary with WebsiteTables = 1)';
    Exit;
  end;
  Kind := Job.MailKind;
  Data := Job.MailData;
  if (Kind = '') or (Data = '') then
  begin
    Kind := 'text';
    Data := '{"subject":' + JsonStr(Job.Subject) + ',"body":' + JsonStr(Job.Body) + '}';
  end;
  try
    EnterCriticalSection(FLock);
    Ready := FOutboxReady;
    LeaveCriticalSection(FLock);
    Sql := 'INSERT INTO zs_web_mail (created,server_id,source,kind,recipient,data) VALUES (UNIX_TIMESTAMP(),' +
      IntToStr(M.ServerId) + ',''game'',' + MyStr(Kind) + ',' + MyStr(Job.MailTo) + ',' + MyStr(Data) + ')';
    if Ready then
      WebsiteExec(M, [Sql])
    else
      WebsiteExec(M, [OUTBOX_TABLE, Sql]);
    EnterCriticalSection(FLock);
    FOutboxReady := True;
    LeaveCriticalSection(FLock);
    R.Ok := True;
    R.Message := 'queued';
  except
    on E: Exception do
      R.Message := 'the outbox of the website (zs_web_mail): ' + Trim(StripCRLF(Copy(E.Message, 1, 180)));
  end;
  WipeString(Sql);
  WipeString(Data);
end;

{ svSql - rows for the website }
procedure TServiceThread.DoSql(const Job: TServiceJob);
var
  R: TServiceResult;
  M: TMailSettings;
begin
  R := ResultFor(Job);
  R.Ok := False;
  EnterCriticalSection(FLock);
  M := FMail;
  LeaveCriticalSection(FLock);
  if (Trim(M.SqlHost) = '') or (Trim(M.SqlDatabase) = '') then
    R.Message := 'there is no database of a website'
  else
    try
      WebsiteExec(M, Job.Sqls);
      R.Ok := True;
    except
      on E: Exception do
        R.Message := Trim(StripCRLF(Copy(E.Message, 1, 180)));
    end;
  Post(R);
end;

procedure TServiceThread.DoHttpPost(const Job: TServiceJob);
var
  R: TServiceResult;
  M: TMailSettings;
  BodyFile, Output, UrlConfig: AnsiString;
  ExitCode: LongInt;
  Started: Boolean;
  T0: Int64;
begin
  R := ResultFor(Job);
  T0 := MonoMs;
  EnterCriticalSection(FLock);
  M := FMail;
  LeaveCriticalSection(FLock);
  if (LowerCase(Copy(Job.Url, 1, 8)) <> 'https://') and (LowerCase(Copy(Job.Url, 1, 7)) <> 'http://') then
  begin
    R.Message := 'unsupported URL';
    Post(R);
    Exit;
  end;
  BodyFile := TempFileName('post', '.json');
  try
    if not WriteTemp(BodyFile, Job.Payload) then
    begin
      R.Message := 'cannot write temporary file';
      Post(R);
      Exit;
    end;
    { the address goes to curl on its standard input ("--config -"), as the SMTP login does: a webhook
      URL holds its token, and the command line of a process can be read by every user of the machine }
    UrlConfig := 'url = ' + CurlQuote(Job.Url) + LineEnding;
    Started := RunProgram(M.CurlPath, ['--silent', '--show-error', '--fail', '--max-time', '15',
      '-H', 'Content-Type: application/json', '--data-binary', '@' + BodyFile, '--config', '-'],
      UrlConfig, 20000, @FAbort, Output, ExitCode);
    R.Ok := Started and (ExitCode = 0);
    if not R.Ok then
      R.Message := Trim(StripCRLF(Copy(StringReplace(Output, Job.Url, '<webhook URL>', [rfReplaceAll]), 1, 200)));
  finally
    DeleteFile(BodyFile);
    WipeString(UrlConfig);
  end;
  R.ElapsedMs := MonoMs - T0;
  Post(R);
end;

procedure TServiceThread.RunJob(var Job: TServiceJob; var Stop: Boolean);
var
  R: TServiceResult;
begin
  try
    case Job.Kind of
      svHash: DoHash(Job);
      svMail:
        if not FAbort then
          DoMail(Job);
      svHttpPost:
        if not FAbort then
          DoHttpPost(Job);
      svSql:
        if not FAbort then
          DoSql(Job);
      svStop: Stop := True;
    end;
  except
    on E: Exception do
    begin
      if Job.Kind = svHash then
      begin
        EnterCriticalSection(FLock);
        Dec(FPendingHashes);
        LeaveCriticalSection(FLock);
        { the player waits for this answer: without it the account stays busy for the session }
        R := ResultFor(Job);
        R.Ok := False;
        Post(R);
      end;
      if Job.Kind = svMail then
      begin
        R := ResultFor(Job);
        R.Message := 'mail worker could not complete the request';
        Post(R);
      end;
      WipeString(Job.Password);
      WipeString(Job.Password2);
    end;
  end;
end;

{ every password hash waiting now }
procedure TServiceThread.RunHashes(var Stop: Boolean);
var
  Batch: array of TServiceJob;
  Count, i: LongInt;
begin
  EnterCriticalSection(FLock);
  Batch := FHashJobs;
  Count := FHashCount;
  FHashJobs := nil;
  FHashCount := 0;
  LeaveCriticalSection(FLock);
  for i := 0 to Count - 1 do
    RunJob(Batch[i], Stop);
end;

procedure TServiceThread.Execute;
var
  Batch: array of TServiceJob;
  Count, i, Hashes: LongInt;
  Stop: Boolean;
begin
  GuardWorkerThread;
  CrashThread(CT_SERVICE);
  try
    RemoveStaleTemp;
  except
  end;
  Stop := False;
  repeat
    EnterCriticalSection(FLock);
    Batch := FJobs;
    Count := FJobCount;
    FJobs := nil;
    FJobCount := 0;
    Hashes := FHashCount;
    LeaveCriticalSection(FLock);
    if (Count = 0) and (Hashes = 0) then
    begin
      if Terminated then
        Break;
      RTLEventWaitFor(FWake, 500);
      Continue;
    end;
    { the hashes first, and those that come meanwhile before the next mail or webhook }
    RunHashes(Stop);
    for i := 0 to Count - 1 do
    begin
      RunHashes(Stop);
      RunJob(Batch[i], Stop);
      { the codes of a mail: the batch is their last holder now, so they are zeroed where they are }
      if Batch[i].Kind = svMail then
      begin
        WipeString(Batch[i].MailData);
        WipeString(Batch[i].Body);
      end;
    end;
    Batch := nil;
  until Stop;
end;

end.
