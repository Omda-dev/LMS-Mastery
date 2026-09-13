import logging
import sys
from typing import Optional

def setup_logging(level: str = 'INFO', request_id: Optional[str] = None) -> None:
    """Configure structured logging for the application."""
    fmt = '%(asctime)s | %(levelname)-8s | %(name)s | %(message)s'
    if request_id:
        fmt = f'%(asctime)s | %(levelname)-8s | req={request_id} | %(name)s | %(message)s'
    
    logging.basicConfig(
        level=getattr(logging, level.upper(), logging.INFO),
        format=fmt,
        handlers=[logging.StreamHandler(sys.stdout)]
    )
    
    # Suppress noisy third-party loggers
    logging.getLogger('httpx').setLevel(logging.WARNING)
    logging.getLogger('httpcore').setLevel(logging.WARNING)
    logging.getLogger('psycopg').setLevel(logging.WARNING)
    logging.getLogger('psycopg_pool').setLevel(logging.WARNING)
    logging.getLogger('sentence_transformers').setLevel(logging.WARNING)

def get_logger(name: str) -> logging.Logger:
    return logging.getLogger(name)
