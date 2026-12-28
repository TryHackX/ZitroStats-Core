unit zs_demo;

{ The demo of a climb run: the run cut out of the demo the server records of its map (Soldat 2.8.2,
  server.ini [GAME] AutoRecord=1), with only the runner in it - a demo of the game: it plays in the game
  (Demos, soldat.exe -demo) and on the website, which plays it with the game's physics. The format and
  the cut are the website's assets/sdm.js (checked in the game).

  A demo of Soldat 1.7.1 (.sdm): 3 bytes (00 00 00, the game reads them as its version), then records
  [u16 size][data]; a record of size 1 (no data) ends a tick, of size 0 is nothing; data starting with
  FF is zlib (the rest). A record holds one network message or several of one kind one after another.
  A message: its id, a check (u16: djb2 over the id and the data, h := h * 33 + byte from 5381, the low
  16 bits; the game drops a message whose check is wrong), its data. The game plays no long record that
  is not packed: the server packs every record longer than a few hundred bytes, and so does the cut.

  The cut keeps the records it leaves whole byte for byte; the player list keeps only the runner (the
  other slots emptied, '0 '), the others' moves, deaths, weapons, shots, chat and pick-ups go, a thing
  another player holds is let go, the camera follows the runner. The runner is found by his places: the
  tape of the run (.zrep, the server's ticks) and the moves of the demo (each with the server's tick)
  are the same server's memory.

  A thread cuts the runs' demos in the background (the demo of the map that runs is the server's while
  it records: it is cut once the map changed). }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zstream, zs_climb_replay;

const
  { ticks of the demo kept before the first move of the run and after the capture }
  DEMO_LEAD_TICKS = 30;
  DEMO_TAIL_TICKS = 60;

{ the check of a message (its first byte the id, bytes 2-3 the check) }
function DemoCheck(const M: AnsiString): Word;
{ the demo of a run: Demo the server's demo of its map, Zrep the run's tape; Cut the demo of only the
  runner; False and Why when it cannot be cut }
function CutRunDemo(const Demo, Zrep: AnsiString; out Cut, Why: AnsiString): Boolean;
{ the demo of one player (its number) from tick From to tick ToTick of a demo (a whole demo: 0, MaxInt) }
function CutDemoPlayer(const Demo: AnsiString; Num, From, ToTick: LongInt; out Cut, Why: AnsiString): Boolean;
function DemoRunMotion(const Demo, MapName: AnsiString; RunTicks: LongInt;
  const Tape: TTapeFrameArray; out Frames: TTapeFrameArray): Boolean;

