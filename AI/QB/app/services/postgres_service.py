import os
import re
import uuid
from typing import Optional, List, Dict, Any, Union
import logging
import json
from datetime import datetime

import psycopg
from psycopg.rows import dict_row

from app.config import settings

logger = logging.getLogger(__name__)

# ============================================================================
# 1. LOCAL POSTGRESQL CLIENT ADAPTER (100% .env-DRIVEN)
# ----------------------------------------------------------------------------
# DATA-OWNERSHIP CONTRACT (single shared 'mastery' database, three services):
#   - ChatBot owns: documents, modules, sessions_chatbot (ingestion catalog)
#   - QB owns:      exams, question_bank, exam_questions,
#                   question_bank_embeddings, question_audits, coding_topic_cache
#   - Laravel owns: users, sessions (HTTP sessions), and all other LMS tables
# QB reads foreign tables ONLY through raw-psycopg queries in this module
# (PostgresTableQuery / fetch_* helpers) — NEVER through SQLAlchemy ORM models,
# whose Column definitions must not be assumed to match foreign schemas.
# ============================================================================

class PostgresResult:
    def __init__(self, data=None, count=None):
        self.data = data or []
        self.count = count

# Backwards compatibility alias
PostgrestResult = PostgresResult

class PostgresTableQuery:
    def __init__(self, conn_str: str, table_name: str):
        self.conn_str = conn_str
        self.table_name = table_name
        self.action = "select"
        self.selected_cols = "*"
        self.where_clauses: List[str] = []
        self.params: List[Any] = []
        self.order_by: Optional[str] = None
        self.limit_val: Optional[int] = None
        self.insert_data: Optional[List[Dict[str, Any]]] = None
        self.update_data: Optional[Dict[str, Any]] = None

    def select(self, cols: str = "*"):
        self.action = "select"
        self.selected_cols = cols
        return self

    def eq(self, col: str, val: Any):
        self.where_clauses.append(f'"{col}" = %s')
        self.params.append(val)
        return self

    def in_(self, col: str, vals: List[Any]):
        if not vals:
            self.where_clauses.append("1=0")
            return self
        placeholders = ", ".join(["%s"] * len(vals))
        self.where_clauses.append(f'"{col}" IN ({placeholders})')
        self.params.extend(vals)
        return self

    def order(self, col: str, desc: bool = False):
        direction = "DESC" if desc else "ASC"
        self.order_by = f'"{col}" {direction}'
        return self

    def limit(self, count: int):
        self.limit_val = count
        return self

    def insert(self, data: Union[Dict[str, Any], List[Dict[str, Any]]]):
        self.action = "insert"
        self.insert_data = data if isinstance(data, list) else [data]
        return self

    def update(self, data: Dict[str, Any]):
        self.action = "update"
        self.update_data = data
        return self

    def execute(self) -> PostgresResult:
        with psycopg.connect(self.conn_str, row_factory=dict_row) as conn:
            with conn.cursor() as cur:
                if self.action == "select":
                    sql = f'SELECT {self._format_cols(self.selected_cols)} FROM public."{self.table_name}"'
                    if self.where_clauses:
                        where_str = " AND ".join(self.where_clauses)
                        sql += f" WHERE {where_str}"
                    if self.order_by:
                        sql += f" ORDER BY {self.order_by}"
                    if self.limit_val is not None:
                        sql += f" LIMIT {int(self.limit_val)}"
                    cur.execute(sql, tuple(self.params))
                    rows = cur.fetchall()
                    return PostgresResult(data=[self._clean_row(r) for r in rows])

                elif self.action == "insert":
                    if not self.insert_data:
                        return PostgresResult(data=[])
                    inserted = []
                    for item in self.insert_data:
                        cols = list(item.keys())
                        vals = []
                        for k in cols:
                            v = item[k]
                            if isinstance(v, (dict, list)):
                                vals.append(json.dumps(v))
                            else:
                                vals.append(v)
                        col_names = ", ".join([f'"{c}"' for c in cols])
                        placeholders = ", ".join(["%s"] * len(cols))
                        sql = f'INSERT INTO public."{self.table_name}" ({col_names}) VALUES ({placeholders}) RETURNING *;'
                        cur.execute(sql, tuple(vals))
                        row = cur.fetchone()
                        if row:
                            inserted.append(self._clean_row(row))
                    conn.commit()
                    return PostgresResult(data=inserted)

                elif self.action == "update":
                    if not self.update_data:
                        return PostgresResult(data=[])
                    set_clauses = [f'"{k}" = %s' for k in self.update_data.keys()]
                    set_vals = []
                    for v in self.update_data.values():
                        if isinstance(v, (dict, list)):
                            set_vals.append(json.dumps(v))
                        else:
                            set_vals.append(v)
                    sql = f'UPDATE public."{self.table_name}" SET {", ".join(set_clauses)}'
                    if self.where_clauses:
                        where_str = " AND ".join(self.where_clauses)
                        sql += f" WHERE {where_str}"
                    sql += " RETURNING *;"
                    cur.execute(sql, tuple(set_vals + self.params))
                    rows = cur.fetchall()
                    conn.commit()
                    return PostgresResult(data=[self._clean_row(r) for r in rows])

                return PostgresResult(data=[])

    def _format_cols(self, cols_str: str) -> str:
        if cols_str.strip() == "*":
            return "*"
        return ", ".join([f'"{p.strip()}"' for p in cols_str.split(",") if p.strip()])

    def _clean_row(self, row: Dict[str, Any]) -> Dict[str, Any]:
        cleaned = dict(row)
        for k, v in cleaned.items():
            if k == "embedding" and isinstance(v, str):
                try:
                    cleaned[k] = json.loads(v)
                except Exception:
                    pass
            elif isinstance(v, str) and (v.startswith("{") or v.startswith("[")):
                if k in ("options", "rubric", "coding_config", "source_references", "source_document_ids", "meta_info", "metadata"):
                    try:
                        cleaned[k] = json.loads(v)
                    except Exception:
                        pass
        return cleaned

