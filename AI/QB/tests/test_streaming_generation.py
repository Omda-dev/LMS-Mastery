import json
import pytest
from fastapi.testclient import TestClient
from app.main import app

client = TestClient(app)

def parse_sse_events(raw_text: str):
    events = []
    for line in raw_text.splitlines():
        line = line.strip()
        if line.startswith('data:'):
            data_content = line[len('data:'):].strip()
            if data_content:
                try:
                    events.append(json.loads(data_content))
                except json.JSONDecodeError:
                    pass
    return events

def test_streaming_generation_endpoint():
    payload = {
        'diploma_id': 'ai_mastery',
        'selected_module_ids': ['1'],
        'selected_session_ids': ['1'],
        'total_questions': 2,
        'total_grade': 4,
        'question_types': ['mcq', 'true_false']
    }

    response = client.post(
        '/api/v1/question-bank/generate-stream',
        json=payload,
        headers={'X-User-Id': 'instructor-1'}
    )

    assert response.status_code == 200, response.text
    assert 'text/event-stream' in response.headers.get('content-type', '')

    events = parse_sse_events(response.text)
    assert len(events) >= 3, f'Expected at least 3 SSE events, got {len(events)}'

    # Check statuses sequence
    statuses = [e.get('status') for e in events]
    assert 'init' in statuses
    assert 'planning' in statuses
    assert 'completed' in statuses

    # Verify progress values are valid numbers between 0 and 100
    for e in events:
        assert 'progress' in e
        assert 0 <= e['progress'] <= 100
        assert 'message' in e

    # Check final completed event payload
    completed_event = events[-1]
    assert completed_event['status'] == 'completed'
    assert completed_event['progress'] == 100
    assert 'questions' in completed_event
    questions = completed_event['questions']
    assert len(questions) == 2
    for q in questions:
        assert 'id' in q
        assert 'question_text' in q
        assert 'answer' in q
        assert 'type' in q
        assert q['type'] in ['mcq', 'true_false']

def test_streaming_generation_alias_endpoint():
    payload = {
        'diploma_id': 'ai_mastery',
        'selected_module_ids': ['2'],
        'total_questions': 1,
        'total_grade': 2,
        'question_types': ['mcq']
    }

    response = client.post(
        '/api/v1/question-bank/generate/stream',
        json=payload,
        headers={'X-User-Id': 'instructor-1'}
    )

    assert response.status_code == 200, response.text
    assert 'text/event-stream' in response.headers.get('content-type', '')

    events = parse_sse_events(response.text)
    assert len(events) >= 3
    assert events[-1]['status'] == 'completed'
    assert len(events[-1]['questions']) == 1

def test_streaming_generation_multi_type_and_breakdown():
    payload = {
        'diploma_id': 'ai_mastery',
        'modules': [
            {
                'module_id': '1',
                'module_name': 'Foundations',
                'easy': 1,
                'normal': 1,
                'hard': 0
            }
        ],
        'question_types': ['mcq', 'essay']
    }

    response = client.post(
        '/api/v1/question-bank/generate-stream',
        json=payload,
        headers={'X-User-Id': 'instructor-1'}
    )

    assert response.status_code == 200, response.text
    events = parse_sse_events(response.text)
    assert events[-1]['status'] == 'completed'
    assert events[-1]['total_generated'] == 2
