import time
from typing import Dict, Any
from datetime import datetime
from sqlalchemy.orm import Session

from app.models.submission import StudentSubmission, QuestionAnswer, SubmissionStatus
from app.models.question import Question, QuestionType
from app.services.ai_answering_service import evaluate_student_answer
from app.workflows.question_generator import _format_duration

def grade_submission_workflow(
    db: Session,
    submission_id: str
) -> StudentSubmission:
    """
    Executes complete multi-type exam auto-grading workflow with terminal step timings.
    
    Routes:
    - MCQ / True/False / Multiple Response / Numeric -> 100% Deterministic Backend Evaluation
    - Essay / Short Answer / Open Response -> LLM rubric evaluation via
      ai_answering_service.evaluate_student_answer (deterministic fallback when
      APP_ENV=testing or the LLM is unreachable)
    - Coding -> LLM mental-simulation evaluation (test-case output comparison, no
      code execution) via the same evaluate_student_answer grader

    Aggregates final integer total score.
    """
    t_start = time.perf_counter()

    print("\n" + "=" * 80)
    print(f">> [AUTO-GRADING WORKFLOW STARTED] Submission ID: {submission_id}")
    print("=" * 80)

    t_fetch = time.perf_counter()
    submission = db.get(StudentSubmission, submission_id)
    if not submission:
        raise ValueError(f"Submission {submission_id} not found.")

    answers = db.query(QuestionAnswer).filter(QuestionAnswer.submission_id == submission.id).all()
    fetch_duration = time.perf_counter() - t_fetch
    print(f"[Step 1/3] Submission & {len(answers)} Student Answers Loaded ({_format_duration(fetch_duration)})")
    
    print("[Step 2/3] Evaluating Answers Across Routes:")
    total_score = 0

    for idx, qa in enumerate(answers, 1):
        t_q_grade = time.perf_counter()
        q = db.get(Question, qa.question_id)
        if not q:
            continue

        student_ans = str(qa.student_answer or "").strip()
        max_mark = q.mark

        if q.type in [QuestionType.MCQ, QuestionType.SINGLE_CHOICE, "single_choice"]:
            # Deterministic Backend MCQ / Single Choice Grading
            correct_ans = str(q.answer or "").strip()
            if student_ans.lower() == correct_ans.lower():
                awarded = max_mark
                fb = {"status": "correct", "detail": "Correct answer selected."}
            else:
                awarded = 0
                fb = {"status": "incorrect", "detail": f"Incorrect. Correct answer is '{correct_ans}'."}
            
            qa.score = awarded
            qa.feedback = fb
            qa.graded_by = "db"
            qa.graded_at = datetime.utcnow()

        elif q.type in [QuestionType.MULTIPLE_RESPONSE, "multiple_response"]:
            # Deterministic Multiple Response Grading
            correct_items = {s.strip().lower() for s in str(q.answer or "").replace(";", ",").split(",") if s.strip()}
            student_items = {s.strip().lower() for s in student_ans.replace(";", ",").split(",") if s.strip()}
            if correct_items and student_items == correct_items:
                awarded = max_mark
                fb = {"status": "correct", "detail": "All correct responses selected."}
            elif correct_items and student_items.issubset(correct_items):
                awarded = int(round(max_mark * (len(student_items) / len(correct_items))))
                fb = {"status": "partial", "detail": f"Partially correct ({len(student_items)}/{len(correct_items)})."}
            else:
                awarded = 0
                fb = {"status": "incorrect", "detail": f"Incorrect selections. Correct: {', '.join(correct_items)}"}

            qa.score = awarded
            qa.feedback = fb
            qa.graded_by = "db"
            qa.graded_at = datetime.utcnow()

        elif q.type in [QuestionType.TRUE_FALSE, "true_false"]:
            # Deterministic Backend True/False Grading
            correct_ans = str(q.answer or "").strip()
            if student_ans.lower() == correct_ans.lower():
                awarded = max_mark
                fb = {"status": "correct", "detail": "Correct answer selected."}
            else:
                awarded = 0
                fb = {"status": "incorrect", "detail": f"Incorrect. Correct answer is '{correct_ans}'."}

            qa.score = awarded
            qa.feedback = fb
            qa.graded_by = "db"
            qa.graded_at = datetime.utcnow()

        elif q.type in [QuestionType.NUMERIC, "numeric"]:
            # Deterministic Numeric Grading (tolerance check)
            import re
            correct_match = re.search(r'[-+]?\d*\.?\d+', str(q.answer or ""))
            student_match = re.search(r'[-+]?\d*\.?\d+', student_ans)
            if correct_match and student_match:
                c_val = float(correct_match.group(0))
                s_val = float(student_match.group(0))
                if abs(c_val - s_val) <= 0.01:
                    awarded = max_mark
                    fb = {"status": "correct", "detail": f"Correct numeric answer ({s_val})."}
                else:
                    awarded = 0
                    fb = {"status": "incorrect", "detail": f"Incorrect. Expected {c_val}, got {s_val}."}
            elif str(q.answer or "").strip().lower() == student_ans.lower():
                awarded = max_mark
                fb = {"status": "correct", "detail": "Correct answer."}
            else:
                awarded = 0
                fb = {"status": "incorrect", "detail": f"Incorrect. Expected '{q.answer}'."}

            qa.score = awarded
            qa.feedback = fb
            qa.graded_by = "db"
            qa.graded_at = datetime.utcnow()

        elif q.type in [QuestionType.SHORT_ANSWER, QuestionType.ESSAY, QuestionType.OPEN_RESPONSE,
                        "short_answer", "essay", "open_response"]:
            # Theory evaluation via the real LLM grader (rubric-aware, correctness /
            # completeness / relevance; deterministic fallback offline)
            grade, why = evaluate_student_answer(
                question_data=_build_question_data(q),
                student_answer=student_ans,
                max_mark=max_mark
            )
            qa.score = _to_storage_int(grade)
            qa.feedback = {
                "summary": why,
                "llm_grade": grade,
            }
            qa.graded_by = "llm"
            qa.graded_at = datetime.utcnow()

        elif q.type in [QuestionType.CODING, QuestionType.CODE, "code", "coding"]:
            # Coding evaluation via the real LLM grader: mentally simulates each test
            # case, compares predicted student vs reference outputs, awards partial
            # credit per test case (no subprocess execution). Deterministic fallback
            # when offline.
            grade, why = evaluate_student_answer(
                question_data=_build_question_data(q),
                student_answer=student_ans,
                max_mark=max_mark
            )
            qa.score = _to_storage_int(grade)
            qa.feedback = {
                "summary": why,
                "llm_grade": grade,
            }
            qa.graded_by = "llm"
            qa.graded_at = datetime.utcnow()

        total_score += qa.score or 0
        q_grade_duration = time.perf_counter() - t_q_grade
        print(f"   |-- Ans {idx}/{len(answers)} [{q.type.upper()}] Score={qa.score}/{max_mark} (via {qa.graded_by.upper()}) | Time: {_format_duration(q_grade_duration)}")

    submission.total_score = total_score
    submission.status = SubmissionStatus.GRADED
    submission.graded_at = datetime.utcnow()
    
    t_commit = time.perf_counter()
    db.commit()
    commit_duration = time.perf_counter() - t_commit
    print(f"[Step 3/3] Graded Submission Saved to Database ({_format_duration(commit_duration)})")

    total_grading_duration = time.perf_counter() - t_start
    print("=" * 80)
    print(f">> [GRADING COMPLETE] Total Score: {total_score} | Total Time: {_format_duration(total_grading_duration)}")
    print("=" * 80 + "\n")

    return submission

def _build_question_data(q: Question) -> Dict[str, Any]:
    """Maps a Question row to the metadata dict expected by evaluate_student_answer."""
    return {
        "question_text": q.question_text,
        "answer": q.answer,
        "explanation": q.explanation,
        "rubric": q.rubric or {},
        "type": q.type,
        "subtype": getattr(q, "subtype", None) or q.type,
        "coding_config": q.coding_config,
        "options": q.options,
    }

def _to_storage_int(grade: Any) -> int:
    """
    QuestionAnswer.score is an Integer column, while the LLM grader awards whole
    integers or half-integers (.5). Whole grades are stored as-is; half-integer
    grades are rounded up to the next integer. The exact LLM grade is preserved
    in qa.feedback['llm_grade'] for transparency.
    """
    grade_f = float(grade)
    if grade_f.is_integer():
        return int(grade_f)
    return int(grade_f + 0.5)
