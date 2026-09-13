<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Code V2: one additive, nullable column to carry the structured code
     * execution outcome (provider status, tests_total/tests_passed, and
     * per-test results — hidden test inputs/expected outputs included, since
     * this column is never exposed to students; see AttemptAnswerResource's
     * redaction) for instructor/admin review. Deliberately separate from the
     * pre-existing `feedback` text column, which is instructor-authored prose
     * already released to students on result release — execution detail must
     * never be conflated with that.
     *
     * Does not touch `assessment_form_questions`, `question_snapshot`, or any
     * column DeterministicAssemblyService reads/writes.
     */
    public function up(): void
    {
        Schema::table('attempt_answers', function (Blueprint $table) {
            $table->jsonb('execution_result')->nullable()->after('feedback');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attempt_answers', function (Blueprint $table) {
            $table->dropColumn('execution_result');
        });
    }
};
