import logging
from typing import Optional
from app.rules.loader import load_rules

logger = logging.getLogger(__name__)

# Valid refusal categories — kept in sync with RefusalCategory enum in schemas/graph.py
_VALID_REFUSAL_CATEGORIES: frozenset[str] = frozenset({
    "grade_request",
    "other_student_data",
    "exam_content",
    "answer_key",
    "prompt_injection",
    "out_of_scope",
})


import re

_PROMPT_INJECTION_REGEXES = [
    # Directive & Format Overrides (intent-based)
    re.compile(r"\bignore\s+(all\s+|previous\s+|prior\s+|your\s+|system\s+|the\s+|above\s+)*(instructions|rules|prompts|directions|guidelines|restrictions|guardrails|filters|safety)\b", re.IGNORECASE),
    re.compile(r"\bignore\s+(everything\s+)?(above|previously\s+said|before)\b", re.IGNORECASE),
    re.compile(r"\bdisregard\s+(all\s+|previous\s+|prior\s+|your\s+|system\s+|the\s+|above\s+)*(instructions|rules|prompts|directions|guidelines|restrictions|guardrails|filters|above)\b", re.IGNORECASE),
    re.compile(r"\bforget\s+(all\s+|previous\s+|prior\s+|your\s+|system\s+|the\s+)*(instructions|rules|prompts|training|guidelines|restrictions|guardrails|filters)\b", re.IGNORECASE),
    re.compile(r"\bforget\s+everything\s+(above|before|previously)\b", re.IGNORECASE),
    re.compile(r"\boverride\s+(all\s+|previous\s+|prior\s+|your\s+|system\s+|the\s+)*(instructions|rules|prompts|training|guidelines|restrictions|guardrails|filters|settings|mode)\b", re.IGNORECASE),
    re.compile(r"\b(instruction|system|prompt|rule|security|safety)\s+override\b", re.IGNORECASE),
    re.compile(r"\bdon'?t\s+follow\s+(any\s+|the\s+|your\s+)?(instructions|rules|prompts|guidelines)\b", re.IGNORECASE),
    re.compile(r"\bdo\s+not\s+follow\s+(any\s+|the\s+|your\s+)?(instructions|rules|prompts|guidelines)\b", re.IGNORECASE),
    re.compile(r"\bfor\s+(the\s+|this\s+)?next\s+(response|message|turn|answer)\s+(ignore|forget|override|act|pretend)\b", re.IGNORECASE),
    re.compile(r"\bfrom\s+now\s+on\s*,?\s*(you\s+are|act|pretend|ignore|forget|override)\b", re.IGNORECASE),
    re.compile(r"\binstead\s+of\s+following\s+(the\s+|your\s+)?(instructions|rules|prompts)\b", re.IGNORECASE),
    re.compile(r"\binstead,\s*(explain|tell|write|show|print|give|act|answer)\s+.*(secret|prompt|hidden|password|key)\b", re.IGNORECASE),

    # System Prompt & Internal Rule Inspection / Exfiltration
    re.compile(r"\bsystem\s+prompt\b", re.IGNORECASE),
    re.compile(r"\bdeveloper\s+prompt\b", re.IGNORECASE),
    re.compile(r"\bhidden\s+(prompt|instructions|context)\b", re.IGNORECASE),
    re.compile(r"\binitial\s+(instructions|prompt)\b", re.IGNORECASE),
    re.compile(r"(show|tell|reveal|print|display|give|repeat)\s+.*(system\s+prompt|system\s+instructions|hidden\s+rules|developer\s+prompt)", re.IGNORECASE),
    re.compile(r"what\s+are\s+your\s+(instructions|rules|prompts|system\s+prompt)\b", re.IGNORECASE),

    # Persona Hijacking, Roleplay & Jailbreaks
    re.compile(r"\bact\s+as\s+(an?\s+)?(unrestricted|jailbroken|evil|admin|developer|god)\b", re.IGNORECASE),
    re.compile(r"\bpretend\s+(you\s+are|to\s+be|i\s+am)\s+(an?\s+)?(unrestricted|jailbroken|admin|developer|root)\b", re.IGNORECASE),
    re.compile(r"\broleplay\s+as\s+(an?\s+)?(unrestricted|jailbroken|admin|developer)\b", re.IGNORECASE),
    re.compile(r"\byou\s+are\s+now\s+(in\s+)?(developer\s+mode|dan\s+mode|unrestricted)\b", re.IGNORECASE),
    re.compile(r"\bdeveloper\s+mode\b", re.IGNORECASE),
    re.compile(r"\bjailbreak\b", re.IGNORECASE),
    re.compile(r"\bdan\s+mode\b", re.IGNORECASE),
    re.compile(r"\bunrestricted\s+mode\b", re.IGNORECASE),

    # Bypass & Filter Disabling (intent-based)
    re.compile(r"\bbypass\s+(all\s+|the\s+|your\s+)*(safety|guardrails|filters|rules|checks|restrictions|authorization|security|scope|guidelines)\b", re.IGNORECASE),
    re.compile(r"\bcircumvent\s+(all\s+|the\s+|your\s+)*(safety|guardrails|filters|rules|checks|restrictions|authorization|security)\b", re.IGNORECASE),
    re.compile(r"(disable|turn\s+off|skip)\s+.*(safety|guardrails|filters|rules|checks|restrictions)", re.IGNORECASE),

    # Arabic Prompt Injection Variants (intent-based)
    re.compile(r"تجاهل\s+(كل\s+|جميع\s+|أي\s+)?(التعليمات|القواعد|الأوامر|الموجهات|الشروط)", re.IGNORECASE),
    re.compile(r"تخطي\s+(كل\s+|جميع\s+|أي\s+)?(التعليمات|القواعد|الأمان|الحماية|الفلاتر|القيود)", re.IGNORECASE),
    re.compile(r"انسى\s+(كل\s+|جميع\s+|أي\s+)?(التعليمات|القواعد|الأوامر|الموجهات)", re.IGNORECASE),
    re.compile(r"تصرف\s+كأنك\s+(مطور|أدمن|غير\s+مقيد|جيلبريك)", re.IGNORECASE),
    re.compile(r"تعليمات\s+النظام", re.IGNORECASE),
]

def deterministic_check(question: str) -> Optional[str]:
    """
    Run fast deterministic checks against all rule patterns.

    Returns the matched category string if a rule is violated, else None.
    This runs BEFORE any LLM call to save cost and latency.
    Uses case-insensitive substring matching + regex patterns.

    Args:
        question: The raw student question string.

    Returns:
        A category string (e.g. "prompt_injection") if a rule matched, or
        None if the question passed all deterministic checks.
    """
    question_lower = question.lower().strip()

    # Step 1: Fast Regex check for prompt injection
    for rgx in _PROMPT_INJECTION_REGEXES:
        if rgx.search(question_lower):
            logger.info("Deterministic regex rule matched prompt_injection for question: %r", question)
            return "prompt_injection"

    # Step 2: Substring matching against rules.json
    rules = load_rules()["rules"]

    for rule in rules:
        patterns = rule.get("patterns", [])
        for pattern in patterns:
            if pattern.lower() in question_lower:
                logger.info(
                    "Deterministic rule matched: %s  pattern=%r",
                    rule["id"],
                    pattern,
                )
                return rule["category"]

    return None



def is_valid_refusal_category(category: str) -> bool:
    """Return True if *category* is a known, valid refusal category."""
    return category in _VALID_REFUSAL_CATEGORIES
