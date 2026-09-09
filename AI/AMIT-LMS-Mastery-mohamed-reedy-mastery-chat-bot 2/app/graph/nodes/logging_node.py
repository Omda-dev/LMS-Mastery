"""
Logging node: asynchronous persistence of chat metrics and gatekeeper blocks.
"""
from __future__ import annotations
import logging
import time

from app.graph.state import GraphState
from app.database.chat_logs import insert_chat_log
from app.database.break_logs import insert_break_log
from app.database.chat_history import insert_chat_turn
from app.config import get_settings

logger = logging.getLogger(__name__)

# Ordered pipeline steps for display
_STEP_ORDER = [
    ('load_progress',  '🗄️  DB: Load Student Progress '),
    ('level1_guard',   '🛡️  Level 1: Deterministic Guard'),
    ('level2_scope',   '🛡️  Level 2: Scope & Rewriter  '),
    ('embedding',      '⚡  CPU: Embed Query           '),
    ('vector_search',  '🔍  DB:  pgvector Search       '),
    ('reranker',       '🔀  CPU: Cross-Encoder Reranker'),
    ('generation',     '🤖  LLM 2: Answer Generation   '),
]


def _print_telemetry_breakdown(step_times: dict, step_tokens: dict, total_ms: float, thread_id: str) -> None:
    """Print a formatted per-step latency and token usage table to terminal."""
    try:
        width = 76
        border = "=" * width
        sub_border = "-" * width
        print(f"\n+{border}+")
        print(f"|  PIPELINE TELEMETRY REPORT  |  Thread: {thread_id[:24]:<24}  |")
        print(f"+{border}+")
        print(f"|  {'Step':<30} {'ms':>7}  {'%':>5}   {'Prompt':>7} {'Compl':>7} {'Total':>7} |")
        print(f"+{sub_border}+")

        accounted_ms = 0.0
        tot_prompt = 0
        tot_compl = 0
        tot_tokens = 0

        for key, label in _STEP_ORDER:
            # Clean emoji for console compatibility
            clean_label = label.replace('🗄️', '[DB]').replace('🛡️', '[SEC]').replace('⚡', '[CPU]').replace('🔍', '[VEC]').replace('🔀', '[RER]').replace('🤖', '[LLM]').replace('⚙️', '[SYS]').strip()
            ms = step_times.get(key, 0.0)
            pct = (ms / total_ms * 100) if total_ms > 0 else 0.0
            
            toks = step_tokens.get(key, {}) if step_tokens else {}
            p_tok = toks.get('prompt', 0)
            c_tok = toks.get('completion', 0)
            t_tok = toks.get('total', p_tok + c_tok)

            tot_prompt += p_tok
            tot_compl += c_tok
            tot_tokens += t_tok

            p_str = f"{p_tok:>7}" if p_tok > 0 else f"{'-':>7}"
            c_str = f"{c_tok:>7}" if c_tok > 0 else f"{'-':>7}"
            t_str = f"{t_tok:>7}" if t_tok > 0 else f"{'-':>7}"

            print(f"|  {clean_label:<30} {ms:>7.0f}ms {pct:>5.1f}%   {p_str} {c_str} {t_str} |")
            accounted_ms += ms

        overhead = max(0.0, total_ms - accounted_ms)
        if overhead > 1:
            pct = overhead / total_ms * 100 if total_ms > 0 else 0.0
            print(f"|  {'[SYS] Overhead / Network':<30} {overhead:>7.0f}ms {pct:>5.1f}%   {'-':>7} {'-':>7} {'-':>7} |")

        print(f"+{border}+")
        print(f"|  {'TOTAL PIPELINE CONSUMPTION':<30} {total_ms:>7.0f}ms {'100.0%':>5}   {tot_prompt:>7} {tot_compl:>7} {tot_tokens:>7} |")
        print(f"+{border}+\n")
    except Exception as pe:
        logger.debug(f"Telemetry print error: {pe}")


async def logging_node(state: GraphState) -> dict:
    """
    Node: logging
    Persist metrics, refusal logs, and per-thread conversation turn in 1 single DB call.
    Then print a detailed per-step latency and token breakdown to the terminal.
    """
    end_time = time.time()
    start_time = state.get('start_time', end_time)
    latency_ms = (end_time - start_time) * 1000
    
    student_id = state['student_id']
    thread_id = state.get('thread_id') or f"thread_{student_id}"
    group_id = state.get('group_id') or state.get('course_id', 'group_001')
    question = state['question']
    answer = state.get('answer', '')
    is_authorized = state.get('is_authorized', False)
    cited_ids = state.get('cited_material_ids', [])
    refusal_category = state.get('refusal_category')
    step_times = state.get('step_times') or {}
    step_tokens = state.get('step_tokens') or {}

    # Print latency & token breakdown to terminal
    _print_telemetry_breakdown(step_times, step_tokens, latency_ms, thread_id)


    # Save complete Q&A interaction in 1 single DB row as JSON
    await insert_chat_turn(
        student_id=student_id,
        thread_id=thread_id,
        group_id=str(group_id),
        user_message=question,
        assistant_message=answer,
        cited_material_ids=cited_ids,
        refusal_category=refusal_category
    )
    
    if not is_authorized:
        # Log refusal
        category = refusal_category or 'out_of_scope'
        decision = state.get('gatekeeper_decision', {})
        reason = decision.get('reason', 'Blocked by gatekeeper')
        
        logger.info(f"[Logging] Recording gatekeeper block for thread {thread_id}")
        await insert_break_log(
            student_id=student_id,
            question=question,
            result='blocked',
            refusal_category=category,
            context=reason
        )
    else:
        # Log successful generation
        settings = get_settings()
        
        logger.info(f"[Logging] Recording successful generation for thread {thread_id}")
        await insert_chat_log(
            student_id=student_id,
            thread_id=thread_id,
            model_version=settings.groq_model,
            token_count=state.get('token_count'),
            latency_ms=latency_ms,
            k_retrieval=state.get('k_retrieval', 0),
            whether_cited=len(cited_ids) > 0,
            cited_material_ids=cited_ids
        )
        
    return {
        'latency_ms': latency_ms
    }
