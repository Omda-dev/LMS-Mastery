# ðŸŽ“ AMIT LMS Mastery â€” Full-Stack Educational Platform & AI Services

AMIT LMS Mastery is a full-stack Learning Management System integrated with AI-powered educational services.

The platform includes assessment management, AI question generation, Question Bank workflows, student practice and exams, mastery tracking, an educational chatbot, PostgreSQL/pgvector retrieval, and role-based academic workflows.

---

## ðŸ—ï¸ System Architecture

The repository contains four main applications/services:

```text
AMIT-LMS-Mastery/
â”œâ”€â”€ Mastery-Back-end/      # Laravel REST API & Business Logic â€” Port 8000
â”œâ”€â”€ mastery-front-end/     # React + Vite Portal â€” Port 3000
â””â”€â”€ AI/
    â”œâ”€â”€ ChatBot/           # AI Educational Assistant â€” Port 8001
    â””â”€â”€ QB/                # AI Question Bank Service â€” Port 8002
```

### 1. Laravel Backend API (`Mastery-Back-end/`)

- **Framework:** Laravel 11
- **Database:** PostgreSQL with `pgvector`
- **Authentication:** Laravel Sanctum
- **Roles:**
  - System Administrator
  - Academic Administrator
  - Instructor
  - Content Reviewer
  - Student
- **Main responsibilities:**
  - Authentication and authorization
  - Academic structure
  - Assessment management
  - Question Bank integration
  - Practice and exam lifecycle
  - Grading
  - Notifications
  - Mastery workflows
  - AI service integration

Default local URL:

```text
http://127.0.0.1:8000
```

---

### 2. React Frontend Portal (`mastery-front-end/`)

- **Framework:** React 19
- **Build Tool:** Vite
- **Styling:** Tailwind CSS
- **Features:**
  - Question Bank
  - AI question generation
  - Question review workflow
  - Assessment Builder
  - Form Assembly
  - Student Exam Player
  - Practice Player
  - Learning Profile
  - Mastery Progress
  - AI ChatBot UI

Default local URL:

```text
http://localhost:3000
```

---

### 3. AI Educational ChatBot (`AI/ChatBot/`)

- **Framework:** Python 3.10+ / FastAPI
- **AI stack:** LangGraph / LangChain
- **LLM provider:** Groq
- **Embeddings:** HuggingFace multilingual embeddings
- **Vector storage:** PostgreSQL / `pgvector`
- **Port:** `8001`

Default local URL:

```text
http://127.0.0.1:8001
```

API documentation:

```text
http://127.0.0.1:8001/docs
```

---

### 4. AI Question Bank (`AI/QB/`)

The AI Question Bank is a separate FastAPI service used by the Laravel backend for AI-powered assessment workflows.

It supports:

- AI question generation
- Streaming question generation
- Multiple canonical question types
- Question regeneration
- RAG retrieval
- Embedding-based similarity
- PostgreSQL-backed retrieval
- Assessment-specific mark allocation
- Question Bank API endpoints

Main technologies:

- Python 3.10+
- FastAPI
- Groq
- LangChain
- HuggingFace embeddings
- Sentence Transformers
- SQLAlchemy
- PostgreSQL
- psycopg

Default local URL:

```text
http://127.0.0.1:8002
```

API documentation:

```text
http://127.0.0.1:8002/docs
```

---

# âš¡ Prerequisites

Before running the project, install:

- **Git**
- **PHP:** `8.2+`
- **Composer:** `2.5+`
- **Node.js:** `18+` or `20+`
- **npm**
- **Python:** `3.10+`
- **PostgreSQL:** `14+`
- **pgvector PostgreSQL extension**

Enable pgvector inside PostgreSQL when required:

```sql
CREATE EXTENSION IF NOT EXISTS vector;
```

AI services require their own local `.env` configuration.

You will normally need:

- Groq API key
- PostgreSQL credentials
- Optional HuggingFace credentials depending on your setup

---

# ðŸš€ Installation

## Step 1: Clone the Repository

```bash
git clone https://github.com/AMIT-Gen-Camp-2026/AMIT-LMS-Mastery.git AMIT-LMS-Mastery
cd AMIT-LMS-Mastery
```

If you are working on a specific team branch, switch to it after cloning.

Example:

```bash
git checkout Ahmed-FullStack
```

---

# ðŸ› ï¸ Step 2: Laravel Backend Setup

Navigate to:

```text
Mastery-Back-end/
```

Install PHP dependencies:

```bash
cd Mastery-Back-end
composer install
```

### Create `.env`

