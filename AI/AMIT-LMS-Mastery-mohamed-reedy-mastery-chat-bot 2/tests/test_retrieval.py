import pytest
from app.rag.filters import build_filter_from_progress
from app.database.student_progress import StudentProgress

class MockProgress:
    diploma_id = "ai_mastery"
    current_module = 3
    current_session = 1

def test_build_filter_from_progress():
    progress = MockProgress()
    f = build_filter_from_progress(progress)
    
    assert f.diploma_id == "ai_mastery"
    assert f.max_module_id == 3
    assert f.match_count == 10
    
def test_build_filter_custom_k():
    progress = MockProgress()
    f = build_filter_from_progress(progress, match_count=5)
    assert f.match_count == 5
