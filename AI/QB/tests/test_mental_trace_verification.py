"""
Tests for mental-trace verification of generated coding questions:

1. Verifier units: blind-output comparison, normalization tolerance,
   error/missing predictions, fail-safe when the LLM is unavailable.
2. Generator integration: the self-heal regeneration loop feeds concrete
   mismatches back to the LLM, and the curated pre-verified problem ships
   (honestly flagged) when verification never passes.
"""
import pytest

from app.models.question import Question
from app.services.mental_trace_verifier import (
    outputs_match,
    verify_reference_solution,
    build_correction_feedback,
)
from app.workflows.coding_question_generator import (
    CodingProblemDraft,
    generate_verified_coding_questions,
    _get_deterministic_coding_fallback,
)


# ---------------------------------------------------------------------------
# helpers / fixtures
# ---------------------------------------------------------------------------

def _sum_positives_draft() -> CodingProblemDraft:
    """Draft whose reference solution is deliberately buggy: it sums ALL
    numbers instead of only the positive ones, so test case 0's claimed
    expected_output (4) is wrong — the code actually returns 2."""
    return CodingProblemDraft(
        title="Sum of Positives",
        function_name="sum_positives",
        problem_statement="### Problem Description\n\nSum only the positive numbers.",
        starter_code="def sum_positives(nums: list[int]) -> int:\n    pass\n",
        reference_solution="def sum_positives(nums: list[int]) -> int:\n    return sum(nums)\n",
        explanation=None,
        test_cases=[
            {"input": [[1, -2, 3]], "expected_output": 4, "is_hidden": False},
            {"input": [[]], "expected_output": 0, "is_hidden": False},
        ],
        requirements=[],
        rubric={"criteria": ["Sums only positives"]},
    )

def _fail_report() -> dict:
    return {
        "is_perfect": False,
        "passed_tests": 1,
        "total_tests": 2,
        "mode": "llm_trace",
        "failed_cases": [{
            "index": 0,
            "input": [[1, -2, 3]],
            "claimed_output": 4,
            "predicted_output": 2,
            "trace": "sum(1, -2, 3) = 2",
            "reason": "output_mismatch",
        }],
    }

def _pass_report() -> dict:
    return {
        "is_perfect": True,
        "passed_tests": 2,
        "total_tests": 2,
        "mode": "llm_trace",
        "failed_cases": [],
    }


# ---------------------------------------------------------------------------
# 1. Verifier units: outputs_match normalization
# ---------------------------------------------------------------------------

def test_outputs_match_numeric_string_coercion():
    assert outputs_match(12.56, "12.56") is True
    assert outputs_match(6, "6") is True
    assert outputs_match(4, "4.0") is True

def test_outputs_match_serialized_containers():
    # LLM often renders the same Python container as a JSON string
    assert outputs_match({"apple": 3}, '{"apple": 3}') is True
    assert outputs_match([4, 16, 36], "[4, 16, 36]") is True
    assert outputs_match({"a": [1, 2]}, '{"a": ["1", "2"]}') is True

def test_outputs_match_structural_mismatches():
    assert outputs_match(4, 5) is False
    assert outputs_match({"a": 1}, {"a": 2}) is False
    assert outputs_match({"a": 1}, {"b": 1}) is False
    assert outputs_match([1, 2], [1, 2, 3]) is False
    assert outputs_match(None, 0) is False
    assert outputs_match(True, 1) is False  # bools never equal numbers
    assert outputs_match(True, True) is True

# ---------------------------------------------------------------------------
# 2. Verifier units: verify_reference_solution report
# ---------------------------------------------------------------------------

def test_verify_report_all_pass():
    predictions = [
        {"index": 0, "trace": "1+3=4", "predicted_output": "4"},   # string-coerced
        {"index": 1, "trace": "empty", "predicted_output": 0},
    ]
    report = verify_reference_solution(
        reference_solution="def sum_positives(nums):\n    return sum(nums)\n",
        function_name="sum_positives",
        test_cases=_sum_positives_draft().test_cases,
        _predictions=predictions,
    )
    assert report["is_perfect"] is True
    assert report["passed_tests"] == 2
    assert report["mode"] == "llm_trace"
    assert report["failed_cases"] == []

