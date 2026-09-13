import os
import uuid
from typing import List, Dict, Any, Union, Optional
from fastapi import APIRouter, Depends, HTTPException, status, Query
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.database import get_db
from app.api.deps import get_current_instructor
from app.models.user import User, Diploma, Group, Module, Session as CourseSession
from app.models.document import Document
from app.models.exam import Exam
from app.models.question import Question
from app.workflows.question_generator import run_question_generation_workflow
from app.services.postgres_service import (
    fetch_postgres_modules_and_sessions,
    fetch_postgres_documents,
    fetch_postgres_groups,
    list_postgres_exams,
    create_postgres_exam,
    get_postgres_exam,
    get_postgres_client
)

router = APIRouter(prefix="/exams", tags=["Exams"])

@router.get("/meta/options", include_in_schema=False)
def get_exam_creation_options(
    diploma_id: Optional[str] = Query(None, description="Optional custom diploma ID"),
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Returns available diploma, groups, modules, sessions, and files for dynamic UI population.
    Queries PostgreSQL when connected, with in-memory fallback.
    """
    target_diploma = diploma_id or instructor.diploma_id or "ai_mastery"
    
    diploma = None
    try:
        diploma = db.get(Diploma, target_diploma)
    except Exception:
        db.rollback()
        diploma = None

    if not diploma:
        try:
            diploma = db.query(Diploma).first()
        except Exception:
            db.rollback()
            diploma = None

    groups = fetch_postgres_groups(target_diploma)
    if not groups:
        try:
            db_groups = db.query(Group).filter(Group.diploma_id == target_diploma).all()
            groups = [{"id": g.id, "name": g.name} for g in db_groups]
        except Exception:
            db.rollback()
            groups = [{"id": "group_001", "name": "Group 001"}]
    
    # Fetch real modules and sessions from connected database
    pg_modules = fetch_postgres_modules_and_sessions(target_diploma if target_diploma not in ["diploma-1", "default"] else None)
    if pg_modules and len(pg_modules) > 0:
        module_list = pg_modules
    else:
        try:
            modules = db.query(Module).filter(Module.diploma_id == target_diploma).all()
        except Exception:
            db.rollback()
            modules = []
        module_list = []
        for mod in modules:
            sessions = db.query(CourseSession).filter(CourseSession.module_id == mod.id).all()
            module_list.append({
                "id": mod.id,
                "name": mod.name,
                "code": mod.code,
                "sessions": [{
                    "id": s.id,
                    "module_id": mod.id,
                    "module_name": mod.name,
                    "name": f"Module {mod.id} - {s.name}",
                    "raw_name": s.name,
                    "order": s.order
                } for s in sessions]
            })

    # Documents
    pg_docs = fetch_postgres_documents(
        diploma_id=target_diploma if target_diploma not in ["diploma-1", "default"] else None,
        top_k=25
    )
    if pg_docs and len(pg_docs) > 0:
        doc_list = [{"id": d["doc_id"], "source_file": d["source_file"], "file_type": d["file_type"]} for d in pg_docs]
    else:
        docs = db.query(Document).filter(Document.diploma_id == target_diploma).all()
        doc_list = [{"id": d.id, "source_file": d.source_file, "file_type": d.file_type} for d in docs]

    return {
        "diploma": {
            "id": target_diploma,
            "name": diploma.name if diploma else f"{target_diploma.replace('_', ' ').title()}",
            "code": diploma.code if diploma else "DIP-101"
        },
        "groups": groups,
        "modules": module_list,
        "documents": doc_list
    }

@router.get("", include_in_schema=False)
def list_exams(
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Lists all exams in the instructor's diploma directly from local PostgreSQL / DB.
    """
    if get_postgres_client():
        pg_exams = list_postgres_exams(instructor.diploma_id if instructor.diploma_id not in ["diploma-1", "default"] else None)
        if pg_exams is not None and len(pg_exams) > 0:
            return {
                "total": len(pg_exams),
                "exams": pg_exams
            }

    exams = db.query(Exam).order_by(Exam.created_at.desc()).all()
    return {
        "total": len(exams),
        "exams": exams
    }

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

class ExamCreateRequest(BaseModel):
    title: Optional[str] = Field("AI Assessment", example="Final AI Assessment")
    description: Optional[str] = Field("", example="Comprehensive exam on module concepts.")
    diploma_id: Optional[str] = Field("ai_mastery", example="ai_mastery")
    
    # 1. Multi-Module & Multi-Session Items
    modules: Optional[List[ModuleConfigItem]] = Field(
        default=None,
        description="Multi-module configuration with nested sessions and weights",
        example=[
            {
                "module_id": "1",
                "weight": 50,
                "easy": 2,
                "normal": 2,
                "hard": 1,
                "sessions": [
                    {"session_id": "1_0", "weight": 50, "easy": 2, "normal": 2, "hard": 1}
                ]
            },
            {
                "module_id": "2",
                "weight": 50,
                "easy": 2,
                "normal": 2,
                "hard": 1,
                "sessions": [
                    {"session_id": "2_1", "weight": 60, "easy": 2, "normal": 2, "hard": 1},
                    {"session_id": "2_2", "weight": 40, "easy": 1, "normal": 1, "hard": 1}
                ]
            }
        ]
    )
    items: Optional[List[SessionConfigItem]] = Field(
        default=None,
        description="Flat list of session items across modules"
    )
    session_breakdown: Optional[Dict[str, Dict[str, Any]]] = Field(
        default=None,
        example={
            "2_1": {"weight": 60, "easy": 2, "normal": 2, "hard": 1},
            "2_2": {"weight": 40, "easy": 1, "normal": 1, "hard": 1}
        }
    )
    module_breakdown: Optional[Dict[str, Dict[str, Any]]] = Field(
        default=None,
        example={
            "1": {"weight": 50, "easy": 2, "normal": 2, "hard": 1},
            "2": {"weight": 50, "easy": 2, "normal": 2, "hard": 1}
        }
    )
    
    # 2. Module & Session ID lists (flexible naming)
    selected_module_ids: Optional[List[str]] = Field(default=None, example=["1", "2"])
    module_ids: Optional[List[str]] = Field(default=None, example=["1", "2"])
    selected_session_ids: Optional[List[str]] = Field(default=None, example=["1_0", "2_1"])
    session_ids: Optional[List[str]] = Field(default=None, example=["1_0", "2_1"])
    
    # 3. Marks & Questions (flexible naming)
    total_grade: Optional[int] = Field(default=None, gt=0, le=100, example=20)
    total_marks: Optional[int] = Field(default=None, gt=0, le=100, example=20)
    total_questions: Optional[int] = Field(default=None, gt=0, le=100, example=10)
    
    # 4. Groups & Types (Defaults provided)
    assigned_group_ids: Optional[List[str]] = Field(default_factory=lambda: ["group_001", "group-a"])
    question_types: Optional[List[str]] = Field(default_factory=lambda: ["mcq", "true_false", "essay", "coding"])
    question_type_counts: Optional[Dict[str, int]] = Field(
        default=None,
        example={"single_choice": 10, "multiple_response": 5, "true_false": 5, "short_answer": 5, "numeric": 3, "code": 2}
    )
    
    difficulty_distribution: Optional[Dict[str, Union[int, float, str]]] = Field(
        default=None, example={"easy": 5, "normal": 3, "hard": 2}
    )
    difficulty_breakdown: Optional[Dict[str, Dict[str, int]]] = Field(
        default=None,
        example={
            "easy": {"mcq": 3, "true_false": 2, "essay": 0, "coding": 0},
            "normal": {"mcq": 1, "true_false": 0, "essay": 2, "coding": 0},
            "hard": {"mcq": 0, "true_false": 0, "essay": 1, "coding": 1}
        }
    )

def normalize_multi_module_payload(payload: ExamCreateRequest) -> Dict[str, Any]:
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

    final_diff_dist = payload.difficulty_distribution or {}
    if mod_total_q > 0:
        final_diff_dist = {"easy": mod_easy, "normal": mod_norm, "hard": mod_hard}
    elif sess_total_q > 0:
        final_diff_dist = {"easy": sess_easy, "normal": sess_norm, "hard": sess_hard}
    elif not final_diff_dist and payload.difficulty_breakdown:
        final_diff_dist = {
            "easy": sum(payload.difficulty_breakdown.get("easy", {}).values()),
            "normal": sum(payload.difficulty_breakdown.get("normal", {}).values()),
            "hard": sum(payload.difficulty_breakdown.get("hard", {}).values())
        }

    if not mod_ids:
        mod_ids = ["1"]

    return {
        "module_ids": mod_ids,
        "session_ids": sess_ids,
        "session_breakdown": unified_sb if unified_sb else None,
        "module_breakdown": unified_mb if unified_mb else None,
        "total_questions": final_total_q,
        "total_grade": final_grade,
        "difficulty_distribution": final_diff_dist
    }

@router.post("", status_code=status.HTTP_201_CREATED)
def create_exam(
    payload: ExamCreateRequest,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Creates an exam configuration directly on local PostgreSQL public.exams table with 100-mark & question limits.
    Seamlessly supports multi-module, multi-session items (Option A).
    """
    normalized = normalize_multi_module_payload(payload)
    total_grade = normalized["total_grade"]
    total_questions = normalized["total_questions"]
    selected_module_ids = normalized["module_ids"]
    selected_session_ids = normalized["session_ids"]
    diff_dist = normalized["difficulty_distribution"]
    unified_sb = normalized["session_breakdown"]
    unified_mb = normalized["module_breakdown"]

    if total_grade > 100:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail=f"Total exam grade ({total_grade}) cannot exceed the maximum limit of 100."
        )

    if total_questions > 100:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail=f"Total questions ({total_questions}) cannot exceed the maximum limit of 100."
        )

    if total_grade < total_questions:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail=f"Total exam grade ({total_grade}) cannot be less than total questions ({total_questions}). Minimum mark per question is 1."
        )

    meta_info = {}
    if payload.difficulty_breakdown:
        meta_info["difficulty_breakdown"] = payload.difficulty_breakdown
    if unified_sb:
        meta_info["session_breakdown"] = unified_sb
    if unified_mb:
        meta_info["module_breakdown"] = unified_mb
    if payload.question_type_counts:
        qtype_sum = sum(int(v or 0) for v in payload.question_type_counts.values())
        if qtype_sum > 0 and total_questions > 0 and qtype_sum != total_questions:
            raise HTTPException(
                status_code=status.HTTP_400_BAD_REQUEST,
                detail=f"Difficulty counts ({total_questions}) must match question-type counts ({qtype_sum})."
            )
        meta_info["question_type_counts"] = payload.question_type_counts

    assigned_diploma = payload.diploma_id or instructor.diploma_id or "ai_mastery"
    assigned_groups = payload.assigned_group_ids or ["group_001", "group-a"]
    TYPE_MAP = {
        "single_choice": "mcq",
        "multiple_response": "mcq",
        "true_false": "true_false",
        "short_answer": "essay",
        "numeric": "essay",
        "code": "coding",
        "mcq": "mcq",
        "essay": "essay",
        "coding": "coding"
    }
    q_types = payload.question_types or ["mcq", "true_false", "essay", "coding"]
    if payload.question_type_counts:
        active_q_types = [k for k, v in payload.question_type_counts.items() if v and int(v) > 0]
        if active_q_types:
            q_types = active_q_types
    q_types = list(dict.fromkeys([TYPE_MAP.get(str(t).lower(), str(t).lower()) for t in q_types]))
    exam_id = str(uuid.uuid4())

    exam = Exam(
        id=exam_id,
        diploma_id=assigned_diploma,
        title=payload.title or "AI Assessment",
        description=payload.description or f"Exam targeting {len(selected_module_ids)} module(s) and {len(selected_session_ids)} session(s)",
        total_questions=total_questions,
        total_grade=total_grade,
        difficulty_distribution=diff_dist,
        resolved_difficulty_counts=diff_dist,
        assigned_group_ids=assigned_groups,
        selected_module_ids=selected_module_ids,
        selected_session_ids=selected_session_ids,
        question_types=q_types,
        created_by=instructor.id,
        status="draft",
        meta_info=meta_info
    )

    if db:
        try:
            db.add(exam)
            db.commit()
            db.refresh(exam)
        except Exception:
            pass

    # Sync directly with live local PostgreSQL public.exams table
    if get_postgres_client() and os.getenv("APP_ENV") != "testing":
        try:
            create_postgres_exam({
                "id": exam_id,
                "diploma_id": assigned_diploma,
                "title": payload.title,
                "description": exam.description,
                "total_questions": total_questions,
                "total_grade": total_grade,
                "difficulty_distribution": diff_dist,
                "resolved_difficulty_counts": diff_dist,
                "assigned_group_ids": assigned_groups,
                "selected_module_ids": selected_module_ids,
                "selected_session_ids": selected_session_ids,
                "question_types": q_types,
                "status": "draft",
                "meta_info": meta_info,
                "created_by": instructor.id
            })
        except Exception as e:
            print(f"[PostgreSQL Notice] Exam save note: ({e})")

    return {
        "message": "Exam created successfully.",
        "exam_id": exam.id,
        "diploma_id": exam.diploma_id,
        "assigned_groups": exam.assigned_group_ids,
        "total_questions": exam.total_questions,
        "total_grade": exam.total_grade,
        "selected_modules": exam.selected_module_ids,
        "selected_sessions": exam.selected_session_ids,
        "status": exam.status
    }

@router.get("/{exam_id}", include_in_schema=False)
def get_exam(
    exam_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    pg_exam = get_postgres_exam(exam_id)
    if pg_exam:
        return pg_exam

    exam = db.get(Exam, exam_id)
    if not exam:
        raise HTTPException(status_code=404, detail="Exam not found.")
    return exam

@router.post("/{exam_id}/generate-questions", include_in_schema=False)
def generate_questions_for_exam(
    exam_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Triggers AI Question Generation workflow for an exam.
    Retrieves grounded context, generates questions, validates schema/difficulty/marks,
    and saves them directly into local PostgreSQL question_bank & exam_questions.
    """
    exam = None
    if db:
        try:
            exam = db.get(Exam, exam_id)
        except Exception:
            pass

    if not exam and get_postgres_client():
        pg_e = get_postgres_exam(exam_id)
        if pg_e:
            exam = Exam(
                id=pg_e["id"],
                diploma_id=pg_e.get("diploma_id", "ai_mastery"),
                title=pg_e.get("title", "Exam Assessment"),
                description=pg_e.get("description", ""),
                total_questions=pg_e.get("total_questions", 10),
                total_grade=pg_e.get("total_grade", 20),
                difficulty_distribution=pg_e.get("difficulty_distribution", {}),
                resolved_difficulty_counts=pg_e.get("resolved_difficulty_counts", {}),
                assigned_group_ids=pg_e.get("assigned_group_ids", []),
                selected_module_ids=pg_e.get("selected_module_ids", []),
                selected_session_ids=pg_e.get("selected_session_ids", []),
                question_types=pg_e.get("question_types", ["mcq"]),
                created_by=pg_e.get("created_by", instructor.id),
                status=pg_e.get("status", "draft"),
                meta_info=pg_e.get("meta_info", {})
            )

    if not exam:
        raise HTTPException(status_code=404, detail="Exam not found.")

    try:
        draft_questions = run_question_generation_workflow(
            db=db,
            instructor=instructor,
            exam=exam
        )
        return {
            "message": f"Successfully generated {len(draft_questions)} draft questions.",
            "exam_id": exam.id,
            "draft_question_ids": [q.id for q in draft_questions]
        }
    except ValueError as ve:
        raise HTTPException(status_code=400, detail=str(ve))
    except Exception as e:
        raise HTTPException(status_code=500, detail=f"Generation failed: {str(e)}")
