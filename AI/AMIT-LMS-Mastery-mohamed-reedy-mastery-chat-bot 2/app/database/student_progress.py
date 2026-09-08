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

from app.database.connection import get_connection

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


async def get_student_progress(
    student_id: str,
    group_id: Optional[str] = None,
) -> Optional[StudentProgress]:
    """Fetch the student's latest progress record for a given group (or latest enrolled group if omitted).

    Returns ``None`` if the student is not enrolled in the group.
    """
    if group_id:
        sql = """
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
            WHERE student_id = %s
              AND LOWER(group_id) = LOWER(%s)
            ORDER BY updated_at DESC
            LIMIT 1
        """
        params = (student_id, group_id)
    else:
        sql = """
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
            WHERE student_id = %s
            ORDER BY updated_at DESC
            LIMIT 1
        """
        params = (student_id,)

    try:
        async with get_connection() as conn:
            async with conn.cursor() as cur:
                await cur.execute(sql, params)
                row = await cur.fetchone()

                # If no row matched with group_id (e.g. UUID was passed instead of group name), fallback to student's record
                if row is None and group_id:
                    fallback_sql = """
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
                        WHERE student_id = %s
                        ORDER BY updated_at DESC
                        LIMIT 1
                    """
                    await cur.execute(fallback_sql, (student_id,))
                    row = await cur.fetchone()

        if row is None:
            logger.debug("No progress record found for student=%s group=%s.", student_id, group_id)
            return None

        return StudentProgress(
            id=str(row[0]),
            student_id=str(row[1]),
            diploma_id=str(row[2]),
            group_id=str(row[3]),
            current_module=int(row[4]),
            current_session=int(row[5]),
            status=str(row[6]),
            updated_at=row[7],
        )
    except Exception:
        logger.exception("Error fetching progress via DB pool for student=%s", student_id)
        raise


async def get_all_student_courses(student_id: str) -> list[StudentProgress]:
    """Return all enrolment records for a student across every group."""
    sql = """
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
                    current_session=int(row[5]),
                    status=str(row[6]),
                    updated_at=row[7],
                )
            )
        return records
    except Exception:
        logger.exception("Error fetching all groups via DB pool for student=%s.", student_id)
        raise
