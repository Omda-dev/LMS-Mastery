"""
Resilient LLM Factory with automatic (API key × model) failover, multi-provider.

The chat pipeline must keep answering even when a key is rate-limited (429)
or the primary model errors. This module builds every candidate combination
of the available API keys and models across ALL configured providers
(Groq + Gemini), and rotates through them transparently on failure — the
caller never sees an error unless EVERY candidate fails.

Providers & keys:
- Groq:   GROQ_API_KEY, then GROQ_API_KEY_1, GROQ_API_KEY_2, ... (env and/or
          .env file; GROQ_API_KEYS=key1,key2 also accepted).
- Gemini: GEMINI_API_KEY, then GEMINI_API_KEY_1, GEMINI_API_KEY_2, ...
          (requires the optional `langchain-google-genai` package; when it is
          not installed the Gemini keys are skipped with a startup warning).

Models (all env-driven, nothing hardcoded):
- Groq:   GROQ_MODEL first, then GROQ_FALLBACK_MODELS (comma-separated) or
          the built-in FALLBACK_MODELS list.
- Gemini: GEMINI_MODEL first, then GEMINI_FALLBACK_MODELS (comma-separated).
          When neither is set and the Gemini client library is available, the
          model list is discovered from the API at startup.

On failure the next candidate is tried immediately (per-client SDK retry is
disabled so switching is instant, not "error message first"). A (provider,
key, model) pair that hits a rate limit is put on a cooldown
(GROQ_KEY_COOLDOWN_SECONDS / GEMINI_KEY_COOLDOWN_SECONDS) so subsequent
requests start with a healthy candidate. An invalid key (401/403) is disabled
for the process lifetime; a model the API no longer serves is dropped.
"""
from __future__ import annotations

import logging
import os
import re
import time
from typing import Any, Optional

import httpx
from langchain_groq import ChatGroq

from app.config import get_settings

logger = logging.getLogger(__name__)

# Built-in Groq model failover order (used when GROQ_FALLBACK_MODELS is unset).
FALLBACK_MODELS = [
    "qwen/qwen3.8-27b",
    "openai/gpt-oss-120b",
    "openai/gpt-oss-20b",
]

# Optional Gemini support: imported lazily so the service runs fine without
# the package installed (Groq-only deployments).
try:  # pragma: no cover - depends on environment
    from langchain_google_genai import ChatGoogleGenerativeAI
    _GEMINI_AVAILABLE = True
except Exception:  # ImportError or any import-time failure
    ChatGoogleGenerativeAI = None  # type: ignore[assignment]
    _GEMINI_AVAILABLE = False

# How long a (key, model) pair is deprioritised after a non-rate-limit
# transient failure (rate limits use GROQ_KEY_COOLDOWN_SECONDS instead).
_TRANSIENT_COOLDOWN_SECONDS = 5.0

# ---------------------------------------------------------------------------
# Pool state (process lifetime)
# ---------------------------------------------------------------------------

_KEYS_CACHE: Optional[list[str]] = None
_GEMINI_KEYS_CACHE: Optional[list[str]] = None
_GEMINI_MODELS_CACHE: Optional[list[str]] = None
_pair_cooldown_until: dict[tuple[str, str, str], float] = {}
_dead_keys: dict[str, set[str]] = {'groq': set(), 'gemini': set()}
_dead_models: dict[str, set[str]] = {'groq': set(), 'gemini': set()}

# Reusable HTTP clients with SSL verification resilience (unchanged behaviour).
_sync_client: Optional[httpx.Client] = None
_async_client: Optional[httpx.AsyncClient] = None


def _get_http_clients() -> tuple[httpx.Client, httpx.AsyncClient]:
    global _sync_client, _async_client
    if _sync_client is None:
        _sync_client = httpx.Client(verify=False)
    if _async_client is None:
        _async_client = httpx.AsyncClient(verify=False)
    return _sync_client, _async_client


def _mask(key: str) -> str:
    return f"***{key[-4:]}" if key else "***"


def _env_file_gemini_values() -> dict[str, str]:
    """Gemini-related entries from the .env file (same rules as Groq's)."""
    values: dict[str, str] = {}
    try:
        from dotenv import dotenv_values
        for name, value in (dotenv_values(".env") or {}).items():
            if (
                isinstance(name, str)
                and isinstance(value, str)
                and value.strip()
                and name.startswith("GEMINI_")
            ):
                values[name] = value.strip()
    except Exception as e:
        logger.debug("Could not read .env for Gemini keys: %s", e)
    return values


