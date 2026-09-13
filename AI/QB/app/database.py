from sqlalchemy import create_engine
from sqlalchemy.orm import sessionmaker, declarative_base
from app.config import settings

from sqlalchemy.pool import StaticPool

connect_args = {}
engine_kwargs = {"echo": False}

db_url = settings.DATABASE_URL
if db_url.startswith("postgresql://"):
    db_url = db_url.replace("postgresql://", "postgresql+psycopg://", 1)
elif not db_url.startswith("sqlite") and "://" not in db_url:
    db_url = settings.get_postgres_conn_str().replace("postgresql://", "postgresql+psycopg://", 1)

if db_url.startswith("sqlite"):
    connect_args["check_same_thread"] = False
    if ":memory:" in db_url:
        engine_kwargs["poolclass"] = StaticPool

engine_kwargs["connect_args"] = connect_args

engine = create_engine(
    db_url,
    **engine_kwargs
)

SessionLocal = sessionmaker(autocommit=False, autoflush=False, bind=engine)

Base = declarative_base()

def get_db():
    db = SessionLocal()
    try:
        yield db
    finally:
        db.close()
