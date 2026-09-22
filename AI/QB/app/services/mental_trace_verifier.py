"""
Mental-Trace Verification for LLM-generated coding questions.

There is no code-execution sandbox in this deployment, so generated test cases
can never be *executed* to confirm their `expected_output`. Instead, a second,
independent LLM pass traces the reference solution by hand:

1. The verifier receives the reference solution and ONLY the raw test inputs —
   never the expected outputs the generator itself produced. This mirrors a
   regression suite catching a bug in the code under test: if the generator
   hallucinated `expected_output`, the verifier has no way to copy it and must
   derive the true value from the code.
2. For every test input, the verifier mentally simulates the reference solution
   step by step and predicts the concrete Python return value (or error).
3. Predictions are compared to the claimed `expected_output` with a
   normalization layer (JSON-equality with string/numeric canonicalization),
   because LLM JSON often renders the same Python value as `"{\"a\": 1}"` vs
   `{'a': 1}`, `"12.56"` vs `12.56`, or `"[4, 16, 36]"` vs `[4, 16, 36]`.

The result is a per-case verdict report used by the coding generator to drive
its self-heal regeneration loop, and finally stored on the question record so
instructors can audit exactly what was verified before the question shipped.
"""

import os
import json
import logging
import re
from typing import Any, Dict, List, Optional

logger = logging.getLogger(__name__)

# Deep traces burn tokens; reasoning models can spend a lot before the JSON.
_MAX_TRACE_TOKENS = 3000

_SYSTEM_PROMPT = (
    "You are a meticulous Python execution tracer acting as a QA engineer.\n"
    "NO CODE CAN BE EXECUTED — you must mentally simulate the code by hand.\n\n"
    "PROTOCOL, for each test input:\n"
    "1. Write out the function call with the concrete argument values.\n"
    "2. Trace the reference solution line by line, tracking every variable. "
    "Do NOT skip or summarize steps.\n"
    "3. State the exact value the function returns. If the code raises an "
    "exception (IndexError, TypeError, ZeroDivisionError, ...), write "
    "'<Error: ExceptionType>'. If it returns nothing, write 'None'.\n\n"
    "ABSOLUTE INTEGRITY RULES:\n"
    "- Report the value the code ACTUALLY produces, never what a correct "
    "solution SHOULD produce. If the code looks buggy, trace the bug faithfully.\n"
    "- You are being tested against this exact code. Any mismatch between your "
    "prediction and the true behavior of the code is a failure.\n"
    "- Reproduce Python value literals exactly: strings with quotes, floats "
    "with decimals (e.g. 12.56), lists as [..], dicts as {..}, booleans as "
    "true/false.\n\n"
    "Return ONLY valid JSON matching this schema:\n"
    "{\n"
    '  "predictions": [\n'
    '    {"index": 0, "trace": "<concise step-by-step trace>", "predicted_output": "<the exact returned value, or <Error: X> / None>"}\n'
    "  ]\n"
    "}"
)


def _strip_think_blocks(text: str) -> str:
    if "<think>" in text:
        text = re.sub(r"<think>.*?</think>", "", text, flags=re.DOTALL)
        text = re.sub(r"<think>.*$", "", text, flags=re.DOTALL)
    return text.strip()


def _extract_json_object(text: str) -> Optional[dict]:
    """Pull the outermost JSON object out of a (possibly fenced) LLM response."""
    if not text:
        return None
    c = _strip_think_blocks(text.strip())
    if c.startswith("```json"):
        c = c[7:]
    elif c.startswith("```"):
        c = c[3:]
    if c.endswith("```"):
        c = c[:-3]
    c = c.replace("\u202f", " ").replace("\u00a0", " ").strip()
    try:
        data = json.loads(c)
        if isinstance(data, dict):
            return data
    except Exception:
        pass
    start, end = c.find("{"), c.rfind("}")
    if start != -1 and end > start:
        try:
            data = json.loads(c[start:end + 1])
            if isinstance(data, dict):
                return data
        except Exception:
            pass
    return None


