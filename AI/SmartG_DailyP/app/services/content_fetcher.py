"""
ContentFetcher — fetches all content from PostgreSQL for AI context building.

Content sources (priority order):
  1. materials       — main LMS content (course_session_id → course_sessions.id)
  2. material_chunks — chunked material content
  3. documents       — legacy ChatBot/QB RAG content (module_id int, session_id text)
  4. assessment_embeddings — past exam/assignment embedding chunks
  5. questions       — approved questions from questions table

Zero hardcoded IDs. Zero ID aliasing. All lookups via CurriculumResolver.
"""
import logging
from typing import List, Dict, Any, Optional

from app.database.connection import execute_query
from app.services.curriculum_resolver import CurriculumResolver
from app.config import settings

logger = logging.getLogger(__name__)


class InsufficientSourceContentError(Exception):
    """Raised when no approved educational content exists for the requested sessions."""
    pass


class ContentFetcher:
    """
    Fetches curriculum content, materials, and questions from PostgreSQL.
    All session/course lookups are delegated to CurriculumResolver.
    """

    # ── Grounded Content Retrieval Layer ──────────────────────────────────────

    @staticmethod
    def fetch_grounded_session_content(
        session_ids: List[str],
        module_id: str,
        limit_chunks: int = 30
    ) -> Dict[str, Any]:
        """
        Retrieves approved educational content strictly for the given session_ids & module_id.
        Sources:
          1. materials & material_chunks (course_session_id in session_ids)
          2. documents (session_id in session_ids)
          3. session_topics & topics (curriculum topics linked to the sessions)
        Raises InsufficientSourceContentError if no content exists for the sessions.
        """
        if not session_ids:
            raise InsufficientSourceContentError("No session IDs provided for content retrieval.")

        str_sids = [str(s).strip() for s in session_ids if str(s).strip()]
        chunks_collected: List[Dict[str, Any]] = []
        seen_texts = set()

        # 1. Query material_chunks joined with materials
        try:
            mc_rows = execute_query("""
                SELECT 
                    mc.id::text AS chunk_id,
                    mc.content,
                    mc.chunk_index,
                    m.title AS material_title,
                    m.type AS material_type,
                    cs.id::text AS session_id,
                    cs.sequence AS session_sequence
                FROM material_chunks mc
                JOIN materials m ON m.id = mc.material_id
                JOIN course_sessions cs ON cs.id = m.course_session_id
                WHERE (cs.id::text = ANY(%s) OR cs.crm_external_id = ANY(%s))
                  AND m.status IN ('published', 'approved', 'active')
                  AND mc.content IS NOT NULL AND length(trim(mc.content)) > 0
                ORDER BY mc.chunk_index ASC
                LIMIT %s;
            """, (str_sids, str_sids, limit_chunks))
            for r in (mc_rows or []):
                t = (r.get("content") or "").strip()
                if t and t not in seen_texts:
                    seen_texts.add(t)
                    chunks_collected.append({
                        "id": r["chunk_id"],
                        "source": f"material_chunk: {r.get('material_title', 'material')}",
                        "session_id": r.get("session_id"),
                        "text": t
                    })
        except Exception as e:
            logger.debug("[ContentFetcher] material_chunks query error: %s", e)

        # 2. Query materials directly (full content if not chunked)
        if len(chunks_collected) < limit_chunks:
            try:
                m_rows = execute_query("""
                    SELECT 
                        m.id::text AS material_id,
                        m.title,
                        m.content,
                        cs.id::text AS session_id
                    FROM materials m
                    JOIN course_sessions cs ON cs.id = m.course_session_id
                    WHERE (cs.id::text = ANY(%s) OR cs.crm_external_id = ANY(%s))
                      AND m.status IN ('published', 'approved', 'active')
                      AND m.content IS NOT NULL AND length(trim(m.content)) > 0
                    ORDER BY m.created_at DESC
                    LIMIT %s;
                """, (str_sids, str_sids, limit_chunks - len(chunks_collected)))
                for r in (m_rows or []):
                    t = (r.get("content") or "").strip()
                    if t and t not in seen_texts:
                        seen_texts.add(t)
                        chunks_collected.append({
                            "id": r["material_id"],
                            "source": f"material: {r.get('title', 'material')}",
                            "session_id": r.get("session_id"),
                            "text": t
                        })
            except Exception as e:
                logger.debug("[ContentFetcher] materials query error: %s", e)

        # 3. Query documents table
        if len(chunks_collected) < limit_chunks:
            try:
                doc_rows = execute_query("""
                    SELECT 
                        id::text AS doc_id,
                        source_file,
                        content,
                        session_id
                    FROM documents
                    WHERE session_id = ANY(%s)
                      AND content IS NOT NULL AND length(trim(content)) > 0
                    ORDER BY created_at DESC
                    LIMIT %s;
                """, (str_sids, limit_chunks - len(chunks_collected)))
                for r in (doc_rows or []):
                    t = (r.get("content") or "").strip()
                    if t and t not in seen_texts:
                        seen_texts.add(t)
                        chunks_collected.append({
                            "id": r["doc_id"],
                            "source": f"document: {r.get('source_file', 'doc')}",
                            "session_id": r.get("session_id"),
                            "text": t
                        })
            except Exception as e:
                logger.debug("[ContentFetcher] documents query error: %s", e)

        # 4. Session topics and descriptions
        topic_info: List[Dict[str, Any]] = []
        try:
            top_rows = execute_query("""
                SELECT 
                    t.id::text AS topic_id,
                    t.name AS topic_name,
                    t.description AS topic_description,
                    cs.id::text AS session_id
                FROM session_topics st
                JOIN topics t ON t.id = st.topic_id
                JOIN course_sessions cs ON cs.id = st.course_session_id
                WHERE (cs.id::text = ANY(%s) OR cs.crm_external_id = ANY(%s));
            """, (str_sids, str_sids))
            for r in (top_rows or []):
                topic_info.append(r)
                desc = (r.get("topic_description") or "").strip()
                if desc and desc not in seen_texts:
                    seen_texts.add(desc)
                    chunks_collected.append({
                        "id": f"topic_{r['topic_id']}",
                        "source": f"curriculum_topic: {r.get('topic_name')}",
                        "session_id": r.get("session_id"),
                        "text": f"Topic: {r.get('topic_name')}\n{desc}"
                    })
        except Exception as e:
            logger.debug("[ContentFetcher] session_topics query error: %s", e)

        # Strict check: If zero chunks found, raise InsufficientSourceContentError
        if not chunks_collected:
            raise InsufficientSourceContentError(
                f"No approved educational content or materials found for session IDs: {', '.join(str_sids)}"
            )

        combined_text = "\n\n---\n\n".join(
            f"### [Source: {c['source']} | Session: {c['session_id']}]\n{c['text']}"
            for c in chunks_collected
        )

        return {
            "module_id": module_id,
            "session_ids": str_sids,
            "total_chunks": len(chunks_collected),
            "chunks": chunks_collected,
            "combined_content": combined_text,
            "topic_info": topic_info
        }

    # ── Courses / Modules ─────────────────────────────────────────────────────

    @staticmethod
    def fetch_courses(course_ids: List[str]) -> Dict[str, Dict[str, Any]]:
        """
        Fetch course records (= modules) by UUID or crm_external_id list.
        Returns a dict keyed by each input ID → course data.
        """
        if not course_ids:
            return {}
        result: Dict[str, Dict] = {}
        for cid in course_ids:
            if not cid:
                continue
            course = CurriculumResolver.get_course(cid)
            if course:
                result[cid] = course
                result[course["id"]] = course        # also index by canonical UUID
                if course.get("crm_id"):
                    result[course["crm_id"]] = course
        return result

    # Keep backward compat alias used by rag_context.py
    @staticmethod
    def fetch_topics(module_ids: List[str]) -> Dict[str, Dict[str, Any]]:
        """
        Backward-compat: treats module_ids as course_ids, fetches course records.
        Also attempts to fetch fine-grained topics linked to sessions.
        """
        if not module_ids:
            return {}
        return ContentFetcher.fetch_courses(module_ids)

    # ── Sessions ──────────────────────────────────────────────────────────────

    @staticmethod
    def fetch_sessions(session_ids: List[str]) -> Dict[str, Dict[str, Any]]:
        """
        Fetch session records by UUID or crm_external_id list.
        Returns a dict keyed by each input ID → session data.
        ZERO ID aliasing — looks up from course_sessions table directly.
        """
        if not session_ids:
            return {}
        result: Dict[str, Dict] = {}
        for sid in session_ids:
            if not sid:
                continue
            session = CurriculumResolver.get_session(sid)
            if session:
                result[sid] = session
                result[session["id"]] = session
                if session.get("crm_id"):
                    result[session["crm_id"]] = session
        return result

    # ── Materials (main LMS content) ──────────────────────────────────────────

    @staticmethod
    def fetch_materials_for_sessions(
        session_ids: List[str],
        limit_per_session: int = 10
    ) -> List[Dict[str, Any]]:
        """
        Fetch materials uploaded through the LMS for each session.
        Uses materials.course_session_id → course_sessions.id FK.
        """
        if not session_ids:
            return []
        all_materials: List[Dict] = []
        seen_ids = set()
        for sid in session_ids:
            if not sid:
                continue
            try:
                rows = execute_query("""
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
                      AND m.content IS NOT NULL
                    ORDER BY m.created_at DESC
                    LIMIT %s;
                """, (sid, sid, limit_per_session))
                for r in (rows or []):
                    rid = r.get("id")
                    if rid and rid not in seen_ids:
                        seen_ids.add(rid)
                        all_materials.append(r)
            except Exception as e:
                logger.debug("[ContentFetcher] fetch_materials_for_sessions(%s): %s", sid, e)
        return all_materials

    # ── Documents (legacy ChatBot/QB RAG content) ─────────────────────────────

    @staticmethod
    def fetch_document_chunks(
        session_ids: List[str],
        module_ids: Optional[List[str]] = None,
        limit: int = 20
    ) -> List[Dict[str, Any]]:
        """
        Fetch document chunks from the legacy documents table.
        session_id column in documents uses text (e.g. '1_1', 'cs-ai-1', etc.)
        module_id column in documents uses integer.
        No aliasing applied — uses the IDs as provided.
        Falls back to module-level docs if session-level returns nothing.
        """
        all_docs: List[Dict] = []
        seen_ids: set = set()

        # Try session-level first
        if session_ids:
            try:
                rows = execute_query("""
                    SELECT
                        id::text        AS id,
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
                """, (session_ids, limit))
                for r in (rows or []):
                    rid = r.get("id")
                    if rid and rid not in seen_ids:
                        seen_ids.add(rid)
                        all_docs.append(r)
            except Exception as e:
                logger.debug("[ContentFetcher] fetch_document_chunks session query: %s", e)

        # Also try CRM external IDs if we have numeric-looking session IDs
        if session_ids and len(all_docs) < limit:
            crm_variants = []
            for sid in session_ids:
                s = str(sid).strip()
                # If it's a UUID, the DB session's crm_id might be cs-ai-1 etc — look up
                sess = CurriculumResolver.get_session(s)
                if sess and sess.get("crm_id"):
                    crm_variants.append(sess["crm_id"])
            if crm_variants:
                try:
                    rows = execute_query("""
                        SELECT id::text AS id, diploma_id, module_id::text AS module_id,
                               session_id, source_file, file_type, content_type, content, metadata
                        FROM documents
                        WHERE session_id = ANY(%s)
                          AND content IS NOT NULL AND status = 'indexed'
                        ORDER BY created_at DESC LIMIT %s;
                    """, (crm_variants, limit))
                    for r in (rows or []):
                        rid = r.get("id")
                        if rid and rid not in seen_ids:
                            seen_ids.add(rid)
                            all_docs.append(r)
                except Exception as e:
                    logger.debug("[ContentFetcher] fetch_document_chunks crm variant: %s", e)

        # Module-level fallback (integer module_id in documents)
        if not all_docs and module_ids:
            int_ids = []
            for mid in module_ids:
                s = str(mid).strip()
                try:
                    int_ids.append(int(s))
                except ValueError:
                    import re
                    # If it's a UUID, look up the course name to extract numeric module number
                    if len(s) == 36 and s.count("-") == 4:
                        course = CurriculumResolver.get_course(s)
                        if course and course.get("name"):
                            digits = re.findall(r'\d+', course["name"])
                            if digits:
                                int_ids.append(int(digits[0]))
                    else:
                        digits = re.findall(r'\d+', s)
                        if digits:
                            int_ids.append(int(digits[0]))
            if int_ids:
                try:
                    rows = execute_query("""
                        SELECT id::text AS id, diploma_id, module_id::text AS module_id,
                               session_id, source_file, file_type, content_type, content, metadata
                        FROM documents
                        WHERE module_id = ANY(%s::int[])
                          AND content IS NOT NULL AND status = 'indexed'
                        ORDER BY created_at DESC LIMIT %s;
                    """, (int_ids, limit))
                    for r in (rows or []):
                        rid = r.get("id")
                        if rid and rid not in seen_ids:
                            seen_ids.add(rid)
                            all_docs.append(r)
                except Exception as e:
                    logger.debug("[ContentFetcher] fetch_document_chunks module fallback: %s", e)

        return all_docs

    # ── Assessment embeddings ─────────────────────────────────────────────────

    @staticmethod
    def fetch_assessment_embeddings(assessment_ids: List[str], limit: int = 20) -> List[Dict]:
        if not assessment_ids:
            return []
        try:
            rows = execute_query("""
                SELECT id::text AS id, assessment_id, assessment_type,
                       module_id, session_id, content_chunk, metadata
                FROM assessment_embeddings
                WHERE assessment_id = ANY(%s)
                LIMIT %s;
            """, (assessment_ids, limit))
            return rows or []
        except Exception as e:
            logger.debug("[ContentFetcher] fetch_assessment_embeddings: %s", e)
            return []

    # ── Assessments & Assignments ─────────────────────────────────────────────

    @staticmethod
    def fetch_assessments(assessment_ids: List[str]) -> List[Dict]:
        if not assessment_ids:
            return []
        try:
            rows = execute_query("""
                SELECT id::text AS id, title, type, status, due_at
                FROM assessments
                WHERE id::text = ANY(%s);
            """, (assessment_ids,))
            return rows or []
        except Exception as e:
            logger.debug("[ContentFetcher] fetch_assessments: %s", e)
            return []

    @staticmethod
    def fetch_assignments(assignment_ids: List[str]) -> List[Dict]:
        if not assignment_ids:
            return []
        try:
            rows = execute_query("""
                SELECT id::text AS id, title, description, due_at, status
                FROM assignments
                WHERE id::text = ANY(%s);
            """, (assignment_ids,))
            return rows or []
        except Exception as e:
            logger.debug("[ContentFetcher] fetch_assignments: %s", e)
            return []

    # ── Exam Template ─────────────────────────────────────────────────────────

    @staticmethod
    def fetch_exam_template(assessment_id: str) -> Optional[Dict[str, Any]]:
        """Backward-compatible alias for fetch_assessment_template."""
        return ContentFetcher.fetch_assessment_template(assessment_id)

    @staticmethod
    def fetch_assessment_template(assessment_id: str) -> Optional[Dict[str, Any]]:
        """
        Fetch an assessment's blueprint from assessment_blueprints,
        assessment_blueprint_rows, and assessment_blueprint_type_counts.
        """
        if not assessment_id:
            return None
        return CurriculumResolver.get_assessment_blueprint(assessment_id)

    # ── Questions (from questions table, linked by topic) ─────────────────────

    @staticmethod
    def fetch_questions_from_db(
        session_ids: Optional[List[str]] = None,
        course_ids: Optional[List[str]] = None,
        limit: int = 50
    ) -> List[Dict[str, Any]]:
        """
        Fetch approved questions from questions table.
        Links via session_topics → topics → questions.topic_id.
        Falls back to all approved questions if no topic mapping found.
        """
        topic_ids: List[str] = []

        # Try to find topics via session_topics bridge
        if session_ids:
            for sid in session_ids:
                if not sid:
                    continue
                rows = execute_query("""
                    SELECT t.id::text AS id
                    FROM session_topics st
                    JOIN topics t ON t.id = st.topic_id
                    JOIN course_sessions cs ON cs.id = st.course_session_id
                    WHERE cs.id::text = %s OR cs.crm_external_id = %s;
                """, (sid, sid))
                for r in (rows or []):
                    if r["id"] not in topic_ids:
                        topic_ids.append(r["id"])

        if topic_ids:
            uid_str = "{" + ",".join(topic_ids) + "}"
            try:
                rows = execute_query("""
                    SELECT
                        q.id::text       AS id,
                        q.content,
                        q.type,
                        q.difficulty,
                        q.options,
                        q.correct_answer,
                        q.explanation,
                        q.topic_id::text AS topic_id,
                        t.name           AS topic_name
                    FROM questions q
                    LEFT JOIN topics t ON t.id = q.topic_id
                    WHERE q.status IN ('approved', 'published')
                      AND q.content IS NOT NULL
                      AND q.topic_id = ANY(%s::uuid[])
                    ORDER BY q.created_at DESC
                    LIMIT %s;
                """, (uid_str, limit))
                return rows or []
            except Exception as e:
                logger.debug("[ContentFetcher] fetch_questions_from_db topic filter: %s", e)

        # Fallback: all approved questions
        try:
            rows = execute_query("""
                SELECT
                    q.id::text       AS id,
                    q.content,
                    q.type,
                    q.difficulty,
                    q.options,
                    q.correct_answer,
                    q.explanation,
                    q.topic_id::text AS topic_id,
                    t.name           AS topic_name
                FROM questions q
                LEFT JOIN topics t ON t.id = q.topic_id
                WHERE q.status IN ('approved', 'published')
                  AND q.content IS NOT NULL
                ORDER BY q.created_at DESC
                LIMIT %s;
            """, (limit,))
            return rows or []
        except Exception as e:
            logger.debug("[ContentFetcher] fetch_questions_from_db all fallback: %s", e)
            return []

    # ── All available modules (curriculum catalog) ────────────────────────────

    @staticmethod
    def fetch_all_available_modules() -> List[Dict[str, Any]]:
        """
        Returns all modules from `modules` table (or fallback `courses`).
        Source: 100% PostgreSQL. Zero static data.
        """
        return CurriculumResolver.get_all_modules()

    @staticmethod
    def fetch_all_available_sessions() -> List[Dict[str, Any]]:
        """
        Returns all active sessions from `sessions_chatbot` table (or fallback `course_sessions`).
        Source: 100% PostgreSQL. Zero static data.
        """
        return CurriculumResolver.get_all_sessions()

    @staticmethod
    def fetch_all_available_assessments() -> List[Dict[str, Any]]:
        """Returns all assessments (published + draft) from assessments table."""
        try:
            rows = execute_query("""
                SELECT id::text AS id, title, type, status, due_at, duration_minutes
                FROM assessments
                ORDER BY created_at DESC;
            """)
            return rows or []
        except Exception as e:
            logger.error("[ContentFetcher] fetch_all_available_assessments: %s", e)
            return []

    # ── Aggregate fetch for Smart Group ──────────────────────────────────────

    @staticmethod
    def fetch_all_for_smart_group(
        assessment_type: str,
        assessment_id: Optional[str],
        course_ids: List[str],
        session_ids: List[str]
    ) -> Dict[str, Any]:
        """
        Fetches all content needed for Smart Group practice exam generation.
        Returns structured dict with courses, sessions, materials, questions.
        """
        # Resolve courses
        courses = ContentFetcher.fetch_courses(course_ids)

        # Resolve sessions
        sessions = ContentFetcher.fetch_sessions(session_ids)

        # Primary: materials from main LMS
        materials = ContentFetcher.fetch_materials_for_sessions(session_ids, limit_per_session=10)

        # Secondary: legacy documents
        docs = ContentFetcher.fetch_document_chunks(session_ids, course_ids, limit=20)

        # Assessment embeddings
        assessment_embeds = []
        if assessment_id:
            assessment_embeds = ContentFetcher.fetch_assessment_embeddings([assessment_id])

        # Approved questions
        questions = ContentFetcher.fetch_questions_from_db(session_ids, course_ids, limit=30)

        # Dictionaries for fast lookup by ID or CRM ID
        topics_dict: Dict[str, Any] = dict(courses)
        sessions_dict: Dict[str, Any] = dict(sessions)

        counts = {
            "materials": len(materials),
            "documents": len(docs),
            "assessment_embeddings": len(assessment_embeds),
            "questions": len(questions)
        }

        return {
            "topics":                topics_dict,
            "courses":               list(courses.values()),
            "sessions":              sessions_dict,
            "session_list":          list(sessions.values()),
            "materials":             materials,
            "documents":             docs,
            "assessment_embeddings": assessment_embeds,
            "questions":             questions,
            "counts":                counts,
            "total_content_chunks":  len(materials) + len(docs),
            "total_questions_in_db": len(questions),
        }

    # ── Aggregate fetch for Daily Plan ────────────────────────────────────────

    @staticmethod
    def fetch_all_for_daily_plan(
        course_ids: List[str],
        session_ids: List[str],
        source_exam_ids: Optional[List[str]] = None,
        source_assignment_ids: Optional[List[str]] = None,
        module_ids: Optional[List[str]] = None
    ) -> Dict[str, Any]:
        """
        Fetches all content needed for Daily Plan generation.
        Returns structured dict with courses, sessions, materials, questions.
        Supports module_ids alias for backward compatibility.
        """
        effective_course_ids = list(course_ids or [])
        if module_ids:
            for mid in module_ids:
                if mid and mid not in effective_course_ids:
                    effective_course_ids.append(mid)

        courses  = ContentFetcher.fetch_courses(effective_course_ids)
        sessions = ContentFetcher.fetch_sessions(session_ids)

        materials = ContentFetcher.fetch_materials_for_sessions(session_ids, limit_per_session=15)
        docs      = ContentFetcher.fetch_document_chunks(session_ids, effective_course_ids, limit=20)

        assessments_list = ContentFetcher.fetch_assessments(source_exam_ids or [])
        assignments_list = ContentFetcher.fetch_assignments(source_assignment_ids or [])
        questions        = ContentFetcher.fetch_questions_from_db(session_ids, effective_course_ids, limit=50)

        assessments_dict = {str(a["id"]): a for a in assessments_list}
        assignments_dict = {str(a["id"]): a for a in assignments_list}

        topics_dict: Dict[str, Any] = dict(courses)
        sessions_dict: Dict[str, Any] = dict(sessions)

        counts = {
            "materials": len(materials),
            "documents": len(docs),
            "assessments": len(assessments_list),
            "assignments": len(assignments_list),
            "questions": len(questions)
        }

        return {
            "topics":                topics_dict,
            "courses":               list(courses.values()),
            "sessions":              sessions_dict,
            "session_list":          list(sessions.values()),
            "materials":             materials,
            "documents":             docs,
            "assessments":           assessments_dict,
            "assessment_list":       assessments_list,
            "assignments":           assignments_dict,
            "assignment_list":       assignments_list,
            "assessment_embeddings": [],
            "questions":             questions,
            "counts":                counts,
            "total_content_chunks":  len(materials) + len(docs),
            "total_questions_in_db": len(questions),
        }

    @staticmethod
    def get_curriculum_catalog() -> Dict[str, Any]:
        """Delegates to CurriculumResolver for single-source-of-truth curriculum catalog."""
        return CurriculumResolver.get_curriculum_catalog()
