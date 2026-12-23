@echo off
chcp 65001 >nul
setlocal
title Agendar copia de seguranca - Sistema Estoque TI

:: Cria (ou atualiza) a tarefa do Agendador do Windows que faz a copia do banco todo dia.
:: Rode uma vez no servidor, com o usuario que roda o sistema. Rodar de novo so troca o horario.

set "BASE_DIR=C:\sistema-estoque-ti"
:: Usa o script de dentro do repositorio: cada atualizacao traz a versao nova sem copiar nada.
set "SCRIPT=%BASE_DIR%\sistema-estoque-ti-api\scripts\windows\backup-banco.bat"
:: Horario da copia (24h). O servidor precisa estar ligado e com este usuario conectado nesse horario.
set "HORARIO=22:00"
set "TAREFA=Estoque TI - Copia de seguranca"

if not exist "%SCRIPT%" (
    echo [ERRO] Nao encontrei %SCRIPT%
    pause
    exit /b 1
)

schtasks /Create /TN "%TAREFA%" /TR "\"%SCRIPT%\" /sem-pausa" /SC DAILY /ST %HORARIO% /F
if errorlevel 1 (
    echo [ERRO] Nao foi possivel criar a tarefa agendada.
    pause
    exit /b 1
)

echo.
echo Copia agendada para todos os dias as %HORARIO%.
echo As copias ficam em %BASE_DIR%\backups e o registro em %BASE_DIR%\logs\backup.log
echo Para conferir agora: abra o Agendador de Tarefas, clique com o botao direito em
echo "%TAREFA%" e escolha Executar.
pause
