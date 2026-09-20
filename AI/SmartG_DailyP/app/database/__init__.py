"""Database module for SmartG_DailyP."""
from app.database.connection import get_db_connection, execute_query, is_db_available

__all__ = ["get_db_connection", "execute_query", "is_db_available"]
