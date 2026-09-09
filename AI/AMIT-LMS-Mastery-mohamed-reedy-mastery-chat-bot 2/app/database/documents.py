"""
Async document chunk data-access functions for the Mastery RAG platform (Supabase API & PostgreSQL).

Handles all CRUD operations for the ``documents`` table, including
pgvector embedding storage, bulk ingest, deduplication via file hash, and
citation verification.
"""

import json
import logging
from dataclasses import dataclass, field
from datetime import date, datetime
from typing import Any, Optional

from app.config import get_settings
from app.database.supabase_client import get_supabase_client, run_supabase_async

logger = logging.getLogger(__name__)


@dataclass
class DocumentRecord:
    diploma_id: str
    module_id: int
    session_num: int = 1
    session_id: str = ""
    source_file: str = ""
    file_type: str = ""
    content_type: str = "text"
    content: str = ""
    metadata: dict = field(default_factory=dict)
    embedding: list[float] = field(default_factory=list)
    file_hash: str = ""
    status: str = "processing"
    release_date: Optional[date] = None
    id: Optional[str] = None


# ---------------------------------------------------------------------------
# Internal helpers
# ---------------------------------------------------------------------------

def _embedding_to_pg(embedding: list[float]) -> str:
    return str(embedding)


# ---------------------------------------------------------------------------
# Public API
# ---------------------------------------------------------------------------

async def insert_document(doc: DocumentRecord) -> str:
    """Insert a single document chunk into the documents table."""
    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            INSERT INTO documents (
                diploma_id,
                module_id,
                session_num,
                session_id,
                source_file,
                file_type,
                content_type,
                content,
                metadata,
                embedding,
                file_hash,
                status,
                release_date
            ) VALUES (
                %s, %s, %s, %s, %s, %s, %s, %s,
                %s::jsonb,
                %s::vector,
                %s, %s, %s
            )
            RETURNING id::text
        """
        params = (
            str(doc.diploma_id),
            doc.module_id,
            doc.session_num,
            doc.session_id,
            doc.source_file,
            doc.file_type,
            doc.content_type,
            doc.content,
            json.dumps(doc.metadata),
            _embedding_to_pg(doc.embedding),
            doc.file_hash,
            doc.status,
            doc.release_date,
        )
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, params)
                    row = await cur.fetchone()
            return str(row[0])
        except Exception:
            logger.exception("Error inserting document chunk source_file=%s via DB pool.", doc.source_file)
            raise

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        record = {
            "diploma_id": str(doc.diploma_id),
            "module_id": doc.module_id,
            "session_num": doc.session_num,
            "session_id": doc.session_id,
            "source_file": doc.source_file,
            "file_type": doc.file_type,
            "content_type": doc.content_type,
            "content": doc.content,
            "metadata": doc.metadata,
            "embedding": doc.embedding,
            "file_hash": doc.file_hash,
            "status": doc.status,
            "release_date": doc.release_date.isoformat() if doc.release_date else None,
        }
        res = await run_supabase_async(
            lambda: client.table("documents").insert(record).execute()
        )
        if res.data:
            return str(res.data[0]["id"])
        return ""
    except Exception:
        logger.exception("Error inserting document chunk via Supabase API.")
        raise


async def bulk_insert_documents(docs: list[DocumentRecord]) -> list[str]:
    """Insert multiple document chunks."""
    if not docs:
        raise ValueError("bulk_insert_documents requires at least one document.")

    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            INSERT INTO documents (
                diploma_id,
                module_id,
                session_num,
                session_id,
                source_file,
                file_type,
                content_type,
                content,
                metadata,
                embedding,
                file_hash,
                status,
                release_date
            )
            SELECT
                u.diploma_id,
                u.module_id,
                u.session_num,
                u.session_id,
                u.source_file,
                u.file_type,
                u.content_type,
                u.content,
                u.metadata::jsonb,
                u.embedding::vector,
                u.file_hash,
                u.status,
                u.release_date::date
            FROM unnest(
                %s::text[],
                %s::int[],
                %s::int[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[],
                %s::text[]
            ) AS u(
                diploma_id, module_id, session_num, session_id,
                source_file, file_type, content_type, content,
                metadata, embedding, file_hash,
                status, release_date
            )
            RETURNING id::text
        """
        params = (
            [str(d.diploma_id) for d in docs],
            [d.module_id for d in docs],
            [d.session_num for d in docs],
            [d.session_id for d in docs],
            [d.source_file for d in docs],
            [d.file_type for d in docs],
            [d.content_type for d in docs],
            [d.content for d in docs],
            [json.dumps(d.metadata) for d in docs],
            [_embedding_to_pg(d.embedding) for d in docs],
            [d.file_hash for d in docs],
            [d.status for d in docs],
            [d.release_date.isoformat() if d.release_date else None for d in docs],
        )
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, params)
                    rows = await cur.fetchall()
            return [str(row[0]) for row in rows]
        except Exception:
            logger.exception("Error during bulk_insert_documents via DB pool (%d docs).", len(docs))
            raise

    # Supabase HTTP API Client (batches of 100 for safety)
    try:
        client = get_supabase_client(use_service_role=True)
        inserted_ids = []
        batch_size = 100
        for i in range(0, len(docs), batch_size):
            batch = docs[i : i + batch_size]
            records = [
                {
                    "diploma_id": str(d.diploma_id),
                    "module_id": d.module_id,
                    "session_num": d.session_num,
                    "session_id": d.session_id,
                    "source_file": d.source_file,
                    "file_type": d.file_type,
                    "content_type": d.content_type,
                    "content": d.content,
                    "metadata": d.metadata,
                    "embedding": d.embedding,
                    "file_hash": d.file_hash,
                    "status": d.status,
                    "release_date": d.release_date.isoformat() if d.release_date else None,
                }
                for d in batch
            ]
            res = await run_supabase_async(
                lambda r=records: client.table("documents").insert(r).execute()
            )
            for item in res.data or []:
                inserted_ids.append(str(item["id"]))

        logger.info("Bulk-inserted %d document chunks via Supabase API.", len(inserted_ids))
        return inserted_ids
    except Exception:
        logger.exception("Error during bulk_insert_documents via Supabase API (%d docs).", len(docs))
        raise


