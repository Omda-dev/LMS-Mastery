import pytest
from fastapi.testclient import TestClient
from app.main import app
from app.database import get_db
from app.models.question import Question, QuestionStatus
from app.workflows.coding_question_generator import generate_verified_coding_questions

def test_coding_question_generation_workflow(db_session, seed_data):
    instructor = seed_data["instructor"]

    questions = generate_verified_coding_questions(
        topic="dictionaries",
        difficulty="normal",
        count=1,
        module_id="module-1",
        session_id="session-1",
        diploma_id="diploma-1",
        marks=5,
        db=db_session,
        instructor_id=instructor.id
    )

    assert len(questions) == 1
    q = questions[0]
    assert q["type"] == "coding"
    assert q["difficulty"] == "normal"
    assert q["mark"] == 5
    assert "coding_config" in q
    assert q["coding_config"]["language"] == "python"
    assert len(q["coding_config"]["test_cases"]) >= 3
    assert q["sandbox_verification"]["is_perfect"] is True
    assert q["sandbox_verification"]["passed_tests"] == len(q["test_cases"])

    # Verify saved in question_bank table
    db_q = db_session.get(Question, q["id"])
    assert db_q is not None
    assert db_q.type == "coding"
    assert db_q.status == QuestionStatus.DRAFT
    assert db_q.mark == 5
    assert db_q.coding_config["verified"] is True

def test_generate_coding_endpoint(db_session, seed_data):
    from app.api.deps import get_current_instructor
    from app.models.user import User

    mock_instructor = User(
        id="instructor-1",
        email="prof@mastery.edu",
        full_name="Prof. Alan Turing",
        role="instructor",
        diploma_id="diploma-1"
    )

    def override_get_db():
        try:
            yield db_session
        finally:
            pass

    app.dependency_overrides[get_db] = override_get_db
    app.dependency_overrides[get_current_instructor] = lambda: mock_instructor
    client = TestClient(app)

    payload = {
        "diploma_id": "diploma-1",
        "module_id": "module-1",
        "session_id": "session-1",
        "topic": "OOP inheritance",
        "difficulty": "hard",
        "total_questions": 1,
        "marks": 10
    }

    response = client.post("/api/question-bank/generate-coding", json=payload)
    assert response.status_code == 201
    data = response.json()

    assert data["status"] == "success"
    assert data["total_generated"] == 1
    assert len(data["questions"]) == 1

    q = data["questions"][0]
    assert q["type"] == "coding"
    assert q["difficulty"] == "hard"
    assert q["mark"] == 10
    assert q["sandbox_verification"]["is_perfect"] is True
    assert q["sandbox_verification"]["passed_tests"] >= 3

    app.dependency_overrides.clear()