def test_verify_report_flags_mismatch_and_error():
    predictions = [
        {"index": 0, "trace": "sum=2", "predicted_output": 2},              # mismatch
        {"index": 1, "trace": "1/0", "predicted_output": "<Error: ZeroDivisionError>"},
    ]
    report = verify_reference_solution(
        reference_solution="def f(nums):\n    return sum(nums)\n",
        function_name="f",
        test_cases=[
            {"input": [[1, -2, 3]], "expected_output": 4, "is_hidden": False},
            {"input": [[0]], "expected_output": 0, "is_hidden": True},
        ],
        _predictions=predictions,
    )
    assert report["is_perfect"] is False
    assert report["passed_tests"] == 0
    reasons = [fc["reason"] for fc in report["failed_cases"]]
    assert reasons == ["output_mismatch", "prediction_error"]
    assert report["failed_cases"][0]["claimed_output"] == 4
    assert report["failed_cases"][0]["predicted_output"] == 2

def test_verify_report_flags_missing_prediction():
    # LLM omitted test 1 entirely -> cannot count as verified
    predictions = [{"index": 0, "trace": "ok", "predicted_output": 4}]
    report = verify_reference_solution(
        reference_solution="def f(nums):\n    return sum(nums)\n",
        function_name="f",
        test_cases=_sum_positives_draft().test_cases,
        _predictions=predictions,
    )
    assert report["is_perfect"] is False
    assert report["passed_tests"] == 1
    assert report["failed_cases"][0]["reason"] == "prediction_missing"

def test_verify_report_fail_safe_when_llm_unavailable():
    # APP_ENV=testing (set in conftest) makes the LLM call return None
    report = verify_reference_solution(
        reference_solution="def f(nums):\n    return sum(nums)\n",
        function_name="f",
        test_cases=_sum_positives_draft().test_cases,
    )
    assert report["mode"] == "llm_unavailable"
    assert report["is_perfect"] is False
    assert report["failed_cases"] == []
    assert report["total_tests"] == 2

# ---------------------------------------------------------------------------
# 3. Verifier units: correction feedback rendering
# ---------------------------------------------------------------------------

def test_correction_feedback_describes_mismatch():
    text = build_correction_feedback(_fail_report())
    assert "actually returns 2" in text
    assert "claims 4" in text
    assert "Test 0" in text

def test_correction_feedback_describes_crash():
    report = {
        "failed_cases": [{
            "index": 2,
            "input": [[0]],
            "claimed_output": 0,
            "predicted_output": "<Error: ZeroDivisionError>",
            "trace": "",
            "reason": "prediction_error",
        }]
    }
    text = build_correction_feedback(report)
    assert "raises <Error: ZeroDivisionError>" in text
    assert "must run cleanly" in text

def test_correction_feedback_unavailable_message():
    text = build_correction_feedback({"failed_cases": []})
    assert "unavailable" in text

# ---------------------------------------------------------------------------
# 4. Generator integration: self-heal loop succeeds on attempt 2
# ---------------------------------------------------------------------------

def test_generator_self_heal_loop(db_session, seed_data, monkeypatch):
    from app.workflows import coding_question_generator as gen

    calls = []

    def fake_prompt(topic, difficulty, w3_reference, feedback_correction=None):
        calls.append(feedback_correction)
        return _sum_positives_draft()

    reports = [_fail_report(), _pass_report()]

    def fake_verify(draft):
        return reports.pop(0)

    monkeypatch.setattr(gen, "_prompt_llm_for_coding_problem", fake_prompt)
    monkeypatch.setattr(gen, "_verify_draft", fake_verify)

    questions = generate_verified_coding_questions(
        topic="lists",
        difficulty="normal",
        count=1,
        module_id="module-1",
        session_id="session-1",
        marks=5,
        db=db_session,
        instructor_id="instructor-1",
    )

    # First attempt failed verification -> regenerated WITH the correction note
    assert len(calls) == 2
    assert calls[0] is None
    assert "actually returns 2" in calls[1]
    assert "claims 4" in calls[1]

    q = questions[0]
    sv = q["sandbox_verification"]
    assert sv["is_perfect"] is True
    assert sv["mode"] == "llm_trace"
    assert sv["fallback_used"] is False
    assert sv["passed_tests"] == 2

    cfg = q["coding_config"]
    assert cfg["verified"] is True
    assert cfg["verification_mode"] == "llm_trace"
    assert [a["is_perfect"] for a in cfg["generation_attempts"]] == [False, True]
    assert cfg["fallback_used"] is False
    assert cfg["mental_trace_verification"]["is_perfect"] is True

    # Persisted with the honest verification metadata
    db_q = db_session.get(Question, q["id"])
    assert db_q is not None
    assert db_q.type == "coding"
    assert db_q.coding_config["verified"] is True
    assert db_q.coding_config["fallback_used"] is False

