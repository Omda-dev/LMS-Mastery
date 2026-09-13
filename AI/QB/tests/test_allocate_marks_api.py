import pytest
from fastapi.testclient import TestClient
from app.main import app
from app.models.question import Question

client = TestClient(app)

def test_allocate_marks_exact_lms_contract():
    """
    Verifies the exact LMS example:
    POST /api/question-bank/allocate-marks
    {
      "total_marks": 40,
      "difficulty_counts": {
        "easy": 3,
        "normal": 5,
        "hard": 2
      }
    }
    Expected allocations:
      easy: [1, 1, 1]
      normal: [5, 5, 5, 4, 4]
      hard: [7, 7]
    Sum: 40
    """
    payload = {
        "total_marks": 40,
        "difficulty_counts": {
            "easy": 3,
            "normal": 5,
            "hard": 2
        }
    }

    response = client.post("/api/question-bank/allocate-marks", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()

    assert data["total_marks"] == 40
    assert data["total_questions"] == 10
    assert data["difficulty_counts"] == {"easy": 3, "normal": 5, "hard": 2}

    allocations = data["allocations"]
    assert len(allocations) == 10

    easy_marks = [a["mark"] for a in allocations if a["difficulty"] == "easy"]
    normal_marks = [a["mark"] for a in allocations if a["difficulty"] == "normal"]
    hard_marks = [a["mark"] for a in allocations if a["difficulty"] == "hard"]

    assert easy_marks == [1, 1, 1]
    assert normal_marks == [5, 5, 5, 4, 4]
    assert hard_marks == [7, 7]

    assert sum(a["mark"] for a in allocations) == 40
    assert all(a["mark"] >= 1 for a in allocations)

    # Summary verification
    assert data["summary"]["easy"]["count"] == 3
    assert data["summary"]["easy"]["total_marks"] == 3
    assert data["summary"]["normal"]["count"] == 5
    assert data["summary"]["normal"]["total_marks"] == 23
    assert data["summary"]["hard"]["count"] == 2
    assert data["summary"]["hard"]["total_marks"] == 14

def test_allocate_marks_alias_route_v1():
    """
    Verifies that the endpoint is also accessible at /api/v1/question-bank/allocate-marks.
    """
    payload = {
        "total_marks": 20,
        "difficulty_counts": {
            "easy": 2,
            "normal": 2,
            "hard": 1
        }
    }
    response = client.post("/api/v1/question-bank/allocate-marks", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()
    assert data["total_marks"] == 20
    assert data["total_questions"] == 5
    assert sum(a["mark"] for a in data["allocations"]) == 20

def test_allocate_marks_total_grade_alias():
    """
    Verifies total_grade works as an alias for total_marks.
    """
    payload = {
        "total_grade": 30,
        "difficulty_counts": {
            "easy": 5,
            "normal": 5,
            "hard": 0
        }
    }
    response = client.post("/api/question-bank/allocate-marks", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()
    assert data["total_marks"] == 30
    assert data["total_questions"] == 10
    assert sum(a["mark"] for a in data["allocations"]) == 30

def test_allocate_marks_impossible_grade_error():
    """
    Verifies that total_marks less than total_questions returns HTTP 400 with a clear error.
    """
    payload = {
        "total_marks": 5,
        "difficulty_counts": {
            "easy": 5,
            "normal": 5,
            "hard": 2
        }
    }
    response = client.post("/api/question-bank/allocate-marks", json=payload)
    assert response.status_code == 400
    assert "cannot be less than total number of questions" in response.json()["detail"]

def test_allocate_marks_zero_questions_error():
    """
    Verifies that 0 questions returns HTTP 400.
    """
    payload = {
        "total_marks": 10,
        "difficulty_counts": {
            "easy": 0,
            "normal": 0,
            "hard": 0
        }
    }
    response = client.post("/api/question-bank/allocate-marks", json=payload)
    assert response.status_code == 400
    assert "at least 1 question" in response.json()["detail"]

def test_allocate_marks_case_insensitivity():
    """
    Verifies that difficulty keys like 'Easy', 'Normal', 'Hard' are normalized.
    """
    payload = {
        "total_marks": 15,
        "difficulty_counts": {
            "Easy": 2,
            "Normal": 2,
            "Hard": 1
        }
    }
    response = client.post("/api/question-bank/allocate-marks", json=payload)
    assert response.status_code == 200
    data = response.json()
    assert data["total_questions"] == 5
    assert sum(a["mark"] for a in data["allocations"]) == 15

def test_allocate_marks_deterministic_and_stateless(db_session):
    """
    Verifies multiple calls produce identical results and create no database entries.
    """
    payload = {
        "total_marks": 50,
        "difficulty_counts": {
            "easy": 4,
            "normal": 6,
            "hard": 4
        }
    }

    initial_q_count = db_session.query(Question).count()

    res1 = client.post("/api/question-bank/allocate-marks", json=payload).json()
    res2 = client.post("/api/question-bank/allocate-marks", json=payload).json()

    assert res1 == res2

    final_q_count = db_session.query(Question).count()
    assert initial_q_count == final_q_count
