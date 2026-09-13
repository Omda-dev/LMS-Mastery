from __future__ import annotations
from dataclasses import dataclass, field
from pathlib import Path
from typing import Optional


@dataclass
class FileRecord:
    """Represents a discovered file in the course hierarchy."""

    path: Path
    file_type: str          # pdf | pptx | ipynb | txt | md | docx
    module_id: int
    module_name: str
    session_id: str
    session_name: str
    session_num: int = 1
    relative_path: str = "" # relative to course root


@dataclass
class ParsedSection:
    """A single logical section extracted from a file."""

    content: str
    section_title: Optional[str] = None
    page: Optional[int] = None
    slide: Optional[int] = None
    cell_index: Optional[int] = None
    cell_type: Optional[str] = None     # markdown | code
    content_type: str = 'text'          # text | code | markdown
    extra_metadata: dict = field(default_factory=dict)


@dataclass
class ParsedDocument:
    """Normalized representation of all sections from a file."""

    module_id: int
    module_name: str
    session_id: str
    session_name: str
    session_num: int = 1
    source_file: str = ""
    file_type: str = ""
    relative_path: str = ""
    sections: list[ParsedSection] = field(default_factory=list)


@dataclass
class DocumentChunk:
    """A single embeddable chunk ready for indexing."""

    content: str
    content_type: str
    source_file: str
    file_type: str
    module_id: int
    module_name: str
    session_id: str
    session_name: str
    session_num: int = 1
    chunk_index: int = 0
    section_title: Optional[str] = None
    page: Optional[int] = None
    slide: Optional[int] = None
    cell_index: Optional[int] = None
    cell_type: Optional[str] = None
    metadata: dict = field(default_factory=dict)
    file_hash: str = ''
