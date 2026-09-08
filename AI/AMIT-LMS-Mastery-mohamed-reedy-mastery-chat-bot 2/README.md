# Mastery Educational RAG Platform

Production-ready, hierarchical RAG platform for educational content, powered by FastAPI, LangGraph, Supabase pgvector, Groq, and HuggingFace.

## Features
- **Hierarchical Scoping**: Retrieval is bounded by the student's current progress in the course (`current_module`).
- **Safety Gatekeeper**: Multi-layered rules engine to prevent prompt injection and unauthorized requests.
- **Async & Concurrent**: Fully async PostgreSQL connection pool, async API, and async execution.
- **Robust Ingestion**: Smart parsing for PDFs, PPTXs, and IPYNBs with layout preservation.

## Setup

1. Install dependencies:
```bash
pip install -r requirements.txt
```

2. Run Database setup:
Run `sql/schema.sql` and `sql/functions.sql` in your Supabase SQL editor to create tables, indexes, and RPCs.

3. Environment Variables:
Copy `.env.example` to `.env` and fill in your keys.

## Running the Platform

**API Server**
```bash
uvicorn app.main:app --reload
```

**Ingestion Script**
```bash
python ingest.py --path ./data/course --diploma-id 1 --course-id 1
```
