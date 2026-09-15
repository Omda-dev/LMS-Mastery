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


def evaluate_student_answer(
    question_data: Dict[str, Any],
    student_answer: str,
    max_mark: Union[int, float]
) -> Tuple[float, str]:
    """
    Evaluates a student's answer against a Question Bank question's full metadata.
    
    Args:
        question_data: Dictionary containing question_text, answer, explanation, rubric,
                       type, subtype, coding_config, options.
        student_answer: The student's submitted response.
        max_mark: The maximum mark available for this question (> 0).
        
    Returns:
        Tuple[float, str]: (grade between 0.0 and max_mark, why explanation).
    """
    max_mark_flt = float(max_mark)
    clean_student_ans = str(student_answer or "").strip()

    # Immediate check for empty submissions
    if not clean_student_ans:
        return 0.0, "The answer is incomplete because no response was provided."

    q_text = str(question_data.get("question_text") or "").strip()
    ref_answer = str(question_data.get("answer") or "").strip()
    explanation = str(question_data.get("explanation") or "").strip()
    rubric = question_data.get("rubric")
    q_type = str(question_data.get("type") or "").strip().lower()
    q_subtype = str(question_data.get("subtype") or "").strip().lower()
    coding_config = question_data.get("coding_config")

    is_coding = q_type in ["coding", "code"] or q_subtype in ["coding", "code"]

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
    """
    from groq import Groq

    client = Groq(api_key=settings.GROQ_API_KEY)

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
        f"- Award a score between 0.0 and {max_mark}.\n"
        f"- The grade MUST NEVER be below 0.0 and MUST NEVER exceed {max_mark}.\n"
        "- Full score for comprehensive and fully correct answers.\n"
        "- Proportional partial credit for partially correct answers.\n"
        "- 0 for incorrect, placeholder, or irrelevant submissions.\n\n"
        "Return ONLY a valid JSON object matching this schema:\n"
        "{\n"
        '  "grade": <number between 0.0 and max_mark>,\n'
        '  "why": "<brief explanation focusing strictly on what the student included or missed>"\n'
        "}"
    )

    rubric_str = json.dumps(rubric, indent=2) if rubric else "None"
    coding_str = json.dumps(coding_config, indent=2) if coding_config else "None"

    context_details = (
        f"Question:\n{q_text}\n\n"
        f"Target Reference Solution:\n{ref_answer}\n\n"
        f"Technical Explanation:\n{explanation}\n\n"
        f"Rubric / Assessment Criteria:\n{rubric_str}\n\n"
    )

    if is_coding:
        context_details += f"Coding Configuration & Technical Constraints:\n{coding_str}\n\n"

    user_prompt = (
        f"{context_details}"
        f"Maximum Mark: {max_mark}\n\n"
        f"Student Answer:\n{student_answer}\n\n"
        f"Evaluate the student's answer and return the JSON score and 'why' explanation."
    )

    candidate_models = [settings.GROQ_MODEL, "openai/gpt-oss-120b", "qwen/qwen3.8-27b", "llama-3.3-70b-versatile"]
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
                max_tokens=512,
                response_format={"type": "json_object"}
            )
            raw_content = response.choices[0].message.content or "{}"
            parsed = json.loads(raw_content)

            raw_grade = float(parsed.get("grade", 0.0))
            raw_why = str(parsed.get("why") or "Evaluated based on submitted content.")

            # Strict clamping between 0.0 and max_mark
            clamped_grade = max(0.0, min(raw_grade, max_mark))
            clamped_grade = round(clamped_grade, 2)
            if clamped_grade.is_integer():
                clamped_grade = float(int(clamped_grade))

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
) -> Tuple[float, str]:
    """
    Deterministic semantic evaluator for mock testing, unit tests, and offline resilience.
    Guarantees that explanations NEVER mention forbidden meta-words.
    """
    clean_student = student_answer.strip()

    if not clean_student:
        return 0.0, "The answer is incomplete because no response was provided."

    # Coding question deterministic evaluation
    if is_coding:
        # Check placeholder / stub code
        lines = [line.strip() for line in clean_student.splitlines() if line.strip() and not line.strip().startswith("#")]
        if clean_student in ["pass", "...", "return"] or len(lines) < 2 or (len(lines) == 2 and lines[-1] in ["pass", "...", "return", "pass;"]):
            return 0.0, "The answer is incomplete because only placeholder code was provided."


        # Check required keywords or functions from reference answer or coding_config
        reqs = []
        if isinstance(coding_config, dict):
            reqs = coding_config.get("requirements") or []

        # Token overlap check
        ref_tokens = set(re.findall(r"\b[A-Za-z_][A-Za-z0-9_]*\b", ref_answer.lower()))
        student_tokens = set(re.findall(r"\b[A-Za-z_][A-Za-z0-9_]*\b", clean_student.lower()))

        # If student code matches reference code directly or has strong structural match
        if ref_answer and clean_student.lower().replace(" ", "") == ref_answer.lower().replace(" ", ""):
            return max_mark, "Correct and sufficiently explained."

        overlap = len(ref_tokens.intersection(student_tokens))
        total_ref = max(1, len(ref_tokens))
        ratio = overlap / total_ref

        if ratio >= 0.75:
            awarded = round(max_mark * 0.9, 2)
            awarded = max(0.0, min(awarded, max_mark))
            return awarded, "Correct, but missing some edge-case handling or parameter validation."
        elif ratio >= 0.4:
            awarded = round(max_mark * 0.5, 2)
            awarded = max(0.0, min(awarded, max_mark))
            return awarded, "The answer is incomplete because the core algorithmic logic is only partially implemented."
        else:
            return 0.0, "Did not implement the required functions or expected behavior."

    # Normal / Theory question deterministic evaluation
    clean_ref = ref_answer.strip().lower()
    clean_stu_lower = clean_student.lower()

    # Exact match (e.g. for MCQ, short answer, or identical phrase)
    if clean_ref and (clean_stu_lower == clean_ref or clean_ref in clean_stu_lower):
        return max_mark, "Correct and sufficiently explained."

    # Word / token overlap
    ref_words = set(re.findall(r"\b[A-Za-z]{3,}\b", clean_ref))
    stu_words = set(re.findall(r"\b[A-Za-z]{3,}\b", clean_stu_lower))

    if not ref_words:
        # Fallback based on student answer substance
        if len(clean_student.split()) >= 8:
            return round(max_mark * 0.8, 2), "Correct and sufficiently explained."
        return round(max_mark * 0.4, 2), "The answer is incomplete because it lacks necessary technical detail."

    overlap = len(ref_words.intersection(stu_words))
    ratio = overlap / max(1, len(ref_words))

    if ratio >= 0.55:
        return max_mark, "Correct and sufficiently explained."
    elif ratio >= 0.35:
        awarded = round(max_mark * 0.65, 2)
        awarded = max(0.0, min(awarded, max_mark))
        return awarded, "Correct, but missing full conceptual depth on key principles."
    elif ratio >= 0.15:
        awarded = round(max_mark * 0.35, 2)
        awarded = max(0.0, min(awarded, max_mark))
        return awarded, "Did not explain the part about the underlying mechanisms."
    else:
        return 0.0, "Includes information that is out of scope."

