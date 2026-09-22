from app.services.ai_answering_service import evaluate_student_answer

def test_essay_grading_integer_constraint():
    grade, why = evaluate_student_answer(
        question_data={
            "question_text": "Explain polymorphism in Object-Oriented Programming.",
            "answer": "Polymorphism allows objects of different classes to be treated as objects of a common superclass.",
            "explanation": "",
            "rubric": {"criteria": "Definition and example"},
            "type": "essay",
            "subtype": "essay",
            "coding_config": None,
            "options": None,
        },
        student_answer="Polymorphism is when different classes implement the same interface or method, enabling flexible function calls across hierarchy.",
        max_mark=5
    )

    assert isinstance(grade, (int, float))
    assert 0 <= grade <= 5
    assert len(why) > 0

def test_essay_grading_empty_answer():
    grade, why = evaluate_student_answer(
        question_data={
            "question_text": "Explain recursion.",
            "answer": "A function calling itself.",
            "explanation": "",
            "rubric": {},
            "type": "essay",
            "subtype": "essay",
            "coding_config": None,
            "options": None,
        },
        student_answer="",
        max_mark=4
    )
    assert grade == 0
    assert "no response" in why.lower() or "incomplete" in why.lower()

def test_essay_grading_irrelevant_answer_gets_zero():
    grade, why = evaluate_student_answer(
        question_data={
            "question_text": "Explain recursion in programming.",
            "answer": "A recursive function calls itself with a smaller subproblem until it reaches a base case, then combines results.",
            "explanation": "",
            "rubric": {},
            "type": "essay",
            "subtype": "essay",
            "coding_config": None,
            "options": None,
        },
        student_answer="The pizza recipe requires kneading dough and baking at high temperature.",
        max_mark=5
    )
    assert grade == 0
