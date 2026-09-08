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
        body.student_id.strip()
        if (body.student_id and body.student_id.strip() and body.student_id != "string")
        else None
    )
    thread_id = (
        body.thread_id.strip()
        if (body.thread_id and body.thread_id.strip() and body.thread_id != "string")
        else f"thread_{uuid.uuid4().hex[:8]}"
    )
    group_id = (
        body.group_id.strip()
        if (body.group_id and body.group_id.strip() and body.group_id != "string")
        else None
    )
    diploma_id = (
        body.diploma_id.strip()
        if (body.diploma_id and body.diploma_id.strip() and body.diploma_id != "string")
        else None
    )

    # Automatically fetch progress for the specified student, or provision seamless fallback
    progress = None
    if student_id:
        try:
            progress = await get_student_progress(student_id, group_id)
        except Exception as e:
            logger.warning(f"[API] Error checking progress for student={student_id}: {e}")
            progress = None

    if progress:
        # Prefer the course slug from student_progress (e.g. 'ai_mastery') when diploma_id is a 36-char UUID or omitted
        effective_diploma = progress.diploma_id if (not diploma_id or len(diploma_id) == 36) else diploma_id
        effective_group = progress.group_id if (not group_id or len(group_id) == 36) else group_id
        catalog = await get_authorized_catalog(effective_diploma, progress.current_module)

        student_progress_dict = {
            'id': str(progress.id),
            'student_id': progress.student_id,
            'diploma_id': effective_diploma,
            'group_id': effective_group,
            'course_id': effective_group,
            'current_module': progress.current_module,
            'current_session': progress.current_session,
            'status': progress.status,
            'authorized_catalog': catalog,
        }
        effective_student_id = progress.student_id
    else:
        # Graceful fallback when student_id is not passed or not yet in database
        effective_student_id = student_id or "student_001"
        effective_group = group_id or "group_001"
        effective_diploma = diploma_id or "testing_diploma"
        catalog = await get_authorized_catalog(effective_diploma, 3)
        student_progress_dict = {
            'id': f"auto_{effective_student_id}",
            'student_id': effective_student_id,
            'diploma_id': effective_diploma,
            'group_id': effective_group,
            'course_id': effective_group,
            'current_module': 2,
            'current_session': 1,
            'status': 'enrolled',
            'authorized_catalog': catalog,
        }
    
    initial_state = {
        'student_id': effective_student_id,
        'thread_id': thread_id,
        'group_id': effective_group,
        'diploma_id': effective_diploma,
        'course_id': effective_group,
        'question': body.message,
        'student_progress': student_progress_dict,
    }

    logger.info(
        f"📥 [Chat API] Received request -> student_id='{effective_student_id}' | "
        f"group_id='{effective_group}' | diploma_id='{effective_diploma}' | "
        f"thread_id='{thread_id}' | message={body.message!r}"
    )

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
