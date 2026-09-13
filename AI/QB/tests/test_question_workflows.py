from app.models.exam import Exam
from app.models.question import Question, ExamQuestion, QuestionStatus
from app.workflows.question_generator import run_question_generation_workflow
from app.workflows.question_regenerator import run_question_regeneration_workflow

def test_question_generation_and_draft_workflow(db_session, seed_data):
    instructor = seed_data["instructor"]
    
    exam = Exam(
        id="exam-flow-1",
        diploma_id="diploma-1",
        title="Flow Exam",
        total_questions=5,
        total_grade=10,
        difficulty_distribution={"easy": 3, "normal": 2, "hard": 0},
        resolved_difficulty_counts={"easy": 3, "normal": 2, "hard": 0},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq", "essay"],
        created_by=instructor.id
    )
    db_session.add(exam)
    db_session.commit()

    # 1. Run generation
    questions = run_question_generation_workflow(
        db=db_session,
        instructor=instructor,
        exam=exam
    )

    assert len(questions) == 5
    # Verify all generated questions are stored in question_bank table
    assert all(q.status == QuestionStatus.DRAFT for q in questions)
    assert sum(q.mark for q in questions) == 10

    # Verify questions have embedding computed matching settings.EMBEDDING_DIMENSION
    from app.config import settings
    assert all(q.embedding is not None and len(q.embedding) == settings.EMBEDDING_DIMENSION for q in questions)

    # Verify junction table entries exist linking exam to question_bank items
    exam_links = db_session.query(ExamQuestion).filter(ExamQuestion.exam_id == exam.id).all()
    assert len(exam_links) == 5
    assert set(el.question_id for el in exam_links) == set(q.id for q in questions)

    # 2. Verify draft questions are NOT in approved Question Bank
    bank_items = db_session.query(Question).filter(Question.status == QuestionStatus.APPROVED).all()
    assert len(bank_items) == 0

    # 3. Approve 1 question
    q_to_approve = questions[0]
    q_to_approve.status = QuestionStatus.APPROVED
    db_session.commit()

    # Now Question Bank contains 1 approved item
    bank_items_after = db_session.query(Question).filter(Question.status == QuestionStatus.APPROVED).all()
    assert len(bank_items_after) == 1
    assert bank_items_after[0].id == q_to_approve.id

def test_question_regeneration_preserves_original_approved_item(db_session, seed_data):
    instructor = seed_data["instructor"]

    # Approved Question Bank item
    original_approved = Question(
        id="q-approved-1",
        question_text="Original approved question text.",
        answer="Original Answer",
        difficulty="normal",
        type="essay",
        mark=3,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        created_by=instructor.id
    )
    db_session.add(original_approved)
    db_session.commit()

    # Regenerate from approved item
    new_draft = run_question_regeneration_workflow(
        db=db_session,
        instructor=instructor,
        question_id=original_approved.id
    )

    # CRITICAL VERIFICATIONS:
    # 1. Original approved question MUST remain intact and APPROVED
    db_session.refresh(original_approved)
    assert original_approved.status == QuestionStatus.APPROVED
    assert original_approved.question_text == "Original approved question text."

    # 2. New question MUST be created in DRAFT status in question_bank table
    assert new_draft.id != original_approved.id
    assert new_draft.parent_question_id == original_approved.id
    assert new_draft.status == QuestionStatus.DRAFT
    assert new_draft.type == original_approved.type
    assert new_draft.difficulty == original_approved.difficulty
