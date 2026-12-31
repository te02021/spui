@echo off
rem Doble clic: lleva la rama de SPUI a la VM de ensayo (ver llevar-a-vm.ps1).
chcp 65001 >nul
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0llevar-a-vm.ps1" %*
echo.
pause
