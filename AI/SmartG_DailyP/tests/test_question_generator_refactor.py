"""
Unit and Integration Tests for AI Question Generation System Refactor.

Validates:
1. Dynamic rules from QB Exam Generator / Blueprints (no static question counts/types/difficulties).
2. Strict content grounding (raises INSUFFICIENT_SOURCE_CONTENT when session has no content).
3. Session/Module relationship validation (raises INVALID_SESSION_RELATIONSHIP on mismatch).
4. Mandatory exam_id_or_blueprint_id (raises BLUEPRINT_NOT_FOUND when missing).
5. module_id is identical to topic_id (module_id == topic_id).
6. Question traceability (topic_id, module_id, session_id, source_reference).
7. Dedicated endpoint function (status_code 422, 404, 200).
"""
import unittest
from unittest.mock import patch, MagicMock
import asyncio
import sys
import os

# Ensure AI/SmartG_DailyP is on sys.path
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
APP_DIR = os.path.abspath(os.path.join(CURRENT_DIR, ".."))
if APP_DIR not in sys.path:
    sys.path.insert(0, APP_DIR)

from pydantic import ValidationError
from fastapi import HTTPException

from app.schemas.smart_group import (
    QuestionGenerationRequest,
    QuestionGenerationResponse,
    GeneratedQuestion
)
from app.services.validator import InputValidator, ValidationResult
from app.services.content_fetcher import ContentFetcher, InsufficientSourceContentError
from app.services.curriculum_resolver import CurriculumResolver
from app.services.question_generator_service import QuestionGeneratorService
from main import generate_questions_endpoint


class TestQuestionGenerationSchemas(unittest.TestCase):
    """Test schema definitions, validations, and field aliases."""

    def test_schema_requires_exam_id_or_blueprint_id(self):
        """Verify that exam_id_or_blueprint_id is mandatory and cannot be omitted or empty."""
        with self.assertRaises(ValidationError):
            QuestionGenerationRequest(
                module_id="mod_test_1",
                session_ids=["sess_test_1"],
                exam_id_or_blueprint_id=""
            )

    def test_schema_requires_non_empty_session_ids(self):
        """Verify that session_ids must be a non-empty list."""
        with self.assertRaises(ValidationError):
            QuestionGenerationRequest(
                module_id="mod_test_1",
                session_ids=[],
                exam_id_or_blueprint_id="bp_test_1"
            )

    def test_schema_module_id_topic_id_equivalence(self):
        """Verify module_id and topic_id automatically sync and remain identical."""
        # Case A: provide module_id, topic_id should auto-populate
        req_a = QuestionGenerationRequest(
            module_id="mod_alpha",
            session_ids=["sess_1"],
            exam_id_or_blueprint_id="bp_1"
        )
        self.assertEqual(req_a.module_id, "mod_alpha")
        self.assertEqual(req_a.topic_id, "mod_alpha")

        # Case B: provide topic_id, module_id should auto-populate
        req_b = QuestionGenerationRequest(
            topic_id="topic_beta",
            session_ids=["sess_1"],
            exam_id_or_blueprint_id="bp_1"
        )
        self.assertEqual(req_b.topic_id, "topic_beta")
        self.assertEqual(req_b.module_id, "topic_beta")

    def test_schema_exam_id_aliases(self):
        """Verify blueprint_id and exam_id aliases populate exam_id_or_blueprint_id."""
        req_alias1 = QuestionGenerationRequest(
            module_id="mod_1",
            session_ids=["sess_1"],
            blueprint_id="bp_custom_101"
        )
        self.assertEqual(req_alias1.exam_id_or_blueprint_id, "bp_custom_101")

        req_alias2 = QuestionGenerationRequest(
            module_id="mod_1",
            session_ids=["sess_1"],
            exam_id="bp_custom_202"
        )
        self.assertEqual(req_alias2.exam_id_or_blueprint_id, "bp_custom_202")

    def test_generated_question_schema_enforces_topic_module_id(self):
        """Verify GeneratedQuestion enforces topic_id == module_id."""
        q = GeneratedQuestion(
            task_index=1,
            id="q_unique_1",
            topic_id="topic_123",
            session_id="sess_123",
            question_type="single_choice",
            difficulty="medium",
            question_text="What is a Python generator?",
            answer="A function that yields values",
            correct_answer="A function that yields values",
            options=["A. A function that yields values", "B. A class"],
            explanation="Grounded in python session 1",
            source_reference="Session sess_123 | Module topic_123"
        )
        self.assertEqual(q.topic_id, "topic_123")
        self.assertEqual(q.module_id, "topic_123")
        self.assertEqual(q.target_module_id, "topic_123")
        self.assertEqual(q.target_session_id, "sess_123")


