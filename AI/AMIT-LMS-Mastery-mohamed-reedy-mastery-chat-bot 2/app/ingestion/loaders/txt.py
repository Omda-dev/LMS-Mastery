"""Text and Source Code file loader.

Loads plain text, markdown, configuration, and programming source code files
(.txt, .md, .py, .java, .cpp, .c, .cs, .js, .ts, .json, .yaml, .sql, etc.)
and parses them into ParsedSection objects.
"""

import logging
from pathlib import Path
from app.ingestion.models import ParsedSection
from app.ingestion.loaders.base import BaseLoader

logger = logging.getLogger(__name__)

CODE_EXTENSIONS: set[str] = {
    '.py', '.java', '.cpp', '.c', '.h', '.hpp', '.cs', '.js', '.ts',
    '.jsx', '.tsx', '.go', '.rs', '.sh', '.kt', '.swift', '.php', '.rb',
    '.sql', '.html', '.css'
}

TEXT_EXTENSIONS: set[str] = {
    '.txt', '.md', '.markdown', '.rst', '.json', '.yaml', '.yml', '.xml',
    '.csv', '.ini', '.conf'
}

ALL_TEXT_CODE_EXTENSIONS: set[str] = CODE_EXTENSIONS | TEXT_EXTENSIONS

SENSITIVE_FILENAME_PATTERNS = {
    'env', '.env', 'secret', 'credential', 'private_key', 'id_rsa', 'id_ed25519', 'token'
}

SENSITIVE_EXTENSIONS = {
    '.env', '.key', '.pem', '.p12', '.pfx', '.crt', '.cer', '.keystore', '.log'
}


def is_sensitive_file(file_path: Path) -> bool:
    """Return True if a file contains sensitive keys, credentials, or environment configs."""
    name_lower = file_path.name.lower()
    ext_lower = file_path.suffix.lower()

    if ext_lower in SENSITIVE_EXTENSIONS:
        return True
    if name_lower.startswith('.env') or name_lower.startswith('env.'):
        return True
    if any(pat in name_lower for pat in SENSITIVE_FILENAME_PATTERNS):
        return True
    return False


class TextCodeLoader(BaseLoader):
    """Loader for plain text and programming language source code files."""

    @classmethod
    def supported_extensions(cls) -> list[str]:
        return sorted(list(ALL_TEXT_CODE_EXTENSIONS))

    def load(self, file_path: Path) -> list[ParsedSection]:
        file_path = Path(file_path)
        ext = file_path.suffix.lower()

        if is_sensitive_file(file_path):
            logger.warning(f"TextCodeLoader: SECURITY GUARD blocked sensitive file '{file_path.name}'.")
            return []

        if ext not in ALL_TEXT_CODE_EXTENSIONS:
            logger.warning(f"TextCodeLoader: Extension '{ext}' not supported for {file_path}")
            return []

        try:
            with open(file_path, 'r', encoding='utf-8', errors='replace') as f:
                raw_text = f.read()
        except Exception as exc:
            logger.error(f"TextCodeLoader: Failed to read file {file_path}: {exc}")
            return []

        raw_text = raw_text.strip()
        if not raw_text:
            logger.debug(f"TextCodeLoader: File {file_path} is empty; skipping.")
            return []

        is_code = ext in CODE_EXTENSIONS
        content_type = 'code' if is_code else ('markdown' if ext in ('.md', '.markdown') else 'text')

        sections: list[ParsedSection] = []

        # Split long files into logical blocks if needed
        lines = raw_text.splitlines()
        if len(lines) <= 150:
            # Short file: single section
            sections.append(
                ParsedSection(
                    content=raw_text,
                    section_title=file_path.name,
                    content_type=content_type,
                    extra_metadata={'file_ext': ext}
                )
            )
        else:
            # Long file: break into ~100-line chunk blocks preserving headings or functions
            chunk_size = 100
            for i in range(0, len(lines), chunk_size):
                block_lines = lines[i:i + chunk_size]
                block_text = "\n".join(block_lines).strip()
                if block_text:
                    sections.append(
                        ParsedSection(
                            content=block_text,
                            section_title=f"{file_path.name} (Lines {i + 1}-{i + len(block_lines)})",
                            content_type=content_type,
                            extra_metadata={'file_ext': ext, 'start_line': i + 1}
                        )
                    )

        logger.info(f"TextCodeLoader: Extracted {len(sections)} section(s) from '{file_path.name}' ({ext}).")
        return sections
