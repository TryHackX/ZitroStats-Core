{ A season ranks the best eligible run per account, map and mode within its own dates. }
function CompareSeasonRuns(A, B: Pointer): LongInt;
var X,Y: PClimbRunRec;
begin
  X := A; Y := B;
  Result := CompareText(X^.MapName,Y^.MapName);
  if Result = 0 then Result := X^.Mode-Y^.Mode;
  if Result = 0 then Result := CompareValue(X^.Ticks,Y^.Ticks);
  if Result = 0 then Result := CompareValue(X^.RunId,Y^.RunId);
end;

function CompareClimbScores(A,B: Pointer): LongInt;
var X,Y: PClimbSeasonEntry;
begin
  X := A; Y := B;
  Result := CompareValue(Y^.Points,X^.Points);
  if Result=0 then Result := Y^.Results-X^.Results;
  if Result=0 then Result := CompareValue(X^.Id,Y^.Id);
end;

function TZSEngine.ClimbSeasonBoard: TClimbSeasonEntries;
type
  TPick = record Profile, Rank, Ticks, Share: LongInt end;
var
  Runs, Ranking: TList;
  Seen: TIntArray;
  Picks: array of TPick;
  Scores: TClimbSeasonEntries;
  R, First: PClimbRunRec;
  I,J,K,BeforeRun,N,Places,Tier,Marker,Slot: LongInt;
  V: Double;

  procedure Pick(Account, Share: LongInt);
  var Idx, RecordIndex: LongInt;
  begin
    Idx := DB.IndexOfId(Account);
    if not DB.Valid(Idx) or (Seen[Idx]=Marker) then Exit;
    Seen[Idx] := Marker;
    RecordIndex:=DB.Climb.Find(Account,R^.Mode,R^.MapName);
    if (RecordIndex>=0) and (RecordIndex<Length(FSeasonBest)) then FSeasonBest[RecordIndex]:=R^.Ticks;
    if N=Length(Picks) then SetLength(Picks,2*N+16);
    Picks[N].Profile:=Idx; Picks[N].Rank:=Places+1;
    Picks[N].Ticks:=R^.Ticks; Picks[N].Share:=Share;
    Inc(N);
  end;

begin
  Result := nil;
  if not Cfg.SeasonsEnabled or (DB.Server.SeasonId<=0) then Exit;
  if (FSeasonCacheId=DB.Server.SeasonId) and (FSeasonRevision=DB.Climb.RunRevision) then Exit(FSeasonBoard);
  Runs:=TList.Create; Ranking:=TList.Create;
  try
    for I:=0 to DB.Climb.RunPlaces-1 do begin
      R:=DB.Climb.RunItems[I];
      { [Climb] RankedMaps (7.5.0): a map without points is no part of the season }
      if (R<>nil) and (R^.Status=CLIMB_APPROVED) and (R^.Ticks>0)
        and (R^.Date>=DB.Server.SeasonStart) and ClimbMapScores(DB.FindMap(R^.MapName,False)) then Runs.Add(R);
    end;
    Runs.Sort(@CompareSeasonRuns);
    FSeasonBest:=nil; SetLength(FSeasonBest,DB.Climb.Places);
    SetLength(Seen,DB.ProfileCount); SetLength(Scores,DB.ProfileCount);
    I:=0; Marker:=0;
    while I<Runs.Count do begin
      First:=Runs[I]; N:=0; Places:=0; Inc(Marker);
      Tier:=ClimbTierOf(DB.FindMap(First^.MapName,False));
      repeat
        R:=Runs[I]; BeforeRun:=N;
        if (R^.Mode=CLIMB_COOP) and (Length(R^.Squad)>0) then begin
          for J:=0 to High(R^.Squad) do
            Pick(R^.Squad[J].AccountId, CoopShare(R^.RunId,R^.Squad[J].AccountId));
        end else Pick(R^.AccountId,1000);
        if N>BeforeRun then Inc(Places);
        Inc(I);
        if I>=Runs.Count then Break;
        R:=Runs[I];
      until (R^.Mode<>First^.Mode) or not SameText(R^.MapName,First^.MapName);
      for K:=0 to N-1 do begin
        Slot:=Picks[K].Profile;
        V:=ClimbValue(Tier,Picks[K].Rank,Places,Picks[K].Ticks,Picks[0].Ticks,First^.Mode)*Picks[K].Share/1000;
        Scores[Slot].Points:=Scores[Slot].Points+V;
        Inc(Scores[Slot].Results);
      end;
    end;
    for I:=0 to High(Scores) do if Scores[I].Results>0 then begin
      Scores[I].Id:=DB.Profiles[I]^.ID;
      Scores[I].Name:=DB.Profiles[I]^.ActiveName;
      Ranking.Add(@Scores[I]);
    end;
    Ranking.Sort(@CompareClimbScores);
    SetLength(Result,Ranking.Count);
    for I:=0 to High(Result) do Result[I]:=PClimbSeasonEntry(Ranking[I])^;
    FSeasonBoard:=Result; FSeasonCacheId:=DB.Server.SeasonId; FSeasonRevision:=DB.Climb.RunRevision;
  finally Runs.Free; Ranking.Free end;
end;

function TZSEngine.ClimbSeasonImprovement(Account, Mode, Ticks: LongInt; const Map: AnsiString): Boolean;
var I: LongInt;
begin
  Result:=False;
  if not Cfg.SeasonsEnabled or (DB.Server.SeasonId<=0) then Exit;
  ClimbSeasonBoard;
  I:=DB.Climb.Find(Account,Mode,Map);
  Result:=(I<0) or (I>=Length(FSeasonBest)) or (FSeasonBest[I]=0) or (Ticks<FSeasonBest[I]);
end;
