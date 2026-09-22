import uuid
import asyncio
import json
import logging
from typing import Optional, List, Dict, Any, Union, Tuple
from datetime import datetime
from fastapi import APIRouter, Depends, HTTPException, Query, status
from fastapi.responses import StreamingResponse
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.database import get_db, SessionLocal
from app.api.deps import get_current_instructor
from app.models.user import User
from app.models.question import Question, QuestionStatus, QuestionAudit, QuestionType
from app.models.exam import Exam
from app.workflows.question_generator import run_question_generation_workflow
from app.workflows.question_regenerator import run_question_regeneration_workflow
from app.services.mark_allocator import allocate_integer_marks

logger = logging.getLogger(__name__)

router = APIRouter(prefix="/question-bank", tags=["Question Bank"])

class SessionConfigItem(BaseModel):
    session_id: Optional[str] = Field(None, example="1_0")
    id: Optional[str] = Field(None, example="1_0")
    session_name: Optional[str] = Field(None, example="General")
    name: Optional[str] = Field(None, example="General")
    module_id: Optional[str] = Field(None, example="1")
    weight: Optional[Union[int, float]] = Field(50, example=50)
    easy: Optional[int] = Field(0, example=2)
    normal: Optional[int] = Field(0, example=2)
    hard: Optional[int] = Field(0, example=1)

class ModuleConfigItem(BaseModel):
    module_id: Optional[str] = Field(None, example="1")
    id: Optional[str] = Field(None, example="1")
    module_name: Optional[str] = Field(None, example="Generative AI Overview")
    name: Optional[str] = Field(None, example="Generative AI Overview")
    weight: Optional[Union[int, float]] = Field(50, example=50)
    easy: Optional[int] = Field(0, example=2)
    normal: Optional[int] = Field(0, example=2)
    hard: Optional[int] = Field(0, example=1)
    sessions: Optional[List[SessionConfigItem]] = Field(default_factory=list)
    session_ids: Optional[List[str]] = Field(default_factory=list)

class DirectGenerationRequest(BaseModel):
    diploma_id: Optional[str] = Field("ai_mastery", example="ai_mastery")
    
    # 1. Multi-Module & Multi-Session Items
    modules: Optional[List[ModuleConfigItem]] = Field(default=None)
    items: Optional[List[SessionConfigItem]] = Field(default=None)
    session_breakdown: Optional[Dict[str, Dict[str, Any]]] = Field(default=None)
    module_breakdown: Optional[Dict[str, Dict[str, Any]]] = Field(default=None)
    
    # 2. Module & Session ID lists (flexible naming)
    selected_module_ids: Optional[List[str]] = Field(default=None, example=["1", "2"])
    module_ids: Optional[List[str]] = Field(default=None, example=["1", "2"])
    selected_session_ids: Optional[List[str]] = Field(default=None, example=["1_0", "2_1"])
    session_ids: Optional[List[str]] = Field(default=None, example=["1_0", "2_1"])
    
    # 3. Marks & Questions
    total_grade: Optional[int] = Field(default=None, gt=0, le=100, example=10)
    total_marks: Optional[int] = Field(default=None, gt=0, le=100, example=10)
    total_questions: Optional[int] = Field(default=None, gt=0, le=100, example=10)
    question_types: Optional[List[str]] = Field(default=None, example=["mcq", "true_false", "essay", "coding"])
    question_type_counts: Optional[Dict[str, int]] = Field(
        default=None,
        example={"single_choice": 10, "multiple_response": 5, "true_false": 5, "short_answer": 5, "numeric": 3, "code": 2}
    )
    
    difficulty_distribution: Optional[Dict[str, Union[int, float, str]]] = Field(
        default=None, example={"easy": 6, "normal": 3, "hard": 1}
    )
    difficulty_breakdown: Optional[Dict[str, Dict[str, int]]] = Field(
        default=None,
        example={
            "easy": {"mcq": 4, "true_false": 2},
            "normal": {"mcq": 2, "true_false": 1},
            "hard": {"mcq": 1, "true_false": 0}
        }
    )
    
    # 4. Coding & Language Configuration
    coding_language: Optional[str] = Field(
        default=None,
        example="javascript",
        description="Target programming language for coding questions ('python', 'javascript', 'php'). If omitted, dynamically inferred from topic context."
    )
    language: Optional[str] = Field(
        default="en",
        example="en",
        description="Question natural language (strictly 'en' for English). If a programming language name ('javascript', 'php') is passed, it is routed to coding_language."
    )

