"""
LangGraph state definition for Mastery RAG platform.
"""
from __future__ import annotations
from typing import Optional, Any
from typing_extensions import TypedDict

class GraphState(TypedDict, total=False):
    # --- Identity (set by API endpoint) ---
    student_id: str
    thread_id: str
    group_id: str
    diploma_id: Optional[str]
    question: str
    rewritten_question: Optional[str]
    rewritten_queries: Optional[list[str]]

    # --- Student authorization data (fetched from DB) ---
    student_progress: dict  # serialized StudentProgress
    
    # --- Gatekeeper output ---
    gatekeeper_decision: dict  # serialized GatekeeperDecision
    is_authorized: bool
    is_chitchat: Optional[bool]
    refusal_category: Optional[str]
    
    # --- RAG output ---
    retrieved_documents: list[dict]  # serialized RetrievedDocuments
    context: str
    
    # --- Generation output ---
    answer: str
    cited_material_ids: list[str]
    token_count: Optional[int]
    
    # --- Metrics ---
    start_time: float
    latency_ms: float
    k_retrieval: int
    step_times: dict   # {'step_name': elapsed_ms}
    step_tokens: dict  # {'step_name': {'prompt': int, 'completion': int, 'total': int}}

