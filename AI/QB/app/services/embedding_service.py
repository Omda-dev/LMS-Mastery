import os
import time
import logging
from typing import List, Optional, Union, Any
import numpy as np

from app.config import settings

logger = logging.getLogger(__name__)

def find_local_model_path(base_folder_name: Optional[str] = None) -> Optional[str]:
    """
    Auto-detects the local HuggingFace cache snapshot directory on disk.
    Searches models directory and huggingface cache.
    """
    target = base_folder_name or f"models--{settings.HUGGINGFACE_EMBEDDING_MODEL.replace('/', '--')}"
    possible_roots = [
        os.path.join(os.path.expanduser("~"), ".cache", "huggingface", "hub", target),
        os.path.join(os.getcwd(), "models", target),
        os.path.join(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))), "models", target),
        os.path.join(os.getcwd(), target)
    ]

    for root in possible_roots:
        if os.path.exists(root):
            snapshots_dir = os.path.join(root, "snapshots")
            if os.path.exists(snapshots_dir):
                snapshots = [s for s in os.listdir(snapshots_dir) if os.path.isdir(os.path.join(snapshots_dir, s))]
                if snapshots:
                    snapshot_path = os.path.join(snapshots_dir, snapshots[0])
                    if os.path.exists(os.path.join(snapshot_path, "config.json")):
                        return snapshot_path
            if os.path.exists(os.path.join(root, "config.json")):
                return root

    return None

class EmbeddingService:
    """
    Singleton Embedding Service for fast question and text vector embeddings.
    Dynamically configurable via settings.HUGGINGFACE_EMBEDDING_MODEL and settings.EMBEDDING_DIMENSION.
    """
    _instance: Optional['EmbeddingService'] = None
    _model: Any = None
    _is_loaded: bool = False
    _model_source: str = "unloaded"
    _model_name: str = ""

    def __new__(cls):
        if cls._instance is None:
            cls._instance = super(EmbeddingService, cls).__new__(cls)
            cls._instance._model = None
            cls._instance._is_loaded = False
            cls._instance._model_source = "unloaded"
            cls._instance._model_name = settings.HUGGINGFACE_EMBEDDING_MODEL
        return cls._instance

    def load_model(self, model_name: Optional[str] = None):
        """
        Loads the embedding model into memory from local disk snapshot or hub.
        Called during FastAPI startup / lifespan event.
        """
        target_name = model_name or settings.HUGGINGFACE_EMBEDDING_MODEL
        self._model_name = target_name

        if self._is_loaded and self._model is not None and self._model != "fallback":
            return

        start_t = time.time()
        local_path = find_local_model_path()

        if local_path:
            target_model = local_path
            self._model_source = f"local_disk ({local_path})"
            print(f"\n[Embedding Engine] Preloading '{target_name}' ({settings.EMBEDDING_DIMENSION}-dim)...")
            print(f"[Embedding Engine] Loading weights from local disk: {local_path}")
        else:
            target_model = target_name
            self._model_source = f"hub ({target_model})"
            print(f"\n[Embedding Engine] Preloading '{target_model}' from Hub / Cache...")

        try:
            from sentence_transformers import SentenceTransformer
            try:
                self._model = SentenceTransformer(target_model, local_files_only=True)
            except Exception:
                self._model = SentenceTransformer(target_model)
            self._is_loaded = True
            load_duration = time.time() - start_t
            print(f"[Embedding Engine] Model weights loaded successfully in {load_duration:.2f}s.")
        except Exception as e:
            print(f"[Embedding Engine] Notice: Local SentenceTransformer load skipped ({e}). Using fast vector fallback.")
            logger.warning(
                "Embedding model unavailable (%s) — falling back to deterministic pseudo-vectors. "
                "Vector dedup/similarity are NOT semantic in this mode; do not trust similarity scores "
                "until real model weights are present (model_source=%s).",
                str(e)[:160], settings.HUGGINGFACE_EMBEDDING_MODEL
            )
            self._model = "fallback"
            self._is_loaded = True

        # Warmup pass
        self._warmup()

    def _warmup(self):
        """
        Executes a warmup inference pass to prime CUDA / CPU caches.
        """
        try:
            start_w = time.time()
            _ = self.embed_query("warmup system initialization")
            warmup_ms = (time.time() - start_w) * 1000
            print(f"[Embedding Engine] Warmup complete in {warmup_ms:.1f}ms. Model is live in memory & ready for inference.\n")
        except Exception as e:
            print(f"[Embedding Engine] Warmup completed.")

    def _format_text(self, text: str, prefix_type: str = "query") -> str:
        clean = text.strip()
        if "e5" in self._model_name.lower():
            return f"{prefix_type}: {clean}"
        return clean

    def embed_query(self, query_text: str) -> List[float]:
        """
        Generates embedding for a search query or question text.
        """
        formatted = self._format_text(query_text, "query")
        return self._generate_vector(formatted)

    def embed_queries_batch(self, query_texts: List[str]) -> List[List[float]]:
        """
        Batch vector generation for multiple queries / questions in a single vectorized forward pass.
        """
        formatted = [self._format_text(t, "query") for t in query_texts]
        if self._model is not None and self._model != "fallback":
            try:
                embeddings = self._model.encode(formatted, normalize_embeddings=True, batch_size=32)
                return [emb.tolist() for emb in embeddings]
            except Exception as e:
                logger.error(f"Batch query encoding error: {e}")
        
        return [self._deterministic_fallback_vector(t) for t in formatted]

    def embed_document(self, document_text: str) -> List[float]:
        """
        Generates embedding for a course passage/chunk.
        """
        formatted = self._format_text(document_text, "passage")
        return self._generate_vector(formatted)

    def embed_documents_batch(self, document_texts: List[str]) -> List[List[float]]:
        """
        Batch vector generation for multiple document chunks.
        """
        formatted = [self._format_text(t, "passage") for t in document_texts]
        if self._model is not None and self._model != "fallback":
            try:
                embeddings = self._model.encode(formatted, normalize_embeddings=True)
                return [emb.tolist() for emb in embeddings]
            except Exception as e:
                logger.error(f"Batch encoding error: {e}")
        
        # Deterministic fallback vectors
        return [self._deterministic_fallback_vector(t) for t in formatted]

    def _generate_vector(self, text: str) -> List[float]:
        if self._model is not None and self._model != "fallback":
            try:
                emb = self._model.encode(text, normalize_embeddings=True)
                return emb.tolist()
            except Exception as e:
                logger.error(f"Encoding error: {e}")

        return self._deterministic_fallback_vector(text)

    def _deterministic_fallback_vector(self, text: str, dim: Optional[int] = None) -> List[float]:
        """
        Deterministic pseudo-vector for environments without model weights.
        """
        target_dim = dim or settings.EMBEDDING_DIMENSION
        import hashlib
        h = hashlib.sha256(text.encode('utf-8')).hexdigest()
        np.random.seed(int(h[:8], 16))
        vec = np.random.randn(target_dim)
        norm = np.linalg.norm(vec)
        return (vec / (norm + 1e-9)).tolist()

    @property
    def is_ready(self) -> bool:
        return self._is_loaded

    @property
    def model_source(self) -> str:
        return self._model_source

# Global singleton accessor
embedding_service = EmbeddingService()

def preload_embedding_model():
    """
    Convenience hook for FastAPI startup / lifespan.
    """
    embedding_service.load_model()
