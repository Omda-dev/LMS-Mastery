# AMIT LMS Mastery - Full-Stack Educational Platform and AI Services

AMIT LMS Mastery is a full-stack Learning Management System integrated with AI-powered educational services.

The platform includes assessment management, AI question generation, Question Bank workflows, student practice and exams, mastery tracking, an educational chatbot, PostgreSQL/pgvector retrieval, and role-based academic workflows.

---

## System Architecture

The repository contains four main applications/services:

```text
AMIT-LMS-Mastery/
|
|-- Mastery-Back-end/      Laravel REST API and Business Logic - Port 8000
|
|-- mastery-front-end/     React and Vite Portal - Port 3000
|
`-- AI/
    |
    |-- ChatBot/           AI Educational Assistant - Port 8001
    |
    `-- QB/                AI Question Bank Service - Port 8002
```

---

## 1. Laravel Backend API

Directory:

```text
Mastery-Back-end/
```

Main technologies:

- Laravel 11
- PostgreSQL
- pgvector
- Laravel Sanctum
- Role-based access control

Supported roles:

- System Administrator
- Academic Administrator
- Instructor
- Content Reviewer
- Student

Main responsibilities:

- Authentication and authorization
- Academic structure management
- Assessment management
- Question Bank integration
- Practice workflows
- Exam attempt lifecycle
- Grading
- Notifications
- Mastery workflows
- AI service integration

Default local URL:

```text
http://127.0.0.1:8000
```

---

## 2. React Frontend Portal

Directory:

```text
mastery-front-end/
```

Main technologies:

- React 19
- Vite
- Tailwind CSS

Main features:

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

## 3. AI Educational ChatBot

Directory:

```text
AI/ChatBot/
```

Main technologies:

- Python 3.10+
- FastAPI
- LangGraph
- LangChain
- Groq
- HuggingFace embeddings
- PostgreSQL
- pgvector

Default local URL:

```text
http://127.0.0.1:8001
```

API documentation:

```text
http://127.0.0.1:8001/docs
```

---

## 4. AI Question Bank

Directory:

```text
AI/QB/
```

The AI Question Bank is a separate FastAPI service used by the Laravel backend for AI-powered assessment workflows.

Main features:

- AI question generation
- Streaming question generation
- Canonical question type support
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

# Prerequisites

Install the following before running the project:

- Git
- PHP 8.2+
- Composer 2.5+
- Node.js 18+ or 20+
- npm
- Python 3.10+
- PostgreSQL 14+
- pgvector PostgreSQL extension

Enable pgvector when required:

```sql
CREATE EXTENSION IF NOT EXISTS vector;
```

The AI services also require local environment configuration.

Depending on your setup, you may need:

- Groq API key
- PostgreSQL credentials
- HuggingFace credentials

---

# Installation

## Step 1: Clone the Repository

```bash
git clone https://github.com/AMIT-Gen-Camp-2026/AMIT-LMS-Mastery.git
cd AMIT-LMS-Mastery
```

Switch to the team branch when required:

```bash
git checkout Ahmed-FullStack
```

To get the latest changes later:

```bash
git pull origin Ahmed-FullStack
```

---

# Step 2: Laravel Backend Setup

Navigate to the backend:

```bash
cd Mastery-Back-end
```

Install PHP dependencies:

```bash
composer install
```

## Create the environment file

### Windows PowerShell

```powershell
Copy-Item .env.example .env
```

### macOS / Linux