def _env_file_groq_values() -> dict[str, str]:
    """
    Groq-related entries from the .env file.

    pydantic-settings reads .env WITHOUT exporting it to os.environ, so the
    numbered keys (GROQ_API_KEY_1, ...) must also be read from the file.
    Real environment variables take precedence over file values.
    """
    values: dict[str, str] = {}
    try:
        from dotenv import dotenv_values
        for name, value in (dotenv_values(".env") or {}).items():
            if (
                isinstance(name, str)
                and isinstance(value, str)
                and value.strip()
                and name.startswith("GROQ_")
            ):
                values[name] = value.strip()
    except Exception as e:  # dotenv missing / file unreadable — env vars still work
        logger.debug("Could not read .env for extra Groq keys: %s", e)
    return values


def _numbered_keys(env_prefix: str) -> list[str]:
    """
    Numbered keys for a provider prefix, from real environment variables and
    the .env file (pydantic-settings reads .env without exporting it, so the
    numbered entries must be read from the file too). Env vars take precedence.
    Returns values in numeric order, de-duplicated.
    """
    pattern = re.compile(rf"^{re.escape(env_prefix)}(\d+)$")
    numbered: dict[int, str] = {}
    file_vals = _env_file_groq_values() if env_prefix.startswith("GROQ") else _env_file_gemini_values()
    for source in (os.environ, file_vals):
        for name, value in source.items():
            match = pattern.match(name) if isinstance(name, str) else None
            if match and isinstance(value, str) and value.strip():
                numbered[int(match.group(1))] = value.strip()
    return [value for _, value in sorted(numbered.items())]


def _load_groq_keys() -> list[str]:
    """
    Ordered, de-duplicated list of Groq API keys:
    GROQ_API_KEY, GROQ_API_KEY_1, GROQ_API_KEY_2, ... (env first, then .env).
    """
    global _KEYS_CACHE
    if _KEYS_CACHE is not None:
        return _KEYS_CACHE

    settings = get_settings()
    file_vals = _env_file_groq_values()

    candidates: list[str] = []
    if settings.groq_api_key:
        candidates.append(settings.groq_api_key.strip())

    candidates.extend(_numbered_keys("GROQ_API_KEY_"))

    # GROQ_API_KEYS=key1,key2,... convenience form.
    for source_val in (os.environ.get("GROQ_API_KEYS"), file_vals.get("GROQ_API_KEYS")):
        if source_val:
            for part in source_val.split(","):
                if part.strip():
                    candidates.append(part.strip())

    keys: list[str] = []
    for key in candidates:
        if key and key not in keys:
            keys.append(key)

    _KEYS_CACHE = keys
    logger.info(
        "[LLM Pool] %d Groq API key(s) loaded: %s",
        len(keys), ", ".join(_mask(k) for k in keys) or "(none)",
    )
    return keys


def reset_key_pool_cache() -> None:
    """Forget cached keys/cooldowns (used by tests; call after .env changes)."""
    global _KEYS_CACHE, _GEMINI_KEYS_CACHE, _GEMINI_MODELS_CACHE
    _KEYS_CACHE = None
    _GEMINI_KEYS_CACHE = None
    _GEMINI_MODELS_CACHE = None
    _pair_cooldown_until.clear()
    _dead_keys['groq'].clear()
    _dead_keys['gemini'].clear()
    _dead_models['groq'].clear()
    _dead_models['gemini'].clear()


def _load_gemini_keys() -> list[str]:
    """GEMINI_API_KEY, then GEMINI_API_KEY_1..N (env + .env). De-duplicated."""
    global _GEMINI_KEYS_CACHE
    if _GEMINI_KEYS_CACHE is not None:
        return _GEMINI_KEYS_CACHE

    settings = get_settings()
    file_vals = _env_file_gemini_values()
    candidates: list[str] = []
    if settings.gemini_api_key:
        candidates.append(settings.gemini_api_key.strip())
    candidates.extend(_numbered_keys("GEMINI_API_KEY_"))
    for source_val in (os.environ.get("GEMINI_API_KEYS"), file_vals.get("GEMINI_API_KEYS")):
        if source_val:
            for part in source_val.split(","):
                if part.strip():
                    candidates.append(part.strip())

    keys: list[str] = []
    for key in candidates:
        if key and key not in keys:
            keys.append(key)
    _GEMINI_KEYS_CACHE = keys
    if keys and not _GEMINI_AVAILABLE:
        logger.warning(
            "[LLM Pool] %d Gemini key(s) configured but 'langchain-google-genai' "
            "is not installed — Gemini candidates disabled. pip install "
            "langchain-google-genai to enable them.", len(keys),
        )
    elif keys:
        logger.info(
            "[LLM Pool] %d Gemini API key(s) loaded: %s",
            len(keys), ", ".join(_mask(k) for k in keys),
        )
    return keys


