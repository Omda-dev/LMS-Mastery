from fastapi import APIRouter, HTTPException, BackgroundTasks, Form, File, UploadFile, Request
import logging
import tempfile
import shutil
from pathlib import Path
from typing import Optional

from app.schemas.ingestion import IngestRequest, IngestResponse, IngestStatusResponse
from app.ingestion.indexer import ingest_course
from app.ingestion.loaders import SUPPORTED_EXTENSIONS
from app.database.documents import get_ingestion_catalog_status

logger = logging.getLogger(__name__)

router = APIRouter(prefix="/ingest", tags=["Ingestion"])

@router.get("/status", response_model=IngestStatusResponse)
async def get_ingest_status_endpoint(diploma_id: str = "ai_mastery") -> IngestStatusResponse:
    """
    Get current database index status for a diploma, including all indexed files,
    chunk counts, module breakdowns, supported extensions, and disallowed file types.
    """
    try:
        data = await get_ingestion_catalog_status(diploma_id=diploma_id)
        return IngestStatusResponse(**data)
    except Exception as e:
        logger.error(f"Failed to fetch ingestion status: {e}")
        raise HTTPException(status_code=500, detail=str(e))


@router.post("", response_model=IngestResponse)
async def trigger_ingestion(body: IngestRequest, background_tasks: BackgroundTasks) -> IngestResponse:
    """
    Trigger course ingestion from one or multiple local folder paths on the server.
    """
    target_paths: list[Path] = []
    if body.paths:
        target_paths.extend([Path(p) for p in body.paths if p])
    if body.path:
        target_paths.append(Path(body.path))

    if not target_paths:
        raise HTTPException(status_code=400, detail="Please provide either 'path' or 'paths'.")

    for p in target_paths:
        if not p.exists() or not p.is_dir():
            raise HTTPException(status_code=400, detail=f"Directory not found: {p}")

    total_files = 0
    total_chunks = 0
    skipped_files = []
    failed_files = []

    try:
        for course_path in target_paths:
            logger.info(f"Ingesting folder: {course_path} for diploma {body.diploma_id}")
            result = await ingest_course(
                course_root=course_path,
                diploma_id=body.diploma_id,
                force_reindex=body.force_reindex
            )
            total_files += result.total_files
            total_chunks += result.indexed_chunks
            skipped_files.extend(result.skipped_files)
            failed_files.extend(result.failed_files)

        return IngestResponse(
            success=True,
            total_files=total_files,
            total_chunks=total_chunks,
            skipped_files=skipped_files,
            failed_files=failed_files,
            message=f"Successfully indexed {total_chunks} chunks from {total_files} files across {len(target_paths)} folder(s)."
        )
    except Exception as e:
        logger.error(f"Ingestion failed: {e}")
        raise HTTPException(status_code=500, detail=str(e))


@router.post("/upload", response_model=IngestResponse)
async def upload_and_ingest(
    diploma_id: str = Form(...),
    force_reindex: bool = Form(False),
    files: list[UploadFile] = File(...),
    relative_paths: list[str] = Form(...),
    module_id: Optional[int] = Form(None),
    session_id: Optional[str] = Form(None),
    module_name: Optional[str] = Form(None),
    session_name: Optional[str] = Form(None),
) -> IngestResponse:
    """
    Ingest a course uploaded directly from the browser or Laravel backend.
    Preserves module and session directory structure via relative_paths, or constructs
    Module/Session hierarchy if module_id and session_id are provided.
    """
    if not files or not relative_paths:
        raise HTTPException(status_code=400, detail="No files or relative paths provided.")

    # Create temporary workspace directory
    temp_dir = Path(tempfile.mkdtemp(prefix=f"mastery_upload_d{diploma_id}_"))

    try:
        logger.info(f"Receiving {len(files)} uploaded files for diploma {diploma_id}...")

        uploaded_valid_paths = []
        for upload_file, rel_path_str in zip(files, relative_paths):
            clean_rel = rel_path_str.lstrip("/").replace("\\", "/")
            ext = Path(clean_rel).suffix.lower()
            if ext not in SUPPORTED_EXTENSIONS or Path(clean_rel).name.startswith('.'):
                logger.info(f"Skipping unsupported upload file before writing: {clean_rel}")
                continue

            # If relative path has no subdirectories (flat file uploaded by Laravel backend)
            parts = Path(clean_rel).parts
            if len(parts) == 1:
                import re
                mod_num = module_id if module_id is not None else 1
                mod_str = f"Module {mod_num}" + (f" - {module_name}" if module_name else "")

                sess_num = None
                if session_name:
                    match = re.search(r'(?:session|sess|s)[\s_\-\.]*(\d+)', session_name, re.IGNORECASE)
                    if match:
                        sess_num = int(match.group(1))
                if sess_num is None:
                    sess_num = int(session_id) if (session_id and str(session_id).isdigit()) else 1

                sess_label = session_name if session_name else f"Session {sess_num}"
                if not sess_label.lower().startswith("session"):
                    sess_label = f"Session {sess_num} - {sess_label}"

                target_rel = Path(mod_str) / sess_label / clean_rel
            else:
                target_rel = Path(clean_rel)

            dest_path = temp_dir / target_rel
            dest_path.parent.mkdir(parents=True, exist_ok=True)
            contents = await upload_file.read()
            dest_path.write_bytes(contents)
            uploaded_valid_paths.append(str(target_rel))

        logger.info(f"Saved {len(uploaded_valid_paths)} valid upload files to temporary path {temp_dir}. Starting course scanner & indexer...")

        result = await ingest_course(
            course_root=temp_dir,
            diploma_id=str(diploma_id),
            force_reindex=force_reindex
        )

        return IngestResponse(
            success=True,
            total_files=result.total_files,
            total_chunks=result.indexed_chunks,
            skipped_files=result.skipped_files,
            failed_files=result.failed_files,
            message=f"Successfully uploaded and indexed {result.indexed_chunks} chunks from {result.total_files} files."
        )
    except Exception as e:
        logger.error(f"Folder upload ingestion failed: {e}")
        raise HTTPException(status_code=500, detail=str(e))
    finally:
        shutil.rmtree(temp_dir, ignore_errors=True)

