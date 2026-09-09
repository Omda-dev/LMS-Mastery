"""
Async DB access for single-row JSON chat interactions (Supabase API & PostgreSQL).
"""
from dataclasses import dataclass
from datetime import datetime
from typing import Optional, Any
import json
import logging

from app.config import get_settings
from app.database.supabase_client import get_supabase_client, run_supabase_async

logger = logging.getLogger(__name__)


from datetime import datetime, timezone

def _format_created_at(dt: Any) -> Optional[str]:
    """Format any timestamp value into a standard ISO 8601 UTC string with timezone indicator."""
    if dt is None:
        return None
    if isinstance(dt, str):
        if not dt.endswith("Z") and "+" not in dt:
            return dt + "Z"
        return dt
    if isinstance(dt, datetime):
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=timezone.utc)
        return dt.isoformat()
    return str(dt)


async def insert_chat_turn(
    student_id: str,
    thread_id: str,
    group_id: str,
    user_message: str,
    assistant_message: str,
    cited_material_ids: Optional[list[str]] = None,
    refusal_category: Optional[str] = None
) -> None:
    """
    Save 1 complete Q&A turn (user request + assistant reply) as a single row in chat_messages.
    Never raises to caller.
    """
    try:
        cited_ids = cited_material_ids or []
        now_iso = datetime.now(timezone.utc).isoformat()
        turn_data = [
            {
                "role": "user",
                "content": user_message,
                "timestamp": now_iso
            },
            {
                "role": "assistant",
                "content": assistant_message,
                "cited_material_ids": cited_ids,
                "refusal_category": refusal_category,
                "timestamp": now_iso
            }
        ]

        settings = get_settings()
        if settings.supabase_db_url:
            from app.database.connection import get_connection
            async with get_connection() as conn:
                await conn.execute(
                    """
                    INSERT INTO chat_messages (student_id, thread_id, group_id, messages, created_at)
                    VALUES (%s, %s, %s, %s::jsonb, %s)
                    """,
                    (student_id, thread_id, str(group_id), json.dumps(turn_data), now_iso)
                )
            return

        # Supabase HTTP API Client
        client = get_supabase_client(use_service_role=True)
        await run_supabase_async(
            lambda: client.table("chat_messages").insert({
                "student_id": student_id,
                "thread_id": thread_id,
                "group_id": str(group_id),
                "messages": turn_data,
                "created_at": now_iso
            }).execute()
        )
    except Exception as e:
        logger.error(f"Failed to insert chat turn for thread {thread_id}: {e}")


async def get_student_threads(student_id: str, group_id: str, limit: int = 30) -> list[dict[str, Any]]:
    """
    Fetch unique threads for a student and group, ordered by latest message timestamp DESC.
    """
    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        try:
            async with get_connection() as conn:
                rows = await conn.execute(
                    """
                    SELECT DISTINCT ON (thread_id)
                        thread_id,
                        messages->0->>'content' AS preview_text,
                        created_at
                    FROM chat_messages
                    WHERE student_id = %s AND group_id = %s
                    ORDER BY thread_id, created_at DESC
                    LIMIT %s
                    """,
                    (student_id, group_id, limit)
                )
                records = await rows.fetchall()
                
                threads = []
                for row in records:
                    preview = str(row[1] or '')
                    threads.append({
                        'thread_id': str(row[0]),
                        'preview': preview[:60] + ('...' if len(preview) > 60 else ''),
                        'created_at': _format_created_at(row[2])
                    })
                
                threads.sort(key=lambda t: t['created_at'] or '', reverse=True)
                return threads
        except Exception as e:
            logger.error(f"Failed to fetch student threads via DB pool: {e}")
            return []

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        res = await run_supabase_async(
            lambda: client.table("chat_messages")
            .select("thread_id, messages, created_at")
            .eq("student_id", student_id)
            .ilike("group_id", group_id)
            .order("created_at", desc=True)
            .limit(limit * 2)
            .execute()
        )

        seen_threads = set()
        threads = []
        for row in res.data or []:
            t_id = str(row.get("thread_id", ""))
            if t_id and t_id not in seen_threads:
                seen_threads.add(t_id)
                msgs = row.get("messages")
                preview = ""
                if isinstance(msgs, list) and msgs:
                    preview = str(msgs[0].get("content", ""))
                threads.append({
                    "thread_id": t_id,
                    "preview": preview[:60] + ("..." if len(preview) > 60 else ""),
                    "created_at": _format_created_at(row.get("created_at"))
                })
                if len(threads) >= limit:
                    break
        return threads
    except Exception as e:
        logger.error(f"Failed to fetch student threads via Supabase API: {e}")
        return []


async def get_thread_messages(thread_id: str, limit: int = 20) -> list[dict[str, Any]]:
    """
    Fetch all Q&A messages for a specific thread_id, ordered by created_at ASC.
    Flattens the JSON message pairs into a single chronological message list.
    """
    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        try:
            async with get_connection() as conn:
                rows = await conn.execute(
                    """
                    SELECT messages, created_at
                    FROM chat_messages
                    WHERE thread_id = %s
                    ORDER BY created_at ASC
                    LIMIT %s
                    """,
                    (thread_id, limit)
                )
                records = await rows.fetchall()
                
                messages = []
                for row in records:
                    raw_messages = row[0]
                    turn = json.loads(raw_messages) if isinstance(raw_messages, str) else raw_messages
                    if isinstance(turn, list):
                        for msg in turn:
                            messages.append({
                                'role': msg.get('role', 'user'),
                                'content': msg.get('content', ''),
                                'cited_material_ids': msg.get('cited_material_ids', []),
                                'refusal_category': msg.get('refusal_category'),
                                'created_at': _format_created_at(msg.get("timestamp") or row[1])
                            })
                return messages
        except Exception as e:
            logger.error(f"Failed to fetch thread messages via DB pool for {thread_id}: {e}")
            return []

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        res = await run_supabase_async(
            lambda: client.table("chat_messages")
            .select("messages, created_at")
            .eq("thread_id", thread_id)
            .order("created_at", desc=False)
            .limit(limit)
            .execute()
        )

        messages = []
        for row in res.data or []:
            turn = row.get("messages")
            if isinstance(turn, str):
                turn = json.loads(turn)
            if isinstance(turn, list):
                for msg in turn:
                    messages.append({
                        "role": msg.get("role", "user"),
                        "content": msg.get("content", ""),
                        "cited_material_ids": msg.get("cited_material_ids", []),
                        "refusal_category": msg.get("refusal_category"),
                        "created_at": _format_created_at(msg.get("timestamp") or row.get("created_at"))
                    })
        return messages
    except Exception as e:
        logger.error(f"Failed to fetch thread messages via Supabase API for {thread_id}: {e}")
        return []


