from typing import List, Dict, Any, Optional, Tuple
import math
from pydantic import BaseModel, Field

from app.services.difficulty_resolver import resolve_difficulty_distribution
from app.services.mark_allocator import allocate_integer_marks
from app.models.question import QuestionType, DifficultyLevel

class QuestionTask(BaseModel):
    task_index: int
    module_id: str
    session_id: str
    difficulty: str # easy, normal, hard
    type: str       # strictly 'mcq', 'true_false', 'essay', 'coding'
    subtype: Optional[str] = None # 'single_choice', 'multiple_response', 'short_answer', 'open_response', 'numeric', 'code'
    mark: int       # integer >= 1

CORE_TYPE_MAP: Dict[str, Tuple[str, str]] = {
    "single_choice": ("mcq", "single_choice"),
    "multiple_response": ("mcq", "multiple_response"),
    "mcq": ("mcq", "single_choice"),
    "true_false": ("true_false", "true_false"),
    "short_answer": ("essay", "short_answer"),
    "open_response": ("essay", "open_response"),
    "essay": ("essay", "open_response"),
    "numeric": ("essay", "numeric"),
    "code": ("coding", "code"),
    "coding": ("coding", "code"),
}

DEFAULT_ALL_TYPES: List[str] = [
    QuestionType.MCQ,
    QuestionType.TRUE_FALSE,
    QuestionType.ESSAY,
    QuestionType.CODING
]

class ModuleDistributionPlan(BaseModel):
    module_id: str
    session_ids: List[str]
    target_question_count: int
    tasks: List[QuestionTask]

def partition_integer_by_weights(total: int, weights: List[float]) -> List[int]:
    """
    Deterministically partitions an integer `total` into integer parts proportional to `weights`
    using the Largest Remainder Method (Hare-Niemeyer Algorithm).
    Guarantees that sum(result) == total exactly.
    """
    if not weights or total <= 0:
        return [0] * len(weights)
    
    total_weight = sum(weights)
    if total_weight <= 0:
        # Equal fallback
        weights = [1.0] * len(weights)
        total_weight = sum(weights)

    normalized = [w / total_weight for w in weights]
    raw_counts = [total * p for p in normalized]
    floored = [int(math.floor(rc)) for rc in raw_counts]
    remainder = total - sum(floored)

    # Calculate fractional remainders with original index for stable sorting
    fractional_remainders = [(raw_counts[i] - floored[i], i) for i in range(len(weights))]
    # Sort descending by fractional remainder; break ties by index for determinism
    fractional_remainders.sort(key=lambda x: (x[0], -x[1]), reverse=True)

    result = list(floored)
    for i in range(remainder):
        idx = fractional_remainders[i][1]
        result[idx] += 1

    return result

