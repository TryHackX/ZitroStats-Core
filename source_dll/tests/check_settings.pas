program check_settings;

{ Not a test but a tool: reads a settings.ini with the reader of the library, before a server gets it, and prints the
  warnings with the numbers of their lines and whether the server would save its statistics.
    fpc -Mobjfpc -Sh -Fu. -Fi. -FUbuild/test -FEbuild/test tests/check_settings.pas   (from source_dll)
    build/test/check_settings <path of a settings.ini>
  Exit code: 0 = the server saves, 1 = it would not, 2 = no such file. The output may be passed on: it holds no
  password, address or name of the file. }

{$mode objfpc}{$H+}

uses
  SysUtils, Classes, zs_types, zs_config;

var
  Cfg: TZSConfig;
  Warnings, Lines: TStringList;

{ the warning without what may be private: a value of [Mail] or of a password or an address, and the name of a key
  beside them that is no setting (it may be a piece of a password cut in two) }
function Shown(Index: LongInt): AnsiString;
var
  No, k, Eq: LongInt;
  Section, Key, Val, Line: AnsiString;
begin
  Result := Warnings[Index];
  No := PtrInt(Warnings.Objects[Index]);
  if No = 0 then
    Exit;
  Section := '';
  for k := 0 to No - 1 do
  begin
    Line := BeforeComment(Trim(Lines[k]));
    if (Line <> '') and (Line[1] = '[') and (Line[Length(Line)] = ']') then
      Section := LowerCase(Trim(Copy(Line, 2, Length(Line) - 2)));
  end;
  if ((Section = 'mysql') or (Section = 'mail') or (Section = 'webhook') or (Section = 'admin')) and
    (Pos('is not a known setting', Result) > 0) then
    Exit('[' + Section + '] a key that is no setting is ignored');
  Line := Trim(Lines[No - 1]);
  Key := LowerCase(Trim(Copy(Line, 1, Pos('=', Line) - 1)));
  if (Section <> 'mail') and (Pos('password', Key) = 0) and (Pos('url', Key) = 0) then
    Exit;
  { the warning reads "[section] key=value is not ..." }
  Val := Trim(Copy(Line, Pos('=', Line) + 1, MaxInt));
  Eq := Pos('=', Result);
  if Copy(Result, Eq + 1, Length(Val)) <> Val then
    Val := BeforeComment(Val);
  if (Eq > 0) and (Copy(Result, Eq + 1, Length(Val)) = Val) then
    Result := Copy(Result, 1, Eq) + '(hidden)' + Copy(Result, Eq + 1 + Length(Val), MaxInt)
  else
    Result := '[' + Section + '] ' + Key + ': the value is wrong';
end;

var
  k: LongInt;
begin
  if not FileExists(ParamStr(1)) then
  begin
    WriteLn('no such file: give the path of a settings.ini');
    Halt(2);
  end;
  Warnings := TStringList.Create;
  Lines := TStringList.Create;
  SetConfigDefaults(Cfg);
  if LoadConfigFile(ParamStr(1), Cfg, Warnings) then
    Lines.LoadFromFile(ParamStr(1))
  else
  begin
    { its only warning names the path }
    Warnings.Clear;
    WriteLn('the file cannot be opened');
  end;
  WriteLn(Warnings.Count, ' warning(s)');
  for k := 0 to Warnings.Count - 1 do
    if Warnings.Objects[k] <> nil then
      WriteLn('  line ', PtrInt(Warnings.Objects[k]), ': ', Shown(k))
    else
      WriteLn('  ', Shown(k));
  if (Cfg.MySQLWrong <> '') and (Cfg.NoSave = '') then
    WriteLn('The copy for the website is off: ', Cfg.MySQLWrong);
  if Cfg.NoSave <> '' then
    WriteLn('The server would NOT save: ', Cfg.NoSave)
  else
    WriteLn('The server saves.');
  Halt(Ord(Cfg.NoSave <> ''));
end.
