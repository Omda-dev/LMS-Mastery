<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * خدمة الـ AI بتكتب chat_logs ومعاها thread_id دايماً، لكن ChatController
 * بيسجّل السطر من غيره — فالقيد NOT NULL كان بيوقع الطلب كله.
 * خدمة الـ AI مش متأثرة: هي بتبعت القيمة أصلاً.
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
