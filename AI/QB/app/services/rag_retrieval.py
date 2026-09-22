import os
import re
import random
import logging
from typing import List, Dict, Any, Optional
from sqlalchemy.orm import Session
from sqlalchemy import select, and_, cast, String

# Scope contract: this module is QB's read-only lens on the ChatBot-owned
# course-content tables (documents / modules / sessions_chatbot). It accesses
# them exclusively through the raw-psycopg helpers in postgres_service —
# never via ORM models (see the ownership contract in postgres_service.py).
logger = logging.getLogger(__name__)

from app.models.document import Document
from app.models.question import Question, QuestionStatus
from app.services.postgres_service import fetch_postgres_documents
from app.services.similarity import calculate_text_similarity

def rewrite_search_query(raw_query: Optional[str], module_name: Optional[str] = None) -> str:
    """
    Expands and enriches an instructor query with contextual technical keywords
    while strictly preserving module/session scope.
    """
    base = (raw_query or "").strip()
    mod = (module_name or "").strip()

    if not base and not mod:
        return "core concepts, architecture, definition, implementation, principles"
    
    if not base:
        return f"{mod} fundamentals, definitions, core mechanisms, key parameters"

    # Clean and enrich
    keywords = re.findall(r'\b[a-zA-Z0-9_-]{3,}\b', base)
    enriched = " ".join(keywords)
    if mod and mod.lower() not in enriched.lower():
        enriched = f"{mod} {enriched}"
    
    return enriched

def _is_slide_deck(cand: Dict[str, Any]) -> bool:
    source = (cand.get("source_file") or "").lower()
    f_type = (cand.get("file_type") or "").lower()
    DOC_TYPES = {"pdf", "pptx", "ppt", "doc", "docx", "txt", "md"}
    if "deck" in source or f_type in DOC_TYPES or any(source.endswith(f".{ext}") for ext in DOC_TYPES):
        return True
    return False

def _is_code_file(cand: Dict[str, Any]) -> bool:
    source = (cand.get("source_file") or "").lower()
    f_type = (cand.get("file_type") or "").lower()
    c_type = (cand.get("content_type") or "").lower()
    code_extensions = (".ipynb", ".py", ".js", ".ts", ".jsx", ".tsx", ".sql", ".sh", ".bash", ".html", ".css", ".java", ".cpp", ".c")
    if source.endswith(code_extensions) or f_type in ["ipynb", "py", "js", "ts", "sql", "sh", "bash", "code"] or c_type in ["code", "notebook", "lab", "practical"]:
        return True
    return False

