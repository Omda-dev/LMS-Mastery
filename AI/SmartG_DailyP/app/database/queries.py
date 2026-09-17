"""
SQL Query constants for SmartG_DailyP.

Schema truth:
  diplomas → courses (= module) → course_sessions (= session)
  topics   → mastery_scores, questions (fine-grained mastery)
  materials → course_sessions (main LMS uploaded content)
  documents → module_id int, session_id text (legacy ChatBot RAG content)
"""

# ── Curriculum: modules table ──────────────────────────────────────────────

SQL_GET_ALL_MODULES = """
SELECT 
    m.module_id::text AS id,
    m.module_id,
    m.module_name     AS name,
    m.diploma_id,
    m.key_topics,
    m.updated_at
FROM modules m
ORDER BY m.module_id ASC;
"""

SQL_GET_MODULE = """
SELECT 
    m.module_id::text AS id,
    m.module_id,
    m.module_name     AS name,
    m.diploma_id,
    m.key_topics,
    m.updated_at
FROM modules m
WHERE m.module_id::text = %s 
   OR m.module_name ILIKE %s
LIMIT 1;
"""

# ── Curriculum: sessions_chatbot table ────────────────────────────────────

SQL_GET_ALL_SESSIONS_CHATBOT = """
SELECT 
    s.session_id      AS id,
    s.session_name    AS name,
    s.module_id::text AS module_id,
    s.diploma_id,
    s.updated_at
FROM sessions_chatbot s
ORDER BY s.module_id ASC, s.session_id ASC;
"""

SQL_GET_SESSIONS_FOR_MODULE = """
SELECT 
    s.session_id      AS id,
    s.session_name    AS name,
    s.module_id::text AS module_id,
    s.diploma_id,
    s.updated_at
FROM sessions_chatbot s
WHERE s.module_id::text = %s
ORDER BY s.session_id ASC;
"""

SQL_GET_SESSION_CHATBOT = """
SELECT 
    s.session_id      AS id,
    s.session_name    AS name,
    s.module_id::text AS module_id,
    s.diploma_id,
    s.updated_at
FROM sessions_chatbot s
WHERE s.session_id = %s
LIMIT 1;
"""

SQL_VALIDATE_SESSION_MODULE = """
SELECT 1
FROM sessions_chatbot s
WHERE s.session_id = %s 
  AND s.module_id::text = %s
LIMIT 1;
"""

# ── Curriculum: Courses (= Modules fallback) ──────────────────────────────────

SQL_GET_ALL_COURSES = """
SELECT
    c.id::text         AS id,
    c.crm_external_id  AS crm_id,
    c.name,
    c.is_active,
    c.diploma_id::text AS diploma_id,
    d.code             AS diploma_code,
    d.name             AS diploma_name
FROM courses c
JOIN diplomas d ON d.id = c.diploma_id
WHERE c.is_active = true
ORDER BY d.name ASC, c.name ASC;
"""

SQL_GET_COURSE = """
SELECT
    c.id::text         AS id,
    c.crm_external_id  AS crm_id,
    c.name,
    c.is_active,
    c.diploma_id::text AS diploma_id,
    d.code             AS diploma_code,
    d.name             AS diploma_name
FROM courses c
JOIN diplomas d ON d.id = c.diploma_id
WHERE c.id::text = %s OR c.crm_external_id = %s
LIMIT 1;
"""

# ── Curriculum: Sessions ──────────────────────────────────────────────────────

SQL_GET_SESSIONS_FOR_COURSE = """
SELECT
    cs.id::text           AS id,
    cs.crm_external_id    AS crm_id,
    cs.sequence,
    cs.official_start_at,
    cs.official_end_at,
    cs.is_active,
    cs.content_status,
    cs.course_id::text    AS course_id,
    c.name                AS course_name,
    c.crm_external_id     AS course_crm_id,
    d.code                AS diploma_code,
    d.name                AS diploma_name
FROM course_sessions cs
JOIN courses c ON c.id = cs.course_id
JOIN diplomas d ON d.id = c.diploma_id
WHERE cs.is_active = true
  AND (c.id::text = %s OR c.crm_external_id = %s)
ORDER BY cs.sequence ASC;
"""

SQL_GET_ALL_SESSIONS = """
SELECT
    cs.id::text           AS id,
    cs.crm_external_id    AS crm_id,
    cs.sequence,
    cs.official_start_at,
    cs.official_end_at,
    cs.is_active,
    cs.content_status,
    cs.course_id::text    AS course_id,
    c.name                AS course_name,
    c.crm_external_id     AS course_crm_id,
    d.code                AS diploma_code,
    d.name                AS diploma_name
FROM course_sessions cs
JOIN courses c ON c.id = cs.course_id
JOIN diplomas d ON d.id = c.diploma_id
WHERE cs.is_active = true
ORDER BY d.name ASC, c.name ASC, cs.sequence ASC;
"""