def _candidate_models() -> list[str]:
    """Primary Groq model first, then configured/built-in fallback models."""
    settings = get_settings()
    primary = (settings.groq_model or "openai/gpt-oss-120b").strip()
    raw = settings.groq_fallback_models
    fallbacks = (
        [m.strip() for m in raw.split(",") if m.strip()]
        if raw else list(FALLBACK_MODELS)
    )
    models = [primary]
    for model in fallbacks:
        if model and model not in models:
            models.append(model)
    return models


def _gemini_models() -> list[str]:
    """
    Gemini candidate models: GEMINI_MODEL first, GEMINI_FALLBACK_MODELS next,
    or API discovery when neither is set (requires the client library). An
    empty result disables the Gemini provider entirely.
    """
    global _GEMINI_MODELS_CACHE
    if _GEMINI_MODELS_CACHE is not None:
        return _GEMINI_MODELS_CACHE

    settings = get_settings()
    primary = (settings.gemini_model or "").strip()
    raw = settings.gemini_fallback_models
    fallbacks = [m.strip() for m in raw.split(",") if m.strip()] if raw else []

    models = [primary] if primary else []
    for model in fallbacks:
        if model and model not in models:
            models.append(model)

    if not models and _GEMINI_AVAILABLE:
        models = _discover_gemini_models()

    _GEMINI_MODELS_CACHE = models
    if models:
        logger.info("[LLM Pool] Gemini models: %s", models)
    return models


def _discover_gemini_models() -> list[str]:
    """
    Query the Gemini API for models that support generateContent. Runs once,
    only when GEMINI_MODEL / GEMINI_FALLBACK_MODELS are unset. Never raises.
    """
    try:
        import google.generativeai as genai
        settings = get_settings()
        genai.configure(api_key=settings.gemini_api_key)
        found = []
        for model in genai.list_models():
            if "generateContent" in getattr(model, "supported_generation_methods", []):
                # Strip the 'models/' prefix ChatGoogleGenerativeAI expects dropped.
                found.append(model.name.split("/")[-1])
        # Deterministic preference: newer/known families first, then anything else.
        priority = [m for m in (
            "gemini-2.5-flash", "gemini-2.5-flash-lite", "gemini-2.5-pro",
            "gemini-2.0-flash", "gemini-2.0-flash-lite",
        ) if m in found]
        rest = sorted(m for m in found if m not in priority)
        models = priority + rest
        logger.info("[LLM Pool] Discovered %d Gemini model(s) via API.", len(models))
        return models
    except Exception as e:
        logger.warning("[LLM Pool] Gemini model discovery failed: %s", e)
        return []


def _ordered_candidates() -> list[tuple[str, str, str]]:
    """
    (provider, key, model) tuples, healthy candidates first. Cooling pairs are
    tried last (earliest cooldown expiry first) so a rate-limited key is never
    the first thing a new request hits. Groq candidates come before Gemini
    ones (Gemini is the extra resilience layer, not the primary path).
    """
    pairs: list[tuple[str, str, str]] = []
    groq_keys = [k for k in _load_groq_keys() if k not in _dead_keys['groq']]
    for key in groq_keys:
        for model in _candidate_models():
            if model not in _dead_models['groq']:
                pairs.append(('groq', key, model))
    if _GEMINI_AVAILABLE:
        gemini_keys = [k for k in _load_gemini_keys() if k not in _dead_keys['gemini']]
        for key in gemini_keys:
            for model in _gemini_models():
                if model not in _dead_models['gemini']:
                    pairs.append(('gemini', key, model))

    now = time.time()

    def sort_key(candidate: tuple[str, str, str]) -> tuple:
        until = _pair_cooldown_until.get(candidate, 0.0)
        cooling = until > now
        index = pairs.index(candidate)
        return (1 if cooling else 0, until, index)

    return sorted(pairs, key=sort_key)


def _record_failure(provider: str, key: str, model: str, err: BaseException) -> None:
    """Classify a candidate failure and update the pool state accordingly."""
    name = type(err).__name__
    msg = str(err).lower()
    now = time.time()

    if (
        name in ("AuthenticationError", "PermissionDeniedError")
        or "unauthorized" in msg
        or "invalid api key" in msg
        or "api key not valid" in msg
        or "401" in msg
        or "403" in msg
    ):
        _dead_keys[provider].add(key)
        logger.error(
            "[LLM Pool] %s API key %s rejected (%s) — disabled for this process.",
            provider.upper(), _mask(key), name,
        )
        return

    cooldown_setting = (
        get_settings().groq_key_cooldown_seconds
        if provider == 'groq'
        else get_settings().gemini_key_cooldown_seconds
    )
    if name == "RateLimitError" or "rate limit" in msg or "429" in msg or (
        "resource_exhausted" in msg
    ):
        _pair_cooldown_until[(provider, key, model)] = now + cooldown_setting
        logger.warning(
            "[LLM Pool] Rate limit on %s / %s / %s — cooling down for %ss.",
            provider, _mask(key), model, cooldown_setting,
        )
        return

    if (
        "decommission" in msg
        or "model_not_found" in msg
        or "not found for api version" in msg
        or ("does not exist" in msg and "model" in msg)
        or "is not supported" in msg
        or "404" in msg
    ):
        _dead_models[provider].add(model)
        logger.warning(
            "[LLM Pool] %s model %s unavailable (%.120s) — dropped from the pool.",
            provider.upper(), model, str(err),
        )
        return

    # Any other transient failure: brief cooldown so the rest of this call's
    # rotation proceeds and the pair isn't re-picked first next time.
    _pair_cooldown_until[(provider, key, model)] = now + _TRANSIENT_COOLDOWN_SECONDS


