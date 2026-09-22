<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives a daily plan the practice questions the AI generated for it.
 *
 * AiDailyPlanController already imports `priority_practice_sets`, but stores
 * the questions loose in the bank with no link back to the plan they were made
 * for. They then sit at status=draft, which the practice player excludes, so a
 * student never sees a question generated for their own day.
 *
 * Status cannot be widened to reach them: `draft + ai` is also what the
 * Question Bank writes for a generated question awaiting its author's
 * acceptance, and those must not reach a student. Assignment to the student's
 * own plan is the thing that authorises showing one, so it is recorded here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_plan_practice_questions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(\Illuminate\Support\Facades\DB::raw('gen_random_uuid()'));

            $table->foreignUuid('plan_id')
                ->constrained('daily_plans')
                ->cascadeOnDelete();

            $table->foreignUuid('question_id')
                ->constrained('questions')
                ->cascadeOnDelete();

            // Which priority tier the AI generated this set for, kept so the
            // set can be shown in the order the planner intended.
            $table->unsignedInteger('priority')->nullable();
            $table->unsignedInteger('position')->default(0);

            $table->timestamps();

            $table->unique(['plan_id', 'question_id']);
            $table->index(['plan_id', 'priority', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_plan_practice_questions');
    }
};
