from __future__ import annotations

import asyncio
import logging
from typing import Optional

from langchain_huggingface import HuggingFaceEmbeddings

logger = logging.getLogger(__name__)

# Module-level singleton – one instance per process.
_embeddings_instance: Optional[HuggingFaceEmbeddings] = None


def get_embeddings() -> HuggingFaceEmbeddings:
    """Return a singleton HuggingFaceEmbeddings instance.

    Configured for ``intfloat/multilingual-e5-large``.
    The model is loaded **once** per process; subsequent calls return the
    cached instance without re-initialising the underlying transformer.

    Returns
    -------
    HuggingFaceEmbeddings
        A ready-to-use embeddings provider.
    """
    global _embeddings_instance

    if _embeddings_instance is None:
        import os
        from pathlib import Path

        from app.config import get_settings  # local import – avoids circular deps

        settings = get_settings()

        # Determine local models directory (default: <project_root>/models)
        project_root = Path(__file__).resolve().parents[2]
        models_dir = (
            Path(settings.models_dir).resolve()
            if settings.models_dir
            else (project_root / "models").resolve()
        )

        # Set Hugging Face cache environment variables if models directory exists
        if models_dir.exists():
            models_dir_str = str(models_dir)
            os.environ.setdefault("HF_HOME", models_dir_str)
            os.environ.setdefault("HUGGINGFACE_HUB_CACHE", models_dir_str)
            os.environ.setdefault("TRANSFORMERS_CACHE", models_dir_str)
            logger.info("Using local models directory: %s", models_dir_str)

        import torch
        device = "mps" if torch.backends.mps.is_available() else "cpu"
        model_kwargs = {"device": device}
        logger.info(f"Using compute device: {device}")

        if settings.huggingface_api_key and not settings.huggingface_api_key.startswith("hf_your_"):
            os.environ["HUGGINGFACE_HUB_TOKEN"] = settings.huggingface_api_key
            model_kwargs["token"] = settings.huggingface_api_key

        cache_folder = str(models_dir) if models_dir.exists() else None

        # Check if the model exists in local cache or as a direct path
        model_name_or_path = settings.huggingface_embedding_model
        direct_path = Path(model_name_or_path)

        # Look for standard Hugging Face hub cache directory (e.g. models--intfloat--multilingual-e5-large)
        hf_folder_name = "models--" + settings.huggingface_embedding_model.replace("/", "--")
        local_cached_model = models_dir / hf_folder_name if models_dir.exists() else None

        if direct_path.exists():
            model_name_or_path = str(direct_path.resolve())
            model_kwargs["local_files_only"] = True
            logger.info("Loading embedding model directly from local path: %s", model_name_or_path)
        elif local_cached_model and local_cached_model.exists():
            model_kwargs["local_files_only"] = True
            logger.info("Found cached model in local models directory: %s", local_cached_model)
        elif settings.huggingface_local_files_only:
            model_kwargs["local_files_only"] = True

        _embeddings_instance = HuggingFaceEmbeddings(
            model_name=model_name_or_path,
            cache_folder=cache_folder,
            model_kwargs=model_kwargs,
            encode_kwargs={"normalize_embeddings": True},
        )

        logger.info("Embedding model loaded successfully.")

    return _embeddings_instance


async def embed_texts(texts: list[str]) -> list[list[float]]:
    """Embed multiple texts asynchronously.

    Runs :pymeth:`HuggingFaceEmbeddings.embed_documents` inside a thread
    pool executor so the event loop is never blocked by the CPU-bound
    transformer inference.

    Parameters
    ----------
    texts:
        A list of strings to embed.

    Returns
    -------
    list[list[float]]
        One embedding vector per input text, in the same order.
    """
    loop = asyncio.get_event_loop()
    embeddings = get_embeddings()
    return await loop.run_in_executor(None, embeddings.embed_documents, texts)


async def embed_query(text: str) -> list[float]:
    """Embed a single query string asynchronously.

    Runs :pymeth:`HuggingFaceEmbeddings.embed_query` inside a thread pool
    executor to avoid blocking the event loop.

    Parameters
    ----------
    text:
        The query string to embed.

    Returns
    -------
    list[float]
        A single embedding vector.
    """
    loop = asyncio.get_event_loop()
    embeddings = get_embeddings()
    return await loop.run_in_executor(None, embeddings.embed_query, text)
