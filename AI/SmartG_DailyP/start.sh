#!/bin/bash
# Start script for Smart Group & Daily Plan Studio (Port 8003)
DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" >/dev/null 2>&1 && pwd )"
cd "$DIR"

echo "================================================================="
echo ">> Launching Smart Group & Daily Plan Studio on http://127.0.0.1:8003"
echo "================================================================="

# Check if venv exists in parent AI folder
if [ -f "../venv/bin/activate" ]; then
    source ../venv/bin/activate
fi

python3 main.py
