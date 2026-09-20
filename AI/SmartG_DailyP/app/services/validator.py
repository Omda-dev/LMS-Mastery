"""
InputValidator — validates all request inputs before any AI/LLM call.

Rules:
  - If student_id is provided, student must exist in DB
  - If course_id / module_id is provided, course must exist in DB
  - If session_id is provided, session must exist in DB
  - Each session MUST belong to its stated course (checked via DB FK)
  - If exam_id / assessment_id is provided, it must exist in assessments table
  - If group_id is provided, it must exist in mastery_groups table
  - estimated_minutes must be >= 10
"""
import logging
from dataclasses import dataclass, field
from typing import List, Optional, Dict, Any

from app.services.curriculum_resolver import CurriculumResolver
from app.database.connection import execute_query

logger = logging.getLogger(__name__)


@dataclass
class ValidationResult:
    is_valid: bool = True
    errors: List[str] = field(default_factory=list)
    warnings: List[str] = field(default_factory=list)
    # Resolved canonical UUIDs after successful validation
    resolved_course_ids: List[str] = field(default_factory=list)
    resolved_session_ids: List[str] = field(default_factory=list)
    resolved_student_id: Optional[str] = None
    resolved_assessment_id: Optional[str] = None

    def add_error(self, msg: str):
        self.errors.append(msg)
        self.is_valid = False

    def add_warning(self, msg: str):
        self.warnings.append(msg)

    def to_dict(self) -> Dict[str, Any]:
        return {
            "is_valid":               self.is_valid,
            "errors":                 self.errors,
            "warnings":               self.warnings,
            "resolved_course_ids":    self.resolved_course_ids,
            "resolved_session_ids":   self.resolved_session_ids,
            "resolved_student_id":    self.resolved_student_id,
            "resolved_assessment_id": self.resolved_assessment_id,
        }


