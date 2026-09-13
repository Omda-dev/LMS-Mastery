import pytest
from app.services.similarity import calculate_cosine_similarity, find_vector_duplicate
from app.services.embedding_service import embedding_service
from app.models.exam import Exam
from app.models.user import User
from app.models.question import Question, QuestionStatus, QuestionEmbedding
from app.workflows.question_generator import run_question_generation_workflow

def test_cosine_similarity_math():
    v1 = [1.0, 0.0, 0.0]
    v2 = [1.0, 0.0, 0.0]
    v3 = [0.0, 1.0, 0.0]

    assert pytest.approx(calculate_cosine_similarity(v1, v2), 0.001) == 1.0
    assert pytest.approx(calculate_cosine_similarity(v1, v3), 0.001) == 0.0

def test_find_vector_duplicate():
    vec_a = [0.9, 0.1, 0.0]
    vec_b = [0.89, 0.11, 0.0]
    vec_c = [0.0, 0.1, 0.9]

    candidates = [("Question B", vec_b), ("Question C", vec_c)]
    is_dup, sim, text = find_vector_duplicate(vec_a, candidates, threshold=0.85)

    assert is_dup is True
    assert sim >= 0.85
    assert text == "Question B"

def test_workflow_deduplication_against_bank(db_session, seed_data):
    instructor = seed_data["instructor"]

    # Pre-seed an approved question in Question Bank
    bank_q = Question(
        id="bank-q-1",
        question_text="What is the primary role of the Query vector in attention?",
        answer="It specifies what information the token is seeking.",
        difficulty="easy",
        type="mcq",
        mark=1,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        created_by=instructor.id
    )
    db_session.add(bank_q)
    db_session.flush()

    bank_emb = embedding_service.embed_query(bank_q.question_text)
    bank_q_emb = QuestionEmbedding(
        id="bank-q-emb-1",
        question_id=bank_q.id,
        embedding=bank_emb
    )
    db_session.add(bank_q_emb)
    db_session.commit()

    exam = Exam(
        id="exam-dedup-1",
        diploma_id="diploma-1",
        title="Deduplication Exam",
        total_questions=3,
        total_grade=3,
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

    from app.config import settings
    assert len(questions) == 3
    # Check that all generated questions have valid embeddings
    for q in questions:
        assert q.vector_embedding is not None
        assert len(q.vector_embedding.embedding) == settings.EMBEDDING_DIMENSION
