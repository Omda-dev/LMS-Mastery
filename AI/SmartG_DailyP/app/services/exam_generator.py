"""
ExamGenerator — Shared exam/question generator used by both Daily Plan and Smart Group.

Call hierarchy:
  1. QB Service (port 8002) — if USE_QB_EXAM_GENERATOR=true
  2. Groq AI multi-model fallback
  3. Deterministic DB fallback (questions table)

Both plan_service.py and smart_group_service.py call ExamGenerator.generate(ctx).
"""
import uuid
import json
import logging
import urllib.request
import urllib.error
from dataclasses import dataclass, field
from datetime import datetime
from typing import List, Dict, Any, Optional

import time
from app.config import settings
from app.services.groq_client import GroqClient
from app.database.connection import execute_query

logger = logging.getLogger(__name__)

# Lightweight circuit breaker state for QB Service
_QB_CIRCUIT_OPEN_UNTIL: float = 0.0
_QB_FAILURE_COUNT: int = 0
_QB_COOLDOWN_SECONDS: float = 15.0


def is_qb_circuit_open() -> bool:
    global _QB_CIRCUIT_OPEN_UNTIL
    return time.time() < _QB_CIRCUIT_OPEN_UNTIL


def record_qb_failure():
    global _QB_CIRCUIT_OPEN_UNTIL, _QB_FAILURE_COUNT
    _QB_FAILURE_COUNT += 1
    _QB_CIRCUIT_OPEN_UNTIL = time.time() + _QB_COOLDOWN_SECONDS


def record_qb_success():
    global _QB_CIRCUIT_OPEN_UNTIL, _QB_FAILURE_COUNT
    _QB_FAILURE_COUNT = 0
    _QB_CIRCUIT_OPEN_UNTIL = 0.0


@dataclass
class ExamGenerationContext:
    """
    Unified input contract for exam/question generation.
    Produced by both plan_service and smart_group_service.
    """
    source_feature: str                          # "daily_plan" | "smart_group"
    student_id: Optional[str]  = None
    group_id: Optional[str]    = None
    course_ids: List[str]      = field(default_factory=list)   # canonical UUIDs
    session_ids: List[str]     = field(default_factory=list)   # canonical UUIDs
    # Hierarchical targets: [{course_id, session_ids:[...], course_name}]
    targets: List[Dict[str, Any]] = field(default_factory=list)
    source_assessment_id: Optional[str]       = None
    source_assessment_data: Optional[Dict]    = None
    group_aim: Optional[str]                  = None
    learning_priorities: Optional[List]       = None
    rag_context: str                          = ""
    total_questions: int                      = 4
    mcq_count: int                            = 3
    coding_count: int                         = 1
    easy_count: int                           = 0
    medium_count: int                         = 3
    hard_count: int                           = 1
    available_minutes: Optional[int]          = None
    # Names for prompt context
    course_names: List[str]                   = field(default_factory=list)
    session_names: List[str]                  = field(default_factory=list)


