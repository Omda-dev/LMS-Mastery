import os
import re
import json
import logging
from typing import Dict, Any, Optional, Union, Tuple

from app.config import settings

logger = logging.getLogger(__name__)

FORBIDDEN_PHRASES = [
    r"\bmodel\s+answer\b",
    r"\breference\s+answer\b",
    r"\bexpected\s+answer\b",
    r"\brubric\b",
    r"\bgrading\s+criteria\b",
    r"\bcriteria\b",
    r"\binternal\s+grading\b",
    r"\bmemory\b",
    r"\baccording\s+to\s+the\s+rubric\b",
    r"\baccording\s+to\s+the\s+reference\b",
    r"\bcompared\s+to\b",
]

def sanitize_why_explanation(why_text: str, default_if_empty: str = "Correct and sufficiently explained.") -> str:
    """
    Ensures the 'why' explanation adheres strictly to zero-meta-reference rules.
    Scrubs forbidden phrases like 'model answer', 'rubric', 'reference answer', etc.
    """
    if not why_text or not why_text.strip():
        return default_if_empty

    cleaned = why_text.strip()

    # Case-insensitive cleanup of forbidden framing
    for pattern in FORBIDDEN_PHRASES:
        cleaned = re.sub(pattern, "the required concepts", cleaned, flags=re.IGNORECASE)

    # Clean up awkward double spaces or artifacts
    cleaned = re.sub(r"\s+", " ", cleaned).strip()
    cleaned = re.sub(r"\s+([.,!?;])", r"\1", cleaned)

    # If first character is lowercase, capitalize it
    if cleaned and cleaned[0].islower():
        cleaned = cleaned[0].upper() + cleaned[1:]

    return cleaned or default_if_empty


def quantize_grade(score: Union[int, float], max_mark: Union[int, float]) -> Union[int, float]:
    """
    Enforces that awarded grades are strictly whole integers or half-integers ending in .5.
    Examples: 0, 1, 2, 3.5, 6.5, 10.
    No other decimal increments (no .25, .33, .67, .75) are permitted.
    Clamped strictly between 0 and max_mark.
    """
    clamped = max(0.0, min(float(score), float(max_mark)))
    stepped = round(clamped * 2) / 2
    stepped = min(stepped, float(max_mark))
    if stepped.is_integer():
        return int(stepped)
    return stepped


def evaluate_student_answer(
    question_data: Dict[str, Any],
    student_answer: str,
    max_mark: Union[int, float]
) -> Tuple[Union[int, float], str]:
    """
    Evaluates a student's answer against a Question Bank question's full metadata.
    
    Args:
        question_data: Dictionary containing question_text, answer, explanation, rubric,
                       type, subtype, coding_config, options.
        student_answer: The student's submitted response.
        max_mark: The maximum mark available for this question (> 0).
        
    Returns:
        Tuple[Union[int, float], str]: (grade as int or half-integer .5 between 0 and max_mark, why explanation).
    """
    max_mark_flt = float(max_mark)
    clean_student_ans = str(student_answer or "").strip()

    # Immediate check for empty submissions
    if not clean_student_ans:
        return 0, "The answer is incomplete because no response was provided."

    q_text = str(question_data.get("question_text") or "").strip()
    ref_answer = str(question_data.get("answer") or "").strip()
    explanation = str(question_data.get("explanation") or "").strip()
    rubric = question_data.get("rubric")
    q_type = str(question_data.get("type") or "").strip().lower()
    q_subtype = str(question_data.get("subtype") or "").strip().lower()
    coding_config = question_data.get("coding_config")

    is_coding = (
        q_type in ["coding", "code"]
        or q_subtype in ["coding", "code"]
        or (isinstance(coding_config, dict) and bool(coding_config.get("starter_code") or coding_config.get("test_cases")))
    )

    # Check for test environment or missing Groq API key (deterministic fallback)
    if os.getenv("APP_ENV") == "testing" or not settings.GROQ_API_KEY:
        return _deterministic_evaluation_fallback(
            q_text=q_text,
            ref_answer=ref_answer,
            rubric=rubric,
            coding_config=coding_config,
            is_coding=is_coding,
            student_answer=clean_student_ans,
            max_mark=max_mark_flt
        )

    # Groq LLM Evaluation
    return _evaluate_with_groq_llm(
        q_text=q_text,
        ref_answer=ref_answer,
        explanation=explanation,
        rubric=rubric,
        coding_config=coding_config,
        is_coding=is_coding,
        student_answer=clean_student_ans,
        max_mark=max_mark_flt
    )


