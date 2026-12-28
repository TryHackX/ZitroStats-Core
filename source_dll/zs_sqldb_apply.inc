{ zs_sqldb_apply.inc - the engine side: what the other servers wrote goes into memory (part of zs_sqldb) }

constructor TSqlState.Create(E: TZSEngine);
begin
  Engine := E;
  InFlight := TStringList.Create;
  InFlight.Sorted := True;
  InFlight.Duplicates := dupIgnore;
  InFlight.CaseSensitive := True;
  InFlight.OwnsObjects := True;
  Jobs := TStringList.Create;
  Jobs.Sorted := True;
  Jobs.Duplicates := dupIgnore;
  UnsureSent := TStringList.Create;
  UnsureSent.Sorted := True;
  UnsureSent.Duplicates := dupIgnore;
  UnsureSent.CaseSensitive := True;
  UnsureSent.OwnsObjects := True;
  BadTold := TStringList.Create;
end;

destructor TSqlState.Destroy;
begin
  if Thread <> nil then
  begin
    Thread.StopAndWait;
    FreeAndNil(Thread);
  end;
  InFlight.Free;
  Jobs.Free;
  UnsureSent.Free;
  BadTold.Free;
  inherited Destroy;
end;

{ the next account number: from the block of the database, else the server's own counter (a
  number that is taken already is changed by the database on the next exchange) }
function TSqlState.NextProfileId: LongInt;
begin
  if IdNext < IdEnd then
  begin
    Result := IdNext;
    Inc(IdNext);
    Exit;
  end;
  Result := Engine.DB.Server.NextProfileID;
  if Result <= 0 then
    Result := 1;
  Engine.DB.Server.NextProfileID := Result + 1;
end;

{ the fight log follows an account to its new number - a number the database had
  confirmed may be in the written fights (a merge for them as well), a new account's fights are still in
  memory and waiting for it }
procedure FightFollow(E: TZSEngine; OldId, NewId: LongInt; Confirmed: Boolean);
begin
  if Confirmed then
    E.FightLogOp(FLOP_MERGE, OldId, NewId)
  else
    E.FightLogRenumber(OldId, NewId);
end;

{ the players on the server follow their account to its new number }
procedure FollowSlots(E: TZSEngine; OldId, NewId: LongInt);
var
  k: LongInt;
begin
  if (OldId = NewId) or (OldId <= 0) then
    Exit;
  for k := 1 to MAX_PLAYERS do
    if E.Identity.Slots[k].InUse and (E.Identity.Slots[k].ProfileId = OldId) then
    begin
      E.Identity.Slots[k].ProfileId := NewId;
      E.Identity.Slots[k].CachedIndex := -1;
    end;
end;

