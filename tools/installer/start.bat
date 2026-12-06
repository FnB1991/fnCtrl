@echo off
rem fnCtrl installer panel: starts the panel on this computer only and opens it in the browser.
rem Needs PHP 8.1 or newer (with the zip extension) in PATH and the Windows OpenSSH client (ssh, scp).
cd /d "%~dp0"
if "%PORT%"=="" set PORT=8090
for /f %%i in ('php -r "echo time();"') do set FNCTRL_PANEL_STARTED=%%i
where php >nul 2>nul || (echo PHP is not installed or not in PATH. & pause & exit /b 1)
where ssh >nul 2>nul || (echo The OpenSSH client is not installed. Settings - Apps - Optional features - OpenSSH Client. & pause & exit /b 1)
echo fnCtrl Installer is running at http://127.0.0.1:%PORT%/  (close this window to stop)
start "" "http://127.0.0.1:%PORT%/"
php -d upload_max_filesize=64M -d post_max_size=70M -d variables_order=EGPCS -S 127.0.0.1:%PORT% panel\index.php
