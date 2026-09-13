import pytest
from app.services.mark_allocator import allocate_integer_marks

def test_allocate_marks_standard():
    counts = {"easy": 5, "normal": 3, "hard": 2}
    total_grade = 20
    total_q = 10
    marks = allocate_integer_marks(total_q, counts, total_grade)

    assert len(marks) == 10
    assert sum(m for _, m in marks) == 20
    assert all(isinstance(m, int) and m >= 1 for _, m in marks)

    easy_marks = [m for d, m in marks if d == "easy"]
    normal_marks = [m for d, m in marks if d == "normal"]
    hard_marks = [m for d, m in marks if d == "hard"]

    # Verify hierarchy
    assert sum(hard_marks)/len(hard_marks) >= sum(normal_marks)/len(normal_marks)
    assert sum(normal_marks)/len(normal_marks) >= sum(easy_marks)/len(easy_marks)

def test_allocate_marks_impossible_configuration():
    counts = {"easy": 5, "normal": 3, "hard": 2}
    with pytest.raises(ValueError) as exc_info:
        allocate_integer_marks(10, counts, total_grade=5) # Grade < 10 questions is impossible
    assert "cannot be less than total number of questions" in str(exc_info.value)

def test_allocate_marks_minimal():
    counts = {"easy": 1, "normal": 1, "hard": 1}
    marks = allocate_integer_marks(3, counts, total_grade=3)
    assert marks == [("easy", 1), ("normal", 1), ("hard", 1)]
    assert sum(m for _, m in marks) == 3
