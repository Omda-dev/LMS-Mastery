"""
Unit tests for Bounded Conversation Context & Thread Memory (max_tokens=5000, max_turns=5)
"""
import pytest
from app.database.chat_history import get_thread_messages_bounded, _estimate_tokens


def test_estimate_tokens():
    text = "Hello world, this is a test string."
    tokens = _estimate_tokens(text)
    assert tokens > 0


@pytest.mark.asyncio
async def test_get_thread_messages_bounded_empty_thread():
    res = await get_thread_messages_bounded("", max_tokens=5000, max_turns=5)
    assert res == []


@pytest.mark.asyncio
async def test_get_thread_messages_bounded_fallback_on_invalid_thread():
    # Non-existent thread should return [] safely without raising error
    res = await get_thread_messages_bounded("non_existent_thread_xyz_123", max_tokens=5000, max_turns=5)
    assert isinstance(res, list)
