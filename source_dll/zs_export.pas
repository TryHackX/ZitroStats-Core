unit zs_export;

{ JSON exports for websites and optional webhooks.

  stats.json   (JSONExportPath)  ranking top, maps, weapons, recent seasons. The keys of the
               4.x file are kept, "format": 2 marks the additions. The *_px keys hold distances
               in pixels (14 px = 1 m, the scale Soldat uses), the *_m keys the same in meters.
  players.json (FullExportPath)  every account with its detailed statistics.

  Neither file contains IP addresses, hardware IDs, SteamIDs or e-mail addresses.
  The JSON text is built on the engine thread and written by the IO thread (atomic replace);
  players.json a part every timer run, so the engine never stops for the whole file.
  Webhooks are posted by the service thread; events: export, match, season, record.

  Everything here only reads statistics. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Math, zs_types, zs_util, zs_config, zs_db, zs_rank, zs_rating, zs_weapons, zs_rules,
  zs_identity, zs_store, zs_service, zs_engine, zs_commands;

{ periodic and requested exports, deferred server record webhooks; called by the engine timers }
procedure ExportTick(E: TZSEngine; NowMs: Int64);
procedure WebhookMatch(E: TZSEngine);
function WebhookWanted(E: TZSEngine; const Event: AnsiString): Boolean;
procedure WebhookSeason(E: TZSEngine; ArchiveIndex: LongInt);
{ the event "players": somebody plays again; False = [Webhook] does not ask for it }
function WebhookPlayers(E: TZSEngine): Boolean;
{ this server in a line of its own: Climb, or the mode it plays }
function ServerLabel(E: TZSEngine): AnsiString;
{ the detailed statistics of one account, the same object players.json holds }
function PlayerJson(E: TZSEngine; Index: LongInt; Rank: LongInt = -1): AnsiString;
{ for the website (FullJson): the whole record of a map (zs_maps.data) and of the server (zs_server.data) }
function MapJson(E: TZSEngine; Index: LongInt): AnsiString;
function ServerJson(E: TZSEngine; const Totals: array of TWeaponTotals): AnsiString;

implementation

uses
  zs_climbrec, zs_climb, zs_fields, zs_climb_histogram, zs_matrix;

const
  RECORD_SETTLE_MS = 5 * 60 * 1000;   { a new online peak is reported after it held for 5 minutes }
  FULL_PART_BYTES = 1024 * 1024;      { players.json: a part holds about this much text at most }
  FULL_PART_MICROS = 20000;           { and takes about this much of a timer run }
  MODE_NAMES: array[0..6] of AnsiString = ('DM', 'PM', 'TM', 'CTF', 'RM', 'INF', 'HTF');
  TEAM_NAMES: array[0..5] of AnsiString = ('none', 'alpha', 'bravo', 'charlie', 'delta', 'spectator');

type
  TJson = record
    Buf: AnsiString;
    Len: LongInt;
  end;

var
  NameCodepage: LongInt = 1250;   { [General] SourceCodepage, set by every entry point }
  StateOwner: TZSEngine = nil;
  LastExportMs: Int64;
  PeakPosted: LongInt;
  PeakSeen: LongInt;
  PeakChangedMs: Int64;
  { players.json being built: the accounts (by id) when it started, the next of them (-1 = none
    being built), the accounts written, the file and the mark of who waits for it }
  FullIds: TIntArray;
  FullNext: LongInt = -1;
  FullCount: LongInt;
  FullPath: AnsiString;
  FullTag: LongInt;

procedure Put(var W: TJson; const S: AnsiString);
var
  n: LongInt;
begin
  n := Length(S);
  if n = 0 then
    Exit;
  if W.Len + n > Length(W.Buf) then
    SetLength(W.Buf, Max(W.Len + n, Length(W.Buf) * 2 + 16384));
  Move(S[1], W.Buf[W.Len + 1], n);
  Inc(W.Len, n);
end;

function Text(const W: TJson): AnsiString;
begin
  Result := Copy(W.Buf, 1, W.Len);
end;

function KS(const Key, Value: AnsiString): AnsiString;
begin
  Result := JsonStr(Key) + ': ' + JsonStr(CpToUtf8(Value, NameCodepage));
end;

function KI(const Key: AnsiString; V: Int64): AnsiString;
begin
  Result := JsonStr(Key) + ': ' + IntToStr(V);
end;

function KF(const Key: AnsiString; V: Double; Decimals: LongInt): AnsiString;
begin
  Result := JsonStr(Key) + ': ' + FloatStr(V, Decimals);
end;

function KB(const Key: AnsiString; V: Boolean): AnsiString;
begin
  Result := JsonStr(Key) + ': ' + BoolToStr(V, 'true', 'false');
end;

{ a whole number of a measured value: Round raises on a NaN, an infinity or a value beyond Int64,
  which would stop the whole export }
function WholeOf(V: Double): Int64;
begin
  if IsNan(V) or IsInfinite(V) or (Abs(V) > 9.0E18) then
    Result := 0
  else
    Result := Round(V);
end;

function KT(const Key: AnsiString; T: TDateTime): AnsiString;
begin
  Result := JsonStr(Key) + ': ' + JsonTime(T);
end;

function ModeName(GameStyle: LongInt): AnsiString;
begin
  if (GameStyle >= 0) and (GameStyle <= High(MODE_NAMES)) then
    Result := MODE_NAMES[GameStyle]
  else
    Result := 'unknown';
end;

function ServerLabel(E: TZSEngine): AnsiString;
begin
  if E.Cfg.ClimbEnabled then
    Result := 'Climb'
  else
    Result := ModeName(E.Match.GameStyle);
end;

function RatingSystemName(E: TZSEngine): AnsiString;
begin
  case E.RatingSystem of
    RS_MMR: Result := 'mmr';
    RS_GLICKO2: Result := 'glicko2';
    RS_OPENSKILL: Result := 'openskill';
    else Result := 'elo';
  end;
end;

function Perf(E: TZSEngine; const P: TPlayerProfile): Double;
begin
  Result := PerformanceRating(P, E.Match.GameStyle, E.Match.Survival, E.Match.FriendlyFire, E.Cfg.RatingMode);
end;

{ the value of the selected ranking system; with elo (points) the MMR, like !topskill }
function Skill(E: TZSEngine; const P: TPlayerProfile; Family: LongInt): Double;
begin
  case E.RatingSystem of
    RS_GLICKO2: Result := GlickoConservative(P.Glicko[Family], E.Cfg.GlickoConservative);
    RS_OPENSKILL: Result := OpenSkillOrdinal(P.OpenSkill[Family]);
    else Result := P.Mmr[Family].R;
  end;
end;

{ while nothing is saved only the players are news: the records, matches and seasons are not in the statistics }
function WebhookWanted(E: TZSEngine; const Event: AnsiString): Boolean;
begin
  Result := E.Cfg.WebhookEnabled and (Trim(E.Cfg.WebhookUrl) <> '') and (not E.IsReadOnly or (Event = 'players')) and
    (Pos(',' + Event + ',', ',' + StringReplace(LowerCase(E.Cfg.WebhookEvents), ' ', '', [rfReplaceAll]) + ',') > 0);
end;

{ a player name inside a Discord message: markdown characters are shown as they are }
function DiscordName(const S: AnsiString): AnsiString;
var
  i: LongInt;
begin
  Result := '';
  for i := 1 to Length(S) do
  begin
    if S[i] in ['\', '*', '_', '~', '`', '|', '>', '[', ']'] then
      Result := Result + '\';
    Result := Result + S[i];
  end;
end;

function DayText(T: TDateTime): AnsiString;
begin
  if T <= 0 then
    Result := '?'
  else
    Result := FormatDateTime('dd"."mm"."yyyy', T);
end;

{ Payload is the event as JSON; Summary is the same event as a chat message, sent instead
  when [Webhook] Format = discord. Discord takes at most 2000 characters, and a player
  called @everyone must not ping the whole channel. }
procedure PostWebhook(E: TZSEngine; const Payload, Summary: AnsiString);
var
  Job: TServiceJob;
begin
  Job := NewServiceJob(svHttpPost);
  Job.Url := Trim(E.Cfg.WebhookUrl);
  if E.Cfg.WebhookFormat = 'discord' then
    Job.Payload := '{' + JsonStr('content') + ': ' + JsonStr(CpToUtf8(Copy(Summary, 1, 1900), NameCodepage)) +
      ', "allowed_mentions": {"parse": []}}'
  else
    Job.Payload := Payload;
  if not E.SubmitJob(Job) then
    E.WriteServer('[ZitroStats] webhook skipped, the service queue is full');
end;

procedure WriteText(E: TZSEngine; const Path, Data: AnsiString; Tag: LongInt = 0);
var
  Job: TStoreJob;
begin
  if (E.IO = nil) or (Trim(Path) = '') then
    Exit;
  Job := NewJob(sjWriteFile, 0, Tag);
  Job.Path := ResolvePath(Path);
  Job.Data := Data;
  E.IO.Enqueue(Job);
end;

{ ---------------- stats.json ---------------- }

procedure PlayerCompat(E: TZSEngine; var W: TJson; Idx, Rank: LongInt);
var
  P: PPlayerProfile;
  Shots: Int64;
begin
  P := E.DB.Profiles[Idx];
  Shots := Max(Int64(P^.Shots), Int64(P^.ShotsHits));
  Put(W, '{' + KI('rank', Rank) + ', ' + KI('id', P^.ID) + ', ' + KS('name', P^.ActiveName) + ', ' + KS('tier', E.TierName(Idx)) + ', ' +
    KI('points', P^.Points) + ', ' + KF('rating', Perf(E, P^), 1) + ', ' + KF('kdr', P^.Kills / Max(1, P^.Deaths), 2) + ', ' +
    KI('kills', P^.Kills) + ', ' + KI('deaths', P^.Deaths) + ', ' + KI('selfkills', P^.Selfkills) + ', ' + KI('assists', P^.Assist) + ', ' +
    KI('headshots', P^.ShotsHitsHead) + ', ' + KF('accuracy_pct', Min(100.0, SafeDivD(P^.ShotsHits * 100.0, Shots)), 1) + ', ' +
    KF('headshot_pct', Min(100.0, SafeDivD(P^.ShotsHitsHead * 100.0, P^.ShotsHits)), 1) + ', ' + KI('playtime_sec', P^.TimePlayed) + ', ' +
    KI('max_killstreak', P^.MaxKillStreak) + ', ' + KI('longest_kill_px', WholeOf(P^.LongestKillDistance * PIXELS_PER_METER)) + ', ' +
    KI('longest_barret_px', WholeOf(P^.LongestBarrettDistance * PIXELS_PER_METER)) + ', ' +
    KI('avg_kill_dist_px', WholeOf(SafeDivD(P^.TotalKillDistance, P^.KillDistanceCount) * PIXELS_PER_METER)) + ', ' +
    KF('damage_dealt', P^.DamageDealt, 0) + ', ' + KF('damage_received', P^.DamageReceived, 0) + ', ' +
    KF('damage_ratio', SafeDivD(P^.DamageDealt, P^.DamageReceived), 2) + ', ' + KI('first_bloods', P^.FirstBloodCount) + ', ' +
    KI('round_first_bloods', P^.RoundFirstBloodCount) + ', ' +
    KI('first_damage', P^.FirstDamageCount) + ', ' +
    KF('longest_kill_m', P^.LongestKillDistance, 1) + ', ' + KF('longest_barrett_m', P^.LongestBarrettDistance, 1) + ', ' +
    KF('avg_kill_dist_m', SafeDivD(P^.TotalKillDistance, P^.KillDistanceCount), 1) + ', ' + KI('wins', P^.Wins) + ', ' +
    KI('loses', P^.Loses) + ', ' + KI('draws', P^.Draws) + ', ' + KI('caps', P^.FlagsScore) + ', ' +
    KI('season_points', P^.SeasonPoints) + ', ' + KI('achievements', Length(P^.Achievements)) + ', ' +
    KB('registered', IsRegistered(P^)) + ', ' + KT('last_seen', P^.LastPlayedTime) + '}');
end;

{ average players in every tenth of the match time; null for a tenth without data }
function PlayerCurveJson(const M: TMapProfile): AnsiString;
var
  k: LongInt;
begin
  Result := '[';
  for k := 0 to 9 do
  begin
    if k > 0 then
      Result := Result + ', ';
    if M.CurveSecs[k] > 0 then
      Result := Result + FloatStr(M.CurveSum[k] / M.CurveSecs[k], 2)
    else
      Result := Result + 'null';
  end;
  Result := Result + ']';
end;

procedure MapObject(var W: TJson; const M: TMapProfile);
var
  Stayed: AnsiString;
begin
  if M.EndHumansSum > 0 then
    Stayed := FloatStr(Min(100.0, M.StayedHumansSum * 100.0 / M.EndHumansSum), 1)
  else
    Stayed := 'null';
  Put(W, '{' + KI('id', M.ID) + ', ' + KS('map', M.MapName) + ', ' + KI('plays', M.ActiveMapPlays) + ', ' + KI('kills', M.Kills) + ', ' +
    KI('selfkills', M.Selfkills) + ', ' + KI('playtime_sec', M.ActiveTimePlays) + ', ' + KI('caps', M.FlagsScore) + ', ' +
    KI('alpha_wins', M.AlphaWins) + ', ' + KI('bravo_wins', M.BravoWins) + ', ' + KI('draws', M.Draws) + ', ' +
    KI('avg_match_sec', WholeOf(AvgMatchSeconds(M))) + ', ' +
    KF('avg_players', SafeDivD(M.HumansSampleSum, M.HumansSampleCount), 1) + ', ' + KF('fastest_cap_sec', M.FastestCapSeconds, 2) + ', ' +
    KI('votes_started', M.VoteStarts) + ', ' + KI('votes_won', M.VotesPassed) + ', ' + KI('voted_in', M.VotedIn) + ', ' +
    JsonStr('stayed_pct') + ': ' + Stayed + ', ' + JsonStr('players_by_time') + ': ' + PlayerCurveJson(M) + ', ' +
    KF('longest_hit_m', M.LongestHit, 1) + ', ' + KF('avg_hit_dist_m', SafeDivD(M.HitDistSum, M.HitDistCount), 1) + ', ' +
    KF('avg_hit_flight_sec', SafeDivD(M.HitAirTicks, M.HitAirCount) / TICKS_PER_SECOND, 2) + ', ' +
    KF('avg_kill_flight_sec', SafeDivD(M.KillAirTicks, M.KillAirCount) / TICKS_PER_SECOND, 2) + ', ' +
    KT('last_played', M.LastPlayedTime) + '}');
end;

{ the same totals as !topweapons and !server }
procedure WriteWeaponsArray(E: TZSEngine; var W: TJson; const T: array of TWeaponTotals);
var
  S: LongInt;
  G: ^TWeaponGlobal;
  First: Boolean;
begin
  Put(W, '[');
  First := True;
  for S := 0 to WSLOT_COUNT - 1 do
  begin
    G := @E.DB.Server.WeaponGlobal[S];
    if (T[S].Kills = 0) and (T[S].Shots = 0) and (T[S].Hits = 0) and (G^.Picks = 0) then
      Continue;
    if not First then
      Put(W, ',');
    First := False;
    Put(W, LineEnding + '    {' + KS('name', SlotName(S)) + ', ' + KS('key', LowerCase(SlotShortName(S))) + ', ' +
      KI('kills', T[S].Kills) + ', ' + KI('deaths', T[S].Deaths) + ', ' +
      KI('shots', T[S].Shots) + ', ' + KI('hits', T[S].Hits) + ', ' + KI('headshots', T[S].Headshots) + ', ' +
      KF('accuracy_pct', Min(100.0, SafeDivD(T[S].Hits * 100.0, T[S].Shots)), 1) + ', ' +
      KF('headshot_pct', Min(100.0, SafeDivD(T[S].Headshots * 100.0, T[S].Hits)), 1) + ', ' +
      KF('damage', T[S].Damage, 0) + ', ' + KI('time_sec', T[S].Time) + ', ' +
      KF('damage_per_min', SafeDivD(T[S].Damage * 60.0, T[S].Time), 1) + ', ' +
      KF('hits_per_kill', SafeDivD(T[S].Hits, T[S].Kills), 2) + ', ' +
      KF('longest_kill_m', T[S].Longest, 1) + ', ' +
      KF('avg_kill_dist_m', SafeDivD(G^.KillDistSum, G^.KillDistCount), 1) + ', ' +
      KF('longest_hit_m', T[S].LongestHit, 1) + ', ' + KF('avg_hit_dist_m', SafeDivD(T[S].HitDistSum, T[S].HitDistCount), 1) +
      ', ' + KF('avg_hit_flight_sec', SafeDivD(T[S].HitAirTicks, T[S].HitAirCount) / TICKS_PER_SECOND, 2) + ', ' +
      KF('avg_kill_flight_sec', SafeDivD(T[S].KillAirTicks, T[S].KillAirCount) / TICKS_PER_SECOND, 2) + ', ' +
      KF('avg_ttk_sec', SafeDivD(G^.TTKSumTicks, G^.TTKCount) / TICKS_PER_SECOND, 2) + ', ' + KI('picks', G^.Picks) + ', ' +
      KI('picks_alpha', G^.PicksTeam[1]) + ', ' + KI('picks_bravo', G^.PicksTeam[2]) + ', ' +
      KI('picks_charlie', G^.PicksTeam[3]) + ', ' + KI('picks_delta', G^.PicksTeam[4]) + ', ' +
      KI('vest_kills', G^.VestKills) + '}');
  end;
  Put(W, LineEnding + '  ]');
end;

procedure WeaponsArray(E: TZSEngine; var W: TJson);
var
  T: array[0..WSLOT_COUNT - 1] of TWeaponTotals;
begin
  CollectWeaponTotals(E, T);
  WriteWeaponsArray(E, W, T);
end;

{ ---------------- climb.json ([Climb], zs_engine_climb.inc) ---------------- }

function ClimbMs(Ticks: LongInt): Int64;
begin
  Result := (Int64(Ticks) * 1000 + TICKS_PER_SECOND div 2) div TICKS_PER_SECOND;
end;

function ClimbTypeText(T: LongInt): AnsiString;
begin
  case T of
    CLIMB_TYPE_NADE: Result := 'nade';
    CLIMB_TYPE_COOP: Result := 'coop';
    CLIMB_TYPE_BROKEN: Result := 'broken';
  else
    Result := 'normal';
  end;
end;

function SplitsList(const Splits: TClimbSplits): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to High(Splits) do
  begin
    if k > 0 then
      Result := Result + ',';
    Result := Result + IntToStr(Splits[k]);
  end;
end;

procedure ClimbRunJson(E: TZSEngine; var W: TJson; const R: TClimbRunRec);
var
  k: LongInt;
begin
  Put(W, '{' + KI('run', R.RunId) + ', ' + KS('map', R.MapName) + ', ' + KS('mode', LowerCase(ClimbModeTitle(R.Mode))) +
    ', ' + KI('id', R.AccountId) + ', ' + KS('name', R.PlayerName) + ', ' + KI('ticks', R.Ticks) + ', ' +
    KI('ms', ClimbMs(R.Ticks)) + ', ' + KS('time', FormatClimbTicks(R.Ticks)) + ', ' + KT('date', R.Date) + ', ' +
    KS('status', ClimbStatusTitle(R.Status)) + ', ' + KS('flags', ClimbFlagsText(R.Flags)) + ', ' + KI('loads', R.Loads) +
    ', ' + KI('saves', R.Saves) + ', ' + KF('max_step_px', R.MaxStep / 10, 1) + ', ' + KB('replay', R.Replay) + ', ' +
    KS('decided_by', R.DecidedBy) + ', ' + KT('decided', R.DecidedDate) + ', ' + KS('reason', R.Reason) + ', ' +
    KS('demo', R.Demo) + ', ' + KI('demo_at', R.DemoAt) + ', ' + KS('splits', SplitsList(R.Splits)) + ', ' +
    KS('route_id', R.RouteId) + ', ' + KS('route_zones', R.RouteZones) + ', "squad": [');
  for k := 0 to High(R.Squad) do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, '{' + KI('id', R.Squad[k].AccountId) + ', ' + KS('name', R.Squad[k].Name) + ', ' +
      KF('share', R.Squad[k].Share / 10, 1) + ', ' + KI('carried_px', R.Squad[k].Carried) + ', ' +
      KI('height_px', R.Squad[k].Height) + ', ' + KI('held_ticks', R.Squad[k].Holds) + ', ' +
      KI('passes', R.Squad[k].Passes) + ', ' + KB('capped', R.Squad[k].Capped) + '}');
  end;
  Put(W, ']}');
end;

{ the maps played as climb maps with their best times, the runs that wait for a check and the last
  runs that set a personal best; no login data, as in stats.json }
function ClimbJson(E: TZSEngine): AnsiString;
var
  W: TJson;
  M, Mode, k, n, Top, Sug, Triers, Idx, Place: LongInt;
  Board, Ids, Places: TIntArray;
  T: PClimbTime;
  CR: PClimbRunRec;
  First: Boolean;
  Per: Double;
  A: TClimbAccount;
  Rows, Recs, AccIds: TIntArray;
  Keys: array of Int64;
begin
  W.Buf := '';
  W.Len := 0;
  Top := Max(1, E.Cfg.ClimbJsonTop);
  Put(W, '{' + KI('format', 1) + ', ' + KT('generated', Now) + ', ' +
    KI('tick_rate', TICKS_PER_SECOND) + ', "players": [');
  { the players with climb points by the points of their PURE times (the best JsonTop x 10), in the order of the
    climb rankings (ClimbBefore: the points to a millionth, the records, the account number). "rank" is the place
    on !climbtop and on the website, 0 for an account with SAVE or COOP points only, which those rankings of
    PURE do not hold }
  Rows := nil;
  Recs := nil;
  AccIds := nil;
  Keys := nil;
  SetLength(Rows, E.DB.ProfileCount);
  SetLength(Recs, E.DB.ProfileCount);
  SetLength(AccIds, E.DB.ProfileCount);
  SetLength(Keys, E.DB.ProfileCount);
  n := 0;
  for Idx := 0 to E.DB.ProfileCount - 1 do
    if E.DB.Valid(Idx) then
    begin
      A := E.ClimbAccountOf(E.DB.Profiles[Idx]^.ID);
      if (A.Pure <= 0) and (A.Save <= 0) and (A.Coop <= 0) then
        Continue;
      Rows[n] := Idx;
      AccIds[n] := E.DB.Profiles[Idx]^.ID;
      Keys[n] := ClimbPointsKey(A.Pure);
      Recs[n] := A.Records;
      Inc(n);
    end;
  ClimbSortAccounts(Keys, Recs, AccIds, Rows, n);
  for k := 0 to Min(n, Top * 10) - 1 do
  begin
    A := E.ClimbAccountOf(AccIds[k]);
    { the accounts with PURE points come first, so their place here is their place on !climbtop }
    if Keys[k] > 0 then
      Place := k + 1
    else
      Place := 0;
    if k > 0 then
      Put(W, ',');
    Put(W, '{' + KI('rank', Place) + ', ' + KI('id', AccIds[k]) + ', ' +
      KS('name', E.DB.Profiles[Rows[k]]^.ActiveName) + ', ' + KF('points', A.Pure, 1) + ', ' + KF('save_points', A.Save, 1) +
      ', ' + KF('coop_points', A.Coop, 1) +
      ', ' + KI('maps', A.Maps) + ', ' + KI('records', A.Records) + ', ' + KI('top3', A.Top3) + ', ' +
      KI('runs', E.DB.Profiles[Rows[k]]^.ClimbAttempts) + ', ' + KI('finishes', E.DB.Profiles[Rows[k]]^.ClimbFinishes) + ', ' +
      KI('seconds', E.DB.Profiles[Rows[k]]^.ClimbSeconds) + '}');
  end;
  Put(W, '], "maps": [');
  First := True;
  for M := 0 to E.DB.MapCount - 1 do
  begin
    if (E.DB.Maps[M].ClimbAttempts = 0) and (Length(E.DB.Maps[M].ClimbFinishHistory) = 0) and
       (Length(E.DB.Climb.OfMap(E.DB.Maps[M].MapName)) = 0) then
      Continue;
    if not First then
      Put(W, ',');
    First := False;
    Put(W, '{' + KS('name', E.DB.Maps[M].MapName) + ', ' + KS('type', ClimbTypeText(E.DB.Maps[M].ClimbType)) + ', ' +
      KI('tier', E.DB.Maps[M].ClimbTier) + ', ' + KI('runs', E.DB.Maps[M].ClimbAttempts) + ', ' +
      KI('finished', E.DB.Maps[M].ClimbFinishes) + ', ' + KI('resets', E.DB.Maps[M].ClimbResets) + ', ' +
      KI('seconds', E.DB.Maps[M].ClimbSeconds) + ', ' + KI('min_ticks', E.DB.Maps[M].ClimbMinTicks) + ', ' +
      KI('first_id', E.DB.Maps[M].ClimbFirstId) + ', ');
    Sug := E.ClimbSuggestTier(M, Per, Triers);
    Put(W, KI('tier_used', E.ClimbTierOf(M)) + ', ' + KI('tier_suggested', Sug) + ', ' + KF('runs_per_finish', Per, 2) +
      ', ' + KI('players_tried', Triers) + ', ' + KS('checkpoints', E.DB.Maps[M].ClimbZones) + ', ' +
      KB('ranked', E.DB.Maps[M].ClimbRanked = 1) + ', ' + KB('scores', E.ClimbMapScores(M)) + ', ');
    if E.DB.Maps[M].ClimbFirstId > 0 then
      Put(W, KS('first_name', E.ClimbAccountName(E.DB.Maps[M].ClimbFirstId)) + ', ')
    else
      Put(W, '"first_name": null, ');
    Put(W, KT('first_date', E.DB.Maps[M].ClimbFirstTime) + ', "finish_histogram": ' +
      FinishHistoryJSON(E.DB.Maps[M].ClimbFinishHistory, E.Cfg.MySQLServerID) + ', "times": {');
    for Mode := CLIMB_PURE to CLIMB_COOP do
    begin
      if Mode > CLIMB_PURE then
        Put(W, ', ');
      Put(W, JsonStr(LowerCase(ClimbModeTitle(Mode))) + ': [');
      Board := E.DB.Climb.Board(E.DB.Maps[M].MapName, Mode);
      { a coop squad is one place }
      if Mode = CLIMB_COOP then
        Places := E.CoopPlaces(Board)
      else
      begin
        SetLength(Places, Length(Board) + 1);
        for k := 0 to High(Board) do
          Places[k] := k + 1;
      end;
      for k := 0 to Min(Length(Board), Top) - 1 do
      begin
        T := E.DB.Climb[Board[k]];
        if k > 0 then
          Put(W, ',');
        Put(W, '{' + KI('rank', Places[k]) + ', ' + KI('id', T^.AccountId) + ', ' + KS('name', E.ClimbAccountName(T^.AccountId)) +
          ', ' + KI('ticks', T^.BestTicks) + ', ' + KI('ms', ClimbMs(T^.BestTicks)) + ', ' + KS('time', FormatClimbTicks(T^.BestTicks)) +
          ', ' + KT('date', T^.BestDate) + ', ' + KI('finishes', T^.Finishes) + ', ' + KI('runs', T^.Attempts) + ', ' +
          KS('status', ClimbStatusTitle(T^.Status)) + ', ' + KI('run', T^.BestRun) + ', ' + KF('points', T^.Points, 1) + '}');
      end;
      Put(W, ']');
    end;
    Put(W, '}}');
  end;
  Put(W, '], "pending": [');
  Ids := E.DB.Climb.PendingRuns;
  n := 0;
  for k := 0 to High(Ids) do
  begin
    CR := E.DB.Climb.Run(Ids[k]);
    if CR = nil then
      Continue;
    if n > 0 then
      Put(W, ',');
    ClimbRunJson(E, W, CR^);
    Inc(n);
  end;
  Put(W, '], "recent": [');
  n := 0;
  for k := E.DB.Climb.RunPlaces - 1 downto 0 do
  begin
    CR := E.DB.Climb.RunItems[k];
    if (CR = nil) or (CR^.Status = CLIMB_REJECTED) then
      Continue;
    if n > 0 then
      Put(W, ',');
    ClimbRunJson(E, W, CR^);
    Inc(n);
    if n >= 50 then
      Break;
  end;
  Put(W, ']}');
  Result := Text(W);
end;

{ the maps of the export by their played time, longest first - a stable merge sort }
procedure SortMapsByTime(E: TZSEngine; var Rows: array of LongInt);
var
  Tmp: array of LongInt;
  n, Width, Lo, Mid, Hi, a, b, t, k: LongInt;
begin
  n := Length(Rows);
  if n < 2 then
    Exit;
  SetLength(Tmp, n);
  Width := 1;
  while Width < n do
  begin
    Lo := 0;
    while Lo < n do
    begin
      if Lo + Width < n then Mid := Lo + Width else Mid := n;
      if Mid + Width < n then Hi := Mid + Width else Hi := n;
      a := Lo;
      b := Mid;
      t := Lo;
      while (a < Mid) and (b < Hi) do
      begin
        { the right one first only when it was played longer: equal times keep their order }
        if E.DB.Maps[Rows[b]].ActiveTimePlays > E.DB.Maps[Rows[a]].ActiveTimePlays then
        begin
          Tmp[t] := Rows[b];
          Inc(b);
        end
        else
        begin
          Tmp[t] := Rows[a];
          Inc(a);
        end;
        Inc(t);
      end;
      while a < Mid do
      begin
        Tmp[t] := Rows[a];
        Inc(a);
        Inc(t);
      end;
      while b < Hi do
      begin
        Tmp[t] := Rows[b];
        Inc(b);
        Inc(t);
      end;
      Lo := Hi;
    end;
    for k := 0 to n - 1 do
      Rows[k] := Tmp[k];
    Width := Width * 2;
  end;
end;

function StatsJson(E: TZSEngine): AnsiString;
var
  W: TJson;
  r, Idx, Count, k, n, S: LongInt;
  Rows: array of LongInt;
  SE: ^TSeasonEntry;
begin
  W.Buf := '';
  W.Len := 0;
  Put(W, '{' + LineEnding);
  Put(W, '  ' + KI('format', 2) + ',' + LineEnding);
  Put(W, '  ' + KS('generator', 'ZitroStats ' + ZS_VERSION_STR) + ',' + LineEnding);
  Put(W, '  ' + KT('generated_at', Now) + ',' + LineEnding);
  Put(W, '  ' + KS('version', ZS_VERSION_STR) + ',' + LineEnding);
  Put(W, '  ' + KI('total_players', E.DB.LiveProfiles) + ',' + LineEnding);
  Put(W, '  ' + KI('total_maps', E.DB.MapCount) + ',' + LineEnding);
  Put(W, '  "server": {' + KI('online', E.HumansOnline) + ', ' + KS('map', E.Match.MapName) + ', ' + KS('mode', ModeName(E.Match.GameStyle)) + ', ' +
    KI('peak_online', E.DB.Server.PeakOnlineCount) + ', ' + KT('peak_online_date', E.DB.Server.PeakOnlineDate) + ', ' +
    KI('total_matches', E.DB.Server.TotalMatches) + ', ' + KS('rating_system', RatingSystemName(E)) + ', ' +
    KI('season', E.DB.Server.SeasonId) + ', ' + KT('season_end', E.DB.Server.SeasonEnd) + '},' + LineEnding);

  Put(W, '  "players": [');
  Count := Min(E.DB.Ranks[RANK_POINTS].Count, Max(1, E.Cfg.JSONExportTopCount));
  n := 0;
  for r := 1 to Count do
  begin
    Idx := E.DB.Ranks[RANK_POINTS].At(r);
    if not E.DB.Valid(Idx) then
      Continue;
    if n > 0 then
      Put(W, ',');
    Inc(n);
    Put(W, LineEnding + '    ');
    PlayerCompat(E, W, Idx, r);
  end;
  Put(W, LineEnding + '  ],' + LineEnding);

  { maps by played time: a stable merge sort (n log n on the engine's thread) - maps of the same time keep the
    order of their numbers }
  SetLength(Rows, E.DB.MapCount);
  for k := 0 to E.DB.MapCount - 1 do
    Rows[k] := k;
  SortMapsByTime(E, Rows);
  Put(W, '  "maps": [');
  for k := 0 to E.DB.MapCount - 1 do
  begin
    if k > 0 then
      Put(W, ',');
    Put(W, LineEnding + '    ');
    MapObject(W, E.DB.Maps[Rows[k]]);
  end;
  Put(W, LineEnding + '  ],' + LineEnding);

  Put(W, '  "weapons": ');
  WeaponsArray(E, W);
  Put(W, ',' + LineEnding);

  Put(W, '  "seasons": [');
  n := 0;
  for S := High(E.DB.Seasons) downto Max(0, High(E.DB.Seasons) - 2) do
  begin
    if n > 0 then
      Put(W, ',');
    Inc(n);
    Put(W, LineEnding + '    {' + KI('id', E.DB.Seasons[S].Id) + ', ' + KT('start', E.DB.Seasons[S].StartDate) + ', ' +
      KT('end', E.DB.Seasons[S].EndDate) + ', "top": [');
    for k := 0 to Min(2, High(E.DB.Seasons[S].Entries)) do
    begin
      if k > 0 then
        Put(W, ', ');
      SE := @E.DB.Seasons[S].Entries[k];
      Put(W, '{' + KI('place', SE^.Place) + ', ' + KS('name', SE^.Name) + ', ' + KI('season_points', SE^.SeasonPoints) + ', ' +
        KI('points', SE^.Points) + '}');
    end;
    Put(W, ']}');
  end;
  Put(W, LineEnding + '  ]' + LineEnding + '}' + LineEnding);
  Result := Text(W);
end;

{ ---------------- players.json ---------------- }

{ the key of a weapon slot as players.json has it }
function SlotKey(Slot: LongInt): AnsiString;
begin
  Result := LowerCase(SlotShortName(Slot));
end;

{ [Matrix]: the account over all its maps, for its profile on the website. "matchups": its weapon, the weapon of the
  opponent, its kills, its deaths. "rivals": the opponents it met most (kills both ways, then the damage), both ways.
  "map_weapons": its weapons on the maps it fought most on, [weapon, kills, deaths], the most kills first }
procedure PlayerMatrix(E: TZSEngine; var W: TJson; AccountId: LongInt);
const
  RIVALS_MAX = 100;
  MAPS_MAX = 60;
  MAP_WEAPONS_MAX = 5;
var
  Sum: TPlayerMapStats;
  L: TPMRefArray;
  Swap: PPlayerMapStats;
  R: TPMRival;
  G: TPMWeapon;
  Guns: TPMWeaponArray;
  i, k, j, n, Best: LongInt;

  function Before(const A, B: TPMRival): Boolean;
  begin
    if A.Kills + A.Deaths <> B.Kills + B.Deaths then
      Result := A.Kills + A.Deaths > B.Kills + B.Deaths
    else if A.DamageDealt + A.DamageTaken <> B.DamageDealt + B.DamageTaken then
      Result := A.DamageDealt + A.DamageTaken > B.DamageDealt + B.DamageTaken
    else
      Result := A.Id < B.Id;
  end;

  function Fights(const A: TPlayerMapStats): Int64;
  begin
    Result := Int64(A.Kills) + A.Deaths;
  end;

begin
  E.DB.PM.SumAccount(AccountId, Sum);
  Put(W, ', "matchups": [');
  n := 0;
  for k := 0 to High(Sum.Matchups) do
    with Sum.Matchups[k] do
      if (Wins + Losses > 0) and (Mine >= 0) and (Mine < WSLOT_COUNT) and (Theirs >= 0) and (Theirs < WSLOT_COUNT) then
      begin
        if n > 0 then
          Put(W, ', ');
        Inc(n);
        Put(W, '[' + JsonStr(SlotKey(Mine)) + ', ' + JsonStr(SlotKey(Theirs)) + ', ' + IntToStr(Wins) + ', ' + IntToStr(Losses) + ']');
      end;
  Put(W, '], "rivals": [');
  for k := 0 to Min(High(Sum.Rivals), RIVALS_MAX - 1) do
  begin
    Best := k;
    for j := k + 1 to High(Sum.Rivals) do
      if Before(Sum.Rivals[j], Sum.Rivals[Best]) then
        Best := j;
    R := Sum.Rivals[Best];
    Sum.Rivals[Best] := Sum.Rivals[k];
    Sum.Rivals[k] := R;
    if R.Kills + R.Deaths <= 0 then
      Break;
    if k > 0 then
      Put(W, ', ');
    Put(W, '{' + KI('id', R.Id) + ', ' + KI('kills', R.Kills) + ', ' + KI('deaths', R.Deaths) + ', ' + KF('damage', R.DamageDealt, 0) + ', ' +
      KF('damage_taken', R.DamageTaken, 0) + ', ' + KI('won', R.PointsWon) + ', ' + KI('lost', R.PointsLost) + ', ' + KT('last', R.LastFight) + '}');
  end;
  Put(W, '], "map_weapons": {');
  L := E.DB.PM.OfAccount(AccountId);
  n := 0;
  for k := 0 to Min(High(L), MAPS_MAX - 1) do
  begin
    Best := k;
    for j := k + 1 to High(L) do
      if (Fights(L[j]^) > Fights(L[Best]^)) or ((Fights(L[j]^) = Fights(L[Best]^)) and (CompareText(L[j]^.MapName, L[Best]^.MapName) < 0)) then
        Best := j;
    Swap := L[Best];
    L[Best] := L[k];
    L[k] := Swap;
    if Fights(Swap^) <= 0 then
      Break;
    Guns := Copy(Swap^.Weapons);
    if Length(Guns) = 0 then
      Continue;
    if n > 0 then
      Put(W, ', ');
    Inc(n);
    Put(W, JsonStr(CpToUtf8(Swap^.MapName, NameCodepage)) + ': [');
    for j := 0 to Min(High(Guns), MAP_WEAPONS_MAX - 1) do
    begin
      Best := j;
      for i := j + 1 to High(Guns) do
        if (Guns[i].Kills > Guns[Best].Kills) or ((Guns[i].Kills = Guns[Best].Kills) and (Guns[i].Deaths > Guns[Best].Deaths)) then
          Best := i;
      G := Guns[Best];
      Guns[Best] := Guns[j];
      Guns[j] := G;
      if G.Kills + G.Deaths <= 0 then
        Break;
      if j > 0 then
        Put(W, ', ');
      Put(W, '[' + JsonStr(SlotKey(G.Slot)) + ', ' + IntToStr(G.Kills) + ', ' + IntToStr(G.Deaths) + ']');
    end;
    Put(W, ']');
  end;
  Put(W, '}');
end;

{ the rest of an account's record, for the website (zs_players.data) and players.json: every
  counter the library keeps that the keys of PlayerFull leave out, grouped - the login data (SteamID,
  HWID, IP, password, e-mail, codes, trusted computers) never }
procedure PlayerMore(E: TZSEngine; var W: TJson; const P: TPlayerProfile);
const
  RF_KEYS: array[0..RF_COUNT - 1] of AnsiString = ('ffa', 'team', 'ctf');
  PERIOD_KEYS: array[0..2] of AnsiString = ('day', 'week', 'month');
  NAMES_MAX = 30;
var
  k, n, j: LongInt;
  Cur: array[0..2] of LongInt;
  Order: array of LongInt;
  T: TDateTime;

  { hurts of a weapon: by this player to enemies, friends, himself; by friends to him }
  function Hurts(const Key: AnsiString; Shots, Enemy, Friendly, Self_, ByFriendly: LongInt): AnsiString;
  begin
    Result := JsonStr(Key) + ': {' + KI('shots', Shots) + ', ' + KI('hurts', Enemy) + ', ' + KI('hurts_friendly', Friendly) + ', ' +
      KI('hurts_self', Self_) + ', ' + KI('hurts_by_friendly', ByFriendly) + '}';
  end;

  function Zones(const Key: AnsiString; All, Head, Body, Legs: LongInt): AnsiString;
  begin
    Result := JsonStr(Key) + ': {' + KI('hits', All) + ', ' + KI('head', Head) + ', ' + KI('body', Body) + ', ' + KI('legs', Legs) + '}';
  end;

begin
  { fighting }
  Put(W, ', ' + KI('deaths_by_friendly', P.DeathsByFriendly) + ', ' + KI('posthumous_kills', P.PosthumousKills) + ', ' +
    KI('revenge_kills', P.RevengeKills) + ', ' + KI('avenger_kills', P.AvengerKills) + ', ' + KI('savior_kills', P.SaviorKills) + ', ' +
    KI('prone_kills', P.ProneKills) + ', ' + KI('camp_kills', P.CampKills) + ', ' + KI('bink_recovery_kills', P.BinkRecoveryKills) + ', ' +
    KI('spawn_kills', P.SpawnKills) + ', ' + KI('spawn_deaths', P.SpawnDeaths) + ', ' + KI('air_kills', P.AirKills) + ', ' +
    KI('height_kills', P.HeightKills) + ', ' + KI('vest_kills', P.VestKills) + ', ' + KI('explosion_multi_kills', P.ExplosionMultiKills) + ', ' +
    KI('knife_kills_life_best', P.KnifeKillsLifeBest) + ', ' + KI('barrett_long_kills', P.BarrettLongKills) + ', ' +
    KI('long_kills_100', P.LongKills100) + ', ' + KI('shutdown_kills', P.ShutDownKills) + ', ' + KI('finisher_kills', P.FinisherKills) + ', ' +
    KI('first_damage', P.FirstDamageCount) + ', ' + KF('damage_friendly', P.DamageFriendly, 0) + ', ' +
    KF('damage_friendly_received', P.DamageFriendlyReceived, 0) + ', ' + KF('longest_barrett_m', P.LongestBarrettDistance, 1) + ', ' +
    KF('best_ttk_sec', P.BestTTKTicks / TICKS_PER_SECOND, 2) + ', ' + KI('jet_sec', P.JetFlyTimeSeconds) + ', ' +
    KI('dead_sec', P.TimeDeath) + ', ' + KI('comeback_wins', P.ComebackWins) + ', ' + KI('leave_losses', P.LeaveLosses));
  { the streaks: the levels of a spree, and how many streaks reached every length (1..50, the last: 50
    or more) }
  Put(W, ', ' + KI('spree_kills', P.SpreeKills) + ', ' + KI('rampage_kills', P.RampageKills) + ', ' +
    KI('dominating_kills', P.DominatingSpreeKills) + ', ' + KI('unstoppable_kills', P.UnstoppableKills) + ', ' +
    KI('godlike_kills', P.GodlikeKills) + ', "streaks": [');
  for k := 1 to SPREE_MAX_KILLS do
  begin
    if k > 1 then
      Put(W, ',');
    Put(W, IntToStr(SpreeLivesAt(P, k)));
  end;
  Put(W, ']');
  { the kills in a row of the Pointmatch announcer }
  with P.PointmatchMode.Multi do
    Put(W, ', "multi": {' + KI('double', DOUBLE_KILL) + ', ' + KI('triple', TRIPLE_KILL) + ', ' + KI('multi', MULTI_KILL) + ', ' +
      KI('multi_x2', MULTI_KILL_X2) + ', ' + KI('serial', SERIAL_KILL) + ', ' + KI('insane', INSANE_KILLS) + ', ' +
      KI('gimme_more', GIMME_MORE) + ', ' + KI('masta_killa', MASTA_KILLA) + ', ' + KI('stop_it', STOP_IT) + ', ' + KI('mercy', MERCY) + ', ' +
      KI('cheater', CHEATER) + '}, ' + KI('pointmatch_extra_points', P.PointmatchMode.ExtraPoints));
  { feats }
  Put(W, ', ' + KI('last_stands', P.LastStand) + ', ' + KI('clutches_won', P.ClutchesWon) + ', ' + KI('dominations', P.DominatingCount) +
    ', ' + KI('revenge_feats', P.RevengeFeats) + ', ' + KI('advance_rounds_won', P.AdvanceRoundsWon) + ', ' +
    KI('advance_rounds_played', P.AdvanceRoundsPlayed));
  { the flags }
  Put(W, ', ' + KI('flags_dropped', P.FlagsDrop) + ', ' + KI('flags_thrown', P.FlagsThrown) + ', ' + KI('flagger_kills', P.FlaggerKills) + ', ' +
    KI('flagger_kill_assists', P.FlaggerKillsAssist) + ', ' + KI('savior_flagger_kills', P.SaviorFlaggerKills) + ', ' +
    KI('flagger_teamkills', P.FlaggerTeamkills) + ', ' + KI('kills_with_flag', P.KillsWhenHaveFlag) + ', ' +
    KI('teamkills_with_flag', P.TeamkillsWhenHaveFlag) + ', ' + KI('carrier_escort_kills', P.CarrierEscortKills) + ', ' +
    KI('flag_juggles', P.FlagJuggles) + ', ' + KI('contested_holds', P.ContestedHolds) + ', ' + KI('caps_under_10s', P.CapsUnder10s) + ', ' +
    KI('alpha_caps', P.AlphaScore) + ', ' + KI('bravo_caps', P.BravoScore) + ', ' + KI('alpha_team_caps', P.AlphaTeamScore) + ', ' +
    KI('bravo_team_caps', P.BravoTeamScore));
  { the teams: matches and rounds }
  Put(W, ', "teams": {"alpha": {' + KI('wins', P.AlphaWins) + ', ' + KI('loses', P.AlphaLoses) + ', ' + KI('rounds_won', P.RoundsAlphaWins) +
    ', ' + KI('rounds_lost', P.RoundsAlphaLoses) + '}, "bravo": {' + KI('wins', P.BravoWins) + ', ' + KI('loses', P.BravoLoses) + ', ' +
    KI('rounds_won', P.RoundsBravoWins) + ', ' + KI('rounds_lost', P.RoundsBravoLoses) + '}, "charlie": {' + KI('wins', P.CharlieWins) + ', ' +
    KI('loses', P.CharlieLoses) + ', ' + KI('rounds_won', P.RoundsCharlieWins) + ', ' + KI('rounds_lost', P.RoundsCharlieLoses) +
    '}, "delta": {' + KI('wins', P.DeltaWins) + ', ' + KI('loses', P.DeltaLoses) + ', ' + KI('rounds_won', P.RoundsDeltaWins) + ', ' +
    KI('rounds_lost', P.RoundsDeltaLoses) + '}}');
  { the hits on friends, by friends, on himself, and the ones of no known part of the body }
  Put(W, ', ' + KI('hits_unknown', P.ShotsHitsUnknown) + ', ' + Zones('hits_friendly', P.ShotsHitsFriendly, P.ShotsHitsFriendlyHead,
    P.ShotsHitsFriendlyBody, P.ShotsHitsFriendlyLeg) + ', ' + Zones('hits_by_friendly', P.ShotsHitsByFriendly, P.ShotsHitsByFriendlyHead,
    P.ShotsHitsByFriendlyBody, P.ShotsHitsByFriendlyLeg) + ', ' + Zones('hits_self', P.ShotsHitsSelf, P.ShotsHitsSelfHead,
    P.ShotsHitsSelfBody, P.ShotsHitsSelfLeg));
  { the special weapons }
  Put(W, ', "knives": {' + KI('throws', P.KnivesThrows) + ', ' + KI('throw_hits', P.KnivesThrowsHitsEnemy) + ', ' +
    KI('throw_hits_self', P.KnivesThrowsHitsSelf) + ', ' + KI('throw_hits_friends', P.KnivesThrowsHitsFriends) + ', ' +
    KI('throw_hits_by_friends', P.KnivesThrowsHitsByFriends) + ', ' + KI('stabs', P.KnivesStabsEnemy) + ', ' +
    KI('stabs_friendly', P.KnivesStabsFriendly) + ', ' + KI('stabs_by_friendly', P.KnivesStabsByFriendly) + '}, "chainsaw": {' +
    KI('time_sec', P.ChainsawTimeUsedSeconds) + ', ' + KI('hurts', P.ChainsawHurtsEnemy) + ', ' + KI('hurts_friendly', P.ChainsawHurtsFriendly) +
    ', ' + KI('hurts_by_friendly', P.ChainsawHurtsByFriendly) + '}, ' + Hurts('flamer', P.FlamethrowerShots, P.FlamethrowerHitsEnemy,
    P.FlamethrowerHitsFriendly, P.FlamethrowerHitsSelf, P.FlamethrowerHitsByFriendly) + ', "fists": {' + KI('hurts', P.HandsHurtsEnemy) + ', ' +
    KI('hurts_friendly', P.HandsHurtsFriendly) + ', ' + KI('hurts_by_friendly', P.HandsHurtsByFriendly) + '}, ' +
    Hurts('grenades', P.NadesThrows, P.NadeHurtsEnemy, P.NadeHurtsFriendly, P.NadeHurtsSelf, P.NadeHurtsByFriendly) + ', ' +
    Hurts('clusters', P.ClusterNadesThrows, P.ClusterNadesHurtsEnemy, P.ClusterNadesHurtsFriendly, P.ClusterNadesHurtsSelf,
    P.ClusterNadesHurtsByFriendly) + ', ' + Hurts('m79', P.M79Shots, P.M79HurtsEnemy, P.M79HurtsFriendly, P.M79HurtsSelf,
    P.M79HurtsByFriendly) + ', ' + Hurts('law', P.M72LAWShots, P.M72LAWHurtsEnemy, P.M72LAWHurtsFriendly, P.M72LAWHurtsSelf,
    P.M72LAWHurtsByFriendly) + ', ' + Hurts('bow', P.BowFlamedArrowsShots, P.BowFlamedArrowsHurtsEnemy, P.BowFlamedArrowsHurtsFriendly,
    P.BowFlamedArrowsHurtsSelf, P.BowFlamedArrowsHurtsByFriendly) + ', "m2": {' + KI('hits', P.M2MGHitsEnemy) + ', ' +
    KI('hits_friendly', P.M2MGHitsFriendly) + ', ' + KI('hits_by_friendly', P.M2MGHitsByFriendly) + '}');
  { the records of Rambo and Hold the Flag }
  with P.RamboMode do
    Put(W, ', "rambo": {' + KI('rambo_kills', KillRamboCount) + ', ' + KI('bow_kills', KillsByBow) + ', ' + KI('bow_pickups', GetsBow) + ', ' +
      KI('bow_drops', DropBow) + ', ' + KI('kills_no_rambo', KillsWhenNoRambo) + ', ' + KI('deaths_no_rambo', DeathsWhenNoRambo) + ', ' +
      KI('time_with_bow', TimeWithBow) + ', ' + KI('time_without_bow', TimeWithoutBow) + '}');
  with P.HTFMode do
    Put(W, ', "htf": {' + KI('points', PointsScored) + ', ' + KI('team_points', TeamPointsScored) + ', ' + KI('alpha_points', AlphaPointsScored) +
      ', ' + KI('bravo_points', BravoPointsScored) + ', ' + KI('alpha_team_points', AlphaTeamPointsScored) + ', ' +
      KI('bravo_team_points', BravoTeamPointsScored) + ', ' + KI('time_with_flag', TimeWhenHaveFlag) + ', ' +
      KI('time_team_flag', TimeWhenTeamHaveFlag) + ', ' + KI('time_no_flag', TimeWhenNotHaveFlag) + ', ' +
      KI('time_team_no_flag', TimeWhenTeamNotHaveFlag) + '}');
  { the rating systems by the families of modes }
  Put(W, ', "ratings": {');
  for k := 0 to RF_COUNT - 1 do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, JsonStr(RF_KEYS[k]) + ': {' + KF('glicko', P.Glicko[k].R, 0) + ', ' + KF('glicko_rd', P.Glicko[k].RD, 0) + ', ' +
      KI('glicko_games', P.Glicko[k].Games) + ', ' + KF('openskill', P.OpenSkill[k].Mu, 2) + ', ' + KF('openskill_sigma', P.OpenSkill[k].Sigma, 2) +
      ', ' + KI('openskill_games', P.OpenSkill[k].Games) + ', ' + KF('mmr', P.Mmr[k].R, 0) + ', ' + KI('mmr_games', P.Mmr[k].Games) + '}');
  end;
  Put(W, '}');
  { the season so far }
  Put(W, ', ' + KI('season_kills', P.SeasonKills) + ', ' + KI('season_deaths', P.SeasonDeaths) + ', ' + KI('season_caps', P.SeasonCaps) +
    ', ' + KI('season_wins', P.SeasonWins) + ', ' + KI('season_time_sec', P.SeasonTime));
  { this day, week and month (current = the period is the one of now) }
  T := Now;
  Cur[0] := DayKey(T);
  Cur[1] := WeekKey(T);
  Cur[2] := MonthKey(T);
  Put(W, ', "periods": {');
  for k := 0 to 2 do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, JsonStr(PERIOD_KEYS[k]) + ': {' + KB('current', (P.Period[k].Key <> 0) and (P.Period[k].Key = Cur[k])) + ', ' +
      KI('kills', P.Period[k].Kills) + ', ' + KI('deaths', P.Period[k].Deaths) + ', ' + KI('points', P.Period[k].PointsDelta) + ', ' +
      KI('caps', P.Period[k].Caps) + ', ' + KI('wins', P.Period[k].Wins) + ', ' + KI('headshots', P.Period[k].Headshots) + ', ' +
      KI('time_sec', P.Period[k].TimePlayed) + '}');
  end;
  Put(W, '}');
  { [Climb] the runs of the account }
  Put(W, ', ' + KI('climb_runs', P.ClimbAttempts) + ', ' + KI('climb_finishes', P.ClimbFinishes) + ', ' + KI('climb_resets', P.ClimbResets) +
    ', ' + KI('climb_sec', P.ClimbSeconds));
  { the players this one killed most and the ones who killed him most (account numbers) }
  Put(W, ', "top_victims": [');
  n := 0;
  for k := 0 to High(P.TopVictims) do
    if (P.TopVictims[k].TargetPlayerID > 0) and (P.TopVictims[k].KillCount > 0) then
    begin
      if n > 0 then
        Put(W, ', ');
      Inc(n);
      Put(W, '{' + KI('id', P.TopVictims[k].TargetPlayerID) + ', ' + KI('kills', P.TopVictims[k].KillCount) + '}');
    end;
  Put(W, '], "top_nemeses": [');
  n := 0;
  for k := 0 to High(P.TopNemeses) do
    if (P.TopNemeses[k].TargetPlayerID > 0) and (P.TopNemeses[k].KillCount > 0) then
    begin
      if n > 0 then
        Put(W, ', ');
      Inc(n);
      Put(W, '{' + KI('id', P.TopNemeses[k].TargetPlayerID) + ', ' + KI('kills', P.TopNemeses[k].KillCount) + '}');
    end;
  Put(W, ']');
  PlayerMatrix(E, W, P.ID);
  { the names played under, the most played first (at most NAMES_MAX) }
  SetLength(Order, Length(P.OtherNames));
  for k := 0 to High(Order) do
    Order[k] := k;
  for k := 1 to High(Order) do
  begin
    n := Order[k];
    j := k - 1;
    while (j >= 0) and (P.OtherNames[Order[j]].TimePlayed < P.OtherNames[n].TimePlayed) do
    begin
      Order[j + 1] := Order[j];
      Dec(j);
    end;
    Order[j + 1] := n;
  end;
  Put(W, ', "names": [');
  for k := 0 to Min(High(Order), NAMES_MAX - 1) do
  begin
    if k > 0 then
      Put(W, ', ');
    with P.OtherNames[Order[k]] do
      Put(W, '{' + KS('name', OtherDataToString(P.OtherNames[Order[k]])) + ', ' + KI('time_sec', TimePlayed) + ', ' + KI('joins', LoginCount) + ', ' +
        KT('first', FirstUsedDate) + ', ' + KT('last', LastUsedDate) + '}');
  end;
  Put(W, ']');
end;

procedure PlayerFull(E: TZSEngine; var W: TJson; Idx, Rank: LongInt);
var
  P: PPlayerProfile;
  k, n: LongInt;
  WS: ^TWeaponStats;
  MS: ^TModeStats;
begin
  P := E.DB.Profiles[Idx];
  Put(W, '{' + KI('id', P^.ID) + ', ' + KS('name', P^.ActiveName) + ', ' + KI('rank', Rank) + ', ' +
    KS('tier', E.TierName(Idx)) + ', ' + KI('points', P^.Points) + ', ' + KF('rating', Perf(E, P^), 1) + ', ' +
    KF('skill_ffa', Skill(E, P^, RF_FFA), 1) + ', ' + KF('skill_team', Skill(E, P^, RF_TEAM), 1) + ', ' + KF('skill_ctf', Skill(E, P^, RF_CTF), 1) + ', ' +
    KI('kills', P^.Kills) + ', ' + KI('deaths', P^.Deaths) + ', ' + KI('assists', P^.Assist) + ', ' + KI('selfkills', P^.Selfkills) + ', ' +
    KI('teamkills', P^.Teamkills) + ', ' + KI('shots', Max(P^.Shots, P^.ShotsHits)) + ', ' + KI('hits', P^.ShotsHits) + ', ' +
    KI('hits_head', P^.ShotsHitsHead) + ', ' + KI('hits_body', P^.ShotsHitsBody) + ', ' + KI('hits_legs', P^.ShotsHitsLeg) + ', ' +
    KF('damage_dealt', P^.DamageDealt, 0) + ', ' + KF('damage_received', P^.DamageReceived, 0) + ', ' +
    KI('playtime_sec', P^.TimePlayed) + ', ' + KI('alive_sec', P^.TimeAlive) + ', ' + KI('spectator_sec', P^.TimeOnSpectator) + ', ' +
    KI('wins', P^.Wins) + ', ' + KI('loses', P^.Loses) + ', ' + KI('draws', P^.Draws) + ', ' + KI('rounds_won', P^.RoundsWins) + ', ' +
    KI('rounds_lost', P^.RoundsLose) + ', ' + KI('caps', P^.FlagsScore) + ', ' + KI('returns', P^.FlagsReturn) + ', ' +
    KI('grabs', P^.FlagsGrab) + ', ' + KI('flag_hold_sec', P^.TimeHoldingFlags) + ', ' + KF('fastest_cap_sec', P^.FastestCapSeconds, 2) + ', ' +
    KI('best_streak', P^.MaxKillStreak) + ', ' + KF('longest_kill_m', P^.LongestKillDistance, 1) + ', ' +
    KF('avg_kill_dist_m', SafeDivD(P^.TotalKillDistance, P^.KillDistanceCount), 1) + ', ' +
    KF('avg_ttk_sec', SafeDivD(P^.TTKSumTicks, P^.TTKCount) / TICKS_PER_SECOND, 2) + ', ' +
    { how many kills each average was measured on, so the website can add the servers up }
    KI('kill_dist_n', P^.KillDistanceCount) + ', ' + KI('ttk_n', P^.TTKCount) + ', ' + KI('longest_life_sec', P^.LongestLifeSec) + ', ' +
    KI('first_bloods', P^.FirstBloodCount) + ', ' + KI('round_first_bloods', P^.RoundFirstBloodCount) + ', ' +
    KI('multi_kills', P^.PointmatchMode.Multi.MULTI_KILL) + ', ' +
    KI('knife_kills', P^.Weapons[WEP_KNIFE].Kills) + ', ' + KI('grenade_kills', P^.GrenadeKills) + ', ' +
    KF('traveled_km', P^.DistanceTraveledM / 1000, 2) + ', ' + KI('days_played', P^.DaysPlayed) + ', ' +
    KI('protection_days', P^.ProtectionDays) + ', ' + KI('season', P^.SeasonId) + ', ' + KI('season_points', P^.SeasonPoints) + ', ' +
    KB('registered', IsRegistered(P^)) + ', ' + KT('first_seen', P^.RegisterTime) + ', ' + KT('last_seen', P^.LastPlayedTime) + ', ');
  Put(W, KS('league', E.LeagueLabel(Idx)) + ', ' + KF('mmr_ffa', P^.Mmr[RF_FFA].R, 0) + ', ' + KF('mmr_team', P^.Mmr[RF_TEAM].R, 0) + ', ' +
    KF('mmr_ctf', P^.Mmr[RF_CTF].R, 0) + ', ' + KI('through_cover_kills', P^.WallKills) + ', ' +
    KI('through_cover_shot_kills', P^.CoverShotKills) + ', ' +
    KI('base_defense_kills', P^.BaseDefenseKills) + ', ' + KI('base_attack_kills', P^.BaseAttackKills) + ', ' +
    KI('forced_suicides', P^.ForcedSelfkills) + ', ' + KI('suicides_under_fire', P^.SelfkillsUnderFire) + ', ' +
    KI('balance_moves', P^.BalanceMoves) + ', ' + KI('balance_volunteers', P^.BalanceVolunteers) + ', ' +
    KF('best_life_distance_m', P^.BestLifeDistanceM, 0) + ', ' + KF('healed_hp', P^.HealRegen + P^.HealKits, 0) + ', ' +
    KF('regen_hp', P^.HealRegen, 0) + ', ' + KI('heal_kits', P^.HealKitCount) + ', ' +
    KI('kits', KitsPickedUp(P^)) + ', ');
  { read from the server directly ([Bridges]); the shots and hits by stance in the order
    stand, crouch, prone, air }
  Put(W, KI('collateral_kills', P^.CollateralKills) + ', ' + KI('back_kills', P^.BackKills) + ', ' +
    KI('back_deaths', P^.BackDeaths) + ', ' + KF('longest_headshot_m', P^.LongestHeadshotM, 1) + ', ' +
    KF('longest_bullet_flight_sec', P^.LongestFlightKill, 2) + ', ' + KF('longest_hit_m', P^.LongestHitM, 1) + ', ' +
    KF('avg_hit_dist_m', SafeDivD(P^.HitDistSum, P^.HitDistCount), 1) + ', ' + KI('hit_dist_n', P^.HitDistCount) + ', ' +
    KF('avg_hit_flight_sec', SafeDivD(P^.HitAirTicks, P^.HitAirCount) / TICKS_PER_SECOND, 2) + ', ' +
    KF('avg_kill_flight_sec', SafeDivD(P^.KillAirTicks, P^.KillAirCount) / TICKS_PER_SECOND, 2) + ', "stance_shots": [');
  for k := 0 to 3 do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, IntToStr(P^.StanceShots[k]));
  end;
  Put(W, '], "stance_hits": [');
  for k := 0 to 3 do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, IntToStr(P^.StanceHits[k]));
  end;
  Put(W, '], ');
  { the kits picked up, by kind }
  Put(W, '"kit_pickups": {');
  for k := 0 to KIT_KINDS - 1 do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, KI(KIT_KIND_NAMES[k], P^.KitPickups[k]));
  end;
  Put(W, '}, "achievements": [');
  for k := 0 to High(P^.Achievements) do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, JsonStr(AchievementName(P^.Achievements[k].Id)));
  end;
  Put(W, '], "badges": [');
  for k := 0 to High(P^.Badges) do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, '{' + KI('season', P^.Badges[k].SeasonId) + ', ' + KI('place', P^.Badges[k].Place) + '}');
  end;
  Put(W, '], "weapons": {');
  n := 0;
  for k := 0 to WSLOT_COUNT - 1 do
  begin
    WS := @P^.Weapons[k];
    if not WeaponStatsPresent(WS^) then
      Continue;
    if n > 0 then
      Put(W, ', ');
    Inc(n);
    Put(W, JsonStr(LowerCase(SlotShortName(k))) + ': {' + KI('kills', WS^.Kills) + ', ' + KI('deaths', WS^.Deaths) + ', ' +
      KI('shots', Max(WS^.Shots, WS^.Hits)) + ', ' + KI('hits', WS^.Hits) + ', ' + KI('headshots', WS^.Headshots) + ', ' +
      KF('damage', WS^.Damage, 0) + ', ' + KI('time_sec', WS^.TimeUsedSeconds) + ', ' +
      KI('reloads', WS^.Reloads) + ', ' + KI('reloads_finished', WS^.ReloadsDone) + ', ' +
      KI('killed_reloading', WS^.ReloadDeaths) + ', ' +
      KF('avg_reload_sec', SafeDivD(WS^.ReloadTicks, WS^.ReloadTimed) / TICKS_PER_SECOND, 2) + ', ' +
      KF('longest_hit_m', WS^.LongestHit, 1) + ', ' + KF('avg_hit_dist_m', SafeDivD(WS^.HitDistSum, WS^.HitDistCount), 1) +
      ', ' + KF('avg_hit_flight_sec', SafeDivD(WS^.HitAirTicks, WS^.HitAirCount) / TICKS_PER_SECOND, 2) + ', ' +
      KF('avg_kill_flight_sec', SafeDivD(WS^.KillAirTicks, WS^.KillAirCount) / TICKS_PER_SECOND, 2) + ', ' +
      KI('hits_body', WS^.HitsBody) + ', ' + KI('hits_legs', WS^.HitsLegs) + ', ' + KI('headshot_kills', WS^.HSKills) + ', ' +
      KF('damage_received', WS^.DamageReceived, 0) + ', ' + KF('longest_kill_m', WS^.LongestKill, 1) + ', ' +
      KB('accuracy_applicable', CountsForAccuracy(SlotWeapon(k))) + '}');
  end;
  Put(W, '}, "modes": {');
  n := 0;
  for k := 0 to High(P^.ModeStats) do
  begin
    MS := @P^.ModeStats[k];
    if not ModeStatsPresent(MS^) then
      Continue;
    if n > 0 then
      Put(W, ', ');
    Inc(n);
    Put(W, JsonStr(LowerCase(ModeName(k))) + ': {' + KI('kills', MS^.Kills) + ', ' + KI('deaths', MS^.Deaths) + ', ' + KI('wins', MS^.Wins) + ', ' +
      KI('loses', MS^.Loses) + ', ' + KI('draws', MS^.Draws) + ', ' + KI('caps', MS^.Caps) + ', ' + KI('time_sec', MS^.TimePlayed) + '}');
  end;
  Put(W, '}');
  PlayerMore(E, W, P^);
  Put(W, '}');
end;

{ players.json is built a part every timer run (StateLock is held only for that part) and handed to
  the IO thread part by part, so the file never stands whole in memory either; the IO thread puts it
  in place at once with the last part. total_players counts the accounts when it started: one
  removed while it is built is left out, one added comes with the next export. }
procedure FullStart(E: TZSEngine; Tag: LongInt);
var
  k, n: LongInt;
  Job: TStoreJob;
begin
  SetLength(FullIds, E.DB.ProfileCount);
  n := 0;
  for k := 0 to E.DB.ProfileCount - 1 do
    if E.DB.Valid(k) then
    begin
      FullIds[n] := E.DB.Profiles[k]^.ID;
      Inc(n);
    end;
  SetLength(FullIds, n);
  FullNext := 0;
  FullCount := 0;
  FullPath := ResolvePath(E.Cfg.FullExportPath);
  FullTag := Tag;
  Job := NewJob(sjWritePart, 0, FullTag);
  Job.Keep := PART_FIRST;
  Job.Path := FullPath;
  Job.Data := '{' + LineEnding + '  ' + KI('format', 2) + ',' + LineEnding + '  ' + KT('generated_at', Now) + ',' + LineEnding +
    '  ' + KI('total_players', n) + ',' + LineEnding + '  "players": [';
  E.IO.Enqueue(Job);
end;

procedure FullContinue(E: TZSEngine);
var
  W: TJson;
  T0: Int64;
  Idx: LongInt;
  Job: TStoreJob;
begin
  { a disk that does not keep up: the next part waits }
  if E.IO.PendingBytes >= SNAPSHOT_IO_HIGH_WATER then
    Exit;
  W.Buf := '';
  W.Len := 0;
  T0 := MicroNow;
  while (FullNext < Length(FullIds)) and (W.Len < FULL_PART_BYTES) and ((W.Len = 0) or (MicroNow - T0 < FULL_PART_MICROS)) do
  begin
    Idx := E.DB.IndexOfId(FullIds[FullNext]);
    Inc(FullNext);
    if not E.DB.Valid(Idx) then
      Continue;
    if FullCount > 0 then
      Put(W, ',');
    Inc(FullCount);
    Put(W, LineEnding + '    ');
    PlayerFull(E, W, Idx, E.PlayerRank(Idx));
  end;
  Job := NewJob(sjWritePart, 0, FullTag);
  if FullNext >= Length(FullIds) then
  begin
    Put(W, LineEnding + '  ]' + LineEnding + '}' + LineEnding);
    Job.Keep := PART_LAST;
  end;
  Job.Path := FullPath;
  SetLength(W.Buf, W.Len);
  Job.Data := W.Buf;
  E.IO.Enqueue(Job);
  if Job.Keep = PART_LAST then
  begin
    FullNext := -1;
    FullIds := nil;
    { the mark behind the files says the asker has heard everything }
    if FullTag = TAG_EXPORT then
      E.IO.Enqueue(NewJob(sjNotify, 0, TAG_EXPORT_DONE));
  end;
end;

function PlayerJson(E: TZSEngine; Index: LongInt; Rank: LongInt): AnsiString;
var
  W: TJson;
begin
  Result := '';
  if not E.DB.Valid(Index) then
    Exit;
  NameCodepage := E.Cfg.SourceCodepage;
  W.Buf := '';
  W.Len := 0;
  if Rank < 0 then
    Rank := E.PlayerRank(Index);
  PlayerFull(E, W, Index, Rank);
  Result := Text(W);
end;

{ ---------------- the whole record of a map and of the server (FullJson) ---------------- }

function MapJson(E: TZSEngine; Index: LongInt): AnsiString;
var
  W: TJson;
  M: PMapProfile;
  k, n, X, Y: LongInt;
begin
  Result := '';
  if (Index < 0) or (Index >= E.DB.MapCount) then
    Exit;
  M := @E.DB.Maps[Index];
  NameCodepage := E.Cfg.SourceCodepage;
  W.Buf := '';
  W.Len := 0;
  MapObject(W, M^);
  Result := Text(W);
  { MapObject ends the object: the rest goes before its brace }
  SetLength(Result, Length(Result) - 1);
  W.Buf := '';
  W.Len := 0;
  Put(W, ', ' + KI('charlie_wins', M^.CharlieWins) + ', ' + KI('delta_wins', M^.DeltaWins) + ', "round_wins": {' +
    KI('alpha', M^.AlphaRoundWins) + ', ' + KI('bravo', M^.BravoRoundWins) + ', ' + KI('charlie', M^.CharlieRoundWins) + ', ' +
    KI('delta', M^.DeltaRoundWins) + '}, "flags": {' + KI('grabs', M^.FlagsGrabs) + ', ' + KI('returns', M^.FlagsReturns) + ', ' +
    KI('drops', M^.FlagsDrop) + ', ' + KI('thrown', M^.FlagsThrown) + ', ' + KI('caps', M^.FlagsScore) + '}, ' +
    KI('joins', M^.JoinGameCount) + ', ' + KI('leaves', M^.LeaveGameCount) + ', ' + KI('kicks', M^.KickedCount) + ', ' +
    KI('joins_spectator', M^.JoinToSpectator) + ', ' + KS('fastest_cap_by', M^.FastestCapHolder) + ', ' +
    KI('comebacks', M^.ComebackMatches) + ', ' + KI('close_matches', M^.CloseMatches) + ', ' + KI('aborted', M^.MatchesAborted) + ', ' +
    KI('loads', M^.LoadCount) + ', ' + KF('avg_cap_sec', SafeDivD(M^.CapTimeSum, M^.CapTimeCount), 1) + ', ' +
    KF('avg_score', SafeDivD(M^.ScoreSum - M^.ScoreBase, M^.ScoreCount), 1) + ', ' + KF('heal_regen_hp', M^.HealRegen, 0) + ', ' +
    KT('first_played', M^.FirstPlayedTime) + ', ' + KT('last_loaded', M^.LastLoadedTime));
  { how the survival rounds ended, the kills of each team }
  Put(W, ', "rounds_end": {"elimination": [' + IntToStr(M^.RoundsElimination[1]) + ', ' + IntToStr(M^.RoundsElimination[2]) + ', ' +
    IntToStr(M^.RoundsElimination[3]) + ', ' + IntToStr(M^.RoundsElimination[4]) + '], ' + KI('last_standing', M^.RoundsLastStanding) +
    ', ' + KI('capture', M^.RoundsCapture) + ', ' + KI('no_survivor', M^.RoundsNoSurvivor) + ', ' + KI('map_change', M^.RoundsMapChange) +
    '}, "kills_by_team": [' + IntToStr(M^.KillsByTeam[1]) + ', ' + IntToStr(M^.KillsByTeam[2]) + ', ' + IntToStr(M^.KillsByTeam[3]) +
    ', ' + IntToStr(M^.KillsByTeam[4]) + ']');
  { the weapons on the map: kills, picks (all, Alpha, Bravo) }
  Put(W, ', "weapons": [');
  n := 0;
  for k := 0 to WSLOT_COUNT - 1 do
    if (M^.WeaponKills[k] > 0) or (M^.WeaponPicks[k] > 0) then
    begin
      if n > 0 then
        Put(W, ', ');
      Inc(n);
      Put(W, '{' + KS('key', SlotKey(k)) + ', ' + KS('name', SlotName(k)) + ', ' + KI('kills', M^.WeaponKills[k]) + ', ' +
        KI('picks', M^.WeaponPicks[k]) + ', ' + KI('picks_alpha', M^.WeaponPicksTeam[1, k]) + ', ' +
        KI('picks_bravo', M^.WeaponPicksTeam[2, k]) + '}');
    end;
  { the weapon matchups: [killer, victim, kills] }
  Put(W, '], "matchups": [');
  n := 0;
  for k := 0 to High(M^.Matchups) do
    if (M^.Matchups[k].Kills > 0) and (M^.Matchups[k].Killer >= 0) and (M^.Matchups[k].Killer < WSLOT_COUNT) and
       (M^.Matchups[k].Victim >= 0) and (M^.Matchups[k].Victim < WSLOT_COUNT) then
    begin
      if n > 0 then
        Put(W, ', ');
      Inc(n);
      Put(W, '[' + JsonStr(SlotKey(M^.Matchups[k].Killer)) + ', ' + JsonStr(SlotKey(M^.Matchups[k].Victim)) + ', ' +
        IntToStr(M^.Matchups[k].Kills) + ']');
    end;
  { the heat: cells of 64 x 64 pixels of the map, [x, y, kills, deaths] (x, y: the cell, its left top corner
    at x * 64, y * 64), the box of the map and the bases of the flags }
  Put(W, '], "heat": {"cell_px": 64, "cells": [');
  for k := 0 to High(M^.Heat) do
  begin
    if k > 0 then
      Put(W, ',');
    X := (M^.Heat[k].Cell mod 4096) - 2048;
    Y := (M^.Heat[k].Cell div 4096) - 2048;
    Put(W, '[' + IntToStr(X) + ',' + IntToStr(Y) + ',' + IntToStr(M^.Heat[k].Kills) + ',' + IntToStr(M^.Heat[k].Deaths) + ']');
  end;
  Put(W, ']}, "bounds": [' + FloatStr(M^.MinX, 0) + ', ' + FloatStr(M^.MinY, 0) + ', ' + FloatStr(M^.MaxX, 0) + ', ' +
    FloatStr(M^.MaxY, 0) + '], "flag_bases": {"alpha": [' + FloatStr(M^.AlphaFlagX, 0) + ', ' + FloatStr(M^.AlphaFlagY, 0) +
    '], "bravo": [' + FloatStr(M^.BravoFlagX, 0) + ', ' + FloatStr(M^.BravoFlagY, 0) + ']}}');
  Result := Result + Text(W);
end;

function SeasonClimbJSON(const Items: TClimbSeasonEntries; Limit: LongInt): AnsiString;
var W: TJson; J: LongInt;
begin
  W.Buf:=''; W.Len:=0; Put(W,'[');
  for J:=0 to Min(High(Items),Limit-1) do begin
    if J>0 then Put(W,',');
    Put(W,'{'+KI('id',Items[J].Id)+','+KS('name',Items[J].Name)+','+KF('points',Items[J].Points,3)+','+KI('results',Items[J].Results)+'}');
  end;
  Put(W,']'); Result:=Text(W);
end;

function RankedMapsText(Marked: Boolean): AnsiString;
begin
  if Marked then
    Result := 'marked'
  else
    Result := 'all';
end;

function ServerJson(E: TZSEngine; const Totals: array of TWeaponTotals): AnsiString;
const
  DAILY_MAX = 180;
var
  W: TJson;
  S: ^TServerRecords;
  k, j, n, First: LongInt;
  SE: ^TSeasonEntry;
begin
  NameCodepage := E.Cfg.SourceCodepage;
  S := @E.DB.Server;
  W.Buf := '';
  W.Len := 0;
  Put(W, '{' + KI('peak_online', S^.PeakOnlineCount) + ', ' + KT('peak_online_date', S^.PeakOnlineDate) + ', ' +
    KI('peak_online_sec', S^.PeakOnlineDurationSec) + ', ' + KI('total_matches', S^.TotalMatches) + ', ' +
    KI('score_fixes', S^.ScoreFixes) + ', ' + KI('voided_captures', S^.VoidedCaptures) + ', "season": {' + KI('id', S^.SeasonId) + ', ' +
    KT('start', S^.SeasonStart) + ', ' + KT('end', S^.SeasonEnd) + '}');
  { [MapVote] ListCommands: the game answers !list <number> with the lists of the website (the
    page of a list tells it) }
  Put(W, ', ' + KB('map_lists', E.Cfg.MySQLEnabled and E.Cfg.MapVoteEnabled and
    (E.Cfg.MapVoteCommands and MVC_LISTS <> 0) and (E.WebListsState = 1)));
  { [MapVote] ShuffleMapList: when the maps list went in the random order the server goes by (mapslist_random.txt), unix
    time; 0 = it goes by the order of mapslist.txt }
  if E.MapListRandom then
    Put(W, ', ' + KI('maplist_random_at', E.MV.ShuffleAt))
  else
    Put(W, ', "maplist_random_at": 0');
  if E.Cfg.ClimbEnabled then Put(W,', "climb_season": '+SeasonClimbJSON(E.ClimbSeasonBoard,E.Cfg.SeasonArchiveTop));
  { [Climb] the rules of the points as this server has them, for the website's card that explains them }
  if E.Cfg.ClimbEnabled then
  begin
    Put(W, ', "climb_points": {"tier_base": [');
    for k := 1 to 6 do
    begin
      if k > 1 then
        Put(W, ',');
      Put(W, IntToStr(E.Cfg.ClimbTierBase[k]));
    end;
    Put(W, '], ' + KF('time_exp', E.Cfg.ClimbTimeExp, 2) + ', "rank_bonus": [');
    for k := 1 to 4 do
    begin
      if k > 1 then
        Put(W, ',');
      Put(W, IntToStr(E.Cfg.ClimbRankBonus[k]));
    end;
    Put(W, '], ' + KI('bonus_min', E.Cfg.ClimbBonusMin) + ', ' + KI('save_pct', E.Cfg.ClimbSavePct) + ', ' +
      KS('ranked_maps', RankedMapsText(E.Cfg.ClimbRankedMarked)) + ', ' + KI('ranked_count', E.ClimbRankedCount) +
      ', ' + KB('auto_tier', E.Cfg.ClimbAutoTier) + ', ' +
      { when a run is an attempt (the hint of "Attempts completed" on the website) }
      KI('attempt_seconds', E.Cfg.ClimbAttemptMinSeconds) + ', ' + KI('attempt_px', E.Cfg.ClimbAttemptMinDistance) + ', ' +
      KI('attempts_minute', E.Cfg.ClimbAttemptsPerMinute) + '}');
  end;
  { the players on the server by the hour of the day, and by the day of the week (0 = Sunday) and the
    hour: player-seconds }
  Put(W, ', "hourly": [');
  for k := 0 to 23 do
  begin
    if k > 0 then
      Put(W, ',');
    Put(W, IntToStr(S^.HourlyActivity[k]));
  end;
  Put(W, '], "weekday_hour": [');
  for k := 0 to 6 do
  begin
    if k > 0 then
      Put(W, ',');
    Put(W, '[');
    for j := 0 to 23 do
    begin
      if j > 0 then
        Put(W, ',');
      Put(W, IntToStr(S^.WeekdayHour[k, j]));
    end;
    Put(W, ']');
  end;
  { the weapons of the server (as stats.json), the weapon matchups [killer, victim, kills] }
  Put(W, '], "weapons": ');
  WriteWeaponsArray(E, W, Totals);
  Put(W, ', "matchups": [');
  n := 0;
  for k := 0 to WSLOT_COUNT - 1 do
    for j := 0 to WSLOT_COUNT - 1 do
      if S^.Matchups[k, j] > 0 then
      begin
        if n > 0 then
          Put(W, ',');
        Inc(n);
        Put(W, '[' + JsonStr(SlotKey(k)) + ',' + JsonStr(SlotKey(j)) + ',' + IntToStr(S^.Matchups[k, j]) + ']');
      end;
  { the days, the newest last (at most DAILY_MAX) }
  Put(W, '], "daily": [');
  First := Max(0, Length(S^.Daily) - DAILY_MAX);
  for k := First to High(S^.Daily) do
  begin
    if k > First then
      Put(W, ', ');
    with S^.Daily[k] do
      Put(W, '{' + KT('day', Day) + ', ' + KI('uniques', Uniques) + ', ' + KI('new_players', NewPlayers) + ', ' +
        KI('sessions', Sessions) + ', ' + KI('play_sec', PlaySeconds) + ', ' + KI('peak_online', PeakOnline) + ', ' +
        KI('kills', Kills) + '}');
  end;
  { the seasons that ended, the newest first, with their best players }
  Put(W, '], "seasons": [');
  n := 0;
  for k := High(E.DB.Seasons) downto 0 do
  begin
    if n > 0 then
      Put(W, ', ');
    Inc(n);
    Put(W, '{' + KI('id', E.DB.Seasons[k].Id) + ', ' + KT('start', E.DB.Seasons[k].StartDate) + ', ' +
      KT('end', E.DB.Seasons[k].EndDate) + ', "top": [');
    for j := 0 to High(E.DB.Seasons[k].Entries) do
    begin
      if j > 0 then
        Put(W, ', ');
      SE := @E.DB.Seasons[k].Entries[j];
      Put(W, '{' + KI('place', SE^.Place) + ', ' + KI('id', SE^.ProfileId) + ', ' + KS('name', SE^.Name) + ', ' +
        KI('season_points', SE^.SeasonPoints) + ', ' + KI('points', SE^.Points) + ', ' + KI('kills', SE^.Kills) + ', ' +
        KI('deaths', SE^.Deaths) + ', ' + KI('caps', SE^.Caps) + ', ' + KI('wins', SE^.Wins) + ', ' + KI('time_sec', SE^.TimePlayed) + '}');
    end;
    Put(W, '], "climb": '+SeasonClimbJSON(E.DB.Seasons[k].Climb,Length(E.DB.Seasons[k].Climb))+'}');
  end;
  { how well the team balance foretold the winner of two-team matches: the matches, the mean squared
    error (Brier), and by the chance it gave Alpha in tenths: the matches and Alpha's wins }
  Put(W, '], "balance_prediction": {' + KI('matches', S^.BalPredCount) + ', ' +
    KF('brier', SafeDivD(S^.BalBrierSum, S^.BalPredCount), 3) + ', "bins": [');
  for k := 0 to 9 do
  begin
    if k > 0 then
      Put(W, ',');
    Put(W, '[' + IntToStr(S^.BalBinCount[k]) + ',' + IntToStr(S^.BalBinWins[k]) + ']');
  end;
  { [Climb] the map of the day and of the week ('' = none), and the server's date they are of (the week: its Monday) }
  Put(W, ']}, ' + KS('day_map', E.ClimbDayMap) + ', ' + KS('day_map_date', FormatDateTime('yyyy"-"mm"-"dd', Now)) +
    ', ' + KS('week_map', E.ClimbDayMap(True)) + ', ' +
    KS('week_map_date', FormatDateTime('yyyy"-"mm"-"dd', Now - (DayOfWeek(Now) + 5) mod 7)) +
    { what became of the teleports and launch pads (zs_engine_tele.inc) }
    ', "tele": ' + E.TeleJson + '}');
  Result := Text(W);
end;

{ ---------------- webhooks ---------------- }

procedure WebhookExport(E: TZSEngine);
var
  W: TJson;
  r, Idx, n: LongInt;
  Sum: AnsiString;
begin
  W.Buf := '';
  W.Len := 0;
  Put(W, '{' + KS('event', 'export') + ', ' + KT('generated_at', Now) + ', ' + KI('players', E.DB.LiveProfiles) + ', ' +
    KI('online', E.HumansOnline) + ', "top": [');
  Sum := Format('**Ranking** - %d players, %d online now', [E.DB.LiveProfiles, E.HumansOnline]);
  n := 0;
  for r := 1 to Min(10, E.DB.Ranks[RANK_POINTS].Count) do
  begin
    Idx := E.DB.Ranks[RANK_POINTS].At(r);
    if not E.DB.Valid(Idx) then
      Continue;
    if n > 0 then
      Put(W, ', ');
    Inc(n);
    Put(W, '{' + KI('rank', r) + ', ' + KS('name', E.DB.Profiles[Idx]^.ActiveName) + ', ' + KI('points', E.DB.Profiles[Idx]^.Points) + '}');
    Sum := Sum + #10 + Format('%d. %s - %d pts', [r, DiscordName(E.DB.Profiles[Idx]^.ActiveName), E.DB.Profiles[Idx]^.Points]);
  end;
  Put(W, ']}');
  PostWebhook(E, Text(W), Sum);
end;

procedure WebhookMatch(E: TZSEngine);
var
  W: TJson;
  S, k, n, Best, T, Top: LongInt;
  Slots: array[0..MAX_PLAYERS - 1] of LongInt;
  Used: array[0..MAX_PLAYERS - 1] of Boolean;
  Winner, Sum, Score: AnsiString;
begin
  if not WebhookWanted(E, 'match') then
    Exit;
  NameCodepage := E.Cfg.SourceCodepage;
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human and (E.Live[S].Team <> TEAM_SPEC) then
    begin
      Slots[n] := S;
      Inc(n);
    end;
  Winner := '';
  if IsTeamStyle(E.Match.GameStyle) then
  begin
    Best := 1;
    for T := 2 to 4 do
      if E.Match.TeamScore[T] > E.Match.TeamScore[Best] then
        Best := T;
    Winner := TEAM_NAMES[Best];
    for T := 1 to 4 do
      if (T <> Best) and (E.Match.TeamScore[T] = E.Match.TeamScore[Best]) then
        Winner := 'draw';
  end;

  W.Buf := '';
  W.Len := 0;
  Put(W, '{' + KS('event', 'match') + ', ' + KT('ended_at', Now) + ', ' + KS('map', E.Match.MapName) + ', ' +
    KS('mode', ModeName(E.Match.GameStyle)) + ', ' + KI('duration_sec', Max(0, E.GameTick - E.Match.StartTick) div TICKS_PER_SECOND) + ', ');
  Sum := Format('**Match ended** - %s (%s, %d min)', [DiscordName(E.Match.MapName), ModeName(E.Match.GameStyle),
    Max(0, E.GameTick - E.Match.StartTick) div TICKS_PER_SECOND div 60]);
  if IsTeamStyle(E.Match.GameStyle) then
  begin
    Put(W, Format('"score": [%d, %d, %d, %d], ', [E.Match.TeamScore[1], E.Match.TeamScore[2], E.Match.TeamScore[3], E.Match.TeamScore[4]]) +
      KS('winner', Winner) + ', ');
    Score := '';
    for T := 1 to 4 do
      if (T <= 2) or (E.Match.TeamScore[T] > 0) then
      begin
        if Score <> '' then
          Score := Score + ', ';
        Score := Score + Format('%s %d', [TEAM_NAMES[T], E.Match.TeamScore[T]]);
      end;
    if Winner = 'draw' then
      Sum := Sum + #10 + 'Score: ' + Score + ' - draw'
    else
      Sum := Sum + #10 + 'Score: ' + Score + ' - ' + Winner + ' wins';
  end;
  Put(W, '"players": [');
  FillChar(Used, SizeOf(Used), 0);
  for k := 0 to Min(9, n - 1) do
  begin
    Top := -1;
    for S := 0 to n - 1 do
      if not Used[S] and ((Top < 0) or (E.Live[Slots[S]].MatchKills > E.Live[Slots[Top]].MatchKills)) then
        Top := S;
    Used[Top] := True;
    if k > 0 then
      Put(W, ', ');
    Put(W, '{' + KS('name', E.Live[Slots[Top]].Name) + ', ' + KS('team', TEAM_NAMES[EnsureRange(E.Live[Slots[Top]].Team, 0, 5)]) + ', ' +
      KI('kills', E.Live[Slots[Top]].MatchKills) + ', ' + KI('deaths', E.Live[Slots[Top]].MatchDeaths) + ', ' +
      KI('score', E.Live[Slots[Top]].MatchScore) + '}');
    Sum := Sum + #10 + Format('%d. %s - %d kills, %d deaths, score %d', [k + 1, DiscordName(E.Live[Slots[Top]].Name),
      E.Live[Slots[Top]].MatchKills, E.Live[Slots[Top]].MatchDeaths, E.Live[Slots[Top]].MatchScore]);
  end;
  Put(W, ']}');
  PostWebhook(E, Text(W), Sum);
end;

function WebhookPlayers(E: TZSEngine): Boolean;
var
  S, Count: LongInt;
  Names, List, Sum, Json: AnsiString;
begin
  Result := WebhookWanted(E, 'players');
  if not Result then
    Exit;
  NameCodepage := E.Cfg.SourceCodepage;
  Count := E.HumansPlaying;
  Names := '';
  List := '';
  if E.Cfg.WebhookPlayersNames then
    for S := 1 to MAX_PLAYERS do
      if E.Live[S].Active and E.Live[S].Human and not E.Live[S].PendingKick and (E.Live[S].Team <> TEAM_SPEC) then
      begin
        if List <> '' then
        begin
          Names := Names + ', ';
          List := List + ', ';
        end;
        Names := Names + JsonStr(CpToUtf8(E.Live[S].Name, NameCodepage));
        List := List + DiscordName(E.Live[S].Name);
      end;
  Json := '{' + KS('event', 'players') + ', ' + KS('server', ServerLabel(E)) + ', ' + KS('map', E.Match.MapName) +
    ', ' + KI('count', Count);
  Sum := Format('%s: %d player', [ServerLabel(E), Count]);
  if Count <> 1 then
    Sum := Sum + 's';
  Sum := Sum + ' on ' + DiscordName(E.Match.MapName);
  if List <> '' then
  begin
    Json := Json + ', "names": [' + Names + ']';
    Sum := Sum + ' (' + List + ')';
  end;
  Sum := Sum + '.';
  if E.Cfg.WebhookServerAddress <> '' then
  begin
    Json := Json + ', ' + KS('address', E.Cfg.WebhookServerAddress);
    Sum := Sum + ' Join: ' + E.Cfg.WebhookServerAddress;
  end;
  PostWebhook(E, Json + '}', Sum);
end;

procedure WebhookSeason(E: TZSEngine; ArchiveIndex: LongInt);
var
  W: TJson;
  k: LongInt;
  SA: ^TSeasonArchive;
  Sum: AnsiString;
  Climb: Boolean;
begin
  if not WebhookWanted(E, 'season') or (ArchiveIndex < 0) or (ArchiveIndex > High(E.DB.Seasons)) then
    Exit;
  NameCodepage := E.Cfg.SourceCodepage;
  SA := @E.DB.Seasons[ArchiveIndex];
  W.Buf := '';
  W.Len := 0;
  Put(W, '{' + KS('event', 'season') + ', ' + KI('id', SA^.Id) + ', ' + KT('start', SA^.StartDate) + ', ' + KT('end', SA^.EndDate) +
    ', "top": [');
  Sum := Format('**Season #%d finished** (%s - %s)', [SA^.Id, DayText(SA^.StartDate), DayText(SA^.EndDate)]);
  Climb := E.Cfg.ClimbEnabled and (Length(SA^.Climb) > 0);
  for k := 0 to Min(9, High(SA^.Entries)) do
  begin
    if k > 0 then
      Put(W, ', ');
    Put(W, '{' + KI('place', SA^.Entries[k].Place) + ', ' + KS('name', SA^.Entries[k].Name) + ', ' +
      KI('season_points', SA^.Entries[k].SeasonPoints) + ', ' + KI('points', SA^.Entries[k].Points) + ', ' +
      KI('kills', SA^.Entries[k].Kills) + ', ' + KI('deaths', SA^.Entries[k].Deaths) + '}');
    if not Climb then
      Sum := Sum + #10 + Format('%d. %s - %d season points, %d kills', [SA^.Entries[k].Place,
        DiscordName(SA^.Entries[k].Name), SA^.Entries[k].SeasonPoints, SA^.Entries[k].Kills]);
  end;
  Put(W, ']');
  { a climb server - the climb board of the season too, and its podium in the summary, as the
    game shows it (!seasons, !topseason) }
  if Length(SA^.Climb) > 0 then
  begin
    Put(W, ', "climb": [');
    for k := 0 to Min(9, High(SA^.Climb)) do
    begin
      if k > 0 then
        Put(W, ', ');
      Put(W, '{' + KI('place', k + 1) + ', ' + KS('name', SA^.Climb[k].Name) + ', ' +
        KF('climb_points', SA^.Climb[k].Points, 1) + ', ' + KI('results', SA^.Climb[k].Results) + '}');
      if Climb then
        Sum := Sum + #10 + Format('%d. %s - %.1f climb points', [k + 1, DiscordName(SA^.Climb[k].Name),
          SA^.Climb[k].Points]);
    end;
    Put(W, ']');
  end;
  Sum := Sum + #10 + Format('Full list in game: !topseason %d', [SA^.Id]);
  Put(W, '}');
  PostWebhook(E, Text(W), Sum);
end;

procedure ExportTick(E: TZSEngine; NowMs: Int64);
var
  Tag: LongInt;
begin
  NameCodepage := E.Cfg.SourceCodepage;
  if StateOwner <> E then
  begin
    { a new engine: start the timers now and do not report the loaded peak as new }
    StateOwner := E;
    LastExportMs := NowMs;
    PeakPosted := E.DB.Server.PeakOnlineCount;
    PeakSeen := PeakPosted;
    PeakChangedMs := NowMs;
    { a players.json the engine before was building stays unfinished (its .part file) }
    FullNext := -1;
    FullIds := nil;
  end;
  if not E.IsReady then
    Exit;

  { a disk that does not keep up would collect a full copy of the files every interval: the
    timed export waits until the writes before it are done (one asked for is written anyway) }
  if E.ExportRequested or ((NowMs - LastExportMs >= Int64(Max(1, E.Cfg.ExportIntervalMinutes)) * 60000) and
     ((E.IO = nil) or (E.IO.PendingBytes < SNAPSHOT_IO_HIGH_WATER))) then
  begin
    { an export an admin asked for reports every file it wrote }
    if E.ExportRequested then
      Tag := TAG_EXPORT
    else
      Tag := 0;
    E.ExportRequested := False;
    LastExportMs := NowMs;
    if E.Cfg.JSONExportEnabled then
      WriteText(E, E.Cfg.JSONExportPath, StatsJson(E), Tag);
    if E.Cfg.ClimbEnabled and E.Cfg.ClimbJsonExport then
      WriteText(E, E.Cfg.ClimbJsonPath, ClimbJson(E), Tag);
    { players.json: a new one, unless one is still being built - that one carries the asker's mark;
      the mark behind the files says the asker has heard everything }
    if E.Cfg.FullExportEnabled and (E.IO <> nil) and (Trim(E.Cfg.FullExportPath) <> '') then
    begin
      if FullNext < 0 then
        FullStart(E, Tag)
      else if Tag <> 0 then
        FullTag := Tag;
    end
    else if (Tag = TAG_EXPORT) and (E.IO <> nil) then
      E.IO.Enqueue(NewJob(sjNotify, 0, TAG_EXPORT_DONE));
    if WebhookWanted(E, 'export') then
      WebhookExport(E);
  end;
  if (FullNext >= 0) and (E.IO <> nil) then
    FullContinue(E);

  if E.DB.Server.PeakOnlineCount <> PeakSeen then
  begin
    PeakSeen := E.DB.Server.PeakOnlineCount;
    PeakChangedMs := NowMs;
  end;
  if (PeakSeen > PeakPosted) and (NowMs - PeakChangedMs >= RECORD_SETTLE_MS) then
  begin
    PeakPosted := PeakSeen;
    if WebhookWanted(E, 'record') then
      PostWebhook(E, '{' + KS('event', 'record') + ', ' + KS('type', 'peak_online') + ', ' + KI('players', PeakSeen) + ', ' +
        KT('date', E.DB.Server.PeakOnlineDate) + '}',
        Format('**New server record:** %d players online at once (%s)', [PeakSeen, DayText(E.DB.Server.PeakOnlineDate)]));
  end;
end;

end.
