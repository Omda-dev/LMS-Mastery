import datetime
import logging
from typing import List, Dict, Any, Optional

from app.schemas.daily_plan import (
    DailyPlanRequest,
    DailyPlanResponse,
    DailyPlanItem,
    ScheduleItem,
    PriorityItem
)
from app.services.content_fetcher import ContentFetcher
from app.services.rag_context import RAGContextBuilder
from app.services.groq_client import GroqClient
from app.services.curriculum_resolver import CurriculumResolver
from app.services.validator import InputValidator
from app.services.exam_generator import ExamGenerator, ExamGenerationContext

logger = logging.getLogger(__name__)

def get_rule_attr(rule, attr, default=None):
    if isinstance(rule, dict):
        return rule.get(attr, default)
    return getattr(rule, attr, default)

def compute_priority_time_budgets(num_rules: int, total_minutes: int) -> Dict[int, Dict[str, Any]]:
    """
    Allocates study time across priority tiers based on the explicit rules:
    - Max 3 priorities.
    - If 3 priorities:
        * Priority 1 = 50%
        * Priority 2 = 30%
        * Priority 3 = 20%
    - If 2 priorities:
        * Priority 1 = 60%
        * Priority 2 = 40% (Priority 1 takes the higher percentage)
    - If 1 priority:
        * Priority 1 = 100%
    Guarantees sum of allocated minutes matches total_minutes exactly.
    """
    total = max(30, total_minutes)
    if num_rules >= 3:
        p1 = round(total * 0.50)
        p2 = round(total * 0.30)
        p3 = total - p1 - p2
        return {
            1: {"percentage": 50, "minutes": p1},
            2: {"percentage": 30, "minutes": p2},
            3: {"percentage": 20, "minutes": p3},
        }
    elif num_rules == 2:
        p1 = round(total * 0.60)
        p2 = total - p1
        return {
            1: {"percentage": 60, "minutes": p1},
            2: {"percentage": 40, "minutes": p2},
        }
    else:
        return {
            1: {"percentage": 100, "minutes": total},
        }

def compute_priority_question_templates(num_rules: int, total_minutes: int) -> Dict[int, Dict[str, Any]]:
    """
    Computes isolated practice question templates for each priority:
    - Adaptive total question count scaled with available study time:
      * Base rate: ~1 question per 12-14 minutes of study capacity (max 25, min 3).
      * e.g., 60 min -> 5 q; 120 min -> 9 q; 240 min -> 18 q; 300 min -> 23 q.
    - Divided across priorities based on importance:
      * 3 priorities: P1 = 50%, P2 = 30%, P3 = 20%
      * 2 priorities: P1 = 60%, P2 = 40%
      * 1 priority: P1 = 100%
    - Strictly 20% to 30% Coding questions:
      * Tiers with <= 3 questions: 0 coding (100% MCQ) to prevent exceeding 30% ratio.
      * Tiers with >= 4 questions: ~20% to 25% coding (max 30%).
      * Difficulty: strictly 80% Medium, 20% Hard.
    """
    total = max(30, total_minutes)
    total_q_budget = max(3, min(25, round(total / 13.0)))

    # Divide questions across priority tiers based on importance percentages
    if num_rules >= 3:
        p1_q = max(2, round(total_q_budget * 0.50))
        p2_q = max(1, round(total_q_budget * 0.30))
        p3_q = max(1, total_q_budget - p1_q - p2_q)
        tier_counts = {1: p1_q, 2: p2_q, 3: p3_q}
    elif num_rules == 2:
        p1_q = max(2, round(total_q_budget * 0.60))
        p2_q = max(1, total_q_budget - p1_q)
        tier_counts = {1: p1_q, 2: p2_q}
    else:
        tier_counts = {1: total_q_budget}

    templates: Dict[int, Dict[str, Any]] = {}
    for rank in sorted(tier_counts.keys()):
        target_q = tier_counts[rank]

        # Strict 20% to 30% coding distribution
        if target_q <= 3:
            coding_q = 0
            mcq_q = target_q
        else:
            coding_q = max(1, round(target_q * 0.22))
            if (coding_q / target_q) > 0.30:
                coding_q = max(1, int(target_q * 0.25))
            mcq_q = target_q - coding_q

        # Strict difficulty breakdown: 80% Medium, 20% Hard
        med_q = round(target_q * 0.80)
        hard_q = target_q - med_q
        if target_q >= 2 and hard_q == 0 and med_q > 1:
            hard_q = 1
            med_q = target_q - 1

        est_practice_mins = (mcq_q * 2) + (coding_q * 7)

        templates[rank] = {
            "priority": rank,
            "nominal_questions": target_q,
            "target_questions": target_q,
            "medium_count": med_q,
            "hard_count": hard_q,
            "mcq_count": mcq_q,
            "coding_count": coding_q,
            "question_types": ["mcq", "coding"] if coding_q > 0 else ["mcq"],
            "difficulty_distribution": f"{med_q} Medium (80%), {hard_q} Hard (20%)",
            "coding_percentage": f"{(coding_q / target_q * 100):.1f}%",
            "estimated_minutes": est_practice_mins
        }

    return templates

