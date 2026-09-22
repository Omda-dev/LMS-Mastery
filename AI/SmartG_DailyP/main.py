import os
import sys
import json
import logging
from typing import Optional, Dict, Any

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
INDEX_FILE = os.path.join(CURRENT_DIR, "index.html")

# Ensure app package is discoverable
if CURRENT_DIR not in sys.path:
    sys.path.insert(0, CURRENT_DIR)

from app.config import settings
from app.database.connection import is_db_available, execute_query
from app.schemas.daily_plan import DailyPlanRequest, DailyPlanResponse
from app.schemas.smart_group import (
    SmartGroupRequest,
    SmartGroupResponse,
    QuestionGenerationRequest,
    QuestionGenerationResponse
)
from app.services.plan_service import DailyPlanService
from app.services.smart_group_service import SmartGroupService
from app.services.question_generator_service import QuestionGeneratorService
from app.services.content_fetcher import ContentFetcher, InsufficientSourceContentError
from app.services.curriculum_resolver import CurriculumResolver
from app.services.validator import InputValidator
from app.services.backend_client import BackendDispatcher
from app.services.logger_utils import TerminalLogger
import time

logging.basicConfig(level=logging.INFO, format="%(asctime)s [%(levelname)s] %(name)s: %(message)s")
logger = logging.getLogger("main")

def get_db_health_status():
    """Returns database connection status and record counts across tables."""
    connected = is_db_available()
    counts = {
        "modules": 0,
        "sessions_chatbot": 0,
        "documents": 0,
        "learning_materials": 0,
        "diplomas": 0,
        "courses": 0,
        "course_sessions": 0,
        "materials": 0,
        "topics": 0,
        "questions": 0,
        "students": 0,
        "mastery_scores": 0,
        "assessments": 0,
        "assessment_blueprints": 0,
        "assessment_blueprint_rows": 0,
        "assessment_blueprint_type_counts": 0
    }
    if connected:
        for tbl in list(counts.keys()):
            try:
                r = execute_query(f'SELECT COUNT(*) AS c FROM "{tbl}";')
                if r:
                    counts[tbl] = r[0].get("c", 0)
            except Exception as e:
                logger.debug(f"[Health] Table {tbl} count notice: {e}")

    return {
        "database_connected": connected,
        "database_url": settings.get_conn_str().split("@")[-1] if "@" in settings.get_conn_str() else settings.get_conn_str(),
        "groq_configured": bool(settings.GROQ_API_KEY),
        "groq_model": settings.GROQ_MODEL,
        "table_counts": counts
    }

