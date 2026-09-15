<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('student_session_progress')) {
            Schema::table('student_session_progress', function (Blueprint $table) {
                if (! $this->hasIndex('student_session_progress', 'ssp_student_session_idx')) {
                    $table->index(['student_id', 'course_session_id'], 'ssp_student_session_idx');
                }
            });
        }

        if (Schema::hasTable('attempts')) {
            Schema::table('attempts', function (Blueprint $table) {
                if (! $this->hasIndex('attempts', 'attempts_student_released_idx')) {
                    $table->index(['student_id', 'released_at'], 'attempts_student_released_idx');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('student_session_progress')) {
            Schema::table('student_session_progress', function (Blueprint $table) {
                $table->dropIndexIfExists('ssp_student_session_idx');
            });
        }

        if (Schema::hasTable('attempts')) {
            Schema::table('attempts', function (Blueprint $table) {
                $table->dropIndexIfExists('attempts_student_released_idx');
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        try {
            $indexes = \Illuminate\Support\Facades\DB::select(
                "SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname = ?",
                [$table, $indexName]
            );
            return count($indexes) > 0;
        } catch (\Throwable) {
            return false;
        }
    }
};
