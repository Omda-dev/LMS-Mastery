import os
import sys
import json
import logging
from typing import Optional

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
INDEX_FILE = os.path.join(CURRENT_DIR, "index.html")

# Ensure app package is discoverable
if CURRENT_DIR not in sys.path:
    sys.path.insert(0, CURRENT_DIR)

from app.config import settings
from app.database.connection import is_db_available, execute_query
from app.schemas.daily_plan import DailyPlanRequest, DailyPlanResponse
from app.schemas.smart_group import SmartGroupRequest, SmartGroupResponse
from app.services.plan_service import DailyPlanService
from app.services.smart_group_service import SmartGroupService
from app.services.content_fetcher import ContentFetcher
from app.services.curriculum_resolver import CurriculumResolver
from app.services.validator import InputValidator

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
    from fastapi import FastAPI, HTTPException, Query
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

    @app.post("/api/v1/daily-plans/generate", response_model=DailyPlanResponse)
    async def generate_daily_plan(req: DailyPlanRequest):
        """
        Generates Personalized Daily Study Plan by fetching real materials
        from topics, course_sessions, documents, and assessment_embeddings tables.
        """
        try:
            return DailyPlanService.generate_plan(req)
        except Exception as e:
            logger.exception("Error in generate_daily_plan: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    @app.post("/api/v1/smart-groups/practice-exam", response_model=SmartGroupResponse)
    async def generate_smart_group_practice_exam(req: SmartGroupRequest):
        """
        Generates Smart Group Practice Exam using RAG on assessment_embeddings,
        curriculum topics, and duplicate question detection.
        """
        try:
            return SmartGroupService.generate_practice_exam(req)
        except Exception as e:
            logger.exception("Error in generate_smart_group_practice_exam: %s", e)
            raise HTTPException(status_code=500, detail=str(e))

    USE_FASTAPI = True

except ImportError:
    USE_FASTAPI = False


if __name__ == "__main__":
    if USE_FASTAPI:
        print("=================================================================")
        print(">> Starting Studio with FastAPI on http://127.0.0.1:8003")
        print(">> Docs available at http://127.0.0.1:8003/docs")
        print("=================================================================")
        uvicorn.run("main:app", host="127.0.0.1", port=8003, reload=True)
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
                    else:
                        self._send_json({"error": "Blueprint not found"}, status=404)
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

                if parsed.path == "/api/v1/daily-plans/generate":
                    try:
                        req = DailyPlanRequest(**data)
                        res = DailyPlanService.generate_plan(req)
                        self._send_json(res.model_dump() if hasattr(res, "model_dump") else res.dict())
                    except Exception as e:
                        logger.exception("Fallback server error in daily plan: %s", e)
                        self._send_json({"status": "error", "message": str(e)}, status=500)

                elif parsed.path == "/api/v1/smart-groups/practice-exam":
                    try:
                        req = SmartGroupRequest(**data)
                        res = SmartGroupService.generate_practice_exam(req)
                        self._send_json(res.model_dump() if hasattr(res, "model_dump") else res.dict())
                    except Exception as e:
                        logger.exception("Fallback server error in smart group: %s", e)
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
