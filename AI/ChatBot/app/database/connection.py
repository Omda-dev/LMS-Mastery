"""
Async PostgreSQL connection pool module for Mastery RAG platform.

Uses psycopg_pool.AsyncConnectionPool for efficient connection management.
The pool is created once at startup and shared across the entire application.
"""

import asyncio
import logging
import sys
from contextlib import asynccontextmanager
from typing import AsyncGenerator, Optional
from urllib.parse import urlparse, urlunparse

if sys.platform == "win32":
    try:
        asyncio.set_event_loop_policy(asyncio.WindowsSelectorEventLoopPolicy())
    except Exception:
        pass

import psycopg_pool
from psycopg import AsyncConnection

logger = logging.getLogger(__name__)

# Module-level singleton pool
_pool: Optional[psycopg_pool.AsyncConnectionPool] = None


def convert_url_to_conninfo(url: str) -> str:
    """Convert a SQLAlchemy-style database URL to a libpq conninfo string.

    Strips the driver specifier from the scheme so that psycopg_pool can
    accept the URL directly.

    Example:
        ``postgresql+psycopg://user:pass@host:5432/db``
        → ``postgresql://user:pass@host:5432/db``

    Args:
        url: A database URL, optionally containing a ``+<driver>`` suffix in
            the scheme (e.g. ``postgresql+psycopg``).

    Returns:
        A libpq-compatible connection string with the driver suffix removed.
    """
    parsed = urlparse(url)
    scheme = parsed.scheme.decode() if isinstance(parsed.scheme, bytes) else str(parsed.scheme)
    if "+" in scheme:
        # Keep only the base part before the '+', e.g. "postgresql"
        scheme = scheme.split("+")[0]
    # Rebuild the URL with the cleaned scheme
    clean = parsed._replace(scheme=scheme)
    return urlunparse(clean)


async def create_pool(
    conninfo: str,
    min_size: int = 2,
    max_size: int = 10,
) -> None:
    """Initialise the global connection pool.

    Must be called once during application startup (e.g. from a lifespan
    handler) before any database access is attempted.

    Args:
        conninfo: A libpq-style connection string or URL.  If a
            SQLAlchemy-style URL (containing ``+psycopg``) is supplied it is
            automatically normalised via :func:`convert_url_to_conninfo`.
        min_size: Minimum number of connections kept alive in the pool.
        max_size: Maximum number of connections the pool may open.

    Raises:
        RuntimeError: If the pool has already been created.
    """
    global _pool

    if _pool is not None:
        logger.warning("create_pool() called but pool already exists – skipping.")
        return

    # Normalise SQLAlchemy-style URLs transparently
    conninfo = convert_url_to_conninfo(conninfo)

    logger.info(
        "Creating async connection pool (min=%d, max=%d).", min_size, max_size
    )

    _pool = psycopg_pool.AsyncConnectionPool(
        conninfo=conninfo,
        min_size=min_size,
        max_size=max_size,
        kwargs={"prepare_threshold": None},
        # Open the pool eagerly so that connection errors surface at startup
        open=False,
    )
    await _pool.open()
    # Wait until at least min_size connections are ready
    await _pool.wait()
    logger.info("Async connection pool is ready.")


async def close_pool() -> None:
    """Gracefully close the global connection pool.

    Should be called during application shutdown (e.g. from a lifespan
    handler).  Safe to call even if the pool was never opened.
    """
    global _pool

    if _pool is None:
        logger.debug("close_pool() called but no pool exists – nothing to do.")
        return

    logger.info("Closing async connection pool.")
    await _pool.close()
    _pool = None
    logger.info("Async connection pool closed.")


def get_pool() -> psycopg_pool.AsyncConnectionPool:
    """Return the global connection pool.

    Raises:
        RuntimeError: If :func:`create_pool` has not been called yet.
    """
    if _pool is None:
        raise RuntimeError(
            "Database pool is not initialised. "
            "Call `await create_pool(conninfo)` during application startup."
        )
    return _pool


@asynccontextmanager
async def get_connection() -> AsyncGenerator[AsyncConnection, None]:
    """Async context manager that yields a connection from the pool.

    The connection is automatically returned to the pool when the context
    exits, whether normally or via an exception.

    Usage::

        async with get_connection() as conn:
            row = await conn.fetchone("SELECT 1")

    Yields:
        An :class:`psycopg.AsyncConnection` checked out from the pool.

    Raises:
        RuntimeError: If the pool has not been initialised.
    """
    pool = get_pool()
    async with pool.connection() as conn:
        logger.debug("Connection acquired from pool.")
        try:
            yield conn
        except Exception:
            logger.debug("Exception occurred; connection will be returned to pool.")
            raise
        finally:
            logger.debug("Connection returned to pool.")
