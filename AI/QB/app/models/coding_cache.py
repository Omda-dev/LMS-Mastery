import uuid
from datetime import datetime
from sqlalchemy import Column, String, Text, DateTime, JSON
from app.database import Base

class CodingTopicCache(Base):
    """
    Caches scraped coding patterns and examples from W3Schools / developer sites.
    Ensures that every topic is scraped at most once, and subsequently served in < 5ms.
    """
    __tablename__ = "coding_topic_cache"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    topic_slug = Column(String(100), nullable=False, unique=True, index=True)
    category = Column(String(50), nullable=False, default="python")
    source_url = Column(String(255), nullable=False)
    title = Column(String(255), nullable=True)
    examples = Column(JSON, nullable=False, default=list)
    created_at = Column(DateTime, default=datetime.utcnow)
