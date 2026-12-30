{ zs_engine_api.inc - the developer API, called on the game thread (part of zs_engine) }

function ProfileStatValue(Engine: TZSEngine; const P: TPlayerProfile; Index, StatId: LongInt): Double;
var
  s, HS: LongInt;
begin
  case StatId of
    0: Result := P.Points;
    1: Result := P.Kills;
    2: Result := P.Deaths;
    3: if P.Deaths > 0 then Result := P.Kills / P.Deaths else Result := P.Kills;
    4: Result := PerformanceRating(P, Engine.Match.GameStyle, Engine.Match.Survival, Engine.Match.FriendlyFire, Engine.Cfg.RatingMode);
    5: Result := Engine.PlayerRank(Index);
    6: Result := P.TimePlayed;
    7:
      begin
        HS := 0;
        for s := 0 to WSLOT_COUNT - 1 do
          Inc(HS, P.Weapons[s].HSKills);
        Result := HS;
      end;
    8: if P.Shots > 0 then Result := Min(100.0, P.ShotsHits * 100.0 / P.Shots) else Result := 0;
    9: Result := P.FlagsScore;
    10: Result := P.Assist;
    11: Result := P.ClutchesWon;
    12: Result := P.MaxKillStreak;
    13: Result := P.DamageDealt;
    14: Result := P.DamageReceived;
    15: Result := P.ProneKills;
    16: Result := P.JetFlyTimeSeconds;
    17: Result := P.CampKills;
    18: Result := P.BinkRecoveryKills;
    19: Result := P.SpreeKills;
    20: Result := P.RampageKills;
    21: Result := P.DominatingSpreeKills;
    22: Result := P.UnstoppableKills;
    23: Result := P.GodlikeKills;
    24: Result := P.ShutDownKills;
    25: Result := P.FinisherKills;
    26: Result := P.FastestCapSeconds;
    27: Result := P.CarrierEscortKills;
    28: Result := P.FlagJuggles;
    29: Result := P.ContestedHolds;
    30: Result := P.LongestKillDistance;
    31: Result := P.Wins;
    32: Result := P.Loses;
    33: Result := P.ProtectionDays;
    34: Result := P.SeasonPoints;
    35: Result := GlickoConservative(P.Glicko[Engine.CurrentFamily], Engine.Cfg.GlickoConservative);
    36: Result := OpenSkillOrdinal(P.OpenSkill[Engine.CurrentFamily]);
    37: Result := P.ID;
    38: Result := Ord(IsRegistered(P));
    39: Result := P.Mmr[Engine.CurrentFamily].R;
    else Result := 0;
  end;
end;

{ The game thread asks these while the engine thread may hold the state lock (an event batch or a
  piece of a snapshot). Waiting there would stop the whole server, so a reader tries the lock
  once. Global statistics can reuse a previous value. Slot data requires a current binding. }
const
  API_CACHE_SIZE = 128;
  API_PROFILE_STAT = 2;
  API_TOP_PLAYER = 5;
  API_PROFILE_COUNT = 6;
  API_SERVER_PEAK = 7;

type
  TApiCacheEntry = record
    Key: Int64;
    Value: Double;
    Text: AnsiString;
  end;

var
  ApiCache: array[0..API_CACHE_SIZE - 1] of TApiCacheEntry;   { read and written by the game thread only }

function ApiKey(Kind, A, B: LongInt): Int64;
begin
  Result := (Int64(Kind) shl 56) xor (Int64(LongWord(A)) shl 24) xor Int64(LongWord(B));
end;

function ApiCacheSlot(Key: Int64): LongInt;
begin
  Result := LongInt((Key xor (Key shr 32)) and (API_CACHE_SIZE - 1));
end;

procedure ApiCachePut(Key: Int64; Value: Double; const Text: AnsiString);
var
  i: LongInt;
begin
  i := ApiCacheSlot(Key);
  ApiCache[i].Key := Key;
  ApiCache[i].Value := Value;
  ApiCache[i].Text := Text;
end;

procedure ApiCacheGet(Key: Int64; out Value: Double; out Text: AnsiString);
var
  i: LongInt;
begin
  i := ApiCacheSlot(Key);
  if ApiCache[i].Key = Key then
  begin
    Value := ApiCache[i].Value;
    Text := ApiCache[i].Text;
  end
  else
  begin
    Value := 0;
    Text := '';
  end;
end;

{ no retries and no yielding: on a server with one CPU every yield could hand the engine thread
  a whole time slice }
function TZSEngine.ApiTryLock: Boolean;
begin
  Result := TryEnterCriticalSection(StateLock) <> 0;
end;

function TZSEngine.ApiTrySlotLock(Slot: LongInt): Boolean;
begin
  Result := False;
  if not FReady or (Slot < 1) or (Slot > MAX_PLAYERS) or not ApiTryLock then Exit;
  { Join and leave are queued by the game before the worker can update Live and Identity. }
  Result := SlotValid(Slot) and (FEngineSession[Slot] = InterlockedCompareExchange(FInputSession[Slot], 0, 0));
  if not Result then LeaveCriticalSection(StateLock);
