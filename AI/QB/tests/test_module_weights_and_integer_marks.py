import pytest
from app.services.distribution_planner import (
    partition_integer_by_weights,
    allocate_integer_marks,
    build_distribution_plan,
)
from app.api.exams import ExamCreateRequest, normalize_multi_module_payload, ModuleConfigItem

def test_partition_integer_by_weights():
    # 20 marks, 50% / 50% -> exactly [10, 10]
    p1 = partition_integer_by_weights(20, [50.0, 50.0])
    assert p1 == [10, 10]
    assert sum(p1) == 20
    assert all(isinstance(x, int) for x in p1)

    # 25 marks (odd), 50% / 50% -> strictly integers summing to 25
    p2 = partition_integer_by_weights(25, [50.0, 50.0])
    assert sum(p2) == 25
    assert all(isinstance(x, int) for x in p2)
    assert p2 in ([13, 12], [12, 13])

    # 100 marks, 3-way split: 30%, 30%, 40%
    p3 = partition_integer_by_weights(100, [30.0, 30.0, 40.0])
    assert p3 == [30, 30, 40]
    assert sum(p3) == 100

def test_allocate_integer_marks():
    # 10 marks total, 5 questions: 2 easy, 2 normal, 1 hard
    diff_counts = {"easy": 2, "normal": 2, "hard": 1}
    marks = allocate_integer_marks(5, diff_counts, 10)
    
    # Check that marks is a list of (diff, mark) tuples
    assert len(marks) == 5
    easy_marks = [m for d, m in marks if d == "easy"]
    normal_marks = [m for d, m in marks if d == "normal"]
    hard_marks = [m for d, m in marks if d == "hard"]

    assert len(easy_marks) == 2
    assert len(normal_marks) == 2
    assert len(hard_marks) == 1
    
    all_marks = [m for _, m in marks]
    assert sum(all_marks) == 10
    assert all(isinstance(m, int) for m in all_marks)
    assert all(m >= 1 for m in all_marks)

    # Difficulty hierarchy: hard >= normal >= easy
    assert hard_marks[0] >= normal_marks[0]
    assert normal_marks[0] >= easy_marks[0]

def test_build_distribution_plan_module_breakdown_integer_marks():
    # 2 modules, each 50% weight, 2 easy, 2 normal, 1 hard (5 Qs per module, 10 Qs total)
    # Total grade = 20
    mod_breakdown = {
        "mod-1": {
            "module_id": "mod-1",
            "name": "Python Basics",
            "weight": 50,
            "easy": 2,
            "normal": 2,
            "hard": 1,
            "session_ids": ["sess-1-1", "sess-1-2"]
        },
        "mod-2": {
            "module_id": "mod-2",
            "name": "Data Structures",
            "weight": 50,
            "easy": 2,
            "normal": 2,
            "hard": 1,
            "session_ids": ["sess-2-1"]
        }
    }

    plans = build_distribution_plan(
        total_questions=10,
        total_grade=20,
        selected_module_ids=["mod-1", "mod-2"],
        selected_session_ids=["sess-1-1", "sess-1-2", "sess-2-1"],
        question_types=["mcq", "true_false", "essay", "coding"],
        module_breakdown=mod_breakdown
    )

    all_tasks = [task for plan in plans for task in plan.tasks]
    assert len(all_tasks) == 10

    # Verify all question marks are strictly integer (no floats like 2.4 or 2.5)
    for t in all_tasks:
        assert isinstance(t.mark, int), f"Mark {t.mark} is not an int! (type: {type(t.mark)})"
        assert t.mark >= 1

    # Verify module mark totals
    mod1_tasks = [t for plan in plans if plan.module_id == "mod-1" for t in plan.tasks]
    mod2_tasks = [t for plan in plans if plan.module_id == "mod-2" for t in plan.tasks]

    assert len(mod1_tasks) == 5
    assert len(mod2_tasks) == 5

    # 50% of 20 marks = 10 marks per module
    assert sum(t.mark for t in mod1_tasks) == 10
    assert sum(t.mark for t in mod2_tasks) == 10
    assert sum(t.mark for t in all_tasks) == 20

def test_build_distribution_plan_uneven_marks():
    # Odd marks: 25 marks, 50% / 50% across 2 modules
    # 3 questions each: 1 easy, 1 normal, 1 hard
    mod_breakdown = {
        "mod-1": {
            "module_id": "mod-1",
            "name": "Module 1",
            "weight": 50,
            "easy": 1,
            "normal": 1,
            "hard": 1,
            "session_ids": []
        },
        "mod-2": {
            "module_id": "mod-2",
            "name": "Module 2",
            "weight": 50,
            "easy": 1,
            "normal": 1,
            "hard": 1,
            "session_ids": []
        }
    }

    plans = build_distribution_plan(
        total_questions=6,
        total_grade=25,
        selected_module_ids=["mod-1", "mod-2"],
        selected_session_ids=[],
        question_types=["mcq", "true_false"],
        module_breakdown=mod_breakdown
    )

    all_tasks = [task for plan in plans for task in plan.tasks]
    assert len(all_tasks) == 6
    assert all(isinstance(t.mark, int) for t in all_tasks)
    assert sum(t.mark for t in all_tasks) == 25

def test_api_normalize_multi_module_breakdown():
    # Test normalization of module_breakdown in ExamCreateRequest
    req = ExamCreateRequest(
        title="Test Exam",
        total_grade=20,
        modules=[
            ModuleConfigItem(module_id="1", weight=50, easy=2, normal=2, hard=1, session_ids=["1_1"]),
            ModuleConfigItem(module_id="2", weight=50, easy=2, normal=2, hard=1, session_ids=["2_1"])
        ]
    )

    norm = normalize_multi_module_payload(req)

    assert norm["total_questions"] == 10
    assert norm["total_grade"] == 20
    assert norm["difficulty_distribution"] == {"easy": 4, "normal": 4, "hard": 2}
    assert "1" in norm["module_breakdown"]
    assert "2" in norm["module_breakdown"]
    assert norm["module_breakdown"]["1"]["weight"] == 50.0
    assert norm["module_breakdown"]["2"]["weight"] == 50.0
