#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
QB_DIR="$ROOT_DIR/AI/QB"
PYTHON="$QB_DIR/.venv/bin/python"

if [[ ! -x "$PYTHON" ]]; then
  echo "QB virtual environment not found."
  echo "Create it with:"
  echo "  cd AI/QB"
  echo "  python3 -m venv .venv"
  echo "  ./.venv/bin/python -m pip install -r requirements.txt"
  exit 1
fi

cd "$QB_DIR"

export PYTHONUTF8=1
export PYTHONIOENCODING=utf-8

echo "=== AMIT Mastery - AI Question Bank ==="
echo 'Question Bank docs: http://127.0.0.1:8002/docs'
echo ""

exec "$PYTHON" -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
