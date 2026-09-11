"""
Chat endpoint handling LangGraph execution.
"""
from fastapi import APIRouter, Request, HTTPException
import logging
import uuid
import markdown

from app.schemas.chat import ChatRequest, ChatResponse
from app.graph.state import GraphState
from app.database.student_progress import get_student_progress
from app.database.modules_sessions import get_authorized_catalog

logger = logging.getLogger(__name__)

router = APIRouter(prefix="/chat", tags=["Chat"])

@router.post("", response_model=ChatResponse)
async def chat_endpoint(request: Request, body: ChatRequest) -> ChatResponse:
    """
    Process a chat message using the compiled LangGraph pipeline.
    Automatically resolves and injects student progress so any user request succeeds seamlessly.
    """
    graph = request.app.state.graph
    
    student_id = (
        body.student_id
        if (body.student_id and body.student_id.strip() and body.student_id != "string")
        else "student_002"
    )
    thread_id = (
        body.thread_id
        if (body.thread_id and body.thread_id.strip() and body.thread_id != "string")
        else f"thread_{uuid.uuid4().hex[:8]}"
    )
    raw_group = (
        body.group_name
        or body.group
        or body.group_id
        or ""
    ).strip()
    group_id = raw_group if (raw_group and raw_group != "string") else "group_001"

    valid_id = body.diploma_id.strip() if (body.diploma_id and body.diploma_id.strip() and body.diploma_id.strip() != "string") else None
    valid_name = (
        body.diploma_name.strip() if (body.diploma_name and body.diploma_name.strip() and body.diploma_name.strip() != "string")
        else body.diploma.strip() if (body.diploma and body.diploma.strip() and body.diploma.strip() != "string")
        else None
    )
    raw_diploma = valid_id or valid_name
    from app.database.student_progress import normalize_diploma_id
    diploma_id = normalize_diploma_id(raw_diploma)
    diploma_name = valid_name or (diploma_id.replace('_', ' ').replace('-', ' ').title() if diploma_id else "Unassigned")

    # Automatically fetch or provision student progress
    try:
        progress = await get_student_progress(student_id, str(group_id), diploma_id=diploma_id)
    except Exception as e:
        logger.warning(f"[API] Error checking progress for {student_id}: {e}")
        progress = None

    if progress:
        norm_diploma = normalize_diploma_id(progress.diploma_id or diploma_id) or "unassigned"
        from app.database.modules_sessions import get_diploma_syllabus_partitioned
        syllabus_partition = await get_diploma_syllabus_partitioned(norm_diploma, progress.current_module) if norm_diploma != "unassigned" else {}
        student_progress_dict = {
            'id': str(progress.id),
            'student_id': progress.student_id,
            'diploma_id': norm_diploma,
            'diploma_name': diploma_name,
            'group_id': progress.group_id,
            'course_id': progress.group_id,
            'current_module': progress.current_module,
            'current_session': progress.current_session,
            'status': progress.status,
            'authorized_catalog': syllabus_partition.get('unlocked', []),
            'locked_future_catalog': syllabus_partition.get('locked_future', []),
        }
    else:
        # Automatic fallback progress for any user/student so the API never crashes
        norm_diploma = normalize_diploma_id(diploma_id)
        from app.database.modules_sessions import get_diploma_syllabus_partitioned
        syllabus_partition = await get_diploma_syllabus_partitioned(norm_diploma, 1) if norm_diploma else {}
        student_progress_dict = {
            'id': f"auto_{student_id}",
            'student_id': student_id,
            'diploma_id': norm_diploma or "unassigned",
            'diploma_name': diploma_name,
            'group_id': group_id,
            'course_id': group_id,
            'current_module': 1,
            'current_session': 1,
            'status': 'enrolled' if norm_diploma else 'unregistered',
            'authorized_catalog': syllabus_partition.get('unlocked', []),
            'locked_future_catalog': syllabus_partition.get('locked_future', []),
        }
    
    initial_state = {
        'student_id': student_id,
        'thread_id': thread_id,
        'group_id': group_id,
        'diploma_id': student_progress_dict['diploma_id'],
        'diploma_name': student_progress_dict.get('diploma_name', diploma_name),
        'course_id': group_id,
        'question': body.message,
        'student_progress': student_progress_dict,
    }
    
    try:
        final_state = await graph.ainvoke(initial_state)
    except Exception as e:
        logger.error(f"Graph execution failed: {e}")
        raise HTTPException(status_code=400, detail=str(e))

    raw_answer = final_state.get('answer', 'An error occurred generating the response.')
    try:
        html_answer = markdown.markdown(raw_answer, extensions=['extra', 'nl2br'])
    except Exception as me:
        logger.warning(f"Failed to parse markdown to HTML: {me}")
        html_answer = raw_answer
        
    return ChatResponse(
        thread_id=thread_id,
        answer=html_answer,
        output=html_answer,
        reply=html_answer,
        response=html_answer,
        authorized=final_state.get('is_authorized', False),
        cited_material_ids=final_state.get('cited_material_ids', []),
        sources=final_state.get('cited_material_ids', []),
        refusal_category=final_state.get('refusal_category'),
        retrieval_count=final_state.get('k_retrieval', 0),
        latency_ms=final_state.get('latency_ms')
    )

from app.database.chat_history import get_student_threads, get_thread_messages

@router.get("/threads")
async def list_student_threads(student_id: str, group_id: str = "group_001"):
    """
    Get list of recent chat thread IDs for a student and group.
    """
    threads = await get_student_threads(student_id, group_id)
    return {"threads": threads}


@router.get("/history")
async def get_thread_history_endpoint(thread_id: str):
    """
    Get full message history for a specific thread_id.
    """
    messages = await get_thread_messages(thread_id)
    return {"thread_id": thread_id, "messages": messages}
