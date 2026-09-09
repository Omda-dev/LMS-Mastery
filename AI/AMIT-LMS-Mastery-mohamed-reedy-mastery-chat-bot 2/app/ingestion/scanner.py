"""Course folder scanner for the Mastery RAG ingestion pipeline.

Walks a course directory tree with the expected structure::

    course_root/
        Module 1 - Introduction/
            Session 1 - Overview/
                lecture.pdf
                slides.pptx
            Session 2 - Deep Dive/
                notebook.ipynb
        Module 2 - Advanced/
            ...

Each discovered file that matches a supported extension is represented as a
:class:`~app.ingestion.models.FileRecord`.
"""

import logging
import re
from pathlib import Path

from app.ingestion.models import FileRecord
from app.ingestion.loaders import SUPPORTED_EXTENSIONS

logger = logging.getLogger(__name__)

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

def _extract_number_from_name(name: str) -> int | None:
    """Extract integer from a folder or file name.

    Examples::

        'Module 2 Transformer & LLM Deep Dive' → 2
        'Module_02_Basics'                     → 2
        '02 - Session Two'                     → 2
        'Session 2 LLM Internals'              → 2
        '2. Basics'                            → 2

    Args:
        name: Raw directory or file name string.

    Returns:
        The parsed integer, or ``None`` if no number is found.
    """
    # 1. Match 'Module 2', 'Session 2', 'Mod 2', 'S 2', etc.
    match = re.search(r'(?:module|session|mod|sess|s|m)[\s_\-\.]*(\d+)', name, re.IGNORECASE)
    if match:
        return int(match.group(1))

    # 2. Match leading digits like '02 - ...' or '2. ...'
    match = re.search(r'^[\s_\-]*(\d+)', name)
    if match:
        return int(match.group(1))

    # 3. Fallback: search for any standalone number
    match = re.search(r'\b(\d+)\b', name)
    if match:
        return int(match.group(1))

    return None


def _normalize_name(name: str) -> str:
    """Strip leading numbers and common separators from *name*.

    Returns the human-readable portion of a folder name.  If stripping
    removes everything, the original *name* is returned unchanged.

    Examples::

        'Module 1 - Introduction'  → 'Introduction'
        '01_Session_Overview'      → 'Session_Overview'
        '2. Basics'                → 'Basics'

    Args:
        name: Raw directory name.

    Returns:
        Cleaned, human-readable name string.
    """
    cleaned = re.sub(r'^[\d\s\-\._ ]+', '', name).strip()
    return cleaned if cleaned else name


# ---------------------------------------------------------------------------
# Public API
# ---------------------------------------------------------------------------

