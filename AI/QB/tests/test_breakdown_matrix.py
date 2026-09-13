from app.models.exam import Exam
from app.workflows.question_generator import run_question_generation_workflow

def test_nested_breakdown_matrix_question_generation(db_session, seed_data):
    instructor = seed_data["instructor"]

    # Configure exam with explicit breakdown matrix:
    # Easy: 2 MCQ, 1 True/False
    # Normal: 1 Essay
    # Hard: 1 Coding
    breakdown = {
        "easy": {"mcq": 2, "true_false": 1, "essay": 0, "coding": 0},
        "normal": {"mcq": 0, "true_false": 0, "essay": 1, "coding": 0},
        "hard": {"mcq": 0, "true_false": 0, "essay": 0, "coding": 1}
    }

    exam = Exam(
        id="exam-matrix-test",
        diploma_id="diploma-1",
        title="Matrix Test Exam",
        total_questions=5,
        total_grade=25,
        difficulty_distribution={"easy": 3, "normal": 1, "hard": 1},
        resolved_difficulty_counts={"easy": 3, "normal": 1, "hard": 1},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq", "true_false", "essay", "coding"],
        created_by=instructor.id,
        meta_info={"difficulty_breakdown": breakdown}
    )
    db_session.add(exam)
    db_session.commit()

    questions = run_question_generation_workflow(
        db=db_session,
        instructor=instructor,
        exam=exam
    )

    assert len(questions) == 5

    # Check question types and difficulties match breakdown
    easy_mcqs = [q for q in questions if q.difficulty == "easy" and q.type == "mcq"]
    easy_tfs = [q for q in questions if q.difficulty == "easy" and q.type == "true_false"]
    normal_essays = [q for q in questions if q.difficulty == "normal" and q.type == "essay"]
    hard_codings = [q for q in questions if q.difficulty == "hard" and q.type == "coding"]

    assert len(easy_mcqs) == 2
    assert len(easy_tfs) == 1
    assert len(normal_essays) == 1
    assert len(hard_codings) == 1

    # Verify sum of allocated integer marks equals total grade (25)
    total_marks = sum(q.mark for q in questions)
    assert total_marks == 25
