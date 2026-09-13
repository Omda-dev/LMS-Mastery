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