class DailyPlanService:
    """
    Coordinates Data Fetching from Database & Embedding Tables,
    RAG Context Assembly, Percentage Time Budgeting, Question Templates,
    and AI Plan Generation.
    """

    @classmethod
    def generate_plan(cls, req: DailyPlanRequest) -> DailyPlanResponse:
        from app.schemas.daily_plan import PriorityPracticeSet, QuestionItem, PriorityItem

        # 0. Validate Request via InputValidator
        val_result = InputValidator.validate_daily_plan(req)
        if not val_result.is_valid:
            logger.warning(f"[PlanService] Validation errors: {val_result.errors}")

        # 1. Aggregate unique courses (= modules) and sessions
        all_modules = list(req.module_ids) if req.module_ids else []
        if getattr(req, "course_id", None) and req.course_id not in all_modules:
            all_modules.append(req.course_id)
        if getattr(req, "module_id", None) and req.module_id not in all_modules:
            all_modules.append(req.module_id)

        all_sessions = list(req.session_ids) if req.session_ids else []
        if getattr(req, "session_id", None) and req.session_id not in all_sessions:
            all_sessions.append(req.session_id)

        # Strictly enforce maximum 3 priorities
        raw_rules = req.priority or []
        rules = raw_rules[:3]
        if not rules:
            extracted_rules = []
            student_id = getattr(req, "student_id", None)
            if student_id:
                try:
                    mastery_scores = CurriculumResolver.get_student_mastery_scores(student_id)
                    weak_topics = [ms for ms in mastery_scores if float(ms.get("score") or 100) < 70.0]
                    if not weak_topics and mastery_scores:
                        weak_topics = mastery_scores[:3]

                    for idx, wt in enumerate(weak_topics[:3]):
                        t_name = wt.get("topic_name", f"Topic {wt.get('topic_id')}")
                        score_val = wt.get("score", 0)
                        extracted_rules.append(PriorityItem(
                            priority=idx + 1,
                            category=f"Remediation: {t_name}",
                            reason=f"Targeted mastery reinforcement for weak area: {t_name} (Current Score: {score_val}%)",
                            module_ids=all_modules or [str(wt.get("topic_id", "1"))],
                            session_ids=all_sessions or []
                        ))
                    if extracted_rules:
                        logger.info(f"[PlanService] Auto-infused {len(extracted_rules)} priorities from student {student_id} mastery scores")
                except Exception as e:
                    logger.warning(f"[PlanService] Could not auto-infuse mastery scores: {e}")

            rules = extracted_rules if extracted_rules else [
                PriorityItem(
                    priority=1,
                    category="Core Curriculum Mastery",
                    reason="Grounded study from curriculum modules and course sessions",
                    module_ids=all_modules or ["1"],
                    session_ids=all_sessions or []
                )
            ]

        num_rules = max(1, len(rules))

        # Compute exact percentage and minute allocation per priority tier
        budgets = compute_priority_time_budgets(num_rules, req.estimated_minutes)

        # Compute question templates per priority tier
        q_templates = compute_priority_question_templates(num_rules, req.estimated_minutes)

        for rule in rules:
            rule_mod_ids = get_rule_attr(rule, "module_ids") or []
            rule_mod_id = get_rule_attr(rule, "module_id")
            rule_sess_ids = get_rule_attr(rule, "session_ids") or []

            if rule_mod_ids:
                all_modules.extend(rule_mod_ids)
            elif rule_mod_id:
                all_modules.append(rule_mod_id)
            if rule_sess_ids:
                all_sessions.extend(rule_sess_ids)

        all_modules = list(dict.fromkeys([m for m in all_modules if m]))
        all_sessions = list(dict.fromkeys([s for s in all_sessions if s]))

        # 2. Fetch real materials and embeddings from database
        retrieved_data = ContentFetcher.fetch_all_for_daily_plan(
            course_ids=all_modules,
            session_ids=all_sessions,
            source_exam_ids=req.source_exam_ids,
            source_assignment_ids=req.source_assignment_ids
        )

        # 3. Build RAG Context
        rag_context = RAGContextBuilder.build_daily_plan_context(
            priority_rules=rules,
            retrieved_data=retrieved_data
        )

        # Format budget explanation for AI prompt
        budget_desc_lines = [
            f"   - Priority {p}: {b['percentage']}% of time = {b['minutes']} minutes"
            for p, b in sorted(budgets.items())
        ]
        budget_desc = "\n".join(budget_desc_lines)

        # Format question template requirements
        q_template_desc_lines = [
            f"   - Priority {p}: Nominal {t['nominal_questions']} Q -> Target {t['target_questions']} Q ({t['mcq_count']} MCQ, {t['coding_count']} Coding | {t['medium_count']} Medium, {t['hard_count']} Hard)"
            for p, t in sorted(q_templates.items())
        ]
        q_template_desc = "\n".join(q_template_desc_lines)

        free_hours = req.estimated_minutes / 60.0
        target_date_str = req.target_date or req.date or datetime.date.today().isoformat()

        first_session_id = None
        if getattr(req, "sessions", None):
            for s in req.sessions:
                sid = getattr(s, "session_id", None) or (s.get("session_id") if isinstance(s, dict) else None)
                if sid:
                    first_session_id = str(sid)
                    break
        example_session_val = f'"{first_session_id}"' if first_session_id else "null"

        # 4. Prepare Prompts with Dynamic AI Adaptation & Question Template Constraints
        system_prompt = (
            "You are the AI Mastery Learning System Planner and Pedagogical Advisor. "
            "Your role is to produce: "
            f"1. A personalized single-day study schedule strictly for date '{target_date_str}' intelligently fitted "
            f"to the student's actual free time ({req.estimated_minutes} minutes / {free_hours:.1f} hours) and priority tiers. "
            "All activities MUST be scheduled within the SAME DAY.\n"
            "2. An ISOLATED PRACTICE SET for EACH priority rule, with questions grounded in the database topics and materials.\n\n"
            "Key Architectural Constraints:\n"
            f"- Single Day Target: All schedule items belong strictly to '{target_date_str}'. Do NOT create multi-day schedules (never use 'Day 2' or 'Day 3'). Every schedule item's day field must be 'Today ({target_date_str}) - Session 1', 'Today ({target_date_str}) - Session 2', etc.\n"
            f"- Student's Total Free Time: Strictly {req.estimated_minutes} minutes ({free_hours:.1f} hours). The schedule duration across all items must fit this capacity.\n"
            f"- Priority Time Allocation (Max 3 priorities):\n{budget_desc}\n"
            f"- Priority Question Templates:\n{q_template_desc}\n"
            "- Question Types: STRICTLY 'mcq' and 'coding' ONLY. Coding questions must be strictly 20% to 30% of each practice set (0% coding if <= 3 questions).\n"
            "- Question Difficulty: STRICTLY 80% 'medium' and 20% 'hard' (integers only).\n"
            "- Session Grounding: In 'session_id', you MUST only use real session_id values that exist in the provided candidate sessions list. If an item is topic-focused or no candidate session applies, use null. NEVER invent or hallucinate arbitrary session IDs like '1'.\n"
            "- Educational Adaptation: If the student only has 1 hour (60 min) free, prioritize highest-yield concepts and keep question loads achievable within that 1 hour. If 4-5 hours are available, schedule the full curriculum study blocks.\n\n"
            "Output JSON Structure (must be strictly valid JSON):\n"
            "{\n"
            "  \"ai_planning_rationale\": \"Brief explanation of how the plan adapts to the student's free hours on this day\",\n"
            "  \"schedule\": [\n"
            "    {\n"
            f"      \"day\": \"Today ({target_date_str}) - Session 1\",\n"
            "      \"module_id\": \"1\",\n"
            "      \"module_name\": \"...\",\n"
            f"      \"session_id\": {example_session_val},\n"
            "      \"activity_type\": \"material\",\n"
            "      \"duration_minutes\": 45,\n"
            "      \"priority\": 1,\n"
            "      \"reason\": \"...\",\n"
            "      \"material_source\": \"topics table\"\n"
            "    }\n"
            "  ],\n"
            "  \"priority_practice_sets\": [\n"
            "    {\n"
            "      \"priority\": 1,\n"
            "      \"practice_title\": \"Priority 1 Isolated Practice Set\",\n"
            "      \"module_id\": \"1\",\n"
            "      \"module_name\": \"...\",\n"
            f"      \"session_id\": {example_session_val},\n"
            "      \"nominal_questions\": 20,\n"
            "      \"total_questions\": 20,\n"
            "      \"mcq_count\": 16,\n"
            "      \"coding_count\": 4,\n"
            "      \"medium_count\": 16,\n"
            "      \"hard_count\": 4,\n"
            "      \"estimated_minutes\": 60,\n"
            "      \"questions\": [\n"
            "        {\n"
            "          \"id\": \"p1_q1\",\n"
            "          \"question_text\": \"...\",\n"
            "          \"question_type\": \"mcq\",\n"
            "          \"difficulty\": \"medium\",\n"
            "          \"options\": [\"Option A\", \"Option B\", \"Option C\", \"Option D\"],\n"
            "          \"correct_answer\": \"Option A\",\n"
            "          \"starter_code\": null,\n"
            "          \"explanation\": \"...\",\n"
            "          \"module_id\": \"1\",\n"
            f"          \"session_id\": {example_session_val},\n"
            "          \"source_reference\": \"Module 1 Slide 15\"\n"
            "        }\n"
            "      ]\n"
            "    }\n"
            "  ]\n"
            "}"
        )

        user_prompt = (
            f"Target Date: {target_date_str} (Single Day Schedule).\n"
            f"Available capacity: {req.estimated_minutes} minutes ({free_hours:.1f} hours).\n"
            f"Number of Priority Tiers: {num_rules} (strictly capped at 3 max).\n"
            f"Required Time Budgets:\n{budget_desc}\n"
            f"Required Question Templates:\n{q_template_desc}\n\n"
            f"=== RETRIEVED DATABASE & EMBEDDING CONTENT ===\n"
            f"{rag_context}\n\n"
            "Generate the comprehensive study plan and isolated practice sets now as valid JSON."
        )

        # 5. Invoke Groq AI Gateway
        llm_response = GroqClient.generate_json(system_prompt, user_prompt)
        schedule_items: List[ScheduleItem] = []

        if llm_response and "schedule" in llm_response and isinstance(llm_response["schedule"], list):
            try:
                for raw_item in llm_response["schedule"]:
                    p_val = int(raw_item.get("priority", 1))
                    if p_val not in budgets:
                        p_val = min(budgets.keys())
                    session_num = len(schedule_items) + 1
                    schedule_items.append(ScheduleItem(
                        day=f"Today ({target_date_str}) - Session {session_num}",
                        module_id=str(raw_item.get("module_id", all_modules[0] if all_modules else "1")),
                        module_name=raw_item.get("module_name") or retrieved_data["topics"].get(str(raw_item.get("module_id")), {}).get("name"),
                        session_id=str(raw_item.get("session_id")) if raw_item.get("session_id") else (all_sessions[0] if all_sessions else None),
                        activity_type=str(raw_item.get("activity_type", "material")),
                        duration_minutes=max(10, int(raw_item.get("duration_minutes", 45))),
                        priority=p_val,
                        reason=str(raw_item.get("reason", "Targeted study session")),
                        material_source=raw_item.get("material_source") or "Retrieved DB Context"
                    ))
            except Exception as e:
                logger.error(f"[PlanService] Error parsing LLM schedule: {e}")
                schedule_items = []

        # Parse AI Planning Rationale
        ai_rationale = ""
        if llm_response and isinstance(llm_response.get("ai_planning_rationale"), str):
            ai_rationale = llm_response["ai_planning_rationale"]
        else:
            ai_rationale = (
                f"Plan dynamically adapted for {req.estimated_minutes} minutes ({free_hours:.1f} hours). "
                f"Allocated study and practice activities across {num_rules} priority tiers. "
                f"Practice sets are isolated per priority, enforcing MCQ & Coding formats with "
                f"strictly 80% Medium and 20% Hard questions."
            )

        # Parse or construct isolated PriorityPracticeSets
        practice_sets: List[PriorityPracticeSet] = []
        raw_practice_sets = llm_response.get("priority_practice_sets") if llm_response else None

        if raw_practice_sets and isinstance(raw_practice_sets, list):
            try:
                for raw_set in raw_practice_sets:
                    rank = int(raw_set.get("priority", 1))
                    if rank not in q_templates:
                        continue
                    t_spec = q_templates[rank]
                    
                    raw_qs = raw_set.get("questions") or []
                    parsed_qs: List[QuestionItem] = []
                    for q_idx, rq in enumerate(raw_qs):
                        q_type = str(rq.get("question_type", "mcq")).lower()
                        if q_type not in ("mcq", "coding"):
                            q_type = "mcq"
                        q_diff = str(rq.get("difficulty", "medium")).lower()
                        if q_diff not in ("medium", "hard"):
                            q_diff = "medium"
                            
                        parsed_qs.append(QuestionItem(
                            id=str(rq.get("id", f"p{rank}_q{q_idx+1}")),
                            question_text=str(rq.get("question_text", "Practice concept problem")),
                            question_type=q_type,
                            difficulty=q_diff,
                            options=rq.get("options") if q_type == "mcq" else None,
                            correct_answer=str(rq.get("correct_answer", "Option A")),
                            starter_code=rq.get("starter_code") if q_type == "coding" else None,
                            explanation=str(rq.get("explanation", "Grounded in curriculum definitions")),
                            module_id=str(rq.get("module_id", raw_set.get("module_id", all_modules[0] if all_modules else "1"))),
                            session_id=str(rq.get("session_id")) if rq.get("session_id") else None,
                            source_reference=str(rq.get("source_reference", f"Priority {rank} Curriculum Chunk"))
                        ))

                    med_c = sum(1 for q in parsed_qs if getattr(q, "difficulty", "") == "medium")
                    hard_c = sum(1 for q in parsed_qs if getattr(q, "difficulty", "") == "hard")
                    mcq_c = sum(1 for q in parsed_qs if getattr(q, "type", "") in ("single_choice", "mcq", "multiple_choice") or getattr(q, "question_type", "") in ("single_choice", "mcq", "multiple_choice"))
                    cod_c = sum(1 for q in parsed_qs if getattr(q, "type", "") in ("code", "coding") or getattr(q, "question_type", "") in ("code", "coding"))
                    if parsed_qs and mcq_c == 0 and cod_c == 0:
                        mcq_c = t_spec["mcq_count"]
                        cod_c = t_spec["coding_count"]
                    if parsed_qs and med_c == 0 and hard_c == 0:
                        med_c = t_spec["medium_count"]
                        hard_c = t_spec["hard_count"]

                    practice_sets.append(PriorityPracticeSet(
                        priority=rank,
                        practice_title=str(raw_set.get("practice_title", f"Priority {rank} Isolated Practice Set")),
                        module_id=str(raw_set.get("module_id", all_modules[0] if all_modules else "1")),
                        module_name=raw_set.get("module_name") or retrieved_data["topics"].get(str(raw_set.get("module_id")), {}).get("name"),
                        session_id=str(raw_set.get("session_id")) if raw_set.get("session_id") else None,
                        nominal_questions=t_spec["nominal_questions"],
                        total_questions=len(parsed_qs) if parsed_qs else t_spec["target_questions"],
                        mcq_count=mcq_c if parsed_qs else t_spec["mcq_count"],
                        coding_count=cod_c if parsed_qs else t_spec["coding_count"],
                        medium_count=med_c if parsed_qs else t_spec["medium_count"],
                        hard_count=hard_c if parsed_qs else t_spec["hard_count"],
                        estimated_minutes=int(raw_set.get("estimated_minutes", t_spec["estimated_minutes"])),
                        questions=parsed_qs
                    ))
            except Exception as e:
                logger.error(f"[PlanService] Error parsing LLM practice sets: {e}")
                practice_sets = []

        # Ensure all priority tiers from q_templates are present
        existing_ranks = {ps.priority for ps in practice_sets}
        missing_ranks = [r for r in q_templates.keys() if r not in existing_ranks]
        if missing_ranks:
            logger.info(f"[PlanService] Generating practice sets for priorities {missing_ranks}...")
            fallback_sets = cls._build_deterministic_practice_sets(req, retrieved_data, {r: q_templates[r] for r in missing_ranks}, rules)
            practice_sets.extend(fallback_sets)
            practice_sets.sort(key=lambda x: x.priority)

        # 6. Fallback / Deterministic Generator if LLM unavailable
        if not schedule_items:
            logger.info("[PlanService] Generating deterministic plan grounded in database context with exact percentage budgets...")
            schedule_items = cls._build_deterministic_schedule(req, retrieved_data, budgets, rules, target_date_str)
        else:
            # Calibrate LLM schedule durations to match exact percentage budgets
            schedule_items = cls._calibrate_schedule_to_budgets(schedule_items, budgets, rules, retrieved_data, target_date_str)

        total_allocated = sum(item.duration_minutes for item in schedule_items)

        # Format budget breakdown dictionary for client preview
        budget_summary = {
            f"Priority {p}": {
                "percentage": b["percentage"],
                "allocated_minutes": b["minutes"],
                "percentage_label": f"{b['percentage']}%",
                "time_label": f"{b['minutes']} mins"
            }
            for p, b in sorted(budgets.items())
        }

        daily_plan_items: List[DailyPlanItem] = []
        seen_sessions = set()
        unused_sessions = [str(s) for s in all_sessions if s]

        for s_item in schedule_items:
            act_type = (s_item.activity_type or "study_session").lower()
            reason_text = (s_item.reason or "").lower()
            if "exam" in act_type or "exam" in reason_text:
                canonical_act = "exam_prep"
            elif "practice" in act_type or "quiz" in act_type or "exercise" in reason_text or "practice" in reason_text:
                canonical_act = "practice"
            elif "revision" in act_type or "review" in act_type or "review" in reason_text or "recap" in reason_text:
                canonical_act = "revision"
            else:
                canonical_act = "study_session"

            # Check session deduplication: DailyPlanValidator rejects duplicate session_ids
            resolved_session_id = str(s_item.session_id) if s_item.session_id else None
            if resolved_session_id:
                if resolved_session_id in seen_sessions:
                    alternate = next((s for s in unused_sessions if s not in seen_sessions), None)
                    resolved_session_id = alternate
                if resolved_session_id:
                    seen_sessions.add(resolved_session_id)

            # Check module_id: DailyPlanValidator requires null or valid integer > 0
            resolved_module_id = None
            if s_item.module_id is not None:
                m_str = str(s_item.module_id)
                if m_str.isdigit() and int(m_str) > 0:
                    resolved_module_id = int(m_str)

            # Check if this session is pinned in incoming context or schedule item
            is_pinned = False
            if s_item.material_source == "pinned_items":
                is_pinned = True
            elif resolved_session_id and getattr(req, "pinned_items", None):
                is_pinned = any(
                    str(p.get("session_id") or p.get("plan_item_id") or "") == str(resolved_session_id)
                    for p in req.pinned_items if isinstance(p, dict)
                )

            # Map priority: pinned items are strictly 0, others map 1..3 -> 0..2
            if is_pinned:
                clamped_priority = 0
            elif s_item.priority is not None:
                p_int = int(s_item.priority)
                clamped_priority = min(2, max(0, p_int - 1 if p_int > 0 else 0))
            else:
                clamped_priority = 1

            # Derive a distinct, descriptive title for each activity
            item_title = getattr(s_item, "title", None) or getattr(s_item, "activity_title", None)
            if not item_title or item_title.lower() == str(s_item.module_name or "").lower():
                if s_item.reason and len(s_item.reason) > 5 and not s_item.reason.startswith("[Priority"):
                    cleaned = s_item.reason.strip().rstrip('.')
                    for prefix in [
                        "Deep dive into ", "Review of ", "Practice exercises on ",
                        "Hands-on practice on ", "Study of ", "Targeted study on ",
                        "Comprehensive review of "
                    ]:
                        if cleaned.lower().startswith(prefix.lower()):
                            cleaned = cleaned[len(prefix):]
                            break
                    cleaned = cleaned[:1].upper() + cleaned[1:]
                    if len(cleaned) <= 60:
                        item_title = cleaned
                    else:
                        item_title = cleaned[:57] + "..."
                elif s_item.module_name:
                    item_title = f"{s_item.module_name} · {canonical_act.replace('_', ' ').title()}"
                else:
                    item_title = f"Study Activity: {canonical_act.replace('_', ' ').title()}"

            daily_plan_items.append(DailyPlanItem(
                session_id=resolved_session_id,
                module_id=resolved_module_id,
                title=item_title,
                activity_type=canonical_act,
                estimated_minutes=s_item.duration_minutes,
                duration_minutes=s_item.duration_minutes,
                priority=clamped_priority,
                is_pinned=is_pinned,
                status="pending",
                notes=s_item.reason or s_item.material_source or "Daily learning activity",
                reason=s_item.reason
            ))

        # Ensure all pinned items from request are present in daily_plan_items
        if getattr(req, "pinned_items", None) and isinstance(req.pinned_items, list):
            for pinned in reversed(req.pinned_items):
                if not isinstance(pinned, dict):
                    continue
                p_sid = str(pinned.get("session_id") or pinned.get("plan_item_id") or "")
                if p_sid and p_sid not in seen_sessions:
                    p_mid = None
                    if pinned.get("module_id") is not None:
                        try:
                            val = int(pinned["module_id"])
                            if val > 0:
                                p_mid = val
                        except (ValueError, TypeError):
                            p_mid = None
                    p_dur = int(pinned.get("estimated_minutes") or pinned.get("duration_minutes") or 30)
                    p_act = str(pinned.get("activity_type") or "practice")
                    daily_plan_items.insert(0, DailyPlanItem(
                        session_id=p_sid,
                        module_id=p_mid,
                        title=f"Pinned Task: {p_act.replace('_', ' ').title()}",
                        activity_type=p_act,
                        estimated_minutes=p_dur,
                        duration_minutes=p_dur,
                        priority=0,
                        is_pinned=True,
                        status="pending",
                        notes=pinned.get("notes") or pinned.get("reason") or "Pinned learning activity",
                        reason=pinned.get("reason") or "Mandatory pinned task"
                    ))
                    seen_sessions.add(p_sid)

        # Guarantee total duration does not exceed student capacity
        cap_mins = max(10, req.estimated_minutes)
        total_item_mins = sum(it.estimated_minutes for it in daily_plan_items)
        if total_item_mins > cap_mins:
            overflow = total_item_mins - cap_mins
            for it in reversed(daily_plan_items):
                if overflow <= 0:
                    break
                if it.is_pinned:
                    continue  # Pinned tasks are mandatory and should not be trimmed
                deduct = min(max(0, it.estimated_minutes - 10), overflow)
                if deduct > 0:
                    it.estimated_minutes -= deduct
                    it.duration_minutes -= deduct
                    overflow -= deduct
            total_allocated = sum(it.estimated_minutes for it in daily_plan_items)

        target_date_str = req.target_date or req.date or datetime.date.today().isoformat()

        return DailyPlanResponse(
            status="success",
            date=target_date_str,
            target_date=target_date_str,
            capacity_minutes=req.estimated_minutes,
            planned_minutes=total_allocated,
            total_allocated_minutes=total_allocated,
            student_id=getattr(req, "student_id", None),
            items=daily_plan_items,
            modules_prioritized=all_modules,
            sessions_targeted=all_sessions,
            priority_rules_applied=len(rules),
            priority_time_budgets=budget_summary,
            ai_planning_rationale=ai_rationale,
            reasoning_summary=ai_rationale,
            validation_warnings=val_result.warnings + val_result.errors,
            priority_practice_sets=practice_sets,
            retrieved_content_summary={
                "topics_loaded": len(retrieved_data.get("topics", {})),
                "sessions_loaded": len(retrieved_data.get("sessions", {})),
                "document_chunks_loaded": len(retrieved_data.get("documents", [])),
                "material_chunks_loaded": len(retrieved_data.get("materials", [])),
                "assessment_embeddings_loaded": len(retrieved_data.get("assessment_embeddings", [])),
                "counts": retrieved_data.get("counts", {})
            },
            schedule=schedule_items
        )

    @classmethod
    def _calibrate_schedule_to_budgets(
        cls,
        items: List[ScheduleItem],
        budgets: Dict[int, Dict[str, Any]],
        rules: List[Any],
        retrieved_data: Dict[str, Any],
        target_date_str: str = ""
    ) -> List[ScheduleItem]:
        """
        Calibrates schedule items so each priority tier strictly sums to its assigned budget,
        and all items are scheduled on the single target day.
        """
        calibrated_items: List[ScheduleItem] = []

        rule_by_rank = {}
        for idx, r in enumerate(rules):
            rank = get_rule_attr(r, "priority", idx + 1)
            if 1 <= rank <= 3:
                rule_by_rank[rank] = r

        for rank, budget_info in sorted(budgets.items()):
            target_mins = budget_info["minutes"]
            rank_items = [it for it in items if it.priority == rank]

            if not rank_items:
                rule = rule_by_rank.get(rank)
                r_mod_ids = get_rule_attr(rule, "module_ids") if rule else []
                r_sess_ids = get_rule_attr(rule, "session_ids") if rule else []
                r_reason = get_rule_attr(rule, "reason") if rule else f"Priority {rank} mastery focus"

                mod_id = r_mod_ids[0] if r_mod_ids else "1"
                sess_id = r_sess_ids[0] if r_sess_ids else None
                mod_name = retrieved_data.get("topics", {}).get(str(mod_id), {}).get("name") or f"Module {mod_id}"

                sess_idx = len(calibrated_items) + 1
                calibrated_items.append(ScheduleItem(
                    day=f"Today ({target_date_str}) - Session {sess_idx}" if target_date_str else f"Today - Session {sess_idx}",
                    module_id=str(mod_id),
                    module_name=mod_name,
                    session_id=str(sess_id) if sess_id else None,
                    activity_type="material" if rank == 1 else ("practice" if rank == 2 else "remediation"),
                    duration_minutes=target_mins,
                    priority=rank,
                    reason=r_reason,
                    material_source="topics & materials table"
                ))
                continue

            curr_sum = sum(it.duration_minutes for it in rank_items)
            if curr_sum == target_mins:
                for item in rank_items:
                    sess_idx = len(calibrated_items) + 1
                    item.day = f"Today ({target_date_str}) - Session {sess_idx}" if target_date_str else f"Today - Session {sess_idx}"
                    calibrated_items.append(item)
                continue

            running_sum = 0
            for i, item in enumerate(rank_items):
                if i == len(rank_items) - 1:
                    item.duration_minutes = max(10, target_mins - running_sum)
                else:
                    scaled = max(10, round(item.duration_minutes * (target_mins / curr_sum)))
                    item.duration_minutes = scaled
                    running_sum += scaled
                sess_idx = len(calibrated_items) + 1
                item.day = f"Today ({target_date_str}) - Session {sess_idx}" if target_date_str else f"Today - Session {sess_idx}"
                calibrated_items.append(item)

        return calibrated_items

    @classmethod
    def _build_deterministic_schedule(
        cls,
        req: DailyPlanRequest,
        retrieved_data: Dict[str, Any],
        budgets: Dict[int, Dict[str, Any]],
        rules: List[Any],
        target_date_str: str = ""
    ) -> List[ScheduleItem]:
        """
        Builds a grounded schedule strictly allocating minutes per priority tier:
        - 3 priorities: 50% (P1), 30% (P2), 20% (P3)
        - 2 priorities: 60% (P1), 40% (P2)
        - 1 priority: 100% (P1)
        All activities are on the same single target day.
        """
        if not target_date_str:
            target_date_str = req.target_date or req.date or datetime.date.today().isoformat()

        items: List[ScheduleItem] = []
        if not rules:
            rules = [
                PriorityItem(
                    priority=1,
                    reason="Core concepts and foundational mastery",
                    module_ids=req.module_ids[:1] if req.module_ids else ["1"],
                    session_ids=req.session_ids[:1] if req.session_ids else []
                )
            ]

        session_counter = 1
        pinned_allocated = 0

        # Prepend pinned items first as P0 / P1
        if getattr(req, "pinned_items", None) and isinstance(req.pinned_items, list):
            for pinned in req.pinned_items:
                if not isinstance(pinned, dict):
                    continue
                p_sid = str(pinned.get("session_id") or pinned.get("plan_item_id") or "")
                p_mid = str(pinned.get("module_id") or (req.module_ids[0] if req.module_ids else "1"))
                p_dur = int(pinned.get("estimated_minutes") or pinned.get("duration_minutes") or 30)
                p_act = str(pinned.get("activity_type") or "practice")
                p_reason = str(pinned.get("reason") or "Pinned mandatory learning task")
                p_mod_name = retrieved_data.get("topics", {}).get(p_mid, {}).get("name") or f"Module {p_mid}"

                items.append(ScheduleItem(
                    day=f"Today ({target_date_str}) - Session {session_counter}",
                    module_id=p_mid,
                    module_name=p_mod_name,
                    session_id=p_sid if p_sid else None,
                    activity_type=p_act,
                    duration_minutes=p_dur,
                    priority=1,
                    reason=f"[Pinned] {p_reason}",
                    material_source="pinned_items"
                ))
                session_counter += 1
                pinned_allocated += p_dur

        # Adjust budgets with remaining capacity
        effective_budgets = budgets
        if pinned_allocated > 0 and len(budgets) > 0:
            remaining_cap = max(20, req.estimated_minutes - pinned_allocated)
            effective_budgets = compute_priority_time_budgets(len(budgets), remaining_cap)

        # Template plans per priority rank based on its percentage budget
        for rank, budget_info in sorted(effective_budgets.items()):
            target_mins = budget_info["minutes"]
            pct = budget_info["percentage"]

            # Match rule for this priority rank
            rule = None
            for idx, r in enumerate(rules):
                r_rank = get_rule_attr(r, "priority", idx + 1)
                if r_rank == rank:
                    rule = r
                    break
            if not rule:
                rule = rules[min(rank - 1, len(rules) - 1)]

            r_mod_ids = get_rule_attr(rule, "module_ids") or []
            r_mod_id = get_rule_attr(rule, "module_id")
            r_sess_ids = get_rule_attr(rule, "session_ids") or []
            r_reason = get_rule_attr(rule, "reason")

            mod_id = (r_mod_ids[0] if r_mod_ids else r_mod_id) or (req.module_ids[0] if req.module_ids else (getattr(req, "module_id", None) or "1"))
            sess_id = r_sess_ids[0] if r_sess_ids else (req.session_ids[0] if req.session_ids else (getattr(req, "session_id", None) or None))

            topic_record = retrieved_data.get("topics", {}).get(str(mod_id), {})
            mod_name = topic_record.get("name") or f"Module {mod_id}"

            # If budget >= 80 mins, split into two focused activities (e.g. Study + Practice)
            if target_mins >= 80:
                part1_dur = round(target_mins * 0.60)
                part2_dur = target_mins - part1_dur

                # Part 1: Deep study / lecture material
                items.append(ScheduleItem(
                    day=f"Today ({target_date_str}) - Session {session_counter}",
                    module_id=str(mod_id),
                    module_name=mod_name,
                    session_id=str(sess_id) if sess_id else None,
                    activity_type="material" if rank == 1 else "video",
                    duration_minutes=part1_dur,
                    priority=rank,
                    reason=f"[Priority {rank} - {pct}%] {r_reason or 'Core theory and lecture notes review'}",
                    material_source="topics & materials table"
                ))
                session_counter += 1

                # Part 2: Applied practice / quiz
                items.append(ScheduleItem(
                    day=f"Today ({target_date_str}) - Session {session_counter}",
                    module_id=str(mod_id),
                    module_name=mod_name,
                    session_id=str(sess_id) if sess_id else None,
                    activity_type="practice" if rank != 3 else "remediation",
                    duration_minutes=part2_dur,
                    priority=rank,
                    reason=f"[Priority {rank} - {pct}%] Problem set drill & knowledge check on {mod_name}",
                    material_source="assessment_embeddings & question bank"
                ))
                session_counter += 1
            else:
                # Single focused block for smaller budgets
                items.append(ScheduleItem(
                    day=f"Today ({target_date_str}) - Session {session_counter}",
                    module_id=str(mod_id),
                    module_name=mod_name,
                    session_id=str(sess_id) if sess_id else None,
                    activity_type="remediation" if rank == 3 else ("practice" if rank == 2 else "material"),
                    duration_minutes=target_mins,
                    priority=rank,
                    reason=f"[Priority {rank} - {pct}%] {r_reason or 'Targeted reinforcement'}",
                    material_source="topics & documents table"
                ))
                session_counter += 1

        return items

    @classmethod
    def _build_deterministic_practice_sets(
        cls,
        req: DailyPlanRequest,
        retrieved_data: Dict[str, Any],
        q_templates: Dict[int, Dict[str, Any]],
        rules: List[Any]
    ) -> List[Any]:
        from app.schemas.daily_plan import PriorityPracticeSet, QuestionItem

        practice_sets = []
        for rank, t_spec in sorted(q_templates.items()):
            rule = None
            for idx, r in enumerate(rules):
                r_rank = get_rule_attr(r, "priority", idx + 1)
                if r_rank == rank:
                    rule = r
                    break
            if not rule:
                rule = rules[min(max(0, rank - 1), max(0, len(rules) - 1))] if rules else None

            r_mod_ids = (get_rule_attr(rule, "module_ids") or []) if rule else []
            r_mod_id = get_rule_attr(rule, "module_id") if rule else None
            r_sess_ids = (get_rule_attr(rule, "session_ids") or []) if rule else []
            r_reason = get_rule_attr(rule, "reason") if rule else f"Priority {rank} reinforcement"

            mod_id = (r_mod_ids[0] if r_mod_ids else r_mod_id) or (req.module_ids[0] if req.module_ids else "1")
            sess_id = r_sess_ids[0] if r_sess_ids else (req.session_ids[0] if req.session_ids else None)

            topic_record = retrieved_data.get("topics", {}).get(str(mod_id), {})
            mod_name = topic_record.get("name") or f"Module {mod_id}"

            total_q = t_spec["target_questions"]
            med_target = t_spec["medium_count"]
            hard_target = t_spec["hard_count"]
            mcq_target = t_spec["mcq_count"]
            coding_target = t_spec["coding_count"]

            questions: List[QuestionItem] = []
            ctx = ExamGenerationContext(
                source_feature="daily_plan",
                student_id=getattr(req, "student_id", None),
                course_ids=[str(mod_id)],
                session_ids=[str(sess_id)] if sess_id else [],
                total_questions=total_q,
                mcq_count=mcq_target,
                coding_count=coding_target,
                medium_count=med_target,
                hard_count=hard_target,
                course_names=[mod_name],
                learning_priorities=[r_reason or f"Priority {rank}"]
            )
            raw_qs = ExamGenerator.generate(ctx)
            for q_idx, r in enumerate(raw_qs):
                q_type_val = r.get("question_type", "mcq")
                questions.append(QuestionItem(
                    task_index=int(r.get("task_index") or (q_idx + 1)),
                    id=f"p{rank}_{r.get('id', q_idx + 1)}",
                    module_id=str(mod_id),
                    session_id=str(sess_id) if sess_id else None,
                    type=q_type_val,
                    question_type=q_type_val,
                    subtype=r.get("subtype"),
                    difficulty=r.get("difficulty", "medium"),
                    language=str(r.get("language") or "en"),
                    mark=int(r.get("mark") or (4 if q_type_val == "code" else 2)),
                    question_text=r.get("question_text", f"Practice Question on {mod_name}"),
                    answer=r.get("answer") or r.get("correct_answer", ""),
                    correct_answer=r.get("correct_answer") or r.get("answer", ""),
                    options=r.get("options") or [],
                    explanation=r.get("explanation", "Grounded in curriculum"),
                    rubric=r.get("rubric"),
                    coding_config=r.get("coding_config"),
                    starter_code=r.get("starter_code"),
                    source_chunk_ids=r.get("source_chunk_ids") or [],
                    source_reference=r.get("source_reference", f"Curriculum ({mod_name})"),
                    status=str(r.get("status") or "approved"),
                    created_at=r.get("created_at")
                ))

            # Ensure exactly total_q questions are provided
            while len(questions) < total_q:
                q_idx = len(questions) + 1
                questions.append(QuestionItem(
                    task_index=q_idx,
                    id=f"p{rank}_q{q_idx}",
                    module_id=str(mod_id),
                    session_id=str(sess_id) if sess_id else None,
                    type="single_choice",
                    question_type="single_choice",
                    difficulty="medium",
                    language="en",
                    mark=2,
                    question_text=f"Explain and implement core concept #{q_idx} for {mod_name}",
                    answer="Correct Implementation",
                    correct_answer="Correct Implementation",
                    options=["A. Optimal Approach", "B. Suboptimal Approach", "C. Syntax Error", "D. Runtime Error"],
                    explanation=f"Core learning objective for {mod_name}.",
                    source_reference=f"Curriculum ({mod_name})",
                    status="approved"
                ))

            # Trim if more than total_q
            questions = questions[:total_q]

            # Enforce exact coding and difficulty distribution
            for idx in range(len(questions)):
                if idx < coding_target:
                    questions[idx].type = "code"
                    questions[idx].question_type = "code"
                    questions[idx].mark = 4
                    if not questions[idx].starter_code:
                        questions[idx].starter_code = f"# Write solution for {mod_name}\ndef solve():\n    pass\n"
                    questions[idx].options = None
                else:
                    questions[idx].type = "single_choice"
                    questions[idx].question_type = "single_choice"
                    questions[idx].mark = 2
                    if not questions[idx].options:
                        questions[idx].options = ["A. Optimal Approach", "B. Suboptimal Approach", "C. Syntax Error", "D. Runtime Error"]

                if idx < hard_target:
                    questions[idx].difficulty = "hard"
                else:
                    questions[idx].difficulty = "medium"

            mcq_c = sum(1 for q in questions if getattr(q, "type", "") in ("single_choice", "mcq", "multiple_choice") or getattr(q, "question_type", "") in ("single_choice", "mcq", "multiple_choice"))
            cod_c = sum(1 for q in questions if getattr(q, "type", "") in ("code", "coding") or getattr(q, "question_type", "") in ("code", "coding"))
            med_c = sum(1 for q in questions if getattr(q, "difficulty", "") == "medium")
            hard_c = sum(1 for q in questions if getattr(q, "difficulty", "") == "hard")

            practice_sets.append(PriorityPracticeSet(
                priority=rank,
                practice_title=f"Priority {rank}: {mod_name} Isolated Practice",
                module_id=str(mod_id),
                module_name=mod_name,
                session_id=str(sess_id) if sess_id else None,
                nominal_questions=t_spec["nominal_questions"],
                total_questions=len(questions),
                mcq_count=cod_c if mcq_c == 0 and cod_c > 0 else (len(questions) - cod_c),
                coding_count=cod_c,
                medium_count=med_c,
                hard_count=hard_c,
                estimated_minutes=t_spec["estimated_minutes"],
                questions=questions
            ))

        return practice_sets

