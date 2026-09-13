<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The AI service always writes chat_logs with a thread_id, but ChatController
 * records the row without one — so the NOT NULL constraint failed the whole
 * request. The AI service is unaffected: it sends the value regardless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('chat_logs', 'thread_id')) {
            DB::statement('ALTER TABLE chat_logs ALTER COLUMN thread_id DROP NOT NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chat_logs', 'thread_id')) {
            DB::statement("UPDATE chat_logs SET thread_id = '' WHERE thread_id IS NULL");
            DB::statement('ALTER TABLE chat_logs ALTER COLUMN thread_id SET NOT NULL');
        }
    }
};