class TestValidatorAndContentFetcher(unittest.TestCase):
    """Test validation of session-module relationships and content retrieval grounding."""

    @patch("app.services.validator.CurriculumResolver.validate_session_belongs_to_course")
    @patch("app.services.validator.CurriculumResolver.get_course")
    @patch("app.services.validator.CurriculumResolver.get_assessment_blueprint")
    def test_validator_rejects_cross_module_sessions(self, mock_bp, mock_course, mock_validate):
        """Verify validator flags cross-module sessions as INVALID_SESSION_RELATIONSHIP."""
        mock_course.return_value = {"id": "mod_1", "name": "Python Core"}
        mock_bp.return_value = {"blueprint_id": "bp_1", "total_questions": 5}
        # Session 2 does NOT belong to mod_1
        mock_validate.side_effect = lambda cid, sid: sid == "sess_1"

        req = QuestionGenerationRequest(
            module_id="mod_1",
            session_ids=["sess_1", "sess_2"],
            exam_id_or_blueprint_id="bp_1"
        )
        val = InputValidator.validate_question_generation_request(req)
        self.assertFalse(val.is_valid)
        self.assertTrue(any("INVALID_SESSION_RELATIONSHIP" in err for err in val.errors))

    @patch("app.services.validator.CurriculumResolver.validate_session_belongs_to_course")
    @patch("app.services.validator.CurriculumResolver.get_course")
    @patch("app.services.validator.CurriculumResolver.get_assessment_blueprint")
    def test_validator_rejects_missing_blueprint(self, mock_bp, mock_course, mock_validate):
        """Verify validator flags nonexistent blueprint as BLUEPRINT_NOT_FOUND."""
        mock_course.return_value = {"id": "mod_1", "name": "Python Core"}
        mock_validate.return_value = True
        mock_bp.return_value = None  # Blueprint not found

        req = QuestionGenerationRequest(
            module_id="mod_1",
            session_ids=["sess_1"],
            exam_id_or_blueprint_id="bp_nonexistent"
        )
        val = InputValidator.validate_question_generation_request(req)
        self.assertFalse(val.is_valid)
        self.assertTrue(any("BLUEPRINT_NOT_FOUND" in err for err in val.errors))

    @patch("app.database.connection.execute_query")
    def test_content_fetcher_raises_insufficient_content_when_empty(self, mock_query):
        """Verify fetch_grounded_session_content raises InsufficientSourceContentError when DB has 0 chunks."""
        mock_query.return_value = []  # No chunks, no docs, no topics
        with self.assertRaises(InsufficientSourceContentError):
            ContentFetcher.fetch_grounded_session_content(["sess_empty"], "mod_1")


