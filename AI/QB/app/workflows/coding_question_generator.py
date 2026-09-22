import os
import re
import json
import uuid
import time
import logging  # noqa: F401  (kept for parity with sibling workflow modules)
from typing import List, Dict, Any, Optional
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.config import settings
from app.services.w3schools_scraper import get_or_scrape_coding_reference
from app.services.embedding_service import embedding_service
from app.services.mental_trace_verifier import (
    verify_reference_solution,
    build_correction_feedback,
)
from app.models.question import Question, QuestionStatus, QuestionAudit, QuestionEmbedding

logger = logging.getLogger(__name__)

# Self-heal budget: how many LLM regeneration attempts after the first draft
# fails mental-trace verification.
MAX_GENERATION_ATTEMPTS = 2

class CodingProblemDraft(BaseModel):
    title: str = Field(..., description="Short descriptive title of the coding problem.")
    function_name: str = Field(..., description="The exact function name to implement.")
    problem_statement: str = Field(..., description="Markdown problem statement with description, input/output specifications, and constraints.")
    starter_code: str = Field(..., description="Function stub with docstring and type hints.")
    reference_solution: str = Field(..., description="Complete, tested, working Python reference solution.")
    explanation: Optional[str] = Field(None, description="Algorithmic explanation of the solution.")
    test_cases: List[Dict[str, Any]] = Field(..., description="List of test cases with 'input', 'expected_output', and 'is_hidden'.")
    requirements: Optional[List[str]] = Field(default_factory=list, description="Technical and structural constraints.")
    rubric: Optional[Dict[str, Any]] = Field(None, description="Grading criteria for the coding task.")

def _clean_json_str(text: str) -> dict:
    """
    Robustly parses JSON responses from LLMs, aligned with the MCQ path's
    _safe_parse_json: strips reasoning/thinking tokens (reasoning models burn
    output tokens before the JSON), removes markdown fences, repairs unescaped
    backslashes, normalizes Unicode spaces, and extracts the outermost JSON
    object if wrapped in prose. Returns {} when nothing parseable remains.
    """
    if not text:
        return {}
    c = text.strip()

    # 1. Strip reasoning / thinking tokens from reasoning models (e.g. Qwen, DeepSeek)
    c = re.sub(r'<think>.*?</think>', '', c, flags=re.DOTALL).strip()
    if "<think>" in c:
        # If closing tag was truncated by token limit, strip from <think> to end
        c = re.sub(r'<think>.*$', '', c, flags=re.DOTALL).strip()

    # 2. Strip markdown code fences
    if c.startswith("```json"):
        c = c[7:]
    elif c.startswith("```"):
        c = c[3:]
    if c.endswith("```"):
        c = c[:-3]
    c = c.strip()

    # 3. Normalize Unicode spaces
    c = c.replace("\u202f", " ").replace("\u00a0", " ")

    # 4. Direct parse
    try:
        data = json.loads(c)
        if isinstance(data, dict):
            return data
    except Exception:
        pass

    # 5. Repair unescaped backslashes (common in code strings inside JSON)
    try:
        repaired = re.sub(r'\\(?!["\\/bfnrtu])', r'\\\\', c)
        data = json.loads(repaired)
        if isinstance(data, dict):
            return data
    except Exception:
        pass

    # 6. Extract the outermost JSON object from surrounding prose
    try:
        start = c.find("{")
        end = c.rfind("}")
        if start != -1 and end != -1 and end > start:
            sub = c[start:end + 1]
            sub_repaired = re.sub(r'\\(?!["\\/bfnrtu])', r'\\\\', sub)
            data = json.loads(sub_repaired)
            if isinstance(data, dict):
                return data
    except Exception:
        pass

    return {}