def _canonical(value: Any) -> Any:
    """
    Canonicalize a Python value for comparison: dict/list/tuple recurse,
    strings that parse as JSON structures are unwrapped (an LLM may serialize
    the same container as a literal string), numeric strings become numbers,
    everything else passes through (None, bool, int, float, ...).
    """
    if isinstance(value, str):
        s = value.strip()
        if s.startswith(("{", "[")) and s.endswith(("}", "]")):
            try:
                return _canonical(json.loads(s))
            except Exception:
                return s
        try:
            return float(s)
        except (TypeError, ValueError):
            return s
    if isinstance(value, bool):
        return value
    if isinstance(value, (list, tuple)):
        return [_canonical(v) for v in value]
    if isinstance(value, dict):
        return {str(k): _canonical(v) for k, v in value.items()}
    return value


def outputs_match(claimed: Any, predicted: Any) -> bool:
    """
    Equality check between the generator's claimed expected_output and the
    verifier's independently predicted output, after canonicalization.
    Floats are compared with a tiny tolerance (rounding artifact tolerance).
    """
    a, b = _canonical(claimed), _canonical(predicted)

    if isinstance(a, bool) or isinstance(b, bool):
        return a is b
    if isinstance(a, (int, float)) and isinstance(b, (int, float)):
        return abs(float(a) - float(b)) <= 1e-9 * max(1.0, abs(float(a)))
    if isinstance(a, list) and isinstance(b, list):
        return len(a) == len(b) and all(outputs_match(x, y) for x, y in zip(a, b))
    if isinstance(a, dict) and isinstance(b, dict):
        return a.keys() == b.keys() and all(outputs_match(a[k], b[k]) for k in a)
    return a == b


def _is_error_prediction(predicted: Any) -> bool:
    return isinstance(predicted, str) and predicted.strip().lower().startswith("<error")


def _predict_with_llm(
    reference_solution: str,
    function_name: str,
    test_cases: List[Dict[str, Any]],
) -> Optional[List[Dict[str, Any]]]:
    """
    Ask the LLM pool to trace the reference solution over every test input.
    Returns the raw predictions list, or None when the LLM is unavailable
    (testing env, no keys, pool exhausted) or the response is unparseable.
    """
    if os.getenv("APP_ENV") == "testing":
        return None

    try:
        from app.services.llm_pool import get_resilient_llm
        llm = get_resilient_llm()

        inputs_block = "\n".join(
            f"  Test {idx}: call `{function_name}` with args = {json.dumps(tc.get('input'))}"
            for idx, tc in enumerate(test_cases)
        )
        user_prompt = (
            f"Function name: `{function_name}`\n\n"
            f"Reference solution to trace:\n```python\n{reference_solution}\n```\n\n"
            f"Test inputs (call the function with exactly these arguments):\n{inputs_block}\n\n"
            f"Mentally trace the code for every test input and return the JSON "
            f"predictions. Report what the code ACTUALLY returns, bugs included."
        )

        completion = llm.chat_completion(
            messages=[
                {"role": "system", "content": _SYSTEM_PROMPT},
                {"role": "user", "content": user_prompt},
            ],
            temperature=0.0,
            max_tokens=_MAX_TRACE_TOKENS,
            response_format={"type": "json_object"},
        )
        data = _extract_json_object(completion.choices[0].message.content or "")
        predictions = data.get("predictions") if isinstance(data, dict) else None
        return predictions if isinstance(predictions, list) else None
    except Exception as e:
        logger.warning("Mental-trace verification LLM call failed after pool failover: %s", e)
        return None


