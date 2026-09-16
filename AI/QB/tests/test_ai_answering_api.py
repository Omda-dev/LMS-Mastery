import os
os.environ["APP_ENV"] = "testing"
import pytest
from fastapi.testclient import TestClient
from unittest.mock import patch, MagicMock

from app.main import app
from app.database import get_db
from app.models.question import Question, QuestionStatus, QuestionType
from app.services.ai_answering_service import FORBIDDEN_PHRASES, sanitize_why_explanation

@pytest.fixture(autouse=True)
def override_get_db_session(db_session):
    def _get_db():
        try:
            yield db_session
        finally:
            pass

    app.dependency_overrides[get_db] = _get_db
    yield
    app.dependency_overrides.clear()

client = TestClient(app)


@pytest.fixture
def sample_theory_question(db_session, seed_data):
    """Creates a sample theory/essay question in the Question Bank."""
    q = Question(
        id="qb-q-theory-001",
        question_text="Explain the role of the Softmax function in the Self-Attention mechanism.",
        answer="The Softmax function normalizes attention scores into a probability distribution summing to 1, determining how much focus each token places on other tokens.",
        difficulty="normal",
        type="essay",
        subtype="short_answer",
        mark=5,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        explanation="Softmax exponentiates dot products and divides by the sum to obtain attention weights.",
        rubric={"criteria": ["Mentions probability distribution summing to 1", "Explains weighting or focus across tokens"]},
        created_by="instructor-1"
    )
    db_session.add(q)
    db_session.commit()
    db_session.refresh(q)
    return q


@pytest.fixture
def sample_coding_question(db_session, seed_data):
    """Creates a sample coding question in the Question Bank."""
    q = Question(
        id="qb-q-coding-002",
        question_text="Write a Python function `compute_attention_weights(scores)` that applies softmax along the last axis.",
        answer="import numpy as np\ndef compute_attention_weights(scores):\n    exp_scores = np.exp(scores - np.max(scores, axis=-1, keepdims=True))\n    return exp_scores / np.sum(exp_scores, axis=-1, keepdims=True)",
        difficulty="hard",
        type="coding",
        subtype="code",
        mark=10,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        explanation="Numerically stable softmax subtracts the max before exponentiating.",
        rubric={"criteria": ["Subtracts max for numerical stability", "Divides by sum along axis -1"]},
        coding_config={
            "language": "python",
            "starter_code": "def compute_attention_weights(scores):\n    pass",
            "requirements": ["Use NumPy", "Numerically stable softmax", "Return array of same shape"],
            "expected_behavior": "Input array of scores, output normalized attention probabilities"
        },
        created_by="instructor-1"
    )
    db_session.add(q)
    db_session.commit()
    db_session.refresh(q)
    return q


# ------------------------------------------------------------------------------
# 1. Normal / Theory Answers
# ------------------------------------------------------------------------------
def test_normal_answer_correct(sample_theory_question):
    """A correct answer receives full or high marks with a clear why explanation."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "The Softmax function normalizes attention scores into a probability distribution summing to 1, weighting token focus.",
        "mark": 5
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()

    assert data["question_id"] == sample_theory_question.id
    assert data["max_mark"] == 5.0
    assert data["grade"] == 5.0
    assert 0 <= data["grade"] <= 5.0
    assert "correct" in data["why"].lower() or "sufficiently" in data["why"].lower()


def test_normal_answer_incomplete(sample_theory_question):
    """An incomplete answer receives partial marks and explains what is missing."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "It normalizes values.",
        "mark": 5
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()

    assert data["question_id"] == sample_theory_question.id
    assert data["max_mark"] == 5.0
    assert 0.0 <= data["grade"] < 5.0
    assert len(data["why"]) > 0


