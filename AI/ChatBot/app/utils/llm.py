"""
Resilient LLM Factory with Automatic Rate Limit Fallbacks.
"""
from typing import Optional, Any
import logging
import httpx
from langchain_groq import ChatGroq
from langchain_core.callbacks.base import BaseCallbackHandler
from app.config import get_settings

logger = logging.getLogger(__name__)

# Active candidate models available on Groq for instant automatic failover
FALLBACK_MODELS = [
    "qwen/qwen3.8-27b",
    "openai/gpt-oss-120b",
    "openai/gpt-oss-20b",
]

_sync_client: Optional[httpx.Client] = None
_async_client: Optional[httpx.AsyncClient] = None

def _get_http_clients() -> tuple[httpx.Client, httpx.AsyncClient]:
    """Provides reusable HTTP clients with SSL verification resilience."""
    global _sync_client, _async_client
    if _sync_client is None:
        _sync_client = httpx.Client(verify=False)
    if _async_client is None:
        _async_client = httpx.AsyncClient(verify=False)
    return _sync_client, _async_client


class FallbackLoggingHandler(BaseCallbackHandler):
    """Logs when a primary model encounters rate-limiting or an error and triggers failover."""
    def on_llm_error(self, error: BaseException, **kwargs: Any) -> None:
        logger.warning(
            f"[LLM Failover Notice] Model invocation failed ({error}). "
            f"Instantly switching to fallback model..."
        )


def get_resilient_llm(temperature: float = 0.0, max_tokens: Optional[int] = None) -> Any:
    """
    Returns a ChatGroq LLM configured with automatic fallbacks in case of
    rate limiting (429), connection drops, or transient Groq API failures.
    """
    settings = get_settings()
    primary_model = settings.groq_model or "openai/gpt-oss-120b"
    sync_client, async_client = _get_http_clients()

    kwargs: dict[str, Any] = {
        "api_key": settings.groq_api_key,
        "temperature": temperature,
        "http_client": sync_client,
        "http_async_client": async_client,
        "callbacks": [FallbackLoggingHandler()],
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

