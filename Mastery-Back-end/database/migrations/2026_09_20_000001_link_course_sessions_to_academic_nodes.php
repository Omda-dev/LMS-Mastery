<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        $this->backfill();
    }

    /**
     * Fills the column for sessions that already exist.
     *
     * Without this the feature is inert after a pull: the sync only rebuilds a
     * course that has no sessions at all, so rows created before this migration
     * would keep a null node and show no materials until somebody happened to
     * edit that diploma in Academic Structure.
     *
     * The pairing repeats what SyncAcademicStructureSessions does — the nth
     * session node of the diploma is the session with sequence n — and is
     * written out here rather than called, so a later change to that action
     * cannot silently alter what this migration already did.
     */
    private function backfill(): void
    {
        $courses = DB::table('courses')->whereNotNull('academic_node_id')->get(['id', 'academic_node_id']);

        foreach ($courses as $course) {
            $sessionNodeIds = $this->sessionNodeIdsFor($course->academic_node_id);

            foreach ($sessionNodeIds as $index => $nodeId) {
                DB::table('course_sessions')
                    ->where('course_id', $course->id)
                    ->where('sequence', $index + 1)
                    ->whereNull('academic_node_id')
                    ->update(['academic_node_id' => $nodeId]);
            }
        }
    }

    /**
     * Session nodes under a diploma, in the order the sync numbers them: the
     * diploma's own session children first, then the sessions of each of its
     * course children.
     *
     * @return array<int, string>
     */
    private function sessionNodeIdsFor(string $diplomaNodeId): array
    {
        $direct = DB::table('academic_nodes')
            ->where('parent_id', $diplomaNodeId)
            ->where('level', 'session')
            ->where('status', 'active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $courseIds = DB::table('academic_nodes')
            ->where('parent_id', $diplomaNodeId)
            ->where('level', 'course')
            ->where('status', 'active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $nested = $courseIds === [] ? [] : DB::table('academic_nodes')
            ->whereIn('parent_id', $courseIds)
            ->where('level', 'session')
            ->where('status', 'active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        return array_merge($direct, $nested);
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
