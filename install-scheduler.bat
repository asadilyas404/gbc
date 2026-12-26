
@echo off
setlocal enabledelayedexpansion
title MalekAlPizza - Laravel Scheduler Installer

REM ==========================================
REM CONFIGURATION
REM ==========================================
set "TASK_NAME=MalekAlPizza Laravel Scheduler"
set "PROJECT_FOLDER=restaurant"
set "PHP_EXE="
set "SERVER_ROOT="
set "PHP_COUNT=0"

REM ==========================================
REM CHECK ADMINISTRATOR PERMISSIONS
REM ==========================================
net session >nul 2>&1

if errorlevel 1 (
    echo [ERROR] Please run this script as Administrator.
    pause
    exit /b 1
)

REM ==========================================
REM SERVER SELECTION
REM ==========================================
:SERVER_MENU
cls
echo ==========================================
echo   MALEK AL PIZZA - SCHEDULER INSTALLER
echo ==========================================
echo.
echo Select your server environment:
echo.
echo   [1] XAMPP Server
echo   [2] WampServer
echo   [3] Custom PHP Installation
echo   [4] Exit
echo.

choice /c 1234 /n /m "Select option: "

if errorlevel 4 exit /b 0
if errorlevel 3 goto CUSTOM_SERVER
if errorlevel 2 goto WAMP_SERVER
if errorlevel 1 goto XAMPP_SERVER

REM ==========================================
REM XAMPP SERVER
REM ==========================================
:XAMPP_SERVER

set "SERVER_TYPE=XAMPP"

echo.
echo [INFO] Detecting XAMPP installations...

if exist "C:\xampp\php\php.exe" (
    call :ADD_PHP "C:\xampp\php\php.exe" "C:\xampp\htdocs"
)

if exist "C:\xampp7.4\php\php.exe" (
    call :ADD_PHP "C:\xampp7.4\php\php.exe" "C:\xampp7.4\htdocs"
)

goto SELECT_PHP

REM ==========================================
REM WAMP SERVER
REM ==========================================
:WAMP_SERVER

set "SERVER_TYPE=WAMP"

echo.
echo [INFO] Detecting WampServer installations...

for /d %%D in ("C:\wamp64\bin\php\php*") do (
    if exist "%%~fD\php.exe" (
        call :ADD_PHP "%%~fD\php.exe" "C:\wamp64\www"
    )
)

for /d %%D in ("C:\wamp\bin\php\php*") do (
    if exist "%%~fD\php.exe" (
        call :ADD_PHP "%%~fD\php.exe" "C:\wamp\www"
    )
)

goto SELECT_PHP

REM ==========================================
REM REGISTER DETECTED PHP INSTALLATION
REM ==========================================
:ADD_PHP

set /a PHP_COUNT+=1

set "PHP_PATH[!PHP_COUNT!]=%~1"
set "WEB_ROOT[!PHP_COUNT!]=%~2"

exit /b 0

REM ==========================================
REM SELECT PHP VERSION
REM ==========================================
:SELECT_PHP

if "%PHP_COUNT%"=="0" (
    echo [WARNING] No PHP installation detected.
    goto CUSTOM_PHP
)

if "%PHP_COUNT%"=="1" (
    set "PHP_EXE=!PHP_PATH[1]!"
    set "SERVER_ROOT=!WEB_ROOT[1]!"
    goto PROJECT_PATH
)

echo.
echo Available PHP installations:
echo.

for /l %%I in (1,1,%PHP_COUNT%) do (
    echo [%%I] !PHP_PATH[%%I]!
)

echo [0] Enter custom PHP path
echo.

:PHP_MENU

set "PHP_SELECTION="
set /p "PHP_SELECTION=Select PHP installation: "

if "!PHP_SELECTION!"=="0" goto CUSTOM_PHP

for /l %%I in (1,1,%PHP_COUNT%) do (
    if "!PHP_SELECTION!"=="%%I" (
        set "PHP_EXE=!PHP_PATH[%%I]!"
        set "SERVER_ROOT=!WEB_ROOT[%%I]!"
        goto PROJECT_PATH
    )
)

echo [ERROR] Invalid selection.
goto PHP_MENU

REM ==========================================
REM CUSTOM SERVER
REM ==========================================
:CUSTOM_SERVER

set "SERVER_TYPE=Custom"

:CUSTOM_PHP

echo.
set "PHP_EXE="
set /p "PHP_EXE=Enter full path to php.exe: "
set "PHP_EXE=!PHP_EXE:"=!"

if not exist "%PHP_EXE%" (
    echo [ERROR] Invalid PHP executable path.
    goto CUSTOM_PHP
)

set "SERVER_ROOT="
goto PROJECT_PATH

REM ==========================================
REM PROJECT DIRECTORY
REM ==========================================
:PROJECT_PATH

echo.

