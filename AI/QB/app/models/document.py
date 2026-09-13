import uuid
from datetime import datetime
from sqlalchemy import Column, String, Text, DateTime, ForeignKey, JSON
from sqlalchemy.orm import relationship
from app.database import Base

try:
    from pgvector.sqlalchemy import Vector
    HAS_PGVECTOR = True
except ImportError:
    HAS_PGVECTOR = False

class Document(Base):
    __tablename__ = "documents"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    diploma_id = Column(String(36), ForeignKey("diplomas.id"), nullable=False, index=True)
    module_id = Column(String(36), ForeignKey("modules.id"), nullable=False, index=True)
    session_id = Column(String(36), ForeignKey("sessions.id"), nullable=False, index=True)
    
    source_file = Column(String(512), nullable=False)
    file_type = Column(String(50), nullable=False)        # e.g., 'pdf', 'pptx'
    content_type = Column(String(50), nullable=False)     # e.g., 'lecture_notes', 'slides'
    status = Column(String(50), nullable=False, default="indexed", index=True) # e.g. 'indexed', 'pending'
    release_date = Column(DateTime, nullable=True)
    
    content = Column(Text, nullable=False)
    meta_info = Column("metadata", JSON, nullable=True)     # JSON metadata
    
    created_at = Column(DateTime, default=datetime.utcnow)
    updated_at = Column(DateTime, default=datetime.utcnow, onupdate=datetime.utcnow)
    
    # Vector embedding column
    if HAS_PGVECTOR:
        embedding = Column(Vector(1536), nullable=True)
    else:
        embedding = Column(JSON, nullable=True)
