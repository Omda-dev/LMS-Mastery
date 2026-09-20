from typing import List, Optional, Dict, Any, Literal, Union

try:
    from pydantic import BaseModel, Field, model_validator
    HAS_PYDANTIC = True
except ImportError:
    HAS_PYDANTIC = False

    class BaseModel:
        def __init__(self, **kwargs):
            for k, v in kwargs.items():
                if k == "targets" and isinstance(v, list):
                    v = [ModuleSessionTarget(**it) if isinstance(it, dict) else it for it in v]
                elif k == "questions" and isinstance(v, list):
                    v = [GeneratedQuestion(**it) if isinstance(it, dict) else it for it in v]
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
    Hierarchical course -> sessions target.
    Preserves the Module -> Session relationship explicitly.
    """
    course_id: Union[str, int]
    session_ids: List[Union[str, int]] = Field(default_factory=list)
    course_name: Optional[str] = None


class SmartGroupRequest(BaseModel):
    """
    Inbound Request Payload from Backend API.
    Supports exact minimal payload:
    {
      "assessment_type": "Exam",
      "exam_id": null,
      "module_ids": [],
      "session_ids": []
    }
    As well as extended fields for group aim, targeting, and student scoping.
    """
    assessment_type: Literal["Exam", "Assignment"] = "Exam"
    exam_id: Optional[str] = None
    exam_id_or_blueprint_id: Optional[str] = None
    blueprint_id: Optional[str] = None
    assignment_id: Optional[str] = None
    module_ids: List[Union[str, int]] = Field(default_factory=list)
    session_ids: List[Union[str, int]] = Field(default_factory=list)
    course_id: Optional[Union[str, int]] = None
    module_id: Optional[Union[str, int]] = None
    topic_id: Optional[Union[str, int]] = None
    session_id: Optional[Union[str, int]] = None
    student_ids: Optional[List[str]] = Field(default_factory=list)
    group_id: Optional[str] = None
    group_aim: Optional[str] = None
    targets: List[ModuleSessionTarget] = Field(default_factory=list)
    total_questions: Optional[int] = None

    def __init__(self, **data):
        # Guarantee topic_id == module_id
        if "topic_id" in data and "module_id" not in data:
            data["module_id"] = data["topic_id"]
        elif "module_id" in data and "topic_id" not in data:
            data["topic_id"] = data["module_id"]

        # Sync exam_id_or_blueprint_id
        if "exam_id" in data and "exam_id_or_blueprint_id" not in data:
            data["exam_id_or_blueprint_id"] = data["exam_id"]
        elif "blueprint_id" in data and "exam_id_or_blueprint_id" not in data:
            data["exam_id_or_blueprint_id"] = data["blueprint_id"]
        elif "exam_id_or_blueprint_id" in data:
            if "exam_id" not in data:
                data["exam_id"] = data["exam_id_or_blueprint_id"]
            if "blueprint_id" not in data:
                data["blueprint_id"] = data["exam_id_or_blueprint_id"]

        super().__init__(**data)


class GeneratedQuestion(BaseModel):
    """
    Question item structure strictly matching the Question Bank (QB) standard.
    Full 18-field schema for 100% QB compatibility.
    """
    task_index: Optional[int] = None
    id: str
    topic_id: Optional[Union[str, int]] = None
    module_id: Optional[Union[str, int]] = None
    session_id: Optional[Union[str, int]] = None
    type: str = "single_choice"
    question_type: str = "single_choice"
    subtype: Optional[str] = None
    difficulty: Optional[str] = "medium"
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
        # Guarantee topic_id is identical to module_id
        if "module_id" in data and "topic_id" not in data:
            data["topic_id"] = data["module_id"]
        elif "topic_id" in data and "module_id" not in data:
            data["module_id"] = data["topic_id"]

        # Sync type and question_type
        if "question_type" in data and "type" not in data:
            data["type"] = data["question_type"]
        elif "type" in data and "question_type" not in data:
            data["question_type"] = data["type"]

        # Map 'mcq' to canonical 'single_choice' and 'coding' to 'code'
        if data.get("type") == "mcq":
            data["type"] = "single_choice"
            data["question_type"] = "single_choice"
        elif data.get("type") == "coding":
            data["type"] = "code"
            data["question_type"] = "code"

        # Sync answer and correct_answer
        if "correct_answer" in data and "answer" not in data:
            data["answer"] = data["correct_answer"]
        elif "answer" in data and "correct_answer" not in data:
            data["correct_answer"] = data["answer"]

        # Sync module_id and target_module_id
        if "target_module_id" in data and "module_id" not in data:
            data["module_id"] = data["target_module_id"]
            if "topic_id" not in data:
                data["topic_id"] = data["target_module_id"]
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


class SmartGroupResponse(BaseModel):
    """
    Outbound response sent to Backend API. Formatted like Question Bank (QB),
    delivering a complete practice assessment with questions.
    """
    status: str = "success"
    practice_exam_id: str
    source_assessment_type: str = "Exam"
    source_assessment_id: Optional[str] = None
    title: str = "Smart Group Remediation Exam"
    total_marks: int = 20
    estimated_duration_minutes: int = 45
    questions_count: int = 0
    generated_questions_count: int = 0
    courses_covered: List[Union[str, int]] = Field(default_factory=list)
    modules_covered: List[Union[str, int]] = Field(default_factory=list)
    sessions_covered: List[Union[str, int]] = Field(default_factory=list)
    questions: List[GeneratedQuestion] = Field(default_factory=list)
    validation_warnings: List[str] = Field(default_factory=list)
    group_aim: str = "Targeted remediation"
    exam_template_cloned: Optional[Dict[str, Any]] = None
    cloned_blueprint: Optional[Dict[str, Any]] = None
    duplicate_detection: Dict[str, Any] = Field(default_factory=dict)
    retrieved_content_summary: Dict[str, Any] = Field(default_factory=dict)
    assignment_status: str = "assigned"

    def __init__(self, **data):
        if "questions" in data and "questions_count" not in data:
            data["questions_count"] = len(data["questions"])
        if "questions_count" in data and "generated_questions_count" not in data:
            data["generated_questions_count"] = data["questions_count"]
        if "exam_template_cloned" in data and "cloned_blueprint" not in data:
            data["cloned_blueprint"] = data["exam_template_cloned"]
        elif "cloned_blueprint" in data and "exam_template_cloned" not in data:
            data["exam_template_cloned"] = data["cloned_blueprint"]
        super().__init__(**data)


class QuestionGenerationRequest(BaseModel):
    """
    Dedicated Request Schema for Module & Session Driven AI Question Generation.
    Strictly requires:
      - module_id (or topic_id)
      - session_ids (non-empty list of sessions)
      - exam_id_or_blueprint_id (or exam_id, blueprint_id)
    Optional:
      - total_questions (scales blueprint counts proportionally if specified)
    """
    module_id: Union[str, int]
    session_ids: List[Union[str, int]]
    exam_id_or_blueprint_id: str
    total_questions: Optional[int] = None
    topic_id: Optional[Union[str, int]] = None
    exam_id: Optional[str] = None
    blueprint_id: Optional[str] = None

    @model_validator(mode="before")
    @classmethod
    def validate_and_sync_fields(cls, data: Any) -> Any:
        if not isinstance(data, dict):
            return data

        # Guarantee topic_id == module_id
        if "topic_id" in data and "module_id" not in data:
            data["module_id"] = data["topic_id"]
        elif "module_id" in data and "topic_id" not in data:
            data["topic_id"] = data["module_id"]

        # Sync exam_id_or_blueprint_id from exam_id or blueprint_id
        if data.get("exam_id") and not data.get("exam_id_or_blueprint_id"):
            data["exam_id_or_blueprint_id"] = data["exam_id"]
        elif data.get("blueprint_id") and not data.get("exam_id_or_blueprint_id"):
            data["exam_id_or_blueprint_id"] = data["blueprint_id"]
        elif data.get("exam_id_or_blueprint_id"):
            if not data.get("exam_id"):
                data["exam_id"] = data["exam_id_or_blueprint_id"]
            if not data.get("blueprint_id"):
                data["blueprint_id"] = data["exam_id_or_blueprint_id"]

        # Strict validation: exam_id_or_blueprint_id is mandatory and cannot be empty
        bp_val = str(data.get("exam_id_or_blueprint_id") or "").strip()
        if not bp_val:
            raise ValueError("exam_id_or_blueprint_id is mandatory and cannot be empty")
        data["exam_id_or_blueprint_id"] = bp_val

        # Strict validation: session_ids must be a non-empty list
        sids = data.get("session_ids")
        if not sids or not isinstance(sids, list) or len(sids) == 0:
            raise ValueError("session_ids must be a non-empty list of session IDs")

        return data


class QuestionGenerationResponse(BaseModel):
    """
    Response schema for dynamic, content-grounded AI Question Generation.
    """
    status: str = "success"
    module_id: Union[str, int]
    topic_id: Union[str, int]
    session_ids: List[Union[str, int]]
    exam_id_or_blueprint_id: str
    total_questions: int
    blueprint_applied: Dict[str, Any]
    content_summary: Dict[str, Any]
    questions: List[GeneratedQuestion]

