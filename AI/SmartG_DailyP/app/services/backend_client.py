import os
import logging
from typing import Dict, Any, Optional

logger = logging.getLogger(__name__)

BACKEND_API_BASE = os.getenv("BACKEND_API_URL", "http://127.0.0.1:8000/api").rstrip("/")


class BackendDispatcher:
    """
    Decommissioned Callback Dispatcher.
    
    Under the Laravel-mediated architecture (matching Question Bank and Chatbot),
    FastAPI operates as a pure computation engine. It does not initiate write
    callbacks to Laravel or require BACKEND_AI_TOKEN.
    """

    @classmethod
    def get_token(cls, token: Optional[str] = None) -> str:
        return ""

    @classmethod
    def _headers(cls, token: Optional[str] = None) -> Dict[str, str]:
        return {
            "Content-Type": "application/json",
            "Accept": "application/json"
        }

    @classmethod
    def send_smart_group(
        cls,
        group_data: Dict[str, Any],
        backend_url: Optional[str] = None,
        token: Optional[str] = None
    ) -> Dict[str, Any]:
        logger.info("[BackendDispatcher] send_smart_group callback bypassed (Laravel-mediated architecture active).")
        return {
            "success": True,
            "decommissioned": True,
            "message": "FastAPI to Laravel callback decommissioned. Laravel mediates Smart Group persistence."
        }

    @classmethod
    def send_practice_exam(
        cls,
        exam_data: Dict[str, Any],
        backend_url: Optional[str] = None,
        token: Optional[str] = None
    ) -> Dict[str, Any]:
        logger.info("[BackendDispatcher] send_practice_exam callback bypassed (Laravel-mediated architecture active).")
        return {
            "success": True,
            "decommissioned": True,
            "message": "FastAPI to Laravel callback decommissioned. Laravel mediates Practice Exam persistence."
        }

    @classmethod
    def send_daily_plan(
        cls,
        plan_data: Dict[str, Any],
        backend_url: Optional[str] = None,
        token: Optional[str] = None
    ) -> Dict[str, Any]:
        logger.info("[BackendDispatcher] send_daily_plan callback bypassed (Laravel-mediated architecture active).")
        return {
            "success": True,
            "decommissioned": True,
            "message": "FastAPI to Laravel callback decommissioned. Laravel mediates Daily Plan persistence."
        }