def _estimate_tokens(text: str) -> int:
    """Estimate token count (approx. 4 characters per token)."""
    return len(text) // 4 + 1


async def get_thread_messages_bounded(
    thread_id: str,
    max_tokens: int = 5000,
    max_turns: int = 5,
    exclude_refusals: bool = False
) -> list[dict[str, Any]]:
    """
    Fetch bounded Q&A messages for a thread_id, enforcing:
    1. Maximum turn count limit (default max_turns = 5 turns = 10 messages).
    2. Maximum token budget limit (default max_tokens = 5000 tokens).
    3. Optional refusal exclusion (exclude_refusals=True) to prevent rejected/out-of-scope
       exchanges from poisoning follow-up pronoun resolution in query rewriting.
    
    Safe fallback: Returns [] on DB error or missing thread, preventing 500 server error
    or cross-student data leakage.
    """
    if not thread_id:
        return []

    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        try:
            # Query a slightly larger pool of raw rows if filtering refusals so we still fulfill max_turns
            fetch_limit = max_turns * 3 if exclude_refusals else max_turns
            async with get_connection() as conn:
                rows = await conn.execute(
                    """
                    SELECT messages, created_at
                    FROM chat_messages
                    WHERE thread_id = %s
                    ORDER BY created_at DESC
                    LIMIT %s
                    """,
                    (thread_id, fetch_limit)
                )
                records = await rows.fetchall()

            if not records:
                return []

            valid_turns = []
            for row in records:
                raw_messages = row[0]
                turn = json.loads(raw_messages) if isinstance(raw_messages, str) else raw_messages
                if not isinstance(turn, list):
                    continue

                if exclude_refusals:
                    is_refusal_turn = any(
                        m.get("refusal_category") is not None for m in turn
                    )
                    if is_refusal_turn:
                        continue

                valid_turns.append((row[1], turn))
                if len(valid_turns) >= max_turns:
                    break

            total_tokens = 0
            accumulated_turns = []
            for created_at_val, turn in valid_turns:
                turn_tokens = sum(_estimate_tokens(str(m.get("content", ""))) for m in turn)
                if accumulated_turns and (total_tokens + turn_tokens > max_tokens):
                    break

                total_tokens += turn_tokens
                accumulated_turns.append((created_at_val, turn))

            accumulated_turns.reverse()
            messages = []
            for created_at_val, turn in accumulated_turns:
                for msg in turn:
                    messages.append({
                        "role": msg.get("role", "user"),
                        "content": msg.get("content", ""),
                        "cited_material_ids": msg.get("cited_material_ids", []),
                        "refusal_category": msg.get("refusal_category"),
                        "created_at": _format_created_at(msg.get("timestamp") or created_at_val)
                    })
            return messages
        except Exception as e:
            logger.error(f"[ChatHistory] Failed to fetch bounded thread messages via DB pool: {e}")
            return []

    # Supabase HTTP API Client
    try:
        client = get_supabase_client(use_service_role=True)
        fetch_limit = max_turns * 3 if exclude_refusals else max_turns
        res = await run_supabase_async(
            lambda: client.table("chat_messages")
            .select("messages, created_at")
            .eq("thread_id", thread_id)
            .order("created_at", desc=True)
            .limit(fetch_limit)
            .execute()
        )

        records = res.data or []
        if not records:
            return []

        valid_turns = []
        for row in records:
            turn = row.get("messages")
            if isinstance(turn, str):
                turn = json.loads(turn)
            if not isinstance(turn, list):
                continue

            if exclude_refusals:
                is_refusal_turn = any(
                    m.get("refusal_category") is not None for m in turn
                )
                if is_refusal_turn:
                    continue

            valid_turns.append((row.get("created_at"), turn))
            if len(valid_turns) >= max_turns:
                break

        total_tokens = 0
        accumulated_turns = []
        for created_at_val, turn in valid_turns:
            turn_tokens = sum(_estimate_tokens(str(m.get("content", ""))) for m in turn)
            if accumulated_turns and (total_tokens + turn_tokens > max_tokens):
                break

            total_tokens += turn_tokens
            accumulated_turns.append((created_at_val, turn))

        accumulated_turns.reverse()
        messages = []
        for created_at_val, turn in accumulated_turns:
            for msg in turn:
                messages.append({
                    "role": msg.get("role", "user"),
                    "content": msg.get("content", ""),
                    "cited_material_ids": msg.get("cited_material_ids", []),
                    "refusal_category": msg.get("refusal_category"),
                    "created_at": _format_created_at(msg.get("timestamp") or created_at_val)
                })
        return messages
    except Exception as e:
        logger.error(f"[ChatHistory] Failed to fetch bounded thread messages via Supabase API: {e}")
        return []

