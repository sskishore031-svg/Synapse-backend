@echo off
setlocal
cd /d "%~dp0"

echo Checking Python dependencies for SYNAPSE Local AI Server...
python -c "import fastapi, uvicorn, transformers, torch, accelerate" >nul 2>&1
if errorlevel 1 (
    echo Installing missing packages: fastapi uvicorn transformers torch accelerate...
    pip install fastapi uvicorn transformers torch accelerate
    if errorlevel 1 (
        echo Failed to install required Python packages.
        pause
        exit /b 1
    )
)

echo Starting SYNAPSE Local AI Server (Qwen/Qwen2.5-0.5B-Instruct) on http://127.0.0.1:8000 ...
python -m uvicorn server:app --host 127.0.0.1 --port 8000
