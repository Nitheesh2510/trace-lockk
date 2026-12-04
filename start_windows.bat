@echo off
cd /d "%~dp0"
if not exist .venv\Scripts\python.exe python -m venv .venv
if errorlevel 1 exit /b 1
.venv\Scripts\python.exe -m pip install -r requirements.txt
if errorlevel 1 exit /b 1
if not defined AGENTSHIELD_HUMAN_KEY set "AGENTSHIELD_HUMAN_KEY=local-demo-human-key-change-me"
echo Open http://127.0.0.1:8000 and enter the configured human key.
echo Default local demo key: local-demo-human-key-change-me
.venv\Scripts\python.exe -m uvicorn agentshield.main:app --host 127.0.0.1 --port 8000
