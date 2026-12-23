@echo off
chcp 65001 >nul
:: Sem expansao atrasada: um "!" na senha do .env sumiria. Vale tambem quando o atualizar-sistema.bat chama este script.
setlocal EnableExtensions DisableDelayedExpansion
title Copia de seguranca do banco - Sistema Estoque TI

:: Copia completa do banco (estrutura, dados e travas do livro-razao), compactada em .zip.
:: Uso: duplo clique (pausa no fim) ou "backup-banco.bat /sem-pausa" (agendador e atualizar-sistema.bat).
:: Para restaurar uma copia, veja a secao "Copia de seguranca do banco" do README da API.

if not defined MARIADB_BIN set "MARIADB_BIN=%LOCALAPPDATA%\Programs\mariadb\bin"
if not defined BASE_DIR set "BASE_DIR=C:\sistema-estoque-ti"
if not defined API_DIR set "API_DIR=%BASE_DIR%\sistema-estoque-ti-api"
if not defined MARIADB_DATA set "MARIADB_DATA=%BASE_DIR%\mariadb-data"
if not defined BACKUP_DIR set "BACKUP_DIR=%BASE_DIR%\backups"
:: Quantos dias de copias ficam guardados na pasta local. As mais antigas sao apagadas.
if not defined DIAS_GUARDAR set "DIAS_GUARDAR=30"
:: Pasta em outra maquina que recebe uma copia de cada arquivo, ex.: \\outro-pc\backups-estoque
:: Em branco, a copia fica so neste servidor.
if not defined COPIA_EXTRA set "COPIA_EXTRA="

if not exist "%BASE_DIR%\logs" mkdir "%BASE_DIR%\logs" >nul 2>&1
if not exist "%BACKUP_DIR%" mkdir "%BACKUP_DIR%" >nul 2>&1
set "LOG=%BASE_DIR%\logs\backup.log"

:: Conexao: a mesma do .env da API (valores padrao se o arquivo nao existir)
set "DB_HOST=127.0.0.1"
set "DB_PORT=3306"
set "DB_DATABASE=estoque_ti"
set "DB_USERNAME=root"
set "DB_PASSWORD="
if exist "%API_DIR%\.env" (
    for /f "usebackq eol=# tokens=1,* delims==" %%a in ("%API_DIR%\.env") do (
        if /i "%%a"=="DB_HOST" set "DB_HOST=%%~b"
        if /i "%%a"=="DB_PORT" set "DB_PORT=%%~b"
        if /i "%%a"=="DB_DATABASE" set "DB_DATABASE=%%~b"
        if /i "%%a"=="DB_USERNAME" set "DB_USERNAME=%%~b"
        if /i "%%a"=="DB_PASSWORD" set "DB_PASSWORD=%%~b"
    )
)
:: A senha vai por variavel de ambiente, para nao aparecer na lista de processos.
if defined DB_PASSWORD set "MYSQL_PWD=%DB_PASSWORD%"

set "DUMP=%MARIADB_BIN%\mariadb-dump.exe"
if not exist "%DUMP%" set "DUMP=%MARIADB_BIN%\mysqldump.exe"
set "ADMIN=%MARIADB_BIN%\mariadb-admin.exe"
if not exist "%ADMIN%" set "ADMIN=%MARIADB_BIN%\mysqladmin.exe"
set "SERVIDOR_DB=%MARIADB_BIN%\mariadbd.exe"
if not exist "%SERVIDOR_DB%" set "SERVIDOR_DB=%MARIADB_BIN%\mysqld.exe"

call :registrar "Inicio da copia de seguranca do banco %DB_DATABASE%."
if not exist "%DUMP%" (
    call :registrar "[ERRO] mariadb-dump nao encontrado em %MARIADB_BIN%."
    goto :falhou
)