def build_distribution_plan(
    total_questions: int,
    total_grade: int,
    selected_module_ids: List[str],
    selected_session_ids: List[str],
    question_types: Optional[List[str]] = None,
    difficulty_distribution: Optional[Dict[str, Any]] = None,
    difficulty_breakdown: Optional[Dict[str, Dict[str, int]]] = None,
    module_weights: Optional[Dict[str, float]] = None,
    session_breakdown: Optional[Dict[str, Dict[str, Any]]] = None,
    module_breakdown: Optional[Dict[str, Dict[str, Any]]] = None,
    question_type_counts: Optional[Dict[str, int]] = None
) -> List[ModuleDistributionPlan]:
    """
    Builds a deterministic, balanced question distribution plan across selected modules and sessions.
    Supports:
    - Module Breakdown Mode (exact Easy, Normal, Hard counts per module, with module mark weight %)
    - Session Breakdown Mode (exact Easy, Normal, Hard counts per session with session weights)
    - Question-type counts (Single Choice, Multiple Response, True/False, Short Answer, Numeric, Code).
    Guarantees every question mark is strictly an integer >= 1 (never float).
    """
    if not selected_module_ids:
        raise ValueError("At least one module must be selected.")

    # ------------------------------------------------------------------------
    # MODULE BREAKDOWN MODE (Direct Per-Module Weight % & Integer Marks Allocation)
    # ------------------------------------------------------------------------
    if module_breakdown and any((int(m.get("easy", 0) or 0) + int(m.get("normal", 0) or 0) + int(m.get("hard", 0) or 0)) > 0 for m in module_breakdown.values()):
        mod_keys = [str(k) for k in module_breakdown.keys()]
        mod_q_counts = [
            int(module_breakdown[k].get("easy", 0) or 0) +
            int(module_breakdown[k].get("normal", 0) or 0) +
            int(module_breakdown[k].get("hard", 0) or 0)
            for k in mod_keys
        ]
        total_mod_q = sum(mod_q_counts)
        if total_mod_q <= 0:
            raise ValueError("No questions configured across modules.")
        if total_grade < total_mod_q:
            raise ValueError(f"Total grade ({total_grade}) cannot be less than configured questions ({total_mod_q}). Minimum mark per question is 1.")

        # 1. Partition total_grade across modules based on module weights (%) using Hare-Niemeyer Largest Remainder
        raw_mod_weights = [float(module_breakdown[k].get("weight", 50.0) or 50.0) for k in mod_keys]
        mod_marks_list = partition_integer_by_weights(total_grade, raw_mod_weights)

        # 2. Ensure each module gets at least as many marks as its question count (min 1 mark per question)
        deficit = 0
        for i in range(len(mod_marks_list)):
            if mod_marks_list[i] < mod_q_counts[i]:
                deficit += (mod_q_counts[i] - mod_marks_list[i])
                mod_marks_list[i] = mod_q_counts[i]
        
        if deficit > 0:
            surplus_indices = [i for i in range(len(mod_marks_list)) if mod_marks_list[i] > mod_q_counts[i]]
            while deficit > 0 and surplus_indices:
                surplus_indices.sort(key=lambda idx: mod_marks_list[idx] - mod_q_counts[idx], reverse=True)
                target_idx = surplus_indices[0]
                mod_marks_list[target_idx] -= 1
                deficit -= 1
                if mod_marks_list[target_idx] == mod_q_counts[target_idx]:
                    surplus_indices.remove(target_idx)

        # 3. Build type pool from question_type_counts
        type_pool: List[str] = []
        if question_type_counts:
            for qt_name in ["single_choice", "multiple_response", "true_false", "short_answer", "open_response", "numeric", "code", "mcq", "essay", "coding"]:
                cnt = int(question_type_counts.get(qt_name, 0) or 0)
                if cnt > 0:
                    type_pool.extend([qt_name] * cnt)
            for qt_name, cnt_val in question_type_counts.items():
                if qt_name not in ["single_choice", "multiple_response", "true_false", "short_answer", "open_response", "numeric", "code", "mcq", "essay", "coding"]:
                    cnt = int(cnt_val or 0)
                    if cnt > 0:
                        type_pool.extend([qt_name] * cnt)
        if len(type_pool) < total_mod_q:
            fallback_pool = question_types if question_types else [QuestionType.MCQ]
            pad_needed = total_mod_q - len(type_pool)
            for i in range(pad_needed):
                type_pool.append(fallback_pool[i % len(fallback_pool)])

        type_idx = 0
        global_task_counter = 1
        mod_plans: List[ModuleDistributionPlan] = []

        for i, m_id in enumerate(mod_keys):
            m_cfg = module_breakdown[m_id]
            easy_cnt = int(m_cfg.get("easy", 0) or 0)
            norm_cnt = int(m_cfg.get("normal", 0) or 0)
            hard_cnt = int(m_cfg.get("hard", 0) or 0)
            mod_total = easy_cnt + norm_cnt + hard_cnt
            if mod_total == 0:
                continue

            mod_grade = mod_marks_list[i]
            # Allocate strictly integer marks to questions in this module
            allocated_marks = allocate_integer_marks(
                mod_total,
                {"easy": easy_cnt, "normal": norm_cnt, "hard": hard_cnt},
                mod_grade
            )

            # Available sessions for this module
            mod_sessions = [str(s) for s in (m_cfg.get("session_ids") or []) if s]
            if not mod_sessions:
                mod_sessions = [s for s in (selected_session_ids or []) if s.startswith(f"{m_id}_") or s.startswith(f"{m_id}-")]
            if not mod_sessions:
                mod_sessions = [f"{m_id}_0"]

            tasks: List[QuestionTask] = []
            for d, m in allocated_marks:
                raw_t = type_pool[type_idx] if type_idx < len(type_pool) else QuestionType.MCQ
                core_t, sub_t = CORE_TYPE_MAP.get(str(raw_t).lower(), ("mcq", str(raw_t)))
                sess_id = mod_sessions[len(tasks) % len(mod_sessions)]

                tasks.append(QuestionTask(
                    task_index=global_task_counter,
                    module_id=m_id,
                    session_id=sess_id,
                    difficulty=d,
                    type=core_t,
                    subtype=sub_t,
                    mark=int(m)  # Strictly int (2, 3, 4, etc.)
                ))
                global_task_counter += 1
                type_idx += 1

            mod_plans.append(ModuleDistributionPlan(
                module_id=m_id,
                session_ids=mod_sessions,
                target_question_count=len(tasks),
                tasks=tasks
            ))

        return mod_plans

    # ------------------------------------------------------------------------
    # OPTION A: Session Breakdown Mode (Direct Per-Session Weights & Counts)
    # ------------------------------------------------------------------------
    if session_breakdown:
        session_tasks_raw = []

        def _find_mod_for_sess(s_id: str, cfg: Dict[str, Any]) -> str:
            if "module_id" in cfg and cfg["module_id"]:
                return str(cfg["module_id"])
            s_str = str(s_id)
            for m in selected_module_ids:
                clean_m = m.replace("module-", "").replace("mod-", "").replace("module_", "")
                if (
                    s_str == m or s_str == clean_m or
                    s_str.startswith(f"{m}_") or s_str.startswith(f"{clean_m}_") or
                    s_str.startswith(f"{m}-") or s_str.startswith(f"{clean_m}-")
                ):
                    return m
            return selected_module_ids[0]

        total_session_items = sum(
            int(s_cfg.get("easy", 0) or 0) + int(s_cfg.get("normal", 0) or 0) + int(s_cfg.get("hard", 0) or 0)
            for s_cfg in session_breakdown.values()
        )

        type_pool: List[str] = []
        if question_type_counts:
            # Wireframe order or key order for consistent task distribution
            for qt_name in ["single_choice", "multiple_response", "true_false", "short_answer", "open_response", "numeric", "code", "mcq", "essay", "coding"]:
                cnt = int(question_type_counts.get(qt_name, 0) or 0)
                if cnt > 0:
                    type_pool.extend([qt_name] * cnt)
            for qt_name, cnt_val in question_type_counts.items():
                if qt_name not in ["single_choice", "multiple_response", "true_false", "short_answer", "open_response", "numeric", "code", "mcq", "essay", "coding"]:
                    cnt = int(cnt_val or 0)
                    if cnt > 0:
                        type_pool.extend([qt_name] * cnt)
            if len(type_pool) < total_session_items:
                fallback_pool = question_types if question_types else DEFAULT_ALL_TYPES
                pad_needed = total_session_items - len(type_pool)
                for i in range(pad_needed):
                    type_pool.append(fallback_pool[i % len(fallback_pool)])
        else:
            active_types = question_types if question_types else DEFAULT_ALL_TYPES
            for i in range(total_session_items):
                type_pool.append(active_types[i % len(active_types)])

        type_idx = 0
        for s_id, s_cfg in session_breakdown.items():
            mod_id = _find_mod_for_sess(s_id, s_cfg)
            s_weight = float(s_cfg.get("weight", 1.0) or 1.0)
            easy_cnt = int(s_cfg.get("easy", 0) or 0)
            norm_cnt = int(s_cfg.get("normal", 0) or 0)
            hard_cnt = int(s_cfg.get("hard", 0) or 0)

            for _ in range(easy_cnt):
                raw_t = type_pool[type_idx] if type_idx < len(type_pool) else QuestionType.MCQ
                core_t, sub_t = CORE_TYPE_MAP.get(str(raw_t).lower(), ("mcq", str(raw_t)))
                session_tasks_raw.append({
                    "module_id": mod_id,
                    "session_id": str(s_id),
                    "difficulty": "easy",
                    "type": core_t,
                    "subtype": sub_t,
                    "weight": s_weight
                })
                type_idx += 1
            for _ in range(norm_cnt):
                raw_t = type_pool[type_idx] if type_idx < len(type_pool) else QuestionType.MCQ
                core_t, sub_t = CORE_TYPE_MAP.get(str(raw_t).lower(), ("mcq", str(raw_t)))
                session_tasks_raw.append({
                    "module_id": mod_id,
                    "session_id": str(s_id),
                    "difficulty": "normal",
                    "type": core_t,
                    "subtype": sub_t,
                    "weight": s_weight
                })
                type_idx += 1
            for _ in range(hard_cnt):
                raw_t = type_pool[type_idx] if type_idx < len(type_pool) else QuestionType.MCQ
                core_t, sub_t = CORE_TYPE_MAP.get(str(raw_t).lower(), ("mcq", str(raw_t)))
                session_tasks_raw.append({
                    "module_id": mod_id,
                    "session_id": str(s_id),
                    "difficulty": "hard",
                    "type": core_t,
                    "subtype": sub_t,
                    "weight": s_weight
                })
                type_idx += 1

        if session_tasks_raw:
            actual_total_q = len(session_tasks_raw)
            if total_grade < actual_total_q:
                raise ValueError(f"Total grade ({total_grade}) cannot be less than configured questions ({actual_total_q}). Minimum mark per question is 1.")

            diff_counts = {
                "easy": sum(1 for t in session_tasks_raw if t["difficulty"] == "easy"),
                "normal": sum(1 for t in session_tasks_raw if t["difficulty"] == "normal"),
                "hard": sum(1 for t in session_tasks_raw if t["difficulty"] == "hard")
            }

            allocated_marks = allocate_integer_marks(actual_total_q, diff_counts, total_grade)

            marks_by_diff = {"easy": [], "normal": [], "hard": []}
            for d, m in allocated_marks:
                marks_by_diff[d].append(m)

            for d in ["easy", "normal", "hard"]:
                d_tasks = [t for t in session_tasks_raw if t["difficulty"] == d]
                d_tasks.sort(key=lambda t: t["weight"], reverse=True)
                d_marks = sorted(marks_by_diff[d], reverse=True)
                for t, m in zip(d_tasks, d_marks):
                    t["mark"] = m

            mod_plans: List[ModuleDistributionPlan] = []
            global_task_counter = 1

            target_module_ids = list(selected_module_ids) if selected_module_ids else []
            for t in session_tasks_raw:
                if t["module_id"] not in target_module_ids:
                    target_module_ids.append(t["module_id"])

            for mod_id in target_module_ids:
                mod_tasks_list = [t for t in session_tasks_raw if t["module_id"] == mod_id]
                if not mod_tasks_list:
                    continue
                mod_sess_ids = list(dict.fromkeys([t["session_id"] for t in mod_tasks_list]))
                
                final_tasks = []
                for t in mod_tasks_list:
                    final_tasks.append(QuestionTask(
                        task_index=global_task_counter,
                        module_id=mod_id,
                        session_id=t["session_id"],
                        difficulty=t["difficulty"],
                        type=t["type"],
                        subtype=t.get("subtype"),
                        mark=t["mark"]
                    ))
                    global_task_counter += 1

                mod_plans.append(ModuleDistributionPlan(
                    module_id=mod_id,
                    session_ids=mod_sess_ids,
                    target_question_count=len(final_tasks),
                    tasks=final_tasks
                ))

            return mod_plans

    # ------------------------------------------------------------------------
    # FALLBACK / GLOBAL DISTRIBUTION MODE
    # ------------------------------------------------------------------------
    if total_questions <= 0:
        raise ValueError("Total questions must be greater than 0.")
    if total_grade < total_questions:
        raise ValueError(f"Total grade ({total_grade}) cannot be less than total questions ({total_questions}).")

    # 1. Resolve global difficulty counts
    resolved_diff_counts = resolve_difficulty_distribution(
        total_questions,
        difficulty_distribution or {"easy": 1, "normal": 1, "hard": 1}
    )

    # 2. Allocate global marks (easy, normal, hard with integer marks sum == total_grade)
    allocated_mark_tuples = allocate_integer_marks(
        total_questions,
        resolved_diff_counts,
        total_grade
    )

    # 3. Build flattened task template list
    flat_type_difficulty_tuples: List[Tuple[str, str]] = [] # [(difficulty, type)]

    if difficulty_breakdown:
        # Build tasks from explicit nested matrix
        for diff in ["easy", "normal", "hard"]:
            type_counts = difficulty_breakdown.get(diff, {})
            for q_type, count in type_counts.items():
                for _ in range(int(count)):
                    flat_type_difficulty_tuples.append((diff, q_type))
    elif question_type_counts:
        # Build tasks from resolved difficulty counts and exact question_type_counts
        type_pool = []
        for qt_name in ["single_choice", "multiple_response", "true_false", "short_answer", "open_response", "numeric", "code", "mcq", "essay", "coding"]:
            cnt = int(question_type_counts.get(qt_name, 0) or 0)
            if cnt > 0:
                type_pool.extend([qt_name] * cnt)
        for qt_name, cnt_val in question_type_counts.items():
            if qt_name not in ["single_choice", "multiple_response", "true_false", "short_answer", "open_response", "numeric", "code", "mcq", "essay", "coding"]:
                cnt = int(cnt_val or 0)
                if cnt > 0:
                    type_pool.extend([qt_name] * cnt)
        if len(type_pool) < total_questions:
            fallback_pool = question_types if question_types else DEFAULT_ALL_TYPES
            for i in range(total_questions - len(type_pool)):
                type_pool.append(fallback_pool[i % len(fallback_pool)])
        type_idx = 0
        for diff in ["easy", "normal", "hard"]:
            diff_count = resolved_diff_counts.get(diff, 0)
            for _ in range(diff_count):
                flat_type_difficulty_tuples.append((diff, type_pool[type_idx % len(type_pool)]))
                type_idx += 1
    else:
        # Build tasks from resolved difficulty counts and active question types
        active_types = question_types if question_types else DEFAULT_ALL_TYPES
        type_idx = 0
        for diff in ["easy", "normal", "hard"]:
            diff_count = resolved_diff_counts.get(diff, 0)
            for _ in range(diff_count):
                flat_type_difficulty_tuples.append((diff, active_types[type_idx % len(active_types)]))
                type_idx += 1

    # Pair type/diff tuples with allocated marks
    paired_tasks: List[Dict[str, Any]] = []
    for idx, (diff, mark) in enumerate(allocated_mark_tuples):
        if idx < len(flat_type_difficulty_tuples):
            t_diff, t_type = flat_type_difficulty_tuples[idx]
        else:
            t_diff = diff
            t_type = question_types[idx % len(question_types)] if question_types else QuestionType.MCQ
        paired_tasks.append({
            "difficulty": t_diff,
            "type": t_type,
            "mark": mark
        })

    # 4. Partition tasks across selected modules
    num_modules = len(selected_module_ids)
    if module_weights and all(m in module_weights for m in selected_module_ids):
        raw_weights = [module_weights[m] for m in selected_module_ids]
    else:
        raw_weights = [1.0] * num_modules

    module_q_counts = partition_integer_by_weights(total_questions, raw_weights)

    # Map available sessions to modules
    sessions_by_module: Dict[str, List[str]] = {m: [] for m in selected_module_ids}
    if selected_session_ids:
        if len(selected_module_ids) == 1:
            # Single module scope: all selected sessions belong directly to this module
            sessions_by_module[selected_module_ids[0]] = list(selected_session_ids)
        else:
            for sess_id in selected_session_ids:
                s_str = str(sess_id)
                for mod_id in selected_module_ids:
                    clean_m = mod_id.replace("module-", "").replace("mod-", "").replace("module_", "")
                    if (
                        s_str == mod_id or
                        s_str == clean_m or
                        s_str.startswith(f"{mod_id}_") or
                        s_str.startswith(f"{mod_id}-") or
                        s_str.startswith(f"{clean_m}_") or
                        s_str.startswith(f"{clean_m}-") or
                        s_str.startswith(f"session-{mod_id}") or
                        s_str.startswith(f"session-{clean_m}") or
                        s_str.startswith(f"session_{clean_m}")
                    ):
                        sessions_by_module[mod_id].append(s_str)
                        break

    # For any module where the user did not explicitly pick sessions, keep as empty list []
    # (meaning: full module scope across all sessions in that module).
    # NEVER assign another module's session (e.g. '2_1') to this module!
    for mod_id in selected_module_ids:
        if not sessions_by_module[mod_id]:
            sessions_by_module[mod_id] = []

    # 5. Interleave difficulty tasks across modules for balanced difficulty & mark distribution
    easy_tasks = [t for t in paired_tasks if t["difficulty"] == "easy"]
    normal_tasks = [t for t in paired_tasks if t["difficulty"] == "normal"]
    hard_tasks = [t for t in paired_tasks if t["difficulty"] == "hard"]

    all_pools = [easy_tasks, normal_tasks, hard_tasks]
    interleaved_tasks: List[Dict[str, Any]] = []
    pool_idx = 0
    while any(len(p) > 0 for p in all_pools):
        p = all_pools[pool_idx % len(all_pools)]
        if p:
            interleaved_tasks.append(p.pop(0))
        pool_idx += 1

    # Round-robin assign interleaved tasks to modules meeting their quota
    mod_raw_tasks: List[List[Dict[str, Any]]] = [[] for _ in range(num_modules)]
    m_idx = 0
    for task in interleaved_tasks:
        for offset in range(num_modules):
            target_m = (m_idx + offset) % num_modules
            if len(mod_raw_tasks[target_m]) < module_q_counts[target_m]:
                mod_raw_tasks[target_m].append(task)
                m_idx = (target_m + 1) % num_modules
                break

    # 6. Build per-module distribution plans with global task indices
    module_plans: List[ModuleDistributionPlan] = []
    global_task_counter = 1

    for mod_idx, mod_id in enumerate(selected_module_ids):
        mod_sessions = sessions_by_module[mod_id]
        mod_tasks: List[QuestionTask] = []

        for i, task_info in enumerate(mod_raw_tasks[mod_idx]):
            assigned_sess = mod_sessions[i % len(mod_sessions)] if mod_sessions else f"{mod_id}_1"

            raw_t = task_info["type"]
            core_t, sub_t = CORE_TYPE_MAP.get(str(raw_t).lower(), ("mcq", str(raw_t)))
            mod_tasks.append(QuestionTask(
                task_index=global_task_counter,
                module_id=mod_id,
                session_id=assigned_sess,
                difficulty=task_info["difficulty"],
                type=core_t,
                subtype=sub_t,
                mark=task_info["mark"]
            ))
            global_task_counter += 1

        module_plans.append(ModuleDistributionPlan(
            module_id=mod_id,
            session_ids=mod_sessions,
            target_question_count=len(mod_tasks),
            tasks=mod_tasks
        ))

    return module_plans
