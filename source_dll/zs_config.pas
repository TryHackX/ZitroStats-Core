unit zs_config;

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util;

const
  { [MySQL] Engine }
  MYSQL_LOCAL = 0;
  MYSQL_MIRROR = 1;
  MYSQL_SHARED = 2;
  MYSQL_PRIMARY = 3;

  MAX_TIERS = 16;

  { [MapVote] command switches (TZSConfig.MapVoteCommands) }
  MVC_VOTE = 1;            { !v, !vote }
  MVC_NEXTMAP = 2;         { !nextmap }
  MVC_LASTMAP = 4;         { !lastmap, !votelast, !votelastmap }
  MVC_RANDOMMAP = 8;       { !randommap }
  MVC_MAP = 16;            { !map, !map <part> }
  MVC_VOTEMAP = 32;        { !votemap <part> }
  MVC_SLASHVOTEMAP = 64;   { /votemap <part> (and the vote menu and F12 of the clients) }
  MVC_MAPS = 128;          { !maps }
  MVC_ALLMAPS = 256;       { !allmaps }
  MVC_SEARCHMAP = 512;     { !searchmap }
  MVC_LISTS = 1024;        { !lists, !list (!maplistid), !randomlist: the map lists of the website }
  MVC_RESFLAG = 2048;      { !resflag: a vote to put the flags back in their bases }
  MVC_ALL = 4095;
  { [Sprees]: the levels of a kill streak, and where the message of each goes }
  MAX_SPREE_LEVELS = 12;
  SPREE_OFF = 0;
  SPREE_CHAT = 1;
  SPREE_BIGTEXT = 2;
  SPREE_BOTH = 3;

