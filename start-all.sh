#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

BACKEND_DIR="$ROOT_DIR/Mastery-Back-end"
FRONTEND_DIR="$ROOT_DIR/mastery-front-end"
CHATBOT_DIR="$ROOT_DIR/AI/ChatBot"
QB_DIR="$ROOT_DIR/AI/QB"

CHATBOT_PYTHON="$CHATBOT_DIR/.venv/bin/python"
QB_PYTHON="$QB_DIR/.venv/bin/python"

echo "Starting AMIT LMS Mastery services..."

(
  cd "$BACKEND_DIR"
  php artisan serve --host=127.0.0.1 --port=8000
) &
BACKEND_PID=$!

(
  cd "$FRONTEND_DIR"
  npm run dev -- --host 127.0.0.1 --port 3000
) &
FRONTEND_PID=$!

if [[ -x "$CHATBOT_PYTHON" ]]; then
  (
    cd "$CHATBOT_DIR"
    export PYTHONUTF8=1
    export PYTHONIOENCODING=utf-8
    exec "$CHATBOT_PYTHON" -m uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
  ) &
  CHATBOT_PID=$!
else
  echo "ChatBot skipped: AI/ChatBot/.venv is missing."
  CHATBOT_PID=""
fi

if [[ -x "$QB_PYTHON" ]]; then
  (
    cd "$QB_DIR"
    export PYTHONUTF8=1
    export PYTHONIOENCODING=utf-8
    exec "$QB_PYTHON" -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
  ) &
  QB_PID=$!
else
  echo "QB skipped: AI/QB/.venv is missing."
  QB_PID=""
fi

cleanup() {
  echo ""
  echo "Stopping services..."

  kill "$BACKEND_PID" "$FRONTEND_PID" 2>/dev/null || true

  if [[ -n "$CHATBOT_PID" ]]; then
    kill "$CHATBOT_PID" 2>/dev/null || true
  fi

  if [[ -n "$QB_PID" ]]; then
    kill "$QB_PID" 2>/dev/null || true
  fi
}

trap cleanup EXIT INT TERM

echo ""
echo "Portal       : localhost port 3000"
echo "Laravel API  : 127.0.0.1 port 8000"
echo "ChatBot      : 127.0.0.1 port 8001"
echo "Question Bank: 127.0.0.1 port 8002"
echo ""
echo "Press Ctrl+C to stop all services."

wait
