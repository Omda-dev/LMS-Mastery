from __future__ import annotations

import logging

from app.rag.filters import DocumentFilter
from app.rag.retriever import RetrievedDocument

logger = logging.getLogger(__name__)


def build_context(
    documents: list[RetrievedDocument],
    diploma_name: str = "Course Diploma",
) -> tuple[str, list[str]]:
    """Build a structured context string for the LLM prompt.

    Each retrieved document is formatted as a labelled ``[MATERIAL N]``
    block that gives the model rich provenance metadata alongside the raw
    content.  This makes it straightforward for the model to cite sources
    in a structured way.

    Format per material block::

        [MATERIAL 1]
        Diploma: AI Diploma
        Course ID: 1
        Module: Introduction to Computer Vision (ID: 3)
        Session: Object Detection
        File: faster_rcnn.ipynb
        File Type: ipynb
        Section: Faster R-CNN
        Page: N/A
        Slide: N/A
        Cell Index: 23
        Material ID: abc123...

        Content:
        ...

    Parameters
    ----------
    documents:
        Ordered list of :class:`~app.rag.retriever.RetrievedDocument`
        instances, typically the output of the reranker.
    diploma_name:
        Human-readable diploma name injected into every block header.
        Defaults to ``"Course Diploma"`` when not supplied by the caller.

    Returns
    -------
    tuple[str, list[str]]
        A 2-tuple of:

        * **context_string** -- the complete multi-block context ready to be
          inserted into the LLM prompt.
        * **cited_material_ids** -- ordered list of ``RetrievedDocument.id``
          values, one per block.  Used downstream to record which materials
          were cited in the response.
    """
    if not documents:
        logger.debug("build_context called with empty document list.")
        return "No relevant course material found.", []

    parts: list[str] = []
    cited_ids: list[str] = []

    for i, doc in enumerate(documents, start=1):
        meta = doc.metadata

        section: str = (
            meta.get("section_title")
            or meta.get("section")
            or "N/A"
        )
        page = meta.get("page", "N/A")
        slide = meta.get("slide", "N/A")
        cell_idx = meta.get("cell_index", "N/A")
        session_name: str = str(meta.get("session_name", doc.session_id))
        module_name: str = str(meta.get("module_name", f"Module {doc.module_id}"))

        block = (
            f"[MATERIAL {i}]\n"
            f"Module: {module_name}\n"
            f"Session: {session_name}\n"
            f"Source File: {doc.source_file}\n"
            f"Section: {section}\n"
            f"\n"
            f"Content:\n"
            f"{doc.content}"
        )

        session_num = meta.get("session_num") or getattr(doc, 'session_num', 1) or 1
        raw_sess_name = str(meta.get("session_name", "")).strip()
        
        # Format session label cleanly (e.g. Session 1 or Session 1 - Overview)
        if not raw_sess_name or raw_sess_name == module_name.strip() or raw_sess_name.lower() == 'general':
            session_label = f"Session {session_num}"
        elif raw_sess_name.lower().startswith("session"):
            session_label = raw_sess_name
        else:
            session_label = f"Session {session_num} - {raw_sess_name}"

        parts.append(block)
        
        # Build clean source label without ID prefix (e.g. Module 1 — Session 1 — Module1_Session1_Deck.pptx.pdf)
        source_label = f"Module {doc.module_id} — {session_label} — {doc.source_file}"
        if source_label not in cited_ids:
            cited_ids.append(source_label)

    context = "\n\n---\n\n".join(parts)
    logger.debug(
        "Built context with %d material block(s); cited sources: %s",
        len(parts),
        cited_ids,
    )
    return context, cited_ids


def build_scope_description(
    diploma_id: str | DocumentFilter = "diploma_001",
    group_id: str = "group_001",
    max_module_id: int = 0,
    max_session_id: int | None = None,
) -> str:
    """Build a clear human-readable description of the student's authorized scope."""
    if isinstance(diploma_id, DocumentFilter):
        doc_filter = diploma_id
        dep = doc_filter.diploma_id
        grp = doc_filter.group_id
        mod = doc_filter.max_module_id
        sess = doc_filter.max_session_id
    else:
        dep = diploma_id
        grp = group_id
        mod = max_module_id
        sess = max_session_id

    if mod <= 1:
        scope_text = f"Module 1 (up to Session {sess if sess else 1})"
    else:
        scope_text = f"All sessions of Module 1 through Module {mod} (up to Session {sess if sess else 1})"

    return f"Student's Authorized Scope (Diploma: {dep}, Group: {grp}): {scope_text}. All prior modules are unlocked, authorized, and available!"
