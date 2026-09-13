import pytest
from app.services.sandbox_runner import verify_reference_solution, analyze_code_structure

def test_sandbox_verifies_perfect_solution():
    solution_code = """
def sum_two_numbers(a: int, b: int) -> int:
    return a + b
"""
    test_cases = [
        {"input": [2, 3], "expected_output": 5},
        {"input": [-1, 1], "expected_output": 0},
        {"input": [0, 0], "expected_output": 0}
    ]
    res = verify_reference_solution(solution_code, test_cases, "sum_two_numbers")
    assert res["is_perfect"] is True
    assert res["passed_count"] == 3
    assert res["total_count"] == 3
    assert len(res["failures"]) == 0

def test_sandbox_detects_mismatch_and_provides_feedback():
    flawed_solution = """
def sum_two_numbers(a: int, b: int) -> int:
    return a - b  # Bug: subtraction instead of addition
"""
    test_cases = [
        {"input": [2, 3], "expected_output": 5},
        {"input": [10, 5], "expected_output": 15}
    ]
    res = verify_reference_solution(flawed_solution, test_cases, "sum_two_numbers")
    assert res["is_perfect"] is False
    assert res["passed_count"] == 0
    assert len(res["failures"]) == 2
    assert "returned" in res["feedback_prompt"]
    assert "expected" in res["feedback_prompt"]

def test_sandbox_blocks_forbidden_libraries():
    dangerous_code = """
import os
def get_file():
    return os.listdir('.')
"""
    test_cases = [{"input": [], "expected_output": []}]
    res = verify_reference_solution(dangerous_code, test_cases, "get_file")
    assert res["is_perfect"] is False
    assert "forbidden" in res["feedback_prompt"].lower()

def test_sandbox_detects_syntax_errors():
    syntax_error_code = """
def bad_code(
    return 123
"""
    test_cases = [{"input": [], "expected_output": 123}]
    res = verify_reference_solution(syntax_error_code, test_cases, "bad_code")
    assert res["is_perfect"] is False
    assert res["syntax_valid"] is False
    assert "SyntaxError" in res["feedback_prompt"]