class TestQuestionGeneratorService(unittest.TestCase):
    """Test QuestionGeneratorService logic, dynamic rules scaling, and traceability."""

    @patch("app.services.validator.InputValidator.validate_question_generation_request")
    def test_service_raises_on_invalid_session_relationship(self, mock_val):
        mock_val.return_value = ValidationResult(
            is_valid=False,
            errors=["INVALID_SESSION_RELATIONSHIP: Session s2 does not belong to Module m1"]
        )
        req = QuestionGenerationRequest(
            module_id="m1",
            session_ids=["s1", "s2"],
            exam_id_or_blueprint_id="bp_1"
        )
        with self.assertRaises(ValueError) as ctx:
            QuestionGeneratorService.generate_questions(req)
        self.assertIn("INVALID_SESSION_RELATIONSHIP", str(ctx.exception))

    @patch("app.services.validator.InputValidator.validate_question_generation_request")
    @patch("app.services.content_fetcher.ContentFetcher.fetch_grounded_session_content")
    def test_service_raises_on_insufficient_source_content(self, mock_fetch, mock_val):
        mock_val.return_value = ValidationResult(is_valid=True, resolved_course_ids=["m1"], resolved_session_ids=["s1"])
        mock_fetch.side_effect = InsufficientSourceContentError("No approved content for s1")

        req = QuestionGenerationRequest(
            module_id="m1",
            session_ids=["s1"],
            exam_id_or_blueprint_id="bp_1"
        )
        with self.assertRaises(ValueError) as ctx:
            QuestionGeneratorService.generate_questions(req)
        self.assertIn("INSUFFICIENT_SOURCE_CONTENT", str(ctx.exception))

    @patch("app.services.validator.InputValidator.validate_question_generation_request")
    @patch("app.services.content_fetcher.ContentFetcher.fetch_grounded_session_content")
    @patch("app.services.curriculum_resolver.CurriculumResolver.get_assessment_blueprint")
    @patch("app.services.curriculum_resolver.CurriculumResolver.get_module")
    @patch("app.services.exam_generator.ExamGenerator.generate")
    def test_service_dynamic_blueprint_execution(self, mock_gen, mock_mod, mock_bp, mock_fetch, mock_val):
        """
        Verify QuestionGeneratorService applies the dynamic blueprint rules:
        - Question counts match blueprint rules.
        - Questions have topic_id == module_id.
        - Questions are uniquely identified.
        - Source references and chunk traceability are present.
        """
        mock_val.return_value = ValidationResult(
            is_valid=True,
            resolved_course_ids=["mod_python_101"],
            resolved_session_ids=["sess_funcs_01"]
        )
        mock_fetch.return_value = {
            "module_id": "mod_python_101",
            "session_ids": ["sess_funcs_01"],
            "total_chunks": 5,
            "chunks": [{"id": "chunk_1", "text": "Python def and yield", "source": "Doc 1", "session_id": "sess_funcs_01"}],
            "combined_content": "Python functions use the def keyword. Generators use yield.",
            "topic_info": []
        }
        mock_bp.return_value = {
            "blueprint_id": "bp_python_exam",
            "template_title": "Python Midterm Blueprint",
            "total_questions": 4,
            "total_marks": 20,
            "mcq_count": 3,
            "coding_count": 1,
            "easy_count": 1,
            "medium_count": 2,
            "hard_count": 1
        }
        mock_mod.return_value = {"id": "mod_python_101", "name": "Python Fundamentals"}

        # Return 4 mock generated questions
        mock_gen.return_value = [
            {
                "id": "gen_q_1",
                "type": "single_choice",
                "difficulty": "easy",
                "question_text": "Which keyword defines a generator function?",
                "options": ["A. yield", "B. return", "C. func", "D. define"],
                "answer": "A. yield",
                "correct_answer": "A. yield",
                "explanation": "yield produces a generator",
                "source_chunk_ids": ["chunk_1"]
            },
            {
                "id": "gen_q_2",
                "type": "single_choice",
                "difficulty": "medium",
                "question_text": "How does def behave in Python?",
                "options": ["A. Binds a function name", "B. Loops", "C. Imports", "D. Exits"],
                "answer": "A. Binds a function name",
                "correct_answer": "A. Binds a function name",
                "explanation": "def creates a function object",
                "source_chunk_ids": ["chunk_1"]
            },
            {
                "id": "gen_q_3",
                "type": "single_choice",
                "difficulty": "medium",
                "question_text": "Can a function contain multiple yield statements?",
                "options": ["A. Yes", "B. No"],
                "answer": "A. Yes",
                "correct_answer": "A. Yes",
                "explanation": "Generators can yield multiple times",
                "source_chunk_ids": ["chunk_1"]
            },
            {
                "id": "gen_q_4",
                "type": "code",
                "difficulty": "hard",
                "question_text": "Write a generator function countdown(n) yielding numbers from n down to 1.",
                "starter_code": "def countdown(n):\n    pass",
                "answer": "def countdown(n):\n    while n > 0:\n        yield n\n        n -= 1",
                "correct_answer": "def countdown(n):\n    while n > 0:\n        yield n\n        n -= 1",
                "explanation": "Yields countdown sequence",
                "source_chunk_ids": ["chunk_1"]
            }
        ]

        req = QuestionGenerationRequest(
            module_id="mod_python_101",
            session_ids=["sess_funcs_01"],
            exam_id_or_blueprint_id="bp_python_exam"
        )
        res = QuestionGeneratorService.generate_questions(req)

        # Verification assertions
        self.assertEqual(res.status, "success")
        self.assertEqual(res.module_id, "mod_python_101")
        self.assertEqual(res.topic_id, "mod_python_101")
        self.assertEqual(res.total_questions, 4)
        self.assertEqual(len(res.questions), 4)

        # Blueprint rules applied
        self.assertEqual(res.blueprint_applied["blueprint_id"], "bp_python_exam")
        self.assertEqual(res.blueprint_applied["mcq_count"], 3)
        self.assertEqual(res.blueprint_applied["coding_count"], 1)

        # Traceability & topic_id == module_id check on all questions
        ids_seen = set()
        for q in res.questions:
            self.assertEqual(q.module_id, "mod_python_101")
            self.assertEqual(q.topic_id, "mod_python_101")
            self.assertEqual(q.target_module_id, "mod_python_101")
            self.assertEqual(q.session_id, "sess_funcs_01")
            self.assertNotIn(q.id, ids_seen)
            ids_seen.add(q.id)
            self.assertTrue(bool(q.source_reference))
            self.assertTrue(len(q.source_chunk_ids) > 0)


