from __future__ import annotations
import asyncio
import logging
from dataclasses import dataclass, field
from pathlib import Path

from app.ingestion.models import DocumentChunk
from app.ingestion.scanner import scan_course_folder
from app.ingestion.normalizer import normalize_file
from app.ingestion.chunker import chunk_document
from app.utils.hashing import hash_file
from app.database.documents import (
    insert_document, get_document_by_hash, get_existing_chunk_indices, delete_documents_by_file,
    DocumentRecord, update_document_status, bulk_insert_documents
)
from app.rag.embeddings import get_embeddings, embed_texts
from app.database.modules_sessions import upsert_module, upsert_session

logger = logging.getLogger(__name__)

from typing import Callable, Optional, Any

@dataclass
class IngestionResult:
    total_files: int = 0
    indexed_chunks: int = 0
    skipped_files: list[str] = field(default_factory=list)
    failed_files: list[str] = field(default_factory=list)
    file_records: list[Any] = field(default_factory=list)

async def ingest_course(
    course_root: Path,
    diploma_id: str = "diploma_001",
    force_reindex: bool = False,
    progress_callback: Optional[Callable[[int, int, str, str], Any]] = None
) -> IngestionResult:
    """
    Full ingestion pipeline:
    1. Scan folder structure
    2. For each file: check hash for duplicates
    3. If changed or force: delete old chunks, re-parse, rechunk, re-embed, reindex
    4. If unchanged: skip
    5. Return IngestionResult
    """
    result = IngestionResult()
    
    # 1. Scan folder
    file_records = scan_course_folder(course_root, str(diploma_id))
    result.total_files = len(file_records)
    result.file_records = file_records
    
    if not file_records:
        logger.warning(f"No files found to ingest in {course_root}")
        return result
        
    embeddings_model = get_embeddings()
    
    # Process files sequentially for now to avoid overloading memory
    for idx, fr in enumerate(file_records, start=1):
        if progress_callback:
            try:
                res = progress_callback(idx, result.total_files, fr.relative_path, "indexing")
                if asyncio.iscoroutine(res):
                    await res
            except Exception as e:
                logger.warning(f"Progress callback error: {e}")

        await _process_file(fr, str(diploma_id), force_reindex, embeddings_model, result)
        
    return result

async def _process_file(
    file_record,
    diploma_id: str,
    force_reindex: bool,
    embeddings_model,
    result: IngestionResult
) -> None:
    """Process a single file through the full ingestion pipeline."""
    try:
        current_hash = hash_file(file_record.path)
        
        # Fast path duplicate check: just check if chunk 0 exists for this file hash
        if not force_reindex:
            existing = await get_document_by_hash(current_hash, 0, str(diploma_id))
            if existing:
                logger.info(f"Skipping unchanged file: {file_record.relative_path}")
                result.skipped_files.append(file_record.relative_path)
                return
                
        logger.info(f"Ingesting file: {file_record.relative_path}")
        
        # Upsert catalog records for module and session
        try:
            await upsert_module(str(diploma_id), file_record.module_id, file_record.module_name)
            await upsert_session(str(diploma_id), file_record.module_id, file_record.session_id, file_record.session_name)
        except Exception as e:
            logger.warning(f"Failed to upsert catalog records for {file_record.relative_path}: {e}")

        # Parse
        parsed_doc = normalize_file(file_record)
        if not parsed_doc:
            logger.warning(f"Failed to parse: {file_record.relative_path}")
            result.failed_files.append(file_record.relative_path)
            return
            
        # Chunk
        chunks = chunk_document(parsed_doc, current_hash)
        if not chunks:
            logger.info(f"No content extracted from: {file_record.relative_path}")
            result.skipped_files.append(file_record.relative_path)
            return

        if not force_reindex:
            existing_indices = await get_existing_chunk_indices(current_hash, str(diploma_id))
            chunks_to_insert = [c for c in chunks if c.chunk_index not in existing_indices]

            if not chunks_to_insert:
                logger.info(f"All {len(chunks)} chunks already indexed for: {file_record.relative_path}")
                result.skipped_files.append(file_record.relative_path)
                return
        else:
            # Clean up old chunks for this file only if force_reindex is explicitly true
            deleted = await delete_documents_by_file(
                file_record.path.name,
                str(diploma_id),
                module_id=file_record.module_id,
                session_id=str(file_record.session_id) if file_record.session_id else None
            )
            if deleted > 0:
                logger.info(f"Deleted {deleted} old chunks for {file_record.path.name} (force_reindex)")
            chunks_to_insert = chunks

        # Embed and Insert only new or reindexed chunks
        inserted = await _embed_and_insert_chunks(
            chunks_to_insert, str(diploma_id), embeddings_model, current_hash
        )

        if inserted == 0 and not force_reindex:
            result.skipped_files.append(file_record.relative_path)
        else:
            result.indexed_chunks += inserted
            logger.info(f"Successfully indexed {inserted} new chunk(s) for {file_record.relative_path}")
        
    except Exception as e:
        logger.error(f"Error processing {file_record.relative_path}: {e}")
        result.failed_files.append(file_record.relative_path)

async def _embed_and_insert_chunks(
    chunks: list[DocumentChunk],
    diploma_id: str,
    embeddings_model,
    file_hash: str
) -> int:
    """Embed a batch of chunks and insert them. Returns count inserted."""
    # Embed in one batch
    texts = [c.content for c in chunks]
    embeddings = await embed_texts(texts)
    
    records = []
    for chunk, emb in zip(chunks, embeddings):
        record = DocumentRecord(
            diploma_id=str(diploma_id),
            module_id=chunk.module_id,
            session_num=chunk.session_num,
            session_id=chunk.session_id,
            source_file=chunk.source_file,
            file_type=chunk.file_type,
            content_type=chunk.content_type,
            content=chunk.content,
            metadata=chunk.metadata,
            embedding=emb,
            file_hash=file_hash,
            status='indexed'
        )
        records.append(record)
        
    if records:
        await bulk_insert_documents(records)
        
    return len(records)
