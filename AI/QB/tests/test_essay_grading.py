from app.workflows.auto_grader import _grade_essay_llm

def test_essay_grading_integer_constraint():
    res = _grade_essay_llm(
        question_text="Explain polymorphism in Object-Oriented Programming.",
        model_answer="Polymorphism allows objects of different classes to be treated as objects of a common superclass.",
        rubric={"criteria": "Definition and example"},
        student_answer="Polymorphism is when different classes implement the same interface or method, enabling flexible function calls across hierarchy.",
        max_mark=5
    )

    assert isinstance(res.score, int)
    assert 0 <= res.score <= 5
    assert len(res.feedback) > 0

def test_essay_grading_empty_answer():
    res = _grade_essay_llm(
        question_text="Explain recursion.",
        model_answer="A function calling itself.",
        rubric={},
        student_answer="",
        max_mark=4
    )
    assert res.score == 0
    assert "empty" in str(res.missing_points).lower() or "no answer" in res.feedback.lower()
