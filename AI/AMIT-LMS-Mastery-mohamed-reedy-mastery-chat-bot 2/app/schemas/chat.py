from __future__ import annotations
from typing import Optional
from pydantic import BaseModel, Field


class ChatRequest(BaseModel):
    """Request body for POST /chat."""

    message: str = Field(
        ...,
        min_length=1,
        max_length=4000,
        description="Student's question",
    )
    student_id: Optional[str] = Field(
        default=None,
        description="Student identifier (e.g., student UUID or std_001). Pass explicitly from frontend/Laravel for real-time progress scoping.",
    )
    thread_id: Optional[str] = Field(
        default=None,
        description="Unique conversation thread ID (maintains multi-turn context; auto-generated if omitted).",
    )
    group_id: Optional[str] = Field(
        default=None,
        description="Group ID / Course Group student is enrolled in.",
    )
    diploma_id: Optional[str] = Field(
        default=None,
        description="Diploma ID of the curriculum.",
    )

    model_config = {
        "json_schema_extra": {
            "example": {
                "message": "What is overfitting?",
                "student_id": "std_001",
                "group_id": "group_001",
                "diploma_id": "ai_mastery",
                "thread_id": "thread_8f9a2b1c"
            }
        }
    }



class ChatResponse(BaseModel):
    thread_id: str
    answer: str
    authorized: bool
    cited_material_ids: list[str] = Field(default_factory=list, description="Source citation labels (backward compatibility)")
    sources: list[str] = Field(default_factory=list, description="Human-readable source citation labels")
    refusal_category: Optional[str] = None
    retrieval_count: int = 0
    latency_ms: Optional[float] = None
