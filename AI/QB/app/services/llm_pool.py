"""
Resilient multi-provider LLM pool for the Question Bank service.

Wraps Groq AND Gemini with a (provider x API key x model) candidate pool and
transparent failover: on a 429 rate limit, timeout, network error, dead model,
or bad key, the very same logical request is retried on the next candidate
inside the same call — callers never see the error unless every candidate
fails. Candidate order: all Groq keys/models first, then all Gemini.

Key sources per provider (order = priority):
    1. GROQ_API_KEY / GEMINI_API_KEY          — primary
    2. GROQ_API_KEY_1..N / GEMINI_API_KEY_1..N — failover (process env first,
       then the [TEMPLATE] section of this service's .env — QB ships its env
       template under that header)
Duplicates and empty values are dropped. Keys from *different* accounts are
what make 429 failover meaningful (limits are per organization/project).

Model ordering per key: GROQ_MODEL / GEMINI_MODEL first, then
GROQ_FALLBACK_MODELS / GEMINI_FALLBACK_MODELS (comma-separated). If no Gemini
model is configured, available models are discovered from the Gemini API and
known fast families are ordered first. Rate-limited (key, model) pairs are put
on a cooldown so later requests start healthy; 401/403 keys are disabled for
the process lifetime; decommissioned/unknown models are dropped from the pool.

Usage:
    from app.services.llm_pool import get_resilient_llm
    client = get_resilient_llm()
    completion = client.chat_completion(
        messages=[{"role": "system", "content": ...},
                  {"role": "user", "content": ...}],
        temperature=0.1,
        max_tokens=4000,
        response_format={"type": "json_object"},   # optional
    )
Gemini results are adapted to the OpenAI/Groq completion shape
(``completion.choices[0].message.content``) so every existing call site works
unchanged. The Groq SDK's own retry loop is disabled (max_retries=0) so
switching to the next candidate is immediate.
"""
from __future__ import annotations

import logging
import os
import time
from pathlib import Path
from typing import Any, Dict, Iterator, List, Optional, Tuple

from groq import Groq

from app.config import settings

logger = logging.getLogger(__name__)

_ENV_PATH = Path(__file__).resolve().parents[2] / ".env"

# Conservative, env-overridable model fallback for Groq (preserves the
# historical hardcoded behaviour of QB's call sites).
GROQ_BUILTIN_FALLBACK_MODELS = ["qwen/qwen3.8-27b", "openai/gpt-oss-20b", "llama-3.3-70b-versatile"]
# Known-good Gemini families, ordered fast/cheap first (used when the account
# exposes them; anything else discovered is appended after these).
GEMINI_PREFERRED_ORDER = [
    "gemini-2.5-flash", "gemini-2.0-flash", "gemini-2.5-flash-lite", "gemini-2.5-pro",
]


# ---------------------------------------------------------------------------
# Env loading (process env first, then the [TEMPLATE] section of .env)
# ---------------------------------------------------------------------------

def _scan_env_file() -> Dict[str, str]:
    """Parse .env including the [TEMPLATE] section QB documents its vars in."""
    found: Dict[str, str] = {}
    try:
        if _ENV_PATH.exists():
            for raw in _ENV_PATH.read_text(encoding="utf-8", errors="ignore").splitlines():
                line = raw.strip()
                if line.startswith("[") and line.endswith("]"):
                    continue  # section header — vars inside are read the same way
                if "=" in line and not line.startswith("#"):
                    k, _, v = line.partition("=")
                    found.setdefault(k.strip(), v.strip())
    except Exception as e:
        logger.debug("llm_pool: could not scan .env: %s", e)
    return found


def _load_provider_keys(prefix: str) -> List[str]:
    """Collect PREFIX + PREFIX_1..N from env and the [TEMPLATE] .env section.

    Order = priority; duplicates/empties dropped; numeric suffixes sort
    numerically (_10 after _9, not after _1). Gaps in numbering are fine.
    """
    file_vars = _scan_env_file()

    def _get(name: str) -> str:
        v = os.environ.get(name)
        return v.strip() if (v and v.strip()) else file_vars.get(name, "").strip()

    keys: List[str] = []
    primary = _get(f"{prefix}_API_KEY")
    if primary:
        keys.append(primary)

    numbered: List[Tuple[int, str]] = []
    names = set(os.environ.keys()) | {k for k in file_vars}
    for name in names:
        if name.startswith(f"{prefix}_API_KEY_"):
            suffix = name[len(f"{prefix}_API_KEY_"):]
            if suffix.isdigit():
                val = _get(name)
                if val:
                    numbered.append((int(suffix), val))
    for _, val in sorted(numbered, key=lambda t: t[0]):
        if val not in keys:
            keys.append(val)
    return keys


