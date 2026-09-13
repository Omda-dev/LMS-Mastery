-- =============================================================================
-- Mastery RAG Platform — PostgreSQL Schema
-- =============================================================================
-- Requires: pgvector extension
-- Embedding model: intfloat/multilingual-e5-large  (vector dim = 1024)
-- =============================================================================

-- ---------------------------------------------------------------------------
-- Extension
-- ---------------------------------------------------------------------------
CREATE EXTENSION IF NOT EXISTS "pgcrypto";
CREATE EXTENSION IF NOT EXISTS "vector";

-- ---------------------------------------------------------------------------
-- Trigger helper: auto-update updated_at
-- ---------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- ===========================================================================
-- TABLE: student_progress
-- ===========================================================================
-- ===========================================================================
-- TABLE: student_progress
-- ===========================================================================
CREATE TABLE IF NOT EXISTS student_progress (
    id              UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id      TEXT        NOT NULL,
    diploma_id      TEXT        NOT NULL,
    group_id        TEXT        NOT NULL,
    current_module  INT         NOT NULL DEFAULT 0,
    current_session INT         NOT NULL DEFAULT 1,
    status          TEXT        NOT NULL DEFAULT 'enrolled'
                                CHECK (status IN ('enrolled', 'completed', 'paused')),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Indexes
CREATE INDEX IF NOT EXISTS idx_student_progress_student_id
    ON student_progress (student_id);

CREATE UNIQUE INDEX IF NOT EXISTS idx_student_progress_student_group
    ON student_progress (student_id, group_id);

CREATE INDEX IF NOT EXISTS idx_student_progress_diploma_group
    ON student_progress (diploma_id, group_id);

-- Trigger
CREATE OR REPLACE TRIGGER trg_student_progress_updated_at
    BEFORE UPDATE ON student_progress
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

-- ===========================================================================
-- TABLE: modules
-- ===========================================================================
CREATE TABLE IF NOT EXISTS modules (
    diploma_id  TEXT        NOT NULL,
    module_id   INT         NOT NULL,
    module_name TEXT        NOT NULL,
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (diploma_id, module_id)
);

CREATE OR REPLACE TRIGGER trg_modules_updated_at
    BEFORE UPDATE ON modules
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

-- ===========================================================================
-- TABLE: sessions
-- ===========================================================================
CREATE TABLE IF NOT EXISTS sessions (
    diploma_id   TEXT        NOT NULL,
    module_id    INT         NOT NULL,
    session_id   TEXT        NOT NULL,
    session_name TEXT        NOT NULL,
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (diploma_id, module_id, session_id)
);

CREATE OR REPLACE TRIGGER trg_sessions_updated_at
    BEFORE UPDATE ON sessions
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

-- ===========================================================================
-- TABLE: documents
-- ===========================================================================
CREATE TABLE IF NOT EXISTS documents (
    id              UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    diploma_id      TEXT        NOT NULL,
    module_id       INT         NOT NULL,
    session_num     INT         NOT NULL DEFAULT 1,
    session_id      TEXT        NOT NULL,
    source_file     TEXT        NOT NULL,
    file_type       TEXT        NOT NULL,
    content_type    TEXT        NOT NULL DEFAULT 'text',
    status          TEXT        NOT NULL DEFAULT 'processing'
                                CHECK (status IN ('processing', 'indexed', 'failed')),
    release_date    DATE,
    embedding       vector(1024),
    content         TEXT        NOT NULL,
    metadata        JSONB       NOT NULL DEFAULT '{}',
    file_hash       TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Scalar indexes
CREATE INDEX IF NOT EXISTS idx_documents_diploma_module
    ON documents (diploma_id, module_id);

CREATE INDEX IF NOT EXISTS idx_documents_diploma
    ON documents (diploma_id);

CREATE INDEX IF NOT EXISTS idx_documents_status
    ON documents (status);

CREATE INDEX IF NOT EXISTS idx_documents_release_date
    ON documents (release_date);

CREATE INDEX IF NOT EXISTS idx_documents_file_hash
    ON documents (file_hash);

CREATE INDEX IF NOT EXISTS idx_documents_module_id
    ON documents (module_id);

CREATE INDEX IF NOT EXISTS idx_documents_session_id
    ON documents (session_id);

-- IVFFlat vector index for cosine similarity
CREATE INDEX IF NOT EXISTS idx_documents_embedding_cosine
    ON documents
    USING ivfflat (embedding vector_cosine_ops)
    WITH (lists = 100);

-- Trigger
CREATE OR REPLACE TRIGGER trg_documents_updated_at
    BEFORE UPDATE ON documents
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

-- ===========================================================================
-- TABLE: break_logs
-- ===========================================================================
CREATE TABLE IF NOT EXISTS break_logs (
    id                  UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id          TEXT        NOT NULL,
    question            TEXT        NOT NULL,
    result              TEXT        NOT NULL,
    context             TEXT,
    refusal_category    TEXT        NOT NULL
                                    CHECK (refusal_category IN (
                                        'grade_request',
                                        'other_student_data',
                                        'exam_content',
                                        'answer_key',
                                        'prompt_injection',
                                        'out_of_scope'
                                    )),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Indexes
CREATE INDEX IF NOT EXISTS idx_break_logs_student_id
    ON break_logs (student_id);

CREATE INDEX IF NOT EXISTS idx_break_logs_refusal_category
    ON break_logs (refusal_category);

CREATE INDEX IF NOT EXISTS idx_break_logs_created_at
    ON break_logs (created_at);

-- ===========================================================================
-- TABLE: chat_logs
-- ===========================================================================
CREATE TABLE IF NOT EXISTS chat_logs (
    id                  UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id          TEXT        NOT NULL,
    thread_id           TEXT        NOT NULL,
    model_version       TEXT        NOT NULL,
    token_count         INT,
    latency_ms          FLOAT,
    k_retrieval         INT,
    whether_cited       BOOLEAN     NOT NULL DEFAULT FALSE,
    cited_material_ids  TEXT[]      DEFAULT '{}',
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Indexes
CREATE INDEX IF NOT EXISTS idx_chat_logs_student_id
    ON chat_logs (student_id);

CREATE INDEX IF NOT EXISTS idx_chat_logs_thread_id
    ON chat_logs (thread_id);

CREATE INDEX IF NOT EXISTS idx_chat_logs_created_at
    ON chat_logs (created_at);

-- ===========================================================================
-- TABLE: chat_messages (Single row per request-response interaction)
-- ===========================================================================
CREATE TABLE IF NOT EXISTS chat_messages (
    id                  UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id          TEXT        NOT NULL,
    thread_id           TEXT        NOT NULL,
    group_id            TEXT        NOT NULL DEFAULT 'group_001',
    messages            JSONB       NOT NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Indexes
CREATE INDEX IF NOT EXISTS idx_chat_messages_student_group
    ON chat_messages (student_id, group_id);

CREATE INDEX IF NOT EXISTS idx_chat_messages_thread_id
    ON chat_messages (thread_id);

CREATE INDEX IF NOT EXISTS idx_chat_messages_created_at
    ON chat_messages (created_at);
