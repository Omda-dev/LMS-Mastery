import uuid
from datetime import datetime
from sqlalchemy import Column, String, Integer, DateTime, ForeignKey, JSON
from sqlalchemy.orm import relationship
from app.database import Base

class Exam(Base):
    __tablename__ = "exams"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    diploma_id = Column(String(36), ForeignKey("diplomas.id"), nullable=False, index=True)
    title = Column(String(255), nullable=False)
    description = Column(String(1000), nullable=True)
    
    total_questions = Column(Integer, nullable=False)
    total_grade = Column(Integer, nullable=False)
    
    # Store configured & resolved distributions
    difficulty_distribution = Column(JSON, nullable=False)   # raw input e.g. {"easy": 5, "normal": 3, "hard": 2} or {"easy": "50%", ...}
    resolved_difficulty_counts = Column(JSON, nullable=False)# resolved integer counts {"easy": 5, "normal": 3, "hard": 2}
    
    assigned_group_ids = Column(JSON, nullable=False)        # List of assigned group UUIDs e.g. ["g1", "g2"]
    selected_module_ids = Column(JSON, nullable=False)       # List of module UUIDs
    selected_session_ids = Column(JSON, nullable=False)      # List of session UUIDs
    question_types = Column(JSON, nullable=False)            # e.g., ["mcq", "true_false", "essay", "coding"]
    
    created_by = Column(String(36), ForeignKey("users.id"), nullable=False)
    status = Column(String(50), nullable=False, default="draft") # draft, published, archived
    meta_info = Column(JSON, nullable=True, default=dict)
    
    created_at = Column(DateTime, default=datetime.utcnow)
    updated_at = Column(DateTime, default=datetime.utcnow, onupdate=datetime.utcnow)

    # Junction relationship to question_bank through exam_questions
    exam_questions = relationship("ExamQuestion", back_populates="exam", cascade="all, delete-orphan")

    @property
    def questions(self):
        """
        Convenience accessor returning Question objects attached via exam_questions junction.
        """
        return [eq.question for eq in self.exam_questions if eq.question is not None]
