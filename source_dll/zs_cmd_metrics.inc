{ zs_commands: the metrics of the lists - names, values, formats and sorting }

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
    { [Bridges]: counted only while the server is read directly }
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
    { [Climb] (zs_engine_climb_ranking.inc): the points of the times, the maps finished, the records held, the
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
  SAMPLE_DUELS = 10;
  SAMPLE_SECONDS = 3600;

{ the least of a count a list ranks (Need of the table, 0 = any), by [Commands] MinSamplePercent }
function SampleNeed(E: TZSEngine; Need: LongInt): Double;
begin
  Result := Need * E.Cfg.MinSamplePercent / 100.0;
end;

{ a row made of too few in an order by a share: last, whichever way the order goes; among them the ones with the most
  first }
procedure FewSortKeys(Row: LongInt; const Count: Double; Asc: Boolean);
begin
  if Asc then
    SetSortKeys(Row, MaxDouble, -Count, 0, True)
  else
    SetSortKeys(Row, -MaxDouble, Count, 0, False);
end;

{ under a list in such an order }
procedure FewNote(E: TZSEngine; Slot, Need: LongInt; const What: AnsiString);
begin
  if SampleNeed(E, Need) > 0 then
    Out(E, Slot, Format('Fewer than %d %s: listed last.', [Ceil(SampleNeed(E, Need)), What]), CLR_HINT);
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
