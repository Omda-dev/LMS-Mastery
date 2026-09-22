<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An audience of exactly one student.
 *
 * Assessment visibility was decided entirely by assigned groups, and an
 * assessment with no group at all was offered to every student in the system.
 * A practice paper generated for one student's daily plan has no group to carry
 * it and must not be readable by anyone else, so the audience table — which
 * already answers "who is this for" for CRM and Smart Groups — gains the third
 * target it was missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('assessment_audiences', 'student_id')) {
            Schema::table('assessment_audiences', function (Blueprint $table) {
                $table->foreignUuid('student_id')
                    ->nullable()
                    ->after('mastery_group_id')
                    ->constrained('students')
                    ->cascadeOnDelete();

                $table->index(['student_id', 'assessment_id']);
            });
        }

        // The original constraint allowed exactly one of two targets. Widen it
        // to exactly one of three rather than dropping the guarantee: a row
        // naming none grants nothing, and a row naming two is ambiguous.
        DB::statement('ALTER TABLE assessment_audiences DROP CONSTRAINT IF EXISTS assessment_audiences_one_target');
        DB::statement(<<<'SQL'
            ALTER TABLE assessment_audiences ADD CONSTRAINT assessment_audiences_one_target CHECK (
                (crm_group_id IS NOT NULL)::int
              + (mastery_group_id IS NOT NULL)::int
              + (student_id IS NOT NULL)::int = 1
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE assessment_audiences DROP CONSTRAINT IF EXISTS assessment_audiences_one_target');

        if (Schema::hasColumn('assessment_audiences', 'student_id')) {
            Schema::table('assessment_audiences', function (Blueprint $table) {
                $table->dropIndex(['student_id', 'assessment_id']);
                $table->dropConstrainedForeignId('student_id');
            });
        }

        DB::statement(
            'ALTER TABLE assessment_audiences ADD CONSTRAINT assessment_audiences_one_target CHECK ((crm_group_id IS NOT NULL AND mastery_group_id IS NULL) OR (crm_group_id IS NULL AND mastery_group_id IS NOT NULL))'
        );
    }
};
