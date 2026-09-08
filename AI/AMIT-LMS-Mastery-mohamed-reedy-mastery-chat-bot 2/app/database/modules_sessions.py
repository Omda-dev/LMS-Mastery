"""
Async DB access for modules and sessions catalog tables (PostgreSQL).
"""
import logging
from app.database.connection import get_connection

logger = logging.getLogger(__name__)


async def upsert_module(
    diploma_id: str,
    module_id: int,
    module_name: str
) -> None:
    """
    Insert or update a module entry in the modules table.
    """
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
    Insert or update a session entry in the sessions_chatbot table.
    """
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
    except Exception as e:
        logger.error(f"[Catalog] Failed to upsert session {session_id} via DB pool: {e}")
        raise


async def get_authorized_catalog(
    diploma_id: str,
    max_module: int
) -> list[dict]:
    """
    Fetch all unlocked modules and sessions for a given diploma up to max_module.
    Returns list of dicts: [{'module_id': 1, 'module_name': '...', 'sessions': [{'session_id': '1', 'session_name': '...'}]}]
    Includes fallback to documents table if catalog tables are empty.
    """
    sql = """
    SELECT m.module_id, m.module_name, s.session_id, s.session_name
    FROM modules m
    LEFT JOIN sessions_chatbot s ON LOWER(m.diploma_id) = LOWER(s.diploma_id) AND m.module_id = s.module_id
    WHERE LOWER(m.diploma_id) = LOWER(%s)
      AND m.module_id <= %s
    ORDER BY m.module_id, s.session_id;
    """
    try:
        async with get_connection() as conn:
            rows = await conn.execute(sql, (str(diploma_id), max_module))
            records = await rows.fetchall()
            
        if not records:
            fallback_sql = """
            SELECT DISTINCT module_id, session_id, source_file
            FROM documents
            WHERE LOWER(diploma_id) = LOWER(%s)
              AND module_id <= %s
            ORDER BY module_id, session_id;
            """
            async with get_connection() as conn:
                f_rows = await conn.execute(fallback_sql, (str(diploma_id), max_module))
                records = await f_rows.fetchall()
            
            modules_map = {}
            for row in records:
                mod_id = int(row[0])
                sess_id = str(row[1])
                src_file = str(row[2])
                if mod_id not in modules_map:
                    modules_map[mod_id] = {'module_id': mod_id, 'module_name': f'Module {mod_id}', 'sessions': []}
                if not any(s['session_id'] == sess_id for s in modules_map[mod_id]['sessions']):
                    modules_map[mod_id]['sessions'].append({'session_id': sess_id, 'session_name': f'Session {sess_id} ({src_file})'})
            return list(modules_map.values())

        modules_map = {}
        for row in records:
            mod_id = int(row[0])
            mod_name = str(row[1] or f'Module {mod_id}')
            sess_id = str(row[2]) if row[2] is not None else None
            sess_name = str(row[3] or f'Session {sess_id}') if sess_id else None
            
            if mod_id not in modules_map:
                modules_map[mod_id] = {'module_id': mod_id, 'module_name': mod_name, 'sessions': []}
            if sess_id and not any(s['session_id'] == sess_id for s in modules_map[mod_id]['sessions']):
                modules_map[mod_id]['sessions'].append({'session_id': sess_id, 'session_name': sess_name})
                
        return list(modules_map.values())
    except Exception as e:
        logger.error(f"[Catalog] Failed to fetch authorized catalog via DB pool: {e}")
        return []


async def get_future_locked_catalog(
    diploma_id: str,
    current_module: int
) -> list[dict]:
    """
    Fetch all future locked modules and sessions for a given diploma where module_id > current_module.
    """
    sql = """
    SELECT m.module_id, m.module_name, s.session_id, s.session_name
    FROM modules m
    LEFT JOIN sessions_chatbot s ON LOWER(m.diploma_id) = LOWER(s.diploma_id) AND m.module_id = s.module_id
    WHERE LOWER(m.diploma_id) = LOWER(%s)
      AND m.module_id > %s
    ORDER BY m.module_id, s.session_id;
    """
    try:
        async with get_connection() as conn:
            rows = await conn.execute(sql, (str(diploma_id), current_module))
            records = await rows.fetchall()
            
        if not records:
            fallback_sql = """
            SELECT DISTINCT module_id, session_id, source_file
            FROM documents
            WHERE LOWER(diploma_id) = LOWER(%s)
              AND module_id > %s
            ORDER BY module_id, session_id;
            """
            async with get_connection() as conn:
                f_rows = await conn.execute(fallback_sql, (str(diploma_id), current_module))
                records = await f_rows.fetchall()
            
            modules_map = {}
            for row in records:
                mod_id = int(row[0])
                sess_id = str(row[1])
                src_file = str(row[2])
                if mod_id not in modules_map:
                    modules_map[mod_id] = {'module_id': mod_id, 'module_name': f'Module {mod_id}', 'sessions': []}
                if not any(s['session_id'] == sess_id for s in modules_map[mod_id]['sessions']):
                    modules_map[mod_id]['sessions'].append({'session_id': sess_id, 'session_name': f'Session {sess_id}'})
            return list(modules_map.values())

        modules_map = {}
        for row in records:
            mod_id = int(row[0])
            mod_name = str(row[1] or f'Module {mod_id}')
            sess_id = str(row[2]) if row[2] is not None else None
            sess_name = str(row[3] or f'Session {sess_id}') if sess_id else None
            
            if mod_id not in modules_map:
                modules_map[mod_id] = {'module_id': mod_id, 'module_name': mod_name, 'sessions': []}
            if sess_id and not any(s['session_id'] == sess_id for s in modules_map[mod_id]['sessions']):
                modules_map[mod_id]['sessions'].append({'session_id': sess_id, 'session_name': sess_name})
                
        return list(modules_map.values())
    except Exception as e:
        logger.error(f"[Catalog] Failed to fetch locked catalog via DB pool: {e}")
        return []

