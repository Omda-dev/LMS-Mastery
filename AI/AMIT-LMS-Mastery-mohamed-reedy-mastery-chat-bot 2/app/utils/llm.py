"""
Resilient LLM Factory with Automatic Rate Limit Fallbacks.
"""
from typing import Optional, Any
from langchain_groq import ChatGroq
from app.config import get_settings
import logging

logger = logging.getLogger(__name__)

FALLBACK_MODELS = ["openai/gpt-oss-20b", "qwen/qwen3.8-27b"]

def get_resilient_llm(temperature: float = 0.0, max_tokens: Optional[int] = None) -> Any:
    """
    Returns a ChatGroq LLM configured with automatic fallbacks in case of
    rate limiting (429) or transient Groq API failures.
    """
    settings = get_settings()
    primary_model = settings.groq_model or "openai/gpt-oss-120b"
    kwargs: dict[str, Any] = {
        "api_key": settings.groq_api_key,
        "temperature": temperature,
    }
    if max_tokens:
        kwargs["max_tokens"] = max_tokens

    primary = ChatGroq(model=primary_model, **kwargs)

    fallbacks = []
    for model_name in FALLBACK_MODELS:
        if model_name != primary_model:
            fallbacks.append(ChatGroq(model=model_name, **kwargs))

    if fallbacks:
        return primary.with_fallbacks(fallbacks)
    return primary
