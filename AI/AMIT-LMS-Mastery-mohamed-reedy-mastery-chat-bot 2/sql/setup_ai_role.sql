-- =============================================================================
-- Mastery RAG Platform — PostgreSQL Role & Access Control Setup
-- =============================================================================
-- This script creates a dedicated PostgreSQL role `mastery_ai_user` for the AI
-- chatbot service and grants permissions strictly and exclusively to the 7
-- authorized AI tables + match_documents vector search function.
-- =============================================================================

-- 1. Create the dedicated AI service database user if it does not already exist
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = 'mastery_ai_user') THEN
        CREATE ROLE mastery_ai_user WITH LOGIN PASSWORD 'ai_password_123';
    END IF;
END
$$;

-- 2. Revoke default schema privileges from mastery_ai_user
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM mastery_ai_user;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM mastery_ai_user;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM mastery_ai_user;

-- 3. Grant schema usage and database connection
GRANT CONNECT ON DATABASE mastery TO mastery_ai_user;
GRANT USAGE ON SCHEMA public TO mastery_ai_user;

-- 4. Grant full DML (SELECT, INSERT, UPDATE, DELETE) ONLY on the 7 authorized AI tables
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE documents TO mastery_ai_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE chat_logs TO mastery_ai_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE break_logs TO mastery_ai_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE chat_messages TO mastery_ai_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE sessions_chatbot TO mastery_ai_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE modules TO mastery_ai_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE student_progress TO mastery_ai_user;

-- 5. Grant EXECUTE privilege on the pgvector similarity search function
GRANT EXECUTE ON FUNCTION match_documents TO mastery_ai_user;
