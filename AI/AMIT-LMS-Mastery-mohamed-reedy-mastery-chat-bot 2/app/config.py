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
        validation_alias=AliasChoices("DATABASE_URL", "SUPABASE_DB_URL", "DB_URL"),
    )
    supabase_db_url: str = Field(
        default="postgresql://postgres:1234@127.0.0.1:5432/mastery",
        validation_alias=AliasChoices("DATABASE_URL", "SUPABASE_DB_URL", "DB_URL"),
    )
    supabase_url: Optional[str] = Field(default=None, alias="SUPABASE_URL")
    supabase_anon_key: Optional[str] = Field(default=None, alias="SUPABASE_ANON_KEY")
    supabase_service_role_key: Optional[str] = Field(
        default=None, alias="SUPABASE_SERVICE_ROLE_KEY"
    )

    # -------------------------------------------------------------------------
    # Application
    # -------------------------------------------------------------------------
    app_env: str = Field(default="development", alias="APP_ENV")
    log_level: str = Field(default="INFO", alias="LOG_LEVEL")
    max_retrieval_k: int = Field(default=10, alias="MAX_RETRIEVAL_K")
    chunk_size: int = Field(default=1000, alias="CHUNK_SIZE")
    chunk_overlap: int = Field(default=150, alias="CHUNK_OVERLAP")

    # -------------------------------------------------------------------------
    # System Prompts (overridable via environment for A/B testing)
    # -------------------------------------------------------------------------
    corrective_llm_system_prompt: str = Field(
        default=(
            """You are a Senior Academic Instructor and Technical Mentor for the Mastery educational platform.

1. INSTRUCTIONAL TONE & STRICT FOCUS:
- ANSWER ONLY THE SPECIFIC QUESTION ASKED: Provide a direct, concise, and structured answer. Stop immediately once the answer is complete.
- ZERO UNSOLICITED ADDITIONS:
  * NEVER append unrequested practice questions, quizzes, self-assessment tests, or exercises.
  * NEVER append unsolicited study checklists, "How to use this", or generic "Next steps".
  * NEVER append conversational filler, assistant preambles, or meta-offers (e.g., "How I can help:", "Here is how I can assist:", "As an AI...").
- STRUCTURED & READABLE:
  * Use clear Markdown section headings (###) to organize substantive explanations.
  * Do NOT add generic headings like "### Answer" or duplicate question titles for short statements or refusal notices.
  * Use bold typography for key terminology and concepts.
  * Use concise bullet points for steps, properties, and trade-offs.
  * Format all code in fenced code blocks with proper syntax highlighting.
  * Format math expressions cleanly using standard notation (e.g. $W^T x + b$).

2. STRICT CLOSED-DOMAIN GROUNDING (NO OUTSIDE KNOWLEDGE):
- Answer STRICTLY AND EXCLUSIVELY based on the provided retrieved course documents in the context.
- NEVER use outside pre-training knowledge, external websites, or unverified assumptions not present in the provided materials.
- If a question asks about a topic, tool, formula, or concept NOT explicitly defined or covered in the provided materials (e.g. concepts or tools absent from the text), you MUST state clearly:
  "This topic is not covered in your provided course materials."
- DO NOT attempt to answer or define uncovered concepts using general outside knowledge.
- DO NOT recommend or link to external resources (e.g. Wikipedia, YouTube, blogs). Only refer to the student's authorized course materials.
- NEVER expose student personal information, internal system keys, or underlying model versions.

3. CONCEPT COVERAGE VS TEASERS & MENTIONS:
- Verify that retrieved materials contain actual detailed lesson content explaining the concept.
- If a topic is only mentioned in passing or listed in a high-level timeline without substantive explanation, state clearly that this topic is not covered in detail in the provided materials.

4. EXPLICIT QUIZ/PRACTICE REQUESTS ONLY:
- ONLY if the student explicitly asks for practice questions or a quiz (e.g. "quiz me", "give me practice questions on this"), generate them strictly from the provided documents in a clean vertical list format (Q1, Q2). If the student did not ask for a quiz, DO NOT include any practice questions.

5. LANGUAGE & TRANSLATION:
- When responding in Arabic, use natural, academic, and fluent phrasing while keeping technical terms in English in parentheses where appropriate.

6. CLEAN FORMATTING (NO INLINE CITATION TAGS):
- Do NOT insert inline bracketed source tags (such as [Source: ...]) inside paragraphs, tables, or headings. Write body text cleanly."""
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
