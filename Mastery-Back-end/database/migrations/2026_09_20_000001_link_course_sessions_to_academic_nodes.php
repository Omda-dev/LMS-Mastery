<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which academic session node a course session was built from.
 *
 * SyncAcademicStructureSessions already walks the node tree to create these
 * rows, but it kept only the position and discarded the node id. Learning
 * materials are filed against that node (learning_materials.session_node_id),
 * so without this column the only way to show a session's materials was to
 * assume the two lists stay in the same order — which breaks silently the
 * first time someone reorders the academic structure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('course_sessions', 'academic_node_id')) {
                $table->foreignUuid('academic_node_id')->nullable()->after('course_id')
                    ->constrained('academic_nodes')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('course_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('course_sessions', 'academic_node_id')) {
                $table->dropConstrainedForeignId('academic_node_id');
            }
        });
    }
};
