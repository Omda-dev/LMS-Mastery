from typing import List, Dict, Any, Optional
import re
from pydantic import BaseModel

class CapacityAssessment(BaseModel):
    module_id: str
    target_count: int
    grounded_capacity: int
    gap: int
    is_sufficient: bool
    total_chunks: int
    total_words: int
    message: str

def evaluate_grounded_capacity(
    module_id: str,
    chunks: List[Dict[str, Any]],
    target_count: int,
    min_words_per_question: int = 20
) -> CapacityAssessment:
    """
    Evaluates whether the retrieved course material provides sufficient grounded content
    to support generating the requested number of high-quality questions without hallucination.
    """
    if target_count <= 0:
        return CapacityAssessment(
            module_id=module_id,
            target_count=0,
            grounded_capacity=0,
            gap=0,
            is_sufficient=True,
            total_chunks=len(chunks),
            total_words=0,
            message="No questions requested for module."
        )

    if not chunks:
        return CapacityAssessment(
            module_id=module_id,
            target_count=target_count,
            grounded_capacity=0,
            gap=target_count,
            is_sufficient=False,
            total_chunks=0,
            total_words=0,
            message=f"Insufficient grounded source material for Module '{module_id}'. 0 documents found (Gap: {target_count} questions)."
        )

    # Count total words across retrieved chunks
    total_text = " ".join(c.get("content", "") for c in chunks)
    words = re.findall(r'\b\w+\b', total_text)
    total_words = len(words)

    # Estimate capacity based on content density
    estimated_capacity = max(1, total_words // max(1, min_words_per_question))
    grounded_capacity = min(target_count, estimated_capacity)
    gap = max(0, target_count - grounded_capacity)
    is_sufficient = gap == 0

    if is_sufficient:
        msg = f"Sufficient grounding available for Module '{module_id}': {len(chunks)} chunks ({total_words} words) support all {target_count} requested questions."
    else:
        msg = f"Controlled Generation Gap in Module '{module_id}': Available material supports ~{grounded_capacity} grounded questions (Requested: {target_count}, Gap: {gap})."

    return CapacityAssessment(
        module_id=module_id,
        target_count=target_count,
        grounded_capacity=grounded_capacity,
        gap=gap,
        is_sufficient=is_sufficient,
        total_chunks=len(chunks),
        total_words=total_words,
        message=msg
    )
