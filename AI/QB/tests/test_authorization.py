import pytest
from fastapi import HTTPException
from app.models.exam import Exam
from app.api.deps import verify_student_exam_access

def test_student_group_authorization_success(seed_data):
    student_a = seed_data["student_a"] # group_id: "group-a"
    exam = Exam(
        id="exam-g-a",
        diploma_id="diploma-1",
        title="Group A Exam",
        total_questions=1,
        total_grade=1,
        difficulty_distribution={"easy": 1},
        resolved_difficulty_counts={"easy": 1},
        assigned_group_ids=["group-a", "group-b"], # Group A included
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq"],
        created_by="instructor-1"
    )

    # Should not raise exception
    verify_student_exam_access(student_a, exam)

def test_student_group_authorization_forbidden(seed_data):
    student_a = seed_data["student_a"] # group_id: "group-a"
    exam = Exam(
        id="exam-g-b-only",
        diploma_id="diploma-1",
        title="Group B Restricted Exam",
        total_questions=1,
        total_grade=1,
        difficulty_distribution={"easy": 1},
        resolved_difficulty_counts={"easy": 1},
        assigned_group_ids=["group-b"], # Only Group B assigned
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq"],
        created_by="instructor-1"
    )

    with pytest.raises(HTTPException) as exc_info:
        verify_student_exam_access(student_a, exam)
    assert exc_info.value.status_code == 403
    assert "not authorized" in exc_info.value.detail.lower()