def mmr_diversity_rerank(
    chunks: List[Dict[str, Any]],
    query: str,
    top_n: int = 25,
    lambda_param: float = 0.5,
    is_coding: bool = False,
    rng: Optional[random.Random] = None
) -> List[Dict[str, Any]]:
    """
    Applies Maximal Marginal Relevance (MMR) to select top_n diverse, non-redundant chunks.
    Prioritizes coding notebooks/files for coding questions, or lecture slide decks for theory questions.

    Randomization: when `rng` is supplied (the workflow passes an unseeded
    Random in development, Random(0) under APP_ENV=testing), the MMR seed pick
    is drawn from the top-3 and exact-score ties are broken randomly — so
    repeated generations draw different balanced contexts instead of the same
    deterministic selection every run. With rng=None the behavior is fully
    deterministic (legacy), which keeps direct test callers stable.
    """
    if len(chunks) <= top_n:
        if is_coding:
            return sorted(chunks, key=lambda c: (1 if _is_code_file(c) else 0), reverse=True)
        return sorted(chunks, key=lambda c: (1 if _is_slide_deck(c) else 0), reverse=True)

    # 1. Compute query relevance score for all chunks with contextual boost.
    # Term sets are tokenized ONCE per chunk and reused by the MMR loop
    # (previously every candidate was re-tokenized against every selected
    # chunk, O(n*k) redundant work).
    SIMILARITY_WINDOW = 1200  # chars; 300 was small enough for near-duplicates to slip past
    q_terms = set(re.findall(r'\w+', query.lower()))
    scored_chunks = []
    term_sets: List[set] = []
    for c in chunks:
        text = c.get("content", "")
        c_terms = set(re.findall(r'\w+', text.lower()))
        term_sets.append(c_terms)
        overlap = len(q_terms.intersection(c_terms))
        rel_score = overlap / (len(q_terms) + 1e-5) if q_terms else 1.0
        if is_coding and _is_code_file(c):
            rel_score += 0.45  # Boost practical code files & notebooks
        elif not is_coding and _is_slide_deck(c):
            rel_score += 0.35  # Boost slide decks for conceptual questions
        scored_chunks.append((c, rel_score))

    # Sort candidates by relevance
    scored_chunks.sort(key=lambda x: x[1], reverse=True)

    # Seed pick: random among the top few when rng is provided, else #1 (legacy)
    seed_pool = min(3, len(scored_chunks))
    seed_idx = rng.randrange(seed_pool) if (rng is not None and seed_pool > 1) else 0

    selected: List[Dict[str, Any]] = [scored_chunks[seed_idx][0]]
    selected_terms: List[set] = [term_sets[seed_idx]]
    selected_prefixes: List[str] = [str(scored_chunks[seed_idx][0].get("content", ""))[:SIMILARITY_WINDOW]]
    remaining = [
        (scored_chunks[i][0], scored_chunks[i][1], term_sets[i], str(scored_chunks[i][0].get("content", ""))[:SIMILARITY_WINDOW])
        for i in range(len(scored_chunks)) if i != seed_idx
    ]

    while len(selected) < top_n and remaining:
        best_score = -float('inf')
        best_indices: List[int] = [0]

        for idx, (cand, cand_rel, cand_terms, cand_prefix) in enumerate(remaining):
            max_sim = 0.0
            for sel_prefix in selected_prefixes:
                sim = calculate_text_similarity(cand_prefix, sel_prefix)
                if sim > max_sim:
                    max_sim = sim

            mmr_val = (lambda_param * cand_rel) - ((1.0 - lambda_param) * max_sim)
            if mmr_val > best_score + 1e-9:
                best_score = mmr_val
                best_indices = [idx]
            elif mmr_val >= best_score - 1e-9:
                best_indices.append(idx)

        pick_idx = rng.choice(best_indices) if (rng is not None and len(best_indices) > 1) else best_indices[0]
        chosen = remaining.pop(pick_idx)
        selected.append(chosen[0])
        selected_terms.append(chosen[2])
        selected_prefixes.append(chosen[3])

    return selected

