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
from typing import List, Dict, Any, Optional

from app.config import settings
from app.services.groq_client import GroqClient
from app.database.connection import execute_query

logger = logging.getLogger(__name__)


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
        "Generate targeted, rigorous practice exam questions strictly aligned with the specified curriculum. "
        "You must return ONLY a JSON object with a 'questions' array. Do not output markdown codeblocks outside JSON."
    )

    user_prompt = f"""## Scope
Course/Module: {scope_desc}{aim_clause}{rag_block}

## Requirements
Generate exactly {ctx.total_questions} questions with this breakdown:
- MCQ questions: {ctx.mcq_count}
- Coding questions: {ctx.coding_count}
{diff_block}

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

        url = f"{settings.QB_SERVICE_URL.rstrip('/')}/question-bank/generate"

        # Build module/session args from canonical IDs
        module_ids  = ctx.course_ids or ["1"]
        session_ids = ctx.session_ids or []
        q_types = []
        if ctx.mcq_count > 0:
            q_types.append("mcq")
        if ctx.coding_count > 0:
            q_types.append("coding")
        if not q_types:
            q_types = ["mcq"]

        payload = {
            "module_ids":      module_ids,
            "session_ids":     session_ids,
            "total_questions": ctx.total_questions,
            "total_grade":     ctx.total_questions * 5,
            "question_types":  q_types,
        }

        try:
            logger.info("[ExamGenerator] Calling QB Service %s (target: %d q)", url, ctx.total_questions)
            post_data = json.dumps(payload).encode("utf-8")
            request = urllib.request.Request(
                url, data=post_data,
                headers={"Content-Type": "application/json", "User-Agent": "MasteryLMS/ExamGenerator"},
                method="POST"
            )
            with urllib.request.urlopen(request, timeout=4) as resp:
                data = json.loads(resp.read().decode("utf-8"))
                qb_qs = data.get("questions") or []
                if not qb_qs:
                    return None
                logger.info("[ExamGenerator] QB Service returned %d questions", len(qb_qs))
                return qb_qs
        except Exception as e:
            logger.warning("[ExamGenerator] QB Service failed (%s); falling back to Groq.", e)
            return None

    # ── Strategy 2: Groq AI ───────────────────────────────────────────────────

    @classmethod
    def _try_groq(cls, ctx: ExamGenerationContext) -> Optional[List[Dict]]:
        system_prompt, user_prompt = _build_question_prompts(ctx)
        try:
            result = GroqClient.generate_json(system_prompt, user_prompt)
            if isinstance(result, dict):
                qs = result.get("questions") or result.get("items") or []
                if qs:
                    logger.info("[ExamGenerator] Groq returned %d questions", len(qs))
                    return qs
            elif isinstance(result, list) and result:
                logger.info("[ExamGenerator] Groq returned %d questions (list)", len(result))
                return result
            logger.warning("[ExamGenerator] Groq returned unexpected format: %s", type(result))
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
                    ORDER BY q.created_at DESC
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
                    ORDER BY q.created_at DESC
                    LIMIT %s;
                """, (ctx.total_questions * 3,))

            return rows or []
        except Exception as e:
            logger.error("[ExamGenerator] DB questions fallback error: %s", e)
            return []

    # ── Format output ─────────────────────────────────────────────────────────

    @classmethod
    def _format_question(cls, raw: Dict, idx: int, ctx: ExamGenerationContext) -> Dict:
        """Normalize any raw question dict (from QB, Groq, or DB) to GeneratedQuestion shape."""
        q_type = str(raw.get("type") or raw.get("question_type") or "mcq").lower()
        # Map DB type names → standard names
        type_map = {
            "single_choice": "mcq",
            "multiple_choice": "mcq",
            "multiple_response": "mcq",
            "true_false": "mcq",
        }
        q_type = type_map.get(q_type, q_type)

        diff = str(raw.get("difficulty") or "medium").lower()

        # Options
        opts = raw.get("options") or raw.get("option_list") or []
        if isinstance(opts, dict):
            opts = [f"{k}. {v}" for k, v in opts.items()]
        if not opts and q_type == "mcq":
            opts = ["A. Option A", "B. Option B", "C. Option C", "D. Option D"]

        # Correct answer
        ans = raw.get("correct_answer") or raw.get("answer") or ""
        if isinstance(ans, list):
            ans = ", ".join(str(a) for a in ans)
        ans = str(ans)

        # Content / question text
        text = str(
            raw.get("content") or
            raw.get("question_text") or
            raw.get("text") or
            f"Practice question {idx + 1}"
        )

        # Course/session context
        cid = ""
        sid = ""
        if ctx.targets:
            t0 = ctx.targets[0]
            cid = t0.get("course_id", "")
            sids = t0.get("session_ids", [])
            sid = sids[0] if sids else ""
        elif ctx.course_ids:
            cid = ctx.course_ids[0]
        if not sid and ctx.session_ids:
            sid = ctx.session_ids[0]

        return {
            "id":               str(raw.get("id") or f"gen_{uuid.uuid4().hex[:8]}"),
            "question_text":    text,
            "question_type":    q_type,
            "difficulty":       diff,
            "options":          opts if q_type in ("mcq",) else None,
            "correct_answer":   ans,
            "starter_code":     raw.get("starter_code") or "",
            "explanation":      str(raw.get("explanation") or "See curriculum materials."),
            "target_module_id": cid,
            "target_session_id": sid,
            "source_reference": raw.get("source_reference") or raw.get("topic_name") or "curriculum",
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

        if not raw_questions:
            logger.warning("[ExamGenerator] All strategies exhausted. Returning empty list.")
            return []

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
