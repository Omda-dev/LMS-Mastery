# AMIT LMS Mastery
### AI-Powered Learning Management System & Educational Platform

AMIT LMS Mastery is a full-stack Learning Management System designed to deliver an integrated digital learning experience through academic management, intelligent assessment tools, AI-powered educational services, and student performance tracking.

The platform combines a centralized academic management system with independent AI services to support the complete educational lifecycle — from question creation and assessment design to student examinations, practice, grading, and mastery tracking.

## Project Overview

AMIT LMS Mastery is built around four integrated applications:

- **Laravel Backend:** Handles authentication, authorization, academic workflows, assessments, grading, notifications, and communication with AI services.
- **React Frontend:** Provides dedicated interfaces for administrators, instructors, reviewers, and students.
- **AI Educational ChatBot:** Delivers an AI-powered educational assistant using conversational AI and Retrieval-Augmented Generation (RAG).
- **AI Question Bank:** Provides intelligent question generation, regeneration, retrieval, and assessment-related question processing.

The architecture separates the main application from AI services, allowing each component to operate independently while communicating through well-defined APIs.

## Project Demonstration

Explore the project presentation, including a video demonstration and explanation of its capabilities:

[**Watch AMIT LMS Mastery – Project Presentation on LinkedIn**](https://www.linkedin.com/feed/update/urn:li:ugcPost:7509569402346860544/)

---

## Screenshots

### Login Interface
![Login Interface](./Assets/login.jpeg)

### Student Dashboard
![Student Dashboard](./Assets/StudentHome.jpeg)

### Assessment Builder
![Assessment Builder](./Assets/assessmentBuilder.jpeg)

### AI Question Bank
![Question Bank](./Assets/QB.jpeg)

### AI Educational ChatBot
![AI Educational ChatBot](./Assets/ChatBot.jpeg)---

## Core Features

### 1. Academic Management

- Centralized academic structure management.
- Role-based access control.
- Academic administration workflows.
- Student and instructor management.
- Assessment and examination management.
- Notifications and academic workflows.

### 2. AI-Powered Question Bank

- AI-generated educational questions.
- Streaming question generation.
- Question regeneration.
- Canonical question type support.
- Retrieval-Augmented Generation (RAG).
- Embedding-based similarity search.
- PostgreSQL-backed question retrieval.
- Assessment-specific mark allocation.
- Question Bank API integration.

### 3. Assessment Management

- Assessment Builder.
- Form Assembly.
- Question selection and organization.
- Assessment-specific mark allocation.
- Question review workflows.
- Integration with the AI Question Bank.

### 4. Student Learning & Assessment

- Student Exam Player.
- Practice Player.
- Exam attempt lifecycle management.
- Grading workflows.
- Learning Profile.
- Mastery Progress tracking.

### 5. AI Educational ChatBot

- Conversational educational assistance.
- AI-powered question answering.
- Retrieval-Augmented Generation (RAG).
- PostgreSQL and pgvector integration.
- Context-aware retrieval.
- LangGraph-based conversational workflows.

---

## User Roles

The platform supports five main roles, each with dedicated permissions and workflows:

| Role | Description |
|---|---|
| System Administrator | Full system administration and access management. |
| Academic Administrator | Academic structure and administrative workflows. |
| Instructor | Assessment creation and educational activities. |
| Content Reviewer | Question review and content validation workflows. |
| Student | Exams, practice, learning profiles, and mastery tracking. |

---

# System Architecture

The repository contains four main applications and services:

```text
AMIT-LMS-Mastery/
│
├── Mastery-Back-end/       # Laravel REST API
│
├── mastery-front-end/      # React + Vite Portal
│
└── AI/
    │
    ├── ChatBot/            # AI Educational Assistant
    │
    └── QB/                 # AI Question Bank Service
```

### Application Communication

The React frontend communicates with the Laravel backend.

The Laravel backend acts as the central integration layer and communicates with the independent AI services.

```text
                React Frontend
                 Port 3000
                     |
                     v
              Laravel REST API
                 Port 8000
                     |
             +-------+-------+
             |               |
             v               v
        AI ChatBot       AI Question Bank
         Port 8001          Port 8002
             |               |
             +-------+-------+
                     |
                     v
              PostgreSQL
                pgvector
```

This architecture keeps AI service communication behind the Laravel backend instead of calling AI services directly from the React frontend.

---

# Technology Stack

## 1. Backend – Laravel API

**Directory:** `Mastery-Back-end/`

- Laravel 11
- PHP 8.2+
- PostgreSQL
- pgvector
- Laravel Sanctum
- Role-Based Access Control (RBAC)

**Default URL:** `http://127.0.0.1:8000`

## 2. Frontend – React Portal

**Directory:** `mastery-front-end/`

- React 19
- Vite
- Tailwind CSS
- TypeScript

**Default URL:** `http://localhost:3000`

## 3. AI Educational ChatBot

**Directory:** `AI/ChatBot/`

- Python 3.10+
- FastAPI
- LangGraph
- LangChain
- Groq
- HuggingFace Embeddings
- PostgreSQL
- pgvector

**Default URL:** `http://127.0.0.1:8001`

**API Documentation:** `http://127.0.0.1:8001/docs`

## 4. AI Question Bank

**Directory:** `AI/QB/`

- Python 3.10+
- FastAPI
- Groq
- LangChain
- HuggingFace Embeddings
- Sentence Transformers
- SQLAlchemy
- PostgreSQL
- psycopg

**Default URL:** `http://127.0.0.1:8002`

**API Documentation:** `http://127.0.0.1:8002/docs`

---

# Installation & Setup

Follow these steps to configure and run the project locally.

## Prerequisites

Install the following tools before starting:

- Git
- PHP 8.2+
- Composer 2.5+
- Node.js 18+ or 20+
- npm
- Python 3.10+
- PostgreSQL 14+
- pgvector PostgreSQL extension

Enable pgvector in your PostgreSQL database when required:

```sql
CREATE EXTENSION IF NOT EXISTS vector;
```

### Required Environment Variables

Depending on the enabled services, you may need:

- Groq API Key
- HuggingFace API Key
- PostgreSQL database credentials
- Application-specific environment settings

---

## Step 1: Clone the Repository

```bash
git clone https://github.com/AMIT-Gen-Camp-2026/AMIT-LMS-Mastery.git

cd AMIT-LMS-Mastery
```

Switch to the team branch when required:

```bash
git checkout Ahmed-FullStack
```

To retrieve the latest changes:

```bash
git pull origin Ahmed-FullStack
```

---

## Step 2: Laravel Backend Setup

Navigate to the backend directory:

```bash
cd Mastery-Back-end
```

Install dependencies:

```bash
composer install
```

### Configure Environment

**Windows PowerShell:**

```powershell
Copy-Item .env.example .env
```

**macOS / Linux:**

```bash
cp .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

### Configure PostgreSQL

Update the database settings in the backend `.env` file:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=mastery
DB_USERNAME=postgres
DB_PASSWORD=YOUR_DATABASE_PASSWORD
```

Configure Sanctum SPA authentication:

```env
SANCTUM_STATEFUL_DOMAINS=localhost:3000,127.0.0.1:3000,localhost,127.0.0.1
```

### Configure ChatBot Integration

```env
CHATBOT_ENABLED=true
CHATBOT_BASE_URL=http://127.0.0.1:8001
```

### Configure Question Bank Integration

```env
QUESTION_BANK_ENABLED=true
QUESTION_BANK_BASE_URL=http://127.0.0.1:8002
QUESTION_BANK_TIMEOUT=300
```

The Laravel backend communicates with the Question Bank through endpoints such as:

```text
/api/question-bank/generate
/api/question-bank/generate-stream
/api/question-bank/allocate-marks
```

### Initialize the Database

For a fresh local development database:

```bash
php artisan migrate:fresh --seed
php artisan storage:link
```

**Important:** `migrate:fresh --seed` deletes all existing database tables before recreating them. Never execute this command against a database containing data you need to preserve.

### Start Laravel

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

---

## Step 3: React Frontend Setup

Open another terminal and navigate to the frontend:

```bash
cd mastery-front-end
```

Install dependencies:

```bash
npm install
```

Create the environment file.

**Windows PowerShell:**

```powershell
Copy-Item .env.example .env
```

**macOS / Linux:**

```bash
cp .env.example .env
```

Start the frontend:

```bash
npm run dev
```

Frontend URL:

```text
http://localhost:3000
```

---

## Step 4: AI ChatBot Setup

Navigate to:

```text
AI/ChatBot/
```

### Windows

```powershell
cd AI\ChatBot

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

Configure the `.env` file with the required Groq and PostgreSQL settings.

Start the service:

```powershell
.\.venv\Scripts\python.exe run_win.py
```

Alternatively, from the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-chatbot.ps1
```

### macOS / Linux

```bash
cd AI/ChatBot

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

Configure the `.env` file.

Start the service:

```bash
./.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
```

Alternatively, from the repository root:

```bash
bash ./start-chatbot.sh
```

ChatBot API documentation:

`http://127.0.0.1:8001/docs`

---

## Step 5: AI Question Bank Setup

Navigate to:

```text
AI/QB/
```

### Windows

```powershell
cd AI\QB

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

Configure the generated `.env` file.

Example configuration:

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
DB_PASSWORD=YOUR_DATABASE_PASSWORD

USE_LOCAL_DB=true

MAX_RETRIEVAL_K=15
CHUNK_SIZE=1000
CHUNK_OVERLAP=150
```

Start the service:

```powershell
.\.venv\Scripts\python.exe -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
```

Alternatively, from the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-qb.ps1
```

### macOS / Linux

```bash
cd AI/QB

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

Configure PostgreSQL and Groq settings.

Start the service:

```bash
./.venv/bin/python -m uvicorn app.main:app --host 127.0.0.1 --port 8002 --reload
```

Alternatively, from the repository root:

```bash
bash ./start-qb.sh
```

Question Bank API documentation:

`http://127.0.0.1:8002/docs`

---

# Running All Services

After completing the initial setup and configuring all environment files, the project can be launched using the root startup scripts.

## Development Ports

| Service | Port |
|---|---:|
| React Frontend | 3000 |
| Laravel Backend | 8000 |
| AI ChatBot | 8001 |
| AI Question Bank | 8002 |

### Windows

From the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-all.ps1
```

This starts:

- React Frontend – Port 3000
- Laravel API – Port 8000
- AI ChatBot – Port 8001
- AI Question Bank – Port 8002

To start individual AI services:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-chatbot.ps1
```

```powershell
powershell -ExecutionPolicy Bypass -File .\start-qb.ps1
```

### macOS / Linux

Give the scripts execution permissions:

```bash
chmod +x start-all.sh start-chatbot.sh start-qb.sh
```

Start all services:

```bash
./start-all.sh
```

Start individual services:

```bash
./start-chatbot.sh
```

```bash
./start-qb.sh
```

---

# Default Seeded Accounts

The following accounts are created by the development seeders.

**Default password:** `12345678`

| Role | Email |
|---|---|
| System Administrator | system.admin@amit.learning |
| Academic Administrator | academic.admin@amit.learning |
| Content Reviewer | reviewer@amit.learning |
| Instructor | instructor@amit.learning |
| Student | student@amit.learning |

These are development-only demo credentials. Change or remove default credentials before deploying the application to a production environment.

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

# Testing

## Backend Tests

Navigate to the backend:

```bash
cd Mastery-Back-end
```

Run:

```bash
php artisan test
```

The test environment should use a dedicated testing database rather than the normal development database.

## Frontend Tests

Navigate to the frontend:

```bash
cd mastery-front-end
```

Run:

```bash
npm run test
```

### Production Build Verification

```bash
npm run build
```

---

# Updating an Existing Clone

## Important AI Folder Changes

The AI services are organized under:

```text
AI/
├── ChatBot/
└── QB/
```

The ChatBot local environment:

```text
AI/ChatBot/.env
AI/ChatBot/.venv/
```

The Question Bank local environment:

```text
AI/QB/.env
AI/QB/.venv/
```

Git does not automatically move ignored local environment files when tracked source directories change.

After pulling updates, verify that each AI service has its own environment configuration and virtual environment.

### Recreate ChatBot Environment on Windows

```powershell
cd AI\ChatBot

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

### Recreate ChatBot Environment on macOS / Linux

```bash
cd AI/ChatBot

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

### Recreate Question Bank Environment on Windows

```powershell
cd AI\QB

python -m venv .venv

.\.venv\Scripts\python.exe -m pip install -r requirements.txt

Copy-Item .env.example .env
```

### Recreate Question Bank Environment on macOS / Linux

```bash
cd AI/QB

python3 -m venv .venv

./.venv/bin/python -m pip install -r requirements.txt

cp .env.example .env
```

After recreating the environments, configure the required API keys and database credentials.

---

# Environment & Security

Never commit sensitive or machine-specific files to the repository.

Examples include:

```text
.env
.venv/
API keys
Database passwords
Local credentials
```

Each developer should create their local environment files using the committed `.env.example` templates.

Never use development credentials or default demo passwords in production deployments.

---

# Local Development Summary

After completing the setup, the application services are available at:

| Component | Address |
|---|---|
| Frontend | http://localhost:3000 |
| Laravel Backend | http://127.0.0.1:8000 |
| AI ChatBot | http://127.0.0.1:8001 |
| AI Question Bank | http://127.0.0.1:8002 |

The frontend communicates with Laravel, while Laravel coordinates the AI services.

This architecture provides a modular foundation for an integrated AI-powered educational platform.

---

## License

Please refer to the repository's license information for applicable usage and distribution terms.