import json
import asyncio
from fastapi.responses import StreamingResponse

@router.post("/upload/stream")
async def upload_and_ingest_stream(
    request: Request,
    diploma_id: str = Form(...),
    force_reindex: bool = Form(False),
    files: list[UploadFile] = File(...),
    relative_paths: list[str] = Form(...)
):
    """
    Ingest a course uploaded from the browser, streaming real-time SSE progress events
    for upload completion, discovered files list, and indexing percentage.
    Supports client cancellation and cleans up temporary resources immediately.
    """
    if not files or not relative_paths:
        raise HTTPException(status_code=400, detail="No files or relative paths provided.")

    async def event_generator():
        temp_dir = Path(tempfile.mkdtemp(prefix=f"mastery_upload_d{diploma_id}_"))
        task: Optional[asyncio.Task] = None
        try:
            # 1. Upload stage complete event
            yield f"data: {json.dumps({'stage': 'upload_complete', 'percent': 100, 'message': 'Files saved to workspace.'})}\n\n"
            await asyncio.sleep(0.05)

            valid_file_list = []
            for upload_file, rel_path_str in zip(files, relative_paths):
                if await request.is_disconnected():
                    logger.info(f"Client disconnected during file save for diploma {diploma_id}")
                    return

                clean_rel = rel_path_str.lstrip("/").replace("\\", "/")
                ext = Path(clean_rel).suffix.lower()
                if ext not in SUPPORTED_EXTENSIONS or Path(clean_rel).name.startswith('.'):
                    continue

                dest_path = temp_dir / clean_rel
                dest_path.parent.mkdir(parents=True, exist_ok=True)
                contents = await upload_file.read()
                dest_path.write_bytes(contents)
                valid_file_list.append(clean_rel)

            # 2. Files scanned event (returns array of valid relative paths for frontend list)
            yield f"data: {json.dumps({'stage': 'files_scanned', 'total_files': len(valid_file_list), 'files': valid_file_list})}\n\n"
            await asyncio.sleep(0.05)

            # 3. Indexing stage progress callback generator
            queue = asyncio.Queue()

            def on_progress(idx: int, total: int, rel_path: str, status: str):
                percent = int((idx / total) * 100)
                queue.put_nowait({
                    'stage': 'indexing',
                    'processed': idx,
                    'total': total,
                    'percent': percent,
                    'file': rel_path,
                    'status': status
                })

            # Run ingestion in background task so queue can be consumed
            task = asyncio.create_task(ingest_course(
                course_root=temp_dir,
                diploma_id=str(diploma_id),
                force_reindex=force_reindex,
                progress_callback=on_progress
            ))

            while not task.done() or not queue.empty():
                if await request.is_disconnected():
                    logger.info(f"Client disconnected during indexing for diploma {diploma_id}. Cancelling backend task...")
                    if task and not task.done():
                        task.cancel()
                    break

                try:
                    event_data = await asyncio.wait_for(queue.get(), timeout=0.1)
                    yield f"data: {json.dumps(event_data)}\n\n"
                except asyncio.TimeoutError:
                    await asyncio.sleep(0.05)

            if task and not task.cancelled():
                result = await task
                # 4. Completed event
                yield f"data: {json.dumps({'stage': 'completed', 'total_files': result.total_files, 'indexed_chunks': result.indexed_chunks, 'skipped': len(result.skipped_files), 'failed': len(result.failed_files), 'message': 'Ingestion finished successfully.'})}\n\n"

        except (asyncio.CancelledError, GeneratorExit):
            logger.info(f"Client aborted streamed ingestion connection for diploma {diploma_id}.")
            if task and not task.done():
                task.cancel()
            raise
        except Exception as e:
            logger.error(f"Streamed ingestion failed: {e}")
            yield f"data: {json.dumps({'stage': 'error', 'message': str(e)})}\n\n"
        finally:
            if task and not task.done():
                task.cancel()
                try:
                    await task
                except (asyncio.CancelledError, Exception):
                    pass
            shutil.rmtree(temp_dir, ignore_errors=True)
            logger.info(f"Cleaned up temporary upload directory {temp_dir}.")

    return StreamingResponse(event_generator(), media_type="text/event-stream")
