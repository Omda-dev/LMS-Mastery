import pytest
from app.services.capacity_checker import evaluate_grounded_capacity

def test_evaluate_capacity_sufficient():
    # 2 chunks with 150 words for 5 questions
    chunks = [
        {"content": "Python functions are defined with def keyword and return values to the caller. " * 5},
        {"content": "Parameters can have default values and accept positional and keyword arguments. " * 5},
    ]
    res = evaluate_grounded_capacity("mod-1", chunks, target_count=5, min_words_per_question=20)
    assert res.is_sufficient is True
    assert res.grounded_capacity == 5
    assert res.gap == 0
    assert res.total_chunks == 2

def test_evaluate_capacity_insufficient_gap():
    # Only 1 short chunk of 20 words for 10 questions
    chunks = [
        {"content": "Python is an interpreted programming language created by Guido van Rossum in 1991."}
    ]
    res = evaluate_grounded_capacity("mod-2", chunks, target_count=10, min_words_per_question=30)
    assert res.is_sufficient is False
    assert res.grounded_capacity == 1 # only 1 question supported
    assert res.gap == 9
    assert "Controlled Generation Gap" in res.message

def test_evaluate_capacity_empty_chunks():
    res = evaluate_grounded_capacity("mod-3", [], target_count=10)
    assert res.is_sufficient is False
    assert res.grounded_capacity == 0
    assert res.gap == 10
    assert "Insufficient grounded source material" in res.message
