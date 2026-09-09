from __future__ import annotations

import json
import logging
from dataclasses import dataclass
from typing import Any

from app.config import get_settings
from app.database.supabase_client import get_supabase_client, run_supabase_async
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
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        embedding_str = "[" + ",".join(map(str, query_embedding)) + "]"
        records = []
        try:
            async with get_connection() as conn:
                rows = await conn.execute(
                    """
                    SELECT * FROM match_documents(
                        query_embedding       := %s::vector,
                        p_diploma_id          := %s::text,
                        p_max_module_id       := %s::int,
                        p_match_count         := %s::int,
                        p_session_id          := %s::text,
                        p_release_date_filter := %s::date,
                        p_max_session_id      := %s::int
                    )
                    """,
                    (
                        embedding_str,
                        str(doc_filter.diploma_id),
                        doc_filter.max_module_id,
                        doc_filter.match_count,
                        doc_filter.session_id,
                        doc_filter.release_date_filter,
                        doc_filter.max_session_id,
                    ),
                )
                records = await rows.fetchall()
        except Exception as e:
            logger.error(f"[Retriever] Error executing match_documents: {e}")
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