SQL_GET_SESSION = """
SELECT
    cs.id::text           AS id,
    cs.crm_external_id    AS crm_id,
    cs.sequence,
    cs.official_start_at,
    cs.official_end_at,
    cs.is_active,
    cs.content_status,
    cs.course_id::text    AS course_id,
    c.name                AS course_name,
    c.crm_external_id     AS course_crm_id,
    d.code                AS diploma_code,
    d.name                AS diploma_name
FROM course_sessions cs
JOIN courses c ON c.id = cs.course_id
JOIN diplomas d ON d.id = c.diploma_id
WHERE cs.id::text = %s OR cs.crm_external_id = %s
LIMIT 1;
"""

SQL_VALIDATE_SESSION_COURSE = """
SELECT 1
FROM course_sessions cs
JOIN courses c ON c.id = cs.course_id
WHERE (cs.id::text = %s OR cs.crm_external_id = %s)
  AND (c.id::text = %s OR c.crm_external_id = %s)
LIMIT 1;
"""

# ── Topics (fine-grained mastery) ─────────────────────────────────────────────

SQL_GET_ALL_TOPICS = """
SELECT
    id::text              AS id,
    name, code, description,
    is_active, kind, status, display_order,
    parent_topic_id::text AS parent_topic_id,
    diploma_node_id::text AS diploma_node_id
FROM topics
WHERE is_active = true
ORDER BY display_order ASC NULLS LAST, name ASC;
"""

SQL_GET_TOPICS_FOR_SESSION = """
SELECT
    t.id::text AS id,
    t.name, t.code, t.description,
    st.weight
FROM session_topics st
JOIN topics t ON t.id = st.topic_id
JOIN course_sessions cs ON cs.id = st.course_session_id
WHERE cs.id::text = %s OR cs.crm_external_id = %s
ORDER BY st.weight DESC NULLS LAST, t.name ASC;
"""

# ── Students & Mastery ────────────────────────────────────────────────────────

SQL_GET_STUDENT = """
SELECT
    id::text AS id,
    full_name, status,
    available_minutes_per_day,
    available_study_days
FROM students
WHERE id::text = %s
LIMIT 1;
"""

SQL_GET_STUDENT_MASTERY = """
SELECT
    ms.id::text       AS id,
    ms.topic_id::text AS topic_id,
    t.name            AS topic_name,
    t.code            AS topic_code,
    ms.score, ms.band, ms.confidence,
    ms.evidence_count, ms.calculated_at
FROM mastery_scores ms
JOIN topics t ON t.id = ms.topic_id
WHERE ms.student_id::text = %s
ORDER BY ms.score ASC;
"""

# ── Content: Materials (main LMS uploaded content) ────────────────────────────

SQL_GET_MATERIALS_FOR_SESSION = """
SELECT
    m.id::text                AS id,
    m.title, m.type,
    m.content,
    m.status,
    m.course_session_id::text AS session_id,
    cs.crm_external_id        AS session_crm_id,
    cs.sequence               AS session_sequence
FROM materials m
JOIN course_sessions cs ON cs.id = m.course_session_id
WHERE (cs.id::text = %s OR cs.crm_external_id = %s)
  AND m.status IN ('published', 'approved', 'active')
ORDER BY m.created_at DESC
LIMIT %s;
"""

SQL_GET_MATERIALS_FOR_COURSE = """
SELECT
    m.id::text                AS id,
    m.title, m.type,
    m.content,
    m.status,
    m.course_session_id::text AS session_id,
    cs.sequence               AS session_sequence,
    c.id::text                AS course_id,
    c.name                    AS course_name
FROM materials m
JOIN course_sessions cs ON cs.id = m.course_session_id
JOIN courses c ON c.id = cs.course_id
WHERE (c.id::text = %s OR c.crm_external_id = %s)
  AND m.status IN ('published', 'approved', 'active')
ORDER BY cs.sequence ASC, m.created_at DESC
LIMIT %s;
"""

# ── Content: Documents (legacy ChatBot/QB RAG content) ────────────────────────
# documents.module_id is integer (old QB system), session_id is text

SQL_GET_DOCUMENTS_BY_SESSION = """
SELECT
    id::text     AS id,
    diploma_id,
    module_id::text AS module_id,
    session_id,
    source_file,
    file_type,
    content_type,
    content,
    metadata
FROM documents
WHERE session_id = ANY(%s)
  AND content IS NOT NULL
  AND status = 'indexed'
ORDER BY created_at DESC
LIMIT %s;
"""

