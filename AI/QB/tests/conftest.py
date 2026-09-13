import os
os.environ["APP_ENV"] = "testing"

import pytest
from sqlalchemy import create_engine
from sqlalchemy.orm import sessionmaker
from app.database import Base
from app.models.user import User, UserRole, Diploma, Group, Module, Session
from app.models.document import Document
from app.models.exam import Exam
from app.models.question import Question, QuestionStatus, QuestionType, DifficultyLevel

@pytest.fixture(scope="function")
def db_session():
    engine = create_engine("sqlite:///:memory:", connect_args={"check_same_thread": False})
    Base.metadata.create_all(bind=engine)
    TestingSessionLocal = sessionmaker(autocommit=False, autoflush=False, bind=engine)
    db = TestingSessionLocal()
    try:
        yield db
    finally:
        db.close()

@pytest.fixture(scope="function")
def seed_data(db_session):
    # Diploma
    diploma = Diploma(id="diploma-1", name="Software Engineering Diploma", code="SE-101")
    db_session.add(diploma)

    # Groups
    group_a = Group(id="group-a", diploma_id="diploma-1", name="Group Alpha")
    group_b = Group(id="group-b", diploma_id="diploma-1", name="Group Beta")
    db_session.add_all([group_a, group_b])

    # Modules
    module_1 = Module(id="module-1", diploma_id="diploma-1", name="Python Programming", code="CS101")
    module_2 = Module(id="module-2", diploma_id="diploma-1", name="Algorithms", code="CS102")
    db_session.add_all([module_1, module_2])

    # Sessions
    session_1 = Session(id="session-1", module_id="module-1", name="Variables & Loops", order="1")
    session_2 = Session(id="session-2", module_id="module-2", name="Sorting & Search", order="2")
    db_session.add_all([session_1, session_2])

    # Users
    instructor = User(
        id="instructor-1",
        email="prof@mastery.edu",
        full_name="Prof. Alan Turing",
        role=UserRole.INSTRUCTOR.value,
        diploma_id="diploma-1" # CRM Synced
    )
    student_a = User(
        id="student-a",
        email="alice@student.edu",
        full_name="Alice Smith",
        role=UserRole.STUDENT.value,
        diploma_id="diploma-1",
        group_id="group-a"
    )
    student_b = User(
        id="student-b",
        email="bob@student.edu",
        full_name="Bob Jones",
        role=UserRole.STUDENT.value,
        diploma_id="diploma-1",
        group_id="group-b"
    )
    db_session.add_all([instructor, student_a, student_b])

    # Document
    doc = Document(
        id="doc-1",
        diploma_id="diploma-1",
        module_id="module-1",
        session_id="session-1",
        source_file="lecture1.pdf",
        file_type="pdf",
        content_type="slides",
        status="indexed",
        content="Loops in Python allow repeating code execution. `for` loops iterate over sequences while `while` loops execute until condition becomes false."
    )
    db_session.add(doc)

    db_session.commit()
    return {
        "diploma": diploma,
        "group_a": group_a,
        "group_b": group_b,
        "module_1": module_1,
        "session_1": session_1,
        "instructor": instructor,
        "student_a": student_a,
        "student_b": student_b,
        "doc": doc
    }