def _evaluate_with_groq_llm(
    q_text: str,
    ref_answer: str,
    explanation: str,
    rubric: Any,
    coding_config: Any,
    is_coding: bool,
    student_answer: str,
    max_mark: float
) -> Tuple[float, str]:
    """
    Calls Groq LLM with strict pedagogical grading rules and structured JSON output.
    When evaluating coding submissions, uses mental simulation (no code execution or sandbox)
    to predict both the reference output and student output across test cases, compares them,
    and determines the grade and 'why' explanation based directly on that output comparison.
    """
    import httpx
    from groq import Groq

    try:
        client = Groq(api_key=settings.GROQ_API_KEY, http_client=httpx.Client(verify=False, timeout=30.0))
    except Exception:
        client = Groq(api_key=settings.GROQ_API_KEY)

    if is_coding:
        system_prompt = (
            "You are an expert programming examiner evaluating a student's code submission.\n"
            "CRITICAL REQUIREMENT: NO CODE EXECUTION ENVIRONMENT IS AVAILABLE. You must mentally simulate and predict code execution.\n\n"
            "MENTAL EVALUATION & OUTPUT COMPARISON PROTOCOL:\n"
            "1. Read the problem statement, technical constraints, target reference solution, and test case inputs.\n"
            "2. Mentally predict/trace what the reference solution outputs for each test case input ('predicted_reference_output').\n"
            "3. Mentally trace the student's submitted code line-by-line on each test case input to predict what output it will actually produce ('predicted_student_output').\n"
            "   - If the student's code raises an unhandled error (e.g., IndexError, TypeError, NameError, SyntaxError), indicate '<Error: ExceptionType>'.\n"
            "   - If it returns nothing or fails to return a value, indicate 'None'.\n"
            "4. Compare the predicted student output with the expected reference output for each test case.\n"
            "5. Award marks based directly on this output comparison and code correctness:\n"
            f"   - Full score ({max_mark}) if predicted student output matches reference output across all test cases.\n"
            "   - Proportional partial credit if predicted student output matches on some test cases but fails on others (e.g. edge cases, boundary conditions, off-by-one errors, unhandled casing).\n"
            "   - 0 marks if the student code produces wrong outputs on all test cases, crashes on all cases, or is just stub/placeholder code (e.g. 'pass', empty return).\n\n"
            "CRITICAL RULES FOR THE 'why' EXPLANATION:\n"
            "- Focus directly on whether the student's code produces the expected outputs and satisfies the logic requirements.\n"
            "- If outputs diverge or errors occur, specify what the student's code produces or fails to handle.\n"
            "- ABSOLUTELY FORBIDDEN: NEVER mention or refer to 'model answer', 'reference answer', 'rubric', 'grading criteria', 'criteria', 'internal grading process', 'memory', or 'guidelines'.\n"
            "- NEVER say 'Compared to the reference...' or 'The rubric states...'.\n"
            "- Keep the explanation concise (1-3 sentences).\n\n"
            "CRITICAL SCORING RULES:\n"
            f"- Award a score between 0 and {max_mark}.\n"
            "- The grade MUST be either a whole integer (e.g. 0, 1, 2, 3...) or a half-integer ending in .5 (e.g. 0.5, 1.5, 2.5, 3.5, 4.5...).\n"
            "- NEVER award other decimal fractions like .25, .33, .67, or .75.\n"
            f"- The grade MUST NEVER be below 0 and MUST NEVER exceed {max_mark}.\n\n"
            "Return ONLY a valid JSON object matching this schema:\n"
            "{\n"
            '  "test_case_simulations": [\n'
            '    {\n'
            '      "test_case_input": "<input representation>",\n'
            '      "predicted_reference_output": "<expected output>",\n'
            '      "predicted_student_output": "<mentally simulated student output or error>",\n'
            '      "passed": true/false\n'
            '    }\n'
            '  ],\n'
            '  "all_outputs_match": true/false,\n'
            '  "grade": <integer or half-integer ending in .5 between 0 and max_mark>,\n'
            '  "why": "<concise explanation focusing strictly on student code output behavior and logic>"\n'
            "}"
        )

        test_cases_block = ""
        if isinstance(coding_config, dict) and "test_cases" in coding_config:
            tc_list = coding_config.get("test_cases")
            if tc_list:
                formatted_tc = []
                for idx, tc in enumerate(tc_list, 1):
                    formatted_tc.append(
                        f"  Test Case {idx}: Input = {json.dumps(tc.get('input'))}, Expected Output = {json.dumps(tc.get('expected_output'))}"
                    )
                test_cases_block = "Test Cases to Mentally Trace:\n" + "\n".join(formatted_tc) + "\n\n"

        if not test_cases_block:
            test_cases_block = (
                "Test Cases:\n"
                "(No explicit test cases provided; formulate 2-3 representative inputs mentally based on the problem description and constraints.)\n\n"
            )

        coding_str = json.dumps(coding_config, indent=2) if coding_config else "None"
        user_prompt = (
            f"Problem Description:\n{q_text}\n\n"
            f"Target Reference Solution:\n{ref_answer}\n\n"
            f"Coding Configuration & Technical Constraints:\n{coding_str}\n\n"
            f"{test_cases_block}"
            f"Maximum Mark: {max_mark}\n\n"
            f"Student Submitted Code:\n{student_answer}\n\n"
            f"Mentally predict both outputs, compare them across the test cases, and return the JSON evaluation."
        )

    else:
        # Non-coding (Essay / Theory) evaluation
        system_prompt = (
            "You are an expert, impartial academic assessment examiner.\n"
            "Your task is to evaluate a student's answer to an assessment question based strictly on:\n"
            "1. CORRECTNESS: Is the submitted answer factually, conceptually, or logically accurate?\n"
            "2. COMPLETENESS: Did the student address all essential mechanisms, components, or requirements?\n"
            "3. RELEVANCE: Is the answer focused directly on what the question asks without extraneous or contradictory statements?\n\n"
            "CRITICAL INSTRUCTIONS FOR THE 'why' EXPLANATION:\n"
            "- Focus ONLY on what the student did or did not include in their answer.\n"
            "- ABSOLUTELY FORBIDDEN: NEVER mention or refer to 'model answer', 'reference answer', 'rubric', "
            "'grading criteria', 'internal grading process', 'memory', or 'guidelines'.\n"
            "- NEVER say 'Compared to the reference...' or 'The rubric states...'.\n"
            "- Speak directly about the student's submission.\n"
            "- Example acceptable phrasing:\n"
            "  * 'Correct and sufficiently explained.'\n"
            "  * 'Did not explain the part about...'\n"
            "  * 'Correct, but missing...'\n"
            "  * 'The answer is incomplete because...'\n"
            "  * 'Includes information that is out of scope.'\n"
            "- Keep the explanation concise (1-3 sentences).\n\n"
            "CRITICAL SCORING RULES:\n"
            f"- Award a score between 0 and {max_mark}.\n"
            "- The grade MUST be either a whole integer (e.g. 0, 1, 2, 3...) or a half-integer ending in .5 (e.g. 0.5, 1.5, 2.5, 3.5, 4.5...).\n"
            "- NEVER award other decimal fractions like .25, .33, .67, or .75.\n"
            f"- The grade MUST NEVER be below 0 and MUST NEVER exceed {max_mark}.\n"
            "- Full score for comprehensive and fully correct answers.\n"
            "- Proportional partial credit using only integer or .5 increments for partially correct answers.\n"
            "- 0 for incorrect, placeholder, or irrelevant submissions.\n\n"
            "Return ONLY a valid JSON object matching this schema:\n"
            "{\n"
            '  "grade": <integer or half-integer ending in .5 between 0 and max_mark>,\n'
            '  "why": "<brief explanation focusing strictly on what the student included or missed>"\n'
            "}"
        )

        rubric_str = json.dumps(rubric, indent=2) if rubric else "None"
        context_details = (
            f"Question:\n{q_text}\n\n"
            f"Target Reference Solution:\n{ref_answer}\n\n"
            f"Technical Explanation:\n{explanation}\n\n"
            f"Rubric / Assessment Criteria:\n{rubric_str}\n\n"
        )
        user_prompt = (
            f"{context_details}"
            f"Maximum Mark: {max_mark}\n\n"
            f"Student Answer:\n{student_answer}\n\n"
            f"Evaluate the student's answer and return the JSON score and 'why' explanation."
        )

    candidate_models = [settings.GROQ_MODEL, "openai/gpt-oss-120b", "llama-3.3-70b-versatile", "qwen/qwen3.8-27b"]
    candidate_models = list(dict.fromkeys([m for m in candidate_models if m]))

    last_error = None
    for model_name in candidate_models:
        try:
            response = client.chat.completions.create(
                model=model_name,
                messages=[
                    {"role": "system", "content": system_prompt},
                    {"role": "user", "content": user_prompt}
                ],
                temperature=0.1,
                max_tokens=1024,
                response_format={"type": "json_object"}
            )
            raw_content = response.choices[0].message.content or "{}"
            parsed = json.loads(raw_content)

            raw_grade = float(parsed.get("grade", 0.0))
            raw_why = str(parsed.get("why") or "Evaluated based on submitted content.")

            # Strict quantization to integer or .5, clamped between 0 and max_mark
            clamped_grade = quantize_grade(raw_grade, max_mark)
            clean_why = sanitize_why_explanation(raw_why)
            return clamped_grade, clean_why

        except Exception as e:
            last_error = e
            logger.warning(f"Groq evaluation attempt with model {model_name} failed: {e}")

    logger.error(f"All Groq evaluation models failed ({last_error}). Falling back to deterministic evaluation.")
    return _deterministic_evaluation_fallback(
        q_text=q_text,
        ref_answer=ref_answer,
        rubric=rubric,
        coding_config=coding_config,
        is_coding=is_coding,
        student_answer=student_answer,
        max_mark=max_mark
    )


