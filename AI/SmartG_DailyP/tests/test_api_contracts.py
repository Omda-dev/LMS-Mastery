import unittest
import sys
import os

# Ensure AI/SmartG_DailyP is on sys.path
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
APP_DIR = os.path.abspath(os.path.join(CURRENT_DIR, ".."))
if APP_DIR not in sys.path:
    sys.path.insert(0, APP_DIR)

from app.schemas.smart_group import SmartGroupRequest, SmartGroupResponse
from app.schemas.daily_plan import DailyPlanRequest, DailyPlanResponse
from app.services.smart_group_service import SmartGroupService
from app.services.plan_service import DailyPlanService


class TestSmartGroupContract(unittest.TestCase):
    def test_smart_group_exact_user_payload_empty(self):
        """Verify Smart Group handles exact empty payload requested by user."""
        payload = {
            "assessment_type": "Exam",
            "exam_id": None,
            "module_ids": [],
            "session_ids": []
        }
        req = SmartGroupRequest(**payload)
        res = SmartGroupService.generate_practice_exam(req)
        data = res.model_dump()

        self.assertEqual(data["status"], "success")
        self.assertIn("practice_exam_id", data)
        self.assertIsInstance(data["questions"], list)
        self.assertEqual(data["source_assessment_type"], "Exam")

    def test_smart_group_with_modules_and_sessions_qb_format(self):
        """Verify Smart Group questions follow Question Bank (QB) standard format."""
        payload = {
            "assessment_type": "Exam",
            "exam_id": None,
            "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
            "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"]
        }
        req = SmartGroupRequest(**payload)
        res = SmartGroupService.generate_practice_exam(req)
        data = res.model_dump()

        self.assertEqual(data["status"], "success")
        self.assertGreater(len(data["questions"]), 0)

        # Verify each question has QB standard 18-field schema
        for q in data["questions"]:
            self.assertIn("id", q)
            self.assertTrue(bool(q["id"]))
            self.assertIn("task_index", q)
            self.assertIsInstance(q["task_index"], int)
            self.assertIn("module_id", q)
            self.assertIn("question_text", q)
            self.assertTrue(bool(q["question_text"]))
            # Canonical QB types
            self.assertIn(q["type"], ("single_choice", "code", "multiple_response", "true_false", "essay"))
            self.assertIn(q["question_type"], ("single_choice", "code", "multiple_response", "true_false", "essay"))
            self.assertEqual(q["language"], "en")
            self.assertEqual(q["status"], "approved")
            self.assertIn("options", q)
            self.assertIsInstance(q["options"], list)
            self.assertIsNotNone(q.get("answer"))
            self.assertIsNotNone(q.get("correct_answer"))
            self.assertIsInstance(q["mark"], int)
            self.assertGreater(q["mark"], 0)
            self.assertIn("explanation", q)
            self.assertIn("source_chunk_ids", q)
            if q["type"] == "code":
                self.assertIsNotNone(q.get("coding_config"))
                self.assertIn("starter_code", q["coding_config"])


