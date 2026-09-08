"""
FastAPI application entry point.
"""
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
    
    # Init PostgreSQL connection pool directly
    logger.info("Initializing database pool from DATABASE_URL...")
    conninfo = convert_url_to_conninfo(settings.database_url)
    await create_pool(conninfo)
    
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
    logger.info("Closing database pool...")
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
