"""
Async chat metrics log data-access for the Mastery RAG platform (PostgreSQL).
"""

import json
import logging
from datetime import datetime, timezone
from typing import Optional

from app.database.connection import get_connection

logger = logging.getLogger(__name__)


async def insert_chat_log(
    student_id: str,
    thread_id: str,
    model_version: str,
    token_count: Optional[int],
    latency_ms: float,
    k_retrieval: int,
    whether_cited: bool,
    cited_material_ids: list[str],
) -> None:
    """Async chat metrics log.
    Inserts a telemetry row into the chat_logs table. Never raises.
    """
    now = datetime.now(tz=timezone.utc)
    sql = """
        INSERT INTO chat_logs (
            student_id,
            thread_id,
            model_version,
            token_count,
            latency_ms,
            k_retrieval,
            whether_cited,
            cited_material_ids,
            created_at
        ) VALUES (
            %s, %s, %s, %s, %s, %s, %s, %s::text[], %s
        )
    """
    try:
        async with get_connection() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    sql,
                    (
                        student_id,
                        thread_id,
                        model_version,
                        token_count,
                        latency_ms,
                        k_retrieval,
                        whether_cited,
                        cited_material_ids,
                        now,
                    ),
                )
    except Exception as e:
        logger.error("Failed to insert chat_log via DB pool: %s", e)

