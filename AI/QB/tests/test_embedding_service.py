import os
import pytest
from app.services.embedding_service import (
    EmbeddingService,
    embedding_service,
    preload_embedding_model,
    find_local_model_path
)

from app.config import settings

def test_find_local_model_path():
    path = find_local_model_path()
    # path can be local model snapshot or None if loading from HuggingFace cache
    if path is not None:
        assert os.path.exists(path)

def test_embedding_service_singleton():
    s1 = EmbeddingService()
    s2 = EmbeddingService()
    assert s1 is s2
    assert s1 is embedding_service

def test_embedding_service_preload():
    preload_embedding_model()
    assert embedding_service.is_ready is True

def test_embedding_dimensions_and_prefixes():
    query_vec = embedding_service.embed_query("Python loops and functions")
    doc_vec = embedding_service.embed_document("Python for loops iterate over iterable collections.")

    assert len(query_vec) == settings.EMBEDDING_DIMENSION
    assert len(doc_vec) == settings.EMBEDDING_DIMENSION
    assert isinstance(query_vec, list)
    assert isinstance(doc_vec, list)
    assert isinstance(query_vec[0], float)

def test_batch_embedding_generation():
    texts = [
        "First document about relational SQL database queries.",
        "Second document about machine learning classification algorithms.",
        "Third document about deep learning neural network backpropagation."
    ]
    batch_vecs = embedding_service.embed_documents_batch(texts)

    assert len(batch_vecs) == 3
    assert all(len(v) == settings.EMBEDDING_DIMENSION for v in batch_vecs)
