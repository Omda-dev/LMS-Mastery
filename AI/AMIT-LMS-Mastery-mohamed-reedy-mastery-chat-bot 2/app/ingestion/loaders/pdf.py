"""PDF loader using pypdf.

Extracts text per page from PDF files, detects section headings,
and returns one :class:`ParsedSection` per page.
"""

import logging
from pathlib import Path

try:
    import pypdf
except ImportError:  # pragma: no cover
    pypdf = None  # type: ignore[assignment]

from app.ingestion.models import ParsedSection
from app.ingestion.loaders.base import BaseLoader

logger = logging.getLogger(__name__)

# A line is treated as a section heading candidate if it is:
#   - Entirely upper-case (after stripping), OR
#   - Shorter than this threshold and immediately precedes paragraph text.
_HEADING_MAX_LEN = 80


def _is_heading_line(line: str) -> bool:
    """Return *True* when *line* looks like a section heading.

    Criteria (either is sufficient):
    * The stripped line is non-empty, entirely upper-case, and contains at
      least one letter.
    * The stripped line is shorter than :data:`_HEADING_MAX_LEN` characters
      and does not end with a period (i.e. it looks like a title rather than
      a sentence fragment).
    """
    stripped = line.strip()
    if not stripped:
        return False
    # All-caps heuristic
    if stripped.isupper() and any(c.isalpha() for c in stripped):
        return True
    # Short-line heuristic: short, non-sentence-ending line
    if len(stripped) < _HEADING_MAX_LEN and not stripped.endswith('.'):
        return True
    return False


def _detect_first_heading(text: str) -> str | None:
    """Return the first plausible heading found in *text*, or ``None``."""
    lines = text.splitlines()
    for line in lines:
        if _is_heading_line(line):
            return line.strip()
    return None


class PDFLoader(BaseLoader):
    """Loader for PDF files.

    Uses :mod:`pypdf` to extract per-page text.  Each page becomes one
    :class:`~app.ingestion.models.ParsedSection`.  A best-effort heading
    detection heuristic is applied to populate ``section_title``.
    """

    @classmethod
    def supported_extensions(cls) -> list[str]:
        return ['.pdf']

    # ------------------------------------------------------------------
    # Public API
    # ------------------------------------------------------------------

    def load(self, file_path: Path) -> list[ParsedSection]:
        """Extract text from *file_path* and return one section per page.

        Args:
            file_path: Path to the PDF file.

        Returns:
            A list of :class:`ParsedSection` objects, one per page that
            contains extractable text.  Pages with no text are silently
            skipped.
        """
        if pypdf is None:
            logger.error(
                "pypdf is not installed. Install it with: pip install pypdf"
            )
            return []

        file_path = Path(file_path)
        sections: list[ParsedSection] = []

        try:
            reader = pypdf.PdfReader(str(file_path))
        except Exception as exc:
            logger.error("Failed to open PDF '%s': %s", file_path, exc)
            return []

        # Handle encrypted PDFs
        if reader.is_encrypted:
            try:
                # Attempt decryption with an empty password (owner/user)
                result = reader.decrypt('')
                if result == pypdf.PasswordType.NOT_DECRYPTED:
                    logger.warning(
                        "PDF '%s' is encrypted and could not be decrypted "
                        "with an empty password. Skipping.",
                        file_path,
                    )
                    return []
            except Exception as exc:
                logger.warning(
                    "Error decrypting PDF '%s': %s. Skipping.",
                    file_path,
                    exc,
                )
                return []

        num_pages = len(reader.pages)
        logger.debug("PDF '%s' has %d page(s).", file_path, num_pages)

        for page_num, page in enumerate(reader.pages, start=1):
            try:
                text = page.extract_text() or ''
            except Exception as exc:
                logger.warning(
                    "Could not extract text from page %d of '%s': %s",
                    page_num,
                    file_path,
                    exc,
                )
                text = ''

            text = text.strip()
            if not text:
                logger.debug(
                    "Page %d of '%s' yielded no text; skipping.",
                    page_num,
                    file_path,
                )
                continue

            heading = _detect_first_heading(text)

            sections.append(
                ParsedSection(
                    content=text,
                    section_title=heading,
                    page=page_num,
                    content_type='text',
                )
            )

        logger.info(
            "PDFLoader: extracted %d section(s) from '%s'.",
            len(sections),
            file_path,
        )
        return sections
