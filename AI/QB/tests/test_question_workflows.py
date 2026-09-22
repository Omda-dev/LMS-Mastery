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


# --- Fallback provenance / scope-gate / grounding-capacity tests (appended) ---

class _EmptyChoicesCompletion:
    """Mimics an LLM pool that returned nothing usable -> fallback ladder."""
    choices = []

def test_fallback_questions_are_tagged_and_scope_gated(db_session, seed_data, monkeypatch):
    """Static-fallback questions must carry generator=static_fallback provenance
    and be flagged by the scope gate when their text is unrelated to the module's
    grounding context."""
    import app.services.llm_pool as llm_pool_mod
    monkeypatch.setattr(llm_pool_mod, "get_resilient_llm", lambda: (lambda *a, **k: _EmptyChoicesCompletion()))

    instructor = seed_data["instructor"]
    exam = Exam(
        id="exam-prov-1",
        diploma_id="diploma-1",
        title="Provenance Exam",
        total_questions=2,
        total_grade=4,
        difficulty_distribution={"easy": 2, "normal": 0, "hard": 0},
        resolved_difficulty_counts={"easy": 2, "normal": 0, "hard": 0},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq", "essay"],
        created_by=instructor.id
    )
    db_session.add(exam)
    db_session.commit()

    questions = run_question_generation_workflow(db=db_session, instructor=instructor, exam=exam)
    assert len(questions) == 2
    for q in questions:
        assert isinstance(q.meta_info, dict), "meta_info must be persisted on every question"
        assert q.meta_info.get("generator") == "static_fallback"

    # First task is the MCQ: module-1's own fallback text (autoregression) shares
    # no content vocabulary with the module-1 loops context -> scope-flagged.
    assert questions[0].meta_info.get("scope_rejected") is True
    assert "scope_similarity" in questions[0].meta_info

def test_fallback_uses_own_module_entry_not_cross_module():
    """Module 3's fallback must come from module 3's own bank entry — the old
    cross-module getters ('1'/'2' from any module) are gone."""
    from app.workflows.question_generator import _generate_single_fallback_question
    from app.services.distribution_planner import QuestionTask

    task = QuestionTask(task_index=1, module_id="module-3", session_id="session-2",
                        difficulty="easy", type="mcq", mark=1)
    out = _generate_single_fallback_question(task, "module-3", [])
    assert out.meta_info.get("generator") == "static_fallback"
    assert out.meta_info.get("source_module_entry") == "3"
    # Module 3's own bank entry (LoRA), NOT module 1/2's autoregression text
    assert "autoregressive" not in out.question_text.lower()
    assert "lora" in out.question_text.lower()

def test_fallback_bank_gap_gets_tagged_placeholder(monkeypatch):
    """A true bank gap (no matching entry at all) -> generic tagged placeholder,
    never silently reused content from a different module."""
    import app.workflows.question_generator as qgen
    from app.workflows.question_generator import _generate_single_fallback_question
    from app.services.distribution_planner import QuestionTask

    monkeypatch.setattr(qgen, "CURRICULUM_TECHNICAL_FALLBACKS", {})
    task = QuestionTask(task_index=1, module_id="module-7", session_id="session-2",
                        difficulty="easy", type="mcq", mark=1)
    out = _generate_single_fallback_question(task, "module-7", [])
    assert out.meta_info.get("generator") == "static_fallback"
    assert out.meta_info.get("fallback_reason") == "no_own_module_entry"
    assert "PLACEHOLDER" in out.question_text

def test_grounding_capacity_reported_via_progress(db_session, seed_data):
    """The previously-dead evaluate_grounded_capacity must surface its verdict
    through the workflow's progress stream."""
    instructor = seed_data["instructor"]
    exam = Exam(
        id="exam-prov-3",
        diploma_id="diploma-1",
        title="Capacity Exam",
        total_questions=1,
        total_grade=2,
        difficulty_distribution={"easy": 1, "normal": 0, "hard": 0},
        resolved_difficulty_counts={"easy": 1, "normal": 0, "hard": 0},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq"],
        created_by=instructor.id
    )
    db_session.add(exam)
    db_session.commit()

    events = []
    run_question_generation_workflow(db=db_session, instructor=instructor, exam=exam, progress_callback=events.append)
    capacity_events = [e for e in events if e.get("status") == "grounding_capacity"]
    assert len(capacity_events) >= 1
    assert capacity_events[0]["is_sufficient"] is True
    assert capacity_events[0]["grounding_gap"] == 0
