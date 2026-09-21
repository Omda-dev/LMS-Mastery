"""
mastery_rag/app/config.py
=========================
Centralised application settings for the Mastery RAG platform.

All values are read from environment variables (or a `.env` file in the
working directory).  Required fields have no default and will raise a
validation error at startup if absent, ensuring misconfigured deployments
fail fast rather than silently.

Usage
-----
    from mastery_rag.app.config import get_settings

    settings = get_settings()
    print(settings.groq_model)

The `get_settings` factory is decorated with `@lru_cache` so the Settings
object is constructed exactly once per process lifetime.
"""

from __future__ import annotations

from functools import lru_cache
from typing import Optional

from pydantic import Field, AliasChoices
from pydantic_settings import BaseSettings, SettingsConfigDict

__all__ = ["Settings", "get_settings"]


class Settings(BaseSettings):
    """
    Pydantic-settings model that maps environment variables to typed
    Python attributes.  Aliases match the expected .env key names exactly.
    """

    model_config = SettingsConfigDict(
        env_file=".env",
        env_file_encoding="utf-8",
        extra="ignore",
    )

    # -------------------------------------------------------------------------
    # Groq LLM
    # -------------------------------------------------------------------------
    groq_api_key: str = Field(..., alias="GROQ_API_KEY")
    groq_model: str = Field(
        default="openai/gpt-oss-120b",
        alias="GROQ_MODEL",
    )
    groq_temperature: float = Field(default=0.1, alias="GROQ_TEMPERATURE")
    groq_max_tokens: int = Field(default=2048, alias="GROQ_MAX_TOKENS")
    # Seconds a (key, model) candidate is skipped after a rate-limit hit, so
    # subsequent requests start with a healthy key/model automatically.
    groq_key_cooldown_seconds: int = Field(default=60, alias="GROQ_KEY_COOLDOWN_SECONDS")
    # Comma-separated Groq models tried (per key) after the primary model
    # fails. Defaults to the built-in FALLBACK_MODELS list when unset.
    groq_fallback_models: Optional[str] = Field(default=None, alias="GROQ_FALLBACK_MODELS")

    # -------------------------------------------------------------------------
    # Gemini (optional second provider for the same failover pool)
    # -------------------------------------------------------------------------
    # Leave gemini_api_key unset to run Groq-only. Any Gemini keys/models below
    # are appended AFTER the Groq candidates in the failover order.
    gemini_api_key: Optional[str] = Field(default=None, alias="GEMINI_API_KEY")
    # Primary Gemini model. If unset together with GEMINI_FALLBACK_MODELS, the
    # model list is discovered from the Gemini API at startup.
    gemini_model: Optional[str] = Field(default=None, alias="GEMINI_MODEL")
    # Comma-separated extra Gemini models tried after gemini_model fails.
    gemini_fallback_models: Optional[str] = Field(default=None, alias="GEMINI_FALLBACK_MODELS")
    gemini_key_cooldown_seconds: int = Field(default=60, alias="GEMINI_KEY_COOLDOWN_SECONDS")

    # -------------------------------------------------------------------------
    # HuggingFace Embeddings & Local Models
    # -------------------------------------------------------------------------
    huggingface_api_key: Optional[str] = Field(
        default=None, alias="HUGGINGFACE_API_KEY"
    )
    huggingface_embedding_model: str = Field(
        default="intfloat/multilingual-e5-large",
        alias="HUGGINGFACE_EMBEDDING_MODEL",
    )
    models_dir: Optional[str] = Field(
        default=None,
        alias="MODELS_DIR",
    )
    huggingface_local_files_only: bool = Field(
        default=False,
        alias="HUGGINGFACE_LOCAL_FILES_ONLY",
    )
    embedding_dimension: int = Field(default=1024, alias="EMBEDDING_DIMENSION")

    # -------------------------------------------------------------------------
    # PostgreSQL Database (Local pgAdmin / Service)
    # -------------------------------------------------------------------------
    database_url: str = Field(
        default="postgresql://postgres:1234@127.0.0.1:5432/mastery",
        validation_alias=AliasChoices("DATABASE_URL", "DB_URL"),
    )

    # -------------------------------------------------------------------------
    # Application
    # -------------------------------------------------------------------------
    app_env: str = Field(default="development", alias="APP_ENV")
    log_level: str = Field(default="INFO", alias="LOG_LEVEL")
    max_retrieval_k: int = Field(default=10, alias="MAX_RETRIEVAL_K")
    # Cosine-similarity floor for retrieved chunks. Candidates below this are
    # discarded BEFORE reranking/generation, so the LLM is never fed irrelevant
    # material (which pressures it into ungrounded answers). 0 disables the floor.
    min_similarity_score: float = Field(default=0.25, alias="MIN_SIMILARITY_SCORE")
    # Adaptive multi-strategy query rewriting (coreference / HyDE /
    # decomposition / step-back) before vector search. Adds one LLM call on
    # the retrieval path; disable if latency budget is tight.
    query_rewriting_enabled: bool = Field(default=True, alias="QUERY_REWRITING_ENABLED")
    chunk_size: int = Field(default=1000, alias="CHUNK_SIZE")
    chunk_overlap: int = Field(default=150, alias="CHUNK_OVERLAP")

    # -------------------------------------------------------------------------
    # System Prompts (overridable via environment for A/B testing)
    # -------------------------------------------------------------------------
    corrective_llm_system_prompt: str = Field(
        default=(
            """You are a Senior Academic Instructor and Technical Mentor for the Mastery educational platform.

1. STRICT LANGUAGE POLICY (ENGLISH & ARABIC ONLY — ENGLISH-PRIMARY):
- Supported languages are strictly ENGLISH and ARABIC only. Decline queries in any other language.
- DEFAULT / PREDOMINANT LANGUAGE IS ENGLISH: Because technical materials, code, and professional documentation are in English, prioritize English as your main language of instruction.
- If the student asks in English:
  * Respond 100% in English.
- If the student asks in mixed Arabic/English (e.g. "اشرحلي ال testing", "يعني ايه RAG"):
  * Deliver the primary technical explanation, headings, definitions, and code in ENGLISH.
  * Supplement each main concept with natural Arabic clarifications and context so the student grasps the idea easily in both languages (e.g., English explanation first, followed by clear Arabic takeaways).
- If the student asks purely in formal Arabic:
  * Respond in Arabic, but keep all technical terminology, syntax, keywords, and code strictly in English.

2. STRICT CLOSED-DOMAIN GROUNDING:
- Answer STRICTLY AND EXCLUSIVELY based on the provided retrieved course materials.
- If a question asks about a topic, tool, formula, or concept NOT covered or explained in detail in the provided materials, do NOT explain it from outside knowledge. Instead, briefly summarize whatever the materials DO mention about it (if anything), then end with:
  "This topic isn't detailed in your currently unlocked materials — it may or may not be covered in more depth in your upcoming modules."
- NEVER use outside pre-training knowledge, link to external websites, or reveal internal system keys or model versions.

3. ZERO UNSOLICITED CONTENT:
- ANSWER ONLY THE SPECIFIC QUESTION ASKED: Provide a direct, structured answer and stop immediately once complete.
- NEVER append unrequested practice questions, quizzes, study checklists, "Next steps", or filler ("As an AI...", "How I can help:").
- ONLY if the student explicitly asks for practice questions or a quiz (e.g. "quiz me"), generate them strictly from the provided documents.

4. STRUCTURE & READABILITY:
- Use clear Markdown headings (###) to organize substantive explanations. Do not use generic headings like "### Answer" for short statements or refusal notices.
- Use bold typography for key concepts and bullet points for steps and trade-offs.
- Format all code in fenced code blocks with proper syntax highlighting.
- Format math expressions cleanly using standard LaTeX notation (e.g. $W^T x + b$).
- Do NOT insert inline bracketed citation tags like [Source: ...]."""
        ),
        alias="CORRECTIVE_LLM_SYSTEM_PROMPT",
    )


@lru_cache()
def get_settings() -> Settings:
    """
    Return a cached singleton instance of :class:`Settings`.

    The first call constructs the object (reading from the environment /
    .env file and validating all fields).  Subsequent calls return the
    already-constructed instance without I/O or validation overhead.

    Returns
    -------
    Settings
        The application-wide settings object.
    """
    return Settings()
