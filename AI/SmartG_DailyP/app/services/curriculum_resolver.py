"""
CurriculumResolver — Single Source of Truth for All Curriculum Relationships.

Access rules:
  - Modules: from `modules` table (primary) or `courses` table (fallback)
  - Sessions: from `sessions_chatbot` table (primary) or `course_sessions` table (fallback)
  - Documents: from `documents` table (matched by module_id & session_id)
  - Validation: verifies session belongs to module directly via database query
"""
import re
import logging
from typing import List, Dict, Any, Optional

from app.database.connection import execute_query
from app.database.queries import (
    SQL_GET_ASSESSMENT_BLUEPRINT,
    SQL_GET_ASSESSMENT_BLUEPRINT_ROWS,
    SQL_GET_ASSESSMENT_BLUEPRINT_TYPE_COUNTS,
    SQL_GET_MASTERY_GROUP
)

logger = logging.getLogger(__name__)


def _clean_mod_id(val: str) -> str:
    """Extract numeric ID if prefix like 'module_' is present."""
    s = str(val).strip()
    if s.lower().startswith("module_"):
        return s[7:]
    return s


class CurriculumResolver:
    """
    Resolves curriculum entities from PostgreSQL.
    Primary sources:
      - `modules` table for Modules
      - `sessions_chatbot` table for Sessions
      - `documents` table for Document Chunks & RAG context
    """

    # ── Diplomas ──────────────────────────────────────────────────────────────

    @staticmethod
    def get_all_diplomas() -> List[Dict[str, Any]]:
        try:
            rows = execute_query("""
                SELECT
                    id::text        AS id,
                    crm_external_id AS crm_id,
                    code,
                    name,
                    is_active
                FROM diplomas
                WHERE is_active = true
                ORDER BY name ASC;
            """)
            if not rows:
                # Also check distinct diplomas in modules table
                m_rows = execute_query("SELECT DISTINCT diploma_id FROM modules;")
                if m_rows:
                    return [{"id": r["diploma_id"], "code": r["diploma_id"], "name": r["diploma_id"].upper(), "is_active": True} for r in m_rows]
            return rows or []
        except Exception as e:
            logger.error("[CurriculumResolver] get_all_diplomas: %s", e)
            return []

    @staticmethod
    def get_diploma(diploma_id: str) -> Optional[Dict[str, Any]]:
        try:
            rows = execute_query("""
                SELECT id::text AS id, crm_external_id AS crm_id, code, name, is_active
                FROM diplomas
                WHERE id::text = %s OR code = %s OR crm_external_id = %s
                LIMIT 1;
            """, (diploma_id, diploma_id, diploma_id))
            return rows[0] if rows else None
        except Exception as e:
            logger.error("[CurriculumResolver] get_diploma: %s", e)
            return None

    # ── Modules (Primary: `modules` table) ─────────────────────────────────────

    @staticmethod
    def get_all_modules(diploma_id: Optional[str] = None) -> List[Dict[str, Any]]:
        """
        Fetch all curriculum modules from `modules` table.
        Falls back to `courses` table if `modules` is empty.
        """
        try:
            # 1. Primary: modules table
            if diploma_id:
                m_rows = execute_query("""
                    SELECT
                        m.module_id::text AS id,
                        m.module_id,
                        m.module_name     AS name,
                        m.diploma_id,
                        m.key_topics,
                        m.updated_at
                    FROM modules m
                    WHERE m.diploma_id = %s
                    ORDER BY m.module_id ASC;
                """, (diploma_id,))
            else:
                m_rows = execute_query("""
                    SELECT
                        m.module_id::text AS id,
                        m.module_id,
                        m.module_name     AS name,
                        m.diploma_id,
                        m.key_topics,
                        m.updated_at
                    FROM modules m
                    ORDER BY m.module_id ASC;
                """)

            if m_rows:
                return [
                    {
                        "id":           str(r["id"]),
                        "module_id":    r["module_id"],
                        "name":         r["name"],
                        "diploma_id":   r["diploma_id"],
                        "diploma_code": r["diploma_id"],
                        "key_topics":   r.get("key_topics") or [],
                        "source":       "database_table_modules"
                    }
                    for r in m_rows
                ]

            # 2. Fallback: courses table
            c_rows = execute_query("""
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
            """)
            return [
                {
                    "id":           r["id"],
                    "crm_id":       r.get("crm_id", ""),
                    "name":         r["name"],
                    "diploma_id":   r.get("diploma_id"),
                    "diploma_code": r.get("diploma_code", ""),
                    "diploma_name": r.get("diploma_name", ""),
                    "source":       "database_table_courses"
                }
                for r in (c_rows or [])
            ]
        except Exception as e:
            logger.error("[CurriculumResolver] get_all_modules: %s", e)
            return []

    # Alias for backward compatibility
    @staticmethod
    def get_all_courses(diploma_id: Optional[str] = None) -> List[Dict[str, Any]]:
        return CurriculumResolver.get_all_modules(diploma_id)

    @staticmethod
    def get_module(module_id: str) -> Optional[Dict[str, Any]]:
        """
        Fetch a single module by ID or name from `modules` table (or fallback to `courses`).

        Every id below is passed as a string. The columns are compared as
        ::text, so an int parameter makes Postgres look for a `text = smallint`
        operator that does not exist, and the lookup raises instead of simply
        finding nothing.
        """
        clean_id = _clean_mod_id(module_id)
        try:
            # 1. Primary: modules table
            m_rows = execute_query("""
                SELECT
                    m.module_id::text AS id,
                    m.module_id,
                    m.module_name     AS name,
                    m.diploma_id,
                    m.key_topics,
                    m.updated_at
                FROM modules m
                WHERE m.module_id::text = %s
                   OR m.module_id::text = %s
                   OR m.module_name ILIKE %s
                LIMIT 1;
            """, (str(module_id), str(clean_id), f"%{module_id}%"))
            if m_rows:
                r = m_rows[0]
                return {
                    "id":           str(r["id"]),
                    "module_id":    r["module_id"],
                    "name":         r["name"],
                    "diploma_id":   r["diploma_id"],
                    "diploma_code": r["diploma_id"],
                    "key_topics":   r.get("key_topics") or [],
                    "source":       "database_table_modules"
                }

            # 2. Fallback: courses table
            c_rows = execute_query("""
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
                WHERE c.id::text = %s OR c.crm_external_id = %s OR c.name ILIKE %s
                LIMIT 1;
            """, (str(module_id), str(module_id), f"%{module_id}%"))
            if c_rows:
                r = c_rows[0]
                return {
                    "id":           r["id"],
                    "crm_id":       r.get("crm_id", ""),
                    "name":         r["name"],
                    "diploma_id":   r.get("diploma_id"),
                    "diploma_code": r.get("diploma_code", ""),
                    "diploma_name": r.get("diploma_name", ""),
                    "source":       "database_table_courses"
                }
            return None
        except Exception as e:
            logger.error("[CurriculumResolver] get_module: %s", e)
            return None

    # Alias for backward compatibility
    @staticmethod
    def get_course(course_id: str) -> Optional[Dict[str, Any]]:
        return CurriculumResolver.get_module(course_id)

    # ── Sessions (Primary: `sessions_chatbot` table) ──────────────────────────

    @staticmethod
    def get_all_sessions() -> List[Dict[str, Any]]:
        """
        Fetch all sessions from `sessions_chatbot` table (or fallback to `course_sessions`).
        """
        try:
            # 1. Primary: sessions_chatbot table
            s_rows = execute_query("""
                SELECT
                    s.session_id      AS id,
                    s.session_name    AS name,
                    s.module_id::text AS module_id,
                    s.diploma_id,
                    s.updated_at
                FROM sessions_chatbot s
                ORDER BY s.module_id ASC, s.session_id ASC;
            """)
            if s_rows:
                return [
                    {
                        "id":           r["id"],
                        "session_id":   r["id"],
                        "name":         r["name"],
                        "display_name": f"{r['name']} ({r['id']})",
                        "module_id":    r["module_id"],
                        "diploma_id":   r["diploma_id"],
                        "source":       "database_table_sessions_chatbot"
                    }
                    for r in s_rows
                ]

            # 2. Fallback: course_sessions table
            cs_rows = execute_query("""
                SELECT
                    cs.id::text           AS id,
                    cs.crm_external_id    AS crm_id,
                    cs.sequence,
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
            """)
            return [
                {
                    **r,
                    "session_id":   r.get("crm_id") or r["id"],
                    "display_name": f"{r.get('course_name', 'Course')} — Session {r.get('sequence', '?')}",
                    "source":       "database_table_course_sessions"
                }
                for r in (cs_rows or [])
            ]
        except Exception as e:
            logger.error("[CurriculumResolver] get_all_sessions: %s", e)
            return []

    @staticmethod
    def get_sessions_for_module(module_id: str) -> List[Dict[str, Any]]:
        """
        Fetch all sessions for a given module from `sessions_chatbot` table.
        Uses sessions_chatbot.module_id = modules.module_id.
        """
        clean_id = _clean_mod_id(module_id)
        try:
            # 1. Primary: sessions_chatbot table
            s_rows = execute_query("""
                SELECT
                    s.session_id      AS id,
                    s.session_name    AS name,
                    s.module_id::text AS module_id,
                    s.diploma_id,
                    s.updated_at
                FROM sessions_chatbot s
                WHERE s.module_id::text = %s
                   OR s.module_id::text = %s
                ORDER BY s.session_id ASC;
            """, (str(module_id), str(clean_id)))
            if s_rows:
                return [
                    {
                        "id":           r["id"],
                        "session_id":   r["id"],
                        "name":         r["name"],
                        "display_name": f"{r['name']} ({r['id']})",
                        "module_id":    r["module_id"],
                        "diploma_id":   r["diploma_id"],
                        "source":       "database_table_sessions_chatbot"
                    }
                    for r in s_rows
                ]

            # 2. Fallback: course_sessions table
            cs_rows = execute_query("""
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
            """, (str(module_id), str(module_id)))
            return [
                {
                    **r,
                    "session_id":   r.get("crm_id") or r["id"],
                    "display_name": f"{r.get('course_name', 'Course')} — Session {r.get('sequence', '?')}",
                    "source":       "database_table_course_sessions"
                }
                for r in (cs_rows or [])
            ]
        except Exception as e:
            logger.error("[CurriculumResolver] get_sessions_for_module: %s", e)
            return []

    # Alias for backward compatibility
    @staticmethod
    def get_sessions_for_course(course_id: str) -> List[Dict[str, Any]]:
        return CurriculumResolver.get_sessions_for_module(course_id)

    @staticmethod
    def get_session(session_id: str) -> Optional[Dict[str, Any]]:
        """
        Fetch a single session by session_id from `sessions_chatbot` table.
        """
        try:
            # 1. Primary: sessions_chatbot table
            s_rows = execute_query("""
                SELECT
                    s.session_id      AS id,
                    s.session_name    AS name,
                    s.module_id::text AS module_id,
                    s.diploma_id,
                    s.updated_at
                FROM sessions_chatbot s
                WHERE s.session_id = %s
                   OR s.session_name ILIKE %s
                LIMIT 1;
            """, (session_id, f"%{session_id}%"))
            if s_rows:
                r = s_rows[0]
                return {
                    "id":           r["id"],
                    "session_id":   r["id"],
                    "name":         r["name"],
                    "display_name": f"{r['name']} ({r['id']})",
                    "module_id":    r["module_id"],
                    "diploma_id":   r["diploma_id"],
                    "source":       "database_table_sessions_chatbot"
                }

            # 2. Fallback: course_sessions table
            cs_rows = execute_query("""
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
            """, (session_id, session_id))
            if cs_rows:
                r = cs_rows[0]
                return {
                    **r,
                    "session_id":   r.get("crm_id") or r["id"],
                    "display_name": f"{r.get('course_name', 'Course')} — Session {r.get('sequence', '?')}",
                    "source":       "database_table_course_sessions"
                }
            return None
        except Exception as e:
            logger.error("[CurriculumResolver] get_session: %s", e)
            return None

    @staticmethod
    def validate_session_belongs_to_module(module_id: str, session_id: str) -> bool:
        """
        Validates whether session belongs to module via database check:
        Primary check: `sessions_chatbot WHERE session_id = %s AND module_id::text = %s`
        Fallback check: `course_sessions JOIN courses`
        """
        clean_id = _clean_mod_id(module_id)
        try:
            # 1. Primary: sessions_chatbot
            rows = execute_query("""
                SELECT 1
                FROM sessions_chatbot s
                WHERE s.session_id = %s
                  AND (s.module_id::text = %s OR s.module_id::text = %s)
                LIMIT 1;
            """, (str(session_id), str(module_id), str(clean_id)))
            if rows:
                return True

            # 2. Bridge check: course_sessions.chatbot_session_id mapping to sessions_chatbot
            cs_cb_rows = execute_query("""
                SELECT 1
                FROM course_sessions cs
                JOIN sessions_chatbot s ON s.session_id = cs.chatbot_session_id
                WHERE (cs.id::text = %s OR cs.crm_external_id = %s)
                  AND (s.module_id::text = %s OR s.module_id::text = %s)
                LIMIT 1;
            """, (str(session_id), str(session_id), str(module_id), str(clean_id)))
            if cs_cb_rows:
                return True

            # 3. Fallback: course_sessions
            c_rows = execute_query("""
                SELECT 1
                FROM course_sessions cs
                JOIN courses c ON c.id = cs.course_id
                WHERE (cs.id::text = %s OR cs.crm_external_id = %s)
                  AND (c.id::text = %s OR c.crm_external_id = %s)
                LIMIT 1;
            """, (str(session_id), str(session_id), str(module_id), str(module_id)))
            return bool(c_rows)
        except Exception as e:
            logger.error("[CurriculumResolver] validate_session_belongs_to_module: %s", e)
            return False

    # Alias for backward compatibility
    @staticmethod
    def validate_session_belongs_to_course(course_id: str, session_id: str) -> bool:
        return CurriculumResolver.validate_session_belongs_to_module(course_id, session_id)

    @staticmethod
    def get_module_with_sessions(module_id: str) -> Optional[Dict[str, Any]]:
        mod = CurriculumResolver.get_module(module_id)
        if not mod:
            return None
        sessions = CurriculumResolver.get_sessions_for_module(module_id)
        return {**mod, "sessions": sessions}

    # ── Topics (Fine-grained mastery) ─────────────────────────────────────────

    @staticmethod
    def get_all_topics(diploma_node_id: Optional[str] = None) -> List[Dict[str, Any]]:
        try:
            if diploma_node_id:
                rows = execute_query("""
                    SELECT
                        id::text              AS id,
                        name, code, description, is_active, kind, status,
                        display_order,
                        parent_topic_id::text AS parent_topic_id,
                        diploma_node_id::text AS diploma_node_id
                    FROM topics
                    WHERE is_active = true AND diploma_node_id::text = %s
                    ORDER BY display_order ASC NULLS LAST, name ASC;
                """, (diploma_node_id,))
            else:
                rows = execute_query("""
                    SELECT
                        id::text              AS id,
                        name, code, description, is_active, kind, status,
                        display_order,
                        parent_topic_id::text AS parent_topic_id,
                        diploma_node_id::text AS diploma_node_id
                    FROM topics
                    WHERE is_active = true
                    ORDER BY display_order ASC NULLS LAST, name ASC;
                """)
            return rows or []
        except Exception as e:
            logger.error("[CurriculumResolver] get_all_topics: %s", e)
            return []

    # ── Student & Mastery ─────────────────────────────────────────────────────

    @staticmethod
    def get_student(student_id: str) -> Optional[Dict[str, Any]]:
        try:
            rows = execute_query("""
                SELECT
                    id::text AS id,
                    full_name, status,
                    available_minutes_per_day,
                    available_study_days
                FROM students
                WHERE id::text = %s LIMIT 1;
            """, (student_id,))
            return rows[0] if rows else None
        except Exception as e:
            logger.error("[CurriculumResolver] get_student: %s", e)
            return None

    @staticmethod
    def get_student_mastery_scores(student_id: str) -> List[Dict[str, Any]]:
        try:
            rows = execute_query("""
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
            """, (student_id,))
            return rows or []
        except Exception as e:
            logger.error("[CurriculumResolver] get_student_mastery_scores: %s", e)
            return []

    # ── Assessments ───────────────────────────────────────────────────────────

    @staticmethod
    def get_assessment(assessment_id: str) -> Optional[Dict[str, Any]]:
        try:
            rows = execute_query("""
                SELECT
                    id::text AS id, title, type, status,
                    due_at, duration_minutes,
                    blueprint_id::text AS blueprint_id
                FROM assessments
                WHERE id::text = %s LIMIT 1;
            """, (assessment_id,))
            return rows[0] if rows else None
        except Exception as e:
            logger.error("[CurriculumResolver] get_assessment: %s", e)
            return None

    @staticmethod
    def get_assessment_blueprint(assessment_id: str) -> Optional[Dict[str, Any]]:
        """
        Fetch blueprint specification using:
          - assessment_blueprints (master blueprint metadata)
          - assessment_blueprint_type_counts (breakdown by question type)
          - assessment_blueprint_rows (breakdown by difficulty per topic/session)
        """
        try:
            if not assessment_id:
                return None

            bp_rows = execute_query(
                SQL_GET_ASSESSMENT_BLUEPRINT,
                (assessment_id, assessment_id, assessment_id, assessment_id)
            )
            if not bp_rows:
                # Check Laravel primary tables: blueprints, blueprint_topic_rules, blueprint_difficulty_rules, blueprint_type_rules
                lar_bp = execute_query("""
                    SELECT 
                        b.id::text AS blueprint_id,
                        b.name AS blueprint_name,
                        b.total_marks,
                        a.id::text AS assessment_id,
                        a.title AS assessment_title,
                        a.type AS assessment_type
                    FROM blueprints b
                    LEFT JOIN assessments a ON a.blueprint_id = b.id
                    WHERE b.id::text = %s OR a.id::text = %s
                    LIMIT 1;
                """, (assessment_id, assessment_id))
                if lar_bp:
                    bp_data = lar_bp[0]
                    b_id = bp_data["blueprint_id"]
                    type_r = execute_query("SELECT question_type, question_count FROM blueprint_type_rules WHERE blueprint_id::text = %s;", (b_id,)) or []
                    diff_r = execute_query("SELECT difficulty, question_count FROM blueprint_difficulty_rules WHERE blueprint_id::text = %s;", (b_id,)) or []
                    topic_r = execute_query("SELECT topic_id::text, weight, question_count FROM blueprint_topic_rules WHERE blueprint_id::text = %s;", (b_id,)) or []

                    type_counts = {}
                    mcq_count = 0
                    coding_count = 0
                    for r in type_r:
                        qt = str(r.get("question_type") or "").strip().lower()
                        cnt = int(r.get("question_count", 0))
                        type_counts[qt] = cnt
                        if qt in ("code", "coding"):
                            coding_count += cnt
                        else:
                            mcq_count += cnt

                    diff_counts = {"easy": 0, "medium": 0, "hard": 0}
                    for r in diff_r:
                        df = str(r.get("difficulty") or "medium").strip().lower()
                        if df == "normal":
                            df = "medium"
                        diff_counts[df] = int(r.get("question_count", 0))

                    total_q = sum(type_counts.values()) or sum(diff_counts.values()) or sum(int(r.get("question_count", 0)) for r in topic_r) or 10
                    if mcq_count == 0 and coding_count == 0:
                        mcq_count = total_q

                    return {
                        "source_assessment_id": bp_data.get("assessment_id") or assessment_id,
                        "blueprint_id": b_id,
                        "template_title": bp_data.get("assessment_title") or bp_data.get("blueprint_name") or f"Blueprint {b_id}",
                        "assessment_type": bp_data.get("assessment_type") or "exam",
                        "total_marks": float(bp_data.get("total_marks") or 20),
                        "total_questions": total_q,
                        "mcq_count": mcq_count,
                        "coding_count": coding_count,
                        "easy_count": diff_counts["easy"],
                        "medium_count": diff_counts["medium"],
                        "hard_count": diff_counts["hard"],
                        "type_breakdown": type_counts,
                        "difficulty_breakdown": diff_counts,
                        "rows": topic_r
                    }
                return None

            bp = bp_rows[0]
            blueprint_id = bp["blueprint_id"]

            type_rows = execute_query(SQL_GET_ASSESSMENT_BLUEPRINT_TYPE_COUNTS, (blueprint_id,))
            row_items = execute_query(SQL_GET_ASSESSMENT_BLUEPRINT_ROWS, (blueprint_id,))

            type_counts: Dict[str, int] = {}
            mcq_count = 0
            coding_count = 0
            total_type_q = 0

            for r in (type_rows or []):
                qt = (r.get("question_type") or "").strip().lower()
                cnt = int(r.get("item_count", 0))
                if qt:
                    type_counts[qt] = cnt
                    total_type_q += cnt
                    if qt in ("single_choice", "multiple_response", "true_false", "mcq"):
                        mcq_count += cnt
                    elif qt in ("code", "coding"):
                        coding_count += cnt
                    else:
                        mcq_count += cnt

            easy_count = sum(int(r.get("easy_count", 0)) for r in (row_items or []))
            med_count = sum(int(r.get("medium_count", 0)) for r in (row_items or []))
            hard_count = sum(int(r.get("hard_count", 0)) for r in (row_items or []))
            total_diff_q = easy_count + med_count + hard_count

            total_q = total_type_q or total_diff_q or 5
            if mcq_count == 0 and coding_count == 0:
                mcq_count = total_q

            diff_breakdown = {
                "easy": easy_count,
                "medium": med_count,
                "hard": hard_count,
            }

            return {
                "source_assessment_id":  bp.get("assessment_id") or assessment_id,
                "blueprint_id":          blueprint_id,
                "template_title":        bp.get("assessment_title") or f"Assessment {assessment_id}",
                "assessment_type":       bp.get("assessment_type") or "exam",
                "total_marks":           float(bp.get("total_marks") or 0),
                "total_questions":       total_q,
                "mcq_count":             mcq_count,
                "coding_count":          coding_count,
                "easy_count":            easy_count,
                "medium_count":          med_count,
                "hard_count":            hard_count,
                "type_breakdown":        type_counts,
                "difficulty_breakdown":  diff_breakdown,
                "rows":                  row_items or []
            }
        except Exception as e:
            logger.error("[CurriculumResolver] get_assessment_blueprint: %s", e)
            return None

    @staticmethod
    def get_all_assessment_blueprints() -> List[Dict[str, Any]]:
        """List all assessments having blueprints in assessment_blueprints."""
        try:
            rows = execute_query("""
                SELECT 
                    ab.id::text AS blueprint_id,
                    ab.assessment_id::text AS assessment_id,
                    COALESCE(ab.total_marks::float, 0.0) AS total_marks,
                    a.title AS assessment_title,
                    a.type AS assessment_type
                FROM assessment_blueprints ab
                LEFT JOIN assessments a ON a.id = ab.assessment_id
                ORDER BY a.title ASC;
            """)
            return rows or []
        except Exception as e:
            logger.error("[CurriculumResolver] get_all_assessment_blueprints: %s", e)
            return []

    # ── Mastery Groups ────────────────────────────────────────────────────────

    @staticmethod
    def get_mastery_group(group_id: str) -> Optional[Dict[str, Any]]:
        try:
            rows = execute_query(SQL_GET_MASTERY_GROUP, (str(group_id),))
            return rows[0] if rows else None
        except Exception as e:
            logger.error("[CurriculumResolver] get_mastery_group: %s", e)
            return None

    # ── Full Catalog ──────────────────────────────────────────────────────────

    @classmethod
    def get_curriculum_catalog(cls) -> Dict[str, Any]:
        """
        Full catalog: modules from `modules` table and sessions from `sessions_chatbot` table.
        """
        from app.database.connection import is_db_available
        db_ok    = is_db_available()
        diplomas = cls.get_all_diplomas()
        modules  = cls.get_all_modules()

        modules_with_sessions = []
        all_sessions = []
        for mod in modules:
            sessions = cls.get_sessions_for_module(mod["id"])
            modules_with_sessions.append({
                **mod,
                "sessions":      sessions,
                "session_count": len(sessions)
            })
            for s in sessions:
                all_sessions.append(s)

        return {
            "status":             "success",
            "database_connected": db_ok,
            "source_description": "PostgreSQL (modules table -> sessions_chatbot table)",
            "total_diplomas":     len(diplomas),
            "total_modules":      len(modules),
            "total_courses":      len(modules),
            "total_sessions":     len(all_sessions),
            "diplomas":           diplomas,
            "modules":            modules_with_sessions,
            "courses":            modules_with_sessions,
            "sessions":           all_sessions,
        }