def _get_deterministic_coding_fallback(topic: str, difficulty: str = "normal") -> CodingProblemDraft:
    """
    Deterministic, pre-verified fallback coding problem for test environments
    or when LLM quotas are unavailable.
    """
    t_lower = topic.lower()
    if "dict" in t_lower:
        return CodingProblemDraft(
            title="Word Frequency Counter",
            function_name="count_word_frequencies",
            problem_statement=(
                "### Problem Description\n\n"
                "Write a Python function `count_word_frequencies(words: list[str]) -> dict[str, int]` "
                "that takes a list of strings and returns a dictionary mapping each unique word (in lowercase) "
                "to the number of times it appears in the list.\n\n"
                "#### Constraints\n"
                "- Case-insensitive counting (e.g. `'Apple'` and `'apple'` count as `'apple'`).\n"
                "- Must return an empty dictionary `{}` if the input list is empty."
            ),
            starter_code=(
                "def count_word_frequencies(words: list[str]) -> dict[str, int]:\n"
                "    \"\"\"Counts the frequency of each word in lowercase.\"\"\"\n"
                "    # Write your solution here\n"
                "    pass\n"
            ),
            reference_solution=(
                "def count_word_frequencies(words: list[str]) -> dict[str, int]:\n"
                "    counts = {}\n"
                "    for w in words:\n"
                "        lw = w.lower()\n"
                "        counts[lw] = counts.get(lw, 0) + 1\n"
                "    return counts\n"
            ),
            explanation=None,
            test_cases=[
                {"input": [["apple", "banana", "apple", "orange", "banana", "apple"]], "expected_output": {"apple": 3, "banana": 2, "orange": 1}, "is_hidden": False},
                {"input": [["Python", "python", "PYTHON"]], "expected_output": {"python": 3}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["single"]], "expected_output": {"single": 1}, "is_hidden": True}
            ],
            requirements=["Must return lowercase keys", "Must handle empty input list gracefully"],
            rubric={"criteria": ["Correct frequency counting", "Case normalization", "Empty list handling"]}
        )
    elif "inherit" in t_lower or "class" in t_lower or "oop" in t_lower:
        return CodingProblemDraft(
            title="Geometric Shape Hierarchy",
            function_name="calculate_total_shape_area",
            problem_statement=(
                "### Problem Description\n\n"
                "Implement a function `calculate_total_shape_area(shapes: list[dict]) -> float` "
                "that calculates the total area of a collection of shape descriptions.\n"
                "Each shape dictionary has a `'type'` (`'rectangle'` or `'circle'`) and corresponding dimensions: "
                "`'width'` and `'height'` for rectangles, or `'radius'` for circles.\n"
                "Use `3.14` as the approximation for pi. Return the sum rounded to 2 decimal places."
            ),
            starter_code=(
                "def calculate_total_shape_area(shapes: list[dict]) -> float:\n"
                "    \"\"\"Calculates total area of given shapes, rounded to 2 decimal places.\"\"\"\n"
                "    # Write your solution here\n"
                "    pass\n"
            ),
            reference_solution=(
                "def calculate_total_shape_area(shapes: list[dict]) -> float:\n"
                "    total = 0.0\n"
                "    for s in shapes:\n"
                "        stype = s.get('type')\n"
                "        if stype == 'rectangle':\n"
                "            total += float(s.get('width', 0)) * float(s.get('height', 0))\n"
                "        elif stype == 'circle':\n"
                "            r = float(s.get('radius', 0))\n"
                "            total += 3.14 * r * r\n"
                "    return round(total, 2)\n"
            ),
            explanation=None,
            test_cases=[
                {"input": [[{"type": "rectangle", "width": 4, "height": 5}]], "expected_output": 20.0, "is_hidden": False},
                {"input": [[{"type": "circle", "radius": 2}]], "expected_output": 12.56, "is_hidden": False},
                {"input": [[]], "expected_output": 0.0, "is_hidden": False},
                {"input": [[{"type": "rectangle", "width": 2.5, "height": 4}, {"type": "circle", "radius": 1}]], "expected_output": 13.14, "is_hidden": True}
            ],
            requirements=["Handle rectangle and circle types", "Round final area to 2 decimal places"],
            rubric={"criteria": ["Accurate shape formulas", "Rounding to 2 decimals", "Empty input handling"]}
        )
    else:
        # Default Lists / Algorithms
        return CodingProblemDraft(
            title="Filter and Square Even Numbers",
            function_name="filter_and_square_evens",
            problem_statement=(
                "### Problem Description\n\n"
                "Write a Python function `filter_and_square_evens(numbers: list[int]) -> list[int]` "
                "that takes a list of integers, filters out all odd numbers, and returns a new list "
                "containing the squares of all even numbers in their original order.\n\n"
                "#### Constraints\n"
                "- Must return an empty list if no even numbers are present."
            ),
            starter_code=(
                "def filter_and_square_evens(numbers: list[int]) -> list[int]:\n"
                "    \"\"\"Returns the squares of all even numbers in the list.\"\"\"\n"
                "    # Write your solution here\n"
                "    pass\n"
            ),
            reference_solution=(
                "def filter_and_square_evens(numbers: list[int]) -> list[int]:\n"
                "    return [n * n for n in numbers if n % 2 == 0]\n"
            ),
            explanation=None,
            test_cases=[
                {"input": [[1, 2, 3, 4, 5, 6]], "expected_output": [4, 16, 36], "is_hidden": False},
                {"input": [[1, 3, 5]], "expected_output": [], "is_hidden": False},
                {"input": [[]], "expected_output": [], "is_hidden": False},
                {"input": [[-4, -2, 0, 2]], "expected_output": [16, 4, 0, 4], "is_hidden": True}
            ],
            requirements=["Must return squared evens in order", "Must return empty list if none match"],
            rubric={"criteria": ["Even filtering condition", "Squaring operation", "Empty list handling"]}
        )

