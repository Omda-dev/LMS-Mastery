# تشغيل خدمة الشات بوت (FastAPI) على ويندوز
#   powershell -ExecutionPolicy Bypass -File D:\mastery-integration\start-chatbot.ps1

$ai = 'D:\mastery-integration\AI\AMIT-LMS-Mastery-mohamed-reedy-mastery-chat-bot 2'

# كاش موديلات HuggingFace على D: — القرص C: ضيّق، وبدونها هيعيد تحميل 2.5 جيجا
$env:HF_HOME = 'D:\hf-cache'
$env:HF_HUB_CACHE = 'D:\hf-cache\hub'
$env:HF_HUB_DISABLE_SYMLINKS_WARNING = '1'
$env:TEMP = 'D:\temp'
$env:TMP = 'D:\temp'

# ترميز الكونسول الافتراضي (cp1252) مش بيستحمل رموز زي "—" اللي في ردود الشات
$env:PYTHONUTF8 = '1'
$env:PYTHONIOENCODING = 'utf-8'

Set-Location $ai

Write-Host "=== AMIT Mastery — AI Chatbot ===" -ForegroundColor Cyan
Write-Host "  http://127.0.0.1:8001/docs" -ForegroundColor Green
Write-Host "  (Ctrl+C للإيقاف)" -ForegroundColor DarkGray
Write-Host ""

# run_win.py وليس uvicorn مباشرة: psycopg غير المتزامن لا يعمل مع ProactorEventLoop
& '.\venv\Scripts\python.exe' run_win.py