class PostgresClient:
    """
    Dedicated local PostgreSQL client executing directly on localhost:5432/mastery.
    """
    def __init__(self, conn_str: str):
        self.conn_str = conn_str

    def table(self, table_name: str) -> PostgresTableQuery:
        return PostgresTableQuery(self.conn_str, table_name)


_db_client: Optional[PostgresClient] = None
_tables_ensured: bool = False

def ensure_postgres_tables_exist(conn_str: str):
    """
    Ensures all ExamAI core tables (question_bank, question_bank_embeddings, 
    question_audits, coding_topic_cache, exams, exam_questions) exist in PostgreSQL.
    """
    global _tables_ensured
    if _tables_ensured:
        return

    try:
        with psycopg.connect(conn_str) as conn:
            with conn.cursor() as cur:
                cur.execute("CREATE EXTENSION IF NOT EXISTS pgcrypto;")
                try:
                    cur.execute("CREATE EXTENSION IF NOT EXISTS vector;")
                    has_vector = True
                except Exception:
                    conn.rollback()
                    cur = conn.cursor()
                    has_vector = False

                cur.execute("""
                CREATE TABLE IF NOT EXISTS public.exams (
                    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                    diploma_id TEXT NOT NULL DEFAULT 'ai_mastery',
                    title TEXT NOT NULL,
                    description TEXT,
                    total_questions INT NOT NULL CHECK (total_questions > 0 AND total_questions <= 100),
                    total_grade INT NOT NULL CHECK (total_grade >= total_questions AND total_grade <= 100),
                    difficulty_distribution JSONB NOT NULL DEFAULT '{}'::jsonb,
                    resolved_difficulty_counts JSONB NOT NULL DEFAULT '{}'::jsonb,
                    assigned_group_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
                    selected_module_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
                    selected_session_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
                    question_types JSONB NOT NULL DEFAULT '[]'::jsonb,
                    status TEXT NOT NULL DEFAULT 'draft',
                    meta_info JSONB DEFAULT '{}'::jsonb,
                    created_by TEXT,
                    created_at TIMESTAMPTZ DEFAULT NOW(),
                    updated_at TIMESTAMPTZ DEFAULT NOW()
                );
                """)

                cur.execute("""
                CREATE TABLE IF NOT EXISTS public.question_bank (
                    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                    parent_question_id TEXT REFERENCES public.question_bank(id) ON DELETE SET NULL,
                    question_text TEXT NOT NULL,
                    answer TEXT NOT NULL,
                    difficulty TEXT NOT NULL CHECK (difficulty IN ('easy', 'normal', 'hard')),
                    type TEXT NOT NULL,
                    subtype TEXT,
                    mark INT NOT NULL DEFAULT 1 CHECK (mark >= 1),
                    module_id TEXT,
                    session_id TEXT,
                    status TEXT NOT NULL DEFAULT 'draft',
                    options JSONB,
                    explanation TEXT,
                    rubric JSONB,
                    coding_config JSONB,
                    source_references JSONB,
                    created_by TEXT,
                    approved_by TEXT,
                    approved_at TIMESTAMPTZ,
                    created_at TIMESTAMPTZ DEFAULT NOW(),
                    updated_at TIMESTAMPTZ DEFAULT NOW()
                );
                ALTER TABLE public.question_bank ADD COLUMN IF NOT EXISTS subtype TEXT;
                ALTER TABLE public.question_bank ADD COLUMN IF NOT EXISTS meta_info JSONB; -- generator provenance tags (static_fallback, grounding_gap)
                """)

                cur.execute("""
                CREATE TABLE IF NOT EXISTS public.exam_questions (
                    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                    exam_id TEXT NOT NULL REFERENCES public.exams(id) ON DELETE CASCADE,
                    question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
                    created_at TIMESTAMPTZ DEFAULT NOW(),
                    UNIQUE (exam_id, question_id)
                );
                """)

                if has_vector:
                    cur.execute(f"""
                    CREATE TABLE IF NOT EXISTS public.question_bank_embeddings (
                        id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                        question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
                        embedding vector({settings.EMBEDDING_DIMENSION}) NOT NULL,
                        created_at TIMESTAMPTZ DEFAULT NOW(),
                        UNIQUE (question_id)
                    );
                    CREATE INDEX IF NOT EXISTS idx_qb_embeddings_hnsw 
                    ON public.question_bank_embeddings USING hnsw (embedding vector_cosine_ops);
                    """)
                else:
                    cur.execute("""
                    CREATE TABLE IF NOT EXISTS public.question_bank_embeddings (
                        id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                        question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
                        embedding JSONB NOT NULL,
                        created_at TIMESTAMPTZ DEFAULT NOW(),
                        UNIQUE (question_id)
                    );
                    """)

                cur.execute("""
                CREATE TABLE IF NOT EXISTS public.question_audits (
                    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                    question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
                    action TEXT NOT NULL,
                    llm_model TEXT DEFAULT 'openai/gpt-oss-120b (Groq)',
                    prompt_context TEXT,
                    source_document_ids JSONB DEFAULT '[]'::jsonb,
                    performed_by TEXT,
                    timestamp TIMESTAMPTZ DEFAULT NOW()
                );
                """)

                cur.execute("""
                CREATE TABLE IF NOT EXISTS public.coding_topic_cache (
                    id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::TEXT,
                    topic TEXT NOT NULL,
                    language TEXT NOT NULL DEFAULT 'python',
                    source_url TEXT NOT NULL,
                    theory_summary TEXT NOT NULL,
                    code_snippets JSONB NOT NULL DEFAULT '[]'::jsonb,
                    functions JSONB NOT NULL DEFAULT '[]'::jsonb,
                    classes JSONB NOT NULL DEFAULT '[]'::jsonb,
                    practice_exercises JSONB NOT NULL DEFAULT '[]'::jsonb,
                    scraped_at TIMESTAMPTZ DEFAULT NOW(),
                    hit_count INT NOT NULL DEFAULT 0,
                    CONSTRAINT uq_coding_topic_lang UNIQUE (topic, language)
                );
                CREATE INDEX IF NOT EXISTS idx_coding_cache_lookup 
                ON public.coding_topic_cache (topic, language);
                """)

                cur.execute("CREATE INDEX IF NOT EXISTS idx_question_bank_lookup ON public.question_bank(module_id, session_id, status, difficulty, type);")
                cur.execute("CREATE INDEX IF NOT EXISTS idx_exam_questions_exam_id ON public.exam_questions(exam_id);")
                cur.execute("CREATE INDEX IF NOT EXISTS idx_exam_questions_question_id ON public.exam_questions(question_id);")
                cur.execute("CREATE INDEX IF NOT EXISTS idx_question_audits_qid ON public.question_audits(question_id);")

                conn.commit()
                _tables_ensured = True
    except Exception as e:
        logger.info("Notice ensuring PostgreSQL tables: %s", e)

