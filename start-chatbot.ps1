# Start AMIT Mastery AI ChatBot on Windows
# powershell -ExecutionPolicy Bypass -File .\start-chatbot.ps1

$ai = Join-Path $PSScriptRoot 'AI\ChatBot'
$python = Join-Path $ai '.venv\Scripts\python.exe'

if (-not (Test-Path $python)) {
    Write-Host "ChatBot virtual environment not found." -ForegroundColor Yellow
    Write-Host "Create it with:"
    Write-Host "  cd AI\ChatBot"
    Write-Host "  python -m venv .venv"
    Write-Host "  .\.venv\Scripts\python.exe -m pip install -r requirements.txt"
    exit 1
}

Set-Location $ai

$env:PYTHONUTF8 = '1'
$env:PYTHONIOENCODING = 'utf-8'

Write-Host "=== AMIT Mastery - AI ChatBot ===" -ForegroundColor Cyan
Write-Host "http://127.0.0.1:8001/docs" -ForegroundColor Green
Write-Host ""

& $python run_win.py
