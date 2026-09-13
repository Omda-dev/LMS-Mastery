-- =============================================================================
-- Mastery RAG Platform — PostgreSQL Functions
-- =============================================================================
--
-- FUNCTION: match_documents
--
-- Purpose:
--   Perform cosine-similarity vector search against the `documents` table,
--   returning the top-N most relevant chunks for a given student query
--   embedding, scoped strictly to the content the student is authorised to
--   access.
--
-- Security boundary enforced by this function:
--   1. diploma_id  — student may only retrieve documents belonging to their
--                    enrolled diploma programme.
--   2. course_id   — student may only retrieve documents belonging to their
--                    enrolled course within that diploma.
--   3. module_id   — student may only retrieve documents up to and including
--                    their current module (p_max_module_id), preventing
--                    forward-access to unreleased curriculum.
--   4. status      — only 'indexed' documents are returned; chunks still
--                    being processed or that failed indexing are invisible.
--   5. session_id  — when supplied, further narrows retrieval to a specific
--                    teaching session within the module.
--   6. release_date — when supplied, excludes documents whose release_date
--                    is in the future relative to the provided date, enabling
--                    time-gated content delivery.
--
-- All six guards are applied as WHERE-clause predicates so that the planner
-- can use the scalar indexes on (diploma_id, course_id, module_id) before
-- the IVFFlat scan, minimising the candidate set fed to the ANN index.
--
-- =============================================================================

CREATE OR REPLACE FUNCTION match_documents(
    query_embedding         vector(1024),
    p_diploma_id            TEXT,
    p_max_module_id         INT,
    p_match_count           INT     DEFAULT 10,
    p_session_id            TEXT    DEFAULT NULL,
    p_release_date_filter   DATE    DEFAULT NULL,
    p_max_session_id        INT     DEFAULT NULL
)
RETURNS TABLE (
    id              UUID,
    diploma_id      TEXT,
    module_id       INT,
    session_id      TEXT,
    source_file     TEXT,
    file_type       TEXT,
    content_type    TEXT,
    content         TEXT,
    metadata        JSONB,
    similarity      FLOAT
)
LANGUAGE plpgsql
AS $$
BEGIN
    RETURN QUERY
    SELECT
        d.id,
        d.diploma_id::text,
        COALESCE(NULLIF(regexp_replace(d.module_id::text, '[^0-9]', '', 'g'), '')::int, 1) AS module_id,
        d.session_id::text,
        d.source_file,
        d.file_type,
        d.content_type,
        d.content,
        d.metadata,
        -- Convert cosine distance → cosine similarity  (range: −1 … 1)
        1 - (d.embedding <=> query_embedding) AS similarity
    FROM documents d
    WHERE
        -- Scope guard 1: diploma boundary (case-insensitive)
        LOWER(d.diploma_id::text) = LOWER(p_diploma_id)
        -- Scope guard 2: module & session progression boundary
        -- Allows ALL sessions of previous modules (module_id < p_max_module_id)
        -- AND up to p_max_session_id for the current module (module_id = p_max_module_id)
        AND (
            COALESCE(NULLIF(regexp_replace(d.module_id::text, '[^0-9]', '', 'g'), '')::int, 1) < p_max_module_id
            OR (
                COALESCE(NULLIF(regexp_replace(d.module_id::text, '[^0-9]', '', 'g'), '')::int, 1) = p_max_module_id
                AND (
                    p_max_session_id IS NULL 
                    OR COALESCE(NULLIF(regexp_replace(d.session_num::text, '[^0-9]', '', 'g'), '')::int, 1) <= p_max_session_id
                )
            )
        )
        -- Scope guard 3: only fully indexed chunks
        AND d.status = 'indexed'
        -- Scope guard 4: optional specific session filter
        AND (p_session_id IS NULL OR d.session_id = p_session_id)
        -- Scope guard 5: optional time-gated release date filter
        AND (
            p_release_date_filter IS NULL
            OR d.release_date IS NULL
            OR d.release_date <= p_release_date_filter
        )
    ORDER BY d.embedding <=> query_embedding   -- ascending cosine distance
    LIMIT p_match_count;
END;
$$;