async def update_document_status(doc_id: str, status: str) -> None:
    """Update the processing status of a single document chunk."""
    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            UPDATE documents
            SET    status     = %s,
                   updated_at = NOW()
            WHERE  id = %s::uuid
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, (status, doc_id))
            return
        except Exception:
            logger.exception("Error updating document status id=%s via DB pool.", doc_id)
            raise

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        await run_supabase_async(
            lambda: client.table("documents").update({"status": status}).eq("id", doc_id).execute()
        )
    except Exception:
        logger.exception("Error updating document status via Supabase API id=%s.", doc_id)
        raise


async def get_document_by_hash(
    file_hash: str,
    chunk_index: int,
    diploma_id: str,
) -> Optional[str]:
    """Check if a document chunk already exists (deduplication check)."""
    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            SELECT id::text
            FROM   documents
            WHERE  file_hash   = %s
              AND  (metadata->>'chunk_index')::int = %s
              AND  diploma_id  = %s
            LIMIT 1
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, (file_hash, chunk_index, str(diploma_id)))
                    row = await cur.fetchone()
            return row[0] if row else None
        except Exception:
            logger.exception("Error in get_document_by_hash via DB pool.")
            raise

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        res = await run_supabase_async(
            lambda: client.table("documents")
            .select("id")
            .eq("file_hash", file_hash)
            .ilike("diploma_id", diploma_id)
            .limit(10)
            .execute()
        )
        if res.data:
            return str(res.data[0]["id"])
        return None
    except Exception:
        logger.exception("Error in get_document_by_hash via Supabase API.")
        raise


async def delete_documents_by_file(
    source_file: str,
    diploma_id: str,
    module_id: Optional[int] = None,
    session_id: Optional[str] = None,
) -> int:
    """Delete all chunks associated with a given source file scoped by module and session."""
    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            DELETE FROM documents
            WHERE  source_file = %s
              AND  diploma_id  = %s
              AND  (%s::int IS NULL OR module_id = %s)
              AND  (%s::text IS NULL OR session_id = %s)
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(
                        sql,
                        (source_file, diploma_id, module_id, module_id, session_id, session_id),
                        prepare=False
                    )
                    count: int = cur.rowcount
            return count
        except Exception as e:
            logger.warning("Error deleting documents via DB pool: %s", e)
            return 0

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        query = client.table("documents").delete().eq("source_file", source_file).ilike("diploma_id", diploma_id)
        if module_id is not None:
            query = query.eq("module_id", module_id)
        if session_id is not None:
            query = query.eq("session_id", str(session_id))
        res = await run_supabase_async(lambda: query.execute())
        return len(res.data or [])
    except Exception as e:
        logger.warning("Error deleting documents via Supabase API: %s", e)
        return 0