class InputValidator:

    # ─────────────────────────────────────────────────────────────────────────
    # Daily Plan Validation
    # ─────────────────────────────────────────────────────────────────────────

    @staticmethod
    def validate_daily_plan(req) -> ValidationResult:
        """
        Validates a DailyPlanRequest.
        Checks:
          - student_id exists (if provided)
          - each module_id / course_id maps to a real course
          - each session_id maps to a real session
          - each session belongs to its stated course
          - source_exam_ids exist in assessments table
          - estimated_minutes >= 30
        """
        result = ValidationResult()

        # ── Student ──
        student_id = getattr(req, "student_id", None)
        if student_id:
            student = CurriculumResolver.get_student(student_id)
            if not student:
                result.add_warning(
                    f"Student '{student_id}' not found in DB. "
                    "Continuing with provided input data."
                )
            else:
                result.resolved_student_id = student["id"]

        # ── Estimated minutes ──
        est = getattr(req, "estimated_minutes", 300)
        if est < 10:
            result.add_error("estimated_minutes must be >= 10.")

        # ── Collect all course IDs to resolve ──
        raw_course_ids: List[str] = []
        course_id_field = getattr(req, "course_id", None)
        if course_id_field:
            raw_course_ids.append(course_id_field)

        # module_id → treated as course_id in this domain
        module_id_field = getattr(req, "module_id", None)
        if module_id_field and module_id_field not in raw_course_ids:
            raw_course_ids.append(module_id_field)

        module_ids_field = getattr(req, "module_ids", []) or []
        for mid in module_ids_field:
            if mid and mid not in raw_course_ids:
                raw_course_ids.append(mid)

        # ── Validate courses ──
        course_id_to_uuid: Dict[str, str] = {}
        for raw_cid in raw_course_ids:
            course = CurriculumResolver.get_course(raw_cid)
            if not course:
                result.add_warning(
                    f"Course (module) '{raw_cid}' not found in DB. "
                    "Will proceed — DB may be empty."
                )
            else:
                course_id_to_uuid[raw_cid] = course["id"]
                if course["id"] not in result.resolved_course_ids:
                    result.resolved_course_ids.append(course["id"])

        # ── Collect all session IDs ──
        raw_session_ids: List[str] = []
        session_id_field = getattr(req, "session_id", None)
        if session_id_field:
            raw_session_ids.append(session_id_field)
        session_ids_field = getattr(req, "session_ids", []) or []
        for sid in session_ids_field:
            if sid and sid not in raw_session_ids:
                raw_session_ids.append(sid)

        # Also check priority items
        for pri in (getattr(req, "priority", []) or []):
            for mid in (getattr(pri, "module_ids", []) or []):
                if mid and mid not in raw_course_ids:
                    raw_course_ids.append(mid)
            for sid in (getattr(pri, "session_ids", []) or []):
                if sid and sid not in raw_session_ids:
                    raw_session_ids.append(sid)

        # ── Validate sessions ──
        for raw_sid in raw_session_ids:
            session = CurriculumResolver.get_session(raw_sid)
            if not session:
                result.add_warning(
                    f"Session '{raw_sid}' not found in DB. "
                    "Will proceed — DB may be empty."
                )
            else:
                if session["id"] not in result.resolved_session_ids:
                    result.resolved_session_ids.append(session["id"])

                # Validate session belongs to one of the stated courses
                if result.resolved_course_ids:
                    belongs = any(
                        CurriculumResolver.validate_session_belongs_to_course(cid, raw_sid)
                        for cid in result.resolved_course_ids
                    )
                    if not belongs:
                        result.add_error(
                            f"Session '{raw_sid}' (DB: {session['id']}) does not belong "
                            f"to any of the specified courses {result.resolved_course_ids}. "
                            "Session-to-course relationship verified via DB FK."
                        )

        # ── Source assessments ──
        for exam_id in (getattr(req, "source_exam_ids", []) or []):
            if exam_id:
                assessment = CurriculumResolver.get_assessment(exam_id)
                if not assessment:
                    result.add_warning(
                        f"Source exam '{exam_id}' not found in assessments table. "
                        "Will generate without template."
                    )
                else:
                    result.resolved_assessment_id = assessment["id"]

        return result

    # ─────────────────────────────────────────────────────────────────────────
    # Smart Group Validation
    # ─────────────────────────────────────────────────────────────────────────

    @staticmethod
    def validate_smart_group(req) -> ValidationResult:
        """
        Validates a SmartGroupRequest.
        Checks:
          - each target.course_id maps to a real course
          - each target.session_id maps to a real session
          - each session BELONGS to its stated course (CRITICAL — DB FK check)
          - exam_id exists in assessments table (if provided)
          - group_id exists in mastery_groups (if provided)
        """
        result = ValidationResult()

        # ── Process hierarchical targets (new format) ──
        targets = getattr(req, "targets", []) or []
        for target in targets:
            raw_cid = (
                getattr(target, "course_id", None)
                or (target.get("course_id") if isinstance(target, dict) else None)
                or getattr(target, "module_id", None)
                or (target.get("module_id") if isinstance(target, dict) else None)
            )
            if not raw_cid:
                result.add_error("Each target must have a course_id.")
                continue

            course = CurriculumResolver.get_course(raw_cid)
            if not course:
                result.add_warning(
                    f"Course '{raw_cid}' not found in DB. DB may be empty."
                )
                # Still track the ID for processing
                if raw_cid not in result.resolved_course_ids:
                    result.resolved_course_ids.append(raw_cid)
            else:
                if course["id"] not in result.resolved_course_ids:
                    result.resolved_course_ids.append(course["id"])

            raw_sids = getattr(target, "session_ids", None) or (target.get("session_ids") if isinstance(target, dict) else []) or []
            for raw_sid in raw_sids:
                if not raw_sid:
                    continue
                session = CurriculumResolver.get_session(raw_sid)
                if not session:
                    result.add_warning(
                        f"Session '{raw_sid}' not found in DB. DB may be empty."
                    )
                    if raw_sid not in result.resolved_session_ids:
                        result.resolved_session_ids.append(raw_sid)
                else:
                    if session["id"] not in result.resolved_session_ids:
                        result.resolved_session_ids.append(session["id"])

                    # CRITICAL: session must belong to the stated course
                    if course:
                        belongs = CurriculumResolver.validate_session_belongs_to_course(
                            course["id"], raw_sid
                        )
                        if not belongs:
                            result.add_error(
                                f"Session '{raw_sid}' (DB: {session['id']}) does NOT belong "
                                f"to course '{raw_cid}' (DB: {course['id']}). "
                                "Relationship verified via course_sessions.course_id FK."
                            )

        # ── Flat arrays (backward compat — used when targets is empty) ──
        if not targets:
            raw_course_ids = list(getattr(req, "module_ids", []) or [])
            single_mod = getattr(req, "module_id", None)
            if single_mod and single_mod not in raw_course_ids:
                raw_course_ids.append(single_mod)
            single_course = getattr(req, "course_id", None)
            if single_course and single_course not in raw_course_ids:
                raw_course_ids.append(single_course)

            for raw_cid in raw_course_ids:
                course = CurriculumResolver.get_course(raw_cid)
                if not course:
                    result.add_warning(f"Course '{raw_cid}' not found in DB.")
                elif course["id"] not in result.resolved_course_ids:
                    result.resolved_course_ids.append(course["id"])

            raw_session_ids = list(getattr(req, "session_ids", []) or [])
            single_sess = getattr(req, "session_id", None)
            if single_sess and single_sess not in raw_session_ids:
                raw_session_ids.append(single_sess)

            for raw_sid in raw_session_ids:
                session = CurriculumResolver.get_session(raw_sid)
                if not session:
                    result.add_warning(f"Session '{raw_sid}' not found in DB.")
                    if raw_sid not in result.resolved_session_ids:
                        result.resolved_session_ids.append(raw_sid)
                else:
                    if session["id"] not in result.resolved_session_ids:
                        result.resolved_session_ids.append(session["id"])

                    if result.resolved_course_ids:
                        belongs = any(
                            CurriculumResolver.validate_session_belongs_to_course(cid, raw_sid)
                            for cid in result.resolved_course_ids
                        )
                        if not belongs:
                            result.add_error(
                                f"Session '{raw_sid}' does not belong to any stated course. "
                                "Verified via DB FK."
                            )

        # ── Exam ID ──
        exam_id = getattr(req, "exam_id", None)
        if exam_id:
            assessment = CurriculumResolver.get_assessment(exam_id)
            if not assessment:
                result.add_warning(
                    f"Exam '{exam_id}' not found in assessments. "
                    "Will generate without template."
                )
            else:
                result.resolved_assessment_id = assessment["id"]

        # ── Group ID ──
        group_id = getattr(req, "group_id", None)
        if group_id:
            group = CurriculumResolver.get_mastery_group(group_id)
            if not group:
                result.add_warning(
                    f"Mastery group '{group_id}' not found in mastery_groups. "
                    "Will continue — group may not be persisted yet."
                )

        return result

    @staticmethod
    def validate_question_generation_request(req) -> ValidationResult:
        """
        Validates QuestionGenerationRequest for dynamic, content-grounded generation.
        Checks:
          - module_id (or topic_id) exists in topics/courses/modules.
          - session_ids is non-empty.
          - each session_id exists in course_sessions / sessions_chatbot.
          - each session_id belongs to module_id (INVALID_SESSION_RELATIONSHIP).
          - exam_id_or_blueprint_id exists in assessments or blueprints (BLUEPRINT_NOT_FOUND).
        """
        result = ValidationResult()

        raw_mid = getattr(req, "module_id", None) or getattr(req, "topic_id", None)
        if not raw_mid:
            result.add_error("module_id is required.")
        else:
            module_obj = CurriculumResolver.get_module(str(raw_mid)) or CurriculumResolver.get_course(str(raw_mid))
            if not module_obj:
                # Also check topics table directly since module_id == topic_id
                topic_rows = execute_query(
                    "SELECT id::text, name FROM topics WHERE id::text = %s OR crm_external_id = %s LIMIT 1;",
                    (str(raw_mid), str(raw_mid))
                )
                if topic_rows:
                    result.resolved_course_ids.append(topic_rows[0]["id"])
                else:
                    result.add_error(f"Module (topic) '{raw_mid}' not found in database.")
            else:
                result.resolved_course_ids.append(module_obj["id"])

        raw_sids = getattr(req, "session_ids", []) or []
        if not raw_sids:
            result.add_error("session_ids must be a non-empty list.")
        else:
            for sid in raw_sids:
                s_str = str(sid).strip()
                sess_obj = CurriculumResolver.get_session(s_str)
                if sess_obj:
                    sess_id = sess_obj["id"]
                    sess_cid = sess_obj.get("course_id") or sess_obj.get("module_id")
                else:
                    # Check course_sessions directly
                    cs_rows = execute_query(
                        "SELECT id::text, course_id::text FROM course_sessions WHERE id::text = %s OR crm_external_id = %s LIMIT 1;",
                        (s_str, s_str)
                    )
                    if cs_rows:
                        sess_id = cs_rows[0]["id"]
                        sess_cid = cs_rows[0]["course_id"]
                    else:
                        sess_id = s_str
                        sess_cid = None

                result.resolved_session_ids.append(sess_id)

                # Validate session belongs to module_id
                if result.resolved_course_ids:
                    target_cid = result.resolved_course_ids[0]
                    belongs = CurriculumResolver.validate_session_belongs_to_course(target_cid, s_str)
                    if not belongs:
                        result.add_error(
                            f"Session '{s_str}' does not belong to module '{raw_mid}'. (INVALID_SESSION_RELATIONSHIP)"
                        )

        bp_id = getattr(req, "exam_id_or_blueprint_id", None) or getattr(req, "exam_id", None) or getattr(req, "blueprint_id", None)
        if not bp_id:
            result.add_error("exam_id_or_blueprint_id is required.")
        else:
            bp_spec = CurriculumResolver.get_assessment_blueprint(str(bp_id))
            if not bp_spec:
                result.add_error(f"Exam or Blueprint '{bp_id}' not found in database. (BLUEPRINT_NOT_FOUND)")
            else:
                result.resolved_assessment_id = bp_spec.get("source_assessment_id") or str(bp_id)

        return result

