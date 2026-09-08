"""
Multi-Strategy Query Rewriter Engine for Mastery Educational RAG Platform.

Supports 4 Query Rewriting Techniques:
1. Coreference Resolution (History-aware follow-up rewriting)
2. HyDE (Hypothetical Document Embeddings)
3. Sub-Query Decomposition (Multi-query expansion)
4. Step-Back Prompting (Foundational abstraction queries)
"""
from __future__ import annotations

import json
import logging
from typing import Optional, Any
from langchain_groq import ChatGroq
from langchain_core.messages import SystemMessage, HumanMessage

from app.config import get_settings

logger = logging.getLogger(__name__)


def _get_llm(temperature: float = 0.0) -> ChatGroq:
    settings = get_settings()
    return ChatGroq(
        api_key=settings.groq_api_key,
        model=settings.groq_model,
        temperature=temperature,
        max_tokens=512,
    )


async def rewrite_coreference(question: str, history: list[dict[str, Any]]) -> str:
    """
    1. Coreference Resolution:
    Converts ambiguous follow-up questions (e.g. "give me another example",
    "explain step 2", "how does it compare to RNNs") into a complete, self-contained query.
    If no history exists or question is already self-contained, returns question unchanged.
    """
    if not history:
        return question

    # Build concise history string, filtering out any refusal turns
    clean_history = [
        msg for msg in history if msg.get("refusal_category") is None
    ]
    if not clean_history:
        return question

    formatted_history = []
    for msg in clean_history[-6:]:  # Use up to 3 turns (6 messages)
        role = msg.get("role", "user")
        content = msg.get("content", "")
        formatted_history.append(f"{role.capitalize()}: {content}")

    history_str = "\n".join(formatted_history)

    system_prompt = (
        "You are an expert query reformulation assistant for an educational RAG platform.\n"
        "Given the recent conversation history and the latest student question, rewrite the student's question "
        "to be completely self-contained, resolving all pronouns (it, this, that, they) and implicit references "
        "(e.g. 'give me another example', 'explain step 2').\n\n"
        "Rules:\n"
        "- Do NOT answer the question.\n"
        "- If the question is already clear and self-contained, return it EXACTLY as is.\n"
        "- Return ONLY the rewritten single search query string without any explanations or quotes."
    )

    prompt = f"Recent History:\n{history_str}\n\nLatest Student Question: {question}"

    try:
        llm = _get_llm(temperature=0.0)
        response = await llm.ainvoke([
            SystemMessage(content=system_prompt),
            HumanMessage(content=prompt)
        ])
        rewritten = str(response.content).strip().strip('"').strip("'")
        logger.info(f"[QueryRewriter] Coreference rewritten: {question!r} -> {rewritten!r}")
        return rewritten or question
    except Exception as e:
        logger.warning(f"[QueryRewriter] Coreference rewriting failed (using original): {e}")
        return question


async def generate_hyde_document(question: str) -> str:
    """
    2. HyDE (Hypothetical Document Embeddings):
    Generates a 2-sentence hypothetical textbook answer to embed against vector store
    for higher semantic similarity matching.
    """
    system_prompt = (
        "You are an expert educational content writer.\n"
        "Write a concise, authoritative 2-3 sentence textbook passage answering the given student question.\n"
        "Focus on core concepts, terminology, and explanations.\n"
        "Do NOT mention that this is a hypothetical answer or preview."
    )

    try:
        llm = _get_llm(temperature=0.1)
        response = await llm.ainvoke([
            SystemMessage(content=system_prompt),
            HumanMessage(content=f"Question: {question}")
        ])
        hypo = str(response.content).strip()
        logger.info(f"[QueryRewriter] HyDE generated passage for {question!r}")
        return hypo
    except Exception as e:
        logger.warning(f"[QueryRewriter] HyDE generation failed: {e}")
        return question