{ the thread: a run to cut (again when the demo cannot be read yet), the messages for the console }
procedure DemoCutterStart;
procedure DemoCutterStop;
procedure DemoCutterAdd(RunId: LongInt; const DemoPath, ZrepPath, OutPath: AnsiString);
function DemoCutterTake(out Msg: AnsiString): Boolean;
{ 7.8.1: the runs whose demo the thread wrote (DemoCutterDone, public for the tests), taken by the engine: it
  gives such a run a new revision, so the SQL mirror's next pass sends the demo at once }
procedure DemoCutterDone(RunId: LongInt);
function DemoCutterTakeDone(out RunId: LongInt): Boolean;
var
  { the pause before a run that could not be cut is tried again (public for the tests) }
  DemoRetryMs: LongInt = 20000;
{ True: the engine shuts down - a demo being read (a cut, a playback) stops at once and counts as not
  done, so ZS_Shutdown does not wait for it; False (the next start): the work goes on }
procedure DemoWorkCancel(Cancel: Boolean);

implementation

uses
  zs_fileio, zs_util;

const
  ID_SPRITE = $03; ID_BULLET = $05; ID_CHAT = $06; ID_SKELETON = $07; ID_THING = $09; ID_THING_TAKEN = $0C;
  ID_DEATH = $0D; ID_PLAYERS = $10; ID_NEW_PLAYER = $11; ID_DISCONNECT = $13; ID_MOVE = $15; ID_WEAPONS = $19;
  ID_HELMET = $1A; ID_AIM = $1D; ID_FLAG_INFO = $20; ID_THING_MUST = $21; ID_HEARTBEAT = $24; ID_IDLE = $25;
  ID_MAJOR = $29; ID_CAMERA = $2B; ID_VARS = $34; ID_SYNC = $36;
  MAX_PLAYERS = 32;
  { the player list: the number of players, the names (24 bytes, '0 ' an empty slot), the places }
  PL_COUNT = 20; PL_NAMES = 108; PL_NAME_LEN = 24; PL_POS = 1612;
  PACK_OVER = 300;
  { A cut reads the whole map recording, playback reads a single run. On i386 the
    decoded messages, original records and output clip coexist in memory. }
  MAX_DEMO_PACKET = 1024 * 1024;
  MAX_CUT_BYTES = 256 * 1024 * 1024;
  MAX_CUT_MESSAGES = 2 * 1024 * 1024;
  { the player's last state of these kinds starts a cut that starts later }
  STATE_KINDS: array[0..6] of Byte = (ID_SPRITE, ID_MAJOR, ID_MOVE, ID_WEAPONS, ID_HELMET, ID_AIM, ID_SKELETON);

type
  TDemoItem = record
    Tick: LongInt;
    Msg: AnsiString;
    Rec: LongInt;      { its record of the source, -1 none }
    K: LongInt;        { its place in the record }
    Changed: Boolean;  { not as in the source: packed again }
  end;
  TDemoRec = record
    Raw: AnsiString;   { the record as in the file }
    IsPacked: Boolean;
    N: LongInt;        { its messages }
  end;
  TDemo = record
    Head: AnsiString;
    Items: array of TDemoItem;
    NItems: LongInt;
    Recs: array of TDemoRec;
    NRecs: LongInt;
    Ticks: LongInt;
  end;

{ ---------------- the messages ---------------- }

function DemoCheck(const M: AnsiString): Word;
var
  h: LongWord;
  i: LongInt;
begin
  h := 5381;
  if M <> '' then
    h := (h * 33 + Ord(M[1])) and $FFFF;
  for i := 4 to Length(M) do
    h := (h * 33 + Ord(M[i])) and $FFFF;
  Result := h;
end;

procedure Seal(var M: AnsiString);
var
  h: Word;
begin
  h := DemoCheck(M);
  M[2] := Chr(h and 255);
  M[3] := Chr(h shr 8);
end;

{ the byte at offset O (from 0) }
function B(const M: AnsiString; O: LongInt): Byte; inline;
begin
  if O < Length(M) then
    Result := Ord(M[O + 1])
  else
    Result := 0;
end;

function F32(const M: AnsiString; O: LongInt): Single;
begin
  Result := 0;
  if O + 4 <= Length(M) then
    Move(M[O + 1], Result, 4);
end;

function U32(const M: AnsiString; O: LongInt): LongInt;
begin
  Result := 0;
  if O + 4 <= Length(M) then
    Move(M[O + 1], Result, 4);
end;

{ the kinds sent several in one record, the size of one }
function UnitOf(Id: Byte): LongInt;
begin
  case Id of
    $03: Result := 41;
    $05: Result := 24;
    $07: Result := 6;
    $09: Result := 71;
    $15: Result := 27;
    $21: Result := 73;
    $29: Result := 32;
  else
    Result := 0;
  end;
end;

{ the kinds about one player: the byte of its number (-1 none) }
function PlayerByte(Id: Byte): LongInt;
begin
  case Id of
    $03, $07, $0D, $11, $13, $15, $19, $1A, $1D, $25, $29: Result := 3;
  else
    Result := -1;
  end;
end;

{ a move of a soldier: its number, place, the server's tick }
function MoveOf(const M: AnsiString; out Num: LongInt; out X, Y: Single; out Tick: LongInt): Boolean;
begin
  Result := False;
  case B(M, 0) of
    ID_MOVE: if Length(M) >= 27 then begin Tick := U32(M, 23); Result := True; end;
    ID_MAJOR: if Length(M) >= 32 then begin Tick := U32(M, 28); Result := True; end;
    ID_SPRITE: if Length(M) >= 41 then begin Tick := U32(M, 37); Result := True; end;
  end;
  if Result then
  begin
    Num := B(M, 3);
    X := F32(M, 4);
    Y := F32(M, 8);
  end;
end;

{ a new player: its number and whether it is the recorder's own ('DEMO') }
function NewPlayerOf(const M: AnsiString; out Num: LongInt): Boolean;
var
  Name: AnsiString;
  i: LongInt;
begin
  Num := B(M, 3);
  Name := '';
  for i := 7 to 30 do
  begin
    if B(M, i) = 0 then
      Break;
    Name := Name + Chr(B(M, i));
  end;
  Result := TrimRight(Name) = 'DEMO';
end;

{ ---------------- the file ---------------- }

function InflateAll(const S: AnsiString; out Outp: AnsiString; MaxBytes: LongInt): Boolean;
var
  Src: TStringStream;
  D: TDecompressionStream;
  Buf: array[0..16383] of Byte;
  n: LongInt;
  Dst: TStringStream;
begin
  Result := False;
  Outp := '';
  Src := TStringStream.Create(S);
  Dst := TStringStream.Create('');
  try
    try
      D := TDecompressionStream.Create(Src);
      try
        repeat
          n := D.Read(Buf, SizeOf(Buf));
          if (MaxBytes >= 0) and (Dst.Size + n > MaxBytes) then Exit;
          if n > 0 then
            Dst.WriteBuffer(Buf, n);
        until n <= 0;
      finally
        D.Free;
      end;
      Outp := Dst.DataString;
      Result := Outp <> '';
    except
      Result := False;
    end;
  finally
    Dst.Free;
    Src.Free;
  end;
end;

function DeflateAll(const S: AnsiString): AnsiString;
var
  Dst: TStringStream;
  C: TCompressionStream;
begin
  Dst := TStringStream.Create('');
  try
    C := TCompressionStream.Create(cldefault, Dst);
    try
      if S <> '' then
        C.WriteBuffer(S[1], Length(S));
    finally
      C.Free;
    end;
    Result := Dst.DataString;
  finally
    Dst.Free;
  end;
end;

procedure AddItem(var D: TDemo; Tick: LongInt; const Msg: AnsiString; Rec, K: LongInt; Changed: Boolean);
begin
  if D.NItems >= Length(D.Items) then
    SetLength(D.Items, Length(D.Items) * 2 + 1024);
  D.Items[D.NItems].Tick := Tick;
  D.Items[D.NItems].Msg := Msg;
  D.Items[D.NItems].Rec := Rec;
  D.Items[D.NItems].K := K;
  D.Items[D.NItems].Changed := Changed;
  Inc(D.NItems);
end;

var
  DemoCancel: LongInt = 0;

procedure DemoWorkCancel(Cancel: Boolean);
begin
  InterlockedExchange(DemoCancel, Ord(Cancel));
end;

function ParseDemo(const S: AnsiString; out D: TDemo; ForPlayback: Boolean = False): Boolean;
var
  P, Size, Tick, U, O, R, Expanded, Limit, ByteBudget, ItemBudget: LongInt;
  Raw, Data: AnsiString;
begin
  D.Head := #0#0#0;
  if (Length(S) >= 3) and (S[2] = #0) and (S[3] = #0) then
    D.Head := Copy(S, 1, 3);
  SetLength(D.Items, 0);
  SetLength(D.Recs, 0);
  D.NItems := 0;
  D.NRecs := 0;
  Expanded := 0;
  if ForPlayback then
  begin
    ByteBudget := ZREP_MAX_BYTES;
    ItemBudget := MAX_CUT_MESSAGES div 2;
  end
  else
  begin
    ByteBudget := MAX_CUT_BYTES;
    ItemBudget := MAX_CUT_MESSAGES;
  end;
  if Length(S) > ByteBudget then Exit(False);
  P := 2;
  Tick := 0;
  while P + 1 <= Length(S) do
  begin
    if (D.NRecs and 4095 = 0) and (DemoCancel <> 0) then
      Exit(False);
    Size := Ord(S[P]) or (Ord(S[P + 1]) shl 8);
    Inc(P, 2);
    if Size = 1 then
    begin
      Inc(Tick);
      Continue;
    end;
    if Size = 0 then
      Continue;
    if P + Size - 1 > Length(S) then
    begin
      if ForPlayback then Exit(False);
      Break;
    end;
    Raw := Copy(S, P, Size);
    Inc(P, Size);
    Data := Raw;
    Limit := Min(MAX_DEMO_PACKET, ByteBudget - Expanded);
    if Raw[1] = #$FF then
      if not InflateAll(Copy(Raw, 2, MaxInt), Data, Limit) then
        Exit(False);
    Inc(Expanded, Length(Data));
    if (Expanded > ByteBudget) or (D.NItems >= ItemBudget) then Exit(False);
    if D.NRecs >= Length(D.Recs) then
      SetLength(D.Recs, Length(D.Recs) * 2 + 512);
    R := D.NRecs;
    Inc(D.NRecs);
    D.Recs[R].Raw := Raw;
    D.Recs[R].IsPacked := Raw[1] = #$FF;
    D.Recs[R].N := 0;
    U := UnitOf(Ord(Data[1]));
    if (U > 0) and (Length(Data) > U) and (Length(Data) mod U = 0) then
    begin
      O := 1;
      while O <= Length(Data) do
      begin
        if D.NItems >= ItemBudget then Exit(False);
        if Data[O] <> Data[1] then
        begin
          AddItem(D, Tick, Copy(Data, O, MaxInt), R, D.Recs[R].N, False);
          Inc(D.Recs[R].N);
          Break;
        end;
        AddItem(D, Tick, Copy(Data, O, U), R, D.Recs[R].N, False);
        Inc(D.Recs[R].N);
        Inc(O, U);
      end;
    end
    else
    begin
      AddItem(D, Tick, Data, R, 0, False);
      D.Recs[R].N := 1;
    end;
  end;
  D.Ticks := Tick;
  Result := D.NItems > 0;
end;

{ the file: a record the cut left whole as it was, the rest packed again when its source was packed or
  it is long; then the end of every tick }
function WriteDemo(const D: TDemo): AnsiString;
var
  Parts: TStringList;
  i, j, t: LongInt;
  Payload, Bytes: AnsiString;
  PackIt: Boolean;
  Ticks: array of LongInt;
  NB: LongInt;
  Outp: TStringStream;
  W: Word;

  procedure Emit(Tick: LongInt; const Data: AnsiString);
  begin
    if NB >= Length(Ticks) then
      SetLength(Ticks, Length(Ticks) * 2 + 256);
    Ticks[NB] := Tick;
    Parts.Add(Data);
    Inc(NB);
  end;

begin
  Parts := TStringList.Create;
  Outp := TStringStream.Create('');
  try
    NB := 0;
    SetLength(Ticks, 0);
    i := 0;
    while i < D.NItems do
    begin
      if (D.Items[i].Rec >= 0) and not D.Items[i].Changed then
      begin
        j := i + 1;
        while (j < D.NItems) and (D.Items[j].Rec = D.Items[i].Rec) and not D.Items[j].Changed and
          (D.Items[j].Tick = D.Items[i].Tick) and (D.Items[j].K = D.Items[j - 1].K + 1) do
          Inc(j);
        if (D.Items[i].K = 0) and (j - i = D.Recs[D.Items[i].Rec].N) then
          Emit(D.Items[i].Tick, D.Recs[D.Items[i].Rec].Raw)
        else
        begin
          Payload := '';
          for t := i to j - 1 do
            Payload := Payload + D.Items[t].Msg;
          PackIt := D.Recs[D.Items[i].Rec].IsPacked or (Length(Payload) > PACK_OVER);
          if PackIt then
            Emit(D.Items[i].Tick, #$FF + DeflateAll(Payload))
          else
            Emit(D.Items[i].Tick, Payload);
        end;
        i := j;
        Continue;
      end;
      Payload := D.Items[i].Msg;
      PackIt := Length(Payload) > PACK_OVER;
      if (D.Items[i].Rec >= 0) and D.Recs[D.Items[i].Rec].IsPacked then
        PackIt := True;
      if PackIt then
        Emit(D.Items[i].Tick, #$FF + DeflateAll(Payload))
      else
        Emit(D.Items[i].Tick, Payload);
      Inc(i);
    end;
    Outp.WriteString(D.Head);
    j := 0;
    for t := 0 to D.Ticks do
    begin
      while (j < NB) and (Ticks[j] <= t) do
      begin
        Bytes := Parts[j];
        W := Length(Bytes);
        Outp.WriteBuffer(W, 2);
        if Bytes <> '' then
          Outp.WriteBuffer(Bytes[1], Length(Bytes));
        Inc(j);
      end;
      if t < D.Ticks then
      begin
        W := 1;
        Outp.WriteBuffer(W, 2);
      end;
    end;
    Result := Outp.DataString;
  finally
    Outp.Free;
    Parts.Free;
  end;
end;

{ ---------------- the cut ---------------- }

{ the player list with only the player (the others' slots emptied, the count 1), placed at X, Y }
function OnlyPlayer(const M: AnsiString; Num: LongInt; HasPos: Boolean; X, Y: Single): AnsiString;
var
  i, O, Kept: LongInt;
begin
  Result := M;
  Kept := 0;
  if Length(Result) < PL_POS + 8 * (MAX_PLAYERS + 1) then
    Exit;
  for i := 0 to MAX_PLAYERS - 1 do
  begin
    O := PL_NAMES + i * PL_NAME_LEN + 1;
    if i + 1 = Num then
    begin
      if not ((Result[O] = '0') and (Result[O + 1] = ' ')) then
        Kept := 1;
      Continue;
    end;
    if (Result[O] = '0') and (Result[O + 1] = ' ') then
      Continue;
    FillChar(Result[O], PL_NAME_LEN, 0);
    Result[O] := '0';
    Result[O + 1] := ' ';
  end;
  Result[PL_COUNT + 1] := Chr(Kept);
  if HasPos and (Kept = 1) then
  begin
    Move(X, Result[PL_POS + 8 * Num + 1], 4);
    Move(Y, Result[PL_POS + 8 * Num + 5], 4);
  end;
  Seal(Result);
end;

{ a thing held by somebody else is let go }
function FixThing(const M: AnsiString; Num: LongInt; out Fixed: Boolean): AnsiString;
begin
  Result := M;
  Fixed := False;
  if (B(M, 0) = ID_THING_TAKEN) and (Length(M) >= 7) and
     (B(M, 4) <> Num) and (B(M, 4) <> 255) then
  begin
    { A kit picked up by an omitted player disappears in the cut too. }
    Result[5] := #255;
    Seal(Result);
    Fixed := True;
    Exit;
  end;
  if ((B(M, 0) = ID_THING) or (B(M, 0) = ID_THING_MUST)) and (Length(M) >= 7) and (B(M, 6) <> 0) and
     (B(M, 6) <> Num) then
  begin
    Result[7] := #0;
    Seal(Result);
    Fixed := True;
  end;
end;

const
  { the kits a player picks up by touching them; the styles below are flags and weapons, which the cut leaves out }
  KIT_STYLES = [16..22];

function CutDemo(const Src: TDemo; Num, From, ToTick: LongInt; out Outp: TDemo): Boolean;
var
  i, Id, PB, T, N, CamTick, At: LongInt;
  M, F: AnsiString;
  IsRec, Fixed, HasPos: Boolean;
  PreList, PreVars, PreRec, PreJoin, PreSync, PreBeat: LongInt;
  Things: array[0..255] of LongInt;
  Mine: array[0..255] of LongInt;
  Keep: TDemo;
  X, Y: Single;
  LastMove, MvNum, MvTick, Oldest, j: LongInt;

  procedure KeepSame(Idx, Tick: LongInt);
  begin
    AddItem(Keep, Tick, Src.Items[Idx].Msg, Src.Items[Idx].Rec, Src.Items[Idx].K, False);
  end;

  procedure KeepNew(Idx, Tick: LongInt; const Msg: AnsiString);
  begin
    AddItem(Keep, Tick, Msg, Src.Items[Idx].Rec, Src.Items[Idx].K, True);
  end;

  procedure Head(Idx: LongInt; const Msg: AnsiString);
  begin
    AddItem(Outp, 0, Msg, Src.Items[Idx].Rec, Src.Items[Idx].K, True);
  end;

begin
  From := Max(0, From);
  ToTick := Min(Src.Ticks, ToTick);
  Result := ToTick > From;
  if not Result then
    Exit;
  PreList := -1; PreVars := -1; PreRec := -1; PreJoin := -1; PreSync := -1; PreBeat := -1;
  for i := 0 to 255 do
  begin
    Things[i] := -1;
    Mine[i] := -1;
  end;
  Keep.NItems := 0;
  SetLength(Keep.Items, 0);
  for i := 0 to Src.NItems - 1 do
  begin
    M := Src.Items[i].Msg;
    Id := B(M, 0);
    PB := PlayerByte(Id);
    if Src.Items[i].Tick < From then
    begin
      { the state of the game where the cut starts }
      case Id of
        ID_PLAYERS: PreList := i;
        ID_VARS: PreVars := i;
        ID_NEW_PLAYER:
          if NewPlayerOf(M, N) then PreRec := i
          else if N = Num then PreJoin := i;
        ID_SYNC: PreSync := i;
        ID_HEARTBEAT: PreBeat := i;
        ID_THING, ID_THING_MUST: Things[B(M, 3)] := i;
        ID_THING_TAKEN:
          if (Length(M) >= 7) and (B(M, 5) in KIT_STYLES) then
          begin
            N := Things[B(M, 3)];
            if (N >= 0) and (B(Src.Items[N].Msg, 5) = B(M, 5)) then Things[B(M, 3)] := -1;
          end;
      else
        if (PB >= 0) and (B(M, PB) = Num) then
        begin
          if Id = ID_DISCONNECT then
            FillChar(Mine, SizeOf(Mine), $FF)
          else
            Mine[Id] := i;
        end;
      end;
      Continue;
    end;
    if Src.Items[i].Tick > ToTick then
      Break;
    T := Src.Items[i].Tick - From;
    if Id = ID_PLAYERS then
    begin
      KeepNew(i, T, OnlyPlayer(M, Num, False, 0, 0));
      Continue;
    end;
    if Id = ID_NEW_PLAYER then
    begin
      IsRec := NewPlayerOf(M, N);
      if IsRec or (N = Num) then
        KeepSame(i, T);
      Continue;
    end;
    if Id = ID_CAMERA then
      Continue;
    if PB >= 0 then
    begin
      if B(M, PB) = Num then
        KeepSame(i, T);
      Continue;
    end;
    if (Id = ID_CHAT) or (Id = ID_FLAG_INFO) or
       ((Id = ID_THING_TAKEN) and ((Length(M) < 7) or not (B(M, 5) in KIT_STYLES))) then
      Continue;
    if (Id = ID_BULLET) and (B(M, 3) <> Num) then
      Continue;
    F := FixThing(M, Num, Fixed);
    if Fixed then
      KeepNew(i, T, F)
    else
      KeepSame(i, T);
  end;
  { the head of a cut that starts later: in the order of a first tick }
  Outp.Head := Src.Head;
  Outp.NItems := 0;
  SetLength(Outp.Items, 0);
  Outp.Recs := Src.Recs;
  Outp.NRecs := Src.NRecs;
  Outp.Ticks := ToTick - From;
  if From > 0 then
  begin
    LastMove := Max(Mine[ID_MOVE], Max(Mine[ID_SPRITE], Mine[ID_MAJOR]));
    HasPos := (LastMove >= 0) and MoveOf(Src.Items[LastMove].Msg, MvNum, X, Y, MvTick);
    if PreList >= 0 then Head(PreList, OnlyPlayer(Src.Items[PreList].Msg, Num, HasPos, X, Y));
    if PreRec >= 0 then Head(PreRec, Src.Items[PreRec].Msg);
    if PreJoin >= 0 then Head(PreJoin, Src.Items[PreJoin].Msg);
    for i := 0 to 255 do
      if Things[i] >= 0 then
        Head(Things[i], FixThing(Src.Items[Things[i]].Msg, Num, Fixed));
    if PreVars >= 0 then Head(PreVars, Src.Items[PreVars].Msg);
    if PreSync >= 0 then Head(PreSync, Src.Items[PreSync].Msg);
    if PreBeat >= 0 then Head(PreBeat, Src.Items[PreBeat].Msg);
    { Overlapping full, major and delta updates must reach the game in their
      recorded order, including messages packed into the same tick. }
    repeat
      Oldest := -1;
      for j := 0 to High(STATE_KINDS) do
      begin
        i := Mine[STATE_KINDS[j]];
        if (i >= 0) and ((Oldest < 0) or (i < Oldest)) then Oldest := i;
      end;
      if Oldest < 0 then Break;
      Head(Oldest, Src.Items[Oldest].Msg);
      Mine[B(Src.Items[Oldest].Msg, 0)] := -1;
    until False;
  end;
  { the camera on the player, first in the second tick (where the game's demos have it) }
  CamTick := Min(1, Outp.Ticks);
  At := Keep.NItems;
  for i := 0 to Keep.NItems - 1 do
    if Keep.Items[i].Tick >= CamTick then
    begin
      At := i;
      Break;
    end;
  for i := 0 to At - 1 do
    AddItem(Outp, Keep.Items[i].Tick, Keep.Items[i].Msg, Keep.Items[i].Rec, Keep.Items[i].K, Keep.Items[i].Changed);
  F := Chr(ID_CAMERA) + #0#0 + Chr(Num);
  Seal(F);
  AddItem(Outp, CamTick, F, -1, 0, True);
  for i := At to Keep.NItems - 1 do
    AddItem(Outp, Keep.Items[i].Tick, Keep.Items[i].Msg, Keep.Items[i].Rec, Keep.Items[i].K, Keep.Items[i].Changed);
end;

function CutDemoPlayer(const Demo: AnsiString; Num, From, ToTick: LongInt; out Cut, Why: AnsiString): Boolean;
var
  Src, Dst: TDemo;
begin
  Cut := '';
  Why := '';
  Result := False;
  if not ParseDemo(Demo, Src) then
  begin
    Why := 'not a demo';
    Exit;
  end;
  if not CutDemo(Src, Num, From, ToTick, Dst) then
  begin
    Why := 'nothing in the stretch';
    Exit;
  end;
  Cut := WriteDemo(Dst);
  Result := True;
end;

{ Read the already isolated runner. The container tick controls playback, including
  client F8 records with a zero server tick. Server ticks only align truncated cuts. }
function DemoRunMotion(const Demo, MapName: AnsiString; RunTicks: LongInt;
  const Tape: TTapeFrameArray; out Frames: TTapeFrameArray): Boolean;
var
  D: TDemo;
  i, Slot, Num, ServerTick, Start, T, Index, TapeIndex, Next, Samples, KeyAt, AngleAt, Stance: LongInt;
  OffsetVotes: array[0..DEMO_LEAD_TICKS] of LongInt;
  A: TTapeFrame;
  M, Name: AnsiString;
  X, Y, VX, VY, Angle: Single;
  GotMap, HavePose: Boolean;
begin
  Result := False;
  Frames := nil;
  if (RunTicks < 1) or (RunTicks >= ZREP_MAX_FRAMES) or not ParseDemo(Demo, D, True) then Exit;
  if (D.Ticks < RunTicks) or (D.Ticks > RunTicks + DEMO_LEAD_TICKS + DEMO_TAIL_TICKS) then Exit;
  Slot := 0;
  GotMap := False;
  for i := 0 to D.NItems - 1 do
  begin
    M := D.Items[i].Msg;
    case B(M, 0) of
      ID_PLAYERS: begin
        Name := Copy(M, 4, 16);
        if Pos(#0, Name) > 0 then SetLength(Name, Pos(#0, Name) - 1);
        { Map names in this protocol field occupy at most 16 bytes. }
        if not SameText(Name, Copy(MapName, 1, 16)) then Exit;
        GotMap := True;
      end;
      ID_CAMERA: begin
        Num := B(M, 3);
        if (Num < 1) or (Num > 32) or ((Slot <> 0) and (Num <> Slot)) then Exit;
        Slot := Num;
      end;
    end;
  end;
  if not GotMap or (Slot = 0) then Exit;
  Start := DEMO_LEAD_TICKS;
  if D.Ticks <> RunTicks + DEMO_LEAD_TICKS + DEMO_TAIL_TICKS then
  begin
    if Length(Tape) = 0 then Exit;
    FillChar(OffsetVotes, SizeOf(OffsetVotes), 0);
    for i := 0 to D.NItems - 1 do
      if MoveOf(D.Items[i].Msg, Num, X, Y, ServerTick) and (Num = Slot) and
         (ServerTick >= Tape[0].Tick) and (Int64(ServerTick) - Tape[0].Tick <= RunTicks) then
      begin
        T := D.Items[i].Tick - (ServerTick - Tape[0].Tick);
        if (T >= 0) and (T <= DEMO_LEAD_TICKS) then Inc(OffsetVotes[T]);
      end;
    for i := 0 to High(OffsetVotes) do
      if OffsetVotes[i] > OffsetVotes[Start] then Start := i;
    if (OffsetVotes[Start] = 0) or (Start + RunTicks > D.Ticks) then Exit;
  end;
  SetLength(Frames, RunTicks + 1);
  A := Default(TTapeFrame);
  Index := 0;
  TapeIndex := 0;
  Samples := 0;
  HavePose := False;
  for T := 0 to RunTicks do
  begin
    A.Pad := SDM_PREDICT;
    Stance := 0;
    while (Index < D.NItems) and (D.Items[Index].Tick <= Start + T) do
    begin
      M := D.Items[Index].Msg;
      Inc(Index);
      if not MoveOf(M, Num, X, Y, ServerTick) or (Num <> Slot) then Continue;
      VX := F32(M, 12);
      VY := F32(M, 16);
      if not ((Abs(Double(X)) <= 1000000) and (Abs(Double(Y)) <= 1000000) and
              (Abs(Double(VX)) <= 10000) and (Abs(Double(VY)) <= 10000)) then begin Frames := nil; Exit; end;
      case B(M, 0) of
        ID_MOVE: begin KeyAt := 20; AngleAt := 22; end;
        ID_MAJOR: begin KeyAt := 26; AngleAt := 24; Stance := B(M, 25); end;
      else begin KeyAt := 22; AngleAt := 20; Stance := B(M, 21); end;
      end;
      A.X := X; A.Y := Y; A.VX := VX; A.VY := VY;
      A.Keys := B(M, KeyAt) or (B(M, KeyAt + 1) shl 8);
      Angle := (B(M, AngleAt) - 128) * (2 * Pi / 256);
      A.AimX := EnsureRange(Round(X + 100 * Cos(Angle)), Low(SmallInt), High(SmallInt));
      A.AimY := EnsureRange(Round(Y + 100 * Sin(Angle)), Low(SmallInt), High(SmallInt));
      A.Pad := SDM_UPDATE;
      HavePose := True;
    end;
    if not HavePose then Continue;
    if A.Pad = SDM_UPDATE then Inc(Samples);
    A.Tick := T;
    A.State := TF_VEL;
    if Stance in [1, 2, 4] then
    begin
      A.Pad := A.Pad or SDM_STANCE;
      if Stance = 4 then A.State := A.State or TF_PRONE;
      if Stance = 2 then A.State := A.State or TF_CROUCH;
    end;
    if Length(Tape) > 0 then
    begin
      while (TapeIndex < High(Tape)) and (Int64(Tape[TapeIndex + 1].Tick) - Tape[0].Tick <= T) do Inc(TapeIndex);
      A.State := A.State or (Tape[TapeIndex].State and TF_FLAG);
      if Int64(Tape[TapeIndex].Tick) - Tape[0].Tick = T then
        A.State := A.State or (Tape[TapeIndex].State and TF_JUMPS);
    end;
    Frames[T] := A;
  end;
  if Samples < 2 then begin Frames := nil; Exit; end;
  Next := 0;
  while Frames[Next].Pad = 0 do Inc(Next);
  { Start the actor at its first known pose, even if the cut starts before the first snapshot. }
  for T := 0 to Next - 1 do
  begin
    Frames[T] := Frames[Next]; Frames[T].Tick := T;
    Frames[T].State := TF_VEL;
    Frames[T].Pad := SDM_PREDICT; Frames[T].VX := 0; Frames[T].VY := 0; Frames[T].Keys := 0;
  end;
  Result := True;
end;

{ the runner (by the most moves at the tape's ticks where the tape's soldier is) and the frame of the demo
  of a server's tick }
function CutRunDemo(const Demo, Zrep: AnsiString; out Cut, Why: AnsiString): Boolean;
var
  Info: TZrepInfo;
  F: TTapeFrameArray;
  Src, Dst: TDemo;
  Votes: array[0..255] of LongInt;
  OffVotes: TStringList;
  i, k, Num, Tick, Best, Off, Lo, Hi, Mid, n: LongInt;
  X, Y: Single;
  S: AnsiString;
begin
  Cut := '';
  Why := '';
  Result := False;
  if not ZrepDecode(Zrep, Info, F) or (Length(F) < 2) then
  begin
    Why := 'the tape cannot be read';
    Exit;
  end;
  if not ParseDemo(Demo, Src) then
  begin
    Why := 'not a demo';
    Exit;
  end;
  FillChar(Votes, SizeOf(Votes), 0);
  OffVotes := TStringList.Create;
  try
    OffVotes.Sorted := True;
    for i := 0 to Src.NItems - 1 do
    begin
      if not MoveOf(Src.Items[i].Msg, Num, X, Y, Tick) then
        Continue;
      if (Tick < F[0].Tick) or (Tick > F[High(F)].Tick) then
        Continue;
      { the tape's frame of that tick }
      Lo := 0;
      Hi := High(F);
      while Lo < Hi do
      begin
        Mid := (Lo + Hi) div 2;
        if F[Mid].Tick < Tick then Lo := Mid + 1 else Hi := Mid;
      end;
      if F[Lo].Tick <> Tick then
        Continue;
      if (Abs(F[Lo].X - X) < 1) and (Abs(F[Lo].Y - Y) < 1) then
      begin
        Inc(Votes[Num and 255]);
        S := IntToStr(Num) + ':' + IntToStr(Src.Items[i].Tick - Tick);
        k := OffVotes.IndexOf(S);
        if k < 0 then
          OffVotes.AddObject(S, TObject(PtrInt(1)))
        else
          OffVotes.Objects[k] := TObject(PtrInt(OffVotes.Objects[k]) + 1);
      end;
    end;
    Best := -1;
    for i := 1 to 255 do
      if (Votes[i] > 0) and ((Best < 0) or (Votes[i] > Votes[Best])) then
        Best := i;
    if (Best < 0) or (Votes[Best] < 10) then
    begin
      Why := 'the runner is not in the demo';
      Exit;
    end;
    { the frame of the demo less the server's tick: the same for the whole demo (one frame a tick) }
    Off := 0;
    n := -1;
    for k := 0 to OffVotes.Count - 1 do
      if (Copy(OffVotes[k], 1, Pos(':', OffVotes[k]) - 1) = IntToStr(Best)) and (PtrInt(OffVotes.Objects[k]) > n) then
      begin
        n := PtrInt(OffVotes.Objects[k]);
        Off := StrToIntDef(Copy(OffVotes[k], Pos(':', OffVotes[k]) + 1, MaxInt), 0);
      end;
  finally
    OffVotes.Free;
  end;
  if not CutDemo(Src, Best, F[0].Tick + Off - DEMO_LEAD_TICKS, F[High(F)].Tick + Off + DEMO_TAIL_TICKS, Dst) then
  begin
    Why := 'the run is not in the demo';
    Exit;
  end;
  Cut := WriteDemo(Dst);
  Result := True;
end;

{ ---------------- the thread ---------------- }

type
  TCutJob = record
    RunId: LongInt;
    DemoPath, ZrepPath, OutPath: AnsiString;
    NextMs: Int64;
    Tries: LongInt;
    WriteTries: LongInt;  { 7.7.0: writes of the cut demo that failed }
  end;

  TDemoCutter = class(TThread)
  protected
    procedure Execute; override;
  end;

var
  Lock: TRTLCriticalSection;
  Jobs: array of TCutJob;
  NJobs: LongInt = 0;
  Messages: TStringList = nil;
  CutDone: array of LongInt;  { 7.8.1: the runs whose demo was written, for the engine }
  NCutDone: LongInt = 0;
  Given: TStringList = nil;   { the runs cut or given up (not asked again) }
  Cutter: TDemoCutter = nil;
  Wake: PRTLEvent = nil;
  LockMade: Boolean = False;

const
  { a demo that cannot be read for so long (the map runs on): the next map start tries again }
  MAX_TRIES = 360;
  { a replay that is not there may still wait for the store's thread: looked for so often again }
  ZREP_TRIES = 3;
  { 7.7.0: a cut demo that cannot be written is tried again so often (5 minutes), then at the next map start }
  WRITE_TRIES = 15;

procedure MakeLock;
begin
  if LockMade then
    Exit;
  InitCriticalSection(Lock);
  LockMade := True;
end;

procedure Say(const Msg: AnsiString);
begin
  EnterCriticalSection(Lock);
  try
    Messages.Add(Msg);
  finally
    LeaveCriticalSection(Lock);
  end;
end;

procedure TDemoCutter.Execute;
var
  Job: TCutJob;
  Found: Boolean;
  i: LongInt;
  Demo, Zrep, Cut, Why: AnsiString;
begin
  GuardWorkerThread;
  while not Terminated do
  begin
    RTLEventWaitFor(Wake, 5000);
    RTLEventResetEvent(Wake);
    while not Terminated do
    begin
      Found := False;
      EnterCriticalSection(Lock);
      try
        for i := 0 to NJobs - 1 do
          if Jobs[i].NextMs <= MonoMs then
          begin
            Job := Jobs[i];
            Jobs[i] := Jobs[NJobs - 1];
            Dec(NJobs);
            Found := True;
            Break;
          end;
      finally
        LeaveCriticalSection(Lock);
      end;
      if not Found then
      begin
        { a demo of a long map takes megabytes: none is held until the next cut }
        Demo := '';
        Zrep := '';
        Cut := '';
        Break;
      end;
      if FileExists(Job.OutPath) then
        Continue;
      { the replay first: without it the demo, a big file, is read for nothing. The demo of the map that runs is the
        server's: read once it let it go }
      if not ReadWholeFile(Job.ZrepPath, Zrep, ZREP_MAX_BYTES) or
         not ReadWholeFile(Job.DemoPath, Demo, MAX_CUT_BYTES) then
      begin
        Inc(Job.Tries);
        Why := '';
        if (FileSizeOf(Job.DemoPath) > MAX_CUT_BYTES) or (FileSizeOf(Job.ZrepPath) > ZREP_MAX_BYTES) then
          Why := 'recording exceeds the input size limit'
        else if not FileExists(Job.DemoPath) then
          Why := 'file not found'
        else if not FileExists(Job.ZrepPath) and (Job.Tries > ZREP_TRIES) then
          Why := 'no replay file';
        { the demo or the replay is gone: never again; still the server's after so long (a long map): the next map
          start asks again }
        if Why <> '' then
        begin
          Say(Format('the demo of run #%d: %s (%s), given up', [Job.RunId, ExtractFileName(Job.DemoPath), Why]));
          EnterCriticalSection(Lock);
          try
            Given.Add(IntToStr(Job.RunId));
          finally
            LeaveCriticalSection(Lock);
          end;
          Continue;
        end;
        if Job.Tries >= MAX_TRIES then
        begin
          Say(Format('the demo of run #%d: %s cannot be read, the next map start tries again',
            [Job.RunId, ExtractFileName(Job.DemoPath)]));
          Continue;
        end;
        Job.NextMs := MonoMs + DemoRetryMs;
        EnterCriticalSection(Lock);
        try
          if NJobs >= Length(Jobs) then
            SetLength(Jobs, NJobs * 2 + 8);
          Jobs[NJobs] := Job;
          Inc(NJobs);
        finally
          LeaveCriticalSection(Lock);
        end;
        Continue;
      end;
      try
        if CutRunDemo(Demo, Zrep, Cut, Why) then
        begin
          ForceDirectories(ExtractFileDir(Job.OutPath));
          if WriteFileAtomic(Job.OutPath, Cut) then
          begin
            Say(Format('the demo of run #%d: %s (%d KB)', [Job.RunId, ExtractFileName(Job.OutPath), (Length(Cut) + 1023) div 1024]));
            DemoCutterDone(Job.RunId);
          end
          else
          begin
            { a write that failed (a full disk, a folder without rights) is no run given up: tried again
              every 20 s for 5 minutes, then at the next map start (not in Given) }
            Inc(Job.WriteTries);
            if Job.WriteTries < WRITE_TRIES then
            begin
              if Job.WriteTries = 1 then
                Say(Format('the demo of run #%d: %s cannot be written, trying again', [Job.RunId, Job.OutPath]));
              Job.NextMs := MonoMs + DemoRetryMs;
              EnterCriticalSection(Lock);
              try
                if NJobs >= Length(Jobs) then
                  SetLength(Jobs, NJobs * 2 + 8);
                Jobs[NJobs] := Job;
                Inc(NJobs);
              finally
                LeaveCriticalSection(Lock);
              end;
            end
            else
              Say(Format('the demo of run #%d: %s cannot be written, the next map start tries again',
                [Job.RunId, Job.OutPath]));
            Continue;
          end;
        end
        else if DemoCancel <> 0 then
          Exit  { stopped by the shutdown: not given up, the next map start asks again }
        else
          Say(Format('the demo of run #%d: %s (%s)', [Job.RunId, Why, ExtractFileName(Job.DemoPath)]));
      except
        on E: Exception do
          Say(Format('the demo of run #%d: %s', [Job.RunId, E.Message]));
      end;
      EnterCriticalSection(Lock);
      try
        Given.Add(IntToStr(Job.RunId));
      finally
        LeaveCriticalSection(Lock);
      end;
    end;
  end;
end;

procedure DemoCutterStart;
begin
  if Cutter <> nil then
    Exit;
  MakeLock;
  if Messages = nil then
    Messages := TStringList.Create;
  if Given = nil then
  begin
    Given := TStringList.Create;
    Given.Sorted := True;
    Given.Duplicates := dupIgnore;
  end;
  Wake := RTLEventCreate;
  Cutter := TDemoCutter.Create(False);
end;

procedure DemoCutterStop;
begin
  if Cutter = nil then
    Exit;
  Cutter.Terminate;
  RTLEventSetEvent(Wake);
  Cutter.WaitFor;
  FreeAndNil(Cutter);
  RTLEventDestroy(Wake);
  Wake := nil;
end;

procedure DemoCutterAdd(RunId: LongInt; const DemoPath, ZrepPath, OutPath: AnsiString);
var
  i: LongInt;
begin
  if Cutter = nil then
    Exit;
  EnterCriticalSection(Lock);
  try
    if Given.IndexOf(IntToStr(RunId)) >= 0 then
      Exit;
    for i := 0 to NJobs - 1 do
      if Jobs[i].RunId = RunId then
        Exit;
    if NJobs >= Length(Jobs) then
      SetLength(Jobs, NJobs * 2 + 8);
    Jobs[NJobs].RunId := RunId;
    Jobs[NJobs].DemoPath := DemoPath;
    Jobs[NJobs].ZrepPath := ZrepPath;
    Jobs[NJobs].OutPath := OutPath;
    Jobs[NJobs].NextMs := 0;
    Jobs[NJobs].Tries := 0;
    Jobs[NJobs].WriteTries := 0;
    Inc(NJobs);
  finally
    LeaveCriticalSection(Lock);
  end;
  RTLEventSetEvent(Wake);
end;

function DemoCutterTake(out Msg: AnsiString): Boolean;
begin
  Msg := '';
  Result := False;
  if not LockMade or (Messages = nil) then
    Exit;
  EnterCriticalSection(Lock);
  try
    Result := Messages.Count > 0;
    if Result then
    begin
      Msg := Messages[0];
      Messages.Delete(0);
    end;
  finally
    LeaveCriticalSection(Lock);
  end;
end;

procedure DemoCutterDone(RunId: LongInt);
begin
  MakeLock;
  EnterCriticalSection(Lock);
  try
    if NCutDone >= Length(CutDone) then
      SetLength(CutDone, NCutDone * 2 + 8);
    CutDone[NCutDone] := RunId;
    Inc(NCutDone);
  finally
    LeaveCriticalSection(Lock);
  end;
end;

function DemoCutterTakeDone(out RunId: LongInt): Boolean;
begin
  RunId := 0;
  Result := False;
  if not LockMade then
    Exit;
  EnterCriticalSection(Lock);
  try
    Result := NCutDone > 0;
    if Result then
    begin
      Dec(NCutDone);
      RunId := CutDone[NCutDone];
    end;
  finally
    LeaveCriticalSection(Lock);
  end;
end;

finalization
  DemoCutterStop;
  FreeAndNil(Messages);
  FreeAndNil(Given);
  CutDone := nil;
  if LockMade then
    DoneCriticalSection(Lock);
end.
