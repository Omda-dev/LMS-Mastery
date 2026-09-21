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
        default="student_002",
        description="Student identifier (defaults to student_002)",
    )
    thread_id: Optional[str] = Field(
        default=None,
        description="Unique conversation thread ID (auto-generated if omitted)",
    )
    group_id: Optional[str] = Field(
        default="group_001",
        description="Group ID/Course Group student is asking about",
    )
    diploma_id: Optional[str] = Field(
        default=None,
        description="Diploma string identifier or slug",
    )
    group_name: Optional[str] = Field(
        default=None,
        description="Human-readable group name (e.g. group_001)",
    )
    diploma_name: Optional[str] = Field(
        default=None,
        description="Human-readable diploma name (e.g. Ai)",
    )
    group: Optional[str] = Field(
        default=None,
        description="Alias for group_name",
    )
    diploma: Optional[str] = Field(
        default=None,
        description="Alias for diploma_name",
    )

    model_config = {
        "extra": "ignore",
        "json_schema_extra": {
            "example": {
                "message": "what is llm?",
                "student_id": "3f1c2b0a-9d4e-4f5a-8b7c-1e2d3f4a5b6c",
                "thread_id": "30638b8b-35ca-4257-9ab9-ef07acb0550b",
                "group_id": "group_001",
                "diploma_id": "ai",
                "group_name": "group_001",
                "diploma_name": "AI",
            }
        },
    }


class ChatResponse(BaseModel):
    thread_id: str
    answer: str
    output: Optional[str] = None
    reply: Optional[str] = None
    response: Optional[str] = None
    authorized: bool
    cited_material_ids: list[str] = Field(default_factory=list, description="Source citation labels (backward compatibility)")
    sources: list[str] = Field(default_factory=list, description="Human-readable source citation labels")
    refusal_category: Optional[str] = None
    retrieval_count: int = 0
    latency_ms: Optional[float] = None
