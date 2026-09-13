import pytest
from fastapi.testclient import TestClient
from app.main import app

client = TestClient(app)

def test_api_create_exam_with_modules_and_nested_sessions():
    payload = {
        "title": "Comprehensive Multi-Module Test",
        "diploma_id": "ai_mastery",
        "total_marks": 20,
        "modules": [
            {
                "module_id": "1",
                "module_name": "Module 1 Generative AI Overview",
                "sessions": [
                    {
                        "session_id": "1_0",
                        "weight": 50,
                        "easy": 2,
                        "normal": 2,
                        "hard": 1
                    }
                ]
            },
            {
                "module_id": "2",
                "module_name": "Module 2 Transformer and LLM Deep Dive",
                "sessions": [
                    {
                        "session_id": "2_1",
                        "weight": 60,
                        "easy": 1,
                        "normal": 2,
                        "hard": 1
                    },
                    {
                        "session_id": "2_2",
                        "weight": 40,
                        "easy": 1,
                        "normal": 1,
                        "hard": 1
                    }
                ]
            }
        ]
    }
    
    response = client.post("/api/exams", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 201, response.text
    data = response.json()
    assert "exam_id" in data
    assert data["total_questions"] == 12  # (2+2+1) + (1+2+1) + (1+1+1) = 5 + 4 + 3 = 12
    assert data["total_grade"] == 20

def test_api_create_exam_with_flat_items():
    payload = {
        "title": "Flat Items Assessment",
        "total_grade": 15,
        "items": [
            {
                "module_id": "1",
                "session_id": "1_0",
                "weight": 50,
                "easy": 2,
                "normal": 1,
                "hard": 0
            },
            {
                "module_id": "2",
                "session_id": "2_1",
                "weight": 50,
                "easy": 1,
                "normal": 1,
                "hard": 1
            }
        ]
    }
    
    response = client.post("/api/exams", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 201, response.text
    data = response.json()
    assert data["total_questions"] == 6  # 3 + 3 = 6
    assert data["total_grade"] == 15

def test_direct_question_bank_generation_with_modules():
    payload = {
        "diploma_id": "ai_mastery",
        "total_marks": 10,
        "modules": [
            {
                "module_id": "1",
                "sessions": [
                    {"session_id": "1_0", "weight": 50, "easy": 2, "normal": 1, "hard": 0}
                ]
            }
        ]
    }
    response = client.post("/api/question-bank/generate", json=payload, headers={"X-User-Id": "instructor-1"})
    assert response.status_code == 201, response.text
    data = response.json()
    assert "questions" in data
    assert len(data["questions"]) == 3
