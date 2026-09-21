"""
Generation node: produces the final answer grounded in retrieved context.
"""
from __future__ import annotations
import logging
import re
from langchain_core.messages import SystemMessage, HumanMessage, AIMessage

from app.graph.state import GraphState
from app.config import get_settings
from app.rag.context_builder import build_scope_description
from app.database.chat_history import get_thread_messages_bounded

logger = logging.getLogger(__name__)

# Decides whether the answer is grounded in course material (keep citations)
# or conversational/identity/refusal in nature (suppress citations). The LLM
# returns exactly one label; any ambiguity falls back to non-citation.
CITATION_JUDGE_PROMPT = """You classify a previous answer produced by an educational assistant.
Classify it into exactly one category:
- "grounded": the answer explains a topic using the provided course materials or performs a technical task (code, math, definitions) based on those materials.
- "non_grounded": the answer is conversational, a greeting, small talk, identity/system-meta content ("I am an AI assistant..."), a refusal, a scope notice (topic not covered / not unlocked yet), or a request to rephrase.

Answer with EXACTLY one word: grounded or non_grounded. No punctuation, no explanation."""


def _parse_citation_verdict(text: str) -> bool:
    """Parse the judge's output into a keep-citations decision.

    Tolerant of punctuation, markdown, truncation, and verdict prefixes
    ('**grounded**', 'The answer is grounded.'). The negative pattern is
    checked first so 'non-grounded' / 'not grounded' never match the
    positive one. Any ambiguous output KEEPS citations: generation only
    runs for authorized course questions with non-empty context, so the
    deterministic guards already handled the obvious non-grounded cases.
    """
    verdict = (text or "").strip().lower()
    if re.search(r"\bnon[\s_-]?grounded\b|\bnot\s+grounded\b", verdict):
        return False
    if re.search(r"\bgrounded\b", verdict):
        return True
    return True  # ambiguous -> keep citations


def _judge_needs_citations_sync(answer: str) -> bool:
    """Synchronous judge body - run in a thread executor by the async wrapper.

    The judge replaces the previous ~40-entry substring blacklist, which
    wrongly suppressed citations on any answer merely containing a phrase
    like 'not covered' and kept them on unlisted conversational phrasings.

    Failure behaviour: if the judge call errors out, citations are KEPT.
    This is deliberate - the judge is a refinement on top of deterministic
    guards (chitchat flag, empty-context check), so losing it must not
    strip provenance from legitimately grounded answers.
    """
    if not answer or not answer.strip():
        return False
    try:
        from app.utils.llm import get_resilient_llm
        llm = get_resilient_llm(temperature=0.0, max_tokens=256)
        response = llm.invoke([
            SystemMessage(content=CITATION_JUDGE_PROMPT),
            HumanMessage(content=answer[:4000]),
        ])
        raw = str(response.content)
        keep = _parse_citation_verdict(raw)
        logger.info("[Generation] Citation judge verdict: %r -> citations %s", raw.strip()[:60], "kept" if keep else "suppressed")
        return keep
    except Exception as e:
        logger.warning("[Generation] Citation judge failed (%s) - keeping citations.", e)
        return True


async def _judge_needs_citations(answer: str) -> bool:
    """Async wrapper: run the blocking judge call off the event loop."""
    import asyncio
    return await asyncio.get_event_loop().run_in_executor(None, _judge_needs_citations_sync, answer)

