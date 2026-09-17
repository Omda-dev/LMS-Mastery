from typing import List, Optional, Dict, Any, Literal

try:
    from pydantic import BaseModel, Field
    HAS_PYDANTIC = True
except ImportError:
    HAS_PYDANTIC = False

    class BaseModel:
        def __init__(self, **kwargs):
            for k, v in kwargs.items():
                if k == "priority" and isinstance(v, list):
                    v = [PriorityItem(**it) if isinstance(it, dict) else it for it in v]
                elif k == "schedule" and isinstance(v, list):
                    v = [ScheduleItem(**it) if isinstance(it, dict) else it for it in v]
                elif k == "priority_practice_sets" and isinstance(v, list):
                    v = [PriorityPracticeSet(**it) if isinstance(it, dict) else it for it in v]
                elif k == "questions" and isinstance(v, list):
                    v = [QuestionItem(**it) if isinstance(it, dict) else it for it in v]
                setattr(self, k, v)
        def dict(self):
            res = {}
            for k, v in self.__dict__.items():
                if hasattr(v, "dict"):
                    res[k] = v.dict()
                elif isinstance(v, list):
                    res[k] = [it.dict() if hasattr(it, "dict") else it for it in v]
                else:
                    res[k] = v
            return res
        def model_dump(self):
            return self.dict()

    def Field(*args, default=None, default_factory=None, **kwargs):
        if default_factory is not None:
            return default_factory()
        return default


class PriorityItem(BaseModel):
    priority: int = Field(ge=1, le=3, description="Priority rank (1=highest, 2=medium, 3=lower)")
    category: Optional[str] = None
    module_ids: Optional[List[str]] = Field(default_factory=list)   # treated as course_ids
    module_id: Optional[str] = None                                  # treated as course_id
    session_ids: Optional[List[str]] = Field(default_factory=list)
    reason: Optional[str] = None


class DailyPlanRequest(BaseModel):
    # ── Student context ───────────────────────────────────────────────────────
    student_id: Optional[str] = None
    learning_mode: Optional[str] = None

    # ── Curriculum scope (NEW: course_id = explicit module) ───────────────────
    # course_id is the canonical course UUID (or crm_external_id) that maps to a module.
    # module_id is kept for backward compatibility — treated as course_id internally.
    course_id: Optional[str] = None
    module_id: Optional[str] = None

    # ── Session scope ─────────────────────────────────────────────────────────
    session_id: Optional[str] = None

    # ── Priority rules ────────────────────────────────────────────────────────
    priority: List[PriorityItem] = Field(default_factory=list)

    # ── Flat lists (backward compat) ──────────────────────────────────────────
    module_ids: List[str] = Field(default_factory=list)
    session_ids: List[str] = Field(default_factory=list)

    # ── Source assessments for template cloning ───────────────────────────────
    source_exam_ids: List[str] = Field(default_factory=list)
    source_assignment_ids: List[str] = Field(default_factory=list)

    # ── Time budget ───────────────────────────────────────────────────────────
    estimated_minutes: int = Field(ge=30, le=3000, default=300)


class QuestionItem(BaseModel):
    id: str
    question_text: str
    question_type: str               # 'mcq' or 'coding'
    difficulty: str                  # 'medium' or 'hard'
    options: Optional[List[str]] = None
    correct_answer: str
    starter_code: Optional[str] = None
    explanation: str
    module_id: str                   # course UUID (= module in this domain)
    session_id: Optional[str] = None
    source_reference: Optional[str] = None


class PriorityPracticeSet(BaseModel):
    priority: int
    practice_title: str
    module_id: str                   # course UUID
    module_name: Optional[str] = None
    session_id: Optional[str] = None
    nominal_questions: int
    total_questions: int
    mcq_count: int
    coding_count: int
    medium_count: int
    hard_count: int
    estimated_minutes: int
    questions: List[QuestionItem] = Field(default_factory=list)


class ScheduleItem(BaseModel):
    day: str
    module_id: str                   # course UUID
    module_name: Optional[str] = None
    session_id: Optional[str] = None
    activity_type: str
    duration_minutes: int = Field(ge=10, le=360)
    priority: int
    reason: str
    material_source: Optional[str] = None


class DailyPlanResponse(BaseModel):
    status: str = "success"
    capacity_minutes: int
    total_allocated_minutes: int
    modules_prioritized: List[str]
    sessions_targeted: List[str]
    priority_rules_applied: int
    priority_time_budgets: Optional[Dict[str, Any]] = None
    ai_planning_rationale: Optional[str] = None
    validation_warnings: List[str] = Field(default_factory=list)
    priority_practice_sets: List[PriorityPracticeSet] = Field(default_factory=list)
    retrieved_content_summary: Dict[str, Any]
    schedule: List[ScheduleItem]
