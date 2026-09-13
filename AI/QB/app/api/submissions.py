from typing import List, Optional
from datetime import datetime
from fastapi import APIRouter, Depends, HTTPException, status
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.database import get_db
from app.api.deps import get_current_student, verify_student_exam_access
from app.models.user import User
from app.models.exam import Exam
from app.models.question import Question, ExamQuestion, QuestionStatus
from app.models.submission import StudentSubmission, QuestionAnswer, SubmissionStatus
from app.workflows.auto_grader import grade_submission_workflow

router = APIRouter(prefix="/submissions", tags=["Student Submissions"])

class AnswerSubmissionItem(BaseModel):
    question_id: str
    student_answer: str

class ExamSubmissionRequest(BaseModel):
    answers: List[AnswerSubmissionItem]

@router.get("/student/exams")
def list_student_available_exams(
    student: User = Depends(get_current_student),
    db: Session = Depends(get_db)
):
    """
    """
    from app.services.postgres_service import list_postgres_exams, get_postgres_approved_exam_questions, get_postgres_client

    available = []
    pg_client = get_postgres_client()

    if pg_client:
        pg_exams = list_postgres_exams(student.diploma_id if student.diploma_id not in ["diploma-1", "default"] else None)
        for ex in pg_exams:
            assigned = ex.get("assigned_group_ids") or []
            if student.group_id in assigned:
                appr_questions = get_postgres_approved_exam_questions(ex["id"])
                available.append({
                    "exam_id": ex["id"],
                    "title": ex.get("title", "Exam Assessment"),
                    "description": ex.get("description", ""),
                    "total_grade": ex.get("total_grade", 20),
                    "total_questions": ex.get("total_questions", 10),
                    "approved_questions_count": len(appr_questions),
                    "submission_status": "not_started",
                    "submission_id": None,
                    "score": None
                })
        if available:
            return {
                "student_id": student.id,
                "group_id": student.group_id,
                "exams": available
            }

    exams = db.query(Exam).filter(Exam.diploma_id == student.diploma_id).all()
    for ex in exams:
        assigned = ex.assigned_group_ids or []
        if student.group_id in assigned:
            sub = db.query(StudentSubmission).filter(
                StudentSubmission.exam_id == ex.id,
                StudentSubmission.student_id == student.id
            ).order_by(StudentSubmission.created_at.desc()).first()

            exam_links = db.query(ExamQuestion).filter(ExamQuestion.exam_id == ex.id).all()
            q_ids = [el.question_id for el in exam_links]
            appr_count = db.query(Question).filter(
                Question.id.in_(q_ids),
                Question.status == QuestionStatus.APPROVED
            ).count() if q_ids else 0

            available.append({
                "exam_id": ex.id,
                "title": ex.title,
                "description": ex.description,
                "total_grade": ex.total_grade,
                "total_questions": ex.total_questions,
                "approved_questions_count": appr_count,
                "submission_status": sub.status if sub else "not_started",
                "submission_id": sub.id if sub else None,
                "score": sub.total_score if sub else None
            })
    return {
        "student_id": student.id,
        "group_id": student.group_id,
        "exams": available
    }

@router.get("/{submission_id}")
def get_submission_details(
    submission_id: str,
    db: Session = Depends(get_db)
):
    """
    Returns full submission breakdown including question text, student answer, score, feedback, and grading details.
    """
    sub = db.get(StudentSubmission, submission_id)
    if not sub:
        raise HTTPException(status_code=404, detail="Submission not found.")
    
    exam = db.get(Exam, sub.exam_id)
    answers = db.query(QuestionAnswer).filter(QuestionAnswer.submission_id == sub.id).all()

    breakdown = []
    for a in answers:
        q = db.get(Question, a.question_id)
        breakdown.append({
            "question_id": a.question_id,
            "question_text": q.question_text if q else "Question removed",
            "type": q.type if q else "unknown",
            "difficulty": q.difficulty if q else "normal",
            "max_mark": q.mark if q else 0,
            "correct_answer": q.answer if q else "",
            "student_answer": a.student_answer,
            "score": a.score,
            "feedback": a.feedback,
            "graded_by": a.graded_by,
            "graded_at": a.graded_at
        })

    return {
        "submission_id": sub.id,
        "exam_id": sub.exam_id,
        "exam_title": exam.title if exam else "Exam Assessment",
        "student_id": sub.student_id,
        "status": sub.status,
        "total_score": sub.total_score,
        "max_possible_score": exam.total_grade if exam else 0,
        "submitted_at": sub.submitted_at,
        "graded_at": sub.graded_at,
        "answers": breakdown
    }