try:
    import uvicorn
    from fastapi import FastAPI, HTTPException, Query, Body, Request
    from fastapi.exceptions import RequestValidationError
    from fastapi.middleware.cors import CORSMiddleware
    from fastapi.responses import FileResponse, JSONResponse

    app = FastAPI(
        title=settings.PROJECT_NAME,
        version="1.0.0",
        description="AI Core Layer: Smart Group Practice Exam & Personalized Daily Plan Workflows"
    )

    app.add_middleware(
        CORSMiddleware,
        allow_origins=["*"],
        allow_credentials=True,
        allow_methods=["*"],
        allow_headers=["*"],
    )

    @app.exception_handler(RequestValidationError)
    async def validation_exception_handler(request: Request, exc: RequestValidationError):
        try:
            body = await request.json()
        except Exception:
            body = {}
        path = str(request.url.path)
        category = "DAILY_PLAN" if "daily" in path or "plan" in path else ("SMART_GROUP" if "smart" in path else "QUESTION_GEN")
        client_ip = request.client.host if request.client else None
        TerminalLogger.log_validation_error(
            category=category,
            endpoint=path,
            method=request.method,
            raw_payload=body,
            errors=exc.errors(),
            headers=dict(request.headers),
            client_ip=client_ip
        )
        return JSONResponse(status_code=422, content={"detail": exc.errors()})

    @app.get("/")
    async def serve_studio():
        if os.path.exists(INDEX_FILE):
            return FileResponse(INDEX_FILE, media_type="text/html")
        raise HTTPException(status_code=404, detail="index.html not found")

    @app.get("/api/v1/system/health")
    async def system_health():
        """Returns connection and database table health."""
        return get_db_health_status()

    @app.get("/api/v1/system/modules")
    async def get_modules():
        """Returns all modules (= courses) from database tables."""
        return ContentFetcher.fetch_all_available_modules()

    @app.get("/api/v1/system/sessions")
    async def get_sessions():
        """Returns all course sessions from database tables."""
        return ContentFetcher.fetch_all_available_sessions()

    @app.get("/api/v1/system/curriculum-options")
    async def get_curriculum_options():
        """Returns combined modules, sessions, and database table health status."""
        return CurriculumResolver.get_curriculum_catalog()

    # ── Curriculum-Specific Endpoints ─────────────────────────────────────────

    @app.get("/api/v1/curriculum/diplomas")
    async def get_curriculum_diplomas():
        """Returns all diploma tracks from diplomas table."""
        return CurriculumResolver.get_all_diplomas()

    @app.get("/api/v1/curriculum/modules")
    async def get_curriculum_modules(diploma_id: Optional[str] = Query(None)):
        """Returns all modules from modules table (or fallback courses)."""
        return CurriculumResolver.get_all_modules(diploma_id)

    @app.get("/api/v1/curriculum/modules/{module_id}/sessions")
    async def get_module_sessions(module_id: str):
        """Returns all sessions belonging to the specified module from sessions_chatbot table."""
        return CurriculumResolver.get_sessions_for_module(module_id)

    @app.get("/api/v1/curriculum/courses")
    async def get_curriculum_courses(diploma_id: Optional[str] = Query(None)):
        """Returns all courses (= modules) optionally filtered by diploma_id."""
        return CurriculumResolver.get_all_courses(diploma_id)

    @app.get("/api/v1/curriculum/courses/{course_id}/sessions")
    async def get_course_sessions(course_id: str):
        """Returns all sessions belonging to the specified course via FK."""
        return CurriculumResolver.get_sessions_for_course(course_id)

    @app.get("/api/v1/curriculum/sessions/{session_id}")
    async def get_session_detail(session_id: str):
        """Returns a single session by canonical UUID or crm_external_id."""
        sess = CurriculumResolver.get_session(session_id)
        if not sess:
            raise HTTPException(status_code=404, detail=f"Session '{session_id}' not found")
        return sess

    @app.get("/api/v1/curriculum/topics")
    async def get_topics(diploma_node_id: Optional[str] = Query(None)):
        """Returns fine-grained mastery topics."""
        return CurriculumResolver.get_all_topics(diploma_node_id)

    @app.get("/api/v1/curriculum/validate")
    async def validate_session_course(course_id: str = Query(...), session_id: str = Query(...)):
        """Validates whether a session belongs to a course via DB FK."""
        belongs = CurriculumResolver.validate_session_belongs_to_course(course_id, session_id)
        return {
            "course_id": course_id,
            "session_id": session_id,
            "belongs": belongs,
            "status": "valid" if belongs else "invalid"
        }

    @app.get("/api/v1/students/{student_id}/mastery")
    async def get_student_mastery(student_id: str):
        """Returns all mastery scores for a student from mastery_scores table."""
        return CurriculumResolver.get_student_mastery_scores(student_id)

    @app.get("/api/v1/curriculum/blueprints")
    async def get_blueprints():
        """Returns all assessment blueprints from assessment_blueprints."""
        return CurriculumResolver.get_all_assessment_blueprints()

    @app.get("/api/v1/curriculum/blueprints/{blueprint_or_assessment_id}")
    async def get_blueprint_detail(blueprint_or_assessment_id: str):
        """Returns detailed blueprint specification including difficulty and type rules."""
        bp = CurriculumResolver.get_assessment_blueprint(blueprint_or_assessment_id)
        if not bp:
            raise HTTPException(status_code=404, detail=f"Blueprint for '{blueprint_or_assessment_id}' not found")
        return bp

    # ── AI Generation Endpoints ───────────────────────────────────────────────

    # ── AI Generation Endpoints ───────────────────────────────────────────────

    @app.post(
        "/api/v1/daily-plans/generate",
        response_model=DailyPlanResponse,
        tags=["Daily Study Plan"],
        summary="Generate Personalized Daily Study Plan",
        description="Generates daily study plan items calibrated to student study capacity and priority budgets.",
        openapi_extra={
            "requestBody": {
                "content": {
                    "application/json": {
                        "example": {
                            "priority": [
                                {
                                    "priority": 1,
                                    "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                                    "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
                                    "reason": "Weak performance on closures"
                                }
                            ],
                            "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                            "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
                            "estimated_minutes": 240
                        }
                    }
                }
            }
        }
    )
    @app.post(
        "/api/v1/daily-plan/generate",
        response_model=DailyPlanResponse,
        tags=["Daily Study Plan"],
        include_in_schema=False
    )
    @app.post(
        "/api/daily-plan/generate",
        response_model=DailyPlanResponse,
        tags=["Daily Study Plan"],
        include_in_schema=False
    )
    @app.post(
        "/api/v1/planning/generate",
        response_model=DailyPlanResponse,
        tags=["Daily Study Plan"],
        include_in_schema=False
    )
    async def generate_daily_plan(req: DailyPlanRequest, request: Request = None):
        """
        Generates Personalized Daily Study Plan returning:
        - 'items': Formatted study activities for the backend validator
        - 'schedule': Calendar day blocks for frontend review
        - 'priority_practice_sets': Practice questions with QB-style schema
        """
        start_t = time.time()
        raw_body = None
        if request is not None:
            try:
                raw_body = await request.json()
            except Exception:
                pass
        if raw_body is None:
            raw_body = req.model_dump() if hasattr(req, "model_dump") else req.dict()

        client_ip = request.client.host if (request and request.client) else None
        headers = dict(request.headers) if request else {}
        endpoint = str(request.url.path) if request else "/api/v1/daily-plans/generate"
        method = request.method if request else "POST"

        TerminalLogger.log_inbound_inspection(
            category="DAILY_PLAN",
            endpoint=endpoint,
            method=method,
            raw_payload=raw_body,
            headers=headers,
            client_ip=client_ip
        )
        try:
            res = DailyPlanService.generate_plan(req)
            duration_ms = (time.time() - start_t) * 1000
            items = getattr(res, "items", []) or []
            TerminalLogger.log_outbound_response(
                category="DAILY PLAN",
                endpoint=endpoint,
                status="success",
                summary={
                    "Status": "success",
                    "Items Count": len(items),
                    "Planned Minutes": getattr(res, "planned_minutes", "N/A"),
                    "Capacity Minutes": getattr(res, "capacity_minutes", "N/A"),
                    "Target Date": getattr(res, "date", "N/A")
                },
                duration_ms=duration_ms
            )
            return res
        except Exception as e:
            duration_ms = (time.time() - start_t) * 1000
            TerminalLogger.log_outbound_response(
                category="DAILY PLAN",
                endpoint=endpoint,
                status="failed",
                summary={"Error": str(e)},
                duration_ms=duration_ms
            )
            logger.exception("Error in generate_daily_plan: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.get("/api/v1/daily-plans/generate", tags=["Daily Study Plan"])
    async def get_daily_plan_demo_or_info(
        run: bool = Query(False, description="Set to true to run a live demo plan generation in the browser"),
        student_id: Optional[str] = Query(None, description="Optional student ID"),
        capacity_minutes: int = Query(240, description="Available study minutes")
    ):
        """
        Browser-friendly GET endpoint. Returns endpoint docs or runs live demo generation when ?run=true.
        """
        if run:
            try:
                if not student_id:
                    from app.database.connection import execute_query
                    rows = execute_query('SELECT id FROM "students" LIMIT 1;')
                    student_id = str(rows[0]["id"]) if rows else "demo_student"
                req = DailyPlanRequest(student_id=student_id, estimated_minutes=capacity_minutes)
                return DailyPlanService.generate_plan(req)
            except Exception as e:
                logger.exception("Error in demo daily plan: %s", e)
                raise HTTPException(status_code=500, detail=str(e))

        return {
            "endpoint": "/api/v1/daily-plans/generate",
            "method": "POST",
            "description": "Generates a personalized daily study plan and isolated practice question sets.",
            "test_in_browser_link": "http://127.0.0.1:8003/api/v1/daily-plans/generate?run=true",
            "interactive_studio": "http://127.0.0.1:8003",
            "swagger_docs": "http://127.0.0.1:8003/docs",
            "sample_post_payload": {
                "priority": [],
                "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
                "estimated_minutes": 240
            }
        }

    @app.post(
        "/api/v1/smart-groups/practice-exam",
        response_model=SmartGroupResponse,
        tags=["Smart Group Remediation"],
        summary="Generate Smart Group Remediation Exam",
        description="Generates a complete remediation assessment with QB-standard question objects.",
        openapi_extra={
            "requestBody": {
                "content": {
                    "application/json": {
                        "example": {
                            "assessment_type": "Exam",
                            "exam_id": None,
                            "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                            "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"],
                            "group_aim": "Targeted remediation on core programming principles"
                        }
                    }
                }
            }
        }
    )
    @app.post(
        "/api/v1/smart-groups/generate-exam",
        response_model=SmartGroupResponse,
        tags=["Smart Group Remediation"],
        include_in_schema=False
    )
    @app.post(
        "/api/v1/smart-group/practice-exam",
        response_model=SmartGroupResponse,
        tags=["Smart Group Remediation"],
        include_in_schema=False
    )
    async def generate_smart_group_practice_exam(req: SmartGroupRequest, request: Request = None):
        """
        Generates Smart Group Practice Exam using RAG and QB question formatting:
        - 'questions': Array of questions matching Question Bank schema (type, difficulty, options, answer, mark, explanation)
        - 'practice_exam_id': Generated assessment identifier
        """
        start_t = time.time()
        raw_body = None
        if request is not None:
            try:
                raw_body = await request.json()
            except Exception:
                pass
        if raw_body is None:
            raw_body = req.model_dump() if hasattr(req, "model_dump") else req.dict()

        client_ip = request.client.host if (request and request.client) else None
        headers = dict(request.headers) if request else {}
        endpoint = str(request.url.path) if request else "/api/v1/smart-groups/practice-exam"
        method = request.method if request else "POST"

        TerminalLogger.log_inbound_inspection(
            category="SMART_GROUP",
            endpoint=endpoint,
            method=method,
            raw_payload=raw_body,
            headers=headers,
            client_ip=client_ip
        )
        try:
            res = SmartGroupService.generate_practice_exam(req)
            duration_ms = (time.time() - start_t) * 1000
            questions = getattr(res, "questions", []) or []
            TerminalLogger.log_outbound_response(
                category="SMART GROUP PRACTICE EXAM",
                endpoint=endpoint,
                status="success",
                summary={
                    "Status": "success",
                    "Questions Count": len(questions),
                    "Practice Exam ID": getattr(res, "practice_exam_id", "N/A"),
                    "Source Assessment Type": getattr(res, "source_assessment_type", "N/A")
                },
                duration_ms=duration_ms
            )
            return res
        except Exception as e:
            duration_ms = (time.time() - start_t) * 1000
            TerminalLogger.log_outbound_response(
                category="SMART GROUP PRACTICE EXAM",
                endpoint=endpoint,
                status="failed",
                summary={"Error": str(e)},
                duration_ms=duration_ms
            )
            logger.exception("Error in generate_smart_group_practice_exam: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.get("/api/v1/smart-groups/practice-exam", tags=["Smart Group Remediation"])
    async def get_smart_group_demo_or_info(
        run: bool = Query(False, description="Set to true to run a live demo exam generation in the browser"),
        exam_id: Optional[str] = Query(None, description="Assessment Blueprint ID (e.g. ai_001 or UUID)"),
        group_aim: str = Query("Targeted remediation", description="Aim of the smart group")
    ):
        """
        Browser-friendly GET endpoint. Returns endpoint docs or runs live demo generation when ?run=true.
        """
        if run:
            try:
                if not exam_id:
                    from app.database.connection import execute_query
                    rows = execute_query('SELECT assessment_id FROM "assessment_blueprints" LIMIT 1;')
                    exam_id = str(rows[0]["assessment_id"]) if rows else "ai_001"
                req = SmartGroupRequest(exam_id=exam_id, group_aim=group_aim, assessment_type="Exam")
                return SmartGroupService.generate_practice_exam(req)
            except Exception as e:
                logger.exception("Error in demo exam generation: %s", e)
                raise HTTPException(status_code=500, detail=str(e))

        return {
            "endpoint": "/api/v1/smart-groups/practice-exam",
            "method": "POST",
            "description": "Generates a Smart Group Practice Exam with questions, answers, and explanations formatted like Question Bank (QB).",
            "test_in_browser_link": "http://127.0.0.1:8003/api/v1/smart-groups/practice-exam?run=true",
            "interactive_studio": "http://127.0.0.1:8003",
            "swagger_docs": "http://127.0.0.1:8003/docs",
            "sample_post_payload": {
                "assessment_type": "Exam",
                "exam_id": None,
                "module_ids": ["c0a80123-4567-89ab-cdef-012345678901"],
                "session_ids": ["s0a80123-4567-89ab-cdef-012345678902"]
            }
        }

    # ── Dedicated Question Generation Endpoint ───────────────────────────────

    @app.post(
        "/api/v1/questions/generate",
        response_model=QuestionGenerationResponse,
        tags=["Question Generation"],
        summary="Generate Questions from Module & Sessions strictly grounded in content",
        description="Generates dynamic exam questions strictly from the selected module & sessions using blueprint rules as source of truth."
    )
    @app.post(
        "/api/ai/questions/generate",
        response_model=QuestionGenerationResponse,
        tags=["Question Generation"],
        include_in_schema=False
    )
    async def generate_questions_endpoint(req: QuestionGenerationRequest, request: Request = None):
        """
        Generates questions strictly from the selected module & session content in PostgreSQL,
        governed by the specified blueprint rules (exam_id_or_blueprint_id).
        """
        start_t = time.time()
        raw_body = None
        if request is not None:
            try:
                raw_body = await request.json()
            except Exception:
                pass
        if raw_body is None:
            raw_body = req.model_dump() if hasattr(req, "model_dump") else req.dict()

        client_ip = request.client.host if (request and request.client) else None
        headers = dict(request.headers) if request else {}
        endpoint = str(request.url.path) if request else "/api/v1/questions/generate"
        method = request.method if request else "POST"

        TerminalLogger.log_inbound_inspection(
            category="QUESTION_GEN",
            endpoint=endpoint,
            method=method,
            raw_payload=raw_body,
            headers=headers,
            client_ip=client_ip
        )
        try:
            res = QuestionGeneratorService.generate_questions(req)
            duration_ms = (time.time() - start_t) * 1000
            questions = getattr(res, "questions", []) or []
            TerminalLogger.log_outbound_response(
                category="QUESTION GENERATION",
                endpoint=endpoint,
                status="success",
                summary={
                    "Status": "success",
                    "Questions Count": len(questions),
                    "Blueprint ID": getattr(res, "blueprint_id", "N/A")
                },
                duration_ms=duration_ms
            )
            return res
        except ValueError as ve:
            duration_ms = (time.time() - start_t) * 1000
            msg = str(ve)
            status_code = 404 if "BLUEPRINT_NOT_FOUND" in msg else 422
            TerminalLogger.log_outbound_response(
                category="QUESTION GENERATION",
                endpoint=endpoint,
                status="failed",
                summary={"Error": msg, "StatusCode": status_code},
                duration_ms=duration_ms
            )
            raise HTTPException(status_code=status_code, detail=msg)
        except InsufficientSourceContentError as ise:
            duration_ms = (time.time() - start_t) * 1000
            msg = f"INSUFFICIENT_SOURCE_CONTENT: {str(ise)}"
            TerminalLogger.log_outbound_response(
                category="QUESTION GENERATION",
                endpoint=endpoint,
                status="failed",
                summary={"Error": msg, "StatusCode": 422},
                duration_ms=duration_ms
            )
            raise HTTPException(status_code=422, detail=msg)
        except Exception as e:
            duration_ms = (time.time() - start_t) * 1000
            TerminalLogger.log_outbound_response(
                category="QUESTION GENERATION",
                endpoint=endpoint,
                status="failed",
                summary={"Error": str(e)},
                duration_ms=duration_ms
            )
            logger.exception("Error in generate_questions_endpoint: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    # ── Backend Sync Endpoints ───────────────────────────────────────────────

    @app.post(
        "/api/v1/sync/practice-exam",
        tags=["Backend Integration"],
        summary="Generate and Sync Practice Exam to Laravel Backend"
    )
    async def sync_practice_exam_to_backend(
        req: SmartGroupRequest,
        request: Request = None,
        backend_url: Optional[str] = Query(None, description="Override backend URL (e.g. http://127.0.0.1:8000/api)"),
        token: Optional[str] = Query(None, description="Sanctum token for AI service account")
    ):
        """
        Generates practice exam questions and dispatches them directly to Laravel Backend
        via POST /api/ai/practice-exams.
        """
        raw_body = None
        if request is not None:
            try:
                raw_body = await request.json()
            except Exception:
                pass
        if raw_body is None:
            raw_body = req.model_dump() if hasattr(req, "model_dump") else req.dict()
        TerminalLogger.log_inbound_inspection(
            category="SMART_GROUP",
            endpoint=str(request.url.path) if request else "/api/v1/sync/practice-exam",
            method=request.method if request else "POST",
            raw_payload=raw_body,
            headers=dict(request.headers) if request else {},
            client_ip=request.client.host if (request and request.client) else None
        )
        try:
            exam_res = SmartGroupService.generate_practice_exam(req)
            payload = exam_res.model_dump() if hasattr(exam_res, "model_dump") else exam_res.dict()
            sync_res = BackendDispatcher.send_practice_exam(payload, backend_url=backend_url, token=token)
            return {
                "generated_exam": payload,
                "backend_sync": sync_res
            }
        except Exception as e:
            logger.exception("Error in sync_practice_exam_to_backend: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.post(
        "/api/v1/sync/questions",
        tags=["Backend Integration"],
        summary="Generate and Sync Questions directly to Laravel Backend"
    )
    async def sync_questions_to_backend(
        req: QuestionGenerationRequest,
        request: Request = None,
        backend_url: Optional[str] = Query(None, description="Override backend URL (e.g. http://127.0.0.1:8000/api)"),
        token: Optional[str] = Query(None, description="Sanctum token for AI service account")
    ):
        """
        Generates questions strictly grounded in module & session content and dispatches them
        directly to Laravel Backend via POST /api/ai/practice-exams (persisting into questions table).
        """
        raw_body = None
        if request is not None:
            try:
                raw_body = await request.json()
            except Exception:
                pass
        if raw_body is None:
            raw_body = req.model_dump() if hasattr(req, "model_dump") else req.dict()
        TerminalLogger.log_inbound_inspection(
            category="QUESTION_GEN",
            endpoint=str(request.url.path) if request else "/api/v1/sync/questions",
            method=request.method if request else "POST",
            raw_payload=raw_body,
            headers=dict(request.headers) if request else {},
            client_ip=request.client.host if (request and request.client) else None
        )
        try:
            gen_res = QuestionGeneratorService.generate_questions(req)
            payload = gen_res.model_dump() if hasattr(gen_res, "model_dump") else gen_res.dict()
            sync_res = BackendDispatcher.send_practice_exam(payload, backend_url=backend_url, token=token)
            return {
                "generated_questions": payload,
                "backend_sync": sync_res
            }
        except ValueError as ve:
            msg = str(ve)
            status_code = 404 if "BLUEPRINT_NOT_FOUND" in msg else 422
            raise HTTPException(status_code=status_code, detail=msg)
        except InsufficientSourceContentError as ise:
            raise HTTPException(status_code=422, detail=f"INSUFFICIENT_SOURCE_CONTENT: {str(ise)}")
        except Exception as e:
            logger.exception("Error in sync_questions_to_backend: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.post(
        "/api/v1/sync/daily-plan",
        tags=["Backend Integration"],
        summary="Generate and Sync Daily Plan to Laravel Backend"
    )
    async def sync_daily_plan_to_backend(
        req: DailyPlanRequest,
        request: Request = None,
        backend_url: Optional[str] = Query(None, description="Override backend URL (e.g. http://127.0.0.1:8000/api)"),
        token: Optional[str] = Query(None, description="Sanctum token for AI service account")
    ):
        """
        Generates personalized daily study plan and dispatches it directly to Laravel Backend
        via POST /api/ai/daily-plans.
        """
        raw_body = None
        if request is not None:
            try:
                raw_body = await request.json()
            except Exception:
                pass
        if raw_body is None:
            raw_body = req.model_dump() if hasattr(req, "model_dump") else req.dict()
        TerminalLogger.log_inbound_inspection(
            category="DAILY_PLAN",
            endpoint=str(request.url.path) if request else "/api/v1/sync/daily-plan",
            method=request.method if request else "POST",
            raw_payload=raw_body,
            headers=dict(request.headers) if request else {},
            client_ip=request.client.host if (request and request.client) else None
        )
        try:
            plan_res = DailyPlanService.generate_plan(req)
            payload = plan_res.model_dump() if hasattr(plan_res, "model_dump") else plan_res.dict()
            sync_res = BackendDispatcher.send_daily_plan(payload, backend_url=backend_url, token=token)
            return {
                "generated_plan": payload,
                "backend_sync": sync_res
            }
        except Exception as e:
            logger.exception("Error in sync_daily_plan_to_backend: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.post(
        "/api/v1/sync/dispatch-exam",
        tags=["Backend Integration"],
        summary="Dispatch Already-Generated Practice Exam to Laravel Backend"
    )
    async def dispatch_exam_to_backend(
        payload: Dict[str, Any] = Body(...),
        request: Request = None,
        backend_url: Optional[str] = Query(None, description="Override backend URL (e.g. http://127.0.0.1:8000/api)"),
        token: Optional[str] = Query(None, description="Sanctum token for AI service account")
    ):
        """
        Takes an already-generated practice exam payload and syncs it to Laravel Backend.
        """
        if request:
            TerminalLogger.log_inbound_inspection(
                category="SMART_GROUP",
                endpoint=str(request.url.path),
                method=request.method,
                raw_payload=payload,
                headers=dict(request.headers),
                client_ip=request.client.host if request.client else None
            )
        try:
            sync_res = BackendDispatcher.send_practice_exam(payload, backend_url=backend_url, token=token)
            return {
                "success": sync_res.get("success", True) if isinstance(sync_res, dict) and "success" in sync_res else True,
                "backend_sync": sync_res
            }
        except Exception as e:
            logger.exception("Error in dispatch_exam_to_backend: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.post(
        "/api/v1/sync/dispatch-daily-plan",
        tags=["Backend Integration"],
        summary="Dispatch Already-Generated Daily Plan to Laravel Backend"
    )
    async def dispatch_daily_plan_to_backend(
        payload: Dict[str, Any] = Body(...),
        request: Request = None,
        backend_url: Optional[str] = Query(None, description="Override backend URL (e.g. http://127.0.0.1:8000/api)"),
        token: Optional[str] = Query(None, description="Sanctum token for AI service account")
    ):
        """
        Takes an already-generated daily plan payload and syncs it to Laravel Backend.
        """
        if request:
            TerminalLogger.log_inbound_inspection(
                category="DAILY_PLAN",
                endpoint=str(request.url.path),
                method=request.method,
                raw_payload=payload,
                headers=dict(request.headers),
                client_ip=request.client.host if request.client else None
            )
        try:
            sync_res = BackendDispatcher.send_daily_plan(payload, backend_url=backend_url, token=token)
            return {
                "success": sync_res.get("success", True) if isinstance(sync_res, dict) and "success" in sync_res else True,
                "backend_sync": sync_res
            }
        except Exception as e:
            logger.exception("Error in dispatch_daily_plan_to_backend: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    USE_FASTAPI = True

except ImportError:
    USE_FASTAPI = False


if __name__ == "__main__":
    if USE_FASTAPI:
        print("=================================================================")
        print(">> Starting Studio with FastAPI on http://127.0.0.1:8003")
        print(">> Docs available at http://127.0.0.1:8003/docs")
        try:
            uvicorn.run("main:app", host="127.0.0.1", port=8003, reload=True)
        except Exception:
            uvicorn.run(app, host="127.0.0.1", port=8003)
    else:
        # Fallback to Python standard library http.server with full API handling
        import http.server
        import socketserver
        import webbrowser
        from urllib.parse import urlparse, parse_qs

        PORT = 8003

        class StudioAPIHandler(http.server.SimpleHTTPRequestHandler):
            def __init__(self, *args, **kwargs):
                super().__init__(*args, directory=CURRENT_DIR, **kwargs)

            def do_GET(self):
                parsed = urlparse(self.path)
                params = parse_qs(parsed.query)

                if parsed.path == "/api/v1/system/health":
                    self._send_json(get_db_health_status())
                elif parsed.path == "/api/v1/system/modules":
                    self._send_json(ContentFetcher.fetch_all_available_modules())
                elif parsed.path == "/api/v1/system/sessions":
                    self._send_json(ContentFetcher.fetch_all_available_sessions())
                elif parsed.path == "/api/v1/system/curriculum-options":
                    self._send_json(CurriculumResolver.get_curriculum_catalog())
                elif parsed.path == "/api/v1/curriculum/diplomas":
                    self._send_json(CurriculumResolver.get_all_diplomas())
                elif parsed.path == "/api/v1/curriculum/modules":
                    dip_id = params.get("diploma_id", [None])[0]
                    self._send_json(CurriculumResolver.get_all_modules(dip_id))
                elif parsed.path.startswith("/api/v1/curriculum/modules/") and parsed.path.endswith("/sessions"):
                    parts = parsed.path.strip("/").split("/")
                    module_id = parts[4] if len(parts) >= 6 else parts[-2]
                    self._send_json(CurriculumResolver.get_sessions_for_module(module_id))
                elif parsed.path == "/api/v1/curriculum/courses":
                    dip_id = params.get("diploma_id", [None])[0]
                    self._send_json(CurriculumResolver.get_all_courses(dip_id))
                elif parsed.path.startswith("/api/v1/curriculum/courses/") and parsed.path.endswith("/sessions"):
                    parts = parsed.path.strip("/").split("/")
                    course_id = parts[4] if len(parts) >= 6 else parts[-2]
                    self._send_json(CurriculumResolver.get_sessions_for_course(course_id))
                elif parsed.path.startswith("/api/v1/curriculum/sessions/"):
                    parts = parsed.path.strip("/").split("/")
                    session_id = parts[4] if len(parts) >= 5 else parts[-1]
                    sess = CurriculumResolver.get_session(session_id)
                    if sess:
                        self._send_json(sess)
                    else:
                        self._send_json({"error": "Session not found"}, status=404)
                elif parsed.path == "/api/v1/curriculum/topics":
                    dip_node = params.get("diploma_node_id", [None])[0]
                    self._send_json(CurriculumResolver.get_all_topics(dip_node))
                elif parsed.path == "/api/v1/curriculum/validate":
                    cid = params.get("course_id", [""])[0]
                    sid = params.get("session_id", [""])[0]
                    belongs = CurriculumResolver.validate_session_belongs_to_course(cid, sid)
                    self._send_json({
                        "course_id": cid,
                        "session_id": sid,
                        "belongs": belongs,
                        "status": "valid" if belongs else "invalid"
                    })
                elif parsed.path.startswith("/api/v1/students/") and parsed.path.endswith("/mastery"):
                    parts = parsed.path.strip("/").split("/")
                    student_id = parts[3]
                    self._send_json(CurriculumResolver.get_student_mastery_scores(student_id))
                elif parsed.path == "/api/v1/curriculum/blueprints":
                    self._send_json(CurriculumResolver.get_all_assessment_blueprints())
                elif parsed.path.startswith("/api/v1/curriculum/blueprints/"):
                    parts = parsed.path.strip("/").split("/")
                    bpid = parts[-1]
                    bp = CurriculumResolver.get_assessment_blueprint(bpid)
                    if bp:
                        self._send_json(bp)
                elif parsed.path in ("/api", "/api/v1"):
                    self._send_json({
                        "service": "Mastery AI Studio API",
                        "version": "1.0.0",
                        "interactive_studio": "http://127.0.0.1:8003/",
                        "endpoints": {
                            "GET /api/v1/system/health": "Health and database telemetry",
                            "GET /api/v1/curriculum/blueprints": "Assessment blueprints",
                            "GET /api/v1/curriculum/courses": "Curriculum courses/modules",
                            "GET /api/v1/system/sessions": "Course sessions",
                            "POST /api/v1/smart-groups/practice-exam": "Generate Smart Group practice exam",
                            "POST /api/v1/daily-plans/generate": "Generate Personalized Daily Study Plan"
                        }
                    })
                elif parsed.path == "/api/v1/smart-groups/practice-exam":
                    self._send_json({
                        "endpoint": "/api/v1/smart-groups/practice-exam",
                        "method": "POST",
                        "description": "Generates a Smart Group Practice Exam grounded in assessment blueprints.",
                        "notice": "You accessed this via GET in your browser. This endpoint requires an HTTP POST request.",
                        "interactive_ui": "Open http://127.0.0.1:8003 to test interactively in the browser UI.",
                        "curl_example": "curl -X POST http://127.0.0.1:8003/api/v1/smart-groups/practice-exam -H 'Content-Type: application/json' -d '{\"exam_id\": \"ai_001\", \"group_aim\": \"Remediation\"}'",
                        "sample_payload": {
                            "exam_id": "01a0af34-1e0d-72ab-85c4-ac481fde6955",
                            "group_aim": "Targeted remediation",
                            "assessment_type": "exam"
                        }
                    })
                elif parsed.path == "/api/v1/daily-plans/generate":
                    self._send_json({
                        "endpoint": "/api/v1/daily-plans/generate",
                        "method": "POST",
                        "description": "Generates a personalized daily study plan and isolated practice question sets.",
                        "notice": "You accessed this via GET in your browser. This endpoint requires an HTTP POST request.",
                        "interactive_ui": "Open http://127.0.0.1:8003 to test interactively in the browser UI.",
                        "curl_example": "curl -X POST http://127.0.0.1:8003/api/v1/daily-plans/generate -H 'Content-Type: application/json' -d '{\"student_id\": \"01a0aef6-5be0-7359-8ff7-bd8a23d46777\", \"target_date\": \"2026-09-17\", \"capacity_minutes\": 120}'",
                        "sample_payload": {
                            "student_id": "01a0aef6-5be0-7359-8ff7-bd8a23d46777",
                            "target_date": "2026-09-17",
                            "capacity_minutes": 120
                        }
                    })
                elif parsed.path in ("/", "/index.html"):
                    self.path = "/index.html"
                    return super().do_GET()
                else:
                    return super().do_GET()

            def do_POST(self):
                parsed = urlparse(self.path)
                content_len = int(self.headers.get("Content-Length", 0))
                post_body = self.rfile.read(content_len) if content_len > 0 else b"{}"

                try:
                    data = json.loads(post_body.decode("utf-8"))
                except Exception:
                    data = {}

                headers_dict = {k: v for k, v in self.headers.items()}
                client_ip = self.client_address[0] if hasattr(self, "client_address") else None

                if parsed.path in ("/api/v1/daily-plans/generate", "/api/v1/daily-plan/generate", "/api/daily-plan/generate"):
                    TerminalLogger.log_inbound_inspection(
                        category="DAILY_PLAN",
                        endpoint=parsed.path,
                        method="POST",
                        raw_payload=data,
                        headers=headers_dict,
                        client_ip=client_ip
                    )
                    try:
                        req = DailyPlanRequest(**data)
                        res = DailyPlanService.generate_plan(req)
                        self._send_json(res.model_dump() if hasattr(res, "model_dump") else res.dict())
                    except Exception as e:
                        logger.exception("Fallback server error in daily plan: %s", e)
                        self._send_json({"status": "error", "message": str(e)}, status=500)

                elif parsed.path in ("/api/v1/smart-groups/practice-exam", "/api/v1/smart-group/practice-exam", "/api/v1/smart-groups/generate-exam"):
                    TerminalLogger.log_inbound_inspection(
                        category="SMART_GROUP",
                        endpoint=parsed.path,
                        method="POST",
                        raw_payload=data,
                        headers=headers_dict,
                        client_ip=client_ip
                    )
                    try:
                        req = SmartGroupRequest(**data)
                        res = SmartGroupService.generate_practice_exam(req)
                        self._send_json(res.model_dump() if hasattr(res, "model_dump") else res.dict())
                    except Exception as e:
                        logger.exception("Fallback server error in smart group: %s", e)
                        self._send_json({"status": "error", "message": str(e)}, status=500)

                elif parsed.path in ("/api/v1/questions/generate", "/api/ai/questions/generate"):
                    TerminalLogger.log_inbound_inspection(
                        category="QUESTION_GEN",
                        endpoint=parsed.path,
                        method="POST",
                        raw_payload=data,
                        headers=headers_dict,
                        client_ip=client_ip
                    )
                    try:
                        req = QuestionGenerationRequest(**data)
                        res = QuestionGeneratorService.generate_questions(req)
                        self._send_json(res.model_dump() if hasattr(res, "model_dump") else res.dict())
                    except ValueError as ve:
                        msg = str(ve)
                        status_code = 404 if "BLUEPRINT_NOT_FOUND" in msg else 422
                        self._send_json({"status": "error", "message": msg}, status=status_code)
                    except InsufficientSourceContentError as ise:
                        self._send_json({"status": "error", "message": f"INSUFFICIENT_SOURCE_CONTENT: {str(ise)}"}, status=422)
                    except Exception as e:
                        logger.exception("Fallback server error in question generator: %s", e)
                        self._send_json({"status": "error", "message": str(e)}, status=500)
                else:
                    self.send_error(404, "Endpoint not found")

            def _send_json(self, data: Any, status: int = 200):
                resp = json.dumps(data, default=str, indent=2).encode("utf-8")
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(resp)))
                self.send_header("Access-Control-Allow-Origin", "*")
                self.send_header("Access-Control-Allow-Headers", "*")
                self.send_header("Access-Control-Allow-Methods", "*")
                self.end_headers()
                self.wfile.write(resp)

            def do_OPTIONS(self):
                self.send_response(200)
                self.send_header("Access-Control-Allow-Origin", "*")
                self.send_header("Access-Control-Allow-Headers", "*")
                self.send_header("Access-Control-Allow-Methods", "*")
                self.end_headers()

        print("=================================================================")
        print(">> Notice: Running with Python standard web server on http://127.0.0.1:8003")
        print(">> Handling API routes (/api/v1/daily-plans/generate & /practice-exam)")
        print(">> Accessing database tables and embedding tables dynamically")
        print("=================================================================")

        class ReusableTCPServer(socketserver.TCPServer):
            allow_reuse_address = True

        with ReusableTCPServer(("", PORT), StudioAPIHandler) as httpd:
            try:
                httpd.serve_forever()
            except KeyboardInterrupt:
                print("\nServer stopped.")