class ResilientGroq:
    """
    Minimal drop-in replacement for the ChatGroq/ChatGoogleGenerativeAI
    runnables used across this app (supports .invoke and .ainvoke). Holds the
    (provider, API key × model) candidate pool and rotates transparently on
    failure.
    """

    def __init__(self, temperature: float = 0.0, max_tokens: Optional[int] = None):
        self._temperature = temperature
        self._max_tokens = max_tokens
        self._clients: dict[tuple[str, str, str], Any] = {}

    def _client_for(self, provider: str, key: str, model: str) -> Any:
        cache_key = (provider, key, model)
        client = self._clients.get(cache_key)
        if client is None:
            if provider == 'gemini':
                client = ChatGoogleGenerativeAI(  # type: ignore[misc]
                    model=model,
                    google_api_key=key,
                    temperature=self._temperature,
                    max_output_tokens=self._max_tokens,
                )
            else:
                sync_client, async_client = _get_http_clients()
                kwargs: dict[str, Any] = {
                    "api_key": key,
                    "temperature": self._temperature,
                    "http_client": sync_client,
                    "http_async_client": async_client,
                    "max_retries": 0,  # fail fast — the pool owns retry/rotation
                }
                if self._max_tokens:
                    kwargs["max_tokens"] = self._max_tokens
                # Reasoning models (gpt-oss-*) emit a hidden scratchpad channel;
                # without 'hidden' it can leak into .content when the token cap
                # truncates it (observed in production).
                if model.startswith("openai/gpt-oss"):
                    kwargs["reasoning_format"] = "hidden"
                client = ChatGroq(model=model, **kwargs)
            self._clients[cache_key] = client
        return client

    async def ainvoke(self, messages: Any, **kwargs: Any) -> Any:
        candidates = _ordered_candidates()
        if not candidates:
            raise RuntimeError(
                "No LLM API keys configured (GROQ_API_KEY / GROQ_API_KEY_1..N "
                "or GEMINI_API_KEY / GEMINI_API_KEY_1..N)."
            )
        last_error: Optional[BaseException] = None
        for provider, key, model in candidates:
            try:
                return await self._client_for(provider, key, model).ainvoke(messages, **kwargs)
            except Exception as err:
                last_error = err
                _record_failure(provider, key, model, err)
                logger.warning(
                    "[LLM Failover] %s / %s / %s failed (%s) — switching automatically...",
                    provider, _mask(key), model, type(err).__name__,
                )
        logger.error("[LLM Failover] All %d candidate(s) failed — giving up.", len(candidates))
        assert last_error is not None
        raise last_error

    def invoke(self, messages: Any, **kwargs: Any) -> Any:
        candidates = _ordered_candidates()
        if not candidates:
            raise RuntimeError(
                "No LLM API keys configured (GROQ_API_KEY / GROQ_API_KEY_1..N "
                "or GEMINI_API_KEY / GEMINI_API_KEY_1..N)."
            )
        last_error: Optional[BaseException] = None
        for provider, key, model in candidates:
            try:
                return self._client_for(provider, key, model).invoke(messages, **kwargs)
            except Exception as err:
                last_error = err
                _record_failure(provider, key, model, err)
                logger.warning(
                    "[LLM Failover] %s / %s / %s failed (%s) — switching automatically...",
                    provider, _mask(key), model, type(err).__name__,
                )
        logger.error("[LLM Failover] All %d candidate(s) failed — giving up.", len(candidates))
        assert last_error is not None
        raise last_error


def get_resilient_llm(temperature: float = 0.0, max_tokens: Optional[int] = None) -> ResilientGroq:
    """
    Returns an LLM with automatic failover across all configured Groq API
    keys and models. Drop-in for the previously returned ChatGroq fallback
    chain: callers keep using .ainvoke(...) / .invoke(...) unchanged.
    """
    return ResilientGroq(temperature=temperature, max_tokens=max_tokens)
