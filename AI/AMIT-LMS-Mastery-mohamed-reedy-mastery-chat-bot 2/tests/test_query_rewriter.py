"""
Unit tests for the 4 Query Rewriting Strategies in app/rag/query_rewriter.py
"""
import pytest
from app.rag.query_rewriter import (
    rewrite_coreference,
    generate_hyde_document,
    decompose_sub_queries,
    generate_step_back_query,
    rewrite_query,
)


@pytest.mark.asyncio
async def test_rewrite_coreference_no_history():
    question = "What is Self-Attention?"
    result = await rewrite_coreference(question, [])
    assert result == question


@pytest.mark.asyncio
async def test_rewrite_query_adaptive_follow_up():
    history = [
        {"role": "user", "content": "What is Self-Attention?"},
        {"role": "assistant", "content": "Self-Attention allows tokens to weigh importance..."}
    ]
    question = "give me another example"
    result = await rewrite_query(question, history, strategy="adaptive")
    assert isinstance(result, list)
    assert len(result) >= 1
    assert result[0] != ""


@pytest.mark.asyncio
async def test_rewrite_query_decomposition():
    question = "How do self-attention and top-p sampling work together in text generation?"
    result = await rewrite_query(question, [], strategy="decomposition")
    assert isinstance(result, list)
    assert len(result) >= 1


@pytest.mark.asyncio
async def test_rewrite_query_hyde():
    question = "What is Transformer architecture?"
    result = await rewrite_query(question, [], strategy="hyde")
    assert isinstance(result, list)
    assert len(result) == 2
