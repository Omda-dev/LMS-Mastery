import logging
from typing import List, Dict, Any, Optional
from contextlib import contextmanager

from app.config import settings

logger = logging.getLogger(__name__)

_PSYCOPG_AVAILABLE = False
try:
    import psycopg
    from psycopg.rows import dict_row
    _PSYCOPG_AVAILABLE = True
except ImportError:
    try:
        import psycopg2 as psycopg
        import psycopg2.extras
        _PSYCOPG_AVAILABLE = True
    except ImportError:
        _PSYCOPG_AVAILABLE = False

def is_db_available() -> bool:
    """Checks whether psycopg is installed and the PostgreSQL server is reachable."""
    if not _PSYCOPG_AVAILABLE:
        return False
    try:
        conn_str = settings.get_conn_str()
        if hasattr(psycopg, "connect"):
            with psycopg.connect(conn_str, connect_timeout=2) as conn:
                with conn.cursor() as cur:
                    cur.execute("SELECT 1;")
                    return True
    except Exception as e:
        logger.debug(f"[DB Health] Connection check failed: {e}")
        return False
    return False

@contextmanager
def get_db_connection():
    """Yields a database connection with dictionary rows or None if unavailable."""
    if not _PSYCOPG_AVAILABLE:
        yield None
        return

    conn = None
    try:
        conn_str = settings.get_conn_str()
        if "rows" in dir(psycopg):
            # psycopg 3
            conn = psycopg.connect(conn_str, row_factory=dict_row)
        else:
            # psycopg2
            conn = psycopg.connect(conn_str)
        yield conn
    except Exception as e:
        logger.warning(f"[DB] Could not connect to PostgreSQL: {e}")
        yield None
    finally:
        if conn:
            try:
                conn.close()
            except Exception:
                pass

def execute_query(sql: str, params: Optional[tuple] = None) -> List[Dict[str, Any]]:
    """
    Executes a SELECT query and returns a list of dictionaries.
    Returns empty list if DB is offline or query fails.
    """
    if not _PSYCOPG_AVAILABLE:
        logger.info("[DB] psycopg not installed; returning empty query result.")
        return []

    with get_db_connection() as conn:
        if conn is None:
            return []
        try:
            with conn.cursor() as cur:
                cur.execute(sql, params or ())
                if hasattr(cur, "fetchall"):
                    rows = cur.fetchall()
                    if not rows:
                        return []
                    if isinstance(rows[0], dict):
                        return rows
                    if hasattr(rows[0], "keys") or hasattr(rows[0], "items"):
                        return [dict(r) for r in rows]
                    if hasattr(cur, "description") and cur.description:
                        columns = [col[0] for col in cur.description]
                        return [dict(zip(columns, row)) for row in rows]
                    return [dict(r) for r in rows]
            return []
        except Exception as e:
            logger.error(f"[DB] Error executing query: {e}\nSQL: {sql}\nParams: {params}")
            return []
