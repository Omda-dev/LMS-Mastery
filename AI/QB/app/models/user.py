import uuid
from datetime import datetime
from sqlalchemy import Column, String, DateTime, ForeignKey, Enum as SQLEnum
from sqlalchemy.orm import relationship
import enum

from app.database import Base

class UserRole(str, enum.Enum):
    INSTRUCTOR = "instructor"
    STUDENT = "student"
    ADMIN = "admin"

class User(Base):
    __tablename__ = "users"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    email = Column(String(255), unique=True, nullable=False, index=True)
    full_name = Column(String(255), nullable=False)
    role = Column(String(50), nullable=False, default=UserRole.INSTRUCTOR.value)
    
    # CRM synchronized diploma assignment (For instructors & students)
    diploma_id = Column(String(36), ForeignKey("diplomas.id"), nullable=True)
    # Group assignment (For students)
    group_id = Column(String(36), ForeignKey("groups.id"), nullable=True)
    
    created_at = Column(DateTime, default=datetime.utcnow)

    diploma = relationship("Diploma", back_populates="users")
    group = relationship("Group", back_populates="students")

class Diploma(Base):
    __tablename__ = "diplomas"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    name = Column(String(255), nullable=False)
    code = Column(String(50), unique=True, nullable=False)
    created_at = Column(DateTime, default=datetime.utcnow)

    users = relationship("User", back_populates="diploma")
    groups = relationship("Group", back_populates="diploma")
    modules = relationship("Module", back_populates="diploma")

class Group(Base):
    __tablename__ = "groups"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    diploma_id = Column(String(36), ForeignKey("diplomas.id"), nullable=False)
    name = Column(String(255), nullable=False)
    created_at = Column(DateTime, default=datetime.utcnow)

    diploma = relationship("Diploma", back_populates="groups")
    students = relationship("User", back_populates="group")

class Module(Base):
    __tablename__ = "modules"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    diploma_id = Column(String(36), ForeignKey("diplomas.id"), nullable=False)
    name = Column(String(255), nullable=False)
    code = Column(String(50), nullable=False)
    created_at = Column(DateTime, default=datetime.utcnow)

    diploma = relationship("Diploma", back_populates="modules")
    sessions = relationship("Session", back_populates="module")

class Session(Base):
    __tablename__ = "sessions"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    module_id = Column(String(36), ForeignKey("modules.id"), nullable=False)
    name = Column(String(255), nullable=False)
    order = Column(String(50), nullable=True)
    created_at = Column(DateTime, default=datetime.utcnow)

    module = relationship("Module", back_populates="sessions")