{ Cur := Remote with the changes of Cur since Base on top, and the database's new base }
procedure RebaseProfile(E: TZSEngine; Idx: LongInt; const BaseData, RemoteData: AnsiString; Version: Int64);
var
  B, R: TPlayerProfile;
  P: PPlayerProfile;
begin
  if not E.DB.Valid(Idx) then
    Exit;
  if not DecodeP(BaseData, B) or not DecodeP(RemoteData, R) then
    Exit;
  P := E.DB.Profiles[Idx];
  E.DB.BeginIdentityChange(Idx);
  Merge3Profile(P^, B, R, E.Cfg.NameHistoryLimit);
  E.DB.EndIdentityChange(Idx);
  P^.SyncBase := RemoteData;
  P^.SyncVersion := Version;
  E.DB.RefreshRanks(Idx);
  E.DB.Touch(Idx);
end;

procedure ApplyAccount(E: TZSEngine; St: TSqlState; const O: TSyncOut; var Again: TIntArray; var AgainCount: LongInt);
var
  Idx, Other, k: LongInt;
  Snap: TSnapObj;
  X, T, B, M, OB: TPlayerProfile;
  P: PPlayerProfile;
  WasConfirmed: Boolean;
begin
  if O.Pushed then
  begin
    k := St.InFlight.IndexOf('A' + IntToStr(O.Id));
    if k < 0 then
      Exit;
    Snap := TSnapObj(St.InFlight.Objects[k]);
    Idx := E.DB.IndexOfId(O.Id);
    if not E.DB.Valid(Idx) then
      Exit;
    if (O.NewId > 0) and (O.NewId <> O.Id) then
    begin
      WasConfirmed := E.DB.Profiles[Idx]^.SyncBase <> '';
      Other := E.DB.IndexOfId(O.NewId);
      if E.DB.Valid(Other) and (Other <> Idx) then
      begin
        { the database put this account into one this server has as well: the two become one
          here too - the other one's own changes and this one's since the snapshot go on top }
        if not DecodeP(Snap.Data, B) or not DecodeP(O.Data, M) or not DecodeP(E.DB.Profiles[Other]^.SyncBase, OB) then
          Exit;
        { its records of the maps as well: a new account's never went in (they wait for its number),
          an account merged away on another server had its rows added there already }
        E.DB.PM.MergeAccount(O.Id, O.NewId, E.DB.Profiles[Idx]^.SyncBase <> '');
        { and its climb times and runs ([Climb]): DeleteProfile below would remove them }
        E.DB.Climb.MergeAccount(O.Id, O.NewId);
        { and the victim and nemesis entries of the others that name it }
        E.DB.RenameRival(O.Id, O.NewId);
        E.DB.RenameFirst(O.Id, O.NewId);
        T := E.DB.Profiles[Other]^;
        UniqueProfileLists(T);
        Merge3Profile(T, OB, M, E.Cfg.NameHistoryLimit);
        X := E.DB.Profiles[Idx]^;
        UniqueProfileLists(X);
        Merge3Profile(X, B, T, E.Cfg.NameHistoryLimit);
        X.ID := O.NewId;
        E.DB.BeginIdentityChange(Other);
        P := E.DB.Profiles[Other];
        X.SyncBase := O.Data;
        X.SyncVersion := O.Version;
        X.SyncDirty := P^.SyncDirty;
        X.Dirty := P^.Dirty;
        P^ := X;
        E.DB.EndIdentityChange(Other);
        E.DB.RefreshRanks(Other);
        E.DB.Touch(Other);
        FollowSlots(E, O.Id, O.NewId);
        FightFollow(E, O.Id, O.NewId, WasConfirmed);
        E.DB.DeleteProfile(Idx);
        { what this server added on top still has to go in }
        if AgainCount >= Length(Again) then
          SetLength(Again, AgainCount * 2 + 8);
        Again[AgainCount] := Other;
        Inc(AgainCount);
        Exit;
      end;
      { an account the database had (merged away on another server): its rows of the maps went into
        the other account there, so its records here follow as a merge the database made; a new
        account's records simply take the new number (ChangeProfileId) }
      if E.DB.Profiles[Idx]^.SyncBase <> '' then
        E.DB.PM.MergeAccount(O.Id, O.NewId, True);
      E.DB.ChangeProfileId(Idx, O.NewId);
      FollowSlots(E, O.Id, O.NewId);
      FightFollow(E, O.Id, O.NewId, WasConfirmed);
      { another account may have had the number this one had: read everything again once }
      St.NeedFull := True;
    end;
    RebaseProfile(E, Idx, Snap.Data, O.Data, O.Version);
    Exit;
  end;

  { a change of another server. One of an account this server has just pushed is older than the
    push (which read it and merged it) or newer (written after it): the version tells them apart,
    so a change written between the push and the pull is not lost. }
  Idx := E.DB.IndexOfId(O.Id);
  if O.Deleted then
  begin
    if not E.DB.Valid(Idx) then
      Exit;
    Other := -1;
    if O.MergedInto > 0 then
      Other := E.DB.IndexOfId(O.MergedInto);
    if E.Identity.SlotOfProfile(O.Id) > 0 then
    begin
      { the player is here now: the account stays, and the next exchange brings it back }
      if E.DB.Valid(Other) then
        Exit;
      E.DB.Profiles[Idx]^.SyncBase := '';
      if AgainCount >= Length(Again) then
        SetLength(Again, AgainCount * 2 + 8);
      Again[AgainCount] := Idx;
      Inc(AgainCount);
      Exit;
    end;
    { its records of the maps: added to the account it went into, as the other server did with the
      rows; otherwise they go with it (that server removed the rows) }
    if E.DB.Valid(Other) then
    begin
      E.DB.PM.MergeAccount(O.Id, O.MergedInto, True);
      { its climb times and runs go into that account as well ([Climb]); this server keeps them }
      E.DB.Climb.MergeAccount(O.Id, O.MergedInto);
      E.DB.RenameFirst(O.Id, O.MergedInto);
      { and its fights in the fight log of this server }
      E.FightLogOp(FLOP_MERGE, O.Id, O.MergedInto);
    end
    else
      E.DB.PM.RemoveAccount(O.Id, True, False);
    E.DB.DeleteProfile(Idx);
    Exit;
  end;
  if E.DB.Valid(Idx) then
  begin
    if O.Version <= E.DB.Profiles[Idx]^.SyncVersion then
      Exit;
    { an account made here under the same number and not sent yet: the push gives it a number
      of its own, and the whole database is read again after it }
    if E.DB.Profiles[Idx]^.SyncBase = '' then
    begin
      St.NeedFull := True;
      Exit;
    end;
    RebaseProfile(E, Idx, E.DB.Profiles[Idx]^.SyncBase, O.Data, O.Version);
    Exit;
  end;
  { an account made on another server }
  P := NewProfile;
  if not DecodeP(O.Data, P^) then
  begin
    FreeProfile(P);
    Exit;
  end;
  P^.ID := O.Id;
  P^.SyncBase := O.Data;
  P^.SyncVersion := O.Version;
  E.DB.AdoptProfile(P);
end;

procedure ApplyMap(E: TZSEngine; St: TSqlState; const O: TSyncOut);
var
  MI, k, OldRanked, OldTier: LongInt;
  OldBroken: Boolean;
  B, R: TMapProfile;
  Snap: TSnapObj;
begin
  MI := E.DB.FindMap(O.Key, False);
  if O.Pushed then
  begin
    k := St.InFlight.IndexOf('M' + O.Key);
    if (k < 0) or (MI < 0) then
      Exit;
    Snap := TSnapObj(St.InFlight.Objects[k]);
    if not DecodeM(Snap.Data, B) or not DecodeM(O.Data, R) then
      Exit;
  end
  else
  begin
    { as with the accounts: the version says whether it is newer than this server's own push }
    if MI < 0 then
    begin
      if not DecodeM(O.Data, R) then
        Exit;
      R.ID := O.Id;
      R.MapName := O.Key;
      R.SyncBase := O.Data;
      R.SyncVersion := O.Version;
      E.DB.AdoptMap(R);
      { [Climb]: marked, rated or broken by another server - the points counted again, once }
      if (R.ClimbRanked <> 0) or (R.ClimbTier > 0) or (R.ClimbType = CLIMB_TYPE_BROKEN) then
        E.ClimbRankedLater;
      Exit;
    end;
    if O.Version <= E.DB.Maps[MI].SyncVersion then
      Exit;
    if not DecodeM(E.DB.Maps[MI].SyncBase, B) or not DecodeM(O.Data, R) then
      Exit;
  end;
  E.DB.Maps[MI].Heat := Copy(E.DB.Maps[MI].Heat);
  OldRanked := E.DB.Maps[MI].ClimbRanked;
  OldTier := E.DB.Maps[MI].ClimbTier;
  OldBroken := E.DB.Maps[MI].ClimbType = CLIMB_TYPE_BROKEN;
  Merge3Map(E.DB.Maps[MI], B, R);
  { [Climb]: another server marked the map, took its mark, made it broken or gave it a difficulty -
    the points of every climb time counted again, once (ClimbHousekeeping) }
  if (E.DB.Maps[MI].ClimbRanked <> OldRanked) or (E.DB.Maps[MI].ClimbTier <> OldTier) or
     ((E.DB.Maps[MI].ClimbType = CLIMB_TYPE_BROKEN) <> OldBroken) then
    E.ClimbRankedLater;
  if O.Id > 0 then
    E.DB.ChangeMapId(MI, O.Id);
  E.DB.Maps[MI].SyncBase := O.Data;
  E.DB.Maps[MI].SyncVersion := O.Version;
  E.DB.TouchMap(MI);
end;

procedure ApplyServer(E: TZSEngine; St: TSqlState; const O: TSyncOut);
var
  B, R: TServerRecords;
  k: LongInt;
begin
  if O.Pushed then
  begin
    k := St.InFlight.IndexOf('S');
    if k < 0 then
      Exit;
    if not DecodeS(TSnapObj(St.InFlight.Objects[k]).Data, B) then
      Exit;
  end
  else
  begin
    if O.Version <= E.DB.Server.SyncVersion then
      Exit;
    if not DecodeS(E.DB.Server.SyncBase, B) then
      Exit;
  end;
  if not DecodeS(O.Data, R) then
    Exit;
  E.DB.Server.Daily := Copy(E.DB.Server.Daily);
  Merge3Server(E.DB.Server, B, R);
  E.DB.Server.SyncBase := O.Data;
  E.DB.Server.SyncVersion := O.Version;
  E.DB.TouchServer;
end;

procedure ApplySeason(E: TZSEngine; const O: TSyncOut);
var
  A: TSeasonArchive;
  k, n: LongInt;
begin
  if not DecodeSeason(O.Data, A) then
    Exit;
  for k := 0 to High(E.DB.Seasons) do
    if E.DB.Seasons[k].Id = A.Id then
    begin
      E.DB.Seasons[k] := A;
      E.DB.TouchSeason(k);
      Exit;
    end;
  n := Length(E.DB.Seasons);
  SetLength(E.DB.Seasons, n + 1);
  E.DB.Seasons[n] := A;
  E.DB.TouchSeason(n);
end;

{ A player-on-map row: the answer to this server's push (put under what this server added since),
  or a change of another server (merged three ways into the record here, or a record new here). A
  removed row takes out what this server had of the database's; a record with nothing left goes. }
procedure ApplyPlayerMap(E: TZSEngine; St: TSqlState; const O: TSyncOut);
var
  Place, k: LongInt;
  R: PPlayerMapStats;
  B, Rm: TPlayerMapStats;
  Gone: TPMGoneArray;
begin
  Place := E.DB.PM.FindNo(O.Id, E.DB.PM.MapNumber(O.Key, False));
  if O.Pushed then
  begin
    { the account is gone there: the exchange brings its removal }
    if O.NewId < 0 then
      Exit;
    { a removal that went in: what other servers added since the base stays in the database, and
      so it does here (a reset here takes only this server's part away) }
    if O.MergedInto = 1 then
    begin
      if (Place < 0) and (O.Data <> '') and E.DB.Valid(E.DB.IndexOfId(O.Id)) and DecodePM(O.Data, Rm) then
      begin
        Place := E.DB.PM.Obtain(O.Id, E.DB.PM.MapNumber(O.Key, True), 0);
        if Place < 0 then
          Exit;
        R := E.DB.PM.Items[Place];
        MergePlayerMapInto(R^, Rm, 0);
        R^.SyncBase := O.Data;
        R^.SyncVersion := O.Version;
        E.DB.PM.Touch(Place);
      end;
      Exit;
    end;
    k := St.InFlight.IndexOf('P' + PMKey(O.Id, O.Key));
    if k < 0 then
      Exit;
    if Place < 0 then
    begin
      { removed here while the push was on its way: the removal goes in from what the database has now }
      if O.Data <> '' then
      begin
        SetLength(Gone, 1);
        Gone[0].AccountId := O.Id;
        Gone[0].MapName := O.Key;
        Gone[0].Base := O.Data;
        E.DB.PM.RequeueGone(Gone);
      end;
      Exit;
    end;
    if not DecodePM(TSnapObj(St.InFlight.Objects[k]).Data, B) or not DecodePM(O.Data, Rm) then
      Exit;
  end
  else
  begin
    if Place < 0 then
    begin
      { a record another server made, of an account this server has }
      if O.Deleted or (O.Data = '') or not E.DB.Valid(E.DB.IndexOfId(O.Id)) or not DecodePM(O.Data, Rm) then
        Exit;
      Place := E.DB.PM.Obtain(O.Id, E.DB.PM.MapNumber(O.Key, True), 0);
      if Place < 0 then
        Exit;
      R := E.DB.PM.Items[Place];
      MergePlayerMapInto(R^, Rm, 0);
      R^.SyncBase := O.Data;
      R^.SyncVersion := O.Version;
      E.DB.PM.Touch(Place);
      Exit;
    end;
    { older than this server's own push, which read it and merged it }
    if O.Version <= E.DB.PM.Items[Place]^.SyncVersion then
      Exit;
    if not DecodePM(E.DB.PM.Items[Place]^.SyncBase, B) or not DecodePM(O.Data, Rm) then
      Exit;
  end;
  R := E.DB.PM.Items[Place];
  Merge3PlayerMap(R^, B, Rm);
  R^.SyncBase := O.Data;
  R^.SyncVersion := O.Version;
  if PlayerMapEmpty(R^) then
    E.DB.PM.Remove(Place)
  else
    E.DB.PM.Touch(Place);
end;

{ the player-on-map records on their way that got no answer (their part of the push was taken
  back): they go again with the next exchange }
procedure RequeuePlayerMaps(E: TZSEngine; St: TSqlState; const Answered: TStringList);
var
  k, Place, Bar: LongInt;
  Key, Name: AnsiString;
  Id: LongInt;
  Gone: TPMGoneArray;
begin
  for k := 0 to St.InFlight.Count - 1 do
  begin
    Key := St.InFlight[k];
    if (Key = '') or not (Key[1] in ['P', 'Q']) or (Answered.IndexOf(Key) >= 0) then
      Continue;
    Bar := Pos('|', Key);
    if Bar <= 2 then
      Continue;
    Id := StrToIntDef(Copy(Key, 2, Bar - 2), 0);
    Name := Copy(Key, Bar + 1, MaxInt);
    if Key[1] = 'Q' then
    begin
      SetLength(Gone, 1);
      Gone[0].AccountId := Id;
      Gone[0].MapName := Name;
      Gone[0].Base := TSnapObj(St.InFlight.Objects[k]).Base;
      E.DB.PM.RequeueGone(Gone);
      Continue;
    end;
    Place := E.DB.PM.FindNo(Id, E.DB.PM.MapNumber(Name, False));
    if Place >= 0 then
    begin
      E.DB.PM.Items[Place]^.SyncDirty := False;
      E.DB.PM.SyncMark(Place);
    end;
  end;
end;