def _load_models(default: str, fallback_csv: str, builtin: Optional[List[str]]) -> List[str]:
    """Primary model first, then fallbacks (env list, else builtin), deduped."""
    models: List[str] = []
    for m in [default] + [x.strip() for x in (fallback_csv or "").split(",") if x.strip()] + list(builtin or []):
        if m and m not in models:
            models.append(m)
    return models


def _mask_key(key: str) -> str:
    return f"***{key[-4:]}" if len(key) > 8 else "***"


def _classify_failure(exc: Exception) -> str:
    """Classify a provider failure to decide the failover action."""
    s = str(exc).lower()
    status = getattr(exc, "status_code", None)
    code = getattr(exc, "code", None)
    for candidate in (status, code):
        try:
            status = int(candidate) if candidate is not None else None
            if status:
                break
        except (TypeError, ValueError):
            status = None
    if status == 429 or "429" in s or "rate limit" in s or "rate_limit" in s or "resource_exhausted" in s or "too many requests" in s:
        return "rate_limit"
    if status in (401, 403) or "401" in s or "403" in s or "invalid api key" in s or "api key not valid" in s or "invalid_api_key" in s or "unauthorized" in s or "authentication" in s:
        return "auth"
    if ("model_not_found" in s or "decommissioned" in s or "unsupported model" in s
            or "no longer supported" in s or "invalid model" in s
            or "is not found" in s or "does not exist" in s or "not supported" in s):
        return "model"
    if "timed out" in s or "timeout" in s or "deadline" in s:
        return "timeout"
    if "connection" in s or "network" in s or "unreachable" in s or "ssl" in s or "dns" in s:
        return "network"
    return "transient"


class _KeyState:
    __slots__ = ("cool_until", "disabled")

    def __init__(self) -> None:
        self.cool_until: float = 0.0
        self.disabled: bool = False


class _Provider:
    """One provider's key/model inventory plus per-key health."""

    def __init__(self, name: str, keys: List[str], models: List[str]) -> None:
        self.name = name
        self.keys = keys
        self.models = models
        self.states = [_KeyState() for _ in keys]
        self.dead_models: set[str] = set()
        self.cursor = 0  # round-robin offset across keys

    @property
    def healthy_keys(self) -> List[int]:
        now = time.time()
        out = []
        n = len(self.keys)
        for offset in range(n):
            ki = (self.cursor + offset) % n
            st = self.states[ki]
            if st.disabled:
                continue
            if st.cool_until > now:
                logger.debug(
                    "[LLM Pool] %s key %s cooling down %.0fs more — skipping.",
                    self.name, _mask_key(self.keys[ki]), st.cool_until - now,
                )
                continue
            out.append(ki)
        return out

    def rotate(self) -> None:
        if self.keys:
            self.cursor = (self.cursor + 1) % len(self.keys)

    def active_models(self, model_override: Optional[str]) -> List[str]:
        if model_override:
            ordered = [model_override] + [m for m in self.models if m != model_override]
            return [m for m in ordered if m not in self.dead_models]
        return [m for m in self.models if m not in self.dead_models]


# ---------------------------------------------------------------------------
# Provider call adapters — each returns the OpenAI/Groq completion shape
# ---------------------------------------------------------------------------

class _FakeCompletion:
    """Adapts a Gemini response to completion.choices[0].message.content."""

    def __init__(self, text: str) -> None:
        msg = type("Msg", (), {"content": text})
        self.choices = [type("Choice", (), {"message": msg})()]


def _call_groq(key: str, model: str, messages: List[Dict[str, Any]], temperature: float,
               max_tokens: int, response_format: Optional[Dict[str, Any]], kwargs: Dict[str, Any],
               insecure_tls: bool) -> Any:
    client_kwargs: Dict[str, Any] = {"api_key": key, "max_retries": 0}
    if insecure_tls:
        import httpx
        client_kwargs["http_client"] = httpx.Client(verify=False, timeout=30.0)
    client = Groq(**client_kwargs)
    payload: Dict[str, Any] = {
        "model": model, "messages": messages,
        "temperature": temperature, "max_tokens": max_tokens,
    }
    if response_format:
        payload["response_format"] = response_format
    payload.update(kwargs)
    completion = client.chat.completions.create(**payload)
    if completion and getattr(completion, "choices", None):
        return completion
    raise RuntimeError("Empty completion returned by Groq")


