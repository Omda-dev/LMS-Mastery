from app.database import engine, SessionLocal, Base
import app.models
from app.models.user import User, UserRole, Diploma, Group, Module, Session
from app.models.document import Document

def init_db():
    if not str(engine.url).startswith("sqlite"):
        return
    Base.metadata.create_all(bind=engine)
    db = SessionLocal()
    try:
        if not db.query(Diploma).filter(Diploma.id == "diploma-1").first():
            diploma = Diploma(id="diploma-1", name="Software Engineering Diploma", code="SE-101")
            db.add(diploma)

            group_a = Group(id="group-a", diploma_id="diploma-1", name="Group Alpha")
            group_b = Group(id="group-b", diploma_id="diploma-1", name="Group Beta")
            db.add_all([group_a, group_b])

            module = Module(id="mod-1", diploma_id="diploma-1", name="Python Programming", code="CS101")
            db.add(module)

            session = Session(id="sess-1", module_id="mod-1", name="Variables & Loops", order="1")
            db.add(session)

            instructor = User(
                id="instructor-1",
                email="instructor@mastery.edu",
                full_name="Prof. Alan Turing",
                role=UserRole.INSTRUCTOR.value,
                diploma_id="diploma-1"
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
            db.add_all([instructor, student_a, student_b])

            doc = Document(
                id="doc-1",
                diploma_id="diploma-1",
                module_id="mod-1",
                session_id="sess-1",
                source_file="lecture1.pdf",
                file_type="pdf",
                content_type="slides",
                status="indexed",
                content="Loops in Python allow repeating code execution. `for` loops iterate over sequences while `while` loops execute until condition becomes false."
            )
            db.add(doc)
            db.commit()
            print("Database initialized and demo data seeded successfully.")
    finally:
        db.close()

if __name__ == "__main__":
    init_db()