class TestFastAPIDedicatedEndpoint(unittest.TestCase):
    """Test FastAPI endpoint handler behavior and HTTP exception mapping."""

    def test_missing_exam_id_or_blueprint_id_raises_validation_error(self):
        """Verify missing exam_id_or_blueprint_id raises ValidationError."""
        with self.assertRaises(ValidationError):
            QuestionGenerationRequest(
                module_id="mod_1",
                session_ids=["sess_1"]
            )

    @patch("app.services.validator.InputValidator.validate_question_generation_request")
    def test_invalid_session_relationship_raises_http_422(self, mock_val):
        """Verify cross-module session mismatch maps to HTTP 422."""
        mock_val.return_value = ValidationResult(
            is_valid=False,
            errors=["INVALID_SESSION_RELATIONSHIP: Session sess_99 belongs to mod_99"]
        )
        req = QuestionGenerationRequest(
            module_id="mod_1",
            session_ids=["sess_99"],
            exam_id_or_blueprint_id="bp_1"
        )
        with self.assertRaises(HTTPException) as ctx:
            asyncio.run(generate_questions_endpoint(req))
        self.assertEqual(ctx.exception.status_code, 422)
        self.assertIn("INVALID_SESSION_RELATIONSHIP", ctx.exception.detail)

    @patch("app.services.validator.InputValidator.validate_question_generation_request")
    def test_missing_blueprint_raises_http_404(self, mock_val):
        """Verify missing blueprint maps to HTTP 404."""
        mock_val.return_value = ValidationResult(
            is_valid=False,
            errors=["BLUEPRINT_NOT_FOUND: Blueprint 'non_existent_bp' not found in database."]
        )
        req = QuestionGenerationRequest(
            module_id="mod_1",
            session_ids=["sess_1"],
            exam_id_or_blueprint_id="non_existent_bp"
        )
        with self.assertRaises(HTTPException) as ctx:
            asyncio.run(generate_questions_endpoint(req))
        self.assertEqual(ctx.exception.status_code, 404)
        self.assertIn("BLUEPRINT_NOT_FOUND", ctx.exception.detail)

    @patch("app.services.question_generator_service.QuestionGeneratorService.generate_questions")
    def test_successful_generation_returns_valid_response(self, mock_service):
        """Verify successful endpoint call returns QuestionGenerationResponse with status 200."""
        mock_resp = QuestionGenerationResponse(
            status="success",
            module_id="mod_test",
            topic_id="mod_test",
            session_ids=["sess_test"],
            exam_id_or_blueprint_id="bp_test",
            total_questions=1,
            blueprint_applied={"blueprint_id": "bp_test", "mcq_count": 1, "coding_count": 0},
            content_summary={"total_chunks_used": 2, "sessions_covered": ["sess_test"], "module_name": "Test Module"},
            questions=[
                GeneratedQuestion(
                    task_index=1,
                    id="q_ok_1",
                    topic_id="mod_test",
                    session_id="sess_test",
                    question_type="single_choice",
                    difficulty="easy",
                    question_text="Sample question text?",
                    answer="Sample answer",
                    options=["A. Sample answer", "B. Other"]
                )
            ]
        )
        mock_service.return_value = mock_resp

        req = QuestionGenerationRequest(
            module_id="mod_test",
            session_ids=["sess_test"],
            exam_id_or_blueprint_id="bp_test"
        )
        res = asyncio.run(generate_questions_endpoint(req))
        self.assertEqual(res.status, "success")
        self.assertEqual(res.module_id, "mod_test")
        self.assertEqual(res.topic_id, "mod_test")
        self.assertEqual(len(res.questions), 1)
        self.assertEqual(res.questions[0].topic_id, "mod_test")
        self.assertEqual(res.questions[0].module_id, "mod_test")


if __name__ == "__main__":
    unittest.main()
