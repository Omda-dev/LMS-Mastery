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

import numpy as np

def calculate_cosine_similarity(vec1: List[float], vec2: List[float]) -> float:
    """
    Computes cosine similarity between two float vectors using vectorized NumPy.
    Returns float between -1.0 and 1.0 (typically 0.0 to 1.0 for embeddings).
    """
    if not vec1 or not vec2 or len(vec1) != len(vec2):
        return 0.0

    v1 = np.asarray(vec1, dtype=np.float32)
    v2 = np.asarray(vec2, dtype=np.float32)

    norm1 = float(np.linalg.norm(v1))
    norm2 = float(np.linalg.norm(v2))

    if norm1 <= 0.0 or norm2 <= 0.0:
        return 0.0

    return float(np.dot(v1, v2) / (norm1 * norm2))

def find_vector_duplicate(
    target_vec: List[float],
    candidate_items: List[Tuple[str, List[float]]],
    threshold: float = 0.85
) -> Tuple[bool, float, str]:
    """
    Checks if target_vec has cosine similarity >= threshold against any vector in candidate_items.
    candidate_items is a list of (text_label, vector).
    Accelerated via vectorized NumPy 2D matrix multiplication (SIMD/BLAS).
    Returns (is_duplicate, max_similarity, matching_text).
    """
    if not target_vec or not candidate_items:
        return False, 0.0, ""

    valid_candidates = [(text, vec) for text, vec in candidate_items if vec and len(vec) == len(target_vec)]
    if not valid_candidates:
        return False, 0.0, ""

    t_vec = np.asarray(target_vec, dtype=np.float32)
    t_norm = float(np.linalg.norm(t_vec))
    if t_norm <= 0.0:
        return False, 0.0, ""

    labels = [c[0] for c in valid_candidates]
    matrix = np.asarray([c[1] for c in valid_candidates], dtype=np.float32)

    matrix_norms = np.linalg.norm(matrix, axis=1)
    valid_mask = matrix_norms > 0.0
    if not np.any(valid_mask):
        return False, 0.0, ""

    dots = matrix @ t_vec
    sims = np.zeros(len(valid_candidates), dtype=np.float32)
    sims[valid_mask] = dots[valid_mask] / (matrix_norms[valid_mask] * t_norm)

    max_idx = int(np.argmax(sims))
    max_sim = float(sims[max_idx])
    matching_text = labels[max_idx]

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