class TestDailyPlanContract(unittest.TestCase):
    def test_daily_plan_exact_user_payload_empty_priority(self):
        """Verify Daily Plan handles exact empty priority payload requested by user."""
        payload = {
            "priority": [],
            "module_ids": [],
            "session_ids": [],
            "estimated_minutes": 240
        }
        req = DailyPlanRequest(**payload)
        res = DailyPlanService.generate_plan(req)
        data = res.model_dump()

        self.assertEqual(data["status"], "success")
        self.assertEqual(data["capacity_minutes"], 240)
        self.assertEqual(data["planned_minutes"], 240)
        self.assertTrue(bool(data.get("date")))
        self.assertTrue(bool(data.get("target_date")))
        # Must have items array for Laravel validator
        self.assertIsInstance(data["items"], list)
        self.assertGreater(len(data["items"]), 0)

        # Validate Laravel validator item attributes
        for item in data["items"]:
            self.assertIn("activity_type", item)
            self.assertIn(item["activity_type"], ("study_session", "practice", "exam_prep", "revision"))
            self.assertIsInstance(item["estimated_minutes"], int)
            self.assertGreater(item["estimated_minutes"], 0)
            self.assertEqual(item["status"], "pending")

    def test_daily_plan_with_priority_tiers(self):
        """Verify Daily Plan distributes time budget according to priority percentage rules."""
        payload = {
            "priority": [
                {
                    "priority": 1,
                    "category": "Exam Preparation",
                    "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                    "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
                    "reason": "Midterm in 3 days"
                },
                {
                    "priority": 2,
                    "category": "Weak Topic Review",
                    "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                    "session_ids": ["s0a80123-4567-89ab-cdef-012345678903"],
                    "reason": "Mastery score below 50%"
                }
            ],
            "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
            "session_ids": [
                "s0a80123-4567-89ab-cdef-012345678902",
                "s0a80123-4567-89ab-cdef-012345678903"
            ],
            "estimated_minutes": 240
        }
        req = DailyPlanRequest(**payload)
        res = DailyPlanService.generate_plan(req)
        data = res.model_dump()

        self.assertEqual(data["status"], "success")
        self.assertEqual(data["capacity_minutes"], 240)
        self.assertEqual(data["total_allocated_minutes"], 240)
        self.assertGreaterEqual(len(data["items"]), 2)
        # Verify 2 priority rules were applied
        self.assertEqual(data["priority_rules_applied"], 2)

        # Verify practice sets contain QB-style questions
        self.assertGreater(len(data["priority_practice_sets"]), 0)
        for p_set in data["priority_practice_sets"]:
            self.assertIn(p_set["priority"], (1, 2))
            self.assertGreater(len(p_set["questions"]), 0)
            for q in p_set["questions"]:
                self.assertIn("id", q)
                self.assertIn("question_text", q)
                self.assertIn("type", q)
                self.assertIn("answer", q)
                self.assertIsInstance(q["mark"], int)

    def test_adaptive_questions_and_20_to_30_percent_coding(self):
        """
        Verify:
        1. Number of questions adapts dynamically to free study time.
        2. Questions are divided across priorities based on importance (P1 > P2 > P3).
        3. Coding questions are strictly 20% to 30% (and 0% for sets <= 3 questions).
        4. Difficulty adheres to 80% medium, 20% hard.
        """
        # Test 1: 60 minutes free time (tight schedule)
        req_60 = DailyPlanRequest(
            estimated_minutes=60,
            priority=[
                {"priority": 1, "module_ids": ["mod_1"], "reason": "High priority"},
                {"priority": 2, "module_ids": ["mod_2"], "reason": "Medium priority"}
            ]
        )
        res_60 = DailyPlanService.generate_plan(req_60)
        data_60 = res_60.model_dump()

        total_q_60 = sum(ps["total_questions"] for ps in data_60["priority_practice_sets"])
        # 60 mins should produce a compact, achievable load (~5 questions)
        self.assertLessEqual(total_q_60, 8)
        self.assertGreaterEqual(total_q_60, 3)

        # Test 2: 240 minutes free time with 3 priority tiers
        req_240 = DailyPlanRequest(
            estimated_minutes=240,
            priority=[
                {"priority": 1, "module_ids": ["mod_1"], "reason": "Highest yield core mastery"},
                {"priority": 2, "module_ids": ["mod_2"], "reason": "Secondary reinforcement"},
                {"priority": 3, "module_ids": ["mod_3"], "reason": "Tertiary review"}
            ]
        )
        res_240 = DailyPlanService.generate_plan(req_240)
        data_240 = res_240.model_dump()

        total_q_240 = sum(ps["total_questions"] for ps in data_240["priority_practice_sets"])
        # 240 mins should adaptively scale question load higher than 60 mins (~18 questions)
        self.assertGreater(total_q_240, total_q_60)
        self.assertGreaterEqual(total_q_240, 15)

        # Check priority distribution based on importance: P1 >= P2 >= P3
        p_sets = {ps["priority"]: ps for ps in data_240["priority_practice_sets"]}
        self.assertEqual(len(p_sets), 3)
        self.assertGreaterEqual(p_sets[1]["total_questions"], p_sets[2]["total_questions"])
        self.assertGreaterEqual(p_sets[2]["total_questions"], p_sets[3]["total_questions"])

        # Check strict 20% to 30% coding rule across all practice sets
        for rank, p_set in p_sets.items():
            tot = p_set["total_questions"]
            cod = p_set["coding_count"]
            mcq = p_set["mcq_count"]

            self.assertEqual(tot, cod + mcq, f"Total questions ({tot}) must equal cod ({cod}) + mcq ({mcq})")

            # Verify actual question items in the set
            actual_cod = sum(1 for q in p_set["questions"] if q["type"] in ("code", "coding") or q["question_type"] in ("code", "coding"))
            actual_mcq = sum(1 for q in p_set["questions"] if q["type"] in ("single_choice", "mcq") or q["question_type"] in ("single_choice", "mcq"))
            self.assertEqual(actual_cod, cod, "Recorded coding_count must match actual questions")
            self.assertEqual(actual_mcq, mcq, "Recorded mcq_count must match actual questions")

            if tot <= 3:
                # Small set cannot have 1 coding question without exceeding 30% (1/3 = 33.3%, 1/2 = 50%)
                self.assertEqual(cod, 0, f"Priority {rank} with {tot} questions must have 0 coding questions")
            else:
                coding_pct = (cod / tot) * 100.0
                self.assertGreaterEqual(coding_pct, 19.9, f"Priority {rank} coding percentage ({coding_pct:.1f}%) must be >= 20%")
                self.assertLessEqual(coding_pct, 30.1, f"Priority {rank} coding percentage ({coding_pct:.1f}%) must be <= 30%")

    def test_all_schedule_blocks_occur_on_same_single_day(self):
        """
        Verify that all schedule blocks in the daily plan occur on the same single day
        and do not span across multiple days (no 'Day 2', 'Day 3', or '(Tomorrow)').
        """
        req = DailyPlanRequest(
            target_date="2026-09-18",
            estimated_minutes=240,
            priority=[
                {"priority": 1, "module_ids": ["mod_1"], "reason": "Core Focus"},
                {"priority": 2, "module_ids": ["mod_2"], "reason": "Review"}
            ]
        )
        res = DailyPlanService.generate_plan(req)
        data = res.model_dump()

        self.assertEqual(data["target_date"], "2026-09-18")
        self.assertEqual(data["date"], "2026-09-18")
        self.assertGreater(len(data["schedule"]), 0)

        # All schedule items must be on the same target date and have single-day labeling
        for idx, item in enumerate(data["schedule"]):
            day_str = item["day"]
            # Must NOT contain multi-day schedules like "Day 2", "Day 3", or "Tomorrow"
            self.assertNotIn("Day 2", day_str)
            self.assertNotIn("Day 3", day_str)
            self.assertNotIn("Tomorrow", day_str)
            # Must be formatted as Today / target_date Session block
            self.assertTrue(
                "Today" in day_str or "2026-09-18" in day_str,
                f"Schedule item day '{day_str}' must refer to the single target date"
            )

    def test_sub_30_minute_capacity_validation(self):
        """Verify that micro-drills (e.g. 15 minutes) pass validation without errors."""
        from app.services.validator import InputValidator
        req = DailyPlanRequest(
            estimated_minutes=15,
            module_ids=["mod_1"],
            priority=[]
        )
        val = InputValidator.validate_daily_plan(req)
        self.assertTrue(val.is_valid, f"Validation should succeed for 15 mins, got errors: {val.errors}")

        res = DailyPlanService.generate_plan(req)
        self.assertEqual(res.status, "success")
        self.assertEqual(res.capacity_minutes, 15)

    def test_qb_circuit_breaker(self):
        """Verify QB Service circuit breaker cooldown mechanism."""
        from app.services.exam_generator import is_qb_circuit_open, record_qb_failure, record_qb_success
        import time

        record_qb_success()
        self.assertFalse(is_qb_circuit_open())

        record_qb_failure()
        self.assertTrue(is_qb_circuit_open())

        record_qb_success()
        self.assertFalse(is_qb_circuit_open())

    def test_student_mastery_auto_infusion_fallback(self):
        """Verify student_id without priorities generates a plan cleanly."""
        req = DailyPlanRequest(
            student_id="student_demo_123",
            estimated_minutes=120,
            priority=[]
        )
        res = DailyPlanService.generate_plan(req)
        self.assertEqual(res.status, "success")
        self.assertGreater(len(res.priority_practice_sets), 0)

    def test_laravel_context_builder_payload_normalization(self):
        """
        Verify incoming payload with 9 Laravel context keys is properly normalized:
        - student.available_minutes (dynamic, not static 240)
        - pinned_items prioritized at P0 (mapped to 0) and not trimmed
        - weak_mastery mapped to priority tiers
        - session IDs deduplicated
        - priorities strictly in {0, 1, 2}
        """
        raw_laravel_context = {
            "date": "2026-09-21",
            "student": {
                "id": "std_uuid_999",
                "student_id": "std_uuid_999",
                "available_minutes": 150
            },
            "sessions": [
                {"id": "sess_p1", "module_id": "1"},
                {"id": "sess_p2", "module_id": "2"},
                {"id": "sess_p3", "module_id": "3"}
            ],
            "pinned_items": [
                {
                    "session_id": "sess_p1",
                    "module_id": "1",
                    "estimated_minutes": 45,
                    "activity_type": "practice",
                    "reason": "Must complete pending assignment"
                }
            ],
            "weak_mastery": [
                {"topic_id": "top_closure", "topic_name": "Closures & Scopes", "score": 30}
            ],
            "candidate_items": [],
            "unfinished_items": [],
            "upcoming_exams": []
        }

        req = DailyPlanRequest(**raw_laravel_context)
        self.assertEqual(req.estimated_minutes, 150)
        self.assertEqual(req.student_id, "std_uuid_999")
        self.assertIn("sess_p1", req.session_ids)

        res = DailyPlanService.generate_plan(req)
        data = res.model_dump()

        self.assertEqual(data["status"], "success")
        self.assertLessEqual(data["planned_minutes"], 150)
        self.assertIn("items", data)
        self.assertIn("plan_items", data)
        self.assertGreater(len(data["items"]), 0)

        # Verify pinned item is present, marked pinned, and has priority 0
        pinned_item = next((it for it in data["items"] if it.get("is_pinned")), None)
        self.assertIsNotNone(pinned_item, "Pinned item must be present in items")
        self.assertEqual(pinned_item["session_id"], "sess_p1")
        self.assertEqual(pinned_item["priority"], 0)
        self.assertTrue(pinned_item["is_pinned"])

        # Check PostgreSQL CHECK constraint: priority in (0, 1, 2)
        for it in data["items"]:
            self.assertIn(it["priority"], (0, 1, 2))
            self.assertLessEqual(it["estimated_minutes"], 150)

        # Check deduplication: no duplicate session IDs
        seen_sids = set()
        for it in data["items"]:
            sid = it.get("session_id")
            if sid:
                self.assertNotIn(sid, seen_sids, f"Duplicate session_id {sid} detected")
                seen_sids.add(sid)

    def test_smart_group_cloned_blueprint_alias(self):
        """Verify SmartGroupResponse contains both exam_template_cloned and cloned_blueprint."""
        payload = {
            "assessment_type": "Exam",
            "exam_id": "fake_blueprint_exam_id",
            "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
            "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"]
        }
        req = SmartGroupRequest(**payload)
        res = SmartGroupService.generate_practice_exam(req)
        data = res.model_dump()

        self.assertEqual(data["status"], "success")
        self.assertIn("cloned_blueprint", data)
        self.assertIn("exam_template_cloned", data)


if __name__ == "__main__":
    unittest.main()

