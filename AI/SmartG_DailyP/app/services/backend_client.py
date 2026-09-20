import os
import requests
import logging
from typing import Dict, Any, Optional

logger = logging.getLogger(__name__)

BACKEND_API_BASE = os.getenv("BACKEND_API_URL", "http://127.0.0.1:8000/api").rstrip("/")
BACKEND_AI_TOKEN = os.getenv("BACKEND_AI_TOKEN", "")


class BackendDispatcher:
    """
    Dispatches AI-generated practice exams and daily study plans to the Laravel Backend.
    """

    @classmethod
    def _headers(cls, token: Optional[str] = None) -> Dict[str, str]:
        auth_token = token or os.getenv("BACKEND_AI_TOKEN", BACKEND_AI_TOKEN)
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/json"
        }
        if auth_token:
            headers["Authorization"] = f"Bearer {auth_token}"
        return headers

    @classmethod
    def send_practice_exam(
        cls,
        exam_data: Dict[str, Any],
        backend_url: Optional[str] = None,
        token: Optional[str] = None
    ) -> Dict[str, Any]:
        """
        Sends generated practice exam questions to Laravel Backend: POST /api/ai/practice-exams
        """
        base_url = (backend_url or os.getenv("BACKEND_API_URL", BACKEND_API_BASE)).rstrip("/")
        url = f"{base_url}/ai/practice-exams"

        try:
            logger.info("Dispatching practice exam to %s...", url)
            res = requests.post(url, json=exam_data, headers=cls._headers(token), timeout=15)
            if res.status_code in (200, 201):
                logger.info("Successfully synced practice exam to backend: status %s", res.status_code)
                return res.json()
            else:
                logger.warning("Backend returned non-200 for practice exam: %s %s", res.status_code, res.text)
                return {
                    "success": False,
                    "status_code": res.status_code,
                    "error": res.text
                }
        except requests.RequestException as e:
            logger.error("Failed to dispatch practice exam to backend: %s", e)
            return {"success": False, "error": str(e)}

    @classmethod
    def send_daily_plan(
        cls,
        plan_data: Dict[str, Any],
        backend_url: Optional[str] = None,
        token: Optional[str] = None
    ) -> Dict[str, Any]:
        """
        Sends generated daily plan and practice sets to Laravel Backend: POST /api/ai/daily-plans
        """
        base_url = (backend_url or os.getenv("BACKEND_API_URL", BACKEND_API_BASE)).rstrip("/")
        url = f"{base_url}/ai/daily-plans"

        try:
            logger.info("Dispatching daily plan to %s...", url)
            res = requests.post(url, json=plan_data, headers=cls._headers(token), timeout=15)
            if res.status_code in (200, 201):
                logger.info("Successfully synced daily plan to backend: status %s", res.status_code)
                return res.json()
            else:
                logger.warning("Backend returned non-200 for daily plan: %s %s", res.status_code, res.text)
                return {
                    "success": False,
                    "status_code": res.status_code,
                    "error": res.text
                }
        except requests.RequestException as e:
            logger.error("Failed to dispatch daily plan to backend: %s", e)
            return {"success": False, "error": str(e)}
