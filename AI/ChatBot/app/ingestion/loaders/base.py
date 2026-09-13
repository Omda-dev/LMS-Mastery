from abc import ABC, abstractmethod
from pathlib import Path

from app.ingestion.models import ParsedSection


class BaseLoader(ABC):
    """Abstract base class for all file-type loaders.

    Subclasses must implement :meth:`load` and :meth:`supported_extensions`.
    """

    @abstractmethod
    def load(self, file_path: Path) -> list[ParsedSection]:
        """Load *file_path* and return a list of :class:`ParsedSection` objects.

        Args:
            file_path: Absolute (or resolvable) path to the file.

        Returns:
            An ordered list of parsed sections extracted from the file.
        """
        ...

    @classmethod
    @abstractmethod
    def supported_extensions(cls) -> list[str]:
        """Return the lowercase file extensions this loader handles.

        Example::

            ['.pdf']
        """
        ...
