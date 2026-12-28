@echo off
rem Builds and runs the tests of the library (tests\test_*.pas) one by one.
rem   run_tests.bat            every test that needs no database
rem   run_tests.bat climb dll  only tests\test_climb.pas and tests\test_dll.pas
rem The output of every test goes to build\test\logs\<test>.log; the summary to build\test\logs\summary.txt.
rem The SQL tests (test_mysql, test_sqldb, test_climb_mysql, test_climb_shared, test_maplists_mysql,
rem test_webops_mysql, test_fightlog_mysql, test_mail_outbox, test_account_directory, test_primary,
rem test_primary_import) need a database: ..\tests\run_all.py sql runs them on a throwaway MariaDB. test_demo and
rem test_demo_run need a demo of the server: run them by hand (the head of each says how). test_dll,
rem test_script_contract and test_engine_lifecycle load the library built by build.bat (..\zitrostats_dll.dll): build
rem it first. bench_db and bench_climb measure the speed and check_settings reads a settings file: by hand as well.
setlocal enabledelayedexpansion
cd /d "%~dp0"

if not exist ..\zitrostats_dll.dll echo No ..\zitrostats_dll.dll: test_dll, test_script_contract and test_engine_lifecycle fail without it. Run build.bat first.

set "FPC=fpc"
if exist "C:\FPC\3.2.2\bin\i386-win32\fpc.exe" set "FPC=C:\FPC\3.2.2\bin\i386-win32\fpc.exe"

if not exist build\test mkdir build\test
if not exist build\test\logs mkdir build\test\logs

set "LIST="
if "%~1"=="" (
  for %%F in (tests\test_*.pas) do (
    set "N=%%~nF"
    set "SKIP="
    for %%S in (test_mysql test_sqldb test_climb_mysql test_climb_shared test_maplists_mysql test_webops_mysql test_fightlog_mysql test_account_directory test_mail_outbox test_primary test_primary_import test_demo test_demo_run) do if /i "!N!"=="%%S" set "SKIP=1"
    if not defined SKIP set "LIST=!LIST! !N!"
  )
) else (
  for %%A in (%*) do set "LIST=!LIST! test_%%A"
)

set /a PASS=0
set /a FAIL=0
set "FAILED="
> build\test\logs\summary.txt echo ZitroStats tests %DATE% %TIME%
for %%T in (%LIST%) do (
  "%FPC%" -Mobjfpc -Sh -Fu. -Fi. -FUbuild\test -FEbuild\test tests\%%T.pas > build\test\logs\%%T.build.log 2>&1
  if errorlevel 1 (
    set /a FAIL+=1
    set "FAILED=!FAILED! %%T(build)"
    >> build\test\logs\summary.txt echo BUILD FAIL %%T
  ) else (
    rem the tests run from source_dll: they read ..\settings.example.ini, ..\main.pas, the example configs, build.sh
    set "ARGS="
    if /i "%%T"=="test_dll" set ARGS="%~dp0..\zitrostats_dll.dll"
    build\test\%%T.exe !ARGS! > build\test\logs\%%T.log 2>&1
    set "RC=!errorlevel!"
    if "!RC!"=="0" (
      set /a PASS+=1
      >> build\test\logs\summary.txt echo ok         %%T
    ) else (
      set /a FAIL+=1
      set "FAILED=!FAILED! %%T"
      >> build\test\logs\summary.txt echo FAIL       %%T ^(exit !RC!^)
    )
  )
)
>> build\test\logs\summary.txt echo passed %PASS%, failed %FAIL%:%FAILED%
type build\test\logs\summary.txt
if %FAIL% gtr 0 exit /b 1
exit /b 0
