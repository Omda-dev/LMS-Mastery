from app.models.exam import Exam
from app.models.question import Question, ExamQuestion, QuestionStatus, QuestionType
from app.models.submission import StudentSubmission, QuestionAnswer, SubmissionStatus
from app.workflows.auto_grader import grade_submission_workflow

def test_mcq_and_tf_deterministic_grading(db_session, seed_data):
    # Create Exam
    exam = Exam(
        id="exam-1",
        diploma_id="diploma-1",
        title="Sample Quiz",
        total_questions=2,
        total_grade=5,
        difficulty_distribution={"easy": 2},
        resolved_difficulty_counts={"easy": 2},
        assigned_group_ids=["group-a"],
        selected_module_ids=["module-1"],
        selected_session_ids=["session-1"],
        question_types=["mcq", "true_false"],
        created_by="instructor-1"
    )
    db_session.add(exam)

    # Q1: MCQ (mark = 3, correct = Option B)
    q1 = Question(
        id="q-mcq",
        question_text="What is 2+2?",
        answer="Option B",
        difficulty="easy",
        type=QuestionType.MCQ,
        mark=3,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        options=["Option A", "Option B", "Option C"],
        created_by="instructor-1"
    )
    # Q2: True/False (mark = 2, correct = True)
    q2 = Question(
        id="q-tf",
        question_text="Python is dynamically typed.",
        answer="True",
        difficulty="easy",
        type=QuestionType.TRUE_FALSE,
        mark=2,
        module_id="module-1",
        session_id="session-1",
        status=QuestionStatus.APPROVED,
        options=["True", "False"],
        created_by="instructor-1"
    )
    db_session.add_all([q1, q2])
    db_session.flush()

    eq1 = ExamQuestion(exam_id="exam-1", question_id="q-mcq")
    eq2 = ExamQuestion(exam_id="exam-1", question_id="q-tf")
    db_session.add_all([eq1, eq2])

    # Student Submission
    sub = StudentSubmission(
        id="sub-1",
        exam_id="exam-1",
        student_id="student-a",
        group_id="group-a",
        status=SubmissionStatus.SUBMITTED
    )
    db_session.add(sub)

    # Student answers: Q1 correct (Option B), Q2 wrong (False)
    ans1 = QuestionAnswer(submission_id="sub-1", question_id="q-mcq", student_answer="Option B")
    ans2 = QuestionAnswer(submission_id="sub-1", question_id="q-tf", student_answer="False")
    db_session.add_all([ans1, ans2])
    db_session.commit()

    # Run auto-grading workflow
    graded_sub = grade_submission_workflow(db_session, "sub-1")

    # Assertions
    assert graded_sub.status == SubmissionStatus.GRADED
    assert graded_sub.total_score == 3 # Q1 got 3 marks, Q2 got 0 marks
    assert ans1.score == 3
    assert ans1.graded_by == "db"
    assert ans2.score == 0
    assert ans2.graded_by == "db"