def test_normal_answer_empty_or_whitespace(sample_theory_question):
    """Empty or whitespace answer receives 0 marks."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "   ",
        "mark": 5
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()

    assert data["grade"] == 0.0
    assert "incomplete" in data["why"].lower() or "no response" in data["why"].lower()


# ------------------------------------------------------------------------------
# 2. Coding Answers
# ------------------------------------------------------------------------------
def test_coding_answer_correct(sample_coding_question):
    """A correct coding answer satisfying coding_config receives full marks."""
    code = (
        "import numpy as np\n"
        "def compute_attention_weights(scores):\n"
        "    exp_scores = np.exp(scores - np.max(scores, axis=-1, keepdims=True))\n"
        "    return exp_scores / np.sum(exp_scores, axis=-1, keepdims=True)"
    )
    payload = {
        "question_id": sample_coding_question.id,
        "student_answer": code,
        "mark": 10
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()

    assert data["question_id"] == sample_coding_question.id
    assert data["max_mark"] == 10.0
    assert data["grade"] == 10.0
    assert "correct" in data["why"].lower() or "sufficiently" in data["why"].lower()


def test_coding_answer_placeholder_or_stub(sample_coding_question):
    """Placeholder code like 'pass' receives 0 marks."""
    payload = {
        "question_id": sample_coding_question.id,
        "student_answer": "def compute_attention_weights(scores):\n    pass",
        "mark": 10
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200, response.text
    data = response.json()

    assert data["grade"] == 0.0
    assert "incomplete" in data["why"].lower() or "placeholder" in data["why"].lower()


# ------------------------------------------------------------------------------
# 3. Invalid Question IDs & Invalid Marks
# ------------------------------------------------------------------------------
def test_invalid_question_id_returns_404():
    """Non-existent question ID returns HTTP 404."""
    payload = {
        "question_id": "non-existent-uuid-9999",
        "student_answer": "Some answer",
        "mark": 5
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 404
    assert "not found in Question Bank" in response.json()["detail"]


def test_invalid_mark_zero_returns_400(sample_theory_question):
    """Mark of 0 returns HTTP 400."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "Valid answer",
        "mark": 0
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 400
    assert "must be greater than 0" in response.json()["detail"]


def test_invalid_mark_negative_returns_400(sample_theory_question):
    """Negative mark returns HTTP 400."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "Valid answer",
        "mark": -10
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 400
    assert "must be greater than 0" in response.json()["detail"]


def test_empty_question_id_returns_400():
    """Empty question ID returns HTTP 400 or 422."""
    payload = {
        "question_id": "   ",
        "student_answer": "Valid answer",
        "mark": 5
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code in [400, 422]


# ------------------------------------------------------------------------------
# 4. Out-of-Range AI Grades (Clamping Guardrails)
# ------------------------------------------------------------------------------
def test_out_of_range_grade_clamped_above_mark(sample_theory_question):
    """If AI returns a grade higher than mark, it is clamped to mark."""
    with patch("app.api.ai_answering.evaluate_student_answer", return_value=(999.0, "Great answer.")):
        payload = {
            "question_id": sample_theory_question.id,
            "student_answer": "Any answer",
            "mark": 5
        }
        response = client.post("/api/question-bank/Ai_answering", json=payload)
        assert response.status_code == 200
        data = response.json()
        assert data["grade"] == 5.0
        assert data["grade"] <= 5.0


def test_out_of_range_grade_clamped_below_zero(sample_theory_question):
    """If AI returns a negative grade, it is clamped to 0.0."""
    with patch("app.api.ai_answering.evaluate_student_answer", return_value=(-15.0, "Terrible answer.")):
        payload = {
            "question_id": sample_theory_question.id,
            "student_answer": "Any answer",
            "mark": 5
        }
        response = client.post("/api/question-bank/Ai_answering", json=payload)
        assert response.status_code == 200
        data = response.json()
        assert data["grade"] == 0.0
        assert data["grade"] >= 0.0



# ------------------------------------------------------------------------------
# 5. Zero DB Persistence (Stateless Verification)
# ------------------------------------------------------------------------------
def test_stateless_zero_db_persistence(sample_theory_question, db_session):
    """Verifies that calling the endpoint does NOT persist or mutate any database rows."""
    q_count_before = db_session.query(Question).count()

    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "Normalizing attention scores.",
        "mark": 5
    }

    # Call endpoint 3 times
    for _ in range(3):
        res = client.post("/api/question-bank/Ai_answering", json=payload)
        assert res.status_code == 200

    q_count_after = db_session.query(Question).count()
    assert q_count_before == q_count_after


# ------------------------------------------------------------------------------
# 6. Zero Meta-Reference Verification in 'why' Explanation
# ------------------------------------------------------------------------------
def test_why_explanation_contains_no_forbidden_phrases(sample_theory_question):
    """Verifies that the why explanation does not mention rubric, model answer, criteria, etc."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "It computes softmax.",
        "mark": 5
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200
    why = response.json()["why"].lower()

    for pattern in FORBIDDEN_PHRASES:
        import re
        assert not re.search(pattern, why), f"Forbidden pattern '{pattern}' found in why: '{why}'"


