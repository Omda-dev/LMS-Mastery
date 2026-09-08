from app.ingestion.models import FileRecord, ParsedDocument, ParsedSection
from app.ingestion.loaders import get_loader
import logging

logger = logging.getLogger(__name__)

def normalize_file(file_record: FileRecord) -> ParsedDocument | None:
    """
    Use the appropriate loader to parse a file and return a ParsedDocument.
    Returns None if the file cannot be parsed.
    """
    loader = get_loader(file_record.path)
    if loader is None:
        logger.warning(f"No loader for {file_record.path}")
        return None
    
    try:
        sections = loader.load(file_record.path)
        return ParsedDocument(
            module_id=file_record.module_id,
            module_name=file_record.module_name,
            session_id=file_record.session_id,
            session_name=file_record.session_name,
            session_num=file_record.session_num,
            source_file=file_record.path.name,
            file_type=file_record.file_type,
            relative_path=file_record.relative_path or f"{file_record.module_name}/{file_record.session_name}/{file_record.path.name}",
            sections=sections
        )
    except Exception as e:
        logger.error(f"Failed to parse {file_record.path}: {e}")
        return None
