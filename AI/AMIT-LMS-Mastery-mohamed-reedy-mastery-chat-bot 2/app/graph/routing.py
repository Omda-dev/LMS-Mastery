"""
Routing logic for the LangGraph 2-Tier Guardrail pipeline.
"""
from __future__ import annotations
import logging
from app.graph.state import GraphState

logger = logging.getLogger(__name__)

def route_after_level1(state: GraphState) -> str:
    """
    Edge: level1_guard -> (level2_scope | log)
    If matched chitchat pattern, fast-path directly to logging (0 tokens, instant response).
    If authorized by Level 1 deterministic guardrails, proceed to Level 2 scope check.
    If blocked by safety policy, skip directly to logging.
    """
    if state.get('is_chitchat', False):
        return 'log'
    if state.get('is_authorized', False):
        return 'level2_scope'
    return 'log'


def route_after_level2(state: GraphState) -> str:
    """
    Edge: level2_scope -> (retrieve | log)
    If conversational/chitchat (direct answer produced), skip retrieval and go directly to log.
    If authorized course/academic question, proceed to RAG retrieval.
    If unauthorized (out of scope/blocked), skip directly to logging.
    """
    if state.get('is_chitchat', False):
        return 'log'
    if state.get('is_authorized', False):
        return 'retrieve'
    return 'log'

