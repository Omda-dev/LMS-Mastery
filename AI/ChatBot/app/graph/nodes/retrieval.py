"""
Retrieval node: hierarchical RAG retrieval with authorization enforcement.
"""
from __future__ import annotations
import asyncio
import json
import logging
import time
from typing import Optional

from langchain_groq import ChatGroq
from langchain_core.messages import SystemMessage, HumanMessage

from app.graph.state import GraphState
from app.rag.retriever import retrieve_documents, RetrievedDocument
from app.rag.embeddings import embed_query
from app.rag.reranker import rerank
from app.rag.context_builder import build_context
from app.rag.filters import build_filter_from_progress, DocumentFilter
from app.database.student_progress import StudentProgress
from app.config import get_settings

logger = logging.getLogger(__name__)

# Thin wrappers so retrieval_node can time embedding and vector search separately
async def embed_query_timed(query: str) -> list[float]:
    """Embed query string — measured separately from the DB round-trip."""
    return await embed_query(query)

async def retrieve_documents_with_embedding(
    query_embedding: list[float],
    query: str,
    doc_filter: DocumentFilter
) -> list[RetrievedDocument]:
    """Execute the pgvector RPC using a pre-computed embedding."""
    import json
    from app.config import get_settings

    settings = get_settings()
    if settings.database_url:
        from app.database.connection import get_connection
        embedding_str = "[" + ",".join(map(str, query_embedding)) + "]"
        records = []
        try:
            async with get_connection() as conn:
                rows = await conn.execute(
                    """
                    SELECT
                        d.id,
                        d.diploma_id::text,
                        COALESCE(NULLIF(regexp_replace(d.module_id::text, '[^0-9]', '', 'g'), '')::int, 1) AS module_id,
                        d.session_id::text,
                        d.source_file,
                        d.file_type,
                        d.content_type,
                        d.content,
                        d.metadata,
                        1 - (d.embedding <=> %(vec)s::vector) AS similarity
                    FROM documents d
                    WHERE
                        LOWER(d.diploma_id::text) = LOWER(%(diploma_id)s)
                        AND (
                            COALESCE(NULLIF(regexp_replace(d.module_id::text, '[^0-9]', '', 'g'), '')::int, 1) < %(max_module_id)s::int
                            OR (
                                COALESCE(NULLIF(regexp_replace(d.module_id::text, '[^0-9]', '', 'g'), '')::int, 1) = %(max_module_id)s::int
                                AND (
                                    %(max_session_id)s::int IS NULL 
                                    OR COALESCE(NULLIF(regexp_replace(d.session_num::text, '[^0-9]', '', 'g'), '')::int, 1) <= %(max_session_id)s::int
                                )
                            )
                        )
                        AND d.status = 'indexed'
                        AND (%(session_id)s::text IS NULL OR d.session_id::text = %(session_id)s)
                        AND (
                            %(release_date)s::date IS NULL
                            OR d.release_date IS NULL
                            OR d.release_date <= %(release_date)s::date
                        )
                    ORDER BY d.embedding <=> %(vec)s::vector
                    LIMIT %(limit)s::int;
                    """,
                    {
                        "vec": embedding_str,
                        "diploma_id": str(doc_filter.diploma_id),
                        "max_module_id": doc_filter.max_module_id,
                        "max_session_id": doc_filter.max_session_id,
                        "session_id": doc_filter.session_id,
                        "release_date": doc_filter.release_date_filter,
                        "limit": doc_filter.match_count or 10,
                    },
                )
                records = await rows.fetchall()
        except Exception as e:
            logger.error(f"[Retrieval] Error executing vector search query: {e}")
            records = []

        documents: list[RetrievedDocument] = []
        for row in records:
            raw_metadata = row[8]
            if isinstance(raw_metadata, dict):
                metadata: dict = raw_metadata
            elif raw_metadata:
                metadata = json.loads(raw_metadata)
            else:
                metadata = {}
            documents.append(
                RetrievedDocument(
                    id=str(row[0]),
                    diploma_id=str(row[1]),
                    module_id=int(row[2]),
                    session_id=str(row[3]),
                    source_file=str(row[4]),
                    file_type=str(row[5]),
                    content_type=str(row[6]),
                    content=str(row[7]),
                    metadata=metadata,
                    similarity=float(row[9]),
                )
            )
        logger.info(
            "[Retrieval] Vector search returned %d document(s) (diploma=%s)",
            len(documents), doc_filter.diploma_id
        )
        return documents

    return []


SCOPE_RESOLUTION_SYSTEM_PROMPT = """You analyze a student's question and determine the best retrieval scope.
Given the question, identify if the student is asking about a specific session (by name or implied topic).
Return JSON only: {"session_hint": "session name or null", "narrowed_scope": true/false}
Do not explain. Return only the JSON object."""