# ---------------------------------------------------------------------------
# 5. Generator integration: curated fallback when verification never passes
# ---------------------------------------------------------------------------

def test_generator_falls_back_when_all_attempts_fail(db_session, seed_data, monkeypatch):
    from app.workflows import coding_question_generator as gen

    calls = []

    def fake_prompt(topic, difficulty, w3_reference, feedback_correction=None):
        calls.append(feedback_correction)
        return _sum_positives_draft()

    monkeypatch.setattr(gen, "_prompt_llm_for_coding_problem", fake_prompt)
    monkeypatch.setattr(gen, "_verify_draft", lambda draft: _fail_report())

    questions = generate_verified_coding_questions(
        topic="lists",
        difficulty="normal",
        count=1,
        module_id="module-1",
        session_id="session-1",
        marks=5,
        db=db_session,
        instructor_id="instructor-1",
    )

    assert len(calls) == gen.MAX_GENERATION_ATTEMPTS

    q = questions[0]
    sv = q["sandbox_verification"]
    # Curated fallback IS pre-verified, but it is flagged as a fallback
    assert sv["is_perfect"] is True
    assert sv["mode"] == "curated_fallback"
    assert sv["fallback_used"] is True
    assert q["title"] == "Filter and Square Even Numbers"

    cfg = q["coding_config"]
    assert cfg["verified"] is True
    assert cfg["fallback_used"] is True
    assert [a["is_perfect"] for a in cfg["generation_attempts"]] == [False, False]

    db_q = db_session.get(Question, q["id"])
    assert db_q is not None
    assert db_q.coding_config["fallback_used"] is True

# ---------------------------------------------------------------------------
# 6. Generator integration: LLM unavailable -> fallback, no heal attempts
# ---------------------------------------------------------------------------

def test_generator_fallback_when_llm_unavailable(db_session, seed_data, monkeypatch):
    from app.workflows import coding_question_generator as gen

    monkeypatch.setattr(gen, "_prompt_llm_for_coding_problem", lambda *a, **k: None)
    verify_called = []

    monkeypatch.setattr(gen, "_verify_draft", lambda draft: verify_called.append(draft) or _fail_report())

    questions = generate_verified_coding_questions(
        topic="dictionaries",
        difficulty="normal",
        count=1,
        module_id="module-1",
        session_id="session-1",
        marks=5,
        db=db_session,
        instructor_id="instructor-1",
    )

    # No draft -> no verification run, no wasted heal call
    assert verify_called == []

    q = questions[0]
    assert q["title"] == "Word Frequency Counter"
    assert q["sandbox_verification"]["mode"] == "curated_fallback"
    assert q["sandbox_verification"]["fallback_used"] is True
    assert q["coding_config"]["generation_attempts"] == []

    db_q = db_session.get(Question, q["id"])
    assert db_q is not None
    assert db_q.coding_config["verified"] is True

# ---------------------------------------------------------------------------
# 7. Curated fallback sanity: deterministic problems keep coherent test data
# ---------------------------------------------------------------------------

def test_curated_fallbacks_have_consistent_test_counts():
    for topic in ("dictionaries", "oop inheritance", "lists"):
        draft = _get_deterministic_coding_fallback(topic)
        assert 3 <= len(draft.test_cases) <= 6
        for tc in draft.test_cases:
            assert "input" in tc and "expected_output" in tc and "is_hidden" in tc
        assert draft.function_name in draft.starter_code
        assert draft.function_name in draft.reference_solution
