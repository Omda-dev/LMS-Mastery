import os
import sys
import json
import time
import datetime
from typing import Dict, Any, List, Optional, Union

# ANSI Colors for clean terminal presentation
RESET = "\033[0m"
BOLD = "\033[1m"
DIM = "\033[2m"
RED = "\033[31m"
GREEN = "\033[32m"
YELLOW = "\033[33m"
BLUE = "\033[34m"
MAGENTA = "\033[35m"
CYAN = "\033[36m"
WHITE = "\033[37m"
BG_BLUE = "\033[44m"
BG_MAGENTA = "\033[45m"
BG_CYAN = "\033[46m"

# Disable ANSI if NO_COLOR environment variable is set or not a tty and not forced
if os.getenv("NO_COLOR"):
    RESET = BOLD = DIM = RED = GREEN = YELLOW = BLUE = MAGENTA = CYAN = WHITE = BG_BLUE = BG_MAGENTA = BG_CYAN = ""


# ==============================================================================
# EXPECTED CONTRACT SPECIFICATIONS
# ==============================================================================

DAILY_PLAN_CONTRACT = {
    "title": "Daily Study Plan",
    "description": "Personalized daily learning plan calibrated to student capacity and priority weak areas.",
    "expected_fields": [
        {
            "field": "student",
            "type": "object",
            "required": False,
            "description": "Student profile object containing 'student_id' (or 'id') and 'available_minutes' / 'available_minutes_per_day'.",
            "fallback": "student_id string, or auto-selected from database"
        },
        {
            "field": "student_id",
            "type": "string (UUID / ID)",
            "required": False,
            "description": "Direct student identifier if student object is not passed.",
            "fallback": "Extracts from student.student_id or default student"
        },
        {
            "field": "date / target_date",
            "type": "string (YYYY-MM-DD)",
            "required": False,
            "description": "Calendar target date for the daily plan.",
            "fallback": "Today's date (current day)"
        },
        {
            "field": "estimated_minutes / capacity_minutes",
            "type": "integer (10 to 1440)",
            "required": False,
            "description": "Total study time capacity in minutes available for the student today.",
            "fallback": "240 minutes (4.0 hours) or student's available_minutes"
        },
        {
            "field": "priority",
            "type": "array of objects (max 3)",
            "required": False,
            "description": "Rules with: priority (1=highest, 2=med, 3=low), module_ids (list), session_ids (list), reason (string).",
            "fallback": "Auto-derived from weak_mastery / weak_topics or curriculum progress"
        },
        {
            "field": "sessions / accessible_sessions / candidate_items",
            "type": "array of objects",
            "required": False,
            "description": "Available course sessions for the student. Each with: session_id, module_id, title, status.",
            "fallback": "Loaded dynamically from database courses & course_sessions"
        },
        {
            "field": "weak_mastery / weak_topics",
            "type": "array of objects",
            "required": False,
            "description": "List of student weak topics/scores e.g. [{'topic_id': ..., 'topic_name': ..., 'score': 45}].",
            "fallback": "Fetched from mastery_scores table for the student"
        },
        {
            "field": "module_ids",
            "type": "array of strings",
            "required": False,
            "description": "Direct module / course filter identifiers.",
            "fallback": "Extracted from candidate sessions or empty (all active)"
        },
        {
            "field": "session_ids",
            "type": "array of strings",
            "required": False,
            "description": "Direct session filter identifiers.",
            "fallback": "Extracted from candidate sessions or empty (all active)"
        },
        {
            "field": "unfinished_items",
            "type": "array of objects",
            "required": False,
            "description": "Carryover tasks from previous uncompleted plans prioritized for today.",
            "fallback": "[] (No pending carryover items)"
        },
        {
            "field": "pinned_items",
            "type": "array of objects",
            "required": False,
            "description": "Student or instructor pinned mandatory sessions for today.",
            "fallback": "[] (No pinned items)"
        },
        {
            "field": "shifted_items",
            "type": "array of objects",
            "required": False,
            "description": "Sessions postponed from earlier dates.",
            "fallback": "[] (No shifted items)"
        },
        {
            "field": "exams",
            "type": "array of objects",
            "required": False,
            "description": "Upcoming exams and assessments impacting schedule priority.",
            "fallback": "[] (No upcoming exams)"
        },
        {
            "field": "last_active",
            "type": "object / string / null",
            "required": False,
            "description": "Last active session timestamp or identifier for learning continuity.",
            "fallback": "None (No previous active session record)"
        }
    ],
    "canonical_example": {
        "date": datetime.date.today().isoformat(),
        "student": {
            "student_id": "01a0aef6-5be0-7359-8ff7-bd8a23d46777",
            "available_minutes": 240
        },
        "estimated_minutes": 240,
        "priority": [
            {
                "priority": 1,
                "category": "Remediation",
                "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
                "reason": "Weak mastery on asynchronous programming (Score: 45%)"
            }
        ],
        "sessions": [
            {
                "session_id": "s0a80123-4567-89ab-cdef-012345678902",
                "module_id": "c0a80123-4567-89ab-cdef-012345678901",
                "title": "Promises and Async/Await",
                "status": "in_progress"
            }
        ],
        "weak_mastery": [
            {
                "topic_id": "topic_async_01",
                "topic_name": "Asynchronous JS",
                "score": 45
            }
        ]
    }
}

