# Mastery AI Services: Setup & Running Guide

This guide walks through setting up the unified Python environment for both **ChatBot** (port `8001`) and **Question Bank** (port `8002`) on **Windows** and **macOS / Linux**.

---

## 1. Prerequisites

- **Python**: `3.10`, `3.11`, or `3.12` installed.
- **PostgreSQL**: Version 15+ running with the `pgvector` extension and the `mastery` database created.
- **Groq Cloud API Key**: [console.groq.com](https://console.groq.com/)

---

## 2. Environment Setup

Open a terminal and navigate to the `AI/` folder:

```bash
cd AI
```

### Option A: Windows (PowerShell or Command Prompt)

```powershell
# 1. Create a virtual environment
python -m venv venv

# 2. Activate the virtual environment
# In PowerShell:
.\venv\Scripts\Activate.ps1
# (If blocked by execution policy, run: Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass)

# Or in Command Prompt (CMD):
venv\Scripts\activate.bat

# 3. Upgrade pip and install all unified dependencies
python -m pip install --upgrade pip
pip install -r requirements.txt
```

---

### Option B: macOS / Linux (Terminal / bash / zsh)

```bash
# 1. Create a virtual environment
python3 -m venv venv

# 2. Activate the virtual environment
source venv/bin/activate

# 3. Upgrade pip and install all unified dependencies
python3 -m pip install --upgrade pip
pip install -r requirements.txt
```

> **Note for Apple Silicon (M1/M2/M3/M4)**: PyTorch and Sentence-Transformers install natively via standard wheels. No special flags needed.

---

## 3. Environment Variables (`.env`)

Both services require their respective `.env` files. Copy the example templates:

### Windows:
```powershell
copy ChatBot\.env.example ChatBot\.env
copy QB\.env.example QB\.env
```

### macOS / Linux:
```bash
cp ChatBot/.env.example ChatBot/.env
cp QB/.env.example QB/.env
```

### Required Configuration in both `.env` files:
1. **Groq API Key**:
   ```ini
   GROQ_API_KEY=gsk_your_actual_groq_key_here
   ```
2. **PostgreSQL Credentials**:
   Ensure `DATABASE_URL` matches your local database password and port (default: `5432`, db: `mastery`).

---

## 4. Run Both AI Services in 1 Terminal

With the virtual environment activated, run:

```bash
python run_ai.py
```

### Output:
```text
======================================================================
>> [MASTERY AI RUNNER] Starting Dual AI Services in 1 Terminal
======================================================================
-> [1/2] Launching ChatBot Service on http://127.0.0.1:8001 ...
-> [2/2] Launching Question Bank (QB) on http://127.0.0.1:8002 ...
----------------------------------------------------------------------
>> Both services are running concurrently!
   ChatBot URL:       http://127.0.0.1:8001
   Question Bank URL: http://127.0.0.1:8002
   Docs / Swagger:    http://127.0.0.1:8001/docs | http://127.0.0.1:8002/docs
>> Press Ctrl+C at any time to gracefully shut down both services.
----------------------------------------------------------------------
```

- **ChatBot API**: `http://127.0.0.1:8001` (Docs: `http://127.0.0.1:8001/docs`)
- **Question Bank API**: `http://127.0.0.1:8002` (Docs: `http://127.0.0.1:8002/docs`)
- **Hot-Reload**: Both services auto-reload on file edits.
- **Graceful Shutdown**: Press **`Ctrl + C`** once to terminate both services cleanly.

---

## 5. Troubleshooting & Tips

- **Port already in use**: If port 8001 or 8002 is occupied, terminate any zombie uvicorn processes or free the port:
  - Windows: `netstat -ano | findstr :8001` then `taskkill /PID <PID> /F`
  - macOS/Linux: `lsof -i :8001 -t | xargs kill -9`
- **Re-activating later**:
  - Windows: `.\venv\Scripts\Activate.ps1`
  - macOS/Linux: `source venv/bin/activate`
