@echo off
chcp 65001 >nul
title Parar - Sistema Estoque TI

set "MARIADB_BIN=%LOCALAPPDATA%\Programs\mariadb\bin"

echo Encerrando MariaDB (porta 3306)...
if exist "%MARIADB_BIN%\mariadb-admin.exe" (
    "%MARIADB_BIN%\mariadb-admin.exe" -h 127.0.0.1 -P 3306 -u root shutdown >nul 2>&1
)

echo Encerrando Frontend (porta 5173) e Backend (porta 8000)...
for %%P in (8000 5173 3306) do (
    for /F "tokens=5" %%a in ('netstat -ano ^| findstr /R /C:":%%P .*LISTENING"') do (
        taskkill /F /PID %%a >nul 2>&1
    )
)

echo.
echo Todos os servicos (Banco, Frontend e Backend) foram encerrados.
echo.
pause
