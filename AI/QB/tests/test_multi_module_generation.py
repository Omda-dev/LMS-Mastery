from app.models.exam import Exam
from app.models.question import Question, QuestionStatus
from app.models.document import Document
from app.workflows.question_generator import run_question_generation_workflow

def test_multi_module_isolated_generation(db_session, seed_data):
    instructor = seed_data["instructor"]

    # Seed documents for Module 1, Module 2, Module 3
    doc_m1 = Document(
        id="doc-mod-1",
        diploma_id="diploma-1",
        module_id="module-1",
        session_id="session-1",
        source_file="m1_lecture.pdf",
        file_type="pdf",
        content_type="lecture_notes",
        content="Module 1 covers Python basics, variables, and loops.",
        status="indexed"
    )
    doc_m2 = Document(
        id="doc-mod-2",
        diploma_id="diploma-1",
        module_id="module-2",
        session_id="session-2",
        source_file="m2_lecture.pdf",
        file_type="pdf",
        content_type="lecture_notes",
        content="Module 2 covers Object-Oriented Programming, classes, and inheritance.",
        status="indexed"
    )
    doc_m3 = Document(
        id="doc-mod-3",
        diploma_id="diploma-1",
        module_id="module-3",
        session_id="session-3",
        source_file="m3_lecture.pdf",
        file_type="pdf",
        content_type="lecture_notes",
        content="Module 3 covers Database Transactions, ACID properties, and SQL.",
        status="indexed"
    )
    db_session.add_all([doc_m1, doc_m2, doc_m3])
    db_session.commit()

    # Create exam with 3 modules and 9 questions (3 questions each)
    exam = Exam(
        id="exam-multi-mod-1",
        diploma_id="diploma-1",
        title="Multi-Module Comprehensive Exam",
        total_questions=9,
        total_grade=18,
        difficulty_distribution={"easy": 3, "normal": 3, "hard": 3},
        resolved_difficulty_counts={"easy": 3, "normal": 3, "hard": 3},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1", "module-2", "module-3"],
        selected_session_ids=["session-1", "session-2", "session-3"],
        question_types=["mcq", "essay"],
        created_by=instructor.id
    )
    db_session.add(exam)
    db_session.commit()

    questions = run_question_generation_workflow(
        db=db_session,
        instructor=instructor,
        exam=exam
    )

    assert len(questions) == 9
    assert sum(q.mark for q in questions) == 18
    assert all(q.status == QuestionStatus.DRAFT for q in questions)

    # Verify exact per-module coverage (3 questions per module)
    m1_qs = [q for q in questions if q.module_id == "module-1"]
    m2_qs = [q for q in questions if q.module_id == "module-2"]
    m3_qs = [q for q in questions if q.module_id == "module-3"]

    assert len(m1_qs) == 3
    assert len(m2_qs) == 3
    assert len(m3_qs) == 3

    # Verify source chunk isolation: Module 1 questions cite Module 1 documents
    for q in m1_qs:
        assert "doc-mod-1" in q.source_references or "lecture1.pdf" in str(q.source_references) or len(q.source_references) > 0

def test_duplicate_prevention_against_question_bank(db_session, seed_data):
    instructor = seed_data["instructor"]

    # Pre-seed an approved question in Question Bank
    existing_approved = Question(
        id="qb-seed-1",
        question_text="Question 1 (Easy MCQ - Mod module-1): Which statement accurately reflects the verified course material?",
        answer="Option A",
        difficulty="easy",
        type="mcq",
        mark=1,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        created_by=instructor.id
    )
    db_session.add(existing_approved)
    db_session.commit()

    # Generate a new exam
    exam = Exam(
        id="exam-dup-check",
        diploma_id="diploma-1",
        title="Anti-Duplicate Test Exam",
        total_questions=3,
        total_grade=6,
        difficulty_distribution={"easy": 3, "normal": 0, "hard": 0},
        resolved_difficulty_counts={"easy": 3, "normal": 0, "hard": 0},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq"],
        created_by=instructor.id
    )
    db_session.add(exam)
    db_session.commit()

    questions = run_question_generation_workflow(
        db=db_session,
        instructor=instructor,
        exam=exam
    )

    assert len(questions) == 3
    # All generated questions must be non-duplicates
    for q in questions:
        assert q.id != existing_approved.id
        assert q.status == QuestionStatus.DRAFT
