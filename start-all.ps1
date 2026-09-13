# Start all AMIT LMS Mastery development services on Windows.
# powershell -ExecutionPolicy Bypass -File .\start-all.ps1

$root = $PSScriptRoot
$back = Join-Path $root 'Mastery-Back-end'
$front = Join-Path $root 'mastery-front-end'
$chatbotScript = Join-Path $root 'start-chatbot.ps1'
$qbScript = Join-Path $root 'start-qb.ps1'

function Test-Port([int]$port) {
    [bool](Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue)
}

function Start-Service-Window([string]$title, [string]$command) {
    Start-Process powershell -ArgumentList @(
        '-NoExit',
        '-ExecutionPolicy', 'Bypass',
        '-Command',
        "`$Host.UI.RawUI.WindowTitle='$title'; $command"
    )
}

# Bring the checkout up to date before anything starts. A pull can carry new
# migrations, new dependencies and new demo data, and without these the app
# launches into empty or broken screens that read as bugs. Migrations and seeds
# are safe to re-run, so this is cheap on an already-current checkout.
Write-Host "Preparing..." -ForegroundColor Cyan

if (-not (Test-Path (Join-Path $back 'vendor'))) {
    Write-Host "  composer install" -ForegroundColor DarkGray
    Push-Location $back; composer install --no-interaction; Pop-Location
}

if (-not (Test-Path (Join-Path $front 'node_modules'))) {
    Write-Host "  npm install" -ForegroundColor DarkGray
    Push-Location $front; npm install; Pop-Location
}

Push-Location $back
Write-Host "  php artisan migrate" -ForegroundColor DarkGray
php artisan migrate --force
Write-Host "  php artisan db:seed" -ForegroundColor DarkGray
php artisan db:seed --force
Pop-Location
Write-Host ""

# Laravel API - Port 8000
if (Test-Port 8000) {
    Write-Host "Laravel :8000 already running - skip" -ForegroundColor DarkYellow
} else {
    Write-Host "Laravel -> 127.0.0.1:8000" -ForegroundColor Cyan
    Start-Service-Window 'Mastery - Laravel' "Set-Location '$back'; php artisan serve --host=127.0.0.1 --port=8000"
}

# React/Vite Portal - Port 3000
if (Test-Port 3000) {
    Write-Host "Portal :3000 already running - skip" -ForegroundColor DarkYellow
} else {
    Write-Host "Portal -> localhost:3000" -ForegroundColor Cyan
    Start-Service-Window 'Mastery - Portal' "Set-Location '$front'; npm run dev -- --host 127.0.0.1 --port 3000"
}

# AI ChatBot - Port 8001
if (Test-Port 8001) {
    Write-Host "ChatBot :8001 already running - skip" -ForegroundColor DarkYellow
} else {
    Write-Host "ChatBot -> 127.0.0.1:8001" -ForegroundColor Cyan
    Start-Service-Window 'Mastery - ChatBot' "& '$chatbotScript'"
}

# AI Question Bank - Port 8002
if (Test-Port 8002) {
    Write-Host "QB :8002 already running - skip" -ForegroundColor DarkYellow
} else {
    Write-Host "QB -> 127.0.0.1:8002" -ForegroundColor Cyan
    Start-Service-Window 'Mastery - Question Bank' "& '$qbScript'"
}

Write-Host ""
Write-Host "Portal        : localhost:3000" -ForegroundColor Green
Write-Host "Laravel API   : 127.0.0.1:8000" -ForegroundColor Green
Write-Host "ChatBot       : 127.0.0.1:8001" -ForegroundColor Green
Write-Host "Question Bank : 127.0.0.1:8002" -ForegroundColor Green