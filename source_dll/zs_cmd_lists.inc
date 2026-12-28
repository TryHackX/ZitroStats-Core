{ zs_commands: player rankings, custom metric leaderboards and search }

type
  { mfDate: a date (the day; 0 = never), newest first }
  TMetricFmt = (mfInt, mfDec1, mfDec2, mfPct, mfTime, mfMeters, mfSec, mfTier, mfDmg, mfDate);

  TMetricDef = record
    Aliases: AnsiString;    { ' name alias ... ' }
    Header: AnsiString;
    Fmt: TMetricFmt;
    Asc: Boolean;           { a lower value is better (times); 0 means no value and sorts last }
  end;

const
  MET_WEAPON_KILLS = 1000;  { + weapon slot }
  MET_WEAPON_TIME = 1100;
  MET_WEAPON_ACC = 1200;
  MET_WEAPON_HS = 1300;
  MET_WEAPON_DMG = 1400;

  { The position in this table is the metric id used by PlayerMetricValue. }
  PLAYER_METRICS: array[0..186] of TMetricDef = (
    (Aliases: ' points pts point '; Header: 'Points'; Fmt: mfInt; Asc: False),                      { 0 }
    (Aliases: ' rating rate '; Header: 'Rating'; Fmt: mfDec1; Asc: False),
    (Aliases: ' tier division '; Header: 'Tier'; Fmt: mfTier; Asc: False),
    (Aliases: ' skill '; Header: 'Skill'; Fmt: mfDec1; Asc: False),
    (Aliases: ' kills kill k frags fragi '; Header: 'Kills'; Fmt: mfInt; Asc: False),
    (Aliases: ' deaths death d '; Header: 'Deaths'; Fmt: mfInt; Asc: False),                        { 5 }
    (Aliases: ' kdr kd ratio '; Header: 'K/D'; Fmt: mfDec2; Asc: False),
    (Aliases: ' selfkills self selfs suicide suicides '; Header: 'Selfs'; Fmt: mfInt; Asc: False),
    (Aliases: ' assists assist ast '; Header: 'Assists'; Fmt: mfInt; Asc: False),
    (Aliases: ' shots shot '; Header: 'Shots'; Fmt: mfInt; Asc: False),
    (Aliases: ' hits hit '; Header: 'Hits'; Fmt: mfInt; Asc: False),                                { 10 }
    (Aliases: ' acc accuracy '; Header: 'Acc%'; Fmt: mfPct; Asc: False),
    (Aliases: ' dmg damage dmgdealt damagedealt dealtdmg '; Header: 'Damage'; Fmt: mfDmg; Asc: False),
    (Aliases: ' dmgtaken damagereceived dmgrec dmgin '; Header: 'DmgTaken'; Fmt: mfDmg; Asc: False),
    (Aliases: ' dmgratio damageratio dr '; Header: 'DmgRatio'; Fmt: mfDec2; Asc: False),
    (Aliases: ' dmgkills damagekills '; Header: 'DmgKills'; Fmt: mfDec1; Asc: False),               { 15 }
    (Aliases: ' dmgdeaths damagedeaths '; Header: 'DmgDeaths'; Fmt: mfDec1; Asc: False),
    (Aliases: ' tkdmg friendlydmg '; Header: 'TK_DmgOut'; Fmt: mfDmg; Asc: False),
    (Aliases: ' tkdmgrec friendlydmgrec '; Header: 'TK_DmgIn'; Fmt: mfDmg; Asc: False),
    (Aliases: ' longkill longestkill maxdist '; Header: 'LngKill'; Fmt: mfMeters; Asc: False),
    (Aliases: ' barretkill barrettkill barretdist longestbarret '; Header: 'BarrettLng'; Fmt: mfMeters; Asc: False), { 20 }
    (Aliases: ' avgdist avgdistance meandist '; Header: 'AvgDist'; Fmt: mfMeters; Asc: False),
    (Aliases: ' long100 kills100 '; Header: '100m+'; Fmt: mfInt; Asc: False),
    (Aliases: ' barrettlong '; Header: 'BarrettLong'; Fmt: mfInt; Asc: False),
    (Aliases: ' hs headshots headshot head '; Header: 'HS'; Fmt: mfInt; Asc: False),
    (Aliases: ' hsacc hs% '; Header: 'HS%'; Fmt: mfPct; Asc: False),                                { 25 }
    (Aliases: ' chest body '; Header: 'Body'; Fmt: mfInt; Asc: False),
    (Aliases: ' bodyacc body% '; Header: 'Body%'; Fmt: mfPct; Asc: False),
    (Aliases: ' legs leg '; Header: 'Legs'; Fmt: mfInt; Asc: False),
    (Aliases: ' legacc leg% '; Header: 'Leg%'; Fmt: mfPct; Asc: False),
    (Aliases: ' maxstreak streak killstreak '; Header: 'Streak'; Fmt: mfInt; Asc: False),           { 30 }
    (Aliases: ' double doublekills dk '; Header: 'Double'; Fmt: mfInt; Asc: False),
    (Aliases: ' triple triplekills '; Header: 'Triple'; Fmt: mfInt; Asc: False),
    (Aliases: ' multi multikills mk '; Header: 'Multi'; Fmt: mfInt; Asc: False),
    (Aliases: ' multix2 multi2 '; Header: 'MultiX2'; Fmt: mfInt; Asc: False),
    (Aliases: ' serial serialkill '; Header: 'Serial'; Fmt: mfInt; Asc: False),                     { 35 }
    (Aliases: ' insane insanekills '; Header: 'Insane'; Fmt: mfInt; Asc: False),
    (Aliases: ' multi57 bigmulti '; Header: 'Multi5-7'; Fmt: mfInt; Asc: False),
    (Aliases: ' gimme gimmemore '; Header: 'Gimme'; Fmt: mfInt; Asc: False),
    (Aliases: ' masta mastakilla '; Header: 'Masta'; Fmt: mfInt; Asc: False),
    (Aliases: ' stopit stop '; Header: 'StopIt'; Fmt: mfInt; Asc: False),                           { 40 }
    (Aliases: ' mercy '; Header: 'Mercy'; Fmt: mfInt; Asc: False),
    (Aliases: ' cheater '; Header: 'Cheater'; Fmt: mfInt; Asc: False),
    (Aliases: ' firstblood fb '; Header: 'FBlood'; Fmt: mfInt; Asc: False),
    (Aliases: ' firstdmg firstdamage fd '; Header: 'FDmg'; Fmt: mfInt; Asc: False),
    (Aliases: ' laststand ls '; Header: 'LastStand'; Fmt: mfInt; Asc: False),                       { 45 }
    (Aliases: ' clutches clutch '; Header: 'Clutches'; Fmt: mfInt; Asc: False),
    (Aliases: ' dom doms dominations dominating '; Header: 'Doms'; Fmt: mfInt; Asc: False),
    (Aliases: ' revenge '; Header: 'Revenge'; Fmt: mfInt; Asc: False),
    (Aliases: ' posthumous postromus post '; Header: 'Post'; Fmt: mfInt; Asc: False),
    (Aliases: ' savior '; Header: 'Savior'; Fmt: mfInt; Asc: False),                                { 50 }
    (Aliases: ' avenger '; Header: 'Avenger'; Fmt: mfInt; Asc: False),
    (Aliases: ' pmscore extrapoints '; Header: 'PMScore'; Fmt: mfInt; Asc: False),
    (Aliases: ' caps flags flag captures '; Header: 'Caps'; Fmt: mfInt; Asc: False),
    (Aliases: ' returns ret '; Header: 'Returns'; Fmt: mfInt; Asc: False),
    (Aliases: ' grabs grab '; Header: 'Grabs'; Fmt: mfInt; Asc: False),                             { 55 }
    (Aliases: ' drops drop flagdeny '; Header: 'Drops'; Fmt: mfInt; Asc: False),
    (Aliases: ' fkills flaggerkills '; Header: 'FKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' flagassist fkillsassist '; Header: 'FAssist'; Fmt: mfInt; Asc: False),
    (Aliases: ' saviorflag fdefense '; Header: 'FDefense'; Fmt: mfInt; Asc: False),
    (Aliases: ' flagtime timeholdingflags '; Header: 'FlagTime'; Fmt: mfTime; Asc: False),          { 60 }
    (Aliases: ' killswithflag '; Header: 'FlagKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' fastcap fastestcap '; Header: 'FastCap'; Fmt: mfSec; Asc: True),
    (Aliases: ' escort carrierescort '; Header: 'Escort'; Fmt: mfInt; Asc: False),
    (Aliases: ' juggles juggle flagjuggle '; Header: 'Juggles'; Fmt: mfInt; Asc: False),
    (Aliases: ' contested contestedhold '; Header: 'Contest'; Fmt: mfInt; Asc: False),              { 65 }
    (Aliases: ' fastcaps capsunder10 '; Header: 'Caps<10s'; Fmt: mfInt; Asc: False),
    (Aliases: ' htfpoints htfscore '; Header: 'HTFPts'; Fmt: mfInt; Asc: False),
    (Aliases: ' htftime htfholdtime '; Header: 'HTFTime'; Fmt: mfTime; Asc: False),
    (Aliases: ' htfteamtime '; Header: 'HTFTeam'; Fmt: mfTime; Asc: False),
    (Aliases: ' wins win w '; Header: 'Wins'; Fmt: mfInt; Asc: False),                              { 70 }
    (Aliases: ' losses loses lose l '; Header: 'Losses'; Fmt: mfInt; Asc: False),
    (Aliases: ' draws draw '; Header: 'Draws'; Fmt: mfInt; Asc: False),
    (Aliases: ' winrate wr win% '; Header: 'Win%'; Fmt: mfPct; Asc: False),
    (Aliases: ' rwins roundswon rw '; Header: 'RWins'; Fmt: mfInt; Asc: False),
    (Aliases: ' rlost roundslost rl '; Header: 'RLost'; Fmt: mfInt; Asc: False),                    { 75 }
    (Aliases: ' roundwr roundrate '; Header: 'Round%'; Fmt: mfPct; Asc: False),
    (Aliases: ' roundratio rr '; Header: 'RRatio'; Fmt: mfDec2; Asc: False),
    (Aliases: ' advrounds advr '; Header: 'AdvRnd'; Fmt: mfInt; Asc: False),
    (Aliases: ' advwins advw '; Header: 'AdvWin'; Fmt: mfInt; Asc: False),
    (Aliases: ' comebacks comebackwins '; Header: 'Comebacks'; Fmt: mfInt; Asc: False),             { 80 }
    (Aliases: ' leaverlosses leaves '; Header: 'LeftLost'; Fmt: mfInt; Asc: False),
    (Aliases: ' time timeplayed playtime '; Header: 'Time'; Fmt: mfTime; Asc: False),
    (Aliases: ' timealive alive survival '; Header: 'Alive'; Fmt: mfTime; Asc: False),
    (Aliases: ' lifespan avglife avglifespan '; Header: 'Lifespan'; Fmt: mfTime; Asc: False),
    (Aliases: ' timedead timedeath '; Header: 'Dead'; Fmt: mfTime; Asc: False),                     { 85 }
    (Aliases: ' spec spectator spectime '; Header: 'Spec'; Fmt: mfTime; Asc: False),
    (Aliases: ' longestlife longlife '; Header: 'LongLife'; Fmt: mfTime; Asc: False),
    (Aliases: ' days daysplayed '; Header: 'Days'; Fmt: mfInt; Asc: False),
    (Aliases: ' protect protection '; Header: 'Protect'; Fmt: mfInt; Asc: False),
    (Aliases: ' pace kph '; Header: 'Kills/h'; Fmt: mfDec1; Asc: False),                            { 90 }
    (Aliases: ' traveled distance km '; Header: 'Km'; Fmt: mfDec1; Asc: False),
    (Aliases: ' flytime jets jet fly '; Header: 'FlyTime'; Fmt: mfTime; Asc: False),
    (Aliases: ' tk teamkills '; Header: 'TK'; Fmt: mfInt; Asc: False),
    (Aliases: ' tked deathsbyfriendly '; Header: 'TKed'; Fmt: mfInt; Asc: False),
    (Aliases: ' friendlyhits tkhits '; Header: 'TKHits'; Fmt: mfInt; Asc: False),                   { 95 }
    (Aliases: ' friendlyhitsby tkedhits '; Header: 'TKedHits'; Fmt: mfInt; Asc: False),
    (Aliases: ' favvictim victim '; Header: 'FavVictim'; Fmt: mfInt; Asc: False),
    (Aliases: ' nemesis '; Header: 'Nemesis'; Fmt: mfInt; Asc: False),
    (Aliases: ' stabs stab '; Header: 'Stabs'; Fmt: mfInt; Asc: False),
    (Aliases: ' throws knifethrows '; Header: 'Throws'; Fmt: mfInt; Asc: False),                    { 100 }
    (Aliases: ' knifehits '; Header: 'KnifeHit'; Fmt: mfInt; Asc: False),
    (Aliases: ' knifeacc '; Header: 'KnifeAcc'; Fmt: mfPct; Asc: False),
    (Aliases: ' sawhits '; Header: 'SawHits'; Fmt: mfInt; Asc: False),
    (Aliases: ' sawtime '; Header: 'SawTime'; Fmt: mfTime; Asc: False),
    (Aliases: ' nades nade grenades '; Header: 'Nades'; Fmt: mfInt; Asc: False),                    { 105 }
    (Aliases: ' nadehits '; Header: 'NadeHits'; Fmt: mfInt; Asc: False),
    (Aliases: ' nadeacc '; Header: 'NadeAcc'; Fmt: mfPct; Asc: False),
    (Aliases: ' cluster clusternades '; Header: 'Cluster'; Fmt: mfInt; Asc: False),
    (Aliases: ' clusterhits '; Header: 'ClustHit'; Fmt: mfInt; Asc: False),
    (Aliases: ' fists punch '; Header: 'Fists'; Fmt: mfInt; Asc: False),                            { 110 }
    (Aliases: ' m79shots '; Header: 'M79Shots'; Fmt: mfInt; Asc: False),
    (Aliases: ' m79hits '; Header: 'M79Hits'; Fmt: mfInt; Asc: False),
    (Aliases: ' m79acc '; Header: 'M79Acc'; Fmt: mfPct; Asc: False),
    (Aliases: ' lawshots '; Header: 'LAWShots'; Fmt: mfInt; Asc: False),
    (Aliases: ' lawhits '; Header: 'LAWHits'; Fmt: mfInt; Asc: False),                              { 115 }
    (Aliases: ' lawacc '; Header: 'LAWAcc'; Fmt: mfPct; Asc: False),
    (Aliases: ' flamershots '; Header: 'FlamerSh'; Fmt: mfInt; Asc: False),
    (Aliases: ' flamerhits '; Header: 'FlamerHit'; Fmt: mfInt; Asc: False),
    (Aliases: ' flameracc '; Header: 'FlamerAcc'; Fmt: mfPct; Asc: False),
    (Aliases: ' statgun m2mg m2 '; Header: 'M2_Hits'; Fmt: mfInt; Asc: False),                      { 120 }
    (Aliases: ' rambo killrambo '; Header: 'Rambo'; Fmt: mfInt; Asc: False),
    (Aliases: ' bowkills '; Header: 'BowKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' bowtime '; Header: 'BowTime'; Fmt: mfTime; Asc: False),
    (Aliases: ' prone pronekills '; Header: 'Prone'; Fmt: mfInt; Asc: False),
    (Aliases: ' camp campkill campkills camper '; Header: 'Camp'; Fmt: mfInt; Asc: False),          { 125 }
    (Aliases: ' bink binkrecovery binkkills '; Header: 'Bink'; Fmt: mfInt; Asc: False),
    (Aliases: ' airkills air '; Header: 'AirKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' heightkills height '; Header: 'Height'; Fmt: mfInt; Asc: False),
    (Aliases: ' vestkills vest '; Header: 'VestKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' nadekills grenadekills '; Header: 'NadeKills'; Fmt: mfInt; Asc: False),             { 130 }
    (Aliases: ' explomulti explosionmulti '; Header: 'ExploMulti'; Fmt: mfInt; Asc: False),
    (Aliases: ' knifestreak knifelife '; Header: 'KnifeStreak'; Fmt: mfInt; Asc: False),
    (Aliases: ' spawnkills '; Header: 'SpawnKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' spawndeaths '; Header: 'SpawnDeaths'; Fmt: mfInt; Asc: False),
    (Aliases: ' ttk avgttk '; Header: 'AvgTTK'; Fmt: mfSec; Asc: True),                             { 135 }
    (Aliases: ' bestttk '; Header: 'BestTTK'; Fmt: mfSec; Asc: True),
    (Aliases: ' spree sprees streak5 '; Header: 'Streak5'; Fmt: mfInt; Asc: False),
    (Aliases: ' rampage rampagespree rampage10 streak10 '; Header: 'Streak10'; Fmt: mfInt; Asc: False),
    (Aliases: ' domspree dominatingspree streak15 '; Header: 'Streak15'; Fmt: mfInt; Asc: False),
    (Aliases: ' unstoppable streak20 '; Header: 'Streak20'; Fmt: mfInt; Asc: False),                          { 140 }
    (Aliases: ' godlike streak25 '; Header: 'Streak25'; Fmt: mfInt; Asc: False),
    (Aliases: ' shutdowns shutdown '; Header: 'ShutDowns'; Fmt: mfInt; Asc: False),
    (Aliases: ' finishers finisher '; Header: 'Finishers'; Fmt: mfInt; Asc: False),
    (Aliases: ' seasonpoints season spts '; Header: 'SeasonPts'; Fmt: mfInt; Asc: False),
    (Aliases: ' achievements ach '; Header: 'Achiev'; Fmt: mfInt; Asc: False),                      { 145 }
    (Aliases: ' badges '; Header: 'Badges'; Fmt: mfInt; Asc: False),
    (Aliases: ' cover coverlive wallkills throughcover '; Header: 'CovLive'; Fmt: mfInt; Asc: False),
    (Aliases: ' mmr hots '; Header: 'MMR'; Fmt: mfInt; Asc: False),                                   { 148 }
    (Aliases: ' glicko glicko2 '; Header: 'Glicko'; Fmt: mfInt; Asc: False),
    (Aliases: ' openskill '; Header: 'OpenSkill'; Fmt: mfDec1; Asc: False),
    (Aliases: ' forced forcedselfkills forcedsuicides '; Header: 'Forced'; Fmt: mfInt; Asc: False),  { 151 }
    (Aliases: ' underfire suicidesunderfire '; Header: 'UnderFire'; Fmt: mfInt; Asc: False),
    (Aliases: ' covershot shotcover '; Header: 'CovShot'; Fmt: mfInt; Asc: False),
    (Aliases: ' balmoves balancemoves moved '; Header: 'BalMoves'; Fmt: mfInt; Asc: False),
    (Aliases: ' volunteered volunteers volunteer '; Header: 'Volunteer'; Fmt: mfInt; Asc: False),  { 155 }
    (Aliases: ' healed healing heal hp '; Header: 'Healed'; Fmt: mfDmg; Asc: False),
    (Aliases: ' regen regenerated fields '; Header: 'Regen'; Fmt: mfDmg; Asc: False),
    (Aliases: ' healkits healingkits '; Header: 'HealKits'; Fmt: mfInt; Asc: False),                 { 158 }
    (Aliases: ' kits allkits '; Header: 'Kits'; Fmt: mfInt; Asc: False),
    (Aliases: ' medkits medikits '; Header: 'MedKits'; Fmt: mfInt; Asc: False),                      { 160 }
    (Aliases: ' nadekits grenadekits '; Header: 'NadeKits'; Fmt: mfInt; Asc: False),
    (Aliases: ' clusterkits '; Header: 'ClusterKits'; Fmt: mfInt; Asc: False),
    (Aliases: ' vestkits '; Header: 'VestKits'; Fmt: mfInt; Asc: False),
    (Aliases: ' berserkkits berserkerkits '; Header: 'BerserkKits'; Fmt: mfInt; Asc: False),
    (Aliases: ' predatorkits '; Header: 'PredatorKits'; Fmt: mfInt; Asc: False),                     { 165 }
    (Aliases: ' flamerkits '; Header: 'FlamerKits'; Fmt: mfInt; Asc: False),                         { 166 }
    (Aliases: ' roundfirstblood rfb '; Header: 'RndFBlood'; Fmt: mfInt; Asc: False),                 { 167 }
    { [Bridges] (5.6): counted only while the server is read directly }
    (Aliases: ' collaterals collateral collats '; Header: 'Collats'; Fmt: mfInt; Asc: False),          { 168 }
    (Aliases: ' backkills backkill '; Header: 'BackKills'; Fmt: mfInt; Asc: False),
    (Aliases: ' backdeaths backdeath '; Header: 'BackDeaths'; Fmt: mfInt; Asc: False),               { 170 }
    (Aliases: ' longesths longhs '; Header: 'LongHS'; Fmt: mfMeters; Asc: False),
    (Aliases: ' longestair longflight '; Header: 'LongFlight'; Fmt: mfSec; Asc: False),
    (Aliases: ' accstand standacc '; Header: 'AccStand'; Fmt: mfPct; Asc: False),
    (Aliases: ' acccrouch crouchacc '; Header: 'AccCrouch'; Fmt: mfPct; Asc: False),
    (Aliases: ' accprone proneacc '; Header: 'AccProne'; Fmt: mfPct; Asc: False),                   { 175 }
    (Aliases: ' accair airacc '; Header: 'AccAir'; Fmt: mfPct; Asc: False),                          { 176 }
    { the hits and kills measured from where and when their bullet was made }
    (Aliases: ' longesthit longhit '; Header: 'LongHit'; Fmt: mfMeters; Asc: False),
    (Aliases: ' hitdist avghitdist '; Header: 'HitDist'; Fmt: mfMeters; Asc: False),
    (Aliases: ' hitair avghitair hitflight '; Header: 'HitAir'; Fmt: mfSec; Asc: False),
    (Aliases: ' killair avgkillair killflight '; Header: 'KillAir'; Fmt: mfSec; Asc: False),            { 180 }
    { [Climb] (zs_engine_climb.inc): the points of the times, the maps finished, the records held, the
      attempts, the finishes and the time climbed }
    (Aliases: ' climbpoints cpoints climbpts '; Header: 'ClimbPts'; Fmt: mfDec1; Asc: False),
    (Aliases: ' climbmaps cmaps mapsfinished '; Header: 'ClimbMaps'; Fmt: mfInt; Asc: False),
    (Aliases: ' climbrecords crecords maprecords '; Header: 'Records'; Fmt: mfInt; Asc: False),
    (Aliases: ' climbruns cruns '; Header: 'Attempts'; Fmt: mfInt; Asc: False),
    (Aliases: ' climbfinishes cfinishes '; Header: 'Finishes'; Fmt: mfInt; Asc: False),               { 185 }
    (Aliases: ' climbtime ctime timeclimbed '; Header: 'Climbed'; Fmt: mfTime; Asc: False)
  );

var
  { rows * SortCols keys for SortRows; filled by the caller }
  SortKeys: array of Double;
  SortTie: array of Double;
  SortCols: LongInt;

function RowFirst(A, B: LongInt): Boolean;
var
  f: LongInt;
  VA, VB: Double;
begin
  for f := 0 to SortCols - 1 do
  begin
    VA := SortKeys[A * SortCols + f];
    VB := SortKeys[B * SortCols + f];
    if VA <> VB then
      Exit(VA > VB);
  end;
  if SortTie[A] <> SortTie[B] then
    Exit(SortTie[A] > SortTie[B]);
  Result := A < B;
end;

procedure SortRows(var Rows: TIntArray; L, R: LongInt);
var
  i, j, Pivot, T: LongInt;
begin
  while L < R do
  begin
    i := L;
    j := R;
    Pivot := Rows[(L + R) shr 1];
    repeat
      while RowFirst(Rows[i], Pivot) do
        Inc(i);
      while RowFirst(Pivot, Rows[j]) do
        Dec(j);
      if i <= j then
      begin
        T := Rows[i];
        Rows[i] := Rows[j];
        Rows[j] := T;
        Inc(i);
        Dec(j);
      end;
    until i > j;
    if j - L < R - i then
    begin
      if L < j then
        SortRows(Rows, L, j);
      L := i;
    end
    else
    begin
      if i < R then
        SortRows(Rows, i, R);
      R := j;
    end;
  end;
end;

procedure PrepareSort(Rows, Cols: LongInt);
begin
  SortCols := Cols;
  SetLength(SortKeys, Rows * Cols);
  SetLength(SortTie, Rows);
end;

function OrderedRows(Rows: LongInt): TIntArray;
var
  k: LongInt;
begin
  Result := nil;
  SetLength(Result, Rows);
  for k := 0 to Rows - 1 do
    Result[k] := k;
  if Rows > 1 then
    SortRows(Result, 0, Rows - 1);
end;

{ The first K rows in RowFirst order without sorting all of them: a heap holds the best K seen
  so far, with the one that comes last at the root. }
function BestRows(Rows, K: LongInt): TIntArray;
var
  Heap: TIntArray;
  n, r, i, c, T: LongInt;
begin
  Result := nil;
  K := Min(K, Rows);
  if K <= 0 then
    Exit;
  SetLength(Heap, K);
  n := 0;
  for r := 0 to Rows - 1 do
    if n < K then
    begin
      i := n;
      Heap[i] := r;
      Inc(n);
      while i > 0 do
      begin
        c := (i - 1) shr 1;
        if not RowFirst(Heap[c], Heap[i]) then
          Break;
        T := Heap[c];
        Heap[c] := Heap[i];
        Heap[i] := T;
        i := c;
      end;
    end
    else if RowFirst(r, Heap[0]) then
    begin
      Heap[0] := r;
      i := 0;
      while True do
      begin
        c := 2 * i + 1;
        if c >= n then
          Break;
        if (c + 1 < n) and RowFirst(Heap[c], Heap[c + 1]) then
          Inc(c);
        if not RowFirst(Heap[i], Heap[c]) then
          Break;
        T := Heap[c];
        Heap[c] := Heap[i];
        Heap[i] := T;
        i := c;
      end;
    end;
  if n > 1 then
    SortRows(Heap, 0, n - 1);
  Result := Heap;
end;

{ the keys of a row of a list sorted by one value, then a second and a third, the most first; Asc
  turns the whole order round (PrepareSort(Rows, 2) first) }
procedure SetSortKeys(Row: LongInt; V1, V2, V3: Double; Asc: Boolean);
begin
  if Asc then
  begin
    V1 := -V1;
    V2 := -V2;
    V3 := -V3;
  end;
  SortKeys[Row * 2] := V1;
  SortKeys[Row * 2 + 1] := V2;
  SortTie[Row] := V3;
end;

function SortValue(V: Double; Asc: Boolean): Double;
begin
  if not Asc then
    Result := V
  else if V <= 0 then
    Result := -MaxDouble
  else
    Result := -V;
end;

function RowColor(Rank: LongInt; Mine: Boolean): LongInt;
begin
  if Mine then
    Result := CLR_YOU
  else
    case Rank of
      1: Result := CLR_TOP1;
      2: Result := CLR_TOP2;
      3: Result := CLR_TOP3;
      else Result := CLR_OTHER_ROW;
    end;
end;

function MetricIndex(const Defs: array of TMetricDef; const Token: AnsiString): LongInt;
var
  k: LongInt;
  T: AnsiString;
begin
  T := ' ' + LowerCase(Trim(Token)) + ' ';
  if T = '  ' then
    Exit(-1);
  for k := 0 to High(Defs) do
    if Pos(T, Defs[k].Aliases) > 0 then
      Exit(k);
  Result := -1;
end;

function MetricText(Fmt: TMetricFmt; V: Double): AnsiString;
begin
  case Fmt of
    mfDec1: Result := FloatStr(V, 1);
    mfDec2: Result := FloatStr(V, 2);
    mfPct: Result := FloatStr(V, 1) + '%';
    mfTime: Result := FormatDurationShort(Round(V));
    mfMeters: Result := FloatStr(V, 1) + 'm';
    mfSec:
      if V > 0 then
        Result := FloatStr(V, 2) + 's'
      else
        Result := '-';
    mfDate: Result := DateText(V, 'dd.mm.yy');
    { damage and counts are shortened like every other counter (Dmg, Num): 603 stays 603,
      15135 becomes 15.1k }
    else Result := Dmg(V);
  end;
end;

{ a gain or a loss of points, shortened like the counters: +603, -12, +15.1k }
function SignedShort(V: Int64): AnsiString;
begin
  if V >= 0 then
    Result := '+' + Num(V)
  else
    Result := Num(V);
end;

{ A / B with Decimals, '-' when there is nothing to divide by: a ratio of nothing is no 0 }
function RatioOrDash(A, B: Double; Decimals: LongInt): AnsiString;
begin
  if Abs(B) < 1e-9 then
    Result := '-'
  else
    Result := FloatStr(A / B, Decimals);
end;

{ A as a share of B, '-' when B is nothing }
function ShareOrDash(A, B: Double): AnsiString;
begin
  if B <= 0 then
    Result := '-'
  else
    Result := Pct(A, B);
end;

const
  { The least count a share or an average of the lists is made of before they rank it: a 100% of
    one shot or a hit from 180 m says nothing yet. [Commands] MinSamplePercent scales them. }
  SAMPLE_SHOTS = 100;
  SAMPLE_HITS = 50;
  SAMPLE_EVENTS = 20;
  SAMPLE_GAMES = 10;
  SAMPLE_SECONDS = 3600;

{ the least of a count a list ranks (Need of the table, 0 = any), by [Commands] MinSamplePercent }
function SampleNeed(E: TZSEngine; Need: LongInt): Double;
begin
  Result := Need * E.Cfg.MinSamplePercent / 100.0;
end;

{ "Acc% 100 shots", "Kills/h 1h 0m played": the need of a metric for the note under a list }
function NeedItem(const Header, What: AnsiString; Need: Double): AnsiString;
begin
  if What = 'played' then
    Result := Header + ' ' + FormatDurationShort(Ceil(Need)) + ' played'
  else
    Result := Format('%s %d %s', [Header, Ceil(Need), What]);
end;

{ under a list that shows "-" for a value made of too few: what each metric needs }
procedure NeedNote(E: TZSEngine; Slot: LongInt; const Items: TStringArray);
begin
  if Length(Items) > 0 then
    WrapList(E, Slot, '[Note] "-" = too few yet, listed last. Needed: ', Items, CLR_HINT);
end;

procedure PushNeed(var Items: TStringArray; const Item: AnsiString);
begin
  SetLength(Items, Length(Items) + 1);
  Items[High(Items)] := Item;
end;

{ words separated by space, comma or semicolon, in lower case }
function MetricWords(const Query: AnsiString): TStringArray;
var
  Tokens: TStringArray;
  k, n: LongInt;
  Cur: AnsiString;
begin
  Tokens := nil;
  Cur := '';
  for k := 1 to Length(Query) + 1 do
    if (k > Length(Query)) or (Query[k] in [' ', ',', ';', #9]) then
    begin
      if Cur <> '' then
      begin
        n := Length(Tokens);
        SetLength(Tokens, n + 1);
        Tokens[n] := Cur;
        Cur := '';
      end;
    end
    else
      Cur := Cur + LowerCase(Query[k]);
  Result := Tokens;
end;

{ metric names; a whole number after them is the page }
function MetricTokens(const Query: AnsiString; var Page: LongInt): TStringArray;
begin
  Result := MetricWords(Query);
  if (Length(Result) > 1) and IsWholeNumber(Result[High(Result)]) then
  begin
    Page := PageNumber(Result[High(Result)]);
    SetLength(Result, Length(Result) - 1);
  end;
end;

{ a weapon somebody names by two words ("ak 47"), last or before the page ("ak 47 2"), as one word: its number is no
  page. Not for a text the program wrote: there "spas 12" is page 12. }
function JoinWeaponName(const Text: AnsiString): AnsiString;
var
  Words: TStringArray;
  k, j: LongInt;
begin
  Result := Text;
  Words := MetricWords(Text);
  for k := High(Words) downto Max(1, High(Words) - 1) do
    if ((k = High(Words)) or IsWholeNumber(Words[k + 1])) and
       (ResolveWeaponExact(Words[k - 1] + ' ' + Words[k]) >= 0) and (ResolveWeaponExact(Words[k - 1] + Words[k]) >= 0) then
    begin
      Words[k - 1] := Words[k - 1] + Words[k];
      Result := '';
      for j := 0 to High(Words) do
        if j <> k then
          Result := Result + Words[j] + ' ';
      Exit(Trim(Result));
    end;
end;

type
  { the metrics of a list as somebody asked for them }
  TMetricAsk = record
    Ids: TIntArray;       { each once, up to five }
    Words: AnsiString;    { their names as typed, for the next pages }
    Unknown: AnsiString;  { the words that name none }
    LeftOut: AnsiString;  { the metrics after the fifth }
  end;

{ the next word of a list by metrics; Id: the metric it names, below 0 = none }
procedure TakeMetric(var A: TMetricAsk; const Name: AnsiString; Id: LongInt);

  procedure Join(var List: AnsiString; const Sep: AnsiString);
  begin
    if List <> '' then
      List := List + Sep;
    List := List + Name;
  end;

var
  k: LongInt;
begin
  for k := 0 to High(A.Ids) do
    if A.Ids[k] = Id then
      Exit;
  if Id < 0 then
    Join(A.Unknown, ', ')
  else if Length(A.Ids) >= 5 then
    Join(A.LeftOut, ', ')
  else
  begin
    SetLength(A.Ids, Length(A.Ids) + 1);
    A.Ids[High(A.Ids)] := Id;
    Join(A.Words, ';');
  end;
end;

{ under the list: the words it did not take }
procedure MetricNotes(E: TZSEngine; Slot: LongInt; const A: TMetricAsk);
begin
  if (A.Unknown <> '') and (Length(A.Ids) = 0) then
    Out(E, Slot, '[Note] Unknown: ' + Clip(A.Unknown, LINE_W - 16), CLR_HINT)
  else if A.Unknown <> '' then
    Out(E, Slot, '[Note] Ignored unknown metric(s): ' + Clip(A.Unknown, LINE_W - 34), CLR_HINT);
  if A.LeftOut <> '' then
    Out(E, Slot, '[Note] Only 5 metrics: left out ' + Clip(A.LeftOut, LINE_W - 32), CLR_HINT);
end;

function WeaponSuffixId(const T, Sfx: AnsiString; Base: LongInt; Exact: Boolean = False): LongInt;
var
  S: LongInt;
begin
  Result := -1;
  if (Length(T) > Length(Sfx)) and (Copy(T, Length(T) - Length(Sfx) + 1, Length(Sfx)) = Sfx) then
  begin
    if Exact then
      S := WepSlot(ResolveWeaponExact(Copy(T, 1, Length(T) - Length(Sfx))))
    else
      S := WepSlot(ResolveWeapon(Copy(T, 1, Length(T) - Length(Sfx))));
    if S >= 0 then
      Result := Base + S;
  end;
end;

{ named metrics first, then <weapon>time / acc / hs / dmg, then <weapon> = kills with it; Exact takes a
  weapon by a whole word of its names only, not by a beginning, a part or a typo, nor by its number }
function PlayerMetricId(const Token: AnsiString; Exact: Boolean = False): LongInt;
var
  T: AnsiString;
begin
  T := LowerCase(Trim(Token));
  Result := MetricIndex(PLAYER_METRICS, T);
  if Result >= 0 then
    Exit;
  Result := WeaponSuffixId(T, 'time', MET_WEAPON_TIME, Exact);
  if Result < 0 then
    Result := WeaponSuffixId(T, 'acc', MET_WEAPON_ACC, Exact);
  if Result < 0 then
    Result := WeaponSuffixId(T, 'hs', MET_WEAPON_HS, Exact);
  if Result < 0 then
    Result := WeaponSuffixId(T, 'dmg', MET_WEAPON_DMG, Exact);
  if Result < 0 then
  begin
    if Exact and AllDigits(T) then
      Result := -1
    else if Exact then
      Result := WepSlot(ResolveWeaponExact(T))
    else
      Result := WepSlot(ResolveWeapon(T));
    if Result >= 0 then
      Result := MET_WEAPON_KILLS + Result;
  end;
end;

function PlayerMetricHeader(Id: LongInt): AnsiString;
begin
  if Id >= MET_WEAPON_DMG then
    Result := SlotShortName(Id - MET_WEAPON_DMG) + 'Dmg'
  else if Id >= MET_WEAPON_HS then
    Result := SlotShortName(Id - MET_WEAPON_HS) + 'HS'
  else if Id >= MET_WEAPON_ACC then
    Result := SlotShortName(Id - MET_WEAPON_ACC) + 'Ac%'
  else if Id >= MET_WEAPON_TIME then
    Result := SlotShortName(Id - MET_WEAPON_TIME) + 'Tm'
  else if Id >= MET_WEAPON_KILLS then
    Result := SlotShortName(Id - MET_WEAPON_KILLS)
  else
    Result := PLAYER_METRICS[Id].Header;
end;

function PlayerMetricFmt(Id: LongInt): TMetricFmt;
begin
  if Id >= MET_WEAPON_DMG then
    Result := mfDmg
  else if Id >= MET_WEAPON_HS then
    Result := mfInt
  else if Id >= MET_WEAPON_ACC then
    Result := mfPct
  else if Id >= MET_WEAPON_TIME then
    Result := mfTime
  else if Id >= MET_WEAPON_KILLS then
    Result := mfInt
  else
    Result := PLAYER_METRICS[Id].Fmt;
end;

function PlayerMetricAsc(Id: LongInt): Boolean;
begin
  Result := (Id >= 0) and (Id < MET_WEAPON_KILLS) and PLAYER_METRICS[Id].Asc;
end;

function SkillValue(E: TZSEngine; const P: TPlayerProfile; Family: LongInt): Double;
begin
  case E.RatingSystem of
    RS_GLICKO2:
      if P.Glicko[Family].Games > 0 then
        Result := GlickoConservative(P.Glicko[Family], E.Cfg.GlickoConservative)
      else
        Result := 0;
    RS_OPENSKILL:
      if P.OpenSkill[Family].Games > 0 then
        Result := OpenSkillOrdinal(P.OpenSkill[Family])
      else
        Result := 0;
    else
      { MMR; with elo (points) the MMR as well, like !topskill and the export }
      if P.Mmr[Family].Games > 0 then
        Result := P.Mmr[Family].R
      else
        Result := 0;
  end;
end;

function PlayerMetricValue(E: TZSEngine; const P: TPlayerProfile; Id: LongInt): Double;
var
  V: TWeaponView;
  M: TPointmatchMulti;
begin
  if Id >= MET_WEAPON_KILLS then
  begin
    if Id >= MET_WEAPON_DMG then
      V := WeaponView(P, Id - MET_WEAPON_DMG)
    else if Id >= MET_WEAPON_HS then
      V := WeaponView(P, Id - MET_WEAPON_HS)
    else if Id >= MET_WEAPON_ACC then
      V := WeaponView(P, Id - MET_WEAPON_ACC)
    else if Id >= MET_WEAPON_TIME then
      V := WeaponView(P, Id - MET_WEAPON_TIME)
    else
      V := WeaponView(P, Id - MET_WEAPON_KILLS);
    if Id >= MET_WEAPON_DMG then
      Result := V.Damage
    else if Id >= MET_WEAPON_HS then
      Result := V.Headshots
    { accuracy is for guns (CountsForAccuracy): melee has no shots, an explosion or a flame hurts
      several players or none; the others rank last instead of on top with 100% }
    else if Id >= MET_WEAPON_ACC then
    begin
      if CountsForAccuracy(SlotWeapon(Id - MET_WEAPON_ACC)) then
        Result := Min(100.0, SafeDivD(V.Hits * 100.0, V.Shots))
      else
        Result := 0;
    end
    else if Id >= MET_WEAPON_TIME then
      Result := V.Time
    else
      Result := V.Kills;
    Exit;
  end;
  M := P.PointmatchMode.Multi;
  case Id of
    0: Result := P.Points;
    1: Result := PerfRating(E, P);
    2: Result := E.Cfg.RankTierCount - 1 - TierIndex(E.Cfg, P, PerfRating(E, P), E.CurrentFamily, E.RatingSystem);
    3: Result := SkillValue(E, P, E.CurrentFamily);
    4: Result := P.Kills;
    5: Result := P.Deaths;
    6: Result := P.Kills / Max(1, P.Deaths);
    7: Result := P.Selfkills;
    8: Result := P.Assist;
    9: Result := Max(P.Shots, P.ShotsHits);
    10: Result := P.ShotsHits;
    11: Result := Min(100.0, SafeDivD(P.ShotsHits * 100.0, Max(P.Shots, P.ShotsHits)));
    12: Result := P.DamageDealt;
    13: Result := P.DamageReceived;
    14: Result := SafeDivD(P.DamageDealt, P.DamageReceived);
    15: Result := P.DamageDealt / Max(1, E.EffectiveMaxHealth);
    16: Result := P.DamageReceived / Max(1, E.EffectiveMaxHealth);
    17: Result := P.DamageFriendly;
    18: Result := P.DamageFriendlyReceived;
    19: Result := P.LongestKillDistance;
    20: Result := P.LongestBarrettDistance;
    21: Result := SafeDivD(P.TotalKillDistance, P.KillDistanceCount);
    22: Result := P.LongKills100;
    23: Result := P.BarrettLongKills;
    24: Result := P.ShotsHitsHead;
    25: Result := SafeDivD(P.ShotsHitsHead * 100.0, P.ShotsHits);
    26: Result := P.ShotsHitsBody;
    27: Result := SafeDivD(P.ShotsHitsBody * 100.0, P.ShotsHits);
    28: Result := P.ShotsHitsLeg;
    29: Result := SafeDivD(P.ShotsHitsLeg * 100.0, P.ShotsHits);
    30: Result := P.MaxKillStreak;
    31: Result := M.DOUBLE_KILL;
    32: Result := M.TRIPLE_KILL;
    33: Result := M.MULTI_KILL;
    34: Result := M.MULTI_KILL_X2;
    35: Result := M.SERIAL_KILL;
    36: Result := M.INSANE_KILLS;
    37: Result := M.INSANE_KILLS + M.SERIAL_KILL + M.MULTI_KILL_X2;
    38: Result := M.GIMME_MORE;
    39: Result := M.MASTA_KILLA;
    40: Result := M.STOP_IT;
    41: Result := M.MERCY;
    42: Result := M.CHEATER;
    43: Result := P.FirstBloodCount;
    44: Result := P.FirstDamageCount;
    45: Result := P.LastStand;
    46: Result := P.ClutchesWon;
    47: Result := P.DominatingCount;
    { a kill that ends a domination is a revenge kill as well: adding RevengeFeats counted it twice }
    48: Result := P.RevengeKills;
    49: Result := P.PosthumousKills;
    50: Result := P.SaviorKills;
    51: Result := P.AvengerKills;
    52: Result := P.PointmatchMode.ExtraPoints;
    53: Result := P.FlagsScore;
    54: Result := P.FlagsReturn;
    55: Result := P.FlagsGrab;
    56: Result := P.FlagsDrop;
    57: Result := P.FlaggerKills;
    58: Result := P.FlaggerKillsAssist;
    59: Result := P.SaviorFlaggerKills;
    60: Result := P.TimeHoldingFlags;
    61: Result := P.KillsWhenHaveFlag;
    62: Result := P.FastestCapSeconds;
    63: Result := P.CarrierEscortKills;
    64: Result := P.FlagJuggles;
    65: Result := P.ContestedHolds;
    66: Result := P.CapsUnder10s;
    67: Result := P.HTFMode.PointsScored;
    68: Result := P.HTFMode.TimeWhenHaveFlag;
    69: Result := P.HTFMode.TimeWhenTeamHaveFlag;
    70: Result := P.Wins;
    71: Result := P.Loses;
    72: Result := P.Draws;
    73: Result := SafeDivD(P.Wins * 100.0, P.Wins + P.Loses);
    74: Result := P.RoundsWins;
    75: Result := P.RoundsLose;
    76: Result := SafeDivD(P.RoundsWins * 100.0, P.RoundsWins + P.RoundsLose);
    77: Result := P.RoundsWins / Max(1, P.RoundsLose);
    78: Result := P.AdvanceRoundsPlayed;
    79: Result := P.AdvanceRoundsWon;
    80: Result := P.ComebackWins;
    81: Result := P.LeaveLosses;
    82: Result := P.TimePlayed;
    83: Result := P.TimeAlive;
    84: Result := P.TimeAlive / Max(Int64(1), LivesEnded(P));
    85: Result := P.TimeDeath;
    86: Result := P.TimeOnSpectator;
    87: Result := P.LongestLifeSec;
    88: Result := P.DaysPlayed;
    89: Result := P.ProtectionDays;
    90: Result := SafeDivD(P.Kills * 3600.0, P.TimePlayed);
    91: Result := P.DistanceTraveledM / 1000;
    92: Result := P.JetFlyTimeSeconds;
    93: Result := P.Teamkills;
    94: Result := P.DeathsByFriendly;
    95: Result := P.ShotsHitsFriendly;
    96: Result := P.ShotsHitsByFriendly;
    97: Result := P.TopVictims[0].KillCount;
    98: Result := P.TopNemeses[0].KillCount;
    99: Result := P.KnivesStabsEnemy;
    100: Result := P.KnivesThrows;
    101: Result := P.KnivesThrowsHitsEnemy;
    102: Result := SafeDivD(P.KnivesThrowsHitsEnemy * 100.0, P.KnivesThrows);
    103: Result := P.ChainsawHurtsEnemy;
    104: Result := Max(Int64(P.ChainsawTimeUsedSeconds), P.Weapons[WEP_CHAINSAW].TimeUsedSeconds);
    105: Result := P.NadesThrows;
    106: Result := P.NadeHurtsEnemy;
    107: Result := SafeDivD(P.NadeHurtsEnemy * 100.0, P.NadesThrows);
    108: Result := P.ClusterNadesThrows;
    109: Result := P.ClusterNadesHurtsEnemy;
    110: Result := P.HandsHurtsEnemy;
    111: Result := P.M79Shots;
    112: Result := P.M79HurtsEnemy;
    113: Result := SafeDivD(P.M79HurtsEnemy * 100.0, P.M79Shots);
    114: Result := P.M72LAWShots;
    115: Result := P.M72LAWHurtsEnemy;
    116: Result := SafeDivD(P.M72LAWHurtsEnemy * 100.0, P.M72LAWShots);
    117: Result := P.FlamethrowerShots;
    118: Result := P.FlamethrowerHitsEnemy;
    119: Result := SafeDivD(P.FlamethrowerHitsEnemy * 100.0, P.FlamethrowerShots);
    120: Result := P.M2MGHitsEnemy;
    121: Result := P.RamboMode.KillRamboCount;
    122: Result := Max(P.RamboMode.KillsByBow, P.Weapons[WEP_BOW].Kills);
    123: Result := P.RamboMode.TimeWithBow;
    124: Result := P.ProneKills;
    125: Result := P.CampKills;
    126: Result := P.BinkRecoveryKills;
    127: Result := P.AirKills;
    128: Result := P.HeightKills;
    129: Result := P.VestKills;
    130: Result := P.GrenadeKills;
    131: Result := P.ExplosionMultiKills;
    132: Result := P.KnifeKillsLifeBest;
    133: Result := P.SpawnKills;
    134: Result := P.SpawnDeaths;
    135: Result := SafeDivD(P.TTKSumTicks, P.TTKCount) / TICKS_PER_SECOND;
    136: Result := P.BestTTKTicks / TICKS_PER_SECOND;
    137: Result := P.SpreeKills;
    138: Result := P.RampageKills;
    139: Result := P.DominatingSpreeKills;
    140: Result := P.UnstoppableKills;
    141: Result := P.GodlikeKills;
    142: Result := P.ShutDownKills;
    143: Result := P.FinisherKills;
    144: Result := P.SeasonPoints;
    145: Result := Length(P.Achievements);
    146: Result := Length(P.Badges);
    147: Result := P.WallKills;
    148:
      if P.Mmr[E.CurrentFamily].Games > 0 then
        Result := P.Mmr[E.CurrentFamily].R
      else
        Result := 0;
    149:
      if P.Glicko[E.CurrentFamily].Games > 0 then
        Result := GlickoConservative(P.Glicko[E.CurrentFamily], E.Cfg.GlickoConservative)
      else
        Result := 0;
    150:
      if P.OpenSkill[E.CurrentFamily].Games > 0 then
        Result := OpenSkillOrdinal(P.OpenSkill[E.CurrentFamily])
      else
        Result := 0;
    151: Result := P.ForcedSelfkills;
    152: Result := P.SelfkillsUnderFire;
    153: Result := P.CoverShotKills;
    154: Result := P.BalanceMoves;
    155: Result := P.BalanceVolunteers;
    156: Result := P.HealRegen + P.HealKits;
    157: Result := P.HealRegen;
    158: Result := P.HealKitCount;
    159: Result := KitsPickedUp(P);
    { the kits of one kind, in the order of KIT_KIND_STYLES }
    160..166: Result := P.KitPickups[Id - 160];
    167: Result := P.RoundFirstBloodCount;
    168: Result := P.CollateralKills;
    169: Result := P.BackKills;
    170: Result := P.BackDeaths;
    171: Result := P.LongestHeadshotM;
    172: Result := P.LongestFlightKill;
    { the shots by stance, in the order of POSTURE_* }
    173..176: Result := Min(100.0, SafeDivD(P.StanceHits[Id - 173] * 100.0, P.StanceShots[Id - 173]));
    177: Result := P.LongestHitM;
    178: Result := SafeDivD(P.HitDistSum, P.HitDistCount);
    179: Result := SafeDivD(P.HitAirTicks, P.HitAirCount) / TICKS_PER_SECOND;
    180: Result := SafeDivD(P.KillAirTicks, P.KillAirCount) / TICKS_PER_SECOND;
    181: Result := E.ClimbAccountOf(P.ID).Pure;
    182: Result := E.ClimbAccountOf(P.ID).Maps;
    183: Result := E.ClimbAccountOf(P.ID).Records;
    184: Result := P.ClimbAttempts;
    185: Result := P.ClimbFinishes;
    186: Result := P.ClimbSeconds;
    else Result := 0;
  end;
end;

{ A share or an average of an account is ranked only when made of enough (SampleNeed): the count it
  needs of PlayerMetricCount, What names it; 0 for the metrics that are no share or average (a rating
  needs one rated match, however MinSamplePercent scales: RatedMatches). }
function PlayerMetricNeed(Id: LongInt; out What: AnsiString): LongInt;
begin
  What := '';
  Result := 0;
  if (Id >= MET_WEAPON_ACC) and (Id < MET_WEAPON_HS) then
  begin
    What := 'shots';
    Exit(SAMPLE_SHOTS);
  end;
  case Id of
    3, 148..150: What := 'rated match';
    6, 14: begin What := 'kills+deaths'; Result := SAMPLE_EVENTS; end;
    11, 119, 173..176: begin What := 'shots'; Result := SAMPLE_SHOTS; end;
    21: begin What := 'measured kills'; Result := SAMPLE_EVENTS; end;
    25, 27, 29: begin What := 'hits'; Result := SAMPLE_HITS; end;
    73: begin What := 'matches'; Result := SAMPLE_GAMES; end;
    76, 77: begin What := 'rounds'; Result := SAMPLE_GAMES; end;
    84: begin What := 'lives'; Result := SAMPLE_EVENTS; end;
    90: begin What := 'played'; Result := SAMPLE_SECONDS; end;
    102, 107: begin What := 'throws'; Result := SAMPLE_EVENTS; end;
    113, 116: begin What := 'shots'; Result := SAMPLE_EVENTS; end;
    135, 180: begin What := 'timed kills'; Result := SAMPLE_EVENTS; end;
    178: begin What := 'measured hits'; Result := SAMPLE_EVENTS; end;
    179: begin What := 'timed hits'; Result := SAMPLE_EVENTS; end;
  end;
end;

function PlayerMetricCount(const P: TPlayerProfile; Id: LongInt): Double;
begin
  if (Id >= MET_WEAPON_ACC) and (Id < MET_WEAPON_HS) then
    Exit(WeaponView(P, Id - MET_WEAPON_ACC).Shots);
  case Id of
    6, 14: Result := Int64(P.Kills) + P.Deaths;
    11: Result := Max(P.Shots, P.ShotsHits);
    21: Result := P.KillDistanceCount;
    25, 27, 29: Result := P.ShotsHits;
    73: Result := Int64(P.Wins) + P.Loses;
    76, 77: Result := Int64(P.RoundsWins) + P.RoundsLose;
    84: Result := LivesEnded(P);
    90: Result := P.TimePlayed;
    102: Result := P.KnivesThrows;
    107: Result := P.NadesThrows;
    113: Result := P.M79Shots;
    116: Result := P.M72LAWShots;
    119: Result := P.FlamethrowerShots;
    135: Result := P.TTKCount;
    173..176: Result := P.StanceShots[Id - 173];
    178: Result := P.HitDistCount;
    179: Result := P.HitAirCount;
    180: Result := P.KillAirCount;
    else Result := 0;
  end;
end;

function PlayerMetricText(E: TZSEngine; Id: LongInt; V: Double): AnsiString;
var
  T: LongInt;
begin
  if PlayerMetricFmt(Id) = mfTier then
  begin
    T := E.Cfg.RankTierCount - 1 - Round(V);
    if (T >= 0) and (T < E.Cfg.RankTierCount) then
      Result := E.Cfg.RankTiers[T].Name
    else
      Result := '-';
  end
  else
    Result := MetricText(PlayerMetricFmt(Id), V);
end;

{ the rated matches behind a rating of the current family, -1 for a metric that is no rating }
function RatedMatches(E: TZSEngine; const P: TPlayerProfile; Id: LongInt): LongInt;
var
  System: LongInt;
begin
  case Id of
    3: System := E.RatingSystem;
    148: System := RS_MMR;
    149: System := RS_GLICKO2;
    150: System := RS_OPENSKILL;
    else Exit(-1);
  end;
  case System of
    RS_GLICKO2: Result := P.Glicko[E.CurrentFamily].Games;
    RS_OPENSKILL: Result := P.OpenSkill[E.CurrentFamily].Games;
    { with elo the skill is the MMR (SkillValue) }
    else Result := P.Mmr[E.CurrentFamily].Games;
  end;
end;

{ an account without a value yet: below the need of a share or an average (Need from SampleNeed, 0 = none), or without
  a rated match for a rating (it may be below 0, so no rating is no 0) }
function PlayerMetricShort(E: TZSEngine; const P: TPlayerProfile; Id: LongInt; Need: Double): Boolean;
begin
  Result := ((Need > 0) and (PlayerMetricCount(P, Id) < Need)) or (RatedMatches(E, P, Id) = 0);
end;

{ a text that names at least one metric: only a list of such a text costs a turn of the list limits }
function HasPlayerMetric(const Query: AnsiString): Boolean;
var
  Tokens: TStringArray;
  Page, k: LongInt;
begin
  Page := 1;
  Tokens := MetricTokens(Query, Page);
  for k := 0 to High(Tokens) do
    if PlayerMetricId(Tokens[k]) >= 0 then
      Exit(True);
  Result := False;
end;

{ !top <text>: a list by metrics when its first word names one; with Exact (what !top takes) only by
  a whole name, so a player called like a weapon ("Frog", "Pika") is no ranking of grenade or saw kills }
function IsPlayerMetricList(const Query: AnsiString; Exact: Boolean = True): Boolean;
var
  Tokens: TStringArray;
  Page: LongInt;
begin
  Page := 1;
  Tokens := MetricTokens(Query, Page);
  Result := (Length(Tokens) > 0) and (PlayerMetricId(Tokens[0], Exact) >= 0);
end;

{ the name column and the columns of 2-5 metrics after the 5 of the place: together LINE_W }
procedure ColumnWidths(Count: LongInt; out NameW: LongInt; var Widths: array of LongInt);
var
  k: LongInt;
begin
  case Count of
    2: begin NameW := 29; Widths[0] := 33; Widths[1] := 33; end;
    3: begin NameW := 26; Widths[0] := 23; Widths[1] := 23; Widths[2] := 23; end;
    4: begin NameW := 23; Widths[0] := 18; Widths[1] := 18; Widths[2] := 18; Widths[3] := 18; end;
    else
      begin
        NameW := 20;
        for k := 0 to High(Widths) do
          Widths[k] := 15;
      end;
  end;
end;

{ "A > B > C" (or with another Sep) for the title of a list by metrics, with as many of the headers as
  keep it within MaxLen: five long headers and the words around them would push the title out of its
  frame, so the ones that do not fit become " > ..." }
function MetricTitle(const Headers: array of AnsiString; MaxLen: LongInt; const Sep: AnsiString = ' > '): AnsiString;
var
  k, Room: LongInt;
begin
  Result := '';
  for k := 0 to High(Headers) do
  begin
    if k = 0 then
    begin
      Result := Headers[0];
      Continue;
    end;
    { room for the " > ..." of the headers after this one }
    Room := 0;
    if k < High(Headers) then
      Room := Length(Sep) + 3;
    if Length(Result) + Length(Sep) + Length(Headers[k]) + Room > MaxLen then
    begin
      Result := Result + Sep + '...';
      Exit;
    end;
    Result := Result + Sep + Headers[k];
  end;
end;

{ ---------------- points ranking ---------------- }

{ the tier of an entry: this server's, '-' for a player of the other servers only }
function EntryTier(E: TZSEngine; Idx: LongInt): AnsiString;
begin
  if Idx >= 0 then
    Result := E.PlainTierName(Idx)
  else
    Result := '-';
end;

procedure TopRows(E: TZSEngine; Slot: LongInt; const Title: AnsiString; const Order: TRankEntryArray;
  First, Last, Mark: LongInt);
const
  { place, nick, tier, points, rating, K/D, kills, deaths (+ the mark): at most 90 of LINE_W }
  C: array[0..7] of LongInt = (5, 24, 16, 9, 9, 8, 8, 8);
var
  r, Idx, Me, Color: LongInt;
  P: PPlayerProfile;
  Tmp: TPlayerProfile;
  Suffix: AnsiString;
begin
  Header(E, Slot, Title, LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Tier', 'Points', 'Rating', 'K/D', 'Kills', 'Deaths'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Me := ViewerIndex(E, Slot);
  for r := First to Last do
  begin
    Idx := Order[r - 1].Idx;
    P := RankingView(E, Order[r - 1], Tmp);
    if P = nil then
      Continue;
    Suffix := '';
    if (Idx >= 0) and (Idx = Me) then
      Suffix := ' <YOU>';
    Color := RowColor(r, (Idx >= 0) and (Idx = Me));
    if r = Mark then
    begin
      { the own row keeps <YOU>, which marks it already }
      if Suffix = '' then
        Suffix := ' <*>';
      if (Idx < 0) or (Idx <> Me) then
        Color := CLR_SUBHEADER;
    end;
    Row(E, Slot, [IntToStr(r), Copy(P^.ActiveName, 1, C[1] - 1), Copy(EntryTier(E, Idx), 1, C[2] - 1), Num(P^.Points),
      FloatStr(PerfRating(E, P^), 1), KD(P^.Kills, P^.Deaths), Num(P^.Kills), Num(P^.Deaths) + Suffix], C, Color);
  end;
end;

procedure ListTop(E: TZSEngine; Slot, Page: LongInt);
var
  PerPage, Count, Pages, First: LongInt;
  Order: TRankEntryArray;
begin
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Order := RankingOrder(E);
  Count := Length(Order);
  if Count = 0 then
  begin
    Out(E, Slot, 'No players in the ranking yet.', CLR_HEADER);
    Exit;
  end;
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage + 1;
  TopRows(E, Slot, Format('Top Ranking%s [Page %d/%d] (Total: %d)', [AllServers(E), Page, Pages, Count]), Order,
    First, Min(Count, First + PerPage - 1), 0);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOP, '', Page, Pages);
end;

procedure ListTopAround(E: TZSEngine; Slot, Rank: LongInt);
var
  PerPage, Count, First, Last: LongInt;
  Order: TRankEntryArray;
begin
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Order := RankingOrder(E);
  Count := Length(Order);
  if Count = 0 then
  begin
    Out(E, Slot, 'No players in the ranking yet.', CLR_HEADER);
    Exit;
  end;
  Rank := EnsureRange(Rank, 1, Count);
  First := Max(1, Rank - PerPage div 2);
  Last := Min(Count, First + PerPage - 1);
  First := Max(1, Last - PerPage + 1);
  TopRows(E, Slot, Format('Top Ranking%s [Rank #%d-%d of %d]', [AllServers(E), First, Last, Count]), Order, First, Last, Rank);
  Out(E, Slot, 'Move with /zs_next and /zs_prev, or jump with !topi <position>.', CLR_HINT);
  Remember(E, Slot, QK_TOP, '', (First - 1) div PerPage + 1, PageCount(Count, PerPage));
end;

{ 7.9.0 (audit CMD-03): !topo on a climb server that does not count combat - the players online by their climb points
  (PURE) in the order of the climb rankings, with their place on !climbtop, as the website ranks them; review U-01:
  the places of all of them from one pass over the accounts (ClimbPlaces), a list that goes through every account and
  counts as one (HeavyAllowed) }
procedure ClimbTopOnline(E: TZSEngine; Slot: LongInt);
const
  { place, nick, points, place on !climbtop, maps, records, top 3: 90 of LINE_W }
  C: array[0..6] of LongInt = (5, 26, 12, 12, 12, 12, 11);
var
  List, Recs, Ids, Places: array[0..MAX_PLAYERS - 1] of LongInt;
  Keys: array[0..MAX_PLAYERS - 1] of Int64;
  Pts: array[0..MAX_PLAYERS - 1] of Double;
  n, S, Idx, i, j, T, R, Id: LongInt;
  K: Int64;
  V: Double;
  A: TClimbAccount;
  P: PPlayerProfile;
  PlaceCell: AnsiString;
begin
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human then
    begin
      Idx := E.Identity.ProfileIndex(S);
      if E.DB.Valid(Idx) then
      begin
        List[n] := Idx;
        Ids[n] := E.DB.Profiles[Idx]^.ID;
        E.ClimbScore(Ids[n], CLIMB_PURE, Pts[n], Recs[n]);
        Keys[n] := ClimbPointsKey(Pts[n]);
        Inc(n);
      end;
    end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players online.', CLR_HEADER);
    Exit;
  end;
  if not HeavyAllowed(E, Slot, CallerAdmin) then
    Exit;
  for i := 1 to n - 1 do
  begin
    T := List[i];
    K := Keys[i];
    R := Recs[i];
    Id := Ids[i];
    V := Pts[i];
    j := i - 1;
    while (j >= 0) and ClimbBefore(K, R, Id, Keys[j], Recs[j], Ids[j]) do
    begin
      List[j + 1] := List[j];
      Keys[j + 1] := Keys[j];
      Recs[j + 1] := Recs[j];
      Ids[j + 1] := Ids[j];
      Pts[j + 1] := Pts[j];
      Dec(j);
    end;
    List[j + 1] := T;
    Keys[j + 1] := K;
    Recs[j + 1] := R;
    Ids[j + 1] := Id;
    Pts[j + 1] := V;
  end;
  { their places on !climbtop, all from one pass over the accounts }
  ClimbPlaces(E, Ids, n, Places);
  Header(E, Slot, Format('Online Climb Ranking (%d Players)', [n]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Points', 'Place', 'Maps', 'Records', 'Top 3'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for i := 0 to n - 1 do
  begin
    P := E.DB.Profiles[List[i]];
    A := E.ClimbAccountOf(Ids[i]);
    if Places[i] > 0 then
      PlaceCell := '#' + IntToStr(Places[i])
    else
      PlaceCell := '-';
    Row(E, Slot, [IntToStr(i + 1), Copy(P^.ActiveName, 1, C[1] - 1), FloatStr(Pts[i], 1), PlaceCell, Num(A.Maps),
      Num(A.Records), Num(A.Top3)], C, RowColor(i + 1, List[i] = ViewerIndex(E, Slot)));
  end;
  Out(E, Slot, 'Sorted by climb points (PURE); Place is the place on !climbtop.', CLR_HINT);
end;

procedure ListTopOnline(E: TZSEngine; Slot: LongInt);
const
  { place, nick, tier, points, rank, rating, K/D, kills: 88 of LINE_W }
  C: array[0..7] of LongInt = (5, 24, 16, 9, 9, 9, 8, 8);
var
  List, Pts: array[0..MAX_PLAYERS - 1] of LongInt;
  n, S, Idx, i, j, T, V: LongInt;
  P: PPlayerProfile;
  RankCell: AnsiString;
begin
  if ClimbRanking(E) then
  begin
    ClimbTopOnline(E, Slot);
    Exit;
  end;
  n := 0;
  for S := 1 to MAX_PLAYERS do
    if E.Live[S].Active and E.Live[S].Human then
    begin
      Idx := E.Identity.ProfileIndex(S);
      if E.DB.Valid(Idx) then
      begin
        List[n] := Idx;
        Inc(n);
      end;
    end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players online.', CLR_HEADER);
    Exit;
  end;
  for i := 0 to n - 1 do
    Pts[i] := RankingPoints(E, List[i]);
  for i := 1 to n - 1 do
  begin
    T := List[i];
    V := Pts[i];
    j := i - 1;
    while (j >= 0) and (Pts[j] < V) do
    begin
      List[j + 1] := List[j];
      Pts[j + 1] := Pts[j];
      Dec(j);
    end;
    List[j + 1] := T;
    Pts[j + 1] := V;
  end;
  Header(E, Slot, Format('Online Ranking (%d Players)', [n]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Tier', 'Points', 'Rank', 'Rating', 'K/D', 'Kills'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for i := 0 to n - 1 do
  begin
    P := E.DB.Profiles[List[i]];
    { an account not in the ranking (yet) has no place: '-', not '#-' }
    RankCell := RankText(E, List[i]);
    if RankCell <> '-' then
      RankCell := '#' + RankCell;
    Row(E, Slot, [IntToStr(i + 1), Copy(P^.ActiveName, 1, C[1] - 1), Copy(E.PlainTierName(List[i]), 1, C[2] - 1), Num(Pts[i]),
      RankCell, FloatStr(PerfRating(E, P^), 1), KD(P^.Kills, P^.Deaths), Num(P^.Kills)], C,
      RowColor(i + 1, List[i] = ViewerIndex(E, Slot)));
  end;
  if RankingShared(E) then
    Out(E, Slot, 'Sorted by the points of every server; Rank is the place in the ranking of all servers.', CLR_HINT)
  else
    Out(E, Slot, 'Sorted by points; Rank is the place in the whole ranking.', CLR_HINT);
end;

{ ---------------- custom metric leaderboards ---------------- }

{ a climb server where no account has fights, not even those of other servers: a list by a metric of combat would be
  rows of 0 }
function ClimbsOnly(E: TZSEngine): Boolean;
begin
  Result := ClimbRanking(E) and not RankingShared(E);
end;

procedure TopByHelp(E: TZSEngine; Slot: LongInt; AllModes: Boolean = False);
begin
  Header(E, Slot, 'ZitroStats Custom Leaderboards - !topby Help', LINE_W);
  Out(E, Slot, 'Usage: !topby <metric1;metric2;...> [page]  (up to 5, separated by , ; or space)', CLR_HINT);
  Out(E, Slot, 'Sorted by the first metric, ties broken by the next ones.', CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  { the metrics of Climb, on a climb server (elsewhere they are all 0) }
  if E.ClimbOn then
    Out(E, Slot, '[Climb] climbpoints, climbmaps, climbrecords, climbruns (attempts), climbfinishes, climbtime', CLR_HEADER);
  if ClimbsOnly(E) then
  begin
    Out(E, Slot, '[Activity] spec (time as a spectator), achievements, badges', CLR_ACTIVITY);
    Footer(E, Slot, LINE_W);
    Out(E, Slot, 'Example: !topby climbmaps;climbrecords  or  !topby achievements 2', CLR_HINT);
    Exit;
  end;
  Out(E, Slot, '[Core & Rating] points, rating, tier, skill, kills, deaths, kdr, assists, selfkills, forced,', CLR_HEADER);
  Out(E, Slot, '  underfire, mmr, glicko, openskill, cover, covershot, favvictim, nemesis', CLR_HEADER);
  Out(E, Slot, '[Accuracy & Damage] shots, hits, acc, hs, hsacc, body, bodyacc, legs, legacc, dmg, dmgtaken,', CLR_COMBAT);
  Out(E, Slot, '  dmgratio, dmgkills, dmgdeaths', CLR_COMBAT);
  Out(E, Slot, '[Healing & Kits] healed, regen, healkits (kits that healed), kits (every kit picked up), medkits,',
    CLR_COMBAT);
  Out(E, Slot, '  nadekits, clusterkits, vestkits, berserkkits, predatorkits, flamerkits', CLR_COMBAT);
  Out(E, Slot, '[Distance & Timing] longkill, barretkill, avgdist, long100, barrettlong, ttk, bestttk, longestlife', CLR_SHOOTING);
  Out(E, Slot, '[Read from the server] collaterals, backkills, backdeaths, longesths, longestair (bullet flight),',
    CLR_SHOOTING);
  Out(E, Slot, '  accstand, acccrouch, accprone, accair (accuracy by how the shooter stood), longesthit,',
    CLR_SHOOTING);
  Out(E, Slot, '  hitdist (the hits'' distance), hitair, killair (how long the bullets of hits and kills flew)',
    CLR_SHOOTING);
  Out(E, Slot, '[Streaks & Feats] maxstreak, streak5, streak10, streak15, streak20, streak25, shutdowns,', CLR_FEATS);
  Out(E, Slot, '  finishers, firstblood, firstdmg, dom, revenge, posthumous',
    CLR_FEATS);
  Out(E, Slot, '[Movement] prone, camp, bink, airkills, heightkills, vestkills, spawnkills, spawndeaths, flytime', CLR_MATCHES);
  if AllModes or ObjectiveMode(E) or (E.Match.GameStyle = GS_PM) then
    Out(E, Slot, '[Flag carrier] grabs, drops, fkills, flagtime, killswithflag, juggles', CLR_OBJECTIVE);
  if AllModes or ObjectiveMode(E) then Out(E, Slot, '[Flag teamplay] flagassist, fdefense, escort', CLR_OBJECTIVE);
  if AllModes or CaptureStyle(E.Match.GameStyle) then
    Out(E, Slot, '[Captures] caps, returns, fastcap, fastcaps', CLR_OBJECTIVE);
  if AllModes or (E.Match.GameStyle = GS_HTF) then
    Out(E, Slot, '[Hold the Flag] htfpoints, htftime, htfteamtime, contested', CLR_OBJECTIVE);
  if AllModes or (E.Match.GameStyle = GS_PM) then
    Out(E, Slot, '[Pointmatch] pmscore', CLR_OBJECTIVE);
  if AllModes or (E.Match.GameStyle = GS_RM) then
    Out(E, Slot, '[Rambomatch] rambo, bowkills, bowtime', CLR_OBJECTIVE);
  Out(E, Slot, '[Matches] wins, losses, draws, winrate', CLR_SUBHEADER);
  if AllModes or E.Match.Survival then
    Out(E, Slot, '[Rounds] rwins, rlost, roundwr, roundratio, advrounds, advwins, roundfirstblood, laststand', CLR_SUBHEADER);
  if AllModes or (E.TeamGame and E.Match.Survival) then Out(E, Slot, '  clutches', CLR_SUBHEADER);
  if AllModes or E.TeamGame then
    Out(E, Slot, '[Teamplay] savior, avenger, comebacks, leaverlosses, balmoves, volunteered (the team balance)', CLR_SUBHEADER);
  Out(E, Slot, '[Activity] time, timealive, lifespan, timedead, spec, days, protect, pace, traveled, seasonpoints,', CLR_ACTIVITY);
  Out(E, Slot, '  achievements, badges', CLR_ACTIVITY);
  Out(E, Slot, '[Multi-Kills] double, triple, multi, multix2, serial, insane, multi57, gimme, masta, stopit,', CLR_TOP2);
  Out(E, Slot, '  mercy, cheater, explomulti', CLR_TOP2);
  Out(E, Slot, '[Weapons] socom deagle mp5 ak aug spas ruger m79 barrett minimi minigun knife saw law flamer bow', CLR_TOP1);
  Out(E, Slot, '  grenade = kills; add time/acc/hs/dmg: aktime, spasacc, barretths, lawdmg', CLR_TOP1);
  Out(E, Slot, '[Special] stabs, throws, knifehits, knifeacc, knifestreak, sawhits, sawtime, nades, nadehits,', CLR_TEAMPLAY);
  Out(E, Slot, '  nadeacc, nadekills, cluster, clusterhits, m79shots, m79hits, m79acc, lawshots, lawhits, lawacc,', CLR_TEAMPLAY);
  Out(E, Slot, '  flamershots, flamerhits, flameracc, statgun = stationary gun hits, fists = punch hits', CLR_TEAMPLAY);
  if AllModes or (E.TeamGame and E.Match.FriendlyFire) then
    Out(E, Slot, '[Friendly fire] tk, tked, friendlyhits, friendlyhitsby, tkdmg, tkdmgrec', CLR_TEAMPLAY);
  Footer(E, Slot, LINE_W);
  Out(E, Slot, 'Example: !topby rating;kdr  or  !topby dmg,kills,acc 2', CLR_HINT);
  if not AllModes then Out(E, Slot, 'Metrics for every game mode: !topby help all', CLR_HINT);
  if E.Cfg.MinSamplePercent > 0 then
    Out(E, Slot, Format('A share or an average of too few (acc: %d shots, winrate: %d matches) is "-", listed last.',
      [Ceil(SampleNeed(E, SAMPLE_SHOTS)), Ceil(SampleNeed(E, SAMPLE_GAMES))]), CLR_HINT);
end;

procedure ListTopBy(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
const
  PER_PAGE = 15;
  { one metric: place 5, nick, tier, the metric, points 9, rating 9, K/D 8 and kills - 90 of LINE_W }
  NICK_W = 24;
  TIER_W = 16;
  METRIC_W = 14;
var
  Tokens, Heads, Needed: TStringArray;
  Asked: TMetricAsk;
  Ids, Rows: TIntArray;
  Widths: array[0..4] of LongInt;
  Needs: array[0..4] of Double;
  Short: array[0..4] of Boolean;
  k, f, n, Pages, First, Last, NameW, Me, Idx, j: LongInt;
  Title, Line, What: AnsiString;
  P: PPlayerProfile;
  Tmp: TPlayerProfile;
  Entries: TRankEntryArray;
  ShowTier, ShowPoints, ShowRating, ShowKD, ShowKills, Climb, ShowCPts, ShowCMaps, ShowCRecs: Boolean;
  A: TClimbAccount;
  { the ids of the climb metrics, looked up once a list (not twice an account and metric), and which of the metrics
    asked for are of Climb }
  ClimbPtsId, ClimbTimeId: LongInt;
  IsClimb: array[0..4] of Boolean;

  { the metrics of Climb (climbpoints .. climbtime, zs_engine_climb.inc) }
  function IsClimbMetric(Id: LongInt): Boolean;
  begin
    Result := (Id >= ClimbPtsId) and (Id <= ClimbTimeId);
  end;

  { the value a climb list sorts by: the points to a millionth, as the climb rankings compare them }
  function ClimbSortValue(Id: LongInt; const Pr: TPlayerProfile): Double;
  begin
    Result := PlayerMetricValue(E, Pr, Id);
    if Id = ClimbPtsId then
      Result := ClimbPointsKey(Result);
  end;

  { the cell of a metric: "-" for an account below its need (Short says the page has one) }
  function Cell(f: LongInt): AnsiString;
  begin
    if PlayerMetricShort(E, P^, Ids[f], Needs[f]) then
    begin
      Short[f] := True;
      Result := '-';
    end
    else
      Result := PlayerMetricText(E, Ids[f], PlayerMetricValue(E, P^, Ids[f]));
  end;

begin
  ClimbPtsId := PlayerMetricId('climbpoints');
  ClimbTimeId := PlayerMetricId('climbtime');
  Tokens := MetricTokens(Query, Page);
  Asked := Default(TMetricAsk);
  for k := 0 to High(Tokens) do
    TakeMetric(Asked, Tokens[k], PlayerMetricId(Tokens[k]));
  Ids := Asked.Ids;
  if Length(Ids) = 0 then
  begin
    Out(E, Slot, 'No valid metric given.', CLR_BAD);
    MetricNotes(E, Slot, Asked);
    TopByHelp(E, Slot);
    Exit;
  end;
  for f := 0 to High(Ids) do
    IsClimb[f] := IsClimbMetric(Ids[f]);
  { without Climb every climb metric is 0 - no list of zeros }
  for f := 0 to High(Ids) do
    if IsClimb[f] and not E.ClimbOn then
    begin
      Out(E, Slot, 'Climb metrics exist on a climb server only.', CLR_WARN);
      Exit;
    end;
  Climb := IsClimb[0];
  if not Climb and ClimbsOnly(E) then
  begin
    { what an account has there without a fight is listed as the metrics of Climb are }
    Climb := (Ids[0] = PlayerMetricId('achievements')) or (Ids[0] = PlayerMetricId('badges')) or
      (Ids[0] = PlayerMetricId('spec'));
    if not Climb then
    begin
      Out(E, Slot, 'This server counts climbing: !topby climbpoints, !climbtop.', CLR_HINT);
      Exit;
    end;
  end;

  { a share or an average of too few: "-", after every account ranked by it }
  for f := 0 to High(Ids) do
  begin
    Needs[f] := SampleNeed(E, PlayerMetricNeed(Ids[f], What));
    Short[f] := False;
  end;

  { the accounts of this server, and with SharedRankings of every server }
  Entries := RankingEntries(E);
  n := Length(Entries);
  { a list by a climb metric holds the climbers who have it, as !climbtop holds those with points - no rows of 0 }
  if Climb and (n > 0) then
  begin
    j := 0;
    for k := 0 to n - 1 do
    begin
      P := RankingView(E, Entries[k], Tmp);
      if (P <> nil) and (ClimbSortValue(Ids[0], P^) > 0) then
      begin
        Entries[j] := Entries[k];
        Inc(j);
      end;
    end;
    SetLength(Entries, j);
    n := j;
    if n = 0 then
    begin
      Out(E, Slot, BoolToStr(IsClimb[0], 'Nobody has climbed yet.', 'Nobody has any yet.'), CLR_HEADER);
      Exit;
    end;
  end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players yet.', CLR_HEADER);
    Exit;
  end;
  PrepareSort(n, Length(Ids));
  for k := 0 to n - 1 do
  begin
    P := RankingView(E, Entries[k], Tmp);
    for f := 0 to High(Ids) do
      if P = nil then
        SortKeys[k * SortCols + f] := -MaxDouble
      else if PlayerMetricShort(E, P^, Ids[f], Needs[f]) then
        SortKeys[k * SortCols + f] := -MaxDouble
      else if IsClimb[f] then
        SortKeys[k * SortCols + f] := SortValue(ClimbSortValue(Ids[f], P^), PlayerMetricAsc(Ids[f]))
      else
        SortKeys[k * SortCols + f] := SortValue(PlayerMetricValue(E, P^, Ids[f]), PlayerMetricAsc(Ids[f]));
    { a tie of a climb list goes by the climb records, then the lower account number - the order of the climb rankings
      - not by the points of combat }
    if Climb and (P <> nil) then
      SortTie[k] := E.ClimbAccountOf(P^.ID).Records * 1.0e9 - P^.ID
    else
      SortTie[k] := Entries[k].Points;
  end;
  Pages := PageCount(n, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Last := Min(n - 1, First + PER_PAGE - 1);
  Rows := BestRows(n, Last + 1);
  Me := ViewerIndex(E, Slot);
  Heads := nil;
  SetLength(Heads, Length(Ids));
  for f := 0 to High(Ids) do
    Heads[f] := PlayerMetricHeader(Ids[f]);
  Title := Format('%s [Page %d/%d]', [AllServers(E), Page, Pages]);
  Header(E, Slot, 'Top by ' + MetricTitle(Heads, LINE_W - 4 - Length('Top by ' + Title)) + Title, LINE_W);
  if Length(Ids) = 1 then
  begin
    { the fixed columns leave out whatever the list is already sorted by }
    ShowTier := Ids[0] <> PlayerMetricId('tier');
    ShowPoints := Ids[0] <> PlayerMetricId('points');
    ShowRating := Ids[0] <> PlayerMetricId('rating');
    ShowKD := Ids[0] <> PlayerMetricId('kdr');
    ShowKills := Ids[0] <> PlayerMetricId('kills');
    { next to a climb metric the columns of !climbtop, not those of combat }
    ShowCPts := Climb and (Ids[0] <> ClimbPtsId);
    ShowCMaps := Climb and (Ids[0] <> PlayerMetricId('climbmaps'));
    ShowCRecs := Climb and (Ids[0] <> PlayerMetricId('climbrecords'));
    if Climb then
    begin
      ShowTier := False;
      ShowPoints := False;
      ShowRating := False;
      ShowKD := False;
      ShowKills := False;
    end;
    Line := PadR('#', 5) + PadR('Nick', NICK_W);
    if ShowTier then
      Line := Line + PadR('Tier', TIER_W);
    Line := Line + PadR(PlayerMetricHeader(Ids[0]), METRIC_W);
    if ShowPoints then
      Line := Line + PadR('Points', 9);
    if ShowRating then
      Line := Line + PadR('Rating', 9);
    if ShowKD then
      Line := Line + PadR('K/D', 8);
    if ShowKills then
      Line := Line + 'Kills';
    if ShowCPts then
      Line := Line + PadR('ClimbPts', 10);
    if ShowCMaps then
      Line := Line + PadR('Maps', 8);
    if ShowCRecs then
      Line := Line + 'Records';
    Out(E, Slot, TrimRight(Line), CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for k := First to Last do
    begin
      Idx := Entries[Rows[k]].Idx;
      P := RankingView(E, Entries[Rows[k]], Tmp);
      if P = nil then
        Continue;
      Line := PadR(IntToStr(k + 1), 5) + PadR(Copy(P^.ActiveName, 1, NICK_W - 1), NICK_W);
      { the tier of the lists, as in !top (and as the metric tier sorts) }
      if ShowTier then
        Line := Line + PadR(Copy(EntryTier(E, Idx), 1, TIER_W - 1), TIER_W);
      Line := Line + PadR(Copy(Cell(0), 1, METRIC_W - 1), METRIC_W);
      if ShowPoints then
        Line := Line + PadR(Num(P^.Points), 9);
      if ShowRating then
        Line := Line + PadR(FloatStr(PerfRating(E, P^), 1), 9);
      if ShowKD then
        Line := Line + PadR(KD(P^.Kills, P^.Deaths), 8);
      if ShowKills then
        Line := Line + Num(P^.Kills);
      if Climb then
      begin
        A := E.ClimbAccountOf(P^.ID);
        if ShowCPts then
          Line := Line + PadR(FloatStr(A.Pure, 1), 10);
        if ShowCMaps then
          Line := Line + PadR(Num(A.Maps), 8);
        if ShowCRecs then
          Line := Line + Num(A.Records);
      end;
      Out(E, Slot, TrimRight(Line), RowColor(k + 1, (Idx >= 0) and (Idx = Me)));
    end;
  end
  else
  begin
    ColumnWidths(Length(Ids), NameW, Widths);
    Line := PadR('#', 5) + PadR('Nick', NameW);
    for f := 0 to High(Ids) do
      Line := Line + PadR(PlayerMetricHeader(Ids[f]), Widths[f]);
    Out(E, Slot, TrimRight(Line), CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for k := First to Last do
    begin
      Idx := Entries[Rows[k]].Idx;
      P := RankingView(E, Entries[Rows[k]], Tmp);
      if P = nil then
        Continue;
      Line := PadR(IntToStr(k + 1), 5) + PadR(Copy(P^.ActiveName, 1, NameW - 1), NameW);
      for f := 0 to High(Ids) do
        Line := Line + PadR(Copy(Cell(f), 1, Widths[f] - 1), Widths[f]);
      Out(E, Slot, TrimRight(Line), RowColor(k + 1, (Idx >= 0) and (Idx = Me)));
    end;
  end;
  Needed := nil;
  for f := 0 to High(Ids) do
    if Short[f] then
    begin
      PlayerMetricNeed(Ids[f], What);
      PushNeed(Needed, NeedItem(PlayerMetricHeader(Ids[f]), What, Max(1, Needs[f])));
    end;
  NeedNote(E, Slot, Needed);
  MetricNotes(E, Slot, Asked);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPBY, Asked.Words, Page, Pages);
end;

{ ---------------- skill ratings, seasons, periods ---------------- }

procedure ListTopSkill(E: TZSEngine; Slot, Page: LongInt);
const
  { place, nick, skill, games, points, K/D, kills: 80 of LINE_W }
  C: array[0..6] of LongInt = (5, 27, 11, 9, 10, 9, 9);
var
  F, L, Count, PerPage, Pages, First, r, Idx, Me, Games, Decimals: LongInt;
  P: PPlayerProfile;
begin
  { 7.9.0 (audit CMD-03): no fights are rated there }
  if ClimbRanking(E) then
  begin
    Out(E, Slot, 'No skill ranking on a climb server: !climbtop lists the climbers.', CLR_HINT);
    Exit;
  end;
  if E.RatingSystem = RS_ELO then
  begin
    Out(E, Slot, Format('The ranking uses points (RankingSystem = elo); this is the MMR list of %s modes.',
      [FamilyName(E.CurrentFamily)]), CLR_HINT);
    ListTopBy(E, Slot, 'mmr', Page);
    Exit;
  end;
  F := E.CurrentFamily;
  L := RANK_RATING_FFA + F;
  Count := E.DB.Ranks[L].Count;
  if Count = 0 then
  begin
    Out(E, Slot, Format('No rated %s matches yet.', [FamilyName(F)]), CLR_HEADER);
    Exit;
  end;
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage + 1;
  Me := ViewerIndex(E, Slot);
  Header(E, Slot, Format('Top %s %s [Page %d/%d] (Total: %d)', [SkillSystemName(E), FamilyName(F), Page, Pages, Count]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Skill', 'Games', 'Points', 'K/D', 'Kills'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for r := First to Min(Count, First + PerPage - 1) do
  begin
    Idx := E.DB.Ranks[L].At(r);
    if not E.DB.Valid(Idx) then
      Continue;
    P := E.DB.Profiles[Idx];
    Decimals := 0;
    case E.RatingSystem of
      RS_GLICKO2: Games := P^.Glicko[F].Games;
      RS_MMR: Games := P^.Mmr[F].Games;
      else
        begin
          Games := P^.OpenSkill[F].Games;
          Decimals := 1;
        end;
    end;
    Row(E, Slot, [IntToStr(r), Copy(P^.ActiveName, 1, C[1] - 1), FloatStr(SkillValue(E, P^, F), Decimals), Num(Games),
      Num(P^.Points), KD(P^.Kills, P^.Deaths), Num(P^.Kills)], C, RowColor(r, Idx = Me));
  end;
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPSKILL, '', Page, Pages);
end;

const
  CLIMB_BOARD_COLS: array[0..3] of LongInt = (8, 36, 18, 18);

{ the rows of a climb board (a season, a day, a week, a month): its order is ClimbBoardOf's; the viewer's row marked }
procedure ClimbBoardRows(E: TZSEngine; Slot: LongInt; const Entries: TClimbSeasonEntries; First, Last: LongInt);
var
  I, Me, MeId: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  if E.DB.Valid(Me) then
    MeId := E.DB.Profiles[Me]^.ID
  else
    MeId := 0;
  Row(E, Slot, ['#', 'Nick', 'Climb points', 'Map / mode results'], CLIMB_BOARD_COLS, CLR_SUBHEADER);
  for I := First to Last do
    Row(E, Slot, [IntToStr(I + 1), Entries[I].Name, FloatStr(Entries[I].Points, 1), IntToStr(Entries[I].Results)],
      CLIMB_BOARD_COLS, RowColor(I + 1, (MeId <> 0) and (Entries[I].Id = MeId)));
end;

{ 7.9.0 (audit CMD-15): the points as every other climb list writes them (FloatStr: a dot whatever the locale), a
  number that is no season said so, the pages and the own row as on the other lists }
procedure ListClimbSeason(E: TZSEngine; Slot, Id, Page: LongInt);
var Entries: TClimbSeasonEntries; I, Per, First, Pages: LongInt; Found: Boolean;
begin
  Entries := nil;
  if (Id=0) or (Id=E.DB.Server.SeasonId) then begin
    Id:=E.DB.Server.SeasonId; Entries:=E.ClimbSeasonBoard;
  end else begin
    Found := False;
    for I:=0 to High(E.DB.Seasons) do if E.DB.Seasons[I].Id=Id then begin Entries:=E.DB.Seasons[I].Climb; Found:=True; end;
    if not Found then begin Out(E,Slot,Format('No season %d: !seasons lists them.',[Id]),CLR_BAD); Exit end;
  end;
  if Id<=0 then begin Out(E,Slot,'No season is running.',CLR_HINT); Exit end;
  Per:=Max(5,E.Cfg.TopDisplayLinesCount); Pages:=PageCount(Length(Entries),Per);
  Page:=EnsureRange(Page,1,Pages); First:=(Page-1)*Per;
  Header(E,Slot,Format('Climb season %d [Page %d/%d]',[Id,Page,Pages]),LINE_W);
  if Length(Entries)=0 then Out(E,Slot,'No ranked climb times in this season.',CLR_HINT)
  else ClimbBoardRows(E,Slot,Entries,First,Min(High(Entries),First+Per-1));
  PageHint(E,Slot,Page,Pages,'players');
  Remember(E,Slot,QK_TOPSEASON,IntToStr(Id),Page,Pages);
end;

procedure SayNoClimbRuns(E: TZSEngine; Slot: LongInt; const Title: AnsiString);
begin
  Out(E, Slot, Format('No approved climb run %s yet: !mapday has the best times of the day, !recent the last bests.',
    [LowerCase(Title)]), CLR_HEADER);
end;

{ 7.9.0 (audit CMD-05): !topday, !topweek and !topmonth on a climb server that does not count combat (its periods
  hold no fights): the climbers of the day, the week (from Monday) or the month - the points of their approved runs
  since its start on the maps that give points, counted as a season's }
procedure ListClimbPeriod(E: TZSEngine; Slot: LongInt; const Which, Title: AnsiString; Since: TDateTime; Page: LongInt);
var
  Entries: TClimbSeasonEntries;
  Per, First, Pages: LongInt;
begin
  Entries := E.ClimbBoardSince(Since);
  if Length(Entries) = 0 then
  begin
    SayNoClimbRuns(E, Slot, Title);
    Exit;
  end;
  Per := Max(5, E.Cfg.TopDisplayLinesCount);
  Pages := PageCount(Length(Entries), Per);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * Per;
  Header(E, Slot, Format('Top Climbers %s [Page %d/%d] (%d players)', [Title, Page, Pages, Length(Entries)]), LINE_W);
  ClimbBoardRows(E, Slot, Entries, First, Min(High(Entries), First + Per - 1));
  Out(E, Slot, 'The points of the approved runs of the ' + Which + ', counted as !topseason counts a season.', CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPPERIOD, Which, Page, Pages);
end;

procedure SayNoSeason(E: TZSEngine; Slot: LongInt);
begin
  Out(E, Slot, 'No archived season with that number.', CLR_BAD);
  if Length(E.DB.Seasons) > 0 then
    Out(E, Slot, Format('Archived seasons: %d-%d', [E.DB.Seasons[0].Id, E.DB.Seasons[High(E.DB.Seasons)].Id]), CLR_HINT);
end;

procedure ListTopSeason(E: TZSEngine; Slot: LongInt; const Arg: AnsiString; Page: LongInt);
const
  { place, nick, season points, points, K/D, caps, wins, time: 90 of LINE_W }
  C: array[0..7] of LongInt = (5, 27, 10, 10, 9, 9, 9, 11);
var
  Id, k, S, Count, PerPage, Pages, First, r, Idx, Me, MeId: LongInt;
  P: PPlayerProfile;
  SE: ^TSeasonEntry;
  Category: AnsiString;
begin
  PerPage := Max(5, E.Cfg.TopDisplayLinesCount);
  Id := StrToIntDef(Trim(Arg), 0);
  { 7.9.0 (audit CMD-08, CMD-15): a number below 0 is no season; the number of the running season is that season,
    as !seasons lists it ("1*") }
  if Id < 0 then
  begin
    Out(E, Slot, 'Usage: !topseason [season id]   (!seasons lists them)', CLR_WARN);
    Exit;
  end;
  if E.ClimbOn then begin ListClimbSeason(E,Slot,Id,Page); Exit end;
  if Id = E.DB.Server.SeasonId then
    Id := 0;
  if Id > 0 then
  begin
    S := -1;
    for k := 0 to High(E.DB.Seasons) do
      if E.DB.Seasons[k].Id = Id then
        S := k;
    if S < 0 then
    begin
      SayNoSeason(E, Slot);
      Exit;
    end;
    Count := Length(E.DB.Seasons[S].Entries);
    Pages := PageCount(Count, PerPage);
    Page := EnsureRange(Page, 1, Pages);
    First := (Page - 1) * PerPage;
    { the entries of an archived season keep the account number: the viewer's own row is marked }
    Me := ViewerIndex(E, Slot);
    if E.DB.Valid(Me) then
      MeId := E.DB.Profiles[Me]^.ID
    else
      MeId := 0;
    Header(E, Slot, Format('Season %d  %s - %s [Page %d/%d]', [Id, FormatDateTime('yyyy-mm-dd', E.DB.Seasons[S].StartDate),
      FormatDateTime('yyyy-mm-dd', E.DB.Seasons[S].EndDate), Page, Pages]), LINE_W);
    if Count = 0 then
      Out(E, Slot, 'Nobody played in this season.', CLR_HINT)
    else
    begin
      Row(E, Slot, ['#', 'Nick', 'Season', 'Points', 'K/D', 'Caps', 'Wins', 'Time'], C, CLR_SUBHEADER);
      Rule(E, Slot, LINE_W);
    end;
    for k := First to Min(Count - 1, First + PerPage - 1) do
    begin
      SE := @E.DB.Seasons[S].Entries[k];
      Row(E, Slot, [IntToStr(SE^.Place), Copy(SE^.Name, 1, C[1] - 1), SignedShort(SE^.SeasonPoints), Num(SE^.Points),
        KD(SE^.Kills, SE^.Deaths), Num(SE^.Caps), Num(SE^.Wins), FormatDurationShort(SE^.TimePlayed)], C,
        RowColor(SE^.Place, (MeId <> 0) and (SE^.ProfileId = MeId)));
    end;
    PageHint(E, Slot, Page, Pages, 'players');
    Remember(E, Slot, QK_TOPSEASON, IntToStr(Id), Page, Pages);
    Exit;
  end;

  if E.DB.Server.SeasonId <= 0 then
  begin
    Out(E, Slot, 'No season is running on this server.', CLR_WARN);
    Exit;
  end;
  Count := E.DB.Ranks[RANK_SEASON].Count;
  Pages := PageCount(Count, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage + 1;
  Me := ViewerIndex(E, Slot);
  Header(E, Slot, Format('Season %d - ends %s [Page %d/%d]', [E.DB.Server.SeasonId, FormatDateTime('yyyy-mm-dd', E.DB.Server.SeasonEnd),
    Page, Pages]), LINE_W);
  if Count = 0 then
    Out(E, Slot, 'Nobody has played in this season yet.', CLR_HINT)
  else
  begin
    Category := BoolToStr(CaptureStyle(E.Match.GameStyle), 'Caps', 'Kills');
    Row(E, Slot, ['#', 'Nick', 'Season', 'Points', 'K/D', Category, 'Wins', 'Time'], C, CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
    for r := First to Min(Count, First + PerPage - 1) do
    begin
      Idx := E.DB.Ranks[RANK_SEASON].At(r);
      if not E.DB.Valid(Idx) then
        Continue;
      P := E.DB.Profiles[Idx];
      if CaptureStyle(E.Match.GameStyle) then Category := Num(P^.SeasonCaps)
      else Category := Num(P^.SeasonKills);
      Row(E, Slot, [IntToStr(r), Copy(P^.ActiveName, 1, C[1] - 1), SignedShort(P^.SeasonPoints), Num(P^.Points),
        KD(P^.SeasonKills, P^.SeasonDeaths), Category, Num(P^.SeasonWins), FormatDurationShort(P^.SeasonTime)], C,
        RowColor(r, Idx = Me));
    end;
  end;
  if Length(E.DB.Seasons) > 0 then
    Out(E, Slot, Format('Past seasons: !topseason <%d-%d>', [E.DB.Seasons[0].Id, E.DB.Seasons[High(E.DB.Seasons)].Id]), CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPSEASON, '', Page, Pages);
end;

{ every season, newest first, so the number for !topseason can be looked up, with the podium: the
  final one of an archived season, the current standings of the running one }
procedure ListSeasons(E: TZSEngine; Slot, Page: LongInt);
const
  PER_PAGE = 10;
  { id, from, to and the three places: 96 of LINE_W }
  C: array[0..5] of LongInt = (6, 12, 12, 22, 22, 22);
var
  Count, Pages, First, Shown, k, Pos, Place, Idx: LongInt;
  Podium: array[1..3] of AnsiString;
  Live: TClimbSeasonEntries;

  procedure SeasonLine(const Id: AnsiString; StartT, EndT: Double; Color: LongInt);
  begin
    Row(E, Slot, [Id, DateText(StartT, 'yyyy-mm-dd'), DateText(EndT, 'yyyy-mm-dd'), Copy(Podium[1], 1, C[3] - 1),
      Copy(Podium[2], 1, C[4] - 1), Copy(Podium[3], 1, C[5] - 1)], C, Color);
  end;

begin
  Count := Length(E.DB.Seasons);
  if E.DB.Server.SeasonId > 0 then
    Inc(Count);
  if Count = 0 then
  begin
    Out(E, Slot, 'No seasons yet ([Seasons] Enabled starts them).', CLR_WARN);
    Exit;
  end;
  Pages := PageCount(Count, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Header(E, Slot, Format('Seasons [Page %d/%d]', [Page, Pages]), LINE_W);
  Row(E, Slot, ['ID', 'From', 'To', '1st place', '2nd place', '3rd place'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Pos := 0;
  Shown := 0;
  if E.DB.Server.SeasonId > 0 then
  begin
    if (Pos >= First) and (Shown < PER_PAGE) then
    begin
      { 7.7.0: a climb server's podium is the one of its climb season (!topseason shows it in detail) }
      if E.ClimbOn then
        Live := E.ClimbSeasonBoard;
      for Place := 1 to 3 do
      begin
        Podium[Place] := '-';
        if E.ClimbOn then
        begin
          if Place <= Length(Live) then
            Podium[Place] := Live[Place - 1].Name;
        end
        else if Place <= E.DB.Ranks[RANK_SEASON].Count then
        begin
          Idx := E.DB.Ranks[RANK_SEASON].At(Place);
          if E.DB.Valid(Idx) then
            Podium[Place] := E.DB.Profiles[Idx]^.ActiveName;
        end;
      end;
      SeasonLine(IntToStr(E.DB.Server.SeasonId) + '*', E.DB.Server.SeasonStart, E.DB.Server.SeasonEnd, CLR_YOU);
      Inc(Shown);
    end;
    Inc(Pos);
  end;
  for k := High(E.DB.Seasons) downto 0 do
  begin
    if (Pos >= First) and (Shown < PER_PAGE) then
    begin
      for Place := 1 to 3 do
        if E.ClimbOn and (Length(E.DB.Seasons[k].Climb) > 0) then
        begin
          { 7.7.0: the climb board the season kept, as !topseason <ID> shows it (a season from before the
            climb keeps its combat podium) }
          if Place <= Length(E.DB.Seasons[k].Climb) then
            Podium[Place] := E.DB.Seasons[k].Climb[Place - 1].Name
          else
            Podium[Place] := '-';
        end
        else if Place <= Length(E.DB.Seasons[k].Entries) then
          Podium[Place] := E.DB.Seasons[k].Entries[Place - 1].Name
        else
          Podium[Place] := '-';
      SeasonLine(IntToStr(E.DB.Seasons[k].Id), E.DB.Seasons[k].StartDate, E.DB.Seasons[k].EndDate, RowColor(Pos + 1, False));
      Inc(Shown);
    end;
    Inc(Pos);
  end;
  Out(E, Slot, '* = running now, current standings.  One season in detail: !topseason <ID>', CLR_HINT);
  PageHint(E, Slot, Page, Pages, 'seasons');
  Remember(E, Slot, QK_SEASONS, '', Page, Pages);
end;

{ ---------------- the day, the week, the month and the season, also by metrics ---------------- }

type
  { what an account has of a day, a week, a month or a season: the points won or lost (on a climb server the climb
    points), the counters and the seconds played (climb: the time of the runs) }
  TPeriodRow = record
    Name: AnsiString;
    Mine: Boolean;
    Points, Seconds: Double;
    Kills, Deaths, HS, Caps, Wins: LongInt;
    Maps, Runs, Records: LongInt;
    Total: LongInt;          { a season: the points of the account, next to those of the season }
  end;
  TPeriodRows = array of TPeriodRow;

  { what a list of a period is sorted by, in the order the help names them }
  TPeriodMetric = (pmPoints, pmKills, pmDeaths, pmKD, pmHS, pmCaps, pmWins, pmMaps, pmRuns, pmRecords, pmTime, pmPace);
  TPeriodMetrics = set of TPeriodMetric;

  { !topdayby, !topweekby, !topmonthby, !topseasonby as they were typed }
  TPeriodAsk = record
    Which: AnsiString;       { day, week, month or season }
    Climb: Boolean;          { the climbers by their approved runs, as the plain list has them; else the fights }
    Season: LongInt;         { the number of an archived season, 0 = the one that runs }
    Place: LongInt;          { its place in DB.Seasons, -1 = the one that runs, -2 = there is none }
    Asked: TMetricAsk;
    Metrics: array of TPeriodMetric;   { those of Asked }
    LeftOut: AnsiString;     { metrics this list does not have, each with the reason }
  end;

const
  PERIOD_CLIMB = [pmPoints, pmMaps, pmRuns, pmRecords, pmTime];
  PERIOD_FIGHTS = [pmPoints..pmWins, pmTime, pmPace];
  { the kills an hour of less play than this say nothing yet (SampleNeed scales it like the others) }
  SAMPLE_PERIOD_SECONDS = 600;

  { Like: the metric of !topby whose names a metric takes, all of them, in a list of fights and (ClimbLike) in one of
    climb runs; More: names of its own; Help: how the short help shows it, for either list. A finish of a climb map is a
    capture, so caps are the finishes there; climbruns are the attempts, which no period keeps }
  PERIOD_METRICS: array[TPeriodMetric] of record
    Like, ClimbLike, More, Header, Help, ClimbHelp: AnsiString;
  end = (
    (Like: 'points'; ClimbLike: 'climbpoints'; More: ''; Header: 'Points'; Help: 'points'; ClimbHelp: 'points'),
    (Like: 'kills'; ClimbLike: ''; More: ''; Header: 'Kills'; Help: 'kills'; ClimbHelp: ''),
    (Like: 'deaths'; ClimbLike: ''; More: ''; Header: 'Deaths'; Help: 'deaths'; ClimbHelp: ''),
    (Like: 'kdr'; ClimbLike: ''; More: ''; Header: 'K/D'; Help: 'kdr'; ClimbHelp: ''),
    (Like: 'hs'; ClimbLike: ''; More: ''; Header: 'HS'; Help: 'hs (headshot kills)'; ClimbHelp: ''),
    (Like: 'caps'; ClimbLike: ''; More: ''; Header: 'Caps'; Help: 'caps (flags)'; ClimbHelp: ''),
    (Like: 'wins'; ClimbLike: ''; More: ''; Header: 'Wins'; Help: 'wins'; ClimbHelp: ''),
    (Like: ''; ClimbLike: 'climbmaps'; More: ' maps map results '; Header: 'Maps'; Help: '';
      ClimbHelp: 'maps (finished, each mode counts)'),
    (Like: ''; ClimbLike: 'climbfinishes caps'; More: ' runs run finishes '; Header: 'Finishes'; Help: '';
      ClimbHelp: 'finishes (approved)'),
    (Like: ''; ClimbLike: 'climbrecords'; More: ' records record wr '; Header: 'Records'; Help: '';
      ClimbHelp: 'records (runs that set one)'),
    (Like: 'time'; ClimbLike: 'climbtime'; More: ''; Header: 'Time'; Help: 'time (played)'; ClimbHelp: 'time (of the runs)'),
    (Like: 'pace'; ClimbLike: ''; More: ''; Header: 'Kills/h'; Help: 'pace (kills an hour)'; ClimbHelp: ''));

{ the day, the week (from Monday) or the month that runs: its counters in an account (PERIOD_*), the key they have while
  they are of now, its name in a title and its start }
procedure PeriodNow(const Which: AnsiString; out PI, Key: LongInt; out Title: AnsiString; out Since: TDateTime);
var
  Dow: LongInt;
  Y, M, D: Word;
begin
  if Which = 'day' then
  begin
    PI := PERIOD_DAY;
    Key := DayKey(Now);
    Title := 'Today';
    Since := Trunc(Now);
  end
  else if Which = 'week' then
  begin
    PI := PERIOD_WEEK;
    Key := WeekKey(Now);
    Title := 'This Week';
    Dow := DayOfWeek(Now); { 1 = Sunday }
    if Dow = 1 then Dow := 7 else Dec(Dow);
    Since := Trunc(Now) - (Dow - 1);
  end
  else
  begin
    PI := PERIOD_MONTH;
    Key := MonthKey(Now);
    Title := 'This Month';
    DecodeDate(Now, Y, M, D);
    Since := EncodeDate(Y, M, 1);
  end;
end;

{ who has something of the day, the week or the month: the accounts of this server, and with SharedRankings of every
  server - their period is kept with the name, so the view is built once }
function PeriodRows(E: TZSEngine; Slot, PI, Key: LongInt): TPeriodRows;
var
  Entries: TRankEntryArray;
  P: PPlayerProfile;
  Tmp: TPlayerProfile;
  PS: ^TPeriodStats;
  k, n, Me: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  Entries := RankingEntries(E);
  Result := nil;
  SetLength(Result, Length(Entries));
  n := 0;
  for k := 0 to High(Entries) do
  begin
    P := RankingView(E, Entries[k], Tmp);
    if P = nil then
      Continue;
    PS := @P^.Period[PI];
    { a period only counts while its key is the current day, week or month }
    if (PS^.Key <> Key) or (PS^.Kills + PS^.Deaths + PS^.Caps + PS^.Wins <= 0) then
      Continue;
    Result[n].Name := P^.ActiveName;
    Result[n].Mine := (Entries[k].Idx >= 0) and (Entries[k].Idx = Me);
    Result[n].Points := PS^.PointsDelta;
    Result[n].Kills := PS^.Kills;
    Result[n].Deaths := PS^.Deaths;
    Result[n].HS := PS^.Headshots;
    Result[n].Caps := PS^.Caps;
    Result[n].Wins := PS^.Wins;
    Result[n].Seconds := PS^.TimePlayed;
    Inc(n);
  end;
  SetLength(Result, n);
end;

{ kills an hour of play }
function PeriodPace(const R: TPeriodRow): Double;
begin
  Result := SafeDivD(R.Kills * 3600.0, R.Seconds);
end;

function AnyCaps(const Rows: TPeriodRows): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to High(Rows) do
    if Rows[k].Caps > 0 then
      Exit(True);
end;

procedure ListTopPeriod(E: TZSEngine; Slot: LongInt; const Which: AnsiString; Page: LongInt);
const
  PER_PAGE = 15;
  { place, nick, points, kills, deaths, K/D, HS, caps, wins, time: 95 of LINE_W }
  C: array[0..9] of LongInt = (5, 24, 9, 8, 8, 8, 8, 7, 7, 11);
var
  PI, Key, k, n, Pages, First: LongInt;
  Title, Activity: AnsiString;
  Since: TDateTime;
  ShowCaps: Boolean;
  Order: TIntArray;
  Rows: TPeriodRows;
  R: ^TPeriodRow;
begin
  PeriodNow(Which, PI, Key, Title, Since);
  if ClimbRanking(E) then
  begin
    ListClimbPeriod(E, Slot, Which, Title, Since, Page);
    Exit;
  end;
  Rows := PeriodRows(E, Slot, PI, Key);
  n := Length(Rows);
  if n = 0 then
  begin
    Out(E, Slot, Format('Nobody has played %s yet.', [LowerCase(Title)]), CLR_HEADER);
    Exit;
  end;
  ShowCaps := CaptureStyle(E.Match.GameStyle) or AnyCaps(Rows);
  PrepareSort(n, 2);
  for k := 0 to n - 1 do
  begin
    SortKeys[k * 2] := Rows[k].Points;
    SortKeys[k * 2 + 1] := Rows[k].Kills;
    SortTie[k] := -Rows[k].Deaths;
  end;
  Pages := PageCount(n, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Order := BestRows(n, Min(n, First + PER_PAGE));
  Header(E, Slot, Format('Top %s%s [Page %d/%d] (%d players)', [Title, AllServers(E), Page, Pages, n]), LINE_W);
  Row(E, Slot, ['#', 'Nick', 'Points', 'Kills', 'Deaths', 'K/D', 'HS', BoolToStr(ShowCaps, 'Caps', 'K/h'), 'Wins', 'Time'], C, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  for k := First to Min(n - 1, First + PER_PAGE - 1) do
  begin
    R := @Rows[Order[k]];
    if ShowCaps then Activity := Num(R^.Caps)
    else if R^.Seconds > 0 then Activity := Num(Round(PeriodPace(R^)))
    else Activity := '-';
    Row(E, Slot, [IntToStr(k + 1), Copy(R^.Name, 1, C[1] - 1), SignedShort(Round(R^.Points)), Num(R^.Kills), Num(R^.Deaths),
      KD(R^.Kills, R^.Deaths), Num(R^.HS), Activity, Num(R^.Wins), FormatDurationShort(Round(R^.Seconds))], C,
      RowColor(k + 1, R^.Mine));
  end;
  PageHint(E, Slot, Page, Pages, 'players');
  Remember(E, Slot, QK_TOPPERIOD, Which, Page, Pages);
end;

{ the metrics a list of a period has: a season keeps no headshots, an archived climb season the points and the results
  only (TSeasonEntry, TClimbSeasonEntry) }
function PeriodAllowed(const A: TPeriodAsk): TPeriodMetrics;
begin
  if not A.Climb then
  begin
    Result := PERIOD_FIGHTS;
    if A.Which = 'season' then
      Exclude(Result, pmHS);
  end
  else if A.Season > 0 then
    Result := [pmPoints, pmMaps]
  else
    Result := PERIOD_CLIMB;
end;

{ the metric a word names, by the names it has in !topby, True when the list has it; else Why says why not, '' for a
  word that is no metric }
function PeriodMetricOf(const A: TPeriodAsk; const Token: AnsiString; out M: TPeriodMetric; out Why: AnsiString): Boolean;
var
  Id: LongInt;
  k: TPeriodMetric;
  Allowed: TPeriodMetrics;
  Pass: Boolean;

  { the word is one of the names !topby has for a metric of Likes }
  function Named(const Likes: AnsiString): Boolean;
  var
    L: TStringArray;
    i: LongInt;
  begin
    Result := False;
    if Id < 0 then
      Exit;
    L := SplitWords(Likes);
    for i := 0 to High(L) do
      if MetricIndex(PLAYER_METRICS, L[i]) = Id then
        Exit(True);
  end;

begin
  Result := False;
  Why := '';
  M := pmPoints;
  Id := MetricIndex(PLAYER_METRICS, Token);
  { the points of the season are its points }
  if (A.Which = 'season') and not A.Climb and Named('seasonpoints') then
    Exit(True);
  Allowed := PeriodAllowed(A);
  { the metrics of the list first, then the ones it does not have }
  for Pass := True downto False do
    for k := Low(TPeriodMetric) to High(TPeriodMetric) do
      if ((k in Allowed) = Pass) and (Named(PERIOD_METRICS[k].Like) or
         (A.Climb and Named(PERIOD_METRICS[k].ClimbLike)) or (Pos(' ' + Token + ' ', PERIOD_METRICS[k].More) > 0)) then
      begin
        M := k;
        Result := Pass;
        if Result then
          Exit;
        if A.Climb and (k in PERIOD_CLIMB) then
          Why := 'not kept of a past season'
        else if A.Climb then
          Why := 'this list counts climbing'
        else if k = pmHS then
          Why := 'not kept for a season'
        else
          Why := 'climb servers only';
        Exit;
      end;
  if not A.Climb and (Id >= MetricIndex(PLAYER_METRICS, 'climbpoints')) and
     (Id <= MetricIndex(PLAYER_METRICS, 'climbtime')) then
    Why := 'climb servers only'
  { a weapon counts by its whole name only: a typo of another metric is no weapon }
  else if PlayerMetricId(Token, True) >= 0 then
    Why := 'all time only: !topby';
end;

{ the words of a list of a period by metrics: for a season its number first (#3, or 3 before a metric), then up to five
  metrics and the page, separated as those of !topby }
function ReadPeriodAsk(E: TZSEngine; const Which, Query: AnsiString; var Page: LongInt): TPeriodAsk;
var
  Tokens: TStringArray;
  Number, Why: AnsiString;
  M: TPeriodMetric;
  k, First: LongInt;
begin
  Result := Default(TPeriodAsk);
  Result.Which := Which;
  Result.Place := -1;
  if Which = 'season' then
    Result.Climb := E.ClimbOn
  else
    Result.Climb := ClimbRanking(E);
  Tokens := MetricTokens(Query, Page);
  First := 0;
  if (Which = 'season') and (Length(Tokens) > 0) then
  begin
    Number := Tokens[0];
    if Number[1] = '#' then
      Delete(Number, 1, 1);
    if AllDigits(Number) then
    begin
      First := 1;
      Result.Season := StrToIntDef(Number, MaxInt);
      { the number of the running season is that season, as in !topseason }
      if Result.Season = E.DB.Server.SeasonId then
        Result.Season := 0;
      if Result.Season > 0 then
      begin
        Result.Place := -2;
        for k := 0 to High(E.DB.Seasons) do
          if E.DB.Seasons[k].Id = Result.Season then
            Result.Place := k;
      end;
    end;
  end;
  for k := First to High(Tokens) do
    if PeriodMetricOf(Result, Tokens[k], M, Why) then
      TakeMetric(Result.Asked, Tokens[k], Ord(M))
    else if Why <> '' then
      Result.LeftOut := Result.LeftOut + IfText(Result.LeftOut <> '', ', ') + Format('%s (%s)', [Tokens[k], Why])
    else
      TakeMetric(Result.Asked, Tokens[k], -1);
  SetLength(Result.Metrics, Length(Result.Asked.Ids));
  for k := 0 to High(Result.Metrics) do
    Result.Metrics[k] := TPeriodMetric(Result.Asked.Ids[k]);
end;

{ a text that names a metric of the list: only that costs a turn of the list limits }
function HasPeriodMetric(E: TZSEngine; const Which, Query: AnsiString): Boolean;
var
  Page: LongInt;
begin
  Page := 1;
  Result := Length(ReadPeriodAsk(E, Which, Query, Page).Metrics) > 0;
end;

{ numbers alone - a page, a season, also as #3 - and no metric: the plain list }
function OnlyNumbers(const Text: AnsiString): Boolean;
var
  W: TStringArray;
  k: LongInt;
begin
  W := SplitWords(StringReplace(Text, '#', '', [rfReplaceAll]));
  for k := 0 to High(W) do
    if not IsWholeNumber(W[k]) then
      Exit(False);
  Result := True;
end;

{ the short help of the list A asks for: its metrics - those of a past season when A names one - and an example }
procedure TopPeriodHelp(E: TZSEngine; Slot: LongInt; const A: TPeriodAsk);
const
  { the least of the two metrics of a list of fights that are a ratio or a rate }
  LEAST = 'kdr of fewer than %d kills+deaths and pace of less than %s are "-" and come last.';
var
  Items: TStringArray;
  M: TPeriodMetric;
  Cmd, Season, Example, Older: AnsiString;
begin
  Cmd := '!top' + A.Which + 'by';
  Season := IfText(A.Which = 'season', ' [#season]');
  if A.Which = 'day' then
    Header(E, Slot, Cmd + ' - the best of today by what you choose', LINE_W)
  else if A.Season > 0 then
    Header(E, Slot, Format('%s - the best of season %d by what you choose', [Cmd, A.Season]), LINE_W)
  else
    Header(E, Slot, Cmd + ' - the best of this ' + A.Which + ' by what you choose', LINE_W);
  Out(E, Slot, Format('Usage: %s%s <metric1;metric2;...> [page]  (up to 5, separated by , ; or space)', [Cmd, Season]),
    CLR_HINT);
  Out(E, Slot, 'Sorted by the first metric, ties by the next ones, then by the points.', CLR_SUBHEADER);
  Items := nil;
  for M := Low(TPeriodMetric) to High(TPeriodMetric) do
    { captures only where they are played for }
    if (M in PeriodAllowed(A)) and ((M <> pmCaps) or CaptureStyle(E.Match.GameStyle)) then
    begin
      SetLength(Items, Length(Items) + 1);
      if A.Climb then
        Items[High(Items)] := PERIOD_METRICS[M].ClimbHelp
      else
        Items[High(Items)] := PERIOD_METRICS[M].Help;
    end;
  WrapList(E, Slot, 'Metrics: ', Items, WHITE);
  if not A.Climb and (E.Cfg.MinSamplePercent > 0) then
    Out(E, Slot, Format(LEAST, [Ceil(SampleNeed(E, SAMPLE_EVENTS)),
      FormatDurationShort(Ceil(SampleNeed(E, SAMPLE_PERIOD_SECONDS)))]), CLR_HINT);
  if A.Climb then
  begin
    Example := 'finishes;time';
    Older := 'maps';
  end
  else
  begin
    Example := 'kdr;kills';
    Older := 'kills';
  end;
  if A.Which <> 'season' then
    Out(E, Slot, Format('Example: %s %s   the same: !top%s %s', [Cmd, Example, A.Which, Example]), CLR_HINT)
  else if Length(E.DB.Seasons) > 0 then
    Out(E, Slot, Format('Example: %s %s   a past season: %s #%d %s', [Cmd, Example, Cmd,
      E.DB.Seasons[High(E.DB.Seasons)].Id, Older]), CLR_HINT)
  else
    Out(E, Slot, Format('Example: %s %s', [Cmd, Example]), CLR_HINT);
end;

{ the players of the season that runs, in the order of !topseason (this server's: a season is not shared) }
function SeasonRows(E: TZSEngine; Slot: LongInt): TPeriodRows;
var
  r, n, Idx, Me: LongInt;
  P: PPlayerProfile;
begin
  Me := ViewerIndex(E, Slot);
  Result := nil;
  SetLength(Result, E.DB.Ranks[RANK_SEASON].Count);
  n := 0;
  for r := 1 to E.DB.Ranks[RANK_SEASON].Count do
  begin
    Idx := E.DB.Ranks[RANK_SEASON].At(r);
    if not E.DB.Valid(Idx) then
      Continue;
    P := E.DB.Profiles[Idx];
    Result[n].Name := P^.ActiveName;
    Result[n].Mine := Idx = Me;
    Result[n].Points := P^.SeasonPoints;
    Result[n].Total := P^.Points;
    Result[n].Kills := P^.SeasonKills;
    Result[n].Deaths := P^.SeasonDeaths;
    Result[n].Caps := P^.SeasonCaps;
    Result[n].Wins := P^.SeasonWins;
    Result[n].Seconds := P^.SeasonTime;
    Inc(n);
  end;
  SetLength(Result, n);
end;

{ the players a season kept when it ended }
function ArchiveRows(E: TZSEngine; Slot, Place: LongInt): TPeriodRows;
var
  k, Me, MeId: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  MeId := 0;
  if E.DB.Valid(Me) then
    MeId := E.DB.Profiles[Me]^.ID;
  Result := nil;
  SetLength(Result, Length(E.DB.Seasons[Place].Entries));
  for k := 0 to High(Result) do
    with E.DB.Seasons[Place].Entries[k] do
    begin
      Result[k].Name := Name;
      Result[k].Mine := (MeId <> 0) and (ProfileId = MeId);
      Result[k].Points := SeasonPoints;
      Result[k].Total := Points;
      Result[k].Kills := Kills;
      Result[k].Deaths := Deaths;
      Result[k].Caps := Caps;
      Result[k].Wins := Wins;
      Result[k].Seconds := TimePlayed;
    end;
end;

{ the climbers of a period: those of the approved runs since its start, or what a past season kept of them }
function ClimbRows(E: TZSEngine; Slot: LongInt; const A: TPeriodAsk; Since: TDateTime): TPeriodRows;
var
  T: TClimbTotals;
  k, Me, MeId: LongInt;
begin
  Me := ViewerIndex(E, Slot);
  MeId := 0;
  if E.DB.Valid(Me) then
    MeId := E.DB.Profiles[Me]^.ID;
  Result := nil;
  if A.Season > 0 then
  begin
    SetLength(Result, Length(E.DB.Seasons[A.Place].Climb));
    for k := 0 to High(Result) do
      with E.DB.Seasons[A.Place].Climb[k] do
      begin
        Result[k].Name := Name;
        Result[k].Mine := (MeId <> 0) and (Id = MeId);
        Result[k].Points := Points;
        Result[k].Maps := Results;
      end;
    Exit;
  end;
  T := E.ClimbTotalsSince(Since, A.Which = 'season');
  SetLength(Result, Length(T));
  for k := 0 to High(T) do
  begin
    Result[k].Name := T[k].Name;
    Result[k].Mine := (MeId <> 0) and (T[k].Id = MeId);
    Result[k].Points := T[k].Points;
    Result[k].Maps := T[k].Results;
    Result[k].Runs := T[k].Runs;
    Result[k].Records := T[k].Records;
    Result[k].Seconds := T[k].Ticks / TICKS_PER_SECOND;
  end;
end;

{ !topdayby, !topweekby, !topmonthby, !topseasonby: the columns of the plain list and one for every metric it has none
  for, sorted by the metrics, a tie by the points of the period and then the order of the plain list }
procedure ListPeriodBy(E: TZSEngine; Slot: LongInt; const Which, Query: AnsiString; Page: LongInt);
const
  { a column that is no metric: the points of the account in a season }
  COL_TOTAL = -1;
var
  A: TPeriodAsk;
  Asked: TPeriodMetrics;
  Rows: TPeriodRows;
  Order, Cols, Widths: TIntArray;
  Heads, Titles, Cells, Needed: TStringArray;
  Short: array[TPeriodMetric] of Boolean;
  k, c, n, PerPage, Pages, First, PI, Key: LongInt;
  M: TPeriodMetric;
  Title, Start, Tail, Period: AnsiString;
  Since: TDateTime;
  ShowCaps, Season: Boolean;
  R: ^TPeriodRow;

  function Value(const R: TPeriodRow; M: TPeriodMetric): Double;
  begin
    case M of
      pmKills: Result := R.Kills;
      pmDeaths: Result := R.Deaths;
      pmKD: Result := R.Kills / Max(1, R.Deaths);
      pmHS: Result := R.HS;
      pmCaps: Result := R.Caps;
      pmWins: Result := R.Wins;
      pmTime: Result := R.Seconds;
      pmPace: Result := PeriodPace(R);
      pmMaps: Result := R.Maps;
      pmRuns: Result := R.Runs;
      pmRecords: Result := R.Records;
      else Result := R.Points;
    end;
  end;

  { the least a ratio or a rate is made of before the list ranks it, and what an account has of it }
  function Need(M: TPeriodMetric): Double;
  begin
    case M of
      pmKD: Result := SampleNeed(E, SAMPLE_EVENTS);
      pmPace: Result := SampleNeed(E, SAMPLE_PERIOD_SECONDS);
      else Result := 0;
    end;
  end;

  function TooFew(const R: TPeriodRow; M: TPeriodMetric): Boolean;
  begin
    case M of
      pmKD: Result := R.Kills + R.Deaths < Need(M);
      pmPace: Result := R.Seconds < Need(M);
      else Result := False;
    end;
  end;

  procedure Col(Id, Width: LongInt; const Head: AnsiString);
  begin
    SetLength(Cols, Length(Cols) + 1);
    SetLength(Widths, Length(Cols) + 2);
    SetLength(Heads, Length(Cols) + 2);
    Cols[High(Cols)] := Id;
    Widths[High(Widths)] := Width;
    Heads[High(Heads)] := Head;
  end;

  function Cell(const R: TPeriodRow; Id: LongInt): AnsiString;
  begin
    if Id = COL_TOTAL then
      Exit(Num(R.Total));
    M := TPeriodMetric(Id);
    if (M in Asked) and TooFew(R, M) then
    begin
      Short[M] := True;
      Exit('-');
    end;
    case M of
      pmPoints:
        if A.Climb then
          Result := FloatStr(R.Points, 1)
        else
          Result := SignedShort(Round(R.Points));
      pmKD: Result := KD(R.Kills, R.Deaths);
      pmTime: Result := FormatDurationShort(Round(R.Seconds));
      pmPace:
        { by the pace with a decimal, as !topby shows it; else the round number of !topday }
        if M in Asked then
          Result := FloatStr(PeriodPace(R), 1)
        else if R.Seconds > 0 then
          Result := Num(Round(PeriodPace(R)))
        else
          Result := '-';
      else Result := Num(Round(Value(R, M)));
    end;
  end;

  { the words the list did not take, the unknown ones as !topby names them }
  procedure Notes;
  begin
    if A.LeftOut <> '' then
      Out(E, Slot, Clip('[Note] Left out: ' + A.LeftOut, LINE_W), CLR_HINT);
    MetricNotes(E, Slot, A.Asked);
  end;

begin
  Season := Which = 'season';
  A := ReadPeriodAsk(E, Which, Query, Page);
  if A.Place = -2 then
  begin
    SayNoSeason(E, Slot);
    Exit;
  end;
  if Length(A.Metrics) = 0 then
  begin
    Out(E, Slot, 'No valid metric given.', CLR_BAD);
    Notes;
    TopPeriodHelp(E, Slot, A);
    Exit;
  end;
  if Season and (A.Season = 0) and (E.DB.Server.SeasonId <= 0) then
  begin
    Out(E, Slot, 'No season is running on this server.', CLR_WARN);
    Exit;
  end;

  { the rows and the words of the title: what it is about, and what follows the metrics }
  Tail := '';
  Period := '';
  if Season then
  begin
    k := A.Season;
    if k = 0 then
      k := E.DB.Server.SeasonId;
    Start := 'Season ' + IntToStr(k);
    if A.Climb then
    begin
      Start := 'Climb season ' + IntToStr(k);
      Rows := ClimbRows(E, Slot, A, E.DB.Server.SeasonStart);
    end
    else if A.Season > 0 then
    begin
      Rows := ArchiveRows(E, Slot, A.Place);
      Tail := '  ' + FormatDateTime('yyyy-mm-dd', E.DB.Seasons[A.Place].StartDate) + ' - ' +
        FormatDateTime('yyyy-mm-dd', E.DB.Seasons[A.Place].EndDate);
    end
    else
    begin
      Rows := SeasonRows(E, Slot);
      Tail := ' - ends ' + FormatDateTime('yyyy-mm-dd', E.DB.Server.SeasonEnd);
    end;
  end
  else
  begin
    PeriodNow(Which, PI, Key, Period, Since);
    if A.Climb then
    begin
      Start := 'Top Climbers ' + Period;
      Rows := ClimbRows(E, Slot, A, Since);
    end
    else
    begin
      Start := 'Top ' + Period + AllServers(E);
      Rows := PeriodRows(E, Slot, PI, Key);
    end;
  end;
  n := Length(Rows);
  if n = 0 then
  begin
    if Season and A.Climb then
      Out(E, Slot, 'No ranked climb times in this season.', CLR_HEADER)
    else if Season and (A.Season > 0) then
      Out(E, Slot, 'Nobody played in this season.', CLR_HEADER)
    else if Season then
      Out(E, Slot, 'Nobody has played in this season yet.', CLR_HEADER)
    else if A.Climb then
      SayNoClimbRuns(E, Slot, Period)
    else
      Out(E, Slot, Format('Nobody has played %s yet.', [LowerCase(Period)]), CLR_HEADER);
    Exit;
  end;

  Asked := [];
  Titles := nil;
  SetLength(Titles, Length(A.Metrics));
  PrepareSort(n, Length(A.Metrics));
  for c := 0 to High(A.Metrics) do
  begin
    M := A.Metrics[c];
    Include(Asked, M);
    Short[M] := False;
    Titles[c] := PERIOD_METRICS[M].Header;
    for k := 0 to n - 1 do
      if TooFew(Rows[k], M) then
        SortKeys[k * SortCols + c] := -MaxDouble
      else
        SortKeys[k * SortCols + c] := Value(Rows[k], M);
  end;
  for k := 0 to n - 1 do
    SortTie[k] := Rows[k].Points;
  { the rows of a page as the plain list has them }
  if Season or A.Climb then
    PerPage := Max(5, E.Cfg.TopDisplayLinesCount)
  else
    PerPage := 15;
  Pages := PageCount(n, PerPage);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PerPage;
  Order := BestRows(n, Min(n, First + PerPage));

  { the columns after the place (5) and the nick; with both captures and kills an hour the nick gives way: at most 99 }
  Cols := nil;
  Heads := ['#', 'Nick'];
  Widths := nil;
  SetLength(Widths, 2);
  Widths[0] := 5;
  Widths[1] := 24;
  if A.Climb then
  begin
    Widths[1] := 28;
    Col(Ord(pmPoints), 14, 'Climb points');
    Col(Ord(pmMaps), 20, 'Map / mode results');
    if A.Season = 0 then
    begin
      Col(Ord(pmRuns), 10, 'Finishes');
      Col(Ord(pmRecords), 10, 'Records');
      Col(Ord(pmTime), 11, 'Time');
    end;
  end
  else
  begin
    ShowCaps := Season or (pmCaps in Asked) or CaptureStyle(E.Match.GameStyle) or AnyCaps(Rows);
    if ShowCaps and (pmPace in Asked) then
      Widths[1] := 20;
    if Season then
    begin
      Col(Ord(pmPoints), 9, 'Season');
      Col(COL_TOTAL, 9, 'Points');
    end
    else
      Col(Ord(pmPoints), 9, 'Points');
    Col(Ord(pmKills), 8, 'Kills');
    Col(Ord(pmDeaths), 8, 'Deaths');
    Col(Ord(pmKD), 8, 'K/D');
    if not Season then
      Col(Ord(pmHS), 8, 'HS');
    if ShowCaps then
      Col(Ord(pmCaps), 7, 'Caps');
    if not ShowCaps or (pmPace in Asked) then
      Col(Ord(pmPace), 7, 'K/h');
    Col(Ord(pmWins), 7, 'Wins');
    Col(Ord(pmTime), 11, 'Time');
  end;

  Tail := Format('%s [Page %d/%d] (%d players)', [Tail, Page, Pages, n]);
  Title := Start + ' by ';
  Header(E, Slot, Title + MetricTitle(Titles, LINE_W - 4 - Length(Title + Tail), ', ') + Tail, LINE_W);
  Row(E, Slot, Heads, Widths, CLR_SUBHEADER);
  Rule(E, Slot, LINE_W);
  Cells := nil;
  SetLength(Cells, Length(Heads));
  for k := First to Min(n, First + PerPage) - 1 do
  begin
    R := @Rows[Order[k]];
    Cells[0] := IntToStr(k + 1);
    Cells[1] := Copy(R^.Name, 1, Widths[1] - 1);
    for c := 0 to High(Cols) do
      Cells[c + 2] := Cell(R^, Cols[c]);
    Row(E, Slot, Cells, Widths, RowColor(k + 1, R^.Mine));
  end;
  Needed := nil;
  for c := 0 to High(A.Metrics) do
    if Short[A.Metrics[c]] then
    begin
      if A.Metrics[c] = pmPace then
        Title := 'played'
      else
        Title := 'kills+deaths';
      PushNeed(Needed, NeedItem(PERIOD_METRICS[A.Metrics[c]].Header, Title, Need(A.Metrics[c])));
    end;
  NeedNote(E, Slot, Needed);
  if A.Climb and (A.Season = 0) then
    Out(E, Slot, Format('From the approved runs of the %s on the maps that give points; Records = runs that set one.',
      [Which]), CLR_HINT);
  Notes;
  PageHint(E, Slot, Page, Pages, 'players');
  if not Season then
    Remember(E, Slot, QK_TOPPERIODBY, Which + '|' + A.Asked.Words, Page, Pages)
  else if A.Season > 0 then
    Remember(E, Slot, QK_TOPSEASONBY, Format('#%d %s', [A.Season, A.Asked.Words]), Page, Pages)
  else
    Remember(E, Slot, QK_TOPSEASONBY, A.Asked.Words, Page, Pages);
end;

{ !topdayby, !topweekby, !topmonthby, !topseasonby, and !topday, !topweek, !topmonth, !topseason with a metric }
procedure CmdTopPeriodBy(E: TZSEngine; Slot: LongInt; const Which, Rest: AnsiString; Admin: Boolean);
var
  Page: LongInt;
begin
  Page := 1;
  if (Rest = '') or SameText(Rest, 'help') then
    TopPeriodHelp(E, Slot, ReadPeriodAsk(E, Which, '', Page))
  { a text without a metric gets the help without a turn of the list limits }
  else if not HasPeriodMetric(E, Which, Rest) or HeavyAllowed(E, Slot, Admin) then
    ListPeriodBy(E, Slot, Which, Rest, 1);
end;

{ the next page of one of them }
procedure PeriodByPage(E: TZSEngine; Slot: LongInt; const Query: AnsiString; Page: LongInt);
var
  p: LongInt;
begin
  p := Pos('|', Query);
  ListPeriodBy(E, Slot, Copy(Query, 1, p - 1), Copy(Query, p + 1, MaxInt), Page);
end;

{ ---------------- search ---------------- }

function AliasMatch(const Arr: TOtherDataArray; const Low: AnsiString; PrefixOnly: Boolean): Boolean;
var
  k, p: LongInt;
begin
  for k := 0 to High(Arr) do
  begin
    p := Pos(Low, LowerCase(OtherDataToString(Arr[k])));
    if (p = 1) or ((p > 1) and not PrefixOnly) then
      Exit(True);
  end;
  Result := False;
end;

{ Public: current names only. Admin: also former names, #id, the last IP (prefix), HWID and
  SteamID. The closest kind of match comes first (NameMatchRank): the whole name, then its
  beginning, the beginning of a word, any part; within a kind the one seen last first. One letter
  is enough - a nick can be one letter long. }
procedure ListSearch(E: TZSEngine; Slot: LongInt; const Phrase: AnsiString; Page: LongInt; AdminView: Boolean);
const
  PER_PAGE = 10;
  { what an admin finds by something other than the current name comes after every name }
  OTHER_MATCH = 5000;
  { place, nick, points, rank, last seen: 78 of LINE_W }
  CP: array[0..4] of LongInt = (5, 32, 12, 11, 18);
  { place, account, nick, points, rank, found by, last seen: 97 of LINE_W }
  CA: array[0..6] of LongInt = (5, 9, 29, 11, 10, 15, 18);
var
  Low, How, Shown, PtsHead, RankHead: AnsiString;
  Found, Rows, Rank: TIntArray;
  Why: TStringArray;
  k, n, Pages, First, Last, Idx, Me, R: LongInt;
  P: PPlayerProfile;
  { review U-01: the accounts of the page and their places on !climbtop }
  PageIds, PagePlaces: array[0..PER_PAGE - 1] of LongInt;
  Place: AnsiString;
begin
  Low := LowerCase(Trim(Phrase));
  if Low = '' then
  begin
    Out(E, Slot, 'Type a name or a part of it to search.', CLR_WARN);
    Exit;
  end;
  SetLength(Found, E.DB.ProfileCount);
  SetLength(Why, E.DB.ProfileCount);
  SetLength(Rank, E.DB.ProfileCount);
  n := 0;
  for k := 0 to E.DB.ProfileCount - 1 do
  begin
    if not E.DB.Valid(k) then
      Continue;
    P := E.DB.Profiles[k];
    How := '';
    R := NameMatchRank(P^.ActiveName, Low);
    if R >= 0 then
      How := 'name'
    else if AdminView then
    begin
      if (Low[1] = '#') and (StrToIntDef(Copy(Low, 2, MaxInt), -1) = P^.ID) then
        How := 'id'
      else if AliasMatch(P^.OtherNames, Low, False) then
        How := 'old name'
      else if StartsLower(P^.ActiveIP, Low) then
        How := 'last IP'
      else if ContainsLower(P^.ActiveHWID, Low) then
        How := 'HWID'
      else if ContainsLower(P^.ActiveSteam, Low) then
        How := 'SteamID';
    end;
    if How <> '' then
    begin
      Found[n] := k;
      Why[n] := How;
      if R >= 0 then
        Rank[n] := R
      else
        Rank[n] := OTHER_MATCH;
      Inc(n);
    end;
  end;
  if n = 0 then
  begin
    Out(E, Slot, 'No players found matching: ' + Clip(Phrase, LINE_W - 27), CLR_BAD);
    Exit;
  end;
  PrepareSort(n, 1);
  for k := 0 to n - 1 do
  begin
    SortKeys[k] := -(Rank[k] div 1000);
    SortTie[k] := E.DB.Profiles[Found[k]]^.LastPlayedTime;
  end;
  Pages := PageCount(n, PER_PAGE);
  Page := EnsureRange(Page, 1, Pages);
  First := (Page - 1) * PER_PAGE;
  Rows := BestRows(n, Min(n, First + PER_PAGE));
  Me := ViewerIndex(E, Slot);
  { a long text would push the title out of the frame }
  Shown := Copy(Trim(Phrase), 1, 40);
  { 7.9.0 (audit CMD-03): on a climb server that does not count combat the climb points (PURE) and the place on
    !climbtop }
  if ClimbRanking(E) then
  begin
    PtsHead := 'ClimbPts';
    RankHead := 'Place';
  end
  else
  begin
    PtsHead := 'Points';
    RankHead := 'Rank';
  end;
  if AdminView then
  begin
    Header(E, Slot, Format('Admin Search: "%s" (%d matches) [Page %d/%d]', [Shown, n, Page, Pages]), LINE_W);
    Row(E, Slot, ['#', 'ID', 'Nick', PtsHead, RankHead, 'Found by', 'Last seen'], CA, CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
  end
  else
  begin
    Header(E, Slot, Format('Search: "%s" (%d matches) [Page %d/%d]', [Shown, n, Page, Pages]), LINE_W);
    Row(E, Slot, ['#', 'Nick', PtsHead, RankHead, 'Last seen'], CP, CLR_SUBHEADER);
    Rule(E, Slot, LINE_W);
  end;
  Last := Min(n - 1, First + PER_PAGE - 1);
  { review U-01: the places of the page on !climbtop from one pass over the accounts, not one a row }
  if ClimbRanking(E) then
  begin
    for k := First to Last do
      PageIds[k - First] := E.DB.Profiles[Found[Rows[k]]]^.ID;
    ClimbPlaces(E, PageIds, Last - First + 1, PagePlaces);
  end;
  for k := First to Last do
  begin
    Idx := Found[Rows[k]];
    P := E.DB.Profiles[Idx];
    if not ClimbRanking(E) then
      Place := ListPlaceText(E, Idx)
    else if PagePlaces[k - First] > 0 then
      Place := IntToStr(PagePlaces[k - First])
    else
      Place := '-';
    { the points of the ranking whose place is shown next to them }
    if AdminView then
      Row(E, Slot, [IntToStr(k + 1), IntToStr(P^.ID), Copy(P^.ActiveName, 1, CA[2] - 1), ListPointsText(E, Idx),
        Place, Why[Rows[k]], DateText(P^.LastPlayedTime, 'dd.mm.yyyy hh:nn')], CA, RowColor(0, Idx = Me))
    else
      Row(E, Slot, [IntToStr(k + 1), Copy(P^.ActiveName, 1, CP[1] - 1), ListPointsText(E, Idx), Place,
        DateText(P^.LastPlayedTime, 'dd.mm.yyyy hh:nn')], CP, RowColor(0, Idx = Me));
  end;
  PageHint(E, Slot, Page, Pages, 'matches');
  if AdminView then
    Remember(E, Slot, QK_SEARCH_ADMIN, Phrase, Page, Pages)
  else
    Remember(E, Slot, QK_SEARCH, Phrase, Page, Pages);
end;