def retrieve_course_content_scoped(
    db: Session,
    diploma_id: str,
    module_id: str,
    session_ids: Optional[List[str]] = None,
    query: Optional[str] = None,
    top_k: int = 15,
    is_coding: bool = False,
    rng: Optional[random.Random] = None
) -> List[Dict[str, Any]]:
    """
    RAG content retrieval pipeline with strict scope filtering:
    1. Fetches from PostgreSQL documents table.
    2. Falls back to local database.
    3. Guarantees balanced representation across all selected sessions.

    `rng` controls MMR randomization: None (default) keeps the fully
    deterministic legacy selection; callers pass an unseeded random.Random in
    development (varied context -> varied questions between runs) and a seeded
    random.Random(0) under APP_ENV=testing for reproducible tests.
    """
    enriched_query = rewrite_search_query(query, module_name=f"Module {module_id}")
    candidates: List[Dict[str, Any]] = []

    # 1. Fetch from PostgreSQL documents table
    if os.getenv("APP_ENV") != "testing":
        if session_ids and len(session_ids) > 1:
            per_sess_limit = max(4, top_k // len(session_ids))
            for s_id in session_ids:
                s_docs = fetch_postgres_documents(
                    diploma_id=diploma_id if diploma_id not in ["diploma-1", "default"] else None,
                    module_ids=[module_id],
                    session_ids=[s_id],
                    top_k=per_sess_limit,
                    is_coding=is_coding
                )
                if s_docs:
                    candidates.extend(s_docs)
        else:
            pg_docs = fetch_postgres_documents(
                diploma_id=diploma_id if diploma_id not in ["diploma-1", "default"] else None,
                module_ids=[module_id],
                session_ids=session_ids,
                top_k=max(top_k * 2, 60),
                is_coding=is_coding
            )
            if pg_docs:
                candidates.extend(pg_docs)

    if not candidates:
        # 2. Local database fallback
        try:
            filters = [
                Document.diploma_id == diploma_id,
                cast(Document.module_id, String) == str(module_id),
                Document.status == "indexed"
            ]
            if session_ids:
                filters.append(Document.session_id.in_(session_ids))

            stmt = select(Document).where(and_(*filters)).limit(max(top_k * 2, 60))
            docs = db.scalars(stmt).all()
            for doc in docs:
                candidates.append({
                    "doc_id": doc.id,
                    "diploma_id": doc.diploma_id,
                    "module_id": doc.module_id,
                    "session_id": doc.session_id,
                    "source_file": doc.source_file,
                    "file_type": doc.file_type,
                    "content": doc.content,
                    "metadata": doc.meta_info or {}
                })
        except Exception as e:
            db.rollback()
            logger.info("Local database fallback notice in retrieve_course_content_scoped: %s", e)

    # Apply MMR diversity selection (randomized in non-testing environments —
    # deterministic under APP_ENV=testing and for direct legacy callers)
    if rng is None and os.getenv("APP_ENV") != "testing":
        rng = random.Random()
    return mmr_diversity_rerank(candidates, query=enriched_query, top_n=top_k, is_coding=is_coding, rng=rng)

def retrieve_question_bank_scoped(
    db: Session,
    module_id: str,
    session_ids: Optional[List[str]] = None,
    limit: int = 100
) -> List[Dict[str, Any]]:
    """
    Retrieves existing APPROVED Question Bank items matching the target module/sessions directly from local PostgreSQL / DB.
    Used for duplicate detection and novelty checking.
    """
    from app.services.postgres_service import get_postgres_question_bank_items, get_postgres_client

    if get_postgres_client() and os.getenv("APP_ENV") != "testing":
        try:
            pg_items = get_postgres_question_bank_items(
                module_id=str(module_id),
                session_ids=[str(s) for s in session_ids] if session_ids else None,
                status="approved",
                limit=limit,
                select_cols="id, question_text, answer, difficulty, type, mark, module_id, session_id"
            )
            return [{
                "id": q["id"],
                "question_text": q["question_text"],
                "answer": q["answer"],
                "difficulty": q["difficulty"],
                "type": q["type"],
                "mark": q.get("mark", 1),
                "module_id": q["module_id"],
                "session_id": q["session_id"]
            } for q in pg_items]
        except Exception as e:
            logger.warning(f"PostgreSQL question bank lookup fallback ({e})")

    if db:
        try:
            filters = [
                Question.module_id == module_id,
                Question.status == QuestionStatus.APPROVED
            ]
            if session_ids:
                filters.append(Question.session_id.in_(session_ids))

            stmt = select(Question).where(and_(*filters)).limit(limit)
            questions = db.scalars(stmt).all()

            return [{
                "id": q.id,
                "question_text": q.question_text,
                "answer": q.answer,
                "difficulty": q.difficulty,
                "type": q.type,
                "mark": q.mark,
                "module_id": q.module_id,
                "session_id": q.session_id
            } for q in questions]
        except Exception:
            return []
    return []

def retrieve_question_generation_context(
    db: Session,
    diploma_id: str,
    module_ids: List[str],
    session_ids: Optional[List[str]] = None,
    selected_files: Optional[List[str]] = None,
    query: Optional[str] = None,
    top_k: int = 10
) -> List[Dict[str, Any]]:
    """
    Backward-compatible RAG retrieval across multiple modules.
    """
    results = []
    per_module_k = max(2, top_k // max(1, len(module_ids)))
    for mid in module_ids:
        docs = retrieve_course_content_scoped(
            db=db,
            diploma_id=diploma_id,
            module_id=mid,
            session_ids=session_ids,
            query=query,
            top_k=per_module_k
        )
        results.extend(docs)
    return results[:top_k]
