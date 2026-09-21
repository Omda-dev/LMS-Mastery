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


# Filename-based placement parsing. Only explicit keyword forms are accepted
# ('Module2_...', 'Session 3 ...') - deliberately NOT bare prefixes like 'm5'
# or 's2', and NOT bare leading digits ('2024_review.pdf' must not become
# module 2024). Numbers are clamped to 1..99 to catch pathological names.
# Note the boundaries: (?<![a-zA-Z]) allows '_Module3' style names while
# rejecting 'Submodule3'; (?!\d) rejects longer numbers ('Module100' must not
# match '10') without tripping on the following underscore, which a \b would.
_FILENAME_MODULE_RE = re.compile(r'(?<![a-zA-Z])module[\s_\-\.]*(\d{1,2})(?!\d)', re.IGNORECASE)
_FILENAME_SESSION_RE = re.compile(r'(?<![a-zA-Z])session[\s_\-\.]*(\d{1,2})(?!\d)', re.IGNORECASE)
_PLACEMENT_CLAMP = (1, 99)


def _parse_module_session_from_filename(name: str) -> tuple[int | None, int | None]:
    """Parse an explicit (module_id, session_num) pair from a *file* name.

    Recognises forms like 'Module2_Session2_Deck.pptx.pdf' or
    'Session 3 - Intro.pdf'. Either component may be absent. This exists
    because course files are frequently flattened into a single module/session
    folder before manual ingestion (e.g. everything dropped into
    'Module 1 - AI/Session 1/'), which silently mislabels modules 2+ content
    into module 1 scope. The folder structure remains authoritative whenever
    the filename carries no explicit module number.
    """
    module_id = session_num = None
    m = _FILENAME_MODULE_RE.search(name)
    if m:
        module_id = max(_PLACEMENT_CLAMP[0], min(_PLACEMENT_CLAMP[1], int(m.group(1))))
    s = _FILENAME_SESSION_RE.search(name)
    if s:
        session_num = max(_PLACEMENT_CLAMP[0], min(_PLACEMENT_CLAMP[1], int(s.group(1))))
    return module_id, session_num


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
        logger.debug("No module subdirectories found. Processing %d direct root file(s), module/session parsed from filenames when possible.", len(root_files))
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

def _resolve_placement(
    *,
    file_path: Path,
    module_id: int,
    module_name: str,
    session_id: str,
    session_name: str,
    session_num: int,
) -> tuple[int, str, str, str, int]:
    """Apply filename-derived module/session overrides to folder placement.

    Storage conventions match the rest of the pipeline exactly:
    ``module_id`` int, ``session_num`` int, ``session_id = f'{m}_{s}'``,
    names like 'Module 2' / 'Session 2' (same shapes the portal upload path
    synthesizes).

    Override rules (folder placement stays authoritative when the filename
    encodes nothing):
    * filename module parsed and different from the folder module → the file
      is reclassified to the filename module (session follows the filename
      too when present); a WARNING is logged so misplacements stay visible.
    * filename module agrees or is absent, but the filename session differs
      → session-only reclassification, also with a warning.
    """
    file_module, file_session = _parse_module_session_from_filename(file_path.name)

    if file_module is not None and file_module != module_id:
        old = (module_id, session_num)
        module_id = file_module
        module_name = f"Module {module_id}"
        if file_session is not None:
            session_num = file_session
        session_name = f"Session {session_num}"
        session_id = f"{module_id}_{session_num}"
        logger.warning(
            "PLACEMENT OVERRIDE: '%s' folder-assigned module/session %s but the "
            "filename encodes %s - indexing under module=%d session=%s (id=%s). "
            "Fix the source folder structure to silence this warning.",
            file_path.name,
            old,
            (file_module, file_session),
            module_id,
            session_num,
            session_id,
        )
        return module_id, module_name, session_id, session_name, session_num

    if file_session is not None and file_session != session_num:
        logger.warning(
            "PLACEMENT OVERRIDE: '%s' folder-assigned session %s but the filename "
            "encodes session %d - indexing under module=%d session=%d (id=%s).",
            file_path.name,
            session_num,
            file_session,
            module_id,
            file_session,
            f"{module_id}_{file_session}",
        )
        session_num = file_session
        session_name = f"Session {session_num}"
        session_id = f"{module_id}_{session_num}"

    return module_id, module_name, session_id, session_name, session_num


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

    module_id, module_name, session_id, session_name, session_num = _resolve_placement(
        file_path=file_path,
        module_id=module_id,
        module_name=module_name,
        session_id=session_id,
        session_name=session_name,
        session_num=session_num,
    )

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
