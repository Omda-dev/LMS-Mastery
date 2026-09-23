<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('course_sessions', 'chatbot_session_id')) {
                $table->string('chatbot_session_id', 50)->nullable()->after('crm_external_id');
                $table->index('chatbot_session_id');
            }
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('course_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('course_sessions', 'chatbot_session_id')) {
                $table->dropIndex(['chatbot_session_id']);
                $table->dropColumn('chatbot_session_id');
            }
        });
    }

    private function backfill(): void
    {
        // For each course session, match its module position and sequence to sessions_chatbot
        $sessions = DB::table('course_sessions as cs')
            ->join('courses as c', 'c.id', '=', 'cs.course_id')
            ->leftJoin('academic_nodes as an', 'an.id', '=', 'cs.academic_node_id')
            ->select('cs.id', 'cs.sequence', 'c.academic_node_id as course_node_id')
            ->get();

        foreach ($sessions as $session) {
            $moduleId = 1; // default module 1
            if ($session->course_node_id) {
                $nodeTitle = DB::table('academic_nodes')
                    ->where('id', $session->course_node_id)
                    ->value('title');
                if ($nodeTitle && preg_match('/(?:Course|Module)\s*(\d+)/i', $nodeTitle, $m)) {
                    $moduleId = (int) $m[1];
                }
            }

            $candidateChatbotId = "{$moduleId}_{$session->sequence}";

            $exists = DB::table('sessions_chatbot')
                ->where('session_id', $candidateChatbotId)
                ->exists();

            if ($exists) {
                DB::table('course_sessions')
                    ->where('id', $session->id)
                    ->update(['chatbot_session_id' => $candidateChatbotId]);
            }
        }
    }
};
