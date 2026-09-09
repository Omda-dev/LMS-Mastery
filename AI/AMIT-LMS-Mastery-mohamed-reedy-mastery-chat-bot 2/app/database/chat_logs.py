"""
Async chat metrics log data-access for the Mastery RAG platform (Supabase API & PostgreSQL).
"""

import json
import logging
from datetime import datetime, timezone
from typing import Optional

from app.config import get_settings
from app.database.supabase_client import get_supabase_client, run_supabase_async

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
    settings = get_settings()
    now = datetime.now(tz=timezone.utc)

    if settings.supabase_db_url:
        from app.database.connection import get_connection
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
            return
        except Exception as e:
            logger.error("Failed to insert chat_log via DB pool: %s", e)
            return

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        await run_supabase_async(
            lambda: client.table("chat_logs").insert({
                "student_id": student_id,
                "thread_id": thread_id,
                "model_version": model_version,
                "token_count": token_count,
                "latency_ms": latency_ms,
                "k_retrieval": k_retrieval,
                "whether_cited": whether_cited,
                "cited_material_ids": cited_material_ids or [],
                "created_at": now.isoformat(),
            }).execute()
        )
    except Exception as e:
        logger.error("Failed to insert chat_log via Supabase API: %s", e)

