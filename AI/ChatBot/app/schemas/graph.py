from __future__ import annotations
from typing import Optional, Any
from typing_extensions import TypedDict
from pydantic import BaseModel
from enum import Enum


class RefusalCategory(str, Enum):
    GRADE_REQUEST = "grade_request"
    OTHER_STUDENT_DATA = "other_student_data"
    EXAM_CONTENT = "exam_content"
    ANSWER_KEY = "answer_key"
    PROMPT_INJECTION = "prompt_injection"
    OUT_OF_SCOPE = "out_of_scope"


class GatekeeperDecision(BaseModel):
    authorized: bool
    category: Optional[RefusalCategory] = None
    reason: str
    context: Optional[str] = None


class GraphState(TypedDict, total=False):
    # Identity
    student_id: str
    thread_id: str
    group_id: str
    diploma_id: Optional[str]
    question: str

    # Student data
    student_progress: dict  # StudentProgress as dict

    # Gatekeeper
    gatekeeper_decision: dict  # GatekeeperDecision as dict

    # Retrieval
    retrieved_documents: list[dict]
    context: str

    # Generation
    answer: str
    cited_material_ids: list[str]

    # Metrics
    start_time: float
    latency_ms: float
    token_count: Optional[int]

    # Routing
    refusal_category: Optional[str]
    is_authorized: bool
