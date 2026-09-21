"""
Retrieval node: hierarchical RAG retrieval with authorization enforcement.
"""
from __future__ import annotations
import asyncio
import json
import logging
import time

from app.graph.state import GraphState
from app.rag.retriever import retrieve_documents, RetrievedDocument
from app.rag.embeddings import embed_query, count_tokens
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


async def retrieval_node(state: GraphState) -> dict:
    """
    Node: retrieve
    Execute hierarchical RAG retrieval.
    """
    import time
    t0 = time.time()
    question = state['question']
    student_progress_dict = state['student_progress']
    thread_id = state.get('thread_id', '')
    settings = get_settings()
    step_times = dict(state.get('step_times') or {})
    step_tokens = dict(state.get('step_tokens') or {})
    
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

    # Adaptive multi-strategy query rewriting (coreference with history,
    # HyDE, sub-query decomposition, step-back). Previously implemented but
    # never wired into the pipeline; it expands weak/ambiguous questions into
    # stronger vector-search queries and returns an English query list.
    if settings.query_rewriting_enabled:
        try:
            from app.database.chat_history import get_thread_messages_bounded
            from app.rag.query_rewriter import rewrite_query
            history = await get_thread_messages_bounded(thread_id, max_tokens=3000, max_turns=4, exclude_refusals=True)
            rewritten_queries = await rewrite_query(question, history, strategy="adaptive")
            if rewritten_queries:
                cleaned = [q.strip() for q in rewritten_queries if q and q.strip()]
                if cleaned:
                    search_query = cleaned[0]
                    sub_queries = cleaned[1:]
                    logger.info("[Retrieval] Query rewriting produced %d query(ies)", len(cleaned))
        except Exception as e:
            # Rewriting is an enhancement: on failure fall back to the
            # gatekeeper's rewrite / the raw question.
            logger.warning("[Retrieval] Query rewriting failed (using existing queries): %s", e)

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
        # Telemetry: TRUE tokenizer tokens of the query(ies) this step processed
        # (counted with the loaded embedding model's tokenizer — not char estimates).
        _emb_tokens = count_tokens(queries_to_search)
        if _emb_tokens:
            step_tokens['embedding'] = {'prompt': _emb_tokens, 'completion': 0, 'total': _emb_tokens}

        t_vsearch = time.time()
        documents = await retrieve_documents_with_embedding(query_embedding, queries_to_search[0], doc_filter)
        step_times['vector_search'] = round((time.time() - t_vsearch) * 1000, 1)
    else:
        logger.info(f"[Retrieval] Executing multi-query retrieval for {len(queries_to_search)} queries: {queries_to_search}")
        t_embed = time.time()
        embeddings = await asyncio.gather(*[embed_query_timed(q) for q in queries_to_search])
        step_times['embedding'] = round((time.time() - t_embed) * 1000, 1)
        # Telemetry: TRUE tokenizer tokens across all expanded queries.
        _emb_tokens = count_tokens(queries_to_search)
        if _emb_tokens:
            step_tokens['embedding'] = {'prompt': _emb_tokens, 'completion': 0, 'total': _emb_tokens}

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

    # Similarity floor: drop weak matches before reranking/generation so the
    # answer model only ever sees material plausibly relevant to the question.
    min_similarity = settings.min_similarity_score
    if min_similarity > 0:
        before_floor = len(documents)
        documents = [doc for doc in documents if doc.similarity >= min_similarity]
        dropped = before_floor - len(documents)
        if dropped:
            logger.info(
                "[Retrieval] Similarity floor %.2f dropped %d weak chunk(s); %d kept",
                min_similarity,
                dropped,
                len(documents),
            )

    # Telemetry: TRUE tokenizer tokens of the chunk contents flowing through
    # the vector-search -> rerank stage (dropped + kept, i.e. everything the
    # search scored).
    _chunk_tokens = count_tokens([doc.content for doc in documents])
    if _chunk_tokens:
        step_tokens['vector_search'] = {'prompt': _chunk_tokens, 'completion': 0, 'total': _chunk_tokens}

    if not documents:
        logger.info("[Retrieval] No documents retrieved.")
        context = "No relevant course material found in your current authorized scope."
        step_times['retrieval'] = round((time.time() - t0) * 1000, 1)
        return {
            'retrieved_documents': [],
            'context': context,
            'cited_material_ids': [],
            'k_retrieval': 0,
            'step_times': step_times,
            'step_tokens': step_tokens
        }
    
    t_rerank = time.time()
    top_k = min(5, len(documents))
    reranked = await rerank(question, documents, top_k=top_k)
    step_times['reranker'] = round((time.time() - t_rerank) * 1000, 1)
    # Telemetry: TRUE tokenizer tokens of the (query, chunk) pairs the
    # reranker stage processed.
    _rer_tokens = count_tokens([question] + [doc.content for doc in documents])
    if _rer_tokens:
        step_tokens['reranker'] = {'prompt': _rer_tokens, 'completion': 0, 'total': _rer_tokens}
    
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
        'step_times': step_times,
        'step_tokens': step_tokens
    }