def _deterministic_evaluation_fallback(
    q_text: str,
    ref_answer: str,
    rubric: Any,
    coding_config: Any,
    is_coding: bool,
    student_answer: str,
    max_mark: float
) -> Tuple[Union[int, float], str]:
    """
    Deterministic semantic evaluator for mock testing, unit tests, and offline resilience.
    Guarantees that explanations NEVER mention forbidden meta-words.
    Guarantees that grades are strictly integers or half-integers (.5).
    """
    clean_student = student_answer.strip()

    if not clean_student:
        return 0, "The answer is incomplete because no response was provided."

    # Coding question deterministic evaluation
    if is_coding:
        # Check placeholder / stub code
        lines = [line.strip() for line in clean_student.splitlines() if line.strip() and not line.strip().startswith("#")]
        if clean_student in ["pass", "...", "return"] or len(lines) < 2 or (len(lines) == 2 and lines[-1] in ["pass", "...", "return", "pass;"]):
            return 0, "The answer is incomplete because only placeholder code was provided."

        # Check required keywords or functions from reference answer or coding_config
        reqs = []
        if isinstance(coding_config, dict):
            reqs = coding_config.get("requirements") or []

        # Token overlap check
        ref_tokens = set(re.findall(r"\b[A-Za-z_][A-Za-z0-9_]*\b", ref_answer.lower()))
        student_tokens = set(re.findall(r"\b[A-Za-z_][A-Za-z0-9_]*\b", clean_student.lower()))

        # If student code matches reference code directly or has strong structural match
        if ref_answer and clean_student.lower().replace(" ", "") == ref_answer.lower().replace(" ", ""):
            return quantize_grade(max_mark, max_mark), "Correct and sufficiently explained."

        overlap = len(ref_tokens.intersection(student_tokens))
        total_ref = max(1, len(ref_tokens))
        ratio = overlap / total_ref

        if ratio >= 0.75:
            awarded = quantize_grade(max_mark * 0.9, max_mark)
            return awarded, "Correct, but missing some edge-case handling or parameter validation."
        elif ratio >= 0.4:
            awarded = quantize_grade(max_mark * 0.5, max_mark)
            return awarded, "The answer is incomplete because the core algorithmic logic is only partially implemented."
        else:
            return 0, "Did not implement the required functions or expected behavior."

    # Normal / Theory question deterministic evaluation
    clean_ref = ref_answer.strip().lower()
    clean_stu_lower = clean_student.lower()

    # Exact match (e.g. for MCQ, short answer, or identical phrase)
    if clean_ref and (clean_stu_lower == clean_ref or clean_ref in clean_stu_lower):
        return quantize_grade(max_mark, max_mark), "Correct and sufficiently explained."

    # Word / token overlap
    ref_words = set(re.findall(r"\b[A-Za-z]{3,}\b", clean_ref))
    stu_words = set(re.findall(r"\b[A-Za-z]{3,}\b", clean_stu_lower))

    if not ref_words:
        # Fallback based on student answer substance
        if len(clean_student.split()) >= 8:
            return quantize_grade(max_mark * 0.8, max_mark), "Correct and sufficiently explained."
        return quantize_grade(max_mark * 0.4, max_mark), "The answer is incomplete because it lacks necessary technical detail."

    overlap = len(ref_words.intersection(stu_words))
    ratio = overlap / max(1, len(ref_words))

    if ratio >= 0.55:
        return quantize_grade(max_mark, max_mark), "Correct and sufficiently explained."
    elif ratio >= 0.35:
        awarded = quantize_grade(max_mark * 0.65, max_mark)
        return awarded, "Correct, but missing full conceptual depth on key principles."
    elif ratio >= 0.15:
        awarded = quantize_grade(max_mark * 0.35, max_mark)
        return awarded, "Did not explain the part about the underlying mechanisms."
    else:
        return 0, "Includes information that is out of scope."