:: O banco precisa estar no ar. Se estiver parado, sobe so durante a copia.
set "INICIOU_BANCO=0"
netstat -ano | findstr /R /C:":%DB_PORT% .*LISTENING" >nul 2>&1
if not errorlevel 1 goto :banco_ativo
call :registrar "Banco parado: iniciando temporariamente."
set "INICIOU_BANCO=1"
set "VBS=%TEMP%\backup_db_estoque.vbs"
> "%VBS%" echo Set sh = CreateObject^("WScript.Shell"^)
>> "%VBS%" echo sh.Run """%SERVIDOR_DB%"" --defaults-file=""%MARIADB_DATA%\my.ini"" --bind-address=127.0.0.1 --port=%DB_PORT%", 0, False
wscript.exe //nologo "%VBS%"
del "%VBS%" >nul 2>&1
set /a TENTATIVAS=0
:esperar_banco
netstat -ano | findstr /R /C:":%DB_PORT% .*LISTENING" >nul 2>&1
if not errorlevel 1 goto :banco_ativo
set /a TENTATIVAS+=1
if %TENTATIVAS% geq 20 (
    call :registrar "[ERRO] O banco nao subiu na porta %DB_PORT%."
    goto :falhou
)
ping 127.0.0.1 -n 2 >nul
goto :esperar_banco
:banco_ativo

for /f %%t in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmm"') do set "CARIMBO=%%t"
set "NOME=estoque-%DB_DATABASE%-%CARIMBO%"
set "ARQ_SQL=%BACKUP_DIR%\%NOME%.sql"
set "ARQ_FINAL=%ARQ_SQL%"

:: --single-transaction: copia consistente sem parar o sistema. --triggers: leva as travas do livro-razao.
"%DUMP%" --host=%DB_HOST% --port=%DB_PORT% --user=%DB_USERNAME% --single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4 --result-file="%ARQ_SQL%" %DB_DATABASE% 2>> "%LOG%"
if errorlevel 1 (
    call :registrar "[ERRO] O mariadb-dump falhou. Detalhes nas linhas acima deste log."
    del "%ARQ_SQL%" >nul 2>&1
    goto :parar_banco_e_falhar
)
:: O mariadb-dump so escreve esta linha no fim: sem ela, a copia ficou pela metade.
findstr /c:"Dump completed" "%ARQ_SQL%" >nul 2>&1
if errorlevel 1 (
    call :registrar "[ERRO] A copia ficou incompleta e foi descartada."
    del "%ARQ_SQL%" >nul 2>&1
    goto :parar_banco_e_falhar
)

:: Compacta com o tar do proprio Windows (o do Git nao entende C:\). Sem ele, fica o .sql mesmo.
set "TAR=%SystemRoot%\System32\tar.exe"
if not exist "%TAR%" goto :compactado
"%TAR%" -a -c -f "%BACKUP_DIR%\%NOME%.zip" -C "%BACKUP_DIR%" "%NOME%.sql" >nul 2>> "%LOG%"
if errorlevel 1 goto :compactado
del "%ARQ_SQL%" >nul 2>&1
set "ARQ_FINAL=%BACKUP_DIR%\%NOME%.zip"
:compactado

for %%f in ("%ARQ_FINAL%") do set "TAMANHO=%%~zf"
call :registrar "Copia criada: %ARQ_FINAL% (%TAMANHO% bytes)."

:: Apaga da pasta local as copias com mais de DIAS_GUARDAR dias
forfiles /p "%BACKUP_DIR%" /m "estoque-*.*" /d -%DIAS_GUARDAR% /c "cmd /c del /q @path" >nul 2>&1

if not defined COPIA_EXTRA goto :sem_copia_extra
copy /y "%ARQ_FINAL%" "%COPIA_EXTRA%\" >nul 2>&1
if errorlevel 1 (
    call :registrar "[AVISO] Nao foi possivel copiar para %COPIA_EXTRA%. A copia local esta feita."
) else (
    call :registrar "Copia extra enviada para %COPIA_EXTRA%."
)
:sem_copia_extra

call :parar_banco
call :registrar "Copia de seguranca concluida."
if /i not "%~1"=="/sem-pausa" pause
exit /b 0

:parar_banco_e_falhar
call :parar_banco
:falhou
call :registrar "[ERRO] Copia de seguranca NAO foi feita. Veja %LOG%."
if /i not "%~1"=="/sem-pausa" pause
exit /b 1

:parar_banco
if "%INICIOU_BANCO%"=="1" "%ADMIN%" -h 127.0.0.1 -P %DB_PORT% -u %DB_USERNAME% shutdown >nul 2>&1
exit /b 0

:registrar
echo %~1
>> "%LOG%" echo [%date% %time:~0,8%] %~1
exit /b 0
