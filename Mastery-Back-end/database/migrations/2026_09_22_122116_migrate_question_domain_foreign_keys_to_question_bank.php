<?php

use App\Models\Question;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staged Question-domain migration, step 3: repoint every Question-domain
 * foreign key from `questions(id)` to `question_bank(id)`.
 *
 * Verified directly against pg_constraint before writing this migration —
 * exactly five FKs reference questions(id), no more:
 *   question_versions.question_id          ON DELETE CASCADE
 *   question_reviews.question_id           ON DELETE CASCADE
 *   question_exposures.question_id         ON DELETE CASCADE
 *   assessment_form_questions.question_id  ON DELETE RESTRICT
 *   item_exposures.question_id             ON DELETE RESTRICT
 * All five question_id columns are `uuid NOT NULL`.
 *
 * Column type change (uuid -> text) is NOT optional: empirically verified
 * (a real ALTER TABLE ... ADD CONSTRAINT attempt) that PostgreSQL refuses a
 * foreign key between a uuid column and question_bank.id (text) with
 * "incompatible types: uuid and text" — there is no implicit cast Postgres
 * will accept for a FK. `question_id::text` preserves the exact canonical
 * UUID string representation (lowercase, hyphenated) — nothing about the
 * identifier's textual value changes, only its declared column type.
 *
 * Data bridge (required — also verified empirically: re-adding the FK
 * without it fails immediately with "Key (question_id)=(...) is not
 * present in table question_bank", since none of the 158 questions.id
 * values these five tables currently reference exist in question_bank
 * yet). For every DISTINCT question_id referenced by any of the five
 * tables, this migration copies the matching `questions` row into
 * `question_bank`, preserving the exact same id (never inventing a new
 * one), using the identical column mapping already established for the
 * Question model (see app/Models/Question.php: content -> question_text,
 * correct_answer -> correct_answer, mark/default_points handling, and the
 * same normalizeAnswerKey()-based derivation of the NOT NULL `answer`
 * column). This is the MINIMAL bridge — only the 158 referenced rows are
 * copied, not all 185 questions rows. Each bridged row is tagged
 * source_references = {"bridged_from": "questions"} so down() can remove
 * precisely these rows and nothing else (never touching a genuine
 * AI-native question_bank row).
 *
 * Snapshots are untouched: assessment_form_questions.question_snapshot
 * remains exactly as it is — this migration only ever touches the
 * relational question_id column, never the snapshot JSON. Grading reads
 * the snapshot, not a live Question join, so grading behavior is
 * unaffected (verified against DeterministicAssemblyService/GradingService
 * in the prior audit of this codebase).
 */
