import datetime
from typing import List, Optional, Dict, Any, Literal, Union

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
                elif k == "items" and isinstance(v, list):
                    v = [DailyPlanItem(**it) if isinstance(it, dict) else it for it in v]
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
    priority: int = Field(default=1, ge=0, le=5, description="Priority rank (1=highest, 2=medium, 3=lower)")
    category: Optional[str] = None
    module_ids: Optional[List[Union[str, int]]] = Field(default_factory=list)
    module_id: Optional[Union[str, int]] = None
    session_ids: Optional[List[Union[str, int]]] = Field(default_factory=list)
    session_id: Optional[Union[str, int]] = None
    reason: Optional[str] = None


class DailyPlanRequest(BaseModel):
    """
    Inbound Request Payload from Backend API.
    Supports exact minimal payload:
    {
      "priority": [],
      "module_ids": [],
      "session_ids": [],
      "estimated_minutes": 240
    }
    As well as extended fields for date, student context, and curriculum scope.
    """
    priority: List[PriorityItem] = Field(default_factory=list)
    module_ids: List[Union[str, int]] = Field(default_factory=list)
    session_ids: List[Union[str, int]] = Field(default_factory=list)
    estimated_minutes: int = Field(ge=10, le=3000, default=240)
    target_date: Optional[str] = None
    date: Optional[str] = None
    student_id: Optional[str] = None
    learning_mode: Optional[str] = None
    course_id: Optional[Union[str, int]] = None
    module_id: Optional[Union[str, int]] = None
    session_id: Optional[Union[str, int]] = None
    source_exam_ids: List[str] = Field(default_factory=list)
    source_assignment_ids: List[str] = Field(default_factory=list)

    def __init__(self, **data):
        if "date" in data and "target_date" not in data:
            data["target_date"] = data["date"]
        elif "target_date" in data and "date" not in data:
            data["date"] = data["target_date"]
        if not data.get("target_date") and not data.get("date"):
            today_str = datetime.date.today().isoformat()
            data["target_date"] = today_str
            data["date"] = today_str
        super().__init__(**data)


class DailyPlanItem(BaseModel):
    """
    Output Plan Item directly consumed by Laravel Backend DailyPlanValidator & GenerationService.
    """
    session_id: Optional[Union[str, int]] = None
    module_id: Optional[Union[str, int]] = None
    title: str = "Study Activity"
    activity_type: str = "study_session"  # study_session, practice, exam_prep, revision
    estimated_minutes: int = 30
    duration_minutes: int = 30
    priority: int = 1
    is_pinned: bool = False
    status: str = "pending"
    notes: Optional[str] = None
    reason: Optional[str] = None

    def __init__(self, **data):
        if "estimated_minutes" in data and "duration_minutes" not in data:
            data["duration_minutes"] = data["estimated_minutes"]
        elif "duration_minutes" in data and "estimated_minutes" not in data:
            data["estimated_minutes"] = data["duration_minutes"]

        if "reason" in data and "notes" not in data:
            data["notes"] = data["reason"]
        elif "notes" in data and "reason" not in data:
            data["reason"] = data["notes"]

        super().__init__(**data)