def test_sanitize_why_explanation_scrubs_leakage():
    """Unit test verifying the sanitizer replaces leaked reference/rubric phrasing."""
    leaked = "Compared to the reference answer, the student omitted the second criteria of the rubric."
    cleaned = sanitize_why_explanation(leaked)
    assert "reference answer" not in cleaned.lower()
    assert "rubric" not in cleaned.lower()
    assert "criteria" not in cleaned.lower()


# ------------------------------------------------------------------------------
# 7. Endpoint Route Aliases
# ------------------------------------------------------------------------------
def test_endpoint_route_aliases(sample_theory_question):
    """Verifies endpoint is accessible under /Ai_answering, /ai_answering, and /ai-answering."""
    payload = {
        "question_id": sample_theory_question.id,
        "student_answer": "The Softmax function normalizes attention scores into a probability distribution summing to 1.",
        "mark": 5
    }

    routes = [
        "/api/question-bank/Ai_answering",
        "/api/question-bank/ai_answering",
        "/api/question-bank/ai-answering",
        "/api/Ai_answering",
        "/api/ai_answering",
        "/api/ai-answering",
        "/api/v1/question-bank/Ai_answering",
        "/api/v1/Ai_answering",
    ]

    for route in routes:
        res = client.post(route, json=payload)
        assert res.status_code == 200, f"Route {route} failed: {res.text}"
        assert 0.0 < res.json()["grade"] <= 5.0


# ------------------------------------------------------------------------------
# 8. Strict Grade Quantization (Integer or .5 Only)
# ------------------------------------------------------------------------------
def test_quantize_grade_unit():
    """Verifies that quantize_grade strictly snaps to integers or .5 half-integers."""
    from app.services.ai_answering_service import quantize_grade

    # Test cases: (input, max_mark, expected_output, expected_type)
    cases = [
        (0.0, 10, 0, int),
        (0.2, 10, 0, int),
        (0.3, 10, 0.5, float),
        (0.5, 10, 0.5, float),
        (0.7, 10, 0.5, float),
        (0.8, 10, 1, int),
        (1.0, 10, 1, int),
        (3.2, 10, 3, int),
        (3.3, 10, 3.5, float),
        (3.5, 10, 3.5, float),
        (3.7, 10, 3.5, float),
        (3.8, 10, 4, int),
        (6.67, 10, 6.5, float),
        (6.8, 10, 7, int),
        (9.9, 10, 10, int),
        (10.0, 10, 10, int),
        (15.0, 10, 10, int),  # clamped above
        (-5.0, 10, 0, int),   # clamped below
    ]
    for raw, max_m, expected, exp_type in cases:
        result = quantize_grade(raw, max_m)
        assert result == expected, f"Failed for raw={raw}: got {result}, expected {expected}"
        assert isinstance(result, exp_type), f"Failed type for raw={raw}: got {type(result)}, expected {exp_type}"


def test_endpoint_returns_only_int_or_half_grade(sample_coding_question):
    """Verifies endpoint grade is always an integer or half-integer (.5), nothing else."""
    # Test with partial code
    partial_code = (
        "import numpy as np\n"
        "def compute_attention_weights(scores):\n"
        "    return scores / np.sum(scores)"
    )
    payload = {
        "question_id": sample_coding_question.id,
        "student_answer": partial_code,
        "mark": 10
    }
    response = client.post("/api/question-bank/Ai_answering", json=payload)
    assert response.status_code == 200
    grade = response.json()["grade"]

    # Must be either int (e.g. 0, 1, 2...) or float ending in .5
    is_valid = isinstance(grade, int) or (isinstance(grade, float) and grade % 0.5 == 0)
    assert is_valid, f"Grade {grade} is not an integer or half-integer ending in .5!"

