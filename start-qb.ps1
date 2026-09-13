# Start AMIT Mastery AI Question Bank on Windows
# powershell -ExecutionPolicy Bypass -File .\start-qb.ps1

$qb = Join-Path $PSScriptRoot 'AI\QB'
$python = Join-Path $qb '.venv\Scripts\python.exe'

if (-not (Test-Path $python)) {
    Write-Host "QB virtual environment not found." -ForegroundColor Yellow
    Write-Host "Create it with:"
    Write-Host "  cd AI\QB"
    Write-Host "  python -m venv .venv"
    Write-Host "  .\.venv\Scripts\python.exe -m pip install -r requirements.txt"
    exit 1
}

Set-Location $qb

$env:PYTHONUTF8 = '1'
$env:PYTHONIOENCODING = 'utf-8'

Write-Host "=== AMIT Mastery - AI Question Bank ===" -ForegroundColor Cyan
Write-Host ("http" + "://127.0.0.1:8002/docs") -ForegroundColor Green
Write-Host ""

& $python -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload