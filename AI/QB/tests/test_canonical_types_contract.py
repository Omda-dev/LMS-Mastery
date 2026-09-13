import pytest
import json
import re
from fastapi.testclient import TestClient
from app.main import app
from app.services.distribution_planner import build_distribution_plan, CORE_TYPE_MAP
from app.models.question import QuestionType
from app.workflows.question_generator import (
    GeneratedQuestionOutput,
    validate_and_normalize_question_output,
    _clean_option_text,
)

client = TestClient(app)

def test_canonical_type_mapping():
    """Verify CORE_TYPE_MAP maps all 7 LMS canonical types to valid DB core types."""
    assert CORE_TYPE_MAP["single_choice"] == ("mcq", "single_choice")
    assert CORE_TYPE_MAP["multiple_response"] == ("mcq", "multiple_response")
    assert CORE_TYPE_MAP["true_false"] == ("true_false", "true_false")
    assert CORE_TYPE_MAP["short_answer"] == ("essay", "short_answer")
    assert CORE_TYPE_MAP["open_response"] == ("essay", "open_response")
    assert CORE_TYPE_MAP["numeric"] == ("essay", "numeric")
    assert CORE_TYPE_MAP["code"] == ("coding", "code")

def test_distribution_planner_all_7_canonical_types():
    """Verify build_distribution_plan generates exactly 7 tasks for the 7 canonical types."""
    plans = build_distribution_plan(
        total_questions=7,
        total_grade=14,
        selected_module_ids=["2"],
        selected_session_ids=["2_1"],
        session_breakdown={
            "2_1": {"module_id": "2", "weight": 100, "easy": 3, "normal": 2, "hard": 2}
        },
        question_type_counts={
            "single_choice": 1,
            "multiple_response": 1,
            "true_false": 1,
            "short_answer": 1,
            "open_response": 1,
            "numeric": 1,
            "code": 1
        }
    )
    assert len(plans) == 1
    tasks = plans[0].tasks
    assert len(tasks) == 7

    subtypes = [t.subtype for t in tasks]
    assert "single_choice" in subtypes
    assert "multiple_response" in subtypes
    assert "true_false" in subtypes
    assert "short_answer" in subtypes
    assert "open_response" in subtypes
    assert "numeric" in subtypes
    assert "code" in subtypes

    types = [t.type for t in tasks]
    assert types.count("mcq") == 2
    assert types.count("true_false") == 1
    assert types.count("essay") == 3  # short_answer, open_response, numeric
    assert types.count("coding") == 1 # code

def test_validate_and_normalize_multiple_response():
    """Verify multiple_response normalization produces at least 2 distinct correct answers in list format and rubric=None."""
    raw = GeneratedQuestionOutput(
        question_text="Which of the following are hyperparameters in Transformers?",
        options=["Learning rate", "Number of attention heads", "GPU clock speed", "SSD write speed"],
        answer="Learning rate; Number of attention heads",
        explanation="Learning rate and head count are hyperparameters.",
        rubric={"criteria": ["something"]}
    )
    normalized = validate_and_normalize_question_output(
        out=raw,
        q_type="mcq",
        difficulty="normal",
        scoped_doc_ids=[],
        subtype="multiple_response"
    )
    assert isinstance(normalized.answer, list)
    assert len(normalized.answer) >= 2
    assert "Learning rate" in normalized.answer
    assert "Number of attention heads" in normalized.answer
    assert normalized.rubric is None
    assert normalized.coding_config is None

def test_validate_and_normalize_numeric():
    """Verify numeric normalization extracts clean scalar numeric string and sets rubric=None."""
    raw = GeneratedQuestionOutput(
        question_text="What is the head dimension d_k?",
        answer="The calculated value is 64 dimensions.",
        explanation="512 / 8 = 64.",
        rubric={"criteria": ["something"]}
    )
    normalized = validate_and_normalize_question_output(
        out=raw,
        q_type="essay",
        difficulty="easy",
        scoped_doc_ids=[],
        subtype="numeric"
    )
    assert normalized.answer == "64"
    assert normalized.rubric is None
    assert normalized.options is None
    assert normalized.coding_config is None