#### Windows PowerShell

```powershell
Copy-Item .env.example .env
```

#### macOS / Linux

```bash
cp .env.example .env
```

Generate Laravel application key:

```bash
php artisan key:generate
```

Configure PostgreSQL:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=mastery
DB_USERNAME=postgres
DB_PASSWORD=[REDACTED]
```

Example SPA configuration:

```env
SANCTUM_STATEFUL_DOMAINS=localhost:3000,127.0.0.1:3000,localhost,127.0.0.1
```

---

## AI ChatBot Integration

To enable the ChatBot:

```env
CHATBOT_ENABLED=true
CHATBOT_BASE_URL=http://127.0.0.1:8001
```

---

## AI Question Bank Integration

To enable the Question Bank:

```env
QUESTION_BANK_ENABLED=true
QUESTION_BANK_BASE_URL=http://127.0.0.1:8002
QUESTION_BANK_TIMEOUT=300
```

The Laravel backend communicates with the QB service through Question Bank API endpoints such as:

```text
/api/question-bank/generate
/api/question-bank/generate-stream
/api/question-bank/allocate-marks
```

---

## Initialize Database

For a fresh local development database:

```bash
php artisan migrate:fresh --seed
php artisan storage:link
```

> Warning: `migrate:fresh` deletes existing database tables. Do not use it against a database containing data you need to preserve.

Start Laravel:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Laravel API:

```text
http://127.0.0.1:8000
```

---

# ðŸ’» Step 3: React Frontend Setup

Navigate to:

```bash
cd mastery-front-end
```

Install dependencies:

```bash
npm install
```

### Create `.env`

#### Windows PowerShell

```powershell
Copy-Item .env.example .env
```

#### macOS / Linux

```bash
cp .env.example .env
```

Start Vite:

```bash
npm run dev
```

Frontend:

```text
http://localhost:3000
```

---

# ðŸ¤– Step 4: AI ChatBot Setup

The ChatBot is located at:

```text
AI/ChatBot/
```

## Windows

Navigate to the service:

```powershell
cd AI\ChatBot
```

Create the virtual environment:

```powershell
python -m venv .venv
```

Install dependencies:

```powershell
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
```

Create the environment file:

```powershell
Copy-Item .env.example .env
```

Configure `.env` with the required Groq and PostgreSQL settings.

Run the ChatBot:

```powershell
.\.venv\Scripts\python.exe run_win.py
```

Alternatively, from the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-chatbot.ps1
```

ChatBot docs:

```text
http://127.0.0.1:8001/docs
```

---

## macOS / Linux

Navigate to:

```bash
cd AI/ChatBot
```

Create the virtual environment:

```bash
python3 -m venv .venv
```

Install dependencies:

```bash
./.venv/bin/python -m pip install -r requirements.txt
```

Create `.env`:

```bash
cp .env.example .env
```

Run the service:

```bash
./.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
```

Alternatively, from the repository root:

```bash
bash ./start-chatbot.sh
```

or, after making the script executable:

```bash
./start-chatbot.sh
```

---

# ðŸ§  Step 5: AI Question Bank Setup

The Question Bank service is located at:

```text
AI/QB/
```

The FastAPI application entry point is:

```text
app.main:app
```

The service runs locally on:

```text
http://127.0.0.1:8002
```

---

## Windows

Navigate to:

```powershell
cd AI\QB
```

Create a virtual environment:

```powershell
python -m venv .venv
```

Install dependencies:

```powershell
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
```

Create the local environment file:

```powershell
Copy-Item .env.example .env
```

Configure `.env`.

Example:

```env
APP_ENV=local
LOG_LEVEL=INFO
SECRET_KEY=CHANGE_ME

GROQ_API_KEY=
GROQ_MODEL=openai/gpt-oss-120b
GROQ_TEMPERATURE=0.1
GROQ_MAX_TOKENS=4096

HUGGINGFACE_API_KEY=
HUGGINGFACE_EMBEDDING_MODEL=intfloat/multilingual-e5-large
EMBEDDING_DIMENSION=1024

DATABASE_URL=postgresql+psycopg://postgres:YOUR_PASSWORD@127.0.0.1:5432/mastery
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=mastery
DB_USER=postgres
DB_PASSWORD=[REDACTED]
USE_LOCAL_DB=true

MAX_RETRIEVAL_K=15
CHUNK_SIZE=1000
CHUNK_OVERLAP=150
```

Start the QB service:

```powershell
.\.venv\Scripts\python.exe -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
```

