import unittest
import sys
import os
import io
import json

# Ensure AI/SmartG_DailyP is on sys.path
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
APP_DIR = os.path.abspath(os.path.join(CURRENT_DIR, ".."))
if APP_DIR not in sys.path:
    sys.path.insert(0, APP_DIR)

from app.services.logger_utils import (
    TerminalLogger,
    DAILY_PLAN_CONTRACT,
    SMART_GROUP_CONTRACT,
    QUESTION_GEN_CONTRACT
)


class TestTerminalLogger(unittest.TestCase):
    def test_daily_plan_inspection_matched_and_defaults(self):
        """Verify daily plan inspection detects matched fields and defaults."""
        payload = {
            "date": "2026-09-22",
            "student": {
                "student_id": "01a0aef6-5be0-7359-8ff7-bd8a23d46777",
                "available_minutes": 180
            },
            "priority": [
                {
                    "priority": 1,
                    "reason": "Reinforce closures",
                    "module_ids": ["mod_1"],
                    "session_ids": ["sess_1"]
                }
            ],
            "sessions": [
                {"session_id": "sess_1", "title": "JS Closures", "module_id": "mod_1"}
            ]
        }

        inspection = TerminalLogger._inspect_contract("DAILY_PLAN", payload)
        self.assertIn(inspection["status"], ("FULL_MATCH", "COMPATIBLE_WITH_DEFAULTS"))
        matched_fields = [m["matched_as"] for m in inspection["matched"]]
        self.assertIn("date", matched_fields)
        self.assertIn("student", matched_fields)
        self.assertIn("priority", matched_fields)
        self.assertIn("sessions", matched_fields)

    def test_smart_group_inspection_matched(self):
        """Verify smart group contract inspection detects expected fields."""
        payload = {
            "assessment_type": "Exam",
            "exam_id": "ai_001",
            "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
            "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
            "group_aim": "Targeted remediation on async programming"
        }

        inspection = TerminalLogger._inspect_contract("SMART_GROUP", payload)
        matched_fields = [m["matched_as"] for m in inspection["matched"]]
        self.assertIn("assessment_type", matched_fields)
        self.assertIn("exam_id", matched_fields)
        self.assertIn("module_ids", matched_fields)
        self.assertIn("session_ids", matched_fields)
        self.assertIn("group_aim", matched_fields)

    def test_log_inbound_inspection_output(self):
        """Verify log_inbound_inspection prints what was received, how expected, and diff check."""
        payload = {
            "date": "2026-09-22",
            "student_id": "std_123",
            "estimated_minutes": 120
        }

        captured = io.StringIO()
        old_stdout = sys.stdout
        try:
            sys.stdout = captured
            TerminalLogger.log_inbound_inspection(
                category="DAILY_PLAN",
                endpoint="/api/daily-plan/generate",
                method="POST",
                raw_payload=payload,
                headers={"X-Correlation-ID": "test-corr-123", "X-Mastery-Service": "DailyPlanner"},
                client_ip="127.0.0.1"
            )
        finally:
            sys.stdout = old_stdout

        output = captured.getvalue()
        # Verify 3 core sections are present
        self.assertIn("INCOMING DATA RECEIVED FROM BACKEND", output)
        self.assertIn("1. 📦 WHAT WAS RECEIVED (WHAT IT GOT - ACTUAL INCOMING DATA)", output)
        self.assertIn("2. 📋 HOW THE SYSTEM EXPECTS THE DATA", output)
        self.assertIn("3. 🔍 RECEIVED VS EXPECTED CHECK", output)
        # Verify payload appears in output
        self.assertIn("std_123", output)
        self.assertIn("120", output)
        self.assertIn("test-corr-123", output)
        # Verify canonical example appears
        self.assertIn("CANONICAL REFERENCE EXAMPLE", output)

    def test_log_smart_group_inspection_output(self):
        """Verify log_inbound_inspection works for smart group."""
        payload = {
            "assessment_type": "Exam",
            "exam_id": "ai_001",
            "group_aim": "Test aim"
        }

        captured = io.StringIO()
        old_stdout = sys.stdout
        try:
            sys.stdout = captured
            TerminalLogger.log_inbound_inspection(
                category="SMART_GROUP",
                endpoint="/api/v1/smart-groups/practice-exam",
                method="POST",
                raw_payload=payload
            )
        finally:
            sys.stdout = old_stdout

        output = captured.getvalue()
        self.assertIn("SMART GROUP PRACTICE EXAM", output)
        self.assertIn("WHAT WAS RECEIVED", output)
        self.assertIn("HOW THE SYSTEM EXPECTS THE DATA", output)
        self.assertIn("RECEIVED VS EXPECTED CHECK", output)
        self.assertIn("ai_001", output)

    def test_log_validation_error_output(self):
        """Verify log_validation_error outputs validation details and comparison."""
        payload = {"invalid_field": "test"}
        errors = [{"loc": ["body", "estimated_minutes"], "msg": "field required", "type": "value_error.missing"}]

        captured = io.StringIO()
        old_stdout = sys.stdout
        try:
            sys.stdout = captured
            TerminalLogger.log_validation_error(
                category="DAILY_PLAN",
                endpoint="/api/daily-plan/generate",
                method="POST",
                raw_payload=payload,
                errors=errors
            )
        finally:
            sys.stdout = old_stdout

        output = captured.getvalue()
        self.assertIn("REQUEST VALIDATION ERROR (HTTP 422)", output)
        self.assertIn("value_error.missing", output)
        self.assertIn("HOW THE SYSTEM EXPECTS THE DATA", output)


    def test_daily_plan_laravel_backend_payload(self):
        """Verify full Laravel DailyPlanContextBuilder payload aligns without unmapped fields."""
        payload = {
            "date": "2026-09-22",
            "student": {
                "student_id": "01a0aef6-5526-71ae-a1dd-eece9a433c98",
                "available_minutes": 45,
                "available_days": ["monday", "tuesday"]
            },
            "sessions": [{"session_id": "sess_1"}],
            "exams": [],
            "unfinished_items": [{"plan_item_id": "item_1"}],
            "shifted_items": [],
            "pinned_items": [],
            "weak_mastery": [{"topic_id": "top_1", "score": 55}],
            "last_active": None
        }
        inspection = TerminalLogger._inspect_contract("DAILY_PLAN", payload)
        matched_fields = [m["matched_as"] for m in inspection["matched"]]
        self.assertIn("date", matched_fields)
        self.assertIn("student", matched_fields)
        self.assertIn("student.student_id", matched_fields)
        self.assertIn("student.available_minutes", matched_fields)
        self.assertIn("sessions", matched_fields)
        self.assertIn("unfinished_items", matched_fields)
        self.assertIn("last_active", matched_fields)
        self.assertEqual(inspection["unmapped"], [])


if __name__ == "__main__":
    unittest.main()
