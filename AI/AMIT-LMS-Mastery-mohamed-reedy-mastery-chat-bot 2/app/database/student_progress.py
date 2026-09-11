"""
Async student progress data-access functions for the Mastery RAG platform.

SECURITY NOTE: The ``current_module`` field returned by these functions is the
authoritative source for determining which content a student is allowed to
access.  Never derive module scope from user-supplied input — always fetch it
from the database via :func:`get_student_progress`.
"""

import logging
from dataclasses import dataclass
from datetime import datetime
from typing import Optional

from app.config import get_settings

logger = logging.getLogger(__name__)


@dataclass
class StudentProgress:
    """Represents a student's enrolment and progress record for a group/diploma."""

    id: str
    student_id: str
    diploma_id: str
    group_id: str
    current_module: int
    current_session: int
    status: str  # enrolled | completed | paused
    updated_at: datetime


def normalize_diploma_id(raw_diploma: Optional[str]) -> str:
    """Normalizes any diploma reference to the underlying indexed slug in PostgreSQL.

    Examples:
        'ai_mastery' -> 'ai'
        'testing_diploma' -> 'testing'
        'testing' -> 'testing'
        'Ai' -> 'ai'
    """
    if not raw_diploma:
        return "ai"
    d = str(raw_diploma).strip().lower()
    if d in ("ai", "ai_mastery", "01a080b1-bd22-7027-9c48-c47781b47603") or d.startswith("ai_"):
        return "ai"
    if d in ("testing", "testing_diploma", "testing-diploma") or "test" in d:
        return "testing"
    return d


async def get_student_progress(
    student_id: str,
    group_id: str,
    diploma_id: Optional[str] = None,
) -> Optional[StudentProgress]:
    """Fetch the student's latest progress record for a given group.

    Supports resolving UUIDs and human names for both student and group.
    Falls back gracefully if the student is enrolled but group ID format differs.
    """
    settings = get_settings()

    if settings.database_url:
        from app.database.connection import get_connection
        # Query 1: Exact or resolved match by student + group
        sql_exact = """
            SELECT
                id::text,
                student_id,
                diploma_id,
                group_id,
                current_module,
                COALESCE(current_session, 1) AS current_session,
                status,
                updated_at
            FROM student_progress
            WHERE (
                student_id = %s
                OR student_id IN (SELECT external_id FROM students WHERE id::text = %s)
                OR student_id IN (SELECT id::text FROM students WHERE external_id = %s)
            )
            AND (
                LOWER(group_id) = LOWER(%s)
                OR group_id IN (SELECT name FROM groups WHERE id::text = %s OR LOWER(external_id) = LOWER(%s))
                OR group_id IN (SELECT id::text FROM groups WHERE LOWER(name) = LOWER(%s))
            )
            ORDER BY updated_at DESC
            LIMIT 1
        """
        # Query 2: Fallback across any group for this student
        sql_fallback_student = """
            SELECT
                id::text,
                student_id,
                diploma_id,
                group_id,
                current_module,
                COALESCE(current_session, 1) AS current_session,
                status,
                updated_at
            FROM student_progress
            WHERE (
                student_id = %s
                OR student_id IN (SELECT external_id FROM students WHERE id::text = %s)
                OR student_id IN (SELECT id::text FROM students WHERE external_id = %s)
            )
            ORDER BY updated_at DESC
            LIMIT 1
        """
        # Query 3: Check if student exists in students or enrollments
        sql_enrollment = """
            SELECT
                s.id::text,
                COALESCE(s.external_id, s.id::text),
                COALESCE(g.name, e.group_id::text, %s) AS group_name
            FROM students s
            LEFT JOIN enrollments e ON e.student_id = s.id AND e.status = 'active'
            LEFT JOIN groups g ON g.id = e.group_id
            WHERE s.id::text = %s OR s.external_id = %s
            LIMIT 1
        """
        try:
            row = None
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql_exact, (student_id, student_id, student_id, group_id, group_id, group_id, group_id))
                    row = await cur.fetchone()

                    if row is None:
                        # Try student progress across any group
                        await cur.execute(sql_fallback_student, (student_id, student_id, student_id))
                        row = await cur.fetchone()

                    if row is None:
                        # Check students / enrollments table
                        await cur.execute(sql_enrollment, (group_id, student_id, student_id))
                        enr_row = await cur.fetchone()
                        if enr_row:
                            return StudentProgress(
                                id=f"auto_{student_id}",
                                student_id=student_id,
                                diploma_id=normalize_diploma_id(diploma_id) if diploma_id else "ai",
                                group_id=str(enr_row[2] or group_id),
                                current_module=1,
                                current_session=1,
                                status="enrolled",
                                updated_at=datetime.now(),
                            )

            if row is None:
                return None

            return StudentProgress(
                id=str(row[0]),
                student_id=str(row[1]),
                diploma_id=normalize_diploma_id(str(row[2])),
                group_id=str(row[3]),
                current_module=int(row[4]),
                current_session=int(row[5]),
                status=str(row[6]),
                updated_at=row[7],
            )
        except Exception:
            logger.exception("Error fetching progress via DB pool for student=%s", student_id)
            return None

    return None


async def get_all_student_courses(student_id: str) -> list[StudentProgress]:
    """Return all enrolment records for a student across every group."""
    settings = get_settings()

    if settings.database_url:
        from app.database.connection import get_connection
        sql = """
            SELECT
                id::text,
                student_id,
                diploma_id,
                group_id,
                current_module,
                status,
                updated_at
            FROM student_progress
            WHERE student_id = %s
            ORDER BY diploma_id, group_id, updated_at DESC
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(sql, (student_id,))
                    rows = await cur.fetchall()

            records: list[StudentProgress] = []
            for row in rows:
                records.append(
                    StudentProgress(
                        id=str(row[0]),
                        student_id=str(row[1]),
                        diploma_id=str(row[2]),
                        group_id=str(row[3]),
                        current_module=int(row[4]),
                        current_session=1,
                        status=str(row[5]),
                        updated_at=row[6],
                    )
                )
            return records
        except Exception:
            logger.exception("Error fetching all groups via DB pool for student=%s.", student_id)
            return []
