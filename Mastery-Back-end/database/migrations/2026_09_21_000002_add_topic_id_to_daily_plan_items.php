<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records the topic a plan item is about.
 *
 * The planner already resolves one per candidate session, but it was only used
 * to rank the item and then thrown away. Without it the dashboard had nothing
 * to hand the practice player: course_sessions has no topic_id either, so the
 * button fell back to a module id or the plan item's own id — neither of which
 * is a topic, and both of which now filter to an empty player.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_plan_items', function (Blueprint $table) {
            if (! Schema::hasColumn('daily_plan_items', 'topic_id')) {
                $table->foreignUuid('topic_id')->nullable()->after('session_id')
                    ->constrained('topics')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('daily_plan_items', function (Blueprint $table) {
            if (Schema::hasColumn('daily_plan_items', 'topic_id')) {
                $table->dropConstrainedForeignId('topic_id');
            }
        });
    }
};
