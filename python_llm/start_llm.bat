@echo off
cd /d "%~dp0"
echo Starting SYNAPSE Local Python LLM Server on http://127.0.0.1:5005 ...
python llm_server.py
pause
