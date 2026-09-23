<?php

use App\Models\Question;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migrate the two remaining practice pivot tables to reference `question_bank(id)`
 * instead of the legacy `questions(id)`:
 *   - smart_group_practice_exam_questions.question_id
 *   - daily_plan_practice_questions.question_id
 *
 * This completes the Question-domain canonicalization started in
 * 2026_09_22_122116_migrate_question_domain_foreign_keys_to_question_bank.
 */
return new class extends Migration
{
    private const FK_SPECS = [
        [
            'table' => 'smart_group_practice_exam_questions',
            'constraint' => 'smart_group_practice_exam_questions_question_id_foreign',
            'onDelete' => 'CASCADE',
        ],
        [
            'table' => 'daily_plan_practice_questions',
            'constraint' => 'daily_plan_practice_questions_question_id_foreign',
            'onDelete' => 'CASCADE',
        ],
    ];

    private const BRIDGE_MARKER = '{"bridged_from": "questions_practice_pivots"}';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            // 1. Bridge any questions still referenced in legacy tables
            $this->bridgeReferencedQuestions();

            // 2. Drop legacy FKs, alter column type to text, and re-add FK pointing to question_bank
            foreach (self::FK_SPECS as $spec) {
                if (! Schema::hasTable($spec['table'])) {
                    continue;
                }

                // Remove any orphaned pivot rows whose question_id does not exist in question_bank
                if (Schema::hasTable('question_bank')) {
                    DB::statement("
                        DELETE FROM {$spec['table']}
                        WHERE question_id::text NOT IN (SELECT id FROM question_bank)
                    ");
                }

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

                if (Schema::hasTable('questions')) {
                    // Revert to uuid and point back to questions if table exists
                    DB::statement("ALTER TABLE {$spec['table']} ALTER COLUMN question_id TYPE uuid USING question_id::uuid");
                    DB::statement(
                        "ALTER TABLE {$spec['table']} ADD CONSTRAINT {$spec['constraint']} "
                        ."FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE {$spec['onDelete']}"
                    );
                }
            }

            if (Schema::hasTable('question_bank')) {
                DB::table('question_bank')
                    ->where('source_references', self::BRIDGE_MARKER)
                    ->delete();
            }
        });
    }

    private function bridgeReferencedQuestions(): void
    {
        if (! Schema::hasTable('questions') || ! Schema::hasTable('question_bank')) {
            return;
        }

        $queries = [];
        if (Schema::hasTable('smart_group_practice_exam_questions')) {
            $queries[] = DB::table('smart_group_practice_exam_questions')->select('question_id');
        }
        if (Schema::hasTable('daily_plan_practice_questions')) {
            $queries[] = DB::table('daily_plan_practice_questions')->select('question_id');
        }

        if (empty($queries)) {
            return;
        }

        $base = array_shift($queries);
        foreach ($queries as $q) {
            $base->union($q);
        }

        $referencedIds = $base->pluck('question_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        if ($referencedIds->isEmpty()) {
            return;
        }

        $alreadyInBank = DB::table('question_bank')
            ->whereIn('id', $referencedIds)
            ->pluck('id')
            ->all();

        $toBridge = $referencedIds->diff($alreadyInBank)->values();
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

                $markInt = max(1, (int) round((float) ($q->mark ?? 1)));

                return [
                    'id' => (string) $q->id,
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
