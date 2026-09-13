"""Microsoft Word (.docx / .doc) file loader for RAG ingestion.

Parses .docx documents into ParsedSection objects using python-docx.
"""

import logging
from pathlib import Path
from app.ingestion.models import ParsedSection
from app.ingestion.loaders.base import BaseLoader

logger = logging.getLogger(__name__)


class DocxLoader(BaseLoader):
    """Loader for Microsoft Word documents (.docx, .doc)."""

    @classmethod
    def supported_extensions(cls) -> list[str]:
        return [".docx", ".doc"]

    def load(self, file_path: Path) -> list[ParsedSection]:
        file_path = Path(file_path)
        sections: list[ParsedSection] = []

        try:
            import docx

            doc = docx.Document(file_path)
            full_text = []

            for para in doc.paragraphs:
                text = para.text.strip()
                if text:
                    full_text.append(text)

            # Extract text from tables if present
            for table in doc.tables:
                for row in table.rows:
                    row_text = " | ".join(cell.text.strip() for cell in row.cells if cell.text.strip())
                    if row_text:
                        full_text.append(row_text)

            combined_text = "\n\n".join(full_text).strip()
            if combined_text:
                sections.append(
                    ParsedSection(
                        content=combined_text,
                        section_title=file_path.stem,
                        content_type="text",
                        extra_metadata={"file_ext": file_path.suffix.lower()},
                    )
                )
                logger.info(f"DocxLoader: Parsed {len(combined_text)} characters from '{file_path.name}'.")
            else:
                logger.warning(f"DocxLoader: No readable text in '{file_path.name}'.")

        except Exception as exc:
            logger.error(f"DocxLoader: Failed to parse '{file_path.name}': {exc}")

        return sections
