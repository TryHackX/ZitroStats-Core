unit zs_climb_histogram;

{$mode objfpc}{$H+}

interface

uses SysUtils, Math;

const
  { Upper bounds are exclusive, at 60 ticks per second. The last bin is open. }
  FINISH_EDGES: array[0..7] of LongInt = (900, 1800, 3600, 7200, 18000, 36000, 72000, 216000);

type
  TFinishSeries = packed record
    ServerId, Mode: LongInt;
    Geometry: Int64;      { positive PMS fingerprint or negative map-load timestamp }
    Checkpoints: LongWord;
    FirstSeen, LastSeen: TDateTime;
    Bins: array[0..8] of Int64;
  end;
  TFinishHistory = array of TFinishSeries;

function ValidFinishHistory(const H: TFinishHistory): Boolean;
procedure CountFinish(var H: TFinishHistory; const Key: TFinishSeries; Ticks: LongInt; Stamp: TDateTime);
function MergeFinishHistory(const Local, Base, Remote: TFinishHistory): TFinishHistory;
function FinishHistoryJSON(const H: TFinishHistory; ServerId: LongInt): AnsiString;

implementation

function CompareKey(const A, B: TFinishSeries): LongInt;
begin
  Result := CompareValue(A.ServerId, B.ServerId);
  if Result = 0 then Result := CompareValue(A.Mode, B.Mode);
  if Result = 0 then Result := CompareValue(A.Geometry, B.Geometry);
  if Result = 0 then Result := CompareValue(Int64(A.Checkpoints), Int64(B.Checkpoints));
end;

function ValidFinishHistory(const H: TFinishHistory): Boolean;
var
  i, b: LongInt;
begin
  for i := 0 to High(H) do
    with H[i] do
    begin
      if (ServerId < 1) or (ServerId > 65535) or (Mode < 0) or (Mode > 2) or
         not (FirstSeen >= 1) or not (LastSeen >= FirstSeen) or not (LastSeen < 2958466) then Exit(False);
      if (i > 0) and (CompareKey(H[i - 1], H[i]) >= 0) then Exit(False);
      for b := 0 to High(Bins) do if Bins[b] < 0 then Exit(False);
    end;
  Result := True;
end;

procedure CountFinish(var H: TFinishHistory; const Key: TFinishSeries; Ticks: LongInt; Stamp: TDateTime);
var
  Lo, Hi, Mid, Bin: LongInt;
begin
  if (Ticks <= 0) or (Stamp <= 0) then Exit;
  Lo := 0;
  Hi := Length(H);
  while Lo < Hi do
  begin
    Mid := Lo + (Hi - Lo) div 2;
    if CompareKey(H[Mid], Key) < 0 then Lo := Mid + 1 else Hi := Mid;
  end;
  if (Lo = Length(H)) or (CompareKey(H[Lo], Key) <> 0) then
  begin
    SetLength(H, Length(H) + 1);
    if Lo < High(H) then Move(H[Lo], H[Lo + 1], (High(H) - Lo) * SizeOf(TFinishSeries));
    H[Lo] := Key;
  end
  else
    SetLength(H, Length(H)); { detach snapshots before modifying a shared array }
  if (H[Lo].FirstSeen = 0) or (Stamp < H[Lo].FirstSeen) then H[Lo].FirstSeen := Stamp;
  H[Lo].LastSeen := Max(H[Lo].LastSeen, Stamp);
  Bin := 0;
  while (Bin <= High(FINISH_EDGES)) and (Ticks >= FINISH_EDGES[Bin]) do Inc(Bin);
  Inc(H[Lo].Bins[Bin]);
end;

function MergeFinishHistory(const Local, Base, Remote: TFinishHistory): TFinishHistory;
var
  L, B, R, i, n: LongInt;
  Key, Row: TFinishSeries;
  Counts: Boolean;

  procedure NextKey(const H: TFinishHistory; Pos: LongInt);
  begin
    if (Pos < Length(H)) and ((Key.ServerId = 0) or (CompareKey(H[Pos], Key) < 0)) then Key := H[Pos];
  end;

  procedure AddRow(const H: TFinishHistory; var Pos: LongInt; Sign: LongInt);
  var
    k: LongInt;
  begin
    if (Pos >= Length(H)) or (CompareKey(H[Pos], Key) <> 0) then Exit;
    if Sign > 0 then
    begin
      if (Row.FirstSeen = 0) or (H[Pos].FirstSeen < Row.FirstSeen) then Row.FirstSeen := H[Pos].FirstSeen;
      Row.LastSeen := Max(Row.LastSeen, H[Pos].LastSeen);
    end;
    for k := 0 to High(Row.Bins) do Inc(Row.Bins[k], Sign * H[Pos].Bins[k]);
    Inc(Pos);
  end;

begin
  Result := nil;
  L := 0; B := 0; R := 0; n := 0;
  while (L < Length(Local)) or (B < Length(Base)) or (R < Length(Remote)) do
  begin
    Key := Default(TFinishSeries);
    NextKey(Local, L);
    NextKey(Base, B);
    NextKey(Remote, R);
    Row := Key;
    FillChar(Row.Bins, SizeOf(Row.Bins), 0);
    Row.FirstSeen := 0;
    Row.LastSeen := 0;
    AddRow(Base, B, -1);
    AddRow(Remote, R, 1);
    AddRow(Local, L, 1);
    Counts := False;
    for i := 0 to High(Row.Bins) do
    begin
      if Row.Bins[i] < 0 then Row.Bins[i] := 0;
      if Row.Bins[i] > 0 then Counts := True;
    end;
    if not Counts then Continue;
    if n = Length(Result) then SetLength(Result, n * 2 + 4);
    Result[n] := Row;
    Inc(n);
  end;
  SetLength(Result, n);
end;

function FinishHistoryJSON(const H: TFinishHistory; ServerId: LongInt): AnsiString;
var
  i, b: LongInt;
  S: TFinishSeries;
  Rows: TStringBuilder;
begin
  Rows := TStringBuilder.Create;
  try
    for i := 0 to High(H) do
    begin
      S := H[i];
      if S.ServerId <> ServerId then Continue;
      if Rows.Length > 0 then Rows.Append(',');
      Rows.Append(Format('{"mode":%d,"route":"%s-%s","known":%s,"since":"%s","last":"%s","bins":[',
        [S.Mode, IntToHex(S.Geometry, 16), IntToHex(S.Checkpoints, 8), LowerCase(BoolToStr(S.Geometry > 0, True)),
         FormatDateTime('yyyy-mm-dd', S.FirstSeen), FormatDateTime('yyyy-mm-dd hh:nn:ss.zzz', S.LastSeen)]));
      for b := 0 to High(S.Bins) do
      begin
        if b > 0 then Rows.Append(',');
        Rows.Append(IntToStr(S.Bins[b]));
      end;
      Rows.Append(']}');
    end;
    if Rows.Length = 0 then Exit('[]');
    Result := '{"upper_ticks":[';
    for b := 0 to High(FINISH_EDGES) do
    begin
      if b > 0 then Result := Result + ',';
      Result := Result + IntToStr(FINISH_EDGES[b]);
    end;
    Result := Result + '],"series":[' + Rows.ToString + ']}';
  finally
    Rows.Free;
  end;
end;

end.
