from app.workflows.auto_grader import _grade_coding_llm

def test_coding_evaluator_valid_implementation():
    question_text = "Write a Python function `process_numbers(n)` that prints numbers from 1 to N using a loop."
    model_code = "def process_numbers(n):\n    for i in range(1, n + 1):\n        print(i)"
    rubric = {
        "criteria": [
            "Defines function named process_numbers(n)",
            "Uses a loop iterating from 1 to N",
            "Prints each integer"
        ]
    }
    
    student_code = "def process_numbers(n):\n    for num in range(1, n + 1):\n        print(num)"
    res = _grade_coding_llm(
        question_text=question_text,
        model_code=model_code,
        rubric=rubric,
        student_code=student_code,
        max_mark=5
    )

    assert res.score == 5
    assert len(res.strengths) > 0
    assert len(res.missing_points) == 0

def test_coding_evaluator_empty_or_placeholder():
    question_text = "Write a Python function `process_numbers(n)`"
    model_code = "def process_numbers(n):\n    pass"
    rubric = {"criteria": ["Valid function implementation"]}

    res_empty = _grade_coding_llm(
        question_text=question_text,
        model_code=model_code,
        rubric=rubric,
        student_code="",
        max_mark=5
    )
    assert res_empty.score == 0

    res_pass = _grade_coding_llm(
        question_text=question_text,
        model_code=model_code,
        rubric=rubric,
        student_code="pass",
        max_mark=5
    )
    assert res_pass.score == 0
