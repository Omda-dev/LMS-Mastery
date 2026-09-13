from typing import List, Optional, Dict, Any
from datetime import datetime
from fastapi import APIRouter, Depends, HTTPException, status
from pydantic import BaseModel
from sqlalchemy.orm import Session

from app.database import get_db
from app.api.deps import get_current_instructor
from app.models.user import User
from app.models.question import Question, ExamQuestion, QuestionStatus, QuestionAudit
from app.models.exam import Exam
from app.workflows.question_regenerator import run_question_regeneration_workflow

router = APIRouter(prefix="/questions", tags=["Draft Questions"])

class EditQuestionRequest(BaseModel):
    question_text: Optional[str] = None
    answer: Optional[str] = None
    explanation: Optional[str] = None
    options: Optional[List[str]] = None
    mark: Optional[int] = None
    rubric: Optional[Dict[str, Any]] = None
    coding_config: Optional[Dict[str, Any]] = None

@router.get("/drafts/{exam_id}")
def list_draft_questions(
    exam_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Returns all draft questions for instructor review for a given exam directly from local PostgreSQL / DB.
    """
    from app.services.postgres_service import get_postgres_draft_questions, get_postgres_client

    if get_postgres_client():
        pg_drafts = get_postgres_draft_questions(exam_id)
        if pg_drafts and len(pg_drafts) > 0:
            return {
                "exam_id": exam_id,
                "total_drafts": len(pg_drafts),
                "questions": pg_drafts
            }

    exam = db.get(Exam, exam_id)
    if exam:
        if exam.diploma_id != instructor.diploma_id and exam.created_by != instructor.id:
            raise HTTPException(status_code=403, detail="Unauthorized access.")

    exam_links = db.query(ExamQuestion).filter(ExamQuestion.exam_id == exam_id).all()
    q_ids = [el.question_id for el in exam_links]
    
    questions = db.query(Question).filter(
        Question.id.in_(q_ids),
        Question.status == QuestionStatus.DRAFT
    ).all() if q_ids else []

    return {
        "exam_id": exam_id,
        "total_drafts": len(questions),
        "questions": questions
    }

@router.post("/{question_id}/approve")
def approve_question(
    question_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Approves a draft question directly on local PostgreSQL and local DB.
    """
    from app.services.postgres_service import update_postgres_question_status

    update_postgres_question_status(question_id, "approved", instructor.id)

    q = db.get(Question, question_id)
    if q:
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

    return {
        "message": "Question approved successfully and added to Question Bank.",
        "question_id": question_id,
        "status": "approved"
    }

@router.post("/{question_id}/reject")
def reject_question(
    question_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    from app.services.postgres_service import update_postgres_question_status

    update_postgres_question_status(question_id, "rejected", instructor.id)

    q = db.get(Question, question_id)
    if q:
        q.status = QuestionStatus.REJECTED
        audit = QuestionAudit(
            question_id=q.id,
            action="rejected",
            performed_by=instructor.id
        )
        db.add(audit)
        db.commit()

    return {
        "message": "Question rejected.",
        "question_id": question_id,
        "status": "rejected"
    }

@router.patch("/{question_id}")
def edit_question(
    question_id: str,
    payload: EditQuestionRequest,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    from app.services.postgres_service import update_postgres_question_fields

    updates = {}
    if payload.question_text is not None: updates["question_text"] = payload.question_text
    if payload.answer is not None: updates["answer"] = payload.answer
    if payload.explanation is not None: updates["explanation"] = payload.explanation
    if payload.options is not None: updates["options"] = payload.options
    if payload.mark is not None: updates["mark"] = payload.mark
    if payload.rubric is not None: updates["rubric"] = payload.rubric
    if payload.coding_config is not None: updates["coding_config"] = payload.coding_config

    update_postgres_question_fields(question_id, updates, instructor.id)

    q = db.get(Question, question_id)
    if q:
        for k, v in updates.items():
            setattr(q, k, v)
        audit = QuestionAudit(
            question_id=q.id,
            action="edited",
            performed_by=instructor.id
        )
        db.add(audit)
        db.commit()
        db.refresh(q)

    return {
        "message": "Question updated successfully.",
        "question_id": question_id
    }

@router.post("/{question_id}/regenerate")
def regenerate_question(
    question_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Regenerates an individual question using AI while preserving type, difficulty, and scope.
    """
    try:
        updated_or_new = run_question_regeneration_workflow(
            db=db,
            instructor=instructor,
            question_id=question_id
        )
        return {
            "message": "Question regenerated successfully.",
            "question_id": updated_or_new.id,
            "status": updated_or_new.status,
            "question": updated_or_new
        }
    except ValueError as ve:
        raise HTTPException(status_code=400, detail=str(ve))
    except Exception as e:
        raise HTTPException(status_code=500, detail=f"Regeneration failed: {str(e)}")

@router.post("/exams/{exam_id}/approve-all-valid")
def bulk_approve_questions(
    exam_id: str,
    instructor: User = Depends(get_current_instructor),
    db: Session = Depends(get_db)
):
    """
    Bulk approves all valid draft questions for an exam via local PostgreSQL and junction table.
    """
    from app.services.postgres_service import get_postgres_draft_questions, update_postgres_question_status

    pg_drafts = get_postgres_draft_questions(exam_id)
    for q in pg_drafts:
        update_postgres_question_status(q["id"], "approved", instructor.id)

    exam_links = db.query(ExamQuestion).filter(ExamQuestion.exam_id == exam_id).all()
    q_ids = [el.question_id for el in exam_links]

    drafts = db.query(Question).filter(
        Question.id.in_(q_ids),
        Question.status == QuestionStatus.DRAFT
    ).all() if q_ids else []

    approved_count = max(len(pg_drafts), len(drafts))
    for q in drafts:
        q.status = QuestionStatus.APPROVED
        q.approved_by = instructor.id
        q.approved_at = datetime.utcnow()

    db.commit()
    return {
        "message": f"Successfully approved {approved_count} draft questions.",
        "exam_id": exam_id,
        "approved_count": approved_count
    }
