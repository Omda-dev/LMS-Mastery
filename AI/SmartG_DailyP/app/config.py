import os
from typing import Optional, List

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_DIR = os.path.abspath(os.path.join(CURRENT_DIR, ".."))

def _load_env_file(filepath: str):
    """Parses a .env file and injects variables into os.environ if not already present."""
    if not os.path.isfile(filepath):
        return False
    try:
        with open(filepath, "r", encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                key, val = line.split("=", 1)
                key = key.strip()
                val = val.strip().strip("'\"")
                if key and key not in os.environ:
                    os.environ[key] = val
        return True
    except Exception:
        return False

# Priority list of .env locations
_ENV_CANDIDATES: List[str] = [
    os.path.join(PROJECT_DIR, ".env"),
    os.path.join(PROJECT_DIR, "..", "QB", ".env"),
    os.path.join(PROJECT_DIR, "..", "ChatBot", ".env"),
    os.path.join(PROJECT_DIR, "..", ".env"),
    os.path.join(PROJECT_DIR, "..", "Mastery-Back-end", ".env"),
    os.path.join(PROJECT_DIR, "..", "..", ".env"),
]

# Try python-dotenv first if installed
try:
    from dotenv import load_dotenv
    for path in _ENV_CANDIDATES:
        if os.path.isfile(path):
            load_dotenv(path, override=False)
except ImportError:
    pass

# Built-in zero-dependency fallback parser
for path in _ENV_CANDIDATES:
    _load_env_file(path)


class Settings:
    PROJECT_NAME: str = os.getenv("PROJECT_NAME", "Mastery AI - Smart Group & Daily Plan")
    API_V1_STR: str = os.getenv("API_V1_STR", "/api/v1")
    APP_ENV: str = os.getenv("APP_ENV", "development")
    STUDIO_PORT: int = int(os.getenv("STUDIO_PORT", os.getenv("PORT", "8003")))

    # PostgreSQL Database (100% driven from .env)
    DATABASE_URL: str = os.getenv(
        "DATABASE_URL", 
        "postgresql://postgres:root@localhost:5432/mastery"
    )
    DB_HOST: str = os.getenv("DB_HOST", "localhost")
    DB_PORT: int = int(os.getenv("DB_PORT", "5432"))
    DB_NAME: str = os.getenv("DB_NAME", "mastery")
    DB_USER: str = os.getenv("DB_USER", "postgres")
    DB_PASSWORD: str = os.getenv("DB_PASSWORD", "root")
    USE_LOCAL_DB: bool = os.getenv("USE_LOCAL_DB", "true").lower() in ("true", "1", "yes")

    # Groq AI Gateway (100% driven from .env)
    GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")
    GROQ_MODEL: str = os.getenv("GROQ_MODEL", "openai/gpt-oss-120b")
    GROQ_TEMPERATURE: float = float(os.getenv("GROQ_TEMPERATURE", "0.1"))
    GROQ_MAX_TOKENS: int = int(os.getenv("GROQ_MAX_TOKENS", "4096"))

    # Embeddings & RAG Settings
    HUGGINGFACE_API_KEY: str = os.getenv("HUGGINGFACE_API_KEY", "")
    HUGGINGFACE_EMBEDDING_MODEL: str = os.getenv("HUGGINGFACE_EMBEDDING_MODEL", "intfloat/multilingual-e5-large")
    EMBEDDING_DIMENSION: int = int(os.getenv("EMBEDDING_DIMENSION", "1024"))
    MAX_RETRIEVAL_CHUNKS_PER_RULE: int = int(os.getenv("MAX_RETRIEVAL_CHUNKS", "10"))
    DUPLICATE_SIMILARITY_THRESHOLD: float = float(os.getenv("DUPLICATE_SIMILARITY_THRESHOLD", "0.85"))

    # Shared Question Bank (QB) Service Integration
    QB_SERVICE_URL: str = os.getenv("QB_SERVICE_URL", "http://127.0.0.1:8002/api")
    USE_QB_EXAM_GENERATOR: bool = os.getenv("USE_QB_EXAM_GENERATOR", "true").lower() in ("true", "1", "yes")

    # QB guards /question-bank/generate with get_current_instructor, which reads
    # an X-User-Id header. Calling without one left QB to fall back to whichever
    # user it found first; when that was a student it answered 403 and every
    # generation silently dropped to Groq instead of the reviewed bank. This
    # names the identity the call is made under, so the request is authorised
    # deliberately rather than by whatever happens to be first in the table.
    QB_SERVICE_USER_ID: str = os.getenv("QB_SERVICE_USER_ID", "instructor-1")

    def get_conn_str(self) -> str:
        """Returns standard libpq-compatible connection string driven from .env."""
        raw_url = self.DATABASE_URL
        if raw_url and raw_url.startswith("postgresql"):
            return raw_url.replace("postgresql+psycopg://", "postgresql://")
        return f"postgresql://{self.DB_USER}:{self.DB_PASSWORD}@{self.DB_HOST}:{self.DB_PORT}/{self.DB_NAME}"

settings = Settings()