async def generation_node(state: GraphState) -> dict:
    """
    Node: generation
    Synthesize an answer using the retrieved context and per-thread conversation history.
    """
    import time
    t0 = time.time()
    question = state['question']
    context = state['context']
    progress = state['student_progress']
    thread_id = state.get('thread_id', '')
    settings = get_settings()
    step_times = dict(state.get('step_times') or {})
    
    logger.info(f"[Generation] Starting generation for thread {thread_id}")
    
    scope_desc = build_scope_description(
        str(progress.get('diploma_id', 'diploma_001')), 
        str(progress.get('group_id') or progress.get('course_id', 'group_001')), 
        progress['current_module'],
        progress.get('current_session', 1)
    )
    
    from app.utils.llm import get_resilient_llm
    llm = get_resilient_llm(
        temperature=settings.groq_temperature,
        max_tokens=settings.groq_max_tokens,
    )
    
    system_prompt = settings.corrective_llm_system_prompt

    # Deterministic language directive: the model self-detecting the question's
    # language intermittently adds unrequested Arabic sections to English
    # answers (observed in production). Compute the language in code instead
    # and append a hard per-request instruction.
    from app.rules.chitchat import is_arabic as _question_is_arabic

    # Language-switch requests ("in arabic", "by arabic", "respond in Arabic")
    # are English text with zero Arabic characters, so is_arabic() alone would
    # miss them — and an "English-only" directive against them makes the model
    # deliberate the contradiction (observed: gpt-oss-120b leaked its whole
    # scratchpad as the answer). Detect the switch request in code and route
    # to the Arabic directive.
    _switch_re = r"\b(?:respond|reply|answer|explain|translate|switch|talk|speak|write)\b.*\bin\s+arabic\b|\bin\s+arabic\s*(?:please|plz)?$|^in\s+arabic$"
    wants_arabic = _question_is_arabic(question) or re.search(
        _switch_re, (question or "").lower().strip()
    )
    if wants_arabic:
        system_prompt += (
            "\n\n5. LANGUAGE DIRECTIVE FOR THIS REQUEST (overrides any earlier language guidance):\n"
            "- The student asked in ARABIC (or explicitly requested an Arabic response). Respond in Arabic.\n"
            "- Keep all technical terminology, code, and keywords in English."
        )
    else:
        system_prompt += (
            "\n\n5. LANGUAGE DIRECTIVE FOR THIS REQUEST (overrides any earlier language guidance):\n"
            "- The student asked in ENGLISH. Respond 100% in English.\n"
            "- Do NOT add Arabic sections, translations, or clarifications of any kind."
        )
    
    # Prepend scope info to context to guide the model
    full_context = f"""{scope_desc}

Here is the retrieved course material:
---
{context}
---"""
    
    messages = [SystemMessage(content=system_prompt)]

    # Retrieve prior conversation history for this specific thread
    if thread_id:
        prior_messages = await get_thread_messages_bounded(thread_id, max_tokens=5000, max_turns=5, exclude_refusals=True)
        for msg in prior_messages:
            if msg['role'] == 'user':
                messages.append(HumanMessage(content=msg['content']))
            elif msg['role'] == 'assistant':
                messages.append(AIMessage(content=msg['content']))

    # Append current question with retrieved context
    messages.append(HumanMessage(content=f"Retrieved Course Context:\n{full_context}\n\nStudent Question: {question}"))
    
    response = await llm.ainvoke(messages)
    answer = str(response.content)
    step_times['generation'] = round((time.time() - t0) * 1000, 1)

    # Canonical not-covered closing, enforced in CODE. The system prompt asks
    # for the "unlocked materials" wording, but the model may paraphrase it
    # (observed: "The provided course materials do not contain a detailed
    # explanation of ..."). When the answer is a not-covered response, strip
    # every phrasing variant of that closing and append the canonical line so
    # the student always sees consistent, accurate wording.
    _nc_variants = (
        r"this topic is not covered"
        r"|isn't detailed in your currently unlocked materials"
        r"|do(?:es)? not contain a detailed (?:explanation|coverage)"
        r"|not covered in your (?:provided course\s+materials|[\w\s]*curriculum)"
        r"|غير مشمول|غير مفصل|غير مغطى|ليست جزءا من"
    )
    if re.search(_nc_variants, answer, re.IGNORECASE):
        _nc_sentence = re.compile(
            r"(?:^|(?<=[.!?\n]))\s*[^.!?\n]*(?:" + _nc_variants + r")[^.!?\n]*[.!?\n]*",
            re.IGNORECASE,
        )
        cleaned = _nc_sentence.sub("", answer).strip()
        canonical_close = (
            "هذا الموضوع غير مفصّل في موادك المتاحة حاليًا — قد يُغطى أو لا يُغطى بتفصيل أكبر في الوحدات القادمة."
            if wants_arabic else
            "This topic isn't detailed in your currently unlocked materials — it may or may not be covered in more depth in your upcoming modules."
        )
        answer = cleaned + ("\n\n" if cleaned else "") + canonical_close
        logger.info("[Generation] Canonical not-covered closing enforced in code.")
    
    # Suppress sources for conversational/identity/refusal answers. Decided by
    # an explicit judge LLM call instead of the former substring blacklist.
    # L1 chitchat already answers directly (no generation happens for it), so
    # here the decision is purely: does the answer explain course material?
    is_non_citation = not await _judge_needs_citations(answer)

    # Also suppress if context is empty or state was marked as chitchat
    if state.get('is_chitchat') or not state.get('context', '').strip():
        is_non_citation = True
        
    cited_ids = [] if is_non_citation else state.get('cited_material_ids', [])
    
    if is_non_citation:
        logger.info("[Generation] Non-material / conversational response detected — suppressed all source citations.")
    
    # Extract token usage
    step_tokens = dict(state.get('step_tokens') or {})
    gen_tokens = {'prompt': 0, 'completion': 0, 'total': 0}
    if hasattr(response, 'usage_metadata') and response.usage_metadata: # type: ignore
        um = response.usage_metadata
        if isinstance(um, dict):
            gen_tokens = {'prompt': um.get('input_tokens', 0), 'completion': um.get('output_tokens', 0), 'total': um.get('total_tokens', 0)}
        elif hasattr(um, 'input_tokens'):
            gen_tokens = {'prompt': getattr(um, 'input_tokens', 0), 'completion': getattr(um, 'output_tokens', 0), 'total': getattr(um, 'total_tokens', 0)}
    elif hasattr(response, 'response_metadata') and isinstance(response.response_metadata, dict):
        rm = response.response_metadata.get('token_usage', {})
        if rm:
            gen_tokens = {'prompt': rm.get('prompt_tokens', 0), 'completion': rm.get('completion_tokens', 0), 'total': rm.get('total_tokens', 0)}

    step_tokens['generation'] = gen_tokens
    token_count = gen_tokens['total']
        
    logger.info("[Generation] Generation complete")
    
    return {
        'answer': answer,
        'token_count': token_count,
        'cited_material_ids': cited_ids,
        'step_times': step_times,
        'step_tokens': step_tokens
    }

