from typing import List, Optional, Dict, Any, Literal

try:
    from pydantic import BaseModel, Field
    HAS_PYDANTIC = True
except ImportError:
    HAS_PYDANTIC = False

    class BaseModel:
        def __init__(self, **kwargs):
            for k, v in kwargs.items():
                if k == "targets" and isinstance(v, list):
                    v = [ModuleSessionTarget(**it) if isinstance(it, dict) else it for it in v]
                setattr(self, k, v)
        def dict(self):
            return {
                k: (
                    v.dict() if hasattr(v, "dict")
                    else [i.dict() if hasattr(i, "dict") else i for i in v] if isinstance(v, list)
                    else v
                )
                for k, v in self.__dict__.items()
            }
        def model_dump(self):
            return self.dict()

    def Field(*args, default=None, default_factory=None, **kwargs):
        if default_factory is not None:
            return default_factory()
        return default


class ModuleSessionTarget(BaseModel):
    """
    Hierarchical course → sessions target.
    Preserves the Module→Session relationship explicitly.

    course_id: UUID or crm_external_id of the course (= module in this domain)
    session_ids: list of UUIDs or crm_external_ids of sessions within that course
    """
    course_id: str
    session_ids: List[str] = Field(default_factory=list)
    course_name: Optional[str] = None   # filled by CurriculumResolver after validation


class SmartGroupRequest(BaseModel):
    # ── NEW: hierarchical targets (preferred format) ──────────────────────────
    # Use targets[] to preserve course → sessions relationship.
    # Each target: {course_id, session_ids: [...]}
    targets: List[ModuleSessionTarget] = Field(default_factory=list)

    # ── EXISTING: flat arrays (backward compatible) ───────────────────────────
    # Used when targets is empty. course_id treated as course (= module).
    assessment_type: Literal["Exam", "Assignment"] = "Exam"
    exam_id: Optional[str] = None
    assignment_id: Optional[str] = None
    course_id: Optional[str] = None
    module_id: Optional[str] = None        # alias for course_id (backward compat)
    session_id: Optional[str] = None       # single session shorthand
    module_ids: List[str] = Field(default_factory=list)
    session_ids: List[str] = Field(default_factory=list)
    student_ids: Optional[List[str]] = Field(default_factory=list)
    group_id: Optional[str] = None
    group_aim: Optional[str] = None


class GeneratedQuestion(BaseModel):
    id: str
    question_text: str
    question_type: str = "mcq"          # mcq, coding, true_false
    difficulty: Optional[str] = "medium"
    options: Optional[List[str]] = None
    correct_answer: Optional[str] = None
    starter_code: Optional[str] = None
    explanation: Optional[str] = None
    target_module_id: Optional[str] = None
    target_session_id: Optional[str] = None
    source_reference: Optional[str] = None


class SmartGroupResponse(BaseModel):
    status: str = "success"
    practice_exam_id: str
    source_assessment_type: str
    source_assessment_id: Optional[str] = None
    # resolved curriculum
    courses_covered: List[str] = Field(default_factory=list)   # course UUIDs
    modules_covered: List[str] = Field(default_factory=list)   # alias (same as courses_covered)
    sessions_covered: List[str] = Field(default_factory=list)  # session UUIDs
    # validation
    validation_warnings: List[str] = Field(default_factory=list)
    group_aim: str
    generated_questions_count: int
    exam_template_cloned: Optional[Dict[str, Any]] = None
    duplicate_detection: Dict[str, Any]
    retrieved_content_summary: Dict[str, Any]
    questions: List[GeneratedQuestion]
    assignment_status: str = "assigned"