SMART_GROUP_CONTRACT = {
    "title": "Smart Group Practice Exam",
    "description": "Targeted remediation assessment with QB-standard question items strictly grounded in curriculum content.",
    "expected_fields": [
        {
            "field": "assessment_type",
            "type": "string ('Exam' or 'Assignment')",
            "required": False,
            "description": "Type of assessment to generate practice items for.",
            "fallback": "'Exam'"
        },
        {
            "field": "exam_id / blueprint_id",
            "type": "string (UUID / blueprint identifier e.g. 'ai_001')",
            "required": False,
            "description": "Assessment blueprint providing difficulty distribution and question type mix.",
            "fallback": "Auto-selected active assessment blueprint from assessment_blueprints"
        },
        {
            "field": "module_ids / course_id",
            "type": "array of strings / string",
            "required": False,
            "description": "Scope of modules/courses to generate questions from.",
            "fallback": "Extracted from blueprint rows or all active curriculum courses"
        },
        {
            "field": "session_ids / session_id",
            "type": "array of strings / string",
            "required": False,
            "description": "Scope of sessions to source question concepts and source material from.",
            "fallback": "All sessions belonging to target module_ids in database"
        },
        {
            "field": "group_aim",
            "type": "string",
            "required": False,
            "description": "Remediation intent or pedagogical goal for the smart group.",
            "fallback": "'Targeted remediation on weak core concepts'"
        },
        {
            "field": "targets",
            "type": "array of objects [{course_id, session_ids}]",
            "required": False,
            "description": "Hierarchical course-to-sessions scoping.",
            "fallback": "Constructed automatically from module_ids and session_ids"
        },
        {
            "field": "student_ids",
            "type": "array of strings",
            "required": False,
            "description": "Student IDs assigned to this Smart Group cohort.",
            "fallback": "Empty list (cohort-level exam)"
        }
    ],
    "canonical_example": {
        "assessment_type": "Exam",
        "exam_id": "01a0af34-1e0d-72ab-85c4-ac481fde6955",
        "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
        "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
        "group_aim": "Targeted remediation on asynchronous control flow and error handling",
        "student_ids": ["01a0aef6-5be0-7359-8ff7-bd8a23d46777"]
    }
}

