"""
Async DB access for modules and sessions catalog tables (Supabase API & PostgreSQL).
"""
import logging
from app.config import get_settings
from app.database.supabase_client import get_supabase_client, run_supabase_async

logger = logging.getLogger(__name__)


async def upsert_module(
    diploma_id: str,
    module_id: int,
    module_name: str
) -> None:
    """
    Insert or update a module entry in the modules table.
    """
    from app.database.student_progress import normalize_diploma_id
    diploma_id = normalize_diploma_id(diploma_id)

    settings = get_settings()
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
        INSERT INTO modules (diploma_id, module_id, module_name, updated_at)
        VALUES (%s, %s, %s, NOW())
        ON CONFLICT (diploma_id, module_id)
        DO UPDATE SET module_name = EXCLUDED.module_name, updated_at = NOW();
        """
        try:
            async with get_connection() as conn:
                await conn.execute(sql, (str(diploma_id), module_id, module_name), prepare=False)
            logger.debug(f"[Catalog] Upserted module {module_id}: {module_name!r}")
            return
        except Exception as e:
            logger.error(f"[Catalog] Failed to upsert module {module_id} via DB pool: {e}")
            raise


async def upsert_session(
    diploma_id: str,
    module_id: int,
    session_id: str,
    session_name: str
) -> None:
    """
    Insert or update a session entry in the sessions table.
    """
    from app.database.student_progress import normalize_diploma_id
    diploma_id = normalize_diploma_id(diploma_id)
    settings = get_settings()
    if settings.supabase_db_url or settings.database_url:
        from app.database.connection import get_connection
        sql = """
        INSERT INTO sessions_chatbot (diploma_id, module_id, session_id, session_name, updated_at)
        VALUES (%s, %s, %s, %s, NOW())
        ON CONFLICT (diploma_id, module_id, session_id)
        DO UPDATE SET session_name = EXCLUDED.session_name, updated_at = NOW();
        """
        try:
            async with get_connection() as conn:
                await conn.execute(sql, (str(diploma_id), module_id, session_id, session_name), prepare=False)
            logger.debug(f"[Catalog] Upserted session {session_id}: {session_name!r}")
            return
        except Exception as e:
            logger.error(f"[Catalog] Failed to upsert session {session_id} via DB pool: {e}")
            raise


async def get_diploma_syllabus_partitioned(
    diploma_id: str,
    max_module: int
) -> dict:
    """
    Fetch all modules and sessions for a given diploma and partition into:
    - 'unlocked': modules <= max_module
    - 'locked_future': modules > max_module
    """
    from app.database.student_progress import normalize_diploma_id
    diploma_id = normalize_diploma_id(diploma_id)

    settings = get_settings()
    all_modules = []
    
    if settings.supabase_db_url:
        from app.database.connection import get_connection
        sql = """
        SELECT m.module_id, m.module_name, s.session_id, s.session_name
        FROM modules m
        LEFT JOIN sessions_chatbot s ON LOWER(m.diploma_id) = LOWER(s.diploma_id) AND m.module_id = s.module_id
        WHERE LOWER(m.diploma_id) = LOWER(%s)
        ORDER BY m.module_id, s.session_id;
        """
        try:
            async with get_connection() as conn:
                rows = await conn.execute(sql, (str(diploma_id),))
                records = await rows.fetchall()
                
            if not records:
                fallback_sql = """
                SELECT DISTINCT module_id, session_id, source_file
                FROM documents
                WHERE LOWER(diploma_id) = LOWER(%s)
                ORDER BY module_id, session_id;
                """
                async with get_connection() as conn:
                    f_rows = await conn.execute(fallback_sql, (str(diploma_id),))
                    records = await f_rows.fetchall()
                
                modules_map = {}
                for row in records:
                    mod_id = int(row[0])
                    sess_id = str(row[1])
                    src_file = str(row[2])
                    if mod_id not in modules_map:
                        modules_map[mod_id] = {'module_id': mod_id, 'module_name': f'Module {mod_id}', 'sessions': []}
                    if not any(s['session_id'] == sess_id for s in modules_map[mod_id]['sessions']):
                        modules_map[mod_id]['sessions'].append({
                            'session_id': sess_id, 
                            'session_name': f'Session {sess_id} ({src_file})'
                        })
                all_modules = list(modules_map.values())
            else:
                modules_map = {}
                for row in records:
                    mod_id = int(row[0])
                    mod_name = str(row[1] or f'Module {mod_id}')
                    sess_id = str(row[2]) if row[2] is not None else None
                    sess_name = str(row[3] or f'Session {sess_id}') if sess_id else None
                    
                    if mod_id not in modules_map:
                        modules_map[mod_id] = {'module_id': mod_id, 'module_name': mod_name, 'sessions': []}
                    if sess_id and not any(s['session_id'] == sess_id for s in modules_map[mod_id]['sessions']):
                        modules_map[mod_id]['sessions'].append({
                            'session_id': sess_id, 
                            'session_name': sess_name
                        })
                all_modules = list(modules_map.values())
        except Exception as e:
            logger.error(f"[Catalog] Failed to fetch partitioned syllabus via DB pool: {e}")

    unlocked = [m for m in all_modules if m['module_id'] <= max_module]
    locked_future = [m for m in all_modules if m['module_id'] > max_module]
    return {
        "unlocked": unlocked,
        "locked_future": locked_future
    }


async def get_authorized_catalog(
    diploma_id: str,
    max_module: int
) -> list[dict]:
    """
    Fetch all unlocked modules and sessions for a given diploma up to max_module.
    Returns list of dicts: [{'module_id': 1, 'module_name': '...', 'sessions': [{'session_id': '1', 'session_name': '...'}]}]
    """
    res = await get_diploma_syllabus_partitioned(diploma_id, max_module)
    return res.get("unlocked", [])

