import pytest
from fastapi.testclient import TestClient
from app.main import app
from app.services.distribution_planner import build_distribution_plan

client = TestClient(app)

def test_distribution_planner_exact_question_type_counts():
    """Verify that build_distribution_plan assigns exact question types matching question_type_counts."""
    plans = build_distribution_plan(
        total_questions=6,
        total_grade=12,
        selected_module_ids=["1"],
        selected_session_ids=["1_0"],
        session_breakdown={
            "1_0": {"module_id": "1", "weight": 100, "easy": 2, "normal": 2, "hard": 2}
        },
        question_type_counts={
            "single_choice": 2,
            "multiple_response": 1,
            "true_false": 1,
            "short_answer": 1,
            "numeric": 1,
            "code": 0
        }
    )
    assert len(plans) == 1
    tasks = plans[0].tasks
    assert len(tasks) == 6

    task_types = [t.type for t in tasks]
    task_subtypes = [t.subtype for t in tasks]
    assert task_subtypes.count("single_choice") == 2
    assert task_subtypes.count("multiple_response") == 1
    assert task_subtypes.count("true_false") == 1
    assert task_subtypes.count("short_answer") == 1
    assert task_subtypes.count("numeric") == 1
    # Core types are strictly valid database types
    assert task_types.count("mcq") == 3
    assert task_types.count("true_false") == 1
    assert task_types.count("essay") == 2

def test_api_exam_with_question_type_counts():
    """Verify POST /api/exams accepts question_type_counts matching difficulty counts."""
    payload = {
        "title": "Blueprint Assessment",
        "diploma_id": "ai_mastery",
        "total_marks": 20,
        "modules": [
            {
                "module_id": "1",
                "sessions": [
                    {"session_id": "1_0", "weight": 100, "easy": 2, "normal": 1, "hard": 1}
                ]
            }
        ],
        "question_type_counts": {
            "single_choice": 2,
            "multiple_response": 1,
            "true_false": 1,
            "short_answer": 0,
            "numeric": 0,
            "code": 0
        }
    }
    response = client.post("/api/exams", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 201, response.text
    data = response.json()
    assert data["total_questions"] == 4
    assert data["total_grade"] == 20

def test_api_mismatch_difficulty_and_question_type_counts():
    """Verify POST /api/exams rejects payloads where difficulty count != question-type counts."""
    payload = {
        "title": "Mismatched Assessment",
        "diploma_id": "ai_mastery",
        "total_marks": 20,
        "modules": [
            {
                "module_id": "1",
                "sessions": [
                    {"session_id": "1_0", "weight": 100, "easy": 2, "normal": 1, "hard": 1}
                ]
            }
        ],
        "question_type_counts": {
            "single_choice": 5,
            "multiple_response": 0,
            "true_false": 0,
            "short_answer": 0,
            "numeric": 0,
            "code": 0
        }
    }
    response = client.post("/api/exams", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 400
    assert "Difficulty counts (4) must match question-type counts (5)" in response.json()["detail"]

def test_direct_generation_with_all_6_types():
    """Verify POST /api/question-bank/generate supports all 6 question types and maps to core DB types."""
    payload = {
        "diploma_id": "ai_mastery",
        "total_marks": 15,
        "modules": [
            {
                "module_id": "1",
                "sessions": [
                    {"session_id": "1_0", "weight": 100, "easy": 2, "normal": 2, "hard": 2}
                ]
            }
        ],
        "question_type_counts": {
            "single_choice": 1,
            "multiple_response": 1,
            "true_false": 1,
            "short_answer": 1,
            "numeric": 1,
            "code": 1
        }
    }
    response = client.post("/api/question-bank/generate", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 201, response.text
    data = response.json()
    assert data["total_generated"] == 6
    generated = data["questions"]
    types_found = {q["type"] for q in generated}
    # Database check constraint requires strictly: mcq, true_false, essay, coding
    assert types_found == {"coding", "essay", "mcq", "true_false"}
    
    # Short Answer and Numeric generate essay questions
    essay_qs = [q for q in generated if q["type"] == "essay"]
    assert len(essay_qs) == 2

    # Code generates coding questions with Python configuration
    coding_qs = [q for q in generated if q["type"] == "coding"]
    assert len(coding_qs) == 1
    assert coding_qs[0].get("coding_config") is not None
    assert coding_qs[0]["coding_config"].get("language") == "python"
