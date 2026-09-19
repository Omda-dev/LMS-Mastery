<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Performance investigation (bank/readiness confirmed bottleneck): the
 * existing questions indexes — (topic_id,status), (difficulty,status),
 * (source,status) — all lead with a different column, so
 * GET /api/bank/readiness's `where('status', 'approved')` scan (no other
 * filter) cannot use any of them as a leading-column index scan. Adding a
 * status-leading composite that also covers the GROUP BY columns
 * (topic_id, difficulty, type) lets Postgres satisfy that filter AND the
 * readiness aggregation as a single index-only scan instead of a full
 * table scan, without touching the three existing indexes (still needed
 * by their own topic/difficulty/source-scoped queries elsewhere).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('questions') && ! $this->hasIndex('questions', 'questions_status_topic_difficulty_type_idx')) {
            Schema::table('questions', function (Blueprint $table) {
                $table->index(['status', 'topic_id', 'difficulty', 'type'], 'questions_status_topic_difficulty_type_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('questions')) {
            Schema::table('questions', function (Blueprint $table) {
                $table->dropIndexIfExists('questions_status_topic_difficulty_type_idx');
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        try {
            $indexes = DB::select(
                'SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname = ?',
                [$table, $indexName]
            );

            return count($indexes) > 0;
        } catch (\Throwable) {
            return false;
        }
    }
};