def get_postgres_client(force_refresh: bool = False) -> Optional[PostgresClient]:
    """
    Returns cached PostgreSQL client connected to local PostgreSQL database.
    """
    global _db_client
    if force_refresh:
        _db_client = None

    if _db_client is None:
        try:
            conn_str = settings.get_postgres_conn_str()
            ensure_postgres_tables_exist(conn_str)
            _db_client = PostgresClient(conn_str)
            logger.info("Connected to local PostgreSQL at %s:%s/%s", settings.DB_HOST, settings.DB_PORT, settings.DB_NAME)
        except Exception as e:
            logger.error("Failed to initialize PostgreSQL client: %s", e)
            _db_client = None

    return _db_client

def execute_with_retry(query_fn, max_retries: int = 2):
    """
    Executes a query with automatic retry & client refresh.
    """
    last_err = None
    for attempt in range(max_retries):
        try:
            client = get_postgres_client(force_refresh=(attempt > 0))
            if not client:
                raise RuntimeError("PostgreSQL client not available.")
            return query_fn(client).execute()
        except Exception as e:
            last_err = e
            err_str = str(e).lower()
            if any(k in err_str for k in ["disconnected", "closed", "connection", "protocol", "transport", "timeout"]):
                logger.warning("Database connection reset notice (%s). Reconnecting (attempt %d/%d)...", e, attempt + 1, max_retries)
                continue
            raise e
    if last_err:
        raise last_err

