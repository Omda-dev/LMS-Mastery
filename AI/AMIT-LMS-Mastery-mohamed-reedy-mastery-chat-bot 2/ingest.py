import argparse
import asyncio
import logging
from pathlib import Path

from app.config import get_settings
from app.database.connection import create_pool, close_pool, convert_url_to_conninfo
from app.ingestion.indexer import ingest_course
from app.utils.logging import setup_logging

setup_logging()
logger = logging.getLogger("ingest")

async def main():
    parser = argparse.ArgumentParser(description="Ingest course materials into Mastery RAG.")
    parser.add_argument("--path", type=str, required=False, help="Path to a course root directory")
    parser.add_argument("--paths", nargs="+", required=False, help="Paths to multiple course/module directories")
    parser.add_argument("--diploma-id", type=str, required=True, help="Diploma ID (e.g. ai_mastery)")
    parser.add_argument("--course-id", type=int, required=False, default=1, help="Course ID")
    parser.add_argument("--force", action="store_true", help="Force reindexing of unchanged files")
    
    args = parser.parse_args()

    raw_paths = []
    if args.paths:
        raw_paths.extend(args.paths)
    if args.path:
        raw_paths.append(args.path)

    if not raw_paths:
        parser.error("Please specify either --path or --paths")
    
    settings = get_settings()
    if settings.supabase_db_url:
        conninfo = convert_url_to_conninfo(settings.supabase_db_url)
        await create_pool(conninfo)
    else:
        from app.database.supabase_client import get_supabase_client
        get_supabase_client(use_service_role=True)
    
    try:
        total_files = 0
        total_chunks = 0
        skipped = []
        failed = []

        for p_str in raw_paths:
            p = Path(p_str)
            if not p.exists() or not p.is_dir():
                logger.error(f"Directory not found: {p}")
                continue

            logger.info(f"Ingesting directory: {p}")
            result = await ingest_course(
                course_root=p,
                diploma_id=str(args.diploma_id),
                force_reindex=args.force
            )
            total_files += result.total_files
            total_chunks += result.indexed_chunks
            skipped.extend(result.skipped_files)
            failed.extend(result.failed_files)
        
        logger.info("=== Ingestion Summary ===")
        logger.info(f"Total files seen: {total_files}")
        logger.info(f"Total chunks indexed: {total_chunks}")
        logger.info(f"Skipped files: {len(skipped)}")
        logger.info(f"Failed files: {len(failed)}")
        
        if failed:
            logger.warning("Failed files list:")
            for f in failed:
                logger.warning(f" - {f}")
                
    finally:
        if settings.supabase_db_url:
            await close_pool()

if __name__ == "__main__":
    asyncio.run(main())
