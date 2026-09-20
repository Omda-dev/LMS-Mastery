<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the planner's reasoning instead of discarding it.
 *
 * The AI service returns eighteen fields and the backend read one of them.
 * Three of the rest are what turn a list of durations into a plan a student
 * can follow: why each item is there, why the day is shaped the way it is,
 * and how the time was divided between priorities.
 *
 * Stored on the plan and its items rather than recomputed, because the
 * reasoning belongs to the run that produced it — regenerating tomorrow gives
 * different reasons, and the ones shown must be the ones that built this plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_plan_items', function (Blueprint $table) {
            if (! Schema::hasColumn('daily_plan_items', 'notes')) {
                $table->text('notes')->nullable()->after('title');
            }
        });

        Schema::table('daily_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('daily_plans', 'ai_rationale')) {
                $table->text('ai_rationale')->nullable()->after('total_minutes');
            }
            if (! Schema::hasColumn('daily_plans', 'priority_budgets')) {
                $table->json('priority_budgets')->nullable()->after('ai_rationale');
            }
        });
    }

    public function down(): void
    {
        Schema::table('daily_plan_items', function (Blueprint $table) {
            if (Schema::hasColumn('daily_plan_items', 'notes')) {
                $table->dropColumn('notes');
            }
        });

        Schema::table('daily_plans', function (Blueprint $table) {
            foreach (['priority_budgets', 'ai_rationale'] as $column) {
                if (Schema::hasColumn('daily_plans', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
