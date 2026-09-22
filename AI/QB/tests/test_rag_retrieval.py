from app.services.rag_retrieval import (
    retrieve_question_generation_context,
    retrieve_course_content_scoped,
    retrieve_question_bank_scoped,
    rewrite_search_query,
    mmr_diversity_rerank
)
from app.models.document import Document
from app.models.question import Question, QuestionStatus
import random

def test_rag_context_retrieval(db_session, seed_data):
    # Test valid retrieval
    res = retrieve_question_generation_context(
        db=db_session,
        diploma_id="diploma-1",
        module_ids=["module-1"],
        session_ids=["session-1"],
        top_k=5
    )
    assert len(res) == 1
    assert res[0]["source_file"] == "lecture1.pdf"
    assert "Loops in Python" in res[0]["content"]

def test_rag_context_authorization_isolation(db_session, seed_data):
    # Attempting to retrieve using another diploma_id should return NO documents
    res = retrieve_question_generation_context(
        db=db_session,
        diploma_id="other-diploma-999",
        module_ids=["module-1"],
        top_k=5
    )
    assert len(res) == 0

def test_scoped_course_content_retrieval(db_session, seed_data):
    res = retrieve_course_content_scoped(
        db=db_session,
        diploma_id="diploma-1",
        module_id="module-1",
        session_ids=["session-1"],
        query="Python Loops",
        top_k=5
    )
    assert len(res) == 1
    assert res[0]["module_id"] == "module-1"

def test_scoped_question_bank_retrieval(db_session, seed_data):
    instructor = seed_data["instructor"]
    # Seed 1 approved and 1 draft question
    q_app = Question(
        id="qb-app-1",
        question_text="What is a loop in Python?",
        answer="A control structure",
        difficulty="easy",
        type="mcq",
        mark=1,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        created_by=instructor.id
    )
    q_draft = Question(
        id="qb-draft-1",
        question_text="Draft question about loops",
        answer="Draft answer",
        difficulty="easy",
        type="mcq",
        mark=1,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.DRAFT,
        created_by=instructor.id
    )
    db_session.add_all([q_app, q_draft])
    db_session.commit()

    qb_res = retrieve_question_bank_scoped(
        db=db_session,
        module_id="module-1",
        session_ids=["session-1"]
    )
    # ONLY approved question should be returned
    assert len(qb_res) == 1
    assert qb_res[0]["id"] == "qb-app-1"
    assert qb_res[0]["question_text"] == "What is a loop in Python?"

def test_rewrite_search_query():
    rewritten = rewrite_search_query("Functions in Python", module_name="Module 2")
    assert "Module 2" in rewritten
    assert "Functions" in rewritten

def test_mmr_diversity_rerank():
    chunks = [
        {"doc_id": "1", "content": "Python loop for iterating over lists and ranges."},
        {"doc_id": "2", "content": "Python loop for iterating over lists and ranges again."}, # near duplicate
        {"doc_id": "3", "content": "Dictionary key-value pairs and hash maps in Python."}
    ]
    reranked = mmr_diversity_rerank(chunks, query="Python loop", top_n=2)
    assert len(reranked) == 2
    # The dictionary chunk should be preferred over the near-duplicate
    ids = [c["doc_id"] for c in reranked]
    assert "1" in ids
    assert "3" in ids


# --- Scope-provenance & retrieval-randomization tests (appended) ---

def test_mmr_seeded_rng_is_deterministic():
    """Same seed -> same selection; unseeded rng or None also works."""
    chunks = [
        {"doc_id": f"d{i}", "session_id": "1_1", "source_file": f"deck{i}.pdf", "file_type": "pdf",
         "content": f"Neural network training topic {i} with gradient descent and backpropagation details {i}"} for i in range(8)
    ] + [
        {"doc_id": f"c{i}", "session_id": "1_2", "source_file": f"lab{i}.ipynb", "file_type": "ipynb",
         "content": f"Practical notebook exercise {i}: implement gradient descent loops"} for i in range(8)
    ]
    a = mmr_diversity_rerank(chunks, query="gradient descent", top_n=5, rng=random.Random(0))
    b = mmr_diversity_rerank(chunks, query="gradient descent", top_n=5, rng=random.Random(0))
    assert [c["doc_id"] for c in a] == [c["doc_id"] for c in b]

def test_mmr_rng_seed_varies_selection():
    """Different seeds may pick different seeds-of-selection (order exists, choice differs)."""
    chunks = [
        {"doc_id": f"d{i}", "session_id": "1_1", "source_file": f"deck{i}.pdf", "file_type": "pdf",
         "content": f"Neural network training topic {i} with gradient descent and backpropagation details {i}"} for i in range(8)
    ] + [
        {"doc_id": f"c{i}", "session_id": "1_2", "source_file": f"lab{i}.ipynb", "file_type": "ipynb",
         "content": f"Practical notebook exercise {i}: implement gradient descent loops"} for i in range(8)
    ]
    picks = set()
    for s in range(6):
        res = mmr_diversity_rerank(chunks, query="gradient descent", top_n=5, rng=random.Random(s))
        picks.add(tuple(c["doc_id"] for c in res))
    # Selection space is seeded -> multiple distinct orders across seeds
    assert len(picks) > 1

def test_mmr_no_rng_still_deterministic_legacy():
    """rng=None keeps the legacy deterministic first-pick behavior."""
    chunks = [
        {"doc_id": f"d{i}", "session_id": "1_1", "source_file": f"deck{i}.pdf", "file_type": "pdf",
         "content": f"Neural network training topic {i} with gradient descent and backpropagation details {i}"} for i in range(8)
    ] + [
        {"doc_id": f"c{i}", "session_id": "1_2", "source_file": f"lab{i}.ipynb", "file_type": "ipynb",
         "content": f"Practical notebook exercise {i}: implement gradient descent loops"} for i in range(8)
    ]
    a = mmr_diversity_rerank(chunks, query="gradient descent", top_n=5)
    b = mmr_diversity_rerank(chunks, query="gradient descent", top_n=5)
    assert [c["doc_id"] for c in a] == [c["doc_id"] for c in b]
