@echo off
setlocal
title Desh Business - Laragon Setup
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup-laragon.ps1" %*
if errorlevel 1 (
    echo.
    echo Setup did not complete successfully. Read the error message above.
)
pause
endlocal