class QuestionItem(BaseModel):
    """
    Question item structure strictly matching the Question Bank (QB) standard.
    Full 18-field schema for 100% QB compatibility.
    """
    task_index: Optional[int] = None
    id: str
    module_id: Optional[Union[str, int]] = None
    session_id: Optional[Union[str, int]] = None
    type: str = "single_choice"
    question_type: str = "single_choice"
    subtype: Optional[str] = None
    difficulty: str = "medium"
    language: str = "en"
    mark: int = 2
    question_text: str
    answer: Optional[Union[str, List[str], Dict[str, Any]]] = None
    correct_answer: Optional[Union[str, List[str], Dict[str, Any]]] = None
    options: Optional[List[str]] = Field(default_factory=list)
    explanation: Optional[str] = None
    rubric: Optional[Dict[str, Any]] = None
    coding_config: Optional[Dict[str, Any]] = None
    starter_code: Optional[str] = None
    source_chunk_ids: List[str] = Field(default_factory=list)
    target_module_id: Optional[Union[str, int]] = None
    target_session_id: Optional[Union[str, int]] = None
    source_reference: Optional[str] = None
    status: str = "approved"
    created_at: Optional[str] = None

    def __init__(self, **data):
        if "question_type" in data and "type" not in data:
            data["type"] = data["question_type"]
        elif "type" in data and "question_type" not in data:
            data["question_type"] = data["type"]

        if data.get("type") == "mcq":
            data["type"] = "single_choice"
            data["question_type"] = "single_choice"
        elif data.get("type") == "coding":
            data["type"] = "code"
            data["question_type"] = "code"

        if "correct_answer" in data and "answer" not in data:
            data["answer"] = data["correct_answer"]
        elif "answer" in data and "correct_answer" not in data:
            data["correct_answer"] = data["answer"]

        # Sync module_id and target_module_id
        if "target_module_id" in data and "module_id" not in data:
            data["module_id"] = data["target_module_id"]
        elif "module_id" in data and "target_module_id" not in data:
            data["target_module_id"] = data["module_id"]

        # Sync session_id and target_session_id
        if "target_session_id" in data and "session_id" not in data:
            data["session_id"] = data["target_session_id"]
        elif "session_id" in data and "target_session_id" not in data:
            data["target_session_id"] = data["session_id"]

        # Sync coding_config and starter_code
        if data.get("starter_code") and not data.get("coding_config"):
            data["coding_config"] = {
                "language": "python",
                "starter_code": data["starter_code"],
                "test_cases": [],
                "requirements": "Implement solution"
            }
        elif data.get("coding_config") and isinstance(data["coding_config"], dict) and not data.get("starter_code"):
            data["starter_code"] = data["coding_config"].get("starter_code")

        super().__init__(**data)


class PriorityPracticeSet(BaseModel):
    priority: int
    practice_title: str
    module_id: Union[str, int]
    module_name: Optional[str] = None
    session_id: Optional[Union[str, int]] = None
    nominal_questions: int = 10
    total_questions: int = 10
    mcq_count: int = 8
    coding_count: int = 2
    medium_count: int = 8
    hard_count: int = 2
    estimated_minutes: int = 30
    questions: List[QuestionItem] = Field(default_factory=list)


class ScheduleItem(BaseModel):
    day: str
    module_id: Union[str, int]
    module_name: Optional[str] = None
    session_id: Optional[Union[str, int]] = None
    activity_type: str
    duration_minutes: int = Field(ge=10, le=360)
    priority: int
    reason: str
    material_source: Optional[str] = None


class DailyPlanResponse(BaseModel):
    """
    Outbound response sent to Backend API. Formatted with both the backend-required
    'items' array and rich studio data (schedule and priority_practice_sets).
    """
    status: str = "success"
    date: str
    target_date: str
    capacity_minutes: int
    planned_minutes: int
    total_allocated_minutes: int
    items: List[DailyPlanItem] = Field(default_factory=list)
    schedule: List[ScheduleItem] = Field(default_factory=list)
    priority_practice_sets: List[PriorityPracticeSet] = Field(default_factory=list)
    reasoning_summary: Optional[str] = None
    ai_planning_rationale: Optional[str] = None
    modules_prioritized: List[Union[str, int]] = Field(default_factory=list)
    sessions_targeted: List[Union[str, int]] = Field(default_factory=list)
    priority_rules_applied: int = 0
    priority_time_budgets: Optional[Dict[str, Any]] = None
    validation_warnings: List[str] = Field(default_factory=list)
    retrieved_content_summary: Dict[str, Any] = Field(default_factory=dict)

    def __init__(self, **data):
        # Sync target_date and date
        if "target_date" in data and "date" not in data:
            data["date"] = data["target_date"]
        elif "date" in data and "target_date" not in data:
            data["target_date"] = data["date"]
        if not data.get("date"):
            today_str = datetime.date.today().isoformat()
            data["date"] = today_str
            data["target_date"] = today_str

        # Sync planned_minutes and total_allocated_minutes
        if "total_allocated_minutes" in data and "planned_minutes" not in data:
            data["planned_minutes"] = data["total_allocated_minutes"]
        elif "planned_minutes" in data and "total_allocated_minutes" not in data:
            data["total_allocated_minutes"] = data["planned_minutes"]

        # Sync reasoning_summary and ai_planning_rationale
        if "ai_planning_rationale" in data and "reasoning_summary" not in data:
            data["reasoning_summary"] = data["ai_planning_rationale"]
        elif "reasoning_summary" in data and "ai_planning_rationale" not in data:
            data["ai_planning_rationale"] = data["reasoning_summary"]

        super().__init__(**data)