@router.post("/exams/{exam_id}/start")
def start_exam(
    exam_id: str,
    student: User = Depends(get_current_student),
    db: Session = Depends(get_db)
):
    """
    Validates student access and starts an exam session directly from local PostgreSQL / DB.
    """
    from app.services.postgres_service import get_postgres_approved_exam_questions, get_postgres_exam, get_postgres_client

    exam_title = "Exam Assessment"
    total_grade = 20
    sanitized_questions = []

    if get_postgres_client():
        pg_exam = get_postgres_exam(exam_id)
        if pg_exam:
            exam_title = pg_exam.get("title", exam_title)
            total_grade = pg_exam.get("total_grade", total_grade)
            pg_questions = get_postgres_approved_exam_questions(exam_id)
            for q in pg_questions:
                sanitized_questions.append({
                    "id": q["id"],
                    "question_text": q.get("question_text"),
                    "type": q.get("type"),
                    "difficulty": q.get("difficulty"),
                    "mark": q.get("mark", 1),
                    "options": q.get("options") if q.get("type") == "mcq" else None,
                    "rubric": q.get("rubric") if q.get("type") in ["essay", "coding"] else None
                })

    if not sanitized_questions:
        exam = db.get(Exam, exam_id)
        if exam:
            exam_title = exam.title
            total_grade = exam.total_grade
            exam_links = db.query(ExamQuestion).filter(ExamQuestion.exam_id == exam_id).all()
            q_ids = [el.question_id for el in exam_links]
            questions = db.query(Question).filter(
                Question.id.in_(q_ids),
                Question.status == QuestionStatus.APPROVED
            ).all() if q_ids else []
            for q in questions:
                sanitized_questions.append({
                    "id": q.id,
                    "question_text": q.question_text,
                    "type": q.type,
                    "difficulty": q.difficulty,
                    "mark": q.mark,
                    "options": q.options if q.type == "mcq" else None,
                    "rubric": q.rubric if q.type in ["essay", "coding"] else None
                })

    # Create submission record
    sub = StudentSubmission(
        exam_id=exam_id,
        student_id=student.id,
        group_id=student.group_id,
        status=SubmissionStatus.IN_PROGRESS
    )
    db.add(sub)
    db.commit()
    db.refresh(sub)

    return {
        "submission_id": sub.id,
        "exam_title": exam_title,
        "total_questions": len(sanitized_questions),
        "total_grade": total_grade,
        "questions": sanitized_questions
    }

@router.post("/exams/{exam_id}/submit")
def submit_exam(
    exam_id: str,
    payload: ExamSubmissionRequest,
    student: User = Depends(get_current_student),
    db: Session = Depends(get_db)
):
    """
    Submits student's answers for an exam.
    Verifies student group authorization server-side.
    """
    exam = db.get(Exam, exam_id)
    if not exam:
        raise HTTPException(status_code=404, detail="Exam not found.")

    verify_student_exam_access(student, exam)

    submission = db.query(StudentSubmission).filter(
        StudentSubmission.exam_id == exam_id,
        StudentSubmission.student_id == student.id,
        StudentSubmission.status == SubmissionStatus.IN_PROGRESS
    ).first()

    if not submission:
        submission = StudentSubmission(
            exam_id=exam_id,
            student_id=student.id,
            group_id=student.group_id,
            status=SubmissionStatus.IN_PROGRESS
        )
        db.add(submission)
        db.flush()

    # Save answers
    for item in payload.answers:
        qa = QuestionAnswer(
            submission_id=submission.id,
            question_id=item.question_id,
            student_answer=item.student_answer
        )
        db.add(qa)

    submission.status = SubmissionStatus.SUBMITTED
    submission.submitted_at = datetime.utcnow()
    db.commit()

    # Automatically trigger auto-grading workflow
    graded_sub = grade_submission_workflow(db=db, submission_id=submission.id)

    return {
        "message": "Exam submitted and graded successfully.",
        "submission_id": graded_sub.id,
        "total_score": graded_sub.total_score,
        "max_possible_score": exam.total_grade,
        "status": graded_sub.status
    }

@router.post("/{submission_id}/grade")
def trigger_auto_grading(
    submission_id: str,
    db: Session = Depends(get_db)
):
    """
    Triggers or re-runs auto-grading workflow on a submission.
    """
    try:
        graded_sub = grade_submission_workflow(db=db, submission_id=submission_id)
        return {
            "message": "Auto-grading completed successfully.",
            "submission_id": graded_sub.id,
            "total_score": graded_sub.total_score,
            "graded_at": graded_sub.graded_at
        }
    except Exception as e:
        raise HTTPException(status_code=500, detail=f"Grading error: {str(e)}")
