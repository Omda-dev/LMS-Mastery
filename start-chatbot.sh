#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
AI_DIR="$ROOT_DIR/AI/ChatBot"
PYTHON="$AI_DIR/.venv/bin/python"

if [[ ! -x "$PYTHON" ]]; then
  echo "ChatBot virtual environment not found."
  echo "Create it with:"
  echo "  cd AI/ChatBot"
  echo "  python3 -m venv .venv"
  echo "  ./.venv/bin/python -m pip install -r requirements.txt"
  exit 1
fi

cd "$AI_DIR"

export PYTHONUTF8=1
export PYTHONIOENCODING=utf-8

echo "=== AMIT Mastery - AI ChatBot ==="
echo 'ChatBot docs: http://127.0.0.1:8001/docs'
echo ""

exec "$PYTHON" -m uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
