<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks-architecture fix (Option C — approved): the AI allocate-marks
     * result is stored at the ASSESSMENT BLUEPRINT level, one row per
     * assessment — never on `questions` (a bank-wide, cross-assessment
     * table) and never per topic row (assessment_blueprint_rows lost its
     * only weighting concept, `weight_percentage`, in
     * 2026_09_11_000002_drop_topic_weight_and_personalization_columns.php;
     * resurrecting an analogous per-row concept here would reintroduce
     * exactly what that migration deliberately removed).
     *
     * Each column is the ordered list of integers the AI's
     * POST /api/question-bank/allocate-marks returned for that difficulty
     * bucket (e.g. `hard_mark_allocations = [3,3,2]`) — never a single
     * scalar, since the real allocator can and does return different marks
     * for different questions within the same difficulty (confirmed by
     * tracing AI/QB's allocate_integer_marks() directly). `json`, matching
     * the existing array-shaped `session_ids` column already added to the
     * sibling `assessment_blueprint_rows` table.
     *
     * All three are nullable: a blueprint with none of these set (every
     * blueprint saved before this migration, and any future one where the
     * AI allocator was unreachable) falls back to today's behaviour
     * unchanged — see DeterministicAssemblyService.
     */
    public function up(): void
    {
        Schema::table('assessment_blueprints', function (Blueprint $table) {
            $table->json('easy_mark_allocations')->nullable();
            $table->json('medium_mark_allocations')->nullable();
            $table->json('hard_mark_allocations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assessment_blueprints', function (Blueprint $table) {
            $table->dropColumn(['easy_mark_allocations', 'medium_mark_allocations', 'hard_mark_allocations']);
        });
    }
};