# ============================================================================
# 2. CURRICULUM, GROUPS & RAG DOCUMENTS
# ============================================================================

def fetch_postgres_modules_and_sessions(diploma_id: Optional[str] = None) -> Optional[List[Dict[str, Any]]]:
    """
    Fetches modules and nested sessions directly from local PostgreSQL.
    """
    try:
        def _q_m(client):
            q = client.table("modules").select("*")
            if diploma_id:
                if diploma_id in ("ai", "ai_mastery"):
                    q = q.in_("diploma_id", ["ai", "ai_mastery"])
                else:
                    q = q.eq("diploma_id", diploma_id)
            return q.order("module_id")

        def _q_s(client):
            # In local PostgreSQL, curriculum sessions are in sessions_chatbot (to avoid collision with Laravel auth sessions)
            q = client.table("sessions_chatbot").select("*")
            if diploma_id:
                if diploma_id in ("ai", "ai_mastery"):
                    q = q.in_("diploma_id", ["ai", "ai_mastery"])
                else:
                    q = q.eq("diploma_id", diploma_id)
            return q.order("session_id")

        res_m = execute_with_retry(_q_m)
        try:
            res_s = execute_with_retry(_q_s)
        except Exception:
            def _q_s_fallback(client):
                q = client.table("sessions").select("*")
                if diploma_id:
                    q = q.eq("diploma_id", diploma_id)
                return q.order("session_id")
            res_s = execute_with_retry(_q_s_fallback)

        mod_names = {}
        for m in res_m.data or []:
            mod_names[str(m.get("module_id"))] = m.get("module_name", f"Module {m.get('module_id')}")

        sessions_by_mod = {}
        for s in res_s.data or []:
            m_id = str(s.get("module_id"))
            sess_id = str(s.get("session_id"))
            m_name = mod_names.get(m_id, f"Module {m_id}")
            s_raw_name = s.get("session_name", f"Session {sess_id}")
            
            if m_id not in sessions_by_mod:
                sessions_by_mod[m_id] = []
            
            if not any(item["id"] == sess_id for item in sessions_by_mod[m_id]):
                sessions_by_mod[m_id].append({
                    "id": sess_id,
                    "module_id": m_id,
                    "module_name": m_name,
                    "name": f"Module {m_id} - {s_raw_name}",
                    "raw_name": s_raw_name,
                    "order": sess_id
                })

        seen_modules = set()
        modules_list = []
        for m in res_m.data or []:
            m_id = str(m.get("module_id"))
            dip_id = str(m.get("diploma_id", ""))
            key = m_id
            if key in seen_modules:
                continue
            seen_modules.add(key)

            modules_list.append({
                "id": m_id,
                "name": m.get("module_name", f"Module {m_id}"),
                "code": f"MOD-{m_id}",
                "diploma_id": dip_id,
                "sessions": sessions_by_mod.get(m_id, [])
            })

        return modules_list
    except Exception as e:
        logger.warning("Error fetching modules from PostgreSQL: %s", e)
        return None