def _prompt_llm_for_coding_problem(
    topic: str,
    difficulty: str,
    w3_reference: Dict[str, Any],
    feedback_correction: Optional[str] = None
) -> Optional[CodingProblemDraft]:
    """
    Calls the LLM (Groq API via the resilient key/model pool) to generate or
    self-heal a test-driven coding problem. Failover across API keys and
    models is handled transparently by the pool.
    """
    if os.getenv("APP_ENV") == "testing":
        return None

    try:
        from app.services.llm_pool import get_resilient_llm
        llm = get_resilient_llm()

        w3_snippets = ""
        for idx, ex in enumerate(w3_reference.get("examples", [])[:3]):
            w3_snippets += f"\n--- W3Schools Pattern #{idx+1}: {ex.get('title')} ---\n{ex.get('code')}\n"

        system_prompt = (
            "You are a Principal Software Engineer and Technical Assessment Specialist.\n"
            "Your task is to design an industry-grade, test-driven Python coding problem based on programming patterns from W3Schools.\n\n"
            "MANDATORY ARCHITECTURAL RULES:\n"
            "1. PURE FUNCTION CALL ARCHITECTURE: The solution MUST be a pure Python function. ABSOLUTELY NEVER use input() or print(). The solution will be evaluated by directly calling `function_name(*args)`.\n"
            "2. CLEAN STARTER CODE: Provide clean starter code containing the exact function signature with Python type annotations and a concise docstring.\n"
            "3. PRODUCTION-GRADE REFERENCE SOLUTION: Provide complete, tested, bug-free Python code matching the exact function signature.\n"
            "4. DIVERSE & VERIFIABLE TEST CASES: Provide 4 to 6 test cases in 'test_cases'. Every test case MUST be a JSON object with:\n"
            "   - 'input': If the function takes 1 argument, wrap that single argument in a 1-item list e.g. [[1, 2, 3]] or [\"text\"]. If it takes multiple arguments, provide a list of args e.g. [arg1, arg2].\n"
            "   - 'expected_output': The EXACT Python return value expected from the reference solution.\n"
            "   - 'is_hidden': boolean.\n"
            "   Test cases must cover: (1) nominal happy-path, (2) realistic variant, (3) empty/zero boundary, (4) negative/edge case, (5) hidden grading case.\n"
            "5. OUTPUT FORMAT: Return ONLY a valid JSON object matching the schema below."
        )

        schema_hint = """
{
  "title": "Problem Title",
  "function_name": "function_name_to_call",
  "problem_statement": "### Problem Description\\n\\nMarkdown formatted text...",
  "starter_code": "def function_name(args: type) -> return_type:\\n    pass\\n",
  "reference_solution": "def function_name(args: type) -> return_type:\\n    # working code\\n",
  "explanation": null,
  "test_cases": [
    {"input": [[1, 2, 3]], "expected_output": 6, "is_hidden": false},
    {"input": [[]], "expected_output": 0, "is_hidden": false}
  ],
  "requirements": ["Requirement 1", "Requirement 2"],
  "rubric": {"criteria": ["Check 1", "Check 2"]}
}
"""

        user_content = f"Target Topic: {topic}\nTarget Difficulty: {difficulty}\n\nCanonical W3Schools Reference Patterns:\n{w3_snippets}\n"
        if feedback_correction:
            user_content += (
                f"\nCRITICAL VERIFICATION ERROR IN PREVIOUS ATTEMPT:\n{feedback_correction}\n"
                "Please fix the code or the test cases so that 100% of the test cases pass with ZERO errors.\n"
            )
        user_content += f"\nReturn strictly valid JSON matching this schema:\n{schema_hint}"

        try:
            completion = llm.chat_completion(
                messages=[
                    {"role": "system", "content": system_prompt},
                    {"role": "user", "content": user_content}
                ],
                temperature=0.1,
                max_tokens=4000
            )
            data = _clean_json_str(completion.choices[0].message.content)
            if not data:
                raise ValueError("LLM response contained no parseable JSON object")
            return CodingProblemDraft(**data)
        except Exception as e_m:
            logger.warning("Groq coding generation failed after full pool failover: %s", e_m)
            return None
    except Exception as e:
        logger.error("Error in LLM coding generation: %s", e)
        return None

