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
CHATBOT_PORT = 8001
QB_PORT = 8002

def is_port_in_use(port: int) -> bool:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        return s.connect_ex(('127.0.0.1', port)) == 0

def main():
    print('=' * 70)
    print('>> [MASTERY AI RUNNER] Starting Dual AI Services in 1 Terminal')
    print('=' * 70)

    # Pre-flight port checks
    if is_port_in_use(CHATBOT_PORT):
        print(f'[WARNING] Port {CHATBOT_PORT} is already in use! ChatBot might fail to bind.')
    if is_port_in_use(QB_PORT):
        print(f'[WARNING] Port {QB_PORT} is already in use! Question Bank might fail to bind.')

    print(f'-> [1/2] Launching ChatBot Service on http://127.0.0.1:{CHATBOT_PORT} ...')
    p_chatbot = subprocess.Popen(
        [PYTHON_EXE, '-m', 'uvicorn', 'app.main:app', '--host', '127.0.0.1', '--port', str(CHATBOT_PORT), '--reload'],
        cwd=str(CHATBOT_DIR)
    )

    print(f'-> [2/2] Launching Question Bank (QB) on http://127.0.0.1:{QB_PORT} ...')
    p_qb = subprocess.Popen(
        [PYTHON_EXE, '-m', 'uvicorn', 'app.main:app', '--host', '127.0.0.1', '--port', str(QB_PORT), '--reload'],
        cwd=str(QB_DIR)
    )

    print('-' * 70)
    print('>> Both services are running concurrently!')
    print('   ChatBot URL:       http://127.0.0.1:8001')
    print('   Question Bank URL: http://127.0.0.1:8002')
    print('   Docs / Swagger:    http://127.0.0.1:8001/docs | http://127.0.0.1:8002/docs')
    print('>> Press Ctrl+C at any time to gracefully shut down both services.')
    print('-' * 70)

    try:
        while True:
            # Check if any process terminated unexpectedly
            ret_chat = p_chatbot.poll()
            ret_qb = p_qb.poll()

            if ret_chat is not None:
                print(f'[ERROR] ChatBot service exited with code {ret_chat}')
                break
            if ret_qb is not None:
                print(f'[ERROR] Question Bank service exited with code {ret_qb}')
                break

            time.sleep(0.5)

    except KeyboardInterrupt:
        print("\n[SHUTDOWN] Received Ctrl+C. Stopping AI services...")
    finally:
        for name, proc in [('ChatBot', p_chatbot), ('Question Bank', p_qb)]:
            if proc and proc.poll() is None:
                try:
                    proc.terminate()
                    proc.wait(timeout=3)
                except Exception:
                    proc.kill()
        print('>> [SHUTDOWN COMPLETE] All AI services cleanly stopped.')

if __name__ == '__main__':
    main()
