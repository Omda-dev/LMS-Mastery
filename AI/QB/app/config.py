import os
from pydantic_settings import BaseSettings

class Settings(BaseSettings):
    PROJECT_NAME: str = "Mastery LMS - AI Exam & Question Bank System"
    API_V1_STR: str = "/api"
    
    # Database Configuration (PostgreSQL 100% Config-Driven from .env)
    DATABASE_URL: str = "sqlite:///:memory:" if os.getenv("APP_ENV") == "testing" else os.getenv("DATABASE_URL", "postgresql+psycopg://postgres:1234@localhost:5432/mastery")
    DB_HOST: str = os.getenv("DB_HOST", "localhost")
    DB_PORT: int = int(os.getenv("DB_PORT", "5432"))
    DB_NAME: str = os.getenv("DB_NAME", "mastery")
    DB_USER: str = os.getenv("DB_USER", "postgres")
    DB_PASSWORD: str = os.getenv("DB_PASSWORD", "1234")
    USE_LOCAL_DB: bool = (os.getenv("APP_ENV") != "testing") and os.getenv("USE_LOCAL_DB", "true").lower() in ("true", "1", "yes")

    def get_postgres_conn_str(self) -> str:
        """
        Dynamically returns a psycopg-compatible connection string from .env values.
        """
        raw_url = self.DATABASE_URL
        if raw_url and raw_url.startswith("postgresql"):
            # Strip +psycopg for standard psycopg.connect() if present
            return raw_url.replace("postgresql+psycopg://", "postgresql://")
        return f"postgresql://{self.DB_USER}:{self.DB_PASSWORD}@{self.DB_HOST}:{self.DB_PORT}/{self.DB_NAME}"

    # LLM Settings (Groq)
    # Failover key pool: GROQ_API_KEY is tried first, then GROQ_API_KEY_1..N
    # (keys from DIFFERENT Groq accounts give independent rate-limit budgets).
    # GROQ_FALLBACK_MODELS: comma-separated models tried per key after GROQ_MODEL.
    GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")
    GROQ_MODEL: str = os.getenv("GROQ_MODEL", "openai/gpt-oss-120b")
    GROQ_FALLBACK_MODELS: str = os.getenv("GROQ_FALLBACK_MODELS", "")
    GROQ_KEY_COOLDOWN_SECONDS: int = int(os.getenv("GROQ_KEY_COOLDOWN_SECONDS", "60"))

    # Gemini failover layer (optional): all Groq key x model candidates are
    # tried first, then Gemini. GEMINI_MODEL / GEMINI_FALLBACK_MODELS are
    # comma-separated; when both are empty, available models are discovered
    # from the Gemini API at pool startup.
    GEMINI_MODEL: str = os.getenv("GEMINI_MODEL", "")
    GEMINI_FALLBACK_MODELS: str = os.getenv("GEMINI_FALLBACK_MODELS", "")
    GROQ_TEMPERATURE: float = float(os.getenv("GROQ_TEMPERATURE", "0.1"))
    GROQ_MAX_TOKENS: int = int(os.getenv("GROQ_MAX_TOKENS", "4096"))
    
    # Embeddings & RAG
    HUGGINGFACE_API_KEY: str = os.getenv("HUGGINGFACE_API_KEY", "")
    HUGGINGFACE_EMBEDDING_MODEL: str = os.getenv("HUGGINGFACE_EMBEDDING_MODEL", "sentence-transformers/all-MiniLM-L6-v2")
    EMBEDDING_DIMENSION: int = int(os.getenv("EMBEDDING_DIMENSION", "384"))
    MAX_RETRIEVAL_K: int = int(os.getenv("MAX_RETRIEVAL_K", "15"))
    CHUNK_SIZE: int = int(os.getenv("CHUNK_SIZE", "1000"))
    CHUNK_OVERLAP: int = int(os.getenv("CHUNK_OVERLAP", "150"))
    
    # Security
    SECRET_KEY: str = os.getenv("SECRET_KEY", "super-secret-key-for-jwt")
    ALGORITHM: str = "HS256"
    ACCESS_TOKEN_EXPIRE_MINUTES: int = 60 * 24

    model_config = {
        "case_sensitive": False,
        "env_file": (
            os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".env"),
            ".env"
        ),
        "extra": "ignore"
    }

settings = Settings()