def _call_gemini(key: str, model: str, messages: List[Dict[str, Any]], temperature: float,
                 max_tokens: int, response_format: Optional[Dict[str, Any]], kwargs: Dict[str, Any],
                 insecure_tls: bool) -> Any:
    from google import genai
    from google.genai import types

    client_kwargs: Dict[str, Any] = {"api_key": key}
    try:
        client_kwargs["http_options"] = types.HttpOptions(timeout=120_000)  # ms
    except Exception:
        client_kwargs.pop("http_options", None)
    client = genai.Client(**client_kwargs)

    system_parts = [str(m.get("content") or "") for m in messages if m.get("role") == "system"]
    user_parts = [str(m.get("content") or "") for m in messages if m.get("role") != "system"]
    config = types.GenerateContentConfig(
        system_instruction="\n\n".join(p for p in system_parts if p) or None,
        temperature=temperature,
        max_output_tokens=max_tokens,
        response_mime_type="application/json" if response_format else None,
    )
    resp = client.models.generate_content(
        model=model, contents="\n\n".join(p for p in user_parts if p), config=config,
    )
    text = getattr(resp, "text", None)
    if not (text or "").strip():
        try:
            text = resp.candidates[0].content.parts[0].text  # type: ignore[attr-defined]
        except Exception:
            text = ""
    if not (text or "").strip():
        raise RuntimeError("Empty completion returned by Gemini")
    return _FakeCompletion(str(text))


_PROVIDERS: Dict[str, Any] = {
    "groq": _call_groq,
    "gemini": _call_gemini,
}


def _discover_gemini_models(sample_key: str) -> List[str]:
    """Ask the Gemini API which models this key can actually use."""
    try:
        from google import genai
        client = genai.Client(api_key=sample_key)
        names: List[str] = []
        for m in client.models.list():
            name = (getattr(m, "name", "") or "").replace("models/", "")
            if not name.startswith("gemini"):
                continue
            actions = getattr(m, "supported_actions", None) or getattr(m, "supported_generation_methods", None)
            if actions and "generateContent" not in actions:
                continue
            if name not in names:
                names.append(name)
        ordered = [n for n in GEMINI_PREFERRED_ORDER if n in names]
        ordered += [n for n in names if n not in ordered]
        return ordered[:5]
    except Exception as e:
        logger.warning("[LLM Pool] Gemini model discovery failed (%s) — Gemini disabled this process.", str(e)[:120])
        return []


# ---------------------------------------------------------------------------
# The pool
# ---------------------------------------------------------------------------