def _build_question_prompts(ctx: ExamGenerationContext) -> tuple:
    """Builds structured system and user Groq prompts for question generation."""
    scope_desc = ""
    if ctx.targets:
        parts = []
        for t in ctx.targets:
            cname = t.get("course_name", t.get("course_id", "Unknown Course"))
            snames = t.get("session_names", [])
            parts.append(f"{cname} (sessions: {', '.join(snames) if snames else 'all'})")
        scope_desc = "; ".join(parts)
    elif ctx.course_names:
        scope_desc = ", ".join(ctx.course_names)
    else:
        scope_desc = "the provided curriculum"

    aim_clause = ""
    if ctx.group_aim:
        aim_clause = f"\nGroup learning aim: {ctx.group_aim}"
    if ctx.learning_priorities:
        aim_clause += f"\nPriority focus areas: {ctx.learning_priorities}"

    rag_block = ""
    if ctx.rag_context:
        rag_block = f"\n\n## Curriculum Context\n{ctx.rag_context[:3000]}"

    diff_lines = []
    if ctx.easy_count > 0:
        diff_lines.append(f"- Easy difficulty: {ctx.easy_count}")
    if ctx.medium_count > 0:
        diff_lines.append(f"- Medium difficulty: {ctx.medium_count}")
    if ctx.hard_count > 0:
        diff_lines.append(f"- Hard difficulty: {ctx.hard_count}")
    if not diff_lines:
        diff_lines = [f"- Medium difficulty: {ctx.total_questions}"]
    diff_block = "\n".join(diff_lines)

    system_prompt = (
        "You are an expert AI education assistant and exam author for an LMS mastery system. "
        "Generate questions EXCLUSIVELY from the provided educational curriculum content below. "
        "Do not introduce facts, examples, definitions, terminology, explanations, or knowledge that are not supported by the provided content. "
        "Treat your pretrained general knowledge as strictly forbidden for educational facts. "
        "For coding questions, the tested programming concepts, language syntax, and methods must be grounded strictly in the provided content, "
        "while problem scenarios, function names, and unit test assertions are synthesized to test those exact concepts. "
        "Explore distinct conceptual angles, practical application scenarios, and varying difficulty nuances strictly matching the blueprint breakdown. "
        "CRITICAL REQUIREMENT: Never formulate questions about administrative metadata, platform configuration, session run IDs, sequence numbers, group aims, or assessment types. All questions must exclusively evaluate the technical/academic concepts taught in the course. "
        "You must return ONLY a JSON object with a 'questions' array. Do not output markdown codeblocks outside JSON."
    )

    user_prompt = f"""## Educational Source Content (Strict Grounding)
Course/Module: {scope_desc}{rag_block}

## Blueprint Requirements
Generate exactly {ctx.total_questions} unique, creative questions strictly grounded in the technical educational content above with this breakdown:
- MCQ questions: {ctx.mcq_count}
- Coding questions: {ctx.coding_count}
{diff_block}
Ensure every question tests the student's mastery of the academic curriculum concepts above. Do not ask about session IDs, run IDs, assessment types, or metadata.

## Output Format
Return strictly a JSON object:
{{
  "questions": [
    {{
      "id": "q1",
      "question_text": "...",
      "question_type": "mcq" or "coding",
      "difficulty": "easy" or "medium" or "hard",
      "options": ["A. ...", "B. ...", "C. ...", "D. ..."],
      "correct_answer": "A. ...",
      "starter_code": "...",
      "explanation": "..."
    }}
  ]
}}"""

    return system_prompt, user_prompt


