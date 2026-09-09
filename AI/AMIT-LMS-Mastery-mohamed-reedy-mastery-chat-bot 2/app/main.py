"""
FastAPI application entry point.
"""
import sys
import asyncio

if sys.platform == "win32":
    for stream in (sys.stdout, sys.stderr):
        if hasattr(stream, "reconfigure"):
            stream.reconfigure(encoding="utf-8", errors="replace")
    try:
        asyncio.set_event_loop_policy(asyncio.WindowsSelectorEventLoopPolicy())
    except Exception:
        pass

from contextlib import asynccontextmanager
from fastapi import FastAPI
import logging

from app.config import get_settings
from app.utils.logging import setup_logging
from app.database.connection import create_pool, close_pool, convert_url_to_conninfo
from app.graph.graph import create_graph
from app.api.chat import router as chat_router
from app.api.ingestion import router as ingest_router

setup_logging()
logger = logging.getLogger(__name__)

@asynccontextmanager
async def lifespan(app: FastAPI):
    settings = get_settings()
    
    # Init Local PostgreSQL DB Pool (pgAdmin / local PostgreSQL service)
    db_url = settings.database_url or settings.supabase_db_url or "postgresql://postgres:1234@127.0.0.1:5432/mastery"
    logger.info("Initializing local PostgreSQL connection pool...")
    conninfo = convert_url_to_conninfo(db_url)
    await create_pool(conninfo)
    logger.info("✅ Local PostgreSQL database connected successfully.")

    # Auto-register PostgreSQL vector functions (match_documents)
    try:
        from pathlib import Path
        sql_file = Path(__file__).resolve().parent.parent / "sql" / "functions.sql"
        if sql_file.exists():
            from app.database.connection import get_connection
            async with get_connection() as conn:
                await conn.execute(sql_file.read_text(encoding="utf-8"))
            logger.info("✅ PostgreSQL vector functions (match_documents) registered/verified.")
    except Exception as e:
        logger.warning(f"Could not auto-register sql/functions.sql: {e}")
    
    # Warm up local AI models ONCE at startup (Embedding + Cross-Encoder Reranker)
    logger.info("⚡ Pre-loading local AI models into memory (Embedding + Reranker)...")
    import asyncio
    from app.rag.embeddings import get_embeddings
    from app.rag.reranker import _get_cross_encoder
    loop = asyncio.get_event_loop()
    await loop.run_in_executor(None, get_embeddings)
    await loop.run_in_executor(None, _get_cross_encoder)
    logger.info("✅ All local AI models pre-loaded in memory — zero cold-start delay.")
    
    # Compile graph
    logger.info("Compiling LangGraph pipeline...")
    app.state.graph = create_graph()
    
    yield
    
    # Shutdown DB pool
    logger.info("Closing local database pool...")
    await close_pool()

app = FastAPI(
    title="Mastery RAG Platform",
    description="Educational Hierarchical RAG Backend",
    version="1.0.0",
    lifespan=lifespan
)

from pathlib import Path
from fastapi.staticfiles import StaticFiles
from fastapi.responses import FileResponse

app.mount("/static", StaticFiles(directory="app/static"), name="static")

app.include_router(chat_router)
app.include_router(ingest_router)

@app.get("/")
async def serve_ui():
    return FileResponse(Path("app/static/index.html"))

@app.get("/health")
async def health_check():
    return {"status": "ok"}
