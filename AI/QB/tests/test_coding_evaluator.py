from app.services.ai_answering_service import evaluate_student_answer

def _coding_question_data():
    return {
        "question_text": "Write a Python function `process_numbers(n)` that prints numbers from 1 to N using a loop.",
        "answer": "def process_numbers(n):\n    for i in range(1, n + 1):\n        print(i)",
        "explanation": "",
        "rubric": {"criteria": ["Defines function named process_numbers(n)", "Uses a loop iterating from 1 to N", "Prints each integer"]},
        "type": "coding",
        "subtype": "coding",
        "coding_config": {
            "language": "python",
            "starter_code": "def process_numbers(n):\n    pass",
            "test_cases": [{"input": "3", "expected_output": "1 2 3"}],
            "requirements": ["loop", "print"],
        },
        "options": None,
    }

def test_coding_evaluator_valid_implementation():
    student_code = "def process_numbers(n):\n    for num in range(1, n + 1):\n        print(num)"
    grade, why = evaluate_student_answer(
        question_data=_coding_question_data(),
        student_answer=student_code,
        max_mark=5
    )

    assert 0 <= grade <= 5
    assert len(why) > 0

def test_coding_evaluator_empty_or_placeholder():
    grade_empty, _ = evaluate_student_answer(
        question_data=_coding_question_data(),
        student_answer="",
        max_mark=5
    )
    assert grade_empty == 0

    grade_pass, _ = evaluate_student_answer(
        question_data=_coding_question_data(),
        student_answer="pass",
        max_mark=5
    )
    assert grade_pass == 0

def test_coding_grader_off_topic_code_gets_low_score():
    grade, why = evaluate_student_answer(
        question_data=_coding_question_data(),
        student_answer="def calculate_area(r):\n    return 3.14 * r * r",
        max_mark=5
    )
    assert grade <= 2.5
