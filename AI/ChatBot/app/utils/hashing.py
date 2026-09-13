import hashlib
from pathlib import Path

def hash_file(file_path: Path) -> str:
    """Compute SHA-256 hash of file contents."""
    sha256 = hashlib.sha256()
    with open(file_path, 'rb') as f:
        for chunk in iter(lambda: f.read(65536), b''):
            sha256.update(chunk)
    return sha256.hexdigest()

def hash_content(content: str) -> str:
    """Compute SHA-256 hash of a string."""
    return hashlib.sha256(content.encode('utf-8')).hexdigest()

def chunk_hash(file_hash: str, chunk_index: int, source_file: str) -> str:
    """Deterministic hash for a specific chunk."""
    data = f"{file_hash}:{chunk_index}:{source_file}"
    return hashlib.sha256(data.encode('utf-8')).hexdigest()
