# 🎓 AMIT LMS Mastery — Full-Stack Educational Platform & AI Assistant

A state-of-the-art Learning Management System (LMS) integrated with an intelligent, dynamic AI Educational Assistant. The platform features automated course folder ingestion, pgvector search, dynamic student scope verification, multi-turn conversation memory, and rich interactive learning tools.

---

## 🏗️ System Architecture

The repository consists of three core applications:

```
AMIT-LMS-Mastery/
├── Mastery-Back-end/      # Laravel 11 REST API & Business Logic (Port 8000)
├── mastery-front-end/     # React 19 + Vite + Tailwind CSS SPA Portal (Port 3000)
└── AI/                    # Python FastAPI + LangGraph AI Assistant Service (Port 8001)
    └── AMIT-LMS-Mastery-mohamed-reedy-mastery-chat-bot 2/
```

1. **Laravel Backend API (`Mastery-Back-end/`)**:
   - **Framework**: Laravel 11 REST API
   - **Database**: PostgreSQL with `pgvector`
   - **Authentication**: Laravel Sanctum SPA cookie authentication
   - **Role Scoping**: System Administrator, Academic Administrator, Instructor, Content Reviewer, Student

2. **React Frontend Portal (`mastery-front-end/`)**:
   - **Framework**: React 19 + Vite + Tailwind CSS
   - **Port**: `http://localhost:3000` (or `http://127.0.0.1:3000`)
   - **Features**: Real-time Question Bank, Exam & Practice Player, Mastery Progress Map, and AI Chatbot UI

3. **AI Educational Assistant (`AI/...`)**:
   - **Framework**: Python 3.10+ FastAPI + LangGraph + LangChain Engine
   - **LLM Provider**: Groq API
   - **Embeddings**: Multilingual E5 (`intfloat/multilingual-e5-large`) & PostgreSQL `pgvector`
   - **Port**: `http://127.0.0.1:8001`

---

## ⚡ Prerequisites

Before installing, ensure your development environment has:

- **PHP**: `^8.2` (with `pdo_pgsql`, `pgsql`, `fileinfo`, `gd`, `openssl` extensions enabled)
- **Composer**: `^2.5`
- **Node.js**: `^18.0` or `^20.0` & **npm**
- **Python**: `^3.10`
- **PostgreSQL**: `^14.0` with `pgvector` extension enabled (`CREATE EXTENSION IF NOT EXISTS vector;`)
- **Groq API Key** (`GROQ_API_KEY`) for AI service

---

## 🚀 Quick Start (Windows PowerShell)

Once dependencies and `.env` files are configured, you can launch all 3 services at once:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-all.ps1
```

Then open your browser at: **`http://localhost:3000`**

---

## 🛠️ Step-by-Step Manual Installation

### Step 1: Clone the Repository
```bash
git clone https://github.com/EngAhmedMohamedA/testtt.git AMIT-LMS-Mastery
cd AMIT-LMS-Mastery
```

---

### Step 2: Set Up Laravel Backend (`Mastery-Back-end`)

1. Navigate to the backend directory:
   ```bash
   cd Mastery-Back-end
   ```

2. Install PHP dependencies:
   ```bash
   composer install
   ```

3. Configure Environment file:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. Configure your PostgreSQL database in `.env`:
   ```env
   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=mastery
   DB_USERNAME=postgres
   DB_PASSWORD=[REDACTED]

   # SPA Cookie Auth (supports both localhost and 127.0.0.1)
   SANCTUM_STATEFUL_DOMAINS=localhost:3000,127.0.0.1:3000,localhost,127.0.0.1

   # AI Assistant Service
   CHATBOT_ENABLED=true
   CHATBOT_BASE_URL=http://127.0.0.1:8001
   ```

5. Run Database Migrations & Seeders:
   ```bash
   php artisan migrate:fresh --seed
   php artisan storage:link
   ```

6. Start Laravel Server:
   ```bash
   php artisan serve --port=8000
   ```

---

### Step 3: Set Up React Frontend (`mastery-front-end`)

1. Open a new terminal and navigate to the frontend directory:
   ```bash
   cd mastery-front-end
   ```

2. Install Node dependencies:
   ```bash
   npm install
   ```

3. Configure Environment file:
   ```bash
   cp .env.example .env
   ```

4. Start Vite Dev Server:
   ```bash
   npm run dev
   ```
   The portal is available at **`http://localhost:3000`** or **`http://127.0.0.1:3000`**.

---

### Step 4: Set Up AI Chatbot Service (`AI/...`)

1. Open a new terminal and navigate to the AI service directory:
   ```bash
   cd "AI/AMIT-LMS-Mastery-mohamed-reedy-mastery-chat-bot 2"
   ```

2. Create and activate a Python virtual environment:
   ```bash
   python -m venv venv
   # On Windows:
   venv\Scripts\activate
   # On Linux/macOS:
   source venv/bin/activate
   ```

3. Install required Python packages:
   ```bash
   pip install -r requirements.txt
   ```

4. Configure Environment file:
   ```bash
   cp .env.example .env
   ```
   Set your `GROQ_API_KEY` and PostgreSQL connection string:
   ```env
   GROQ_API_KEY=gsk_your_groq_key_here
   DATABASE_URL=postgresql://postgres:your_password@127.0.0.1:5432/mastery
   ```

5. Start the FastAPI Service:
   - On Windows (recommended to avoid event loop issues):
     ```bash
     python run_win.py
     ```
   - On Linux / macOS:
     ```bash
     uvicorn app.main:app --host 0.0.0.0 --port 8001 --reload
     ```

---

## 🔑 Default Seeded Accounts

All accounts share the default password: **`12345678`**

| Role | Email | Password |
|------|-------|----------|
| **System Administrator** | `system.admin@amit.learning` | `12345678` |
| **Academic Administrator** | `academic.admin@amit.learning` | `12345678` |
| **Content Reviewer** | `reviewer@amit.learning` | `12345678` |
| **Instructor** | `instructor@amit.learning` | `12345678` |
| **Student** | `student@amit.learning` | `12345678` |

---

## 🌐 Accessing the Portal

Open **[http://localhost:3000](http://localhost:3000)** (or **[http://127.0.0.1:3000](http://127.0.0.1:3000)**) in your browser. Both origins are fully supported without session expiration issues.
