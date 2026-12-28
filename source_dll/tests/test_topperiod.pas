program test_topperiod;

{ The lists of a period by metrics - !topdayby, !topweekby, !topmonthby, !topseasonby, and !topday,
  !topweek, !topmonth, !topseason with a metric - on a server that counts fights and on a climb server:
  the order, the ties, the pages, a past season, the metrics a list does not have, the list limits, the
  players of the other servers (SharedRankings), and the plain lists as they were. The numbers are few
  and made up here, so every order can be worked out by hand. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, DateUtils, zs_types, zs_util, zs_config, zs_db, zs_engine, zs_commands, zs_climbrec, zs_climb,
  zs_shared;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt = 0;
  { the lines of the last command and the colour of each }
  Lines: TStringList;
  Colors: array of LongInt;

procedure Check(const Name: string; Ok: Boolean);
var
  k: LongInt;
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
    for k := 0 to Lines.Count - 1 do
      WriteLn('       > ', Lines[k]);
  end;
end;

procedure DeleteTree(const Dir: AnsiString);
var
  SR: TSearchRec;
  P: AnsiString;
begin
  if not DirectoryExists(Dir) then
    Exit;
  if FindFirst(IncludeTrailingPathDelimiter(Dir) + '*', faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Name = '.') or (SR.Name = '..') then
        Continue;
      P := IncludeTrailingPathDelimiter(Dir) + SR.Name;
      if (SR.Attr and faDirectory) <> 0 then
        DeleteTree(P)
      else
        DeleteFile(P);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  RemoveDir(Dir);
end;

procedure Push(Ev: TZSEvent);
begin
  Engine.PushEvent(Ev);
  Inc(Pushed);
end;

function WaitProcessed: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while Engine.Processed < Pushed do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(5);
  end;
  Sleep(150);
  Result := True;
end;

procedure MapAfter(const Name: AnsiString; Style: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := Style;
  Ev.I[1] := 10;
  Push(Ev);
end;

procedure Join(Slot: LongInt; const Name, Steam: AnsiString; Team: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := 'HW' + Name;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  Ev.I[0] := Team;
  Ev.I[1] := 1;
  Push(Ev);
end;

{ a command as the engine thread runs it; slot 0 is the server console (an admin without limits) }
procedure Run(Slot: LongInt; const Text: AnsiString);
var
  A: TZSAction;
begin
  while Engine.PopAction(A) do
    ;
  EnterCriticalSection(Engine.StateLock);
  try
    if Slot = 0 then
      ExecuteCommand(Engine, 0, SplitWords(Text), SRC_CONSOLE, True)
    else
      ExecuteCommand(Engine, Slot, SplitWords(Text), SRC_CHAT, False);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Lines.Clear;
  Colors := nil;
  while Engine.PopAction(A) do
    if (A.Kind in [ACT_WRITELN, ACT_CONSOLE]) and (A.Slot = Slot) then
    begin
      Lines.Add(A.Text);
      SetLength(Colors, Lines.Count);
      Colors[High(Colors)] := A.Color;
    end;
end;

function Has(const Part: AnsiString): Boolean;
begin
  Result := Pos(Part, Lines.Text) > 0;
end;

{ the nicks of the rows from the top, a space between them (the nicks of this test are one word each) }
function Order: AnsiString;
var
  k: LongInt;
  W: TStringArray;
begin
  Result := '';
  for k := 0 to Lines.Count - 1 do
    if (Lines[k] <> '') and (Lines[k][1] in ['1'..'9']) then
    begin
      W := SplitWords(Lines[k]);
      if Result <> '' then
        Result := Result + ' ';
      Result := Result + W[1];
    end;
end;

{ the order starts with these nicks }
function Starts(const Nicks: AnsiString): Boolean;
begin
  Result := Pos(Nicks + ' ', Order + ' ') = 1;
end;

function RowOf(const Nick: AnsiString): AnsiString;
var
  k: LongInt;
begin
  for k := 0 to Lines.Count - 1 do
    if (Lines[k] <> '') and (Lines[k][1] in ['1'..'9']) and (Pos(' ' + Nick + ' ', Lines[k]) > 0) then
      Exit(Lines[k]);
  Result := '';
end;

{ the cell of a row under a head of the table }
function Cell(const Nick, Head: AnsiString): AnsiString;
var
  k, p: LongInt;
  W: TStringArray;
begin
  Result := '?';
  for k := 0 to Lines.Count - 1 do
    if Pos('#    Nick', Lines[k]) = 1 then
    begin
      p := Pos(' ' + Head, Lines[k]);
      if p = 0 then
        Exit;
      W := SplitWords(Copy(RowOf(Nick), p + 1, MaxInt));
      if Length(W) > 0 then
        Result := W[0];
      { a time is two words }
      if (Head = 'Time') and (Length(W) > 1) then
        Result := Result + ' ' + W[1];
      Exit;
    end;
end;

{ every line fits, every frame is LINE_W wide, and no cell of a row reaches the next column }
function Fits: Boolean;
var
  k, p: LongInt;
  H: AnsiString;
begin
  Result := Lines.Count > 0;
  H := '';
  for k := 0 to Lines.Count - 1 do
  begin
    if (Length(Lines[k]) > LINE_W) or ((Copy(Lines[k], 1, 1) = '=') and (Length(Lines[k]) <> LINE_W)) then
      Exit(False);
    if Pos('#    Nick', Lines[k]) = 1 then
      H := Lines[k]
    else if (H <> '') and (Lines[k] <> '') and (Lines[k][1] in ['1'..'9']) then
      for p := 2 to Min(Length(H), Length(Lines[k])) do
        if (H[p] <> ' ') and (H[p - 1] = ' ') and (H[p - 2 + Ord(p = 2)] = ' ') and (Lines[k][p - 1] <> ' ') then
          Exit(False);
  end;
end;

{ another command gives the same answer, line by line }
function Same(Slot: LongInt; const A, B: AnsiString): Boolean;
var
  First: AnsiString;
begin
  Run(Slot, A);
  First := Lines.Text;
  Run(Slot, B);
  Result := (First <> '') and (First = Lines.Text);
end;

type
  TNumbers = record
    Name: AnsiString;
    Kills, Deaths, HS, Caps, Wins, Points, Seconds: LongInt;
  end;

const
  { K/D 3.00, 1.50, (5.00 of 12 only), 1.50; kills an hour 30, 60, (120 of 5 minutes only), 30 }
  DAY: array[0..3] of TNumbers = (
    (Name: 'Alice'; Kills: 30; Deaths: 10; HS: 5; Caps: 2; Wins: 1; Points: 50; Seconds: 3600),
    (Name: 'Bob'; Kills: 30; Deaths: 20; HS: 9; Caps: 0; Wins: 2; Points: 80; Seconds: 1800),
    (Name: 'Carl'; Kills: 10; Deaths: 2; HS: 1; Caps: 5; Wins: 0; Points: 10; Seconds: 300),
    (Name: 'Dave'; Kills: 60; Deaths: 40; HS: 0; Caps: 1; Wins: 0; Points: -5; Seconds: 7200));
  { K/D 5.00, 1.25, (5.00 of 6 only), 1.50 }
  SEASON: array[0..3] of TNumbers = (
    (Name: 'Alice'; Kills: 50; Deaths: 10; HS: 0; Caps: 3; Wins: 4; Points: 100; Seconds: 3600),
    (Name: 'Bob'; Kills: 50; Deaths: 40; HS: 0; Caps: 7; Wins: 1; Points: 90; Seconds: 7200),
    (Name: 'Carl'; Kills: 5; Deaths: 1; HS: 0; Caps: 7; Wins: 0; Points: 80; Seconds: 60),
    (Name: 'Dave'; Kills: 90; Deaths: 60; HS: 0; Caps: 0; Wins: 9; Points: 70; Seconds: 100000));
  { what season 2 kept when it ended, in the order it ended }
  PAST: array[0..6] of TNumbers = (
    (Name: 'Zed'; Kills: 10; Deaths: 10; HS: 0; Caps: 9; Wins: 1; Points: 300; Seconds: 7000),
    (Name: 'Yan'; Kills: 40; Deaths: 10; HS: 0; Caps: 1; Wins: 5; Points: 200; Seconds: 6000),
    (Name: 'Xen'; Kills: 40; Deaths: 40; HS: 0; Caps: 2; Wins: 3; Points: 100; Seconds: 5000),
    (Name: 'Alice'; Kills: 30; Deaths: 40; HS: 0; Caps: 3; Wins: 2; Points: 90; Seconds: 4000),
    (Name: 'Wim'; Kills: 29; Deaths: 40; HS: 0; Caps: 0; Wins: 0; Points: 80; Seconds: 3000),
    (Name: 'Vic'; Kills: 28; Deaths: 40; HS: 0; Caps: 0; Wins: 0; Points: 70; Seconds: 2000),
    (Name: 'Uwe'; Kills: 27; Deaths: 40; HS: 0; Caps: 0; Wins: 0; Points: 60; Seconds: 1000));

function Prof(const Name: AnsiString): PPlayerProfile;
var
  C: TIntArray;
begin
  C := Engine.DB.IndexesOfName(Name);
  if Length(C) = 0 then
    Result := Engine.DB.Profiles[Engine.DB.CreateProfile(Name, 'S77' + IntToStr(Engine.DB.ProfileCount), 'HW' + Name,
      '10.0.1.1', 1000)]
  else
    Result := Engine.DB.Profiles[C[0]];
end;

procedure PutPeriod(var S: TPeriodStats; Key: LongInt; const N: TNumbers);
begin
  S.Key := Key;
  S.Kills := N.Kills;
  S.Deaths := N.Deaths;
  S.Headshots := N.HS;
  S.Caps := N.Caps;
  S.Wins := N.Wins;
  S.PointsDelta := N.Points;
  S.TimePlayed := N.Seconds;
end;

procedure Fill;
var
  k: LongInt;
  P: PPlayerProfile;
  N: TNumbers;
  A: TSeasonArchive;
begin
  for k := 0 to High(DAY) do
  begin
    P := Prof(DAY[k].Name);
    PutPeriod(P^.Period[0], DayKey(Now), DAY[k]);
    PutPeriod(P^.Period[1], WeekKey(Now), DAY[k]);
    PutPeriod(P^.Period[2], MonthKey(Now), DAY[k]);
    P^.SeasonId := 4;
    P^.SeasonKills := SEASON[k].Kills;
    P^.SeasonDeaths := SEASON[k].Deaths;
    P^.SeasonCaps := SEASON[k].Caps;
    P^.SeasonWins := SEASON[k].Wins;
    P^.SeasonPoints := SEASON[k].Points;
    P^.SeasonTime := SEASON[k].Seconds;
  end;
  { Eve played this week, not today, and not in this season }
  N := DAY[0];
  N.Kills := 99;
  P := Prof('Eve');
  PutPeriod(P^.Period[0], DayKey(Now) - 1, N);
  PutPeriod(P^.Period[1], WeekKey(Now), N);
  { thirteen more of today, so there are two pages: 1..13 kills and 30 deaths each }
  for k := 1 to 13 do
  begin
    N := Default(TNumbers);
    N.Kills := k;
    N.Deaths := 30;
    N.Points := -10 - k;
    N.Seconds := 1200 + k;
    PutPeriod(Prof(Format('F%.2d', [k]))^.Period[0], DayKey(Now), N);
  end;
  Engine.DB.Server.SeasonId := 4;
  Engine.DB.Server.NextSeasonId := 5;
  Engine.DB.Server.SeasonStart := Trunc(Now) - 60;
  Engine.DB.Server.SeasonEnd := Trunc(Now) + 5;
  A := Default(TSeasonArchive);
  A.Id := 2;
  A.StartDate := EncodeDate(2026, 9, 1);
  A.EndDate := EncodeDate(2026, 10, 1);
  SetLength(A.Entries, Length(PAST));
  SetLength(A.Climb, 3);
  for k := 0 to High(PAST) do
  begin
    A.Entries[k].Place := k + 1;
    A.Entries[k].Name := PAST[k].Name;
    A.Entries[k].ProfileId := 900 + k;
    A.Entries[k].Points := 1500 - k;
    A.Entries[k].SeasonPoints := PAST[k].Points;
    A.Entries[k].Kills := PAST[k].Kills;
    A.Entries[k].Deaths := PAST[k].Deaths;
    A.Entries[k].Caps := PAST[k].Caps;
    A.Entries[k].Wins := PAST[k].Wins;
    A.Entries[k].TimePlayed := PAST[k].Seconds;
  end;
  A.Entries[3].ProfileId := Prof('Alice')^.ID;
  for k := 0 to 2 do
  begin
    A.Climb[k].Id := 900 + k;
    A.Climb[k].Name := PAST[k].Name;
    A.Climb[k].Points := 30.5 - k * 10;
    A.Climb[k].Results := 2 + (k * 2) mod 3;    { 2, 4, 3 }
  end;
  SetLength(Engine.DB.Seasons, 1);
  Engine.DB.Seasons[0] := A;
  Engine.DB.RebuildRanks;
end;

procedure TestFights;
begin
  { ---- the order and the ties ---- }
  Run(0, '/topdayby kills');
  Check('!topdayby kills: the most first, a tie by the points of the day (Bob +80, Alice +50)',
    Starts('Dave Bob Alice F13 F12 F11 Carl F10') and Has('Top Today by Kills [Page 1/2] (17 players)') and Fits);
  Check('... in the columns of !topday', Has('#    Nick') and (Cell('Bob', 'Points') = '+80') and (Cell('Bob', 'Kills') = '30') and
    (Cell('Bob', 'Deaths') = '20') and (Cell('Bob', 'K/D') = '1.50') and (Cell('Bob', 'HS') = '9') and
    (Cell('Bob', 'Caps') = '0') and (Cell('Bob', 'Wins') = '2') and (Cell('Bob', 'Time') = '30m 0s'));
  Check('... who did not play today is not there', not Has('Eve'));
  Run(0, '/topdayby kills;deaths');
  Check('!topdayby kills;deaths: a tie by the second metric before the points',
    Starts('Dave Bob Alice F13 F12 F11 F10 Carl') and Has('Top Today by Kills, Deaths [Page 1/2]') and Fits);
  Run(0, '/topdayby wins, hs kills');
  Check('... separated by commas and spaces as in !topby', Starts('Bob Alice Carl Dave') and
    Has('Top Today by Wins, HS, Kills [') and Fits);
  Run(0, '/topweekby kills');
  Check('!topweekby: Eve''s week', Starts('Eve Dave Bob Alice Carl') and Has('Top This Week by Kills [Page 1/1] (5 players)'));
  Run(0, '/topmonthby deaths');
  Check('!topmonthby: the month', (Order = 'Dave Bob Alice Carl') and Has('Top This Month by Deaths [Page 1/1] (4 players)'));

  { ---- a ratio and a rate of too little ---- }
  Run(0, '/topdayby kdr');
  Check('!topdayby kdr: a tie by the points (Bob, Dave), nobody of too few yet on the first page',
    Starts('Alice Bob Dave F13 F12') and not Has('Carl') and not Has('[Note]') and Fits);
  Run(0, '/zs_next');
  Check('... of fewer than 20 kills and deaths "-", last, with the note of !topby', (Order = 'F01 Carl') and
    (Cell('Carl', 'K/D') = '-') and Has('[Note] "-" = too few yet, listed last. Needed: K/D 20 kills+deaths'));
  Run(0, '/topdayby pace');
  Check('!topdayby pace: the kills an hour with a decimal beside the captures',
    Starts('Bob F13 F12 F11 Alice Dave F10') and (Cell('Bob', 'K/h') = '60.0') and (Cell('F13', 'K/h') = '38.6') and
    (Cell('Alice', 'Caps') = '2') and Has('by Kills/h [') and Fits);
  Run(0, '/topdayby pace 2');
  Check('... of less than 10 minutes "-", last', (Order = 'F01 Carl') and (Cell('Carl', 'K/h') = '-') and
    Has('Needed: Kills/h 10m 0s played'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MinSamplePercent := 0;
  LeaveCriticalSection(Engine.StateLock);
  Run(0, '/topdayby kdr;pace');
  Check('[Commands] MinSamplePercent = 0: nothing is too few', Starts('Carl Alice Bob') and
    (Cell('Carl', 'K/D') = '5.00') and (Cell('Carl', 'K/h') = '120.0') and not Has('[Note]'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MinSamplePercent := 100;
  LeaveCriticalSection(Engine.StateLock);

  { ---- the names of the metrics are those of !topby ---- }
  Check('the other names of !topby', Same(0, '/topdayby k;d;kd;headshots;w', '/topdayby kills;deaths;kdr;hs;wins') and
    Same(0, '/topdayby playtime;flags;kph', '/topdayby time;caps;pace') and Same(0, '/topdayby pts', '/topdayby points'));
  Run(0, '/topdayby points');
  Check('!topdayby points: the points of the day', Starts('Bob Alice Carl Dave F01'));
  Run(0, '/topdayby caps');
  Check('!topdayby caps', Starts('Carl Alice Dave Bob'));
  Run(0, '/topdayby time');
  Check('!topdayby time', Starts('Dave Alice Bob F13') and Has('by Time ['));
  Run(0, '/topdayby kills;deaths;kdr;hs;caps;wins;time');
  Check('at most five metrics, the title within its frame', Has('by Kills, Deaths, K/D, HS, Caps [') and not Has('Wins, Time') and
    Fits);

  { ---- !topday kills is !topdayby kills ---- }
  Check('!topday, !topweek, !topmonth and !topseason with a metric are the new commands',
    Same(0, '/topday kills', '/topdayby kills') and Same(0, '/topweek kdr', '/topweekby kdr') and
    Same(0, '/topmonth hs;kills', '/topmonthby hs;kills') and Same(0, '/topseason caps', '/topseasonby caps') and
    Same(0, '/topday kills 2', '/topdayby kills 2'));
  Run(0, '/topday 2');
  Check('!topday 2 stays the page', Has('Top Today [Page 2/2] (17 players)') and (Order = 'F12 F13'));
  Run(0, '/topday');
  Check('!topday alone stays the list by points', Has('Top Today [Page 1/2] (17 players)') and Starts('Bob Alice Carl Dave F01'));
  Run(0, '/topday 0');
  Check('!topday 0: the first page', Has('Top Today [Page 1/2]'));
  Run(0, '/topday 99999999999');
  Check('!topday with a page past every number: the last, as the other lists', Has('Top Today [Page 2/2]'));

  { ---- pages ---- }
  Run(0, '/topdayby kills;hs 2');
  Check('a number after the metrics is the page', Has('[Page 2/2]') and (Order = 'F02 F01') and Fits);
  Run(0, '/zs_prev');
  Check('/zs_prev: the first page of the same list', Has('Top Today by Kills, HS [Page 1/2]') and Starts('Dave Bob Alice'));
  Run(0, '/zs_page 2');
  Check('/zs_page 2', Has('Top Today by Kills, HS [Page 2/2]'));
  Run(0, '/zs_next');
  Check('/zs_next after the last page: the first one', Has('Top Today by Kills, HS [Page 1/2]'));

  { ---- words that are no metric here ---- }
  Run(0, '/topdayby');
  Check('!topdayby alone: the short help with the metrics of the server (no captures in deathmatch) and an example',
    Has('Usage: !topdayby <metric1;') and
    Has('Metrics: points, kills, deaths, kdr, hs (headshot kills), wins, time (played), pace (kills an hour)') and
    Has('Example: !topdayby kdr;kills') and (Lines.Count <= 7) and Fits);
  Check('... the same with help', Same(0, '/topdayby', '/topdayby help') and Same(0, '/topday help', '/topdayby'));
  Run(0, '/topdayby foo');
  Check('an unknown metric alone: named, then the help', Has('No valid metric given.') and Has('[Note] Unknown: foo') and
    Has('Usage: !topdayby'));
  Run(0, '/topdayby foo;kills;bar');
  Check('unknown metrics beside a known one: the list and the note of !topby', Starts('Dave Bob Alice') and
    Has('[Note] Ignored unknown metric(s): foo, bar'));
  Run(0, '/topdayby frags;kill;deaths;kd;hs;wins;time;fragi;foo 0');
  Check('each metric once, the ones after the fifth named, 0 is the first page', Starts('Dave Bob Alice') and
    Has('Top Today by Kills, Deaths, K/D, HS, Wins [Page 1/2]') and Has('[Note] Only 5 metrics: left out time') and
    Has('[Note] Ignored unknown metric(s): foo') and Fits);
  Run(0, '/zs_next');
  Check('... and the next page has them all', Has('Top Today by Kills, Deaths, K/D, HS, Wins [Page 2/2]') and
    not Has('[Note] Ignored') and Fits);
  Run(0, '/topdayby acc;finishes;kills');
  Check('a metric of !topby and one of climb servers: left out by name, with the reason', Starts('Dave Bob Alice') and
    Has('[Note] Left out: acc (all time only: !topby), finishes (climb servers only)') and Fits);

  { ---- the season that runs ---- }
  Run(0, '/topseasonby deaths');
  Check('!topseasonby deaths: the counters of the season', (Order = 'Dave Bob Alice Carl') and
    Has('Season 4 by Deaths - ends ') and (Cell('Dave', 'Deaths') = '60') and (Cell('Dave', 'Season') = '+70') and
    (Cell('Dave', 'Kills') = '90') and (Cell('Dave', 'Wins') = '9') and Fits);
  Run(0, '/topseasonby caps');
  Check('... a tie by the points of the season', Order = 'Bob Carl Alice Dave');
  Run(0, '/topseasonby caps;wins;kills');
  Check('... and by the next metrics', Order = 'Bob Carl Alice Dave');
  Run(0, '/topseasonby kdr');
  Check('!topseasonby kdr', (Order = 'Alice Dave Bob Carl') and (Cell('Carl', 'K/D') = '-') and
    Has('Needed: K/D 20 kills+deaths'));
  Run(0, '/topseasonby hs');
  Check('!topseasonby hs: a season keeps no headshots, said and not shown as 0', Has('No valid metric given.') and
    Has('[Note] Left out: hs (not kept for a season)') and Has('Usage: !topseasonby [#season]') and
    not Has('hs (headshot'));
  Run(0, '/topseasonby hs;wins');
  Check('... beside another metric the list goes by that one', (Order = 'Dave Alice Bob Carl') and
    Has('hs (not kept for a season)') and not Has(' HS '));

  { ---- a past season ---- }
  Run(0, '/topseasonby #2 kills');
  Check('!topseasonby #2 kills: what season 2 kept, a tie by its points', (Order = 'Yan Xen Alice Wim Vic Uwe Zed') and
    Has('Season 2 by Kills  2026-09-01 - 2026-10-01 [Page 1/1] (7 players)') and (Cell('Yan', 'Season') = '+200') and
    (Cell('Yan', 'Points') = '1499') and (Cell('Yan', 'Caps') = '1') and Fits);
  Check('... also as 2, and as !topseason 2 kills', Same(0, '/topseasonby 2 kills', '/topseasonby #2 kills') and
    Same(0, '/topseason 2 kills', '/topseasonby #2 kills'));
  Check('the number of the season that runs is that season', Same(0, '/topseasonby #4 kills', '/topseasonby kills'));
  Run(0, '/topseasonby #9 kills');
  Check('a season that is not there', Has('No archived season with that number.') and Has('Archived seasons: 2-2'));
  Run(0, '/topseasonby #2 hs;zzz');
  Check('the help after a past season is about that season', Has('hs (not kept for a season)') and Has('[Note] Unknown: zzz') and
    Has('the best of season 2'));
  Run(0, '/topseason 2');
  Check('!topseason 2 stays the season, in its own order', (Order = 'Zed Yan Xen Alice Wim Vic Uwe') and
    Has('Season 2  2026-09-01 - 2026-10-01 [Page 1/1]'));
  Run(0, '/topseason');
  Check('!topseason alone stays the season that runs', (Order = 'Alice Bob Carl Dave') and Has('Season 4 - ends '));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.TopDisplayLinesCount := 5;
  LeaveCriticalSection(Engine.StateLock);
  Run(0, '/topseasonby #2 kills');
  Run(0, '/zs_next');
  Check('the pages of a past season stay in it', (Order = 'Uwe Zed') and Has('Season 2 by Kills  2026-09-01 - 2026-10-01 [Page 2/2]'));
  Run(0, '/topseason 2 2');
  Check('!topseason 2 2: the second page of season 2', (Order = 'Vic Uwe') and Has('[Page 2/2]'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.TopDisplayLinesCount := 15;
  LeaveCriticalSection(Engine.StateLock);
end;

{ a player: his own row, the list limits as those of !topday }
procedure TestPlayer;
var
  k, Own: LongInt;

  procedure Clear;
  begin
    Engine.Extra[1].HeavyUntilMs := 0;
    Engine.Extra[1].SearchUntilMs := 0;
    Engine.HeavyWindowMs := 0;
  end;

begin
  Clear;
  Run(1, '!topdayby kills');
  Own := -1;
  for k := 0 to Lines.Count - 1 do
    if Pos(' Alice ', Lines[k]) > 0 then
      Own := k;
  Check('the own row has its colour', (Own >= 0) and (Colors[Own] = CLR_YOU) and Starts('Dave Bob Alice'));
  Run(1, '!topseason kills');
  Check('another list at once: HeavyCooldownSeconds, as after !topday', Has('Please wait') and (Order = ''));
  Run(1, '!topdayby');
  Check('the help costs no turn', Has('Usage: !topdayby'));
  Run(1, '!topdayby foo');
  Check('a text without a metric neither', Has('[Note] Unknown: foo'));
  Run(1, '/zs_next');
  Check('a page of it', Has('Top Today by Kills [Page 2/2]'));
  Run(1, '/zs_prev');
  Check('... waits SearchCooldownSeconds, as a page of !topday', Has('Please wait') and Has('next search or page'));
  Clear;
  Run(1, '!topseasonby #2 kills');
  Own := -1;
  for k := 0 to Lines.Count - 1 do
    if Pos(' Alice ', Lines[k]) > 0 then
      Own := k;
  Check('... also in a past season', (Own >= 0) and (Colors[Own] = CLR_YOU));
  Clear;
end;

{ SharedRankings: the numbers of the other servers of the database, as !topday adds them }
procedure TestShared;
var
  O: TPlayerProfile;
  Plain: AnsiString;
begin
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MySQLEnabled := True;
  Engine.Cfg.MySQLShareRankings := True;
  LeaveCriticalSection(Engine.StateLock);
  { Alice made 100 more kills elsewhere today, Olga plays only there }
  O := Default(TPlayerProfile);
  PutPeriod(O.Period[0], DayKey(Now), DAY[0]);
  O.Period[0].Kills := 100;
  PoolPutPlayer('S1001', 'Alice', O, 0, 1);
  O.Period[0].Kills := 45;
  PoolPutPlayer('S9999', 'Olga', O, 0, 1);
  PoolLoaded(POOL_PROFILES, 1);
  Run(0, '/topday');
  Plain := Order;
  Run(0, '/topdayby kills');
  Check('SharedRankings: the players of every server, their day added up', Starts('Alice Dave Olga Bob') and
    (Cell('Alice', 'Kills') = '130') and Has('Top Today of All Servers by Kills [Page 1/2] (18 players)') and Fits);
  Check('... the players !topday lists', (Pos('Olga', Plain) > 0) and (Pos('Alice', Plain) > 0));
  Run(0, '/topseasonby kills');
  Check('... a season is this server''s, as !topseason', (Order = 'Dave Alice Bob Carl') and not Has('All Servers'));
  PoolReset;
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.MySQLEnabled := False;
  LeaveCriticalSection(Engine.StateLock);
end;

procedure AddRun(const Who, Map: AnsiString; Mode, Ticks: LongInt; Date: Double; Status: LongInt; Wr: Boolean;
  const Mate: AnsiString = '');
var
  R: TClimbRunRec;
begin
  EnterCriticalSection(Engine.StateLock);
  try
    ClearClimbRun(R);
    R.AccountId := Prof(Who)^.ID;
    R.PlayerName := Who;
    R.Mode := Mode;
    R.MapName := Map;
    R.Ticks := Ticks;
    R.Date := Date;
    R.Status := Status;
    if Wr then
      R.Flags := CRF_WR;
    if Mate <> '' then
    begin
      SetLength(R.Squad, 2);
      R.Squad[0].AccountId := Prof(Who)^.ID;
      R.Squad[0].Name := Who;
      R.Squad[0].Share := 500;
      R.Squad[1].AccountId := Prof(Mate)^.ID;
      R.Squad[1].Name := Mate;
      R.Squad[1].Share := 500;
    end;
    Engine.DB.Climb.AddRun(R);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
end;

procedure SetClimb(Count: Boolean);
begin
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbEnabled := True;
  Engine.Cfg.ClimbCountCombat := Count;
  Engine.Cfg.SeasonsEnabled := True;
  LeaveCriticalSection(Engine.StateLock);
end;

procedure TestClimb;
var
  Plain: AnsiString;
  M: LongInt;
begin
  SetClimb(False);
  Run(0, '/topdayby runs');
  Check('climb: no approved run yet, the words of !topday', Has('No approved climb run today yet'));
  EnterCriticalSection(Engine.StateLock);
  M := Engine.DB.FindMap('c5', True);
  Engine.DB.Maps[M].ClimbType := CLIMB_TYPE_BROKEN;
  LeaveCriticalSection(Engine.StateLock);
  { Alice: 3 finishes of 2 maps, 2 of them a record, 3900 ticks = 65 s }
  AddRun('Alice', 'c1', CLIMB_PURE, 1000, Now, CLIMB_APPROVED, True);
  AddRun('Alice', 'c1', CLIMB_PURE, 900, Now, CLIMB_APPROVED, True);
  AddRun('Alice', 'c2', CLIMB_SAVE, 2000, Now, CLIMB_APPROVED, False);
  { Bob: a run and a part in the one of Dave, 1200 + 3600 ticks = 80 s; Carl: a long one, 1000 s }
  AddRun('Bob', 'c1', CLIMB_PURE, 1200, Now, CLIMB_APPROVED, False);
  AddRun('Dave', 'c4', CLIMB_COOP, 3600, Now, CLIMB_APPROVED, True, 'Bob');
  AddRun('Carl', 'c3', CLIMB_PURE, 60000, Now, CLIMB_APPROVED, True);
  { none of these counts: a run that waits, a rejected one, one of a map without points, one of 40 days ago }
  AddRun('Bob', 'c1', CLIMB_PURE, 800, Now, CLIMB_PENDING, True);
  AddRun('Bob', 'c1', CLIMB_PURE, 700, Now, CLIMB_REJECTED, True);
  AddRun('Bob', 'c5', CLIMB_PURE, 600, Now, CLIMB_APPROVED, True);
  AddRun('Eve', 'c1', CLIMB_PURE, 1500, Now - 40, CLIMB_APPROVED, True);

  Run(0, '/topdayby runs');
  Check('climb !topdayby runs: the approved finishes, a coop run for every member', Starts('Alice Bob') and
    (Cell('Alice', 'Finishes') = '3') and (Cell('Bob', 'Finishes') = '2') and (Cell('Carl', 'Finishes') = '1') and
    (Cell('Dave', 'Finishes') = '1') and Has('Top Climbers Today by Finishes [Page 1/1] (4 players)') and Fits);
  Check('... with the columns of !topday', Has('Climb points') and Has('Map / mode results'));
  Run(0, '/topdayby records');
  Check('climb !topdayby records: the runs that set one', Starts('Alice') and (Cell('Alice', 'Records') = '2') and
    (Cell('Bob', 'Records') = '1') and (Cell('Carl', 'Records') = '1') and (Cell('Dave', 'Records') = '1'));
  Run(0, '/topdayby time');
  Check('climb !topdayby time: the time of the approved runs', (Order = 'Carl Bob Alice Dave') and
    (Cell('Carl', 'Time') = '16m 40s') and (Cell('Bob', 'Time') = '1m 20s') and (Cell('Alice', 'Time') = '1m 5s') and
    (Cell('Dave', 'Time') = '1m 0s'));
  Run(0, '/topdayby maps;runs');
  Check('climb !topdayby maps;runs: a tie of the maps by the runs', Starts('Alice Bob') and
    (Cell('Alice', 'Map') = '2') and (Cell('Bob', 'Map') = '2') and Has('by Maps, Finishes ['));
  Run(0, '/topday');
  Plain := Order;
  Run(0, '/topdayby points');
  Check('climb !topdayby points: the climb points, the order of !topday', (Plain <> '') and (Order = Plain));
  Check('climb: !topday runs is !topdayby runs, caps are the finishes', Same(0, '/topday runs', '/topdayby runs') and
    Same(0, '/topdayby caps', '/topdayby runs') and Same(0, '/topdayby finishes', '/topdayby climbfinishes') and
    Same(0, '/topdayby climbmaps;ctime', '/topdayby maps;time'));
  Run(0, '/topdayby climbruns;maps');
  Check('climb: climbruns are the attempts, which a day does not keep', Has('Top Climbers Today by Maps [') and
    Has('[Note] Left out: climbruns (all time only: !topby)'));
  Run(0, '/topdayby kills;runs;foo');
  Check('climb: a metric of fights is left out by name', Starts('Alice Bob') and
    Has('[Note] Left out: kills (this list counts climbing)') and Has('[Note] Ignored unknown metric(s): foo'));
  Run(0, '/topdayby');
  Check('climb: the help names the metrics of climbing', Has('Metrics: points, maps (') and Has('finishes (approved)') and
    Has('records (') and Has('time (of the runs)') and not Has('kdr') and Has('Example: !topdayby finishes;time') and Fits);
  AddRun('Dave', 'c1', CLIMB_PURE, 5000, Now, CLIMB_APPROVED, False);
  AddRun('Dave', 'c1', CLIMB_PURE, 5000, Now, CLIMB_APPROVED, False);
  AddRun('Dave', 'c1', CLIMB_PURE, 5000, Now, CLIMB_APPROVED, False);
  Run(0, '/topdayby runs');
  Check('climb: a new run is in the list at once (the kept totals go with it)', Starts('Dave Alice Bob') and
    (Cell('Dave', 'Finishes') = '4'));

  { ---- the season ---- }
  Run(0, '/topseasonby runs');
  Check('climb !topseasonby runs: since the start of the season (Eve, 40 days ago)', Starts('Dave Alice Bob') and
    (Pos('Eve', Order) > 0) and Has('Climb season 4 by Finishes [Page 1/1] (5 players)') and Fits);
  Run(0, '/topmonthby runs');
  Check('... and not in the month', Pos('Eve', Order) = 0);
  Check('climb: !topseason time is !topseasonby time', Same(0, '/topseason time', '/topseasonby time'));
  Run(0, '/topseasonby #2 maps');
  Check('climb !topseasonby #2 maps: what the season kept', (Order = 'Yan Xen Zed') and
    Has('Climb season 2 by Maps [Page 1/1] (3 players)') and not Has('Finishes') and Fits);
  Run(0, '/topseasonby #2 runs');
  Check('... the runs were not kept: said by name, no list of 0', Has('[Note] Left out: runs (not kept of a past season)') and
    Has('Metrics: points, maps (') and (Order = ''));
  Run(0, '/topseason 2');
  Check('climb !topseason 2 stays the season', (Order = 'Zed Yan Xen') and Has('Climb season 2 ['));
  Run(0, '/topseason');
  Check('climb !topseason stays the season that runs', Has('Climb season 4 ['));

  { the month kept with the start of the season is no season once the seasons are off }
  EnterCriticalSection(Engine.StateLock);
  Engine.DB.Server.SeasonStart := EncodeDate(YearOf(Now), MonthOf(Now), 1);
  LeaveCriticalSection(Engine.StateLock);
  Run(0, '/topmonthby runs');
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.SeasonsEnabled := False;
  LeaveCriticalSection(Engine.StateLock);
  Run(0, '/topseasonby runs');
  Check('climb: seasons switched off: no list, as !topseason', Has('No ranked climb times in this season.') and (Order = ''));

  { ---- a climb server that counts fights too: the lists follow the plain ones ---- }
  SetClimb(True);
  Run(0, '/topdayby kills');
  Check('CountCombatStats = 1: !topdayby lists the fights, as !topday', Starts('Dave Bob Alice') and Has('Top Today by Kills'));
  Run(0, '/topseasonby maps');
  Check('... and !topseasonby the climb season, as !topseason', Has('Climb season 4 by Maps') and (Order <> ''));
  Run(0, '/topseasonby kills');
  Check('... which has no kills', Has('kills (this list counts climbing)') and (Order = ''));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.ClimbEnabled := False;
  LeaveCriticalSection(Engine.StateLock);
end;

procedure TestEmpty;
var
  k, i: LongInt;
begin
  EnterCriticalSection(Engine.StateLock);
  for k := 0 to Engine.DB.ProfileCount - 1 do
    if Engine.DB.Valid(k) then
      for i := 0 to 2 do
        Engine.DB.Profiles[k]^.Period[i].Key := 0;
  LeaveCriticalSection(Engine.StateLock);
  Run(0, '/topweekby kills');
  Check('nobody played this week: the words of !topweek', Has('Nobody has played this week yet.') and (Lines.Count = 1));
  EnterCriticalSection(Engine.StateLock);
  Engine.DB.Server.SeasonId := 0;
  LeaveCriticalSection(Engine.StateLock);
  Run(0, '/topseasonby kills');
  Check('no season runs', Has('No season is running on this server.'));
end;

var
  Root: AnsiString;
  T0: Int64;
begin
  Root := IncludeTrailingPathDelimiter(ExpandFileName(GetTempDir(False))) + 'ztopperiod-' + IntToStr(GetProcessID) + '-' +
    IntToStr(GetTickCount64);
  ForceDirectories(Root + PathDelim + 'script');
  SetCurrentDir(Root);
  Lines := TStringList.Create;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  T0 := MonoMs;
  while not Engine.IsReady and (MonoMs - T0 < 20000) do
    Sleep(5);
  Check('engine ready and writable', Engine.IsReady and not Engine.IsReadOnly);
  MapAfter('dm_test', GS_DM);
  Join(1, 'Alice', 'S1001', TEAM_NONE);
  Check('joined', WaitProcessed);
  EnterCriticalSection(Engine.StateLock);
  try
    Fill;
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  TestFights;
  TestPlayer;
  TestShared;
  MapAfter('ctf_test', GS_CTF);
  Check('capture the flag', WaitProcessed);
  Run(0, '/topdayby');
  Check('... the help offers the captures there', Has('caps (flags)') and Has('hs (headshot kills)') and Fits);
  TestClimb;
  TestEmpty;
  Engine.Free;
  Lines.Free;
  SetCurrentDir(GetTempDir(False));
  DeleteTree(Root);
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  if Failures > 0 then
    Halt(1);
end.