async def decompose_sub_queries(question: str) -> list[str]:
    """
    3. Sub-Query Decomposition:
    Splits complex multi-part questions into 2-3 focused sub-queries for vector search.
    """
    system_prompt = (
        "Decompose the user question into 2-3 distinct, focused search queries.\n"
        "Return JSON only: [\"sub_query_1\", \"sub_query_2\"]"
    )

    try:
        llm = _get_llm(temperature=0.0)
        response = await llm.ainvoke([
            SystemMessage(content=system_prompt),
            HumanMessage(content=f"Question: {question}")
        ])
        content = str(response.content).strip()
        if content.startswith('```'):
            lines = content.split('\n')
            content = '\n'.join(lines[1:-1])
        queries = json.loads(content)
        if isinstance(queries, list) and queries:
            logger.info(f"[QueryRewriter] Decomposed {question!r} into {len(queries)} sub-queries")
            return [str(q).strip() for q in queries]
        return [question]
    except Exception as e:
        logger.warning(f"[QueryRewriter] Sub-query decomposition failed: {e}")
        return [question]


async def generate_step_back_query(question: str) -> str:
    """
    4. Step-Back Prompting:
    Generates a higher-level abstract concept query to retrieve foundational background materials.
    """
    system_prompt = (
        "You are an expert educational researcher.\n"
        "Given a specific question, generate a broader, step-back question about the underlying "
        "foundational concepts needed to understand the topic.\n"
        "Return ONLY the step-back question string."
    )

    try:
        llm = _get_llm(temperature=0.0)
        response = await llm.ainvoke([
            SystemMessage(content=system_prompt),
            HumanMessage(content=f"Specific Question: {question}")
        ])
        step_back = str(response.content).strip().strip('"').strip("'")
        logger.info(f"[QueryRewriter] Step-back query for {question!r} -> {step_back!r}")
        return step_back or question
    except Exception as e:
        logger.warning(f"[QueryRewriter] Step-back query failed: {e}")
        return question


async def rewrite_query(
    question: str,
    history: list[dict[str, Any]],
    strategy: str = "adaptive"
) -> list[str]:
    """
    Master Query Rewriter Entrypoint.
    
    Strategies:
    - 'coreference': Applies history-aware coreference resolution.
    - 'hyde': Generates hypothetical document passage.
    - 'decomposition': Generates sub-queries.
    - 'step_back': Generates step-back foundational query.
    - 'adaptive' (default): Evaluates state and automatically applies optimal rewriting.
    """
    if strategy == "coreference":
        rewritten = await rewrite_coreference(question, history)
        return [rewritten]
    elif strategy == "hyde":
        hypo = await generate_hyde_document(question)
        return [question, hypo]
    elif strategy == "decomposition":
        return await decompose_sub_queries(question)
    elif strategy == "step_back":
        step_back = await generate_step_back_query(question)
        return [question, step_back]

    # Adaptive Selection logic:
    # 1. If history exists and question has follow-up characteristics -> Coreference
    question_lower = question.lower()
    follow_up_triggers = [
        "give me", "another example", "more examples", "explain step",
        "how does it", "what about it", "what about this", "compare it",
        "why did this", "and what", "also", "explain it", "details on that"
    ]
    is_follow_up = history and any(trigger in question_lower for trigger in follow_up_triggers)

    if is_follow_up:
        rewritten = await rewrite_coreference(question, history)
        return [rewritten]

    # 2. If question is multi-part (contains 'and', 'versus', 'vs', 'difference between')
    multi_part_triggers = [" and ", " versus ", " vs ", "difference between", "how do "]
    is_multi_part = any(trigger in question_lower for trigger in multi_part_triggers) and len(question.split()) > 6

    if is_multi_part:
        return await decompose_sub_queries(question)

    # 3. Default for direct questions: Coreference check if history exists, else pass question directly
    if history:
        rewritten = await rewrite_coreference(question, history)
        return [rewritten]

    return [question]
