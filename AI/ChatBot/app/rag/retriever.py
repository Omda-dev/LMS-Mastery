from __future__ import annotations

import json
import logging
from dataclasses import dataclass
from typing import Any

from app.config import get_settings
from app.rag.embeddings import embed_query
from app.rag.filters import DocumentFilter

logger = logging.getLogger(__name__)


@dataclass
class RetrievedDocument:
    id: str
    diploma_id: str
    module_id: int
    session_id: str
    source_file: str
    file_type: str
    content_type: str
    content: str
    metadata: dict
    similarity: float


async def retrieve_documents(
    query: str,
    doc_filter: DocumentFilter,
) -> list[RetrievedDocument]:
    """Retrieve relevant document chunks from the vector store."""
    # Step 1 – embed the query asynchronously (non-blocking)
    query_embedding: list[float] = await embed_query(query)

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
            logger.error(f"[Retriever] Error executing vector search query: {e}")
            records = []

        documents: list[RetrievedDocument] = []
        for row in records:
            raw_metadata: Any = row[8]
            if isinstance(raw_metadata, dict):
                metadata = raw_metadata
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
        return documents

    return []

