# 🎓 AMIT LMS Mastery — Full-Stack Educational Platform & AI Assistant

A state-of-the-art Learning Management System (LMS) integrated with an intelligent, dynamic AI Educational Assistant. The platform features automated course folder ingestion, pgvector search, dynamic student scope verification, multi-turn conversation memory, and rich HTML response rendering.

---

## 🏗️ System Architecture

The repository consists of two core services:

```
AMIT-LMS-Mastery/
├── Mastery-Back-end/      # Laravel 11 + Inertia.js (React) + Tailwind CSS Fullstack App
└── AI/                    # Python FastAPI + LangGraph + LangChain AI Assistant Service
    └── AMIT-LMS-Mastery-mohamed-reedy-mastery-chat-bot 2/
```

1. **Laravel Fullstack Application (`Mastery-Back-end/`)**:
   - **Framework**: Laravel 11 + Inertia.js (React)
   - **Database**: PostgreSQL (7-table schema: `users`, `students`, `enrollments`, `student_progress`, `modules`, `sessions_chatbot`, `documents`, `chat_history`)
   - **Role Scoping**: Admins, Instructors, Students
2. **AI Educational Assistant (`AI/AMIT-LMS-Mastery-.../`)**:
   - **Framework**: Python 3.10+ FastAPI + LangGraph Engine
   - **LLM Provider**: Google Gemini API (`gemini-2.5-flash`)
   - **Embeddings & Reranker**: BGE-Reranker + PostgreSQL `pgvector`
   - **Ingestion Pipeline**: Automated PDF/DOCX page chunking, differential hashing, and session node mapping

---

## ⚡ Prerequisites

Before installing, ensure your development environment has:

- **PHP**: `^8.2` (with `pdo_pgsql`, `pgsql`, `fileinfo`, `gd` extensions enabled)
- **Composer**: `^2.5`
- **Node.js**: `^18.0` or `^20.0` & **npm**
- **Python**: `^3.10`
- **PostgreSQL**: `^14.0` with `vector` extension (`pgvector` enabled)
- **Google Gemini API Key** (`GEMINI_API_KEY`)

---

## 🚀 Installation & Operating Guide

### Step 1: Clone the Repository
```bash
git clone https://github.com/AMIT-Gen-Camp-2026/AMIT-LMS-Mastery.git
cd AMIT-LMS-Mastery
```

---

### Step 2: Set Up Laravel Fullstack App (`Mastery-Back-end`)

1. Navigate to the backend directory:
   ```bash
   cd Mastery-Back-end
   ```

2. Install PHP and JavaScript dependencies:
   ```bash
   composer install
   npm install
   ```

3. Configure Environment file:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. Configure your PostgreSQL database & AI service URL in `.env`:
   ```env
   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=lms_mastery
   DB_USERNAME=postgres
   DB_PASSWORD=[REDACTED]

   # AI Assistant Microservice Endpoint
   AI_CHATBOT_URL=http://localhost:8001
   ```

5. Run Database Migrations & Seeders:
   ```bash
   php artisan migrate:fresh --seed
   ```
   *(This populates default admin accounts, sample diplomas, modules, sessions, and demo student users `std_001` through `std_005`).*

6. Start Laravel Server & Vite Frontend:
   ```bash
   # Terminal 1: Laravel Web Server
   php artisan serve --port=8000

   # Terminal 2: Vite React Hot Reload
   npm run dev
   ```

---

### Step 3: Set Up AI Chatbot Service (`AI/...`)

1. Open a new terminal and navigate to the AI service directory:
   ```bash
   cd "AI/AMIT-LMS-Mastery-mohamed-reedy-mastery-chat-bot 2"
   ```

2. Create and activate a Python virtual environment:
   ```bash
   python3 -m venv venv
   source venv/bin/activate  # On Windows: venv\Scripts\activate
   ```

3. Install required Python packages:
   ```bash
   pip install -r requirements.txt
   ```

4. Configure Environment file:
   ```bash
   cp .env.example .env
   ```
   Update `.env` with your Gemini API key and PostgreSQL credentials matching Laravel `.env`:
   ```env
   GEMINI_API_KEY=your_gemini_api_key_here

   # Database Settings (Must connect to the same PostgreSQL DB)
   PG_HOST=127.0.0.1
   PG_PORT=5432
   PG_DATABASE=lms_mastery
   PG_USER=postgres
   PG_PASSWORD=your_postgres_password
   ```

5. Start the FastAPI Service:
   ```bash
   python -m uvicorn app.main:app --host 0.0.0.0 --port 8001 --reload
   ```

---

## 🔑 Core Features & System Operations

### 📤 1. Course Folder Material Upload & Automated AI Ingestion
- Admins/Instructors upload structured course folders (e.g. `Session 1/HTML.pdf`, `Session 2/CSS.docx`).
- The system extracts subfolder names to auto-resolve `session_node_id`, creates module/session catalog records, hashes files to bypass duplicate vectorization, and indexes chunk embeddings into PostgreSQL `documents`.

### 🛡️ 2. Dynamic Student Scope Verification (Gatekeeper LLM 1)
- Evaluates student questions against their **unlocked syllabus progress** (`student_progress` + `enrollments`).
- If a question is outside their unlocked syllabus, the Gatekeeper returns a polite refusal with **0 sources**, skipping vector retrieval and LLM 2 to prevent hallucination.

### 🧠 3. Multi-Turn Conversation Memory
- Retains **4 turns / 8 messages** of thread history.
- Resolves pronouns (*"What was my first question?"*, *"Can you elaborate on that?"*) dynamically without hardcoded prompt biases.

### 📊 4. Rich HTML Chatbot Responses
- Formats responses into clean HTML with typography, lists, headers, code snippets, and structured comparative tables.
- Renders interactive source citation buttons linking directly to verified course materials.

---

## 🧪 Quick Test Credentials & Services

| Service / Interface | URL / Access Point | Notes |
| :--- | :--- | :--- |
| **Laravel Web App** | `http://localhost:8000` | Main User / Admin Portal |
| **FastAPI Swagger Docs** | `http://localhost:8001/docs` | API documentation & endpoints |
| **Demo Student Account** | Email: `student@amit.learning` | Password: `password` |
| **Demo Admin Account** | Email: `admin@amit.learning` | Password: `password` |

---

## 📄 License & Team
Developed for **AMIT LMS Mastery Project**.