return new class extends Migration
{
    /** @var array<int, array{table: string, constraint: string, onDelete: string}> */
    private const FK_SPECS = [
        ['table' => 'question_versions', 'constraint' => 'question_versions_question_id_foreign', 'onDelete' => 'CASCADE'],
        ['table' => 'question_reviews', 'constraint' => 'question_reviews_question_id_foreign', 'onDelete' => 'CASCADE'],
        ['table' => 'question_exposures', 'constraint' => 'question_exposures_question_id_foreign', 'onDelete' => 'CASCADE'],
        ['table' => 'assessment_form_questions', 'constraint' => 'assessment_form_questions_question_id_foreign', 'onDelete' => 'RESTRICT'],
        ['table' => 'item_exposures', 'constraint' => 'item_exposures_question_id_foreign', 'onDelete' => 'RESTRICT'],
    ];

    private const BRIDGE_MARKER = '{"bridged_from": "questions"}';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::FK_SPECS as $spec) {
            if (! Schema::hasTable($spec['table'])) {
                return;
            }
        }

        DB::transaction(function (): void {
            $this->bridgeReferencedQuestions();

            foreach (self::FK_SPECS as $spec) {
                DB::statement("ALTER TABLE {$spec['table']} DROP CONSTRAINT IF EXISTS {$spec['constraint']}");
                DB::statement("ALTER TABLE {$spec['table']} ALTER COLUMN question_id TYPE text USING question_id::text");
                DB::statement(
                    "ALTER TABLE {$spec['table']} ADD CONSTRAINT {$spec['constraint']} "
                    ."FOREIGN KEY (question_id) REFERENCES question_bank(id) ON DELETE {$spec['onDelete']}"
                );
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            foreach (self::FK_SPECS as $spec) {
                if (! Schema::hasTable($spec['table'])) {
                    continue;
                }

                DB::statement("ALTER TABLE {$spec['table']} DROP CONSTRAINT IF EXISTS {$spec['constraint']}");
                // Reverts the exact same UUID string representation — every
                // value here either originated as questions.id (a real
                // uuid) or was generated by HasUuids (always a valid UUID
                // string) — so the reverse cast is always well-defined,
                // unless forward progress after this migration created a
                // dependent row whose question_id has no match left in
                // `questions` at all, in which case this cast (or the FK
                // re-add below) fails loudly rather than silently
                // corrupting data — the expected, inherent limit of
                // reverting a staged migration after forward writes.
                DB::statement("ALTER TABLE {$spec['table']} ALTER COLUMN question_id TYPE uuid USING question_id::uuid");
                DB::statement(
                    "ALTER TABLE {$spec['table']} ADD CONSTRAINT {$spec['constraint']} "
                    ."FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE {$spec['onDelete']}"
                );
            }

            if (Schema::hasTable('question_bank')) {
                DB::table('question_bank')
                    ->where('source_references', self::BRIDGE_MARKER)
                    ->delete();
            }
        });
    }

    /**
     * Copies exactly the `questions` rows referenced by the five
     * Question-domain FK tables into `question_bank`, preserving their id.
     * Idempotent-safe: rows already present (e.g. this migration re-run
     * after a partial failure) are skipped via updateOrInsert-style
     * existence check, never duplicated.
     */
    private function bridgeReferencedQuestions(): void
    {
        $referencedIds = DB::table('assessment_form_questions')->select('question_id')
            ->union(DB::table('item_exposures')->select('question_id'))
            ->union(DB::table('question_exposures')->select('question_id'))
            ->union(DB::table('question_reviews')->select('question_id'))
            ->union(DB::table('question_versions')->select('question_id'))
            ->pluck('question_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        if ($referencedIds->isEmpty()) {
            return;
        }

        $alreadyBridged = DB::table('question_bank')
            ->whereIn('id', $referencedIds)
            ->pluck('id')
            ->all();

        $toBridge = $referencedIds->diff($alreadyBridged)->values();
        if ($toBridge->isEmpty()) {
            return;
        }

        $now = now();

        foreach ($toBridge->chunk(100) as $chunk) {
            $legacyRows = DB::table('questions')->whereIn('id', $chunk->all())->get();

            $bridgeRows = $legacyRows->map(function ($q) use ($now) {
                $correctAnswer = $q->correct_answer ? json_decode($q->correct_answer, true) : null;
                $flat = $correctAnswer !== null ? Question::normalizeAnswerKey($correctAnswer) : [];
                $answer = $flat !== []
                    ? implode('; ', $flat)
                    : ($correctAnswer !== null ? (json_encode($correctAnswer) ?: '') : '');
                $answer = $answer !== '' ? $answer : '(no answer recorded)';

                $markInt = max(1, (int) round((float) $q->mark));

                return [
                    'id' => $q->id,
                    'question_text' => $q->content ?? '',
                    'answer' => $answer,
                    'difficulty' => $q->difficulty ?? 'easy',
                    'type' => $q->type ?? 'open_response',
                    'mark' => $markInt,
                    'status' => $q->status ?? 'draft',
                    'options' => $q->options,
                    'correct_answer' => $q->correct_answer,
                    'explanation' => $q->explanation,
                    'created_by' => $q->created_by !== null ? (string) $q->created_by : null,
                    'topic_id' => $q->topic_id !== null ? (string) $q->topic_id : null,
                    'brief_id' => $q->brief_id !== null ? (string) $q->brief_id : null,
                    'source' => $q->source,
                    'default_points' => $q->default_points,
                    'language' => $q->language,
                    'generation_brief' => $q->generation_brief,
                    'reviewed_by' => $q->reviewed_by !== null ? (string) $q->reviewed_by : null,
                    'reviewed_at' => $q->reviewed_at,
                    'rejection_reason' => $q->rejection_reason,
                    'source_references' => self::BRIDGE_MARKER,
                    'created_at' => $q->created_at ?? $now,
                    'updated_at' => $q->updated_at ?? $now,
                ];
            })->all();

            if ($bridgeRows !== []) {
                DB::table('question_bank')->insert($bridgeRows);
            }
        }
    }
};
