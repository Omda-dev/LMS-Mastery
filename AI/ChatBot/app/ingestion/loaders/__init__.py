"""Loader registry for the Mastery RAG ingestion pipeline.

Import the concrete loaders and expose a unified registry plus a helper
factory function :func:`get_loader`.
"""

from pathlib import Path

from app.ingestion.loaders.base import BaseLoader
from app.ingestion.loaders.ipynb import IPYNBLoader
from app.ingestion.loaders.pdf import PDFLoader
from app.ingestion.loaders.pptx import PPTXLoader
from app.ingestion.loaders.txt import TextCodeLoader, ALL_TEXT_CODE_EXTENSIONS

# ---------------------------------------------------------------------------
# Registry
# ---------------------------------------------------------------------------

LOADER_REGISTRY: dict[str, type[BaseLoader]] = {
    '.pdf': PDFLoader,
    '.pptx': PPTXLoader,
    '.ppt': PPTXLoader,
    '.ipynb': IPYNBLoader,
}

# Dynamically map all text and code extensions to TextCodeLoader
for ext in ALL_TEXT_CODE_EXTENSIONS:
    LOADER_REGISTRY[ext] = TextCodeLoader

"""Mapping from lower-case file extension to the loader class that handles it."""

SUPPORTED_EXTENSIONS: set[str] = set(LOADER_REGISTRY.keys())
"""Set of file extensions that the ingestion pipeline can process."""

__all__ = [
    'BaseLoader',
    'PDFLoader',
    'PPTXLoader',
    'IPYNBLoader',
    'TextCodeLoader',
    'LOADER_REGISTRY',
    'SUPPORTED_EXTENSIONS',
    'get_loader',
]


# ---------------------------------------------------------------------------
# Factory
# ---------------------------------------------------------------------------

def get_loader(file_path: Path) -> BaseLoader | None:
    """Return an instantiated loader for *file_path*, or ``None`` if unsupported.

    The lookup is based solely on the file extension (lower-cased); the file
    does **not** need to exist at the time of this call.

    Args:
        file_path: Path whose suffix determines the loader to use.

    Returns:
        A fresh instance of the appropriate :class:`BaseLoader` subclass, or
        ``None`` when no loader is registered for the extension.

    Example::

        loader = get_loader(Path('slides.pptx'))
        if loader is not None:
            sections = loader.load(Path('slides.pptx'))
    """
    ext = Path(file_path).suffix.lower()
    loader_class = LOADER_REGISTRY.get(ext)
    if loader_class is None:
        return None
    return loader_class()