def test_validate_and_normalize_short_answer_and_open_response():
    """Verify short_answer and open_response preserve rubric and clear options."""
    # Short answer
    raw_sa = GeneratedQuestionOutput(
        question_text="Define autoregression.",
        answer="Predicting next token based on prior tokens.",
        rubric=None
    )
    norm_sa = validate_and_normalize_question_output(
        out=raw_sa,
        q_type="essay",
        difficulty="easy",
        scoped_doc_ids=[],
        subtype="short_answer"
    )
    assert norm_sa.rubric is not None
    assert len(norm_sa.rubric.get("criteria", [])) > 0
    assert norm_sa.options is None

    # Open response
    raw_or = GeneratedQuestionOutput(
        question_text="Explain scaled dot-product attention mechanics.",
        answer="Detailed mathematical explanation.",
        rubric=None
    )
    norm_or = validate_and_normalize_question_output(
        out=raw_or,
        q_type="essay",
        difficulty="hard",
        scoped_doc_ids=[],
        subtype="open_response"
    )
    assert norm_or.rubric is not None
    assert len(norm_or.rubric.get("criteria", [])) > 0
    assert norm_or.options is None

def test_direct_generation_all_7_canonical_types_contract():
    """End-to-end API verification for all 7 LMS canonical types."""
    payload = {
        "diploma_id": "ai_mastery",
        "total_marks": 25,
        "modules": [
            {
                "module_id": "2",
                "sessions": [
                    {"session_id": "2_1", "weight": 100, "easy": 3, "normal": 2, "hard": 2}
                ]
            }
        ],
        "question_type_counts": {
            "single_choice": 1,
            "multiple_response": 1,
            "true_false": 1,
            "short_answer": 1,
            "open_response": 1,
            "numeric": 1,
            "code": 1
        }
    }
    response = client.post("/api/question-bank/generate", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 201, response.text
    data = response.json()
    assert data["status"] == "success"
    assert data["total_generated"] == 7

    questions = data["questions"]
    subtypes_found = {q.get("subtype") for q in questions}
    assert subtypes_found == {
        "single_choice",
        "multiple_response",
        "true_false",
        "short_answer",
        "open_response",
        "numeric",
        "code"
    }

    # Verify wire types strictly adhere to database check constraint
    wire_types = {q["type"] for q in questions}
    assert wire_types.issubset({"mcq", "true_false", "essay", "coding"})

    # 1. single_choice
    sc = next(q for q in questions if q["subtype"] == "single_choice")
    assert sc["type"] == "mcq"
    assert isinstance(sc["answer"], str)
    assert len(sc["options"]) == 4
    assert sc.get("rubric") is None

    # 2. multiple_response
    mr = next(q for q in questions if q["subtype"] == "multiple_response")
    assert mr["type"] == "mcq"
    assert isinstance(mr["answer"], list)
    assert len(mr["answer"]) >= 2
    assert len(mr["options"]) == 4
    for ans_item in mr["answer"]:
        assert ans_item in mr["options"]
    assert mr.get("rubric") is None

    # 3. true_false
    tf = next(q for q in questions if q["subtype"] == "true_false")
    assert tf["type"] == "true_false"
    assert tf["answer"] in ["True", "False"]
    assert tf.get("rubric") is None

    # 4. short_answer
    sa = next(q for q in questions if q["subtype"] == "short_answer")
    assert sa["type"] == "essay"
    assert isinstance(sa["answer"], str)
    assert sa.get("rubric") is not None
    assert "criteria" in sa["rubric"]

    # 5. open_response
    orp = next(q for q in questions if q["subtype"] == "open_response")
    assert orp["type"] == "essay"
    assert isinstance(orp["answer"], str)
    assert orp.get("rubric") is not None
    assert "criteria" in orp["rubric"]

    # 6. numeric
    num = next(q for q in questions if q["subtype"] == "numeric")
    assert num["type"] == "essay"
    assert isinstance(num["answer"], str)
    assert re.match(r'^[-+]?\d*\.?\d+$', num["answer"]) is not None
    assert num.get("rubric") is None

    # 7. code
    cd = next(q for q in questions if q["subtype"] == "code")
    assert cd["type"] == "coding"
    assert isinstance(cd["answer"], str)
    assert cd.get("rubric") is not None
    assert cd.get("coding_config") is not None
    assert cd["coding_config"].get("language") == "python"
