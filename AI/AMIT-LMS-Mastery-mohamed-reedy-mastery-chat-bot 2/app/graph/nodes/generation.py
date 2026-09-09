"""
Generation node: produces the final answer grounded in retrieved context.
"""
from __future__ import annotations
import logging
from langchain_groq import ChatGroq
from langchain_core.messages import SystemMessage, HumanMessage, AIMessage

from app.graph.state import GraphState
from app.config import get_settings
from app.rag.context_builder import build_scope_description
from app.database.chat_history import get_thread_messages_bounded

logger = logging.getLogger(__name__)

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
    
    # Suppress sources if the answer is conversational, identity-related, or not grounded in materials
    non_citation_indicators = [
        "not covered",
        "is not covered",
        "isn't covered",
        "are not covered",
        "aren't covered",
        "has not been covered",
        "hasn't been covered",
        "not mentioned in",
        "not found in",
        "not present in",
        "not included in",
        "in a later module",
        "in an upcoming module",
        "not in your current authorized scope",
        "not available in your current learning scope",
        "uncovered topic",
        "don't have access to your name",
        "do not have access to your name",
        "don't know your name",
        "do not know your name",
        "don't have access to your personal",
        "do not have access to your personal",
        "i am your mastery educational",
        "i am the mastery educational",
        "mastery educational ai assistant",
        "i am your educational ai assistant",
        "developed specifically to help you",
        "designed to help you",
        "as an ai assistant",
        "as an educational ai",
        "أنا المساعد التعليمي",
        "غير مغطى",
        "لم يتم تغطيتها",
        "غير موجود في المواد",
        "غير مذكور في المواد",
        "لا يتضمن نطاق الدورة",
        "ليس لدي وصول إلى اسمك",
        "لا اعرف اسمك",
    ]
    
    is_non_citation = any(indicator.lower() in answer.lower() for indicator in non_citation_indicators)
    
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