async def get_documents_by_ids(ids: list[str]) -> list[dict]:
    """Fetch document chunk records by their UUIDs for citation verification."""
    if not ids:
        return []

    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            SELECT
                id::text,
                diploma_id,
                module_id,
                session_id,
                source_file,
                file_type,
                content_type,
                content,
                metadata,
                status,
                release_date,
                created_at,
                updated_at
            FROM documents
            WHERE id = ANY(%s::uuid[])
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, (ids,))
                    rows = await cur.fetchall()
                    col_names = [desc[0] for desc in cur.description]

            results: list[dict] = []
            for row in rows:
                record: dict[str, Any] = dict(zip(col_names, row))
                if isinstance(record.get("metadata"), str):
                    record["metadata"] = json.loads(record["metadata"])
                results.append(record)
            return results
        except Exception:
            logger.exception("Error fetching documents by ids via DB pool.")
            raise

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        res = await run_supabase_async(
            lambda: client.table("documents")
            .select("id, diploma_id, module_id, session_id, source_file, file_type, content_type, content, metadata, status, release_date, created_at, updated_at")
            .in_("id", ids)
            .execute()
        )
        results = []
        for row in res.data or []:
            meta = row.get("metadata")
            if isinstance(meta, str):
                meta = json.loads(meta)
            elif not isinstance(meta, dict):
                meta = {}
            row["metadata"] = meta
            results.append(row)
        return results
    except Exception:
        logger.exception("Error fetching documents by ids via Supabase API.")
        raise


async def get_ingestion_catalog_status(diploma_id: str) -> dict:
    """Fetch aggregated ingestion status, indexed files, chunk counts, and modules for a diploma."""
    from app.ingestion.loaders import SUPPORTED_EXTENSIONS
    disallowed = [".mp4", ".mov", ".mkv", ".avi", ".zip", ".rar", ".exe", ".iso", ".dmg", ".tar", ".gz"]

    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            SELECT
                source_file,
                module_id,
                session_id,
                file_type,
                status,
                COUNT(*) as chunk_count,
                MAX(created_at) as last_indexed
            FROM documents
            WHERE LOWER(diploma_id) = LOWER(%s)
            GROUP BY source_file, module_id, session_id, file_type, status
            ORDER BY module_id, session_id, source_file;
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, (str(diploma_id),))
                    rows = await cur.fetchall()

            files = []
            total_chunks = 0
            unique_files = set()
            modules_set = set()

            for row in rows:
                s_file, m_id, s_id, f_type, stat, count, last_idx = row
                unique_files.add(s_file)
                modules_set.add(m_id)
                total_chunks += count
                files.append({
                    "source_file": s_file,
                    "module_id": m_id,
                    "session_id": str(s_id),
                    "file_type": f_type,
                    "status": stat or "indexed",
                    "chunk_count": count,
                    "last_indexed": last_idx.isoformat() if hasattr(last_idx, 'isoformat') else str(last_idx) if last_idx else None
                })

            return {
                "diploma_id": diploma_id,
                "total_files": len(unique_files),
                "total_chunks": total_chunks,
                "total_modules": len(modules_set),
                "files": files,
                "supported_extensions": sorted(list(SUPPORTED_EXTENSIONS)),
                "disallowed_types": disallowed
            }
        except Exception:
            logger.exception("Error fetching ingestion status via DB pool.")
            raise

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        res = await run_supabase_async(
            lambda: client.table("documents")
            .select("source_file, module_id, session_id, file_type, status, created_at")
            .ilike("diploma_id", diploma_id)
            .execute()
        )

        grouped = {}
        for row in res.data or []:
            key = (row.get("source_file"), row.get("module_id"), str(row.get("session_id")), row.get("file_type"), row.get("status"))
            if key not in grouped:
                grouped[key] = {
                    "source_file": row.get("source_file"),
                    "module_id": row.get("module_id"),
                    "session_id": str(row.get("session_id") or "1"),
                    "file_type": row.get("file_type"),
                    "status": row.get("status") or "indexed",
                    "chunk_count": 0,
                    "last_indexed": row.get("created_at")
                }
            grouped[key]["chunk_count"] += 1
            if row.get("created_at"):
                grouped[key]["last_indexed"] = row.get("created_at")

        files = list(grouped.values())
        total_chunks = sum(f["chunk_count"] for f in files)
        unique_files = {f["source_file"] for f in files}
        modules_set = {f["module_id"] for f in files}

        return {
            "diploma_id": diploma_id,
            "total_files": len(unique_files),
            "total_chunks": total_chunks,
            "total_modules": len(modules_set),
            "files": sorted(files, key=lambda x: (x.get("module_id") or 0, str(x.get("session_id") or ""))),
            "supported_extensions": sorted(list(SUPPORTED_EXTENSIONS)),
            "disallowed_types": disallowed
        }
    except Exception:
        logger.exception("Error fetching ingestion status via Supabase API.")
        raise
