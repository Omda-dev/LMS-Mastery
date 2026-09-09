"""
Supabase client helper for Mastery RAG platform.

Provides singleton access to the official Supabase Python client initialized
with SUPABASE_URL and SUPABASE_SERVICE_ROLE_KEY (or SUPABASE_ANON_KEY).
"""

import asyncio
import logging
from typing import Any, Callable, Optional
from supabase import create_client, Client
from app.config import get_settings

logger = logging.getLogger(__name__)

_supabase_client: Optional[Client] = None


def get_supabase_client(use_service_role: bool = True) -> Client:
    """
    Returns the singleton Supabase client instance.
    Defaults to using the service role key for full administrative and DB access.
    """
    global _supabase_client
    settings = get_settings()

    key = settings.supabase_service_role_key or settings.supabase_anon_key

    if not key:
        raise ValueError(
            "Neither SUPABASE_SERVICE_ROLE_KEY nor SUPABASE_ANON_KEY is configured."
        )

    if _supabase_client is None:
        logger.info(f"Initializing Supabase client with URL: {settings.supabase_url}")
        _supabase_client = create_client(settings.supabase_url, key)

    return _supabase_client


async def run_supabase_async(func: Callable[..., Any], *args: Any, **kwargs: Any) -> Any:
    """Execute a synchronous Supabase client operation in a worker thread."""
    loop = asyncio.get_event_loop()
    if kwargs:
        return await loop.run_in_executor(None, lambda: func(*args, **kwargs))
    return await loop.run_in_executor(None, func, *args)

