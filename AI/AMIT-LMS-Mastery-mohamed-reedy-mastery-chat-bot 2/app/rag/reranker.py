from __future__ import annotations

import asyncio
import logging

from app.rag.retriever import RetrievedDocument

logger = logging.getLogger(__name__)

# Module-level cache for the cross-encoder.
#   None  -> not yet attempted.
#   False -> attempted but unavailable; use similarity fallback.
#   other -> the loaded CrossEncoder instance.
_cross_encoder = None


def _get_cross_encoder():
    """Lazily load the cross-encoder model.

    Uses ``sentence-transformers`` ``CrossEncoder`` with the
    ``cross-encoder/ms-marco-MiniLM-L-6-v2`` checkpoint.

    If the package is not installed or model download fails the function
    sets the module-level cache to ``False`` and returns ``None``, enabling
    a graceful fallback to similarity-score ordering.

    Returns
    -------
    CrossEncoder | None
        The loaded model, or ``None`` if unavailable.
    """
    global _cross_encoder

    if _cross_encoder is None:
        try:
            from pathlib import Path
            from sentence_transformers import CrossEncoder  # type: ignore[import]
            from app.config import get_settings

            settings = get_settings()
            project_root = Path(__file__).resolve().parents[2]
            models_dir = (
                Path(settings.models_dir).resolve()
                if settings.models_dir
                else (project_root / "models").resolve()
            )
            cache_folder = str(models_dir) if models_dir.exists() else None

            _cross_encoder = CrossEncoder(
                "cross-encoder/ms-marco-MiniLM-L-6-v2",
                cache_folder=cache_folder,
            )
            logger.info("Cross-encoder reranker loaded successfully.")
        except Exception as exc:
            logger.warning(
                "Cross-encoder not available (%s). "
                "Falling back to similarity-score ranking.",
                exc,
            )
            _cross_encoder = False  # Mark permanently unavailable for this process.

    return _cross_encoder if _cross_encoder is not False else None


async def rerank(
    query: str,
    documents: list[RetrievedDocument],
    top_k: int = 5,
) -> list[RetrievedDocument]:
    """Rerank retrieved documents and return the top-k most relevant.

    Two-tier strategy
    -----------------
    1. **Cross-encoder** (preferred) -- ``cross-encoder/ms-marco-MiniLM-L-6-v2``
       scores each ``(query, document)`` pair; documents are sorted by
       descending cross-encoder score.
    2. **Similarity fallback** -- if the cross-encoder is unavailable (e.g.,
       ``sentence-transformers`` not installed, or model download failed),
       documents are sorted by their pgvector cosine similarity score.

    .. note::
        The cross-encoder is English-focused.  For predominantly Arabic
        content the similarity-score fallback often produces comparable or
        superior results.

    Parameters
    ----------
    query:
        The student's original query string.
    documents:
        Candidate documents returned by the retriever.
    top_k:
        Maximum number of documents to return after reranking.

    Returns
    -------
    list[RetrievedDocument]
        Up to *top_k* documents ordered by descending relevance score.
    """
    if not documents:
        return []

    encoder = _get_cross_encoder()

    if encoder is None:
        # Fallback path – sort by cosine similarity, take top-k.
        sorted_docs = sorted(documents, key=lambda d: d.similarity, reverse=True)
        logger.debug(
            "Reranker fallback: returning top-%d by similarity score.", top_k
        )
        return sorted_docs[:top_k]

    # Happy path – run cross-encoder inference in a thread pool executor so
    # the CPU-bound operation does not block the event loop.
    loop = asyncio.get_event_loop()
    pairs = [(query, doc.content) for doc in documents]
    scores = await loop.run_in_executor(None, encoder.predict, pairs)

    scored = list(zip(scores, documents))
    scored.sort(key=lambda x: x[0], reverse=True)

    reranked = [doc for _, doc in scored[:top_k]]
    logger.debug(
        "Cross-encoder reranked %d candidate(s) -> returning top-%d.",
        len(documents),
        top_k,
    )
    return reranked