Alternatively, from the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-qb.ps1
```

QB API docs:

```text
http://127.0.0.1:8002/docs
```

---

## macOS / Linux

Navigate to:

```bash
cd AI/QB
```

Create the virtual environment:

```bash
python3 -m venv .venv
```

Install dependencies:

```bash
./.venv/bin/python -m pip install -r requirements.txt
```

Create `.env`:

```bash
cp .env.example .env
```

Configure the PostgreSQL and Groq settings.

Run the service:

```bash
./.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
```

Alternatively, from the repository root:

```bash
bash ./start-qb.sh
```

or:

```bash
./start-qb.sh
```

QB docs:

```text
http://127.0.0.1:8002/docs
```

---

# â–¶ï¸ Running All Services

After completing the one-time setup for all applications, the project can be started using the root startup scripts.

The development ports are:

| Service | Port |
|---|---:|
| React Frontend | `3000` |
| Laravel Backend | `8000` |
| AI ChatBot | `8001` |
| AI Question Bank | `8002` |

---

## Windows

From the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-all.ps1
```

The Windows launcher starts:

```text
Frontend         -> 3000
Laravel API      -> 8000
AI ChatBot       -> 8001
AI Question Bank -> 8002
```

Individual AI services can also be started with:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-chatbot.ps1
powershell -ExecutionPolicy Bypass -File .\start-qb.ps1
```

---

## macOS / Linux

Give the shell scripts execute permission once:

```bash
chmod +x start-all.sh start-chatbot.sh start-qb.sh
```

Then run all services:

```bash
./start-all.sh
```

Or start individual AI services:

```bash
./start-chatbot.sh
./start-qb.sh
```

---

# ðŸ”„ Updating an Existing Clone

## Important AI Folder Rename

The AI ChatBot source directory was renamed to:

```text
AI/ChatBot
```

The Question Bank service is located at:

```text
AI/QB
```

Git will move tracked source files when pulling the updated branch.

However, files ignored by Git are local to each developer and are **not automatically moved**, including:

```text
.env
.venv/
```

Therefore, developers who already had the old ChatBot directory should recreate or move their local environment configuration into:

```text
AI/ChatBot/.env
```

and recreate the Python environment if needed.

---

## Recreate ChatBot Environment â€” Windows

```powershell
cd AI\ChatBot

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

---

## Recreate ChatBot Environment â€” macOS / Linux

```bash
cd AI/ChatBot

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

---

## Set Up QB After Pulling

The QB service has its own independent local environment:

```text
AI/QB/.env
AI/QB/.venv/
```

These files are intentionally not committed.

### Windows

```powershell
cd AI\QB

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

### macOS / Linux

```bash
cd AI/QB

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

---

# ðŸ”‘ Default Seeded Accounts

All default seeded accounts use:

```text
12345678
```

| Role | Email | Password |
|---|---|---|
| System Administrator | `system.admin@amit.learning` | `12345678` |
| Academic Administrator | `academic.admin@amit.learning` | `12345678` |
| Content Reviewer | `reviewer@amit.learning` | `12345678` |
| Instructor | `instructor@amit.learning` | `12345678` |
| Student | `student@amit.learning` | `12345678` |

---

# ðŸŒ Development URLs

| Service | URL |
|---|---|
| Frontend | `http://localhost:3000` |
| Laravel API | `http://127.0.0.1:8000` |
| AI ChatBot | `http://127.0.0.1:8001` |
| ChatBot API Docs | `http://127.0.0.1:8001/docs` |
| AI Question Bank | `http://127.0.0.1:8002` |
| Question Bank API Docs | `http://127.0.0.1:8002/docs` |

---

# ðŸ§ª Tests

## Backend Tests

```bash
cd Mastery-Back-end
php artisan test
```

The test environment must use the dedicated testing database configuration rather than the normal development database.

---

## Frontend Tests

```bash
cd mastery-front-end
npm run test
```

Build verification:

```bash
npm run build
```

---

# ðŸ”’ Environment & Security

Never commit:

```text
.env
.venv/
API keys
database passwords
local credentials
```

Each developer should create their own local `.env` files from the committed `.env.example` templates.

---

# ðŸ“Œ Local Development Summary

After setup:

```text
Frontend
http://localhost:3000

Laravel
http://127.0.0.1:8000

ChatBot
http://127.0.0.1:8001

Question Bank
http://127.0.0.1:8002
```

The Laravel backend communicates with the two AI services locally through:

```text
ChatBot -> Port 8001
QB      -> Port 8002
```

This keeps the React frontend connected to Laravel while Laravel remains responsible for communication with the AI services.