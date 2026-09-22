import sys
import os
import subprocess
import time
import socket
from pathlib import Path

ROOT_DIR = Path(__file__).parent.resolve()
PYTHON_EXE = sys.executable

CHATBOT_DIR = ROOT_DIR / 'ChatBot'
QB_DIR = ROOT_DIR / 'QB'
SMARTG_DIR = ROOT_DIR / 'SmartG_DailyP'

CHATBOT_PORT = 8001
QB_PORT = 8002
SMARTG_PORT = 8003

CHILD_ENV = {
    **os.environ,
    "PYTHONUNBUFFERED": "1",
    "PYTHONIOENCODING": "utf-8",
    "PYTHONUTF8": "1"
}

def is_port_in_use(port: int) -> bool:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        return s.connect_ex(('127.0.0.1', port)) == 0

def start_chatbot():
    print(f'-> Launching ChatBot Service on http://127.0.0.1:{CHATBOT_PORT} ...')
    return subprocess.Popen(
        [PYTHON_EXE, '-m', 'uvicorn', 'app.main:app', '--host', '127.0.0.1', '--port', str(CHATBOT_PORT), '--reload'],
        cwd=str(CHATBOT_DIR),
        env=CHILD_ENV
    )

def start_qb():
    print(f'-> Launching Question Bank (QB) on http://127.0.0.1:{QB_PORT} ...')
    return subprocess.Popen(
        [PYTHON_EXE, '-m', 'uvicorn', 'app.main:app', '--host', '127.0.0.1', '--port', str(QB_PORT), '--reload'],
        cwd=str(QB_DIR),
        env=CHILD_ENV
    )

def start_smartg_dailyp():
    print(f'-> Launching Smart Group & Daily Plan on http://127.0.0.1:{SMARTG_PORT} ...')
    return subprocess.Popen(
        [PYTHON_EXE, 'main.py'],
        cwd=str(SMARTG_DIR),
        env=CHILD_ENV
    )

def main():
    print('=' * 75)
    print('>> [MASTERY AI RUNNER] Starting Unified Trio AI Services (Self-Healing)')
    print('=' * 75)

    # Pre-flight port checks
    for port, name in [(CHATBOT_PORT, 'ChatBot'), (QB_PORT, 'Question Bank'), (SMARTG_PORT, 'Smart Group & Daily Plan')]:
        if is_port_in_use(port):
            print(f'[WARNING] Port {port} ({name}) is already in use! Service might fail to bind.')

    p_chatbot = start_chatbot()
    p_qb = start_qb()
    p_smartg = start_smartg_dailyp()

    print('-' * 75)
    print('>> All three AI services are running concurrently!')
    print(f'   1. ChatBot:                 http://127.0.0.1:{CHATBOT_PORT}   (Docs: /docs)')
    print(f'   2. Question Bank (QB):      http://127.0.0.1:{QB_PORT}   (Docs: /docs)')
    print(f'   3. Smart Group & Daily Plan: http://127.0.0.1:{SMARTG_PORT}   (Docs: /docs | Studio: /)')
    print('>> Self-healing active: services will automatically restart if they crash or exit.')
    print('>> Press Ctrl+C at any time to gracefully shut down all services.')
    print('-' * 75)

    shutdown_requested = False

    try:
        while not shutdown_requested:
            # Auto-restart ChatBot
            ret_chat = p_chatbot.poll()
            if ret_chat is not None and not shutdown_requested:
                print(f'\n[AUTO-RECOVERY] ChatBot exited (code: {ret_chat}). Restarting in 1.5s...')
                time.sleep(1.5)
                p_chatbot = start_chatbot()

            # Auto-restart Question Bank
            ret_qb = p_qb.poll()
            if ret_qb is not None and not shutdown_requested:
                print(f'\n[AUTO-RECOVERY] Question Bank exited (code: {ret_qb}). Restarting in 1.5s...')
                time.sleep(1.5)
                p_qb = start_qb()

            # Auto-restart Smart Group & Daily Plan
            ret_sg = p_smartg.poll()
            if ret_sg is not None and not shutdown_requested:
                print(f'\n[AUTO-RECOVERY] Smart Group & Daily Plan exited (code: {ret_sg}). Restarting in 1.5s...')
                time.sleep(1.5)
                p_smartg = start_smartg_dailyp()

            time.sleep(0.5)

    except KeyboardInterrupt:
        shutdown_requested = True
        print("\n[SHUTDOWN] Received Ctrl+C. Stopping all AI services...")
    finally:
        for name, proc in [('ChatBot', p_chatbot), ('Question Bank', p_qb), ('Smart Group & Daily Plan', p_smartg)]:
            if proc and proc.poll() is None:
                try:
                    proc.terminate()
                    proc.wait(timeout=3)
                except Exception:
                    proc.kill()
        print('>> [SHUTDOWN COMPLETE] All AI services cleanly stopped.')

if __name__ == '__main__':
    main()
