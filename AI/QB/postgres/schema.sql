-- ============================================================================
-- POSTGRESQL + PGVECTOR SCHEMA (CORE QUESTION BANK, EMBEDDINGS & AUDIT)
-- Native PostgreSQL schema for Question Storage, Vector Search & Audit Logging
-- ============================================================================

-- 0. Required Extensions
CREATE EXTENSION IF NOT EXISTS "pgcrypto";
CREATE EXTENSION IF NOT EXISTS "vector";

-- ============================================================================
-- 1. QUESTION BANK (Central Question Repository)
-- ============================================================================
CREATE TABLE IF NOT EXISTS public.question_bank (
    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
    parent_question_id TEXT REFERENCES public.question_bank(id) ON DELETE SET NULL,
    question_text TEXT NOT NULL,
    answer TEXT NOT NULL,
    difficulty TEXT NOT NULL CHECK (difficulty IN ('easy', 'normal', 'hard')),
    type TEXT NOT NULL CHECK (type IN ('mcq', 'true_false', 'essay', 'coding')),
    subtype TEXT,                  -- 'single_choice', 'multiple_response', 'short_answer', 'open_response', 'numeric', 'code'
    mark INT NOT NULL DEFAULT 1 CHECK (mark >= 1),
    module_id TEXT,
    session_id TEXT,
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'approved', 'rejected', 'archived')),
    options JSONB,                 -- Choices for MCQ items e.g. ["A", "B", "C", "D"]
    explanation TEXT,              -- Detailed pedagogical explanation / solution
    rubric JSONB,                  -- Scoring rubric criteria for Essay / Coding evaluation
    coding_config JSONB,           -- Starter code, language, reference solution, test cases
    source_references JSONB,       -- RAG grounding slide/chunk IDs and source citations
    embedding vector(1024),        -- 1024-dim Question embedding for similarity & duplicate detection
    created_by TEXT,
    approved_by TEXT,
    approved_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT NOW(),
    updated_at TIMESTAMPTZ DEFAULT NOW()
);

-- ============================================================================
-- 2. QUESTION BANK EMBEDDINGS (Dedicated Vector Storage)
-- ============================================================================
CREATE TABLE IF NOT EXISTS public.question_bank_embeddings (
    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
    question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
    embedding vector(1024) NOT NULL,
    created_at TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (question_id)
);

-- ============================================================================
-- 3. QUESTION AUDITS (Audit Trail & Action History)
-- ============================================================================
CREATE TABLE IF NOT EXISTS public.question_audits (
    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
    question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
    action TEXT NOT NULL,                                  -- 'generated', 'regenerated', 'edited', 'approved', 'rejected'
    llm_model TEXT DEFAULT 'openai/gpt-oss-120b (Groq)',   -- Model used during generation/review
    prompt_context TEXT,                                   -- Relevant prompt / reasoning context
    source_document_ids JSONB DEFAULT '[]'::jsonb,         -- Document chunks referenced
    performed_by TEXT,                                     -- User or instructor who triggered action
    timestamp TIMESTAMPTZ DEFAULT NOW()
);

-- ============================================================================
-- 4. PERFORMANCE & VECTOR SEARCH INDEXES
-- ============================================================================

-- Fast lookup index for question filtering
CREATE INDEX IF NOT EXISTS idx_question_bank_lookup 
ON public.question_bank(module_id, session_id, status, difficulty, type);

-- Fast lookup index for audit history by question
CREATE INDEX IF NOT EXISTS idx_question_audits_qid 
ON public.question_audits(question_id);

-- HNSW Vector Cosine Index on dedicated embeddings table (1024-dim)
CREATE INDEX IF NOT EXISTS idx_qb_embeddings_hnsw 
ON public.question_bank_embeddings USING hnsw (embedding vector_cosine_ops)
WITH (m = 16, ef_construction = 64);

-- HNSW Vector Cosine Index directly on question_bank table (1024-dim)
CREATE INDEX IF NOT EXISTS idx_question_bank_embedding_hnsw 
ON public.question_bank USING hnsw (embedding vector_cosine_ops)
WITH (m = 16, ef_construction = 64);


