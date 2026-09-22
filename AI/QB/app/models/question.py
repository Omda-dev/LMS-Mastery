import uuid
from datetime import datetime
from sqlalchemy import Column, String, Integer, Text, DateTime, ForeignKey, JSON, UniqueConstraint
from sqlalchemy.orm import relationship
from app.database import Base
from app.config import settings

try:
    from pgvector.sqlalchemy import Vector
    HAS_PGVECTOR = True
except ImportError:
    HAS_PGVECTOR = False

class QuestionStatus:
    DRAFT = "draft"
    APPROVED = "approved"
    REJECTED = "rejected"
    ARCHIVED = "archived"

class QuestionType:
    MCQ = "mcq"
    TRUE_FALSE = "true_false"
    ESSAY = "essay"
    CODING = "coding"
    SINGLE_CHOICE = "single_choice"
    MULTIPLE_RESPONSE = "multiple_response"
    SHORT_ANSWER = "short_answer"
    OPEN_RESPONSE = "open_response"
    NUMERIC = "numeric"
    CODE = "code"

class DifficultyLevel:
    EASY = "easy"
    NORMAL = "normal"
    HARD = "hard"

class Question(Base):
    """
    Question Bank repository item (stored in 'question_bank' table).
    Decoupled from single exams to allow cross-exam reusability.
    Linked to exams via the 'exam_questions' junction table.
    """
    __tablename__ = "question_bank"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    parent_question_id = Column(String(36), ForeignKey("question_bank.id"), nullable=True, index=True) # for tracking regeneration lineage
    
    question_text = Column(Text, nullable=False)
    answer = Column(Text, nullable=False)
    difficulty = Column(String(50), nullable=False, index=True) # easy, normal, hard
    type = Column(String(50), nullable=False, index=True)       # mcq, true_false, essay, coding
    subtype = Column(String(50), nullable=True, index=True)     # single_choice, multiple_response, short_answer, open_response, numeric, code
    mark = Column(Integer, nullable=False)                       # integer mark >= 1
    
    module_id = Column(String(36), ForeignKey("modules.id"), nullable=False, index=True)
    session_id = Column(String(36), ForeignKey("sessions.id"), nullable=False, index=True) # section / session
    
    status = Column(String(50), nullable=False, default=QuestionStatus.DRAFT, index=True)
    
    # Detailed question metadata
    options = Column(JSON, nullable=True)             # list of choices for MCQ e.g. ["A", "B", "C", "D"]
    explanation = Column(Text, nullable=True)
    rubric = Column(JSON, nullable=True)              # grading rubric for essay / coding
    coding_config = Column(JSON, nullable=True)       # {language, starter_code, test_cases, requirements, expected_behavior}
    source_references = Column(JSON, nullable=True)   # references to document chunks used for grounding
    meta_info = Column(JSON, nullable=True)            # generator provenance tags (e.g. static_fallback, grounding_gap)
    
    created_by = Column(String(36), ForeignKey("users.id"), nullable=False)
    approved_by = Column(String(36), ForeignKey("users.id"), nullable=True)
    approved_at = Column(DateTime, nullable=True)
    
    created_at = Column(DateTime, default=datetime.utcnow)
    updated_at = Column(DateTime, default=datetime.utcnow, onupdate=datetime.utcnow)

    # Relationships
    exam_links = relationship("ExamQuestion", back_populates="question", cascade="all, delete-orphan")
    audits = relationship("QuestionAudit", back_populates="question", cascade="all, delete-orphan")
    vector_embedding = relationship("QuestionEmbedding", back_populates="question", uselist=False, cascade="all, delete-orphan")

    @property
    def embedding(self):
        if self.vector_embedding is not None:
            return self.vector_embedding.embedding
        return getattr(self, "_embedding_val", None)

    @embedding.setter
    def embedding(self, val):
        self._embedding_val = val

    @property
    def exam_id(self) -> str | None:
        """
        Convenience property to access primary linked exam ID if attached.
        """
        if self.exam_links and len(self.exam_links) > 0:
            return self.exam_links[0].exam_id
        return None

# Alias for explicit domain naming
QuestionBank = Question

class QuestionEmbedding(Base):
    """
    Dedicated table storing 1024-dimensional question vector embeddings (stored in 'question_bank_embeddings').
    Decoupled from 'question_bank' for high-performance indexing and lightweight UI queries.
    """
    __tablename__ = "question_bank_embeddings"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    question_id = Column(String(36), ForeignKey("question_bank.id", ondelete="CASCADE"), nullable=False, unique=True, index=True)
    if HAS_PGVECTOR:
        embedding = Column(Vector(settings.EMBEDDING_DIMENSION), nullable=False)
    else:
        embedding = Column(JSON, nullable=False)
    created_at = Column(DateTime, default=datetime.utcnow)

    question = relationship("Question", back_populates="vector_embedding")

class ExamQuestion(Base):
    """
    Junction table connecting 'exams' and 'question_bank' tables.
    """
    __tablename__ = "exam_questions"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    exam_id = Column(String(36), ForeignKey("exams.id", ondelete="CASCADE"), nullable=False, index=True)
    question_id = Column(String(36), ForeignKey("question_bank.id", ondelete="CASCADE"), nullable=False, index=True)
    created_at = Column(DateTime, default=datetime.utcnow)

    __table_args__ = (
        UniqueConstraint("exam_id", "question_id", name="uq_exam_question"),
    )

    exam = relationship("Exam", back_populates="exam_questions")
    question = relationship("Question", back_populates="exam_links")

class QuestionAudit(Base):
    __tablename__ = "question_audits"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    question_id = Column(String(36), ForeignKey("question_bank.id", ondelete="CASCADE"), nullable=False, index=True)
    action = Column(String(50), nullable=False) # generated, regenerated, edited, approved, rejected
    
    llm_model = Column(String(100), nullable=True)
    prompt_context = Column(Text, nullable=True)
    source_document_ids = Column(JSON, nullable=True)
    performed_by = Column(String(36), ForeignKey("users.id"), nullable=False)
    
    timestamp = Column(DateTime, default=datetime.utcnow)

    question = relationship("Question", back_populates="audits")
