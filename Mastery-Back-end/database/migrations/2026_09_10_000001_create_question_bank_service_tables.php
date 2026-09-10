<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Question Bank AI service — compatibility tables.
 *
 * The external AI Question Bank service (AI/AMIT-LMS-Mastery-Ai-Mastery-question-bank,
 * treated as READ-ONLY) creates these tables itself on its first DB connection via
 * app/services/postgres_service.py::ensure_postgres_tables_exist(). We recreate the
 * three tables our V1 integration actually touches so Laravel feature tests
 * (RefreshDatabase) and `php artisan migrate:fresh` leave a schema the service can
 * use without being restarted.
 *
 * Column types mirror the service's *runtime* DDL exactly (no type/status CHECK,
 * no inline embedding column, and — verified below — TEXT actor-id columns).
 *
 * Actor id columns (created_by / approved_by / performed_by) are TEXT:
 *   Verified 2026-09-10 against PostgreSQL 17.11 + psycopg 3.3.5 (the service's
 *   stack) that the service's exact insert path — cur.execute('INSERT ... (%s) ...',
 *   (instructor.id,)) with instructor.id being our BIGINT users.id as a Python int —
 *   stores fine in a TEXT column as its decimal string ('5'). Laravel's Phase 2
 *   import casts numeric strings back to users.id. TEXT also stays forward-
 *   compatible with V2 Coding, whose generator writes the string
 *   'AI_CODING_GENERATOR' (which would fail against BIGINT).
 *
 * NOT created here (outside V1 scope; the unchanged service creates them itself):
 *   exams, exam_questions, coding_topic_cache.
 */
return new class extends Migration
{
    /**
     * Marker written as a table comment when THIS migration creates a table, so
     * down() only ever drops tables it actually created (not ones the service
     * already owned when this migration first ran).
     */
    private const OWNER_TAG = 'qb-service-compat:2026_09_10_000001';

    /** children first — they carry FKs to question_bank */
    private const TABLES = ['question_bank_embeddings', 'question_audits', 'question_bank'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            // The QB service integration is PostgreSQL-only.
            return;
        }

        // gen_random_uuid() default parity with the service DDL. Idempotent; the
        // documents migration already ensures this extension.
        DB::statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');

        $this->createIfAbsent('question_bank', <<<'SQL'
            CREATE TABLE public.question_bank (
                id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::text,
                parent_question_id TEXT REFERENCES public.question_bank(id) ON DELETE SET NULL,
                question_text TEXT NOT NULL,
                answer TEXT NOT NULL,
                difficulty TEXT NOT NULL CHECK (difficulty IN ('easy', 'normal', 'hard')),
                type TEXT NOT NULL,
                mark INTEGER NOT NULL DEFAULT 1 CHECK (mark >= 1),
                module_id TEXT,
                session_id TEXT,
                status TEXT NOT NULL DEFAULT 'draft',
                options JSONB,
                explanation TEXT,
                rubric JSONB,
                coding_config JSONB,
                source_references JSONB,
                created_by TEXT,
                approved_by TEXT,
                approved_at TIMESTAMPTZ,
                created_at TIMESTAMPTZ DEFAULT NOW(),
                updated_at TIMESTAMPTZ DEFAULT NOW()
            )
        SQL);

        DB::statement(
            'CREATE INDEX IF NOT EXISTS idx_question_bank_lookup '
            .'ON public.question_bank (module_id, session_id, status, difficulty, type)'
        );

        $this->createIfAbsent('question_audits', <<<'SQL'
            CREATE TABLE public.question_audits (
                id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::text,
                question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
                action TEXT NOT NULL,
                llm_model TEXT DEFAULT 'openai/gpt-oss-120b (Groq)',
                prompt_context TEXT,
                source_document_ids JSONB DEFAULT '[]'::jsonb,
                performed_by TEXT,
                "timestamp" TIMESTAMPTZ DEFAULT NOW()
            )
        SQL);

        DB::statement(
            'CREATE INDEX IF NOT EXISTS idx_question_audits_qid '
            .'ON public.question_audits (question_id)'
        );

        $this->createEmbeddingsTableIfAbsent();
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if ($this->tableComment($table) !== self::OWNER_TAG) {
                // The service already owned this table when up() ran (up() was a
                // no-op for it). Leave it untouched.
                continue;
            }

            if ($table === 'question_bank') {
                // The running service adds `exam_questions.question_id ->
                // question_bank(id)` after this migration. Drop that single known
                // constraint (and any other external FK to our table) precisely,
                // instead of a blanket DROP TABLE ... CASCADE. No external table
                // or data is removed — only the FK constraint on it.
                $this->dropExternalForeignKeysReferencing('question_bank');
            }

            DB::statement("DROP TABLE IF EXISTS public.\"{$table}\"");
        }
    }

    private function createIfAbsent(string $table, string $createSql): void
    {
        if (Schema::hasTable($table)) {
            return;
        }

        DB::statement($createSql);
        DB::statement("COMMENT ON TABLE public.\"{$table}\" IS '".self::OWNER_TAG."'");
    }

    private function createEmbeddingsTableIfAbsent(): void
    {
        if (Schema::hasTable('question_bank_embeddings')) {
            return;
        }

        $hasVector = $this->vectorExtensionIsAvailable();

        if ($hasVector) {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        }

        // Matches the service's has_vector / else branches.
        $embeddingColumn = $hasVector ? 'embedding vector(1024) NOT NULL' : 'embedding JSONB NOT NULL';

        DB::statement(<<<SQL
            CREATE TABLE public.question_bank_embeddings (
                id TEXT PRIMARY KEY DEFAULT gen_random_uuid()::text,
                question_id TEXT NOT NULL REFERENCES public.question_bank(id) ON DELETE CASCADE,
                {$embeddingColumn},
                created_at TIMESTAMPTZ DEFAULT NOW(),
                UNIQUE (question_id)
            )
        SQL);

        DB::statement("COMMENT ON TABLE public.question_bank_embeddings IS '".self::OWNER_TAG."'");

        if ($hasVector) {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS idx_qb_embeddings_hnsw '
                .'ON public.question_bank_embeddings USING hnsw (embedding vector_cosine_ops)'
            );
        }
    }

    private function tableComment(string $table): ?string
    {
        $row = DB::selectOne(
            "SELECT obj_description(?::regclass, 'pg_class') AS comment",
            ["public.{$table}"]
        );

        return $row->comment ?? null;
    }

    private function dropExternalForeignKeysReferencing(string $table): void
    {
        $constraints = DB::select(<<<'SQL'
            SELECT con.conrelid::regclass::text AS child_table, con.conname AS constraint_name
            FROM pg_constraint con
            WHERE con.contype = 'f'
              AND con.confrelid = ?::regclass
              AND con.conrelid <> ?::regclass
        SQL, ["public.{$table}", "public.{$table}"]);

        foreach ($constraints as $c) {
            DB::statement(
                "ALTER TABLE {$c->child_table} DROP CONSTRAINT IF EXISTS \"{$c->constraint_name}\""
            );
        }
    }

    private function vectorExtensionIsAvailable(): bool
    {
        $row = DB::selectOne(
            "SELECT EXISTS (SELECT 1 FROM pg_available_extensions WHERE name = 'vector') AS available"
        );

        return (bool) ($row->available ?? false);
    }
};
