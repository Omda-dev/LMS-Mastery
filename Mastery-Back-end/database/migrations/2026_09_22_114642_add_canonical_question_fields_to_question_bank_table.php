<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Architectural decision: `question_bank` is to become the canonical table
 * for the Question domain, replacing Laravel's `questions` table. This
 * migration makes `question_bank`'s SCHEMA capable of representing every
 * field the Laravel Question domain needs, and resolves the two value-
 * vocabulary conflicts identified while doing so.
 *
 * It does NOT touch `AI/`, does NOT touch `questions`, does NOT move any
 * data, and does NOT change any model/controller/service behavior — every
 * new column is nullable (or defaulted), and the difficulty CHECK constraint
 * is only ever WIDENED (values it already accepted remain accepted). The
 * table the AI service reads/writes is unaffected: every row it can write
 * today, it can still write after this migration.
 *
 * Mapping decisions (questions column -> question_bank column):
 *   created_by       -> REUSE created_by (already TEXT — same actor-id
 *                        convention this table already established for
 *                        created_by/approved_by; see the table's own
 *                        creation migration, 2026_09_10_000001, for why
 *                        TEXT was chosen over a typed FK)
 *   content           -> REUSE question_text
 *   options            -> REUSE options (JSONB; already a plain string list,
 *                        same shape QuestionBankQuestionMapper writes)
 *   status             -> REUSE status. No CHECK constraint restricts its
 *                        values (verified via pg_constraint), so every
 *                        QuestionStatus value (draft, in_review, approved,
 *                        rejected, archived, retired — 'review'/'practice'
 *                        are legacy/unused, see QuestionStatus.php) is
 *                        stored VERBATIM, with no translation. This is an
 *                        identity mapping — no schema change needed or made.
 *   type               -> REUSE type (+ the already-live `subtype` column —
 *                        not declared in the table's own creation migration,
 *                        discovered live; see the previous audit). No CHECK
 *                        constraint restricts `type` either, so it already
 *                        accepts BOTH vocabularies without a schema change:
 *                        the AI service's own generation vocabulary (mcq /
 *                        essay / coding / true_false + a separate `subtype`
 *                        of numeric / short_answer / open_response / code)
 *                        AND Laravel's canonical QuestionType vocabulary
 *                        (single_choice, multiple_response, true_false,
 *                        numeric, short_answer, open_response, code) can
 *                        both be written to the same TEXT column. Today the
 *                        translation between the two happens at the
 *                        application layer (QuestionBankQuestionMapper::
 *                        mapTypeAndAnswer()); which vocabulary Laravel
 *                        itself WRITES once it owns this table directly is a
 *                        controller/service-layer decision for a later step
 *                        (explicitly out of scope here), not a schema gap —
 *                        no new column was added for this.
 *   difficulty         -> REUSE difficulty column. RESOLVED (see below): the
 *                        CHECK constraint is widened, not replaced.
 *   mark               -> REUSE mark for the existing AI-native integer
 *                        concept. RESOLVED (see below): default_points is
 *                        the canonical decimal field; mark is left exactly
 *                        as-is.
 *   explanation        -> REUSE explanation
 *   rubric              -> REUSE rubric (JSONB) for the code-question rubric
 *                        concept already stored inside questions.correct_answer
 *   coding_config       -> REUSE coding_config (JSONB)
 *   topic_id            -> NEW (no equivalent exists; module_id/session_id
 *                        are a different, AI-native curriculum grouping,
 *                        not Laravel's topic taxonomy)
 *   brief_id            -> NEW (no equivalent exists)
 *   correct_answer       -> NEW, JSONB (questions.correct_answer is a
 *                        structured, per-type object — {correct: ...},
 *                        {model_answer: ...}, or the compound code shape
 *                        {starter_code, rubric, coding_config,
 *                        reference_solution}; question_bank.answer is a
 *                        single NOT NULL TEXT column and cannot represent
 *                        this without a lossy flattening, so this is an
 *                        additive column, not a reuse of `answer`)
 *   source              -> NEW (question_bank has no human/AI origin
 *                        concept at all — every row today is AI-generated
 *                        by construction; once canonical it must also
 *                        represent human-authored rows)
 *   default_points       -> NEW, NUMERIC(6,2) — see mark precision decision below.
 *   language             -> NEW
 *   generation_brief      -> NEW (distinct from brief_id — a free-text
 *                        label, e.g. "AI Question Bank · module X · session
 *                        Y", not a foreign key)
 *   reviewed_by/reviewed_at -> NEW, NOT a reuse of approved_by/approved_at:
 *                        Laravel's reviewed_by/reviewed_at are written on
 *                        approve, reject, AND archive — approved_by's name
 *                        would be semantically wrong to populate on a
 *                        rejection, so a same-named pair is added instead of
 *                        overloading the narrower existing pair
 *   rejection_reason      -> NEW
 *
 * RESOLVED conflicts:
 *
 *   1. Difficulty vocabulary. question_bank.difficulty had
 *      CHECK (difficulty IN ('easy','normal','hard')); Laravel's
 *      QuestionDifficulty enum uses 'easy','medium','hard'. Decision: WIDEN
 *      the constraint to CHECK (difficulty IN ('easy','medium','normal','hard')).
 *      'normal' is kept (not renamed/removed) because the AI service writes
 *      it directly when generating questions (AI/QB's own difficulty
 *      vocabulary) — removing it would break every future AI-service write,
 *      which the task explicitly forbids ("do not destroy schema required
 *      by the AI service"). 'medium' is added as the value Laravel itself
 *      writes/expects. Canonical, Laravel-facing value going forward:
 *      'medium'. 'normal' remains a permanently valid synonym written by the
 *      AI service; reconciling/normalizing existing 'normal' rows to
 *      'medium' (or teaching Laravel-side read code to treat them as
 *      equivalent) is an application-layer concern for the controller/
 *      service migration step, not this schema step.
 *
 *   2. Mark precision. question_bank.mark is INTEGER NOT NULL DEFAULT 1
 *      CHECK (mark >= 1) — a column the AI service both writes (generation)
 *      and reads (its own listing/allocation endpoints). Laravel's
 *      mark/default_points are decimal and can be fractional (grading
 *      allows half-integer marks; see GradeWithRubric/quantize_grade).
 *      Decision: do NOT widen `mark`'s type. Even though INTEGER -> NUMERIC
 *      is a lossless Postgres cast, the AI service's own code reads this
 *      column back and may assume an integer Python type; changing it is a
 *      genuine schema change to a column "required by the AI service" and
 *      is therefore out of bounds for this task. `default_points`
 *      (NUMERIC(6,2), already added) is the canonical, full-precision field
 *      Laravel will read/write for marks once it owns this table directly.
 *      `mark` (INTEGER) remains exactly as the AI service already uses it.
 */
return new class extends Migration
{
    private const DIFFICULTY_CONSTRAINT = 'question_bank_difficulty_check';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            // Same as the table's own creation migration: this integration,
            // and therefore this table, is PostgreSQL-only.
            return;
        }

        if (! Schema::hasTable('question_bank')) {
            // Defensive only — the creation migration (2026_09_10_000001)
            // always runs first and creates this table on pgsql. If it is
            // somehow absent, there is nothing for this migration to extend.
            return;
        }

        Schema::table('question_bank', function (Blueprint $table) {
            if (! Schema::hasColumn('question_bank', 'topic_id')) {
                $table->text('topic_id')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'brief_id')) {
                $table->text('brief_id')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'correct_answer')) {
                $table->jsonb('correct_answer')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'source')) {
                $table->text('source')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'default_points')) {
                $table->decimal('default_points', 6, 2)->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'language')) {
                $table->string('language', 10)->nullable()->default('en');
            }
            if (! Schema::hasColumn('question_bank', 'generation_brief')) {
                $table->text('generation_brief')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'reviewed_by')) {
                $table->text('reviewed_by')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'reviewed_at')) {
                $table->timestampTz('reviewed_at')->nullable();
            }
            if (! Schema::hasColumn('question_bank', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable();
            }
        });

        // Widen (never narrow) the difficulty CHECK: every value it already
        // accepted ('easy', 'normal', 'hard' — the AI service's own writes)
        // stays accepted; 'medium' (Laravel's own canonical value) is added.
        DB::statement('ALTER TABLE question_bank DROP CONSTRAINT IF EXISTS '.self::DIFFICULTY_CONSTRAINT);
        DB::statement(
            'ALTER TABLE question_bank ADD CONSTRAINT '.self::DIFFICULTY_CONSTRAINT.' '
            ."CHECK (difficulty IN ('easy', 'medium', 'normal', 'hard'))"
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('question_bank')) {
            return;
        }

        // Restore the original, narrower constraint first. If any row was
        // written with difficulty = 'medium' in the meantime, this will
        // correctly fail rather than silently dropping data-integrity
        // coverage — the same behavior a hand-run rollback should have.
        DB::statement('ALTER TABLE question_bank DROP CONSTRAINT IF EXISTS '.self::DIFFICULTY_CONSTRAINT);
        DB::statement(
            'ALTER TABLE question_bank ADD CONSTRAINT '.self::DIFFICULTY_CONSTRAINT.' '
            ."CHECK (difficulty IN ('easy', 'normal', 'hard'))"
        );

        Schema::table('question_bank', function (Blueprint $table) {
            $columns = array_filter([
                'topic_id', 'brief_id', 'correct_answer', 'source', 'default_points',
                'language', 'generation_brief', 'reviewed_by', 'reviewed_at', 'rejection_reason',
            ], fn (string $column) => Schema::hasColumn('question_bank', $column));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