def fetch_postgres_groups(diploma_id: Optional[str] = None) -> List[Dict[str, str]]:
    """
    Fetches available student groups for the diploma from student_progress.
    """
    try:
        def _q(client):
            q = client.table("student_progress").select("group_id, diploma_id")
            if diploma_id:
                q = q.eq("diploma_id", diploma_id)
            return q

        res = execute_with_retry(_q)
        groups_set = set()
        for row in res.data or []:
            gid = row.get("group_id")
            if gid:
                groups_set.add(gid)
        
        if not groups_set:
            groups_set = {"group_001", "group-a", "group-b"}

        return [{"id": g, "name": f"Group {g}"} for g in sorted(groups_set)]
    except Exception as e:
        logger.warning("Error fetching groups from PostgreSQL: %s", e)
        return [{"id": "group-a", "name": "Group Alpha"}, {"id": "group-b", "name": "Group Beta"}]

def fetch_postgres_documents(
    diploma_id: Optional[str] = None,
    module_ids: Optional[List[str]] = None,
    session_ids: Optional[List[str]] = None,
    top_k: int = 10,
    is_coding: bool = False
) -> Optional[List[Dict[str, Any]]]:
    """
    Retrieves grounded document content from local PostgreSQL documents table.
    When is_coding=True, prioritizes practical code files (.ipynb, .py, etc.).
    """
    try:
        CODE_FILE_TYPES = ["ipynb", "py", "sql", "js", "ts", "sh", "bash", "html", "css", "c", "cpp", "java", "php"]
        SLIDE_FILE_TYPES = ["pdf", "pptx", "ppt", "doc", "docx", "txt", "md"]

        def _build_base_query(client):
            query = client.table("documents").select("id, diploma_id, module_id, session_id, source_file, file_type, content_type, content, status").eq("status", "indexed")
            if diploma_id:
                if diploma_id in ("ai", "ai_mastery", "default"):
                    query = query.in_("diploma_id", ["ai", "ai_mastery", "default"])
                else:
                    query = query.eq("diploma_id", diploma_id)
            if module_ids and len(module_ids) > 0:
                mod_vals = []
                for mid in module_ids:
                    try:
                        mod_vals.append(int(mid))
                    except ValueError:
                        digits = re.findall(r'\d+', str(mid))
                        if digits:
                            mod_vals.append(int(digits[0]))
                if mod_vals:
                    query = query.in_("module_id", mod_vals)
                else:
                    return None
            if session_ids and len(session_ids) > 0:
                expanded_sessions = set(str(s) for s in session_ids if s)
                for s in list(expanded_sessions):
                    expanded_sessions.add(f"{s}_1")
                    expanded_sessions.add(f"{s}_2")
                    if "_" in s:
                        parts = s.split("_")
                        expanded_sessions.add(parts[0])
                        expanded_sessions.add(parts[1])
                query = query.in_("session_id", list(expanded_sessions))
            return query

        raw_docs = []
        seen_doc_ids = set()

        if is_coding:
            def _q_code(client):
                return _build_base_query(client).in_("file_type", CODE_FILE_TYPES).limit(top_k)
            res_code = execute_with_retry(_q_code)
            for doc in res_code.data or []:
                d_id = str(doc.get("id"))
                if d_id not in seen_doc_ids:
                    seen_doc_ids.add(d_id)
                    raw_docs.append(doc)
        else:
            def _q_slides(client):
                return _build_base_query(client).in_("file_type", SLIDE_FILE_TYPES).limit(top_k)
            res_slides = execute_with_retry(_q_slides)
            for doc in res_slides.data or []:
                d_id = str(doc.get("id"))
                if d_id not in seen_doc_ids:
                    seen_doc_ids.add(d_id)
                    raw_docs.append(doc)

        remaining_budget = max(0, top_k - len(raw_docs))
        if remaining_budget > 0:
            def _q_gen(client):
                return _build_base_query(client).limit(remaining_budget * 2)
            res_gen = execute_with_retry(_q_gen)
            for doc in res_gen.data or []:
                d_id = str(doc.get("id"))
                if d_id not in seen_doc_ids:
                    seen_doc_ids.add(d_id)
                    raw_docs.append(doc)
                    if len(raw_docs) >= top_k:
                        break

        # Progressive fallbacks: 1) Drop session_ids filter to cover whole module
        if not raw_docs and session_ids and len(session_ids) > 0:
            return fetch_postgres_documents(
                diploma_id=diploma_id,
                module_ids=module_ids,
                session_ids=None,
                top_k=top_k,
                is_coding=is_coding
            )

        # Progressive fallback: 2) Drop diploma_id filter if still empty
        if not raw_docs and diploma_id:
            return fetch_postgres_documents(
                diploma_id=None,
                module_ids=module_ids,
                session_ids=session_ids,
                top_k=top_k,
                is_coding=is_coding
            )

        results = []
        for doc in raw_docs:
            results.append({
                "doc_id": str(doc.get("id")),
                "diploma_id": str(doc.get("diploma_id")),
                "module_id": str(doc.get("module_id")),
                "session_id": str(doc.get("session_id")),
                "source_file": doc.get("source_file", "unknown_file"),
                "file_type": doc.get("file_type", "pdf"),
                "content": doc.get("content", ""),
                "metadata": {}
            })
        return results
    except Exception as e:
        logger.warning("Error fetching documents from PostgreSQL: %s", e)
        return None

