"""PPTX loader using python-pptx.

Extracts per-slide content (title, body text, speaker notes) from
PowerPoint files and returns one :class:`ParsedSection` per slide.
"""

import logging
from pathlib import Path

try:
    from pptx import Presentation
    from pptx.enum.shapes import PP_PLACEHOLDER
except ImportError:  # pragma: no cover
    Presentation = None       # type: ignore[assignment,misc]
    PP_PLACEHOLDER = None     # type: ignore[assignment]

from app.ingestion.models import ParsedSection
from app.ingestion.loaders.base import BaseLoader

logger = logging.getLogger(__name__)


def _get_slide_title(slide, slide_num: int) -> str:
    """Extract the title text from *slide*, falling back to a generic label.

    The function checks (in order):
    1. The standard title placeholder (``PP_PLACEHOLDER.TITLE`` or
       ``PP_PLACEHOLDER.CENTER_TITLE``).
    2. The first text box / shape that contains text, if no named
       placeholder exists.

    Args:
        slide: A :class:`pptx.slide.Slide` instance.
        slide_num: 1-based slide number used for the fallback label.

    Returns:
        The slide title string (stripped), or ``f'Slide {slide_num}'``.
    """
    # 1. Try official placeholder
    if slide.shapes.title is not None:
        title_text = slide.shapes.title.text.strip()
        if title_text:
            return title_text

    # 2. Walk all shapes looking for the first non-empty text box
    for shape in slide.shapes:
        if shape.has_text_frame:
            candidate = shape.text_frame.text.strip()
            if candidate:
                return candidate

    return f'Slide {slide_num}'


def _get_slide_body(slide, title_shape) -> str:
    """Return the concatenated body text from all non-title shapes.

    Args:
        slide: A :class:`pptx.slide.Slide` instance.
        title_shape: The shape that was identified as the title (may be
            ``None``).  It is excluded from the body output.

    Returns:
        A newline-joined string of all body text paragraphs.
    """
    lines: list[str] = []
    for shape in slide.shapes:
        if shape is title_shape:
            continue
        if not shape.has_text_frame:
            continue
        for para in shape.text_frame.paragraphs:
            para_text = para.text.strip()
            if para_text:
                lines.append(para_text)
    return '\n'.join(lines)


def _get_speaker_notes(slide) -> str:
    """Extract speaker notes from *slide*, returning an empty string if none.

    Args:
        slide: A :class:`pptx.slide.Slide` instance.

    Returns:
        The notes text (stripped), or an empty string.
    """
    try:
        notes_slide = slide.notes_slide
        notes_text = notes_slide.notes_text_frame.text.strip()
        return notes_text
    except Exception:
        return ''


class PPTXLoader(BaseLoader):
    """Loader for PowerPoint (.pptx / .ppt) files.

    Each slide is converted into one :class:`~app.ingestion.models.ParsedSection`
    containing the title, body text, and speaker notes.
    """

    @classmethod
    def supported_extensions(cls) -> list[str]:
        return ['.pptx', '.ppt']

    # ------------------------------------------------------------------
    # Public API
    # ------------------------------------------------------------------

    def load(self, file_path: Path) -> list[ParsedSection]:
        """Extract content from *file_path* and return one section per slide.

        Args:
            file_path: Path to the PPTX (or PPT) file.

        Returns:
            An ordered list of :class:`ParsedSection` objects, one per slide.
        """
        if Presentation is None:
            logger.error(
                "python-pptx is not installed. "
                "Install it with: pip install python-pptx"
            )
            return []

        file_path = Path(file_path)

        try:
            prs = Presentation(str(file_path))
        except Exception as exc:
            logger.error(
                "Failed to open PPTX '%s': %s", file_path, exc
            )
            return []

        sections: list[ParsedSection] = []

        for slide_num, slide in enumerate(prs.slides, start=1):
            # Identify the title shape so we can exclude it from the body
            title_shape = slide.shapes.title  # may be None

            title = _get_slide_title(slide, slide_num)
            body = _get_slide_body(slide, title_shape)
            notes = _get_speaker_notes(slide)

            # Compose the full content block
            parts: list[str] = []
            if body:
                parts.append(body)
            if notes:
                parts.append(f'[Speaker Notes]\n{notes}')

            content = '\n\n'.join(parts).strip()

            # If the slide is entirely empty, still emit a minimal section
            if not content:
                logger.debug(
                    "Slide %d of '%s' has no extractable text.",
                    slide_num,
                    file_path,
                )

            sections.append(
                ParsedSection(
                    content=content,
                    section_title=title,
                    slide=slide_num,
                    content_type='text',
                )
            )

        logger.info(
            "PPTXLoader: extracted %d slide(s) from '%s'.",
            len(sections),
            file_path,
        )
        return sections