class ExamGenerator:
    """
    Shared question/exam generator.
    Tries 3 strategies in order: QB Service → Groq AI → DB questions fallback.
    """

    # ── Strategy 1: QB Service ────────────────────────────────────────────────

    @classmethod
    def _try_qb_service(cls, ctx: ExamGenerationContext) -> Optional[List[Dict]]:
        if not getattr(settings, "USE_QB_EXAM_GENERATOR", False):
            return None

        if is_qb_circuit_open():
            logger.debug("[ExamGenerator] QB Service circuit breaker active; skipping QB call.")
            return None

        url = f"{settings.QB_SERVICE_URL.rstrip('/')}/question-bank/generate"

        # Build module/session args from canonical IDs
        module_ids  = ctx.course_ids or ["1"]
        session_ids = ctx.session_ids or []
        q_types = []
        if ctx.mcq_count > 0:
            q_types.append("single_choice")
        if ctx.coding_count > 0:
            q_types.append("coding")
        if not q_types:
            q_types = ["single_choice"]

        med_q = ctx.medium_count if ctx.medium_count is not None else round(ctx.total_questions * 0.8)
        hard_q = ctx.hard_count if ctx.hard_count is not None else (ctx.total_questions - med_q)

        # QB requires total_grade <= 100
        safe_grade = min(100, max(ctx.total_questions, ctx.total_questions * 2))

        payload = {
            "module_ids":              module_ids,
            "session_ids":             session_ids,
            "total_questions":         min(100, ctx.total_questions),
            "total_grade":             safe_grade,
            "question_types":          q_types,
            "difficulty_distribution": {
                "normal": med_q,
                "hard": hard_q
            }
        }

        try:
            logger.info("[ExamGenerator] Calling QB Service %s (target: %d q, grade: %d)", url, ctx.total_questions, safe_grade)
            post_data = json.dumps(payload).encode("utf-8")
            request = urllib.request.Request(
                url, data=post_data,
                headers={
                    "Content-Type": "application/json",
                    "User-Agent": "MasteryLMS/ExamGenerator",
                    "X-User-Id": getattr(settings, "QB_SERVICE_USER_ID", "instructor-1"),
                },
                method="POST"
            )
            with urllib.request.urlopen(request, timeout=2.5) as resp:
                data = json.loads(resp.read().decode("utf-8"))
                qb_qs = data.get("questions") or []
                if not qb_qs:
                    return None
                record_qb_success()
                logger.info("[ExamGenerator] QB Service returned %d questions", len(qb_qs))
                return qb_qs
        except urllib.error.HTTPError as e:
            record_qb_failure()
            err_msg = ""
            try:
                err_msg = e.read().decode("utf-8")
            except Exception:
                pass
            logger.warning("[ExamGenerator] QB Service HTTPError %d: %s (%s); falling back to Groq.", e.code, e.reason, err_msg)
            return None
        except Exception as e:
            record_qb_failure()
            logger.warning("[ExamGenerator] QB Service failed (%s); falling back to Groq.", e)
            return None

    # ── Strategy 2: Groq AI ───────────────────────────────────────────────────

    @classmethod
    def _try_groq(cls, ctx: ExamGenerationContext) -> Optional[List[Dict]]:
        system_prompt, user_prompt = _build_question_prompts(ctx)
        try:
            result = GroqClient.generate_json(system_prompt, user_prompt, temperature=0.7)
            if isinstance(result, dict):
                qs = result.get("questions") or result.get("items") or []
            elif isinstance(result, list):
                qs = result
            else:
                qs = []

            # Filter out any hallucinated administrative / metadata questions
            banned_phrases = [
                "assessment type", "session run id", "source assessment id",
                "group aim", "learning session", "sequence #", "which session has sequence",
                "which session id corresponds", "performance on exam"
            ]
            valid_qs = [
                q for q in qs 
                if not any(bp in (q.get("question_text") or q.get("content") or "").lower() for bp in banned_phrases)
            ]
            if valid_qs:
                logger.info("[ExamGenerator] Groq returned %d valid curriculum questions (filtered from %d)", len(valid_qs), len(qs))
                return valid_qs
            logger.warning("[ExamGenerator] Groq returned unexpected or invalid questions: %s", type(result))
            return None
        except Exception as e:
            logger.warning("[ExamGenerator] Groq failed (%s); using DB fallback.", e)
            return None

    # ── Strategy 3: DB Questions fallback ────────────────────────────────────

    @classmethod
    def _from_db_questions(cls, ctx: ExamGenerationContext) -> List[Dict]:
        """
        Pull approved questions from the questions table.
        Filters by topic_id if session→topic mapping exists.
        Falls back to all approved questions if none found.
        """
        try:
            # Try to find topic IDs linked to our sessions
            topic_ids: List[str] = []
            if ctx.session_ids:
                for sess_id in ctx.session_ids:
                    rows = execute_query("""
                        SELECT t.id::text AS id
                        FROM session_topics st
                        JOIN topics t ON t.id = st.topic_id
                        JOIN course_sessions cs ON cs.id = st.course_session_id
                        WHERE cs.id::text = %s OR cs.crm_external_id = %s
                    """, (sess_id, sess_id))
                    for r in (rows or []):
                        if r["id"] not in topic_ids:
                            topic_ids.append(r["id"])

            # Fetch questions
            if topic_ids:
                # Use ANY with uuid array
                uid_str = "{" + ",".join(topic_ids) + "}"
                rows = execute_query("""
                    SELECT
                        q.id::text       AS id,
                        q.content,
                        q.type,
                        q.difficulty,
                        q.options,
                        q.correct_answer,
                        q.explanation,
                        q.topic_id::text AS topic_id,
                        t.name           AS topic_name
                    FROM questions q
                    LEFT JOIN topics t ON t.id = q.topic_id
                    WHERE q.status IN ('approved', 'published')
                      AND q.content IS NOT NULL
                      AND q.topic_id = ANY(%s::uuid[])
                    ORDER BY RANDOM()
                    LIMIT %s;
                """, (uid_str, ctx.total_questions * 3))
            else:
                rows = execute_query("""
                    SELECT
                        q.id::text       AS id,
                        q.content,
                        q.type,
                        q.difficulty,
                        q.options,
                        q.correct_answer,
                        q.explanation,
                        q.topic_id::text AS topic_id,
                        t.name           AS topic_name
                    FROM questions q
                    LEFT JOIN topics t ON t.id = q.topic_id
                    WHERE q.status IN ('approved', 'published')
                      AND q.content IS NOT NULL
                    ORDER BY RANDOM()
                    LIMIT %s;
                """, (ctx.total_questions * 3,))

            return rows or []
        except Exception as e:
            logger.error("[ExamGenerator] DB questions fallback error: %s", e)
            return []

    # ── Format output ─────────────────────────────────────────────────────────

    @classmethod
    def _format_question(cls, raw: Dict, idx: int, ctx: ExamGenerationContext) -> Dict:
        """Normalize any raw question dict (from QB, Groq, or DB) to the exact QB Question shape."""
        raw_type = str(raw.get("type") or raw.get("question_type") or "single_choice").lower()
        if raw_type in ("coding", "code"):
            canon_type = "code"
        elif raw_type in ("multiple_choice", "multiple_response"):
            canon_type = "multiple_response"
        elif raw_type in ("true_false", "boolean"):
            canon_type = "true_false"
        elif raw_type in ("essay", "short_answer", "open_response"):
            canon_type = "essay"
        else:
            canon_type = "single_choice"

        diff = str(raw.get("difficulty") or "medium").lower()
        if diff == "normal":
            diff = "medium"

        # Options
        opts = raw.get("options") or raw.get("option_list") or []
        if isinstance(opts, dict):
            opts = [f"{k}. {v}" for k, v in opts.items()]
        if not opts and canon_type in ("single_choice", "multiple_response"):
            opts = ["A. Option A", "B. Option B", "C. Option C", "D. Option D"]

        # Correct answer
        ans = raw.get("correct_answer") or raw.get("answer") or ""
        if isinstance(ans, list) and canon_type != "multiple_response":
            ans = ", ".join(str(a) for a in ans)

        # Content / question text
        text = str(
            raw.get("content") or
            raw.get("question_text") or
            raw.get("text") or
            f"Practice question {idx + 1}"
        )

        # Course/session context
        cid = str(raw.get("module_id") or "")
        sid = str(raw.get("session_id") or "")
        if not cid:
            if ctx.targets:
                t0 = ctx.targets[0]
                cid = t0.get("course_id", "")
                sids = t0.get("session_ids", [])
                sid = sids[0] if sids else ""
            elif ctx.course_ids:
                cid = ctx.course_ids[0]
        if not sid and ctx.session_ids:
            sid = ctx.session_ids[0]

        # Coding config and starter code
        starter = raw.get("starter_code") or ""
        coding_cfg = raw.get("coding_config")
        if canon_type == "code" and not coding_cfg:
            coding_cfg = {
                "language": "python",
                "starter_code": starter or "def solution(items):\n    # TODO: Implement solution\n    pass",
                "test_cases": [],
                "requirements": "Implement solution function."
            }
            if not starter:
                starter = coding_cfg["starter_code"]

        # Rubric
        rubric = raw.get("rubric")
        if canon_type == "code" and not rubric:
            rubric = {"correctness": 2, "code_quality": 1, "edge_cases": 1}
        elif canon_type == "essay" and not rubric:
            rubric = {"comprehension": 2, "clarity": 1}

        mark = int(raw.get("mark") or (4 if canon_type == "code" else 2))

        raw_id = str(raw.get("id") or "")
        if not raw_id or raw_id.lower().startswith("q") or len(raw_id) <= 4:
            gen_id = f"sg_q_{uuid.uuid4().hex[:8]}"
        else:
            gen_id = f"{raw_id}_{uuid.uuid4().hex[:4]}"

        return {
            "task_index":       int(raw.get("task_index") or (idx + 1)),
            "id":               gen_id,
            "ai_question_id":   gen_id,
            "topic_id":         cid or "1",
            "module_id":        cid or "1",
            "session_id":       sid if sid else None,
            "type":             canon_type,
            "question_type":    canon_type,
            "subtype":          raw.get("subtype"),
            "difficulty":       diff,
            "language":         str(raw.get("language") or "en"),
            "mark":             mark,
            "question_text":    text,
            "answer":           ans,
            "correct_answer":   ans,
            "options":          opts if canon_type in ("single_choice", "multiple_response") else [],
            "explanation":      str(raw.get("explanation") or "See curriculum materials."),
            "rubric":           rubric,
            "coding_config":    coding_cfg,
            "starter_code":     starter if canon_type == "code" else None,
            "source_chunk_ids": raw.get("source_chunk_ids") or [],
            "target_module_id": cid or "1",
            "target_session_id": sid if sid else None,
            "source_reference": raw.get("source_reference") or raw.get("topic_name") or "curriculum",
            "status":           str(raw.get("status") or "approved"),
            "created_at":       raw.get("created_at") or datetime.utcnow().isoformat()
        }

    # ── Main entry point ──────────────────────────────────────────────────────

    @classmethod
    def generate(cls, ctx: ExamGenerationContext) -> List[Dict]:
        """
        Generate exam questions using the 3-tier strategy.
        Returns a list of normalized question dicts.
        """
        raw_questions: Optional[List[Dict]] = None
        engine_used = "none"

        # Strategy 1: QB Service
        qb_raw = cls._try_qb_service(ctx)
        if qb_raw:
            raw_questions = qb_raw
            engine_used = "qb_service"

        # Strategy 2: Groq AI
        if not raw_questions:
            groq_raw = cls._try_groq(ctx)
            if groq_raw:
                raw_questions = groq_raw
                engine_used = "groq_ai"

        # Strategy 3: DB questions
        if not raw_questions:
            db_raw = cls._from_db_questions(ctx)
            if db_raw:
                raw_questions = db_raw
                engine_used = "db_questions"

        # Strategy 4: High-reliability deterministic curriculum fallback
        if not raw_questions:
            raw_questions = cls._fallback_curriculum_questions(ctx)
            engine_used = "deterministic_curriculum"

        # Balance questions between MCQ and Coding to respect requested counts if raw_questions came from DB/QB
        if raw_questions and (ctx.mcq_count is not None or ctx.coding_count is not None):
            req_mcq = ctx.mcq_count if ctx.mcq_count is not None else (ctx.total_questions - (ctx.coding_count or 0))
            req_code = ctx.coding_count if ctx.coding_count is not None else 0

            mcq_pool = [q for q in raw_questions if str(q.get("type") or q.get("question_type") or "").lower() not in ("code", "coding")]
            code_pool = [q for q in raw_questions if str(q.get("type") or q.get("question_type") or "").lower() in ("code", "coding")]

            balanced = []
            balanced.extend(mcq_pool[:req_mcq])
            balanced.extend(code_pool[:req_code])

            # Backfill if either pool had fewer questions than requested
            if len(balanced) < ctx.total_questions:
                for q in raw_questions:
                    if q not in balanced:
                        balanced.append(q)
                    if len(balanced) == ctx.total_questions:
                        break
            raw_questions = balanced

        # Normalize & slice to requested count
        formatted = [
            cls._format_question(q, i, ctx)
            for i, q in enumerate(raw_questions[:ctx.total_questions])
        ]

        logger.info(
            "[ExamGenerator] Generated %d questions via %s (source: %s, target: %d)",
            len(formatted), engine_used, ctx.source_feature, ctx.total_questions
        )
        return formatted

    @classmethod
    def _fallback_curriculum_questions(cls, ctx: ExamGenerationContext) -> List[Dict]:
        """Generates deterministic syllabus-aligned questions when upstream services are unreachable."""
        questions = []
        topic_name = (ctx.course_names[0] if ctx.course_names else None) or "Curriculum Foundations"

        target_total = ctx.total_questions if (ctx.total_questions and ctx.total_questions > 0) else 4
        mcq_target = ctx.mcq_count if ctx.mcq_count is not None else target_total
        coding_target = ctx.coding_count if ctx.coding_count is not None else 0

        # If mcq and coding don't sum to target_total, rebalance with 20%-30% rule
        if (mcq_target + coding_target) != target_total:
            if target_total <= 3:
                coding_target = 0
                mcq_target = target_total
            else:
                coding_target = max(1, round(target_total * 0.22))
                if (coding_target / target_total) > 0.30:
                    coding_target = max(1, int(target_total * 0.25))
                mcq_target = target_total - coding_target

        hard_target = ctx.hard_count if ctx.hard_count is not None else round(target_total * 0.20)

        # Varied curriculum question patterns
        mcq_patterns = [
            {
                "stem": "Which statement best describes the core architectural principle of {topic}?",
                "opts": [
                    "It provides modular state encapsulation and strict component boundaries.",
                    "It requires global state mutation across unlinked components.",
                    "It bypasses all lifecycle validations entirely.",
                    "It can only be executed in synchronous blocking single-thread mode."
                ],
                "ans": "It provides modular state encapsulation and strict component boundaries.",
                "exp": "Modular encapsulation ensures maintainability, isolation, and predictable behavior."
            },
            {
                "stem": "When designing high-performance routines in {topic}, which practice is recommended?",
                "opts": [
                    "Minimize redundant computations and leverage efficient algorithmic complexity.",
                    "Allocate arbitrary memory buffers on every execution loop.",
                    "Disable error handling and exceptions to minimize overhead.",
                    "Hardcode dynamic runtime dependencies directly into global variables."
                ],
                "ans": "Minimize redundant computations and leverage efficient algorithmic complexity.",
                "exp": "Optimizing algorithmic complexity and reducing allocations prevents performance bottlenecks."
            },
            {
                "stem": "How should unexpected edge cases and anomalous data be handled in {topic}?",
                "opts": [
                    "Validate inputs at domain boundaries and handle failures with graceful fallbacks.",
                    "Silently ignore unexpected values without logging or raising errors.",
                    "Immediately terminate the entire system process without state cleanup.",
                    "Permit undefined behavior and proceed with partial execution."
                ],
                "ans": "Validate inputs at domain boundaries and handle failures with graceful fallbacks.",
                "exp": "Defensive input validation prevents cascading failures across dependent subsystems."
            },
            {
                "stem": "What is the primary advantage of decoupling modules in {topic}?",
                "opts": [
                    "Enhances unit testability, component maintainability, and code reusability.",
                    "Couples data models tightly to specific display components.",
                    "Forces all subroutines to share a single shared memory structure.",
                    "Eliminates the need for code reviews and documentation."
                ],
                "ans": "Enhances unit testability, component maintainability, and code reusability.",
                "exp": "Decoupled architectures simplify automated testing and allow independent subsystem evolution."
            },
            {
                "stem": "Which scenario indicates an anti-pattern when implementing {topic}?",
                "opts": [
                    "Deeply nested side-effects modifying out-of-scope variables unpredictably.",
                    "Defining pure helper functions with deterministic outputs.",
                    "Writing descriptive unit test assertions covering edge cases.",
                    "Documenting public interfaces with type hints and contracts."
                ],
                "ans": "Deeply nested side-effects modifying out-of-scope variables unpredictably.",
                "exp": "Uncontrolled side-effects make code execution non-deterministic and prone to regression bugs."
            }
        ]

        # Generate MCQ questions
        for i in range(mcq_target):
            pat = mcq_patterns[i % len(mcq_patterns)]
            is_hard = (i >= (mcq_target - hard_target)) if hard_target > coding_target else False
            diff = "hard" if is_hard else "medium"
            questions.append({
                "id": f"q_det_mcq_{i+1}_{uuid.uuid4().hex[:6]}",
                "question_text": pat["stem"].format(topic=topic_name),
                "question_type": "mcq",
                "type": "mcq",
                "difficulty": diff,
                "options": pat["opts"],
                "correct_answer": pat["ans"],
                "explanation": f"{pat['exp']} (Curriculum focus: {topic_name})",
                "mark": 2
            })

        # Generate Coding questions
        current_hard = sum(1 for q in questions if q.get("difficulty") == "hard")
        needed_hard_in_coding = max(0, hard_target - current_hard)
        for j in range(coding_target):
            diff = "hard" if j >= (coding_target - needed_hard_in_coding) else "medium"
            questions.append({
                "id": f"q_det_code_{j+1}_{uuid.uuid4().hex[:6]}",
                "question_text": f"Implement a core function demonstrating key principles and edge-case handling for {topic_name}.",
                "question_type": "coding",
                "type": "coding",
                "difficulty": diff,
                "starter_code": "def solution(items):\n    # TODO: Implement solution\n    pass",
                "correct_answer": "def solution(items):\n    return [x for x in items if x is not None]",
                "explanation": f"Tests core algorithmic design and edge-case validation for {topic_name}.",
                "mark": 4
            })

        return questions
