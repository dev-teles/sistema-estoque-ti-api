@echo off
chcp 65001 >nul
setlocal EnableDelayedExpansion
title Iniciando Sistema Estoque TI...

set "MARIADB_BIN=%LOCALAPPDATA%\Programs\mariadb\bin"
set "PHP_DIR=%LOCALAPPDATA%\Programs\php"
set "NODE_DIR=%LOCALAPPDATA%\Programs\nodejs"
set "BASE_DIR=C:\sistema-estoque-ti"
set "LOG_DIR=%BASE_DIR%\logs"

if not exist "%LOG_DIR%" mkdir "%LOG_DIR%" >nul 2>&1

echo ============================================================
echo   INICIANDO SISTEMA DE ESTOQUE TI (MODO SEGUNDO PLANO)
echo ============================================================
echo.

:: 1. Banco de Dados MariaDB (porta 3306)
<nul set /p "=[1/3] Banco de Dados MariaDB (porta 3306)... "
netstat -ano | findstr /R /C:":3306 .*LISTENING" >nul 2>&1
if errorlevel 1 (
    set "VBS_DB=%TEMP%\run_db_estoque.vbs"
    > "!VBS_DB!" echo Set sh = CreateObject^("WScript.Shell"^)
    >> "!VBS_DB!" echo sh.Run """%MARIADB_BIN%\mariadbd.exe"" --defaults-file=""%BASE_DIR%\mariadb-data\my.ini"" --bind-address=127.0.0.1 --port=3306", 0, False
    wscript.exe //nologo "!VBS_DB!"
    del "!VBS_DB!" >nul 2>&1
    for /L %%i in (1,1,20) do (
        netstat -ano | findstr /R /C:":3306 .*LISTENING" >nul 2>&1
        if !errorlevel! equ 0 goto :mariadb_ok
        ping 127.0.0.1 -n 2 >nul
    )
)
:mariadb_ok
netstat -ano | findstr /R /C:":3306 .*LISTENING" >nul 2>&1
if errorlevel 1 (
    echo FALHOU
    pause
    exit /b 1
) else (
    echo ATIVO ^(127.0.0.1:3306^)
)

:: 2. Frontend Web (porta 5173): serve a versao compilada em dist com o "vite preview"
if not exist "%BASE_DIR%\sistema-estoque-ti-web\dist\index.html" (
    echo Compilando a interface pela primeira vez ^(npm run build^)...
    pushd "%BASE_DIR%\sistema-estoque-ti-web"
    set "PATH=%NODE_DIR%;%PATH%"
    call "%NODE_DIR%\npm.cmd" run build > "%LOG_DIR%\frontend-build.log" 2>&1
    popd
    if not exist "%BASE_DIR%\sistema-estoque-ti-web\dist\index.html" (
        echo FALHOU ^(veja %LOG_DIR%\frontend-build.log^)
        pause
        exit /b 1
    )
)
<nul set /p "=[2/3] Frontend Web (porta 5173)...           "
netstat -ano | findstr /R /C:":5173 .*LISTENING" >nul 2>&1
if errorlevel 1 (
    set "VBS_WEB=%TEMP%\run_web_estoque.vbs"
    > "!VBS_WEB!" echo Set sh = CreateObject^("WScript.Shell"^)
    >> "!VBS_WEB!" echo sh.CurrentDirectory = "%BASE_DIR%\sistema-estoque-ti-web"
    >> "!VBS_WEB!" echo sh.Run "cmd.exe /c """"%NODE_DIR%\node.exe"" start-vite.mjs > ""%LOG_DIR%\frontend.log"" 2>&1""", 0, False
    wscript.exe //nologo "!VBS_WEB!"
    del "!VBS_WEB!" >nul 2>&1
    for /L %%i in (1,1,20) do (
        netstat -ano | findstr /R /C:":5173 .*LISTENING" >nul 2>&1
        if !errorlevel! equ 0 goto :vite_ok
        ping 127.0.0.1 -n 2 >nul
    )
)
:vite_ok
netstat -ano | findstr /R /C:":5173 .*LISTENING" >nul 2>&1
if errorlevel 1 (
    echo FALHOU ^(veja %LOG_DIR%\frontend.log^)
    pause
    exit /b 1
) else (
    echo ATIVO ^(https://192.168.100.11:5173^)
)

:: 3. Backend API Laravel (porta 8000)
<nul set /p "=[3/3] Backend API Laravel (porta 8000)...    "
netstat -ano | findstr /R /C:":8000 .*LISTENING" >nul 2>&1
if errorlevel 1 (
    set "VBS_API=%TEMP%\run_api_estoque.vbs"
    > "!VBS_API!" echo Set sh = CreateObject^("WScript.Shell"^)
    >> "!VBS_API!" echo sh.CurrentDirectory = "%BASE_DIR%\sistema-estoque-ti-api"
    >> "!VBS_API!" echo sh.Run "cmd.exe /c """"%PHP_DIR%\php.exe"" artisan serve --host=0.0.0.0 --port=8000 > ""%LOG_DIR%\backend.log"" 2>&1""", 0, False
    wscript.exe //nologo "!VBS_API!"
    del "!VBS_API!" >nul 2>&1
    for /L %%i in (1,1,20) do (
        netstat -ano | findstr /R /C:":8000 .*LISTENING" >nul 2>&1
        if !errorlevel! equ 0 goto :api_ok
        ping 127.0.0.1 -n 2 >nul
    )
)
:api_ok
netstat -ano | findstr /R /C:":8000 .*LISTENING" >nul 2>&1
if errorlevel 1 (
    echo FALHOU ^(veja %LOG_DIR%\backend.log^)
    pause
    exit /b 1
) else (
    echo ATIVO ^(http://127.0.0.1:8000^)
)

echo.
echo ============================================================
echo   Sistema rodando em segundo plano com sucesso!
echo   Acesse: https://192.168.100.11:5173
echo   Para encerrar tudo, execute: parar-sistema.bat
echo ============================================================
timeout /t 2 /nobreak >nul
exit /b 0
