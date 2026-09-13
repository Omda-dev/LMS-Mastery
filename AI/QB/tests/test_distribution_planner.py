import pytest
from app.services.distribution_planner import (
    partition_integer_by_weights,
    build_distribution_plan,
    ModuleDistributionPlan
)

def test_partition_integer_by_weights_exact():
    # 50 questions across 5 modules with percentages: 20%, 20%, 30%, 10%, 20%
    weights = [0.20, 0.20, 0.30, 0.10, 0.20]
    res = partition_integer_by_weights(50, weights)
    assert res == [10, 10, 15, 5, 10]
    assert sum(res) == 50

def test_partition_integer_by_weights_rounding_remainders():
    # 7 questions across 3 equal modules (7 / 3 = 2.333...) -> 3, 2, 2
    weights = [1.0, 1.0, 1.0]
    res = partition_integer_by_weights(7, weights)
    assert sum(res) == 7
    assert res == [3, 2, 2]

def test_single_module_single_session_plan():
    plans = build_distribution_plan(
        total_questions=10,
        total_grade=20,
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq", "essay"],
        difficulty_distribution={"easy": 5, "normal": 3, "hard": 2}
    )

    assert len(plans) == 1
    p = plans[0]
    assert p.module_id == "module-1"
    assert p.target_question_count == 10
    assert len(p.tasks) == 10
    assert all(t.module_id == "module-1" and t.session_id == "session-1" for t in p.tasks)
    assert sum(t.mark for t in p.tasks) == 20

def test_multi_module_distribution_plan():
    # 50 questions across 5 modules
    plans = build_distribution_plan(
        total_questions=50,
        total_grade=100,
        selected_module_ids=["m1", "m2", "m3", "m4", "m5"],
        selected_session_ids=["m1_1", "m2_1", "m3_1", "m4_1", "m5_1"],
        question_types=["mcq", "true_false", "essay", "coding"],
        difficulty_distribution={"easy": "50%", "normal": "30%", "hard": "20%"},
        module_weights={"m1": 0.20, "m2": 0.20, "m3": 0.30, "m4": 0.10, "m5": 0.20}
    )

    assert len(plans) == 5
    counts = [p.target_question_count for p in plans]
    assert counts == [10, 10, 15, 5, 10]
    assert sum(counts) == 50

    all_tasks = [t for p in plans for t in p.tasks]
    assert len(all_tasks) == 50
    assert sum(t.mark for t in all_tasks) == 100

def test_nested_breakdown_matrix_distribution_plan():
    breakdown = {
        "easy": {"mcq": 4, "true_false": 2},
        "normal": {"essay": 2},
        "hard": {"coding": 2}
    }
    plans = build_distribution_plan(
        total_questions=10,
        total_grade=25,
        selected_module_ids=["mod-a", "mod-b"],
        selected_session_ids=["mod-a_1", "mod-b_1"],
        difficulty_breakdown=breakdown
    )

    assert len(plans) == 2
    assert sum(p.target_question_count for p in plans) == 10
    all_tasks = [t for p in plans for t in p.tasks]
    assert len(all_tasks) == 10
    assert sum(t.mark for t in all_tasks) == 25

    easy_mcqs = [t for t in all_tasks if t.difficulty == "easy" and t.type == "mcq"]
    assert len(easy_mcqs) == 4
    hard_codings = [t for t in all_tasks if t.difficulty == "hard" and t.type == "coding"]
    assert len(hard_codings) == 2

def test_session_breakdown_option_a():
    session_breakdown = {
        "2_1": {"weight": 60, "easy": 2, "normal": 2, "hard": 1}, # 5 questions
        "2_2": {"weight": 40, "easy": 1, "normal": 1, "hard": 0}  # 2 questions
    }
    plans = build_distribution_plan(
        total_questions=7,
        total_grade=15,
        selected_module_ids=["2"],
        selected_session_ids=["2_1", "2_2"],
        question_types=["mcq", "coding"],
        session_breakdown=session_breakdown
    )

    assert len(plans) == 1
    p = plans[0]
    assert p.module_id == "2"
    assert p.target_question_count == 7
    assert len(p.tasks) == 7

    # Verify session 2_1 has exactly 5 tasks (2 easy, 2 normal, 1 hard)
    t_2_1 = [t for t in p.tasks if t.session_id == "2_1"]
    assert len(t_2_1) == 5
    assert sum(1 for t in t_2_1 if t.difficulty == "easy") == 2
    assert sum(1 for t in t_2_1 if t.difficulty == "normal") == 2
    assert sum(1 for t in t_2_1 if t.difficulty == "hard") == 1

    # Verify session 2_2 has exactly 2 tasks (1 easy, 1 normal, 0 hard)
    t_2_2 = [t for t in p.tasks if t.session_id == "2_2"]
    assert len(t_2_2) == 2
    assert sum(1 for t in t_2_2 if t.difficulty == "easy") == 1
    assert sum(1 for t in t_2_2 if t.difficulty == "normal") == 1

    # Verify mark conservation
    assert sum(t.mark for t in p.tasks) == 15
    assert all(t.mark >= 1 for t in p.tasks)