async def retrieval_node(state: GraphState) -> dict:
    """
    Node: retrieve
    Execute hierarchical RAG retrieval.
    """
    import time
    t0 = time.time()
    question = state['question']
    student_progress_dict = state['student_progress']
    settings = get_settings()
    step_times = dict(state.get('step_times') or {})
    
    class _ProgressProxy:
        diploma_id = str(student_progress_dict.get('diploma_id', 'diploma_001'))
        current_module = student_progress_dict['current_module']
        current_session = student_progress_dict.get('current_session', 1)
    
    progress = _ProgressProxy()
    
    logger.info(
        f"[Retrieval] scope: diploma={progress.diploma_id}, "
        f"max_module={progress.current_module}, max_session={progress.current_session}"
    )
    
    doc_filter = build_filter_from_progress(
        progress,  # type: ignore
        match_count=settings.max_retrieval_k
    )
    
    search_query = state.get('rewritten_question') or question
    sub_queries = state.get('rewritten_queries') or []
    
    # Collect unique queries to execute
    queries_to_search = []
    if search_query:
        queries_to_search.append(search_query)
    for sq in sub_queries:
        if sq and sq not in queries_to_search:
            queries_to_search.append(sq)
    if not queries_to_search:
        queries_to_search = [question]

    if len(queries_to_search) == 1:
        if queries_to_search[0] != question:
            logger.info(f"[Retrieval] Using rewritten query for vector search: {queries_to_search[0]!r}")
        t_embed = time.time()
        query_embedding = await embed_query_timed(queries_to_search[0])
        step_times['embedding'] = round((time.time() - t_embed) * 1000, 1)

        t_vsearch = time.time()
        documents = await retrieve_documents_with_embedding(query_embedding, queries_to_search[0], doc_filter)
        step_times['vector_search'] = round((time.time() - t_vsearch) * 1000, 1)
    else:
        logger.info(f"[Retrieval] Executing multi-query retrieval for {len(queries_to_search)} queries: {queries_to_search}")
        t_embed = time.time()
        embeddings = await asyncio.gather(*[embed_query_timed(q) for q in queries_to_search])
        step_times['embedding'] = round((time.time() - t_embed) * 1000, 1)

        t_vsearch = time.time()
        retrieval_tasks = [
            retrieve_documents_with_embedding(emb, q, doc_filter)
            for emb, q in zip(embeddings, queries_to_search)
        ]
        results_list = await asyncio.gather(*retrieval_tasks)
        step_times['vector_search'] = round((time.time() - t_vsearch) * 1000, 1)

        # Deduplicate retrieved candidate chunks by chunk ID (preserving highest similarity score)
        merged_docs: dict[str, RetrievedDocument] = {}
        for doc_list in results_list:
            for doc in doc_list:
                if doc.id not in merged_docs or doc.similarity > merged_docs[doc.id].similarity:
                    merged_docs[doc.id] = doc
        documents = list(merged_docs.values())
    
    if not documents:
        logger.info("[Retrieval] No documents retrieved.")
        context = "No relevant course material found in your current authorized scope."
        step_times['retrieval'] = round((time.time() - t0) * 1000, 1)
        return {
            'retrieved_documents': [],
            'context': context,
            'cited_material_ids': [],
            'k_retrieval': 0,
            'step_times': step_times
        }
    
    t_rerank = time.time()
    top_k = min(5, len(documents))
    reranked = await rerank(question, documents, top_k=top_k)
    step_times['reranker'] = round((time.time() - t_rerank) * 1000, 1)
    
    context, cited_ids = build_context(reranked)
    
    serialized = [
        {
            'id': doc.id,
            'module_id': doc.module_id,
            'session_id': doc.session_id,
            'source_file': doc.source_file,
            'file_type': doc.file_type,
            'similarity': doc.similarity,
            'metadata': doc.metadata,
        }
        for doc in reranked
    ]
    
    step_times['retrieval'] = round((time.time() - t0) * 1000, 1)
    logger.info(f"[Retrieval] Returning {len(reranked)} reranked documents")
    
    return {
        'retrieved_documents': serialized,
        'context': context,
        'cited_material_ids': cited_ids,
        'k_retrieval': len(reranked),
        'step_times': step_times
    }

async def _resolve_query_scope(
    question: str,
    settings
) -> Optional[str]:
    """Use LLM to extract a session hint from the question."""
    try:
        from app.utils.llm import get_resilient_llm
        llm = get_resilient_llm(temperature=0.0, max_tokens=100)
        messages = [
            SystemMessage(content=SCOPE_RESOLUTION_SYSTEM_PROMPT),
            HumanMessage(content=question)
        ]
        response = await llm.ainvoke(messages)
        content = response.content.strip()
        if content.startswith('```'):
            lines = content.split('\n')
            content = '\n'.join(lines[1:-1])
        data = json.loads(content)
        return data.get('session_hint') or None
    except Exception as e:
        logger.debug(f"Scope resolution failed (non-critical): {e}")
        return None
