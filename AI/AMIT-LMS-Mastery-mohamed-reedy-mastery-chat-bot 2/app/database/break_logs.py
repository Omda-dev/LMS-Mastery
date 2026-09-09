"""
Async gatekeeper break-log data-access for the Mastery RAG platform (Supabase API & PostgreSQL).
"""

import logging
from datetime import datetime, timezone
from typing import Optional

from app.config import get_settings
from app.database.supabase_client import get_supabase_client, run_supabase_async

logger = logging.getLogger(__name__)


async def insert_break_log(
    student_id: str,
    question: str,
    result: str,
    refusal_category: str,
    context: Optional[str] = None,
) -> None:
    """Async log of a gatekeeper block.
    Inserts a row into the break_logs table. Never raises.
    """
    settings = get_settings()
    now = datetime.now(tz=timezone.utc)

    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
            INSERT INTO break_logs (
                student_id,
                question,
                result,
                refusal_category,
                context,
                created_at
            ) VALUES (
                %s, %s, %s, %s, %s, %s
            )
        """
        try:
            async with get_connection() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(
                        sql,
                        (student_id, question, result, refusal_category, context, now),
                    )
            return
        except Exception as e:
            logger.error("Failed to insert break_log via DB pool: %s", e)
            return

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        await run_supabase_async(
            lambda: client.table("break_logs").insert({
                "student_id": student_id,
                "question": question,
                "result": result,
                "refusal_category": refusal_category,
                "context": context,
                "created_at": now.isoformat(),
            }).execute()
        )
    except Exception as e:
        logger.error("Failed to insert break_log via Supabase API: %s", e)

