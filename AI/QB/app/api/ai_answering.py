import os
import logging
from typing import Union, Optional, Dict, Any
from fastapi import APIRouter, Depends, HTTPException, status
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.database import get_db
from app.models.question import Question
from app.services.ai_answering_service import evaluate_student_answer, quantize_grade
from app.services.postgres_service import get_postgres_client, execute_with_retry

logger = logging.getLogger(__name__)

router = APIRouter(tags=["Question Bank - AI Answering"])

class AiAnsweringRequest(BaseModel):
    question_id: str = Field(..., example="550e8400-e29b-41d4-a716-446655440000", description="The ID of the question in the Question Bank table.")
    student_answer: str = Field(..., example="The model uses self-attention mechanisms to weigh token dependencies.", description="The student's submitted answer.")
    mark: Union[int, float] = Field(..., example=5, description="The maximum mark available for this question.")

class AiAnsweringResponse(BaseModel):
    question_id: str = Field(..., description="The ID of the evaluated question.")
    grade: Union[int, float] = Field(..., description="Awarded grade as whole integer or half-integer (.5), between 0 and mark.")
    max_mark: Union[int, float] = Field(..., description="The supplied maximum mark.")
    why: str = Field(..., description="Brief explanation focusing strictly on what the student did or did not include.")


def _fetch_question_data(question_id: str, db: Session) -> Optional[Dict[str, Any]]:
    """
    Fetches the complete question row from the Question Bank database.
    Checks SQLAlchemy Session first, then falls back to direct PostgreSQL client.
    """
    clean_id = str(question_id).strip()

    # 1. SQLAlchemy lookup
    if db:
        try:
            q_row = db.get(Question, clean_id)
            if q_row:
                return {
                    "id": str(q_row.id),
                    "question_text": q_row.question_text,
                    "answer": q_row.answer,
                    "explanation": q_row.explanation,
                    "rubric": q_row.rubric,
                    "coding_config": q_row.coding_config,
                    "type": q_row.type,
                    "subtype": getattr(q_row, "subtype", None) or q_row.type,
                    "options": q_row.options,
                    "mark": q_row.mark,
                }
        except Exception as e:
            logger.warning("SQLAlchemy question lookup fallback: %s", e)

    # 2. PostgreSQL direct client lookup (skip in testing environment)
    if os.getenv("APP_ENV") != "testing":
        pg_client = get_postgres_client()
        if pg_client:
            try:
                def _q(client):
                    return client.table("question_bank").select("*").eq("id", clean_id).limit(1)

                res = execute_with_retry(_q)
                if res and res.data and len(res.data) > 0:
                    row = res.data[0]
                    return {
                        "id": str(row["id"]),
                        "question_text": row.get("question_text", ""),
                        "answer": row.get("answer", ""),
                        "explanation": row.get("explanation"),
                        "rubric": row.get("rubric"),
                        "coding_config": row.get("coding_config"),
                        "type": row.get("type", "essay"),
                        "subtype": row.get("subtype") or row.get("type", "essay"),
                        "options": row.get("options"),
                        "mark": row.get("mark", 1),
                    }
            except Exception as e:
                logger.warning("PostgreSQL question lookup failed: %s", e)

    return None


@router.post("/question-bank/Ai_answering", response_model=AiAnsweringResponse)
@router.post("/question-bank/ai_answering", response_model=AiAnsweringResponse)
@router.post("/question-bank/ai-answering", response_model=AiAnsweringResponse)
@router.post("/Ai_answering", response_model=AiAnsweringResponse)
@router.post("/ai_answering", response_model=AiAnsweringResponse)
@router.post("/ai-answering", response_model=AiAnsweringResponse)
def ai_answering_endpoint(
    payload: AiAnsweringRequest,
    db: Session = Depends(get_db)
) -> AiAnsweringResponse:
    """
    Evaluates a student's answer against a Question Bank question's full metadata.
    
    Requirements:
      - Validates mark > 0 (HTTP 400 on invalid mark).
      - Fetches complete question row (HTTP 404 if question_id not found).
      - Evaluates correctness, completeness, and relevance via AI.
      - Uses coding_config for coding questions.
      - Returns grade in range [0, mark] with a focused 'why' explanation.
      - Zero database persistence (read-only evaluation).
    """
    # 1. Validate mark
    if payload.mark is None or payload.mark <= 0:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail=f"Invalid mark: mark must be greater than 0 (received {payload.mark})."
        )

    # 2. Validate question_id
    if not payload.question_id or not str(payload.question_id).strip():
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail="Invalid question_id: question_id cannot be empty."
        )

    # 3. Fetch Question Bank row
    question_data = _fetch_question_data(payload.question_id, db)
    if not question_data:
        raise HTTPException(
            status_code=status.HTTP_404_NOT_FOUND,
            detail=f"Question with ID '{payload.question_id}' not found in Question Bank."
        )

    # 4. Evaluate student answer via AI service (stateless, zero DB writes)
    raw_grade, why_explanation = evaluate_student_answer(
        question_data=question_data,
        student_answer=payload.student_answer,
        max_mark=payload.mark
    )

    # 5. Strict safety validation & quantization: returned grade must be int or ending in .5
    clamped_grade = quantize_grade(raw_grade, payload.mark)
    max_m = int(payload.mark) if float(payload.mark).is_integer() else float(payload.mark)

    return AiAnsweringResponse(
        question_id=str(question_data["id"]),
        grade=clamped_grade,
        max_mark=max_m,
        why=why_explanation
    )