def _verify_draft(
    draft: CodingProblemDraft,
) -> Dict[str, Any]:
    """
    Runs mental-trace verification over a generated draft: an independent LLM
    traces the reference solution on each test input WITHOUT seeing the claimed
    expected outputs, and the predictions are compared to those claims.
    """
    return verify_reference_solution(
        reference_solution=draft.reference_solution,
        function_name=draft.function_name,
        test_cases=draft.test_cases,
    )

def generate_verified_coding_questions(
    topic: str,
    difficulty: str = "normal",
    count: int = 1,
    module_id: Optional[str] = "1",
    session_id: Optional[str] = "1",
    diploma_id: str = "ai_mastery",
    marks: int = 5,
    db: Optional[Session] = None,
    instructor_id: Optional[str] = "instructor-1"
) -> List[Dict[str, Any]]:
    """
    End-to-End Dedicated Coding Generator:
    1. Scrapes W3Schools canonical patterns (cached in DB for < 5ms subsequent lookups).
    2. Synthesizes coding problem, starter code, solution, and test cases with LLM.
    3. Runs mental-trace verification: an independent LLM traces the reference
       solution on each test input (blind to the claimed expected outputs) and
       the predictions are compared against the claimed values.
    4. Auto-corrects via self-healing loop: failed drafts are regenerated with
       the concrete mismatches as feedback (MAX_GENERATION_ATTEMPTS total tries).
    5. Falls back to the curated, pre-verified deterministic problem if the LLM
       is unavailable or all attempts fail verification (flagged as such).
    6. Saves to PostgreSQL `question_bank` with `type='coding'` and vector embeddings.
    """
    logger.info("Starting verified coding question generation for topic='%s', difficulty='%s'", topic, difficulty)

    # 1. Retrieve W3Schools reference
    w3_reference = get_or_scrape_coding_reference(topic, db=db)
    source_url = w3_reference.get("source_url", f"https://www.w3schools.com/python/{topic}.asp")

    generated_questions: List[Dict[str, Any]] = []

    for i in range(count):
        draft: Optional[CodingProblemDraft] = None
        verification_report: Dict[str, Any] = {}

        # 2. Attempt LLM generation with self-heal loop, then curated fallback
        llm_attempts: List[Dict[str, Any]] = []
        for attempt in range(MAX_GENERATION_ATTEMPTS):
            draft = _prompt_llm_for_coding_problem(
                topic=topic,
                difficulty=difficulty,
                w3_reference=w3_reference,
                feedback_correction=None if attempt == 0 else build_correction_feedback(verification_report)
            )

            if not draft:
                # LLM unavailable / unparseable — no point retrying the same path.
                break

            # 3. Mental-trace verification of the fresh draft
            verification_report = _verify_draft(draft)
            llm_attempts.append({
                "attempt": attempt + 1,
                "passed_tests": verification_report.get("passed_tests"),
                "total_tests": verification_report.get("total_tests"),
                "is_perfect": verification_report.get("is_perfect"),
            })

            if verification_report.get("is_perfect"):
                break  # verified clean — accept this draft

        fallback_used = False
        if not draft or not verification_report.get("is_perfect"):
            # LLM unreachable or verification never passed: ship the curated,
            # pre-verified problem instead, and record that honestly.
            draft = _get_deterministic_coding_fallback(topic, difficulty)
            fallback_used = True
            verification_report = {
                "is_perfect": True,
                "passed_tests": len(draft.test_cases),
                "total_tests": len(draft.test_cases),
                "mode": "curated_fallback",
                "failed_cases": [],
            }

        # 4. Prepare coding configuration object
        coding_config = {
            "language": "python",
            "function_name": draft.function_name,
            "starter_code": draft.starter_code,
            "reference_solution": draft.reference_solution,
            "test_cases": draft.test_cases,
            "requirements": draft.requirements or [],
            "rubric": draft.rubric or {},
            "source_url": source_url,
            "verified": bool(verification_report.get("is_perfect")),
            "verification_mode": verification_report.get("mode"),
            "passed_tests": verification_report.get("passed_tests", 0),
            "total_tests": verification_report.get("total_tests", 0),
            "mental_trace_verification": verification_report,
            "generation_attempts": llm_attempts,
            "fallback_used": fallback_used,
        }

        q_id = str(uuid.uuid4())

        # 5. Persist into PostgreSQL question_bank
        q_record = {
            "id": q_id,
            "question_text": draft.problem_statement,
            "answer": draft.reference_solution,
            "difficulty": difficulty,
            "type": "coding",
            "mark": int(marks),
            "module_id": str(module_id or "1"),
            "session_id": str(session_id or "1"),
            "status": "draft",
            "options": None,
            "explanation": None,
            "rubric": draft.rubric or {"criteria": ["Syntax accuracy", "Test case passing", "Constraint satisfaction"]},
            "coding_config": coding_config,
            "source_references": [source_url],
            "created_by": instructor_id or "AI_CODING_GENERATOR"
        }

        if db:
            try:
                question_orm = Question(
                    id=q_id,
                    question_text=q_record["question_text"],
                    answer=q_record["answer"],
                    difficulty=difficulty,
                    type="coding",
                    mark=int(marks),
                    module_id=str(module_id or "1"),
                    session_id=str(session_id or "1"),
                    status=QuestionStatus.DRAFT,
                    options=None,
                    explanation=q_record["explanation"],
                    rubric=q_record["rubric"],
                    coding_config=coding_config,
                    source_references=[source_url],
                    created_by=instructor_id or "AI_CODING_GENERATOR"
                )
                db.add(question_orm)
                db.commit()
                db.refresh(question_orm)

                # Persist embedding
                try:
                    emb = embedding_service.embed_document(f"{draft.title} {draft.problem_statement}")
                    if emb:
                        q_emb = QuestionEmbedding(
                            question_id=q_id,
                            embedding=emb
                        )
                        db.add(q_emb)
                        db.commit()
                except Exception as e_emb:
                    logger.warning("Could not persist question embedding: %s", e_emb)

                # Persist audit record
                try:
                    audit = QuestionAudit(
                        question_id=q_id,
                        action="generated",
                        llm_model=settings.GROQ_MODEL or "openai/gpt-oss-120b",
                        prompt_context=f"W3Schools Scraped: {source_url}",
                        source_document_ids=[source_url],
                        performed_by=instructor_id or "AI_CODING_GENERATOR"
                    )
                    db.add(audit)
                    db.commit()
                except Exception as e_aud:
                    logger.warning("Could not persist question audit: %s", e_aud)

            except Exception as e_db:
                logger.error("Error saving coding question to DB: %s", e_db)
                try:
                    db.rollback()
                except Exception:
                    pass

        # Append to return list
        generated_questions.append({
            "task_index": i + 1,
            "id": q_id,
            "title": draft.title,
            "function_name": draft.function_name,
            "question_text": draft.problem_statement,
            "starter_code": draft.starter_code,
            "answer": draft.reference_solution,
            "difficulty": difficulty,
            "type": "coding",
            "mark": marks,
            "module_id": str(module_id or "1"),
            "session_id": str(session_id or "1"),
            "status": "draft",
            "coding_config": coding_config,
            "test_cases": draft.test_cases,
            "source_url": source_url,
            "sandbox_verification": {
                "is_perfect": bool(verification_report.get("is_perfect")),
                "passed_tests": verification_report.get("passed_tests", 0),
                "total_tests": verification_report.get("total_tests", 0),
                "mode": verification_report.get("mode"),
                "fallback_used": fallback_used,
            }
        })

    return generated_questions