def verify_reference_solution(
    reference_solution: str,
    function_name: str,
    test_cases: List[Dict[str, Any]],
    _predictions: Optional[List[Dict[str, Any]]] = None,
) -> Dict[str, Any]:
    """
    Verify that every test case's claimed `expected_output` matches an
    independent mental trace of the reference solution.

    `_predictions` is a private test seam: when provided it replaces the LLM
    trace call so unit tests can exercise the comparison logic deterministically.

    Returns a report dict:
        {
            "is_perfect": bool,                # all cases passed AND at least one case verified
            "passed_tests": int,
            "total_tests": int,
            "mode": "llm_trace" | "llm_unavailable",
            "failed_cases": [                  # only failing cases
                {
                    "index": int,
                    "input": <raw test input>,
                    "claimed_output": <expected_output>,
                    "predicted_output": <verifier's trace result>,
                    "trace": "<reasoning excerpt>",
                    "reason": "output_mismatch" | "prediction_error"
                }
            ]
        }

    Fail-safe design: when the verifier LLM is unavailable, the report is
    `mode="llm_unavailable"`, `is_perfect=False`, with no failed cases — the
    caller decides whether that blocks acceptance (the generator treats it as
    not verified, never as silently passing).
    """
    total = len(test_cases or [])

    predictions = (
        _predictions
        if _predictions is not None
        else _predict_with_llm(reference_solution, function_name, test_cases or [])
    )
    if predictions is None:
        return {
            "is_perfect": False,
            "passed_tests": 0,
            "total_tests": total,
            "mode": "llm_unavailable",
            "failed_cases": [],
        }

    by_index: Dict[int, Dict[str, Any]] = {}
    for p in predictions:
        if not isinstance(p, dict):
            continue
        try:
            idx = int(p.get("index"))
        except (TypeError, ValueError):
            continue
        by_index[idx] = p

    failed_cases: List[Dict[str, Any]] = []
    passed = 0
    for idx, tc in enumerate(test_cases or []):
        pred = by_index.get(idx)
        if pred is None:
            failed_cases.append({
                "index": idx,
                "input": tc.get("input"),
                "claimed_output": tc.get("expected_output"),
                "predicted_output": None,
                "trace": "",
                "reason": "prediction_missing",
            })
            continue

        predicted = pred.get("predicted_output")
        if _is_error_prediction(predicted):
            failed_cases.append({
                "index": idx,
                "input": tc.get("input"),
                "claimed_output": tc.get("expected_output"),
                "predicted_output": predicted,
                "trace": str(pred.get("trace") or "")[:400],
                "reason": "prediction_error",
            })
            continue

        if outputs_match(tc.get("expected_output"), predicted):
            passed += 1
        else:
            failed_cases.append({
                "index": idx,
                "input": tc.get("input"),
                "claimed_output": tc.get("expected_output"),
                "predicted_output": predicted,
                "trace": str(pred.get("trace") or "")[:400],
                "reason": "output_mismatch",
            })

    return {
        "is_perfect": total > 0 and passed == total,
        "passed_tests": passed,
        "total_tests": total,
        "mode": "llm_trace",
        "failed_cases": failed_cases,
    }


def build_correction_feedback(report: Dict[str, Any]) -> str:
    """
    Render a failed verification report into a concrete correction prompt for
    the generator's self-heal regeneration call (fed to the LLM as
    'CRITICAL VERIFICATION ERROR IN PREVIOUS ATTEMPT').
    """
    failed = report.get("failed_cases") or []
    if not failed:
        return (
            "The previous attempt could not be verified because the output "
            "tracing service was unavailable. Regenerate the question, making "
            "the reference solution as simple and unambiguous as possible."
        )

    lines = []
    for fc in failed:
        reason = fc.get("reason", "output_mismatch")
        if reason == "prediction_error":
            lines.append(
                f"- Test {fc.get('index')}: input={json.dumps(fc.get('input'))} — "
                f"the reference solution raises {fc.get('predicted_output')} on this input, "
                "but it must run cleanly on every test case."
            )
        else:
            lines.append(
                f"- Test {fc.get('index')}: input={json.dumps(fc.get('input'))} — "
                f"the reference solution actually returns {json.dumps(fc.get('predicted_output'))}, "
                f"but the test case claims {json.dumps(fc.get('claimed_output'))}."
            )

    return (
        "An independent trace of your reference solution disagrees with the "
        "test cases you generated. Fix the mismatch — you may either correct "
        "the expected_output values to what the code truly returns, or fix "
        "the reference solution so it genuinely satisfies the stated tests:\n"
        + "\n".join(lines)
    )
