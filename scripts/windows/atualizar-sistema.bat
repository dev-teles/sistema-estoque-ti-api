@echo off
chcp 65001 >nul
setlocal EnableDelayedExpansion
title Atualizar - Sistema Estoque TI

set "MARIADB_BIN=%LOCALAPPDATA%\Programs\mariadb\bin"
set "PHP_DIR=%LOCALAPPDATA%\Programs\php"
set "NODE_DIR=%LOCALAPPDATA%\Programs\nodejs"
set "GIT_DIR=%LOCALAPPDATA%\Programs\Git\cmd"
set "BASE_DIR=C:\sistema-estoque-ti"
set "PATH=%GIT_DIR%;%PHP_DIR%;%NODE_DIR%;%MARIADB_BIN%;%PATH%"

echo ============================================================
echo   ATUALIZANDO SISTEMA DE ESTOQUE TI VIA GITHUB
echo ============================================================
echo.

:: 1. Copia de seguranca do banco antes de mexer em qualquer coisa
echo [1/5] Copia de seguranca do banco...
call "%BASE_DIR%\sistema-estoque-ti-api\scripts\windows\backup-banco.bat" /sem-pausa
if errorlevel 1 (
    echo [ERRO] A copia de seguranca falhou: nada foi atualizado. Veja %BASE_DIR%\logs\backup.log
    pause
    exit /b 1
)
title Atualizar - Sistema Estoque TI

:: 2. Parar servicos ativos antes de atualizar
echo.
echo [2/5] Parando servicos em execucao...
if exist "%MARIADB_BIN%\mariadb-admin.exe" (
    "%MARIADB_BIN%\mariadb-admin.exe" -h 127.0.0.1 -P 3306 -u root shutdown >nul 2>&1
)
for %%P in (8000 5173 3306) do (
    for /F "tokens=5" %%a in ('netstat -ano ^| findstr /R /C:":%%P .*LISTENING"') do (
        taskkill /F /PID %%a >nul 2>&1
    )
)
ping 127.0.0.1 -n 2 >nul

:: 3. Atualizar API (Backend Laravel)
echo.
echo [3/5] Atualizando Backend (sistema-estoque-ti-api)...
cd /d "%BASE_DIR%\sistema-estoque-ti-api"

set "API_STASH=0"
for /F "delims=" %%s in ('"%GIT_DIR%\git.exe" status --porcelain') do set "API_STASH=1"
if "!API_STASH!"=="1" (
    echo       Salvando alteracoes locais temporariamente ^(git stash^)...
    "%GIT_DIR%\git.exe" stash push -u -m "auto-antes-atualizacao" >nul
)

"%GIT_DIR%\git.exe" pull origin main
if errorlevel 1 (
    echo [ERRO] Falha ao executar git pull na API.
    if "!API_STASH!"=="1" "%GIT_DIR%\git.exe" stash pop >nul 2>&1
    pause
    exit /b 1
)

if "!API_STASH!"=="1" (
    echo       Reaplicando alteracoes locais na API...
    "%GIT_DIR%\git.exe" stash pop
    if errorlevel 1 (
        echo [AVISO] Conflito ao reaplicar alteracoes locais na API. Resolva manualmente antes de continuar.
        pause
        exit /b 1
    )
)

echo       Instalando dependencias PHP ^(composer install^)...
call "%PHP_DIR%\composer.bat" install --no-interaction
if errorlevel 1 (
    echo [ERRO] Falha no composer install.
    pause
    exit /b 1
)

echo       Iniciando MariaDB temporariamente para rodar migrations...
set "VBS_DB=%TEMP%\run_db_update.vbs"
> "%VBS_DB%" echo Set sh = CreateObject^("WScript.Shell"^)
>> "%VBS_DB%" echo sh.Run """%MARIADB_BIN%\mariadbd.exe"" --defaults-file=""%BASE_DIR%\mariadb-data\my.ini"" --bind-address=127.0.0.1 --port=3306", 0, False
wscript.exe //nologo "%VBS_DB%"
del "%VBS_DB%" >nul 2>&1
for /L %%i in (1,1,20) do (
    netstat -ano | findstr /R /C:":3306 .*LISTENING" >nul 2>&1
    if !errorlevel! equ 0 goto :db_pronto
    ping 127.0.0.1 -n 2 >nul
)
:db_pronto
"%PHP_DIR%\php.exe" artisan migrate --force
if errorlevel 1 (
    echo [ERRO] Falha ao atualizar o banco ^(migrations^): o sistema nao foi reiniciado.
    echo        Veja a mensagem acima. A copia feita no passo 1 esta em %BASE_DIR%\backups
    pause
    exit /b 1
)
"%PHP_DIR%\php.exe" artisan optimize:clear
:: Guarda config, rotas, eventos e views em cache: a API responde mais rapido.
:: Mudou o .env? Rode este script de novo, ou "php artisan optimize", para valer.
"%PHP_DIR%\php.exe" artisan optimize

:: 4. Atualizar Web (Frontend React/Vite)
echo.
echo [4/5] Atualizando Frontend (sistema-estoque-ti-web)...
cd /d "%BASE_DIR%\sistema-estoque-ti-web"

set "WEB_STASH=0"
for /F "delims=" %%s in ('"%GIT_DIR%\git.exe" status --porcelain') do set "WEB_STASH=1"
if "!WEB_STASH!"=="1" (
    echo       Salvando alteracoes locais temporariamente ^(git stash^)...
    "%GIT_DIR%\git.exe" stash push -u -m "auto-antes-atualizacao" >nul
)

"%GIT_DIR%\git.exe" pull origin main
if errorlevel 1 (
    echo [ERRO] Falha ao executar git pull no Frontend.
    if "!WEB_STASH!"=="1" "%GIT_DIR%\git.exe" stash pop >nul 2>&1
    pause
    exit /b 1
)

if "!WEB_STASH!"=="1" (
    echo       Reaplicando alteracoes locais no Frontend...
    "%GIT_DIR%\git.exe" stash pop
    if errorlevel 1 (
        echo [AVISO] Conflito ao reaplicar alteracoes locais no Frontend. Resolva manualmente antes de continuar.
        pause
        exit /b 1
    )
)

echo       Instalando dependencias Node ^(npm install^)...
call "%NODE_DIR%\npm.cmd" install
if errorlevel 1 (
    echo [ERRO] Falha no npm install.
    pause
    exit /b 1
)

echo       Compilando a interface ^(npm run build^)...
call "%NODE_DIR%\npm.cmd" run build
if errorlevel 1 (
    echo [ERRO] Falha ao compilar a interface.
    pause
    exit /b 1
)

:: 5. Reiniciar o sistema em segundo plano
echo.
echo [5/5] Iniciando sistema atualizado em segundo plano...
call "%BASE_DIR%\iniciar-sistema.bat"

echo.
echo ============================================================
echo   Atualizacao concluida com sucesso!
echo ============================================================
pause
