# تشغيل خدمات AMIT LMS Mastery التلاتة، كل واحدة في نافذة.
#   powershell -ExecutionPolicy Bypass -File D:\mastery-integration\start-all.ps1
#
# PostgreSQL خدمة ويندوز وبتشتغل لوحدها، فمش محتاجة تشغيل من هنا.

$root  = 'D:\mastery-integration'
$back  = Join-Path $root 'Mastery-Back-end'
$front = Join-Path $root 'mastery-front-end'
$ai    = Join-Path $root 'AI\AMIT-LMS-Mastery-mohamed-reedy-mastery-chat-bot 2'

$FRONTEND_PORT = 3001   # 3000 مشغول بمشروع D:\mastery3

function Test-Port([int]$port) {
    [bool](Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue)
}

function Start-Service-Window([string]$title, [string]$command) {
    Start-Process powershell -ArgumentList @('-NoExit', '-Command', "`$Host.UI.RawUI.WindowTitle='$title'; $command")
}

# --- Laravel API -------------------------------------------------------------
if (Test-Port 8000) {
    Write-Host "== Laravel   :8000  شغال بالفعل — تخطّي" -ForegroundColor DarkYellow
} else {
    Write-Host "== Laravel   -> http://127.0.0.1:8000" -ForegroundColor Cyan
    Start-Service-Window 'Mastery - Laravel' "Set-Location '$back'; php artisan serve --port=8000"
}

# --- React portal ------------------------------------------------------------
if (Test-Port $FRONTEND_PORT) {
    Write-Host "== Portal    :$FRONTEND_PORT  شغال بالفعل — تخطّي" -ForegroundColor DarkYellow
} else {
    Write-Host "== Portal    -> http://localhost:$FRONTEND_PORT" -ForegroundColor Cyan
    # npm run dev مثبّت على بورت 3000 بـ strictPort، فبنمرّر البورت صراحةً
    Start-Service-Window 'Mastery - Portal' "Set-Location '$front'; npx vite --configLoader runner --port $FRONTEND_PORT --strictPort"
}

# --- AI chatbot --------------------------------------------------------------
if (Test-Port 8001) {
    Write-Host "== Chatbot   :8001  شغال بالفعل — تخطّي" -ForegroundColor DarkYellow
} elseif (Test-Path (Join-Path $ai 'venv\Scripts\python.exe')) {
    Write-Host "== Chatbot   -> http://127.0.0.1:8001/docs" -ForegroundColor Cyan
    # run_win.py وليس uvicorn مباشرة: psycopg غير المتزامن لا يعمل مع ProactorEventLoop.
    # HF_HOME على D: لأن كاش الموديلات 2.5 جيجا و C: ضيّقة.
    Start-Service-Window 'Mastery - Chatbot' @"
Set-Location '$ai'
`$env:HF_HOME='D:\hf-cache'; `$env:HF_HUB_CACHE='D:\hf-cache\hub'; `$env:HF_HUB_DISABLE_SYMLINKS_WARNING='1'
`$env:PYTHONUTF8='1'; `$env:PYTHONIOENCODING='utf-8'
`$env:TEMP='D:\temp'; `$env:TMP='D:\temp'
.\venv\Scripts\python.exe run_win.py
"@
} else {
    Write-Host "!! تخطّي الشات بوت: الـ venv مش موجود" -ForegroundColor Yellow
}

Write-Host ""
Write-Host "الشات بوت بياخد دقيقة تقريباً يحمّل الموديلات." -ForegroundColor DarkGray
Write-Host "افتح:  http://localhost:$FRONTEND_PORT" -ForegroundColor Green
