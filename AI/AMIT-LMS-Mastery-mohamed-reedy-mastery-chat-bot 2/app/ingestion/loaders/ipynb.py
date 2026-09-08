"""Jupyter notebook loader.

Parses ``.ipynb`` files as raw JSON (no code execution) and groups cells into
logical sections consisting of a leading markdown block followed by the code
cells that belong to it.  Returns one :class:`ParsedSection` per logical group.
"""

import json
import logging
import re
from pathlib import Path

from app.ingestion.models import ParsedSection
from app.ingestion.loaders.base import BaseLoader

logger = logging.getLogger(__name__)

# Regex that matches an ATX-style markdown heading (# … through ###### …)
_HEADING_RE = re.compile(r'^#{1,6}\s+(.+)', re.MULTILINE)


def _extract_heading(source: str) -> str | None:
    """Return the first markdown heading found in *source*, or ``None``."""
    match = _HEADING_RE.search(source)
    if match:
        return match.group(1).strip()
    return None


def _cell_source(cell: dict) -> str:
    """Return the cell source as a single string regardless of nbformat."""
    src = cell.get('source', '')
    if isinstance(src, list):
        return ''.join(src)
    return src


def _cell_type(cell: dict) -> str:
    """Return the normalised cell type (``'markdown'``, ``'code'``, …)."""
    return cell.get('cell_type', 'unknown').lower()


class IPYNBLoader(BaseLoader):
    """Loader for Jupyter Notebook (``.ipynb``) files.

    Cells are grouped into logical sections:

    * A section starts whenever a **markdown** cell is encountered that begins
      with a heading (``#``… ``######``), or at the very first cell.
    * All subsequent cells (markdown continuations *and* code cells) up to the
      next section boundary are collected into the same section.
    * Code cell source is truncated to :attr:`MAX_CODE_LENGTH` characters to
      avoid bloating the index.
    * Execution outputs are **never** included (security/privacy requirement).
    """

    MAX_CODE_LENGTH: int = 3000

    @classmethod
    def supported_extensions(cls) -> list[str]:
        return ['.ipynb']

    # ------------------------------------------------------------------
    # Public API
    # ------------------------------------------------------------------

    def load(self, file_path: Path) -> list[ParsedSection]:
        """Parse *file_path* and return one section per logical group.

        Args:
            file_path: Path to the ``.ipynb`` file.

        Returns:
            An ordered list of :class:`ParsedSection` objects.
        """
        file_path = Path(file_path)

        try:
            with file_path.open('r', encoding='utf-8') as fh:
                nb = json.load(fh)
        except (OSError, json.JSONDecodeError) as exc:
            logger.error(
                "Failed to read notebook '%s': %s", file_path, exc
            )
            return []

        nbformat_major = nb.get('nbformat', 4)
        if nbformat_major < 4:
            logger.warning(
                "Notebook '%s' uses nbformat %s (< 4).  "
                "Attempting best-effort parsing.",
                file_path,
                nbformat_major,
            )

        # nbformat 4 → cells at top level; nbformat 3 → worksheets[0].cells
        cells: list[dict] = []
        if 'cells' in nb:
            cells = nb['cells']
        elif 'worksheets' in nb:
            for ws in nb.get('worksheets', []):
                cells.extend(ws.get('cells', []))

        if not cells:
            logger.debug("Notebook '%s' contains no cells.", file_path)
            return []

        sections = self._group_into_sections(cells)

        logger.info(
            "IPYNBLoader: extracted %d section(s) from '%s'.",
            len(sections),
            file_path,
        )
        return sections

    # ------------------------------------------------------------------
    # Internal helpers
    # ------------------------------------------------------------------

    def _group_into_sections(self, cells: list[dict]) -> list[ParsedSection]:
        """Group *cells* into logical sections and build :class:`ParsedSection` objects.

        A new section boundary is declared at:
        * The very first cell (index 0), always.
        * Any markdown cell that starts with an ATX heading (``#``).

        Args:
            cells: Raw cell dictionaries from the notebook JSON.

        Returns:
            List of :class:`ParsedSection` instances.
        """
        # Bucket cells into groups: List[List[Tuple[global_index, cell_dict]]]
        groups: list[list[tuple[int, dict]]] = []
        current_group: list[tuple[int, dict]] = []

        for idx, cell in enumerate(cells):
            ctype = _cell_type(cell)
            source = _cell_source(cell).strip()

            if ctype == 'markdown' and _HEADING_RE.match(source):
                # Start a new section at every top-level heading
                if current_group:
                    groups.append(current_group)
                current_group = [(idx, cell)]
            else:
                if not current_group:
                    # No heading seen yet — open an implicit first group
                    current_group = [(idx, cell)]
                else:
                    current_group.append((idx, cell))

        if current_group:
            groups.append(current_group)

        return [self._build_section(group) for group in groups]

    def _build_section(
        self, group: list[tuple[int, dict]]
    ) -> ParsedSection:
        """Produce a single :class:`ParsedSection` from a *group* of cells.

        Args:
            group: Non-empty list of ``(global_cell_index, cell_dict)`` tuples.

        Returns:
            A populated :class:`ParsedSection`.
        """
        first_idx = group[0][0]

        markdown_parts: list[str] = []
        code_parts: list[str] = []
        section_title: str | None = None

        for _idx, cell in group:
            ctype = _cell_type(cell)
            source = _cell_source(cell).strip()

            if not source:
                continue

            if ctype == 'markdown':
                if section_title is None:
                    section_title = _extract_heading(source)
                markdown_parts.append(source)
            elif ctype == 'code':
                # Truncate very long code cells
                if len(source) > self.MAX_CODE_LENGTH:
                    source = (
                        source[: self.MAX_CODE_LENGTH]
                        + f'\n... [truncated at {self.MAX_CODE_LENGTH} chars]'
                    )
                code_parts.append(source)
            # Raw / other cell types are silently skipped

        # Determine composite cell_type label
        has_md = bool(markdown_parts)
        has_code = bool(code_parts)

        if has_md and has_code:
            composite_cell_type = 'mixed'
        elif has_code:
            composite_cell_type = 'code'
        else:
            composite_cell_type = 'markdown'

        # content_type drives embedding model selection
        content_type = 'code' if has_code else 'markdown'

        # Build full content text
        content_blocks: list[str] = []
        if markdown_parts:
            content_blocks.append('\n\n'.join(markdown_parts))
        if code_parts:
            fenced = ['```python\n' + cp + '\n```' for cp in code_parts]
            content_blocks.append('\n\n'.join(fenced))

        content = '\n\n'.join(content_blocks).strip()

        return ParsedSection(
            content=content,
            section_title=section_title,
            cell_index=first_idx,
            cell_type=composite_cell_type,
            content_type=content_type,
        )
