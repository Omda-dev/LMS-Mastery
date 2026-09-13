import uuid
from datetime import datetime
from sqlalchemy import Column, String, Integer, Text, DateTime, ForeignKey, JSON
from sqlalchemy.orm import relationship
from app.database import Base

class SubmissionStatus:
    IN_PROGRESS = "in_progress"
    SUBMITTED = "submitted"
    GRADED = "graded"

class QuestionAnswer(Base):
    __tablename__ = "question_answers"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    submission_id = Column(String(36), ForeignKey("student_submissions.id"), nullable=False, index=True)
    question_id = Column(String(36), ForeignKey("question_bank.id"), nullable=False, index=True)
    
    student_answer = Column(Text, nullable=True) # Text answer, selected choice, or code
    score = Column(Integer, nullable=True)        # Integer mark awarded
    feedback = Column(JSON, nullable=True)       # Detailed grading feedback/breakdown
    graded_by = Column(String(50), nullable=True)# 'db', 'llm', 'code_runner'
    graded_at = Column(DateTime, nullable=True)

    submission = relationship("StudentSubmission", back_populates="answers")
    question = relationship("Question")

class StudentSubmission(Base):
    __tablename__ = "student_submissions"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    exam_id = Column(String(36), ForeignKey("exams.id"), nullable=False, index=True)
    student_id = Column(String(36), ForeignKey("users.id"), nullable=False, index=True)
    group_id = Column(String(36), ForeignKey("groups.id"), nullable=False, index=True)
    
    status = Column(String(50), nullable=False, default=SubmissionStatus.IN_PROGRESS, index=True)
    total_score = Column(Integer, nullable=True)
    
    created_at = Column(DateTime, default=datetime.utcnow)
    submitted_at = Column(DateTime, nullable=True)
    graded_at = Column(DateTime, nullable=True)

    answers = relationship("QuestionAnswer", back_populates="submission", cascade="all, delete-orphan")
