unit zs_climb_replay;

{ The replay of a climb run (.zrep): what the soldier did in every tick of the run, read from the
  server's memory on the game thread (zs_climb_live keeps a tape of every climber) and written when
  the server records a timed finish.

  The file (little endian):
    'ZREP', version (u16: 2, or 1 without the speeds), flags (u16, 1 = the frames are deflated)
    run (u32), account (u32), mode (u8), ticks of the run (u32), first tick (u32), date (f64, days
    since 1899-12-30), loads (u16), saves (u16), frames (u32)
    map name, player name: each a length (u8) and the bytes (the server's code page)
    the length of the frames before (u32) and after deflate (u32), the frames
  A frame:
    the ticks since the last frame (u8; 0 = a full frame follows: tick u32, x i32, y i32), else the
    move since the last frame (dx i16, dy i16); x and y are in 1/8 pixel
    keys (u16: left 1, right 2, up 4, crouch 8, fire 16, jets 32, grenade 64, change 128, throw 256,
    reload 512, prone 1024, flag throw 2048), aim x (i16), aim y (i16), state (u8: TF_*), and from
    version 2 the soldier's speed as the server had it (vx i16, vy i16, in 1/256 pixel a tick)
  A frame that jumped (a respawn of a load in SAVE mode) has TF_SPAWN, the first frame after a teleport or a
  launch pad of the map (zs_tele) TF_TELE. }

{$mode objfpc}{$H+}
{$Q-}{$R-}

interface

uses
  SysUtils, Classes, Math, zstream, zs_geo, zs_types;

const
  TF_GROUND = 1;
  TF_CROUCH = 2;
  TF_PRONE = 4;
  TF_RIGHT = 8;
  TF_FLAG = 16;
  TF_SPAWN = 32;     { the first frame after a respawn: its jump is no move }
  TF_VEL = 64;       { VX, VY hold the soldier's speed (a replay of version 1 has none) }
  TF_TELE = 128;     { the first frame after a move or a velocity of a tele object (the run's events say which) }
  { a frame after which the way is no move of the soldier (a replay bot is put there, nothing is averaged over it) }
  TF_JUMPS = TF_SPAWN or TF_TELE;
  { Runtime only, in TTapeFrame.Pad. The demo player applies the last snapshot of a
    tick and lets Soldat advance the soldier until the next recorded update. }
  SDM_UPDATE = 1;
  SDM_PREDICT = 2;
  SDM_STANCE = 4;    { beside SDM_UPDATE: a full or major snapshot supplied the stance this tick }

  ZREP_VERSION = 2;
  ZREP_MAX_BYTES = 64 * 1024 * 1024;
  ZREP_MAX_FRAMES = 180 * 60 * 60 + 1;  { ReplayMaxMinutes at 60 ticks per second }
  { 1/256 pixel a tick: a speed up to 128 pixels a tick }
  VEL_SCALE = 256;

type
  TTapeFrame = zs_types.TTapeFrame;
  PTapeFrame = ^TTapeFrame;
  TTapeFrameArray = zs_types.TTapeFrameArray;
  { Skip[k]: the step from frame k - 1 to frame k is an official teleport (zs_tele.TeleOfficialSteps) }
  TTapeSkip = array of Boolean;

  TZrepInfo = record
    RunId, AccountId, Mode, Ticks, StartTick, Loads, Saves: LongInt;
    Date: Double;
    MapName, PlayerName: AnsiString;
  end;

{ the frames handed over by the game thread (CL_TAPE) }
function RecordedFrames(const E: TZSEvent): TTapeFrameArray;
{ a zlib stream, for the frames and the messages of a demo }
function Deflate(const S: AnsiString): AnsiString;
function ZrepEncode(const Info: TZrepInfo; const F: TTapeFrameArray): AnsiString;
function ZrepDecode(const Data: AnsiString; out Info: TZrepInfo; out F: TTapeFrameArray): Boolean;
{ the longest move between two ticks that follow each other, in pixels (respawns left out) }
function TapeMaxStep(const F: TTapeFrameArray; Geo: TGeoMap = nil; const Skip: TTapeSkip = nil): Single;
function TapeRouteFlags(const F: TTapeFrameArray; Geo: TGeoMap; const Skip: TTapeSkip = nil): LongInt;
{ the way of a run without the server's corrections: the server moves a human between the packets
  of his game and puts him where his game says when one comes, so a packet a tick early or late is
  a step of nothing or two steps in the server's memory (checked against a demo of the player's
  own game: about one tick in five). A triangle of 7 ticks over the places takes them out (one
  tick in 300 left) and keeps the way within a pixel of the game's; a respawn, a gap or a jump
  longer than 40 pixels is never averaged over. The speeds (TF_VEL) are averaged the same way. The
  file keeps what the server had. }
function TapeSmoothed(const F: TTapeFrameArray): TTapeFrameArray;

implementation

uses zs_climbrec;

{ In the opening snapshot window the server can first publish the old position,
  then the new spawn. The marker, low movement speed and a stationary landing
  distinguish this correction from an ordinary jump later in a run. }
function OpeningCorrection(const F: TTapeFrameArray; K: LongInt; Geo: TGeoMap): Boolean;
const ReloadKey = 512;
var J: LongInt;
begin
  Result := False;
  if (K < 1) or (K >= High(F)) or (K > 24) then Exit;
  { A delayed respawn can arrive while the old soldier is already moving.
    Require the destination to match an active player spawn in this map. }
  if Assigned(Geo) and Geo.Loaded and (K + 2 <= High(F)) and
     ((F[0].State and TF_SPAWN <> 0) or (F[0].Keys and ReloadKey <> 0)) and
     (F[K].Tick-F[0].Tick=K) and (F[K].Tick-F[K-1].Tick=1) and
     (F[K+1].Tick=F[K].Tick+1) and (F[K+2].Tick=F[K].Tick+2) and
     (F[K].State and TF_VEL <> 0) and (Max(Abs(F[K].VX),Abs(F[K].VY))<=1) and
     (Sqr(F[K].X-F[K-1].X)+Sqr(F[K].Y-F[K-1].Y)>=1600) and
     (Max(Abs(F[K+1].X-F[K].X),Abs(F[K+1].Y-F[K].Y))<=1.5) and
     (Max(Abs(F[K+2].X-F[K+1].X),Abs(F[K+2].Y-F[K+1].Y))<=1.5) then
    for J := 0 to Geo.SpawnCount-1 do
      if (Geo.SpawnStyle(J) in [0,1,2]) and
         (Sqr(F[K].X-Geo.SpawnX(J)) + Sqr(F[K].Y-Geo.SpawnY(J)) <= 36) then Exit(True);
  if K > 6 then Exit;
  if ((F[0].State and TF_SPAWN = 0) and
      ((K > 3) or (F[0].Keys and ReloadKey = 0) or (F[K].Keys and ReloadKey = 0) or
       (Abs(F[K].VX) > 0.125) or (Abs(F[K].VY) > 0.25) or
       (Abs(F[K+1].X-F[K].X) > 0.5) or (Abs(F[K+1].Y-F[K].Y) > 0.5))) or (F[K].Tick-F[0].Tick <> K) or
     (F[K+1].Tick <> F[K].Tick+1) or (F[K].State and TF_VEL = 0) then Exit;
  for J := 1 to K-1 do
    if (Abs(F[J].X-F[0].X)>4) or (Abs(F[J].Y-F[0].Y)>4) then Exit;
  Result := (Abs(F[K].VX)<2) and (Abs(F[K].VY)<2) and
    (Abs(F[K+1].X-F[K].X)<3) and (Abs(F[K+1].Y-F[K].Y)<3);
end;

{ A narrow wall can be traversed between two clear positions without spending
  three ticks five pixels deep. Check a strip across that actual contact.
  Its two ends must be clear across the strip and its middle must be solid
  across it. Following a floor or brushing a corner doesn't meet that test. }
function CrossedWall(const F: TTapeFrameArray; A, B: LongInt; Geo: TGeoMap): Boolean;
var DX,DY,L,NX,NY,X,Y: Single;
    I,Steps,SolidSteps: LongInt;
  function Solid(PX,PY: Single): Boolean;
  begin Result:=Geo.PointSolid(PX,PY,GR_ORDINARY_WALL,0) end;
  function ClearEnd(PX,PY: Single): Boolean;
  begin Result:=not (Solid(PX,PY) or Solid(PX+NX,PY+NY) or Solid(PX-NX,PY-NY)) end;
begin
  Result:=False;
  if (A<0) or (B-A<4) or (B-A>32) then Exit;
  DX:=F[B].X-F[A].X; DY:=F[B].Y-F[A].Y;
  L:=Sqrt(DX*DX+DY*DY);
  if (L<10) or (L>80) then Exit;
  NX:=-3*DY/L; NY:=3*DX/L;
  if not (ClearEnd(F[A].X,F[A].Y) and ClearEnd(F[B].X,F[B].Y)) then Exit;
  for I:=A+1 to B-1 do
    if Abs((F[I].X-F[A].X)*DY-(F[I].Y-F[A].Y)*DX)>9*L then Exit;
  Steps:=Ceil(L/2); SolidSteps:=0;
  for I:=1 to Steps-1 do begin
    X:=F[A].X+DX*I/Steps; Y:=F[A].Y+DY*I/Steps;
    if Solid(X,Y) and Solid(X+NX,Y+NY) and Solid(X-NX,Y-NY) then begin
      Inc(SolidSteps);
      if (SolidSteps-1)*L/Steps>=6 then Exit(True);
    end else SolidSteps:=0;
  end;
end;

function TapeRouteFlags(const F: TTapeFrameArray; Geo: TGeoMap; const Skip: TTapeSkip): LongInt;
var K, Fast, Inside, Samples, Contact, ClearTicks, ContactTicks: LongInt;
    X,Y,DX,DY,WallX,WallY,SpeedX,SpeedY: Single;
    HasGeo: Boolean;
begin
  Result := 0;
  Fast := 0; Inside := 0; WallX := 0; WallY := 0; SpeedX := 0; SpeedY := 0;
  HasGeo := Assigned(Geo) and Geo.Loaded;
  Samples := 0; Contact := -1; ClearTicks := 0; ContactTicks := 0;
  for K := 1 to High(F) do begin
    X := F[K].X; Y := F[K].Y;
    DX := X-F[K-1].X; DY := Y-F[K-1].Y;
    if (F[K].Tick-F[K-1].Tick <> 1) or (F[K].State and TF_SPAWN <> 0) or ((K < Length(Skip)) and Skip[K]) or
       OpeningCorrection(F,K,Geo) or (Max(Abs(DX),Abs(DY))>40) then begin
      Fast := 0; Inside := 0; Contact := -1; Continue;
    end;
    Inc(Samples);
    { Soldat clamps each velocity component to 11 pixels/tick. Require both
      sustained native velocity and net displacement across a full packet interval. }
    if (F[K].State and TF_VEL <> 0) and (Max(Abs(F[K].VX),Abs(F[K].VY))>12) then begin
      if Fast=0 then begin SpeedX := F[K-1].X; SpeedY := F[K-1].Y end;
      Inc(Fast);
      if (Fast>=8) and (Max(Abs(X-SpeedX),Abs(Y-SpeedY))>12*Fast) then
        Result := Result or CRF_EXTENDED;
    end else Fast := 0;
    if HasGeo and (Result and CRF_EXPLOITED = 0) then begin
      if Geo.PointSolid(X,Y,GR_ORDINARY_WALL,0) then begin
        if Contact<0 then begin Contact:=K-1; ContactTicks:=0 end;
        Inc(ContactTicks);
        ClearTicks:=0;
      end else if Contact>=0 then begin
        Inc(ClearTicks);
        if (ContactTicks>=3) and CrossedWall(F,Contact,K,Geo) then Result:=Result or CRF_EXPLOITED;
        { A point exactly on a shared edge may be outside both triangles. }
        if ClearTicks>=3 then Contact:=-1;
      end;
    end;
    if HasGeo and (Result and CRF_EXPLOITED = 0) and
       Geo.PointSolid(X,Y,GR_ORDINARY_WALL,0) and
       Geo.PointSolid(X-4,Y,GR_ORDINARY_WALL,0) and Geo.PointSolid(X+4,Y,GR_ORDINARY_WALL,0) and
       Geo.PointSolid(X,Y-5,GR_ORDINARY_WALL,0) and Geo.PointSolid(X,Y+5,GR_ORDINARY_WALL,0) then begin
      if Inside=0 then begin WallX:=X; WallY:=Y end;
      Inc(Inside);
      if (Inside>=3) and (Sqr(X-WallX)+Sqr(Y-WallY)>=100) then Result:=Result or CRF_EXPLOITED;
    end else Inside := 0;
  end;
  if HasGeo and (Samples >= 3) then Result := Result or CRF_CLASSIFIED;
end;

function RecordedFrames(const E: TZSEvent): TTapeFrameArray;
begin
  Result := Copy(E.Tape, E.I[2], E.I[3]);
end;

{ A jump that brought him nothing, close to a respawn: back to its place, once more to where he was before it (a packet
  his own game sent before it heard of it), or to a start - his own game puts whoever leaves the map there, until the
  server has respawned him. }
function UndoneStep(const F: TTapeFrameArray; K: LongInt; Geo: TGeoMap): Boolean;
const
  SOON = 30;
  AROUND = 48;
var
  J, S: LongInt;

  function At(X, Y: Single): Boolean;
  begin
    Result := (Abs(F[K].X - X) <= AROUND) and (Abs(F[K].Y - Y) <= AROUND);
  end;

begin
  Result := False;
  { the respawn before it; the first frame of the tape is none (OpeningCorrection) }
  S := K - 1;
  while (S > 0) and (F[S].State and TF_SPAWN = 0) and (F[K].Tick - F[S].Tick <= SOON) do
    Dec(S);
  if (S > 0) and ((F[S].State and TF_SPAWN = 0) or (F[K].Tick - F[S].Tick > SOON)) then
    S := 0;
  if (S > 0) and (At(F[S].X, F[S].Y) or At(F[S - 1].X, F[S - 1].Y)) then
    Exit(True);
  { or the one after it }
  J := K + 1;
  while (S = 0) and (J <= High(F)) and (F[J].Tick - F[K].Tick <= SOON) do
  begin
    if F[J].State and TF_SPAWN <> 0 then
      S := J;
    Inc(J);
  end;
  if (S > 0) and Assigned(Geo) and Geo.Loaded then
    for J := 0 to Geo.SpawnCount - 1 do
      if (Geo.SpawnStyle(J) in [0..4]) and At(Geo.SpawnX(J), Geo.SpawnY(J)) then
        Exit(True);
end;

function TapeMaxStep(const F: TTapeFrameArray; Geo: TGeoMap; const Skip: TTapeSkip): Single;
var
  k: LongInt;
  D: Single;
begin
  Result := 0;
  for k := 1 to High(F) do
    if (F[k].Tick - F[k - 1].Tick = 1) and (F[k].State and TF_SPAWN = 0) and not ((k < Length(Skip)) and Skip[k]) and
       not OpeningCorrection(F,k,Geo) then
    begin
      D := Sqrt(Sqr(F[k].X - F[k - 1].X) + Sqr(F[k].Y - F[k - 1].Y));
      if (D > Result) and ((D <= 40) or not UndoneStep(F, k, Geo)) then
        Result := D;
    end;
end;

function TapeSmoothed(const F: TTapeFrameArray): TTapeFrameArray;
const
  HALF = 3;
  JUMP = 40;
var
  n, k, j, h, w, Sw: LongInt;
  Cut: array of Boolean;
  SX, SY, VX, VY: Double;
  Vel: Boolean;
begin
  n := Length(F);
  Result := Copy(F);
  if n < 3 then
    Exit;
  { Cut[k]: no average reaches from frame k - 1 to frame k }
  SetLength(Cut, n);
  Cut[0] := True;
  for k := 1 to n - 1 do
    Cut[k] := (F[k].Tick - F[k - 1].Tick <> 1) or (F[k].State and TF_JUMPS <> 0) or
      (Abs(F[k].X - F[k - 1].X) > JUMP) or (Abs(F[k].Y - F[k - 1].Y) > JUMP);
  for k := 1 to n - 2 do
  begin
    { the widest triangle around k that crosses no cut and stays inside the tape }
    h := 0;
    while (h < HALF) and (k - h - 1 >= 0) and (k + h + 1 <= n - 1) and not Cut[k - h] and not Cut[k + h + 1] do
      Inc(h);
    if h = 0 then
      Continue;
    SX := 0;
    SY := 0;
    VX := 0;
    VY := 0;
    Sw := 0;
    Vel := True;
    for j := k - h to k + h do
    begin
      w := h + 1 - Abs(j - k);
      SX := SX + w * F[j].X;
      SY := SY + w * F[j].Y;
      VX := VX + w * F[j].VX;
      VY := VY + w * F[j].VY;
      Vel := Vel and (F[j].State and TF_VEL <> 0);
      Inc(Sw, w);
    end;
    Result[k].X := SX / Sw;
    Result[k].Y := SY / Sw;
    if Vel then
    begin
      Result[k].VX := VX / Sw;
      Result[k].VY := VY / Sw;
    end;
  end;
end;

function VelWord(V: Single): SmallInt;
var
  R: Int64;
begin
  if IsNan(V) or IsInfinite(V) then
    Exit(0);
  R := Round(Double(V) * VEL_SCALE);
  if R > 32767 then
    R := 32767;
  if R < -32767 then
    R := -32767;
  Result := SmallInt(R);
end;

type
  TBuf = record
    S: AnsiString;
    N: LongInt;
  end;

procedure Put(var B: TBuf; const Src; Len: LongInt);
begin
  if B.N + Len > Length(B.S) then
    SetLength(B.S, (B.N + Len) * 2 + 256);
  Move(Src, B.S[B.N + 1], Len);
  Inc(B.N, Len);
end;

procedure PutU8(var B: TBuf; V: LongInt);
var
  X: Byte;
begin
  X := Byte(V);
  Put(B, X, 1);
end;

procedure PutU16(var B: TBuf; V: LongInt);
var
  X: Word;
begin
  X := Word(V);
  Put(B, X, 2);
end;

procedure PutI32(var B: TBuf; V: LongInt);
begin
  Put(B, V, 4);
end;

procedure PutName(var B: TBuf; const T: AnsiString);
var
  C: AnsiString;
begin
  C := Copy(T, 1, 255);
  PutU8(B, Length(C));
  if C <> '' then
    Put(B, C[1], Length(C));
end;

function Deflate(const S: AnsiString): AnsiString;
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

function Inflate(const S: AnsiString; RawLen: LongInt): AnsiString;
var
  Src: TStringStream;
  D: TDecompressionStream;
  Extra: Byte;
begin
  Result := '';
  SetLength(Result, RawLen);
  Src := TStringStream.Create(S);
  try
    D := TDecompressionStream.Create(Src);
    try
      if RawLen > 0 then D.ReadBuffer(Result[1], RawLen);
      if D.Read(Extra, 1) <> 0 then
        raise EStreamError.Create('Replay exceeds its declared frame length');
    finally
      D.Free;
    end;
  finally
    Src.Free;
  end;
end;

function ZrepEncode(const Info: TZrepInfo; const F: TTapeFrameArray): AnsiString;
var
  H, B: TBuf;
  k, PX, PY, IX, IY, DX, DY, PT, DT: LongInt;
  Packed_: AnsiString;
  Dbl: Double;
  Sx, Sy: SmallInt;
begin
  B.S := '';
  B.N := 0;
  PT := 0;
  PX := 0;
  PY := 0;
  for k := 0 to High(F) do
  begin
    IX := Round(F[k].X * 8);
    IY := Round(F[k].Y * 8);
    DT := F[k].Tick - PT;
    DX := IX - PX;
    DY := IY - PY;
    if (k = 0) or (DT < 1) or (DT > 255) or (Abs(DX) > 32767) or (Abs(DY) > 32767) then
    begin
      PutU8(B, 0);
      PutI32(B, F[k].Tick);
      PutI32(B, IX);
      PutI32(B, IY);
    end
    else
    begin
      PutU8(B, DT);
      Sx := DX;
      Sy := DY;
      Put(B, Sx, 2);
      Put(B, Sy, 2);
    end;
    PutU16(B, F[k].Keys);
    Put(B, F[k].AimX, 2);
    Put(B, F[k].AimY, 2);
    PutU8(B, F[k].State);
    Sx := VelWord(F[k].VX);
    Sy := VelWord(F[k].VY);
    Put(B, Sx, 2);
    Put(B, Sy, 2);
    PT := F[k].Tick;
    PX := IX;
    PY := IY;
  end;
  Packed_ := Deflate(Copy(B.S, 1, B.N));
  H.S := '';
  H.N := 0;
  Put(H, PAnsiChar('ZREP')^, 4);
  PutU16(H, ZREP_VERSION);
  PutU16(H, 1);
  PutI32(H, Info.RunId);
  PutI32(H, Info.AccountId);
  PutU8(H, Info.Mode);
  PutI32(H, Info.Ticks);
  PutI32(H, Info.StartTick);
  Dbl := Info.Date;
  Put(H, Dbl, 8);
  PutU16(H, Info.Loads);
  PutU16(H, Info.Saves);
  PutI32(H, Length(F));
  PutName(H, Info.MapName);
  PutName(H, Info.PlayerName);
  PutI32(H, B.N);
  PutI32(H, Length(Packed_));
  Result := Copy(H.S, 1, H.N) + Packed_;
end;

function ZrepDecode(const Data: AnsiString; out Info: TZrepInfo; out F: TTapeFrameArray): Boolean;
var
  P, k, Count, RawLen, PackLen, Flags, Version, FrameSize: LongInt;
  IX, IY: Int64;
  Frames: TTapeFrameArray;
  Raw: AnsiString;
  Q: LongInt;
  Sx, Sy: SmallInt;
  W: Word;
  B8: Byte;
  Dbl: Double;
  Bad: Boolean;

  procedure Take(var Dest; Len: LongInt; const Src: AnsiString; var Pos: LongInt);
  begin
    if Pos + Len - 1 > Length(Src) then
    begin
      Bad := True;
      FillChar(Dest, Len, 0);
      Exit;
    end;
    Move(Src[Pos], Dest, Len);
    Inc(Pos, Len);
  end;

  function U8(const Src: AnsiString; var Pos: LongInt): LongInt;
  begin
    B8 := 0;
    Take(B8, 1, Src, Pos);
    Result := B8;
  end;

  function U16(const Src: AnsiString; var Pos: LongInt): LongInt;
  begin
    W := 0;
    Take(W, 2, Src, Pos);
    Result := W;
  end;

  function I32(const Src: AnsiString; var Pos: LongInt): LongInt;
  begin
    Result := 0;
    Take(Result, 4, Src, Pos);
  end;

  function Name(var Pos: LongInt): AnsiString;
  var
    L: LongInt;
  begin
    L := U8(Data, Pos);
    Result := Copy(Data, Pos, L);
    Inc(Pos, L);
  end;

begin
  Result := False;
  F := nil;
  Bad := False;
  Info.RunId := 0;
  Info.AccountId := 0;
  Info.Mode := 0;
  Info.Ticks := 0;
  Info.StartTick := 0;
  Info.Loads := 0;
  Info.Saves := 0;
  Info.Date := 0;
  Info.MapName := '';
  Info.PlayerName := '';
  if (Length(Data) < 8) or (Copy(Data, 1, 4) <> 'ZREP') then
    Exit;
  P := 5;
  Version := U16(Data, P);
  if (Version < 1) or (Version > ZREP_VERSION) then
    Exit;
  Flags := U16(Data, P);
  Info.RunId := I32(Data, P);
  Info.AccountId := I32(Data, P);
  Info.Mode := U8(Data, P);
  Info.Ticks := I32(Data, P);
  Info.StartTick := I32(Data, P);
  Dbl := 0;
  Take(Dbl, 8, Data, P);
  Info.Date := Dbl;
  Info.Loads := U16(Data, P);
  Info.Saves := U16(Data, P);
  Count := I32(Data, P);
  Info.MapName := Name(P);
  Info.PlayerName := Name(P);
  RawLen := I32(Data, P);
  PackLen := I32(Data, P);
  if Bad or (Flags > 1) or (Count < 0) or (Count > ZREP_MAX_FRAMES) or (RawLen < 0) or
     (RawLen > ZREP_MAX_BYTES) or (PackLen < 0) or (PackLen > ZREP_MAX_BYTES) or
     (Int64(P) + PackLen - 1 <> Length(Data)) then
    Exit;
  FrameSize := 12;
  if Version >= 2 then Inc(FrameSize, 4);
  { The first frame always has absolute coordinates. Every absolute frame uses eight extra bytes. }
  if (RawLen < Count * FrameSize + Ord(Count > 0) * 8) or
     (RawLen > Count * (FrameSize + 8)) or ((Flags = 0) and (PackLen <> RawLen)) then Exit;
  try
    if Flags and 1 <> 0 then
      Raw := Inflate(Copy(Data, P, PackLen), RawLen)
    else
      Raw := Copy(Data, P, PackLen);
  except
    Exit;
  end;
  SetLength(Frames, Count);
  Q := 1;
  IX := 0;
  IY := 0;
  for k := 0 to Count - 1 do
  begin
    B8 := U8(Raw, Q);
    if B8 = 0 then
    begin
      Frames[k].Tick := I32(Raw, Q);
      IX := I32(Raw, Q);
      IY := I32(Raw, Q);
    end
    else
    begin
      if k = 0 then
        Exit;
      if Frames[k - 1].Tick > High(LongInt) - B8 then Exit;
      Frames[k].Tick := Frames[k - 1].Tick + B8;
      Sx := 0;
      Sy := 0;
      Take(Sx, 2, Raw, Q);
      Take(Sy, 2, Raw, Q);
      Inc(IX, Sx);
      Inc(IY, Sy);
    end;
    if (Frames[k].Tick < 0) or ((k > 0) and (Frames[k].Tick < Frames[k - 1].Tick)) then Exit;
    if (IX < Low(LongInt)) or (IX > High(LongInt)) or (IY < Low(LongInt)) or (IY > High(LongInt)) then Exit;
    Frames[k].X := IX / 8;
    Frames[k].Y := IY / 8;
    Frames[k].Keys := U16(Raw, Q);
    Take(Frames[k].AimX, 2, Raw, Q);
    Take(Frames[k].AimY, 2, Raw, Q);
    Frames[k].State := U8(Raw, Q);
    if Version >= 2 then
    begin
      Take(Sx, 2, Raw, Q);
      Take(Sy, 2, Raw, Q);
      Frames[k].VX := Sx / VEL_SCALE;
      Frames[k].VY := Sy / VEL_SCALE;
    end
    else
      Frames[k].State := Frames[k].State and not TF_VEL;
    if Bad then
      Exit;
  end;
  if Q - 1 <> Length(Raw) then Exit;
  F := Frames;
  Result := True;
end;

end.