# ============================================================================
# 3. EXAMS & SUBMISSIONS
# ============================================================================

def create_postgres_exam(exam_dict: Dict[str, Any]) -> Dict[str, Any]:
    if not exam_dict.get("id"):
        exam_dict["id"] = str(uuid.uuid4())
    return exam_dict

def get_postgres_exam(exam_id: str) -> Optional[Dict[str, Any]]:
    return None

def list_postgres_exams(diploma_id: Optional[str] = None) -> List[Dict[str, Any]]:
    return []

def create_or_get_postgres_submission(exam_id: str, student_id: str, max_possible_score: int) -> Dict[str, Any]:
    return {"id": str(uuid.uuid4()), "exam_id": exam_id, "student_id": student_id, "status": "in_progress", "answers": []}

def get_postgres_submission(submission_id: str) -> Optional[Dict[str, Any]]:
    return None

def update_postgres_submission(submission_id: str, updates: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    return None

def get_postgres_approved_exam_questions(exam_id: str) -> List[Dict[str, Any]]:
    return []

# ============================================================================
# 4. QUESTION BANK, EMBEDDINGS & AUDITS DIRECT PERSISTENCE
# ============================================================================

def save_postgres_generated_questions(
    questions_list: List[Dict[str, Any]],
    exam_id: str = "",
    audit_records: Optional[List[Dict[str, Any]]] = None
) -> List[Dict[str, Any]]:
    """
    Batch-inserts generated questions directly into 'question_bank',
    and writes audit logs in 'question_audits'.
    """
    res_q = execute_with_retry(lambda c: c.table("question_bank").insert(questions_list))
    inserted_questions = res_q.data or []

    if audit_records:
        try:
            execute_with_retry(lambda c: c.table("question_audits").insert(audit_records))
        except Exception as e:
            logger.info("Notice saving question_audits: %s", e)

    return inserted_questions

def save_postgres_question_embeddings(embeddings_payload: List[Dict[str, Any]]) -> bool:
    """
    Batch-inserts question vector embeddings into local PostgreSQL 'question_bank_embeddings'.
    """
    if not embeddings_payload:
        return False

    try:
        res = execute_with_retry(lambda c: c.table("question_bank_embeddings").insert(embeddings_payload))
        return bool(res.data)
    except Exception as e:
        logger.info(f"Notice saving to question_bank_embeddings: {e}")
        return False

def fetch_postgres_question_embeddings(question_ids: List[str]) -> Dict[str, List[float]]:
    """
    Fetches vector embeddings for given question IDs from 'question_bank_embeddings'.
    """
    if not question_ids:
        return {}

    try:
        res = execute_with_retry(lambda c: c.table("question_bank_embeddings").select("question_id, embedding").in_("question_id", question_ids))
        mapping = {}
        for row in res.data or []:
            emb = row.get("embedding")
            if isinstance(emb, str):
                try:
                    emb = json.loads(emb)
                except Exception:
                    pass
            mapping[str(row["question_id"])] = emb
        return mapping
    except Exception as e:
        logger.info(f"Notice fetching from question_bank_embeddings: {e}")
        return {}

def get_postgres_draft_questions(exam_id: Optional[str] = None) -> List[Dict[str, Any]]:
    """
    Fetches draft questions directly from 'question_bank'.
    """
    try:
        def _q(client):
            return client.table("question_bank").select("*").eq("status", "draft").order("created_at", desc=True)
        res_q = execute_with_retry(_q)
        return res_q.data or []
    except Exception as e:
        logger.warning("Error fetching draft questions from question_bank: %s", e)
        return []

def get_postgres_question(question_id: str) -> Optional[Dict[str, Any]]:
    """
    Fetches a single question from question_bank.
    """
    try:
        res = execute_with_retry(lambda c: c.table("question_bank").select("*").eq("id", question_id))
        return res.data[0] if res.data else None
    except Exception as e:
        logger.warning("Error fetching question from question_bank: %s", e)
        return None

def update_postgres_question_status(
    question_id: str,
    new_status: str,
    performed_by: Optional[str] = None
) -> Optional[Dict[str, Any]]:
    """
    Updates status in question_bank ('approved', 'rejected', 'draft') and logs audit.
    """
    update_payload = {"status": new_status, "updated_at": datetime.utcnow().isoformat()}
    if new_status == "approved":
        update_payload["approved_by"] = performed_by
        update_payload["approved_at"] = datetime.utcnow().isoformat()

    try:
        res = execute_with_retry(lambda c: c.table("question_bank").update(update_payload).eq("id", question_id))
        if not res.data:
            return None

        # Log audit
        try:
            execute_with_retry(lambda c: c.table("question_audits").insert({
                "id": str(uuid.uuid4()),
                "question_id": question_id,
                "action": new_status,
                "performed_by": performed_by
            }))
        except Exception:
            pass

        return res.data[0]
    except Exception as e:
        logger.warning("Error updating question status in question_bank: %s", e)
        return None

def update_postgres_question_fields(
    question_id: str,
    fields: Dict[str, Any],
    performed_by: Optional[str] = None
) -> Optional[Dict[str, Any]]:
    """
    Updates editable fields of a question in question_bank.
    """
    fields["updated_at"] = datetime.utcnow().isoformat()
    try:
        res = execute_with_retry(lambda c: c.table("question_bank").update(fields).eq("id", question_id))
        if not res.data:
            return None

        try:
            execute_with_retry(lambda c: c.table("question_audits").insert({
                "id": str(uuid.uuid4()),
                "question_id": question_id,
                "action": "edited",
                "performed_by": performed_by
            }))
        except Exception:
            pass

        return res.data[0]
    except Exception as e:
        logger.warning("Error updating question fields in question_bank: %s", e)
        return None

def get_postgres_question_bank_items(
    difficulty: Optional[str] = None,
    q_type: Optional[str] = None,
    module_id: Optional[str] = None,
    session_ids: Optional[List[str]] = None,
    status: str = "approved",
    limit: Optional[int] = None,
    select_cols: str = "*"
) -> List[Dict[str, Any]]:
    """
    Queries approved questions from question_bank repository.
    """
    try:
        def _q(client):
            query = client.table("question_bank").select(select_cols).eq("status", status)
            if difficulty:
                query = query.eq("difficulty", difficulty)
            if q_type:
                query = query.eq("type", q_type)
            if module_id:
                query = query.eq("module_id", str(module_id))
            if session_ids:
                query = query.in_("session_id", [str(s) for s in session_ids if s])
            if limit is not None:
                query = query.limit(int(limit))
            return query.order("created_at", desc=True)

        res = execute_with_retry(_q)
        return res.data or []
    except Exception as e:
        logger.warning(f"Question bank lookup error: {e}")
        return []