SQL_GET_DOCUMENTS_BY_MODULE = """
SELECT
    id::text     AS id,
    diploma_id,
    module_id::text AS module_id,
    session_id,
    source_file,
    file_type,
    content_type,
    content,
    metadata
FROM documents
WHERE module_id = ANY(%s::int[])
  AND content IS NOT NULL
  AND status = 'indexed'
ORDER BY created_at DESC
LIMIT %s;
"""

# ── Questions (main LMS QB, linked by topic_id) ───────────────────────────────

SQL_GET_QUESTIONS_BY_TOPIC = """
SELECT
    q.id::text        AS id,
    q.content,
    q.type,
    q.difficulty,
    q.options,
    q.correct_answer,
    q.explanation,
    q.topic_id::text  AS topic_id,
    t.name            AS topic_name
FROM questions q
LEFT JOIN topics t ON t.id = q.topic_id
WHERE q.status IN ('approved', 'published')
  AND q.topic_id = ANY(%s::uuid[])
ORDER BY q.created_at DESC
LIMIT %s;
"""

SQL_GET_ALL_QUESTIONS = """
SELECT
    q.id::text        AS id,
    q.content,
    q.type,
    q.difficulty,
    q.options,
    q.correct_answer,
    q.explanation,
    q.topic_id::text  AS topic_id,
    t.name            AS topic_name
FROM questions q
LEFT JOIN topics t ON t.id = q.topic_id
WHERE q.status IN ('approved', 'published')
  AND q.content IS NOT NULL
ORDER BY q.created_at DESC
LIMIT %s;
"""

# ── Assessments & Blueprints ──────────────────────────────────────────────────

SQL_GET_ASSESSMENT = """
SELECT
    id::text AS id,
    title, type, status,
    due_at, duration_minutes,
    blueprint_id::text AS blueprint_id
FROM assessments
WHERE id::text = %s
LIMIT 1;
"""

SQL_GET_ASSESSMENT_BLUEPRINT = """
SELECT 
    ab.id::text AS blueprint_id,
    ab.assessment_id::text AS assessment_id,
    ab.total_marks,
    ab.easy_mark_allocations,
    ab.medium_mark_allocations,
    ab.hard_mark_allocations,
    a.title AS assessment_title,
    a.type AS assessment_type
FROM assessment_blueprints ab
LEFT JOIN assessments a ON a.id = ab.assessment_id
WHERE ab.assessment_id::text = %s 
   OR ab.id::text = %s
   OR a.id::text = %s
   OR a.blueprint_id::text = %s
LIMIT 1;
"""

SQL_GET_ASSESSMENT_BLUEPRINT_ROWS = """
SELECT 
    r.id::text AS id,
    r.blueprint_id::text AS blueprint_id,
    r.topic_id::text AS topic_id,
    t.name AS topic_name,
    COALESCE(r.easy_count, 0) AS easy_count,
    COALESCE(r.medium_count, 0) AS medium_count,
    COALESCE(r.hard_count, 0) AS hard_count,
    r.session_ids
FROM assessment_blueprint_rows r
LEFT JOIN topics t ON t.id = r.topic_id
WHERE r.blueprint_id::text = %s;
"""

SQL_GET_ASSESSMENT_BLUEPRINT_TYPE_COUNTS = """
SELECT 
    id::text AS id,
    blueprint_id::text AS blueprint_id,
    question_type,
    COALESCE(item_count, 0) AS item_count
FROM assessment_blueprint_type_counts
WHERE blueprint_id::text = %s;
"""

SQL_GET_ASSESSMENT_FORM_ITEMS_COUNT = """
SELECT
    COUNT(fi.id) AS total_items,
    qv.difficulty
FROM assessment_forms af
JOIN form_items fi ON fi.form_id = af.id
LEFT JOIN question_versions qv ON qv.id = fi.question_version_id
WHERE af.assessment_id::text = %s
GROUP BY qv.difficulty;
"""

SQL_GET_ASSESSMENT_EMBEDDINGS = """
SELECT
    id::text       AS id,
    assessment_id,
    assessment_type,
    module_id,
    session_id,
    content_chunk,
    metadata
FROM assessment_embeddings
WHERE assessment_id = ANY(%s)
LIMIT %s;
"""

# ── Mastery Groups ────────────────────────────────────────────────────────────

SQL_GET_MASTERY_GROUP = """
SELECT
    id::text AS id,
    name, type, purpose, status,
    focus_topic_id::text AS focus_topic_id,
    source
FROM mastery_groups
WHERE id::text = %s
LIMIT 1;
"""
