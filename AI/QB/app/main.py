from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware

from app.config import settings
from app.database import engine, Base
import app.models # Register all models

from app.api.exams import router as exams_router
from app.api.questions import router as questions_router
from app.api.question_bank import router as question_bank_router
from app.api.submissions import router as submissions_router
from app.api.ai_answering import router as ai_answering_router

app = FastAPI(
    title=settings.PROJECT_NAME,
    openapi_url=f"{settings.API_V1_STR}/openapi.json"
)

app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)

@app.middleware("http")
async def add_no_cache_headers(request, call_next):
    response = await call_next(request)
    response.headers["Cache-Control"] = "no-cache, no-store, must-revalidate"
    response.headers["Pragma"] = "no-cache"
    response.headers["Expires"] = "0"
    return response

from app.init_db import init_db
from app.services.embedding_service import preload_embedding_model

# Initialize database schema and preload local embedding model
init_db()
preload_embedding_model()

@app.on_event("startup")
def on_startup():
    init_db()
    preload_embedding_model()

app.include_router(exams_router, prefix=settings.API_V1_STR)
app.include_router(questions_router, prefix=settings.API_V1_STR, include_in_schema=False)
app.include_router(question_bank_router, prefix=settings.API_V1_STR)
app.include_router(ai_answering_router, prefix=settings.API_V1_STR)
app.include_router(submissions_router, prefix=settings.API_V1_STR, include_in_schema=False)

# Support /api/v1 alias prefix for frontend API conventions
if settings.API_V1_STR != "/api/v1":
    app.include_router(exams_router, prefix="/api/v1")
    app.include_router(questions_router, prefix="/api/v1", include_in_schema=False)
    app.include_router(question_bank_router, prefix="/api/v1")
    app.include_router(ai_answering_router, prefix="/api/v1")
    app.include_router(submissions_router, prefix="/api/v1", include_in_schema=False)

import os
from fastapi.staticfiles import StaticFiles
from fastapi.responses import FileResponse

if os.path.exists("static"):
    app.mount("/static", StaticFiles(directory="static"), name="static")

@app.get("/", include_in_schema=False)
def root():
    if os.path.exists("static/index.html"):
        return FileResponse("static/index.html")
    return {
        "service": settings.PROJECT_NAME,
        "status": "online",
        "docs_url": "/docs"
    }
