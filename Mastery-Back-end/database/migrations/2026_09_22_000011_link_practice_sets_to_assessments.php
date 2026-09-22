<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assessment a practice set is sat as.
 *
 * Practice is now delivered through the exam player rather than a separate
 * practice screen, so each set has an assessment of its own carrying exactly
 * its questions. These columns are how the Smart Group panel and the daily plan
 * hand the student a link to it; nullable, because a set generated before this
 * — or one the AI returned empty — has no paper to point at.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('smart_group_practice_exams', 'assessment_id')) {
            Schema::table('smart_group_practice_exams', function (Blueprint $table) {
                $table->foreignUuid('assessment_id')
                    ->nullable()
                    ->after('group_id')
                    ->constrained('assessments')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('daily_plan_items', 'practice_assessment_id')) {
            Schema::table('daily_plan_items', function (Blueprint $table) {
                $table->foreignUuid('practice_assessment_id')
                    ->nullable()
                    ->constrained('assessments')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('daily_plan_items', 'practice_assessment_id')) {
            Schema::table('daily_plan_items', function (Blueprint $table) {
                $table->dropConstrainedForeignId('practice_assessment_id');
            });
        }

        if (Schema::hasColumn('smart_group_practice_exams', 'assessment_id')) {
            Schema::table('smart_group_practice_exams', function (Blueprint $table) {
                $table->dropConstrainedForeignId('assessment_id');
            });
        }
    }
};