```bash
cp .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

Configure PostgreSQL inside `.env`:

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

## ChatBot Integration

To enable the ChatBot service:

```env
CHATBOT_ENABLED=true
CHATBOT_BASE_URL=http://127.0.0.1:8001
```

---

## Question Bank Integration

To enable the Question Bank service:

```env
QUESTION_BANK_ENABLED=true
QUESTION_BANK_BASE_URL=http://127.0.0.1:8002
QUESTION_BANK_TIMEOUT=300
```

The Laravel backend communicates with the QB service through endpoints such as:

```text
/api/question-bank/generate
/api/question-bank/generate-stream
/api/question-bank/allocate-marks
```

---

## Initialize the Database

For a fresh local development database:

```bash
php artisan migrate:fresh --seed
php artisan storage:link
```

Warning:

```text
php artisan migrate:fresh --seed
```

deletes existing database tables before recreating them.

Do not run it against a database containing data you need to preserve.

Start Laravel:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Laravel API:

```text
http://127.0.0.1:8000
```

---

# Step 3: React Frontend Setup

Navigate to the frontend:

```bash
cd mastery-front-end
```

Install dependencies:

```bash
npm install
```

## Create the environment file

### Windows PowerShell

```powershell
Copy-Item .env.example .env
```

### macOS / Linux

```bash
cp .env.example .env
```

Start the development server:

```bash
npm run dev
```

Frontend:

```text
http://localhost:3000
```

---

# Step 4: AI ChatBot Setup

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

Create the local environment file:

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

ChatBot API docs:

```text
http://127.0.0.1:8001/docs
```

---

## macOS / Linux

Navigate to the service:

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

Create the local environment file:

```bash
cp .env.example .env
```

Configure `.env`.

Run the ChatBot:

```bash
./.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
```

Alternatively, from the repository root:

```bash
bash ./start-chatbot.sh
```

If the script has execute permission:

```bash
./start-chatbot.sh
```

ChatBot API docs:

```text
http://127.0.0.1:8001/docs
```

---

# Step 5: AI Question Bank Setup

The Question Bank service is located at:

```text
AI/QB/
```

The FastAPI application entry point is:

```text
app.main:app
```

The service runs on:

```text
http://127.0.0.1:8002
```

---

## Windows

Navigate to the QB service:

```powershell
cd AI\QB
```

Create the virtual environment:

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

Configure the generated `.env`.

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

Navigate to the QB service:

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

Create the local environment file:

```bash
cp .env.example .env
```

Configure PostgreSQL and Groq settings.

Run the service:

```bash
./.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
```

Alternatively, from the repository root:

```bash
bash ./start-qb.sh
```

If the script has execute permission:

```bash
./start-qb.sh
```

QB API docs:

```text
http://127.0.0.1:8002/docs
```

---

# Running All Services

After completing the one-time setup for all applications, the project can be started using the root startup scripts.

Development ports:

| Service | Port |
|---|---:|
| React Frontend | 3000 |
| Laravel Backend | 8000 |
| AI ChatBot | 8001 |
| AI Question Bank | 8002 |

---

## Windows

From the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-all.ps1
```

The launcher starts:

```text
Frontend         -> Port 3000
Laravel API      -> Port 8000
AI ChatBot       -> Port 8001
AI Question Bank -> Port 8002
```

Individual AI services:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-chatbot.ps1
```

```powershell
powershell -ExecutionPolicy Bypass -File .\start-qb.ps1
```

---

## macOS / Linux

Give the shell scripts execute permission once:

```bash
chmod +x start-all.sh start-chatbot.sh start-qb.sh
```

Run all services:

```bash
./start-all.sh
```

Run individual AI services:

```bash
./start-chatbot.sh
```

```bash
./start-qb.sh
```

---

# Updating an Existing Clone

## Important AI Folder Change

The ChatBot source directory is now:

```text
AI/ChatBot
```

The Question Bank service is:

```text
AI/QB
```

Git will update tracked source files when you pull the branch.

However, Git does not move ignored local files automatically.

Examples:

```text
.env
.venv/
```

If you already had an older ChatBot setup, recreate or move your local environment configuration to:

```text
AI/ChatBot/.env
```

Recreate the virtual environment if necessary.

---

## Recreate ChatBot Environment on Windows

```powershell
cd AI\ChatBot

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

---

## Recreate ChatBot Environment on macOS / Linux

```bash
cd AI/ChatBot

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

---

# Set Up QB After Pulling

The QB service uses its own independent local environment:

```text
AI/QB/.env
AI/QB/.venv/
```

These local files are intentionally not committed.

## Windows

```powershell
cd AI\QB

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

## macOS / Linux

```bash
cd AI/QB

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

---

# Default Seeded Accounts

Default password:

```text
12345678
```

| Role | Email | Password |
|---|---|---|
| System Administrator | system.admin@amit.learning | 12345678 |
| Academic Administrator | academic.admin@amit.learning | 12345678 |
| Content Reviewer | reviewer@amit.learning | 12345678 |
| Instructor | instructor@amit.learning | 12345678 |
| Student | student@amit.learning | 12345678 |

---

# Development URLs

| Service | URL |
|---|---|
| Frontend | http://localhost:3000 |
| Laravel API | http://127.0.0.1:8000 |
| AI ChatBot | http://127.0.0.1:8001 |
| ChatBot API Docs | http://127.0.0.1:8001/docs |
| AI Question Bank | http://127.0.0.1:8002 |
| Question Bank API Docs | http://127.0.0.1:8002/docs |

---

# Tests

## Backend Tests

```bash
cd Mastery-Back-end
php artisan test
```

The test environment should use the dedicated testing database configuration rather than the normal development database.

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

# Environment and Security

Never commit:

```text
.env
.venv/
API keys
database passwords
local credentials
```

Each developer should create local `.env` files from the committed `.env.example` templates.

---

# Local Development Summary

After setup:

```text
Frontend:
http://localhost:3000

Laravel:
http://127.0.0.1:8000

ChatBot:
http://127.0.0.1:8001

Question Bank:
http://127.0.0.1:8002
```

The frontend communicates with Laravel.

Laravel communicates with the AI services:

```text
ChatBot -> Port 8001
QB      -> Port 8002
```

This keeps AI service communication behind the Laravel backend instead of calling AI services directly from the React frontend.