from __future__ import annotations
from typing import Optional, Union
from pydantic import BaseModel, Field


class IngestRequest(BaseModel):
    diploma_id: str = Field(..., description="Diploma string identifier (e.g. ai_mastery)")
    path: Optional[str] = Field(default=None, description="Path to a single course root folder")
    paths: Optional[list[str]] = Field(default=None, description="List of paths to multiple course/module folders")
    force_reindex: bool = Field(
        default=False,
        description="Force re-ingestion even if hash matches",
    )


class IngestResponse(BaseModel):
    success: bool
    total_files: int
    total_chunks: int
    failed_files: list[str] = Field(default_factory=list)
    skipped_files: list[str] = Field(default_factory=list)
    message: str


class IndexedFileInfo(BaseModel):
    source_file: str
    module_id: int
    session_id: str
    file_type: str
    status: str = "indexed"
    chunk_count: int = 0
    last_indexed: Optional[str] = None


class IngestStatusResponse(BaseModel):
    diploma_id: str
    total_files: int
    total_chunks: int
    total_modules: int
    files: list[IndexedFileInfo] = Field(default_factory=list)
    supported_extensions: list[str] = Field(default_factory=list)
    disallowed_types: list[str] = Field(default_factory=list)

