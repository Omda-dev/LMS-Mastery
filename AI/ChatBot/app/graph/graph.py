"""
LangGraph compilation and execution logic for 2-Tier Guardrail RAG platform.
"""
from __future__ import annotations
from langgraph.graph import StateGraph, END

from app.graph.state import GraphState
from app.graph.nodes.gatekeeper import (
    load_student_progress_node,
    level1_guardrails_node,
    level2_scope_node
)
from app.graph.nodes.retrieval import retrieval_node
from app.graph.nodes.generation import generation_node
from app.graph.nodes.logging_node import logging_node
from app.graph.routing import route_after_level1, route_after_level2

def create_graph() -> StateGraph:
    """
    Build and compile the 2-Tier Guardrail LangGraph workflow.
    
    Pipeline:
      START -> load_progress -> level1_guard -[cond]-> level2_scope -[cond]-> retrieve -> generate -> log -> END
    """
    workflow = StateGraph(GraphState)
    
    # Add nodes
    workflow.add_node("load_progress", load_student_progress_node)
    workflow.add_node("level1_guard", level1_guardrails_node)
    workflow.add_node("level2_scope", level2_scope_node)
    workflow.add_node("retrieve", retrieval_node)
    workflow.add_node("generate", generation_node)
    workflow.add_node("log", logging_node)
    
    # Add edges
    workflow.set_entry_point("load_progress")
    workflow.add_edge("load_progress", "level1_guard")
    
    # Level 1 Guardrail routing (0 tokens, deterministic check)
    workflow.add_conditional_edges(
        "level1_guard",
        route_after_level1,
        {
            "level2_scope": "level2_scope",
            "log": "log"
        }
    )
    
    # Level 2 Scope routing (LLM 1 + Syllabus Catalog check)
    workflow.add_conditional_edges(
        "level2_scope",
        route_after_level2,
        {
            "retrieve": "retrieve",
            "log": "log"
        }
    )
    
    workflow.add_edge("retrieve", "generate")
    workflow.add_edge("generate", "log")
    workflow.add_edge("log", END)
    
    return workflow.compile()