if defined SERVER_ROOT (
    set "PROJECT_DIR=!SERVER_ROOT!\%PROJECT_FOLDER%"
    echo Default project path: !PROJECT_DIR!
    echo.

    set "CUSTOM_PROJECT="
    set /p "CUSTOM_PROJECT=Enter project path or press Enter for default: "

    if defined CUSTOM_PROJECT (
        set "PROJECT_DIR=!CUSTOM_PROJECT!"
    )
) else (
    set "PROJECT_DIR="
    set /p "PROJECT_DIR=Enter full Laravel project path: "
)

set "PROJECT_DIR=!PROJECT_DIR:"=!"

REM ==========================================
REM VALIDATION
REM ==========================================
if not exist "%PHP_EXE%" (
    echo [ERROR] PHP executable not found.
    pause
    exit /b 1
)

if not exist "%PROJECT_DIR%\artisan" (
    echo [ERROR] artisan not found at:
    echo %PROJECT_DIR%\artisan
    goto PROJECT_PATH
)

"%PHP_EXE%" -v

if errorlevel 1 (
    echo [ERROR] PHP executable failed to run.
    pause
    exit /b 1
)

set "LOGFILE=%PROJECT_DIR%\storage\logs\scheduler-task.log"
set "RUNNER_CMD=%PROJECT_DIR%\run-schedule.cmd"
set "RUNNER_VBS=%PROJECT_DIR%\run-schedule-hidden.vbs"

if not exist "%PROJECT_DIR%\storage\logs" (
    mkdir "%PROJECT_DIR%\storage\logs" >nul 2>&1
)

REM ==========================================
REM CONFIRM CONFIGURATION
REM ==========================================
echo.
echo ==========================================
echo   SCHEDULER CONFIGURATION
echo ==========================================
echo Server Type : %SERVER_TYPE%
echo PHP Path    : %PHP_EXE%
echo Project Path: %PROJECT_DIR%
echo Task Name   : %TASK_NAME%
echo Log File    : %LOGFILE%
echo Frequency   : Every 1 minute
echo Run As      : SYSTEM
echo ==========================================
echo.

choice /c YN /n /m "Continue installation? [Y/N]: "

if errorlevel 2 exit /b 0

REM ==========================================
REM ENSURE WINDOWS TIME SERVICE
REM ==========================================
echo.
echo [INFO] Configuring Windows Time service...

sc config w32time start= auto >nul 2>&1
sc start w32time >nul 2>&1
w32tm /resync >nul 2>&1

REM ==========================================
REM CREATE SCHEDULER CMD RUNNER
REM ==========================================
echo [INFO] Creating scheduler CMD runner...

(
    echo @echo off
    echo cd /d "%PROJECT_DIR%" ^|^| exit /b 1
    echo "%PHP_EXE%" artisan schedule:run ^>^>"%LOGFILE%" 2^>^&1
    echo exit /b %%errorlevel%%
) > "%RUNNER_CMD%"

if not exist "%RUNNER_CMD%" goto INSTALL_ERROR

REM ==========================================
REM CREATE HIDDEN VBS RUNNER
REM ==========================================
echo [INFO] Creating hidden VBS runner...

(
    echo Option Explicit
    echo Dim shell, result
    echo Set shell = CreateObject^("WScript.Shell"^)
    echo result = shell.Run^("cmd.exe /c ""%RUNNER_CMD%""", 0, True^)
    echo Set shell = Nothing
    echo WScript.Quit result
) > "%RUNNER_VBS%"

if not exist "%RUNNER_VBS%" goto INSTALL_ERROR

REM ==========================================
REM CREATE OR REPLACE SCHEDULED TASK
REM ==========================================
echo [INFO] Creating Windows scheduled task...

schtasks /create ^
    /tn "%TASK_NAME%" ^
    /tr "wscript.exe ""%RUNNER_VBS%""" ^
    /sc minute ^
    /mo 1 ^
    /ru SYSTEM ^
    /rl HIGHEST ^
    /f

if errorlevel 1 goto INSTALL_ERROR

REM ==========================================
REM START TASK IMMEDIATELY
REM ==========================================
echo.
echo [INFO] Starting scheduler task...

schtasks /run /tn "%TASK_NAME%"

if errorlevel 1 (
    echo [WARNING] Task installed but immediate start failed.
)

REM ==========================================
REM SUCCESS
REM ==========================================
echo.
echo ==========================================
echo   [SUCCESS] SCHEDULER INSTALLED
echo ==========================================
echo Server Type : %SERVER_TYPE%
echo Task Name   : %TASK_NAME%
echo PHP Path    : %PHP_EXE%
echo Project Path: %PROJECT_DIR%
echo Log File    : %LOGFILE%
echo Frequency   : Every 1 minute
echo ==========================================
echo.
echo Verify scheduled task:
echo schtasks /query /tn "%TASK_NAME%" /v /fo LIST
echo.
echo Check scheduler logs:
echo type "%LOGFILE%"
echo.
pause
endlocal
exit /b 0

REM ==========================================
REM INSTALLATION ERROR
REM ==========================================
:INSTALL_ERROR

echo.
echo ==========================================
echo [ERROR] Scheduler installation failed.
echo Please check the errors above.
echo ==========================================
pause
endlocal
exit /b 1
