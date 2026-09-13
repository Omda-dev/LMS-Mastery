import math
import difflib
from typing import List, Tuple, Optional

def calculate_text_similarity(text1: str, text2: str) -> float:
    """
    Computes sequence similarity ratio between two normalized text strings.
    Returns float between 0.0 and 1.0.
    """
    t1 = text1.strip().lower()
    t2 = text2.strip().lower()
    if not t1 or not t2:
        return 0.0
    return difflib.SequenceMatcher(None, t1, t2).ratio()

def calculate_cosine_similarity(vec1: List[float], vec2: List[float]) -> float:
    """
    Computes cosine similarity between two float vectors.
    Returns float between -1.0 and 1.0 (typically 0.0 to 1.0 for embeddings).
    """
    if not vec1 or not vec2 or len(vec1) != len(vec2):
        return 0.0

    dot = 0.0
    norm1 = 0.0
    norm2 = 0.0
    for a, b in zip(vec1, vec2):
        dot += a * b
        norm1 += a * a
        norm2 += b * b

    if norm1 <= 0.0 or norm2 <= 0.0:
        return 0.0

    return dot / (math.sqrt(norm1) * math.sqrt(norm2))

def find_vector_duplicate(
    target_vec: List[float],
    candidate_items: List[Tuple[str, List[float]]],
    threshold: float = 0.85
) -> Tuple[bool, float, str]:
    """
    Checks if target_vec has cosine similarity >= threshold against any vector in candidate_items.
    candidate_items is a list of (text_label, vector).
    Returns (is_duplicate, max_similarity, matching_text).
    """
    if not target_vec or not candidate_items:
        return False, 0.0, ""

    max_sim = -1.0
    matching_text = ""

    for text, vec in candidate_items:
        if not vec:
            continue
        sim = calculate_cosine_similarity(target_vec, vec)
        if sim > max_sim:
            max_sim = sim
            matching_text = text
        if max_sim >= threshold:
            return True, max_sim, matching_text

    return (max_sim >= threshold), max(0.0, max_sim), matching_text

def is_question_duplicate(
    new_question_text: str,
    existing_questions: List[str],
    threshold: float = 0.80
) -> Tuple[bool, float, str]:
    """
    Checks if new_question_text is a duplicate or near-duplicate of any existing question in existing_questions.
    Returns (is_duplicate, max_similarity_found, matching_question_text).
    """
    max_sim = 0.0
    matching_q = ""
    for eq in existing_questions:
        sim = calculate_text_similarity(new_question_text, eq)
        if sim > max_sim:
            max_sim = sim
            matching_q = eq
        if max_sim >= threshold:
            return True, max_sim, matching_q

    return False, max_sim, matching_q