class GenerateCodingQuestionRequest(BaseModel):
    diploma_id: Optional[str] = Field("ai_mastery", example="ai_mastery")
    module_id: Optional[str] = Field("1", example="1")
    session_id: Optional[str] = Field("1", example="1")
    topic: Optional[str] = Field("dictionaries", example="dictionaries", description="Programming concept e.g. 'dictionaries', 'OOP inheritance', 'list comprehension', 'loops'")
    difficulty: Optional[str] = Field("normal", example="normal", description="'easy', 'normal', or 'hard'")
    total_questions: Optional[int] = Field(1, example=1, ge=1, le=10)
    marks: Optional[int] = Field(5, example=5, ge=1, le=100)

class AllocateMarksRequest(BaseModel):
    total_marks: Optional[int] = Field(None, gt=0, example=40, description="Total marks for the assessment")
    total_grade: Optional[int] = Field(None, gt=0, example=40, description="Alias for total_marks")
    difficulty_counts: Dict[str, int] = Field(
        ...,
        example={"easy": 3, "normal": 5, "hard": 2},
        description="Question count per difficulty tier: easy, normal, hard"
    )

class MarkAllocationItem(BaseModel):
    difficulty: str
    mark: int

class AllocateMarksResponse(BaseModel):
    total_marks: int
    total_questions: int
    difficulty_counts: Dict[str, int]
    allocations: List[MarkAllocationItem]
    summary: Optional[Dict[str, Any]] = None

@router.post("/allocate-marks", response_model=AllocateMarksResponse)
def allocate_marks_endpoint(payload: AllocateMarksRequest):
    """
    Lightweight, stateless, side-effect-free marks allocation endpoint for LMS Assessment Form Assembly.
    Directly uses the existing allocate_integer_marks() logic without generating questions,
    calling the LLM, querying RAG documents, or creating/updating Question Bank rows.
    """
    target_marks = payload.total_marks or payload.total_grade
    if not target_marks or target_marks <= 0:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail="total_marks must be an integer greater than 0."
        )

    # Normalize difficulty keys to lower-case
    raw_counts = payload.difficulty_counts or {}
    normalized_counts: Dict[str, int] = {
        "easy": 0,
        "normal": 0,
        "hard": 0
    }
    for k, v in raw_counts.items():
        k_clean = str(k).strip().lower()
        if k_clean == "medium":
            k_clean = "normal"
        if k_clean in normalized_counts:
            try:
                normalized_counts[k_clean] = max(0, int(v))
            except (ValueError, TypeError):
                raise HTTPException(
                    status_code=status.HTTP_400_BAD_REQUEST,
                    detail=f"Difficulty count for '{k}' must be an integer."
                )

    total_questions = sum(normalized_counts.values())
    if total_questions <= 0:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail="Sum of difficulty counts must be at least 1 question."
        )

    if target_marks < total_questions:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail=f"Total marks ({target_marks}) cannot be less than total number of questions ({total_questions}). Each question requires at least 1 mark."
        )

    try:
        raw_allocations = allocate_integer_marks(
            total_questions=total_questions,
            difficulty_counts=normalized_counts,
            total_grade=target_marks
        )
    except ValueError as e:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail=str(e)
        )

    allocations = [MarkAllocationItem(difficulty=d, mark=m) for d, m in raw_allocations]

    summary = {}
    for diff in ["easy", "normal", "hard"]:
        diff_marks = [m for d, m in raw_allocations if d == diff]
        summary[diff] = {
            "count": len(diff_marks),
            "total_marks": sum(diff_marks),
            "marks_per_question": diff_marks
        }

    return AllocateMarksResponse(
        total_marks=target_marks,
        total_questions=total_questions,
        difficulty_counts=normalized_counts,
        allocations=allocations,
        summary=summary
    )

