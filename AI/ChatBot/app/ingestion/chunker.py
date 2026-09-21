from __future__ import annotations
import logging
from app.ingestion.models import ParsedDocument, ParsedSection, DocumentChunk
from app.config import get_settings

logger = logging.getLogger(__name__)

# Chunk sizing is configurable via CHUNK_SIZE / CHUNK_OVERLAP (characters).
# These module constants are only last-resort fallbacks if settings fail to load.
MAX_CHUNK_CHARS = 1000  # ~250 tokens per chunk with E5-grade models
MIN_CHUNK_CHARS = 50    # Skip very short sections
OVERLAP_CHARS = 150     # Overlap for context continuity


def _chunk_params() -> tuple[int, int]:
    """Resolve chunk size/overlap from settings, with safety clamps.

    The previous implementation ignored config entirely and hard-coded
    4000/400 chars. Size is clamped to >= 200 chars; overlap is clamped to
    [0, size // 2] so chunks always progress forward.
    """
    try:
        settings = get_settings()
        size = max(200, int(settings.chunk_size))
        overlap = max(0, min(int(settings.chunk_overlap), size // 2))
        return size, overlap
    except Exception as e:  # pragma: no cover - settings should always load
        logger.warning("Chunk params fell back to defaults (%s)", e)
        return MAX_CHUNK_CHARS, OVERLAP_CHARS

def chunk_document(doc: ParsedDocument, file_hash: str) -> list[DocumentChunk]:
    """
    Convert a ParsedDocument into embeddable DocumentChunks.
    """
    max_chunk_chars, overlap_chars = _chunk_params()
    chunks = []
    global_index = 0
    buffer = ""
    buffer_section = None
    
    for section in doc.sections:
        text = section.content.strip()
        if not text:
            continue
            
        # If very short, buffer it
        if len(text) < MIN_CHUNK_CHARS:
            if buffer:
                buffer += "\n\n" + text
            else:
                buffer = text
                buffer_section = section
            continue
            
        # Process buffer if exists
        if buffer:
            combined = buffer + "\n\n" + text
            if len(combined) <= max_chunk_chars:
                # Merge them
                text = combined
                # keep current section as primary
            else:
                # Flush buffer as its own chunk
                chunks.append(_build_chunk(buffer, buffer_section or section, doc, global_index, file_hash))
                global_index += 1
            buffer = ""
            buffer_section = None
            
        # If text is too long, split it
        if len(text) > max_chunk_chars:
            parts = _split_text_with_overlap(text, max_chunk_chars, overlap_chars)
            for i, part in enumerate(parts):
                chunks.append(_build_chunk(part, section, doc, global_index, file_hash, sub_chunk=i))
                global_index += 1
        else:
            chunks.append(_build_chunk(text, section, doc, global_index, file_hash))
            global_index += 1
            
    # Flush remaining buffer
    if buffer:
        chunks.append(_build_chunk(buffer, buffer_section or doc.sections[-1], doc, global_index, file_hash))
        
    return chunks

def _split_text_with_overlap(text: str, max_chars: int, overlap: int) -> list[str]:
    """
    Split text into chunks of max_chars with overlap.
    Try to split at sentence boundaries ('. ' or '\n') when possible.
    """
    chunks = []
    start = 0
    text_len = len(text)
    
    while start < text_len:
        end = start + max_chars
        if end >= text_len:
            chunks.append(text[start:])
            break
            
        # Try to find a good split point
        split_point = text.rfind('\n\n', start, end)
        if split_point == -1 or split_point < start + max_chars // 2:
            split_point = text.rfind('\n', start, end)
            if split_point == -1 or split_point < start + max_chars // 2:
                split_point = text.rfind('. ', start, end)
                
        if split_point != -1 and split_point > start + max_chars // 2:
            end = split_point + 1 # Include the newline or period
            
        chunks.append(text[start:end].strip())
        start = end - overlap
        if start < 0:
            start = 0
            
    return chunks

def _build_chunk(
    content: str,
    section: ParsedSection,
    doc: ParsedDocument,
    chunk_index: int,
    file_hash: str,
    sub_chunk: int = 0
) -> DocumentChunk:
    """Build a DocumentChunk from a section and its document context."""
    metadata = section.extra_metadata.copy()
    if section.section_title:
        metadata['section_title'] = section.section_title
    if section.page is not None:
        metadata['page'] = section.page
    if section.slide is not None:
        metadata['slide'] = section.slide
    if section.cell_index is not None:
        metadata['cell_index'] = section.cell_index
        metadata['notebook_cell'] = section.cell_index
    if section.cell_type:
        metadata['cell_type'] = section.cell_type
    if sub_chunk > 0:
        metadata['sub_chunk'] = sub_chunk

    metadata['chunk_index'] = chunk_index
    metadata['module_name'] = doc.module_name
    metadata['session_name'] = doc.session_name
    metadata['relative_path'] = getattr(doc, 'relative_path', '') or f"{doc.module_name}/{doc.session_name}/{doc.source_file}"

    return DocumentChunk(
        content=content,
        content_type=section.content_type,
        source_file=doc.source_file,
        file_type=doc.file_type,
        module_id=doc.module_id,
        module_name=doc.module_name,
        session_id=doc.session_id,
        session_name=doc.session_name,
        session_num=doc.session_num,
        chunk_index=chunk_index,
        section_title=section.section_title,
        page=section.page,
        slide=section.slide,
        cell_index=section.cell_index,
        cell_type=section.cell_type,
        metadata=metadata,
        file_hash=file_hash
    )
