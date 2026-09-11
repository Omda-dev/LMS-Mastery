<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase O-1: the Assessment Availability Window.
     *
     * - available_from     earliest moment a student may START a NEW attempt.
     * - last_allowed_start latest moment a student may START a NEW attempt.
     *
     * Both nullable, independent of `duration_minutes` (the per-student
     * attempt timer, unchanged) and of `due_at` (pre-existing, unused by any
     * attempt-start check — kept as-is, not repurposed, not removed).
     * Both null preserves today's behaviour exactly: no window restriction.
     */
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->timestamp('available_from')->nullable()->after('due_at');
            $table->timestamp('last_allowed_start')->nullable()->after('available_from');
        });
    }

    public function down(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->dropColumn(['available_from', 'last_allowed_start']);
        });
    }
};