class ResilientLLMPool:
    """Drop-in resilient chat-completions client across Groq and Gemini."""

    def __init__(
        self,
        temperature: Optional[float] = None,
        max_tokens: Optional[int] = None,
    ) -> None:
        self._cooldown = max(1, int(getattr(settings, "GROQ_KEY_COOLDOWN_SECONDS", 60)))
        self._temperature = settings.GROQ_TEMPERATURE if temperature is None else temperature
        self._max_tokens = settings.GROQ_MAX_TOKENS if max_tokens is None else max_tokens
        self._insecure_tls = os.getenv("GROQ_INSECURE_TLS", "").lower() in ("1", "true", "yes")

        self.providers: List[_Provider] = []

        groq_keys = _load_provider_keys("GROQ")
        if groq_keys:
            groq_models = _load_models(
                settings.GROQ_MODEL,
                getattr(settings, "GROQ_FALLBACK_MODELS", "") or "",
                GROQ_BUILTIN_FALLBACK_MODELS,
            )
            self.providers.append(_Provider("groq", groq_keys, groq_models))
        else:
            logger.warning("[LLM Pool] No Groq API keys configured.")

        gemini_keys = _load_provider_keys("GEMINI")
        if gemini_keys:
            gemini_default = getattr(settings, "GEMINI_MODEL", "") or ""
            gemini_models = _load_models(
                gemini_default,
                getattr(settings, "GEMINI_FALLBACK_MODELS", "") or "",
                None,
            )
            if not gemini_models:
                gemini_models = _discover_gemini_models(gemini_keys[0])
            if gemini_models:
                self.providers.append(_Provider("gemini", gemini_keys, gemini_models))
            else:
                logger.warning("[LLM Pool] Gemini keys present but no usable models — Gemini skipped.")
        else:
            logger.info("[LLM Pool] No Gemini keys configured — Groq-only pool.")

        if not self.providers:
            raise RuntimeError(
                "No LLM API keys configured. Set GROQ_API_KEY (and optionally "
                "GROQ_API_KEY_1..N / GEMINI_API_KEY / GEMINI_API_KEY_1..N) in the "
                "environment or the [TEMPLATE] section of .env."
            )

        for p in self.providers:
            logger.info(
                "[LLM Pool] %s: %d key(s) [%s] | %d model(s): %s",
                p.name, len(p.keys), ", ".join(_mask_key(k) for k in p.keys),
                len(p.models), ", ".join(p.models),
            )

    # ------------------------------------------------------------------
    def _candidates(self, model_override: Optional[str]) -> Iterator[Tuple[_Provider, int, str]]:
        """Yield (provider, key_index, model) across all healthy providers."""
        for p in self.providers:
            models = p.active_models(model_override)
            if not models:
                continue
            for ki in p.healthy_keys:
                for m in models:
                    yield p, ki, m
            p.rotate()

    def _mark_failure(self, p: _Provider, ki: int, model: str, kind: str, exc: Exception) -> None:
        mask = _mask_key(p.keys[ki])
        if kind == "rate_limit":
            p.states[ki].cool_until = time.time() + self._cooldown
            logger.warning(
                "[LLM Pool] Rate limit on %s %s / %s — cooling down for %ss. Switching automatically...",
                p.name, mask, model, self._cooldown,
            )
        elif kind == "auth":
            p.states[ki].disabled = True
            logger.error(
                "[LLM Pool] Invalid %s API key %s (401/403) — disabled for process lifetime.",
                p.name, mask,
            )
        elif kind == "model":
            p.dead_models.add(model)
            logger.warning(
                "[LLM Pool] %s model %s unavailable/decommissioned — dropped from the pool.",
                p.name, model,
            )
        else:
            logger.warning(
                "[LLM Pool] %s failure on %s %s / %s — switching automatically. (%s)",
                kind, p.name, mask, model, str(exc)[:160],
            )

    # ------------------------------------------------------------------
    def chat_completion(
        self,
        messages: List[Dict[str, Any]],
        temperature: Optional[float] = None,
        max_tokens: Optional[int] = None,
        model: Optional[str] = None,
        response_format: Optional[Dict[str, Any]] = None,
        **kwargs: Any,
    ) -> Any:
        """Run one chat completion with transparent provider x key x model failover."""
        temp = self._temperature if temperature is None else temperature
        toks = self._max_tokens if max_tokens is None else max_tokens

        failures: List[str] = []
        tried = 0
        for p, ki, m in self._candidates(model):
            tried += 1
            try:
                return _PROVIDERS[p.name](
                    key=p.keys[ki], model=m, messages=messages,
                    temperature=temp, max_tokens=toks,
                    response_format=response_format, kwargs=kwargs,
                    insecure_tls=self._insecure_tls,
                )
            except Exception as e:
                kind = _classify_failure(e)
                self._mark_failure(p, ki, m, kind, e)
                failures.append(f"{p.name}/{_mask_key(p.keys[ki])}/{m}: {kind}")

        raise RuntimeError(
            f"All LLM key x model candidates failed ({tried} tried): {'; '.join(failures)}"
        )


# Backwards-compatible name (the pool is no longer Groq-only).
ResilientGroqPool = ResilientLLMPool

# Module-level singleton — one pool per process, shared state (cooldowns,
# disabled keys, dead models) must persist across requests.
_pool: Optional[ResilientLLMPool] = None


def get_resilient_llm() -> ResilientLLMPool:
    """Return the process-wide resilient LLM pool (created on first use)."""
    global _pool
    if _pool is None:
        _pool = ResilientLLMPool()
    return _pool


def reset_pool() -> None:
    """Test hook: drop the singleton so the next call rebuilds it."""
    global _pool
    _pool = None
