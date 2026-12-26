@echo off
REM ===================================================
REM  Network Monitor - Instalação de Dependências
REM ===================================================

color 0A
echo.
echo ===================================================
echo   Network Monitor - Instalador de Dependências
echo ===================================================
echo.

REM Detectar Python
python --version >nul 2>&1
if errorlevel 1 (
    echo [ERRO] Python não encontrado no PATH!
    echo.
    echo Opções:
    echo  1. Instale Python 3.8+
    echo  2. Adicione Python ao PATH do Windows
    echo.
    pause
    exit /b 1
)

echo [INFO] Python detectado
python --version
echo.

REM Atualizar pip
echo [INFO] Atualizando pip...
python -m pip install --upgrade pip setuptools wheel >nul 2>&1
if errorlevel 1 (
    echo [AVISO] Falha ao atualizar pip, continuando mesmo assim...
)

echo.
echo ===================================================
echo   Instalando Dependências do requirements.txt
echo ===================================================
echo.

REM Instalar dependências do requirements.txt
echo [INFO] Lendo requirements.txt...
if not exist "requirements.txt" (
    echo [ERRO] Arquivo requirements.txt não encontrado!
    echo       Certifique-se de estar no diretório backend
    pause
    exit /b 1
)

echo [INFO] Instalando pacotes...
python -m pip install -r requirements.txt
if errorlevel 1 (
    echo.
    echo [ERRO] Falha na instalação!
    pause
    exit /b 1
)

echo.
echo ===================================================
echo   Verificando Instalação
echo ===================================================
echo.

REM Verificar instalações críticas
echo [INFO] Verificando pacotes críticos...

python -c "import flask; print('[OK] Flask ' + flask.__version__)" || echo [ERRO] Flask não instalado!
python -c "import chardet; print('[OK] Chardet instalado')" || echo [ERRO] Chardet não instalado!
python -c "import ping3; print('[OK] Ping3 instalado')" || echo [ERRO] Ping3 não instalado!
python -c "import apscheduler; print('[OK] APScheduler instalado')" || echo [ERRO] APScheduler não instalado!
python -c "import flask_cors; print('[OK] Flask-CORS instalado')" || echo [ERRO] Flask-CORS não instalado!

echo.
echo ===================================================
echo   ✅ INSTALAÇÃO CONCLUÍDA COM SUCESSO!
echo ===================================================
echo.
echo Para iniciar o Network Monitor, execute:
echo   cd .. (volte uma pasta)
echo   python backend/app.py
echo.
pause