@router.get("")
def query_question_bank(
    status: Optional[str] = Query("approved", description="Filter by status: 'approved', 'draft', 'all'"),
    module_id: Optional[str] = None,
    session_id: Optional[str] = None,
    difficulty: Optional[str] = None,
    type: Optional[str] = None,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Returns questions stored in the central Question Bank repository directly from local PostgreSQL / DB.
    """
    from app.services.postgres_service import get_postgres_question_bank_items, get_postgres_client

    if get_postgres_client():
        pg_items = get_postgres_question_bank_items(
            difficulty=difficulty,
            q_type=type,
            module_id=module_id,
            status=status if status and status != "all" else "approved"
        )
        if pg_items is not None and len(pg_items) > 0:
            return {
                "total": len(pg_items),
                "count": len(pg_items),
                "status_filter": status,
                "questions": pg_items
            }

    query = db.query(Question)

    if status and status != "all":
        query = query.filter(Question.status == status)
    if module_id:
        query = query.filter(Question.module_id == module_id)
    if session_id:
        query = query.filter(Question.session_id == session_id)
    if difficulty:
        query = query.filter(Question.difficulty == difficulty)
    if type:
        query = query.filter(Question.type == type)

    questions = query.order_by(Question.created_at.desc()).all()
    return {
        "total": len(questions),
        "count": len(questions),
        "status_filter": status,
        "questions": questions
    }

def _prepare_generation_blueprint(
    payload: DirectGenerationRequest,
    instructor: User
) -> Tuple[Exam, int, int, List[str], List[str]]:
    """Helper to parse and normalize direct generation requests into an internal blueprint exam representation."""
    # 1. Normalize multi-module, multi-session items
    mod_ids = list(dict.fromkeys([str(m) for m in (payload.selected_module_ids or payload.module_ids or []) if m]))
    sess_ids = list(dict.fromkeys([str(s) for s in (payload.selected_session_ids or payload.session_ids or []) if s]))
    unified_sb: Dict[str, Dict[str, Any]] = {}
    unified_mb: Dict[str, Dict[str, Any]] = {}

    if payload.modules:
        for m in payload.modules:
            m_dict = m.model_dump() if hasattr(m, "model_dump") else (m.dict() if hasattr(m, "dict") else dict(m))
            m_id = str(m_dict.get("module_id") or m_dict.get("id") or "")
            if not m_id:
                continue
            if m_id not in mod_ids:
                mod_ids.append(m_id)

            m_weight = float(m_dict.get("weight", 50) or 50)
            m_easy = int(m_dict.get("easy", 0) or 0)
            m_normal = int(m_dict.get("normal", 0) or 0)
            m_hard = int(m_dict.get("hard", 0) or 0)

            m_sess_ids = [str(s) for s in (m_dict.get("session_ids") or []) if s]

            for s in m_dict.get("sessions", []) or []:
                s_dict = s.model_dump() if hasattr(s, "model_dump") else (s.dict() if hasattr(s, "dict") else dict(s))
                s_id = str(s_dict.get("session_id") or s_dict.get("id") or "")
                if not s_id:
                    continue
                if s_id not in m_sess_ids:
                    m_sess_ids.append(s_id)
                if s_id not in sess_ids:
                    sess_ids.append(s_id)
                unified_sb[s_id] = {
                    "sessionId": s_id,
                    "session_id": s_id,
                    "module_id": str(s_dict.get("module_id") or m_id),
                    "name": s_dict.get("session_name") or s_dict.get("name") or f"Session {s_id}",
                    "weight": float(s_dict.get("weight", 50) or 50),
                    "easy": int(s_dict.get("easy", 0) or 0),
                    "normal": int(s_dict.get("normal", 0) or 0),
                    "hard": int(s_dict.get("hard", 0) or 0)
                }

            for sid in m_sess_ids:
                if sid not in sess_ids:
                    sess_ids.append(sid)

            unified_mb[m_id] = {
                "module_id": m_id,
                "name": m_dict.get("module_name") or m_dict.get("name") or f"Module {m_id}",
                "weight": m_weight,
                "easy": m_easy,
                "normal": m_normal,
                "hard": m_hard,
                "session_ids": m_sess_ids
            }

    if payload.items:
        for it in payload.items:
            it_dict = it.model_dump() if hasattr(it, "model_dump") else (it.dict() if hasattr(it, "dict") else dict(it))
            s_id = str(it_dict.get("session_id") or it_dict.get("id") or "")
            m_id = str(it_dict.get("module_id") or "")
            if not s_id:
                continue
            if m_id and m_id not in mod_ids:
                mod_ids.append(m_id)
            if s_id not in sess_ids:
                sess_ids.append(s_id)
            unified_sb[s_id] = {
                "sessionId": s_id,
                "session_id": s_id,
                "module_id": m_id or (mod_ids[0] if mod_ids else "1"),
                "name": it_dict.get("session_name") or it_dict.get("name") or f"Session {s_id}",
                "weight": float(it_dict.get("weight", 50) or 50),
                "easy": int(it_dict.get("easy", 0) or 0),
                "normal": int(it_dict.get("normal", 0) or 0),
                "hard": int(it_dict.get("hard", 0) or 0)
            }

    if payload.session_breakdown:
        for s_id, s_cfg in payload.session_breakdown.items():
            s_str = str(s_id)
            if s_str not in sess_ids:
                sess_ids.append(s_str)
            m_id = str(s_cfg.get("module_id") or "")
            if m_id and m_id not in mod_ids:
                mod_ids.append(m_id)
            unified_sb[s_str] = {
                "sessionId": s_str,
                "session_id": s_str,
                "module_id": m_id or (mod_ids[0] if mod_ids else "1"),
                "name": s_cfg.get("name") or f"Session {s_str}",
                "weight": float(s_cfg.get("weight", 50) or 50),
                "easy": int(s_cfg.get("easy", 0) or 0),
                "normal": int(s_cfg.get("normal", 0) or 0),
                "hard": int(s_cfg.get("hard", 0) or 0)
            }

    if payload.module_breakdown:
        for m_id, m_cfg in payload.module_breakdown.items():
            m_str = str(m_id)
            if m_str not in mod_ids:
                mod_ids.append(m_str)
            m_sess = [str(s) for s in (m_cfg.get("session_ids") or []) if s]
            for sid in m_sess:
                if sid not in sess_ids:
                    sess_ids.append(sid)
            unified_mb[m_str] = {
                "module_id": m_str,
                "name": m_cfg.get("name") or f"Module {m_str}",
                "weight": float(m_cfg.get("weight", 50) or 50),
                "easy": int(m_cfg.get("easy", 0) or 0),
                "normal": int(m_cfg.get("normal", 0) or 0),
                "hard": int(m_cfg.get("hard", 0) or 0),
                "session_ids": m_sess
            }

    sess_easy = sum(int(s.get("easy", 0) or 0) for s in unified_sb.values())
    sess_norm = sum(int(s.get("normal", 0) or 0) for s in unified_sb.values())
    sess_hard = sum(int(s.get("hard", 0) or 0) for s in unified_sb.values())
    sess_total_q = sess_easy + sess_norm + sess_hard

    mod_easy = sum(int(m.get("easy", 0) or 0) for m in unified_mb.values())
    mod_norm = sum(int(m.get("normal", 0) or 0) for m in unified_mb.values())
    mod_hard = sum(int(m.get("hard", 0) or 0) for m in unified_mb.values())
    mod_total_q = mod_easy + mod_norm + mod_hard

    effective_total_q = mod_total_q if mod_total_q > 0 else sess_total_q

    final_total_q = payload.total_questions or (effective_total_q if effective_total_q > 0 else 10)
    if effective_total_q > 0:
        final_total_q = effective_total_q

    final_grade = payload.total_grade or payload.total_marks or max(20, final_total_q)
    if final_grade < final_total_q:
        final_grade = final_total_q

    diff_dist = payload.difficulty_distribution
    if mod_total_q > 0:
        diff_dist = {"easy": mod_easy, "normal": mod_norm, "hard": mod_hard}
    elif sess_total_q > 0:
        diff_dist = {"easy": sess_easy, "normal": sess_norm, "hard": sess_hard}
    elif not diff_dist and payload.difficulty_breakdown:
        diff_dist = {
            d: sum(counts.values()) for d, counts in payload.difficulty_breakdown.items()
        }
    if not diff_dist:
        diff_dist = {"easy": final_total_q}

    q_types = payload.question_types
    if not q_types and payload.difficulty_breakdown:
        derived_types = set()
        for _, counts in payload.difficulty_breakdown.items():
            for t, c in counts.items():
                if c > 0:
                    derived_types.add(t)
        q_types = list(derived_types)
    TYPE_MAP = {
        "single_choice": "mcq",
        "multiple_response": "mcq",
        "true_false": "true_false",
        "short_answer": "essay",
        "open_response": "essay",
        "numeric": "essay",
        "code": "coding",
        "mcq": "mcq",
        "essay": "essay",
        "coding": "coding"
    }
    if not q_types:
        q_types = ["mcq", "true_false", "essay", "coding"]
    if payload.question_type_counts:
        active_q_types = [k for k, v in payload.question_type_counts.items() if v and int(v) > 0]
        if active_q_types:
            q_types = active_q_types
    q_types = list(dict.fromkeys([TYPE_MAP.get(str(t).lower(), str(t).lower()) for t in q_types]))

    meta_info = {}
    if payload.difficulty_breakdown:
        meta_info["difficulty_breakdown"] = payload.difficulty_breakdown
    if unified_sb:
        meta_info["session_breakdown"] = unified_sb
    if unified_mb:
        meta_info["module_breakdown"] = unified_mb
    if payload.question_type_counts:
        qtype_sum = sum(int(v or 0) for v in payload.question_type_counts.values())
        if qtype_sum > 0 and final_total_q > 0 and qtype_sum != final_total_q:
            raise HTTPException(
                status_code=status.HTTP_400_BAD_REQUEST,
                detail=f"Difficulty counts ({final_total_q}) must match question-type counts ({qtype_sum})."
            )
        meta_info["question_type_counts"] = payload.question_type_counts

    if not mod_ids:
        mod_ids = ["1"]

    target_coding_lang = payload.coding_language
    if not target_coding_lang and payload.language:
        lang_clean = str(payload.language).strip().lower()
        if lang_clean not in ["en", "ar"]:
            target_coding_lang = lang_clean
    if target_coding_lang:
        meta_info["coding_language"] = target_coding_lang.lower()

    # Create an internal blueprint exam representation to drive the deterministic distribution workflow
    blueprint = Exam(
        id=f"qb-gen-{uuid.uuid4()}",
        diploma_id=payload.diploma_id or instructor.diploma_id or "ai_mastery",
        title="Direct Question Bank Generation",
        total_questions=final_total_q,
        total_grade=final_grade,
        difficulty_distribution=diff_dist,
        resolved_difficulty_counts=diff_dist,
        assigned_group_ids=["group_001"],
        selected_module_ids=mod_ids,
        selected_session_ids=sess_ids,
        question_types=q_types,
        created_by=instructor.id,
        meta_info=meta_info,
        status="draft"
    )
    if target_coding_lang:
        setattr(blueprint, "coding_language", target_coding_lang.lower())

    return blueprint, final_total_q, final_grade, mod_ids, sess_ids

def _format_generated_questions(generated_questions: List[Question]) -> List[Dict[str, Any]]:
    """Helper to convert generated Question model instances into standardized response dictionaries."""
    formatted_questions = []
    for idx, q in enumerate(generated_questions):
        sub_val = getattr(q, "subtype", None)
        ans_val = q.answer
        if sub_val == "multiple_response":
            if isinstance(ans_val, list):
                parsed_ans = ans_val
            elif isinstance(ans_val, str):
                try:
                    loaded = json.loads(ans_val)
                    if isinstance(loaded, list):
                        parsed_ans = loaded
                    else:
                        parsed_ans = [s.strip() for s in ans_val.split(";") if s.strip()]
                except Exception:
                    parsed_ans = [s.strip() for s in ans_val.split(";") if s.strip()]
            else:
                parsed_ans = []
            ans_val = parsed_ans

        formatted_questions.append({
            "task_index": idx + 1,
            "id": str(q.id),
            "module_id": str(q.module_id),
            "session_id": str(q.session_id) if q.session_id else None,
            "type": str(q.type),
            "subtype": sub_val,
            "difficulty": str(q.difficulty),
            "language": "en",
            "mark": int(q.mark or 1),
            "question_text": q.question_text,
            "answer": ans_val,
            "options": q.options if q.options else [],
            "explanation": q.explanation,
            "rubric": getattr(q, "rubric", None),
            "coding_config": getattr(q, "coding_config", None),
            "source_chunk_ids": getattr(q, "source_chunk_ids", None) or (q.meta_info.get("source_chunk_ids") if getattr(q, "meta_info", None) and isinstance(q.meta_info, dict) else []) or [],
            "status": str(q.status),
            "created_at": q.created_at.isoformat() if getattr(q, "created_at", None) else None
        })
    return formatted_questions

@router.post("/generate", status_code=status.HTTP_201_CREATED)
def generate_questions_directly_to_bank(
    payload: DirectGenerationRequest,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Generates grounded candidate questions from course documents directly into the Question Bank
    and returns full question details in JSON.
    """
    blueprint, final_total_q, final_grade, mod_ids, sess_ids = _prepare_generation_blueprint(payload, instructor)
    is_sqlite = db and hasattr(db, "bind") and "sqlite" in str(getattr(db.bind, "url", ""))
    if is_sqlite:
        db.add(blueprint)
        db.flush()

    try:
        generated_questions = run_question_generation_workflow(
            db=db,
            instructor=instructor,
            exam=blueprint
        )

        formatted_questions = _format_generated_questions(generated_questions)

        return {
            "status": "success",
            "message": f"Successfully generated {len(formatted_questions)} questions into Question Bank.",
            "request_summary": {
                "diploma_id": blueprint.diploma_id,
                "total_questions": final_total_q,
                "total_grade": final_grade,
                "modules_covered": mod_ids,
                "sessions_covered": sess_ids or ["(all sessions)"],
                "difficulty_breakdown": payload.difficulty_breakdown
            },
            "total_generated": len(formatted_questions),
            "questions": formatted_questions
        }
    except Exception as e:
        import traceback
        traceback.print_exc()
        raise HTTPException(status_code=500, detail=f"Question Bank generation failed: {str(e)}")

@router.post("/generate-stream")
@router.post("/generate/stream")
async def generate_questions_stream(
    payload: DirectGenerationRequest,
    instructor: User = Depends(get_current_instructor)
):
    """
    Streams real-time question generation progress updates via Server-Sent Events (SSE: text/event-stream).
    Emits granular progress events across the full lifecycle:
      - 'init' (5%): Input validation & authorization
      - 'planning' (15%): Pedagogical distribution planning across modules & sessions
      - 'rag_retrieval' / 'rag_retrieved' (20-40%): Scope-based course context and question bank candidates retrieval
      - 'llm_generating' / 'question_prepared' (40-65%): Candidate question generation and schema normalization
      - 'vector_embeddings' (70%): Batch vector embeddings computation
      - 'deduplication_collision' / 'novelty_verified' (75-85%): Similarity checks and deduplication regenerations
      - 'persisting' / 'persisted' (90-98%): Direct PostgreSQL database persistence
      - 'completed' (100%): Final event including full formatted questions list and generation summary
      - 'error': If any unrecoverable error occurs
    """
    blueprint, final_total_q, final_grade, mod_ids, sess_ids = _prepare_generation_blueprint(payload, instructor)

    loop = asyncio.get_running_loop()
    queue = asyncio.Queue()
    sentinel = object()

    def progress_callback(event: Dict[str, Any]):
        loop.call_soon_threadsafe(queue.put_nowait, event)

    def worker():
        worker_db = SessionLocal()
        try:
            worker_instructor = None
            if instructor and getattr(instructor, "id", None):
                try:
                    worker_instructor = worker_db.query(User).filter(User.id == instructor.id).first()
                except Exception:
                    worker_db.rollback()
                    worker_instructor = instructor
            if not worker_instructor:
                worker_instructor = instructor

            is_sqlite = worker_db and hasattr(worker_db, "bind") and "sqlite" in str(getattr(worker_db.bind, "url", ""))
            if is_sqlite:
                worker_db.add(blueprint)
                worker_db.flush()

            generated_questions = run_question_generation_workflow(
                db=worker_db,
                instructor=worker_instructor,
                exam=blueprint,
                progress_callback=progress_callback
            )
            formatted_questions = _format_generated_questions(generated_questions)

            # Emit final completed event containing full question objects
            loop.call_soon_threadsafe(queue.put_nowait, {
                "status": "completed",
                "progress": 100,
                "message": f"Successfully generated {len(formatted_questions)} questions into Question Bank.",
                "request_summary": {
                    "diploma_id": blueprint.diploma_id,
                    "total_questions": final_total_q,
                    "total_grade": final_grade,
                    "modules_covered": mod_ids,
                    "sessions_covered": sess_ids or ["(all sessions)"],
                    "difficulty_breakdown": payload.difficulty_breakdown
                },
                "total_generated": len(formatted_questions),
                "questions": formatted_questions
            })
        except Exception as e:
            logger.error(f"Streaming question generation failed: {e}", exc_info=True)
            loop.call_soon_threadsafe(queue.put_nowait, {
                "status": "error",
                "progress": 100,
                "message": f"Question Bank generation failed: {str(e)}"
            })
        finally:
            try:
                worker_db.close()
            except Exception:
                pass
            loop.call_soon_threadsafe(queue.put_nowait, sentinel)

    async def sse_event_generator():
        asyncio.create_task(asyncio.to_thread(worker))
        try:
            while True:
                item = await queue.get()
                if item is sentinel:
                    queue.task_done()
                    break
                queue.task_done()
                yield f"data: {json.dumps(item)}\n\n"
        except asyncio.CancelledError:
            # Client disconnected
            pass

    return StreamingResponse(
        sse_event_generator(),
        media_type="text/event-stream",
        headers={
            "Cache-Control": "no-cache",
            "Connection": "keep-alive",
            "X-Accel-Buffering": "no"
        }
    )

@router.post("/generate-coding", status_code=status.HTTP_201_CREATED)
def generate_coding_questions_endpoint(
    payload: GenerateCodingQuestionRequest,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Dedicated endpoint for generating verified Python coding questions grounded on W3Schools
    canonical patterns with zero third-party API dependencies. Every draft is verified by
    independent LLM mental-trace simulation (blind to the claimed expected outputs) and
    auto-regenerated on mismatch; the curated pre-verified problem is shipped when the LLM
    is unavailable. Verification details are stored per question in coding_config.
    """
    from app.workflows.coding_question_generator import generate_verified_coding_questions

    inst_id = "instructor-1"
    if instructor:
        try:
            inst_id = str(getattr(instructor, "id", "instructor-1"))
        except Exception:
            inst_id = "instructor-1"

    try:
        questions = generate_verified_coding_questions(
            topic=payload.topic or "functions",
            difficulty=payload.difficulty or "normal",
            count=payload.total_questions or 1,
            module_id=payload.module_id or "1",
            session_id=payload.session_id or "1",
            diploma_id=payload.diploma_id or "ai_mastery",
            marks=payload.marks or 5,
            db=db,
            instructor_id=inst_id
        )
        return {
            "status": "success",
            "message": f"Successfully generated and verified {len(questions)} coding question(s).",
            "topic": payload.topic,
            "difficulty": payload.difficulty,
            "total_generated": len(questions),
            "questions": questions
        }
    except Exception as e:
        import traceback
        traceback.print_exc()
        raise HTTPException(status_code=500, detail=f"Coding question generation failed: {str(e)}")

@router.post("/{question_id}/approve")
def approve_bank_question(
    question_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Approves a draft question in the Question Bank.
    """
    q = db.get(Question, question_id)
    if not q:
        raise HTTPException(status_code=404, detail="Question Bank item not found.")

    q.status = QuestionStatus.APPROVED
    q.approved_by = instructor.id
    q.approved_at = datetime.utcnow()

    audit = QuestionAudit(
        question_id=q.id,
        action="approved",
        performed_by=instructor.id
    )
    db.add(audit)
    db.commit()
    db.refresh(q)

    return {
        "message": "Question approved in Question Bank.",
        "question_id": q.id,
        "status": q.status
    }

@router.post("/{question_id}/reject")
def reject_bank_question(
    question_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Rejects/archives a question in the Question Bank.
    """
    q = db.get(Question, question_id)
    if not q:
        raise HTTPException(status_code=404, detail="Question Bank item not found.")

    q.status = QuestionStatus.REJECTED

    audit = QuestionAudit(
        question_id=q.id,
        action="rejected",
        performed_by=instructor.id
    )
    db.add(audit)
    db.commit()
    db.refresh(q)

    return {
        "message": "Question marked as rejected.",
        "question_id": q.id,
        "status": q.status
    }

@router.post("/{question_id}/regenerate")
def ai_regenerate_bank_question(
    question_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    AI regeneration directly from an existing Question Bank question.
    CRITICAL RULE: Does NOT overwrite the approved question!
    Creates a NEW DRAFT version for review while keeping the original approved item intact.
    """
    question = db.get(Question, question_id)
    if not question:
        raise HTTPException(status_code=404, detail="Question Bank item not found.")

    try:
        draft_replacement = run_question_regeneration_workflow(
            db=db,
            instructor=instructor,
            question_id=question_id
        )
        return {
            "message": "Generated new draft replacement from Question Bank item.",
            "original_approved_id": question.id,
            "new_draft_id": draft_replacement.id,
            "status": draft_replacement.status,
            "draft_question": draft_replacement
        }
    except Exception as e:
        raise HTTPException(status_code=500, detail=f"Regeneration failed: {str(e)}")