QUESTION_GEN_CONTRACT = {
    "title": "Question Generation",
    "description": "Dynamic question generation strictly grounded in module and session materials governed by blueprint rules.",
    "expected_fields": [
        {
            "field": "exam_id_or_blueprint_id / exam_id",
            "type": "string (UUID / blueprint identifier)",
            "required": True,
            "description": "Blueprint ID governing difficulty and question type distribution.",
            "fallback": "REQUIRED. If omitted, default active blueprint is selected."
        },
        {
            "field": "module_ids / course_id",
            "type": "array of strings",
            "required": True,
            "description": "Module/Course UUIDs providing teaching content.",
            "fallback": "Extracted from blueprint course mapping."
        },
        {
            "field": "session_ids",
            "type": "array of strings",
            "required": False,
            "description": "Session UUIDs to restrict content chunking.",
            "fallback": "All sessions for specified module_ids."
        },
        {
            "field": "target_count / total_questions",
            "type": "integer",
            "required": False,
            "description": "Total count of questions to generate.",
            "fallback": "Derived from blueprint row counts or default 10."
        }
    ],
    "canonical_example": {
        "exam_id_or_blueprint_id": "01a0af34-1e0d-72ab-85c4-ac481fde6955",
        "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
        "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
        "target_count": 5
    }
}


# ==============================================================================
# INSPECTION ENGINE
# ==============================================================================

