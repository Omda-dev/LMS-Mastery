import json
import logging
from functools import lru_cache
from pathlib import Path
from typing import Any

logger = logging.getLogger(__name__)

RULES_FILE = Path(__file__).parent / "rules.json"


@lru_cache(maxsize=1)
def load_rules() -> dict[str, Any]:
    """Load and cache rules.json. LRU-cached so file is read once per process."""
    with open(RULES_FILE, "r", encoding="utf-8") as f:
        data = json.load(f)
    logger.info("Loaded %d rules from rules.json", len(data["rules"]))
    return data


def get_all_patterns_for_category(category: str) -> list[str]:
    """Get all lowercase patterns for a given category."""
    rules = load_rules()["rules"]
    for rule in rules:
        if rule["category"] == category:
            return [p.lower() for p in rule["patterns"]]
    return []


def get_llm_classification_prompt() -> str:
    """Return the LLM classification prompt string from rules.json."""
    return load_rules()["llm_classification_prompt"]
