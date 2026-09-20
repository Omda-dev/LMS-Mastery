<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Releases pins that nobody can lift.
 *
 * A pinned item is meant to be an instructor's instruction: mandatory work the
 * student may not skip or delete. `InstructorDailyPlanController::pin()` writes
 * `is_pinned`, `pinned_by` and `pinned_at` together, so a real pin always names
 * its author.
 *
 * Rows existed with `is_pinned` set and `pinned_by` null. Nothing could clear
 * them: the student is refused both skip and delete by DailyPlanItemPolicy, and
 * unpin is staff-only. Worse, the planning context fed every such row back into
 * the next day's plan, so one stray pin reproduced itself indefinitely.
 *
 * The context builder now ignores a pin with no author. This clears the rows
 * that were already written, which the query alone cannot reach.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('daily_plan_items')
            ->where('is_pinned', true)
            ->whereNull('pinned_by')
            ->update(['is_pinned' => false]);
    }

    public function down(): void
    {
        // Deliberately irreversible: these pins had no author to restore them to.
    }
};
