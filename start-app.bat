@echo off
setlocal EnableExtensions
pushd "%~dp0"

title PayTransaction Local Application Launcher
echo ============================================================
echo   PayTransaction - Local Application Starter
echo   Working Directory: %CD%
echo ============================================================
echo.

rem 1. Locate PHP 8.2+ executable
set "PHP_EXE="
for /f "delims=" %%I in ('where php 2^>nul') do (
    if not defined PHP_EXE set "PHP_EXE=%%I"
)
if not defined PHP_EXE (
    if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"
)
if not defined PHP_EXE (
    echo [ERROR] PHP executable not found in PATH or C:\xampp\php\php.exe.
    echo         Please install PHP 8.2+ or add it to PATH, then re-run this file.
    pause
    popd
    exit /b 1
)
echo [OK] Using PHP: %PHP_EXE%

rem 2. Verify Composer dependencies and built frontend assets
if not exist "vendor\autoload.php" (
    echo [ERROR] vendor\autoload.php is missing. Run "composer install" first.
    pause
    popd
    exit /b 1
)

if not exist "public\build\manifest.json" (
    where npm >nul 2>&1
    if errorlevel 1 (
        echo [WARN] public\build\manifest.json not found and npm is unavailable.
        echo        Run "npm install" and "npm run build" before opening the UI.
    ) else (
        echo [INFO] Built frontend assets not found. Running npm run build...
        call npm run build
        if errorlevel 1 (
            echo [ERROR] Frontend asset build failed.
            pause
            popd
            exit /b 1
        )
    )
)

rem 3. Initialize isolated .local SQLite database / apply pending migrations
if not exist ".local\database.sqlite" (
    echo [INFO] Initializing local SQLite database and admin credentials...
    "%PHP_EXE%" dev\setup.php
    if errorlevel 1 (
        echo [ERROR] Local database setup failed.
        pause
        popd
        exit /b 1
    )
) else (
    echo [INFO] Checking local database migrations...
    "%PHP_EXE%" dev\artisan.php migrate --force >nul
    if errorlevel 1 (
        echo [ERROR] Database migration check failed.
        pause
        popd
        exit /b 1
    )
)

rem 4. Detect already-running web server and queue worker
set "WEB_RUNNING=0"
netstat -ano | findstr ":8000 " | findstr "LISTENING" >nul 2>&1
if not errorlevel 1 set "WEB_RUNNING=1"

set "WORKER_RUNNING=0"
powershell -NoProfile -Command "if (@(Get-CimInstance Win32_Process | Where-Object { $_.Name -eq 'php.exe' -and $_.CommandLine -like '*queue:work*' }).Count -gt 0) { exit 0 } else { exit 1 }" >nul 2>&1
if not errorlevel 1 set "WORKER_RUNNING=1"

rem Only clear local caches when doing a fresh server start
if "%WEB_RUNNING%"=="0" (
    echo [INFO] Clearing local bootstrap/view/route caches...
    "%PHP_EXE%" dev\artisan.php optimize:clear >nul
)

rem 5. Start Laravel Queue Worker if not already running
if "%WORKER_RUNNING%"=="1" (
    echo [OK] Queue worker is already running.
) else (
    echo [INFO] Starting Laravel queue worker...
    start "PayTransaction - Queue Worker" /D "%CD%" cmd /s /k ""%PHP_EXE%" dev\artisan.php queue:work --tries=1 --timeout=3600"
)

rem 6. Start PHP Local Web Server if not already running
if "%WEB_RUNNING%"=="1" (
    echo [OK] Web server is already listening on http://127.0.0.1:8000
) else (
    echo [INFO] Starting web server at http://127.0.0.1:8000 ...
    start "PayTransaction - Web Server (127.0.0.1:8000)" /D "%CD%" cmd /s /k ""%PHP_EXE%" -S 127.0.0.1:8000 -t public dev\router.php"
    powershell -NoProfile -Command "for ($i=0; $i -lt 20; $i++) { try { $r = Invoke-WebRequest -Uri 'http://127.0.0.1:8000/login' -UseBasicParsing -TimeoutSec 2; if ($r.StatusCode -eq 200) { exit 0 } } catch {}; Start-Sleep -Milliseconds 500 }; exit 0" >nul 2>&1
)

echo.
echo ============================================================
echo   Application Ready: http://127.0.0.1:8000
if exist ".local\credentials.txt" (
    echo   Local Credentials: .local\credentials.txt
)
echo   Close the Server and Queue Worker console windows to stop.
echo ============================================================
echo.

if /I not "%~1"=="--check" (
    start "" "http://127.0.0.1:8000"
    timeout /t 3 >nul
)

popd
exit /b 0
