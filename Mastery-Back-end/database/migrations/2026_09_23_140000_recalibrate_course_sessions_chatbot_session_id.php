<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recalibrate course_sessions.chatbot_session_id to match sessions_chatbot.
 *
 * Each session is formatted as "{module_id}_{session_index_within_module}".
 * (e.g. Module 1: 1_1; Module 2: 2_1, 2_2; Module 3: 3_1, 3_2; etc.)
 * rather than using the cumulative global diploma sequence (2_2, 2_3, 3_4, etc.).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('course_sessions')) {
            return;
        }

        $sessions = DB::table('course_sessions')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        $moduleCounters = [];

        foreach ($sessions as $session) {
            $sessionNode = null;
            if (! empty($session->academic_node_id)) {
                $sessionNode = DB::table('academic_nodes')
                    ->where('id', $session->academic_node_id)
                    ->first();
            }

            $parentCourseNode = null;
            if ($sessionNode && ! empty($sessionNode->parent_id)) {
                $parentCourseNode = DB::table('academic_nodes')
                    ->where('id', $sessionNode->parent_id)
                    ->first();
            }

            if (! $parentCourseNode && ! empty($session->course_id)) {
                $course = DB::table('courses')->where('id', $session->course_id)->first();
                if ($course && ! empty($course->academic_node_id)) {
                    $parentCourseNode = DB::table('academic_nodes')
                        ->where('id', $course->academic_node_id)
                        ->first();
                }
            }

            $moduleId = 1;
            if ($parentCourseNode && preg_match('/(?:Course|Module)\s*(\d+)/i', $parentCourseNode->title ?? '', $m)) {
                $moduleId = (int) $m[1];
            }

            // Determine 1-based session index within this module (e.g. Session 1 -> 1, Session 2 -> 2)
            $sessionInModule = null;
            if ($sessionNode && preg_match('/Session\s*(\d+)/i', $sessionNode->title ?? '', $sm)) {
                $sessionInModule = (int) $sm[1];
            } else {
                $moduleCounters[$moduleId] = ($moduleCounters[$moduleId] ?? 0) + 1;
                $sessionInModule = $moduleCounters[$moduleId];
            }

            $candidateChatbotId = "{$moduleId}_{$sessionInModule}";

            DB::table('course_sessions')
                ->where('id', $session->id)
                ->update(['chatbot_session_id' => $candidateChatbotId]);
        }
    }

    public function down(): void
    {
        // No-op: preserves calibrated values
    }
};