end;

function TZSEngine.ApiPlayerStat(Slot, StatId: LongInt): Double;
var
  Idx: LongInt;
begin
  Result := 0;
  if not ApiTrySlotLock(Slot) then
    Exit;
  try
    { a session that has not logged in to its registered account gets nothing of the account }
    Idx := Identity.StatsIndex(Slot);
    if DB.Valid(Idx) then
      Result := ProfileStatValue(Self, DB.Profiles[Idx]^, Idx, StatId);
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiProfileStat(ProfileId, StatId: LongInt): Double;
var
  Idx: LongInt;
  Key: Int64;
  Txt: AnsiString;
begin
  Result := 0;
  if not FReady then
    Exit;
  Key := ApiKey(API_PROFILE_STAT, ProfileId, StatId);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, Result, Txt);
    Exit;
  end;
  try
    Idx := DB.IndexOfId(ProfileId);
    if DB.Valid(Idx) then
      Result := ProfileStatValue(Self, DB.Profiles[Idx]^, Idx, StatId);
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, Result, '');
end;

function TZSEngine.ApiPlayerRank(Slot: LongInt): LongInt;
begin
  Result := 0;
  if not ApiTrySlotLock(Slot) then
    Exit;
  try
    Result := PlayerRank(Identity.StatsIndex(Slot));
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiPlayerName(Slot: LongInt): AnsiString;
begin
  Result := '';
  if not ApiTrySlotLock(Slot) then Exit;
  try
    Result := Live[Slot].Name;
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiTopPlayer(Rank: LongInt): AnsiString;
var
  Idx: LongInt;
  Key: Int64;
  V: Double;
begin
  Result := '';
  if not FReady then
    Exit;
  Key := ApiKey(API_TOP_PLAYER, Rank, 0);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, V, Result);
    Exit;
  end;
  try
    Idx := DB.Ranks[RANK_POINTS].At(Rank);
    if DB.Valid(Idx) then
      Result := DB.Profiles[Idx]^.ActiveName;
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, 0, Result);
end;

{ the same for another library on a thread of its own (AntiFake): it waits for the statistics
  instead of taking an older answer, and adds the SteamID after a tab; WithHwid (API 17,
  ZS_API_Top_Player_Copy2) the computer (HWID) of the account after another tab. Account: Rank is
  the number of an account instead of its position (API 31, ZS_API_Account_Copy) }
function TZSEngine.ApiTopPlayerWait(Rank: LongInt; WithHwid, Account: Boolean): AnsiString;
var
  Idx: LongInt;
begin
  Result := '';
  if not FReady then
    Exit;
  EnterCriticalSection(StateLock);
  try
    if Account then
      Idx := DB.IndexOfId(Rank)
    else if (Rank < 1) or (Rank > DB.Ranks[RANK_POINTS].Count) then
      Exit
    else
      Idx := DB.Ranks[RANK_POINTS].At(Rank);
    if DB.Valid(Idx) then
    begin
      Result := DB.Profiles[Idx]^.ActiveName + #9 + DB.Profiles[Idx]^.ActiveSteam;
      if WithHwid then
        Result := Result + #9 + DB.Profiles[Idx]^.ActiveHWID;
    end;
  finally
    LeaveCriticalSection(StateLock);
  end;
end;

function TZSEngine.ApiProfileCount: LongInt;
var
  Key: Int64;
  V: Double;
  Txt: AnsiString;
begin
  Result := 0;
  if not FReady then
    Exit;
  Key := ApiKey(API_PROFILE_COUNT, 0, 0);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, V, Txt);
    Exit(Round(V));
  end;
  try
    Result := DB.LiveProfiles;
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, Result, '');
end;

function TZSEngine.ApiServerPeak: LongInt;
var
  Key: Int64;
  V: Double;
  Txt: AnsiString;
begin
  Result := 0;
  if not FReady then
    Exit;
  Key := ApiKey(API_SERVER_PEAK, 0, 0);
  if not ApiTryLock then
  begin
    ApiCacheGet(Key, V, Txt);
    Exit(Round(V));
  end;
  try
    Result := DB.Server.PeakOnlineCount;
  finally
    LeaveCriticalSection(StateLock);
  end;
  ApiCachePut(Key, Result, '');
end;

function TZSEngine.ApiPlayerHud(Slot: LongInt): Boolean;
var
  Idx: LongInt;
begin
  Result := False;
  if not ApiTrySlotLock(Slot) then
    Exit;
  try
    { with [HUD] Enabled = 0 nobody sees the HUD, whatever the account says }
    Idx := Identity.ProfileIndex(Slot);
    Result := Cfg.HudEnabled and DB.Valid(Idx) and DB.Profiles[Idx]^.DisplayHUD;
  finally
    LeaveCriticalSection(StateLock);
  end;
end;
