unit zs_identity;

{ Player identity and optional passwords.

  Every account is bound by one key:
    - a Steam account by its SteamID. Steam proves the owner, so it needs no password;
    - an account without Steam by the HWID of the computer. The owner can protect it with a
      password: it then records statistics only after /login, or on a computer trusted after a
      login (its HWID and, with TrustDeviceSameIP, the same network). /login opens only an account
      of this computer; its owner takes it to another one with an e-mail code (/forgotpass). A
      password without a confirmed e-mail address goes after PasswordWithoutEmailDays.
  Names are free: anybody can play under any name, the account follows the SteamID or the HWID
  and keeps the names used. Steam accounts and computer accounts are not merged automatically,
  admins merge accounts with /zs_merge; the one exception is a late Steam answer (below).

  A Steam account trusts Steam only, never a computer. The game of a player with Steam names its account right after the
  join, and Steam confirms it a moment later: within a second as a rule, sometimes after seconds, not at all while Steam
  is out of reach; a player Steam refuses is kicked by the server itself. Until the answer the player has no account and
  records no statistics (a kill between such a player and anybody else is not counted), for SteamAuthWaitSeconds at most.
  Then:
    - the game named no Steam account: a player without Steam, on the account of the computer;
    - it named one that plays here: a spectator until Steam answers, for SteamSpectatorSeconds at most (WatchForSteam).
      Afterwards an account apart stands in for it (SteamClaim with HELPER_MARK), never the one of the computer. It is
      in no ranking, and points are neither won nor lost on it or against it: nobody can farm them;
    - it named one that is new here: the account of the computer, or a new one (SteamClaim).
  When Steam answers after all, in this visit or in a later one from the same computer and network, everything played on
  such an account goes to the Steam account.

  Passwords are hashed with PBKDF2-SHA256 on the service thread and compared in constant time. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util, zs_config, zs_fields, zs_db, zs_service, mysqlwire, zs_account_directory;

const
  AUTH_REGISTER = 1;
  AUTH_LOGIN = 2;
  AUTH_CHANGEPASS = 3;
  AUTH_RESETPASS = 4;
  AUTH_ADMINSET = 5;
  AUTH_REMOVEPASS = 6;
  AUTH_CLAIM = 7;            { the code of a report (/stolen), kept as a password }
  AUTH_MAIL_VERIFY = 11;
  AUTH_MAIL_RESET = 12;

type
  TSlotIdentity = record
    InUse: Boolean;
    Human: Boolean;
    Serial: LongWord;
    Name, Steam, Hwid, IP: AnsiString;
    JoinTime: Double;
    SteamDeadline: Double;   { > 0 while waiting for Steam: no account yet }
    RetryAt: Double;         { > 0: the account was busy, it is asked for again then }
    OffWhy: AnsiString;      { why the session has no account, as the player read it ('' = none of these reasons) }
    ProfileId: LongInt;      { 0 = no account in this session }
    CreatedId: LongInt;      { account created for this session }
    StatsEnabled: Boolean;
    Locked: Boolean;         { registered account, not logged in }
    SpecByLogin: Boolean;    { we moved the player to the spectators until they log in, or Steam confirms them }
    Watching: Boolean;       { ... until Steam confirms them: this session has no account yet }
    WatchEnds: Double;       { ... but no longer than this; 0 = they have not waited there in this visit }
    LockSince: Double;
    NextReminder: Double;
    NextMailHint: Double;    { the next word about a missing e-mail address, 0 = none }
    GraceActionDone: Boolean;
    PendingTag: LongInt;
    PendingAccount:TAccountAuth;
    NextDirectoryCheck:Int64;
    PendingSalt: AnsiString;
    PendingIter: LongInt;    { the rounds the new password of the pending request is hashed with }
    MailTag: LongInt;
    NextAuthAt: Double;
    LoginTargetId: LongInt;  { the account a wrong password of the running /login counts for }
    LoginIds: TIntArray;     { the accounts of this computer its password is still to be tried on }
    LoginPw: AnsiString;
    ClaimCode: AnsiString;   { the code of the report being made (/stolen) }
    ClaimFree: Boolean;      { ... its player chooses the account on the website; the name typed after /stolen }
    ClaimName: AnsiString;
    ClaimBefore: AnsiString; { the report its code takes the place of, in case the row for the website is not written }
    ClaimTag: LongInt;       { its row for the website is being written }
    CodeLeft: LongInt;       { how often the player is still shown the code, and when next }
    NextCode: Double;
    PlaceNoted: LongInt;     { the account, times two, plus one while locked: its visit from here is written down }
    Reminders: LongInt;      { how often a waiting player heard the request to log in }
    CodeAttempts: LongInt;
    LoginFails: LongInt;     { wrong passwords typed in this session }
    Claim: AnsiString;       { the SteamID the player's game named and Steam has not confirmed (yet) }
    ClaimCheck: Double;      { > 0: it was named after the wait for Steam: the account is chosen again then }
    WaitTold: Boolean;       { the player read that Steam has not answered }
    NextHint: Double;        { the next quiet word about the account (AccountHint), 0 = none }
    Hints: LongInt;
    NewVisit: Boolean;       { a visit of its own, not the way back after a lost connection (VisitCooldownMinutes) }
    CachedIndex: LongInt;
    CachedGen: LongWord;
  end;

  { wrong passwords from one source on one account: Key is 'H' + the HWID, 'N' + the network
    (IpPrefix), or 'P' + HWID + '|' + network for a computer of the account itself; 'C' counts
    the wrong reset codes of the account, from every session }
  TLoginFailRec = record
    ProfileId: LongInt;
    Key: AnsiString;
    Count: LongInt;
    Since: Double;
    LockUntil: Double;
  end;

  { the e-mails asked for today from one source: Key is 'H' + the HWID or 'N' + the network }
  TMailSourceRec = record
    Key: AnsiString;
    Count: LongInt;
  end;

  TIdentityHost = class
  public
    procedure Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt); virtual; abstract;
    procedure Audit(const Text: AnsiString); virtual; abstract;
    procedure WriteServer(const Text: AnsiString); virtual; abstract;
    procedure ForceSpectator(Slot: LongInt); virtual; abstract;
    { put a player we moved to the spectators back into the game (the balance picks the team) }
    procedure ReturnToGame(Slot: LongInt); virtual; abstract;
    procedure KickPlayer(Slot: LongInt; const Reason: AnsiString); virtual; abstract;
    function SubmitJob(const Job: TServiceJob): Boolean; virtual; abstract;
    procedure SessionProfileChanged(Slot, OldProfileId, NewProfileId: LongInt); virtual; abstract;
    { a line for the admins in the game and the console }
    procedure TellAdmins(const Text: AnsiString); virtual;
    { a line in the middle of the player's screen }
    procedure BigNote(Slot: LongInt; const Text: AnsiString; Seconds: LongInt); virtual;
    { account FromId went into IntoId and is gone: the fights of both are IntoId's }
    procedure AccountsJoined(FromId, IntoId: LongInt); virtual;
  end;

  { an open report that an account was taken over (TPlayerProfile.Claims) }
  TAccountClaim = record
    Key: AnsiString;         { the first 16 characters of the SHA-256 of the code }
    Made: Double;            { UTC }
    Hwid, Net: AnsiString;
    Hash, Salt: AnsiString;
    Iterations: LongInt;
    Told: Boolean;           { the player told the rest on the website: it waits for an admin }
    First: Double;           { UTC, the first report from the same network: Made is the one of the last code }
  end;
  TAccountClaims = array of TAccountClaim;

  { /forgotpass asked for a code from this computer and network: its player may leave the game to read the e-mail }
  TResetAsk = record
    From: AnsiString;
    Id: LongInt;             { the account, 0 = none has the address }
    Hidden: Boolean;         { asked by address: the answers do not tell whether there is such an account }
    Done: Boolean;           { the new password was set on the website: it opens the account on this computer }
    Ends: Double;            { UTC }
  end;

  TAdminOp = record
    Account:TAccountAuth;
    Tag: LongInt;
    ProfileId: LongInt;
    SaltHex: AnsiString;
    Iterations: LongInt;
  end;

  TIdentityManager = class
  protected
    FDirectory:TAccountDirectory;
  private
    { why the shared accounts did not answer last and when that was; the reasons the console heard of, one a line }
    FDirectoryError, FDirectorySaid: AnsiString;
    FDirectoryErrorAt: Double;
    FDB: TStatsDB;
    FCfg: PZSConfig;
    FHost: TIdentityHost;
    FNextTag: LongInt;
    FSerial: LongWord;
    FAdminOps: array of TAdminOp;
    FFails: array of TLoginFailRec;
    FMailDay: LongInt;
    { how many players in a row Steam gave no answer about, and the computer of the last one }
    FSteamSilent: LongInt;
    FSteamSilentHwid: AnsiString;
    FMailToday: LongInt;
    { ... and with the tag 'c' the reports of the day (/stolen) }
    FMailSources: array of TMailSourceRec;
    FAsks: array of TResetAsk;
    FPlacesDay: LongInt;       { the day the old places were cleaned }
    FPlacesMade: Boolean;      { the table of the places is there }
    FSqlSaid: AnsiString;      { the last reason a row for the website was not written: the console hears it once }
    { the security notices of the day, apart from the codes: on the server and for each account (Key = #id) }
    FNoticeToday: LongInt;
    FNoticeAccounts: array of TMailSourceRec;
    { the wrong codes the link of a verification e-mail brought (WebVerifyEmail), by account (Key = #id) }
    FWebCodeTries: array of TMailSourceRec;
    FNextMailSweep: Double;
    function WebCodeTries(ProfileId: LongInt; Add: Boolean): LongInt;
    procedure ClearWebCodeTries(ProfileId: LongInt);
    procedure MailNewDay;
    procedure DirectoryFailed(const Why: AnsiString);
    function RefreshAccount(Index:LongInt; out Auth:TAccountAuth):Boolean;
    function SaveCredentials(Index,Slot:LongInt;const Auth:TAccountAuth;const Hash,Salt:AnsiString;
      Iterations:LongInt;const Email:AnsiString; Administrator:Boolean=False):Boolean;
    function NowT: Double; inline;
    function SecNow: Double;
    function NextTag: LongInt;
    procedure ResetSlot(Slot: LongInt);
    procedure Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt);
    function InUseByOther(Index, Slot: LongInt): Boolean;
    function PlayedElsewhere(ProfileId, Slot: LongInt): Boolean;
    function HwidAccount(Slot: LongInt; out Busy: Boolean): LongInt;
    procedure TellOtherAccounts(Slot, Target: LongInt; Created: Boolean);
    function OthersHelper(Slot: LongInt; const P: TPlayerProfile): Boolean;
    function HelperAccount(Slot: LongInt): LongInt;
    function TakeHelpers(Slot, MadeId: LongInt): Boolean;
    procedure TellSteamWaits(Slot: LongInt);
    procedure SteamSilent(Slot: LongInt);
    function WatchForSteam(Slot: LongInt): Boolean;
    procedure PasswordLimits(out MinLen, MaxLen: LongInt);
    procedure ForgetWrongPasswords(Index: LongInt);
    function AskedAnew(Slot, Index: LongInt): Boolean;
    procedure ShareLogout(Index: LongInt; const Hwid: AnsiString; Ask: LongInt);
    function SharedLogout(Slot, Index: LongInt): Boolean;
    procedure AccountHintLater(Slot: LongInt);
    procedure AccountHint(Slot: LongInt);
    function SitePage(const Page: AnsiString): AnsiString;
    function CreateFor(Slot: LongInt): LongInt;
    procedure FinalizeSlot(Slot: LongInt);
    procedure Unbind(Slot: LongInt; const Why: AnsiString);
    procedure Bind(Slot, Index: LongInt; Authenticated: Boolean);
    procedure UpdateIdentity(Slot, Index: LongInt);
    procedure MergeGhostInto(Slot, Index: LongInt);
    procedure AddTrustedDevice(Index: LongInt; const Hwid, IP: AnsiString);
    procedure DropTrustedDevices(Index: LongInt; const KeepHwid, KeepIP: AnsiString);
    procedure ForgetComputer(Index: LongInt; const Hwid: AnsiString);
    function DeviceTrusted(const P: TPlayerProfile; const Hwid, IP: AnsiString): Boolean;
    function LoggedInHere(const P: TPlayerProfile; const Hwid, IP: AnsiString): Boolean;
    function KnowsComputer(const P: TPlayerProfile; const Hwid: AnsiString): Boolean;
    function OwnAccount(Slot: LongInt): LongInt;
    function MovedTooSoon(const P: TPlayerProfile; const Hwid: AnsiString; out Msg: AnsiString): Boolean;
    function OwnComputer(const P: TPlayerProfile; const Hwid: AnsiString): Boolean;
    function SourceKeys(Slot: LongInt; const P: TPlayerProfile): TStringArray;
    function FailRecord(ProfileId: LongInt; const Key: AnsiString; Add: Boolean): LongInt;
    function LoginLockEnd(Slot, Index: LongInt): Double;
    function LoginLockMinutes(Slot, Index: LongInt): LongInt;
    function ValidPassword(const Pw, Name: AnsiString; out Msg: AnsiString): Boolean;
    function AuthThrottled(Slot: LongInt): Boolean;
    function SubmitHash(Slot, Op, ProfileId: LongInt; const Pw, Salt: AnsiString; Iter: LongInt;
      const Pw2, Salt2: AnsiString; Iter2: LongInt = 0): Boolean;
    function NumbersOf(const Name: AnsiString): AnsiString;
    function PasswordAccounts(Slot: LongInt): TIntArray;
    function PasswordAccount(Slot: LongInt): LongInt;
    function SharedAccount(Slot: LongInt; out Id: Int64): LongInt;
    function MailRule: Boolean;
    function MailDayText(const P: TPlayerProfile): AnsiString;
    function TakeMailDue(Index: LongInt; const A: TAccountAuth): Boolean;
    procedure MailDayOver(var P: TPlayerProfile);
    procedure MailHint(Slot: LongInt);
    procedure MailHintLater(Slot: LongInt);
    procedure MailSweep;
    procedure ClearPassword(Index: LongInt);
    function MailAllowed(Slot, Index: LongInt; out Msg: AnsiString): Boolean;
    function MailsLeft(Slot: LongInt; out Msg: AnsiString): Boolean;
    function AccountOfMail(const Addr: AnsiString; out Index: LongInt): Boolean;
    function AskedFrom(Slot: LongInt): AnsiString;
    function AskOf(Slot: LongInt): LongInt;
    procedure NoteAsk(Slot, Id: LongInt; Hidden: Boolean);
    function SendReset(Slot, Index: LongInt): Boolean;
    procedure ForgotByMail(Slot: LongInt; const Addr: AnsiString);
    function FromSource(Slot: LongInt; const Tag: AnsiString; Add: Boolean): LongInt;
    function MailsFromSource(Slot: LongInt; Add: Boolean): LongInt;
    function SendCodeMail(Slot, Index, Op: LongInt; const Address, Code: AnsiString): Boolean;
    { an e-mail about the security of the account to its (verified) address: Kind pass_changed,
      pass_reset, pass_admin, pass_removed, mail_changed (Extra: the new address, hidden) or mail_removed }
    procedure SendNoticeMail(Index: LongInt; const Kind, Address, IP, Extra: AnsiString);
    procedure BackToGame(Slot: LongInt);
    procedure Unlocked(Slot: LongInt);
    function OpenReport(Slot: LongInt; out About: LongInt; out Told: Boolean): Boolean;
    function TellReport(Slot, Own: LongInt): Boolean;
    procedure TellGivenBack(Slot, Index: LongInt);
    function ReportFacts(Index: LongInt; const Hwid, Net: AnsiString): TStringArray;
    procedure NoteLastPlace(Index: LongInt);
    procedure PlayOwn(Slot: LongInt);
    procedure ShowCode(Slot: LongInt);
    procedure TellOtherComputer(Slot: LongInt);
    function NextLogin(Slot: LongInt): Boolean;
    procedure LoginEnd(Slot: LongInt);

    procedure CmdStolen(Slot: LongInt; const W: TStringArray);
    procedure ClaimMade(Slot, Index: LongInt; const R: TServiceResult; const SaltHex: AnsiString; Iter: LongInt);
    procedure ClaimSent(const R: TServiceResult);
    procedure ClaimLost(Slot, Index: LongInt);
    function SubmitSql(Slot, ProfileId, Op, Tag: LongInt; const Sqls: array of AnsiString): Boolean;
    procedure NotePlace(Slot, Index: LongInt);
    procedure CleanPlaces;
    procedure LoginSucceeded(Slot, Index: LongInt);
    procedure LoginFailed(Slot, Index: LongInt; const What: AnsiString);
    procedure CmdRegister(Slot: LongInt; const W: TStringArray);
    procedure CmdLogin(Slot: LongInt; const W: TStringArray);
    procedure CmdChangePass(Slot: LongInt; const W: TStringArray);
    function TakePendingMail(Idx: LongInt): AnsiString;
    procedure CmdSetEmail(Slot: LongInt; const W: TStringArray);
    procedure CmdVerifyEmail(Slot: LongInt; const W: TStringArray);
    procedure CmdForgotPass(Slot: LongInt; const W: TStringArray);
    procedure CmdResetPass(Slot: LongInt; const W: TStringArray);
    procedure CmdAccount(Slot: LongInt; const W: TStringArray);
    procedure CmdLogout(Slot: LongInt);
    procedure CmdRemovePass(Slot: LongInt; const W: TStringArray);
  public
    Slots: array[1..MAX_PLAYERS] of TSlotIdentity;
    constructor Create(DB: TStatsDB; Cfg: PZSConfig; Host: TIdentityHost);
    destructor Destroy; override;
    procedure OpenDirectory(const Epoch:AnsiString);
    { why the shared accounts do not answer now, '' = they do, or nobody asked them for a minute }
    function DirectoryError: AnsiString;
    procedure Join(Slot: LongInt; const Name, Steam, Hwid, IP: AnsiString; Human: Boolean);
    procedure SteamAuth(Slot: LongInt; const Steam: AnsiString);
    procedure SteamAuthFailed(Slot: LongInt);
    { the player's game named this Steam account, Steam has not answered yet. There: the player was on the server when
      the script started, so the answer may have come before it }
    procedure SteamNamed(Slot: LongInt; const Steam: AnsiString; There: Boolean = False);
    procedure Leave(Slot: LongInt);
    procedure Tick;
    function IsPending(Slot: LongInt): Boolean;
    { Steam confirmed the player }
    function IsSteamSession(Slot: LongInt): Boolean;
    { the player's game named a Steam account, and Steam has not confirmed it (yet) }
    function WaitsForSteam(Slot: LongInt): Boolean;
    { the player has to watch: not logged in, or Steam has not confirmed them }
    function MustWatch(Slot: LongInt): Boolean;
    { ... and an account apart stands in for it (IsHelper) }
    function OnHelper(Slot: LongInt): Boolean;
    function ProfileIndex(Slot: LongInt): LongInt;
    function StatsIndex(Slot: LongInt): LongInt;
    { a session on this account: the one that plays it, else one that waits for its password; 0 = none }
    function SlotOfProfile(ProfileId: LongInt): LongInt;
    { the session that plays this account, 0 = nobody does (one that waits for the password takes it from nobody) }
    function PlayedBy(ProfileId: LongInt): LongInt;
    { a line of the public chat that is a password command without its slash: the player hears it, nobody else reads it
      on the website }
    function PasswordInChat(Slot: LongInt; const Text: AnsiString): Boolean;
    { a player asks on the website to move account Index into their Steam account, with its password: why it must wait,
      '' = it may go. Known: the website knows the player's network from this account since NewComputerDays }
    function MoveRefused(Index: LongInt; Known: Boolean): AnsiString;
    function HandleCommand(Slot: LongInt; const Words: TStringArray; FromChat: Boolean): Boolean;
    procedure HandleServiceResult(const R: TServiceResult);
    function AdminSetPassword(Index: LongInt; const Password: AnsiString; out Msg: AnsiString): Boolean;
    function AdminUnregister(Index: LongInt):Boolean;
    { an admin gave account Index to the player whose report has this key (/stolen): the code of the report is its
      password now, the computer of the report its computer, and everything the other person set is gone. False:
      nothing changed, Why says why }
    function ReturnAccount(Index: LongInt; const Key: AnsiString; out Why: AnsiString): Boolean;
    { an admin turned the report with this key down: the game forgets it }
    procedure CloseClaim(Index: LongInt; const Key: AnsiString);
    { ... wherever it keeps it: a report whose account was chosen on the website and refused is still where it was }
    procedure ForgetClaim(const Key: AnsiString);
    { the player told the rest about the report with this key on the website, and that it is about account Index: where
      they chose another one than the game knew of, the report moves there. Mine: the account it was sent from is theirs
      as well, however old it is. False: nothing changed, Why says why }
    function ClaimTold(Index: LongInt; const Key: AnsiString; out Why: AnsiString; Mine: Boolean = False): Boolean;
    { reports can be sent: the website that takes them reads the database of this server }
    function ReportsOn: Boolean;
    { an account was merged into another one and is gone (the shared accounts let go of it) }
    procedure AccountMerged(ProfileId: LongInt; const Born: TDateTime);
    { the link of a verification e-mail (the website's p=mail&op=verify, through tools/map_rotation.py):
      the checks of /verifyemail for account ProfileId, without its player in the game. The answer is one word for
      the website: verified, wrong, locked (too many wrong codes from the website: the game takes the code),
      expired, none (no address waits for a code), unknown (no such registered account) or busy (the shared
      accounts cannot be reached now) }
    function WebVerifyEmail(ProfileId: LongInt; const Code: AnsiString): AnsiString;
    function WebNewPassword(ProfileId: LongInt; const Code, Old, Hash, Salt: AnsiString; Iter, Len: LongInt): AnsiString;
  end;

function NormalizeSteam(const S: AnsiString): AnsiString;
function IpPrefix(const IP: AnsiString): AnsiString;
function IsRegistered(const P: TPlayerProfile): Boolean;
{ a password without a confirmed recovery address }
function NeedsEmail(const P: TPlayerProfile): Boolean;
{ the stored form of an e-mail code: keyed with the salt of the account's password (SaltHex) }
function CodeHash(ProfileId: LongInt; const SaltHex, Code: AnsiString): AnsiString;
function IsDisposableProfile(const P: TPlayerProfile): Boolean;
{ the open reports about an account, those older than CLAIM_DAYS left out, and those older than CLAIM_SILENT_DAYS whose
  player never told the rest on the website }
function ReadClaims(const P: TPlayerProfile; Now: Double): TAccountClaims;
procedure WriteClaims(var P: TPlayerProfile; const C: TAccountClaims);
{ the same for the lines alone (TPlayerProfile.Claims, ClaimOut) }
function ReadClaimLines(const Text: AnsiString; Now: Double): TAccountClaims;
function ClaimLines(const C: TAccountClaims): AnsiString;
{ the key of a report: how the game and the website name it without its code }
function ClaimKey(const Code: AnsiString): AnsiString;

const
  CLAIM_DAYS = 60;
  CLAIM_SILENT_DAYS = 7;

implementation

const
  DAY_SECONDS = 86400.0;
  MAX_CODE_ATTEMPTS = 5;
  MAX_FAIL_RECORDS = 4096;
  CODE_LENGTH = 12;
  CODE_HASH_TAG = 'k1:';
  STEAM_NEEDS_NO_PASSWORD = 'You play through Steam: Steam protects your account, no password is needed.';
  { a password that should have gone so many days ago and did not (the server or the rule was off): its time starts again }
  MAIL_DUE_LATE = 7;
  { once a minute the passwords without an address are looked through, at most so many of them in the shared accounts }
  MAIL_SWEEP_SECONDS = 60;
  MAIL_SWEEP_MAX = 5;
  { the first word about a missing address comes after the lines of the join, the one about the account after it }
  MAIL_HINT_DELAY = 15;
  ACCOUNT_HINT_DELAY = 40;
  { a player with Steam hears of the account without Steam on this computer when so much was played on it }
  WORTH_MOVING_SECONDS = 600;
  { a Steam account keeps its player when the script starts again under them: played from this address since a day }
  STEAM_THERE_DAYS = 1;
  { a /login tries its password on so many accounts of the computer at most }
  MAX_LOGIN_TRIES = 6;
  { the open reports about one account, and those from one computer or network a day }
  MAX_CLAIMS = 3;
  MAX_CLAIMS_DAY = 3;
  { an account so young at the report was made for the player when they came to this computer: it goes along when the lost
    one comes back }
  OWN_DAYS = 7;
  BAD_RESET_CODE = 'Wrong code, or it has expired. A new one: /forgotpass <e-mail address>';
  UNIX_EPOCH = 25569;
  { the tables of the reports and of the places an account was played from, for the panel of the website;
    website/tools/community.sql makes the same }
  REPORTS_TABLE = 'CREATE TABLE IF NOT EXISTS zs_web_account_reports (' +
    'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,server_id INT UNSIGNED NOT NULL,profile_id INT NOT NULL,' +
    'claim CHAR(16) CHARACTER SET ascii NOT NULL,code_hash BINARY(32) NOT NULL,created INT UNSIGNED NOT NULL,' +
    'account_name VARCHAR(64) NOT NULL,nick VARCHAR(64) NOT NULL,net VARCHAR(48) CHARACTER SET ascii NOT NULL,' +
    'computer BINARY(8) NOT NULL,known TINYINT UNSIGNED NOT NULL DEFAULT 0,pass_set INT UNSIGNED NOT NULL DEFAULT 0,' +
    'registered INT UNSIGNED NOT NULL DEFAULT 0,last_played INT UNSIGNED NOT NULL DEFAULT 0,' +
    'played INT UNSIGNED NOT NULL DEFAULT 0,email TINYINT UNSIGNED NOT NULL DEFAULT 0,details TEXT NULL,' +
    'details_at INT UNSIGNED NOT NULL DEFAULT 0,web_net VARCHAR(48) CHARACTER SET ascii NOT NULL DEFAULT '''',' +
    'state ENUM(''open'',''giving'',''returned'',''rejected'',''closed'') NOT NULL DEFAULT ''open'',' +
    'decided INT UNSIGNED NOT NULL DEFAULT 0,decided_by VARCHAR(64) NOT NULL DEFAULT '''',answer VARCHAR(500) NOT NULL DEFAULT '''',' +
    'UNIQUE KEY by_code (code_hash),KEY by_state (state,created),KEY by_account (server_id,profile_id)' +
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  { what a row tells about its account, in the order of ReportFacts }
  FACT_COLUMNS: array[0..6] of AnsiString = ('account_name', 'known', 'pass_set', 'registered', 'last_played', 'played', 'email');
  PLACES_TABLE = 'CREATE TABLE IF NOT EXISTS zs_account_places (' +
    'server_id INT UNSIGNED NOT NULL,profile_id INT NOT NULL,net VARCHAR(48) CHARACTER SET ascii NOT NULL,' +
    'computer BINARY(8) NOT NULL,first_seen INT UNSIGNED NOT NULL,last_seen INT UNSIGNED NOT NULL,' +
    'visits INT UNSIGNED NOT NULL DEFAULT 0,refused INT UNSIGNED NOT NULL DEFAULT 0,last_refused INT UNSIGNED NOT NULL DEFAULT 0,' +
    'PRIMARY KEY (server_id,profile_id,net,computer),KEY by_time (last_seen)) ENGINE=InnoDB';
  COMMON_PASSWORDS: array[0..14] of AnsiString = ('123456', '1234567', '12345678', '123456789',
    'password', 'qwerty', 'qwerty123', 'soldat', 'soldat1', '111111', 'abc123', 'haslo',
    'haslo123', 'zaq12wsx', 'polska');

{ ---------------- helpers ---------------- }

function NormalizeSteam(const S: AnsiString): AnsiString;
var
  T: AnsiString;
  V: QWord;
  Code: LongInt;
  i: LongInt;
begin
  Result := '';
  T := Trim(S);
  if (T <> '') and (T[1] in ['S', 's']) then
    T := Copy(T, 2, MaxInt)
  else if (Length(T) > 6) and (Copy(T, 1, 5) = '[U:1:') and (T[Length(T)] = ']') then
    T := Copy(T, 6, Length(T) - 6);
  if (T = '') or (Length(T) > 19) then
    Exit;
  for i := 1 to Length(T) do
    if not (T[i] in ['0'..'9']) then
      Exit;
  Val(T, V, Code);
  if (Code <> 0) or (V = 0) then
    Exit;
  { 64-bit SteamIDs are stored as the account number, like ZitroStats 4 did }
  if V >= QWord(76561197960265728) then
    V := V - QWord(76561197960265728);
  if V = 0 then
    Exit;
  Result := 'S' + IntToStr(V);
end;

function IpPrefix(const IP: AnsiString): AnsiString;
var
  i, Groups: LongInt;
begin
  Result := Trim(IP);
  if Pos('.', Result) > 0 then
    Result := Copy(Result, 1, LastDelimiter('.', Result) - 1)
  else if Pos(':', Result) > 0 then
  begin
    Groups := 0;
    for i := 1 to Length(Result) do
      if Result[i] = ':' then
      begin
        Inc(Groups);
        if Groups = 4 then
          Exit(Copy(Result, 1, i - 1));
      end;
  end;
end;

function IsRegistered(const P: TPlayerProfile): Boolean;
begin
  Result := P.PassHash <> '';
end;

function NeedsEmail(const P: TPlayerProfile): Boolean;
begin
  Result := IsRegistered(P) and not IsRealSteam(P.ActiveSteam) and not (P.EmailVerified and (P.Email <> ''));
end;

{ no computer of the account is trusted any more; they stay known, so its password can be typed on them }
procedure ExpireDevices(var P: TPlayerProfile);
var
  k: LongInt;
begin
  { a copy: the array may be shared with the profile of a snapshot }
  P.TrustedDevices := Copy(P.TrustedDevices);
  for k := 0 to High(P.TrustedDevices) do
    P.TrustedDevices[k].Expire := 0;
end;

function ClaimKey(const Code: AnsiString): AnsiString;
begin
  Result := LowerCase(Copy(BytesToHex(DigestToStr(Sha256Str(UpperCase(Code)))), 1, 16));
end;

{ the ID of a computer comes from the player's game: nothing in it may end a field or a line of Claims }
function ClaimPart(const S: AnsiString): AnsiString;
var
  i: LongInt;
begin
  Result := S;
  for i := 1 to Length(Result) do
    if (Result[i] < #32) or (Result[i] = '|') then
      Result[i] := '?';
end;

function ReadClaims(const P: TPlayerProfile; Now: Double): TAccountClaims;
begin
  Result := ReadClaimLines(P.Claims, Now);
end;

function ReadClaimLines(const Text: AnsiString; Now: Double): TAccountClaims;
var
  Lines, F: TStringList;
  i, n: LongInt;
  Told: Boolean;
begin
  Result := nil;
  if Text = '' then
    Exit;
  Lines := TStringList.Create;
  F := TStringList.Create;
  try
    Lines.Text := Text;
    F.StrictDelimiter := True;
    F.Delimiter := '|';
    F.QuoteChar := #0;
    for i := 0 to Lines.Count - 1 do
    begin
      F.DelimitedText := Lines[i];
      { a report of 7.26.0 has seven parts: whether its player told the rest is not known, so it stays }
      if (F.Count <> 7) and (F.Count <> 9) then
        Continue;
      Told := (F.Count = 7) or (F[7] = '1');
      if UNIX_EPOCH + StrToInt64Def(F[1], 0) / DAY_SECONDS < Now - IfThen(Told, CLAIM_DAYS, CLAIM_SILENT_DAYS) then
        Continue;
      n := Length(Result);
      SetLength(Result, n + 1);
      Result[n].Key := F[0];
      Result[n].Made := UNIX_EPOCH + StrToInt64Def(F[1], 0) / DAY_SECONDS;
      Result[n].Hwid := F[2];
      Result[n].Net := F[3];
      Result[n].Hash := F[4];
      Result[n].Salt := F[5];
      Result[n].Iterations := StrToIntDef(F[6], 1);
      Result[n].Told := Told;
      Result[n].First := Result[n].Made;
      if F.Count = 9 then
        Result[n].First := UNIX_EPOCH + StrToInt64Def(F[8], 0) / DAY_SECONDS;
    end;
  finally
    F.Free;
    Lines.Free;
  end;
end;

procedure WriteClaims(var P: TPlayerProfile; const C: TAccountClaims);
begin
  P.Claims := ClaimLines(C);
end;

function ClaimLines(const C: TAccountClaims): AnsiString;
var
  i: LongInt;
begin
  Result := '';
  for i := 0 to High(C) do
    Result := Result + C[i].Key + '|' + IntToStr(Round((C[i].Made - UNIX_EPOCH) * DAY_SECONDS)) + '|' + ClaimPart(C[i].Hwid) +
      '|' + ClaimPart(C[i].Net) + '|' + C[i].Hash + '|' + C[i].Salt + '|' + IntToStr(C[i].Iterations) + '|' +
      IntToStr(Ord(C[i].Told)) + '|' + IntToStr(Round((C[i].First - UNIX_EPOCH) * DAY_SECONDS)) + #10;
end;

procedure TIdentityHost.TellAdmins(const Text: AnsiString);
begin
  WriteServer(Text);
end;

procedure TIdentityHost.BigNote(Slot: LongInt; const Text: AnsiString; Seconds: LongInt);
begin
end;

procedure TIdentityHost.AccountsJoined(FromId, IntoId: LongInt);
begin
end;

{ A code has CODE_LENGTH characters of 32 (60 bits) and its hash is keyed with the salt of the
  password: a copy of the record (Engine = mysql, a website) does not give the code away to a
  search within its lifetime. The tag marks hashes of this kind - the unkeyed hash of a code of
  5.6 is no code at all. }
function CodeHash(ProfileId: LongInt; const SaltHex, Code: AnsiString): AnsiString;
begin
  Result := CODE_HASH_TAG + BytesToHex(DigestToStr(HmacSha256(HexToBytes(SaltHex),
    IntToStr(ProfileId) + ':' + UpperCase(Trim(Code)))));
end;

function IsCodeHash(const H: AnsiString): Boolean;
begin
  Result := (Length(H) > Length(CODE_HASH_TAG)) and (Copy(H, 1, Length(CODE_HASH_TAG)) = CODE_HASH_TAG);
end;

{ a time as the tables of the website keep it: seconds since 1970, UTC; 0 = not known }
function UnixText(const Utc: Double): AnsiString;
begin
  Result := '0';
  if (Utc > UNIX_EPOCH) and (Utc < UNIX_EPOCH + 40000) then
    Result := IntToStr(Round((Utc - UNIX_EPOCH) * DAY_SECONDS));
end;

function UnixLocal(const T: Double): AnsiString;
begin
  Result := '0';
  if T > UNIX_EPOCH then
    Result := UnixText(LocalToUtc(T));
end;

{ no password, no fight, no time played with the statistics on }
function NeverFought(const P: TPlayerProfile): Boolean;
begin
  Result := (P.PassHash = '') and (P.Kills = 0) and (P.Deaths = 0) and (P.Shots = 0) and
    (P.FlagsScore = 0) and (P.FlagsGrab = 0) and (P.Wins + P.Loses + P.Draws = 0) and (P.TimePlayed < 60);
end;

{ a climb server counts neither fights nor TimePlayed: there the attempts and the seconds climbed tell that
  somebody played. The report about a lost account waits with the account it was sent from. }
function IsDisposableProfile(const P: TPlayerProfile): Boolean;
begin
  Result := NeverFought(P) and (P.ClimbAttempts = 0) and (P.ClimbFinishes = 0) and (P.ClimbSeconds < 60) and (P.ClaimOut = '');
end;

{ ---------------- manager basics ---------------- }

constructor TIdentityManager.Create(DB: TStatsDB; Cfg: PZSConfig; Host: TIdentityHost);
var
  i: LongInt;
begin
  inherited Create;
  FDB := DB;
  FCfg := Cfg;
  FHost := Host;
  FNextTag := 1000;
  for i := 1 to MAX_PLAYERS do
    ResetSlot(i);
end;

function TIdentityManager.NowT: Double;
begin
  Result := FDB.NowValue;
end;

destructor TIdentityManager.Destroy;
begin
  FDirectory.Free;
  inherited Destroy;
end;

procedure TIdentityManager.OpenDirectory(const Epoch:AnsiString);
begin
  if FDirectory=nil then FDirectory:=TAccountDirectory.Create(FCfg^);
  FDirectory.Bootstrap(FDB,Epoch);
end;

{ a waiting player asks again every 5 seconds: the console hears every reason once, again after an hour without any }
procedure TIdentityManager.DirectoryFailed(const Why: AnsiString);
begin
  if NowT - FDirectoryErrorAt > 1 / 24 then
    FDirectorySaid := '';
  FDirectoryErrorAt := NowT;
  { the reason of the try before still holds }
  if Why = DIRECTORY_WAITS then
    Exit;
  FDirectoryError := Why;
  if Pos(#10 + Why + #10, #10 + FDirectorySaid) > 0 then
    Exit;
  FDirectorySaid := FDirectorySaid + Why + #10;
  FHost.WriteServer('[ZitroStats] the shared accounts do not answer: ' + Why);
end;

function TIdentityManager.DirectoryError: AnsiString;
begin
  Result := '';
  if NowT - FDirectoryErrorAt < 1 / 1440 then
    Result := FDirectoryError;
end;

function TIdentityManager.RefreshAccount(Index:LongInt; out Auth:TAccountAuth):Boolean;
var P:PPlayerProfile; Changed,WasLocked:Boolean; Slot:LongInt;
begin
  Auth:=Default(TAccountAuth);
  if not FDB.Valid(Index) then Exit(False);
  P:=FDB.Profiles[Index];
  { an account that stands in for a Steam account has nothing to do with the one of its computer }
  if (FDirectory=nil) or IsRealSteam(P^.ActiveSteam) or IsHelper(P^) then Exit(True);
  try Auth:=FDirectory.Resolve(P^);
  except on E:Exception do begin DirectoryFailed(E.Message); Exit(False); end; end;
  Changed:=(not SameText(P^.PassHash,Auth.Hash)) or (not SameText(P^.PassSalt,Auth.Salt))
    or ((Auth.Hash<>'') and (P^.PassIter<>Auth.Iterations));
  if Changed or (P^.Email<>Auth.Email) or (P^.EmailVerified<>(Auth.Email<>'')) then begin
    FDB.BeginIdentityChange(Index);
    P^.PassHash:=Auth.Hash; P^.PassSalt:=Auth.Salt; P^.PassIter:=Auth.Iterations;
    P^.Email:=Auth.Email; P^.EmailVerified:=Auth.Email<>'';
    P^.EmailPending:=''; P^.EmailCodeHash:=''; P^.EmailCodeExpire:=0;
    P^.ResetCodeHash:=''; P^.ResetCodeExpire:=0;
    if Changed then begin
      ExpireDevices(P^); P^.PassSetTime:=SecNow;
      if Auth.Hash='' then P^.PassSetTime:=0;
    end;
    { the other server took the password off, set a new one or confirmed an address }
    if Auth.Hash='' then MailDayOver(P^) else P^.MailDue:=0;
    FDB.EndIdentityChange(Index); FDB.Touch(Index);
    if Changed then for Slot:=1 to MAX_PLAYERS do
      if Slots[Slot].InUse and (Slots[Slot].ProfileId=P^.ID) then begin
        Slots[Slot].LockSince:=NowT; Slots[Slot].NextReminder:=NowT;
        Slots[Slot].GraceActionDone:=False;
        WasLocked:=Slots[Slot].Locked;
        Bind(Slot,Index,Auth.Hash='');
        if WasLocked and not Slots[Slot].Locked then Unlocked(Slot);
      end;
  end;
  Result:=True;
end;

function TIdentityManager.SaveCredentials(Index,Slot:LongInt;const Auth:TAccountAuth;const Hash,Salt:AnsiString;
  Iterations:LongInt;const Email:AnsiString;Administrator:Boolean):Boolean;
begin
  if FDirectory=nil then Exit(True);
  try Result:=FDirectory.Change(FDB.Profiles[Index]^,Auth,Hash,Salt,Iterations,Email,Administrator);
  except on E:Exception do begin DirectoryFailed(E.Message); Result:=False; end; end;
  if not Result then begin
    if Slot>0 then Tell(Slot,'Account update unavailable or changed elsewhere. Please retry.',CLR_BAD)
    else FHost.Audit('Shared account update refused (network policy, changed account or SQL unavailable).');
  end;
end;

{ the security times of an account (locks, codes, trusted computers, the date of the password, the
  last e-mail) are kept in UTC: with Engine = mysql servers in other time zones read them too }
function TIdentityManager.SecNow: Double;
begin
  Result := LocalToUtc(FDB.NowValue);
end;

function TIdentityManager.NextTag: LongInt;
begin
  Inc(FNextTag);
  if FNextTag <= 0 then
    FNextTag := 1000;
  Result := FNextTag;
end;

procedure TIdentityManager.ResetSlot(Slot: LongInt);
begin
  WipeString(Slots[Slot].LoginPw);
  WipeString(Slots[Slot].ClaimCode);
  Finalize(Slots[Slot]);
  FillChar(Slots[Slot], SizeOf(TSlotIdentity), 0);
  Slots[Slot].CachedIndex := -1;
end;

procedure TIdentityManager.Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt);
begin
  if (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].InUse then
    FHost.Tell(Slot, Text, Color);
end;

function TIdentityManager.ProfileIndex(Slot: LongInt): LongInt;
var
  S: ^TSlotIdentity;
begin
  Result := -1;
  if (Slot < 1) or (Slot > MAX_PLAYERS) then
    Exit;
  S := @Slots[Slot];
  if not S^.InUse or (S^.ProfileId <= 0) then
    Exit;
  if (S^.CachedGen <> FDB.IndexGen) or not FDB.Valid(S^.CachedIndex) or
     (FDB.Profiles[S^.CachedIndex]^.ID <> S^.ProfileId) then
  begin
    S^.CachedIndex := FDB.IndexOfId(S^.ProfileId);
    S^.CachedGen := FDB.IndexGen;
  end;
  Result := S^.CachedIndex;
end;

function TIdentityManager.StatsIndex(Slot: LongInt): LongInt;
begin
  if (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].StatsEnabled then
    Result := ProfileIndex(Slot)
  else
    Result := -1;
end;

function TIdentityManager.SlotOfProfile(ProfileId: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := PlayedBy(ProfileId);
  if (ProfileId <= 0) or (Result > 0) then
    Exit;
  for k := 1 to MAX_PLAYERS do
    if Slots[k].InUse and (Slots[k].ProfileId = ProfileId) then
      Exit(k);
end;

function TIdentityManager.PlayedBy(ProfileId: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  if ProfileId <= 0 then
    Exit;
  for k := 1 to MAX_PLAYERS do
    if Slots[k].InUse and (Slots[k].ProfileId = ProfileId) and not Slots[k].Locked then
      Exit(k);
end;

function TIdentityManager.IsPending(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].InUse and (Slots[Slot].SteamDeadline > 0);
end;

function TIdentityManager.IsSteamSession(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].InUse and IsRealSteam(Slots[Slot].Steam);
end;

function TIdentityManager.WaitsForSteam(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].InUse and (Slots[Slot].Claim <> '') and
    (Slots[Slot].Steam = '');
end;

function TIdentityManager.MustWatch(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].InUse and Slots[Slot].SpecByLogin and
    (Slots[Slot].Locked or Slots[Slot].Watching);
end;

function TIdentityManager.OnHelper(Slot: LongInt): Boolean;
var
  Idx: LongInt;
begin
  Idx := ProfileIndex(Slot);
  Result := FDB.Valid(Idx) and IsHelper(FDB.Profiles[Idx]^);
end;

function TIdentityManager.InUseByOther(Index, Slot: LongInt): Boolean;
var
  k, Id: LongInt;
begin
  Result := False;
  if not FDB.Valid(Index) then
    Exit;
  Id := FDB.Profiles[Index]^.ID;
  for k := 1 to MAX_PLAYERS do
    if (k <> Slot) and Slots[k].InUse and ((Slots[k].ProfileId = Id) or (Slots[k].CreatedId = Id)) then
      Exit(True);
end;

{ another session plays the account with its statistics on (a locked session only waits for a
  login and may be one of several) }
function TIdentityManager.PlayedElsewhere(ProfileId, Slot: LongInt): Boolean;
var
  k: LongInt;
begin
  Result := False;
  if ProfileId <= 0 then
    Exit;
  for k := 1 to MAX_PLAYERS do
    if (k <> Slot) and Slots[k].InUse and (Slots[k].ProfileId = ProfileId) and not Slots[k].Locked then
      Exit(True);
end;

{ ---------------- resolution ---------------- }

{ The account of the computer (its hardware ID): an account without Steam whose HWID this is, or a registered one
  that trusts this computer. The ID comes from the player's game and can be copied, so it opens no account with a
  password, and a login of somebody else with a copy of that ID takes nothing away from the computer: a registered
  account that does not trust it and its network comes last. The one that was logged in to here, on this network,
  comes first - also when its trust is over (its password is asked for then): an account without a password the
  computer had before would look to its player as if everything was gone. Busy: the account is played by somebody
  else on the server. }
function TIdentityManager.HwidAccount(Slot: LongInt; out Busy: Boolean): LongInt;
var
  C: TIntArray;
  k, i, Score, Best: LongInt;
  P: PPlayerProfile;
  S: ^TSlotIdentity;
  Trusted, Taken: Boolean;
begin
  Result := -1;
  Busy := False;
  Best := 0;
  S := @Slots[Slot];
  C := FDB.IndexesOfHwid(S^.Hwid);
  for k := 0 to High(C) do
  begin
    i := C[k];
    if not FDB.Valid(i) then
      Continue;
    P := FDB.Profiles[i];
    if IsRealSteam(P^.ActiveSteam) or OthersHelper(Slot, P^) then
      Continue;
    Score := 0;
    Trusted := DeviceTrusted(P^, S^.Hwid, S^.IP);
    if IsRegistered(P^) then
    begin
      Score := Ord(SameText(P^.ActiveHWID, S^.Hwid));
      if (Score = 1) and (Trusted or LoggedInHere(P^, S^.Hwid, S^.IP)) then
        Score := 4
      else if Trusted then
        Score := 2;
    end
    else if SameText(P^.ActiveHWID, S^.Hwid) then
      { made for this very player while Steam did not answer: before every other one }
      Score := 3 + 2 * Ord((S^.Claim <> '') and SameText(SteamClaimOf(P^), S^.Claim));
    if Score = 0 then
      Continue;
    { a session that waits for the password takes the account from nobody: neither from its owner on a trusted
      computer nor from the next one who waits, and whoever waits is a spectator also while the owner plays }
    if IsRegistered(P^) then
      Taken := Trusted and PlayedElsewhere(P^.ID, Slot)
    else
      Taken := InUseByOther(i, Slot);
    if Taken then
    begin
      Busy := True;
      Continue;
    end;
    if (Score > Best) or ((Score = Best) and (P^.LastPlayedTime > FDB.Profiles[Result]^.LastPlayedTime)) then
    begin
      Result := i;
      Best := Score;
    end;
  end;
  if Result >= 0 then
    Busy := False;
end;

{ the account without a password of this computer, the one played last; -1 = none }
function TIdentityManager.OwnAccount(Slot: LongInt): LongInt;
var
  C: TIntArray;
  k: LongInt;
  P: PPlayerProfile;
begin
  Result := -1;
  C := FDB.IndexesOfHwid(Slots[Slot].Hwid);
  for k := 0 to High(C) do
  begin
    if not FDB.Valid(C[k]) then
      Continue;
    P := FDB.Profiles[C[k]];
    if IsRealSteam(P^.ActiveSteam) or IsRegistered(P^) or not SameText(P^.ActiveHWID, Slots[Slot].Hwid) or
       OthersHelper(Slot, P^) or InUseByOther(C[k], Slot) then
      Continue;
    if (Result < 0) or (P^.LastPlayedTime > FDB.Profiles[Result]^.LastPlayedTime) then
      Result := C[k];
  end;
end;

{ P stands in for the Steam account of somebody else, or of a player with Steam while this one plays without: it is not
  this player's, although it was made on this computer. An account of a first visit with Steam is the one of the
  computer as well. }
function TIdentityManager.OthersHelper(Slot: LongInt; const P: TPlayerProfile): Boolean;
begin
  Result := (P.SteamClaim <> '') and not SameText(SteamClaimOf(P), Slots[Slot].Claim) and
    (IsHelper(P) or (Slots[Slot].Claim <> ''));
end;

{ the account that stood in for the Steam account of this player before, on this computer and network, played by nobody
  now; the one played last, -1 = none }
function TIdentityManager.HelperAccount(Slot: LongInt): LongInt;
var
  C: TIntArray;
  k: LongInt;
  P: PPlayerProfile;
begin
  Result := -1;
  C := FDB.IndexesOfHwid(Slots[Slot].Hwid);
  for k := 0 to High(C) do
  begin
    if not FDB.Valid(C[k]) then
      Continue;
    P := FDB.Profiles[C[k]];
    if not IsHelper(P^) or not SameText(SteamClaimOf(P^), Slots[Slot].Claim) or IsRealSteam(P^.ActiveSteam) or
       IsRegistered(P^) or (IpPrefix(P^.ActiveIP) <> IpPrefix(Slots[Slot].IP)) or InUseByOther(C[k], Slot) then
      Continue;
    if (Result < 0) or (P^.LastPlayedTime > FDB.Profiles[Result]^.LastPlayedTime) then
      Result := C[k];
  end;
end;

{ Steam has confirmed the player: what was played here while it did not answer goes to the Steam account the session is
  on now. MadeId: the account made for this session. The others were made in earlier visits for the same SteamID
  (SteamClaim) and count from this computer and network only; one somebody protected with a password stays. True:
  something went along. }
function TIdentityManager.TakeHelpers(Slot, MadeId: LongInt): Boolean;
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  C: TIntArray;
  k, j, Id, Own: LongInt;
  Born: TDateTime;
begin
  Result := False;
  S := @Slots[Slot];
  Own := S^.ProfileId;
  C := FDB.IndexesOfHwid(S^.Hwid);
  for k := 0 to High(C) do
  begin
    if not FDB.Valid(C[k]) then
      Continue;
    P := FDB.Profiles[C[k]];
    Id := P^.ID;
    if (Id = Own) or IsRealSteam(P^.ActiveSteam) or IsRegistered(P^) or InUseByOther(C[k], Slot) then
      Continue;
    if (Id <> MadeId) and not (SameText(SteamClaimOf(P^), S^.Steam) and (IpPrefix(S^.IP) <> '') and
       (IpPrefix(P^.ActiveIP) = IpPrefix(S^.IP))) then
      Continue;
    if IsDisposableProfile(P^) and not FDB.Climb.HasAccount(Id) then
      FDB.DeleteProfile(C[k])
    else
    begin
      { this visit counts once: the Steam account has it }
      if Id = MadeId then
        for j := 0 to High(P^.OtherNames) do
          P^.OtherNames[j].LoginCount := 0;
      Born := P^.RegisterTime;
      FDB.MergeProfile(FDB.IndexOfId(Own), C[k], FCfg^.StartingPoints);
      AccountMerged(Id, Born);
      FHost.AccountsJoined(Id, Own);
      FHost.Audit(Format('account #%d: what #%d had from the time Steam did not answer went to it', [Own, Id]));
      Result := True;
    end;
    if S^.CreatedId = Id then
      S^.CreatedId := 0;
  end;
end;

{ said once a visit to a player whose Steam has not answered: which account they play on, and what becomes of it }
procedure TIdentityManager.TellSteamWaits(Slot: LongInt);
begin
  if Slots[Slot].WaitTold or not WaitsForSteam(Slot) then
    Exit;
  Slots[Slot].WaitTold := True;
  SteamSilent(Slot);
  if OnHelper(Slot) then
  begin
    Tell(Slot, 'Steam has not confirmed you yet: until it does you play on a separate account.', CLR_WARN);
    Tell(Slot, 'Points are neither won nor lost until then. The rest goes to your Steam account when Steam answers.', CLR_WARN);
  end
  else
    Tell(Slot, 'Steam has not confirmed you yet: until it does you play on the account of this computer.', CLR_WARN);
end;

{ Steam gave no answer about this player. Several of them in a row: perhaps the server has lost its connection to Steam,
  which nobody would notice otherwise. Told once, until Steam confirms somebody again. }
procedure TIdentityManager.SteamSilent(Slot: LongInt);
const
  SILENT_PLAYERS = 3;
begin
  if (FSteamSilent > 0) and SameText(FSteamSilentHwid, Slots[Slot].Hwid) then
    Exit;
  FSteamSilentHwid := Slots[Slot].Hwid;
  Inc(FSteamSilent);
  if FSteamSilent <> SILENT_PLAYERS then
    Exit;
  FHost.Audit(Format('Steam has not confirmed any of the last %d players with the Steam version: is the server connected to Steam?',
    [SILENT_PLAYERS]));
  FHost.TellAdmins(Format('Steam has not confirmed any of the last %d players. Does this server still reach Steam?', [SILENT_PLAYERS]));
end;

{ The player's game named a Steam account that plays here, and Steam has not confirmed it: they watch until it does, for
  SteamSpectatorSeconds at most, and then go to the team they picked. Steam answers nearly always within that time, and
  nobody wins anything meanwhile. /login <password> opens the account of the computer at once. After that time - Steam is
  out of reach - they may play, on the account apart. False: they may play now. }
function TIdentityManager.WatchForSteam(Slot: LongInt): Boolean;
var
  S: ^TSlotIdentity;
begin
  S := @Slots[Slot];
  if (S^.WatchEnds = 0) and (FCfg^.SteamSpectatorSeconds > 0) and
     not SameText(Trim(FCfg^.UnauthenticatedAction), 'none') then
  begin
    S^.WatchEnds := NowT + FCfg^.SteamSpectatorSeconds / DAY_SECONDS;
    Tell(Slot, 'Steam has not confirmed you yet. You watch until it does, then you go to your team at once.', CLR_WARN);
    if PasswordAccount(Slot) >= 0 then
      Tell(Slot, 'Or play on the account of this computer: /login <password>', CLR_HINT);
  end;
  Result := NowT < S^.WatchEnds;
  if not Result then
    Exit;
  Unbind(Slot, '');
  S^.Watching := True;
  S^.RetryAt := S^.WatchEnds;
  if not S^.SpecByLogin then
  begin
    S^.SpecByLogin := True;
    FHost.ForceSpectator(Slot);
  end;
end;

{ The report sent from this computer and network that no admin has decided about. About: the account it is about, -1 while
  its player has chosen none on the website (an account of theirs keeps it then, ClaimOut). Told: they told the rest
  there. }
function TIdentityManager.OpenReport(Slot: LongInt; out About: LongInt; out Told: Boolean): Boolean;
var
  Hwid, Net: AnsiString;
  k: LongInt;

  function FromHere(const Lines: AnsiString): Boolean;
  var
    C: TAccountClaims;
    j: LongInt;
  begin
    Result := False;
    if Lines = '' then
      Exit;
    C := ReadClaimLines(Lines, SecNow);
    for j := 0 to High(C) do
      if SameText(C[j].Hwid, Hwid) and (C[j].Net = Net) then
      begin
        Told := C[j].Told;
        Exit(True);
      end;
  end;

begin
  Result := False;
  About := -1;
  Told := False;
  Hwid := ClaimPart(Slots[Slot].Hwid);
  Net := ClaimPart(IpPrefix(Slots[Slot].IP));
  if Hwid = '' then
    Exit;
  for k := 0 to FDB.ProfileCount - 1 do
    if FDB.Valid(k) then
    begin
      if FromHere(FDB.Profiles[k]^.Claims) then
      begin
        About := k;
        Exit(True);
      end;
      if FromHere(FDB.Profiles[k]^.ClaimOut) then
        Result := True;
    end;
end;

procedure TIdentityManager.TellGivenBack(Slot, Index: LongInt);
begin
  if IsSteamSession(Slot) then
  begin
    Tell(Slot, 'An admin gave the account ' + FDB.Profiles[Index]^.ActiveName + ' back to you. Its stats can join this one:', CLR_GOOD);
    Tell(Slot, SitePage('account') + ' (its password is the code of your report)', CLR_GOOD);
  end
  else
    Tell(Slot, 'An admin gave the account ' + FDB.Profiles[Index]^.ActiveName +
      ' back to you: /login <the code of your report>', CLR_GOOD);
end;

{ said at the join: what became of the report this player sent. Own: the account they play on. False: there is none }
function TIdentityManager.TellReport(Slot, Own: LongInt): Boolean;
var
  Known: TIntArray;
  About, k: LongInt;
  Told: Boolean;
  Name: AnsiString;
begin
  Result := True;
  Known := PasswordAccounts(Slot);
  for k := 0 to High(Known) do
    if (Known[k] <> Own) and SameText(FDB.Profiles[Known[k]]^.ActiveHWID, Slots[Slot].Hwid) and
       (Copy(FDB.Profiles[Known[k]]^.Claims, 1, 1) = '+') then
    begin
      TellGivenBack(Slot, Known[k]);
      Exit;
    end;
  if not OpenReport(Slot, About, Told) and (ReadClaimLines(FDB.Profiles[Own]^.ClaimOut, SecNow) = nil) or (About = Own) then
    Exit(False);
  if About >= 0 then
    Name := 'the account ' + FDB.Profiles[About]^.ActiveName
  else
    Name := 'a lost account';
  if Told then
    Tell(Slot, 'Your report about ' + Name + ' waits for an admin. Until then you play on this one.', CLR_HINT)
  else
  begin
    Tell(Slot, 'Your report about ' + Name + ' is not finished: tell the admins more, with its code: ' + SitePage('stolen'),
      CLR_WARN);
    Tell(Slot, Format('It ends after %d days. The code is lost? /stolen makes a new one.', [CLAIM_SILENT_DAYS]), CLR_HINT);
  end;
end;

{ said at the join to whoever plays an account without a password on a computer that knows one with a password. No
  numbers: the password says which account /login opens. Created: the computer got a new account just now, so every
  account that knows it counts, else only those it played last. }
procedure TIdentityManager.TellOtherAccounts(Slot, Target: LongInt; Created: Boolean);
var
  Known: TIntArray;
  k: LongInt;
begin
  { what became of a report comes first }
  if TellReport(Slot, Target) or IsRegistered(FDB.Profiles[Target]^) then
    Exit;
  Known := PasswordAccounts(Slot);
  for k := 0 to High(Known) do
    if Created or SameText(FDB.Profiles[Known[k]]^.ActiveHWID, Slots[Slot].Hwid) then
    begin
      Tell(Slot, 'This computer knows an account with a password. Yours? /login <password>', CLR_HINT);
      Exit;
    end;
end;

{ The computer is new on this server, but somebody logged in to an account of the network of servers on it, from this
  network, elsewhere: that account, its password is asked for. Id: the shared account, also when it has no profile
  here yet (a new one plays it then); 0 = none. }
function TIdentityManager.SharedAccount(Slot: LongInt; out Id: Int64): LongInt;
begin
  Result := -1;
  Id := 0;
  if FDirectory = nil then
    Exit;
  try
    Result := FDirectory.OnComputer(Slots[Slot].Hwid, IpPrefix(Slots[Slot].IP), Id);
  except
    on E: Exception do
    begin
      DirectoryFailed(E.Message);
      Id := 0;
    end;
  end;
  { also when somebody plays it now or waits for its password: this player waits for the password too }
  if (Result >= 0) and IsRealSteam(FDB.Profiles[Result]^.ActiveSteam) then
  begin
    Result := -1;
    Id := 0;
  end;
end;

function TIdentityManager.CreateFor(Slot: LongInt): LongInt;
begin
  Result := FDB.CreateProfile(Slots[Slot].Name, Slots[Slot].Steam, Slots[Slot].Hwid, Slots[Slot].IP,
    FCfg^.StartingPoints);
  FDB.Profiles[Result]^.DisplayHUD := FCfg^.HudDefaultOn;
  Slots[Slot].CreatedId := FDB.Profiles[Result]^.ID;
end;

procedure TIdentityManager.MergeGhostInto(Slot, Index: LongInt);
var
  Ghost, Id: LongInt;
  Born: TDateTime;
begin
  Id := Slots[Slot].CreatedId;
  Ghost := FDB.IndexOfId(Id);
  if FDB.Valid(Ghost) and (Ghost <> Index) and FDB.Valid(Index) then
  begin
    Born := FDB.Profiles[Ghost]^.RegisterTime;
    FDB.MergeProfile(Index, Ghost, FCfg^.StartingPoints);
    Slots[Slot].CreatedId := 0;
    AccountMerged(Id, Born);
    FHost.AccountsJoined(Id, FDB.Profiles[Index]^.ID);
  end;
end;

procedure TIdentityManager.FinalizeSlot(Slot: LongInt);
var
  S: ^TSlotIdentity;
  Target, Made, About: LongInt;
  Busy, Created, Told: Boolean;
  P: PPlayerProfile;
  A:TAccountAuth;
  Shared: Int64;
begin
  S := @Slots[Slot];
  S^.SteamDeadline := 0;
  S^.RetryAt := 0;
  S^.ClaimCheck := 0;
  S^.Watching := False;
  if IsRealSteam(S^.Steam) then
  begin
    Made := S^.CreatedId;
    Target := FDB.IndexOfSteam(S^.Steam);
    if FDB.Valid(Target) and InUseByOther(Target, Slot) then
    begin
      Unbind(Slot, 'This Steam account is already playing here - statistics are off until it leaves.');
      S^.RetryAt := NowT + 5 / DAY_SECONDS;
      Exit;
    end;
    if not FDB.Valid(Target) then
      Target := CreateFor(Slot);
    Bind(Slot, Target, True);
    if TakeHelpers(Slot, Made) then
      Tell(Slot, 'Steam has confirmed you: what you played meanwhile is on your Steam account now.', CLR_GOOD)
    else if S^.WaitTold or (S^.WatchEnds > 0) then
      Tell(Slot, 'Steam has confirmed you: you play on your Steam account now.', CLR_GOOD);
    { the account of the computer asked for a password while Steam was late: its player is no spectator any more }
    BackToGame(Slot);
    TellReport(Slot, Target);
    Exit;
  end;
  if S^.Hwid = '' then
  begin
    Unbind(Slot, 'Your game sent no computer ID - statistics are off for this session.');
    Exit;
  end;
  { The player's game named a Steam account that plays here, and Steam has not confirmed it: neither that account nor the
    one of the computer (a brother's, or their own from before Steam), but one apart that counts until Steam answers. }
  if (S^.Claim <> '') and FDB.Valid(FDB.IndexOfSteam(S^.Claim)) then
  begin
    if WatchForSteam(Slot) then
      Exit;
    Target := HelperAccount(Slot);
    if not FDB.Valid(Target) then
    begin
      { an account made a moment ago, before the game named the player, will do }
      Target := FDB.IndexOfId(S^.CreatedId);
      if not FDB.Valid(Target) or IsRegistered(FDB.Profiles[Target]^) then
        Target := CreateFor(Slot);
      FDB.Profiles[Target]^.SteamClaim := HELPER_MARK + S^.Claim;
      FDB.Touch(Target);
      FDB.RefreshRanks(Target);
    end;
    Bind(Slot, Target, True);
    TellSteamWaits(Slot);
    BackToGame(Slot);
    Exit;
  end;
  Target := HwidAccount(Slot, Busy);
  { the owner logged out on another server of the network }
  if FDB.Valid(Target) and IsRegistered(FDB.Profiles[Target]^) and SharedLogout(Slot, Target) then
    Target := HwidAccount(Slot, Busy);
  if Busy then
  begin
    Unbind(Slot, 'The account of this computer is already playing here - statistics are off until it leaves.');
    S^.RetryAt := NowT + 5 / DAY_SECONDS;
    Exit;
  end;
  Shared := 0;
  { a report from here waits: the player has an account of their own until an admin decides }
  if FDB.Valid(Target) and IsRegistered(FDB.Profiles[Target]^) and
     not DeviceTrusted(FDB.Profiles[Target]^, S^.Hwid, S^.IP) and OpenReport(Slot, About, Told) then
    Target := OwnAccount(Slot)
  else if not FDB.Valid(Target) and (Length(PasswordAccounts(Slot)) = 0) then
    Target := SharedAccount(Slot, Shared);
  Created := not FDB.Valid(Target);
  if Created then
  begin
    Target := CreateFor(Slot);
    if Shared <> 0 then
      try
        FDirectory.Adopt(FDB.Profiles[Target]^, Shared);
      except
        on E: Exception do
          DirectoryFailed(E.Message);
      end
    else
      { a first visit with Steam, which has not answered: the account goes along when it does }
      FDB.Profiles[Target]^.SteamClaim := S^.Claim;
  end;
  P := FDB.Profiles[Target];
  { played without Steam: the account of this computer, whoever it was made for }
  if (S^.Claim = '') and (P^.SteamClaim <> '') then
  begin
    P^.SteamClaim := '';
    FDB.Touch(Target);
  end;
  if not RefreshAccount(Target,A) then begin
    Unbind(Slot,'The account database does not answer: your statistics are off now and start by themselves.');
    S^.SteamDeadline:=NowT+5/DAY_SECONDS;
    Exit;
  end;
  S^.NextDirectoryCheck:=MonoMs+10000;
  Bind(Slot, Target, not IsRegistered(P^) or DeviceTrusted(P^, S^.Hwid, S^.IP));
  TellSteamWaits(Slot);
  TellOtherAccounts(Slot, Target, Created);
  if not S^.Locked then
    BackToGame(Slot);
end;

procedure TIdentityManager.Unbind(Slot: LongInt; const Why: AnsiString);
var
  S: ^TSlotIdentity;
  OldId: LongInt;
begin
  S := @Slots[Slot];
  OldId := S^.ProfileId;
  S^.ProfileId := 0;
  S^.CachedIndex := -1;
  S^.StatsEnabled := False;
  S^.Locked := False;
  if OldId <> 0 then
    FHost.SessionProfileChanged(Slot, OldId, 0);
  { said once, not at every new try }
  if (Why <> '') and (Why <> S^.OffWhy) then
    Tell(Slot, Why, CLR_WARN);
  S^.OffWhy := Why;
end;

procedure TIdentityManager.Bind(Slot, Index: LongInt; Authenticated: Boolean);
var
  S: ^TSlotIdentity;
  OldId: LongInt;
  WasLocked: Boolean;
begin
  S := @Slots[Slot];
  OldId := S^.ProfileId;
  WasLocked := S^.Locked;
  S^.ProfileId := FDB.Profiles[Index]^.ID;
  S^.CachedIndex := Index;
  S^.CachedGen := FDB.IndexGen;
  S^.Locked := IsRegistered(FDB.Profiles[Index]^) and not Authenticated;
  S^.Watching := False;
  S^.StatsEnabled := not S^.Locked;
  if S^.Locked then
  begin
    if OldId <> S^.ProfileId then
    begin
      S^.LockSince := NowT;
      S^.NextReminder := NowT;
      S^.GraceActionDone := False;
    end;
  end
  else
  begin
    UpdateIdentity(Slot, Index);
    if WasLocked or (OldId <> S^.ProfileId) then
    begin
      S^.NextMailHint := NowT + MAIL_HINT_DELAY / DAY_SECONDS;
      S^.NextHint := NowT + ACCOUNT_HINT_DELAY / DAY_SECONDS;
      S^.Hints := 0;
    end;
  end;
  if OldId <> S^.ProfileId then
    FHost.SessionProfileChanged(Slot, OldId, S^.ProfileId);
  { a locked account reads the request to log in instead (Tick) }
  if (S^.OffWhy <> '') and S^.StatsEnabled then
    Tell(Slot, 'Your statistics are on again.', CLR_GOOD);
  S^.OffWhy := '';
  S^.RetryAt := 0;
  NotePlace(Slot, Index);
end;

{ Where an account without Steam is played from: one row for each network and computer of it, with the visits and with
  the joins that waited for a password. The admins who check a report (/stolen) read there whether the network of the
  player is one of the account's, and whether its password was set from somewhere else. The network without its last
  number and a part of a hash of the computer's ID are all it holds. }
procedure TIdentityManager.NotePlace(Slot, Index: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  Mark: LongInt;
  Row: AnsiString;
begin
  S := @Slots[Slot];
  P := FDB.Profiles[Index];
  Mark := P^.ID * 2 + Ord(S^.Locked);
  if (S^.PlaceNoted = Mark) or (FCfg^.AccountPlacesDays <= 0) or not ReportsOn or IsRealSteam(P^.ActiveSteam) or
     IsHelper(P^) or (S^.Hwid = '') then
    Exit;
  S^.PlaceNoted := Mark;
  { first_seen and last_seen are those of the joins let in (of the first try while none was); the order of the columns
    counts: MySQL works from the left with the values it has already changed }
  Row := 'INSERT INTO zs_account_places(server_id,profile_id,net,computer,first_seen,last_seen,visits,refused,last_refused) VALUES(' +
    IntToStr(FCfg^.MySQLServerID) + ',' + IntToStr(P^.ID) + ',' + MyStr(Copy(IpPrefix(S^.IP), 1, 48)) +
    ',UNHEX(' + MyStr(ClaimKey(S^.Hwid)) + '),UNIX_TIMESTAMP(),UNIX_TIMESTAMP(),' + IntToStr(Ord(not S^.Locked)) + ',' +
    IntToStr(Ord(S^.Locked)) + ',' + BoolToStr(S^.Locked, 'UNIX_TIMESTAMP()', '0') + ') ON DUPLICATE KEY UPDATE ' +
    'first_seen=IF(visits=0 AND VALUES(visits)>0,VALUES(first_seen),first_seen),last_seen=IF(VALUES(visits)>0,VALUES(last_seen),last_seen),' +
    'last_refused=GREATEST(last_refused,VALUES(last_refused)),visits=visits+VALUES(visits),refused=refused+VALUES(refused)';
  if FPlacesMade then
    SubmitSql(0, 0, 0, 0, [Row])
  else
    SubmitSql(0, 0, 0, 0, [PLACES_TABLE, Row]);
end;

{ once a day: the places older than AccountPlacesDays go, a report nobody decided about for CLAIM_DAYS ends, and one whose
  player never told the rest on the website after CLAIM_SILENT_DAYS (the game forgets its code then, ReadClaims); the
  ended ones go after AccountPlacesDays, a year at least }
procedure TIdentityManager.CleanPlaces;
var
  Here: AnsiString;
begin
  if (FPlacesDay = Trunc(NowT)) or not ReportsOn then
    Exit;
  FPlacesDay := Trunc(NowT);
  Here := ' WHERE server_id=' + IntToStr(FCfg^.MySQLServerID);
  SubmitSql(0, 0, 0, 0, [PLACES_TABLE, REPORTS_TABLE, 'DELETE FROM zs_account_places' + Here + ' AND GREATEST(last_seen,last_refused)<=UNIX_TIMESTAMP()-' +
    IntToStr(Int64(FCfg^.AccountPlacesDays) * 86400),
    'UPDATE zs_web_account_reports SET state=''closed''' + Here + ' AND state=''open'' AND created<UNIX_TIMESTAMP()-' +
    'IF(details IS NULL,' + IntToStr(CLAIM_SILENT_DAYS * 86400) + ',' + IntToStr(CLAIM_DAYS * 86400) + ')',
    'DELETE FROM zs_web_account_reports' + Here + ' AND state<>''open'' AND created<UNIX_TIMESTAMP()-' +
    IntToStr(Int64(Max(365, FCfg^.AccountPlacesDays)) * 86400)]);
end;

function TIdentityManager.ReportsOn: Boolean;
begin
  Result := FCfg^.AccountReports and FCfg^.MySQLEnabled and FCfg^.MySQLWebsiteTables;
end;

function TIdentityManager.SubmitSql(Slot, ProfileId, Op, Tag: LongInt; const Sqls: array of AnsiString): Boolean;
var
  Job: TServiceJob;
  i: LongInt;
begin
  Job := NewServiceJob(svSql);
  Job.Slot := Slot;
  Job.ProfileId := ProfileId;
  Job.Op := Op;
  Job.Tag := Tag;
  SetLength(Job.Sqls, Length(Sqls));
  for i := 0 to High(Sqls) do
    Job.Sqls[i] := Sqls[i];
  Result := FHost.SubmitJob(Job);
end;

procedure TIdentityManager.UpdateIdentity(Slot, Index: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  NewVisit: Boolean;
begin
  S := @Slots[Slot];
  P := FDB.Profiles[Index];
  NewVisit := (P^.ID <> S^.CreatedId) and ((P^.LastPlayedTime <= 0) or
    ((NowT - P^.LastPlayedTime) * 1440 >= Max(1, FCfg^.VisitCooldownMinutes)));
  if (P^.ActiveIP <> '') and (IpPrefix(P^.ActiveIP) <> IpPrefix(S^.IP)) then
    P^.NetSince := SecNow;
  { a Steam account keeps the HWID and IP of the last session only as information }
  FDB.SetActiveIdentity(Index, S^.Name, S^.Hwid, S^.IP);
  FDB.NoteName(Index, S^.Name, NewVisit, 0, 0, FCfg^.NameHistoryLimit);
  S^.NewVisit := S^.NewVisit or NewVisit or (P^.ID = S^.CreatedId);
  P^.LastPlayedTime := NowT;
  FDB.Touch(Index);
end;

{ ---------------- session events ---------------- }

procedure TIdentityManager.Join(Slot: LongInt; const Name, Steam, Hwid, IP: AnsiString; Human: Boolean);
var
  S: ^TSlotIdentity;
begin
  if (Slot < 1) or (Slot > MAX_PLAYERS) then
    Exit;
  if Slots[Slot].InUse then
    Leave(Slot);
  ResetSlot(Slot);
  S := @Slots[Slot];
  Inc(FSerial);
  S^.Serial := FSerial;
  S^.InUse := True;
  S^.Human := Human;
  S^.Name := Copy(Trim(Name), 1, 24);
  S^.Steam := NormalizeSteam(Steam);
  S^.Hwid := Copy(Trim(Hwid), 1, MAX_STRING_LEN - 1);
  S^.IP := Copy(Trim(IP), 1, MAX_STRING_LEN - 1);
  S^.JoinTime := NowT;
  if not Human then
    Exit;
  { a SteamID given at the join is one Steam has confirmed (a restored database: the players stay); main.pas gives none }
  if (S^.Steam <> '') or (FCfg^.SteamAuthWaitSeconds <= 0) then
    FinalizeSlot(Slot)
  else
    S^.SteamDeadline := NowT + FCfg^.SteamAuthWaitSeconds / DAY_SECONDS;
end;

procedure TIdentityManager.SteamAuth(Slot: LongInt; const Steam: AnsiString);
var
  N: AnsiString;
begin
  if (Slot < 1) or (Slot > MAX_PLAYERS) or not Slots[Slot].InUse or not Slots[Slot].Human then
    Exit;
  N := NormalizeSteam(Steam);
  if N = '' then
  begin
    SteamAuthFailed(Slot);
    Exit;
  end;
  FSteamSilent := 0;
  if SameText(N, Slots[Slot].Steam) and (Slots[Slot].SteamDeadline = 0) and (Slots[Slot].ProfileId > 0) then
    Exit;
  Slots[Slot].Steam := N;
  FinalizeSlot(Slot);
end;

{ Steam refused the player: no need to wait any longer. The server kicks them itself in the same moment. }
procedure TIdentityManager.SteamAuthFailed(Slot: LongInt);
begin
  if IsPending(Slot) and Slots[Slot].Human then
    FinalizeSlot(Slot);
end;

{ The server gives the SteamID to its scripts as soon as the player's game names it, before Steam has answered: a claim,
  no proof. Steam answers within a second as a rule, so the wait for it starts here. }
procedure TIdentityManager.SteamNamed(Slot: LongInt; const Steam: AnsiString; There: Boolean);
var
  S: ^TSlotIdentity;
  N: AnsiString;
  Theirs, Idx: LongInt;
  Until_: Double;
begin
  if (Slot < 1) or (Slot > MAX_PLAYERS) or not Slots[Slot].InUse or not Slots[Slot].Human then
    Exit;
  S := @Slots[Slot];
  N := NormalizeSteam(Steam);
  if (N = '') or (S^.Steam <> '') or SameText(N, S^.Claim) then
    Exit;
  Theirs := FDB.IndexOfSteam(N);
  { the script started again under a player Steam confirmed before (it answers once a visit): the account was played from
    this very address until now }
  if There and FDB.Valid(Theirs) and (S^.IP <> '') and SameText(FDB.Profiles[Theirs]^.ActiveIP, S^.IP) and
     (NowT - FDB.Profiles[Theirs]^.LastPlayedTime < STEAM_THERE_DAYS) then
  begin
    SteamAuth(Slot, N);
    Exit;
  end;
  S^.Claim := N;
  Until_ := NowT + Max(2, FCfg^.SteamAuthWaitSeconds) / DAY_SECONDS;
  if S^.SteamDeadline > 0 then
  begin
    S^.SteamDeadline := Until_;
    Exit;
  end;
  { named after the wait: the account is chosen again unless Steam answers by then (Tick) }
  S^.ClaimCheck := Until_;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Theirs) and FDB.Valid(Idx) and (S^.ProfileId = S^.CreatedId) and not IsRegistered(FDB.Profiles[Idx]^) then
  begin
    FDB.Profiles[Idx]^.SteamClaim := N;
    FDB.Touch(Idx);
  end;
end;

procedure TIdentityManager.Leave(Slot: LongInt);
var
  Idx, Ghost: LongInt;
begin
  if (Slot < 1) or (Slot > MAX_PLAYERS) or not Slots[Slot].InUse then
    Exit;
  Idx := ProfileIndex(Slot);
  if FDB.Valid(Idx) and Slots[Slot].StatsEnabled then
  begin
    FDB.Profiles[Idx]^.LastPlayedTime := NowT;
    FDB.Touch(Idx);
  end;
  { nothing worth keeping from an account created for this short visit: neither a fight nor an attempt at a climb
    map (IsDisposableProfile), no time and no run there (HasAccount) }
  Ghost := FDB.IndexOfId(Slots[Slot].CreatedId);
  if FDB.Valid(Ghost) and IsDisposableProfile(FDB.Profiles[Ghost]^) and not FDB.Climb.HasAccount(FDB.Profiles[Ghost]^.ID) then
    FDB.DeleteProfile(Ghost);
  ResetSlot(Slot);
end;

procedure TIdentityManager.Tick;
var
  Slot: LongInt;
  S: ^TSlotIdentity;
  Act: AnsiString;
  Idx, Grace: LongInt;
  LockEnd: Double;
  A:TAccountAuth;
begin
  MailSweep;
  CleanPlaces;
  Act := LowerCase(Trim(FCfg^.UnauthenticatedAction));
  Grace := FCfg^.LoginGraceSeconds;
  { who is kicked the moment he joins could never type his password }
  if (Act = 'kick') and (Grace <= 0) then
    Grace := 60;
  for Slot := 1 to MAX_PLAYERS do
  begin
    S := @Slots[Slot];
    if not S^.InUse or not S^.Human then
      Continue;
    if S^.SteamDeadline > 0 then
    begin
      if NowT < S^.SteamDeadline then
        Continue;
      FinalizeSlot(Slot);
    end
    else if ((S^.ProfileId > 0) and (ProfileIndex(Slot) < 0)) or ((S^.RetryAt > 0) and (NowT >= S^.RetryAt)) then
      FinalizeSlot(Slot) { the account was removed while the player was online, or a busy one may be free by now }
    else if (S^.ClaimCheck > 0) and (NowT >= S^.ClaimCheck) then
    begin
      S^.ClaimCheck := 0;
      Idx := ProfileIndex(Slot);
      { whoever opened an account with its password keeps it for this visit }
      if WaitsForSteam(Slot) then
        if FDB.Valid(FDB.IndexOfSteam(S^.Claim)) and
           not (FDB.Valid(Idx) and IsRegistered(FDB.Profiles[Idx]^) and not S^.Locked) then
          FinalizeSlot(Slot)
        else
          TellSteamWaits(Slot);
    end;
    if (FDirectory<>nil) and (S^.ProfileId>0) and not IsRealSteam(S^.Steam) and
      (MonoMs>=S^.NextDirectoryCheck) then begin
      S^.NextDirectoryCheck:=MonoMs+10000;
      RefreshAccount(ProfileIndex(Slot),A);
    end;
    if (S^.CodeLeft > 0) and (NowT >= S^.NextCode) then
      ShowCode(Slot);
    MailHint(Slot);
    AccountHint(Slot);
    if not S^.Locked then
      Continue;
    Idx := ProfileIndex(Slot);
    if (FCfg^.LoginReminderSeconds > 0) and (NowT >= S^.NextReminder) and FDB.Valid(Idx) then
    begin
      Tell(Slot, Format('The account of this computer (%s) has a password.', [FDB.Profiles[Idx]^.ActiveName]), CLR_WARN);
      if Act = 'spectator' then
        Tell(Slot, 'Log in: /login <password> - until then you are a spectator.', CLR_WARN)
      else
        Tell(Slot, 'Log in: /login <password> - stats are not saved until then.', CLR_WARN);
      if Copy(FDB.Profiles[Idx]^.Claims, 1, 1) = '+' then
        Tell(Slot, 'An admin gave this account back: its password is the code of the report about it.', CLR_GOOD)
      else
        case S^.Reminders mod 4 of
          0: Tell(Slot, 'You never set one? /stolen tells the admins of it, and you play on.', CLR_HINT);
          1: if FCfg^.MailEnabled and FDB.Profiles[Idx]^.EmailVerified then
               Tell(Slot, 'Forgot it? /forgotpass sends a code to the e-mail address of the account.', CLR_HINT);
          2: if S^.Claim = '' then
               Tell(Slot, 'Somebody else plays here too? The free Steam version gives everybody an account of their own.',
                 CLR_HINT);
        end;
      Inc(S^.Reminders);
      S^.NextReminder := NowT + FCfg^.LoginReminderSeconds / DAY_SECONDS;
    end;
    { a player who cannot log in because of somebody else's wrong passwords is neither moved nor
      kicked: the countdown starts again when the lock ends }
    if not S^.GraceActionDone and (NowT - S^.LockSince >= Grace / DAY_SECONDS) and
       FDB.Valid(Idx) and (S^.LoginFails < Max(1, FCfg^.LoginMaxAttempts)) then
    begin
      LockEnd := LoginLockEnd(Slot, Idx);
      if LockEnd > SecNow then
        S^.LockSince := NowT + (LockEnd - SecNow);
    end;
    if not S^.GraceActionDone and (NowT - S^.LockSince >= Grace / DAY_SECONDS) then
    begin
      S^.GraceActionDone := True;
      if Act = 'spectator' then
      begin
        S^.SpecByLogin := True;
        if Grace > 0 then
          Tell(Slot, 'Spectators until you log in: /login <password>', CLR_WARN);
        FHost.ForceSpectator(Slot);
      end
      else if Act = 'kick' then
        FHost.KickPlayer(Slot, 'Log in to use this registered account');
    end;
  end;
end;

{ ---------------- account helpers ---------------- }

{ the owner logged in on this computer. It is known to the account from now on, so its password can be typed there; for
  TrustedDeviceDays it is trusted as well and no password is needed, unless the server or the owner wants one every time }
procedure TIdentityManager.AddTrustedDevice(Index: LongInt; const Hwid, IP: AnsiString);
var
  P: PPlayerProfile;
  k, j, n, Oldest: LongInt;
  Prefix: AnsiString;

  { a computer listed for several networks (its address changes) loses the oldest of them first, before a computer of
    the owner is forgotten }
  function Again(Entry: LongInt): Boolean;
  var
    m: LongInt;
  begin
    Result := False;
    for m := 0 to High(P^.TrustedDevices) do
      if (m <> Entry) and SameText(P^.TrustedDevices[m].HWID, P^.TrustedDevices[Entry].HWID) and
         (P^.TrustedDevices[m].LastUsed >= P^.TrustedDevices[Entry].LastUsed) then
        Exit(True);
  end;

begin
  if (Hwid = '') or not FDB.Valid(Index) then
    Exit;
  P := FDB.Profiles[Index];
  Prefix := IpPrefix(IP);
  FDB.BeginIdentityChange(Index);
  for k := High(P^.TrustedDevices) downto 0 do
    if SameText(P^.TrustedDevices[k].HWID, Hwid) and (P^.TrustedDevices[k].IPPrefix = Prefix) then
    begin
      for j := k to High(P^.TrustedDevices) - 1 do
        P^.TrustedDevices[j] := P^.TrustedDevices[j + 1];
      SetLength(P^.TrustedDevices, Length(P^.TrustedDevices) - 1);
    end;
  if Length(P^.TrustedDevices) >= MAX_TRUSTED_DEVICES then
  begin
    Oldest := 0;
    for k := 1 to High(P^.TrustedDevices) do
      if (Again(k) and not Again(Oldest)) or ((Again(k) = Again(Oldest)) and
         (P^.TrustedDevices[k].LastUsed < P^.TrustedDevices[Oldest].LastUsed)) then
        Oldest := k;
    for j := Oldest to High(P^.TrustedDevices) - 1 do
      P^.TrustedDevices[j] := P^.TrustedDevices[j + 1];
    SetLength(P^.TrustedDevices, Length(P^.TrustedDevices) - 1);
  end;
  n := Length(P^.TrustedDevices);
  SetLength(P^.TrustedDevices, n + 1);
  P^.TrustedDevices[n].HWID := Hwid;
  P^.TrustedDevices[n].IPPrefix := Prefix;
  P^.TrustedDevices[n].Expire := 0;
  if FCfg^.TrustedDevicesEnabled and (FCfg^.TrustedDeviceDays > 0) and not P^.NoTrustedDevices then
    P^.TrustedDevices[n].Expire := SecNow + FCfg^.TrustedDeviceDays;
  P^.TrustedDevices[n].LastUsed := SecNow;
  FDB.EndIdentityChange(Index);
  FDB.Touch(Index);
  if FDirectory <> nil then
    try
      FDirectory.NoteComputer(P^, Hwid, Prefix);
    except
      on E: Exception do
        DirectoryFailed(E.Message);
    end;
end;

{ trusts no computer any more; KeepHwid (if given) is trusted again right away }
procedure TIdentityManager.DropTrustedDevices(Index: LongInt; const KeepHwid, KeepIP: AnsiString);
begin
  if not FDB.Valid(Index) then
    Exit;
  FDB.BeginIdentityChange(Index);
  ExpireDevices(FDB.Profiles[Index]^);
  FDB.EndIdentityChange(Index);
  if KeepHwid <> '' then
    AddTrustedDevice(Index, KeepHwid, KeepIP);
  FDB.Touch(Index);
end;

{ /logout, /account untrust: this computer is not one of the account's any more, so whoever has an account of their own on it -
  the friend the player logged in at - gets that one at the next join. The other computers stay known. }
procedure TIdentityManager.ForgetComputer(Index: LongInt; const Hwid: AnsiString);
var
  P: PPlayerProfile;
  k, n: LongInt;
begin
  P := FDB.Profiles[Index];
  FDB.BeginIdentityChange(Index);
  P^.TrustedDevices := Copy(P^.TrustedDevices);
  n := 0;
  for k := 0 to High(P^.TrustedDevices) do
    if not SameText(P^.TrustedDevices[k].HWID, Hwid) then
    begin
      P^.TrustedDevices[n] := P^.TrustedDevices[k];
      Inc(n);
    end;
  SetLength(P^.TrustedDevices, n);
  FDB.EndIdentityChange(Index);
  FDB.Touch(Index);
  if FDirectory <> nil then
    try
      FDirectory.ForgetComputer(Hwid);
    except
      on E: Exception do
        DirectoryFailed(E.Message);
    end;
end;

{ the other servers of the network ask for the password again too (Hwid '' = on every computer); Ask as in
  TAccountDirectory.NoteLogout }
procedure TIdentityManager.ShareLogout(Index: LongInt; const Hwid: AnsiString; Ask: LongInt);
begin
  if FDirectory = nil then
    Exit;
  try
    FDirectory.NoteLogout(FDB.Profiles[Index]^, Hwid, Ask);
  except
    on E: Exception do
      DirectoryFailed(E.Message);
  end;
end;

{ What the owner of account Index asked for on another server (/logout, /account untrust, /account trust on|off) since
  this computer was trusted here is done here too. True: it changed the trust. }
function TIdentityManager.SharedLogout(Slot, Index: LongInt): Boolean;
const
  { the servers count their own seconds, the database counts the logouts }
  SLACK = 2;
var
  P: PPlayerProfile;
  Here, All, Since: Int64;
  Ask, k, n: LongInt;
  Off: Boolean;
begin
  Result := False;
  if FDirectory = nil then
    Exit;
  P := FDB.Profiles[Index];
  try
    FDirectory.Logouts(P^, Slots[Slot].Hwid, Here, All, Ask);
  except
    on E: Exception do
    begin
      DirectoryFailed(E.Message);
      Exit;
    end;
  end;
  Off := P^.NoTrustedDevices;
  if Ask in [1, 2] then
    Off := Ask = 1;
  if (Here = 0) and (All = 0) and (Off = P^.NoTrustedDevices) then
    Exit;
  FDB.BeginIdentityChange(Index);
  Result := Off <> P^.NoTrustedDevices;
  P^.NoTrustedDevices := Off;
  P^.TrustedDevices := Copy(P^.TrustedDevices);
  n := 0;
  for k := 0 to High(P^.TrustedDevices) do
  begin
    Since := Round((P^.TrustedDevices[k].LastUsed - UNIX_EPOCH) * DAY_SECONDS) + SLACK;
    if SameText(P^.TrustedDevices[k].HWID, Slots[Slot].Hwid) and (Since < Here) then
    begin
      Result := True;
      Continue;
    end;
    P^.TrustedDevices[n] := P^.TrustedDevices[k];
    if (Since < All) and (P^.TrustedDevices[n].Expire > 0) then
    begin
      P^.TrustedDevices[n].Expire := 0;
      Result := True;
    end;
    Inc(n);
  end;
  SetLength(P^.TrustedDevices, n);
  FDB.EndIdentityChange(Index);
  if Result then
    FDB.Touch(Index);
end;

function TIdentityManager.DeviceTrusted(const P: TPlayerProfile; const Hwid, IP: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  if (Hwid = '') or not FCfg^.TrustedDevicesEnabled or P.NoTrustedDevices then
    Exit;
  { a computer trusted before the password was set or changed is not trusted any more (LastUsed is
    the moment it was added; every new password keeps only the current computer, added with the
    same time), whatever a merge of the database brings back }
  for k := 0 to High(P.TrustedDevices) do
    if SameText(P.TrustedDevices[k].HWID, Hwid) and (P.TrustedDevices[k].Expire >= SecNow) and
       (P.TrustedDevices[k].LastUsed >= P.PassSetTime) and
       (not FCfg^.TrustDeviceSameIP or (P.TrustedDevices[k].IPPrefix = IpPrefix(IP))) then
      Exit(True);
end;

{ the owner logged in to P on this computer and this network once, however long ago }
function TIdentityManager.LoggedInHere(const P: TPlayerProfile; const Hwid, IP: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to High(P.TrustedDevices) do
    if SameText(P.TrustedDevices[k].HWID, Hwid) and (P.TrustedDevices[k].IPPrefix = IpPrefix(IP)) then
      Exit(True);
end;

{ P is played on this computer or was logged in to there once: it is no new one for the account }
function TIdentityManager.KnowsComputer(const P: TPlayerProfile; const Hwid: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := (Hwid <> '') and SameText(P.ActiveHWID, Hwid);
  for k := 0 to High(P.TrustedDevices) do
    Result := Result or ((Hwid <> '') and SameText(P.TrustedDevices[k].HWID, Hwid));
end;

{ An account comes to a computer it does not know with the code of an e-mail, once in NewComputerDays: an account that
  wanders from computer to computer leaves an empty one behind on each of them. The computers it knows do not count. }
function TIdentityManager.MovedTooSoon(const P: TPlayerProfile; const Hwid: AnsiString; out Msg: AnsiString): Boolean;
begin
  Msg := '';
  Result := (FCfg^.NewComputerDays > 0) and (P.MovedAt > 0) and (SecNow < P.MovedAt + FCfg^.NewComputerDays) and
    not KnowsComputer(P, Hwid);
  if Result then
    Msg := Format('This account came to a new computer on %s. The next new one can have it from %s, or an admin gives it: ' +
      '/stolen', [FormatDateTime('dd.mm.yyyy', UtcToLocal(P.MovedAt)), FormatDateTime('dd.mm.yyyy hh:nn',
      UtcToLocal(P.MovedAt + FCfg^.NewComputerDays))]);
end;

{ a computer of the account itself: the one it was last played on, or one it trusts (on any network) }
function TIdentityManager.OwnComputer(const P: TPlayerProfile; const Hwid: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  if Hwid = '' then
    Exit;
  if SameText(P.ActiveHWID, Hwid) then
    Exit(True);
  for k := 0 to High(P.TrustedDevices) do
    if SameText(P.TrustedDevices[k].HWID, Hwid) and (P.TrustedDevices[k].Expire >= SecNow) and
       (P.TrustedDevices[k].LastUsed >= P.PassSetTime) then
      Exit(True);
end;

{ The sources wrong passwords on account P are counted for, each on its own: the computer and the
  network of the session. A computer of the account itself counts as itself on this network only,
  so neither somebody else in the same network nor a copy of its HWID elsewhere locks the owner. }
function TIdentityManager.SourceKeys(Slot: LongInt; const P: TPlayerProfile): TStringArray;
var
  S: ^TSlotIdentity;
  Net: AnsiString;
  n: LongInt;
begin
  S := @Slots[Slot];
  Net := IpPrefix(S^.IP);
  Result := nil;
  SetLength(Result, 2);
  n := 0;
  if OwnComputer(P, S^.Hwid) then
  begin
    Result[0] := 'P' + UpperCase(S^.Hwid) + '|' + Net;
    n := 1;
  end
  else
  begin
    if S^.Hwid <> '' then
    begin
      Result[n] := 'H' + UpperCase(S^.Hwid);
      Inc(n);
    end;
    if Net <> '' then
    begin
      Result[n] := 'N' + Net;
      Inc(n);
    end;
  end;
  if n = 0 then
  begin
    Result[0] := 'X';
    n := 1;
  end;
  SetLength(Result, n);
end;

{ the record of a source on an account, -1 when there is none (Add: a new one); records nobody
  needs any more go first, and the table never holds more than a few thousand }
function TIdentityManager.FailRecord(ProfileId: LongInt; const Key: AnsiString; Add: Boolean): LongInt;
var
  k, n, Oldest: LongInt;
  Window: Double;
begin
  for k := 0 to High(FFails) do
    if (FFails[k].ProfileId = ProfileId) and (FFails[k].Key = Key) then
      Exit(k);
  Result := -1;
  if not Add then
    Exit;
  Window := Max(Max(1, FCfg^.LoginLockMinutes), Max(1, FCfg^.MailCodeMinutes)) / 1440;
  n := 0;
  for k := 0 to High(FFails) do
    if (FFails[k].LockUntil > SecNow) or (SecNow - FFails[k].Since <= Window) then
    begin
      FFails[n] := FFails[k];
      Inc(n);
    end;
  SetLength(FFails, n);
  if n >= MAX_FAIL_RECORDS then
  begin
    Oldest := 0;
    for k := 1 to High(FFails) do
      if FFails[k].Since < FFails[Oldest].Since then
        Oldest := k;
    FFails[Oldest] := FFails[High(FFails)];
    SetLength(FFails, High(FFails));
  end;
  Result := Length(FFails);
  SetLength(FFails, Result + 1);
  FFails[Result].ProfileId := ProfileId;
  FFails[Result].Key := Key;
  FFails[Result].Count := 0;
  FFails[Result].Since := SecNow;
  FFails[Result].LockUntil := 0;
end;

{ the end (UTC) of what stops this session from trying a password on the account at Index: a lock
  of its own source, or the lock of the whole account after many wrong passwords from everywhere;
  a time that has passed means no lock. The lock of the whole account does not stop the computer
  the account last played on after a login, on the network (/24) it played from: wrong passwords
  of others do not lock the owner out. A copy of that HWID on another network does not pass, and
  its own failures still lock its own source. }
function TIdentityManager.LoginLockEnd(Slot, Index: LongInt): Double;
var
  P: PPlayerProfile;
  S: ^TSlotIdentity;
  Keys: TStringArray;
  Net: AnsiString;
  i, k: LongInt;
begin
  P := FDB.Profiles[Index];
  S := @Slots[Slot];
  Net := IpPrefix(S^.IP);
  if (S^.Hwid <> '') and SameText(P^.ActiveHWID, S^.Hwid) and (Net <> '') and (Net = IpPrefix(P^.ActiveIP)) then
    Result := 0
  else
    Result := P^.LoginLockUntil;
  Keys := SourceKeys(Slot, P^);
  for i := 0 to High(Keys) do
  begin
    k := FailRecord(P^.ID, Keys[i], False);
    if (k >= 0) and (FFails[k].LockUntil > Result) then
      Result := FFails[k].LockUntil;
  end;
end;

{ minutes until this session may try a password on the account at Index again (0 = now) }
function TIdentityManager.LoginLockMinutes(Slot, Index: LongInt): LongInt;
var
  LockEnd: Double;
begin
  LockEnd := LoginLockEnd(Slot, Index);
  if LockEnd > SecNow then
    Result := Trunc((LockEnd - SecNow) * 1440) + 1
  else
    Result := 0;
end;

procedure TIdentityManager.PasswordLimits(out MinLen, MaxLen: LongInt);
begin
  MinLen := Max(4, FCfg^.MinPasswordLength);
  MaxLen := Min(20, Max(MinLen, FCfg^.MaxPasswordLength));
end;

{ the website checks the same for a password set there (lib/player_password.php), all but the lengths }
function TIdentityManager.ValidPassword(const Pw, Name: AnsiString; out Msg: AnsiString): Boolean;
var
  MinLen, MaxLen, i: LongInt;
  AllSame: Boolean;
begin
  Result := False;
  PasswordLimits(MinLen, MaxLen);
  if (Length(Pw) < MinLen) or (Length(Pw) > MaxLen) then
  begin
    Msg := Format('The password must have %d-%d characters.', [MinLen, MaxLen]);
    Exit;
  end;
  if not IsPrintableNoSpace(Pw) then
  begin
    Msg := 'Use letters, digits and symbols only (no spaces, no accents).';
    Exit;
  end;
  if SameText(Pw, Name) then
  begin
    Msg := 'The password cannot be your name.';
    Exit;
  end;
  AllSame := True;
  for i := 2 to Length(Pw) do
    if Pw[i] <> Pw[1] then
      AllSame := False;
  for i := 0 to High(COMMON_PASSWORDS) do
    if LowerCase(Pw) = COMMON_PASSWORDS[i] then
      AllSame := True;
  if AllSame then
  begin
    Msg := 'This password is too easy to guess.';
    Exit;
  end;
  Result := True;
end;

function TIdentityManager.AuthThrottled(Slot: LongInt): Boolean;
var
  S: ^TSlotIdentity;
begin
  S := @Slots[Slot];
  Result := True;
  if S^.PendingTag <> 0 then
  begin
    Tell(Slot, 'Please wait, your previous request is still running.', CLR_WARN);
    Exit;
  end;
  if NowT < S^.NextAuthAt then
  begin
    Tell(Slot, 'Please wait a moment before trying again.', CLR_WARN);
    Exit;
  end;
  S^.NextAuthAt := NowT + 2 / DAY_SECONDS;
  Result := False;
end;

{ Iter: the rounds of Pw; Iter2 those of Pw2 (0 = Iter) }
function TIdentityManager.SubmitHash(Slot, Op, ProfileId: LongInt; const Pw, Salt: AnsiString; Iter: LongInt;
  const Pw2, Salt2: AnsiString; Iter2: LongInt): Boolean;
var
  Job: TServiceJob;
  A:TAccountAuth; Idx:LongInt; BeforeHash,BeforeSalt,BeforeEmail:AnsiString;
begin
  if (FDirectory<>nil) and (Slot>0) then begin
    Idx:=FDB.IndexOfId(ProfileId);
    if not FDB.Valid(Idx) then Exit(False);
    BeforeHash:=FDB.Profiles[Idx]^.PassHash; BeforeSalt:=FDB.Profiles[Idx]^.PassSalt;
    BeforeEmail:=FDB.Profiles[Idx]^.Email;
    if not RefreshAccount(Idx,A) or (BeforeHash<>FDB.Profiles[Idx]^.PassHash) or
       (BeforeSalt<>FDB.Profiles[Idx]^.PassSalt) or (BeforeEmail<>FDB.Profiles[Idx]^.Email) then begin
      Tell(Slot,'Could not confirm the current account. Retry the command.',CLR_WARN);
      Exit(False);
    end;
    Slots[Slot].PendingAccount:=A;
  end;
  Job := NewServiceJob(svHash);
  Job.Tag := NextTag;
  Job.Slot := Slot;
  Job.ProfileId := ProfileId;
  Job.Op := Op;
  Job.Password := Pw;
  Job.Salt := Salt;
  Job.Password2 := Pw2;
  Job.Salt2 := Salt2;
  Job.Iterations := Max(1, Iter);
  if Iter2 > 0 then
    Job.Iterations2 := Iter2;
  Result := FHost.SubmitJob(Job);
  if (Slot >= 1) and (Slot <= MAX_PLAYERS) then
  begin
    if Result then
      Slots[Slot].PendingTag := Job.Tag
    else
      Tell(Slot, 'The server is busy, please try again in a few seconds.', CLR_WARN);
  end;
  WipeString(Job.Password);
  WipeString(Job.Password2);
end;

{ the numbers of the accounts without Steam called so now, for the admins: names are free, many may have one }
function TIdentityManager.NumbersOf(const Name: AnsiString): AnsiString;
const
  SHOWN = 5;
var
  k, n: LongInt;
begin
  Result := '';
  n := 0;
  for k := 0 to FDB.ProfileCount - 1 do
    if FDB.Valid(k) and SameText(FDB.Profiles[k]^.ActiveName, Name) and not IsRealSteam(FDB.Profiles[k]^.ActiveSteam) and
       not IsHelper(FDB.Profiles[k]^) then
    begin
      Inc(n);
      if n <= SHOWN then
        Result := Result + ' #' + IntToStr(FDB.Profiles[k]^.ID);
    end;
  if n > SHOWN then
    Result := Result + Format(' and %d more', [n - SHOWN]);
  if n = 0 then
    Result := ' nobody without Steam is called so now';
  Result := ' (' + Trim(Result) + ')';
end;

{ the accounts with a password this computer knows (it plays them, or logged in to them once), the one played last
  first }
function TIdentityManager.PasswordAccounts(Slot: LongInt): TIntArray;
var
  C: TIntArray;
  k, j, n: LongInt;
  New: Boolean;
begin
  Result := nil;
  C := FDB.IndexesOfHwid(Slots[Slot].Hwid);
  for k := 0 to High(C) do
  begin
    if not FDB.Valid(C[k]) or not IsRegistered(FDB.Profiles[C[k]]^) or IsRealSteam(FDB.Profiles[C[k]]^.ActiveSteam) then
      Continue;
    New := True;
    for j := 0 to High(Result) do
      New := New and (Result[j] <> C[k]);
    if not New then
      Continue;
    n := Length(Result);
    SetLength(Result, n + 1);
    while (n > 0) and (FDB.Profiles[Result[n - 1]]^.LastPlayedTime < FDB.Profiles[C[k]]^.LastPlayedTime) do
    begin
      Result[n] := Result[n - 1];
      Dec(n);
    end;
    Result[n] := C[k];
  end;
end;

{ the one of them played last; -1 when this computer has none }
function TIdentityManager.PasswordAccount(Slot: LongInt): LongInt;
var
  C: TIntArray;
begin
  Result := -1;
  C := PasswordAccounts(Slot);
  if Length(C) > 0 then
    Result := C[0];
end;

{ ---------------- a password needs a confirmed e-mail address ---------------- }

{ [Accounts] PasswordWithoutEmailDays counts only where a player can add an address }
function TIdentityManager.MailRule: Boolean;
begin
  Result := FCfg^.MailEnabled and (FCfg^.PasswordWithoutEmailDays > 0);
end;

{ 'in 23 days (28.01.2027)' }
function TIdentityManager.MailDayText(const P: TPlayerProfile): AnsiString;
var
  n: LongInt;
begin
  n := Ceil(P.MailDue - SecNow);
  if n <= 1 then
    Result := 'within a day'
  else
    Result := Format('in %d days', [n]);
  Result := Result + ' (' + FormatDateTime('dd.mm.yyyy', UtcToLocal(P.MailDue)) + ')';
end;

{ The day the password of Index goes, set when it is first seen without an address; with shared accounts it is the
  same on every server. A confirmed address or another registration ends it, /changepass does not start it again. A
  day that passed MAIL_DUE_LATE days ago was kept by nobody, so the time starts again: no password goes on the first
  start after a long pause, or the moment the rule is turned on. False: the shared accounts do not answer. }
function TIdentityManager.TakeMailDue(Index: LongInt; const A: TAccountAuth): Boolean;
const
  UNIX_START = 25569;
var
  P: PPlayerProfile;
  Fresh, Oldest, Due: Double;
begin
  P := FDB.Profiles[Index];
  Fresh := SecNow + FCfg^.PasswordWithoutEmailDays;
  Oldest := SecNow - MAIL_DUE_LATE;
  Due := P^.MailDue;
  if (FDirectory <> nil) and (A.Id <> 0) then
  begin
    try
      Due := FDirectory.MailDue(A.Id, Round((Fresh - UNIX_START) * DAY_SECONDS),
        Round((Oldest - UNIX_START) * DAY_SECONDS)) / DAY_SECONDS + UNIX_START;
    except
      on E: Exception do
      begin
        DirectoryFailed(E.Message);
        Exit(False);
      end;
    end;
  end
  else if Due < Oldest then
    Due := Fresh;
  if Abs(Due - P^.MailDue) > 1 / DAY_SECONDS then
  begin
    P^.MailDue := Due;
    FDB.Touch(Index);
  end;
  Result := True;
end;

{ the password is gone: on its day or later it went for want of an address, and the player hears that once }
procedure TIdentityManager.MailDayOver(var P: TPlayerProfile);
begin
  if P.MailDue > 0 then
    if SecNow >= P.MailDue then
      P.MailDue := -SecNow
    else
      P.MailDue := 0;
end;

procedure TIdentityManager.MailHintLater(Slot: LongInt);
begin
  Slots[Slot].NextMailHint := 0;
  if FCfg^.EmailReminderMinutes > 0 then
    Slots[Slot].NextMailHint := NowT + FCfg^.EmailReminderMinutes / 1440;
end;

{ A player who is logged in and whose password has no confirmed address hears of it soon after the join and then every
  EmailReminderMinutes; one whose password went for want of an address hears that once. }
procedure TIdentityManager.MailHint(Slot: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  A: TAccountAuth;
  Idx: LongInt;
begin
  S := @Slots[Slot];
  if (S^.NextMailHint <= 0) or (NowT < S^.NextMailHint) or S^.Locked or not FCfg^.MailEnabled then
    Exit;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) then
    Exit;
  P := FDB.Profiles[Idx];
  MailHintLater(Slot);
  if not IsRegistered(P^) then
  begin
    S^.NextMailHint := 0;
    if P^.MailDue >= 0 then
      Exit;
    Tell(Slot, 'The password of this account was removed on ' +
      FormatDateTime('dd.mm.yyyy', UtcToLocal(-P^.MailDue)) + ': it had no confirmed e-mail address.', CLR_WARN);
    Tell(Slot, 'Protect it again: /register <password> <password>, then /setemail <address>', CLR_HINT);
    P^.MailDue := 0;
    FDB.Touch(Idx);
    Exit;
  end;
  if not NeedsEmail(P^) then
  begin
    S^.NextMailHint := 0;
    Exit;
  end;
  if MailRule then
  begin
    if (P^.MailDue <= 0) and (not RefreshAccount(Idx, A) or S^.Locked or not NeedsEmail(P^) or
       not TakeMailDue(Idx, A)) then
      Exit;
    Tell(Slot, 'Your password has no confirmed e-mail address: it is removed ' + MailDayText(P^) + '.', CLR_WARN);
  end
  else
    Tell(Slot, 'Your password has no confirmed e-mail address: a forgotten one cannot be recovered.', CLR_WARN);
  if (P^.EmailPending <> '') and (P^.EmailCodeHash <> '') and (P^.EmailCodeExpire >= SecNow) then
    Tell(Slot, 'Confirm ' + MaskEmail(P^.EmailPending) + ': /verifyemail <the code from the e-mail>', CLR_HINT)
  else
    Tell(Slot, 'Add one now: /setemail <address>, then /verifyemail <the code from the e-mail>', CLR_HINT);
end;

{ ---------------- quiet words about the account ---------------- }

{ the address of a page of the website for a line in the game }
function TIdentityManager.SitePage(const Page: AnsiString): AnsiString;
begin
  Result := FCfg^.WebsiteUrl;
  while (Result <> '') and (Result[Length(Result)] = '/') do
    SetLength(Result, Length(Result) - 1);
  if Result = '' then
    Result := 'the website of this server'
  else
    Result := Result + '/?p=' + Page;
end;

procedure TIdentityManager.AccountHintLater(Slot: LongInt);
begin
  Slots[Slot].NextHint := 0;
  if FCfg^.AccountHintMinutes > 0 then
    Slots[Slot].NextHint := NowT + FCfg^.AccountHintMinutes / 1440;
end;

{ Now and then, to the player only and never why:
    - without a password: how to set one, and that the free Steam version needs none - in the welcome, then one of the two
      every AccountHintMinutes;
    - with a password: the Steam version, on every SteamHintVisits-th visit;
    - with Steam, on a computer with an account from before it: how its statistics come along, on the first two visits
      and on every SteamHintVisits-th. }
procedure TIdentityManager.AccountHint(Slot: LongInt);
var
  S: ^TSlotIdentity;
  P, Old: PPlayerProfile;
  C: TIntArray;
  Idx, k, Visits: LongInt;
  Site, Turn: Boolean;
begin
  S := @Slots[Slot];
  if (S^.NextHint <= 0) or (NowT < S^.NextHint) or S^.Locked then
    Exit;
  S^.NextHint := 0;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) or WaitsForSteam(Slot) then
    Exit;
  P := FDB.Profiles[Idx];
  Inc(S^.Hints);
  Visits := 0;
  for k := 0 to High(P^.OtherNames) do
    Inc(Visits, P^.OtherNames[k].LoginCount);
  Turn := S^.NewVisit and (FCfg^.SteamHintVisits > 0) and (Visits mod FCfg^.SteamHintVisits = 0);
  { the website moves an account without Steam to the Steam account of its player }
  Site := FCfg^.MySQLEnabled and FCfg^.MySQLWebsiteTables and (FCfg^.WebsiteUrl <> '');
  if IsRealSteam(P^.ActiveSteam) then
  begin
    if not Site or not (Turn or (S^.NewVisit and (FCfg^.SteamHintVisits > 0) and (Visits <= 2))) then
      Exit;
    Old := nil;
    C := FDB.IndexesOfHwid(S^.Hwid);
    for k := 0 to High(C) do
      if FDB.Valid(C[k]) and not IsRealSteam(FDB.Profiles[C[k]]^.ActiveSteam) and not IsHelper(FDB.Profiles[C[k]]^) and
         SameText(FDB.Profiles[C[k]]^.ActiveHWID, S^.Hwid) and
         (FDB.Profiles[C[k]]^.TimePlayed + FDB.Profiles[C[k]]^.ClimbSeconds >= WORTH_MOVING_SECONDS) and
         ((Old = nil) or (FDB.Profiles[C[k]]^.LastPlayedTime > Old^.LastPlayedTime)) then
        Old := FDB.Profiles[C[k]];
    if Old = nil then
      Exit;
    Tell(Slot, 'This computer also has an account without Steam: ' + Old^.ActiveName + '. Yours? Its stats can join this one:',
      CLR_HINT);
    { its owner confirms the move with an e-mail to the address of that account (lib/profile_links.php of the website) }
    if not FCfg^.MailEnabled then
      Tell(Slot, 'ask an admin of the server.', CLR_HINT)
    else if not IsRegistered(Old^) then
      Tell(Slot, 'type /register and /setemail there once, in the game without Steam, then go to ' + SitePage('account'), CLR_HINT)
    else if not Old^.EmailVerified then
      Tell(Slot, 'type /setemail there once, in the game without Steam, then go to ' + SitePage('account'), CLR_HINT)
    else
      Tell(Slot, SitePage('account') + ' (with its password and a confirmation by e-mail)', CLR_HINT);
    Exit;
  end;
  if IsRegistered(P^) then
  begin
    if not Turn then
      Exit;
    Tell(Slot, 'Soldat is free on Steam too: your account needs no password there.', CLR_HINT);
    if Site then
      Tell(Slot, 'Your stats go along: ' + SitePage('account'), CLR_HINT);
    Exit;
  end;
  AccountHintLater(Slot);
  { the welcome has just said both }
  if (S^.Hints = 1) and FCfg^.WelcomeEnabled then
    Exit;
  if S^.Hints mod 2 = 0 then
    Tell(Slot, 'Your account has no password. Protect your stats: /register <password> <password>', CLR_HINT)
  else
    Tell(Slot, 'Soldat is free on Steam too: Steam protects your stats there, without a password.', CLR_HINT);
end;

{ "login <password>" without its slash is a line everybody on the server has read. It goes no further, and its player hears
  how it is typed. }
function TIdentityManager.PasswordInChat(Slot: LongInt; const Text: AnsiString): Boolean;
var
  W: TStringArray;
  Cmd: AnsiString;
  First, n: LongInt;
begin
  Result := False;
  if (Slot < 1) or (Slot > MAX_PLAYERS) or not Slots[Slot].InUse or IsSteamSession(Slot) then
    Exit;
  W := SplitWords(Text, 8);
  if Length(W) < 2 then
    Exit;
  First := 0;
  Cmd := LowerCase(W[0]);
  while (Cmd <> '') and not (Cmd[1] in ['a'..'z']) do
    Delete(Cmd, 1, 1);
  if Cmd = '' then
  begin
    First := 1;
    Cmd := LowerCase(W[1]);
  end;
  { "login please" and "register your account" are talk: too short for a password, not typed twice }
  n := High(W) - First;
  if (Cmd = 'login') or (Cmd = 'removemypass') then
    Result := (n = 1) and (Length(W[High(W)]) >= Max(4, FCfg^.MinPasswordLength)) and (LowerCase(W[High(W)]) <> 'please')
  else if Cmd = 'register' then
    Result := (n = 2) and (W[High(W)] = W[High(W) - 1])
  else if (Cmd = 'changepass') or (Cmd = 'resetpass') then
    Result := (n >= 2) and (n <= 3);
  if not Result then
    Exit;
  Tell(Slot, 'Everybody on the server could read that. A command begins with a slash: /' + Cmd, CLR_BAD);
  Tell(Slot, 'If it was your real password, change it now: /changepass <old> <new> <new>', CLR_BAD);
end;

{ Once a minute: a password that was never confirmed with an address goes on its day, on every server of a shared
  account; the account stays with all its statistics and goes by its computer again. Each of them is asked for in the
  shared accounts first - the address may be confirmed on another server. }
procedure TIdentityManager.MailSweep;
var
  k, i, Asked: LongInt;
  P: PPlayerProfile;
  A: TAccountAuth;
begin
  if NowT < FNextMailSweep then
    Exit;
  FNextMailSweep := NowT + MAIL_SWEEP_SECONDS / DAY_SECONDS;
  if not MailRule then
    Exit;
  Asked := 0;
  for k := 0 to FDB.ProfileCount - 1 do
  begin
    if not FDB.Valid(k) or not NeedsEmail(FDB.Profiles[k]^) or (FDB.Profiles[k]^.MailDue > SecNow) then
      Continue;
    Inc(Asked);
    if Asked > MAIL_SWEEP_MAX then
      Exit;
    P := FDB.Profiles[k];
    if not RefreshAccount(k, A) then
      Exit;
    if not NeedsEmail(P^) then
      Continue;
    if not TakeMailDue(k, A) then
      Exit;
    if P^.MailDue > SecNow then
      Continue;
    if not SaveCredentials(k, 0, A, '', '', 0, '') then
      Continue;
    ClearPassword(k);
    P^.MailDue := -SecNow;
    FDB.Touch(k);
    FHost.Audit(Format('account #%d (%s): password removed, no e-mail address was confirmed', [P^.ID, P^.ActiveName]));
    for i := 1 to MAX_PLAYERS do
      if Slots[i].InUse and (Slots[i].ProfileId = P^.ID) then
        Slots[i].NextMailHint := NowT;
  end;
end;

{ the password and everything that goes with it: the account goes by its computer again }
procedure TIdentityManager.ClearPassword(Index: LongInt);
var
  P: PPlayerProfile;
  k: LongInt;
begin
  P := FDB.Profiles[Index];
  FDB.BeginIdentityChange(Index);
  P^.PassHash := '';
  P^.PassSalt := '';
  P^.PassIter := 0;
  P^.PassSetTime := 0;
  P^.Email := '';
  P^.EmailVerified := False;
  P^.EmailPending := '';
  P^.EmailCodeHash := '';
  P^.EmailCodeExpire := 0;
  P^.ResetCodeHash := '';
  P^.ResetCodeExpire := 0;
  P^.LoginFailCount := 0;
  P^.LoginLockUntil := 0;
  P^.TrustedDevices := nil;
  P^.MailDue := 0;
  FDB.EndIdentityChange(Index);
  FDB.Touch(Index);
  for k := 1 to MAX_PLAYERS do
    if Slots[k].InUse and (Slots[k].ProfileId = P^.ID) and Slots[k].Locked then
    begin
      Bind(k, Index, True);
      Unlocked(k);
    end;
end;

function TIdentityManager.MailAllowed(Slot, Index: LongInt; out Msg: AnsiString): Boolean;
var
  P: PPlayerProfile;
  Today, WaitMin: LongInt;
begin
  Result := False;
  P := FDB.Profiles[Index];
  Today := DayKey(NowT);
  if P^.MailDayKey <> Today then
  begin
    P^.MailDayKey := Today;
    P^.MailSentToday := 0;
  end;
  if P^.MailSentToday >= Max(1, FCfg^.MailMaxPerDay) then
  begin
    Msg := 'The e-mail limit for today is reached. Try again tomorrow.';
    Exit;
  end;
  if (P^.MailLastSent > 0) and ((SecNow - P^.MailLastSent) * 1440 < FCfg^.MailMinIntervalMinutes) then
  begin
    WaitMin := Trunc(FCfg^.MailMinIntervalMinutes - (SecNow - P^.MailLastSent) * 1440) + 1;
    Msg := Format('Please wait %d min before requesting another e-mail.', [WaitMin]);
    Exit;
  end;
  Result := MailsLeft(Slot, Msg);
end;

{ the limits of the account are not enough: an account is easy to make. The server sends at most
  MaxPerDayServer a day, and one computer or network asks for at most MaxPerDaySource }
function TIdentityManager.MailsLeft(Slot: LongInt; out Msg: AnsiString): Boolean;
begin
  Result := False;
  MailNewDay;
  if FMailToday >= Max(1, FCfg^.MailMaxPerDayServer) then
  begin
    Msg := 'The server has sent all its e-mails for today. Try again tomorrow.';
    Exit;
  end;
  if MailsFromSource(Slot, False) >= Max(1, FCfg^.MailMaxPerDaySource) then
  begin
    Msg := 'Too many e-mails were asked for from your computer today. Try again tomorrow.';
    Exit;
  end;
  Result := True;
end;

{ the e-mails asked for today from the computer and from the network of a session, the larger of
  the two; Add counts one more for both }
function TIdentityManager.MailsFromSource(Slot: LongInt; Add: Boolean): LongInt;
begin
  Result := FromSource(Slot, '', Add);
end;

function TIdentityManager.FromSource(Slot: LongInt; const Tag: AnsiString; Add: Boolean): LongInt;
var
  Keys: array[0..1] of AnsiString;
  i, k, n: LongInt;
begin
  Result := 0;
  Keys[0] := '';
  Keys[1] := '';
  if Slots[Slot].Hwid <> '' then
    Keys[0] := Tag + 'H' + UpperCase(Slots[Slot].Hwid);
  if IpPrefix(Slots[Slot].IP) <> '' then
    Keys[1] := Tag + 'N' + IpPrefix(Slots[Slot].IP);
  for i := 0 to 1 do
  begin
    if Keys[i] = '' then
      Continue;
    k := -1;
    for n := 0 to High(FMailSources) do
      if FMailSources[n].Key = Keys[i] then
      begin
        k := n;
        Break;
      end;
    if (k < 0) and Add then
    begin
      k := Length(FMailSources);
      SetLength(FMailSources, k + 1);
      FMailSources[k].Key := Keys[i];
      FMailSources[k].Count := 0;
    end;
    if k < 0 then
      Continue;
    if Add then
      Inc(FMailSources[k].Count);
    Result := Max(Result, FMailSources[k].Count);
  end;
end;

{ False when the service queue refused the mail: nothing was sent and nothing counts against the
  limits of the account }
function TIdentityManager.SendCodeMail(Slot, Index, Op: LongInt; const Address, Code: AnsiString): Boolean;
var
  P: PPlayerProfile;
  Job: TServiceJob;
  Server: AnsiString;
begin
  P := FDB.Profiles[Index];
  Server := CpToUtf8(FCfg^.MailServerName, FCfg^.SourceCodepage);
  Job := NewServiceJob(svMail);
  Job.Tag := NextTag;
  Job.Slot := Slot;
  Job.ProfileId := P^.ID;
  Job.Op := Op;
  Job.MailTo := Address;
  { Method = website - the website writes the e-mail from these values (its templates and language) }
  Job.MailData := '{"account":' + IntToStr(P^.ID) + ',"server":' + JsonStr(Server) + ',"code":' + JsonStr(Code) +
    ',"minutes":' + IntToStr(Max(1, FCfg^.MailCodeMinutes)) + '}';
  if Op = AUTH_MAIL_VERIFY then
  begin
    Job.MailKind := 'verify';
    Job.Subject := Server + ': your e-mail verification code';
    { no name of a player in the text: anybody can choose any name (the account number is enough) }
    Job.Body := 'Hello,' + LineEnding + LineEnding +
      'someone (hopefully you) added this address to account #' + IntToStr(P^.ID) + ' on the Soldat server ' +
      Server + '. The verification code is:' + LineEnding + LineEnding +
      '    ' + Code + LineEnding + LineEnding +
      'Type in the game: /verifyemail ' + Code + LineEnding +
      'The code is valid for ' + IntToStr(Max(1, FCfg^.MailCodeMinutes)) + ' minutes.' + LineEnding + LineEnding +
      'With a verified address you can get back into the account with /forgotpass.' + LineEnding +
      'If you did not ask for this, ignore this message: the address is not added without the code.' + LineEnding;
  end
  else
  begin
    Job.MailKind := 'reset';
    Job.Subject := Server + ': your password reset code';
    Job.Body := 'Hello,' + LineEnding + LineEnding +
      'someone asked to reset the password of account #' + IntToStr(P^.ID) + ' on the Soldat server ' +
      Server + '. The reset code is:' + LineEnding + LineEnding +
      '    ' + Code + LineEnding + LineEnding +
      'Type in the game: /resetpass ' + Code + ' <new password> <new password>' + LineEnding +
      'The code is valid for ' + IntToStr(Max(1, FCfg^.MailCodeMinutes)) + ' minutes.' + LineEnding + LineEnding +
      'If you did not ask for this, your account is safe: the password stays as it is. Ignore this message.' +
      LineEnding;
  end;
  Result := FHost.SubmitJob(Job);
  WipeString(Job.MailData);
  WipeString(Job.Body);
  if not Result then
  begin
    Tell(Slot, 'The server is busy, please try again later.', CLR_WARN);
    Exit;
  end;
  Slots[Slot].MailTag := Job.Tag;
  P^.MailLastSent := SecNow;
  Inc(P^.MailSentToday);
  FDB.Touch(Index);
  Inc(FMailToday);
  MailsFromSource(Slot, True);
  if FMailToday = Max(1, FCfg^.MailMaxPerDayServer) then
    FHost.Audit(Format('mail: the limit of the server for today is reached ([Mail] MaxPerDayServer = %d)',
      [FMailToday]));
end;

{ a new day: the counts of the e-mails of the day start again (codes, their sources, the security notices) }
procedure TIdentityManager.MailNewDay;
var
  Today: LongInt;
begin
  Today := DayKey(NowT);
  if FMailDay = Today then
    Exit;
  FMailDay := Today;
  FMailToday := 0;
  FMailSources := nil;
  FNoticeToday := 0;
  FNoticeAccounts := nil;
end;

procedure TIdentityManager.SendNoticeMail(Index: LongInt; const Kind, Address, IP, Extra: AnsiString);
const
  { the notices of one account a day: the first ones of an attack reach the owner; more of them would only let a
    player flood its own address }
  NOTICE_ACCOUNT_DAY = 5;
var
  P: PPlayerProfile;
  Job: TServiceJob;
  Server, What, Net, Acc, Hidden: AnsiString;
  k, n: LongInt;
begin
  if not FCfg^.MailEnabled or not FCfg^.MailSecurityNotices or not FDB.Valid(Index) or
     not IsValidEmail(Address) then
    Exit;
  P := FDB.Profiles[Index];
  { limits of their own, counted apart from the codes (an alternating /changepass must not use up the e-mails
    /setemail and /forgotpass need): NOTICE_ACCOUNT_DAY a day for one account, MaxPerDayServer a day on the server.
    A notice a limit stops is written to audit.log, once a day for each account and for the server. }
  MailNewDay;
  k := -1;
  for n := 0 to High(FNoticeAccounts) do
    if FNoticeAccounts[n].Key = '#' + IntToStr(P^.ID) then
    begin
      k := n;
      Break;
    end;
  if k < 0 then
  begin
    k := Length(FNoticeAccounts);
    SetLength(FNoticeAccounts, k + 1);
    FNoticeAccounts[k].Key := '#' + IntToStr(P^.ID);
    FNoticeAccounts[k].Count := 0;
  end;
  if FNoticeAccounts[k].Count >= NOTICE_ACCOUNT_DAY then
  begin
    if FNoticeAccounts[k].Count = NOTICE_ACCOUNT_DAY then
      FHost.Audit(Format('mail: account #%d had %d security notices today; the next ones today are not sent (%s)',
        [P^.ID, NOTICE_ACCOUNT_DAY, Kind]));
    Inc(FNoticeAccounts[k].Count);
    Exit;
  end;
  if FNoticeToday >= Max(1, FCfg^.MailMaxPerDayServer) then
  begin
    if FNoticeToday = Max(1, FCfg^.MailMaxPerDayServer) then
      FHost.Audit(Format('mail: the server sent %d security notices today ([Mail] MaxPerDayServer); the next ones ' +
        'today are not sent (%s for account #%d)', [FNoticeToday, Kind, P^.ID]));
    Inc(FNoticeToday);
    Exit;
  end;
  Server := CpToUtf8(FCfg^.MailServerName, FCfg^.SourceCodepage);
  { the network only (the last part of the address hidden): enough to recognise one's own connection }
  Net := IpPrefix(IP);
  if Net <> '' then
    if Pos(':', Net) > 0 then
      Net := Net + ':*'
    else
      Net := Net + '.*';
  Acc := '#' + IntToStr(P^.ID);
  if Kind = 'pass_changed' then
    What := 'The password of account ' + Acc + ' was changed.'
  else if Kind = 'pass_reset' then
    What := 'The password of account ' + Acc + ' was reset with a code sent to this address.'
  else if Kind = 'pass_admin' then
    What := 'An admin of the server set a new password for account ' + Acc + '.'
  else if Kind = 'pass_removed' then
    What := 'The password of account ' + Acc + ' was removed, and this recovery address with it: the account is ' +
      'no longer protected.'
  else if Kind = 'mail_changed' then
    What := 'The recovery address of account ' + Acc + ' was changed to ' + MaskEmail(Extra) +
      '. This address no longer recovers the account.'
  else if Kind = 'mail_removed' then
    What := 'An admin of the server removed the password and the recovery address of account ' + Acc + '.'
  else
    Exit;
  Job := NewServiceJob(svMail);
  Job.Tag := 0;   { nobody waits in the game for the answer }
  Job.ProfileId := P^.ID;
  Job.MailTo := Address;
  Job.MailKind := Kind;
  Hidden := '';
  if Extra <> '' then
    Hidden := MaskEmail(Extra);
  Job.MailData := '{"account":' + IntToStr(P^.ID) + ',"server":' + JsonStr(Server) + ',"net":' + JsonStr(Net) +
    ',"new":' + JsonStr(Hidden) + '}';
  Job.Subject := Server + ': security notice for account ' + Acc;
  Job.Body := 'Hello,' + LineEnding + LineEnding + What + LineEnding + 'Server: ' + Server + LineEnding;
  if Net <> '' then
    Job.Body := Job.Body + 'From the network: ' + Net + LineEnding;
  Job.Body := Job.Body + LineEnding + 'If this was you, there is nothing to do.' + LineEnding;
  { this address still recovers the account after a new password, not after the address itself went }
  if (Kind = 'pass_changed') or (Kind = 'pass_reset') or (Kind = 'pass_admin') then
    Job.Body := Job.Body + 'If not, get the account back in the game with /forgotpass ' + Address +
      ' and tell an admin of the server.' + LineEnding
  else
    Job.Body := Job.Body + 'If not, tell an admin of the server at once: only an admin can give the account back now.' +
      LineEnding;
  if FHost.SubmitJob(Job) then
  begin
    Inc(FNoticeToday);
    Inc(FNoticeAccounts[k].Count);
  end;
end;

{ a player parked on the spectators for the login goes back to the game, to the team the balance wants }
procedure TIdentityManager.BackToGame(Slot: LongInt);
begin
  if not Slots[Slot].SpecByLogin then
    Exit;
  Slots[Slot].SpecByLogin := False;
  if FCfg^.LoginReturnToGame then
    FHost.ReturnToGame(Slot);
end;

{ the password of the account a waiting player is on was taken off (/zs_unregister, here or on another server) }
procedure TIdentityManager.Unlocked(Slot: LongInt);
begin
  Tell(Slot, 'This account has no password any more: your stats are saved.', CLR_GOOD);
  BackToGame(Slot);
end;

{ A player who reported the account of this computer (/stolen) plays on one of their own until an admin decides: what
  they play counts, and it goes along when the account comes back (LoginSucceeded). Whoever took an account over with
  a copy of the computer's ID stops nobody from playing this way. }
procedure TIdentityManager.PlayOwn(Slot: LongInt);
var
  Own: LongInt;
  A: TAccountAuth;
begin
  Own := OwnAccount(Slot);
  if Own < 0 then
    Own := CreateFor(Slot);
  RefreshAccount(Own, A);
  if IsRegistered(FDB.Profiles[Own]^) then
    Exit;
  Bind(Slot, Own, True);
  Tell(Slot, 'Until they decide you play on an account of your own: it counts, and goes along when yours comes back.', CLR_GOOD);
  BackToGame(Slot);
end;

{ the code of the player's report, in the middle of the screen and in the console: a line of the console is gone after
  the next seven, and the welcome of the new account brings as many }
procedure TIdentityManager.ShowCode(Slot: LongInt);
const
  SECONDS = 20;
var
  S: ^TSlotIdentity;
begin
  S := @Slots[Slot];
  Dec(S^.CodeLeft);
  S^.NextCode := NowT + SECONDS / DAY_SECONDS;
  FHost.BigNote(Slot, 'Code of your report: ' + S^.ClaimCode, SECONDS);
  Tell(Slot, 'The code of your report: ' + S^.ClaimCode + '  - write it down now.', CLR_GOOD);
  if S^.CodeLeft > 0 then
    Exit;
  Tell(Slot, 'It is not shown again. /stolen makes a new one.', CLR_HINT);
  WipeString(S^.ClaimCode);
end;

{ said when no account of this computer fits }
procedure TIdentityManager.TellOtherComputer(Slot: LongInt);
begin
  if FCfg^.MailEnabled then
    Tell(Slot, 'Your account is from another computer? /forgotpass <its e-mail address> sends a code there.', CLR_HINT);
  if ReportsOn then
    Tell(Slot, 'It has no e-mail, or somebody took it? /stolen - an admin can give it back.', CLR_HINT);
end;

{ "/stolen": the player says that somebody took an account of theirs over, or that they lost it with their old computer. It
  opens nothing: the player gets a code, tells the rest with it on the website, and an admin compares that with what the
  server knows. When the admin gives the account back, the code is its password (ReturnAccount) - so neither the one
  who took it nor a copy of the computer's ID gets in again. The report is about the account that waits for its password
  here, or the one reported from here before (a new code for that report); else its player chooses the account on the
  website. Names are free, so the game does not ask for one: a name typed after the command only starts the search there. }
procedure TIdentityManager.CmdStolen(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  C: TAccountClaims;
  Cur, Target, k, Others: LongInt;
  Name, Salt: AnsiString;
  Told: Boolean;
begin
  S := @Slots[Slot];
  if (Length(W) = 1) and (S^.CodeLeft > 0) then
  begin
    ShowCode(Slot);
    Exit;
  end;
  Cur := ProfileIndex(Slot);
  if not FDB.Valid(Cur) then
  begin
    Tell(Slot, 'Your statistics are off right now, and the report is kept with them. Try again when they are on.', CLR_BAD);
    Exit;
  end;
  Name := '';
  for k := 1 to High(W) do
    Name := Trim(Name + ' ' + W[k]);
  if not ReportsOn and not S^.Locked and (Name = '') then
  begin
    Tell(Slot, 'Usage: /stolen <name of the account> - when somebody took it, or you lost it with your old computer.', CLR_HINT);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  MailNewDay;
  if FromSource(Slot, 'c', False) >= MAX_CLAIMS_DAY then
  begin
    Tell(Slot, 'Enough reports from here for today. Try again tomorrow.', CLR_WARN);
    Exit;
  end;
  if not ReportsOn then
  begin
    { no website to ask on: the admins hear of it, and /zs_unregister or /zs_setpass is theirs }
    FromSource(Slot, 'c', True);
    if S^.Locked then
      Name := Format('#%d %s', [FDB.Profiles[Cur]^.ID, FDB.Profiles[Cur]^.ActiveName])
    else
      Name := Name + NumbersOf(Name);
    FHost.Audit(Format('account %s: %s from %s says that somebody took it over', [Name, S^.Name, S^.IP]));
    FHost.TellAdmins(Format('[ZitroStats] %s says that somebody took over the account %s.', [S^.Name, Name]));
    Tell(Slot, 'The admins of this server were told. Ask them for help.', CLR_GOOD);
    if S^.Locked then
      PlayOwn(Slot);
    Exit;
  end;
  if S^.Locked then
    Target := Cur
  else
  begin
    OpenReport(Slot, Target, Told);
    if Target = Cur then
      Target := -1;
  end;
  S^.ClaimFree := Target < 0;
  if S^.ClaimFree then
    Target := Cur;
  P := FDB.Profiles[Target];
  if not S^.ClaimFree then
  begin
    { a new report from the same network takes the place of the last one (ClaimMade), so nobody fills the list alone }
    C := ReadClaims(P^, SecNow);
    Others := 0;
    for k := 0 to High(C) do
      if C[k].Net <> ClaimPart(IpPrefix(S^.IP)) then
        Inc(Others);
    if Others >= MAX_CLAIMS then
    begin
      Tell(Slot, Format('%d reports about this account wait for an admin already. Ask one of them for help.', [Others]), CLR_WARN);
      Exit;
    end;
  end;
  S^.ClaimName := Name;
  WipeString(S^.ClaimCode);
  S^.CodeLeft := 0;
  S^.ClaimCode := RandomCode(CODE_LENGTH);
  Salt := SecureRandomBytes(16);
  S^.PendingSalt := BytesToHex(Salt);
  S^.PendingIter := Max(1, FCfg^.PasswordIterations);
  if SubmitHash(Slot, AUTH_CLAIM, P^.ID, S^.ClaimCode, Salt, S^.PendingIter, '', '') then
    Tell(Slot, 'Writing your report...', CLR_HINT);
end;

{ what the panel of the website shows of account Index beside a report from this computer and network, as values of
  FACT_COLUMNS. known: 1 = played last on that computer, 2 = from that network. registered is never 0 here: 0 stands for
  an account the player chose on the website and the game has not looked at yet. }
function TIdentityManager.ReportFacts(Index: LongInt; const Hwid, Net: AnsiString): TStringArray;
var
  P: PPlayerProfile;
begin
  P := FDB.Profiles[Index];
  Result := nil;
  SetLength(Result, Length(FACT_COLUMNS));
  Result[0] := MyStr(CpToUtf8(Copy(P^.ActiveName, 1, 60), FCfg^.SourceCodepage));
  Result[1] := IntToStr(Ord((Hwid <> '') and SameText(ClaimPart(P^.ActiveHWID), ClaimPart(Hwid))) +
    2 * Ord((Net <> '') and (ClaimPart(IpPrefix(P^.ActiveIP)) = ClaimPart(Net))));
  Result[2] := UnixText(P^.PassSetTime);
  Result[3] := UnixLocal(P^.RegisterTime);
  if Result[3] = '0' then
    Result[3] := '1';
  Result[4] := UnixLocal(P^.LastPlayedTime);
  Result[5] := IntToStr(Max(0, P^.TimePlayed));
  Result[6] := IntToStr(Ord(P^.EmailVerified and (P^.Email <> '')));
end;

{ where a reported account was played last, for one nobody has played since the places are kept (NotePlace) }
procedure TIdentityManager.NoteLastPlace(Index: LongInt);
var
  P: PPlayerProfile;
begin
  P := FDB.Profiles[Index];
  if (FCfg^.AccountPlacesDays <= 0) or (P^.ActiveHWID = '') or (P^.LastPlayedTime <= 0) then
    Exit;
  SubmitSql(0, 0, 0, 0, [PLACES_TABLE,
    'INSERT INTO zs_account_places(server_id,profile_id,net,computer,first_seen,last_seen,visits) VALUES(' +
    IntToStr(FCfg^.MySQLServerID) + ',' + IntToStr(P^.ID) + ',' +
    MyStr(Copy(IpPrefix(P^.ActiveIP), 1, 48)) + ',UNHEX(' + MyStr(ClaimKey(P^.ActiveHWID)) + '),' + UnixLocal(P^.LastPlayedTime) + ',' +
    UnixLocal(P^.LastPlayedTime) + ',1) ON DUPLICATE KEY UPDATE first_seen=IF(visits=0,LEAST(first_seen,VALUES(first_seen)),first_seen),' +
    'last_seen=IF(visits=0,VALUES(last_seen),last_seen),visits=GREATEST(visits,1)']);
end;

{ The code of the report is hashed: a profile keeps it as a password that is not one yet, the website gets the row. The
  profile is the one of the account the report is about; while none is chosen (ClaimFree) the one the player is on, and
  the row has its number below zero. }
procedure TIdentityManager.ClaimMade(Slot, Index: LongInt; const R: TServiceResult; const SaltHex: AnsiString; Iter: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  C: TAccountClaims;
  One: TAccountClaim;
  Facts: TStringArray;
  Net, Here, About, Old, CodeKey, Values: AnsiString;
  k, n: LongInt;
begin
  S := @Slots[Slot];
  if S^.ClaimCode = '' then
    Exit;
  P := FDB.Profiles[Index];
  Net := IpPrefix(S^.IP);
  One := Default(TAccountClaim);
  One.Key := ClaimKey(S^.ClaimCode);
  One.Made := SecNow;
  One.Hwid := S^.Hwid;
  One.Net := Net;
  One.Hash := R.Hash;
  One.Salt := SaltHex;
  One.Iterations := Iter;
  One.First := SecNow;
  if S^.ClaimFree then
    C := ReadClaimLines(P^.ClaimOut, SecNow)
  else
    C := ReadClaims(P^, SecNow);
  Old := '';
  n := 0;
  S^.ClaimBefore := '';
  { a new code for a report from the same place: what was told stays told, and what was played since the first one goes
    along when the account comes back }
  for k := 0 to High(C) do
    if C[k].Net <> ClaimPart(Net) then
    begin
      C[n] := C[k];
      Inc(n);
    end
    else
    begin
      Old := C[k].Key;
      S^.ClaimBefore := S^.ClaimBefore + ClaimLines([C[k]]);
      One.Told := One.Told or C[k].Told;
      One.First := Min(One.First, C[k].First);
    end;
  About := IntToStr(P^.ID);
  if S^.ClaimFree then
  begin
    { one report of a player at a time; the account they got when they came to this computer goes along as well }
    n := 0;
    if not IsRegistered(P^) and not IsRealSteam(P^.ActiveSteam) and (P^.RegisterTime > NowT - OWN_DAYS) then
      One.First := Min(One.First, LocalToUtc(P^.RegisterTime) - 1 / DAY_SECONDS);
    About := '-' + About;
    Values := MyStr(CpToUtf8(Copy(S^.ClaimName, 1, 60), FCfg^.SourceCodepage));
    for k := 1 to High(FACT_COLUMNS) do
      Values := Values + ',0';
  end
  else
  begin
    Facts := ReportFacts(Index, S^.Hwid, Net);
    Values := Facts[0];
    for k := 1 to High(Facts) do
      Values := Values + ',' + Facts[k];
  end;
  SetLength(C, n + 1);
  C[n] := One;
  if S^.ClaimFree then
    P^.ClaimOut := ClaimLines(C)
  else
    WriteClaims(P^, C);
  FDB.Touch(Index);
  FromSource(Slot, 'c', True);
  Here := IntToStr(FCfg^.MySQLServerID);
  S^.ClaimTag := NextTag;
  CodeKey := 'UNHEX(' + MyStr(BytesToHex(DigestToStr(Sha256Str(S^.ClaimCode)))) + ')';
  if not S^.ClaimFree then
    NoteLastPlace(Index);
  { the last report from this network, still open: what the player told on the website stays, under the new code, and
    where nothing was told yet the days for it start again }
  if not SubmitSql(Slot, P^.ID, AUTH_CLAIM, S^.ClaimTag, [REPORTS_TABLE,
    'UPDATE zs_web_account_reports SET claim=' + MyStr(One.Key) + ',code_hash=' + CodeKey +
    ',created=IF(details IS NULL,UNIX_TIMESTAMP(),created) WHERE server_id=' + Here + ' AND state=''open'' AND (claim=' + MyStr(Old) +
    ' OR (profile_id=' + About + ' AND net=' + MyStr(Copy(Net, 1, 48)) + ')) ORDER BY claim=' + MyStr(Old) + ' DESC,id DESC LIMIT 1',
    'INSERT IGNORE INTO zs_web_account_reports(server_id,profile_id,claim,code_hash,created,nick,net,computer,account_name,known,' +
    'pass_set,registered,last_played,played,email) VALUES(' + Here + ',' + About + ',' + MyStr(One.Key) + ',' + CodeKey +
    ',UNIX_TIMESTAMP(),' + MyStr(CpToUtf8(Copy(S^.Name, 1, 60), FCfg^.SourceCodepage)) + ',' + MyStr(Copy(Net, 1, 48)) + ',UNHEX(' +
    MyStr(ClaimKey(S^.Hwid)) + '),' + Values + ')']) then
  begin
    ClaimLost(Slot, Index);
    Tell(Slot, 'The server is busy, please try again in a few seconds.', CLR_WARN);
  end;
end;

{ the row of the report was not written: its code is worth nothing, and the report it took the place of stands again }
procedure TIdentityManager.ClaimLost(Slot, Index: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
begin
  S := @Slots[Slot];
  S^.ClaimTag := 0;
  CloseClaim(Index, ClaimKey(S^.ClaimCode));
  WipeString(S^.ClaimCode);
  if not FDB.Valid(Index) or (S^.ClaimBefore = '') then
    Exit;
  P := FDB.Profiles[Index];
  if S^.ClaimFree then
    P^.ClaimOut := S^.ClaimBefore
  else if Copy(P^.Claims, 1, 1) <> '+' then
    P^.Claims := P^.Claims + S^.ClaimBefore;
  S^.ClaimBefore := '';
  FDB.Touch(Index);
end;

{ the answers of the rows for the website }
procedure TIdentityManager.ClaimSent(const R: TServiceResult);
var
  S: ^TSlotIdentity;
  Idx: LongInt;
  Url: AnsiString;
begin
  if R.Op <> AUTH_CLAIM then
  begin
    if R.Ok then
      FPlacesMade := True
    else if R.Message <> FSqlSaid then
    begin
      FSqlSaid := R.Message;
      FHost.WriteServer('[ZitroStats] the places of the accounts (zs_account_places) are not written: ' + R.Message);
    end;
    Exit;
  end;
  if not R.Ok then
    FHost.Audit(Format('a report about account #%d was not written: %s', [R.ProfileId, R.Message]));
  if (R.Slot < 1) or (R.Slot > MAX_PLAYERS) or not Slots[R.Slot].InUse or (R.Tag = 0) or (Slots[R.Slot].ClaimTag <> R.Tag) then
    Exit;
  S := @Slots[R.Slot];
  S^.ClaimTag := 0;
  Idx := FDB.IndexOfId(R.ProfileId);
  if not R.Ok or not FDB.Valid(Idx) then
  begin
    ClaimLost(R.Slot, Idx);
    Tell(R.Slot, 'The report could not be written now. Try again later, or ask an admin.', CLR_BAD);
    Exit;
  end;
  if S^.ClaimFree then
    FHost.Audit(Format('account #%d (%s): its player reports a lost account from %s and chooses it on the website', [R.ProfileId,
      FDB.Profiles[Idx]^.ActiveName, S^.IP]))
  else
  begin
    FHost.Audit(Format('account #%d (%s): reported as taken over by %s from %s', [R.ProfileId, FDB.Profiles[Idx]^.ActiveName,
      S^.Name, S^.IP]));
    FHost.TellAdmins(Format('[ZitroStats] %s reports that somebody took over the account #%d %s (website: Admin -> Lost accounts).',
      [S^.Name, R.ProfileId, FDB.Profiles[Idx]^.ActiveName]));
  end;
  Url := SitePage('stolen');
  if FCfg^.WebsiteUrl = '' then
    Url := Url + ', "Lost account"';
  Tell(R.Slot, 'Next step: ' + Url, CLR_WARN);
  if S^.ClaimFree then
    Tell(R.Slot, Format('Choose your account there and tell more within %d days: the admins compare it with what the server knows.',
      [CLAIM_SILENT_DAYS]), CLR_WARN)
  else
    Tell(R.Slot, Format('Tell more there within %d days: the admins compare it with what the server knows of the account.',
      [CLAIM_SILENT_DAYS]), CLR_WARN);
  if IsSteamSession(R.Slot) then
    Tell(R.Slot, 'When they give it back, the code is its password. An admin can join it with your Steam account too.', CLR_HINT)
  else
    Tell(R.Slot, 'When they give the account back, the code is its password: /login <code>', CLR_HINT);
  if S^.Locked or (ProfileIndex(R.Slot) < 0) then
    PlayOwn(R.Slot);
  S^.CodeLeft := 4;
  ShowCode(R.Slot);
end;

procedure TIdentityManager.LoginSucceeded(Slot, Index: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  Keys: TStringArray;
  i, k, Own: LongInt;
begin
  S := @Slots[Slot];
  P := FDB.Profiles[Index];
  P^.LoginFailCount := 0;
  P^.LoginLockUntil := 0;
  { the wrong passwords of this source are forgotten too }
  Keys := SourceKeys(Slot, P^);
  for i := 0 to High(Keys) do
  begin
    k := FailRecord(P^.ID, Keys[i], False);
    if k >= 0 then
    begin
      FFails[k].Count := 0;
      FFails[k].LockUntil := 0;
    end;
  end;
  S^.LoginFails := 0;
  { two sessions may have asked at the same time, and the password is checked on another thread:
    the account is played by one of them only }
  if PlayedElsewhere(P^.ID, Slot) then
  begin
    FDB.Touch(Index);
    S^.LoginTargetId := 0;
    Tell(Slot, 'That account is already playing on this server.', CLR_BAD);
    Exit;
  end;
  AddTrustedDevice(Index, S^.Hwid, S^.IP);
  if Copy(P^.Claims, 1, 1) = '+' then
  begin
    { an admin gave it back: the account the player got meanwhile (PlayOwn) goes along, one from before the report not }
    Own := ProfileIndex(Slot);
    if FDB.Valid(Own) and (Own <> Index) and not IsRegistered(FDB.Profiles[Own]^) and
       not IsRealSteam(FDB.Profiles[Own]^.ActiveSteam) and SameText(FDB.Profiles[Own]^.ActiveHWID, S^.Hwid) and
       (LocalToUtc(FDB.Profiles[Own]^.RegisterTime) >= UNIX_EPOCH +
        StrToInt64Def(Trim(Copy(P^.Claims, 2, MaxInt)), High(LongInt)) / DAY_SECONDS) then
      S^.CreatedId := FDB.Profiles[Own]^.ID;
    P^.Claims := '';
    { an admin was that quick: the code is a password now, not one to write down }
    S^.CodeLeft := 0;
    WipeString(S^.ClaimCode);
    Tell(Slot, 'Now set a password of your own: /changepass <code> <new password> <new password>', CLR_WARN);
  end;
  { the account made for this session on a new computer belongs to the same player }
  MergeGhostInto(Slot, Index);
  S^.LoginTargetId := 0;
  S^.CodeAttempts := 0;
  FDB.Touch(Index);
  Bind(Slot, Index, True);
  FHost.Audit(Format('account #%d (%s): login from %s', [P^.ID, P^.ActiveName, S^.IP]));
  Tell(Slot, 'Logged in as ' + P^.ActiveName + '. Your stats are saved.', CLR_GOOD);
  BackToGame(Slot);
end;

{ A wrong password locks the source it came from after LoginMaxAttempts (its computer or its
  network, SourceKeys), never the owner somewhere else; the account itself is locked for everybody
  only after LoginMaxAttemptsAccount wrong passwords from all sources together. }
procedure TIdentityManager.LoginFailed(Slot, Index: LongInt; const What: AnsiString);
var
  P: PPlayerProfile;
  Limit, Shown, i, k: LongInt;
  Keys: TStringArray;
  SourceLocked: Boolean;
begin
  P := FDB.Profiles[Index];
  Limit := Max(1, FCfg^.LoginMaxAttempts);
  Inc(Slots[Slot].LoginFails);
  Keys := SourceKeys(Slot, P^);
  Shown := 0;
  SourceLocked := False;
  for i := 0 to High(Keys) do
  begin
    k := FailRecord(P^.ID, Keys[i], True);
    if (FFails[k].Count > 0) and (SecNow - FFails[k].Since > Max(1, FCfg^.LoginLockMinutes) / 1440) then
      FFails[k].Count := 0;
    if FFails[k].Count = 0 then
      FFails[k].Since := SecNow;
    Inc(FFails[k].Count);
    if FFails[k].Count >= Limit then
    begin
      FFails[k].Count := 0;
      FFails[k].LockUntil := SecNow + Max(1, FCfg^.LoginLockMinutes) / 1440;
      SourceLocked := True;
    end
    else if FFails[k].Count > Shown then
      Shown := FFails[k].Count;
  end;
  { failures count within the lock time: a password mistyped weeks ago does not add up to a lock }
  if (P^.LoginFailCount > 0) and (SecNow - P^.LoginFailSince > Max(1, FCfg^.LoginLockMinutes) / 1440) then
    P^.LoginFailCount := 0;
  if P^.LoginFailCount = 0 then
    P^.LoginFailSince := SecNow;
  Inc(P^.LoginFailCount);
  if P^.LoginFailCount >= Max(Limit, FCfg^.LoginMaxAttemptsAccount) then
  begin
    P^.LoginFailCount := 0;
    P^.LoginLockUntil := SecNow + Max(1, FCfg^.LoginLockMinutes) / 1440;
    Tell(Slot, Format('%s The account is locked for %d min.', [What, Max(1, FCfg^.LoginLockMinutes)]), CLR_BAD);
    FHost.Audit(Format('account #%d (%s): locked after failed logins, last from %s',
      [P^.ID, P^.ActiveName, Slots[Slot].IP]));
  end
  else if SourceLocked then
  begin
    Tell(Slot, Format('%s Logins to this account from here are locked for %d min.',
      [What, Max(1, FCfg^.LoginLockMinutes)]), CLR_BAD);
    FHost.Audit(Format('account #%d: logins from %s locked after failed attempts', [P^.ID, Slots[Slot].IP]));
  end
  else
    Tell(Slot, Format('%s (%d/%d)', [What, Shown, Limit]), CLR_BAD);
  FDB.Touch(Index);
end;

{ ---------------- commands ---------------- }

function TIdentityManager.HandleCommand(Slot: LongInt; const Words: TStringArray; FromChat: Boolean): Boolean;
var
  Cmd: AnsiString;
  A:TAccountAuth; Idx:LongInt;
begin
  Result := False;
  if (Length(Words) = 0) or (Slot < 1) or (Slot > MAX_PLAYERS) or not Slots[Slot].InUse then
    Exit;
  Cmd := LowerCase(Words[0]);
  if (Cmd <> '') and (Cmd[1] in ['/', '!']) then
    Delete(Cmd, 1, 1);
  if (Cmd <> 'register') and (Cmd <> 'login') and (Cmd <> 'changepass') and (Cmd <> 'setemail') and
     (Cmd <> 'verifyemail') and (Cmd <> 'forgotpass') and (Cmd <> 'resetpass') and (Cmd <> 'account') and
     (Cmd <> 'removemypass') and (Cmd <> 'stolen') and (Cmd <> 'logout') then
    Exit;
  Result := True;
  if not Slots[Slot].Human then
    Exit;
  if FromChat and ((Cmd = 'setemail') or (Cmd = 'verifyemail') or (Cmd = 'forgotpass')) then
  begin
    Tell(Slot, 'Use /' + Cmd + ' as a private slash command for account recovery.', CLR_WARN);
    Exit;
  end;
  if FromChat and ((Cmd = 'register') or (Cmd = 'login') or (Cmd = 'changepass') or (Cmd = 'resetpass') or
     (Cmd = 'removemypass')) then
  begin
    Tell(Slot, 'Never type passwords in chat - everyone can read it!', CLR_BAD);
    Tell(Slot, 'Use /' + Cmd + ' instead: slash commands are private.', CLR_BAD);
    if Length(Words) > 1 then
      Tell(Slot, 'If you just typed your real password, change it now.', CLR_BAD);
    Exit;
  end;
  if IsPending(Slot) then
  begin
    Tell(Slot, 'Your account is still being checked, try again in a few seconds.', CLR_WARN);
    Exit;
  end;
  Idx:=ProfileIndex(Slot);
  if (FDirectory<>nil) and FDB.Valid(Idx) and not RefreshAccount(Idx,A) then begin
    Tell(Slot,'Shared account database unavailable. Retry in a moment.',CLR_WARN);
    Exit;
  end;
  if Cmd = 'account' then
  begin
    CmdAccount(Slot, Words);
    Exit;
  end;
  { an account without Steam lost with the old computer comes back to a player with Steam too, and joins theirs on the website }
  if IsSteamSession(Slot) and (Cmd <> 'stolen') then
  begin
    Tell(Slot, STEAM_NEEDS_NO_PASSWORD, CLR_HINT);
    Exit;
  end;
  if OnHelper(Slot) then
  begin
    Tell(Slot, 'Steam has not confirmed you yet. What you play goes to your Steam account when it does: no password is needed.',
      CLR_HINT);
    Exit;
  end;
  if Cmd = 'removemypass' then
    CmdRemovePass(Slot, Words)
  else if Cmd = 'logout' then
    CmdLogout(Slot)
  else if Cmd = 'register' then
    CmdRegister(Slot, Words)
  else if Cmd = 'login' then
    CmdLogin(Slot, Words)
  else if Cmd = 'stolen' then
    CmdStolen(Slot, Words)
  else if Cmd = 'changepass' then
    CmdChangePass(Slot, Words)
  else if Cmd = 'setemail' then
    CmdSetEmail(Slot, Words)
  else if Cmd = 'verifyemail' then
    CmdVerifyEmail(Slot, Words)
  else if Cmd = 'forgotpass' then
    CmdForgotPass(Slot, Words)
  else
    CmdResetPass(Slot, Words);
end;

procedure TIdentityManager.CmdRegister(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Idx: LongInt;
  Msg, Salt: AnsiString;
begin
  S := @Slots[Slot];
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) then
  begin
    Tell(Slot, 'Statistics are off for this session, there is no account to register.', CLR_BAD);
    Exit;
  end;
  if S^.Locked then
  begin
    Tell(Slot, 'This account is already registered. Log in: /login <password>', CLR_WARN);
    Exit;
  end;
  if IsRegistered(FDB.Profiles[Idx]^) then
  begin
    Tell(Slot, 'Already registered. Change it: /changepass <old> <new> <new>', CLR_WARN);
    Exit;
  end;
  if Length(W) <> 3 then
  begin
    Tell(Slot, 'Usage: /register <password> <repeat password>', CLR_HINT);
    Exit;
  end;
  if W[1] <> W[2] then
  begin
    Tell(Slot, 'The passwords do not match.', CLR_BAD);
    Exit;
  end;
  if not ValidPassword(W[1], FDB.Profiles[Idx]^.ActiveName, Msg) then
  begin
    Tell(Slot, Msg, CLR_BAD);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  Salt := SecureRandomBytes(16);
  S^.PendingSalt := BytesToHex(Salt);
  { the account keeps the rounds its hash was made with, whatever the settings say by the answer }
  S^.PendingIter := Max(1, FCfg^.PasswordIterations);
  if SubmitHash(Slot, AUTH_REGISTER, FDB.Profiles[Idx]^.ID, W[1], Salt, S^.PendingIter, '', '') then
    Tell(Slot, 'Securing your password...', CLR_HINT);
end;

{ "/login <password>": a computer has one account, so no name and no number is needed - the locked account of the
  session, or the one with a password this computer knows. Where it knows more of them (a family, an account taken
  along from another computer) the password itself says which one it opens. An account of another computer is not
  opened here: its owner takes it along with the code of /forgotpass. }
procedure TIdentityManager.CmdLogin(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Known, Ids: TIntArray;
  Cur, First, Mins, k: LongInt;
  Shared: Int64;
  Playing: Boolean;

  { the account played now is asked too, so its own password is no wrong one; it never counts a failure }
  procedure Ask(Index: LongInt);
  var
    j: LongInt;
  begin
    if not FDB.Valid(Index) or not IsRegistered(FDB.Profiles[Index]^) or (Length(Ids) >= MAX_LOGIN_TRIES) then
      Exit;
    for j := 0 to High(Ids) do
      if Ids[j] = FDB.Profiles[Index]^.ID then
        Exit;
    if PlayedElsewhere(FDB.Profiles[Index]^.ID, Slot) then
    begin
      Playing := True;
      Exit;
    end;
    SetLength(Ids, Length(Ids) + 1);
    Ids[High(Ids)] := FDB.Profiles[Index]^.ID;
    if (First < 0) and ((Index <> Cur) or S^.Locked) then
      First := Index;
  end;

begin
  S := @Slots[Slot];
  if Length(W) <> 2 then
  begin
    Tell(Slot, 'Usage: /login <password> - no name: the account is the one of this computer.', CLR_HINT);
    TellOtherComputer(Slot);
    Exit;
  end;
  Cur := ProfileIndex(Slot);
  Ids := nil;
  First := -1;
  Playing := False;
  { its new password was set on the website, with the e-mail this computer asked for }
  k := AskOf(Slot);
  if (k >= 0) and FAsks[k].Done then
    Ask(FDB.IndexOfId(FAsks[k].Id));
  Ask(Cur);
  Known := PasswordAccounts(Slot);
  for k := 0 to High(Known) do
    Ask(Known[k]);
  Ask(SharedAccount(Slot, Shared));
  if First < 0 then
  begin
    if Playing then
      Tell(Slot, 'That account is already playing on this server.', CLR_BAD)
    else if Length(Ids) > 0 then
      Tell(Slot, 'You are already logged in.', CLR_GOOD)
    else
    begin
      Tell(Slot, 'No account of this computer has a password. Set one: /register <password> <password>', CLR_BAD);
      TellOtherComputer(Slot);
    end;
    Exit;
  end;
  { a wrong password counts for the first of them: its lock ends the tries on all }
  Mins := LoginLockMinutes(Slot, First);
  if Mins > 0 then
  begin
    Tell(Slot, Format('Too many failed attempts. Try again in %d min.', [Mins]), CLR_BAD);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  S^.LoginTargetId := FDB.Profiles[First]^.ID;
  S^.LoginIds := Ids;
  S^.LoginPw := W[1];
  NextLogin(Slot);
end;

{ The password of the running /login is hashed for the next account of its list. False: none is left. A refusal (the
  player has read it) ends the login. }
function TIdentityManager.NextLogin(Slot: LongInt): Boolean;
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  Idx: LongInt;
begin
  S := @Slots[Slot];
  Result := False;
  while Length(S^.LoginIds) > 0 do
  begin
    Idx := FDB.IndexOfId(S^.LoginIds[0]);
    S^.LoginIds := Copy(S^.LoginIds, 1, Length(S^.LoginIds));
    if not FDB.Valid(Idx) or not IsRegistered(FDB.Profiles[Idx]^) then
      Continue;
    P := FDB.Profiles[Idx];
    if not SubmitHash(Slot, AUTH_LOGIN, P^.ID, S^.LoginPw, HexToBytes(P^.PassSalt), P^.PassIter, '', '') then
      LoginEnd(Slot);
    Exit(True);
  end;
  LoginEnd(Slot);
end;

procedure TIdentityManager.LoginEnd(Slot: LongInt);
begin
  Slots[Slot].LoginIds := nil;
  WipeString(Slots[Slot].LoginPw);
end;

procedure TIdentityManager.CmdChangePass(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Idx: LongInt;
  P: PPlayerProfile;
  Msg, Salt2: AnsiString;
begin
  S := @Slots[Slot];
  if Length(W) <> 4 then
  begin
    Tell(Slot, 'Usage: /changepass <old password> <new password> <new password>', CLR_HINT);
    Exit;
  end;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) or S^.Locked or not IsRegistered(FDB.Profiles[Idx]^) then
  begin
    Tell(Slot, 'Log in to a registered account first.', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Idx];
  if W[2] <> W[3] then
  begin
    Tell(Slot, 'The new passwords do not match.', CLR_BAD);
    Exit;
  end;
  if W[1] = W[2] then
  begin
    Tell(Slot, 'The new password must be different.', CLR_BAD);
    Exit;
  end;
  if not ValidPassword(W[2], P^.ActiveName, Msg) then
  begin
    Tell(Slot, Msg, CLR_BAD);
    Exit;
  end;
  if LoginLockMinutes(Slot, Idx) > 0 then
  begin
    Tell(Slot, 'Too many failed attempts. Try again later.', CLR_BAD);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  Salt2 := SecureRandomBytes(16);
  S^.PendingSalt := BytesToHex(Salt2);
  { the old password is checked with the rounds of the account, the new one is hashed with those
    of the settings - and stored with them }
  S^.PendingIter := Max(1, FCfg^.PasswordIterations);
  SubmitHash(Slot, AUTH_CHANGEPASS, P^.ID, W[1], HexToBytes(P^.PassSalt), P^.PassIter, W[2], Salt2, S^.PendingIter);
end;

{ /removemypass <password>: the account stops asking for a password at all }
procedure TIdentityManager.CmdRemovePass(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Idx: LongInt;
  P: PPlayerProfile;
begin
  S := @Slots[Slot];
  if not FCfg^.AllowPasswordRemoval then
  begin
    Tell(Slot, 'This server keeps account passwords: they cannot be removed.', CLR_WARN);
    Exit;
  end;
  if Length(W) <> 2 then
  begin
    Tell(Slot, 'Usage: /removemypass <password>', CLR_HINT);
    Exit;
  end;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) or S^.Locked or not IsRegistered(FDB.Profiles[Idx]^) then
  begin
    Tell(Slot, 'Log in to a registered account first.', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Idx];
  if LoginLockMinutes(Slot, Idx) > 0 then
  begin
    Tell(Slot, 'Too many failed attempts. Try again later.', CLR_BAD);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  SubmitHash(Slot, AUTH_REMOVEPASS, P^.ID, W[1], HexToBytes(P^.PassSalt), P^.PassIter, '', '');
end;

{ the address waiting for its code is the one of the account from now on. The answer: the address that recovered the account
  until now, which hears that it no longer does ('' for none, or the same one) }
function TIdentityManager.TakePendingMail(Idx: LongInt): AnsiString;
var
  P: PPlayerProfile;
begin
  P := FDB.Profiles[Idx];
  Result := '';
  if P^.EmailVerified and (P^.Email <> '') and (LowerCase(P^.Email) <> LowerCase(P^.EmailPending)) then
    Result := P^.Email;
  P^.Email := P^.EmailPending;
  P^.EmailVerified := True;
  P^.EmailPending := '';
  P^.EmailCodeHash := '';
  P^.EmailCodeExpire := 0;
  P^.MailDue := 0;
  FDB.Touch(Idx);
end;

procedure TIdentityManager.CmdSetEmail(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Idx: LongInt;
  P: PPlayerProfile;
  Addr, Code, Msg: AnsiString;
  Sent: Boolean;
begin
  S := @Slots[Slot];
  if not FCfg^.MailEnabled then
  begin
    Tell(Slot, 'E-mail is not configured on this server.', CLR_BAD);
    Exit;
  end;
  if Length(W) <> 2 then
  begin
    Tell(Slot, 'Usage: /setemail <address>', CLR_HINT);
    Exit;
  end;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) or S^.Locked or not IsRegistered(FDB.Profiles[Idx]^) then
  begin
    Tell(Slot, 'Register first: /register <password> <password>', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Idx];
  Addr := Trim(W[1]);
  if (Length(Addr) > 64) or not IsValidEmail(Addr) then
  begin
    Tell(Slot, 'This e-mail address is not valid.', CLR_BAD);
    Exit;
  end;
  if not MailAllowed(Slot, Idx, Msg) then
  begin
    Tell(Slot, Msg, CLR_WARN);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  Code := RandomCode(CODE_LENGTH);
  Sent := SendCodeMail(Slot, Idx, AUTH_MAIL_VERIFY, Addr, Code);
  if Sent then
  begin
    P^.EmailPending := Addr;
    P^.EmailCodeHash := CodeHash(P^.ID, P^.PassSalt, Code);
    P^.EmailCodeExpire := SecNow + Max(1, FCfg^.MailCodeMinutes) / 1440;
    S^.CodeAttempts := 0;
    ClearWebCodeTries(P^.ID);
    MailHintLater(Slot);
  end;
  WipeString(Code);
  if Sent then
    Tell(Slot, 'Verification e-mail queued for ' + MaskEmail(Addr) + '.', CLR_HINT);
end;

procedure TIdentityManager.CmdVerifyEmail(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Idx: LongInt;
  P: PPlayerProfile;
  OldMail: AnsiString;
  A:TAccountAuth;
begin
  S := @Slots[Slot];
  if Length(W) <> 2 then
  begin
    Tell(Slot, 'Usage: /verifyemail <code>', CLR_HINT);
    Exit;
  end;
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) or S^.Locked or not IsRegistered(FDB.Profiles[Idx]^) then
  begin
    Tell(Slot, 'Log in to a registered account first.', CLR_BAD);
    Exit;
  end;
  if not RefreshAccount(Idx,A) or S^.Locked then Exit;
  P := FDB.Profiles[Idx];
  if (P^.EmailPending = '') or (P^.EmailCodeHash = '') then
  begin
    Tell(Slot, 'No e-mail is waiting for verification. Use /setemail <address>', CLR_WARN);
    Exit;
  end;
  if (P^.EmailCodeExpire < SecNow) or not IsCodeHash(P^.EmailCodeHash) or
     (S^.CodeAttempts >= MAX_CODE_ATTEMPTS) then
  begin
    P^.EmailCodeHash := '';
    P^.EmailCodeExpire := 0;
    FDB.Touch(Idx);
    Tell(Slot, 'The code is no longer valid. Request a new one: /setemail <address>', CLR_BAD);
    Exit;
  end;
  if not ConstantTimeEquals(CodeHash(P^.ID, P^.PassSalt, W[1]), P^.EmailCodeHash) then
  begin
    Inc(S^.CodeAttempts);
    { the fifth wrong code ends the code }
    if S^.CodeAttempts >= MAX_CODE_ATTEMPTS then
    begin
      P^.EmailCodeHash := '';
      P^.EmailCodeExpire := 0;
      FDB.Touch(Idx);
      Tell(Slot, 'Wrong code. The code is no longer valid. Request a new one: /setemail <address>', CLR_BAD);
    end
    else
      Tell(Slot, Format('Wrong code (%d/%d).', [S^.CodeAttempts, MAX_CODE_ATTEMPTS]), CLR_BAD);
    Exit;
  end;
  if not SaveCredentials(Idx,Slot,A,P^.PassHash,P^.PassSalt,P^.PassIter,P^.EmailPending) then Exit;
  OldMail := TakePendingMail(Idx);
  FHost.Audit(Format('account #%d (%s): e-mail verified', [P^.ID, P^.ActiveName]));
  Tell(Slot, 'E-mail verified. You can recover your password with /forgotpass.', CLR_GOOD);
  if OldMail <> '' then
    SendNoticeMail(Idx, 'mail_changed', OldMail, S^.IP, P^.Email);
end;

{ the wrong codes of the link of the verification e-mail, by account: Add counts one more. A short list (a
  code lives minutes): the oldest goes when it is full }
function TIdentityManager.WebCodeTries(ProfileId: LongInt; Add: Boolean): LongInt;
var
  k: LongInt;
  Key: AnsiString;
begin
  Key := '#' + IntToStr(ProfileId);
  for k := 0 to High(FWebCodeTries) do
    if FWebCodeTries[k].Key = Key then
    begin
      if Add then
        Inc(FWebCodeTries[k].Count);
      Exit(FWebCodeTries[k].Count);
    end;
  if not Add then
    Exit(0);
  if Length(FWebCodeTries) >= 256 then
  begin
    for k := 1 to High(FWebCodeTries) do
      FWebCodeTries[k - 1] := FWebCodeTries[k];
    SetLength(FWebCodeTries, High(FWebCodeTries));
  end;
  SetLength(FWebCodeTries, Length(FWebCodeTries) + 1);
  FWebCodeTries[High(FWebCodeTries)].Key := Key;
  FWebCodeTries[High(FWebCodeTries)].Count := 1;
  Result := 1;
end;

procedure TIdentityManager.ClearWebCodeTries(ProfileId: LongInt);
var
  k, n: LongInt;
  Key: AnsiString;
begin
  Key := '#' + IntToStr(ProfileId);
  n := 0;
  for k := 0 to High(FWebCodeTries) do
    if FWebCodeTries[k].Key <> Key then
    begin
      FWebCodeTries[n] := FWebCodeTries[k];
      Inc(n);
    end;
  SetLength(FWebCodeTries, n);
end;

{ the button of the verification e-mail. The same checks as /verifyemail (the code of the account, its
  time) and the same saving; a player of the account in the game hears it. Anybody may open the website, so the
  wrong codes from it are counted apart from a player's own: the MAX_CODE_ATTEMPTS-th locks the button for this
  code ('locked', even with the right code), never the code itself, which the owner still types in the game }
function TIdentityManager.WebVerifyEmail(ProfileId: LongInt; const Code: AnsiString): AnsiString;
var
  Idx, Slot: LongInt;
  P: PPlayerProfile;
  OldMail: AnsiString;
  A: TAccountAuth;
begin
  Idx := FDB.IndexOfId(ProfileId);
  if (ProfileId <= 0) or not FDB.Valid(Idx) or not IsRegistered(FDB.Profiles[Idx]^) then
    Exit('unknown');
  if not RefreshAccount(Idx, A) then
    Exit('busy');
  P := FDB.Profiles[Idx];
  if (P^.EmailPending = '') or (P^.EmailCodeHash = '') then
    Exit('none');
  if (P^.EmailCodeExpire < SecNow) or not IsCodeHash(P^.EmailCodeHash) then
  begin
    P^.EmailCodeHash := '';
    P^.EmailCodeExpire := 0;
    FDB.Touch(Idx);
    ClearWebCodeTries(P^.ID);
    Exit('expired');
  end;
  if WebCodeTries(P^.ID, False) >= MAX_CODE_ATTEMPTS then
    Exit('locked');
  if not ConstantTimeEquals(CodeHash(P^.ID, P^.PassSalt, Code), P^.EmailCodeHash) then
  begin
    if WebCodeTries(P^.ID, True) >= MAX_CODE_ATTEMPTS then
      Exit('locked');
    Exit('wrong');
  end;
  if not SaveCredentials(Idx, 0, A, P^.PassHash, P^.PassSalt, P^.PassIter, P^.EmailPending) then
    Exit('busy');
  OldMail := TakePendingMail(Idx);
  ClearWebCodeTries(P^.ID);
  FHost.Audit(Format('account #%d (%s): e-mail verified (the link of the e-mail)', [P^.ID, P^.ActiveName]));
  for Slot := 1 to MAX_PLAYERS do
    if Slots[Slot].InUse and (Slots[Slot].ProfileId = P^.ID) then
      Tell(Slot, 'E-mail verified on the website. You can recover your password with /forgotpass.', CLR_GOOD);
  if OldMail <> '' then
    SendNoticeMail(Idx, 'mail_changed', OldMail, '', P^.Email);
  Result := 'verified';
end;

{ the wrong passwords and the locks of an account, from every source: its owner has a new one }
procedure TIdentityManager.ForgetWrongPasswords(Index: LongInt);
var
  k: LongInt;
begin
  FDB.Profiles[Index]^.LoginFailCount := 0;
  FDB.Profiles[Index]^.LoginLockUntil := 0;
  for k := 0 to High(FFails) do
    if FFails[k].ProfileId = FDB.Profiles[Index]^.ID then
    begin
      FFails[k].Count := 0;
      FFails[k].LockUntil := 0;
    end;
end;

{ A new password from the website: the button of the reset e-mail (Code), or the account's page with the password of now
  (Old, its hash). The website hashed the new one as this library does, so nobody but its player knows it; Len is its
  length. The same checks and the same saving as /resetpass and /changepass. Nobody is logged in by it: whoever clicked
  the button may not be the one who typed the address in the game, so the new password is asked for there. The computer
  the e-mail was asked for from may use it (AskedAnew), also when the account does not know it yet.
  The answer: changed, wrong, locked, expired, none, unknown, busy, or "length <from> <to>". }
function TIdentityManager.WebNewPassword(ProfileId: LongInt; const Code, Old, Hash, Salt: AnsiString;
  Iter, Len: LongInt): AnsiString;
var
  Idx, k, MinLen, MaxLen: LongInt;
  P: PPlayerProfile;
  A: TAccountAuth;
  Kind, How: AnsiString;
begin
  Idx := FDB.IndexOfId(ProfileId);
  if (ProfileId <= 0) or not FDB.Valid(Idx) or not IsRegistered(FDB.Profiles[Idx]^) then
    Exit('unknown');
  if (Length(Hash) <> 64) or (Length(HexToBytes(Hash)) <> 32) or (Length(Salt) <> 32) or (Length(HexToBytes(Salt)) <> 16) or
     (Iter < Min(10000, FCfg^.PasswordIterations)) or (Iter > 2000000) then
    Exit('busy');
  PasswordLimits(MinLen, MaxLen);
  if (Len < MinLen) or (Len > MaxLen) then
    Exit(Format('length %d %d', [MinLen, MaxLen]));
  if not RefreshAccount(Idx, A) then
    Exit('busy');
  P := FDB.Profiles[Idx];
  if Code = '' then
  begin
    { the website has checked it: a difference is a password changed meanwhile }
    if not ConstantTimeEquals(LowerCase(Old), P^.PassHash) then
      Exit('wrong');
  end
  else
  begin
    if not IsCodeHash(P^.ResetCodeHash) then
      Exit('none');
    if P^.ResetCodeExpire < SecNow then
    begin
      P^.ResetCodeHash := '';
      P^.ResetCodeExpire := 0;
      FDB.Touch(Idx);
      ClearWebCodeTries(-P^.ID);
      Exit('expired');
    end;
    { counted apart from those typed in the game (WebVerifyEmail), below 0: a code of a reset }
    if WebCodeTries(-P^.ID, False) >= MAX_CODE_ATTEMPTS then
      Exit('locked');
    if not ConstantTimeEquals(CodeHash(P^.ID, P^.PassSalt, Code), P^.ResetCodeHash) then
    begin
      if WebCodeTries(-P^.ID, True) >= MAX_CODE_ATTEMPTS then
        Exit('locked');
      Exit('wrong');
    end;
  end;
  if not SaveCredentials(Idx, 0, A, LowerCase(Hash), LowerCase(Salt), Iter, P^.Email) then
    Exit('busy');
  P^.PassHash := LowerCase(Hash);
  P^.PassSalt := LowerCase(Salt);
  P^.PassIter := Iter;
  P^.PassSetTime := SecNow;
  P^.ResetCodeHash := '';
  P^.ResetCodeExpire := 0;
  ClearWebCodeTries(-P^.ID);
  DropTrustedDevices(Idx, '', '');
  ForgetWrongPasswords(Idx);
  FDB.Touch(Idx);
  Kind := 'pass_changed';
  How := 'on the website';
  if Code <> '' then
  begin
    Kind := 'pass_reset';
    How := 'on the website with the code of an e-mail';
    for k := 0 to High(FAsks) do
      if FAsks[k].Id = P^.ID then
      begin
        FAsks[k].Done := True;
        FAsks[k].Ends := SecNow + 1 / 24;
      end;
  end;
  FHost.Audit(Format('account #%d (%s): password changed %s', [P^.ID, P^.ActiveName, How]));
  if P^.EmailVerified then
    SendNoticeMail(Idx, Kind, P^.Email, '', '');
  for k := 1 to MAX_PLAYERS do
    if Slots[k].InUse and (Slots[k].ProfileId = P^.ID) then
    begin
      if not Slots[k].Locked then
      begin
        Slots[k].GraceActionDone := False;
        Slots[k].LockSince := NowT;
        Slots[k].NextReminder := NowT + Max(5, FCfg^.LoginReminderSeconds) / DAY_SECONDS;
        Bind(k, Idx, False);
      end;
      Tell(k, 'This account has a new password, set on the website. Log in with it: /login <new password>', CLR_WARN);
    end;
  Result := 'changed';
end;

{ this computer asked for the e-mail the account's new password was set with }
function TIdentityManager.AskedAnew(Slot, Index: LongInt): Boolean;
var
  k: LongInt;
begin
  k := AskOf(Slot);
  Result := (k >= 0) and FAsks[k].Done and FDB.Valid(Index) and (FAsks[k].Id = FDB.Profiles[Index]^.ID);
end;

{ the address opens this account: a password, no Steam, and the address was confirmed }
function MailOpens(const P: TPlayerProfile; const Addr: AnsiString): Boolean;
begin
  Result := IsRegistered(P) and not IsRealSteam(P.ActiveSteam) and P.EmailVerified and (Addr <> '') and SameText(P.Email, Addr);
end;

{ the account with this confirmed address, the one played last; -1 = none. False: the shared accounts do not answer }
function TIdentityManager.AccountOfMail(const Addr: AnsiString; out Index: LongInt): Boolean;
var
  k: LongInt;
  A: TAccountAuth;
begin
  Result := True;
  Index := -1;
  if FDirectory <> nil then
    try
      Index := FDirectory.ByMail(Addr);
    except
      on E: Exception do
      begin
        DirectoryFailed(E.Message);
        Exit(False);
      end;
    end
  else
    for k := 0 to FDB.ProfileCount - 1 do
      if FDB.Valid(k) and MailOpens(FDB.Profiles[k]^, Addr) and
         ((Index < 0) or (FDB.Profiles[k]^.LastPlayedTime > FDB.Profiles[Index]^.LastPlayedTime)) then
        Index := k;
  if not FDB.Valid(Index) then
    Exit;
  Result := RefreshAccount(Index, A);
  if not Result or not MailOpens(FDB.Profiles[Index]^, Addr) then
    Index := -1;
end;

function TIdentityManager.AskedFrom(Slot: LongInt): AnsiString;
begin
  if Slots[Slot].Hwid = '' then
    Result := IntToStr(Slots[Slot].Serial)
  else
    Result := UpperCase(Slots[Slot].Hwid) + '|' + IpPrefix(Slots[Slot].IP);
end;

{ the code of an e-mail this computer waits for, -1 = none }
function TIdentityManager.AskOf(Slot: LongInt): LongInt;
begin
  Result := High(FAsks);
  while (Result >= 0) and ((FAsks[Result].From <> AskedFrom(Slot)) or (FAsks[Result].Ends < SecNow)) do
    Dec(Result);
end;

procedure TIdentityManager.NoteAsk(Slot, Id: LongInt; Hidden: Boolean);
var
  From: AnsiString;
  k, n: LongInt;
begin
  From := AskedFrom(Slot);
  n := 0;
  for k := 0 to High(FAsks) do
    if (FAsks[k].From <> From) and (FAsks[k].Ends >= SecNow) then
    begin
      FAsks[n] := FAsks[k];
      Inc(n);
    end;
  SetLength(FAsks, n + 1);
  FAsks[n].From := From;
  FAsks[n].Id := Id;
  FAsks[n].Hidden := Hidden;
  FAsks[n].Done := False;
  FAsks[n].Ends := SecNow + Max(1, FCfg^.MailCodeMinutes) / 1440;
end;

{ a code for a new password of account Index, to its confirmed address. False: it did not go out }
function TIdentityManager.SendReset(Slot, Index: LongInt): Boolean;
var
  P: PPlayerProfile;
  Code: AnsiString;
  k: LongInt;
begin
  P := FDB.Profiles[Index];
  Code := RandomCode(CODE_LENGTH);
  { a code that never left the server does not replace one that may be on its way }
  Result := SendCodeMail(Slot, Index, AUTH_MAIL_RESET, P^.Email, Code);
  if Result then
  begin
    P^.ResetCodeHash := CodeHash(P^.ID, P^.PassSalt, Code);
    P^.ResetCodeExpire := SecNow + Max(1, FCfg^.MailCodeMinutes) / 1440;
    { a new code gets five tries of its own }
    k := FailRecord(P^.ID, 'C', False);
    if k >= 0 then
    begin
      FFails[k].Count := 0;
      FFails[k].Since := SecNow;
    end;
    ClearWebCodeTries(-P^.ID);
    FHost.Audit(Format('account #%d (%s): password reset requested from %s', [P^.ID, P^.ActiveName, Slots[Slot].IP]));
  end;
  WipeString(Code);
end;

{ "/forgotpass <address>" on a computer the account has not been on: its confirmed address says which one is meant. The
  answer is the same whether there is such an account or not, and so is that of /resetpass to a wrong code. }
procedure TIdentityManager.ForgotByMail(Slot: LongInt; const Addr: AnsiString);
var
  Target, Id: LongInt;
  Msg: AnsiString;
begin
  if not MailsLeft(Slot, Msg) then
  begin
    Tell(Slot, Msg, CLR_WARN);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  if not AccountOfMail(Addr, Target) then
  begin
    Tell(Slot, 'Shared account database unavailable. Retry in a moment.', CLR_WARN);
    Exit;
  end;
  Id := 0;
  if FDB.Valid(Target) then
    Id := FDB.Profiles[Target]^.ID;
  { an address nobody has counts as an e-mail too }
  if (Id = 0) or not MailAllowed(Slot, Target, Msg) or not SendReset(Slot, Target) then
    MailsFromSource(Slot, True);
  { "accepted the e-mail" would tell that somebody has it }
  Slots[Slot].MailTag := 0;
  NoteAsk(Slot, Id, True);
  Tell(Slot, 'If an account here has this confirmed address, a code is on its way there (check the spam folder too).', CLR_GOOD);
  Tell(Slot, 'The e-mail says how to set the new password.', CLR_HINT);
end;

{ "/forgotpass": a code for a new password, sent to the confirmed e-mail address of the account. It is about the account
  of this computer, whether its player is logged in or not. On a new computer the game cannot know which one is meant:
  there the player types its address. }
procedure TIdentityManager.CmdForgotPass(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Target, Cur: LongInt;
  P: PPlayerProfile;
  Addr, Msg: AnsiString;
  A:TAccountAuth;
begin
  S := @Slots[Slot];
  if not FCfg^.MailEnabled then
  begin
    Tell(Slot, 'Password recovery by e-mail is not available here. Ask an admin.', CLR_BAD);
    Exit;
  end;
  Addr := '';
  if Length(W) > 1 then
    Addr := Trim(W[1]);
  if (Length(W) > 2) or ((Addr <> '') and (Pos('@', Addr) = 0)) then
  begin
    Tell(Slot, 'No name is needed: /forgotpass alone is about the account of this computer.', CLR_HINT);
    Tell(Slot, 'Your account is from another computer? /forgotpass <its e-mail address>', CLR_HINT);
    Exit;
  end;
  if (Addr <> '') and ((Length(Addr) > 64) or not IsValidEmail(Addr)) then
  begin
    Tell(Slot, 'This e-mail address is not valid.', CLR_BAD);
    Exit;
  end;
  Cur := ProfileIndex(Slot);
  if FDB.Valid(Cur) and IsRegistered(FDB.Profiles[Cur]^) then
    Target := Cur
  else
    Target := PasswordAccount(Slot);
  if FDB.Valid(Target) and not RefreshAccount(Target,A) then
  begin
    Tell(Slot,'Shared account database unavailable. Retry in a moment.',CLR_WARN);
    Exit;
  end;
  if (Addr <> '') and not (FDB.Valid(Target) and MailOpens(FDB.Profiles[Target]^, Addr)) then
  begin
    ForgotByMail(Slot, Addr);
    Exit;
  end;
  if not FDB.Valid(Target) or not IsRegistered(FDB.Profiles[Target]^) then
  begin
    Tell(Slot, 'No account of this computer has a password.', CLR_BAD);
    TellOtherComputer(Slot);
    Exit;
  end;
  P := FDB.Profiles[Target];
  if not P^.EmailVerified or (P^.Email = '') then
  begin
    if (Target = Cur) and not S^.Locked then
      Tell(Slot, 'This account has no confirmed e-mail address yet. First /setemail <address>, then /forgotpass.', CLR_BAD)
    else if ReportsOn then
      Tell(Slot, 'This account has no confirmed e-mail address. An admin can give it to you: /stolen', CLR_BAD)
    else
      Tell(Slot, 'This account has no confirmed e-mail address. Ask an admin for help.', CLR_BAD);
    Exit;
  end;
  if MovedTooSoon(P^, S^.Hwid, Msg) or not MailAllowed(Slot, Target, Msg) then
  begin
    Tell(Slot, Msg, CLR_WARN);
    Exit;
  end;
  if AuthThrottled(Slot) or not SendReset(Slot, Target) then
    Exit;
  NoteAsk(Slot, P^.ID, False);
  Tell(Slot, 'Password reset e-mail queued.', CLR_HINT);
end;

procedure TIdentityManager.CmdResetPass(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Target, k: LongInt;
  P: PPlayerProfile;
  Msg, Salt: AnsiString;
  Hidden: Boolean;
  A:TAccountAuth;
begin
  S := @Slots[Slot];
  if Length(W) <> 4 then
  begin
    Tell(Slot, 'Usage: /resetpass <code> <new password> <new password>', CLR_HINT);
    Exit;
  end;
  { the account this computer asked a code for (its player may have left the game to read the e-mail) - /login does not
    choose it - or, for a session waiting for /login on a registered account, that account }
  Target := -1;
  k := AskOf(Slot);
  Hidden := (k >= 0) and FAsks[k].Hidden;
  if k >= 0 then
    Target := FDB.IndexOfId(FAsks[k].Id);
  if Hidden and not FDB.Valid(Target) then
  begin
    Tell(Slot, BAD_RESET_CODE, CLR_BAD);
    Exit;
  end;
  if not FDB.Valid(Target) and S^.Locked then
    Target := ProfileIndex(Slot);
  if not RefreshAccount(Target,A) or not IsRegistered(FDB.Profiles[Target]^) then
  begin
    Tell(Slot, 'Request a code first: /forgotpass', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Target];
  if not IsCodeHash(P^.ResetCodeHash) or (P^.ResetCodeExpire < SecNow) then
  begin
    P^.ResetCodeHash := '';
    P^.ResetCodeExpire := 0;
    FDB.Touch(Target);
    if Hidden then
      Tell(Slot, BAD_RESET_CODE, CLR_BAD)
    else
      Tell(Slot, 'No valid reset code. Request a new one: /forgotpass', CLR_BAD);
    Exit;
  end;
  if not ConstantTimeEquals(CodeHash(P^.ID, P^.PassSalt, W[1]), P^.ResetCodeHash) then
  begin
    { wrong codes count on the account, from every session and every join: the fifth ends the code }
    k := FailRecord(P^.ID, 'C', True);
    Inc(FFails[k].Count);
    if FFails[k].Count >= MAX_CODE_ATTEMPTS then
    begin
      FFails[k].Count := 0;
      P^.ResetCodeHash := '';
      P^.ResetCodeExpire := 0;
      FDB.Touch(Target);
      FHost.Audit(Format('account #%d: password reset code ended after %d wrong codes, the last from %s',
        [P^.ID, MAX_CODE_ATTEMPTS, S^.IP]));
      Msg := 'Wrong code. The code is no longer valid. Request a new one: /forgotpass';
    end
    else
      Msg := Format('Wrong code (%d/%d).', [FFails[k].Count, MAX_CODE_ATTEMPTS]);
    if Hidden then
      Msg := BAD_RESET_CODE;
    Tell(Slot, Msg, CLR_BAD);
    Exit;
  end;
  if MovedTooSoon(P^, S^.Hwid, Msg) then
  begin
    Tell(Slot, Msg, CLR_WARN);
    Exit;
  end;
  if W[2] <> W[3] then
  begin
    Tell(Slot, 'The new passwords do not match.', CLR_BAD);
    Exit;
  end;
  if not ValidPassword(W[2], P^.ActiveName, Msg) then
  begin
    Tell(Slot, Msg, CLR_BAD);
    Exit;
  end;
  if AuthThrottled(Slot) then
    Exit;
  Salt := SecureRandomBytes(16);
  S^.PendingSalt := BytesToHex(Salt);
  S^.PendingIter := Max(1, FCfg^.PasswordIterations);
  SubmitHash(Slot, AUTH_RESETPASS, P^.ID, W[2], Salt, S^.PendingIter, '', '');
end;

procedure TIdentityManager.CmdAccount(Slot: LongInt; const W: TStringArray);
var
  S: ^TSlotIdentity;
  Idx, k, Trusted: LongInt;
  P: PPlayerProfile;
  Mail, Msg: AnsiString;
begin
  S := @Slots[Slot];
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) then
  begin
    Tell(Slot, 'Statistics are off for this session.', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Idx];
  if IsRealSteam(P^.ActiveSteam) then
  begin
    Tell(Slot, Format('Account #%d %s: Steam account, protected by Steam.', [P^.ID, P^.ActiveName]), CLR_GOOD);
    Exit;
  end;
  if IsHelper(P^) then
  begin
    Tell(Slot, Format('Account #%d %s stands in for your Steam account: Steam has not confirmed you yet.', [P^.ID, P^.ActiveName]),
      CLR_WARN);
    Tell(Slot, 'Points stand still on it. The rest goes to your Steam account when Steam answers, today or next time.', CLR_HINT);
    Exit;
  end;
  if not IsRegistered(P^) then
  begin
    Tell(Slot, Format('Account #%d %s belongs to this computer and has no password.', [P^.ID, P^.ActiveName]), CLR_HINT);
    Tell(Slot, 'Protect it with a password: /register <password> <password>', CLR_HINT);
    Exit;
  end;
  if S^.Locked then
  begin
    Tell(Slot, Format('Account #%d %s is registered - you are not logged in.', [P^.ID, P^.ActiveName]), CLR_WARN);
    Exit;
  end;
  if (Length(W) = 2) and SameText(W[1], 'untrust') then
  begin
    DropTrustedDevices(Idx, '', '');
    ForgetComputer(Idx, S^.Hwid);
    ShareLogout(Idx, '', 0);
    ShareLogout(Idx, S^.Hwid, 0);
    Tell(Slot, 'All computers will have to log in again, this one too at your next visit (/logout: now).', CLR_GOOD);
    Exit;
  end;
  { the owner decides whether this account may skip the password on a known computer }
  if (Length(W) >= 2) and SameText(W[1], 'trust') then
  begin
    if not FCfg^.TrustedDevicesEnabled then
    begin
      Tell(Slot, 'This server never remembers computers: the password is always needed.', CLR_HINT);
      Exit;
    end;
    if not FCfg^.AllowTrustChoice then
    begin
      Tell(Slot, 'Only the server admin can change that here.', CLR_WARN);
      Exit;
    end;
    if Length(W) < 3 then
    begin
      Tell(Slot, 'Usage: /account trust on   (skip the password on a computer you logged in from)', CLR_HINT);
      Tell(Slot, '       /account trust off  (ask for the password every time, on every computer)', CLR_HINT);
      Exit;
    end;
    if SameText(W[2], 'off') then
    begin
      P^.NoTrustedDevices := True;
      DropTrustedDevices(Idx, '', '');
      ShareLogout(Idx, '', 1);
      FDB.Touch(Idx);
      FHost.Audit(Format('account #%d (%s): trusted computers turned off', [P^.ID, P^.ActiveName]));
      Tell(Slot, 'Done: this account always asks for the password, on every computer.', CLR_GOOD);
    end
    else if SameText(W[2], 'on') then
    begin
      P^.NoTrustedDevices := False;
      ShareLogout(Idx, '', 2);
      AddTrustedDevice(Idx, S^.Hwid, S^.IP);
      FDB.Touch(Idx);
      FHost.Audit(Format('account #%d (%s): trusted computers turned on', [P^.ID, P^.ActiveName]));
      if DeviceTrusted(P^, S^.Hwid, S^.IP) then
        Tell(Slot, Format('Done: this computer stays trusted for %d day(s).', [FCfg^.TrustedDeviceDays]), CLR_GOOD)
      else
        Tell(Slot, 'Done, but this server remembers no computer: the password is needed every time.', CLR_HINT);
    end
    else
      Tell(Slot, 'Usage: /account trust on | /account trust off', CLR_HINT);
    Exit;
  end;
  Trusted := 0;
  for k := 0 to High(P^.TrustedDevices) do
    if (P^.TrustedDevices[k].Expire >= SecNow) and (P^.TrustedDevices[k].LastUsed >= P^.PassSetTime) then
      Inc(Trusted);
  if P^.Email = '' then
    Mail := 'no confirmed e-mail'
  else
    Mail := MaskEmail(P^.Email);
  Tell(Slot, Format('Account #%d %s: registered, %s, %d trusted computer(s).', [P^.ID, P^.ActiveName, Mail, Trusted]), CLR_GOOD);
  if MailRule and NeedsEmail(P^) and (P^.MailDue > 0) then
    Tell(Slot, 'The password is removed ' + MailDayText(P^) + ' unless you confirm an address: /setemail <address>', CLR_WARN);
  if not FCfg^.TrustedDevicesEnabled then
    Tell(Slot, 'This server never remembers computers: the password is needed every time.', CLR_HINT)
  else if P^.NoTrustedDevices then
    Tell(Slot, 'Trusted computers: off for this account (the password is needed every time).', CLR_HINT)
  else
    Tell(Slot, Format('Trusted computers: on, %d day(s), same network required: %s.',
      [FCfg^.TrustedDeviceDays, BoolToStr(FCfg^.TrustDeviceSameIP, 'yes', 'no')]), CLR_HINT);
  Msg := '/changepass  /logout';
  if FCfg^.MailEnabled then Msg := Msg + '  /setemail';
  if FCfg^.TrustedDevicesEnabled then
  begin
    Msg := Msg + '  /account untrust';
    if FCfg^.AllowTrustChoice then Msg := Msg + '  /account trust on|off';
  end;
  Tell(Slot, Msg, CLR_HINT);
end;

{ "/logout": this computer opens the account without its password no more, on every server of the network, and its player
  is a spectator from now on, whatever UnauthenticatedAction says: nobody logs out to play without the statistics. }
procedure TIdentityManager.CmdLogout(Slot: LongInt);
var
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  Idx: LongInt;
begin
  S := @Slots[Slot];
  Idx := ProfileIndex(Slot);
  if not FDB.Valid(Idx) then
  begin
    Tell(Slot, 'Statistics are off for this session.', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Idx];
  if not IsRegistered(P^) then
  begin
    Tell(Slot, 'This account has no password, so there is nothing to log out of. Set one: /register <password> <password>',
      CLR_HINT);
    Exit;
  end;
  if S^.Locked then
  begin
    Tell(Slot, 'You are not logged in.', CLR_HINT);
    Exit;
  end;
  ForgetComputer(Idx, S^.Hwid);
  ShareLogout(Idx, S^.Hwid, 0);
  P^.LastPlayedTime := NowT;
  Bind(Slot, Idx, False);
  S^.LockSince := NowT;
  S^.NextReminder := NowT + Max(5, FCfg^.LoginReminderSeconds) / DAY_SECONDS;
  S^.GraceActionDone := True;
  S^.SpecByLogin := True;
  FHost.Audit(Format('account #%d (%s): logout from %s', [P^.ID, P^.ActiveName, S^.IP]));
  Tell(Slot, 'Logged out: this computer asks for the password now. To play on: /login <password>', CLR_GOOD);
  FHost.ForceSpectator(Slot);
end;

{ ---------------- service results ---------------- }

procedure TIdentityManager.HandleServiceResult(const R: TServiceResult);
var
  Slot, Idx, k, Iter: LongInt;
  S: ^TSlotIdentity;
  P: PPlayerProfile;
  SaltHex, Why, OldMail: AnsiString;
  Op: TAdminOp;
  Found: Boolean;
  A:TAccountAuth;
begin
  if R.Kind = svMail then
  begin
    Slot := R.Slot;
    if (Slot >= 1) and (Slot <= MAX_PLAYERS) and Slots[Slot].InUse and (R.Tag <> 0) and
        (Slots[Slot].MailTag = R.Tag) then
    begin
      Slots[Slot].MailTag := 0;
      { 'queued' - the website sends it (Method = website), in a few seconds }
      if R.Ok and (R.Message = 'queued') then
        Why := 'The website is sending the'
      else
        Why := 'Mail service accepted the';
      if not R.Ok then
        Tell(Slot, 'Sending the e-mail failed. Try again later.', CLR_BAD)
      else if R.Op = AUTH_MAIL_VERIFY then
        Tell(Slot, Why + ' verification e-mail. Type /verifyemail <code> when it arrives (check the spam folder too).', CLR_GOOD)
      else if R.Op = AUTH_MAIL_RESET then
        Tell(Slot, Why + ' password reset e-mail. It says how to set the new password (check the spam folder too).', CLR_GOOD);
    end;
    if not R.Ok then
      FHost.Audit('mail: delivery failed: ' + R.Message);
    Exit;
  end;
  { the service thread answers every webhook too: the console says when one did not arrive }
  if R.Kind = svHttpPost then
  begin
    if not R.Ok then
    begin
      Why := R.Message;
      if Why = '' then
        Why := 'curl ended with an error';
      FHost.Tell(0, '[ZitroStats] webhook not delivered: ' + Why, CLR_BAD);
    end;
    Exit;
  end;
  if R.Kind = svSql then
  begin
    ClaimSent(R);
    Exit;
  end;
  if R.Kind <> svHash then
    Exit;

  if R.Op = AUTH_ADMINSET then
  begin
    Found := False;
    for k := 0 to High(FAdminOps) do
      if FAdminOps[k].Tag = R.Tag then
      begin
        Op := FAdminOps[k];
        FAdminOps[k] := FAdminOps[High(FAdminOps)];
        SetLength(FAdminOps, Length(FAdminOps) - 1);
        Found := True;
        Break;
      end;
    Idx := FDB.IndexOfId(R.ProfileId);
    if Found and R.Ok and FDB.Valid(Idx) then
    begin
      P := FDB.Profiles[Idx];
      if not SaveCredentials(Idx,0,Op.Account,R.Hash,Op.SaltHex,Op.Iterations,P^.Email,True) then Exit;
      FDB.BeginIdentityChange(Idx);
      P^.PassHash := R.Hash;
      P^.PassSalt := Op.SaltHex;
      P^.PassIter := Op.Iterations;
      P^.PassSetTime := SecNow;
      P^.TrustedDevices := nil;
      P^.LoginFailCount := 0;
      P^.LoginLockUntil := 0;
      FDB.EndIdentityChange(Idx);
      FDB.Touch(Idx);
      { every storage mode, not only the shared account directory - a password an admin sets to take
        an account back ends the sessions logged in with the old one (Steam accounts get no password) }
      for k:=1 to MAX_PLAYERS do
        if Slots[k].InUse and (Slots[k].ProfileId=P^.ID) then begin
          Slots[k].GraceActionDone:=False; Slots[k].LockSince:=NowT; Slots[k].NextReminder:=NowT;
          Bind(k,Idx,False);
          Tell(k, 'The password of this account was changed by an admin. Log in again: /login <password>', CLR_WARN);
        end;
      FHost.Audit(Format('account #%d (%s): password set by an admin', [P^.ID, P^.ActiveName]));
      if P^.EmailVerified then
        SendNoticeMail(Idx, 'pass_admin', P^.Email, '', '');
    end;
    Exit;
  end;

  Slot := R.Slot;
  if (Slot < 1) or (Slot > MAX_PLAYERS) then
    Exit;
  S := @Slots[Slot];
  if not S^.InUse or (S^.PendingTag <> R.Tag) then
    Exit; { the player left, or the request belongs to an earlier session }
  S^.PendingTag := 0;
  SaltHex := S^.PendingSalt;
  S^.PendingSalt := '';
  Iter := Max(1, S^.PendingIter);
  S^.PendingIter := 0;
  { Steam answered while the password was checked: the session plays its Steam account now, and that one is
    never merged into the account of a computer }
  if IsSteamSession(Slot) and (R.Op <> AUTH_CLAIM) then
  begin
    LoginEnd(Slot);
    Tell(Slot, STEAM_NEEDS_NO_PASSWORD, CLR_HINT);
    Exit;
  end;
  Idx := FDB.IndexOfId(R.ProfileId);
  if not R.Ok or not FDB.Valid(Idx) then
  begin
    LoginEnd(Slot);
    Tell(Slot, 'The account changed meanwhile, please try again.', CLR_BAD);
    Exit;
  end;
  P := FDB.Profiles[Idx];
  if (FDirectory<>nil) and (not RefreshAccount(Idx,A) or (S^.PendingAccount.Id<>A.Id) or
       (S^.PendingAccount.Revision<>A.Revision)) then begin
    LoginEnd(Slot);
    Tell(Slot,'The account changed or is unavailable. Retry the command.',CLR_WARN);
    Exit;
  end;
  case R.Op of
    AUTH_REGISTER:
      begin
        if IsRegistered(P^) or (ProfileIndex(Slot) <> Idx) or S^.Locked then
          Exit;
        if not SaveCredentials(Idx,Slot,A,R.Hash,SaltHex,Iter,'') then Exit;
        FDB.BeginIdentityChange(Idx);
        P^.PassHash := R.Hash;
        P^.PassSalt := SaltHex;
        P^.PassIter := Iter;
        P^.PassSetTime := SecNow;
        P^.LoginFailCount := 0;
        P^.LoginLockUntil := 0;
        P^.MailDue := 0;
        { an account with a password goes nowhere by itself }
        P^.SteamClaim := '';
        FDB.EndIdentityChange(Idx);
        AddTrustedDevice(Idx, S^.Hwid, S^.IP);
        FDB.Touch(Idx);
        FHost.Audit(Format('account #%d (%s): registered from %s', [P^.ID, P^.ActiveName, S^.IP]));
        { the computer is remembered only when the server and the account allow it }
        if DeviceTrusted(P^, S^.Hwid, S^.IP) then
          Tell(Slot, Format('Registered! This computer stays logged in for %d days.', [FCfg^.TrustedDeviceDays]), CLR_GOOD)
        else
          Tell(Slot, 'Registered! Log in with /login <password> every time you join.', CLR_GOOD);
        if MailRule and TakeMailDue(Idx, A) then
          Tell(Slot, 'Now add an e-mail: /setemail <address>. Without a confirmed one this password is removed ' +
            MailDayText(P^) + '.', CLR_WARN)
        else if FCfg^.MailEnabled then
          Tell(Slot, 'Add an e-mail for password recovery: /setemail <address>', CLR_HINT);
        MailHintLater(Slot);
      end;
    AUTH_LOGIN:
      begin
        if IsRegistered(P^) and ConstantTimeEquals(R.Hash, P^.PassHash) then
        begin
          LoginEnd(Slot);
          if (ProfileIndex(Slot) = Idx) and not S^.Locked then
            Tell(Slot, 'You are already logged in.', CLR_GOOD)
          else if AskedAnew(Slot, Idx) and MovedTooSoon(P^, S^.Hwid, Why) then
            Tell(Slot, Why, CLR_WARN)
          else
          begin
            { as /resetpass: the account comes to a computer it does not know }
            if AskedAnew(Slot, Idx) and not KnowsComputer(P^, S^.Hwid) then
              P^.MovedAt := SecNow;
            LoginSucceeded(Slot, Idx);
          end;
        end
        else if not NextLogin(Slot) then
        begin
          Idx := FDB.IndexOfId(S^.LoginTargetId);
          if FDB.Valid(Idx) and IsRegistered(FDB.Profiles[Idx]^) then
            LoginFailed(Slot, Idx, 'Wrong password.');
        end;
      end;
    AUTH_CLAIM:
      ClaimMade(Slot, Idx, R, SaltHex, Iter);
    AUTH_CHANGEPASS:
      begin
        if not IsRegistered(P^) or (ProfileIndex(Slot) <> Idx) or S^.Locked then
          Exit;
        if not ConstantTimeEquals(R.Hash, P^.PassHash) then
        begin
          LoginFailed(Slot, Idx, 'The current password is wrong.');
          Exit;
        end;
        if not SaveCredentials(Idx,Slot,A,R.Hash2,SaltHex,Iter,P^.Email) then Exit;
        P^.PassHash := R.Hash2;
        P^.PassSalt := SaltHex;
        P^.PassSetTime := SecNow;
        { the rounds the new hash was made with (the settings' at the request) }
        P^.PassIter := Iter;
        DropTrustedDevices(Idx, S^.Hwid, S^.IP);
        FDB.Touch(Idx);
        FHost.Audit(Format('account #%d (%s): password changed from %s', [P^.ID, P^.ActiveName, S^.IP]));
        if P^.EmailVerified then
          SendNoticeMail(Idx, 'pass_changed', P^.Email, S^.IP, '');
        Tell(Slot, 'Password changed. Other computers must log in again.', CLR_GOOD);
      end;
    AUTH_REMOVEPASS:
      begin
        if not IsRegistered(P^) or (ProfileIndex(Slot) <> Idx) or S^.Locked then
          Exit;
        if not ConstantTimeEquals(R.Hash, P^.PassHash) then
        begin
          LoginFailed(Slot, Idx, 'The password is wrong.');
          Exit;
        end;
        if not SaveCredentials(Idx,Slot,A,'','',0,'') then Exit;
        OldMail := '';
        if P^.EmailVerified then
          OldMail := P^.Email;
        P^.Email:=''; P^.EmailVerified:=False;
        P^.PassHash := '';
        P^.PassSalt := '';
        P^.PassIter := 0;
        P^.PassSetTime := 0;
        P^.ResetCodeHash := '';
        P^.ResetCodeExpire := 0;
        P^.MailDue := 0;
        { the account goes by its computer from now on: no other one is known to it }
        FDB.BeginIdentityChange(Idx);
        P^.TrustedDevices := nil;
        FDB.EndIdentityChange(Idx);
        FDB.Touch(Idx);
        FHost.Audit(Format('account #%d (%s): password removed from %s', [P^.ID, P^.ActiveName, S^.IP]));
        if OldMail <> '' then
          SendNoticeMail(Idx, 'pass_removed', OldMail, S^.IP, '');
        Tell(Slot, 'Password removed. Anyone on this computer now plays on this account.', CLR_WARN);
        Tell(Slot, 'Protect it again any time with /register <password> <password>.', CLR_HINT);
      end;
    AUTH_RESETPASS:
      begin
        if not IsRegistered(P^) then
          Exit;
        if not SaveCredentials(Idx,Slot,A,R.Hash,SaltHex,Iter,P^.Email) then Exit;
        P^.PassHash := R.Hash;
        P^.PassSalt := SaltHex;
        P^.PassIter := Iter;
        P^.PassSetTime := SecNow;
        if not KnowsComputer(P^, S^.Hwid) then
          P^.MovedAt := SecNow;
        DropTrustedDevices(Idx, '', '');
        P^.ResetCodeHash := '';
        P^.ResetCodeExpire := 0;
        FDB.Touch(Idx);
        FHost.Audit(Format('account #%d (%s): password reset by e-mail code from %s', [P^.ID, P^.ActiveName, S^.IP]));
        if P^.EmailVerified then
          SendNoticeMail(Idx, 'pass_reset', P^.Email, S^.IP, '');
        { a session still logged in with the old password ends here - the owner who recovered the
          account gets in (LoginSucceeded refuses an account another session plays unlocked) }
        for k := 1 to MAX_PLAYERS do
          if (k <> Slot) and Slots[k].InUse and (Slots[k].ProfileId = P^.ID) and not Slots[k].Locked then
          begin
            Slots[k].GraceActionDone := False;
            Slots[k].LockSince := NowT;
            Slots[k].NextReminder := NowT;
            Bind(k, Idx, False);
            Tell(k, 'The password of this account was reset by e-mail. Log in again: /login <password>', CLR_WARN);
          end;
        Tell(Slot, 'Your password has been reset.', CLR_GOOD);
        LoginSucceeded(Slot, Idx);
      end;
  end;
end;

{ ---------------- admin ---------------- }

function TIdentityManager.AdminSetPassword(Index: LongInt; const Password: AnsiString; out Msg: AnsiString): Boolean;
var
  Salt: AnsiString;
  n: LongInt;
  A:TAccountAuth;
begin
  Result := False;
  if not FDB.Valid(Index) then
  begin
    Msg := 'No such account.';
    Exit;
  end;
  if IsRealSteam(FDB.Profiles[Index]^.ActiveSteam) then
  begin
    Msg := 'Steam accounts have no password.';
    Exit;
  end;
  if not ValidPassword(Password, FDB.Profiles[Index]^.ActiveName, Msg) then
    Exit;
  if not RefreshAccount(Index,A) then begin Msg:='Shared account database is unavailable.'; Exit; end;
  Salt := SecureRandomBytes(16);
  if not SubmitHash(0, AUTH_ADMINSET, FDB.Profiles[Index]^.ID, Password, Salt, FCfg^.PasswordIterations, '', '') then
  begin
    Msg := 'The service thread is busy, try again.';
    Exit;
  end;
  n := Length(FAdminOps);
  SetLength(FAdminOps, n + 1);
  FAdminOps[n].Tag := FNextTag;
  FAdminOps[n].Account:=A;
  FAdminOps[n].ProfileId := FDB.Profiles[Index]^.ID;
  FAdminOps[n].SaltHex := BytesToHex(Salt);
  FAdminOps[n].Iterations := Max(1, FCfg^.PasswordIterations);
  Msg := Format('Setting the password of #%d...', [FDB.Profiles[Index]^.ID]);
  Result := True;
end;

procedure TIdentityManager.AccountMerged(ProfileId: LongInt; const Born: TDateTime);
begin
  if FDirectory = nil then
    Exit;
  try
    FDirectory.Merged(ProfileId, Born);
  except
    on E: Exception do
      DirectoryFailed(E.Message);
  end;
end;

function TIdentityManager.AdminUnregister(Index: LongInt):Boolean;
var
  P: PPlayerProfile;
  OldMail: AnsiString;
  A:TAccountAuth;
begin
  Result:=False;
  if not RefreshAccount(Index,A) then Exit;
  if IsRealSteam(FDB.Profiles[Index]^.ActiveSteam) then Exit;
  if not SaveCredentials(Index,0,A,'','',0,'',True) then Exit;
  Result:=True;
  P := FDB.Profiles[Index];
  OldMail := '';
  if P^.EmailVerified then
    OldMail := P^.Email;
  ClearPassword(Index);
  FHost.Audit(Format('account #%d (%s): registration removed by an admin', [P^.ID, P^.ActiveName]));
  if OldMail <> '' then
    SendNoticeMail(Index, 'mail_removed', OldMail, '', '');
end;

procedure TIdentityManager.CloseClaim(Index: LongInt; const Key: AnsiString);
var
  C: TAccountClaims;
  k, n: LongInt;
begin
  if not FDB.Valid(Index) then
    Exit;
  if (Key <> '') and (Copy(FDB.Profiles[Index]^.ClaimOut, 1, Length(Key)) = Key) then
  begin
    FDB.Profiles[Index]^.ClaimOut := '';
    FDB.Touch(Index);
  end;
  C := ReadClaims(FDB.Profiles[Index]^, SecNow);
  n := 0;
  for k := 0 to High(C) do
    if C[k].Key <> Key then
    begin
      C[n] := C[k];
      Inc(n);
    end;
  if n = Length(C) then
    Exit;
  SetLength(C, n);
  WriteClaims(FDB.Profiles[Index]^, C);
  FDB.Touch(Index);
end;

procedure TIdentityManager.ForgetClaim(const Key: AnsiString);
var
  k: LongInt;
begin
  if Key <> '' then
    for k := 0 to FDB.ProfileCount - 1 do
      if FDB.Valid(k) and ((Pos(Key, FDB.Profiles[k]^.Claims) > 0) or (Pos(Key, FDB.Profiles[k]^.ClaimOut) > 0)) then
        CloseClaim(k, Key);
end;

function TIdentityManager.ClaimTold(Index: LongInt; const Key: AnsiString; out Why: AnsiString; Mine: Boolean): Boolean;
var
  P: PPlayerProfile;
  C: TAccountClaims;
  One: TAccountClaim;
  Facts: TStringArray;
  Row: AnsiString;
  From, k, n: LongInt;

  function Has(const Lines: AnsiString): Boolean;
  var
    L: TAccountClaims;
    j: LongInt;
  begin
    Result := False;
    if (Lines = '') or (Pos(Key, Lines) = 0) then
      Exit;
    L := ReadClaimLines(Lines, SecNow);
    for j := 0 to High(L) do
      if L[j].Key = Key then
      begin
        One := L[j];
        Exit(True);
      end;
  end;

begin
  Result := False;
  Why := 'there is no such account any more';
  if not FDB.Valid(Index) then
    Exit;
  P := FDB.Profiles[Index];
  { where the report is kept: with this account, with the one it was sent from, or with one its player chose before }
  Why := 'the game does not know this report any more';
  One := Default(TAccountClaim);
  From := Index;
  if (Key = '') or not Has(P^.Claims) then
  begin
    From := FDB.ProfileCount - 1;
    while (From >= 0) and not (FDB.Valid(From) and (Has(FDB.Profiles[From]^.ClaimOut) or Has(FDB.Profiles[From]^.Claims))) do
      Dec(From);
    if (Key = '') or (From < 0) then
      Exit;
    Why := 'the account belongs to Steam';
    if IsRealSteam(P^.ActiveSteam) or IsHelper(P^) then
      Exit;
    Why := 'the report was sent from this very account';
    if (From = Index) or (not IsRegistered(P^) and SameText(ClaimPart(P^.ActiveHWID), One.Hwid)) then
      Exit;
  end;
  C := ReadClaims(P^, SecNow);
  if Mine then
    One.First := UNIX_EPOCH;
  if From = Index then
  begin
    for k := 0 to High(C) do
      if C[k].Key = Key then
      begin
        C[k].Told := True;
        C[k].First := One.First;
      end;
    WriteClaims(P^, C);
    FDB.Touch(Index);
  end
  else
  begin
    { one report about an account from the same network, as in ClaimMade }
    n := 0;
    for k := 0 to High(C) do
      if C[k].Net <> One.Net then
      begin
        C[n] := C[k];
        Inc(n);
      end;
    Why := 'other reports about this account wait already';
    if n >= MAX_CLAIMS then
      Exit;
    CloseClaim(From, Key);
    One.Told := True;
    SetLength(C, n + 1);
    C[n] := One;
    WriteClaims(P^, C);
    FDB.Touch(Index);
    NoteLastPlace(Index);
    FHost.Audit(Format('account #%d (%s): reported as taken over from the network %s, chosen on the website (report %s)', [P^.ID,
      P^.ActiveName, One.Net, Key]));
    FHost.TellAdmins(Format('[ZitroStats] a player reports that somebody took over the account #%d %s (website: Admin -> Lost accounts).',
      [P^.ID, P^.ActiveName]));
  end;
  Why := '';
  Result := True;
  { what the panel shows beside the report, and with it that the game knows the account }
  Facts := ReportFacts(Index, One.Hwid, One.Net);
  Row := '';
  for k := 0 to High(Facts) do
    Row := Row + ',' + FACT_COLUMNS[k] + '=' + Facts[k];
  if ReportsOn then
    SubmitSql(0, 0, 0, 0, [REPORTS_TABLE, 'UPDATE zs_web_account_reports SET ' + Copy(Row, 2, MaxInt) + ' WHERE server_id=' +
      IntToStr(FCfg^.MySQLServerID) + ' AND claim=' + MyStr(Key) + ' AND profile_id=' + IntToStr(P^.ID) + ' AND registered=0']);
end;

{ Whoever got into an account a moment ago must not take it away for good: not while somebody says that it is theirs, and
  not with a password younger than NewComputerDays - unless the account has been played from the same network for as long
  (NetSince), or the player asks from one it has been played from (Known: the website looks it up in zs_account_places). An
  admin moves it at any time (/zs_merge, Admin -> Server data). }
function TIdentityManager.MoveRefused(Index: LongInt; Known: Boolean): AnsiString;
var
  P: PPlayerProfile;
  A: TAccountAuth;
begin
  Result := '';
  if not FDB.Valid(Index) then
    Exit;
  { the password or the address may be from another server of the same database, since the last visit here }
  if not RefreshAccount(Index, A) then
    Exit('the shared accounts do not answer');
  P := FDB.Profiles[Index];
  if Length(ReadClaims(P^, SecNow)) > 0 then
    Exit(Format('somebody reported #%d as lost', [P^.ID]));
  { the website asks the owner by e-mail (lib/profile_links.php); without a confirmed address nobody was asked }
  if IsRegistered(P^) and (not P^.EmailVerified or (P^.Email = '')) then
    Exit(Format('#%d has no confirmed e-mail address', [P^.ID]));
  Known := Known or (P^.NetSince <= 0) or (SecNow - P^.NetSince >= FCfg^.NewComputerDays);
  if not Known and IsRegistered(P^) and (SecNow < P^.PassSetTime + FCfg^.NewComputerDays) then
    Result := Format('the password of #%d is new, it can move from %s', [P^.ID,
      FormatDateTime('yyyy-mm-dd hh:nn', UtcToLocal(P^.PassSetTime + FCfg^.NewComputerDays))]);
end;

function TIdentityManager.ReturnAccount(Index: LongInt; const Key: AnsiString; out Why: AnsiString): Boolean;
var
  P: PPlayerProfile;
  A: TAccountAuth;
  C: TAccountClaims;
  D: TTrustedDevice;
  i, k: LongInt;
begin
  Result := False;
  Why := 'there is no such account any more';
  if not FDB.Valid(Index) then
    Exit;
  P := FDB.Profiles[Index];
  Why := 'the account belongs to Steam';
  if IsRealSteam(P^.ActiveSteam) then
    Exit;
  C := ReadClaims(P^, SecNow);
  i := High(C);
  while (i >= 0) and (C[i].Key <> Key) do
    Dec(i);
  Why := 'the game does not know this report any more';
  if i < 0 then
    Exit;
  Why := 'the shared accounts do not answer, or their policy leaves passwords to their owner';
  if not RefreshAccount(Index, A) or not SaveCredentials(Index, 0, A, C[i].Hash, C[i].Salt, C[i].Iterations, '', True) then
    Exit;
  D := Default(TTrustedDevice);
  D.HWID := C[i].Hwid;
  D.IPPrefix := C[i].Net;
  D.LastUsed := SecNow;
  FDB.BeginIdentityChange(Index);
  P^.PassHash := C[i].Hash;
  P^.PassSalt := C[i].Salt;
  P^.PassIter := C[i].Iterations;
  P^.PassSetTime := SecNow;
  { what the other person set goes: the address, the codes, the computers }
  P^.Email := '';
  P^.EmailVerified := False;
  P^.EmailPending := '';
  P^.EmailCodeHash := '';
  P^.EmailCodeExpire := 0;
  P^.ResetCodeHash := '';
  P^.ResetCodeExpire := 0;
  P^.MailDue := 0;
  P^.LoginFailCount := 0;
  P^.LoginLockUntil := 0;
  P^.NoTrustedDevices := False;
  P^.TrustedDevices := nil;
  { the computer of the report is the account's now, but nobody logged in there yet: its player goes on with the
    account they got meanwhile until they type the code }
  P^.ActiveIP := '';
  P^.NetSince := 0;
  P^.MovedAt := 0;
  P^.Claims := '+' + IntToStr(Round((C[i].First - UNIX_EPOCH) * DAY_SECONDS)) + #10;
  FDB.EndIdentityChange(Index);
  FDB.SetActiveIdentity(Index, '', D.HWID, '');
  if FDirectory <> nil then
    try
      FDirectory.NoteComputer(P^, D.HWID, D.IPPrefix);
    except
      on E: Exception do
        DirectoryFailed(E.Message);
    end;
  { whoever plays it now has to know the code }
  for k := 1 to MAX_PLAYERS do
    if Slots[k].InUse and (Slots[k].ProfileId = P^.ID) then
    begin
      Slots[k].GraceActionDone := False;
      Slots[k].LockSince := NowT;
      Slots[k].NextReminder := NowT;
      Bind(k, Index, False);
    end
    else if Slots[k].InUse and Slots[k].Human and SameText(Slots[k].Hwid, D.HWID) and (IpPrefix(Slots[k].IP) = D.IPPrefix) then
      TellGivenBack(k, Index);
  Why := '';
  Result := True;
end;

end.