type
  TRankTier = record
    Name: AnsiString;
    MinPoints: LongInt;
    MinRating: Single;
    MinGlicko: Single;
    MinOpenSkill: Single;
    MinMmr: Single;
    Color: LongInt;
  end;

  { a level of [Sprees]: a streak that reaches Kills kills (1 to SPREE_MAX_KILLS) }
  TSpreeLevel = record
    Kills: LongInt;
    Name: AnsiString;
    Style: LongInt;           { SPREE_* }
    Text: AnsiString;         { %s = the player, %d = the kills }
  end;

  { the limits after which data is deleted for good; one with a wrong or empty value deletes nothing (0) until it is
    fixed, and /zs_reload keeps the one in effect before (KeepLimits) }
  TZSLimit = (zlFightLog, zlMatrixPrune, zlMatrixMapPrune, zlBackupKeep, zlBackupDays, zlDemoKeep, zlReplayKeep);
  TZSLimits = set of TZSLimit;

  TZSConfig = record
    { paths }
    ScriptDir: AnsiString;
    DataPath: AnsiString;
    LogPath: AnsiString;
    ShortVisitDays: LongInt;           { short-visits.log keeps its lines this many days, 0 = no log }
    SnapshotFile: AnsiString;
    JournalFile: AnsiString;
    BackupPath: AnsiString;
    LegacyAccountsBin: AnsiString;
    LegacyMapsBin: AnsiString;
    LegacyAccountsDb: AnsiString;
    LegacyMapsDb: AnsiString;
    LegacyServerRecords: AnsiString;
    SourceCodepage: LongInt;

    { persistence }
    JournalFlushSeconds: LongInt;
    CompactIntervalMinutes: LongInt;
    CompactJournalMB: LongInt;
    AutoBackupDays: LongInt;
    BackupKeep: LongInt;
    { the backups before an operation, the manual ones and the copies of settings.ini go after
      this many days (0 = never); the newest ones always stay }
    BackupDays: LongInt;
    RestoreOnDamage: Boolean;

    { why nothing may be saved with this file, '' = it may: the file cannot be read, or its [MySQL] leaves it open
      where the statistics belong. Counts at the start of the server only }
    NoSave: AnsiString;
    { the Engine or ServerID that is none, '' = both are right (or the number is not needed): a mirror makes no copy
      then, and /zs_reload keeps the running [MySQL] (KeepMySQL) }
    MySQLWrong: AnsiString;
    { [Mail] Method = website is switched on in the file, but stopped with the copy that MySQLWrong stopped }
    MailWaits: Boolean;
    { [MySQL] Engine: local (files only), mirror (files, and a copy in MySQL for websites and for
      the Shared switches), mysql (one database for every server, zs_sqldb) or mysql-primary (this
      server's records in the database, zs_primary). MySQLEnabled is the copy for websites. }
    MySQLEngine: LongInt;
    MySQLEngineGiven: Boolean;
    MySQLSyncSeconds: LongInt;
    MySQLEnabled: Boolean;
    MySQLHost: AnsiString;
    MySQLPort: LongInt;
    MySQLDatabase: AnsiString;
    MySQLUser: AnsiString;
    MySQLPassword: AnsiString;
    { the RSA public key of the database server (PEM file or text), for the full password check of
      caching_sha2_password and sha256_password without TLS; empty: taken from a local server only }
    MySQLServerPublicKey: AnsiString;
    MySQLServerID: LongInt;
    MySQLMirrorSeconds: LongInt;
    MySQLFullJson: Boolean;
    { Engine = mysql and mysql-primary: the tables of the website are written as well (zs_players, zs_maps,
      zs_server, the climb tables, the decisions of the website) - the copy of Engine = mirror, without its Shared
      switches (the shared database adds the servers up itself) }
    MySQLWebsiteTables: Boolean;
    { what the servers of one database add up ([MySQL] Shared...) }
    MySQLShareProfiles: Boolean;
    MySQLShareRankings: Boolean;
    MySQLShareMaps: Boolean;
    MySQLShareWeapons: Boolean;
    MySQLShareServer: Boolean;

    { ranking }
    StartingPoints: LongInt;
    MaxPointGive: LongInt;
    MinimumPointDivider: LongInt;
    Divider: LongInt;
    PowerDivider: LongInt;
    MinPointGive: LongInt;
    MinimumPoints: LongInt;
    TopDisplayLinesCount: LongInt;
    RankingSystem: AnsiString;   { elo | mmr | glicko2 | openskill }
    MmrStart: Double;
    MmrK: Double;
    MmrPlacementGames: LongInt;
    RankingFamily: AnsiString;   { auto | ffa | team | ctf }
    RatingMode: AnsiString;      { skill | gamemode | unified (legacy performance index) }
    TierBy: AnsiString;          { points | rating | mmr | glicko2 | openskill | both | all: what decides the tier }
    SelfkillMode: AnsiString;    { penalty | zerosum }
    SelfkillPenalty: LongInt;
    SelfkillAssistShare: LongInt; { zerosum: % of the kill points the enemy who hit the player gets }
    TeamkillPenalty: LongInt;
    MinHumansForStats: LongInt;
    { the colours of everything written in the game, as 0xRRGGBB }
    ColHeader: LongInt;
    ColSubHeader: LongInt;
    ColCombat: LongInt;
    ColShooting: LongInt;
    ColFeats: LongInt;
    ColObjective: LongInt;
    ColTeamplay: LongInt;
    ColMatches: LongInt;
    ColActivity: LongInt;
    ColHint: LongInt;
    ColTop1: LongInt;
    ColTop2: LongInt;
    ColTop3: LongInt;
    ColYou: LongInt;
    ColOtherRow: LongInt;
    ColBad: LongInt;
    ColGood: LongInt;
    ColWarn: LongInt;
    ColRankLine: LongInt;
    TeamSwitchCountSeconds: LongInt;   { a switch to the spectators counts once per this window }
    SelfkillPercentBase: AnsiString;   { all = every ended life, enemy = only deaths by opponents }
    MinHumansForSurvival: LongInt;  { time alive and the longest life }
    MinTeamPerSide: LongInt;   { 0 = off }
    MinFFAHumans: LongInt;     { 0 = off }

    { inactivity }
    InactivityMode: AnsiString;  { protection | decay | none }
    InactivityDays: LongInt;
    BalanceHour: LongInt;
    BalanceMinAccounts: LongInt;
    BalanceMinRecipients: LongInt;
    BalanceFloorPoints: LongInt;
    BalanceRecipientMaxPoints: LongInt;
    { the daily balance and check points pay only accounts that played a session that counts
      (ProtectSessionSeconds and ProtectEventsPerDay in one day) within this many days }
    BalanceRecipientDays: LongInt;
    BalanceMaxPayout: LongInt;
    CheckPointsEnabled: Boolean;
    CheckPointsActiveDays: LongInt;
    CheckPointsMaxWaitDays: LongInt;   { a surplus nobody may give is taken anyway after this many days; 0 = never }
    ProtectSessionSeconds: LongInt;
    ProtectEventsPerDay: LongInt;
    ProtectMaxDays: LongInt;
    DecayHideAfterDays: LongInt;

    { glicko-2 / openskill }
    GlickoTau: Double;
    GlickoRating: Double;
    GlickoRD: Double;
    GlickoVolatility: Double;
    GlickoConservative: Double;
    OSMu: Double;
    OSSigma: Double;
    OSBeta: Double;
    OSKappa: Double;

    { anti-farm }
    InactiveVictimSeconds: LongInt;
    InactiveVictimMultipliers: array of LongInt;
    SuspiciousEnabled: Boolean;
    SuspiciousMaxHumans: LongInt;
    SuspiciousKills: LongInt;
    SuspiciousWindowMinutes: LongInt;
    SuspiciousVictimMaxKills: LongInt;
    SuspiciousNotifyAdmins: Boolean;
    SuspiciousSharedDevices: Boolean;
    SuspiciousOutliers: Boolean;

    { matches }
    CountAbortedMatches: Boolean;
    MinParticipationPercent: LongInt;
    MinParticipationSeconds: LongInt;
    LeaverCountsAsLoss: Boolean;
    LeaverMinProgressPercent: LongInt;

    { ctf }
    CapPoolPoints: LongInt;
    CapWinnerSharePct: LongInt;
    FlagScoreFallbackPoints: LongInt;

    { mechanics }
    VisitCooldownMinutes: LongInt;
    SaviorSeconds: Double;
    AvengerSeconds: Double;
    AssistSeconds: Double;
    AssistMinDamagePercent: Double;
    MultiKillWindowSeconds: Double;
    SpawnKillSeconds: Double;
    CampSeconds: LongInt;
    CampRadius: LongInt;
    BinkDamage: Double;
    BinkSeconds: Double;
    FinisherSeconds: Double;
    EscortRadius: LongInt;
    JuggleSeconds: Double;
    ContestedHoldSeconds: Double;
    HeightAdvantagePixels: LongInt;
    MaxHealth: LongInt;
    MaxHealthRealistic: LongInt;
    BaseRadiusMeters: LongInt;
    LastStandMinPlayers: LongInt;   { humans in a survival round for a last stand: 1 against 1 is none }

    { identity & accounts }
    SteamAuthWaitSeconds: LongInt;
    SteamSpectatorSeconds: LongInt;  { how long whoever Steam has not confirmed watches, before they play on the account apart }
    NameHistoryLimit: LongInt;
    DuplicateHWID: AnsiString;   { allow | warn | kick }
    DuplicateIP: AnsiString;
    DuplicateSteam: AnsiString;
    MinPasswordLength: LongInt;
    MaxPasswordLength: LongInt;
    PasswordIterations: LongInt;
    TrustedDeviceDays: LongInt;
    TrustDeviceSameIP: Boolean;
    LoginMaxAttempts: LongInt;
    LoginLockMinutes: LongInt;
    LoginMaxAttemptsAccount: LongInt; { wrong passwords from every source together that lock the account }
    UnauthenticatedAction: AnsiString; { none | spectator | kick }
    LoginGraceSeconds: LongInt;
    LoginReturnToGame: Boolean;      { after a login put a player we sent to the spectators back }
    TrustedDevicesEnabled: Boolean;  { trusted computers at all }
    AllowTrustChoice: Boolean;       { players may switch trusting off for their own account }
    AllowPasswordRemoval: Boolean;   { /removemypass takes the password off an account }
    LoginReminderSeconds: LongInt;
    { a password without a confirmed e-mail address goes after so many days (0 = it stays), and how often the
      player hears of it (0 = once a visit); both count only with [Mail] on }
    PasswordWithoutEmailDays: LongInt;
    EmailReminderMinutes: LongInt;
    { days between two moves of an account to computers it does not know, 0 = no limit }
    NewComputerDays: LongInt;
    { how often a player without a password hears how to protect the account, in minutes (0 = at the join only), and on
      every how many-th visit one with a password hears of the Steam version (0 = never) }
    AccountHintMinutes: LongInt;
    SteamHintVisits: LongInt;
    { /stolen: a player reports that somebody took their account over (needs the website) }
    AccountReports: Boolean;
    { days the places an account was played from are kept for those reports, 0 = none are written }
    AccountPlacesDays: LongInt;

    { mail }
    MailEnabled: Boolean;
    MailMethod: AnsiString;      { website (the default) | curl | sendmail | command }
    MailMethodGiven: Boolean;    { settings.ini names the method (an older setup without the line sends by curl) }
    { the account's verified address hears of a changed password or e-mail address }
    MailSecurityNotices: Boolean;
    MailCurlPath: AnsiString;
    MailSmtpUrl: AnsiString;
    MailSmtpUser: AnsiString;
    MailSmtpPassword: AnsiString;
    MailFrom: AnsiString;
    MailFromName: AnsiString;
    MailSendmailPath: AnsiString;
    MailCommand: AnsiString;
    MailCodeMinutes: LongInt;
    MailMinIntervalMinutes: LongInt;
    MailMaxPerDay: LongInt;
    MailMaxPerDayServer: LongInt;   { e-mails the server sends a day, all accounts together }
    MailMaxPerDaySource: LongInt;   { e-mails asked for a day from one computer or one network }
    MailTimeoutSeconds: LongInt;
    MailServerName: AnsiString;

    { admin }
    AdminConfirmPassword: AnsiString;
    AdminConfirmSeconds: LongInt;
    AdminConfirmLockMinutes: LongInt;
    AdminAuditLog: Boolean;

    { messages & hud }
    WelcomeEnabled: Boolean;
    WelcomeBroadcast: Boolean;
    InfoBroadcastSeconds: LongInt;
    InfoBroadcastText: AnsiString;
    ContactText: AnsiString;
    AchievementBroadcast: Boolean;
    RoundWinBroadcast: Boolean;
    SeasonBroadcast: Boolean;
    { the address of the website, a line about it at a join, and the new messages of the website told in the
      game (zs_web_member_profiles: the website says which member a profile is) }
    WebsiteUrl: AnsiString;
    SiteWelcome: Boolean;
    SiteWelcomeText: AnsiString;
    MessageNotices: Boolean;
    { told to a player who dropped out while his game fetched a map }
    StarterMapsUrl: AnsiString;
    HudLayer: LongInt;
    HudX: LongInt;
    HudY: LongInt;
    HudScale: Single;
    HudColor: LongInt;
    HudRefreshSeconds: LongInt;
    HudEventSeconds: LongInt;    { how long a note (points, first blood, a multi-kill ...) stays on the line }
    HudEnabled: Boolean;         { 0 = no HUD on this server }
    HudDefaultOn: Boolean;       { new accounts start with the HUD on }

    { [Sprees]: the levels by their kills, the message when a spree ends, and how they look; the
      streaks are counted whatever these say }
    SpreesEnabled: Boolean;
    SpreeLevels: array[0..MAX_SPREE_LEVELS - 1] of TSpreeLevel;
    SpreeLevelCount: LongInt;
    SpreeShutStyle: LongInt;
    SpreeShutText: AnsiString;   { %s = the killer, then the victim, %d = the kills of the streak }
    SpreeColor: LongInt;
    SpreeBigSeconds: LongInt;
    SpreeBigScale: Single;
    SpreeBigY: LongInt;

    { commands }
    HeavyCooldownSeconds: LongInt;
    SearchCooldownSeconds: LongInt;   { a name searched in every account, a page of a heavy list }
    CommandsPerSecond: LongInt;
    MinSamplePercent: LongInt;        { the least count a share or an average needs in the lists, in % of the built-in }

    { [LastFight]: !lastfight and the lines after a death (zs_fight, zs_engine_fight.inc) }
    LastFightEnabled: Boolean;
    LastFightSummary: Boolean;         { DeathSummary }
    LastFightBeforeSeconds: LongInt;   { what a record holds before the death }
    LastFightAfterSeconds: LongInt;    { and after it: bullets still flying, the points of the death }
    { [FightLog]: every death of a human by a human into the website's database (zs_fightlog); it needs
      the copy to SQL (MySQLEnabled) and is off on a climb server that does not count fights }
    FightLogEnabled: Boolean;
    FightLogKeepDays: LongInt;         { older fights are deleted }
    FightLogMaxSizeMB: LongInt;        { above it the oldest fights go }
    FightLogTeamKills: Boolean;        { the kills by a teammate as well }
    FightLogOnlyCounted: Boolean;      { only the fights the statistics counted }
    { a limit of [FightLog] is wrong or a key of it unknown: no fight is deleted by age or size (recording goes on) }
    FightLogPaused: Boolean;
    LimitBad: TZSLimits;               { the limits of this file with a wrong value }
    LimitErrors: AnsiString;           { their keys, for the console and /zs_status }

    { seasons & achievements }
    SeasonsEnabled: Boolean;
    SeasonLength: AnsiString;    { monthly | days }
    SeasonDays: LongInt;
    SeasonArchiveTop: LongInt;
    SeasonMinMinutes: LongInt;
    SeasonPointsReset: AnsiString; { none | soft | hard }
    SeasonSoftFactor: Double;
    AchievementsEnabled: Boolean;

    { export & webhook }
    JSONExportEnabled: Boolean;
    JSONExportPath: AnsiString;
    JSONExportTopCount: LongInt;
    FullExportEnabled: Boolean;
    FullExportPath: AnsiString;
    ExportIntervalMinutes: LongInt;
    WebhookEnabled: Boolean;
    WebhookUrl: AnsiString;
    WebhookEvents: AnsiString;
    WebhookFormat: AnsiString;   { json | discord }
    { the event "players": the seconds somebody has been in a team, the minutes between two of them at least,
      the accounts that do not count, the nicknames in it, the address at its end }
    WebhookPlayersAfter: LongInt;
    WebhookPlayersPause: LongInt;
    WebhookPlayersIgnore: AnsiString;  { ",12,34," }
    WebhookPlayersNames: Boolean;
    WebhookServerAddress: AnsiString;

    { leagues }
    LeaguesEnabled: Boolean;
    LeagueDivisions: LongInt;
    LeaguePlacementMatches: LongInt;
    LeaguePercents: AnsiString;
    LeagueSource: AnsiString;    { mmr | rating }

    { team balance }
    BalanceEnabled: Boolean;
    BalanceMethod: AnsiString;         { blend | global | map }
    BalanceSkill: AnsiString;          { mmr | glicko2 | openskill | points }
    BalanceMinPlayers: LongInt;
    BalanceAssignJoins: Boolean;
    BalanceJoinTolerance: Double;      { chance points }
    BalanceJoinReviewSeconds: LongInt;
    BalanceThreshold: Double;          { chance of the stronger team, percent }
    BalanceTarget: Double;
    BalanceMinGain: Double;
    BalanceSustainSeconds: LongInt;
    BalanceCheckSeconds: LongInt;
    BalanceCooldownSeconds: LongInt;
    BalanceMaxMovesPerMap: LongInt;
    BalanceMaxCountDiff: LongInt;
    BalanceLeaveGraceSeconds: LongInt;
    BalanceMinTimeLeftSeconds: LongInt;
    BalanceMoveOnDeath: Boolean;
    BalancePendingMaxSeconds: LongInt;
    BalanceProtectTop: Boolean;
    BalanceLockMinutes: Double;
    BalanceImmunityMinutes: Double;
    BalanceRejoinMemoryMinutes: Double;
    BalanceSizeImpact: Double;
    BalanceSkillPerDouble: Double;
    BalanceUncertaintyGames: LongInt;
    BalanceFormWeight: Double;
    BalanceFormFullMinutes: Double;
    BalanceFormStep: Double;
    BalanceMapWarmupMinutes: Double;
    BalanceUseMapBias: Boolean;
    BalanceMapStart: AnsiString;       { keep | fix | shuffle | mix }
    BalanceMapStartSeconds: LongInt;
    BalanceVolunteers: Boolean;
    BalanceVolunteerSeconds: LongInt;
    BalanceAfkSeconds: LongInt;
    BalanceAfkFactor: Double;
    BalanceBotSkill: LongInt;          { percentile of the server }
    BalanceCountBots: Boolean;
    BalanceTeammatchTeams: LongInt;    { 0 = the teams in use }
    BalanceExclude: AnsiString;        { #id, #id }
    BalanceAutoTune: Boolean;
    BalanceAnnounce: Boolean;

    { score guard: the Soldat scoring bugs main.pas takes care of }
    IntegrityEnabled: Boolean;
    IntegrityFixJoinScore: Boolean;
    IntegrityVoidDoubleCaptures: Boolean;
    IntegrityMinOpponents: LongInt;
    IntegrityRespawnAfterMapChange: Boolean;
    IntegrityProtectMapChange: Boolean;
    IntegrityAnnounce: Boolean;

    { [Matrix]: the player-on-map records (zs_matrix) and the weapon matchups of the maps }
    MatrixEnabled: Boolean;            { off: none of it is recorded }
    MatrixPruneDays: LongInt;          { the records of accounts not seen for this many days go; 0 = never }
    MatrixMapPruneDays: LongInt;       { also a map not played / a rival not met for this many days; 0 = never }
    MatrixPlayerHeatmap: Boolean;      { the heat cells of every player on every map }
    MatrixMaxRivals: LongInt;          { rivals one record keeps at most }

    { map vote ([MapVote], zs_engine_mapvote.inc) }
    MapVoteEnabled: Boolean;
    MapVotePercent: LongInt;           { of the players who may vote (MvEligible) }
    MapVoteSeconds: LongInt;
    MapVoteStarterCooldown: LongInt;   { seconds before the starter of a vote may start another }
    MapVoteGapSeconds: LongInt;        { seconds after a vote before the next one, whoever starts it }
    MapVoteMinTimeLeft: LongInt;       { seconds of the map a new vote needs }
    MapVoteBlockAfterChange: LongInt;  { seconds after a map change without new votes }
    MapVoteMinPlayers: LongInt;
    MapVoteCountSpectators: Boolean;   { 0 = only the spectators who start the vote or vote for it count }
    MapVoteAllowAnyMap: Boolean;       { maps of the folder that are not in the maps list may be voted }
    MapVoteFilterByStyle: Boolean;     { ctf_/inf_/htf_ restrict !randommap and !allmaps to the style played }
    MapVoteMapsFolder: AnsiString;     { '' = the maps folder of the server }
    MapVoteRescanMinutes: LongInt;     { 0 = only at the start and on /zs_maps rescan }
    MapVoteRestorePercent: LongInt;    { the vote percent put back when the old one is not known; 0 = leave it }
    { ShuffleMapList: when the maps list goes in a new random order - off, start (of the server), hours (at the
      start and every MapVoteShuffleHours), round (at the start and after every round of the list) }
    MapVoteShuffle: AnsiString;
    MapVoteShuffleHours: LongInt;
    MapVoteCommands: LongInt;          { MVC_* bits: the commands that answer }

    { debug }
    DebugRayCast: Boolean;

    { [Bridges]: the library reads the running server }
    BridgeHook: Boolean;               { a hook in the server's CreateBullet reports every bullet }
    BridgeMemory: Boolean;             { the soldiers and bullets are read from the server's memory }
    BridgeGeometry: Boolean;           { the map file in the library: the rays of Cover (live) / (shot) }
    BridgeTimer: Boolean;              { Windows: a 1 ms timer for the server's process (even ticks) }

    { [Climb]: a climb server - every map is timed, R starts again (zs_engine_climb.inc) }
    ClimbEnabled: Boolean;
    ClimbTeam: LongInt;                { 0 = map starts; 1-4 = force a team }
    ClimbResetKill: Boolean;           { ResetMethod = kill: R kills, the respawn time of the server follows }
    ClimbFixedStart: Boolean;          { every respawn at the first spawn point of the climbers }
    ClimbScoreLimit: LongInt;          { the score limit on a climb server, -1 = soldat.ini's }
    ClimbRespawnTicks: LongInt;        { the respawn time in ticks, -1 = soldat.ini's }
    ClimbCountCombat: Boolean;         { kills, deaths and points of combat count as on any server }
    ClimbAdvanceOnCap: Boolean;        { a finished PURE run changes the map }
    ClimbAdvanceDelay: LongInt;        { seconds after the finish }
    ClimbRespawnOnCap: Boolean;        { a capture respawns the capper at once: no second capture from the base }
    ClimbAdvanceMinMap: LongInt;       { the map runs at least this many seconds before a finish changes it }
    ClimbStartRadius: LongInt;         { a run starts this near a spawn point of the climbers at most (px, 0 = anywhere) }
    ClimbHudDigits: LongInt;           { HudTimer: 3 = ms (m:ss.mmm), 1 = tenths, 0 = whole seconds }
    ClimbHudTicks: LongInt;            { HudTimerTicks: with ms the time is sent this often (ticks) }
    ClimbTrailSpacing: LongInt;        { the pixels between two dots of a trail }
    ClimbGhostSnap: LongInt;           { the ghost is put back on the way when it strays this far (pixels) }
    ClimbGhostGuard: LongInt;          { its run ends this far before the flag it could take }
    ClimbDefaultMode: LongInt;         { the mode of a new player: CLIMB_PURE or CLIMB_SAVE (zs_climbrec) }
    ClimbSaveSlots: LongInt;           { SAVE: the saves a player keeps, the oldest goes first }
    ClimbSaveGround: LongInt;          { SAVE: a save needs this many ticks on the ground }
    ClimbSaveSpeed: Double;            { SAVE: and a speed below this (pixels a tick, 0 = any) }
    ClimbSaveKey: AnsiString;          { SAVE: none, throw, changeweapon or flagthrow }
    ClimbHoldTicks: LongInt;           { SAVE: R held this long starts over }
    ClimbReview: LongInt;              { which new bests wait for an admin: 0 none, 1 records, 2 top 3, 3 all }
    ClimbReviewImprove: LongInt;       { a record this many percent better than the old one waits as well (0 = off) }
    ClimbMaxStep: LongInt;             { a jump between two ticks longer than this (pixels) waits as well (0 = off) }
    ClimbBoostGrenadeKits: Boolean;
    ClimbRecordReplays: Boolean;       { the replay of every finished run is written (.zrep) }
    ClimbReplayPath: AnsiString;
    ClimbReplayKeepDays: LongInt;      { the files of runs nobody needs go after this many days, 0 = never }
    ClimbReplayMinutes: LongInt;       { the tape of a climber keeps this many minutes }
    ClimbJsonExport: Boolean;          { climb.json with the export of the statistics }
    ClimbWebMotion: Boolean;           { publish positions for the public climb map }
    { [MySQL] WebLiveChat / WebLiveChatLines: the last public chat lines (no team chat, no commands)
      in the public live sample of the website }
    WebLiveChat: Boolean;
    WebLiveChatLines: LongInt;
    { [MySQL] WebCommands: the commands typed in the chat of the website (zs_engine_webcmd.inc): 0 = none,
      1 = those of the players that only show something, 2 = also those of the website's admins }
    WebCommands: LongInt;
    { [Rights]: the commands of the admins for people who are no admins of the server, by their SteamID
      (zs_engine_staff.inc): the list of the website's panel, and who and which commands settings.ini names }
    StaffFromWebsite: Boolean;
    StaffAdmins, StaffModerators: AnsiString;
    StaffAdminWords, StaffModWords: AnsiString;
    ClimbJsonPath: AnsiString;
    ClimbJsonTop: LongInt;             { the times of every map in climb.json }
    ClimbTierBase: array[1..6] of LongInt;   { the points of a map of each difficulty }
    ClimbTimeExp: Double;              { how much the gap to the record costs: base x (0.5 + 0.5 x (record / time) ^ this) }
    ClimbRankBonus: array[1..4] of LongInt;  { percent of the base for 1st, 2nd, 3rd and 4th-10th }
    ClimbBonusMin: LongInt;            { the bonus of a place only on a map this many players finished }
    ClimbSavePct: LongInt;             { SAVE times are worth this many percent of PURE ones }
    ClimbAutoTier: Boolean;            { a map without a difficulty takes the suggested one, else 1 }
    ClimbRankedMarked: Boolean;        { RankedMaps = marked: only the maps marked /climb_ranked give points }
    { a run is an attempt of the map once it went on AttemptMinSeconds (0: every run that starts),
      got AttemptMinDistance pixels from its start (0: no such rule) or finished; at most
      AttemptsPerMinute attempts of a player count a minute (0: no limit; a finish always counts) }
    ClimbAttemptMinSeconds: LongInt;
    ClimbAttemptMinDistance: LongInt;
    ClimbAttemptsPerMinute: LongInt;
    ClimbCpRadius: LongInt;            { the radius of a checkpoint /climb_cp add makes }
    ClimbRaceTicks: LongInt;           { a race marker moves this often (ticks) }
    ClimbTrailPoints: LongInt;         { the dots of a trail }
    ClimbTrailSeconds: LongInt;        { a trail stays this long, then it is sent again }
    ClimbWtLayer: LongInt;             { the layer of the race marker; the trail takes the ones above it }
    { the tunnels and launch pads of the maps (zs_tele): on, the key of the objects with a key, the ticks of
      an event in progress (the window, the base of a move again, how often, the ticks at the exit that confirm, how
      far from the exit counts as there), the first WorldText layer of /showtele and the wait between two
      !showtele / !tplist of a player }
    ClimbTele: Boolean;
    ClimbTeleKey: AnsiString;
    ClimbTeleWindow, ClimbTeleRetryTicks, ClimbTeleRetries, ClimbTeleConfirm, ClimbTeleTolerance: LongInt;
    ClimbTeleTextLayer, ClimbTeleTextLayers, ClimbTeleCmdSeconds: LongInt;
    ClimbReplayBots, ClimbReplayIdleSeconds: LongInt;
    ClimbGhost: Boolean;               { a dummy bot runs the record of the map over and over }
    ClimbMySQL: Boolean;               { the climb tables of the MySQL copy ([MySQL] on) }
    ClimbReplaysSql: Boolean;          { the replays go into zs_climb_replays as well }
    ClimbReviewSource: LongInt;        { who decides runs: 0 the game, 1 the website, 2 both }
    ClimbDemos: Boolean;               { a new best names the demo of the server it is in }
    ClimbDemoPath: AnsiString;         { the demos of the server (AutoRecord) }
    ClimbDemoKeepDays: LongInt;        { demos without a run go after this many days, 0 = never }
    ClimbRunDemoPath: AnsiString;      { the demo of every run, cut out of the server's (<run>.sdm) }
    ClimbDemoDropUnused: Boolean;      { the server's demos no run names go at the next map start }
    ClimbAnnounce: LongInt;            { 0 = nothing to everybody, 1 = records only, 2 = every finish }
    ClimbTopCommand: Boolean;          { !top lists the times of the map; the points ranking is !toppoints }
    { the HUD of a climber: split = the running time big on a layer of its own (Timer*), the line of the
      mode, best and record small ([HUD]) and sent only when it changes; line = everything in one line }
    ClimbHudSplit: Boolean;
    ClimbTimerLayer: LongInt;
    ClimbTimerX: LongInt;
    ClimbTimerY: LongInt;
    ClimbTimerScale: Single;
    ClimbTimerColor: LongInt;
    { the colours of the running time after a checkpoint: ahead of the best, behind it }
    ClimbTintAhead: LongInt;
    ClimbTintBehind: LongInt;
    { big texts in the middle of the screen: a finish (time, best, place, points), a record, a checkpoint,
      a save, the next map; NoteLayer and the layer after it }
    ClimbNotes: Boolean;
    ClimbNoteLayer: LongInt;
    ClimbNoteY: LongInt;
    ClimbNoteScale: Single;
    ClimbNoteSeconds: LongInt;
    { the first spawn of a player tells him how a run goes }
    ClimbSpawnHint: Boolean;
    { the race marker (!race) and the dots of a trail (!trail) }
    ClimbRaceScale: Single;
    ClimbRaceColorWR: LongInt;
    ClimbRaceColorPB: LongInt;
    ClimbTrailColorWR: LongInt;
    ClimbTrailColorPB: LongInt;

    { tiers }
    RankTiers: array[0..MAX_TIERS - 1] of TRankTier;
    RankTierCount: LongInt;
  end;
  PZSConfig = ^TZSConfig;

procedure SetConfigDefaults(var C: TZSConfig);
{ The palette in use ([Colors] in settings.ini): only ApplyPalette writes it }
var
  CLR_HEADER, CLR_SUBHEADER, CLR_COMBAT, CLR_SHOOTING, CLR_FEATS, CLR_OBJECTIVE, CLR_TEAMPLAY, CLR_MATCHES,
  CLR_ACTIVITY, CLR_HINT, CLR_TOP1, CLR_TOP2, CLR_TOP3, CLR_YOU, CLR_OTHER_ROW, CLR_BAD, CLR_GOOD, CLR_WARN,
  CLR_RANK_LINE: LongInt;

procedure ApplyPalette(const C: TZSConfig);

{ False: the file is missing (the defaults are used) or cannot be read (NoSave). Objects of Warnings holds the number
  of the line a warning is about, nil = no single line }
function LoadConfigFile(const Path: AnsiString; var C: TZSConfig; Warnings: TStrings): Boolean;
{ a warning with the number of its line }
function WarningText(Warnings: TStrings; Index: LongInt): AnsiString;
{ a value without the comment behind it: a ; after a blank, or as its first character }
function BeforeComment(const S: AnsiString): AnsiString;
{ how a switch is written: 1, true, yes, on / 0, false, no, off }
function IsTrue(const V: AnsiString): Boolean;
function IsFalse(const V: AnsiString): Boolean;
{ /zs_reload: a limit the new file has wrong keeps the value in effect before }
procedure KeepLimits(const Old: TZSConfig; var New: TZSConfig);
{ /zs_reload with MySQLWrong: the running [MySQL] stays as a whole }
procedure KeepMySQL(const Old: TZSConfig; var New: TZSConfig);
function ResolvePath(const ServerRelative: AnsiString): AnsiString;
{ a number of the server's own soldat.ini (in the server's folder, any section), Default when it is
  not there or not a number, else kept within Lo..Hi }
function SoldatIniInt(const Key: AnsiString; Default, Lo, Hi: LongInt): LongInt;
{ the same for another file of the server's folder (server.ini) }
function ServerIniInt(const FileName, Key: AnsiString; Default, Lo, Hi: LongInt): LongInt;
{ the MVC_* bit of a command switch of [MapVote] (a key in lower case), 0 = no such switch }
function MapVoteCommandSwitch(const Key: AnsiString): LongInt;
{ a message of [Sprees] as the players read it: each %s takes the next of Names (one that is left
  over stays empty), %d the kills and %% a %; any other % stays as it is written }
function SpreeText(const Template: AnsiString; const Names: array of AnsiString; Kills: LongInt): AnsiString;
{ the level of C a streak of Kills kills reaches, -1 = none }
function SpreeLevelOf(const C: TZSConfig; Kills: LongInt): LongInt;

implementation

procedure KeepLimits(const Old: TZSConfig; var New: TZSConfig);
begin
  if zlFightLog in New.LimitBad then
  begin
    New.FightLogKeepDays := Old.FightLogKeepDays;
    New.FightLogMaxSizeMB := Old.FightLogMaxSizeMB;
    New.FightLogPaused := Old.FightLogPaused;
  end;
  if zlMatrixPrune in New.LimitBad then
    New.MatrixPruneDays := Old.MatrixPruneDays;
  if zlMatrixMapPrune in New.LimitBad then
    New.MatrixMapPruneDays := Old.MatrixMapPruneDays;
  if zlBackupKeep in New.LimitBad then
    New.BackupKeep := Old.BackupKeep;
  if zlBackupDays in New.LimitBad then
    New.BackupDays := Old.BackupDays;
  if zlDemoKeep in New.LimitBad then
    New.ClimbDemoKeepDays := Old.ClimbDemoKeepDays;
  if zlReplayKeep in New.LimitBad then
    New.ClimbReplayKeepDays := Old.ClimbReplayKeepDays;
end;

procedure KeepMySQL(const Old: TZSConfig; var New: TZSConfig);
begin
  if New.MailWaits then
    New.MailEnabled := Old.MySQLEnabled;
  New.MailWaits := False;
  New.NoSave := Old.NoSave;
  New.MySQLWrong := Old.MySQLWrong;
  New.MySQLEngine := Old.MySQLEngine;
  New.MySQLEngineGiven := Old.MySQLEngineGiven;
  New.MySQLSyncSeconds := Old.MySQLSyncSeconds;
  New.MySQLEnabled := Old.MySQLEnabled;
  New.MySQLHost := Old.MySQLHost;
  New.MySQLPort := Old.MySQLPort;
  New.MySQLDatabase := Old.MySQLDatabase;
  New.MySQLUser := Old.MySQLUser;
  New.MySQLPassword := Old.MySQLPassword;
  New.MySQLServerPublicKey := Old.MySQLServerPublicKey;
  New.MySQLServerID := Old.MySQLServerID;
  New.MySQLMirrorSeconds := Old.MySQLMirrorSeconds;
  New.MySQLFullJson := Old.MySQLFullJson;
  New.MySQLWebsiteTables := Old.MySQLWebsiteTables;
  New.MySQLShareProfiles := Old.MySQLShareProfiles;
  New.MySQLShareRankings := Old.MySQLShareRankings;
  New.MySQLShareMaps := Old.MySQLShareMaps;
  New.MySQLShareWeapons := Old.MySQLShareWeapons;
  New.MySQLShareServer := Old.MySQLShareServer;
  New.WebLiveChat := Old.WebLiveChat;
  New.WebLiveChatLines := Old.WebLiveChatLines;
end;

function WarningText(Warnings: TStrings; Index: LongInt): AnsiString;
begin
  Result := Warnings[Index];
  if Warnings.Objects[Index] <> nil then
    Result := Result + Format(' (line %d)', [PtrInt(Warnings.Objects[Index])]);
end;

function BeforeComment(const S: AnsiString): AnsiString;
var
  k: LongInt;
begin
  for k := 1 to Length(S) do
    if (S[k] = ';') and ((k = 1) or (S[k - 1] in [' ', #9])) then
      Exit(Trim(Copy(S, 1, k - 1)));
  Result := S;
end;

function ResolvePath(const ServerRelative: AnsiString): AnsiString;
begin
  Result := Trim(ServerRelative);
  {$IFDEF WINDOWS}
  Result := StringReplace(Result, '/', '\', [rfReplaceAll]);
  {$ELSE}
  Result := StringReplace(Result, '\', '/', [rfReplaceAll]);
  {$ENDIF}
end;

function SoldatIniInt(const Key: AnsiString; Default, Lo, Hi: LongInt): LongInt;
begin
  Result := ServerIniInt('soldat.ini', Key, Default, Lo, Hi);
end;

function ServerIniInt(const FileName, Key: AnsiString; Default, Lo, Hi: LongInt): LongInt;
var
  L: TStringList;
  k, p, V: LongInt;
begin
  Result := Default;
  if not FileExists(FileName) then
    Exit;
  L := TStringList.Create;
  try
    try
      L.LoadFromFile(FileName);
    except
      Exit;
    end;
    for k := 0 to L.Count - 1 do
    begin
      p := Pos('=', L[k]);
      if (p > 1) and SameText(Trim(Copy(L[k], 1, p - 1)), Key) then
      begin
        V := StrToIntDef(Trim(Copy(L[k], p + 1, MaxInt)), Default);
        if V < Lo then
          V := Lo;
        if V > Hi then
          V := Hi;
        Exit(V);
      end;
    end;
  finally
    L.Free;
  end;
end;

function MapVoteCommandSwitch(const Key: AnsiString): LongInt;
begin
  if Key = 'votecommand' then Result := MVC_VOTE
  else if Key = 'nextmapcommand' then Result := MVC_NEXTMAP
  else if Key = 'lastmapcommand' then Result := MVC_LASTMAP
  else if Key = 'randommapcommand' then Result := MVC_RANDOMMAP
  else if Key = 'mapcommand' then Result := MVC_MAP
  else if Key = 'votemapcommand' then Result := MVC_VOTEMAP
  else if Key = 'slashvotemap' then Result := MVC_SLASHVOTEMAP
  else if Key = 'mapscommand' then Result := MVC_MAPS
  else if Key = 'allmapscommand' then Result := MVC_ALLMAPS
  else if Key = 'searchmapcommand' then Result := MVC_SEARCHMAP
  else if Key = 'listcommands' then Result := MVC_LISTS
  else if Key = 'flagresetcommand' then Result := MVC_RESFLAG
  else Result := 0;
end;

procedure AddTier(var C: TZSConfig; const Name: AnsiString; Pts: LongInt; Rating, Glicko, OS, Mmr: Single; Color: LongInt);
begin
  if C.RankTierCount >= MAX_TIERS then Exit;
  C.RankTiers[C.RankTierCount].Name := Name;
  C.RankTiers[C.RankTierCount].MinPoints := Pts;
  C.RankTiers[C.RankTierCount].MinRating := Rating;
  C.RankTiers[C.RankTierCount].MinGlicko := Glicko;
  C.RankTiers[C.RankTierCount].MinOpenSkill := OS;
  C.RankTiers[C.RankTierCount].MinMmr := Mmr;
  C.RankTiers[C.RankTierCount].Color := Color;
  Inc(C.RankTierCount);
end;

procedure AddSpreeLevel(var C: TZSConfig; Kills: LongInt; const Name: AnsiString; Style: LongInt; const Text: AnsiString);
begin
  if C.SpreeLevelCount >= MAX_SPREE_LEVELS then Exit;
  C.SpreeLevels[C.SpreeLevelCount].Kills := Kills;
  C.SpreeLevels[C.SpreeLevelCount].Name := Name;
  C.SpreeLevels[C.SpreeLevelCount].Style := Style;
  C.SpreeLevels[C.SpreeLevelCount].Text := Text;
  Inc(C.SpreeLevelCount);
end;

{ the seven built-in ranks - the defaults, and what comes back when no line of [Ranks] is valid }
procedure DefaultRankTiers(var C: TZSConfig);
begin
  C.RankTierCount := 0;
  AddTier(C, 'Grand Master', 2200, 75.0, 2100, 35, 2100, $FFD700);
  AddTier(C, 'Master', 1800, 60.0, 1900, 30, 1900, $E040FB);
  AddTier(C, 'Diamond', 1500, 48.0, 1750, 25, 1750, $00E5FF);
  AddTier(C, 'Platinum', 1300, 38.0, 1600, 20, 1600, $00E676);
  AddTier(C, 'Gold', 1150, 28.0, 1500, 15, 1500, $FFEA00);
  AddTier(C, 'Silver', 1000, 18.0, 1350, 8, 1350, $CFD8DC);
  AddTier(C, 'Bronze', 0, 0.0, -100000, -100000, -100000, $CD7F32);
end;

{ the built-in levels, with the names of Unreal Tournament, Quake and DotA; the first one comes
  early, as a life of survival deathmatch holds few kills }
procedure DefaultSpreeLevels(var C: TZSConfig);
begin
  C.SpreeLevelCount := 0;
  AddSpreeLevel(C, 3, 'Killing Spree', SPREE_CHAT, '%s is on a KILLING SPREE!');
  AddSpreeLevel(C, 5, 'Rampage', SPREE_BOTH, '%s is on a RAMPAGE!');
  AddSpreeLevel(C, 7, 'Dominating', SPREE_BOTH, '%s is DOMINATING!');
  AddSpreeLevel(C, 10, 'Unstoppable', SPREE_BOTH, '%s is UNSTOPPABLE!');
  AddSpreeLevel(C, 12, 'Mega Kill', SPREE_BOTH, '%s: MEGA KILL!');
  AddSpreeLevel(C, 15, 'Ultra Kill', SPREE_BOTH, '%s: ULTRA KILL!');
  AddSpreeLevel(C, 17, 'Wicked Sick', SPREE_BOTH, '%s is WICKED SICK!');
  AddSpreeLevel(C, 20, 'Monster Kill', SPREE_BOTH, '%s: MONSTER KILL!');
  AddSpreeLevel(C, 25, 'Godlike', SPREE_BOTH, '%s is GODLIKE!');
  AddSpreeLevel(C, 30, 'Holy Shit', SPREE_BOTH, '%s: HOLY SHIT! %d kills in a row!');
end;

{ the levels by their kills, the lowest first }
procedure SortSpreeLevels(var C: TZSConfig);
var
  i, j: LongInt;
  T: TSpreeLevel;
begin
  for i := 1 to C.SpreeLevelCount - 1 do
  begin
    T := C.SpreeLevels[i];
    j := i - 1;
    while (j >= 0) and (C.SpreeLevels[j].Kills > T.Kills) do
    begin
      C.SpreeLevels[j + 1] := C.SpreeLevels[j];
      Dec(j);
    end;
    C.SpreeLevels[j + 1] := T;
  end;
end;

{ off, chat, bigtext or both; -1 = none of them }
function SpreeStyleOf(const S: AnsiString): LongInt;
var
  L: AnsiString;
begin
  L := LowerCase(Trim(S));
  if L = 'off' then Result := SPREE_OFF
  else if L = 'chat' then Result := SPREE_CHAT
  else if L = 'bigtext' then Result := SPREE_BIGTEXT
  else if L = 'both' then Result := SPREE_BOTH
  else Result := -1;
end;

procedure SetConfigDefaults(var C: TZSConfig);
begin
  C := Default(TZSConfig);
  C.DataPath := 'nickreg/';
  C.LogPath := 'logs/zitrostats/';
  C.ShortVisitDays := 0;
  C.SnapshotFile := 'zitrostats.zsdb';
  C.JournalFile := 'zitrostats.journal';
  C.BackupPath := 'nickreg/backup/';
  C.LegacyAccountsBin := 'nickreg/accounts.bin';
  C.LegacyMapsBin := 'nickreg/maps.bin';
  C.LegacyAccountsDb := 'nickreg/accounts.db';
  C.LegacyMapsDb := 'nickreg/maps.db';
  C.LegacyServerRecords := 'nickreg/server_records.ini';
  C.SourceCodepage := 1250;

  C.JournalFlushSeconds := 10;
  C.CompactIntervalMinutes := 360;
  C.CompactJournalMB := 32;
  C.AutoBackupDays := 14;
  C.BackupKeep := 12;
  C.BackupDays := 30;
  C.RestoreOnDamage := True;

  C.MySQLEnabled := False;
  C.MySQLEngine := MYSQL_LOCAL;
  C.MySQLEngineGiven := False;
  C.MySQLSyncSeconds := 3;
  C.MySQLHost := '127.0.0.1';
  C.MySQLPort := 3306;
  C.MySQLDatabase := 'soldat_stats';
  C.MySQLUser := 'zitrostats';
  C.MySQLPassword := '';
  C.MySQLServerPublicKey := '';
  C.MySQLServerID := 1;
  C.MySQLMirrorSeconds := 60;
  C.MySQLFullJson := False;
  C.MySQLWebsiteTables := True;
  C.MySQLShareProfiles := False;
  C.MySQLShareRankings := False;
  C.MySQLShareMaps := False;
  C.MySQLShareWeapons := False;
  C.MySQLShareServer := False;

  C.StartingPoints := 1000;
  C.MaxPointGive := 45;
  C.MinimumPointDivider := 1;
  C.Divider := 10;
  C.PowerDivider := 1000;
  C.MinPointGive := 1;
  C.MinimumPoints := 0;
  C.TopDisplayLinesCount := 15;
  C.RankingSystem := 'elo';
  C.TierBy := 'points';
  C.RankingFamily := 'auto';
  C.RatingMode := 'skill';
  C.SelfkillMode := 'zerosum';
  C.SelfkillPenalty := 2;
  C.SelfkillAssistShare := 50;
  C.TeamkillPenalty := 0;
  C.MinHumansForStats := 2;
  C.ColHeader := DEF_CLR_HEADER;
  C.ColSubHeader := DEF_CLR_SUBHEADER;
  C.ColCombat := DEF_CLR_COMBAT;
  C.ColShooting := DEF_CLR_SHOOTING;
  C.ColFeats := DEF_CLR_FEATS;
  C.ColObjective := DEF_CLR_OBJECTIVE;
  C.ColTeamplay := DEF_CLR_TEAMPLAY;
  C.ColMatches := DEF_CLR_MATCHES;
  C.ColActivity := DEF_CLR_ACTIVITY;
  C.ColHint := DEF_CLR_HINT;
  C.ColTop1 := DEF_CLR_TOP1;
  C.ColTop2 := DEF_CLR_TOP2;
  C.ColTop3 := DEF_CLR_TOP3;
  C.ColYou := DEF_CLR_YOU;
  C.ColOtherRow := DEF_CLR_OTHER_ROW;
  C.ColBad := DEF_CLR_BAD;
  C.ColGood := DEF_CLR_GOOD;
  C.ColWarn := DEF_CLR_WARN;
  C.ColRankLine := DEF_CLR_RANK_LINE;
  C.TeamSwitchCountSeconds := 5;
  C.SelfkillPercentBase := 'all';
  C.MinHumansForSurvival := 2;
  C.MinTeamPerSide := 0;
  C.MinFFAHumans := 0;

  C.InactivityMode := 'protection';
  C.InactivityDays := 14;
  C.BalanceHour := 4;
  C.BalanceMinAccounts := 100;
  C.BalanceMinRecipients := 15;
  C.BalanceFloorPoints := 1000;
  C.BalanceRecipientMaxPoints := 2500;
  C.BalanceRecipientDays := 1;
  C.BalanceMaxPayout := 225;
  C.CheckPointsEnabled := True;
  C.CheckPointsActiveDays := 90;
  C.CheckPointsMaxWaitDays := 14;
  C.ProtectSessionSeconds := 90;
  C.ProtectEventsPerDay := 10;
  C.ProtectMaxDays := 60;
  C.DecayHideAfterDays := 60;

  C.MmrStart := 1500;
  C.MmrK := 24;
  C.MmrPlacementGames := 10;
  C.GlickoTau := 0.5;
  C.GlickoRating := 1500;
  C.GlickoRD := 350;
  C.GlickoVolatility := 0.06;
  C.GlickoConservative := 2.0;
  C.OSMu := 25.0;
  C.OSSigma := 25.0 / 3.0;
  C.OSBeta := 25.0 / 6.0;
  C.OSKappa := 0.0001;

  C.InactiveVictimSeconds := 20;
  SetLength(C.InactiveVictimMultipliers, 4);
  C.InactiveVictimMultipliers[0] := 100;
  C.InactiveVictimMultipliers[1] := 50;
  C.InactiveVictimMultipliers[2] := 25;
  C.InactiveVictimMultipliers[3] := 0;
  C.SuspiciousEnabled := True;
  C.SuspiciousMaxHumans := 4;
  C.SuspiciousKills := 10;
  C.SuspiciousWindowMinutes := 10;
  C.SuspiciousVictimMaxKills := 1;
  C.SuspiciousNotifyAdmins := True;
  C.SuspiciousSharedDevices := True;
  C.SuspiciousOutliers := True;

  C.CountAbortedMatches := False;
  C.MinParticipationPercent := 40;
  C.MinParticipationSeconds := 60;
  C.LeaverCountsAsLoss := True;
  C.LeaverMinProgressPercent := 50;

  C.CapPoolPoints := 13;
  C.CapWinnerSharePct := 60;
  C.FlagScoreFallbackPoints := 25;

  C.VisitCooldownMinutes := 15;
  C.SaviorSeconds := 3;
  C.AvengerSeconds := 2;
  C.AssistSeconds := 7;
  C.AssistMinDamagePercent := 65;
  C.MultiKillWindowSeconds := 3.5;
  C.SpawnKillSeconds := 3;
  C.CampSeconds := 12;
  C.CampRadius := 80;
  C.BinkDamage := 35;
  C.BinkSeconds := 1.0;
  C.FinisherSeconds := 3;
  C.EscortRadius := 350;
  C.JuggleSeconds := 1.5;
  C.ContestedHoldSeconds := 5;
  C.HeightAdvantagePixels := 60;
  C.MaxHealth := 150;
  C.MaxHealthRealistic := 65;
  C.BaseRadiusMeters := 30;
  C.LastStandMinPlayers := 3;

  C.SteamAuthWaitSeconds := 3;
  C.SteamSpectatorSeconds := 60;
  C.NameHistoryLimit := 30;
  C.DuplicateHWID := 'allow';
  C.DuplicateIP := 'allow';
  C.DuplicateSteam := 'allow';
  C.MinPasswordLength := 6;
  C.MaxPasswordLength := 20;
  C.PasswordIterations := 100000;
  C.TrustedDeviceDays := 30;
  C.TrustDeviceSameIP := True;
  C.LoginMaxAttempts := 5;
  C.LoginLockMinutes := 15;
  C.LoginMaxAttemptsAccount := 20;
  C.UnauthenticatedAction := 'spectator';
  C.LoginGraceSeconds := 0;
  C.LoginReturnToGame := True;
  C.TrustedDevicesEnabled := True;
  C.AllowTrustChoice := True;
  C.AllowPasswordRemoval := False;
  C.LoginReminderSeconds := 30;
  C.PasswordWithoutEmailDays := 30;
  C.EmailReminderMinutes := 5;
  C.NewComputerDays := 7;
  C.AccountHintMinutes := 30;
  C.SteamHintVisits := 10;
  C.AccountReports := True;
  C.AccountPlacesDays := 365;

  C.MailEnabled := False;
  C.MailMethod := 'website';
  C.MailMethodGiven := False;
  C.MailSecurityNotices := True;
  C.MailCurlPath := 'curl';
  C.MailSmtpUrl := 'smtps://smtp.example.com:465';
  C.MailSmtpUser := '';
  C.MailSmtpPassword := '';
  C.MailFrom := '';
  C.MailFromName := 'ZitroStats';
  C.MailSendmailPath := '/usr/sbin/sendmail';
  C.MailCommand := '';
  C.MailCodeMinutes := 15;
  C.MailMinIntervalMinutes := 10;
  C.MailMaxPerDay := 3;
  C.MailMaxPerDayServer := 50;
  C.MailMaxPerDaySource := 5;
  C.MailTimeoutSeconds := 30;
  C.MailServerName := 'Soldat server';

  C.AdminConfirmPassword := '';
  C.AdminConfirmSeconds := 30;
  C.AdminConfirmLockMinutes := 30;
  C.AdminAuditLog := True;

  C.WelcomeEnabled := True;
  C.WelcomeBroadcast := False;
  C.InfoBroadcastSeconds := 450;
  C.InfoBroadcastText := 'Enter !zitro to see statistics commands. Information: !contact';
  C.ContactText := 'Contact the server administrator on the community forum.';
  C.AchievementBroadcast := True;
  C.RoundWinBroadcast := True;
  C.SeasonBroadcast := True;
  C.WebsiteUrl := '';
  C.SiteWelcome := True;
  C.SiteWelcomeText := 'Statistics, records, replays and messages: {url}';
  C.MessageNotices := True;
  C.StarterMapsUrl := '';
  C.HudLayer := 12;
  C.HudX := 20;
  C.HudY := 436;
  C.HudScale := 0.02;
  C.HudColor := $F15D70;
  C.HudRefreshSeconds := 3;
  C.HudEventSeconds := 2;
  C.HudEnabled := True;
  C.HudDefaultOn := False;

  C.SpreesEnabled := True;
  DefaultSpreeLevels(C);
  C.SpreeShutStyle := SPREE_CHAT;
  C.SpreeShutText := '%s ended the killing spree of %s (%d kills)';
  C.SpreeColor := $FF4500;
  C.SpreeBigSeconds := 3;
  C.SpreeBigScale := 0.1;
  C.SpreeBigY := 130;

  C.HeavyCooldownSeconds := 5;
  C.SearchCooldownSeconds := 2;
  C.CommandsPerSecond := 2;
  C.MinSamplePercent := 100;

  C.LastFightEnabled := True;
  C.LastFightSummary := True;
  C.LastFightBeforeSeconds := 10;
  C.LastFightAfterSeconds := 4;

  C.FightLogEnabled := False;
  C.FightLogKeepDays := 90;
  C.FightLogMaxSizeMB := 256;
  C.FightLogPaused := False;
  C.LimitBad := [];
  C.LimitErrors := '';
  C.FightLogTeamKills := True;
  C.FightLogOnlyCounted := False;

  C.SeasonsEnabled := True;
  C.SeasonLength := 'monthly';
  C.SeasonDays := 30;
  C.SeasonArchiveTop := 50;
  C.SeasonMinMinutes := 30;
  C.SeasonPointsReset := 'none';
  C.SeasonSoftFactor := 0.5;
  C.AchievementsEnabled := True;

  C.JSONExportEnabled := True;
  C.JSONExportPath := 'nickreg/stats.json';
  C.JSONExportTopCount := 50;
  C.FullExportEnabled := False;
  C.FullExportPath := 'nickreg/players.json';
  C.ExportIntervalMinutes := 5;
  C.WebhookEnabled := False;
  C.WebhookUrl := '';
  C.WebhookEvents := 'season,record';
  C.WebhookFormat := 'json';
  C.WebhookPlayersAfter := 60;
  C.WebhookPlayersPause := 120;
  C.WebhookPlayersIgnore := '';
  C.WebhookPlayersNames := False;
  C.WebhookServerAddress := '';

  C.BalanceEnabled := False;
  C.BalanceMethod := 'blend';
  C.BalanceSkill := 'mmr';
  C.BalanceMinPlayers := 4;
  C.BalanceAssignJoins := True;
  C.BalanceJoinTolerance := 3;
  C.BalanceJoinReviewSeconds := 15;
  C.BalanceThreshold := 60;
  C.BalanceTarget := 55;
  C.BalanceMinGain := 4;
  C.BalanceSustainSeconds := 45;
  C.BalanceCheckSeconds := 5;
  C.BalanceCooldownSeconds := 90;
  C.BalanceMaxMovesPerMap := 6;
  C.BalanceMaxCountDiff := 1;
  C.BalanceLeaveGraceSeconds := 20;
  C.BalanceMinTimeLeftSeconds := 90;
  C.BalanceMoveOnDeath := True;
  C.BalancePendingMaxSeconds := 20;
  C.BalanceProtectTop := True;
  C.BalanceLockMinutes := 3;
  C.BalanceImmunityMinutes := 15;
  C.BalanceRejoinMemoryMinutes := 10;
  C.BalanceSizeImpact := 1.5;
  C.BalanceSkillPerDouble := 400;
  C.BalanceUncertaintyGames := 5;
  C.BalanceFormWeight := 1;
  C.BalanceFormFullMinutes := 10;
  C.BalanceFormStep := 24;
  C.BalanceMapWarmupMinutes := 3;
  C.BalanceUseMapBias := True;
  C.BalanceMapStart := 'fix';
  C.BalanceMapStartSeconds := 2;
  C.BalanceVolunteers := True;
  C.BalanceVolunteerSeconds := 15;
  C.BalanceAfkSeconds := 60;
  C.BalanceAfkFactor := 0.3;
  C.BalanceBotSkill := 30;
  C.BalanceCountBots := True;
  C.BalanceTeammatchTeams := 0;
  C.BalanceExclude := '';
  C.BalanceAutoTune := False;
  C.BalanceAnnounce := True;

  C.IntegrityEnabled := True;
  C.IntegrityFixJoinScore := True;
  C.IntegrityVoidDoubleCaptures := True;
  C.IntegrityMinOpponents := 1;
  C.IntegrityRespawnAfterMapChange := True;
  C.IntegrityProtectMapChange := True;
  C.IntegrityAnnounce := True;

  C.MatrixEnabled := True;
  C.MatrixPruneDays := 90;
  C.MatrixMapPruneDays := 0;
  C.MatrixPlayerHeatmap := True;
  C.MatrixMaxRivals := 200;

  C.MapVoteEnabled := True;
  C.MapVotePercent := 60;
  C.MapVoteSeconds := 20;
  C.MapVoteStarterCooldown := 45;
  C.MapVoteGapSeconds := 60;
  C.MapVoteMinTimeLeft := 26;
  C.MapVoteBlockAfterChange := 20;
  C.MapVoteMinPlayers := 1;
  C.MapVoteCountSpectators := True;
  C.MapVoteAllowAnyMap := True;
  C.MapVoteFilterByStyle := False;
  C.MapVoteMapsFolder := '';
  C.MapVoteRescanMinutes := 5;
  C.MapVoteRestorePercent := 60;
  C.MapVoteShuffle := 'hours';
  C.MapVoteShuffleHours := 24;
  C.MapVoteCommands := MVC_ALL;

  C.LeaguesEnabled := False;
  C.LeagueSource := 'mmr';
  C.DebugRayCast := False;
  C.BridgeHook := True;
  C.BridgeMemory := True;
  C.BridgeGeometry := True;
  C.BridgeTimer := True;
  C.ClimbEnabled := False;
  C.ClimbTeam := 1;
  C.ClimbResetKill := False;
  C.ClimbFixedStart := True;
  C.ClimbScoreLimit := 99;
  C.ClimbRespawnTicks := -1;
  C.ClimbCountCombat := False;
  C.ClimbAdvanceOnCap := True;
  C.ClimbAdvanceDelay := 5;
  C.ClimbRespawnOnCap := True;
  C.ClimbAdvanceMinMap := 0;
  C.ClimbStartRadius := 300;
  C.ClimbHudDigits := 3;
  C.ClimbHudTicks := 3;
  C.ClimbTrailSpacing := 24;
  C.ClimbGhostSnap := 24;
  C.ClimbGhostGuard := 90;
  C.ClimbDefaultMode := 0;
  C.ClimbSaveSlots := 10;
  C.ClimbSaveGround := 3;
  C.ClimbSaveSpeed := 0.5;
  C.ClimbSaveKey := 'none';
  C.ClimbHoldTicks := 45;
  C.ClimbReview := 1;
  C.ClimbReviewImprove := 10;
  C.ClimbMaxStep := 60;
  C.ClimbBoostGrenadeKits := True;
  C.ClimbRecordReplays := True;
  C.ClimbReplayPath := 'nickreg/climb/replays/';
  C.ClimbReplayKeepDays := 0;
  C.ClimbReplayMinutes := 30;
  C.ClimbJsonExport := True;
  C.ClimbWebMotion := False;
  C.WebLiveChat := False;
  C.WebLiveChatLines := 20;
  C.WebCommands := 1;
  C.StaffFromWebsite := True;
  C.StaffAdmins := '';
  C.StaffModerators := '';
  C.StaffAdminWords := '*';
  C.StaffModWords := 'players kick say pm map nextmap restart';
  C.ClimbJsonPath := 'nickreg/climb.json';
  C.ClimbJsonTop := 10;
  C.ClimbTierBase[1] := 10;
  C.ClimbTierBase[2] := 25;
  C.ClimbTierBase[3] := 50;
  C.ClimbTierBase[4] := 90;
  C.ClimbTierBase[5] := 150;
  C.ClimbTierBase[6] := 250;
  C.ClimbTimeExp := 2;
  C.ClimbRankBonus[1] := 50;
  C.ClimbRankBonus[2] := 30;
  C.ClimbRankBonus[3] := 20;
  C.ClimbRankBonus[4] := 10;
  C.ClimbBonusMin := 5;
  C.ClimbSavePct := 30;
  C.ClimbAutoTier := False;
  C.ClimbRankedMarked := False;
  C.ClimbAttemptMinSeconds := 3;
  C.ClimbAttemptMinDistance := 120;
  C.ClimbAttemptsPerMinute := 6;
  C.ClimbCpRadius := 48;
  C.ClimbRaceTicks := 6;
  C.ClimbTrailPoints := 40;
  C.ClimbTrailSeconds := 60;
  C.ClimbWtLayer := 200;
  C.ClimbTele := True;
  C.ClimbTeleKey := 'changeweapon';
  C.ClimbTeleWindow := 30;
  C.ClimbTeleRetryTicks := 8;
  C.ClimbTeleRetries := 2;
  C.ClimbTeleConfirm := 3;
  C.ClimbTeleTolerance := 16;
  C.ClimbTeleTextLayer := 40;
  C.ClimbTeleTextLayers := 156;
  C.ClimbTeleCmdSeconds := 5;
  C.ClimbReplayBots := 2;
  C.ClimbReplayIdleSeconds := 600;
  C.ClimbGhost := False;
  C.ClimbMySQL := True;
  C.ClimbReplaysSql := True;
  C.ClimbReviewSource := 0;
  C.ClimbDemos := False;
  C.ClimbDemoPath := 'demos/';
  C.ClimbDemoKeepDays := 0;
  C.ClimbRunDemoPath := 'nickreg/climb/demos/';
  C.ClimbDemoDropUnused := False;
  C.ClimbAnnounce := 2;
  C.ClimbTopCommand := True;
  C.ClimbHudSplit := True;
  C.ClimbTimerLayer := 16;
  C.ClimbTimerX := 20;
  C.ClimbTimerY := 412;
  C.ClimbTimerScale := 0.045;
  C.ClimbTimerColor := $FFFFFF;
  C.ClimbTintAhead := $55FF55;
  C.ClimbTintBehind := $FF5555;
  C.ClimbNotes := True;
  C.ClimbNoteLayer := 17;
  C.ClimbNoteY := 150;
  C.ClimbNoteScale := 0.07;
  C.ClimbNoteSeconds := 3;
  C.ClimbSpawnHint := True;
  C.ClimbRaceScale := 0.12;
  C.ClimbRaceColorWR := $FF00FF;
  C.ClimbRaceColorPB := $00FFFF;
  C.ClimbTrailColorWR := $FF66FF;
  C.ClimbTrailColorPB := $66FFFF;
  C.LeagueDivisions := 5;
  C.LeaguePlacementMatches := 10;
  C.LeaguePercents := '2,8,20,40,65,85';

  DefaultRankTiers(C);
end;

function IsTrue(const V: AnsiString): Boolean;
var
  L: AnsiString;
begin
  L := LowerCase(Trim(V));
  Result := (L = '1') or (L = 'true') or (L = 'yes') or (L = 'on');
end;

function IsFalse(const V: AnsiString): Boolean;
var
  L: AnsiString;
begin
  L := LowerCase(Trim(V));
  Result := (L = '0') or (L = 'false') or (L = 'no') or (L = 'off');
end;

function FloatDef(const V: AnsiString; Def: Double): Double;
var
  FS: TFormatSettings;
begin
  FS := DefaultFormatSettings;
  FS.DecimalSeparator := '.';
  Result := StrToFloatDef(Trim(StringReplace(V, ',', '.', [])), Def, FS);
end;

procedure ApplyPalette(const C: TZSConfig);
begin
  CLR_HEADER := C.ColHeader;
  CLR_SUBHEADER := C.ColSubHeader;
  CLR_COMBAT := C.ColCombat;
  CLR_SHOOTING := C.ColShooting;
  CLR_FEATS := C.ColFeats;
  CLR_OBJECTIVE := C.ColObjective;
  CLR_TEAMPLAY := C.ColTeamplay;
  CLR_MATCHES := C.ColMatches;
  CLR_ACTIVITY := C.ColActivity;
  CLR_HINT := C.ColHint;
  CLR_TOP1 := C.ColTop1;
  CLR_TOP2 := C.ColTop2;
  CLR_TOP3 := C.ColTop3;
  CLR_YOU := C.ColYou;
  CLR_OTHER_ROW := C.ColOtherRow;
  CLR_BAD := C.ColBad;
  CLR_GOOD := C.ColGood;
  CLR_WARN := C.ColWarn;
  CLR_RANK_LINE := C.ColRankLine;
end;

{ whole numbers separated by commas into A, each kept between Lo and Hi; False when the count is wrong
  or one is no number }
function NumberList(const V: AnsiString; var A: array of LongInt; Lo, Hi: LongInt): Boolean;
var
  Parts: TStringArray;
  k, n: LongInt;
begin
  Parts := V.Split([',']);
  Result := Length(Parts) = Length(A);
  if not Result then
    Exit;
  for k := 0 to High(Parts) do
  begin
    n := StrToIntDef(Trim(Parts[k]), Low(LongInt));
    if n = Low(LongInt) then
      Exit(False);
  end;
  for k := 0 to High(Parts) do
  begin
    n := StrToIntDef(Trim(Parts[k]), 0);
    if n < Lo then
      n := Lo;
    if n > Hi then
      n := Hi;
    A[k] := n;
  end;
end;

{ the file begins with the mark of a Unicode encoding: its letters outside ASCII are not read as SourceCodepage }
function HasBom(const Path: AnsiString): Boolean;
var
  F: TFileStream;
  B: array[0..2] of Byte;
begin
  FillChar(B, SizeOf(B), 0);
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      F.Read(B, SizeOf(B));
    finally
      F.Free;
    end;
  except
    Exit(False);
  end;
  Result := ((B[0] = $EF) and (B[1] = $BB) and (B[2] = $BF)) or ((B[0] = $FF) and (B[1] = $FE)) or
    ((B[0] = $FE) and (B[1] = $FF));
end;

function LoadConfigFile(const Path: AnsiString; var C: TZSConfig; Warnings: TStrings): Boolean;
var
  L: TStringList;
  i, Eq, n, LineNo: LongInt;
  Line, Section, Key, Val: AnsiString;
  Parts: TStringArray;
  FirstTier, SectionWarned, LettersSeen: Boolean;
  DotFS: TFormatSettings;
  FirstSpree: Boolean;
  SpreeSeen: array[1..MAX_SPREE_LEVELS] of Boolean;
  EngineWrong, ServerWrong: AnsiString;
  D: TZSConfig;   { the defaults: what a value that cannot be read becomes }

  procedure Warn(const Msg: AnsiString);
  begin
    if Warnings <> nil then Warnings.AddObject(Msg, TObject(PtrInt(LineNo)));
  end;

  { for a number, a switch, a colour, a word to choose; in a text, a path or a password a ; belongs to the value }
  procedure CutComment;
  begin
    Val := BeforeComment(Val);
  end;

  function IntVal(Def, Lo, Hi: LongInt): LongInt;
  begin
    CutComment;
    if not TryStrToInt(Trim(Val), Result) then
    begin
      Warn(Format('[%s] %s=%s is not a whole number, using %d', [Section, Key, Val, Def]));
      Result := Def;
    end;
    if (Result < Lo) or (Result > Hi) then
    begin
      Warn(Format('[%s] %s=%s is out of range %d..%d, using %d', [Section, Key, Val, Lo, Hi, EnsureRange(Result, Lo, Hi)]));
      Result := EnsureRange(Result, Lo, Hi);
    end;
  end;

  { a colour written as RRGGBB, with or without a #, a $ or a 0x in front; AARRGGBB, as scripts write it, without the
    AA. Plain digits that are not six are the colour as a decimal number }
  function ColorOf(const S: AnsiString; Def: LongInt): LongInt;
  var
    T: AnsiString;
    N: Int64;
  begin
    Result := Def;
    T := Trim(S);
    if T = '' then
      Exit;
    if T[1] in ['#', '$'] then
      Delete(T, 1, 1)
    else if LowerCase(Copy(T, 1, 2)) = '0x' then
      Delete(T, 1, 2)
    else if (Length(T) <> 6) and TryStrToInt64(T, N) and (N >= 0) and (N <= $FFFFFF) then
      Exit(LongInt(N));
    if TryStrToInt64('$' + T, N) and (N >= 0) and ((N <= $FFFFFF) or (Length(T) = 8)) then
      Exit(LongInt(N and $FFFFFF));
    Warn(Format('[%s] %s=%s is not a colour like RRGGBB, using %.6x', [Section, Key, S, Def]));
  end;

  function ColVal(Def: LongInt): LongInt;
  begin
    CutComment;
    Result := ColorOf(Val, Def);
  end;

  function FltVal(Def, Lo, Hi: Double): Double;
  begin
    CutComment;
    Result := FloatDef(Val, NaN);
    if IsNan(Result) then
    begin
      { 7 digits: a default kept as a Single is right to no more }
      Warn(Format('[%s] %s=%s is not a number, using %s', [Section, Key, Val, FloatToStrF(Def, ffGeneral, 7, 0, DotFS)]));
      Result := Def;
    end;
    if (Result < Lo) or (Result > Hi) then
    begin
      Warn(Format('[%s] %s=%s is out of range, using %s', [Section, Key, Val, FloatToStr(EnsureRange(Result, Lo, Hi), DotFS)]));
      Result := EnsureRange(Result, Lo, Hi);
    end;
  end;

  { Keep: the value that stays when the line has none }
  function BoolVal(Keep: Boolean): Boolean;
  begin
    CutComment;
    Result := IsTrue(Val);
    if not Result and not IsFalse(Val) then
    begin
      Warn(Format('[%s] %s=%s is not 1/0, true/false, yes/no or on/off, using %d', [Section, Key, Val, Ord(Keep)]));
      Result := Keep;
    end;
  end;

  { the code pages CpToUtf8 knows; any other number reads the names as Latin-1 }
  function CodepageVal: LongInt;
  begin
    Result := IntVal(D.SourceCodepage, 0, 65535);
    if (Result <> 1250) and (Result <> 1252) and (Result <> 28591) and (Result <> 65001) then
      Warn(Format('[%s] %s=%d is not 1250, 1252, 28591 (Latin-1) or 65001 (UTF-8): names are read as Latin-1',
        [Section, Key, Result]));
  end;

  function OneOf(const Def: AnsiString; const Allowed: array of AnsiString): AnsiString;
  var
    k: Integer;
    V: AnsiString;
  begin
    CutComment;
    V := LowerCase(Trim(Val));
    for k := 0 to High(Allowed) do
      if V = Allowed[k] then Exit(V);
    Warn(Format('[%s] %s=%s is not supported, using %s', [Section, Key, Val, Def]));
    Result := Def;
  end;

  { account numbers, "#12, 34": given as ",12,34," ('' = none) }
  function AccountsVal: AnsiString;
  var
    k: Integer;
    W: TStringArray;
  begin
    CutComment;
    Result := '';
    W := SplitWords(StringReplace(StringReplace(Val, ',', ' ', [rfReplaceAll]), '#', ' ', [rfReplaceAll]));
    for k := 0 to High(W) do
      if StrToIntDef(W[k], 0) > 0 then
        Result := Result + IntToStr(StrToInt(W[k])) + ','
      else
        Warn(Format('[%s] %s: %s is not the number of an account and is left out', [Section, Key, W[k]]));
    if Result <> '' then
      Result := ',' + Result;
  end;

  { a misspelt key would otherwise leave its default active without any hint }
  procedure Unknown;
  begin
    if Section = '' then
      Warn(Format('%s is outside any section and is ignored', [Key]))
    else
      Warn(Format('[%s] %s is not a known setting and is ignored', [Section, Key]));
  end;

  procedure LimitWrong(Which: TZSLimit);
  begin
    Include(C.LimitBad, Which);
    if C.LimitErrors <> '' then
      C.LimitErrors := C.LimitErrors + ', ';
    C.LimitErrors := C.LimitErrors + '[' + Section + '] ' + Key;
    if Which = zlFightLog then
      C.FightLogPaused := True;
  end;

  { a limit after which data is deleted for good: a wrong or empty value deletes nothing (0) until it is fixed,
    instead of a default or a clamped value that may delete more than the file asked for }
  function LimitVal(Lo, Hi: LongInt; Which: TZSLimit): LongInt;
  begin
    CutComment;
    if TryStrToInt(Trim(Val), Result) and (Result >= Lo) and (Result <= Hi) then
      Exit;
    Warn(Format('[%s] %s=%s is not a whole number %d..%d: nothing is deleted by it until it is fixed ' +
      '(/zs_reload keeps the value in effect before)', [Section, Key, Val, Lo, Hi]));
    LimitWrong(Which);
    Result := 0;
  end;

  {$I zs_config_read.inc}

begin
  Result := False;
  C.FightLogPaused := False;
  C.LimitBad := [];
  C.LimitErrors := '';
  C.NoSave := '';
  C.MySQLWrong := '';
  C.MailWaits := False;
  EngineWrong := '';
  ServerWrong := '';
  LineNo := 0;
  DotFS := DefaultFormatSettings;
  DotFS.DecimalSeparator := '.';
  D := Default(TZSConfig);
  SetConfigDefaults(D);
  if not FileExists(Path) then
  begin
    Warn('Configuration file not found: ' + Path + ' (defaults are used)');
    Exit;
  end;
  L := TStringList.Create;
  try
    try
      L.LoadFromFile(Path);
    except
      on E: Exception do
      begin
        Warn('Cannot read ' + Path + ': ' + E.Message);
        C.NoSave := 'settings.ini cannot be read';
        Exit;
      end;
    end;
    Section := '';
    SectionWarned := False;
    LettersSeen := False;
    FirstTier := True;
    FirstSpree := True;
    FillChar(SpreeSeen, SizeOf(SpreeSeen), 0);
    for i := 0 to L.Count - 1 do
    begin
      LineNo := i + 1;
      Line := Trim(L[i]);
      if (Line = '') or (Line[1] in [';', '#']) then Continue;
      if Line[1] = '[' then
        Line := BeforeComment(Line);
      if (Line[1] = '[') and (Line[Length(Line)] = ']') then
      begin
        Section := LowerCase(Trim(Copy(Line, 2, Length(Line) - 2)));
        SectionWarned := False;
        Continue;
      end;
      if not LettersSeen then
        for n := 1 to Length(Line) do
          if Line[n] > #127 then
          begin
            LettersSeen := True;
            if HasBom(Path) then
              Warn('the file begins with a byte order mark: letters outside ASCII may be read wrong, save it without ' +
                'the mark in the code page of SourceCodepage');
            Break;
          end;
      Eq := Pos('=', Line);
      if Eq <= 0 then
      begin
        { its text is not shown: it may be a piece of a password }
        Warn('a line without = is ignored');
        Continue;
      end;
      Key := LowerCase(Trim(Copy(Line, 1, Eq - 1)));
      Val := Trim(Copy(Line, Eq + 1, MaxInt));

      if Section = 'general' then ReadGeneral
      else if Section = 'database' then ReadDatabase
      else if Section = 'mysql' then ReadMySQL
      else if Section = 'colors' then ReadColors
      else if Section = 'debug' then ReadDebug
      else if Section = 'bridges' then ReadBridges
      else if Section = 'climb' then ReadClimb
      else if Section = 'mmr' then ReadMmr
      else if Section = 'balance' then ReadBalance
      else if Section = 'integrity' then ReadIntegrity
      else if Section = 'matrix' then ReadMatrix
      else if Section = 'mapvote' then ReadMapVote
      else if Section = 'leagues' then ReadLeagues
      else if Section = 'ranking' then ReadRanking
      else if Section = 'inactivity' then ReadInactivity
      else if Section = 'glicko2' then ReadGlicko2
      else if Section = 'openskill' then ReadOpenSkill
      else if Section = 'antifarm' then ReadAntiFarm
      else if Section = 'matches' then ReadMatches
      else if Section = 'capturetheflag' then ReadCaptureTheFlag
      else if (Section = 'mechanics') or (Section = 'options') then ReadMechanics
      else if Section = 'identity' then ReadIdentity
      else if Section = 'accounts' then ReadAccounts
      else if Section = 'mail' then ReadMail
      else if Section = 'admin' then ReadAdmin
      else if Section = 'rights' then ReadRights
      else if Section = 'messages' then ReadMessages
      else if Section = 'hud' then ReadHud
      else if Section = 'sprees' then ReadSprees
      else if Section = 'commands' then ReadCommands
      else if Section = 'lastfight' then ReadLastFight
      else if Section = 'fightlog' then ReadFightLog
      else if Section = 'seasons' then ReadSeasons
      else if Section = 'achievements' then ReadAchievements
      else if Section = 'export' then ReadExport
      else if Section = 'webhook' then ReadWebhook
      else if Section = 'protection' then ReadProtection
      else if Section = 'ranks' then ReadRanks
      else if Section = '' then
        Unknown
      else if not SectionWarned then
      begin
        { a misspelt section is reported once, not once for every line in it }
        Warn(Format('[%s] is not a known section, its settings are ignored', [Section]));
        SectionWarned := True;
      end;
    end;
    LineNo := 0;
    CheckConfig;
    Result := True;
  finally
    L.Free;
  end;
end;

{ The text of settings.ini goes through here, never through Format: a % the admin wrote that is no
  %s or %d stays a %, and a name of a player may hold any character. }
function SpreeText(const Template: AnsiString; const Names: array of AnsiString; Kills: LongInt): AnsiString;
var
  i, n: LongInt;
  c: AnsiChar;
begin
  Result := '';
  n := 0;
  i := 1;
  while i <= Length(Template) do
  begin
    c := Template[i];
    if (c = '%') and (i < Length(Template)) then
    begin
      case Template[i + 1] of
        's', 'S':
          begin
            if n <= High(Names) then
              Result := Result + Names[n];
            Inc(n);
            Inc(i, 2);
            Continue;
          end;
        'd', 'D':
          begin
            Result := Result + IntToStr(Kills);
            Inc(i, 2);
            Continue;
          end;
        '%':
          begin
            Result := Result + '%';
            Inc(i, 2);
            Continue;
          end;
      end;
    end;
    Result := Result + c;
    Inc(i);
  end;
end;

function SpreeLevelOf(const C: TZSConfig; Kills: LongInt): LongInt;
var
  k: LongInt;
begin
  for k := 0 to C.SpreeLevelCount - 1 do
    if C.SpreeLevels[k].Kills = Kills then
      Exit(k);
  Result := -1;
end;

end.