def scan_course_folder(
    course_root: Path,
    diploma_id: str = "diploma_001",
) -> list[FileRecord]:
    """Recursively scan *course_root* and return a :class:`FileRecord` per file.

    Directory layout rules
    ----------------------
    * **First-level** subdirectories of *course_root* are treated as **Modules**.
    * **Second-level** subdirectories are treated as **Sessions**.
    * Files found directly inside a Module directory (not inside a Session
      sub-directory) are assigned to a synthetic *"General"* session.
    * Hidden directories/files (names starting with ``'.'``) are ignored.
    * Files with unsupported extensions are skipped and logged.

    ID assignment
    -------------
    * ``module_id``: integer parsed from the leading digits of the Module folder
      name; falls back to the 1-based enumeration index.
    * ``session_id``: ``f'{module_id}_{session_index}'`` where *session_index*
      is parsed from the Session folder name or is the 1-based enumeration
      index within the Module.

    Args:
        course_root: Absolute path to the top-level course directory.
        diploma_id: Identifier for the parent diploma/programme (unused
            internally but available for callers that need it).
        course_id: Identifier for this specific course (unused internally).

    Returns:
        List of :class:`~app.ingestion.models.FileRecord` objects for every
        supported file discovered under *course_root*.
    """
    course_root = Path(course_root).resolve()

    if not course_root.is_dir():
        logger.error("Course root '%s' is not a directory.", course_root)
        return []

    records: list[FileRecord] = []

    # Collect Module-level directories (first level), sorted for stability
    module_dirs = sorted(
        [d for d in course_root.iterdir() if d.is_dir() and not d.name.startswith('.')],
        key=lambda d: (
            _extract_number_from_name(d.name) if _extract_number_from_name(d.name) is not None else float('inf'),
            d.name,
        ),
    )

    for mod_idx, mod_dir in enumerate(module_dirs, start=1):
        raw_mod_name = mod_dir.name
        module_id = _extract_number_from_name(raw_mod_name) or mod_idx
        module_name = _normalize_name(raw_mod_name)

        logger.debug(
            "Scanning module %d ('%s') at '%s'.",
            module_id,
            module_name,
            mod_dir,
        )

        # Separate session subdirectories from files at the module level
        session_dirs = sorted(
            [
                d
                for d in mod_dir.iterdir()
                if d.is_dir() and not d.name.startswith('.')
            ],
            key=lambda d: (
                _extract_number_from_name(d.name)
                if _extract_number_from_name(d.name) is not None
                else float('inf'),
                d.name,
            ),
        )

        # Files sitting directly in the module dir → 'General' session
        direct_files = [
            f
            for f in mod_dir.iterdir()
            if f.is_file() and not f.name.startswith('.')
        ]

        if direct_files:
            # If there are no session subdirectories, direct files belong to Session 1 (e.g. '1_1')
            general_session_id = f'{module_id}_1' if not session_dirs else f'{module_id}_0'
            session_title = 'Session 1' if not session_dirs else 'General'
            for file_path in sorted(direct_files, key=lambda f: f.name):
                record = _make_record(
                    file_path=file_path,
                    course_root=course_root,
                    module_id=module_id,
                    module_name=module_name,
                    session_id=general_session_id,
                    session_name=session_title,
                    session_num=1,
                )
                if record is not None:
                    records.append(record)

        # Process each session subdirectory
        for sess_idx, sess_dir in enumerate(session_dirs, start=1):
            raw_sess_name = sess_dir.name
            parsed_sess_num = _extract_number_from_name(raw_sess_name)
            session_num = parsed_sess_num if parsed_sess_num is not None else sess_idx
            session_id = f'{module_id}_{session_num}'
            session_name = _normalize_name(raw_sess_name)

            logger.debug(
                "  Scanning session '%s' (id=%s) at '%s'.",
                session_name,
                session_id,
                sess_dir,
            )

            for file_path in sorted(sess_dir.rglob('*'), key=lambda f: str(f)):
                if not file_path.is_file():
                    continue
                if file_path.name.startswith('.'):
                    continue

                record = _make_record(
                    file_path=file_path,
                    course_root=course_root,
                    module_id=module_id,
                    module_name=module_name,
                    session_id=session_id,
                    session_name=session_name,
                    session_num=session_num,
                )
                if record is not None:
                    records.append(record)

    # If there are direct files in course_root and no module subdirectories exist
    root_files = [f for f in course_root.iterdir() if f.is_file() and not f.name.startswith('.')]
    if root_files and not module_dirs:
        logger.debug("No module subdirectories found. Processing %d direct root files under Module 1/Session 1.", len(root_files))
        for file_path in sorted(root_files, key=lambda f: f.name):
            record = _make_record(
                file_path=file_path,
                course_root=course_root,
                module_id=1,
                module_name="Module 1",
                session_id="1_1",
                session_name="Session 1",
                session_num=1,
            )
            if record is not None:
                records.append(record)

    logger.info(
        "scan_course_folder: discovered %d supported file(s) under '%s'.",
        len(records),
        course_root,
    )
    return records


# ---------------------------------------------------------------------------
# Private helpers
# ---------------------------------------------------------------------------

from app.ingestion.loaders.txt import is_sensitive_file

def _make_record(
    *,
    file_path: Path,
    course_root: Path,
    module_id: int,
    module_name: str,
    session_id: str,
    session_name: str,
    session_num: int = 1,
) -> FileRecord | None:
    if is_sensitive_file(file_path):
        logger.warning("SECURITY GUARD: Skipping sensitive file '%s'", file_path)
        return None

    ext = file_path.suffix.lower()
    if ext not in SUPPORTED_EXTENSIONS:
        logger.debug("Skipping unsupported file: '%s'", file_path)
        return None

    try:
        relative_path = str(file_path.relative_to(course_root))
    except ValueError:
        relative_path = str(file_path)

    return FileRecord(
        path=file_path,
        file_type=ext.lstrip('.'),
        module_id=module_id,
        module_name=module_name,
        session_id=session_id,
        session_name=session_name,
        session_num=session_num,
        relative_path=relative_path,
    )
