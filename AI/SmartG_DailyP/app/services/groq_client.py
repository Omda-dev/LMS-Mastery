import os
import json
import logging
import urllib.request
import urllib.error
from typing import Dict, Any, Optional

from app.config import settings

logger = logging.getLogger(__name__)

FALLBACK_MODELS = [
    "openai/gpt-oss-20b",
    "qwen/qwen3.8-27b",
    "groq/compound-mini"
]

class GroqClient:
    """
    Groq AI Gateway Client with multi-model fallback chain,
    rate limit recovery, and structured JSON output validation.
    """

    @classmethod
    def generate_json(
        cls,
        system_prompt: str,
        user_prompt: str,
        model: Optional[str] = None,
        temperature: Optional[float] = None
    ) -> Optional[Dict[str, Any]]:
        """
        Calls Groq API chat completions with JSON mode.
        Returns parsed JSON dict or None on complete failure.
        """
        api_key = settings.GROQ_API_KEY
        if not api_key:
            logger.warning("[Groq] No GROQ_API_KEY provided; using deterministic structured generator.")
            return None

        primary_model = model or settings.GROQ_MODEL
        candidate_models = [primary_model] + [m for m in FALLBACK_MODELS if m != primary_model]
        temp = temperature if temperature is not None else settings.GROQ_TEMPERATURE
        url = "https://api.groq.com/openai/v1/chat/completions"

        headers = {
            "Authorization": f"Bearer {api_key}",
            "Content-Type": "application/json",
            "User-Agent": "MasteryAI/1.0"
        }

        for candidate_model in candidate_models:
            payload = {
                "model": candidate_model,
                "messages": [
                    {"role": "system", "content": system_prompt},
                    {"role": "user", "content": user_prompt}
                ],
                "response_format": {"type": "json_object"},
                "temperature": temp,
                "max_tokens": settings.GROQ_MAX_TOKENS
            }

            try:
                logger.info(f"[Groq] Attempting generation with model '{candidate_model}'...")
                req = urllib.request.Request(
                    url,
                    data=json.dumps(payload).encode("utf-8"),
                    headers=headers,
                    method="POST"
                )
                with urllib.request.urlopen(req, timeout=30) as response:
                    body = response.read().decode("utf-8")
                    res_data = json.loads(body)
                    content = res_data["choices"][0]["message"]["content"]
                    parsed = json.loads(content)
                    logger.info(f"[Groq] Successfully generated structured JSON via model '{candidate_model}'!")
                    return parsed

            except urllib.error.HTTPError as e:
                err_body = e.read().decode("utf-8") if hasattr(e, "read") else ""
                logger.warning(f"[Groq] HTTPError {e.code} on model '{candidate_model}': {e.reason} - {err_body[:200]}")
                continue
            except Exception as e:
                logger.warning(f"[Groq] Error on model '{candidate_model}': {e}")
                continue

        logger.error("[Groq] All candidate models in fallback chain failed.")
        return None

