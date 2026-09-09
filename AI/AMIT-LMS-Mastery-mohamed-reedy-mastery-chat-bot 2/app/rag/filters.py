from __future__ import annotations

from dataclasses import dataclass
from datetime import date
from typing import Optional

from app.database.student_progress import StudentProgress


@dataclass
class DocumentFilter:
    diploma_id: str
    max_module_id: int  # student.current_module – enforces the access boundary
    max_session_id: Optional[int] = None  # student.current_session – enforces session boundary
    session_id: Optional[str] = None
    release_date_filter: Optional[date] = None
    match_count: int = 10


def build_filter_from_progress(
    progress: StudentProgress,
    session_id: Optional[str] = None,
    release_date_filter: Optional[date] = None,
    match_count: int = 10,
) -> DocumentFilter:
    from app.database.student_progress import normalize_diploma_id
    return DocumentFilter(
        diploma_id=normalize_diploma_id(str(progress.diploma_id)),
        max_module_id=progress.current_module,
        max_session_id=progress.current_session,
        session_id=session_id,
        release_date_filter=release_date_filter,
        match_count=match_count,
    )