class TerminalLogger:
    """
    Centralized terminal logger for AI services.
    Provides clear visual contrast in terminal showing:
    1. WHAT WAS RECEIVED (Actual Incoming Data)
    2. HOW THE SYSTEM EXPECTS THE DATA (Contract Specification & Canonical Example)
    3. RECEIVED VS EXPECTED CHECK (Alignment Analysis)
    """

    @staticmethod
    def _print_divider(char="=", length=82, color=CYAN):
        print(f"{color}{char * length}{RESET}", flush=True)

    @staticmethod
    def _inspect_contract(category: str, raw_data: Any) -> Dict[str, Any]:
        """
        Analyzes actual incoming data against the expected schema for the category.
        """
        if category == "DAILY_PLAN":
            spec = DAILY_PLAN_CONTRACT
            recognized_keys = {
                "student", "student_id", "date", "target_date",
                "estimated_minutes", "capacity_minutes", "priority",
                "sessions", "accessible_sessions", "candidate_items",
                "pinned_items", "unfinished_items", "shifted_items",
                "weak_mastery", "weak_topics", "exams", "upcoming_exams",
                "module_ids", "module_id", "session_ids", "session_id",
                "course_id", "learning_mode", "source_exam_ids", "source_assignment_ids",
                "last_active"
            }
        elif category == "SMART_GROUP":
            spec = SMART_GROUP_CONTRACT
            recognized_keys = {
                "assessment_type", "exam_id", "exam_id_or_blueprint_id", "blueprint_id",
                "assignment_id", "module_ids", "module_id", "course_id", "topic_id",
                "session_ids", "session_id", "student_ids", "group_id", "group_aim",
                "targets", "total_questions"
            }
        else:
            spec = QUESTION_GEN_CONTRACT
            recognized_keys = {
                "exam_id_or_blueprint_id", "exam_id", "blueprint_id",
                "module_ids", "module_id", "course_id",
                "session_ids", "session_id", "target_count", "total_questions"
            }

        if not isinstance(raw_data, dict):
            return {
                "spec": spec,
                "matched": [],
                "missing": [f["field"] for f in spec["expected_fields"]],
                "unmapped": [],
                "status": "NON_OBJECT_PAYLOAD"
            }

        received_keys = set(raw_data.keys())

        matched = []
        missing = []
        for ef in spec["expected_fields"]:
            field_name = ef["field"]
            options = [p.strip() for p in field_name.split("/")]
            found = [k for k in options if k in received_keys]
            if found:
                val = raw_data[found[0]]
                # Summary of value
                if isinstance(val, list):
                    val_str = f"list (length: {len(val)})"
                elif isinstance(val, dict):
                    val_str = f"dict (keys: {list(val.keys())})"
                elif val is None:
                    val_str = "null"
                else:
                    val_str = str(val)
                    if len(val_str) > 40:
                        val_str = val_str[:37] + "..."
                matched.append({
                    "field": field_name,
                    "matched_as": found[0],
                    "value_preview": val_str
                })
            elif (
                category == "DAILY_PLAN"
                and field_name == "student_id"
                and isinstance(raw_data.get("student"), dict)
                and (raw_data["student"].get("student_id") or raw_data["student"].get("id"))
            ):
                std_id = raw_data["student"].get("student_id") or raw_data["student"].get("id")
                matched.append({
                    "field": field_name,
                    "matched_as": "student.student_id",
                    "value_preview": str(std_id)
                })
            elif (
                category == "DAILY_PLAN"
                and "estimated_minutes" in field_name
                and isinstance(raw_data.get("student"), dict)
                and (raw_data["student"].get("available_minutes") or raw_data["student"].get("available_minutes_per_day"))
            ):
                avail_m = raw_data["student"].get("available_minutes") or raw_data["student"].get("available_minutes_per_day")
                matched.append({
                    "field": field_name,
                    "matched_as": "student.available_minutes",
                    "value_preview": f"{avail_m} mins"
                })
            else:
                missing.append({
                    "field": field_name,
                    "fallback": ef["fallback"]
                })

        unmapped = list(received_keys - recognized_keys)

        status = "FULL_MATCH" if len(missing) == 0 else "COMPATIBLE_WITH_DEFAULTS"
        return {
            "spec": spec,
            "matched": matched,
            "missing": missing,
            "unmapped": unmapped,
            "status": status
        }

    @classmethod
    def log_inbound_inspection(
        cls,
        category: str,
        endpoint: str,
        method: str,
        raw_payload: Any,
        headers: Optional[Dict[str, Any]] = None,
        client_ip: Optional[str] = None
    ):
        """
        Prints the complete inspection log showing:
        1. WHAT WAS GOT (Actual Incoming Data)
        2. HOW THE SYSTEM EXPECTS THE DATA
        3. RECEIVED VS EXPECTED CHECK
        """
        now = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
        headers = headers or {}
        correlation_id = headers.get("x-correlation-id") or headers.get("X-Correlation-ID") or "N/A"
        service_name = headers.get("x-mastery-service") or headers.get("X-Mastery-Service") or "Backend/Client"

        if category == "DAILY_PLAN":
            cat_label = "DAILY PLAN"
            theme_color = CYAN
        elif category == "SMART_GROUP":
            cat_label = "SMART GROUP PRACTICE EXAM"
            theme_color = MAGENTA
        else:
            cat_label = "QUESTION GENERATION"
            theme_color = BLUE

        # Header Banner
        cls._print_divider("=", 82, theme_color)
        print(f"{BOLD}{theme_color}📥 [AI TERMINAL] INCOMING DATA RECEIVED FROM BACKEND: {cat_label}{RESET}", flush=True)
        cls._print_divider("=", 82, theme_color)

        print(f"{BOLD}⏰ Timestamp     :{RESET} {now}")
        print(f"{BOLD}🌐 Endpoint      :{RESET} {GREEN}{method} {endpoint}{RESET}")
        if client_ip:
            print(f"{BOLD}🔗 Client IP     :{RESET} {client_ip}")
        print(f"{BOLD}🏷️  Mastery Service:{RESET} {YELLOW}{service_name}{RESET} | {BOLD}Correlation ID:{RESET} {correlation_id}")

        # SECTION 1: WHAT WAS RECEIVED (WHAT IT GOT)
        cls._print_divider("-", 82, YELLOW)
        print(f"{BOLD}{YELLOW}1. 📦 WHAT WAS RECEIVED (WHAT IT GOT - ACTUAL INCOMING DATA):{RESET}", flush=True)
        cls._print_divider("-", 82, YELLOW)

        try:
            formatted_json = json.dumps(raw_payload, indent=2, default=str)
            # If extremely long, show full or highlight length
            lines = formatted_json.split("\n")
            if len(lines) > 120:
                print("\n".join(lines[:100]))
                print(f"{DIM}... [Truncated {len(lines) - 100} lines in console - Total JSON size: {len(formatted_json)} bytes] ...{RESET}")
                print("\n".join(lines[-20:]))
            else:
                print(formatted_json)
        except Exception as e:
            print(f"{RED}[Error formatting payload]: {e} | Raw: {raw_payload}{RESET}")

        # SECTION 2: HOW THE SYSTEM EXPECTS THE DATA
        inspection = cls._inspect_contract(category, raw_payload)
        spec = inspection["spec"]

        cls._print_divider("-", 82, BLUE)
        print(f"{BOLD}{BLUE}2. 📋 HOW THE SYSTEM EXPECTS THE DATA ({spec['title']}):{RESET}", flush=True)
        cls._print_divider("-", 82, BLUE)
        print(f"{DIM}{spec['description']}{RESET}\n")

        print(f"{BOLD}{'FIELD / PROPERTY':<35} {'TYPE':<25} {'STATUS':<12}{RESET}")
        print(f"{DIM}{'-' * 82}{RESET}")
        for ef in spec["expected_fields"]:
            req_label = f"{RED}REQUIRED{RESET}" if ef["required"] else f"{DIM}OPTIONAL{RESET}"
            print(f"• {BOLD}{ef['field']:<33}{RESET} {CYAN}{ef['type']:<25}{RESET} {req_label}")
            print(f"  {DIM}Desc: {ef['description']}{RESET}")
            print(f"  {YELLOW}Fallback if missing: {ef['fallback']}{RESET}")

        print(f"\n{BOLD}⭐ CANONICAL REFERENCE EXAMPLE OF EXPECTED INCOMING DATA:{RESET}")
        print(f"{CYAN}{json.dumps(spec['canonical_example'], indent=2)}{RESET}")

        # SECTION 3: RECEIVED VS EXPECTED CHECK
        cls._print_divider("-", 82, GREEN)
        print(f"{BOLD}{GREEN}3. 🔍 RECEIVED VS EXPECTED CHECK (ALIGNMENT ANALYSIS):{RESET}", flush=True)
        cls._print_divider("-", 82, GREEN)

        # Matched Fields
        print(f"{BOLD}✅ MATCHED / RECOGNIZED FIELDS IN INCOMING DATA ({len(inspection['matched'])}):{RESET}")
        if inspection["matched"]:
            for m in inspection["matched"]:
                print(f"  ✓ {GREEN}{m['field']:<28}{RESET} -> Got {BOLD}{m['matched_as']}{RESET}: {DIM}{m['value_preview']}{RESET}")
        else:
            print(f"  {YELLOW}(None of the expected fields were directly found){RESET}")

        # Missing Fields & Fallbacks
        print(f"\n{BOLD}⚠️  MISSING FIELDS (SYSTEM USING DEFAULTS / FALLBACKS) ({len(inspection['missing'])}):{RESET}")
        if inspection["missing"]:
            for mis in inspection["missing"]:
                print(f"  • {YELLOW}{mis['field']:<28}{RESET} -> {DIM}Default applied: {mis['fallback']}{RESET}")
        else:
            print(f"  {GREEN}(All primary expected fields were provided!){RESET}")

        # Extra / Unmapped Fields
        if inspection["unmapped"]:
            print(f"\n{BOLD}ℹ️  EXTRA / UNMAPPED FIELDS RECEIVED ({len(inspection['unmapped'])}):{RESET}")
            for u in inspection["unmapped"]:
                print(f"  + {DIM}{u}{RESET}")

        # Final Status
        cls._print_divider("-", 82, theme_color)
        if inspection["status"] == "FULL_MATCH":
            print(f"{BOLD}{GREEN}🎯 CONTRACT STATUS: 100% MATCHED - Payload matches expected schema perfectly.{RESET}", flush=True)
        else:
            print(f"{BOLD}{CYAN}🎯 CONTRACT STATUS: COMPATIBLE - Payload parsed successfully with system fallbacks applied.{RESET}", flush=True)
        cls._print_divider("=", 82, theme_color)
        print("", flush=True)

    @classmethod
    def log_outbound_response(
        cls,
        category: str,
        endpoint: str,
        status: str,
        summary: Dict[str, Any],
        duration_ms: float
    ):
        """
        Prints outbound response telemetry to AI terminal.
        """
        color = GREEN if status == "success" else RED
        cls._print_divider("=", 82, color)
        print(f"{BOLD}{color}📤 [AI TERMINAL] OUTBOUND RESPONSE GENERATED: {category} ({status.upper()}){RESET}", flush=True)
        cls._print_divider("-", 82, color)
        print(f"{BOLD}Endpoint   :{RESET} {endpoint}")
        print(f"{BOLD}Duration   :{RESET} {duration_ms:.2f} ms")
        for k, v in summary.items():
            print(f"{BOLD}{k:<15}:{RESET} {v}")
        cls._print_divider("=", 82, color)
        print("", flush=True)

    @classmethod
    def log_backend_dispatch(
        cls,
        action: str,
        url: str,
        payload: Dict[str, Any]
    ):
        """
        Prints when AI dispatches practice exam or daily plan data to Laravel Backend.
        """
        cls._print_divider("=", 82, BLUE)
        print(f"{BOLD}{BLUE}🚀 [AI -> BACKEND DISPATCH] Sending data to Laravel Backend: {action}{RESET}", flush=True)
        cls._print_divider("-", 82, BLUE)
        print(f"{BOLD}Target URL :{RESET} {GREEN}{url}{RESET}")
        summary_keys = list(payload.keys())[:8]
        print(f"{BOLD}Payload    :{RESET} keys: {summary_keys} (Total JSON length: {len(json.dumps(payload, default=str))} bytes)")
        cls._print_divider("=", 82, BLUE)
        print("", flush=True)

    @classmethod
    def log_backend_response(
        cls,
        action: str,
        status_code: int,
        response_data: Any
    ):
        """
        Prints the response received from Laravel Backend after dispatching.
        """
        color = GREEN if status_code in (200, 201) else RED
        cls._print_divider("=", 82, color)
        print(f"{BOLD}{color}📥 [BACKEND -> AI RESPONSE] Result from Laravel: {action} (HTTP {status_code}){RESET}", flush=True)
        cls._print_divider("-", 82, color)
        try:
            print(json.dumps(response_data, indent=2, default=str))
        except Exception:
            print(str(response_data))
        cls._print_divider("=", 82, color)
        print("", flush=True)

    @classmethod
    def log_validation_error(
        cls,
        category: str,
        endpoint: str,
        method: str,
        raw_payload: Any,
        errors: Any,
        headers: Optional[Dict[str, Any]] = None,
        client_ip: Optional[str] = None
    ):
        """
        Prints validation failure details alongside what was received and how the system expects the data.
        """
        # First print the incoming vs expected comparison
        cls.log_inbound_inspection(category, endpoint, method, raw_payload, headers, client_ip)

        # Then print the validation failure block
        cls._print_divider("=", 82, RED)
        print(f"{BOLD}{RED}❌ [AI TERMINAL] REQUEST VALIDATION ERROR (HTTP 422){RESET}", flush=True)
        cls._print_divider("-", 82, RED)
        try:
            print(f"{BOLD}Errors Detail:{RESET}\n{json.dumps(errors, indent=2, default=str)}")
        except Exception:
            print(f"{BOLD}Errors Detail:{RESET} {errors}")
        cls._print_divider("=", 82, RED)
        print("", flush=True)
